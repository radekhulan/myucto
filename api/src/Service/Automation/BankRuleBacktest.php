<?php

declare(strict_types=1);

namespace MyInvoice\Service\Automation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\BankPostingRuleRepository;
use MyInvoice\Service\Accounting\Bank\BankMessageNormalizer;
use MyInvoice\Service\Accounting\Bank\BankRuleMatcher;
use MyInvoice\Service\Accounting\Bank\StatementOwnAccount;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Bank\BankTransactionPostingScope;
use PDO;

/**
 * Zpětný test navrhovaného bankovního pravidla nad pohyby firmy za posledních 24 měsíců.
 *
 * Pravidlo se vyhodnotí stejným {@see BankRuleMatcher} jako při zaúčtování, takže čísla
 * odpovídají tomu, co by pravidlo skutečně zachytilo:
 *  - dopad: počet a součet částek zachycených pohybů za 6 měsíců,
 *  - shoda: podíl zaúčtovaných pohybů, které historie zaúčtovala na stejné účty,
 *  - nové pokrytí: nezaúčtované pohyby v otevřeném období, které by pravidlo navrhlo,
 *  - pokrytí stávajícím pravidlem: většinu nedávných pohybů už zachytí aktivní pravidlo.
 */
final class BankRuleBacktest
{
    public const HISTORY_MONTHS = 24;
    private const COVERED_SHARE = 0.8;

    /** @var array<int,list<array<string,mixed>>> */
    private array $transactions = [];
    /** @var array<int,array<string,list<int>>> */
    private array $byAccount = [];
    /** @var array<int,array<string,list<int>>> */
    private array $byDirection = [];
    /** @var array<int,array<string,list<array<string,mixed>>>> */
    private array $activeRules = [];
    /** @var array<string,bool> */
    private array $coveredTx = [];

    public function __construct(
        private readonly Connection $db,
        private readonly BankRuleMatcher $matcher,
        private readonly StatementOwnAccount $ownAccount,
        private readonly BankPostingRuleRepository $rules,
    ) {}

    public function reset(): void
    {
        $this->transactions = $this->byAccount = $this->byDirection = $this->activeRules = $this->coveredTx = [];
    }

    /**
     * @param array<string,mixed> $proposal navrhované pravidlo (direction, kritéria, debit/credit)
     * @return array{matched:int,last_seen:?string,impact_count_6m:int,impact_amount_6m:float,
     *   posted:int,agree:int,match_rate:?float,unposted_open:int,covered_by_rule:bool,active_12m:bool}
     */
    public function evaluate(int $supplierId, array $proposal): array
    {
        $this->load($supplierId);
        $direction = (string) ($proposal['direction'] ?? '');
        $debit = trim((string) ($proposal['debit_account_code'] ?? ''));
        $credit = trim((string) ($proposal['credit_account_code'] ?? ''));
        $rule = $proposal + ['amount_min' => null, 'amount_max' => null];
        // Uložené pravidlo nese text zprávy normalizovaný, návrh ho může mít v původní podobě.
        if (self::nullable($rule['message_contains'] ?? null) !== null) {
            $rule['message_contains'] = BankMessageNormalizer::normalize((string) $rule['message_contains']);
        }
        $canonical = AccountNumberNormalizer::canonical(self::nullable($proposal['counterparty_account'] ?? null));
        $candidates = $canonical !== null
            ? ($this->byAccount[$supplierId][$direction . '|' . $canonical] ?? [])
            : ($this->byDirection[$supplierId][$direction] ?? []);

        $since6 = date('Y-m-d', strtotime('-6 months'));
        $since12 = date('Y-m-d', strtotime('-12 months'));
        $result = [
            'matched' => 0, 'last_seen' => null, 'impact_count_6m' => 0, 'impact_amount_6m' => 0.0,
            'posted' => 0, 'agree' => 0, 'match_rate' => null, 'unposted_open' => 0,
            'covered_by_rule' => false, 'active_12m' => false,
        ];
        $recent = 0;
        $recentCovered = 0;
        foreach ($candidates as $index) {
            $tx = $this->transactions[$supplierId][$index];
            if (!$this->matcher->matching($rule, $tx['match'])) {
                continue;
            }
            $date = $tx['date'];
            ++$result['matched'];
            if ($result['last_seen'] === null || $date > $result['last_seen']) {
                $result['last_seen'] = $date;
            }
            if ($date >= $since6) {
                ++$result['impact_count_6m'];
                $result['impact_amount_6m'] += abs($tx['amount']);
            }
            if ($tx['debit'] !== null) {
                ++$result['posted'];
                if (self::sameAccounts($direction, $debit, $credit, $tx['debit'], $tx['credit'])) {
                    ++$result['agree'];
                }
            } elseif (!$tx['posted'] && $tx['open']) {
                ++$result['unposted_open'];
            }
            if ($date >= $since12) {
                ++$recent;
                if ($this->coveredByActiveRule($supplierId, $direction, $index)) {
                    ++$recentCovered;
                }
            }
        }
        $result['impact_amount_6m'] = round($result['impact_amount_6m'], 2);
        $result['active_12m'] = $recent > 0;
        $result['covered_by_rule'] = $recent > 0 && $recentCovered / $recent >= self::COVERED_SHARE;
        if ($result['posted'] > 0) {
            $result['match_rate'] = round($result['agree'] / $result['posted'], 4);
        }
        return $result;
    }

