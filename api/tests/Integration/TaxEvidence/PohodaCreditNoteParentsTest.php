<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\TaxEvidence;

use MyInvoice\Service\Invoice\CreditNoteOffsetService;
use MyInvoice\Service\Migration\Pohoda\PohodaCreditNoteParents;
use PHPUnit\Framework\Attributes\Group;

/**
 * Dobropis převedený z POHODY dostane vazbu na opravovanou fakturu podle čísla v textu,
 * aby šel v MyÚčtu započíst s fakturou.
 */
#[Group('integration')]
final class PohodaCreditNoteParentsTest extends CashJournalTestCase
{
    private PohodaCreditNoteParents $parents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parents = $this->container->get(PohodaCreditNoteParents::class);
    }

    public function testPurchaseCreditNoteIsLinkedByVendorNumberAndCanBeOffset(): void
    {
        $invoiceId = $this->purchase('invoice', 10000.0, '26FP0503', '1554208947', '2099-06-01', 'Materiál');
        $noteId = $this->purchase('credit_note', -2000.0, '26ODP0007', '1554209192', '2099-06-05',
            "Opravný daňový doklad k daňovému dokladu č. 1554208947\nDůvod opravy:");

        $dry = $this->parents->run($this->supplierId, false);
        self::assertSame([['purchase_invoice', $noteId, 'would_link', $invoiceId]], $this->summary($dry));
        self::assertNull($this->scalar('SELECT parent_purchase_invoice_id FROM purchase_invoices WHERE id = ?', [$noteId]));

        $this->parents->run($this->supplierId, true);
        self::assertSame($invoiceId, (int) $this->scalar('SELECT parent_purchase_invoice_id FROM purchase_invoices WHERE id = ?', [$noteId]));
        self::assertSame([], $this->parents->run($this->supplierId, true), 'opakované spuštění nic nemění');

        $offset = $this->container->get(CreditNoteOffsetService::class)->applyForPurchase($this->supplierId, $noteId, $this->userId);
        self::assertNotNull($offset['offset_id'], (string) $offset['reason']);
    }

    public function testIssuedStornoIsLinkedByPohodaNumber(): void
    {
        $invoiceId = $this->saleInvoice($this->supplierId, ['without' => 1000.0, 'issue_date' => '2099-06-01']);
        $noteId = $this->saleInvoice($this->supplierId, ['type' => 'credit_note', 'without' => -1000.0, 'issue_date' => '2099-06-02']);
        $this->db->pdo()->prepare("UPDATE invoices SET varsymbol = '2099000699' WHERE id = ?")->execute([$invoiceId]);
        $this->fromPohoda('invoices', $noteId, '*** Storno vydané faktury č. 2099000699 ***');

        $this->parents->run($this->supplierId, true);

        self::assertSame($invoiceId, (int) $this->scalar('SELECT parent_invoice_id FROM invoices WHERE id = ?', [$noteId]));
    }

    public function testLeavesNoteWithoutUniqueParentOfSamePartnerUnlinked(): void
    {
        $this->purchase('invoice', 1000.0, '26FP0012', 'A1', '2099-06-01', 'Materiál');
        $this->purchase('invoice', 1000.0, '26FP0013', '26FP0012', '2099-06-01', 'Materiál');
        $ambiguous = $this->purchase('credit_note', -100.0, '26ODP0001', 'D1', '2099-06-05', 'Opravný daňový doklad k daňovému dokladu č. 26FP0012');
        $later = $this->purchase('credit_note', -100.0, '26ODP0002', 'D2', '2099-05-01', 'Opravný daňový doklad k daňovému dokladu č. A1');
        $manual = $this->purchase('credit_note', -100.0, '26ODP0003', 'D3', '2099-06-05', 'Opravný daňový doklad k daňovému dokladu č. A1');
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET note_below_items = NULL WHERE id = ?")->execute([$manual]);

        $rows = $this->parents->run($this->supplierId, true);

        self::assertSame([['purchase_invoice', $ambiguous, 'ambiguous', null], ['purchase_invoice', $later, 'not_found', null]], $this->summary($rows));
        self::assertNull($this->scalar('SELECT parent_purchase_invoice_id FROM purchase_invoices WHERE id = ?', [$manual]),
            'doklad zadaný v MyÚčtu se nemění');
    }

    private function purchase(string $kind, float $total, string $number, string $vendorNumber, string $issue, string $text): int
    {
        $id = $this->purchaseInvoice($this->supplierId, ['document_kind' => $kind, 'without' => $total, 'issue_date' => $issue]);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET varsymbol = ?, vendor_invoice_number = ? WHERE id = ?')
            ->execute([$number, $vendorNumber, $id]);
        $this->fromPohoda('purchase_invoices', $id, $text);
        return $id;
    }

    private function fromPohoda(string $table, int $id, string $text): void
    {
        $this->db->pdo()->prepare("UPDATE {$table} SET note_above_items = ?, note_below_items = 'Převzato z Pohody, doklad X' WHERE id = ?")
            ->execute([$text, $id]);
    }

    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array{string,int,string,?int}>
     */
    private function summary(array $rows): array
    {
        return array_map(static fn (array $r): array => [$r['doc_type'], $r['id'], $r['status'], $r['parent_id']], $rows);
    }
}
