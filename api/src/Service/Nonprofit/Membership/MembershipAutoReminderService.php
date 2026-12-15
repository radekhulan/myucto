<?php

declare(strict_types=1);

namespace MyInvoice\Service\Nonprofit\Membership;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Nonprofit\Membership\MembershipBalanceRepository;
use MyInvoice\Repository\Nonprofit\Membership\MembershipListRepository;
use MyInvoice\Service\ActivityLogger;
use PDO;

/**
 * Automatické upomínky neuhrazených členských předpisů (krok cronu cron-send-reminders vedle upomínek faktur).
 *
 * Firma si je zapne v nastavení členství: první upomínka přijde `days_after_due` dní po splatnosti nejstaršího
 * otevřeného předpisu, další nejdřív po `interval_days` dnech od poslední upomínky (počítá se i ruční), nejvýše
 * `max_count` upomínek na jeden dluh. Dluh určuje {@see MembershipReconciliationService::overdueOpenClaims()} stejně
 * jako ruční náhled, takže předpis k prověření, stornovaný ani uhrazený se neupomíná. Upomínky se počítají od
 * splatnosti nejstaršího otevřeného předpisu: po úhradě a novém dluhu začíná počet znovu.
 *
 * Odeslání jde přes {@see MembershipReminderService::send()} (přepočet dluhu a příjemců, pětiminutová pojistka,
 * historie s is_automatic=1, audit). Souběžný běh pro tutéž firmu brání zámek GET_LOCK.
 */
final class MembershipAutoReminderService
{
    public const DEFAULTS = ['auto_enabled' => false, 'days_after_due' => 14, 'interval_days' => 14, 'max_count' => 3];
    public const AUDIT_SETTINGS = 'nonprofit_membership.reminder_settings_updated';
    public const AUDIT_RUN = 'nonprofit_membership.auto_reminders_run';
    private const BATCH = 500;
    private const LIMITS = ['days_after_due' => [1, 365], 'interval_days' => [1, 365], 'max_count' => [1, 10]];

    private readonly MembershipReconciliationService $reconciliation;

    public function __construct(
        private readonly Connection $db,
        private readonly MembershipReminderService $reminders,
        private readonly ActivityLogger $activity,
        private readonly ?string $today = null,
    ) {
        $this->reconciliation = new MembershipReconciliationService(new MembershipBalanceRepository($db));
    }

