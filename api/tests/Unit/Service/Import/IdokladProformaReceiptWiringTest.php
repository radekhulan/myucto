<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use MyInvoice\Service\Import\IdokladImportService;
use PHPUnit\Framework\TestCase;

/**
 * Import proforem (ProformaInvoices) a prodejek (SalesReceipts) z iDokladu.
 *
 * ID proforem a prodejek se v iDokladu kryje s ID faktur, ale `invoices` má unikát
 * `(supplier_id, idoklad_id)`. Proto se ukládají s posunem; tenhle test hlídá, že se
 * posuny nekryjí navzájem ani s reálným rozsahem ID faktur a že neuhrazené vystavení
 * je opt-in (dobropisy dál volají metodu bez příznaku).
 */
final class IdokladProformaReceiptWiringTest extends TestCase
{
    public function testIdOffsetsDoNotCollideWithEachOtherNorWithInvoiceIds(): void
    {
        $ref = new \ReflectionClass(IdokladImportService::class);
        $proforma = $ref->getReflectionConstant('PROFORMA_ID_OFFSET')?->getValue();
        $receipt  = $ref->getReflectionConstant('RECEIPT_ID_OFFSET')?->getValue();
        $cash     = $ref->getReflectionConstant('CASH_SALES_CLIENT_IDOKLAD_ID')?->getValue();

        self::assertIsInt($proforma);
        self::assertIsInt($receipt);
        self::assertIsInt($cash);
        // ID z iDokladu jsou řádu miliónů; posun musí být o řády výš a pásma se nesmí překrývat.
        self::assertGreaterThanOrEqual(1_000_000_000, $proforma);
        self::assertGreaterThanOrEqual($proforma + 1_000_000_000, $receipt);
        // Anonymní karta je v tabulce klientů; její pevné ID musí ležet daleko nad reálnými ID kontaktů.
        self::assertGreaterThanOrEqual(100_000_000_000, $cash);
    }

    public function testIssuingUnpaidDocumentIsOptIn(): void
    {
        $param = (new \ReflectionMethod(IdokladImportService::class, 'applyIssuedPaymentState'))
            ->getParameters();
        $last = end($param);

        self::assertSame('issueUnpaid', $last->getName());
        self::assertTrue($last->isDefaultValueAvailable());
        self::assertFalse($last->getDefaultValue(), 'Dobropisy volají metodu bez příznaku a nesmí se vystavovat.');
    }

    public function testPaymentMethodIsDerivedFromIdokladPaymentOption(): void
    {
        self::assertSame('card', IdokladImportService::paymentMethodFromLabel('Platba kartou'));
        self::assertSame('cash', IdokladImportService::paymentMethodFromLabel('Hotově'));
        self::assertSame('bank_transfer', IdokladImportService::paymentMethodFromLabel('Převodem'));
        self::assertSame('other', IdokladImportService::paymentMethodFromLabel('Dobírka'));
        self::assertSame('other', IdokladImportService::paymentMethodFromLabel(''));
    }
}
