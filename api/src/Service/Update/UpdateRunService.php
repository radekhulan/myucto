<?php

declare(strict_types=1);

namespace MyInvoice\Service\Update;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\NamedLockName;
use PDO;

/**
 * Historie aktualizací aplikace.
 *
 * Záznam vzniká při spuštění aktualizace z aplikace. Dokončí ho až {@see reconcile()},
 * který porovná skutečně běžící verzi s cílem: hlášení watcheru nebo workeru samo
 * o sobě úspěch nepotvrzuje. Verze nasazená mimo aplikaci se pozná podle změny
 * proti naposledy viděné verzi.
 */
final class UpdateRunService
{
    public const METHOD_MANUAL = 'manual';
    public const METHOD_AUTOMATIC = 'automatic';
    public const METHOD_EXTERNAL = 'external';

    private const META_LAST_SEEN = 'update_last_seen_version';

    /** Jak dlouho po spuštění čekat na výsledek, když už se nic nehlásí. */
    private const SILENCE_LIMIT_S = 1200;

    public function __construct(
        private readonly Connection $db,
        private readonly VersionService $version,
    ) {}

    public function begin(string $target, string $method, ?int $userId, ?string $email): int
    {
        $pdo = $this->db->pdo();
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE system_update_runs SET status = 'unknown', finished_at = ?, message = COALESCE(message, ?) WHERE status = 'running'")
            ->execute([$now, 'Před potvrzením výsledku byla spuštěna další aktualizace.']);
        $pdo->prepare('INSERT INTO system_update_runs
                (from_version, target_version, method, environment, requested_by, requested_by_email, started_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->version->getCurrentVersion(), $target, $method, $this->version->detectEnvironment(), $userId ?: null, $email, $now]);
        $id = (int) $pdo->lastInsertId();
        $this->rememberVersion($this->version->getCurrentVersion());

        return $id;
    }

    /** Aktualizace, která neprošla přípravou (záloha, watcher) a vůbec se nespustila. */
    public function recordFailure(string $target, string $method, string $message): int
    {
        $id = $this->begin($target, $method, null, null);
        $this->finish($id, 'failed', $this->version->getCurrentVersion(), $message);

        return $id;
    }

    /** Spuštění automatické aktualizace skončilo chybou ještě před zařazením. */
    public function failRunning(string $message): void
    {
        $run = $this->running();
        if ($run !== null) $this->finish((int) $run['id'], 'failed', $this->version->getCurrentVersion(), $message);
    }

