<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Accounting\Reports;

use MyInvoice\Service\Accounting\Reports\JournalDocumentPackagePdf;
use MyInvoice\Service\Pdf\DocumentMerge\DocumentMergeService;
use MyInvoice\Service\Pdf\DocumentMerge\ImagickPdfWriter;
use MyInvoice\Service\Pdf\DocumentMerge\MergeSourcePreparer;
use MyInvoice\Service\Pdf\DocumentMerge\PopplerPdfConverter;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

/** Titulní strana sloučeného PDF balíčku podkladů (#356) musí říct, z čeho a za jaké období je. Syntetická data. */
final class JournalDocumentPackagePdfTest extends TestCase
{
    public function testCoverOfConfirmedSource(): void
    {
        $cover = $this->cover(['title' => 'Syntetický dar', 'basis' => 'Potvrzené posouzení (J6)', 'period_from' => null, 'period_to' => null,
            'valid_from' => '2099-01-01', 'valid_to' => '2099-06-30', 'status' => 'zdroj vyžaduje kontrolu']);
        foreach (['Syntetický dar', 'Potvrzené posouzení (J6)', 'Způsobilé náklady 1. 1. 2099 – 30. 6. 2099', 'Stav zdroje zdroj vyžaduje kontrolu', 'Ke kontrole celkem', '250,00 Kč'] as $text) {
            self::assertStringContainsString($text, $cover);
        }
        self::assertStringNotContainsString('Účetní období', $cover);
    }

    public function testCoverOfWorkSource(): void
    {
        $cover = $this->cover(['title' => 'Syntetická dotace', 'basis' => 'Pracovní evidence', 'period_from' => '2099-01-01', 'period_to' => '2099-12-31',
            'valid_from' => '2099-02-01', 'valid_to' => null, 'status' => 'vazby v pořádku']);
        self::assertStringContainsString('Účetní období 1. 1. 2099 – 31. 12. 2099', $cover);
        self::assertStringContainsString('Způsobilé náklady od 1. 2. 2099', $cover);
    }

    /** @param array<string,mixed> $funding */
    private function cover(array $funding): string
    {
        $merger = new DocumentMergeService(new MergeSourcePreparer(new PopplerPdfConverter(), new ImagickPdfWriter()));
        $list = ['entity' => ['name' => 'Syntetický spolek', 'ico' => '12345678', 'prepared_at' => '1. 1. 2099'], 'funding' => $funding,
            'documents' => [], 'totals' => ['amount' => 1000.0, 'review' => 250.0], 'package' => ['rows' => [], 'checklist' => []]];
        $result = (new JournalDocumentPackagePdf($merger))->build($list, [], [], sys_get_temp_dir(), 0, 1 << 30, static fn (): bool => true);
        $path = $result['parts'][0]['path'];
        try {
            return (string) preg_replace('/\s+/u', ' ', (new Parser())->parseFile($path)->getPages()[0]->getText());
        } finally {
            unlink($path);
        }
    }
}
