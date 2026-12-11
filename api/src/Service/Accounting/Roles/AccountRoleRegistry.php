<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Roles;

use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Logbook\Fuel\FuelKeywords;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;

/**
 * Jediný seznam rolí účtů, které aplikace vybírá podle pevného kódu analytiky ze šablony.
 *
 * Výchozí kódy se neopisují, berou se z míst, odkud je čte účtování: předvolby seederu
 * ({@see ChartOfAccountsSeeder::SEEDED_SETTINGS_CODES}, {@see ChartOfAccountsSeeder::seededPostingRuleOverrides()}),
 * fallbacky {@see PostingService} a výchozí kontace mezd ({@see PayrollAccountingDefaults}).
 * Globální `posting_rules` (migrace 1295, 1323) míří na tytéž analytiky.
 *
 * Mimo seznam zůstávají záměrně:
 * - `PayrollPostingAccountResolver::ANALYTIC_PREFERENCE` pro mzdové náklady a závazky
 *   (521.100, 331.100, 522.100, 366.100, 524.100): použijí se, jen když je firma má,
 *   a analytika mzdových nákladů nese ve všech osnovách tentýž obecný význam,
 * - účty modulu nemovitostí SVJ (379.9xx): modul si je zakládá a dokazuje sám,
 * - asistent nastavení účtování (`AccountingSetupAnalysisService`): analytiku navrhuje
 *   jen pod syntetikou bez analytik, takže převzatou osnovu nepoužije.
 *
 * Vzory názvů se porovnávají s názvem bez diakritiky malými písmeny
 * ({@see AccountRoleMeaning::normalize()}).
 */
final class AccountRoleRegistry
{
    public const FUEL = 'fuel';
    public const VEHICLE_REPAIR = 'vehicle_repair';
    public const VAT_INPUT = 'vat_input';
    public const VAT_OUTPUT = 'vat_output';
    public const VAT_SETTLEMENT = 'vat_settlement';
    public const OSS = 'oss';
    public const MATERIAL_RESIDUAL = 'material_residual';

    private const WHERE_SETTING = 'Účetní nastavení → Role účtů';
    private const WHERE_RULE = 'Účetní nastavení → Předkontace';
    private const WHERE_PAYROLL = 'Mzdy → Nastavení mezd → Předkontace mezd';

    /** @var array<string,AccountRole>|null */
    private static ?array $roles = null;

    /** @return array<string,AccountRole> */
    public static function all(): array
    {
        return self::$roles ??= self::build();
    }

    public static function get(string $key): ?AccountRole
    {
        return self::all()[$key] ?? null;
    }

    /** @return array<string,AccountRole> role nastavení účetnictví podle sloupce */
    public static function settings(): array
    {
        $out = [];
        foreach (self::all() as $role) {
            if ($role->kind === AccountRole::KIND_SETTING) {
                $out[(string) $role->setting] = $role;
            }
        }
        return $out;
    }

