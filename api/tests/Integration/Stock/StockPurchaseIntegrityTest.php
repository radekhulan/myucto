<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockPriceCreditService;
use MyInvoice\Service\Stock\StockReturnMatchingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;

final class StockPurchaseIntegrityTest extends StockTestCase
{
    use IsolatedSupplierTrait;

    public function testPieceAliasRecordsOriginalUnitWithoutHidingOtherConversions(): void
    {
        [$s, $wh, $card, $vendor, $posting] = $this->company('goods');
        $pdo = $this->db->pdo();
        $invoice = $this->purchaseInvoice($s, $vendor, ['issue_date' => '2099-01-08']);
        $item = $this->purchaseInvoiceItem($invoice, $card, '3', 100);
        $pdo->prepare("UPDATE purchase_invoice_items SET unit='Kus' WHERE id=?")->execute([$item]);
        $this->postPurchase($posting, $s, $invoice, '2099-01-08');
        $this->receivePurchase($s, $wh, $invoice, $item, '3');
        self::assertSame(['qtyT' => 3000, 'valueC' => 30000], $this->level($s, $wh, $card));
        $check = $pdo->prepare("SELECT invoice_unit,base_unit FROM stock_acquisition_invoice_rows WHERE supplier_id=? AND purchase_invoice_item_id=?");
        $check->execute([$s, $item]);
        self::assertSame(['Kus', 'ks'], $check->fetch(PDO::FETCH_NUM));
        $pdo->prepare('UPDATE stock_acquisition_invoice_rows SET unit_numerator=NULL,unit_denominator=NULL WHERE supplier_id=? AND purchase_invoice_item_id=?')
            ->execute([$s, $item]);
        $review = $this->container->get(\MyInvoice\Service\Stock\StockAcquisitionReview::class);
        self::assertSame([], $review->read($s, '2099-01-31', 'units', 1)['items']);
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($s, 2099);
        self::assertSame([], $this->container->get(StockAccountingReconciliation::class)->report($s, $period, '2099-01-31')['items']);
        $pdo->prepare("INSERT INTO stock_packaging_units (supplier_id, code, name) VALUES (?, 'Kus', 'Dvojbalení')")->execute([$s]);
        $this->container->get(\MyInvoice\Service\Stock\StockItemPackagingService::class)
            ->save($s, $card, ['units' => [['unit_code' => 'Kus', 'factor' => '2']]]);
        self::assertEquals(6, $review->read($s, '2099-01-31', 'units', 1)['items'][0]['current_quantity']);
    }

    /** Kontrola k datu v hospodářském roce 7/2098 - 6/2099 vidí i doklady z podzimu 2098. */
    public function testReviewStartsWithFiscalYear(): void
    {
        [$s, , $card, $vendor, $posting] = $this->company('goods');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE accounting_periods SET fiscal_year = 2098, starts_on = '2098-07-01', ends_on = '2099-06-30' WHERE supplier_id = ?")->execute([$s]);
        $pdo->prepare("UPDATE stock_accounting_methods SET starts_on = '2098-07-01' WHERE supplier_id = ?")->execute([$s]);
        $invoice = $this->purchaseInvoice($s, $vendor, ['issue_date' => '2098-10-08']);
        $item = $this->purchaseInvoiceItem($invoice, $card, '3', 100);
        $pdo->prepare("UPDATE purchase_invoice_items SET unit='Kus' WHERE id=?")->execute([$item]);
        $this->postPurchase($posting, $s, $invoice, '2098-10-08');
        $pdo->prepare("INSERT INTO stock_packaging_units (supplier_id, code, name) VALUES (?, 'Kus', 'Dvojbalení')")->execute([$s]);
        $this->container->get(\MyInvoice\Service\Stock\StockItemPackagingService::class)
            ->save($s, $card, ['units' => [['unit_code' => 'Kus', 'factor' => '2']]]);

        $review = $this->container->get(\MyInvoice\Service\Stock\StockAcquisitionReview::class);
        self::assertSame(['2098-10-08'], array_column($review->read($s, '2099-03-31', 'units', 1)['items'], 'on_date'));
        self::assertSame([], $review->read($s, '2099-07-31', 'units', 1)['items'], 'Další hospodářský rok začíná 1. 7. 2099.');
    }

