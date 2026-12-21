<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

/**
 * Pole rozhodnutí řádku J6, která pravidla výpočtu pro daný druh řádku, právní titul a postavení konceptu čtou
 * (NonprofitTaxRules, J6AuthoritativeCalculator::classifyDecision a classifySource). Editor konceptu podle něj
 * nabízí titul a skutková zjištění místo volných klíčů. Tituly bere z {@see NonprofitTaxRules::decisionTitles()}
 * (z téhož seznamu je kontroluje výpočet), názvy polí z {@see NonprofitTaxDecisionFields}.
 *
 * Povinnost polí popisuje schéma deklarativně vedle pravidel; shodu s pravidly hlídá NonprofitTaxDecisionSchemaTest:
 * vyplnění povinných polí projde, vynechání kteréhokoli skončí `nonprofit_tax_facts_incomplete` a pole mimo schéma
 * pravidla odmítnou nebo nezmění výsledek. Pravidla, která přidají nebo změní čtené pole, musí upravit i schéma.
 *
 * Tvar pole: `key`, `type` (`boolean`, `cents`, `text`, `enum` s `values`, `receipt` = odkaz na řádek přijetí),
 * `required`, volitelně `requires` (pole je povinné, jen když ostatní pole mají uvedené hodnoty; více klíčů = všechny),
 * `values` (jediné hodnoty, které pravidla přijmou) a `control` (`receipt`, `cohort`: vlastní ovládací prvek editoru).
 * Hodnota `null` v `requires` = pole není uvedené.
 * Klíč `requires` začínající `source.` je vlastnost řádku podkladu (např. `source.fund_release.mode`).
 * Klíč faktu s tečkou je vnořené pole (`receipt.regime` = `facts.receipt.regime`). `when` = seznam alternativ
 * `{requires, required}`: pole se nabízí, když platí aspoň jedna, a je povinné, když platí alternativa s `required: true`;
 * jinak se neuvádí (místo `requires`).
 * Pole nejvyšší úrovně navíc: `values_by` (`{"pole": {hodnota pole: [přípustné hodnoty]}}`, hodnota pole jako v JSON,
 * boolean `true`/`false`; jinou dvojici pravidla odmítnou) u `final_method` podle `final_regime` a u `final_regime` ručně
 * doloženého daru podle faktu `claim_exemption`, `zero_when` (`deductible_cents` musí být 0, když pole má jednu z uvedených hodnot)
 * a u `cohort` `required_when_declared` (povinná právě tehdy, když druh činnosti řádku má doložené kohorty, jinak
 * se neuvádí; `allowed: false` = výpočet kohortu u řádku nečte). Nulu uznatelné části danou řádkem podkladu
 * (neuznatelný zdrojový náklad, náklad SVJ s nativním podkladem) nese `decision_kinds[*].deductible_fixed_zero`.
 */
final class NonprofitTaxDecisionSchema
{
    private const array INCOME_TREATMENTS = ['nonbusiness_activity', 'separate_taxable_income'];
    private const array REGIMES = ['subject', 'exempt', 'out_of_scope'];

    /**
     * @return array<string, array<string, mixed>>
     *     klíče `revenue`, `fund_release`, `expense`, `receipt`, `fund_decrease`, `svj_owner` (výnos s nativním podkladem SVJ;
     *     navíc `by_legal_basis`: podklad řádku => jediný přípustný titul)
     */
    public static function forPosture(string $profile, bool $manual, string $asserted): array
    {
        $titles = NonprofitTaxRules::decisionTitles($profile, $asserted);
        $schema = [];
        foreach (['revenue', 'fund_release', 'expense', 'receipt', 'fund_decrease'] as $kind) {
            $fields = [];
            foreach ($titles[$kind] as $title) $fields[$title] = self::fields($kind, $title, $profile, $manual);
            $schema[$kind] = ['titles' => $titles[$kind], 'title_fields' => $fields];
        }
        $svj = [];
        foreach ($titles['svj_owner'] as $title) $svj[$title] = self::fields('svj_owner', $title, $profile, $manual);
        // Mimo SVJ prázdné mapy: v JSON objekt, ne pole.
        $schema['svj_owner'] = ['titles' => array_values($titles['svj_owner']), 'by_legal_basis' => $titles['svj_owner'] ?: new \stdClass(),
            'title_fields' => $svj ?: new \stdClass()];
        return $schema;
    }

