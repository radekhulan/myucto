<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Stock\StockReturnMatchGuard;
use PDO;

final class PurchaseItemReferences
{
    public static function guardStockAcquisitionCancellation(PDO $pdo, int $supplierId, int $invoiceId): void
    {
        if (self::bookedStockDocumentLinks($pdo, $supplierId, $invoiceId) !== []) {
            throw new PostingException('stock_acquisition_in_use', 'Přijatá faktura je navázána na zaúčtovanou příjemku způsobu A. Nejdříve vypořádejte příjemku.', 409);
        }
        StockReturnMatchGuard::purchase($pdo, $supplierId, $invoiceId);
        $vat = $pdo->prepare(
            "SELECT 1 FROM stock_tax_vat_sources v
               JOIN stock_tax_assessments a ON a.supplier_id = v.supplier_id AND a.id = v.assessment_id
              WHERE v.supplier_id = ? AND v.purchase_invoice_id = ? AND a.cancelled_at IS NULL LIMIT 1 FOR UPDATE"
        );
        $vat->execute([$supplierId, $invoiceId]);
        if ($vat->fetchColumn() !== false) {
            throw new PostingException('stock_tax_vat_origin_in_use', 'Z přijaté faktury vychází úprava odpočtu DPH u daňového posouzení zásob. Nejdříve posouzení zrušte.', 409);
        }
    }

