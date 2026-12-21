<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

/**
 * @phpstan-type Allocation array{quantity_t:int,value_c:int,source_line_id:?int,basis:'opening'|'receipt'|'estimated'}
 * @phpstan-type Part array{layer_id:int,quantity_t:int,value_c:int,source_line_id:?int,basis:'opening'|'receipt'|'estimated'}
 * @phpstan-type Balance array{warehouse_id:int,stock_item_id:int,quantity_t:int,value_c:int}
 * @phpstan-type Row array{id:int,document_id:int,doc_type:'receipt'|'issue'|'transfer',warehouse_id:int,warehouse_to_id:?int,stock_item_id:int,quantity_t:int,value_c:int,original_line_id:?int,return_issue_line_ids:?list<int>,assembly_issue_document_id:?int,book_historical_return?:bool}
 * @phpstan-type EventRow array{document_id:int,doc_type:'receipt'|'issue'|'transfer',warehouse_id:int,warehouse_to_id:?int,stock_item_id:int,quantity_t:int,original_line_id:?int,assembly_issue_document_id:?int}
 */
final class StockFifoAccountingReplay
{
    /** @var array<string, Balance> */
    private array $balances = [];

    /** @var array<string, list<int>> */
    private array $queues = [];

    /** @var array<string,int> */
    private array $heads = [];

    /** @var array<int, array{pool:string,position:int,quantity_t:int,value_c:int,source_line_id:?int,basis:'opening'|'receipt'|'estimated'}> */
    private array $layers = [];

    /** @var array<int,array{row:EventRow,cost:int,opened:list<Part>,issued:list<Part>,returns:list<array{issue_id:int,index:int,quantity_t:int,value_c:int}>}> */
    private array $events = [];

    /** @var array<int,true> */
    private array $reversed = [];

    /** @var array<int,list<int>> */
    private array $issueDocuments = [];

    /** @var array<int,int> */
    private array $assemblyReceipts = [];

    /** @var array<int,array<int,array{quantity_t:int,value_c:int}>> */
    private array $returned = [];

    private array $issueAdjustments = [];

    /** @param list<array{warehouse_id:int,stock_item_id:int,quantity_t:int,value_c:int,source_line_id?:?int,basis?:'opening'|'receipt'|'estimated'}> $opening */
    public function __construct(array $opening, private readonly array $historicalReturnableIssues = [])
    {
        foreach ($opening as $row) {
            $pool = $this->pool($row['warehouse_id'], $row['stock_item_id']);
            if ($row['quantity_t'] < 0 || $row['value_c'] < 0 || ($row['quantity_t'] === 0 && $row['value_c'] !== 0)) {
                throw new StockException('fifo_invalid_opening', 'Počáteční množství a hodnota vrstvy nesouhlasí.', 409, ['pool' => $pool]);
            }
            if ($row['quantity_t'] > 0) {
                $this->openLayer($pool, [
                    'quantity_t' => $row['quantity_t'],
                    'value_c' => $row['value_c'],
                    'source_line_id' => $row['source_line_id'] ?? null,
                    'basis' => $row['basis'] ?? 'opening',
                    'opening_warehouse' => $row['warehouse_id'],
                ]);
            }
        }
    }

    /** @param Row $row Rows in accounting ledger order, including any reversal counterlines. */
    public function apply(array $row): int
    {
        $id = $row['id'];
        $type = $row['doc_type'];
        $warehouse = $row['warehouse_id'];
        $targetWarehouse = $row['warehouse_to_id'];
        $item = $row['stock_item_id'];
        $quantity = $row['quantity_t'];
        if ($id <= 0 || $row['document_id'] <= 0 || $warehouse <= 0 || $item <= 0 || $quantity <= 0
            || $row['value_c'] < 0 || isset($this->events[$id]) || !in_array($type, ['receipt', 'issue', 'transfer'], true)
            || ($type === 'transfer' && ($targetWarehouse === null || $targetWarehouse <= 0))) {
            throw new StockException('fifo_invalid_movement', 'Skladový pohyb pro FIFO má neplatné údaje.', 409, ['line_id' => $id]);
        }

        if ($row['original_line_id'] !== null) {
            return $this->reverse($row, $row['original_line_id']);
        }

        $opened = [];
        $issued = [];
        $returns = [];
        $pool = $this->pool($warehouse, $item);
        if ($type === 'receipt') {
            if ($row['return_issue_line_ids'] === null) {
                $receipt = $this->receiptValue($row);
                $opened[] = $this->openLayer($pool, $receipt);
            } else {
                [$parts, $returns] = $this->returnParts($row);
                foreach ($parts as $part) {
                    if ($part['source_line_id'] === null && ($part['opening_warehouse'] ?? null) === null) {
                        $part['cost_basis_line_id'] ??= $id;
                    }
                    $opened[] = $this->openLayer($pool, $part);
                }
                foreach ($returns as $part) {
                    $this->trackReturn($part, 1);
                }
            }
        } elseif ($warehouse !== $targetWarehouse || $type === 'issue') {
            $issued = $this->issue($pool, $quantity);
            if ($type === 'transfer') {
                $arrival = $this->pool($targetWarehouse, $item);
                foreach ($issued as $part) {
                    unset($part['layer_id']);
                    $opened[] = $this->openLayer($arrival, $part);
                }
            } else {
                $this->issueDocuments[$row['document_id']][] = $id;
            }
        }

        $cost = array_sum(array_column($issued !== [] ? $issued : $opened, 'value_c'));
        $row = self::eventRow($row);
        $this->events[$id] = compact('row', 'cost', 'issued', 'opened', 'returns');
        return $cost;
    }

