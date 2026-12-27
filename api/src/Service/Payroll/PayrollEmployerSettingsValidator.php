<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Codebook\HealthInsurers;
use MyInvoice\Service\Payroll\Calculation\PayrollWageRounding;
use MyInvoice\Service\Payroll\Posting\PayrollPostingAccountPolicy;
use MyInvoice\Service\Payroll\Submission\CsszEmployerVariableSymbol;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollCsszDistrictCodebook;

final class PayrollEmployerSettingsValidator
{
    /**
     * Kód pracoviště ČSSZ (OSSZ/PSSZ/MSSZ Brno) je trojmístný — datový slovník
     * JMHZ 1.4.1.6 váže atribut 10004 na číselník okresů, kde má všech 89
     * položek právě tři číslice. Délkový limit 16 sám o sobě propouštěl cokoliv
     * až do zákonného podání i do platebních příkazů.
     */
    /** Zaúčtování mzdového předpisu: souhrnně za firmu a středisko, nebo po zaměstnancích. */
    public const POSTING_GRANULARITIES = ['summary', 'employee'];

    private const SOCIAL_SECURITY_OFFICE_CODE_PATTERN = '/^[0-9]{3}$/';

    /**
     * Testovací VS ČSSZ má stejný tvar jako ostrý (JMHZ 1.4.1.6, atribut
     * 10002), ale na rozdíl od něj je přímo zapisovatelný přes tento
     * formulář — nemá účinnou historii, ČSSZ ho přiděluje jednou k sandboxu.
     */
    private const TEST_VARIABLE_SYMBOL_PATTERN = '/^[0-9]{1,10}$/';

    private const OPTIONAL_FIELDS = [
        'employer_registration_number' => 32,
        'social_security_office_code' => 16,
        'default_health_insurer_code' => 8,
        'payroll_contact_name' => 190,
        'payroll_contact_email' => 190,
        'payroll_contact_phone' => 40,
    ];

    /**
     * Předkontace, u kterých nestačí TYP účtu.
     *
     * Typ „expense“ propustí i 524 do nákladu hrubé mzdy nebo 521 do pojistného
     * zaměstnavatele. Zápis by prošel, jenže reconciliace účetního můstku pak
     * nedokáže kategorie rozlišit a firmě trvale končí chybou
     * „Nákladový účet hrubé mzdy … je kolizní s jinou mzdovou kategorií“ (HTTP
     * 422) — tedy až ve chvíli, kdy je mzda dávno zaúčtovaná. Rezervované
     * prefixy proto hlídá už ukládání nastavení.
     *
     * @var array<string,'gross_cost'|'employer_insurance_cost'>
     */
    private const RESERVED_PREFIX_GUARD = [
        'employment_gross_debit' => 'gross_cost',
        'partner_gross_debit' => 'gross_cost',
        'statutory_gross_debit' => 'gross_cost',
        'employer_insurance_debit' => 'employer_insurance_cost',
    ];

    public function __construct(
        private readonly ChartOfAccountsRepository $accounts,
        private readonly ?AccountingFrameworkService $frameworks = null,
    ) {}

    /**
     * Kód OSSZ po ořezání mezer; totéž pravidlo platí pro převzetí z Nastavení
     * firmy. Musí to být kód z číselníku okresů ČSSZ (C_COKR) - jiný kód
     * ČSSZ v `employee/@dep` odmítne.
     */
    public static function isValidSocialSecurityOfficeCode(string $code): bool
    {
        return preg_match(self::SOCIAL_SECURITY_OFFICE_CODE_PATTERN, $code) === 1
            && PayrollCsszDistrictCodebook::contains($code);
    }

