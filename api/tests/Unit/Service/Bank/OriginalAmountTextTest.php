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
                self::assertMatchesRegularExpression('/' . str_replace('[[:space:]]', '\s', OriginalAmountText::SQL_PREFILTER) . '/u', $text, $name);
            }
        }
    }
}
