<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Migration\Pohoda;

use MyInvoice\Service\Migration\Pohoda\PohodaCreditNoteParents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PohodaCreditNoteParentsTest extends TestCase
{
    /** @return iterable<string,array{string,?string}> */
    public static function texts(): iterable
    {
        yield 'opravný doklad, číslo dodavatele' => ["Opravný daňový doklad k daňovému dokladu č. 1554208947\nDůvod opravy:", '1554208947'];
        yield 'bez mezery za č.' => ["Opravný daňový doklad k daňovému dokladu č.1260165418\nDůvod opravy:", '1260165418'];
        yield 'číslo POHODY' => ['Opravný daňový doklad k daňovému dokladu č. 25FP0940 | Důvod opravy: vrácení zboží', '25FP0940'];
        yield 'storno daňový doklad' => ['Storno daňový doklad k daňovému dokladu č. 1055 Důvod storna: Oprava základu daně', '1055'];
        yield 'storno přijaté faktury' => ['*** Storno přijaté faktury č. 26FP0386 ***', '26FP0386'];
        yield 'storno vydané faktury s pomlčkou' => ['*** Storno vydané faktury č. 2026-0059 ***', '2026-0059'];
        yield 'prázdné číslo' => ["Opravný daňový doklad k daňovému dokladu č. \nDůvod opravy:", null];
        yield 'text místo čísla' => ['Opravný daňový doklad k daňovému dokladu č. k více dokladům', null];
        yield 'ostatní pohledávka' => ['*** Storno ostatní pohledávky č. 260900021 ***', null];
        yield 'běžný text' => ['Nákup materiálu', null];
    }

    #[DataProvider('texts')]
    public function testNumberFromText(string $text, ?string $expected): void
    {
        self::assertSame($expected, PohodaCreditNoteParents::numberFromText($text));
    }
}
