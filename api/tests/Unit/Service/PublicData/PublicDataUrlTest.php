<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\PublicData;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\PublicData\PublicDataUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicDataUrlTest extends TestCase
{
    private const BASE = 'http://127.0.0.1:8090';

    /** @return array<string, array{string, string}> */
    public static function origins(): array
    {
        return [
            'API ČNB denní' => [
                'https://api.cnb.cz/cnbapi/exrates/daily?date=2026-12-16&lang=EN',
                self::BASE . '/api.cnb.cz/cnbapi/exrates/daily?date=2026-12-16&lang=EN',
            ],
            'API ČNB roční' => [
                'https://api.cnb.cz/cnbapi/exrates/daily-year?year=2026&lang=EN',
                self::BASE . '/api.cnb.cz/cnbapi/exrates/daily-year?year=2026&lang=EN',
            ],
            'www.cnb.cz denní feed' => [
                'https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/denni_kurz.txt?date=16.12.2026',
                self::BASE . '/www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/denni_kurz.txt?date=16.12.2026',
            ],
            'www.cnb.cz roční soubor' => [
                'https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/rok.txt?rok=2026',
                self::BASE . '/www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/rok.txt?rok=2026',
            ],
            'ARES' => [
                'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/00000001',
                self::BASE . '/ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/00000001',
            ],
        ];
    }

    #[DataProvider('origins')]
    public function testRewritesOriginToProxyAndBack(string $origin, string $proxied): void
    {
        $url = new PublicDataUrl(self::BASE);

        self::assertSame($proxied, $url->toProxy($origin));
        self::assertSame($origin, $url->toOrigin($proxied));
    }

    public function testTrailingSlashOfBaseIsIgnored(): void
    {
        self::assertSame(
            self::BASE . '/api.cnb.cz/cnbapi/exrates/daily?date=2026-12-16',
            (new PublicDataUrl(self::BASE . '/'))->toProxy('https://api.cnb.cz/cnbapi/exrates/daily?date=2026-12-16'),
        );
    }

    public function testEmptyBaseDisablesRewrite(): void
    {
        $url = PublicDataUrl::fromConfig(new Config([]));

        self::assertFalse($url->enabled());
        self::assertNull($url->toProxy('https://api.cnb.cz/cnbapi/exrates/daily'));
        self::assertNull($url->toOrigin(self::BASE . '/api.cnb.cz/cnbapi/exrates/daily'));
    }

    public function testBaseComesFromConfig(): void
    {
        $url = PublicDataUrl::fromConfig(new Config(['public_data' => ['proxy' => self::BASE]]));

        self::assertTrue($url->enabled());
        self::assertSame(self::BASE . '/ares.gov.cz/x', $url->toProxy('https://ares.gov.cz/x'));
    }

    /** Adresa, kterou cache neumí zpětně přeložit na stejný zdroj, jde rovnou na zdroj. */
    public function testRejectsOriginsThatCannotRoundTrip(): void
    {
        $url = new PublicDataUrl(self::BASE);

        self::assertNull($url->toProxy('http://ares.gov.cz/x'), 'Jiné schéma než HTTPS.');
        self::assertNull($url->toProxy('https://ares.gov.cz:8443/x'), 'Jiný port.');
        self::assertNull($url->toProxy('https://user:pass@ares.gov.cz/x'), 'Přihlašovací údaje.');
        self::assertNull($url->toProxy('/relativni/cesta'));
        self::assertNull($url->toOrigin('http://jina-proxy/api.cnb.cz/x'));
        self::assertNull($url->toOrigin(self::BASE . '/../etc/passwd'));
    }
}
