<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank;

use MyInvoice\Service\Bank\OriginalAmountText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OriginalAmountTextTest extends TestCase
{
    /** @return iterable<string, array{string, float, ?array{original_amount: float, original_currency: string}}> */
    public static function cases(): iterable
    {
        yield 'ČS karta USD' => [
            'XXXXXXXXXXXX1234 d.tran.22.11.2026 US  EXAMPLE.COM     EXAMPLE        USD         5.81 d.přep.22.11.2026 5.81 kurz USD 22.896',
            -133.03, ['original_amount' => -5.81, 'original_currency' => 'USD'],
        ];
        yield 'ČS vratka EUR' => [
            'XXXXXXXXXXXX1234 d.tran.02.12.2026 DE  BERLIN          SHOP           EUR       147.89 d.přep.02.12.2026 147.89 kurz EUR 25.091',
            3710.71, ['original_amount' => 147.89, 'original_currency' => 'EUR'],
        ];
        yield 'ČS karta v Kč' => [
            'XXXXXXXXXXXX1234 d.tran.10.11.2026 CZ  BRNO            OBCHOD         CZK      1706.40 d.zúč. 13.11.2026 částka v Kč:        1706.40',
            -1706.40, null,
        ];
        yield 'ČS nesouhlasí opakovaná částka' => [
            'XXXXXXXXXXXX1234 d.tran.22.11.2026 US  EXAMPLE.COM     EXAMPLE        USD         5.81 d.přep.22.11.2026 5.18 kurz USD 22.896',
            -133.03, null,
        ];
        yield 'Fio karta EUR' => [
            'Nákup: OBCHOD, Ulice 1, WIEN, 1010, AUT, dne 25.9.2026, částka 5.50 EUR',
            -137.98, ['original_amount' => -5.50, 'original_currency' => 'EUR'],
        ];
        yield 'Fio karta v měně účtu' => [
            'Nákup: OBCHOD, Ulice 1, BRNO, 60200, CZE, dne 25.9.2026, částka 137.98 CZK',
            -137.98, null,
        ];
        yield 'ČS karta z PDF' => [
            "Platba kartou\nXXXXXXXXXXXX1234 d.tran.26.10.2026\nUSD 100.00 d.přep.26.10.2026\nUS EXAMPLE.COM EXAMPLE\n100.00 kurz USD 22.366",
            -2236.60, ['original_amount' => -100.00, 'original_currency' => 'USD'],
        ];
        yield 'ČSOB karta' => [
            "Transakce platební k\nMísto: EXAMPLE SUB       DUBLIN 4\nČástka: 21.78 EUR 10.10.2026",
            -544.87, ['original_amount' => -21.78, 'original_currency' => 'EUR'],
        ];
        yield 'RB zahraniční platba GPC' => [
            "Dodavatel s.r.o.\n3 150,00 EUR,KURZ: 25,186;1000000005;30.10.2026;25.186;EUR;-3 150,00;0",
            -79335.90, ['original_amount' => -3150.00, 'original_currency' => 'EUR'],
        ];
        yield 'RB zahraniční platba PDF' => [
            "Zahraniční platba\nSK0000000000000000000000\nPříchozí SEPA úhrada\n64EUR/SHA//SK0000000000000000000000",
            1600.00, ['original_amount' => 64.00, 'original_currency' => 'EUR'],
        ];
        yield 'KB karta orig.' => [
            "Opakovaná platba tokenem\nd.tran. 20.08.2026\norig. 120.62 USD\nzúčt. 104,46 EUR\nSAN FRANCISCO USA",
            -2618.71, ['original_amount' => -120.62, 'original_currency' => 'USD'],
        ];
        yield 'KB původní částka s tisíci' => ['původní částka: 1.234,50 EUR', -30000.00, ['original_amount' => -1234.50, 'original_currency' => 'EUR']];
        yield 'KB jen zúčtovací částka' => [
            "TRANSAKCE PLATEBNÍ KARTOU\nNákup na internetu\nzúčt. částka: 44,56 EUR\nkurz: 1,0000",
            -1089.00, null,
        ];
        yield 'poplatek s EUR v textu' => ["Za vedení účtu a výpisy: 290,00\nZ toho: 1 x Příchozí úhrada, SEPA a EUR v EU/EHP\t0,00", -290.00, null];
        yield 'bez původní částky' => ['Nákup: OBCHOD 85', -129.00, null];
    }

    /** @param array{original_amount: float, original_currency: string}|null $expected */
    #[DataProvider('cases')]
    public function testRecognisesOriginalAmount(string $text, float $amount, ?array $expected): void
    {
        $actual = OriginalAmountText::fromDescription($text, 'CZK', $amount);
        if ($expected === null) {
            self::assertNull($actual);
            return;
        }
        self::assertNotNull($actual);
        self::assertSame($expected['original_currency'], $actual['original_currency']);
        self::assertEqualsWithDelta($expected['original_amount'], $actual['original_amount'], 0.001);
    }

    public function testSqlPrefilterSelectsRecognisedFormats(): void
    {
        foreach (self::cases() as $name => [$text, , $expected]) {
            if ($expected !== null) {
                self::assertMatchesRegularExpression('#' . str_replace('[[:space:]]', '\s', OriginalAmountText::SQL_PREFILTER) . '#u', $text, $name);
            }
        }
    }
}
