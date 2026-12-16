<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting\Reports;

use MyInvoice\Service\Accounting\Reports\ReportXlsxExporter;
use MyInvoice\Service\Pdf\ReportPdfRendererBase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\TestCase;

/**
 * Výkaz s průběžným oceněním zásob nese v XLSX i PDF poznámku se stavem zásob a dopadem na
 * výsledek, že úprava není zaúčtovaná. Nedostupné ocenění výkaz ohlásí místo tiché nuly.
 * Vypnutá volba (jen `offered`) poznámku nemá.
 */
final class InventoryValuationExportNoteTest extends TestCase
{
    private const ENTITY = ['name' => 'Testovací s.r.o.', 'ico' => '12345678', 'address' => 'Praha', 'prepared_at' => '2096-06-30'];
    private const APPLIED = [
        'offered' => true, 'requested' => true, 'applied' => true, 'status' => 'applied', 'reason' => null,
        'closing' => ['material' => 0.0, 'goods' => 900.0, 'product' => 0.0], 'booked' => ['material' => 0.0, 'goods' => 0.0, 'product' => 0.0],
        'shortage' => 100.0, 'surplus' => 0.0, 'vh_effect' => 900.0,
    ];
    private const UNAVAILABLE = [
        'offered' => true, 'requested' => true, 'applied' => false, 'status' => 'unavailable', 'reason' => 'stock_import_running',
        'closing' => ['material' => 0.0, 'goods' => 0.0, 'product' => 0.0], 'booked' => ['material' => 0.0, 'goods' => 0.0, 'product' => 0.0],
        'shortage' => 0.0, 'surplus' => 0.0, 'vh_effect' => 0.0,
    ];
    private const OFF = ['offered' => true, 'requested' => false, 'applied' => false, 'status' => 'off', 'reason' => null];

    public function testXlsxIncomeStatementCarriesInventoryNote(): void
    {
        $note = $this->incomeStatementNote(self::APPLIED);
        self::assertStringStartsWith('Průběžné ocenění zásob mimo deník', $note);
        self::assertStringContainsString('zboží 900,00 Kč', $note);
        self::assertStringContainsString('manka 100,00 Kč na 549', $note);
        self::assertStringContainsString('mění o 900,00 Kč', $note);

        self::assertStringStartsWith('Průběžné ocenění zásob není k dispozici', $this->incomeStatementNote(self::UNAVAILABLE));
        self::assertSame('', $this->incomeStatementNote(self::OFF));

        $both = $this->load((new ReportXlsxExporter())->incomeStatement([
            'entity' => self::ENTITY, 'as_of' => '2096-06-30', 'scope' => 'full', 'rows' => [], 'checks' => [], 'dimension' => null,
            'accrual_spread' => ['applied' => true, 'prepaid_expense' => 0.0, 'deferred_revenue' => 0.0, 'documents' => 0],
            'inventory_valuation' => self::APPLIED,
        ]));
        $note = (string) $both->getSheet(0)->getCell('A5')->getValue();
        self::assertStringStartsWith('Průběžné časové rozlišení a odpisy mimo deník', $note);
        self::assertStringContainsString('Průběžné ocenění zásob mimo deník', $note, 'Obě volby jsou v jedné poznámce.');
    }

    public function testPdfTemplatesCarryInventoryNote(): void
    {
        $renderer = new class extends ReportPdfRendererBase {
            public function render(array $data): string
            {
                return '';
            }

            /** @param array<string,mixed> $data */
            public function html(string $template, array $data): string
            {
                return $this->renderTemplate($template, $data);
            }
        };
        $base = [
            'entity' => self::ENTITY, 'as_of' => '2096-06-30', 'scope' => 'full', 'period' => ['fiscal_year' => 2096],
            'prev_period' => null, 'version_code' => 'test', 'rows' => [], 'assets' => [], 'liabilities' => [], 'checks' => [],
        ];
        foreach (['income_statement.twig', 'balance_sheet.twig'] as $template) {
            $html = $renderer->html($template, $base + ['inventory_valuation' => self::APPLIED]);
            self::assertStringContainsString('Průběžné ocenění zásob mimo deník', $html, $template);
            self::assertStringContainsString('zboží 900,00 Kč', $html, $template);
            self::assertStringContainsString('není k dispozici', $renderer->html($template, $base + ['inventory_valuation' => self::UNAVAILABLE]), $template);
            self::assertStringNotContainsString('ocenění zásob', $renderer->html($template, $base + ['inventory_valuation' => self::OFF]), $template);
        }
    }

    /** @param array<string,mixed> $inventory */
    private function incomeStatementNote(array $inventory): string
    {
        $sheet = $this->load((new ReportXlsxExporter())->incomeStatement([
            'entity' => self::ENTITY, 'as_of' => '2096-06-30', 'scope' => 'full', 'rows' => [], 'checks' => [],
            'dimension' => null, 'inventory_valuation' => $inventory,
        ]))->getSheet(0);
        return (string) $sheet->getCell('A5')->getValue();
    }

    /** @param array{bytes:string} $out */
    private function load(array $out): Spreadsheet
    {
        $tmp = tempnam(sys_get_temp_dir(), 'inv_') . '.xlsx';
        file_put_contents($tmp, $out['bytes']);
        try {
            return IOFactory::load($tmp);
        } finally {
            @unlink($tmp);
        }
    }
}
