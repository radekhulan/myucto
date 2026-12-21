<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Repository\LedgerReportRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;

final class StockWarehouseOpeningTransfer
{
    public const DOCUMENT_PREFIX = 'SKL-AN-';

    public function __construct(
        private readonly Connection $db,
        private readonly PostingRuleRepository $rules,
        private readonly PostingService $posting,
    ) {}

    public function plan(int $supplierId, array $period, array $oldMap, array $changes, array $opening): array
    {
        $date = $period['starts_on'];
        $kinds = array_fill_keys(array_column($changes, 'item_type'), true);
        $afterMap = $oldMap;
        foreach ($changes as $change) {
            $afterMap[$change['warehouse_id']][$change['item_type']] = $change['account_code'];
        }
        $defaults = [];
        $rules = $this->rules->effectiveMap($supplierId, 'stock.a.receipt.');
        $redirects = $this->posting->singleAnalyticRedirects($supplierId, $date, currentRead: true);
        foreach (array_keys($kinds) as $kind) {
            $default = ($rules['stock.a.receipt.' . $kind]['debit_account_code'] ?? null) ?: StockWarehouseAnalytics::STOCK_ACCOUNTS[$kind];
            $defaults[$kind] = $redirects[$default] ?? $default;
            if (!self::validStockAccount($defaults[$kind], StockWarehouseAnalytics::STOCK_ACCOUNTS[$kind])) {
                throw self::conflict();
            }
        }

        $before = $after = [];
        foreach ($opening as $warehouse => $amounts) {
            foreach (array_intersect_key($amounts, $kinds) as $kind => $amount) {
                if ($amount < 0) {
                    throw self::conflict();
                }
                $from = $oldMap[$warehouse][$kind] ?? $defaults[$kind];
                $to = $afterMap[$warehouse][$kind] ?? $defaults[$kind];
                $before[$from] = ($before[$from] ?? 0) + $amount;
                $after[$to] = ($after[$to] ?? 0) + $amount;
            }
        }
        $before = self::nonzero($before);
        $after = self::nonzero($after);
        $codes = array_intersect_key(StockWarehouseAnalytics::STOCK_ACCOUNTS, $kinds);
        [$book, $complex] = $this->ledger($supplierId, $period, $codes);
        if ($book === $after) {
            return ['status' => $before === $after ? 'no_transfer_needed' : 'already_distributed', 'lines' => [], 'preview_hash' => null];
        }
        if ($book !== $before) {
            throw self::conflict();
        }

        $lines = [];
        $changedAccounts = [];
        $accountMap = (new ChartOfAccountsRepository($this->db))->codeToIdMap($supplierId, $date, true);
        foreach ($codes as $synthetic) {
            $debit = $credit = [];
            foreach (array_keys($before + $after) as $code) {
                if (!self::validStockAccount((string) $code, $synthetic)) {
                    continue;
                }
                $delta = ($after[$code] ?? 0) - ($before[$code] ?? 0);
                if ($delta === 0) {
                    continue;
                }
                if (isset($complex[$code]) || empty($accountMap[$code]['is_active']) || isset($redirects[$code])) {
                    throw self::conflict();
                }
                $changedAccounts[] = (int) $accountMap[$code]['id'];
                if ($delta > 0) {
                    $debit[$code] = $delta;
                } else {
                    $credit[$code] = -$delta;
                }
            }
            foreach ($debit as $to => $remaining) {
                while ($remaining > 0) {
                    $from = array_key_first($credit);
                    if ($from === null) {
                        throw self::conflict();
                    }
                    $amount = min($remaining, $credit[$from]);
                    $remaining -= $amount;
                    $credit[$from] -= $amount;
                    if ($credit[$from] === 0) {
                        unset($credit[$from]);
                    }
                    $lines[] = ['debit_account' => (string) $to, 'credit_account' => (string) $from, 'amount' => StockValuation::cToDecimal($amount)];
                }
            }
            if ($credit !== []) {
                throw self::conflict();
            }
        }
        if ($this->hasForeignCurrency($supplierId, $date, $changedAccounts)) {
            throw self::conflict();
        }
        $lastTransfer = $this->db->pdo()->prepare("SELECT MAX(id) FROM journal_entries
            WHERE supplier_id = ? AND entry_date = ? AND source_type = 'manual' AND document_no LIKE ?");
        $lastTransfer->execute([$supplierId, $date, self::DOCUMENT_PREFIX . $date . '-%']);
        $hash = hash('sha256', json_encode([
            $supplierId, $period['id'], $date, (int) $lastTransfer->fetchColumn(), $oldMap, $changes, $before, $after, $lines,
        ], JSON_THROW_ON_ERROR));
        return ['status' => 'ready', 'lines' => $lines, 'preview_hash' => $hash, 'expected' => $after, 'codes' => $codes];
    }

    public function post(int $supplierId, array $period, array $plan, int $actorId): int
    {
        $date = $period['starts_on'];
        $lines = [];
        foreach ($plan['lines'] as $index => $line) {
            $group = 'stock_opening_analytics_' . $index;
            $lines[] = ['account_code' => $line['debit_account'], 'side' => 'debit', 'amount' => $line['amount'], 'pair_group' => $group];
            $lines[] = ['account_code' => $line['credit_account'], 'side' => 'credit', 'amount' => $line['amount'], 'pair_group' => $group];
        }
        try {
            $id = $this->posting->postDocument($supplierId, 'manual', null, $lines, [
                'entry_date' => $date, 'document_date' => $date,
                'document_no' => self::DOCUMENT_PREFIX . $date . '-' . substr($plan['preview_hash'], 0, 10),
                'description' => 'Převod počátečních zásob mezi skladovými analytikami',
                'user_id' => $actorId, 'posted_by' => $actorId,
            ]);
        } catch (PostingException $e) {
            throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->context);
        }
        [$book, $complex] = $this->ledger($supplierId, $period, $plan['codes']);
        $touched = array_fill_keys([...array_column($plan['lines'], 'debit_account'), ...array_column($plan['lines'], 'credit_account')], true);
        if ($book !== $plan['expected'] || array_intersect_key($complex, $touched) !== []) {
            throw self::conflict();
        }
        return $id;
    }

