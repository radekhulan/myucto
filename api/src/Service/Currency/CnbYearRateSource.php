<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

/**
 * Zdroj ročního kurzovního lístku ČNB (`rok.txt?rok=YYYY`): jeden požadavek na celý rok.
 *
 * Rozhraní existuje kvůli testům: převody, cron i aktualizace volají síť jen přes něj,
 * takže test podstrčí vlastní data nebo výpadek a skutečnou ČNB nevolá.
 */
interface CnbYearRateSource
{
    /** Surový text ročního souboru, null při nedostupné síti, chybě serveru nebo prázdné odpovědi. */
    public function fetchYear(int $year): ?string;
}
