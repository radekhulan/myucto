<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Activation;

/**
 * Doklad zastoupený v počátečních stavech - převzatý z předchozího systému s vazbou na
 * otevírací zápis období (`journal_entries.source_type = 'opening'`).
 *
 * Typicky neuhrazená faktura z minulého roku, kterou převod přenesl kvůli saldu a párování
 * úhrad, nebo pokladní doklad počátečního stavu. Jeho částka už v deníku je (v počátečních
 * stavech), vlastní zápis mít nesmí: doúčtování by ji zapsalo podruhé. Jediná definice pro
 * počítadlo ({@see PendingBackfillCounter}) i obě doúčtování ({@see DocumentBackfill},
 * {@see CashBackfill}), aby se nerozešly.
 */
final class OpeningBalanceDocuments
{
    public const NOTE = 'Zastoupeno v počátečních stavech';

    /**
     * SQL podmínka „doklad není v počátečních stavech" pro WHERE nad tabulkou dokladu.
     *
     * @param 'invoice'|'purchase_invoice'|'cash' $docType typ dokladu v `journal_entry_document_links`
     * @param string $alias alias tabulky dokladu se sloupci `id` a `supplier_id`
     */
    public static function notInOpeningSql(string $docType, string $alias): string
    {
        return 'NOT ' . self::inOpeningSql($docType, $alias);
    }

    /**
     * SQL podmínka „doklad je v počátečních stavech" (vazba na živý otevírací zápis).
     *
     * @param 'invoice'|'purchase_invoice'|'cash' $docType typ dokladu v `journal_entry_document_links`
     * @param string $alias alias tabulky dokladu se sloupci `id` a `supplier_id`
     */
    public static function inOpeningSql(string $docType, string $alias): string
    {
        if (!in_array($docType, ['invoice', 'purchase_invoice', 'cash'], true) || preg_match('/^[a-z_][a-z0-9_]*$/', $alias) !== 1) {
            throw new \InvalidArgumentException('Neplatný typ dokladu nebo alias.');
        }
        return "EXISTS (SELECT 1 FROM journal_entry_document_links obd_l
                          JOIN journal_entries obd_e ON obd_e.id = obd_l.entry_id AND obd_e.supplier_id = obd_l.supplier_id
                         WHERE obd_l.supplier_id = {$alias}.supplier_id AND obd_l.doc_type = '{$docType}'
                           AND obd_l.doc_id = {$alias}.id AND obd_e.source_type = 'opening' AND obd_e.reversed_by IS NULL)";
    }

    /**
     * Otevírací zápis, ve kterém je doklad zastoupený (živý zápis `opening` s vazbou na doklad,
     * táž podmínka jako {@see inOpeningSql()}). Nejnovější, má-li doklad vazeb víc.
     *
     * @param 'invoice'|'purchase_invoice'|'cash' $docType
     * @return array{id:int, document_no:?string, entry_date:string}|null
     */
    public static function openingEntry(\PDO $pdo, int $supplierId, string $docType, int $docId): ?array
    {
        if (!in_array($docType, ['invoice', 'purchase_invoice', 'cash'], true)) {
            throw new \InvalidArgumentException('Neplatný typ dokladu.');
        }
        $stmt = $pdo->prepare(
            "SELECT e.id, e.document_no, e.entry_date
               FROM journal_entry_document_links l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.doc_type = ? AND l.doc_id = ?
                AND e.source_type = 'opening' AND e.reversed_by IS NULL
              ORDER BY e.id DESC LIMIT 1"
        );
        $stmt->execute([$supplierId, $docType, $docId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : [
            'id'          => (int) $row['id'],
            'document_no' => $row['document_no'] !== null ? (string) $row['document_no'] : null,
            'entry_date'  => (string) $row['entry_date'],
        ];
    }

    /**
     * Je doklad firmy v počátečních stavech? Táž podmínka jako {@see inOpeningSql()}.
     *
     * @param 'invoice'|'purchase_invoice'|'cash' $docType
     */
    public static function isInOpening(\PDO $pdo, int $supplierId, string $docType, int $docId): bool
    {
        $table = match ($docType) {
            'invoice'          => 'invoices',
            'purchase_invoice' => 'purchase_invoices',
            'cash'             => 'cash_documents',
            default            => throw new \InvalidArgumentException('Neplatný typ dokladu.'),
        };
        $stmt = $pdo->prepare("SELECT 1 FROM {$table} d WHERE d.id = ? AND d.supplier_id = ? AND " . self::inOpeningSql($docType, 'd'));
        $stmt->execute([$docId, $supplierId]);
        return $stmt->fetchColumn() !== false;
    }
    public static function xlsxImportedSql(string $docType, string $alias): string
    {
        if (!in_array($docType, ['invoice', 'purchase_invoice'], true) || preg_match('/^[a-z_][a-z0-9_]*$/D', $alias) !== 1) {
            throw new \InvalidArgumentException('Neplatný typ dokladu nebo alias.');
        }
        return "EXISTS (SELECT 1 FROM journal_entry_document_links ox
                         WHERE ox.supplier_id = {$alias}.supplier_id AND ox.doc_type = '{$docType}'
                           AND ox.doc_id = {$alias}.id AND ox.opening_account_id IS NOT NULL)";
    }

    public static function wasXlsxImported(\PDO $pdo, int $supplierId, string $docType, int $docId): bool
    {
        $table = match ($docType) {
            'invoice' => 'invoices',
            'purchase_invoice' => 'purchase_invoices',
            default => throw new \InvalidArgumentException('Neplatný typ dokladu.'),
        };
        $stmt = $pdo->prepare("SELECT 1 FROM {$table} d WHERE d.supplier_id = ? AND d.id = ? AND " . self::xlsxImportedSql($docType, 'd'));
        $stmt->execute([$supplierId, $docId]);
        return $stmt->fetchColumn() !== false;
    }

    public static function importedAccounts(\PDO $pdo, int $supplierId, string $docType, array $docIds): array
    {
        if ($docIds === [] || !in_array($docType, ['invoice', 'purchase_invoice'], true)) {
            return [];
        }
        $in = implode(',', array_fill(0, count($docIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT l.doc_id, a.account_code, l.opening_fx_rate, l.opening_amount
               FROM journal_entry_document_links l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
               JOIN chart_of_accounts a ON a.id = l.opening_account_id AND a.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.doc_type = ? AND l.doc_id IN ({$in})
                AND e.source_type = 'opening' AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
              ORDER BY e.entry_date, e.id"
        );
        $stmt->execute([$supplierId, $docType, ...$docIds]);
        return array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), null, 'doc_id');
    }

    public static function importedAccount(\PDO $pdo, int $supplierId, string $docType, int $docId): ?array
    {
        return self::importedAccounts($pdo, $supplierId, $docType, [$docId])[$docId] ?? null;
    }

}
