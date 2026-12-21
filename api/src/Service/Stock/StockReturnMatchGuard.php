<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Service\Accounting\PostingException;
use PDO;

final class StockReturnMatchGuard
{
    private const MESSAGE = 'Nejdříve stornujte vypořádání vratky dodavateli.';

    public static function purchase(PDO $pdo, int $supplierId, int $invoiceId, bool $lockInvoice = false): void
    {
        if ($lockInvoice) {
            $lock = $pdo->prepare('SELECT id FROM purchase_invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
            $lock->execute([$supplierId, $invoiceId]);
            $lock->fetchColumn();
        }
        $credit = $pdo->prepare('SELECT id FROM stock_price_credits
            WHERE supplier_id = ? AND (credit_id = ? OR purchase_id = ?) AND reversed_on IS NULL LIMIT 1 FOR UPDATE');
        $credit->execute([$supplierId, $invoiceId, $invoiceId]);
        if ($credit->fetchColumn() !== false) {
            throw new PostingException('stock_return_match_managed', 'Nejdříve stornujte vypořádání cenové slevy.', 409);
        }
        $stmt = $pdo->prepare('SELECT id FROM stock_return_matches
            WHERE supplier_id = ? AND purchase_invoice_id = ? AND reversed_on IS NULL LIMIT 1 FOR UPDATE');
        $stmt->execute([$supplierId, $invoiceId]);
        if ($stmt->fetchColumn() !== false) {
            throw new PostingException('stock_return_match_managed', self::MESSAGE, 409);
        }
    }

    public static function journal(PDO $pdo, int $supplierId, int $entryId, ?int $authorizedMatchId = null): void
    {
        $credit = $pdo->prepare('SELECT id FROM stock_price_credits
            WHERE supplier_id = ? AND credit_entry_id = ? AND reversed_on IS NULL LIMIT 1 FOR UPDATE');
        $credit->execute([$supplierId, $entryId]);
        if ($credit->fetchColumn() !== false) {
            throw new PostingException('stock_return_match_managed', 'Nejdříve stornujte vypořádání cenové slevy.', 409);
        }
        foreach (['journal_entry_id', 'reversal_entry_id', 'credit_journal_entry_id'] as $column) {
            $active = $column === 'credit_journal_entry_id' ? ' AND reversed_on IS NULL' : '';
            $stmt = $pdo->prepare("SELECT id FROM stock_return_matches WHERE supplier_id = ? AND {$column} = ?{$active} LIMIT 1 FOR UPDATE");
            $stmt->execute([$supplierId, $entryId]);
            $id = $stmt->fetchColumn();
            if ($id === false) {
                continue;
            }
            if ($column === 'journal_entry_id' && (int) $id === $authorizedMatchId) {
                return;
            }
            throw new PostingException('stock_return_match_managed', self::MESSAGE, 409);
        }
        if ($authorizedMatchId !== null) {
            throw new PostingException('stock_return_match_managed', self::MESSAGE, 409);
        }
    }

    public static function stock(PDO $pdo, int $supplierId, int $documentId, ?array $lineNumbers = null): void
    {
        if ($lineNumbers === []) {
            return;
        }
        $join = $lineNumbers === null ? '' : ' JOIN stock_document_lines l ON l.supplier_id = m.supplier_id AND l.id = m.stock_document_line_id';
        $filter = $lineNumbers === null ? '' : ' AND l.line_no IN (' . implode(',', array_fill(0, count($lineNumbers), '?')) . ')';
        $stmt = $pdo->prepare("SELECT m.id FROM stock_return_matches m{$join}
            WHERE m.supplier_id = ? AND m.stock_document_id = ? AND m.reversed_on IS NULL{$filter} LIMIT 1 FOR UPDATE");
        $stmt->execute([$supplierId, $documentId, ...($lineNumbers ?? [])]);
        if ($stmt->fetchColumn() !== false) {
            throw new StockException('stock_return_match_managed', self::MESSAGE, 409);
        }
    }
}
