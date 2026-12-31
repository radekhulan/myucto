<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Repository\Payroll\PayrollAccidentInsuranceRateRepository;
use MyInvoice\Repository\Payroll\PayrollInstitutionAccountDeletionRepository;
use MyInvoice\Repository\Payroll\PayrollInstitutionAccountRepository;
use MyInvoice\Repository\Payroll\PayrollPaymentLiabilityRepository;
use MyInvoice\Repository\Payroll\PayrollStatutoryResultRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Payroll\Deadline\PayrollLevyDeadlinePolicy;
use MyInvoice\Service\Payroll\Payment\PayrollInstitutionPaymentTargetResolver;
use MyInvoice\Service\Payroll\Payment\PayrollAccidentInsuranceCalculator;
use MyInvoice\Service\Payroll\Payment\PayrollAccidentInsuranceLiabilityMaterializer;
use MyInvoice\Service\Payroll\Payment\PayrollAccidentInsurancePosting;
use MyInvoice\Service\Payroll\Migration\PayrollTakeoverReader;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentQueryService;
use MyInvoice\Service\Payroll\PayrollHistoricalPeriodService;
use MyInvoice\Service\Payroll\Report\PayrollDimensionCostReportService;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentBatchBuilder;
use MyInvoice\Repository\Payroll\PayrollPaymentBatchRepository;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Payment\IbanValidator;
use MyInvoice\Service\Payment\CzechBankAccountValidator;
use Symfony\Component\Clock\MockClock;
use MyInvoice\Service\Payroll\PayrollProductionGate;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class PayrollAccidentInsuranceLiabilityMaterializerTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private \Psr\Container\ContainerInterface $container;
    private PayrollAccidentInsuranceLiabilityMaterializer $materializer;
    private PayrollAccidentInsuranceRateRepository $rates;
    private int $supplierId;
    private int $actorId;
    private int $officeId;

    protected function setUp(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $this->container = $container;
        $connection = $container->get(Connection::class);
        $sensitiveData = $container->get(PayrollSensitiveData::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(PayrollSensitiveData::class, $sensitiveData);
        $this->db = $connection;
        $pdo = $connection->pdo();
        $source = $pdo->query('SELECT MIN(id) FROM supplier');
        self::assertInstanceOf(\PDOStatement::class, $source);
        $sourceSupplierId = (int) $source->fetchColumn();
        self::assertGreaterThan(0, $sourceSupplierId);
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $this->actorId = $this->createActor($pdo);
        $pdo->prepare(
            'INSERT INTO payroll_module_state
                (supplier_id, status, start_period, activated_by, activated_at)
             VALUES (?, "active", "2026-01-01", ?, NOW())',
        )->execute([$this->supplierId, $this->actorId]);
        $pdo->prepare(
            'INSERT INTO payroll_offices
                (supplier_id, code, name, social_security_variable_symbol,
                 is_active, row_version)
             VALUES (?, "VZOROV", "Syntetická úrazová účtárna", "0012345678", 1, 1)',
        )->execute([$this->supplierId]);
        $this->officeId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_employer_settings
                (supplier_id, default_office_id, social_security_office_code)
             VALUES (?, ?, "P")',
        )->execute([$this->supplierId, $this->officeId]);
        (new PayrollInstitutionAccountRepository(
            $connection,
            $sensitiveData,
            new PayrollInstitutionAccountDeletionRepository(
                $connection,
                new ActivityLogger($connection),
            ),
        ))->create($this->supplierId, [
            'institution_type' => 'statutory_insurance',
            'institution_code' => 'KOOP',
            'institution_name' => 'Syntetická Kooperativa',
            'bank_account' => '1000000005/0100',
            'currency_code' => 'CZK',
            'variable_symbol' => '9988776655',
            'specific_symbol' => null,
            'constant_symbol' => null,
            'valid_from' => '2026-01-01',
            'valid_to' => null,
            'source_kind' => 'official_document',
            'source_reference' => '',
            'verified_on' => '2026-01-05',
        ], $this->actorId);
        $this->rates = new PayrollAccidentInsuranceRateRepository($connection);
        $this->materializer = new PayrollAccidentInsuranceLiabilityMaterializer(
            new PayrollPaymentLiabilityRepository($connection),
            new PayrollStatutoryResultRepository($connection),
            $this->rates,
            new PayrollInstitutionPaymentTargetResolver(
                new PayrollInstitutionAccountRepository(
                    $connection,
                    $sensitiveData,
                    new PayrollInstitutionAccountDeletionRepository(
                        $connection,
                        new ActivityLogger($connection),
                    ),
                ),
            ),
            $sensitiveData,
            $connection,
            new PayrollLevyDeadlinePolicy(),
            new PayrollAccidentInsuranceCalculator(),
            $container->get(PayrollAccidentInsurancePosting::class),
            $container->get(PayrollHistoricalPeriodService::class),
            $container->get(PayrollTakeoverReader::class),
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    public function testMaterializesQuarterlyLiabilityFromThreeMonthsAndAppearsOnPaymentsList(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00);

        // Nekoncový měsíc čtvrtletí je no-op.
        $februaryRevisionId = $this->revisionIdFor('2026-02-01');
        $noop = $this->materializer->materialize(
            $this->supplierId,
            $februaryRevisionId,
            $this->actorId,
        );
        self::assertSame(0, $noop['created_count']);
        self::assertSame([], $noop['liability_ids']);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );
        self::assertSame(1, $result['created_count']);
        self::assertCount(1, $result['liability_ids']);

        $replay = $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );
        self::assertSame(0, $replay['created_count']);
        self::assertSame($result['liability_ids'], $replay['liability_ids']);

        $row = $this->liability($result['liability_ids'][0]);
        self::assertSame('statutory_insurance', $row['liability_kind']);
        self::assertSame('outgoing', $row['direction']);
        self::assertSame('2026-04-30', $row['due_on']);
        // (20 000 + 30 000 + 50 000) Kč × 4,20 ‰ = 420 Kč.
        self::assertSame(42_000, (int) $row['amount_minor']);

        $listed = (new PayrollPaymentQueryService($this->db))
            ->listForPeriod($this->supplierId, '2026-03')['items'];
        $accident = array_values(array_filter(
            $listed,
            static fn (array $item): bool => $item['liability_kind'] === 'statutory_insurance',
        ));
        self::assertCount(1, $accident);
        self::assertSame(42_000, $accident[0]['amount_minor']);
        self::assertSame('2026-04-30', $accident[0]['due_on']);
        self::assertSame('ready', $accident[0]['batch_eligibility']);

        $this->db->pdo()->prepare(
            'INSERT INTO currencies
                (supplier_id, code, label, symbol, name_cs, name_en, decimals,
                 is_active, is_default, account_number, bank_code)
             VALUES (?, "CZK", "Mzdy", "Kč", "Koruna", "Koruna", 2, 1, 1, "2000000018", "0100")',
        )->execute([$this->supplierId]);
        $payerId = (int) $this->db->pdo()->lastInsertId();
        $batch = (new PayrollPaymentBatchBuilder(
            new PayrollPaymentBatchRepository($this->db),
            $this->container->get(PayrollSensitiveData::class),
            $this->container->get(SecretEncryption::class),
            new IbanValidator(),
            new CzechBankAccountValidator(),
            new MockClock('2026-04-15 10:00:00 Europe/Prague'),
            $this->container->get(PayrollProductionGate::class),
        ))->build(
            $this->supplierId,
            'abo',
            "currency:{$payerId}",
            [['liability_id' => $result['liability_ids'][0], 'amount_minor' => 42_000]],
            $this->actorId,
        );
        $item = $this->db->pdo()->query(
            'SELECT item_reference, instruction_ciphertext FROM payroll_payment_items WHERE batch_id = '
            . $batch['batch_id'],
        )->fetch(PDO::FETCH_ASSOC);
        $instruction = json_decode(
            $this->container->get(SecretEncryption::class)->decryptFor(
                (string) $item['instruction_ciphertext'],
                "payroll-payment-item:{$this->supplierId}:{$item['item_reference']}",
            ),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame('9988776655', $instruction['variable_symbol']);
        self::assertSame('Syntetická Kooperativa', $instruction['recipient_name']);
        self::assertSame(42_000, $instruction['amount_minor']);
    }

    /**
     * Pod ročním maximem se oba základy rovnají — tenhle test je kontrolní
     * skupina pro tři následující. Kdyby padl, není chyba v maximu, ale
     * v základu jako takovém.
     */
    public function testBelowAnnualCapBothBasesAgree(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00, 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00, 30_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00, 50_000_00);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );

        // 100 000 Kč × 4,20 ‰ = 420 Kč.
        self::assertSame(42_000, (int) $this->liability($result['liability_ids'][0])['amount_minor']);
    }

    /**
     * Měsíc, ve kterém se maximum překročí: sociální základ se usekne, základ
     * zákonného pojištění zůstává celý. Pojistné proto musí vyjít z vyšší
     * částky — právě tenhle rozdíl se dřív tiše ztrácel.
     */
    public function testMonthThatCrossesAnnualCapUsesUncappedBase(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00, 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00, 30_000_00);
        // Březen: do maxima se vejde jen 10 000 z 50 000.
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00, 10_000_00);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );

        // Ze zastropovaného základu by vyšlo (20+30+10) × 4,20 ‰ = 252 Kč.
        self::assertSame(42_000, (int) $this->liability($result['liability_ids'][0])['amount_minor']);
    }

    /**
     * Měsíce PO překročení maxima. Sociální základ je nulový, ale zaměstnanec
     * se do zákonného pojištění počítá dál celý rok — celé čtvrtletí by jinak
     * vyšlo na minimálních 100 Kč místo skutečného pojistného.
     */
    public function testMonthsAfterCapKeepFullLiabilityBaseEvenWhenSocialBaseIsZero(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-04-01', 60_000_00, 0);
        $this->createMonth('2026-05-01', 60_000_00, 0);
        $juneRevisionId = $this->createMonth('2026-06-01', 60_000_00, 0);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $juneRevisionId,
            $this->actorId,
        );

        // 180 000 Kč × 4,20 ‰ = 756 Kč. Ze zastropovaného základu by zbylo
        // minimální čtvrtletní pojistné 100 Kč.
        self::assertSame(75_600, (int) $this->liability($result['liability_ids'][0])['amount_minor']);
    }

    /**
     * Reset maxima od ledna. Prosincové čtvrtletí jede na useknutém sociálním
     * základu, lednové už zase na plném — a základ zákonného pojištění je
     * v obou stejný, protože roční maximum se ho netýká vůbec.
     */
    public function testAnnualCapResetInJanuaryDoesNotChangeLiabilityBase(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-10-01', 60_000_00, 0);
        $this->createMonth('2026-11-01', 60_000_00, 0);
        $decemberRevisionId = $this->createMonth('2026-12-01', 60_000_00, 0);
        $december = $this->materializer->materialize(
            $this->supplierId,
            $decemberRevisionId,
            $this->actorId,
        );

        $this->createMonth('2027-01-01', 60_000_00, 60_000_00);
        $this->createMonth('2027-02-01', 60_000_00, 60_000_00);
        $marchRevisionId = $this->createMonth('2027-03-01', 60_000_00, 60_000_00);
        $march = $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );

        self::assertSame(
            (int) $this->liability($december['liability_ids'][0])['amount_minor'],
            (int) $this->liability($march['liability_ids'][0])['amount_minor'],
        );
    }

    /**
     * Otisk musí prozradit, kterým pravidlem závazek vznikl. Bez toho by po
     * opravě výkladu nešlo v datech rozeznat čtvrtletí spočtená ze
     * zastropovaného základu od těch správných.
     */
    public function testSourceSnapshotNamesTheLiabilityBaseAndItsSchema(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00, 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00, 30_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00, 10_000_00);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );
        $source = json_decode(
            (string) $this->liability($result['liability_ids'][0])['source_snapshot_json'],
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertSame('payroll-payment-accident-insurance-source.v2', $source['schema_reference']);
        self::assertSame(100_000_00, $source['employer_liability_assessment_base_minor_units']);
        self::assertArrayNotHasKey('assessment_base_minor_units', $source);
    }

    /**
     * Odměna za výkon funkce a příjem společníka do základu zákonného pojištění
     * odpovědnosti nepatří — pojištěni jsou zaměstnanci pro případ pracovního
     * úrazu a nemoci z povolání a Kooperativa je ze základu vylučuje, přestože
     * se za ně sociální pojistné odvádí. Celofiremní součty ve výsledku je
     * obsahují, takže tenhle test zároveň hlídá, že se z nich nebere.
     */
    public function testCorporateBodyRelationshipIsExcludedFromLiabilityBase(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00, 20_000_00, 90_000_00);
        $this->createMonth('2026-02-01', 30_000_00, 30_000_00, 90_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00, 50_000_00, 90_000_00);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );

        // Jen zaměstnanecký vztah: 100 000 Kč × 4,20 ‰ = 420 Kč. S odměnami
        // orgánu by vyšlo 370 000 Kč × 4,20 ‰ = 1 554 Kč.
        self::assertSame(42_000, (int) $this->liability($result['liability_ids'][0])['amount_minor']);
    }

    /**
     * Opravná revize NAD závazkem v aktuálním schématu. Dokud řetěz oprav
     * uznával jen staré schéma, skončila první oprava kteréhokoli nově
     * předepsaného čtvrtletí výjimkou — a to je jediná cesta, jak se rozdíl
     * v pojistném dostane k pojišťovně.
     */
    public function testCorrectionRevisionChainsOnCurrentSourceSchema(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00);
        $first = $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );
        self::assertSame(1, $first['created_count']);

        // Oprava března nahoru: 50 000 → 100 000 Kč, čtvrtletí tedy 150 000 Kč.
        $correctionId = $this->createCorrectionRevision('2026-03-01', $marchRevisionId, 100_000_00);
        $correction = $this->materializer->materialize(
            $this->supplierId,
            $correctionId,
            $this->actorId,
        );

        self::assertSame(1, $correction['created_count']);
        $row = $this->liability($correction['liability_ids'][0]);
        self::assertSame('outgoing', $row['direction']);
        // Doměřuje se jen rozdíl: čtvrtletí ze 100 000 na 150 000 Kč, tedy
        // 630 − 420 = 210 Kč.
        self::assertSame(21_000, (int) $row['amount_minor']);
        self::assertSame($first['liability_ids'][0], (int) $row['previous_liability_id']);
    }

    /**
     * Pojistné si zaměstnavatel počítá sám a pojistitel žádný doklad
     * nevystavuje — předpis do deníku proto musí vzniknout se závazkem.
     * Opravná revize, která pojistné zvýší, předepíše jen rozdíl.
     */
    public function testQuarterlyPremiumIsPostedToTheJournalWithItsCorrection(): void
    {
        $this->makeDoubleEntry();
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00);

        $first = $this->materializer->materialize($this->supplierId, $marchRevisionId, $this->actorId);

        self::assertSame('posted', $first['posting']['status'] ?? null, (string) json_encode($first));
        self::assertSame(
            ['379|credit' => '420.00', '548|debit' => '420.00'],
            $this->journalLines('payroll_accident_insurance', $first['liability_ids'][0]),
        );
        $entryDate = $this->db->pdo()->prepare(
            'SELECT entry_date FROM journal_entries
              WHERE supplier_id = ? AND source_type = "payroll_accident_insurance" AND source_id = ?',
        );
        $entryDate->execute([$this->supplierId, $first['liability_ids'][0]]);
        self::assertSame('2026-03-31', (string) $entryDate->fetchColumn());

        $replay = $this->materializer->materialize($this->supplierId, $marchRevisionId, $this->actorId);
        self::assertSame('already_posted', $replay['posting']['status'] ?? null);

        $correctionId = $this->createCorrectionRevision('2026-03-01', $marchRevisionId, 100_000_00);
        $correction = $this->materializer->materialize($this->supplierId, $correctionId, $this->actorId);
        self::assertSame(
            ['379|credit' => '210.00', '548|debit' => '210.00'],
            $this->journalLines('payroll_accident_insurance', $correction['liability_ids'][0]),
        );
    }

    public function testNonprofitQuarterlyPremiumUsesItsDefaultInsuranceAccount(): void
    {
        $this->db->pdo()->prepare('DELETE FROM payroll_employer_settings WHERE supplier_id = ?')
            ->execute([$this->supplierId]);
        $this->pdoSetAccountingMode('double_entry');
        $framework = new \MyInvoice\Service\Accounting\AccountingFrameworkService(
            $this->db, new \MyInvoice\Repository\AccountingFrameworkRepository($this->db),
        );
        self::assertTrue($framework->adoptCz504BaselineForNewSupplier($this->supplierId));
        (new \MyInvoice\Service\Accounting\ChartOfAccountsSeeder($this->db))->seedForSupplier($this->supplierId);
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00);
        $revisionId = $this->createMonth('2026-03-01', 50_000_00);

        $result = $this->materializer->materialize($this->supplierId, $revisionId, $this->actorId);
        self::assertSame('posted', $result['posting']['status'] ?? null, (string) json_encode($result));
        self::assertSame(
            ['379.400|credit' => '420.00', '525|debit' => '420.00'],
            $this->journalLines('payroll_accident_insurance', $result['liability_ids'][0]),
        );
    }

    /** Daňová evidence deník nemá — závazek vznikne, předpis ne. */
    public function testTaxEvidenceCreatesNoJournalEntry(): void
    {
        $this->pdoSetAccountingMode('tax_evidence');
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00);

        $result = $this->materializer->materialize($this->supplierId, $marchRevisionId, $this->actorId);

        self::assertSame(1, $result['created_count']);
        self::assertSame('not_applicable', $result['posting']['status'] ?? null);
    }

    /**
     * Čtvrtletí předepsané ze zastropovaného základu se nepřepisuje na místě -
     * hláška musí pojmenovat důvod a poslat účetní na opravnou revizi. Obecné
     * "idempotentní replay nesouhlasí" by ji poslalo hledat rozbitý zápis.
     */
    public function testQuarterBuiltOnCappedBaseExplainsItselfInsteadOfGenericReplayError(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00);

        // Závazek v podobě, jakou nesou čtvrtletí předepsaná starým pravidlem.
        // Vkládá se přímo: závazky jsou v databázi neměnné (trigger) a
        // materializér staré schéma už nikdy nezapíše.
        $this->insertCappedBaseLiability($marchRevisionId, '2026-01-01');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/zastropovaného|opravnou revizí/u');
        $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );
    }

    public function testAppliesMinimumQuarterlyPremiumWhenComputedAmountIsLower(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '0.10', '2026-01-01', $this->actorId);
        $this->createMonth('2026-01-01', 1_000_00);
        $this->createMonth('2026-02-01', 1_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 1_000_00);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );

        $row = $this->liability($result['liability_ids'][0]);
        self::assertSame(
            PayrollAccidentInsuranceCalculator::MINIMUM_QUARTERLY_PREMIUM_MINOR,
            (int) $row['amount_minor'],
        );
    }

    public function testFailsClosedWhenAnEarlierMonthOfTheQuarterIsMissing(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        // Leden se záměrně vynechává.
        $this->createMonth('2026-02-01', 30_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/měsíc 1\/2026 nemá schválenou mzdu/u');
        $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );
    }

    /**
     * Rok přechodu: červenec vedl předchozí program, srpen a září MyÚčto.
     * Převzatý červenec nemá revizi a mít nemůže; jeho základ nese převzatá
     * mzda. Dřív tu příprava padala na „čtvrtletí není kompletní".
     */
    public function testTakeoverMonthBeforeStartPeriodContributesTakeoverBase(): void
    {
        $this->setStartPeriod('2026-08-01');
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->insertTakeoverRow('2026-07-01', 'employment', 40_000_00);
        // Jednatel v převzatém měsíci do základu nepatří stejně jako v počítaném.
        $this->insertTakeoverRow('2026-07-01', 'statutory_body', 90_000_00);
        $this->createMonth('2026-08-01', 30_000_00);
        $septemberRevisionId = $this->createMonth('2026-09-01', 50_000_00);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $septemberRevisionId,
            $this->actorId,
        );

        self::assertSame(1, $result['created_count']);
        self::assertSame([], $result['warnings'] ?? []);
        $row = $this->liability($result['liability_ids'][0]);
        // (40 000 + 30 000 + 50 000) Kč × 4,20 ‰ = 504 Kč.
        self::assertSame(50_400, (int) $row['amount_minor']);
        // 31. 10. 2026 je sobota, lhůta se posouvá na pondělí.
        self::assertSame('2026-11-02', $row['due_on']);
        $source = json_decode((string) $row['source_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['2026-07'], $source['takeover_periods']);
        self::assertSame([], $source['takeover_periods_missing_base']);
    }

    /**
     * Převzatý měsíc, ve kterém zaměstnanec pracoval, ale převzatá mzda chybí:
     * závazek vznikne ze zbytku čtvrtletí a nese upozornění, co doplnit.
     */
    public function testTakeoverMonthWithoutBaseCreatesLiabilityWithWarning(): void
    {
        $this->setStartPeriod('2026-08-01');
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createEmployment('employment', '2026-01-01');
        $this->createMonth('2026-08-01', 30_000_00);
        $septemberRevisionId = $this->createMonth('2026-09-01', 50_000_00);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $septemberRevisionId,
            $this->actorId,
        );

        self::assertSame(1, $result['created_count']);
        // (30 000 + 50 000) Kč × 4,20 ‰ = 336 Kč.
        $row = $this->liability($result['liability_ids'][0]);
        self::assertSame(33_600, (int) $row['amount_minor']);
        self::assertCount(1, $result['warnings'] ?? []);
        self::assertStringContainsString('7/2026', $result['warnings'][0]);
        self::assertStringContainsString('převzatých mzdách', $result['warnings'][0]);
        $source = json_decode((string) $row['source_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['2026-07'], $source['takeover_periods_missing_base']);
    }

    /** Před `start_period` firma ještě nikoho nezaměstnávala: nulový základ, bez hlášky. */
    public function testMonthBeforeStartPeriodWithoutEmploymentCountsAsZero(): void
    {
        $this->setStartPeriod('2026-08-01');
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createEmployment('employment', '2026-08-01');
        $this->createMonth('2026-08-01', 30_000_00);
        $septemberRevisionId = $this->createMonth('2026-09-01', 50_000_00);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $septemberRevisionId,
            $this->actorId,
        );

        self::assertSame(33_600, (int) $this->liability($result['liability_ids'][0])['amount_minor']);
        self::assertSame([], $result['warnings'] ?? []);
    }

    /**
     * Firma, která vyplácí jen jednatele: zákonné pojištění odpovědnosti
     * neplatí vůbec. Nesmí vzniknout závazek, chyba ani dotaz na sazbu, kterou
     * taková firma nastavenou nemá.
     */
    public function testCompanyBodyOnlyFirmGetsNoLiabilityAndNoError(): void
    {
        $this->setStartPeriod('2026-08-01');
        $this->createEmployment('statutory_body', '2020-01-01');
        $this->insertTakeoverRow('2026-07-01', 'statutory_body', 90_000_00);
        $this->createMonth('2026-08-01', 0, null, 90_000_00, false);
        $septemberRevisionId = $this->createMonth('2026-09-01', 0, null, 90_000_00, false);

        $result = $this->materializer->materialize(
            $this->supplierId,
            $septemberRevisionId,
            $this->actorId,
        );

        self::assertSame(0, $result['created_count']);
        self::assertSame([], $result['liability_ids']);
        self::assertSame([], $result['warnings'] ?? []);
    }

    /** Měsíc od `start_period` bez schválené revize zůstává chybou. */
    public function testFailsClosedWhenCalculatedMonthAfterStartPeriodIsMissing(): void
    {
        $this->setStartPeriod('2026-07-01');
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->insertTakeoverRow('2026-07-01', 'employment', 40_000_00);
        $septemberRevisionId = $this->createMonth('2026-09-01', 50_000_00);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/měsíc 7\/2026 nemá schválenou mzdu/u');
        $this->materializer->materialize(
            $this->supplierId,
            $septemberRevisionId,
            $this->actorId,
        );
    }

    public function testFailsClosedWhenRateIsNotConfigured(): void
    {
        $this->createMonth('2026-01-01', 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00);
        $marchRevisionId = $this->createMonth('2026-03-01', 50_000_00);

        $this->expectException(\DomainException::class);
        $this->materializer->materialize(
            $this->supplierId,
            $marchRevisionId,
            $this->actorId,
        );
    }

    public function testRateStartingWithinTheQuarterCoversTheFirstEmployees(): void
    {
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-03-01', $this->actorId);
        $this->rates->insert($this->supplierId, 'KOOP', '9.80', '2026-04-01', $this->actorId);
        $this->createMonth('2026-01-01', 20_000_00);
        $this->createMonth('2026-02-01', 30_000_00);
        $march = $this->createMonth('2026-03-01', 50_000_00);
        self::assertTrue($this->materializer->isPending($this->supplierId, '2026-03'));
        self::assertFalse($this->materializer->isPending($this->supplierId, '2026-02'));

        $result = $this->materializer->materialize($this->supplierId, $march, $this->actorId);

        self::assertSame(1, $result['created_count']);
        $amount = $this->db->pdo()->prepare('SELECT amount_minor FROM payroll_payment_liabilities WHERE id = ?');
        $amount->execute([$result['liability_ids'][0]]);
        self::assertSame(420_00, (int) $amount->fetchColumn());
        self::assertFalse($this->materializer->isPending($this->supplierId, '2026-03'));
    }

    /**
     * Náklad 548 se dělí stejným klíčem jako 524: poměrem vyměřovacích základů
     * vztahů a dál podle jejich mzdových dimenzí. Vztah A (33 333,33 Kč měsíčně)
     * je rozdělený 70/30 na dvě střediska, vztah B (16 666,67 Kč) celý na
     * zakázku. Čtvrtletí 150 000 Kč × 4,20 ‰ = 630 Kč; podíl A za měsíc vyjde
     * 139,9999… Kč a haléř dorovná největší zbytek na 140 Kč, B 70 Kč.
     * Závazek 379 zůstává jeden řádek bez dimenzí.
     */
    public function testQuarterlyPremiumIsSplitByEmploymentDimensions(): void
    {
        $this->makeDoubleEntry();
        $dims = $this->createCompanyDimensions();
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createDimensionMonth('2026-01-01', $this->dimensionRelationships($dims, 3_333_333, 1_666_667));
        $this->createDimensionMonth('2026-02-01', $this->dimensionRelationships($dims, 3_333_333, 1_666_667));
        $marchRevisionId = $this->createDimensionMonth(
            '2026-03-01',
            $this->dimensionRelationships($dims, 3_333_333, 1_666_667),
        );

        $result = $this->materializer->materialize($this->supplierId, $marchRevisionId, $this->actorId);

        self::assertSame('posted', $result['posting']['status'] ?? null, (string) json_encode($result));
        $liabilityId = $result['liability_ids'][0];
        self::assertSame(63_000, (int) $this->liability($liabilityId)['amount_minor']);
        // A: 3 × 140 Kč, 70 % S1 = 294 Kč, 30 % S2 = 126 Kč; B: 3 × 70 Kč = 210 Kč na zakázku.
        self::assertSame([
            '379|credit|630.00||',
            "548|debit|126.00|S2|{$dims['str']}:{$dims['s2']}",
            "548|debit|210.00||{$dims['zak']}:{$dims['z1']}",
            "548|debit|294.00|S1|{$dims['str']}:{$dims['s1']}",
        ], $this->detailedJournalLines($liabilityId));

        $report = $this->container->get(PayrollDimensionCostReportService::class)
            ->report($this->supplierId, 2026);
        self::assertTrue($report['enabled']);
        $byValue = [];
        foreach ($report['by_dimension'] as $row) {
            $byValue[$row['code']] = $row['total_minor'];
        }
        ksort($byValue);
        self::assertSame(['S1' => 29_400, 'S2' => 12_600, 'Z1' => 21_000], $byValue);
        self::assertSame(63_000, $report['totals']['insurance_minor']);
        foreach ($report['rows'] as $row) {
            self::assertNotNull($row['employment_id'], 'Pojistné 548 patří pracovnímu vztahu, ne do „nerozděleno".');
        }
    }

    /**
     * Opravný řádek závazku se dělí klíčem opraveného čtvrtletí. Oprava března
     * zvedne základ A na 63 333,33 Kč: čtvrtletí 180 000 Kč, pojistné 756 Kč,
     * doměrek 126 Kč. Už zaúčtovaný předpis se nemění.
     */
    public function testCorrectionDeltaIsSplitByTheCorrectedQuarterKey(): void
    {
        $this->makeDoubleEntry();
        $dims = $this->createCompanyDimensions();
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $this->createDimensionMonth('2026-01-01', $this->dimensionRelationships($dims, 3_333_333, 1_666_667));
        $this->createDimensionMonth('2026-02-01', $this->dimensionRelationships($dims, 3_333_333, 1_666_667));
        $marchRevisionId = $this->createDimensionMonth(
            '2026-03-01',
            $this->dimensionRelationships($dims, 3_333_333, 1_666_667),
        );
        $first = $this->materializer->materialize($this->supplierId, $marchRevisionId, $this->actorId);
        $firstLines = $this->detailedJournalLines($first['liability_ids'][0]);

        $correctionId = $this->createDimensionMonth(
            '2026-03-01',
            $this->dimensionRelationships($dims, 6_333_333, 1_666_667),
            $marchRevisionId,
        );
        $correction = $this->materializer->materialize($this->supplierId, $correctionId, $this->actorId);

        self::assertSame('posted', $correction['posting']['status'] ?? null, (string) json_encode($correction));
        self::assertSame(12_600, (int) $this->liability($correction['liability_ids'][0])['amount_minor']);
        // Jednotky A: 23,33 / 23,33 / 44,33 Kč → S1 16,33 + 16,33 + 31,03; S2 7,00 + 7,00 + 13,30.
        // Jednotky B: 3 × 11,67 Kč (haléř navíc dostaly největší zbytky).
        self::assertSame([
            '379|credit|126.00||',
            "548|debit|27.30|S2|{$dims['str']}:{$dims['s2']}",
            "548|debit|35.01||{$dims['zak']}:{$dims['z1']}",
            "548|debit|63.69|S1|{$dims['str']}:{$dims['s1']}",
        ], $this->detailedJournalLines($correction['liability_ids'][0]));
        self::assertSame($firstLines, $this->detailedJournalLines($first['liability_ids'][0]));
    }

    /**
     * Firma, jejíž vztahy nenesou žádnou mzdovou dimenzi, má předpis bajtově
     * stejný jako dřív: jedna dvojice 548/379, bez střediska a bez dimenzí řádku,
     * i když má víc vztahů a snapshot je zná.
     */
    public function testFirmWithoutDimensionsKeepsTheSinglePairByteForByte(): void
    {
        $this->makeDoubleEntry();
        $this->rates->insert($this->supplierId, 'KOOP', '4.20', '2026-01-01', $this->actorId);
        $plain = [['base' => 3_333_333, 'dimensions' => []], ['base' => 1_666_667, 'dimensions' => []]];
        $this->createDimensionMonth('2026-01-01', $plain);
        $this->createDimensionMonth('2026-02-01', $plain);
        $marchRevisionId = $this->createDimensionMonth('2026-03-01', $plain);

        $result = $this->materializer->materialize($this->supplierId, $marchRevisionId, $this->actorId);

        self::assertSame('posted', $result['posting']['status'] ?? null);
        self::assertSame(['379|credit|630.00||', '548|debit|630.00||'], $this->detailedJournalLines($result['liability_ids'][0]));
        $statement = $this->db->pdo()->prepare(
            'SELECT line.id, account.account_code, line.side, CAST(line.amount AS CHAR) AS amount,
                    line.cost_center, line.project_id
               FROM journal_entries entry
               JOIN journal_entry_lines line ON line.supplier_id = entry.supplier_id AND line.entry_id = entry.id
               JOIN chart_of_accounts account ON account.supplier_id = line.supplier_id AND account.id = line.account_id
              WHERE entry.supplier_id = ? AND entry.source_type = "payroll_accident_insurance" AND entry.source_id = ?
              ORDER BY line.id'
        );
        $statement->execute([$this->supplierId, $result['liability_ids'][0]]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        // Pořadí řádků jako dřív: náklad, pak závazek.
        self::assertSame(
            [['548', 'debit', '630.00', null, null], ['379', 'credit', '630.00', null, null]],
            array_map(static fn (array $row): array => [
                $row['account_code'], $row['side'], $row['amount'], $row['cost_center'], $row['project_id'],
            ], $rows),
        );
    }

    /** @return array{str:int,s1:int,s2:int,zak:int,z1:int} */
    private function createCompanyDimensions(): array
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET dimensions_enabled = 1 WHERE id = ?')->execute([$this->supplierId]);
        $ids = [];
        foreach ([['str', 'STR', 'Středisko', 'cost_center'], ['zak', 'ZAK', 'Zakázka', 'custom']] as [$key, $code, $name, $kind]) {
            $pdo->prepare('INSERT INTO dimension_types (supplier_id, code, name, kind) VALUES (?, ?, ?, ?)')
                ->execute([$this->supplierId, $code, $name, $kind]);
            $ids[$key] = (int) $pdo->lastInsertId();
        }
        foreach ([['s1', 'str', 'S1'], ['s2', 'str', 'S2'], ['z1', 'zak', 'Z1']] as [$key, $typeKey, $code]) {
            $pdo->prepare('INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)')
                ->execute([$ids[$typeKey], $this->supplierId, $code, "Syntetická hodnota {$code}"]);
            $ids[$key] = (int) $pdo->lastInsertId();
        }

        return $ids;
    }

    /**
     * Vztah A rozdělený 70/30 na střediska S1/S2, vztah B celý na zakázku Z1.
     *
     * @param array{str:int,s1:int,s2:int,zak:int,z1:int} $dims
     * @return list<array{base:int,dimensions:list<array<string,mixed>>}>
     */
    private function dimensionRelationships(array $dims, int $baseA, int $baseB): array
    {
        return [
            ['base' => $baseA, 'dimensions' => [
                ['type' => 'cost_center', 'code' => 'S1', 'share_bp' => 7_000,
                 'dimension_type_id' => $dims['str'], 'dimension_value_id' => $dims['s1']],
                ['type' => 'cost_center', 'code' => 'S2', 'share_bp' => 3_000,
                 'dimension_type_id' => $dims['str'], 'dimension_value_id' => $dims['s2']],
            ]],
            ['base' => $baseB, 'dimensions' => [
                ['type' => 'project', 'code' => 'Z1',
                 'dimension_type_id' => $dims['zak'], 'dimension_value_id' => $dims['z1']],
            ]],
        ];
    }

    /**
     * Schválený měsíc s více pracovními vztahy a jejich zmrazenými mzdovými
     * dimenzemi ve vstupním snapshotu revize. S `$previousRevisionId` vznikne
     * opravná revize téhož běhu.
     *
     * @param list<array{base:int,dimensions:list<array<string,mixed>>}> $relationships
     */
    private function createDimensionMonth(string $periodStart, array $relationships, ?int $previousRevisionId = null): int
    {
        $pdo = $this->db->pdo();
        $paymentDate = (new \DateTimeImmutable($periodStart))
            ->modify('+1 month')->modify('10 days')->format('Y-m-d');
        if ($previousRevisionId === null) {
            $pdo->prepare(
                'INSERT INTO payroll_runs
                    (supplier_id, office_id, period_start, payment_date, status, current_revision_no)
                 VALUES (?, ?, ?, ?, "approved", 1)',
            )->execute([$this->supplierId, $this->officeId, $periodStart, $paymentDate]);
            $runId = (int) $pdo->lastInsertId();
            $revisionNo = 1;
        } else {
            $statement = $pdo->prepare(
                'SELECT id, current_revision_no FROM payroll_runs WHERE supplier_id = ? AND period_start = ?',
            );
            $statement->execute([$this->supplierId, $periodStart]);
            $run = $statement->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($run);
            $runId = (int) $run['id'];
            $revisionNo = (int) $run['current_revision_no'] + 1;
        }
        $created = [];
        $people = [];
        foreach ($relationships as $index => $relationship) {
            $ids = $this->createResultEmployment("dimension-{$periodStart}-{$runId}-{$revisionNo}-{$index}", 'employment', $periodStart);
            $created[] = $ids;
            $people[] = [
                'employee' => ['id' => $ids['employee_id']],
                'employments' => [[
                    'employment' => [
                        'id' => $ids['employment_id'],
                        'employee_id' => $ids['employee_id'],
                        'relation_type' => 'employment',
                    ],
                    'inputs' => [],
                    'dimensions' => $relationship['dimensions'],
                ]],
            ];
        }
        $input = json_encode([
            'schema_version' => 'payroll-run-input.v2',
            'supplier_id' => $this->supplierId,
            'period_start' => $periodStart,
            'payment_date' => $paymentDate,
            'office_id' => $this->officeId,
            'people' => $people,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $result = '{"schema_version":"payroll-run-result.v2"}';
        $pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, previous_revision_id,
                 revision_kind, status, schema_version,
                 ruleset_manifest_hash, input_snapshot_json,
                 input_snapshot_hash, result_snapshot_json,
                 result_snapshot_hash, idempotency_key_hash, approved_at)
             VALUES (?, ?, ?, ?, ?, "approved", "payroll-run-input.v2", ?, ?, ?, ?, ?, ?, NOW())',
        )->execute([
            $this->supplierId,
            $runId,
            $revisionNo,
            $previousRevisionId,
            $previousRevisionId === null ? 'regular' : 'correction',
            str_repeat('a', 64),
            $input,
            hash('sha256', $input),
            $result,
            hash('sha256', $result),
            hash('sha256', "synthetic-accident-dimension:{$runId}:{$revisionNo}", true),
        ]);
        $revisionId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE payroll_runs SET current_revision_no = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$revisionNo, $this->supplierId, $runId]);

        $total = array_sum(array_column($relationships, 'base'));
        $this->storeSocialResult($revisionId, $periodStart, $input, [
            'calculation_date' => (new \DateTimeImmutable($periodStart))
                ->modify('last day of this month')->format('Y-m-d'),
            'status' => 'calculated',
            'participating_assessment_base_minor_units' => $total,
            'capped_assessment_base_minor_units' => $total,
            'employee_contribution_minor_units' => 0,
            'employer_contribution_before_discount_minor_units' => 0,
            'part_time_discount_assessment_base_minor_units' => 0,
            'part_time_discount_minor_units' => 0,
            'employer_contribution_minor_units' => 0,
            'issues' => [],
            'ruleset_id' => 'cz-social-2026',
            'ruleset_hash' => str_repeat('b', 64),
        ], array_map(static fn (array $relationship): array => [
            'relationship_id' => 'r-employment',
            'kind' => 'employment',
            'participation' => ['status' => 'participates'],
            'assessment_base_minor_units' => $relationship['base'],
            'capped_assessment_base_minor_units' => $relationship['base'],
        ], $relationships), $created);

        return $revisionId;
    }

    /**
     * Řádky předpisu jako `účet|strana|částka|středisko|typ:hodnota,…`, seřazené.
     *
     * @return list<string>
     */
    private function detailedJournalLines(int $liabilityId): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT account.account_code, line.side, CAST(line.amount AS CHAR) AS amount,
                    COALESCE(line.cost_center, "") AS cost_center,
                    COALESCE((SELECT GROUP_CONCAT(CONCAT(dimension.dimension_type_id, ":", dimension.dimension_value_id)
                                                  ORDER BY dimension.dimension_type_id SEPARATOR ",")
                                FROM journal_entry_line_dimensions dimension
                               WHERE dimension.supplier_id = line.supplier_id AND dimension.line_id = line.id), "") AS dims
               FROM journal_entries entry
               JOIN journal_entry_lines line ON line.supplier_id = entry.supplier_id AND line.entry_id = entry.id
               JOIN chart_of_accounts account ON account.supplier_id = line.supplier_id AND account.id = line.account_id
              WHERE entry.supplier_id = ? AND entry.source_type = "payroll_accident_insurance" AND entry.source_id = ?'
        );
        $statement->execute([$this->supplierId, $liabilityId]);
        $lines = array_map(
            static fn (array $row): string => implode('|', [
                $row['account_code'], $row['side'], $row['amount'], $row['cost_center'], $row['dims'],
            ]),
            $statement->fetchAll(PDO::FETCH_ASSOC),
        );
        sort($lines, SORT_STRING);

        return $lines;
    }

    /**
     * Opravná revize měsíce: nové revision_no, `correction`, ukazatel na
     * předchozí revizi a přepočtený vyměřovací základ. Běh se přepne na novou
     * revizi, protože materializér bere jen tu aktuální schválenou.
     */
    private function createCorrectionRevision(
        string $periodStart,
        int $previousRevisionId,
        int $participatingAssessmentBaseMinor,
    ): int {
        $pdo = $this->db->pdo();
        $statement = $pdo->prepare(
            'SELECT id, payment_date, current_revision_no FROM payroll_runs
              WHERE supplier_id = ? AND period_start = ?',
        );
        $statement->execute([$this->supplierId, $periodStart]);
        $run = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($run);
        $runId = (int) $run['id'];
        $revisionNo = (int) $run['current_revision_no'] + 1;

        $input = json_encode([
            'schema_version' => 'payroll-run-input.v2',
            'supplier_id' => $this->supplierId,
            'period_start' => $periodStart,
            'payment_date' => $run['payment_date'],
            'office_id' => $this->officeId,
            'people' => [],
            'correction_of' => $previousRevisionId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $result = '{"schema_version":"payroll-run-result.v2"}';
        $pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, previous_revision_id,
                 revision_kind, status, schema_version,
                 ruleset_manifest_hash, input_snapshot_json,
                 input_snapshot_hash, result_snapshot_json,
                 result_snapshot_hash, idempotency_key_hash, approved_at)
             VALUES (?, ?, ?, ?, "correction", "approved",
                     "payroll-run-input.v2", ?, ?, ?, ?, ?, ?, NOW())',
        )->execute([
            $this->supplierId,
            $runId,
            $revisionNo,
            $previousRevisionId,
            str_repeat('a', 64),
            $input,
            hash('sha256', $input),
            $result,
            hash('sha256', $result),
            hash('sha256', "synthetic-accident-correction:{$runId}:{$revisionNo}", true),
        ]);
        $revisionId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'UPDATE payroll_runs SET current_revision_no = ?
              WHERE supplier_id = ? AND id = ?',
        )->execute([$revisionNo, $this->supplierId, $runId]);

        $socialResult = [
            'calculation_date' => (new \DateTimeImmutable($periodStart))
                ->modify('last day of this month')->format('Y-m-d'),
            'status' => 'calculated',
            'participating_assessment_base_minor_units' => $participatingAssessmentBaseMinor,
            'capped_assessment_base_minor_units' => $participatingAssessmentBaseMinor,
            'employee_contribution_minor_units' => 0,
            'employer_contribution_before_discount_minor_units' => 0,
            'part_time_discount_assessment_base_minor_units' => 0,
            'part_time_discount_minor_units' => 0,
            'employer_contribution_minor_units' => 0,
            'issues' => [],
            'ruleset_id' => 'cz-social-2026',
            'ruleset_hash' => str_repeat('b', 64),
        ];
        $this->storeSocialResult($revisionId, $periodStart, $input, $socialResult, [[
            'relationship_id' => 'r-employment',
            'kind' => 'employment',
            'participation' => ['status' => 'participates'],
            'assessment_base_minor_units' => $participatingAssessmentBaseMinor,
            'capped_assessment_base_minor_units' => $participatingAssessmentBaseMinor,
        ]]);

        return $revisionId;
    }

    /**
     * Vloží závazek se schématem v1 (zastropovaný základ) rovnou do databáze.
     *
     * @param string $quarterStart první měsíc čtvrtletí
     */
    private function insertCappedBaseLiability(int $revisionId, string $quarterStart): void
    {
        $reference = 'accident-insurance:quarter:' . substr($quarterStart, 0, 7);
        $source = CanonicalJson::encode([
            'schema_reference' => 'payroll-payment-accident-insurance-source.v1',
            'assessment_base_minor_units' => 60_000_00,
            'quarter_start' => $quarterStart,
            'rate_per_mille' => '4.20',
        ]);
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_payment_liabilities
                (supplier_id, revision_id, employee_id, liability_reference,
                 liability_kind, direction, recipient_reference, due_on,
                 currency_code, amount_minor, previous_liability_id,
                 source_snapshot_json, source_snapshot_hash,
                 idempotency_key_hash, created_by)
             VALUES (?, ?, NULL, ?, "statutory_insurance", "outgoing",
                     "institution:KOOP", "2026-04-30", "CZK", 25200, NULL,
                     ?, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $revisionId,
            $reference,
            $source,
            hash('sha256', $source),
            hash('sha256', "synthetic-capped-liability:{$revisionId}", true),
            $this->actorId,
        ]);
    }

    private function revisionIdFor(string $periodStart): int
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT revision.id
               FROM payroll_run_revisions revision
               JOIN payroll_runs run
                 ON run.supplier_id = revision.supplier_id
                AND run.id = revision.run_id
              WHERE revision.supplier_id = ? AND run.period_start = ?',
        );
        $statement->execute([$this->supplierId, $periodStart]);
        $id = $statement->fetchColumn();
        self::assertNotFalse($id);

        return (int) $id;
    }

    /**
     * Oba základy zvlášť. Zákonné pojištění odpovědnosti stojí na
     * `participating_…` (bez ročního maxima podle § 15a), sociální pojištění na
     * `capped_…`. Dokud si je pomocník držel stejné, nemohl žádný test poznat,
     * že materializér bere ten druhý.
     */
    private function createMonth(
        string $periodStart,
        int $participatingAssessmentBaseMinor,
        ?int $cappedAssessmentBaseMinor = null,
        int $corporateBodyAssessmentBaseMinor = 0,
        bool $withEmployment = true,
    ): int {
        $cappedAssessmentBaseMinor ??= $participatingAssessmentBaseMinor;
        $pdo = $this->db->pdo();
        $paymentDate = (new \DateTimeImmutable($periodStart))
            ->modify('+1 month')->modify('10 days')->format('Y-m-d');
        $pdo->prepare(
            'INSERT INTO payroll_runs
                (supplier_id, office_id, period_start, payment_date,
                 status, current_revision_no)
             VALUES (?, ?, ?, ?, "approved", 1)',
        )->execute([$this->supplierId, $this->officeId, $periodStart, $paymentDate]);
        $runId = (int) $pdo->lastInsertId();

        $input = json_encode([
            'schema_version' => 'payroll-run-input.v2',
            'supplier_id' => $this->supplierId,
            'period_start' => $periodStart,
            'payment_date' => $paymentDate,
            'office_id' => $this->officeId,
            'people' => [],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $result = '{"schema_version":"payroll-run-result.v2"}';
        $pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, previous_revision_id,
                 revision_kind, status, schema_version,
                 ruleset_manifest_hash, input_snapshot_json,
                 input_snapshot_hash, result_snapshot_json,
                 result_snapshot_hash, idempotency_key_hash, approved_at)
             VALUES (?, ?, 1, NULL, "regular", "approved",
                     "payroll-run-input.v2", ?, ?, ?, ?, ?, ?, NOW())',
        )->execute([
            $this->supplierId,
            $runId,
            str_repeat('a', 64),
            $input,
            hash('sha256', $input),
            $result,
            hash('sha256', $result),
            hash('sha256', "synthetic-accident-revision:{$runId}", true),
        ]);
        $revisionId = (int) $pdo->lastInsertId();

        $socialResult = [
            'calculation_date' => (new \DateTimeImmutable($periodStart))
                ->modify('last day of this month')->format('Y-m-d'),
            'status' => 'calculated',
            'participating_assessment_base_minor_units' =>
                $participatingAssessmentBaseMinor + $corporateBodyAssessmentBaseMinor,
            'capped_assessment_base_minor_units' =>
                $cappedAssessmentBaseMinor + $corporateBodyAssessmentBaseMinor,
            'employee_contribution_minor_units' => 0,
            'employer_contribution_before_discount_minor_units' => 0,
            'part_time_discount_assessment_base_minor_units' => 0,
            'part_time_discount_minor_units' => 0,
            'employer_contribution_minor_units' => 0,
            'issues' => [],
            'ruleset_id' => 'cz-social-2026',
            'ruleset_hash' => str_repeat('b', 64),
        ];
        // Materializér nesmí brát celofiremní součty výše — sčítá si vztahy
        // sám, aby mohl vynechat corporate_body. Proto tu musí být obojí
        // a odměna orgánu je ZÁMĚRNĚ započtená i v celofiremních číslech.
        $this->storeSocialResult($revisionId, $periodStart, $input, $socialResult, [
            ...($withEmployment ? [[
                'relationship_id' => 'r-employment',
                'kind' => 'employment',
                'participation' => ['status' => 'participates'],
                'assessment_base_minor_units' => $participatingAssessmentBaseMinor,
                'capped_assessment_base_minor_units' => $cappedAssessmentBaseMinor,
            ]] : []),
            ...($corporateBodyAssessmentBaseMinor > 0 ? [[
                'relationship_id' => 'r-corporate-body',
                'kind' => 'corporate_body',
                'participation' => ['status' => 'participates'],
                'assessment_base_minor_units' => $corporateBodyAssessmentBaseMinor,
                'capped_assessment_base_minor_units' => $corporateBodyAssessmentBaseMinor,
            ]] : []),
        ]);

        return $revisionId;
    }

    /**
     * Výsledek sociálního pojištění tak, jak ho ukládá výpočet běhu: celofiremní
     * součty v hlavičce, osoby a vztahy jako samostatné řádky výsledku (každý vztah
     * vlastní osoba a vlastní pracovní vztah revize). Dřívější tvar s osobami
     * přímo v hlavičce výpočet nikdy nevyráběl a materializér na něm svítil zeleně.
     *
     * @param array<string,mixed> $socialResult
     * @param list<array<string,mixed>> $relationships
     *
     * @param list<array{employee_id:int,employment_id:int}> $existing už založené osoby a vztahy (v pořadí `$relationships`)
     */
    private function storeSocialResult(int $revisionId, string $periodStart, string $input, array $socialResult, array $relationships, array $existing = []): void
    {
        $pdo = $this->db->pdo();
        $people = [];
        foreach ($relationships as $index => $relationship) {
            ['employee_id' => $employeeId, 'employment_id' => $employmentId] = $existing[$index]
                ?? $this->createResultEmployment(
                    'result-' . $revisionId . '-' . $index,
                    $relationship['kind'] === 'corporate_body' ? 'statutory_body' : 'employment',
                    $periodStart,
                );
            $pdo->prepare(
                'INSERT INTO payroll_run_persons (supplier_id, revision_id, period_start, employee_id)
                 VALUES (?, ?, ?, ?)',
            )->execute([$this->supplierId, $revisionId, $periodStart, $employeeId]);
            $pdo->prepare(
                'INSERT INTO payroll_run_employments
                    (supplier_id, revision_id, period_start, employee_id, employment_id, input_json, input_hash)
                 VALUES (?, ?, ?, ?, ?, "{}", ?)',
            )->execute([$this->supplierId, $revisionId, $periodStart, $employeeId, $employmentId, hash('sha256', '{}')]);
            $people[] = [
                'employee_id' => $employeeId,
                'result_status' => 'calculated',
                'input_snapshot' => [],
                'result_snapshot' => [],
                'relationships' => [[
                    'employment_id' => $employmentId,
                    'result_status' => 'calculated',
                    'input_snapshot' => [],
                    'result_snapshot' => $relationship,
                ]],
            ];
        }
        (new PayrollStatutoryResultRepository($this->db))->store(
            $this->supplierId,
            $revisionId,
            'social_insurance',
            'payroll-social-result.v1',
            'calculated',
            'cz-social-2026',
            str_repeat('b', 64),
            json_decode($input, true, flags: JSON_THROW_ON_ERROR),
            $socialResult,
            $people,
            $this->actorId,
        );
    }

    /** @return array{employee_id:int,employment_id:int} */
    private function createResultEmployment(string $code, string $relationType, string $periodStart): array
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_employees
                (supplier_id, full_name, taxpayer_type, employment_type,
                 tax_declaration_signed, tax_credit_taxpayer, child_count,
                 monthly_gross, auto_post, is_active)
             VALUES (?, "Syntetická osoba výsledku", "employee", "hpp", 1, 1, 0, 10000, 0, 1)',
        )->execute([$this->supplierId]);
        $employeeId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_employments
                (supplier_id, employee_id, code, relation_type, status, start_date)
             VALUES (?, ?, ?, ?, "active", ?)',
        )->execute([$this->supplierId, $employeeId, $code, $relationType, $periodStart]);

        return ['employee_id' => $employeeId, 'employment_id' => (int) $pdo->lastInsertId()];
    }

    private function setStartPeriod(string $startPeriod): void
    {
        $this->db->pdo()->prepare(
            'UPDATE payroll_module_state SET start_period = ? WHERE supplier_id = ?',
        )->execute([$startPeriod, $this->supplierId]);
    }

    /** Převzatý měsíc jednoho vztahu, jak ho zapisuje import převzatých mezd. */
    private function insertTakeoverRow(string $periodStart, string $relationType, int $socialBaseMinor): void
    {
        $reference = 'synthetic-' . $relationType;
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_migration_reference_totals
                (supplier_id, source, period_start, external_person_ref,
                 external_relationship_ref, relation_type, gross_minor,
                 social_base_minor, health_base_minor)
             VALUES (?, "other", ?, ?, ?, ?, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $periodStart,
            $reference,
            $reference,
            $relationType,
            $socialBaseMinor,
            $socialBaseMinor,
            $socialBaseMinor,
        ]);
    }

    private function createEmployment(string $relationType, string $startDate): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_employees
                (supplier_id, full_name, taxpayer_type, employment_type,
                 tax_declaration_signed, tax_credit_taxpayer, child_count,
                 monthly_gross, auto_post, is_active)
             VALUES (?, "Syntetická úrazová osoba", "employee", "hpp",
                     1, 1, 0, 10000, 0, 1)',
        )->execute([$this->supplierId]);
        $employeeId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_employments
                (supplier_id, employee_id, code, relation_type, status, start_date)
             VALUES (?, ?, ?, ?, "active", ?)',
        )->execute([$this->supplierId, $employeeId, 'accident-' . $relationType, $relationType, $startDate]);
    }

    private function makeDoubleEntry(): void
    {
        $this->pdoSetAccountingMode('double_entry');
        foreach ([['548', 'expense'], ['379', 'liability']] as [$code, $type]) {
            $this->db->pdo()->prepare(
                'INSERT IGNORE INTO chart_of_accounts
                    (supplier_id, account_code, name, account_type, is_active)
                 VALUES (?, ?, ?, ?, 1)',
            )->execute([$this->supplierId, $code, "Účet {$code}", $type]);
        }
    }

    private function pdoSetAccountingMode(string $mode): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO supplier_accounting_modes
                (supplier_id, effective_from, accounting_mode)
             VALUES (?, "2000-01-01", ?)
             ON DUPLICATE KEY UPDATE accounting_mode = VALUES(accounting_mode)',
        )->execute([$this->supplierId, $mode]);
    }

    /** @return array<string,string> `účet|strana` → částka */
    private function journalLines(string $sourceType, int $sourceId): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT account.account_code, line.side, CAST(line.amount AS CHAR) AS amount
               FROM journal_entries entry
               JOIN journal_entry_lines line
                 ON line.supplier_id = entry.supplier_id AND line.entry_id = entry.id
               JOIN chart_of_accounts account
                 ON account.supplier_id = line.supplier_id AND account.id = line.account_id
              WHERE entry.supplier_id = ? AND entry.source_type = ? AND entry.source_id = ?
              ORDER BY account.account_code',
        );
        $statement->execute([$this->supplierId, $sourceType, $sourceId]);
        $lines = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lines["{$row['account_code']}|{$row['side']}"] = (string) $row['amount'];
        }

        return $lines;
    }

    private function createActor(PDO $pdo): int
    {
        $pdo->prepare(
            'INSERT INTO users
                (email, password_hash, name, role, locale, is_active)
             VALUES (?, ?, "Syntetický úrazový uživatel",
                     "accountant", "cs", 1)',
        )->execute([
            'payroll-accident-' . bin2hex(random_bytes(6)) . '@example.invalid',
            '$2y$10$uses.only.synthetic.placeholder.hash00000000000000000',
        ]);

        return (int) $pdo->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function liability(int $id): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_payment_liabilities WHERE supplier_id = ? AND id = ?',
        );
        $statement->execute([$this->supplierId, $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }
}
