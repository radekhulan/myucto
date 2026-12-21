<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

final class StockAverageReceiptShare
{
    private array $pools = [];
    private array $issues = [];

    public function __construct(array $opening, private readonly array $sources)
    {
        foreach ($opening as $row) {
            $this->pools[$row['warehouse_id'] . ':' . $row['stock_item_id']] = [
                'quantity' => $row['quantity_t'],
                'shares' => [],
            ];
        }
    }

    public function apply(array $row, ?array $returnSources): void
    {
        $id = (int) $row['id'];
        $quantity = StockValuation::qtyToT($row['qty']);
        $item = (int) $row['stock_item_id'];
        $warehouse = (int) $row['warehouse_id'];
        $key = "$warehouse:$item";
        if ($row['doc_type'] === 'receipt') {
            $shares = isset($this->sources[$id]) ? [$id => (string) $quantity] : [];
            if ($returnSources !== null) {
                $remaining = $quantity;
                foreach (array_unique($returnSources) as $source) {
                    if ($remaining === 0) {
                        break;
                    }
                    $issue = $this->issues[$source] ?? null;
                    if ($issue === null || $issue['quantity'] <= 0 || $issue['item'] !== $item) {
                        continue;
                    }
                    $part = min($remaining, $issue['quantity']);
                    $this->issues[$source]['quantity'] -= $part;
                    self::add($shares, self::take($this->issues[$source]['shares'], $part, $issue['quantity']));
                    $remaining -= $part;
                }
            }
            $this->receive($key, $quantity, $shares);
            return;
        }

        $pool = &$this->pools[$key];
        if (($pool['quantity'] ?? 0) < $quantity) {
            throw new StockException('insufficient_stock', 'Historický stav nestačí na výdej zboží.', 409);
        }
        $shares = self::take($pool['shares'], $quantity, $pool['quantity']);
        $pool['quantity'] -= $quantity;
        if ($row['doc_type'] === 'transfer') {
            $this->receive($row['warehouse_to_id'] . ':' . $item, $quantity, $shares);
        } elseif ($row['has_return_source']) {
            $this->issues[$id] = compact('quantity', 'item', 'shares');
        }
    }

    public function remaining(): array
    {
        $remaining = [];
        foreach ($this->pools as $key => $pool) {
            [$warehouse] = explode(':', $key);
            foreach ($pool['shares'] as $source => $share) {
                $remaining[$source][(int) $warehouse] = $share;
            }
        }
        return $remaining;
    }

    private function receive(string $key, int $quantity, array $shares): void
    {
        $this->pools[$key] ??= ['quantity' => 0, 'shares' => []];
        $this->pools[$key]['quantity'] += $quantity;
        self::add($this->pools[$key]['shares'], $shares);
    }

    private static function add(array &$target, array $parts): void
    {
        foreach ($parts as $source => $part) {
            $target[$source] = bcadd($target[$source] ?? '0', $part, 9);
        }
    }

    private static function take(array &$shares, int $quantity, int $total): array
    {
        if ($quantity === $total) {
            $all = $shares;
            $shares = [];
            return $all;
        }
        $parts = [];
        foreach ($shares as $source => $share) {
            $part = bcdiv(bcmul($share, (string) $quantity, 9), (string) $total, 9);
            $parts[$source] = $part;
            $shares[$source] = bcsub($share, $part, 9);
        }
        return $parts;
    }
}
