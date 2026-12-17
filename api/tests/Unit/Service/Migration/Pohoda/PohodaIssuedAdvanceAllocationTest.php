<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Migration\Pohoda;

use MyInvoice\Service\Migration\Pohoda\PohodaIssuedAdvanceDeductions as D;
use PHPUnit\Framework\TestCase;

/** Pravidlo čerpání přijatých záloh převzatých z POHODY bez databáze ({@see D::allocate()}, {@see D::textRefs()}). */
final class PohodaIssuedAdvanceAllocationTest extends TestCase
{
    public function testTextRefsMatchWholeNumbersOnDeductionLinesInOrder(): void
    {
        $index = ['25V110016' => 1, '25V110017' => 2, '26ZD0005' => 3, '5V11001' => 9];
        $items = [
            ['text' => 'Montáž 25V110017 ks', 'amount' => 1000.0],
            ['text' => 'Odpočet zálohy 25V110017', 'amount' => -500.0],
            ['text' => 'Odpočet zálohy 25V110016, daňový doklad 26ZD0005', 'amount' => -500.0],
            ['text' => 'Text 25V110016–22', 'amount' => -1.0],
        ];
        self::assertSame([2, 1, 3], D::textRefs($items, $index),
            'Kladný řádek bez slova záloha se nebere; číslo musí být celé; pořadí podle položek bez opakování.');
        self::assertSame([], D::textRefs([['text' => 'Odpočet zálohy 25V1100161', 'amount' => -1.0]], $index));
        self::assertSame([1], D::textRefs([['text' => 'záloha č. 25v110016 (zaplaceno)', 'amount' => 0.0]], $index), 'Velikost písmen nerozhoduje.');
    }

    public function testExplicitReferencesBeatDateOrderAndLateAdvancesAreNeverDrawn(): void
    {
        $advances = [
            1 => ['client' => 7, 'date' => '2026-01-10', 'left' => 1000.0, 'number' => '25V1'],
            2 => ['client' => 7, 'date' => '2026-02-10', 'left' => 1000.0, 'number' => '25V2'],
            3 => ['client' => 7, 'date' => '2026-03-01', 'left' => 1000.0, 'number' => '26V3'],
            4 => ['client' => 7, 'date' => '2026-10-01', 'left' => 1000.0, 'number' => '26V4'],
            5 => ['client' => 8, 'date' => '2026-01-01', 'left' => 1000.0, 'number' => '26V5'],
        ];
        $finals = [
            ['id' => 10, 'client' => 7, 'entry_date' => '2026-03-15', 'tax_date' => '2026-03-15', 'issue_date' => '2026-03-15', 'need' => 1000.0],
            ['id' => 11, 'client' => 7, 'entry_date' => '2026-05-29', 'tax_date' => '2026-05-29', 'issue_date' => '2026-05-29', 'need' => 2000.0, 'refs' => [1, 2]],
            ['id' => 12, 'client' => 7, 'entry_date' => '2026-06-30', 'tax_date' => '2026-06-30', 'issue_date' => '2026-06-30', 'need' => 1000.0],
            ['id' => 13, 'client' => 7, 'entry_date' => '2026-06-30', 'tax_date' => '2026-06-30', 'issue_date' => '2026-06-30', 'need' => 300.0, 'refs' => [4]],
        ];
        $r = D::allocate($advances, $finals);
        self::assertSame([10 => [3 => 1000.0], 11 => [1 => 1000.0, 2 => 1000.0]], $r['deductions']);
        self::assertSame([10 => [3 => D::METHOD_DATE], 11 => [1 => D::METHOD_TEXT, 2 => D::METHOD_TEXT]], $r['methods'], 'Způsob přiřazení se vrací po dvojicích.');
        self::assertSame([12 => ['amount' => 1000.0, 'reason' => D::UNMATCHED_DATE], 13 => ['amount' => 300.0, 'reason' => D::UNMATCHED_TEXT]], $r['unmatched'],
            'Záloha vystavená po faktuře se nečerpá ani podle textu; faktura s odkazem se podle data nedoplňuje; záloha jiného odběratele nikdy.');
    }

    public function testPairingSymbolDrawsOnlyItsLineAndStopsDateFallback(): void
    {
        $advances = [
            1 => ['client' => 7, 'date' => '2026-01-10', 'left' => 400.0, 'number' => 'ZV-2026-11'],
            2 => ['client' => 7, 'date' => '2026-01-11', 'left' => 400.0, 'number' => 'ZV-2026-12'],
        ];
        $finals = [['id' => 10, 'client' => 7, 'entry_date' => '2026-03-15', 'tax_date' => '2026-03-15', 'issue_date' => '2026-03-15',
            'need' => 600.0, 'symbols' => [['symbol' => '202612', 'amount' => 300.0]]]];
        $r = D::allocate($advances, $finals);
        self::assertSame([10 => [2 => 300.0]], $r['deductions']);
        self::assertSame([10 => ['amount' => 300.0, 'reason' => D::UNMATCHED_SYMBOL]], $r['unmatched']);
    }
}
