<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

/**
 * Který rozvahový účet smí nést ostatní pohledávku nebo závazek.
 *
 * Pohledávka jde na účet aktiv, závazek na účet pasiv. Oboustranný saldokontní účet třídy 3
 * bez normální strany (`normal_side` NULL, např. 336, 342–348, 373, 395, 398 v osnově 504)
 * vykazuje zůstatek podle jeho strany v aktivech i v pasivech, takže nese pohledávku
 * i závazek bez ohledu na `account_type` (nárok na dotaci MD 346 / D 691, vratka dotace
 * MD 691 / D 346). Výjimkou jsou 341 a 343: předpisy daně z příjmů a DPH vlastní daňový
 * modul, ostatní položka na nich zůstává jen na straně podle typu účtu. Účty mimo třídu 3
 * bez normální strany (261, 015, 481 …) nejsou saldokontní a posuzují se také jen podle typu.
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
        if ($normalSide === null && self::twoSidedSettlement($code)) return true;
        return $accountType === ($side === 'receivable' ? 'asset' : 'liability');
    }

    public static function synthetic(string $code): string
    {
        return substr(preg_replace('/\D+/', '', $code) ?? '', 0, 3);
    }

    private static function twoSidedSettlement(string $code): bool
    {
        $synthetic = self::synthetic($code);
        return strlen($synthetic) === 3 && $synthetic[0] === '3'
            && !in_array($synthetic, self::TAX_MODULE_ACCOUNTS, true);
    }
}
