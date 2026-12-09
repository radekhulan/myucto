<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Invoice;

use MyInvoice\Service\Invoice\InvoiceRetention;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pravidla pozastávky nad jedním dokladem: platby kryjí nejdřív část k úhradě nyní,
 * výzva k platbě (QR) zní jen na splatnou část a po splatnosti je jen část, jejíž
 * splatnost uplynula. Celkem 1 000, pozastávka 100, splatnost 2026-12-01.
 */
final class InvoiceRetentionTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function invoice(float $paid, ?string $retentionDue = '2027-06-01'): array
    {
        return [
            'invoice_type' => 'invoice', 'amount_to_pay' => 1000.0, 'total_with_vat' => 1000.0,
            'paid_total' => $paid, 'due_date' => '2026-12-01',
            'retention_mode' => 'amount', 'retention_percent' => null, 'retention_amount' => 100.0,
            'retention_due_date' => $retentionDue,
        ];
    }

    /** @return array<string,array{float,float,float}> */
    public static function payments(): array
    {
        return [
            'nic'                 => [0.0, 900.0, 100.0],
            'část nyní zčásti'    => [500.0, 400.0, 100.0],
            'část nyní celá'      => [900.0, 0.0, 100.0],
            'i část pozastávky'   => [950.0, 0.0, 50.0],
            'vše'                 => [1000.0, 0.0, 0.0],
        ];
    }

    #[DataProvider('payments')]
    public function testPaymentsCoverAmountDueNowFirst(float $paid, float $now, float $retention): void
    {
        $invoice = self::invoice($paid);
        self::assertEqualsWithDelta($now, InvoiceRetention::outstandingNow($invoice), 0.001);
        self::assertEqualsWithDelta($retention, InvoiceRetention::outstandingRetention($invoice), 0.001);
        self::assertSame($retention < 0.005, InvoiceRetention::state($invoice, '2026-12-10')['paid']);
    }

    public function testPayableNowAndQrDueDateFollowRetentionDueDate(): void
    {
        self::assertEqualsWithDelta(900.0, InvoiceRetention::payableNow(self::invoice(0.0), '2026-12-10'), 0.001);
        self::assertSame('2026-12-01', InvoiceRetention::payableDueDate(self::invoice(0.0)));

        self::assertEqualsWithDelta(0.0, InvoiceRetention::payableNow(self::invoice(900.0), '2027-05-31'), 0.001,
            'Pozastávka před splatností se k platbě nevyzývá.');
        self::assertEqualsWithDelta(100.0, InvoiceRetention::payableNow(self::invoice(900.0), '2027-06-01'), 0.001,
            'Ode dne splatnosti pozastávky se k ní vyzývá.');
        self::assertSame('2027-06-01', InvoiceRetention::payableDueDate(self::invoice(900.0)));

        self::assertEqualsWithDelta(0.0, InvoiceRetention::payableNow(self::invoice(900.0, null), '2099-01-01'), 0.001,
            'Pozastávka do dokončení díla se k platbě nevyzývá nikdy.');
        self::assertNull(InvoiceRetention::payableDueDate(self::invoice(900.0, null)));
    }

    public function testOverdueAmountCountsOnlyPastDueParts(): void
    {
        self::assertEqualsWithDelta(0.0, InvoiceRetention::overdueAmount(self::invoice(0.0), '2026-12-01'), 0.001, 'Den splatnosti ještě není prodlení.');
        self::assertEqualsWithDelta(900.0, InvoiceRetention::overdueAmount(self::invoice(0.0), '2026-12-02'), 0.001);
        self::assertEqualsWithDelta(900.0, InvoiceRetention::overdueAmount(self::invoice(0.0), '2026-12-01', true), 0.001);
        self::assertEqualsWithDelta(0.0, InvoiceRetention::overdueAmount(self::invoice(900.0), '2027-06-01'), 0.001);
        self::assertEqualsWithDelta(100.0, InvoiceRetention::overdueAmount(self::invoice(900.0), '2027-06-02'), 0.001);
        self::assertEqualsWithDelta(1000.0, InvoiceRetention::overdueAmount(self::invoice(0.0), '2027-06-02'), 0.001);
        self::assertEqualsWithDelta(0.0, InvoiceRetention::overdueAmount(self::invoice(900.0, null), '2099-01-01'), 0.001);

        self::assertSame('2026-12-01', InvoiceRetention::overdueSince(self::invoice(500.0), '2027-07-01'));
        self::assertSame('2027-06-01', InvoiceRetention::overdueSince(self::invoice(900.0), '2027-07-01'));
        self::assertNull(InvoiceRetention::overdueSince(self::invoice(900.0), '2027-01-01'));
    }

    public function testAmountRulesAndTypeRestriction(): void
    {
        self::assertEqualsWithDelta(60.5, InvoiceRetention::computeAmount('percent', 5.0, null, 1210.0), 0.001);
        self::assertEqualsWithDelta(250.0, InvoiceRetention::computeAmount('amount', null, 250.0, 1210.0), 0.001);
        self::assertNull(InvoiceRetention::amountViolation(100.0, 1000.0));
        self::assertNotNull(InvoiceRetention::amountViolation(1000.0, 1000.0));
        self::assertNotNull(InvoiceRetention::amountViolation(0.0, 1000.0));
        self::assertTrue(InvoiceRetention::supportsType('invoice'));
        foreach (['proforma', 'credit_note', 'cancellation', 'penalty', 'rent_calendar', 'advance_calendar', 'tax_document'] as $type) {
            self::assertFalse(InvoiceRetention::supportsType($type), $type);
        }
        $credit = self::invoice(0.0);
        $credit['invoice_type'] = 'credit_note';
        self::assertFalse(InvoiceRetention::has($credit));
    }

    public function testExplicitNullModeRemovesRetentionEvenWithStoredValues(): void
    {
        $merged = InvoiceRetention::mergeStored(['retention_mode' => null], self::invoice(0.0));
        self::assertNull(InvoiceRetention::input($merged)['mode']);

        $kept = InvoiceRetention::mergeStored(['retention_due_date' => '2027-09-01'], self::invoice(0.0));
        $input = InvoiceRetention::input($kept);
        self::assertSame('amount', $input['mode']);
        self::assertEqualsWithDelta(100.0, $input['amount'], 0.001);
        self::assertSame('2027-09-01', $input['due_date']);
    }
}
