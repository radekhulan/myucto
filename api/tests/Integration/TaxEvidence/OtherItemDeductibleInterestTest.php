<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\TaxEvidence;

use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Service\Accounting\OtherItemException;
use MyInvoice\Service\Accounting\OtherItemScheduleService;
use MyInvoice\Service\Accounting\OtherItemService;
use MyInvoice\Service\Tax\Return\DpfoReturnDataProvider;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\Attributes\Group;

/**
 * Daňově uznatelná část úroku splátky úvěru v peněžním deníku (#445).
 *
 * Pohyb celý přiřazený k přijatému úvěru s rozdělenou splátkou: jistina a neuznatelná část
 * úroku jsou nedaňový výdaj, zadaná uznatelná část skutečně uhrazeného úroku daňový výdaj.
 * Bez vyplněného údaje zůstává pohyb s úrokem k ručnímu zařazení jako dosud.
 */
#[Group('integration')]
final class OtherItemDeductibleInterestTest extends CashJournalTestCase
{
    private OtherItemService $items;
    private OtherItemScheduleService $schedules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->items = $this->container->get(OtherItemService::class);
        $this->schedules = $this->container->get(OtherItemScheduleService::class);
    }

    /** Příklad z issue: 10 000 jistina, 500,46 úrok, uznatelných 400. */
    public function testFullPaymentSplitsInterestIntoTaxableAndNonTaxable(): void
    {
        $loan = $this->loan(400.0);
        $tx = $this->payment(10500.46, '-03-31');
        $this->items->allocate($this->supplierId, $loan, ['bank_transaction_id' => $tx, 'amount' => 10500.46], $this->userId);

        $journal = $this->fullYear($this->supplierId, false);
        $row = $this->row($journal, 'bank', $tx);
        self::assertFalse($row['unclassified']);
        self::assertSame('expense_taxable', $row['bucket']);
        self::assertSame(400.0, $row['base'], 'Sloupec daňové části ukazuje uznatelný úrok.');
        self::assertSame(['expense_taxable' => 400.0, 'expense_nontax' => 10100.46], $this->alloc($tx));
        self::assertEqualsWithDelta(400.0, (float) $journal['totals']['vydaj_danovy'], 0.001);
        self::assertEqualsWithDelta(10100.46, (float) $journal['totals']['vydaj_nedanovy'], 0.001);
        self::assertEqualsWithDelta(0.0, (float) $journal['totals']['nezarazeno'], 0.001);
        self::assertSame(1, $this->countRows($journal, 'bank', $tx), 'Pohyb je v deníku jednou.');
        self::assertEqualsWithDelta(10000.0, (float) $this->items->get($this->supplierId, $loan)['remaining_amount'], 0.001,
            'Zůstatek úvěru snižuje jen jistina.');

        $paid = $this->allocationId($loan, $tx);
        $this->items->unallocate($this->supplierId, $loan, $paid, $this->userId);
        $row = $this->row($this->fullYear($this->supplierId, false), 'bank', $tx);
        self::assertTrue($row['unclassified'], 'Odpárování zruší odvozené zařazení.');
    }

    /** Bez vyplněného údaje se deník nemění: pohyb s úrokem zůstává nezařazený. */
    public function testWithoutValueStaysUnclassifiedAsBefore(): void
    {
        $loan = $this->loan(null);
        $tx = $this->payment(10500.46, '-03-31');
        $this->items->allocate($this->supplierId, $loan, ['bank_transaction_id' => $tx, 'amount' => 10500.46], $this->userId);

        $journal = $this->fullYear($this->supplierId, false);
        $row = $this->row($journal, 'bank', $tx);
        self::assertTrue($row['unclassified']);
        self::assertSame([], $this->alloc($tx));
        self::assertEqualsWithDelta(0.0, (float) $journal['totals']['vydaj_danovy'], 0.001);
        self::assertEqualsWithDelta(10500.46, (float) $journal['totals']['nezarazeno'], 0.001);
        self::assertNull($this->schedules->installments($this->supplierId, $loan)[0]['deductible_interest_amount']);
    }

    public function testExplicitZeroAndFullInterest(): void
    {
        $zero = $this->loan(0.0);
        $tx = $this->payment(10500.46, '-03-31');
        $this->items->allocate($this->supplierId, $zero, ['bank_transaction_id' => $tx, 'amount' => 10500.46], $this->userId);
        $full = $this->loan(500.46);
        $tx2 = $this->payment(10500.46, '-04-01');
        $this->items->allocate($this->supplierId, $full, ['bank_transaction_id' => $tx2, 'amount' => 10500.46], $this->userId);

        $journal = $this->fullYear($this->supplierId, false);
        $row = $this->row($journal, 'bank', $tx);
        self::assertFalse($row['unclassified'], 'Explicitní nula je vyplněný údaj, ne nevyplněná hodnota.');
        self::assertSame('expense_nontax', $row['bucket']);
        self::assertSame(['expense_nontax' => 10500.46], $this->alloc($tx));
        self::assertSame(['expense_taxable' => 500.46, 'expense_nontax' => 10000.0], $this->alloc($tx2));
        self::assertEqualsWithDelta(500.46, (float) $journal['totals']['vydaj_danovy'], 0.001);
    }

    /** Částečná úhrada: uznatelná část poměrně k uhrazenému úroku, doplatek vyrovná zaokrouhlení. */
    public function testPartialPaymentsAllocateDeductiblePartProportionally(): void
    {
        $loan = $this->loan(400.0);
        $first = $this->payment(250.00, '-03-31');
        $this->items->allocate($this->supplierId, $loan, ['bank_transaction_id' => $first, 'amount' => 250.00], $this->userId);
        $second = $this->payment(10250.46, '-04-15');
        $this->items->allocate($this->supplierId, $loan, ['bank_transaction_id' => $second, 'amount' => 10250.46], $this->userId);

        $journal = $this->fullYear($this->supplierId, false);
        // 400 × 250 / 500,46 = 199,816 → 199,82; doplatek 400 − 199,82.
        self::assertSame(['expense_taxable' => 199.82, 'expense_nontax' => 50.18], $this->alloc($first));
        self::assertSame(['expense_taxable' => 200.18, 'expense_nontax' => 10050.28], $this->alloc($second));
        self::assertEqualsWithDelta(400.0, (float) $journal['totals']['vydaj_danovy'], 0.001);
        self::assertEqualsWithDelta(10100.46, (float) $journal['totals']['vydaj_nedanovy'], 0.001);
    }

    /** Úrok, který připadá i na splátku bez údaje, poplatek nebo pohyb přiřazený jen zčásti: rozhoduje uživatel. */
    public function testIncompleteCasesStayForUserDecision(): void
    {
        $loan = $this->loanWith([
            ['due_on' => self::YEAR . '-03-31', 'principal_amount' => 10000, 'interest_amount' => 500.46, 'fee_amount' => 0, 'deductible_interest_amount' => 400],
            ['due_on' => self::YEAR . '-06-30', 'principal_amount' => 10000, 'interest_amount' => 300, 'fee_amount' => 0],
        ]);
        $spanning = $this->payment(10700.46, '-03-31');
        $this->items->allocate($this->supplierId, $loan, ['bank_transaction_id' => $spanning, 'amount' => 10700.46], $this->userId);

        $withFee = $this->loanWith([
            ['due_on' => self::YEAR . '-03-31', 'principal_amount' => 10000, 'interest_amount' => 500, 'fee_amount' => 50, 'deductible_interest_amount' => 400],
            ['due_on' => self::YEAR . '-06-30', 'principal_amount' => 10000, 'interest_amount' => 300, 'fee_amount' => 0, 'deductible_interest_amount' => 300],
        ]);
        $feeTx = $this->payment(10550.00, '-03-31');
        $this->items->allocate($this->supplierId, $withFee, ['bank_transaction_id' => $feeTx, 'amount' => 10550.00], $this->userId);

        $part = $this->loan(400.0);
        $partTx = $this->payment(11000.00, '-03-31');
        $this->items->allocate($this->supplierId, $part, ['bank_transaction_id' => $partTx, 'amount' => 10500.46], $this->userId);

        $journal = $this->fullYear($this->supplierId, false);
        self::assertTrue($this->row($journal, 'bank', $spanning)['unclassified'], 'Úrok 200 Kč připadá na splátku bez údaje.');
        self::assertTrue($this->row($journal, 'bank', $feeTx)['unclassified'], 'Daňovou povahu poplatku nelze předpokládat.');
        self::assertTrue($this->row($journal, 'bank', $partTx)['unclassified'], 'Pohyb přiřazený jen zčásti.');
        self::assertEqualsWithDelta(0.0, (float) $journal['totals']['vydaj_danovy'], 0.001);
    }

    public function testValueChangesAfterPaymentAndClosedYearIsLocked(): void
    {
        $loan = $this->loan(null);
        $tx = $this->payment(10500.46, '-03-31');
        $this->items->allocate($this->supplierId, $loan, ['bank_transaction_id' => $tx, 'amount' => 10500.46], $this->userId);
        $installments = $this->schedules->installments($this->supplierId, $loan);

        try {
            $this->schedules->setInstallments($this->supplierId, $loan, []);
            self::fail('Kalendář je po úhradě zamčený.');
        } catch (OtherItemException $e) {
            self::assertSame('invalid_status', $e->errorCode);
        }
        $rows = $this->schedules->setDeductibleInterest($this->supplierId, $loan, [
            ['id' => $installments[0]['id'], 'deductible_interest_amount' => '400'],
        ]);
        self::assertSame([400.0, null], array_column($rows, 'deductible_interest_amount'));
        self::assertSame(['expense_taxable' => 400.0, 'expense_nontax' => 10100.46],
            $this->alloc($tx));

        foreach ([['id' => $installments[0]['id'], 'deductible_interest_amount' => 500.47], ['id' => $installments[0]['id'], 'deductible_interest_amount' => -1],
                  ['id' => $installments[0]['id'], 'deductible_interest_amount' => 10.001], ['id' => 999999999, 'deductible_interest_amount' => 1]] as $invalid) {
            try {
                $this->schedules->setDeductibleInterest($this->supplierId, $loan, [$invalid]);
                self::fail('Neplatná hodnota ' . json_encode($invalid));
            } catch (OtherItemException $e) {
                self::assertSame('invalid_deductible_interest', $e->errorCode);
            }
        }

        $this->db->pdo()->prepare("INSERT INTO tax_evidence_closings (supplier_id, year, status) VALUES (?, ?, 'final')")
            ->execute([$this->supplierId, self::YEAR]);
        try {
            $this->schedules->setDeductibleInterest($this->supplierId, $loan, [
                ['id' => $installments[0]['id'], 'deductible_interest_amount' => null],
            ]);
            self::fail('Rok s dokončenou uzávěrkou se nemění.');
        } catch (OtherItemException $e) {
            self::assertSame('closing_final', $e->errorCode);
        }
        self::assertSame(400.0, $this->schedules->installments($this->supplierId, $loan)[0]['deductible_interest_amount']);
        $same = $this->schedules->setDeductibleInterest($this->supplierId, $loan, [
            ['id' => $installments[0]['id'], 'deductible_interest_amount' => 400],
        ]);
        self::assertSame(400.0, $same[0]['deductible_interest_amount'], 'Beze změny hodnoty zámek roku nevadí.');
    }

    public function testInstallmentValidation(): void
    {
        $item = $this->items->create($this->supplierId, [
            'side' => 'payable', 'kind' => 'loan', 'title' => 'Úvěr na automobil',
            'issued_on' => self::YEAR . '-01-10', 'due_on' => self::YEAR . '-06-30', 'amount' => 20000,
        ], $this->userId);
        $id = (int) $item['id'];
        $cases = [
            [['principal_amount' => 10000, 'interest_amount' => 100, 'fee_amount' => 0, 'deductible_interest_amount' => 100.01], ['amount' => 10000]],
            [['amount' => 10000, 'deductible_interest_amount' => 0], ['amount' => 10000]],
        ];
        foreach ($cases as [$first, $second]) {
            try {
                $this->schedules->setInstallments($this->supplierId, $id, [
                    ['due_on' => self::YEAR . '-03-31'] + $first,
                    ['due_on' => self::YEAR . '-06-30'] + $second,
                ]);
                self::fail('Neplatná uznatelná část úroku ' . json_encode($first));
            } catch (OtherItemException $e) {
                self::assertSame('invalid_deductible_interest', $e->errorCode);
            }
        }
        $rows = $this->schedules->setInstallments($this->supplierId, $id, [
            ['due_on' => self::YEAR . '-03-31', 'principal_amount' => 10000, 'interest_amount' => 100, 'fee_amount' => 0, 'deductible_interest_amount' => ''],
            ['due_on' => self::YEAR . '-06-30', 'principal_amount' => 10000, 'interest_amount' => 100, 'fee_amount' => 0, 'deductible_interest_amount' => 0],
        ]);
        self::assertSame([null, 0.0], array_column($rows, 'deductible_interest_amount'));
    }

    /** Uznatelná část úroku vstupuje do výdajů § 7 DPFO, bez údaje se základ nemění. */
    public function testDpfoExpensesIncludeDeductibleInterest(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO tax_constants (year, data) VALUES (?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data)'
        )->execute([self::YEAR, json_encode(TaxConstants::forYear(2025), JSON_THROW_ON_ERROR)]);
        $this->setVatPayer($this->supplierId, false);
        $this->container->get(TaxProfileRepository::class)->upsert($this->supplierId, self::YEAR, [
            'activity_rate' => 60, 'flat_tax_band' => 'none', 'use_actual_expenses' => true,
            'is_secondary' => false, 'activities' => [],
        ]);
        $this->cashDoc('in', 'sale', 500000.0, [], null, self::YEAR . '-03-10');
        $this->cashDoc('out', 'purchase', 100000.0, [], null, self::YEAR . '-04-10');
        $loan = $this->loan(null);
        $tx = $this->payment(10500.46, '-03-31');
        $this->items->allocate($this->supplierId, $loan, ['bank_transaction_id' => $tx, 'amount' => 10500.46], $this->userId);
        $dpfo = $this->container->get(DpfoReturnDataProvider::class);
        $before = (float) $dpfo->gather($this->supplierId, self::YEAR)['s7_expenses'];
        self::assertEqualsWithDelta(100000.0, $before, 0.001, 'Bez údaje je splátka mimo výdaje § 7.');
        $installments = $this->schedules->installments($this->supplierId, $loan);
        $this->schedules->setDeductibleInterest($this->supplierId, $loan, [
            ['id' => $installments[0]['id'], 'deductible_interest_amount' => 400],
        ]);
        $after = (float) $dpfo->gather($this->supplierId, self::YEAR)['s7_expenses'];
        self::assertEqualsWithDelta(400.0, $after - $before, 0.001);
    }

    private function loan(?float $deductible): int
    {
        return $this->loanWith([
            ['due_on' => self::YEAR . '-03-31', 'principal_amount' => 10000, 'interest_amount' => 500.46, 'fee_amount' => 0,
                'deductible_interest_amount' => $deductible],
            ['due_on' => self::YEAR . '-06-30', 'principal_amount' => 10000, 'interest_amount' => 300, 'fee_amount' => 0],
        ]);
    }

    /** @param list<array<string,mixed>> $installments */
    private function loanWith(array $installments): int
    {
        $item = $this->items->create($this->supplierId, [
            'side' => 'payable', 'kind' => 'loan', 'title' => 'Úvěr na automobil',
            'issued_on' => self::YEAR . '-01-10', 'due_on' => self::YEAR . '-06-30', 'amount' => 20000,
        ], $this->userId);
        $id = (int) $item['id'];
        $this->schedules->setInstallments($this->supplierId, $id, $installments);
        $this->items->post($this->supplierId, $id, $this->userId);
        return $id;
    }

    private function payment(float $amount, string $day): int
    {
        $statement = $this->statement($this->supplierId, $this->accountA);
        $this->db->pdo()->prepare('UPDATE bank_statements SET supplier_id = ? WHERE id = ?')->execute([$this->supplierId, $statement]);
        return $this->bankTx($statement, -$amount, ['posted_at' => self::YEAR . $day, 'description' => 'Splátka úvěru']);
    }

    /** @return array<string,float> rozpad pohybu do kbelíků peněžního deníku */
    private function alloc(int $txId): array
    {
        foreach ($this->service->classifiedMovements($this->supplierId, self::YEAR . '-01-01', self::YEAR . '-12-31') as $movement) {
            if ($movement['row']['source_type'] === 'bank' && (int) $movement['row']['source_id'] === $txId) {
                return $movement['alloc'];
            }
        }
        self::fail("Pohyb bank #{$txId} v peněžním deníku chybí.");
    }

    private function allocationId(int $itemId, int $txId): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM other_item_allocations
            WHERE supplier_id = ? AND other_item_id = ? AND bank_transaction_id = ? AND reversed_on IS NULL');
        $stmt->execute([$this->supplierId, $itemId, $txId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string,mixed> $journal
     * @return array<string,mixed>
     */
    private function row(array $journal, string $sourceType, int $sourceId): array
    {
        foreach ($journal['rows'] as $row) {
            if ($row['source_type'] === $sourceType && (int) $row['source_id'] === $sourceId) {
                return $row;
            }
        }
        self::fail("Pohyb {$sourceType} #{$sourceId} v peněžním deníku chybí.");
    }
}
