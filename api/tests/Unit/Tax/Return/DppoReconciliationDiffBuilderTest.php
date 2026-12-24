<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge;
use MyInvoice\Service\Tax\Return\DppoReconciliationDiffBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Featura A — diff „náš výpočet vs. podané přiznání". Čistá logika bez DB/XML;
 * pokrývá shodu, rozdíl nad toleranci, toleranci 1 Kč, chybějící atribut v XML (= 0)
 * a sledování řádku s největším rozdílem (typicky ten, kde je vada).
 */
final class DppoReconciliationDiffBuilderTest extends TestCase
{
    private function line(int $line, float $value): array
    {
        return ['line' => $line, 'code' => (string) $line, 'label' => 'Řádek ' . $line, 'value' => $value, 'source' => 'test'];
    }

    public function testAllMatchWhenValuesEqual(): void
    {
        $ourLines = [$this->line(10, 500000.0), $this->line(200, 580000.0)];
        $filed = [10 => 500000.0, 200 => 580000.0];

        $diff = (new DppoReconciliationDiffBuilder())->build($ourLines, $filed);

        self::assertSame(2, $diff['matched']);
        self::assertSame(0, $diff['mismatched']);
        self::assertSame(0.0, $diff['max_abs_diff']);
        self::assertNull($diff['max_abs_diff_line']);
        foreach ($diff['rows'] as $row) {
            self::assertTrue($row['match']);
            self::assertSame(0.0, $row['diff']);
        }
    }

    public function testDetectsMismatchAndTracksMaxDiffLine(): void
    {
        $ourLines = [$this->line(10, 500000.0), $this->line(200, 580000.0), $this->line(290, 70560.0)];
        $filed = [10 => 500000.0, 200 => 536838.0, 290 => 70560.0]; // reálný nález: 95 100 vs 536 838 typu rozdílu na ř.200

        $diff = (new DppoReconciliationDiffBuilder())->build($ourLines, $filed);

        self::assertSame(2, $diff['matched']);
        self::assertSame(1, $diff['mismatched']);
        self::assertSame(200, $diff['max_abs_diff_line']);
        self::assertEqualsWithDelta(43162.0, $diff['max_abs_diff'], 0.01);

        $row200 = self::rowFor($diff['rows'], 200);
        self::assertFalse($row200['match']);
        self::assertSame(580000.0, $row200['our_value']);
        self::assertSame(536838.0, $row200['filed_value']);
        self::assertEqualsWithDelta(43162.0, $row200['diff'], 0.01);
    }

    public function testWithinOneCzkToleranceCountsAsMatch(): void
    {
        $ourLines = [$this->line(340, 100000.5)];
        $filed = [340 => 100000.0]; // 0.5 Kč rozdíl — zaokrouhlovací šum, ne vada

        $diff = (new DppoReconciliationDiffBuilder())->build($ourLines, $filed);

        self::assertSame(1, $diff['matched']);
        self::assertTrue($diff['rows'][0]['match']);
    }

    public function testMissingFiledAttributeTreatedAsZeroNotPresent(): void
    {
        $ourLines = [$this->line(62, 5000.0)];
        $filed = []; // atribut v podaném XML chybí (EPO konvence: nulové se nevypisují)

        $diff = (new DppoReconciliationDiffBuilder())->build($ourLines, $filed);

        $row = $diff['rows'][0];
        self::assertFalse($row['filed_present']);
        self::assertSame(0.0, $row['filed_value']);
        self::assertSame(5000.0, $row['diff']);
        self::assertFalse($row['match']);
    }

    /**
     * Ř. 330 (kontrolní daň podle sazby, `kc_ii320_330`) podání vždy nese, ale porovnání ho
     * nečetlo: rozdíl na něm zůstal skrytý.
     */
    public function testControlTaxLine330IsCompared(): void
    {
        $ourLines = [$this->line(200, 100000.0), $this->line(310, 21000.0)];
        $parsed = ['lines' => [200 => 100000.0, 310 => 21000.0], 'extra' => ['kc_ii320_330' => ['value' => 19000.0, 'label' => 'ř. 330']]];

        $diff = (new DppoReconciliationDiffBuilder())->build($ourLines, DppoReconciliationDiffBuilder::filedLines($parsed));

        $row = self::rowFor($diff['rows'], 330);
        self::assertTrue($row['filed_present']);
        self::assertSame(21000.0, $row['our_value']);
        self::assertSame(19000.0, $row['filed_value']);
        self::assertFalse($row['match']);
        self::assertSame(1, $diff['mismatched']);
    }

    /** Ztráta (ř. 200 < 0): naše podání ř. 330 nenese, podání s nulou sedí, s daní nesedí. */
    public function testControlTaxLine330ForLoss(): void
    {
        $ourLines = [$this->line(200, -5000.0), $this->line(310, 0.0)];
        $zero = (new DppoReconciliationDiffBuilder())->build($ourLines, [200 => -5000.0, 330 => 0.0]);
        self::assertTrue(self::rowFor($zero['rows'], 330)['match']);

        $taxed = (new DppoReconciliationDiffBuilder())->build($ourLines, [200 => -5000.0, 330 => 1050.0]);
        self::assertFalse(self::rowFor($taxed['rows'], 330)['match']);
    }

