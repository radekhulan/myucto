<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Repository\PohodaImportRepository;
use MyInvoice\Service\Migration\Pohoda\PohodaPurchaseTaxDocumentLinkRepair;
use MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceMatcher as M;
use MyInvoice\Tests\Integration\TaxEvidence\CashJournalTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Opravný nástroj vazby přijatých DDKP převedených z POHODY na zálohu
 * ({@see PohodaPurchaseTaxDocumentLinkRepair}). Syntetická firma: DDKP se zastaralým číslem
 * zálohy v textu (záloha jiného dodavatele), záloha placená po částech, stejné číslo
 * dokladu dodavatele, nejednoznačná úhrada a opravný (záporný) DDKP.
 */
#[Group('integration')]
final class PohodaPurchaseTaxDocumentLinkRepairTest extends CashJournalTestCase
{
    private PohodaPurchaseTaxDocumentLinkRepair $repair;
    private int $otherVendorId = 0;
    private int $statementId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->db->hasTable('pohoda_import_map')) {
            $this->markTestSkipped('Chybí migrace 1844 (pohoda_import_map).');
        }
        $this->repair = $this->container->get(PohodaPurchaseTaxDocumentLinkRepair::class);
        $this->otherVendorId = $this->client($this->supplierId, 'Dodavatel B s.r.o.');
        $this->statementId = $this->statement($this->supplierId, $this->accountA);
    }

    public function testDryRunProposesAndCommitWritesLinksWithAuditTrail(): void
    {
        $foreign = $this->advance('TEST-ZF20', 'B-20', 500.0, '2099-04-01', vendor: $this->otherVendorId);
        $single = $this->advance('TEST-ZF22', 'A-22', 1210.0, '2099-04-08', payments: [['2099-04-23', 1210.0]]);
        $split = $this->advance('TEST-ZF38', 'A-38', 1210.0, '2099-06-04', payments: [['2099-06-23', 1000.0], ['2099-06-29', 210.0]]);
        $byNumber = $this->advance('TEST-ZF53', 'DD-53', 605.0, '2099-09-01');
        $this->advance('TEST-ZF60', 'A-60', 242.0, '2099-10-01', payments: [['2099-10-05', 242.0]]);
        $this->advance('TEST-ZF61', 'A-61', 242.0, '2099-10-01', payments: [['2099-10-06', 242.0]]);

        $stale = $this->taxDocument('TEST-IN25', 'DD-25', 1210.0, '2099-04-23', 'TEST-ZF20');
        $part1 = $this->taxDocument('TEST-IN37', 'DD-37', 1000.0, '2099-06-23', 'TEST-ZF34');
        $part2 = $this->taxDocument('TEST-IN38', 'DD-38', 210.0, '2099-06-29', 'TEST-ZF34');
        $sameNumber = $this->taxDocument('TEST-IN54', 'DD-53', 605.0, '2099-09-29', 'TEST-ZF57');
        $ambiguous = $this->taxDocument('TEST-IN60', 'DD-60', 242.0, '2099-10-05', null);
        $negative = $this->taxDocument('TEST-IN36', 'DD-36', -143.0, '2099-06-16', 'TEST-ZF22');
        $native = $this->taxDocument('TEST-IN99', 'DD-99', 1210.0, '2099-04-23', null, fromPohoda: false);

        $dry = $this->repair->run($this->supplierId, false);
        $expected = [
            [$stale, $single, M::KEY_PAYMENT],
            [$part1, $split, M::KEY_PAYMENT],
            [$part2, $split, M::KEY_PAYMENT],
            [$sameNumber, $byNumber, M::KEY_VENDOR_NUMBER],
        ];
        self::assertSame($expected, self::links($dry));
        self::assertFalse($dry['committed']);
        self::assertSame([$ambiguous], array_column($dry['ambiguous'], 'tax_document_id'));
        self::assertSame([$negative], array_column($dry['negative'], 'tax_document_id'));
        self::assertSame(['TEST-ZF22'], $dry['negative'][0]['hints']);
        foreach ([$stale, $part1, $part2, $sameNumber, $ambiguous, $negative, $native] as $id) {
            self::assertNull($this->parent($id), 'Nanečisto se nic nezapíše.');
        }
        self::assertSame(0, $this->auditCount());

        $before = $this->documentState([$stale, $part1, $part2, $sameNumber]);
        $done = $this->repair->run($this->supplierId, true);
        self::assertTrue($done['committed']);
        self::assertSame($expected, self::links($done));
        foreach ($expected as [$td, $advance]) {
            self::assertSame($advance, $this->parent($td));
        }
        self::assertSame($before, $this->documentState([$stale, $part1, $part2, $sameNumber]), 'Vazba nemění částky, DPH, stav ani zaúčtování DDKP.');
        foreach ([$ambiguous, $negative, $native] as $id) {
            self::assertNull($this->parent($id));
        }
        self::assertNull($this->parent($foreign), 'Záloha jiného dodavatele z textu nic nedostane.');
        self::assertSame(4, $this->auditCount());

        $again = $this->repair->run($this->supplierId, true);
        self::assertSame([], $again['links'], 'Opakované spuštění nic nezdvojí.');
        self::assertSame(4, $this->auditCount());
        self::assertSame(['TEST-ZF60', 'TEST-ZF61'], $again['ambiguous'][0]['advances'] ?? null, 'Dvě zálohy se stejnou úhradou: DDKP zůstane bez vazby.');
    }

    public function testFinalInvoiceWithoutDeductionIsReportedForReview(): void
    {
        $advance = $this->advance('TEST-ZF70', 'A-70', 1210.0, '2099-03-01', payments: [['2099-03-10', 1210.0]]);
        $td = $this->taxDocument('TEST-IN70', 'DD-70', 1210.0, '2099-03-10', 'TEST-ZF69');
        $final = $this->purchaseInvoice($this->supplierId, ['without' => 2000.0, 'with' => 2420.0, 'issue_date' => '2099-04-01']);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET varsymbol = ?, advance_purchase_invoice_id = ? WHERE id = ?')
            ->execute(['TEST-FP70', $advance, $final]);

        $dry = $this->repair->run($this->supplierId, false);

        self::assertSame([[$td, $advance, M::KEY_PAYMENT]], self::links($dry));
        self::assertStringContainsString('TEST-FP70', implode(' ', $dry['links'][0]['notes']),
            'Konečná faktura zálohy bez odpočtu DPH z DDKP se vypíše k ruční kontrole.');
    }

    /** @param list<array{string,float}> $payments */
    private function advance(string $number, string $vendorNumber, float $total, string $issue, array $payments = [], ?int $vendor = null): int
    {
        $id = $this->document('advance', $number, $vendorNumber, $total, $issue, null, true, $vendor);
        foreach ($payments as [$date, $amount]) {
            $tx = $this->bankTx($this->statementId, -$amount, ['posted_at' => $date]);
            $this->paymentMatch($this->supplierId, $tx, $id, $amount);
        }
        return $id;
    }

    private function taxDocument(string $number, string $vendorNumber, float $total, string $taxDate, ?string $textAdvance, bool $fromPohoda = true): int
    {
        return $this->document('tax_document', $number, $vendorNumber, $total, $taxDate,
            $textAdvance === null ? 'Daňový doklad k uhrazené zálohové faktuře' : "Daňový doklad k uhrazené zálohové faktuře č. {$textAdvance}", $fromPohoda);
    }

    private function document(string $kind, string $number, string $vendorNumber, float $total, string $date, ?string $text, bool $fromPohoda, ?int $vendor = null): int
    {
        $base = round($total / 1.21, 2);
        $id = $this->purchaseInvoice($this->supplierId, ['document_kind' => $kind, 'without' => $base, 'with' => $total, 'issue_date' => $date, 'status' => 'paid']);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET varsymbol = ?, vendor_invoice_number = ?, note_above_items = ?, vendor_id = ? WHERE id = ?')
            ->execute([$number, $vendorNumber, $text, $vendor ?? $this->vendorId, $id]);
        if ($fromPohoda) {
            $this->db->pdo()->prepare('INSERT INTO pohoda_import_map (supplier_id, kind, pohoda_key, target_id) VALUES (?, ?, ?, ?)')
                ->execute([$this->supplierId, PohodaImportRepository::KIND_PURCHASE_INVOICE, ($kind === 'advance' ? 'received_advance' : 'internal') . "|{$number}|{$date}", $id]);
        }
        return $id;
    }

    private function parent(int $id): ?int
    {
        $stmt = $this->db->pdo()->prepare('SELECT parent_purchase_invoice_id FROM purchase_invoices WHERE id = ?');
        $stmt->execute([$id]);
        $value = $stmt->fetchColumn();
        return $value === null || $value === false ? null : (int) $value;
    }

    /** @param list<int> $ids @return list<array<string,mixed>> */
    private function documentState(array $ids): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, status, total_without_vat, total_vat, total_with_vat, tax_date, booked_at, paid_at, amount_to_pay
               FROM purchase_invoices WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id'
        );
        $stmt->execute($ids);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function auditCount(): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM activity_log WHERE supplier_id = ? AND action = 'purchase_invoice.tax_document_advance_linked'");
        $stmt->execute([$this->supplierId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return list<array{int,int,string}> */
    private static function links(array $report): array
    {
        return array_map(static fn (array $l): array => [$l['tax_document_id'], $l['advance_id'], $l['key']], $report['links']);
    }
}
