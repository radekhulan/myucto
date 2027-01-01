<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollSubmissionManualAcceptanceRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionTransportAttemptRepository;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets2026;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzCancellationXmlSerializer;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzComponentCancellationXmlSerializer;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzCorrectiveSubmissionService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPackageSplitter;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzDeadlinePolicy;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzEffectiveFormLedgerResolver;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzEffectiveFormStateResolver;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzFrozenPayloadReader;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSchemaCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzXmlException;
use MyInvoice\Service\Payroll\Submission\PayrollObligationService;
use MyInvoice\Service\Payroll\Submission\PayrollReceiptVerifierInterface;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionManualAcceptancePolicy;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionManualAcceptanceReader;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionManualAcceptanceService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionStateMachine;
use MyInvoice\Service\Payroll\Submission\PayrollVerifiedReceipt;
use MyInvoice\Service\Payroll\Submission\PayrollVerifiedReceiptFormOutcome;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Storno a opravné podání toutéž cestou jako řádné hlášení.
 *
 * XML pro obojí umělo jádro už dřív; chyběla doprava. Testuje se proto celý
 * řetěz PLATFORMY: zmrazení, vazba na původní podání, jeho GUID v datové větě
 * a to, že ledger pokusů takové podání přijme. SÍŤ SE NIKDY NEPOUŽIJE —
 * skutečné odeslání pokrývá JmhzDispatchServiceTest proti falešnému VREP.
 *
 * Všechny hodnoty jsou zjevně syntetické; ostrá data zaměstnavatele do sady
 * nepatří.
 */
