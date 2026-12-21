<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Stock\StockAcquisitionCases;
use MyInvoice\Service\Stock\StockException;

final class ClosingAcquisitionAuditTest extends StockTestCase
{
    public function testUnbilledReceiptBlocksStartAndExistingClosingPreservesDraft(): void
    {
        [$supplier, $period, $warehouse, $card] = $this->company();
        $pdo = $this->db->pdo();
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '10', 100, '2098-12-20');
        $closing = $this->container->get(ClosingService::class);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $version = static fn (): int => (int) $periods->findById($supplier, $period)['row_version'];
        $meta = ['user_id' => $this->userId, 'posted_by' => $this->userId];

        try {
            $closing->start($supplier, $period, $version(), $meta);
            self::fail('Nevypořádané pořízení musí uzávěrku zastavit před změnou stavu.');
        } catch (ClosingException $error) {
            self::assertSame('stock_acquisition_precheck', $error->errorCode);
            self::assertEquals([131 => -1000], $error->details['pending']);
            self::assertSame('open', $periods->findById($supplier, $period)['status']);
        }

        self::assertEquals([131 => -1000], $closing->state($supplier, $period)['stock_acquisition_precheck']['pending']);
        $pdo->prepare("UPDATE accounting_periods SET status = 'closing' WHERE supplier_id = ? AND id = ?")->execute([$supplier, $period]);
        $cases = $this->container->get(StockAcquisitionCases::class);
        $draft = $cases->createDraft($supplier, 'unbilled', (int) $receipt['lines'][0]['id'], '2098-12-31', null,
            'Převzaté a dodavatelem nevyfakturované zboží podle příjemky.', null, null, $this->userId);
        $id = (int) $draft['id'];
        self::assertSame('1000.00', $draft['amount']);
        self::assertEquals(['id' => $period, 'status' => 'closing', 'locked' => false], $cases->detail($supplier, $id, '2098-12-31')['decision_period']);
        self::assertTrue($closing->state($supplier, $period)['can_abort']);
        try {
            $cases->confirm($supplier, $id, null, $this->userId);
            self::fail('Zaúčtování konceptu je ve stavu closing zamčené.');
        } catch (StockException $error) {
            self::assertSame('period_not_open', $error->errorCode);
        }
        $closing->abort($supplier, $period, $version(), $meta);
        self::assertSame('draft', $cases->detail($supplier, $id, '2098-12-31')['case']['status']);
        self::assertSame('confirmed', $cases->confirm($supplier, $id, null, $this->userId)['status']);
        self::assertSame('confirmed', $cases->confirm($supplier, $id, null, $this->userId)['status']);
        self::assertCount(1, $cases->detail($supplier, $id, '2098-12-31')['events']);
        $closing->start($supplier, $period, $version(), $meta);
        self::assertSame('A', $closing->runStockValuation($supplier, $period, $version(), $meta)['method']);
    }

    public function testAcquisitionPrecheckKeepsUnrelatedZeroNetItemsAndBlocksTransitBalance(): void
    {
        [$supplier, $period, $warehouse, $card] = $this->company();
        $pdo = $this->db->pdo();
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2098-12-15']);
        $invoiceItem = $this->purchaseInvoiceItem($invoice, $card, '40', 100);
        $pdo->prepare('UPDATE purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
            SET p.total_without_vat = i.total_without_vat, p.total_vat = i.total_vat, p.total_with_vat = i.total_with_vat WHERE p.id = ?')
            ->execute([$invoice]);
        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice), [
            'entry_date' => '2098-12-15', 'posted_by' => $this->userId,
        ]);
        $closing = $this->container->get(ClosingService::class);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $version = static fn (): int => (int) $periods->findById($supplier, $period)['row_version'];
        $meta = ['user_id' => $this->userId, 'posted_by' => $this->userId];
        try {
            $closing->start($supplier, $period, $version(), $meta);
            self::fail('Nevypořádané zásoby na cestě musí zahájení zastavit.');
        } catch (ClosingException $error) {
            self::assertSame('stock_acquisition_precheck', $error->errorCode);
            self::assertEquals([131 => 4000], $error->details['pending']);
        }

        $other = $this->item($supplier, 'CLOSING-OFFSET');
        $receipt = $this->receiveStock($supplier, $warehouse, $other, '40', 100, '2098-12-20');
        $check = $closing->state($supplier, $period)['stock_acquisition_precheck'];
        self::assertSame([], $check['pending']);
        self::assertTrue($check['review_required']);
        $control = $this->container->get(StockAccountingReconciliation::class);
        $open = $control->report($supplier, $periods->findById($supplier, $period), '2098-12-31');
        self::assertSame([4000.0, -4000.0], array_map('floatval', array_column($open['items'], 'balance')));

        $cases = $this->container->get(StockAcquisitionCases::class);
        foreach (['transit' => $invoiceItem, 'unbilled' => (int) $receipt['lines'][0]['id']] as $kind => $id) {
            $draft = $cases->createDraft($supplier, $kind, $id, '2098-12-31', null, 'Přepravní a dodací list', null, null, $this->userId);
            self::assertSame('4000.00', $draft['amount']);
            self::assertSame('confirmed', $cases->confirm($supplier, (int) $draft['id'], null, $this->userId)['status']);
        }
        $closing->start($supplier, $period, $version(), $meta);
        self::assertSame('A', $closing->runStockValuation($supplier, $period, $version(), $meta)['method']);
    }

    private function company(): array
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', stock_a_settlements = 1 WHERE id = ?")
            ->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2098-01-01', 'A')")
            ->execute([$supplier]);
        $period = $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2098, '2098-01-01', '2098-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, '2098-01-01');
        return [$supplier, $period, $this->warehouse($supplier), $this->item($supplier, 'CLOSING-UNBILLED')];
    }
}
