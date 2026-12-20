<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Invoice\PurchaseInvoiceCalculator;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockReceiptService;

final class StockDirectConsumptionTest extends StockTestCase
{
    public function testApprovedMaterialGoesTo501AndCannotBeReceived(): void
    {
        $supplier = $this->createSupplier('double_entry');
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET stock_method='A',stock_a_consumption=1 WHERE id=?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id,starts_on,method) VALUES (?,'2099-01-01','A')")->execute([$supplier]);
        $material = $this->item($supplier, 'CO-MAT', 'material');
        $goods = $this->item($supplier, 'CO-GOODS');
        $warehouse = $this->warehouse($supplier);
        $pdo->prepare("INSERT INTO stock_direct_consumption_rules
            (supplier_id,stock_item_id,starts_on,ends_on,policy_ref,reason,approved_by)
            VALUES (?,?,'2099-01-01','2099-01-31','SM-1','Kancelářský materiál',?)")->execute([$supplier,$material,$this->userId]);
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date'=>'2099-01-12']);
        $repo = $this->container->get(PurchaseInvoiceRepository::class);
        $repo->replaceItems($invoice, [
            ['description'=>'Materiál', 'stock_item_id'=>$material, 'stock_direct_consumption'=>true, 'quantity'=>1, 'unit'=>'ks', 'unit_price_without_vat'=>100, 'vat_rate_id'=>$this->vatRateId],
            ['description'=>'Zboží', 'stock_item_id'=>$goods, 'quantity'=>1, 'unit'=>'ks', 'unit_price_without_vat'=>200, 'vat_rate_id'=>$this->vatRateId],
        ]);
        $this->container->get(PurchaseInvoiceCalculator::class)->recompute($invoice);
        [$direct, $storedGoods] = $repo->itemsFor($invoice);
        self::assertTrue($direct['stock_direct_consumption']);
        $protected = (new \MyInvoice\Service\Migration\MoneyS3\DocumentRefresh($this->db))->touched($supplier, false, [$invoice]);
        self::assertArrayHasKey($invoice, $protected);
        $posting = $this->container->get(PostingService::class);
        $saldo = null;
        $acquisition = [];
        $lines = $posting->buildFromPurchaseInvoice($supplier, $invoice, [], $saldo, $acquisition);
        self::assertContains('501', array_column($lines, 'account_code'));
        self::assertContains('131', array_column($lines, 'account_code'));
        self::assertArrayNotHasKey($direct['id'], $acquisition);
        self::assertArrayHasKey($storedGoods['id'], $acquisition);
        $receipts = $this->container->get(StockReceiptService::class);
        $changeStatus = $pdo->prepare('UPDATE purchase_invoices SET status=? WHERE supplier_id=? AND id=?');
        foreach (['draft', 'cancelled'] as $status) {
            $changeStatus->execute([$status, $supplier, $invoice]);
            $empty = $receipts->proposeForPurchaseInvoice($supplier, $invoice);
            self::assertFalse($empty['has_lines_to_receive']);
            self::assertSame([], $empty['lines']);
        }
        $changeStatus->execute(['received', $supplier, $invoice]);
        $proposal = $receipts->proposeForPurchaseInvoice($supplier, $invoice);
        self::assertSame([$storedGoods['id']], array_column($proposal['lines'], 'purchase_invoice_item_id'));
        try {
            $this->documents->create($supplier, ['doc_type'=>'receipt','doc_date'=>'2099-01-12','warehouse_id'=>$warehouse,'purchase_invoice_id'=>$invoice,'description'=>'Pokus o příjem přímé spotřeby',
                'lines'=>[['stock_item_id'=>$material,'qty'=>'1','unit_cost'=>'100','purchase_invoice_item_id'=>$direct['id']]]], $this->userId);
            self::fail('Položka přímé spotřeby nesmí vstoupit do příjemky.');
        } catch (StockException $error) {
            self::assertSame('stock_direct_consumption_receipt', $error->errorCode);
        }
        try {
            $posting->buildFromPurchaseInvoice($supplier, $invoice, ['entry_date'=>'2099-02-01']);
            self::fail('Pravidlo je mimo účinnost.');
        } catch (PostingException $error) {
            self::assertSame('stock_direct_consumption_unavailable', $error->errorCode);
        }
    }
}