    /**
     * Shoda historického zaúčtování s návrhem. Bankovní strana se porovnává syntetickým
     * účtem 221, protože firma s více bankovními účty má na každý vlastní analytiku.
     */
    private static function sameAccounts(string $direction, string $debit, string $credit, string $histDebit, ?string $histCredit): bool
    {
        $histCredit = (string) $histCredit;
        if ($direction === 'outgoing') {
            return $histDebit === $debit && self::bankSide($histCredit, $credit);
        }
        return $histCredit === $credit && self::bankSide($histDebit, $debit);
    }

    private static function bankSide(string $history, string $proposal): bool
    {
        return $history === $proposal || (str_starts_with($history, '221') && str_starts_with($proposal, '221'));
    }

    private function coveredByActiveRule(int $supplierId, string $direction, int $index): bool
    {
        $key = $supplierId . '|' . $index;
        if (array_key_exists($key, $this->coveredTx)) {
            return $this->coveredTx[$key];
        }
        $this->activeRules[$supplierId][$direction] ??= array_values(array_filter(
            $this->rules->findActive($supplierId, $direction),
            static fn (array $rule): bool => ($rule['applies_currency'] ?? null) === null || (string) $rule['applies_currency'] === 'CZK',
        ));
        $tx = $this->transactions[$supplierId][$index]['match'];
        foreach ($this->activeRules[$supplierId][$direction] as $rule) {
            if ($this->matcher->matching($rule, $tx)) {
                return $this->coveredTx[$key] = true;
            }
        }
        return $this->coveredTx[$key] = false;
    }

    private function load(int $supplierId): void
    {
        if (isset($this->transactions[$supplierId])) {
            return;
        }
        $posted = BankTransactionPostingScope::existsSql('bs.supplier_id', 'bt.id');
        $stmt = $this->db->pdo()->prepare(
            "SELECT bt.id,bt.amount,DATE(bt.posted_at) tx_date,bt.variable_symbol,bt.counterparty_account,bt.counterparty_bank,
                    bt.description,bt.counterparty_name,bt.card_last4,bs.account_number recipient_account,bs.bank_code recipient_bank,
                    hp.debit_code,hp.credit_code,{$posted} is_posted,
                    EXISTS(SELECT 1 FROM accounting_periods ap WHERE ap.supplier_id=bs.supplier_id
                           AND bt.posted_at BETWEEN ap.starts_on AND ap.ends_on AND ap.status='open') open_period
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id=bt.statement_id
               LEFT JOIN (
                    SELECT je.source_id,
                           MAX(CASE WHEN jel.side='debit' THEN coa.account_code END) debit_code,
                           MAX(CASE WHEN jel.side='credit' THEN coa.account_code END) credit_code
                      FROM journal_entries je
                      JOIN journal_entry_lines jel ON jel.entry_id=je.id AND jel.supplier_id=je.supplier_id
                      JOIN chart_of_accounts coa ON coa.id=jel.account_id AND coa.supplier_id=je.supplier_id
                     WHERE je.supplier_id=? AND je.source_type='bank'
                       AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL
                     GROUP BY je.source_id
                    HAVING COUNT(DISTINCT jel.id)=2
               ) hp ON hp.source_id=bt.id
              WHERE bs.supplier_id=? AND bt.posted_at >= DATE_SUB(CURDATE(),INTERVAL " . self::HISTORY_MONTHS . " MONTH)
                AND COALESCE(bt.currency,bs.currency,'CZK')='CZK'"
        );
        $stmt->execute([$supplierId, $supplierId]);
        $this->transactions[$supplierId] = [];
        $this->byAccount[$supplierId] = [];
        $this->byDirection[$supplierId] = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $amount = (float) $row['amount'];
            if ($amount == 0.0) {
                continue;
            }
            $direction = $amount < 0 ? 'outgoing' : 'incoming';
            $index = count($this->transactions[$supplierId]);
            $this->transactions[$supplierId][] = [
                'id' => (int) $row['id'],
                'date' => (string) $row['tx_date'],
                'amount' => $amount,
                'debit' => $row['debit_code'] === null ? null : (string) $row['debit_code'],
                'credit' => $row['credit_code'] === null ? null : (string) $row['credit_code'],
                'posted' => (bool) $row['is_posted'],
                'open' => (bool) $row['open_period'],
                'match' => $this->ownAccount->withOwnAccount($supplierId, BankRuleMatcher::txFields($row), $row),
            ];
            $this->byDirection[$supplierId][$direction][] = $index;
            $canonical = AccountNumberNormalizer::canonical(self::nullable($row['counterparty_account'] ?? null));
            if ($canonical !== null) {
                $this->byAccount[$supplierId][$direction . '|' . $canonical][] = $index;
            }
        }
    }

    private static function nullable(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value === '' ? null : $value;
    }
}
