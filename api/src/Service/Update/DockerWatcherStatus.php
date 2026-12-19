<?php

declare(strict_types=1);

namespace MyInvoice\Service\Update;

/**
 * Stav host-side watcheru Docker aktualizací podle jeho heartbeatu.
 *
 * Watcher (`cmd/docker-update-watcher.{sh,ps1}`) v každém kole zapíše do
 * `storage/upgrade-watcher.json` čas posledního kola a svůj interval. Aplikace
 * z kontejneru na hosta nevidí, takže jiný signál, že watcher běží, nemá.
 *
 * Watcher starší verze heartbeat nepíše: `seen = false` proto neznamená, že
 * watcher neběží, jen že se neohlásil. Spouštění upgradu se tím neblokuje,
 * UI jen upozorní a nabídne ruční postup.
 */
final class DockerWatcherStatus
{
    public const HEARTBEAT_FILE = 'upgrade-watcher.json';
    public const FLAG_FILE = 'upgrade-requested.json';
    public const INFLIGHT_FILE = 'upgrade-inflight.json';

    /** Nejkratší tolerance výpadku heartbeatu (s), i když má watcher krátký interval. */
    public const MIN_STALE_S = 120;

    /** Po kolika sekundách nezpracovaného příznaku hlásíme, že watcher neodpovídá. */
    public const STALLED_FLAG_AGE_S = 120;

    /**
     * Jak dlouho od zařazení bereme rozpracovaný upgrade (`upgrade-inflight.json`)
     * jako běžící. Watcher během `docker-update.sh` heartbeat nepíše (kontejner se
     * restartuje), takže by jinak uprostřed upgradu vypadal jako mrtvý.
     */
    public const INFLIGHT_TTL_S = 1800;

    public function __construct(private readonly string $storageDir)
    {
    }

    public function heartbeatPath(): string
    {
        return $this->storageDir . '/' . self::HEARTBEAT_FILE;
    }

    public function flagPath(): string
    {
        return $this->storageDir . '/' . self::FLAG_FILE;
    }

    public function inflightPath(): string
    {
        return $this->storageDir . '/' . self::INFLIGHT_FILE;
    }

    /**
     * @return array{seen:bool, alive:bool, busy:bool, heartbeat_at:?string, interval_s:?int, age_s:?int}
     */
    public function read(?int $now = null): array
    {
        $now ??= time();
        $busy = $this->isInflight($now);

        $payload = null;
        if (is_file($this->heartbeatPath())) {
            $decoded = json_decode((string) @file_get_contents($this->heartbeatPath()), true);
            $payload = is_array($decoded) ? $decoded : null;
        }

        $heartbeatAt = null;
        $heartbeatTs = false;
        if ($payload !== null && is_string($payload['heartbeat_at'] ?? null)) {
            $heartbeatTs = strtotime($payload['heartbeat_at']);
            if ($heartbeatTs !== false) {
                $heartbeatAt = gmdate('Y-m-d\TH:i:s\Z', $heartbeatTs);
            }
        }

        $interval = null;
        if ($payload !== null && is_numeric($payload['interval_s'] ?? null)) {
            $interval = max(1, (int) $payload['interval_s']);
        }

        $age = $heartbeatTs !== false ? max(0, $now - $heartbeatTs) : null;
        $fresh = $age !== null && $age <= max(3 * ($interval ?? 30), self::MIN_STALE_S);

        return [
            'seen'         => $heartbeatTs !== false,
            'alive'        => $fresh || $busy,
            'busy'         => $busy,
            'heartbeat_at' => $heartbeatAt,
            'interval_s'   => $interval,
            'age_s'        => $age,
        ];
    }

    /**
     * Rozpracovaný upgrade: watcher příznak převzal (přejmenoval na inflight)
     * a právě běží `docker-update.sh`.
     */
    public function isInflight(?int $now = null): bool
    {
        $path = $this->inflightPath();
        if (!is_file($path)) {
            return false;
        }
        $mtime = @filemtime($path);
        if ($mtime === false) {
            return false;
        }

        return ($now ?? time()) - $mtime <= self::INFLIGHT_TTL_S;
    }

    /**
     * Příznak upgradu čeká déle než {@see STALLED_FLAG_AGE_S} a watcher se
     * nehlásí: nikdo ho nezpracuje, aktualizaci je potřeba spustit ručně.
     * Nativní příznak (`mode = native`) zpracovává worker, ne watcher.
     */
    public function isStalled(?int $now = null): bool
    {
        $now ??= time();
        $flag = $this->flagPath();
        if (!is_file($flag)) {
            return false;
        }
        $payload = json_decode((string) @file_get_contents($flag), true);
        $payload = is_array($payload) ? $payload : [];
        if (($payload['mode'] ?? null) === 'native') {
            return false;
        }

        $requestedTs = is_string($payload['requested_at'] ?? null) ? strtotime($payload['requested_at']) : false;
        if ($requestedTs === false) {
            $requestedTs = @filemtime($flag);
        }
        if ($requestedTs === false || $now - $requestedTs <= self::STALLED_FLAG_AGE_S) {
            return false;
        }

        return !$this->read($now)['alive'];
    }
}
