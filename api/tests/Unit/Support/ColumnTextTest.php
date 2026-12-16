<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Support;

use MyInvoice\Support\ColumnText;
use PHPUnit\Framework\TestCase;

final class ColumnTextTest extends TestCase
{
    public function testKeepsTextThatFits(): void
    {
        self::assertSame('Přepravné', ColumnText::fit('  Přepravné ', 120));
        self::assertSame(str_repeat('ž', 120), ColumnText::fit(str_repeat('ž', 120), 120), 'Limit je ve znacích, ne v bajtech.');
    }

    public function testShortensToColumnWidthWithEllipsis(): void
    {
        $fitted = ColumnText::fit(str_repeat('Přepravné – vykládka ', 20), 120);
        self::assertSame(120, mb_strlen((string) $fitted));
        self::assertStringEndsWith('…', (string) $fitted);
        self::assertStringStartsWith('Přepravné – vykládka', (string) $fitted);
    }

    public function testEmptyBecomesNull(): void
    {
        self::assertNull(ColumnText::fit(null, 10));
        self::assertNull(ColumnText::fit('   ', 10));
    }
}
