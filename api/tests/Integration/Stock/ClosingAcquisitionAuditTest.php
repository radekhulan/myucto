<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\LedgerInvariantService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Stock\StockAccountingMethodSettings;
use MyInvoice\Service\Stock\StockAcquisitionCases;
use MyInvoice\Service\Stock\StockException;
use PHPUnit\Framework\Attributes\DataProvider;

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
        $closing->start($supplier, $period, $version(), $meta);
        try {
            $closing->runStockValuation($supplier, $period, $version(), $meta);
            self::fail('Vzájemně vyrovnané nesouvisející položky nelze zavřít bez doloženého posouzení.');
        } catch (ClosingException $error) {
            self::assertSame('stock_review_required', $error->errorCode);
        }
        $closing->abort($supplier, $period, $version(), $meta);

        $cases = $this->container->get(StockAcquisitionCases::class);
        foreach (['transit' => $invoiceItem, 'unbilled' => (int) $receipt['lines'][0]['id']] as $kind => $id) {
            $draft = $cases->createDraft($supplier, $kind, $id, '2098-12-31', null, 'Přepravní a dodací list', null, null, $this->userId);
            self::assertSame('4000.00', $draft['amount']);
            self::assertSame('confirmed', $cases->confirm($supplier, (int) $draft['id'], null, $this->userId)['status']);
        }
        $closing->start($supplier, $period, $version(), $meta);
        self::assertSame('A', $closing->runStockValuation($supplier, $period, $version(), $meta)['method']);
    }

    public static function accounts(): array
    {
        return [
            'zboží' => ['goods', '131', '139', '132'],
            'materiál' => ['material', '111', '119', '112'],
            'zboží s analytikou' => ['goods', '131', '139.100', '132'],
            'materiál s analytikou' => ['material', '111', '119.100', '112'],
        ];
    }

    #[DataProvider('accounts')]
    public function testDocumentedTransitIsCarriedAndReleasedInNewPeriod(string $type, string $acquisition, string $transit, string $inventory): void
    {
        [$supplier, $period, $warehouse, $card] = $this->company($type, false);
        $pdo = $this->db->pdo();
        if (str_contains($transit, '.')) {
            $this->transitAnalytic($supplier, $transit);
        }
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2098-12-15']);
        $invoiceItem = $this->purchaseInvoiceItem($invoice, $card, '10', 100);
        $pdo->prepare('UPDATE purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
            SET p.total_without_vat = i.total_without_vat, p.total_vat = i.total_vat, p.total_with_vat = i.total_with_vat WHERE p.id = ?')
            ->execute([$invoice]);
        $meta = ['user_id' => $this->userId, 'posted_by' => $this->userId];
        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice),
            ['entry_date' => '2098-12-15'] + $meta);
        $receive = fn (string $date, string $quantity): array => $this->documents->post($supplier, $this->receipts->createReceipt(
            $supplier, $invoice, ['warehouse_id' => $warehouse, 'doc_date' => $date,
                'lines' => [['purchase_invoice_item_id' => $invoiceItem, 'quantity' => $quantity]]], $this->userId,
        )['id'], $this->userId);
        $receive('2098-12-20', '4');

        $closing = $this->container->get(ClosingService::class);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $version = static fn (): int => (int) $periods->findById($supplier, $period)['row_version'];
        $check = $closing->state($supplier, $period);
        self::assertFalse($check['can_start']);
        self::assertEquals([$acquisition => 600], $check['stock_acquisition_precheck']['pending']);
        self::assertFalse($check['stock_acquisition_precheck']['settlements_enabled']);

        $settings = $this->container->get(StockAccountingMethodSettings::class);
        $setting = $settings->state($supplier);
        $features = array_replace($setting['features'], ['settlements' => true]);
        $settings->configure($supplier, '2098-01-01', 'A', $setting['revision'], $this->userId, $features);
        self::assertTrue($closing->state($supplier, $period)['stock_acquisition_precheck']['settlements_enabled']);

        $cases = $this->container->get(StockAcquisitionCases::class);
        $draft = $cases->createDraft($supplier, 'transit', $invoiceItem, '2098-12-31', null,
            'Přepravní doklad 100, dodáno 4 z 10 kusů.', null, null, $this->userId);
        $caseId = (int) $draft['id'];
        self::assertSame('6.000', $draft['quantity']);
        self::assertSame('600.00', $draft['amount']);
        self::assertFalse($closing->state($supplier, $period)['can_start']);
        $cases->confirm($supplier, $caseId, null, $this->userId);
        $pdo->prepare('UPDATE chart_of_accounts SET is_clearing=1 WHERE supplier_id=? AND LEFT(account_code, 3)=LEFT(?, 3)')->execute([$supplier, $transit]);
        $warnings = fn () => array_column((new ClosingRepository($this->db))->clearingAccountsWithBalance($supplier, '2098-12-31'), 'account_code');
        self::assertNotContains($transit, $warnings());
        self::assertNotContains(substr($transit, 0, 3), $warnings());
        $amount = $pdo->prepare("UPDATE stock_acquisition_events SET amount=? WHERE supplier_id=? AND case_id=? AND kind='opening'");
        $amount->execute(['599.99', $supplier, $caseId]);
        self::assertContains($transit, $warnings());
        $amount->execute(['600.00', $supplier, $caseId]);
        self::assertTrue($closing->state($supplier, $period)['can_start']);
        $closing->start($supplier, $period, $version(), $meta);
        $stock = $closing->runStockValuation($supplier, $period, $version(), $meta);
        self::assertSame([], $stock['entry_ids']);
        self::assertEquals(400, $stock['rows'][$type]['book']);
        $items = [];
        foreach ($closing->inventoryPreview($supplier, $period)['rows'] as $row) {
            $items[$row['account_id']] = ['counted_balance' => (float) $row['book_balance'], 'resolution' => 'resolved', 'note' => null];
        }
        $closing->saveInventory($supplier, $period, $version(), ['complete' => true], $items, $meta);
        $closing->runPrecheck($supplier, $period, $version(), $meta);
        $closing->confirmStep($supplier, $period, 'depreciation', 'skipped', null, $version(), $meta);
        $closing->runFxRevaluation($supplier, $period, [], $version(), $meta);
        foreach (['estimates', 'deferrals', 'provisions', 'income_tax'] as $step) {
            $closing->confirmStep($supplier, $period, $step, 'skipped', null, $version(), $meta);
        }
        $closing->closeBooks($supplier, $period, $version(), $meta);
        $opening = $closing->openNext($supplier, $period, $version(), $meta);
        self::assertNull($opening['stock_release_entry_id']);

        $next = $periods->findByYear($supplier, 2099);
        $balances = fn (string $date): array => array_column((new ClosingRepository($this->db))
            ->bsBalances($supplier, (int) $next['id'], $date), 'bal', 'account_code');
        $carried = $balances('2099-01-01');
        self::assertEquals(600, $carried[$transit]);
        self::assertEquals(400, $carried[$inventory]);
        self::assertEquals(0, $carried[$acquisition] ?? 0);

        $receipt = $receive('2099-01-12', '6');
        $cases->release($supplier, $caseId, 'receipt', (int) $receipt['lines'][0]['id'], '2099-01-12', $this->userId);
        $settled = $balances('2099-01-12');
        self::assertEquals(1000, $settled[$inventory]);
        self::assertEquals(0, $settled[$transit] ?? 0);
        self::assertEquals(0, $settled[$acquisition] ?? 0);
        $review = $this->container->get(StockAccountingReconciliation::class)->report($supplier, $next, '2099-01-12');
        self::assertTrue($review['ok']);
        self::assertSame([], $review['items']);
        $violations = function () use ($supplier, $transit): array {
            $checks = array_column((new LedgerInvariantService($this->db))->checkAll(), null, 'code');
            return array_filter($checks['I20']['violations'], static fn (string $message) =>
                str_contains($message, "firma {$supplier}, rok 2098, zúčtovací účet {$transit} "));
        };
        self::assertCount(0, $violations());
        $amount->execute(['599.99', $supplier, $caseId]);
        self::assertCount(1, $violations());
    }

    /** Doložená analytika nesmí zakrýt nedoložený zůstatek jiné analytiky ani se s ním vyrušit. */
    #[DataProvider('undocumentedTransit')]
    public function testUndocumentedTransitOnAnotherAnalyticStaysReported(array $entries, array $expected): void
    {
        [$supplier, , , $card] = $this->company();
        $pdo = $this->db->pdo();
        $this->transitAnalytic($supplier, '139.100');
        $pdo->prepare("UPDATE chart_of_accounts SET is_clearing=1 WHERE supplier_id=? AND account_code='139'")->execute([$supplier]);
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2098-12-15']);
        $invoiceItem = $this->purchaseInvoiceItem($invoice, $card, '10', 100);
        $pdo->prepare('UPDATE purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
            SET p.total_without_vat = i.total_without_vat, p.total_vat = i.total_vat, p.total_with_vat = i.total_with_vat WHERE p.id = ?')
            ->execute([$invoice]);
        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice),
            ['entry_date' => '2098-12-15', 'posted_by' => $this->userId]);
        $cases = $this->container->get(StockAcquisitionCases::class);
        $draft = $cases->createDraft($supplier, 'transit', $invoiceItem, '2098-12-31', null, 'Přepravní doklad 100.', null, null, $this->userId);
        $cases->confirm($supplier, (int) $draft['id'], null, $this->userId);
        $warnings = fn (): array => array_column((new ClosingRepository($this->db))->clearingAccountsWithBalance($supplier, '2098-12-31'), 'bal', 'account_code');
        self::assertSame([], $warnings());

        $this->transitAnalytic($supplier, '139.200');
        foreach ($entries as $code => $amount) {
            $posting->postDocument($supplier, 'manual', null, [
                ['account_code' => (string) $code, 'side' => $amount > 0 ? 'debit' : 'credit', 'amount' => abs($amount)],
                ['account_code' => '548', 'side' => $amount > 0 ? 'credit' : 'debit', 'amount' => abs($amount)],
            ], ['entry_date' => '2098-12-31', 'posted_by' => $this->userId]);
        }
        self::assertSame($expected, $warnings());
    }

    /** @return iterable<string, array{array<string,float>, array<string,float>}> */
    public static function undocumentedTransit(): iterable
    {
        yield 'zůstatek na jiné analytice' => [['139.200' => 50.0], ['139.200' => 50.0]];
        yield 'protizůstatek ruší celou syntetiku' => [['139.200' => -1000.0], ['139.200' => -1000.0]];
        yield 'rozdíly obou analytik se vyruší' => [['139.100' => 100.0, '139.200' => -100.0], ['139.100' => 1100.0, '139.200' => -100.0]];
    }

    private function transitAnalytic(int $supplier, string $code): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active)
             SELECT supplier_id, ?, 'Na cestě', account_type, normal_side, 0, id, 1 FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?"
        )->execute([$code, $supplier, substr($code, 0, 3)]);
    }

    private function company(string $type = 'goods', bool $settlements = true): array
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', stock_a_settlements = ? WHERE id = ?")
            ->execute([(int) $settlements, $supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2098-01-01', 'A')")
            ->execute([$supplier]);
        $period = $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2098, '2098-01-01', '2098-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, '2098-01-01');
        return [$supplier, $period, $this->warehouse($supplier), $this->item($supplier, 'CLOSING-UNBILLED', $type)];
    }
}