    public function activeLayers(): array
    {
        $active = [];
        foreach ($this->layers as $id => $layer) {
            if ($layer['quantity_t'] > 0) {
                $active[$id] = $layer + $this->balances[$layer['pool']];
            }
        }
        return $active;
    }

    public function movementPieces(int $lineId): array
    {
        return $this->events[$lineId];
    }

    public function issuedPiece(int $lineId, int $index): ?array
    {
        return $this->events[$lineId]['issued'][$index] ?? null;
    }

    public function adjustIssueValue(int $lineId, int $amount, int $basisLine, int $basisWarehouse): void
    {
        $issue = $this->events[$lineId] ?? null;
        if ($issue === null && !isset($this->historicalReturnableIssues[$lineId])) {
            return;
        }
        $parts = $issue['issued'] ?? [$this->historicalReturnableIssues[$lineId]];
        $quantities = [];
        foreach ($parts as $index => $part) {
            if ($issue !== null && !self::matchesBasis($part, $basisLine, $basisWarehouse)) {
                continue;
            }
            $available = $part['quantity_t'] - ($this->returned[$lineId][$index]['quantity_t'] ?? 0);
            if ($available > 0) {
                $quantities[$index] = $available;
            }
        }
        $quantity = array_sum($quantities);
        foreach ($quantities as $index => $part) {
            $delta = StockValuation::proportionalValue($amount, $part, $quantity);
            $this->issueAdjustments[$lineId][$index] = ($this->issueAdjustments[$lineId][$index] ?? 0) + $delta;
            $amount -= $delta;
            $quantity -= $part;
        }
    }


    public function adjustValue(int $warehouse, int $item, int $sourceLineId, int $amount, bool $openingSource, int $openingWarehouse = 0): void
    {
        $pool = $this->pool($warehouse, $item);
        $layers = [];
        foreach ($this->queues[$pool] as $id) {
            $layer = $this->layers[$id];
            $openingLayer = $openingSource && ($openingWarehouse === 0
                ? $layer['source_line_id'] === null && $layer['basis'] === 'opening'
                : self::matchesBasis($layer, 0, $openingWarehouse));
            if ($layer['quantity_t'] > 0 && (self::costBasisLine($layer) === $sourceLineId || $openingLayer)) {
                $layers[$id] = $layer['quantity_t'];
            }
        }
        $quantity = array_sum($layers);
        if ($quantity === 0) {
            throw new StockException('stock_dated_cost_balance_changed', 'Původní zásoba pro zaúčtovanou úpravu ocenění už není na skladu.', 409);
        }
        foreach ($layers as $id => $part) {
            $delta = StockValuation::proportionalValue($amount, $part, $quantity);
            if ($this->layers[$id]['value_c'] + $delta < 0) {
                throw new StockException('stock_negative_value', 'Úprava ocenění by vytvořila zápornou hodnotu vrstvy zásob.', 409);
            }
            $this->changeLayer($id, 0, $delta);
            $quantity -= $part;
            $amount -= $delta;
        }
    }

    private static function matchesBasis(array $part, int $lineId, int $warehouseId): bool
    {
        return ($lineId === 0 && $warehouseId === 0)
            || (self::costBasisLine($part) === $lineId
                && ($warehouseId === 0 || (int) ($part['opening_warehouse'] ?? 0) === $warehouseId));
    }

