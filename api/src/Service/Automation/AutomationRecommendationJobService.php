<?php

declare(strict_types=1);

namespace MyInvoice\Service\Automation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\NamedLockName;
use MyInvoice\Repository\ImportJobRepository;
use RuntimeException;
use Throwable;

final class AutomationRecommendationJobService
{
    public const SOURCE = 'automation_recommendations';

    public function __construct(
        private readonly Connection $db,
        private readonly ImportJobRepository $jobs,
        private readonly AutomationRecommendationCache $cache,
        private readonly AutomationRecommendationWorkerLauncher $launcher,
        private readonly UnevaluatedBankMovements $unevaluated,
    ) {}

    public function latest(int $supplierId, ?int $jobId = null): ?array
    {
        $job = $jobId === null
            ? ($this->jobs->listForTenant($supplierId, self::SOURCE, 1)[0] ?? null)
            : $this->jobs->find($jobId, $supplierId);
        if ($job === null || $job['source'] !== self::SOURCE) return null;
        if (in_array($job['status'], ['queued', 'running'], true)
            && strtotime((string) $job['updated_at']) < time() - 900) {
            $job['status'] = 'failed';
            $job['last_error'] = 'worker_timeout';
        }
        return self::view($job);
    }

    /** @param bool $evaluateBank před přepočtem doporučení vyhodnotit pohyby bez návrhu */
    public function start(int $supplierId, int $userId, bool $evaluateBank = false, bool $autoPostBank = false): array
    {
        $pdo = $this->db->pdo();
        // Scoping podle databáze — viz NamedLockName (serverový named lock).
        $name = NamedLockName::for($this->db, 'automation_recommendation_job', $supplierId);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 2)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) throw new RuntimeException('job_start_busy');
        try {
            $this->jobs->reapStale($supplierId, self::SOURCE);
            $active = $pdo->prepare("SELECT id FROM import_jobs WHERE supplier_id=? AND source=? AND status IN ('queued','running') ORDER BY id DESC LIMIT 1");
            $active->execute([$supplierId, self::SOURCE]);
            $activeId = $active->fetchColumn();
            if ($activeId !== false) {
                $job = $this->jobs->find((int) $activeId, $supplierId);
                if ($evaluateBank && (empty($job['params']['evaluate_bank']) || self::autoPostBank($job) !== $autoPostBank)) {
                    throw new RuntimeException('job_mode_conflict');
                }
                return self::view($job);
            }
            $params = $evaluateBank ? ['evaluate_bank' => true, 'auto_post_bank' => $autoPostBank] : [];
            $jobId = $this->jobs->create($supplierId, self::SOURCE, $params, $userId);
            $this->jobs->updateProgress($jobId, ['current_step' => 'queued', 'total_items' => 6]);
            $this->cache->requestRefresh(0, true, [$supplierId]);
            try {
                if (!$this->launcher->spawn($jobId)) throw new RuntimeException('worker_spawn_failed');
            } catch (Throwable) {
                $this->jobs->markFailed($jobId, 'worker_spawn_failed');
            }
            return self::view($this->jobs->find($jobId, $supplierId));
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    public function run(int $jobId): void
    {
        $job = $this->jobs->findById($jobId);
        if ($job === null || $job['source'] !== self::SOURCE || !$this->jobs->markRunning($jobId)) return;
        try {
            $supplierId = (int) $job['supplier_id'];
            if (!empty($job['params']['evaluate_bank'])) {
                $this->jobs->updateProgress($jobId, ['current_step' => 'evaluating', 'total_items' => 6]);
                $evaluated = $this->unevaluated->evaluate(
                    $supplierId,
                    isset($job['created_by']) ? (int) $job['created_by'] : null,
                    self::autoPostBank($job),
                    function (array $report) use ($jobId): void {
                        $this->jobs->setReport($jobId, $report);
                        $this->jobs->touch($jobId);
                    },
                );
                $this->jobs->updateProgress($jobId, ['skipped_count' => $evaluated['skipped']]);
                $this->cache->requestRefresh(0, true, [$supplierId]);
            }
            $this->jobs->updateProgress($jobId, ['current_step' => 'waiting', 'total_items' => 6]);
            for ($attempt = 0; $attempt < 3; ++$attempt) {
                $this->cache->rebuildSupplier($supplierId, function (string $step, int $processed) use ($jobId): void {
                    $this->jobs->updateProgress($jobId, ['current_step' => $step, 'processed' => $processed]);
                }, 60);
                $state = $this->cache->recommendations(0, true, ['suppliers' => [$supplierId], 'per_page' => 1]);
                if (empty($state['snapshots'][0]['refresh_pending'])) break;
            }
            if (empty($state['snapshots'][0]['generated_at']) || $state['snapshots'][0]['refresh_pending']) {
                throw new RuntimeException('refresh_not_completed');
            }
            $this->jobs->updateProgress($jobId, ['current_step' => 'completed', 'processed' => 6, 'created_count' => $state['total']]);
            $this->jobs->markCompleted($jobId);
        } catch (Throwable) {
            $this->jobs->markFailed($jobId, 'recommendation_refresh_failed');
        }
    }

    private static function view(array $job): array
    {
        return array_intersect_key($job, array_flip([
            'id', 'status', 'total_items', 'processed', 'current_step', 'created_count', 'skipped_count',
            'last_error', 'created_at', 'finished_at',
        ])) + ['bank_evaluation' => $job['report'] ?? null];
    }

    private static function autoPostBank(array $job): bool
    {
        return ($job['params']['auto_post_bank'] ?? false) === true;
    }
}
