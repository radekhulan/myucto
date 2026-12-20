<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Intrastat;

use MyInvoice\Service\Intrastat\CombinedNomenclature;
use MyInvoice\Service\Intrastat\IntrastatThresholds;
use MyInvoice\Service\Intrastat\SimplifiedReportingExclusions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Číselníky Intrastatu: každý ročník prahů i každý soubor číselníku musí uvádět zdroj,
 * kódy KN8 musí odpovídat oficiálnímu ročníku a ZJEDVYK musí být podmnožinou KN téhož roku.
 */
final class IntrastatCodebooksTest extends TestCase
{
    private const RESOURCES = __DIR__ . '/../../../../resources/ciselniky/';

    public function testEveryThresholdYearCitesItsSource(): void
    {
        self::assertContains(2026, IntrastatThresholds::years());
        self::assertContains(2027, IntrastatThresholds::years());
        foreach (IntrastatThresholds::years() as $year) {
            $rules = IntrastatThresholds::forYear($year);
            self::assertNotNull($rules);
            self::assertMatchesRegularExpression('/\bSb\.|https?:\/\//u', $rules['source'], "Ročník {$year} bez zdroje.");
            self::assertGreaterThan(0, $rules['reporting_threshold_czk']);
            self::assertGreaterThan($rules['reporting_threshold_czk'], $rules['simplified_limit_czk']);
        }
        self::assertNull(IntrastatThresholds::forYear(2028));
    }

    /** @return iterable<string, array{string}> */
    public static function resourceFiles(): iterable
    {
        yield 'KN 2026' => ['kn2026.tsv'];
        yield 'KN 2027' => ['kn2027.tsv'];
        yield 'ZJEDVYK' => ['zjedvyk.tsv'];
    }

    #[DataProvider('resourceFiles')]
    public function testResourceHeaderCitesSourceAndDownloadDate(string $file): void
    {
        $handle = fopen(self::RESOURCES . $file, 'rb');
        self::assertNotFalse($handle);
        $header = '';
        while (($line = fgets($handle)) !== false && str_starts_with($line, '#')) {
            $header .= $line;
        }
        fclose($handle);

        self::assertStringContainsString('Zdroj:', $header);
        self::assertMatchesRegularExpression('/https?:\/\/\S+/', $header);
        self::assertMatchesRegularExpression('/SHA-256 [0-9a-f]{64}/', $header);
        self::assertMatchesRegularExpression('/Staženo \d{4}-\d{2}-\d{2}/u', $header);
    }

    public function testCombinedNomenclatureFollowsYearlyChanges(): void
    {
        $kn = new CombinedNomenclature();

        self::assertTrue($kn->hasYear(2026));
        self::assertTrue($kn->hasYear(2027));
        self::assertFalse($kn->hasYear(2028));
        self::assertSame(9800, $this->codeCount('kn2026.tsv'));
        self::assertSame(9818, $this->codeCount('kn2027.tsv'));

        // KN 2027 rozdělila podpoložku 0201 30 00 (vykostěné hovězí, čerstvé nebo chlazené).
        self::assertTrue($kn->contains(2026, '02013000'));
        self::assertFalse($kn->contains(2026, '02013010'));
        self::assertFalse($kn->contains(2027, '02013000'));
        self::assertTrue($kn->contains(2027, '02013010'));
        self::assertTrue($kn->contains(2027, '27160000'));
        self::assertTrue($kn->contains(2027, '99500000'));
        self::assertFalse($kn->contains(2027, '99999999'));

        self::assertSame('Elektrická energie', $kn->describe(2027, '27160000'));
        self::assertStringStartsWith('Hovězí maso, čerstvé nebo chlazené / Vykostěné / ', (string) $kn->describe(2027, '02013010'));
        self::assertNull($kn->describe(2028, '27160000'));
    }

    /** Kompletní průmyslová zařízení 9880 XX 00 (kapitola 98) v příloze I nejsou, Intrastat je připouští. */
    public function testIndustrialPlantCodesOfChapter98AreAccepted(): void
    {
        $kn = new CombinedNomenclature();
        self::assertTrue($kn->contains(2027, '98808400'));
        self::assertStringContainsString('kapitola 98', (string) $kn->describe(2027, '98808400'));
        self::assertFalse($kn->contains(2027, '98809900'));
        self::assertFalse($kn->contains(2027, '98808401'));
        self::assertFalse($kn->contains(2099, '98808400'), 'Bez číselníku roku se nic neposuzuje.');
    }

    public function testExclusionsAreSubsetOfTheYearsNomenclature(): void
    {
        $kn = new CombinedNomenclature();
        $exclusions = new SimplifiedReportingExclusions();
        $handle = fopen(self::RESOURCES . 'zjedvyk.tsv', 'rb');
        self::assertNotFalse($handle);
        $missing = [];
        $count = [2026 => 0, 2027 => 0];
        while (($line = fgets($handle)) !== false) {
            if ($line[0] === '#') {
                continue;
            }
            $code = substr($line, 0, 8);
            foreach ([2026, 2027] as $year) {
                if ($exclusions->isExcluded($year, $code)) {
                    ++$count[$year];
                    if (!$kn->contains($year, $code)) {
                        $missing[] = "{$year}: {$code}";
                    }
                }
            }
        }
        fclose($handle);

        self::assertSame([], $missing);
        self::assertSame(['2026' => 2656, '2027' => 2657], array_combine(['2026', '2027'], array_values($count)));
        self::assertTrue($exclusions->covers(2027));
        self::assertFalse($exclusions->covers(2028));
        self::assertTrue($exclusions->isExcluded(2026, '02013000'));
        self::assertFalse($exclusions->isExcluded(2027, '02013000'));
    }

    private function codeCount(string $file): int
    {
        $count = 0;
        $handle = fopen(self::RESOURCES . $file, 'rb');
        self::assertNotFalse($handle);
        while (($line = fgets($handle)) !== false) {
            if (preg_match('/^[0-9]{8}\t/', $line) === 1) {
                ++$count;
            }
        }
        fclose($handle);
        return $count;
    }
}
