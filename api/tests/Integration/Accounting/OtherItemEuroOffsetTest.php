<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\Closing\Fx504Service;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\JournalSettlementService;
use MyInvoice\Service\Accounting\OtherItemException;
use MyInvoice\Service\Accounting\OtherItemForeignBalance;
use MyInvoice\Service\Accounting\OtherItemOffsetService;
use MyInvoice\Service\Accounting\OtherItemService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\SaldoService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Zápočet eurové ostatní položky: odúčtuje poměrnou korunovou účetní hodnotu, protiúčet
 * ocení kurzem dne zápočtu, rozdíl zaúčtuje na 563/663 a úhrada je pro přecenění
 * i saldokonto doložená stejně jako eurová úhrada z banky.
 */
#[Group('integration')]
final class OtherItemEuroOffsetTest extends TestCase
{
    use IsolatedSupplierTrait;

    private ContainerInterface $container;
    private Connection $db;
    private PDO $pdo;
    private OtherItemService $items;
    private OtherItemOffsetService $offsets;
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
            VALUES ('2098-08-01','EUR',25), ('2098-09-15','EUR',24), ('2098-12-31','EUR',27), ('2099-02-20','EUR',28)
            ON DUPLICATE KEY UPDATE rate = VALUES(rate)");
        $this->items = $this->container->get(OtherItemService::class);
        $this->offsets = $this->container->get(OtherItemOffsetService::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testPartialOffsetCarriesThroughClosingFinalOffsetAndReversal(): void
    {
        $id = $this->payable('325');
        $item = $this->items->get($this->supplier, $id);
        $balance = new OtherItemForeignBalance($this->db);

        $preview = $this->offsets->preview($this->supplier, $id, ['date' => '2098-09-15', 'amount' => 40, 'account_id' => $this->accountId('395')]);
        self::assertSame(24.0, $preview['rate']);
        self::assertSame(1000.0, $preview['carrying_released']);
        self::assertSame(960.0, $preview['counter_value']);
        self::assertSame(-40.0, $preview['fx_difference']);
        self::assertSame('gain', $preview['fx_kind']);

        $first = $this->offsets->offset($this->supplier, $id, [
            'account_id' => $this->accountId('395'), 'date' => '2098-09-15', 'amount' => 40,
        ], ['user_id' => null]);
        // Účet položky odúčtuje účetní hodnotu 1 000 Kč (40 EUR z 2 500 Kč za 100 EUR):
        // hodnota dne 960 Kč proti 395 a kurzový zisk 40 Kč jako eurová stopa s nulou EUR.
        self::assertSame([
            '325:debit:960.00:EUR:40.00', '395:credit:960.00::',
            '325:debit:40.00:EUR:0.00', '663:credit:40.00::',
        ], $this->lines($first['entry_id']));
        $allocation = $this->allocation($first['allocation_id']);
        self::assertSame(['40.00', '1000.00', $first['entry_id']], [$allocation['amount'], $allocation['principal_czk'], (int) $allocation['fx_entry_id']]);
        self::assertSame(['amount' => 60.0, 'amount_czk' => 1500.0], $balance->beforePayment($this->supplier, $item, '2098-12-31'));
        $saldo = $this->saldo('325', '2098-09-30');
        self::assertSame(150000, $this->cents($saldo['gl_balance']));
        self::assertTrue($saldo['matches']);

        $this->markClosing($this->period);
        $closing = $this->container->get(ClosingService::class);
        $closing->runFxRevaluation($this->supplier, $this->period, [], 1);
        self::assertSame([['60.00', '120.00']], $this->proof($id));
        self::assertSame(['amount' => 60.0, 'amount_czk' => 1620.0], $balance->beforePayment($this->supplier, $item, '2099-01-01'));

        // Konečný zápočet proti 461 (eurový protiúčet nese stopu) uvolní zbytek po přecenění.
        $final = $this->offsets->offset($this->supplier, $id, [
            'account_id' => $this->accountId('461'), 'date' => '2099-02-20', 'amount' => 60,
        ], ['user_id' => null]);
        self::assertSame([
            '325:debit:1680.00:EUR:60.00', '461:credit:1680.00:EUR:60.00',
            '325:credit:60.00:EUR:0.00', '563:debit:60.00::',
        ], $this->lines($final['entry_id']));
        self::assertSame(['amount' => 0.0, 'amount_czk' => 0.0], $balance->beforePayment($this->supplier, $item, '2099-02-21'));
        self::assertSame(0, $this->cents($this->items->get($this->supplier, $id)['remaining_amount']));
        self::assertSame('1620.00', $this->allocation($final['allocation_id'])['principal_czk']);
        self::assertTrue($this->saldo('325', '2099-02-28')['matches']);

        $cancelled = $this->offsets->cancel($this->supplier, $id, $final['allocation_id'], 'Syntetické storno', '2099-02-25', ['user_id' => null]);
        self::assertSame('2099-02-25', $cancelled['reversed_on']);
        self::assertSame(['amount' => 0.0, 'amount_czk' => 0.0], $balance->beforePayment($this->supplier, $item, '2099-02-24'));
        self::assertSame(['amount' => 60.0, 'amount_czk' => 1620.0], $balance->beforePayment($this->supplier, $item, '2099-02-25'));
        self::assertSame(6000, $this->cents($this->items->get($this->supplier, $id)['remaining_amount']));
        self::assertTrue($this->saldo('325', '2099-02-28')['matches']);

        $next = (int) $this->container->get(AccountingPeriodRepository::class)->findByYear($this->supplier, 2099)['id'];
        $this->pdo->exec("INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES ('2099-12-31','EUR',27.5)
            ON DUPLICATE KEY UPDATE rate = VALUES(rate)");
        $this->markClosing($next);
        $closing->runFxRevaluation($this->supplier, $next, [], 1);
        self::assertSame([['60.00', '120.00'], ['60.00', '30.00']], $this->proof($id));
    }

    /** Náhled zápočtu ukazuje účet kurzového rozdílu po přesměrování na jedinou analytiku jako zápis. */
    public function testPreviewShowsFxAccountRedirectedLikePosting(): void
    {
        $parent = $this->accountId('663');
        $this->pdo->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, tax_deductibility, parent_id, is_synthetic, is_active)
                             SELECT supplier_id, '663.100', 'Syntetické kurzové zisky', account_type, normal_side, 'deductible', id, 0, 1 FROM chart_of_accounts WHERE id = ?")
            ->execute([$parent]);
        $id = $this->payable('325');
        $preview = $this->offsets->preview($this->supplier, $id, ['date' => '2098-09-15', 'amount' => 40, 'account_id' => $this->accountId('395')]);
        self::assertSame('663.100', $preview['fx_account']);
        self::assertContains('663.100', array_column($preview['lines'], 'account_code'));
        $first = $this->offsets->offset($this->supplier, $id, [
            'account_id' => $this->accountId('395'), 'date' => '2098-09-15', 'amount' => 40,
        ], ['user_id' => null]);
        self::assertContains('325:debit:40.00:EUR:0.00', $this->lines($first['entry_id']));
        self::assertContains('663.100:credit:40.00::', $this->lines($first['entry_id']));
    }

    public function testReceivableOffsetInSingleEntryFormKeepsItemLineWhole(): void
    {
        $this->pdo->prepare("INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, '2098-01-01', 'single')")
            ->execute([$this->supplier]);
        $id = $this->receivable('315');
        $result = $this->offsets->offset($this->supplier, $id, [
            'account_id' => $this->accountId('325'), 'date' => '2098-09-15', 'amount' => 100,
        ], ['user_id' => null]);
        // Pohledávka 2 500 Kč, hodnota dne 2 400 Kč: ztráta 100 Kč, dvě dvojice bez dělení řádku položky.
        self::assertSame([
            '325:debit:2400.00:EUR:100.00:1', '315:credit:2400.00:EUR:100.00:1',
            '563:debit:100.00:::2', '315:credit:100.00:EUR:0.00:2',
        ], $this->lines($result['entry_id'], true));
        $item = $this->items->get($this->supplier, $id);
        self::assertSame(['amount' => 0.0, 'amount_czk' => 0.0],
            (new OtherItemForeignBalance($this->db))->beforePayment($this->supplier, $item, '2098-12-31'));
        self::assertSame('2500.00', $this->allocation($result['allocation_id'])['principal_czk']);
    }

    public function testRefusesUnprovenOrBackdatedOffsets(): void
    {
        $id = $this->payable('325');
        $this->assertRefused('offset_account_money', fn () => $this->offsets->offset($this->supplier, $id, [
            'account_id' => $this->accountId('221'), 'date' => '2098-09-15', 'amount' => 10,
        ], ['user_id' => null]));
        $this->assertRefused('overpayment', fn () => $this->offsets->offset($this->supplier, $id, [
            'account_id' => $this->accountId('395'), 'date' => '2098-09-15', 'amount' => 100.01,
        ], ['user_id' => null]));
        $first = $this->offsets->offset($this->supplier, $id, [
            'account_id' => $this->accountId('395'), 'date' => '2098-09-15', 'amount' => 10,
        ], ['user_id' => null]);
        $this->assertRefused('foreign_item_future_history', fn () => $this->offsets->offset($this->supplier, $id, [
            'account_id' => $this->accountId('395'), 'date' => '2098-09-01', 'amount' => 10,
        ], ['user_id' => null]));
        $this->assertRefused('offset_use_detach', fn () => $this->items->unallocate($this->supplier, $id, $first['allocation_id']));
        $this->offsets->offset($this->supplier, $id, [
            'account_id' => $this->accountId('395'), 'date' => '2098-10-01', 'amount' => 10,
        ], ['user_id' => null]);
        try {
            $this->offsets->cancel($this->supplier, $id, $first['allocation_id'], 'Syntetické storno', '2098-09-20', ['user_id' => null]);
            self::fail('Zápočet pod pozdějším zápočtem nejde stornovat zpětně.');
        } catch (PostingException $e) {
            self::assertSame('foreign_item_future_history', $e->errorCode, $e->getMessage());
        }

        // Korunový ruční zápis bez eurové stopy účetní hodnotu nedoloží.
        $posting = $this->container->get(PostingService::class);
        $plain = $posting->postDocument($this->supplier, 'manual', null, [
            ['account_code' => '325', 'side' => 'debit', 'amount' => 250],
            ['account_code' => '395', 'side' => 'credit', 'amount' => 250],
        ], ['entry_date' => '2098-10-01', 'posted' => true]);
        self::assertSame([], $this->offsets->lineCandidates($this->supplier, $id));
        $this->assertRefused('offset_line_foreign_missing', fn () => $this->offsets->attach($this->supplier, $id,
            ['line_id' => $this->lineId($plain, '325'), 'amount' => 10], null));

        // Zápis s eurovou stopou, ale jinou korunovou hodnotou než poměrná účetní hodnota.
        $wrong = $posting->postDocument($this->supplier, 'manual', null, [
            ['account_code' => '325', 'side' => 'debit', 'amount' => 240, 'currency_code' => 'EUR', 'amount_foreign' => 10, 'fx_rate' => 24],
            ['account_code' => '395', 'side' => 'credit', 'amount' => 240],
        ], ['entry_date' => '2098-10-01', 'posted' => true]);
        $this->assertRefused('offset_line_carrying', fn () => $this->offsets->attach($this->supplier, $id,
            ['line_id' => $this->lineId($wrong, '325'), 'amount' => 10], null));
        self::assertSame('2098-09-15', $this->allocation($first['allocation_id'])['payment_on']);
    }

    public function testAttachesEuroTracedJournalLineAtCarryingValue(): void
    {
        $id = $this->payable('325');
        $posting = $this->container->get(PostingService::class);
        $entry = $posting->postDocument($this->supplier, 'manual', null, [
            ['account_code' => '325', 'side' => 'debit', 'amount' => 1000, 'currency_code' => 'EUR', 'amount_foreign' => 40, 'fx_rate' => 25],
            ['account_code' => '395', 'side' => 'credit', 'amount' => 1000],
        ], ['entry_date' => '2098-10-01', 'posted' => true]);
        $candidates = $this->offsets->lineCandidates($this->supplier, $id);
        self::assertCount(1, $candidates);
        self::assertSame(40.0, $candidates[0]['amount_foreign']);
        $this->assertRefused('offset_line_partial', fn () => $this->offsets->attach($this->supplier, $id,
            ['line_id' => $candidates[0]['line_id'], 'amount' => 20], null));

        $attached = $this->offsets->attach($this->supplier, $id, ['line_id' => $candidates[0]['line_id'], 'amount' => 40], null);
        self::assertSame($entry, $attached['entry_id']);
        $item = $this->items->get($this->supplier, $id);
        self::assertSame(['amount' => 60.0, 'amount_czk' => 1500.0],
            (new OtherItemForeignBalance($this->db))->beforePayment($this->supplier, $item, '2098-12-31'));

        $this->offsets->detach($this->supplier, $id, $attached['allocation_id']);
        self::assertSame(['amount' => 100.0, 'amount_czk' => 2500.0],
            (new OtherItemForeignBalance($this->db))->beforePayment($this->supplier, $item, '2098-12-31'));
    }

    public function test504KeepsOffsetLinesInItemCase(): void
    {
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework)
            VALUES (?, '2098-01-01', 'cz_504')")->execute([$this->supplier]);
        $catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2098-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values (type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)')
            ->execute([$catalog['activity_kind']['id'], $this->supplier, 'synthetic_offset_fx', 'Syntetická činnost']);
        $dims = [$catalog['activity']['id'] => $catalog['activity']['values']['main'],
            $catalog['activity_kind']['id'] => (int) $this->pdo->lastInsertId(),
            $catalog['tax_regime']['id'] => $catalog['tax_regime']['values']['subject']];
        $dims = ['dimensions' => $dims, 'dimension_origins' => array_fill_keys(array_keys($dims), ['origin' => 'explicit', 'ref' => 'synthetic-offset'])];
        $this->pdo->prepare("INSERT IGNORE INTO chart_of_accounts (supplier_id, account_code, name, account_type, is_active)
            VALUES (?, '545', 'Syntetické kurzové ztráty', 'expense', 1), (?, '645', 'Syntetické kurzové zisky', 'revenue', 1)")
            ->execute([$this->supplier, $this->supplier]);
        $posting = $this->container->get(PostingService::class);
        $entry = $posting->postDocument($this->supplier, 'manual', null, [
            ['account_code' => '221', 'side' => 'debit', 'amount' => 2500] + $dims,
            ['account_code' => '461', 'side' => 'credit', 'amount' => 2500, 'currency_code' => 'EUR', 'amount_foreign' => 100, 'fx_rate' => 25] + $dims,
        ], ['entry_date' => '2098-08-01', 'posted' => true]);
        $line = $this->pdo->prepare("SELECT id FROM journal_entry_lines WHERE entry_id = ? AND supplier_id = ? AND side = 'credit'");
        $line->execute([$entry, $this->supplier]);
        $item = $this->container->get(JournalSettlementService::class)->createOtherItem($this->supplier,
            ['line_id' => (int) $line->fetchColumn(), 'amount' => 2500], null)['item'];
        $id = (int) $item['id'];
        (new DimensionAssignmentRepository($this->db))->replaceDocumentDimensions($this->supplier, 'other_item', $id, $dims['dimensions'], []);

        $offset = $this->offsets->offset($this->supplier, $id, [
            'account_id' => $this->accountId('395'), 'date' => '2098-09-15', 'amount' => 40,
        ], ['user_id' => null]);
        self::assertSame('1000.00', $this->allocation($offset['allocation_id'])['principal_czk']);

        $this->markClosing($this->period);
        $fx = $this->container->get(Fx504Service::class);
        $preview = $fx->preview($this->supplier, $this->period);
        self::assertTrue($preview['complete']);
        $positions = array_values(array_filter($preview['positions'],
            static fn (array $row): bool => ($row['case_origin']['doc_id'] ?? null) === $id));
        self::assertCount(1, $positions);
        self::assertSame('-1500.00', $positions[0]['booked_czk']);
        $fx->run($this->supplier, $this->period, ['snapshot_hash' => $preview['snapshot_hash']], 1);
        self::assertSame([['60.00', '120.00']], $this->proof($id));
    }

    private function payable(string $account): int
    {
        return $this->postedItem('payable', $account, '518');
    }

    private function receivable(string $account): int
    {
        return $this->postedItem('receivable', $account, '604');
    }

    private function postedItem(string $side, string $account, string $counter): int
    {
        $draft = $this->items->create($this->supplier, [
            'side' => $side, 'kind' => 'other', 'title' => 'Syntetická EUR položka', 'partner_name' => 'Syntetický partner',
            'issued_on' => '2098-08-01', 'due_on' => '2098-08-31', 'currency' => 'EUR', 'amount' => 100,
            'exchange_rate' => 25, 'account_code' => $account, 'counter_account_code' => $counter,
        ], null);
        $this->items->post($this->supplier, (int) $draft['id'], null);
        return (int) $draft['id'];
    }

    private function assertRefused(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Očekávané odmítnutí ' . $code . '.');
        } catch (OtherItemException $e) {
            self::assertSame($code, $e->errorCode, $e->getMessage());
        }
    }

