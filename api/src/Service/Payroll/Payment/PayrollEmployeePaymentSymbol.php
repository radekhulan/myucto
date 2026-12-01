<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Payment;

use MyInvoice\Service\Invoice\InvoiceNumberFormat;

final class PayrollEmployeePaymentSymbol
{
    /** Rozvine VS nebo SS pro konkrétní mzdové období, včetně úvodních nul. */
    public static function render(?string $template, string $periodStart, ?string $personalNumber): ?string
    {
        if ($template === null || $template === '') {
            return null;
        }
        if (!preg_match('/\A(?:[0-9]|\{(?:YYYY|YY|MM|OSC|0,(?:[1-9]|10):OSC)\})+\z/', $template)) {
            throw new \InvalidArgumentException('Platební symbol obsahuje nepovolený znak nebo zástupný symbol.');
        }
        $dated = InvoiceNumberFormat::expandDateTokens($template, new \DateTimeImmutable($periodStart));
        $symbol = preg_replace_callback('/\{(?:0,([0-9]+):)?OSC\}/', static function (array $token) use ($personalNumber): string {
            if ($personalNumber === null || !ctype_digit($personalNumber)) {
                throw new \InvalidArgumentException('Platební symbol vyžaduje číselné osobní číslo hlavního pracovního vztahu.');
            }
            return str_pad($personalNumber, (int) ($token[1] ?? 0), '0', STR_PAD_LEFT);
        }, $dated);
        if ($symbol === null || strlen($symbol) > 10) {
            throw new \InvalidArgumentException('Výsledný platební symbol smí mít nejvýše deset číslic.');
        }
        return $symbol;
    }
}
