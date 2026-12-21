<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Archive\ArchiveRestoreService;
use MyInvoice\Service\Accounting\Archive\ArchiveService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockCutoffReport;
use MyInvoice\Service\Stock\StockCutoffEvidence;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockPurchaseMatchingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;

final class ClosingCutoffAuditTest extends StockTestCase
{
    use IsolatedSupplierTrait;

    public function testDecemberDeliveryExceedsLinkedDecemberRevenueQuantity(): void
    {
        [$supplier, $warehouse, $card] = $this->company();
        $this->receiveStock($supplier, $warehouse, $card, '10', 100, '2098-12-20');
        $invoice = $this->invoiceDraft($supplier, $this->client($supplier), over: ['issue_date' => '2098-12-29']);
        $line = $this->invoiceItem($invoice, $card, $warehouse, '4', 150);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued' WHERE id = ? AND supplier_id = ?")
            ->execute([$invoice, $supplier]);
        $this->container->get(PostingService::class)->postDocument($supplier, 'invoice', $invoice, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => 600],
            ['account_code' => '604', 'side' => 'credit', 'amount' => 600],
        ], ['entry_date' => '2098-12-29']);
        $issue = $this->issue($supplier, $warehouse, $card, '10', '2098-12-28');
        $this->db->pdo()->prepare('UPDATE stock_documents SET invoice_id = ? WHERE id = ? AND supplier_id = ?')
            ->execute([$invoice, $issue['id'], $supplier]);
        $this->db->pdo()->prepare('UPDATE stock_document_lines SET invoice_item_id = ? WHERE document_id = ? AND supplier_id = ?')
            ->execute([$line, $issue['id'], $supplier]);

        $report = $this->container->get(StockCutoffReport::class)->report($supplier, '2098-12-31');
        self::assertSame('1000.00', $report['costs'][0]['amount']);
        $issueFindings = array_filter($report['exceptions'], static fn (array $row): bool => $row['document_id'] === $issue['id']);
        self::assertContains(6.0, array_map('floatval', array_column($issueFindings, 'quantity')));
        self::assertSame('900.00', reset($issueFindings)['value_to_review']);
    }

    public function testJanuaryCutoffIncludesCostCorrectionForDecemberSale(): void
    {
        [$supplier, $warehouse, $card] = $this->company();
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '10', 100, '2098-12-20');
        $receiptLine = (int) $receipt['lines'][0]['id'];
        $issue = $this->issue($supplier, $warehouse, $card, '4', '2098-12-22');
        $date = '2099-01-10';
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => $date]);
        $item = $this->purchaseInvoiceItem($invoice, $card, '10', 120);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
            SET p.total_without_vat = i.total_without_vat, p.total_vat = i.total_vat, p.total_with_vat = i.total_with_vat WHERE p.id = ?')
            ->execute([$invoice]);
        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice), [
            'entry_date' => $date, 'posted_by' => $this->userId,
        ]);
        $pdo->prepare("INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, '2098-12-31')
            ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)")->execute([$supplier]);
        $matches = $this->container->get(StockPurchaseMatchingService::class);
        $key = 'c089193d-0b2f-4dcb-a4fa-76bfc232b997';
        $impact = null;
        try {
            $matches->create($supplier, $invoice, $item, $receiptLine, '10', false, $key, $this->userId, correctionDate: $date);
        } catch (StockException $error) {
            self::assertSame('stock_match_price_difference', $error->errorCode);
            self::assertSame('120.00', $error->details['stock_value']);
            self::assertSame('80.00', $error->details['expense_value']);
            $impact = $error->details['expected_impact'];
        }
        self::assertNotNull($impact);
        $match = $matches->create($supplier, $invoice, $item, $receiptLine, '10', true, $key, $this->userId, '200.00', $impact, $date);
        $query = $pdo->prepare("SELECT SUM(l.signed_amount) FROM journal_entries e
            JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE e.supplier_id = ? AND e.entry_date = ? AND e.source_type = 'stock_adjustment'
                AND e.posted_at IS NOT NULL AND a.account_code = '504' AND l.side = 'debit'");
        $query->execute([$supplier, $date]);
        self::assertSame('80.00', $query->fetchColumn());

        $service = $this->container->get(StockCutoffReport::class);
        $december = $service->report($supplier, '2098-12-31');
        self::assertSame('400.00', $december['cost_total']);
        $report = $service->report($supplier, '2099-01-31');
        $expenses = array_values(array_filter($report['costs'], static fn (array $row): bool => $row['account_code'] === '504'));
        self::assertSame(['80.00'], array_column($expenses, 'amount'));
        self::assertSame($date, $expenses[0]['entry_date']);
        self::assertNotNull($expenses[0]['journal_entry_id']);
        self::assertSame($issue['id'], $expenses[0]['related_documents'][0]['id']);
        $matches->unlink($supplier, $invoice, (int) $match['id'], $this->userId, '2099-01-12');
        $after = $service->report($supplier, '2099-01-31');
        self::assertSame('0.00', $after['cost_total']);
        self::assertSame(['dated_adjustment', 'dated_reversal'], array_column($after['costs'], 'cost_kind'));
        self::assertSame($after['costs'][0]['journal_entry_id'], $after['costs'][1]['reverses_entry_id']);
        self::assertSame($december, $service->report($supplier, '2098-12-31'));
    }

    public function testTwoPartialInvoicesCoverMultipleIssuesWithAnExplicitBaseUnitLink(): void
    {
        [$supplier, $warehouse, $card] = $this->company();
        $pdo = $this->db->pdo();
        $day = '2098-12-31';
        $this->receiveStock($supplier, $warehouse, $card, '10', 100, '2098-12-20');
        $first = $this->issue($supplier, $warehouse, $card, '3', '2098-12-22');
        $second = $this->issue($supplier, $warehouse, $card, '7', '2098-12-23');
        $a = $this->postedInvoiceLine($supplier, $warehouse, $card, '4', 150);
        $pdo->prepare('UPDATE stock_document_lines SET invoice_item_id = ? WHERE supplier_id = ? AND document_id IN (?, ?)')
            ->execute([$a, $supplier, $first['id'], $second['id']]);
        $pdo->prepare("INSERT INTO stock_item_units (supplier_id, stock_item_id, unit_code, numerator, denominator, is_sales_unit)
            VALUES (?, ?, 'bal', 3, 1, 1)")->execute([$supplier, $card]);
        $b = $this->postedInvoiceLine($supplier, $warehouse, $card, '2', 450);
        $pdo->prepare("UPDATE invoice_items SET unit = 'bal' WHERE id = ?")->execute([$b]);
        $cutoff = $this->container->get(StockCutoffReport::class);
        $before = $cutoff->report($supplier, $day);
        self::assertCount(2, $before['exceptions']);
        self::assertSame(6.0, (float) $before['exceptions'][0]['quantity']);
        self::assertSame('900.00', $before['exceptions'][0]['value_to_review']);
        $line = (int) $second['lines'][0]['id'];
        $evidence = $this->container->get(StockCutoffEvidence::class);
        $input = ['date' => $day, 'line_id' => $line, 'invoice_item_id' => $b, 'quantity' => '6', 'evidence' => 'Dílčí faktura a potvrzený dodací list.'];
        $id = $evidence->record($supplier, $input, $this->userId);
        self::assertSame($id, $evidence->record($supplier, $input, $this->userId));
        self::assertSame([$id], array_column($evidence->list($supplier, $day, $line, null)['evidence'], 'id'));
        self::assertSame([], $cutoff->report($supplier, $day)['exceptions']);
        $this->documents->reverse($supplier, (int) $second['id'], [], $this->userId);
        $after = $cutoff->report($supplier, $day);
        self::assertCount(2, $after['exceptions']);
        self::assertSame([1.0, 6.0], array_map('floatval', array_column($after['exceptions'], 'quantity')));
        self::assertSame('300.00', $after['cost_total']);
    }

    public function testManualAccrualUsesVerifiedAmountAndBecomesUncoveredAfterReversal(): void
    {
        [$supplier, $warehouse, $card] = $this->company();
        $this->receiveStock($supplier, $warehouse, $card, '10', 100, '2098-12-20');
        $issue = $this->issue($supplier, $warehouse, $card, '10', '2098-12-22');
        $invoiceLine = $this->postedInvoiceLine($supplier, $warehouse, $card, '4', 150);
        $line = (int) $issue['lines'][0]['id'];
        $this->db->pdo()->prepare('UPDATE stock_document_lines SET invoice_item_id = ? WHERE supplier_id = ? AND id = ?')->execute([$invoiceLine, $supplier, $line]);
        $date = '2098-12-31';
        $posting = $this->container->get(PostingService::class);
        $journal = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '385', 'side' => 'debit', 'amount' => 900],
            ['account_code' => '604', 'side' => 'credit', 'amount' => 900],
        ], ['entry_date' => $date, 'posted_by' => $this->userId]);
        $evidence = $this->container->get(StockCutoffEvidence::class);
        $input = ['date' => $date, 'line_id' => $line, 'journal_entry_id' => $journal,
            'quantity' => '6', 'evidence' => 'Potvrzené předání a smluvní cena 150 Kč za kus.'];
        try {
            $evidence->record($supplier, $input + ['amount' => '901'], $this->userId);
            self::fail('Vyšší částka než skutečný výnos musí být odmítnuta.');
        } catch (StockException $error) {
            self::assertSame('stock_cutoff_evidence_entry', $error->errorCode);
        }
        $cutoff = $this->container->get(StockCutoffReport::class);
        self::assertSame('900.00', $cutoff->report($supplier, $date)['exceptions'][0]['value_to_review']);
        $evidence->record($supplier, $input + ['amount' => '900'], $this->userId);
        self::assertSame([], $cutoff->report($supplier, $date)['exceptions']);
        $posting->reverseManual($supplier, $journal, ['entry_date' => $date, 'posted_by' => $this->userId]);
        self::assertCount(1, $cutoff->report($supplier, $date)['exceptions']);
        self::assertSame('900.00', $cutoff->report($supplier, $date)['exceptions'][0]['value_to_review']);
    }

    public function testCustomerReturnAndPostedCreditReduceTheSameInvoiceLine(): void
    {
        [$supplier, $warehouse, $card] = $this->company();
        $pdo = $this->db->pdo();
        $this->receiveStock($supplier, $warehouse, $card, '10', 100, '2098-12-20');
        $issue = $this->issue($supplier, $warehouse, $card, '10', '2098-12-22');
        $line = $this->postedInvoiceLine($supplier, $warehouse, $card, '10', 150);
        $pdo->prepare('UPDATE stock_document_lines SET invoice_item_id = ? WHERE supplier_id = ? AND id = ?')->execute([$line, $supplier, $issue['lines'][0]['id']]);
        $query = $pdo->prepare('SELECT invoice_id FROM invoice_items WHERE id = ?');
        $query->execute([$line]);
        $invoice = (int) $query->fetchColumn();
        $credit = $this->invoiceDraft($supplier, $this->client($supplier), 'credit_note', ['issue_date' => '2098-12-30']);
        $creditLine = $this->invoiceItem($credit, $card, $warehouse, '-2', 150);
        $pdo->prepare("UPDATE invoices SET status = 'issued', parent_invoice_id = ? WHERE supplier_id = ? AND id = ?")->execute([$invoice, $supplier, $credit]);
        $pdo->prepare('UPDATE invoice_items SET parent_item_id = ? WHERE id = ?')->execute([$line, $creditLine]);
        $return = $this->documents->create($supplier, [
            'doc_type' => 'receipt', 'doc_date' => '2098-12-30', 'warehouse_id' => $warehouse,
            'description' => 'Částečná zákaznická vratka', 'lines' => [['stock_item_id' => $card, 'qty' => '2', 'unit_cost' => 100]],
        ], $this->userId);
        $this->documents->post($supplier, (int) $return['id'], $this->userId, fifoReturnSources: [$return['lines'][0]['id'] => $issue['lines'][0]['id']]);
        $pdo->prepare('UPDATE stock_document_lines SET invoice_item_id = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$creditLine, $supplier, $return['lines'][0]['id']]);

        $cutoff = $this->container->get(StockCutoffReport::class);
        $before = $cutoff->report($supplier, '2098-12-31');
        self::assertSame(['invoiced_without_issue'], array_column($before['exceptions'], 'kind'));
        self::assertSame(2.0, (float) $before['exceptions'][0]['quantity']);
        $this->container->get(PostingService::class)->postDocument($supplier, 'invoice', $credit, [
            ['account_code' => '604', 'side' => 'debit', 'amount' => 300],
            ['account_code' => '311', 'side' => 'credit', 'amount' => 300],
        ], ['entry_date' => '2098-12-30']);
        $after = $cutoff->report($supplier, '2098-12-31');
        self::assertSame([], $after['exceptions']);
        self::assertSame('800.00', $after['cost_total']);
    }

    public function testEvidenceArchiveRoundTripRemapsStockInvoiceAndJournalReferences(): void
    {
        [$supplier, $warehouse, $card] = $this->company();
        $this->receiveStock($supplier, $warehouse, $card, '10', 100, '2098-12-20');
        $issue = $this->issue($supplier, $warehouse, $card, '10', '2098-12-22');
        $line = (int) $issue['lines'][0]['id'];
        $invoiceLine = $this->postedInvoiceLine($supplier, $warehouse, $card, '4', 150);
        $date = '2098-12-31';
        $journal = $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '388', 'side' => 'debit', 'amount' => 900],
            ['account_code' => '604', 'side' => 'credit', 'amount' => 900],
        ], ['entry_date' => $date, 'posted_by' => $this->userId]);
        $evidence = $this->container->get(StockCutoffEvidence::class);
        $common = ['date' => $date, 'line_id' => $line, 'evidence' => 'Předávací protokol a sjednaná cena.'];
        $evidence->record($supplier, $common + ['invoice_item_id' => $invoiceLine, 'quantity' => '4'], $this->userId);
        $evidence->record($supplier, $common + ['journal_entry_id' => $journal, 'quantity' => '6', 'amount' => '900'], $this->userId);
        $this->db->pdo()->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')
            ->execute([$this->currencyIdFor($supplier), $supplier]);
        $archive = $this->container->get(ArchiveService::class);
        $metadata = $archive->export($supplier, $this->userId);
        $company = $supplier;
        try {
            $restored = $this->container->get(ArchiveRestoreService::class)->restore($archive->filePath($supplier, $metadata));
            $company = (int) $restored['new_supplier_id'];
            $this->supplierIds[] = $company;
            $query = $this->db->pdo()->prepare("SELECT e.stock_document_line_id, e.invoice_item_id, e.journal_entry_id,
                    i.supplier_id invoice_supplier, j.supplier_id journal_supplier, l.supplier_id stock_supplier
                FROM stock_cutoff_evidence e JOIN stock_document_lines l ON l.id = e.stock_document_line_id AND l.supplier_id = e.supplier_id
                LEFT JOIN invoice_items il ON il.id = e.invoice_item_id LEFT JOIN invoices i ON i.id = il.invoice_id
                LEFT JOIN journal_entries j ON j.id = e.journal_entry_id AND j.supplier_id = e.supplier_id
                WHERE e.supplier_id = ? ORDER BY e.id");
            $query->execute([$company]);
            $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
            self::assertCount(2, $rows);
            self::assertNotSame($line, $rows[0]['stock_document_line_id']);
            self::assertNotSame($invoiceLine, $rows[0]['invoice_item_id']);
            self::assertNotSame($journal, $rows[1]['journal_entry_id']);
            self::assertSame($company, $rows[0]['invoice_supplier']);
            self::assertSame($company, $rows[1]['journal_supplier']);
            self::assertSame([$company, $company], array_column($rows, 'stock_supplier'));
            self::assertSame([], $this->container->get(StockCutoffReport::class)->report($company, $date)['exceptions']);
        } finally {
            $archive->delete($supplier, (int) $metadata['id']);
            $this->db->pdo()->prepare('UPDATE supplier SET default_currency_id = ? WHERE id IN (?, ?)')
                ->execute([$this->currencyId, $supplier, $company]);
        }
    }

    private function postedInvoiceLine(int $supplier, int $warehouse, int $card, string $quantity, float $price): int
    {
        $invoice = $this->invoiceDraft($supplier, $this->client($supplier), over: ['issue_date' => '2098-12-29']);
        $line = $this->invoiceItem($invoice, $card, $warehouse, $quantity, $price);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued' WHERE id = ? AND supplier_id = ?")->execute([$invoice, $supplier]);
        $amount = (float) $quantity * $price;
        $this->container->get(PostingService::class)->postDocument($supplier, 'invoice', $invoice, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => $amount],
            ['account_code' => '604', 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => '2098-12-29']);
        return $line;
    }

    private function company(): array
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $this->setVatPayerAt($pdo, $supplier, '1900-01-01', true);
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', stock_a_settlements = 1 WHERE id = ?")
            ->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2098-01-01', 'A')")
            ->execute([$supplier]);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $periods->create($supplier, 2098, '2098-01-01', '2098-12-31');
        $periods->create($supplier, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, '2098-01-01');
        return [$supplier, $this->warehouse($supplier), $this->item($supplier, 'CUT-AUDIT')];
    }

    private function issue(int $supplier, int $warehouse, int $card, string $quantity, string $date): array
    {
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'doc_date' => $date, 'warehouse_id' => $warehouse, 'accounting_purpose' => 'sale',
            'description' => 'Audit výdeje', 'lines' => [['stock_item_id' => $card, 'qty' => $quantity]],
        ], $this->userId);
        return $this->documents->post($supplier, $draft['id'], $this->userId);
    }
}
