<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Import\InvoiceExtractionPrompt;
use MyInvoice\Service\Procurement\ProcurementException;
use MyInvoice\Service\Procurement\ProcurementMatching;
use MyInvoice\Service\Stock\PurchaseOrderReceiptService;
use MyInvoice\Service\Stock\PurchaseOrderService;
use MyInvoice\Service\Stock\PurchaseProcurementReview;
use MyInvoice\Service\Stock\StockException;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class ProcurementMatchingTest extends StockTestCase
{
    private int $sid;
    private int $vendor;
    private int $requester;
    private ProcurementMatching $match;
    private PurchaseInvoiceRepository $invoices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sid = $this->createSupplier();
        $this->vendor = $this->client($this->sid);
        $this->match = $this->container->get(ProcurementMatching::class);
        $this->invoices = $this->container->get(PurchaseInvoiceRepository::class);
        $this->requester = $this->approver();
        $flow = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        self::assertTrue($flow->save($this->sid, ['revision' => 0, 'managed' => true, 'procurement_review' => true]));
        $this->db->pdo()->prepare('INSERT INTO procurement_settings (supplier_id, enabled, short_approval, contracts_enabled, ai_enabled) VALUES (?,1,1,1,1)')
            ->execute([$this->sid]);
    }

    public function testTheReceiptTransitionConsumesEachValidAllocationOnlyOnce(): void
    {
        [, $line] = $this->source('ORDER-1', 'order', 100, 'quantity', '10.0000');
        [$invoiceA, $itemA] = $this->invoiceRow(60, '6');
        [$invoiceB, $itemB] = $this->invoiceRow(60, '6');
        $this->assign($invoiceA, [$this->part($itemA, $line, '60.00', '6.0000')]);
        $this->assign($invoiceB, [$this->part($itemB, $line, '60.00', '6.0000')]);
        self::assertNotNull($this->match->shortPlan($this->sid, $invoiceA));
        self::assertNotNull($this->match->shortPlan($this->sid, $invoiceB));
        self::assertTrue($this->invoices->setStatus($invoiceA, 'received', $this->sid));
        self::assertTrue($this->invoices->setStatus($invoiceA, 'received', $this->sid));
        self::assertNull($this->match->shortPlan($this->sid, $invoiceB));
        $preview = $this->match->preview($this->sid, $invoiceB);
        self::assertContains('over_amount', $preview['issues']);
        self::assertContains('over_quantity', $preview['issues']);
        self::assertSame('60.00', $preview['lines'][0]['parts'][0]['previous_net']);
        self::assertTrue($this->invoices->setStatus($invoiceB, 'received', $this->sid));
        self::assertNull($this->match->preview($this->sid, $invoiceB)['lines'][0]['parts'][0]['consumed_at']);
        [$invoiceC, $itemC] = $this->invoiceRow(40, '4');
        $this->assign($invoiceC, [$this->part($itemC, $line, '40.00', '4.0000')]);
        self::assertNotNull($this->match->shortPlan($this->sid, $invoiceC));
        self::assertTrue($this->invoices->setStatus($invoiceC, 'received', $this->sid));
        $query = $this->db->pdo()->prepare('SELECT COUNT(*), SUM(net_amount) FROM procurement_allocations WHERE supplier_id = ? AND line_id = ? AND consumed_at IS NOT NULL');
        $query->execute([$this->sid, $line]);
        self::assertSame([2, '100.00'], array_values($query->fetch(\PDO::FETCH_NUM)));
    }

    public function testSplitPreservesAmountsAndRequiresBothRequestersAndTheApprovedDimensions(): void
    {
        $dimensionA = $this->dimension('cost_center', 'stredisko', 'A');
        $dimensionB = $this->dimension('cost_center', 'stredisko', 'B');
        $projectA = $this->dimension('project', 'zakazka', 'A');
        $projectB = $this->dimension('project', 'zakazka', 'B');
        $other = $this->approver();
        [, $a] = $this->source('SERVICE-A', 'order', 60, dimensions: [$dimensionA, $projectA]);
        [, $b] = $this->source('SERVICE-B', 'contract', 40.01, dimensions: [$dimensionB, $projectB], requester: $other);
        [$invoice, $item] = $this->invoiceRow(100.01);
        $this->assign($invoice, [$this->part($item, $a, '60.00'), $this->part($item, $b, '40.01')]);
        $plan = $this->match->shortPlan($this->sid, $invoice);
        self::assertSame([$this->requester, $other], $plan['requester_ids'] ?? []);
        $parts = $this->match->preview($this->sid, $invoice)['lines'][0]['parts'];
        self::assertSame(['60.00', '40.01'], array_column($parts, 'net_amount'));
        self::assertSame(round(100.01 * (1 + (float) $this->vatRatePercent / 100), 2), round(array_sum(array_column($parts, 'gross_amount')), 2));
        $dims = $this->container->get(DimensionAssignmentRepository::class);
        $splits = $dims->documentSplits($this->sid, 'purchase_invoice', $invoice);
        self::assertCount(2, $splits[1]);
        foreach ($splits[1] as $values) self::assertSame([60.0, 40.01], array_map(static fn (float $share): float => round($share * 100.01, 2), array_values($values)));
        $dims->replaceDocumentSplits($this->sid, 'purchase_invoice', $invoice, []);
        self::assertNull($this->match->shortPlan($this->sid, $invoice));
        self::assertContains('dimension_changed', $this->match->preview($this->sid, $invoice)['issues']);
    }

    public function testLinkedStockOrderCannotBypassFlowEvenWithoutLegacyReview(): void
    {
        $sid = $this->sid;
        $flow = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        self::assertTrue($flow->save($sid,['revision'=>$flow->get($sid)['revision'],'managed'=>true,'procurement_review'=>false]));
        $orders = $this->container->get(PurchaseOrderService::class);
        $body = [
            'vendor_id'=>$this->vendor,'order_date'=>'2099-05-01','warehouse_id'=>$this->warehouse($sid),
            'currency_id'=>$this->currencyIdFor($sid),
            'lines'=>[['stock_item_id'=>$this->item($sid,'PO-LINK'),'description'=>'Materiál','qty_ordered'=>'10','unit_price'=>'25.55','unit'=>'ks','vat_rate_id'=>$this->vatRateId]],
        ];
        $id = (int)$orders->create($sid,$body,$this->requester)['id'];
        $docs = $this->container->get(\MyInvoice\Service\Procurement\ProcurementDocuments::class);
        $settings = $this->container->get(\MyInvoice\Service\Procurement\ProcurementSettings::class)->get($sid);
        $doc = $docs->fromStock($sid,$id,$this->requester,$settings);
        self::assertSame($doc,$docs->fromStock($sid,$id,$this->requester,$settings));
        self::assertSame($doc,$orders->detail($sid,$id)['procurement']['id']);
        $form = $docs->detail($sid,$doc);
        $form['lines'][0]['unit_price']=999;
        $docs->save($sid,$doc,$this->requester,$form,$settings);
        self::assertSame('255.50',$docs->detail($sid,$doc)['total_net']);
        foreach ([fn()=>$orders->send($sid,$id,$this->requester),fn()=>$orders->update($sid,$id,$body,$this->requester),fn()=>$orders->delete($sid,$id)] as $op) {
            try { $op(); self::fail('Nelze obejít schvalování.'); }
            catch (\MyInvoice\Service\Stock\StockException $e) { self::assertSame('procurement_linked',$e->errorCode); }
        }
        $docs->transition($sid,$doc,$this->requester,'cancel',['revision'=>2,'comment'=>'Chybná objednávka'],$settings);
        self::assertArrayNotHasKey('procurement',$orders->detail($sid,$id));
        self::assertTrue($orders->delete($sid,$id));
    }

    public function testStockOrderReferenceAndReceiptWorkAlongsideTheLegacyControl(): void
    {
        $item = $this->item($this->sid, 'MATERIAL-MATCH');
        $orders = $this->container->get(PurchaseOrderService::class);
        $order = $orders->create($this->sid, [
            'vendor_id' => $this->vendor, 'order_date' => '2099-05-01', 'warehouse_id' => $this->warehouse($this->sid),
            'currency_id' => $this->currencyIdFor($this->sid),
            'lines' => [['stock_item_id' => $item, 'description' => 'Syntetický materiál', 'qty_ordered' => '10', 'unit_price' => '10', 'unit' => 'ks', 'vat_rate_id' => $this->vatRateId]],
        ], $this->requester);
        $orderId = (int) $order['id'];
        $pending = $orders->approval($this->sid, $orderId, $this->requester, $order['approval']['version'], 'request', null);
        $orders->approval($this->sid, $orderId, $this->approver(), $pending['approval']['version'], 'approved', null);
        $order = $orders->send($this->sid, $orderId, $this->requester);
        $stockLine = (int) $order['lines'][0]['id'];
        [, $line] = $this->source('PROC-1', 'order', 100, 'quantity', '10.0000', stockItem: $item, stockOrder: $orderId, stockLine: $stockLine);
        [$invoice, $invoiceItem] = $this->invoiceRow(60, '6', $item);
        $this->assign($invoice, [], ['order' => $order['order_number']]);
        $preview = $this->match->preview($this->sid, $invoice, (string) $order['order_number']);
        self::assertSame(['status' => 'exact', 'line_ids' => [$line]], $preview['lines'][0]['suggestion']);
        $this->assign($invoice, [$this->part($invoiceItem, $line, '60.00', '6', false)]);
        self::assertSame($order['order_number'], $this->match->preview($this->sid, $invoice)['references']->order);
        self::assertContains('delivery_missing', $this->match->preview($this->sid, $invoice)['issues']);
        $legacy = $this->container->get(PurchaseProcurementReview::class);
        $review = $legacy->preview($this->sid, $invoice, $orderId);
        self::assertSame($stockLine, $review['lines'][0]['order_line_id']);
        self::assertTrue($review['lines'][0]['managed_allocation']);
        try {
            $legacy->link($this->sid, $invoice, $invoiceItem, null, false, $this->requester);
            self::fail('Původní kontrola přepsala schválenou vazbu.');
        } catch (StockException $error) {
            self::assertSame('procurement_invoice_locked', $error->errorCode);
        }
        $receiptService = $this->container->get(PurchaseOrderReceiptService::class);
        $receipt = $receiptService->createReceipt($this->sid, $orderId, [
            'doc_date' => '2099-05-15', 'lines' => [['purchase_order_line_id' => $stockLine, 'qty' => '6']],
        ], $this->requester);
        $this->documents->post($this->sid, $receipt['id'], $this->requester);
        self::assertNotNull($this->match->shortPlan($this->sid, $invoice));
    }

    public function testMatchingDescriptionsWithoutAReferenceAreSuggestionsOnly(): void
    {
        [, $a] = $this->source('ORDER-1', 'order', 100);
        [, $b] = $this->source('ORDER-2', 'order', 100);
        [$invoice, $item] = $this->invoiceRow(70);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET description='Testovací položka PF' WHERE id=?")->execute([$item]);
        $result = $this->match->preview($this->sid, $invoice);
        self::assertSame('similar', $result['lines'][0]['suggestion']['status']);
        self::assertEqualsCanonicalizing([$a,$b], $result['lines'][0]['suggestion']['line_ids']);
        self::assertFalse($result['short_eligible']);
        self::assertNull($this->match->shortPlan($this->sid, $invoice));
    }

    public function testSourceRevisionAndConcurrentEditsInvalidateStaleEvidence(): void
    {
        [$doc, $line] = $this->source('FIXED-3', 'contract', 100);
        [$invoice, $item] = $this->invoiceRow(50);
        $before = $this->match->preview($this->sid, $invoice)['version'];
        $this->assign($invoice, [$this->part($item, $line, '50.00')]);
        try {
            $this->match->assign($this->sid, $invoice, $this->requester, [], $before);
            self::fail('Starý koncept přepsal novější přiřazení.');
        } catch (ProcurementException $error) {
            self::assertSame('procurement_invoice_changed', $error->errorCode);
        }
        self::assertNotNull($this->match->shortPlan($this->sid, $invoice));
        $this->db->pdo()->prepare('UPDATE procurement_documents SET revision = 2 WHERE supplier_id = ? AND id = ?')->execute([$this->sid, $doc]);
        self::assertNull($this->match->shortPlan($this->sid, $invoice));
        self::assertContains('approval_evidence_missing', $this->match->preview($this->sid, $invoice)['issues']);
        self::assertContains('source_changed', $this->match->preview($this->sid, $invoice)['issues']);
    }

    public function testProcurementReferencesAreOptionalForTheExtractionProvidersAndPersistOnDraftEdits(): void
    {
        self::assertArrayNotHasKey('purchase_order_reference', InvoiceExtractionPrompt::invoiceJsonSchema()['properties']);
        self::assertContains('purchase_order_reference', InvoiceExtractionPrompt::invoiceJsonSchema(true)['required']);
        self::assertContains('purchase_contract_reference', InvoiceExtractionPrompt::invoiceJsonSchema(true)['required']);
        self::assertTrue(InvoiceExtractionPrompt::procurementEnabled($this->db, $this->sid));
        self::assertFalse(InvoiceExtractionPrompt::procurementEnabled($this->db, $this->sid, 'vendor'));
        [$invoice] = $this->invoiceRow(60);
        $this->assign($invoice, [], ['order' => 'OBJ-0008', 'contract' => 'S-01/21']);
        $this->invoices->updateDraft($invoice, [
            'vendor_id' => $this->vendor, 'vendor_invoice_number' => 'EDITED-' . uniqid(), 'document_kind' => 'invoice',
            'issue_date' => '2099-06-01', 'due_date' => '2099-06-15', 'received_at' => '2099-06-01',
            'currency_id' => $this->currencyIdFor($this->sid),
        ], $this->sid);
        self::assertEquals(['order' => 'OBJ-0008', 'contract' => 'S-01/21'], (array) $this->match->preview($this->sid, $invoice)['references']);
        $this->db->pdo()->prepare('UPDATE procurement_settings SET ai_enabled = 0 WHERE supplier_id = ?')->execute([$this->sid]);
        self::assertFalse(InvoiceExtractionPrompt::procurementEnabled($this->db, $this->sid));
    }

    private function approver(): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO users (email, password_hash, name, role_id, locale, is_active)
            SELECT ?, 'disabled', 'Testovací žadatel', id, 'cs', 1 FROM roles WHERE system_key = 'admin' LIMIT 1")
            ->execute([uniqid('procurement-', true) . '@example.invalid']);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$id, $this->sid]);
        $this->actors[] = $id;
        return $id;
    }

    private array $actors = [];

    protected function tearDown(): void
    {
        $pdo = isset($this->db) ? $this->db->pdo() : null;
        parent::tearDown();
        foreach ($this->actors as $id) $pdo?->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }

    private function invoiceRow(float $total, string $quantity = '1', ?int $stock = null): array
    {
        $invoice = $this->purchaseInvoice($this->sid, $this->vendor, ['status' => 'draft']);
        $item = $this->purchaseInvoiceItem($invoice, $stock, $quantity, $total / (float) $quantity);
        $vat = round($total * (float) $this->vatRatePercent / 100, 2);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET total_without_vat = ?, total_vat = ?, total_with_vat = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$total, $vat, $total + $vat, $this->sid, $invoice]);
        return [$invoice, $item];
    }

    private function source(string $number, string $kind, float $total, string $mode = 'amount', string $quantity = '1',
        array $dimensions = [], ?int $requester = null, ?int $stockItem = null, ?int $stockOrder = null, ?int $stockLine = null): array
    {
        $pdo = $this->db->pdo();
        $requester ??= $this->requester;
        $gross = round($total * (1 + (float) $this->vatRatePercent / 100), 2);
        $pdo->prepare("INSERT INTO procurement_documents (supplier_id, kind, number, title, vendor_id, requester_id, created_by,
                currency_id, exchange_rate, document_date, status, approved_at, total_net, total_gross, purchase_order_id)
              VALUES (?, ?, ?, 'Testovací nákup', ?, ?, ?, ?, 1, '2099-05-01', 'approved', NOW(), ?, ?, ?)")
            ->execute([$this->sid, $kind, $number, $this->vendor, $requester, $this->userId, $this->currencyIdFor($this->sid), $total, $gross, $stockOrder]);
        $document = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO procurement_lines (supplier_id, document_id, line_no, description, unit, quantity, unit_price,
                vat_rate, net_amount, gross_amount, requester_id, dimension_ids, mode, stock_item_id, purchase_order_line_id)
              VALUES (?, ?, 1, 'Testovací položka PF', 'ks', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$this->sid, $document, $quantity, $total / (float) $quantity, $this->vatRatePercent, $total, $gross, $requester,
                json_encode($dimensions, JSON_THROW_ON_ERROR), $mode, $stockItem, $stockLine]);
        $line = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO procurement_approval_runs (supplier_id, document_id, revision, round, status, requested_by, snapshot, plan, issues)
                VALUES (?, ?, 1, 1, 'approved', ?, '{}', '{}', '[]')")->execute([$this->sid, $document, $this->userId]);
        return [$document, $line];
    }

    private function dimension(string $kind, string $code, string $value): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT IGNORE INTO dimension_types (supplier_id, code, name, kind) VALUES (?, ?, ?, ?)')->execute([$this->sid, $code, $code, $kind]);
        $pdo->prepare('INSERT INTO dimension_values (supplier_id, type_id, code, name) SELECT supplier_id, id, ?, ? FROM dimension_types WHERE supplier_id = ? AND code = ?')
            ->execute([$value, $value, $this->sid, $code]);
        return (int) $pdo->lastInsertId();
    }

    private function assign(int $invoice, array $parts, ?array $references = null): void
    {
        $this->match->assign($this->sid, $invoice, $this->requester, $parts, $this->match->preview($this->sid, $invoice)['version'], $references);
    }

    private function part(int $item, int $line, string $amount, ?string $quantity = null, bool $received = true): array
    {
        return ['invoice_item_id' => $item, 'line_id' => $line, 'net_amount' => $amount, 'quantity' => $quantity, 'received' => $received];
    }
}
