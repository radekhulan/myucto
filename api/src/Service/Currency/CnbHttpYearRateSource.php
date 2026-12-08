<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

/**
 * Roční kurzovní lístek ČNB přímo z webu ČNB.
 *
 * Formát: hlavička `Datum|1 AUD|...|100 JPY|...`, řádky `02.01.2024|15,278|...`
 * ({@see CnbRateHistory::parseYear()}).
 */
final class CnbHttpYearRateSource implements CnbYearRateSource
{
    public const URL = 'https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/'
        . 'kurzy-devizoveho-trhu/rok.txt?rok=';

    public function fetchYear(int $year): ?string
    {
        $body = @file_get_contents(self::URL . $year, false, stream_context_create([
            'http' => ['timeout' => 30, 'header' => "User-Agent: MyUcto/1.0\r\n"],
        ]));
        if ($body === false || trim($body) === '') {
            return null;
        }
        return $body;
    }
}
