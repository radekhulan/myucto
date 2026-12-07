<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Shared;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\DocumentLockService;
use PDO;

final class ImportedTaxDocumentSettlement
{
    public function __construct(
        private readonly Connection $db,
        private readonly DocumentLockService $locks,
    ) {}

    /**
     * @param array<int,int> $importedIds Doklady z právě zpracovávané zálohy původního programu
     * @return array<int,int> id daňového dokladu => id odběratele
     */
    public function settle(int $supplierId, array $importedIds, bool $skipPendingForeignCurrency = false): array
    {
        $pdo = $this->db->pdo();
        $this->locks->reset();
        $settled = [];
        // DDKP nese už přijatou úplatu jako odečtenou zálohu stejně jako PaymentTaxDocumentCreator.
        // Platba zůstává u zálohy. Změnu provádíme až po doložení celé částky existující vazbou.
        foreach (array_chunk(array_values(array_unique($importedIds)), 500) as $ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $match = "JOIN invoice_payments p ON p.supplier_id = i.supplier_id AND p.tax_document_invoice_id = i.id
                      JOIN invoices a ON a.id = p.invoice_id AND a.id = i.parent_invoice_id
                            AND a.supplier_id = i.supplier_id AND a.client_id = i.client_id
                            AND a.invoice_type = 'proforma' AND a.status <> 'cancelled'
                      JOIN currencies c ON c.id = i.currency_id AND c.code = p.currency
                     WHERE i.supplier_id = ? AND i.id IN ({$placeholders})
                       AND i.invoice_type = 'tax_document' AND i.status IN ('issued', 'sent', 'reminded', 'paid')
                       AND i.amount_to_pay > 0 AND i.total_with_vat = p.amount AND a.currency_id = i.currency_id
                       AND p.paid_on = COALESCE(i.tax_date, i.issue_date)
                       AND (i.paid_at IS NULL OR i.paid_at = p.paid_on)
                       AND (i.paid_total = 0 OR i.paid_total = i.amount_to_pay)
                       AND (? = 0 OR i.exchange_rate IS NOT NULL OR COALESCE(i.note_below_items, '') NOT LIKE '%převzat v Kč (%')
                       AND NOT EXISTS (SELECT 1 FROM invoice_payments d WHERE d.supplier_id = i.supplier_id AND d.invoice_id = i.id)
                       AND NOT EXISTS (SELECT 1 FROM invoice_settlements s WHERE s.supplier_id = i.supplier_id AND s.doc_type = 'invoice' AND s.doc_id = i.id)";
            $find = $pdo->prepare("SELECT i.id, i.client_id, p.paid_on FROM invoices i {$match} FOR UPDATE");
            $find->execute([$supplierId, ...$ids, (int) $skipPendingForeignCurrency]);
            $candidates = $find->fetchAll(PDO::FETCH_ASSOC);
            $locks = $this->locks->lockedMapForSources($supplierId, 'invoice', array_column($candidates, 'id'));
            $mark = $pdo->prepare(
                "UPDATE invoices SET advance_paid_amount = total_with_vat, paid_total = 0, status = 'paid', paid_at = ?,
                    import_advance_paid_czk = COALESCE(import_total_with_vat_czk, import_advance_paid_czk),
                    import_amount_to_pay_czk = IF(import_amount_to_pay_czk IS NULL, NULL, 0)
                  WHERE supplier_id = ? AND id = ?"
            );
            foreach ($candidates as $doc) {
                $id = (int) $doc['id'];
                $lock = $locks[$id] ?? null;
                if ($lock === null || $lock->periodStatus !== 'open' || $lock->dateLocked) {
                    continue;
                }
                $mark->execute([$doc['paid_on'], $supplierId, $id]);
                if ($mark->rowCount() > 0) {
                    $settled[$id] = (int) $doc['client_id'];
                }
            }
        }
        return $settled;
    }
}
