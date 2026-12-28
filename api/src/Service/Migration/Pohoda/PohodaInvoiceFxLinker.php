<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Pohoda;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\PohodaImportRepository;
use PDO;

final class PohodaInvoiceFxLinker
{
    private array $journal = [];

    public function __construct(private readonly Connection $db) {}

    public function entries(int $supplierId, int $year, array $revaluations, ?int $previousYear = null): ?array
    {
        if ($revaluations === []) {
            return [];
        }
        $previousYear ??= (new AccountingPeriodRepository($this->db))->fiscalCalendar($supplierId)->before($year);
        $journal = $this->journal[$supplierId][$year] ??= $this->journal($supplierId, $year, $previousYear);
        $entries = [];
        foreach ($revaluations as $fx) {
            $key = '|' . PohodaJournal::INTERNAL . '|' . $fx['number'] . '|' . $fx['date'];
            $lines = $journal[$year . $key] ?? $journal[$previousYear . $key] ?? [];
            $entry = (int) ($lines[0]['entry_id'] ?? 0);
            if ($entry === 0 || isset($entries[$entry]) || $lines[0]['entry_date'] !== $fx['date']) {
                return null;
            }
            $side = ($fx['side'] === 'debit') === ($fx['amount'] > 0) ? 'debit' : 'credit';
            $debit = $side === 'debit' ? $fx['account'] : $fx['counter'];
            $credit = $side === 'credit' ? $fx['account'] : $fx['counter'];
            $amount = abs($fx['amount']);
            if (count($lines) !== 2 || array_column($lines, 'account_code', 'side') != ['debit' => $debit, 'credit' => $credit]
                || array_map('floatval', array_column($lines, 'amount')) !== [$amount, $amount]) {
                return null;
            }
            $entries[$entry] = $fx;
        }
        return $entries;
    }

    private function journal(int $supplierId, int $year, int $previousYear): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT m.pohoda_key, e.id AS entry_id, e.entry_date, a.account_code, l.side, l.signed_amount AS amount
               FROM pohoda_import_map m
               LEFT JOIN journal_entries e ON e.id = m.target_id AND e.supplier_id = m.supplier_id
                  AND e.source_type = 'manual' AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
               LEFT JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
               LEFT JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
              WHERE m.supplier_id = ? AND m.kind = ? AND (m.pohoda_key LIKE ? OR m.pohoda_key LIKE ?)"
        );
        $suffix = '|' . PohodaJournal::INTERNAL . '|%';
        $stmt->execute([$supplierId, PohodaImportRepository::KIND_JOURNAL_ENTRY, $year . $suffix, $previousYear . $suffix]);
        $out = [];
        while ($line = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $out[$line['pohoda_key']][] = $line;
        }
        return $out;
    }

    public function link(int $supplierId, array $documents, ?int $userId): void
    {
        $rows = [];
        foreach ($documents as $docType => $byId) {
            foreach ($byId as $docId => $entries) {
                foreach ($entries as $entryId => $fx) {
                    $rows[] = [$supplierId, $entryId, $docType, $docId,
                        "Přecenění dokladu {$fx['number']} (převzato z Pohody)", $userId, $fx['basis']];
                }
            }
        }
        foreach (array_chunk($rows, 300) as $chunk) {
            $values = implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, 1, ?)'));
            $stmt = $this->db->pdo()->prepare(
                "INSERT INTO journal_entry_document_links
                    (supplier_id, entry_id, doc_type, doc_id, note, created_by, fx_revaluation, fx_basis_foreign)
                 VALUES {$values}
                 ON DUPLICATE KEY UPDATE
                    note = CASE WHEN note LIKE 'Úhrada interním dokladem % (převzato z Pohody)' THEN VALUES(note) ELSE note END,
                    fx_revaluation = 1, fx_basis_foreign = VALUES(fx_basis_foreign)"
            );
            $stmt->execute(array_merge(...$chunk));
        }
    }
}