    public static function costBasisLine(array $part): int
    {
        return (int) ($part['cost_basis_line_id'] ?? $part['source_line_id'] ?? 0);
    }

    /** @return array<string,Balance> Keys are warehouseId:stockItemId. */
    public function balances(): array
    {
        return $this->balances;
    }

    /** @return list<Allocation> */
    public function allocations(int $lineId): array
    {
        $event = $this->events[$lineId] ?? null;
        if ($event === null) {
            return [];
        }
        if ($event['row']['original_line_id'] !== null) {
            $event = $this->events[$event['row']['original_line_id']];
        }
        return array_map(self::allocation(...), $event['issued'] !== [] ? $event['issued'] : $event['opened']);
    }

    public function usedEstimate(int $lineId): bool
    {
        return in_array('estimated', array_column($this->allocations($lineId), 'basis'), true);
    }

    /** @param Row $row @return Allocation */
    private function receiptValue(array $row): array
    {
        $value = $row['value_c'];
        $basis = 'receipt';
        $assembly = $row['assembly_issue_document_id'];
        if ($assembly !== null) {
            $issues = $this->issueDocuments[$assembly] ?? [];
            if ($issues === [] || isset($this->assemblyReceipts[$assembly])) {
                throw new StockException('fifo_assembly_cost_missing', 'Výdej komponent pro tento příjem kompletace chybí nebo je už použitý.', 409, [
                    'issue_document_id' => $assembly,
                ]);
            }
            $value = 0;
            foreach ($issues as $issue) {
                if (isset($this->reversed[$issue])) {
                    throw new StockException('fifo_assembly_cost_missing', 'Výdej komponent této kompletace byl stornován.', 409, ['line_id' => $issue]);
                }
                $value += $this->events[$issue]['cost'];
                if ($this->usedEstimate($issue)) {
                    $basis = 'estimated';
                } elseif ($basis !== 'estimated' && in_array('opening', array_column($this->allocations($issue), 'basis'), true)) {
                    $basis = 'opening';
                }
            }
            $this->assemblyReceipts[$assembly] = $row['id'];
        }
        return ['quantity_t' => $row['quantity_t'], 'value_c' => $value, 'source_line_id' => $row['id'], 'basis' => $basis];
    }

    /** @param Row $row @return array{list<Allocation>,list<array{issue_id:int,index:int,quantity_t:int,value_c:int}>} */
    private function returnParts(array $row): array
    {
        $remaining = $row['quantity_t'];
        $parts = [];
        $returns = [];
        $preserveEstimate = [];
        foreach (array_unique($row['return_issue_line_ids'] ?? []) as $issueId) {
            $issue = $this->events[$issueId] ?? null;
            $prior = $this->historicalReturnableIssues[$issueId] ?? null;
            if ($prior !== null && $prior['item'] === $row['stock_item_id']) {
                $issued = [[
                    'quantity_t' => $prior['quantity_t'], 'value_c' => $prior['value_c'], 'source_line_id' => null, 'basis' => 'opening',
                ]];
                if (empty($row['book_historical_return'])) {
                    $preserveEstimate[$issueId] = $issued;
                    continue;
                }
            } elseif ($issue === null || isset($this->reversed[$issueId]) || $issue['row']['doc_type'] !== 'issue'
                || $issue['row']['original_line_id'] !== null || $issue['row']['stock_item_id'] !== $row['stock_item_id']) {
                continue;
            } else {
                $issued = $issue['issued'];
            }
            $remaining = $this->consumeReturnedParts($issueId, $issued, $remaining, $parts, $returns);
            if ($remaining === 0) {
                return [$parts, $returns];
            }
        }

        $unallocated = $remaining;
        $ignored = [];
        foreach ($preserveEstimate as $issueId => $issued) {
            $unallocated = $this->consumeReturnedParts($issueId, $issued, $unallocated, $ignored, $returns);
            if ($unallocated === 0) {
                break;
            }
        }
        $parts[] = ['quantity_t' => $remaining, 'value_c' => self::slice($row['value_c'], $remaining, $row['quantity_t']),
            'source_line_id' => null, 'basis' => 'estimated'];
        return [$parts, $returns];
    }