    private function ledger(int $supplierId, array $period, array $codes): array
    {
        $balances = new ClosingRepository($this->db);
        $periodId = (int) $period['id'];
        $rows = $balances->bsBalances($supplierId, $periodId, $period['starts_on'], true, $balances->takenOverClosingEntryIds($supplierId, $periodId));
        $book = $complex = [];
        foreach ($rows as $row) {
            $code = $row['account_code'];
            if (!in_array(substr($code, 0, 3), $codes, true)) {
                continue;
            }
            if (!empty($row['dimensions']) || !empty($row['dimension_splits']) || !empty($row['project_id'])
                || !empty($row['cost_center']) || !empty($row['currency_code'])) {
                $complex[$code] = true;
            }
            $book[$code] = ($book[$code] ?? 0) + StockValuation::valueToC($row['bal']);
        }
        return [self::nonzero($book), $complex];
    }

    private function hasForeignCurrency(int $supplierId, string $date, array $accountIds): bool
    {
        if ($accountIds === []) {
            return false;
        }
        $anchor = (new LedgerReportRepository($this->db))->openingAnchor($supplierId, $date, true);
        $range = $anchor === null ? '' : ' AND e.entry_date >= ?';
        $marks = implode(',', array_fill(0, count($accountIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id = l.supplier_id AND e.id = l.entry_id
            WHERE l.supplier_id = ? AND l.account_id IN ({$marks}) AND e.entry_date <= ?{$range}
                AND e.posted_at IS NOT NULL AND l.currency_code <> 'CZK' LIMIT 1");
        $stmt->execute([$supplierId, ...$accountIds, $date, ...($anchor === null ? [] : [$anchor])]);
        return $stmt->fetchColumn() !== false;
    }

    private static function nonzero(array $values): array
    {
        ksort($values, SORT_STRING);
        return array_filter($values);
    }

    private static function validStockAccount(string $account, string $synthetic): bool
    {
        return str_starts_with($account, $synthetic);
    }

    private static function conflict(): StockException
    {
        return new StockException('stock_analytics_transfer_conflict',
            'Počáteční zůstatky nelze jednoznačně převést. Ověřte účty, částky a dimenze v hlavní knize.', 409);
    }
}
