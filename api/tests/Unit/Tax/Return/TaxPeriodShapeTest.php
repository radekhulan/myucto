<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\TaxPeriodShape;
use PHPUnit\Framework\TestCase;

/**
 * `typ_zo` (§ 21a ZDP) a rozpoznání tvaru zdaňovacího období. Do P-1 žila tahle
 * úvaha jako `private` větvení uvnitř TaxReturnService a atypické zkrácené období
 * v ní končilo tichým fallbackem na „A" — přiznání pak o zdaňovacím období tvrdilo
 * nepravdu a nikdo se to nedozvěděl.
 */
final class TaxPeriodShapeTest extends TestCase
{
    public function testCalendarYear(): void
    {
        self::assertSame(TaxPeriodShape::CALENDAR, TaxPeriodShape::classify('2025-01-01', '2025-12-31'));
        self::assertSame('A', TaxPeriodShape::typZo(TaxPeriodShape::CALENDAR));
    }

    /**
     * Období končící 31. 12., které nezačíná 1. 1., má vlastní tvar. Vypadá tak první
     * (zkrácený) rok nově vzniklého poplatníka i přechodné období z hospodářského roku
     * na kalendářní — a to druhé chce jiný typ přiznání. Z dvojice dat se rozlišit nedají,
     * takže `typ_zo` zůstává „A", ale tiše to neprojde.
     */
    public function testShortYearEndingOnNewYearsEveIsShortCalendar(): void
    {
        self::assertSame(TaxPeriodShape::SHORT_CALENDAR, TaxPeriodShape::classify('2025-03-15', '2025-12-31'));
        self::assertSame('A', TaxPeriodShape::typZo(TaxPeriodShape::SHORT_CALENDAR));
    }

    public function testFiscalYear(): void
    {
        self::assertSame(TaxPeriodShape::FISCAL, TaxPeriodShape::classify('2025-04-01', '2026-03-31'));
        self::assertSame('B', TaxPeriodShape::typZo(TaxPeriodShape::FISCAL));
    }

    /**
     * Období delší než dvanáct měsíců je „D" i tehdy, když končí 31. 12. — XSD nese
     * u typ_zo kritickou kontrolu „pokud je hodnota A nebo B, nesmí být ZO delší než
     * 1 rok", takže dřívější pořadí testů (nejdřív 31. 12. → A) posílalo do přiznání
     * neprůchodnou kombinaci.
     */
    public function testOverlongPeriodIsLongEvenWhenItEndsOnNewYearsEve(): void
    {
        self::assertSame(TaxPeriodShape::LONG, TaxPeriodShape::classify('2024-10-01', '2025-12-31'));
        self::assertSame('D', TaxPeriodShape::typZo(TaxPeriodShape::LONG));
    }

    /** EPO: „pokud je hodnota A nebo B, nesmí být ZO delší než 1 rok". Den navíc už je delší období. */
    public function testPeriodFewDaysLongerThanYearIsLong(): void
    {
        self::assertSame(TaxPeriodShape::LONG, TaxPeriodShape::classify('2024-12-31', '2025-12-31'));
        self::assertSame(TaxPeriodShape::LONG, TaxPeriodShape::classify('2024-12-20', '2025-12-31'));
    }

    /** U typů M a L rozhoduje období, do něhož spadal poslední den. */
    public function testTypZoOfShortenedPeriodFollowsReturnType(): void
    {
        self::assertSame('A', TaxPeriodShape::typZoFor('2025-03-10', '2025-12-31', 'M'));
        self::assertSame('B', TaxPeriodShape::typZoFor('2025-02-01', '2025-06-30', 'M'));
        self::assertSame('A', TaxPeriodShape::typZoFor('2025-01-01', '2025-06-30', 'L'));
        self::assertSame('B', TaxPeriodShape::typZoFor('2025-07-01', '2025-12-31', 'L'));
        self::assertSame('A', TaxPeriodShape::typZoFor('2025-07-01', '2025-12-31', 'A'));
        self::assertSame('B', TaxPeriodShape::typZoFor('2025-07-01', '2026-06-30', 'M'));
        self::assertSame('D', TaxPeriodShape::typZoFor('2024-11-10', '2025-12-31', 'M'));
    }

    /** Část před vstupem do likvidace a po něm patří k účetnímu roku, který vstup rozdělil. */
    public function testTypZoOfLiquidationPartsFollowsTheDividedYear(): void
    {
        self::assertSame('A', TaxPeriodShape::typZoFor('2026-01-01', '2026-04-14', 'B', '2026-12-31'));
        self::assertSame('A', TaxPeriodShape::typZoFor('2026-03-10', '2026-11-30', 'B', '2026-12-31'), 'Firma vzniklá téhož roku.');
        self::assertSame('B', TaxPeriodShape::typZoFor('2025-07-01', '2026-01-31', 'B', '2026-06-30'));
        self::assertSame('B', TaxPeriodShape::typZoFor('2026-01-01', '2026-01-31', 'B', '2026-06-30'));
        self::assertSame('A', TaxPeriodShape::typZoFor('2026-04-15', '2026-12-31', 'C'));
        self::assertSame('B', TaxPeriodShape::typZoFor('2026-02-01', '2026-06-30', 'C'));
        // Ručně zvolený typ u nerozdělených období: rozhoduje, co je z hranic zřejmé.
        self::assertSame('A', TaxPeriodShape::typZoFor('2025-03-10', '2025-12-31', 'B'));
        self::assertSame('A', TaxPeriodShape::typZoFor('2025-01-01', '2025-04-14', 'B'));
        self::assertSame('B', TaxPeriodShape::typZoFor('2025-07-01', '2025-09-30', 'B'));
    }

    /** Atypické zkrácené období — žádné písmeno § 21a ho nevystihuje. */
    public function testAtypicalShortPeriod(): void
    {
        self::assertSame(TaxPeriodShape::ATYPICAL, TaxPeriodShape::classify('2025-01-01', '2025-06-30'));
        self::assertSame(TaxPeriodShape::ATYPICAL, TaxPeriodShape::classify('2025-05-15', '2025-11-30'));
        // Fallback zůstává nejbezpečnější „A", ale detektor z téhož tvaru dělá blokující nález.
        self::assertSame('A', TaxPeriodShape::typZo(TaxPeriodShape::ATYPICAL));
    }

    public function testMissingOrBrokenPeriod(): void
    {
        self::assertSame(TaxPeriodShape::MISSING, TaxPeriodShape::classify(null, null));
        self::assertSame(TaxPeriodShape::MISSING, TaxPeriodShape::classify('', '2025-12-31'));
        self::assertSame(TaxPeriodShape::MISSING, TaxPeriodShape::classify('nesmysl', '2025-12-31'));
        self::assertSame(TaxPeriodShape::MISSING, TaxPeriodShape::classify('2025-12-31', '2025-01-01'));
    }

    /** Datetime z DB (`2025-01-01 00:00:00`) se ořízne na datum. */
    public function testAcceptsDatetimeStrings(): void
    {
        self::assertSame(TaxPeriodShape::CALENDAR, TaxPeriodShape::classify('2025-01-01 00:00:00', '2025-12-31 00:00:00'));
    }
}
