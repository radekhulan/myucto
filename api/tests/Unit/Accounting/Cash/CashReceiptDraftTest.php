<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting\Cash;

use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\Accounting\Cash\CashReceiptDraft;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CashReceiptDraftTest extends TestCase
{
    private const OPTIONS = ['cash_register_id' => 17, 'date' => '2026-03-04'];

    public function testTwoRatesAndVendorSnapshotArePreserved(): void
    {
        $invoice = $this->receipt();
        $draft = CashReceiptDraft::fromInvoice($invoice, self::OPTIONS);
        self::assertSame('out', $draft['doc_type']);
        self::assertSame('purchase', $draft['purpose']);
        self::assertFalse($draft['post']);
        self::assertSame('Servis na účtence', $draft['partner_name']);
        self::assertSame('Účtenka XYZ · Údržba', $draft['description']);
        self::assertSame('518.100', $draft['counter_account_code']);
        self::assertSame(233.0, $draft['total_amount']);
        self::assertSame('2026-03-03', $draft['tax_date']);
        self::assertSame([
            ['vat_rate' => 12.0, 'base_amount' => 100.0, 'vat_amount' => 12.0],
            ['vat_rate' => 21.0, 'base_amount' => 100.0, 'vat_amount' => 21.0],
        ], $draft['vat_lines']);
    }

    public function testNonPayerTakesGrossExpenseWithoutInputVat(): void
    {
        $invoice = $this->receipt();
        $invoice['vat_treatment']['tenant_is_vat_payer'] = false;
        $draft = CashReceiptDraft::fromInvoice($invoice, self::OPTIONS);
        self::assertSame('none', $draft['vat_mode']);
        self::assertSame([], $draft['vat_lines']);
        self::assertSame(233.0, $draft['total_amount']);
    }

    public function testDifferentItemAccountsRequireAnExplicitChoice(): void
    {
        $invoice = $this->receipt();
        $invoice['items'][1]['expense_account_code'] = '501';
        $draft = CashReceiptDraft::fromInvoice($invoice, self::OPTIONS + ['expense_account_code' => '518.200']);
        self::assertSame('518.200', $draft['counter_account_code']);
        $this->expectException(CashException::class);
        CashReceiptDraft::fromInvoice($invoice, self::OPTIONS);
    }

    #[TestWith([['status' => 'received'], 'receipt_draft_required'])]
    #[TestWith([['document_kind' => 'invoice'], 'receipt_draft_required'])]
    #[TestWith([['currency' => 'EUR'], 'receipt_currency'])]
    #[TestWith([['settled_outside_amount' => 5], 'receipt_settled'])]
    #[TestWith([['paid_amount' => 1], 'receipt_settled'])]
    #[TestWith([['advance_paid_amount' => 1], 'receipt_settled'])]
    #[TestWith([['vendor_snapshot' => ['country_iso2' => 'SK']], 'receipt_special'])]
    #[TestWith([['reverse_charge' => true], 'receipt_special'])]
    #[TestWith([['tax_deductible' => false], 'receipt_special'])]
    #[TestWith([['vat_overrides' => [21 => 20]], 'receipt_special'])]
    #[TestWith([['items' => [['stock_item_id' => 3]]], 'receipt_item_special'])]
    #[TestWith([['items' => [['purchase_order_line_id' => 7]]], 'receipt_item_special'])]
    #[TestWith([['items' => [['expense_kind' => 'small_asset']]], 'receipt_item_special'])]
    #[TestWith([['items' => [['accrual_from' => '2026-01-01']]], 'receipt_item_special'])]
    #[TestWith([['items' => [['item_kind' => 'text']]], 'receipt_items'])]
    #[TestWith([['total_vat' => 33.01], 'receipt_totals'])]
    #[TestWith([['rounding' => -0.01], 'receipt_rounding'])]
    #[TestWith([['tax_date' => null], 'receipt_tax_date'])]
    #[TestWith([['tax_date' => '2026-02-28'], 'receipt_claim_date'])]
    #[TestWith([['received_at_source' => 'manual', 'received_at' => '2026-04-01'], 'receipt_claim_date'])]
    #[TestWith([['vendor_is_vat_payer' => false], 'receipt_vat'])]
    #[TestWith([['vat_deduction' => 'proportional'], 'receipt_vat'])]
    public function testRefusesLossyConversions(array $override, string $code): void
    {
        try {
            CashReceiptDraft::fromInvoice($override + $this->receipt(), self::OPTIONS);
            self::fail('Převod měl být odmítnut.');
        } catch (CashException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }

    private function receipt(): array
    {
        return [
            'document_kind' => 'receipt', 'status' => 'draft', 'currency' => 'CZK', 'vendor_invoice_number' => 'XYZ',
            'issue_date' => '2026-03-04', 'tax_date' => '2026-03-03', 'received_at_source' => 'import', 'received_at' => '2026-04-01',
            'vendor_snapshot' => ['company_name' => 'Servis na účtence', 'country_iso2' => 'CZ'],
            'vendor_company_name' => 'Aktuální název', 'vendor_ic' => '12345678', 'vendor_dic' => 'CZ12345678',
            'total_without_vat' => 200, 'total_vat' => 33, 'total_with_vat' => 233, 'amount_to_pay' => 233, 'rounding' => 0,
            'paid_amount' => 0, 'advance_paid_amount' => 0, 'settled_outside_amount' => 0,
            'vendor_is_vat_payer' => true, 'tax_deductible' => true, 'vat_deduction' => 'full',
            'items' => [
                ['description' => 'Údržba', 'expense_account_code' => '518.100'],
                ['description' => 'Servis', 'expense_account_code' => '518.100'],
            ],
            'vat_treatment' => ['tenant_is_vat_payer' => true, 'items' => [
                ['effective_code' => '41', 'state' => 'claim'],
                ['effective_code' => '40', 'state' => 'claim'],
            ]],
            'vat_breakdown' => [
                ['without_vat' => 100, 'vat' => 12, 'vat_rate' => 12],
                ['without_vat' => 100, 'vat' => 21, 'vat_rate' => 21],
            ],
        ];
    }
}
