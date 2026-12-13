<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Currency;

use MyInvoice\Service\Currency\CnbExchangeRateClient;
use MyInvoice\Service\Currency\CnbHttp;
use MyInvoice\Service\Currency\CnbHttpYearRateSource;
use MyInvoice\Service\Currency\CnbRateHistory;
use MyInvoice\Service\Currency\CnbOutage;
use PHPUnit\Framework\TestCase;

final class CnbOutageTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/cnb-outage-' . bin2hex(random_bytes(6)) . '/cnb-outage.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @rmdir(dirname($this->file));
    }

    public function testNoStateMeansNoPause(): void
    {
        self::assertFalse((new CnbOutage($this->file))->active(CnbOutage::WEB));
    }

    public function testTripPausesOtherProcessesUntilDeadline(): void
    {
        (new CnbOutage($this->file))->trip(CnbOutage::WEB, 'Connection timed out', 1_000);

        $other = new CnbOutage($this->file);
        self::assertTrue($other->active(CnbOutage::WEB, 1_000 + CnbOutage::PAUSE_SECONDS - 1));
        self::assertFalse($other->active(CnbOutage::WEB, 1_000 + CnbOutage::PAUSE_SECONDS));
        self::assertFalse($other->active(CnbOutage::API, 1_000), 'Výpadek www.cnb.cz nesmí zastavit API ČNB.');
    }

    public function testClearEndsPause(): void
    {
        $outage = new CnbOutage($this->file);
        $outage->trip(CnbOutage::API, 'HTTP 503');
        $outage->trip(CnbOutage::WEB, 'HTTP 503');
        $outage->clear(CnbOutage::API);

        self::assertFalse($outage->active(CnbOutage::API));
        self::assertTrue($outage->active(CnbOutage::WEB));
    }

    /** Během pauzy obou zdrojů se roční lístek ani nezkouší stáhnout: žádný síťový timeout. */
    public function testYearSourceSkipsNetworkDuringPause(): void
    {
        $outage = new CnbOutage($this->file);
        $outage->trip(CnbOutage::API, 'Connection timed out');
        $outage->trip(CnbOutage::WEB, 'Connection timed out');

        $start = microtime(true);
        self::assertNull((new CnbHttpYearRateSource(new CnbHttp($outage)))->fetchYear(2026));
        self::assertLessThan(0.5, microtime(true) - $start);
    }

    /** Roční lístek z API ČNB má po převodu stejný obsah jako roční soubor z www.cnb.cz. */
    public function testApiYearConvertsToYearFileFormat(): void
    {
        $json = json_encode(['rates' => [
            ['currencyCode' => 'EUR', 'amount' => 1, 'validFor' => '2026-01-02', 'rate' => 24.17],
            ['currencyCode' => 'JPY', 'amount' => 100, 'validFor' => '2026-01-02', 'rate' => 13.427],
            ['currencyCode' => 'EUR', 'amount' => 1, 'validFor' => '2026-01-05', 'rate' => 24.2],
            ['currencyCode' => 'ISK', 'amount' => 100, 'validFor' => '2026-01-05', 'rate' => 16.39],
        ]]);
        $text = CnbHttpYearRateSource::apiYearToText((string) $json);

        self::assertSame("Datum|1 EUR|100 ISK|100 JPY\n02.01.2026|24,17||13,427\n05.01.2026|24,2|16,39|\n", $text);
        $parsed = CnbRateHistory::parseYear((string) $text);
        self::assertSame(['EUR' => 24.17, 'JPY' => 0.13427], $parsed['days']['2026-01-02']);
        self::assertSame(['EUR' => 24.2, 'ISK' => 0.1639], $parsed['days']['2026-01-05']);
        self::assertNull(CnbHttpYearRateSource::apiYearToText('{"rates":[]}'));
        self::assertNull(CnbHttpYearRateSource::apiYearToText('<html>'));
    }

    public function testApiDailyKeepsOnlyRequestedDay(): void
    {
        $json = (string) json_encode(['rates' => [
            ['validFor' => '2026-12-11', 'currencyCode' => 'EUR', 'amount' => 1, 'rate' => 24.36],
            ['validFor' => '2026-12-11', 'currencyCode' => 'JPY', 'amount' => 100, 'rate' => 14.5],
        ]]);

        self::assertSame(['EUR' => 24.36, 'JPY' => 0.145], CnbExchangeRateClient::parseApi($json, '2026-12-11'));
        self::assertNull(CnbExchangeRateClient::parseApi($json, '2026-12-12'), 'Víkend: API vrací poslední lístek s jiným dnem.');
        self::assertFalse(CnbExchangeRateClient::parseApi('<html>', '2026-12-11'));
    }
}
