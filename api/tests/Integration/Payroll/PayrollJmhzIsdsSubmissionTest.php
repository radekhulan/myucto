<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Action\Submission\IsdsGatewayAction;
use MyInvoice\Action\Submission\SubmissionOutboxAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionTransportAttemptRepository;
use MyInvoice\Repository\Submission\SubmissionChannelCredentialRepository;
use MyInvoice\Repository\Submission\SubmissionInboxRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Payroll\Submission\Isds\PayrollIsdsAgendaCatalog;
use MyInvoice\Service\Payroll\Submission\Isds\PayrollIsdsMessageBuilder;
use MyInvoice\Service\Payroll\Submission\Isds\PayrollIsdsSubmissionService;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzIsdsSubmissionService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzFrozenPayloadReader;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzMonthCompletionService;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzIsdsInboxProcessor;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzProtocolSignatureVerifierInterface;
use MyInvoice\Service\Payroll\Submission\PayrollDispatchCapabilityCatalog;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionDispatchProjection;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionQueueService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionSettlementPolicy;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionSettlementService;
use MyInvoice\Service\Payroll\Submission\PayrollObligationService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionStateMachine;
use MyInvoice\Service\Submission\Channel\Isds\IsdsTransportAvailabilityResolver;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\Channel\InboxMessageHeader;
use MyInvoice\Service\Submission\SubmissionCredentialService;
use MyInvoice\Service\Submission\SubmissionInboxService;
use MyInvoice\Service\Submission\SubmissionOutboxService;
use MyInvoice\Service\Document\ZfoExtractor;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\SyntheticZfoBuilder;
use MyInvoice\Tests\Unit\Payroll\Submission\JmhzTransportSample;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Clock\MockClock;

/**
 * Zařazení zmrazeného JMHZ do fronty podání datovou schránkou.
 *
 * Ověřuje se to, co se nedá ověřit jednotkově: že se podání opravdu propíše do
 * OBECNÉ fronty (a tedy pokračuje existující ruční cestou s doručenkou), že
 * míří na doloženou schránku a že opakované zařazení nevyrobí druhé podání.
 */
