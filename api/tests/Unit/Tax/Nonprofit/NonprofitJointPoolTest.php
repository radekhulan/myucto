<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use PHPUnit\Framework\TestCase;

/**
 * Pool neutrálních řádků společné alokace (NonprofitTaxSourceRepository::neutralJointLineIds), sdílený starší
 * i stránkovanou čtečkou podkladů J6: zdroj a kompenzace všech dávek se stejným zdrojem, jen řádky období. Dávka zrušená
 * v témže období (NonprofitTaxSourceRepository::cancelledJointBatchIds, od pravidel cancelled-allocations.v1) je neutrální celá.
 */
final class NonprofitJointPoolTest extends TestCase
{
    public function testPoolSpansBatchesOfTheSameSource(): void
    {
        // Dávka 1 zrušená (kompenzace 11 a její zrušení 12), dávka 2 znovu provedená (kompenzace 21); cíle 13 a 22 do poolu nepatří.
        $projections = [
            1 => [10 => self::line('source', 10), 11 => self::line('compensation', 10), 12 => self::line('cancellation_compensation', 10), 13 => self::line('target', 10)],
            2 => [10 => self::line('source', 10, 2), 21 => self::line('compensation', 10, 2), 22 => self::line('target', 10, 2)],
        ];
        $lines = [10 => self::row('debit', '100.00'), 11 => self::row('credit', '100.00'), 12 => self::row('debit', '100.00'),
            13 => self::row('debit', '100.00'), 21 => self::row('credit', '100.00'), 22 => self::row('debit', '100.00')];
        self::assertSame([10, 11, 12, 21], self::ids(NonprofitTaxSourceRepository::neutralJointLineIds($projections, $lines, [])));
        // Pool jen jedné dávky by nulový nebyl: bez nového provedení zůstávají všechny jeho řádky v podkladu.
        unset($projections[2]);
        self::assertSame([], NonprofitTaxSourceRepository::neutralJointLineIds($projections, $lines, []));
    }

    public function testOnlyLinesOfThePeriodFormThePool(): void
    {
        // Zdroj loni (mimo řádky období): letošní kompenzace sama nulový součet nemá.
        $projections = [1 => [10 => self::line('source', 10), 11 => self::line('compensation', 10)]];
        self::assertSame([], NonprofitTaxSourceRepository::neutralJointLineIds($projections, [11 => self::row('credit', '100.00')], []));
        self::assertSame([10, 11], self::ids(NonprofitTaxSourceRepository::neutralJointLineIds($projections,
            [10 => self::row('debit', '100.00'), 11 => self::row('credit', '100.00')], [])));
    }

    public function testSignedAmountsAndSidesNet(): void
    {
        // Červené storno (záporná částka na stejné straně) se sčítá se znaménkem.
        $projections = [1 => [10 => self::line('source', 10), 11 => self::line('compensation', 10)]];
        self::assertSame([10, 11], self::ids(NonprofitTaxSourceRepository::neutralJointLineIds($projections,
            [10 => self::row('debit', '100.00'), 11 => self::row('debit', '-100.00')], [])));
        self::assertSame([], NonprofitTaxSourceRepository::neutralJointLineIds($projections,
            [10 => self::row('debit', '100.00'), 11 => self::row('credit', '99.99')], []));
    }

    /**
     * Dávka zrušená v témže období (cancelledJointBatchIds): všechny řádky alokačního zápisu i jejich zrcadla jsou řádky
     * období se shodnou buňkou. Pak jsou neutrální všechny její řádky kromě zdroje a pool zdroje ji nezapočítá.
     */
    public function testBatchCancelledWithinThePeriodIsNeutral(): void
    {
        [$projections, $lines, $cells] = self::cancelledBatch();
        $cancelled = NonprofitTaxSourceRepository::cancelledJointBatchIds($projections, $lines, $cells, J6SourceRules::LATEST);
        self::assertSame([1 => true], $cancelled);
        // Zdroj 10 bez dalšího provedení: pool bez zrušené dávky nulový není, zdroj zůstává běžným řádkem.
        self::assertSame([11, 12, 13, 14], self::ids(NonprofitTaxSourceRepository::neutralJointLineIds($projections, $lines, $cancelled)));
        self::assertSame([], NonprofitTaxSourceRepository::cancelledJointBatchIds($projections, $lines, $cells, J6SourceRules::FUND_GIFTS),
            'Dřívější pravidla zrušenou dávku nevyřazují.');
    }

