<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use PDO;

final class StockAccountingFeatures
{
    public const KEYS = ['analytics', 'settlements', 'tax', 'fulfillment', 'integrations', 'consumption'];

    public static function enabled(PDO $pdo, int $supplierId, string $key): bool
    {
        if (!in_array($key, self::KEYS, true)) {
            throw new \InvalidArgumentException('Neznámá volba skladu.');
        }
        if ($key === 'tax') {
            return StockAccountingTaxSettings::enabledForDate($pdo, $supplierId, date('Y-m-d'));
        }
        $lock = $pdo->inTransaction() ? ' LOCK IN SHARE MODE' : '';
        $stmt = $pdo->prepare("SELECT stock_a_{$key} FROM supplier
            WHERE id = ? AND stock_enabled = 1 AND accounting_enabled = 1 AND accounting_mode = 'double_entry'{$lock}");
        $stmt->execute([$supplierId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function fromRow(array $row): array
    {
        $result = [];
        foreach (self::KEYS as $key) {
            $result[$key] = (bool) ($row['stock_a_' . $key] ?? false);
        }
        return $result;
    }

    private const UNSETTLED = "SELECT 1 FROM stock_acquisition_cases c LEFT JOIN stock_acquisition_events e
        ON e.supplier_id = c.supplier_id AND e.case_id = c.id AND e.kind = 'release' AND e.reversed_on IS NULL
        WHERE c.supplier_id = ? AND c.status IN ('draft','confirmed')
        GROUP BY c.id, c.status, c.quantity HAVING c.status = 'draft' OR c.quantity > COALESCE(SUM(e.quantity),0) LIMIT 1";
    private const ALLOWANCES = "SELECT 1 FROM stock_tax_allowance_events WHERE supplier_id = ? GROUP BY warehouse_id, stock_item_id
        HAVING SUM(IF(kind='create',amount,-amount)) <> 0 LIMIT 1";

    public static function assertCanLeaveA(PDO $pdo, int $supplierId, string $date, ?string $until): void
    {
        $stmt = $pdo->prepare("SELECT 1 FROM stock_direct_consumption_rules
            WHERE supplier_id = ? AND ends_on >= ? AND starts_on < ? LIMIT 1");
        $stmt->execute([$supplierId, $date, $until ?? '9999-12-31']);
        if ($stmt->fetchColumn() !== false) {
            throw new StockException('stock_method_active_consumption', 'Do dotčeného období zasahuje pravidlo přímé spotřeby.', 409);
        }
        foreach (['settlements' => self::UNSETTLED, 'tax' => self::ALLOWANCES] as $key => $query) {
            $stmt = $pdo->prepare($query);
            $stmt->execute([$supplierId]);
            if ($stmt->fetchColumn() !== false) {
                throw new StockException('stock_method_active_' . $key, 'Před změnou způsobu vypořádejte otevřené případy zásob.', 409);
            }
        }
    }

    public static function assertNoPlannedB(PDO $pdo, int $supplierId, string $date): void
    {
        $stmt = $pdo->prepare("SELECT 1 FROM stock_accounting_methods WHERE supplier_id = ? AND starts_on > ? AND method = 'B' LIMIT 1 LOCK IN SHARE MODE");
        $stmt->execute([$supplierId, $date]);
        if ($stmt->fetchColumn() !== false) {
            throw new StockException('stock_method_planned_b', 'Nejprve odvolejte plánovaný přechod na B. Po vypořádání případu jej lze znovu naplánovat.', 409);
        }
    }

    public static function save(PDO $pdo, int $supplierId, array $before, array $options, string $startsOn, ?string $taxUntil): void
    {
        $checks = [
            'consumption' => 'SELECT 1 FROM stock_direct_consumption_rules WHERE supplier_id = ? AND ends_on >= CURRENT_DATE LIMIT 1',
            'analytics' => 'SELECT 1 FROM stock_warehouse_accounts WHERE supplier_id = ? AND account_code IS NOT NULL LIMIT 1',
            'settlements' => self::UNSETTLED,
            'fulfillment' => "SELECT 1 FROM stock_delivery_cases WHERE supplier_id = ? AND closed_on IS NULL LIMIT 1",
        ];
        foreach ($checks as $key => $query) {
            if (!$before[$key] || $options[$key]) continue;
            $stmt = $pdo->prepare($query);
            $stmt->execute([$supplierId]);
            if ($stmt->fetchColumn() !== false) {
                throw new StockException('stock_method_active_' . $key, 'Nejprve vyřešte otevřené případy této volby.', 409);
            }
        }
        if ($before['tax'] !== $options['tax']) {
            if (!$options['tax']) {
                $stmt = $pdo->prepare('SELECT 1 FROM stock_tax_assessments WHERE supplier_id=? AND cancelled_at IS NULL
                    AND expense_on>=? AND expense_on<? UNION ALL (' . self::ALLOWANCES . ') LIMIT 1');
                $stmt->execute([$supplierId, $startsOn, $taxUntil ?? '9999-12-31', $supplierId]);
                if ($stmt->fetchColumn() !== false) {
                    throw new StockException('stock_method_active_tax', 'Nejprve vyřešte otevřené případy této volby.', 409);
                }
            }
            StockAccountingTaxSettings::save($pdo, $supplierId, $startsOn, $options['tax']);
        }
        $changed = array_filter($options, static fn (bool $value, string $key): bool => $key !== 'tax' && $value !== $before[$key], ARRAY_FILTER_USE_BOTH);
        if ($changed !== []) {
            $columns = array_map(static fn (string $key): string => 'stock_a_' . $key . ' = ?', array_keys($changed));
            $pdo->prepare('UPDATE supplier SET ' . implode(', ', $columns) . ' WHERE id = ?')
                ->execute([...array_map('intval', array_values($changed)), $supplierId]);
        }
    }

    public static function validate(mixed $value): array
    {
        if (!is_array($value) || count($value) !== count(self::KEYS)) {
            throw new StockException('stock_method_invalid_input', 'Zkontrolujte volby účtování skladu.');
        }
        $result = [];
        foreach (self::KEYS as $key) {
            if (!is_bool($value[$key] ?? null)) {
                throw new StockException('stock_method_invalid_input', 'Neplatná volba účtování skladu.');
            }
            $result[$key] = $value[$key];
        }
        return $result;
    }
}
