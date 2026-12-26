<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\CancelInvoiceAction;
use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\IssueInvoiceAction;
use MyInvoice\Action\Invoice\MarkPaidAction;
use MyInvoice\Action\Invoice\UnmarkPaidAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\ManualPostingQueueService;
use MyInvoice\Service\Accounting\UnbookedDocumentsCounter;
use MyInvoice\Service\Export\IsdocExporter;
use MyInvoice\Service\Invoice\AutoIssueAndSendService;
use MyInvoice\Service\Mail\InvoiceEmailVarsBuilder;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Stock\SalesOrderException;
use MyInvoice\Service\Stock\SalesOrderInvoiceService;
use MyInvoice\Service\Stock\SalesOrderService;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Nulová faktura: zboží 12 000 Kč a záporný řádek −12 000 Kč.
 */
#[Group('integration')]
final class ZeroInvoiceTest extends StockTestCase
{
    protected function tearDown(): void
    {
        foreach ($this->supplierIds as $sid) {
            $this->db->pdo()->prepare('DELETE FROM invoice_counters WHERE supplier_id = ?')->execute([$sid]);
            $this->db->pdo()->prepare('DELETE FROM sales_orders WHERE supplier_id = ?')->execute([$sid]);
        }
        parent::tearDown();
    }

    public function testZeroInvoiceRequiresExplicitConfirmationBeforeIssuing(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $id = $this->zeroDraft($sid);
        foreach ([[], ['confirm_zero_invoice' => false], ['confirm_zero_invoice' => 'true']] as $body) {
            $res = $this->request(IssueInvoiceAction::class, 'POST', $sid, ['id' => (string) $id], $body);
            self::assertSame(409, $res['status']);
            self::assertSame('zero_invoice_confirmation_required', $res['body']['error']['code'] ?? null);
            self::assertSame('draft', $this->row($id)['status']);
        }
    }

    public function testZeroInvoiceIsPaidOnIssueWithoutPaymentRecord(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $id = $this->zeroDraft($sid);

        $res = $this->call(IssueInvoiceAction::class, $sid, $id);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        $row = $this->row($id);
        self::assertSame('paid', $row['status']);
        self::assertSame('2099-06-10', $row['paid_at']);
        self::assertSame(0.0, (float) $row['amount_to_pay']);
        self::assertSame(0, $this->rowsFor('invoice_payments', $id), 'Nic nebylo zaplaceno, platba se neeviduje.');
        self::assertSame('zero_amount', $this->paidTrigger($id));
        $repo = $this->container->get(InvoiceRepository::class);
        $listed = $repo->listGroupedByMonth(['supplier_id' => $sid])['data'][0]['invoices'][0];
        foreach ([$repo->find($id), $listed] as $document) {
            self::assertTrue($document['is_zero_invoice']);
            self::assertTrue($document['nothing_to_pay']);
            self::assertTrue($document['nothing_to_post']);
        }
    }

    public function testCashZeroInvoiceCreatesNoCashDocument(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $this->db->pdo()->prepare(
            "INSERT INTO cash_registers (supplier_id, name) VALUES (?, 'Pokladna')"
        )->execute([$sid]);
        $registerId = (int) $this->db->pdo()->lastInsertId();
        $id = $this->zeroDraft($sid, ['payment_method' => 'cash', 'cash_register_id' => $registerId]);

        $res = $this->call(IssueInvoiceAction::class, $sid, $id);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame('paid', $this->row($id)['status']);
        self::assertNotSame('failed', $res['body']['_cash_settlement']['status'] ?? null);
        self::assertSame(0, $this->rowsFor('cash_documents', $id));
    }