    /** Přesun záporné částky na ř. 62 porovnání vysvětlí jen u neziskovky a jen když částky sedí. */
    public function testNegativeLineMovedToLine62IsExplained(): void
    {
        $notice = static fn (array $ours, array $filed, array $result = ['nonprofit' => []]): ?string => DppoReconciliationDiffBuilder::movedNegativeLinesNotice(
            $result, (new DppoReconciliationDiffBuilder())->build($ours, $filed)['rows']);
        $item = static fn (int $line, int $cents): array => ['line' => $line, 'amount_cents' => $cents, 'text' => NonprofitDppoClassificationBridge::NEGATIVE_TEXTS[$line]];
        $bridge = static fn (array ...$items): array => ['nonprofit' => ['bridge' => ['line62_items' => $items]]];
        $interest = $item(120, 1900);
        $reversal = ['line' => 101, 'amount_cents' => 10000, 'text' => NonprofitDppoClassificationBridge::REVERSAL_TEXTS[101]];
        $both = $bridge($item(101, 500), $interest);
        self::assertStringContainsString('ř. 101, 120.', (string) $notice([$this->line(62, 24.0)], [101 => -5.0, 120 => -19.0], $both));
        self::assertStringContainsString('ř. 120.', (string) $notice([$this->line(62, 119.0)], [62 => 100.0, 120 => -19.0], $bridge($reversal, $interest)));
        $four = $bridge($item(101, 49), $item(109, 49), $item(110, 49), $item(120, 1949));
        self::assertStringContainsString('ř. 120.', (string) $notice([$this->line(62, 21.0)], [120 => -19.0], $four));
        self::assertNull($notice([$this->line(62, 22.0)], [120 => -19.0], $four), 'víc než zaokrouhlení');
        self::assertNull($notice([$this->line(62, 21.0)], [120 => -19.0]), 'jediný řádek se liší nejvýš o korunu');
        self::assertNull($notice([$this->line(62, 24.0)], [120 => 19.0]));
        self::assertNull($notice([$this->line(62, 0.0), $this->line(120, -19.0)], [120 => -19.0]));
        self::assertNull($notice([$this->line(62, 0.0)], [120 => -19.0]));
        self::assertNull($notice([$this->line(62, 5000.0)], [120 => -19.0]), 'jiná změna na ř. 62');
        self::assertNull($notice([$this->line(62, 19.0)], [120 => -19.0], []), 'mimo rámec 504');
    }

    public function testNegativeCostLineMovedToLine162IsExplained(): void
    {
        $notice = static fn (array $ours, array $filed, int $cost = 1900, array ...$items): ?string => DppoReconciliationDiffBuilder::movedNegativeLinesNotice(
            ['nonprofit' => ['bridge' => ['line_cents' => [162 => $cost], 'line62_items' => $items]]], (new DppoReconciliationDiffBuilder())->build($ours, $filed)['rows']);
        $sums = [$this->line(70, 0.0), $this->line(170, 19.0)];
        self::assertStringContainsString('ř. 40. Aplikace takovou částku uvádí na ř. 162 ', (string) $notice([$this->line(162, 19.0), ...$sums], [40 => -19.0, 70 => -19.0]));
        $interest = ['line' => 120, 'amount_cents' => 500, 'text' => NonprofitDppoClassificationBridge::NEGATIVE_TEXTS[120]];
        self::assertStringContainsString('ř. 40, 120. Aplikace takovou částku uvádí na ř. 62, z ř. 40 na ř. 162,', (string) $notice(
            [$this->line(62, 5.0), $this->line(70, 5.0), $this->line(162, 19.0), $this->line(170, 19.0)], [40 => -19.0, 70 => -19.0, 120 => -5.0, 170 => -5.0], 1900, $interest));
        self::assertNull($notice([$this->line(162, 19.0)], [40 => -20.0]));
        self::assertNull($notice([$this->line(162, 25.0)], [40 => -19.0]), 'jiná změna na ř. 162');
        self::assertNull($notice([$this->line(162, 19.0), $this->line(70, 50.0)], [40 => -19.0, 70 => -19.0]));
        self::assertNull($notice([$this->line(162, 0.0)], [40 => -19.0], 0));
    }

    public function testUnrelatedDifferencesAreNotExplainedAsNegativeIncome(): void
    {
        $notice = static fn (array $ours, array $filed, array ...$items): ?string => DppoReconciliationDiffBuilder::movedNegativeLinesNotice(
            ['nonprofit' => ['bridge' => ['line62_items' => $items]]], (new DppoReconciliationDiffBuilder())->build($ours, $filed)['rows']);
        $interest = ['line' => 120, 'amount_cents' => 1900, 'text' => NonprofitDppoClassificationBridge::NEGATIVE_TEXTS[120]];
        $grant = ['line' => 101, 'amount_cents' => 500, 'text' => NonprofitDppoClassificationBridge::NEGATIVE_TEXTS[101]];
        $reversal = ['line' => 101, 'amount_cents' => 1900, 'text' => NonprofitDppoClassificationBridge::REVERSAL_TEXTS[101]];
        self::assertNull($notice([$this->line(62, 0.0)], [120 => -1.0]));
        self::assertNull($notice([$this->line(62, 19.0)], [101 => -19.0], $reversal));
        self::assertNull($notice([$this->line(62, 19.0)], [101 => -19.0], $interest));
        self::assertNull($notice([$this->line(62, 24.0)], [101 => -19.0, 120 => -5.0], $interest, $grant));
        self::assertNull($notice([$this->line(62, 19.0), $this->line(70, 32.0)], [120 => -19.0], $interest));
        self::assertNull($notice([$this->line(62, 19.0), $this->line(170, 2.0)], [120 => -19.0, 170 => -19.0], $interest));
    }

    /** @param list<array<string,mixed>> $rows */
    private static function rowFor(array $rows, int $line): array
    {
        foreach ($rows as $r) {
            if ($r['line'] === $line) {
                return $r;
            }
        }
        throw new \RuntimeException("Řádek $line nenalezen");
    }
}
