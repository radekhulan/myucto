<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Migration\Pohoda;

use MyInvoice\Service\Migration\Pohoda\PohodaVat;
use MyInvoice\Service\Migration\Shared\VatReturnLineClassifier as Lines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Členění POHODY s řádkem plnění a ř. 51 („nezapočítat do koeficientu"), typicky standardní
 * `UKSregEU` (ř. 21, 51): převod ho zařadí kódem řádku plnění, ř. 51 nevyplní.
 */
final class PohodaVatOutsideCoefficientTest extends TestCase
{
    /** @param list<int> $lines */
    #[DataProvider('classes')]
    public function testSaleWithOutsideCoefficientLine(array $lines, ?string $code, ?int $line): void
    {
        $vat = self::vat(['X' => $lines]);
        self::assertSame($code === null ? null : ['in_return' => true, 'code' => $code], $vat->sale('X', 0.0));
        self::assertSame($line, $vat->outsideCoefficientLine('X'));
    }

    public static function classes(): iterable
    {
        yield 'služba do EU mimo koeficient (UKSregEU)' => [[21, 51], '22', 21];
        yield 'dodání zboží do EU mimo koeficient' => [[20, 51], '20', 20];
        yield 'vývoz mimo koeficient' => [[22, 51], '26', 22];
        yield 'plnění s místem mimo tuzemsko mimo koeficient' => [[26, 51], Lines::OTHER_FOREIGN_SALE_CODE, 26];
        yield 'osvobozené mimo koeficient má vlastní kód' => [[50, 51], Lines::EXEMPT_OUTSIDE_COEFFICIENT_CODE, null];
        yield 'služba do EU bez ř. 51 beze změny' => [[21], '22', null];
        yield 'dva řádky plnění s ř. 51 převod nezařadí' => [[20, 21, 51], null, null];
        yield 'neznámý řádek s ř. 51 převod nezařadí' => [[42, 51], null, null];
    }

    public function testAssetSaleOutsideCoefficientIsUnchanged(): void
    {
        $vat = self::vat(['UDmaj' => [1, 2, 51]]);
        self::assertSame(['in_return' => true, 'code' => '1m'], $vat->sale('UDmaj', 21.0));
        self::assertNull($vat->outsideCoefficientLine('UDmaj'));
        self::assertNull($vat->outsideCoefficientLine('neznámé'));
    }

    /** @param array<string,list<int>> $classes */
    private static function vat(array $classes): PohodaVat
    {
        $rows = [];
        foreach ($classes as $code => $lines) {
            $rows[$code] = ['lines' => $lines, 'name' => 'N ' . $code, 'section' => ''];
        }
        $make = \Closure::bind(static fn (array $c): PohodaVat => new PohodaVat($c), null, PohodaVat::class);
        return $make($rows);
    }
}
