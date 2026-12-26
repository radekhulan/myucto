<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Validation;

use MyInvoice\Service\Invoice\InvoicePaidState;
use MyInvoice\Service\Validation\InvoiceAmountPolicy;
use MyInvoice\Service\Validation\InvoiceValidation;
use PHPUnit\Framework\TestCase;

final class ZeroInvoicePolicyTest extends TestCase
{
    private const VAT_RATES = [1 => 21.0, 2 => 0.0];

    /**
     * @param list<float|int> $prices ceny řádků s množstvím 1
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private static function invoice(array $prices, array $overrides = []): array
    {
        return $overrides + [
            'invoice_type' => 'invoice',
            'client_id' => 1,
            'advance_paid_amount' => 0,
            'reverse_charge' => false,
            'items' => array_map(static fn (float|int $price): array => [
                'description' => 'Řádek', 'quantity' => 1, 'unit_price_without_vat' => $price, 'vat_rate_id' => 1,
            ], $prices),
        ];
    }

    /** @param array<string,mixed> $data */
    private static function error(array $data, bool $allowZero, bool $allowRefund = false): ?string
    {
        return InvoiceAmountPolicy::validatePositiveAmountToPay($data, self::VAT_RATES, $allowRefund, 'CZK', $allowZero);
    }

    public function testInteractiveDraftAllowsZeroWhileAutomaticValidationRemainsStrict(): void
    {
        $data = self::invoice([12000, -12000]);

        self::assertSame(InvoiceAmountPolicy::NON_POSITIVE_DRAFT_MESSAGE, self::error($data, false));
        self::assertSame(InvoiceAmountPolicy::NON_POSITIVE_DRAFT_MESSAGE, self::error($data, false, true));
        self::assertNull(self::error($data, true));

        self::assertArrayHasKey('amount_to_pay', InvoiceValidation::invoice($data, self::VAT_RATES));
        self::assertArrayNotHasKey('amount_to_pay', InvoiceValidation::invoice(
            $data, self::VAT_RATES, currencyCode: 'CZK', allowZeroInvoice: true,
        ));
    }

    public function testFreeItemsAndFullDiscountAreZeroInvoices(): void
    {
        self::assertNull(self::error(self::invoice([0]), true), 'Zboží zdarma za 0 Kč.');
        self::assertNull(self::error(self::invoice([500], ['discount_percent' => 100]), true), 'Sleva 100 % na doklad.');
        self::assertNotNull(self::error(self::invoice([1000], ['advance_paid_amount' => 1210]), true), 'Celé uhrazeno předem.');
    }

    public function testNegativeAmountNeedsItsOwnSwitch(): void
    {
        $data = self::invoice([1000, -1500]);

        self::assertSame(InvoiceAmountPolicy::NON_POSITIVE_DRAFT_MESSAGE, self::error($data, true));
        self::assertNull(self::error($data, true, true));
        self::assertSame(
            InvoiceAmountPolicy::NON_POSITIVE_DRAFT_MESSAGE,
            self::error(self::invoice([-1500]), true, true),
            'Jen záporné řádky patří na dobropis.',
        );
    }

    public function testProformaIsNeverZero(): void
    {
        self::assertSame(
            InvoiceAmountPolicy::NON_POSITIVE_DRAFT_MESSAGE,
            self::error(self::invoice([12000, -12000], ['invoice_type' => 'proforma']), true, true),
        );
    }

    public function testAmountRoundedToZeroIsAZeroInvoice(): void
    {
        $cash = ['payment_method' => 'cash', 'rounding_mode' => 'auto'];

        self::assertNull(self::error(self::invoice([100, -100.20], $cash), true), 'Hotově −0,24 Kč se zaokrouhlí na 0.');
        self::assertSame(
            InvoiceAmountPolicy::NON_POSITIVE_DRAFT_MESSAGE,
            self::error(self::invoice([100, -100.20]), true),
            'Bez zaokrouhlení zůstává částka záporná.',
        );
        self::assertSame(
            InvoiceAmountPolicy::NON_POSITIVE_DRAFT_MESSAGE,
            self::error(self::invoice([-0.20], $cash), true),
            'Jen záporný řádek není nulová faktura.',
        );
    }

    public function testStoredZeroInvoice(): void
    {
        $stored = self::invoice([12000, -12000], ['amount_to_pay' => 0.0, 'parent_invoice_id' => null]);

        self::assertTrue(InvoiceAmountPolicy::isZeroInvoice($stored));
        self::assertFalse(InvoiceAmountPolicy::isZeroInvoice(['advance_paid_amount' => 100] + $stored));
        self::assertFalse(InvoiceAmountPolicy::isZeroInvoice(['items' => [['manual_price' => true] + self::invoice([0])['items'][0]]] + $stored));
        self::assertFalse(InvoiceAmountPolicy::isZeroInvoice(self::invoice([0])));
        self::assertFalse(InvoiceAmountPolicy::isZeroInvoice(['amount_to_pay' => 0.01] + $stored));
        self::assertFalse(InvoiceAmountPolicy::isZeroInvoice(['amount_to_pay' => -5.0] + $stored));
        self::assertFalse(InvoiceAmountPolicy::isZeroInvoice(['invoice_type' => 'proforma'] + $stored));
        self::assertFalse(InvoiceAmountPolicy::isZeroInvoice(['invoice_type' => 'credit_note'] + $stored));
        self::assertFalse(InvoiceAmountPolicy::isZeroInvoice(['parent_invoice_id' => 7] + $stored), 'Krytou zálohou řeší záloha.');
        self::assertFalse(InvoiceAmountPolicy::isZeroInvoice(['items' => [self::invoice([-0.2])['items'][0]]] + $stored));

        self::assertFalse(InvoiceAmountPolicy::shouldAutoMarkPaidOnIssue($stored), 'Bez zálohy to není doklad krytý zálohou.');
    }

    public function testNothingToPayIsOnlyTheZeroTotal(): void
    {
        $zero = ['invoice_type' => 'invoice', 'total_with_vat' => 0.0, 'amount_to_pay' => 0.0, 'paid_total' => 0.0];

        self::assertTrue(InvoicePaidState::nothingToPay($zero));
        self::assertFalse(InvoicePaidState::nothingToPay(['total_with_vat' => 1210.0] + $zero), 'Uhrazeno předem je úhrada.');
        self::assertFalse(InvoicePaidState::nothingToPay(['parent_invoice_id' => 7] + $zero));
        self::assertFalse(InvoicePaidState::nothingToPay(['items' => [['advance_invoice_id' => 7]]] + $zero));
        self::assertFalse(InvoicePaidState::nothingToPay(['paid_total' => 100.0] + $zero));
        self::assertFalse(InvoicePaidState::nothingToPay(['invoice_type' => 'credit_note'] + $zero));
    }
}
