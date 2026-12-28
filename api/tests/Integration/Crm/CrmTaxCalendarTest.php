<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Crm;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Crm\CrmAggregationService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * CrmAggregationService::taxCalendarItems() — daňový kalendář widget (Fáze F,
 * audit 2026-07 P2/S): širší okno než action-items + stav "podáno" odvozený z
 * archivu tax_submissions (C7').
 *
 * Izolace: mění jen vat_period/taxpayer_type/is_vat_payer/flat_tax_band prvního
 * dodavatele, v tearDown vrací zpět; archivní řádky tax_submissions se mažou.
 * Soft-skip bez DB.
 */
#[Group('integration')]
final class CrmTaxCalendarTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private CrmAggregationService $crm;
    private int $supplierId = 0;
    private int $origVatPayer = 0;
    private ?string $origTaxpayerType = null;
    private ?string $origVatPeriod = null;
    private ?string $origFlatTaxBand = null;
    /** @var list<int> */
    private array $createdSubmissions = [];
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db = $c->get(Connection::class);
            $this->crm = $c->get(CrmAggregationService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->supplierId === 0) {
            $this->markTestSkipped('Chybí supplier.');
        }
        $row = $pdo->query("SELECT is_vat_payer, taxpayer_type, vat_period, flat_tax_band FROM supplier WHERE id = {$this->supplierId}")
            ->fetch(\PDO::FETCH_ASSOC) ?: [];
        $this->origVatPayer = (int) ($row['is_vat_payer'] ?? 0);
        $this->origTaxpayerType = $row['taxpayer_type'] ?? null;
        $this->origVatPeriod = $row['vat_period'] ?? null;
        $this->origFlatTaxBand = $row['flat_tax_band'] ?? 'none';

        // Izolace v transakci (rollback v tearDown vrátí vše zpět). Uvnitř transakce
        // smažeme případné cizí/zbytkové archivy dodavatele, aby detekce "podáno"
        // (submittedAt) vycházela výhradně z řádků vytvořených tímto testem — jinak
        // committed archiv (např. dphkh1 za shodné období z jiného běhu) rozbije
        // asserty submitted=false.
        $pdo->beginTransaction();
        $this->inTx = true;
        $pdo->prepare('DELETE FROM tax_submissions WHERE supplier_id = ?')->execute([$this->supplierId]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private function configure(string $vatPeriod, string $taxpayerType): void
    {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE supplier SET is_vat_payer = 1, vat_period = ?, taxpayer_type = ?, flat_tax_band = 'none' WHERE id = ?"
        );
        $stmt->execute([$vatPeriod, $taxpayerType, $this->supplierId]);
    }

    private function archiveSubmission(string $formCode, int $year, ?int $month, ?int $quarter, string $status = 'submitted', string $xml = '<xml/>'): void
    {
        $stmt = $this->db->pdo()->prepare(
            "INSERT INTO tax_submissions (supplier_id, form_code, period_year, period_month, period_quarter,
                                          xml_content, xml_size_bytes, xml_sha256, validation_status,
                                          status, submitted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, SHA2(CONCAT(?, RAND()), 256), 'passed',
                     ?, IF(? IN ('submitted', 'accepted'), NOW(), NULL))"
        );
        $stmt->execute([$this->supplierId, $formCode, $year, $month, $quarter, $xml, strlen($xml), $formCode, $status, $status]);
        $this->createdSubmissions[] = (int) $this->db->pdo()->lastInsertId();
    }

    /** @param list<array<string,mixed>> $items */
    private function findByType(array $items, string $type): ?array
    {
        foreach ($items as $item) {
            if ($item['type'] === $type) {
                return $item;
            }
        }
        return null;
    }

    /**
     * Identifikovaná osoba se posuzuje k poslednímu dni období z historie stavu DPH, ne podle
     * dnešního živého příznaku: firma, která byla v květnu IO a přijala službu z EU, má
     * v červnu termín přiznání, i když dnes už IO není.
     */
    public function testIdentifiedPersonDeadlineFollowsVatStatusHistory(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET is_vat_payer = 0, is_identified = 0, vat_period = 'monthly', taxpayer_type = 'po', flat_tax_band = 'none' WHERE id = ?")
            ->execute([$this->supplierId]);
        $pdo->prepare('DELETE FROM supplier_vat_status_history WHERE supplier_id = ?')->execute([$this->supplierId]);
        $history = $pdo->prepare(
            'INSERT INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer, is_identified) VALUES (?, ?, 0, ?)'
        );
        $history->execute([$this->supplierId, '1900-01-01', 0]);
        $history->execute([$this->supplierId, '2026-05-01', 1]);
        $history->execute([$this->supplierId, '2026-06-01', 0]);

        $country = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'DE' LIMIT 1")->fetchColumn();
        $currency = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1")->fetchColumn();
        $user = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        if ($country === 0 || $currency === 0 || $user === 0) {
            self::markTestSkipped('Chybí země DE, měna CZK nebo uživatel.');
        }
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, dic, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Vendor DE IO", "Str 1", "Berlin", "10115", ?, "DE123456789", "io@example.com", "cs", ?, 0, 1)'
        )->execute([$this->supplierId, $country, $currency]);
        $vendor = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date, due_date, received_at,
                 currency_id, reverse_charge, vendor_snapshot, total_without_vat, total_vat, total_with_vat, status,
                 vat_classification_code, created_by)
             VALUES (?, ?, "IO-DE-1", "invoice", "2026-05-10", "2026-05-10", "2026-05-20", "2026-05-10", ?, 1, "{}",
                     1000, 0, 1000, "received", "23", ?)'
        )->execute([$this->supplierId, $vendor, $currency, $user]);

        $items = $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable('2026-06-19'), 45);
        $dph = $this->findByType($items, 'tax_deadline');
        self::assertNotNull($dph, 'IO za květen má termín přiznání podle historie.');
        self::assertSame(['year' => 2026, 'month' => 5], array_intersect_key($dph['period'], ['year' => 1, 'month' => 1]));
        self::assertNull($this->findByType($items, 'kh_deadline'), 'IO kontrolní hlášení nepodává.');
    }

    public function testMonthlyPayerListsDphAndKhSeparatelyWithSubmittedFalse(): void
    {
        $this->configure('monthly', 'po');
        $items = $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable('2026-06-19'), 45);

        $dph = $this->findByType($items, 'tax_deadline');
        $kh  = $this->findByType($items, 'kh_deadline');
        self::assertNotNull($dph);
        self::assertNotNull($kh);
        self::assertSame('2026-06-25', $dph['deadline']);
        self::assertSame('2026-06-25', $kh['deadline']);
        self::assertFalse($dph['submitted'], 'Bez archivovaného podání musí být submitted=false.');
        self::assertNull($dph['submitted_at']);
    }

    public function testArchivedSubmissionMarksItemAsSubmitted(): void
    {
        $this->configure('monthly', 'po');
        // DPH termín 2026-06-25 kryje období KVĚTEN 2026 (předchozí měsíc).
        $this->archiveSubmission('dphdp3', 2026, 5, null);

        $items = $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable('2026-06-19'), 45);
        $dph = $this->findByType($items, 'tax_deadline');
        self::assertNotNull($dph);
        self::assertTrue($dph['submitted'], 'Archivované podání za odpovídající období musí nastavit submitted=true.');
        self::assertNotNull($dph['submitted_at']);

        // KH nemá vlastní archiv → zůstává nepodáno.
        $kh = $this->findByType($items, 'kh_deadline');
        self::assertNotNull($kh);
        self::assertFalse($kh['submitted']);
    }

    public function testSubmittedVatReturnShowsPaymentUntilBankStatementCoversIt(): void
    {
        $this->configure('quarterly', 'po');
        $xml = '<Pisemnost><DPHDP3><VetaD dapdph_forma="B" rok="2026" ctvrt="3"/>'
            . '<VetaP c_ufo="454" dic="24681357"/>'
            . '<Veta6 dan_zocelk="1500" odp_zocelk="500" dano_da="1000"/></DPHDP3></Pisemnost>';
        $this->archiveSubmission('dphdp3', 2026, null, 3, 'submitted', $xml);
        $now = new \DateTimeImmutable('2026-10-13');

        $dph = $this->findByType($this->crm->taxCalendarItems($this->supplierId, $now, 45), 'tax_deadline');
        self::assertNotNull($dph);
        self::assertSame('/reports/submissions?submission_id=' . $dph['payment']['submission_id'], $dph['link']);
        self::assertSame(1000.0, $dph['payment']['payable']);
        self::assertSame('705-77627311/0710', $dph['payment']['account']);
        self::assertSame('24681357', $dph['payment']['variable_symbol']);
        self::assertSame('2026-10-26', $dph['payment']['due_date']);
        self::assertFalse($dph['payment']['paid']);

        $items = $this->crm->vatPaymentItems($this->supplierId, $now);
        self::assertCount(1, $items);
        self::assertSame('vat_payment', $items[0]['type']);
        self::assertStringContainsString('705-77627311/0710', $items[0]['hint']);

        // Úhrada na účet jiné daně (713) se stejným VS DPH nezaplatí.
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date)
             VALUES (?, '__test_vat_payment.gpc', SHA2(RAND(), 256), '1000000005', '0100', 'CZK', '2026-10-20')"
        )->execute([$this->supplierId]);
        $statementId = (int) $pdo->lastInsertId();
        $tx = $pdo->prepare(
            "INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, counterparty_account, counterparty_bank, variable_symbol)
             VALUES (?, '2026-10-20', ?, 'CZK', ?, '0710', '24681357')"
        );
        $tx->execute([$statementId, -1000, '713-77627311']);
        self::assertCount(1, $this->crm->vatPaymentItems($this->supplierId, $now));

        $tx->execute([$statementId, -1000, '0007050077627311']);
        self::assertSame([], $this->crm->vatPaymentItems($this->supplierId, $now));
        $dph = $this->findByType($this->crm->taxCalendarItems($this->supplierId, $now, 45), 'tax_deadline');
        self::assertTrue($dph['payment']['paid']);
        self::assertSame('2026-10-20', $dph['payment']['paid_at']);
    }

    public function testGeneratedXmlWithoutFilingIsNotSubmitted(): void
    {
        $this->configure('quarterly', 'po');
        // Vygenerovaný a stažený XML za Q3 2026, na EPO ale neodešel.
        $this->archiveSubmission('dphdp3', 2026, null, 3, 'generated');
        $this->archiveSubmission('dphdp3', 2026, null, 3, 'downloaded');

        $items = $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable('2026-10-13'), 45);
        $dph = $this->findByType($items, 'tax_deadline');
        self::assertNotNull($dph);
        self::assertSame('2026-10-26', $dph['deadline']);
        self::assertFalse($dph['submitted'], 'Vygenerovaný XML není podání.');
        self::assertNull($dph['submitted_at']);
    }

    public function testHistoricalDismissalLeavesNewVatPaymentAndTaxCalendarVisible(): void
    {
        $this->configure('monthly', 'po');
        $pdo = $this->db->pdo();
        $userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $userId);
        $now = new \DateTimeImmutable('today');
        $thisMonth = $now->modify('first day of this month');
        $oldPeriod = $thisMonth->modify('-2 months');
        $newPeriod = $thisMonth->modify('-1 month');
        $archiveVatPayment = function (\DateTimeImmutable $period): void {
            $year = (int) $period->format('Y');
            $month = (int) $period->format('n');
            $xml = '<Pisemnost><DPHDP3><VetaD dapdph_forma="B" rok="' . $year . '" mesic="' . $month . '"/>'
                . '<VetaP c_ufo="454" dic="24681357"/>'
                . '<Veta6 dan_zocelk="1500" odp_zocelk="500" dano_da="1000"/></DPHDP3></Pisemnost>';
            $this->archiveSubmission('dphdp3', $year, $month, null, 'submitted', $xml);
        };

        $this->crm->restoreActionItem($this->supplierId, $userId, 'vat_payment');
        $archiveVatPayment($oldPeriod);
        self::assertNotNull($this->findByType($this->crm->actionItems($this->supplierId, $userId, $now)['items'], 'vat_payment'));

        $this->crm->dismissActionItem($this->supplierId, $userId, 'vat_payment', 'historical');
        self::assertNull($this->findByType($this->crm->actionItems($this->supplierId, $userId, $now)['items'], 'vat_payment'));
        self::assertCount(1, $this->crm->vatPaymentItems($this->supplierId, $now));

        $archiveVatPayment($newPeriod);
        $items = array_values(array_filter(
            $this->crm->actionItems($this->supplierId, $userId, $now)['items'],
            static fn (array $item): bool => $item['type'] === 'vat_payment',
        ));
        self::assertCount(1, $items);
        self::assertStringContainsString($newPeriod->format('n/Y'), $items[0]['title']);
        $calendar = $this->findByType($this->crm->taxCalendarItems($this->supplierId, $thisMonth, 45), 'tax_deadline');
        self::assertTrue($calendar['submitted'] ?? false);
        self::assertSame(1000.0, $calendar['payment']['payable'] ?? null);
    }

    public function testQuarterlyDeadlinePeriodMatchesArchivedQuarter(): void
    {
        $this->configure('quarterly', 'fo');
        // 2026-07-25 (Q2 2026) → period_year=2026, period_quarter=2.
        $this->archiveSubmission('dphdp3', 2026, null, 2);

        $items = $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable('2026-07-20'), 45);
        $dph = $this->findByType($items, 'tax_deadline');
        self::assertNotNull($dph);
        // 25. 7. 2026 je sobota → posun na pondělí 27. 7. (§ 33/4 DŘ).
        self::assertSame('2026-07-27', $dph['deadline']);
        self::assertTrue($dph['submitted']);
    }

    public function testFlatTaxOsvcHasNoIncomeTaxDeadline(): void
    {
        $this->configure('monthly', 'fo');
        $this->db->pdo()->prepare("UPDATE supplier SET flat_tax_band = 'band1' WHERE id = ?")->execute([$this->supplierId]);

        $items = $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable('2026-03-15'), 45);
        self::assertNull($this->findByType($items, 'income_tax_deadline'), 'OSVČ v paušálu nepodává DPFO.');
    }

    public function testNonFlatTaxFoGetsIncomeTaxDeadlineNearApril(): void
    {
        $this->configure('monthly', 'fo');
        $items = $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable('2026-03-15'), 45);

        $incomeTaxItems = array_filter($items, static fn (array $i) => $i['type'] === 'income_tax_deadline');
        self::assertNotEmpty($incomeTaxItems, 'Standardní FO má vidět termín(y) DPFO v okně kolem 1.4./1.5.');
    }

    public function testItemsAreSortedByDeadlineAscending(): void
    {
        $this->configure('monthly', 'po');
        $items = $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable('2026-06-19'), 90);
        $dates = array_column($items, 'deadline');
        $sorted = $dates;
        sort($sorted);
        self::assertSame($sorted, $dates, 'Položky musí být seřazené dle termínu vzestupně.');
    }
    public function testCalendarLinksAndPeriodsMatchMonthlyAndQuarterlyObligations(): void
    {
        foreach ([
            ['monthly', 'po', '2026-10-15', ['year' => 2026, 'month' => 9, 'quarter' => null], ['year' => 2026, 'month' => 9, 'quarter' => null]],
            ['monthly', 'fo', '2026-01-15', ['year' => 2025, 'month' => 12, 'quarter' => null], ['year' => 2025, 'month' => 12, 'quarter' => null]],
            ['quarterly', 'po', '2026-10-15', ['year' => 2026, 'month' => null, 'quarter' => 3], ['year' => 2026, 'month' => 9, 'quarter' => null]],
            ['quarterly', 'fo', '2026-10-15', ['year' => 2026, 'month' => null, 'quarter' => 3], ['year' => 2026, 'month' => null, 'quarter' => 3]],
            ['quarterly', 'po', '2026-01-15', ['year' => 2025, 'month' => null, 'quarter' => 4], ['year' => 2025, 'month' => 12, 'quarter' => null]],
        ] as [$frequency, $taxpayer, $today, $dphPeriod, $khPeriod]) {
            $this->configure($frequency, $taxpayer);
            $items = $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable($today), 45);
            foreach (['tax_deadline' => ['dph', $dphPeriod], 'kh_deadline' => ['kh', $khPeriod]] as $type => [$report, $period]) {
                $item = $this->findByType($items, $type);
                self::assertNotNull($item);
                self::assertSame($period, $item['period'] ?? null, "$frequency $taxpayer $today $report");
                $month = $period['month'] ?? (($period['quarter'] - 1) * 3 + 1);
                $mode = $period['quarter'] === null ? 'monthly' : 'quarterly';
                self::assertSame("/reports/$report?year={$period['year']}&month=$month&period=$mode", $item['link']);
            }
        }
    }

    public function testIncomeTaxLinksTargetPreviousTaxYear(): void
    {
        foreach (['po', 'fo'] as $taxpayer) {
            $this->configure('monthly', $taxpayer);
            $items = $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable('2026-03-15'), 90);
            $income = array_filter($items, static fn (array $item): bool => $item['type'] === 'income_tax_deadline');
            self::assertCount(2, $income);
            foreach ($income as $item) {
                self::assertSame('/reports/income-tax?year=2025', $item['link']);
                self::assertSame(['year' => 2025, 'month' => null, 'quarter' => null], $item['period'] ?? null);
            }
        }
    }

    /**
     * Přiznání za ještě běžící rok 2026 s výhledem 365 dnů: 1. 4. 2027 je čtvrtek, 1. 5. 2027 sobota (posun na pondělí 3. 5.),
     * 1. 7. 2027 čtvrtek. Šestiměsíční termín vidí jen firma s daňovým poradcem nebo povinným auditem.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['po', null, []])]
    #[\PHPUnit\Framework\Attributes\TestWith(['fo', null, []])]
    #[\PHPUnit\Framework\Attributes\TestWith(['po', '4c', ['2027-07-01']])]
    #[\PHPUnit\Framework\Attributes\TestWith(['fo', '4b', ['2027-07-01']])]
    #[\PHPUnit\Framework\Attributes\TestWith(['po', 'audit', ['2027-07-01']])]
    #[\PHPUnit\Framework\Attributes\TestWith(['po', '7a', []])]
    public function testRunningYearAndSixMonthDeadline(string $taxpayer, ?string $reason, array $extended): void
    {
        $this->configure('monthly', $taxpayer);
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM accounting_periods WHERE supplier_id = ?')->execute([$this->supplierId]);
        $pdo->prepare('DELETE FROM supplier_tax_representation_history WHERE supplier_id = ?')->execute([$this->supplierId]);
        $pdo->prepare('INSERT INTO accounting_supplier_settings (supplier_id, statutory_audit) VALUES (?, ?) ON DUPLICATE KEY UPDATE statutory_audit = VALUES(statutory_audit)')
            ->execute([$this->supplierId, $reason === 'audit' ? 1 : 0]);
        if ($reason !== null && $reason !== 'audit') {
            $pdo->prepare("INSERT INTO supplier_tax_representation_history (supplier_id, effective_from, represented, representative_type, representative_code,
                    representative_first_name, representative_last_name, representative_company_name, representative_ev_number) VALUES (?, '2026-01-01', 1, ?, ?, 'Jan', 'Vzorný', 'Vzorová poradna', '1234')")
                ->execute([$this->supplierId, $taxpayer === 'po' ? 'P' : 'F', $reason]);
        }
        $income = fn (string $today, int $days): array => array_values(array_filter($this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable($today), $days),
            static fn (array $item): bool => $item['type'] === 'income_tax_deadline'));

        $items = $income('2026-12-28', 365);
        self::assertSame(['2027-04-01', '2027-05-03', ...$extended], array_column($items, 'deadline'));
        self::assertSame([2026], array_values(array_unique(array_column(array_column($items, 'period'), 'year'))));
        self::assertSame($extended === [] ? [] : ['advisor_or_audit'], array_column($items, 'condition'), 'Podmínku nese jen šestiměsíční termín.');
        self::assertSame($extended === [] ? [] : ['/admin/settings?tab=accounting'], array_column($items, 'condition_link'));
        self::assertSame([], $income('2026-12-28', 60), 'V běžném okně přehledu na konci roku nic nepřibude.');
        self::assertSame($extended, array_column($income('2027-06-15', 60), 'deadline'), 'Po uplynutí kratších lhůt zbude jen šestiměsíční.');

        if ($taxpayer === 'po' && $extended !== []) {
            $pdo->prepare("INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, variant, variant_seq, inputs) VALUES (?, 2026, 'po', 'radne', 1, ?)")
                ->execute([$this->supplierId, json_encode(['filing_deadline' => '2027-06-30'])]);
            $confirmed = $income('2027-06-15', 60);
            self::assertSame([['2027-06-30', null]], array_map(static fn (array $i): array => [$i['deadline'], $i['condition'] ?? null], $confirmed), 'Zadaná lhůta platí bez podmínky.');
        }
    }

    /** Období před změnou roku má jedinou lhůtu 3 měsíce, část před vstupem do likvidace 30 dnů; poradce je neprodlouží. */
    public function testFixedDeadlinesOfChangedYear(): void
    {
        $this->configure('monthly', 'po');
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM accounting_periods WHERE supplier_id = ?')->execute([$this->supplierId]);
        $pdo->prepare('INSERT INTO accounting_supplier_settings (supplier_id, statutory_audit) VALUES (?, 1) ON DUPLICATE KEY UPDATE statutory_audit = 1')->execute([$this->supplierId]);
        $periods = new \MyInvoice\Repository\AccountingPeriodRepository($this->db);
        $periods->create($this->supplierId, 2025, '2025-01-01', '2025-12-31');
        $first = $periods->create($this->supplierId, 2026, '2026-01-01', '2026-06-30');
        $second = $periods->create($this->supplierId, 20262, '2026-07-01', '2027-06-30');
        $deadlines = fn (string $today): array => array_values(array_map(static fn (array $i): array => [$i['period']['year'], $i['deadline'], $i['condition'] ?? null, $i['link']],
            array_filter($this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable($today), 40), static fn (array $i): bool => $i['type'] === 'income_tax_deadline')));

        self::assertSame([[2026, '2026-10-01', null, '/reports/income-tax?year=2026']], $deadlines('2026-09-15'));
        // Hospodářský rok do 30. 6. 2027: 1. 10. 2027, 1. 11. 2027 a s auditem 3. 1. 2028 (1. 1. svátek a sobota).
        self::assertSame([[20262, '2027-10-01', null, '/reports/income-tax?year=20262']], $deadlines('2027-09-15'));
        self::assertSame([[20262, '2028-01-03', 'advisor_or_audit', '/reports/income-tax?year=20262']], $deadlines('2027-12-15'));

        $pdo->prepare('UPDATE accounting_periods SET ends_on = ? WHERE id = ?')->execute(['2026-04-14', $first]);
        $pdo->prepare('UPDATE accounting_periods SET starts_on = ?, ends_on = ? WHERE id = ?')->execute(['2026-04-15', '2026-12-31', $second]);
        self::assertContains([2026, '2026-05-15', null, '/reports/income-tax?year=2026'], $deadlines('2026-05-05'));
    }

    public function testShLinksKeepMonthlyPeriodForQuarterlyPayerInCalendarAndActions(): void
    {
        $this->configure('quarterly', 'po');
        $pdo = $this->db->pdo();
        $country = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'DE'")->fetchColumn();
        $currency = (int) $pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn();
        $vat = (int) $pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $user = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->prepare(
            "INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, dic, main_email, currency_default_id)
             VALUES (?, '__SH_PERIOD_TEST__', 'Test 1', 'Berlin', '10000', ?, 'DE999999999', 'sh@example.invalid', ?)"
        )->execute([$this->supplierId, $country, $currency]);
        $client = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO invoices (supplier_id, client_id, issue_date, tax_date, due_date, currency_id, status, created_by)
             VALUES (?, ?, '2025-12-10', '2025-12-10', '2025-12-24', ?, 'issued', ?)"
        )->execute([$this->supplierId, $client, $currency, $user]);
        $invoice = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO invoice_items (invoice_id, description, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                                        total_without_vat, total_vat, total_with_vat, vat_classification_code)
             VALUES (?, 'Test service', 1000, ?, 0, 1000, 0, 1000, '22')"
        )->execute([$invoice, $vat]);
        $now = new \DateTimeImmutable('2026-01-20');
        $sh = $this->findByType($this->crm->taxCalendarItems($this->supplierId, $now, 45), 'shv_deadline');
        self::assertNotNull($sh);
        self::assertSame('/reports/shv?year=2025&month=12&period=monthly', $sh['link']);
        self::assertSame(['year' => 2025, 'month' => 12, 'quarter' => null], $sh['period'] ?? null);
        $action = $this->findByType($this->crm->actionItems($this->supplierId, null, $now)['items'], 'shv_deadline');
        self::assertNotNull($action);
        self::assertSame($sh['link'], $action['link']);
    }

    /** Počet dnů do termínu nezávisí na hodině: večer před termínem zbývá jeden den, ne nula. */
    public function testDaysToDeadlineDoNotDependOnTimeOfDay(): void
    {
        $this->configure('monthly', 'po');
        foreach (['2026-06-19' => 6, '2026-06-24' => 1, '2026-06-25' => 0] as $day => $days) {
            foreach (['00:00:00', '09:30:00', '23:59:59'] as $time) {
                $now = new \DateTimeImmutable("$day $time");
                $item = $this->findByType($this->crm->taxCalendarItems($this->supplierId, $now, 45), 'tax_deadline');
                self::assertSame(['2026-06-25', $days], [$item['deadline'], $item['days']], "$day $time");
                self::assertSame($days, $this->crm->nextTaxDeadline($this->supplierId, $now)['days'], "Přehled firem $day $time");
            }
        }
    }

    /**
     * Hospodářský rok 1. 7. až 30. 6.: lhůta běží od konce účetního období (§ 136 odst. 1 a 2 DŘ)
     * a položka vede na přiznání pod označením období (rok jeho začátku).
     */
    public function testFiscalYearDeadlinesRunFromTheEndOfTheAccountingPeriod(): void
    {
        $this->usePeriods([[2025, '2025-07-01', '2026-06-30'], [2026, '2026-07-01', '2027-06-30']]);

        $income = $this->incomeTaxItems('2026-08-10');
        self::assertSame(['2026-10-01', '2026-11-02'], array_column($income, 'deadline'));
        self::assertSame(['Přiznání DPPO (papírově)', 'Přiznání DPPO (elektronicky)'], array_column($income, 'title'));
        foreach ($income as $item) {
            self::assertSame('/reports/income-tax?year=2025', $item['link']);
            self::assertSame(['year' => 2025, 'month' => null, 'quarter' => null], $item['period']);
            self::assertFalse($item['submitted']);
        }

        $this->archiveSubmission('dppdp9', 2026, null, null);
        self::assertSame([false, false], array_column($this->incomeTaxItems('2026-08-10'), 'submitted'), 'Podání jiného období se nepočítá.');
        $this->archiveSubmission('dppdp9', 2025, null, null);
        self::assertSame([true, true], array_column($this->incomeTaxItems('2026-08-10'), 'submitted'));

        self::assertSame([], $this->incomeTaxItems('2027-03-15'), 'V březnu hospodářskému roku žádný termín nekončí.');
        $next = $this->incomeTaxItems('2027-09-01');
        self::assertSame(['2027-10-01', '2027-11-01'], array_column($next, 'deadline'));
        self::assertSame('/reports/income-tax?year=2026', $next[0]['link']);
    }

    /** Nezaložená období hospodářského roku doplní nastavení firmy. */
    public function testFiscalYearDeadlinesWithoutStoredPeriodsFollowCompanySetting(): void
    {
        $this->usePeriods([]);
        $this->db->pdo()->prepare('UPDATE supplier SET fiscal_year_start_month = 4 WHERE id = ?')->execute([$this->supplierId]);

        $income = $this->incomeTaxItems('2026-06-10');
        self::assertSame(['2026-07-01', '2026-08-03'], array_column($income, 'deadline'));
        self::assertSame('/reports/income-tax?year=2025', $income[0]['link']);
    }

    /** Prodloužené první období končí až příštím rokem, do té doby se žádné přiznání nepodává. */
    public function testProlongedFirstPeriodHasNoDeadlineBeforeItEnds(): void
    {
        $this->usePeriods([[2026, '2025-10-15', '2026-12-31']]);

        self::assertSame([], $this->incomeTaxItems('2026-03-15'));
        $income = $this->incomeTaxItems('2027-03-15');
        self::assertSame(['2027-04-01', '2027-05-03'], array_column($income, 'deadline'));
        self::assertSame('/reports/income-tax?year=2026', $income[0]['link']);
    }

    /** @param list<array{int,string,string}> $periods označení, začátek, konec */
    private function usePeriods(array $periods): void
    {
        $this->supplierId = $this->createIsolatedSupplier($this->db->pdo(), $this->supplierId);
        $this->configure('monthly', 'po');
        $stmt = $this->db->pdo()->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, ?, ?, ?, 'open')");
        foreach ($periods as $period) {
            $stmt->execute([$this->supplierId, ...$period]);
        }
    }

    /** @return list<array<string,mixed>> */
    private function incomeTaxItems(string $today): array
    {
        return array_values(array_filter(
            $this->crm->taxCalendarItems($this->supplierId, new \DateTimeImmutable($today), 90),
            static fn (array $item): bool => $item['type'] === 'income_tax_deadline',
        ));
    }
}
