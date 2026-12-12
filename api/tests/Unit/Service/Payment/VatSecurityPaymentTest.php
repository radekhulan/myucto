<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Payment;

use MyInvoice\Service\Payment\VatRegistryAccountCheck;
use MyInvoice\Service\Payment\VatSecurityPayment;
use PHPUnit\Framework\TestCase;

final class VatSecurityPaymentTest extends TestCase
{
    public function testFullDomesticInvoiceProducesBothAmountsWithExactPaymentReferences(): void
    {
        $result = VatSecurityPayment::prepare($this->invoice(), ['office_code' => '451', 'dic' => 'CZ12345678'], 1210.20, 'CZ87654321');

        self::assertNotNull($result);
        self::assertSame(1000.20, $result['supplier_amount']);
        self::assertEquals(210, $result['tax_item']['amount']);
        self::assertSame('80039-77628031', $result['tax_item']['payee_account_number']);
        self::assertSame('0710', $result['tax_item']['payee_bank_code']);
        self::assertSame('12345678', $result['tax_item']['variable_symbol']);
        self::assertSame('87654321', $result['tax_item']['specific_symbol']);
        self::assertSame('1148', $result['tax_item']['constant_symbol']);
        self::assertSame('05/12/2026-P', $result['tax_item']['message']);
    }

    public function testPartialPaymentsAndMissingInformationAreRejected(): void
    {
        $check = ['office_code' => '451', 'dic' => 'CZ12345678'];
        foreach ([['paid_amount' => 1], ['advance_paid_amount' => 1], ['tax_date' => '2026-02-31'],
            ['currency' => 'EUR'], ['reverse_charge' => 1], ['status' => 'draft']] as $override) {
            self::assertNull(VatSecurityPayment::prepare($override + $this->invoice(), $check, 1210.20, 'CZ87654321'));
        }
        self::assertNull(VatSecurityPayment::prepare($this->invoice(), $check, 1209.20, 'CZ87654321'));
        self::assertNull(VatSecurityPayment::prepare($this->invoice(), $check, 1210.20, null));
        self::assertNull(VatSecurityPayment::prepare($this->invoice(), ['office_code' => '999'] + $check, 1210.20, 'CZ87654321'));
    }

    public function testUnknownRegistryResultIsDistinctFromUnpublishedAccount(): void
    {
        $payee = ['account_number' => '1000000005', 'bank_code' => '0100'];
        $registry = ['source' => 'fresh', 'found' => true, 'unreliable' => false, 'accounts' => []];

        self::assertSame('not_listed', VatRegistryAccountCheck::status($registry, $payee));
        self::assertSame('na', VatRegistryAccountCheck::status(['source' => 'error'] + $registry, $payee));
        self::assertSame('unreliable', VatRegistryAccountCheck::status(['unreliable' => true] + $registry, []));
        self::assertNull(VatRegistryAccountCheck::dicDigits('SK1234567890'));
    }

    private function invoice(): array
    {
        return [
            'id' => 1, 'currency' => 'CZK', 'document_kind' => 'invoice', 'status' => 'received',
            'tax_date' => '2026-12-05', 'total_vat' => '210.00', 'total_with_vat' => '1210.00',
            'rounding' => '0.20', 'advance_paid_amount' => '0.00', 'paid_amount' => '0.00',
        ];
    }
}
