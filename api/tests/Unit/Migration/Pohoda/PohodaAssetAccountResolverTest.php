<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Migration\Pohoda;

use MyInvoice\Service\Migration\Pohoda\PohodaAssetAccountResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PohodaAssetAccountResolverTest extends TestCase
{
    #[DataProvider('accounts')]
    public function testResolvesAccount(array $opening, float $price, ?string $accumulated, ?string $expected): void
    {
        self::assertSame($expected, PohodaAssetAccountResolver::resolve($opening, $price, $accumulated));
    }

    public static function accounts(): iterable
    {
        yield 'přesná shoda má přednost před zaokrouhlenou' => [['021000' => 500.0, '022000' => 500.95], 500.0, '082000', '021000'];
        yield 'vstupní cena zaokrouhlená na koruny' => [['032000' => 1000.83], 1000.0, null, '032000'];
        yield 'shodu částek rozliší analytika' => [['022001' => 500.0, '022004' => 500.0], 500.0, '082004', '022004'];
        yield 'shoda částky i analytiky zůstává nejednoznačná' => [['021000' => 500.0, '022000' => 500.0], 500.0, '081000', null];
        yield 'účet více budov odvozený z oprávek' => [['021000' => 1500.0, '022000' => 2400.0], 750.0, '081000', '021000'];
        yield 'účet více strojů se stejnou analytikou' => [['022007' => 2500.0, '022000' => 5000.0], 750.0, '082007', '022007'];
        yield 'nehmotný majetek' => [['013003' => 1500.0], 500.0, '073003', '013003'];
        yield 'odvozený účet pokryje cenu s tolerancí 1 Kč' => [['021000' => 749.0], 750.0, '081000', '021000'];
        yield 'odvozený účet nemá dostatečný počáteční stav' => [['021000' => 748.99], 750.0, '081000', null];
        yield 'jiná analytika nestačí' => [['022000' => 2500.0], 750.0, '082007', null];
        yield 'bez účtu oprávek' => [['021000' => 2500.0], 750.0, null, null];
    }

    /**
     * @param array<string,float> $opening
     * @param list<array{number:string,kind:?string,price:float,account:?string}> $cards
     * @param array<string,string> $expected
     */
    #[DataProvider('remainders')]
    public function testResolvesAccountFromRemainingOpening(array $opening, array $cards, array $expected): void
    {
        self::assertSame($expected, PohodaAssetAccountResolver::resolveByRemainder($opening, $cards));
    }

    public static function remainders(): iterable
    {
        $card = static fn (string $number, float $price, ?string $account, ?string $kind = 'tangible'): array => ['number' => $number, 'kind' => $kind, 'price' => $price, 'account' => $account];
        yield 'plně odepsaná karta dostane účet, na kterém zbyl její počáteční stav' => [
            ['022000' => 2197514.67],
            [$card('A1', 65875.0, '022000'), $card('A2', 100000.0, '022000'), $card('A3', 522039.67, '022000'), $card('A4', 1509600.0, null)],
            ['A4' => '022000'],
        ];
        yield 'dvě neurčené karty pokryjí zbytek společně' => [
            ['022001' => 300.0, '013000' => 50.0],
            [$card('A1', 100.0, '022001'), $card('A2', 120.0, null), $card('A3', 80.0, null), $card('N1', 50.0, '013000', 'intangible')],
            ['A2' => '022001', 'A3' => '022001'],
        ];
        yield 'nehmotná karta jen na nehmotný účet' => [
            ['013000' => 500.0, '022000' => 700.0],
            [$card('A1', 700.0, '022000'), $card('N1', 500.0, null, 'intangible')],
            ['N1' => '013000'],
        ];
        yield 'zaokrouhlení vstupní ceny do 1 Kč' => [
            ['022000' => 1000.4],
            [$card('A1', 400.0, '022000'), $card('A2', 600.0, null)],
            ['A2' => '022000'],
        ];
        yield 'zbytek na dvou účtech je nejednoznačný' => [
            ['022000' => 1000.0, '022001' => 600.0],
            [$card('A1', 400.0, '022000'), $card('A2', 600.0, null)],
            [],
        ];
        yield 'součet neurčených karet zbytek nepokryje' => [
            ['022000' => 1000.0],
            [$card('A1', 400.0, '022000'), $card('A2', 500.0, null)],
            [],
        ];
        yield 'karty přečerpaly počáteční stav' => [
            ['022000' => 1000.0, '021000' => 200.0],
            [$card('A1', 1200.0, '022000'), $card('A2', 200.0, null)],
            [],
        ];
        yield 'karta neznámého typu brání odvození' => [
            ['022000' => 1000.0],
            [$card('A1', 400.0, '022000'), $card('A2', 600.0, null), $card('X1', 10.0, null, null)],
            [],
        ];
        yield 'všechny karty určené' => [['022000' => 1000.0], [$card('A1', 1000.0, '022000')], []];
    }

    #[DataProvider('analytics')]
    public function testResolvesAnalyticAccount(string $synthetic, array $opening, array $journalAccounts, ?string $expected): void
    {
        self::assertSame($expected, PohodaAssetAccountResolver::resolveAnalytic($synthetic, $opening, $journalAccounts));
    }

    public static function analytics(): iterable
    {
        yield 'jednoznačné oprávky z počátečních stavů' => ['082', ['082.007' => 1200.0, '082.008' => 0.0, '081.001' => 100.0], [], '082.007'];
        yield 'několik analytik oprávek se zůstatkem' => ['081', ['081.001' => 100.0, '081.002' => 200.0], [], null];
        yield 'syntetika i analytika mají počáteční zůstatek' => ['081', ['081' => 100.0, '081.001' => 200.0], [], null];
        yield 'oprávky s počátečním zůstatkem na MD' => ['081', ['081.001' => -200.0], [], null];
        yield 'zápisy přiřazené ke kartě mají přednost' => ['081', ['081.001' => 100.0, '081.002' => 200.0], ['081.002', '081.002'], '081.002'];
        yield 'rozpor mezi analytikami v zápisech karty' => ['081', ['081.001' => 100.0], ['081.001', '081.002'], null];
        yield 'zápis odpisů na syntetice brání změně' => ['089', ['089.001' => 100.0], ['089'], null];
        yield 'chybějící účet v nativním zápisu brání změně' => ['082', ['082.001' => 100.0], [''], null];
        yield 'majetek zařazený na analytice' => ['022', [], ['022.007'], '022.007'];
        yield 'zařazení na syntetice brání změně' => ['022', ['022.007' => 3000.0], ['022'], null];
    }
}