    /**
     * @param array<string,mixed> $input
     * @return array{
     *   default_office_code:string,
     *   employer_registration_number:?string,
     *   social_security_office_code:?string,
     *   default_health_insurer_code:?string,
     *   payroll_contact_name:?string,
     *   payroll_contact_email:?string,
     *   payroll_contact_phone:?string,
     *   wage_rounding:?string,
     *   posting_granularity:?string,
     *   accounts:?array<string,string>,
     *   offices:list<array{
     *     code:string,
     *     name:string,
     *     social_security_variable_symbol:?string,
     *     social_security_variable_symbol_provided:bool,
     *     test_social_security_variable_symbol:?string,
     *     is_active:bool
     *   }>
     * }
     */
    public function validate(int $supplierId, array $input, bool $postingRequired = true): array
    {
        $normalized = [];
        foreach (self::OPTIONAL_FIELDS as $field => $maxLength) {
            $value = trim((string) ($input[$field] ?? ''));
            if (mb_strlen($value) > $maxLength) {
                throw new \InvalidArgumentException("Pole {$field} je příliš dlouhé.");
            }
            $normalized[$field] = $value === '' ? null : $value;
        }
        if ($normalized['payroll_contact_email'] !== null
            && filter_var($normalized['payroll_contact_email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('E-mailový kontakt mzdové účtárny není platný.');
        }
        if ($normalized['social_security_office_code'] !== null
            && !self::isValidSocialSecurityOfficeCode($normalized['social_security_office_code'])) {
            throw new \InvalidArgumentException(
                'Kód správy sociálního zabezpečení musí být trojmístné číslo z číselníku '
                . 'okresních správ ČSSZ, například 110 pro Prahu 10. Kód najdete na potvrzení o '
                . 'registraci zaměstnavatele u ČSSZ. Pole můžete nechat prázdné.',
            );
        }
        // Výchozí pojišťovna zůstává nepovinná (prázdné = nenastaveno), ale
        // je-li zadaná, musí být z číselníku — délkový limit sám o sobě
        // propustil libovolný osmiznakový nesmysl.
        if ($normalized['default_health_insurer_code'] !== null
            && !HealthInsurers::isValid($normalized['default_health_insurer_code'])) {
            throw new \InvalidArgumentException(
                HealthInsurers::invalidCodeMessage($normalized['default_health_insurer_code']),
            );
        }

        // Chybějící volba nemění uloženou: starší klient ji neposílá.
        $rounding = $input['wage_rounding'] ?? null;
        if ($rounding !== null && PayrollWageRounding::tryFrom((string) $rounding) === null) {
            throw new \InvalidArgumentException('Zaokrouhlení mzdy musí být ceil nebo half_up.');
        }
        $normalized['wage_rounding'] = $rounding === null ? null : (string) $rounding;

        if (array_key_exists('meal_minimum_work_minutes', $input)) {
            $minimum = $input['meal_minimum_work_minutes'];
            if ($minimum !== null && (!is_int($minimum) || $minimum < 180 || $minimum > 1440)) {
                throw new \InvalidArgumentException('Firemní minimum pro stravování musí být 180 až 1440 celých minut.');
            }
            $normalized['meal_minimum_work_minutes'] = $minimum;
        }

        // Zaúčtování předpisu souhrnně, nebo po zaměstnancích; chybějící volba
        // nemění uloženou stejně jako u zaokrouhlení.
        $granularity = $postingRequired ? ($input['posting_granularity'] ?? null) : null;
        if ($granularity !== null && !in_array($granularity, self::POSTING_GRANULARITIES, true)) {
            throw new \InvalidArgumentException('Zaúčtování mezd musí být summary nebo employee.');
        }
        $normalized['posting_granularity'] = $granularity;

        $offices = $this->offices($input['offices'] ?? null);
        $defaultOfficeCode = strtoupper(trim((string) ($input['default_office_code'] ?? '')));
        $activeByCode = array_column($offices, 'is_active', 'code');
        if (!isset($activeByCode[$defaultOfficeCode]) || $activeByCode[$defaultOfficeCode] !== true) {
            throw new \InvalidArgumentException('Výchozí mzdová účtárna musí existovat a být aktivní.');
        }

        $normalized['default_office_code'] = $defaultOfficeCode;
        $normalized['offices'] = $offices;
        $normalized['accounts'] = $postingRequired ? $this->accountCodes($supplierId, $input['accounts'] ?? null) : null;

        return $normalized;
    }

    /**
     * @return list<array{
     *   code:string,
     *   name:string,
     *   social_security_variable_symbol:?string,
     *   social_security_variable_symbol_provided:bool,
     *   test_social_security_variable_symbol:?string,
     *   is_active:bool
     * }>
     */
    private function offices(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            throw new \InvalidArgumentException('Je nutné zadat alespoň jednu mzdovou účtárnu.');
        }

        $offices = [];
        $seen = [];
        $hasActive = false;
        foreach ($value as $office) {
            if (!is_array($office)) {
                throw new \InvalidArgumentException('Mzdová účtárna nemá platný formát.');
            }
            $code = strtoupper(trim((string) ($office['code'] ?? '')));
            $name = trim((string) ($office['name'] ?? ''));
            if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,31}$/', $code)) {
                throw new \InvalidArgumentException('Kód mzdové účtárny není platný.');
            }
            if ($name === '' || mb_strlen($name) > 190) {
                throw new \InvalidArgumentException('Název mzdové účtárny není platný.');
            }
            if (!is_bool($office['is_active'] ?? null)) {
                throw new \InvalidArgumentException('Příznak aktivity mzdové účtárny musí být boolean.');
            }
            if (isset($seen[$code])) {
                throw new \InvalidArgumentException('Kódy mzdových účtáren se nesmí opakovat.');
            }
            $socialVariableSymbolProvided = array_key_exists(
                'social_security_variable_symbol',
                $office,
            );
            $socialVariableSymbol = trim(
                (string) ($office['social_security_variable_symbol'] ?? '')
            );
            if ($socialVariableSymbolProvided && $socialVariableSymbol !== '') {
                throw new \InvalidArgumentException(
                    'VS ČSSZ spravujte přes účinnou historii registrace mzdové účtárny.'
                );
            }
            $testVariableSymbol = trim(
                (string) ($office['test_social_security_variable_symbol'] ?? '')
            );
            if ($testVariableSymbol !== ''
                && preg_match(self::TEST_VARIABLE_SYMBOL_PATTERN, $testVariableSymbol) !== 1) {
                throw new \InvalidArgumentException(
                    'Testovací VS ČSSZ musí být číslo o délce 1 až 10 znaků.'
                );
            }
            $seen[$code] = true;
            $hasActive = $hasActive || $office['is_active'];
            $offices[] = [
                'code' => $code,
                'name' => $name,
                'social_security_variable_symbol' =>
                    $socialVariableSymbol === '' ? null : $socialVariableSymbol,
                'social_security_variable_symbol_provided' =>
                    $socialVariableSymbolProvided,
                'test_social_security_variable_symbol' =>
                    $testVariableSymbol === '' ? null : $testVariableSymbol,
                'is_active' => $office['is_active'],
            ];
        }
        if (!$hasActive) {
            throw new \InvalidArgumentException('Alespoň jedna mzdová účtárna musí být aktivní.');
        }

