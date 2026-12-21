<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\Archive\ArchiveRestoreService;
use MyInvoice\Service\Accounting\Archive\ArchiveService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockPurchaseMatchingService;
use MyInvoice\Service\Stock\Tax\StockTaxAssessmentService;
use MyInvoice\Service\Accounting\Closing\StockVatEvidenceCheck;
use MyInvoice\Service\Stock\Tax\StockTaxGiftReview;
use MyInvoice\Service\Stock\Tax\StockTaxNormReclassification;
use MyInvoice\Service\Stock\Tax\StockTaxRegister;
use MyInvoice\Service\Tax\Return\DppoReturnDataProvider;
use MyInvoice\Service\Tax\Return\NonDeductibleCostsService;

final class StockTaxFollowupTest extends StockTestCase
{
    protected function tearDown(): void
    {
        if (isset($this->db) && $this->supplierIds !== []) {
            $stmt = $this->db->pdo()->prepare('UPDATE supplier SET default_currency_id=? WHERE id=?');
            foreach ($this->supplierIds as $supplier) $stmt->execute([$this->currencyId, $supplier]);
        }
        parent::tearDown();
    }

    public function testInventoryNormsAreConsumedByCardAndReclassificationIsSeparate(): void
    {
        $supplier = $this->company();
        $warehouse = $this->warehouse($supplier);
        $first = $this->item($supplier, 'GOODS');
        $second = $this->item($supplier, 'MATERIAL', 'material');
        $receipt = $this->receiveStock($supplier, $warehouse, $first, '10', 10, '2025-01-10');
        $this->receiveStock($supplier, $warehouse, $second, '10', 200, '2025-01-10');
        $register = $this->container->get(StockTaxRegister::class);
        $norm = static fn (int $item, string $qty): array => [
            'entry_date' => '2025-01-01', 'warehouse_id' => $warehouse, 'stock_item_id' => $item,
            'limit_qty' => $qty, 'reason' => 'Norma z doloženého měření', 'evidence_ref' => 'N-2025',
        ];
        $firstNorm = $register->createNorm($supplier, $norm($first, '1'), $this->userId);
        $secondNorm = $register->createNorm($supplier, $norm($second, '3'), $this->userId);
        $document = $this->issueDocument($supplier, $warehouse, [['stock_item_id' => $first, 'qty' => '4'], ['stock_item_id' => $second, 'qty' => '4']], true);
        $service = $this->container->get(StockTaxAssessmentService::class);
        $tax = $this->container->get(DppoReturnDataProvider::class);
        $input = ['accounting_revision' => (int) $document['accounting_revision'], 'income_treatment' => 'approved_norm',
            'reason' => 'Přirozený úbytek', 'evidence_ref' => 'INV-1', 'vat_treatment' => 'not_applicable',
            'protocol' => ['cause' => 'Sesychání', 'procedure' => 'Vážení', 'place' => 'Sklad', 'disposition' => 'Vyřazení',
                'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'INV-1', 'performed_on' => '2025-01-15', 'time' => '09:45']];
        $id = (int) $document['id'];
        $detail = $service->document($supplier, $id);
        self::assertSame([$firstNorm, $secondNorm], array_map('intval', array_column($detail['matching_norms'], 'id')));
        $excess = $input + ['norm_allocations' => [['norm_id' => $firstNorm, 'qty' => '2'], ['norm_id' => $secondNorm, 'qty' => '2']]];
        try {
            $service->approve($supplier, $id, $excess, $this->userId);
            self::fail('Vyšší norma jiné karty nesmí krýt nadlimitní úbytek.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_norm_exceeded', $error->errorCode);
        }
        $input['norm_allocations'] = [['norm_id' => $firstNorm, 'qty' => '1'], ['norm_id' => $secondNorm, 'qty' => '3']];
        $assessment = $service->approve($supplier, $id, $input, $this->userId);
        self::assertSame($assessment, $service->approve($supplier, $id, $input, $this->userId));
        $detail = $service->document($supplier, $id);
        self::assertSame('230.00', $detail['history'][0]['nondeductible']);
        self::assertSame(['0.000', '0.000'], array_column($detail['matching_norms'], 'remaining_qty'));
        self::assertSame(['1.000', '3.000'], array_column($detail['history'][0]['norm_allocations'], 'norm_qty'));
        self::assertSame(230.0, $tax->gather($supplier, 2025)['non_deductible_costs']);
        $proposal = $detail['norm_reclassification'];
        self::assertSame([
            ['debit' => '501', 'credit' => '549', 'amount' => '600.00'],
            ['debit' => '504', 'credit' => '549', 'amount' => '10.00'],
        ], $proposal['lines']);
        $reclassification = $this->container->get(StockTaxNormReclassification::class);
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM journal_entries WHERE supplier_id=?');
        $stmt->execute([$supplier]);
        $before = $stmt->fetchColumn();
        $reclassification->record($supplier, $assessment, ['fingerprint' => $proposal['fingerprint'], 'evidence_ref' => 'INT-1'], $this->userId);
        $check = $this->container->get(StockVatEvidenceCheck::class);
        self::assertSame($id, $check->inspect($supplier, '2025-01-01', '2025-12-31', false, 0)['unlinked_norm_document']);
        $stmt->execute([$supplier]);
        self::assertSame($before, $stmt->fetchColumn());
        $accounts = $this->container->get(ChartOfAccountsRepository::class);
        $account = $accounts->findByCode($supplier, '549', '2025-01-15');
        $accounts->setTaxDeductibility($supplier, (int) $account['id'], 'non_deductible', '2025-01-01');
        $posting = $this->container->get(PostingService::class);
        $journal = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '501', 'side' => 'debit', 'amount' => '600.00'],
            ['account_code' => '504', 'side' => 'debit', 'amount' => '10.00'],
            ['account_code' => '549', 'side' => 'credit', 'amount' => '610.00'],
        ], ['entry_date' => '2025-01-15', 'posted_by' => $this->userId]);
        $reclassification->record($supplier, $assessment, ['journal_entry_id' => $journal], $this->userId);
        self::assertNull($check->inspect($supplier, '2025-01-01', '2025-12-31', false, 0)['unlinked_norm_document']);
        self::assertSame(230.0, $tax->gather($supplier, 2025)['non_deductible_costs']);
        self::assertSame($journal, (int) $service->document($supplier, $id)['norm_reclassification']['journal_entry_id']);
        try {
            $posting->reverseManual($supplier, $journal, ['entry_date' => '2025-01-15', 'posted_by' => $this->userId]);
            self::fail('Před stornem musí účetní zápis odpojit od návrhu.');
        } catch (PostingException $error) {
            self::assertSame('stock_tax_compensation_in_use', $error->errorCode);
        }
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2026, '2026-01-01', '2026-12-31');
        $this->adjust($supplier, $first, $receipt, 20);
        self::assertSame(230.0, $tax->gather($supplier, 2025)['non_deductible_costs']);
        self::assertSame(30.0, $tax->gather($supplier, 2026)['non_deductible_costs']);
        $restored = $this->restoreSupplier($supplier);
        $check = $this->db->pdo()->prepare('SELECT x.assessment_id,x.norm_id,x.stock_item_id,r.journal_entry_id,d.id AS document_id
            FROM stock_tax_norm_allocations x
            JOIN stock_tax_norms n ON n.supplier_id=x.supplier_id AND n.id=x.norm_id AND n.stock_item_id=x.stock_item_id
            JOIN stock_tax_assessments a ON a.supplier_id=x.supplier_id AND a.id=x.assessment_id
            JOIN stock_documents d ON d.supplier_id=a.supplier_id AND d.id=a.stock_document_id
            JOIN stock_tax_norm_reclassifications r ON r.supplier_id=a.supplier_id AND r.assessment_id=a.id
            JOIN journal_entries e ON e.supplier_id=r.supplier_id AND e.id=r.journal_entry_id
            WHERE x.supplier_id=? ORDER BY x.id');
        $check->execute([$restored]);
        $rows = $check->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(2, $rows);
        self::assertNotSame($assessment, (int) $rows[0]['assessment_id']);
        self::assertNotSame($journal, (int) $rows[0]['journal_entry_id']);
        self::assertSame(230.0, $tax->gather($restored, 2025)['non_deductible_costs']);
        self::assertSame(30.0, $tax->gather($restored, 2026)['non_deductible_costs']);
    }

    public function testSection77UsesOnlyTheUncoveredQuantityOfEachCard(): void
    {
        $supplier = $this->company();
        $warehouse = $this->warehouse($supplier);
        $first = $this->item($supplier, 'NORM-VAT-1');
        $second = $this->item($supplier, 'NORM-VAT-2');
        $register = $this->container->get(StockTaxRegister::class);
        $allocations = [];
        $invoiceLines = [];
        foreach ([$first => '4', $second => '1'] as $item => $qty) {
            $this->receiveStock($supplier, $warehouse, $item, '10', 100, '2025-01-10');
            $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2025-01-10']);
            $this->db->pdo()->prepare("UPDATE purchase_invoices SET tax_date='2025-01-10' WHERE id=?")->execute([$invoice]);
            $invoiceLines[$item] = $this->purchaseInvoiceItem($invoice, $item, '10', 100);
            $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET vat_classification_code='40' WHERE id=?")->execute([$invoiceLines[$item]]);
            $norm = $register->createNorm($supplier, ['entry_date' => '2025-01-01', 'warehouse_id' => $warehouse, 'stock_item_id' => $item,
                'limit_qty' => $qty, 'reason' => 'Norma z doloženého měření', 'evidence_ref' => 'N-2025'], $this->userId);
            $allocations[] = ['norm_id' => $norm, 'qty' => $qty];
        }
        $document = $this->issueDocument($supplier, $warehouse, [['stock_item_id' => $first, 'qty' => '4'], ['stock_item_id' => $second, 'qty' => '4']], true);
        $id = (int) $document['id'];
        $service = $this->container->get(StockTaxAssessmentService::class);
        $input = ['accounting_revision' => (int) $document['accounting_revision'], 'income_treatment' => 'approved_norm', 'norm_allocations' => $allocations,
            'reason' => 'Přirozený úbytek', 'evidence_ref' => 'INV-2', 'vat_treatment' => 'section77', 'vat_on' => '2025-01-15',
            'vat_expense_account' => '549', 'vat_expense_deductible' => false,
            'protocol' => ['cause' => 'Sesychání a ztráta', 'procedure' => 'Vážení', 'place' => 'Sklad', 'disposition' => 'Vyřazení',
                'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'INV-2', 'performed_on' => '2025-01-15', 'time' => '09:45']];
        $source = static fn (int $line): array => ['purchase_invoice_item_id' => $line, 'stock_qty' => '3', 'evidence_ref' => 'PF-2025'];
        try {
            $service->previewVat($supplier, $id, $input + ['vat_sources' => [$source($invoiceLines[$first])]]);
            self::fail('Množství nad normu nelze převést na původ jiné karty.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_vat_origin_exceeded', $error->errorCode);
        }
        $input['vat_sources'] = [$source($invoiceLines[$second])];
        self::assertSame('63.00', $service->previewVat($supplier, $id, $input)['vat_amount']);
        $service->approve($supplier, $id, $input, $this->userId);
        $assessment = $service->document($supplier, $id)['history'][0];
        self::assertSame('300.00', $assessment['nondeductible']);
        self::assertSame('63.00', $assessment['vat_amount']);
        self::assertSame('3.000', $assessment['vat_sources'][0]['stock_qty']);
        self::assertSame(363.0, $this->container->get(NonDeductibleCostsService::class)->sum($supplier, '2025-01-01', '2025-12-31'));
    }

    public function testGiftReviewUsesDocumentedValueAndPreservesOriginalPeriod(): void
    {
        $supplier = $this->company();
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'PROMO');
        $receipt = $this->receiveStock($supplier, $warehouse, $item, '10', 490, '2025-01-10');
        $document = $this->issueDocument($supplier, $warehouse, [['stock_item_id' => $item, 'qty' => '1']], false);
        $service = $this->container->get(StockTaxAssessmentService::class);
        $tax = $this->container->get(DppoReturnDataProvider::class);
        $id = (int) $document['id'];
        $assessment = $service->approve($supplier, $id, ['accounting_revision' => (int) $document['accounting_revision'],
            'income_treatment' => 'promotional_gift', 'gift_requirements_confirmed' => true,
            'reason' => 'Označený reklamní předmět', 'evidence_ref' => 'DAR-1', 'vat_treatment' => 'not_applicable',
            'gift_vat_basis' => 'economic_gift', 'gift_vat_ref' => 'DAR-DPH-1'], $this->userId);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2026, '2026-01-01', '2026-12-31');
        $this->adjust($supplier, $item, $receipt, 510);
        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame(1, $costs->stockGiftThresholdChanges($supplier, '2026-01-01', '2026-12-31'));
        self::assertSame(1, $this->container->get(StockVatEvidenceCheck::class)->inspect($supplier, '2026-01-01', '2026-12-31', false, 0)['pending_gifts']);
        self::assertSame(20.0, $tax->gather($supplier, 2026)['non_deductible_costs']);
        self::assertSame([$id], array_map('intval', array_column($service->documents($supplier, '2026-01-01', '2026-12-31', 0, true)['rows'], 'id')));
        $snapshot = $service->document($supplier, $id)['gift_revaluations'][0];
        self::assertSame('490.00', $snapshot['previous_unit_value']);
        self::assertSame('510.00', $snapshot['book_unit_value']);
        self::assertTrue($snapshot['prior_period']);
        $review = $this->container->get(StockTaxGiftReview::class);
        $input = ['revaluation_on' => $snapshot['revaluation_on'], 'revaluation_amount' => $snapshot['revaluation_amount'],
            'unit_value' => '500.00', 'reason' => 'Hodnota bez DPH doložena původní cenou a rozpisem nákladů', 'evidence_ref' => 'DAR-NET-1',
            'vat_followup' => 'DPH ověřena dle zápisu DPH-1', 'prior_period_ref' => 'Posouzení roku 2025 v dokladu DAN-1'];
        $reviewId = $review->record($supplier, $assessment, $input, $this->userId);
        self::assertSame($reviewId, $review->record($supplier, $assessment, $input, $this->userId));
        self::assertSame(0, $costs->stockGiftThresholdChanges($supplier, '2026-01-01', '2026-12-31'));
        self::assertSame(0.0, $tax->gather($supplier, 2025)['non_deductible_costs']);
        self::assertSame(0.0, $tax->gather($supplier, 2026)['non_deductible_costs']);
        self::assertSame('economic_gift', $service->document($supplier, $id)['history'][0]['proof']['gift_vat_basis']);
        $restored = $this->restoreSupplier($supplier);
        $check = $this->db->pdo()->prepare('SELECT r.assessment_id FROM stock_tax_gift_reviews r
            JOIN stock_tax_assessments a ON a.supplier_id=r.supplier_id AND a.id=r.assessment_id WHERE r.supplier_id=?');
        $check->execute([$restored]);
        self::assertGreaterThan(0, (int) $check->fetchColumn());
        self::assertSame(0, $costs->stockGiftThresholdChanges($restored, '2026-01-01', '2026-12-31'));
        self::assertSame(0.0, $tax->gather($restored, 2026)['non_deductible_costs']);
    }

    public function testGiftOriginallyAboveLimitCanBeReviewedAfterPriceReduction(): void
    {
        $supplier = $this->company();
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'PROMO-R');
        $receipt = $this->receiveStock($supplier, $warehouse, $item, '10', 510, '2025-01-10');
        $document = $this->issueDocument($supplier, $warehouse, [['stock_item_id' => $item, 'qty' => '1']], false);
        $service = $this->container->get(StockTaxAssessmentService::class);
        $id = (int) $document['id'];
        $assessment = $service->approve($supplier, $id, ['accounting_revision' => (int) $document['accounting_revision'],
            'income_treatment' => 'nondeductible', 'gift_above_limit' => true, 'gift_requirements_confirmed' => true,
            'reason' => 'Označený reklamní předmět nad limitem', 'evidence_ref' => 'DAR-2', 'vat_treatment' => 'not_applicable',
            'gift_vat_basis' => 'no_deduction', 'gift_vat_ref' => 'DAR-DPH-2'], $this->userId);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2026, '2026-01-01', '2026-12-31');
        $this->adjust($supplier, $item, $receipt, 500);
        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame(1, $costs->stockGiftThresholdChanges($supplier, '2026-01-01', '2026-12-31'));
        $snapshot = $service->document($supplier, $id)['gift_revaluations'][0];
        self::assertSame('500.00', $snapshot['book_unit_value']);
        self::assertFalse($snapshot['threshold_exceeded']);
        $review = $this->container->get(StockTaxGiftReview::class);
        $review->record($supplier, $assessment, ['revaluation_on' => $snapshot['revaluation_on'], 'revaluation_amount' => $snapshot['revaluation_amount'],
            'unit_value' => '500.00', 'reason' => 'Nově doloženo 500 Kč bez DPH', 'evidence_ref' => 'DAR-NET-2',
            'prior_period_ref' => 'Posouzení roku 2025 v dokladu DAN-2'], $this->userId);
        self::assertSame(0, $costs->stockGiftThresholdChanges($supplier, '2026-01-01', '2026-12-31'));
        self::assertSame(510.0, $costs->sum($supplier, '2025-01-01', '2025-12-31'));
        self::assertSame(0.0, $costs->sum($supplier, '2026-01-01', '2026-12-31'));
    }

    private function restoreSupplier(int $supplier): int
    {
        $archive = $this->container->get(ArchiveService::class);
        $meta = $archive->export($supplier, $this->userId);
        $path = $archive->filePath($supplier, $meta);
        try {
            $result = $this->container->get(ArchiveRestoreService::class)->restore($path);
            $restored = (int) $result['new_supplier_id'];
            $this->supplierIds[] = $restored;
            return $restored;
        } finally {
            unlink($path);
        }
    }

    private function company(): int
    {
        $supplier = $this->createSupplier('double_entry');
        $this->db->pdo()->prepare("UPDATE supplier SET default_currency_id=?,accounting_enabled=1,stock_method='A',stock_a_tax=1,stock_a_settlements=1 WHERE id=?")
            ->execute([$this->currencyIdFor($supplier), $supplier]);
        $this->db->pdo()->prepare("INSERT INTO stock_accounting_methods (supplier_id,starts_on,method) VALUES (?,'2025-01-01','A')")->execute([$supplier]);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2025, '2025-01-01', '2025-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, '2025-01-01');
        return $supplier;
    }

    private function issueDocument(int $supplier, int $warehouse, array $lines, bool $inventory): array
    {
        $draft = $this->documents->create($supplier, ['doc_type' => 'issue', 'origin' => $inventory ? 'inventory' : 'manual',
            'warehouse_id' => $warehouse, 'doc_date' => '2025-01-15', 'description' => $inventory ? 'Inventura' : 'Reklamní předmět',
            'accounting_purpose' => $inventory ? null : 'donation', 'lines' => $lines], $this->userId);
        return $this->documents->post($supplier, (int) $draft['id'], $this->userId);
    }

    private function adjust(int $supplier, int $item, array $receipt, int $price): void
    {
        $date = '2026-02-01';
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => $date, 'due_date' => '2026-02-21']);
        $invoiceItem = $this->purchaseInvoiceItem($invoice, $item, '10', $price);
        $this->db->pdo()->prepare('UPDATE purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id=p.id
            SET p.total_without_vat=i.total_without_vat,p.total_vat=i.total_vat,p.total_with_vat=i.total_with_vat WHERE p.supplier_id=? AND p.id=?')->execute([$supplier, $invoice]);
        $posting = $this->container->get(PostingService::class);
        $posting->postDocument($supplier, 'purchase_invoice', $invoice, $posting->buildFromPurchaseInvoice($supplier, $invoice),
            ['entry_date' => $date, 'posted_by' => $this->userId]);
        $matching = $this->container->get(StockPurchaseMatchingService::class);
        $receiptId = (int) $receipt['lines'][0]['id'];
        $key = 'c2613412-12ab-00ef-aaaa-123456782026';
        try {
            $matching->create($supplier, $invoice, $invoiceItem, $receiptId, '10', false, $key, $this->userId, correctionDate: $date);
            self::fail('Párování vyžaduje potvrzený dopad.');
        } catch (StockException $error) {
            self::assertSame('stock_match_price_difference', $error->errorCode);
            $matching->create($supplier, $invoice, $invoiceItem, $receiptId, '10', true, $key, $this->userId,
                $error->details['difference'], $error->details['expected_impact'], $date);
        }
    }
}
