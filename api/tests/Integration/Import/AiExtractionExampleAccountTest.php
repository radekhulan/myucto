<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Service\Import\AiPdfExtractor;
use MyInvoice\Service\Import\AiPromptExampleAccount;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Doklad bez bankovního spojení: AI vrátila účet z příkladu v promptu. Takový účet se do
 * dokladu nesmí dostat (QR platba by šla cizímu příjemci), doklad dostane varování.
 * Zahraniční dodavatel s českým účtem z AI se jen označí k ověření.
 */
#[Group('integration')]
final class AiExtractionExampleAccountTest extends StockTestCase
{
    public function testFormerPromptExampleAccountIsDroppedWithWarning(): void
    {
        $sid = $this->createSupplier();
        $vendor = $this->client($sid, 'Fixture dodavatel bez účtu');
        $id = $this->createDraft($sid, $vendor, [
            'bank_account' => '19-2000145399/0800', 'iban' => 'CZ65 0800 0000 1920 0014 5399', 'variable_symbol' => '2026001',
        ]);

        $row = $this->row($id);
        self::assertNull($row['payment_account_number']);
        self::assertNull($row['payment_bank_code']);
        self::assertNull($row['payment_iban']);
        self::assertSame('2026001', $row['payment_variable_symbol']);
        self::assertStringContainsString(AiPromptExampleAccount::WARNING, (string) $row['extraction_warning']);
    }

    public function testRealAccountIsKeptWithoutWarning(): void
    {
        $sid = $this->createSupplier();
        $vendor = $this->client($sid, 'Fixture dodavatel s účtem');
        $id = $this->createDraft($sid, $vendor, ['bank_account' => '1000000005/0100', 'iban' => null, 'variable_symbol' => null]);

        $row = $this->row($id);
        self::assertSame('1000000005', $row['payment_account_number']);
        self::assertSame('0100', $row['payment_bank_code']);
        self::assertStringNotContainsString(AiPromptExampleAccount::WARNING, (string) $row['extraction_warning']);
        self::assertStringNotContainsString('ze zahraničí', (string) $row['extraction_warning']);
    }

    public function testForeignVendorWithCzechAccountIsFlagged(): void
    {
        $sid = $this->createSupplier();
        $vendor = $this->client($sid, 'Fixture GmbH');
        $de = (int) $this->db->pdo()->query("SELECT id FROM countries WHERE iso2 = 'DE'")->fetchColumn();
        $this->db->pdo()->prepare('UPDATE clients SET country_id = ? WHERE id = ?')->execute([$de, $vendor]);
        $id = $this->createDraft($sid, $vendor, ['bank_account' => '1000000005/0100', 'iban' => null, 'variable_symbol' => null]);

        $row = $this->row($id);
        self::assertSame('1000000005', $row['payment_account_number'], 'Účet zůstává, jen se upozorní.');
        self::assertStringContainsString('Dodavatel je ze zahraničí (DE)', (string) $row['extraction_warning']);
    }

    /** @param array<string,mixed> $payment */
    private function createDraft(int $sid, int $vendor, array $payment): int
    {
        $extractor = $this->container->get(AiPdfExtractor::class);
        return (new \ReflectionMethod($extractor, 'createDraft'))->invoke($extractor, [
            'document_kind' => 'invoice', 'vendor_invoice_number' => 'FIXTURE-ACC-' . $vendor,
            'currency' => 'CZK', 'issue_date' => '2026-08-31', 'tax_date' => '2026-08-31', 'due_date' => '2026-09-15',
            'items' => [['description' => 'Služba', 'quantity' => 1, 'unit_price_without_vat' => 1000, 'vat_rate' => 21]],
            'total_without_vat' => 1000.0, 'total_with_vat' => 1210.0, 'unit_prices_include_vat' => false,
            'payment' => $payment,
        ], $sid, $this->userId, $vendor, true);
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT payment_account_number, payment_bank_code, payment_iban, payment_variable_symbol, extraction_warning
               FROM purchase_invoices WHERE id = ?'
        );
        $stmt->execute([$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }
}
