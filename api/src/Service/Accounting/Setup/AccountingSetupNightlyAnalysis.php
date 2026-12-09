<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Setup;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ImportJobRepository;
use PDO;

/**
 * Noční příprava návrhů asistenta nastavení. U podvojných firem s dost zaúčtovanou
 * historií, kde poslední analýza je starší než 30 dní (nebo žádná) a od ní přibyly
 * doklady, spustí stejnou analýzu jako tlačítko v aplikaci. Nic neschvaluje: návrhy
 * čekají na účetní a dashboard na ně upozorní.
 */
final class AccountingSetupNightlyAnalysis
{
    public const SOURCE = 'accounting_setup_analysis';
    public const MIN_POSTED_DOCUMENTS = 20;
    public const RERUN_AFTER_DAYS = 30;
    private const BUSY_SOURCES = ['accounting_setup_analysis', 'accounting_history_reclassification'];

    public function __construct(
        private readonly Connection $db,
        private readonly ImportJobRepository $jobs,
        private readonly AccountingSetupAnalysisService $analysis,
    ) {}

    /**
     * @param list<int>|null $supplierIds omezení na vybrané firmy (CLI --supplier)
     * @return array{checked:int,started:list<int>,skipped:array<string,int>,failed:array<int,string>}
     */
    public function run(?array $supplierIds = null, ?\DateTimeImmutable $now = null, bool $dryRun = false): array
    {
        $now ??= new \DateTimeImmutable();
        $report = ['checked' => 0, 'started' => [], 'skipped' => [], 'failed' => []];
        foreach ($this->doubleEntrySuppliers($supplierIds) as $supplierId) {
            $report['checked']++;
            $reason = $this->skipReason($supplierId, $now);
            if ($reason !== null) {
                $report['skipped'][$reason] = ($report['skipped'][$reason] ?? 0) + 1;
                continue;
            }
            $userId = $this->actingUser($supplierId);
            if ($userId === null) {
                $report['skipped']['no_user'] = ($report['skipped']['no_user'] ?? 0) + 1;
                continue;
            }
            if ($dryRun) {
                $report['started'][] = $supplierId;
                continue;
            }
            $jobId = $this->jobs->create($supplierId, self::SOURCE, [
                'date_from' => null,
                'date_to' => null,
                'months_back' => 60,
                'use_ai' => false,
                'ai_sample_limit' => 50,
                'trigger' => 'nightly',
            ], $userId);
            try {
                $this->analysis->run($jobId);
                $report['started'][] = $supplierId;
            } catch (\Throwable $e) {
                $report['failed'][$supplierId] = $e->getMessage();
            }
        }
        return $report;
    }

    /** Proč firmu dnes přeskočit, nebo null, když se má analýza spustit. */
    public function skipReason(int $supplierId, \DateTimeImmutable $now): ?string
    {
        foreach (self::BUSY_SOURCES as $source) {
            $this->jobs->reapStale($supplierId, $source);
        }
        $pdo = $this->db->pdo();
        $placeholders = implode(',', array_fill(0, count(self::BUSY_SOURCES), '?'));
        $busy = $pdo->prepare(
            "SELECT COUNT(*) FROM import_jobs
              WHERE supplier_id = ? AND source IN ({$placeholders}) AND status IN ('queued','running')"
        );
        $busy->execute([$supplierId, ...self::BUSY_SOURCES]);
        if ((int) $busy->fetchColumn() > 0) {
            return 'busy';
        }

        $last = $pdo->prepare('SELECT MAX(created_at) FROM accounting_setup_runs WHERE supplier_id = ?');
        $last->execute([$supplierId]);
        $lastRun = $last->fetchColumn() ?: null;
        if ($lastRun !== null && new \DateTimeImmutable((string) $lastRun) > $now->modify('-' . self::RERUN_AFTER_DAYS . ' days')) {
            return 'recent_run';
        }

        $posted = $pdo->prepare(
            "SELECT COUNT(DISTINCT je.source_id) FROM journal_entries je
              WHERE je.supplier_id = ? AND je.source_type = 'purchase_invoice'
                AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL"
        );
        $posted->execute([$supplierId]);
        if ((int) $posted->fetchColumn() < self::MIN_POSTED_DOCUMENTS) {
            return 'little_history';
        }

        if ($lastRun !== null) {
            $fresh = $pdo->prepare(
                "SELECT (SELECT COUNT(*) FROM purchase_invoices WHERE supplier_id = ? AND created_at > ?)
                      + (SELECT COUNT(*) FROM bank_statements WHERE supplier_id = ? AND imported_at > ?)"
            );
            $fresh->execute([$supplierId, $lastRun, $supplierId, $lastRun]);
            if ((int) $fresh->fetchColumn() === 0) {
                return 'no_new_documents';
            }
        }
        return null;
    }

    /** @param list<int>|null $only @return list<int> */
    private function doubleEntrySuppliers(?array $only): array
    {
        $sql = "SELECT id FROM supplier WHERE accounting_mode = 'double_entry'";
        $bind = [];
        if ($only !== null) {
            $only = array_values(array_filter(array_map('intval', $only), static fn (int $id): bool => $id > 0));
            if ($only === []) {
                return [];
            }
            $sql .= ' AND id IN (' . implode(',', array_fill(0, count($only), '?')) . ')';
            $bind = $only;
        }
        $stmt = $this->db->pdo()->prepare($sql . ' ORDER BY id');
        $stmt->execute($bind);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Analýzu zakládá ten, kdo asistenta naposledy spustil, jinak první člen firmy. */
    private function actingUser(int $supplierId): ?int
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT created_by FROM accounting_setup_runs WHERE supplier_id = ? AND created_by IS NOT NULL ORDER BY id DESC LIMIT 1');
        $stmt->execute([$supplierId]);
        $user = (int) ($stmt->fetchColumn() ?: 0);
        if ($user > 0) {
            return $user;
        }
        $stmt = $pdo->prepare('SELECT user_id FROM user_suppliers WHERE supplier_id = ? ORDER BY created_at, user_id LIMIT 1');
        $stmt->execute([$supplierId]);
        $user = (int) ($stmt->fetchColumn() ?: 0);
        return $user > 0 ? $user : null;
    }
}
