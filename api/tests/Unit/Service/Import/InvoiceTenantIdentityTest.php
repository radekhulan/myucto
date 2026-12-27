<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use MyInvoice\Service\Import\InvoiceTenantIdentity;
use MyInvoice\Service\Import\LlmGatewayInterface;
use PHPUnit\Framework\TestCase;

final class InvoiceTenantIdentityTest extends TestCase
{
    public function testMissingCompanyNumberIsNotEvidenceOfConflict(): void
    {
        $company = InvoiceTenantIdentity::fromCompany(null, 'CZ01234567', 'Příklad s.r.o.');
        $header = "Odběratel IČO: 01234567\nBill To: Priklad, spol. s r.o.";
        self::assertNull($company->warning(['dic' => '01234567'], LlmGatewayInterface::TENANT_ROLE_BUYER, $header));
        self::assertTrue($company->conflictsWithHeader($header . "\nOdběratel: Jiná firma s.r.o.", LlmGatewayInterface::TENANT_ROLE_BUYER));
    }

    public function testSameHeaderCheckedInBothDirections(): void
    {
        $company = InvoiceTenantIdentity::fromCompany('01234567', null, 'Příklad s.r.o.');
        $text = "Dodavatel IČO: 01234567\nOdběratel IČO: 12345678";
        self::assertTrue($company->conflictsWithHeader($text, LlmGatewayInterface::TENANT_ROLE_BUYER));
        self::assertFalse($company->conflictsWithHeader($text, LlmGatewayInterface::TENANT_ROLE_VENDOR));
        self::assertFalse($company->conflictsWithHeader(str_repeat('ň', 6000) . "\n" . $text, LlmGatewayInterface::TENANT_ROLE_BUYER));
    }
}
