<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Bank;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\SaldoAccounts;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use PDO;

/**
 * Jak firma účtovala stejné pohyby dřív.
 *
 * Shoda se hledá od nejužší k nejširší: stejný protiúčet a variabilní symbol, stejný
 * protiúčet a zpráva, samotný protiúčet. Pohyb bez protiúčtu (poplatky, úroky, výběry)
 * se pozná podle zprávy a názvu protistrany bez číslic. Rozhoduje první úroveň, která
 * má historii: když v ní firma účtovala pokaždé jinak nebo na saldokonto, nenabídne se nic.
 */
final class BankPostingHistory
{
    private const HISTORY_DAYS = 400;
    /** Kolik posledních pohybů téže úrovně se porovnává. */
    private const RECENT = 10;
    /** Když se praxe změnila, stačí tolik posledních shodných zaúčtování. */
    private const RECENT_AGREEING = 4;
    /** Samotný protiúčet nebo název nic neříká o účelu platby, proto potřebuje opakování. */
    private const MIN_FOR_WIDE_KEY = 2;
    private const CANDIDATE_LIMIT = 200;
    private const WIDE_KEYS = ['account', 'name'];

    public function __construct(private readonly Connection $db) {}

    /**
     * @param array<string,mixed> $tx řádek `bank_transactions`
     * @return array{debit_account_code:string, credit_account_code:string, source_tx_id:int, repetitions:int, transactions:list<array<string,mixed>>}|null
     */
    public function suggest(int $supplierId, array $tx): ?array
    {
        $candidates = $this->candidates($supplierId, $tx);
        foreach ($this->keys($tx) as $level => $key) {
            $same = array_values(array_filter($candidates, fn (array $row): bool => ($this->keys($row)[$level] ?? null) === $key));
            if (count($same) < (in_array($level, self::WIDE_KEYS, true) ? self::MIN_FOR_WIDE_KEY : 1)) {
                continue;
            }
            $same = $this->withAccounts($supplierId, array_slice($same, 0, self::RECENT));
            $agreeing = $this->agreeing($same);
            if ($agreeing === 0) {
                return null;
            }
            $latest = $same[0];
            if (SaldoAccounts::isSaldo($latest['debit']) || SaldoAccounts::isSaldo($latest['credit'])) {
                return null;
            }
            return [
                'debit_account_code'  => $latest['debit'],
                'credit_account_code' => $latest['credit'],
                'source_tx_id'        => (int) $latest['id'],
                'repetitions'         => $agreeing,
                'transactions'        => array_slice($same, 0, $agreeing),
            ];
        }
        return null;
    }

    /**
     * Analytika, na kterou firma účtuje tentýž druh platby, nebo null.
     *
     * @param array<string,mixed> $tx
     */
    public function counterAccountWithin(int $supplierId, array $tx, string $synthetic): ?string
    {
        $found = $this->suggest($supplierId, $tx);
        if ($found === null) {
            return null;
        }
        $code = (float) $tx['amount'] > 0 ? $found['credit_account_code'] : $found['debit_account_code'];
        return str_starts_with($code, $synthetic) ? $code : null;
    }

    /**
     * Kolik posledních zaúčtování mluví stejně: všechna, nebo aspoň RECENT_AGREEING
     * nejnovějších. Složený zápis jednoduchá kontace nezopakuje, proto shodu ruší.
     *
     * @param list<array<string,mixed>> $rows od nejnovějšího
     */
    private function agreeing(array $rows): int
    {
        $first = $rows[0]['pair'] ?? null;
        if ($first === null) {
            return 0;
        }
        $count = 0;
        foreach ($rows as $row) {
            if ($row['pair'] !== $first) {
                break;
            }
            $count++;
        }
        return $count === count($rows) || $count >= self::RECENT_AGREEING ? $count : 0;
    }

    /**
     * @param array<string,mixed> $tx
     * @return array<string,string> úroveň => klíč, od nejužší
     */
    private function keys(array $tx): array
    {
        $account = self::accountKey((string) ($tx['counterparty_account'] ?? ''));
        $message = BankMessageNormalizer::normalize((string) ($tx['description'] ?? ''));
        $name = BankMessageNormalizer::normalize((string) ($tx['counterparty_name'] ?? ''));
        if ($account === '') {
            return ($message !== '' ? ['message' => $message . '|' . $name] : [])
                + ($name !== '' ? ['name' => $name] : []);
        }
        $symbol = ltrim(VariableSymbolNormalizer::digits((string) ($tx['variable_symbol'] ?? '')), '0');
        return ($symbol !== '' ? ['account_symbol' => $account . '|' . $symbol] : [])
            + ($message !== '' ? ['account_message' => $account . '|' . $message] : [])
            + ['account' => $account];
    }

