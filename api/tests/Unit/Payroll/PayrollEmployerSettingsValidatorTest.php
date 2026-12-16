<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll;

use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;
use MyInvoice\Service\Payroll\PayrollEmployerSettingsValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PayrollEmployerSettingsValidatorTest extends TestCase
{
    public function testAcceptsInsurerFromTheCodebook(): void
    {
        $result = $this->validator()->validate(1, $this->input('205'));

        self::assertSame('205', $result['default_health_insurer_code']);
    }

    public function testEmptyInsurerStaysUnset(): void
    {
        self::assertNull($this->validator()->validate(1, $this->input(''))['default_health_insurer_code']);
        self::assertNull($this->validator()->validate(1, $this->input(null))['default_health_insurer_code']);
    }

    public function testRejectsInsurerOutsideTheCodebook(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Kód zdravotní pojišťovny 999 neexistuje.');
        $this->validator()->validate(1, $this->input('999'));
    }

    public function testRejectsFreeTextThatOnlyFitsTheLengthLimit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('111 VZP');
        $this->validator()->validate(1, $this->input('ABCDEFGH'));
    }

    public function testAcceptsThreeDigitSocialSecurityOfficeCode(): void
    {
        $result = $this->validator()->validate(1, $this->input('205', '115'));

        self::assertSame('115', $result['social_security_office_code']);
    }

    public function testEmptySocialSecurityOfficeCodeStaysUnset(): void
    {
        self::assertNull(
            $this->validator()->validate(1, $this->input('205', ''))['social_security_office_code'],
        );
        self::assertNull(
            $this->validator()->validate(1, $this->input('205', null))['social_security_office_code'],
        );
    }

    public function testRejectsLegacyOfficeVariableSymbolWrite(): void
    {
        $input = $this->input('205');
        $input['offices'][0]['social_security_variable_symbol'] = '0012345678';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('VS ČSSZ spravujte přes účinnou historii registrace mzdové účtárny.');
        $this->validator()->validate(1, $input);
    }

    /**
     * Délkový limit 16 sám o sobě propouštěl „PSSZ" i „11" — obojí by skončilo
     * v podání na ČSSZ.
     */
    #[DataProvider('malformedSocialSecurityOfficeCodes')]
    public function testRejectsSocialSecurityOfficeCodeOfWrongShape(string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('musí být trojmístné číslo');
        $this->validator()->validate(1, $this->input('205', $code));
    }

    /**
     * N-2: testovací VS ČSSZ je na rozdíl od ostrého přímo zapisovatelný odsud
     * — nemá účinnou historii, je to pevný technický identifikátor sandboxu.
     */
    public function testAcceptsTestVariableSymbolWrite(): void
    {
        $input = $this->input('205');
        $input['offices'][0]['test_social_security_variable_symbol'] = '9988776655';

        $result = $this->validator()->validate(1, $input);

        self::assertSame('9988776655', $result['offices'][0]['test_social_security_variable_symbol']);
    }

    public function testEmptyTestVariableSymbolStaysUnset(): void
    {
        $result = $this->validator()->validate(1, $this->input('205'));

        self::assertNull($result['offices'][0]['test_social_security_variable_symbol']);
    }

    #[DataProvider('malformedTestVariableSymbols')]
    public function testRejectsMalformedTestVariableSymbol(string $symbol): void
    {
        $input = $this->input('205');
        $input['offices'][0]['test_social_security_variable_symbol'] = $symbol;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Testovací VS ČSSZ musí být číslo o délce 1 až 10 znaků.');
        $this->validator()->validate(1, $input);
    }

    /** @return array<string,array{string}> */
    public static function malformedTestVariableSymbols(): array
    {
        return [
            'písmena' => ['ABCDEFGHIJ'],
            'jedenáct číslic' => ['12345678901'],
            'mezera' => ['1 2'],
        ];
    }

    /**
     * Ú-12: typ účtu („expense") propustí do nákladu hrubé mzdy i 524. Zápis by
     * prošel, ale reconciliace by pak trvale končila chybou 422 — kontrola
     * rezervovaných prefixů proto patří už k uložení nastavení.
     */
    #[DataProvider('collidingGrossCostAccounts')]
    public function testRejectsGrossCostAccountReservedForAnotherCategory(
        string $key,
        string $code,
    ): void {
        $input = $this->input('205');
        $input['accounts'][$key] = $code;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('je kolizní s jinou mzdovou kategorií');
        $this->validator()->validate(1, $input);
    }

    /** @return array<string,array{string,string}> */
    public static function collidingGrossCostAccounts(): array
    {
        // Závazkové kolize (331, 342, 365) chytí už kontrola TYPU účtu. Sem
        // patří ty, které jí projdou: nákladový účet proti nákladovému.
        return [
            'hrubá mzda na účtu pojistného zaměstnavatele'
                => ['employment_gross_debit', '524'],
            'odměna společníka na účtu pojistného zaměstnavatele'
                => ['partner_gross_debit', '524'],
            'pojistné zaměstnavatele na účtu hrubé mzdy'
                => ['employer_insurance_debit', '521'],
            'pojistné zaměstnavatele na účtu odměny společníka'
                => ['employer_insurance_debit', '522'],
        ];
    }

    /** Výchozí sada zůstává platná — kontrola nesmí zabránit běžnému uložení. */
    public function testAcceptsDefaultAccountSet(): void
    {
        $accounts = $this->validator()->validate(1, $this->input('205'))['accounts'];

        self::assertSame('521', $accounts['employment_gross_debit']);
        self::assertSame('524', $accounts['employer_insurance_debit']);
    }

    /** @return array<string,array{string}> */
    public static function malformedSocialSecurityOfficeCodes(): array
    {
        return [
            'jedna číslice' => ['1'],
            'dvě číslice' => ['11'],
            'čtyři číslice' => ['1105'],
            'písmena' => ['PSSZ'],
            'číslice s písmenem' => ['11a'],
            'mezera uprostřed' => ['1 1'],
        ];
    }

    /**
     * Ú-13: starší klient klíč `withholding_tax_credit` vůbec neposílá a
     * výchozí účet 342.200 firma v osnově mít nemusí. Doplněná analytika by ji
     * odmítla („Účet 342.200 neexistuje") a firma by nemohla uložit nastavení
     * mezd jen proto, že přibyla nová předkontace — degraduje se proto na svou
     * syntetiku, tedy na přesně dosavadní stav.
     */
    public function testMissingOptionalAccountDegradesToItsSynthetic(): void
    {
        $input = $this->input('205');
        $input['accounts'] = array_map(
            static fn (string $code): string => substr($code, 0, 3),
            $input['accounts'],
        );
        unset($input['accounts']['withholding_tax_credit']);

        $result = $this->syntheticOnlyValidator()->validate(1, $input);

        self::assertSame('342', $result['accounts']['withholding_tax_credit']);
    }

    /**
     * Výnos z paušálu plátce mzdy smí zůstat nenastavený, když firma 648
     * v osnově nemá — jinak by kvůli nové předkontaci nešlo uložit nastavení.
     */
    public function testFeeRevenueAccountMayStayEmptyWithoutRevenueAccountInChart(): void
    {
        $accounts = $this->createStub(ChartOfAccountsRepository::class);
        $map = [];
        foreach (PayrollAccountingDefaults::ACCOUNTS as $key => $definition) {
            if ($key === 'enforcement_fee_revenue_credit') {
                continue;
            }
            $map[$definition['code']] = ['id' => 1, 'is_active' => true, 'account_type' => $definition['type']];
        }
        $accounts->method('codeToIdMap')->willReturn($map);
        $input = $this->input('111');
        $input['accounts']['enforcement_fee_revenue_credit'] = '';

        $result = (new PayrollEmployerSettingsValidator($accounts))->validate(1, $input);

        self::assertSame('', $result['accounts']['enforcement_fee_revenue_credit']);
    }

    public function testFeeRevenueAccountDefaultsOnlyForClientThatDoesNotSendIt(): void
    {
        $missing = $this->input('111');
        unset($missing['accounts']['enforcement_fee_revenue_credit']);
        self::assertSame(
            '648',
            $this->validator()->validate(1, $missing)['accounts']['enforcement_fee_revenue_credit'],
        );

        $cleared = $this->input('111');
        $cleared['accounts']['enforcement_fee_revenue_credit'] = '';
        self::assertSame(
            '',
            $this->validator()->validate(1, $cleared)['accounts']['enforcement_fee_revenue_credit'],
        );
    }

    public function testFeeRevenueAccountMustBeRevenueType(): void
    {
        $input = $this->input('111');
        $input['accounts']['enforcement_fee_revenue_credit'] = '379.200';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('očekávaný typ revenue');
        $this->validator()->validate(1, $input);
    }

    /** Osnova bez jediné analytiky — stav firmy založené před Ú-08 a Ú-13. */
    private function syntheticOnlyValidator(): PayrollEmployerSettingsValidator
    {
        $accounts = $this->createStub(ChartOfAccountsRepository::class);
        $map = [];
        foreach (PayrollAccountingDefaults::ACCOUNTS as $definition) {
            $map[substr($definition['code'], 0, 3)] = [
                'id' => 1,
                'is_active' => true,
                'account_type' => $definition['type'],
            ];
        }
        $accounts->method('codeToIdMap')->willReturn($map);

        return new PayrollEmployerSettingsValidator($accounts);
    }

    private function validator(): PayrollEmployerSettingsValidator
    {
        $accounts = $this->createStub(ChartOfAccountsRepository::class);
        $map = [];
        foreach (PayrollAccountingDefaults::ACCOUNTS as $definition) {
            $map[$definition['code']] = [
                'id' => 1,
                'is_active' => true,
                'account_type' => $definition['type'],
            ];
        }
        $accounts->method('codeToIdMap')->willReturn($map);

        return new PayrollEmployerSettingsValidator($accounts);
    }

    /** @return array<string,mixed> */
    public function testCompanyMealThresholdAcceptsFourHoursAndCanBeCleared(): void
    {
        $input = $this->input('111');
        self::assertArrayNotHasKey('meal_minimum_work_minutes', $this->validator()->validate(1, $input));
        self::assertSame(240, $this->validator()->validate(1, $input + ['meal_minimum_work_minutes' => 240])['meal_minimum_work_minutes']);
        self::assertNull($this->validator()->validate(1, $input + ['meal_minimum_work_minutes' => null])['meal_minimum_work_minutes']);

        $this->expectException(\InvalidArgumentException::class);
        $this->validator()->validate(1, $input + ['meal_minimum_work_minutes' => 179]);
    }

    private function input(?string $insurerCode, ?string $socialSecurityOfficeCode = '110'): array
    {
        return [
            'default_office_code' => 'MAIN',
            'employer_registration_number' => '12345678',
            'social_security_office_code' => $socialSecurityOfficeCode,
            'default_health_insurer_code' => $insurerCode,
            'payroll_contact_name' => 'Testovací účetní',
            'payroll_contact_email' => 'payroll@example.test',
            'payroll_contact_phone' => '+420 000 000 000',
            'offices' => [[
                'code' => 'MAIN',
                'name' => 'Hlavní účtárna',
                'social_security_variable_symbol' => null,
                'is_active' => true,
            ]],
            'accounts' => PayrollAccountingDefaults::codes(),
        ];
    }
}
