<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use MyInvoice\Service\Import\ImportedVendorNumber;
use PHPUnit\Framework\TestCase;

final class ImportedVendorNumberTest extends TestCase
{
    /** Řez v bajtech rozdělil „č" na pozici 50 a zápis do utf8mb4 sloupce padal na chybě 1366. */
    public function testCutsInCharactersNotBytes(): void
    {
        $number = ImportedVendorNumber::sanitize(str_repeat('A', 49) . 'čžř-0001', 'ISDOC-import');

        self::assertTrue(mb_check_encoding($number, 'UTF-8'));
        self::assertSame(str_repeat('A', 49) . 'č', $number);
    }

    public function testControlCharactersAndFallback(): void
    {
        self::assertSame('FV-2026-1', ImportedVendorNumber::sanitize(" FV-2026\x07-1\n", 'AI-import'));
        self::assertSame('AI-import', ImportedVendorNumber::sanitize('   ', 'AI-import'));
        self::assertSame('FAKTURA č. 12', ImportedVendorNumber::sanitize('FAKTURA č. 12', 'AI-import'));
    }
}
