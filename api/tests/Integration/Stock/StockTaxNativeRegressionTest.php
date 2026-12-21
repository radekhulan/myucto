<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\VatCoefficientRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Vat\VatClearingService;
use MyInvoice\Service\Report\DphBookBuilder;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Service\Report\VatCrossCheckService;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Service\Stock\Tax\StockTaxAssessmentService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockPurchaseMatchingService;
use PHPUnit\Framework\Attributes\DataProvider;
use MyInvoice\Service\Tax\Return\DpfoReturnDataProvider;
use MyInvoice\Service\Tax\Return\DppoReturnDataProvider;
use MyInvoice\Service\Tax\Return\NonDeductibleCostsService;

final class StockTaxNativeRegressionTest extends StockTestCase
{
    public function testLegacyDeadlineUsesTheFiledPeriodAtPurchase(): void
    {
        [$supplier] = $this->company();
        $vat = $this->container->get(\MyInvoice\Service\Stock\Tax\StockTaxVat::class);
        self::assertSame('2027-04-30', $vat->deductionLimit($supplier, '2024-04-04'));
        $submissions = $this->container->get(\MyInvoice\Repository\TaxSubmissionRepository::class);
        $id = $submissions->archive($supplier, 'dphdp3', 2024, null, 2, '<Pisemnost><DPHDP3/></Pisemnost>', [], 'passed', [], $this->userId);
        $submissions->markSubmitted($id, $supplier, '2024-07-20 12:00:00', 'EPO-Q2', $this->userId);
        self::assertSame('2027-06-30', $vat->deductionLimit($supplier, '2024-04-04'));
        self::assertSame('2027-02-28', $vat->deductionLimit($supplier, '2024-02-29'));
        self::assertSame('2027-12-31', $vat->deductionLimit($supplier, '2025-01-01'));
        self::assertSame('2028-12-31', $vat->deductionLimit($supplier, '2026-03-01'));
    }

