<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\TaxEvidence;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * #555: přijatá faktura za leasing s osobní částí v řádkovém rozpisu (podnikatelská část
 * 4 868,67, osobní 1 217,17 bez nároku na odpočet a mimo výdaje). Do daňových výdajů
 * peněžního deníku smí jít jen podnikatelská část, osobní je nedaňový výdaj, ať úhradu
 * zařadí deník sám, uživatel ručně, nebo bankovní pravidlo. Dřív ruční a pravidlové
 * zařazení „daňový výdaj“ rozpis přeskočilo a vzalo celou úhradu (u plátce celý základ).
 */
#[Group('integration')]
final class CashJournalPersonalAllocationTest extends CashJournalTestCase
{
    private const GROSS = 6085.84;
    private const BUSINESS = 4868.67;
    private const PERSONAL = 1217.17;

    /** @return iterable<string, array{string, ?string}> */
    public static function paymentPaths(): iterable
    {
        yield 'banka, automaticky' => ['bank', null];
        yield 'banka, ručně daňový výdaj' => ['bank', 'manual'];
        yield 'banka, bankovní pravidlo' => ['bank', 'rule'];
        yield 'pokladna, automaticky' => ['cash', null];
        yield 'pokladna, ručně daňový výdaj' => ['cash', 'manual'];
    }

    #[DataProvider('paymentPaths')]
    public function testOnlyBusinessPartIsTaxExpenseForNonPayer(string $source, ?string $override): void
    {
        $id = $this->pay($this->leasing(false), $source, self::GROSS, $override);

        $result = $this->fullYear($this->supplierId, false);

        self::assertEqualsWithDelta(self::BUSINESS, $result['totals']['vydaj_danovy'], 0.001);
        self::assertEqualsWithDelta(self::PERSONAL, $result['totals']['vydaj_nedanovy'], 0.001);
        $row = $this->row($result, $source, $id);
        self::assertSame('expense_taxable', $row['bucket']);
        self::assertEqualsWithDelta(self::BUSINESS, $row['base'], 0.001);
        self::assertEqualsWithDelta(self::PERSONAL, $row['vat'], 0.001);
    }

    /** Plátce: daňovým výdajem je jen základ podnikatelské části, její DPH se odpočte. */
    #[DataProvider('paymentPaths')]
    public function testOnlyBusinessBaseIsTaxExpenseForVatPayer(string $source, ?string $override): void
    {
        $this->pay($this->leasing(true), $source, self::GROSS, $override);

        $result = $this->fullYear($this->supplierId, true);

        self::assertEqualsWithDelta(4023.69, $result['totals']['vydaj_danovy'], 0.001);
        self::assertEqualsWithDelta(self::GROSS - 4023.69, $result['totals']['vydaj_nedanovy'], 0.001);
    }

    /** Částečná úhrada nese poměrnou část obou částí rozpisu. */
    #[DataProvider('paymentPaths')]
    public function testPartialPaymentIsSplitProportionally(string $source, ?string $override): void
    {
        $this->pay($this->leasing(false), $source, 3000.0, $override);

        $result = $this->fullYear($this->supplierId, false);

        $taxable = round(3000.0 * self::BUSINESS / self::GROSS, 2);
        self::assertEqualsWithDelta($taxable, $result['totals']['vydaj_danovy'], 0.001);
        self::assertEqualsWithDelta(3000.0 - $taxable, $result['totals']['vydaj_nedanovy'], 0.001);
    }

    public function testManuallyPaidInvoiceCountsOnlyBusinessPart(): void
    {
        $invoice = $this->leasing(false);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?")
            ->execute([self::YEAR . '-06-20', $invoice]);

        $result = $this->fullYear($this->supplierId, false);

        self::assertEqualsWithDelta(self::BUSINESS, $result['totals']['vydaj_danovy'], 0.001);
        self::assertEqualsWithDelta(self::PERSONAL, $result['totals']['vydaj_nedanovy'], 0.001);
    }

    /** Faktura bez rozpisu se při ručním zařazení dělí dál jen poměrem DPH dokladu. */
    public function testManualClassificationWithoutAllocationsKeepsVatProration(): void
    {
        $invoice = $this->purchaseInvoice($this->supplierId, ['without' => 1000.0, 'with' => 1210.0]);
        $this->pay($invoice, 'bank', 1210.0, 'manual');

        $result = $this->fullYear($this->supplierId, true);

        self::assertEqualsWithDelta(1000.0, $result['totals']['vydaj_danovy'], 0.001);
    }

    private function leasing(bool $vatPayer): int
    {
        $deduction = $vatPayer ? 'full' : 'none';
        $invoice = $this->purchaseInvoice($this->supplierId, [
            'without' => 5029.62, 'with' => self::GROSS, 'vat_deduction' => $deduction,
            'vat_deduction_percent' => $vatPayer ? 100 : 0,
        ]);
        $insert = $this->db->pdo()->prepare(
            "INSERT INTO purchase_invoice_vat_allocations
                (supplier_id, purchase_invoice_id, description, usage_type, vat_rate, base_amount, vat_amount, total_amount,
                 vat_deduction, vat_deduction_percent, tax_treatment, account_code, order_index)
             VALUES (?, ?, ?, ?, 21.00, ?, ?, ?, ?, ?, ?, NULL, ?)"
        );
        $insert->execute([$this->supplierId, $invoice, 'Podnikatelská část', 'business', 4023.69, 844.98, self::BUSINESS,
            $deduction, $vatPayer ? 100 : 0, 'deductible', 0]);
        $insert->execute([$this->supplierId, $invoice, 'Osobní spotřeba', 'personal', 1005.93, 211.24, self::PERSONAL,
            'none', 0, 'not_expense', 1]);
        return $invoice;
    }

    private function pay(int $invoice, string $source, float $amount, ?string $override): int
    {
        if ($source === 'cash') {
            $id = $this->cashDoc('out', 'purchase_payment', $amount, ['purchase_invoice_id' => $invoice]);
        } else {
            $id = $this->bankTx($this->statement($this->supplierId, $this->accountA), -$amount, ['match_status' => 'manual']);
            $this->paymentMatch($this->supplierId, $id, $invoice, $amount);
        }
        if ($override !== null) {
            $this->classifyOverride($this->supplierId, $source, $id, 'expense_taxable');
            if ($override === 'rule') {
                $this->db->pdo()->prepare(
                    'UPDATE de_movement_classification SET from_bank_rule = 1 WHERE supplier_id = ? AND bank_transaction_id = ?'
                )->execute([$this->supplierId, $id]);
            }
        }
        return $id;
    }

    /** @return array<string,mixed> */
    private function row(array $result, string $sourceType, int $sourceId): array
    {
        foreach ($result['rows'] as $row) {
            if ($row['source_type'] === $sourceType && $row['source_id'] === $sourceId) {
                return $row;
            }
        }
        self::fail("Řádek {$sourceType}#{$sourceId} v deníku chybí.");
    }
}
