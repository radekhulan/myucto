<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Ares;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Ares\AresClient;
use MyInvoice\Service\PublicData\PublicDataProxy;
use MyInvoice\Service\PublicData\PublicDataProxyOutage;
use MyInvoice\Tests\Support\RecordingHttpHandler;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** ARES přes sdílenou cache veřejných zdrojů. Syntetická IČO, žádná síť, prázdná ares_cache. */
final class AresClientPublicDataProxyTest extends TestCase
{
    private const IC = '00000001';
    private const ARES = 'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty';
    private const BASE = 'http://127.0.0.1:8090';
    private const ORIGIN = self::ARES . '/' . self::IC;
    private const PROXIED = self::BASE . '/ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/' . self::IC;

    private string $file;

    /** @var array<string, array<string,mixed>> */
    private array $cached = [];

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/ares-pdp-' . bin2hex(random_bytes(6)) . '/outage.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @rmdir(dirname($this->file));
    }

    private function config(string $proxy): Config
    {
        return new Config([
            'ares' => ['api' => self::ARES, 'timeout' => 5, 'cache_ttl' => 86400],
            'public_data' => ['proxy' => $proxy],
        ]);
    }

    private function connection(Config $config): Connection
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $sql): PDOStatement {
            $stmt = $this->createStub(PDOStatement::class);
            $stmt->method('execute')->willReturnCallback(function (array $values) use ($sql): bool {
                if (str_starts_with($sql, 'INSERT')) {
                    $this->cached[$values[0]] = json_decode($values[1], true);
                }
                return true;
            });
            $stmt->method('fetchColumn')->willReturn(false);
            return $stmt;
        });
        $connection = new Connection($config);
        (new \ReflectionProperty(Connection::class, 'pdo'))->setValue($connection, $pdo);
        return $connection;
    }

    private function ares(RecordingHttpHandler $handler, string $proxy = self::BASE): AresClient
    {
        $config = $this->config($proxy);
        return new AresClient(
            $config,
            $this->connection($config),
            new NullLogger(),
            new PublicDataProxy($config, new PublicDataProxyOutage($this->file), new NullLogger(), $handler),
            $handler,
        );
    }

    private static function subject(): string
    {
        return (string) json_encode([
            'ico' => self::IC,
            'obchodniJmeno' => 'Syntetický subjekt s.r.o.',
            'sidlo' => ['nazevObce' => 'Testov', 'psc' => 10000, 'kodStatu' => 'CZ'],
            'pravniForma' => '112',
        ]);
    }

    public function testDisabledProxyAsksAresDirectly(): void
    {
        $handler = new RecordingHttpHandler([[200, self::subject()]]);

        $result = $this->ares($handler, '')->lookup(self::IC);

        self::assertTrue($result['found']);
        self::assertSame([self::ORIGIN], $handler->urls());
        self::assertFileDoesNotExist($this->file);
    }

    public function testSubjectFromProxy(): void
    {
        $handler = new RecordingHttpHandler([[200, self::subject()]]);

        $result = $this->ares($handler)->lookup(self::IC);

        self::assertTrue($result['found']);
        self::assertSame('Syntetický subjekt s.r.o.', $result['data']['company_name']);
        self::assertSame([self::PROXIED], $handler->urls());
    }

    /** 404 přes cache = neexistující IČO, platná odpověď: žádný přímý dotaz ani pauza cache. */
    public function testNotFoundFromProxyIsAnswer(): void
    {
        $handler = new RecordingHttpHandler([[404, '{"kod":"NENALEZENO"}']]);

        self::assertSame(['found' => false, 'source' => 'fresh'], $this->ares($handler)->lookup(self::IC));
        self::assertSame([self::PROXIED], $handler->urls());
        self::assertFalse((new PublicDataProxyOutage($this->file))->active());
        self::assertSame(['found' => false], array_diff_key($this->cached[self::IC], ['normalization_version' => 1]));
    }

    /** 403 = cesta mimo allowlist proxy: dotaz na ARES přímo. */
    public function testForbiddenFromProxyFallsBackToAres(): void
    {
        $handler = new RecordingHttpHandler([[403, 'Forbidden'], [200, self::subject()]]);

        self::assertTrue($this->ares($handler)->lookup(self::IC)['found']);
        self::assertSame([self::PROXIED, self::ORIGIN], $handler->urls());
        self::assertTrue((new PublicDataProxyOutage($this->file))->active());
    }

    public function testProxyTimeoutFallsBackToAres(): void
    {
        $handler = new RecordingHttpHandler(['timeout', [404, '']]);

        self::assertSame(['found' => false, 'source' => 'fresh'], $this->ares($handler)->lookup(self::IC));
        self::assertSame([self::PROXIED, self::ORIGIN], $handler->urls());
    }

    public function testInvalidJsonFromProxyFallsBackToAres(): void
    {
        $handler = new RecordingHttpHandler([[200, '<html>'], [200, self::subject()]]);

        self::assertTrue($this->ares($handler)->lookup(self::IC)['found']);
        self::assertSame([self::PROXIED, self::ORIGIN], $handler->urls());
    }
}
