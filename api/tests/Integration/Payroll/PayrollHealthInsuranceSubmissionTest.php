<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use DragonOfMercy\PhpPdf\PdfEditor;
use MyInvoice\Repository\Payroll\PayrollHealthNotificationRepository;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Service\Payroll\Submission\PayrollVerifiedReceipt;
use MyInvoice\Service\Payroll\Submission\PayrollReceiptVerifierInterface;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceIsdsSubmissionService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionAbandonService;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\SubmissionOutboxService;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Repository\Payroll\PayrollStatutoryResultRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSchemaCatalog;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthNotificationDeadlinePolicy;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthNotificationException;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionService;
use MyInvoice\Service\Payroll\Submission\PayrollUnsentSubmissionWithdrawService;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveField;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Smalot\PdfParser\Parser;
use Symfony\Component\Clock\MockClock;

/**
 * Životní cyklus podání přehledu o platbě zdravotní pojišťovně: povinnost →
 * podání → část → artefakt → výhrada nebo připravenost.
 */
#[Group('integration')]
final class PayrollHealthInsuranceSubmissionTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private \DI\Container $container;
    private PayrollSubmissionRepository $repository;
    private HealthInsuranceSubmissionService $service;
    private HealthInsuranceSchemaCatalog $schemas;
    private PayrollSubmissionService $submissions;
    private PayrollSensitiveData $sensitive;
    private int $supplierId;
    private int $revisionId;
    private int $employmentId;
    private int $employeeId;

    protected function setUp(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $db = $container->get(Connection::class);
        if (!$db instanceof Connection) {
            throw new \RuntimeException('Databázové spojení není dostupné.');
        }
        $this->db = $db;
        foreach ([
            'payroll_runs',
            'payroll_run_revisions',
            'payroll_statutory_results',
            'payroll_obligations',
            'payroll_submissions',
            'payroll_submission_artifacts',
            'payroll_person_health_coverage_history',
        ] as $table) {
            if (!$this->db->hasTable($table)) {
                $this->markTestSkipped("Chybí tabulka {$table}.");
            }
        }
        $this->container = $container;
        // Výchozí testy ověřují formáty platné do konce roku 2026, přechod na rok 2027 řeší serviceAt().
        $container->set(ClockInterface::class, new MockClock('2026-12-15 12:00:00 Europe/Prague'));
        $service = $container->get(HealthInsuranceSubmissionService::class);
        $submissions = $container->get(PayrollSubmissionService::class);
        $sensitive = $container->get(PayrollSensitiveData::class);
        if (!$service instanceof HealthInsuranceSubmissionService
            || !$submissions instanceof PayrollSubmissionService
            || !$sensitive instanceof PayrollSensitiveData
        ) {
            throw new \RuntimeException('Služby podání nejsou dostupné.');
        }
        $this->service = $service;
        $this->submissions = $submissions;
        $this->sensitive = $sensitive;
        $this->repository = $container->get(PayrollSubmissionRepository::class);
        $this->schemas = new HealthInsuranceSchemaCatalog();

        $pdo = $this->db->pdo();
        $statement = $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1');
        if ($statement === false) {
            throw new \RuntimeException('Výchozí firmu nelze načíst.');
        }
        $sourceSupplierId = (int) $statement->fetchColumn();
        if ($sourceSupplierId <= 0) {
            $this->markTestSkipped('Chybí výchozí firma.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier(
            $pdo,
            $sourceSupplierId,
        );
        $pdo->prepare(
            'UPDATE supplier
                SET ic = "12345678", company_name = "Syntetický plátce s.r.o.",
                    street = "Zkušební", street_number_pop = "12",
                    zip = "110 00", city = "Praha 1", phone = "+420111222333"
              WHERE id = ?',
        )->execute([$this->supplierId]);
        $employeeId = $this->employee($pdo);
        $this->employeeId = $employeeId;
        $this->employmentId = $this->employment($pdo, $employeeId);
        $this->coverage($pdo, $employeeId);
        $this->identity($pdo, $employeeId, 'Jana', 'Nováková');
        $this->insertIdentifier($pdo, $employeeId, 'birth_number', '9052224321');
        $this->healthInsurerAccount($pdo);
        $this->revisionId = $this->revision($pdo, $employeeId);
        $this->storeResult($employeeId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testEmployerIdentificationSplitsAddressAndPrefersPayrollContact(): void
    {
        /*
         * Formulář pojišťovny má ulici a číslo domu v oddělených polích a ptá
         * se na kontakt kvůli pojistnému. Dokud se do ulice posílal celý adresní
         * řádek, bylo číslo domu na přehledu dvakrát a orientační číslo chybělo
         * úplně; telefon se navíc bral firemní místo mzdového kontaktu.
         */
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE supplier
                SET street = "Dlouhá 1104/36",
                    street_number_pop = "1104", street_number_orient = "36"
              WHERE id = ?',
        )->execute([$this->supplierId]);
        // Nastaveni zamestnavatele je pro izolovanou firmu potreba zalozit;
        // vychozi mzdova uctarna je povinna, proto se doplni take.
        $pdo->prepare(
            'INSERT INTO payroll_offices (supplier_id, code, name, is_active)
             VALUES (?, "HQ", "Sidlo", 1)',
        )->execute([$this->supplierId]);
        $officeId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_employer_settings
                 (supplier_id, default_office_id, payroll_contact_phone)
             VALUES (?, ?, "608123456")
             ON DUPLICATE KEY UPDATE payroll_contact_phone = VALUES(payroll_contact_phone)',
        )->execute([$this->supplierId, $officeId]);

        $identification = (new PayrollHealthNotificationRepository($this->db, null))
            ->findEmployerIdentification($this->supplierId);

        self::assertIsArray($identification);
        self::assertSame('Dlouhá', $identification['street']);
        self::assertSame('1104/36', $identification['house_number']);
        self::assertSame('608123456', $identification['phone']);
    }

    public function testEmployerAddressStaysUntouchedWhenItCarriesNoHouseNumber(): void
    {
        // Adresní řádek bez čísla se nesmí zkracovat odhadem.
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE supplier
                SET street = "Zkušební", street_number_pop = "12",
                    street_number_orient = NULL
              WHERE id = ?',
        )->execute([$this->supplierId]);

        $identification = (new PayrollHealthNotificationRepository($this->db, null))
            ->findEmployerIdentification($this->supplierId);

        self::assertIsArray($identification);
        self::assertSame('Zkušební', $identification['street']);
        self::assertSame('12', $identification['house_number']);
    }

    public function testHouseNumberOnlyInAddressLineIsSplitOff(): void
    {
        // Firma bez čísla v samostatných polích: přehled pojišťovně dřív padal na
        // chybějícím čísle popisném, ačkoli je v adresním řádku.
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE supplier
                SET street = "Zkušební 3070", street_number_pop = NULL,
                    street_number_orient = NULL
              WHERE id = ?',
        )->execute([$this->supplierId]);

        $identification = (new PayrollHealthNotificationRepository($this->db, null))
            ->findEmployerIdentification($this->supplierId);

        self::assertIsArray($identification);
        self::assertSame('Zkušební', $identification['street']);
        self::assertSame('3070', $identification['house_number']);
    }

    public function testCapabilityNamesWhatIsPinnedAndWhatIsNot(): void
    {
        $capability = $this->service->capability($this->supplierId);

        self::assertSame('2026-01-01', $capability['shared_data_message_since']);
        self::assertCount(7, $capability['channels']);
        self::assertFalse($capability['automated_dispatch']['supported']);
        self::assertSame(
            ['205', '207', '213'],
            array_values(array_map(
                'strval',
                array_keys(array_filter(
                    $capability['channels'],
                    static fn (array $channel): bool =>
                        $channel['accepts_shared_data_message'],
                )),
            )),
        );
        self::assertSame(25, $capability['change_codes']['total']);
        // Mapování druh → kód dokládá anotace připnutého XSD, ale jen tam,
        // kde schéma určuje jediný kód; opravy zůstávají otevřené. Přestup
        // má kód podle směru (odcházející „O", přijímající „P").
        self::assertSame(
            [
                'employment_start',
                'employment_end',
                'single_day_employment',
                'insurer_change',
                'maternity_leave_start',
                'parental_leave_start',
                'maternity_or_parental_leave_end',
            ],
            $capability['change_codes']['mapping_from_duty_documented'],
        );
        foreach ($capability['channels'] as $code => $channel) {
            self::assertFalse(
                $channel['automated_dispatch_documented'],
                "Kanál {$code} se nesmí tvářit jako doložený.",
            );
            self::assertNotSame('', $channel['undocumented_reason_code']);
        }
        foreach ($capability['documents'] as $documentType => $document) {
            self::assertMatchesRegularExpression(
                '/^[0-9a-f]{64}$/D',
                $document['schema_sha256'],
                $documentType,
            );
        }
    }

    public function testCapabilityUsesTheSameCompanyOverrideAsDispatch(): void
    {
        (new SubmissionRecipientRepository($this->db))->upsertForSupplier(
            $this->supplierId,
            [
                'code' => 'zp_cpzp_205',
                'name' => 'Firemní příjemce ČPZP',
                'business_id' => '47672234',
                'address' => 'Syntetická firemní adresa',
                'kind' => 'health_insurer',
                'isds_box_id' => 'zzzzzzz',
                'source_url' => null,
                'source_note' => null,
                'is_active' => true,
            ],
            null,
        );

        $channel = $this->service->capability($this->supplierId)['channels']['205'];

        self::assertSame(
            'Firemní příjemce ČPZP',
            $channel['insurer_name'],
        );
        self::assertSame('zzzzzzz', $channel['data_box_id']);
        self::assertSame('company', $channel['recipient_source']);
    }

    /**
     * Povinnost a lhůta vznikají i tehdy, když aplikace podání odeslat neumí.
     */
    public function testEmploymentStartRegistersAnObligationWithAnEightDayDeadline(): void
    {
        $registered = $this->service->registerObligations(
            $this->supplierId,
            'production',
            $this->employmentId,
            '2026-06-30',
        );

        self::assertCount(1, $registered);
        self::assertNull($registered[0]['skipped_reason_code']);
        self::assertGreaterThan(0, $registered[0]['obligation_id']);
        self::assertSame(
            'employment_start',
            $registered[0]['duty']['kind'],
        );
        self::assertSame(
            '2026-03-09',
            $registered[0]['duty']['deadline']['due_on'],
        );

        $row = $this->db->pdo()->prepare(
            'SELECT agenda_code, subject_reference, preferred_channel
               FROM payroll_obligations
              WHERE supplier_id = ? AND id = ?',
        );
        $row->execute([$this->supplierId, $registered[0]['obligation_id']]);
        $obligation = $row->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($obligation);
        self::assertSame('HOZ_2026', $obligation['agenda_code']);
        self::assertSame(
            'employment:' . $this->employmentId,
            $obligation['subject_reference'],
        );
        self::assertSame('health_portal', $obligation['preferred_channel']);
    }

    public function testRegisteringTheSameDutyTwiceIsIdempotent(): void
    {
        $first = $this->service->registerObligations(
            $this->supplierId,
            'production',
            $this->employmentId,
            '2026-06-30',
        );
        $second = $this->service->registerObligations(
            $this->supplierId,
            'production',
            $this->employmentId,
            '2026-06-30',
        );

        self::assertSame(
            $first[0]['obligation_id'],
            $second[0]['obligation_id'],
        );
    }

    public function testPeriodBulkSyncPersistsItsStateAndIsIdempotent(): void
    {
        $before = $this->service->dutiesForPeriod(
            $this->supplierId,
            'production',
            '2026-03',
            ['reported' => true],
        );
        self::assertCount(1, $before['items']);
        self::assertNull($before['items'][0]['obligation_id']);

        $first = $this->service->registerPeriodObligations(
            $this->supplierId,
            'production',
            '2026-03',
        );
        self::assertSame(1, $first['total']);
        self::assertSame(1, $first['created']);

        $after = $this->service->dutiesForPeriod(
            $this->supplierId,
            'production',
            '2026-03',
            ['reported' => true],
        );
        self::assertSame(
            $first['items'][0]['obligation_id'],
            $after['items'][0]['obligation_id'],
        );

        $replay = $this->service->registerPeriodObligations(
            $this->supplierId,
            'production',
            '2026-03',
        );
        self::assertSame(1, $replay['total']);
        self::assertSame(0, $replay['created']);
        self::assertSame(
            $first['items'][0]['obligation_id'],
            $replay['items'][0]['obligation_id'],
        );
    }

    public function testPeriodBulkSyncFailsClosedWhenAnEmploymentIsUnresolved(): void
    {
        $pdo = $this->db->pdo();
        $employeeId = $this->employee($pdo, 'Syntetická osoba bez pojišťovny');
        $this->employment($pdo, $employeeId, 'ZP-2');

        try {
            $this->service->registerPeriodObligations(
                $this->supplierId,
                'production',
                '2026-03',
            );
            self::fail('Neúplný měsíc se nesmí částečně zaevidovat.');
        } catch (HealthNotificationException $e) {
            self::assertSame(
                'zp_period_contains_unresolved_employments',
                $e->errorCode,
            );
        }

        $count = $pdo->prepare(
            'SELECT COUNT(*) FROM payroll_obligations
              WHERE supplier_id = ? AND agenda_code = "HOZ_2026"',
        );
        $count->execute([$this->supplierId]);
        self::assertSame(0, (int) $count->fetchColumn());
    }

    public function testPeriodBulkSyncDoesNotReviveACancelledObligation(): void
    {
        $first = $this->service->registerPeriodObligations(
            $this->supplierId,
            'production',
            '2026-03',
        );
        $this->db->pdo()->prepare(
            'UPDATE payroll_obligations SET status = "cancelled"
              WHERE supplier_id = ? AND id = ?',
        )->execute([
            $this->supplierId,
            $first['items'][0]['obligation_id'],
        ]);

        try {
            $this->service->registerPeriodObligations(
                $this->supplierId,
                'production',
                '2026-03',
            );
            self::fail('Zrušenou povinnost nelze tiše obnovit.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_registered_duty_changed', $e->errorCode);
        }
    }

    public function testPeriodBulkSyncDetectsChangedInsurer(): void
    {
        $this->service->registerPeriodObligations(
            $this->supplierId,
            'production',
            '2026-03',
        );
        $this->db->pdo()->prepare(
            'UPDATE payroll_person_health_coverage_history
                SET insurer_code = "205"
              WHERE supplier_id = ?',
        )->execute([$this->supplierId]);

        try {
            $this->service->registerPeriodObligations(
                $this->supplierId,
                'production',
                '2026-03',
            );
            self::fail('Změna pojišťovny nesmí použít starou povinnost.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_registered_duty_changed', $e->errorCode);
        }
    }

    public function testPeriodBulkSyncSeparatesTestAndProduction(): void
    {
        $test = $this->service->registerPeriodObligations(
            $this->supplierId,
            'test',
            '2026-03',
        );
        $production = $this->service->registerPeriodObligations(
            $this->supplierId,
            'production',
            '2026-03',
        );

        self::assertNotSame(
            $test['items'][0]['obligation_id'],
            $production['items'][0]['obligation_id'],
        );
        self::assertSame(1, $test['created']);
        self::assertSame(1, $production['created']);
    }

    public function testLegacyDutyReplaysWithoutDuplication(): void
    {
        $obligationId = $this->insertLegacyObligation('2026-03-09');

        $individual = $this->service->registerObligations(
            $this->supplierId,
            'production',
            $this->employmentId,
            '2026-06-30',
        );
        $bulk = $this->service->registerPeriodObligations(
            $this->supplierId,
            'production',
            '2026-03',
        );
        self::assertSame($obligationId, $individual[0]['obligation_id']);
        self::assertSame($obligationId, $bulk['items'][0]['obligation_id']);
        self::assertFalse($individual[0]['created']);
        self::assertSame(0, $bulk['created']);
    }

    public function testLegacyDutyWithDifferentStoredDeadlineFailsClosed(): void
    {
        $this->insertLegacyObligation('2026-03-10');

        try {
            $this->service->registerPeriodObligations(
                $this->supplierId,
                'production',
                '2026-03',
            );
            self::fail('Legacy otisk nesmí skrýt změnu uložené lhůty.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_registered_duty_changed', $e->errorCode);
        }
    }

    public function testLegacyDutyWithDifferentDeadlineTriggerFailsClosed(): void
    {
        $this->insertLegacyObligation(
            '2026-03-09',
            str_repeat('d', 64),
        );

        try {
            $this->service->registerPeriodObligations(
                $this->supplierId,
                'production',
                '2026-03',
            );
            self::fail('Lhůta musí navazovat na stejný otisk události.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_registered_duty_changed', $e->errorCode);
        }
    }

    public function testPeriodBulkSyncHandlesFiveHundredEmployees(): void
    {
        $pdo = $this->db->pdo();
        for ($index = 2; $index <= 500; $index++) {
            $employeeId = $this->employee(
                $pdo,
                sprintf('Syntetická osoba ZP %03d', $index),
            );
            $this->employment($pdo, $employeeId, 'ZP-' . $index);
            $this->coverage($pdo, $employeeId);
        }

        $result = $this->service->registerPeriodObligations(
            $this->supplierId,
            'production',
            '2026-03',
        );

        self::assertSame(500, $result['total']);
        self::assertSame(500, $result['created']);
        self::assertCount(500, array_unique(array_column(
            $result['items'],
            'obligation_id',
        )));
        $count = $pdo->prepare(
            'SELECT COUNT(*) AS obligations,
                    COUNT(DISTINCT d.obligation_id) AS deadlines,
                    SUM(d.trigger_event_hash = o.source_event_hash) AS matching
               FROM payroll_obligations o
               JOIN payroll_submission_deadlines d
                 ON d.supplier_id = o.supplier_id
                AND d.environment = o.environment
                AND d.obligation_id = o.id
              WHERE o.supplier_id = ? AND o.agenda_code = "HOZ_2026"',
        );
        $count->execute([$this->supplierId]);
        $counts = $count->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($counts);
        self::assertSame(500, (int) $counts['obligations']);
        self::assertSame(500, (int) $counts['deadlines']);
        self::assertSame(500, (int) $counts['matching']);
    }

    public function testBatchInsertRollsBackWhenLaterChunkFails(): void
    {
        $rows = [];
        for ($index = 1; $index <= 201; $index++) {
            $hashIndex = $index === 201 ? 1 : $index;
            $sourceHash = hash('sha256', 'batch-source-' . $index);
            $rows[] = [
                'supplier_id' => $this->supplierId,
                'environment' => 'test',
                'agenda_code' => 'HOZ_BATCH_TEST',
                'subject_type' => 'employment',
                'subject_reference' => 'employment:' . $index,
                'period_start' => '2026-03-01',
                'period_end' => '2026-03-09',
                'obligation_kind' => 'regular',
                'preferred_channel' => 'health_portal',
                'responsible_user_id' => null,
                'source_event_type' => 'health_batch_test',
                'source_event_reference' => 'health_batch_test:' . $index,
                'source_event_hash' => $sourceHash,
                'request_fingerprint' => hash(
                    'sha256',
                    'batch-request-' . $index,
                ),
                'idempotency_key_hash' => hash(
                    'sha256',
                    'batch-idempotency-' . $hashIndex,
                    true,
                ),
                'created_by' => null,
            ];
        }

        try {
            $this->repository->transaction(function () use ($rows): void {
                $this->repository->insertObligationsBatch($rows);
            });
            self::fail('Kolize ve druhém chunku musí zrušit i první chunk.');
        } catch (\PDOException) {
        }

        $count = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM payroll_obligations
              WHERE supplier_id = ? AND agenda_code = "HOZ_BATCH_TEST"',
        );
        $count->execute([$this->supplierId]);
        self::assertSame(0, (int) $count->fetchColumn());
    }

    /**
     * Jádro řezu: artefakt vznikne a uloží se, ale bez připnutého XSD se
     * podání nesmí označit za ověřené — zůstane v `draft` s blokující
     * výhradou ve fázi `xsd`.
     */
    public function testPaymentOverviewFreezesTheArtefactAndStopsBeforeValidated(): void
    {
        $result = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $this->revisionId,
            '111',
        );

        self::assertTrue($result['created']);
        self::assertSame('PPZ_2026', $result['agenda_code']);
        self::assertSame('2026-06', $result['period']);
        self::assertSame('2026-07-20', $result['deadline']['due_on']);
        self::assertGreaterThan(0, $result['artifact_id']);
        self::assertGreaterThan(0, $result['pdf_artifact_id']);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{64}$/D',
            $result['artifact_sha256'],
        );
        self::assertFalse($result['dispatch']['supported']);

        $bundleAvailable = $this->schemas->isBundleAvailable();
        self::assertSame($bundleAvailable, $result['schema_validated']);
        self::assertSame(
            $bundleAvailable ? 'ready' : 'draft',
            $result['status'],
        );

        // Artefakt je uložený a čitelný bez ohledu na to, jestli XSD je.
        $xml = $this->submissions->artifactBytes(
            $this->supplierId,
            (int) $result['artifact_id'],
        );
        self::assertStringContainsString(
            '<prehledPlatbyZamestnavatele',
            $xml,
        );
        self::assertStringContainsString(
            '<identifikacniCisloPlatce>1234567800</identifikacniCisloPlatce>',
            $xml,
        );
        self::assertStringContainsString(
            '<soucetPojistneho>1350</soucetPojistneho>',
            $xml,
        );
        self::assertSame(
            $result['artifact_sha256'],
            hash('sha256', $xml),
        );
        $pdf = $this->submissions->artifactBytes(
            $this->supplierId,
            (int) $result['pdf_artifact_id'],
        );
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertSame(
            $result['pdf_artifact_sha256'],
            hash('sha256', $pdf),
        );
        // Hotový tiskopis je PLOCHÝ dokument: hodnoty se kreslí, nezapisují se
        // do formulářových polí. Vložené písmo tiskopisu je WinAnsi a neumí
        // č ď ě ň ř ť ů, takže zápis do pole by diakritiku tiše nahradil
        // otazníky a kontrola přes uloženou hodnotu by to nepoznala. Ověřuje se
        // proto text VYTĚŽENÝ z výsledku, ne obsah polí.
        self::assertSame([], PdfEditor::fromBytes($pdf)->formFields());

        $printed = (new Parser())->parseContent($pdf)->getText();
        foreach ([
            'Syntetický plátce s.r.o.',
            'Praha 1',
            '1234567800',
            // PSČ i částky se na tiskopis tisknou v podobě, jakou dává portál
            // pojišťovny — s mezerou. Slepené `11000` a `10000` by jejich
            // čtečka vidět neměla.
            '110 00',
            '10 000',
            '1 350',
            '06/2026',
        ] as $expected) {
            self::assertStringContainsString($expected, $printed);
        }
        self::assertStringNotContainsString('?', $printed);

        if (!$bundleAvailable) {
            $issues = $this->db->pdo()->prepare(
                'SELECT severity, validation_stage, issue_code
                   FROM payroll_submission_issues
                  WHERE supplier_id = ? AND submission_id = ?',
            );
            $issues->execute([
                $this->supplierId,
                $result['submission_id'],
            ]);
            $issue = $issues->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray(
                $issue,
                'Chybějící XSD musí zůstat zapsané jako výhrada.',
            );
            self::assertSame('blocker', $issue['severity']);
            self::assertSame('xsd', $issue['validation_stage']);
            self::assertSame(
                'zp_schema_bundle_missing',
                $issue['issue_code'],
            );
        }
    }

    /**
     * E-přepážka ČPZP odmítne přehled za budoucí období (klíč `invalidDates`),
     * běžný měsíc povolí. Přehled za červen 2026 tedy v květnu nevznikne ani
     * jako soubor ke stažení, v červnu už ano.
     */
    public function testPaymentOverviewForFutureMonthIsRefusedButCurrentMonthPasses(): void
    {
        try {
            $this->serviceAt('2026-05-20 12:00:00')->paymentOverviewDownload(
                $this->supplierId,
                $this->revisionId,
                '111',
            );
            self::fail('Přehled za budoucí měsíc nesmí vzniknout.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_period_in_future', $e->errorCode);
        }
        try {
            $this->serviceAt('2026-05-20 12:00:00')->preparePaymentOverview(
                $this->supplierId,
                'production',
                $this->revisionId,
                '111',
            );
            self::fail('Přehled za budoucí měsíc nesmí vzniknout.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_period_in_future', $e->errorCode);
        }

        $download = $this->serviceAt('2026-06-10 12:00:00')
            ->paymentOverviewDownload($this->supplierId, $this->revisionId, '111');
        self::assertSame('text_pdf', $download['format']);
        self::assertStringStartsWith('%PDF-', $download['bytes']);
    }

    /** VZP dostane datovou schránkou dál PDF, XML 11.0 je připravené pro VZP Point. */
    public function testVzpOverviewUsesVersion11FromJanuaryEvenForAnEarlierPeriod(): void
    {
        $december = $this->serviceAt('2026-12-31 23:59:59 Europe/Prague');
        self::assertSame(
            'text_pdf',
            $december->paymentOverviewDownload($this->supplierId, $this->revisionId, '111')['format'],
        );
        $legacy = $december->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        $legacyPdf = $this->submissions->artifactBytes($this->supplierId, $legacy['pdf_artifact_id']);
        $this->container->get(PayrollUnsentSubmissionWithdrawService::class)->withdraw(
            $this->supplierId, 'production', $legacy['submission_id'], $legacy['row_version'],
            'Nahrazení neodeslané prosincové přípravy lednovým formátem.',
        );
        $service = $this->serviceAt('2027-01-01 00:00:00 Europe/Prague');
        $download = $service->paymentOverviewDownload(
            $this->supplierId,
            $this->revisionId,
            '111',
        );
        self::assertSame('text_pdf', $download['format']);
        self::assertStringStartsWith('%PDF-', $download['bytes']);

        $prepared = $service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $this->revisionId,
            '111',
        );
        self::assertTrue($prepared['created']);
        self::assertTrue($prepared['schema_validated']);
        $artifact = $this->repository->findArtifact($this->supplierId, $prepared['artifact_id']);
        self::assertNotNull($artifact);
        self::assertNull($artifact['catalog_version']);
        self::assertSame(HealthInsuranceSchemaCatalog::VZP_PPZ_XSD_VERSION, $artifact['xsd_version']);
        $xml = $this->submissions->artifactBytes($this->supplierId, $prepared['artifact_id']);
        self::assertStringContainsString('xmlns="http://vzp.cz/prehledPlatbyZamestnavatele/11"', $xml);
        self::assertStringContainsString('<rokHlaseni>2026</rokHlaseni>', $xml);
        self::assertStringContainsString('<kodZdravotniPojistovny>111</kodZdravotniPojistovny>', $xml);
        self::assertSame($legacyPdf, $this->submissions->artifactBytes($this->supplierId, $legacy['pdf_artifact_id']));
    }

    private function serviceAt(string $now): HealthInsuranceSubmissionService
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $container->set(Connection::class, $this->db);
        $container->set(ClockInterface::class, new MockClock($now));
        $service = $container->get(HealthInsuranceSubmissionService::class);
        self::assertInstanceOf(HealthInsuranceSubmissionService::class, $service);

        return $service;
    }

    public function testOzpOverviewUsesVersion11ForNewPreparationsAndKeepsArchivedXml(): void
    {
        $pdo = $this->db->pdo();
        $this->revisionId = $this->revision($pdo, $this->employeeId, '2026-07-01');
        $this->storeResult($this->employeeId, '207', '2026-07-31');
        $this->healthInsurerAccount($pdo, '207');
        $before = $this->serviceAt('2026-12-31 23:59:59 Europe/Prague');
        $after = $this->serviceAt('2027-01-01 00:00:00 Europe/Prague');
        $legacy = $before->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '207');
        $legacyXml = $this->submissions->artifactBytes($this->supplierId, $legacy['artifact_id']);
        self::assertTrue($legacy['schema_validated']);
        self::assertStringContainsString('xmlns="http://xmlns.vzp.cz/PrehledPlatbyZamestnavatele/v1"', $legacyXml);
        $this->container->get(PayrollUnsentSubmissionWithdrawService::class)->withdraw(
            $this->supplierId, 'production', $legacy['submission_id'], $legacy['row_version'],
            'Nahrazení neodeslané prosincové přípravy lednovým formátem.',
        );

        $download = $after->paymentOverviewDownload($this->supplierId, $this->revisionId, '207');
        $fresh = $after->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '207');
        $artifact = $this->repository->findArtifact($this->supplierId, $fresh['artifact_id']);

        self::assertTrue($fresh['schema_validated']);
        self::assertNotSame($legacy['submission_id'], $fresh['submission_id']);
        self::assertSame('xml', $download['format']);
        self::assertStringContainsString('xmlns="http://vzp.cz/prehledPlatbyZamestnavatele/11"', $download['bytes']);
        self::assertStringContainsString('<kodZdravotniPojistovny>207</kodZdravotniPojistovny>', $download['bytes']);
        self::assertStringContainsString('<rokHlaseni>2026</rokHlaseni>', $download['bytes']);
        self::assertSame(HealthInsuranceSchemaCatalog::VZP_PPZ_XSD_VERSION, $artifact['xsd_version']);
        self::assertSame($download['sha256'], $artifact['artifact_sha256']);
        self::assertSame($legacyXml, $this->submissions->artifactBytes($this->supplierId, $legacy['artifact_id']));
    }

    /** @return iterable<string,array{string,string}> */
    public static function filedOverviewStatuses(): iterable
    {
        yield 'VZP odesláno' => ['111', 'submitted'];
        yield 'VZP přijato' => ['111', 'accepted'];
        yield 'OZP odesláno' => ['207', 'submitted'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('filedOverviewStatuses')]
    public function testFiledOverviewIsNeverRegisteredAgainAfterTheFormatChange(string $insurer, string $status): void
    {
        $this->useOverviewInsurer($insurer);
        $sent = $this->serviceAt('2026-12-31 12:00:00 Europe/Prague')
            ->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, $insurer);
        $this->markFiled($sent['submission_id'], $status);
        $artifactId = $insurer === '111' ? $sent['pdf_artifact_id'] : $sent['artifact_id'];
        $original = $this->submissions->artifactBytes($this->supplierId, $artifactId);

        $january = $this->serviceAt('2027-01-05 12:00:00 Europe/Prague');
        $again = $january->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, $insurer);
        $download = $january->paymentOverviewDownload($this->supplierId, $this->revisionId, $insurer);

        self::assertFalse($again['created']);
        self::assertSame($sent['submission_id'], $again['submission_id']);
        self::assertSame($status, $again['status']);
        self::assertSame($insurer === '111' ? 'text_pdf' : 'xml', $again['attachment_format']);
        self::assertSame($again['attachment_format'], $download['format']);
        self::assertSame($original, $download['bytes']);
        self::assertSame(hash('sha256', $original), $download['sha256']);
        self::assertSame([$status], $this->overviewStatuses());
    }

    public function testExternallyFiledOverviewIsNotReplacedByANewPreparation(): void
    {
        $sent = $this->serviceAt('2026-12-31 12:00:00 Europe/Prague')
            ->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        $this->db->pdo()->prepare(
            'UPDATE payroll_obligations SET status = "fulfilled", row_version = row_version + 1
              WHERE supplier_id = ? AND id = ?',
        )->execute([$this->supplierId, $sent['obligation_id']]);

        $again = $this->serviceAt('2027-01-05 12:00:00 Europe/Prague')
            ->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');

        self::assertSame($sent['submission_id'], $again['submission_id']);
        self::assertSame(['ready'], $this->overviewStatuses());
    }

    public function testUnsentOverviewInTheOldFormatIsReplacedByOnePreparation(): void
    {
        $december = $this->serviceAt('2026-12-31 12:00:00 Europe/Prague');
        $january = $this->serviceAt('2027-01-05 12:00:00 Europe/Prague');
        $old = $december->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        $fresh = $january->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        $replay = $january->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');

        self::assertTrue($fresh['created']);
        self::assertSame('ready', $fresh['status']);
        self::assertSame('text_pdf', $fresh['attachment_format']);
        self::assertNotSame($old['submission_id'], $fresh['submission_id']);
        self::assertSame($fresh['submission_id'], $replay['submission_id']);
        self::assertSame(['cancelled_in_time', 'ready'], $this->overviewStatuses());
    }

    public function testCorrectiveOverviewStillFollowsAFiledOneAfterTheFormatChange(): void
    {
        $december = $this->serviceAt('2026-12-31 12:00:00 Europe/Prague');
        $january = $this->serviceAt('2027-01-05 12:00:00 Europe/Prague');
        $regular = $december->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        $this->markFiled($regular['submission_id'], 'accepted');
        $this->revisionId = $this->correctionRevision();
        $this->storeResult($this->employeeId);

        $old = $december->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        $correction = $january->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        self::assertTrue($correction['created']);
        self::assertNotSame($old['submission_id'], $correction['submission_id']);
        $submission = $this->repository->findSubmission($this->supplierId, $correction['submission_id']);
        self::assertSame('correction', $submission['submission_kind']);
        self::assertSame($regular['submission_id'], $submission['corrects_submission_id']);
        self::assertStringContainsString(
            '<typPrehledu>opravny</typPrehledu>',
            $this->submissions->artifactBytes($this->supplierId, $correction['artifact_id']),
        );
        self::assertSame(['accepted', 'cancelled_in_time', 'ready'], $this->overviewStatuses());

        $this->markFiled($correction['submission_id'], 'submitted');
        self::assertSame(
            $correction['submission_id'],
            $december->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111')['submission_id'],
        );
    }

    /**
     * Životní cyklus PPZ a HOZ: ke každému stavu patří povolená akce vedoucí
     * k novému odeslání, nebo důvod, proč není. Kanál VREP tyto agendy nemají,
     * proto u nich nevzniká ani pokus ve stavu `prepared` či `expired`.
     *
     * @return iterable<string,array{0:string,1:string,2:?string,3?:string}>
     */
    public static function healthLifecycle(): iterable
    {
        $filed = 'Pojišťovna podání má; změnu nese opravný přehled nebo opravné HOZ, druhé odeslání by byla duplicita.';
        foreach (['PPZ', 'HOZ'] as $agenda) {
            yield "{$agenda} ready" => [$agenda, 'ready', 'send'];
            yield "{$agenda} ready ve starém formátu" => [$agenda, 'ready_old_format', 'prepare_again'];
            yield "{$agenda} ready po zrušení přípravy" => [$agenda, 'ready', 'withdraw_and_prepare_again'];
            yield "{$agenda} prepared ve frontě" => [$agenda, 'queued', 'cancel_message'];
            yield "{$agenda} prepared ve frontě ve starém formátu" => [$agenda, 'queued_old_format', 'cancel_and_prepare_again'];
            yield "{$agenda} failed" => [$agenda, 'failed', 'retry_message'];
            yield "{$agenda} failed ve starém formátu" => [$agenda, 'failed_old_format', 'withdraw_and_prepare_again'];
            yield "{$agenda} submitted" => [$agenda, 'submitted', null, $filed];
            yield "{$agenda} submitted po změně formátu" => [$agenda, 'submitted_old_format', null, $filed];
            yield "{$agenda} rejected" => [$agenda, 'rejected', 'abandon'];
            yield "{$agenda} rejected ve starém formátu" => [$agenda, 'rejected_old_format', 'abandon_and_prepare_again'];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('healthLifecycle')]
    public function testEveryHealthLifecycleStateHasAWayToSendAgainOrAReason(
        string $agenda,
        string $state,
        ?string $action,
        string $reason = '',
    ): void {
        $oldFormat = str_ends_with($state, '_old_format');
        $state = str_replace('_old_format', '', $state);
        $clock = new MockClock($oldFormat ? '2026-12-30 12:00:00 Europe/Prague' : '2027-01-05 12:00:00 Europe/Prague');
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $container->set(Connection::class, $this->db);
        $container->set(ClockInterface::class, $clock);
        $service = $container->get(HealthInsuranceSubmissionService::class);
        $isds = $container->get(HealthInsuranceIsdsSubmissionService::class);
        $outbox = $container->get(SubmissionOutboxService::class);
        $rows = new SubmissionOutboxRepository($this->db);
        $userId = (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn();
        $prepare = fn (): array => $agenda === 'PPZ'
            ? $service->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111')
            : $service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
        $enqueue = fn (int $id): array => $isds->enqueue($this->supplierId, $id, '111', null);
        $version = fn (int $id): int => (int) $this->repository->findSubmission($this->supplierId, $id)['row_version'];
        $withdraw = fn (int $id): array => $container->get(PayrollUnsentSubmissionWithdrawService::class)->withdraw(
            $this->supplierId, 'production', $id, $version($id), 'Syntetická oprava údajů.',
        );
        $abandon = fn (int $id): array => $container->get(PayrollSubmissionAbandonService::class)->abandon(
            $this->supplierId, 'production', $id, $version($id), 'Pojišťovna podání odmítla.', $userId,
        );

        $id = (int) $prepare()['submission_id'];
        $outboxId = $state === 'ready' ? null : (int) $enqueue($id)['outbox_id'];
        if ($state === 'failed') {
            $claimed = $rows->claimForManualSending($this->supplierId, $outboxId, $userId);
            $rows->markFailed($this->supplierId, $outboxId, 'isds_rejected', 'ISDS zprávu odmítlo.', (int) $claimed['row_version']);
        } elseif (in_array($state, ['submitted', 'rejected'], true)) {
            $outbox->markSentManually($this->supplierId, $outboxId, $userId, '700100200');
            self::assertSame('submitted', $this->repository->findSubmission($this->supplierId, $id)['status']);
        }
        if ($state === 'rejected') {
            $this->submissions->adoptDispatchChannel($this->supplierId, $id, 'isds');
            $verifier = new class implements PayrollReceiptVerifierInterface {
                public function verify(
                    string $bytes,
                    string $channel,
                    string $environment,
                    ?string $expectedCorrelationReference,
                ): PayrollVerifiedReceipt {
                    return new PayrollVerifiedReceipt('rejected', $expectedCorrelationReference);
                }
            };
            $this->submissions->importReceipt(
                $this->supplierId, $id, $version($id), null, '<receipt status="rejected"/>', 'synthetic-health-rejected',
                $this->repository->findSubmission($this->supplierId, $id)['external_reference'] ?? null,
                'ZP', 'rejected', 'isds', 'synthetic-health-rejected', null, $verifier,
            );
            $rows->recordAcceptance(
                $this->supplierId, $outboxId, 'rejected', 'agency_protocol_message', 'Odmítnuto.',
                (int) $rows->find($this->supplierId, $outboxId)['row_version'],
            );
        }
        $clock->modify('2027-01-05 12:00:00 Europe/Prague');

        if ($outboxId !== null && $state !== 'failed') {
            try {
                $withdraw($id);
                self::fail('Zařazené nebo odeslané podání nejde zrušit jako neodeslaná příprava.');
            } catch (\DomainException) {
                self::assertNotSame('cancelled_in_time', $this->repository->findSubmission($this->supplierId, $id)['status']);
            }
        }
        if ($action === null) {
            self::assertNotSame('', $reason);
            if ($agenda === 'PPZ') {
                self::assertSame($id, $prepare()['submission_id'], $reason);
            }
            try {
                $enqueue($id);
                self::fail($reason);
            } catch (SubmissionChannelException $error) {
                self::assertSame('health_submission_not_ready', $error->errorCode);
            }

            return;
        }
        if ($action === 'cancel_and_prepare_again' && $agenda === 'PPZ') {
            self::assertSame($id, $prepare()['submission_id'], 'Zařazenou zprávu nová příprava nenahrazuje.');
        }
        match ($action) {
            'send', 'prepare_again' => null,
            'withdraw_and_prepare_again' => $withdraw($id),
            'cancel_message', 'cancel_and_prepare_again' => $outbox->cancel($this->supplierId, $outboxId),
            'abandon', 'abandon_and_prepare_again' => $abandon($id),
            'retry_message' => null,
        };
        if ($action === 'retry_message') {
            $message = $enqueue($id);
            self::assertFalse($message['created'], 'Selhanou zprávu jde odeslat znovu, druhá by hrozila duplicitou.');
            self::assertSame($outboxId, $message['outbox_id']);
            $claimed = $rows->claimForSending($this->supplierId, $outboxId, $userId);
            self::assertNotNull($claimed);
            self::assertSame('sent', $rows->markSent(
                $this->supplierId, $outboxId, '700100202', (int) $claimed['row_version'],
            )['dispatch_state']);

            return;
        }
        if (str_ends_with($action, 'prepare_again')) {
            $fresh = $prepare();
            self::assertTrue($fresh['created']);
            self::assertNotSame($id, $fresh['submission_id']);
            $id = (int) $fresh['submission_id'];
        }

        self::assertSame('ready', $this->repository->findSubmission($this->supplierId, $id)['status']);
        $message = $enqueue($id);
        self::assertTrue($message['created']);
        self::assertSame('text_pdf', $message['attachment']['format']);
        $outbox->markSentManually($this->supplierId, (int) $message['outbox_id'], $userId, '700100201');
        self::assertSame('submitted', $this->repository->findSubmission($this->supplierId, $id)['status']);
    }

    private function useOverviewInsurer(string $insurer): void
    {
        if ($insurer === '111') {
            return;
        }
        $pdo = $this->db->pdo();
        $this->revisionId = $this->revision($pdo, $this->employeeId, '2026-07-01');
        $this->storeResult($this->employeeId, $insurer, '2026-07-31');
        $this->healthInsurerAccount($pdo, $insurer);
    }

    private function markFiled(int $submissionId, string $status): void
    {
        $this->db->pdo()->prepare(
            'UPDATE payroll_submissions
                SET status = ?, submitted_at = "2026-12-31 11:30:00",
                    decided_at = ' . ($status === 'accepted' ? '"2026-12-31 11:45:00"' : 'NULL') . ',
                    row_version = row_version + 1
              WHERE supplier_id = ? AND id = ?',
        )->execute([$status, $this->supplierId, $submissionId]);
    }

    /** @return list<string> */
    private function overviewStatuses(): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT submission.status
               FROM payroll_submissions submission
               JOIN payroll_obligations obligation ON obligation.id = submission.obligation_id
              WHERE submission.supplier_id = ? AND obligation.agenda_code = "PPZ_2026"
              ORDER BY submission.id',
        );
        $statement->execute([$this->supplierId]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testPreparingTheSameOverviewTwiceReplaysInsteadOfDuplicating(): void
    {
        $first = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $this->revisionId,
            '111',
        );
        $second = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $this->revisionId,
            '111',
        );

        self::assertTrue($first['created']);
        self::assertFalse($second['created']);
        self::assertSame($first['submission_id'], $second['submission_id']);
        self::assertSame($first['artifact_id'], $second['artifact_id']);
        self::assertSame(
            $first['pdf_artifact_id'],
            $second['pdf_artifact_id'],
        );
        self::assertSame(
            $first['artifact_sha256'],
            $second['artifact_sha256'],
        );
        self::assertSame(
            $first['pdf_artifact_sha256'],
            $second['pdf_artifact_sha256'],
        );
    }

    public function testCorrectionRevisionBeforeFirstFilingCreatesAndReplaysRegularOverview(): void
    {
        $this->revisionId = $this->correctionRevision();
        $employeeId = (int) $this->db->pdo()->query(
            'SELECT employee_id FROM payroll_employments WHERE id = ' . $this->employmentId,
        )->fetchColumn();
        $this->storeResult($employeeId);

        $first = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $this->revisionId,
            '111',
        );
        $submission = $this->repository->findSubmission(
            $this->supplierId,
            $first['submission_id'],
        );
        self::assertIsArray($submission);
        self::assertSame('regular', $submission['submission_kind']);
        self::assertNull($submission['corrects_submission_id']);
        self::assertStringContainsString(
            '<typPrehledu>radny</typPrehledu>',
            $this->submissions->artifactBytes(
                $this->supplierId,
                (int) $first['artifact_id'],
            ),
        );

        $replayed = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $this->revisionId,
            '111',
        );
        self::assertSame($first['submission_id'], $replayed['submission_id']);
        self::assertFalse($replayed['created']);
    }

    public function testCorrectionRevisionCreatesCorrectiveOverviewLinkedToAcceptedPredecessor(): void
    {
        $regular = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $this->revisionId,
            '111',
        );
        $this->db->pdo()->prepare(
            'UPDATE payroll_submissions
                SET status = "accepted", submitted_at = UTC_TIMESTAMP(),
                    decided_at = UTC_TIMESTAMP(), row_version = row_version + 1
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $regular['submission_id']]);
        $this->db->pdo()->prepare(
            'UPDATE payroll_obligations
                SET status = "fulfilled", row_version = row_version + 1
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $regular['obligation_id']]);

        $correctionRevisionId = $this->correctionRevision();
        $this->revisionId = $correctionRevisionId;
        $employeeId = (int) $this->db->pdo()->query(
            'SELECT employee_id FROM payroll_employments WHERE id = ' . $this->employmentId,
        )->fetchColumn();
        $this->storeResult($employeeId);

        $correction = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $correctionRevisionId,
            '111',
        );
        $submission = $this->repository->findSubmission(
            $this->supplierId,
            $correction['submission_id'],
        );
        self::assertIsArray($submission);
        self::assertSame('correction', $submission['submission_kind']);
        self::assertSame($regular['submission_id'], $submission['corrects_submission_id']);
        self::assertStringContainsString(
            '<typPrehledu>opravny</typPrehledu>',
            $this->submissions->artifactBytes(
                $this->supplierId,
                (int) $correction['artifact_id'],
            ),
        );
        $this->db->pdo()->prepare(
            'UPDATE payroll_submissions
                SET status = "accepted", submitted_at = UTC_TIMESTAMP(),
                    decided_at = UTC_TIMESTAMP(), row_version = row_version + 1
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $correction['submission_id']]);
        $replayed = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $correctionRevisionId,
            '111',
        );
        self::assertSame($correction['submission_id'], $replayed['submission_id']);
        self::assertFalse($replayed['created']);
    }

    /**
     * Opravný přehled má lhůtu 8 dnů ode dne ZJIŠTĚNÍ chyby (§ 25 odst. 4
     * z. 592/1992 Sb.), ne 20. den po mzdovém období. Dřív dostal lhůtu
     * řádného přehledu (20. 7. u červnové mzdy) — u opravy zjištěné v září
     * tedy termín, který už dva měsíce uplynul.
     */
    public function testCorrectiveOverviewDeadlineRunsFromTheCorrectionRequest(): void
    {
        $regular = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $this->revisionId,
            '111',
        );
        self::assertSame('2026-07-20', $regular['deadline']['due_on']);
        $this->db->pdo()->prepare(
            'UPDATE payroll_submissions
                SET status = "accepted", submitted_at = UTC_TIMESTAMP(),
                    decided_at = UTC_TIMESTAMP(), row_version = row_version + 1
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $regular['submission_id']]);
        $runId = (int) $this->db->pdo()->query(
            'SELECT run_id FROM payroll_run_revisions WHERE id = ' . $this->revisionId,
        )->fetchColumn();
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_events
                (supplier_id, run_id, event_type, from_status, to_status,
                 reason, metadata_json, created_at)
             VALUES (?, ?, "request_correction", "approved", "correction_pending",
                     "Syntetická oprava", "{}", "2026-09-10 10:00:00")',
        )->execute([$this->supplierId, $runId]);

        $correctionRevisionId = $this->correctionRevision();
        $this->revisionId = $correctionRevisionId;
        $employeeId = (int) $this->db->pdo()->query(
            'SELECT employee_id FROM payroll_employments WHERE id = ' . $this->employmentId,
        )->fetchColumn();
        $this->storeResult($employeeId);

        $correction = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $correctionRevisionId,
            '111',
        );

        $submission = $this->repository->findSubmission(
            $this->supplierId,
            $correction['submission_id'],
        );
        self::assertIsArray($submission);
        self::assertSame('correction', $submission['submission_kind']);
        // 10. 9. + 8 dnů = pátek 18. 9. 2026.
        self::assertSame('2026-09-18', $correction['deadline']['due_on']);
        self::assertSame('2026-09-10', $correction['deadline']['earliest_submission_on']);
    }

    public function testInsurerWithoutAnOverviewIsRefused(): void
    {
        $this->expectException(\OutOfBoundsException::class);
        $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $this->revisionId,
            '205',
        );
    }

    public function testUnknownInsurerCodeIsRefusedBeforeAnythingIsWritten(): void
    {
        try {
            $this->service->preparePaymentOverview(
                $this->supplierId,
                'production',
                $this->revisionId,
                '999',
            );
            self::fail('Kód mimo datovou větu nesmí projít.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_insurer_code_unknown', $e->errorCode);
        }
    }

    /**
     * Bez IČO a bez čísla plátce u pojišťovny podání nevznikne a hláška řekne,
     * že místo IČO stačí zvláštní číslo plátce od VZP.
     */
    public function testMissingBusinessIdWithoutPayerNumberStopsTheSubmissionWithAnActionableReason(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE supplier SET ic = "" WHERE id = ?',
        )->execute([$this->supplierId]);
        $this->db->pdo()->prepare(
            'UPDATE payroll_institution_accounts
                SET variable_symbol = NULL, row_version = row_version + 1
              WHERE supplier_id = ?',
        )->execute([$this->supplierId]);

        try {
            $this->service->preparePaymentOverview(
                $this->supplierId,
                'production',
                $this->revisionId,
                '111',
            );
            self::fail('Bez IČO a bez čísla plátce nelze číslo plátce sestavit.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_payer_business_id_missing', $e->errorCode);
            self::assertStringContainsString('NNNNNNNN99', $e->getMessage());
            self::assertStringContainsString('VZP', $e->getMessage());
        }
    }

    /**
     * PREHLED-ZP-ICP-4: zaměstnavatel bez IČO (nebo s víc než 99 účtárnami)
     * má zvláštní číslo plátce NNNNNNNN99 přidělené VZP. Zadá se do VS účtu
     * pojišťovny a podání musí projít, ne skončit chybou o chybějícím IČO.
     */
    public function testEmployerWithoutBusinessIdUsesTheSpecialPayerNumberFromTheAccount(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE supplier SET ic = "" WHERE id = ?',
        )->execute([$this->supplierId]);
        $this->db->pdo()->prepare(
            'UPDATE payroll_institution_accounts
                SET variable_symbol = "7654321099", row_version = row_version + 1
              WHERE supplier_id = ?',
        )->execute([$this->supplierId]);

        $result = $this->service->preparePaymentOverview(
            $this->supplierId,
            'production',
            $this->revisionId,
            '111',
        );
        $xml = $this->submissions->artifactBytes(
            $this->supplierId,
            (int) $result['artifact_id'],
        );

        self::assertStringContainsString(
            '<identifikacniCisloPlatce>7654321099</identifikacniCisloPlatce>',
            $xml,
        );
    }

    public function testBulkNotificationOfEmployerWithoutBusinessIdUsesTheSpecialPayerNumber(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE supplier SET ic = "" WHERE id = ?',
        )->execute([$this->supplierId]);
        $this->db->pdo()->prepare(
            'UPDATE payroll_institution_accounts
                SET variable_symbol = "7654321099", row_version = row_version + 1
              WHERE supplier_id = ?',
        )->execute([$this->supplierId]);

        $artifact = $this->service->bulkNotificationDownload($this->supplierId, '2026-03', '111');

        self::assertStringContainsString(
            '<identifikacniCisloPlatce>7654321099</identifikacniCisloPlatce>',
            $artifact['bytes'],
        );
    }

    public function testMissingInsurerPayerNumberStopsTheSubmission(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE payroll_institution_accounts
                SET variable_symbol = NULL, row_version = row_version + 1
              WHERE supplier_id = ?',
        )->execute([$this->supplierId]);

        try {
            $this->service->preparePaymentOverview(
                $this->supplierId,
                'production',
                $this->revisionId,
                '111',
            );
            self::fail('Bez čísla plátce u konkrétní pojišťovny nesmí podání vzniknout.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_payer_number_missing', $e->errorCode);
            // Hláška musí vést k jednomu konkrétnímu poli. "Chybí číslo plátce"
            // bez adresy znamená, že účetní prochází celé nastavení naslepo.
            self::assertStringContainsString('111', $e->getMessage());
            self::assertStringContainsString('Platební účty institucí', $e->getMessage());
            self::assertStringContainsString('VS zaměstnavatele', $e->getMessage());
        }
    }

    /**
     * Chybějící účet a účet bez symbolu jsou dvě různé situace a účetní z nich
     * má udělat dvě různé věci — založit řádek, nebo doplnit pole. Kdyby obě
     * hlásily totéž, hledala by pořád tam, kde nic není.
     */
    public function testMissingInsurerAccountIsReportedAsSomethingToCreate(): void
    {
        $this->db->pdo()->prepare(
            'DELETE FROM payroll_institution_accounts WHERE supplier_id = ?',
        )->execute([$this->supplierId]);

        try {
            $this->service->preparePaymentOverview(
                $this->supplierId,
                'production',
                $this->revisionId,
                '111',
            );
            self::fail('Bez platebního účtu pojišťovny nesmí podání vzniknout.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_payer_account_missing', $e->errorCode);
            self::assertStringContainsString('Založte', $e->getMessage());
            self::assertStringContainsString('Platební účty institucí', $e->getMessage());
        }
    }

    /**
     * Jádro cesty HOZ: povinnost → payload → XML → artefakt → stažení.
     * Bez připnutého XSD zůstane v `draft` s výhradou, stejně jako PPZ.
     */
    public function testBulkNotificationFreezesTheArtefactAndStopsBeforeValidated(): void
    {
        $result = $this->service->prepareBulkNotification(
            $this->supplierId,
            'production',
            '2026-03',
            '111',
        );

        self::assertTrue($result['created']);
        self::assertSame('HOZ_2026', $result['agenda_code']);
        self::assertSame('2026-03', $result['period']);
        self::assertSame('111', $result['insurer_code']);
        self::assertSame(1, $result['changes_count']);
        self::assertSame('2026-03-09', $result['deadline']['due_on']);
        self::assertGreaterThan(0, $result['artifact_id']);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{64}$/D',
            $result['artifact_sha256'],
        );

        $bundleAvailable = $this->schemas->isBundleAvailable();
        self::assertSame($bundleAvailable, $result['schema_validated']);
        self::assertSame(
            $bundleAvailable ? 'ready' : 'draft',
            $result['status'],
        );

        $xml = $this->submissions->artifactBytes(
            $this->supplierId,
            (int) $result['artifact_id'],
        );
        self::assertStringContainsString(
            '<hromadneOznameniZamestnavatele',
            $xml,
        );
        self::assertStringContainsString(
            '<kodzmeny>P</kodzmeny>',
            $xml,
        );
        self::assertStringContainsString(
            '<cisloPojistence>9052224321</cisloPojistence>',
            $xml,
        );
        self::assertStringContainsString('<jmeno>Jana</jmeno>', $xml);
        self::assertStringContainsString('<prijmeni>Nováková</prijmeni>', $xml);
        self::assertSame($result['artifact_sha256'], hash('sha256', $xml));

        if (!$bundleAvailable) {
            $issues = $this->db->pdo()->prepare(
                'SELECT severity, validation_stage, issue_code
                   FROM payroll_submission_issues
                  WHERE supplier_id = ? AND submission_id = ?',
            );
            $issues->execute([$this->supplierId, $result['submission_id']]);
            $issue = $issues->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($issue);
            self::assertSame('blocker', $issue['severity']);
            self::assertSame('xsd', $issue['validation_stage']);
        }
    }

    public function testVozpBulkNotificationReturnsTheCentralRecipientOnPreparationAndReplay(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_person_health_coverage_history SET insurer_code = ? WHERE supplier_id = ?')
            ->execute(['201', $this->supplierId]);
        $this->healthInsurerAccount($pdo, '201');

        $first = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '201');
        $replay = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '201');

        self::assertTrue($first['created']);
        self::assertFalse($replay['created']);
        self::assertSame('p3aaext', $first['dispatch']['channel']['data_box_id']);
        self::assertSame('p3aaext', $replay['dispatch']['channel']['data_box_id']);
        self::assertSame('uhff5yj', $this->service->capability($this->supplierId)['channels']['201']['data_box_id']);
    }

    public function testPreparingTheSameBulkNotificationTwiceReplaysInsteadOfDuplicating(): void
    {
        $first = $this->service->prepareBulkNotification(
            $this->supplierId,
            'production',
            '2026-03',
            '111',
        );
        $second = $this->service->prepareBulkNotification(
            $this->supplierId,
            'production',
            '2026-03',
            '111',
        );

        self::assertTrue($first['created']);
        self::assertFalse($second['created']);
        self::assertSame($first['submission_id'], $second['submission_id']);
        self::assertSame($first['artifact_id'], $second['artifact_id']);
        self::assertSame($first['artifact_sha256'], $second['artifact_sha256']);
    }

    public function testWithdrawnBulkNotificationCanBePreparedAgain(): void
    {
        $withdraw = $this->container->get(PayrollUnsentSubmissionWithdrawService::class);
        $previous = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
        for ($round = 0; $round < 2; $round++) {
            $withdraw->withdraw(
                $this->supplierId, 'production', $previous['submission_id'], $previous['row_version'],
                'Syntetická oprava údajů před odesláním.',
            );
            $fresh = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
            self::assertTrue($fresh['created']);
            self::assertSame($previous['status'], $fresh['status']);
            self::assertNotSame($previous['submission_id'], $fresh['submission_id']);
            $replay = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
            self::assertFalse($replay['created']);
            self::assertSame($fresh['submission_id'], $replay['submission_id']);
            $previous = $fresh;
        }
    }

    public function testWithdrawingOneBulkNotificationKeepsTheOthersOfThePeriod(): void
    {
        $kept = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
        $this->db->pdo()->prepare('UPDATE supplier SET company_name = ? WHERE id = ?')
            ->execute(['Syntetický plátce po změně s.r.o.', $this->supplierId]);
        $other = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
        self::assertNotSame($kept['submission_id'], $other['submission_id']);
        $this->container->get(PayrollUnsentSubmissionWithdrawService::class)->withdraw(
            $this->supplierId, 'production', $other['submission_id'], $other['row_version'], 'Syntetický důvod.',
        );
        $this->db->pdo()->prepare('UPDATE supplier SET company_name = ? WHERE id = ?')
            ->execute(['Syntetický plátce s.r.o.', $this->supplierId]);

        $replay = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
        self::assertFalse($replay['created']);
        self::assertSame($kept['submission_id'], $replay['submission_id']);
    }

    public function testSelectedHozFreezesOnlyOneOfTwoStartsAndTheUnsentDeparture(): void
    {
        $pdo = $this->db->pdo();
        $other = $this->employee($pdo, 'Karel Testovací');
        $relationship = $this->employment($pdo, $other, 'ZP-OTHER');
        $this->identity($pdo, $other, 'Karel', 'Testovací');
        $this->coverage($pdo, $other);
        $this->insertIdentifier($pdo, $other, 'health_insurance_number', '8810121234');
        $pdo->prepare('UPDATE payroll_employments SET end_date = ? WHERE supplier_id = ? AND id = ?')
            ->execute(['2026-03-31', $this->supplierId, $relationship]);
        $status = fn (): array => array_column($this->service->dutiesForPeriod(
            $this->supplierId, 'production', '2026-03',
        )['items'], 'notification_status', 'id');
        $startId = 'payroll_health_notification:' . $this->employmentId . ':employment_start:2026-03-01';
        $otherStart = 'payroll_health_notification:' . $relationship . ':employment_start:2026-03-01';
        $endId = 'payroll_health_notification:' . $relationship . ':employment_end:2026-03-31';
        self::assertArrayHasKey($startId, $status());
        self::assertArrayHasKey($otherStart, $status());
        self::assertArrayHasKey($endId, $status());
        $first = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111', dutyIds: [$startId]);
        self::assertSame(1, $first['changes_count']);
        self::assertSame('ready', $first['status']);
        self::assertSame('prepared', $status()[$startId]);
        self::assertNull($status()[$endId]);
        $xml = $this->submissions->artifactBytes($this->supplierId, $first['artifact_id']);
        self::assertStringContainsString('<kodzmeny>P</kodzmeny>', $xml);
        self::assertStringNotContainsString('Testovací</prijmeni>', $xml);
        self::assertStringNotContainsString('<kodzmeny>O</kodzmeny>', $xml);
        self::assertSame($xml, $this->service->bulkNotificationDownload($this->supplierId, '2026-03', '111', [$startId])['bytes']);
        $pdf = (new Parser())->parseContent($this->submissions->artifactBytes($this->supplierId, $first['pdf_artifact_id']))->getText();
        self::assertStringContainsString('Nováková', $pdf);
        self::assertStringNotContainsString('Karel', $pdf);
        $replay = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111', dutyIds: [$startId]);
        self::assertSame($first['submission_id'], $replay['submission_id']);
        $pdo->prepare('UPDATE payroll_submissions SET status = "submitted", submitted_at = NOW() WHERE id = ?')
            ->execute([$first['submission_id']]);
        self::assertSame('sent', $status()[$startId]);
        self::assertNull($status()[$endId]);
        $second = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111', dutyIds: [$endId]);
        self::assertSame(1, $second['changes_count']);
        $xml = $this->submissions->artifactBytes($this->supplierId, $second['artifact_id']);
        self::assertStringContainsString('<kodzmeny>O</kodzmeny>', $xml);
        self::assertStringContainsString('<prijmeni>Testovací</prijmeni>', $xml);
        self::assertStringNotContainsString('<kodzmeny>P</kodzmeny>', $xml);
        $this->expectExceptionMessage('již odeslanou událost');
        $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111', dutyIds: [$startId, $endId]);
    }

    public function testEmptyHozSelectionNeverBecomesTheWholeBatch(): void
    {
        $this->expectException(HealthNotificationException::class);
        $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111', dutyIds: []);
    }

    public function testVzpHozRefreezesDecemberDataInV4AfterMidnight(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_employments SET start_date = ? WHERE supplier_id = ? AND id = ?')
            ->execute(['2026-12-30', $this->supplierId, $this->employmentId]);
        $before = $this->serviceAt('2026-12-31 23:59:59 Europe/Prague');
        $after = $this->serviceAt('2027-01-01 00:00:00 Europe/Prague');
        $old = $before->prepareBulkNotification($this->supplierId, 'production', '2026-12', '111');
        self::assertSame('ready', $old['status']);
        $oldXml = $this->repository->findArtifact($this->supplierId, $old['artifact_id']);
        $oldPdf = $this->repository->findArtifact($this->supplierId, $old['pdf_artifact_id']);
        self::assertNull($oldXml['catalog_version']);
        self::assertSame('health-isds-attachment.v1:text_pdf', $oldPdf['catalog_version']);
        $fresh = $after->prepareBulkNotification($this->supplierId, 'production', '2026-12', '111');
        self::assertNotSame($old['submission_id'], $fresh['submission_id']);
        self::assertSame('ready', $fresh['status']);
        $newXml = $this->repository->findArtifact($this->supplierId, $fresh['artifact_id']);
        self::assertSame(HealthInsuranceSchemaCatalog::VZP_HOZ_XSD_VERSION, $newXml['xsd_version']);
        self::assertNull($newXml['catalog_version']);
        $artifact = $this->submissions->artifactBytes($this->supplierId, $fresh['artifact_id']);
        self::assertStringContainsString('<datumZmeny>2026-12-30</datumZmeny>', $artifact);
        self::assertSame($artifact, $after->bulkNotificationDownload($this->supplierId, '2026-12', '111')['bytes']);
        self::assertSame($oldXml['artifact_sha256'], $this->repository->findArtifact($this->supplierId, $old['artifact_id'])['artifact_sha256']);
    }

    public function testHozOfEmployerWithoutNamedStreetDoesNotDuplicateHouseNumber(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET street = ?, street_number_pop = ?, street_number_orient = NULL WHERE id = ?')
            ->execute(['123', '123', $this->supplierId]);
        $result = $this->serviceAt('2026-12-30 12:00:00 Europe/Prague')
            ->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
        $xml = $this->submissions->artifactBytes($this->supplierId, $result['artifact_id']);
        self::assertStringContainsString('<adresaPlatceUlice></adresaPlatceUlice>', $xml);
        self::assertStringContainsString('<adresaPlatceCisloPopisneOrientacni>123</adresaPlatceCisloPopisneOrientacni>', $xml);
        self::assertTrue($result['schema_validated']);

        $after = $this->serviceAt('2027-01-01 12:00:00 Europe/Prague');
        $result = $after->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
        self::assertSame('ready', $result['status']);
        self::assertFalse($result['requires_employer_street']);
        $overview = $after->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        self::assertSame(['ready', 'text_pdf'], [$overview['status'], $overview['attachment_format']]);

        $after->saveIsdsAttachmentFormat($this->supplierId, '111', 'text_pdf_and_xml', null);
        $result = $after->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
        self::assertFalse($result['schema_validated']);
        self::assertTrue($result['requires_employer_street']);
        self::assertGreaterThan(0, $result['pdf_artifact_id']);
        self::assertTrue($after->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111')['requires_employer_street']);
    }

    public function testCompanyChoosesTheAttachmentAndNewPreparationFollowsIt(): void
    {
        $january = $this->serviceAt('2027-01-05 12:00:00 Europe/Prague');
        $default = $january->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        self::assertSame('text_pdf', $default['attachment_format']);

        $saved = $january->saveIsdsAttachmentFormat($this->supplierId, '111', 'text_pdf_and_xml', null);
        self::assertSame('text_pdf', $saved['previous']);
        self::assertSame('text_pdf_and_xml', $saved['channel']['isds_attachment_format']);
        self::assertSame('text_pdf', $saved['channel']['isds_attachment_default']);

        $both = $january->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        self::assertSame('text_pdf_and_xml', $both['attachment_format']);
        self::assertNotSame($default['submission_id'], $both['submission_id']);
        self::assertSame(['cancelled_in_time', 'ready'], $this->overviewStatuses());
        self::assertSame('health-isds-attachment.v1:xml', $this->repository->findArtifact($this->supplierId, $both['artifact_id'])['catalog_version']);
        self::assertSame('health-isds-attachment.v1:text_pdf', $this->repository->findArtifact($this->supplierId, $both['pdf_artifact_id'])['catalog_version']);

        $january->saveIsdsAttachmentFormat($this->supplierId, '111', 'text_pdf', null);
        self::assertSame(0, (int) $this->db->pdo()->query('SELECT COUNT(*) FROM payroll_health_isds_formats WHERE supplier_id = ' . $this->supplierId)->fetchColumn());
        try {
            $january->saveIsdsAttachmentFormat($this->supplierId, '205', 'text_pdf_and_xml', null);
            self::fail('ČPZP další přílohy k XML zakazuje.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_isds_attachment_option_unavailable', $e->errorCode);
        }
    }

    public function testChoiceEffectiveFromJanuaryIsSavedInDecemberWithoutTouchingDecemberSubmissions(): void
    {
        $december = $this->serviceAt('2026-12-30 12:00:00 Europe/Prague');
        $channels = $december->capability($this->supplierId)['channels'];
        self::assertSame(
            ['from' => '2027-01-01', 'format' => 'text_pdf', 'default' => 'text_pdf', 'options' => ['text_pdf', 'text_pdf_and_xml']],
            $channels['111']['isds_attachment_choice'],
        );
        self::assertNull($channels['213']['isds_attachment_choice']['from']);
        foreach (['205', '207', '211'] as $code) {
            self::assertNull($channels[$code]['isds_attachment_choice'], $code);
        }

        $before = $december->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        $saved = $december->saveIsdsAttachmentFormat($this->supplierId, '111', 'text_pdf_and_xml', null);
        self::assertSame('text_pdf', $saved['previous']);
        self::assertSame('text_pdf', $saved['channel']['isds_attachment_format']);
        self::assertSame('text_pdf_and_xml', $saved['channel']['isds_attachment_choice']['format']);
        $after = $december->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111');
        self::assertSame([$before['submission_id'], 'text_pdf'], [$after['submission_id'], $after['attachment_format']]);

        $january = $this->serviceAt('2027-01-01 00:00:00 Europe/Prague');
        $channel = $january->capability($this->supplierId)['channels']['111'];
        self::assertSame('text_pdf_and_xml', $channel['isds_attachment_format']);
        self::assertNull($channel['isds_attachment_choice']['from']);
        self::assertSame(
            'text_pdf_and_xml',
            $january->preparePaymentOverview($this->supplierId, 'production', $this->revisionId, '111')['attachment_format'],
        );

        $december->saveIsdsAttachmentFormat($this->supplierId, '111', 'text_pdf', null);
        self::assertSame(0, (int) $this->db->pdo()->query('SELECT COUNT(*) FROM payroll_health_isds_formats WHERE supplier_id = ' . $this->supplierId)->fetchColumn());
        try {
            $december->saveIsdsAttachmentFormat($this->supplierId, '111', 'xml', null);
            self::fail('Samotné XML VZP datovou schránkou nepřijímá.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_isds_attachment_option_unavailable', $e->errorCode);
        }
    }

    public function testOzpHozRefreezesDecemberDataInV4AndKeepsTheOriginalXml(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_person_health_coverage_history SET insurer_code = ? WHERE supplier_id = ?')
            ->execute(['207', $this->supplierId]);
        $pdo->prepare('UPDATE payroll_employments SET start_date = ? WHERE supplier_id = ? AND id = ?')
            ->execute(['2026-12-30', $this->supplierId, $this->employmentId]);
        $this->healthInsurerAccount($pdo, '207');
        $before = $this->serviceAt('2026-12-31 23:59:59 Europe/Prague');
        $after = $this->serviceAt('2027-01-01 00:00:00 Europe/Prague');
        $legacy = $before->prepareBulkNotification($this->supplierId, 'production', '2026-12', '207');
        $legacyXml = $this->submissions->artifactBytes($this->supplierId, $legacy['artifact_id']);
        self::assertTrue($legacy['schema_validated']);
        self::assertStringContainsString('xmlns="http://xmlns.vzp.cz/hromadneOznameniZamestnavatele/v1"', $legacyXml);

        $fresh = $after->prepareBulkNotification($this->supplierId, 'production', '2026-12', '207');
        $artifact = $this->repository->findArtifact($this->supplierId, $fresh['artifact_id']);
        $download = $after->bulkNotificationDownload($this->supplierId, '2026-12', '207');

        self::assertTrue($fresh['schema_validated']);
        self::assertNotSame($legacy['submission_id'], $fresh['submission_id']);
        self::assertSame(HealthInsuranceSchemaCatalog::VZP_HOZ_XSD_VERSION, $artifact['xsd_version']);
        self::assertSame('health-isds-attachment.v1:xml', $artifact['catalog_version']);
        self::assertStringContainsString('xmlns="http://vzp.cz/hromadneOznameniZamestnavatele/4"', $download['bytes']);
        self::assertStringContainsString('<kodZdravotniPojistovny>207</kodZdravotniPojistovny>', $download['bytes']);
        self::assertStringContainsString('<datumZmeny>2026-12-30</datumZmeny>', $download['bytes']);
        self::assertSame($download['sha256'], $artifact['artifact_sha256']);
        self::assertSame($legacyXml, $this->submissions->artifactBytes($this->supplierId, $legacy['artifact_id']));
    }

    /**
     * HOZ za březen odešel s přihláškou P k 1. 3. Účetní pak opraví datum
     * nástupu na 2. 3. Nové HOZ by pojišťovně poslalo druhou přihlášku;
     * správně je oprava kódem Y, kterou aplikace nevyrábí, proto se příprava
     * zastaví s výzvou podat opravu ručně.
     */
    public function testCorrectedStartDateAfterDeliveredBulkNotificationRequiresManualCorrectionY(): void
    {
        $this->deliverMarchBulkNotification();
        $this->db->pdo()->prepare('UPDATE payroll_employments SET start_date = "2026-03-02" WHERE id = ?')
            ->execute([$this->employmentId]);

        try {
            $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
            self::fail('Oprava data nástupu nesmí vyrobit druhou přihlášku P.');
        } catch (HealthNotificationException $exception) {
            self::assertSame('zp_bulk_notification_correction_required', $exception->errorCode);
            self::assertStringContainsString('Nováková Jana', $exception->getMessage());
            self::assertStringContainsString('oprava kódem Y', $exception->getMessage());
        }
    }

    /**
     * Opravené číslo pojištěnce po odeslaném HOZ. Poučení VZP, ZP MV i anotace
     * XSD rev. 08: řádek „X“ s chybným číslem, jménem a původním datem změny,
     * pak řádek „P“ se správným číslem. Bez potvrzení se nová přihláška
     * neodešle; s potvrzením aplikace sestaví právě tyto dva řádky.
     */
    public function testCorrectedInsuranceNumberAfterDeliveredBulkNotificationBuildsCorrectionX(): void
    {
        $this->deliverMarchBulkNotification();
        $this->db->pdo()->prepare(
            'DELETE FROM payroll_person_identifiers WHERE supplier_id = ? AND employee_id = ? AND identifier_type = "birth_number"',
        )->execute([$this->supplierId, $this->employeeId]);
        $this->insertIdentifier($this->db->pdo(), $this->employeeId, 'birth_number', '9052224313');

        try {
            $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
            self::fail('Opravené číslo pojištěnce nesmí bez potvrzení odejít jako nová přihláška P.');
        } catch (HealthNotificationException $exception) {
            self::assertSame('zp_bulk_notification_correction_x_available', $exception->errorCode);
        }

        $result = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111', null, true);
        $xml = (string) preg_replace('/>\s+</', '><', $this->submissions->artifactBytes($this->supplierId, (int) $result['artifact_id']));

        self::assertSame(2, $result['changes_count']);
        self::assertSame($this->schemas->isBundleAvailable(), $result['schema_validated']);
        self::assertStringContainsString(
            '<kodzmeny>X</kodzmeny><datumZmeny>2026-03-01</datumZmeny><cisloPojistence>9052224321</cisloPojistence>'
                . '<jmeno>Jana</jmeno><prijmeni>Nováková</prijmeni>',
            $xml,
        );
        self::assertStringContainsString(
            '<kodzmeny>P</kodzmeny><datumZmeny>2026-03-01</datumZmeny><cisloPojistence>9052224313</cisloPojistence>',
            $xml,
        );
        self::assertLessThan(strpos($xml, '<kodzmeny>P</kodzmeny>'), strpos($xml, '<kodzmeny>X</kodzmeny>'));
    }

    /** Nezměněné HOZ po odeslání dál jen zopakuje to, co odešlo. */
    public function testUnchangedBulkNotificationAfterDeliveryStillReplays(): void
    {
        $first = $this->deliverMarchBulkNotification();
        $again = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');

        self::assertSame($first, $again['submission_id']);
    }

    /**
     * Nástup zakládá povinnost oznámit ho pojišťovně (`employment:{id}`), ale
     * podává se jen hromadným oznámením za měsíc. Po odeslání HOZ zůstávala
     * individuální povinnost otevřená a hlídač termínů ji hlásil po termínu
     * vedle hromadného, které ji pokrylo.
     */
    public function testDeliveredBulkNotificationCoversTheIndividualDuty(): void
    {
        $registered = $this->service->registerPeriodObligations($this->supplierId, 'production', '2026-03');
        self::assertSame(1, $registered['total']);
        $obligationId = (int) $registered['items'][0]['obligation_id'];
        $statement = $this->db->pdo()->prepare(
            'SELECT source_event_type, source_event_reference, period_start
               FROM payroll_obligations WHERE supplier_id = ? AND id = ?',
        );
        $statement->execute([$this->supplierId, $obligationId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $reference = (string) $rows[0]['source_event_reference'];

        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2026-03-20 09:00:00', new \DateTimeZone('Europe/Prague')));
        $overview = new \MyInvoice\Service\Payroll\Deadline\PayrollDeadlineOverviewService(
            new \MyInvoice\Repository\Payroll\PayrollDeadlineOverviewRepository($this->db),
            new \MyInvoice\Service\Payroll\Submission\PayrollDeadlineAssessmentService($clock),
            new \MyInvoice\Repository\Payroll\PayrollRegistrationChangeProposalRepository($this->db),
            $this->container->get(\MyInvoice\Service\Payroll\Submission\Registration\Change\PayrollRegistrationChangeDetectionService::class),
            new \MyInvoice\Service\Payroll\Deadline\PayrollTaxStatementDeadlinePolicy(),
            new \MyInvoice\Repository\Payroll\PayrollSicknessCaseRepository($this->db),
            new \MyInvoice\Service\Payroll\Submission\Sickness\SicknessDeadlinePolicy(
                $this->container->get(\MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider::class),
            ),
            $clock,
            healthNotifications: $this->service,
        );
        $individual = fn (): array => array_values(array_filter(
            $overview->overview($this->supplierId, 'production')['items'],
            static fn (array $item): bool => $item['reference'] === 'payroll_obligation:' . $obligationId,
        ));

        self::assertSame([], $this->service->bulkNotifiedAmong($this->supplierId, 'production', $rows));
        self::assertCount(1, $individual(), 'Bez hromadného oznámení je povinnost otevřená.');

        // Připravené, ale neodeslané HOZ povinnost nesplnilo.
        $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
        self::assertSame([], $this->service->bulkNotifiedAmong($this->supplierId, 'production', $rows));

        $this->deliverMarchBulkNotification();
        self::assertSame(
            [$reference => true],
            $this->service->bulkNotifiedAmong($this->supplierId, 'production', $rows),
        );
        self::assertSame([], $individual(), 'Odeslané HOZ povinnost pokrylo.');
        // Na jiném prostředí hromadné oznámení neodešlo.
        self::assertSame([], $this->service->bulkNotifiedAmong($this->supplierId, 'test', $rows));
    }

    /**
     * Položka checklistu „Oznámení pojišťovně o nástupu" má za doklad
     * individuální povinnost ve stavu odesláno. Ta vlastní podání nemá, takže
     * karta vztahu i Termíny ji po odeslání hromadného oznámení dál hlásily
     * jako nesplněnou, zatímco přehled podání už mlčel.
     */
    public function testDeliveredBulkNotificationCompletesTheChecklistItem(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_employment_checklist_items
                (supplier_id, employment_id, phase, item_key, status, due_date)
             VALUES (?, ?, "onboarding", "health_insurance_registration", "pending", "2026-03-09")',
        )->execute([$this->supplierId, $this->employmentId]);
        $itemId = (int) $this->db->pdo()->lastInsertId();

        $employments = $this->container->get(\MyInvoice\Repository\Payroll\PayrollEmploymentRepository::class);
        $cardItem = function () use ($employments, $itemId): array {
            foreach ($employments->listForEmployee($this->supplierId, $this->employeeId) as $employment) {
                foreach ($employment['checklist'] as $item) {
                    if ((int) $item['id'] === $itemId) {
                        return $item;
                    }
                }
            }
            self::fail('Položka checklistu na kartě chybí.');
        };
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2026-03-20 09:00:00', new \DateTimeZone('Europe/Prague')));
        $overview = new \MyInvoice\Service\Payroll\Deadline\PayrollDeadlineOverviewService(
            new \MyInvoice\Repository\Payroll\PayrollDeadlineOverviewRepository($this->db),
            new \MyInvoice\Service\Payroll\Submission\PayrollDeadlineAssessmentService($clock),
            new \MyInvoice\Repository\Payroll\PayrollRegistrationChangeProposalRepository($this->db),
            $this->container->get(\MyInvoice\Service\Payroll\Submission\Registration\Change\PayrollRegistrationChangeDetectionService::class),
            new \MyInvoice\Service\Payroll\Deadline\PayrollTaxStatementDeadlinePolicy(),
            new \MyInvoice\Repository\Payroll\PayrollSicknessCaseRepository($this->db),
            new \MyInvoice\Service\Payroll\Submission\Sickness\SicknessDeadlinePolicy(
                $this->container->get(\MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider::class),
            ),
            $clock,
            checklistCoverage: new \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationChecklistCoverage(
                $this->db,
                fn () => $this->service,
            ),
        );
        $overviewItem = fn (): array => array_values(array_filter(
            $overview->overview($this->supplierId, 'production')['items'],
            static fn (array $item): bool => $item['reference'] === 'payroll_checklist_item:' . $itemId,
        ));

        self::assertSame('pending', $cardItem()['effective_status']);
        self::assertCount(1, $overviewItem());

        $this->deliverMarchBulkNotification();

        $item = $cardItem();
        self::assertSame('completed', $item['effective_status']);
        self::assertSame('evidence', $item['effective_reason']);
        self::assertSame([], $overviewItem());
    }

    private function deliverMarchBulkNotification(): int
    {
        $result = $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
        $this->db->pdo()->prepare('UPDATE payroll_submissions SET status = "submitted", submitted_at = NOW() WHERE id = ?')
            ->execute([$result['submission_id']]);

        return (int) $result['submission_id'];
    }

    public function testBulkNotificationDownloadRebuildsFromSourceWithoutPreparing(): void
    {
        $artifact = $this->service->bulkNotificationDownload(
            $this->supplierId,
            '2026-03',
            '111',
        );

        self::assertSame('application/xml', $artifact['mime_type']);
        self::assertStringContainsString(
            '<hromadneOznameniZamestnavatele',
            $artifact['bytes'],
        );
        self::assertSame(
            $artifact['sha256'],
            hash('sha256', $artifact['bytes']),
        );
    }

    public function testBulkNotificationExcludesInsurerWithoutMatchingDuties(): void
    {
        try {
            $this->service->prepareBulkNotification(
                $this->supplierId,
                'production',
                '2026-03',
                '205',
            );
            self::fail('Pojišťovna bez zahrnuté povinnosti nesmí vyrobit prázdnou dávku.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_bulk_notification_empty', $e->errorCode);
        }
    }

    /**
     * Zaměstnání, které vzniklo a zaniklo týž den, jde pojišťovně jedinou
     * větou „Q". Dřív z něj vznikla přihláška „P" a odhláška „O".
     */
    public function testSingleDayEmploymentIsReportedWithCodeQ(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE payroll_employments SET end_date = start_date
              WHERE supplier_id = ? AND id = ?',
        )->execute([$this->supplierId, $this->employmentId]);

        $artifact = $this->service->bulkNotificationDownload(
            $this->supplierId,
            '2026-03',
            '111',
        );

        self::assertStringContainsString('<kodzmeny>Q</kodzmeny>', $artifact['bytes']);
        self::assertStringNotContainsString('<kodzmeny>P</kodzmeny>', $artifact['bytes']);
        self::assertStringNotContainsString('<kodzmeny>O</kodzmeny>', $artifact['bytes']);
        self::assertSame(1, substr_count($artifact['bytes'], '<zmenaZamestance>'));
    }

    /**
     * Občan EU bez přiděleného čísla pojištěnce se poprvé přihlašuje kódem
     * „E" a číslem pojištěnce ve tvaru pohlaví + datum narození.
     */
    public function testFirstRegistrationOfEuCitizenUsesCodeEAndBirthDateNumber(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE payroll_person_identity_history
                SET citizenship_country_code = "SK", sex = "male",
                    birth_date = "1980-07-05"
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare(
            'DELETE FROM payroll_person_identifiers
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $this->insertIdentifier($pdo, $this->employeeId, 'ecp', '1234567890');

        $artifact = $this->service->bulkNotificationDownload(
            $this->supplierId,
            '2026-03',
            '111',
        );

        self::assertStringContainsString('<kodzmeny>E</kodzmeny>', $artifact['bytes']);
        self::assertStringContainsString(
            '<cisloPojistence>M05071980</cisloPojistence>',
            $artifact['bytes'],
        );
    }

    /**
     * První přihlášení bez pohlaví na kartě osoby se nevymýšlí; hláška řekne
     * u koho a kde údaj doplnit.
     */
    public function testFirstRegistrationWithoutSexNamesThePersonAndWhereToFixIt(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE payroll_person_identity_history
                SET citizenship_country_code = "SK", sex = NULL,
                    birth_date = "1980-07-05"
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare(
            'DELETE FROM payroll_person_identifiers
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);

        try {
            $this->service->bulkNotificationDownload($this->supplierId, '2026-03', '111');
            self::fail('Bez pohlaví se číslo pojištěnce prvního přihlášení nevymýšlí.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_first_registration_identity_missing', $e->errorCode);
            self::assertStringContainsString('Jana Nováková', $e->getMessage());
            self::assertStringContainsString(
                '/payroll/people?person=' . $this->employeeId,
                $e->getMessage(),
            );
        }
    }

    /** Cizinec ze třetí země bez čísla pojištěnce se přihlašuje kódem „C". */
    public function testFirstRegistrationOfThirdCountryNationalUsesCodeC(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE payroll_person_identity_history
                SET citizenship_country_code = "UA", sex = "female",
                    birth_date = "1982-10-12"
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare(
            'DELETE FROM payroll_person_identifiers
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);

        $artifact = $this->service->bulkNotificationDownload(
            $this->supplierId,
            '2026-03',
            '111',
        );

        self::assertStringContainsString('<kodzmeny>C</kodzmeny>', $artifact['bytes']);
        self::assertStringContainsString(
            '<cisloPojistence>Z12101982</cisloPojistence>',
            $artifact['bytes'],
        );
    }

    /**
     * HOZ-AD-6 / HOZ-LEG-5: trvalý pobyt zaměstnance sděluje zaměstnavatel ze
     * zákona (§ 10 zákona č. 48/1997 Sb.), i když ho schéma činí volitelným.
     */
    public function testBulkNotificationCarriesTheResidenceAddressOfTheEmployee(): void
    {
        $this->residenceAddress('Krátká 3', '602 00', 'Brno');

        $artifact = $this->service->bulkNotificationDownload($this->supplierId, '2026-03', '111');

        self::assertStringContainsString('<ulice>Krátká 3</ulice>', $artifact['bytes']);
        self::assertStringContainsString('<obec>Brno</obec>', $artifact['bytes']);
        self::assertStringContainsString('<psc>60200</psc>', $artifact['bytes']);
    }

    public function testBulkNotificationWithoutResidenceAddressStillGoesOutWithoutIt(): void
    {
        $artifact = $this->service->bulkNotificationDownload($this->supplierId, '2026-03', '111');

        self::assertStringNotContainsString('<adresa>', $artifact['bytes']);
        self::assertStringContainsString('<kodzmeny>P</kodzmeny>', $artifact['bytes']);
    }

    public function testSelectedHozAsksBeforeFreezingAmbiguousHistoricalAddress(): void
    {
        $this->residenceAddress('Pod lesem ev-15', '602 00', 'Brno');
        $this->db->pdo()->prepare('UPDATE payroll_person_addresses
            SET effective_to = ? WHERE supplier_id = ? AND employee_id = ?')
            ->execute(['2026-03-15', $this->supplierId, $this->employeeId]);
        $this->db->pdo()->prepare('INSERT INTO payroll_person_addresses
            (supplier_id, employee_id, address_type, street_line, city, postal_code, country_code, effective_from)
            VALUES (?, ?, "residence", "Dlouhá 3", "Brno", "60200", "CZ", "2026-03-16")')
            ->execute([$this->supplierId, $this->employeeId]);
        $duty = 'payroll_health_notification:' . $this->employmentId . ':employment_start:2026-03-01';
        try {
            $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111', dutyIds: [$duty]);
            self::fail('Vybraná adresa k historickému dni vyžaduje potvrzení před vytvořením podkladů.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_bulk_notification_address_review_required', $e->errorCode);
            self::assertStringContainsString('Jana Nováková', $e->getMessage());
        }
        $states = $this->service->dutiesForPeriod($this->supplierId, 'production', '2026-03');
        self::assertNull(array_column($states['items'], 'notification_status', 'id')[$duty]);

        $result = $this->service->prepareBulkNotification(
            $this->supplierId, 'production', '2026-03', '111', dutyIds: [$duty], confirmAddressReview: true,
        );
        self::assertTrue($result['schema_validated']);
        $xml = $this->submissions->artifactBytes($this->supplierId, $result['artifact_id']);
        self::assertStringContainsString('<ulice>Pod lesem ev-15</ulice>', $xml);
        $pdf = (new Parser())->parseContent($this->submissions->artifactBytes($this->supplierId, $result['pdf_artifact_id']))->getText();
        self::assertStringContainsString('Pod lesem ev-15', $pdf);
    }

    public function testResidenceAddressAbroadIsNotSentIntoTheCzechAddressElement(): void
    {
        $this->residenceAddress('Hauptstrasse 1', '10115', 'Berlin', 'DE');

        $artifact = $this->service->bulkNotificationDownload($this->supplierId, '2026-03', '111');

        self::assertStringNotContainsString('<adresa>', $artifact['bytes']);
    }

    public function testInvalidResidenceAddressNamesThePersonAndWhereToFixIt(): void
    {
        $this->residenceAddress('Krátká 3', 'bez PSČ', 'Brno');

        try {
            $this->service->bulkNotificationDownload($this->supplierId, '2026-03', '111');
            self::fail('Adresa s neplatným PSČ se nesmí poslat.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_postal_code_invalid', $e->errorCode);
            self::assertStringContainsString('Jana Nováková', $e->getMessage());
            self::assertStringContainsString('/payroll/people?person=' . $this->employeeId, $e->getMessage());
        }
    }

    /**
     * HOZ-KZ-5: u ZP MV ČR (211) se kódy E a C nepoužívají; zaměstnanec musí
     * být předem zaregistrovaný a nástup se hlásí kódem P nebo A.
     */
    public function testZpMvNeverGetsFirstRegistrationCodesAndAsksForRegistration(): void
    {
        $this->moveToInsurer211();
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE payroll_person_identity_history
                SET citizenship_country_code = "SK", sex = "male", birth_date = "1980-07-05"
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare(
            'DELETE FROM payroll_person_identifiers WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);

        try {
            $this->service->bulkNotificationDownload($this->supplierId, '2026-03', '211');
            self::fail('Pro ZP MV ČR nelze nástup cizince bez čísla pojištěnce ohlásit kódem E.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_mv_registration_required', $e->errorCode);
            self::assertStringContainsString('ZP MV ČR', $e->getMessage());
            self::assertStringContainsString('/payroll/people?person=' . $this->employeeId, $e->getMessage());
        }
    }

    public function testZpMvStartOfRegisteredEuCitizenUsesCodeA(): void
    {
        $this->moveToInsurer211();
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE payroll_person_identity_history
                SET citizenship_country_code = "SK", sex = "male", birth_date = "1980-07-05"
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $this->insertIdentifier($pdo, $this->employeeId, 'health_insurance_number', '1234567891');

        $artifact = $this->service->bulkNotificationDownload($this->supplierId, '2026-03', '211');

        self::assertStringContainsString('<kodzmeny>A</kodzmeny>', $artifact['bytes']);
        self::assertStringContainsString('<kodZdravotniPojistovny>211</kodZdravotniPojistovny>', $artifact['bytes']);
    }

    private function residenceAddress(
        string $streetLine,
        string $postalCode,
        string $city,
        string $country = 'CZ',
    ): void {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_person_addresses
                (supplier_id, employee_id, address_type, street_line, city,
                 postal_code, country_code, effective_from)
             VALUES (?, ?, "residence", ?, ?, ?, ?, "2020-01-01")',
        )->execute([$this->supplierId, $this->employeeId, $streetLine, $city, $postalCode, $country]);
    }

    private function moveToInsurer211(): void
    {
        $this->healthInsurerAccount($this->db->pdo(), '211');
        $this->db->pdo()->prepare(
            'UPDATE payroll_person_health_coverage_history
                SET insurer_code = "211"
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
    }

    public function testBulkNotificationFailsClosedWithoutIdentityFirstAndLastName(): void
    {
        $this->db->pdo()->prepare(
            'DELETE FROM payroll_person_identity_history
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);

        try {
            $this->service->prepareBulkNotification(
                $this->supplierId,
                'production',
                '2026-03',
                '111',
            );
            self::fail('Bez historické identity nelze sestavit větu HOZ.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_change_identity_missing', $e->errorCode);
        }
    }

    /**
     * UI-18: karta osoby ukládá RČ v kanonickém tvaru RRMMDD/XXXX. HOZ ho
     * dřív poslal do `cisloPojistence` i s lomítkem a sestavení padlo na 422
     * „Číslo pojištěnce musí mít devět nebo deset číslic" — bez jména.
     */
    public function testBirthNumberStoredWithSlashBecomesDigitsOnlyInsuranceNumber(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'DELETE FROM payroll_person_identifiers
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $this->insertIdentifier($pdo, $this->employeeId, 'birth_number', '905222/4321');

        $artifact = $this->service->bulkNotificationDownload(
            $this->supplierId,
            '2026-03',
            '111',
        );

        self::assertStringContainsString(
            '<cisloPojistence>9052224321</cisloPojistence>',
            $artifact['bytes'],
        );
    }

    /** Vadné číslo pojištěnce jmenuje zaměstnance a kartu, kde ho opravit. */
    public function testInvalidInsuranceNumberNamesThePersonAndWhereToFixIt(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'DELETE FROM payroll_person_identifiers
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $this->insertIdentifier($pdo, $this->employeeId, 'health_insurance_number', '12345');

        try {
            $this->service->prepareBulkNotification(
                $this->supplierId,
                'production',
                '2026-03',
                '111',
            );
            self::fail('Pětimístné číslo pojištěnce nesmí projít.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_insurance_number_invalid', $e->errorCode);
            self::assertStringContainsString('Jana Nováková', $e->getMessage());
            self::assertStringContainsString(
                '/payroll/people?person=' . $this->employeeId,
                $e->getMessage(),
            );
        }
    }

    public function testBulkNotificationFailsClosedWithoutInsuranceNumber(): void
    {
        $this->db->pdo()->prepare(
            'DELETE FROM payroll_person_identifiers
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);

        try {
            $this->service->prepareBulkNotification(
                $this->supplierId,
                'production',
                '2026-03',
                '111',
            );
            self::fail('Bez rodného čísla ani EČP nelze sestavit číslo pojištěnce.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_change_insurance_number_missing', $e->errorCode);
        }
    }

    /** Oprava po jednom by znamenala kolo přípravy na každou osobu. */
    public function testBulkNotificationNamesEveryPersonWithoutInsuranceNumber(): void
    {
        $pdo = $this->db->pdo();
        $second = $this->employee($pdo, 'Druhá Osoba');
        $this->employment($pdo, $second, 'ZP-2');
        $this->identity($pdo, $second, 'Druhá', 'Osoba');
        $this->coverage($pdo, $second);
        $pdo->prepare(
            'DELETE FROM payroll_person_identifiers WHERE supplier_id = ?',
        )->execute([$this->supplierId]);
        $this->insertIdentifier($pdo, $second, 'ecp', '1234567890');

        try {
            $this->service->prepareBulkNotification($this->supplierId, 'production', '2026-03', '111');
            self::fail('Oznámení bez čísla pojištěnce sestavit nelze.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_bulk_notification_people_incomplete', $e->errorCode);
            self::assertStringContainsString('Druhá Osoba má v evidenci jen EČP', $e->getMessage());
            self::assertStringContainsString('/payroll/people?person=' . $this->employeeId, $e->getMessage());
            self::assertStringContainsString('/payroll/people?person=' . $second, $e->getMessage());
            self::assertStringNotContainsString('(id ', $e->getMessage());
        }
    }

    // --- ZP-01: účast pro HOZ podle pravidel zdravotního pojištění -------

    /**
     * Zaměstnání malého rozsahu je pro zdravotní pojištění zaměstnáním bez
     * ohledu na výši příjmu (§ 5 písm. a) z. 48/1997 Sb.). Dřív se účast
     * brala z pravidel ČSSZ a ZMR pod rozhodným příjmem se pojišťovně nehlásilo.
     */
    public function testSmallScaleEmploymentBelowSocialThresholdIsReportedToTheInsurer(): void
    {
        $pdo = $this->db->pdo();
        $employeeId = $this->employee($pdo, 'Syntetická osoba ZMR');
        $this->coverage($pdo, $employeeId);
        $employmentId = $this->employmentOf(
            $pdo,
            $employeeId,
            'ZP-ZMR',
            'small_scale_employment',
            '2026-07-01',
            null,
            300_000,
        );

        $starts = $this->periodItems('2026-07', $employmentId, 'employment_start');

        self::assertCount(1, $starts);
        self::assertSame('2026-07-01', $starts[0]['occurred_on']);
        self::assertSame('2026-07-09', $starts[0]['deadline']['due_on']);
    }

    /** Jednatel se sjednanou odměnou pod rozhodným příjmem je pro ZP zaměstnancem. */
    public function testStatutoryBodyWithAgreedRewardBelowThresholdIsReported(): void
    {
        $pdo = $this->db->pdo();
        $employeeId = $this->employee($pdo, 'Syntetický jednatel');
        $this->coverage($pdo, $employeeId);
        $withReward = $this->employmentOf(
            $pdo,
            $employeeId,
            'ZP-JED',
            'statutory_body',
            '2026-07-01',
            null,
            300_000,
        );
        $otherId = $this->employee($pdo, 'Syntetický jednatel bez odměny');
        $this->coverage($pdo, $otherId);
        $withoutReward = $this->employmentOf(
            $pdo,
            $otherId,
            'ZP-JED-0',
            'statutory_body',
            '2026-07-01',
            null,
            null,
        );

        self::assertCount(1, $this->periodItems('2026-07', $withReward, 'employment_start'));
        // Bez sjednané odměny se zaměstnancem pro ZP netvrdí.
        self::assertSame([], $this->periodItems('2026-07', $withoutReward, 'employment_start'));
    }

    /**
     * DPP: účast rozhoduje úhrn měsíce, který zná až mzdový běh. Dohoda, kterou
     * schválený běh za červenec pojistil, se hlásí do 20. dne následujícího
     * měsíce; dřív DPP nevznikla povinnost nikdy.
     */
    public function testAgreementInsuredByApprovedRunIsReportedByTheTwentiethOfNextMonth(): void
    {
        $pdo = $this->db->pdo();
        $employeeId = $this->employee($pdo, 'Syntetická osoba DPP');
        $this->coverage($pdo, $employeeId);
        $employmentId = $this->employmentOf(
            $pdo,
            $employeeId,
            'ZP-DPP',
            'dpp',
            '2026-07-10',
        );
        self::assertSame(
            [],
            $this->periodItems('2026-07', $employmentId, 'employment_start'),
            'Bez schváleného běhu se účast DPP nepředpokládá.',
        );

        $this->approvedHealthRun('2026-07-01', $employeeId, $employmentId, 'participates');
        $starts = $this->periodItems('2026-07', $employmentId, 'employment_start');

        self::assertCount(1, $starts);
        self::assertSame('2026-07-10', $starts[0]['occurred_on']);
        self::assertSame('2026-08-20', $starts[0]['deadline']['due_on']);
    }

    /**
     * Dohoda, která se pojistila až v pozdějším měsíci, se přihlašuje k prvnímu
     * dni toho měsíce, ne ke dni sjednání: v měsících předtím zaměstnáním pro ZP
     * nebyla.
     */
    public function testAgreementInsuredOnlyLaterIsReportedFromTheFirstInsuredMonth(): void
    {
        $pdo = $this->db->pdo();
        $employeeId = $this->employee($pdo, 'Syntetická osoba DPP později');
        $this->coverage($pdo, $employeeId);
        $employmentId = $this->employmentOf(
            $pdo,
            $employeeId,
            'ZP-DPP-2',
            'dpp',
            '2026-05-04',
        );
        $this->approvedHealthRun('2026-05-01', $employeeId, $employmentId, 'does_not_participate');
        $this->approvedHealthRun('2026-07-01', $employeeId, $employmentId, 'participates');

        self::assertSame([], $this->periodItems('2026-05', $employmentId, 'employment_start'));
        $starts = $this->periodItems('2026-07', $employmentId, 'employment_start');
        self::assertCount(1, $starts);
        self::assertSame('2026-07-01', $starts[0]['occurred_on']);
    }

    // --- ZP-02: dávný nástup nesmí zablokovat období ----------------------

    public function testEmploymentStartedBefore1997DoesNotBlockThePeriod(): void
    {
        $pdo = $this->db->pdo();
        $employeeId = $this->employee($pdo, 'Syntetická osoba od 1995');
        $this->coverage($pdo, $employeeId);
        $employmentId = $this->employmentOf(
            $pdo,
            $employeeId,
            'ZP-1995',
            'employment',
            '1995-03-01',
            '2026-07-31',
        );

        $result = $this->service->dutiesForPeriod(
            $this->supplierId,
            'production',
            '2026-07',
        );

        self::assertSame([], $result['unresolved_employments']);
        $own = array_values(array_filter(
            $result['items'],
            static fn (array $item): bool => $item['employment_id'] === $employmentId,
        ));
        self::assertSame(['employment_end'], array_column($own, 'kind'));

        $registered = $this->service->registerPeriodObligations(
            $this->supplierId,
            'production',
            '2026-07',
        );
        self::assertSame(1, $registered['total']);
    }

    // --- ZP-05: kódy M a U -------------------------------------------------

    /**
     * Vztah skončil v době rodičovské dovolené: vedle odhlášky „O" se ke dni
     * skončení hlásí i ukončení rodičovské „U".
     */
    public function testEmploymentEndingDuringParentalLeaveAlsoReportsLeaveEnd(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE payroll_employments SET end_date = "2026-08-31"
              WHERE supplier_id = ? AND id = ?',
        )->execute([$this->supplierId, $this->employmentId]);
        $this->absence('parental', '2026-05-01', '2027-12-31');

        $kinds = array_column(
            $this->periodItems('2026-08', $this->employmentId),
            'occurred_on',
            'kind',
        );

        self::assertSame('2026-08-31', $kinds['employment_end'] ?? null);
        self::assertSame('2026-08-31', $kinds['maternity_or_parental_leave_end'] ?? null);
    }

    /**
     * Rodičovská hned po mateřské je jeden řetěz nepřítomnosti: přechod
     * nehlásí „U" ani „M". Hlásí se jen začátek a konec celého řetězu.
     */
    public function testParentalLeaveRightAfterMaternityIsOneChain(): void
    {
        $this->absence('ppm', '2026-03-02', '2026-07-20');
        $this->absence('parental', '2026-07-21', '2027-12-31');

        $july = array_column($this->periodItems('2026-07', $this->employmentId), 'kind');
        self::assertNotContains('maternity_leave_start', $july);
        self::assertNotContains('parental_leave_start', $july);
        self::assertNotContains('maternity_or_parental_leave_end', $july);

        $march = array_column($this->periodItems('2026-03', $this->employmentId), 'kind');
        self::assertContains('maternity_leave_start', $march);
    }

    /** Přerušená řada (aspoň den mezi absencemi) jsou dva řetězy: „U" i „M". */
    public function testInterruptedLeaveStillReportsEndAndNewStart(): void
    {
        $this->absence('ppm', '2026-03-02', '2026-07-20');
        $this->absence('parental', '2026-07-23', '2027-12-31');

        $july = array_column(
            $this->periodItems('2026-07', $this->employmentId),
            'occurred_on',
            'kind',
        );
        self::assertSame('2026-07-20', $july['maternity_or_parental_leave_end'] ?? null);
        self::assertSame('2026-07-23', $july['parental_leave_start'] ?? null);
    }

    // --- ZP-06: číslo pojištěnce cizince ----------------------------------

    /** EČP je evidenční číslo ČSSZ, do věty HOZ se jako číslo pojištěnce neposílá. */
    public function testEcpIsNeverSentAsInsuranceNumber(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE payroll_person_identity_history
                SET citizenship_country_code = "UA", sex = "female",
                    birth_date = "1982-10-12"
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare(
            'DELETE FROM payroll_person_identifiers
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $this->insertIdentifier($pdo, $this->employeeId, 'ecp', '1234567890');
        $pdo->prepare(
            'UPDATE payroll_employments SET end_date = "2026-07-31"
              WHERE supplier_id = ? AND id = ?',
        )->execute([$this->supplierId, $this->employmentId]);

        try {
            $this->service->bulkNotificationDownload($this->supplierId, '2026-07', '111');
            self::fail('EČP se do cisloPojistence posílat nesmí.');
        } catch (HealthNotificationException $e) {
            self::assertSame('zp_change_insurance_number_missing', $e->errorCode);
            self::assertStringContainsString('EČP', $e->getMessage());
            self::assertStringContainsString(
                '/payroll/people?person=' . $this->employeeId,
                $e->getMessage(),
            );
        }
    }

    /** Číslo přidělené pojišťovnou má přednost před rodným číslem. */
    public function testInsurerAssignedNumberIsPreferredOverBirthNumber(): void
    {
        $pdo = $this->db->pdo();
        $this->insertIdentifier($pdo, $this->employeeId, 'health_insurance_number', '1234567891');

        $artifact = $this->service->bulkNotificationDownload(
            $this->supplierId,
            '2026-03',
            '111',
        );

        self::assertStringContainsString(
            '<cisloPojistence>1234567891</cisloPojistence>',
            $artifact['bytes'],
        );
        self::assertStringNotContainsString('9052224321', $artifact['bytes']);
    }

    // --- ZP-07: přestup u souběžných vztahů --------------------------------

    public function testInsurerChangeOfPersonWithTwoEmploymentsIsReportedOnce(): void
    {
        $pdo = $this->db->pdo();
        $this->employmentOf(
            $pdo,
            $this->employeeId,
            'ZP-1B',
            'employment',
            '2026-04-01',
        );
        $pdo->prepare(
            'UPDATE payroll_person_health_coverage_history
                SET effective_to = "2026-06-30"
              WHERE supplier_id = ? AND employee_id = ?',
        )->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare(
            'INSERT INTO payroll_person_health_coverage_history
                (supplier_id, employee_id, jurisdiction, insurer_status,
                 insurer_code, insurer_evidence_reference, effective_from)
             VALUES (?, ?, "czech_regime_verified", "verified", "205",
                     "synteticky-doklad-2", "2026-07-01")',
        )->execute([$this->supplierId, $this->employeeId]);

        $result = $this->service->dutiesForPeriod(
            $this->supplierId,
            'production',
            '2026-07',
            ['kind' => 'insurer_change', 'employee_id' => $this->employeeId],
        );

        self::assertSame(2, $result['total']);
        $other = $this->service->dutiesForPeriod($this->supplierId, 'production', '2026-07', [
            'kind' => 'insurer_change', 'employee_id' => $this->employeeId + 100000,
        ]);
        self::assertSame([], $other['items']);
        $byDirection = array_column($result['items'], null, 'insurer_direction');
        self::assertSame('2026-06-30', $byDirection['outgoing']['reported_change_on']);
        self::assertSame('2026-07-01', $byDirection['incoming']['reported_change_on']);
        self::assertEqualsCanonicalizing(
            ['111:outgoing', '205:incoming'],
            array_map(
                static fn (array $item): string =>
                    $item['insurer_code'] . ':' . $item['insurer_direction'],
                $result['items'],
            ),
        );
    }

    // --- fixtures --------------------------------------------------------

    /**
     * Položky přehledu povinností za období pro jeden vztah.
     *
     * @return list<array<string,mixed>>
     */
    private function periodItems(string $period, int $employmentId, ?string $kind = null): array
    {
        $result = $this->service->dutiesForPeriod(
            $this->supplierId,
            'production',
            $period,
            [],
            HealthInsuranceSubmissionService::PERIOD_MAX_LIMIT,
        );
        self::assertSame([], $result['unresolved_employments']);

        return array_values(array_filter(
            $result['items'],
            static fn (array $item): bool => $item['employment_id'] === $employmentId
                && ($kind === null || $item['kind'] === $kind),
        ));
    }

    private function employmentOf(
        PDO $pdo,
        int $employeeId,
        string $code,
        string $relationType,
        string $startDate,
        ?string $endDate = null,
        ?int $monthlyGrossMinor = null,
    ): int {
        $pdo->prepare(
            'INSERT INTO payroll_employments
                (supplier_id, employee_id, code, relation_type, status,
                 is_primary, start_date, end_date, monthly_gross_minor)
             VALUES (?, ?, ?, ?, "active", 0, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $employeeId,
            $code,
            $relationType,
            $startDate,
            $endDate,
            $monthlyGrossMinor,
        ]);

        return (int) $pdo->lastInsertId();
    }

    private function absence(string $type, string $from, string $to): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO payroll_absences
                (supplier_id, employment_id, absence_type, date_from, date_to, status, row_version)
             VALUES (?, ?, ?, ?, ?, 'approved', 1)",
        )->execute([$this->supplierId, $this->employmentId, $type, $from, $to]);
    }

    /**
     * Schválený běh období se zdravotním výsledkem, ve kterém má vztah danou
     * účast. Obsah výsledku je jen to, co čte oznamovací povinnost.
     */
    private function approvedHealthRun(
        string $periodStart,
        int $employeeId,
        int $employmentId,
        string $participation,
    ): void {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_runs
                (supplier_id, period_start, payment_date, status,
                 current_revision_no)
             VALUES (?, ?, ?, "approved", 1)',
        )->execute([$this->supplierId, $periodStart, $periodStart]);
        $runId = (int) $pdo->lastInsertId();
        $input = '{"schema_version":"payroll-run-input.v2"}';
        $result = '{"schema_version":"payroll-run-result.v2"}';
        $pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, revision_kind, status,
                 schema_version, ruleset_manifest_hash, input_snapshot_json,
                 input_snapshot_hash, result_snapshot_json,
                 result_snapshot_hash, idempotency_key_hash, approved_at)
             VALUES (?, ?, 1, "regular", "approved",
                     "payroll-run-input.v2", ?, ?, ?, ?, ?, ?, NOW())',
        )->execute([
            $this->supplierId,
            $runId,
            str_repeat('a', 64),
            $input,
            hash('sha256', $input),
            $result,
            hash('sha256', $result),
            hash('sha256', "synthetic-zp-run:{$this->supplierId}:{$runId}", true),
        ]);
        $revisionId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_run_persons
                (supplier_id, revision_id, employee_id, status)
             VALUES (?, ?, ?, "calculated")',
        )->execute([$this->supplierId, $revisionId, $employeeId]);
        $pdo->prepare(
            'INSERT INTO payroll_run_employments
                (supplier_id, revision_id, period_start, employee_id,
                 employment_id, input_json, input_hash)
             VALUES (?, ?, ?, ?, ?, "{}", ?)',
        )->execute([
            $this->supplierId,
            $revisionId,
            $periodStart,
            $employeeId,
            $employmentId,
            hash('sha256', '{}'),
        ]);
        $calculationDate = (new \DateTimeImmutable($periodStart))
            ->modify('last day of this month')
            ->format('Y-m-d');
        (new PayrollStatutoryResultRepository($this->db))->store(
            $this->supplierId,
            $revisionId,
            'health_insurance',
            'payroll-health-result.v1',
            'calculated',
            'cz-health-2026',
            str_repeat('b', 64),
            ['schema_version' => 'payroll-run-input.v2'],
            [
                'calculation_date' => $calculationDate,
                'status' => 'calculated',
                'insurer_liabilities' => [],
                'issues' => [],
                'ruleset_id' => 'cz-health-2026',
                'ruleset_hash' => str_repeat('b', 64),
            ],
            [[
                'employee_id' => $employeeId,
                'result_status' => 'calculated',
                'input_snapshot' => ['employee' => ['id' => $employeeId]],
                'result_snapshot' => [
                    'person_id' => "employee:{$employeeId}",
                    'status' => 'calculated',
                ],
                'relationships' => [[
                    'employment_id' => $employmentId,
                    'input_snapshot' => ['relationship_id' => "employment:{$employmentId}"],
                    'result_snapshot' => [
                        'relationship_id' => "employment:{$employmentId}",
                        'kind' => 'dpp',
                        'participation' => ['status' => $participation],
                    ],
                    'result_status' => 'calculated',
                ]],
            ]],
            null,
        );
    }

    private function insertLegacyObligation(
        string $dueOn,
        ?string $deadlineTriggerHash = null,
    ): int {
        $sourceReference = 'payroll_health_notification:'
            . $this->employmentId . ':employment_start:2026-03-01';
        $sourceHash = hash('sha256', CanonicalJson::encode([
            'schema_reference' => 'payroll-health-notification-obligation.v1',
            'employment_id' => $this->employmentId,
            'kind' => 'employment_start',
            'insurer_code' => '111',
            'occurred_on' => '2026-03-01',
        ]));
        $policy = new HealthNotificationDeadlinePolicy();
        $rulesetHash = $policy->rulesetHash();
        $requestFingerprint = hash('sha256', CanonicalJson::encode([
            'schema_reference' => 'payroll-obligation-register.v1',
            'supplier_id' => $this->supplierId,
            'environment' => 'production',
            'agenda_code' => 'HOZ_2026',
            'subject_type' => 'employment',
            'subject_reference' => 'employment:' . $this->employmentId,
            'period_start' => '2026-03-01',
            'period_end' => $dueOn,
            'obligation_kind' => 'regular',
            'channel' => 'health_portal',
            'source_event_type' => 'payroll_health_notification',
            'source_event_reference' => $sourceReference,
            'source_event_hash' => $sourceHash,
            'earliest_submission_on' => '2026-03-01',
            'due_on' => $dueOn,
            'calendar_basis' => 'calendar_days',
            'ruleset_id' => HealthNotificationDeadlinePolicy::RULESET_ID,
            'ruleset_hash' => $rulesetHash,
            'responsible_user_id' => null,
            'fiction_delivery_days' => null,
        ]));
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_obligations
                (supplier_id, environment, agenda_code, subject_type,
                 subject_reference, period_start, period_end,
                 obligation_kind, preferred_channel, source_event_type,
                 source_event_reference, source_event_hash,
                 request_fingerprint, idempotency_key_hash)
             VALUES (?, "production", "HOZ_2026", "employment", ?,
                     "2026-03-01", ?, "regular", "health_portal",
                     "payroll_health_notification", ?, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            'employment:' . $this->employmentId,
            $dueOn,
            $sourceReference,
            $sourceHash,
            $requestFingerprint,
            hash(
                'sha256',
                'health-notification:production:' . $sourceHash,
                true,
            ),
        ]);
        $obligationId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_submission_deadlines
                (supplier_id, environment, obligation_id, deadline_kind,
                 earliest_submission_on, due_on, calendar_basis,
                 ruleset_id, ruleset_hash, trigger_event_hash)
             VALUES (?, "production", ?, "regular", "2026-03-01",
                     ?, "calendar_days", ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $obligationId,
            $dueOn,
            HealthNotificationDeadlinePolicy::RULESET_ID,
            $rulesetHash,
            $deadlineTriggerHash ?? $sourceHash,
        ]);

        return $obligationId;
    }

    private function employee(
        PDO $pdo,
        string $fullName = 'Syntetická osoba ZP',
    ): int
    {
        $pdo->prepare(
            'INSERT INTO payroll_employees
                (supplier_id, full_name, taxpayer_type, employment_type,
                 tax_declaration_signed, tax_credit_taxpayer, child_count,
                 monthly_gross, auto_post, is_active)
             VALUES (?, ?, "employee", "hpp",
                     1, 1, 0, 10000, 0, 1)',
        )->execute([$this->supplierId, $fullName]);

        return (int) $pdo->lastInsertId();
    }

    private function employment(
        PDO $pdo,
        int $employeeId,
        string $code = 'ZP-1',
    ): int
    {
        $pdo->prepare(
            'INSERT INTO payroll_employments
                (supplier_id, employee_id, code, relation_type, status,
                 is_primary, start_date)
             VALUES (?, ?, ?, "employment", "active", 1, "2026-03-01")',
        )->execute([$this->supplierId, $employeeId, $code]);

        return (int) $pdo->lastInsertId();
    }

    private function identity(
        PDO $pdo,
        int $employeeId,
        string $firstName,
        string $lastName,
    ): void {
        $pdo->prepare(
            'INSERT INTO payroll_person_identity_history
                (supplier_id, employee_id, full_name, first_name, last_name,
                 effective_from)
             VALUES (?, ?, ?, ?, ?, "2026-01-01")'
        )->execute([
            $this->supplierId,
            $employeeId,
            $firstName . ' ' . $lastName,
            $firstName,
            $lastName,
        ]);
    }

    private function insertIdentifier(
        PDO $pdo,
        int $employeeId,
        string $type,
        string $value,
    ): void {
        $pdo->prepare(
            "INSERT INTO payroll_person_identifiers
                (supplier_id, employee_id, identifier_type,
                 value_ciphertext, value_hash, value_masked)
             VALUES (?, ?, ?, 'enc:v2:pending', ?, '')"
        )->execute([
            $this->supplierId,
            $employeeId,
            $type,
            random_bytes(32),
        ]);
        $id = (int) $pdo->lastInsertId();
        $field = $type === 'foreign_tax_identifier'
            ? PayrollSensitiveField::FOREIGN_TAX_IDENTIFIER
            : PayrollSensitiveField::PERSONAL_IDENTIFIER;
        $sealed = $this->sensitive->seal($value, $field, $this->supplierId, $id);
        $pdo->prepare(
            'UPDATE payroll_person_identifiers
                SET value_ciphertext = ?, value_hash = ?, value_masked = ?
              WHERE supplier_id = ? AND id = ?'
        )->execute([
            $sealed->ciphertext,
            $sealed->lookupHash,
            $sealed->masked,
            $this->supplierId,
            $id,
        ]);
    }

    private function coverage(PDO $pdo, int $employeeId): void
    {
        $pdo->prepare(
            'INSERT INTO payroll_person_health_coverage_history
                (supplier_id, employee_id, jurisdiction, insurer_status,
                 insurer_code, insurer_evidence_reference, effective_from)
             VALUES (?, ?, "czech_regime_verified", "verified", "111",
                     "synteticky-doklad", "2026-01-01")',
        )->execute([$this->supplierId, $employeeId]);
    }

    private function healthInsurerAccount(PDO $pdo, string $insurerCode = '111'): void
    {
        $actorId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')
            ->fetchColumn();
        if ($actorId <= 0) {
            throw new \RuntimeException('Chybí syntetický uživatel pro ověření účtu.');
        }
        $pdo->prepare(
            'INSERT INTO payroll_institutions
                (supplier_id, institution_type, institution_code)
             VALUES (?, "health_insurer", ?)',
        )->execute([$this->supplierId, $insurerCode]);
        $institutionId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_institution_accounts
                (supplier_id, institution_id, institution_name,
                 bank_account_ciphertext, bank_account_hash,
                 bank_account_masked, currency_code, variable_symbol,
                 valid_from, source_kind, source_reference, verified_on,
                 verified_by, created_by, updated_by)
             VALUES (?, ?, "VZP", "synthetic", ?, "synthetic",
                     "CZK", "1234567800", "2026-01-01",
                     "user_verified", "synthetic-test", "2026-01-01",
                     ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $institutionId,
            hash('sha256', 'synthetic-vzp-account-' . $insurerCode, true),
            $actorId,
            $actorId,
            $actorId,
        ]);
    }

    private function revision(PDO $pdo, int $employeeId, string $periodStart = '2026-06-01'): int
    {
        $pdo->prepare(
            'INSERT INTO payroll_runs
                (supplier_id, period_start, payment_date, status,
                 current_revision_no)
             VALUES (?, ?, "2026-07-10", "approved", 1)',
        )->execute([$this->supplierId, $periodStart]);
        $runId = (int) $pdo->lastInsertId();
        $input = '{"schema_version":"payroll-run-input.v2"}';
        $result = '{"schema_version":"payroll-run-result.v2"}';
        $pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, revision_kind, status,
                 schema_version, ruleset_manifest_hash, input_snapshot_json,
                 input_snapshot_hash, result_snapshot_json,
                 result_snapshot_hash, idempotency_key_hash, approved_at)
             VALUES (?, ?, 1, "regular", "approved",
                     "payroll-run-input.v2", ?, ?, ?, ?, ?, ?, NOW())',
        )->execute([
            $this->supplierId,
            $runId,
            str_repeat('a', 64),
            $input,
            hash('sha256', $input),
            $result,
            hash('sha256', $result),
            hash(
                'sha256',
                "synthetic-zp-submission:{$this->supplierId}:{$runId}",
                true,
            ),
        ]);
        $revisionId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_run_persons
                (supplier_id, revision_id, employee_id, status)
             VALUES (?, ?, ?, "calculated")',
        )->execute([$this->supplierId, $revisionId, $employeeId]);

        return $revisionId;
    }

    private function correctionRevision(): int
    {
        $pdo = $this->db->pdo();
        $regular = $pdo->query(
            'SELECT run_id, input_snapshot_json, input_snapshot_hash,
                    result_snapshot_json, result_snapshot_hash
               FROM payroll_run_revisions WHERE id = ' . $this->revisionId,
        )->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($regular);
        $pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, revision_kind,
                 previous_revision_id, status, schema_version,
                 ruleset_manifest_hash, input_snapshot_json,
                 input_snapshot_hash, result_snapshot_json,
                 result_snapshot_hash, idempotency_key_hash, approved_at)
             VALUES (?, ?, 2, "correction", ?, "approved",
                     "payroll-run-input.v2", ?, ?, ?, ?, ?, ?, NOW())'
        )->execute([
            $this->supplierId,
            (int) $regular['run_id'],
            $this->revisionId,
            str_repeat('a', 64),
            $regular['input_snapshot_json'],
            $regular['input_snapshot_hash'],
            $regular['result_snapshot_json'],
            $regular['result_snapshot_hash'],
            hash('sha256', 'synthetic-zp-correction:' . $this->revisionId, true),
        ]);
        $revisionId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'UPDATE payroll_runs
                SET current_revision_no = 2
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, (int) $regular['run_id']]);
        $pdo->prepare(
            'INSERT INTO payroll_run_persons
                (supplier_id, revision_id, period_start, employee_id, status)
             SELECT supplier_id, ?, period_start, employee_id, "calculated"
               FROM payroll_run_persons
              WHERE supplier_id = ? AND revision_id = ?'
        )->execute([$revisionId, $this->supplierId, $this->revisionId]);

        return $revisionId;
    }

    private function storeResult(
        int $employeeId,
        string $insurerCode = '111',
        string $calculationDate = '2026-06-30',
    ): void
    {
        (new PayrollStatutoryResultRepository($this->db))->store(
            $this->supplierId,
            $this->revisionId,
            'health_insurance',
            'payroll-health-result.v1',
            'calculated',
            'cz-health-2026',
            str_repeat('b', 64),
            ['schema_version' => 'payroll-run-input.v2'],
            [
                'calculation_date' => $calculationDate,
                'status' => 'calculated',
                'assessment_base_minor_units' => 1_000_000,
                'employee_contribution_minor_units' => 45_000,
                'employer_contribution_minor_units' => 90_000,
                'total_contribution_minor_units' => 135_000,
                'insurer_liabilities' => [[
                    'insurer_code' => $insurerCode,
                    'person_count' => 1,
                    'assessment_base_minor_units' => 1_000_000,
                    'employee_contribution_minor_units' => 45_000,
                    'employer_contribution_minor_units' => 90_000,
                    'total_contribution_minor_units' => 135_000,
                ]],
                'issues' => [],
                'ruleset_id' => 'cz-health-2026',
                'ruleset_hash' => str_repeat('b', 64),
            ],
            [[
                'employee_id' => $employeeId,
                'result_status' => 'calculated',
                'input_snapshot' => [
                    'employee' => [
                        'id' => $employeeId,
                        'full_name' => 'Syntetická osoba ZP',
                    ],
                ],
                'result_snapshot' => [
                    'person_id' => "employee:{$employeeId}",
                    'status' => 'calculated',
                    'insurer_status' => 'verified',
                    'insurer_code' => $insurerCode,
                    'ppz_counted' => true,
                    'assessment_base_minor_units' => 1_000_000,
                    'employee_contribution_minor_units' => 45_000,
                    'employer_contribution_minor_units' => 90_000,
                    'total_contribution_minor_units' => 135_000,
                ],
                'relationships' => [],
            ]],
            null,
        );
    }
}
