<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockCutoffAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockCutoffReport;
use MyInvoice\Service\Stock\StockCutoffExport;
use MyInvoice\Service\Stock\StockException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class StockCutoffReportTest extends StockTestCase
{
    private ?int $orderSupplier = null;

    protected function tearDown(): void
    {
        if ($this->orderSupplier !== null) {
            $this->db->pdo()->prepare('DELETE FROM sales_orders WHERE supplier_id = ?')->execute([$this->orderSupplier]);
        }
        parent::tearDown();
    }

    public function testSeparatesJanuaryRevenueFromDecemberDeliveryAndExplainsReturnedCost(): void
    {
        $sid = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', dimensions_enabled = 1 WHERE id = ?")->execute([$sid]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2099-01-01', 'A')")->execute([$sid]);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $periods->create($sid, 2099, '2099-01-01', '2099-12-31');
        $periods->create($sid, 2100, '2100-01-01', '2100-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($sid, '2099-01-01');
        $warehouse = $this->warehouse($sid);
        $card = $this->item($sid, 'CUT-YEAR');
        $client = $this->client($sid);
        $this->receiveStock($sid, $warehouse, $card, '10', 100);
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name) VALUES (?, 'BRANCH', 'Středisko')")->execute([$sid]);
        $type = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dimension_values (supplier_id, type_id, code, name) VALUES (?, ?, 'A', 'Obchod')")->execute([$sid, $type]);
        $value = (int) $pdo->lastInsertId();
        $january = $this->invoiceDraft($sid, $client, over: ['issue_date' => '2100-01-02', 'varsymbol' => '210001']);
        $item = $this->invoiceItem($january, $card, $warehouse, '2');
        $december = $this->invoiceDraft($sid, $client, over: ['issue_date' => '2099-12-28', 'varsymbol' => '209999']);
        $this->invoiceItem($december, $card, $warehouse, '3');
        $pdo->prepare("UPDATE invoices SET status = 'issued' WHERE supplier_id = ? AND id IN (?, ?)")->execute([$sid, $january, $december]);
        foreach ([$december => '2099-12-28', $january => '2100-01-02'] as $invoice => $date) {
            $this->container->get(PostingService::class)->postDocument($sid, 'invoice', $invoice, [
                ['account_code' => '311', 'side' => 'debit', 'amount' => 500],
                ['account_code' => '604', 'side' => 'credit', 'amount' => 500],
            ], ['entry_date' => $date]);
        }
        $issue = $this->documents->create($sid, ['doc_type' => 'issue', 'doc_date' => '2099-12-29', 'warehouse_id' => $warehouse,
            'description' => 'Dodáno před vyúčtováním', 'lines' => [['stock_item_id' => $card, 'qty' => '2',
                'accounting_purpose' => 'sale', 'accounting_dimensions' => [$type => $value]]]], $this->userId);
        $issue = $this->documents->post($sid, $issue['id'], $this->userId);
        $pdo->prepare('UPDATE stock_documents SET invoice_id = ? WHERE supplier_id = ? AND id = ?')->execute([$january, $sid, $issue['id']]);
        $pdo->prepare('UPDATE stock_document_lines SET invoice_item_id = ? WHERE supplier_id = ? AND document_id = ?')->execute([$item, $sid, $issue['id']]);
        $return = $this->documents->create($sid, ['doc_type' => 'receipt', 'doc_date' => '2100-01-04', 'warehouse_id' => $warehouse,
            'description' => 'Zákaznická vratka', 'lines' => [['stock_item_id' => $card, 'qty' => '1', 'unit_cost' => 100]]], $this->userId);
        $this->documents->post($sid, $return['id'], $this->userId,
            fifoReturnSources: [$return['lines'][0]['id'] => $issue['lines'][0]['id']]);
        $manualIssue = $this->documents->create($sid, ['doc_type' => 'issue', 'doc_date' => '2099-12-30',
            'warehouse_id' => $warehouse, 'description' => 'Nepropojený výdej', 'lines' => [
                ['stock_item_id' => $card, 'qty' => '1', 'accounting_purpose' => 'sale'],
                ['stock_item_id' => $card, 'qty' => '2', 'accounting_purpose' => 'consumption'],
            ]], $this->userId);
        $manualIssue = $this->documents->post($sid, $manualIssue['id'], $this->userId);
        $report = $this->container->get(StockCutoffReport::class);
        $yearEnd = $report->report($sid, '2099-12-31');
        $findings = array_column($yearEnd['exceptions'], null, 'kind');
        self::assertSame($january, $findings['delivered_without_revenue']['invoice_id']);
        self::assertSame($december, $findings['invoiced_without_issue']['invoice_id']);
        self::assertSame($manualIssue['id'], $findings['missing_link']['document_id']);
        self::assertSame('stock_and_journal', $findings['missing_link']['evidence']);
        self::assertSame('stock_and_journal', $findings['delivered_without_revenue']['evidence']);
        self::assertSame('current_invoice', $findings['invoiced_without_issue']['evidence']);
        self::assertEquals(1, $findings['missing_link']['quantity']);
        self::assertCount(2, $yearEnd['costs']);
        self::assertSame('504', $yearEnd['costs'][1]['account_code']);
        self::assertEquals(3, $findings['invoiced_without_issue']['quantity']);
        self::assertSame([['type' => 'Středisko', 'value' => 'Obchod']], $yearEnd['costs'][0]['dimensions']);
        self::assertSame('200.00', $yearEnd['costs'][0]['amount']);
        self::assertSame('debit', $yearEnd['costs'][0]['side']);
        $next = $report->report($sid, '2100-01-04');
        self::assertCount(1, $next['exceptions']);
        self::assertSame('invoiced_without_issue', $next['exceptions'][0]['kind']);
        self::assertEquals(1, $next['exceptions'][0]['quantity']);
        self::assertSame($return['id'], $next['costs'][0]['document_id']);
        self::assertSame('100.00', $next['costs'][0]['amount']);
        self::assertSame('credit', $next['costs'][0]['side']);
        $this->orderSupplier = $sid;
        $createOrder = $pdo->prepare("INSERT INTO sales_orders
            (order_uuid, supplier_id, client_id, order_number, currency_id, currency_code, customer_snapshot)
            VALUES (UUID(), ?, ?, ?, ?, 'CZK', '{}')");
        $linkInvoice = $pdo->prepare('INSERT INTO sales_order_invoice_links (supplier_id, order_id, invoice_id) VALUES (?, ?, ?)');
        $linkIssue = $pdo->prepare("INSERT INTO sales_order_fulfillment_links
            (supplier_id, order_id, shipment_id, stock_document_id, consumed_json) VALUES (?, ?, ?, ?, '{}')");
        $createOrder->execute([$sid, $client, 'CUT-1', $this->currencyIdFor($sid)]);
        $order = (int) $pdo->lastInsertId();
        $linkInvoice->execute([$sid, $order, $january]);
        $linkIssue->execute([$sid, $order, 1001, $manualIssue['id']]);
        $linkIssue->execute([$sid, $order, 1002, $manualIssue['id']]);
        $linked = array_find($report->report($sid, '2099-12-31')['exceptions'],
            static fn (array $row): bool => $row['document_id'] === $manualIssue['id']);
        self::assertSame('delivered_without_revenue', $linked['kind']);
        self::assertSame($january, $linked['invoice_id']);
        self::assertEquals(1, $linked['quantity']);

        $createOrder->execute([$sid, $client, 'CUT-2', $this->currencyIdFor($sid)]);
        $otherOrder = (int) $pdo->lastInsertId();
        $linkInvoice->execute([$sid, $otherOrder, $december]);
        $linkIssue->execute([$sid, $otherOrder, 1003, $manualIssue['id']]);
        $ambiguous = array_find($report->report($sid, '2099-12-31')['exceptions'],
            static fn (array $row): bool => $row['document_id'] === $manualIssue['id']);
        self::assertSame('ambiguous_link', $ambiguous['kind']);
        self::assertNull($ambiguous['invoice_id']);
        self::assertEquals(1, $ambiguous['quantity']);
        $action = $this->container->get(StockCutoffAction::class);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/stock/reports/cutoff')
            ->withQueryParams(['date' => '2099-12-31'])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $sid)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId]);
        $read = AccessLevel::READ->value;
        $permissions = ['stock' => $read, 'accounting' => $read];
        $stockOnly = $request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Čtenář', 'staff', true, $permissions));
        self::assertSame(403, $action($stockOnly, new Response())->getStatusCode());
        $all = $request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Čtenář', 'staff', true, $permissions + ['invoices' => $read]));
        self::assertSame(409, $action($all, new Response())->getStatusCode());
        $pdo->prepare('UPDATE supplier SET stock_a_settlements = 1 WHERE id = ?')->execute([$sid]);
        self::assertSame(200, $action($all, new Response())->getStatusCode());
        $other = $this->createSupplier('double_entry');
        $this->expectException(StockException::class);
        $report->report($other, '2099-12-31');
    }

    public function testCurrentInvoiceLinesAreIdentifiedEvenWhenEditedOrEnteredAfterCutoff(): void
    {
        $sid = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A' WHERE id = ?")->execute([$sid]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2024-01-01', 'A')")->execute([$sid]);
        $this->container->get(AccountingPeriodRepository::class)->create($sid, 2024, '2024-01-01', '2024-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($sid, '2024-01-01');
        $warehouse = $this->warehouse($sid);
        $card = $this->item($sid, 'CUT-LIVE');
        $client = $this->client($sid);
        $cutoff = $this->container->get(StockCutoffReport::class);

        $changed = $this->invoiceDraft($sid, $client, over: ['issue_date' => '2024-12-18', 'varsymbol' => '20241111']);
        $item = $this->invoiceItem($changed, $card, $warehouse, '3');
        $pdo->prepare("UPDATE invoices SET status = 'issued', created_at = '2024-12-18', updated_at = '2024-12-18'
            WHERE supplier_id = ? AND id = ?")->execute([$sid, $changed]);
        $first = $cutoff->report($sid, '2024-12-31');
        self::assertCount(1, $first['exceptions']);
        self::assertSame('current_invoice', $first['exceptions'][0]['evidence']);
        self::assertEquals(3, $first['exceptions'][0]['quantity']);

        $pdo->prepare('UPDATE invoice_items SET quantity = 7 WHERE invoice_id = ? AND id = ?')->execute([$changed, $item]);
        $pdo->prepare("UPDATE invoices SET updated_at = '2025-01-03' WHERE supplier_id = ? AND id = ?")->execute([$sid, $changed]);
        $late = $this->invoiceDraft($sid, $client, over: ['issue_date' => '2024-12-24', 'varsymbol' => '20242222']);
        $this->invoiceItem($late, $card, $warehouse, '5');
        $pdo->prepare("UPDATE invoices SET status = 'issued', created_at = '2025-01-05', updated_at = '2025-01-05'
            WHERE supplier_id = ? AND id = ?")->execute([$sid, $late]);

        $next = $cutoff->report($sid, '2024-12-31');
        $findings = array_column($next['exceptions'], null, 'invoice_id');
        self::assertSame([$changed, $late], array_keys($findings));
        self::assertSame('current_invoice', $findings[$changed]['evidence']);
        self::assertSame('current_invoice', $findings[$late]['evidence']);
        self::assertEquals(7, $findings[$changed]['quantity']);
        self::assertEquals(5, $findings[$late]['quantity']);

        $entryId = $this->container->get(PostingService::class)->postDocument($sid, 'invoice', $late, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => 500],
            ['account_code' => '604', 'side' => 'credit', 'amount' => 500],
        ], ['entry_date' => '2024-12-24']);
        $pdo->prepare("UPDATE journal_entries SET posted_at = '2025-01-05' WHERE supplier_id = ? AND id = ?")->execute([$sid, $entryId]);
        $posted = array_column($cutoff->report($sid, '2024-12-31')['exceptions'], null, 'invoice_id');
        self::assertSame('current_invoice', $posted[$late]['evidence']);
        self::assertEquals(5, $posted[$late]['quantity']);
    }
    public function testPageBoundariesAndCompleteExportShareCountTotalsAndFingerprint(): void
    {
        $sid = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A' WHERE id = ?")->execute([$sid]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2099-01-01', 'A')")->execute([$sid]);
        $period = $this->container->get(AccountingPeriodRepository::class)->create($sid, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($sid, '2099-01-01');
        $warehouse = $this->warehouse($sid);
        $card = $this->item($sid, '=1+2');
        $date = '2099-12-31';
        $report = $this->container->get(StockCutoffReport::class);
        $previousSize = 0;
        $firstFingerprint = null;
        foreach ([199, 200, 201, 1001] as $size) {
            $pdo->prepare("INSERT INTO stock_documents
                (supplier_id, warehouse_id, doc_type, doc_number, doc_date, status, accounting_purpose, description)
                SELECT ?, ?, 'issue', CONCAT('PAGE-', seq), ?, 'posted', 'sale', 'Paginace přelomu'
                FROM seq_1_to_1001 WHERE seq > ? AND seq <= ?")->execute([$sid, $warehouse, $date, $previousSize, $size]);
            $pdo->prepare("INSERT INTO stock_document_lines (supplier_id, document_id, stock_item_id, doc_date, line_no, qty, value_total)
                SELECT d.supplier_id, d.id, ?, d.doc_date, 1, 1, 10.00 FROM stock_documents d
                LEFT JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
                WHERE d.supplier_id = ? AND d.doc_date = ? AND l.id IS NULL")->execute([$card, $sid, $date]);
            $pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, source_type, source_id, entry_date, posted_at)
                SELECT d.supplier_id, ?, 'stock', d.id, d.doc_date, NOW()
                FROM stock_documents d WHERE d.supplier_id = ? AND d.doc_date = ? AND d.journal_entry_id IS NULL")
                ->execute([$period, $sid, $date]);
            $pdo->prepare("INSERT INTO journal_entry_lines (supplier_id, entry_id, account_id, line_no, amount, side, line_text)
                SELECT d.supplier_id, e.id, a.id, IF(a.account_code = '504', 1, 2), 10,
                    IF(a.account_code = '504', 'debit', 'credit'), 'stock.line.1:test'
                FROM stock_documents d JOIN journal_entries e ON e.supplier_id = d.supplier_id AND e.source_type = 'stock' AND e.source_id = d.id
                JOIN chart_of_accounts a ON a.supplier_id = d.supplier_id AND a.account_code IN ('504', '132')
                WHERE d.supplier_id = ? AND d.doc_date = ? AND d.journal_entry_id IS NULL")->execute([$sid, $date]);
            $pdo->prepare("UPDATE stock_documents d JOIN journal_entries e ON e.supplier_id = d.supplier_id AND e.source_type = 'stock' AND e.source_id = d.id
                SET d.journal_entry_id = e.id WHERE d.supplier_id = ? AND d.doc_date = ? AND d.journal_entry_id IS NULL")->execute([$sid, $date]);
            $page = $report->report($sid, $date);
            self::assertSame($size, $page['exceptions_count']);
            self::assertSame($size, $page['costs_count']);
            self::assertSame($size > 200, $page['has_more']);
            self::assertSame($size * 10 . '.00', $page['cost_total']);
            self::assertNotSame($firstFingerprint, $page['fingerprint']);
            $firstFingerprint = $page['fingerprint'];
            $seen = ['exceptions' => [], 'costs' => []];
            $pageNumber = 1;
            do {
                foreach ($seen as $section => $ids) {
                    self::assertCount(min(200, $size - ($pageNumber - 1) * 200), $page[$section]);
                    array_push($seen[$section], ...array_column($page[$section], 'document_id'));
                }
                if (!$page['has_more']) break;
                ++$pageNumber;
                $page = $report->report($sid, $date, $pageNumber, $pageNumber, $firstFingerprint);
            } while (true);
            self::assertSame($seen['exceptions'], $seen['costs']);
            self::assertCount($size, array_unique($seen['costs']));
            $csv = (string) (new StockCutoffExport($report))->csv($sid, $date, $firstFingerprint, true);
            self::assertSame($size, substr_count($csv, "\nexceptions;"));
            self::assertSame($size, substr_count($csv, "\ncosts;"));
            self::assertStringContainsString('cost_total;' . $page['cost_total'], $csv);
            self::assertStringContainsString('fingerprint;' . $firstFingerprint, $csv);
            self::assertStringContainsString(";'=1+2;", $csv);
            $previousSize = $size;
        }

        $pdo->prepare('UPDATE stock_items SET name = ? WHERE supplier_id = ? AND id = ?')->execute(['Změněná karta', $sid, $card]);
        $this->expectExceptionMessage('Podklady sestavy se změnily');
        $report->report($sid, $date, 2, 1, $firstFingerprint);
    }

}
