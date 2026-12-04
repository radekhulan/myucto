<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class ClientDocumentCollectionRepository
{
    private const ACTIVE_SUBMISSION = "ps.status IN ('submitted', 'processing', 'processed')";

    public function __construct(private readonly Connection $db) {}

    /** @return ?array{enabled:bool,cadence_months:int,due_day:int,checklist:list<string>,reminders_enabled:bool} */
    public function settings(int $supplierId): ?array
    {
        $row = $this->schedule($supplierId);
        return $row === null ? null : [
            'enabled' => (bool) $row['enabled'],
            'cadence_months' => (int) $row['cadence_months'],
            'due_day' => (int) $row['due_day'],
            'checklist' => json_decode((string) $row['checklist'], true, flags: JSON_THROW_ON_ERROR),
            'reminders_enabled' => (bool) $row['reminders_enabled'],
        ];
    }

    /** @param list<string> $checklist */
    public function saveSettings(
        int $supplierId,
        bool $enabled,
        int $cadence,
        int $dueDay,
        array $checklist,
        bool $remindersEnabled,
        DateTimeImmutable $today,
    ): void {
        $this->transaction(function () use ($supplierId, $enabled, $cadence, $dueDay, $checklist, $remindersEnabled, $today): void {
            $current = self::startOfPeriod($today, $cadence);
            $previous = $current->modify("-$cadence months")->format('Y-m-d');
            $encoded = json_encode($checklist, JSON_THROW_ON_ERROR);
            $this->execute(
                'INSERT INTO client_document_collection_settings
                    (supplier_id, enabled, cadence_months, due_day, checklist, reminders_enabled, next_period_start, next_period_end)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE supplier_id = VALUES(supplier_id)',
                [$supplierId, (int) $enabled, $cadence, $dueDay, $encoded, (int) $remindersEnabled, $previous, $current->format('Y-m-d')],
            );
            $saved = $this->schedule($supplierId, true);
            $next = (bool) $saved['enabled'] ? (string) $saved['next_period_start'] : max($previous, (string) $saved['next_period_start']);
            $nextEnd = self::nextBoundary(new DateTimeImmutable($next), $cadence)->format('Y-m-d');
            $this->execute(
                'UPDATE client_document_collection_settings
                    SET enabled = ?, cadence_months = ?, due_day = ?, checklist = ?, reminders_enabled = ?,
                        next_period_start = ?, next_period_end = ?
                  WHERE supplier_id = ?',
                [(int) $enabled, $cadence, $dueDay, $encoded, (int) $remindersEnabled, $next, $nextEnd, $supplierId],
            );
            $this->createDueForSupplier($supplierId, $today);
        });
    }

    public function createDue(DateTimeImmutable $today): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT supplier_id FROM client_document_collection_settings WHERE enabled = 1 AND next_period_end <= ?
             ORDER BY next_period_end, supplier_id LIMIT 500',
        );
        $stmt->execute([$today->format('Y-m-d')]);
        $created = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $supplierId) {
            $created += $this->transaction(fn (): int => $this->createDueForSupplier((int) $supplierId, $today));
        }
        return $created;
    }

    /** @return list<array<string,mixed>> */
    public function periods(int $supplierId, ?string $before): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, period_start, period_end, due_date, state, no_documents, submitted_at, received_at
               FROM client_document_collections
              WHERE supplier_id = ?' . ($before === null ? '' : ' AND period_start < ?') . '
              ORDER BY period_start DESC LIMIT 25',
        );
        $stmt->execute($before === null ? [$supplierId] : [$supplierId, $before]);
        $periods = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($periods as &$period) {
            $period['id'] = (int) $period['id'];
            $period['no_documents'] = (bool) $period['no_documents'];
        }
        return $periods;
    }

    /** @return ?array<string,mixed> */
    public function period(int $supplierId, int $id): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, period_start, period_end, due_date, state, no_documents, submitted_at, received_at
               FROM client_document_collections WHERE supplier_id = ? AND id = ?',
        );
        $statement->execute([$supplierId, $id]);
        $period = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($period)) return null;
        $period['id'] = (int) $period['id'];
        $period['no_documents'] = (bool) $period['no_documents'];
        $stmt = $this->db->pdo()->prepare(
            'SELECT i.id, i.label, i.state, ps.id AS submission_id, d.original_name, ps.status AS submission_status
               FROM client_document_collection_items i
               LEFT JOIN client_document_collection_uploads u ON u.supplier_id = i.supplier_id AND u.item_id = i.id
               LEFT JOIN purchase_invoice_submissions ps ON ps.id = u.submission_id AND ps.supplier_id = u.supplier_id
               LEFT JOIN documents d ON d.id = ps.document_id AND d.supplier_id = ps.supplier_id
              WHERE i.supplier_id = ? AND i.collection_id = ?
              ORDER BY i.id, ps.id',
        );
        $stmt->execute([$supplierId, $id]);
        $items = [];
        foreach ($stmt as $row) {
            $itemId = (int) $row['id'];
            $items[$itemId] ??= ['id' => $itemId, 'label' => $row['label'], 'state' => $row['state'], 'uploads' => []];
            if ($row['submission_id'] !== null) {
                $items[$itemId]['uploads'][] = [
                    'id' => (int) $row['submission_id'],
                    'name' => $row['original_name'],
                    'status' => $row['submission_status'],
                ];
            }
        }
        $period['items'] = array_values($items);
        return $period;
    }

    /** @return array<int,array{pending:int,submitted:int,overdue:int,received:int}> */
    public function counts(array $supplierIds): array
    {
        if ($supplierIds === []) return [];
        $placeholders = implode(', ', array_fill(0, count($supplierIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "WITH open_counts AS (
                SELECT supplier_id, SUM(state = 'pending') pending, SUM(state = 'submitted') submitted,
                       SUM(state = 'pending' AND due_date < ?) overdue
                  FROM client_document_collections
                 WHERE supplier_id IN ($placeholders) AND state IN ('pending', 'submitted')
                 GROUP BY supplier_id
            ), latest AS (
                SELECT supplier_id, MAX(period_start) latest_start FROM client_document_collections
                 WHERE supplier_id IN ($placeholders) GROUP BY supplier_id
            )
             SELECT c.supplier_id, o.pending, o.submitted, o.overdue, (c.state = 'received') AS received
               FROM latest l
               JOIN client_document_collections c ON c.supplier_id = l.supplier_id AND c.period_start = l.latest_start
               LEFT JOIN open_counts o ON o.supplier_id = l.supplier_id",
        );
        $stmt->execute([date('Y-m-d'), ...$supplierIds, ...$supplierIds]);
        $counts = [];
        foreach ($stmt as $row) {
            $counts[(int) $row['supplier_id']] = [
                'pending' => (int) $row['pending'],
                'submitted' => (int) $row['submitted'],
                'overdue' => (int) $row['overdue'],
                'received' => (int) $row['received'],
            ];
        }
        return $counts;
    }

    public function lockedState(int $supplierId, int $collectionId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT state FROM client_document_collections WHERE supplier_id = ? AND id = ? FOR UPDATE',
        );
        $stmt->execute([$supplierId, $collectionId]);
        $state = $stmt->fetchColumn();
        return is_string($state) ? $state : null;
    }

    /** @return ?array{label:string,state:string} */
    public function findItem(int $supplierId, int $collectionId, int $itemId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT label, state FROM client_document_collection_items WHERE supplier_id = ? AND collection_id = ? AND id = ?',
        );
        $stmt->execute([$supplierId, $collectionId, $itemId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($item) ? $item : null;
    }

    public function updateItem(int $supplierId, int $itemId, string $state): void
    {
        $this->execute(
            'UPDATE client_document_collection_items SET state = ? WHERE supplier_id = ? AND id = ?',
            [$state, $supplierId, $itemId],
        );
    }

    public function linkSubmission(int $supplierId, int $itemId, int $submissionId): bool
    {
        if ($this->execute(
            'INSERT INTO client_document_collection_uploads (supplier_id, item_id, submission_id)
             SELECT ps.supplier_id, ?, ps.id
               FROM purchase_invoice_submissions ps
              WHERE ps.id = ? AND ps.supplier_id = ? AND ' . self::ACTIVE_SUBMISSION . '
             ON DUPLICATE KEY UPDATE submission_id = VALUES(submission_id)',
            [$itemId, $submissionId, $supplierId],
        ) > 0) return true;
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM client_document_collection_uploads u
               JOIN purchase_invoice_submissions ps ON ps.id = u.submission_id AND ps.supplier_id = u.supplier_id
              WHERE u.supplier_id = ? AND u.item_id = ? AND u.submission_id = ? AND ' . self::ACTIVE_SUBMISSION,
        );
        $stmt->execute([$supplierId, $itemId, $submissionId]);
        return (bool) $stmt->fetchColumn();
    }

    public function unlinkSubmission(int $supplierId, int $itemId, int $submissionId): void
    {
        $this->execute(
            'DELETE FROM client_document_collection_uploads WHERE supplier_id = ? AND item_id = ? AND submission_id = ?',
            [$supplierId, $itemId, $submissionId],
        );
    }

    /** @return list<array<string,mixed>> */
    public function reminderCandidates(string $today, string $cutoff): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT c.id, c.supplier_id, c.period_start, c.period_end, c.due_date
               FROM client_document_collection_settings s
               JOIN client_document_collections c ON c.supplier_id = s.supplier_id
              WHERE s.enabled = 1 AND s.reminders_enabled = 1 AND ' . self::reminderDueSql() . '
              ORDER BY COALESCE(c.last_reminded_at, c.due_date), c.id LIMIT 500',
        );
        $stmt->execute([$today, $cutoff]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int,list<string>> */
    public function reminderRecipients(array $supplierIds): array
    {
        if ($supplierIds === []) return [];
        $placeholders = implode(', ', array_fill(0, count($supplierIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT DISTINCT us.supplier_id, u.email
               FROM user_suppliers us
               JOIN users u ON u.id = us.user_id AND u.is_active = 1
               JOIN roles dr ON dr.id = u.role_id AND dr.role_type = 'client'
               JOIN roles r ON r.id = COALESCE(us.role_id, dr.id) AND r.role_type = 'client' AND r.is_active = 1
               JOIN role_permissions p ON p.role_id = r.id AND p.permission_key = 'documents.submit' AND p.access_level = 2
              WHERE us.supplier_id IN ($placeholders)",
        );
        $stmt->execute($supplierIds);
        $recipients = [];
        foreach ($stmt as $row) {
            $email = trim((string) $row['email']);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $recipients[(int) $row['supplier_id']][] = $email;
            }
        }
        return $recipients;
    }

    public function claimReminder(int $supplierId, int $id, string $today, string $cutoff): bool
    {
        return $this->execute(
            'UPDATE client_document_collections c JOIN client_document_collection_settings s ON s.supplier_id = c.supplier_id
                SET c.last_reminded_at = NOW()
              WHERE c.supplier_id = ? AND c.id = ? AND s.enabled = 1 AND s.reminders_enabled = 1 AND ' . self::reminderDueSql(),
            [$supplierId, $id, $today, $cutoff],
        ) > 0;
    }

    /** @return array{missing:int,provided:int} */
    public function itemCounts(int $supplierId, int $collectionId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT SUM(i.state = \'missing\' AND NOT (' . self::linkedUploadExists() . ')) AS missing,
                    SUM(i.state = \'provided\' OR (' . self::linkedUploadExists() . ')) AS provided
               FROM client_document_collection_items i WHERE i.supplier_id = ? AND i.collection_id = ?',
        );
        $stmt->execute([$supplierId, $collectionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['missing' => (int) ($row['missing'] ?? 0), 'provided' => (int) ($row['provided'] ?? 0)];
    }

    public function submit(int $supplierId, int $collectionId, bool $noDocuments): void
    {
        $this->execute(
            "UPDATE client_document_collections SET state = 'submitted', no_documents = ?, submitted_at = NOW()
              WHERE supplier_id = ? AND id = ? AND state = 'pending'",
            [(int) $noDocuments, $supplierId, $collectionId],
        );
    }

    public function review(int $supplierId, int $collectionId, bool $received): void
    {
        $sql = $received
            ? "state = 'received', received_at = NOW()"
            : "state = 'pending', no_documents = 0, submitted_at = NULL, received_at = NULL";
        $this->execute("UPDATE client_document_collections SET $sql WHERE supplier_id = ? AND id = ?", [$supplierId, $collectionId]);
    }

    /** @template T @param callable():T $work @return T */
    public function transaction(callable $work): mixed
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) return $work();
        $pdo->beginTransaction();
        try {
            $value = $work();
            $pdo->commit();
            return $value;
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    private function schedule(int $supplierId, bool $lock = false): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM client_document_collection_settings WHERE supplier_id = ?' . ($lock ? ' FOR UPDATE' : ''),
        );
        $stmt->execute([$supplierId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function createDueForSupplier(int $supplierId, DateTimeImmutable $today): int
    {
        $schedule = $this->schedule($supplierId, true);
        if ($schedule === null || !(bool) $schedule['enabled']) return 0;
        $start = new DateTimeImmutable((string) $schedule['next_period_start']);
        $end = new DateTimeImmutable((string) $schedule['next_period_end']);
        $checklist = json_decode((string) $schedule['checklist'], true, flags: JSON_THROW_ON_ERROR);
        $dueOffset = (int) $schedule['due_day'] - 1;
        $created = 0;
        while ($end <= $today && $created < 24) {
            $this->execute(
                'INSERT INTO client_document_collections (supplier_id, period_start, period_end, due_date) VALUES (?, ?, ?, ?)',
                [$supplierId, $start->format('Y-m-d'), $end->modify('-1 day')->format('Y-m-d'), $end->modify("+$dueOffset days")->format('Y-m-d')],
            );
            $id = (int) $this->db->pdo()->lastInsertId();
            $values = implode(', ', array_fill(0, count($checklist), '(?, ?, ?)'));
            $params = [];
            foreach ($checklist as $label) {
                array_push($params, $supplierId, $id, $label);
            }
            $this->execute(
                "INSERT INTO client_document_collection_items (supplier_id, collection_id, label) VALUES $values",
                $params,
            );
            $start = $end;
            $end = self::nextBoundary($start, (int) $schedule['cadence_months']);
            $created++;
        }
        if ($created > 0) {
            $this->execute(
                'UPDATE client_document_collection_settings SET next_period_start = ?, next_period_end = ? WHERE supplier_id = ?',
                [$start->format('Y-m-d'), $end->format('Y-m-d'), $supplierId],
            );
        }
        return $created;
    }

    private static function startOfPeriod(DateTimeImmutable $day, int $cadence): DateTimeImmutable
    {
        $month = intdiv((int) $day->format('n') - 1, $cadence) * $cadence + 1;
        return $day->setDate((int) $day->format('Y'), $month, 1)->setTime(0, 0);
    }

    private static function nextBoundary(DateTimeImmutable $start, int $cadence): DateTimeImmutable
    {
        return self::startOfPeriod($start, $cadence)->modify("+$cadence months");
    }

    private static function linkedUploadExists(): string
    {
        return 'EXISTS (
            SELECT 1 FROM client_document_collection_uploads u
            JOIN purchase_invoice_submissions ps ON ps.id = u.submission_id AND ps.supplier_id = u.supplier_id
            WHERE u.supplier_id = i.supplier_id AND u.item_id = i.id AND ' . self::ACTIVE_SUBMISSION . ')';
    }

    private static function reminderDueSql(): string
    {
        return "c.state = 'pending' AND c.due_date < ? AND (c.last_reminded_at IS NULL OR c.last_reminded_at < ?)
            AND EXISTS (SELECT 1 FROM client_document_collection_items i
                WHERE i.supplier_id = c.supplier_id AND i.collection_id = c.id AND i.state = 'missing'
                  AND NOT (" . self::linkedUploadExists() . '))';
    }

    private function execute(string $sql, array $params): int
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }
}
