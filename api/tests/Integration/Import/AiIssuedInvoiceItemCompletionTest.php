<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Service\Import\AiIssuedInvoiceExtractor;
use MyInvoice\Service\Import\LlmGatewayInterface;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Řádek vydané faktury bez množství („Fakturujeme Vám úklidové práce … 2 790,00 Kč“): AI
 * množství často vynechá. Doklad se dřív odmítl jako `ai_invalid` a dávka ukázala jen
 * „failed“, přestože ho jde založit s množstvím 1.
 */
#[Group('integration')]
final class AiIssuedInvoiceItemCompletionTest extends StockTestCase
{
    private const SELLER = ['company_name' => 'Zkušební prodejce s.r.o.', 'ic' => '12345679', 'dic' => 'CZ12345679'];
    private const BUYER = ['company_name' => 'Zkušební odběratel s.r.o.', 'ic' => '25596641', 'dic' => 'CZ25596641'];

    private int $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->supplierId = $this->createSupplier();
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET company_name = ?, ic = ?, dic = ? WHERE id = ?')
            ->execute([...array_values(self::SELLER), $this->supplierId]);
        $pdo->prepare('INSERT IGNORE INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer, is_identified)
            VALUES (?, \'1900-01-01\', 1, 0)')->execute([$this->supplierId]);
    }

    public function testItemWithoutQuantityIsCreatedWithQuantityOneAndLineTotalPrice(): void
    {
        $out = $this->extract([
            ['description' => 'Úklidové práce', 'unit_price_without_vat' => 2790, 'vat_rate' => 21],
            ['description' => 'Úklidové prostředky', 'quantity' => null, 'unit_price_without_vat' => null,
                'line_total_without_vat' => 300, 'vat_rate' => 21],
        ]);

        self::assertTrue($out['ok'], $out['error'] ?? '');
        $stmt = $this->db->pdo()->prepare('SELECT quantity, unit_price_without_vat FROM invoice_items WHERE invoice_id = ? ORDER BY order_index');
        $stmt->execute([$out['invoice_id']]);
        $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
        self::assertEqualsWithDelta(1.0, (float) $rows[0][0], 0.0001);
        self::assertEqualsWithDelta(2790.0, (float) $rows[0][1], 0.0001);
        self::assertEqualsWithDelta(1.0, (float) $rows[1][0], 0.0001);
        self::assertEqualsWithDelta(300.0, (float) $rows[1][1], 0.0001);
    }

    /** Položka bez ceny i řádkové částky: koncept vznikne s cenou 0 a upozorněním, doklad se neodmítne. */
    public function testItemWithoutPriceIsCreatedWithWarning(): void
    {
        $out = $this->extract([
            ['description' => 'Úklidové práce', 'quantity' => 1, 'unit_price_without_vat' => 1000, 'vat_rate' => 21],
            ['description' => null, 'quantity' => 1, 'vat_rate' => 21],
        ]);

        self::assertTrue($out['ok'], $out['error'] ?? '');
        $warnings = implode(' | ', $out['warnings'] ?? []);
        self::assertStringContainsString('Položka 2 nemá na dokladu čitelný popis', $warnings);
        self::assertStringContainsString('Položka 2 nemá na dokladu čitelnou cenu', $warnings);
    }

    /** Bez položek, ale s celkovou částkou: jedna položka s částkou a upozornění; bez měny měna firmy. */
    public function testMissingItemsAndCurrencyAreCompletedWithWarnings(): void
    {
        $out = $this->extract([], ['currency' => null, 'total_without_vat' => 4800, 'vat_recap' => [['rate' => 21, 'base' => 4800, 'vat' => 1008]]]);

        self::assertTrue($out['ok'], $out['error'] ?? '');
        $stmt = $this->db->pdo()->prepare('SELECT quantity, unit_price_without_vat FROM invoice_items WHERE invoice_id = ?');
        $stmt->execute([$out['invoice_id']]);
        $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
        self::assertCount(1, $rows);
        self::assertEqualsWithDelta(4800.0, (float) $rows[0][1], 0.0001);
        $warnings = implode(' | ', $out['warnings'] ?? []);
        self::assertStringContainsString('nepřečetla položky', $warnings);
        self::assertStringContainsString('nenašli měnu', $warnings);
    }

    /** Výstup bez jediné částky je slabé vytěžení: odmítne se dál, ať nevznikne prázdný koncept. */
    public function testExtractionWithoutAnyAmountIsStillRejected(): void
    {
        $out = $this->extract([]);

        self::assertFalse($out['ok']);
        self::assertSame('ai_invalid', $out['source']);
    }

    /**
     * Doklad bez data vystavení (jen „Den odeslání faktury“, DUZP a splatnost): AI datum
     * nevrátí. Dřív `ai_invalid`, teď datum vystavení z DUZP a varování ke kontrole.
     */
    public function testMissingIssueDateTakesTaxDateWithWarning(): void
    {
        $out = $this->extract([['description' => 'Úklidové práce', 'quantity' => 1, 'unit_price_without_vat' => 4800, 'vat_rate' => 21]],
            ['issue_date' => null]);

        self::assertTrue($out['ok'], $out['error'] ?? '');
        $stmt = $this->db->pdo()->prepare('SELECT issue_date, tax_date FROM invoices WHERE id = ?');
        $stmt->execute([$out['invoice_id']]);
        self::assertSame(['2026-11-12', '2026-11-12'], array_values($stmt->fetch(\PDO::FETCH_NUM)));
        self::assertNotEmpty(array_filter($out['warnings'] ?? [], static fn (string $w): bool => str_contains($w, 'datum vystavení')));
    }

    /**
     * @param list<array<string,mixed>> $items
     * @param array<string,mixed> $overrides
     */
    private function extract(array $items, array $overrides = []): array
    {
        $gateway = $this->createStub(LlmGatewayInterface::class);
        $gateway->method('extractInvoice')->willReturn(['ok' => true, 'data' => array_replace([
            'vendor' => self::SELLER,
            'customer' => self::BUYER,
            'vendor_invoice_number' => '26379',
            'issue_date' => '2026-11-19',
            'tax_date' => '2026-11-12',
            'currency' => 'CZK',
            'items' => $items,
        ], $overrides)]);
        $this->container->set(LlmGatewayInterface::class, $gateway);

        return $this->container->get(AiIssuedInvoiceExtractor::class)->extractAndCreate($this->supplierId, $this->userId, "%PDF-1.4\n%%EOF");
    }
}
