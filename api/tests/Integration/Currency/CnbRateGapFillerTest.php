<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Currency;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Currency\CnbRateDiagnostics;
use MyInvoice\Service\Currency\CnbRateGapFiller;
use MyInvoice\Service\Currency\CnbRateHistory;
use MyInvoice\Service\Currency\CnbYearRateSource;
use MyInvoice\Tests\Support\FakeCnbYearRateSource;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Prevence děr v kurzech ČNB na instanci ({@see CnbRateGapFiller}): denní cron a krok po
 * aktualizaci doplní aktuální a předchozí rok z ročních souborů, výpadek sítě jen zapíšou,
 * Diagnostika ({@see CnbRateDiagnostics}) na mezeru upozorní varováním.
 *
 * „Dnešek" je syntetický 14. 6. 1996, hlídané období tedy 1. 1. 1995 až 14. 6. 1996:
 * kurzy těch let s daty jiných testů nekolidují, síť se nevolá. Vše v transakci.
 */
#[Group('integration')]
final class CnbRateGapFillerTest extends TestCase
{
    private Connection $db;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        $this->db = Bootstrap::buildContainer()->get(Connection::class);
        $this->db->pdo()->beginTransaction();
        $this->db->pdo()->exec("DELETE FROM exchange_rates WHERE rate_date >= '1995-01-01' AND rate_date < '1997-01-01'");
        $this->today = new \DateTimeImmutable('1996-06-14');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testPeriodIsPreviousAndCurrentYear(): void
    {
        self::assertSame(['1995-01-01', '1996-06-14'], CnbRateGapFiller::period($this->today));
    }

    public function testEmptyTableFillsPreviousAndCurrentYear(): void
    {
        $source = new FakeCnbYearRateSource();
        $filler = $this->filler($source);

        $report = $filler->fill($this->today, ['EUR', 'USD']);

        self::assertNull($report['error']);
        self::assertSame([1995, 1996], $source->calls, 'jeden požadavek na rok');
        self::assertSame([1995, 1996], $report['fetched_years']);
        self::assertSame([], $report['failed_years']);
        self::assertGreaterThan(300, $report['gap_days']);
        self::assertSame($report['gap_days'], $report['fetched_days']);
        self::assertSame(0, $report['missing_days']);
        self::assertSame(FakeCnbYearRateSource::eur('1995-01-03'),
            (new CnbRateHistory($this->db, $source))->rateOn('EUR', '1995-01-03'));

        $again = $filler->fill($this->today, ['EUR', 'USD']);
        self::assertSame(0, $again['gap_days']);
        self::assertSame([1995, 1996], $source->calls, 'úplná tabulka síť nevolá');
    }

    public function testStoredRatesAreNotOverwritten(): void
    {
        $this->db->pdo()->exec("INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES ('1996-03-04', 'EUR', 99)");

        $this->filler(new FakeCnbYearRateSource())->fill($this->today, ['EUR']);

        self::assertSame(99.0, (new CnbRateHistory($this->db, new FakeCnbYearRateSource()))->rateOn('EUR', '1996-03-04'));
    }

    public function testNetworkFailureIsReportedWithoutException(): void
    {
        $source = new FakeCnbYearRateSource(fail: true);

        $report = $this->filler($source)->fill($this->today, ['EUR']);

        self::assertNull($report['error']);
        self::assertSame([1995, 1996], $report['failed_years']);
        self::assertSame(0, $report['fetched_days']);
        self::assertSame($report['gap_days'], $report['missing_days']);
        self::assertGreaterThan(0, $report['missing_days']);
        self::assertStringContainsString('EUR 2. 1. 1995', $report['missing']);
    }

    public function testUnexpectedErrorIsReportedWithoutException(): void
    {
        $source = new class implements CnbYearRateSource {
            public function fetchYear(int $year): ?string
            {
                throw new \RuntimeException('spojení přerušeno');
            }
        };

        $report = $this->filler($source)->fill($this->today, ['EUR']);

        self::assertSame('spojení přerušeno', $report['error']);
    }

