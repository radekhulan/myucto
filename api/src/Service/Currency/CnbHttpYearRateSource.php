<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Roční kurzovní lístek ČNB přímo z webu ČNB.
 *
 * Formát: hlavička `Datum|1 AUD|...|100 JPY|...`, řádky `02.01.2024|15,278|...`
 * ({@see CnbRateHistory::parseYear()}).
 *
 * Krátké timeouty a {@see CnbOutage}: při výpadku ČNB dřív každé stažení čekalo 30 s
 * (nasazení i denní cron na každé instanci), teď nejvýš {@see self::CONNECT_TIMEOUT_SEC}
 * a další pokusy ostatních procesů instance se po dobu pauzy vůbec nekonají.
 */
final class CnbHttpYearRateSource implements CnbYearRateSource
{
    public const URL = 'https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/'
        . 'kurzy-devizoveho-trhu/rok.txt?rok=';

    private const CONNECT_TIMEOUT_SEC = 3;
    private const TIMEOUT_SEC = 10;

    public function __construct(private readonly CnbOutage $outage) {}

    public function fetchYear(int $year): ?string
    {
        if ($this->outage->active()) {
            return null;
        }
        try {
            $resp = (new Client([
                'connect_timeout' => self::CONNECT_TIMEOUT_SEC,
                'timeout' => self::TIMEOUT_SEC,
            ]))->get(self::URL . $year, [
                'http_errors' => false,
                'headers' => ['User-Agent' => 'MyUcto/1.0', 'Accept' => 'text/plain'],
            ]);
        } catch (GuzzleException $e) {
            $this->outage->trip($e->getMessage());
            return null;
        }
        $status = $resp->getStatusCode();
        if ($status >= 500) {
            $this->outage->trip('HTTP ' . $status);
            return null;
        }
        $this->outage->clear();
        $body = (string) $resp->getBody();
        if ($status !== 200 || trim($body) === '') {
            return null;
        }
        return $body;
    }
}
