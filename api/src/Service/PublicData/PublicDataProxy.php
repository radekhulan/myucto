<?php

declare(strict_types=1);

namespace MyInvoice\Service\PublicData;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use MyInvoice\Infrastructure\Config\Config;
use Psr\Log\LoggerInterface;

/**
 * Volitelná sdílená cache veřejných zdrojů (kurzy ČNB, ARES) před požadavkem na zdroj.
 *
 * Hosting s mnoha instancemi postaví před ČNB a ARES jednu cachující reverzní proxy
 * (`public_data.proxy`, adresy viz {@see PublicDataUrl}), aby se každá instance
 * neptala zdroje sama. Aplikace se na ni jen zeptá jako první a o všem ostatním
 * rozhoduje volající klient stejně jako bez cache.
 *
 * {@see self::fetch()} vrací odpověď cache, nebo null. Null znamená „zeptej se zdroje
 * přímo" a nastane, když je cache vypnutá, adresu přes ni nejde poslat, trvá pauza po
 * jejím selhání ({@see PublicDataProxyOutage}), nebo cache právě selhala. Selhání je
 * chyba spojení, timeout, HTTP 5xx, jiný kód než 200/400/404 (403 = cesta mimo
 * allowlist proxy, 3xx se nesleduje) a prázdná nebo volajícím odmítnutá odpověď 200.
 * Selhání zapne pauzu cache na deset minut pro celou instanci.
 *
 * HTTP 400 a 404 jsou platná odpověď zdroje (neexistující IČO v ARES, chybějící den
 * ve feedu ČNB), cache je tedy v pořádku a volající je zpracuje jako odpověď zdroje.
 *
 * Spojení na cache má krátký timeout (`public_data.proxy_timeout`, výchozí 2 s): nedostupná
 * cache smí volání zdržet jen o něj, pak jde požadavek na zdroj. Celý požadavek smí trvat
 * déle ({@see self::TOTAL_TIMEOUT_SEC}): při prázdné cache proxy čeká na zdroj (spojení 3 s,
 * odpověď 10 s ve vzorové konfiguraci) a pomalý první dotaz nemá vypnout cache celé instance.
 */
final class PublicDataProxy
{
    public const DEFAULT_TIMEOUT_SEC = 2.0;
    public const TOTAL_TIMEOUT_SEC = 15.0;

    private readonly PublicDataUrl $url;

    /** @var null|callable */
    private $handler;

    /**
     * @param null|callable $handler Guzzle handler (testy podstrčí MockHandler)
     */
    public function __construct(
        private readonly Config $config,
        private readonly PublicDataProxyOutage $outage,
        private readonly LoggerInterface $logger,
        ?callable $handler = null,
    ) {
        $this->url = PublicDataUrl::fromConfig($config);
        $this->handler = $handler;
    }

    public function enabled(): bool
    {
        return $this->url->enabled();
    }

    /**
     * @param array<string,string> $headers
     * @param null|callable(string):bool $acceptBody kontrola těla odpovědi 200 (false = cache vrátila nepoužitelná data)
     * @return array{status:int, body:string}|null null = zeptat se zdroje přímo
     */
    public function fetch(string $originUrl, array $headers = [], ?callable $acceptBody = null): ?array
    {
        $proxied = $this->url->toProxy($originUrl);
        if ($proxied === null || $this->outage->active()) {
            return null;
        }
        $timeout = $this->timeout();
        try {
            $resp = $this->client()->get($proxied, [
                'connect_timeout' => $timeout,
                'timeout' => max($timeout, self::TOTAL_TIMEOUT_SEC),
                'http_errors' => false,
                'allow_redirects' => false,
                'headers' => $headers,
            ]);
        } catch (GuzzleException $e) {
            $this->fail($originUrl, $e->getMessage());
            return null;
        }
        $status = $resp->getStatusCode();
        $body = (string) $resp->getBody();

        $reason = match (true) {
            $status === 400, $status === 404 => null,
            $status !== 200 => 'HTTP ' . $status,
            trim($body) === '' => 'prázdná odpověď',
            $acceptBody !== null && !$acceptBody($body) => 'nečitelná odpověď',
            default => null,
        };
        if ($reason !== null) {
            $this->fail($originUrl, $reason);
            return null;
        }
        $this->outage->clear();
        return ['status' => $status, 'body' => $body];
    }

    private function fail(string $originUrl, string $reason): void
    {
        $this->outage->trip($reason);
        $this->logger->warning('Sdílená cache veřejných zdrojů selhala, dotazy jdou na zdroj přímo', [
            'url' => $originUrl,
            'reason' => mb_substr($reason, 0, 300),
            'pause_seconds' => PublicDataProxyOutage::PAUSE_SECONDS,
        ]);
    }

    private function timeout(): float
    {
        $timeout = (float) $this->config->get('public_data.proxy_timeout', self::DEFAULT_TIMEOUT_SEC);
        return $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT_SEC;
    }

    private function client(): Client
    {
        return new Client($this->handler !== null ? ['handler' => HandlerStack::create($this->handler)] : []);
    }
}
