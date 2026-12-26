<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Service\Validation\InvoiceAmountPolicy;

/**
 * „Je faktura pro klienta zaplacená?" pro výstupy, které to klientovi tvrdí:
 * e-mail, PDF, veřejná stránka faktury a QR platba. Jeden zdroj pravdy, aby
 * e-mail neříkal „doplaťte" a PDF ke stejné faktuře „uhrazeno, neplaťte".
 *
 * Faktura je efektivně zaplacená, když má status 'paid' A zároveň:
 * - jde o starší doklad bez evidovaných plateb (paid_total ~ 0, stejná konvence
 *   jako InvoiceRepository::remainingSql(), doklady „paid" z dob před #89), nebo
 * - zůstatek NEPŘESAHUJE InvoicePaymentService::TOLERANCE. Schválně bez abs():
 *   záporný zůstatek je přeplatek, klient nic nedluží.
 *
 * Mimo tyhle případy se faktura chová jako neuhrazená, i když v DB status 'paid'
 * zůstal. DocumentLockService status 'paid' nezamyká, admin tak může zaplacené
 * faktuře přidat položky a nechat reálný doplatek.
 */
final class InvoicePaidState
{
    /** @param array<string,mixed> $invoice */
    public static function isEffectivelyPaid(array $invoice): bool
    {
        if (($invoice['status'] ?? '') !== 'paid') {
            return false;
        }
        if (abs((float) ($invoice['paid_total'] ?? 0)) < 0.005) {
            return true;
        }

        return self::remaining($invoice) <= InvoicePaymentService::TOLERANCE;
    }

    /**
     * Zbývá doplatit: amount_to_pay − paid_total (částečné úhrady, #89). U efektivně
     * zaplacené faktury 0, ať výstup vedle „uhrazeno" nežádá zbytek v toleranci.
     *
     * @param array<string,mixed> $invoice
     */
    public static function amountDue(array $invoice): float
    {
        if (self::isEffectivelyPaid($invoice)) {
            return 0.0;
        }

        // Pozastávka (migrace 2409): výzva zní jen na to, co je už splatné.
        return InvoiceRetention::has($invoice) ? InvoiceRetention::payableNow($invoice) : self::remaining($invoice);
    }

    /**
     * Uhrazená částka pro výstup „Uhrazeno ✓" — evidované platby, u staršího dokladu
     * bez plateb částka k úhradě, u konečné faktury ze zaplacené zálohy (amount_to_pay 0)
     * celková částka dokladu.
     *
     * @param array<string,mixed> $invoice
     */
    public static function paidAmount(array $invoice): float
    {
        foreach (['paid_total', 'amount_to_pay', 'total_with_vat'] as $key) {
            $value = round((float) ($invoice[$key] ?? 0), 2);
            if (abs($value) >= 0.005) {
                return $value;
            }
        }

        return 0.0;
    }

    /**
     * Nulová faktura (`supplier.allow_zero_invoices`): klient nic neplatil ani platit nemá, takže
     * výstupy místo „uhrazeno v hotovosti" říkají, že není co platit. Faktura krytá zálohou nebo
     * platbou předem sem nepatří, tu klient opravdu zaplatil.
     *
     * @param array<string,mixed> $invoice
     */
    public static function nothingToPay(array $invoice): bool
    {
        if (($invoice['invoice_type'] ?? '') !== 'invoice' || InvoiceAmountPolicy::advanceLinkId($invoice) !== null) {
            return false;
        }
        foreach (['total_with_vat', 'amount_to_pay', 'paid_total'] as $key) {
            if (abs((float) ($invoice[$key] ?? 0)) >= 0.005) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,mixed> $invoice */
    private static function remaining(array $invoice): float
    {
        return round(
            (float) ($invoice['amount_to_pay'] ?? $invoice['total_with_vat'] ?? 0) - (float) ($invoice['paid_total'] ?? 0),
            2,
        );
    }
}