    public function testFullDeductionForFourOriginalUnitsBooksTheirOriginalVat(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'full');
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        try {
            $this->approveVat($supplier, $issue, $line, '4', '4', '0.01');
            self::fail('Vyrovnání v částce odlišné od skutečného odpočtu prošlo.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_vat_amount_mismatch', $error->errorCode);
        }
        $this->approveVat($supplier, $issue, $line, '4', '4', '84.00');
        self::assertSame('-84.00', $this->correction($supplier)['amount']);
    }

    public function testDifferentQuantitiesCannotUseSameUnitToClaimVatOfTenUnitsForFour(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'full');
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->expectException(StockException::class);
        $this->expectExceptionMessage('Množství neodpovídá původnímu dokladu');
        $this->approveVat($supplier, $issue, $line, '10', '4', '210.00');
    }

    public function testDisallowedReversalOfFullTaxOnPreviouslyReducedDeduction(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'reduced');
        $this->db->pdo()->prepare('INSERT INTO vat_coefficients (supplier_id, year, provisional_percent) VALUES (?, 2099, 60)')->execute([$supplier]);
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $january = $builder->build($supplier, 2099, 1);
        $sourceXml = new \SimpleXMLElement($january['xml']);
        self::assertSame('126', (string) $sourceXml->DPHDP3->Veta5['odp_uprav_kf']);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        try {
            $this->approveVat($supplier, $issue, $line, '4', '4', '84.00');
            self::fail('Plný odpočet neodpovídá původnímu krácení.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_vat_amount_mismatch', $error->errorCode);
        }
        $this->approveVat($supplier, $issue, $line, '4', '4', '50.40');
        $february = $builder->build($supplier, 2099, 2);
        $resultXml = new \SimpleXMLElement($february['xml']);
        self::assertSame('-84', (string) $resultXml->DPHDP3->Veta4['odp_rezim']);
        self::assertSame('-84', (string) $resultXml->DPHDP3->Veta4['odp_sum_kr']);
        self::assertSame('-50', (string) $resultXml->DPHDP3->Veta6['odp_zocelk']);
        self::assertSame('50', (string) $resultXml->DPHDP3->Veta6['dano_da']);
        $clearing = $this->container->get(VatClearingService::class)->preview($supplier, 2099, 2, 'monthly');
        self::assertSame(['correction' => '-50.40', 'row45Full' => '', 'row52' => '-50', 'settlement' => 50.4], [
            'correction' => $this->correction($supplier)['amount'],
            'row45Full' => (string) $resultXml->DPHDP3->Veta4['odp_rez_nar'],
            'row52' => (string) $resultXml->DPHDP3->Veta5['odp_uprav_kf'],
            'settlement' => $clearing['settlement'],
        ]);
    }

    public function testProportionalDeductionFlowsToVatReturnOnlyAnd343(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'proportional');
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $kh = $this->container->get(KontrolniHlaseniBuilder::class);
        $before = $kh->build($supplier, 2099, 2)['summary'];
        $this->approveVat($supplier, $issue, $line, '4', '4', '50.40');
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $return = $builder->build($supplier, 2099, 2);
        self::assertSame('-50.40', $this->correction($supplier)['amount']);
        self::assertStringContainsString('odp_rez_nar="-50"', $return['xml']);
        self::assertSame(50.4, $this->container->get(VatClearingService::class)->preview($supplier, 2099, 2, 'monthly')['settlement']);
        self::assertSame($before, $kh->build($supplier, 2099, 2)['summary']);
    }

    public function testNormalLossWithoutApprovedNormCannotReduceTaxBase(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $this->issue($supplier, $warehouse, $item, 'normal_loss', '4');
        $po = $this->container->get(DppoReturnDataProvider::class)->gather($supplier, 2099);
        $fo = $this->container->get(DpfoReturnDataProvider::class)->gather($supplier, 2099);
        self::assertSame(['addBack' => 400.0, 'po' => 400.0, 'fo' => 0.0], [
            'addBack' => $this->container->get(NonDeductibleCostsService::class)->sum($supplier, '2099-01-01', '2099-12-31'),
            'po' => $po['non_deductible_costs'],
            'fo' => $fo['s7_expenses'],
        ]);
    }

    public function testUndocumentedDisposalCannotDeductCostBySelectingDisposal(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $this->issue($supplier, $warehouse, $item, 'disposal', '4');
        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame(400.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
    }

    public function testVatReversalOfFullyNondeductibleShortageCannotReduceIncomeTaxBase(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'full');
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->approveVat($supplier, $issue, $line, '4', '4', '84.00', '501.900');
        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame(484.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
    }

    public function testGiftValueMustUseNativeProvenValueOfTheIssuedGift(): void
    {
        [$supplier, $warehouse, $item] = $this->company(1000);
        $issue = $this->issue($supplier, $warehouse, $item, 'donation', '1');
        try {
            $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], [
                'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => 'promotional_gift',
                'vat_treatment' => 'not_applicable', 'reason' => 'Reklamní předmět', 'evidence_ref' => 'PF-01',
                'gift_requirements_confirmed' => true, 'gift_unit_value' => '500.00',
            ], $this->userId);
            self::fail('Ručně snížená hodnota daru byla schválena.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_gift_value', $error->errorCode);
        }
        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame(1000.0, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
    }

    public function testPartialNormKeepsOnlyExcessOutsideTaxCosts(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $issue = $this->issue($supplier, $warehouse, $item, 'normal_loss', '4');
        $norm = $this->container->get(\MyInvoice\Service\Stock\Tax\StockTaxRegister::class)->createNorm($supplier, [
            'entry_date' => '2099-01-01', 'ends_on' => '2099-12-31', 'warehouse_id' => $warehouse, 'stock_item_id' => $item,
            'limit_qty' => '3', 'reason' => 'Doložená norma množství', 'evidence_ref' => 'NORMA-01',
        ], $this->userId);
        $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], [
            'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => 'approved_norm',
            'vat_treatment' => 'not_applicable', 'reason' => 'Normovaný úbytek', 'evidence_ref' => 'NORMA-01',
            'norm_id' => $norm, 'norm_qty' => '3',
        ], $this->userId);
        self::assertSame(100.0, $this->container->get(NonDeductibleCostsService::class)->sum($supplier, '2099-01-01', '2099-12-31'));
    }

    public function testAnnualSettlementOnlyAppliesFinalCoefficientToRemainingDeduction(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'reduced');
        $this->db->pdo()->prepare('INSERT INTO vat_coefficients (supplier_id, year, provisional_percent) VALUES (?, 2099, 60)')->execute([$supplier]);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->approveVat($supplier, $issue, $line, '4', '4', '50.40');
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $resultXml = new \SimpleXMLElement($builder->build($supplier, 2099, 12)['xml']);
        self::assertSame('100', (string) $resultXml->DPHDP3->Veta5['koef_p20_vypor']);
        self::assertSame('50', (string) $resultXml->DPHDP3->Veta5['vypor_odp']);
    }

    #[DataProvider('estimatedAnnualAmounts')]
    public function testDocumentedEstimateUsesFiledAnnualAmountsAndAppliesDifference(int $final, string $annualChange): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'reduced');
        $coefficients = $this->container->get(\MyInvoice\Repository\VatCoefficientRepository::class);
        $coefficients->setProvisionalPercent($supplier, 2099, 60);
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $submissions = $this->container->get(\MyInvoice\Repository\TaxSubmissionRepository::class);
        $original = $builder->build($supplier, 2099, 1);
        $id = $submissions->archive($supplier, 'dphdp3', 2099, 1, null, $original['xml'], $original['summary'], 'passed', [], $this->userId);
        $submissions->markSubmitted($id, $supplier, '2099-02-02 12:00:00', 'EPO-B', $this->userId);

        $replacement = new \SimpleXMLElement($original['xml']);
        $replacement->DPHDP3->Veta4['odp_sum_kr'] = '231';
        $replacement->DPHDP3->Veta4['odp_tuz23'] = '231';
        $replacement->DPHDP3->Veta5['odp_uprav_kf'] = '139';
        $replacement->DPHDP3->Veta5['plnosv_kf'] = $final === 50 ? '1000' : '0';
        $replacement->DPHDP3->addChild('Veta1')->addAttribute('obrat23', '1000');
        $id = $submissions->archive($supplier, 'dphdp3', 2099, 1, null, $replacement->asXML(), [], 'passed', [], $this->userId, 'O');
        $submissions->markSubmitted($id, $supplier, '2099-02-05 12:00:00', 'EPO-O', $this->userId);

        $delta = '<Pisemnost><DPHDP3><Veta4 odp_sum_kr="21" odp_tuz23="21"/><Veta5 odp_uprav_kf="12"/></DPHDP3></Pisemnost>';
        $deltaId = $submissions->archive($supplier, 'dphdp3', 2099, 1, null, $delta, ['reference_submission_id' => $id], 'passed', [], $this->userId, 'D');
        $submissions->markSubmitted($deltaId, $supplier, '2099-03-01 12:00:00', 'EPO-D', $this->userId);

        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], [
            'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => 'nondeductible',
            'reason' => 'Nedoložená ztráta', 'evidence_ref' => 'EST-01', 'vat_treatment' => 'section77',
            'vat_expense_account' => '549', 'vat_on' => '2099-02-04', 'vat_source_method' => 'documented_estimate',
            'vat_estimate_method' => 'weighted_average', 'vat_estimate_amount' => '50.40',
            'vat_estimate_reduced_base' => '84.00', 'vat_estimate_claim_on' => '2099-01-10',
            'vat_calculation_ref' => 'KAL-01', 'vat_calculation_reason' => 'Doložený odhad kráceného odpočtu čtyř kusů',
            'protocol' => ['cause' => 'Zjištění při inventuře', 'procedure' => 'Fyzické ověření', 'place' => 'Sklad 1',
                'disposition' => 'Vyřazeno z evidence', 'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'P-2099-001',
                'performed_on' => '2099-02-04', 'time' => '09:45'],
        ], $this->userId);
        // Změna místního dokladu a nově stažený výkaz nesmějí změnit podané částky.
        $this->db->pdo()->prepare('UPDATE purchase_invoice_items SET total_vat=900 WHERE id=?')->execute([$line]);
        $submissions->archive($supplier, 'dphdp3', 2099, 1, null, $original['xml'], [], 'passed', [], $this->userId, 'O', 'downloaded');

        $february = new \SimpleXMLElement($builder->build($supplier, 2099, 2)['xml']);
        self::assertSame('-84', (string) $february->DPHDP3->Veta4['odp_rezim']);
        self::assertSame('-50', (string) $february->DPHDP3->Veta5['odp_uprav_kf']);
        self::assertSame('-50.40', $this->correction($supplier)['amount']);
        $december = new \SimpleXMLElement($builder->build($supplier, 2099, 12)['xml']);
        self::assertSame((string) $final, (string) $december->DPHDP3->Veta5['koef_p20_vypor']);
        self::assertSame($annualChange, (string) $december->DPHDP3->Veta5['vypor_odp']);
    }

    public static function estimatedAnnualAmounts(): array
    {
        return ['lower final coefficient' => [50, '-17'], 'higher final coefficient' => [100, '67']];
    }

    public function testReducedDeductionIgnoresHiddenPercentageOnLegacyDocuments(): void
    {
        $supplier = $this->createSupplier('double_entry');
        $line = $this->original($supplier, $this->item($supplier, 'B-LEGACY'), 'reduced');
        $this->db->pdo()->prepare('UPDATE purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id=p.id SET p.vat_deduction_percent=60 WHERE p.supplier_id=? AND i.id=?')->execute([$supplier, $line]);
        $rows = $this->container->get(VatLedgerService::class)->rows($supplier, '2099-01-01', '2099-01-31');
        self::assertSame(210.0, (float) $rows[0]['deduction_vat_czk']);
        self::assertFalse($rows[0]['vat_deduction_partial']);
    }

    public function testCombinedSelectionRequiresStockTaxUnderMethodA(): void
    {
        $supplier = $this->createSupplier('double_entry');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Kombinace § 75 a § 76');
        $this->container->get(\MyInvoice\Repository\PurchaseInvoiceRepository::class)->createDraft([
            'vendor_id' => $this->client($supplier), 'vendor_invoice_number' => 'B-COMBINED', 'issue_date' => '2099-01-10',
            'due_date' => '2099-01-30', 'currency_id' => $this->currencyIdFor($supplier), 'vat_deduction' => 'proportional',
            'vat_deduction_percent' => 60, 'vendor_is_vat_payer' => true, 'stock_vat_reduced' => true,
        ], $this->userId, $supplier);
    }

    public function testSection75And76AreAppliedTogether(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $this->db->pdo()->prepare('INSERT INTO vat_coefficients (supplier_id, year, provisional_percent) VALUES (?, 2099, 50)')->execute([$supplier]);
        $repo = $this->container->get(\MyInvoice\Repository\PurchaseInvoiceRepository::class);
        $data = ['vendor_id' => $this->client($supplier), 'vendor_invoice_number' => 'COMBINED', 'issue_date' => '2099-01-10',
            'tax_date' => '2099-01-10', 'due_date' => '2099-01-30', 'currency_id' => $this->currencyIdFor($supplier),
            'vat_classification_code' => '40', 'vat_deduction' => 'proportional', 'vat_deduction_percent' => 60,
            'vendor_is_vat_payer' => true, 'stock_vat_reduced' => true];
        $id = $repo->createDraft($data, $this->userId, $supplier);
        self::assertTrue($repo->find($id, $supplier)['stock_vat_reduced']);
        $repo->updateDraft($id, $data, $supplier);
        $line = $this->purchaseInvoiceItem($id, $item, '10', 100);
        $repo->setStatus($id, 'received', $supplier);
        $rows = $this->container->get(VatLedgerService::class)->rows($supplier, '2099-01-01', '2099-01-31');
        self::assertSame(1084.0, $this->container->get(PostingService::class)->purchaseItemCostsCzk($supplier, $id)[$line]);
        self::assertSame('40k', $rows[0]['dphdp3_line']);
        self::assertSame(126.0, (float) $rows[0]['deduction_vat_czk']);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->approveVat($supplier, $issue, $line, '4', '4', '25.20');
        self::assertSame('-25.20', $this->correction($supplier)['amount']);
        $xml = $this->container->get(DphPriznaniBuilder::class)->build($supplier, 2099, 2)['xml'];
        self::assertStringContainsString('odp_rezim="-50"', $xml);
        self::assertStringContainsString('odp_uprav_kf="-25"', $xml);
    }

    public function testLossUsesDeductionAfterSection74bAndActiveCreditNote(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'full');
        $pdo = $this->db->pdo();
        $q = $pdo->prepare('SELECT p.id,p.vendor_id FROM purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id=p.id WHERE p.supplier_id=? AND i.id=?');
        $q->execute([$supplier, $line]);
        [$invoice, $vendor] = $q->fetch(\PDO::FETCH_NUM);
        $pdo->prepare("UPDATE purchase_invoices SET due_date='2099-01-20',total_without_vat=1000,total_vat=210,total_with_vat=1210,vat_classification_code='40' WHERE id=?")
            ->execute([$invoice]);
        $section74b = $this->container->get(\MyInvoice\Service\Tax\BadDebt\Section74bService::class);
        $section74b->recordAging($supplier, 2099, 7, $this->userId, [(int) $invoice]);
        $pdo->prepare('UPDATE purchase_invoices SET advance_paid_amount=605 WHERE id=?')->execute([$invoice]);
        $section74b->recordAging($supplier, 2099, 8, $this->userId, [(int) $invoice]);
        $net = $this->container->get(\MyInvoice\Repository\Section74bCorrectionRepository::class);
        self::assertSame(105.0, $net->netCorrectedByInvoice($supplier, [(int) $invoice])[$invoice]);

        $credit = $this->purchaseInvoice($supplier, (int) $vendor, ['issue_date' => '2099-09-01']);
        $this->purchaseInvoiceItem($credit, $item, '1', -100);
        $pdo->prepare("UPDATE purchase_invoices SET tax_date='2099-09-01',parent_purchase_invoice_id=?,document_kind='credit_note',
            total_without_vat=-100,total_vat=-21,total_with_vat=-121,vat_classification_code='40' WHERE id=?")->execute([$invoice, $credit]);

        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->approveVat($supplier, $issue, $line, '4', '4', '33.60', vatDate: '2099-10-04');
        $ledger = $this->container->get(VatLedgerService::class);
        self::assertSame('-33.60', $ledger->stockSection77Corrections($supplier, '2099-10-01', '2099-10-31')[0]['amount']);
        $stockTax = $this->container->get(StockTaxAssessmentService::class);
        $history = $stockTax->document($supplier, (int) $issue['id'])['history'];
        self::assertSame('-21.00', $history[0]['vat_sources'][0]['calculation']['credit']);
        $stockTax->cancel($supplier, (int) $history[0]['id'], 'Storno testu', $this->userId);

        $pdo->prepare("UPDATE purchase_invoices SET status='cancelled' WHERE id=?")->execute([$credit]);
        $pdo->prepare('UPDATE purchase_invoices SET advance_paid_amount=1210 WHERE id=?')->execute([$invoice]);
        $section74b->recordAging($supplier, 2099, 9, $this->userId, [(int) $invoice]);
        self::assertSame(0.0, $net->netCorrectedByInvoice($supplier, [(int) $invoice])[$invoice]);
        $this->approveVat($supplier, $issue, $line, '4', '4', '84.00', vatDate: '2099-10-04');
        self::assertSame('-84.00', $ledger->stockSection77Corrections($supplier, '2099-10-01', '2099-10-31')[0]['amount']);
        $pdo->prepare("UPDATE purchase_invoices SET status='received',tax_date='2099-11-01',received_at='2099-11-01' WHERE id=?")->execute([$credit]);
        $after = $stockTax->document($supplier, (int) $issue['id'])['history'][0];
        self::assertSame('84.00', $after['vat_amount']);
        self::assertSame([['purchase_invoice_id' => (int) $invoice, 'credit_invoice_id' => $credit, 'claim_on' => '2099-11-01',
            'deduction_vat' => -21.0]], $after['vat_followup']);

    }

    public function testSettledRestorationUsesFinalPercentOnceOnAmendedReducedColumn(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'reduced');
        $repo = $this->container->get(\MyInvoice\Repository\VatCoefficientRepository::class);
        $repo->setProvisionalPercent($supplier, 2099, 60);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->approveVat($supplier, $issue, $line, '4', '4', '50.40');
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $original = $builder->build($supplier, 2099, 2);
        $submissions = $this->container->get(\MyInvoice\Repository\TaxSubmissionRepository::class);
        $id = $submissions->archive($supplier, 'dphdp3', 2099, 2, null, $original['xml'], $original['summary'], 'passed', [], $this->userId);
        $submissions->markSubmitted($id, $supplier, '2099-03-20 12:00:00', 'EPO-2099', $this->userId);
        $repo->settleYear($supplier, 2099, 100, 10, 10, $this->userId);
        $assessment = $this->container->get(StockTaxAssessmentService::class)->document($supplier, (int) $issue['id'])['history'][0];
        $review = $this->container->get(\MyInvoice\Service\Stock\Tax\StockTaxVatReview::class);
        $reviewId = $review->record($supplier, (int) $assessment['id'], [
            'reviewed_on' => '2099-04-04', 'reason' => 'Později doloženo potvrzením', 'evidence_ref' => 'DOKLAD-01',
        ], $this->userId);
        self::assertSame('-50.40', $this->correction($supplier)['amount']);
        $posting = $this->container->get(PostingService::class);
        $journal = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '343', 'side' => 'debit', 'amount' => '84.00'],
            ['account_code' => '549', 'side' => 'credit', 'amount' => '84.00'],
        ], ['entry_date' => '2099-04-04', 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        self::assertSame($reviewId, $review->record($supplier, (int) $assessment['id'], ['journal_entry_id' => $journal], $this->userId));
        self::assertSame($original['xml'], $submissions->find($id, $supplier)['xml_content']);
        $diff = $builder->build($supplier, 2099, 2, variant: 'dodatecne', dZjist: '2099-04-04', reason: 'Později doloženo')['xml'];
        $xml = (new \SimpleXMLElement($diff))->DPHDP3;
        self::assertSame('', (string) $xml->Veta4['odp_rez_nar']);
        self::assertSame('84', (string) $xml->Veta4['odp_rezim']);
        self::assertSame('84', (string) $xml->Veta4['odp_sum_kr']);
        self::assertSame('100', (string) $xml->Veta5['koef_p20_nov']);
        self::assertSame('84', (string) $xml->Veta5['odp_uprav_kf']);
        self::assertSame('', (string) $xml->Veta5['vypor_odp']);
        self::assertSame('84', (string) $xml->Veta6['odp_zocelk']);
        self::assertSame('-84', (string) $xml->Veta6['dano']);
        $next = $submissions->archive($supplier, 'dphdp3', 2099, 2, null, $diff, ['reference_submission_id' => $id], 'passed', [], $this->userId, 'D');
        $submissions->markSubmitted($next, $supplier, '2099-04-20 12:00:00', 'EPO-D', $this->userId);
        $this->expectException(\MyInvoice\Service\Accounting\PostingException::class);
        $this->expectExceptionMessage('Dodatečné přiznání nemá co vykázat');
        $builder->build($supplier, 2099, 2, variant: 'dodatecne', dZjist: '2099-04-22', reason: 'Bez změny');
    }

    /** Obnova odpočtu 84 Kč a nová vystavená faktura v jednom dodatečném přiznání vypořádaného roku. */
    public function testSettledRestorationWithOutputChangeUsesVerifiedFinalPercent(): void
    {
        [$supplier, $issue] = $this->reducedLoss();
        foreach (range(1, 12) as $month) {
            $this->file($supplier, $month);
        }
        $this->restoreDeduction($supplier, $issue);
        $this->issuedInvoice($supplier, '2099-02-10', 1000);

        $result = $this->amendment($supplier, 2);
        $xml = (new \SimpleXMLElement($result['xml']))->DPHDP3;
        self::assertSame('210', (string) $xml->Veta1['dan23']);
        self::assertSame('100', (string) $xml->Veta5['koef_p20_nov']);
        self::assertSame('84', (string) $xml->Veta5['odp_uprav_kf']);
        self::assertSame('84', (string) $xml->Veta6['odp_zocelk']);
        self::assertSame('126', (string) $xml->Veta6['dano']);
        self::assertStringNotContainsString('ř. 52 ověřte', implode(' ', $result['warnings']));
    }

    public function testSecondAmendmentWithOutputOnlyDoesNotRepeatReducedDeduction(): void
    {
        [$supplier, $issue] = $this->reducedLoss();
        $original = $this->file($supplier, 2);
        $this->container->get(VatCoefficientRepository::class)->settleYear($supplier, 2099, 100, 10, 10, $this->userId);
        $this->restoreDeduction($supplier, $issue);
        $first = $this->amendment($supplier, 2);
        self::assertStringContainsString('odp_uprav_kf="84"', $first['xml']);
        $this->file($supplier, 2, $first, $original);

        $this->issuedInvoice($supplier, '2099-02-10', 1000);
        $xml = (new \SimpleXMLElement($this->amendment($supplier, 2)['xml']))->DPHDP3;
        self::assertCount(0, $xml->Veta5);
        self::assertSame('0', (string) $xml->Veta6['odp_zocelk']);
        self::assertSame('210', (string) $xml->Veta6['dano']);
    }

    public function testOutputChangeAffectingCoefficientIsSettledInAmendedPeriodAfterCadenceChange(): void
    {
        [$supplier] = $this->reducedLoss();
        $this->issuedInvoice($supplier, '2099-01-20', 6000);
        $total = 0;
        $ids = [];
        foreach (range(1, 12) as $month) {
            $filed = $this->container->get(DphPriznaniBuilder::class)->build($supplier, 2099, $month);
            $total += (int) (new \SimpleXMLElement($filed['xml']))->DPHDP3->Veta6['odp_zocelk'];
            $ids[$month] = $this->file($supplier, $month, $filed);
        }
        self::assertSame(126, $total);

        $this->db->pdo()->prepare("UPDATE supplier SET vat_period='quarterly' WHERE id=?")->execute([$supplier]);
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $followingYear = (new \SimpleXMLElement($builder->build($supplier, 2100, 3)['xml']))->DPHDP3;
        self::assertSame('1', (string) $followingYear->VetaD['ctvrt']);
        self::assertSame('', (string) $followingYear->VetaD['mesic']);

        $this->issuedInvoice($supplier, '2099-02-10', 4000, '3');
        $february = $this->amendment($supplier, 2);
        $xml = (new \SimpleXMLElement($february['xml']))->DPHDP3;
        self::assertSame('2', (string) $xml->VetaD['mesic']);
        self::assertSame('', (string) $xml->VetaD['ctvrt']);
        self::assertSame('4000', (string) $xml->Veta5['plnosv_kf']);
        self::assertSame('', (string) $xml->Veta5['odp_uprav_kf']);
        self::assertSame('60', (string) $xml->Veta5['koef_p20_vypor']);
        self::assertSame('-50', (string) $xml->Veta5['vypor_odp']);
        self::assertSame('-50', (string) $xml->Veta6['odp_zocelk']);
        self::assertSame(-50.0, $february['summary']['vat_settlement']['vypor_odp']);
        self::assertSame((int) round(126 * 0.6), $total + (int) $xml->Veta6['odp_zocelk']);
        $firstAmendmentId = $this->file($supplier, 2, $february, $ids[2]);

        $this->issuedInvoice($supplier, '2099-02-14', 1000);
        $secondAmendment = $this->amendment($supplier, 2);
        $xml = (new \SimpleXMLElement($secondAmendment['xml']))->DPHDP3;
        self::assertSame('64', (string) $xml->Veta5['koef_p20_vypor']);
        self::assertSame('5', (string) $xml->Veta5['vypor_odp']);
        self::assertSame('5', (string) $xml->Veta6['odp_zocelk']);
        $this->file($supplier, 2, $secondAmendment, $firstAmendmentId);

        self::assertSame(64, $builder->computeAnnualCoefficient($supplier, 2099)['final_percent']);
        self::assertSame(64, $this->container->get(\MyInvoice\Repository\TaxSubmissionRepository::class)
            ->filedDphCoefficients($supplier, [2099])[2099]['final_percent']);
        $this->expectException(\MyInvoice\Service\Accounting\PostingException::class);
        $this->expectExceptionMessage('Dodatečné přiznání nemá co vykázat');
        $this->amendment($supplier, 12);
    }

    public function testSecondMonthsAmendmentFollowsNewAnnualEvidenceFromFirstMonth(): void
    {
        [$supplier] = $this->reducedLoss();
        $this->issuedInvoice($supplier, '2099-01-20', 6000);
        $ids = [];
        foreach (range(1, 12) as $month) {
            $ids[$month] = $this->file($supplier, $month);
        }

        $this->issuedInvoice($supplier, '2099-03-14', 1000);
        $before = $this->amendment($supplier, 3);
        self::assertNull($before['summary']['vat_settlement']);
        $signature = \MyInvoice\Service\Report\VatAnnualFilingGuard::SUMMARY_KEY;
        self::assertNotEmpty($before['summary'][$signature]);

        $this->issuedInvoice($supplier, '2099-02-10', 4000, '3');
        $this->file($supplier, 2, $this->amendment($supplier, 2), $ids[2]);
        $march = $this->amendment($supplier, 3);
        self::assertNotSame($before['summary'][$signature], $march['summary'][$signature]);
        $xml = (new \SimpleXMLElement($march['xml']))->DPHDP3;
        self::assertSame('64', (string) $xml->Veta5['koef_p20_vypor']);
        self::assertSame('5', (string) $xml->Veta5['vypor_odp']);
        self::assertSame('5', (string) $xml->Veta6['odp_zocelk']);
        $this->file($supplier, 3, $march, $ids[3]);

        self::assertSame(64, $this->container->get(\MyInvoice\Repository\TaxSubmissionRepository::class)
            ->filedDphCoefficients($supplier, [2099])[2099]['final_percent']);
    }

    #[DataProvider('incompleteCoefficientChanges')]
    public function testPreviewWarnsAndDownloadRequiresManualReviewForIncompleteSettlementEvidence(string $code, int $month): void
    {
        [$supplier] = $this->reducedLoss();
        $this->issuedInvoice($supplier, '2099-01-20', 6000);
        $this->file($supplier, 1);
        $this->file($supplier, 2);
        $this->file($supplier, 12);
        $this->issuedInvoice($supplier, sprintf('2099-%02d-10', $month), 4000, $code);

        $preview = $this->amendment($supplier, $month);
        self::assertStringContainsString('V archivu chybí podklady', implode(' ', $preview['warnings']));
        self::assertNull($preview['summary']['vat_settlement']);

        $this->expectException(\MyInvoice\Service\Accounting\PostingException::class);
        $this->expectExceptionMessage('v dodatečném přiznání za opravované období');
        $this->container->get(DphPriznaniBuilder::class)->build(
            $supplier, 2099, $month, variant: 'dodatecne', dZjist: '2100-02-04', forDownload: true,
        );
    }

    public static function incompleteCoefficientChanges(): array
    {
        return [
            'dřívější období s jiným odhadem' => ['3', 2],
            'dřívější období se stejným odhadem' => ['1', 2],
            'poslední období se stejným odhadem' => ['1', 12],
        ];
    }

    public function testTaxOnlyCorrectionDoesNotRequireAnnualTurnoverProof(): void
    {
        [$supplier] = $this->reducedLoss();
        $invoice = $this->issuedInvoice($supplier, '2099-02-10', 1000);
        $this->file($supplier, 2);
        $this->file($supplier, 12);
        $this->db->pdo()->prepare('UPDATE invoice_items SET total_vat=220,total_with_vat=1220 WHERE invoice_id=?')->execute([$invoice]);
        $this->db->pdo()->prepare('UPDATE invoices SET total_vat=220,total_with_vat=1220 WHERE id=?')->execute([$invoice]);

        $result = $this->container->get(DphPriznaniBuilder::class)->build(
            $supplier, 2099, 2, variant: 'dodatecne', dZjist: '2100-02-04', forDownload: true,
        );
        self::assertStringNotContainsString('V archivu chybí podklady', implode(' ', $result['warnings']));
        self::assertSame(10.0, $result['summary']['tax_difference']);
    }

    public function testUnlinkedAmendmentInTheSamePeriodRequiresManualReview(): void
    {
        [$supplier] = $this->reducedLoss();
        $original = $this->file($supplier, 2);
        $legacy = ['xml' => '<Pisemnost><DPHDP3><Veta6 dano="100"/></DPHDP3></Pisemnost>', 'summary' => []];
        $this->file($supplier, 2, $legacy, $original);

        $this->expectException(\MyInvoice\Service\Accounting\PostingException::class);
        $this->expectExceptionMessage('chybí doložená návaznost na předchozí podání téhož období');
        $this->amendment($supplier, 2);
    }

    public function testVatReturnUsesTheStockMethodEffectiveInTheReportedPeriod(): void
    {
        $supplier = $this->createSupplier('double_entry');
        $this->db->pdo()->prepare("UPDATE supplier SET stock_method='A',vat_period='monthly' WHERE id=?")->execute([$supplier]);
        $this->db->pdo()->prepare("INSERT INTO stock_accounting_methods (supplier_id,starts_on,method) VALUES (?,'2099-07-01','A')")
            ->execute([$supplier]);
        $builder = $this->container->get(DphPriznaniBuilder::class);

        self::assertFalse($builder->returnScope($supplier, 2099, 6)['method_a']);
        self::assertTrue($builder->returnScope($supplier, 2099, 7)['method_a']);
        self::assertFalse($builder->returnScope($supplier, 2099, 5, 'quarterly')['method_a']);
        self::assertTrue($builder->returnScope($supplier, 2099, 8, 'quarterly')['method_a']);
    }

    #[DataProvider('postDeregistrationCorrections')]
    public function testLivePostDeregistrationCorrectionsRequireManualEpoForMethodA(string $flag, bool $fileEarlierPeriod): void
    {
        [$supplier] = $this->company();
        if ($fileEarlierPeriod) {
            $this->file($supplier, 1);
        }
        $this->db->pdo()->prepare("INSERT INTO vat_classifications (supplier_id, code, label, direction, dphdp3_line, kh_section, vat_rate, kh_bad_debt)
            VALUES (?, 'T14', 'Oprava po skončení registrace', 'sale', '1', 'A.4', 21, ?)")->execute([$supplier, $flag]);
        try {
            $invoice = $this->issuedInvoice($supplier, '2099-02-10', 1000);
            $this->db->pdo()->prepare("UPDATE invoice_items SET vat_classification_code='T14' WHERE invoice_id=?")->execute([$invoice]);
            $builder = $this->container->get(DphPriznaniBuilder::class);

            foreach ([fn () => $builder->build($supplier, 2099, 2, forDownload: true), fn () => $builder->computeAnnualCoefficient($supplier, 2099)] as $build) {
                try {
                    $build();
                    self::fail('Příznak opravy nesmí bez podkladů vstoupit do přiznání nebo ročního koeficientu.');
                } catch (\MyInvoice\Service\Accounting\PostingException $e) {
                    self::assertSame('vat_line_14_manual', $e->errorCode);
                    self::assertStringContainsString('dodatečné přiznání ručně v EPO', $e->getMessage());
                }
            }

            $this->db->pdo()->prepare("UPDATE stock_accounting_methods SET method='B' WHERE supplier_id=?")->execute([$supplier]);
            $xml = (new \SimpleXMLElement($builder->build($supplier, 2099, 2, forDownload: true)['xml']))->DPHDP3;
            self::assertSame('1000', (string) $xml->Veta1['obrat23']);
            self::assertSame('', (string) $xml->Veta1['opr_dane_zd']);
            self::assertSame(1000, $builder->computeAnnualCoefficient($supplier, 2099)['numerator']);
        } finally {
            $this->db->pdo()->prepare("DELETE FROM vat_classifications WHERE supplier_id=? AND code='T14'")->execute([$supplier]);
        }
    }

    public static function postDeregistrationCorrections(): array
    {
        return ['§ 42a bez archivovaného období' => ['L', false], '§ 46fa se starším archivovaným obdobím' => ['F', true]];
    }

    public function testAnnualCoefficientSubtractsSignedLine14FromArchivedMonthlyReturnAndAmendment(): void
    {
        [$supplier] = $this->reducedLoss();
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $january = $builder->build($supplier, 2099, 1);
        $xml = new \SimpleXMLElement($january['xml']);
        $veta1 = $xml->DPHDP3->addChild('Veta1');
        $veta1['obrat23'] = '4000';
        $veta1['dan23'] = '840';
        $veta1['opr_dane_zd'] = '-2000';
        $veta1['opr_dane_dan'] = '-420';
        $xml->DPHDP3->Veta6['dan_zocelk'] = '840';
        $january['xml'] = $xml->asXML();
        $original = $this->file($supplier, 1, $january);

        $january['xml'] = '<Pisemnost><DPHDP3><Veta1 obrat23="500" dan23="105" opr_dane_zd="500" opr_dane_dan="105"/>'
            . '<Veta6 dan_zocelk="105" dano="105"/></DPHDP3></Pisemnost>';
        $january['summary']['reference_submission_id'] = $original;
        $this->file($supplier, 1, $january, $original);

        $this->db->pdo()->prepare("UPDATE supplier SET vat_period='quarterly' WHERE id=?")->execute([$supplier]);
        $this->issuedInvoice($supplier, '2099-02-10', 4000, '3');
        self::assertSame([
            'final_percent' => 60, 'numerator' => 6000, 'denominator' => 10_000, 'kr_year' => 126.0,
        ], $builder->computeAnnualCoefficient($supplier, 2099));
        $december = (new \SimpleXMLElement($builder->build($supplier, 2099, 12)['xml']))->DPHDP3;
        self::assertSame('60', (string) $december->Veta5['koef_p20_vypor']);
        self::assertSame('', (string) $december->Veta1['opr_dane_zd']);
        $this->expectException(\MyInvoice\Service\Accounting\PostingException::class);
        $this->expectExceptionMessage('Opravované přiznání obsahuje opravu na ř. 14');
        $this->amendment($supplier, 1);
    }

    /** Ztráta i obnova v posledním období: ř. 52 a 53 dohromady dají roční nárok novým koeficientem. */
    public function testLastPeriodAmendmentRebalancesAnnualSettlement(): void
    {
        [$supplier, $issue] = $this->reducedLoss('2099-12-04');
        $this->issuedInvoice($supplier, '2099-01-20', 6000);
        foreach (range(1, 12) as $month) {
            $this->file($supplier, $month);
        }
        $this->restoreDeduction($supplier, $issue, '2099-12-20');
        $this->issuedInvoice($supplier, '2099-12-10', 4000, '3');

        $xml = (new \SimpleXMLElement($this->amendment($supplier, 12)['xml']))->DPHDP3;
        self::assertSame('4000', (string) $xml->Veta5['plnosv_kf']);
        self::assertSame('60', (string) $xml->Veta5['koef_p20_vypor']);
        self::assertSame((int) $xml->Veta6['odp_zocelk'], (int) $xml->Veta5['odp_uprav_kf'] + (int) $xml->Veta5['vypor_odp']);
        // Podáno 126 v lednu a 0 v prosinci (−50 na ř. 52, +50 na ř. 53), nárok za rok je 210 × 60 % = 126.
        self::assertSame('0', (string) $xml->Veta6['odp_zocelk']);
    }

    public function testMethodBMonthWithNegativeReducedDeductionAppliesCoefficient(): void
    {
        $supplier = $this->createSupplier('double_entry');
        $this->container->get(VatCoefficientRepository::class)->setProvisionalPercent($supplier, 2099, 40);
        $this->original($supplier, $this->item($supplier, 'B-NAKUP'), 'reduced');
        $credit = $this->original($supplier, $this->item($supplier, 'B-DOBROPIS'), 'reduced');
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items i JOIN purchase_invoices p ON p.id=i.purchase_invoice_id
            SET i.total_without_vat=-500,i.total_vat=-105,i.total_with_vat=-605,p.issue_date='2099-02-10',p.tax_date='2099-02-10',
                p.received_at='2099-02-10',p.document_kind='credit_note' WHERE i.id=?")->execute([$credit]);
        $this->issuedInvoice($supplier, '2099-01-20', 6000);
        $this->issuedInvoice($supplier, '2099-03-20', 4000, '3');

        $builder = $this->container->get(DphPriznaniBuilder::class);
        $february = (new \SimpleXMLElement($builder->build($supplier, 2099, 2)['xml']))->DPHDP3;
        self::assertSame('-105', (string) $february->Veta4['odp_sum_kr']);
        self::assertSame('-42', (string) $february->Veta5['odp_uprav_kf']);
        self::assertSame('-42', (string) $february->Veta6['odp_zocelk']);
        $deduction = 0;
        foreach (range(1, 12) as $month) {
            $deduction += (int) (new \SimpleXMLElement($builder->build($supplier, 2099, $month)['xml']))->DPHDP3->Veta6['odp_zocelk'];
        }
        self::assertSame((int) round((210 - 105) * 0.6), $deduction);
    }

    public function testQuarterlyLossCancelsEntireReducedPurchaseBeforeRounding(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'reduced');
        $this->container->get(\MyInvoice\Repository\VatCoefficientRepository::class)->setProvisionalPercent($supplier, 2099, 60);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '10');
        $this->approveVat($supplier, $issue, $line, '10', '10', '126.00');
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $first = (new \SimpleXMLElement($builder->build($supplier, 2099, 3, 'quarterly')['xml']))->DPHDP3;
        self::assertSame('-210', (string) $first->Veta4['odp_rezim']);
        self::assertSame(0, (int) $first->Veta4['odp_sum_kr']);
        self::assertSame('0', (string) $first->Veta6['odp_zocelk']);
        $last = (new \SimpleXMLElement($builder->build($supplier, 2099, 12, 'quarterly')['xml']))->DPHDP3;
        self::assertSame('0', (string) $last->Veta5['vypor_odp']);
    }

    public function testLaterEvidencePreparesAmendmentToOriginalFiledPeriod(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'full');
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->approveVat($supplier, $issue, $line, '4', '4', '84.00');
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $original = $builder->build($supplier, 2099, 2);
        $submissions = $this->container->get(\MyInvoice\Repository\TaxSubmissionRepository::class);
        $id = $submissions->archive($supplier, 'dphdp3', 2099, 2, null, $original['xml'], $original['summary'], 'passed', [], $this->userId);
        $submissions->markSubmitted($id, $supplier, '2099-03-20 12:00:00', 'EPO-2099', $this->userId);
        $assessment = $this->container->get(StockTaxAssessmentService::class)->document($supplier, (int) $issue['id'])['history'][0];
        $review = $this->container->get(\MyInvoice\Service\Stock\Tax\StockTaxVatReview::class);
        $reviewId = $review->record($supplier, (int) $assessment['id'], [
            'reviewed_on' => '2099-04-04', 'reason' => 'Později doloženo potvrzením', 'evidence_ref' => 'DOKLAD-01',
        ], $this->userId);
        self::assertSame('-84.00', $this->correction($supplier)['amount']);
        $posting = $this->container->get(PostingService::class);
        $journal = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '343', 'side' => 'debit', 'amount' => '84.00'],
            ['account_code' => '549', 'side' => 'credit', 'amount' => '84.00'],
        ], ['entry_date' => '2099-04-04', 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        self::assertSame($reviewId, $review->record($supplier, (int) $assessment['id'], ['journal_entry_id' => $journal], $this->userId));
        self::assertSame($original['xml'], $submissions->find($id, $supplier)['xml_content']);
        $diff = $builder->build($supplier, 2099, 2, variant: 'dodatecne', dZjist: '2099-04-04', reason: 'Později doloženo')['xml'];
        self::assertStringContainsString('odp_rez_nar="84"', $diff);
        $vatBook = $this->container->get(DphBookBuilder::class)->build($supplier, 2099, 2);
        $bookRows = array_merge(...array_column($vatBook['sections'], 'rows'));
        $restoration = array_values(array_filter($bookRows, static fn (array $row): bool => $row['direction'] === 'correction' && $row['vat'] === 84.0));
        self::assertCount(1, $restoration);
        self::assertSame('2099-02-04', $restoration[0]['tax_date']);
        self::assertSame('2099-04-04', $restoration[0]['accounting_date']);

        $check = $this->container->get(VatCrossCheckService::class);
        foreach ([2 => 84.0, 4 => -84.0] as $month => $difference) {
            $finding = $check->checkAccountBalanceVsReturn($supplier, 2099, $month, 'monthly')[0];
            self::assertFalse($finding['blocking']);
            self::assertSame($difference, $finding['explained']);
            self::assertCount(1, $finding['documents']);
            self::assertSame('timing_stock_vat_review', $finding['documents'][0]['reason']);
            self::assertSame($journal, $finding['documents'][0]['invoice_id']);
            self::assertSame('2099-02', $finding['documents'][0]['claim_period']);
            self::assertSame('2099-04-04', $finding['documents'][0]['entry_date']);
        }

        $unrelated = $posting->postDocument($supplier, 'manual', null, [
            ['account_code' => '343', 'side' => 'credit', 'amount' => '84.00'],
            ['account_code' => '549', 'side' => 'debit', 'amount' => '84.00'],
        ], ['entry_date' => '2099-04-04', 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $offset = $check->checkAccountBalanceVsReturn($supplier, 2099, 4, 'monthly')[0];
        self::assertTrue($offset['blocking']);
        self::assertSame(0.0, $offset['difference']);
        self::assertSame('extra_entry', array_column($offset['documents'], 'reason', 'invoice_id')[$unrelated]);

        // Simulace nesouladu uloženého podkladu ze starší instalace.
        $this->db->pdo()->prepare('UPDATE stock_tax_vat_reviews SET approved_amount = 84.01 WHERE supplier_id=? AND id=?')
            ->execute([$supplier, $reviewId]);
        foreach ([2, 4] as $month) {
            $finding = $check->checkAccountBalanceVsReturn($supplier, 2099, $month, 'monthly')[0];
            self::assertTrue($finding['blocking']);
            self::assertSame(0.0, $finding['explained']);
            self::assertSame('value_mismatch', array_column($finding['documents'], 'reason', 'invoice_id')[$journal]);
        }
    }

    public function testNativePackageUsesSavedSourceConversion(): void
    {
        [$supplier, $warehouse, $item, $receipt] = $this->company();
        $line = $this->original($supplier, $item, 'full');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE purchase_invoice_items SET quantity=1,unit='bal' WHERE id=?")->execute([$line]);
        $pdo->prepare("UPDATE stock_document_lines SET purchase_invoice_item_id=?,source_qty=1 WHERE supplier_id=? AND id=?")
            ->execute([$line, $supplier, $receipt['lines'][0]['id']]);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $service = $this->container->get(StockTaxAssessmentService::class);
        $preview = $service->previewVat($supplier, (int) $issue['id'], ['vat_treatment' => 'section77', 'vat_on' => '2099-02-04']);
        self::assertSame('0.400', $preview['sources'][0]['invoice_qty']);
        self::assertSame('4.000', $preview['sources'][0]['stock_qty']);
        self::assertSame('84.00', $preview['vat_amount']);
        $this->approveVat($supplier, $issue, $line, '0.400', '4', '84.00');
        self::assertSame('-84.00', $this->correction($supplier)['amount']);
    }

    public function testSourceWithNoDeductionRecordsZeroWithoutPosting(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'none');
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->approveVat($supplier, $issue, $line, '4', '4', '0');
        $record = $this->container->get(StockTaxAssessmentService::class)->document($supplier, (int) $issue['id'])['history'][0];
        self::assertSame('0.00', $record['vat_amount']);
        self::assertNull($record['vat_journal_entry_id']);
        self::assertSame([], $this->container->get(VatLedgerService::class)->stockSection77Corrections($supplier, '2099-02-01', '2099-02-28'));
    }

    public function testTaxChecklistOnlyShowsStockWarningsWhenEnabled(): void
    {
        $service = $this->container->get(\MyInvoice\Service\Tax\Return\PreFinalizeCheckService::class);
        $methodB = $this->createSupplier('double_entry');
        [$methodA] = $this->company();
        foreach ([$methodB, $methodA] as $supplier) {
            $result = $service->run($supplier, 2099, 'po', [], ['podklady' => [], 'result' => []]);
            $checks = array_column($result['checks'], 'key');
            foreach (['stock_tax_pending', 'stock_tax_cost_prior_period', 'stock_tax_cost_unallocated'] as $key) {
                self::assertSame($supplier === $methodA, in_array($key, $checks, true), $key);
            }
        }
    }

    public function testMethodBWithoutStockCorrectionKeepsExistingAnnualCalculation(): void
    {
        $supplier = $this->createSupplier('double_entry');
        $this->original($supplier, $this->item($supplier, 'B-REDUCED'), 'reduced');
        $repository = $this->container->get(\MyInvoice\Repository\VatCoefficientRepository::class);
        $repository->setProvisionalPercent($supplier, 2099, 60);
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $january = $builder->build($supplier, 2099, 1);
        $submissions = $this->container->get(\MyInvoice\Repository\TaxSubmissionRepository::class);
        $id = $submissions->archive($supplier, 'dphdp3', 2099, 1, null, $january['xml'], $january['summary'], 'passed', [], $this->userId);
        $submissions->markSubmitted($id, $supplier, '2099-02-02 12:00:00', 'EPO-B', $this->userId);
        $repository->setProvisionalPercent($supplier, 2099, 80);
        $december = new \SimpleXMLElement($builder->build($supplier, 2099, 12)['xml']);
        self::assertSame('42', (string) $december->DPHDP3->Veta5['vypor_odp']);
    }

    public function testFilingSnapshotTakesPriorityOverCurrentSection76Estimate(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'reduced');
        $repository = $this->container->get(\MyInvoice\Repository\VatCoefficientRepository::class);
        $repository->setProvisionalPercent($supplier, 2099, 60);
        $builder = $this->container->get(DphPriznaniBuilder::class);
        $january = $builder->build($supplier, 2099, 1);
        $submissions = $this->container->get(\MyInvoice\Repository\TaxSubmissionRepository::class);
        $id = $submissions->archive($supplier, 'dphdp3', 2099, 1, null, $january['xml'], $january['summary'], 'passed', [], $this->userId);
        $submissions->markSubmitted($id, $supplier, '2099-02-02 12:00:00', 'EPO-01', $this->userId);
        $repository->setProvisionalPercent($supplier, 2099, 80);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->approveVat($supplier, $issue, $line, '4', '4', '50.40');
        self::assertSame('-50.40', $this->correction($supplier)['amount']);
        $december = new \SimpleXMLElement($builder->build($supplier, 2099, 12)['xml']);
        self::assertSame('67', (string) $december->DPHDP3->Veta5['vypor_odp']);
    }

    public function testSettledSourceYearDeterminesAmountDespiteLaterYearCoefficient(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'reduced');
        $repository = $this->container->get(\MyInvoice\Repository\VatCoefficientRepository::class);
        $repository->setProvisionalPercent($supplier, 2099, 50);
        $repository->settleYear($supplier, 2099, 60, 6, 10, $this->userId);
        $repository->setProvisionalPercent($supplier, 2100, 80);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2100, '2100-01-01', '2100-12-31');
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->approveVat($supplier, $issue, $line, '4', '4', '50.40', vatDate: '2100-01-15');
        $return = $this->container->get(DphPriznaniBuilder::class)->build($supplier, 2100, 1);
        self::assertStringContainsString('odp_rez_nar="-50"', $return['xml']);
        self::assertStringNotContainsString('odp_uprav_kf=', $return['xml']);
    }

    public function testRestrictedGoodsNeedEvidenceBeforeDisposalBecomesDeductible(): void
    {
        [$supplier, $warehouse, $item] = $this->company();
        $issue = $this->issue($supplier, $warehouse, $item, 'disposal', '4');
        $assessment = $this->container->get(StockTaxAssessmentService::class);
        $input = [
            'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => 'documented_disposal',
            'reason' => 'Likvidace potravin podle protokolu', 'evidence_ref' => 'LIK-01', 'vat_treatment' => 'documented_loss',
            'protocol' => ['cause' => 'Potraviny nelze uvádět do oběhu', 'procedure' => 'Smluvní odběr', 'place' => 'Sklad',
                'disposition' => 'Předáno k likvidaci', 'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'LIK-01',
                'performed_on' => '2099-01-12', 'time' => '09:45', 'restricted_goods' => 'cannot_be_circulated'],
        ];
        try {
            $assessment->approve($supplier, (int) $issue['id'], $input, $this->userId);
            self::fail('Likvidace vyžaduje doložit zákaz dalšího uvedení potravin do oběhu.');
        } catch (StockException $error) {
            self::assertSame('stock_tax_invalid', $error->errorCode);
        }
        $input['protocol']['restricted_goods_ref'] = 'Záznam o ověření povinných podmínek oběhu';
        $assessment->approve($supplier, (int) $issue['id'], $input, $this->userId);
        self::assertSame(0.0, $this->container->get(NonDeductibleCostsService::class)->sum($supplier, '2099-01-01', '2099-12-31'));
    }

    public static function giftLimits(): array
    {
        return ['limit' => [500.0, true], 'nad limitem' => [500.01, false]];
    }

    #[DataProvider('giftLimits')]
    public function testGiftIncomeAndVatRequireSeparateAssessment(float $unitCost, bool $qualifies): void
    {
        [$supplier, $warehouse, $item] = $this->company($unitCost);
        $issue = $this->issue($supplier, $warehouse, $item, 'donation', '1');
        $assessment = $this->container->get(StockTaxAssessmentService::class);
        $input = [
            'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => 'promotional_gift',
            'reason' => 'Označený reklamní předmět', 'evidence_ref' => 'DAR-01', 'gift_requirements_confirmed' => true,
            'vat_treatment' => 'not_applicable', 'gift_vat_basis' => 'economic_gift', 'gift_vat_ref' => 'DAR-DPH-01',
        ];
        if (!$qualifies) {
            $this->expectException(StockException::class);
            $this->expectExceptionMessage('nepřekročit 500 Kč bez DPH');
        }
        $assessment->approve($supplier, (int) $issue['id'], $input, $this->userId);
        $proof = $assessment->document($supplier, (int) $issue['id'])['history'][0]['proof'];
        self::assertSame('500.00', $proof['gift_unit_value']);
        self::assertSame('economic_gift', $proof['gift_vat_basis']);
    }

    public static function revaluationCases(): array
    {
        return [
            'vážený průměr bez náhrady' => [false, null, 120, 400.0, 480.0],
            'FIFO s náhradou' => [true, '350.00', 120, 50.0, 130.0],
            'vážený průměr slevy' => [false, '350.00', 80, 50.0, 0.0],
        ];
    }

    #[DataProvider('revaluationCases')]
    public function testRevaluationFollowsApprovedShortage(bool $fifo, ?string $compensation, float $price, float $before, float $after): void
    {
        [$supplier, $warehouse, $item, $receipt] = $this->company(openingFifo: $fifo);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET stock_a_settlements=1,accounting_enabled=1 WHERE id=?')->execute([$supplier]);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $post = $this->container->get(PostingService::class);
        $meta = ['entry_date' => '2099-02-01', 'posted_by' => $this->userId];
        $income = $compensation === null ? 'nondeductible' : 'compensated';
        $compensationId = $compensation === null ? null : $post->postDocument($supplier, 'manual', null, [
            ['account_code' => '378', 'side' => 'debit', 'amount' => $compensation],
            ['account_code' => '648', 'side' => 'credit', 'amount' => $compensation],
        ], $meta);
        $assessment = $this->container->get(StockTaxAssessmentService::class);
        $assessment->approve($supplier, (int) $issue['id'], [
            'accounting_revision' => (int) $issue['accounting_revision'], 'income_treatment' => $income,
            'compensation_entry_id' => $compensationId, 'reason' => 'Manko', 'evidence_ref' => 'INV-01', 'vat_treatment' => 'not_applicable',
            'protocol' => ['cause' => 'Manko', 'procedure' => 'Přepočet', 'place' => 'Sklad', 'disposition' => 'Vyřazení',
                'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'INV-01', 'performed_on' => '2099-01-12', 'time' => '09:45'],
        ], $this->userId);

        $costs = $this->container->get(NonDeductibleCostsService::class);
        self::assertSame($before, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        $invoice = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2099-02-01']);
        $invoiceItem = $this->purchaseInvoiceItem($invoice, $item, '10', $price);
        $pdo->prepare("UPDATE purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id=p.id
            SET p.total_without_vat=i.total_without_vat,p.total_vat=i.total_vat,p.total_with_vat=i.total_with_vat WHERE p.supplier_id=? AND p.id=?")->execute([$supplier, $invoice]);
        $post->postDocument($supplier, 'purchase_invoice', $invoice, $post->buildFromPurchaseInvoice($supplier, $invoice), $meta);
        $matching = $this->container->get(StockPurchaseMatchingService::class);
        $receiptId = (int) $receipt['lines'][0]['id'];
        $key = '23ab3412-12ab-00ef-aaaa-123456789ac0';
        try {
            $matching->create($supplier, $invoice, $invoiceItem, $receiptId, '10', false, $key, $this->userId, correctionDate: '2099-02-01');
            self::fail('Párování vyžaduje potvrzený dopad.');
        } catch (StockException $error) {
            self::assertSame('stock_match_price_difference', $error->errorCode);
            $match = $matching->create($supplier, $invoice, $invoiceItem, $receiptId, '10', true, $key, $this->userId,
                $error->details['difference'], $error->details['expected_impact'], '2099-02-01');
        }
        self::assertSame($after, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
        self::assertSame($after, $this->container->get(DppoReturnDataProvider::class)->gather($supplier, 2099)['non_deductible_costs']);
        self::assertSame('400.00', $assessment->document($supplier, (int) $issue['id'])['history'][0]['book_cost']);
        $matching->unlink($supplier, $invoice, (int) $match['id'], $this->userId, '2099-02-03');
        self::assertSame($before, $costs->sum($supplier, '2099-01-01', '2099-12-31'));
    }

    private function company(float $unitCost = 100, bool $openingFifo = false): array
    {
        $supplier = $this->createSupplier('double_entry');
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET stock_method='A',stock_a_tax=1,stock_fifo_accounting_from=? WHERE id=?")->execute([$openingFifo ? '2099-01-01' : null, $supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id,starts_on,method) VALUES (?,'2099-01-01','A')")->execute([$supplier]);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'AUDIT-780-TAX');
        $receipt = $this->receiveStock($supplier, $warehouse, $item, '10', $unitCost);
        return [$supplier, $warehouse, $item, $receipt];
    }

    private function original(int $supplier, int $item, string $regime): int
    {
        self::assertSame(21.0, (float) $this->vatRatePercent);
        $id = $this->purchaseInvoice($supplier, $this->client($supplier), ['issue_date' => '2099-01-10']);
        $line = $this->purchaseInvoiceItem($id, $item, '10', 100);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET tax_date='2099-01-10',vat_deduction=?,vat_deduction_percent=? WHERE id=?")
            ->execute([$regime, $regime === 'proportional' ? 60 : 100, $id]);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET vat_classification_code='40' WHERE id=?")->execute([$line]);
        return $line;
    }

    private function issue(int $supplier, int $warehouse, int $item, string $purpose, string $qty): array
    {
        $draft = $this->documents->create($supplier, [
            'doc_type' => 'issue', 'warehouse_id' => $warehouse, 'doc_date' => '2099-01-12',
            'accounting_purpose' => $purpose, 'description' => 'Nativní výdejka auditu způsobu A',
            'lines' => [['stock_item_id' => $item, 'qty' => $qty]],
        ], $this->userId);
        return $this->documents->post($supplier, (int) $draft['id'], $this->userId);
    }

    private function approveVat(int $supplier, array $issue, int $line, string $invoiceQty, string $stockQty, string $vat, string $expenseAccount = '549', string $vatDate = '2099-02-04'): void
    {
        $this->container->get(StockTaxAssessmentService::class)->approve($supplier, (int) $issue['id'], [
            'accounting_revision' => (int) $issue['accounting_revision'],
            'income_treatment' => 'nondeductible', 'vat_treatment' => 'section77', 'vat_expense_account' => $expenseAccount,
            'vat_on' => $vatDate, 'reason' => 'Nedoložená ztráta', 'evidence_ref' => 'DÚ-2099-001',
            'vat_sources' => [['purchase_invoice_item_id' => $line, 'invoice_qty' => $invoiceQty, 'stock_qty' => $stockQty,
                'claimed_vat' => $vat, 'deduction_until' => '2101-12-31', 'evidence_ref' => 'PF-01']],
            'protocol' => ['cause' => 'Zjištění při inventuře', 'procedure' => 'Fyzické ověření', 'place' => 'Sklad 1',
                'disposition' => 'Vyřazeno z evidence', 'responsible_person' => 'Jan Vzor', 'evidence_ref' => 'P-2099-001',
                'performed_on' => $vatDate, 'time' => '09:45'],
        ], $this->userId);
    }

    private function correction(int $supplier): array
    {
        return $this->container->get(VatLedgerService::class)->stockSection77Corrections($supplier, '2099-02-01', '2099-02-28')[0];
    }

    /** @return array{int, array<string,mixed>} firma se zálohovým koeficientem 60 % a ztrátou 4 z 10 kusů */
    private function reducedLoss(string $vatDate = '2099-02-04'): array
    {
        [$supplier, $warehouse, $item] = $this->company();
        $line = $this->original($supplier, $item, 'reduced');
        $this->container->get(VatCoefficientRepository::class)->setProvisionalPercent($supplier, 2099, 60);
        $issue = $this->issue($supplier, $warehouse, $item, 'shortage', '4');
        $this->approveVat($supplier, $issue, $line, '4', '4', '50.40', vatDate: $vatDate);
        return [$supplier, $issue];
    }

    private function restoreDeduction(int $supplier, array $issue, string $date = '2099-04-04'): void
    {
        $assessment = $this->container->get(StockTaxAssessmentService::class)->document($supplier, (int) $issue['id'])['history'][0];
        $review = $this->container->get(\MyInvoice\Service\Stock\Tax\StockTaxVatReview::class);
        $review->record($supplier, (int) $assessment['id'], [
            'reviewed_on' => $date, 'reason' => 'Později doloženo potvrzením', 'evidence_ref' => 'DOKLAD-01',
        ], $this->userId);
        $journal = $this->container->get(PostingService::class)->postDocument($supplier, 'manual', null, [
            ['account_code' => '343', 'side' => 'debit', 'amount' => '84.00'],
            ['account_code' => '549', 'side' => 'credit', 'amount' => '84.00'],
        ], ['entry_date' => $date, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $review->record($supplier, (int) $assessment['id'], ['journal_entry_id' => $journal], $this->userId);
    }

    /** Vystavená faktura na ř. 1, s kódem `3` osvobozená na ř. 50. */
    private function issuedInvoice(int $supplier, string $date, float $base, string $code = '1'): int
    {
        $id = $this->invoiceDraft($supplier, $this->client($supplier), 'invoice',
            ['issue_date' => $date, 'due_date' => $date, 'varsymbol' => str_replace('-', '', $date) . $code]);
        $line = $this->invoiceItem($id, null, null, '1', $base);
        $vat = $code === '1' ? round($base * 0.21, 2) : 0.0;
        $this->db->pdo()->prepare('UPDATE invoice_items SET vat_classification_code=?,vat_rate_snapshot=?,total_vat=?,total_with_vat=? WHERE id=?')
            ->execute([$code, $vat > 0 ? 21 : 0, $vat, $base + $vat, $line]);
        $this->db->pdo()->prepare("UPDATE invoices SET status='issued',total_without_vat=?,total_vat=?,total_with_vat=? WHERE id=?")
            ->execute([$base, $vat, $base + $vat, $id]);
        return $id;
    }

    private function amendment(int $supplier, int $month): array
    {
        return $this->container->get(DphPriznaniBuilder::class)
            ->build($supplier, 2099, $month, variant: 'dodatecne', dZjist: '2100-02-04', reason: 'Oprava údajů');
    }

    /** Archivuje a označí za podané; s `$reference` jako dodatečné. */
    private function file(int $supplier, int $month, ?array $return = null, ?int $reference = null): int
    {
        $return ??= $this->container->get(DphPriznaniBuilder::class)->build($supplier, 2099, $month);
        $submissions = $this->container->get(\MyInvoice\Repository\TaxSubmissionRepository::class);
        $id = $submissions->archive($supplier, 'dphdp3', 2099, $month, null, $return['xml'], $return['summary'], 'passed', [],
            $this->userId, $reference === null ? 'B' : 'D');
        $submissions->markSubmitted($id, $supplier, $reference === null ? sprintf('2099-%02d-28 12:00:00', $month) : '2100-02-20 12:00:00',
            'EPO-' . $id, $this->userId);
        return $id;
    }
}