    /** @return list<string> účet:strana:částka:měna:cizí[:dvojice] */
    private function lines(int $entryId, bool $pairs = false): array
    {
        $stmt = $this->pdo->prepare('SELECT a.account_code, l.side, l.amount, l.currency_code, l.amount_foreign, l.pair_no
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.entry_id = ? ORDER BY l.line_no, l.id');
        $stmt->execute([$this->supplier, $entryId]);
        return array_map(static fn (array $r): string => implode(':', [$r['account_code'], $r['side'], $r['amount'],
                (string) $r['currency_code'], (string) $r['amount_foreign']]) . ($pairs ? ':' . $r['pair_no'] : ''),
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string,mixed> */
    private function allocation(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT amount, principal_czk, fx_entry_id, payment_on, reversed_on FROM other_item_allocations WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$this->supplier, $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function lineId(int $entryId, string $account): int
    {
        $stmt = $this->pdo->prepare('SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND a.account_code = ?');
        $stmt->execute([$this->supplier, $entryId, $account]);
        return (int) $stmt->fetchColumn();
    }

    private function accountId(string $code): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        $stmt->execute([$this->supplier, $code]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array<string,mixed> */
    private function saldo(string $account, string $asOf): array
    {
        $period = (int) $this->container->get(AccountingPeriodRepository::class)->findByYear($this->supplier, (int) substr($asOf, 0, 4))['id'];
        foreach ($this->container->get(SaldoService::class)->build($this->supplier, $period, $asOf, $account)['accounts'] as $block) {
            if ($block['account']['code'] === $account) return $block;
        }
        self::fail('Saldokonto účtu ' . $account . ' chybí.');
    }

    private function markClosing(int $period): void
    {
        $this->pdo->prepare("UPDATE accounting_periods SET status = 'closing' WHERE supplier_id = ? AND id = ?")
            ->execute([$this->supplier, $period]);
    }

    private function proof(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT basis_foreign, delta_czk FROM other_item_fx_revaluations WHERE supplier_id = ? AND other_item_id = ? ORDER BY journal_line_id');
        $stmt->execute([$this->supplier, $id]);
        return $stmt->fetchAll(PDO::FETCH_NUM);
    }

    private function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