    /** @return array{facts: list<array<string,mixed>>, top: array<string, array<string,mixed>>} */
    public static function fields(string $kind, string $title, string $profile, bool $manual): array
    {
        $publicBenefit = in_array($profile, NonprofitTaxRules::PUBLIC_BENEFIT_PROFILES, true);
        $top = ['evidence' => self::top(true, 'text'), 'legal_basis' => self::top(false, 'text', false),
            // Kohortu čte skupina činnosti (J6AuthoritativeCalculator::classifyRow → activityGroup): povinná právě tehdy, když
            // druh činnosti řádku má doložené kohorty, jinak zakázaná. Výnos (i zúčtování fondu a platba SVJ) a náklad vždy.
            'cohort' => in_array($kind, ['revenue', 'fund_release', 'svj_owner', 'expense'], true) ? self::cohort()
                : self::top(false, 'text', false, control: 'cohort'),
            'deductible_cents' => self::top(false, 'cents', false),
            'final_regime' => self::top(false, 'enum', false), 'final_method' => self::top(false, 'enum', false)];
        $facts = [];
        // Konečný režim a způsob ruční metody: způsob podle režimu (NonprofitTaxRules::documentedClassification, documentedReceipt).
        $documentedFinal = static function (array $methodsByRegime) use (&$top): void {
            $top['legal_basis'] = self::top(true, 'text');
            $top['final_regime'] = self::top(true, 'enum', values: array_keys($methodsByRegime));
            $top['final_method'] = self::top(true, 'enum', values: array_values(array_unique(array_merge(...array_values($methodsByRegime)))))
                + ['values_by' => ['final_regime' => $methodsByRegime]];
        };
        if ($kind === 'expense') {
            $top['legal_basis'] = self::top(true, 'text');
            $top['deductible_cents'] = self::top(true, 'cents', values: $title === 'excluded_cost' ? [0] : null);
            if ($manual) {
                $top['final_regime'] = self::top(true, 'enum', values: self::REGIMES);
                // Náklad mimo zdanitelný režim nemá uznatelnou část (NonprofitTaxRules::documentedClassification).
                $top['deductible_cents']['zero_when'] = ['final_regime' => array_values(array_diff(self::REGIMES, ['subject']))];
            }
        } elseif ($kind === 'fund_decrease') {
            // Režim úbytku určují pravidla (mimo předmět daně), konečný režim se neuvádí.
            $facts[] = self::fact('receipt', 'receipt', $title === 'gift_returned', control: 'receipt');
        } elseif ($kind === 'receipt') {
            if ($manual) {
                if ($title === 'not_income') {
                    $documentedFinal(['out_of_scope' => ['none']]);
                } else {
                    $documentedFinal(['subject' => ['unbooked_addition', 'deferred'], 'exempt' => ['none'], 'out_of_scope' => ['none']]);
                    $top['final_regime'] += self::regimeByExemption();
                    $facts[] = self::fact('claim_exemption', 'boolean', true);
                    $facts[] = self::fact('election_evidence', 'text', true, ['claim_exemption' => true]);
                    // Mimo předmět daně je neosvobozený dar jen v nepodnikatelské činnosti (NonprofitTaxRules::documentedReceipt).
                    $facts[] = self::fact('income_treatment', 'enum', true, ['claim_exemption' => false, 'final_regime' => 'out_of_scope'], ['nonbusiness_activity']);
                }
            } elseif ($title === 'gift') {
                // Dar úzkého VPP v nepodnikatelské činnosti jde do ročního testu činnosti (`pending`): jen tehdy čte kohortu.
                if ($profile === 'narrow_vpp') $top['cohort'] = self::cohort(['claim_exemption' => false, 'asset_purpose' => false,
                    'income_treatment' => 'nonbusiness_activity']);
                array_push($facts, ...self::giftElection($publicBenefit));
                $facts[] = self::fact('asset_purpose', 'boolean', true, ['claim_exemption' => false]);
                $facts[] = self::fact('income_treatment', 'enum', true, ['claim_exemption' => false, 'asset_purpose' => false], self::INCOME_TREATMENTS);
                $facts[] = self::fact('income_attribution_evidence', 'text', true, ['claim_exemption' => false, 'asset_purpose' => false]);
            }
        } elseif ($kind === 'fund_release' && $title === 'gift') {
            // Zúčtování daru z fondu přebírá rozhodnutí přijetí (NonprofitTaxRules::releasedGift); konečný režim určí pravidla
            // i u ruční metody (uvedený se musí shodovat s převzatým). Výjimka: ruční zúčtování daru na majetek v nepodnikatelské
            // činnosti, kde doložený režim mimo předmět daně výsledek mění (jinak zdaněný výnos); způsob plyne z režimu.
            $facts[] = self::fact('receipt', 'receipt', true, control: 'receipt');
            $facts[] = self::receiptRegime($manual);
            $facts[] = self::fact('claim_exemption', 'boolean', true);
            $facts[] = self::fact('asset_purpose', 'boolean', true, ['claim_exemption' => false]);
            $facts[] = self::fact('income_treatment', 'enum', false, ['claim_exemption' => false, 'asset_purpose' => true], self::INCOME_TREATMENTS);
            if ($manual) $top['final_regime'] = self::top(false, 'enum', values: ['subject', 'out_of_scope'])
                + ['requires' => ['claim_exemption' => false, 'asset_purpose' => true, 'income_treatment' => 'nonbusiness_activity']];
        } else {
            // Výnos (i zúčtování fondu s jiným titulem než dar a platba SVJ s nativním podkladem).
            if ($kind === 'fund_release') $facts[] = self::fact('receipt', 'receipt', true, ['source.fund_release.mode' => 'manual'], control: 'receipt');
            if ($manual) {
                $documentedFinal($kind === 'svj_owner' ? ['out_of_scope' => ['none']]
                    : ['subject' => ['return', 'final_withholding'], 'exempt' => ['none'], 'out_of_scope' => ['none']]);
                if ($title === 'gift') {
                    $top['final_regime'] += self::regimeByExemption();
                    $facts[] = self::fact('claim_exemption', 'boolean', true);
                    $facts[] = self::fact('election_evidence', 'text', true, ['claim_exemption' => true]);
                }
                if ($kind !== 'svj_owner') {
                    $facts[] = self::fact('gross_interest_cents', 'cents', true, ['final_method' => 'final_withholding']);
                    $facts[] = self::fact('withholding_cents', 'cents', true, ['final_method' => 'final_withholding']);
                }
            } else {
                array_push($facts, ...self::revenueFacts($title, $profile, $publicBenefit));
            }
        }
        return ['facts' => $facts, 'top' => $top];
    }

