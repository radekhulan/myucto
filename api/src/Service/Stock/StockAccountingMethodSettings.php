<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingFrameworkRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\ActivityLogger;
use PDO;

final class StockAccountingMethodSettings
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccountingFrameworkRepository $frameworks,
        private readonly AccountingSupplierSettingsRepository $accountingSettings,
        private readonly ActivityLogger $audit,
        private readonly StockTransitionPreview $transition,
    ) {}

    public function state(int $supplierId): array
    {
        return $this->buildState($supplierId, $this->history($supplierId), $this->periods($supplierId), $this->company($supplierId),
            StockAccountingTaxSettings::history($this->db->pdo(), $supplierId));
    }

    public function preview(int $supplierId, string $date, string $method): array
    {
        if (!IsoDate::isValid($date) || $date < '1900-01-01' || !in_array($method, ['A', 'B'], true)) {
            throw new StockException('stock_method_invalid_input', 'Zkontrolujte způsob a datum změny.');
        }
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            return $this->inspect($supplierId, $date, $method);
        } finally {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
        }
    }

    private function inspect(int $supplierId, string $date, string $method): array
    {
        $periods = $this->periods($supplierId);
        $company = $this->company($supplierId);
        $next = array_find($this->history($supplierId), static fn (array $row): bool => $row['starts_on'] > $date);
        $this->assertChangeAllowed($supplierId, $date, $next['starts_on'] ?? null, $method, $periods, $company);
        return $this->transition->inspect($supplierId, $date, $method, $periods, $company);
    }

    public function configure(int $supplierId, string $date, string $method, string $revision, int $actorId,
        ?array $features = null, ?string $decision = null, ?string $hash = null): array
    {
        if (!IsoDate::isValid($date) || $date < '1900-01-01' || !in_array($method, ['A', 'B'], true)) {
            throw new StockException('stock_method_invalid_input', 'Zvolte způsob účtování zásob a platné datum účinnosti.');
        }
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT stock_accounting_method');
        }
        try {
            $periods = $this->periods($supplierId, true);
            $supplier = $this->company($supplierId, true);
            $history = $this->history($supplierId, true);
            $taxHistory = StockAccountingTaxSettings::history($pdo, $supplierId, true);
            $current = 'B';
            $previous = 'B';
            $until = null;
            foreach ($history as $row) {
                if ($row['starts_on'] > $date) {
                    $until = $row['starts_on'];
                    break;
                }
                $current = $row['method'];
                if ($row['starts_on'] < $date) {
                    $previous = $current;
                }
            }
            $state = $this->buildState($supplierId, $history, $periods, $supplier, $taxHistory);
            $before = $state['features'];
            $before['tax'] = StockAccountingTaxSettings::flagAt($taxHistory, (bool) $supplier['stock_a_tax'], $date);
            $options = $features === null ? $before : StockAccountingFeatures::validate($features);
            if ($current !== $method || $options !== $before) {
                if (!hash_equals($state['revision'], $revision)) {
                    throw new StockException('stock_method_stale', 'Nastavení zásob mezitím změnil jiný uživatel. Načtěte aktuální stav.', 409);
                }
            }
            if ($current !== $method) {
                $this->assertChangeAllowed($supplierId, $date, $until, $method, $periods, $supplier);
                $preview = $this->transition->inspect($supplierId, $date, $method, $periods, $supplier);
                if (!hash_equals($preview['hash'], $hash ?? '')) {
                    throw new StockException('stock_method_preview_stale', 'Podklady se změnily. Proveďte kontrolu přechodu znovu.', 409);
                }
                if ($preview['blocked']) {
                    throw new StockException('stock_method_unbalanced', 'Před změnou vyrovnejte rozdíly skladu s účetnictvím.', 409);
                }
                $decision = trim($decision ?? '');
                if (mb_strlen($decision) > 500) {
                    throw new StockException('stock_method_invalid_input', 'Zdůvodnění smí obsahovat nejvýše 500 znaků.');
                }
                $pdo->prepare('DELETE FROM stock_accounting_methods WHERE supplier_id = ? AND starts_on = ?')->execute([$supplierId, $date]);
                if ($method !== $previous) {
                    $pdo->prepare('INSERT INTO stock_accounting_methods (supplier_id, starts_on, method, created_by, decision_note, preview_hash)
                        VALUES (?, ?, ?, ?, ?, ?)')->execute([$supplierId, $date, $method, $actorId, $decision === '' ? null : $decision, $preview['hash']]);
                }
                $history = $this->history($supplierId, true);
                $pdo->prepare('UPDATE supplier SET stock_method = ? WHERE id = ?')
                    ->execute([$history === [] ? 'B' : $history[array_key_last($history)]['method'], $supplierId]);
                $state = $this->buildState($supplierId, $history, $periods, $supplier, $taxHistory);
                $this->audit->log('stock.accounting_method_changed', $actorId, 'supplier', $supplierId,
                    ['starts_on' => $date, 'until_exclusive' => $until, 'previous_method' => $current, 'method' => $method,
                     'preview' => $preview, 'decision_note' => $decision],
                    supplierId: $supplierId);
            }
            if ($method === 'B' && !array_any($history, static fn (array $row): bool => $row['method'] === 'A')) {
                if ($current === 'B' && $options !== $before) {
                    throw new StockException('stock_method_features_require_a', 'Volby jsou dostupné pouze pro způsob A.', 409);
                }
                $options = array_fill_keys(StockAccountingFeatures::KEYS, false);
            }
            if ($options !== $before) {
                if (($method !== 'A' && $current === 'B') || !$this->canUseStockAccounting($supplier)
                    || !array_any($state['open_periods'], static fn (array $row): bool => $row['starts_on'] === $date)) {
                    throw new StockException('stock_method_features_require_a', 'Volby jsou dostupné pouze pro otevřené období způsobu A.', 409);
                }
                $nextTax = array_find($taxHistory, static fn (array $row): bool => $row['starts_on'] > $date);
                $taxUntil = $nextTax['starts_on'] ?? null;
                if ($before['tax'] !== $options['tax']) {
                    $this->assertTaxChangeAllowed($supplierId, $date, $taxUntil, $supplier);
                }
                StockAccountingFeatures::save($pdo, $supplierId, $before, $options, $date, $taxUntil);
                $this->audit->log('stock.accounting_features_changed', $actorId, 'supplier', $supplierId,
                    ['before' => $before, 'after' => $options, 'starts_on' => $date], supplierId: $supplierId);
                $state = $this->buildState($supplierId, $history, $periods, $this->company($supplierId, true),
                    StockAccountingTaxSettings::history($pdo, $supplierId, true));
            }
            if ($own) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT stock_accounting_method');
            }
            return $state;
        } catch (\Throwable $error) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $error) && $pdo->inTransaction()) {
                if ($own) {
                    $pdo->rollBack();
                } else {
                    $pdo->exec('ROLLBACK TO SAVEPOINT stock_accounting_method');
                    $pdo->exec('RELEASE SAVEPOINT stock_accounting_method');
                }
            }
            throw $error;
        }
    }

    public static function assertCompanyCanDisable(PDO $pdo, int $supplierId): void
    {
        $guard = $pdo->prepare('SELECT stock_fifo_accounting_from FROM supplier WHERE id = ? FOR UPDATE');
        $guard->execute([$supplierId]);
        if (is_string($guard->fetchColumn())) {
            throw new StockException('fifo_accounting_mode_locked', 'Firma s účetním FIFO musí mít zapnutý sklad a podvojné účetnictví.', 409);
        }
        if (self::hasMethodA($pdo, $supplierId)) {
            throw new StockException('stock_method_mode_locked', 'Firma s platným, historickým nebo naplánovaným způsobem A musí mít zapnutý sklad a podvojné účetnictví.', 409);
        }
    }

    public static function hasPeriodStart(PDO $pdo, int $supplierId, string $startsOn): bool
    {
        return self::exists($pdo, 'SELECT id FROM stock_accounting_methods WHERE supplier_id = ? AND starts_on = ? LIMIT 1',
            [$supplierId, $startsOn]) || self::exists($pdo,
            'SELECT 1 FROM stock_accounting_tax_settings WHERE supplier_id=? AND starts_on=?', [$supplierId, $startsOn]);
    }

    private static function hasMethodA(PDO $pdo, int $supplierId): bool
    {
        return self::exists($pdo, "SELECT id FROM stock_accounting_methods WHERE supplier_id = ? AND method = 'A' LIMIT 1", [$supplierId]);
    }

    public static function methodAOverlaps(PDO $pdo, int $supplierId, string $from, ?string $until): bool
    {
        $before = $pdo->prepare('SELECT method FROM stock_accounting_methods WHERE supplier_id = ? AND starts_on <= ?
            ORDER BY starts_on DESC LIMIT 1 LOCK IN SHARE MODE');
        $before->execute([$supplierId, $from]);
        return $before->fetchColumn() === 'A' || self::exists($pdo,
            "SELECT id FROM stock_accounting_methods WHERE supplier_id = ? AND starts_on > ? AND method = 'A'"
            . ($until === null ? '' : ' AND starts_on < ?') . ' LIMIT 1',
            $until === null ? [$supplierId, $from] : [$supplierId, $from, $until],
        );
    }

    private function company(int $supplierId, bool $currentRead = false): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT stock_enabled, accounting_enabled, accounting_mode,
            stock_history_locked_until, accounting_activation_status, stock_fifo_accounting_from,
            stock_a_analytics, stock_a_settlements, stock_a_tax, stock_a_fulfillment, stock_a_integrations, stock_a_consumption FROM supplier WHERE id = ?' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('supplier_not_found', 'Firma nenalezena.', 404);
    }

    private function history(int $supplierId, bool $currentRead = false): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, starts_on, method, created_by, created_at, decision_note FROM stock_accounting_methods
            WHERE supplier_id = ? ORDER BY starts_on' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function periods(int $supplierId, bool $currentRead = false): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, fiscal_year, starts_on, ends_on, status, approved_at FROM accounting_periods
            WHERE supplier_id = ? ORDER BY starts_on, id' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function buildState(int $supplierId, array $history, array $periods, array $supplier, array $taxHistory): array
    {
        $current = StockAccountingMethod::isA($this->db->pdo(), $supplierId, date('Y-m-d')) ? 'A' : 'B';
        $open = array_filter($periods, static fn (array $period): bool => $period['status'] === 'open' && $period['approved_at'] === null);
        $features = StockAccountingFeatures::fromRow($supplier);
        $features['tax'] = StockAccountingTaxSettings::flagAt($taxHistory, $features['tax'], date('Y-m-d'));
        return [
            'supplier_id' => $supplierId,
            'method' => $current,
            'history' => $history,
            'features' => $features,
            'revision' => hash('sha256', json_encode([$history, StockAccountingFeatures::fromRow($supplier), $taxHistory], JSON_THROW_ON_ERROR)),
            'stock_accounting_enabled' => $this->canUseStockAccounting($supplier),
            'open_periods' => array_values(array_map(static fn (array $period): array =>
                array_intersect_key($period, array_flip(['fiscal_year', 'starts_on', 'ends_on'])) + [
                    'tax' => StockAccountingTaxSettings::flagAt($taxHistory, (bool) $supplier['stock_a_tax'], $period['starts_on']),
                ], $open)),
        ];
    }

    private function assertTaxChangeAllowed(int $supplierId, string $date, ?string $until, array $supplier): void
    {
        $pdo = $this->db->pdo();
        $lockedUntil = $this->accountingSettings->getLockedUntil($supplierId, currentRead: true);
        if (($lockedUntil ?? '') >= $date || ($supplier['stock_history_locked_until'] ?? '') >= $date) {
            throw new StockException('stock_method_date_locked', 'Datum účinnosti spadá do zamčeného účetnictví nebo historie skladu.', 409);
        }
        if (self::exists($pdo, "SELECT 1 FROM accounting_periods p WHERE p.supplier_id=? AND p.ends_on>=? AND p.starts_on<?
            AND (p.status<>'open' OR p.approved_at IS NOT NULL
                OR EXISTS (SELECT 1 FROM income_tax_returns r WHERE r.supplier_id=p.supplier_id AND r.status='final'
                    AND ((r.taxpayer_type='po' AND r.year=p.fiscal_year)
                        OR (r.taxpayer_type='fo' AND r.year BETWEEN YEAR(p.starts_on) AND YEAR(p.ends_on))))
                OR EXISTS (SELECT 1 FROM tax_submissions s WHERE s.supplier_id=p.supplier_id
                    AND (s.status IN ('submitted','accepted') OR s.submitted_at IS NOT NULL)
                    AND ((s.form_code='dppdp9' AND s.period_year=p.fiscal_year)
                        OR (s.form_code='dpfdp7' AND s.period_year BETWEEN YEAR(p.starts_on) AND YEAR(p.ends_on))))) LIMIT 1",
            [$supplierId, $date, $until ?? '9999-12-31'])) {
            throw new StockException('stock_method_tax_period_locked', 'Změna daňového posouzení zásob zasahuje do uzavřeného období nebo do hotového přiznání k dani z příjmů.', 409);
        }
    }

    private function assertChangeAllowed(int $supplierId, string $date, ?string $until, string $method, array $periods, array $supplier): void
    {
        if (!$this->canUseStockAccounting($supplier)) {
            throw new StockException('stock_method_accounting_required', 'Nejprve uložte zapnutý Sklad a podvojné účetnictví.', 409);
        }
        if (!array_any($periods, static fn (array $period): bool => $period['starts_on'] === $date
            && $period['status'] === 'open' && $period['approved_at'] === null)) {
            throw new StockException('stock_method_period_required', 'Změna je možná k prvnímu dni otevřeného účetního období.', 409);
        }
        if (array_any($periods, static fn (array $period): bool => $period['ends_on'] >= $date
            && ($until === null || $period['starts_on'] < $until) && ($period['status'] !== 'open' || $period['approved_at'] !== null))) {
            throw new StockException('stock_method_closed_period', 'Změna zasahuje do uzavřeného, schváleného nebo právě uzavíraného účetního období.', 409);
        }
        if ($method === 'A') {
            $this->assertFrameworkAndMode($supplierId, $date, $until);
        } else {
            StockAccountingFeatures::assertCanLeaveA($this->db->pdo(), $supplierId, $date, $until);
        }
        $pdo = $this->db->pdo();
        $lockedUntil = $this->accountingSettings->getLockedUntil($supplierId, currentRead: true);
        if (($lockedUntil !== null && $lockedUntil >= $date)
            || ($supplier['stock_history_locked_until'] !== null && $supplier['stock_history_locked_until'] >= $date)) {
            throw new StockException('stock_method_date_locked', 'Datum účinnosti spadá do zamčeného účetnictví nebo historie skladu.', 409);
        }
        if ($supplier['accounting_activation_status'] === 'running' || self::exists($pdo,
            "SELECT id FROM catalog_jobs WHERE supplier_id = ? AND status IN ('queued','running') AND kind IN (?, ?, ?) LIMIT 1",
            [$supplierId, StockHistoryImportService::APPLY_KIND, StockHistoryImportService::ROLLBACK_KIND, OpeningStockImportService::APPLY_KIND],
        )) {
            throw new StockException('stock_method_active_job', 'Počkejte na dokončení aktivace účetnictví nebo importu skladu.', 409);
        }
        $this->assertOpeningTransition($supplierId, $date, $method, $periods);
        $this->assertNoOperatingData($supplierId, $date, $until);
    }

    private function canUseStockAccounting(array $supplier): bool
    {
        return (bool) $supplier['stock_enabled'] && (bool) $supplier['accounting_enabled']
            && $supplier['accounting_mode'] === 'double_entry';
    }

    private function assertFrameworkAndMode(int $supplierId, string $date, ?string $until): void
    {
        $framework = $this->frameworks->forDateForUpdate($supplierId, $date) ?? AccountingFrameworkService::CZ_500;
        if ($framework !== AccountingFrameworkService::CZ_500 || array_any($this->frameworks->listForTenantForUpdate($supplierId),
            static fn (array $row): bool => $row['effective_from'] > $date && ($until === null || $row['effective_from'] < $until)
                && $row['accounting_framework'] !== AccountingFrameworkService::CZ_500)) {
            throw new StockException('stock_method_framework_required', 'Způsob A je dostupný pouze v účetním rámci vyhlášky 500/2002 Sb.', 409);
        }
        $pdo = $this->db->pdo();
        $lastMode = $pdo->prepare('SELECT accounting_mode FROM supplier_accounting_modes WHERE supplier_id = ? AND effective_from <= ?
            ORDER BY effective_from DESC LIMIT 1 LOCK IN SHARE MODE');
        $lastMode->execute([$supplierId, $date]);
        if ($lastMode->fetchColumn() === 'tax_evidence' || self::exists($pdo,
            "SELECT effective_from FROM supplier_accounting_modes WHERE supplier_id = ? AND accounting_mode = 'tax_evidence' AND effective_from > ?"
                . ($until !== null ? ' AND effective_from < ?' : '') . ' LIMIT 1',
            $until === null ? [$supplierId, $date] : [$supplierId, $date, $until],
        )) {
            throw new StockException('stock_method_accounting_required', 'Způsob A vyžaduje podvojné účetnictví po celou dobu své účinnosti.', 409);
        }
    }

    private function assertOpeningTransition(int $supplierId, string $date, string $method, array $periods): void
    {
        $pdo = $this->db->pdo();
        $previousEnd = (new \DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
        $previous = array_find($periods, static fn (array $period): bool => $period['ends_on'] === $previousEnd);
        if ($previous === null) return;

        if ($method === 'A' && self::exists($pdo, "SELECT id FROM journal_entries
            WHERE supplier_id = ? AND source_type = 'closing' AND source_id = ? AND posted_at IS NOT NULL LIMIT 1",
            [$supplierId, ClosingSourceId::stockOpening((int) $previous['id'])],
        )) {
            throw new StockException('stock_method_b_opening_posted', 'Zásoby způsobu B už byly v novém období rozpuštěny do nákladů. V uzávěrce vraťte krok Otevřít období, změňte způsob a období znovu otevřete.', 409);
        }
        if ($method === 'B' && StockAccountingMethod::isA($pdo, $supplierId, $previousEnd, true)) {
            $period = array_find($periods, static fn (array $period): bool => $period['starts_on'] === $date);
            if (self::exists($pdo, "SELECT id FROM journal_entries WHERE supplier_id = ? AND source_type = 'opening'
                AND source_id = ? AND posted_at IS NOT NULL LIMIT 1", [$supplierId, (int) $period['id']])) {
                throw new StockException('stock_method_a_opening_posted', 'Rozvaha už byla otevřena pro způsob A. V uzávěrce vraťte krok Otevřít období, změňte způsob a období znovu otevřete pro rozpuštění zásob do nákladů.', 409);
            }
        }
    }

    private function assertNoOperatingData(int $supplierId, string $date, ?string $until): void
    {
        $pdo = $this->db->pdo();
        $range = $until === null ? [$supplierId, $date] : [$supplierId, $date, $until];
        if (self::exists($pdo, "SELECT id FROM stock_documents WHERE supplier_id = ? AND status IN ('posted','reversed') AND doc_date >= ?"
            . ($until === null ? '' : ' AND doc_date < ?') . ' LIMIT 1', $range)) {
            throw new StockException('stock_method_stock_documents_exist', 'V dotčených obdobích již jsou zaúčtované skladové pohyby.', 409);
        }
        if (self::exists($pdo, "SELECT id FROM stock_takes WHERE supplier_id = ? AND status IN ('preparing','counting','closed') AND take_date >= ?"
            . ($until === null ? '' : ' AND take_date < ?') . ' LIMIT 1', $range)) {
            throw new StockException('stock_method_stock_takes_exist', 'V dotčených obdobích už probíhá nebo byla uzavřena inventura.', 409);
        }
        if (self::exists($pdo, "SELECT e.id FROM journal_entries e FORCE INDEX (idx_je_supplier_entry_date) WHERE e.supplier_id = ? AND e.entry_date >= ?"
            . ($until === null ? '' : ' AND e.entry_date < ?') . " AND e.source_type <> 'opening' AND (
                e.source_type IN ('stock','stock_adjustment','stock_tax','stock_acquisition','stock_return_match','stock_tax_vat')
                OR (e.source_type = 'purchase_invoice' AND (
                    EXISTS (SELECT 1 FROM purchase_invoices p
                        JOIN purchase_invoice_items pi ON pi.purchase_invoice_id = p.id
                        WHERE p.id = e.source_id AND p.supplier_id = e.supplier_id AND pi.stock_item_id IS NOT NULL)
                    OR EXISTS (SELECT 1 FROM stock_documents d WHERE d.purchase_invoice_id = e.source_id AND d.supplier_id = e.supplier_id)
                    OR EXISTS (SELECT 1 FROM stock_landed_costs c WHERE c.purchase_invoice_id = e.source_id AND c.supplier_id = e.supplier_id)
                ))
                OR EXISTS (SELECT 1 FROM journal_entry_lines l
                    JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
                    WHERE l.entry_id = e.id AND l.supplier_id = e.supplier_id
                    AND (a.account_code LIKE '11%' OR a.account_code LIKE '12%' OR a.account_code LIKE '13%'))
            ) LIMIT 1", $range)) {
            throw new StockException('stock_method_journal_exists', 'V dotčených obdobích již existují účetní zápisy zásob nebo skladových přijatých faktur.', 409);
        }
    }

    private static function exists(PDO $pdo, string $sql, array $params): bool
    {
        $stmt = $pdo->prepare($sql . ' LOCK IN SHARE MODE NOWAIT');
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }
}
