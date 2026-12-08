<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

/**
 * Zdroj ročních kurzů bez sítě: každé stažení „selže". Výchozí zdroj pod PHPUnitem, aby
 * žádný test nevolal skutečnou ČNB; test, který kurzy potřebuje, podstrčí vlastní zdroj.
 */
final class CnbOfflineYearRateSource implements CnbYearRateSource
{
    public function fetchYear(int $year): ?string
    {
        return null;
    }
}
