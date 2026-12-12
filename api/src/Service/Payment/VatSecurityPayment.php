<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payment;

use MyInvoice\Service\Tax\TaxOfficeBankAccounts;
use MyInvoice\Http\IsoDate;

final class VatSecurityPayment
{
    public static function prepare(array $invoice, array $check, float $gross, ?string $payerDic): ?array
    {
        $office = TaxOfficeBankAccounts::account($check['office_code'], TaxOfficeBankAccounts::PREFIX_VAT_SECURITY);
        $vendor = VatRegistryAccountCheck::dicDigits($check['dic']);
        $payer = VatRegistryAccountCheck::dicDigits($payerDic);
        $taxDate = (string) ($invoice['tax_date'] ?? '');
        $vat = self::cents($invoice['total_vat'] ?? 0);
        $grossCents = self::cents($gross);
        $expectedGross = self::cents($invoice['total_with_vat'] ?? 0) + self::cents($invoice['rounding'] ?? 0);

        if ($office === null || $vendor === null || $payer === null || $vendor === $payer
            || ($invoice['currency'] ?? '') !== 'CZK' || ($invoice['document_kind'] ?? '') !== 'invoice'
            || !in_array($invoice['status'] ?? '', ['received', 'booked'], true)
            || !empty($invoice['reverse_charge']) || !IsoDate::isValid($taxDate)
            || self::cents($invoice['advance_paid_amount'] ?? 0) !== 0 || self::cents($invoice['paid_amount'] ?? 0) !== 0
            || $expectedGross !== $grossCents || $vat <= 0 || $vat >= $grossCents) {
            return null;
        }

        return [
            'supplier_amount' => ($grossCents - $vat) / 100,
            'tax_item' => [
                'purchase_invoice_id' => (int) $invoice['id'],
                'payee_name' => $office['office_name'],
                'payee_account_number' => $office['prefix'] . '-' . $office['number'],
                'payee_bank_code' => $office['bank_code'],
                'payee_iban' => $office['iban'],
                'amount' => $vat / 100,
                'currency' => 'CZK',
                'variable_symbol' => $vendor,
                'specific_symbol' => $payer,
                'constant_symbol' => '1148',
                'message' => substr($taxDate, 8, 2) . '/' . substr($taxDate, 5, 2) . '/' . substr($taxDate, 0, 4) . '-P',
                'account_verified' => 'na',
                'vat_security_payment' => true,
            ],
        ];
    }

    private static function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }
}
