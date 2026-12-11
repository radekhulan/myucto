<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting;

use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Roles\AccountRole;
use MyInvoice\Service\Accounting\Roles\AccountRoleMeaning;
use MyInvoice\Service\Accounting\Roles\AccountRoleRegistry;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountRoleMeaningTest extends TestCase
{
    /** @return iterable<string,array{string,string,string,string}> */
    public static function names(): iterable
    {
        yield 'PHM na drobném majetku z Money' => [AccountRoleRegistry::FUEL, '501.100', 'Drobný hmotný majetek', AccountRoleMeaning::CONFLICT];
        yield 'PHM pod vlastním názvem' => [AccountRoleRegistry::FUEL, '501.600', 'Pohonné hmoty', AccountRoleMeaning::CONSISTENT];
        yield 'nafta' => [AccountRoleRegistry::FUEL, '501.110', 'Nafta - nákladní auta', AccountRoleMeaning::CONSISTENT];
        yield 'servis jiných oprav' => [AccountRoleRegistry::VEHICLE_REPAIR, '511.100', 'Opravy a udržování - ostatní', AccountRoleMeaning::CONFLICT];
        yield 'servis aut' => [AccountRoleRegistry::VEHICLE_REPAIR, '511.200', 'Opravy automobilů', AccountRoleMeaning::CONSISTENT];
        yield 'výstup na vstupu snížené sazby' => [AccountRoleRegistry::VAT_OUTPUT, '343.200', 'DPH vstup snížená sazba', AccountRoleMeaning::CONFLICT];
        yield 'výstup na výstupu' => [AccountRoleRegistry::VAT_OUTPUT, '343.500', 'DPH výstup základní sazba', AccountRoleMeaning::CONSISTENT];
        yield 'výstup na neurčitém DPH' => [AccountRoleRegistry::VAT_OUTPUT, '343.200', 'Daň z přidané hodnoty', AccountRoleMeaning::UNKNOWN];
        yield 'vstup na vstupu' => [AccountRoleRegistry::VAT_INPUT, '343.100', 'DPH vstup základní sazba', AccountRoleMeaning::CONSISTENT];
        yield 'vstup na výstupu' => [AccountRoleRegistry::VAT_INPUT, '343.100', 'DPH na výstupu', AccountRoleMeaning::CONFLICT];
        yield 'zúčtování na vstupu' => [AccountRoleRegistry::VAT_SETTLEMENT, '343.900', 'DPH vstup 15 %', AccountRoleMeaning::CONFLICT];
        yield 'OSS na dani z nemovitostí' => [AccountRoleRegistry::OSS, '345.100', 'Daň z nabytí nemovitých věcí', AccountRoleMeaning::CONFLICT];
        yield 'OSS pod svým názvem' => [AccountRoleRegistry::OSS, '345.300', 'DPH OSS - jiné členské státy', AccountRoleMeaning::CONSISTENT];
        yield 'sociální na zdravotním' => ['payroll.social_insurance_credit', '336.100', 'Zúčtování se zdravotními pojišťovnami', AccountRoleMeaning::CONFLICT];
        yield 'zdravotní na sociálním' => ['payroll.health_insurance_credit', '336.200', 'Sociální zabezpečení', AccountRoleMeaning::CONFLICT];
        yield 'sociální i zdravotní v jednom názvu' => ['payroll.social_insurance_credit', '336.100', 'Sociální a zdravotní pojištění', AccountRoleMeaning::CONSISTENT];
        yield 'srážky ze mzdy na cizím dluhu' => ['payroll.other_deductions_credit', '379.100', 'Jiné dluhy - půjčka', AccountRoleMeaning::CONFLICT];
        yield 'pojištění odpovědnosti na cizím dluhu' => ['payroll.accident_insurance_credit', '379.400', 'Jiné dluhy - půjčka', AccountRoleMeaning::CONFLICT];
        yield 'záloha na srážkové dani' => ['payroll.income_tax_credit', '342.100', 'Srážková daň ze závislé činnosti', AccountRoleMeaning::CONFLICT];
        yield 'prázdný název' => [AccountRoleRegistry::OSS, '345.100', '', AccountRoleMeaning::UNKNOWN];
    }

    #[DataProvider('names')]
    public function testVerdict(string $role, string $code, string $name, string $expected): void
    {
        $definition = AccountRoleRegistry::get($role);
        self::assertNotNull($definition);
        self::assertSame($expected, AccountRoleMeaning::verdict($definition, $code, $name));
    }

    /** Šablona roli zavedla: její název u výchozího účtu odpovídá vždy, žádná role nesmí hlásit falešný poplach. */
    public function testTemplateNamesNeverConflict(): void
    {
        $template = [];
        foreach (\MyInvoice\Service\Accounting\ChartOfAccountsTemplate::ACCOUNTS as $account) {
            $template[$account['code']] = $account['name'];
        }
        foreach (AccountRoleRegistry::all() as $role) {
            self::assertArrayHasKey($role->defaultCode, $template, $role->key . ': výchozí účet role musí být v šabloně');
            self::assertSame(AccountRoleMeaning::CONSISTENT, AccountRoleMeaning::verdict($role, $role->defaultCode, $template[$role->defaultCode]), $role->key);
        }
    }

    /** Registr nečte vlastní kopie výchozích účtů: bere je z míst, odkud je čte účtování. */
    public function testDefaultsComeFromPostingSources(): void
    {
        $roles = AccountRoleRegistry::all();
        self::assertSame(ChartOfAccountsSeeder::SEEDED_SETTINGS_CODES['fuel_account_code'], $roles[AccountRoleRegistry::FUEL]->defaultCode);
        self::assertSame(ChartOfAccountsSeeder::SEEDED_SETTINGS_CODES['vehicle_repair_account_code'], $roles[AccountRoleRegistry::VEHICLE_REPAIR]->defaultCode);
        self::assertSame(PostingService::OUTPUT_VAT_ACCOUNT, $roles[AccountRoleRegistry::VAT_OUTPUT]->defaultCode);
        self::assertSame(PostingService::OSS_OUTPUT_VAT_ACCOUNT, $roles[AccountRoleRegistry::OSS]->defaultCode);
        foreach ($roles as $role) {
            if ($role->kind === AccountRole::KIND_PAYROLL) {
                self::assertSame(PayrollAccountingDefaults::defaultCode(substr($role->key, strlen('payroll.'))), $role->defaultCode);
            }
        }
        self::assertSame(array_keys(ChartOfAccountsSeeder::SEEDED_SETTINGS_CODES), array_keys(AccountRoleRegistry::settings()),
            'každá předvolba seederu v nastavení je role');
    }
}
