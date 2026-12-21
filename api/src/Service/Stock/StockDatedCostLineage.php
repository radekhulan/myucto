<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

final class StockDatedCostLineage
{
    private array $pools = [];
    private array $issues = [];
    private array $assembly = [];
    private array $assembled = [];
    private array $targets = [];
    private array $items = [];

    public function __construct(array $opening, private readonly array $sources)
    {
        foreach ($opening as $row) {
            $this->pools[self::pool($row)] = ['quantity' => $row['quantity_t'], 'shares' => [], 'target' => []];
        }
    }

    public function switchToFifo(array $layers): void
    {
        $pools = [];
        foreach ($layers as $id => $layer) {
            $pool = $this->pools[self::pool($layer)];
            if ($pool['quantity'] !== $layer['quantity_t']) {
                throw new StockException('stock_dated_cost_lineage', 'Původ zásoby při přechodu na FIFO nelze doložit.', 409);
            }
            $pools[$id] = $pool;
            $pools[$id]['target']['basis_warehouse_id'] = $layer['warehouse_id'];
        }
        $this->pools = $pools;
    }

    public function apply(array $row, ?array $returnSources, ?array $fifo = null): void
    {
        $id = (int) $row['id'];
        $documentId = (int) $row['document_id'];
        $item = (int) $row['stock_item_id'];
        $quantity = StockValuation::qtyToT($row['qty']);
        $pool = self::pool($row);
        $target = [
            'stock_item_id' => $item,
            'item_type' => $row['item_type'],
            'warehouse_id' => (int) $row['warehouse_id'],
            'target_document_id' => $documentId,
            'target_line_id' => $id,
            'purpose' => $row['line_purpose'] ?? $row['accounting_purpose'],
            'basis_line_id' => 0,
            'basis_warehouse_id' => 0,
            'posting_plan' => $row['accounting_posting_plan'],
        ];
        if ($row['doc_type'] === 'receipt') {
            $shares = isset($this->sources[$id]) ? ["$id:$id:stock" => (string) $quantity] : [];
            if ($row['assembly_issue'] !== null) {
                $issue = (int) $row['assembly_issue'];
                if (isset($this->assembled[$issue])) {
                    throw new StockException('stock_dated_cost_lineage', 'Výdej do kompletace má více možných příjmů.', 409,
                        ['target_document_id' => $documentId]);
                }
                $components = $this->assembly[$issue] ?? [];
                self::add($shares, self::move($components, $id, 'assembly'));
                unset($this->assembly[$issue]);
                if ($components !== []) {
                    $this->assembled[$issue] = true;
                }
            }
            if ($fifo === null) {
                if ($returnSources !== null) {
                    self::add($shares, self::move($this->takeAverageReturns($returnSources, $item, $quantity), $id));
                }
                $this->receive($pool, $quantity, $shares, $target);
                return;
            }
            foreach ($fifo['opened'] as $index => $part) {
                $returned = $fifo['returns'][$index] ?? null;
                $portion = $returned === null ? $shares
                    : self::move($this->takeIssue($returned['issue_id'], $returned['index'], $returned['quantity_t']), $id);
                $this->receive($part['layer_id'], $part['quantity_t'], $portion, self::basis($target, $part));
            }
            return;
        }

        $parts = $fifo['issued'] ?? [['layer_id' => $pool, 'quantity_t' => $quantity]];
        foreach ($parts as $index => $part) {
            $share = $this->take($part['layer_id'], $part['quantity_t']);
            if ($row['doc_type'] === 'transfer') {
                $destination = $target;
                $destination['warehouse_id'] = (int) $row['warehouse_to_id'];
                $arrival = $fifo['opened'][$index] ?? null;
                $this->receive($arrival['layer_id'] ?? self::pool($destination), $part['quantity_t'], self::move($share, $id),
                    $arrival === null ? $destination : self::basis($destination, $arrival));
            } elseif ($row['has_assembly_receipt'] || $target['purpose'] === 'assembly_issue') {
                $this->assembly[$documentId] ??= [];
                self::add($this->assembly[$documentId], $share);
            } elseif ($share !== [] || $row['has_return_source']) {
                $this->issues[$id][$index] = [
                    'quantity' => $part['quantity_t'], 'shares' => $share, 'target' => self::basis($target, $part),
                ];
            }
        }
    }

