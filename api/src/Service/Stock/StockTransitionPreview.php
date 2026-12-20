<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\StockClosingValuation;

final class StockTransitionPreview
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockClosingValuation $valuation,
        private readonly StockFifoBookValuation $book,
    ) {}

    public function inspect(int $supplierId, string $date, string $method, array $periods, array $supplier): array
    {
        $pdo = $this->db->pdo();
        $end = (new \DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
        $previous = array_find($periods, static fn (array $p): bool => $p['ends_on'] === $end);
        $target = array_find($periods, static fn (array $p): bool => $p['starts_on'] === $date);
        $stmt = $pdo->prepare("SELECT 1 FROM journal_entries WHERE supplier_id = ? AND period_id = ?
            AND entry_date = ? AND source_type = 'opening' AND posted_at IS NOT NULL LIMIT 1");
        $stmt->execute([$supplierId, $target['id'], $date]);
        $opening = (bool) $stmt->fetchColumn();
        $asOf = $opening ? $date : $end;
        $period = $opening ? $target : ($previous ?? $target);
        $priorA = StockAccountingMethod::isA($pdo, $supplierId, $end);
        $provisional = !$opening && $previous !== null && $previous['status'] === 'open';
        $repo = new ClosingRepository($this->db);
        $id = (int) $period['id'];
        if ($opening) {
            $stmt = $pdo->prepare("SELECT a.account_code, SUM(IF(l.side='debit',l.signed_amount,-l.signed_amount)) AS bal
                FROM journal_entries e JOIN journal_entry_lines l ON l.supplier_id=e.supplier_id AND l.entry_id=e.id
                JOIN chart_of_accounts a ON a.supplier_id=e.supplier_id AND a.id=l.account_id
                WHERE e.supplier_id=? AND e.period_id=? AND e.entry_date=? AND e.source_type='opening' AND e.posted_at IS NOT NULL
                GROUP BY a.account_code");
            $stmt->execute([$supplierId, $id, $date]);
            $balances = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } else {
            $balances = $repo->bsBalances($supplierId, $id, $asOf, $pdo->inTransaction(), $repo->takenOverClosingEntryIds($supplierId, $id));
        }
        $accounts = [];
        foreach ($balances as $line) {
            $code = (string) $line['account_code'];
            if (preg_match('/^(11|12|13|19|389)/', $code)) {
                $accounts[$code] = ($accounts[$code] ?? 0) + (int) round($line['bal'] * 100);
            }
        }
        $accounts = array_filter($accounts);
        ksort($accounts, SORT_STRING);
        $totals = $this->valuation->totals($supplierId, $previous['starts_on'] ?? $end, $end);
        $rows = [];
        $blocked = false;
        $prefixes = [];
        foreach ($totals['closing'] as $kind => $amount) {
            try {
                [$asset] = $this->valuation->ruleAccounts($supplierId, 'stock.a.receipt.' . $kind);
            } catch (ClosingException $e) {
                throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus);
            }
            $prefix = substr($asset, 0, 3);
            if (in_array($prefix, $prefixes, true)) {
                throw new StockException('stock_account_collision', 'Dva druhy zásob mají stejný účet.', 409);
            }
            $prefixes[] = $prefix;
            $value = array_sum(array_filter($accounts, static fn ($code) => str_starts_with((string) $code, $prefix), ARRAY_FILTER_USE_KEY));
            $diff = (int) round($amount * 100) - $value;
            if ($diff !== 0 && !($provisional && !$priorA && $value === 0)) $blocked = true;
            $rows[] = ['kind' => $kind, 'account' => $prefix, 'quantity' => $totals['closing_qty'][$kind],
                'stock' => $amount, 'book' => $value / 100, 'difference' => $diff / 100];
        }
        $positions = $this->book->opening($supplierId, $date);
        $invalid = array_filter($positions, static fn (array $r): bool =>
            $r['quantity_t'] <= 0 || $r['value_c'] < 0);
        $fingerprints = [];
        foreach ($positions as $row) {
            $fingerprints[$row['warehouse_id'] . '-' . $row['stock_item_id']] = [$row['quantity_t'], $row['value_c']];
        }
        ksort($fingerprints);
        $fifo = $supplier['stock_fifo_accounting_from'];
        $result = [
            'supplier_id' => $supplierId, 'starts_on' => $date, 'method' => $method, 'as_of' => $asOf,
            'provisional' => $provisional, 'prior_method' => $priorA ? 'A' : 'B', 'opening' => $opening,
            'fifo' => $fifo !== null && $fifo <= $date,
            'positions_hash' => hash('sha256', json_encode($fingerprints, JSON_THROW_ON_ERROR)),
            'cards' => count(array_unique(array_column($positions, 'stock_item_id'))),
            'warehouses' => count(array_unique(array_column($positions, 'warehouse_id'))),
            'invalid_positions' => count($invalid), 'rows' => $rows,
            'accounts' => array_map(static fn (int $value): float => $value / 100, $accounts),
            'blocked' => $blocked || $invalid !== [],
        ];
        $result['hash'] = hash('sha256', json_encode($result, JSON_THROW_ON_ERROR));
        return $result;
    }
}