    public function testDryRunOnlyCountsGaps(): void
    {
        $source = new FakeCnbYearRateSource();

        $report = $this->filler($source)->fill($this->today, ['EUR'], apply: false);

        self::assertSame([], $source->calls);
        self::assertGreaterThan(0, $report['gap_days']);
        self::assertSame($report['gap_days'], $report['missing_days']);
    }

    public function testInstanceCurrenciesSkipCurrencyCnbStoppedPublishing(): void
    {
        $filler = $this->filler(new FakeCnbYearRateSource());
        $seeded = $filler->currencies('1995-01-01', '1996-06-14');
        self::assertContains('EUR', $seeded, 'měna firem z číselníku měn');
        self::assertNotContains('CZK', $seeded);

        // Kurzy v období existují, ale jen pro USD: měny firem bez jediného kurzu ČNB nevyhlašuje.
        $this->db->pdo()->exec("INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES ('1996-03-04', 'USD', 22)");
        self::assertNotContains('EUR', $filler->currencies('1995-01-01', '1996-06-14'));

        $this->db->pdo()->exec("INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES ('1996-03-04', 'EUR', 25)");
        self::assertContains('EUR', $filler->currencies('1995-01-01', '1996-06-14'));
    }

    public function testDiagnosticsWarnsAboutGap(): void
    {
        $this->db->pdo()->exec("INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES ('1996-03-04', 'EUR', 25)");
        $source = new FakeCnbYearRateSource();
        $diagnostics = new CnbRateDiagnostics($this->filler($source));

        $check = $diagnostics->check($this->today, ['EUR']);

        self::assertSame('cnb_rates', $check['id']);
        self::assertSame('warn', $check['status']);
        self::assertSame('1. 1. 1995 - 14. 6. 1996', $check['expected']);
        self::assertSame('EUR', $check['info']);
        self::assertGreaterThan(300, $check['meta']['missing_days']);
        self::assertStringStartsWith($check['meta']['missing_days'] . ': EUR 2. 1. 1995 - ', $check['actual']);
        self::assertSame('php api/bin/backfill-cnb-rates.php --from=1995 --to=1996 --apply', $check['meta']['command']);
        self::assertSame([], $source->calls, 'Diagnostika síť nevolá');
    }

    public function testDiagnosticsIsOkWhenComplete(): void
    {
        $source = new FakeCnbYearRateSource();
        $filler = $this->filler($source);
        $filler->fill($this->today, ['EUR']);

        $check = (new CnbRateDiagnostics($filler))->check($this->today, ['EUR']);

        self::assertSame('ok', $check['status']);
        self::assertSame('', $check['actual']);
        self::assertSame(0, $check['meta']['missing_days']);
    }

    public function testDiagnosticsIsNeutralWithoutForeignCurrency(): void
    {
        $source = new FakeCnbYearRateSource();
        $check = (new CnbRateDiagnostics($this->filler($source)))->check($this->today, []);

        self::assertSame('ok', $check['status']);
        self::assertSame('no_currency', $check['variant']);
        self::assertSame([], $source->calls, 'Diagnostika síť nevolá');
    }

    public function testDiagnosticsAppendsWarningToSummary(): void
    {
        $report = ['summary' => ['status' => 'ok', 'ok' => 1, 'warn' => 0, 'fail' => 0, 'skip' => 0], 'checks' => []];
        $diagnostics = new CnbRateDiagnostics(new CnbRateGapFiller($this->db,
            new CnbRateHistory($this->db, new FakeCnbYearRateSource())));

        $report = $diagnostics->appendTo($report);

        $check = $report['checks'][0];
        self::assertSame('cnb_rates', $check['id']);
        // Měny instance s kurzy v aktuálním a předchozím roce: výsledek závisí na obsahu testovací DB,
        // souhrn ale musí odpovídat stavu kontroly.
        self::assertSame($check['status'] === 'warn' ? 'warn' : 'ok', $report['summary']['status']);
        self::assertSame($check['status'] === 'warn' ? 1 : 0, $report['summary']['warn']);
    }

    private function filler(CnbYearRateSource $source): CnbRateGapFiller
    {
        return new CnbRateGapFiller($this->db, new CnbRateHistory($this->db, $source));
    }
}
