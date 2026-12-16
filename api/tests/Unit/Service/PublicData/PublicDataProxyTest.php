<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\PublicData;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Ares\AresClient;
use MyInvoice\Service\Currency\CnbHttp;
use MyInvoice\Service\PublicData\PublicDataProxy;
use MyInvoice\Service\PublicData\PublicDataProxyOutage;
use MyInvoice\Tests\Support\RecordingHttpHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PublicDataProxyTest extends TestCase
{
    private const BASE = 'http://127.0.0.1:8090';
    private const ORIGIN = 'https://api.cnb.cz/cnbapi/exrates/daily?date=2026-12-16&lang=EN';
    private const PROXIED = self::BASE . '/api.cnb.cz/cnbapi/exrates/daily?date=2026-12-16&lang=EN';

    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/pdp-outage-' . bin2hex(random_bytes(6)) . '/outage.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @rmdir(dirname($this->file));
    }

    /** @param array<string,mixed> $publicData */
    private function proxy(RecordingHttpHandler $http, array $publicData = ['proxy' => self::BASE]): PublicDataProxy
    {
        return new PublicDataProxy(
            new Config(['public_data' => $publicData]),
            new PublicDataProxyOutage($this->file),
            new NullLogger(),
            $http,
        );
    }

    public function testDisabledProxySendsNothing(): void
    {
        $http = new RecordingHttpHandler();

        self::assertNull($this->proxy($http, ['proxy' => ''])->fetch(self::ORIGIN));
        self::assertSame([], $http->requests);
        self::assertFileDoesNotExist($this->file);
    }

    public function testServesAnswerFromProxyWithShortTimeout(): void
    {
        $http = new RecordingHttpHandler([[200, '{"rates":[]}']]);

        self::assertSame(['status' => 200, 'body' => '{"rates":[]}'], $this->proxy($http)->fetch(self::ORIGIN));
        self::assertSame([['url' => self::PROXIED, 'connect_timeout' => 2.0, 'timeout' => 15.0]], $http->requests);
    }

    public function testTimeoutIsConfigurable(): void
    {
        $http = new RecordingHttpHandler([[200, 'x']]);
        $this->proxy($http, ['proxy' => self::BASE, 'proxy_timeout' => 0.5])->fetch(self::ORIGIN);

        self::assertSame(15.0, $http->requests[0]['timeout'], 'celý požadavek smí čekat na zdroj přes prázdnou cache');
        self::assertSame(0.5, $http->requests[0]['connect_timeout']);
    }

    /** 404 (neexistující IČO) a 400 jsou odpověď zdroje, ne porucha cache. */
    #[DataProvider('upstreamAnswers')]
    public function testUpstreamClientErrorsPassThrough(int $status): void
    {
        $http = new RecordingHttpHandler([[$status, '']]);

        self::assertSame(['status' => $status, 'body' => ''], $this->proxy($http)->fetch(self::ORIGIN));
        self::assertFalse((new PublicDataProxyOutage($this->file))->active());
    }

    /** @return array<string, array{int}> */
    public static function upstreamAnswers(): array
    {
        return ['404' => [404], '400' => [400]];
    }

    /** @return array<string, array{mixed, ?callable}> */
    public static function proxyFailures(): array
    {
        return [
            'timeout' => ['timeout', null],
            'HTTP 502' => [[502, 'Bad Gateway'], null],
            'HTTP 503' => [[503, ''], null],
            'HTTP 403 (cesta mimo allowlist)' => [[403, 'Forbidden'], null],
            'přesměrování' => [[302, ''], null],
            'prázdná odpověď' => [[200, "  \n"], null],
            'odpověď odmítnutá volajícím' => [[200, '<html>chyba</html>'], static fn (string $b): bool => is_array(json_decode($b, true))],
        ];
    }

    /** Porucha cache: volající se má zeptat zdroje a další procesy instance cache deset minut vynechají. */
    #[DataProvider('proxyFailures')]
    public function testFailurePausesProxyForWholeInstance(mixed $answer, ?callable $accept): void
    {
        $http = new RecordingHttpHandler([$answer]);

        self::assertNull($this->proxy($http)->fetch(self::ORIGIN, [], $accept));

        $outage = new PublicDataProxyOutage($this->file);
        self::assertTrue($outage->active());
        self::assertTrue($outage->active(time() + PublicDataProxyOutage::PAUSE_SECONDS - 5));
        self::assertFalse($outage->active(time() + PublicDataProxyOutage::PAUSE_SECONDS + 1));

        $other = new RecordingHttpHandler();
        self::assertNull($this->proxy($other)->fetch(self::ORIGIN), 'Během pauzy se cache neptá.');
        self::assertSame([], $other->requests);
    }

    public function testSuccessEndsPause(): void
    {
        (new PublicDataProxyOutage($this->file))->trip('HTTP 503', time() - PublicDataProxyOutage::PAUSE_SECONDS - 1);
        $http = new RecordingHttpHandler([[200, 'ok']]);

        self::assertNotNull($this->proxy($http)->fetch(self::ORIGIN));
        self::assertFileDoesNotExist($this->file);
    }

    /** Cache je nepovinný parametr klientů, autowiring by ho nechal null a cache by se nikdy nepoužila. */
    public function testContainerInjectsProxyIntoClients(): void
    {
        $container = Bootstrap::buildContainer();
        foreach ([CnbHttp::class, AresClient::class] as $class) {
            $proxy = (new \ReflectionProperty($class, 'proxy'))->getValue($container->get($class));
            self::assertInstanceOf(PublicDataProxy::class, $proxy, $class);
        }
    }
}
