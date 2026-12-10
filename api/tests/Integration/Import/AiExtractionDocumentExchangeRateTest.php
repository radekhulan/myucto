<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Service\Import\AiPdfExtractor;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Tuzemský doklad s DPH v cizí měně převezme kurz uvedený dodavatelem, aby daň v Kč seděla s dokladem. */
#[Group('integration')]
final class AiExtractionDocumentExchangeRateTest extends StockTestCase
{
    public function testDomesticVatInvoiceKeepsDocumentRate(): void
    {
        $row = $this->draft('CZ', ['exchange_rate' => 24.461]);

        self::assertSame('24.461000', $row['exchange_rate']);
        self::assertSame('import', $row['exchange_rate_source']);
        self::assertSame('2026-11-24', $row['exchange_rate_date']);
    }

    public function testEuInvoiceWithoutVatIgnoresDocumentRate(): void
    {
        $row = $this->draft('DE', [
            'exchange_rate' => 24.461, 'total_with_vat' => 765, 'vat_recap' => [],
            'items' => [['description' => 'Fixture díl', 'quantity' => 1, 'unit' => 'ks', 'unit_price_without_vat' => 765, 'vat_rate' => 0]],
        ]);

        self::assertNotSame('24.461000', $row['exchange_rate']);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array{exchange_rate:?string, exchange_rate_source:?string, exchange_rate_date:?string}
     */
    private function draft(string $vendorCountry, array $overrides): array
    {
        $sid = $this->createSupplier();
        $vendor = $this->client($sid, 'Fixture dodavatel dílů');
        $this->db->pdo()
            ->prepare('UPDATE clients SET country_id = (SELECT id FROM countries WHERE iso2 = ? LIMIT 1), is_vendor = 1 WHERE id = ? AND supplier_id = ?')
            ->execute([$vendorCountry, $vendor, $sid]);
        $extractor = $this->container->get(AiPdfExtractor::class);
        $id = (new \ReflectionMethod($extractor, 'createDraft'))->invoke($extractor, array_merge([
            'document_kind' => 'invoice', 'vendor_invoice_number' => 'FIXTURE-KURZ', 'supply_nature' => 'goods',
            'currency' => 'EUR', 'issue_date' => '2026-11-24', 'tax_date' => '2026-11-24', 'delivery_date' => null,
            'due_date' => '2027-01-08',
            'items' => [['description' => 'Fixture díl', 'quantity' => 1, 'unit' => 'ks', 'unit_price_without_vat' => 765, 'vat_rate' => 21]],
            'total_without_vat' => 765, 'total_with_vat' => 925.65, 'unit_prices_include_vat' => false,
            'vat_recap' => [['rate' => 21, 'base' => 765, 'vat' => 160.65]],
        ], $overrides), $sid, $this->userId, $vendor, true);
        $query = $this->db->pdo()->prepare('SELECT exchange_rate, exchange_rate_source, exchange_rate_date FROM purchase_invoices WHERE id = ? AND supplier_id = ?');
        $query->execute([$id, $sid]);

        return $query->fetch(\PDO::FETCH_ASSOC);
    }
}
