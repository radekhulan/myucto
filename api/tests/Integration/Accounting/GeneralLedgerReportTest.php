<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\GeneralLedgerService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Integrační test hlavní knihy (Epic F2, T5): měsíční obraty MD/D sedí per účet
 * a měsíc, KS = PS + obraty a totals MD == D. Kontroly rovnosti v haléřích.
 * Dále T6 (hledání dle protistrany/položky, follow-up feature): EXISTS filtry na
 * dodavatele/odběratele/text položky zdrojového dokladu musí omezit agregaci
 * (turnover/PS) jen na odpovídající zápisy a přitom zachovat Σ MD == Σ D.
 *
 * Vše běží v jedné transakci, kterou tearDown rollbackne. Soft-skip bez cfg.php.
 */
#[Group('integration')]
final class GeneralLedgerReportTest extends TestCase
{
    private const YEAR = 2099;

    private Connection $db;
    private PostingService $posting;
    private GeneralLedgerService $generalLedger;
    private AccountingPeriodRepository $periods;

    private int $supplierId = 0;
    private int $userId = 0;
    private int $periodId = 0;
    private int $countryId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private float $vatRatePercent = 0.0;
    private int $seq = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db            = $container->get(Connection::class);
            $this->posting       = $container->get(PostingService::class);
            $this->generalLedger = $container->get(GeneralLedgerService::class);
            $this->periods       = $container->get(AccountingPeriodRepository::class);
            $seeder              = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier/user) v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        // Izolovaný supplier (kopie FK hodnot z prvního): kumulativní PS rozvahových
        // účtů (R6) jde přes celou historii deníku, sdílený dev supplier s reálnými
        // zápisy by rozbil bilanční asserty a previousPeriod.
        $isoStmt = $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
             SELECT ?, "Testovací", "Praha", "11000", country_id, ?, default_currency_id, default_vat_rate_id
               FROM supplier WHERE id = ?'
        );
        $isoStmt->execute(['Izolovaný test s.r.o.', 'izolace@example.com', $this->supplierId]);
        $this->supplierId = (int) $pdo->lastInsertId();

        $seeder->seedForSupplier($this->supplierId);
        $this->periodId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');

        // Referenční číselníky pro T6 fixtures (klienti/faktury) — country_id a
        // currency_default_id zdědil izolovaný supplier z prvního (FK bez tenant
        // vazby, viz komentář výše), vat_rate jen první existující kód.
        $supRow = $pdo->query(
            "SELECT country_id, default_currency_id, default_vat_rate_id FROM supplier WHERE id = {$this->supplierId}"
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $this->countryId = (int) ($supRow['country_id'] ?? 0);
        $this->currencyId = (int) ($supRow['default_currency_id'] ?? 0);
        $this->vatRateId = (int) ($supRow['default_vat_rate_id'] ?? 0);
        if ($this->vatRateId === 0) {
            $this->vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        }
        $this->vatRatePercent = (float) ($pdo->query(
            "SELECT rate_percent FROM vat_rates WHERE id = {$this->vatRateId}"
        )->fetchColumn() ?: 0);
        if ($this->countryId === 0 || $this->currencyId === 0 || $this->vatRateId === 0) {
            $this->markTestSkipped('Chybí referenční číselník (country/currency/vat_rate).');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    // ── T5 ────────────────────────────────────────────────────────────────

    public function testMonthlyTurnoversClosingBalancesAndTotals(): void
    {
        $this->manual([
            self::l('211', 'debit', 1000.00),
            self::l('602', 'credit', 1000.00),
        ], self::YEAR . '-01-10');
        $this->manual([
            self::l('518', 'debit', 400.00),
            self::l('211', 'credit', 400.00),
        ], self::YEAR . '-02-05');
        $this->manual([
            self::l('211', 'debit', 250.00),
            self::l('602', 'credit', 250.00),
        ], self::YEAR . '-02-20');

        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null);

        self::assertCount(12, $data['months'], 'Default rozsah = celé období (12 měsíců).');
        self::assertSame(self::YEAR . '-01', $data['months'][0]);
        self::assertSame(self::YEAR . '-12', $data['months'][11]);

        $a211 = $this->accountByCode($data['accounts'], '211');
        self::assertNotNull($a211);
        self::assertSame(self::cents(1000.00), self::cents($a211['months'][self::YEAR . '-01']['md']), '211 leden MD.');
        self::assertSame(0, self::cents($a211['months'][self::YEAR . '-01']['d']), '211 leden D.');
        self::assertSame(self::cents(250.00), self::cents($a211['months'][self::YEAR . '-02']['md']), '211 únor MD.');
        self::assertSame(self::cents(400.00), self::cents($a211['months'][self::YEAR . '-02']['d']), '211 únor D.');
        self::assertSame(0, self::cents($a211['months'][self::YEAR . '-03']['md']), 'Březen bez pohybu.');

        $a602 = $this->accountByCode($data['accounts'], '602');
        self::assertNotNull($a602);
        self::assertSame(self::cents(1000.00), self::cents($a602['months'][self::YEAR . '-01']['d']));
        self::assertSame(self::cents(250.00), self::cents($a602['months'][self::YEAR . '-02']['d']));

        // per účet: Σ měsíců == obrat; KS = PS + obraty
        foreach ($data['accounts'] as $acc) {
            $mMd = 0;
            $mD  = 0;
            foreach ($acc['months'] as $m) {
                $mMd += self::cents($m['md']);
                $mD  += self::cents($m['d']);
            }
            self::assertSame(self::cents($acc['turnover_md']), $mMd, 'Σ měsíčních MD == obrat MD (' . $acc['account_code'] . ').');
            self::assertSame(self::cents($acc['turnover_d']), $mD, 'Σ měsíčních D == obrat D (' . $acc['account_code'] . ').');

            $delta = self::cents($acc['opening_md']) - self::cents($acc['opening_d'])
                   + self::cents($acc['turnover_md']) - self::cents($acc['turnover_d']);
            $ksMd = $delta > 0 ? $delta : 0;
            $ksD  = $delta > 0 ? 0 : -$delta;
            self::assertSame($ksMd, self::cents($acc['closing_md']), 'KS MD = PS + obraty (' . $acc['account_code'] . ').');
            self::assertSame($ksD, self::cents($acc['closing_d']), 'KS D = PS + obraty (' . $acc['account_code'] . ').');
        }

        self::assertSame(self::cents(850.00), self::cents($a211['closing_md']), '211 KS = 1000 − 400 + 250.');
        self::assertSame(self::cents(1250.00), self::cents($a602['closing_d']), '602 KS D.');

        // totals MD == D (obraty i KS)
        self::assertSame(self::cents($data['totals']['turnover_md']), self::cents($data['totals']['turnover_d']), 'Totals obrat MD == D.');
        self::assertSame(self::cents($data['totals']['closing_md']), self::cents($data['totals']['closing_d']), 'Totals KS MD == D.');
        self::assertSame(self::cents(1650.00), self::cents($data['totals']['turnover_md']));
        self::assertSame(0, $data['draft_count']);
    }

    public function testOpeningBalanceWindowFromMidPeriod(): void
    {
        $this->manual([
            self::l('211', 'debit', 1000.00),
            self::l('602', 'credit', 1000.00),
        ], self::YEAR . '-01-10');

        $data = $this->generalLedger->build($this->supplierId, $this->periodId, self::YEAR . '-02-01', null);

        self::assertSame(self::YEAR . '-02', $data['months'][0], 'Měsíce začínají únorem.');
        $a211 = $this->accountByCode($data['accounts'], '211');
        self::assertNotNull($a211, 'Účet s PS bez pohybu v rozsahu zůstává v knize.');
        self::assertSame(self::cents(1000.00), self::cents($a211['opening_md']), 'PS 211 = lednový pohyb.');
        self::assertSame(0, self::cents($a211['turnover_md']));
        self::assertSame(self::cents(1000.00), self::cents($a211['closing_md']), 'KS = PS + (nulové) obraty.');
    }

    public function testAllPeriodsCombinesYearsWithoutTechnicalClosingAndOpeningEntries(): void
    {
        $this->manual([
            self::l('211', 'debit', 1000.00),
            self::l('602', 'credit', 1000.00),
        ], self::YEAR . '-06-10');
        $this->insertJournalEntry('closing', $this->periodId, '702', '211', 1000.00, self::YEAR . '-12-31');

        $secondPeriodId = $this->periods->create(
            $this->supplierId,
            self::YEAR + 1,
            (self::YEAR + 1) . '-01-01',
            (self::YEAR + 1) . '-12-31',
        );
        $this->periodId = $secondPeriodId;
        $this->insertJournalEntry('opening', $this->periodId, '211', '701', 1000.00, (self::YEAR + 1) . '-01-01');
        $this->manual([
            self::l('211', 'debit', 200.00),
            self::l('602', 'credit', 200.00),
        ], (self::YEAR + 1) . '-03-15');

        $data = $this->generalLedger->buildAllPeriods($this->supplierId);

        self::assertTrue($data['all_periods']);
        self::assertNull($data['period']);
        self::assertSame(self::YEAR . '-01-01', $data['from']);
        self::assertSame((self::YEAR + 1) . '-12-31', $data['to']);
        self::assertCount(24, $data['months']);
        $account = $this->accountByCode($data['accounts'], '211');
        self::assertNotNull($account);
        self::assertSame(self::cents(1200.00), self::cents($account['turnover_md']));
        self::assertSame(0, self::cents($account['turnover_d']));
        self::assertSame(self::cents(1200.00), self::cents($account['closing_md']));
    }

    /**
     * Otevírací zápis prvního dne období patří do PS, ne do lednového obratu —
     * a to i v MĚSÍČNÍM rozpadu. Dokud měsíční agregace technický zápis
     * nevylučovala, hlásil leden obrat o celý počáteční stav vyšší, než kolik
     * dával obratový sloupec téhož řádku; nesrovnalost se projevila až při
     * rozkliknutí měsíce na jednotlivé řádky deníku.
     */
    public function testOpeningEntryStaysOutOfMonthlyTurnover(): void
    {
        $this->insertJournalEntry('opening', $this->periodId, '211', '411', 5000.00, self::YEAR . '-01-01');
        $this->manual([
            self::l('211', 'debit', 1000.00),
            self::l('602', 'credit', 1000.00),
        ], self::YEAR . '-01-10');

        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null);

        $a211 = $this->accountByCode($data['accounts'], '211');
        self::assertNotNull($a211);
        self::assertSame(self::cents(5000.00), self::cents($a211['opening_md']), 'Otevírací zápis = PS.');
        self::assertSame(self::cents(1000.00), self::cents($a211['turnover_md']), 'Obrat za období bez otevíracího zápisu.');
        self::assertSame(
            self::cents(1000.00),
            self::cents($a211['months'][self::YEAR . '-01']['md']),
            'Lednový obrat nesmí obsahovat otevírací zápis.',
        );

        foreach ($data['accounts'] as $acc) {
            $mMd = 0;
            $mD  = 0;
            foreach ($acc['months'] as $m) {
                $mMd += self::cents($m['md']);
                $mD  += self::cents($m['d']);
            }
            self::assertSame(self::cents($acc['turnover_md']), $mMd, 'Σ měsíčních MD == obrat MD (' . $acc['account_code'] . ').');
            self::assertSame(self::cents($acc['turnover_d']), $mD, 'Σ měsíčních D == obrat D (' . $acc['account_code'] . ').');
        }
    }

    // ── T6: hledání dle dodavatele/odběratele/položky faktury ─────────────────

    public function testVendorFilterLimitsAggregationToMatchingPurchaseInvoice(): void
    {
        $vendorId = $this->insertClient('Beta Dodavatel a.s.');
        $clientId = $this->insertClient('Alfa Klient s.r.o.');

        $invoiceId = $this->insertInvoiceWithItem($clientId, 'Konzultace Alfa', 1000.00, self::YEAR . '-03-10');
        $this->insertJournalEntry('invoice', $invoiceId, '311', '602', 1000.00, self::YEAR . '-03-10');

        $purchaseId = $this->insertPurchaseWithItem($vendorId, 'Software licence', 700.00, self::YEAR . '-04-05');
        $this->insertJournalEntry('purchase_invoice', $purchaseId, '518', '321', 700.00, self::YEAR . '-04-05');

        // Bez filtru — obě strany (vydaná i přijatá) jsou v knize.
        $all = $this->generalLedger->build($this->supplierId, $this->periodId, null, null);
        self::assertNotNull($this->accountByCode($all['accounts'], '311'));
        self::assertNotNull($this->accountByCode($all['accounts'], '518'));

        // Filtr na dodavatele „Beta" — jen přijatá faktura (518/321); vydaná (311/602) zmizí,
        // protože EXISTS gate je binární per CELÝ zápis (žádné znásobení/rozbití agregace).
        $filtered = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, ['vendor' => 'beta']);
        self::assertNull($this->accountByCode($filtered['accounts'], '311'), '311 (odběratel) nesmí zůstat po filtru na dodavatele.');
        self::assertNull($this->accountByCode($filtered['accounts'], '602'), '602 (výnos vydané FV) nesmí zůstat po filtru na dodavatele.');
        $acc518 = $this->accountByCode($filtered['accounts'], '518');
        $acc321 = $this->accountByCode($filtered['accounts'], '321');
        self::assertNotNull($acc518);
        self::assertNotNull($acc321);
        self::assertSame(self::cents(700.00), self::cents($acc518['turnover_md']));
        self::assertSame(self::cents(700.00), self::cents($acc321['turnover_d']));

        // Zápis zůstává vyvážený i po filtru (Σ MD == Σ D nad přeživší podmnožinou zápisů).
        self::assertSame(
            self::cents($filtered['totals']['turnover_md']),
            self::cents($filtered['totals']['turnover_d']),
            'EXISTS na úrovni zápisu nesmí rozbít Σ MD == Σ D.',
        );

        // Neexistující dodavatel → žádný účet v knize.
        $noMatch = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, ['vendor' => 'Neexistuje s.r.o.']);
        self::assertSame([], $noMatch['accounts']);
    }

    public function testClientFilterLimitsAggregationToMatchingInvoice(): void
    {
        $vendorId = $this->insertClient('Gama Dodavatel s.r.o.');
        $clientId = $this->insertClient('Delta Klient a.s.');

        $invoiceId = $this->insertInvoiceWithItem($clientId, 'Vývoj software', 500.00, self::YEAR . '-05-12');
        $this->insertJournalEntry('invoice', $invoiceId, '311', '602', 500.00, self::YEAR . '-05-12');

        $purchaseId = $this->insertPurchaseWithItem($vendorId, 'Kancelářské potřeby', 300.00, self::YEAR . '-06-01');
        $this->insertJournalEntry('purchase_invoice', $purchaseId, '518', '321', 300.00, self::YEAR . '-06-01');

        // Filtr na odběratele „Delta" — jen vydaná faktura (311/602); přijatá (518/321) zmizí.
        $filtered = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, ['client' => 'delta']);
        self::assertNull($this->accountByCode($filtered['accounts'], '518'), '518 (dodavatel) nesmí zůstat po filtru na odběratele.');
        $acc311 = $this->accountByCode($filtered['accounts'], '311');
        $acc602 = $this->accountByCode($filtered['accounts'], '602');
        self::assertNotNull($acc311);
        self::assertNotNull($acc602);
        self::assertSame(self::cents(500.00), self::cents($acc311['turnover_md']));
        self::assertSame(self::cents(500.00), self::cents($acc602['turnover_d']));
        self::assertSame(
            self::cents($filtered['totals']['turnover_md']),
            self::cents($filtered['totals']['turnover_d']),
        );
    }

    public function testItemFilterMatchesInvoiceOrPurchaseItemText(): void
    {
        $vendorId = $this->insertClient('Epsilon Dodavatel s.r.o.');
        $clientId = $this->insertClient('Zeta Klient a.s.');

        $invoiceId = $this->insertInvoiceWithItem($clientId, 'Konzultace Lenovo notebooky', 800.00, self::YEAR . '-07-15');
        $this->insertJournalEntry('invoice', $invoiceId, '311', '602', 800.00, self::YEAR . '-07-15');

        $purchaseId = $this->insertPurchaseWithItem($vendorId, 'Software licence Adobe', 450.00, self::YEAR . '-08-20');
        $this->insertJournalEntry('purchase_invoice', $purchaseId, '518', '321', 450.00, self::YEAR . '-08-20');

        // „lenovo" hledá jen v položce vydané faktury → jen 311/602.
        $byInvoiceItem = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, ['item' => 'lenovo']);
        self::assertNotNull($this->accountByCode($byInvoiceItem['accounts'], '311'));
        self::assertNull($this->accountByCode($byInvoiceItem['accounts'], '518'));

        // „licence" hledá jen v položce přijaté faktury → jen 518/321.
        $byPurchaseItem = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, ['item' => 'licence']);
        self::assertNotNull($this->accountByCode($byPurchaseItem['accounts'], '518'));
        self::assertNull($this->accountByCode($byPurchaseItem['accounts'], '311'));
        self::assertSame(
            self::cents($byPurchaseItem['totals']['turnover_md']),
            self::cents($byPurchaseItem['totals']['turnover_d']),
        );
    }

    public function testDetailedExportAcrossBatchesMatchesSummaryAndChronologicalBalances(): void
    {
        $this->manual([self::l('518', 'debit', 10.11), self::l('211', 'credit', 10.11)], '2099-01-01');
        // Záměrně obrácené pořadí vložení; dva řádky stejného účtu v jednom zápisu.
        $this->manual([self::l('518', 'debit', 4.44), self::l('211', 'credit', 4.44)], '2099-03-02');
        $this->manual([self::l('518', 'debit', 1.11), self::l('518', 'debit', 2.22), self::l('211', 'credit', 3.33)], '2099-03-01');
        $data = $this->generalLedger->build($this->supplierId, $this->periodId, '2099-02-01', null);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '5', '5');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $events = iterator_to_array($detail->events($this->supplierId, $data, [], false, 1));
        self::assertSame(['start', 'line', 'line', 'line', 'end'], array_column($events, 'kind'));
        self::assertEquals(10.11, $events[0]['account']['opening_md']);
        self::assertEquals([11.22, 13.44, 17.88], array_column(array_column(array_slice($events, 1, 3), 'item'), 'balance'));
        self::assertSame('211', $events[1]['item']['counter_accounts']);
        self::assertEquals(17.88, $events[4]['account']['closing_md']);
    }

    /**
     * Rozpis má číslo dokladu ve sloupci Doklad, popis řádku proto bez hlavičky dokladu,
     * pokladny a protistrany, stejně jako deník se sloupci Doklad a Firma.
     */
    public function testDetailedExportShowsShortDescriptionLikeJournal(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO cash_registers (supplier_id, name, currency_code, account_code, is_default, is_active)
             VALUES (?, 'Pokladna Hlavní', 'CZK', '211', 1, 1)"
        )->execute([$this->supplierId]);
        $registerId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO cash_documents (supplier_id, register_id, doc_type, doc_number, purpose, issue_date, tax_date,
                                         partner_name, description, total_amount, status, created_by)
             VALUES (?, ?, 'out', 'VPD-2099-0001', 'other', '2099-03-01', '2099-03-01', 'Jan Novák',
                     '2099012 - Úhrada faktury přijaté', 100.00, 'posted', ?)"
        )->execute([$this->supplierId, $registerId, $this->userId]);
        $cashId = (int) $pdo->lastInsertId();
        $cashEntry = $this->insertJournalEntry('cash', $cashId, '321', '211', 100.00, '2099-03-01');

        $vendorId = $this->insertClient('Dodavatel Popis s.r.o.');
        $purchaseId = $this->insertPurchaseWithItem($vendorId, 'kancelářský papír', 50.00, '2099-03-02');
        $purchaseEntry = $this->insertJournalEntry('purchase_invoice', $purchaseId, '501', '321', 50.00, '2099-03-02');
        $manualEntry = $this->manual([self::l('518', 'debit', 7.00), self::l('211', 'credit', 7.00)], '2099-03-03',
            ['description' => 'Ruční přeúčtování nákladů']);

        $builder = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\JournalDescriptionBuilder::class);
        $set = $pdo->prepare('UPDATE journal_entries SET description = ? WHERE id = ?');
        $set->execute([$builder->forSource($this->supplierId, 'cash', $cashId), $cashEntry]);
        $set->execute([$builder->forSource($this->supplierId, 'purchase_invoice', $purchaseId), $purchaseEntry]);
        $stored = $pdo->query("SELECT description FROM journal_entries WHERE id = {$cashEntry}")->fetchColumn();
        self::assertSame('VPD-2099-0001 — Pokladna Hlavní — Jan Novák — 2099012 - Úhrada faktury přijaté', $stored);

        // Storno pokladního zápisu nese typ zdroje původního dokladu; text „Storno …“ musí zůstat.
        $stornoEntry = $this->posting->reverse($this->supplierId, $cashEntry, [
            'entry_date' => '2099-03-04', 'description' => 'Storno VPD-2099-0001: chyba — duplicita',
            'posted_by' => $this->userId, 'user_id' => $this->userId,
        ]);
        // Prázdné číslo zápisu (ne NULL) se doplní z dokladu stejně jako v deníku.
        $pdo->prepare("UPDATE journal_entries SET document_no = '' WHERE id = ?")->execute([$cashEntry]);
        // Faktura bez věcného textu: zkrácení by nechalo jen protistranu, popis zůstane celý.
        $clientId = $this->insertClient('Odběratel Popis s.r.o.');
        $invoiceId = $this->insertInvoiceWithItem($clientId, 'ignorováno', 30.00, '2099-03-05');
        $invoiceEntry = $this->insertJournalEntry('invoice', $invoiceId, '311', '602', 30.00, '2099-03-05');
        $invoiceNo = (string) $pdo->query("SELECT varsymbol FROM invoices WHERE id = {$invoiceId}")->fetchColumn();
        $set->execute(['FV ' . $invoiceNo . ' — Odběratel Popis s.r.o.', $invoiceEntry]);
        // Doklad bez jakéhokoli čísla: sloupec Doklad zůstane prázdný, proto se popis nezkracuje.
        $unnumbered = $this->insertPurchaseWithItem($vendorId, 'bez čísla', 20.00, '2099-03-06');
        $pdo->prepare("UPDATE purchase_invoices SET varsymbol = NULL, vendor_invoice_number = '' WHERE id = ?")->execute([$unnumbered]);
        $unnumberedEntry = $this->insertJournalEntry('purchase_invoice', $unnumbered, '501', '321', 20.00, '2099-03-06');
        $unnumberedText = 'PF #' . $unnumbered . ' — Dodavatel Popis s.r.o. — bez čísla';
        $set->execute([$unnumberedText, $unnumberedEntry]);
        // Bankovní pohyb bez věcného textu (text nese jméno protistrany, např. úrok): zůstane protistrana.
        $pdo->prepare(
            "INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date, statement_number)
             VALUES (?, 'popis.gpc', ?, '1000000005', '0100', 'CZK', '2099-03-07', '2099/003')"
        )->execute([$this->supplierId, hash('sha256', 'popis-' . $this->supplierId)]);
        $pdo->prepare(
            "INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, counterparty_name)
             VALUES (?, '2099-03-07', 5.00, 'CZK', 'Připsaný úrok')"
        )->execute([(int) $pdo->lastInsertId()]);
        $bankTx = (int) $pdo->lastInsertId();
        $bankEntry = $this->insertJournalEntry('bank', $bankTx, '221', '662', 5.00, '2099-03-07');
        $pdo->prepare("UPDATE journal_entries SET document_no = 'BV-POPIS-1' WHERE id = ?")->execute([$bankEntry]);
        $set->execute([$builder->forSource($this->supplierId, 'bank', $bankTx), $bankEntry]);
        // Výpis se v popisu jmenuje číslem účtu stejně jako při zaúčtování pohybu.
        self::assertSame('Banka 1000000005/0100 — příchozí platba — Připsaný úrok',
            $pdo->query("SELECT description FROM journal_entries WHERE id = {$bankEntry}")->fetchColumn());
        $vendorNo = (string) $pdo->query("SELECT vendor_invoice_number FROM purchase_invoices WHERE id = {$purchaseId}")->fetchColumn();

        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null);
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $rows = [];
        foreach ($detail->events($this->supplierId, $data, [], false, 1) as $event) {
            if ($event['kind'] === 'line') {
                $rows[(int) $event['item']['entry_id']][] = [$event['item']['document_no'], $event['item']['description']];
            }
        }
        // Zápisy bez document_no (starší zápisy dokladů) dostanou číslo z dokladu jako v deníku,
        // jinak by po zkrácení popisu identifikace dokladu zmizela.
        self::assertSame(array_fill(0, 2, ['VPD-2099-0001', '2099012 - Úhrada faktury přijaté']), $rows[$cashEntry]);
        self::assertSame(array_fill(0, 2, [$vendorNo, 'kancelářský papír']), $rows[$purchaseEntry]);
        self::assertSame('Ruční přeúčtování nákladů', $rows[$manualEntry][0][1]);
        self::assertSame(array_fill(0, 2, ['VPD-2099-0001', 'Storno VPD-2099-0001: chyba — duplicita']), $rows[$stornoEntry]);
        self::assertSame(array_fill(0, 2, [null, $unnumberedText]), $rows[$unnumberedEntry]);
        self::assertSame(array_fill(0, 2, ['BV-POPIS-1', 'Připsaný úrok']), $rows[$bankEntry]);
        self::assertSame(array_fill(0, 2, [$invoiceNo, 'FV ' . $invoiceNo . ' — Odběratel Popis s.r.o.']), $rows[$invoiceEntry]);
    }

    /**
     * Údaje dokladu pro krátký popis se načítají jednou na dávku: počet dotazů rozpisu
     * v jedné dávce nezávisí na počtu zápisů (dotaz pro každý zápis by s nimi rostl).
     */
    public function testDetailedExportDescriptionQueriesDoNotGrowWithEntries(): void
    {
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $count = function () use ($detail): int {
            $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null);
            $questions = fn (): int => (int) $this->db->pdo()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
            iterator_to_array($detail->events($this->supplierId, $data, [], false)); // zahřátí pamětí služeb
            $before = $questions();
            iterator_to_array($detail->events($this->supplierId, $data, [], false));
            return $questions() - $before;
        };
        for ($i = 1; $i <= 3; $i++) {
            $this->manual([self::l('518', 'debit', $i), self::l('211', 'credit', $i)], '2099-03-0' . $i, ['description' => 'Zápis ' . $i]);
        }
        $few = $count();
        for ($i = 4; $i <= 9; $i++) {
            $this->manual([self::l('518', 'debit', $i), self::l('211', 'credit', $i)], '2099-03-0' . $i, ['description' => 'Zápis ' . $i]);
        }
        self::assertSame($few, $count());
    }

    public function testDetailedExportUsesSameSourceAndDimensionFilters(): void
    {
        $vendor = $this->insertClient('Syntetický dodavatel exportu');
        $purchase = $this->insertPurchaseWithItem($vendor, 'Testovaný materiál', 12.34, '2099-03-01');
        $entry = $this->insertJournalEntry('purchase_invoice', $purchase, '518', '321', 12.34, '2099-03-01');
        $this->manual([self::l('518', 'debit', 99), self::l('211', 'credit', 99)], '2099-03-02');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET cost_center = ? WHERE supplier_id = ? AND entry_id = ? AND side = ?')
            ->execute(['DEMO', $this->supplierId, $entry, 'debit']);
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        foreach ([['vendor' => 'Syntetický dodavatel exportu'], ['item' => 'Testovaný materiál'],
            ['dimension' => new \MyInvoice\Service\Accounting\Dimension\DimensionFilter(999999, 999999, [999999], ['DEMO'])]] as $filters) {
            $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, $filters);
            $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '5', '5');
            $events = iterator_to_array($detail->events($this->supplierId, $data, $filters, false, 1));
            self::assertCount(3, $events);
            self::assertEquals(12.34, $events[1]['item']['amount']);
        }
    }

    public function testDetailedExportAllPeriodsAndEmptyRange(): void
    {
        $this->manual([self::l('518', 'debit', 10), self::l('211', 'credit', 10)], '2099-01-01');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        foreach ([false, true] as $afterClosing) {
            $data = $this->generalLedger->buildAllPeriods($this->supplierId, null, null, false, [], $afterClosing);
            $events = iterator_to_array($detail->events($this->supplierId, $data, [], $afterClosing, 1));
            self::assertSame(['start', 'line', 'end', 'start', 'line', 'end'], array_column($events, 'kind'));
            $empty = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '9', '9');
            self::assertSame([], iterator_to_array($detail->events($this->supplierId, $empty, [], $afterClosing)));
        }
    }

    /**
     * Za všechna období patří otevírací zápis druhého roku do rozpisu jen v knize po
     * uzávěrce (vedle závěrkového zápisu prvního roku). Před uzávěrkou ho souhrn
     * vynechává, rozpis tedy taky, jinak by rozpis 211 hlásil nesoulad.
     */
    public function testDetailedExportAllPeriodsKeepsSecondYearOpeningOnlyAfterClosing(): void
    {
        $this->manual([self::l('211', 'debit', 1000.00), self::l('602', 'credit', 1000.00)], self::YEAR . '-06-10');
        $this->insertJournalEntry('closing', $this->periodId, '702', '211', 1000.00, self::YEAR . '-12-31');
        $this->periodId = $this->periods->create($this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31');
        $this->insertJournalEntry('opening', $this->periodId, '211', '701', 1000.00, (self::YEAR + 1) . '-01-01');
        $this->manual([self::l('211', 'debit', 200.00), self::l('602', 'credit', 200.00)], (self::YEAR + 1) . '-03-15');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $expected = [
            false => [[self::YEAR . '-06-10', 'debit', 1000.0], [(self::YEAR + 1) . '-03-15', 'debit', 200.0]],
            true => [
                [self::YEAR . '-06-10', 'debit', 1000.0],
                [self::YEAR . '-12-31', 'credit', 1000.0],
                [(self::YEAR + 1) . '-01-01', 'debit', 1000.0],
                [(self::YEAR + 1) . '-03-15', 'debit', 200.0],
            ],
        ];
        foreach ([false, true] as $afterClosing) {
            $data = $this->generalLedger->buildAllPeriods($this->supplierId, null, null, false, [], $afterClosing);
            $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '211', '211');
            $lines = array_map(
                static fn (array $e): array => [$e['item']['entry_date'], $e['item']['side'], (float) $e['item']['amount']],
                array_values(array_filter(
                    iterator_to_array($detail->events($this->supplierId, $data, [], $afterClosing, 1), false),
                    static fn (array $e): bool => $e['kind'] === 'line',
                )),
            );
            self::assertSame($expected[$afterClosing], $lines, $afterClosing ? 'po uzávěrce' : 'před uzávěrkou');
        }
    }

    public function testDetailedExportKeepsRedStornoEvenWhenAccountTurnoverIsZero(): void
    {
        $this->manual([self::l('518', 'debit', 12.34), self::l('211', 'credit', 12.34)], '2099-03-01');
        $this->manual([
            self::l('518', 'debit', 12.34) + ['is_red_storno' => true],
            self::l('211', 'credit', 12.34) + ['is_red_storno' => true],
        ], '2099-03-02');
        $filters = [];
        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, $filters, false, true);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '5', '5');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $events = iterator_to_array($detail->events($this->supplierId, $data, $filters, false, 1));
        self::assertSame(['start', 'line', 'line', 'end'], array_column($events, 'kind'));
        self::assertEquals(-12.34, $events[2]['item']['amount']);
        self::assertEquals(0, $events[3]['account']['closing_md']);
    }

    /**
     * Volba bez stornovaných zápisů vynechá jen pár (zápis + storno celého zápisu), který
     * se v okně sestavy přesně vyruší. Souhrn i rozpis čtou tentýž filtr, events() by jinak
     * hlásil nesoulad obratů a počtu řádků. Zůstatek musí zůstat stejný jako bez volby.
     */
    public function testDetailedExportWithoutReversedDropsOnlyPairsThatCancelOut(): void
    {
        $meta = fn (string $date): array => ['entry_date' => $date, 'posted_by' => $this->userId, 'user_id' => $this->userId];
        $reverse = fn (int $entry, string $date): int => $this->posting->reverse($this->supplierId, $entry, $meta($date));
        // Pár uvnitř roku a nestornovaný zápis.
        $reverse($this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-01'), '2099-03-05');
        $this->manual([self::l('518', 'debit', 50), self::l('211', 'credit', 50)], '2099-04-01');
        // Pár přes hranici okna do 30. 6.
        $reverse($this->manual([self::l('518', 'debit', 30), self::l('211', 'credit', 30)], '2099-05-01'), '2099-07-01');
        // Řetězec v okně: storno storna obnovuje zápis, řetězec zůstává celý.
        $reverse($reverse($this->manual([self::l('518', 'debit', 20), self::l('211', 'credit', 20)], '2099-08-01'), '2099-08-05'), '2099-08-10');
        // Storno jedné dvojice a pak celého zápisu: storno celého zápisu zrcadlí jen zbylou
        // dvojici, originál se s ním nevyruší a nic z toho nevypadne.
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\EntryForm\EntryFormService::class)
            ->schedule($this->supplierId, '2099-09-01', \MyInvoice\Service\Accounting\EntryForm\EntryForm::Single, $this->userId);
        $partial = $this->manual([self::l('518', 'debit', 7), self::l('211', 'credit', 7), self::l('518', 'debit', 3), self::l('211', 'credit', 3)], '2099-09-01');
        $pairNo = (int) $this->db->pdo()->query("SELECT pair_no FROM journal_entry_lines WHERE entry_id = {$partial} AND account_id = {$this->accountId('518')} AND amount = 7")->fetchColumn();
        self::assertGreaterThan(0, $pairNo, 'Zápis nese čísla dvojic.');
        $this->posting->reversePairs($this->supplierId, $partial, [$pairNo], $meta('2099-09-02'));
        $reverse($partial, '2099-09-03');
        // Storno vybrané dvojice až u storna: pár se nevyruší, nic nevypadne.
        $restored = $this->manual([self::l('518', 'debit', 5), self::l('211', 'credit', 5)], '2099-09-10');
        $stornoOfRestored = $reverse($restored, '2099-09-11');
        $stornoPair = (int) $this->db->pdo()->query("SELECT pair_no FROM journal_entry_lines WHERE entry_id = {$stornoOfRestored} AND account_id = {$this->accountId('518')}")->fetchColumn();
        $this->posting->reversePairs($this->supplierId, $stornoOfRestored, [$stornoPair], $meta('2099-09-12'));

        $all = $this->ledgerDetail(null, null, []);
        self::assertSame(['2099-03-01', '2099-03-05', '2099-04-01', '2099-05-01', '2099-07-01', '2099-08-01', '2099-08-05', '2099-08-10',
            '2099-09-01', '2099-09-01', '2099-09-02', '2099-09-03', '2099-09-10', '2099-09-11', '2099-09-12'], $all['dates']);

        $without = ['without_reversed' => true];
        $year = $this->ledgerDetail(null, null, $without);
        self::assertSame(['2099-04-01', '2099-08-01', '2099-08-05', '2099-08-10', '2099-09-01', '2099-09-01', '2099-09-02', '2099-09-03',
            '2099-09-10', '2099-09-11', '2099-09-12'], $year['dates']);
        self::assertSame(11, $year['line_count']);
        self::assertSame($all['balance'], $year['balance'], 'Vynechané páry se vyruší, zůstatek je stejný.');
        self::assertSame(7500, $year['balance'], '518: 50 + 20 (storno storna) + 5 Kč (oprava dvojice storna).');
        // Obraty se sníží o vynechané řádky: páry 100 a 30 Kč mají storno na opačné straně.
        self::assertSame([13000, 13000], [$all['md'] - $year['md'], $all['d'] - $year['d']]);

        // Okno do 30. 6.: storno zápisu z 1. 5. je mimo okno, zápis proto zůstává.
        $half = $this->ledgerDetail(null, '2099-06-30', $without);
        self::assertSame(['2099-04-01', '2099-05-01'], $half['dates']);
        self::assertSame($this->ledgerDetail(null, '2099-06-30', [])['balance'], $half['balance']);

        // Okno do 7. 8.: storno storna z 10. 8. je za oknem, pár 1. 8. + 5. 8. se v okně vyruší.
        $august = $this->ledgerDetail(null, '2099-08-07', $without);
        self::assertSame(['2099-04-01'], $august['dates']);
        self::assertSame($this->ledgerDetail(null, '2099-08-07', [])['balance'], $august['balance']);

        // Okno od 3. 3.: zápis z 1. 3. je v PS, jeho storno proto v rozpisu zůstává.
        $later = $this->ledgerDetail('2099-03-03', null, $without);
        self::assertSame('2099-03-05', $later['dates'][0]);
        self::assertSame($all['balance'], $later['balance']);
    }

    /** Je-li originál řetězce před oknem, je v PS a v okně se vyruší storno se stornem storna. */
    public function testDetailedExportWithoutReversedDropsStornoOfStornoWhenOriginalIsBeforeWindow(): void
    {
        $meta = ['posted_by' => $this->userId, 'user_id' => $this->userId];
        $original = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-01');
        $storno = $this->posting->reverse($this->supplierId, $original, $meta + ['entry_date' => '2099-03-05']);
        $this->posting->reverse($this->supplierId, $storno, $meta + ['entry_date' => '2099-03-08']);
        $this->manual([self::l('518', 'debit', 50), self::l('211', 'credit', 50)], '2099-04-01');

        $plain = $this->ledgerDetail('2099-03-03', null, []);
        self::assertSame(['2099-03-05', '2099-03-08', '2099-04-01'], $plain['dates']);
        $without = $this->ledgerDetail('2099-03-03', null, ['without_reversed' => true]);
        self::assertSame(['2099-04-01'], $without['dates']);
        self::assertSame($plain['opening'], $without['opening']);
        self::assertSame($plain['balance'], $without['balance']);
    }

    /** Storno storna datované před exportem obnovuje originál: pár v exportu proto nevypadne. */
    public function testDetailedExportWithoutReversedKeepsPairWhoseStornoIsReversedBeforeWindow(): void
    {
        $meta = ['posted_by' => $this->userId, 'user_id' => $this->userId];
        $original = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-10');
        $storno = $this->posting->reverse($this->supplierId, $original, $meta + ['entry_date' => '2099-03-12']);
        $this->posting->reverse($this->supplierId, $storno, $meta + ['entry_date' => '2099-03-01']);

        $plain = $this->ledgerDetail('2099-03-05', null, []);
        self::assertSame(['2099-03-10', '2099-03-12'], $plain['dates']);
        $without = $this->ledgerDetail('2099-03-05', null, ['without_reversed' => true]);
        self::assertSame($plain['dates'], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);
    }

    /** Storno datované před originálem: je-li originál za koncem exportu, storno v exportu zůstává. */
    public function testDetailedExportWithoutReversedKeepsStornoWhoseOriginalIsAfterWindow(): void
    {
        $original = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-10');
        $this->posting->reverse($this->supplierId, $original, ['entry_date' => '2099-03-01', 'posted_by' => $this->userId, 'user_id' => $this->userId]);

        $plain = $this->ledgerDetail(null, '2099-03-05', []);
        self::assertSame(['2099-03-01'], $plain['dates']);
        $without = $this->ledgerDetail(null, '2099-03-05', ['without_reversed' => true]);
        self::assertSame($plain['dates'], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);
    }

    /** Storno storna v okně, jehož původní originál je až za oknem: řetězec zůstává celý. */
    public function testDetailedExportWithoutReversedKeepsChainWhoseOriginalIsAfterWindow(): void
    {
        $meta = ['posted_by' => $this->userId, 'user_id' => $this->userId];
        $original = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-10');
        $storno = $this->posting->reverse($this->supplierId, $original, $meta + ['entry_date' => '2099-03-01']);
        $this->posting->reverse($this->supplierId, $storno, $meta + ['entry_date' => '2099-03-02']);

        $plain = $this->ledgerDetail(null, '2099-03-05', []);
        self::assertSame(['2099-03-01', '2099-03-02'], $plain['dates']);
        $without = $this->ledgerDetail(null, '2099-03-05', ['without_reversed' => true]);
        self::assertSame($plain['dates'], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);
    }

    /** Storno, které originál nezrcadlí (např. po opravě dat), se nevyruší: pár zůstává a zůstatek se nemění. */
    public function testDetailedExportWithoutReversedKeepsPairThatDoesNotCancelOut(): void
    {
        $original = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-01');
        $storno = $this->posting->reverse($this->supplierId, $original, ['entry_date' => '2099-03-05', 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 90 WHERE entry_id = ?')->execute([$storno]);

        $plain = $this->ledgerDetail(null, null, []);
        self::assertSame(1000, $plain['balance']);
        $without = $this->ledgerDetail(null, null, ['without_reversed' => true]);
        self::assertSame($plain['dates'], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);
    }

    /** Červené storno (záporná částka na stejné straně) se vyruší taky: obraty i zůstatek bez páru. */
    public function testDetailedExportWithoutReversedDropsRedStornoPair(): void
    {
        $this->manual([self::l('518', 'debit', 40), self::l('211', 'credit', 40)], '2099-03-01');
        $original = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-02');
        $storno = $this->manual([
            self::l('518', 'debit', 100) + ['is_red_storno' => true],
            self::l('211', 'credit', 100) + ['is_red_storno' => true],
        ], '2099-03-05');
        $this->db->pdo()->prepare('UPDATE journal_entries SET reversed_by = ? WHERE id = ?')->execute([$storno, $original]);

        $plain = $this->ledgerDetail(null, null, []);
        self::assertSame(['2099-03-01', '2099-03-02', '2099-03-05'], $plain['dates']);
        $without = $this->ledgerDetail(null, null, ['without_reversed' => true]);
        self::assertSame(['2099-03-01'], $without['dates']);
        self::assertSame(1, $without['line_count']);
        self::assertSame(4000, $without['md']);
        self::assertSame(0, $without['d']);
        self::assertSame($plain['balance'], $without['balance']);
    }

    /** Účet, na kterém byl jen vynechaný pár a nemá PS, v rozpisu s volbou není (bez volby ho rozpis ukáže). */
    public function testDetailedExportWithoutReversedLeavesOutAccountWithOnlyCancelledPair(): void
    {
        $original = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-01');
        $this->posting->reverse($this->supplierId, $original, ['entry_date' => '2099-03-05', 'posted_by' => $this->userId, 'user_id' => $this->userId]);

        self::assertSame(['2099-03-01', '2099-03-05'], $this->ledgerDetail(null, null, [])['dates']);
        self::assertSame(['dates' => [], 'line_count' => 0, 'opening' => 0, 'md' => 0, 'd' => 0, 'balance' => 0],
            $this->ledgerDetail(null, null, ['without_reversed' => true]));
    }

    /** S analytikami se pár vynechá na analytice a souhrn syntetiky i analytiky sedí s rozpisem. */
    public function testDetailedExportWithoutReversedWithAnalytics(): void
    {
        $this->db->pdo()->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id)
            SELECT supplier_id, ?, ?, account_type, normal_side, 0, id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?")
            ->execute(['518.123', 'Syntetická analytika pro test', $this->supplierId, '518']);
        $this->manual([self::l('518.123', 'debit', 12.34), self::l('211', 'credit', 12.34)], '2099-03-01');
        $original = $this->manual([self::l('518.123', 'debit', 50), self::l('211', 'credit', 50)], '2099-03-02');
        $this->posting->reverse($this->supplierId, $original, ['entry_date' => '2099-03-05', 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        foreach ([false, true] as $analytics) {
            $filters = ['without_reversed' => true];
            $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, $analytics, $filters, false, true);
            $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '5', '5');
            $events = iterator_to_array($detail->events($this->supplierId, $data, $filters, false, 1), false);
            $lines = array_values(array_filter($events, static fn (array $e): bool => $e['kind'] === 'line'));
            self::assertSame(['2099-03-01'], array_column(array_column($lines, 'item'), 'entry_date'));
            $account = $events[array_key_last($events)]['account'];
            self::assertSame($analytics ? '518.123' : '518', $account['account_code']);
            self::assertEquals(12.34, $account['turnover_md']);
            self::assertEquals(12.34, $account['closing_md']);
        }
    }

    /** Storno vybrané dvojice, které se pak celé stornuje: řetězec obnovuje dvojici a zůstává celý. */
    public function testDetailedExportWithoutReversedKeepsReversalOfPairStorno(): void
    {
        $meta = ['posted_by' => $this->userId, 'user_id' => $this->userId];
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\EntryForm\EntryFormService::class)
            ->schedule($this->supplierId, '2099-09-01', \MyInvoice\Service\Accounting\EntryForm\EntryForm::Single, $this->userId);
        $entry = $this->manual([self::l('518', 'debit', 6), self::l('211', 'credit', 6), self::l('518', 'debit', 4), self::l('211', 'credit', 4)], '2099-09-01');
        $pairNo = (int) $this->db->pdo()->query("SELECT pair_no FROM journal_entry_lines WHERE entry_id = {$entry} AND account_id = {$this->accountId('518')} AND amount = 6")->fetchColumn();
        $pairStorno = $this->posting->reversePairs($this->supplierId, $entry, [$pairNo], $meta + ['entry_date' => '2099-09-02']);
        $this->posting->reverse($this->supplierId, $pairStorno, $meta + ['entry_date' => '2099-09-03']);

        $plain = $this->ledgerDetail(null, null, []);
        self::assertSame(['2099-09-01', '2099-09-01', '2099-09-02', '2099-09-03'], $plain['dates']);
        $without = $this->ledgerDetail(null, null, ['without_reversed' => true]);
        self::assertSame($plain['dates'], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);

        // Vědomě konzervativní: i s původním zápisem před exportem zůstává storno dvojice i jeho storno
        // (u storna celého zápisu by storno se stornem storna vypadlo).
        $later = $this->ledgerDetail('2099-09-02', null, ['without_reversed' => true]);
        self::assertSame(['2099-09-02', '2099-09-03'], $later['dates']);
    }

    /** Převzatá data: storno, které je zároveň opravným zápisem storna dvojic, se s originálem nevynechá. */
    public function testDetailedExportWithoutReversedKeepsPairWhoseStornoIsAlsoPairReversal(): void
    {
        $other = $this->manual([self::l('518', 'debit', 2), self::l('211', 'credit', 2)], '2099-03-01');
        $original = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-02');
        $storno = $this->posting->reverse($this->supplierId, $original, ['entry_date' => '2099-03-05', 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $this->db->pdo()->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?, ?, 1, ?, 1)')
            ->execute([$this->supplierId, $other, $storno]);

        $plain = $this->ledgerDetail(null, null, []);
        self::assertSame(['2099-03-01', '2099-03-02', '2099-03-05'], $plain['dates']);
        $without = $this->ledgerDetail(null, null, ['without_reversed' => true]);
        self::assertSame($plain['dates'], $without['dates']);
    }

    /** Dva zápisy navázané na jedno storno (např. po importu) se nevyruší: nic nevypadne. */
    public function testDetailedExportWithoutReversedKeepsTwoOriginalsOfOneStorno(): void
    {
        $first = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-01');
        $second = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-02');
        $storno = $this->posting->reverse($this->supplierId, $first, ['entry_date' => '2099-03-05', 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $this->db->pdo()->prepare('UPDATE journal_entries SET reversed_by = ? WHERE id = ?')->execute([$storno, $second]);

        $plain = $this->ledgerDetail(null, null, []);
        $without = $this->ledgerDetail(null, null, ['without_reversed' => true]);
        self::assertSame($plain['dates'], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);
    }

    /** S filtrem odběratele i položky storno v knize není: stornovaná faktura zůstává, zůstatek je stejný. */
    public function testDetailedExportWithoutReversedUnderClientAndItemFilterKeepsBalance(): void
    {
        $clientId = $this->insertClient('Alfa Klient s.r.o.');
        $invoiceId = $this->insertInvoiceWithItem($clientId, 'Konzultace Alfa', 400.00, self::YEAR . '-03-10');
        $entry = $this->insertJournalEntry('invoice', $invoiceId, '311', '602', 400.00, self::YEAR . '-03-10');
        $this->posting->reverse($this->supplierId, $entry, ['entry_date' => self::YEAR . '-03-15', 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        foreach ([['client' => 'alfa'], ['item' => 'konzultace']] as $filters) {
            $plain = $this->ledgerDetail(null, null, $filters, '602');
            self::assertSame([self::YEAR . '-03-10'], $plain['dates'], json_encode($filters));
            $without = $this->ledgerDetail(null, null, $filters + ['without_reversed' => true], '602');
            self::assertSame($plain['dates'], $without['dates'], json_encode($filters));
            self::assertSame($plain['balance'], $without['balance'], json_encode($filters));
        }
    }

    /** Bez volby (chybí nebo false) dostanou dotazy knihy filtry beze změny. */
    public function testLedgerFiltersWithoutOptionStayUnchanged(): void
    {
        $service = \MyInvoice\Service\Accounting\Reports\GeneralLedgerService::class;
        self::assertSame(['vendor' => 'x'], $service::ledgerFilters(['vendor' => 'x'], 7, '2099-01-01', '2099-12-31'));
        self::assertSame(['vendor' => 'x'], $service::ledgerFilters(['vendor' => 'x', 'without_reversed' => false], 7, '2099-01-01', '2099-12-31'));
        self::assertSame(['without_reversed' => ['from' => '2099-01-01', 'to' => '2099-12-31', 'supplier_id' => 7]],
            $service::ledgerFilters(['without_reversed' => true], 7, '2099-01-01', '2099-12-31'));
        foreach ([0, '0', 1, '1', []] as $value) {
            self::assertSame(['vendor' => 'x'], $service::ledgerFilters(['vendor' => 'x', 'without_reversed' => $value], 7, '2099-01-01', '2099-12-31'), var_export($value, true));
        }
    }

    /** Otevírací zápis z prvního dne patří do PS: jeho storno se nevynechá, PS i zůstatek se nemění. */
    public function testDetailedExportWithoutReversedKeepsReversedOpeningEntry(): void
    {
        $opening = $this->insertJournalEntry('opening', $this->periodId, '211', '701', 500.00, '2099-01-01');
        // Storno nese typ zdroje originálu bez odkazu na doklad, jako PostingService::reverse().
        $storno = $this->insertJournalEntry('opening', 0, '701', '211', 500.00, '2099-02-10');
        $this->db->pdo()->prepare('UPDATE journal_entries SET source_id = NULL WHERE id = ?')->execute([$storno]);
        $this->db->pdo()->prepare('UPDATE journal_entries SET reversed_by = ? WHERE id = ?')->execute([$storno, $opening]);
        $this->manual([self::l('211', 'debit', 40), self::l('602', 'credit', 40)], '2099-03-01');

        $plain = $this->ledgerDetail(null, null, [], '211');
        $without = $this->ledgerDetail(null, null, ['without_reversed' => true], '211');
        self::assertSame($plain['opening'], $without['opening']);
        self::assertSame($plain['dates'], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);
    }

    /** Závěrkový zápis vrácený stornem (krok uzávěrky zpět) v pohledu po uzavření zůstává i s volbou. */
    public function testDetailedExportWithoutReversedKeepsReversedClosingEntry(): void
    {
        $this->manual([self::l('211', 'debit', 80), self::l('602', 'credit', 80)], '2099-06-01');
        $closing = $this->insertJournalEntry('closing', $this->periodId, '702', '211', 80.00, '2099-12-31');
        $storno = $this->insertJournalEntry('closing', 0, '211', '702', 80.00, '2099-12-31');
        $this->db->pdo()->prepare('UPDATE journal_entries SET source_id = NULL WHERE id = ?')->execute([$storno]);
        $this->db->pdo()->prepare('UPDATE journal_entries SET reversed_by = ? WHERE id = ?')->execute([$storno, $closing]);

        $plain = $this->ledgerDetail(null, null, [], '211', true);
        self::assertSame(['2099-06-01', '2099-12-31', '2099-12-31'], $plain['dates']);
        $without = $this->ledgerDetail(null, null, ['without_reversed' => true], '211', true);
        self::assertSame($plain['dates'], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);
    }

    /** Za všechna období zůstává pár, jehož storno je až v dalším účetním roce. */
    public function testDetailedExportWithoutReversedKeepsPairAcrossFiscalYears(): void
    {
        $entry = $this->manual([self::l('518', 'debit', 15), self::l('211', 'credit', 15)], '2099-12-20');
        $this->periods->create($this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31');
        $meta = ['posted_by' => $this->userId, 'user_id' => $this->userId];
        $this->posting->reverse($this->supplierId, $entry, $meta + ['entry_date' => (self::YEAR + 1) . '-01-05']);
        // Řetězec, jehož storno storna je až v dalším roce: zůstává celý.
        $chained = $this->manual([self::l('518', 'debit', 9), self::l('211', 'credit', 9)], '2099-12-21');
        $this->posting->reverse($this->supplierId, $this->posting->reverse($this->supplierId, $chained, $meta + ['entry_date' => '2099-12-22']), $meta + ['entry_date' => (self::YEAR + 1) . '-01-06']);

        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $filters = ['without_reversed' => true];
        $data = $this->generalLedger->buildAllPeriods($this->supplierId, null, null, false, $filters, true, true);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '518', '518');
        $lines = array_values(array_filter(iterator_to_array($detail->events($this->supplierId, $data, $filters, true, 1), false), static fn (array $e): bool => $e['kind'] === 'line'));
        self::assertContains((self::YEAR + 1) . '-01-05', array_column(array_column($lines, 'item'), 'entry_date'));
        self::assertContains('2099-12-20', array_column(array_column($lines, 'item'), 'entry_date'));
        foreach (['2099-12-21', '2099-12-22', (self::YEAR + 1) . '-01-06'] as $date) {
            self::assertContains($date, array_column(array_column($lines, 'item'), 'entry_date'));
        }

        // Pár uvnitř roku vypadne i za všechna období, s uzávěrkou i bez ní, a zůstatky se nemění.
        $inside = $this->manual([self::l('518', 'debit', 7), self::l('211', 'credit', 7)], '2099-05-01');
        $this->posting->reverse($this->supplierId, $inside, $meta + ['entry_date' => '2099-05-02']);
        foreach ([true, false] as $afterClosing) {
            foreach (['518', '211'] as $code) {
                $run = function (array $filters) use ($detail, $afterClosing, $code): array {
                    $data = $this->generalLedger->buildAllPeriods($this->supplierId, null, null, false, $filters, $afterClosing, true);
                    $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, $code, $code);
                    $events = iterator_to_array($detail->events($this->supplierId, $data, $filters, $afterClosing, 1), false);
                    $accounts = array_values(array_filter(array_column($events, 'account'), static fn ($a): bool => is_array($a)));
                    $last = $accounts[array_key_last($accounts)];
                    return [
                        'dates' => array_column(array_column(array_values(array_filter($events, static fn (array $e): bool => $e['kind'] === 'line')), 'item'), 'entry_date'),
                        'closing' => self::cents($last['closing_md']) - self::cents($last['closing_d']),
                    ];
                };
                $plain = $run([]);
                $without = $run(['without_reversed' => true]);
                $label = $code . ($afterClosing ? ' po uzávěrce' : ' před uzávěrkou');
                self::assertContains('2099-05-01', $plain['dates'], $label);
                self::assertNotContains('2099-05-01', $without['dates'], $label);
                self::assertNotContains('2099-05-02', $without['dates'], $label);
                self::assertContains('2099-12-20', $without['dates'], $label);
                self::assertSame($plain['closing'], $without['closing'], $label);
            }
        }
    }

    /**
     * S filtrem dimenze se pár vyruší, protože storno dimenze přebírá. Změní-li se po stornu
     * dimenze storna, pár se ve filtrovaných řádcích nevyruší a volba ho nevynechá.
     */
    public function testDetailedExportWithoutReversedUnderDimensionFilter(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id,code,name,kind) VALUES (?,?,?,'custom')")->execute([$this->supplierId, 'test_centre', 'Synthetic centre']);
        $type = (int) $pdo->lastInsertId();
        $values = [];
        foreach (['x', 'y'] as $code) {
            $pdo->prepare('INSERT INTO dimension_values (type_id,supplier_id,code,name) VALUES (?,?,?,?)')->execute([$type, $this->supplierId, $code, 'Synthetic ' . $code]);
            $values[$code] = (int) $pdo->lastInsertId();
        }
        $tag = $pdo->prepare("INSERT INTO journal_entry_line_dimensions (supplier_id,line_id,dimension_type_id,dimension_value_id)
            SELECT supplier_id, id, ?, ? FROM journal_entry_lines WHERE entry_id = ? AND account_id = ?");
        $meta = ['posted_by' => $this->userId, 'user_id' => $this->userId];
        $kept = $this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-01');
        $tag->execute([$type, $values['x'], $kept, $this->accountId('518')]);
        $this->posting->reverse($this->supplierId, $kept, $meta + ['entry_date' => '2099-03-05']);
        $filters = ['dimension' => new \MyInvoice\Service\Accounting\Dimension\DimensionFilter($type, $values['x'], [$values['x']])];

        $plain = $this->ledgerDetail(null, null, $filters);
        self::assertSame(['2099-03-01', '2099-03-05'], $plain['dates'], 'Storno převzalo dimenzi.');
        $without = $this->ledgerDetail(null, null, $filters + ['without_reversed' => true]);
        self::assertSame([], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);

        // Dimenze storna přepsaná po stornu: kniha s filtrem x ukazuje jen originál a volba ho ponechá.
        $storno = (int) $pdo->query("SELECT reversed_by FROM journal_entries WHERE id = {$kept}")->fetchColumn();
        $pdo->prepare('UPDATE journal_entry_line_dimensions d JOIN journal_entry_lines l ON l.id = d.line_id SET d.dimension_value_id = ? WHERE l.entry_id = ?')
            ->execute([$values['y'], $storno]);
        $plain = $this->ledgerDetail(null, null, $filters);
        self::assertSame(10000, $plain['balance']);
        $without = $this->ledgerDetail(null, null, $filters + ['without_reversed' => true]);
        self::assertSame($plain['dates'], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);
    }

    /**
     * S filtrem dodavatele kniha storno nevidí (nemá zdrojový doklad). Volba proto pár
     * nevynechá a zůstatek filtrované knihy je stejný jako bez ní.
     */
    public function testDetailedExportWithoutReversedUnderVendorFilterKeepsBalance(): void
    {
        $vendorId = $this->insertClient('Beta Dodavatel a.s.');
        $purchaseId = $this->insertPurchaseWithItem($vendorId, 'Software licence', 700.00, self::YEAR . '-04-05');
        $original = $this->insertJournalEntry('purchase_invoice', $purchaseId, '518', '321', 700.00, self::YEAR . '-04-05');
        $meta = ['posted_by' => $this->userId, 'user_id' => $this->userId];
        $storno = $this->posting->reverse($this->supplierId, $original, $meta + ['entry_date' => self::YEAR . '-04-20']);
        $stornoRow = $this->db->pdo()->query("SELECT source_type, source_id FROM journal_entries WHERE id = {$storno}")->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['source_type' => 'purchase_invoice', 'source_id' => null], $stornoRow, 'Storno nemá zdrojový doklad, filtr dodavatele ho nevidí.');

        $plain = $this->ledgerDetail(null, null, ['vendor' => 'beta']);
        self::assertSame([self::YEAR . '-04-05'], $plain['dates']);
        $without = $this->ledgerDetail(null, null, ['vendor' => 'beta', 'without_reversed' => true]);
        self::assertSame($plain['dates'], $without['dates']);
        self::assertSame($plain['balance'], $without['balance']);

        // Doklad obnovený stornem storna platí: s volbou zůstává (řetězec se nevynechává).
        $restoredId = $this->insertPurchaseWithItem($vendorId, 'Hardware', 300.00, self::YEAR . '-05-05');
        $restored = $this->insertJournalEntry('purchase_invoice', $restoredId, '518', '321', 300.00, self::YEAR . '-05-05');
        $this->posting->reverse($this->supplierId, $this->posting->reverse($this->supplierId, $restored, $meta + ['entry_date' => self::YEAR . '-05-10']), $meta + ['entry_date' => self::YEAR . '-05-15']);
        $chain = $this->ledgerDetail(null, null, ['vendor' => 'beta', 'without_reversed' => true]);
        self::assertSame([self::YEAR . '-04-05', self::YEAR . '-05-05'], $chain['dates']);
        self::assertSame($this->ledgerDetail(null, null, ['vendor' => 'beta'])['balance'], $chain['balance']);
    }

    /**
     * Rozpis jednoho účtu: data řádků, počet řádků ze souhrnu, PS a konečný zůstatek v haléřích.
     * @return array{dates:list<string>, line_count:int, opening:int, md:int, d:int, balance:int}
     */
    private function ledgerDetail(?string $from, ?string $to, array $filters, string $code = '518', bool $afterClosing = false): array
    {
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $data = $this->generalLedger->build($this->supplierId, $this->periodId, $from, $to, false, $filters, $afterClosing, true);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, $code, $code);
        $events = iterator_to_array($detail->events($this->supplierId, $data, $filters, $afterClosing, 1), false);
        if ($events === []) return ['dates' => [], 'line_count' => 0, 'opening' => 0, 'md' => 0, 'd' => 0, 'balance' => 0];
        $account = $events[array_key_last($events)]['account'];
        return [
            'dates' => array_map(static fn (array $e): string => $e['item']['entry_date'], array_values(array_filter($events, static fn (array $e): bool => $e['kind'] === 'line'))),
            'line_count' => (int) $account['line_count'],
            'opening' => self::cents($account['opening_md']) - self::cents($account['opening_d']),
            'md' => self::cents($account['turnover_md']),
            'd' => self::cents($account['turnover_d']),
            'balance' => self::cents($account['closing_md']) - self::cents($account['closing_d']),
        ];
    }

    public function testDetailedExportShowsOwnPairAsCounterAccount(): void
    {
        // Pokladní doklad o dvou dvojicích: rozpis 211 má u každého řádku jen protiúčet svého páru.
        $this->manual([self::l('501', 'debit', 300), self::l('211', 'credit', 300), self::l('513', 'debit', 700), self::l('211', 'credit', 700)], '2099-07-31');
        $filters = [];
        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, $filters, false, true);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '211', '211');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $lines = array_column(array_column(array_filter(iterator_to_array($detail->events($this->supplierId, $data, $filters, false, 1)), static fn (array $e): bool => $e['kind'] === 'line'), 'item'), 'counter_accounts', 'amount');
        self::assertSame(['300' => '501', '700' => '513'], array_combine(array_map(static fn ($k) => (string) (int) $k, array_keys($lines)), array_values($lines)));
    }

    public function testDetailedExportCounterAccountOfRedStornoUsesEffectiveSide(): void
    {
        $this->manual([
            self::l('518', 'debit', 10) + ['is_red_storno' => true],
            self::l('501', 'debit', 5) + ['is_red_storno' => true],
            self::l('211', 'credit', 15) + ['is_red_storno' => true],
        ], '2099-03-02');
        $filters = [];
        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, $filters, false, true);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '518', '518');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $events = iterator_to_array($detail->events($this->supplierId, $data, $filters, false, 1));
        self::assertEquals(-10, $events[1]['item']['amount']);
        // Účinně je 518 na straně D, protiúčtem je tedy 211 (účinně MD), ne 501.
        self::assertSame('211', $events[1]['item']['counter_accounts']);
    }

    public function testDetailedExportRedStornoUnderDimensionWithZeroShareKeepsEffectiveSide(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id,code,name,kind) VALUES (?,'test_split','Synthetic split','custom')")->execute([$this->supplierId]);
        $type = (int) $pdo->lastInsertId();
        $values = [];
        foreach (['a', 'b'] as $code) {
            $pdo->prepare('INSERT INTO dimension_values (type_id,supplier_id,code,name) VALUES (?,?,?,?)')
                ->execute([$type, $this->supplierId, $code, 'Synthetic ' . $code]);
            $values[$code] = (int) $pdo->lastInsertId();
        }
        $entry = $this->manual([
            self::l('518', 'debit', 0.01) + ['is_red_storno' => true],
            self::l('501', 'debit', 5) + ['is_red_storno' => true],
            self::l('211', 'credit', 5.01) + ['is_red_storno' => true],
        ], '2099-03-02');
        // 0,01 Kč napůl: jeden díl se zaokrouhlí na 0,01, druhý na 0,00.
        foreach ($values as $value) {
            $pdo->prepare("INSERT INTO journal_entry_line_dimension_splits (line_id,dimension_type_id,dimension_value_id,supplier_id,share)
                SELECT l.id, ?, ?, l.supplier_id, 0.5 FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
                 WHERE l.entry_id = ? AND a.account_code = '518'")->execute([$type, $value, $entry]);
        }
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $amounts = [];
        foreach ($values as $value) {
            $filters = ['dimension' => new \MyInvoice\Service\Accounting\Dimension\DimensionFilter($type, $value, [$value])];
            $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, $filters, false, true);
            $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '518', '518');
            foreach (iterator_to_array($detail->events($this->supplierId, $data, $filters, false, 1)) as $event) {
                if ($event['kind'] !== 'line') continue;
                $amounts[] = (float) $event['item']['amount'];
                self::assertSame('211', $event['item']['counter_accounts']);
            }
        }
        self::assertContains(0.0, $amounts, 'Test musí projít i díl rozpadu 0,00 Kč.');
    }

    public function testSummaryWithoutExportOptionIsUnchanged(): void
    {
        $this->manual([self::l('518', 'debit', 12.34), self::l('211', 'credit', 12.34)], '2099-03-01');
        $this->manual([self::l('518', 'debit', 12.34) + ['is_red_storno' => true], self::l('211', 'credit', 12.34) + ['is_red_storno' => true]], '2099-03-02');
        $this->manual([self::l('501', 'debit', 7), self::l('211', 'credit', 7)], '2099-04-01');
        foreach ([false, true] as $analytics) {
            $plain = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, $analytics);
            $withZero = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, $analytics, [], false, true);
            // Souhrn bez volby exportu: žádné nové klíče a celé rozmezí účtů = beze změny.
            $selected = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($plain);
            self::assertSame($plain['accounts'], $selected['accounts']);
            self::assertEquals($plain['totals'], $selected['totals']);
            foreach ($plain['accounts'] as $a) self::assertArrayNotHasKey('line_count', $a);
            // Volba exportu jen přidá účty s nulovým obratem a pohybem (storno) a počet řádků.
            $strip = static fn (array $a): array => array_diff_key($a, ['line_count' => true]);
            $extra = array_values(array_udiff(array_map($strip, $withZero['accounts']), $plain['accounts'], static fn ($x, $y) => strcmp($x['account_code'], $y['account_code'])));
            self::assertSame(['518'], array_column($extra, 'account_code'));
            self::assertSame(array_column($plain['accounts'], null, 'account_code'), array_intersect_key(array_column(array_map($strip, $withZero['accounts']), null, 'account_code'), array_column($plain['accounts'], null, 'account_code')));
            self::assertEquals($plain['totals'], $withZero['totals']);
        }
    }

    public function testDetailedExportRejectsRowsOutOfSummaryOrder(): void
    {
        $this->manual([self::l('518', 'debit', 10), self::l('211', 'credit', 10)], '2099-03-01');
        $this->manual([self::l('501', 'debit', 5), self::l('211', 'credit', 5)], '2099-03-02');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '5', '5');
        // Rozpis jde po kódech účtů jako souhrn; řádek účtu, který v pořadí souhrnu už prošel, je nesoulad.
        $data['accounts'] = array_reverse($data['accounts']);
        try {
            iterator_to_array($detail->events($this->supplierId, $data, [], false, 1));
            self::fail('Řádek mimo pořadí souhrnu musí skončit chybou.');
        } catch (\MyInvoice\Service\Accounting\Reports\ReportException $e) {
            self::assertSame('ledger_detail_mismatch', $e->errorCode);
        }
    }

    public function testDetailedExportOpeningClosingAndAccountWithOpeningOnly(): void
    {
        $this->insertJournalEntry('opening', $this->periodId, '211', '701', 100, '2099-01-01');
        $this->insertJournalEntry('closing', $this->periodId, '702', '211', 100, '2099-12-31');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        foreach ([false, true] as $afterClosing) {
            $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, [], $afterClosing);
            $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '211', '211');
            $events = iterator_to_array($detail->events($this->supplierId, $data, [], $afterClosing, 1));
            self::assertCount($afterClosing ? 3 : 2, $events);
            self::assertEquals(100, $events[0]['account']['opening_md']);
            self::assertEquals($afterClosing ? 0 : 100, $events[count($events) - 1]['account']['closing_md']);
        }
    }

    public function testDetailedExportAnalyticsAndSyntheticRollupAgree(): void
    {
        $this->db->pdo()->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id)
            SELECT supplier_id, ?, ?, account_type, normal_side, 0, id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?")
            ->execute(['518.123', 'Syntetická analytika pro test', $this->supplierId, '518']);
        $this->manual([self::l('518.123', 'debit', 12.34), self::l('211', 'credit', 12.34)], '2099-03-01');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        foreach ([false, true] as $analytics) {
            $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, $analytics);
            $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '5', '5');
            $events = iterator_to_array($detail->events($this->supplierId, $data, [], false, 1));
            self::assertCount(3, $events);
            self::assertSame($analytics ? '518.123' : '518', $events[0]['account']['account_code']);
            self::assertSame('518.123', $events[1]['item']['account_code']);
            self::assertEquals(12.34, $events[2]['account']['closing_md']);
        }
    }

    public function testDetailedExportReadsChartDefinitionsLikeSummary(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id)
            SELECT supplier_id, ?, ?, account_type, normal_side, 0, id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?")
            ->execute(['518.124', 'Syntetická analytika s pozdější definicí', $this->supplierId, '518']);
        $pdo->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id)
            SELECT supplier_id, ?, ?, account_type, normal_side, 0, id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?")
            ->execute(['518.123', 'Syntetická analytika bez historie', $this->supplierId, '518']);
        $this->manual([self::l('518.123', 'debit', 10), self::l('211', 'credit', 10)], '2099-03-01');
        $this->manual([self::l('518.124', 'debit', 5), self::l('211', 'credit', 5)], '2099-03-02');
        // Definice analytiky platí až po konci období: souhrn ji k datu `to` nevidí.
        $row = $pdo->query("SELECT * FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '518.124'")->fetch(PDO::FETCH_ASSOC);
        $definition = \MyInvoice\Repository\AccountDefinitionRepository::definition($row);
        $pdo->prepare('INSERT INTO accounting_account_definition_history (supplier_id, account_id, effective_from, name, normal_side, tax_deductibility, is_active, definition_json, definition_hash, evidence, recorded_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))')->execute([
            $this->supplierId, (int) $row['id'], '2100-01-01', ...array_values($definition),
            \MyInvoice\Repository\AccountDefinitionRepository::encode($definition),
            \MyInvoice\Repository\AccountDefinitionRepository::definitionHash($this->supplierId, (int) $row['id'], '2100-01-01', $definition),
            'Syntetický test',
        ]);
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '518', '518');
        $events = iterator_to_array($detail->events($this->supplierId, $data, [], false, 1));
        self::assertSame(['start', 'line', 'end'], array_column($events, 'kind'));
        self::assertEquals(10, $events[2]['account']['closing_md']);
    }

    public function testDetailedExportMismatchCarriesAccountForLog(): void
    {
        $this->manual([self::l('518', 'debit', 10), self::l('211', 'credit', 10)], '2099-03-01');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '518', '518');
        $data['accounts'][0]['turnover_md'] += 0.01;
        try {
            iterator_to_array($detail->events($this->supplierId, $data, [], false, 1));
            self::fail('Nesoulad rozpisu se souhrnem musí skončit chybou.');
        } catch (\MyInvoice\Service\Accounting\Reports\ReportException $e) {
            self::assertSame('ledger_detail_mismatch', $e->errorCode);
            self::assertSame('518', $e->context['account_code']);
            self::assertSame(1000, $e->context['detail_cents']['md']);
        }
    }

    public function testDetailedExportMismatchCatchesLineCountWhenAmountsCancelOut(): void
    {
        // Zápis a jeho červené storno: částky účtu jsou nulové, chybějící nebo zdvojenou dvojici
        // pozná jen počet řádků.
        $this->manual([self::l('518', 'debit', 10), self::l('211', 'credit', 10)], '2099-03-01');
        $this->manual([self::l('518', 'debit', 10) + ['is_red_storno' => true], self::l('211', 'credit', 10) + ['is_red_storno' => true]], '2099-03-02');
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, [], false, true);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '518', '518');
        self::assertSame(2, $data['accounts'][0]['line_count']);
        iterator_to_array($detail->events($this->supplierId, $data, [], false, 1));
        $data['accounts'][0]['line_count'] = 4;
        try {
            iterator_to_array($detail->events($this->supplierId, $data, [], false, 1));
            self::fail('Nesoulad počtu řádků musí skončit chybou i při sedících částkách.');
        } catch (\MyInvoice\Service\Accounting\Reports\ReportException $e) {
            self::assertSame('ledger_detail_mismatch', $e->errorCode);
            self::assertSame(['detail' => 2, 'summary' => 4], $e->context['lines']);
        }
    }

    public function testDetailedExportCountsLinesForSizeLimit(): void
    {
        $this->manual([self::l('518', 'debit', 1), self::l('211', 'credit', 1)], '2099-03-01');
        $this->manual([self::l('518', 'debit', 2), self::l('211', 'credit', 2)], '2099-03-02');
        $this->manual([self::l('518', 'debit', 3), self::l('211', 'credit', 3)], '2099-03-03');
        $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, [], false, true);
        $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '518', '518');
        self::assertSame(3, $data['accounts'][0]['line_count']);
        $summary = $this->generalLedger->build($this->supplierId, $this->periodId, null, null);
        self::assertArrayNotHasKey('line_count', $summary['accounts'][0], 'Souhrn hlavní knihy se nemění.');
    }

    public function testDetailedExportWithTwoDimensionsMatchesSummary(): void
    {
        $pdo = $this->db->pdo();
        $ids = [];
        foreach (['test_project' => ['a', 'b'], 'test_centre' => ['x', 'y']] as $typeCode => $values) {
            $pdo->prepare("INSERT INTO dimension_types (supplier_id,code,name,kind) VALUES (?,?,?,'custom')")
                ->execute([$this->supplierId, $typeCode, 'Synthetic ' . $typeCode]);
            $ids[$typeCode] = ['id' => (int) $pdo->lastInsertId()];
            foreach ($values as $code) {
                $pdo->prepare('INSERT INTO dimension_values (type_id,supplier_id,code,name) VALUES (?,?,?,?)')
                    ->execute([$ids[$typeCode]['id'], $this->supplierId, $code, 'Synthetic ' . $code]);
                $ids[$typeCode][$code] = (int) $pdo->lastInsertId();
            }
        }
        foreach ([[100, 'a', 'x'], [40, 'a', 'y'], [7, 'b', 'x']] as $i => [$amount, $project, $centre]) {
            $entry = $this->manual([self::l('518', 'debit', $amount), self::l('211', 'credit', $amount)], sprintf('2099-03-%02d', $i + 1));
            foreach (['test_project' => $project, 'test_centre' => $centre] as $typeCode => $value) {
                $pdo->prepare("INSERT INTO journal_entry_line_dimensions (supplier_id,line_id,dimension_type_id,dimension_value_id)
                    SELECT supplier_id, id, ?, ? FROM journal_entry_lines WHERE entry_id = ? AND side = 'debit'")
                    ->execute([$ids[$typeCode]['id'], $ids[$typeCode][$value], $entry]);
            }
        }
        $filter = \MyInvoice\Service\Accounting\Dimension\DimensionFilter::all([
            new \MyInvoice\Service\Accounting\Dimension\DimensionFilter($ids['test_project']['id'], $ids['test_project']['a'], [$ids['test_project']['a']]),
            new \MyInvoice\Service\Accounting\Dimension\DimensionFilter($ids['test_centre']['id'], $ids['test_centre']['x'], [$ids['test_centre']['x']]),
        ]);
        $filters = ['dimension' => $filter];
        $detail = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::class);
        foreach ([false, true] as $analytics) {
            $data = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, $analytics, $filters, false, true);
            $data = \MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService::selectAccounts($data, '5', '5');
            self::assertSame(1, $data['accounts'][0]['line_count']);
            $events = iterator_to_array($detail->events($this->supplierId, $data, $filters, false, 1));
            self::assertSame(['start', 'line', 'end'], array_column($events, 'kind'));
            self::assertEquals(100, $events[1]['item']['amount']);
            self::assertEquals(100, $events[2]['account']['closing_md']);
        }
    }

    // ── Rozbalený měsíc: opis účtu s filtry hlavní knihy ──────────────────────

    public function testStatementWithDimensionFilterMatchesLedgerMonthAndOpening(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id,code,name,kind) VALUES (?,'test_month','Synthetic month','custom')")->execute([$this->supplierId]);
        $type = (int) $pdo->lastInsertId();
        $values = [];
        foreach (['a', 'b'] as $code) {
            $pdo->prepare('INSERT INTO dimension_values (type_id,supplier_id,code,name) VALUES (?,?,?,?)')
                ->execute([$type, $this->supplierId, $code, 'Synthetic ' . $code]);
            $values[$code] = (int) $pdo->lastInsertId();
        }
        $tag = function (int $entry, string $value) use ($pdo, $type, $values): void {
            $pdo->prepare("INSERT INTO journal_entry_line_dimensions (supplier_id,line_id,dimension_type_id,dimension_value_id)
                SELECT supplier_id, id, ?, ? FROM journal_entry_lines WHERE entry_id = ? AND side = 'debit'")
                ->execute([$type, $values[$value], $entry]);
        };
        $tag($this->manual([self::l('518', 'debit', 30), self::l('211', 'credit', 30)], '2099-02-10'), 'a');
        $tag($this->manual([self::l('518', 'debit', 100), self::l('211', 'credit', 100)], '2099-03-05'), 'a');
        // Řádek bez dimenze: nefiltrovaný opis ho ukázal i v knize filtrované na hodnotu.
        $this->manual([self::l('518', 'debit', 50), self::l('211', 'credit', 50)], '2099-03-06');
        $split = $this->manual([self::l('518', 'debit', 200), self::l('211', 'credit', 200)], '2099-03-07');
        foreach (['a' => 0.6, 'b' => 0.4] as $value => $share) {
            $pdo->prepare("INSERT INTO journal_entry_line_dimension_splits (line_id,dimension_type_id,dimension_value_id,supplier_id,share)
                SELECT id, ?, ?, supplier_id, ? FROM journal_entry_lines WHERE entry_id = ? AND side = 'debit'")
                ->execute([$type, $values[$value], $share, $split]);
        }
        $filters = ['dimension' => new \MyInvoice\Service\Accounting\Dimension\DimensionFilter($type, $values['a'], [$values['a']])];

        $ledger = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, false, $filters);
        $a518 = $this->accountByCode($ledger['accounts'], '518');
        self::assertNotNull($a518);
        self::assertSame(self::cents(220), self::cents($a518['months'][self::YEAR . '-03']['md']));

        $statement = $this->statement()->build($this->supplierId, $this->accountId('518'), '2099-03-01', '2099-03-31', 1, 200, false, null, new \MyInvoice\Service\Accounting\Reports\AccountStatementScope($filters));
        self::assertSame([100.0, 120.0], array_column($statement['items'], 'amount'), 'Jen řádky hodnoty, u rozpadu jen její díl.');
        self::assertSame(2, $statement['total']);
        self::assertSame(self::cents(220), self::cents($statement['turnover_md']), 'Řádky měsíce = měsíční obrat knihy.');
        self::assertSame(self::cents(30), self::cents($statement['opening_balance']), 'PS jen z řádků hodnoty.');
        self::assertSame(self::cents(250), self::cents($statement['closing_balance']));
        self::assertSame(self::cents(250), self::cents($statement['items'][1]['balance']));
        self::assertNull($statement['counter_totals']);
        self::assertNotNull($statement['dimension']);

        $all = $this->statement()->build($this->supplierId, $this->accountId('518'), '2099-03-01', '2099-03-31', 1, 200);
        self::assertSame(3, $all['total'], 'Bez filtru se opis nemění.');
        self::assertSame(self::cents(350), self::cents($all['turnover_md']));
        self::assertNotNull($all['counter_totals']);
        self::assertNull($all['dimension']);
    }

    public function testStatementWithDimensionKeepsRedStornoSign(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO dimension_types (supplier_id,code,name,kind) VALUES (?,'test_storno','Synthetic storno','custom')")->execute([$this->supplierId]);
        $type = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO dimension_values (type_id,supplier_id,code,name) VALUES (?,?,?,?)')->execute([$type, $this->supplierId, 'a', 'Synthetic a']);
        $value = (int) $pdo->lastInsertId();
        $entry = $this->manual([
            self::l('518', 'debit', 40) + ['is_red_storno' => true],
            self::l('211', 'credit', 40) + ['is_red_storno' => true],
        ], '2099-03-02');
        $pdo->prepare("INSERT INTO journal_entry_line_dimensions (supplier_id,line_id,dimension_type_id,dimension_value_id)
            SELECT supplier_id, id, ?, ? FROM journal_entry_lines WHERE entry_id = ? AND side = 'debit'")->execute([$type, $value, $entry]);
        $this->manual([self::l('518', 'debit', 15), self::l('211', 'credit', 15)], '2099-03-03');
        $filters = ['dimension' => new \MyInvoice\Service\Accounting\Dimension\DimensionFilter($type, $value, [$value])];

        $statement = $this->statement()->build($this->supplierId, $this->accountId('518'), '2099-03-01', '2099-03-31', 1, 200, false, null, new \MyInvoice\Service\Accounting\Reports\AccountStatementScope($filters));
        self::assertSame([-40.0], array_column($statement['items'], 'amount'));
        self::assertTrue($statement['items'][0]['is_red_storno']);
        self::assertSame(self::cents(-40), self::cents($statement['turnover_md']));
        self::assertSame(self::cents(-40), self::cents($statement['closing_balance']));
    }

    public function testStatementWithVendorFilterKeepsOnlyMatchingEntries(): void
    {
        $vendorId = $this->insertClient('Beta Dodavatel a.s.');
        $purchaseId = $this->insertPurchaseWithItem($vendorId, 'Software licence', 700.00, self::YEAR . '-03-05');
        $this->insertJournalEntry('purchase_invoice', $purchaseId, '518', '321', 700.00, self::YEAR . '-03-05');
        $this->manual([self::l('518', 'debit', 50), self::l('211', 'credit', 50)], '2099-03-06');

        $statement = $this->statement()->build($this->supplierId, $this->accountId('518'), '2099-03-01', '2099-03-31', 1, 200, false, null, new \MyInvoice\Service\Accounting\Reports\AccountStatementScope(['vendor' => 'beta']));
        self::assertSame([700.0], array_column($statement['items'], 'amount'));
        self::assertSame(1, $statement['total']);
        self::assertSame(self::cents(700), self::cents($statement['turnover_md']));
        self::assertSame('beta', $statement['vendor']);
    }

    public function testStatementRejectsCounterAccountWithDimensionFilter(): void
    {
        $dimension = new \MyInvoice\Service\Accounting\Dimension\DimensionFilter(1, 1, [1]);
        try {
            $this->statement()->build(
                $this->supplierId, $this->accountId('518'), '2099-03-01', '2099-03-31', 1, 200, false,
                $this->accountId('211'), new \MyInvoice\Service\Accounting\Reports\AccountStatementScope(['dimension' => $dimension]),
            );
            self::fail('Kombinace protiúčtu a filtru hodnoty dimenze musí skončit chybou.');
        } catch (\MyInvoice\Service\Accounting\Reports\ReportException $e) {
            self::assertSame(422, $e->httpStatus);
        }
    }

    /**
     * Všechna období po uzavření: kniha počítá otevírací zápis dalšího roku do obratu ledna,
     * do PS jen ten ze začátku knihy. Rozbalený leden musí ten řádek ukázat.
     */
    public function testStatementMonthMatchesAllPeriodsLedgerAfterClosing(): void
    {
        $this->manual([self::l('211', 'debit', 1000.00), self::l('602', 'credit', 1000.00)], self::YEAR . '-06-10');
        $this->insertJournalEntry('closing', $this->periodId, '702', '211', 1000.00, self::YEAR . '-12-31');
        $this->periodId = $this->periods->create($this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31');
        $this->insertJournalEntry('opening', $this->periodId, '211', '701', 1000.00, (self::YEAR + 1) . '-01-01');
        $this->manual([self::l('211', 'debit', 200.00), self::l('602', 'credit', 200.00)], (self::YEAR + 1) . '-01-15');
        $january = (self::YEAR + 1) . '-01';
        foreach ([true, false] as $afterClosing) {
            $ledger = $this->generalLedger->buildAllPeriods($this->supplierId, null, null, false, [], $afterClosing);
            $a211 = $this->accountByCode($ledger['accounts'], '211');
            self::assertNotNull($a211);
            // Hlavní kniha posílá den PS jen tam, kde nevyřazuje všechny otevírací zápisy.
            $scope = new \MyInvoice\Service\Accounting\Reports\AccountStatementScope([], $afterClosing ? $ledger['from'] : null);
            $statement = $this->statement()->build($this->supplierId, $this->accountId('211'), $january . '-01', $january . '-31', 1, 200, $afterClosing, null, $scope);
            self::assertSame(self::cents($a211['months'][$january]['md']), self::cents($statement['turnover_md']), $afterClosing ? 'po uzavření' : 'před uzavřením');
            self::assertSame(self::cents($a211['months'][$january]['d']), self::cents($statement['turnover_d']));
            self::assertCount($afterClosing ? 2 : 1, $statement['items']);
        }
        // PS a pohyby se nepřekrývají: otevírací zápis z `from` mimo den PS je jen pohybem.
        $scope = new \MyInvoice\Service\Accounting\Reports\AccountStatementScope([], self::YEAR . '-01-01');
        $statement = $this->statement()->build($this->supplierId, $this->accountId('211'), $january . '-01', $january . '-31', 1, 200, true, null, $scope);
        self::assertSame(0, self::cents($statement['opening_balance']));
        self::assertSame(self::cents(1200.00), self::cents($statement['closing_balance']));
        // Protiúčty po řádcích: součet srovnává reconcileCounterTotals vždy, chybějící 701 by schoval.
        $counter = [];
        foreach ($statement['counter_totals'] as $row) $counter[$row['account_code']] = self::cents($row['md']);
        self::assertSame(['602' => self::cents(200.00), '701' => self::cents(1000.00)], $this->sortedByKey(array_filter($counter)));
    }

    /** Řádek syntetiky v knize s rozpadem nese jen její vlastní pohyby, analytiky mají řádky své. */
    public function testStatementWithoutAnalyticsMatchesSyntheticRowOfAnalyticLedger(): void
    {
        $pdo = $this->db->pdo();
        $parent = $this->accountId('518');
        // Vlastní řádek syntetiky zůstal z doby před založením analytiky.
        $this->manual([self::l('518', 'debit', 70), self::l('211', 'credit', 70)], '2099-03-05');
        $pdo->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active)
            SELECT supplier_id, '518.900', 'Synthetic analytic', account_type, normal_side, 0, id, 1 FROM chart_of_accounts WHERE id = ?")
            ->execute([$parent]);
        // Jiný protiúčet analytiky: v protiúčtech syntetiky se nesmí objevit.
        $this->manual([self::l('518.900', 'debit', 30), self::l('321', 'credit', 30)], '2099-03-06');

        $ledger = $this->generalLedger->build($this->supplierId, $this->periodId, null, null, true);
        $row = $this->accountByCode($ledger['accounts'], '518');
        self::assertNotNull($row, 'Účty knihy: ' . implode(', ', array_column($ledger['accounts'], 'account_code')));
        self::assertSame(self::cents(70), self::cents($row['months']['2099-03']['md']));

        $scope = new \MyInvoice\Service\Accounting\Reports\AccountStatementScope([], null, false);
        $own = $this->statement()->build($this->supplierId, $parent, '2099-03-01', '2099-03-31', 1, 200, false, null, $scope);
        self::assertSame([70.0], array_column($own['items'], 'amount'));
        self::assertSame(1, $own['total']);
        self::assertSame(self::cents(70), self::cents($own['turnover_md']));
        self::assertSame(['211'], array_column($own['counter_totals'], 'account_code'), 'Protiúčty jen vlastních řádků syntetiky.');
        self::assertSame(self::cents(70), self::cents($own['counter_totals'][0]['md']));
        $all = $this->statement()->build($this->supplierId, $parent, '2099-03-01', '2099-03-31', 1, 200);
        self::assertSame(2, $all['total'], 'Výchozí opis syntetiky zahrnuje analytiky.');
    }

    public function testStatementClientItemFiltersAndOpeningWithVendor(): void
    {
        $vendorId = $this->insertClient('Beta Dodavatel a.s.');
        $clientId = $this->insertClient('Alfa Klient s.r.o.');
        $feb = $this->insertPurchaseWithItem($vendorId, 'Software licence', 300.00, self::YEAR . '-02-05');
        $this->insertJournalEntry('purchase_invoice', $feb, '518', '321', 300.00, self::YEAR . '-02-05');
        $mar = $this->insertPurchaseWithItem($vendorId, 'Hosting', 700.00, self::YEAR . '-03-05');
        $this->insertJournalEntry('purchase_invoice', $mar, '518', '321', 700.00, self::YEAR . '-03-05');
        $marOtherCounter = $this->insertPurchaseWithItem($vendorId, 'Licence placená hotově', 200.00, self::YEAR . '-03-06');
        $this->insertJournalEntry('purchase_invoice', $marOtherCounter, '518', '211', 200.00, self::YEAR . '-03-06');
        $this->manual([self::l('518', 'debit', 50), self::l('211', 'credit', 50)], '2099-02-06');
        $invoice = $this->insertInvoiceWithItem($clientId, 'Konzultace Alfa', 1000.00, self::YEAR . '-03-10');
        $this->insertJournalEntry('invoice', $invoice, '311', '602', 1000.00, self::YEAR . '-03-10');
        $scope = static fn (array $f): \MyInvoice\Service\Accounting\Reports\AccountStatementScope => new \MyInvoice\Service\Accounting\Reports\AccountStatementScope($f);

        $vendor = $this->statement()->build($this->supplierId, $this->accountId('518'), '2099-03-01', '2099-03-31', 1, 200, false, null, $scope(['vendor' => 'beta']));
        self::assertSame(self::cents(300), self::cents($vendor['opening_balance']), 'PS jen ze zápisů dodavatele, bez ručního zápisu.');
        $client = $this->statement()->build($this->supplierId, $this->accountId('602'), '2099-03-01', '2099-03-31', 1, 200, false, null, $scope(['client' => 'alfa']));
        self::assertSame([1000.0], array_column($client['items'], 'amount'));
        $noClient = $this->statement()->build($this->supplierId, $this->accountId('518'), '2099-03-01', '2099-03-31', 1, 200, false, null, $scope(['client' => 'alfa']));
        self::assertSame(0, $noClient['total']);
        $item = $this->statement()->build($this->supplierId, $this->accountId('518'), '2099-02-01', '2099-03-31', 1, 200, false, null, $scope(['item' => 'host']));
        self::assertSame([700.0], array_column($item['items'], 'amount'));

        foreach ([
            [['vendor' => 'beta'], '518', '321', 'md', 700.0, 900.0],
            [['client' => 'alfa'], '602', '311', 'd', 1000.0, 1000.0],
            [['item' => 'host'], '518', '321', 'md', 700.0, 700.0],
        ] as [$filters, $account, $counter, $side, $movement, $wholeTurnover]) {
            $filtered = $this->statement()->build(
                $this->supplierId, $this->accountId($account), '2099-03-01', '2099-03-31',
                1, 200, false, $this->accountId($counter), $scope($filters),
            );
            self::assertSame(1, $filtered['total']);
            self::assertSame([$movement], array_column($filtered['items'], 'amount'));
            self::assertSame($movement, $filtered['counter_filter'][$side]);
            self::assertSame($wholeTurnover, $filtered['turnover_' . $side]);
            self::assertSame($wholeTurnover, array_sum(array_column($filtered['counter_totals'], $side)));
        }
    }

    public function testStatementWithTwoDimensionsAndForeignShare(): void
    {
        $pdo = $this->db->pdo();
        $ids = [];
        foreach (['test_project' => ['a', 'b'], 'test_centre' => ['x', 'y']] as $typeCode => $values) {
            $pdo->prepare("INSERT INTO dimension_types (supplier_id,code,name,kind) VALUES (?,?,?,'custom')")
                ->execute([$this->supplierId, $typeCode, 'Synthetic ' . $typeCode]);
            $ids[$typeCode] = ['id' => (int) $pdo->lastInsertId()];
            foreach ($values as $code) {
                $pdo->prepare('INSERT INTO dimension_values (type_id,supplier_id,code,name) VALUES (?,?,?,?)')
                    ->execute([$ids[$typeCode]['id'], $this->supplierId, $code, 'Synthetic ' . $code]);
                $ids[$typeCode][$code] = (int) $pdo->lastInsertId();
            }
        }
        foreach ([[100, 'a', 'x'], [40, 'a', 'y'], [7, 'b', 'x']] as $i => [$amount, $project, $centre]) {
            $entry = $this->manual([self::l('518', 'debit', $amount), self::l('211', 'credit', $amount)], sprintf('2099-03-%02d', $i + 1));
            foreach (['test_project' => $project, 'test_centre' => $centre] as $typeCode => $value) {
                $pdo->prepare("INSERT INTO journal_entry_line_dimensions (supplier_id,line_id,dimension_type_id,dimension_value_id)
                    SELECT supplier_id, id, ?, ? FROM journal_entry_lines WHERE entry_id = ? AND side = 'debit'")
                    ->execute([$ids[$typeCode]['id'], $ids[$typeCode][$value], $entry]);
            }
        }
        $filter = \MyInvoice\Service\Accounting\Dimension\DimensionFilter::all([
            new \MyInvoice\Service\Accounting\Dimension\DimensionFilter($ids['test_project']['id'], $ids['test_project']['a'], [$ids['test_project']['a']]),
            new \MyInvoice\Service\Accounting\Dimension\DimensionFilter($ids['test_centre']['id'], $ids['test_centre']['x'], [$ids['test_centre']['x']]),
        ]);
        $scope = new \MyInvoice\Service\Accounting\Reports\AccountStatementScope(['dimension' => $filter]);
        $statement = $this->statement()->build($this->supplierId, $this->accountId('518'), '2099-03-01', '2099-03-31', 1, 200, false, null, $scope);
        self::assertSame([100.0], array_column($statement['items'], 'amount'), 'Jen řádek, který patří do obou hodnot.');

        // Cizoměnová částka dílu rozpadu se krátí stejně jako řádek (60 % z 50 EUR).
        $pdo->prepare("INSERT INTO dimension_types (supplier_id,code,name,kind) VALUES (?,'test_fx','Synthetic fx','custom')")->execute([$this->supplierId]);
        $type = (int) $pdo->lastInsertId();
        $values = [];
        foreach (['a', 'b'] as $code) {
            $pdo->prepare('INSERT INTO dimension_values (type_id,supplier_id,code,name) VALUES (?,?,?,?)')->execute([$type, $this->supplierId, $code, 'Synthetic ' . $code]);
            $values[$code] = (int) $pdo->lastInsertId();
        }
        $entry = $this->manual([self::l('518', 'debit', 1250), self::l('211', 'credit', 1250)], '2099-04-02');
        $pdo->prepare("UPDATE journal_entry_lines SET currency_code = 'EUR', amount_foreign = 50 WHERE entry_id = ? AND side = 'debit'")->execute([$entry]);
        foreach (['a' => 0.6, 'b' => 0.4] as $value => $share) {
            $pdo->prepare("INSERT INTO journal_entry_line_dimension_splits (line_id,dimension_type_id,dimension_value_id,supplier_id,share)
                SELECT id, ?, ?, supplier_id, ? FROM journal_entry_lines WHERE entry_id = ? AND side = 'debit'")
                ->execute([$type, $values[$value], $share, $entry]);
        }
        $scope = new \MyInvoice\Service\Accounting\Reports\AccountStatementScope(['dimension' => new \MyInvoice\Service\Accounting\Dimension\DimensionFilter($type, $values['a'], [$values['a']])]);
        $fx = $this->statement()->build($this->supplierId, $this->accountId('518'), '2099-04-01', '2099-04-30', 1, 200, false, null, $scope);
        self::assertSame([750.0], array_column($fx['items'], 'amount'));
        self::assertEquals(30.0, $fx['items'][0]['amount_foreign']);
        self::assertSame('EUR', $fx['items'][0]['currency']);
    }

    /**
     * Výchozí režim knihy (jedno období, před uzavřením): otevírací zápis uprostřed období
     * (aktivace účetnictví v průběhu roku, jediný otevírací zápis období) je pohybem měsíce,
     * uzávěrka se vyřazuje, slotovaný skladový zápis uzávěrky zůstává. Řádky měsíce musí
     * dát obrat měsíce knihy.
     */
    public function testStatementMonthMatchesPeriodLedgerBeforeClosing(): void
    {
        $this->insertJournalEntry('opening', $this->periodId, '211', '701', 500.00, self::YEAR . '-03-10');
        $this->manual([self::l('211', 'debit', 40), self::l('602', 'credit', 40)], self::YEAR . '-03-12');
        $this->manual([self::l('211', 'debit', 25), self::l('602', 'credit', 25)], self::YEAR . '-12-20');
        $this->insertJournalEntry('closing', $this->periodId, '702', '211', 565.00, self::YEAR . '-12-31');
        $this->insertJournalEntry('closing', \MyInvoice\Service\Accounting\Closing\ClosingSourceId::STOCK_SLOT_BASE + 1, '211', '501', 80.00, self::YEAR . '-12-31');

        $ledger = $this->generalLedger->build($this->supplierId, $this->periodId, null, null);
        $a211 = $this->accountByCode($ledger['accounts'], '211');
        self::assertNotNull($a211);
        $scope = new \MyInvoice\Service\Accounting\Reports\AccountStatementScope([], $ledger['from']);
        foreach (['03' => [2, 540.00], '12' => [2, 105.00]] as $month => [$count, $md]) {
            $ym = self::YEAR . '-' . $month;
            $statement = $this->statement()->build($this->supplierId, $this->accountId('211'), $ym . '-01', date('Y-m-t', strtotime($ym . '-01')), 1, 200, false, null, $scope);
            self::assertSame(self::cents($a211['months'][$ym]['md']), self::cents($statement['turnover_md']), $ym);
            self::assertSame(self::cents($a211['months'][$ym]['d']), self::cents($statement['turnover_d']), $ym);
            self::assertSame(self::cents($md), self::cents($statement['turnover_md']), $ym);
            self::assertSame($count, $statement['total'], $ym);
        }
        // Bez dne PS (výchozí opis) se otevírací zápis uprostřed období neukáže: proto ho kniha posílá.
        $default = $this->statement()->build($this->supplierId, $this->accountId('211'), self::YEAR . '-03-01', self::YEAR . '-03-31', 1, 200);
        self::assertSame(1, $default['total']);
    }

    /** @param array<string,int> $a @return array<string,int> */
    private function sortedByKey(array $a): array
    {
        ksort($a);
        return $a;
    }

    private function statement(): \MyInvoice\Service\Accounting\Reports\AccountStatementService
    {
        return Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\AccountStatementService::class);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * @param list<array{account_code:string, side:string, amount:float}> $lines
     * @param array<string,mixed> $meta
     */
    private function manual(array $lines, string $date, array $meta = []): int
    {
        return $this->posting->postDocument(
            $this->supplierId,
            'manual',
            null,
            $lines,
            array_merge(['entry_date' => $date, 'posted_by' => $this->userId, 'user_id' => $this->userId], $meta),
        );
    }

    /**
     * @return array{account_code:string, side:string, amount:float}
     */
    private static function l(string $code, string $side, float $amount): array
    {
        return ['account_code' => $code, 'side' => $side, 'amount' => $amount];
    }

    // ── T6 fixtures — přímé INSERTy (mimo PostingService, mimo skutečnou VAT
    // konzistenci — testuje se jen filtr GL agregace, ne účetní validita dokladu). ──

    private function insertClient(string $companyName): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $this->supplierId, $companyName, 'Testovací 1', 'Praha', '11000',
            $this->countryId, 'gl-test-' . (++$this->seq) . '@example.com', $this->currencyId,
        ]);
        return (int) $pdo->lastInsertId();
    }

    private function insertInvoiceWithItem(int $clientId, string $itemDescription, float $amount, string $date): int
    {
        $pdo = $this->db->pdo();
        $seq = ++$this->seq;
        $pdo->prepare(
            'INSERT INTO invoices
                (invoice_type, varsymbol, client_id, supplier_id, issue_date, tax_date, due_date,
                 currency_id, status, total_without_vat, total_vat, total_with_vat, booked_at, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            'invoice', 'GLI' . $seq, $clientId, $this->supplierId, $date, $date, $date,
            $this->currencyId, 'issued', $amount, 0.00, $amount, $date . ' 10:00:00', $this->userId,
        ]);
        $invoiceId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, ?, 1, "ks", ?, ?, ?, ?, 0, ?, 0)'
        )->execute([$invoiceId, $itemDescription, $amount, $this->vatRateId, $this->vatRatePercent, $amount, $amount]);

        return $invoiceId;
    }

    private function insertPurchaseWithItem(int $vendorId, string $itemDescription, float $amount, string $date): int
    {
        $pdo = $this->db->pdo();
        $seq = ++$this->seq;
        $pdo->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, varsymbol, vendor_invoice_number, document_kind, issue_date, tax_date,
                 due_date, received_at, currency_id, vendor_snapshot, total_without_vat, total_vat,
                 total_with_vat, status, booked_at, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $this->supplierId, $vendorId, 'GLP' . $seq, 'VEN-' . $seq, 'invoice', $date, $date,
            $date, $date, $this->currencyId, '{}', $amount, 0.00,
            $amount, 'booked', $date . ' 10:00:00', $this->userId,
        ]);
        $purchaseId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, ?, 1, "ks", ?, ?, ?, ?, 0, ?, 0)'
        )->execute([$purchaseId, $itemDescription, $amount, $this->vatRateId, $this->vatRatePercent, $amount, $amount]);

        return $purchaseId;
    }

    private function accountId(string $code): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        $stmt->execute([$this->supplierId, $code]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /** Přímo vložený vyvážený zápis navázaný na zdrojový doklad (mimo PostingService). */
    private function insertJournalEntry(string $sourceType, int $sourceId, string $debitCode, string $creditCode, float $amount, string $date): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO journal_entries (supplier_id, period_id, entry_date, source_type, source_id, posted_at, posted_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$this->supplierId, $this->periodId, $date, $sourceType, $sourceId, $date . ' 10:00:00', $this->userId]);
        $entryId = (int) $pdo->lastInsertId();

        $debitAccountId = $this->accountId($debitCode);
        $creditAccountId = $this->accountId($creditCode);
        self::assertGreaterThan(0, $debitAccountId, "Účet {$debitCode} nenalezen v osnově testovacího suppliera.");
        self::assertGreaterThan(0, $creditAccountId, "Účet {$creditCode} nenalezen v osnově testovacího suppliera.");

        $pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount, line_no) VALUES (?, ?, ?, "debit", ?, 1)')
            ->execute([$entryId, $this->supplierId, $debitAccountId, $amount]);
        $pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount, line_no) VALUES (?, ?, ?, "credit", ?, 2)')
            ->execute([$entryId, $this->supplierId, $creditAccountId, $amount]);

        return $entryId;
    }

    /**
     * @param list<array<string,mixed>> $accounts
     * @return array<string,mixed>|null
     */
    private function accountByCode(array $accounts, string $code): ?array
    {
        foreach ($accounts as $acc) {
            if ((string) $acc['account_code'] === $code) {
                return $acc;
            }
        }
        return null;
    }

    private static function cents(float|int|string|null $amount): int
    {
        return (int) round(((float) $amount) * 100.0);
    }
}
