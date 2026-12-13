<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Connector;

/**
 * Konektor, který u úspěšného načtení umí ohlásit stav, jenž uživatel napraví nastavením
 * v bance (např. ČSOB vytváří soubory ve formátu, který MyÚčto nenačítá). Upozornění
 * synchronizaci nezastaví, jen se uloží k napojení a ukáže se v UI.
 */
interface BankSyncNoticeProvider
{
    /** @return array{code:string,detail:?string}|null */
    public function syncNotice(#[\SensitiveParameter] string $content): ?array;
}
