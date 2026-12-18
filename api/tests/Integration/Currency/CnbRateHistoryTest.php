<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Currency;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Currency\CnbRateHistory;
use MyInvoice\Tests\Support\FakeCnbYearRateSource;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Pokrytí a doplnění historie kurzů ČNB ({@see CnbRateHistory}): víkendy a svátky kryje
 * předchozí vyhlášený den, hranice roku stahuje dva roční soubory, výpadek sítě se pozná,
 * hospodářský rok začíná týden před posledním dnem předchozího období.
 *
 * Roky 1995-1996: syntetické kurzy, které s daty jiných testů nekolidují. Vše v transakci.
 */
#[Group('integration')]
final class CnbRateHistoryTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        $this->db = Bootstrap::buildContainer()->get(Connection::class);
        $this->db->pdo()->beginTransaction();
        $this->db->pdo()->exec("DELETE FROM exchange_rates WHERE rate_date >= '1995-01-01' AND rate_date < '1997-01-01'");
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testEmptyTableMissesOnlyWorkingDays(): void
    {
        $history = new CnbRateHistory($this->db, new FakeCnbYearRateSource());
        // 23. 12. 1995 sobota … 2. 1. 1996 úterý; 25.+26. 12. a 1. 1. svátky.
        $coverage = $history->coverage(['usd', 'CZK'], '1995-12-23', '1996-01-02');

        self::assertSame(['USD'], $coverage->currencies);
        self::assertFalse($coverage->complete());
        self::assertSame(['1995-12-27', '1995-12-28', '1995-12-29', '1996-01-02'], $coverage->missing['USD']);
        self::assertSame([1995, 1996], $coverage->missingYears());
        self::assertSame('php api/bin/backfill-cnb-rates.php --from=1995 --to=1996 --apply', $coverage->backfillCommand());
        self::assertStringContainsString('USD 27. 12. 1995 - 2. 1. 1996', $coverage->describeMissing());
    }

    public function testWeekendAndHolidayAreCoveredByPreviousPublishedDay(): void
    {
        $this->insertRates('USD', ['1996-04-04', '1996-04-05', '1996-04-09']);
        $history = new CnbRateHistory($this->db, new FakeCnbYearRateSource());
        // 6.+7. 4. 1996 víkend, 8. 4. Velikonoční pondělí.
        $coverage = $history->coverage(['USD'], '1996-04-04', '1996-04-09');

        self::assertTrue($coverage->complete());
        self::assertSame(3, $coverage->cachedDays);
        self::assertSame(25.0, $history->rateOn('USD', '1996-04-08'), 'svátek kryje kurz pátku');
        self::assertNull($history->rateOn('USD', '1996-04-03'), 'bez kurzu v týdnu před dnem kurz chybí');
    }

    public function testEnsureFetchesBothYearsAcrossYearBoundaryOnce(): void
    {
        $this->insertRates('USD', ['1995-12-27']);
        $source = new FakeCnbYearRateSource();
        $history = new CnbRateHistory($this->db, $source);

        $coverage = $history->ensure(['USD', 'JPY'], CnbRateHistory::requiredFrom('1996-01-01'), '1996-01-31');

        self::assertTrue($coverage->complete(), $coverage->describeMissing());
        self::assertSame([1995, 1996], $source->calls);
        self::assertSame([1995, 1996], $coverage->fetchedYears);
        self::assertSame(1, $coverage->cachedDays);
        self::assertGreaterThan(20, $coverage->fetchedDays);
        self::assertSame(FakeCnbYearRateSource::usd('1996-01-02'), $history->rateOn('USD', '1996-01-02'));
        self::assertEqualsWithDelta(0.15001, $history->rateOn('JPY', '1996-01-02'), 1e-6, 'JPY za 100 jednotek se dělí');

        $again = $history->ensure(['USD', 'JPY'], CnbRateHistory::requiredFrom('1996-01-01'), '1996-01-31');
        self::assertTrue($again->complete());
        self::assertSame([1995, 1996], $source->calls, 'pokrytá tabulka už síť nevolá');
    }

    /** Dávka zkoušek nanečisto: transakce zkoušky vrátí stažené kurzy, další firma je dostane z paměti bez sítě. */
    public function testRolledBackRatesAreRestoredWithoutSecondDownload(): void
    {
        $source = new FakeCnbYearRateSource();
        $history = new CnbRateHistory($this->db, $source);
        $this->db->pdo()->exec('SAVEPOINT dry_run');
        self::assertTrue($history->ensure(['USD'], '1996-03-01', '1996-03-31')->complete());
        $this->db->pdo()->exec('ROLLBACK TO SAVEPOINT dry_run');
        self::assertFalse($history->coverage(['USD'], '1996-03-01', '1996-03-31')->complete());

        self::assertTrue($history->ensure(['USD'], '1996-03-01', '1996-03-31')->complete());
        self::assertSame([1996], $source->calls);
    }

    public function testEnsureReportsNetworkFailure(): void
    {
        $source = new FakeCnbYearRateSource(fail: true);
        $coverage = (new CnbRateHistory($this->db, $source))->ensure(['USD'], '1996-03-01', '1996-03-31');

        self::assertFalse($coverage->complete());
        self::assertSame([1996], $coverage->failedYears);
        self::assertSame([1996], $source->calls);
        self::assertCount(21, $coverage->missing['USD']);
    }

    public function testWorkingDayMissingInCnbYearFileIsNotAGap(): void
    {
        $source = new FakeCnbYearRateSource(unpublished: ['1996-03-14']);
        $history = new CnbRateHistory($this->db, $source);

        self::assertContains('1996-03-14', $history->coverage(['USD'], '1996-03-11', '1996-03-15')->missing['USD']);
        $coverage = $history->ensure(['USD'], '1996-03-11', '1996-03-15');
        self::assertTrue($coverage->complete(), 'den, který ČNB nevyhlásila, kryje předchozí kurz');
        self::assertSame(FakeCnbYearRateSource::usd('1996-03-13'), $history->rateOn('USD', '1996-03-14'));
    }

    /** #573: agenda vedená od roku 1997 chtěla kurzy EUR i před jeho zavedením. */
    public function testEuroIsNotRequiredBeforeCnbStartedPublishingIt(): void
    {
        $this->db->pdo()->exec("DELETE FROM exchange_rates WHERE currency_code = 'EUR' AND rate_date < '1999-01-11'");
        $this->insertRates('EUR', ['1999-01-04', '1999-01-05', '1999-01-06', '1999-01-07', '1999-01-08']);
        $source = new FakeCnbYearRateSource(fail: true);
        $history = new CnbRateHistory($this->db, $source);

        $coverage = $history->ensure(['EUR'], '1997-11-25', '1999-01-08');

        self::assertTrue($coverage->complete(), $coverage->describeMissing());
        self::assertSame([], $source->calls, 'bez mezery se ČNB nevolá');

        $this->db->pdo()->exec("DELETE FROM exchange_rates WHERE currency_code = 'EUR' AND rate_date = '1999-01-04'");
        self::assertSame(['1999-01-04'], $history->coverage(['EUR'], '1998-12-28', '1999-01-05')->missing['EUR'] ?? [],
            'od prvního vyhlášení je chybějící kurz EUR dál mezerou');
    }

    public function testUnknownCurrencyIsReportedWithoutNetwork(): void
    {
        $source = new FakeCnbYearRateSource();
        $coverage = (new CnbRateHistory($this->db, $source))->ensure(['XYZ'], '1996-03-01', '1996-03-31');

        self::assertTrue($coverage->complete());
        self::assertSame(['XYZ'], $coverage->unknown);
        self::assertSame([], $source->calls);
    }

    public function testNoForeignCurrencyNeedsNoNetwork(): void
    {
        $source = new FakeCnbYearRateSource();
        $coverage = (new CnbRateHistory($this->db, $source))->ensure(['CZK', ''], '1996-01-01', '1996-12-31');

        self::assertTrue($coverage->isEmpty());
        self::assertSame([], $source->calls);
    }

    public function testRequiredFromCoversLastDayOfPreviousPeriod(): void
    {
        self::assertSame('2025-12-24', CnbRateHistory::requiredFrom('2026-01-01'));
        // Hospodářský rok od 1. 7.: počáteční stav k 30. 6., týden rezervy před ním.
        self::assertSame('2025-06-23', CnbRateHistory::requiredFrom('2025-07-01'));
    }

    public function testParseYearNormalizesMultiplierAndSkipsEmptyCells(): void
    {
        $parsed = CnbRateHistory::parseYear("Datum|1 EUR|100 JPY\n02.01.2024|24,725|15,278\n03.01.2024|24,700|\n");

        self::assertSame('ok', $parsed['status']);
        self::assertSame(2, $parsed['lines']);
        self::assertSame(['EUR' => 24.725, 'JPY' => 0.15278], $parsed['days']['2024-01-02']);
        self::assertSame(['EUR' => 24.7], $parsed['days']['2024-01-03']);
        self::assertSame('bad_header', CnbRateHistory::parseYear('nesmysl')['status']);
        self::assertSame('no_currency', CnbRateHistory::parseYear("Datum|x\n02.01.2024|1\n")['status']);
    }

    /** @param list<string> $dates */
    private function insertRates(string $currency, array $dates): void
    {
        $stmt = $this->db->pdo()->prepare('INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES (?, ?, 25)');
        foreach ($dates as $date) {
            $stmt->execute([$date, $currency]);
        }
    }
}