    /** @return list<array{kind:string,id:int,source_item_id:?int}> */
    public static function bookedStockDocumentLinks(PDO $pdo, int $supplierId, int $invoiceId): array
    {
        $mode = $pdo->prepare("SELECT 1 FROM stock_accounting_methods WHERE supplier_id = ? AND method = 'A' LIMIT 1");
        $mode->execute([$supplierId]);
        if ($mode->fetchColumn() === false) {
            return [];
        }
        $lock = $pdo->prepare('SELECT id FROM purchase_invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $lock->execute([$supplierId, $invoiceId]);
        if ($lock->fetchColumn() === false) {
            return [];
        }

        $condition = "d.status = 'posted' AND d.doc_type = 'receipt'
            AND (SELECT m.method FROM stock_accounting_methods m
                  WHERE m.supplier_id = d.supplier_id AND m.starts_on <= d.doc_date
                  ORDER BY m.starts_on DESC LIMIT 1) = 'A'
            AND NOT EXISTS (SELECT 1 FROM stock_documents original
                 WHERE original.supplier_id = d.supplier_id AND original.reversal_document_id = d.id)";
        $direct = $pdo->prepare(
            "SELECT 'base' AS kind, l.id, l.purchase_invoice_item_id AS source_item_id
               FROM stock_documents d JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
              WHERE d.supplier_id = ? AND d.purchase_invoice_id = ? AND {$condition}
              ORDER BY l.id FOR UPDATE"
        );
        $direct->execute([$supplierId, $invoiceId]);
        $landed = $pdo->prepare(
            "SELECT 'landed' AS kind, c.id, c.purchase_invoice_item_id AS source_item_id
               FROM stock_landed_costs c JOIN stock_documents d ON d.supplier_id = c.supplier_id AND d.id = c.document_id
              WHERE c.supplier_id = ? AND c.purchase_invoice_id = ? AND {$condition}
              ORDER BY c.id FOR UPDATE"
        );
        $landed->execute([$supplierId, $invoiceId]);
        $matched = $pdo->prepare(
            "SELECT 'base' AS kind, CONCAT('match-', m.id) AS id, m.purchase_invoice_item_id AS source_item_id
               FROM purchase_invoices p
               JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
               JOIN stock_purchase_matches m ON m.supplier_id = p.supplier_id AND m.purchase_invoice_item_id = i.id
               JOIN stock_document_lines l ON l.supplier_id = m.supplier_id AND l.id = m.stock_document_line_id
               JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
              WHERE p.supplier_id = ? AND p.id = ? AND m.reversed_at IS NULL AND d.status = 'posted'
              ORDER BY m.id FOR UPDATE"
        );
        $matched->execute([$supplierId, $invoiceId]);
        $cases = $pdo->prepare(
            "SELECT 'base' AS kind, CONCAT('case-', c.id) AS id, c.purchase_invoice_item_id AS source_item_id
               FROM purchase_invoices p
               JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id
               JOIN stock_acquisition_cases c ON c.supplier_id = p.supplier_id AND c.purchase_invoice_item_id = i.id
              WHERE p.supplier_id = ? AND p.id = ? AND c.status = 'confirmed'
              ORDER BY c.id FOR UPDATE"
        );
        $cases->execute([$supplierId, $invoiceId]);
        return [...$direct->fetchAll(PDO::FETCH_ASSOC), ...$landed->fetchAll(PDO::FETCH_ASSOC),
            ...$matched->fetchAll(PDO::FETCH_ASSOC), ...$cases->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** @param list<int> $unmatchedIds */
    public static function guardReceipts(PDO $pdo, int $supplierId, array $unmatchedIds): void
    {
        if ($unmatchedIds === []) {
            return;
        }
        $check = $pdo->prepare(
            "SELECT d.status
               FROM JSON_TABLE(?, '$[*]' COLUMNS(id BIGINT UNSIGNED PATH '$')) old_items
               JOIN stock_document_lines l ON l.purchase_invoice_item_id = old_items.id
               JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND d.doc_type = 'receipt' AND d.status IN ('posted', 'draft')
              ORDER BY d.status = 'posted' DESC
              LIMIT 1 FOR UPDATE"
        );
        $check->execute([json_encode($unmatchedIds, JSON_THROW_ON_ERROR), $supplierId]);
        $status = $check->fetchColumn();
        $matched = $pdo->prepare(
            "SELECT 1
               FROM JSON_TABLE(?, '$[*]' COLUMNS(id BIGINT UNSIGNED PATH '$')) old_items
               JOIN stock_purchase_matches m ON m.supplier_id = ? AND m.purchase_invoice_item_id = old_items.id
              WHERE m.reversed_at IS NULL LIMIT 1 FOR UPDATE"
        );
        $matched->execute([json_encode($unmatchedIds, JSON_THROW_ON_ERROR), $supplierId]);
        if ($matched->fetchColumn() !== false) {
            throw new PurchaseItemReferenceException(PurchaseItemReferenceException::RECEIVED,
                'Řádek je spárovaný s příjemkou. Nejdříve zrušte spárování.');
        }
        $vat = $pdo->prepare(
            "SELECT 1
               FROM JSON_TABLE(?, '$[*]' COLUMNS(id BIGINT UNSIGNED PATH '$')) old_items
               JOIN stock_tax_vat_sources v ON v.supplier_id = ? AND v.purchase_invoice_item_id = old_items.id
               JOIN stock_tax_assessments a ON a.supplier_id = v.supplier_id AND a.id = v.assessment_id
              WHERE a.cancelled_at IS NULL LIMIT 1 FOR UPDATE"
        );
        $vat->execute([json_encode($unmatchedIds, JSON_THROW_ON_ERROR), $supplierId]);
        if ($vat->fetchColumn() !== false) {
            throw new PurchaseItemReferenceException(PurchaseItemReferenceException::RECEIVED,
                'Z řádku vychází úprava odpočtu DPH u daňového posouzení zásob. Nejdříve posouzení zrušte.');
        }
        if ($status === 'posted') {
            throw new PurchaseItemReferenceException(
                PurchaseItemReferenceException::RECEIVED,
                'Řádek je přijatý na sklad. Nejdřív stornujte příjemku.',
            );
        }
        if ($status === 'draft') {
            throw new PurchaseItemReferenceException(
                PurchaseItemReferenceException::DRAFT_RECEIPT,
                'Řádek je na rozpracované příjemce. Nejdřív ho z příjemky odeberte.',
            );
        }
    }

    /** @param array<int,int> $ids staré ID => nové ID */
    public static function remap(PDO $pdo, int $supplierId, int $purchaseInvoiceId, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $pairs = [];
        foreach ($ids as $oldId => $newId) {
            $pairs[] = [$oldId, $newId];
        }
        $payload = json_encode($pairs, JSON_THROW_ON_ERROR);
        foreach ([
            ['stock_document_lines', 'purchase_invoice_item_id', ''],
            ['stock_landed_costs', 'purchase_invoice_item_id', ''],
            ['stock_purchase_matches', 'purchase_invoice_item_id', ''],
            ['stock_acquisition_invoice_rows', 'purchase_invoice_item_id', ''],
            ['stock_acquisition_cases', 'purchase_invoice_item_id', ''],
            ['stock_return_matches', 'purchase_invoice_item_id', ' AND r.purchase_invoice_id = ?'],
            ['stock_tax_vat_sources', 'purchase_invoice_item_id', ' AND r.purchase_invoice_id = ?'],
            ['small_assets', 'purchase_invoice_item_id', ''],
            ['assets', 'purchase_invoice_item_id', ''],
            ['accrual_items', 'source_item_id', " AND r.source_type = 'purchase_invoice' AND r.source_id = ?"],
            ['fuelings', 'source_item_id', ' AND r.source_purchase_invoice_id = ?'],
        ] as [$table, $column, $sourceFilter]) {
            $stmt = $pdo->prepare(
                "UPDATE {$table} r
                   JOIN JSON_TABLE(?, '$[*]' COLUMNS(
                       old_id BIGINT UNSIGNED PATH '$[0]', new_id BIGINT UNSIGNED PATH '$[1]'
                   )) item_map ON r.{$column} = item_map.old_id
                    SET r.{$column} = item_map.new_id
                  WHERE r.supplier_id = ?{$sourceFilter}"
            );
            $params = [$payload, $supplierId];
            if ($sourceFilter !== '') {
                $params[] = $purchaseInvoiceId;
            }
            $stmt->execute($params);
        }
    }
}
