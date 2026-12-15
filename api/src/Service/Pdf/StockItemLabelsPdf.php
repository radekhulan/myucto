<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf;

use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use MyInvoice\Infrastructure\Config\RuntimePaths;

final class StockItemLabelsPdf
{
    public const MAX_COPIES = 42;

    public function render(array $item, string $paper, int $copies): string
    {
        $small = $paper === '58';
        $tempDir = RuntimePaths::storage('cache/mpdf');
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0755, true);
        }
        $pdf = new Mpdf([
            ...MpdfFontConfig::options(),
            'mode' => 'utf-8',
            'format' => $small ? [58, 42] : 'A4',
            'margin_left' => $small ? 3 : 9,
            'margin_right' => $small ? 3 : 9,
            'margin_top' => $small ? 3 : 9,
            'margin_bottom' => $small ? 3 : 9,
            'tempDir' => $tempDir,
        ]);

        try {
            $name = self::escape(mb_strimwidth((string) $item['name'], 0, 37, '…'));
            $sku = trim((string) $item['sku']);
            $ean = trim((string) ($item['ean'] ?? ''));
            [$code, $graphic] = $this->barcode($sku, $ean);
            $caption = self::escape(mb_strimwidth($code, 0, 36, '…'));
            $label = '<div style="font-size:9pt;font-weight:bold;text-align:center;margin:0 0 1mm">' . $name . '</div>'
                . '<div style="text-align:center">' . $graphic . '</div>'
                . '<div style="font-size:7pt;text-align:center;margin:0">' . $caption . '</div>';

            if ($small) {
                for ($i = 0; $i < $copies; ++$i) {
                    if ($i > 0) $pdf->AddPage();
                    $pdf->WriteHTML($label);
                }
            } else {
                $cell = '<td style="width:64mm;height:38mm;text-align:center;vertical-align:middle;border:0.2mm solid #bbb">'
                    . $label . '</td>';
                $rows = [];
                for ($i = 0; $i < $copies; $i += 3) {
                    $count = min(3, $copies - $i);
                    $rows[] = '<tr>' . str_repeat($cell, $count) . str_repeat('<td style="width:64mm"></td>', 3 - $count) . '</tr>';
                }
                $pdf->WriteHTML('<table style="width:192mm;border-collapse:collapse">' . implode('', $rows) . '</table>');
            }

            return $pdf->Output('', Destination::STRING_RETURN);
        } finally {
            $pdf->cleanup();
        }
    }

    /** @return array{string,string} */
    private function barcode(string $sku, string $ean): array
    {
        $type = match (strlen($ean)) {
            8 => 'EAN8', 12 => 'UPCA', 13 => 'EAN13', default => null,
        };
        if ($type !== null && ctype_digit($ean)) {
            $sum = 0;
            for ($i = strlen($ean) - 2, $weight = 3; $i >= 0; --$i, $weight = 4 - $weight) {
                $sum += (int) $ean[$i] * $weight;
            }
            if ((10 - $sum % 10) % 10 === (int) substr($ean, -1)) {
                return [$ean, '<barcode code="' . $ean . '" type="' . $type . '" size="0.85" />'];
            }
        }
        if (preg_match('/^[\x20-\x7e]{1,12}$/D', $sku) === 1) {
            return [$sku, '<barcode code="' . self::escape($sku) . '" type="C128B" size="0.65" height="1.7" />'];
        }
        $options = new QROptions(['outputInterface' => QRGdImagePNG::class, 'scale' => 6, 'outputBase64' => true]);
        $qr = (new QRCode($options))->render($sku);
        return [$sku, '<img src="' . self::escape($qr) . '" style="width:23mm;height:23mm" alt="" />'];
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
