<?php

declare(strict_types=1);

namespace MyInvoice\Service\Update;

use MyInvoice\Service\System\ManagedModeGuard;

/**
 * Automatická aktualizace v nastavenou hodinu. Výchozí stav je vypnuto.
 *
 * Jen Docker s běžícím watcherem. Nejvýš jeden pokus denně, před spuštěním ověřená
 * záloha databáze a verze, která už jednou selhala, se sama znovu nenasazuje.
 */
final class AutoUpdateService
{
    /** Jak dlouho po nastaveném čase se ještě smí začít (výpadek cronu, restart). */
    private const WINDOW_MINUTES = 60;

    public function __construct(
        private readonly UpdateSettings $settings,
        private readonly VersionService $version,
        private readonly UpdateRunService $runs,
        private readonly PreUpdateBackup $backup,
        private readonly ManagedModeGuard $managed,
    ) {}

    /** Proč automatickou aktualizaci nejde na této instalaci použít; null = jde. */
    public function unavailableReason(): ?string
    {
        if ($this->managed->isLocked(ManagedModeGuard::CAPABILITY_SELF_UPDATE)) return 'managed';
        if ($this->version->detectEnvironment() !== 'docker') return 'not_docker';
        if (!$this->version->dockerWatcher()->read()['alive']) return 'watcher_missing';

        return null;
    }

    /**
     * Den, za který je teď na řadě pokus o aktualizaci, jinak null.
     * Okno může přejít přes půlnoc, pokus pak patří ke dni, kdy začalo.
     */
    public function dueDay(\DateTimeImmutable $now): ?string
    {
        $s = $this->settings->get();
        if (!$s['auto_enabled']) return null;
        foreach ([$now, $now->modify('-1 day')] as $date) {
            $day = $date->format('Y-m-d');
            $start = new \DateTimeImmutable($day . ' ' . $s['auto_time'], $now->getTimezone());
            if ($now >= $start && $now < $start->modify('+' . self::WINDOW_MINUTES . ' minutes')) {
                return $s['auto_last_date'] === null || $s['auto_last_date'] < $day ? $day : null;
            }
        }

        return null;
    }

    /**
     * Spustí aktualizaci, je-li co nasadit. Volá se jen v době podle {@see dueDay()}
     * a po čerstvé kontrole verze.
     *
     * @return string výsledek pro protokol úlohy
     */
    public function run(string $day): string
    {
        if (!$this->settings->claimAutoDay($day)) return 'already_tried';

        $status = $this->version->getStatus();
        $target = (string) ($status['latest'] ?? '');
        if (!$status['has_update'] || !ReleaseNotes::isVersion($target)) {
            return $this->done(($status['last_check_error'] ?? '') !== '' ? 'check_failed' : 'up_to_date', $status['last_check_error'] ?: null);
        }
        if ($this->version->isUpgradeInProgress() || $this->runs->running() !== null) return $this->done('in_progress', null);
        if ($this->runs->hasFailed($target)) {
            return $this->done('skipped_failed', 'Verze ' . $target . ' se už jednou nenasadila. Spusťte ji ručně, další verzi zkusí aplikace sama.');
        }
        $reason = $this->unavailableReason();
        if ($reason !== null) {
            if ($reason === 'watcher_missing') {
                $this->runs->recordFailure($target, UpdateRunService::METHOD_AUTOMATIC, 'Na hostiteli neběží watcher aktualizací.');
            }
            return $this->done($reason, null);
        }
        try {
            $file = $this->backup->create();
        } catch (\Throwable $e) {
            $this->runs->recordFailure($target, UpdateRunService::METHOD_AUTOMATIC, $e->getMessage());
            return $this->done('backup_failed', $e->getMessage());
        }

        $this->runs->begin($target, UpdateRunService::METHOD_AUTOMATIC, null, null);
        $result = $this->version->triggerUpgrade($target, 'automatická aktualizace');
        if (($result['status'] ?? null) !== 'queued') {
            $message = (string) ($result['message'] ?? 'Aktualizaci se nepodařilo spustit.');
            $this->runs->failRunning($message);
            return $this->done('trigger_failed', $message);
        }

        return $this->done('started', 'Verze ' . $target . ', záloha ' . $file);
    }

    private function done(string $result, ?string $message): string
    {
        $this->settings->recordAuto($result, $message);

        return $result;
    }
}
