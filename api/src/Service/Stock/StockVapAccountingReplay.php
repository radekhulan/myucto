<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

final class StockVapAccountingReplay
{
    private array $balances = [];
    private array $issues = [];
    private array $assemblyValues = [];

    private array $lastReturns = [];

    public function __construct(array $opening)
    {
        foreach ($opening as $row) {
            $this->balances[$row['warehouse_id'] . ':' . $row['stock_item_id']] = [
                'quantity_t' => $row['quantity_t'], 'value_c' => $row['value_c'],
            ];
        }
    }

    public function apply(array $row, ?array $returnSources, bool $fixed): int
    {
        $this->lastReturns = [];
        $pool = $row['warehouse_id'] . ':' . $row['stock_item_id'];
        $qty = StockValuation::qtyToT($row['qty']);
        $value = StockValuation::valueToC($row['value_total']);
        $balance = $this->balances[$pool] ?? ['quantity_t' => 0, 'value_c' => 0];
        $lineId = (int) $row['id'];
        $item = (int) $row['stock_item_id'];
        $documentId = (int) $row['document_id'];

        if ($row['doc_type'] === 'receipt') {
            if ($returnSources !== null) {
                $sourceValue = $this->consumeReturns($lineId, $item, $qty, $returnSources, $fixed);
                if (!$fixed) {
                    $value = $sourceValue;
                }
            } elseif (!$fixed && $row['assembly_issue'] !== null) {
                $value = $this->assemblyValues[(int) $row['assembly_issue']] ?? throw new StockException(
                    'stock_assembly_source_missing', 'Ocenění výdeje pro tento příjem kompletace nebylo nalezeno.', 409,
                    ['line_id' => $lineId],
                );
            }
            $this->receive($pool, $qty, $value);
            return $value;
        }

        if ($balance['quantity_t'] < $qty) {
            throw new StockException('insufficient_stock', 'Přepočet by vytvořil záporný historický stav zásob.', 409, ['line_id' => $lineId]);
        }
        if (!$fixed) {
            $value = StockValuation::issue($balance['quantity_t'], $balance['value_c'], $qty)['lineValueC'];
        }
        $this->balances[$pool] = ['quantity_t' => $balance['quantity_t'] - $qty, 'value_c' => $balance['value_c'] - $value];
        if ($row['doc_type'] === 'transfer') {
            $target = $row['warehouse_to_id'] . ':' . $item;
            $this->receive($target, $qty, $value);
        } else {
            if ($row['has_return_source']) {
                $this->issues[$lineId] = ['item' => $item, 'quantity_t' => $qty, 'value_c' => $value];
            }
            if ($row['has_assembly_receipt']) {
                $this->assemblyValues[$documentId] = ($this->assemblyValues[$documentId] ?? 0) + $value;
            }
        }
        return $value;
    }

    public function adjustIssueValue(int $line, int $amount): void
    {
        if (isset($this->issues[$line]) && $this->issues[$line]['quantity_t'] > 0) {
            if ($this->issues[$line]['value_c'] + $amount < 0) {
                throw new StockException('stock_negative_value', 'Úprava ocenění by vytvořila zápornou hodnotu vratky.', 409);
            }
            $this->issues[$line]['value_c'] += $amount;
        }
    }

    public function lastReturns(): array
    {
        return $this->lastReturns;
    }

    public function adjustValue(int $warehouse, int $item, int $amount): void
    {
        $pool = $warehouse . ':' . $item;
        $balance = $this->balances[$pool] ?? ['quantity_t' => 0, 'value_c' => 0];
        if ($balance['quantity_t'] <= 0 || $balance['value_c'] + $amount < 0) {
            throw new StockException('stock_negative_value', 'Úprava ocenění vyžaduje kladné množství a nezápornou hodnotu zásob.', 409);
        }
        $this->balances[$pool]['value_c'] += $amount;
    }

    public function balances(): array
    {
        return $this->balances;
    }

    public function returnableIssues(): array
    {
        return $this->issues;
    }

    private function receive(string $pool, int $qty, int $value): void
    {
        $previous = $this->balances[$pool] ?? ['quantity_t' => 0, 'value_c' => 0];
        $this->balances[$pool] = ['quantity_t' => $previous['quantity_t'] + $qty, 'value_c' => $previous['value_c'] + $value];
    }

    private function consumeReturns(int $lineId, int $item, int $quantity, array $sources, bool $fixed): int
    {
        $value = 0;
        foreach (array_unique($sources) as $source) {
            $balance = $this->issues[$source] ?? null;
            if ($balance === null || $balance['item'] !== $item || $balance['quantity_t'] === 0) {
                continue;
            }
            $take = min($quantity, $balance['quantity_t']);
            $part = StockValuation::issue($balance['quantity_t'], $balance['value_c'], $take);
            $this->issues[$source] = ['item' => $item, 'quantity_t' => $part['qtyT'], 'value_c' => $part['valueC']];
            $quantity -= $take;
            $value += $part['lineValueC'];
            $this->lastReturns[$source] = ['quantity_t' => $take, 'value_c' => $part['lineValueC']];
            if ($quantity === 0) {
                return $value;
            }
        }
        if ($fixed) {
            return $value;
        }
        throw new StockException('stock_return_source_missing', 'Vratka převyšuje zbývající množství původního výdeje nebo výdej chybí.', 409,
            ['line_id' => $lineId]);
    }
}