    public function parts(): array
    {
        foreach ($this->assembly as $document => $shares) {
            if ($shares !== []) {
                throw new StockException('stock_dated_cost_lineage', 'K výdeji do kompletace chybí doložený skladový příjem.', 409,
                    ['target_document_id' => $document]);
            }
        }
        $parts = [];
        foreach ($this->pools as $pool) {
            foreach ($pool['shares'] as $key => $quantity) {
                [$source, $trace, $kind] = explode(':', $key);
                $anchor = $this->targets[$trace];
                $target = array_replace($anchor, array_intersect_key($pool['target'], array_flip([
                    'warehouse_id', 'basis_line_id', 'basis_warehouse_id',
                ])));
                if (isset($pool['target']['basis_line_id']) && $pool['target']['basis_line_id'] > 0) {
                    $target['target_document_id'] = $pool['target']['target_document_id'];
                    $target['target_line_id'] = $pool['target']['target_line_id'];
                }
                $target['kind'] = $kind;
                $target['purpose'] = $kind === 'assembly' ? 'assembly_receipt' : 'receipt';
                $parts[$source][] = $target + ['quantity_t' => $quantity];
            }
        }
        foreach ($this->issues as $issued) {
            foreach ($issued as $part) {
                foreach ($part['shares'] as $key => $quantity) {
                    [$source] = explode(':', $key);
                    $parts[$source][] = $part['target'] + ['kind' => 'expense', 'quantity_t' => $quantity];
                }
            }
        }
        return $parts;
    }

    public function affectedItems(): array
    {
        return array_keys($this->items);
    }

    private function takeAverageReturns(array $sources, int $item, int $quantity): array
    {
        $shares = [];
        foreach (array_unique($sources) as $source) {
            $part = $this->issues[$source][0] ?? null;
            if ($part === null || $part['quantity'] <= 0 || $part['target']['stock_item_id'] !== $item) {
                continue;
            }
            $take = min($quantity, $part['quantity']);
            self::add($shares, $this->takeIssue($source, 0, $take));
            $quantity -= $take;
            if ($quantity === 0) {
                break;
            }
        }
        return $shares;
    }

    private function takeIssue(int $line, int $index, int $quantity): array
    {
        if (!isset($this->issues[$line][$index])) {
            return [];
        }
        return self::slice($this->issues[$line][$index], $quantity);
    }

    private function receive(int|string $pool, int $quantity, array $shares, array $target): void
    {
        $this->pools[$pool] ??= ['quantity' => 0, 'shares' => [], 'target' => $target];
        $this->pools[$pool]['quantity'] += $quantity;
        $this->pools[$pool]['target'] = $target;
        self::add($this->pools[$pool]['shares'], $shares);
        if ($shares !== []) {
            $this->items[$target['stock_item_id']] = true;
            $this->targets[$target['target_line_id']] = $target;
        }
    }

    private function take(int|string $pool, int $quantity): array
    {
        return self::slice($this->pools[$pool], $quantity);
    }

    private static function slice(array &$pool, int $quantity): array
    {
        if (($pool['quantity'] ?? 0) < $quantity) {
            throw new StockException('stock_dated_cost_lineage', 'Historické množství neodpovídá pohybu při rozdělení ceny.', 409);
        }
        $total = $pool['quantity'];
        $pool['quantity'] -= $quantity;
        if ($quantity === $total) {
            $shares = $pool['shares'];
            $pool['shares'] = [];
            return $shares;
        }
        $parts = [];
        foreach ($pool['shares'] as $key => $share) {
            $part = bcdiv(bcmul($share, (string) $quantity, 9), (string) $total, 9);
            if (bccomp($part, '0', 9) > 0) {
                $parts[$key] = $part;
                $pool['shares'][$key] = bcsub($share, $part, 9);
            }
        }
        return $parts;
    }

    private static function basis(array $target, array $part): array
    {
        $target['basis_line_id'] = StockFifoAccountingReplay::costBasisLine($part);
        $target['basis_warehouse_id'] = (int) ($part['opening_warehouse'] ?? 0);
        return $target;
    }

    private static function pool(array $row): string
    {
        return $row['warehouse_id'] . ':' . $row['stock_item_id'];
    }

    private static function add(array &$target, array $shares): void
    {
        foreach ($shares as $key => $share) {
            $target[$key] = bcadd($target[$key] ?? '0', $share, 9);
        }
    }

    private static function move(array $shares, int $lineId, ?string $newKind = null): array
    {
        $moved = [];
        foreach ($shares as $key => $share) {
            [$source, , $kind] = explode(':', $key);
            self::add($moved, ["$source:$lineId:" . ($newKind ?? $kind) => $share]);
        }
        return $moved;
    }
}
