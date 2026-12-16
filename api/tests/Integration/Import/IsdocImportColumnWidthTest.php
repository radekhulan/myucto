<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Service\Import\ClientResolver;
use MyInvoice\Service\Import\IsdocParser;
use MyInvoice\Service\Import\IsdocToPurchaseInvoiceMapper;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Přijatá faktura z ISDOC s platebními údaji a jednotkou delšími, než pojmou sloupce,
 * se založí místo chyby databáze 1406. Stejný případ jako u AI vytěžení
 * ({@see AiExtractionColumnWidthTest}): reference platby o 24 znacích ve VariableSymbol.
 */
#[Group('integration')]
final class IsdocImportColumnWidthTest extends StockTestCase
{
    public function testOverlongPaymentDetailsAndUnitDoNotBreakImport(): void
    {
        $this->db->pdo()->beginTransaction();
        $supplierId = $this->createSupplier();
        $vendorId = $this->client($supplierId, 'Dodavatel ISDOC šířky');
        $xml = str_replace(
            [
                '<ID>1000000005</ID>',
                '<VariableSymbol>2026100001</VariableSymbol>',
                '<InvoicedQuantity unitCode="ks">2</InvoicedQuantity>',
            ],
            [
                '<ID>1000000005</ID><IBAN>CZ65 0800 0000 1920 0014 5399 0000 0000 0000</IBAN><BIC>GIBACZPXXXXX</BIC>',
                '<VariableSymbol>B12345678901234567890123</VariableSymbol>',
                '<InvoicedQuantity unitCode="balení po dvanácti kusech">2</InvoicedQuantity>',
            ],
            (string) file_get_contents(__DIR__ . '/../../Fixtures/Shoptet/isdoc-faktura.isdoc'),
        );
        $parsed = (new IsdocParser())->parse($xml)['invoices'][0];
        $parsed['varsymbol'] = 'SIR-' . bin2hex(random_bytes(3));

        $resolver = $this->createStub(ClientResolver::class);
        $resolver->method('resolveVendor')->willReturn(['id' => $vendorId, 'created' => false, 'role_added' => false, 'is_vat_payer' => true]);
        $mapped = $this->container->make(IsdocToPurchaseInvoiceMapper::class, ['clientResolver' => $resolver])
            ->map($parsed, $supplierId, $this->userId);

        $stmt = $this->db->pdo()->prepare(
            'SELECT pi.payment_variable_symbol, pi.payment_account_number, pi.payment_iban, pi.payment_bic, pii.unit
               FROM purchase_invoices pi JOIN purchase_invoice_items pii ON pii.purchase_invoice_id = pi.id
              WHERE pi.id = ? ORDER BY pii.order_index LIMIT 1'
        );
        $stmt->execute([(int) $mapped['purchase_invoice_id']]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertNull($row['payment_variable_symbol'], 'reference platby není variabilní symbol');
        self::assertSame('1000000005', $row['payment_account_number']);
        self::assertNull($row['payment_iban']);
        self::assertNull($row['payment_bic']);
        self::assertSame('balení po dvanácti…', $row['unit']);
    }
}
