<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Currency;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Currency\CnbHttp;
use MyInvoice\Service\Currency\CnbHttpYearRateSource;
use MyInvoice\Service\Currency\CnbOutage;
use MyInvoice\Service\PublicData\PublicDataProxy;
use MyInvoice\Service\PublicData\PublicDataProxyOutage;
use MyInvoice\Tests\Support\RecordingHttpHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Sdílená cache veřejných zdrojů před ČNB: záložní přímý dotaz a nezávislost obou pauz. */
final class CnbHttpPublicDataProxyTest extends TestCase
{
    private const BASE = 'http://127.0.0.1:8090';
    private const ORIGIN = CnbHttp::API_BASE . 'daily?date=2026-12-16&lang=EN';
    private const PROXIED = self::BASE . '/api.cnb.cz/cnbapi/exrates/daily?date=2026-12-16&lang=EN';
    private const JSON = '{"rates":[]}';

    private string $dir;
    private CnbOutage $origin;
    private PublicDataProxyOutage $proxyOutage;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cnb-pdp-' . bin2hex(random_bytes(6));
        $this->origin = new CnbOutage($this->dir . '/cnb-outage.json');
        $this->proxyOutage = new PublicDataProxyOutage($this->dir . '/proxy-outage.json');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function http(RecordingHttpHandler $handler, string $proxy = self::BASE): CnbHttp
    {
        $publicData = new PublicDataProxy(
            new Config(['public_data' => ['proxy' => $proxy]]),
            $this->proxyOutage,
            new NullLogger(),
            $handler,
        );
        return new CnbHttp($this->origin, $publicData, $handler);
    }

    public function testDisabledProxyAsksOriginOnly(): void
    {
        $handler = new RecordingHttpHandler([[200, self::JSON]]);

        self::assertSame(['status' => 200, 'body' => self::JSON], $this->http($handler, '')->get(CnbOutage::API, self::ORIGIN, 5));
        self::assertSame([self::ORIGIN], $handler->urls());
        self::assertSame(3, $handler->requests[0]['connect_timeout']);
        self::assertSame(5, $handler->requests[0]['timeout']);
    }

    public function testAnswerFromProxySkipsOrigin(): void
    {
        $handler = new RecordingHttpHandler([[200, self::JSON]]);

        self::assertSame(['status' => 200, 'body' => self::JSON], $this->http($handler)->get(CnbOutage::API, self::ORIGIN, 5, CnbHttp::isJsonObject(...)));
        self::assertSame([self::PROXIED], $handler->urls());
    }

    /** @return array<string, array{mixed}> */
    public static function proxyFailures(): array
    {
        return [
            'timeout' => ['timeout'],
            'HTTP 500' => [[500, '']],
            'HTTP 504' => [[504, '']],
            'HTTP 403' => [[403, 'Forbidden']],
            'nečitelný JSON' => [[200, '<html>']],
            'prázdné tělo' => [[200, '']],
        ];
    }

    /** Porucha cache: ve stejném volání přímý dotaz na ČNB, pauza jen pro cache, ne pro ČNB. */
    #[DataProvider('proxyFailures')]
    public function testProxyFailureFallsBackToOriginInSameCall(mixed $proxyAnswer): void
    {
        $handler = new RecordingHttpHandler([$proxyAnswer, [200, self::JSON]]);

        self::assertSame(['status' => 200, 'body' => self::JSON], $this->http($handler)->get(CnbOutage::API, self::ORIGIN, 5, CnbHttp::isJsonObject(...)));
        self::assertSame([self::PROXIED, self::ORIGIN], $handler->urls());
        self::assertTrue($this->proxyOutage->active());
        self::assertFalse($this->origin->active(CnbOutage::API), 'Porucha cache nesmí zapnout pauzu ČNB.');

        $next = new RecordingHttpHandler([[200, self::JSON]]);
        $this->http($next)->get(CnbOutage::API, self::ORIGIN, 5);
        self::assertSame([self::ORIGIN], $next->urls(), 'Během pauzy cache rovnou na ČNB.');
    }

    public function testOriginFailureAfterProxyFailureTripsOriginOnly(): void
    {
        $handler = new RecordingHttpHandler(['timeout', 'timeout']);

        self::assertNull($this->http($handler)->get(CnbOutage::API, self::ORIGIN, 5));
        self::assertTrue($this->origin->active(CnbOutage::API));
        self::assertFalse($this->origin->active(CnbOutage::WEB));
        self::assertTrue($this->proxyOutage->active());
    }

    /** Pauza ČNB nebrání cache: proxy může vrátit uloženou (i starší) odpověď. */
    public function testOriginPauseStillAsksProxy(): void
    {
        $this->origin->trip(CnbOutage::API, 'Connection timed out');
        $handler = new RecordingHttpHandler([[200, self::JSON]]);

        self::assertSame(['status' => 200, 'body' => self::JSON], $this->http($handler)->get(CnbOutage::API, self::ORIGIN, 5));
        self::assertSame([self::PROXIED], $handler->urls());
        self::assertTrue($this->origin->active(CnbOutage::API), 'Odpověď z cache o stavu ČNB nic neříká.');
    }

    public function testOriginPauseAndProxyFailureSkipOrigin(): void
    {
        $this->origin->trip(CnbOutage::API, 'Connection timed out');
        $handler = new RecordingHttpHandler([[503, '']]);

        self::assertNull($this->http($handler)->get(CnbOutage::API, self::ORIGIN, 5));
        self::assertSame([self::PROXIED], $handler->urls());
    }

    public function testBothPausesSendNothing(): void
    {
        $this->origin->trip(CnbOutage::API, 'Connection timed out');
        $this->proxyOutage->trip('HTTP 503');
        $handler = new RecordingHttpHandler();

        self::assertNull($this->http($handler)->get(CnbOutage::API, self::ORIGIN, 5));
        self::assertSame([], $handler->requests);
    }

    /** Roční lístek: nečitelný JSON z cache nesmí skončit u záložního www.cnb.cz bez pokusu o API ČNB. */
    public function testYearSourceRetriesApiDirectlyWhenProxyReturnsGarbage(): void
    {
        $json = (string) json_encode(['rates' => [
            ['currencyCode' => 'EUR', 'amount' => 1, 'validFor' => '2026-01-02', 'rate' => 24.17],
        ]]);
        $handler = new RecordingHttpHandler([[200, 'not json'], [200, $json]]);

        self::assertSame("Datum|1 EUR\n02.01.2026|24,17\n", (new CnbHttpYearRateSource($this->http($handler)))->fetchYear(2026));
        self::assertSame([
            self::BASE . '/api.cnb.cz/cnbapi/exrates/daily-year?year=2026&lang=EN',
            CnbHttp::API_BASE . 'daily-year?year=2026&lang=EN',
        ], $handler->urls());
    }

    public function testWebFeedGoesThroughProxy(): void
    {
        $text = "Datum|1 EUR\n02.01.2026|24,17\n";
        $handler = new RecordingHttpHandler([[200, '{"rates":[]}'], [200, $text]]);

        self::assertSame($text, (new CnbHttpYearRateSource($this->http($handler)))->fetchYear(2026));
        self::assertSame([
            self::BASE . '/api.cnb.cz/cnbapi/exrates/daily-year?year=2026&lang=EN',
            self::BASE . '/www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/rok.txt?rok=2026',
        ], $handler->urls());
        self::assertFalse($this->proxyOutage->active());
    }
}
