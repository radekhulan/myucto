<?php

declare(strict_types=1);

namespace MyInvoice\Service\Update;

use MyInvoice\Service\System\ManagedModeGuard;

/**
 * Společná cesta webu a cronů: kontrola verze, spuštění, dotažení historie a upozornění.
 */
final class UpdateCenter
{
    public function __construct(
        private readonly VersionService $version,
        private readonly ReleaseHistoryService $history,
        private readonly UpdateRunService $runs,
        private readonly UpdateNotifier $notifier,
        private readonly AutoUpdateService $auto,
        private readonly ManagedModeGuard $managed,
    ) {}

    /**
     * Kontrola nové verze na GitHubu včetně stažení historie vydání a upozornění.
     *
     * @return array<string,mixed> stav verze
     */
    public function check(): array
    {
        $this->reconcile();
        $status = $this->version->refreshLatestVersion();
        $latest = (string) ($status['latest'] ?? '');
        if (($status['last_check_error'] ?? '') === '' && $latest !== '') {
            $this->history->refresh($latest);
            // Spravovanou instalaci aktualizuje provozovatel, dostupná verze tam správci nic nepřináší.
            if ($status['has_update'] && !$this->isManaged()) {
                $this->beforeMigration(function () use ($latest): void {
                    if ($this->notifier->announceAvailable($latest) > 0) $this->notifier->dispatch();
                });
            }
        }

        return $status;
    }

    /** Dokončí záznamy historie podle běžící verze a rozešle k nim upozornění. */
    public function reconcile(): int
    {
        return $this->beforeMigration(function (): int {
            $queued = 0;
            $finished = $this->runs->reconcile();
            foreach ($finished as $run) $queued += $this->notifier->announceRun($run);
            if ($queued > 0) $this->notifier->dispatch();

            return count($finished);
        }) ?? 0;
    }

    /** @return array<string,mixed> výsledek {@see VersionService::triggerUpgrade()} */
    public function trigger(?string $target, int $userId, string $email): array
    {
        $this->reconcile();
        $result = $this->version->triggerUpgrade($target, $email);
        if (($result['status'] ?? null) === 'queued') {
            $this->beforeMigration(fn (): int => $this->runs->begin((string) $result['target_version'], UpdateRunService::METHOD_MANUAL, $userId, $email));
        }

        return $result;
    }

    /** @return array{status:string,cleared:bool} */
    public function cancel(): array
    {
        $result = $this->version->cancelUpgrade();
        $this->beforeMigration(fn () => $this->runs->cancelRunning());

        return $result;
    }

    /**
     * Pravidelná úloha: dotažení historie, automatická aktualizace a nedoručené zprávy.
     *
     * @return array<string,mixed>
     */
    public function tick(\DateTimeImmutable $now): array
    {
        $report = ['finished' => $this->reconcile()];
        $day = $this->auto->dueDay($now);
        if ($day !== null) {
            if (!$this->isManaged()) $this->check();
            $report['auto'] = $this->auto->run($day);
            // Neúspěšná příprava (záloha, watcher) zapsala dokončený záznam.
            foreach ($this->runs->recentAutomaticFailures() as $run) $this->notifier->announceRun($run);
        }

        return $report + $this->notifier->dispatch();
    }

    /**
     * Mezi výměnou souborů a doběhnutím migrací (nebo po jejich selhání) tabulky historie
     * ještě nemusí existovat. Stav aktualizace i její nové spuštění musí fungovat i tehdy.
     *
     * @template T
     * @param \Closure():T $work
     * @return T|null
     */
    private function beforeMigration(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (\PDOException $e) {
            if (($e->errorInfo[0] ?? $e->getCode()) !== '42S02') throw $e;

            return null;
        }
    }

    private function isManaged(): bool
    {
        return $this->managed->isLocked(ManagedModeGuard::CAPABILITY_SELF_UPDATE);
    }
}
