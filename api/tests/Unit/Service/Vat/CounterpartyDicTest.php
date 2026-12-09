<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Vat;

use MyInvoice\Service\Vat\CounterpartyDic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CounterpartyDicTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string, ?string}> */
    public static function issues(): iterable
    {
        yield 'české DIČ' => ['CZ68400001', null, null];
        yield 'české DIČ s mezerami' => ['cz 684 00 001', 'DE', null];
        yield 'rodné číslo' => ['CZ8001011234', null, null];
        yield 'cizí prefix' => ['DE999999999', 'DE', CounterpartyDic::FOREIGN_PREFIX];
        yield 'cizí prefix u české karty' => ['SK2020202020', 'CZ', CounterpartyDic::FOREIGN_PREFIX];
        yield 'krátké české' => ['CZ1234', 'CZ', CounterpartyDic::INVALID_FORMAT];
        yield 'číslice u cizí karty' => ['999999999', 'DE', CounterpartyDic::FOREIGN_COUNTRY];
        yield 'číslice u české karty' => ['68400001', 'CZ', null];
        yield 'bez DIČ' => [null, 'CZ', null];
    }

    #[DataProvider('issues')]
    public function testIssue(?string $dic, ?string $country, ?string $expected): void
    {
        self::assertSame($expected, CounterpartyDic::issue($dic, $country));
    }

    public function testKhDicNeverCarriesForeignDigits(): void
    {
        self::assertSame('', CounterpartyDic::khDic('DE171884444'));
        self::assertSame('68400001', CounterpartyDic::khDic('CZ 684 00 001'));
        self::assertSame('', CounterpartyDic::khDic(null));
    }

    public function testSameIgnoresCzechPrefixAndSpacing(): void
    {
        self::assertTrue(CounterpartyDic::same('CZ68400001', '684 00 001'));
        self::assertFalse(CounterpartyDic::same('DE684000010', 'CZ68400001'));
        self::assertTrue(CounterpartyDic::same(null, ''));
    }
}
