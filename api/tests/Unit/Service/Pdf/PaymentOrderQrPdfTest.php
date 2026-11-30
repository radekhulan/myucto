<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Pdf;

use MyInvoice\Service\Pdf\PaymentOrderPdfRenderer;
use MyInvoice\Service\Qr\QrPaymentGenerator;
use PHPUnit\Framework\TestCase;

final class PaymentOrderQrPdfTest extends TestCase
{
    public function testLargePayrollDocumentEmbedsActualQrImage(): void
    {
        $row = [
            'payee_name' => 'Syntetický příjemce', 'account_number' => '1000000005', 'bank_code' => '0100',
            'currency' => 'CZK', 'amount' => '12500.09', 'variable_symbol' => '000123',
            'specific_symbol' => null, 'constant_symbol' => null, 'description' => 'Výplata', 'qr' => 'var:payment-qr-test',
        ];
        $date = '2026-12-10';
        $png = QrPaymentGenerator::domesticOrderItemPng($row, $date);
        $size = getimagesizefromstring($png);
        self::assertIsArray($size);
        $pdf = (new PaymentOrderPdfRenderer())->render([
            'with_qr' => true, 'images' => ['payment-qr-test' => $png], 'payment_date' => $date,
            'items' => array_fill(0, 500, $row), 'currency' => 'CZK', 'total_amount' => '6250045.00',
        ]);
        // mPDF při chybějícím či nečitelném obrázku tiše vloží malou zástupnou ikonu.
        self::assertStringContainsString("/Subtype /Image\n/Width {$size[0]}\n/Height {$size[1]}", $pdf);
        self::assertGreaterThan(50, preg_match_all('~/Type\s*/Page\b~', $pdf));
    }
}