    /** @return array<string,AccountRole> */
    private static function build(): array
    {
        $seeded = ChartOfAccountsSeeder::seededPostingRuleOverrides();
        $settings = ChartOfAccountsSeeder::SEEDED_SETTINGS_CODES;
        $roles = [
            new AccountRole(self::FUEL, 'PHM', $settings['fuel_account_code'], AccountRole::KIND_SETTING, self::WHERE_SETTING,
                setting: 'fuel_account_code',
                requires: static fn (string $name): bool => FuelKeywords::isFuel($name)),
            new AccountRole(self::VEHICLE_REPAIR, 'Servis a opravy vozidel', $settings['vehicle_repair_account_code'], AccountRole::KIND_SETTING, self::WHERE_SETTING,
                setting: 'vehicle_repair_account_code',
                require: '/vozid|vozov|\bauto|dopravn/'),
            new AccountRole(self::VAT_INPUT, 'DPH na vstupu', PostingService::INPUT_VAT_ACCOUNT, AccountRole::KIND_RULE, self::WHERE_RULE,
                uses: [
                    ['key' => 'invoice.vat.input', 'side' => 'debit'],
                    ['key' => 'advance.paid.vatdocument', 'side' => 'debit', 'without_rate_rules' => true],
                ],
                own: '/\bvstup|narok|odpoc|prijat/',
                conflict: '/\bvystup|odvod|uskutecn/'),
            new AccountRole(self::VAT_OUTPUT, 'DPH na výstupu', PostingService::OUTPUT_VAT_ACCOUNT, AccountRole::KIND_RULE, self::WHERE_RULE,
                uses: [
                    ['key' => 'invoice.vat.output', 'side' => 'credit'],
                    ['key' => 'advance.received.vatdocument', 'side' => 'credit', 'without_rate_rules' => true],
                ],
                own: '/\bvystup|odvod|uskutecn|vydan/',
                conflict: '/\bvstup|narok|odpoc/'),
            new AccountRole(self::VAT_SETTLEMENT, 'Zúčtování DPH', PostingService::VAT_SETTLEMENT_ACCOUNT, AccountRole::KIND_RULE, self::WHERE_RULE,
                uses: [
                    ['key' => 'vat.clearing.output', 'side' => 'credit'],
                    ['key' => 'vat.clearing.input', 'side' => 'debit'],
                    ['key' => 'vat.payment', 'side' => 'debit'],
                    ['key' => 'vat.settlement.liability', 'side' => 'debit'],
                    ['key' => 'vat.settlement.excess', 'side' => 'credit'],
                ],
                own: '/zuct|vyrovn|odvod|platb|prizn|zavaz|pohled|vratk/',
                conflict: '/\bvstup|\bvystup|narok|odpoc/'),
            new AccountRole(self::OSS, 'DPH v režimu OSS', PostingService::OSS_OUTPUT_VAT_ACCOUNT, AccountRole::KIND_RULE, self::WHERE_RULE,
                uses: [
                    ['key' => 'oss.output.vat', 'side' => 'credit'],
                    ['key' => 'tax.oss.paid', 'side' => 'debit'],
                ],
                require: '/\boss\b|\bmoss\b|one.?stop|jednoho spravn|zvlastni rezim|clensk|\beu\b|jin\w* stat/'),
            new AccountRole(self::MATERIAL_RESIDUAL, 'Ostatní materiál a drobný majetek', $seeded['invoice.material.received'][0], AccountRole::KIND_RULE, self::WHERE_RULE,
                uses: [
                    ['key' => 'invoice.material.received', 'side' => 'debit'],
                    ['key' => 'invoice.small_asset.received', 'side' => 'debit'],
                ],
                require: '/materi|drob|spotreb|ostatn/'),
        ];
        $payroll = [
            'social_insurance_credit' => ['Sociální pojištění (závazek)', '/socia|\bcssz\b|\bossz\b|duchod|\bsp\b/', '/zdrav|\bzp\b|pojistovn|\bvzp\b/', null],
            'health_insurance_credit' => ['Zdravotní pojištění (závazek)', '/zdrav|\bzp\b|pojistovn|\bvzp\b/', '/socia|\bcssz\b|\bossz\b|duchod/', null],
            'income_tax_credit' => ['Záloha na daň ze závislé činnosti', '/zaloh/', '/srazk|silnic|nemovit|\bdph\b|pridan/', null],
            'withholding_tax_credit' => ['Srážková daň', '/srazk/', '/zaloh|silnic|nemovit|\bdph\b|pridan/', null],
            'other_deductions_credit' => ['Srážky ze mzdy', null, null, '/srazk|mzd|zamestn|exeku|insolv|obstav/'],
            'enforcement_deductions_credit' => ['Exekuční a insolvenční srážky', null, null, '/exeku|insolv|srazk|obstav|oddluz/'],
            'risky_savings_credit' => ['Spoření u rizikové práce', null, null, '/rizik|sporen|penzi/'],
            'accident_insurance_credit' => ['Zákonné pojištění odpovědnosti zaměstnavatele', null, null, '/urazov|odpovedn|pojist|kooperativ/'],
        ];
        foreach ($payroll as $key => [$label, $own, $conflict, $require]) {
            $roles[] = new AccountRole('payroll.' . $key, $label, (string) PayrollAccountingDefaults::defaultCode($key),
                AccountRole::KIND_PAYROLL, self::WHERE_PAYROLL,
                setting: $key . '_account', require: $require, own: $own, conflict: $conflict);
        }

        $out = [];
        foreach ($roles as $role) {
            $out[$role->key] = $role;
        }
        return $out;
    }
}