    public function testStockIsIssuedForFreeGoods(): void
    {
        $sid = $this->createSupplier();
        $whId = $this->warehouse($sid);
        $itemId = $this->item($sid, 'ZERO-GIFT');
        $this->receiveStock($sid, $whId, $itemId, '10.000', 100.0);
        $res = $this->create($sid, [0], [], ['stock_item_id' => $itemId, 'warehouse_id' => $whId, 'quantity' => 2]);
        self::assertSame(201, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        $id = (int) $res['body']['id'];

        $res = $this->call(IssueInvoiceAction::class, $sid, $id);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame(8000, $this->level($sid, $whId, $itemId)['qtyT']);
        self::assertSame('paid', $this->row($id)['status']);
    }

    public function testCancelledZeroInvoiceReturnsGoodsToStock(): void
    {
        $sid = $this->createSupplier();
        $whId = $this->warehouse($sid);
        $itemId = $this->item($sid, 'ZERO-CANCEL');
        $this->receiveStock($sid, $whId, $itemId, '10.000', 100.0);
        $id = (int) $this->create($sid, [0], [], ['stock_item_id' => $itemId, 'warehouse_id' => $whId])['body']['id'];
        self::assertSame(200, $this->call(IssueInvoiceAction::class, $sid, $id)['status']);
        self::assertSame(9000, $this->level($sid, $whId, $itemId)['qtyT']);

        $res = $this->call(CancelInvoiceAction::class, $sid, $id, ['mode' => 'internal', 'reason' => 'Omyl']);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame('cancelled', $this->row($id)['status']);
        self::assertSame(10000, $this->level($sid, $whId, $itemId)['qtyT']);
    }

    /** Objednávka srazená odečtem na nulu smí vzniknout jen tam, kde půjde vystavit i její faktura. */
    public function testSalesOrderReducedToZeroCanBeInvoiced(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);

        $this->assertOrderRejected($sid, -15000);
        $orders = $this->container->get(SalesOrderService::class);
        $orderId = (int) $orders->create($sid, $this->order($sid, -12000), $this->userId)['id'];
        $orders->confirm($sid, $orderId, 'zero-confirm-' . $orderId . '-0123456789');
        $draft = $this->container->get(SalesOrderInvoiceService::class)
            ->createDraft($sid, $orderId, $this->userId, 'zero-invoice-' . $orderId . '-0123456789');

        $res = $this->call(IssueInvoiceAction::class, $sid, (int) $draft['id']);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame('paid', $this->row((int) $draft['id'])['status']);
    }

