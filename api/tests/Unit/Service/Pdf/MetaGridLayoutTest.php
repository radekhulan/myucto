<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Pdf;

use MyInvoice\Service\Pdf\MetaGridLayout;
use PHPUnit\Framework\TestCase;

final class MetaGridLayoutTest extends TestCase
{
    /** @param list<string> $labels @return list<array{label:string,value:string}> */
    private static function items(array $labels): array
    {
        return array_map(static fn (string $l): array => ['label' => $l, 'value' => 'v-' . $l], $labels);
    }

    /** @return list<array{0:?string,1:?string}> */
    private static function labels(array $left, array $right): array
    {
        return array_map(
            static fn (array $row): array => [$row[0]['label'] ?? null, $row[1]['label'] ?? null],
            MetaGridLayout::rows(self::items($left), self::items($right)),
        );
    }

    public function testLongerLeftColumnOverflowsToEndOfRightColumn(): void
    {
        self::assertSame(
            [['Vystaveno', 'VS'], ['DUZP', 'KS'], ['Splatnost', 'Měna'], ['Úhrada', 'Objednávka']],
            self::labels(['Vystaveno', 'DUZP', 'Splatnost', 'Úhrada', 'Objednávka'], ['VS', 'KS', 'Měna']),
        );
    }

    public function testOddTotalLeavesOnlyLastRightCellEmpty(): void
    {
        self::assertSame(
            [['A', 'F'], ['B', 'G'], ['C', 'E'], ['D', null]],
            self::labels(['A', 'B', 'C', 'D', 'E'], ['F', 'G']),
        );
    }

    public function testLongerRightColumnOverflowsToEndOfLeftColumn(): void
    {
        self::assertSame(
            [['A', 'X'], ['B', 'Y'], ['E', 'Z']],
            self::labels(['A', 'B'], ['X', 'Y', 'Z', 'E']),
        );
    }

    public function testBalancedColumnsStayUntouched(): void
    {
        self::assertSame([['A', 'X'], ['B', 'Y']], self::labels(['A', 'B'], ['X', 'Y']));
    }

    public function testEmptyItemsAreDroppedAndDoNotCount(): void
    {
        $left = [
            ['label' => 'A', 'value' => '1'],
            ['label' => 'B', 'value' => ''],
            null,
            ['label' => 'C', 'value' => null],
            ['label' => 'D', 'value' => '4', 'mono' => true],
        ];
        $right = [['label' => 'X', 'value' => '9']];
        $rows = MetaGridLayout::rows($left, $right);
        self::assertCount(2, $rows);
        self::assertSame('A', $rows[0][0]['label']);
        self::assertSame('X', $rows[0][1]['label']);
        self::assertSame('D', $rows[1][0]['label']);
        self::assertTrue($rows[1][0]['mono']);
        self::assertNull($rows[1][1]);
    }

    public function testNoItemsNoRows(): void
    {
        self::assertSame([], MetaGridLayout::rows([], [null]));
    }

    public function testOddHoleAlwaysEndsInLastRightCell(): void
    {
        self::assertSame([['Z', 'X'], ['Y', null]], self::labels([], ['X', 'Y', 'Z']));
    }
}
