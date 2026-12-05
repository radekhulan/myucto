<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Service\Accounting\Reports\Statement504Catalog;

/**
 * Který rozvahový účet smí nést ostatní pohledávku nebo závazek.
 *
 * Pohledávka jde na účet aktiv, závazek na účet pasiv. Oboustranný zúčtovací účet bez normální
 * strany (`normal_side` NULL), jehož zůstatek výkaz rozděluje podle znaménka do aktiv i pasiv
 * ({@see Statement504Catalog::DUAL_BALANCE_ROWS}: 336, 342, 345, 346, 348, 373), nese pohledávku
 * i závazek bez ohledu na `account_type` (nárok na dotaci MD 346 / D 691, vratka dotace
 * MD 691 / D 346). Výjimkou jsou 341 a 343: předpisy daně z příjmů a DPH vlastní daňový modul.
 * Ostatní účty bez normální strany (261, 395, 398, 015, 481 …) se posuzují podle typu, protože
 * výkaz jejich zůstatek na opačnou stranu nepřevádí.
 *
 * Zrcadlo ve frontendu: `web/src/utils/otherItemKind.ts` `fitsOtherItemSide`.
 */
final class OtherItemBalanceAccount
{
    /** Syntetické účty, jejichž předpisy vlastní daňový modul (daň z příjmů, DPH). */
    public const TAX_MODULE_ACCOUNTS = ['341', '343'];

    /** @param 'receivable'|'payable'|string $side */
    public static function fitsSide(string $code, string $accountType, ?string $normalSide, string $side): bool
    {
        if ($accountType !== 'asset' && $accountType !== 'liability') return false;
        if ($side !== 'receivable' && $side !== 'payable') return false;
        if ($normalSide === null && self::twoSided($code)) return true;
        return $accountType === ($side === 'receivable' ? 'asset' : 'liability');
    }

    /** @return list<string> syntetické účty, které nesou obě strany (je-li jejich normální strana prázdná) */
    public static function twoSidedAccounts(): array
    {
        return array_values(array_diff(array_map('strval', array_keys(Statement504Catalog::DUAL_BALANCE_ROWS)),
            self::TAX_MODULE_ACCOUNTS));
    }

    private static function twoSided(string $code): bool
    {
        $synthetic = substr(preg_replace('/\D+/', '', $code) ?? '', 0, 3);
        return in_array($synthetic, self::twoSidedAccounts(), true);
    }
}