        return $offices;
    }

    /**
     * Testovací VS, který se uložením MĚNÍ nebo zakládá, musí projít stejnou
     * kontrolou ČSSZ jako při podání (v testovacím prostředí jde do registrací
     * i JMHZ místo ostrého). Hodnotu beze změny nechává být: existující
     * instalace mají zástupné symboly a uložení jiného pole účtárny kvůli nim
     * selhat nesmí.
     *
     * @param list<array{code:string,test_social_security_variable_symbol:?string}> $offices
     * @param list<array<string,mixed>> $storedOffices
     */
    public function assertChangedTestVariableSymbols(array $offices, array $storedOffices): void
    {
        $stored = [];
        foreach ($storedOffices as $office) {
            $stored[strtoupper((string) ($office['code'] ?? ''))] =
                trim((string) ($office['test_social_security_variable_symbol'] ?? ''));
        }
        foreach ($offices as $office) {
            $symbol = $office['test_social_security_variable_symbol'];
            if ($symbol === null || ($stored[$office['code']] ?? null) === $symbol) {
                continue;
            }
            $reason = CsszEmployerVariableSymbol::invalidReason($symbol);
            if ($reason !== null) {
                throw new PayrollOfficeVariableSymbolInvalidException(
                    $office['code'],
                    'test_social_security_variable_symbol',
                    $reason,
                    "Testovací VS ČSSZ účtárny {$office['code']} ({$symbol}) není platný: "
                        . "{$reason}. ČSSZ by podání odmítla. Opište symbol přesně "
                        . 'z oznámení ČSSZ.',
                );
            }
        }
    }

    /** @return array<string,string> */
    private function accountCodes(int $supplierId, mixed $value): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException('Chybí nastavení účetních kontací.');
        }
        $available = $this->accounts->codeToIdMap($supplierId);
        $framework = $this->frameworks?->forDate($supplierId, date('Y-m-d')) ?? AccountingFrameworkService::CZ_500;
        $defaults = PayrollAccountingDefaults::codes($framework);
        $result = [];
        foreach (PayrollAccountingDefaults::ACCOUNTS as $key => $definition) {
            $insuranceDetail = PayrollAccountingDefaults::isInsuranceDetail($key);
            if ($insuranceDetail && !array_key_exists($key, $value)) {
                continue;
            }
            if ($insuranceDetail && isset($value[$key]) && !is_string($value[$key])) {
                throw new \InvalidArgumentException("Účet {$key} nemá platný kód.");
            }
            $default = $defaults[$key] ?? $definition['code'];
            $code = trim((string) ($value[$key] ?? ''));
            // Předkontace, které do sady přibyly později, starší klient
            // neposílá. Doplní se výchozím účtem ze směrné osnovy — jinak by
            // přidání nové předkontace znemožnilo uložit nastavení mezd.
            // Předkontaci, kterou smí firma nechat nenastavenou, nevynucujeme:
            // prázdná hodnota znamená „účtovat jako dřív" (viz
            // PayrollAccountingDefaults::NULLABLE_ACCOUNTS). Výchozí účet se
            // doplní jen klientovi, který klíč vůbec neposlal — a jen když ho
            // firma v osnově má.
            // Předkontaci, která by stávající firmě změnila zápis (odměna
            // jednatele bez podílu), nezapne klient, který ji neposlal.
            if ($code === ''
                && PayrollAccountingDefaults::isExplicitOnly($key)
                && !array_key_exists($key, $value)
            ) {
                $result[$key] = '';
                continue;
            }
            if ($code === ''
                && PayrollAccountingDefaults::isNullable($key)
                && (array_key_exists($key, $value)
                    || ($available[$default]['is_active'] ?? false) !== true)
            ) {
                $result[$key] = '';
                continue;
            }
            if ($code === '' && PayrollAccountingDefaults::isOptional($key)) {
                $code = $default;
                // Výchozí účet už nemusí být SYNTETIKA: od Ú-08 (336.100/336.200)
                // a Ú-13 (342.100/342.200) je analytický. Firma, která analytiku
                // v osnově nemá, by na doplněné hodnotě spadla na
                // „Účet 342.200 neexistuje" — a nemohla by uložit nastavení mezd
                // jen proto, že přibyla nová předkontace, kterou její klient
                // vůbec neposílá. Degraduje se proto na svou syntetiku, tedy na
                // přesně dosavadní stav. Zrcadlo
                // {@see \MyInvoice\Repository\Payroll\PayrollEmployerSettingsRepository}.
                $synthetic = substr($code, 0, 3);
                if ($synthetic !== $code
                    && ($available[$code]['is_active'] ?? false) !== true
                ) {
                    $code = $synthetic;
                }
            }
            // Analytika je až 13 znaků za syntetikou, stejně jako
            // PayrollAccountCode::isValid() a zbytek mzdového modulu. Kratší
            // limit {0,7} tady odmítal kódy, které jinde procházejí.
            if (!preg_match('/^[0-9]{3}[.A-Z0-9]{0,13}$/D', $code)) {
                throw new \InvalidArgumentException("Účet {$key} nemá platný kód.");
            }
            $account = $available[$code] ?? null;
            if ($account === null || !$account['is_active']) {
                throw new \InvalidArgumentException("Účet {$code} neexistuje nebo není aktivní.");
            }
            if ($account['account_type'] !== $definition['type']) {
                throw new \InvalidArgumentException(
                    "Účet {$code} nemá očekávaný typ {$definition['type']}."
                );
            }
            if ($insuranceDetail && !str_starts_with($code, $definition['code'])) {
                throw new \InvalidArgumentException(
                    "Účet {$code} musí být účet {$definition['code']} nebo jeho analytika."
                );
            }
            try {
                match (self::RESERVED_PREFIX_GUARD[$key] ?? null) {
                    'gross_cost' => PayrollPostingAccountPolicy
                        ::assertGrossCostAccountIsUnambiguous($code),
                    'employer_insurance_cost' => PayrollPostingAccountPolicy
                        ::assertEmployerInsuranceCostAccountIsUnambiguous($code),
                    default => null,
                };
            } catch (\DomainException $exception) {
                // Vadné nastavení je chyba VSTUPU (422), ne pád serveru.
                throw new \InvalidArgumentException(
                    $exception->getMessage(),
                    previous: $exception,
                );
            }
            $result[$key] = $code;
        }

        return $result;
    }
}