    public function testCorrectionOfIssuedInvoiceKeepsPaidStateHonest(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $id = $this->zeroDraft($sid);
        self::assertSame(200, $this->call(IssueInvoiceAction::class, $sid, $id)['status']);

        $res = $this->edit($sid, $id, [12000, -2000]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        $row = $this->row($id);
        self::assertSame('issued', $row['status'], 'Po opravě je co platit, faktura nesmí zůstat uhrazená.');
        self::assertNull($row['paid_at']);
        self::assertSame(12100.0, (float) $row['amount_to_pay']);

        $rejected = $this->edit($sid, $id, [12000, -12000], ['confirm_zero_invoice' => false]);
        self::assertSame(409, $rejected['status']);
        self::assertSame(12100.0, (float) $this->row($id)['amount_to_pay']);
        $res = $this->edit($sid, $id, [12000, -12000]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame('paid', $this->row($id)['status']);
        self::assertSame('2099-06-10', $this->row($id)['paid_at']);
    }

    public function testCorrectionToZeroKeepsRecordedPaymentUntouched(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $res = $this->create($sid, [1000]);
        $id = (int) $res['body']['id'];
        self::assertSame(200, $this->call(IssueInvoiceAction::class, $sid, $id)['status']);
        $this->container->get(\MyInvoice\Service\Invoice\InvoicePaymentService::class)
            ->recordPayment($id, 200.0, '2099-06-11', ['source' => 'manual']);

        self::assertSame(200, $this->edit($sid, $id, [1000, -1000])['status']);

        self::assertSame('issued', $this->row($id)['status'], 'Přijatou platbu je potřeba vrátit, doklad není vyřízený.');
        self::assertSame(200.0, (float) $this->row($id)['paid_total']);
    }

    public function testUnmarkedZeroInvoiceCanBeMarkedPaidAgain(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $id = $this->zeroDraft($sid);
        self::assertSame(200, $this->call(IssueInvoiceAction::class, $sid, $id)['status']);
        self::assertSame(200, $this->call(UnmarkPaidAction::class, $sid, $id)['status']);
        self::assertSame('issued', $this->row($id)['status']);

        $res = $this->call(MarkPaidAction::class, $sid, $id, ['paid_at' => '2099-06-10']);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame('paid', $this->row($id)['status']);
        self::assertSame(0, $this->rowsFor('invoice_payments', $id));
    }

    public function testAutomaticIssueMarksZeroInvoicePaid(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $id = $this->zeroDraft($sid);
        $this->db->pdo()->prepare('UPDATE clients SET main_email = "" WHERE supplier_id = ?')->execute([$sid]);

        try {
            $this->container->get(AutoIssueAndSendService::class)->run($id, $this->userId, '127.0.0.1', 'test');
            self::fail('Bez schválení se nulová faktura vystavit nesmí.');
        } catch (\DomainException) {
            self::assertSame('draft', $this->row($id)['status']);
        }

        $this->db->pdo()->prepare("UPDATE invoices SET approval_status='approved' WHERE id=?")->execute([$id]);
        $this->container->get(AutoIssueAndSendService::class)->run($id, $this->userId, '127.0.0.1', 'test');
        self::assertSame('paid', $this->row($id)['status']);
        self::assertSame('2099-06-10', $this->row($id)['paid_at']);
    }

    public function testOutputsSayNothingIsDueInsteadOfPaid(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $id = $this->zeroDraft($sid, ['payment_method' => 'cash']);
        self::assertSame(200, $this->call(IssueInvoiceAction::class, $sid, $id)['status']);
        $inv = $this->container->get(InvoiceRepository::class)->find($id);

        $texts = [
            'cs' => ['due' => 'Na faktuře není co platit.', 'never' => ['UHRAZENO', 'Uhrazeno', 'v hotovosti', 'uhrazena', 'Datum úhrady']],
            'en' => ['due' => 'There is nothing to pay on this invoice.', 'never' => ['PAID', 'has been paid', 'in cash', 'Paid on']],
        ];
        foreach ($texts as $locale => $expected) {
            $inv['language'] = $locale;
            $vars = $this->container->get(InvoiceEmailVarsBuilder::class)->build($inv, true, $locale);
            self::assertTrue($vars['nothing_to_pay']);
            foreach ([
                // Styly nesou komentáře s textem razítka, tiskne se jen tělo.
                'pdf' => (string) preg_replace('~<style.*?</style>~s', '', $this->container->get(InvoicePdfRenderer::class)->renderHtml($inv)),
                'html' => $this->renderEmail("invoice_send.{$locale}.html.twig", $vars),
                'txt' => $this->renderEmail("invoice_send.{$locale}.txt.twig", $vars),
            ] as $output => $body) {
                self::assertStringContainsString($expected['due'], $body, "$locale $output");
                foreach ($expected['never'] as $forbidden) {
                    self::assertStringNotContainsString($forbidden, $body, "$locale $output");
                }
                self::assertStringNotContainsString('alt="QR"', $body, "$locale $output");
            }
        }

        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($this->container->get(IsdocExporter::class)->buildXml($inv)));
        self::assertTrue($dom->schemaValidate(dirname(__DIR__, 3) . '/xsd/isdoc-invoice-6.0.2.xsd'));
    }

    public function testDoubleEntryHasNothingToPostForZeroInvoice(): void
    {
        $sid = $this->doubleEntrySupplier();
        $id = $this->zeroDraft($sid);

        self::assertSame(200, $this->call(IssueInvoiceAction::class, $sid, $id)['status']);

        self::assertSame([], $this->journal($id));
        self::assertSame(0, $this->logged($id, 'accounting.auto_post_failed'), 'Doklad bez částek není chyba zaúčtování.');
        self::assertSame([], $this->unposted($sid), 'Nulová faktura nesmí navždy viset mezi nezaúčtovanými.');
    }

    public function testDoubleEntryPostsVatOfZeroInvoiceWithMixedRates(): void
    {
        $sid = $this->doubleEntrySupplier();
        $zeroRate = (int) $this->db->pdo()->query(
            'SELECT id FROM vat_rates WHERE rate_percent = 0 AND is_reverse_charge = 0 ORDER BY id LIMIT 1'
        )->fetchColumn();
        $lines = $this->lines([12000, -14520]);
        $lines[1]['vat_rate_id'] = $zeroRate;
        $res = $this->create($sid, [], ['items' => $lines]);
        self::assertSame(201, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        $id = (int) $res['body']['id'];

        self::assertSame(200, $this->call(IssueInvoiceAction::class, $sid, $id)['status']);

        self::assertSame(0, $this->logged($id, 'accounting.auto_post_failed'));
        self::assertSame(['343 credit 2520.00', '602 debit 2520.00'], $this->journal($id), 'Daň z přiznání musí být i v deníku.');
        $dph = $this->container->get(\MyInvoice\Service\Report\DphPriznaniBuilder::class)->build($sid, 2099, 6, 'monthly');
        $kh = $this->container->get(\MyInvoice\Service\Report\KontrolniHlaseniBuilder::class)->build($sid, 2099, 6, 'monthly');
        $vat = simplexml_load_string($dph['xml'])->xpath('//Veta1')[0];
        $control = simplexml_load_string($kh['xml'])->xpath('//VetaA4 | //VetaA5')[0];
        self::assertSame(12000.0, (float) $vat['obrat23']);
        self::assertSame(2520.0, (float) $vat['dan23']);
        self::assertSame(12000.0, (float) $control['zakl_dane1']);
        self::assertSame(2520.0, (float) $control['dan1']);
        self::assertSame([], $this->unposted($sid));
    }

    public function testCorrectionOfPostedInvoiceToZeroReversesItsJournalEntry(): void
    {
        $sid = $this->doubleEntrySupplier();
        $id = (int) $this->create($sid, [1000])['body']['id'];
        self::assertSame(200, $this->call(IssueInvoiceAction::class, $sid, $id)['status']);
        self::assertCount(1, $this->activeEntries($sid, $id));

        $res = $this->edit($sid, $id, [1000, -1000]);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame('paid', $this->row($id)['status']);
        self::assertSame([], $this->activeEntries($sid, $id), 'Původní předpis pohledávky nesmí v deníku zůstat.');
        self::assertNull($this->row($id)['booked_at'], 'Doklad bez zápisu nesmí vypadat zaúčtovaně.');
        self::assertSame([], $this->unposted($sid));
    }

    public function testCorrectionToZeroInClosedPeriodReversesIntoCurrentPeriod(): void
    {
        $sid = $this->doubleEntrySupplier();
        $year = (int) date('Y');
        $this->container->get(AccountingPeriodRepository::class)->create($sid, $year, "$year-01-01", "$year-12-31");
        $id = (int) $this->create($sid, [1000])['body']['id'];
        self::assertSame(200, $this->call(IssueInvoiceAction::class, $sid, $id)['status']);
        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE supplier_id = ? AND starts_on = '2099-01-01'")->execute([$sid]);

        $res = $this->edit($sid, $id, [1000, -1000], ['force_mode' => 'reconcile']);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertNull($res['body']['_reconcile']['new_entry_id']);
        self::assertSame([], $this->activeEntries($sid, $id));
        self::assertNull($this->row($id)['booked_at']);
        $stmt = $this->db->pdo()->prepare('SELECT entry_date FROM journal_entries WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$res['body']['_reconcile']['reversal_entry_id'], $sid]);
        self::assertSame(date('Y-m-d'), $stmt->fetchColumn());
    }

    public function testZeroInvoiceDrawingAnAdvanceStaysInPostingQueue(): void
    {
        $sid = $this->doubleEntrySupplier();
        $id = $this->zeroDraft($sid);
        $advance = $this->invoiceDraft($sid, $this->client($sid), 'proforma', ['varsymbol' => 'ZAL1']);
        $this->db->pdo()->prepare('UPDATE invoice_items SET advance_invoice_id = ? WHERE invoice_id = ? AND total_without_vat < 0')
            ->execute([$advance, $id]);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'paid', varsymbol = 'KONEC1' WHERE id = ?")->execute([$id]);

        self::assertSame(['closing' => [$id], 'counter' => 1, 'list' => [$id], 'queue' => [$id]], $this->unposted($sid));
    }

    // ── pomocníci ────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function order(int $supplierId, int $deduction): array
    {
        return [
            'client_id' => $this->client($supplierId),
            'currency_id' => $this->currencyIdFor($supplierId),
            'lines' => array_map(fn (int $price): array => [
                'description' => 'Řádek', 'quantity' => '1', 'unit_price' => (string) $price, 'vat_rate_id' => $this->vatRateId,
            ], [12000, $deduction]),
        ];
    }

    private function assertOrderRejected(int $supplierId, int $deduction): void
    {
        try {
            $this->container->get(SalesOrderService::class)->create($supplierId, $this->order($supplierId, $deduction), $this->userId);
            self::fail('Objednávka neměla projít.');
        } catch (SalesOrderException $e) {
            self::assertSame('total_not_positive', $e->errorCode);
        }
    }

    private function doubleEntrySupplier(): int
    {
        $sid = $this->createSupplier('double_entry', stockEnabled: false);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET auto_post_invoices = 1, accounting_enabled = 1 WHERE id = ?')->execute([$sid]);
        $pdo->prepare(
            "INSERT INTO auto_posting_policy (supplier_id, operation_type, level, updated_by) VALUES (?, 'document.invoice', 'auto', ?)"
        )->execute([$sid, $this->userId]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($sid);
        $this->container->get(AccountingPeriodRepository::class)->create($sid, 2099, '2099-01-01', '2099-12-31');
        return $sid;
    }

    /** @return list<string> „účet strana částka" */
    private function journal(int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT CONCAT(LEFT(a.account_code, 3), ' ', l.side, ' ', l.amount)
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE e.source_type = 'invoice' AND e.source_id = ?
              ORDER BY a.account_code"
        );
        $stmt->execute([$invoiceId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return list<array<string,mixed>> */
    private function activeEntries(int $supplierId, int $invoiceId): array
    {
        return (new DocumentPostingGroup($this->db))->active($supplierId, 'invoice', $invoiceId);
    }

    /** Všechny přehledy „co zbývá zaúčtovat"; prázdné pole = nikde nic. @return array<string,mixed> */
    private function unposted(int $supplierId): array
    {
        $list = [];
        foreach ($this->container->get(InvoiceRepository::class)->listGroupedByMonth(['supplier_id' => $supplierId, 'booked' => '0'])['data'] as $month) {
            $list = [...$list, ...array_column($month['invoices'], 'id')];
        }
        $queue = $this->container->get(ManualPostingQueueService::class)->queue($supplierId, ['type' => 'sales_invoice'])['items'];
        return array_filter([
            'closing' => array_column($this->container->get(ClosingRepository::class)->unpostedInvoices($supplierId, '2099-01-01', '2099-12-31'), 'id'),
            'counter' => UnbookedDocumentsCounter::totalOf($this->container->get(UnbookedDocumentsCounter::class)->breakdown($supplierId)),
            'list' => array_map('intval', $list),
            'queue' => array_map(static fn (array $item): int => (int) $item['refs']['invoice_id'], $queue),
        ]);
    }

    private function logged(int $invoiceId, string $action): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM activity_log WHERE entity_type = 'invoice' AND entity_id = ? AND action = ?");
        $stmt->execute([$invoiceId, $action]);
        return (int) $stmt->fetchColumn();
    }

    /** @param array<string,mixed> $header */
    private function zeroDraft(int $supplierId, array $header = []): int
    {
        $res = $this->create($supplierId, [12000, -12000], $header);
        self::assertSame(201, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        return (int) $res['body']['id'];
    }

    /**
     * @param list<float|int> $prices
     * @param array<string,mixed> $header
     * @param array<string,mixed> $item pole navíc do každého řádku
     * @return array{status:int, body:array<string,mixed>}
     */
    private function create(int $supplierId, array $prices, array $header = [], array $item = []): array
    {
        return $this->request(CreateInvoiceAction::class, 'POST', $supplierId, [], $header + [
            'invoice_type' => 'invoice',
            'client_id' => $this->client($supplierId),
            'currency_id' => $this->currencyIdFor($supplierId),
            'issue_date' => '2099-06-10', 'tax_date' => '2099-06-10', 'due_date' => '2099-06-24',
            'payment_method' => 'bank_transfer', 'prices_include_vat' => false, 'language' => 'cs',
            'items' => $this->lines($prices, $item),
        ]);
    }

    /**
     * @param list<float|int> $prices
     * @param array<string,mixed> $body
     * @return array{status:int, body:array<string,mixed>}
     */
    private function edit(int $supplierId, int $id, array $prices, array $body = []): array
    {
        // Zámky si služba pamatuje po dobu procesu, v aplikaci je každý požadavek nový.
        $this->container->get(DocumentLockService::class)->reset();
        return $this->request(UpdateInvoiceAction::class, 'PUT', $supplierId, ['id' => (string) $id], $body + ['confirm_zero_invoice' => true, 'items' => $this->lines($prices)], ['force' => '1']);
    }

    /**
     * @param class-string $action
     * @param array<string,mixed> $body
     * @return array{status:int, body:array<string,mixed>}
     */
    private function call(string $action, int $supplierId, int $id, array $body = []): array
    {
        if ($action === IssueInvoiceAction::class) {
            $body += ['confirm_zero_invoice' => true];
        }
        return $this->request($action, 'POST', $supplierId, ['id' => (string) $id], $body);
    }

    /**
     * @param list<float|int> $prices
     * @param array<string,mixed> $item
     * @return list<array<string,mixed>>
     */
    private function lines(array $prices, array $item = []): array
    {
        return array_map(fn (float|int $price): array => $item + [
            'description' => $price < 0 ? 'Uhrazený rezervační poplatek' : 'Zboží', 'quantity' => 1, 'unit' => 'ks',
            'unit_price_without_vat' => $price, 'vat_rate_id' => $this->vatRateId,
        ], $prices);
    }

    /**
     * @param class-string $action
     * @param array<string,string> $args
     * @param array<string,mixed> $body
     * @param array<string,string> $query
     * @return array{status:int, body:array<string,mixed>}
     */
    private function request(string $action, string $method, int $supplierId, array $args, array $body, array $query = []): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, '/api/invoices')
            ->withQueryParams($query)
            ->withParsedBody($body)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        $response = ($this->container->get($action))($request, new Psr7Response(), $args);
        $decoded = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT status, paid_at, booked_at, amount_to_pay, paid_total FROM invoices WHERE id = ?');
        $stmt->execute([$id]);
        return (array) $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function rowsFor(string $table, int $invoiceId): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM {$table} WHERE invoice_id = ?");
        $stmt->execute([$invoiceId]);
        return (int) $stmt->fetchColumn();
    }

    private function paidTrigger(int $invoiceId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(payload, '$.trigger')) FROM activity_log
              WHERE entity_type = 'invoice' AND entity_id = ? AND action = 'invoice.paid' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$invoiceId]);
        return $stmt->fetchColumn() ?: null;
    }

    /** @param array<string,mixed> $vars */
    private function renderEmail(string $template, array $vars): string
    {
        return new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates/email'), [
            'autoescape' => 'html', 'strict_variables' => false,
        ])->render($template, $vars);
    }
}
