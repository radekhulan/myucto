<?php

declare(strict_types=1);

namespace MyInvoice\Service\Procurement;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionDefaults;
use PDO;

final class ProcurementMatchDimensions
{
    private const ORIGIN = 'procurement_allocation';

    public function __construct(
        private readonly Connection $db,
        private readonly DimensionAssignmentRepository $assignments,
        private readonly DimensionRepository $dimensions,
        private readonly DimensionDefaults $defaults,
    ) {}

    public function projection(int $supplierId, array $items, array $sources, array $allocations, bool $lock): array
    {
        $idsByLine = [];
        $ids = [];
        foreach ($sources as $lineId => $source) {
            $lineIds = array_values(json_decode((string) $source['dimension_ids'], true) ?: []);
            $idsByLine[$lineId] = $lineIds;
            array_push($ids, ...$lineIds);
        }
        $types = $this->dimensionTypes($supplierId, array_values(array_unique($ids)), $lock);
        $totals = $byItem = $invalid = [];
        foreach ($allocations as $part) {
            $itemId = (int) $part['purchase_invoice_item_id'];
            if (!isset($items[$itemId], $sources[$part['line_id']])) continue;
            $amount = ProcurementMatching::units($part['net_amount'], 2);
            $totals[$itemId] = ($totals[$itemId] ?? 0) + $amount;
            $seen = [];
            foreach ($idsByLine[$part['line_id']] as $id) {
                $type = $types[$id] ?? null;
                if ($type === null || isset($seen[$type])) {
                    $invalid[$itemId] = true;
                    continue;
                }
                $seen[$type] = true;
                $byItem[$itemId][$type][$id] = ($byItem[$itemId][$type][$id] ?? 0) + $amount;
            }
        }
        $out = [];
        foreach ($totals as $itemId => $allocated) {
            $amount = ProcurementMatching::units($items[$itemId]['total_without_vat'], 2);
            if ($amount <= 0 || $allocated !== $amount) continue;
            $expected = ['header' => [], 'splits' => []];
            foreach ($byItem[$itemId] ?? [] as $type => $values) {
                if (array_sum($values) !== $amount) {
                    $invalid[$itemId] = true;
                    continue;
                }
                ksort($values, SORT_NUMERIC);
                if (count($values) === 1) {
                    $expected['header'][$type] = (int) array_key_first($values);
                    continue;
                }
                $covered = 0;
                $share = 0;
                foreach ($values as $id => $part) {
                    $covered += $part;
                    $next = (int) bcround(bcdiv(bcmul((string) $covered, '10000000000', 0), (string) $amount, 12), 0);
                    if ($next === $share) {
                        $invalid[$itemId] = true;
                        continue;
                    }
                    $expected['splits'][$type][$id] = ($next - $share) / 10000000000;
                    $share = $next;
                }
            }
            ksort($expected['header'], SORT_NUMERIC);
            ksort($expected['splits'], SORT_NUMERIC);
            $out[$itemId] = $expected;
        }
        return ['expected' => $out, 'invalid' => $invalid];
    }

    public function mismatches(int $supplierId, array $invoice, array $items, array $expected, bool $lock): array
    {
        if ($expected === []) return [];
        $invoiceId = (int) $invoice['id'];
        $own = $this->assignments->documentDimensions($supplierId, 'purchase_invoice', $invoiceId, $lock);
        $splits = $this->assignments->documentSplits($supplierId, 'purchase_invoice', $invoiceId, $lock);
        $party = $this->defaults->resolve($supplierId, (int) $invoice['vendor_id'], $invoice['project_id'] === null ? null : (int) $invoice['project_id']);
        $products = $this->defaults->forProducts($supplierId, array_map('intval', array_column($items, 'stock_item_id')));
        $errors = [];
        foreach ($expected as $itemId => $target) {
            $position = $items[$itemId]['position'];
            $product = $products[(int) $items[$itemId]['stock_item_id']]['header'] ?? [];
            $actual = DimensionDefaults::layer([
                ['header' => $own['items'][$position] ?? [], 'splits' => $splits[$position] ?? []],
                ['header' => $product, 'splits' => []],
                ['header' => $own['header'], 'splits' => $splits[0] ?? []],
                ['header' => $party['header'], 'splits' => []],
            ]);
            if ($actual['header'] !== $target['header'] || self::shares($actual['splits']) !== self::shares($target['splits'])) {
                $errors[$itemId] = true;
            }
        }
        return $errors;
    }

    public function apply(int $supplierId, int $invoiceId, array $items, array $expected): void
    {
        $type = 'purchase_invoice';
        $own = $this->assignments->documentDimensions($supplierId, $type, $invoiceId, true);
        $splits = $this->assignments->documentSplits($supplierId, $type, $invoiceId, true);
        $origins = $this->assignments->documentOrigins($supplierId, $type, $invoiceId, true);
        $splitOrigins = $this->assignments->documentSplitOrigins($supplierId, $type, $invoiceId, true);
        foreach ($origins['items'] as $position => $types) {
            foreach ($types as $typeId => $origin) {
                if (($origin['ref'] ?? null) === self::ORIGIN) unset($own['items'][$position][$typeId]);
            }
        }
        foreach ($splitOrigins as $position => $types) {
            if ($position === 0) continue;
            foreach ($types as $typeId => $values) {
                foreach ($values as $valueId => $origin) {
                    if (($origin['ref'] ?? null) === self::ORIGIN) unset($splits[$position][$typeId][$valueId]);
                }
            }
            $splits[$position] = array_filter($splits[$position] ?? []);
        }
        $origin = ['origin' => 'module', 'ref' => self::ORIGIN];
        foreach ($expected as $itemId => $target) {
            $position = $items[$itemId]['position'];
            foreach ($target['header'] as $typeId => $valueId) {
                $own['items'][$position][$typeId] = $valueId;
                unset($splits[$position][$typeId]);
                $origins['items'][$position][$typeId] = $origin;
            }
            foreach ($target['splits'] as $typeId => $shares) {
                $splits[$position][$typeId] = $shares;
                unset($own['items'][$position][$typeId]);
                $splitOrigins[$position][$typeId] = array_fill_keys(array_keys($shares), $origin);
            }
        }
        $this->assignments->replaceDocumentDimensions($supplierId, $type, $invoiceId, $own['header'], $own['items'], $origins['header'], $origins['items']);
        $this->assignments->replaceDocumentSplits($supplierId, $type, $invoiceId, array_filter($splits), $splitOrigins);
    }

    private function dimensionTypes(int $supplierId, array $ids, bool $lock): array
    {
        if ($ids === []) return [];
        [$visible, $parameters] = $this->dimensions->visibleSql($supplierId, 't');
        [$visibleValue, $valueParameters] = $this->dimensions->visibleSql($supplierId, 'v');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT v.id, v.type_id FROM dimension_values v JOIN dimension_types t ON t.id = v.type_id
              WHERE $visible AND $visibleValue AND v.id IN ($marks) AND v.is_active = 1 AND t.is_active = 1"
              . ($lock ? ' FOR UPDATE' : ''),
        );
        $stmt->execute([...$parameters, ...$valueParameters, ...$ids]);
        return array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'type_id', 'id'));
    }

    private static function shares(array $splits): array
    {
        foreach ($splits as &$values) {
            $values = array_map(DimensionAssignmentRepository::share(...), $values);
            ksort($values, SORT_NUMERIC);
        }
        ksort($splits, SORT_NUMERIC);
        return $splits;
    }
}
