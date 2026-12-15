<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf;

use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Invoice\InvoicePaidState;
use PDO;

final class PosThermalReceiptPdf
{
    private const PAGE_HEIGHT = 220;
    private const MARGIN = 5;

    public function __construct(
        private readonly Connection $db,
        private readonly InvoicePdfRenderer $renderer,
    ) {}

    public function render(array $invoice, int $width): ?string
    {
        if (!InvoicePaidState::isEffectivelyPaid($invoice) || ($invoice['currency'] ?? '') !== 'CZK') {
            return null;
        }
        $payment = $this->payment($invoice);
        if ($payment === null) {
            return null;
        }

        $html = $this->renderer->renderHtml($invoice, includeCss: false, includeWorkReport: false, showEet: true, posPayment: $payment);
        $tempDir = RuntimePaths::storage('cache/mpdf');
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0755, true);
        }

        $pdf = $this->document($html, $width, self::PAGE_HEIGHT, $tempDir);
        try {
            $height = max(40, (int) ceil($pdf->y + self::MARGIN + 1));
            if ($pdf->page > 1 || $height >= self::PAGE_HEIGHT) {
                return $pdf->Output('', Destination::STRING_RETURN);
            }
        } finally {
            $pdf->cleanup();
        }

        $pdf = $this->document($html, $width, $height, $tempDir);
        try {
            return $pdf->Output('', Destination::STRING_RETURN);
        } finally {
            $pdf->cleanup();
        }
    }

    private function payment(array $invoice): ?array
    {
        $supplierId = (int) $invoice['supplier_id'];
        $invoiceId = (int) $invoice['id'];
        $pdo = $this->db->pdo();

        if ($invoice['invoice_type'] === 'credit_note') {
            $query = $pdo->prepare(
                'SELECT channel FROM pos_receipt_returns WHERE supplier_id = ? AND credit_note_id = ?'
            );
            $query->execute([$supplierId, $invoiceId]);
            $channel = $query->fetchColumn();
            return $channel === false ? null : ['channel' => $channel, 'parts' => []];
        }

        if ($invoice['invoice_type'] !== 'invoice') {
            return null;
        }
        $query = $pdo->prepare('SELECT id, channel FROM quick_receipts WHERE supplier_id = ? AND invoice_id = ?');
        $query->execute([$supplierId, $invoiceId]);
        $receipt = $query->fetch(PDO::FETCH_ASSOC);
        if ($receipt === false) {
            return null;
        }

        $query = $pdo->prepare(
            'SELECT channel, amount FROM pos_receipt_tenders
              WHERE supplier_id = ? AND receipt_id = ? ORDER BY channel'
        );
        $query->execute([$supplierId, $receipt['id']]);
        return ['channel' => $receipt['channel'], 'parts' => $query->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function document(string $html, int $width, int $height, string $tempDir): Mpdf
    {
        $pdf = new Mpdf([
            ...MpdfFontConfig::options(),
            'mode' => 'utf-8',
            'format' => [$width, $height],
            'margin_left' => self::MARGIN,
            'margin_right' => self::MARGIN,
            'margin_top' => self::MARGIN,
            'margin_bottom' => self::MARGIN,
            'tempDir' => $tempDir,
            'autoPageBreak' => true,
            'shrink_tables_to_fit' => 1,
        ]);
        try {
            $pdf->SetTitle('');
            $pdf->SetCreator('MyÚčto.cz');
            $pdf->WriteHTML($html, HTMLParserMode::DEFAULT_MODE);
            return $pdf;
        } catch (\Throwable $e) {
            $pdf->cleanup();
            throw $e;
        }
    }
}
