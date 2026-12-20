<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AccountingPeriodProvisioner;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\ActivityLogger;
use PDO;

final class StockFifoAccountingService
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockFifoBookValuation $book,
        private readonly ActivityLogger $audit,
        private readonly AccountingPeriodProvisioner $provisioner,
    ) {}

    public static function lockSupplierForStock(PDO $pdo, int $supplierId, ?string $date = null, bool $requireExclusive = false): bool
    {
        return self::lockStockContext($pdo, $supplierId, $date, $requireExclusive) !== null;
    }

    private static function lockStockContext(PDO $pdo, int $supplierId, ?string $date, bool $requireExclusive): ?array
    {
        $known = self::stockContext($pdo, $supplierId);
        if ($known === null) return null;

        $hasMethodA = (bool) $known['has_method_a'];
        $start = $known['stock_fifo_accounting_from'];
        $exclusive = $hasMethodA || $start !== null || $requireExclusive;
        if ($exclusive) {
            $from = $hasMethodA ? null : ($start === null || ($date !== null && $date < $start) ? $date : $start);
            self::lockPeriods($pdo, $supplierId, $from, $hasMethodA);
        }
        $current = self::stockContext($pdo, $supplierId, $exclusive ? ' FOR UPDATE' : ' LOCK IN SHARE MODE');
        if ($current !== null && ((!$hasMethodA && (bool) $current['has_method_a'])
            || ($start === null && $current['stock_fifo_accounting_from'] !== null))) {
            throw new StockException('fifo_accounting_retry', 'Během pohybu se změnil způsob účtování nebo ocenění zásob. Zopakujte operaci.', 409);
        }
        return $current;
    }

    private static function stockContext(PDO $pdo, int $supplierId, string $lock = ''): ?array
    {
        $stmt = $pdo->prepare("SELECT s.stock_fifo_accounting_from, EXISTS (
            SELECT 1 FROM stock_accounting_methods m WHERE m.supplier_id = s.id AND m.method = 'A'"
            . ($lock === '' ? '' : ' LOCK IN SHARE MODE') . ') AS has_method_a FROM supplier s WHERE s.id = ?' . $lock);
        $stmt->execute([$supplierId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function lockPeriods(PDO $pdo, int $supplierId, ?string $from, bool $exclusive): void
    {
        $stmt = $pdo->prepare('SELECT id FROM accounting_periods WHERE supplier_id = ?'
            . ($from === null ? '' : ' AND ends_on >= ?') . ' ORDER BY starts_on, id'
            . ($exclusive ? ' FOR UPDATE' : ' LOCK IN SHARE MODE'));
        $stmt->execute($from === null ? [$supplierId] : [$supplierId, $from]);
        $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public function preview(int $supplierId, string $effectiveFrom): array
    {
        self::assertDate($effectiveFrom);
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->beginTransaction();
        }
        try {
            $result = $this->assess($supplierId, $effectiveFrom, $this->supplier($supplierId));
            if ($result['can_activate']) {
                try {
                    $result += $this->book->comparison($supplierId, $effectiveFrom);
                } catch (StockException $error) {
                    if ($error->httpStatus >= 500) throw $error;
                    $result['can_activate'] = false;
                    $result['blockers'][] = ['code' => 'replay_conflict', 'count' => 1, 'reason' => $error->errorCode];
                }
            }
            if ($own) $pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    public function configure(int $supplierId, string $effectiveFrom, ?int $actorId): array
    {
        self::assertDate($effectiveFrom);
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
        }
        try {
            self::lockSupplierForStock($pdo, $supplierId, $effectiveFrom, requireExclusive: true);
            $supplier = $this->supplier($supplierId, ' FOR UPDATE');
            $assessment = $this->assess($supplierId, $effectiveFrom, $supplier);
            if ($supplier['stock_fifo_accounting_from'] === $effectiveFrom) {
                if ($own) $pdo->commit();
                return $assessment;
            }
            if (!$assessment['can_activate']) {
                throw new StockException('fifo_accounting_blocked', 'Účetní FIFO v tomto období nelze zapnout.', 409, ['blockers' => $assessment['blockers']]);
            }
            $this->book->revalue($supplierId, $effectiveFrom, $effectiveFrom);
            $pdo->prepare('UPDATE supplier SET stock_fifo_accounting_from = ? WHERE id = ?')->execute([$effectiveFrom, $supplierId]);
            if ($actorId !== null) {
                $this->audit->log('stock.fifo_accounting_configured', $actorId, 'supplier', $supplierId, [
                    'effective_from' => $effectiveFrom,
                    'opening_value_czk' => $assessment['opening_value_czk'],
                    'opening_items' => $assessment['opening_items'],
                ], supplierId: $supplierId);
            }
            if ($own) $pdo->commit();
            $assessment['stock_fifo_accounting_from'] = $effectiveFrom;
            $assessment['can_activate'] = false;
            return $assessment;
        } catch (\Throwable $error) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    public function logLandedCostChange(int $supplierId, int $documentId, ?int $actorId, int $costCount): void
    {
        if ($actorId !== null) {
            $this->audit->log('stock.fifo_landed_costs_updated', $actorId, 'stock_document', $documentId,
                ['cost_count' => $costCount], supplierId: $supplierId);
        }
    }

    /** @return ?string Start of the accounting valuation used by this movement. */
    public function lockForMovement(int $supplierId, string $date): ?string
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new \LogicException('Účetní ocenění vyžaduje transakci.');
        }
        $supplier = self::lockStockContext($this->db->pdo(), $supplierId, $date, false)
            ?? throw new StockException('supplier_not_found', 'Firma nenalezena.', 404);
        $start = $supplier['stock_fifo_accounting_from'];
        if ($start === null) {
            return null;
        }
        if ($date < $start) {
            if ($this->book->hasMovementsFrom($supplierId, $start)) {
                throw new StockException('fifo_accounting_opening_locked', 'Doklad před začátkem účetního FIFO by změnil již převzatý počáteční stav.', 409);
            }
            return null;
        }
        $period = $this->db->pdo()->prepare("SELECT id FROM accounting_periods WHERE supplier_id = ?
            AND ? BETWEEN starts_on AND ends_on AND status = 'open' AND approved_at IS NULL LIMIT 1 LOCK IN SHARE MODE");
        $period->execute([$supplierId, $date]);
        $open = $period->fetchColumn();
        if ($open === false) {
            try {
                $created = $this->provisioner->ensureOpenPeriodForDate($supplierId, $date, AccountingPeriodProvisioner::REASON_POSTING);
            } catch (PostingException) {
                $created = null;
            }
            $open = $created !== null && $created['status'] === 'open' && $created['approved_at'] === null;
        }
        if ($open === false) {
            throw new StockException('stock_recompute_locked_period', 'Pro pohyb oceněný účetním FIFO je potřeba otevřené účetní období.', 409);
        }
        return $start;
    }

    private function assess(int $supplierId, string $date, array $supplier): array
    {
        $blockers = [];
        $active = $supplier['stock_fifo_accounting_from'];
        if ($active !== null && $active !== $date) {
            $blockers[] = ['code' => 'already_configured', 'count' => 1];
        }
        if (empty($supplier['stock_enabled']) || empty($supplier['accounting_enabled'])
            || $supplier['accounting_mode'] !== 'double_entry') {
            $blockers[] = ['code' => 'stock_accounting_required', 'count' => 1];
        }
        $pdo = $this->db->pdo();
        $period = $pdo->prepare('SELECT status, approved_at FROM accounting_periods WHERE supplier_id = ? AND starts_on = ?');
        $period->execute([$supplierId, $date]);
        $periodRow = $period->fetch(PDO::FETCH_ASSOC);
        if ($periodRow === false || $periodRow['status'] !== 'open' || $periodRow['approved_at'] !== null) {
            $blockers[] = ['code' => 'period_start_required', 'count' => 1] + $this->periodHint($supplierId, $date, $periodRow);
        }
        $closed = $pdo->prepare("SELECT COUNT(*) FROM accounting_periods
            WHERE supplier_id = ? AND ends_on >= ? AND (status <> 'open' OR approved_at IS NOT NULL)");
        $closed->execute([$supplierId, $date]);
        if ($count = (int) $closed->fetchColumn()) {
            $blockers[] = ['code' => 'closed_periods', 'count' => $count];
        }
        $import = $pdo->prepare("SELECT COUNT(*) FROM catalog_jobs WHERE supplier_id = ? AND status IN ('queued','running') AND kind IN (?, ?)");
        $import->execute([$supplierId, StockHistoryImportService::APPLY_KIND, StockHistoryImportService::ROLLBACK_KIND]);
        if ($import->fetchColumn() || ($supplier['stock_history_locked_until'] !== null && $supplier['stock_history_locked_until'] >= $date)) {
            $blockers[] = ['code' => 'stock_history_locked', 'count' => 1];
        }
        $methodAMovements = $pdo->prepare("SELECT d.id FROM stock_documents d
            WHERE d.supplier_id = ? AND d.status IN ('posted','reversed') AND d.doc_date >= ?
            AND (SELECT m.method FROM stock_accounting_methods m WHERE m.supplier_id = d.supplier_id AND m.starts_on <= d.doc_date
                ORDER BY m.starts_on DESC LIMIT 1) = 'A' LIMIT 1");
        $methodAMovements->execute([$supplierId, $date]);
        if ($methodAMovements->fetchColumn() !== false) {
            $blockers[] = ['code' => 'method_a_movements', 'count' => 1];
        }
        $opening = $this->book->opening($supplierId, $date);
        $broken = array_filter($opening, static fn (array $row): bool => $row['quantity_t'] < 0 || $row['value_c'] < 0
            || ($row['quantity_t'] === 0 && $row['value_c'] !== 0));
        if ($broken !== []) {
            $blockers[] = ['code' => 'opening_inconsistent', 'count' => count($broken)];
        }
        return [
            'stock_fifo_accounting_from' => $active,
            'effective_from' => $date,
            'can_activate' => $active === null && $blockers === [],
            'blockers' => $blockers,
            'opening_value_czk' => StockValuation::cToDecimal(array_sum(array_column($opening, 'value_c'))),
            'opening_items' => count(array_unique(array_column(array_filter($opening, static fn (array $row): bool => $row['quantity_t'] !== 0), 'stock_item_id'))),
        ];
    }

    /**
     * Proč datum přechodu nesedí na začátek otevřeného období, aby UI nabídlo nápravu:
     * založit chybějící rok, použít skutečný začátek období, nebo období znovu otevřít.
     *
     * @param array<string,mixed>|false $periodRow období začínající přesně k datu
     * @return array{reason:string,fiscal_year?:int,starts_on?:string}
     */
    private function periodHint(int $supplierId, string $date, array|false $periodRow): array
    {
        if ($periodRow !== false) {
            return ['reason' => 'closed'];
        }
        $covering = $this->db->pdo()->prepare('SELECT fiscal_year, starts_on FROM accounting_periods
            WHERE supplier_id = ? AND ? BETWEEN starts_on AND ends_on ORDER BY starts_on LIMIT 1');
        $covering->execute([$supplierId, $date]);
        $row = $covering->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return ['reason' => 'not_start', 'fiscal_year' => (int) $row['fiscal_year'], 'starts_on' => (string) $row['starts_on']];
        }
        $bounds = $this->provisioner->boundsForDate($supplierId, $date);
        return ['reason' => 'missing', 'fiscal_year' => (int) ($bounds['fiscal_year'] ?? substr($date, 0, 4))];
    }

    private function supplier(int $supplierId, string $lock = ''): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT stock_fifo_accounting_from, stock_enabled, accounting_enabled, accounting_mode,
                stock_history_locked_until FROM supplier WHERE id = ?' . $lock);
        $stmt->execute([$supplierId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('supplier_not_found', 'Firma nenalezena.', 404);
    }

    private static function assertDate(string $date): void
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date || $date < '1900-01-01') {
            throw new StockException('fifo_accounting_invalid_date', 'Zadejte platné datum zahájení účetního FIFO.', 422);
        }
    }
}