    private function consumeReturnedParts(int $issueId, array $issued, int $remaining, array &$parts, array &$returns): int
    {
        foreach ($issued as $index => $part) {
            $used = $this->returned[$issueId][$index] ?? ['quantity_t' => 0, 'value_c' => 0];
            $available = $part['quantity_t'] - $used['quantity_t'];
            if ($available === 0) {
                continue;
            }
            $quantity = min($remaining, $available);
            $availableValue = $part['value_c'] + ($this->issueAdjustments[$issueId][$index] ?? 0) - $used['value_c'];
            if ($availableValue < 0) {
                throw new StockException('stock_negative_value', 'Úprava ocenění by vytvořila zápornou hodnotu vratky.', 409);
            }
            $value = self::slice($availableValue, $quantity, $available);
            $parts[] = ['quantity_t' => $quantity, 'value_c' => $value,
                'source_line_id' => $part['source_line_id'], 'basis' => $part['basis'],
                'cost_basis_line_id' => $part['cost_basis_line_id'] ?? null,
                'opening_warehouse' => $part['opening_warehouse'] ?? null];
            $returns[] = ['issue_id' => $issueId, 'index' => $index, 'quantity_t' => $quantity, 'value_c' => $value];
            $remaining -= $quantity;
            if ($remaining === 0) {
                break;
            }
        }
        return $remaining;
    }

    /** @param array{issue_id:int,index:int,quantity_t:int,value_c:int} $part */
    private function trackReturn(array $part, int $sign): void
    {
        $issue = $part['issue_id'];
        $index = $part['index'];
        $previous = $this->returned[$issue][$index] ?? ['quantity_t' => 0, 'value_c' => 0];
        $quantity = $previous['quantity_t'] + $sign * $part['quantity_t'];
        $value = $previous['value_c'] + $sign * $part['value_c'];
        if ($quantity > 0) {
            $this->returned[$issue][$index] = ['quantity_t' => $quantity, 'value_c' => $value];
            return;
        }
        unset($this->returned[$issue][$index]);
        if ($this->returned[$issue] === []) {
            unset($this->returned[$issue]);
        }
    }

    /** @param Row $row */
    private function reverse(array $row, int $originalId): int
    {
        $original = $this->events[$originalId] ?? null;
        if ($original === null || isset($this->reversed[$originalId]) || !$this->corresponds($row, $original['row'])) {
            throw new StockException('fifo_reversal_source_missing', 'Protidoklad nemá odpovídající nestornovaný FIFO pohyb.', 409, [
                'original_line_id' => $originalId,
            ]);
        }
        if (isset($this->returned[$originalId])) {
            throw new StockException('fifo_reversal_has_return', 'Výdej má navazující přijatou vratku. Nejdřív opravte vratku.', 409, [
                'original_line_id' => $originalId,
            ]);
        }
        if ($original['row']['doc_type'] === 'issue' && isset($this->assemblyReceipts[$original['row']['document_id']])) {
            throw new StockException('fifo_reversal_has_assembly', 'Nejdřív stornujte příjem kompletace.', 409, ['original_line_id' => $originalId]);
        }
        foreach ($original['opened'] as $part) {
            $layer = $this->layers[$part['layer_id']];
            if ($layer['quantity_t'] !== $part['quantity_t'] || $layer['value_c'] !== $part['value_c']) {
                throw new StockException('fifo_reversal_layer_consumed', 'Z vrstvy už bylo vydáno. Nejdřív opravte navazující pohyby.', 409, [
                    'original_line_id' => $originalId,
                ]);
            }
        }

        foreach ($original['opened'] as $part) {
            $this->changeLayer($part['layer_id'], -$part['quantity_t'], -$part['value_c']);
        }
        foreach ($original['issued'] as $part) {
            $this->changeLayer($part['layer_id'], $part['quantity_t'], $part['value_c']);
        }
        foreach ($original['returns'] as $part) {
            $this->trackReturn($part, -1);
        }
        $assembly = $original['row']['assembly_issue_document_id'];
        if ($assembly !== null) {
            unset($this->assemblyReceipts[$assembly]);
        }

        $this->reversed[$originalId] = true;
        $this->events[$row['id']] = ['row' => self::eventRow($row), 'opened' => [], 'issued' => [], 'returns' => [],
            'cost' => $original['cost']];
        return $original['cost'];
    }

    /** @param Row $row @param EventRow $original */
    private function corresponds(array $row, array $original): bool
    {
        if ($original['original_line_id'] !== null || $row['stock_item_id'] !== $original['stock_item_id']
            || $row['quantity_t'] !== $original['quantity_t']) {
            return false;
        }
        if ($original['doc_type'] === 'transfer') {
            return $row['doc_type'] === 'transfer' && $row['warehouse_id'] === $original['warehouse_to_id']
                && $row['warehouse_to_id'] === $original['warehouse_id'];
        }
        return $row['warehouse_id'] === $original['warehouse_id']
            && $row['doc_type'] === ($original['doc_type'] === 'receipt' ? 'issue' : 'receipt');
    }

