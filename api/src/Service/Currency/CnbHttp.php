<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * HTTP GET na servery ČNB s krátkými timeouty a pauzou po výpadku ({@see CnbOutage}).
 *
 * Spojení s ČNB se buď naváže hned, nebo je server mimo provoz: čekat na něj desítky
 * sekund znamenalo zdržet každé nasazení i cron kurzů na každé instanci.
 */
final class CnbHttp
{
    public const API_BASE = 'https://api.cnb.cz/cnbapi/exrates/';

    private const CONNECT_TIMEOUT_SEC = 3;

    public function __construct(private readonly CnbOutage $outage) {}

    /**
     * @return array{status:int, body:string}|null null = server neodpověděl nebo trvá pauza
     */
    public function get(string $source, string $url, int $timeoutSec): ?array
    {
        if ($this->outage->active($source)) {
            return null;
        }
        try {
            $resp = (new Client([
                'connect_timeout' => self::CONNECT_TIMEOUT_SEC,
                'timeout' => $timeoutSec,
            ]))->get($url, [
                'http_errors' => false,
                'headers' => ['User-Agent' => 'MyUcto/1.0'],
            ]);
        } catch (GuzzleException $e) {
            $this->outage->trip($source, $e->getMessage());
            return null;
        }
        $status = $resp->getStatusCode();
        if ($status >= 500) {
            $this->outage->trip($source, 'HTTP ' . $status);
            return null;
        }
        $this->outage->clear($source);
        return ['status' => $status, 'body' => (string) $resp->getBody()];
    }
}
