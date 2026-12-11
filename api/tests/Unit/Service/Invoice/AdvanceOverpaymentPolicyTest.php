<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Invoice;

use MyInvoice\Service\Invoice\AdvanceOverpaymentPolicy;
use MyInvoice\Service\Validation\InvoiceAmountPolicy;
use PHPUnit\Framework\TestCase;

final class AdvanceOverpaymentPolicyTest extends TestCase
{
    public function testDeductionsUpToSupplyAreAlwaysAllowed(): void
    {
        self::assertFalse(AdvanceOverpaymentPolicy::exceedsSupply(10296.50, 10296.50, 0.01));
        self::assertTrue(AdvanceOverpaymentPolicy::allows(10296.50, 10000.00, [500.00, 0.0], 0.01), 'Pod plněním smí zůstat zbytek zálohy.');
    }

    public function testOverpaymentNeedsEveryAdvanceDrawnWhole(): void
    {
        self::assertTrue(AdvanceOverpaymentPolicy::exceedsSupply(10296.50, 12000.00, 0.01));
        self::assertTrue(AdvanceOverpaymentPolicy::allows(10296.50, 12000.00, array_fill(0, 12, 0.0), 0.01));
        self::assertTrue(AdvanceOverpaymentPolicy::allows(10296.50, 12000.00, [0.004, 0.0], 0.01), 'Haléřová tolerance.');
        self::assertFalse(AdvanceOverpaymentPolicy::allows(10296.50, 12000.00, [0.0, 400.00], 0.01), 'Záloha čerpaná zčásti: přeplatek nejde přiřadit.');
        self::assertStringContainsString('celou', AdvanceOverpaymentPolicy::rejectionMessage(12000.00, 10296.50));
    }

    public function testOverpaidFinalDrawingAdvancesByLinesIsNotAutoPaid(): void
    {
        $invoice = [
            'invoice_type'      => 'invoice',
            'parent_invoice_id' => null,
            'amount_to_pay'     => -1703.50,
            'items'             => [['advance_invoice_id' => 11, 'total_with_vat' => -1000.00]],
        ];
        self::assertFalse(InvoiceAmountPolicy::shouldAutoMarkPaidOnIssue($invoice), 'Přeplatek na pohledávce čeká na vrácení.');
        self::assertTrue(InvoiceAmountPolicy::shouldAutoMarkPaidOnIssue(['amount_to_pay' => 0.0] + $invoice), 'Plně kryté vyúčtování dál zaplacené.');
        self::assertTrue(InvoiceAmountPolicy::shouldAutoMarkPaidOnIssue(['parent_invoice_id' => 11] + $invoice), 'Finál s vazbou na proformu beze změny.');
        self::assertTrue(InvoiceAmountPolicy::canBeMarkedPaid($invoice), 'Vrácení jde označit.');
    }
}
