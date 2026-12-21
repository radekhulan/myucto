<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Pair\JournalPairCorrectionService;
use MyInvoice\Service\Accounting\Pair\JournalPairException;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Vat\VatClearingService;
use MyInvoice\Service\Report\DphBookBuilder;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\VatCrossCheckService;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Service\Stock\StockAccountingFeatures;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\Tax\StockTaxAssessmentService;
use MyInvoice\Service\Stock\Tax\StockTaxRegister;
use MyInvoice\Service\Stock\Tax\StockTaxVatReview;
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
            StockAccountingFeatures::save($this->db->pdo(), $supplier, ['tax' => true] + $off, $off, '2099-01-01', null);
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

    public function testInventoryNormCoversOnlyProvenQuantityAndPreservesShortageProtocol(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $register = $this->container->get(StockTaxRegister::class);
        $norm = $register->createNorm($supplier, [
            'entry_date' => '2099-01-01', 'stock_item_id' => $item, 'warehouse_id' => $warehouse,
            'limit_qty' => '3', 'reason' => 'Prokázané sesychání podle měření', 'evidence_ref' => 'N-2099',
        ], $this->userId);
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'origin' => 'inventory', 'warehouse_id' => $warehouse, 'doc_date' => '2099-01-12',
            'description' => 'Inventurní rozdíl', 'lines' => [['stock_item_id' => $item, 'qty' => '5']],
        ], $this->userId);
        $issue = $this->documents->post($supplier, $draft['id'], $this->userId);
        $service = $this->container->get(StockTaxAssessmentService::class);
        $input = $this->assessment($issue, 'approved_norm') + ['norm_id' => $norm, 'norm_qty' => '3'];
        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame(500.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        $id = $service->approve($supplier, $draft['id'], $input, $this->userId);
        self::assertSame(200.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        $doc = $service->document($supplier, $draft['id']);
        self::assertSame('shortage', $doc['purpose']);
        self::assertSame('inventory', $doc['origin']);
        self::assertSame('0.000', $doc['matching_norms'][0]['remaining_qty']);
        self::assertNotEmpty($doc['history'][0]['protocol']);
        $service->cancel($supplier, $id, 'Oprava inventury', $this->userId);
        self::assertSame(500.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        self::assertSame('3.000', $service->document($supplier, $draft['id'])['matching_norms'][0]['remaining_qty']);
        $manual = $this->issue($supplier, $warehouse, $item, 'shortage', '5');
        $this->expectException(StockException::class);
        $service->approve($supplier, $manual['id'], $this->assessment($manual, 'approved_norm') + ['norm_id' => $norm, 'norm_qty' => '3'], $this->userId);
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
        $this->db->pdo()->prepare("INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, '2099-01-01', 'single')")
            ->execute([$supplier]);
        $accounts = $this->container->get(ChartOfAccountsRepository::class);
        $chart = $accounts->codeToIdMap($supplier, '2099-02-04');
        $accounts->insert($supplier, ['account_code' => '549.456', 'name' => 'Vyrovnání odpočtu',
            'account_type' => 'expense', 'normal_side' => 'debit', 'parent_id' => $chart[549]['id']]);
        $accounts->insert($supplier, ['account_code' => '343.456', 'name' => 'Vstupní DPH',
            'account_type' => $chart[343]['account_type'], 'normal_side' => 'debit', 'parent_id' => $chart[343]['id']]);
        $this->container->get(PostingRuleRepository::class)->upsertOverride($supplier, 'invoice.vat.input', '343.456', '321', 'Vstupní DPH');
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
        self::assertSame($claimed, $approval->previewVat($supplier, (int) $issue['id'], $input)['vat_amount']);
        try {
            $approval->approve($supplier, (int) $issue['id'], $input + ['vat_expense_account' => '549.456'], $this->userId);
            self::fail('Rozdíl mezi datem v protokolu a dnem zjištění pro DPH vyžaduje zdůvodnění.');
        } catch (StockException $e) {
            self::assertSame('stock_tax_vat_date_reason', $e->errorCode);
        }
        $input['vat_date_reason'] = ' Inventarizace více skladů byla vyhodnocena až po přepočtu. ';
        foreach ([null, '343.456', '549'] as $invalidAccount) {
            try {
                $approval->approve($supplier, (int) $issue['id'], $input + ['vat_expense_account' => $invalidAccount], $this->userId);
                self::fail('Vyrovnání §77 vyžaduje zvolený nákladový účet.');
            } catch (StockException $e) {
                self::assertSame('stock_tax_vat_expense_account', $e->errorCode);
            }
        }
        self::assertSame([], $approval->document($supplier, (int) $issue['id'])['history']);
        $input['vat_expense_account'] = '549.456';
        $id = $approval->approve($supplier, (int) $issue['id'], $input, $this->userId);
        self::assertSame($id, $approval->approve($supplier, (int) $issue['id'], $input, $this->userId));
        $approved = $approval->document($supplier, (int) $issue['id'])['history'][0];
        self::assertSame('Inventarizace více skladů byla vyhodnocena až po přepočtu.', $approved['proof']['vat_date_reason']);
        self::assertSame('2099-01-12', $approved['protocol']['performed_on']);
        self::assertSame('2099-02-04', $approved['vat_on']);
        $journal = (int) $approved['vat_journal_entry_id'];
        $query = $this->db->pdo()->prepare("SELECT CONCAT(a.account_code, ':', l.side), SUM(l.amount)
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND e.id = ? AND e.source_type = 'stock_tax_vat' AND e.source_id = ? AND e.entry_date = '2099-02-04'
                AND l.pair_no = 1
            GROUP BY a.account_code, l.side ORDER BY a.account_code");
        $query->execute([$supplier, $journal, $id]);
        self::assertSame(['343.456:credit' => $claimed, '549.456:debit' => $claimed], $query->fetchAll(\PDO::FETCH_KEY_PAIR));
        try {
            $this->container->get(PostingService::class)->reverse($supplier, $journal, ['entry_date' => '2099-02-04']);
            self::fail('Vyrovnání §77 se stornuje z posouzení zásob.');
        } catch (PostingException $e) {
            self::assertSame('stock_posting_managed', $e->errorCode);
        }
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
        self::assertSame((float) $claimed, $return['summary']['accounting_vat_net']);
        $crossCheck = $this->container->get(VatCrossCheckService::class);
        self::assertSame([], $crossCheck->checkAccountBalanceVsReturn($supplier, 2099, 2));
        $clearing = $this->container->get(VatClearingService::class);
        $preview = $clearing->preview($supplier, 2099, 2, 'monthly');
        self::assertSame(-(float) $claimed, $preview['input_vat']);
        self::assertSame((float) $claimed, $preview['settlement']);
        $cleared = $clearing->postForPeriod($supplier, 2099, 2, ['period_type' => 'monthly', 'posted_by' => $this->userId]);
        self::assertSame(VatClearingService::STATUS_POSTED, $cleared['status']);
        $settlement = $this->db->pdo()->prepare("SELECT SUM(l.amount)
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND a.account_code = '343.900' AND l.side = 'credit'");
        $settlement->execute([$supplier, $cleared['entry_id']]);
        self::assertSame($claimed, $settlement->fetchColumn());
        try {
            $approval->cancel($supplier, $id, 'Později doloženo', $this->userId, false);
            self::fail('Storno vyrovnání §77 vyžaduje právo účtovat.');
        } catch (StockException $e) {
            self::assertSame('forbidden', $e->errorCode);
        }
        $approval->cancel($supplier, $id, 'Později doloženo', $this->userId);
        self::assertSame([], $ledger->stockSection77Corrections($supplier, '2099-02-01', '2099-02-28'));
        self::assertSame(0.0, $clearing->preview($supplier, 2099, 2, 'monthly')['settlement']);
        self::assertSame(VatClearingService::STATUS_DELETED_ZERO,
            $clearing->postForPeriod($supplier, 2099, 2, ['period_type' => 'monthly', 'posted_by' => $this->userId])['status']);
        self::assertSame([], $crossCheck->checkAccountBalanceVsReturn($supplier, 2099, 2));
    }

    public function testSection77ReviewLinksPostedEntryInLockedPeriodWithoutChangingIt(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2099-01-10']);
        $line = $this->purchaseInvoiceItem($invoice, $item, '10', 100);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE purchase_invoices SET tax_date='2099-01-10' WHERE id=?")->execute([$invoice]);
        $pdo->prepare("UPDATE purchase_invoice_items SET vat_classification_code='40' WHERE id=?")->execute([$line]);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $input = $this->assessment($issue, 'nondeductible');
        $input['vat_treatment'] = 'section77';
        $input['vat_on'] = '2099-02-04';
        $input['protocol']['performed_on'] = $input['vat_on'];
        $assessment = $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], $input + [
            'vat_expense_account' => '549',
            'vat_sources' => [['purchase_invoice_item_id' => $line, 'stock_qty' => '4', 'evidence_ref' => 'INV-01']],
        ], $this->userId);
        $return = $this->container->get(DphPriznaniBuilder::class)->build($supplier, 2099, 2);
        $submissions = $this->container->get(TaxSubmissionRepository::class);
        $submission = $submissions->archive($supplier, 'dphdp3', 2099, 2, null, $return['xml'], $return['summary'], 'passed', [], $this->userId);
        $submissions->markSubmitted($submission, $supplier, '2099-03-20 12:00:00', 'EPO-2099', $this->userId);
        $posting = $this->container->get(PostingService::class);
        $journal = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '343', 'side' => 'debit', 'amount' => '84.00'],
            ['account_code' => '549', 'side' => 'credit', 'amount' => '84.00'],
        ], ['entry_date' => '2099-04-04', 'posted_by' => $this->userId]);
        $entry = $pdo->prepare('SELECT * FROM journal_entries WHERE supplier_id=? AND id=?');
        $entry->execute([$supplier, $journal]);
        $original = $entry->fetch(\PDO::FETCH_ASSOC);
        $this->container->get(AccountingSupplierSettingsRepository::class)->setLockedUntil($supplier, '2099-04-30');

        $reviews = $this->container->get(StockTaxVatReview::class);
        $review = $reviews->record($supplier, $assessment, [
            'reviewed_on' => '2099-04-04', 'reason' => 'Doložen nález všech čtyř kusů', 'evidence_ref' => 'NALEZ-01',
        ], $this->userId);
        self::assertSame($review, $reviews->record($supplier, $assessment, ['journal_entry_id' => $journal], $this->userId));
        $entry->execute([$supplier, $journal]);
        self::assertSame($original, $entry->fetch(\PDO::FETCH_ASSOC));
        $ledger = $this->container->get(VatLedgerService::class);
        self::assertSame('84.00', $ledger->stockSection77Restorations($supplier, [$review])[$review]['approved_amount']);
        self::assertSame([], $ledger->stockSection77Corrections($supplier, '2099-04-01', '2099-04-30'));
    }

    public function testLegacySection77AssessmentKeepsItsReportingWithoutCreatingJournalEntries(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO stock_tax_assessments (supplier_id, stock_document_id, accounting_revision, expense_on, purpose,
            book_cost, nondeductible, income_treatment, request_hash, vat_treatment, vat_on, vat_amount, proof, document_snapshot, approved_by)
            VALUES (?, ?, ?, ?, 'shortage', 400, 400, 'nondeductible', ?, 'section77', '2099-02-04', 50.40, '{}', '{}', ?)")
            ->execute([$supplier, $issue['id'], $issue['accounting_revision'], $issue['doc_date'], str_repeat('5', 64), $this->userId]);
        $id = (int) $pdo->lastInsertId();
        $return = $this->container->get(DphPriznaniBuilder::class)->build($supplier, 2099, 2);
        self::assertStringContainsString('odp_rez_nar="-50"', $return['xml']);
        self::assertSame(0.0, $return['summary']['accounting_vat_net']);
        self::assertSame(0.0, $this->container->get(VatClearingService::class)->preview($supplier, 2099, 2, 'monthly')['settlement']);
        $this->container->get(StockTaxAssessmentService::class)->cancel($supplier, $id, 'Oprava staršího posouzení', $this->userId, false);
        $journal = $pdo->prepare("SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ? AND source_type = 'stock_tax_vat'");
        $journal->execute([$supplier]);
        self::assertSame(0, (int) $journal->fetchColumn());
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
        $input['vat_expense_account'] = '549';
        $input['vat_on'] = '2099-02-04';
        $input['protocol']['performed_on'] = $input['vat_on'];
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