    /** Skutková zjištění výnosu při metodě pravidel ({@see NonprofitTaxRules::revenue()}). */
    private static function revenueFacts(string $title, string $profile, bool $publicBenefit): array
    {
        return match ($title) {
            'membership' => [self::fact('qualifying_membership', 'boolean', true)],
            'gift' => [...self::giftElection($publicBenefit),
                self::fact('income_treatment', 'enum', true, ['claim_exemption' => false], self::INCOME_TREATMENTS),
                self::fact('income_attribution_evidence', 'text', true, ['claim_exemption' => false])],
            'public_operating_grant', 'public_investment_grant' => [self::fact('public_budget', 'boolean', true, values: [true])],
            'bank_interest' => [self::fact('domestic_bank_account', 'boolean', true, values: [true]), ...match ($profile) {
                'narrow_vpp' => [self::fact('foundation_endowment', 'boolean', true),
                    self::fact('foundation_purpose_only', 'boolean', true, ['foundation_endowment' => true], [true]),
                    ...self::collectionInterest(['foundation_endowment' => false], true)],
                'svj' => self::collectionInterest([], true),
                default => self::collectionInterest([], false),
            }],
            default => [],
        };
    }

    /**
     * Úrok z prostředků veřejné sbírky (NonprofitTaxRules::collectionInterest): nepovinná otázka, kladná odpověď vyžaduje
     * účel sbírky. Hrubý úrok a srážka se uvádějí, jen když úrok ze sbírky není (odpověď ne, nebo neuvedená).
     */
    private static function collectionInterest(array $requires, bool $withholding): array
    {
        $taxed = ['when' => [['requires' => $requires + ['public_collection' => null], 'required' => true],
            ['requires' => $requires + ['public_collection' => false], 'required' => true]]];
        return [self::fact('public_collection', 'boolean', false, $requires ?: null),
            self::fact('public_collection_purpose', 'boolean', true, $requires + ['public_collection' => true], [true]),
            ...($withholding ? [self::fact('gross_interest_cents', 'cents', true) + $taxed, self::fact('withholding_cents', 'cents', true) + $taxed] : [])];
    }

