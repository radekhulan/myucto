<?php

declare(strict_types=1);

namespace MyInvoice\Service\TaxEvidence;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\CashJournalRepository;
use MyInvoice\Service\Accounting\AccountingPeriodStatus;
use MyInvoice\Service\ActivityLogger;
use PDO;

final readonly class CashJournalOpeningService
{
    public function __construct(
        private Connection $db,
        private CashJournalRepository $journal,
        private CashJournalAccounts $catalog,
        private ActivityLogger $logger,
    ) {}

    private function accounts(int $sid, string $day): array
    {
        return $this->catalog->load($sid, $this->journal->matchingStatementIds($sid), $day)['accounts'];
    }

    private function lockReason(int $sid, string $day, bool $write = false): ?string
    {
        $pdo = $this->db->pdo();
        $year = (int) substr($day, 0, 4);
        $q = $pdo->prepare("SELECT year FROM tax_evidence_closings WHERE supplier_id = ? AND year >= ? AND status = 'final' ORDER BY year LIMIT 1");
        $q->execute([$sid, $year]);
        $closed = $q->fetchColumn();
        if ($closed !== false) return TaxEvidenceYearLock::message((int) $closed);
        $q = $pdo->prepare('SELECT locked_until FROM accounting_supplier_settings WHERE supplier_id = ?' . ($write ? ' FOR UPDATE' : ''));
        $q->execute([$sid]);
        if ((string) $q->fetchColumn() >= $day) return 'Zvolené datum je zamčené.';
        $q = $pdo->prepare('SELECT status FROM accounting_periods WHERE supplier_id = ? AND starts_on <= ? AND ends_on >= ?' . ($write ? ' FOR UPDATE' : ''));
        $q->execute([$sid, $day, $day]);
        if (AccountingPeriodStatus::isClosed((string) $q->fetchColumn())) return 'Účetní období je uzavřené.';
        return null;
    }

    public function overview(int $sid, string $day): array
    {
        $q = $this->db->pdo()->prepare(
            'SELECT id, effective_on, account_key, instrument, label, currency, amount, amount_czk, note,
                    active, cancelled, created_at, created_by, proof_name
               FROM tax_evidence_openings WHERE supplier_id = ? ORDER BY id DESC'
        );
        $q->execute([$sid]);
        $history = [];
        $accounts = $this->accounts($sid, $day);
        $previous = $this->journal->accountBalancesBefore($sid, $day);
        while ($entry = $q->fetch(PDO::FETCH_ASSOC)) {
            foreach (['active', 'cancelled'] as $name) $entry[$name] = (bool) $entry[$name];
            foreach (['amount', 'amount_czk'] as $name) $entry[$name] = (float) $entry[$name];
            $history[] = $entry;
            if ($entry['active'] && $entry['effective_on'] <= $day) {
                $accounts[$entry['account_key']] ??= array_intersect_key($entry, array_flip(['account_key', 'instrument', 'currency', 'label']))
                    + ['statement_amount' => null, 'statement_date' => null];
            }
        }
        foreach ($accounts as $key => &$account) {
            unset($account['aliases']);
            $account['previous_czk'] = $previous[$key] ?? 0.0;
        }
        unset($account);
        $prior = null;
        if (str_ends_with($day, '-01-01')) {
            $q = $this->db->pdo()->prepare("SELECT closing_balances FROM tax_evidence_closings WHERE supplier_id = ? AND year = ? AND status = 'final'");
            $q->execute([$sid, (int) substr($day, 0, 4) - 1]);
            $balances = json_decode((string) $q->fetchColumn(), true);
            if (isset($balances['bank'], $balances['cash'])) {
                $prior = ['bank' => (float) $balances['bank'], 'cash' => (float) $balances['cash']];
            }
        }
        $reason = $this->lockReason($sid, $day);
        return [
            'effective_on' => $day, 'revision' => (int) ($history[0]['id'] ?? 0), 'locked' => $reason !== null,
            'lock_reason' => $reason, 'accounts' => array_values($accounts), 'history' => $history, 'prior_closing' => $prior,
        ];
    }

    public function closingSuggestions(int $sid, int $year): array
    {
        if (!$this->db->hasTable('tax_evidence_openings')) return [];
        $q = $this->db->pdo()->prepare(
            'SELECT instrument, MIN(effective_on) FROM tax_evidence_openings
              WHERE supplier_id = ? AND active = 1 AND effective_on <= ? GROUP BY instrument'
        );
        $q->execute([$sid, "$year-12-31"]);
        $first = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!$first) return [];
        $out = [];
        foreach (['opening_balances' => "$year-01-01", 'closing_balances' => ($year + 1) . '-01-01'] as $field => $day) {
            $end = $field === 'closing_balances';
            $plan = $this->journal->balancePlan($sid, $day, $day, $end);
            $prior = (new \DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
            if ($this->journal->unpricedCurrencyDays($sid, $prior, 1, $plan)) continue;
            $this->journal->loadHistory($sid, $day, false, $plan);
            foreach ($first as $instrument => $date) {
                if (!$end && $date > $day) continue;
                $value = $plan->opening()[$instrument] ?? null;
                if ($value !== null && $value >= 0) $out[] = ['field' => $field, 'instrument' => $instrument, 'value' => $value];
            }
        }
        return $out;
    }

    public function preview(int $sid, string $day, array $rows): array
    {
        $accounts = $this->accounts($sid, $day);
        $out = [];
        foreach ($rows as $row) {
            $key = CashJournalAccounts::resolve($accounts, $row);
            if (isset($out[$key])) throw new \InvalidArgumentException('Stejný účet nebo pokladna je v souboru vícekrát.');
            $out[$key] = ['account_key' => $key, 'amount' => $row['amount'], 'amount_czk' => $row['amount_czk']];
        }
        return ['rows' => array_values($out)];
    }

    private static function amount(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/^-?\d{1,12}(?:\.\d{1,2})?$/D', (string) $value)) {
            throw new \InvalidArgumentException('Zadejte částku s nejvýše 12 číslicemi před a dvěma za desetinnou čárkou.');
        }
        return number_format((float) $value, 2, '.', '');
    }

    public function save(int $sid, string $day, int $revision, array $rows, array $proofs, ?int $userId): array
    {
        if (!$rows || !array_is_list($rows) || count($rows) > 100) throw new \InvalidArgumentException('Vyberte jeden až sto stavů.');
        return TaxEvidenceYearLock::synchronized($this->db, $sid, function () use ($sid, $day, $revision, $rows, $proofs, $userId): array {
            if (($reason = $this->lockReason($sid, $day, true)) !== null) throw new \DomainException($reason);
            $pdo = $this->db->pdo();
            $q = $pdo->prepare('SELECT MAX(id) FROM tax_evidence_openings WHERE supplier_id = ?');
            $q->execute([$sid]);
            if ((int) $q->fetchColumn() !== $revision) throw new \DomainException('Počáteční stavy se mezitím změnily. Načtěte je znovu.');
            $accounts = $this->accounts($sid, $day);
            $q = $pdo->prepare(
                'SELECT id, account_key, instrument, currency, label, amount, amount_czk, note, proof_name, proof_mime, proof_ref
                   FROM tax_evidence_openings WHERE supplier_id = ? AND active = 1 AND effective_on = ? FOR UPDATE'
            );
            $q->execute([$sid, $day]);
            $existing = array_column($q->fetchAll(PDO::FETCH_ASSOC), null, 'account_key');
            $retire = $pdo->prepare('UPDATE tax_evidence_openings SET active = 0 WHERE supplier_id = ? AND id = ? AND active = 1');
            $insert = $pdo->prepare(
                'INSERT INTO tax_evidence_openings (supplier_id, effective_on, account_key, instrument, label, currency,
                    amount, amount_czk, note, active, cancelled, created_by, proof_name, proof_mime, proof_content, proof_ref)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            );
            $batch = [];
            foreach ($rows as $index => $row) {
                if (!is_array($row) || !is_string($key = $row['account_key'] ?? null) || isset($batch[$key])
                    || array_diff(array_keys($row), ['account_key', 'amount', 'amount_czk', 'note', 'cancel', 'remove_proof'])
                    || !is_bool($cancel = $row['cancel'] ?? false) || !is_bool($remove = $row['remove_proof'] ?? false)) {
                    throw new \InvalidArgumentException('Neplatný nebo duplicitní řádek počátečního stavu.');
                }
                $old = $existing[$key] ?? null;
                $account = $accounts[$key] ?? $old;
                if (!$account || ($cancel && !$old)) throw new \InvalidArgumentException('Účet, pokladna nebo původní stav nebyl nalezen.');
                $data = $cancel ? $old : $row;
                $amount = self::amount($data['amount'] ?? null);
                $czk = self::amount($data['amount_czk'] ?? ($account['currency'] === 'CZK' ? $amount : null));
                if (($account['currency'] === 'CZK' && $czk !== $amount) || (($amount <=> 0) !== ($czk <=> 0))) {
                    throw new \InvalidArgumentException('Částka a její korunová hodnota si neodpovídají.');
                }
                $note = $data['note'] ?? '';
                if (!is_string($note) || mb_strlen($note) > 500) throw new \InvalidArgumentException('Poznámka může mít nejvýše 500 znaků.');
                $proof = $proofs[$index] ?? null;
                if ($proof && ($remove || $cancel)) throw new \InvalidArgumentException('Přílohu nelze zároveň nahrát a odstranit.');
                $keep = !$cancel && !$remove && !$proof && isset($old['proof_name']);
                $batch[$key] = [
                    $sid, $day, $key, $account['instrument'], mb_substr($account['label'], 0, 255), $account['currency'],
                    $amount, $czk, trim($note), (int) !$cancel, (int) $cancel, $userId,
                    $keep ? $old['proof_name'] : ($proof['name'] ?? null), $keep ? $old['proof_mime'] : ($proof['mime'] ?? null),
                    $proof['bytes'] ?? null, $keep ? ($old['proof_ref'] ?? $old['id']) : null,
                ];
            }
            $ids = [];
            foreach ($batch as $key => $params) {
                if (isset($existing[$key])) $retire->execute([$sid, $existing[$key]['id']]);
                $insert->execute($params);
                $ids[$key] = (int) $pdo->lastInsertId();
            }
            $this->logger->log('tax_evidence.openings_saved', $userId, 'supplier', $sid,
                ['effective_on' => $day, 'ids' => array_values($ids)], supplierId: $sid);
            return ['saved' => count($ids)];
        });
    }

    public function proof(int $sid, int $id): ?array
    {
        $q = $this->db->pdo()->prepare(
            'SELECT p.proof_name, p.proof_mime, p.proof_content, o.effective_on
               FROM tax_evidence_openings o
               JOIN tax_evidence_openings p ON p.supplier_id = o.supplier_id AND p.id = COALESCE(o.proof_ref, o.id)
              WHERE o.supplier_id = ? AND o.id = ? AND p.proof_content IS NOT NULL'
        );
        $q->execute([$sid, $id]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
