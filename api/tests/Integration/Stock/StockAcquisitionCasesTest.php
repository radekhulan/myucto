<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Archive\ArchiveRestoreService;
use MyInvoice\Service\Accounting\Archive\ArchiveService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\StockAccountingReconciliation;
use MyInvoice\Service\Accounting\Pair\JournalPairCorrectionService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockAccountingMethodSettings;
use MyInvoice\Service\Stock\StockAcquisitionCases;
use MyInvoice\Service\Stock\StockDocumentService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockPurchaseMatchingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;

final class StockAcquisitionCasesTest extends StockTestCase
{
    use IsolatedSupplierTrait;

    public function testManualEntryAndReversalOnlyRemainInTheReviewUntilReversalDate(): void
    {
        [$supplier] = $this->company();
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($supplier, 2098);
        $report = $this->container->get(StockAccountingReconciliation::class);
        $posting = $this->container->get(PostingService::class);
        $id = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '131', 'side' => 'debit', 'amount' => 80],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 80],
        ], ['entry_date' => '2098-01-05', 'posted_by' => $this->userId, 'description' => 'Původní ruční zápis']);
        $posting->reverseManual($supplier, $id, ['entry_date' => '2098-01-06', 'posted_by' => $this->userId]);
        self::assertCount(1, $report->report($supplier, $period, '2098-01-05')['items']);
        $after = $report->report($supplier, $period, '2098-01-06');
        self::assertSame([], $after['pending']);
        self::assertSame([], $after['items']);
        self::assertNull($after['review_fingerprint']);
    }

    public function testTransitionDoesNotStrandUnbilledReceiptsInEitherOrder(): void
    {
        foreach ([true, false] as $transitionFirst) {
            [$supplier, $warehouse, $card, , $cases] = $this->company();
            $receipt = $this->receiveStock($supplier, $warehouse, $card, '10.000', 100, '2098-12-12');
            $settings = $this->container->get(StockAccountingMethodSettings::class);
            $draft = fn () => $cases->createDraft($supplier, 'unbilled', (int) $receipt['lines'][0]['id'], '2098-12-31', null,
                'Doložená dodávka', null, null, $this->userId);
            if ($transitionFirst) {
                $this->db->pdo()->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2099-01-01', 'B')")
                    ->execute([$supplier]);
            } else {
                $draft();
            }
            try {
                $transitionFirst ? $draft() : $settings->preview($supplier, '2099-01-01', 'B');
                self::fail('Přechod na B nesmí zabránit vypořádání dodávky.');
            } catch (StockException $e) {
                self::assertSame($transitionFirst ? 'stock_method_planned_b' : 'stock_method_active_settlements', $e->errorCode);
            }
        }
    }

    public function testTransitIsReleasedByTwoPhysicalReceiptsInNextYear(): void
    {
        [$supplier, $warehouse, $card, $vendor, $service] = $this->company();
        [$invoice, $item] = $this->bookedPurchase($supplier, $vendor, $card, '2098-12-10', 100, 100);
        $receive = fn (string $date, string $quantity): array => $this->documents->post($supplier, $this->receipts->createReceipt(
            $supplier, $invoice, ['warehouse_id' => $warehouse, 'doc_date' => $date,
                'lines' => [['purchase_invoice_item_id' => $item, 'quantity' => $quantity]]], $this->userId,
        )['id'], $this->userId);
        $receive('2098-12-15', '60');
        $reconciliation = $this->container->get(StockAccountingReconciliation::class);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $oldYear = $periods->findByYear($supplier, 2098);
        self::assertEquals([131 => 4000], $reconciliation->report($supplier, $oldYear, '2098-12-31')['pending']);
        $plan = $service->quote($supplier, 'transit', $item, '2098-12-31');
        self::assertSame('40.000', $plan['quantity']);
        self::assertSame('4000.00', $plan['amount']);
        $case = $service->createDraft($supplier, 'transit', $item, '2098-12-31', null, 'Přepravní doklad 10', '2099-01-21', null, $this->userId);
        $case = $service->confirm($supplier, (int) $case['id'], null, $this->userId);
        self::assertSame('confirmed', $case['status']);
        $before = $service->detail($supplier, (int) $case['id'], '2098-12-31');
        self::assertSame(['131:credit' => '4000.00', '139:debit' => '4000.00'], $this->entry($supplier, (int) $before['events'][0]['journal_entry_id']));
        self::assertSame([], $before['release_candidates']);
        $yearEnd = $reconciliation->report($supplier, $oldYear, '2098-12-31');
        self::assertSame([], $yearEnd['pending']);
        self::assertSame([], $yearEnd['items']);

        $first = $receive('2099-01-20', '25');
        try {
            $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
                ['account_code' => '131', 'side' => 'debit', 'amount' => 2500],
                ['account_code' => '139', 'side' => 'credit', 'amount' => 2500],
            ], ['entry_date' => '2099-01-20', 'description' => 'Duplicitní ruční uvolnění', 'posted_by' => $this->userId]);
            self::fail('Případ s otevřeným pořízením musí blokovat ruční uvolnění i v dalším roce.');
        } catch (PostingException $e) {
            self::assertSame('stock_acquisition_case_conflict', $e->errorCode);
        }
        $release = $service->release($supplier, (int) $case['id'], 'receipt', (int) $first['lines'][0]['id'], '2099-01-20', $this->userId);
        self::assertSame(['131:debit' => '2500.00', '139:credit' => '2500.00'], $this->entry($supplier, $release['journal_entry_id']));
        $later = $service->overview($supplier, '2099-01-21', 1);
        self::assertSame('1500.00', $later['cases']['items'][0]['remaining_amount']);
        self::assertSame([], $reconciliation->report($supplier, $periods->findByYear($supplier, 2099), '2099-01-21')['items']);
        self::assertSame('15.000', $later['cases']['items'][0]['remaining_quantity']);
        self::assertSame('4000.00', $service->overview($supplier, '2098-12-31', 1)['cases']['items'][0]['remaining_amount']);

        $last = $receive('2099-01-22', '15');
        $release2 = $service->release($supplier, (int) $case['id'], 'receipt', (int) $last['lines'][0]['id'], '2099-01-22', $this->userId);
        self::assertSame(['131:debit' => '1500.00', '139:credit' => '1500.00'], $this->entry($supplier, $release2['journal_entry_id']));
        self::assertSame('0.00', $service->overview($supplier, '2099-01-22', 1)['cases']['items'][0]['remaining_amount']);
        self::assertSame(['qtyT' => 100000, 'valueC' => 1000000], $this->level($supplier, $warehouse, $card));
        try {
            $service->release($supplier, (int) $case['id'], 'receipt', (int) $last['lines'][0]['id'], '2099-01-22', $this->userId);
            self::fail('Příjemku nelze použít k uvolnění podruhé.');
        } catch (StockException $e) {
            self::assertSame('stock_acquisition_ineligible', $e->errorCode);
        }
    }

    public function testUnbilledUsesOriginalReceiptCostAndAdoptsOneExactManualEntry(): void
    {
        [$supplier, $warehouse, $card, $vendor, $service] = $this->company();
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '10.000', 100, '2098-12-12');
        $this->documents->post($supplier, $this->documents->create($supplier, [
            'doc_type' => 'issue', 'doc_date' => '2098-12-20', 'description' => 'Výdej části dodávky',
            'warehouse_id' => $warehouse, 'accounting_purpose' => 'sale',
            'lines' => [['stock_item_id' => $card, 'qty' => '6.000']],
        ], $this->userId)['id'], $this->userId);
        $line = (int) $receipt['lines'][0]['id'];
        $posting = $this->container->get(PostingService::class);
        $entry = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '131', 'side' => 'debit', 'amount' => 1000],
            ['account_code' => '389', 'side' => 'credit', 'amount' => 1000],
        ], ['entry_date' => '2098-12-31', 'description' => 'Doložený dohad', 'posted_by' => $this->userId]);
        $plan = $service->quote($supplier, 'unbilled', $line, '2098-12-31');
        self::assertSame('1000.00', $plan['amount']);
        self::assertTrue($plan['conflicts'][0]['adoptable']);
        $case = $service->createDraft($supplier, 'unbilled', $line, '2098-12-31', null, 'Dodací list DF-1', null, null, $this->userId);
        $caseId = (int) $case['id'];
        try {
            $service->confirm($supplier, $caseId, null, $this->userId);
            self::fail('Existující odpovídající dohad nelze zdvojit.');
        } catch (StockException $e) {
            self::assertSame('stock_acquisition_case_conflict', $e->errorCode);
        }
        try {
            $service->confirm($supplier, $caseId, $entry + 1, $this->userId);
            self::fail('Na případ lze připojit jen doložený, odpovídající zápis.');
        } catch (StockException $e) {
            self::assertSame('stock_acquisition_case_conflict', $e->errorCode);
        }
        $service->confirm($supplier, $caseId, $entry, $this->userId);
        self::assertSame($entry, (int) $service->detail($supplier, $caseId, '2098-12-31')['events'][0]['journal_entry_id']);
        try {
            $posting->reverseManual($supplier, $entry);
            self::fail('Vlastněný ruční zápis může stornovat pouze služba případu.');
        } catch (PostingException $e) {
            self::assertSame('stock_acquisition_case_managed', $e->errorCode);
        }
        self::assertSame(['qtyT' => 4000, 'valueC' => 40000], $this->level($supplier, $warehouse, $card));

        [$invoice, $item] = $this->bookedPurchase($supplier, $vendor, $card, '2099-01-10', 3, 100);
        $match = $this->container->get(StockPurchaseMatchingService::class)->create(
            $supplier, $invoice, $item, $line, '3', false, '00000000-0000-4000-8000-012345678901', $this->userId,
        );
        $release = $service->release($supplier, $caseId, 'match', (int) $match['id'], '2099-01-10', $this->userId);
        self::assertSame(['131:credit' => '300.00', '389:debit' => '300.00'], $this->entry($supplier, $release['journal_entry_id']));
        self::assertSame('700.00', $service->overview($supplier, '2099-01-11', 1)['cases']['items'][0]['remaining_amount']);
        $period = $this->container->get(AccountingPeriodRepository::class)->findByYear($supplier, 2099);
        $report = $this->container->get(StockAccountingReconciliation::class);
        self::assertSame([], $report->report($supplier, $period, '2099-01-11')['items']);
        $service->cancel($supplier, $caseId, $release['id'], '2099-01-12', $this->userId);
        self::assertSame('700.00', $service->overview($supplier, '2099-01-11', 1)['cases']['items'][0]['remaining_amount']);
        self::assertSame('1000.00', $service->overview($supplier, '2099-01-12', 1)['cases']['items'][0]['remaining_amount']);
    }

    public function testJournalPairCorrectionCannotChangeAdoptedAcquisitionOrCreateDuplicate(): void
    {
        [$supplier, $warehouse, $card, , $service] = $this->company();
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '10.000', 100, '2098-12-12');
        $posting = $this->container->get(PostingService::class);
        $date = '2098-12-31';
        $entry = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '131', 'side' => 'debit', 'amount' => 1000],
            ['account_code' => '389', 'side' => 'credit', 'amount' => 1000],
        ], ['entry_date' => $date, 'posted_by' => $this->userId]);
        $unrelated = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 1000],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 1000],
        ], ['entry_date' => $date, 'posted_by' => $this->userId]);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET pair_no = 1 WHERE supplier_id = ? AND entry_id IN (?, ?)')
            ->execute([$supplier, $entry, $unrelated]);
        $case = $service->createDraft($supplier, 'unbilled', (int) $receipt['lines'][0]['id'], $date, null, 'Doložený dohad', null, null, $this->userId);
        $service->confirm($supplier, (int) $case['id'], $entry, $this->userId);

        $pairs = $this->container->get(JournalPairCorrectionService::class);
        foreach ([
            ['stock_acquisition_case_managed', fn () => $pairs->repostPair(
                $supplier, $entry, 1, ['debit_account_code' => '518', 'credit_account_code' => '321'], [],
            )],
            ['stock_acquisition_case_managed', fn () => $pairs->reversePairs($supplier, $entry, [1], [])],
            ['stock_acquisition_case_conflict', fn () => $pairs->repostPair(
                $supplier, $unrelated, 1, ['debit_account_code' => '131', 'credit_account_code' => '389'], [],
            )],
        ] as [$expected, $correct]) {
            try {
                $correct();
                self::fail('Oprava dvojic nesmí přepsat ani zdvojit případ pořízení.');
            } catch (PostingException $e) {
                self::assertSame($expected, $e->errorCode);
            }
        }
        self::assertSame(['131:debit' => '1000.00', '389:credit' => '1000.00'], $this->entry($supplier, $entry));
        self::assertSame(['321:credit' => '1000.00', '518:debit' => '1000.00'], $this->entry($supplier, $unrelated));
    }

    public function testImportedClosedYearCaseSurvivesArchiveWithoutDuplicatePosting(): void
    {
        [$supplier, $warehouse, $card, $vendor, $service] = $this->company();
        [$invoice, $item] = $this->bookedPurchase($supplier, $vendor, $card, '2098-12-10', 10, 100);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')->execute([$this->currencyIdFor($supplier), $supplier]);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $imported = $this->container->get(PostingService::class)->postDocument($supplier, 'opening', null, [
            ['account_code' => '139', 'side' => 'debit', 'amount' => 1000],
            ['account_code' => '131', 'side' => 'credit', 'amount' => 1000],
        ], ['entry_date' => '2098-12-31', 'description' => 'Převzaté zásoby na cestě', 'posted_by' => $this->userId]);
        $periods->setStatus($periods->findByYear($supplier, 2098)['id'], $supplier, 'closed');
        $plan = $service->quote($supplier, 'transit', $item, '2098-12-31');
        self::assertTrue($plan['conflicts'][0]['adoptable']);
        $case = $service->createDraft($supplier, 'transit', $item, '2098-12-31', null, 'Převzatá příjemka', null, null, $this->userId);
        $caseId = (int) $case['id'];
        $pdo->prepare('UPDATE supplier SET stock_a_settlements = 0 WHERE id = ?')->execute([$supplier]);
        self::assertFalse($service->overview($supplier, '2098-12-31', 1)['new_cases_enabled']);
        try {
            $service->createDraft($supplier, 'transit', $item, '2098-12-31', null, 'Zakázaný případ', null, null, $this->userId);
            self::fail('Přepínač firmy musí bránit vytvoření dalšího případu i přímo přes službu.');
        } catch (StockException $e) {
            self::assertSame('stock_acquisition_disabled', $e->errorCode);
        }
        try {
            $service->confirm($supplier, $caseId, null, $this->userId);
            self::fail('Do uzavřeného období nelze přidat nový zápis.');
        } catch (StockException $e) {
            self::assertSame('period_not_open', $e->errorCode);
        }
        $service->confirm($supplier, $caseId, $imported, $this->userId);
        self::assertSame($imported, (int) $service->detail($supplier, $caseId, '2098-12-31')['events'][0]['journal_entry_id']);

        $receipt = $this->documents->post($supplier, $this->receipts->createReceipt($supplier, $invoice, [
            'warehouse_id' => $warehouse, 'doc_date' => '2099-01-07',
            'lines' => [['purchase_invoice_item_id' => $item, 'quantity' => '4']],
        ], $this->userId)['id'], $this->userId);
        $service->release($supplier, $caseId, 'receipt', (int) $receipt['lines'][0]['id'], '2099-01-07', $this->userId);

        $archives = $this->container->get(ArchiveService::class);
        $file = $archives->filePath($supplier, $archives->export($supplier, $this->userId));
        $restored = null;
        try {
            $restored = (int) $this->container->get(ArchiveRestoreService::class)->restore($file)['new_supplier_id'];
            $this->supplierIds[] = $restored;
            $row = $service->overview($restored, '2099-01-07', 1)['cases']['items'][0];
            self::assertNotSame($caseId, (int) $row['id']);
            self::assertSame('600.00', $row['remaining_amount']);
            $events = $service->detail($restored, (int) $row['id'], '2099-01-07')['events'];
            self::assertCount(2, $events);
            $openId = (int) $events[0]['journal_entry_id'];
            self::assertNotSame($imported, $openId);
            self::assertSame(['131:credit' => '1000.00', '139:debit' => '1000.00'], $this->entry($restored, $openId));
            $source = $pdo->prepare("SELECT source_id FROM journal_entries WHERE supplier_id = ? AND id = ? AND source_type = 'stock_acquisition'");
            $source->execute([$restored, $events[1]['journal_entry_id']]);
            self::assertSame((int) $events[1]['id'], (int) $source->fetchColumn());
        } finally {
            $pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id IN (?, ?)')->execute([$this->currencyId, $supplier, $restored]);
            @unlink($file);
        }
    }

    public function testLateVarianceReviewPreservesClosedStockAndLinksOnlyTheCorrectPosting(): void
    {
        [$supplier, $warehouse, $card, , $service] = $this->company();
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '10', 1000, '2098-12-12');
        $draft = $service->createDraft(
            $supplier, 'unbilled', (int) $receipt['lines'][0]['id'], '2098-12-31', null, 'Dodací list', null, null, $this->userId,
        );
        $caseId = (int) $draft['id'];
        $service->confirm($supplier, $caseId, null, $this->userId);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $period = $periods->findByYear($supplier, 2098);
        $report = $this->container->get(StockAccountingReconciliation::class);
        $before = $report->report($supplier, $period, '2098-12-31');
        self::assertTrue($service->detail($supplier, $caseId, '2099-01-05')['review_context']['can_correct']);

        $input = [
            'discovered_on' => '2099-01-05', 'followup_on' => '2099-01-05',
            'classification' => 'estimate_change', 'materiality' => 'material', 'relates_to_year_end' => true,
            'difference_amount' => '500.00', 'decision' => 'controlled_correction', 'evidence' => 'Lednová faktura 57',
            'prior_period_impact' => 'Původní dohad 10 000 zůstává uzavřený.',
            'current_period_impact' => 'Samostatná oprava o 500.',
            'decision_note' => 'Zpřesnění ceny po uzávěrce.',
        ];
        $periods->setStatus($period['id'], $supplier, 'closed');
        try {
            $service->recordReview($supplier, $caseId, $input, $this->userId);
            self::fail('Uzavřené období nesmí nabízet změnu původního ocenění.');
        } catch (StockException $e) {
            self::assertSame('stock_acquisition_review_locked', $e->errorCode);
        }
        $input['decision'] = 'separate_posting';
        $posting = $this->container->get(PostingService::class);
        $newEntry = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '504', 'side' => 'debit', 'amount' => 500],
            ['account_code' => '131', 'side' => 'credit', 'amount' => 500],
        ], ['entry_date' => '2099-01-05', 'posted_by' => $this->userId, 'description' => 'Vypořádání rozdílu ceny']);
        $bridge = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '389', 'side' => 'debit', 'amount' => 500],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 500],
        ], ['entry_date' => '2099-01-05', 'posted_by' => $this->userId, 'description' => 'Pouhé vyrovnání dohadu']);
        try {
            $service->recordReview($supplier, $caseId, array_replace($input, ['journal_entry_id' => $bridge, 'difference_amount' => '-500.00']), $this->userId);
            self::fail('Pohyb na 389 bez účtu pořízení nedokládá cenový rozdíl.');
        } catch (StockException $e) {
            self::assertSame('stock_acquisition_review_journal', $e->errorCode);
        }
        $input['journal_entry_id'] = $newEntry;
        try {
            $service->recordReview($supplier, $caseId, array_replace($input, ['difference_amount' => '-500.00']), $this->userId);
            self::fail('Účetní zápis opačného rozdílu nesmí mít vazbu na posouzení.');
        } catch (StockException $e) {
            self::assertSame('stock_acquisition_review_journal', $e->errorCode);
        }
        $result = $service->recordReview($supplier, $caseId, $input, $this->userId);
        $row = $service->detail($supplier, $caseId, '2099-01-05')['reviews'][0];
        self::assertSame($result['id'], (int) $row['id']);
        self::assertSame($newEntry, (int) $row['journal_entry_id']);
        $entryPeriod = $this->db->pdo()->prepare('SELECT period_id FROM journal_entries WHERE supplier_id = ? AND id = ?');
        $entryPeriod->execute([$supplier, $newEntry]);
        $protected = (new \MyInvoice\Service\Migration\MoneyS3\JournalEntryRefresh($this->db))->touchedEntries($supplier, (int) $entryPeriod->fetchColumn());
        self::assertArrayHasKey($newEntry, $protected);
        self::assertSame('closed', $row['affected_period_status']);
        self::assertSame('500.00', $row['difference_amount']);
        self::assertSame('estimate_change', $row['classification']);
        self::assertSame([$input['prior_period_impact'], $input['current_period_impact']], [$row['prior_period_impact'], $row['current_period_impact']]);
        self::assertSame($before, $report->report($supplier, $period, '2098-12-31'));
        self::assertSame(['qtyT' => 10000, 'valueC' => 1000000], $this->level($supplier, $warehouse, $card));
        self::assertSame(['131:credit' => '500.00', '504:debit' => '500.00'], $this->entry($supplier, $newEntry));

        try {
            $service->recordReview($supplier, $caseId, $input, $this->userId);
            self::fail('Tentýž zápis nesmí pokrýt druhé posouzení.');
        } catch (StockException $e) {
            self::assertSame('stock_acquisition_review_journal', $e->errorCode);
        }
        $posting->reverseManual($supplier, $newEntry, ['entry_date' => '2099-01-06', 'posted_by' => $this->userId]);
        self::assertSame(0, (int) $service->detail($supplier, $caseId, '2099-01-06')['reviews'][0]['journal_active']);
    }

    public function testSecondSessionCannotPostTheLastUnitTwice(): void
    {
        [$supplier, $warehouse, $card] = $this->company();
        $this->receiveStock($supplier, $warehouse, $card, '1', 100, '2099-01-02');
        $issue = fn (): int => (int) $this->documents->create($supplier, [
            'doc_type' => 'issue', 'doc_date' => '2099-01-03', 'warehouse_id' => $warehouse, 'description' => 'Výdej posledního kusu',
            'accounting_purpose' => 'sale', 'lines' => [['stock_item_id' => $card, 'qty' => '1']],
        ], $this->userId)['id'];
        $first = $issue();
        $second = $issue();
        $this->assertExclusivePosting(
            StockDocumentService::class,
            fn (StockDocumentService $service) => $service->post($supplier, $first, $this->userId),
            fn (StockDocumentService $service) => $service->post($supplier, $second, $this->userId),
            'insufficient_stock',
        );
        self::assertSame(['qtyT' => 0, 'valueC' => 0], $this->level($supplier, $warehouse, $card));
        $check = $this->db->pdo()->prepare('SELECT status, journal_entry_id FROM stock_documents WHERE supplier_id = ? AND id = ?');
        $check->execute([$supplier, $second]);
        self::assertSame(['draft', null], $check->fetch(PDO::FETCH_NUM));
    }

    public function testSecondSessionCannotReleaseTheSameAccrualTwice(): void
    {
        [$supplier, $warehouse, $card, $vendor, $service] = $this->company();
        $receipt = $this->receiveStock($supplier, $warehouse, $card, '10', 100, '2098-12-12');
        $line = (int) $receipt['lines'][0]['id'];
        $case = $service->createDraft($supplier, 'unbilled', $line, '2098-12-31', null, 'Dodací list DF-2', null, null, $this->userId);
        $caseId = (int) $case['id'];
        $service->confirm($supplier, $caseId, null, $this->userId);
        [$invoice, $item] = $this->bookedPurchase($supplier, $vendor, $card, '2099-01-10', 3, 100);
        $match = $this->container->get(StockPurchaseMatchingService::class)->create(
            $supplier, $invoice, $item, $line, '3', false, '00000000-0000-4000-8000-012345678902', $this->userId,
        );
        $release = fn (StockAcquisitionCases $cases) => $cases->release(
            $supplier, $caseId, 'match', (int) $match['id'], '2099-01-10', $this->userId,
        );
        $this->assertExclusivePosting(StockAcquisitionCases::class, $release, $release, 'stock_acquisition_ineligible');
        self::assertSame('700.00', $service->overview($supplier, '2099-01-11', 1)['cases']['items'][0]['remaining_amount']);
        self::assertCount(2, $service->detail($supplier, $caseId, '2099-01-11')['events']);
    }

    private function assertExclusivePosting(string $type, callable $first, callable $second, string $rejected): void
    {
        $other = Connection::withoutSharedTestConnection(static function () use ($type) {
            $container = Bootstrap::buildContainer();
            $container->get(Connection::class)->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
            return $container->get($type);
        });
        $pdo = $this->db->pdo();
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            $first($this->container->get($type));
            try {
                $second($other);
                self::fail('Druhé spojení musí čekat na potvrzení první operace.');
            } catch (\PDOException $error) {
                self::assertSame(1205, (int) $error->errorInfo[1]);
            }
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        try {
            $second($other);
            self::fail('Opakování operace po potvrzení prvního spojení musí selhat.');
        } catch (StockException $error) {
            self::assertSame($rejected, $error->errorCode);
        }
    }

    private function company(): array
    {
        $supplier = $this->createSupplier('double_entry');
        $warehouse = $this->warehouse($supplier);
        $card = $this->item($supplier, 'POŘÍZENÍ');
        $vendor = $this->client($supplier, 'Dodavatel účetního případu');
        $pdo = $this->db->pdo();
        $this->setVatPayerAt($pdo, $supplier, '1900-01-01', true);
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = 'A', stock_a_settlements = 1 WHERE id = ?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2098-01-01', 'A')")->execute([$supplier]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        foreach (array_unique([(int) date('Y'), 2098, 2099]) as $year) {
            $periods->create($supplier, $year, $year . '-01-01', $year . '-12-31');
        }
        return [$supplier, $warehouse, $card, $vendor, $this->container->get(StockAcquisitionCases::class)];
    }

    private function bookedPurchase(int $supplier, int $vendor, int $card, string $date, int $qty, int $price): array
    {
        $invoice = $this->purchaseInvoice($supplier, $vendor, ['issue_date' => $date]);
        $item = $this->purchaseInvoiceItem($invoice, $card, (string) $qty, $price);
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
                SET p.total_without_vat = i.total_without_vat, p.total_vat = i.total_vat, p.total_with_vat = i.total_with_vat WHERE p.id = ?'
        )->execute([$invoice]);
        $service = $this->container->get(PostingService::class);
        $service->postDocument($supplier, 'purchase_invoice', $invoice, $service->buildFromPurchaseInvoice($supplier, $invoice),
            ['entry_date' => $date, 'posted_by' => $this->userId]);
        return [$invoice, $item];
    }

    private function entry(int $supplier, int $id): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT CONCAT(a.account_code, ':', l.side), SUM(l.amount)
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
              WHERE l.supplier_id = ? AND l.entry_id = ? GROUP BY a.account_code, l.side ORDER BY a.account_code, l.side"
        );
        $stmt->execute([$supplier, $id]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}
