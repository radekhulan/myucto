<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

use DateTimeImmutable;
use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Service\ActivityLogger;
use PDO;
use PDOException;

final class PurchaseRecurringContract
{
    private const POLICY_ENTITY = 'purchase_recurring_contract';
    private const DOCUMENT_ENTITY = 'purchase_recurring_contract_document';

    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseApprovalWorkflowSettingsRepository $settings,
        private readonly PurchaseApprovalRecurringReview $recurring,
        private readonly ActivityLogger $audit,
    ) {}

    public function read(int $supplierId, int $invoiceId): array
    {
        $invoice = $this->invoice($supplierId, $invoiceId);
        $policies = array_map(self::publicPolicy(...), $this->policies($supplierId, $invoice));
        $assignment = $this->document($supplierId, $invoiceId);
        $policy = $this->selectedPolicy($policies, $assignment);
        $check = $policy === null ? null : $this->check($supplierId, $invoice, $policy, $assignment);
        return [
            'currency' => $invoice['currency'],
            'issue_date' => $invoice['issue_date'],
            'invoice_status' => $invoice['status'],
            'current_account' => self::accountLabel($invoice),
            'policies' => $policies,
            'selected_policy' => $policy,
            'check' => $check,
            'assignment' => self::publicAssignment($assignment),
            'history' => $this->history($supplierId, $invoiceId, $policy['id'] ?? null),
        ];
    }

    public function savePolicy(int $supplierId, int $invoiceId, int $actorId, array $body): array
    {
        $reference = self::optionalText($body['contract_reference'] ?? '', 120, 'contract_reference');
        $name = self::requiredText($body['name'] ?? null, 120, 'name');
        $unit = $body['period_unit'] ?? null;
        if (!in_array($unit, ['month', 'quarter', 'year'], true)) self::invalid('period_unit');
        $from = self::date($body['valid_from'] ?? null, 'valid_from');
        $to = isset($body['valid_to']) ? self::date($body['valid_to'], 'valid_to') : null;
        if ($to !== null && $to < $from) self::invalid('valid_to');
        $min = self::amount($body['amount_min'] ?? null, 'amount_min');
        $max = self::amount($body['amount_max'] ?? null, 'amount_max');
        $limit = self::amount($body['period_limit'] ?? null, 'period_limit');
        if ($min !== null && $max !== null && self::minorUnits($min) > self::minorUnits($max)) self::invalid('amount_max');
        $accountMode = $body['account_mode'] ?? 'keep';
        $duplicates = $body['prevent_duplicates'] ?? true;
        if (!in_array($accountMode, ['keep', 'capture', 'clear'], true) || !is_bool($duplicates)) self::invalid('account_mode');
        $policyId = isset($body['id']) ? self::positiveId($body['id'], 'id') : null;
        $reason = $policyId === null ? null : self::requiredText($body['reason'] ?? null, 1000, 'reason');

        try {
            $saved = $this->transaction(function () use ($supplierId, $invoiceId, $actorId, $body, $policyId, $reference, $name, $unit, $from, $to, $min, $max, $limit, $accountMode, $duplicates, $reason): int {
                $invoice = $this->invoice($supplierId, $invoiceId, lock: true);
                $old = $policyId === null ? null : $this->findPolicy($supplierId, $policyId, $invoice, lock: true);
                if ($old !== null) $this->verifyRevision($old, $body['revision'] ?? null);
                if ($old !== null && $this->hasDocuments($supplierId, $policyId) && $unit !== $old['period_unit']) {
                    throw new PurchaseApprovalException('recurring_contract_period_locked', 'Typ období lze změnit před prvním přiřazením dokladu. Pro nový typ vytvořte novou politiku.', 409);
                }
                $account = match ($accountMode) {
                    'keep' => $old['expected_account'] ?? null,
                    'clear' => null,
                    'capture' => self::accountLabel($invoice) ?? self::invalid('account_mode'),
                };
                $data = [$reference, $name, $unit, $from, $to, $min, $max, $limit, $account, (int) $duplicates];
                $pdo = $this->db->pdo();
                if ($old === null) {
                    $stmt = $pdo->prepare(
                        'INSERT INTO purchase_recurring_contracts
                            (supplier_id, vendor_id, currency_id, document_kind, contract_reference, name, period_unit,
                             valid_from, valid_to, amount_min, amount_max, period_limit, expected_account, prevent_duplicates)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->execute([$supplierId, $invoice['vendor_id'], $invoice['currency_id'], $invoice['document_kind'], ...$data]);
                    $id = (int) $pdo->lastInsertId();
                } else {
                    $stmt = $pdo->prepare(
                        'UPDATE purchase_recurring_contracts SET contract_reference = ?, name = ?, period_unit = ?, valid_from = ?,
                                valid_to = ?, amount_min = ?, amount_max = ?, period_limit = ?, expected_account = ?,
                                prevent_duplicates = ?, revision = revision + 1 WHERE supplier_id = ? AND id = ?'
                    );
                    $stmt->execute([...$data, $supplierId, $policyId]);
                    $id = $policyId;
                }
                $this->log($supplierId, $actorId, $old === null ? 'policy_created' : 'policy_updated', self::POLICY_ENTITY, $id, [
                    'invoice_id' => $invoiceId, 'reason' => $reason, 'reference' => $reference,
                ]);
                return $id;
            });
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            throw new PurchaseApprovalException('recurring_contract_duplicate_scope', 'Pro tuto kombinaci dodavatele, měny, druhu a reference již politika existuje.', 409);
        }
        return $this->read($supplierId, $invoiceId) + ['saved_policy_id' => $saved];
    }

    public function state(int $supplierId, int $invoiceId, int $policyId, int $actorId, array $body): array
    {
        $reason = self::requiredText($body['reason'] ?? null, 1000, 'reason');
        $active = $body['active'] ?? null;
        if (!is_bool($active)) self::invalid('active');
        $this->transaction(function () use ($supplierId, $invoiceId, $policyId, $actorId, $body, $active, $reason): void {
            $invoice = $this->invoice($supplierId, $invoiceId, lock: true);
            $policy = $this->findPolicy($supplierId, $policyId, $invoice, lock: true);
            $this->verifyRevision($policy, $body['revision'] ?? null);
            if ((bool) $policy['active'] === $active) return;
            $this->db->pdo()->prepare('UPDATE purchase_recurring_contracts SET active = ?, revision = revision + 1 WHERE supplier_id = ? AND id = ?')
                ->execute([(int) $active, $supplierId, $policyId]);
            $this->log($supplierId, $actorId, $active ? 'policy_resumed' : 'policy_paused', self::POLICY_ENTITY, $policyId, [
                'invoice_id' => $invoiceId, 'reason' => $reason,
            ]);
        });
        return $this->read($supplierId, $invoiceId);
    }

    public function assign(int $supplierId, int $invoiceId, int $actorId, array $body): array
    {
        $policyId = isset($body['policy_id']) ? self::positiveId($body['policy_id'], 'policy_id') : null;
        $reason = self::requiredText($body['reason'] ?? null, 1000, 'reason');
        if (!array_key_exists('policy_id', $body)) self::invalid('policy_id');
        $this->transaction(function () use ($supplierId, $invoiceId, $actorId, $body, $policyId, $reason): void {
            $invoice = $this->invoice($supplierId, $invoiceId, lock: true);
            if ($invoice['status'] === 'cancelled') self::invalid('invoice_status');
            $old = $this->document($supplierId, $invoiceId);
            $pdo = $this->db->pdo();
            if ($policyId === null) {
                if ($old === null) return;
                $pdo->prepare('DELETE FROM purchase_recurring_contract_documents WHERE supplier_id = ? AND purchase_invoice_id = ?')
                    ->execute([$supplierId, $invoiceId]);
                $this->log($supplierId, $actorId, 'assignment_removed', self::DOCUMENT_ENTITY, $invoiceId, [
                    'policy_id' => (int) $old['contract_id'], 'period_start' => $old['period_start'], 'reason' => $reason,
                ]);
                return;
            }
            $policy = $this->findPolicy($supplierId, $policyId, $invoice, lock: true);
            if (!(bool) $policy['active']) self::invalid('active');
            $periodDate = isset($body['period_date']) ? self::date($body['period_date'], 'period_date') : $invoice['issue_date'];
            [$period] = self::period($periodDate, $policy['period_unit']);
            if ($old !== null && (int) $old['contract_id'] === $policyId && $old['period_start'] === $period) return;
            $pdo->prepare(
                'INSERT INTO purchase_recurring_contract_documents (supplier_id, purchase_invoice_id, contract_id, period_start)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE contract_id = VALUES(contract_id), period_start = VALUES(period_start),
                    exception_fingerprint = NULL, exception_reason = NULL, exception_by = NULL, exception_at = NULL'
            )->execute([$supplierId, $invoiceId, $policyId, $period]);
            $this->log($supplierId, $actorId, 'assignment_set', self::DOCUMENT_ENTITY, $invoiceId, [
                'policy_id' => $policyId, 'period_start' => $period, 'reason' => $reason,
            ]);
        });
        return $this->read($supplierId, $invoiceId);
    }

    public function exception(int $supplierId, int $invoiceId, int $actorId, array $body): array
    {
        $reason = self::requiredText($body['reason'] ?? null, 1000, 'reason');
        $fingerprint = $body['fingerprint'] ?? null;
        if (!is_string($fingerprint) || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1) self::invalid('fingerprint');
        $this->transaction(function () use ($supplierId, $invoiceId, $actorId, $reason, $fingerprint): void {
            $invoice = $this->invoice($supplierId, $invoiceId, lock: true);
            $assignment = $this->document($supplierId, $invoiceId);
            if ($assignment === null || $invoice['status'] === 'cancelled') self::invalid('assignment');
            $policy = self::publicPolicy($this->findPolicy($supplierId, (int) $assignment['contract_id'], $invoice, lock: true));
            $check = $this->check($supplierId, $invoice, $policy, $assignment);
            if (!$policy['active'] || $fingerprint !== $check['fingerprint'] || $check['issues'] === []) {
                throw new PurchaseApprovalException('recurring_contract_stale', 'Výsledek kontroly se mezitím změnil. Načtěte ho znovu.', 409);
            }
            if ($check['exception_active'] && $assignment['exception_reason'] === $reason) return;
            $this->db->pdo()->prepare(
                'UPDATE purchase_recurring_contract_documents SET exception_fingerprint = ?, exception_reason = ?,
                    exception_by = ?, exception_at = UTC_TIMESTAMP() WHERE supplier_id = ? AND purchase_invoice_id = ?'
            )->execute([$fingerprint, $reason, $actorId, $supplierId, $invoiceId]);
            $this->log($supplierId, $actorId, 'exception_recorded', self::DOCUMENT_ENTITY, $invoiceId, [
                'policy_id' => $policy['id'], 'period_start' => $check['period_start'], 'reason' => $reason,
                'issues' => $check['issues'], 'period_total' => $check['period_total'], 'fingerprint' => $fingerprint,
            ]);
        });
        return $this->read($supplierId, $invoiceId);
    }

    private function invoice(int $supplierId, int $invoiceId, bool $lock = false): array
    {
        if (!$this->settings->options($supplierId)['managed']) {
            throw new PurchaseApprovalException('recurring_contract_disabled', 'Řízený oběh dokladů není aktivní.', 404);
        }
        $query = $this->db->pdo()->prepare(
            'SELECT p.id, p.vendor_id, p.currency_id, p.document_kind, p.issue_date, p.vendor_invoice_number,
                    p.total_with_vat, p.status, p.payment_iban, p.payment_account_number, p.payment_bank_code, c.code AS currency
               FROM purchase_invoices p JOIN currencies c ON c.id = p.currency_id AND c.supplier_id = p.supplier_id
              WHERE p.supplier_id = ? AND p.id = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $query->execute([$supplierId, $invoiceId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($row === false) throw new PurchaseApprovalException('invoice_not_found', 'Doklad nebyl nalezen.', 404);
        return $row;
    }

    private function policies(int $supplierId, array $invoice): array
    {
        $query = $this->db->pdo()->prepare(
            'SELECT * FROM purchase_recurring_contracts WHERE supplier_id = ? AND vendor_id = ? AND currency_id = ? AND document_kind = ?
             ORDER BY contract_reference = \'\' DESC, name, id LIMIT 100'
        );
        $query->execute([$supplierId, $invoice['vendor_id'], $invoice['currency_id'], $invoice['document_kind']]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function findPolicy(int $supplierId, int $policyId, array $invoice, bool $lock): array
    {
        $query = $this->db->pdo()->prepare(
            'SELECT * FROM purchase_recurring_contracts WHERE supplier_id = ? AND id = ? AND vendor_id = ? AND currency_id = ?
             AND document_kind = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $query->execute([$supplierId, $policyId, $invoice['vendor_id'], $invoice['currency_id'], $invoice['document_kind']]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($row === false) throw new PurchaseApprovalException('recurring_contract_not_found', 'Politika pro tento doklad není dostupná.', 404);
        return $row;
    }

    private function document(int $supplierId, int $invoiceId): ?array
    {
        $query = $this->db->pdo()->prepare('SELECT * FROM purchase_recurring_contract_documents WHERE supplier_id = ? AND purchase_invoice_id = ?');
        $query->execute([$supplierId, $invoiceId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function hasDocuments(int $supplierId, int $policyId): bool
    {
        $query = $this->db->pdo()->prepare('SELECT 1 FROM purchase_recurring_contract_documents WHERE supplier_id = ? AND contract_id = ? LIMIT 1');
        $query->execute([$supplierId, $policyId]);
        return $query->fetchColumn() !== false;
    }

    private function selectedPolicy(array $policies, ?array $assignment): ?array
    {
        foreach ($policies as $policy) {
            if ($assignment !== null && $policy['id'] === (int) $assignment['contract_id']) return $policy;
            if ($assignment === null && $policy['contract_reference'] === '') return $policy;
        }
        return null;
    }

    private function check(int $supplierId, array $invoice, array $policy, ?array $assignment): array
    {
        [$from, $to] = self::period($assignment['period_start'] ?? $invoice['issue_date'], $policy['period_unit']);
        $base = [
            'period_start' => $from, 'period_end_exclusive' => $to, 'invoice_amount' => (float) $invoice['total_with_vat'],
            'period_total' => null, 'document_count' => null, 'issues' => [], 'possible_duplicates' => [],
            'status' => 'paused', 'fingerprint' => null, 'exception_active' => false,
        ];
        if (!$policy['active'] || $invoice['status'] === 'cancelled') return $base + ['document_cancelled' => $invoice['status'] === 'cancelled'];
        [$peerSql, $params] = $this->peerQuery($supplierId, $invoice, $policy, $from, $to);
        $pdo = $this->db->pdo();
        $sum = $pdo->prepare("SELECT COUNT(*) AS document_count, COALESCE(SUM(total_with_vat), 0.00) AS amount FROM ($peerSql) peers");
        $sum->execute($params);
        $totals = $sum->fetch(PDO::FETCH_ASSOC);
        $cents = self::minorUnits((string) $invoice['total_with_vat']);
        $periodCents = self::minorUnits((string) $totals['amount']) + $cents;
        $issues = [];
        if ($policy['valid_from'] >= $to || ($policy['valid_to'] !== null && $policy['valid_to'] < $from)) $issues[] = 'period_outside_contract';
        if ($policy['amount_min'] !== null && $cents < self::minorUnits($policy['amount_min'])) $issues[] = 'amount_below_minimum';
        if ($policy['amount_max'] !== null && $cents > self::minorUnits($policy['amount_max'])) $issues[] = 'amount_above_maximum';
        if ($policy['period_limit'] !== null && $periodCents > self::minorUnits($policy['period_limit'])) $issues[] = 'period_limit_exceeded';
        $account = self::normalizedAccount(self::accountLabel($invoice));
        if ($policy['expected_account'] !== null && self::normalizedAccount($policy['expected_account']) !== $account) {
            $issues[] = $account === null ? 'account_missing' : 'account_changed';
        }
        $duplicates = $policy['prevent_duplicates'] ? $this->duplicates($supplierId, $invoice, $peerSql, $params) : [];
        if ($duplicates !== []) $issues[] = 'possible_duplicate';
        $fingerprint = hash('sha256', json_encode([
            $policy['id'], $policy['revision'], (int) $invoice['id'], $invoice['vendor_invoice_number'], $invoice['issue_date'], $cents,
            $account, $from, $periodCents, $issues, array_column($duplicates, 'id'),
        ], JSON_THROW_ON_ERROR));
        return [
            'status' => $issues === [] ? 'clear' : 'review',
            'period_total' => $periodCents / 100,
            'document_count' => (int) $totals['document_count'] + 1,
            'issues' => $issues,
            'possible_duplicates' => $duplicates,
            'fingerprint' => $fingerprint,
            'exception_active' => $issues !== [] && $fingerprint === ($assignment['exception_fingerprint'] ?? null),
        ] + $base;
    }

    private function peerQuery(int $supplierId, array $invoice, array $policy, string $from, string $to): array
    {
        $columns = 'pi.id, pi.vendor_invoice_number, pi.issue_date, pi.total_with_vat';
        $scope = "pi.vendor_id = ? AND pi.currency_id = ? AND pi.document_kind = ? AND pi.id <> ?
                  AND pi.status IN ('draft','received','booked','paid')";
        $docScope = [$invoice['vendor_id'], $invoice['currency_id'], $invoice['document_kind'], $invoice['id']];
        $linked = "SELECT $columns FROM purchase_recurring_contract_documents a
                     JOIN purchase_invoices pi ON pi.id = a.purchase_invoice_id AND pi.supplier_id = a.supplier_id
                    WHERE a.supplier_id = ? AND a.contract_id = ? AND a.period_start = ? AND $scope";
        $params = [$supplierId, $policy['id'], $from, ...$docScope];
        if ($policy['contract_reference'] !== '') return [$linked, $params];
        $unassigned = "SELECT $columns FROM purchase_invoices pi
                        WHERE pi.supplier_id = ? AND $scope AND pi.issue_date >= ? AND pi.issue_date < ?
                          AND NOT EXISTS (SELECT 1 FROM purchase_recurring_contract_documents a
                                           WHERE a.supplier_id = pi.supplier_id AND a.purchase_invoice_id = pi.id)";
        return ["$linked UNION ALL $unassigned", [...$params, $supplierId, ...$docScope, $from, $to]];
    }

    private function duplicates(int $supplierId, array $invoice, string $peerSql, array $params): array
    {
        $query = $this->db->pdo()->prepare(
            "SELECT id, vendor_invoice_number, issue_date, total_with_vat FROM ($peerSql) candidates
             WHERE (vendor_invoice_number <> '' AND vendor_invoice_number = ?) OR total_with_vat = ?
             ORDER BY issue_date DESC, id DESC LIMIT 10"
        );
        $query->execute([...$params, $invoice['vendor_invoice_number'], $invoice['total_with_vat']]);
        $found = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[(int) $row['id']] = [
                'id' => (int) $row['id'], 'document_number' => $row['vendor_invoice_number'],
                'issue_date' => $row['issue_date'], 'total_with_vat' => (float) $row['total_with_vat'],
            ];
        }
        if ($invoice['vendor_invoice_number'] !== '') {
            $legacy = $this->recurring->review($supplierId, (int) $invoice['id'], null);
            foreach ($legacy['possible_duplicates'] ?? [] as $row) {
                if ($row['document_number'] === $invoice['vendor_invoice_number']) $found[$row['id']] = $row;
            }
        }
        ksort($found);
        return array_slice(array_values($found), 0, 10);
    }

    private function history(int $supplierId, int $invoiceId, ?int $policyId): array
    {
        $query = $this->db->pdo()->prepare(
            "SELECT a.id, a.action, a.payload, a.user_id, u.name AS user_name, a.created_at
               FROM activity_log a LEFT JOIN users u ON u.id = a.user_id
              WHERE a.supplier_id = ? AND a.action LIKE 'purchase.recurring_contract.%'
                AND ((a.entity_type = ? AND a.entity_id = ?) OR (a.entity_type = ? AND a.entity_id = ?))
              ORDER BY a.id DESC LIMIT 25"
        );
        $query->execute([$supplierId, self::DOCUMENT_ENTITY, $invoiceId, self::POLICY_ENTITY, $policyId]);
        return array_map(static function (array $row): array {
            $details = json_decode($row['payload'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            return [
                'id' => (int) $row['id'], 'event' => substr($row['action'], strlen('purchase.recurring_contract.')),
                'reason' => $details['reason'] ?? null, 'created_at' => $row['created_at'],
                'user_id' => isset($row['user_id']) ? (int) $row['user_id'] : null, 'user_name' => $row['user_name'],
            ];
        }, $query->fetchAll(PDO::FETCH_ASSOC));
    }

    private function verifyRevision(array $policy, mixed $revision): void
    {
        if (!is_int($revision) || $revision !== (int) $policy['revision']) {
            throw new PurchaseApprovalException('recurring_contract_stale', 'Politika se mezitím změnila. Načtěte ji znovu.', 409);
        }
    }

    private function log(int $supplierId, int $actorId, string $event, string $entity, int $id, array $details): void
    {
        $this->audit->log("purchase.recurring_contract.$event", $actorId ?: null, $entity, $id, $details, supplierId: $supplierId);
    }

    private function transaction(callable $change): mixed
    {
        $pdo = $this->db->pdo();
        $owner = !$pdo->inTransaction();
        if ($owner) $pdo->beginTransaction();
        try {
            $result = $change();
            if ($owner) $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($owner && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private static function publicPolicy(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'revision' => (int) $row['revision'],
            'active' => (bool) $row['active'], 'prevent_duplicates' => (bool) $row['prevent_duplicates'],
        ] + array_intersect_key($row, array_flip([
            'contract_reference', 'name', 'period_unit', 'valid_from', 'valid_to', 'amount_min', 'amount_max', 'period_limit', 'expected_account',
        ]));
    }

    private static function publicAssignment(?array $row): ?array
    {
        return $row === null ? null : [
            'policy_id' => (int) $row['contract_id'], 'period_start' => $row['period_start'], 'exception_reason' => $row['exception_reason'],
            'exception_at' => $row['exception_at'], 'exception_by' => isset($row['exception_by']) ? (int) $row['exception_by'] : null,
        ];
    }

    private static function period(string $date, string $unit): array
    {
        $when = new DateTimeImmutable($date);
        $month = (int) $when->format('n');
        $start = match ($unit) {
            'year' => $when->setDate((int) $when->format('Y'), 1, 1),
            'quarter' => $when->setDate((int) $when->format('Y'), 1 + 3 * intdiv($month - 1, 3), 1),
            default => $when->modify('first day of this month'),
        };
        $duration = match ($unit) {
            'year' => '+1 year',
            'quarter' => '+3 months',
            default => '+1 month',
        };
        return [$start->format('Y-m-d'), $start->modify($duration)->format('Y-m-d')];
    }

    private static function accountLabel(array $invoice): ?string
    {
        $iban = strtoupper((string) preg_replace('/\s+/', '', (string) $invoice['payment_iban']));
        if ($iban !== '') return $iban;
        $number = (string) preg_replace('/\s+/', '', (string) $invoice['payment_account_number']);
        $bank = trim((string) $invoice['payment_bank_code']);
        return $number !== '' && $bank !== '' ? "$number/$bank" : null;
    }

    private static function normalizedAccount(?string $account): ?string
    {
        if ($account === null) return null;
        if (preg_match('/^CZ[0-9]{22}$/D', $account) === 1) return 'CZ:' . substr($account, 4);
        if (preg_match('~^(?:(\d{1,6})-)?(\d{1,10})/(\d{4})$~D', $account, $parts) === 1) {
            return 'CZ:' . $parts[3] . str_pad($parts[1], 6, '0', STR_PAD_LEFT) . str_pad($parts[2], 10, '0', STR_PAD_LEFT);
        }
        return $account;
    }

    private static function positiveId(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 1) self::invalid($field);
        return $value;
    }

    private static function date(mixed $value, string $field): string
    {
        if (!is_string($value) || !IsoDate::isValid($value) || $value >= '9999-01-01') self::invalid($field);
        return $value;
    }

    private static function optionalText(mixed $value, int $max, string $field): string
    {
        if (!is_string($value) || mb_strlen($value) > $max) self::invalid($field);
        return trim($value);
    }

    private static function requiredText(mixed $value, int $max, string $field): string
    {
        $text = self::optionalText($value, $max, $field);
        if ($text === '') self::invalid($field);
        return $text;
    }

    private static function amount(mixed $value, string $field): ?string
    {
        if ($value === null) return null;
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,2})?$/D', (string) $value) !== 1) self::invalid($field);
        return (string) $value;
    }

    private static function minorUnits(string $amount): int
    {
        $negative = str_starts_with($amount, '-');
        [$integral, $fraction] = explode('.', ltrim($amount, '-'), 2) + [1 => ''];
        $cents = (int) $integral * 100 + (int) str_pad($fraction, 2, '0', STR_PAD_RIGHT);
        return $negative ? -$cents : $cents;
    }

    private static function invalid(string $field): never
    {
        throw new PurchaseApprovalException('invalid_recurring_contract', 'Zkontrolujte zadané údaje smluvní kontroly.', 422, [$field => ['Neplatná hodnota.']]);
    }
}
