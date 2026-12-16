<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use MyInvoice\Service\Migration\Pohoda\Payroll\PohodaPayrollImporter;
use MyInvoice\Service\Migration\Pohoda\Payroll\PohodaPayrollJmhzReports;
use MyInvoice\Service\Payroll\Import\Jmhz\JmhzReportReader;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1XmlValidator;
use MyInvoice\Tests\Fixtures\Pohoda\JmhzPamicaRoundTrip2027;
use MyInvoice\Tests\Fixtures\Pohoda\SyntheticPohodaPayroll;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Převod PAMICA s obsahem podaných hlášení JMHZ a registrací: z podání se doplní jen to,
 * co karty nenesou, nic se nepřepíše, hlášení jdou do historie podání (opakovaný převod
 * je nezdvojí) a neodeslaný měsíc je v protokolu. Transakce se v tearDown vrací.
 */
#[Group('integration')]
final class PohodaPayrollJmhzImportTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PohodaPayrollImporter $importer;
    private int $userId = 0;
    private int $sourceSupplierId = 0;
    private string $tmp = '';

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->importer = $container->get(PohodaPayrollImporter::class);
        foreach (['payroll_attendance_imports', 'payroll_employees', 'payroll_offices', 'pohoda_import_map', 'payroll_external_jmhz_submissions'] as $table) {
            if (!$this->db->hasTable($table)) {
                self::markTestSkipped("Chybí tabulka {$table}.");
            }
        }
        $pdo = $this->db->pdo();
        $this->sourceSupplierId = (int) ($pdo->query('SELECT MIN(id) FROM supplier')?->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT MIN(id) FROM users')?->fetchColumn() ?: 0);
        if ($this->sourceSupplierId === 0 || $this->userId === 0) {
            self::markTestSkipped('Chybí výchozí firma nebo uživatel.');
        }
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pohoda_jmhz_int_' . bin2hex(random_bytes(5));
        mkdir($this->tmp, 0755, true);
        $pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->tmp);
        }
    }

    public function testPamicaStoresActualSignatureFromSubmittedReportIn2027(): void
    {
        $supplierId = $this->payrollSupplier();
        $file = SyntheticPohodaPayroll::writeWithReports($this->tmp);
        $xml = str_replace('2026', '2027', (string) file_get_contents($file));
        $xml = str_replace('<a id="10535" t="0" f="1">5000</a>', '<a id="10535" t="0" f="1">0</a><a id="10555" t="0" f="1">5000</a>', $xml);
        $xml = str_replace('<a id="10309" t="0" f="1">750</a>', '<a id="10309" t="0" f="1">751</a>', $xml);
        $signed = '<a id="10419" t="0" f="1">A</a>';
        self::assertStringContainsString($signed, $xml);
        file_put_contents($file, str_replace($signed, $signed . '<a id="10575" t="0" f="1">18.12.2026</a>', $xml));
        $this->db->pdo()->prepare("UPDATE payroll_module_state SET start_period = '2027-01-01' WHERE supplier_id = ?")->execute([$supplierId]);

        $protocol = $this->importer->run($supplierId, $this->userId, $file, 2027, false, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        self::assertArrayHasKey('jmhz_separate_advance_difference', self::messages($protocol, PohodaPayrollImporter::STEP_JMHZ));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM payroll_person_tax_declarations
            WHERE supplier_id = ? AND status = 'signed' AND signed_on = '2026-12-18' AND effective_from = '2027-01-01'", [$supplierId]), $this->explain($protocol));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM payroll_person_tax_declarations
            WHERE supplier_id = ? AND status = 'not-signed' AND signed_on IS NOT NULL", [$supplierId]));
    }

    public function testSerialized2027ReportAndPamicaAttributesProduceTheSameFormsAndReachTheDatabase(): void
    {
        $xml = JmhzPamicaRoundTrip2027::report();
        self::assertSame('jmhz-1.5.0.4', (new JmhzScenario1XmlValidator())->validateImportedReport($xml)['package_key']);
        $direct = (new JmhzReportReader())->read($xml);
        $file = JmhzPamicaRoundTrip2027::write($this->tmp, $xml);
        [$report] = PohodaPayrollJmhzReports::read($file, 2027);
        self::assertSame(['1', '3', '2'], array_column($report['forms'], 'relation_key'));
        self::assertSame([null, null, null], array_column($report['forms'], 'error'));
        self::assertEquals($direct->forms, array_column($report['forms'], 'form'));
        self::assertSame('2026-12-15', $direct->forms[0]->declarationSignedOn);
        self::assertSame(['base' => 5000, 'tax' => 750], $direct->forms[1]->withholding);
        self::assertSame(5000, $direct->forms[2]->paragraph6Income);

        $supplierId = $this->payrollSupplier();
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE payroll_module_state SET start_period = '2027-02-01' WHERE supplier_id = ?")->execute([$supplierId]);
        $protocol = $this->importer->run($supplierId, $this->userId, $file, 2027, false, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        self::assertArrayNotHasKey('jmhz_separate_advance_difference', self::messages($protocol, PohodaPayrollImporter::STEP_JMHZ));
        self::assertSame(1, $this->scalar(
            "SELECT COUNT(*) FROM payroll_person_tax_declarations WHERE supplier_id = ? AND signed_on = '2026-12-15'",
            [$supplierId],
        ), $this->explain($protocol));
        $archive = $this->all(
            "SELECT f.source_relation_ref, f.employee_id, f.employment_id, f.payload_sha256
               FROM payroll_external_jmhz_submissions s
               JOIN payroll_external_jmhz_submission_forms f ON f.supplier_id = s.supplier_id AND f.submission_id = s.id
              WHERE s.supplier_id = ? AND s.source = 'pamica' AND s.document_kind = 'monthly' ORDER BY f.position",
            [$supplierId],
        );
        self::assertSame(['1', '3', '2'], array_column($archive, 'source_relation_ref'));
        self::assertNotNull($archive[1]['employee_id']);
        self::assertSame($archive[1]['employee_id'], $archive[2]['employee_id']);
        self::assertNotNull($archive[1]['employment_id']);
        self::assertNotNull($archive[2]['employment_id']);
        self::assertNotSame($archive[1]['employment_id'], $archive[2]['employment_id']);
        self::assertSame(hash('sha256', CanonicalJson::encode([
            'item' => $report['forms'][0]['item'],
            'attributes' => $report['forms'][0]['attributes'],
            'error' => null,
        ])), $archive[0]['payload_sha256']);
        self::assertContains(10580, array_column($report['forms'][0]['attributes'], 'id'));
        self::assertContains(10589, array_column($report['forms'][0]['attributes'], 'id'));

        $statement = $pdo->prepare("SELECT values_json FROM payroll_statutory_accumulator_openings
            WHERE supplier_id = ? AND employee_id = ? AND calculation_kind = 'income_tax' AND tax_year = 2027");
        $statement->execute([$supplierId, $archive[1]['employee_id']]);
        $values = json_decode((string) $statement->fetchColumn(), true);
        self::assertSame(1, $values['completed_months'] ?? null, $this->explain($protocol));
        self::assertSame(600000, $values['advance_tax_minor_units']);
        self::assertSame(500000, $values['withholding_base_minor_units']);
        self::assertSame(75000, $values['withholding_tax_minor_units']);
        $statement->execute([$supplierId, $archive[0]['employee_id']]);
        $values = json_decode((string) $statement->fetchColumn(), true);
        self::assertSame(388000, $values['advance_tax_minor_units'] ?? null);
        self::assertSame(257000, $values['applied_non_refundable_credits_minor_units']);

        $retry = $this->importer->run($supplierId, $this->userId, $file, 2027, false, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($retry->hasErrors(), $this->explain($retry));
        self::assertSame(1, self::stepCounts($retry, PohodaPayrollImporter::STEP_JMHZ)['jmhz_submissions_unchanged'] ?? 0);
        self::assertSame(3, $this->scalar(
            "SELECT COUNT(*) FROM payroll_external_jmhz_submissions s
               JOIN payroll_external_jmhz_submission_forms f ON f.supplier_id = s.supplier_id AND f.submission_id = s.id
              WHERE s.supplier_id = ? AND s.source = 'pamica' AND s.document_kind = 'monthly'",
            [$supplierId],
        ));
    }

    public function testReportsFillGapsOverwriteNothingAndLandInHistory(): void
    {
        $supplierId = $this->payrollSupplier();
        $file = SyntheticPohodaPayroll::writeWithReports($this->tmp);

        $protocol = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, null, null, null, true, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM payroll_person_tax_declarations WHERE supplier_id = ? AND signed_on IS NOT NULL', [$supplierId]));
        $counts = self::stepCounts($protocol, PohodaPayrollImporter::STEP_JMHZ);
        self::assertSame(4, $counts['jmhz_submissions'] ?? 0, $this->explain($protocol));
        self::assertSame(4, $counts['jmhz_submissions_created'] ?? 0);
        // Březen má v PAMICA datum podání, ale žádný doklad o odeslání: převod ho nevede jako
        // „neodesláno, podejte", ale vyzve k ověření, zda ho ČSSZ nemá z podání mimo PAMICA.
        self::assertSame(1, $counts['jmhz_months_submission_unverified'] ?? 0, $this->explain($protocol));
        self::assertArrayNotHasKey('jmhz_months_not_sent', $counts, $this->explain($protocol));
        self::assertSame(2, $counts['jmhz_registrations'] ?? 0);
        self::assertArrayNotHasKey('jmhz_failed', $counts, $this->explain($protocol));
        $messages = self::messages($protocol, PohodaPayrollImporter::STEP_JMHZ);
        self::assertArrayNotHasKey('jmhz_month_not_sent', $messages, $this->explain($protocol));
        $unverified = $messages['jmhz_month_submission_unverified'] ?? '';
        self::assertStringContainsString('Hlášení za 03/2026 (1 formulářů): PAMICA u něj vede datum podání 14. 4. 2026', $unverified, $this->explain($protocol));
        self::assertStringContainsString('nemá záznam o odeslání ani doručenku', $unverified);
        self::assertStringContainsString('Potvrdit podání mimo MyÚčto', $unverified);
        self::assertStringNotContainsString('hlášení za tento měsíc podejte', $unverified);

        $jana = $this->employment($supplierId, '1001');
        $petr = $this->employment($supplierId, '1002');

        // Zařazení odměny do JMHZ podle odeslaných hlášení, ne podle četnosti (ta by dala 10330).
        self::assertSame(10331, $this->scalar(
            "SELECT CAST(m.target_attribute_id AS UNSIGNED) FROM payroll_component_jmhz_mappings m
               JOIN payroll_component_definitions c ON c.id = m.component_definition_id
              WHERE m.supplier_id = ? AND c.code = 'PAM_O01' AND m.is_active = 1",
            [$supplierId],
        ), $this->explain($protocol));
        self::assertArrayHasKey('components_jmhz_from_reports', self::stepCounts($protocol, PohodaPayrollImporter::STEP_MONTHS), $this->explain($protocol));

        // Historie podání: tři odeslaná hlášení, březen neodeslaný, formuláře spárované se vztahy.
        self::assertSame([
            ['period' => '2026-01', 'submission_type' => 'R', 'status' => 'sent', 'form_count' => 2],
            ['period' => '2026-02', 'submission_type' => 'R', 'status' => 'sent', 'form_count' => 2],
            ['period' => '2026-02', 'submission_type' => 'O', 'status' => 'sent', 'form_count' => 1],
            ['period' => '2026-03', 'submission_type' => 'R', 'status' => 'not_sent', 'form_count' => 1],
        ], $this->all(
            "SELECT period, submission_type, status, form_count FROM payroll_external_jmhz_submissions
              WHERE supplier_id = ? AND document_kind = 'monthly' ORDER BY period, submitted_at IS NULL, submitted_at",
            [$supplierId],
            static fn (array $r): array => array_merge($r, ['form_count' => (int) $r['form_count']]),
        ));
        self::assertSame(2, $this->scalar("SELECT COUNT(*) FROM payroll_external_jmhz_submissions WHERE supplier_id = ? AND document_kind = 'registration'", [$supplierId]));
        self::assertSame(5, $this->scalar('SELECT COUNT(*) FROM payroll_external_jmhz_submission_forms WHERE supplier_id = ? AND employment_id = ?', [$supplierId, $jana['id']]),
            'Janiny formuláře (leden, únor, oprava, neodeslaný březen) a věta registrace nesou vazbu na její vztah.');

        // Doplněno z hlášení: Petrovo ID PPV (karta ho nemá) a průměr za 1. čtvrtletí (mzda ho nenese).
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM payroll_employment_external_ids WHERE supplier_id = ? AND employment_id = ? AND identifier_type = 'id_ppv'", [$supplierId, $petr['id']]), $this->explain($protocol));
        self::assertSame(18050, $this->scalar("SELECT average_hourly_minor FROM payroll_average_earning_snapshots WHERE supplier_id = ? AND employment_id = ? AND status = 'approved'", [$supplierId, $petr['id']]), $this->explain($protocol));
        // Janin průměr z mzdy (250 Kč) zůstává; opravné hlášení s 255 Kč ho nepřepíše.
        self::assertSame(25000, $this->scalar("SELECT average_hourly_minor FROM payroll_average_earning_snapshots WHERE supplier_id = ? AND employment_id = ? AND status = 'approved'", [$supplierId, $jana['id']]));

        // Podmínky: příznaky JMHZ a upřesnění vztahu doplněné, pracoviště a CZ-ISCO z karty nepřepsané.
        $terms = $this->all(
            'SELECT effective_from, work_place, jmhz_workplace_municipality_code AS obec, cz_isco_code, regular_workplace, weekly_hours,
                    jmhz_apz_contribution_status AS apz, jmhz_functional_benefits_status AS benefits,
                    jmhz_temporary_assignment_status AS assignment, jmhz_relationship_detail_code AS detail, activity_code
               FROM payroll_employment_terms WHERE supplier_id = ? AND employment_id = ? ORDER BY effective_from',
            [$supplierId, $jana['id']],
        );
        self::assertCount(2, $terms, $this->explain($protocol));
        foreach ($terms as $version) {
            self::assertSame(['Brno', '582786', '43111', 'Brno sídlo'], [$version['work_place'], $version['obec'], $version['cz_isco_code'], $version['regular_workplace']],
                'Údaje z karty PAMICA hlášení ani registrace nepřepíšou.');
            self::assertSame(['no', 'no', 'no', '1', '1'], [$version['apz'], $version['benefits'], $version['assignment'], $version['detail'], $version['activity_code']],
                'Příznaky JMHZ, upřesnění vztahu a druh činnosti se doplní do každé verze.');
            self::assertNotSame('37.50', $version['weekly_hours'], 'Týdenní doba z opravného hlášení nepřepíše kartu.');
        }

        // Děti: karta má jedno dítě, hlášení dvě - z hlášení se nic nepřidá.
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM payroll_dependants WHERE supplier_id = ? AND employee_id = ?', [$supplierId, $jana['employee_id']]));

        // Opakovaný převod: historie beze změny, nic se nezdvojí.
        $again = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, null, null, null, true, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($again->hasErrors(), $this->explain($again));
        $counts = self::stepCounts($again, PohodaPayrollImporter::STEP_JMHZ);
        self::assertSame(4, $counts['jmhz_submissions_unchanged'] ?? 0, $this->explain($again));
        self::assertSame(2, $counts['jmhz_registrations_unchanged'] ?? 0);
        self::assertSame(6, $this->scalar('SELECT COUNT(*) FROM payroll_external_jmhz_submissions WHERE supplier_id = ?', [$supplierId]));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM payroll_employment_external_ids WHERE supplier_id = ? AND employment_id = ? AND identifier_type = 'id_ppv'", [$supplierId, $petr['id']]));
    }

    /**
     * Vlastní složka PAMICA, jejíž druh plyne jen z názvu položky: zařazení podle druhu
     * (příplatek → 10332) nahradí to, co PAMICA vykázala v odeslaných hlášeních.
     */
    public function testReportsOverrideKindGuessForOwnPamicaComponent(): void
    {
        $supplierId = $this->payrollSupplier();
        $file = SyntheticPohodaPayroll::writeWithPremiumReports($this->tmp);

        $protocol = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, null, null, null, true, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        $target = "SELECT CAST(m.target_attribute_id AS UNSIGNED) FROM payroll_component_jmhz_mappings m
                     JOIN payroll_component_definitions c ON c.id = m.component_definition_id
                    WHERE m.supplier_id = ? AND c.code = 'PAM_O01' AND m.is_active = 1";
        self::assertSame(10331, $this->scalar($target, [$supplierId]), $this->explain($protocol));
        self::assertStringContainsString('PAM_O01 → 10331', self::messages($protocol, PohodaPayrollImporter::STEP_MONTHS)['components_jmhz_from_reports'] ?? '');

        // Zařazení, které zadala účetní, opakovaný převod nepřepíše.
        $this->db->pdo()->prepare(
            "UPDATE payroll_component_jmhz_mappings m
               JOIN payroll_component_definitions c ON c.id = m.component_definition_id
                SET m.target_attribute_id = '10332', m.updated_by = ?
              WHERE m.supplier_id = ? AND c.code = 'PAM_O01'",
        )->execute([$this->userId, $supplierId]);
        $again = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, null, null, null, true, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($again->hasErrors(), $this->explain($again));
        self::assertSame(10332, $this->scalar($target, [$supplierId]));
    }

    /**
     * Hlášení, které PAMICA má jen rozpracované (bez data podání), zůstává neodeslaným
     * měsícem s výzvou k podání. Uložení do historie podání se neliší od hlášení
     * s neověřeným podáním: obojí je `not_sent`.
     */
    public function testDraftReportWithoutSubmissionDateIsReportedAsNotSent(): void
    {
        $supplierId = $this->payrollSupplier();
        $protocol = $this->importer->run($supplierId, $this->userId, SyntheticPohodaPayroll::writeWithDraftReport($this->tmp), SyntheticPohodaPayroll::YEAR, false, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        $counts = self::stepCounts($protocol, PohodaPayrollImporter::STEP_JMHZ);
        self::assertSame(1, $counts['jmhz_months_not_sent'] ?? 0, $this->explain($protocol));
        self::assertArrayNotHasKey('jmhz_months_submission_unverified', $counts, $this->explain($protocol));
        $messages = self::messages($protocol, PohodaPayrollImporter::STEP_JMHZ);
        self::assertArrayNotHasKey('jmhz_month_submission_unverified', $messages);
        self::assertStringContainsString('Hlášení za 03/2026 nebylo odesláno', $messages['jmhz_month_not_sent'] ?? '', $this->explain($protocol));
        self::assertStringContainsString('hlášení za tento měsíc podejte', $messages['jmhz_month_not_sent'] ?? '');
        self::assertSame(['not_sent', null], array_values($this->all(
            "SELECT status, submitted_at FROM payroll_external_jmhz_submissions WHERE supplier_id = ? AND document_kind = 'monthly' AND period = '2026-03'",
            [$supplierId],
        )[0] ?? []));
    }

    /**
     * OIČ a ID PPV, která nesou hlášení přijatá ČSSZ, převod převezme bez potvrzení v průvodci:
     * ČSSZ by hlášení s neznámým identifikátorem nepřijala. Janina čísla z karty i Petrovo ID PPV
     * jen z hlášení.
     */
    public function testIdentifiersFromAcceptedReportsNeedNoConfirmation(): void
    {
        $supplierId = $this->payrollSupplier();
        $protocol = $this->importer->run($supplierId, $this->userId, SyntheticPohodaPayroll::writeWithReports($this->tmp), SyntheticPohodaPayroll::YEAR, false, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        self::assertArrayNotHasKey('jmhz_identifiers_unconfirmed', self::stepCounts($protocol, PohodaPayrollImporter::STEP_JMHZ), $this->explain($protocol));
        $people = self::stepCounts($protocol, PohodaPayrollImporter::STEP_PEOPLE);
        self::assertArrayNotHasKey('identifiers_unconfirmed', $people, $this->explain($protocol));
        self::assertSame(2, $people['identifiers_from_accepted_reports'] ?? 0, $this->explain($protocol));
        $jana = $this->employment($supplierId, '1001');
        $petr = $this->employment($supplierId, '1002');
        $idPpv = "SELECT COUNT(*) FROM payroll_employment_external_ids WHERE supplier_id = ? AND employment_id = ? AND identifier_type = 'id_ppv'";
        self::assertSame(1, $this->scalar($idPpv, [$supplierId, $jana['id']]), $this->explain($protocol));
        self::assertSame(1, $this->scalar($idPpv, [$supplierId, $petr['id']]), $this->explain($protocol));
    }

    /** Hlášení odeslané, ale ČSSZ nepřijaté, původ čísel nedokládá: bez potvrzení se nepřevezmou. */
    public function testIdentifiersFromUnacceptedReportsNeedConfirmation(): void
    {
        $supplierId = $this->payrollSupplier();
        $file = SyntheticPohodaPayroll::writeWithReports($this->tmp);
        file_put_contents($file, (string) preg_replace_callback('~<MH>.*?</MH>~s',
            static fn (array $m): string => (string) preg_replace(['~<RelStavDP>7</RelStavDP>~', '~<DatPrij>[^<]*</DatPrij>~'], ['<RelStavDP>3</RelStavDP>', ''], $m[0]),
            (string) file_get_contents($file)));

        $protocol = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        self::assertSame(2, self::stepCounts($protocol, PohodaPayrollImporter::STEP_JMHZ)['jmhz_identifiers_unconfirmed'] ?? 0, $this->explain($protocol));
        self::assertSame(2, self::stepCounts($protocol, PohodaPayrollImporter::STEP_PEOPLE)['identifiers_unconfirmed'] ?? 0, $this->explain($protocol));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM payroll_employment_external_ids WHERE supplier_id = ?', [$supplierId]));
    }

    public function testAcceptedRegistrationsGoThroughProductImportWithoutOverwritingCards(): void
    {
        $supplierId = $this->payrollSupplier();
        $file = SyntheticPohodaPayroll::writeWithRegistrations($this->tmp);

        $protocol = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, null, null, null, true, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        $counts = self::stepCounts($protocol, PohodaPayrollImporter::STEP_JMHZ);
        self::assertSame(2, $counts['registrations_sentences'] ?? 0, $this->explain($protocol));
        self::assertSame(1, $counts['registrations_files_unaccepted'] ?? 0, 'Petrova neodeslaná přihláška se nepřebírá.');
        self::assertSame(1, $counts['registrations_differs'] ?? 0, $this->explain($protocol));
        self::assertSame(1, $counts['registrations_applied'] ?? 0, $this->explain($protocol));
        self::assertStringContainsString('Kód CZ-ISCO', self::messages($protocol, PohodaPayrollImporter::STEP_JMHZ)['registration_differs'] ?? '');

        $jana = $this->employment($supplierId, '1001');
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM payroll_registration_a1_profiles WHERE supplier_id = ? AND employment_id = ?', [$supplierId, $jana['id']]),
            'Profil přihlášky A1 vznikne z přijaté věty.');
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM payroll_employment_terms WHERE supplier_id = ? AND employment_id = ? AND cz_isco_code <> '43111'", [$supplierId, $jana['id']]),
            'CZ-ISCO z karty PAMICA věta registrace nepřepíše.');
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM payroll_employments WHERE supplier_id = ? AND employee_id = ?', [$supplierId, $jana['employee_id']]),
            'Věty nezaložily druhý vztah.');

        $again = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, null, null, null, true, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($again->hasErrors(), $this->explain($again));
        $counts = self::stepCounts($again, PohodaPayrollImporter::STEP_JMHZ);
        self::assertSame(1, $counts['registrations_done'] ?? 0, $this->explain($again));
        self::assertArrayNotHasKey('registrations_applied', $counts);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM payroll_registration_a1_profiles WHERE supplier_id = ? AND employment_id = ?', [$supplierId, $jana['id']]));
    }

    /**
     * Firma bez VS a kódu OSSZ: převod je doplní z přijatých registrací, založí registraci
     * účtárny a registrace pak projdou importem (dřív je VS „jiného zaměstnavatele" blokoval).
     */
    public function testEmployerIdentifiersAreFilledFromAcceptedRegistrations(): void
    {
        $supplierId = $this->payrollSupplier(false);
        $file = SyntheticPohodaPayroll::writeWithRegistrations($this->tmp);

        $protocol = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, null, null, null, true, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        $stmt = $this->db->pdo()->prepare(
            'SELECT o.social_security_variable_symbol, s.employer_registration_number, s.social_security_office_code
               FROM payroll_employer_settings s JOIN payroll_offices o ON o.supplier_id = s.supplier_id AND o.id = s.default_office_id
              WHERE s.supplier_id = ?'
        );
        $stmt->execute([$supplierId]);
        self::assertSame(['1234567890', '1234567890', '110'], array_values(array_map('strval', $stmt->fetch(\PDO::FETCH_ASSOC))), $this->explain($protocol));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM payroll_office_registration_versions WHERE supplier_id = ? AND social_security_variable_symbol = '1234567890'", [$supplierId]));
        self::assertSame(1, self::stepCounts($protocol, PohodaPayrollImporter::STEP_JMHZ)['registrations_applied'] ?? 0, $this->explain($protocol));
    }

    /**
     * Registrace podávané mimo PAMICA (datum podání, ale bez příznaku odeslání a přijetí):
     * VS a kód OSSZ z jejich shodných vět převod doplní a ohlásí k ověření.
     */
    public function testEmployerIdentifiersFallBackToUnverifiedRegistrations(): void
    {
        $supplierId = $this->payrollSupplier(false);
        $file = SyntheticPohodaPayroll::writeWithRegistrations($this->tmp);
        file_put_contents($file, (string) preg_replace_callback('~<RegZAM>.*?</RegZAM>~s',
            static fn (array $m): string => (string) preg_replace(
                ['~<RelStavDP>7</RelStavDP>~', '~<DatPrij>[^<]*</DatPrij>~', '~<ElOdeslano>1</ElOdeslano>~'],
                ['<RelStavDP>1</RelStavDP>', '', '<ElOdeslano>0</ElOdeslano>'],
                $m[0],
            ),
            (string) file_get_contents($file)));

        $protocol = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, null, null, null, true, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        $stmt = $this->db->pdo()->prepare(
            'SELECT o.social_security_variable_symbol, s.employer_registration_number, s.social_security_office_code
               FROM payroll_employer_settings s JOIN payroll_offices o ON o.supplier_id = s.supplier_id AND o.id = s.default_office_id
              WHERE s.supplier_id = ?'
        );
        $stmt->execute([$supplierId]);
        self::assertSame(['1234567890', '1234567890', '110'], array_values(array_map('strval', $stmt->fetch(\PDO::FETCH_ASSOC))), $this->explain($protocol));
        $messages = self::messages($protocol, PohodaPayrollImporter::STEP_JMHZ);
        self::assertStringContainsString('jejichž odeslání PAMICA nedokládá', $messages['employer_identifier_filled_unverified'] ?? '', $this->explain($protocol));
        self::assertArrayNotHasKey('employer_identifier_filled', $messages);
    }

    /**
     * Účet FÚ pro srážkovou daň PAMICA nenese (bez závazku s předčíslím 7720): převod
     * ho doplní z kódu FÚ firmy podle seznamu účtů Finanční správy, k ověření.
     * Účet zálohové daně, který PAMICA doložila platbami, zůstává z PAMICA.
     */
    public function testMissingTaxOfficeAccountIsFilledFromCompanyTaxOfficeCode(): void
    {
        $supplierId = $this->payrollSupplier();
        $this->db->pdo()->prepare("UPDATE supplier SET financial_office_code = '451', dic = 'CZ12345679' WHERE id = ?")->execute([$supplierId]);
        $file = $this->withoutWithholdingAccount(SyntheticPohodaPayroll::writeWithReports($this->tmp));

        $protocol = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        self::assertSame([
            ['code' => 'ADVANCE_TAX', 'kind' => 'user_verified', 'vs' => '12345679', 'official' => '0'],
            ['code' => 'WITHHOLDING_TAX', 'kind' => 'imported', 'vs' => '12345679', 'official' => '1'],
        ], array_map(static fn (array $r): array => array_map('strval', $r), $this->taxOfficeAccounts($supplierId)), $this->explain($protocol));
        $messages = self::messages($protocol, PohodaPayrollImporter::STEP_PEOPLE);
        self::assertStringContainsString('7720-77628031/0710', $messages['institution_accounts_from_tax_office'] ?? '', $this->explain($protocol));
        self::assertStringNotContainsString('daň vybíraná srážkou', $messages['institution_accounts_missing'] ?? '');

        // Opakovaný převod účet nezdvojí ani nepřepíše.
        $again = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($again->hasErrors(), $this->explain($again));
        self::assertCount(2, $this->taxOfficeAccounts($supplierId));
        self::assertArrayNotHasKey('institution_accounts_from_tax_office', self::messages($again, PohodaPayrollImporter::STEP_PEOPLE));
    }

    /** Bez kódu FÚ firmy zůstává dnešní upozornění na chybějící účet. */
    public function testMissingTaxOfficeAccountWithoutTaxOfficeCodeStaysAGap(): void
    {
        $supplierId = $this->payrollSupplier();
        $this->db->pdo()->prepare('UPDATE supplier SET financial_office_code = NULL WHERE id = ?')->execute([$supplierId]);
        $file = $this->withoutWithholdingAccount(SyntheticPohodaPayroll::writeWithReports($this->tmp));

        $protocol = $this->importer->run($supplierId, $this->userId, $file, SyntheticPohodaPayroll::YEAR, false, startDecision: PohodaPayrollImporter::START_KEEP);
        self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        self::assertSame(['ADVANCE_TAX'], array_column($this->taxOfficeAccounts($supplierId), 'code'));
        $messages = self::messages($protocol, PohodaPayrollImporter::STEP_PEOPLE);
        self::assertStringContainsString('daň vybíraná srážkou', $messages['institution_accounts_missing'] ?? '', $this->explain($protocol));
        self::assertArrayNotHasKey('institution_accounts_from_tax_office', $messages);
    }

    private function withoutWithholdingAccount(string $file): string
    {
        file_put_contents($file, (string) preg_replace('~<Doklady>(?:(?!</Doklady>).)*7720-1000000005(?:(?!</Doklady>).)*</Doklady>~s', '', (string) file_get_contents($file)));
        self::assertStringNotContainsString('7720-', (string) file_get_contents($file));

        return $file;
    }

    /** @return list<array{code:string,kind:string,vs:?string,official:int}> */
    private function taxOfficeAccounts(int $supplierId): array
    {
        return $this->all(
            "SELECT i.institution_code AS code, a.source_kind AS kind, a.variable_symbol AS vs,
                    a.source_reference LIKE 'Doplněno z kódu finančního úřadu firmy (451)%' AS official
               FROM payroll_institution_accounts a JOIN payroll_institutions i ON i.id = a.institution_id
              WHERE a.supplier_id = ? AND i.institution_type = 'tax_office' ORDER BY i.institution_code",
            [$supplierId],
        );
    }

    private function payrollSupplier(bool $identifiers = true): int
    {
        $pdo = $this->db->pdo();
        $supplierId = $this->createIsolatedSupplier($pdo, $this->sourceSupplierId);
        $pdo->prepare('UPDATE supplier SET payroll_enabled = 1 WHERE id = ?')->execute([$supplierId]);
        $pdo->prepare(
            'INSERT INTO payroll_module_state (supplier_id, status, start_period, activated_by, activated_at)
             VALUES (?, "setup", "2026-01-01", ?, NOW())',
        )->execute([$supplierId, $this->userId]);
        $pdo->prepare(
            'INSERT INTO payroll_offices (supplier_id, code, name, social_security_variable_symbol, is_active)
             VALUES (?, "IMP", "Syntetická účtárna", ?, 1)',
        )->execute([$supplierId, $identifiers ? '1234567890' : null]);
        $officeId = (int) $pdo->lastInsertId();
        if (!$identifiers) {
            $pdo->prepare('INSERT INTO payroll_employer_settings (supplier_id, default_office_id) VALUES (?, ?)')->execute([$supplierId, $officeId]);
            return $supplierId;
        }
        $pdo->prepare(
            'INSERT INTO payroll_office_registration_versions
                (supplier_id, office_id, effective_from, social_security_variable_symbol, source_reference)
             VALUES (?, ?, "2026-01-01", "1234567890", "synthetic:pohoda-payroll")',
        )->execute([$supplierId, $officeId]);
        $pdo->prepare(
            'INSERT INTO payroll_employer_settings (supplier_id, default_office_id, social_security_office_code)
             VALUES (?, ?, "P")',
        )->execute([$supplierId, $officeId]);
        return $supplierId;
    }

    /** @return array<string,mixed> */
    private function employment(int $supplierId, string $code): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, employee_id FROM payroll_employments WHERE supplier_id = ? AND code = ?');
        $stmt->execute([$supplierId, $code]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row, "Vztah {$code} nevznikl.");
        return $row;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string,mixed>>
     */
    private function all(string $sql, array $params, ?callable $map = null): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        return $map === null ? $rows : array_map($map, $rows);
    }

    /** @param list<mixed> $params */
    private function scalar(string $sql, array $params): int
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** @return array<string,int|float> */
    private static function stepCounts(ImportProtocol $protocol, string $key): array
    {
        foreach ($protocol->toArray()['steps'] as $step) {
            if ($step['key'] === $key) {
                return $step['counts'];
            }
        }
        return [];
    }

    /** @return array<string,string> kód => text první zprávy */
    private static function messages(ImportProtocol $protocol, string $key): array
    {
        foreach ($protocol->toArray()['steps'] as $step) {
            if ($step['key'] === $key) {
                $out = [];
                foreach ($step['messages'] as $message) {
                    $out[$message['code']] ??= $message['text'] ?? $message['message'] ?? '';
                }
                return $out;
            }
        }
        return [];
    }

    private function explain(ImportProtocol $protocol): string
    {
        return (string) json_encode(['steps' => $protocol->toArray()['steps']], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
