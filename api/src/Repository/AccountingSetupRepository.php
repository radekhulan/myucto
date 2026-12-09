<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Expense\ExpenseRuleText;
use PDO;

final class AccountingSetupRepository
{
    /**
     * Běh může mít víc schválených balíků (schvaluje se postupně). Přeúčtování historie
     * pracuje s posledním: nese nově schválená pravidla i ta, která už platí.
     */
    private const LATEST_BUNDLE_SQL = '(SELECT MAX(lb.id) FROM accounting_setup_rule_bundles lb
                                         WHERE lb.run_id = r.id AND lb.supplier_id = r.supplier_id)';
    private const BUNDLE_COUNT_SQL = '(SELECT COUNT(*) FROM accounting_setup_rule_bundles cb
                                        WHERE cb.run_id = r.id AND cb.supplier_id = r.supplier_id)';

    public function __construct(private readonly Connection $db) {}

    public function createRun(int $supplierId, int $jobId, array $scope, int $catalogVersion, int $userId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO accounting_setup_runs (supplier_id, job_id, scope_json, catalog_version, created_by)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$supplierId, $jobId, self::json($scope), $catalogVersion, $userId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    public function runByJob(int $jobId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM accounting_setup_runs WHERE job_id = ?');
        $stmt->execute([$jobId]);
        return $this->decode($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
    }

    public function findRun(int $supplierId, int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT r.*, b.id bundle_id, b.bundle_hash, ' . self::BUNDLE_COUNT_SQL . ' bundle_count,
                    j.status job_status, j.total_items, j.processed, j.created_count,
                    j.skipped_count, j.failed_count, j.current_step, j.last_error, j.log_text
               FROM accounting_setup_runs r JOIN import_jobs j ON j.id = r.job_id AND j.supplier_id = r.supplier_id
               LEFT JOIN accounting_setup_rule_bundles b ON b.id = ' . self::LATEST_BUNDLE_SQL . '
              WHERE r.id = ? AND r.supplier_id = ?'
        );
        $stmt->execute([$runId, $supplierId]);
        return $this->decode($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
    }

    /** @return list<array<string,mixed>> */
    public function listRuns(int $supplierId, int $limit = 10): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT r.*, b.id bundle_id, b.bundle_hash, ' . self::BUNDLE_COUNT_SQL . ' bundle_count,
                    j.status job_status, j.total_items, j.processed, j.created_count,
                    j.skipped_count, j.failed_count, j.current_step, j.last_error
               FROM accounting_setup_runs r JOIN import_jobs j ON j.id = r.job_id AND j.supplier_id = r.supplier_id
               LEFT JOIN accounting_setup_rule_bundles b ON b.id = ' . self::LATEST_BUNDLE_SQL . '
              WHERE r.supplier_id = ? ORDER BY r.id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $supplierId, PDO::PARAM_INT);
        $stmt->bindValue(2, max(1, min(50, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return array_map(fn (array $row): array => $this->decode($row) ?? [], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function completeRun(int $runId, string $inputHash, string $chartHash, string $rulesHash, array $summary): void
    {
        $this->db->pdo()->prepare(
            'UPDATE accounting_setup_runs
                SET input_hash = ?, chart_hash = ?, rules_hash = ?, summary_json = ?, completed_at = NOW()
              WHERE id = ?'
        )->execute([$inputHash, $chartHash, $rulesHash, self::json($summary), $runId]);
    }

    public function addProposal(
        int $runId,
        int $supplierId,
        string $type,
        string $signature,
        string $title,
        float $confidence,
        int $count,
        float $amount,
        array $proposal,
        array $evidence,
        bool $isSafe = false,
    ): void {
        $this->db->pdo()->prepare(
            'INSERT INTO accounting_setup_proposals
                (run_id, supplier_id, proposal_type, signature, title, confidence, occurrence_count,
                 affected_amount, is_safe, proposal_json, evidence_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE title = VALUES(title), confidence = VALUES(confidence),
                 occurrence_count = VALUES(occurrence_count), affected_amount = VALUES(affected_amount),
                 is_safe = VALUES(is_safe), proposal_json = VALUES(proposal_json), evidence_json = VALUES(evidence_json)'
        )->execute([
            $runId, $supplierId, $type, $signature, mb_substr($title, 0, 190), $confidence, $count,
            round($amount, 2), $isSafe ? 1 : 0, self::json($proposal), self::json($evidence),
        ]);
    }

    /**
     * Otisky návrhů, které účetní u firmy zamítla (v kterémkoli běhu).
     *
     * @return array<string,true> klíč `typ|otisk`
     */
    public function rejectedSignatures(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT DISTINCT proposal_type, signature FROM accounting_setup_proposals
              WHERE supplier_id = ? AND decision = 'rejected'"
        );
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['proposal_type'] . '|' . $row['signature']] = true;
        }
        return $out;
    }

    /** @param list<int> $proposalIds @return int počet zamítnutých */
    public function reject(int $supplierId, int $runId, array $proposalIds, int $userId): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $proposalIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "UPDATE accounting_setup_proposals SET decision = 'rejected', decided_by = ?, decided_at = NOW()
              WHERE supplier_id = ? AND run_id = ? AND decision = 'pending'
                AND proposal_type <> 'data_quality' AND id IN ({$placeholders})"
        );
        $stmt->execute([$userId, $supplierId, $runId, ...$ids]);
        return $stmt->rowCount();
    }

    /**
     * Nerozhodnuté bezpečné návrhy posledního dokončeného běhu (připomínka na nástěnce).
     *
     * @return array{run_id:int,count:int,completed_at:string}|null
     */
    public function pendingSafeSummary(int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT r.id, r.completed_at,
                    (SELECT COUNT(*) FROM accounting_setup_proposals p
                      WHERE p.supplier_id = r.supplier_id AND p.run_id = r.id
                        AND p.decision = 'pending' AND p.is_safe = 1) safe_count
               FROM accounting_setup_runs r
              WHERE r.supplier_id = ? AND r.completed_at IS NOT NULL
              ORDER BY r.id DESC LIMIT 1"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (int) $row['safe_count'] === 0) {
            return null;
        }
        return ['run_id' => (int) $row['id'], 'count' => (int) $row['safe_count'], 'completed_at' => (string) $row['completed_at']];
    }

    /** @return list<array<string,mixed>> */
    public function proposals(int $supplierId, int $runId, ?string $type = null): array
    {
        $sql = 'SELECT * FROM accounting_setup_proposals WHERE supplier_id = ? AND run_id = ?';
        $params = [$supplierId, $runId];
        if ($type !== null) {
            $sql .= ' AND proposal_type = ?';
            $params[] = $type;
        }
        $sql .= ' ORDER BY proposal_type, confidence DESC, occurrence_count DESC, id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return array_map(fn (array $row): array => $this->decode($row) ?? [], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findProposal(int $supplierId, int $runId, int $proposalId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM accounting_setup_proposals WHERE id = ? AND run_id = ? AND supplier_id = ?'
        );
        $stmt->execute([$proposalId, $runId, $supplierId]);
        return $this->decode($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
    }

    public function updatePendingProposal(
        int $supplierId,
        int $runId,
        int $proposalId,
        string $title,
        array $proposal,
    ): bool {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE accounting_setup_proposals p
                SET p.title = ?, p.proposal_json = ?
              WHERE p.id = ? AND p.run_id = ? AND p.supplier_id = ? AND p.decision = 'pending'"
        );
        $stmt->execute([
            mb_substr($title, 0, 190),
            self::json($proposal),
            $proposalId,
            $runId,
            $supplierId,
        ]);
        if ($stmt->rowCount() > 0) {
            return true;
        }
        $check = $this->db->pdo()->prepare(
            "SELECT 1 FROM accounting_setup_proposals p
              WHERE p.id = ? AND p.run_id = ? AND p.supplier_id = ? AND p.decision = 'pending'"
        );
        $check->execute([$proposalId, $runId, $supplierId]);
        return $check->fetchColumn() !== false;
    }

    public function updatePendingChartProposal(
        int $supplierId,
        int $runId,
        int $proposalId,
        string $title,
        array $proposal,
    ): bool {
        $pdo = $this->db->pdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT p.* FROM accounting_setup_proposals p
                  WHERE p.id = ? AND p.run_id = ? AND p.supplier_id = ?
                    AND p.proposal_type = 'chart_account' AND p.decision = 'pending'
                  FOR UPDATE"
            );
            $stmt->execute([$proposalId, $runId, $supplierId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                if ($ownTransaction) {
                    $pdo->commit();
                }
                return false;
            }

            $existing = self::decodeJson($row['proposal_json']) ?? [];
            $originalCode = trim((string) ($existing['account_code'] ?? ''));
            $currentCode = trim((string) ($existing['replacement_account_code'] ?? '')) ?: $originalCode;
            $targetCode = trim((string) ($proposal['replacement_account_code'] ?? '')) ?: $originalCode;
            $dependentIds = array_values(array_unique(array_filter(
                array_map('intval', (array) ($existing['dependent_proposal_ids'] ?? [])),
                static fn (int $id): bool => $id > 0,
            )));
            $discoverDependencies = $dependentIds === [];

            $dependents = $pdo->prepare(
                "SELECT id, proposal_json FROM accounting_setup_proposals
                  WHERE run_id = ? AND supplier_id = ? AND decision = 'pending'
                    AND proposal_type IN ('expense_rule', 'posting_rule', 'bank_rule')
                  ORDER BY id FOR UPDATE"
            );
            $dependents->execute([$runId, $supplierId]);
            $update = $pdo->prepare(
                "UPDATE accounting_setup_proposals
                    SET proposal_json = ?
                  WHERE id = ? AND run_id = ? AND supplier_id = ? AND decision = 'pending'"
            );
            foreach ($dependents->fetchAll(PDO::FETCH_ASSOC) as $dependent) {
                $dependentId = (int) $dependent['id'];
                $payload = self::decodeJson($dependent['proposal_json']) ?? [];
                $tracked = in_array($dependentId, $dependentIds, true);
                $referencesCurrent = false;
                $changed = false;
                foreach (['target_account_code', 'debit_account_code', 'credit_account_code'] as $field) {
                    if (($tracked || $discoverDependencies) && trim((string) ($payload[$field] ?? '')) === $currentCode) {
                        $referencesCurrent = true;
                        if ($currentCode !== $targetCode) {
                            $payload[$field] = $targetCode;
                            $changed = true;
                        }
                    }
                }
                if (!$referencesCurrent) {
                    continue;
                }
                if (!$tracked) {
                    $dependentIds[] = $dependentId;
                }
                if (!$changed) {
                    continue;
                }
                $update->execute([self::json($payload), $dependentId, $runId, $supplierId]);
                if ($update->rowCount() !== 1) {
                    throw new \RuntimeException('proposal_dependency_changed');
                }
            }

            $proposal['dependent_proposal_ids'] = array_values(array_unique($dependentIds));
            $save = $pdo->prepare(
                "UPDATE accounting_setup_proposals
                    SET title = ?, proposal_json = ?
                  WHERE id = ? AND run_id = ? AND supplier_id = ? AND decision = 'pending'"
            );
            $save->execute([
                mb_substr($title, 0, 190),
                self::json($proposal),
                $proposalId,
                $runId,
                $supplierId,
            ]);
            if ($save->rowCount() !== 1 && self::json($existing) !== self::json($proposal)) {
                throw new \RuntimeException('proposal_changed');
            }
            if ($ownTransaction) {
                $pdo->commit();
            }
            return true;
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function approve(
        int $supplierId,
        int $runId,
        array $proposalIds,
        int $userId,
        array $existingExpenseRules = [],
    ): array
    {
        $pdo = $this->db->pdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $run = $this->findRun($supplierId, $runId);
            if ($run === null || $run['completed_at'] === null || $run['input_hash'] === null) {
                throw new \RuntimeException('analysis_not_completed');
            }
            $ids = array_values(array_unique(array_filter(array_map('intval', $proposalIds), static fn (int $id): bool => $id > 0)));
            if ($ids === [] && $existingExpenseRules === []) {
                throw new \InvalidArgumentException('proposal_selection_empty');
            }
            $rows = [];
            $placeholders = '';
            if ($ids !== []) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $pdo->prepare(
                    "SELECT * FROM accounting_setup_proposals
                      WHERE supplier_id = ? AND run_id = ? AND decision = 'pending' AND id IN ({$placeholders})
                      ORDER BY id FOR UPDATE"
                );
                $stmt->execute([$supplierId, $runId, ...$ids]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (count($rows) !== count($ids)) {
                    throw new \RuntimeException('proposal_selection_invalid');
                }
            }
            $payload = array_map(static fn (array $rule): array => [
                'proposal_id' => null,
                'type' => 'expense_rule',
                'source' => 'existing',
                'proposal' => $rule,
            ], $existingExpenseRules);
            foreach ($rows as $row) {
                $proposal = self::decodeJson($row['proposal_json']);
                $proposalId = (int) $row['id'];
                if ($row['proposal_type'] === 'expense_rule' && isset($proposal['description_contains'])) {
                    $proposal['description_contains'] = ExpenseRuleText::normalize('description_contains', $proposal['description_contains'], ['proposal_id' => $proposalId]);
                }
                $payload[] = ['proposal_id' => $proposalId, 'type' => (string) $row['proposal_type'], 'proposal' => $proposal];
            }
            $json = self::json($payload);
            $hash = hash('sha256', $json);
            $pdo->prepare(
                'INSERT INTO accounting_setup_rule_bundles
                    (run_id, supplier_id, bundle_hash, input_hash, payload_json, approved_by)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$runId, $supplierId, $hash, $run['input_hash'], $json, $userId]);
            $bundleId = (int) $pdo->lastInsertId();
            if ($ids !== []) {
                $pdo->prepare(
                    "UPDATE accounting_setup_proposals SET decision = 'approved', decided_by = ?, decided_at = NOW()
                      WHERE supplier_id = ? AND run_id = ? AND id IN ({$placeholders})"
                )->execute([$userId, $supplierId, $runId, ...$ids]);
            }
            if ($ownTransaction) {
                $pdo->commit();
            }
            return ['id' => $bundleId, 'bundle_hash' => $hash, 'input_hash' => $run['input_hash'], 'payload' => $payload];
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function findBundle(int $supplierId, int $bundleId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM accounting_setup_rule_bundles WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$bundleId, $supplierId]);
        return $this->decode($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
    }

    public function addReclassificationItem(int $jobId, int $bundleId, int $supplierId, int $invoiceId, string $status, ?array $before, ?array $after, ?int $entryId = null, ?string $errorCode = null, ?string $errorMessage = null): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO accounting_reclassification_items
                (job_id, bundle_id, supplier_id, purchase_invoice_id, status, before_json, after_json,
                 correction_entry_id, error_code, error_message)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), before_json = VALUES(before_json),
                 after_json = VALUES(after_json), correction_entry_id = VALUES(correction_entry_id),
                 error_code = VALUES(error_code), error_message = VALUES(error_message)'
        )->execute([
            $jobId, $bundleId, $supplierId, $invoiceId, $status,
            $before === null ? null : self::json($before), $after === null ? null : self::json($after),
            $entryId, $errorCode, $errorMessage === null ? null : mb_substr($errorMessage, 0, 500),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function reclassificationItems(int $supplierId, int $jobId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM accounting_reclassification_items WHERE supplier_id = ? AND job_id = ? ORDER BY id'
        );
        $stmt->execute([$supplierId, $jobId]);
        return array_map(fn (array $row): array => $this->decode($row) ?? [], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Záznamy přeúčtování mazání dokladu nebrání. Ostrý běh pak smazaný doklad nečeká a návrat
     * změn ho přeskočí. Stopu o smazání nese auditní log dokladu.
     */
    public function deleteReclassificationItems(int $supplierId, int $invoiceId): void
    {
        $this->db->pdo()->prepare(
            'DELETE FROM accounting_reclassification_items
              WHERE supplier_id = ? AND purchase_invoice_id = ?'
        )->execute([$supplierId, $invoiceId]);
    }

    /**
     * Záznam přeúčtování si zápis jen pamatuje a jeho smazání nebrání. Ostrý běh doklad bez
     * původního zápisu přeskočí podle otisku v before_json, návrat změn ho vykáže jako změněný.
     *
     * @param list<int> $entryIds
     */
    public function detachReclassificationItemsFromEntries(int $supplierId, array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }
        $marks = implode(',', array_fill(0, count($entryIds), '?'));
        $this->db->pdo()->prepare(
            "UPDATE accounting_reclassification_items SET correction_entry_id = NULL
              WHERE supplier_id = ? AND correction_entry_id IN ($marks)"
        )->execute([$supplierId, ...$entryIds]);
    }

    public function hasRollbackSnapshot(int $supplierId, int $jobId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) applied_count, COALESCE(SUM(before_json IS NOT NULL), 0) snapshot_count
               FROM accounting_reclassification_items
              WHERE supplier_id = ? AND job_id = ? AND status = 'applied'"
        );
        $stmt->execute([$supplierId, $jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $applied = (int) ($row['applied_count'] ?? 0);
        return $applied > 0 && $applied === (int) ($row['snapshot_count'] ?? 0);
    }

    public function deleteRollbackSnapshot(int $supplierId, int $jobId): int
    {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE accounting_reclassification_items
                SET before_json = NULL
              WHERE supplier_id = ? AND job_id = ? AND status = 'applied' AND before_json IS NOT NULL"
        );
        $stmt->execute([$supplierId, $jobId]);
        return $stmt->rowCount();
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function decode(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        foreach (['scope_json', 'summary_json', 'proposal_json', 'evidence_json', 'payload_json', 'before_json', 'after_json'] as $key) {
            if (array_key_exists($key, $row)) {
                $row[$key] = self::decodeJson($row[$key]);
            }
        }
        if (array_key_exists('is_safe', $row)) {
            $row['is_safe'] = (bool) $row['is_safe'];
        }
        foreach (['id', 'supplier_id', 'job_id', 'run_id', 'bundle_id', 'bundle_count', 'purchase_invoice_id', 'correction_entry_id'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (int) $row[$key];
            }
        }
        return $row;
    }

    private static function decodeJson(mixed $value): ?array
    {
        if ($value === null || is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);
        return is_array($decoded) ? $decoded : null;
    }
}