    /** @return list<array<string,mixed>> čerstvě neúspěšné automatické aktualizace */
    public function recentAutomaticFailures(): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT * FROM system_update_runs WHERE method = 'automatic' AND status = 'failed' AND finished_at >= ? ORDER BY id");
        $stmt->execute([date('Y-m-d H:i:s', time() - 3600)]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function cancelRunning(): void
    {
        $this->db->pdo()->prepare("UPDATE system_update_runs SET status = 'cancelled', finished_at = ?, result_version = ? WHERE status = 'running'")
            ->execute([date('Y-m-d H:i:s'), $this->version->getCurrentVersion()]);
    }

    /**
     * Dotáhne stav historie podle běžící verze a výsledku z hostitele.
     *
     * @return list<array<string,mixed>> záznamy, které se tímto voláním dokončily
     */
    public function reconcile(): array
    {
        $current = $this->version->getCurrentVersion();
        if (!ReleaseNotes::isVersion($current)) return [];

        $running = $this->running();
        $lastSeen = $this->lastSeenVersion();
        if ($running === null && $lastSeen === $current) return [];

        $pdo = $this->db->pdo();
        $lockName = NamedLockName::for($this->db, 'system_update');
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) return [];
        try {
            $running = $this->running();
            $lastSeen = $this->lastSeenVersion();
            $finished = [];
            if ($running !== null) {
                $outcome = $this->outcome($running, $current);
                if ($outcome === null) return [];
                $this->finish((int) $running['id'], $outcome[0], $current, $outcome[1]);
                $finished[] = $this->find((int) $running['id']);
            } elseif ($lastSeen !== null && $lastSeen !== $current) {
                $now = date('Y-m-d H:i:s');
                $pdo->prepare("INSERT INTO system_update_runs
                        (from_version, target_version, result_version, method, environment, status, started_at, finished_at)
                     VALUES (?, ?, ?, 'external', ?, 'success', ?, ?)")
                    ->execute([$lastSeen, $current, $current, $this->version->detectEnvironment(), $now, $now]);
                $finished[] = $this->find((int) $pdo->lastInsertId());
            }
            $this->rememberVersion($current);

            return array_values(array_filter($finished));
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    /**
     * @param array<string,mixed> $run
     * @return array{0:'success'|'failed'|'unknown',1:?string}|null null = ještě běží
     */
    private function outcome(array $run, string $current): ?array
    {
        if ($this->version->isUpgradeInProgress()) return null;

        $target = (string) $run['target_version'];
        $reached = version_compare($current, $target, '>=');
        $result = $this->version->loadUpgradeResult();
        $resultStatus = null;
        $message = null;
        if ($result !== null && (string) ($result['target_version'] ?? $target) === $target) {
            $resultStatus = (string) ($result['status'] ?? '');
            $message = trim((string) ($result['message'] ?? '')) ?: null;
        }

        // Chyba hlášená po výměně souborů (typicky migrace) platí, i když už běží nová verze.
        if ($resultStatus === 'failed') return ['failed', $message];
        if ($reached) return ['success', $resultStatus === 'unknown' ? null : $message];
        if (in_array($resultStatus, ['applied', 'success'], true)) {
            return ['failed', trim('Aktualizace ohlásila dokončení, ale běží stále verze ' . $current . '. ' . $message)];
        }
        if ($resultStatus !== null) return ['unknown', $message];
        if (time() - (int) strtotime((string) $run['started_at']) < self::SILENCE_LIMIT_S) return null;

        return ['unknown', 'Dokončení aktualizace se nepodařilo potvrdit, běží stále verze ' . $current . '.'];
    }

    private function finish(int $id, string $status, string $resultVersion, ?string $message): void
    {
        $this->db->pdo()->prepare("UPDATE system_update_runs SET status = ?, result_version = ?, message = ?, finished_at = ? WHERE id = ? AND status = 'running'")
            ->execute([$status, $resultVersion, $message !== null ? mb_substr($message, 0, 4000) : null, date('Y-m-d H:i:s'), $id]);
    }

    /** @return array<string,mixed>|null */
    public function running(): ?array
    {
        $row = $this->db->pdo()->query("SELECT * FROM system_update_runs WHERE status = 'running' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM system_update_runs WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Selhala už aktualizace na tuto verzi? Automatika ji pak znovu nezkouší. */
    public function hasFailed(string $target): bool
    {
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM system_update_runs WHERE target_version = ? AND status IN ('failed','unknown') LIMIT 1");
        $stmt->execute([$target]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function history(int $limit, int $offset): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT r.*, u.name AS requested_by_name FROM system_update_runs r
            LEFT JOIN users u ON u.id = r.requested_by ORDER BY r.id DESC LIMIT ? OFFSET ?');
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $deliveries = [];
        if ($rows !== []) {
            $ids = array_column($rows, 'id');
            $n = $pdo->prepare('SELECT run_id, recipient, status, attempts, sent_at, last_error FROM system_update_notifications
                WHERE run_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
            $n->execute($ids);
            foreach ($n->fetchAll(PDO::FETCH_ASSOC) as $d) {
                $deliveries[(int) $d['run_id']][] = [
                    'recipient' => (string) $d['recipient'],
                    'status'    => (string) $d['status'],
                    'attempts'  => (int) $d['attempts'],
                    'sent_at'   => self::atom($d['sent_at']),
                    'error'     => $d['last_error'],
                ];
            }
        }

        return [
            'items' => array_map(static fn (array $r): array => [
                'id'             => (int) $r['id'],
                'from_version'   => (string) $r['from_version'],
                'target_version' => (string) $r['target_version'],
                'result_version' => $r['result_version'],
                'method'         => (string) $r['method'],
                'environment'    => (string) $r['environment'],
                'status'         => (string) $r['status'],
                'requested_by'   => $r['requested_by_name'] ?: $r['requested_by_email'],
                'message'        => $r['message'],
                'started_at'     => self::atom($r['started_at']),
                'finished_at'    => self::atom($r['finished_at']),
                'deliveries'     => $deliveries[(int) $r['id']] ?? [],
            ], $rows),
            'total' => (int) $pdo->query('SELECT COUNT(*) FROM system_update_runs')->fetchColumn(),
        ];
    }

    private static function atom(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? date(\DateTimeInterface::ATOM, (int) strtotime($value)) : null;
    }

    private function lastSeenVersion(): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT v FROM app_meta WHERE k = ?');
        $stmt->execute([self::META_LAST_SEEN]);
        $v = $stmt->fetchColumn();

        return is_string($v) && $v !== '' ? $v : null;
    }

    private function rememberVersion(string $version): void
    {
        $this->db->pdo()->prepare('INSERT INTO app_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute([self::META_LAST_SEEN, $version]);
    }
}
