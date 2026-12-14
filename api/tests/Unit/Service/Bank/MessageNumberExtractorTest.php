<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank;

use MyInvoice\Service\Bank\MessageNumberExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageNumberExtractorTest extends TestCase
{
    /** @return iterable<string,array{string,?string,string}> */
    public static function messages(): iterable
    {
        yield 'datum kurzu před číslem faktury' => ['Kurz ze dne 03.11.2026 SEPA FV 202610617', null, '202610617'];
        yield 'datum bez roku' => ['Kurz ze dne 3. 11. faktura 202610617', null, '202610617'];
        yield 'datum ISO a čas' => ['2026-11-03 12:30 platba 4455', null, '4455'];
        yield 'částka s desetinnou čárkou' => ['Platba 1 234,50 EUR za 2610003', null, '2610003'];
        yield 'částka s desetinnou tečkou' => ['EUR 99.90 inv 2610004', null, '2610004'];
        yield 'jednociferné číslo nestačí' => ['splátka 7', null, ''];
        yield 'maska s prefixem' => ['ref 12 a 2610001 faktura 202610617', '2026?????', '202610617'];
        yield 'maska na délku' => ['ref 12 faktura 202610617', '?????????', '202610617'];
        yield 'maska s hvězdičkou' => ['obj. 55 fa 26100099', '2610*', '26100099'];
        yield 'rok z data masku nesplní' => ['Kurz ze dne 03.11.2026', '2026*', ''];
        yield 'číslo účtu se nebere' => ['CZ6508000000192000145399 fa 2610003', null, '2610003'];
    }

    #[DataProvider('messages')]
    public function testExtract(string $message, ?string $mask, string $expected): void
    {
        self::assertSame($expected, MessageNumberExtractor::extract($message, $mask));
    }

    public function testMaskValidation(): void
    {
        self::assertTrue(MessageNumberExtractor::isValidMask('2026?????'));
        self::assertTrue(MessageNumberExtractor::isValidMask('*'));
        self::assertFalse(MessageNumberExtractor::isValidMask('2026'));
        self::assertFalse(MessageNumberExtractor::isValidMask('FA2026??'));
        self::assertFalse(MessageNumberExtractor::isValidMask(str_repeat('?', 21)));
    }
}
