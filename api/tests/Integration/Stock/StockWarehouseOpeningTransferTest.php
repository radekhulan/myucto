<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockWarehouseAnalyticsAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockWarehouseAnalytics;
use PDO;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class StockWarehouseOpeningTransferTest extends StockTestCase
{
    private const START = '2099-01-01';

    public function testOpeningTransferPostsBalancedPairsAndOnlyOnce(): void
    {
        [$supplier, $changes, $posting, $analytics] = $this->fixture();
        $this->book($posting, $supplier, ['132' => 180]);
        $before = $analytics->state($supplier, self::START);
        self::assertTrue($before['opening_transfer_available'] ?? false);
        $preview = $analytics->configure($supplier, self::START, $changes, $this->userId, $before['revision'], previewTransfer: true);
        self::assertSame([
            ['debit_account' => '132.811', 'credit_account' => '132', 'amount' => '100.00'],
            ['debit_account' => '132.812', 'credit_account' => '132', 'amount' => '80.00'],
        ], $preview['lines']);
        self::assertSame('ready', $preview['status']);
        self::assertSame([], $analytics->map($supplier, self::START));
        self::assertSame(0, $this->journalCount($supplier));
        $saved = $analytics->configure($supplier, self::START, $changes, $this->userId, $before['revision'], $preview['preview_hash']);
        $id = $saved['transfer_journal_entry_id'];
        $stmt = $this->db->pdo()->prepare("SELECT GROUP_CONCAT(a.account_code ORDER BY l.side SEPARATOR '/') AS pair_codes
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND l.pair_no IS NOT NULL GROUP BY l.pair_no ORDER BY pair_codes");
        $stmt->execute([$supplier, $id]);
        self::assertSame(['132.811/132', '132.812/132'], $stmt->fetchAll(PDO::FETCH_COLUMN));
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($supplier, 2099);
        $report = $this->container->get(StockAccountingReconciliation::class)->report($supplier, $period, self::START);
        self::assertTrue($report['ok']);
        try {
            $analytics->configure($supplier, self::START, $changes, $this->userId, $before['revision'], $preview['preview_hash']);
            self::fail('Opakované potvrzení nesmí vytvořit druhý zápis.');
        } catch (StockException $e) {
            self::assertSame('stock_analytics_stale', $e->errorCode);
        }
        self::assertSame(1, $this->journalCount($supplier));
    }

    public function testPreviewDistinguishesUnclearBalancesFromAlreadySplitBalances(): void
    {
        [$supplier, $changes, $posting, $analytics] = $this->fixture();
        $this->book($posting, $supplier, ['132' => 120, '132.811' => 60]);
        $revision = $analytics->state($supplier, self::START)['revision'];
        try {
            $analytics->configure($supplier, self::START, $changes, $this->userId, $revision, previewTransfer: true);
            self::fail('Shodný součet nestačí, pokud účty neodpovídají výchozí mapě.');
        } catch (StockException $e) {
            self::assertSame('stock_analytics_transfer_conflict', $e->errorCode);
        }
        $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '132.811', 'side' => 'debit', 'amount' => '40.00', 'pair_group' => 'first'],
            ['account_code' => '132', 'side' => 'credit', 'amount' => '40.00', 'pair_group' => 'first'],
            ['account_code' => '132.812', 'side' => 'debit', 'amount' => '80.00', 'pair_group' => 'second'],
            ['account_code' => '132', 'side' => 'credit', 'amount' => '80.00', 'pair_group' => 'second'],
        ], ['entry_date' => self::START]);
        self::assertSame(['status' => 'already_distributed', 'lines' => [], 'preview_hash' => null],
            $analytics->configure($supplier, self::START, $changes, $this->userId, $revision, previewTransfer: true));
        $saved = $analytics->configure($supplier, self::START, $changes, $this->userId, $revision);
        self::assertArrayNotHasKey('transfer_journal_entry_id', $saved);
        self::assertSame(0, $this->journalCount($supplier));
    }

    public function testActionRequiresPostingPermissionAndExplicitConfirmation(): void
    {
        [$supplier, $changes, $posting, $analytics] = $this->fixture();
        $this->book($posting, $supplier, ['132' => 180]);
        $payload = ['supplier_id' => $supplier, 'date' => self::START, 'assignments' => $changes,
            'revision' => $analytics->state($supplier, self::START)['revision']];
        $permissions = ['stock' => AccessLevel::WRITE->value, 'accounting' => AccessLevel::WRITE->value,
            'settings.company.write' => AccessLevel::WRITE->value];
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/stock/accounting-analytics')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier);
        $action = $this->container->get(StockWarehouseAnalyticsAction::class);
        $denied = $action->update($request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Správce', 'staff', true, $permissions))
            ->withParsedBody($payload + ['preview_transfer' => true]), new Response());
        self::assertSame(403, $denied->getStatusCode());
        self::assertSame('stock_analytics_transfer_forbidden', json_decode((string) $denied->getBody(), true)['error']['code']);
        $permissions['accounting.journal.post'] = AccessLevel::WRITE->value;
        $allowed = $request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Účetní', 'staff', true, $permissions));
        $preview = $action->update($allowed->withParsedBody($payload + ['preview_transfer' => true]), new Response());
        self::assertSame(200, $preview->getStatusCode());
        $plan = json_decode((string) $preview->getBody(), true);
        $withoutConsent = $action->update($allowed->withParsedBody($payload + ['preview_hash' => $plan['preview_hash']]), new Response());
        self::assertSame(422, $withoutConsent->getStatusCode());
        self::assertSame(0, $this->journalCount($supplier));
    }

    public function testConfirmationRechecksLedgerAfterPreview(): void
    {
        [$supplier, $changes, $posting, $analytics] = $this->fixture();
        $this->book($posting, $supplier, ['132' => 180]);
        $revision = $analytics->state($supplier, self::START)['revision'];
        $preview = $analytics->configure($supplier, self::START, $changes, $this->userId, $revision, previewTransfer: true);
        $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '132.811', 'side' => 'debit', 'amount' => '1.00'],
            ['account_code' => '132', 'side' => 'credit', 'amount' => '1.00'],
        ], ['entry_date' => self::START]);
        try {
            $analytics->configure($supplier, self::START, $changes, $this->userId, $revision, $preview['preview_hash']);
            self::fail('Převod se nesmí zaúčtovat podle zastaralého náhledu.');
        } catch (StockException $e) {
            self::assertSame('stock_analytics_transfer_conflict', $e->errorCode);
        }
        self::assertSame([], $analytics->map($supplier, self::START));
        self::assertSame(0, $this->journalCount($supplier));
    }

    private function fixture(): array
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', stock_a_analytics = 1 WHERE id = ?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2099-01-01', 'A')")->execute([$supplier]);
        $pdo->prepare("INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, '2099-01-01', 'single')")->execute([$supplier]);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, self::START, '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $accounts = $this->container->get(ChartOfAccountsRepository::class);
        $parent = $accounts->findByCode($supplier, '132', self::START)['id'];
        $item = $this->item($supplier, 'PREVOD-PS');
        $changes = [];
        foreach (['132.811' => 100, '132.812' => 80] as $code => $value) {
            $accounts->insert($supplier, ['account_code' => $code, 'name' => 'Analytika ' . $code,
                'account_type' => 'asset', 'normal_side' => 'debit', 'parent_id' => $parent, 'is_synthetic' => false], self::START);
            $warehouse = $this->warehouse($supplier, $code, false);
            $draft = $this->documents->create($supplier, ['doc_type' => 'receipt', 'doc_date' => self::START, 'warehouse_id' => $warehouse,
                'description' => 'Počáteční soupis', 'lines' => [['stock_item_id' => $item, 'qty' => '1', 'unit_cost' => $value]]], $this->userId);
            $this->documents->post($supplier, (int) $draft['id'], $this->userId, openingBalance: true);
            $changes[] = ['warehouse_id' => $warehouse, 'item_type' => 'goods', 'account_code' => $code];
        }
        return [$supplier, $changes, $this->container->get(PostingService::class), $this->container->get(StockWarehouseAnalytics::class)];
    }

    private function book(PostingService $posting, int $supplier, array $opening): void
    {
        $lines = [];
        foreach ($opening as $code => $amount) {
            $lines[] = ['account_code' => (string) $code, 'side' => 'debit', 'amount' => $amount];
        }
        $lines[] = ['account_code' => '701', 'side' => 'credit', 'amount' => array_sum($opening)];
        $posting->postDocument($supplier, 'opening', null, $lines, ['entry_date' => self::START]);
    }

    private function journalCount(int $supplier): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ? AND source_type = 'manual' AND document_no LIKE 'SKL-AN-%'");
        $stmt->execute([$supplier]);
        return (int) $stmt->fetchColumn();
    }
}