#[Group('integration')]
final class PayrollJmhzCorrectiveSubmissionTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const CHANNEL = 'vrep_apep';
    private const ENVIRONMENT = 'test';
    private const SUBMISSION_GUID = 'AAAABBBB-1111-7222-8333-CCCCDDDDEEEE';
    private const FORM_GUID = 'AAAABBBB-1111-7222-8333-CCCCDDDDEEEF';
    private const SECOND_FORM_GUID = 'AAAABBBB-1111-7222-8333-CCCCDDDDEEF0';
    private const THIRD_FORM_GUID = 'AAAABBBB-1111-7222-8333-CCCCDDDDEEF1';
    private const VARIABLE_SYMBOL = '9990000001';

    private bool $thirdForm = false;

    private Connection $db;
    private PayrollSubmissionRepository $repository;
    private PayrollObligationService $obligations;
    private PayrollSubmissionService $submissions;
    private JmhzCorrectiveSubmissionService $corrections;
    private JmhzEffectiveFormLedgerResolver $effectiveForms;
    private PayrollSubmissionTransportAttemptRepository $attempts;
    private MockClock $clock;
    private int $supplierId;
    private int $month;
    private int $year;

    protected function setUp(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $connection = $container->get(Connection::class);
        $encryption = $container->get(SecretEncryption::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(SecretEncryption::class, $encryption);
        $this->db = $connection;
        $pdo = $connection->pdo();
        $source = (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);

        // Datové věty testu jsou ve verzi JMHZ 2026, období i hodiny proto drží rok 2026:
        // lhůta pro storno končí 20. dne následujícího měsíce a podává se 2. den.
        $today = new \DateTimeImmutable('2026-11-15', new \DateTimeZone('Europe/Prague'));
        $this->month = (int) $today->format('n');
        $this->year = (int) $today->format('Y');

        $this->repository = new PayrollSubmissionRepository($connection);
        $submissionDay = $today->modify('first day of next month')->modify('+1 day');
        $this->clock = new MockClock(
            $submissionDay->format('Y-m-d') . ' 10:00:00 Europe/Prague',
        );
        $this->obligations = new PayrollObligationService($this->repository, $this->clock);
        $this->submissions = new PayrollSubmissionService(
            $this->repository,
            new PayrollSubmissionStateMachine(),
            $encryption,
            $this->clock,
        );
        $frozen = new JmhzFrozenPayloadReader($this->repository, $this->submissions);
        $this->corrections = new JmhzCorrectiveSubmissionService(
            $this->repository,
            $this->submissions,
            $this->obligations,
            $frozen,
            $this->clock,
            new JmhzDeadlinePolicy(CzechPayrollRulesets2026::provider()),
        );
        $this->effectiveForms = new JmhzEffectiveFormLedgerResolver(
            $this->repository,
            $frozen,
            new JmhzEffectiveFormStateResolver(),
        );
        $this->attempts = new PayrollSubmissionTransportAttemptRepository($connection);
        if (!$this->attempts->isAvailable()) {
            $this->markTestSkipped('Migrace 1372 neproběhla.');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /**
     * Storno celého podání nese GUID rušeného hlášení a v databázi ukazuje na
     * původní podání. Bez obojího by posloupnost „podal jsem, pak stornoval"
     * nešla dohledat ani u nás, ani u ČSSZ.
     */
    public function testWholeSubmissionCancellationCarriesTheOriginalGuidAndLink(): void
    {
        $original = $this->acceptedRegularSubmission();

        $storno = $this->corrections->cancelSubmission(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
        );

        self::assertTrue($storno['created']);
        self::assertSame('cancellation', $storno['submission_kind']);
        self::assertSame($original['id'], $storno['corrects_submission_id']);
        self::assertSame('ready', $storno['status']);
        self::assertSame(self::SUBMISSION_GUID, $storno['submission_guid']);

        $stored = $this->repository->findSubmission($this->supplierId, $storno['submission_id']);
        self::assertIsArray($stored);
        self::assertSame($original['id'], $stored['corrects_submission_id']);
        self::assertSame(self::CHANNEL, $stored['channel']);

        $xml = $this->submissions->artifactBytes($this->supplierId, $storno['artifact_id']);
        self::assertSame('S', $this->headerValue($xml, 'typPodani'));
        self::assertSame(self::SUBMISSION_GUID, $this->headerValue($xml, 'idPodani'));
        self::assertSame(self::VARIABLE_SYMBOL, $this->headerValue($xml, 'variabilniSymbol'));
        // Storno je nejmenší podání, jaké JMHZ zná — žádné součásti.
        self::assertStringNotContainsString('formulareOsob', $xml);
    }

    public function testCorrectableComponentsComeFromFrozenRegularPayload(): void
    {
        $original = $this->acceptedRegularSubmission();

        self::assertSame([
            [
                'form_guid' => self::FORM_GUID,
                'person_external_identifier' => '1234567890',
                'employment_external_identifier' => '987654321',
            ],
            [
                'form_guid' => self::SECOND_FORM_GUID,
                'person_external_identifier' => '1234567891',
                'employment_external_identifier' => '987654322',
            ],
        ], $this->corrections->correctableComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
        ));
    }

    public function testCorrectableComponentsWaitForFinalCsszResult(): void
    {
        $original = $this->regularSubmissionInStatus('submitted');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('úplném přijetí');
        $this->corrections->correctableComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
        );
    }

    /**
     * Opravné podání stornující jmenované součásti: typ podání O, součást typu
     * S a jen její hlavička — datová část by tvrdila, že se něco vykazuje,
     * přitom se ruší.
     */
    public function testComponentCancellationIsAnAmendmentWithHeaderOnlyForms(): void
    {
        $original = $this->acceptedRegularSubmission();

        $amendment = $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID],
        );

        self::assertTrue($amendment['created']);
        self::assertSame('correction', $amendment['submission_kind']);
        self::assertSame($original['id'], $amendment['corrects_submission_id']);

        $xml = $this->submissions->artifactBytes($this->supplierId, $amendment['artifact_id']);
        self::assertSame('O', $this->headerValue($xml, 'typPodani'));
        self::assertSame(self::SUBMISSION_GUID, $this->headerValue($xml, 'idPodani'));
        self::assertStringContainsString(self::FORM_GUID, $xml);
        self::assertStringContainsString('<typFormulare>S</typFormulare>', $xml);
    }

    /**
     * Pravidla podání JMHZ 1.4.5, kap. 3: storno víc součástí, než pojme
     * balík, se zmrazí jako dílčí balíky jednoho podání — součást a artefakt
     * na balík s příponou `:package:N`, podle které je odeslání najde. Limit je
     * tu snížený na 1, aby šly dva balíky postavit ze dvou storen.
     */
    public function testComponentCancellationAboveThePackageLimitIsFrozenAsPackages(): void
    {
        $this->thirdForm = true;
        $original = $this->acceptedRegularSubmission();
        $corrections = new JmhzCorrectiveSubmissionService(
            $this->repository,
            $this->submissions,
            $this->obligations,
            new JmhzFrozenPayloadReader($this->repository, $this->submissions),
            $this->clock,
            new JmhzDeadlinePolicy(CzechPayrollRulesets2026::provider()),
            new JmhzCancellationXmlSerializer(),
            new JmhzComponentCancellationXmlSerializer(new JmhzPackageSplitter(1)),
        );

        $amendment = $corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID, self::SECOND_FORM_GUID],
        );

        $packages = $this->repository->listPackageOutboundXmlArtifacts(
            $this->supplierId,
            self::ENVIRONMENT,
            $amendment['submission_id'],
        );
        self::assertSame([1, 2], array_column($packages, 'ordinal'));
        self::assertSame($packages[0]['artifact_id'], $amendment['artifact_id']);
        foreach ($packages as $package) {
            $xml = $this->submissions->artifactBytes($this->supplierId, $package['artifact_id']);
            self::assertSame('O', $this->headerValue($xml, 'typPodani'));
            self::assertSame(self::SUBMISSION_GUID, $this->headerValue($xml, 'idPodani'));
            self::assertSame((string) $package['ordinal'], $this->headerValue($xml, 'balikPoradi'));
            self::assertSame('2', $this->headerValue($xml, 'balikyPocet'));
            self::assertSame('1', $this->headerValue($xml, 'formularePocetVBaliku'));
            self::assertSame('2', $this->headerValue($xml, 'formularePocetCelkem'));
        }

        $this->clock->modify('+1 second');
        $again = $corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::SECOND_FORM_GUID, self::FORM_GUID],
        );
        self::assertFalse($again['created']);
        self::assertSame($amendment['artifact_id'], $again['artifact_id']);
    }

    public function testComponentCancellationAfterTheDeadlineIsRefused(): void
    {
        $original = $this->acceptedRegularSubmission();
        $this->clock->modify('+25 days');

        $this->expectException(JmhzXmlException::class);
        $this->expectExceptionMessage('Lhůta pro storno');
        $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID],
        );
    }

    /**
     * Druhé kliknutí nesmí založit druhé storno. XML se nestaví znovu — jinak
     * by pod týmž podáním vznikl jiný dokument, a duplicitu přijatého podání
     * nelze u ČSSZ vzít zpět.
     */
    public function testRepeatedCancellationReturnsTheSameFrozenSubmission(): void
    {
        $original = $this->acceptedRegularSubmission();

        $first = $this->corrections->cancelSubmission(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
        );
        $this->clock->modify('+1 second');
        $second = $this->corrections->cancelSubmission(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
        );

        self::assertTrue($first['created']);
        self::assertFalse($second['created']);
        self::assertSame($first['submission_id'], $second['submission_id']);
        self::assertSame($first['artifact_id'], $second['artifact_id']);
        self::assertSame($first['artifact_sha256'], $second['artifact_sha256']);
    }

    public function testComponentCancellationRejectsUnknownOrAllFrozenForms(): void
    {
        $original = $this->acceptedRegularSubmission();

        try {
            $this->corrections->cancelComponents(
                $this->supplierId,
                self::ENVIRONMENT,
                $original['id'],
                ['AAAABBBB-1111-7222-8333-CCCCDDDDFFFF'],
            );
            self::fail('Cizí GUID formuláře nesmí projít.');
        } catch (JmhzXmlException $exception) {
            self::assertSame('jmhz_cancellation_component_not_frozen', $exception->validationCode);
        }

        $this->expectException(JmhzXmlException::class);
        $this->expectExceptionMessage('storno celého podání');
        $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID, self::SECOND_FORM_GUID],
        );
    }

    public function testRepeatedComponentCancellationIsStableAcrossTimeAndOrder(): void
    {
        $original = $this->acceptedRegularSubmission();
        $first = $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID],
        );
        $this->clock->modify('+2 seconds');
        $second = $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID],
        );

        self::assertFalse($second['created']);
        self::assertSame($first['submission_id'], $second['submission_id']);
        self::assertSame($first['artifact_sha256'], $second['artifact_sha256']);
    }

    /**
     * Ledger pokusů má trigger vyžadující shodu kanálu pokusu s kanálem podání,
     * takže tenhle test dokazuje, že storno je pro transportní vrstvu plnohodnotné
     * podání — pokus se na ně otevře a dohledá se zpátky až k rušenému hlášení.
     */
    public function testCancellationTravelsThroughTheSameTransportLedger(): void
    {
        $original = $this->acceptedRegularSubmission();
        $storno = $this->corrections->cancelSubmission(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
        );

        $attempt = $this->attempts->open(
            $this->supplierId,
            self::ENVIRONMENT,
            $storno['submission_id'],
            self::CHANNEL,
            1,
            'jmhz-storno-transport-' . $storno['submission_id'],
            hash('sha256', 'storno'),
            null,
        );
        $sent = $this->attempts->markSent(
            (int) $attempt['id'],
            'VREP-STORNO-0001',
            200,
            (int) $attempt['row_version'],
        );

        self::assertSame('awaiting_protocol', $sent['status']);
        self::assertSame($storno['submission_id'], $sent['submission_id']);

        $chain = $this->repository->findSubmission($this->supplierId, $sent['submission_id']);
        self::assertIsArray($chain);
        self::assertSame($original['id'], $chain['corrects_submission_id']);
    }

    /**
     * Podání, které nikdy neopustilo aplikaci, u ČSSZ neexistuje — rušit se
     * u něj nemá co a storno by se vázalo na GUID, o kterém úřad nic neví.
     */
    public function testUnsentSubmissionCannotBeCancelled(): void
    {
        $original = $this->regularSubmission();

        $this->expectException(\DomainException::class);
        $this->corrections->cancelSubmission(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
        );
    }

    #[DataProvider('ineligibleFinalStateProvider')]
    public function testPendingOrRejectedRegularSubmissionCannotBeCorrected(
        string $status,
    ): void {
        $original = $this->regularSubmissionInStatus($status);

        $this->expectException(\DomainException::class);
        $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID],
        );
    }

    /** @return iterable<string,array{string}> */
    public static function ineligibleFinalStateProvider(): iterable
    {
        yield 'submitted is not final' => ['submitted'];
        yield 'processing is not final' => ['processing'];
        yield 'rejected has no valid regular root' => ['rejected'];
    }

    public function testPartiallyAcceptedRegularSubmissionWaitsForFormOutcomes(): void
    {
        $original = $this->regularSubmissionInStatus('partially_accepted');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('úplný protokol ČSSZ');
        $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID],
        );
    }

    public function testRejectedRegularSubmissionIsReplacedByANewUnlinkedRegular(): void
    {
        $rejected = $this->regularSubmissionInStatus('rejected');
        $replacementGuid = 'AAAABBBB-1111-7222-8333-CCCCDDDDEEF0';
        $replacement = $this->regularSubmission($replacementGuid, '-replacement');
        $stored = $this->repository->findSubmission(
            $this->supplierId,
            $replacement['id'],
        );

        self::assertIsArray($stored);
        self::assertNotSame($rejected['id'], $replacement['id']);
        self::assertSame('regular', $stored['submission_kind']);
        self::assertNull($stored['corrects_submission_id']);
    }

    public function testAcceptedCorrectionCannotBeFollowedByCancellingLastRemainingForm(): void
    {
        $original = $this->acceptedRegularSubmission();
        $first = $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID],
        );
        $this->acceptPreparedSubmission(
            $first['submission_id'],
            'VREP-CORRECTION-0001',
        );

        $storedRoot = $this->repository->findSubmission(
            $this->supplierId,
            $original['id'],
        );
        self::assertIsArray($storedRoot);
        self::assertSame('accepted', $storedRoot['status']);

        $replay = $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID],
        );
        self::assertFalse($replay['created']);
        self::assertSame($first['submission_id'], $replay['submission_id']);

        $this->expectException(JmhzXmlException::class);
        $this->expectExceptionMessage('storno celého podání');
        $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::SECOND_FORM_GUID],
        );
    }

    public function testAcceptedWholeCancellationSupersedesTheEntireCorrectionChain(): void
    {
        $original = $this->acceptedRegularSubmission();
        $correction = $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID],
        );
        $this->acceptPreparedSubmission(
            $correction['submission_id'],
            'VREP-CORRECTION-CHAIN-0001',
        );
        $cancellation = $this->corrections->cancelSubmission(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
        );
        $this->acceptPreparedSubmission(
            $cancellation['submission_id'],
            'VREP-CANCELLATION-CHAIN-0001',
        );

        self::assertSame(
            'superseded',
            $this->repository->findSubmission(
                $this->supplierId,
                $original['id'],
            )['status'] ?? null,
        );
        self::assertSame(
            'superseded',
            $this->repository->findSubmission(
                $this->supplierId,
                $correction['submission_id'],
            )['status'] ?? null,
        );
        self::assertSame(
            'accepted',
            $this->repository->findSubmission(
                $this->supplierId,
                $cancellation['submission_id'],
            )['status'] ?? null,
        );
    }

    public function testCorrectionCanReferenceCanonicalNonV7Guids(): void
    {
        $regularGuid = 'AAAABBBB-1111-4222-8333-CCCCDDDDEEEE';
        $original = $this->regularSubmissionInStatus('accepted', $regularGuid);

        $correction = $this->corrections->cancelComponents(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            [self::FORM_GUID],
        );

        $xml = $this->submissions->artifactBytes(
            $this->supplierId,
            $correction['artifact_id'],
        );
        self::assertSame($regularGuid, $this->headerValue($xml, 'idPodani'));
    }

    public function testEffectiveFormLedgerUsesSignedOutcomesAndKeepsTenantAndEnvironmentBoundaries(): void
    {
        $original = $this->regularSubmissionInStatus(
            'submitted',
            self::SUBMISSION_GUID,
        );
        $acknowledgement = $this->submissions->importReceipt(
            $this->supplierId,
            $original['id'],
            $original['row_version'],
            null,
            '<trusted-vrep-acknowledgement/>',
            'receipt:effective-state-ack',
            'VREP-ORIGINAL-0001',
            'VREP_ACK',
            'processing',
            self::CHANNEL,
            'receipt-effective-state-ack',
            null,
            $this->trustedVerifier('processing'),
        );
        $receipt = $this->submissions->importReceipt(
            $this->supplierId,
            $original['id'],
            $acknowledgement['submission_row_version'],
            null,
            '<signed-jmhz-protocol/>',
            'receipt:effective-state',
            'VREP-ORIGINAL-0001',
            'CSSZ_JMHZ',
            'partially_accepted',
            self::CHANNEL,
            'receipt-effective-state',
            null,
            $this->trustedFormVerifier(),
        );
        self::assertSame('partially_accepted', $receipt['submission_status']);

        $set = $this->effectiveForms->resolve(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            ['987654321', '987654322', '987654323'],
        );
        self::assertSame('accepted', $set->forEmployment('987654321')->state);
        self::assertSame(self::FORM_GUID, $set->forEmployment('987654321')->formGuid);
        self::assertSame('rejected', $set->forEmployment('987654322')->state);
        self::assertNull($set->forEmployment('987654322')->formGuid);
        self::assertSame('missing', $set->forEmployment('987654323')->state);

        foreach ([
            [$this->supplierId + 999999, self::ENVIRONMENT],
            [$this->supplierId, 'production'],
        ] as [$supplierId, $environment]) {
            try {
                $this->effectiveForms->resolve(
                    $supplierId,
                    $environment,
                    $original['id'],
                    ['987654321'],
                );
                self::fail('Cizí tenant nebo prostředí nesmí zpřístupnit efektivní stav.');
            } catch (JmhzXmlException $exception) {
                self::assertSame('jmhz_effective_state_root_invalid', $exception->validationCode);
            }
        }
    }

    public function testEffectiveFormLedgerFailsClosedForUnverifiedProtocol(): void
    {
        $original = $this->regularSubmissionInStatus('submitted');
        $receipt = $this->submissions->importReceipt(
            $this->supplierId,
            $original['id'],
            $original['row_version'],
            null,
            '<unverified-jmhz-protocol/>',
            'receipt:unverified-effective-state',
            'VREP-ORIGINAL-0001',
            'CSSZ_JMHZ',
            'accepted',
            self::CHANNEL,
            'receipt-unverified-effective-state',
        );
        self::assertFalse($receipt['trusted']);

        $this->expectException(JmhzXmlException::class);
        $this->expectExceptionMessage('podepsaným protokolem');
        $this->effectiveForms->resolve(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            ['987654321'],
        );
    }

    /**
     * Dva protokoly k témuž podání nejsou rozpor, ale dvě různé otázky.
     *
     * Obálka GovTalk odpovídá na PŘÍJEM („Podání bylo přijato"), protokol
     * o zpracování na to, co cJMHZ opravdu zaevidovala. Ověřeno na hlášení za
     * 08/2026: zapečetěná obálka hlásila přijetí a zároveň protokol
     * o zpracování „částečně přijato" s odmítnutým formulářem. Dokud se to
     * bralo jako rozpor, spadl celý efektivní stav a opravné hlášení nešlo
     * z aplikace sestavit.
     *
     * Platí proto pravidlo, že se výsledek smí jen zúžit: „přijato" nikdy
     * nepřebije „částečně přijato" ani „zamítnuto", a na pořadí doručení
     * protokolů nezáleží.
     */
    public function testNarrowerProtocolVerdictWinsOverPlainAcceptance(): void
    {
        $original = $this->regularSubmissionInStatus('submitted');
        $accepted = $this->submissions->importReceipt(
            $this->supplierId,
            $original['id'],
            $original['row_version'],
            null,
            '<accepted-jmhz-protocol/>',
            'receipt:accepted-narrower',
            'VREP-ORIGINAL-0001',
            'CSSZ_JMHZ',
            'accepted',
            self::CHANNEL,
            'receipt-accepted-narrower',
            null,
            $this->trustedVerifier('accepted'),
        );
        $this->submissions->importReceipt(
            $this->supplierId,
            $original['id'],
            $accepted['submission_row_version'],
            null,
            '<rejected-jmhz-protocol/>',
            'receipt:rejected-narrower',
            'VREP-ORIGINAL-0001',
            'CSSZ_JMHZ',
            'rejected',
            self::CHANNEL,
            'receipt-rejected-narrower',
            null,
            $this->trustedVerifier('rejected'),
        );

        $set = $this->effectiveForms->resolve(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            ['987654321'],
        );

        self::assertSame('rejected', $set->forEmployment('987654321')->state);
    }

    /**
     * Zúžení výsledku je jedna věc, cizí formulář druhá. Protokol, který mluví
     * o součásti mimo uložené podání, je pořád tvrdá chyba — takový dokument
     * k tomuhle podání nepatří, ať je podepsaný jakkoli.
     */
    public function testEffectiveFormLedgerFailsClosedForForeignFormInSignedProtocol(): void
    {
        $original = $this->regularSubmissionInStatus('submitted');
        $this->submissions->importReceipt(
            $this->supplierId,
            $original['id'],
            $original['row_version'],
            null,
            '<foreign-form-jmhz-protocol/>',
            'receipt:foreign-form-effective-state',
            'VREP-ORIGINAL-0001',
            'CSSZ_JMHZ',
            'partially_accepted',
            self::CHANNEL,
            'receipt-foreign-form-effective-state',
            null,
            $this->foreignFormVerifier(),
        );

        $this->expectException(JmhzXmlException::class);
        $this->expectExceptionMessage('mimo uložené podání');
        $this->effectiveForms->resolve(
            $this->supplierId,
            self::ENVIRONMENT,
            $original['id'],
            ['987654321'],
        );
    }

    /**
     * Ruční potvrzení „ČSSZ přijala beze změny" zastoupí chybějící podepsaný
     * verdikt: bez toho by k ručně přijatému hlášení nešlo sestavit opravu ani
     * storno a ruční přijetí by nemělo stejné následky jako ověřené. Varianta
     * „ČSSZ podání upravila" zastoupit nesmí — data u ČSSZ už neodpovídají
     * zmrazenému XML.
     */
    public function testManualUnchangedAcceptanceStandsInForMissingSignedVerdict(): void
    {
        $submitted = $this->regularSubmissionInStatus('submitted');
        $this->acceptManually($submitted, 'unchanged');

        $set = $this->manualAwareResolver()->resolve(
            $this->supplierId,
            self::ENVIRONMENT,
            $submitted['id'],
            ['987654321', '987654322'],
        );
        self::assertSame('accepted', $set->forEmployment('987654321')->state);
        self::assertSame(self::FORM_GUID, $set->forEmployment('987654321')->formGuid);
        self::assertSame('accepted', $set->forEmployment('987654322')->state);
    }

    public function testManualAcceptanceChangedByAuthorityDoesNotStandInForSignedVerdict(): void
    {
        $submitted = $this->regularSubmissionInStatus('submitted');
        $this->acceptManually($submitted, 'changed_by_authority');

        $this->expectException(JmhzXmlException::class);
        $this->expectExceptionMessage('podepsaným protokolem');
        $this->manualAwareResolver()->resolve(
            $this->supplierId,
            self::ENVIRONMENT,
            $submitted['id'],
            ['987654321'],
        );
    }

    /** @param array{id:int,row_version:int} $submission */
    private function acceptManually(array $submission, string $variant): void
    {
        $userId = (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn();
        $acceptances = new PayrollSubmissionManualAcceptanceRepository($this->db);
        (new PayrollSubmissionManualAcceptanceService(
            $acceptances,
            $this->repository,
            $this->submissions,
            new PayrollSubmissionManualAcceptancePolicy(),
            new PayrollSubmissionManualAcceptanceReader($acceptances),
            $this->clock,
        ))->accept(
            $this->supplierId,
            self::ENVIRONMENT,
            $submission['id'],
            $submission['row_version'],
            $variant,
            'Stav podání ověřen v aplikaci ČSSZ.',
            null,
            null,
            'manual-effective-' . $variant,
            $userId,
        );
    }

    private function manualAwareResolver(): JmhzEffectiveFormLedgerResolver
    {
        return new JmhzEffectiveFormLedgerResolver(
            $this->repository,
            new JmhzFrozenPayloadReader($this->repository, $this->submissions),
            new JmhzEffectiveFormStateResolver(),
            new PayrollSubmissionManualAcceptanceRepository($this->db),
        );
    }

    private function foreignFormVerifier(): PayrollReceiptVerifierInterface
    {
        return new class implements PayrollReceiptVerifierInterface {
            public function verify(
                string $bytes,
                string $channel,
                string $environment,
                ?string $expectedCorrelationReference,
            ): PayrollVerifiedReceipt {
                return new PayrollVerifiedReceipt(
                    'partially_accepted',
                    $expectedCorrelationReference,
                    [],
                    [
                        new PayrollVerifiedReceiptFormOutcome(
                            'FFFFFFFF-9999-7999-8999-FFFFFFFFFFFF',
                            null,
                            3,
                            'Rejected',
                            'rejected',
                            null,
                            null,
                            [],
                        ),
                    ],
                );
            }
        };
    }

    /** @return array{id:int,row_version:int} */
    private function submittedRegularSubmission(): array
    {
        $submission = $this->regularSubmission();
        $submitted = $this->submissions->transition(
            $this->supplierId,
            $submission['id'],
            $submission['row_version'],
            'submitted',
            'VREP-ORIGINAL-0001',
        );

        return ['id' => $submission['id'], 'row_version' => $submitted['row_version']];
    }

    /** @return array{id:int,row_version:int} */
    private function acceptedRegularSubmission(): array
    {
        return $this->regularSubmissionInStatus('accepted');
    }

    /** @return array{id:int,row_version:int} */
    private function regularSubmissionInStatus(
        string $status,
        string $submissionGuid = self::SUBMISSION_GUID,
    ): array {
        $submission = $this->regularSubmission($submissionGuid);
        $submittedState = $this->submissions->transition(
            $this->supplierId,
            $submission['id'],
            $submission['row_version'],
            'submitted',
            'VREP-ORIGINAL-0001',
        );
        $submitted = [
            'id' => $submission['id'],
            'row_version' => $submittedState['row_version'],
        ];
        if ($status === 'submitted') {
            return $submitted;
        }

        $receipt = $this->submissions->importReceipt(
            $this->supplierId,
            $submitted['id'],
            $submitted['row_version'],
            null,
            '<receipt status="' . $status . '"/>',
            'receipt:regular:' . $status,
            'VREP-ORIGINAL-0001',
            'JMHZ_FINAL',
            $status,
            self::CHANNEL,
            'receipt-regular-' . $status,
            null,
            $this->trustedVerifier($status),
        );

        return [
            'id' => $submitted['id'],
            'row_version' => $receipt['submission_row_version'],
        ];
    }

    private function acceptPreparedSubmission(int $submissionId, string $correlation): void
    {
        $stored = $this->repository->findSubmission($this->supplierId, $submissionId);
        self::assertIsArray($stored);
        $submitted = $this->submissions->transition(
            $this->supplierId,
            $submissionId,
            $stored['row_version'],
            'submitted',
            $correlation,
        );
        $receipt = $this->submissions->importReceipt(
            $this->supplierId,
            $submissionId,
            $submitted['row_version'],
            null,
            '<receipt status="accepted"/>',
            'receipt:correction:' . $submissionId,
            $correlation,
            'JMHZ_FINAL',
            'accepted',
            self::CHANNEL,
            'receipt-correction-' . $submissionId,
            null,
            $this->trustedVerifier('accepted'),
        );
        self::assertSame('accepted', $receipt['submission_status']);
    }

    private function trustedVerifier(string $status): PayrollReceiptVerifierInterface
    {
        return new class ($status) implements PayrollReceiptVerifierInterface {
            public function __construct(private readonly string $status)
            {
            }

            public function verify(
                string $bytes,
                string $channel,
                string $environment,
                ?string $expectedCorrelationReference,
            ): PayrollVerifiedReceipt {
                return new PayrollVerifiedReceipt(
                    $this->status,
                    $expectedCorrelationReference,
                );
            }
        };
    }

    private function trustedFormVerifier(): PayrollReceiptVerifierInterface
    {
        return new class implements PayrollReceiptVerifierInterface {
            public function verify(
                string $bytes,
                string $channel,
                string $environment,
                ?string $expectedCorrelationReference,
            ): PayrollVerifiedReceipt {
                return new PayrollVerifiedReceipt(
                    'partially_accepted',
                    $expectedCorrelationReference,
                    [],
                    [
                        new PayrollVerifiedReceiptFormOutcome(
                            'AAAABBBB-1111-7222-8333-CCCCDDDDEEEF',
                            null,
                            1,
                            'ProcessedAndComplete',
                            'accepted',
                            '1234567890',
                            '987654321',
                            [],
                        ),
                        new PayrollVerifiedReceiptFormOutcome(
                            'AAAABBBB-1111-7222-8333-CCCCDDDDEEF0',
                            null,
                            3,
                            'Rejected',
                            'rejected',
                            '1234567891',
                            '987654322',
                            [],
                        ),
                    ],
                );
            }
        };
    }

    /** @return array{id:int,row_version:int} */
    private function regularSubmission(
        string $submissionGuid = self::SUBMISSION_GUID,
        string $keySuffix = '',
    ): array {
        $periodStart = sprintf('%04d-%02d-01', $this->year, $this->month);
        $periodEnd = (new \DateTimeImmutable($periodStart))
            ->modify('last day of this month')
            ->format('Y-m-d');
        $due = (new \DateTimeImmutable($periodStart))
            ->modify('+1 month')
            ->format('Y-m-20');
        $obligation = $this->obligations->register(
            $this->supplierId,
            'JMHZ25',
            'payroll_run',
            'payroll_run:5',
            $periodStart,
            $periodEnd,
            'regular',
            self::CHANNEL,
            'payroll_run_approved',
            'run:synthetic:' . $this->year . '-' . $this->month . $keySuffix,
            hash('sha256', 'source' . $keySuffix),
            // Podání smí odejít od prvního dne období: test jinak nemá jak se
            // dostat do stavu `submitted`, který je předpokladem storna.
            $periodStart,
            $due,
            'calendar_days',
            'jmhz-corrective-test',
            hash('sha256', 'trigger' . $keySuffix),
            'obligation-jmhz-corrective' . $keySuffix,
            null,
            null,
            null,
            self::ENVIRONMENT,
        );
        $snapshotHash = str_repeat('a', 64);
        $submission = $this->submissions->prepare(
            $this->supplierId,
            $obligation['id'],
            'regular',
            self::CHANNEL,
            $snapshotHash,
            'jmhz-corrective-regular' . $keySuffix,
            null,
            null,
            null,
            self::ENVIRONMENT,
        );
        $part = $this->submissions->addPart(
            $this->supplierId,
            $submission['id'],
            $submission['row_version'],
            'jmhz25:1',
            'JMHZ25',
            'payroll_run:5',
            'jmhz_preparation',
            'jmhz_preparation:1' . $keySuffix,
            $snapshotHash,
        );
        $artifact = $this->submissions->storeArtifact(
            $this->supplierId,
            $submission['id'],
            $part['submission_row_version'],
            $part['id'],
            'outbound_xml',
            'outbound',
            'application/xml',
            $this->frozenPayload($submissionGuid),
            JmhzSchemaCatalog::PACKAGE_KEY,
            'jmhz-controls-test',
            self::CHANNEL,
            'jmhz-corrective-artifact' . $keySuffix,
            null,
        );
        $validated = $this->submissions->transition(
            $this->supplierId,
            $submission['id'],
            $artifact['submission_row_version'],
            'validated',
        );
        $ready = $this->submissions->transition(
            $this->supplierId,
            $submission['id'],
            $validated['row_version'],
            'ready',
        );

        return ['id' => $submission['id'], 'row_version' => $ready['row_version']];
    }

    private function frozenPayload(string $submissionGuid = self::SUBMISSION_GUID): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<jmhz xmlns="' . JmhzSchemaCatalog::NS_PODANI . '"'
            . ' xmlns:form="' . JmhzSchemaCatalog::NS_FORM . '" verze="1.4.3.4">'
            . '<hlavicka>'
            . '<idPodani>' . $submissionGuid . '</idPodani>'
            . '<typPodani>R</typPodani>'
            . '<variabilniSymbol>' . self::VARIABLE_SYMBOL . '</variabilniSymbol>'
            . '<mesic>' . $this->month . '</mesic>'
            . '<rok>' . $this->year . '</rok>'
            . '</hlavicka>'
            . '<formulareOsob><formularOsoby><hlavicka>'
            . '<idFormulare>' . self::FORM_GUID . '</idFormulare>'
            . '<typFormulare>R</typFormulare>'
            . '</hlavicka><form:bezPriznaku><form:identifikace>'
            . '<form:ikMpsv>1234567890</form:ikMpsv>'
            . '<form:idPpv>987654321</form:idPpv>'
            . '</form:identifikace></form:bezPriznaku>'
            . '</formularOsoby><formularOsoby><hlavicka>'
            . '<idFormulare>' . self::SECOND_FORM_GUID . '</idFormulare>'
            . '<typFormulare>R</typFormulare>'
            . '</hlavicka><form:bezPriznaku><form:identifikace>'
            . '<form:ikMpsv>1234567891</form:ikMpsv>'
            . '<form:idPpv>987654322</form:idPpv>'
            . '</form:identifikace></form:bezPriznaku>'
            . '</formularOsoby>'
            . ($this->thirdForm
                ? '<formularOsoby><hlavicka>'
                    . '<idFormulare>' . self::THIRD_FORM_GUID . '</idFormulare>'
                    . '<typFormulare>R</typFormulare>'
                    . '</hlavicka><form:bezPriznaku><form:identifikace>'
                    . '<form:ikMpsv>1234567892</form:ikMpsv>'
                    . '<form:idPpv>987654323</form:idPpv>'
                    . '</form:identifikace></form:bezPriznaku>'
                    . '</formularOsoby>'
                : '')
            . '</formulareOsob></jmhz>';
    }

    private function headerValue(string $xml, string $element): string
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('p', JmhzSchemaCatalog::NS_PODANI);
        $node = $xpath->query('/p:jmhz/p:hlavicka/p:' . $element)->item(0);
        self::assertNotNull($node);

        return trim($node->textContent);
    }
}
