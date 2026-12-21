<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\Return\DppoStatementPdf;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DppoStatementPdfTest extends TestCase
{
    public function testScanWithForbiddenWordsInsideImageDataIsAccepted(): void
    {
        $image = "\xFF\xD8\xFF" . random_bytes(2000) . '/JS (x) /js /Encrypt /XFA /EmbeddedFile /Launch (' . random_bytes(2000);
        $pdf = self::classic(['<< /Type /XObject /Subtype /Image /Filter /DCTDecode /Length ' . strlen($image) . " >>\nstream\n$image\nendstream"]);
        self::assertSame(1, DppoStatementPdf::inspect($pdf)['pages']);
    }

    public function testWordPdfWithObjectStreamsIsAccepted(): void
    {
        $pdf = self::compressed('<< /Title (Text \\(/JavaScript\\) a \\\\) /Note <2F4A53> /js 1 /Launcher 2 /OpenAction [3 0 R /XYZ null null 0] >>');
        self::assertSame(1, DppoStatementPdf::inspect($pdf)['pages']);
    }

    public function testNamesInTextAndCommentsAreNotContent(): void
    {
        $pdf = self::classic(["% /JavaScript /Encrypt\n<< /Title (O /Encrypt \\) a (/JS) dal) >>"]);
        self::assertSame(1, DppoStatementPdf::inspect($pdf)['pages']);
    }

    #[DataProvider('refused')]
    public function testUnsafeContentIsRefusedWithItsReason(string $pdf, string $reason): void
    {
        try {
            DppoStatementPdf::inspect($pdf);
            self::fail('PDF muselo být odmítnuto: ' . $reason);
        } catch (TaxReturnException $e) {
            self::assertSame('invalid_statement_pdf', $e->errorCode);
            self::assertStringContainsString($reason, $e->getMessage());
        }
    }

    public static function refused(): iterable
    {
        $script = '<< /S /JavaScript /JS (app.alert\\(1\\)) >>';
        yield 'skript' => [self::classic([$script]), 'skript'];
        yield 'skript zapsaný přes #xx' => [self::classic(['<< /S /J#61vaScript /#4a#53 (app.alert\\(1\\)) >>']), 'skript'];
        yield 'skript v objektovém proudu' => [self::compressed($script), 'skript'];
        yield 'spuštění programu' => [self::classic(['<< /S /Launch /F (a.exe) >>']), 'skript'];
        yield 'formulář XFA' => [self::classic(['<< /AcroForm << /XFA 5 0 R >> >>']), 'skript'];
        yield 'příloha bez typu' => [self::classic(['<< /Type /Filespec /F (a.exe) /EF << /F 5 0 R >> >>']), 'vložené soubory'];
        yield 'strom příloh' => [self::compressed('<< /Names << /EmbeddedFiles << /Names [] >> >> >>'), 'vložené soubory'];
        yield 'heslo' => [self::classic(['<< /Filter /Standard /V 4 >>'], '/Encrypt 5 0 R'), 'heslem'];
        yield 'poškozený objektový proud' => [self::compressed($script, static fn(string $data): string => strrev($data)), 'nepodařilo přečíst'];
        yield 'dvojitě zabalený objektový proud' => [
            self::compressed($script, static fn(string $data): string => (string) gzcompress($data), '[/FlateDecode /FlateDecode]'), 'nepodařilo přečíst',
        ];
        yield 'neuzavřený text' => [self::classic(['<< /Title (bez konce >>']), 'nepodařilo přečíst'];
        yield 'useknutý soubor' => [substr(self::classic([]), 0, -20), 'není úplné PDF'];
        yield 'jiný soubor' => ["PK\x03\x04 dokument", 'není úplné PDF'];
        yield 'bez stránek' => [str_replace('/Kids [3 0 R] /Count 1', '/Kids []      /Count 0', self::classic([])), 'žádnou stránku'];
    }

    /** @param list<string> $extra */
    private static function classic(array $extra, string $trailer = ''): string
    {
        $pdf = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach (['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>', "<< /Length 2 >>\nstream\nq \nendstream", ...$extra] as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = count($offsets) + 1;
        $pdf .= "xref\n0 $size\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . "trailer\n<< /Size $size /Root 1 0 R $trailer >>\nstartxref\n$xref\n%%EOF\n";
    }

    /** PDF 1.5 jako z Wordu: slovníky v komprimovaném objektovém proudu a tabulka odkazů jako stream. */
    private static function compressed(string $extra, ?callable $change = null, string $filter = '/FlateDecode'): string
    {
        $bodies = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>', $extra];
        $index = $content = '';
        foreach ($bodies as $i => $body) {
            $index .= ($i + 1) . ' ' . strlen($content) . ' ';
            $content .= $body . ' ';
        }
        $data = (string) gzcompress($index . $content);
        $data = $change === null ? $data : $change($data);
        $pdf = "%PDF-1.7\n%\xB5\xB5\xB5\xB5\n";
        $objects = strlen($pdf);
        $pdf .= '5 0 obj' . "\r\n" . '<</Type/ObjStm/N ' . count($bodies) . '/First ' . strlen($index) . "/Filter$filter/Length " . strlen($data)
            . ">>\r\nstream\r\n" . $data . "\r\nendstream\r\nendobj\r\n";
        $xref = strlen($pdf);
        $rows = pack('CnC', 0, 0, 255);
        foreach (array_keys($bodies) as $i) {
            $rows .= pack('CnC', 2, 5, $i);
        }
        $rows = (string) gzcompress($rows . pack('CnC', 1, $objects, 0) . pack('CnC', 1, $xref, 0));
        return $pdf . "6 0 obj\r\n<</Type/XRef/Size 7/W[1 2 1]/Root 1 0 R/Filter/FlateDecode/Length " . strlen($rows)
            . ">>\r\nstream\r\n" . $rows . "\r\nendstream\r\nendobj\r\nstartxref\r\n$xref\r\n%%EOF\r\n";
    }
}
