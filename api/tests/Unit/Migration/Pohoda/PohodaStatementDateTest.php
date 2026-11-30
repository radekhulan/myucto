<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Migration\Pohoda;

use MyInvoice\Service\Migration\Pohoda\CashBankImporter;
use PHPUnit\Framework\TestCase;

/**
 * Datum výpisu převzatého z POHODY: nejpozdější datum dokladů, ale doklad dodatečně
 * zadaný na výpis s datem o měsíce později výpis mezi pozdější výpisy nepřesune.
 */
final class PohodaStatementDateTest extends TestCase
{
    public function testLatestDateOfOrdinaryStatement(): void
    {
        self::assertSame('2026-01-25', CashBankImporter::statementDate(['2026-01-19', '2026-01-25', '2026-01-21']));
    }

    public function testOlderDocumentDoesNotMoveStatement(): void
    {
        self::assertSame('2026-03-31', CashBankImporter::statementDate(['2025-12-30', '2026-03-29', '2026-03-31']));
    }

    public function testLateDocumentDoesNotMoveStatement(): void
    {
        $dates = array_merge(array_fill(0, 18, '2026-01-18'), ['2026-07-12']);
        self::assertSame('2026-01-18', CashBankImporter::statementDate($dates));
    }

    public function testMonthlyStatementKeepsItsEnd(): void
    {
        self::assertSame('2026-02-28', CashBankImporter::statementDate(['2026-02-01', '2026-02-02', '2026-02-27', '2026-02-28']));
    }

    public function testSparseQuarterlyStatementKeepsItsEnd(): void
    {
        self::assertSame('2026-03-30', CashBankImporter::statementDate(['2026-01-05', '2026-02-10', '2026-03-30']));
    }

    public function testEmptyAndMissingDates(): void
    {
        self::assertNull(CashBankImporter::statementDate([]));
        self::assertSame('2026-05-04', CashBankImporter::statementDate([null, '2026-05-04', '']));
    }
}
