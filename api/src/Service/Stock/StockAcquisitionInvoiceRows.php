<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\PostingException;
use PDO;

final class StockAcquisitionInvoiceRows
{
    public function __construct(private readonly Connection $db, private readonly StockUnitConverter $units) {}

    public function posted(int $supplierId, int $invoiceId, ?string $date = null): array
    {
        $pdo = $this->db->pdo();
        $period = $date === null ? '' : ' AND e.entry_date = ?';
        $lock = $pdo->inTransaction() ? ' FOR UPDATE' : '';
        $stmt = $pdo->prepare("SELECT r.purchase_invoice_item_id, r.account_code, r.base_amount, r.stock_item_id, r.base_quantity
            FROM journal_entries e JOIN stock_acquisition_invoice_rows r ON r.supplier_id = e.supplier_id AND r.journal_entry_id = e.id
            WHERE e.supplier_id = ? AND e.source_type = 'purchase_invoice' AND e.source_id = ?{$period}
              AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL{$lock}");
        $stmt->execute($date === null ? [$supplierId, $invoiceId] : [$supplierId, $invoiceId, $date]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['purchase_invoice_item_id']] = [
                'base_quantity' => $row['base_quantity'],
                'account_code' => $row['account_code'], 'amount' => (float) $row['base_amount'], 'stock_item_id' => (int) $row['stock_item_id'],
            ];
        }
        return $result;
    }

    /** @param array<int,array{account_code:string,amount:float,stock_item_id:int}> $amounts */
    public function write(int $supplierId, int $invoiceId, int $entryId, array $amounts): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM stock_acquisition_invoice_rows WHERE supplier_id = ? AND journal_entry_id = ?')
            ->execute([$supplierId, $entryId]);
        if ($amounts === []) {
            return;
        }
        $items = $pdo->prepare(
            'SELECT l.id, l.quantity, l.unit FROM purchase_invoices p
             JOIN purchase_invoice_items l ON l.purchase_invoice_id = p.id
             WHERE p.supplier_id = ? AND p.id = ?'
        );
        $items->execute([$supplierId, $invoiceId]);
        $rows = array_intersect_key(array_column($items->fetchAll(PDO::FETCH_ASSOC), null, 'id'), $amounts);
        $ratios = $this->units->ratios($supplierId, array_map(static fn (int $id): array => [
            'stock_item_id' => $amounts[$id]['stock_item_id'], 'unit' => $rows[$id]['unit'],
        ], array_keys($rows)));
        $position = 0;
        $trace = [];
        foreach ($rows as $id => $row) {
            $amount = $amounts[$id];
            $ratio = $ratios[$position++];
            if (!StockUnitConverter::recognized($row['unit'], $ratio)) {
                throw new PostingException('stock_acquisition_conflict', 'Neznámá měrná jednotka ' . $row['unit'] . '. Před zaúčtováním opravte jednotku nebo nastavte převod balení u skladové karty.', 422);
            }
            $trace[] = [
                'unit' => $row['unit'], 'base' => $ratio['base_unit'], 'num' => $ratio['numerator'], 'den' => $ratio['denominator'],
                'item' => $id, 'card' => $amount['stock_item_id'], 'code' => $amount['account_code'],
                'qty' => StockUnitConverter::applyRatio($row['quantity'], $ratio['numerator'], $ratio['denominator']),
                'amount' => StockValuation::cToDecimal(StockValuation::valueToC($amount['amount'])),
            ];
        }
        $insert = $pdo->prepare(
            "INSERT INTO stock_acquisition_invoice_rows
                    (supplier_id, journal_entry_id, purchase_invoice_item_id, stock_item_id, account_code, base_quantity, base_amount,
                     invoice_unit, base_unit, unit_numerator, unit_denominator)
              SELECT ?, ?, r.item_id, r.card, r.code, r.qty, r.amount, r.invoice_unit, r.base_unit, r.num, r.den
                FROM JSON_TABLE(?, '$[*]' COLUMNS(
                    item_id BIGINT UNSIGNED PATH '$.item', card BIGINT UNSIGNED PATH '$.card',
                    invoice_unit VARCHAR(20) COLLATE utf8mb4_unicode_ci PATH '$.unit', base_unit VARCHAR(20) COLLATE utf8mb4_unicode_ci PATH '$.base',
                    num BIGINT UNSIGNED PATH '$.num', den BIGINT UNSIGNED PATH '$.den',
                    code VARCHAR(24) COLLATE utf8mb4_unicode_ci PATH '$.code', qty DECIMAL(14,3) PATH '$.qty', amount DECIMAL(17,2) PATH '$.amount'
                )) r"
        );
        $insert->execute([$supplierId, $entryId, json_encode($trace, JSON_THROW_ON_ERROR)]);
    }
}
