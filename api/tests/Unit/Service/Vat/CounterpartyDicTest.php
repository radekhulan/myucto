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

    /** @return iterable<string, array{string, bool}> */
    public static function checksums(): iterable
    {
        yield 'IČO platné' => ['CZ25596641', true];
        yield 'IČO chybná kontrolní číslice' => ['CZ25596642', false];
        yield 'IČO zbytek 0 dává číslici 1' => ['25596641', true];
        yield 'právnická osoba nezačíná 9' => ['CZ90000005', false];
        yield 'rodné číslo dělitelné 11' => ['CZ8001011238', true];
        yield 'rodné číslo chybná číslice' => ['CZ8001011234', false];
        yield 'rodné číslo ženy (+50)' => ['CZ8051011232', true];
        yield 'rodné číslo zbytek 10 → číslice 0' => ['CZ7001011040', true];
        yield 'rodné číslo neexistující datum' => ['CZ8013011236', false];
        yield 'devítimístné rodné číslo do 1953' => ['CZ530101123', true];
        yield 'devítimístné rodné číslo po 1953' => ['CZ540101123', false];
        yield 'vlastní číslo správce daně (6…) platné' => ['CZ612345670', true];
        yield 'vlastní číslo správce daně (6…) chybné' => ['CZ612345671', false];
        yield 'cizí DIČ se nekontroluje' => ['DE999999999', true];
        yield 'neplatný tvar řeší issue()' => ['CZ1234', true];
    }

    #[DataProvider('checksums')]
    public function testChecksumValid(string $dic, bool $expected): void
    {
        self::assertSame($expected, CounterpartyDic::checksumValid($dic));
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
