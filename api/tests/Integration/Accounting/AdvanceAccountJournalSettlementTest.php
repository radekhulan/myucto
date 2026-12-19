<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Service\Accounting\JournalSettlementException;
use MyInvoice\Service\Accounting\JournalSettlementService;
use MyInvoice\Service\Accounting\Reports\SaldoService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Rozpad řádku ručního zápisu na zálohu na zálohových účtech 314/324: vrácení přijaté zálohy
 * zaúčtované ručně (324 MD / 221 D) a záloha placená fakturou (314 MD / 321 D) vyrovnaná
 * ručním přeúčtováním 321 MD / 314 D. Strana, která položku snižuje, je proti 311/321 obrácená.
 *
 * Firma testu má v deníku i jiná data, proto se konfrontace s hlavní knihou měří rozdílem
 * před a po.
 */
#[Group('integration')]
final class AdvanceAccountJournalSettlementTest extends BankPostingTestCase
{
    private JournalSettlementService $settlements;
    private SaldoService $saldo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settlements = $this->container->get(JournalSettlementService::class);
        $this->saldo = $this->container->get(SaldoService::class);
    }

    public function testRefundOfReceivedAdvanceAllocatedOnAdvanceAccountClosesItem(): void
    {
        $client = $this->client('Syntetický odběratel vratky zálohy');
        $proforma = $this->saleInvoice('ZAL-VRA-1', $client, 1000.0, 'proforma', 'paid');
        $tx = $this->transaction($this->statement(), 1000.0);
        $this->invoicePayment($proforma, $tx, 1000.0);
        $this->postEntry('bank', $tx, self::YEAR . '-06-15', [['221', 'debit', 1000.0], ['324', 'credit', 1000.0]]);
        $refund = $this->manual([['324', 'debit', 1000.0], ['221', 'credit', 1000.0]], self::YEAR . '-08-01', 'Vrácení zálohy ZAL-VRA-1');
        $line = $this->lineId($refund, '324');
        $asOf = self::YEAR . '-12-31';

        $before = $this->block('324', $asOf);
        self::assertEqualsWithDelta(1000.0, $this->remaining($before, 'invoice', $proforma), 0.001);

        $candidates = $this->settlements->candidates($this->supplierId, 'invoice', $proforma, '324', $asOf);
        self::assertSame('debit', $candidates['document']['side']);
        self::assertTrue($candidates['document']['supported']);
        self::assertEqualsWithDelta(1000.0, $candidates['document']['remaining'], 0.001);
        self::assertContains($line, array_column($candidates['items'], 'line_id'));

        $this->settlements->allocate($this->supplierId, [
            ['line_id' => $line, 'doc_type' => 'invoice', 'doc_id' => $proforma, 'amount' => 1000.0],
        ], $this->userId);

        $after = $this->block('324', $asOf);
        self::assertNull($this->remaining($after, 'invoice', $proforma), 'Rozpad vratky uzavře přijatou zálohu.');
        self::assertEqualsWithDelta($before['gl_balance'], $after['gl_balance'], 0.001, 'Rozpad nemění hlavní knihu.');
        self::assertEqualsWithDelta(1000.0, $after['difference'] - $before['difference'], 0.001, 'Rozdíl k hlavní knize se srovná o vrácenou zálohu.');
        self::assertEqualsWithDelta(1000.0, $this->remaining($this->block('324', self::YEAR . '-07-31'), 'invoice', $proforma), 0.001,
            'Před datem vratky je záloha otevřená.');
    }

    public function testInvoicePrepaymentClosedByManualEntryOnAdvanceAccount(): void
    {
        $vendor = $this->client('Syntetický dodavatel zálohy ve faktuře');
        $invoice = $this->purchaseInvoice('FA-ZPF-1', $vendor, 1500.0);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET varsymbol = ? WHERE id = ?')->execute(['FA-ZPF-1', $invoice]);
        $this->postEntry('purchase_invoice', $invoice, self::YEAR . '-06-10', [
            ['518', 'debit', 1000.0], ['314', 'debit', 500.0], ['321', 'credit', 1500.0],
        ]);
        $entry = $this->manual([['321', 'debit', 500.0], ['314', 'credit', 500.0]], self::YEAR . '-09-01', 'Vyúčtování zálohy FA-ZPF-1');
        $line = $this->lineId($entry, '314');
        $asOf = self::YEAR . '-12-31';

        $before = $this->block('314', $asOf);
        self::assertEqualsWithDelta(500.0, $this->remaining($before, 'purchase_invoice', $invoice), 0.001);
        $candidates = $this->settlements->candidates($this->supplierId, 'purchase_invoice', $invoice, '314', $asOf);
        self::assertSame('credit', $candidates['document']['side']);
        self::assertContains($line, array_column($candidates['items'], 'line_id'));

        $this->settlements->allocate($this->supplierId, [
            ['line_id' => $line, 'doc_type' => 'purchase_invoice', 'doc_id' => $invoice, 'amount' => 500.0],
        ], $this->userId);

        $after = $this->block('314', $asOf);
        self::assertNull($this->remaining($after, 'purchase_invoice', $invoice));
        self::assertEqualsWithDelta($before['gl_balance'], $after['gl_balance'], 0.001);
        self::assertEqualsWithDelta(500.0, $before['open_items_total'] - $after['open_items_total'], 0.001);
    }

    public function testPaidPurchaseAdvanceClosedByManualEntry(): void
    {
        $vendor = $this->client('Syntetický dodavatel vratky');
        $advance = $this->purchaseInvoice('ZF-VRA-1', $vendor, 800.0, 'advance');
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET varsymbol = ?, status = 'paid' WHERE id = ?")->execute(['ZF-VRA-1', $advance]);
        $tx = $this->transaction($this->statement(), -800.0);
        $this->paymentMatch($tx, $advance, 800.0);
        $this->postEntry('bank', $tx, self::YEAR . '-06-15', [['314', 'debit', 800.0], ['221', 'credit', 800.0]]);
        $entry = $this->manual([['221', 'debit', 800.0], ['314', 'credit', 800.0]], self::YEAR . '-08-01', 'Vrácená záloha ZF-VRA-1');
        $asOf = self::YEAR . '-12-31';
        self::assertEqualsWithDelta(800.0, $this->remaining($this->block('314', $asOf), 'purchase_invoice', $advance), 0.001);

        $this->settlements->allocate($this->supplierId, [
            ['line_id' => $this->lineId($entry, '314'), 'doc_type' => 'purchase_invoice', 'doc_id' => $advance, 'amount' => 800.0],
        ], $this->userId);

        self::assertNull($this->remaining($this->block('314', $asOf), 'purchase_invoice', $advance));
    }

    public function testAdvanceAccountRejectsOtherDocumentTypeWrongSideAndOverallocation(): void
    {
        $client = $this->client('Syntetický partner validace záloh');
        $invoice = $this->saleInvoice('FV-ZAL-VAL', $client, 300.0);
        $this->postPredpis('invoice', $invoice, '311', '602', 300.0);
        $credit314 = $this->manual([['321', 'debit', 300.0], ['314', 'credit', 300.0]], self::YEAR . '-08-01', 'Přeúčtování 314');
        $line314 = $this->lineId($credit314, '314');
        $asOf = self::YEAR . '-12-31';

        $this->assertSettlementError('account_doc_type', fn () => $this->settlements->allocate($this->supplierId, [
            ['line_id' => $line314, 'doc_type' => 'invoice', 'doc_id' => $invoice, 'amount' => 100.0],
        ], $this->userId));
        $this->assertSettlementError('account_doc_type', fn () => $this->settlements->candidates($this->supplierId, 'invoice', $invoice, '314', $asOf));

        $proforma = $this->saleInvoice('ZAL-VAL-1', $client, 400.0, 'proforma', 'paid');
        $tx = $this->transaction($this->statement(), 400.0);
        $this->invoicePayment($proforma, $tx, 400.0);
        $this->postEntry('bank', $tx, self::YEAR . '-06-15', [['221', 'debit', 400.0], ['324', 'credit', 400.0]]);
        $refund = $this->manual([['324', 'debit', 600.0], ['221', 'credit', 600.0]], self::YEAR . '-08-01', 'Vrácení víc záloh');
        $credit324 = $this->manual([['221', 'debit', 50.0], ['324', 'credit', 50.0]], self::YEAR . '-08-02', 'Kredit 324');

        $this->assertSettlementError('document_overallocated', fn () => $this->settlements->allocate($this->supplierId, [
            ['line_id' => $this->lineId($refund, '324'), 'doc_type' => 'invoice', 'doc_id' => $proforma, 'amount' => 400.01],
        ], $this->userId));
        $this->assertSettlementError('line_side', fn () => $this->settlements->allocate($this->supplierId, [
            ['line_id' => $this->lineId($credit324, '324'), 'doc_type' => 'invoice', 'doc_id' => $proforma, 'amount' => 50.0],
        ], $this->userId));
        self::assertSame(0, (int) $this->db->pdo()->query("SELECT COUNT(*) FROM journal_settlement_allocations WHERE supplier_id = {$this->supplierId}")->fetchColumn());
    }

    public function testSettleSideForFlipsOnAdvanceAccounts(): void
    {
        self::assertSame('debit', JournalSettlementService::settleSideFor('purchase_invoice', '321'));
        self::assertSame('credit', JournalSettlementService::settleSideFor('invoice', '311'));
        self::assertSame('credit', JournalSettlementService::settleSideFor('purchase_invoice', '314'));
        self::assertSame('debit', JournalSettlementService::settleSideFor('invoice', '324100'));
        $this->assertSettlementError('account_doc_type', fn () => JournalSettlementService::settleSideFor('purchase_invoice', '324'));
    }

    // ── pomocníci ────────────────────────────────────────────────────────────

    /** @param list<array{0:string,1:string,2:float}> $lines [kód účtu, strana, částka] */
    private function manual(array $lines, string $date, string $description): int
    {
        return $this->posting->postDocument($this->supplierId, 'manual', null,
            array_map(static fn (array $l): array => ['account_code' => $l[0], 'side' => $l[1], 'amount' => $l[2]], $lines),
            ['entry_date' => $date, 'description' => $description, 'posted_by' => $this->userId]);
    }

    /** @param list<array{0:string,1:string,2:float}> $lines [kód účtu, strana, částka] */
    private function postEntry(string $sourceType, int $sourceId, string $date, array $lines): int
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        return $this->journal->insert([
            'supplier_id' => $this->supplierId,
            'period_id'   => $this->periodId,
            'entry_date'  => $date,
            'document_no' => 'SYN-' . $sourceType . '-' . $sourceId,
            'description' => 'Syntetický zápis',
            'source_type' => $sourceType,
            'source_id'   => $sourceId,
            'posted_at'   => date('Y-m-d H:i:s'),
            'posted_by'   => $this->userId,
        ], array_map(static fn (array $l): array => ['account_id' => $map[$l[0]]['id'], 'side' => $l[1], 'amount' => $l[2]], $lines));
    }

    private function lineId(int $entryId, string $accountCode): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts ca ON ca.id = l.account_id
              LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
              WHERE l.supplier_id = ? AND l.entry_id = ? AND COALESCE(pa.account_code, ca.account_code) = ? ORDER BY l.line_no LIMIT 1'
        );
        $stmt->execute([$this->supplierId, $entryId, $accountCode]);
        $id = (int) $stmt->fetchColumn();
        self::assertGreaterThan(0, $id);
        return $id;
    }

    /** @return array<string,mixed> */
    private function block(string $account, string $asOf): array
    {
        $report = $this->saldo->build($this->supplierId, $this->periodId, $asOf, $account);
        self::assertCount(1, $report['accounts']);
        return $report['accounts'][0];
    }

    /** @param array<string,mixed> $block */
    private function remaining(array $block, string $type, int $docId): ?float
    {
        foreach ($block['partners'] as $partner) {
            foreach ($partner['items'] as $item) {
                if ($item['doc_type'] === $type && $item['doc_id'] === $docId) {
                    return (float) $item['remaining_czk'];
                }
            }
        }
        return null;
    }

    private function assertSettlementError(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Očekávaná chyba ' . $code);
        } catch (JournalSettlementException $e) {
            self::assertSame($code, $e->errorCode, $e->getMessage());
        }
    }
}
