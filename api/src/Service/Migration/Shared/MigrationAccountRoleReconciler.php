<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Shared;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Roles\AccountRole;
use MyInvoice\Service\Accounting\Roles\AccountRoleBindings;
use MyInvoice\Service\Accounting\Roles\AccountRoleMeaning;
use MyInvoice\Service\Accounting\Roles\AccountRoleRegistry;
use MyInvoice\Service\Accounting\Vat\VatPostingAccounts;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;

/**
 * Role účtů po převodu osnovy (Money S3, POHODA, PREMIER).
 *
 * Firma má osnovu ze šablony MyÚčta a převod pod ni doplní účty zdroje. Šablona ale
 * některé analytiky používá podle čísla v pevné roli ({@see AccountRoleRegistry}) a zdroj
 * pod stejným číslem vede často něco jiného (501.100 PHM vs. drobný majetek, 336.100
 * sociální vs. zdravotní). Bez zásahu by aplikace od prvního nového dokladu účtovala na
 * účet s cizím významem, a to potichu.
 *
 * Pravidlo pro každou roli, jejíž výchozí analytiku má i zdroj:
 * 1. Význam posuzuje název účtu VE ZDROJI ({@see AccountRoleMeaning}), u DPH navíc
 *    převzaté předkontace po sazbách: účet daně na vstupu v roli DPH na výstupu (a naopak)
 *    je rozpor i bez názvu. Odpovídá-li význam, nebo nejde-li posoudit, nic se neděje.
 * 2. Volba firmy (jiný než výchozí účet, vlastní předkontace) se nemění, i když
 *    neodpovídá: převod ji nezakládal, rozhodla o ní účetní.
 * 3. Cíl přesměrování musí doložit zdroj, nikdy se nevymýšlí. U DPH je to jediný účet
 *    firemních předkontací po sazbách, jinak jediný účet téže syntetiky, jehož název ve
 *    zdroji význam role nese (501.600 „Pohonné hmoty"). Účet musí být v osnově firmy
 *    aktivní analytikou. Víc kandidátů = bez cíle.
 * 4. S cílem: nastavení se přepne, předkontace dostane firemní přepis. Bez cíle se
 *    nastavení vypne (NULL = účet postaru z druhu výdaje); předkontaci ani mzdy převod
 *    vypnout neumí, takže zůstane jen varování. Mzdové předkontace se zapisují jen přes
 *    validátor nastavení mezd ({@see \MyInvoice\Service\Payroll\Migration\PayrollPostingMapApplyService}),
 *    proto u nich převod jen radí.
 * 5. Vždy varování v protokolu s cestou v UI, kde se role nastaví.
 *
 * Opakovaný převod je idempotentní: přesměrovaná nebo vypnutá role už na výchozím účtu
 * není, firemní předkontace je volbou firmy.
 */
final class MigrationAccountRoleReconciler
{
    public const CODE = 'account_role_mismatch';

    public function __construct(
        private readonly Connection $db,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly PostingRuleRepository $rules,
    ) {}

    /**
     * @param array<string,string> $sourceNames kód účtu ve tvaru MyÚčta (`501.100`) => název ve zdroji
     * @return list<array{role:string,code:string,action:string,target:?string}>
     */
    public function reconcile(int $supplierId, array $sourceNames, ImportProtocol $protocol, string $step, string $sourceLabel): array
    {
        $bindings = (new AccountRoleBindings($this->db))->forSupplier($supplierId);
        if ($bindings === []) {
            return [];
        }
        $chart = [];
        foreach ($this->accounts->listForTenant($supplierId, true) as $row) {
            $chart[(string) $row['account_code']] = $row;
        }
        $effective = $this->rules->effectiveMap($supplierId);

        $byRole = [];
        foreach ($bindings as $binding) {
            $byRole[$binding['role']][] = $binding;
        }
        $result = [];
        foreach ($byRole as $roleKey => $list) {
            $role = AccountRoleRegistry::get($roleKey);
            if ($role === null) {
                continue;
            }
            $affected = array_values(array_filter($list, static fn (array $b): bool => $b['code'] === $role->defaultCode && !$b['own']));
            $sourceName = $sourceNames[$role->defaultCode] ?? null;
            $opposite = array_filter($affected, static fn (array $b): bool => $b['opposite']) !== [];
            if ($affected === [] || ($sourceName === null && !$opposite)
                || (!$opposite && AccountRoleMeaning::verdict($role, $role->defaultCode, $sourceName) !== AccountRoleMeaning::CONFLICT)) {
                continue;
            }
            $target = $this->evidence($role, $sourceNames, $chart, $effective);
            $action = match ($role->kind) {
                AccountRole::KIND_SETTING => $this->applySetting($supplierId, $role, $target),
                AccountRole::KIND_RULE => $target !== null ? $this->applyRules($supplierId, $role, $effective, $target, $sourceLabel) : 'warned',
                default => 'warned',
            };
            $protocol->warn($step, self::CODE, self::message($role, $sourceName, $opposite, $sourceLabel, $action, $target, $target === null ? null : ($sourceNames[$target] ?? (string) ($chart[$target]['name'] ?? ''))), [
                'role' => $role->key, 'account' => $role->defaultCode, 'source_name' => $sourceName,
                'action' => $action, 'target' => $target,
            ]);
            $protocol->count($step, 'account_roles_' . $action);
            $result[] = ['role' => $role->key, 'code' => $role->defaultCode, 'action' => $action, 'target' => $target];
        }
        return $result;
    }