    /** @param Row $row @return EventRow */
    private static function eventRow(array $row): array
    {
        return [
            'document_id' => $row['document_id'],
            'doc_type' => $row['doc_type'],
            'warehouse_id' => $row['warehouse_id'],
            'warehouse_to_id' => $row['warehouse_to_id'],
            'stock_item_id' => $row['stock_item_id'],
            'quantity_t' => $row['quantity_t'],
            'original_line_id' => $row['original_line_id'],
            'assembly_issue_document_id' => $row['assembly_issue_document_id'],
        ];
    }

    private function pool(int $warehouse, int $item): string
    {
        $pool = "$warehouse:$item";
        $this->balances[$pool] ??= ['warehouse_id' => $warehouse, 'stock_item_id' => $item, 'quantity_t' => 0, 'value_c' => 0];
        $this->queues[$pool] ??= [];
        $this->heads[$pool] ??= 0;
        return $pool;
    }

    /** @param Allocation $part @return Part */
    private function openLayer(string $pool, array $part): array
    {
        $id = count($this->layers) + 1;
        $position = count($this->queues[$pool]);
        $this->queues[$pool][] = $id;
        $this->layers[$id] = ['pool' => $pool, 'position' => $position, 'quantity_t' => 0, 'value_c' => 0] + $part;
        $this->changeLayer($id, $part['quantity_t'], $part['value_c']);
        return ['layer_id' => $id] + $part;
    }

    /** @return list<Part> */
    private function issue(string $pool, int $needed): array
    {
        $balance = $this->balances[$pool];
        if ($needed > $balance['quantity_t']) {
            throw new StockException('fifo_layer_shortage', 'Skladový pohyb by vytvořil záporný stav FIFO.', 409, [
                'warehouse_id' => $balance['warehouse_id'], 'stock_item_id' => $balance['stock_item_id'],
                'requested' => StockValuation::tToDecimal($needed), 'available' => StockValuation::tToDecimal($balance['quantity_t']),
            ]);
        }
        $result = [];
        $position = $this->heads[$pool];
        while ($needed > 0) {
            $id = $this->queues[$pool][$position];
            $layer = $this->layers[$id];
            if ($layer['quantity_t'] === 0) {
                ++$position;
                continue;
            }
            $quantity = min($needed, $layer['quantity_t']);
            $value = self::slice($layer['value_c'], $quantity, $layer['quantity_t']);
            $this->changeLayer($id, -$quantity, -$value);
            $result[] = ['layer_id' => $id, 'quantity_t' => $quantity, 'value_c' => $value,
                'source_line_id' => $layer['source_line_id'], 'basis' => $layer['basis'],
                'cost_basis_line_id' => $layer['cost_basis_line_id'] ?? null,
                'opening_warehouse' => $layer['opening_warehouse'] ?? null];
            if ($quantity === $layer['quantity_t']) {
                ++$position;
            }
            $needed -= $quantity;
        }
        $this->heads[$pool] = $position;
        return $result;
    }

    private function changeLayer(int $id, int $quantityDelta, int $valueDelta): void
    {
        $layer = &$this->layers[$id];
        $pool = $layer['pool'];
        if ($layer['quantity_t'] === 0 && $quantityDelta > 0) {
            $this->heads[$pool] = min($this->heads[$pool], $layer['position']);
        }
        $layer['quantity_t'] += $quantityDelta;
        $layer['value_c'] += $valueDelta;
        $this->balances[$pool]['quantity_t'] += $quantityDelta;
        $this->balances[$pool]['value_c'] += $valueDelta;
    }

    /** @param Part $part @return Allocation */
    private static function allocation(array $part): array
    {
        unset($part['layer_id'], $part['opening_warehouse'], $part['cost_basis_line_id']);
        return $part;
    }

    private static function slice(int $value, int $part, int $whole): int
    {
        if ($part === $whole) {
            return $value;
        }
        $doubledValue = bcmul((string) $value, '2', 0);
        $numerator = bcadd(bcmul($doubledValue, (string) $part, 0), (string) $whole, 0);
        return (int) bcdiv($numerator, bcmul((string) $whole, '2', 0), 0);
    }
}