    /**
     * Konečný režim ručně doloženého daru podle volby osvobození (NonprofitTaxRules::documentedClassification,
     * documentedReceipt): osvobozený dar je právě režim `exempt`. Klíče mapy jsou hodnoty faktu v JSON (`true`, `false`).
     */
    private static function regimeByExemption(): array
    {
        return ['values_by' => ['claim_exemption' => ['true' => ['exempt'], 'false' => ['subject', 'out_of_scope']]]];
    }

    /**
     * Výsledek ročního testu činnosti roku přijetí u zúčtování daru (`facts.receipt.regime`, NonprofitTaxRules::releasedGift).
     * Neosvobozený dar mimo majetek ho čte: nepovinný (přijetí v témže posouzení výsledek převezme z testu, přijetí
     * z dřívějšího roku bez něj = zdaněno). Storno zúčtování daru na majetek z dřívějšího roku (jen metoda pravidel) ho
     * vyžaduje. Při volbě osvobození a u daru na majetek mimo storno se nečte.
     */
    private static function receiptRegime(bool $manual): array
    {
        $when = [['requires' => ['claim_exemption' => false, 'asset_purpose' => false], 'required' => false]];
        if (!$manual) $when[] = ['requires' => ['claim_exemption' => false, 'asset_purpose' => true,
            'source.fund_release.prior_period_reversal' => true], 'required' => true];
        return self::fact('receipt.regime', 'enum', false, values: NonprofitTaxRules::RECEIPT_TEST_REGIMES) + ['when' => $when];
    }

    /** Volba osvobození daru: osvobodit smí jen veřejně prospěšný poplatník s doloženým zákonným účelem. */
    private static function giftElection(bool $publicBenefit): array
    {
        if (!$publicBenefit) return [self::fact('claim_exemption', 'boolean', true, values: [false])];
        return [self::fact('claim_exemption', 'boolean', true),
            self::fact('qualifying_purpose', 'boolean', true, ['claim_exemption' => true], [true]),
            self::fact('election_evidence', 'text', true, ['claim_exemption' => true])];
    }

    /**
     * Kohorta ročního testu činnosti: `required_when_declared` = povinná právě tehdy, když druh činnosti řádku má doložené
     * kohorty (hodnota je klíč jedné z nich), jinak se neuvádí. `requires` = jen při těchto hodnotách polí.
     */
    private static function cohort(?array $requires = null): array
    {
        return ['required' => false, 'allowed' => true, 'type' => 'text', 'control' => 'cohort', 'required_when_declared' => true]
            + ($requires !== null ? ['requires' => $requires] : []);
    }

    private static function fact(string $key, string $type, bool $required, ?array $requires = null, ?array $values = null, ?string $control = null): array
    {
        return ['key' => $key, 'type' => $type, 'required' => $required]
            + ($requires !== null ? ['requires' => $requires] : []) + ($values !== null ? ['values' => $values] : [])
            + ($control !== null ? ['control' => $control] : []);
    }

    private static function top(bool $required, string $type, bool $allowed = true, ?array $values = null, ?string $control = null): array
    {
        return ['required' => $required, 'allowed' => $required || $allowed, 'type' => $type]
            + ($values !== null ? ['values' => $values] : []) + ($control !== null ? ['control' => $control] : []);
    }
}
