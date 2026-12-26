<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Repository\RevenueClassificationRuleRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\DocumentAutoPoster;
use MyInvoice\Service\Accounting\DocumentJournalSync;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class ZeroInvoicePostingTest extends StockTestCase
{
    public function testOffsettingRevenueAccountsStayInClosingUntilPosted(): void
    {
        [$sid, $id] = $this->issued();
        $this->saleItem($id, 1000, '604');
        $minus = $this->saleItem($id, -1000, '602');

        self::assertSame([$id], $this->unposted($sid));
        $this->post($sid, $id);
        self::assertSame(['602 debit 1000.00', '604 credit 1000.00'], $this->journal($id));
        self::assertSame([], $this->unposted($sid));

        $this->db->pdo()->prepare("UPDATE invoice_items SET revenue_account_code = '604' WHERE id = ?")->execute([$minus]);
        self::assertNull($this->container->get(DocumentJournalSync::class)->repostForceEdit($sid, 'invoice', $id));
        self::assertSame([], (new DocumentPostingGroup($this->db))->active($sid, 'invoice', $id));
        self::assertSame([], $this->unposted($sid));
    }

    public function testNegativeAmountRoundedToZeroPostsRoundingIncome(): void
    {
        [$sid, $id] = $this->issued();
        $this->saleItem($id, -0.3);
        $this->db->pdo()->prepare('UPDATE invoices SET total_without_vat = -0.30, total_vat = -0.06 WHERE id = ?')->execute([$id]);
        $this->post($sid, $id);
        self::assertSame(['343 debit 0.06', '602 debit 0.30', '648 credit 0.36'], $this->journal($id));
    }

    public function testHeaderDiscountFullyOffsetsMultipleAccounts(): void
    {
        [$sid, $id] = $this->issued();
        $this->saleItem($id, 1200, '604');
        $this->saleItem($id, 800, '602');
        $this->db->pdo()->prepare('UPDATE invoices SET discount_percent = 100 WHERE id = ?')->execute([$id]);
        $discount = $this->saleItem($id, -2000);
        $this->db->pdo()->prepare("UPDATE invoice_items SET item_kind = 'discount' WHERE id = ?")->execute([$discount]);
        self::assertSame([], $this->unposted($sid));
        $this->post($sid, $id);
        self::assertSame([], $this->journal($id));
    }

    public function testDiscountWithNegativeItemDoesNotConcealReclassification(): void
    {
        [$sid, $id] = $this->issued();
        $this->saleItem($id, 100, '604');
        $this->saleItem($id, 100, '602');
        $this->saleItem($id, 100, '602');
        $this->saleItem($id, -200, '602');
        $this->db->pdo()->prepare('UPDATE invoices SET discount_percent = 100 WHERE id = ?')->execute([$id]);
        $discount = $this->saleItem($id, -100);
        $this->db->pdo()->prepare("UPDATE invoice_items SET item_kind = 'discount' WHERE id = ?")->execute([$discount]);
        self::assertSame([$id], $this->unposted($sid));
        $this->post($sid, $id);
        self::assertSame(['602 debit 66.67', '604 credit 66.67'], $this->journal($id));
    }

    public function testVatAnalyticsCanRequirePostingWithoutRevenue(): void
    {
        [$sid, $id] = $this->issued();
        $pdo = $this->db->pdo();
        $this->saleItem($id, 400);
        foreach ([[12, -700, -84], [0, 300, 0]] as [$rate, $base, $tax]) {
            $line = $this->saleItem($id, $base);
            $pdo->prepare(
                'UPDATE invoice_items SET vat_rate_id = (SELECT id FROM vat_rates WHERE rate_percent = ? AND is_reverse_charge = 0 ORDER BY id LIMIT 1),
                 vat_rate_snapshot = ?, total_vat = ?, total_with_vat = ? WHERE id = ?'
            )->execute([$rate, $rate, $tax, $base + $tax, $line]);
        }
        self::assertSame([], $this->unposted($sid));
        (new PostingRuleRepository($this->db))->upsertOverride($sid, 'invoice.vat.output.21', null, '343.100', 'DPH výstup 21 %');
        self::assertSame([$id], $this->unposted($sid));
        $this->post($sid, $id);
        self::assertSame(['343 credit 84.00', '343 debit 84.00'], $this->journal($id));
    }

    public function testClassificationRuleDistinguishesDefaultFromGoods(): void
    {
        [$sid, $id] = $this->issued();
        $plus = $this->saleItem($id, 100);
        $this->saleItem($id, -100);
        $this->db->pdo()->prepare("UPDATE invoice_items SET description = 'Prodej ZBOŽÍ - 50' WHERE id = ?")->execute([$plus]);
        (new RevenueClassificationRuleRepository($this->db))->insert($sid, [
            'name' => 'Prodej', 'description_contains' => 'zbozi 50', 'target_account_code' => '604',
        ], $this->userId);
        self::assertSame([$id], $this->unposted($sid));
        $this->post($sid, $id);
        self::assertSame(['602 debit 100.00', '604 credit 100.00'], $this->journal($id));
    }

    public function testStockCategorySuppliesTheRevenueAccount(): void
    {
        [$sid, $id] = $this->issued();
        $pdo = $this->db->pdo();
        $product = $this->item($sid, 'TEST641');
        $pdo->prepare("INSERT INTO stock_categories (supplier_id, code, name, path, depth, revenue_account_code) VALUES (?, 'TEST641', 'Zboží', '/', 0, '604')")
            ->execute([$sid]);
        $category = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE stock_categories SET path = ? WHERE id = ?')->execute(["/{$category}/", $category]);
        $pdo->prepare('INSERT INTO stock_item_categories (supplier_id, stock_item_id, category_id, is_primary) VALUES (?, ?, ?, 1)')
            ->execute([$sid, $product, $category]);
        $this->invoiceItem($id, $product, null, '1.000', 100);
        $this->saleItem($id, -100);
        self::assertSame([$id], $this->unposted($sid));
        $this->post($sid, $id);
        self::assertSame(['602 debit 100.00', '604 credit 100.00'], $this->journal($id));
    }

    private function issued(): array
    {
        $sid = $this->createSupplier('double_entry', stockEnabled: false);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET auto_post_invoices = 1, accounting_enabled = 1 WHERE id = ?')->execute([$sid]);
        $pdo->prepare(
            "INSERT INTO auto_posting_policy (supplier_id, operation_type, level, updated_by) VALUES (?, 'document.invoice', 'auto', ?)"
        )->execute([$sid, $this->userId]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($sid);
        $this->container->get(AccountingPeriodRepository::class)->create($sid, 2099, '2099-01-01', '2099-12-31');
        $id = $this->invoiceDraft($sid, $this->client($sid), 'invoice', ['varsymbol' => '641']);
        $pdo->prepare("UPDATE invoices SET status = 'paid', total_without_vat = 0, total_vat = 0, total_with_vat = 0 WHERE id = ?")->execute([$id]);
        return [$sid, $id];
    }

    private function saleItem(int $id, float $base, ?string $code = null): int
    {
        $item = $this->invoiceItem($id, null, null, '1.000', $base);
        $this->db->pdo()->prepare('UPDATE invoice_items SET revenue_account_code = ? WHERE id = ?')->execute([$code, $item]);
        return $item;
    }

    private function post(int $sid, int $id): void
    {
        self::assertNull($this->container->get(DocumentAutoPoster::class)->maybeAutoPost($sid, 'invoice', $id, $this->userId));
    }

    private function unposted(int $sid): array
    {
        return array_map('intval', array_column($this->container->get(ClosingRepository::class)->unpostedInvoices($sid, '2099-01-01', '2099-12-31'), 'id'));
    }

    private function journal(int $id): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT CONCAT(LEFT(a.account_code, 3), ' ', l.side, ' ', l.amount)
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE e.source_type = 'invoice' AND e.source_id = ?
              ORDER BY a.account_code"
        );
        $stmt->execute([$id]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }
}
