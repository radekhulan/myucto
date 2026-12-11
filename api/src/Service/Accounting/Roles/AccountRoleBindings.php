<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Roles;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Vat\VatPostingAccounts;
use PDO;

/**
 * Na který účet role u firmy skutečně ukazuje a zda je to volba firmy.
 *
 * Čte stejné zdroje jako účtování: nastavení účetnictví, předkontace (firemní přebíjí
 * globální šablonu, bez obou platí konstanta v kódu) a nastavení mezd. Pracuje dávkou
 * nad více firmami: každá tabulka jedním dotazem po indexu `supplier_id`, osnova jen
 * pro kódy, na které role ukazují (unikátní index `supplier_id, account_code`).
 *
 * „Volba firmy" (`own`) je hodnota, kterou firma nastavila sama: jiný účet než výchozí
 * v nastavení, firemní předkontace odlišná od předvolby seederu, jiný účet v nastavení
 * mezd. Výchozí hodnotu nikdo nevybral, a proto ji převod smí opravit.
 */
final class AccountRoleBindings
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @return list<array<string,mixed>> vazby jedné firmy
     */
    public function forSupplier(int $supplierId): array
    {
        return $this->forSuppliers([$supplierId])[$supplierId] ?? [];
    }

    /**
     * @param list<int> $supplierIds
     * @return array<int,list<array{role:string,code:string,origin:string,own:bool,rule_key:?string,side:?string,account_name:?string,account_active:bool,opposite:bool}>>
     */
    public function forSuppliers(array $supplierIds): array
    {
        $supplierIds = array_values(array_unique(array_filter(array_map('intval', $supplierIds), static fn (int $id): bool => $id > 0)));
        if ($supplierIds === []) {
            return [];
        }
        $settings = $this->settings($supplierIds);
        $rules = $this->rules($supplierIds);
        $payroll = $this->payroll($supplierIds);
        $seeded = ChartOfAccountsSeeder::seededPostingRuleOverrides();

        $out = [];
        foreach ($supplierIds as $supplierId) {
            $out[$supplierId] = [];
            foreach (AccountRoleRegistry::all() as $role) {
                foreach ($this->bind($role, $settings[$supplierId] ?? null, $rules[$supplierId] ?? [], $payroll[$supplierId] ?? null, $seeded) as $binding) {
                    $out[$supplierId][] = $binding;
                }
            }
        }

        $accounts = $this->accounts($supplierIds, $out);
        foreach ($out as $supplierId => $bindings) {
            $kept = [];
            foreach ($bindings as $binding) {
                $account = $accounts[$supplierId][$binding['code']] ?? null;
                // Role na účtu, který firma v osnově nemá, se nepoužije (účtování spadne
                // na `unknown_account` nebo degraduje na syntetiku), význam nemá co posoudit.
                if ($account === null) {
                    continue;
                }
                $binding['account_name'] = (string) $account['name'];
                $binding['account_active'] = (bool) $account['is_active'];
                $kept[] = $binding;
            }
            $out[$supplierId] = $kept;
        }
        return $out;
    }

    /**
     * @param array<string,mixed>|null $settings
     * @param array<string,array<string,mixed>> $rules efektivní předkontace firmy
     * @param array<string,mixed>|null $payroll
     * @param array<string,array{0:string,1:string}> $seeded
     * @return list<array<string,mixed>>
     */
    private function bind(AccountRole $role, ?array $settings, array $rules, ?array $payroll, array $seeded): array
    {
        // Účet, který předkontace DPH po sazbách firmy používají pro OPAČNÝ směr daně: role
        // DPH na výstupu na účtu daně na vstupu je rozpor bez ohledu na název (Money S3
        // vede pod 343.200 vstup ve snížené sazbě, šablona výstup).
        $direction = $role->vatDirection();
        $opposite = $direction === null ? [] : array_flip(array_values(
            VatPostingAccounts::byRate($rules)[$direction === 'input' ? 'output' : 'input'],
        ));
        $binding = static fn (string $code, string $origin, bool $own, ?string $ruleKey = null, ?string $side = null): array => [
            'role' => $role->key, 'code' => $code, 'origin' => $origin, 'own' => $own,
            'rule_key' => $ruleKey, 'side' => $side, 'account_name' => null, 'account_active' => false,
            'opposite' => isset($opposite[$code]),
        ];
        if ($role->kind === AccountRole::KIND_SETTING) {
            $value = $settings[(string) $role->setting] ?? null;
            // NULL = role vypnutá, účet se odvodí postaru z druhu výdaje.
            return $value === null || $value === '' ? [] : [$binding((string) $value, 'setting', (string) $value !== $role->defaultCode)];
        }
        if ($role->kind === AccountRole::KIND_PAYROLL) {
            $value = trim((string) ($payroll[(string) $role->setting] ?? ''));
            return $value === ''
                ? [$binding($role->defaultCode, 'payroll_default', false)]
                : [$binding($value, 'payroll_setting', $value !== $role->defaultCode)];
        }

        $hasRateRules = $direction !== null && VatPostingAccounts::byRate($rules)[$direction] !== [];
        $out = [];
        $seen = [];
        foreach ($role->uses as $use) {
            if (($use['without_rate_rules'] ?? false) && $hasRateRules) {
                continue;
            }
            $rule = $rules[$use['key']] ?? null;
            $code = $rule === null ? $role->defaultCode : (string) ($rule[$use['side'] . '_account_code'] ?? '');
            if ($code === '') {
                continue;
            }
            $firm = $rule !== null && $rule['supplier_id'] !== null;
            $seededRule = $seeded[$use['key']] ?? null;
            $isSeeded = $firm && $seededRule !== null
                && [(string) $rule['debit_account_code'], (string) $rule['credit_account_code']] === $seededRule;
            $origin = $rule === null ? 'constant' : ($firm ? ($isSeeded ? 'seeded_rule' : 'firm_rule') : 'global_rule');
            $own = $firm && !$isSeeded;
            if (isset($seen[$code . '|' . (int) $own])) {
                continue;
            }
            $seen[$code . '|' . (int) $own] = true;
            $out[] = $binding($code, $origin, $own, $use['key'], $use['side']);
        }
        return $out;
    }

    /**
     * @param list<int> $supplierIds
     * @return array<int,array<string,mixed>>
     */
    private function settings(array $supplierIds): array
    {
        $columns = array_keys(AccountRoleRegistry::settings());
        if ($columns === [] || !$this->db->hasTable('accounting_supplier_settings')) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare('SELECT supplier_id, ' . implode(', ', $columns)
            . ' FROM accounting_supplier_settings WHERE supplier_id IN (' . self::placeholders($supplierIds) . ')');
        $stmt->execute($supplierIds);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['supplier_id']] = $row;
        }
        return $out;
    }

    /**
     * Efektivní předkontace stejně jako {@see \MyInvoice\Repository\PostingRuleRepository::effectiveMap()}:
     * globální první, firemní je přepíší, vyšší priorita vyhrává.
     *
     * @param list<int> $supplierIds
     * @return array<int,array<string,array<string,mixed>>>
     */
    private function rules(array $supplierIds): array
    {
        $keys = [];
        foreach (AccountRoleRegistry::all() as $role) {
            foreach ($role->uses as $use) {
                $keys[$use['key']] = true;
            }
        }
        $keys = array_keys($keys);
        $stmt = $this->db->pdo()->prepare(
            'SELECT supplier_id, rule_key, debit_account_code, credit_account_code
               FROM posting_rules
              WHERE is_active = 1 AND (supplier_id IS NULL OR supplier_id IN (' . self::placeholders($supplierIds) . '))
                AND (rule_key IN (' . self::placeholders($keys) . ") OR rule_key LIKE 'invoice.vat.%')
              ORDER BY (supplier_id IS NULL) DESC, priority ASC"
        );
        $stmt->execute([...$supplierIds, ...$keys]);
        $global = [];
        $firm = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['supplier_id'] = $row['supplier_id'] === null ? null : (int) $row['supplier_id'];
            if ($row['supplier_id'] === null) {
                $global[(string) $row['rule_key']] = $row;
            } else {
                $firm[$row['supplier_id']][(string) $row['rule_key']] = $row;
            }
        }
        $out = [];
        foreach ($supplierIds as $supplierId) {
            $out[$supplierId] = array_merge($global, $firm[$supplierId] ?? []);
        }
        return $out;
    }

    /**
     * @param list<int> $supplierIds
     * @return array<int,array<string,mixed>>
     */
    private function payroll(array $supplierIds): array
    {
        $columns = [];
        foreach (AccountRoleRegistry::all() as $role) {
            if ($role->kind === AccountRole::KIND_PAYROLL) {
                $columns[] = (string) $role->setting;
            }
        }
        if ($columns === [] || !$this->db->hasTable('payroll_employer_settings')) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare('SELECT supplier_id, ' . implode(', ', $columns)
            . ' FROM payroll_employer_settings WHERE supplier_id IN (' . self::placeholders($supplierIds) . ')');
        $stmt->execute($supplierIds);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['supplier_id']] = $row;
        }
        return $out;
    }

    /**
     * @param list<int> $supplierIds
     * @param array<int,list<array<string,mixed>>> $bindings
     * @return array<int,array<string,array<string,mixed>>>
     */
    private function accounts(array $supplierIds, array $bindings): array
    {
        $codes = [];
        foreach ($bindings as $list) {
            foreach ($list as $binding) {
                $codes[(string) $binding['code']] = true;
            }
        }
        if ($codes === []) {
            return [];
        }
        $codes = array_map('strval', array_keys($codes));
        $stmt = $this->db->pdo()->prepare(
            'SELECT supplier_id, account_code, name, is_active
               FROM chart_of_accounts
              WHERE supplier_id IN (' . self::placeholders($supplierIds) . ') AND account_code IN (' . self::placeholders($codes) . ')'
        );
        $stmt->execute([...$supplierIds, ...$codes]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['supplier_id']][(string) $row['account_code']] = $row;
        }
        return $out;
    }

    /** @param list<int|string> $values */
    private static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
