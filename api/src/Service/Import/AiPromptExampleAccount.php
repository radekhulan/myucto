<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Service\Bank\AccountNumberNormalizer;

/**
 * Účty, které dřív stály jako příklad v promptu AI vytěžení (a v placeholderech editoru).
 *
 * Model je občas opsal jako účet dodavatele, když na dokladu žádný účet nenašel. Prompt už
 * je neobsahuje, ale shoda s nimi je pořád spolehlivý znak vymyšleného údaje: takový účet
 * se nevyplní a doklad dostane varování.
 */
final class AiPromptExampleAccount
{
    /** Kanonické číslo účtu (předčíslí+číslo bez vodicích nul) => kód banky. */
    private const EXAMPLES = [
        '192000145399' => '0800',
        '2900123456'   => '2010',
    ];

    public const WARNING = 'Vytěžený účet dodavatele se shodoval s ukázkovým číslem z návodu pro AI, '
        . 'nejde o údaj z dokladu. Účet jsme nevyplnili, doplňte ho podle originálu dokladu.';

    public static function isExampleAccount(?string $accountNumber, ?string $bankCode): bool
    {
        if (trim((string) $accountNumber) === '') {
            return false;
        }
        $canonical = AccountNumberNormalizer::canonical($accountNumber);
        if ($canonical === null || !isset(self::EXAMPLES[$canonical])) {
            return false;
        }
        $code = AccountNumberNormalizer::canonicalBankCode($bankCode);
        return $code === null || $code === self::EXAMPLES[$canonical];
    }

    public static function isExampleIban(?string $iban): bool
    {
        $iban = trim((string) $iban);
        if ($iban === '') {
            return false;
        }
        $canonical = AccountNumberNormalizer::canonical(null, $iban);
        if ($canonical === null || !isset(self::EXAMPLES[$canonical])) {
            return false;
        }
        return AccountNumberNormalizer::czechIbanBankCode($iban) === self::EXAMPLES[$canonical];
    }

    /**
     * Vyřadí z platebních údajů účet nebo IBAN shodný s bývalým příkladem.
     *
     * @param array<string,mixed> $payment klíče account_number, bank_code, iban, bic
     * @return array{0: array<string,mixed>, 1: bool} upravené údaje a příznak, že se něco vyřadilo
     */
    public static function scrub(array $payment): array
    {
        $dropped = false;
        if (self::isExampleAccount($payment['account_number'] ?? null, $payment['bank_code'] ?? null)) {
            $payment['account_number'] = null;
            $payment['bank_code'] = null;
            $dropped = true;
        }
        if (self::isExampleIban($payment['iban'] ?? null)) {
            $payment['iban'] = null;
            $payment['bic'] = null;
            $dropped = true;
        }
        return [$payment, $dropped];
    }
}
