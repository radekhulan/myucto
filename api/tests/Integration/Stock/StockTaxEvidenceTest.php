<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Pair\JournalPairCorrectionService;
use MyInvoice\Service\Accounting\Pair\JournalPairException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Report\DphBookBuilder;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Service\Stock\StockAccountingFeatures;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\Tax\StockTaxAssessmentService;
use MyInvoice\Service\Stock\Tax\StockTaxRegister;
use MyInvoice\Service\Tax\Return\DpfoReturnDataProvider;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\NonDeductibleCostsService;

final class StockTaxEvidenceTest extends StockTestCase
{
    public function testApprovedCompensationReplacesDefault549AddbackAndProtectsUnderlyingDocuments(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '10');
        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame(1000.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        $entry = $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '378', 'side' => 'debit', 'amount' => '400.00'],
            ['account_code' => '648', 'side' => 'credit', 'amount' => '400.00'],
        ], ['entry_date' => '2099-01-14', 'description' => 'Předpis náhrady pojišťovny', 'posted_by' => $this->userId]);
        $service = $this->container->get(StockTaxAssessmentService::class);
        $payload = $this->assessment($issue, 'compensated') + ['compensation_entry_id' => $entry];
        $id = $service->approve($supplier, (int) $issue['id'], $payload, $this->userId);
        self::assertSame($id, $service->approve($supplier, (int) $issue['id'], $payload, $this->userId));
        self::assertSame(600.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        $off = array_fill_keys(StockAccountingFeatures::KEYS, false);
        try {
            StockAccountingFeatures::save($this->db->pdo(), $supplier, ['tax' => true] + $off, $off);
            self::fail('Aktivní daňové posouzení musí zůstat dostupné.');
        } catch (StockException $e) {
            self::assertSame('stock_method_active_tax', $e->errorCode);
        }
        $detail = $service->document($supplier, (int) $issue['id']);
        self::assertSame('600.00', $detail['history'][0]['nondeductible']);
        self::assertSame('400.00', $detail['history'][0]['compensation_amount']);
        self::assertSame('09:45', $detail['history'][0]['protocol']['time']);
        try {
            $this->documents->reverse($supplier, (int) $issue['id'], [], $this->userId);
            self::fail('Schválené posouzení musí zastavit přepočet i storno zdroje.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_assessment_active', $error->errorCode);
        }
        $service->cancel($supplier, $id, 'Oprava podkladů', $this->userId);
        self::assertSame(1000.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        $this->documents->reverse($supplier, (int) $issue['id'], [], $this->userId);
        self::assertSame(0.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
    }

    public function testAllowanceIsPostedAgainstSpecificStockAndCanBePartiallyReleased(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $register = $this->container->get(StockTaxRegister::class);
        $creation = [
            'kind' => 'create', 'entry_date' => '2099-01-12', 'request_key' => '11111111-2222-4333-8444-555555555555',
            'stock_item_id' => $item, 'warehouse_id' => $warehouse, 'estimated_value' => '3000',
            'reason' => 'Doložený pokles prodejní ceny', 'evidence_ref' => 'INV-2027',
        ];
        $id = $register->postAllowance($supplier, $creation, $this->userId);
        self::assertSame($id, $register->postAllowance($supplier, $creation, $this->userId));
        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame(2000.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        $release = [
            'kind' => 'release', 'entry_date' => '2099-02-01', 'request_key' => '12222222-2222-4333-8444-555555555555',
            'creation_id' => $id, 'amount' => '500', 'reason' => 'Částečné obnovení hodnoty', 'evidence_ref' => 'INV-2027-B',
        ];
        $register->postAllowance($supplier, $release, $this->userId);
        self::assertSame(1500.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        $result = $register->allowances($supplier, '2099-02-01');
        self::assertSame('1500.00', $result['creations'][0]['remaining_amount']);
        self::assertSame('500.00', $result['releases'][0]['amount']);
        self::assertSame(['qtyT' => 50000, 'valueC' => 500000], $this->level($supplier, $warehouse, $item));
    }

    public function testNormConsumptionIsBoundedAndReleasedByCancellation(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $f = $this->container->get(StockTaxRegister::class);
        $norm = $f->createNorm($supplier, [
            'entry_date' => '2099-01-01', 'stock_item_id' => $item, 'warehouse_id' => $warehouse,
            'limit_qty' => '3', 'reason' => 'Technicky doložená tolerance úbytku', 'evidence_ref' => 'N-2099',
        ], $this->userId);
        $a = $this->issue($supplier, $warehouse, $item, 'normal_loss', '2');
        $b = $this->issue($supplier, $warehouse, $item, 'normal_loss', '2');
        $service = $this->container->get(StockTaxAssessmentService::class);
        $first = $service->approve($supplier, (int) $a['id'], $this->assessment($a, 'approved_norm') + ['norm_id' => $norm], $this->userId);
        self::assertSame('1.000', $f->norms($supplier, '2099-01-12')[0]['remaining_qty']);
        try {
            $service->approve($supplier, (int) $b['id'], $this->assessment($b, 'approved_norm') + ['norm_id' => $norm], $this->userId);
            self::fail('Normu nelze překročit druhým výdejem.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_norm_exceeded', $error->errorCode);
        }
        $service->cancel($supplier, $first, 'Oprava inventury', $this->userId);
        $service->approve($supplier, (int) $b['id'], $this->assessment($b, 'approved_norm') + ['norm_id' => $norm], $this->userId);
        self::assertSame('1.000', $f->norms($supplier, '2099-01-12')[0]['remaining_qty']);
    }

    public function testSection77UsesDocumentedProportionalDeductionAndOnlyOneLine45(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2099-01-10']);
        $line = $this->purchaseInvoiceItem($invoice, $item, '10', 100);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET tax_date='2099-01-10',vat_deduction='proportional',vat_deduction_percent=60 WHERE id=?")->execute([$invoice]);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET vat_classification_code='40' WHERE id=?")->execute([$line]);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $ledger = $this->container->get(VatLedgerService::class);
        $source = $ledger->stockPurchaseDeductionRows($supplier, [$invoice]);
        self::assertArrayHasKey($line, $source);
        $claimed = number_format($source[$line]['deduction_vat_czk'] * .4, 2, '.', '');
        self::assertGreaterThan(0, (float) $claimed);
        $input = $this->assessment($issue, 'nondeductible');
        $input['vat_treatment'] = 'section77';
        $input['vat_on'] = '2099-02-04';
        $input['vat_sources'] = [['purchase_invoice_item_id' => $line, 'invoice_qty' => '4', 'stock_qty' => '4',
            'claimed_vat' => $claimed, 'deduction_until' => '2101-12-31', 'evidence_ref' => 'Protokol a rozpad původního odpočtu']];
        $approval = $this->container->get(StockTaxAssessmentService::class);
        $id = $approval->approve($supplier, (int) $issue['id'], $input, $this->userId);
        self::assertSame([], $ledger->stockSection77Corrections($supplier, '2099-01-01', '2099-01-31'));
        $records = $ledger->stockSection77Corrections($supplier, '2099-02-01', '2099-02-28');
        self::assertSame([$id], array_column($records, 'id'));
        self::assertSame('-' . $claimed, $records[0]['amount']);
        $book = $this->container->get(DphBookBuilder::class)->build($supplier, 2099, 2);
        $correction = array_find($book['sections'], static fn (array $section): bool => $section['key'] === '15.045');
        self::assertCount(1, $correction['rows']);
        self::assertSame(-(float) $claimed, $correction['rows'][0]['vat']);
        $return = $this->container->get(DphPriznaniBuilder::class)->build($supplier, 2099, 2);
        self::assertStringContainsString('odp_rez_nar="-' . (int) round((float) $claimed) . '"', $return['xml']);
        $approval->cancel($supplier, $id, 'Později doloženo', $this->userId);
        self::assertSame([], $ledger->stockSection77Corrections($supplier, '2099-02-01', '2099-02-28'));
    }

    public function testSection77OriginFollowsSavedInvoiceLineAndBlocksCancellation(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2099-01-10']);
        $line = $this->purchaseInvoiceItem($invoice, $item, '10', 100);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET tax_date='2099-01-10' WHERE id=?")->execute([$invoice]);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET vat_classification_code='40' WHERE id=?")->execute([$line]);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $source = $this->container->get(VatLedgerService::class)->stockPurchaseDeductionRows($supplier, [$invoice]);
        $claimed = number_format($source[$line]['deduction_vat_czk'] * .4, 2, '.', '');
        $input = $this->assessment($issue, 'nondeductible');
        $input['vat_treatment'] = 'section77';
        $input['vat_on'] = '2099-02-04';
        $input['vat_sources'] = [['purchase_invoice_item_id' => $line, 'invoice_qty' => '4', 'stock_qty' => '4',
            'claimed_vat' => $claimed, 'deduction_until' => '2101-12-31', 'evidence_ref' => 'Protokol k původnímu odpočtu']];
        $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], $input, $this->userId);

        $pdo = $this->db->pdo();
        $replacement = $this->purchaseInvoiceItem($invoice, $item, '10', 100);
        \MyInvoice\Service\PurchaseInvoice\PurchaseItemReferences::remap($pdo, $supplier, $invoice, [$line => $replacement]);
        $stmt = $pdo->prepare('SELECT purchase_invoice_item_id FROM stock_tax_vat_sources WHERE supplier_id = ?');
        $stmt->execute([$supplier]);
        self::assertSame([$replacement], array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));

        try {
            \MyInvoice\Service\PurchaseInvoice\PurchaseItemReferences::guardStockAcquisitionCancellation($pdo, $supplier, $invoice);
            self::fail('Zrušení faktury s uplatněným původem odpočtu prošlo.');
        } catch (\MyInvoice\Service\Accounting\PostingException $e) {
            self::assertSame('stock_tax_vat_origin_in_use', $e->errorCode);
        }
        try {
            \MyInvoice\Service\PurchaseInvoice\PurchaseItemReferences::guardReceipts($pdo, $supplier, [$replacement]);
            self::fail('Odebrání řádku s uplatněným původem odpočtu prošlo.');
        } catch (\MyInvoice\Service\PurchaseInvoice\PurchaseItemReferenceException) {
        }
    }

    public function testLaterRecoveryReducesOnlyTheLaterTaxBaseAndIsCappedByOriginalExclusion(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '10');
        $tax = $this->container->get(StockTaxAssessmentService::class);
        $assessment = $tax->approve($supplier, (int) $issue['id'], $this->assessment($issue, 'nondeductible'), $this->userId);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2100, '2100-01-01', '2100-12-31');
        $posting = $this->container->get(PostingService::class);
        $lines = [
            ['account_code' => '378', 'side' => 'debit', 'amount' => '1200.00'],
            ['account_code' => '648', 'side' => 'credit', 'amount' => '1200.00'],
        ];
        $entry = $posting->postDocument($supplier, 'manual', null, $lines, ['entry_date' => '2100-04-04', 'posted_by' => $this->userId]);
        $payload = ['journal_entry_id' => $entry, 'recovery_on' => '2100-04-04', 'prior_excluded_amount' => '1000', 'evidence_ref' => 'DP-2099, pojistná událost 22'];
        $recovery = $tax->approveRecovery($supplier, $assessment, $payload, $this->userId);
        self::assertSame($recovery, $tax->approveRecovery($supplier, $assessment, $payload, $this->userId));
        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame(1000.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        self::assertSame([], $costs->stockRecoveryAdjustments($supplier, '2099-01-01', '2099-12-31'));
        $items = $costs->stockRecoveryAdjustments($supplier, '2100-01-01', '2100-12-31');
        self::assertSame(1000.0, $items[0]['amount']);
        $dppo = (new DppoReturnCalculator())->compute(['vh' => 1200, 'stock_recovery_items' => $items], [], []);
        self::assertSame(1000.0, array_column($dppo['lines'], 'value', 'line')[140]);
        self::assertSame(200.0, array_column($dppo['lines'], 'value', 'line')[200]);
        $dpfo = $this->container->get(DpfoReturnDataProvider::class)->gather($supplier, 2100);
        self::assertSame(1000.0, $dpfo['s7_decrease']);
        self::assertSame(200.0, $dpfo['s7_base']);
        $secondEntry = $posting->postDocument($supplier, 'manual', null, $lines, ['entry_date' => '2100-04-05', 'posted_by' => $this->userId]);
        try {
            $tax->approveRecovery($supplier, $assessment, array_replace($payload, ['journal_entry_id' => $secondEntry, 'recovery_on' => '2100-04-05']), $this->userId);
            self::fail('Původní vyloučený náklad smí snížit pozdější základ jen jednou.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_recovery_limit_exceeded', $error->errorCode);
        }
        try {
            $tax->cancel($supplier, $assessment, 'Oprava původního posouzení', $this->userId);
            self::fail('Původní posouzení nelze zrušit se schválenou náhradou.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_recovery_in_use', $error->errorCode);
        }
        try {
            $this->container->get(JournalPairCorrectionService::class)->reversePairs($supplier, $entry, [1], []);
            self::fail('Párová oprava musí chránit schválenou náhradu.');
        } catch (JournalPairException $error) {
            self::assertSame('stock_tax_compensation_in_use', $error->errorCode);
        }
        $tax->cancelRecovery($supplier, $recovery, 'Oprava dokladu', $this->userId);
        self::assertSame([], $costs->stockRecoveryAdjustments($supplier, '2100-01-01', '2100-12-31'));
    }

    private function company(): array
    {
        $supplier = $this->createSupplier('double_entry');
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET stock_method='A',stock_a_tax=1 WHERE id=?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id,starts_on,method) VALUES (?,'2099-01-01','A')")->execute([$supplier]);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'TAX-EVIDENCE');
        $this->receiveStock($supplier, $warehouse, $item, '50', 100);
        return [$supplier, $warehouse, $item];
    }

    private function issue(int $supplier, int $warehouse, int $item, string $purpose, string $qty): array
    {
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'warehouse_id' => $warehouse, 'doc_date' => '2099-01-12',
            'accounting_purpose' => $purpose, 'description' => 'Posouzení skutečného případu',
            'lines' => [['stock_item_id' => $item, 'qty' => $qty]],
        ], $this->userId);
        return $this->documents->post($supplier, (int) $draft['id'], $this->userId);
    }

    private function assessment(array $issue, string $treatment): array
    {
        return [
            'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => $treatment, 'vat_treatment' => 'not_applicable',
            'reason' => 'Schválené závěry k případu', 'evidence_ref' => 'DÚ-2099-001',
            'protocol' => ['cause' => 'Zjištění při inventuře', 'procedure' => 'Fyzické ověření', 'place' => 'Sklad 1',
                'disposition' => 'Vyřazeno z evidence', 'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'P-2099-001',
                'performed_on' => '2099-01-12', 'time' => '09:45'],
        ];
    }
}