    public function testLatePackagingOnPostedReceipt(): void
    {
        [$supplier, $warehouse, $card, $vendor, $posting] = $this->company('goods');
        $pdo = $this->db->pdo();
        $invoice = $this->purchaseInvoice($supplier, $vendor, ['issue_date'=>'2099-01-08']);
        $item = $this->purchaseInvoiceItem($invoice, $card, '1', 800);
        $pdo->prepare("UPDATE purchase_invoice_items SET unit='KT' WHERE id=?")->execute([$item]);
        try {
            $this->postPurchase($posting, $supplier, $invoice, '2099-01-08');
            self::fail('Před zaúčtováním chybí převod balení.');
        } catch (PostingException $e) {
            self::assertSame('stock_acquisition_conflict', $e->errorCode);
        }
        $pdo->prepare("UPDATE purchase_invoice_items SET unit='ks' WHERE id=?")->execute([$item]);
        $this->postPurchase($posting, $supplier, $invoice, '2099-01-08');
        $this->receivePurchase($supplier, $warehouse, $invoice, $item, '1');
        $pdo->prepare("UPDATE purchase_invoice_items SET unit='KT' WHERE id=?")->execute([$item]);
        $pdo->prepare("UPDATE stock_acquisition_invoice_rows SET invoice_unit = NULL, unit_numerator = NULL, unit_denominator = NULL WHERE supplier_id=? AND purchase_invoice_item_id=?")->execute([$supplier, $item]);
        $first = $this->level($supplier, $warehouse, $card);
        $stmt = $pdo->prepare("SELECT base_quantity,base_amount FROM stock_acquisition_invoice_rows WHERE supplier_id=? AND purchase_invoice_item_id=?");
        $stmt->execute([$supplier,$item]);
        $snapshot = $stmt->fetch(PDO::FETCH_ASSOC);
        $pdo->prepare("INSERT INTO stock_packaging_units (supplier_id, code, name) VALUES (?, 'KT', 'Karton')")->execute([$supplier]);
        $this->container->get(\MyInvoice\Service\Stock\StockItemPackagingService::class)->save($supplier, $card, ['units'=>[['unit_code'=>'KT','factor'=>'8']]]);
        $matches = $this->container->get(\MyInvoice\Service\Stock\StockPurchaseMatchingService::class);
        $available = $matches->detail($supplier, $invoice, '')['items'];
        $review = $this->container->get(\MyInvoice\Service\Stock\StockAcquisitionReview::class);
        $units = $review->read($supplier, '2099-01-31', 'units', 1)['items'];
        self::assertCount(1, $units);
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($supplier, 2099);
        $report = $this->container->get(StockAccountingReconciliation::class)->report($supplier, $period, '2099-01-31');
        self::assertSame([], $report['pending']);
        self::assertNotNull($report['review_fingerprint']);
        self::assertStringContainsString('MJ #', $report['items'][0]['document_no']);
        self::assertEquals(8, $units[0]['current_quantity']);
        self::assertSame('1.000', $snapshot['base_quantity']);
        self::assertSame([], $available);
        self::assertSame($first, $this->level($supplier, $warehouse, $card));
        $new = $this->purchaseInvoice($supplier, $vendor, ['issue_date'=>'2099-01-09']);
        $next = $this->purchaseInvoiceItem($new, $card, '1', 800);
        $pdo->prepare("UPDATE purchase_invoice_items SET unit='KT' WHERE id=?")->execute([$next]);
        $this->postPurchase($posting, $supplier, $new, '2099-01-09');
        self::assertSame('8.000', $matches->detail($supplier, $new)['items'][0]['remaining_qty']);
        $this->receivePurchase($supplier, $warehouse, $new, $next, '3');
        $this->receivePurchase($supplier, $warehouse, $new, $next, '5');
        self::assertSame(['qtyT'=>9000, 'valueC'=>160000], $this->level($supplier, $warehouse, $card));
        $this->expectException(StockException::class);
        $this->receivePurchase($supplier, $warehouse, $invoice, $item, '7');
    }

