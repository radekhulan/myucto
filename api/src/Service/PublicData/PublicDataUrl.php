<?php

declare(strict_types=1);

namespace MyInvoice\Service\PublicData;

use MyInvoice\Infrastructure\Config\Config;

/**
 * Přepis adresy veřejného zdroje (ČNB, ARES) na adresu sdílené cache a zpět.
 *
 * Schéma: `{proxy}/{host}{původní cesta}?{původní dotaz}`, například
 * `https://api.cnb.cz/cnbapi/exrates/daily?date=2026-12-16&lang=EN` →
 * `http://127.0.0.1:8090/api.cnb.cz/cnbapi/exrates/daily?date=2026-12-16&lang=EN`.
 *
 * Cache je „hloupá" reverzní proxy bez aplikační logiky: z první části cesty pozná
 * cílový server a zbytek předá beze změny. Původní zdroj je vždy HTTPS na výchozím
 * portu, proto adresa cache schéma ani port nenese. Adresu s jiným schématem, portem
 * nebo přihlašovacími údaji {@see self::toProxy()} odmítne a požadavek jde rovnou
 * na zdroj.
 */
final class PublicDataUrl
{
    private readonly string $base;

    public function __construct(string $proxyBase)
    {
        $this->base = rtrim(trim($proxyBase), '/');
    }

    public static function fromConfig(Config $config): self
    {
        return new self((string) $config->get('public_data.proxy', ''));
    }

    /** Je sdílená cache nastavená? Prázdné `public_data.proxy` = vypnuto. */
    public function enabled(): bool
    {
        return $this->base !== '';
    }

    /** Adresa v cache pro adresu zdroje; null = cache vypnutá nebo adresu nejde přes cache poslat. */
    public function toProxy(string $originUrl): ?string
    {
        if (!$this->enabled()) {
            return null;
        }
        $parts = parse_url($originUrl);
        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !isset($parts['host'])
            || !self::validHost($parts['host'])
            || isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        ) {
            return null;
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path === '') {
            $path = '/';
        }
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return $this->base . '/' . strtolower($parts['host']) . $path . $query;
    }

    /** Adresa zdroje pro adresu v cache; null = adresa nepatří této cache. */
    public function toOrigin(string $proxiedUrl): ?string
    {
        if (!$this->enabled() || !str_starts_with($proxiedUrl, $this->base . '/')) {
            return null;
        }
        $rest = substr($proxiedUrl, strlen($this->base) + 1);
        $end = strcspn($rest, '/?');
        $host = substr($rest, 0, $end);
        if (!self::validHost($host)) {
            return null;
        }
        $tail = substr($rest, $end);
        if ($tail === '' || $tail[0] === '?') {
            $tail = '/' . $tail;
        }

        return 'https://' . strtolower($host) . $tail;
    }

    private static function validHost(string $host): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/i', $host) === 1;
    }
}
