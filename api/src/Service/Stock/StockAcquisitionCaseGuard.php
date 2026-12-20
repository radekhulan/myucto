<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\PurchaseInvoice\PurchaseItemReferences;
use PDO;

final class StockAcquisitionCaseGuard
{
    public static function journal(PDO $pdo, int $supplierId, int $entryId, ?int $authorizedEventId = null): void
    {
        $stmt = $pdo->prepare(
            'SELECT id, journal_entry_id, reversal_entry_id FROM stock_acquisition_events
              WHERE supplier_id = ? AND (journal_entry_id = ? OR reversal_entry_id = ?) FOR UPDATE'
        );
        $stmt->execute([$supplierId, $entryId, $entryId]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);
        if (($authorizedEventId !== null && ($event === false || $authorizedEventId !== (int) $event['id']
                || $entryId !== (int) $event['journal_entry_id']))
            || ($authorizedEventId === null && $event !== false)) {
            throw new PostingException('stock_acquisition_case_managed', 'Zápis opravte ve vypořádání skladového pořízení.', 409);
        }
    }

    public static function posting(PDO $pdo, int $supplierId, array $entry, ?int $authorizedEventId = null): void
    {
        self::journal($pdo, $supplierId, (int) $entry['id'], $authorizedEventId);
        if ($entry['source_type'] === 'stock_acquisition' && $authorizedEventId === null) {
            throw new PostingException('stock_acquisition_case_managed', 'Zápis opravte ve vypořádání skladového pořízení.', 409);
        }
        if (in_array($entry['source_type'], ['stock', 'stock_adjustment'], true)) {
            throw new PostingException('stock_posting_managed', 'Pohyb zásob a jeho ocenění opravte ve skladu.', 409);
        }
        if ($entry['source_type'] === 'purchase_invoice' && !empty($entry['source_id'])) {
            PurchaseItemReferences::guardStockAcquisitionCancellation($pdo, $supplierId, (int) $entry['source_id']);
        }
    }

    public static function assertUnclaimedBridge(PDO $pdo, int $supplierId, string $type, string $date, array $lines): void
    {
        if (in_array($type, ['stock_acquisition', 'opening', 'stock', 'stock_adjustment'], true)) {
            return;
        }

        $accounts = [];
        foreach ($lines as $line) {
            $code = (string) ($line['account_code'] ?? '');
            $side = $line['side'] ?? null;
            if (preg_match('/^(111|131|119|139|389)(?:\.|$)/', $code) === 1 && in_array($side, ['debit', 'credit'], true)) {
                if ((float) ($line['amount'] ?? 0) < 0) {
                    $side = $side === 'credit' ? 'debit' : 'credit';
                }
                $accounts[$side][$code] = $code;
            }
        }
        if (empty($accounts['debit']) || empty($accounts['credit'])) {
            return;
        }
        $stmt = $pdo->prepare(
            "SELECT 1 FROM stock_acquisition_cases c
              JOIN accounting_periods p ON p.supplier_id = c.supplier_id AND ? BETWEEN p.starts_on AND p.ends_on
              JOIN JSON_TABLE(?, '$[*]' COLUMNS(code VARCHAR(24) COLLATE utf8mb4_unicode_ci PATH '$')) md
                ON md.code IN (c.acquisition_account, c.settlement_account)
              JOIN JSON_TABLE(?, '$[*]' COLUMNS(code VARCHAR(24) COLLATE utf8mb4_unicode_ci PATH '$')) dal
                ON dal.code IN (c.acquisition_account, c.settlement_account) AND dal.code <> md.code
             WHERE c.supplier_id = ? AND c.status = 'confirmed' AND c.decision_on <= p.ends_on
               AND (c.decision_on >= p.starts_on OR c.quantity > (
                       SELECT COALESCE(SUM(e.quantity), 0) FROM stock_acquisition_events e
                        WHERE e.supplier_id = c.supplier_id AND e.case_id = c.id AND e.kind = 'release'
                          AND e.document_date < p.starts_on AND (e.reversed_on IS NULL OR e.reversed_on >= p.starts_on)
                   ))
             LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$date, json_encode(array_values($accounts['debit']), JSON_THROW_ON_ERROR),
            json_encode(array_values($accounts['credit']), JSON_THROW_ON_ERROR), $supplierId]);
        if ($stmt->fetchColumn()) {
            throw new PostingException('stock_acquisition_case_conflict',
                'Pro tyto účty už existuje skladové vypořádání v tomto období. Použijte jeho položky a vazby.', 409);
        }
    }

    public static function receipt(PDO $pdo, int $supplierId, int $documentId): void
    {
        $cases = $pdo->prepare(
            "SELECT 1 FROM stock_document_lines l
             JOIN stock_acquisition_cases c ON c.supplier_id = l.supplier_id AND c.stock_document_line_id = l.id
             WHERE l.supplier_id = ? AND l.document_id = ? AND c.status = 'confirmed'
             LIMIT 1 FOR UPDATE"
        );
        $cases->execute([$supplierId, $documentId]);
        $events = $pdo->prepare(
            'SELECT 1 FROM stock_document_lines l
             JOIN stock_acquisition_events e ON e.supplier_id = l.supplier_id AND e.stock_document_line_id = l.id
             WHERE l.supplier_id = ? AND l.document_id = ? AND e.reversed_on IS NULL
             LIMIT 1 FOR UPDATE'
        );
        $events->execute([$supplierId, $documentId]);
        if ($cases->fetchColumn() || $events->fetchColumn()) {
            throw new StockException('stock_acquisition_case_managed', 'Před stornem příjemky zrušte její vypořádání pořízení.', 409);
        }
    }

    public static function match(PDO $pdo, int $supplierId, int $matchId): void
    {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM stock_acquisition_events
              WHERE supplier_id = ? AND stock_purchase_match_id = ? AND reversed_on IS NULL LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$supplierId, $matchId]);
        if ($stmt->fetchColumn()) {
            throw new StockException('stock_acquisition_case_managed', 'Nejdříve stornujte vypořádání pořízení, které používá toto párování.', 409);
        }
    }
}
