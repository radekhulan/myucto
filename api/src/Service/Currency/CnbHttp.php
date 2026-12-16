<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use MyInvoice\Service\PublicData\PublicDataProxy;

/**
 * HTTP GET na servery ČNB s krátkými timeouty a pauzou po výpadku ({@see CnbOutage}).
 *
 * Spojení s ČNB se buď naváže hned, nebo je server mimo provoz: čekat na něj desítky
 * sekund znamenalo zdržet každé nasazení i cron kurzů na každé instanci.
 *
 * Se sdílenou cache veřejných zdrojů ({@see PublicDataProxy}, `public_data.proxy`) se
 * nejdřív ptá cache a teprve když nic nevrátí, ptá se ČNB přímo. Obě pauzy jsou nezávislé:
 * - Selhání cache zapne jen pauzu cache ({@see \MyInvoice\Service\PublicData\PublicDataProxyOutage}),
 *   pauzu ČNB nezapne. Ve stejném volání se hned zkusí ČNB přímo.
 * - Pauza ČNB nebrání dotazu na cache: cache může mít uloženou odpověď a proxy umí při
 *   nedostupném zdroji vrátit i starší kopii. Přímý dotaz na ČNB se během pauzy nedělá.
 * - Odpověď z cache pauzu ČNB nezruší (může jít o starší kopii, o stavu ČNB nic neříká),
 *   zruší ji až úspěšný přímý dotaz.
 */
final class CnbHttp
{
    public const API_BASE = 'https://api.cnb.cz/cnbapi/exrates/';

    private const CONNECT_TIMEOUT_SEC = 3;
    private const HEADERS = ['User-Agent' => 'MyUcto/1.0'];

    /** @var null|callable */
    private $handler;

    /**
     * @param null|callable $handler Guzzle handler přímých dotazů (testy podstrčí MockHandler)
     */
    public function __construct(
        private readonly CnbOutage $outage,
        private readonly ?PublicDataProxy $proxy = null,
        ?callable $handler = null,
    ) {
        $this->handler = $handler;
    }

    /**
     * @param null|callable(string):bool $acceptBody kontrola těla odpovědi 200 ze sdílené cache
     * @return array{status:int, body:string}|null null = server neodpověděl nebo trvá pauza
     */
    public function get(string $source, string $url, int $timeoutSec, ?callable $acceptBody = null): ?array
    {
        $cached = $this->proxy?->fetch($url, self::HEADERS, $acceptBody);
        if ($cached !== null) {
            return $cached;
        }
        if ($this->outage->active($source)) {
            return null;
        }
        try {
            $resp = (new Client([
                'connect_timeout' => self::CONNECT_TIMEOUT_SEC,
                'timeout' => $timeoutSec,
            ] + ($this->handler !== null ? ['handler' => HandlerStack::create($this->handler)] : [])))->get($url, [
                'http_errors' => false,
                'headers' => self::HEADERS,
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

    /** Tělo odpovědi API ČNB je JSON objekt (kontrola odpovědi ze sdílené cache). */
    public static function isJsonObject(string $body): bool
    {
        return is_array(json_decode($body, true));
    }
}
