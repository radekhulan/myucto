<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Expense;

use MyInvoice\Action\Accounting\ExpenseClassificationRuleAction;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Accounting\Expense\SupplierPostingHistory;
use MyInvoice\Service\Automation\AutomationRecommendationService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class SupplierPostingHistoryTest extends BankPostingTestCase
{
    public function testVendorHistorySuggestsPredominantPostedAccount(): void
    {
        $vendor = $this->client('__TEST Historie dodavatele');
        foreach (['518', '518', '518', '518', '501'] as $i => $account) {
            $this->postPredpis('purchase_invoice', $this->purchaseInvoice('__TEST-HIST-' . $i, $vendor, 121.0), $account, '321', 121.0);
        }
        $cancelled = $this->purchaseInvoice('__TEST-HIST-CANCEL', $vendor, 121.0);
        $this->postPredpis('purchase_invoice', $cancelled, '501', '321', 121.0);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET status="cancelled" WHERE id=?')->execute([$cancelled]);

        $lookup = $this->container->get(SupplierPostingHistory::class)->lookup($this->supplierId, $vendor);

        self::assertSame(5, $lookup['documents']);
        self::assertNotNull($lookup['decision']);
        self::assertStringStartsWith('518', $lookup['decision']['account_code']);
        self::assertSame(4, $lookup['decision']['hits']);
        self::assertSame(5, $lookup['decision']['total']);
    }

    public function testMixedHistoryGivesNoSuggestionAndUnpostedDocumentsDoNotCount(): void
    {
        $vendor = $this->client('__TEST Smíšený dodavatel');
        foreach (['518', '518', '518', '501', '501'] as $i => $account) {
            $this->postPredpis('purchase_invoice', $this->purchaseInvoice('__TEST-MIX-' . $i, $vendor, 121.0), $account, '321', 121.0);
        }
        $this->purchaseInvoice('__TEST-MIX-UNPOSTED', $vendor, 121.0);

        $lookup = $this->container->get(SupplierPostingHistory::class)->lookup($this->supplierId, $vendor);

        self::assertNull($lookup['decision']);
        self::assertSame(5, $lookup['documents']);
    }

    public function testExpenseSuggestionsEndpointOffersVendorHistoryForUnpostedDocument(): void
    {
        $vendor = $this->client('__TEST Jako minule');
        for ($i = 0; $i < 3; $i++) {
            $this->postPredpis('purchase_invoice', $this->purchaseInvoice('__TEST-LAST-' . $i, $vendor, 121.0), '518', '321', 121.0);
        }
        $open = $this->purchaseInvoice('__TEST-LAST-OPEN', $vendor, 121.0);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/purchase-invoices/' . $open . '/expense-suggestions')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId);
        $response = $this->container->get(ExpenseClassificationRuleAction::class)->suggestions($request, new Response(), ['id' => $open]);
        $body = json_decode((string) $response->getBody(), true);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringStartsWith('518', (string) ($body['vendor_history']['account_code'] ?? ''));
        self::assertSame(3, $body['vendor_history']['hits']);
        self::assertSame(3, $body['vendor_history']['total']);
        self::assertNotSame('', (string) $body['default_account_code']);
    }

    public function testMixedVendorIsDecidedByTheSameItem(): void
    {
        $vendor = $this->client('__TEST Zboží i služby');
        foreach ([['501', 'Synth papír 5 ks'], ['518', 'Synth servis 01/2099'], ['501', 'Synth papír 7 ks'], ['518', 'Synth servis 02/2099']] as $i => [$account, $text]) {
            $this->postPredpis('purchase_invoice', $this->withItem($this->purchaseInvoice('__TEST-ITEM-' . $i, $vendor, 121.0), $text), $account, '321', 121.0);
        }
        $history = $this->container->get(SupplierPostingHistory::class);
        self::assertNull($history->lookup($this->supplierId, $vendor)['decision']);

        $service = $history->forInvoice($this->supplierId, $this->withItem($this->purchaseInvoice('__TEST-ITEM-S', $vendor, 121.0), 'Synth servis 03/2099'));
        $goods = $history->forInvoice($this->supplierId, $this->withItem($this->purchaseInvoice('__TEST-ITEM-G', $vendor, 121.0), 'Synth papír 9 ks'));
        $unknown = $history->forInvoice($this->supplierId, $this->withItem($this->purchaseInvoice('__TEST-ITEM-U', $vendor, 121.0), 'Synth doprava'));

        self::assertStringStartsWith('518', (string) ($service['account_code'] ?? ''));
        self::assertStringStartsWith('501', (string) ($goods['account_code'] ?? ''));
        self::assertSame('item', $service['basis'] ?? null);
        self::assertNull($unknown);
    }

    public function testNewVendorFollowsTheSameItemOfOtherVendorsOnlyWhenRepeated(): void
    {
        $history = $this->container->get(SupplierPostingHistory::class);
        $open = $this->withItem($this->purchaseInvoice('__TEST-NEW-OPEN', $this->client('__TEST Nový'), 121.0), 'Synth jedinečný hosting');
        foreach ([1, 2, 3] as $i) {
            self::assertNull($history->forInvoice($this->supplierId, $open));
            $this->postPredpis('purchase_invoice', $this->withItem(
                $this->purchaseInvoice('__TEST-NEW-' . $i, $this->client('__TEST Jiný ' . $i), 121.0), 'Synth jedinečný hosting',
            ), '518', '321', 121.0);
        }

        $found = $history->forInvoice($this->supplierId, $open);
        self::assertStringStartsWith('518', (string) ($found['account_code'] ?? ''));
        self::assertSame('other_vendor', $found['basis'] ?? null);
    }

    private function withItem(int $invoiceId, string $text): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM purchase_invoice_items WHERE purchase_invoice_id = ?')->execute([$invoiceId]);
        $pdo->prepare('INSERT INTO purchase_invoice_items (purchase_invoice_id, description, quantity, unit_price_without_vat, vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat)
            VALUES (?, ?, 1, 100, (SELECT MIN(id) FROM vat_rates), 21, 100, 21, 121)')->execute([$invoiceId, $text]);
        return $invoiceId;
    }

    public function testRecommendationUsesVendorHistoryInsteadOfPeriodText(): void
    {
        $vendor = $this->client('__TEST Nájem kanceláře');
        foreach (['za 6/2099', 'za 7/2099', '(1.10. - 15.10.2099)'] as $i => $period) {
            $purchase = $this->purchaseWithItem('__TEST-REC-HIST-' . $i, $vendor, 'Nájemné kanceláře ' . $period);
            $this->postPredpis('purchase_invoice', $purchase, '518', '321', 121.0);
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET status="booked",booked_at=NOW() WHERE id=?')->execute([$purchase]);
        }

        $items = array_values(array_filter(
            $this->container->get(AutomationRecommendationService::class)->snapshotForSupplier($this->supplierId)['items'],
            static fn (array $item): bool => $item['type'] === 'classify_purchase' && $item['vendor_id'] === $vendor,
        ));

        self::assertCount(1, $items);
        self::assertSame('vendor_history', $items[0]['source']);
        self::assertSame('vendor_posting_history', $items[0]['reason']);
        self::assertSame(3, $items[0]['occurrence_count']);
        self::assertSame(3, $items[0]['history_hits']);
        self::assertSame(1.0, $items[0]['confidence']);
        self::assertNull($items[0]['rule_payload']['description_contains']);
        self::assertStringStartsWith('518', (string) $items[0]['rule_payload']['target_account_code']);
        self::assertSame('service', $items[0]['rule_payload']['expense_kind']);
    }

    public function testCatalogFallbackSkipsDescriptionWithPeriod(): void
    {
        $vendor = $this->client('__TEST Papírnictví');
        foreach (['__TEST-REC-PER-1', '__TEST-REC-PER-2'] as $number) {
            $purchase = $this->purchaseWithItem($number, $vendor, 'Kancelářský papír A4 za 6/2099');
            $this->postPredpis('purchase_invoice', $purchase, '501', '321', 121.0);
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET status="booked",booked_at=NOW() WHERE id=?')->execute([$purchase]);
        }

        $items = array_filter(
            $this->container->get(AutomationRecommendationService::class)->snapshotForSupplier($this->supplierId)['items'],
            static fn (array $item): bool => $item['type'] === 'classify_purchase' && $item['vendor_id'] === $vendor,
        );

        self::assertSame([], array_values($items));
    }

    private function purchaseWithItem(string $number, int $vendorId, string $description): int
    {
        $purchaseId = $this->purchaseInvoice($number, $vendorId, 121.0);
        $vatRateId = (int) $this->db->pdo()->query('SELECT id FROM vat_rates WHERE rate_percent=21 ORDER BY id LIMIT 1')->fetchColumn();
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id,description,quantity,unit,unit_price_without_vat,vat_rate_id,vat_rate_snapshot,
                 total_without_vat,total_vat,total_with_vat,order_index,vat_classification_code)
             VALUES (?, ?, 1, "ks", 100, ?, 21, 100, 21, 121, 0, "40")'
        )->execute([$purchaseId, $description, $vatRateId]);
        return $purchaseId;
    }
}
