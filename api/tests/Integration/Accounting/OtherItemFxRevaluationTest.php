<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\Closing\Fx504Service;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\JournalSettlementService;
use MyInvoice\Service\Accounting\OtherItemBankMatchService;
use MyInvoice\Service\Accounting\OtherItemForeignBalance;
use MyInvoice\Service\Accounting\OtherItemService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

#[Group('integration')]
final class OtherItemFxRevaluationTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;
    private ContainerInterface $container;
    private int $supplier;
    private int $period;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        $this->pdo->beginTransaction();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn());
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplier]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplier);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $this->period = $periods->create($this->supplier, 2098, '2098-01-01', '2098-12-31');
        $periods->create($this->supplier, 2099, '2099-01-01', '2099-12-31');
        $this->pdo->exec("INSERT INTO exchange_rates (rate_date, currency_code, rate)
            VALUES ('2098-08-03','EUR',25), ('2098-12-31','EUR',27), ('2099-02-20','EUR',28), ('2099-12-31','EUR',27.5)
            ON DUPLICATE KEY UPDATE rate = VALUES(rate)");
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function test500CarriesPartialBankSettlementThroughClosingAndLaterReversal(): void
    {
        $items = $this->container->get(OtherItemService::class);
        $draft = $items->create($this->supplier, [
            'side' => 'payable', 'kind' => 'rent', 'title' => 'Syntetický EUR předpis',
            'issued_on' => '2098-08-01', 'due_on' => '2098-08-03', 'currency' => 'EUR', 'amount' => 100,
            'exchange_rate' => 25, 'posting_lines' => [
                ['account_code' => '518', 'amount' => 1875], ['account_code' => '511', 'amount' => 625],
            ],
        ], null);
        $id = (int) $draft['id'];
        $item = $items->post($this->supplier, $id, null);
        $balance = new OtherItemForeignBalance($this->db);
        $bank = $this->container->get(OtherItemBankMatchService::class);
        $first = $this->bankTransaction('2098-08-03', -40);
        $bank->match($this->supplier, $first, $id, null, [], true, $this->principal(40));
        self::assertSame(['amount' => 60.0, 'amount_czk' => 1500.0], $balance->beforePayment($this->supplier, $item, '2098-12-31'));

        $this->markClosing();
        $closing = $this->container->get(ClosingService::class);
        $result = $closing->runFxRevaluation($this->supplier, $this->period, [], 1);
        self::assertArrayNotHasKey('saldo', $result['entry_ids']);
        self::assertSame([['60.00', '120.00']], $this->proof($id));
        self::assertSame(['amount' => 60.0, 'amount_czk' => 1620.0], $balance->beforePayment($this->supplier, $item, '2099-01-01'));
        $closing->runFxRevaluation($this->supplier, $this->period, [], 2);
        self::assertSame([['60.00', '120.00']], $this->proof($id));

        $second = $this->bankTransaction('2099-02-20', -20);
        $bank->match($this->supplier, $second, $id, null, [], true, $this->principal(20));
        $alloc = $this->pdo->prepare('SELECT principal_czk FROM other_item_allocations WHERE supplier_id = ? AND bank_transaction_id = ?');
        $alloc->execute([$this->supplier, $second]);
        self::assertSame('540.00', $alloc->fetchColumn());
        self::assertSame(['amount' => 40.0, 'amount_czk' => 1080.0], $balance->beforePayment($this->supplier, $item, '2099-02-21'));

        try {
            $closing->runFxRevaluation($this->supplier, $this->period, [], 3);
            self::fail('Přecenění se nesmí změnit pod pozdějším zaúčtovaným pohybem.');
        } catch (ClosingException $e) {
            self::assertSame('foreign_item_future_history', $e->errorCode);
        }
        self::assertSame([['60.00', '120.00']], $this->proof($id));

        $entry = $this->pdo->prepare('SELECT fx_entry_id FROM other_item_allocations WHERE supplier_id = ? AND bank_transaction_id = ?');
        $entry->execute([$this->supplier, $first]);
        $this->container->get(PostingService::class)->reverse($this->supplier, (int) $entry->fetchColumn(), ['entry_date' => '2099-02-25']);
        self::assertSame(['amount' => 40.0, 'amount_czk' => 1080.0], $balance->beforePayment($this->supplier, $item, '2099-02-24'));
        self::assertSame(['amount' => 80.0, 'amount_czk' => 2080.0], $balance->beforePayment($this->supplier, $item, '2099-02-25'));
        $next = (int) $this->container->get(AccountingPeriodRepository::class)->findByYear($this->supplier, 2099)['id'];
        $this->markClosing($next);
        $closing->runFxRevaluation($this->supplier, $next, [], 1);
        self::assertSame([['60.00', '120.00'], ['80.00', '120.00']], $this->proof($id));
        self::assertSame(['amount' => 80.0, 'amount_czk' => 2200.0], $balance->beforePayment($this->supplier, $item, '2099-12-31'));
    }

    public function test500CzkAccountPartialPaymentIsRevaluedAtClosingAndSettledToZero(): void
    {
        $items = $this->container->get(OtherItemService::class);
        $id = $this->postedEuroItem($items, 'Syntetický EUR předpis placený z Kč', 100);
        $item = $items->get($this->supplier, $id);
        $balance = new OtherItemForeignBalance($this->db);
        $bank = $this->container->get(OtherItemBankMatchService::class);
        $bank->match($this->supplier, $this->czkTransaction('2098-08-03', -1100), $id, null, [], true, null, 40);
        self::assertSame(['amount' => 60.0, 'amount_czk' => 1500.0], $balance->beforePayment($this->supplier, $item, '2098-12-31'));

        $this->markClosing();
        $this->container->get(ClosingService::class)->runFxRevaluation($this->supplier, $this->period, [], 1);
        self::assertSame([['60.00', '120.00']], $this->proof($id));
        self::assertSame(['amount' => 60.0, 'amount_czk' => 1620.0], $balance->beforePayment($this->supplier, $item, '2099-01-01'));

        $last = $this->czkTransaction('2099-02-20', -1680);
        $bank->match($this->supplier, $last, $id, null, [], true, null, 60);
        $alloc = $this->pdo->prepare('SELECT principal_czk FROM other_item_allocations WHERE supplier_id = ? AND bank_transaction_id = ?');
        $alloc->execute([$this->supplier, $last]);
        self::assertSame('1620.00', $alloc->fetchColumn(), 'Poslední úhrada odúčtuje celou přeceněnou hodnotu.');
        self::assertSame(['amount' => 0.0, 'amount_czk' => 0.0], $balance->beforePayment($this->supplier, $item, '2099-12-31'));
        $next = (int) $this->container->get(AccountingPeriodRepository::class)->findByYear($this->supplier, 2099)['id'];
        $this->markClosing($next);
        $this->container->get(ClosingService::class)->runFxRevaluation($this->supplier, $next, [], 1);
        self::assertSame([['60.00', '120.00']], $this->proof($id), 'Uhrazená položka se už nepřeceňuje.');
    }

    public function test500OneEuroMovementSplitAcrossTwoItemsIsRevaluedPerItemAndReversed(): void
    {
        $items = $this->container->get(OtherItemService::class);
        $first = $this->postedEuroItem($items, 'Syntetická jistina', 100);
        $second = $this->postedEuroItem($items, 'Syntetický úrok', 50);
        $balance = new OtherItemForeignBalance($this->db);
        $tx = $this->bankTransaction('2098-08-03', -60);
        $this->container->get(OtherItemBankMatchService::class)->match($this->supplier, $tx, $first, null, [], true, null, 40,
            [['other_item_id' => $second, 'foreign_amount' => 20]]);
        foreach ([[$first, 60.0, 1500.0], [$second, 30.0, 750.0]] as [$id, $eur, $czk]) {
            self::assertSame(['amount' => $eur, 'amount_czk' => $czk],
                $balance->beforePayment($this->supplier, $items->get($this->supplier, $id), '2098-12-31'));
        }

        $this->markClosing();
        $closing = $this->container->get(ClosingService::class);
        $closing->runFxRevaluation($this->supplier, $this->period, [], 1);
        self::assertSame([['60.00', '120.00']], $this->proof($first));
        self::assertSame([['30.00', '60.00']], $this->proof($second));

        $entry = $this->pdo->prepare('SELECT DISTINCT fx_entry_id FROM other_item_allocations WHERE supplier_id = ? AND bank_transaction_id = ?');
        $entry->execute([$this->supplier, $tx]);
        $this->container->get(PostingService::class)->reverse($this->supplier, (int) $entry->fetchColumn(), ['entry_date' => '2099-02-25']);
        foreach ([[$first, 100.0, 2620.0], [$second, 50.0, 1310.0]] as [$id, $eur, $czk]) {
            self::assertSame(['amount' => $eur, 'amount_czk' => $czk],
                $balance->beforePayment($this->supplier, $items->get($this->supplier, $id), '2099-02-25'));
        }
        $next = (int) $this->container->get(AccountingPeriodRepository::class)->findByYear($this->supplier, 2099)['id'];
        $this->markClosing($next);
        $closing->runFxRevaluation($this->supplier, $next, [], 1);
        self::assertSame([['60.00', '120.00'], ['100.00', '130.00']], $this->proof($first));
        self::assertSame([['30.00', '60.00'], ['50.00', '65.00']], $this->proof($second));
    }

    public function test504SplitEuroMovementAssignsEachPaymentLineToItsOwnItem(): void
    {
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework)
            VALUES (?, '2098-01-01', 'cz_504')")->execute([$this->supplier]);
        $catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2098-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)')
            ->execute([$catalog['activity_kind']['id'], $this->supplier, 'synthetic_split_fx', 'Syntetická činnost']);
        $dims = [$catalog['activity']['id'] => $catalog['activity']['values']['main'],
            $catalog['activity_kind']['id'] => (int) $this->pdo->lastInsertId(),
            $catalog['tax_regime']['id'] => $catalog['tax_regime']['values']['subject']];
        $items = $this->container->get(OtherItemService::class);
        $first = $this->postedEuroItem($items, 'Syntetická jistina 504', 100, $dims);
        $second = $this->postedEuroItem($items, 'Syntetický úrok 504', 50, $dims);
        $tx = $this->bankTransaction('2098-08-03', -60);
        $this->container->get(OtherItemBankMatchService::class)->match($this->supplier, $tx, $first, null, [], true, null, 40,
            [['other_item_id' => $second, 'foreign_amount' => 20]]);

        $this->markClosing();
        $fx = $this->container->get(Fx504Service::class);
        $preview = $fx->preview($this->supplier, $this->period);
        self::assertTrue($preview['complete']);
        $positions = array_values(array_filter($preview['positions'],
            static fn (array $row): bool => ($row['case_origin']['doc_type'] ?? null) === 'other_item'));
        self::assertEqualsCanonicalizing([$first, $second], array_column(array_column($positions, 'case_origin'), 'doc_id'));
        $fx->run($this->supplier, $this->period, ['snapshot_hash' => $preview['snapshot_hash']], 1);
        self::assertSame([['60.00', '120.00']], $this->proof($first));
        self::assertSame([['30.00', '60.00']], $this->proof($second));
    }

    public function testEuroInterestOnGroupLoanAccountIsPostedAndRevalued(): void
    {
        $items = $this->container->get(OtherItemService::class);
        $draft = $items->create($this->supplier, [
            'side' => 'payable', 'kind' => 'other', 'title' => 'Syntetické úroky ze zápůjčky',
            'issued_on' => '2098-11-30', 'due_on' => '2098-11-30', 'currency' => 'EUR', 'amount' => 100,
            'exchange_rate' => 25, 'account_code' => '471', 'counter_account_code' => '562',
        ], null);
        $id = (int) $draft['id'];
        $items->post($this->supplier, $id, null);

        $line = $this->pdo->prepare("SELECT a.account_code, l.side, l.amount, l.currency_code, l.amount_foreign
            FROM other_items o JOIN journal_entry_lines l ON l.entry_id = o.journal_entry_id AND l.supplier_id = o.supplier_id
            JOIN chart_of_accounts a ON a.id = l.account_id WHERE o.supplier_id = ? AND o.id = ? ORDER BY l.side");
        $line->execute([$this->supplier, $id]);
        self::assertSame([
            ['account_code' => '562', 'side' => 'debit', 'amount' => '2500.00', 'currency_code' => null, 'amount_foreign' => null],
            ['account_code' => '471', 'side' => 'credit', 'amount' => '2500.00', 'currency_code' => 'EUR', 'amount_foreign' => '100.00'],
        ], $line->fetchAll(PDO::FETCH_ASSOC));

        $this->markClosing();
        $this->container->get(ClosingService::class)->runFxRevaluation($this->supplier, $this->period, [], 1);
        self::assertSame([['100.00', '200.00']], $this->proof($id));
    }

    public function testEuroItemRepostsWithinItsPeriodOnly(): void
    {
        $items = $this->container->get(OtherItemService::class);
        $draft = $items->create($this->supplier, [
            'side' => 'payable', 'kind' => 'other', 'title' => 'Syntetické úroky na špatném účtu',
            'issued_on' => '2098-11-30', 'due_on' => '2098-11-30', 'currency' => 'EUR', 'amount' => 100,
            'exchange_rate' => 25, 'account_code' => '479', 'counter_account_code' => '562',
        ], null);
        $id = (int) $draft['id'];
        $items->post($this->supplier, $id, null);
        try {
            $items->repost($this->supplier, $id, ['reason' => 'Jiný rok', 'entry_date' => '2099-01-15', 'account_code' => '471'], null);
            self::fail('Přeúčtování EUR předpisu do jiného období musí selhat.');
        } catch (\MyInvoice\Service\Accounting\OtherItemException $e) {
            self::assertSame('foreign_item_repost_period', $e->errorCode);
        }
        $item = $items->repost($this->supplier, $id, ['reason' => 'Účet úroků', 'entry_date' => '2098-12-01', 'account_code' => '471'], null);
        self::assertSame('471', $item['account_code']);

        $this->markClosing();
        $this->container->get(ClosingService::class)->runFxRevaluation($this->supplier, $this->period, [], 1);
        self::assertSame([['100.00', '200.00']], $this->proof($id));
        $line = $this->pdo->prepare("SELECT a.account_code FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
            JOIN other_item_fx_revaluations f ON f.journal_line_id = l.id AND f.supplier_id = l.supplier_id
            WHERE f.supplier_id = ? AND f.other_item_id = ?");
        $line->execute([$this->supplier, $id]);
        self::assertSame('471', $line->fetchColumn());
    }

    public function test504RetainsProvenAdoptedLoanAfterOpeningAndOnRerun(): void
    {
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework)
            VALUES (?, '2098-01-01', 'cz_504')")->execute([$this->supplier]);
        $catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2098-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)')
            ->execute([$catalog['activity_kind']['id'], $this->supplier, 'synthetic_loan_fx', 'Syntetická činnost']);
        $dims = [$catalog['activity']['id'] => $catalog['activity']['values']['main'],
            $catalog['activity_kind']['id'] => (int) $this->pdo->lastInsertId(),
            $catalog['tax_regime']['id'] => $catalog['tax_regime']['values']['subject']];
        $dims = ['dimensions' => $dims, 'dimension_origins' => array_fill_keys(array_keys($dims), ['origin' => 'explicit', 'ref' => 'synthetic-loan'])];
        $this->pdo->prepare("INSERT IGNORE INTO chart_of_accounts (supplier_id, account_code, name, account_type, is_active)
            VALUES (?, '545', 'Syntetické kurzové ztráty', 'expense', 1)")->execute([$this->supplier]);
        $posting = $this->container->get(PostingService::class);
        $entry = $posting->postDocument($this->supplier, 'manual', null, [
            ['account_code' => '221', 'side' => 'debit', 'amount' => 2500.01] + $dims,
            ['account_code' => '461', 'side' => 'credit', 'amount' => 2500.01, 'currency_code' => 'EUR',
                'amount_foreign' => 100, 'fx_rate' => 25] + $dims,
        ], ['entry_date' => '2098-08-01', 'posted' => true]);
        $line = $this->pdo->prepare("SELECT id FROM journal_entry_lines WHERE entry_id = ? AND supplier_id = ? AND side = 'credit'");
        $line->execute([$entry, $this->supplier]);
        $item = $this->container->get(JournalSettlementService::class)->createOtherItem($this->supplier,
            ['line_id' => (int) $line->fetchColumn(), 'amount' => 2500.01], null)['item'];
        $id = (int) $item['id'];

        $this->markClosing();
        $fx = $this->container->get(Fx504Service::class);
        $preview = $fx->preview($this->supplier, $this->period);
        self::assertTrue($preview['complete']);
        self::assertSame(['kind' => 'document', 'doc_type' => 'other_item', 'doc_id' => $id], $preview['positions'][0]['case_origin']);
        self::assertSame('199.99', $preview['totals']['loss']);
        $body = ['snapshot_hash' => $preview['snapshot_hash']];
        $result = $fx->run($this->supplier, $this->period, $body, 1);
        self::assertNull($result['entry_ids']['saldo']);
        self::assertGreaterThan(0, $result['entry_ids']['bank']);
        self::assertSame([['100.00', '199.99']], $this->proof($id));

        $rerun = $fx->run($this->supplier, $this->period, $body, 2);
        self::assertSame($result['entry_ids'], $rerun['entry_ids']);
        self::assertSame([['100.00', '199.99']], $this->proof($id));
        $target = $this->container->get(AccountingPeriodRepository::class)->findByYear($this->supplier, 2099);
        self::assertNull($fx->reverseAtOpen($this->supplier, $this->period, (int) $target['id'], 1));
        $balance = new OtherItemForeignBalance($this->db);
        self::assertSame(['amount' => 100.0, 'amount_czk' => 2700.0], $balance->beforePayment($this->supplier, $item, '2099-02-20'));

        $this->markClosing((int) $target['id']);
        $next = $fx->preview($this->supplier, (int) $target['id']);
        self::assertTrue($next['complete']);
        self::assertSame('-2700.00', $next['positions'][0]['booked_czk']);
        self::assertSame('50.00', $next['totals']['loss']);
        $fx->run($this->supplier, (int) $target['id'], ['snapshot_hash' => $next['snapshot_hash']], 1);
        self::assertSame([['100.00', '199.99'], ['100.00', '50.00']], $this->proof($id));
        self::assertSame(['amount' => 100.0, 'amount_czk' => 2750.0], $balance->beforePayment($this->supplier, $item, '2099-12-31'));
    }

    private function markClosing(?int $period = null): void
    {
        $this->pdo->prepare("UPDATE accounting_periods SET status = 'closing' WHERE supplier_id = ? AND id = ?")
            ->execute([$this->supplier, $period ?? $this->period]);
    }

    private function bankTransaction(string $date, float $amount): int
    {
        $account = '3000000004';
        $this->pdo->prepare("INSERT IGNORE INTO supplier_bank_accounts
            (supplier_id, account_canonical, account_number, bank_code, bank_code_norm, currency) VALUES (?, ?, ?, '0100', '0100', 'EUR')")
            ->execute([$this->supplier, $account, $account]);
        $this->pdo->prepare("INSERT INTO bank_statements
            (supplier_id, file_name, file_hash, account_number, bank_code, statement_date, currency) VALUES (?, ?, ?, ?, '0100', ?, 'EUR')")
            ->execute([$this->supplier, 'synthetic-' . $date, hash('sha256', $date), $account, $date]);
        $statement = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, match_status)
            VALUES (?, ?, ?, 'EUR', 'unmatched')")->execute([$statement, $date, $amount]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<int,int> $dimensions hlavička dimenzí dokladu (rámec 504) */
    private function postedEuroItem(OtherItemService $items, string $title, float $amount, array $dimensions = []): int
    {
        $draft = $items->create($this->supplier, [
            'side' => 'payable', 'kind' => 'rent', 'title' => $title,
            'issued_on' => '2098-08-01', 'due_on' => '2098-08-03', 'currency' => 'EUR', 'amount' => $amount,
            'exchange_rate' => 25, 'counter_account_code' => '518',
        ], null);
        if ($dimensions !== []) {
            $this->container->get(DimensionService::class)->saveDocument($this->supplier, 'other_item', (int) $draft['id'], $dimensions, null);
        }
        $items->post($this->supplier, (int) $draft['id'], null);
        return (int) $draft['id'];
    }

    private function czkTransaction(string $date, float $amount): int
    {
        $this->pdo->prepare("INSERT INTO bank_statements
            (supplier_id, file_name, file_hash, account_number, bank_code, statement_date, currency) VALUES (?, ?, ?, '1000000005', '0100', ?, 'CZK')")
            ->execute([$this->supplier, 'synthetic-czk-' . $date, hash('sha256', 'czk' . $date . $amount), $date]);
        $statement = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, match_status)
            VALUES (?, ?, ?, 'CZK', 'unmatched')")->execute([$statement, $date, $amount]);
        return (int) $this->pdo->lastInsertId();
    }

    private function principal(float $amount): array
    {
        return ['principal_amount' => $amount, 'interest_amount' => 0, 'fee_amount' => 0];
    }

    private function proof(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT basis_foreign, delta_czk FROM other_item_fx_revaluations WHERE supplier_id = ? AND other_item_id = ? ORDER BY journal_line_id');
        $stmt->execute([$this->supplier, $id]);
        return $stmt->fetchAll(PDO::FETCH_NUM);
    }
}