    private static function accountKey(string $account): string
    {
        return AccountNumberNormalizer::canonical($account)
            ?? (AccountNumberNormalizer::normalize($account) === '' ? '' : strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $account)));
    }

    /**
     * @param array<string,mixed> $tx
     * @return list<array<string,mixed>> pohyby stejného směru a protistrany od nejnovějšího
     */
    private function candidates(int $supplierId, array $tx): array
    {
        $account = (string) ($tx['counterparty_account'] ?? '');
        $key = self::accountKey($account);
        $sign = (float) $tx['amount'] > 0 ? '> 0' : '< 0';
        if ($key !== '') {
            // Tvar čísla účtu se mezi zdroji liší, přesné porovnání dělají klíče.
            $party = 'bt.counterparty_account LIKE ?';
            $params = ['%' . substr($key, -6) . '%'];
        } else {
            $message = trim((string) ($tx['description'] ?? ''));
            $name = trim((string) ($tx['counterparty_name'] ?? ''));
            if ($message === '' && $name === '') {
                return [];
            }
            $party = "COALESCE(TRIM(LEADING '0' FROM bt.counterparty_account), '') IN ('', '/0000')
                AND ((? <> '' AND REGEXP_REPLACE(bt.description, '[0-9]+', '') = REGEXP_REPLACE(?, '[0-9]+', ''))
                  OR (? <> '' AND REGEXP_REPLACE(bt.counterparty_name, '[0-9]+', '') = REGEXP_REPLACE(?, '[0-9]+', '')))";
            $params = [$message, $message, $name, $name];
        }
        $date = substr((string) $tx['posted_at'], 0, 10);
        $stmt = $this->db->pdo()->prepare(
            "SELECT je.id AS entry_id, bt.id, bt.amount, bt.counterparty_account, bt.counterparty_bank,
                    bt.counterparty_name, bt.variable_symbol, bt.description
               FROM journal_entries je
               JOIN bank_transactions bt ON bt.id = je.source_id
              WHERE je.supplier_id = ? AND je.source_type = 'bank' AND je.reversed_by IS NULL
                AND je.posted_at IS NOT NULL
                AND je.entry_date BETWEEN DATE_SUB(?, INTERVAL " . self::HISTORY_DAYS . " DAY)
                                      AND DATE_ADD(?, INTERVAL " . self::HISTORY_DAYS . " DAY)
                AND bt.id <> ? AND bt.amount {$sign} AND {$party}
                AND NOT EXISTS (SELECT 1 FROM journal_entries origin
                                 WHERE origin.supplier_id = je.supplier_id AND origin.reversed_by = je.id)
              ORDER BY bt.posted_at DESC, bt.id DESC
              LIMIT " . self::CANDIDATE_LIMIT
        );
        $stmt->execute([$supplierId, $date, $date, (int) ($tx['id'] ?? 0), ...$params]);
        $bank = AccountNumberNormalizer::canonicalBankCode((string) ($tx['counterparty_bank'] ?? ''), $account);
        return array_values(array_filter(
            $stmt->fetchAll(PDO::FETCH_ASSOC),
            static function (array $row) use ($bank, $key): bool {
                if ($key === '') {
                    return true;
                }
                $rowBank = AccountNumberNormalizer::canonicalBankCode((string) ($row['counterparty_bank'] ?? ''), (string) $row['counterparty_account']);
                return $bank === null || $rowBank === null || $bank === $rowBank;
            },
        ));
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>> doplněné o `debit`, `credit` a `pair` (null u složeného zápisu)
     */
    private function withAccounts(int $supplierId, array $rows): array
    {
        $marks = implode(',', array_fill(0, count($rows), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT l.entry_id, l.side, a.account_code
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND l.entry_id IN ({$marks})"
        );
        $stmt->execute([$supplierId, ...array_column($rows, 'entry_id')]);
        $lines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $lines[(int) $line['entry_id']][(string) $line['side']][] = (string) $line['account_code'];
        }
        foreach ($rows as &$row) {
            $sides = $lines[(int) $row['entry_id']] ?? [];
            $row['pair'] = null;
            $row['debit'] = $row['credit'] = '';
            if (count($sides['debit'] ?? []) === 1 && count($sides['credit'] ?? []) === 1) {
                [$row['debit'], $row['credit']] = BankPostingService::genericBankLeg($sides['debit'][0], $sides['credit'][0]);
                $row['pair'] = $row['debit'] . '/' . $row['credit'];
            }
        }
        unset($row);
        return $rows;
    }
}
