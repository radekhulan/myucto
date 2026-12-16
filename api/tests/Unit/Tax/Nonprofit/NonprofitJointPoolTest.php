<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Repository\NonprofitTaxSourceRepository;
use PHPUnit\Framework\TestCase;

/**
 * Pool neutrálních řádků společné alokace (NonprofitTaxSourceRepository::neutralJointLineIds), sdílený starší
 * i stránkovanou čtečkou podkladů J6: zdroj a kompenzace všech dávek se stejným zdrojem, jen řádky období.
 */
final class NonprofitJointPoolTest extends TestCase
{
    public function testPoolSpansBatchesOfTheSameSource(): void
    {
        // Dávka 1 zrušená (kompenzace 11 a její zrušení 12), dávka 2 znovu provedená (kompenzace 21); cíle 13 a 22 do poolu nepatří.
        $projections = [
            1 => [10 => self::line('source', 10), 11 => self::line('compensation', 10), 12 => self::line('cancellation_compensation', 10), 13 => self::line('target', 10)],
            2 => [10 => self::line('source', 10), 21 => self::line('compensation', 10), 22 => self::line('target', 10)],
        ];
        $lines = [10 => self::row('debit', '100.00'), 11 => self::row('credit', '100.00'), 12 => self::row('debit', '100.00'),
            13 => self::row('debit', '100.00'), 21 => self::row('credit', '100.00'), 22 => self::row('debit', '100.00')];
        self::assertSame([10, 11, 12, 21], self::ids(NonprofitTaxSourceRepository::neutralJointLineIds($projections, $lines)));
        // Pool jen jedné dávky by nulový nebyl: bez nového provedení zůstávají všechny jeho řádky v podkladu.
        unset($projections[2]);
        self::assertSame([], NonprofitTaxSourceRepository::neutralJointLineIds($projections, $lines));
    }

    public function testOnlyLinesOfThePeriodFormThePool(): void
    {
        // Zdroj loni (mimo řádky období): letošní kompenzace sama nulový součet nemá.
        $projections = [1 => [10 => self::line('source', 10), 11 => self::line('compensation', 10)]];
        self::assertSame([], NonprofitTaxSourceRepository::neutralJointLineIds($projections, [11 => self::row('credit', '100.00')]));
        self::assertSame([10, 11], self::ids(NonprofitTaxSourceRepository::neutralJointLineIds($projections,
            [10 => self::row('debit', '100.00'), 11 => self::row('credit', '100.00')])));
    }

    public function testSignedAmountsAndSidesNet(): void
    {
        // Červené storno (záporná částka na stejné straně) se sčítá se znaménkem.
        $projections = [1 => [10 => self::line('source', 10), 11 => self::line('compensation', 10)]];
        self::assertSame([10, 11], self::ids(NonprofitTaxSourceRepository::neutralJointLineIds($projections,
            [10 => self::row('debit', '100.00'), 11 => self::row('debit', '-100.00')])));
        self::assertSame([], NonprofitTaxSourceRepository::neutralJointLineIds($projections,
            [10 => self::row('debit', '100.00'), 11 => self::row('credit', '99.99')]));
    }

    private static function line(string $role, int $source): array
    {
        return ['role' => $role, 'source_line_id' => $source];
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