    /** @return array{auto_enabled:bool,days_after_due:int,interval_days:int,max_count:int} */
    public function settings(int $supplier): array
    {
        $q = $this->db->pdo()->prepare('SELECT auto_enabled,days_after_due,interval_days,max_count FROM nonprofit_membership_reminder_settings WHERE supplier_id=?');
        $q->execute([$supplier]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return self::DEFAULTS;
        return ['auto_enabled' => (int) $row['auto_enabled'] === 1, 'days_after_due' => (int) $row['days_after_due'],
            'interval_days' => (int) $row['interval_days'], 'max_count' => (int) $row['max_count']];
    }

    /** Uloží nastavení firmy; přijímá právě klíče DEFAULTS. */
    public function saveSettings(int $supplier, mixed $input, int $actor, ?string $ip = null, string $agent = ''): array
    {
        if (!is_array($input) || array_diff(array_keys($input), array_keys(self::DEFAULTS)) !== [] || count($input) !== count(self::DEFAULTS)) {
            throw new MembershipException('nonprofit_membership_reminder_settings_invalid', 'Nastavení upomínek přijímá zapnutí, počet dní po splatnosti, interval a nejvyšší počet upomínek.');
        }
        if (!is_bool($input['auto_enabled'])) throw new MembershipException('nonprofit_membership_reminder_settings_invalid', 'Zapnutí automatických upomínek musí být ano, nebo ne.');
        $values = ['auto_enabled' => $input['auto_enabled']];
        foreach (self::LIMITS as $key => [$min, $max]) {
            $value = $input[$key];
            if (!is_int($value) || $value < $min || $value > $max) {
                throw new MembershipException('nonprofit_membership_reminder_settings_invalid', "Hodnota {$key} musí být celé číslo od {$min} do {$max}.", 422, ['field' => $key, 'min' => $min, 'max' => $max]);
            }
            $values[$key] = $value;
        }
        $before = $this->settings($supplier);
        $this->db->pdo()->prepare('INSERT INTO nonprofit_membership_reminder_settings(supplier_id,auto_enabled,days_after_due,interval_days,max_count,updated_by)
            VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE auto_enabled=VALUES(auto_enabled),days_after_due=VALUES(days_after_due),
            interval_days=VALUES(interval_days),max_count=VALUES(max_count),updated_by=VALUES(updated_by)')
            ->execute([$supplier, $values['auto_enabled'] ? 1 : 0, $values['days_after_due'], $values['interval_days'], $values['max_count'], $actor]);
        $this->activity->log(self::AUDIT_SETTINGS, $actor, 'supplier', $supplier, ['before' => $before, 'after' => $values], $ip, $agent, $supplier);
        return $values;
    }

    /**
     * Běh cronu: všechny firmy se zapnutými automatickými upomínkami (nebo jedna). Chyba jedné firmy ostatní nezastaví.
     * @return array{suppliers:int,candidates:int,sent:int,skipped:array<string,int>,failed:int,errors:int,dry_run:bool}
     */
    public function run(?int $onlySupplier = null, bool $dryRun = false): array
    {
        $sql = 'SELECT supplier_id FROM nonprofit_membership_reminder_settings WHERE auto_enabled=1' . ($onlySupplier !== null ? ' AND supplier_id=?' : '') . ' ORDER BY supplier_id';
        $q = $this->db->pdo()->prepare($sql);
        $q->execute($onlySupplier !== null ? [$onlySupplier] : []);
        $report = ['suppliers' => 0, 'candidates' => 0, 'sent' => 0, 'skipped' => [], 'failed' => 0, 'errors' => 0, 'dry_run' => $dryRun];
        foreach (array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)) as $supplier) {
            $report['suppliers']++;
            try {
                $one = $this->runSupplier($supplier, $dryRun);
            } catch (\Throwable $e) {
                $report['errors']++;
                $this->activity->log(self::AUDIT_RUN, null, 'supplier', $supplier, ['error' => mb_substr($e->getMessage(), 0, 500)], null, 'cron-send-reminders', $supplier);
                continue;
            }
            $report['candidates'] += $one['candidates'];
            $report['sent'] += $one['sent'];
            $report['failed'] += $one['failed'];
            foreach ($one['skipped'] as $reason => $count) $report['skipped'][$reason] = ($report['skipped'][$reason] ?? 0) + $count;
        }
        return $report;
    }

