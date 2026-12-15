<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Service\Import\AiPdfExtractor;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Účtenka s cenami s DPH a jednosazbovou rekapitulací: řádky se dřív porovnaly
 * (brutto) s netto základem, neseděly, a celá účtenka se sloučila do jednoho řádku
 * „1 ks × základ" s popisem první položky. Řádky musí zůstat, rekapitulaci připne seeder.
 */
#[Group('integration')]
final class AiExtractionReceiptLinesTest extends StockTestCase
{
    /** 5 položek po 21 %: brutto 121 + 242 + 60,50 + 96,80 + 84,70 = 605,00, základ 500, DPH 105. */
    private const FIVE_LINES = [
        ['description' => 'Káva', 'quantity' => 1, 'unit_price_without_vat' => 121.00, 'vat_rate' => 21],
        ['description' => 'Čaj', 'quantity' => 2, 'unit_price_without_vat' => 121.00, 'vat_rate' => 21],
        ['description' => 'Voda', 'quantity' => 1, 'unit_price_without_vat' => 60.50, 'vat_rate' => 21],
        ['description' => 'Sušenky', 'quantity' => 4, 'unit_price_without_vat' => 24.20, 'vat_rate' => 21],
        ['description' => 'Ovoce', 'quantity' => 1, 'unit_price_without_vat' => 84.70, 'vat_rate' => 21],
    ];

    public function testReceiptWithGrossLinesKeepsAllLines(): void
    {
        $id = $this->createDraft('receipt', self::FIVE_LINES, [
            'total_without_vat' => 500.00, 'total_with_vat' => 605.00,
            'vat_recap' => [['rate' => 21, 'base' => 500.00, 'vat' => 105.00]],
        ]);

        $inv = $this->invoice($id);
        self::assertSame(['Káva', 'Čaj', 'Voda', 'Sušenky', 'Ovoce'], array_column($this->items($id), 'description'));
        self::assertSame(1, (int) $inv['prices_include_vat']);
        self::assertEqualsWithDelta(605.00, (float) $inv['total_with_vat'], 0.001);
        self::assertEqualsWithDelta(500.00, (float) $inv['total_without_vat'], 0.001);
    }

    /** Stejné řádky s explicitním příznakem cen s DPH na faktuře (ne účtence). */
    public function testInvoiceFlaggedGrossKeepsAllLines(): void
    {
        $id = $this->createDraft('invoice', self::FIVE_LINES, [
            'unit_prices_include_vat' => true,
            'total_without_vat' => 500.00, 'total_with_vat' => 605.00,
            'vat_recap' => [['rate' => 21, 'base' => 500.00, 'vat' => 105.00]],
        ]);

        self::assertCount(5, $this->items($id));
    }

    /** Vícesazbová účtenka se neslučovala ani dřív a řádky zůstávají. */
    public function testMultiRateReceiptKeepsLines(): void
    {
        $id = $this->createDraft('receipt', [
            ['description' => 'Pečivo', 'quantity' => 1, 'unit_price_without_vat' => 112.00, 'vat_rate' => 12],
            ['description' => 'Drogerie', 'quantity' => 1, 'unit_price_without_vat' => 121.00, 'vat_rate' => 21],
            ['description' => 'Mléko', 'quantity' => 2, 'unit_price_without_vat' => 28.00, 'vat_rate' => 12],
        ], [
            'total_without_vat' => 250.00, 'total_with_vat' => 289.00,
            'vat_recap' => [['rate' => 12, 'base' => 150.00, 'vat' => 18.00], ['rate' => 21, 'base' => 100.00, 'vat' => 21.00]],
        ]);

        self::assertSame(['Pečivo', 'Drogerie', 'Mléko'], array_column($this->items($id), 'description'));
        self::assertEqualsWithDelta(289.00, (float) $this->invoice($id)['total_with_vat'], 0.001);
    }

    public function testFiveGrossLinesMatchSingleRateRecap(): void
    {
        $items = array_map(static fn (array $l): array => $l + ['vat_rate_id' => 1], self::FIVE_LINES);
        $data = ['currency' => 'CZK', 'total_without_vat' => 500.00, 'total_with_vat' => 605.00,
            'vat_recap' => [['rate' => 21, 'base' => 500.00, 'vat' => 105.00]]];

        self::assertTrue(AiPdfExtractor::linesAreGrossSingleRate($items, $data, false));
    }

    /**
     * @param list<array<string,mixed>> $items
     * @param array<string,mixed>       $extra
     */
    private function createDraft(string $kind, array $items, array $extra): int
    {
        $sid = $this->createSupplier();
        $vendor = $this->client($sid, 'Fixture prodejna');
        $extractor = $this->container->get(AiPdfExtractor::class);
        return (new \ReflectionMethod($extractor, 'createDraft'))->invoke($extractor, [
            'document_kind' => $kind, 'vendor_invoice_number' => 'FIXTURE-RCPT-' . $kind . count($items),
            'currency' => 'CZK', 'issue_date' => '2026-08-31', 'tax_date' => '2026-08-31', 'due_date' => '2026-08-31',
            'items' => $items,
        ] + $extra, $sid, $this->userId, $vendor, true);
    }

    /** @return array<string,mixed> */
    private function invoice(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT prices_include_vat, total_without_vat, total_with_vat FROM purchase_invoices WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    private function items(int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT description FROM purchase_invoice_items WHERE purchase_invoice_id = ? ORDER BY order_index');
        $stmt->execute([$invoiceId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