#[Group('integration')]
final class PayrollJmhzIsdsSubmissionTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const CHANNEL = 'isds';
    private const GUID = '01912B4C-7A3E-7C21-9F55-0A1B2C3D4E5F';
    private const FORM_GUID = '01912B4C-7A3E-7D02-8811-0A1B2C3D4E60';
    private const VARIABLE_SYMBOL = '1234567890';

    private Connection $db;
    private PayrollObligationService $obligations;
    private PayrollSubmissionService $submissions;
    private SubmissionOutboxService $outboxService;
    private JmhzIsdsSubmissionService $isds;
    private IsdsGatewayAction $gatewayAction;
    private SubmissionOutboxAction $outboxAction;
    private PayrollSubmissionQueueService $queue;
    private int $supplierId;

    protected function setUp(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $connection = $container->get(Connection::class);
        $encryption = $container->get(SecretEncryption::class);
        $outbox = $container->get(SubmissionOutboxService::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(SecretEncryption::class, $encryption);
        self::assertInstanceOf(SubmissionOutboxService::class, $outbox);
        $this->outboxService = $outbox;

        $this->db = $connection;
        $pdo = $connection->pdo();
        $sourceStatement = $pdo->query('SELECT MIN(id) FROM supplier');
        self::assertInstanceOf(\PDOStatement::class, $sourceStatement);
        $source = (int) $sourceStatement->fetchColumn();
        self::assertGreaterThan(0, $source);
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);

        $repository = new PayrollSubmissionRepository($connection);
        $clock = new MockClock('2026-08-04 10:11:12 Europe/Prague');
        $this->obligations = new PayrollObligationService($repository, $clock);
        $this->submissions = new PayrollSubmissionService(
            $repository,
            new PayrollSubmissionStateMachine(),
            $encryption,
            $clock,
        );
        $this->isds = new JmhzIsdsSubmissionService(new PayrollIsdsSubmissionService(
            $repository,
            $this->submissions,
            new SubmissionRecipientRepository($connection),
            $outbox,
        ));
        $this->gatewayAction = $container->get(IsdsGatewayAction::class);
        $this->outboxAction = $container->get(SubmissionOutboxAction::class);
        $this->queue = $container->get(PayrollSubmissionQueueService::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /**
     * Testovací prostředí musí jít do TESTOVACÍ schránky. Kdyby cvičné podání
     * odešlo na `iie254d`, dorazí ČSSZ doopravdy a vzít zpět se nedá.
     */
    public function testEnqueueTargetsTheDocumentedTestBox(): void
    {
        $result = $this->enqueue('a');

        self::assertSame('9tsaf6s', $result['recipient']['box_id']);
        self::assertSame('isds', (string) $result['row']['channel']);
        self::assertSame('JMHZ25', (string) $result['row']['agenda_code']);
    }

    /** Přílohou je zmrazená datová věta beze změny — ne GovTalk, ne zip. */
    public function testAttachmentIsTheFrozenPayload(): void
    {
        $result = $this->enqueue('b');

        self::assertSame('application/xml', $result['attachment']['mime']);
        self::assertSame(
            hash('sha256', $this->payload()),
            $result['attachment']['sha256'],
        );
    }

    /**
     * Spisová značka z fronty je to, co se v ručním režimu opisuje do datové
     * schránky a podle čeho se pak dohledá odpověď — musí se vejít do
     * `dmSenderIdent` a musí se shodovat s tím, co drží fronta.
     */
    public function testSenderIdentComesFromTheQueueAndFitsIsdsLimit(): void
    {
        $result = $this->enqueue('c');

        self::assertSame(
            (string) $result['row']['correlation_reference'],
            $result['sender_ident'],
        );
        self::assertLessThanOrEqual(50, strlen($result['sender_ident']));
    }

    /**
     * Bez zaregistrované a zapnuté odesílací brány je automatický odchod
     * fail-closed a říká to nahlas. Tvrdit opak by uživatele nechalo čekat na
     * odeslání, které nepřijde.
     *
     * Služba se tu staví bez `IsdsGatewayRegistrationService`, což odpovídá
     * nasazení, kde provozovatel bránu ještě nenastavil.
     */
    public function testAutomaticTransportIsHonestlyReportedAsUnavailable(): void
    {
        $result = $this->enqueue('d');

        self::assertFalse($result['transport']['automatic']);
        self::assertSame('manual_upload', $result['transport']['channel']);
        self::assertSame('isds_transport_unavailable', $result['transport']['reason']);
    }

    /**
     * Bez brány, ale s dokladem, že firma má datovou schránku (záznam
     * z Firma → Datová schránka), se dostupnost hlásí jako „po potvrzení
     * v mobilu" — ne jako plné „automaticky", ale ani jako „nejde to".
     */
    public function testMobileKeyIsOfferedOnceCompanyHasADataBoxOnFile(): void
    {
        $credentials = new SubmissionChannelCredentialRepository($this->db);
        $credentials->save($this->supplierId, 'isds', 'test', [
            'label' => 'Testovací schránka',
            'box_id' => 'zzzzzzz',
            // Musí splňovat `chk_submission_credentials_certificate_encrypted`
            // (`SecretEncryption` razítkuje `enc:v1:`/`enc:v2:`) — obsah se v
            // téhle metodě nikdy nedešifruje, takže na skutečném šifrování
            // nezáleží.
            'certificate_ciphertext' => 'enc:v1:synthetic-ciphertext',
            'certificate_passphrase_ciphertext' => null,
            'certificate_fingerprint' => null,
            'certificate_valid_to' => null,
        ], null);

        $repository = new PayrollSubmissionRepository($this->db);
        $isdsWithResolver = new JmhzIsdsSubmissionService(new PayrollIsdsSubmissionService(
            $repository,
            $this->submissions,
            new SubmissionRecipientRepository($this->db),
            $this->outboxService,
            new PayrollIsdsAgendaCatalog(),
            new PayrollIsdsMessageBuilder(),
            new IsdsTransportAvailabilityResolver(
                null,
                new SubmissionCredentialService($credentials, $this->createStub(SecretEncryption::class)),
                null,
            ),
        ));

        $submissionId = $this->frozenSubmission('mobile-key-g');
        $result = $isdsWithResolver->enqueue($this->supplierId, 'test', $submissionId, null);

        self::assertFalse($result['transport']['automatic']);
        self::assertSame('mobile_key', $result['transport']['channel']);
        self::assertNull($result['transport']['reason']);
    }

    /**
     * Volba kanálu nesmí vyrobit druhé podání ani druhý termín — opakované
     * zařazení téhož zmrazeného artefaktu vrátí TÝŽ řádek fronty.
     */
    public function testRepeatedEnqueueDoesNotCreateASecondSubmission(): void
    {
        $submissionId = $this->frozenSubmission('e');

        $first = $this->isds->enqueue($this->supplierId, 'test', $submissionId, null);
        $second = $this->isds->enqueue($this->supplierId, 'test', $submissionId, null);

        self::assertTrue($first['created']);
        self::assertFalse($second['created']);
        self::assertSame($first['outbox_id'], $second['outbox_id']);
    }

    public function testIsdsAndVrepReserveTheSameSubmissionAndCanSwitchAfterKnownFailure(): void
    {
        $submissionId = $this->frozenSubmission('channel-owner');
        $enqueue = fn (): array => $this->isds->enqueue($this->supplierId, 'test', $submissionId, null);
        $first = $enqueue();
        $attempts = new PayrollSubmissionTransportAttemptRepository($this->db);
        $reserve = fn (): array => $attempts->reserveVrep(
            $this->supplierId, 'test', $submissionId, 'vrep_apep',
            1, 'channel-owner:' . $submissionId, $first['attachment']['sha256'], null,
        );
        try {
            $reserve();
            self::fail('Připravená zpráva ISDS musí rezervovat přenos.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('odchozí frontě', $error->getMessage());
        }
        self::assertSame([], $attempts->listForSubmission($this->supplierId, 'test', $submissionId));

        $this->outboxService->cancel($this->supplierId, $first['outbox_id']);
        $this->submissions->adoptDispatchChannel($this->supplierId, $submissionId, 'vrep_apep');
        $reserved = $reserve()['attempt'];
        try {
            $enqueue();
            self::fail('Nejistý pokus VREP musí rezervovat přenos i před potvrzením úřadu.');
        } catch (SubmissionChannelException $error) {
            self::assertSame('payroll_isds_vrep_dispatched', $error->errorCode);
        }

        $attempts->markFailed($reserved['id'], 'jmhz_vrep_unavailable', 'Spojení se neotevřelo.', null, null, $reserved['row_version']);
        $second = $enqueue();
        self::assertTrue($second['created']);
        self::assertNotSame($first['outbox_id'], $second['outbox_id']);
        self::assertSame($second['outbox_id'], $enqueue()['outbox_id']);
    }

    public function testVrepReservationBlocksRetryOfAnOldFailedIsdsMessage(): void
    {
        $submissionId = $this->frozenSubmission('retry-channel-owner');
        $queued = $this->isds->enqueue($this->supplierId, 'test', $submissionId, null);
        $outboxId = $queued['outbox_id'];
        $userId = (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn();
        $outbox = new SubmissionOutboxRepository($this->db);
        $sending = $outbox->claimForSending($this->supplierId, $outboxId, $userId);
        self::assertNotNull($sending);
        $outbox->markFailed($this->supplierId, $outboxId, 'test_preflight_failure', 'Zpráva neopustila aplikaci.', $sending['row_version']);

        $this->submissions->adoptDispatchChannel($this->supplierId, $submissionId, 'vrep_apep');
        $attempts = new PayrollSubmissionTransportAttemptRepository($this->db);
        $attempts->reserveVrep(
            $this->supplierId, 'test', $submissionId, 'vrep_apep',
            1, 'retry-channel-owner:' . $submissionId, $queued['attachment']['sha256'], null,
        );
        $this->expectException(SubmissionChannelException::class);
        $this->expectExceptionMessage('Podání možná doručeno');
        $outbox->claimForSending($this->supplierId, $outboxId, $userId);
    }

    public function testVerificationRequiresBothPermissionsAndMatchesCompanyAndEnvironment(): void
    {
        $queued = $this->enqueue('verify-scope');
        $id = $queued['outbox_id'];
        $pdo = $this->db->pdo();
        $userId = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $otherSupplier = $this->createIsolatedSupplier($pdo, $this->supplierId);
        $repository = new SubmissionOutboxRepository($this->db);
        $claimed = $repository->claimForGatewaySending($this->supplierId, $id, $userId);
        self::assertNotNull($claimed);

        $verify = function (array $permissions, int $supplier, string $environment) use ($id, $userId, $claimed): int {
            $request = (new ServerRequestFactory())->createServerRequest('POST', "/api/submissions/outbox/{$id}/resolve")
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $userId, 'role' => 'accountant'])
                ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
                ->withAttribute('auth.effective_role', new EffectiveRole(2, 'Účetní', 'staff', true, $permissions))
                ->withParsedBody([
                    'environment' => $environment, 'verified_not_sent' => true,
                    'note' => 'Zprávu ani koncept jsem ve správné schránce nenašel.',
                    'row_version' => $claimed['row_version'],
                ]);

            return $this->outboxAction->resolve($request, (new ResponseFactory())->createResponse(), ['id' => (string) $id])->getStatusCode();
        };

        $both = ['settings.signing' => 2, 'payroll.submissions' => 2];
        self::assertSame(403, $verify(['settings.signing' => 2], $this->supplierId, 'test'));
        self::assertSame(403, $verify(['payroll.submissions' => 2], $this->supplierId, 'test'));
        self::assertSame(404, $verify($both, $otherSupplier, 'test'));
        self::assertSame(404, $verify($both, $this->supplierId, 'production'));
        self::assertSame('sending', $repository->find($this->supplierId, $id)['dispatch_state']);
        self::assertSame(200, $verify($both, $this->supplierId, 'test'));
        self::assertSame('verified_not_sent', $repository->find($this->supplierId, $id)['last_error_code']);
        self::assertSame(1, (int) $pdo->query(
            'SELECT COUNT(*) FROM activity_log WHERE action = "submission_outbox_verified_not_sent" AND entity_id = ' . $id,
        )->fetchColumn());
    }

    public function testPayrollChannelWithoutAnAuthoritativeArtifactFailsClosed(): void
    {
        $this->expectException(SubmissionChannelException::class);
        $this->expectExceptionMessage('autoritativní vazbu');
        (new SubmissionOutboxRepository($this->db))->enqueue([
            'supplier_id' => $this->supplierId, 'environment' => 'test', 'channel' => 'isds', 'agenda_code' => 'JMHZ25',
            'recipient_id' => null, 'recipient_box_id' => '9tsaf6s', 'subject' => 'Syntetické JMHZ bez podkladu',
            'artifact_kind' => 'payroll_submission', 'artifact_id' => PHP_INT_MAX, 'artifact_filename' => 'jmhz.xml',
            'artifact_sha256' => str_repeat('a', 64), 'correlation_reference' => 'TEST-NO-PAYROLL-ARTIFACT',
            'created_by' => null,
        ], 'jmhz-without-artifact');
    }

    /**
     * Obsahový výsledek nese JEDINĚ protokol o zpracování, a ten ČSSZ
     * nepečetí — zapečetěná odpověď hlásí `result="OK"` i pro formulář, který
     * cJMHZ následně odmítla kontrolou. Ověřeno na hlášení za 08/2026: podání
     * bylo „částečně přijato" (stav 4), formulář odmítla nepropustná chyba
     * 40244. Dokud aplikace uznávala jen podepsané protokoly, zůstalo podání
     * navždy `submitted` a opravné hlášení nešlo z aplikace sestavit.
     *
     * Důvěru tady nese doručení ze schránky, do které podání odešlo, plus
     * shoda `idPodani`, variabilního symbolu a období se zmrazenou větou.
     */
    public function testDeliveredProcessingProtocolMarksTheRejectedForm(): void
    {
        $submissionId = $this->dispatchedSubmission('inbox-processing', '1752953401');
        $protocol = JmhzTransportSample::processingProtocol(
            self::GUID,
            variableSymbol: self::VARIABLE_SYMBOL,
            failures: [[
                'kod' => '40244',
                'popis' => '(Propustnost: nepropustná) Nebylo-li učiněno prohlášení'
                    . ' poplatníka, nelze vyplnit atribut(y) související s daňovými'
                    . ' slevami a daňovým zvýhodněním. 10306',
                'typChyby' => 'zpracovani',
                'castPodani' => 'form',
                'idFormulare' => self::FORM_GUID,
            ]],
        );
        $zfo = SyntheticZfoBuilder::receivedMessage([[
            'name' => 'JMH-PROTOKOL-O-KOMPLETNOSTI-VS' . self::VARIABLE_SYMBOL . '-2026-07.xml',
            'mime' => 'application/xml',
            'bytes' => $protocol,
            'meta_type' => 'main',
        ]], ['message_id' => 'DM-JMHZ-PROCESSING']);

        $processed = $this->inboxProcessor()->process(
            $this->supplierId,
            'test',
            987655,
            new InboxMessageHeader(
                'DM-JMHZ-PROCESSING',
                '9tsaf6s',
                'Česká správa sociálního zabezpečení',
                // Věc protokolu o kompletnosti dmId NEUVÁDÍ, takže vazbu musí
                // dát obsah přílohy. Bez toho zpráva zůstane nespárovaná.
                'Protokol o kompletnosti podání JMH VS' . self::VARIABLE_SYMBOL
                    . ' 07/2026 - Hlášení je částečně přijato',
                null,
                new \DateTimeImmutable('2026-08-15 09:30:00'),
                null,
            ),
            ['classification' => 'cssz_protocol', 'matched_outbox_id' => null],
            $zfo,
            (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn(),
        );

        self::assertSame(
            'processed',
            $processed['status'],
            json_encode($processed, JSON_THROW_ON_ERROR),
        );
        self::assertSame($submissionId, $processed['submission_id']);
        self::assertSame('partially_accepted', $processed['remote_status']);
        self::assertSame('partially_accepted', $this->submissions->get(
            $this->supplierId,
            $submissionId,
        )['status']);

        $outcomes = (new PayrollSubmissionRepository($this->db))
            ->listJmhzProtocolFormOutcomes(
                $this->supplierId,
                'test',
                (int) $processed['receipt_id'],
            );
        self::assertCount(1, $outcomes);
        self::assertSame(self::FORM_GUID, (string) $outcomes[0]['form_guid']);
        self::assertSame('rejected', (string) $outcomes[0]['remote_status']);
        self::assertSame($submissionId, (int) $outcomes[0]['submission_id']);
    }

    /**
     * Fronta „K odeslání" posílala JMHZ vždy přes VREP a firma bez podpisového
     * certifikátu dostala „není zvolený podpisový certifikát". Bez certifikátu
     * musí jít datovkou — tou TOUŽ cestou jako „Připravit datovou zprávu",
     * takže odpověď ČSSZ se k podání spáruje stejně.
     */
    public function testQueueSendsJmhzWithoutCertificateViaDataBoxAndPairsTheProtocol(): void
    {
        $submissionId = $this->frozenSubmission('queue-isds');
        $listed = null;
        foreach ($this->queue->queue($this->supplierId, 'test', 200, 0)['items'] as $item) {
            if ((int) $item['submission_id'] === $submissionId) {
                $listed = $item;
            }
        }
        self::assertNotNull($listed);
        self::assertTrue($listed['dispatch']['dispatchable']);
        self::assertSame(PayrollDispatchCapabilityCatalog::MODE_ISDS_PAYROLL, $listed['dispatch']['default_mode']);
        self::assertSame([PayrollDispatchCapabilityCatalog::MODE_ISDS_PAYROLL], $listed['dispatch']['modes']);

        $result = $this->queue->dispatch(
            $this->supplierId,
            'test',
            $submissionId,
            'queue-isds-' . bin2hex(random_bytes(6)),
            null,
        );
        self::assertSame(PayrollDispatchCapabilityCatalog::MODE_ISDS_PAYROLL, $result['mode']);
        self::assertIsArray($result['outbox']);

        $outbox = new SubmissionOutboxRepository($this->db);
        $userId = (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn();
        $claimed = $outbox->claimForManualSending($this->supplierId, (int) $result['outbox']['id'], $userId);
        self::assertNotNull($claimed);
        $outbox->markSentManually(
            $this->supplierId,
            (int) $result['outbox']['id'],
            '1752953499',
            new \DateTimeImmutable('2026-08-15 08:00:00'),
            (int) $claimed['row_version'],
        );
        $this->db->pdo()->prepare(
            "INSERT INTO submission_outbox (supplier_id, environment, channel, agenda_code, recipient_box_id,
                subject, artifact_kind, artifact_id, artifact_filename, artifact_sha256,
                idempotency_key_hash, correlation_reference)
             SELECT ?, 'test', 'isds', 'OTHER', '9tsaf6s', 'Syntetická zpráva', 'document', seq,
                'sample.txt', SHA2('synthetic', 256), UNHEX(SHA2(CONCAT(?, ':', seq), 256)), CONCAT(?, '-', seq)
               FROM seq_1_to_101",
        )->execute([$this->supplierId, 'noise:' . $this->supplierId, 'noise-' . $this->supplierId]);
        $zfo = SyntheticZfoBuilder::receivedMessage([[
            'name' => 'JMH-PROTOKOL-O-KOMPLETNOSTI-VS' . self::VARIABLE_SYMBOL . '-2026-07.xml',
            'mime' => 'application/xml',
            'bytes' => JmhzTransportSample::processingProtocol(self::GUID, variableSymbol: self::VARIABLE_SYMBOL),
            'meta_type' => 'main',
        ]], ['message_id' => 'DM-JMHZ-QUEUE']);

        $processed = $this->inboxProcessor()->process(
            $this->supplierId,
            'test',
            987658,
            new InboxMessageHeader(
                'DM-JMHZ-QUEUE',
                '9tsaf6s',
                'Česká správa sociálního zabezpečení',
                'Protokol o kompletnosti podání JMH VS' . self::VARIABLE_SYMBOL . ' 07/2026',
                null,
                new \DateTimeImmutable('2026-08-15 09:30:00'),
                null,
            ),
            ['classification' => 'cssz_protocol', 'matched_outbox_id' => null],
            $zfo,
            $userId,
        );

        self::assertSame('processed', $processed['status'], json_encode($processed, JSON_THROW_ON_ERROR));
        self::assertSame($submissionId, $processed['submission_id']);
    }

    public function testSamePeriodIsdsCandidatesMatchTheExactLocalSendingTime(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Prague');
        try {
            $outbox = new SubmissionOutboxRepository($this->db);
            $userId = (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn();
            $ids = [];
            foreach ([['first', '10:23:32'], ['second', '11:23:32']] as [$suffix, $time]) {
                $id = $this->frozenSubmission('exact-time-' . $suffix, office: 'office:synthetic-' . $suffix);
                $ids[] = $id;
                $queued = $this->isds->enqueue($this->supplierId, 'test', $id, null);
                $claimed = $outbox->claimForManualSending($this->supplierId, (int) $queued['outbox_id'], $userId);
                self::assertNotNull($claimed);
                $outbox->markSentManually($this->supplierId, (int) $queued['outbox_id'], 'DM-JMHZ-' . $suffix,
                    new \DateTimeImmutable('2026-08-04T' . $time . '+02:00'), (int) $claimed['row_version']);
            }
            $result = $this->inboxProcessor()->process($this->supplierId, 'test', 987659,
                new InboxMessageHeader('DM-JMHZ-PROTOCOL-TIMING', '9tsaf6s', 'ČSSZ', 'Protokol JMHZ', null, null, null),
                ['classification' => 'cssz_protocol', 'matched_outbox_id' => null],
                JmhzTransportSample::processingProtocol(self::GUID, variableSymbol: self::VARIABLE_SYMBOL), $userId);
            self::assertSame('processed', $result['status'], json_encode($result, JSON_THROW_ON_ERROR));
            self::assertSame($ids[0], $result['submission_id']);
            self::assertSame('ready', $this->submissions->get($this->supplierId, $ids[1])['status']);
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    /** Výslovně zvolený kanál, který agenda v katalogu nemá, se odmítne. */
    public function testQueueRejectsModeOutsideTheAgendaCatalog(): void
    {
        $submissionId = $this->frozenSubmission('queue-mode');

        $this->expectException(\InvalidArgumentException::class);
        $this->queue->dispatch(
            $this->supplierId,
            'test',
            $submissionId,
            'queue-mode-' . bin2hex(random_bytes(6)),
            null,
            PayrollDispatchCapabilityCatalog::MODE_ISDS_HEALTH,
        );
    }

    /** Protokol vystavený na jiné období se k podání přiřadit nesmí. */
    public function testDeliveredProtocolOfAnotherPeriodIsRefused(): void
    {
        $this->dispatchedSubmission('inbox-period', '1752953402');
        $zfo = SyntheticZfoBuilder::receivedMessage([[
            'name' => 'JMH-PROTOKOL.xml',
            'mime' => 'application/xml',
            'bytes' => JmhzTransportSample::processingProtocol(self::GUID, month: 6),
            'meta_type' => 'main',
        ]], ['message_id' => 'DM-JMHZ-PERIOD']);

        $processed = $this->inboxProcessor()->process(
            $this->supplierId,
            'test',
            987656,
            new InboxMessageHeader(
                'DM-JMHZ-PERIOD',
                '9tsaf6s',
                'Česká správa sociálního zabezpečení',
                'Protokol o kompletnosti podání JMH VS' . self::VARIABLE_SYMBOL . ' 06/2026',
                null,
                new \DateTimeImmutable('2026-08-15 09:30:00'),
                null,
            ),
            ['classification' => 'cssz_protocol', 'matched_outbox_id' => null],
            $zfo,
            null,
        );

        self::assertSame('manual_review', $processed['status']);
        self::assertSame('jmhz_isds_response_unmatched', $processed['code']);
    }

    /**
     * Protokol doručený z JINÉ schránky, než do které podání odešlo, nesmí
     * o podání rozhodnout. Na tom stojí celá důvěra nepodepsaného protokolu.
     */
    public function testDeliveredProtocolFromAnotherBoxIsRefused(): void
    {
        $this->dispatchedSubmission('inbox-box', '1752953403');
        $zfo = SyntheticZfoBuilder::receivedMessage([[
            'name' => 'JMH-PROTOKOL.xml',
            'mime' => 'application/xml',
            'bytes' => JmhzTransportSample::processingProtocol(self::GUID),
            'meta_type' => 'main',
        ]], ['message_id' => 'DM-JMHZ-FOREIGN']);

        $processed = $this->inboxProcessor()->process(
            $this->supplierId,
            'test',
            987657,
            new InboxMessageHeader(
                'DM-JMHZ-FOREIGN',
                'aaaaaaa',
                'Někdo jiný',
                'Protokol o kompletnosti podání JMH VS' . self::VARIABLE_SYMBOL . ' 07/2026',
                null,
                new \DateTimeImmutable('2026-08-15 09:30:00'),
                null,
            ),
            ['classification' => 'cssz_protocol', 'matched_outbox_id' => null],
            $zfo,
            null,
        );

        self::assertSame('manual_review', $processed['status']);
        self::assertSame('jmhz_isds_response_unmatched', $processed['code']);
    }

    public function testVrepCompletenessProtocolLinksTheArchivedMessageWithoutChangingSubmission(): void
    {
        $submissionId = $this->frozenSubmission('vrep-inbox');
        $correlation = 'CID0000000001';
        $this->db->pdo()->prepare(
            "UPDATE payroll_submissions SET channel = 'vrep_apep', correlation_reference = ?,
                    status = 'submitted', submitted_at = '2026-08-15 08:00:00'
              WHERE supplier_id = ? AND id = ?",
        )->execute([$correlation, $this->supplierId, $submissionId]);
        $inbox = new SubmissionInboxRepository($this->db);
        $processor = $this->inboxProcessor();

        foreach ([
            ['matched', '9tsaf6s', self::VARIABLE_SYMBOL, self::GUID, $correlation, 7, true, true],
            ['guid-only', '9tsaf6s', self::VARIABLE_SYMBOL, self::GUID, '', 7, true, true],
            ['archived', '9tsaf6s', self::VARIABLE_SYMBOL, self::GUID, $correlation, 7, false, true],
            ['wrong-sender', 'iie254d', self::VARIABLE_SYMBOL, self::GUID, $correlation, 7, true, false],
            ['wrong-symbol', '9tsaf6s', '9990000001', self::GUID, $correlation, 7, true, false],
            ['wrong-guid', '9tsaf6s', self::VARIABLE_SYMBOL, self::FORM_GUID, $correlation, 7, true, false],
            ['wrong-reference-case', '9tsaf6s', self::VARIABLE_SYMBOL, self::GUID, strtolower($correlation), 7, true, false],
            ['wrong-month', '9tsaf6s', self::VARIABLE_SYMBOL, self::GUID, $correlation, 6, true, false],
            ['manual-upload', '9tsaf6s', self::VARIABLE_SYMBOL, self::GUID, $correlation, 7, false, false],
        ] as [$key, $sender, $symbol, $guid, $reference, $month, $downloaded, $expected]) {
            $externalId = 'DM-JMHZ-VREP-' . $key;
            $subject = 'Protokol o kompletnosti podání JMH';
            $protocol = JmhzTransportSample::processingProtocol(
                $guid, '1', 'Hlášení je zpracováno a je úplné', $symbol, $month,
                correlationId: $reference,
            );
            $zfo = SyntheticZfoBuilder::receivedMessage([[
                'name' => 'Protokol-o-kompletnosti-JMH.xml',
                'mime' => 'application/xml',
                'bytes' => $protocol,
                'meta_type' => 'main',
            ]], ['message_id' => $externalId]);
            $message = $inbox->record([
                'supplier_id' => $this->supplierId,
                'environment' => 'test',
                'channel' => 'isds',
                'external_message_id' => $externalId,
                'sender_box_id' => $sender,
                'sender_name' => 'Česká správa sociálního zabezpečení',
                'subject' => $subject,
                'sender_ident' => null,
                'classification' => 'cssz_protocol',
                'matched_outbox_id' => null,
                'document_id' => null,
                'delivered_at' => '2026-08-15 09:30:00',
                'accepted_at' => null,
                'raw_sha256' => hash('sha256', $zfo),
                'downloaded_via_isds' => $downloaded,
            ]);
            if ($key === 'archived') {
                (new ActivityLogger($this->db))->log(
                    'submission_inbox_message_processed', null, 'submission_inbox_message',
                    (int) $message['id'], supplierId: $this->supplierId,
                );
            }
            $header = new InboxMessageHeader(
                $externalId, $sender, 'Česká správa sociálního zabezpečení', $subject,
                null, new \DateTimeImmutable('2026-08-15 09:30:00'), null,
            );
            $verdict = ['classification' => 'cssz_protocol', 'matched_outbox_id' => null];
            $result = $processor->process($this->supplierId, 'test', (int) $message['id'], $header, $verdict, $zfo, null);
            self::assertSame($expected ? 'processed' : 'manual_review', $result['status'], $key);
            self::assertSame($expected ? $submissionId : null, $result['submission_id'], $key);
            $replayed = $processor->process($this->supplierId, 'test', (int) $message['id'], $header, $verdict, $zfo, null);
            self::assertSame($result, $replayed, $key);
            $stored = $inbox->findById($this->supplierId, (int) $message['id']);
            self::assertNull($stored['matched_outbox_id']);
            self::assertSame($expected ? $submissionId : null, $stored['matched_payroll_submission_id'] ?? null, $key);
        }

        $submission = $this->submissions->get($this->supplierId, $submissionId);
        self::assertSame('vrep_apep', $submission['channel']);
        self::assertSame('submitted', $submission['status']);
        self::assertSame($correlation, $submission['correlation_reference']);
        $messages = $inbox->jmhzProtocolMessages($this->supplierId, 'test', [$submissionId]);
        self::assertEqualsCanonicalizing([
            'DM-JMHZ-VREP-matched', 'DM-JMHZ-VREP-guid-only', 'DM-JMHZ-VREP-archived',
        ], array_column($messages, 'external_message_id'));
        self::assertSame([], $inbox->jmhzProtocolMessages($this->supplierId, 'production', [$submissionId]));
        $stored = \MyInvoice\Tests\Support\PayrollTestContainer::build()->get(SubmissionInboxService::class)
            ->reprocess($this->supplierId, 'test', $messages[0]['message_id'], null);
        self::assertSame('inbox_payroll_vrep_linked', $stored['code']);
        self::assertSame($submissionId, $stored['submission_id']);
        self::assertFalse($stored['linked']);
    }

    public function testCompletenessProtocolDoesNotChooseBetweenTwoSentChannelsWithoutExactEvidence(): void
    {
        $submissionId = $this->frozenSubmission('both-channels');
        $queued = $this->isds->enqueue($this->supplierId, 'test', $submissionId, null);
        $outbox = new SubmissionOutboxRepository($this->db);
        $userId = (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn();
        $claimed = $outbox->claimForManualSending($this->supplierId, (int) $queued['outbox_id'], $userId);
        self::assertNotNull($claimed);
        $outbox->markSentManually($this->supplierId, (int) $queued['outbox_id'], '1752953338',
            new \DateTimeImmutable('2026-08-15 08:00:00'), (int) $claimed['row_version']);
        $this->db->pdo()->prepare(
            "UPDATE payroll_submissions SET channel = 'vrep_apep', correlation_reference = 'CID-DUAL',
                    status = 'submitted', submitted_at = '2026-08-15 08:00:00'
              WHERE supplier_id = ? AND id = ?",
        )->execute([$this->supplierId, $submissionId]);
        $subject = 'Protokol o kompletnosti podání JMH';
        $header = new InboxMessageHeader('DM-JMHZ-DUAL', '9tsaf6s', 'ČSSZ', $subject, null, null, null);
        $protocol = JmhzTransportSample::processingProtocol(
            self::GUID, '1', 'Hlášení je zpracováno a je úplné', self::VARIABLE_SYMBOL, 7, correlationId: '',
        );
        $inbox = new SubmissionInboxRepository($this->db);
        $message = $inbox->record([
            'supplier_id' => $this->supplierId, 'environment' => 'test', 'channel' => 'isds',
            'external_message_id' => $header->externalMessageId, 'sender_box_id' => $header->senderBoxId,
            'sender_name' => 'ČSSZ', 'subject' => $subject, 'sender_ident' => null,
            'classification' => 'cssz_protocol', 'matched_outbox_id' => null, 'document_id' => null,
            'delivered_at' => null, 'accepted_at' => null, 'raw_sha256' => hash('sha256', $protocol),
            'downloaded_via_isds' => true,
        ]);
        $result = $this->inboxProcessor()->process($this->supplierId, 'test', (int) $message['id'], $header,
            ['classification' => 'cssz_protocol', 'matched_outbox_id' => null], $protocol, null);
        self::assertSame('manual_review', $result['status']);
        self::assertSame('jmhz_isds_cross_channel_ambiguous', $result['code']);
        self::assertSame('submitted', $this->submissions->get($this->supplierId, $submissionId)['status']);
        self::assertNull($inbox->findById($this->supplierId, (int) $message['id'])['matched_payroll_submission_id']);
    }

    public function testDownloadedSignedProtocolUpdatesTheExactJmhzSubmission(): void
    {
        $submissionId = $this->frozenSubmission('inbox-protocol', false);
        $draft = $this->submissions->get($this->supplierId, $submissionId);
        $validated = $this->submissions->transition(
            $this->supplierId,
            $submissionId,
            (int) $draft['row_version'],
            'validated',
        );
        $this->submissions->transition(
            $this->supplierId,
            $submissionId,
            (int) $validated['row_version'],
            'ready',
        );
        $queued = $this->isds->enqueue(
            $this->supplierId,
            'test',
            $submissionId,
            null,
        );
        $outbox = new SubmissionOutboxRepository($this->db);
        $userId = (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn();
        $claimed = $outbox->claimForManualSending(
            $this->supplierId,
            (int) $queued['outbox_id'],
            $userId,
        );
        self::assertNotNull($claimed);
        $sentMessageId = '1752953337';
        $outbox->markSentManually(
            $this->supplierId,
            (int) $queued['outbox_id'],
            $sentMessageId,
            new \DateTimeImmutable('2026-08-15 08:00:00'),
            (int) $claimed['row_version'],
        );

        $correlation = 'CID-INBOX-0001';
        $protocol = JmhzTransportSample::partialProtocol(
            correlationId: $correlation,
        );
        $attachmentName = 'ČSSZ_Protokol_o_zpracování_e-Podání_CSSZ_JMHZ-'
            . $correlation . '-' . $sentMessageId . '.xml';
        $zfo = SyntheticZfoBuilder::receivedMessage([[
            'name' => $attachmentName,
            'mime' => 'application/xml',
            'bytes' => $protocol,
            'meta_type' => 'main',
        ]], ['message_id' => 'DM-JMHZ-PROTOCOL']);
        $signatures = new class implements JmhzProtocolSignatureVerifierInterface {
            public function verifiedProtocolXml(string $bytes, string $environment): string
            {
                return $bytes;
            }
        };
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $inbox = new SubmissionInboxRepository($this->db);
        $header = new InboxMessageHeader(
            'DM-JMHZ-PROTOCOL', '9tsaf6s', 'Česká správa sociálního zabezpečení',
            'ČSSZ - Odpověď na e-Podání. [CSSZ_JMHZ-' . $correlation . '-' . $sentMessageId . ']',
            null, new \DateTimeImmutable('2026-08-15 09:00:00'), null,
        );
        $message = $inbox->record([
            'supplier_id' => $this->supplierId, 'environment' => 'test', 'channel' => 'isds',
            'external_message_id' => $header->externalMessageId, 'sender_box_id' => $header->senderBoxId,
            'sender_name' => $header->senderName, 'subject' => $header->subject, 'sender_ident' => null,
            'classification' => 'cssz_protocol', 'matched_outbox_id' => (int) $queued['outbox_id'], 'document_id' => null,
            'delivered_at' => '2026-08-15 09:00:00', 'accepted_at' => null, 'raw_sha256' => hash('sha256', $zfo),
            'downloaded_via_isds' => true,
        ]);
        $processor = new JmhzIsdsInboxProcessor(
            $outbox,
            new PayrollSubmissionRepository($this->db),
            $this->submissions,
            new PayrollSubmissionDispatchProjection(
                new PayrollSubmissionRepository($this->db),
                $this->submissions,
                new NullLogger(),
                new PayrollSubmissionSettlementService(
                    new PayrollSubmissionRepository($this->db),
                    new SubmissionOutboxRepository($this->db),
                    new PayrollSubmissionSettlementPolicy(new PayrollDispatchCapabilityCatalog()),
                ),
            ),
            $this->outboxService,
            new JmhzFrozenPayloadReader(
                new PayrollSubmissionRepository($this->db),
                $this->submissions,
            ),
            new JmhzMonthCompletionService(new PayrollSubmissionRepository($this->db)),
            $container->get(ZfoExtractor::class),
            $signatures,
            $inbox,
        );

        $processed = $processor->process(
            $this->supplierId,
            'test',
            (int) $message['id'],
            $header,
            [
                'classification' => 'cssz_protocol',
                'matched_outbox_id' => (int) $queued['outbox_id'],
            ],
            $zfo,
            $userId,
        );

        self::assertSame(
            'processed',
            $processed['status'],
            json_encode($processed, JSON_THROW_ON_ERROR),
        );
        self::assertSame($submissionId, $processed['submission_id']);
        self::assertSame('accepted', $processed['remote_status']);
        self::assertSame('accepted', $this->submissions->get(
            $this->supplierId,
            $submissionId,
        )['status']);
        self::assertSame('accepted', $outbox->find(
            $this->supplierId,
            (int) $queued['outbox_id'],
        )['acceptance_state']);
        self::assertSame([[
            'submission_id' => $submissionId,
            'message_id' => (int) $message['id'],
            'external_message_id' => 'DM-JMHZ-PROTOCOL',
            'received_at' => '2026-08-15 09:00:00',
        ]], $inbox->jmhzProtocolMessages($this->supplierId, 'test', [$submissionId]));
    }

    /**
     * Číselník je editovatelný, takže se na něj u mzdových údajů nespoléhá
     * slepě: přepsané ID schránky musí podání zastavit, ne ho poslat jinam.
     */
    public function testTamperedRecipientBoxStopsTheSubmission(): void
    {
        $submissionId = $this->frozenSubmission('f');
        $this->db->pdo()->prepare(
            "UPDATE submission_recipients SET isds_box_id = 'aaaaaaa'
              WHERE supplier_id IS NULL AND code = 'cssz_epodani_test'"
        )->execute();

        $this->expectException(SubmissionChannelException::class);
        $this->isds->enqueue($this->supplierId, 'test', $submissionId, null);
    }

    public function testPayrollGatewayPermissionCannotSendANonJmhzOutbox(): void
    {
        $queued = (new SubmissionOutboxRepository($this->db))->enqueue([
            'supplier_id' => $this->supplierId,
            'environment' => 'test',
            'channel' => 'isds',
            'agenda_code' => 'DPH',
            'recipient_id' => null,
            'recipient_box_id' => '9tsaf6s',
            'subject' => 'Syntetické nemzdové podání',
            'artifact_kind' => 'tax_submission',
            'artifact_id' => 1,
            'artifact_filename' => 'synthetic.xml',
            'artifact_sha256' => str_repeat('e', 64),
            'correlation_reference' => 'TEST-DPH-GATEWAY-01',
            'created_by' => null,
        ], 'test-dph-gateway-guard');
        $outboxId = (int) $queued['row']['id'];

        $role = new EffectiveRole(2, 'Mzdová účetní', 'staff', true, [
            'payroll.submissions' => 2,
        ]);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/payroll/submissions/isds-gateway/outbox/' . $outboxId)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 777, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute('auth.effective_role', $role);

        $response = $this->gatewayAction->payrollStart(
            $request,
            (new ResponseFactory())->createResponse(),
            ['id' => (string) $outboxId],
        );
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('payroll_gateway_outbox_forbidden', $body['error']['code'] ?? null);
    }

    // ───────────────────────── příprava ─────────────────────────

    /** @return array<string,mixed> */
    private function enqueue(string $key): array
    {
        return $this->isds->enqueue(
            $this->supplierId,
            'test',
            $this->frozenSubmission($key),
            null,
        );
    }

    /** Zmrazené podání zařazené do fronty a doloženě odeslané datovkou. */
    private function dispatchedSubmission(string $key, string $sentMessageId): int
    {
        $submissionId = $this->frozenSubmission($key, false);
        $draft = $this->submissions->get($this->supplierId, $submissionId);
        $validated = $this->submissions->transition(
            $this->supplierId,
            $submissionId,
            (int) $draft['row_version'],
            'validated',
        );
        $this->submissions->transition(
            $this->supplierId,
            $submissionId,
            (int) $validated['row_version'],
            'ready',
        );
        $queued = $this->isds->enqueue($this->supplierId, 'test', $submissionId, null);
        $outbox = new SubmissionOutboxRepository($this->db);
        $userId = (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn();
        $claimed = $outbox->claimForManualSending(
            $this->supplierId,
            (int) $queued['outbox_id'],
            $userId,
        );
        self::assertNotNull($claimed);
        $outbox->markSentManually(
            $this->supplierId,
            (int) $queued['outbox_id'],
            $sentMessageId,
            new \DateTimeImmutable('2026-08-15 08:00:00'),
            (int) $claimed['row_version'],
        );

        return $submissionId;
    }

    private function inboxProcessor(): JmhzIsdsInboxProcessor
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $signatures = new class implements JmhzProtocolSignatureVerifierInterface {
            public function verifiedProtocolXml(string $bytes, string $environment): string
            {
                return $bytes;
            }
        };

        return new JmhzIsdsInboxProcessor(
            new SubmissionOutboxRepository($this->db),
            new PayrollSubmissionRepository($this->db),
            $this->submissions,
            new PayrollSubmissionDispatchProjection(
                new PayrollSubmissionRepository($this->db),
                $this->submissions,
                new NullLogger(),
                new PayrollSubmissionSettlementService(
                    new PayrollSubmissionRepository($this->db),
                    new SubmissionOutboxRepository($this->db),
                    new PayrollSubmissionSettlementPolicy(new PayrollDispatchCapabilityCatalog()),
                ),
            ),
            $this->outboxService,
            new JmhzFrozenPayloadReader(
                new PayrollSubmissionRepository($this->db),
                $this->submissions,
            ),
            new JmhzMonthCompletionService(new PayrollSubmissionRepository($this->db)),
            $container->get(ZfoExtractor::class),
            $signatures,
            new SubmissionInboxRepository($this->db),
        );
    }

    private function payload(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<jmhz xmlns="http://schemas.cssz.cz/JMHZ/podani/1.0">'
            . '<hlavicka>'
            . '<idPodani>' . self::GUID . '</idPodani>'
            . '<variabilniSymbol>' . self::VARIABLE_SYMBOL . '</variabilniSymbol>'
            . '<mesic>7</mesic><rok>2026</rok><typPodani>R</typPodani>'
            . '</hlavicka>'
            . '<formulareOsob><formularOsoby>'
            . '<hlavicka><idFormulare>' . self::FORM_GUID . '</idFormulare>'
            . '<typFormulare>R</typFormulare></hlavicka>'
            . '<form:cinnostKS xmlns:form="http://schemas.cssz.cz/JMHZ/form/1.0">'
            . '<form:identifikace><form:ikMpsv>1234567890</form:ikMpsv>'
            . '<form:idPpv>4000000000001</form:idPpv></form:identifikace>'
            . '</form:cinnostKS>'
            . '</formularOsoby></formulareOsob>'
            . '</jmhz>';
    }

    private function frozenSubmission(string $key, bool $ready = true, string $office = 'office:synthetic'): int
    {
        $obligation = $this->obligations->register(
            $this->supplierId,
            'JMHZ',
            'office',
            $office,
            '2026-07-01',
            '2026-07-31',
            'regular',
            self::CHANNEL,
            'payroll_run_approved',
            'run:isds:2026-07:' . $key,
            str_repeat('c', 64),
            '2026-08-01',
            '2026-08-20',
            'calendar_days',
            'jmhz-deadline-test',
            str_repeat('d', 64),
            'obligation-jmhz-isds-2026-07-' . $key,
            environment: 'test',
        );
        $submission = $this->submissions->prepare(
            $this->supplierId,
            $obligation['id'],
            'regular',
            self::CHANNEL,
            str_repeat('a', 64),
            'isds-2026-07-' . $key,
            environment: 'test',
        );
        $artifact = $this->submissions->storeArtifact(
            $this->supplierId,
            $submission['id'],
            $submission['row_version'],
            null,
            'outbound_xml',
            'outbound',
            'application/xml',
            $this->payload(),
            '1.4.3',
            null,
            self::CHANNEL,
            'artifact-isds-2026-07-' . $key,
        );
        if ($ready) {
            $validated = $this->submissions->transition(
                $this->supplierId,
                $submission['id'],
                $artifact['submission_row_version'],
                'validated',
            );
            $this->submissions->transition(
                $this->supplierId,
                $submission['id'],
                $validated['row_version'],
                'ready',
            );
        }

        return (int) $submission['id'];
    }
}