    public function testTwoVendorsForOneManualReceiptLine(): void
    {
        [$supplier, $warehouse, $card, $vendor, $posting] = $this->company('goods');
        $other = $this->client($supplier, 'Odlišný dodavatel');
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '10', 100, '2099-01-09');
        $matches = $this->container->get(\MyInvoice\Service\Stock\StockPurchaseMatchingService::class);
        foreach ([$vendor,$other] as $idx=>$partner) {
            $invoice = $this->purchaseInvoice($supplier, $partner, ['issue_date'=>'2099-01-10']);
            $item = $this->purchaseInvoiceItem($invoice, $card, '5', 100);
            $this->postPurchase($posting,$supplier,$invoice,'2099-01-10');
            $lineId = (int) $receipt['lines'][0]['id'];
            $key = '00000000-0000-4000-8000-01234567890'.$idx;
            try {
                $matches->create($supplier, $invoice, $item, $lineId, '5', false, $key, $this->userId);
                self::assertSame(0, $idx);
            } catch (StockException $e) {
                self::assertSame(1, $idx);
                self::assertSame('stock_match_vendor_conflict', $e->errorCode);
                $matches->create($supplier, $invoice, $item, $lineId, '5', false, $key, $this->userId, partnerEvidence: 'Doklad DL-2026, společný závoz');
                self::assertSame('Doklad DL-2026, společný závoz', $matches->detail($supplier, $invoice)['matches'][0]['partner_evidence']);
            }
        }
    }

    public function testZeroNetAcquisitionWithoutAnyLinkRequiresReview(): void
    {
        [$s,$wh,$card,$vendor,$posting] = $this->company('goods');
        $this->receiveStock($s,$wh,$card,'10',100,'2099-01-09');
        $other = $this->item($s,'JINA-KARTA','goods');
        $invoice = $this->purchaseInvoice($s,$vendor,['issue_date'=>'2099-01-10']);
        $this->purchaseInvoiceItem($invoice,$other,'10',100);
        $this->postPurchase($posting,$s,$invoice,'2099-01-10');
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $period = $periods->findByYear($s,2099);
        $report = $this->container->get(StockAccountingReconciliation::class)->report($s,$period,'2099-12-31');
        self::assertSame([], $report['pending']);
        self::assertNotNull($report['review_fingerprint']);
        $closing = $this->container->get(\MyInvoice\Service\Accounting\Closing\ClosingService::class);
        $meta = ['user_id'=>$this->userId,'posted_by'=>$this->userId];
        $id = (int)$period['id'];
        $closing->start($s,$id,(int)$period['row_version'],$meta);
        try {
            $closing->runStockValuation($s,$id,(int)$periods->findById($s,$id)['row_version'],$meta);
            self::fail('Vyrovnané nesouvisející pořízení musí vyžadovat zdůvodnění.');
        } catch (\MyInvoice\Service\Accounting\Closing\ClosingException $e) {
            self::assertSame('stock_review_required',$e->errorCode);
        }
    }

    public function testRematchBeforeReversalTakesEffect(): void
    {
        [$s,$wh,$card,$vendor,$posting] = $this->company('goods');
        $receipt = $this->receiveStock($s,$wh,$card,'10',100,'2099-01-09');
        $invoice = $this->purchaseInvoice($s,$vendor,['issue_date'=>'2099-01-10']);
        $item = $this->purchaseInvoiceItem($invoice,$card,'5',100);
        $this->postPurchase($posting,$s,$invoice,'2099-01-10');
        $matches = $this->container->get(\MyInvoice\Service\Stock\StockPurchaseMatchingService::class);
        $line = (int)$receipt['lines'][0]['id'];
        $first = $matches->create($s,$invoice,$item,$line,'5',false,'10000000-0000-4000-8000-012345678900',$this->userId);
        $matches->unlink($s,$invoice,(int)$first['id'],$this->userId,'2099-02-05');
        try {
            $this->receivePurchase($s, $wh, $invoice, $item, '5');
            self::fail('Příjemka před účinností storna nesmí projít.');
        } catch (StockException $e) {
            self::assertSame('stock_acquisition_conflict', $e->errorCode);
        }
        $matches->create($s,$invoice,$item,$line,'5',false,'20000000-0000-4000-8000-012345678900',$this->userId);
        $q = $this->db->pdo()->prepare("SELECT quantity,match_date,reversed_on FROM stock_purchase_matches WHERE supplier_id=? AND stock_document_line_id=? AND match_date<='2099-01-31' AND (reversed_on IS NULL OR reversed_on>'2099-01-31')");
        $q->execute([$s,$line]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $src = $this->container->get(\MyInvoice\Service\Stock\StockAcquisitionSources::class);
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($s,2099);
        foreach (['2099-01-31','2099-02-28'] as $day) {
            $r=$this->container->get(StockAccountingReconciliation::class)->report($s,$period,$day);
            self::assertEquals(-500, $r['pending']['131']);
            self::assertSame(['5.000'],array_column($src->page($s,$day,1,25)['items'],'available_quantity'));
        }
        self::assertCount(1, $rows);
    }

    public static function returnPricing(): iterable
    {
        yield 'zboží, VAP' => ['goods', false];
        yield 'materiál, FIFO' => ['material', true];
        yield 'dvě příjemky, FIFO' => ['goods', true, true];
        yield 'dvě příjemky, VAP' => ['material', false, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('returnPricing')]
    public function testDiscountAfterMatchedSupplierReturn(string $type, bool $fifo, bool $split = false): void
    {
        [$s, $wh, $card, $vendor, $posting, $matching] = $this->company($type);
        $pdo = $this->db->pdo();
        if ($fifo) {
            $pdo->prepare("UPDATE supplier SET stock_fifo_accounting_from='2099-01-01' WHERE id=?")->execute([$s]);
        }
        $purchase = $this->purchaseInvoice($s, $vendor, ['issue_date' => '2099-01-08']);
        $line = $this->purchaseInvoiceItem($purchase, $card, '10', 100);
        $this->postPurchase($posting, $s, $purchase, '2099-01-08');
        foreach ($split ? ['3', '7'] : ['10'] as $quantity) {
            $this->receivePurchase($s, $wh, $purchase, $line, $quantity);
        }
        $issue = function (string $purpose, string $quantity, string $date) use ($s, $wh, $card): int {
            $draft = $this->documents->create($s, ['doc_type' => 'issue', 'warehouse_id' => $wh, 'doc_date' => $date,
                'description' => $purpose, 'accounting_purpose' => $purpose, 'lines' => [['stock_item_id' => $card, 'qty' => $quantity]]], $this->userId);
            $result = $this->documents->post($s, (int) $draft['id'], $this->userId);
            return (int) $result['lines'][0]['id'];
        };
        $makeCredit = function (string $date, string $qty, int $price) use ($s, $vendor, $purchase, $card, $posting, $pdo): array {
            $credit = $this->purchaseInvoice($s, $vendor, ['issue_date' => $date]);
            $pdo->prepare("UPDATE purchase_invoices SET document_kind='credit_note', parent_purchase_invoice_id=? WHERE id=?")
                ->execute([$purchase, $credit]);
            $item = $this->purchaseInvoiceItem($credit, $card, $qty, $price);
            $this->postPurchase($posting, $s, $credit, $date);
            return [$credit, $item];
        };
        $returned = $issue('supplier_return', '2', '2099-01-14');
        [$physical, $item] = $makeCredit('2099-01-15', '-2', 100);
        $match = $matching->preview($s, $physical, $item, $returned, '2', '2099-01-15');
        $matching->create($s, $physical, $item, $returned, '2', '2099-01-15', $match['preview_hash'], 'return-match', $this->userId);
        $issue($type === 'goods' ? 'sale' : 'consumption', '3', '2099-01-16');
        [$credit, $creditLine] = $makeCredit('2099-01-20', '-8', 10);
        $prices = $this->container->get(StockPriceCreditService::class);
        $sources = $prices->detail($s, $credit)['sources'];
        $input = ['credit_item_id' => $creditLine, 'known_on' => '2099-01-20', 'entry_date' => '2099-01-21',
            'reason' => 'Sleva na zbytek po vratce', 'parts' => array_map(static fn ($row) => [
                'purchase_id' => $purchase, 'line_id' => (int) $row['id'],
            ], $sources)];
        $preview = $prices->settle($s, $credit, $input, $this->userId, false);
        $parts = $preview['parts'];
        self::assertSame(-50.0, array_sum(array_column($parts, 'stock')));
        self::assertSame(-30.0, array_sum(array_column($parts, 'expense')));
        self::assertSame($split ? ($fifo ? ['100.00', '700.00'] : ['240.00', '560.00']) : ['800.00'],
            array_column($parts, 'eligible_basis'));
        foreach ($parts as $part) {
            self::assertNotContains('supplier_return', array_column($part['breakdown'], 'purpose'));
        }
        $input += ['request_id' => 'return-discount', 'preview_hash' => $preview['preview_hash']];
        $prices->settle($s, $credit, $input, $this->userId, true);
        $prices->settle($s, $credit, $input, $this->userId, true);
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($s, 2099);
        $report = $this->container->get(StockAccountingReconciliation::class)->report($s, $period, '2099-01-21');
        self::assertSame([], $report['pending']);
        self::assertTrue($report['ok']);
        self::assertSame(['qtyT' => 5000, 'valueC' => 45000], $this->level($s, $wh, $card));
        [$extra, $extraLine] = $makeCredit('2099-01-22', '-1', 721);
        try {
            $prices->settle($s, $extra, ['entry_date' => '2099-01-22', 'credit_item_id' => $extraLine] + $input, $this->userId, false);
            self::fail('Předchozí slevu a vrácené kusy nelze dobropisovat znovu.');
        } catch (StockException $e) {
            self::assertSame('stock_match_ineligible', $e->errorCode);
        }
        $prices->reverse($s, $credit, 'return-discount', '2099-01-23', $this->userId);
        self::assertSame(['qtyT' => 5000, 'valueC' => 50000], $this->level($s, $wh, $card));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('valuationMethods')]
    public function testTwoSupplierReturnsWithDifferentRatesBetweenDiscounts(bool $fifo): void
    {
        [$supplier, $warehouse, $card, $vendor, $posting, $matching] = $this->company('goods');
        $pdo = $this->db->pdo();
        if ($fifo) {
            $pdo->prepare("UPDATE supplier SET stock_fifo_accounting_from = '2099-01-01' WHERE id = ?")->execute([$supplier]);
        }
        $pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
            VALUES (?, 'EUR', 'Euro', 'EUR', 'Euro', 'Euro', 2, 1, 0)")->execute([$supplier]);
        $currency = (int) $pdo->lastInsertId();
        $purchase = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => '2099-01-08']);
        $rate = $pdo->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = ? WHERE id = ?');
        $rate->execute([$currency, 25, $purchase]);
        $purchaseItem = $this->purchaseInvoiceItem($purchase, $card, '10', 4);
        $this->postPurchase($posting, $supplier, $purchase, '2099-01-08');
        $receipt = $this->receivePurchase($supplier, $warehouse, $purchase, $purchaseItem, '10');
        $receiptLine = (int) $receipt['lines'][0]['id'];
        self::assertSame('1000.00', $receipt['lines'][0]['value_total']);

        $credit = function (string $date, string $quantity, float $price, int $exchangeRate) use ($supplier, $vendor, $purchase, $card, $posting, $pdo, $rate, $currency): array {
            $id = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => $date]);
            $pdo->prepare("UPDATE purchase_invoices SET document_kind = 'credit_note', parent_purchase_invoice_id = ? WHERE id = ?")
                ->execute([$purchase, $id]);
            $rate->execute([$currency, $exchangeRate, $id]);
            $item = $this->purchaseInvoiceItem($id, $card, $quantity, $price);
            $this->postPurchase($posting, $supplier, $id, $date);
            return [$id, $item];
        };
        $prices = $this->container->get(StockPriceCreditService::class);
        $discount = function (string $date, int $creditId, int $item, string $basis, string $amount) use ($prices, $supplier, $purchase, $receiptLine): void {
            $input = ['credit_item_id' => $item, 'known_on' => $date, 'entry_date' => $date,
                'reason' => 'Sleva podle přijatého dobropisu', 'parts' => [['purchase_id' => $purchase, 'line_id' => $receiptLine]]];
            $preview = $prices->settle($supplier, $creditId, $input, $this->userId, false);
            self::assertSame($amount, $preview['total']);
            self::assertSame($basis, $preview['parts'][0]['eligible_basis']);
            self::assertSame('-' . $amount, $preview['parts'][0]['stock']);
            self::assertSame('0.00', $preview['parts'][0]['expense']);
            $prices->settle($supplier, $creditId, $input + ['request_id' => 'discount-' . $date, 'preview_hash' => $preview['preview_hash']], $this->userId, true);
        };

        [$creditId, $creditItem] = $credit('2099-01-13', '-1', 4, 25);
        $discount('2099-01-13', $creditId, $creditItem, '1000.00', '100.00');
        foreach ([['2099-01-14', '2', 26, '180.00', '208.00', '-28.00'], ['2099-01-15', '1', 22, '90.00', '88.00', '2.00']] as [$date, $quantity, $exchangeRate, $stock, $creditValue, $difference]) {
            $draft = $this->documents->create($supplier, ['doc_type' => 'issue', 'warehouse_id' => $warehouse, 'doc_date' => $date,
                'description' => 'Vratka dodavateli', 'accounting_purpose' => 'supplier_return', 'lines' => [['stock_item_id' => $card, 'qty' => $quantity]]], $this->userId);
            $return = $this->documents->post($supplier, (int) $draft['id'], $this->userId);
            self::assertSame($stock, $return['lines'][0]['value_total']);
            $line = (int) $return['lines'][0]['id'];
            [$creditId, $creditItem] = $credit($date, '-' . $quantity, 4, $exchangeRate);
            $preview = $matching->preview($supplier, $creditId, $creditItem, $line, $quantity, $date);
            self::assertSame([$stock, $creditValue, $difference], [$preview['stock_amount'], $preview['credit_amount'], $preview['difference']]);
            $matched = $matching->create($supplier, $creditId, $creditItem, $line, $quantity, $date,
                $preview['preview_hash'], 'return-' . $date, $this->userId);
            self::assertNotNull($matched['journal_entry_id']);
            self::assertSame([], $matching->detail($supplier, $creditId, $return['doc_number'])['returns']);
        }
        self::assertSame(['qtyT' => 7000, 'valueC' => 63000], $this->level($supplier, $warehouse, $card));
        [$creditId, $creditItem] = $credit('2099-01-16', '-1', 2.8, 25);
        $discount('2099-01-16', $creditId, $creditItem, '630.00', '70.00');
        self::assertSame(['qtyT' => 7000, 'valueC' => 56000], $this->level($supplier, $warehouse, $card));
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($supplier, 2099);
        $report = $this->container->get(StockAccountingReconciliation::class)->report($supplier, $period, '2099-01-16');
        self::assertSame([], $report['pending']);
        self::assertSame([], $report['items']);
        self::assertTrue($report['ok']);
    }

    public static function valuationMethods(): iterable
    {
        yield 'vážený průměr' => [false];
        yield 'FIFO' => [true];
    }

    public function testPriceOnlyCredit(): void
    {
        [$s,$wh,$card,$vendor,$posting,$matches] = $this->company('goods');
        $purchase = $this->purchaseInvoice($s,$vendor,['issue_date'=>'2099-01-08']);
        $line = $this->purchaseInvoiceItem($purchase,$card,'10',100);
        $this->postPurchase($posting,$s,$purchase,'2099-01-08');
        $this->receivePurchase($s,$wh,$purchase,$line,'10');
        $draft = $this->documents->create($s,['doc_type'=>'issue','warehouse_id'=>$wh,'doc_date'=>'2099-01-19',
            'description'=>'Prodej','accounting_purpose'=>'sale','lines'=>[['stock_item_id'=>$card,'qty'=>'4']]],$this->userId);
        $this->documents->post($s,(int)$draft['id'],$this->userId);
        $credit = $this->purchaseInvoice($s,$vendor,['issue_date'=>'2099-01-20']);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET document_kind='credit_note', parent_purchase_invoice_id=? WHERE id=?")->execute([$purchase,$credit]);
        $creditLine = $this->purchaseInvoiceItem($credit,$card,'-10',10);

        $this->postPurchase($posting,$s,$credit,'2099-01-20');
        $prices = $this->container->get(StockPriceCreditService::class);
        $detail = $prices->detail($s, $credit);
        self::assertCount(1, $detail['sources']);
        $input = ['credit_item_id'=>$creditLine, 'known_on'=>'2099-01-20', 'entry_date'=>'2099-01-21',
            'reason'=>'Snížení ceny celé dodávky', 'parts'=>[['purchase_id'=>$purchase, 'line_id'=>(int)$detail['sources'][0]['id']]]];
        $preview = $prices->settle($s, $credit, $input, $this->userId, false);
        self::assertSame('-60.00', $preview['parts'][0]['stock']);
        self::assertSame('-40.00', $preview['parts'][0]['expense']);
        $input += ['request_id'=>'rebate-01234', 'preview_hash'=>$preview['preview_hash']];
        $prices->settle($s, $credit, $input, $this->userId, true);
        $prices->settle($s, $credit, $input, $this->userId, true);
        self::assertSame([], $matches->detail($s, $credit, '')['items']);
        self::assertCount(1, $prices->detail($s, $credit)['history']);
        $review = $this->container->get(\MyInvoice\Service\Stock\StockAcquisitionReview::class);
        try {
            $review->read($s, '2099-01-31', 'tax', 1);
            self::fail('Daňová záložka vyžaduje zapnutý přepínač.');
        } catch (StockException $e) {
            self::assertSame('stock_tax_unavailable', $e->errorCode);
        }
        $this->db->pdo()->prepare('UPDATE supplier SET stock_a_tax=1 WHERE id=?')->execute([$s]);
        self::assertSame([], $review->read($s, '2099-01-31', 'tax', 1)['items']);
        $adjustment = $review->read($s, '2099-01-31', 'cost', 1)['items'][0];
        self::assertSame('traced', $review->read($s, '2099-01-31', 'cost', 1, (int) $adjustment['id'])['state']);
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($s,2099);
        $report = $this->container->get(StockAccountingReconciliation::class)->report($s,$period,'2099-01-31');
        self::assertSame([], $report['pending']);
        self::assertNull($report['review_fingerprint']);
        self::assertTrue($report['ok']);
        self::assertSame(['qtyT'=>6000,'valueC'=>54000],$this->level($s,$wh,$card));
        try {
            $posting->reverseDocument($s, 'purchase_invoice', $credit);
            self::fail('Dobropis musí zůstat chráněný.');
        } catch (PostingException $e) {
            self::assertSame('stock_return_match_managed', $e->errorCode);
        }
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM stock_dated_cost_breakdown WHERE supplier_id = ? AND adjustment_id = ?')
                ->execute([$s, $adjustment['id']]);
            $old = $review->read($s, '2099-01-31', 'cost', 1, (int) $adjustment['id']);
            self::assertSame('estimate', $old['state']);
            self::assertSame('-60.00', $old['actual']);
            self::assertSame('-60.00', $old['expected']);
            self::assertSame('0.00', $old['difference']);
        } finally {
            $pdo->rollBack();
        }
        $prices->reverse($s, $credit, 'rebate-01234', '2099-01-22', $this->userId);
        self::assertSame(['qtyT'=>6000,'valueC'=>60000],$this->level($s,$wh,$card));
        self::assertCount(1, $matches->detail($s, $credit, '')['items']);
    }

    public function testSplitDiscountIsAtomicAndReversible(): void
    {
        [$s, $wh, $card, $vendor, $posting] = $this->company('goods');
        $purchase = $this->purchaseInvoice($s, $vendor, ['issue_date' => '2099-01-08']);
        $line = $this->purchaseInvoiceItem($purchase, $card, '10', 100);
        $this->postPurchase($posting, $s, $purchase, '2099-01-08');
        $this->receivePurchase($s, $wh, $purchase, $line, '3');
        $this->receivePurchase($s, $wh, $purchase, $line, '7');
        $credit = $this->purchaseInvoice($s, $vendor, ['issue_date' => '2099-01-20']);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET document_kind='credit_note' WHERE id=?")->execute([$credit]);
        $creditLine = $this->purchaseInvoiceItem($credit, $card, '-10', 10);
        $this->postPurchase($posting, $s, $credit, '2099-01-20');
        $prices = $this->container->get(StockPriceCreditService::class);
        $sources = $prices->detail($s, $credit, [$purchase])['sources'];
        self::assertCount(2, $sources);
        $input = ['credit_item_id' => $creditLine, 'known_on' => '2099-01-20', 'entry_date' => '2099-01-21',
            'reason' => 'Množstevní sleva za leden', 'purchase_ids' => [$purchase],
            'parts' => array_map(static fn ($row) => ['purchase_id' => $purchase, 'line_id' => (int) $row['id']], $sources)];
        $preview = $prices->settle($s, $credit, $input, $this->userId, false);
        self::assertSame(['30.00', '70.00'], array_column($preview['parts'], 'amount'));
        $input += ['request_id' => 'rebate-split', 'preview_hash' => $preview['preview_hash']];
        $manual = $input;
        $manual['parts'][0]['amount'] = '20.00';
        foreach (['70.00' => 'invalid_document', '80.00' => 'stock_return_preview_changed'] as $amount => $code) {
            $manual['parts'][1]['amount'] = $amount;
            try {
                $prices->settle($s, $credit, $manual, $this->userId, true);
                self::fail('Nesouhlasí částka nebo původní náhled.');
            } catch (StockException $e) {
                self::assertSame($code, $e->errorCode);
            }
            self::assertSame([], $prices->detail($s, $credit)['history']);
        }
        $prices->settle($s, $credit, $input, $this->userId, true);
        try {
            $prices->settle($s, $credit, $manual, $this->userId, true);
            self::fail('Změna rozdělení pod stejným klíčem.');
        } catch (StockException $e) {
            self::assertSame('stock_return_preview_changed', $e->errorCode);
        }
        self::assertSame(['qtyT' => 10000, 'valueC' => 90000], $this->level($s, $wh, $card));
        $prices->reverse($s, $credit, 'rebate-split', '2099-01-22', $this->userId);
        self::assertSame(['qtyT' => 10000, 'valueC' => 100000], $this->level($s, $wh, $card));
        $manual['entry_date'] = '2099-01-22';
        $manual['request_id'] = 'rebate-split-new';
        $manual['preview_hash'] = $prices->settle($s, $credit, $manual, $this->userId, false)['preview_hash'];
        $prices->settle($s, $credit, $manual, $this->userId, true);
        self::assertSame(['qtyT' => 10000, 'valueC' => 90000], $this->level($s, $wh, $card));
    }

    public function testConsolidatedDiscountUsesOnlyTheShareOfEachInvoiceForVat(): void
    {
        [$s, $wh, $card, $vendor, $posting] = $this->company('goods');
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET stock_a_tax=1 WHERE id=?')->execute([$s]);
        $purchases = $parts = $sources = [];
        foreach ([40, 60] as $i => $share) {
            $purchase = $this->purchaseInvoice($s, $vendor, ['issue_date' => '2099-01-08']);
            $purchases[] = $purchase;
            $line = $this->purchaseInvoiceItem($purchase, $card, '10', 100);
            $pdo->prepare("UPDATE purchase_invoices SET tax_date=issue_date,vat_deduction='full' WHERE id=?")->execute([$purchase]);
            $pdo->prepare("UPDATE purchase_invoice_items SET vat_classification_code='40' WHERE id=?")->execute([$line]);
            $this->postPurchase($posting, $s, $purchase, '2099-01-08');
            $receipt = $this->receivePurchase($s, $wh, $purchase, $line, '10');
            $parts[] = ['line_id' => (int) $receipt['lines'][0]['id'], 'purchase_id' => $purchase, 'amount' => (string) $share];
            $sources[] = ['purchase_invoice_item_id' => $line, 'stock_qty' => (string) ($i + 1), 'evidence_ref' => 'Rozpis ' . $i];
        }
        $credit = $this->purchaseInvoice($s, $vendor, ['issue_date' => '2099-01-20']);
        $pdo->prepare("UPDATE purchase_invoices SET document_kind='credit_note',tax_date=issue_date,vat_deduction='full' WHERE id=?")->execute([$credit]);
        $creditLine = $this->purchaseInvoiceItem($credit, $card, '-10', 10);
        $pdo->prepare("UPDATE purchase_invoice_items SET vat_classification_code='40' WHERE id=?")->execute([$creditLine]);
        $this->postPurchase($posting, $s, $credit, '2099-01-20');
        $prices = $this->container->get(StockPriceCreditService::class);
        $input = ['credit_item_id' => $creditLine, 'known_on' => '2098-12-30', 'entry_date' => '2099-01-21',
            'reason' => 'Společná sleva na dvě dodávky', 'purchase_ids' => $purchases, 'parts' => $parts];
        $preview = $prices->settle($s, $credit, $input, $this->userId, false);
        $input += ['request_id' => 'joint-01234', 'preview_hash' => $preview['preview_hash']];
        try {
            $prices->settle($s, $credit, $input, $this->userId, true);
            self::fail('Při odlišném měsíci je třeba ověřit období opravy.');
        } catch (StockException $e) {
            self::assertSame('invalid_document', $e->errorCode);
        }
        $prices->settle($s, $credit, $input + ['vat_reviewed' => true], $this->userId, true);
        $draft = $this->documents->create($s, ['doc_type' => 'issue', 'warehouse_id' => $wh, 'doc_date' => '2099-02-01',
            'description' => 'Manko', 'accounting_purpose' => 'shortage', 'lines' => [['stock_item_id' => $card, 'qty' => '3']]], $this->userId);
        $issue = $this->documents->post($s, (int) $draft['id'], $this->userId);
        $preview = $this->container->get(\MyInvoice\Service\Stock\Tax\StockTaxAssessmentService::class)
            ->previewVat($s, (int) $issue['id'], ['vat_treatment' => 'section77', 'vat_on' => '2099-02-01', 'vat_sources' => $sources]);
        self::assertSame('59.64', $preview['vat_amount']);
        self::assertSame(['20.16', '39.48'], array_column($preview['sources'], 'claimed_vat'));
    }

    private function company(string $type): array
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $this->setVatPayerAt($pdo, $supplier, '1900-01-01', true);
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', stock_a_settlements = 1 WHERE id = ?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2099-01-01', 'A')")->execute([$supplier]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
        return [$supplier, $this->warehouse($supplier), $this->item($supplier, 'VRATKA', $type), $this->client($supplier),
            $this->container->get(PostingService::class), $this->container->get(StockReturnMatchingService::class)];
    }

    private function postPurchase(PostingService $posting, int $supplier, int $invoice, string $date): void
    {
        $this->db->pdo()->prepare('UPDATE purchase_invoices p JOIN (SELECT purchase_invoice_id,
            SUM(total_without_vat) AS base, SUM(total_vat) AS vat, SUM(total_with_vat) AS total
            FROM purchase_invoice_items WHERE purchase_invoice_id = ? GROUP BY purchase_invoice_id) i ON i.purchase_invoice_id = p.id
            SET p.total_without_vat = i.base, p.total_vat = i.vat, p.total_with_vat = i.total WHERE p.supplier_id = ?')->execute([$invoice, $supplier]);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice),
            ['entry_date' => $date, 'posted_by' => $this->userId]);
    }

    private function receivePurchase(int $supplier, int $warehouse, int $purchase, int $purchaseItem, string $quantity): array
    {
        $receipt = $this->receipts->createReceipt($supplier, $purchase, ['warehouse_id' => $warehouse, 'doc_date' => '2099-01-12',
            'lines' => [['purchase_invoice_item_id' => $purchaseItem, 'quantity' => $quantity]]], $this->userId);
        return $this->documents->post($supplier, (int) $receipt['id'], $this->userId);
    }
}
