<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Qr;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Qr\QrPaymentGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class QrPaymentGeneratorTest extends TestCase
{
    private QrPaymentGenerator $gen;

    protected function setUp(): void
    {
        if (!\function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD není dostupné.');
        }
        $this->gen = new QrPaymentGenerator(new Config([]), new NullLogger());
    }

    public function testDomesticOrderQrEncodesFrozenInstructionIncludingLeadingZeros(): void
    {
        $item = [
            'currency' => 'CZK', 'amount' => '12500.09', 'account_number' => '1000000005', 'bank_code' => '0100',
            'variable_symbol' => '000123', 'specific_symbol' => '0012', 'constant_symbol' => '0000',
            'description' => 'Výplata * 50 %',
        ];
        $decode = static function (array $payment): string {
            $png = QrPaymentGenerator::domesticOrderItemPng($payment, '2026-12-10');
            return (string) (new \chillerlan\QRCode\QRCode())->readFromBlob($png);
        };
        $payload = $decode($item);
        self::assertStringNotContainsString('X-PER:', $payload);
        foreach (['ACC:CZ1801000000001000000005', 'CC:CZK', 'AM:12500.09', 'DT:20261210',
            'X-VS:000123', 'X-SS:0012', 'X-KS:0000', 'MSG:' . rawurlencode($item['description'])] as $field) {
            self::assertContains($field, explode('*', $payload));
        }
        $payload = $decode(array_replace($item, [
            'variable_symbol' => null, 'specific_symbol' => null, 'constant_symbol' => null, 'description' => null,
        ]));
        foreach (['X-VS:', 'X-SS:', 'X-KS:', 'MSG:'] as $field) {
            self::assertStringNotContainsString($field, $payload);
        }
    }

    public function testPurchaseOrderQrUsesStoredIbanAmountAndMessage(): void
    {
        $item = [
            'currency' => 'CZK', 'amount' => 1300.7, 'account_number' => null, 'bank_code' => null,
            'iban' => 'CZ18 0100 0000 0010 0000 0005', 'variable_symbol' => '00042',
            'specific_symbol' => null, 'constant_symbol' => '0308', 'message' => 'Testovací doklad',
        ];
        $png = QrPaymentGenerator::domesticOrderItemPng($item, '2026-12-10');
        $payload = (string) (new \chillerlan\QRCode\QRCode())->readFromBlob($png);
        self::assertSame('SPD*1.0*ACC:CZ1801000000001000000005*AM:1300.70*CC:CZK*DT:20261210'
            . '*X-VS:00042*X-KS:0308*MSG:' . rawurlencode($item['message']), $payload);

        $this->expectException(\DomainException::class);
        QrPaymentGenerator::domesticOrderItemPng(array_replace($item, [
            'account_number' => '19-1000000005', 'bank_code' => '0100',
        ]), '2026-12-10');
    }

    public function testDomesticOrderQrRejectsAmountOutsideSpaydLimit(): void
    {
        $this->expectException(\DomainException::class);
        QrPaymentGenerator::domesticOrderItemPng(['currency' => 'CZK', 'amount' => '10000000.00'], '2026-12-10');
    }

    public function testCzkFromAccountAndBankCode(): void
    {
        $uri = $this->gen->generate('CZK', 1000.0, '12345', [
            'account_number' => '2000145399',
            'bank_code'      => '0800',
        ]);
        self::assertNotNull($uri);
        self::assertStringStartsWith('data:image/png;base64,', $uri);
    }

    public function testCzkFromIbanOnly(): void
    {
        // Nová cesta: přijatá faktura má jen IBAN dodavatele (žádný account/bank).
        $uri = $this->gen->generate('CZK', 1000.0, '12345', [
            'iban' => 'CZ6508000000192000145399',
        ]);
        self::assertNotNull($uri);
        self::assertStringStartsWith('data:image/png;base64,', $uri);
    }

    public function testEurUsesSepa(): void
    {
        $uri = $this->gen->generate('EUR', 1234.50, '12345', [
            'iban' => 'CZ6508000000192000145399',
            'bic'  => 'GIBACZPX',
        ], 'Dodavatel s.r.o.');
        self::assertNotNull($uri);
        self::assertStringStartsWith('data:image/png;base64,', $uri);
    }

    public function testCustomDueDateAndMessageDoNotBreak(): void
    {
        $uri = $this->gen->generate(
            'CZK',
            500.0,
            '777',
            ['account_number' => '2000145399', 'bank_code' => '0800'],
            'Dodavatel',
            new \DateTimeImmutable('2026-06-30'),
            'Faktura 2026-0042',
            includeDueDate: true,
        );
        self::assertNotNull($uri);
    }

    public function testCzkWithDashedVarsymbolStillGenerates(): void
    {
        // Regrese #58: varsymbol s pomlčkou (číslo dokladu „2026-00001") dřív SPAYD
        // knihovna odmítla (nečíselný VS) → QR se nevykreslil. Po normalizaci projde.
        $uri = $this->gen->generate('CZK', 1000.0, '2026-00001', [
            'account_number' => '2000145399',
            'bank_code'      => '0800',
        ]);
        self::assertNotNull($uri);
        self::assertStringStartsWith('data:image/png;base64,', $uri);
    }

    public function testCzkWithNonNumericVarsymbolDoesNotCrash(): void
    {
        // Zcela nečíselný VS → QR bez VS pole (lepší než žádný QR / fatální chyba).
        $uri = $this->gen->generate('CZK', 1000.0, 'ABC-XYZ', [
            'account_number' => '2000145399',
            'bank_code'      => '0800',
        ]);
        self::assertNotNull($uri);
    }

    public function testReturnsNullForZeroAmount(): void
    {
        self::assertNull($this->gen->generate('CZK', 0.0, '12345', [
            'account_number' => '2000145399', 'bank_code' => '0800',
        ]));
    }

    public function testReturnsNullForMissingBank(): void
    {
        self::assertNull($this->gen->generate('CZK', 1000.0, '12345', []));
    }
}
