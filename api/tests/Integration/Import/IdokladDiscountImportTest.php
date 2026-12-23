<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Repository\InvoiceRepository;
use PHPUnit\Framework\Attributes\Group;

/** Sleva na celý doklad a dokončení dobropisu po přerušeném importu. Syntetická data. */
#[Group('integration')]
final class IdokladDiscountImportTest extends IdokladImportTestCase
{
    /**
     * Sleva 25 % na doklad, částky `Prices` už po slevě: dvě sazby, u druhého řádku
     * souběžně položková sleva (je v jeho Prices taky) a jeden řádek jen s cenou s DPH.
     *
     * @return list<array<string,mixed>>
     */
    private static function discountedLines(): array
    {
        $onlyWithVat = self::line('Jen s DPH', 1.0, 75.0);
        unset($onlyWithVat['Prices']['TotalWithoutVat'], $onlyWithVat['Prices']['TotalVat']);

        return [
            self::line('Zboží 21 %', 2.0, 150.0),
            self::line('Kniha 12 %', 1.0, 67.5, 12.0) + ['DiscountPercentage' => 10.0],
            $onlyWithVat,
        ];
    }

    private const DISCOUNT = ['DiscountType' => 3, 'DiscountPercentage' => 25.0];

    public function testIssuedInvoiceTotalsMatchSourceAndDiscountIsAppliedOnce(): void
    {
        $this->api['IssuedInvoices'] = [self::document(1, '2026001', self::discountedLines(), self::DISCOUNT)];

        $log = $this->runImport(['include_issued' => true]);

        self::assertCount(1, $this->rows('invoices'), $log);
        [$invoice] = $this->rows('invoices');
        // 150 + 67,50 + 75 = 292,50; DPH 31,50 + 8,10 + 15,75 = 55,35
        self::assertSame('292.50', $invoice['total_without_vat']);
        self::assertSame('347.85', $invoice['total_with_vat']);
    }

    public function testReceivedInvoiceTotalsMatchSourceAndDiscountIsAppliedOnce(): void
    {
        $this->api['ReceivedInvoices'] = [
            self::document(2, 'PF1', self::discountedLines(), self::DISCOUNT + ['ReceivedDocumentNumber' => 'DOD-1']),
        ];

        $this->runImport(['include_received' => true]);

        [$invoice] = $this->rows('purchase_invoices');
        self::assertSame('292.50', $invoice['total_without_vat']);
        self::assertSame('347.85', $invoice['total_with_vat']);
    }

    public function testLineWithoutDiscountedPriceFailsInsteadOfImportingFullPrice(): void
    {
        $line = self::line('Bez ceny po slevě', 1.0, 75.0);
        $line['Prices'] = ['UnitPrice' => 121.0];
        $items = [self::line('Úplný', 1.0, 100.0), $line];
        $this->api['IssuedInvoices'] = [self::document(3, '2026003', $items, self::DISCOUNT)];
        $this->api['ReceivedInvoices'] = [self::document(4, 'PF4', $items, self::DISCOUNT)];

        $log = $this->runImport(['include_issued' => true, 'include_received' => true]);

        self::assertStringContainsString('Vydaná #3: Řádek 2 „Bez ceny po slevě"', $log);
        self::assertStringContainsString('Přijatá #4: Řádek 2 „Bez ceny po slevě"', $log);
        self::assertSame([], $this->rows('invoices'));
        self::assertSame([], $this->rows('purchase_invoices'));
    }

    /** Stav po pádu starší verze: koncept s `idoklad_id` a chyba v logu úlohy. */
    private function crashedCreditNote(float $storedPrice): int
    {
        $id = $this->invoiceDraft($this->supplierId, $this->clientId, 'credit_note', ['issue_date' => '2026-03-05', 'due_date' => '2026-03-19', 'varsymbol' => 'D2026001']);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE invoices SET idoklad_id = 50 WHERE id = ?')->execute([$id]);
        $this->container->get(InvoiceRepository::class)->replaceItems($id, [[
            'description' => 'Vratka', 'quantity' => -1.0, 'unit' => 'ks', 'unit_price_without_vat' => $storedPrice,
            'vat_rate_id' => $this->vatRateId, 'order_index' => 0,
        ]]);
        $pdo->prepare(
            'INSERT INTO import_jobs (supplier_id, source, status, log_text, created_by) VALUES (?, "idoklad", "completed", ?, ?)'
        )->execute([$this->supplierId, "[10:00:00] Dobropis #50: Too few arguments to function x()\n", $this->userId]);

        $this->api['CreditNotes'] = [self::document(50, 'D2026001', [self::line('Vratka', -1.0, -100.0)], [
            'PaymentStatus' => 1, 'DateOfPayment' => '2026-03-10',
        ])];
        return $id;
    }

    public function testRepeatedImportFinishesCrashedCreditNoteOnceWithoutDuplicate(): void
    {
        $id = $this->crashedCreditNote(100.0);

        $first = $this->runImport(['include_issued' => true]);
        $second = $this->runImport(['include_issued' => true]);

        $invoices = $this->rows('invoices');
        self::assertCount(1, $invoices);
        self::assertSame($id, (int) $invoices[0]['id']);
        self::assertSame('paid', $invoices[0]['status']);
        self::assertSame('2026-03-10', substr((string) $invoices[0]['paid_at'], 0, 10));
        self::assertSame('-121.00', $invoices[0]['total_with_vat']);
        self::assertStringContainsString('dokončen koncept', $first);
        self::assertStringNotContainsString('dokončen koncept', $second);
    }

    public function testEditedDescriptionPreventsAutomaticCompletion(): void
    {
        $id = $this->crashedCreditNote(100.0);
        $this->db->pdo()->prepare('UPDATE invoice_items SET description = ? WHERE invoice_id = ?')->execute(['Ruční oprava', $id]);
        $log = $this->runImport(['include_issued' => true]);
        self::assertStringContainsString('ponechán beze změny', $log);
        self::assertSame('draft', $this->rows('invoices')[0]['status']);
    }

    public function testManuallyChangedCrashedCreditNoteIsNotOverwritten(): void
    {
        $this->crashedCreditNote(80.0);

        $log = $this->runImport(['include_issued' => true]);

        [$invoice] = $this->rows('invoices');
        self::assertSame('draft', $invoice['status']);
        self::assertStringContainsString('ponechán beze změny', $log);
        $price = $this->db->pdo()->query("SELECT unit_price_without_vat FROM invoice_items WHERE invoice_id = {$invoice['id']}")->fetchColumn();
        self::assertEqualsWithDelta(80.0, (float) $price, 0.001);
    }
}
