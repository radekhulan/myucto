<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\Closing\ProactiveClosingChecks;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Proaktivní kontroly měsíční kontroly: rozpis průběžných účtů, samovyměření u přenesené
 * daňové povinnosti, konec převzatých odpisů a riziko jejich zdvojení, prázdná agenda
 * časového rozlišení, duplicitní přijaté faktury a odchylka od obvyklého účtu dodavatele.
 */
#[Group('integration')]
final class ProactiveClosingChecksTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const YEAR = 2093;

    private Connection $db;
    private PDO $pdo;
    private \Psr\Container\ContainerInterface $container;
    private ProactiveClosingChecks $checks;
    private int $supplierId = 0;
    private int $periodId = 0;
    private int $userId = 0;
    private int $currencyId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('Test vyžaduje místní databázi.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        $this->userId = (int) ($this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        if ($source === 0 || $this->userId === 0 || $this->currencyId === 0) {
            $this->markTestSkipped('Chybí základní data v testovací DB.');
        }
        $this->pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $source);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry', is_vat_payer = 1 WHERE id = ?")->execute([$this->supplierId]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $this->periodId = (int) $this->container->get(AccountingPeriodRepository::class)
            ->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $this->checks = new ProactiveClosingChecks($this->db);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testClearingBreakdownPairsOppositeMovesAndExplainsBalance(): void
    {
        $this->entry('01-10', [['261', 'debit', 1000.0], ['221', 'credit', 1000.0]], 'Převod na spořicí');
        $this->entry('01-12', [['221', 'debit', 1000.0], ['261', 'credit', 1000.0]], 'Převod došel');
        $unmatched = $this->entry('03-01', [['261', 'debit', 500.0], ['211', 'credit', 500.0]], 'Odvod hotovosti');
        $this->entry('04-02', [['261', 'debit', 1000.0], ['221', 'credit', 1000.0]], 'Převod EUR');
        $fx = $this->entry('04-05', [['221', 'debit', 980.0], ['261', 'credit', 980.0]], 'Převod EUR došel');

        $check = $this->checks->clearingAccountsBreakdown($this->supplierId, self::YEAR . '-01-01', self::YEAR . '-04-30');
        self::assertFalse($check['ok']);
        self::assertSame(520.0, $check['value']['261']);
        $items = $check['value']['items'];
        self::assertCount(2, $items);
        self::assertSame([$unmatched, 500.0, 'clearing_unmatched'], [$items[0]['doc_id'], $items[0]['amount'], $items[0]['issues'][0]]);
        self::assertSame([$fx, 20.0, 'clearing_difference'], [$items[1]['doc_id'], $items[1]['amount'], $items[1]['issues'][0]]);
        self::assertSame(520.0, round(array_sum(array_column($items, 'amount')), 2), 'Součet rozpisu = zůstatek.');

        // Pohyby před začátkem rozpisu se ukážou jedním řádkem se zůstatkem účtu.
        $later = $this->checks->clearingAccountsBreakdown($this->supplierId, self::YEAR . '-03-15', self::YEAR . '-04-30');
        self::assertSame(['account', 500.0, 'clearing_before_period'],
            [$later['value']['items'][0]['doc_type'], $later['value']['items'][0]['amount'], $later['value']['items'][0]['issues'][0]]);
        self::assertSame(520.0, round(array_sum(array_column($later['value']['items'], 'amount')), 2));
    }

    public function testReverseChargeInvoiceNeedsSelfAssessmentEntry(): void
    {
        $vendor = $this->vendor('Stavby EU s.r.o.');
        $invoice = $this->purchaseInvoice($vendor, 'RC-1', '05-10', 10000.0, '518', reverseCharge: true);

        $check = $this->checks->reverseChargeWithoutSelfAssessment($this->supplierId, self::YEAR . '-05-01', self::YEAR . '-05-31');
        self::assertFalse($check['ok']);
        self::assertSame($invoice, $check['value']['items'][0]['doc_id']);
        self::assertSame('purchase_invoice', $check['value']['items'][0]['doc_type']);

        // Samovyměření jako ruční zápis s číslem faktury v popisu (tak ho převádí POHODA).
        $this->entry('05-31', [['343', 'debit', 2100.0], ['343', 'credit', 2100.0]], 'Přiznání DPH FP č. VS-RC-1-0510');
        $check = $this->checks->reverseChargeWithoutSelfAssessment($this->supplierId, self::YEAR . '-05-01', self::YEAR . '-05-31');
        self::assertTrue($check['ok']);
    }

    public function testReverseChargeIsIgnoredForNonPayer(): void
    {
        $this->pdo->prepare('UPDATE supplier SET is_vat_payer = 0 WHERE id = ?')->execute([$this->supplierId]);
        $this->pdo->prepare('DELETE FROM supplier_vat_status_history WHERE supplier_id = ?')->execute([$this->supplierId]);
        $this->purchaseInvoice($this->vendor('Neplátce s.r.o.'), 'RC-2', '05-10', 10000.0, '518', reverseCharge: true);

        $check = $this->checks->reverseChargeWithoutSelfAssessment($this->supplierId, self::YEAR . '-05-01', self::YEAR . '-05-31');
        self::assertTrue($check['ok']);
    }

    public function testDuplicateInvoicesNeedSameNumberAmountAndCloseDates(): void
    {
        $vendor = $this->vendor('Leasing a.s.');
        $a = $this->purchaseInvoice($vendor, 'F-100', '06-01', 1210.0, '518');
        $b = $this->purchaseInvoice($vendor, 'F-100', '06-04', 1210.0, '518');
        // Stejné číslo smlouvy a splátka v dalších měsících duplicita není.
        $this->purchaseInvoice($vendor, 'SML-7', '06-01', 5000.0, '518');
        $this->purchaseInvoice($vendor, 'SML-7', '07-01', 5000.0, '518');
        // Stejné číslo s jinou částkou taky ne.
        $this->purchaseInvoice($vendor, 'F-200', '06-10', 100.0, '518');
        $this->purchaseInvoice($vendor, 'F-200', '06-11', 200.0, '518');

        $check = $this->checks->purchaseInvoiceDuplicates($this->supplierId, self::YEAR . '-06-01', self::YEAR . '-07-31');
        self::assertFalse($check['ok']);
        self::assertSame(1, $check['value']['group_count']);
        $ids = array_column($check['value']['items'], 'doc_id');
        sort($ids);
        self::assertSame([$a, $b], $ids);
    }

    public function testInvoiceOn518AgainstVendorUsualAccount(): void
    {
        $usual = $this->vendor('Velkoobchod materiálu');
        foreach (['01-05', '02-05', '03-05'] as $day) {
            $this->purchaseInvoice($usual, 'M-' . $day, $day, 800.0, '501');
        }
        $deviating = $this->purchaseInvoice($usual, 'M-06', '06-05', 800.0, '518');
        $services = $this->vendor('Účetní služby');
        foreach (['01-05', '02-05', '03-05', '06-05'] as $day) {
            $this->purchaseInvoice($services, 'S-' . $day, $day, 3000.0, '518');
        }

        $check = $this->checks->vendorUsualAccountDeviation($this->supplierId, self::YEAR . '-06-01', self::YEAR . '-06-30');
        self::assertCount(1, $check['value']['items']);
        self::assertSame($deviating, $check['value']['items'][0]['doc_id']);
        self::assertSame('501', $check['value']['items'][0]['detail']['vendor_usual_account']['account']);
    }

    public function testDepreciationImportEndingPhasesAndDuplicateRisk(): void
    {
        $old = $this->asset('HIM-1', 'in_use', (self::YEAR - 3) . '-01-15');
        $new = $this->asset('HIM-2', 'in_use', self::YEAR . '-09-01');
        $draft = $this->asset('HIM-3', 'draft', (self::YEAR - 1) . '-05-01');
        foreach (['01-31', '02-28', '03-31', '04-30', '05-31', '06-30'] as $day) {
            $this->entry($day, [['551', 'debit', 1000.0], ['082', 'credit', 1000.0]], 'Odpis HIM-1');
        }
        $this->pdo->prepare(
            "INSERT INTO depreciation_entries (supplier_id, asset_id, kind, fiscal_year, amount, full_amount, residual_value_end, months_count, detail, status)
             VALUES (?, ?, 'accounting', ?, 6000, 6000, 30000, 6, '{\"journal\":\"migration\"}', 'posted')"
        )->execute([$this->supplierId, $old, self::YEAR]);

        $start = self::YEAR . '-01-01';
        $end = self::YEAR . '-12-31';
        $before = $this->checks->depreciationImportEnding($this->supplierId, self::YEAR, $start, $end, self::YEAR . '-03-31');
        self::assertTrue($before['ok']);

        $ending = $this->checks->depreciationImportEnding($this->supplierId, self::YEAR, $start, $end, self::YEAR . '-05-31');
        self::assertSame('ending', $ending['value']['phase']);
        self::assertEqualsCanonicalizing([$old, $new, $draft], array_column($ending['value']['items'], 'doc_id'));

        $partial = $this->checks->depreciationImportEnding($this->supplierId, self::YEAR, $start, $end, self::YEAR . '-09-30');
        self::assertSame('partial_year', $partial['value']['phase']);
        self::assertSame([$old], array_column($partial['value']['items'], 'doc_id'));
        self::assertSame(6, $partial['value']['items'][0]['detail']['depreciation_partial_year']['months']);

        // Modul by kartě HIM-1 (v užívání už v měsících převzatých odpisů) zaúčtoval rok
        // znovu; HIM-2 je pořízená až po konci převodu, ta duplicitu nehrozí.
        $risk = $this->checks->depreciationDuplicateRisk($this->supplierId, $start, $end, static fn (): array => [$old => 1200.0, $new => 300.0]);
        self::assertFalse($risk['ok']);
        self::assertSame([$old], array_column($risk['value']['items'], 'doc_id'));
        self::assertSame(1200.0, $risk['value']['items'][0]['amount']);
        self::assertSame(6, $risk['value']['imported_entry_count']);

        $otherYear = $this->checks->depreciationDuplicateRisk($this->supplierId, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31',
            static fn (): array => throw new \LogicException('Bez převzatých odpisů se plán nepočítá.'));
        self::assertNull($otherYear);
    }

    public function testAccrualBalancesWithEmptyAgendaOfferTakeover(): void
    {
        $this->entry('03-01', [['381', 'debit', 12000.0], ['321', 'credit', 12000.0]], 'Předplatné na rok');
        $check = $this->checks->accrualAgendaEmpty($this->supplierId, self::YEAR . '-03-31');
        self::assertFalse($check['ok']);
        self::assertSame('381', substr($check['value']['accounts'][0]['account_code'], 0, 3));
        self::assertSame(12000.0, $check['value']['accounts'][0]['balance']);

        $this->pdo->prepare(
            "INSERT INTO accrual_items (supplier_id, item_no, title, kind, accrual_account_code, basis_amount, period_from, period_to)
             VALUES (?, 'CR1', 'Předplatné', 'prepaid_expense', '381', 12000, ?, ?)"
        )->execute([$this->supplierId, self::YEAR . '-03-01', (self::YEAR + 1) . '-02-28']);
        self::assertNull($this->checks->accrualAgendaEmpty($this->supplierId, self::YEAR . '-03-31'));
    }

    public function testMonthlyCheckReturnsNormalizedFindingsForNewChecks(): void
    {
        $this->entry('03-01', [['261', 'debit', 500.0], ['211', 'credit', 500.0]], 'Odvod hotovosti');
        $period = $this->pdo->query('SELECT * FROM accounting_periods WHERE id = ' . $this->periodId)->fetch(PDO::FETCH_ASSOC);
        $checks = $this->container->get(ClosingService::class)->buildChecks(
            $this->supplierId, $period, self::YEAR . '-03-01', self::YEAR . '-03-31', onlyKeys: ['clearing_accounts_breakdown', 'recurring_manual_entries'],
        );
        $byKey = array_column($checks, null, 'key');
        self::assertSame(['clearing_accounts_breakdown', 'recurring_manual_entries'], array_keys($byKey));
        self::assertSame('document', $byKey['clearing_accounts_breakdown']['value']['kind']);
        self::assertSame('journal_entry', $byKey['clearing_accounts_breakdown']['value']['findings'][0]['doc_type']);
        self::assertTrue($byKey['recurring_manual_entries']['ok']);
    }

    /** @param list<array{0:string,1:string,2:float}> $lines */
    private function entry(string $day, array $lines, string $description, string $source = 'manual', ?int $sourceId = null): int
    {
        $this->pdo->prepare(
            'INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_no, description, source_type, source_id, posted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
        )->execute([$this->supplierId, $this->periodId, self::YEAR . '-' . $day, 'ID' . str_replace('-', '', $day), $description, $source, $sourceId]);
        $entryId = (int) $this->pdo->lastInsertId();
        $ins = $this->pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount, line_no) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($lines as $n => [$prefix, $side, $amount]) {
            $ins->execute([$entryId, $this->supplierId, $this->accountId($prefix), $side, $amount, $n + 1]);
        }
        return $entryId;
    }

    private function accountId(string $prefix): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code LIKE ? ORDER BY LENGTH(account_code), account_code LIMIT 1');
        $stmt->execute([$this->supplierId, $prefix . '%']);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            $this->pdo->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, tax_deductibility) VALUES (?, ?, ?, 'asset', 'deductible')")
                ->execute([$this->supplierId, $prefix, 'Účet ' . $prefix]);
            return (int) $this->pdo->lastInsertId();
        }
        return (int) $id;
    }

    private function vendor(string $name): int
    {
        $country = (int) $this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $this->pdo->prepare('INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, currency_default_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->supplierId, $name, 'Ulice 1', 'Praha', '11000', $country, $this->currencyId]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Zaúčtovaná přijatá faktura: vlastní zápis MD náklad / D 321 bez řádků DPH. */
    private function purchaseInvoice(int $vendor, string $number, string $day, float $amount, string $expense, bool $reverseCharge = false): int
    {
        $date = self::YEAR . '-' . $day;
        $this->pdo->prepare(
            "INSERT INTO purchase_invoices (supplier_id, vendor_id, varsymbol, vendor_invoice_number, issue_date, tax_date, due_date, received_at,
                currency_id, vendor_snapshot, total_without_vat, total_vat, total_with_vat, reverse_charge, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, '{}', ?, 0, ?, ?, 'booked', ?)"
        )->execute([$this->supplierId, $vendor, 'VS-' . $number . '-' . str_replace('-', '', $day), $number, $date, $date, $date, $date, $this->currencyId,
            $amount, $amount, $reverseCharge ? 1 : 0, $this->userId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->entry($day, [[$expense, 'debit', $amount], ['321', 'credit', $amount]], 'FP ' . $number, 'purchase_invoice', $id);
        return $id;
    }

    private function asset(string $number, string $status, string $inUse): int
    {
        $this->pdo->prepare(
            "INSERT INTO assets (supplier_id, inventory_number, name, input_price, acquisition_date, put_into_use_date, status,
                asset_account_code, accumulated_account_code)
             VALUES (?, ?, ?, 36000, ?, ?, ?, '022', '082')"
        )->execute([$this->supplierId, $number, 'Stroj ' . $number, $inUse, $status === 'draft' ? null : $inUse, $status]);
        return (int) $this->pdo->lastInsertId();
    }
}
