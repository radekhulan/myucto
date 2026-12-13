<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Currency;

use MyInvoice\Service\Currency\CnbHttpYearRateSource;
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
        self::assertFalse((new CnbOutage($this->file))->active());
    }

    public function testTripPausesOtherProcessesUntilDeadline(): void
    {
        (new CnbOutage($this->file))->trip('Connection timed out', 1_000);

        $other = new CnbOutage($this->file);
        self::assertTrue($other->active(1_000 + CnbOutage::PAUSE_SECONDS - 1));
        self::assertFalse($other->active(1_000 + CnbOutage::PAUSE_SECONDS));
    }

    public function testClearEndsPause(): void
    {
        $outage = new CnbOutage($this->file);
        $outage->trip('HTTP 503');
        $outage->clear();

        self::assertFalse($outage->active());
    }

    /** Během pauzy se roční soubor ani nezkouší stáhnout: žádný síťový timeout. */
    public function testYearSourceSkipsNetworkDuringPause(): void
    {
        $outage = new CnbOutage($this->file);
        $outage->trip('Connection timed out');

        $start = microtime(true);
        self::assertNull((new CnbHttpYearRateSource($outage))->fetchYear(2026));
        self::assertLessThan(0.5, microtime(true) - $start);
    }
}
