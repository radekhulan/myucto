<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Migration\Shared;

use MyInvoice\Service\Migration\Premier\InvoiceImporter as PremierInvoiceImporter;
use MyInvoice\Service\Migration\Shared\MigratedPurchaseDocument;
use PHPUnit\Framework\TestCase;

/**
 * Účet dodavatele z převodu (POHODA, PREMIER) delší než `purchase_invoices.payment_account_number`
 * (34) nebo `payment_bank_code` (10) se nezkracuje, nepřevezme se. Dřív PREMIER pustil číslo
 * účtu až o 40 znacích a zápis dokladu skončil chybou databáze 1406.
 */
final class MigratedPaymentIdentifierTest extends TestCase
{
    public function testIdentifierLongerThanColumnIsDroppedNotCut(): void
    {
        self::assertSame('19-2000145399', MigratedPurchaseDocument::paymentIdentifier(' 19-2000145399 ', MigratedPurchaseDocument::PAYMENT_ACCOUNT_LENGTH));
        self::assertNull(MigratedPurchaseDocument::paymentIdentifier(str_repeat('1', 35), MigratedPurchaseDocument::PAYMENT_ACCOUNT_LENGTH));
        self::assertNull(MigratedPurchaseDocument::paymentIdentifier('01000000000', MigratedPurchaseDocument::PAYMENT_BANK_CODE_LENGTH));
        self::assertNull(MigratedPurchaseDocument::paymentIdentifier('', MigratedPurchaseDocument::PAYMENT_BANK_CODE_LENGTH));
    }

    public function testPremierAccountFitsColumn(): void
    {
        $bankAccount = new \ReflectionMethod(PremierInvoiceImporter::class, 'bankAccount');

        self::assertSame(['19-2000145399', '0800'], $bankAccount->invoke(null, '19-2000145399/0800'));
        self::assertSame([null, null], $bankAccount->invoke(null, str_repeat('1', 38) . '/0800'));
        self::assertSame(['CZ6508000000192000145399', null], $bankAccount->invoke(null, 'CZ65 0800 0000 1920 0014 5399'));
    }
}
