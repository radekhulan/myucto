<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Invoice;

use MyInvoice\Service\Invoice\InvoiceMath;
use MyInvoice\Service\Invoice\InvoiceRounding;
use MyInvoice\Service\Validation\InvoiceValidation;
use PHPUnit\Framework\TestCase;

final class InvoiceRoundingTest extends TestCase
{
    public function testHalfCrownsRoundAwayFromZero(): void
    {
        self::assertSame(0.5, InvoiceRounding::adjustment(9.5, 'auto', 'CZK', 'cash', 'invoice'));
        self::assertSame(-0.5, InvoiceRounding::adjustment(-9.5, 'auto', 'CZK', 'cash', 'credit_note'));
        self::assertSame(0.0, InvoiceRounding::adjustment(10, 'auto', 'CZK', 'cash', 'invoice'));
    }

    public function testNegativeInvoiceRoundsSymmetricallyToPositive(): void
    {
        foreach ([607.60, 607.50, 607.49, 0.5, 1234.01] as $payable) {
            self::assertSame(
                -InvoiceRounding::adjustment($payable, 'auto', 'CZK', 'cash', 'invoice'),
                InvoiceRounding::adjustment(-$payable, 'auto', 'CZK', 'cash', 'invoice'),
                (string) $payable,
            );
        }
    }

    public function testRefundInvoiceWithGoodsAndReturnedPackagingRoundsToWholeCrowns(): void
    {
        $computed = InvoiceMath::compute([
            ['quantity' => 1, 'unit_price_without_vat' => 1000.00, 'vat_rate_snapshot' => 21],
            ['quantity' => 1, 'unit_price_without_vat' => -1502.15, 'vat_rate_snapshot' => 21],
        ], false, false);
        self::assertEqualsWithDelta(-607.60, $computed['totals']['with_vat'], 0.001);

        $rounding = InvoiceRounding::adjustment($computed['totals']['with_vat'], 'auto', 'CZK', 'cash', 'invoice');
        self::assertEqualsWithDelta(-0.40, $rounding, 0.001);
        self::assertEqualsWithDelta(-608.00, round($computed['totals']['with_vat'] + $rounding, 2), 0.001);
    }

    public function testEachModeByPaymentMethod(): void
    {
        // Zaokrouhlení 9,70 Kč u hotovosti, karty a převodu.
        foreach ([
            'auto'           => [0.3, 0.0, 0.0],
            'none'           => [0.0, 0.0, 0.0],
            'whole_czk'      => [0.3, 0.0, 0.3],
            'whole_czk_card' => [0.3, 0.3, 0.3],
        ] as $mode => $expected) {
            foreach (['cash', 'card', 'bank_transfer'] as $i => $method) {
                self::assertSame($expected[$i], InvoiceRounding::adjustment(9.7, $mode, 'CZK', $method, 'invoice'), "$mode/$method");
            }
        }
        self::assertSame(0.44, InvoiceRounding::adjustment(-916.44, 'whole_czk_card', 'CZK', 'card', 'credit_note'));
    }

    public function testOnlineCardRoundsLikeTheTerminal(): void
    {
        foreach (InvoiceRounding::MODES as $mode) {
            foreach (['invoice', 'proforma', 'credit_note', 'tax_document'] as $type) {
                self::assertSame(
                    InvoiceRounding::adjustment(9.7, $mode, 'CZK', 'card', $type),
                    InvoiceRounding::adjustment(9.7, $mode, 'CZK', 'card_online', $type),
                    "$mode/$type",
                );
            }
        }
    }

    public function testWholeCzkWithAdvancesRoundsOnlyPayableDocumentsInCzk(): void
    {
        foreach (['cash', 'card', 'bank_transfer', 'cash_on_delivery'] as $method) {
            foreach (['invoice', 'proforma', 'credit_note'] as $type) {
                self::assertSame(0.3, InvoiceRounding::adjustment(9.7, 'whole_czk_advance', 'CZK', $method, $type));
                self::assertSame(0.0, InvoiceRounding::adjustment(9.7, 'whole_czk_advance', 'EUR', $method, $type));
            }
            self::assertSame(0.0, InvoiceRounding::adjustment(9.7, 'whole_czk_advance', 'CZK', $method, 'tax_document'));
        }
    }

    public function testOtherCurrenciesAndDocumentTypesAreNotRounded(): void
    {
        foreach (['whole_czk', 'whole_czk_card'] as $mode) {
            self::assertSame(0.0, InvoiceRounding::adjustment(9.7, $mode, 'EUR', 'cash', 'invoice'));
            foreach (['proforma', 'tax_document', 'payment_calendar', 'cancellation', 'penalty'] as $type) {
                self::assertSame(0.0, InvoiceRounding::adjustment(9.7, $mode, 'CZK', 'card', $type), "$mode/$type");
            }
        }
    }

    public function testValidationRejectsUnknownAndNonScalarModes(): void
    {
        foreach (['ceil', null, [], 1] as $mode) {
            self::assertArrayHasKey('rounding_mode', InvoiceValidation::invoice(['rounding_mode' => $mode]));
        }
        foreach (InvoiceRounding::MODES as $mode) {
            self::assertArrayNotHasKey('rounding_mode', InvoiceValidation::invoice(['rounding_mode' => $mode]), $mode);
        }
    }
}
