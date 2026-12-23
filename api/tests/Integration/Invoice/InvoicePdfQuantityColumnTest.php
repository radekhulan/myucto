<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Množství a částky řádku se ve skutečném PDF (mPDF) nelámou. Kontroluje se výstup
 * `pdftotext -layout`, protože šířky z HTML o zalomení v mPDF nic neříkají.
 */
#[Group('integration')]
final class InvoicePdfQuantityColumnTest extends StockTestCase
{
    public function testQuantityAndAmountsStayOnOneLineInEveryLayout(): void
    {
        $pdftotext = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where pdftotext 2>NUL' : 'command -v pdftotext 2>/dev/null'));
        $pdftotext = (string) strtok($pdftotext, "\r\n");
        if ($pdftotext === '') {
            $this->markTestSkipped('Chybí pdftotext (poppler-utils).');
        }

        $broken = [];
        foreach ([true, false] as $payer) {
            foreach ([false, true] as $compact) {
                foreach ([false, true] as $discountColumns) {
                    foreach ([false, true] as $extra) {
                        $text = $this->renderText($pdftotext, $payer, $compact, $discountColumns, $extra);
                        $label = ($payer ? 'plátce' : 'neplátce') . ($compact ? ', kompaktní' : ', běžné')
                            . ($discountColumns ? ', sleva řádku' : '') . ($extra ? ', EAN a cena s DPH' : '');
                        foreach (['1 234,567', '123 456,70', 'JED.'] as $value) {
                            if (!str_contains($text, $value)) {
                                $broken[] = $label . ': ' . $value;
                            }
                        }
                    }
                }
            }
        }

        self::assertSame([], $broken);
    }

    public function testShortQuantitiesKeepOriginalWidths(): void
    {
        foreach ([[false, false, '30', '7'], [true, true, '20', '3.95']] as [$discount, $extra, $desc, $quantity]) {
            $html = $this->renderText('', true, false, $discount, $extra, 12);
            self::assertStringContainsString('width:' . $desc . '%">Popis</th>', $html);
            self::assertStringContainsString('width:' . $quantity . '%">Mn.</th>', $html);
        }
    }

    private function renderText(string $pdftotext, bool $payer, bool $compact, bool $discountColumns, bool $extra, float $quantity = 1234.567): string
    {
        $sid = $this->createSupplier();
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE supplier SET is_vat_payer = ?, invoice_pdf_compact_items = ?, invoice_pdf_show_line_discount = ?,
                    invoice_pdf_show_ean = ?, invoice_pdf_show_unit_price_with_vat = ? WHERE id = ?'
        )->execute([(int) $payer, (int) $compact, (int) $discountColumns, (int) $extra, (int) $extra, $sid]);
        $card = $this->item($sid, 'KOD-001');
        $pdo->prepare('UPDATE stock_items SET ean = ? WHERE id = ?')->execute(['8590000000017', $card]);

        $invoiceId = $this->invoiceDraft($sid, $this->client($sid));
        $line = [
            'description' => 'Těsnění hlavy válce horizontálního motoru, originální díl pro pravidelnou výměnu',
            'quantity' => $quantity, 'unit' => 'kg', 'unit_price_without_vat' => 100.0,
            'vat_rate_id' => $this->vatRateId, 'order_index' => 0, 'stock_item_id' => $card,
        ];
        if ($discountColumns) {
            $line['list_unit_price'] = 125.0;
        }
        $repo = $this->container->get(InvoiceRepository::class);
        $repo->replaceItems($invoiceId, [$line]);
        $this->container->get(\MyInvoice\Service\Invoice\InvoiceCalculator::class)->recompute($invoiceId);

        if ($pdftotext === '') {
            return $this->container->get(InvoicePdfRenderer::class)->renderHtml($repo->find($invoiceId));
        }
        $pdf = sys_get_temp_dir() . '/myucto-qty-' . bin2hex(random_bytes(4)) . '.pdf';
        try {
            $this->container->get(InvoicePdfRenderer::class)->renderUnsignedInvoiceOnly($invoiceId, $pdf);
            $text = (string) shell_exec(sprintf('%s -layout -enc UTF-8 %s -', escapeshellarg($pdftotext), escapeshellarg($pdf)));
        } finally {
            @unlink($pdf);
        }
        return (string) preg_replace('/\x{00A0}/u', ' ', $text);
    }
}
