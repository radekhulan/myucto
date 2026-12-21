<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\WarehouseRepository;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Http\IsoDate;
use PDO;

final class StockWarehouseAnalytics
{
    public const STOCK_ACCOUNTS = ['material' => '112', 'goods' => '132', 'product' => '123'];

    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly WarehouseRepository $warehouses,
        private readonly PostingService $posting,
        private readonly StockWarehouseOpeningTransfer $openingTransfer,
    ) {}

    public function map(int $supplierId, string $date, bool $currentRead = false): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT m.warehouse_id, m.item_type, m.account_code, m.starts_on
            FROM stock_warehouse_accounts m
            WHERE m.supplier_id = ? AND m.starts_on <= ?
              AND NOT EXISTS (SELECT 1 FROM stock_warehouse_accounts n
                WHERE n.supplier_id = m.supplier_id AND n.warehouse_id = m.warehouse_id AND n.item_type = m.item_type
                  AND n.starts_on > m.starts_on AND n.starts_on <= ?)
            ORDER BY m.warehouse_id, m.item_type" . ($currentRead ? ' LOCK IN SHARE MODE' : ''));
        $stmt->execute([$supplierId, $date, $date]);
        $map = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $map[(int) $row['warehouse_id']][$row['item_type']] = $row['account_code'];
        }
        return $map;
    }

    public function state(int $supplierId, string $date): array
    {
        $this->assertDate($date);
        $pdo = $this->db->pdo();
        $warehouses = $this->warehouses->listForSupplier($supplierId);
        $choices = [];
        foreach ($this->accounts->listForTenant($supplierId, date: $date) as $account) {
            $code = $account['account_code'];
            $kind = array_search(substr($code, 0, 3), self::STOCK_ACCOUNTS, true);
            if ($kind !== false && !$account['is_synthetic'] && $account['is_active'] && $account['account_type'] === 'asset') {
                $choices[$kind][] = ['code' => $code, 'name' => $account['name'] ?? $code];
            }
        }
        $map = $this->map($supplierId, $date);
        $methodA = StockAccountingMethod::isA($pdo, $supplierId, $date);
        $enabled = StockAccountingFeatures::enabled($pdo, $supplierId, 'analytics');
        $period = $methodA && $enabled ? $this->periods->findForDate($supplierId, $date) : null;
        $lockedUntil = $period === null ? null : $this->posting->currentLockedUntil($supplierId);
        return [
            'date' => $date,
            'supplier_id' => $supplierId,
            'revision' => self::revision($date, $map),
            'method_a' => $methodA,
            'enabled' => $enabled,
            'opening_transfer_available' => $period !== null && $date === $period['starts_on']
                && $period['status'] === 'open' && $period['approved_at'] === null && ($lockedUntil === null || $date > $lockedUntil),
            'warehouses' => array_map(static fn (array $warehouse): array => [
                'id' => (int) $warehouse['id'], 'code' => $warehouse['code'], 'name' => $warehouse['name'],
            ], $warehouses),
            'accounts' => $choices,
            'mapping' => $map,
        ];
    }

    public function configure(
        int $supplierId, string $date, array $rows, int $actorId, ?string $revision = null,
        ?string $transferHash = null, bool $previewTransfer = false,
    ): array
    {
        $this->assertDate($date);
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Nastavení skladových analytik vlastní svou transakci.');
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            StockFifoAccountingService::lockSupplierForStock($pdo, $supplierId, $date, requireExclusive: true);
            if (!StockAccountingFeatures::enabled($pdo, $supplierId, 'analytics')
                || !StockAccountingMethod::isA($pdo, $supplierId, $date, currentRead: true)) {
                throw new StockException('stock_analytics_unavailable', 'Skladové analytiky vyžadují zapnutou volbu pro způsob A.', 409);
            }
            $period = $this->periods->findForDateForUpdate($supplierId, $date);
            if ($period === null || $period['status'] !== 'open' || $period['approved_at'] !== null) {
                throw new StockException('stock_analytics_period', 'Analytiku lze změnit pouze v otevřeném období.', 409);
            }
            $lockedUntil = $this->posting->currentLockedUntil($supplierId);
            if ($lockedUntil !== null && $lockedUntil >= $date) {
                throw new StockException('stock_analytics_period', 'Datum změny patří do uzamčené části období.', 409);
            }
            $warehouseIds = array_fill_keys(array_column($this->warehouses->listForSupplier($supplierId), 'id'), true);
            $accountMap = $this->accounts->codeToIdMap($supplierId, $date, true);
            $map = $this->map($supplierId, $date, true);
            if ($revision !== null && !hash_equals(self::revision($date, $map), $revision)) {
                throw new StockException('stock_analytics_stale', 'Nastavení se mezitím změnilo. Načtěte platnou mapu znovu.', 409);
            }
            $changes = [];
            $journalId = null;
            $seen = [];
            foreach ($rows as $row) {
                $warehouse = is_array($row) ? filter_var($row['warehouse_id'] ?? null, FILTER_VALIDATE_INT) : false;
                $kind = $row['item_type'] ?? '';
                $code = $row['account_code'] ?? null;
                if (!$warehouse || !isset($warehouseIds[$warehouse]) || !is_string($kind) || !isset(self::STOCK_ACCOUNTS[$kind]) || isset($seen[$warehouse][$kind])) {
                    throw new StockException('stock_analytics_invalid', 'Vyberte platný sklad a druh zásob. Každé přiřazení smí být uvedeno jen jednou.', 422);
                }
                $seen[$warehouse][$kind] = true;
                if ($code !== null) {
                    $account = is_string($code) ? ($accountMap[$code] ?? null) : null;
                    if ($account === null || !$account['is_active'] || $account['account_type'] !== 'asset'
                        || $this->accounts->findByCode($supplierId, $code, $date)['is_synthetic'] || $code === self::STOCK_ACCOUNTS[$kind] || !str_starts_with($code, self::STOCK_ACCOUNTS[$kind])) {
                        throw new StockException('stock_analytics_account_invalid', 'Zvolte aktivní analytický účet vlastního rozvrhu pod správnou syntetikou.', 422);
                    }
                }
                if (($map[$warehouse][$kind] ?? null) !== $code) {
                    $changes[] = ['warehouse_id' => $warehouse, 'item_type' => $kind, 'account_code' => $code];
                }
            }
            if ($changes !== []) {
                $this->assertUnused($supplierId, $date, $changes);
                $opening = $this->balances($supplierId, $date, exclusive: true);
                foreach ($changes as $change) {
                    $balance = $opening[$change['warehouse_id']][$change['item_type']] ?? 0;
                    if ($balance !== 0 && $date !== $period['starts_on']) {
                        throw new StockException('stock_analytics_opening_required',
                            'Analytiku skladu se zůstatkem nastavte od počátku období a rozdělte počáteční zápis podle skladů.', 409,
                            ['warehouse_id' => $change['warehouse_id'], 'item_type' => $change['item_type']]);
                    }
                }
            }
            if ($previewTransfer || $transferHash !== null) {
                if ($date !== $period['starts_on']) {
                    throw new StockException('stock_analytics_opening_required', 'Převod počátečních zásob patří k prvnímu dni účetního období.', 409);
                }
                $plan = $this->openingTransfer->plan($supplierId, $period, $map, $changes, $this->balances($supplierId, $date));
                if ($previewTransfer) {
                    $pdo->rollBack();
                    return array_intersect_key($plan, array_flip(['status', 'lines', 'preview_hash']));
                }
                if ($plan['status'] !== 'ready' || !hash_equals($plan['preview_hash'], $transferHash)) {
                    throw new StockException('stock_analytics_transfer_stale', 'Náhled převodu již neodpovídá zůstatkům a mapě účtů.', 409);
                }
                $journalId = $this->openingTransfer->post($supplierId, $period, $plan, $actorId);
            }
            if ($changes !== []) {
                $pdo->prepare("INSERT INTO stock_warehouse_accounts (supplier_id, warehouse_id, item_type, starts_on, account_code, created_by)
                    SELECT ?, j.warehouse_id, j.item_type, ?, j.account_code, ?
                    FROM JSON_TABLE(?, '$[*]' COLUMNS (warehouse_id BIGINT PATH '$.warehouse_id',
                        item_type VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.item_type', account_code VARCHAR(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.account_code')) j
                    ON DUPLICATE KEY UPDATE account_code = VALUES(account_code), created_by = VALUES(created_by), created_at = NOW()")
                    ->execute([$supplierId, $date, $actorId, json_encode($changes, JSON_THROW_ON_ERROR)]);
            }
            $result = $this->state($supplierId, $date);
            if ($journalId !== null) {
                $result['transfer_journal_entry_id'] = $journalId;
            }
            $pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    public function balances(int $supplierId, string $date, bool $exclusive = false): array
    {
        $operator = $exclusive ? '<' : '<=';
        $stmt = $this->db->pdo()->prepare("WITH legs AS (
            SELECT d.warehouse_id, d.warehouse_to_id, d.doc_type, i.item_type, l.value_total
            FROM stock_document_lines l
            JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
            JOIN stock_items i ON i.supplier_id = l.supplier_id AND i.id = l.stock_item_id
            WHERE l.supplier_id = ? AND l.doc_date $operator ? AND d.status IN ('posted', 'reversed')
              AND NOT (d.doc_type = 'transfer' AND d.warehouse_id = d.warehouse_to_id)
        ), amounts AS (
            SELECT warehouse_id, item_type, IF(doc_type = 'receipt', value_total, -value_total) AS amount FROM legs
            UNION ALL
            SELECT warehouse_to_id, item_type, value_total FROM legs WHERE doc_type = 'transfer'
            UNION ALL
            SELECT p.warehouse_id, i.item_type, p.amount FROM stock_dated_cost_parts p
            JOIN stock_items i ON i.supplier_id = p.supplier_id AND i.id = p.stock_item_id
            WHERE p.supplier_id = ? AND p.entry_date $operator ?
        )
        SELECT warehouse_id, item_type, SUM(amount) AS amount FROM amounts GROUP BY warehouse_id, item_type");
        $stmt->execute([$supplierId, $date, $supplierId, $date]);
        $values = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $values[(int) $row['warehouse_id']][$row['item_type']] = StockValuation::valueToC($row['amount']);
        }
        return $values;
    }

    public function currentBalances(int $supplierId, string $date): ?array
    {
        $pdo = $this->db->pdo();
        $later = $pdo->prepare("SELECT 1 FROM stock_documents
            WHERE supplier_id = ? AND doc_date > ? AND status IN ('posted', 'reversed')
              AND NOT (doc_type = 'transfer' AND warehouse_id = warehouse_to_id) LIMIT 1");
        $later->execute([$supplierId, $date]);
        if ($later->fetchColumn() !== false) {
            return null;
        }
        $laterCost = $pdo->prepare('SELECT 1 FROM stock_dated_cost_parts WHERE supplier_id = ? AND entry_date > ? AND amount <> 0 LIMIT 1');
        $laterCost->execute([$supplierId, $date]);
        if ($laterCost->fetchColumn() !== false) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT l.warehouse_id, i.item_type, SUM(l.value_total) AS amount
            FROM stock_levels l JOIN stock_items i ON i.supplier_id = l.supplier_id AND i.id = l.stock_item_id
            WHERE l.supplier_id = ? GROUP BY l.warehouse_id, i.item_type');
        $stmt->execute([$supplierId]);
        $values = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $values[(int) $row['warehouse_id']][$row['item_type']] = StockValuation::valueToC($row['amount']);
        }
        return $values;
    }

    private function assertUnused(int $supplierId, string $date, array $changes): void
    {
        $stmt = $this->db->pdo()->prepare("WITH wanted AS (
            SELECT warehouse_id, item_type FROM JSON_TABLE(?, '$[*]' COLUMNS (
                warehouse_id BIGINT PATH '$.warehouse_id', item_type VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.item_type')) j
           )
           SELECT 1 FROM stock_documents d
           JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
           JOIN stock_items i ON i.supplier_id = l.supplier_id AND i.id = l.stock_item_id
           JOIN wanted w ON w.item_type = i.item_type AND w.warehouse_id IN (d.warehouse_id, d.warehouse_to_id)
           WHERE d.supplier_id = ? AND d.doc_date >= ? AND d.status IN ('posted', 'reversed')
             AND NOT (d.doc_type = 'transfer' AND d.warehouse_id = d.warehouse_to_id)
             AND COALESCE(d.accounting_purpose, '') <> 'opening'
           UNION ALL
           SELECT 1 FROM stock_dated_cost_parts p
           JOIN stock_items i ON i.supplier_id = p.supplier_id AND i.id = p.stock_item_id
           JOIN wanted w ON w.item_type = i.item_type AND w.warehouse_id = p.warehouse_id
           WHERE p.supplier_id = ? AND p.entry_date >= ? AND p.amount <> 0
           LIMIT 1 LOCK IN SHARE MODE");
        $stmt->execute([json_encode($changes, JSON_THROW_ON_ERROR), $supplierId, $date, $supplierId, $date]);
        if ($stmt->fetchColumn() !== false) {
            throw new StockException('stock_analytics_used', 'Od uvedeného data již existuje pohyb zásob. Zvolte pozdější datum změny.', 409);
        }
    }

    public function guardHistory(int $supplierId, string $date): void
    {
        $prefix = StockWarehouseOpeningTransfer::DOCUMENT_PREFIX;
        $stmt = $this->db->pdo()->prepare("SELECT 1
            FROM stock_warehouse_accounts m
            WHERE m.supplier_id = ? AND m.starts_on > ?
              AND (EXISTS (SELECT 1 FROM stock_documents d
                WHERE d.supplier_id = m.supplier_id AND d.doc_date >= m.starts_on AND d.status IN ('posted', 'reversed')
                  AND m.warehouse_id IN (d.warehouse_id, d.warehouse_to_id) AND NOT (d.doc_type = 'transfer' AND d.warehouse_id = d.warehouse_to_id))
                OR EXISTS (SELECT 1 FROM stock_dated_cost_parts p
                  WHERE p.supplier_id = m.supplier_id AND p.entry_date >= m.starts_on AND p.warehouse_id = m.warehouse_id AND p.amount <> 0)
                OR EXISTS (SELECT 1 FROM journal_entries e
                    WHERE e.supplier_id = m.supplier_id AND e.entry_date = m.starts_on AND e.source_type = 'manual'
                      AND e.document_no LIKE CONCAT('{$prefix}', m.starts_on, '-%') AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL))
            LIMIT 1 LOCK IN SHARE MODE");
        $stmt->execute([$supplierId, $date]);
        if ($stmt->fetchColumn() !== false) {
            throw new StockException('stock_analytics_opening_locked', 'Pohyb by změnil stav převedený na účinnou skladovou analytiku.', 409);
        }
    }

    private static function revision(string $date, array $map): string
    {
        return hash('sha256', json_encode([$date, $map], JSON_THROW_ON_ERROR));
    }

    private function assertDate(string $date): void
    {
        if (!IsoDate::isValid($date)) {
            throw new StockException('stock_analytics_invalid', 'Datum účinnosti není platné.', 422);
        }
    }
}
