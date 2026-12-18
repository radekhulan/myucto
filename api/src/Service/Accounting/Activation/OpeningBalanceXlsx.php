<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Activation;

use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Service\Accounting\AccountRoleResolver;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;

final class OpeningBalanceXlsx
{
    public function __construct(
        private readonly OpeningXlsx $xlsx,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly DimensionRepository $dimensions,
        private readonly AccountRoleResolver $roles,
        private readonly PostingService $posting,
    ) {}

    public function preview(int $supplierId, string $startsOn, string $content): array
    {
        $hash = hash('sha256', $content);
        if ($this->xlsx->wasImported($supplierId, 'balance', $hash)) {
            throw new PostingException('opening_xlsx_duplicate', 'Tento soubor již byl importován.', 409);
        }
        $accounts = array_column($this->accounts->listForTenant($supplierId, true, $startsOn), null, 'account_code');
        $dimensionCodes = self::dimensionCodes($this->dimensions, $supplierId);
        $counter = $this->roles->forDate($supplierId, $startsOn)->account('closing.opening_balance');
        $rows = [];
        $errors = [];
        $missing = [];
        $totals = ['debit' => 0.0, 'credit' => 0.0];
        $seen = [];
        foreach ($this->xlsx->rows('balance', $content) as $row) {
            $number = $row['row_number'];
            $code = $row['Účet'];
            $name = $row['Název'] ?? '';
            $dimensions = $row['Dimenze'] ?? '';
            $debit = $row['MD'] === '' ? 0.0 : OpeningXlsx::number($row['MD']);
            $credit = $row['Dal'] === '' ? 0.0 : OpeningXlsx::number($row['Dal']);
            if ($debit === null || $credit === null || ($debit === 0.0 && $credit === 0.0)) {
                $errors[] = ['row' => $number, 'code' => 'balance_amount'];
                continue;
            }
            if (!preg_match('/^[0-9A-Za-z.]{3,10}$/D', $code) || substr($code, 0, 3) === '701' || str_starts_with($code, $counter)) {
                $errors[] = ['row' => $number, 'code' => 'balance_account', 'value' => $code];
                continue;
            }
            if (isset($accounts[$code]) && $accounts[$code]['is_active']) {
                $code = $this->posting->redirectedAccountCode($supplierId, $code, $startsOn);
            }
            $account = $accounts[$code] ?? null;
            if ($account === null || !$account['is_active']) {
                $parent = $accounts[substr($code, 0, 3)] ?? null;
                if ($account === null && $parent !== null && $parent['is_active'] && $parent['is_synthetic'] && preg_match('/^\d{3}\.[0-9A-Za-z]+$/D', $code)) {
                    $missing[$code] = ['account_code' => $code, 'parent_id' => $parent['id'], 'name' => mb_substr($name ?: $code, 0, 190)];
                }
                $errors[] = ['row' => $number, 'code' => 'account_missing', 'value' => $code];
            }
            try {
                $assignments = self::parseDimensions($dimensions, $dimensionCodes);
            } catch (\InvalidArgumentException $e) {
                $errors[] = ['row' => $number, 'code' => 'dimension', 'value' => $e->getMessage()];
                continue;
            }
            foreach (['debit' => $debit, 'credit' => $credit] as $side => $amount) {
                if ($amount === 0.0) {
                    continue;
                }
                $key = $code . ':' . $side . ':' . json_encode($assignments, JSON_THROW_ON_ERROR);
                if (isset($seen[$key])) {
                    $errors[] = ['row' => $number, 'code' => 'duplicate_row', 'value' => $code];
                    continue;
                }
                $seen[$key] = true;
                $totals[$side] += $amount;
                $rows[] = [
                    'account_code' => $code, 'account_name' => $account['name'] ?? '',
                    'side' => $side, 'amount' => $amount, 'note' => mb_substr($name, 0, 255),
                    'dimension_codes' => $dimensions,
                ];
            }
        }
        $totals = array_map(static fn (float $n): float => round($n, 2), $totals);
        $totals['balanced'] = abs($totals['debit'] - $totals['credit']) < 0.005;
        return ['rows' => $rows, 'errors' => $errors, 'totals' => $totals, 'file_hash' => $hash, 'missing_accounts' => array_values($missing)];
    }

    public static function dimensionCodes(DimensionRepository $dimensions, int $supplierId, bool $includeInactive = false): array
    {
        $types = array_column($dimensions->listTypes($supplierId, $includeInactive), 'code', 'id');
        $out = [];
        foreach ($dimensions->listValues($supplierId, includeInactive: $includeInactive) as $value) {
            $typeId = (int) $value['type_id'];
            if (isset($types[$typeId])) {
                $key = $types[$typeId] . '=' . $value['code'];
                $out[$key] = [$typeId, (int) $value['id']];
            }
        }
        return $out;
    }

    public static function parseDimensions(string $raw, array $codes): array
    {
        $ids = [];
        foreach ($raw === '' ? [] : explode(';', $raw) as $pair) {
            $parts = array_map('trim', explode('=', $pair, 2));
            $key = implode('=', $parts);
            if (!isset($codes[$key]) || isset($ids[$codes[$key][0]])) {
                throw new \InvalidArgumentException($key);
            }
            [$type, $value] = $codes[$key];
            $ids[$type] = $value;
        }
        ksort($ids, SORT_NUMERIC);
        return $ids;
    }
}
