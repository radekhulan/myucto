<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use MyInvoice\Service\Import\PdfIsdocExtractor;
use MyInvoice\Service\Import\PurchaseInvoicePdfSplitter;
use MyInvoice\Service\Pdf\MpdfFontConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\StreamReader;
use Smalot\PdfParser\Parser;

final class PurchaseInvoicePdfSplitterTest extends TestCase
{
    public function testAnnexAndRepeatedInvoiceHeaderRemainInTheSameDocument(): void
    {
        $bundle = self::pdf(['Faktura<br>Číslo faktury: SYN-1011',
            'Faktura - příloha<br>Soupis tankování<br>Číslo dokladu: POL-9001',
            'Faktura<br>Číslo faktury: SYN-1011<br>Strana 3/3']);
        self::assertSame(['page_count' => 3, 'ranges' => ['1-3'], 'uncertain' => false, 'splittable' => true], $this->splitter()->plan($bundle));
    }

    public function testJoinedInvoicesBecomeTwoTextSearchablePdfs(): void
    {
        $bundle = $this->join(
            self::pdf(['Faktura<br>Číslo faktury: SYN-1011', 'Soupis tankování<br>syntetický rozpis']),
            self::pdf(['Vyúčtování<br>Číslo vyúčtování: SYN-2022']),
        );
        $splitter = $this->splitter();
        $plan = $splitter->plan($bundle);
        self::assertSame(['1-2', '3'], $plan['ranges']);
        self::assertFalse($plan['uncertain']);
        $parts = $splitter->split($bundle, $plan['ranges']);
        self::assertSame(['1-2', 3], array_keys($parts));
        $first = (new Parser())->parseContent($parts['1-2']);
        $second = (new Parser())->parseContent($parts[3]);
        self::assertCount(2, $first->getPages());
        self::assertCount(1, $second->getPages());
        self::assertStringContainsString('Soupis tankování', $first->getText());
        self::assertStringNotContainsString('SYN-2022', $first->getText());
        self::assertStringContainsString('SYN-2022', $second->getText());
        self::assertNotSame($splitter::partIdentity($bundle, '1-2'), $splitter::partIdentity($bundle, '3'));
    }

    public function testTextlessPageNeedsReviewAndCanBeAssignedManually(): void
    {
        $bundle = self::pdf(['Faktura<br>Číslo faktury: SYN-1011', '']);
        $splitter = $this->splitter();
        $plan = $splitter->plan($bundle);
        self::assertSame(['1-2'], $plan['ranges']);
        self::assertTrue($plan['uncertain']);
        self::assertCount(2, $splitter->split($bundle, ['1', '2']));
    }

    public function testTextReceiptsWithoutIdentityRequestManualReview(): void
    {
        $file = self::pdf(['Paragon<br>Nákup za 100 Kč', 'Účtenka<br>Nákup za 200 Kč']);
        $plan = $this->splitter()->plan($file);
        self::assertSame(['1-2'], $plan['ranges']);
        self::assertTrue($plan['uncertain']);
    }

    public static function invalidRanges(): iterable
    {
        yield 'gap' => [['1', '3']];
        yield 'overlap' => [['1-2', '2-3']];
        yield 'wrong order' => [['2-3', '1']];
        yield 'outside' => [['1-2', '3-4']];
        yield 'single part' => [['1-3']];
    }

    #[DataProvider('invalidRanges')]
    public function testRejectsInvalidPageCoverage(array $ranges): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->splitter()->split(self::pdf(['První', 'Druhá', 'Třetí']), $ranges);
    }

    private static function pdf(array $pages): string
    {
        $pdf = new Mpdf(['tempDir' => sys_get_temp_dir(), ...MpdfFontConfig::options()]);
        foreach ($pages as $index => $content) {
            if ($index > 0) $pdf->AddPage();
            if ($content !== '') $pdf->WriteHTML('<p>' . $content . '</p>');
        }
        return $pdf->Output('', Destination::STRING_RETURN);
    }

    private function join(string ...$documents): string
    {
        $pdf = new Mpdf(['tempDir' => sys_get_temp_dir(), ...MpdfFontConfig::options()]);
        $first = true;
        foreach ($documents as $bytes) {
            $count = $pdf->setSourceFile(StreamReader::createByString($bytes));
            for ($page = 1; $page <= $count; ++$page) {
                $template = $pdf->importPage($page);
                if (!$first) $pdf->AddPage();
                $pdf->useTemplate($template, 0, 0, null, null, true);
                $first = false;
            }
        }
        return $pdf->Output('', Destination::STRING_RETURN);
    }

    private function splitter(): PurchaseInvoicePdfSplitter
    {
        return new PurchaseInvoicePdfSplitter(new PdfIsdocExtractor());
    }
}
