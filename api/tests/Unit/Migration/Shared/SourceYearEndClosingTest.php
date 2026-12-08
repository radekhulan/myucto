<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Migration\Shared;

use MyInvoice\Service\Migration\MoneyS3\Ms3Journal;
use MyInvoice\Service\Migration\Pohoda\PohodaJournal;
use MyInvoice\Service\Migration\Premier\PremierJournal;
use MyInvoice\Service\Migration\Shared\SourceYearEndClosing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Uzávěrka původního systému se pozná i podle účtů 702/710, nejen podle agendy nebo zdroje.
 * Uzávěrka zaúčtovaná interním dokladem (nebo agendou, kterou převod nezná) se jinak
 * převedla jako ruční zápis, vynulovala výsledovku a VH pro DPPO vyšel 0.
 */
final class SourceYearEndClosingTest extends TestCase
{
    /** @return iterable<string,array{0:list<string>,1:bool}> */
    public static function accounts(): iterable
    {
        yield 'převod nákladů na 710' => [['710000', '518000'], true];
        yield 'konečný účet rozvažný s tečkou' => [['221.001', '702.000'], true];
        yield 'krátký kód' => [['702', '411'], true];
        yield 'počáteční účet rozvažný' => [['701000', '411000'], false];
        yield 'běžný zápis' => [['518000', '321001'], false];
        yield 'jiný účet třídy 7' => [['221000', '711000'], false];
    }

    /** @param list<string> $codes */
    #[DataProvider('accounts')]
    public function testTouchesClosingAccounts(array $codes, bool $expected): void
    {
        self::assertSame($expected, SourceYearEndClosing::touches(...$codes));
    }

    /** @return array<string,mixed> */
    private static function pohoda(string $source, string $md, string $d): array
    {
        return ['source' => $source, 'number' => ['numberRequested' => 'ZAV0001'], 'date' => '2026-12-31',
            'homeCurrency' => ['priceSum' => '1000'], 'accounting' => ['credit' => $md, 'debit' => $d]];
    }

    public function testPohodaClosingByInternalDocumentOrUnknownAgendaIsYearEndClosing(): void
    {
        self::assertTrue(PohodaJournal::isYearEndClosing(self::pohoda(PohodaJournal::INTERNAL, '710000', '518000')));
        self::assertTrue(PohodaJournal::isYearEndClosing(self::pohoda(PohodaJournal::INTERNAL, '602000', '710000')));
        self::assertTrue(PohodaJournal::isYearEndClosing(self::pohoda(PohodaJournal::UNKNOWN_AGENDA_PREFIX . '64', '702000', '221001')));
        self::assertTrue(PohodaJournal::isYearEndClosing(self::pohoda('Konečné stavy účtů', '702000', '221001')));
        self::assertNull(PohodaJournal::laterYear(self::pohoda(PohodaJournal::INTERNAL, '710000', '518000'), 2025));

        self::assertFalse(PohodaJournal::isYearEndClosing(self::pohoda(PohodaJournal::OPENING, '221001', '701000')));
        self::assertFalse(PohodaJournal::isYearEndClosing(self::pohoda(PohodaJournal::INTERNAL, '518000', '321001')));
    }

    public function testMoneyClosingOutsideXzSourceIsYearEndClosing(): void
    {
        self::assertTrue(Ms3Journal::isYearEndClosing(['Zdroj' => 'XZ', 'UcMD' => '221001', 'UcD' => '311000']));
        self::assertTrue(Ms3Journal::isYearEndClosing(['Zdroj' => 'ID', 'UcMD' => '710', 'UcD' => '518100']));
        self::assertTrue(Ms3Journal::isYearEndClosing(['Zdroj' => 'ID', 'UcMD' => '702', 'UcD' => '221001']));

        self::assertFalse(Ms3Journal::isYearEndClosing(['Zdroj' => 'XP', 'UcMD' => '221001', 'UcD' => '701']));
        self::assertFalse(Ms3Journal::isYearEndClosing(['Zdroj' => 'ID', 'UcMD' => '518100', 'UcD' => '321000']));
    }

    public function testPremierClosingRowsUseTheSharedRule(): void
    {
        $row = static fn (int $inter, string $date, string $md, string $dal): array => [
            'INTER' => $inter, 'DATUM' => $date, 'DOKLAD' => 'ID', 'CISLO' => (string) $inter, 'CASTKA' => 1000, 'MD' => $md, 'DAL' => $dal,
        ];
        $journal = PremierJournal::fromRows([
            $row(1, '2024-03-01', '518100', '221001'),
            $row(2, '2024-12-31', '710000', '518100'),
            $row(3, '2024-12-31', '702000', '221001'),
            $row(4, '2024-01-01', '221001', '701000'),
        ]);
        self::assertSame(2, $journal->closingRowCount(2024));
    }
}
