<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

/**
 * Který rozvahový účet smí nést ostatní pohledávku nebo závazek.
 *
 * Pohledávka jde na účet aktiv, závazek na účet pasiv. Oboustranný účet bez normální strany
 * (`normal_side` NULL, např. 336, 341–348, 373, 395 v osnově 504) vykazuje zůstatek podle jeho
 * strany v aktivech i v pasivech, takže nese pohledávku i závazek bez ohledu na `account_type`
 * (nárok na dotaci MD 346 / D 691, vratka dotace MD 691 / D 346).
 *
 * Zrcadlo ve frontendu: `web/src/utils/otherItemKind.ts` `fitsOtherItemSide`.
 */
final class OtherItemBalanceAccount
{
    /** @param 'receivable'|'payable'|string $side */
    public static function fitsSide(string $accountType, ?string $normalSide, string $side): bool
    {
        if ($accountType !== 'asset' && $accountType !== 'liability') return false;
        if ($normalSide === null) return $side === 'receivable' || $side === 'payable';
        return $accountType === ($side === 'receivable' ? 'asset' : ($side === 'payable' ? 'liability' : ''));
    }
}
