<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Match;

/**
 * Výplata z platebního terminálu nebo brány: jedna příchozí platba za víc prodejů,
 * obvykle ponížená o poplatek. Banky a zpracovatelé uvádějí v popisu hrubou tržbu,
 * poplatek a den prodeje („24-11-26 T7300,00 -P92,72").
 */
final readonly class GatewayPayout
{
    private function __construct(
        public ?float $gross,
        public ?string $saleDate,
    ) {}

    /** null = pohyb není výplata z terminálu ani brány. */
    public static function detect(?string $counterpartyName, ?string $description, float $amount): ?self
    {
        if ($amount <= 0.0) {
            return null;
        }
        $text = (string) $description;
        if (preg_match('/(?<![\p{L}\p{N}])T(\d+(?:[.,]\d{2}))\s*-P(\d+(?:[.,]\d{2}))/u', $text, $m) === 1) {
            $gross = self::number($m[1]);
            // Popis musí sedět sám se sebou: tržba bez poplatku je připsaná částka.
            if (abs($gross - self::number($m[2]) - $amount) < 0.015) {
                return new self($gross, self::saleDate($text));
            }
        }
        return PaymentGatewayCounterparty::isGateway($counterpartyName, $description) ? new self(null, null) : null;
    }

    private static function number(string $value): float
    {
        return round((float) str_replace(',', '.', $value), 2);
    }

    private static function saleDate(string $text): ?string
    {
        if (preg_match('/(?<!\d)(\d{2})-(\d{2})-(\d{2})(?!\d)/', $text, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[1], 2000 + (int) $m[3])) {
            return null;
        }
        return sprintf('20%s-%s-%s', $m[3], $m[2], $m[1]);
    }
}