    /** @return array{candidates:int,sent:int,skipped:array<string,int>,failed:int,eligible:list<int>} */
    public function runSupplier(int $supplier, bool $dryRun = false): array
    {
        $settings = $this->settings($supplier);
        $result = ['candidates' => 0, 'sent' => 0, 'skipped' => [], 'failed' => 0, 'eligible' => []];
        if (!$settings['auto_enabled']) return $result;
        $lock = 'myucto_nmrem_auto_' . $supplier;
        $got = $this->db->pdo()->query('SELECT GET_LOCK(' . $this->db->pdo()->quote($lock) . ',0)')->fetchColumn();
        if ((int) $got !== 1) { $result['skipped']['locked'] = 1; return $result; }
        try {
            $today = new \DateTimeImmutable($this->today());
            $cutoff = $today->modify('-' . $settings['days_after_due'] . ' days')->format('Y-m-d');
            $intervalCutoff = $today->modify('-' . ($settings['interval_days'] - 1) . ' days')->format('Y-m-d');
            $after = 0;
            do {
                $chunk = $this->candidateChunk($supplier, $cutoff, $after);
                if ($chunk === []) break;
                $after = $chunk[array_key_last($chunk)];
                $debts = $this->reconciliation->overdueOpenClaims($supplier, $chunk, $cutoff);
                if ($debts === []) continue;
                $oldest = array_map(static fn (array $claims): string => min(array_column($claims, 'due_date')), $debts);
                $history = $this->history($supplier, array_keys($debts), min($oldest));
                $eligible = [];
                foreach ($debts as $member => $_claims) {
                    $result['candidates']++;
                    $sent = array_values(array_filter($history[$member] ?? [], static fn (string $at): bool => substr($at, 0, 10) > $oldest[$member]));
                    if (count($sent) >= $settings['max_count']) { $result['skipped']['max_reached'] = ($result['skipped']['max_reached'] ?? 0) + 1; continue; }
                    $last = ($history[$member] ?? []) === [] ? null : max($history[$member]);
                    if ($last !== null && substr($last, 0, 10) >= $intervalCutoff) { $result['skipped']['interval'] = ($result['skipped']['interval'] ?? 0) + 1; continue; }
                    $eligible[] = $member;
                }
                $result['eligible'] = [...$result['eligible'], ...$eligible];
                if ($dryRun || $eligible === []) continue;
                $sent = $this->reminders->send($supplier, $eligible, null, null, 'cron-send-reminders', automatic: true);
                $result['sent'] += count($sent['sent']);
                $result['failed'] += count($sent['failed']);
                foreach ($sent['skipped'] as $row) $result['skipped'][$row['reason']] = ($result['skipped'][$row['reason']] ?? 0) + 1;
            } while (count($chunk) === self::BATCH);
        } finally {
            $this->db->pdo()->query('SELECT RELEASE_LOCK(' . $this->db->pdo()->quote($lock) . ')');
        }
        if (!$dryRun && $result['candidates'] > 0) {
            $this->activity->log(self::AUDIT_RUN, null, 'supplier', $supplier, ['settings' => $settings, 'candidates' => $result['candidates'],
                'sent' => $result['sent'], 'skipped' => $result['skipped'], 'failed' => $result['failed']], null, 'cron-send-reminders', $supplier);
        }
        return $result;
    }

    /** Členové (nevymazaní) s nestornovaným předpisem splatným před $cutoff, po dávkách v pořadí ID. @return list<int> */
    private function candidateChunk(int $supplier, string $cutoff, int $after): array
    {
        $erased = MembershipListRepository::erasedSql('m');
        $q = $this->db->pdo()->prepare("SELECT DISTINCT k.member_id FROM nonprofit_membership_charge_claims k FORCE INDEX(ix_nmclaim_member)
            JOIN nonprofit_membership_charge_operations o ON o.supplier_id=k.supplier_id AND o.id=k.operation_id AND o.operation='issue'
            JOIN nonprofit_members m ON m.supplier_id=k.supplier_id AND m.id=k.member_id
            JOIN clients c ON c.supplier_id=m.supplier_id AND c.id=m.client_id
            LEFT JOIN nonprofit_membership_charge_claims r ON r.supplier_id=k.supplier_id AND r.original_claim_id=k.id AND r.kind='reversal'
            WHERE k.supplier_id=? AND k.member_id>? AND k.kind='issue' AND r.id IS NULL AND o.due_date<? AND NOT {$erased}
            ORDER BY k.member_id LIMIT " . self::BATCH);
        $q->execute([$supplier, $after, $cutoff]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Odeslané upomínky (ruční i automatické) od data $since. @param list<int> $members @return array<int,list<string>> */
    private function history(int $supplier, array $members, string $since): array
    {
        $marks = implode(',', array_fill(0, count($members), '?'));
        $q = $this->db->pdo()->prepare("SELECT member_id,sent_at FROM nonprofit_membership_reminders FORCE INDEX(ix_nmrem_member)
            WHERE supplier_id=? AND member_id IN ({$marks}) AND sent_at>=?");
        $q->execute([$supplier, ...$members, $since]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['member_id']][] = (string) $row['sent_at'];
        return $out;
    }

    private function today(): string
    {
        return $this->today ?? date('Y-m-d');
    }
}
