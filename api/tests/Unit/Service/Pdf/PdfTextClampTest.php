<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Pdf;

use Mpdf\Mpdf;
use MyInvoice\Service\Pdf\MpdfFontConfig;
use MyInvoice\Service\Pdf\PdfTextClamp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zkrácení popisu položky na nejvýš dva řádky (kompaktní řádky s kódem položky).
 *
 * Odhad šířky v PdfTextClamp se ověřuje proti skutečným šířkám písma Montserrat z mPDF:
 * zkrácený text zalomený po slovech skutečnými šířkami se musí vejít do dvou řádků.
 */
final class PdfTextClampTest extends TestCase
{
    private const WIDTH_MM = 42.0;
    private const FONT_PT = 8.0;

    public function testShortTextStaysUnchanged(): void
    {
        self::assertSame('Olejový filtr', PdfTextClamp::lines('Olejový filtr', self::WIDTH_MM, self::FONT_PT));
        self::assertSame('', PdfTextClamp::lines('   ', self::WIDTH_MM, self::FONT_PT));
    }

    public function testRepeatedSpacesCollapseAndLineBreaksStay(): void
    {
        self::assertSame("Sada těsnění\nmotoru", PdfTextClamp::lines("Sada  těsnění\r\n\nmotoru ", self::WIDTH_MM, self::FONT_PT));
    }

    public function testOneLineLimitForRowsWithSerialNumbers(): void
    {
        $text = 'Těsnění hlavy válce horizontálního válce, originální díl, nutná výměna';
        $clamped = PdfTextClamp::lines($text, self::WIDTH_MM, self::FONT_PT, 1);
        self::assertStringEndsWith('…', $clamped);
        self::assertSame(1, $this->realLineCount($clamped, self::WIDTH_MM), $clamped);
        self::assertSame("Krátký…", PdfTextClamp::lines("Krátký\ndruhý řádek", self::WIDTH_MM, self::FONT_PT, 1));
    }

    public function testLineBreakCountsAsLineAndThirdLineIsCut(): void
    {
        self::assertSame("Řádek jedna\nŘádek dva…", PdfTextClamp::lines("Řádek jedna\nŘádek dva\nŘádek tři", self::WIDTH_MM, self::FONT_PT));
        $clamped = PdfTextClamp::lines("Krátký\n" . str_repeat('dlouhý popis dílu ', 10), self::WIDTH_MM, self::FONT_PT);
        self::assertStringStartsWith("Krátký\ndlouhý popis", $clamped);
        self::assertStringEndsWith('…', $clamped);
        self::assertLessThanOrEqual(2, $this->realLineCount($clamped, self::WIDTH_MM), $clamped);
    }

    public function testLongTextEndsWithEllipsisAndKeepsItsBeginning(): void
    {
        $text = 'Těsnění hlavy válce horizontálního válce, originální díl, nutná výměna při každém rozebrání motoru';
        $clamped = PdfTextClamp::lines($text, self::WIDTH_MM, self::FONT_PT);

        self::assertStringEndsWith('…', $clamped);
        self::assertStringStartsWith(mb_substr($clamped, 0, -1), $text);
        self::assertGreaterThan(30, mb_strlen($clamped), 'Dva řádky pojmou víc než pár slov.');
        self::assertDoesNotMatchRegularExpression('/[ ,]…$/u', $clamped);
    }

    /** @return iterable<string,array{string}> */
    public static function longTexts(): iterable
    {
        yield 'smíšený text' => ['Řetězová sada 15/43 zlatá, X-ring, kompletní s rozetou a pastorkem pro Multistrada V4 S'];
        yield 'velká písmena' => ['LAMBDA SONDA ZADNÍHO VÁLCE KOMPLETNÍ S KABELÁŽÍ A KONEKTOREM A DRŽÁKEM'];
        yield 'široká písmena' => ['MWMW mmmm WWWW MMMM wwww mmmm MWMW WWWW mmmm MMMM wwww'];
        yield 'dlouhé slovo' => [str_repeat('DUC9648148AA', 8)];
        yield 'úzká písmena' => [str_repeat('lit fil ril tit ', 12)];
    }

    #[DataProvider('longTexts')]
    public function testClampedTextFitsTwoLinesWithRealFontMetrics(string $text): void
    {
        $clamped = PdfTextClamp::lines($text, self::WIDTH_MM, self::FONT_PT);

        self::assertStringEndsWith('…', $clamped);
        self::assertLessThanOrEqual(2, $this->realLineCount($clamped, self::WIDTH_MM), $clamped);
    }

    /** Počet řádků po zalomení po slovech (dlouhé slovo po znacích) skutečnými šířkami mPDF. */
    private function realLineCount(string $text, float $widthMm): int
    {
        $mpdf = new Mpdf(['mode' => 'utf-8', 'tempDir' => sys_get_temp_dir(), ...MpdfFontConfig::options()]);
        $mpdf->SetFont('montserrat', '', self::FONT_PT);
        $total = 0;
        foreach (explode("\n", $text) as $paragraph) {
            $total += $this->paragraphLineCount($mpdf, $paragraph, $widthMm);
        }
        return $total;
    }

    private function paragraphLineCount(Mpdf $mpdf, string $text, float $widthMm): int
    {
        $lines = 1;
        $line = '';
        foreach (explode(' ', $text) as $word) {
            $candidate = $line === '' ? $word : $line . ' ' . $word;
            if ($mpdf->GetStringWidth($candidate) <= $widthMm) {
                $line = $candidate;
                continue;
            }
            if ($line !== '') {
                $lines++;
            }
            $line = '';
            foreach (mb_str_split($word) as $char) {
                if ($mpdf->GetStringWidth($line . $char) > $widthMm) {
                    $lines++;
                    $line = '';
                }
                $line .= $char;
            }
        }
        return $lines;
    }
}
