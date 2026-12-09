<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RoutePermissionMap;
use PHPUnit\Framework\TestCase;

/**
 * Export vydaných faktur v UI volá firemní endpoint `/api/invoices/export`.
 * Ten musí zůstat pod právem `invoices` (čtení) a nesmí spadnout pod
 * superadminský catch-all `/api/admin/*`, jinak účetní i Admin/Admin+
 * dostanou 403. Akce navíc sama kontroluje `utilities.export`.
 */
final class InvoiceExportPermissionContractTest extends TestCase
{
    public function testInvoiceExportIsCompanyScopedNotSuperadmin(): void
    {
        $matched = new RoutePermissionMap()->match('GET', '/api/invoices/export');

        self::assertNotNull($matched);
        self::assertSame('invoices', $matched->key);
        self::assertSame(AccessLevel::READ, $matched->minimum);
    }
}