    public function testCancellationOutsideThePeriodIsNotNeutral(): void
    {
        [$projections, $lines, $cells] = self::cancelledBatch();
        unset($lines[12], $lines[14]);
        self::assertSame([], NonprofitTaxSourceRepository::cancelledJointBatchIds($projections, $lines, $cells, J6SourceRules::LATEST));
        [$projections, $lines, $cells] = self::cancelledBatch();
        unset($lines[13]);
        self::assertSame([], NonprofitTaxSourceRepository::cancelledJointBatchIds($projections, $lines, $cells, J6SourceRules::LATEST),
            'Řádek alokace mimo období (jen zrcadlo v období).');
    }

    public function testPairInAnotherCellIsNotNeutral(): void
    {
        [$projections, $lines, $cells] = self::cancelledBatch();
        $cells[14]['axes']['activity']['value_id'] = 6;
        self::assertSame([], NonprofitTaxSourceRepository::cancelledJointBatchIds($projections, $lines, $cells, J6SourceRules::LATEST));
    }

    /** Rozpad členění (kompenzace zdroje s rozpadem) se porovnává obsahem: shodný se vyrovná, jiný ne. */
    public function testSplitsAreComparedByContent(): void
    {
        [$projections, $lines, $cells] = self::cancelledBatch();
        $split = static fn (string $share): array => [['dimension_type_id' => 1, 'dimension_value_id' => 5, 'share' => $share],
            ['dimension_type_id' => 1, 'dimension_value_id' => 6, 'share' => bcsub('1', $share, 10)]];
        foreach ([11, 12] as $id) { unset($cells[$id]['axes']['activity']); $cells[$id]['splits'] = $split('0.6000000000'); }
        self::assertSame([1 => true], NonprofitTaxSourceRepository::cancelledJointBatchIds($projections, $lines, $cells, J6SourceRules::LATEST));
        $cells[12]['splits'] = $split('0.5000000000');
        self::assertSame([], NonprofitTaxSourceRepository::cancelledJointBatchIds($projections, $lines, $cells, J6SourceRules::LATEST));
    }

    /** @return array{0:array,1:array,2:array} dávka 1 se zdrojem 10: kompenzace 11 a cíl 13, zrušení 12 a 14 */
    private static function cancelledBatch(): array
    {
        $projections = [1 => [10 => self::line('source', 10, 1, 'cancelled'), 11 => self::line('compensation', 10, 1, 'cancelled'),
            13 => self::line('target', 10, 1, 'cancelled'), 12 => self::line('cancellation_compensation', 10, 1, 'cancelled', 11),
            14 => self::line('cancellation_target', 10, 1, 'cancelled', 13)]];
        $lines = [10 => self::row('debit', '100.00'), 11 => self::row('credit', '100.00'), 12 => self::row('debit', '100.00'),
            13 => self::row('debit', '100.00'), 14 => self::row('credit', '100.00')];
        $cell = ['axes' => ['activity' => ['type_id' => 1, 'value_id' => 5], 'activity_kind' => ['type_id' => 2, 'value_id' => 7],
            'tax_regime' => ['type_id' => 3, 'value_id' => 8]]];
        return [$projections, $lines, [11 => $cell, 12 => $cell, 13 => $cell, 14 => $cell]];
    }

    private static function line(string $role, int $source, int $batch = 1, string $status = 'applied', ?int $mirrors = null): array
    {
        return ['role' => $role, 'source_line_id' => $source, 'batch_id' => $batch, 'status' => $status, 'mirrors_line_id' => $mirrors];
    }

    private static function row(string $side, string $amount): array
    {
        return ['side' => $side, 'signed_amount' => $amount];
    }

    private static function ids(array $neutral): array
    {
        $ids = array_keys($neutral);
        sort($ids);
        return $ids;
    }
}
