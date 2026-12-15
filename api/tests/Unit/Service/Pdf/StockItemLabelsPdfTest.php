<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Pdf;

use MyInvoice\Service\Pdf\StockItemLabelsPdf;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

final class StockItemLabelsPdfTest extends TestCase
{
    public function testRollPrintsOneLabelPerPageWithTheExistingEan(): void
    {
        $pdf = new Parser()->parseContent(new StockItemLabelsPdf()->render([
            'name' => 'Výběrová káva', 'sku' => 'KAVA-52', 'ean' => '8591234567893',
        ], '58', 2));

        $a = $pdf->getPages();
        self::assertCount(2, $a);
        foreach ($a as $page) {
            $box = $page->getDetails()['MediaBox'];
            self::assertEqualsWithDelta(58 / 25.4 * 72, (float) $box[2], 0.1);
            self::assertEqualsWithDelta(42 / 25.4 * 72, (float) $box[3], 0.1);
            self::assertStringContainsString('Výběrová káva', $page->getText());
            self::assertStringContainsString('8591234567893', $page->getText());
        }
    }

    public function testInvalidEanFallsBackToSkuAndAllCopiesFitA4Sheets(): void
    {
        $pdf = new Parser()->parseContent(new StockItemLabelsPdf()->render([
            'name' => 'Syntetický výrobek s velmi dlouhým názvem bez přetečení',
            'sku' => 'KÓD ŠARŽE PRO SKLADOVOU KARTU-12345',
            'ean' => '8591234567899',
        ], 'A4', 42));

        $parts = $pdf->getPages();
        self::assertCount(2, $parts);
        foreach ($parts as $page) {
            $box = $page->getDetails()['MediaBox'];
            self::assertEqualsWithDelta(210 / 25.4 * 72, (float) $box[2], 0.1);
            self::assertEqualsWithDelta(297 / 25.4 * 72, (float) $box[3], 0.1);
        }
        self::assertStringNotContainsString('8591234567899', $pdf->getText());
        self::assertStringContainsString('KÓD ŠARŽE PRO SKLADOVOU KARTU-12345', $pdf->getText());
        self::assertSame(42, substr_count($pdf->getText(), 'KÓD ŠARŽE PRO SKLADOVOU KARTU-12345'));
    }
}
