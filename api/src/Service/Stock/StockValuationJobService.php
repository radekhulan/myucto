<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\StockTakeRepository;
use MyInvoice\Repository\StockValuationSnapshotRepository;
use MyInvoice\Repository\WarehouseRepository;
use MyInvoice\Service\Eshop\CatalogJobService;
use PDO;

final class StockValuationJobService
{
    private const BATCH_SIZE = 2000;
    private const BATCH_CARDS = 500;
    private const PREFETCH_CARDS = 100;
    private const BATCH_SECONDS = 1.0;

    public function __construct(
        private readonly Connection $db,
        private readonly CatalogJobService $jobs,
        private readonly StockLedgerReader $ledger,
        private readonly StockValuationSnapshotRepository $snapshots,
        private readonly WarehouseRepository $warehouses,
        private readonly StockTakeRepository $takes,
        private readonly \MyInvoice\Repository\StockDocumentRepository $documents,
        private readonly StockValuationCategoryGroups $categoryGroups,
        private readonly StockValuationCategory $categories,
        private readonly StockLocationService $locations,
    ) {}

    public function enqueue(int $supplierId, string $date, array $filters = []): array
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new StockException('invalid_document', 'Datum ocenění je povinné (YYYY-MM-DD).');
        }
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
        }
        try {
            $warehouseId = !empty($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;
            $categoryId = !empty($filters['category_id']) ? (int) $filters['category_id'] : null;
            $category = $this->categories->resolve($supplierId, $categoryId);
            $categoryItems = StockValuationCategory::itemIdsSql();
            $categoryInput = null;
            if ($category !== null) {
                // Název se ukládá s id, aby výsledek i po smazání kategorie říkal, že je omezený. Otisk karet
                // brání znovupoužití hotové úlohy po přeřazení karet, které verze skladu nezmění.
                $members = $pdo->prepare($categoryItems . ' ORDER BY si.id');
                $members->execute([$supplierId, $categoryId]);
                $categoryInput = $category + ['items' => sha1(implode(',', $members->fetchAll(PDO::FETCH_COLUMN)))];
            }
            $versions = $this->snapshots->versions($supplierId, $warehouseId !== null ? [$warehouseId] : null);
            $this->warehouses->lockForStockOperation($supplierId, array_keys($versions));
            $versions = $this->snapshots->versions($supplierId, array_keys($versions));
            $method = StockValuationMethod::forSupplier($pdo, $supplierId, $date);
            $takeId = (int) ($filters['stock_take_id'] ?? 0);
            $locationId = $takeId > 0 ? ($filters['location_id'] ?? null) : null;
            if ($takeId === 0) {
                $existing = $pdo->prepare("SELECT id, input_json FROM catalog_jobs
                    WHERE supplier_id = ? AND kind = 'stock_valuation' AND input_version = 1
                      AND status IN ('queued','running','completed') AND cancel_requested = 0
                      AND JSON_VALUE(input_json, '$.date') = ?
                    ORDER BY id DESC LIMIT 200");
                $existing->execute([$supplierId, $date]);
                foreach ($existing->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
                    $input = json_decode($candidate['input_json'], true, 512, JSON_THROW_ON_ERROR);
                    if (($input['warehouse_id'] ?? null) === $warehouseId
                        && ($input['category'] ?? null) === $categoryInput
                        && ($input['stock_take_id'] ?? null) === null
                        && ($input['valuation_method'] ?? StockValuationMethod::forDates(null, $date)) === $method
                        && ($input['source_versions'] ?? null) === $versions) {
                        $result = $this->jobs->find($supplierId, (int) $candidate['id']);
                        if ($own) {
                            $pdo->commit();
                        }
                        return $result;
                    }
                }
            }
            $input = [
                'date' => $date, 'warehouse_id' => $warehouseId, 'source_versions' => $versions,
                'stock_take_id' => $takeId > 0 ? $takeId : null,
            ] + StockValuationMethod::field($method);
            if ($categoryInput !== null) {
                $input['category'] = $categoryInput;
            }
            $jobId = $this->jobs->enqueue($supplierId, 'stock_valuation', $input);
            if ($locationId !== null && $warehouseId !== null) {
                $quantities = $this->locations->quantitiesAt($supplierId, $warehouseId, (int) $locationId, $date);
                $this->seedLocationRows($supplierId, $warehouseId, $jobId, $quantities);
            } else {
                $sql = 'INSERT INTO stock_valuation_rows (job_id, supplier_id, warehouse_id, stock_item_id)
                    SELECT ?, supplier_id, warehouse_id, stock_item_id FROM stock_levels WHERE supplier_id = ?';
                $params = [$jobId, $supplierId];
                if ($warehouseId !== null) {
                    $sql .= ' AND warehouse_id = ?';
                    $params[] = $warehouseId;
                }
                if ($categoryId !== null) {
                    $sql .= ' AND stock_item_id IN (' . $categoryItems . ')';
                    array_push($params, $supplierId, $categoryId);
                }
                $pdo->prepare($sql)->execute($params);
                if ($takeId > 0 && $warehouseId !== null) {
                    $pdo->prepare('INSERT IGNORE INTO stock_valuation_rows (job_id, supplier_id, warehouse_id, stock_item_id)
                        SELECT ?, supplier_id, ?, id FROM stock_items WHERE supplier_id = ? AND is_active = 1')
                        ->execute([$jobId, $warehouseId, $supplierId]);
                }
            }
            $pdo->prepare('UPDATE catalog_jobs SET total = (SELECT COUNT(*) FROM stock_valuation_rows WHERE job_id = ? AND supplier_id = ?) WHERE id = ? AND supplier_id = ?')
                ->execute([$jobId, $supplierId, $jobId, $supplierId]);
            $result = $this->jobs->find($supplierId, $jobId);
            if ($own) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<int,string> $quantities */
    private function seedLocationRows(int $supplierId, int $warehouseId, int $jobId, array $quantities): void
    {
        $pdo = $this->db->pdo();
        foreach (array_chunk($quantities, self::BATCH_CARDS, true) as $batch) {
            $values = implode(',', array_fill(0, count($batch), '(?, ?, ?, ?, ?)'));
            $params = [];
            foreach ($batch as $itemId => $quantity) {
                array_push($params, $jobId, $supplierId, $warehouseId, $itemId, $quantity);
            }
            $pdo->prepare("INSERT INTO stock_valuation_rows (job_id, supplier_id, warehouse_id, stock_item_id, location_qty)
                VALUES {$values}")->execute($params);
        }
    }

    public function tick(int $supplierId, int $maxBatches = 10): ?array
    {
        $job = $this->jobs->claim($supplierId, 'stock_valuation');
        if ($job === null) {
            return null;
        }
        $token = $job['lease_token'];
        try {
            for ($i = 0; $i < max(1, min(100, $maxBatches)); $i++) {
                $job = $this->jobs->batch($supplierId, $job['id'], $token, fn (array $current): array => $this->processBatch($supplierId, $current));
                if ($job['status'] !== 'running') {
                    return $job;
                }
            }
            $this->jobs->release($supplierId, $job['id'], $token);
            return $this->jobs->find($supplierId, $job['id']);
        } catch (\Throwable $e) {
            $code = $e instanceof StockException ? $e->errorCode : 'stock_valuation_failed';
            $this->jobs->fail($supplierId, $job['id'], $token, $code);
            throw $e;
        }
    }

    private function processBatch(int $supplierId, array $job): array
    {
        if ($job['input_version'] !== 1) {
            throw new StockException('unsupported_input_version', 'Nepodporovaná verze úlohy.', 409);
        }
        $input = $job['input'];
        $warehouseIds = array_map('intval', array_keys($input['source_versions']));
        $this->warehouses->lockForStockOperation($supplierId, $warehouseIds);
        if ($this->snapshots->versions($supplierId, $warehouseIds) != $input['source_versions']) {
            throw new StockException('stock_valuation_stale', 'Sklad se během výpočtu změnil. Spusťte nové ocenění.', 409);
        }
        $pdo = $this->db->pdo();
        $select = $pdo->prepare('SELECT r.started, r.cursor_json, r.stock_item_id, r.warehouse_id,
                IF(r.started, r.base_date, s.cutoff_date) AS base_date,
                IF(r.started, r.qty, COALESCE(s.qty, 0)) AS qty,
                IF(r.started, r.value_total, COALESCE(s.value_total, 0)) AS value_total
            FROM stock_valuation_rows r LEFT JOIN stock_valuation_snapshots s
              ON r.started = 0 AND s.supplier_id = r.supplier_id AND s.warehouse_id = r.warehouse_id AND s.stock_item_id = r.stock_item_id
             AND s.cutoff_date = (SELECT ss.cutoff_date FROM stock_valuation_snapshots ss
                WHERE ss.supplier_id = r.supplier_id AND ss.warehouse_id = r.warehouse_id AND ss.stock_item_id = r.stock_item_id
                  AND ss.cutoff_date <= ? AND ss.algorithm_version = 1 ORDER BY ss.cutoff_date DESC LIMIT 1)
            WHERE r.supplier_id = ? AND r.job_id = ? AND r.completed = 0
            ORDER BY r.stock_item_id, r.warehouse_id LIMIT ' . self::BATCH_CARDS . ' FOR UPDATE');
        $select->execute([$input['date'], $supplierId, $job['id']]);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        $checkpoint = $job['checkpoint'];
        $movementCount = (int) ($job['report']['movements'] ?? 0);
        $remainingMovements = self::BATCH_SIZE;
        $deadline = hrtime(true) + (int) (self::BATCH_SECONDS * 1_000_000_000);
        $updates = $snapshots = [];
        $prefetchEnd = 0;
        $prefetched = null;
        foreach ($rows as $index => $row) {
            if ($remainingMovements === 0 || ($index > 0 && hrtime(true) >= $deadline)) {
                break;
            }
            $warehouseId = (int) $row['warehouse_id'];
            $itemId = (int) $row['stock_item_id'];
            $qtyT = StockValuation::qtyToT((string) $row['qty']);
            $valueC = StockValuation::valueToC((string) $row['value_total']);
            $cursor = $row['cursor_json'] !== null ? json_decode($row['cursor_json'], true, 512, JSON_THROW_ON_ERROR) : null;
            if (!$row['started'] && $index >= $prefetchEnd) {
                $group = array_slice($rows, $index, self::PREFETCH_CARDS);
                $prefetchEnd = $index + count($group);
                $prefetched = count($group) > 1
                    ? $this->ledger->tryReadValuationRows($supplierId, $group, $input['date'], $remainingMovements)
                    : null;
            }
            $lines = !$row['started'] && $prefetched !== null
                ? ($prefetched[$itemId][$warehouseId] ?? [])
                : $this->ledger->page($supplierId, $warehouseId, $itemId, $input['date'], $row['base_date'], $cursor, $remainingMovements);
            foreach ($lines as $line) {
                $state = StockLedgerReplay::advance($qtyT, $valueC, $line);
                $qtyT = $state['qtyT'];
                $valueC = $state['valueC'];
                $cursor = StockLedgerReader::cursor($line);
            }
            $complete = count($lines) < $remainingMovements;
            $remainingMovements -= count($lines);
            $movementCount += count($lines);
            $qty = StockValuation::tToDecimal($qtyT);
            $value = StockValuation::cToDecimal($valueC);
            $updates[] = [$warehouseId, $itemId, (int) $complete, $row['base_date'],
                $cursor !== null ? json_encode($cursor, JSON_THROW_ON_ERROR) : null, $qty, $value, count($lines)];
            if ($complete) {
                $snapshots[] = [$warehouseId, $itemId, $qty, $value, (int) $input['source_versions'][$warehouseId]];
                $checkpoint++;
            }
        }
        if ($updates !== []) {
            $pdo->prepare("UPDATE stock_valuation_rows r JOIN JSON_TABLE(?, '$[*]' COLUMNS (
                warehouse_id BIGINT UNSIGNED PATH '$[0]', item_id BIGINT UNSIGNED PATH '$[1]', completed TINYINT PATH '$[2]',
                base_date DATE PATH '$[3]', cursor_json VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin PATH '$[4]', qty DECIMAL(18,3) PATH '$[5]',
                value_total DECIMAL(20,2) PATH '$[6]', movements BIGINT UNSIGNED PATH '$[7]'
            )) u ON u.warehouse_id = r.warehouse_id AND u.item_id = r.stock_item_id
            SET r.started = 1, r.completed = u.completed, r.base_date = u.base_date, r.cursor_json = u.cursor_json,
                r.qty = u.qty, r.value_total = u.value_total, r.movements = r.movements + u.movements
            WHERE r.supplier_id = ? AND r.job_id = ?")->execute([json_encode($updates, JSON_THROW_ON_ERROR), $supplierId, $job['id']]);
            $this->snapshots->saveBatch($supplierId, $input['date'], $snapshots);
        }
        $done = $checkpoint === $job['total'];
        if ($done && !empty($input['stock_take_id'])) {
            $this->finishPreparation($supplierId, (int) $input['stock_take_id'], $job['id'], $input['date']);
        }
        return ['checkpoint' => $checkpoint, 'done' => $done, 'report' => [
            'processed' => $checkpoint, 'movements' => $movementCount, 'date' => $input['date'],
        ]];
    }

    private function finishPreparation(int $supplierId, int $takeId, int $jobId, string $date): void
    {
        $take = $this->takes->find($supplierId, $takeId);
        if ($take === null || $take['status'] !== 'preparing' || (int) $take['preparation_job_id'] !== $jobId) {
            throw new StockException('stock_take_preparation_conflict', 'Příprava inventury byla změněna.', 409);
        }
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM stock_take_lines WHERE supplier_id = ? AND stock_take_id = ?')->execute([$supplierId, $takeId]);
        if ($take['location_id'] !== null) {
            $this->insertLocationTakeLines($supplierId, $takeId, $jobId, (int) $take['warehouse_id'], $date);
            $this->takes->updateStatus($supplierId, $takeId, 'counting', ['started_at' => date('Y-m-d H:i:s')]);
            return;
        }
        $pdo->prepare('INSERT INTO stock_take_lines (stock_take_id, supplier_id, stock_item_id, expected_qty, expected_value, counted_qty, surplus_unit_cost)
            SELECT ?, r.supplier_id, r.stock_item_id, r.qty, r.value_total, NULL,
                CASE WHEN r.qty > 0 THEN r.value_total / r.qty ELSE NULL END
            FROM stock_valuation_rows r JOIN stock_items i ON i.id = r.stock_item_id AND i.supplier_id = r.supplier_id
            WHERE r.supplier_id = ? AND r.job_id = ? AND r.completed = 1 AND (i.is_active = 1 OR r.qty <> 0)')
            ->execute([$takeId, $supplierId, $jobId]);
        // Karta, která na skladu k datu nikdy nebyla, do inventury nepatří (stejné pravidlo
        // jako StockDocumentRepository::itemIdsMovedInWarehouse(), kterým se řídí start()).
        $pdo->prepare("DELETE t FROM stock_take_lines t
            WHERE t.supplier_id = ? AND t.stock_take_id = ? AND t.expected_qty = 0
              AND NOT EXISTS (
                  SELECT 1 FROM stock_document_lines l
                    JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
                   WHERE l.supplier_id = t.supplier_id AND l.stock_item_id = t.stock_item_id
                     AND d.status IN ('posted','reversed') AND d.doc_date <= ?
                     AND " . StockLedgerReader::WAREHOUSE_MOVEMENT_SQL . "
                     AND (d.warehouse_id = ? OR (d.doc_type = 'transfer' AND d.warehouse_to_id = ?)))")
            ->execute([$supplierId, $takeId, $date, (int) $take['warehouse_id'], (int) $take['warehouse_id']]);
        $costUpdate = $pdo->prepare('UPDATE stock_take_lines SET surplus_unit_cost = ?
            WHERE supplier_id = ? AND stock_take_id = ? AND stock_item_id = ? AND expected_qty = 0');
        $emptyLines = $pdo->prepare('SELECT stock_item_id FROM stock_take_lines WHERE supplier_id = ? AND stock_take_id = ? AND expected_qty = 0');
        $emptyLines->execute([$supplierId, $takeId]);
        foreach ($emptyLines->fetchAll(PDO::FETCH_COLUMN) as $itemId) {
            $cost = $this->documents->lastKnownUnitCost($supplierId, (int) $take['warehouse_id'], (int) $itemId, $date);
            $costUpdate->execute([$cost, $supplierId, $takeId, $itemId]);
        }
        $this->takes->updateStatus($supplierId, $takeId, 'counting', ['started_at' => date('Y-m-d H:i:s')]);
    }

    private function insertLocationTakeLines(int $supplierId, int $takeId, int $jobId, int $warehouseId, string $date): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO stock_take_lines (stock_take_id, supplier_id, stock_item_id, expected_qty, expected_value, surplus_unit_cost)
            SELECT ?, r.supplier_id, r.stock_item_id, r.location_qty,
                COALESCE(ROUND(CAST(r.value_total * r.location_qty AS DECIMAL(65,18)) / NULLIF(r.qty, 0), 2), 0),
                ROUND(CAST(r.value_total AS DECIMAL(65,18)) / NULLIF(r.qty, 0), 6)
            FROM stock_valuation_rows r JOIN stock_items i ON i.id = r.stock_item_id AND i.supplier_id = r.supplier_id
            WHERE r.supplier_id = ? AND r.job_id = ? AND r.completed = 1
                AND i.tracking_mode = 'none' AND (i.is_active = 1 OR r.location_qty <> 0)")
            ->execute([$takeId, $supplierId, $jobId]);

        $missing = $pdo->prepare('SELECT stock_item_id FROM stock_take_lines
            WHERE supplier_id = ? AND stock_take_id = ? AND surplus_unit_cost IS NULL');
        $missing->execute([$supplierId, $takeId]);
        $itemIds = $missing->fetchAll(PDO::FETCH_COLUMN);
        if ($itemIds === []) {
            return;
        }
        $costs = $this->documents->lastKnownUnitCosts($supplierId, $warehouseId, $date);
        $update = $pdo->prepare('UPDATE stock_take_lines SET surplus_unit_cost = ?
            WHERE supplier_id = ? AND stock_take_id = ? AND stock_item_id = ?');
        foreach ($itemIds as $itemId) {
            if (isset($costs[$itemId])) {
                $update->execute([$costs[$itemId], $supplierId, $takeId, $itemId]);
            }
        }
    }

    public function result(int $supplierId, int $jobId, int $page = 1, int $limit = 100): array
    {
        $job = $this->completedJob($supplierId, $jobId);
        $versions = $job['input']['source_versions'];
        $page = max(1, $page);
        $limit = max(1, min(500, $limit));
        $where = 'r.supplier_id = ? AND r.job_id = ? AND r.completed = 1 AND (r.qty <> 0 OR r.value_total <> 0)';
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) AS count, COALESCE(SUM(r.value_total), 0) AS value_total FROM stock_valuation_rows r WHERE ' . $where);
        $stmt->execute([$supplierId, $jobId]);
        $totals = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $this->db->pdo()->prepare('SELECT r.warehouse_id, w.code AS warehouse_code, w.name AS warehouse_name,
            r.stock_item_id, i.sku, i.name, i.unit, r.qty, r.value_total FROM stock_valuation_rows r
            JOIN warehouses w ON w.id = r.warehouse_id AND w.supplier_id = r.supplier_id
            JOIN stock_items i ON i.id = r.stock_item_id AND i.supplier_id = r.supplier_id
            WHERE ' . $where . ' ORDER BY r.stock_item_id, r.warehouse_id LIMIT ' . $limit . ' OFFSET ' . (($page - 1) * $limit));
        $stmt->execute([$supplierId, $jobId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as &$item) {
            $item['warehouse_id'] = (int) $item['warehouse_id'];
            $item['stock_item_id'] = (int) $item['stock_item_id'];
        }
        $out = ['job_id' => $jobId, 'date' => $job['input']['date'], 'items' => $items,
            'source_versions' => $versions, 'totals' => ['count' => (int) $totals['count'], 'value_total' => (string) $totals['value_total']],
            'pagination' => ['page' => $page, 'limit' => $limit, 'total' => (int) $totals['count'], 'pages' => (int) ceil((int) $totals['count'] / $limit)]]
            + StockValuationMethod::field($job['input']['valuation_method'] ?? StockValuationMethod::forDates(null, $job['input']['date']));
        if (isset($job['input']['category'])) {
            $out['category'] = array_intersect_key($job['input']['category'], ['id' => true, 'code' => true, 'name' => true]);
        }
        return $out;
    }

    /**
     * Souhrn dokončeného ocenění podle kategorií přes všechny řádky úlohy (ne jen
     * stránku). Stejné řádky jako {@see result()}, takže součet skupin = totals.
     *
     * @return array<string,mixed> {@see StockValuationCategoryGroups::summarize()}
     */
    public function categoryGroups(int $supplierId, int $jobId, ?int $parentId): array
    {
        $this->completedJob($supplierId, $jobId);
        $stmt = $this->db->pdo()->prepare('SELECT r.stock_item_id, r.value_total FROM stock_valuation_rows r
            WHERE r.supplier_id = ? AND r.job_id = ? AND r.completed = 1 AND (r.qty <> 0 OR r.value_total <> 0)');
        $stmt->execute([$supplierId, $jobId]);
        return $this->categoryGroups->summarize($supplierId, $parentId, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Dokončená a stále platná úloha ocenění, jinak 404/409. */
    private function completedJob(int $supplierId, int $jobId): array
    {
        $job = $this->jobs->find($supplierId, $jobId);
        if ($job === null || $job['kind'] !== 'stock_valuation') {
            throw new StockException('not_found', 'Ocenění nenalezeno.', 404);
        }
        if ($job['status'] !== 'completed') {
            throw new StockException('stock_valuation_not_ready', 'Ocenění dosud není dokončeno.', 409);
        }
        $versions = $job['input']['source_versions'];
        $date = $job['input']['date'];
        $method = $job['input']['valuation_method'] ?? StockValuationMethod::forDates(null, $date);
        if ($method !== StockValuationMethod::forSupplier($this->db->pdo(), $supplierId, $date)) {
            throw new StockException('stock_valuation_stale', 'Ocenění vychází ze starší metody ocenění skladu.', 409);
        }
        if ($this->snapshots->versions($supplierId, array_map('intval', array_keys($versions))) != $versions) {
            throw new StockException('stock_valuation_stale', 'Ocenění vychází ze staršího stavu skladu.', 409);
        }
        return $job;
    }
}