    /**
     * @param array<string,string> $sourceNames
     * @param array<string,array<string,mixed>> $chart
     * @param array<string,array<string,mixed>> $effective
     */
    private function evidence(AccountRole $role, array $sourceNames, array $chart, array $effective): ?string
    {
        $usable = static fn (string $code): bool => $code !== $role->defaultCode && isset($chart[$code])
            && !empty($chart[$code]['is_active']) && empty($chart[$code]['is_synthetic']);

        $direction = $role->vatDirection();
        if ($direction !== null) {
            $firmRates = [];
            foreach ($effective as $key => $rule) {
                $parsed = VatPostingAccounts::parseRateRule((string) $key);
                $code = $parsed !== null && $parsed[0] === $direction && $rule['supplier_id'] !== null
                    ? VatPostingAccounts::ruleCode($effective, (string) $key, VatPostingAccounts::SIDES[$direction]) : null;
                if ($code !== null) {
                    $firmRates[$code] = true;
                }
            }
            if (count($firmRates) === 1) {
                $code = (string) array_key_first($firmRates);
                $name = $sourceNames[$code] ?? (string) ($chart[$code]['name'] ?? '');
                if ($usable($code) && AccountRoleMeaning::verdict($role, $code, $name) !== AccountRoleMeaning::CONFLICT) {
                    return $code;
                }
            }
        }

        $candidates = [];
        foreach ($sourceNames as $code => $name) {
            $code = (string) $code;
            if (str_starts_with($code, $role->synthetic() . '.') && $usable($code) && AccountRoleMeaning::supports($role, $code, $name)) {
                $candidates[] = $code;
            }
        }
        return count($candidates) === 1 ? $candidates[0] : null;
    }

    /** Přepne nebo vypne předvolbu nastavení, jen dokud v ní stojí výchozí účet. */
    private function applySetting(int $supplierId, AccountRole $role, ?string $target): string
    {
        $column = (string) $role->setting;
        $stmt = $this->db->pdo()->prepare("UPDATE accounting_supplier_settings SET {$column} = ? WHERE supplier_id = ? AND {$column} = ?");
        $stmt->execute([$target, $supplierId, $role->defaultCode]);
        return $target !== null ? 'redirected' : 'disabled';
    }

    /**
     * Firemní přepis každé předkontace role, která dosud ukazuje na výchozí účet: druhá
     * strana se převezme z dosavadního pravidla, aby se zápis změnil jen v účtu role.
     *
     * @param array<string,array<string,mixed>> $effective
     */
    private function applyRules(int $supplierId, AccountRole $role, array $effective, string $target, string $sourceLabel): string
    {
        $rows = [];
        foreach ($role->uses as $use) {
            $rule = $effective[$use['key']] ?? null;
            $current = $rule === null ? $role->defaultCode : (string) ($rule[$use['side'] . '_account_code'] ?? '');
            $seeded = ChartOfAccountsSeeder::seededPostingRuleOverrides()[$use['key']] ?? null;
            $ownRule = $rule !== null && $rule['supplier_id'] !== null
                && [(string) $rule['debit_account_code'], (string) $rule['credit_account_code']] !== $seeded;
            if ($current !== $role->defaultCode || $ownRule) {
                continue;
            }
            $rows[] = [
                'rule_key' => $use['key'],
                'debit_account_code' => $use['side'] === 'debit' ? $target : ($rule['debit_account_code'] ?? null),
                'credit_account_code' => $use['side'] === 'credit' ? $target : ($rule['credit_account_code'] ?? null),
                'description' => mb_substr($role->label . ' (převod z ' . $sourceLabel . ')', 0, 190),
            ];
        }
        $this->rules->upsertOverrides($supplierId, $rows);
        return 'redirected';
    }

    private static function message(AccountRole $role, ?string $sourceName, bool $opposite, string $sourceLabel, string $action, ?string $target, ?string $targetName): string
    {
        $head = "Role „{$role->label}\" ukazuje na účet {$role->defaultCode}, " . ($opposite
            ? 'který převzaté předkontace DPH používají pro opačný směr daně'
                . ($sourceName !== null ? " (v osnově {$sourceLabel} „{$sourceName}\")" : '') . '. '
            : "který v osnově {$sourceLabel} znamená „{$sourceName}\". ");
        return $head . match ($action) {
            'redirected' => "Převod ji přesměroval na účet {$target} („{$targetName}\"), který pro ni vede {$sourceLabel}. Ověřte to v {$role->where}.",
            'disabled' => "Převod roli vypnul, aplikace účet sama nepoužije. Nastavte správný účet v {$role->where}.",
            default => "Nastavte správný účet v {$role->where}."
                . ($target !== null ? " Ve zdroji jí odpovídá účet {$target} („{$targetName}\")." : ''),
        };
    }
}
