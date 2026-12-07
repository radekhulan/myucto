<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

final class PayrollRunOverrideReason
{
    /**
     * Normalizuje a ověří odůvodnění výjimky.
     *
     * @throws \InvalidArgumentException když chybí důvod
     */
    public static function normalize(mixed $raw): string
    {
        if (!is_string($raw)) {
            throw new \InvalidArgumentException(
                'Důvod výjimky je povinný — bez odůvodnění nelze varování odklidit.',
            );
        }
        $reason = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
        if ($reason === '') {
            throw new \InvalidArgumentException(
                'Důvod výjimky je povinný — bez odůvodnění nelze varování odklidit.',
            );
        }
        return $reason;
    }

    /**
     * Volitelné odůvodnění (odvolání výjimky) — když se vyplní, platí tatáž
     * pravidla; když se nevyplní, nic se nevynucuje.
     *
     * @throws \InvalidArgumentException
     */
    public static function normalizeOptional(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (is_string($raw) && mb_trim($raw) === '') {
            return null;
        }

        return self::normalize($raw);
    }
}
