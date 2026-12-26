<?php

declare(strict_types=1);

namespace MyInvoice\Service\TaxEvidence;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Bank\AuthoritativeTransactionReconciler;
use MyInvoice\Service\Bank\BankStatementSource;
use PDO;

final readonly class CashJournalAccounts
{
    public function __construct(private Connection $db) {}

    public function statementKeys(int $supplierId, array $matchingStatementIds): array
    {
        return $this->load($supplierId, $matchingStatementIds)['keys'];
    }

    private static function compact(string $value): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $value));
    }

    private static function identity(string $number, string $code): string
    {
        $number = self::compact($number);
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/D', $number) && !preg_match('/^(CZ|SK)/', $number)) {
            return $number;
        }
        $code = AccountNumberNormalizer::canonicalBankCode($code) ?? trim($code);
        if ($code === '0000') $code = '';
        return AuthoritativeTransactionReconciler::account($number, $code) ?? $code . '|' . $number;
    }

    public function load(int $supplierId, array $statementIds, ?string $effectiveOn = null): array
    {
        $pdo = $this->db->pdo();
        $accounts = $keys = $aliases = $suggestions = [];
        $query = $pdo->prepare(
            "SELECT account_number, bank_code, iban, code AS currency FROM currencies WHERE supplier_id = ?
             UNION ALL
             SELECT account_number, bank_code, iban, currency FROM supplier_bank_accounts
             WHERE supplier_id = ? AND is_active = 1"
        );
        $query->execute([$supplierId, $supplierId]);
        $register = static function (array $row) use (&$accounts, &$aliases): ?string {
            $number = trim((string) $row['account_number']);
            $iban = trim((string) ($row['iban'] ?? ''));
            if ($number === '') $number = $iban;
            if ($number === '') return null;
            $bank = trim((string) $row['bank_code']);
            if ($bank === '0000') $bank = '';
            $currency = strtoupper(trim((string) $row['currency'])) ?: 'CZK';
            $masked = str_contains($number, '*');
            if (isset($row['id']) && ($masked || ($bank === '' && preg_match('/^[0-9-]+$/D', $number)))) {
                $candidates = [];
                $national = AccountNumberNormalizer::czechNational($number);
                foreach ($accounts as $candidate => $known) {
                    if ($currency !== $known['currency']) continue;
                    $parts = explode('/', $known['label'], 2);
                    if ($bank !== '' && $bank !== ($parts[1] ?? null)) continue;
                    if ($masked ? AccountNumberNormalizer::equals($number, $parts[0])
                        : $national !== null && $national === AccountNumberNormalizer::czechNational($parts[0])) {
                        $candidates[] = $candidate;
                    }
                }
                if (count($candidates) === 1) return $candidates[0];
            }
            if ($masked) return null;
            $identity = self::identity($number, $bank);
            $key = $aliases[$currency][$identity] ?? 'bank:' . hash('sha256', $currency . ':' . $identity);
            $label = $number;
            if ($bank !== '' && !str_contains($number, '/') && !preg_match('/^[A-Za-z]{2}/', $number)) $label .= '/' . $bank;
            $accounts[$key] ??= [
                'account_key' => $key, 'instrument' => 'bank', 'label' => $label, 'currency' => $currency,
                'aliases' => [], 'statement_amount' => null, 'statement_date' => null,
            ];
            $aliases[$currency][$identity] = $key;
            if ($iban !== '') $aliases[$currency][self::identity($iban, '')] = $key;
            foreach ([$number, $iban, $label] as $alias) {
                if ($alias !== '') $accounts[$key]['aliases'][self::compact($alias)] = true;
            }
            return $key;
        };
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $register($row);
        $previous = $effectiveOn === null ? null : (new \DateTimeImmutable($effectiveOn))->modify('-1 day')->format('Y-m-d');
        $incomplete = [];
        $statement = static function (array $row) use ($register, &$keys, $previous, &$suggestions): void {
            $key = $register($row);
            if ($key === null) return;
            $keys[(int) $row['id']] = $key;
            if ($previous !== null && $row['statement_date'] === $previous && $row['curr_balance'] !== null
                && BankStatementSource::isBalanceAnchor((string) $row['source'])) {
                $suggestions[$key][(string) $row['curr_balance']] = (float) $row['curr_balance'];
            }
        };
        foreach (array_chunk($statementIds, 1000) as $ids) {
            $in = implode(',', array_map('intval', $ids));
            $q = $pdo->prepare(
                "SELECT id, account_number, bank_code, currency, statement_date, curr_balance, source
                   FROM bank_statements WHERE (supplier_id = ? OR supplier_id IS NULL) AND id IN ($in)"
            );
            $q->execute([$supplierId]);
            while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                if (str_contains($row['account_number'], '*') || in_array(trim((string) $row['bank_code']), ['', '0000'], true)) {
                    $incomplete[] = $row;
                } else {
                    $statement($row);
                }
            }
        }
        foreach ($incomplete as $row) $statement($row);
        foreach ($suggestions as $key => $values) {
            if (count($values) === 1) {
                $accounts[$key]['statement_amount'] = reset($values);
                $accounts[$key]['statement_date'] = $previous;
            }
        }
        if ($effectiveOn !== null) {
            $q = $pdo->prepare('SELECT id, name, currency_code FROM cash_registers WHERE supplier_id = ? ORDER BY id');
            $q->execute([$supplierId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = 'cash:' . $row['id'];
                $accounts[$key] = [
                    'account_key' => $key, 'instrument' => 'cash', 'label' => $row['name'],
                    'currency' => $row['currency_code'] ?: 'CZK', 'aliases' => [self::compact($row['name']) => true],
                    'statement_amount' => null, 'statement_date' => null,
                ];
            }
        }
        return ['accounts' => $accounts, 'keys' => $keys];
    }

    public static function resolve(array $accounts, array $row): string
    {
        $name = self::compact($row['account']);
        $matches = [];
        foreach ($accounts as $key => $account) {
            if ($account['currency'] !== $row['currency'] || $account['instrument'] !== $row['instrument']) continue;
            if (isset($account['aliases'][$name]) || ($row['instrument'] === 'bank'
                && self::identity($account['label'], '') === self::identity($name, ''))) $matches[] = $key;
        }
        if (count($matches) !== 1) {
            throw new \InvalidArgumentException(sprintf('Řádek %d. Účet nebo pokladnu nelze jednoznačně určit. Ověřte název, číslo účtu s kódem banky a měnu.', $row['row']));
        }
        return $matches[0];
    }
}
