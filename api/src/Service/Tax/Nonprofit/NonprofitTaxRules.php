<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

final class NonprofitTaxRules
{
    public const VERSION = 'cz-nonprofit-assessment-2024-2026-v2';
    public const PROFILES = ['narrow_vpp', 'broad_vpp', 'non_vpp', 'svj'];
    /** Veřejně prospěšný poplatník: jen on smí uplatnit osvobození daru (§ 19b odst. 2 písm. b) bod 1 ZDP). */
    public const PUBLIC_BENEFIT_PROFILES = ['narrow_vpp', 'broad_vpp'];
    public const AUTOMATIC_FROM = '2024-01-01';
    public const AUTOMATIC_TO = '2026-12-31';
    /**
     * Režimy zdroje, z něhož hrazený náklad není daňovým výdajem (§ 25 odst. 1 písm. i) ZDP: výdaje hrazené
     * z příjmů osvobozených nebo nezahrnovaných do základu daně). Sdílí ho financování nákladů i čerpání fondu.
     */
    public const COST_RESTRICTING_REGIMES = ['exempt', 'out_of_scope'];
    /**
     * Výsledek ročního testu činnosti roku přijetí daru uvedený u zúčtování (`facts.receipt.regime`, {@see releasedGift()}):
     * zdaněno, nebo mimo předmět daně. Čte ho schéma editoru, nabídka přijetí i výpočet.
     */
    public const RECEIPT_TEST_REGIMES = ['subject', 'out_of_scope'];
    /**
     * Tituly výnosů, které jsou příjmem poskytnutým na úhradu nákladů (dar, veřejná dotace): jen ony mohou být zdrojem
     * financování nákladů a jen jejich čerpání z fondu krátí náklad podle § 25 odst. 1 písm. i) ZDP.
     */
    public const FUNDING_SOURCE_TITLES = ['gift', 'public_operating_grant', 'public_investment_grant'];
    /**
     * Původ zápisu, jehož výnos má vlastníka původního účetního toku a smí být zdrojem financování nákladů
     * ({@see fundingSourceOwned()}). Uzávěrkové, otevírací a modulové zápisy mezi nimi nejsou.
     */
    public const FUNDING_SOURCE_ENTRY_TYPES = ['manual', 'bank', 'cash', 'invoice', 'purchase_invoice', 'other_item'];
    /** Chyba výnosu, který zdrojem financování být nesmí ({@see fundingSourceOwned()}); kód i text jsou tytéž jako u potvrzení krytí. */
    public const FUNDING_SOURCE_INVALID_CODE = 'accounting_cost_coverage_source_invalid';
    public const FUNDING_SOURCE_INVALID_MESSAGE = 'Tento výnos vyžaduje vlastníka původního účetního toku.';
    /** Rozhodnutí o úbytku fondu (řádek `fund_decrease`), viz {@see fundDecrease()}. */
    public const FUND_DECREASE_TITLES = ['gift_given', 'gift_returned', 'other_use'];
    public const REVENUE_TITLES = ['business', 'other_taxable', 'nonbusiness', 'rent', 'advertising', 'membership', 'gift', 'public_operating_grant', 'public_investment_grant', 'bank_interest', 'svj_service_payment', 'svj_management_payment'];
    /**
     * Platby SVJ podle nativního právního podkladu řádku (`svj_owner_facts.legal_basis`, § 18 odst. 2 písm. f) ZDP):
     * jen řádek s tímto podkladem a jen u SVJ smí nést titul platby SVJ, a to právě ten jeden ({@see svjClassification()}).
     */
    public const SVJ_OWNER_TITLES = ['zdp_18_2f_2' => 'svj_management_payment', 'zdp_18_2f_3' => 'svj_service_payment'];
    /** Účel nákladu; `withholding_interest_cost` jen u veřejně prospěšného poplatníka ({@see decisionTitles()}). */
    public const EXPENSE_TITLES = ['cost', 'nonbusiness_cost', 'excluded_cost', 'withholding_interest_cost'];
    /** Přijetí na fond (řádek `receipt`): dar, nebo částka, která není příjmem ({@see receipt()}). */
    public const RECEIPT_TITLES = ['gift', 'not_income'];

    /**
     * Právní tituly rozhodnutí podle druhu řádku podkladu, které pravidla pro postavení konceptu připouštějí
     * (J6DraftRestorePlanner::posture: `profile` = postavení pravidel, u ruční metody `documented`; `asserted` = doložený
     * druh organizace). Jediný zdroj pro výběr v konceptu i pro kontrolu titulu ve výpočtu (J6AuthoritativeCalculator::classifyDecision).
     * `revenue` platí pro výnos bez právního podkladu SVJ, `fund_release` pro zúčtování fondu na 648; výnos s podkladem SVJ
     * smí nést jen titul z `svj_owner` podle svého `svj_owner_facts.legal_basis` (mimo SVJ prázdné: takový řádek pravidla odmítnou).
     *
     * @return array{revenue: list<string>, fund_release: list<string>, expense: list<string>, receipt: list<string>,
     *     fund_decrease: list<string>, svj_owner: array<string,string>}
     */
    public static function decisionTitles(string $profile, string $asserted): array
    {
        $revenue = array_values(array_diff(self::REVENUE_TITLES, self::SVJ_OWNER_TITLES));
        return ['revenue' => $revenue, 'fund_release' => $revenue,
            'expense' => array_values(array_filter(self::EXPENSE_TITLES, static fn (string $title): bool => $title !== 'withholding_interest_cost'
                || in_array($profile, self::PUBLIC_BENEFIT_PROFILES, true))),
            'receipt' => self::RECEIPT_TITLES, 'fund_decrease' => self::FUND_DECREASE_TITLES,
            'svj_owner' => $asserted === 'svj' ? self::SVJ_OWNER_TITLES : []];
    }

    /**
     * Větev pravidel pro řádek podkladu (J6AuthoritativeCalculator::classifyDecision se podle ní větví, {@see svjClassification()}
     * bere titul platby SVJ z {@see svjOwnerTitle()}): `revenue`, `fund_release` (výnos zúčtování fondu), `svj_owner` (výnos
     * s nativním podkladem SVJ, jediný přípustný titul v `decision_title_fixed`, null = podklad bez podporovaného titulu),
     * `expense`, `receipt`, `fund_decrease`; null = neznámý druh (pravidla řádek odmítnou). Klíče odpovídají větvím
     * {@see NonprofitTaxDecisionSchema}.
     *
     * U nákladu `deductible_fixed_zero`: uznatelná část musí být nula bez ohledu na rozhodnutí ({@see deductibleZeroReason()}).
     *
     * @return array{decision_kind: ?string, decision_title_fixed?: ?string, deductible_fixed_zero?: bool}
     */
    public static function decisionBranch(array $source): array
    {
        $kind = $source['kind'] ?? null;
        if ($kind === 'expense') return ['decision_kind' => 'expense', 'deductible_fixed_zero' => self::deductibleZeroReason($source) !== null];
        if ($kind === 'revenue' && is_array($source['fund_release'] ?? null)) return ['decision_kind' => 'fund_release'];
        if ($kind === 'revenue' && ($source['svj_owner_facts'] ?? null) !== null) {
            return ['decision_kind' => 'svj_owner', 'decision_title_fixed' => self::svjOwnerTitle($source['svj_owner_facts'])];
        }
        return ['decision_kind' => in_array($kind, ['revenue', 'expense', 'receipt', 'fund_decrease'], true) ? $kind : null];
    }

    /**
     * Proč musí být uznatelná část nákladu nula bez ohledu na rozhodnutí (null = rozhoduje účetní): daňově neuznatelný
     * zdrojový náklad, nebo náklad správy či služby SVJ s nativním podkladem mimo předmět daně ({@see svjClassification()}).
     * Kontroluje J6AuthoritativeCalculator::classifyDecision, editor to čte z {@see decisionBranch()}.
     */
    public static function deductibleZeroReason(array $source): ?string
    {
        if (($source['kind'] ?? null) !== 'expense') return null;
        if (!empty($source['mandatory_non_deductible'])) return 'Daňově neuznatelný zdrojový náklad nelze potvrdit jako uznatelný.';
        if (($source['svj_owner_facts'] ?? null) !== null) return 'Celý doložený náklad správy nebo služby mimo předmět daně je daňově neuznatelný bez ohledu na čerpání záloh.';
        return null;
    }

    /** Jediný titul platby SVJ podle nativního právního podkladu řádku; null = podklad bez podporovaného titulu. */
    public static function svjOwnerTitle(mixed $owner): ?string
    {
        $legal = is_array($owner) ? ($owner['legal_basis'] ?? null) : null;
        return is_string($legal) ? (self::SVJ_OWNER_TITLES[$legal] ?? null) : null;
    }

    public static function assessment(array $assessment): void
    {
        foreach (['profile', 'decisions', 'activities', 'funding', 'funding_sources', 'funding_costs', 'method'] as $key) {
            if (array_key_exists($key, $assessment) && !is_array($assessment[$key])) self::invalid('Posouzení musí obsahovat strukturované podklady.');
        }
        // Připnutá revize právního profilu DPPO (J6LegalProfileMatch): jen identita a otisk revize.
        if (array_key_exists('legal_profile', $assessment)) {
            $pin = $assessment['legal_profile'];
            if (!is_array($pin) || count($pin) !== 3 || !is_int($pin['id'] ?? null) || $pin['id'] <= 0 || !is_int($pin['revision_no'] ?? null) || $pin['revision_no'] <= 0
                || !is_string($pin['record_hash'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $pin['record_hash']) !== 1) {
                self::invalid('Připnutí právního profilu musí obsahovat identitu, revizi a otisk potvrzení.');
            }
        }
        foreach (['decisions', 'activities', 'funding', 'funding_sources', 'funding_costs'] as $key) {
            foreach ($assessment[$key] ?? [] as $item) {
                if (!is_array($item)) self::invalid('Jednotlivé podklady posouzení musí být strukturované.');
            }
        }
        foreach ($assessment['decisions'] ?? [] as $decision) {
            if (isset($decision['cohort']) && !is_string($decision['cohort'])) self::invalid('Cenová kohorta musí mít textový identifikátor.', 'cohort');
        }
        foreach ($assessment['activities'] ?? [] as $activity) {
            if (isset($activity['cohorts']) && !is_array($activity['cohorts'])) self::invalid('Cenové kohorty musí být strukturované.');
        }
        foreach ($assessment['funding'] ?? [] as $link) {
            if (!is_string($link['source_id'] ?? null) || !is_string($link['cost_id'] ?? null)) self::invalid('Vazba financování musí obsahovat identifikátory zdrojových řádků.');
        }
    }

    public static function profile(array $profile, array $period): string
    {
        $kind = $profile['kind'] ?? '';
        if (!in_array($kind, self::PROFILES, true)) self::invalid('Postavení poplatníka musí být doložené.');
        self::evidence($profile['evidence'] ?? null);
        if (!self::supportsPeriod($period)) {
            self::invalid('Pro zadané období zatím není ověřená metodika daňového posouzení.');
        }
        return $kind;
    }

    /** Zdroj v tomto konečném režimu omezuje uznatelnost nákladu, který hradí ({@see COST_RESTRICTING_REGIMES}). */
    public static function restrictsFundedCost(?string $regime): bool
    {
        return in_array($regime, self::COST_RESTRICTING_REGIMES, true);
    }

    /**
     * Čerpání fondu krátí náklad, který hradí (§ 25 odst. 1 písm. i) ZDP), jen když čerpaný zdroj je darem nebo dotací
     * ({@see FUNDING_SOURCE_TITLES}) v režimu {@see COST_RESTRICTING_REGIMES} (u ročního testu činnosti podle výsledku).
     * Fond ze zisku (zisk po zdanění) ani jiný výnos náklad nekrátí; náklad činnosti mimo předmět daně vylučuje už první
     * část písm. i) a krácení čerpáním by ho vyloučilo podruhé. Titul čerpání stačí: přijetí na fond je dar, nebo částka,
     * která není příjmem (`not_income`), a NonprofitGiftElectionGuard drží titul čerpání shodný s přijetím; čerpání jiným
     * titulem tak pochází jen z `not_income` nebo z přídělu ze zisku, které náklad nekrátí.
     */
    public static function fundReleaseSourceRestrictsCost(?string $title): bool
    {
        return in_array($title, self::FUNDING_SOURCE_TITLES, true);
    }

    /**
     * Výnos smí být zdrojem financování nákladů podle původu svého zápisu ({@see FUNDING_SOURCE_ENTRY_TYPES}), a to
     * stejně jako při potvrzení krytí: potvrzení J6 ověří každého člena fondu příjmů přes NativeCostCoverage::income()
     * (J6FundingCapacity::assertRevisionCoverage()), které výnos jiného původu odmítne touž chybou. Shodu s ním drží
     * J6FundGiftReceiptTest::testFundingSourceRuleMatchesCostCoverageConfirmationForEveryEntryOrigin(). Zúčtování modulu
     * fondů (`fund_release.mode` = `capital`, zápis `nonprofit_capital`) zdrojem není: náklad, na který modul čerpá,
     * krátí výpočet podle čerpání (`cost_line_id`), vazba financování by ho krátila podruhé. Ruční zúčtování daru
     * (911/648, zápis `manual`) zdrojem být smí. Řádky nestránkovaného posouzení původ zápisu nenesou a pravidlo je
     * nekontroluje; i tam je ale vazbu financování odmítne potvrzení krytí.
     */
    public static function fundingSourceOwned(array $row): bool
    {
        $release = $row['fund_release'] ?? null;
        if (is_array($release) && ($release['mode'] ?? null) === 'capital') return false;
        $type = $row['source_type'] ?? null;
        return !is_string($type) || in_array($type, self::FUNDING_SOURCE_ENTRY_TYPES, true);
    }

    /**
     * Řízené storno čerpání modulu fondů (`fund_release`: `mode` = `capital`, `operation` = `reverse`) nevyžaduje vazbu na původní řádek
     * financování jako vratka zdroje. Zná své čerpání i náklad, je vždy ve stejném období jako čerpání (CapitalService) a krácení nákladu už
     * o stornovanou částku snížil výpočet. Zdrojem financování čerpání modulu není ({@see fundingSourceOwned()}), fond s ním založit nejde.
     */
    public static function capitalReversal(array $row): bool
    {
        $release = $row['fund_release'] ?? null;
        return is_array($release) && ($release['mode'] ?? null) === 'capital' && ($release['operation'] ?? null) === 'reverse';
    }

    /** {@see capitalReversal()} nad řádkem v JSON sloupci `$json`; řádek bez údaje stornem není (0, ne NULL). */
    public static function capitalReversalSql(string $json): string
    {
        return "(COALESCE(JSON_VALUE($json,'$.fund_release.mode'),'')='capital' AND COALESCE(JSON_VALUE($json,'$.fund_release.operation'),'')='reverse')";
    }

    /**
     * Záporný řádek, který bez fondu zastaví financování: oprava nákladu a vratka daru nebo dotace, ne řízené storno čerpání modulu fondů.
     * Totéž pravidlo v SQL je {@see fundingCorrectionSql()}.
     */
    public static function fundingCorrection(array $row, ?string $title): bool
    {
        return $row['amount_cents'] < 0 && ($row['kind'] === 'expense'
            || $row['kind'] === 'revenue' && in_array($title, self::FUNDING_SOURCE_TITLES, true) && !self::capitalReversal($row));
    }

    /** {@see fundingCorrection()} nad řádky pracovní tabulky podkladů s aliasem `$s`. */
    public static function fundingCorrectionSql(string $s): string
    {
        $titles = implode(',', array_map(static fn (string $title): string => "'" . $title . "'", self::FUNDING_SOURCE_TITLES));
        return "($s.amount_cents<0 AND ($s.kind='expense' OR $s.kind='revenue' AND $s.title IN ($titles) AND NOT " . self::capitalReversalSql($s . '.row_json') . '))';
    }

    /** Výnos zapojený do financování musí splnit {@see fundingSourceOwned()}; chyba je táž jako při potvrzení krytí. */
    public static function assertFundingSourceOwned(array $row): void
    {
        if (!self::fundingSourceOwned($row)) self::fundingSourceNotOwned();
    }

    public static function fundingSourceNotOwned(): never
    {
        throw new NonprofitTaxAssessmentException(self::FUNDING_SOURCE_INVALID_CODE, self::FUNDING_SOURCE_INVALID_MESSAGE, 409);
    }

    /** {@see COST_RESTRICTING_REGIMES} jako seznam SQL literálů pro pracovní dotazy výpočtu. */
    public static function costRestrictingRegimesSql(): string
    {
        return implode(',', array_map(static fn (string $regime): string => "'" . $regime . "'", self::COST_RESTRICTING_REGIMES));
    }

    /**
     * Úbytek fondu mimo zúčtování na 648, převody třídy 9 a storno (řádek `fund_decrease`): rozhodnutí, co se s prostředky
     * fondu stalo. Dar poskytnutý z fondu (ČÚS 413 bod 4.2.5 písm. b)), vrácení přijatého daru s odkazem na přijetí,
     * nebo jiné použití popsané v doložení (`evidence`, klon ho anonymizuje; `legal_basis` klon zachovává). Úbytek fondu
     * z daru nese odkaz na přijetí (u vrácení povinně), pak se počítá do stropu přijetí. Úbytek je mimo výsledek hospodaření a do přiznání se nepromítá; úbytek s odkazem snižuje
     * částku, kterou lze z přijetí ještě čerpat (NonprofitGiftElectionGuard). Ruční metoda smí uvést jen stejný výsledek.
     */
    public static function fundDecrease(array $decision): array
    {
        self::evidence($decision['evidence'] ?? null, 'evidence');
        $title = $decision['title'] ?? null;
        if (!in_array($title, self::FUND_DECREASE_TITLES, true)) {
            self::invalid('Úbytek fondu posuďte jako dar poskytnutý z fondu, vrácení přijatého daru, nebo jiné použití fondu.', 'title');
        }
        // Odkaz na přijetí daru je u vrácení povinný, u daru poskytnutého z fondu a jiného použití volitelný (fond z daru).
        $receipt = $decision['facts']['receipt'] ?? null;
        $line = is_array($receipt) ? ($receipt['line_id'] ?? null) : null;
        if (($receipt !== null || $title === 'gift_returned') && (!is_int($line) || $line <= 0)) {
            self::invalid('Vrácení přijatého daru musí odkazovat na řádek přijetí na fond.', 'facts.receipt.line_id');
        }
        $result = ['regime' => 'out_of_scope', 'method' => 'none', 'legal_basis' => 'fund_' . $title];
        if (!self::matchesStatedFinal($decision, $result)) self::invalid('Úbytek fondu je mimo výsledek hospodaření a do přiznání se nepromítá.', 'final_regime');
        return $result;
    }

    public static function supportsPeriod(array $period): bool
    {
        $from = $period['starts_on'] ?? null;
        $to = $period['ends_on'] ?? null;
        return self::date($from) && self::date($to) && $from <= $to && $from >= self::AUTOMATIC_FROM && $to <= self::AUTOMATIC_TO;
    }

    public static function documentedProfile(array $assessment, array $period): string
    {
        if (self::supportsPeriod($period)) self::invalid('Doložené ruční posouzení je určeno pouze pro období mimo ověřenou automatickou metodiku.');
        if (isset($assessment['profile']['entity_kind']) && !in_array($assessment['profile']['entity_kind'], self::PROFILES, true)) self::invalid('Ruční právní postavení musí mít podporovanou doloženou identitu.');
        $method = $assessment['method'];
        if (($method['mode'] ?? null) !== 'documented_manual' || ($assessment['profile']['kind'] ?? null) !== 'documented') self::invalid('Ruční posouzení vyžaduje výslovnou doloženou metodu a postavení poplatníka.');
        self::evidence($assessment['profile']['evidence'] ?? null);
        self::evidence($method['evidence'] ?? null);
        self::evidence($method['legal_basis'] ?? null);
        $from = $method['valid_from'] ?? null;
        $to = $method['valid_to'] ?? null;
        if (!self::date($from) || !self::date($to) || !self::date($period['starts_on'] ?? null) || !self::date($period['ends_on'] ?? null)
            || $from > $period['starts_on'] || $to < $period['ends_on'] || $from > $to || $period['starts_on'] > $period['ends_on']) {
            self::invalid('Podklad ruční metody musí pokrývat celé platné účetní období.');
        }
        return 'documented';
    }

    public static function documentedClassification(array $decision, string $kind): array
    {
        self::evidence($decision['legal_basis'] ?? null, 'legal_basis');
        $facts = $decision['facts'] ?? [];
        if (!is_array($facts)) self::invalid('Skutkové podklady musí být strukturované.', 'facts');
        $regime = $decision['final_regime'] ?? null;
        if (!in_array($regime, ['subject', 'exempt', 'out_of_scope'], true)) self::invalid('Ruční posouzení vyžaduje konečný doložený režim každého řádku.', 'final_regime');
        $method = $kind === 'revenue' ? ($decision['final_method'] ?? null) : 'cost';
        if ($kind === 'revenue') {
            if (!in_array($decision['title'] ?? null, self::REVENUE_TITLES, true)) self::invalid('Příjem nemá podporovaný a doložený právní titul.', 'title');
            $valid = $regime === 'subject' ? in_array($method, ['return', 'final_withholding'], true) : $method === 'none';
            if (!$valid) self::invalid('Konečný způsob zdanění musí souhlasit s doloženým režimem příjmu.', 'final_method');
            if ($decision['title'] === 'gift') {
                if (!is_array($facts) || !is_bool($facts['claim_exemption'] ?? null)) self::invalid('U daru chybí výslovná volba osvobození.', 'facts.claim_exemption');
                if ($facts['claim_exemption'] !== ($regime === 'exempt')) self::invalid('Doložený režim daru musí souhlasit s výslovnou volbou osvobození.', 'final_regime');
                if ($facts['claim_exemption']) self::evidence($facts['election_evidence'] ?? null, 'facts.election_evidence');
            }
        } elseif ($regime !== 'subject' && ($decision['deductible_cents'] ?? null) !== 0) {
            self::invalid('Náklad mimo zdanitelný režim nemůže mít uznatelnou část.', 'deductible_cents');
        }
        return ['regime' => $regime, 'method' => $method, 'legal_basis' => $decision['legal_basis']];
    }

    /**
     * Přijetí na fond při ruční metodě: doložený konečný režim jako u ostatních řádků. Neosvobozený dar se buď
     * přičte (`unbooked_addition`, ř. 30), nebo se jako dar na pořízení hmotného majetku nepřičítá a zdaní se až
     * jeho zúčtováním do výnosů (`deferred`).
     */
    public static function documentedReceipt(array $decision): array
    {
        self::evidence($decision['legal_basis'] ?? null, 'legal_basis');
        $facts = $decision['facts'] ?? [];
        if (!is_array($facts)) self::invalid('Skutkové podklady musí být strukturované.', 'facts');
        $regime = $decision['final_regime'] ?? null;
        $method = $decision['final_method'] ?? null;
        $title = $decision['title'] ?? null;
        if (!in_array($title, self::RECEIPT_TITLES, true)) self::invalid('Přijetí na fond musí být doložené jako dar, nebo jako částka, která není příjmem.', 'title');
        if ($title === 'not_income') {
            if ($regime !== 'out_of_scope' || $method !== 'none') self::invalid('Částka, která není příjmem, je mimo předmět daně.', 'final_regime');
        } elseif ($title === 'gift') {
            if (!is_bool($facts['claim_exemption'] ?? null)) self::invalid('U daru chybí výslovná volba osvobození.', 'facts.claim_exemption');
            if ($facts['claim_exemption']) {
                if ($regime !== 'exempt' || $method !== 'none') self::invalid('Doložený režim daru musí souhlasit s výslovnou volbou osvobození.', 'final_regime');
                self::evidence($facts['election_evidence'] ?? null, 'facts.election_evidence');
            } elseif (!($regime === 'subject' && in_array($method, ['unbooked_addition', 'deferred'], true))
                && !($regime === 'out_of_scope' && $method === 'none' && ($facts['income_treatment'] ?? null) === 'nonbusiness_activity')) {
                self::invalid('Neosvobozený dar přijatý na fond se přičítá k výsledku hospodaření, dar na pořízení hmotného majetku se zdaní až jeho zúčtováním do výnosů; mimo předmět daně je jen dar nepodnikatelské činnosti podle ročního testu.', 'final_method');
            }
        }
        return ['regime' => $regime, 'method' => $method, 'legal_basis' => $decision['legal_basis']];
    }

    private static function date(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    public static function revenue(string $profile, array $decision): array
    {
        self::evidence($decision['evidence'] ?? null, 'evidence');
        $facts = $decision['facts'] ?? [];
        if (!is_array($facts)) self::invalid('Skutkové podklady musí být strukturované.', 'facts');
        $ordinary = ['regime' => 'subject', 'method' => 'return', 'legal_basis' => 'zdp_18'];
        return match ($decision['title'] ?? '') {
            'business', 'other_taxable' => $ordinary,
            'nonbusiness' => $profile === 'narrow_vpp'
                ? ['regime' => 'pending', 'method' => 'annual_activity_test', 'legal_basis' => 'zdp_18a_1a_3'] : $ordinary,
            'rent', 'advertising' => $ordinary + ['always_subject' => true],
            'membership' => self::membership($profile, $facts, $ordinary),
            'gift' => self::gift($profile, $facts, $ordinary),
            'public_operating_grant' => self::publicGrant($profile, $facts, false, $ordinary),
            'public_investment_grant' => self::publicGrant($profile, $facts, true, $ordinary),
            'bank_interest' => self::interest($profile, $facts, $ordinary),
            'svj_management_payment' => $profile === 'svj' ? ['regime' => 'out_of_scope', 'method' => 'none', 'legal_basis' => 'zdp_18_2f_2'] : self::invalid('Příspěvek správy vyžaduje doložené SVJ.', 'title'),
            'svj_service_payment' => $profile === 'svj' ? ['regime' => 'out_of_scope', 'method' => 'none', 'legal_basis' => 'zdp_18_2f_3'] : self::invalid('Právní titul služby vyžaduje doložené SVJ.', 'title'),
            default => self::invalid('Příjem nemá podporovaný a doložený právní titul.', 'title'),
        };
    }

    private static function gift(string $profile, array $facts, array $ordinary): array
    {
        if (!array_key_exists('claim_exemption', $facts) || !is_bool($facts['claim_exemption'])) self::invalid('U daru chybí výslovná volba osvobození.', 'facts.claim_exemption');
        if (!$facts['claim_exemption']) {
            self::evidence($facts['income_attribution_evidence'] ?? null, 'facts.income_attribution_evidence');
            return match ($facts['income_treatment'] ?? '') {
                'nonbusiness_activity' => $profile === 'narrow_vpp'
                    ? ['regime' => 'pending', 'method' => 'annual_activity_test', 'legal_basis' => 'zdp_18a_1a_3_19b_3'] : $ordinary,
                'separate_taxable_income' => $ordinary,
                default => self::invalid('Neosvobozený dar vyžaduje doloženou příslušnost příjmu k činnosti.', 'facts.income_treatment'),
            };
        }
        if (!in_array($profile, self::PUBLIC_BENEFIT_PROFILES, true) || ($facts['qualifying_purpose'] ?? null) !== true) self::invalid('Osvobození daru vyžaduje veřejně prospěšného poplatníka a doložený zákonný účel.', 'facts.qualifying_purpose');
        self::evidence($facts['election_evidence'] ?? null, 'facts.election_evidence');
        return ['regime' => 'exempt', 'method' => 'none', 'legal_basis' => 'zdp_19b_2b_1_3'];
    }

    /**
     * Přijetí na fond (911), o kterém se neúčtuje ve výnosech. Rozhodnutí o daru patří do období přijetí:
     * osvobození podle § 19b odst. 2 písm. b) bod 1 a odst. 3 jen u VPP s doloženým účelem, jinak se hodnota
     * daru přičte podle § 23 odst. 3 písm. a) bod 14 (ř. 30), kromě daru účelově na pořízení hmotného majetku
     * nebo jeho technické zhodnocení (zdaní se až výnosem v poměru k odpisům). Neosvobozený dar v nepodnikatelské
     * činnosti úzkého VPP vstupuje do ročního testu činnosti (§ 18a odst. 1 písm. a) a odst. 3) jako dar zaúčtovaný
     * do výnosů: vyjde-li činnost mimo předmět daně, nepřičítá se.
     */
    public static function receipt(string $profile, array $decision): array
    {
        self::evidence($decision['evidence'] ?? null, 'evidence');
        $facts = $decision['facts'] ?? [];
        if (!is_array($facts)) self::invalid('Skutkové podklady musí být strukturované.', 'facts');
        $title = $decision['title'] ?? null;
        if (!in_array($title, self::RECEIPT_TITLES, true)) self::invalid('Přijetí na fond musí být doložené jako dar, nebo jako částka, která není příjmem.', 'title');
        if ($title === 'not_income') return ['regime' => 'out_of_scope', 'method' => 'none', 'legal_basis' => 'fund_not_income'];
        if (!array_key_exists('claim_exemption', $facts) || !is_bool($facts['claim_exemption'])) self::invalid('U daru chybí výslovná volba osvobození.', 'facts.claim_exemption');
        if ($facts['claim_exemption']) return self::gift($profile, $facts, []);
        if (!is_bool($facts['asset_purpose'] ?? null)) self::invalid('U neosvobozeného daru přijatého na fond chybí, zda je účelově určen na pořízení hmotného majetku.', 'facts.asset_purpose');
        // Dar na majetek se zdaní až výnosem při zúčtování; příslušnost k činnosti se proto určuje u každého zúčtování.
        if ($facts['asset_purpose']) return ['regime' => 'subject', 'method' => 'deferred', 'legal_basis' => 'zdp_23_3a_14_asset'];
        $treatment = $facts['income_treatment'] ?? null;
        if (!in_array($treatment, ['separate_taxable_income', 'nonbusiness_activity'], true)) self::invalid('Neosvobozený dar vyžaduje doloženou příslušnost příjmu k činnosti.', 'facts.income_treatment');
        self::evidence($facts['income_attribution_evidence'] ?? null, 'facts.income_attribution_evidence');
        return $treatment === 'nonbusiness_activity' && $profile === 'narrow_vpp'
            ? ['regime' => 'pending', 'method' => 'annual_activity_test', 'legal_basis' => 'zdp_18a_1a_3_19b_3']
            : ['regime' => 'subject', 'method' => 'unbooked_addition', 'legal_basis' => 'zdp_23_3a_14'];
    }

    /**
     * Zúčtování daru z fondu do výnosů převezme rozhodnutí z přijetí (`facts.receipt`), postavení období
     * čerpání se nezkoumá: osvobozený dar zůstává osvobozený (ř. 109), neosvobozený byl zdaněn přičtením
     * v roce přijetí a podruhé se nezahrne (§ 23 odst. 4 písm. d), ř. 140); vyšel-li v roce přijetí podle
     * ročního testu činnosti úzkého VPP mimo předmět daně (`receipt.regime`), zůstává mimo předmět (ř. 101).
     * Dar účelově na hmotný majetek se v roce přijetí nepřičetl, jeho zúčtování je proto výnos roku čerpání
     * (v nepodnikatelské činnosti úzkého VPP v ročním testu tohoto roku). Shodu s rozhodnutím přijetí hlídá
     * při potvrzení NonprofitGiftElectionGuard (dar = řádek přijetí). Ruční metoda konečný režim znovu
     * nedokládá; uvede-li ho, musí s převzatým souhlasit.
     *
     * @param array<string,mixed> $release vazba čerpání ze zdrojového řádku (`fund_release`)
     */
    public static function releasedGift(array $decision, array $release, string $profile, bool $manual): array
    {
        self::evidence($decision['evidence'] ?? null, 'evidence');
        $facts = $decision['facts'] ?? [];
        if (!is_array($facts) || !is_bool($facts['claim_exemption'] ?? null)) self::invalid('U daru chybí výslovná volba osvobození.', 'facts.claim_exemption');
        $receipt = self::fundReceipt($facts, $release) ?? self::invalid('Zúčtování daru z fondu musí odkazovat na jeho přijetí.', 'facts.receipt');
        if ($facts['claim_exemption']) {
            $result = ['regime' => 'exempt', 'method' => 'none', 'legal_basis' => 'zdp_19b_2b_1_3'];
        } elseif (!is_bool($facts['asset_purpose'] ?? null)) {
            self::invalid('U neosvobozeného daru z fondu chybí, zda byl účelově určen na pořízení hmotného majetku.', 'facts.asset_purpose');
        } elseif ($facts['asset_purpose']) {
            $nonbusiness = ($facts['income_treatment'] ?? null) === 'nonbusiness_activity';
            if (!$manual) {
                $result = $nonbusiness && $profile === 'narrow_vpp'
                    ? ['regime' => 'pending', 'method' => 'annual_activity_test', 'legal_basis' => 'zdp_18a_1a_3_19b_3']
                    : ['regime' => 'subject', 'method' => 'return', 'legal_basis' => 'zdp_23_3a_14_asset'];
            } elseif ($nonbusiness && ($decision['final_regime'] ?? null) === 'out_of_scope') {
                $result = ['regime' => 'out_of_scope', 'method' => 'none', 'legal_basis' => 'zdp_18a_1a_3_19b_3'];
            } else {
                $result = ['regime' => 'subject', 'method' => 'return', 'legal_basis' => 'zdp_23_3a_14_asset'];
            }
        } else {
            $result = match ($receipt['regime'] ?? 'subject') {
                'subject' => ['regime' => 'subject', 'method' => 'already_taxed', 'legal_basis' => 'zdp_23_4d'],
                'out_of_scope' => ['regime' => 'out_of_scope', 'method' => 'none', 'legal_basis' => 'zdp_18a_1a_3_19b_3'],
                default => self::invalid('Výsledek ročního testu činnosti v roce přijetí daru musí být zdanitelný, nebo mimo předmět daně.', 'facts.receipt.regime'),
            };
        }
        // Storno zúčtování z dřívějšího roku převezme zařazení zúčtování se záporným znaménkem (ř. 109, 101, 140): zúčtování
        // bylo v roce zúčtování z výnosů vyloučené, storno proto výsledek hospodaření tohoto roku daňově vyrovná
        // a rok zúčtování opravu nepotřebuje (shodu zařazení hlídá NonprofitGiftElectionGuard). Výnos daru na majetek mohl
        // v roce zúčtování projít ročním testem činnosti (rozhoduje rok zúčtování, ne rok storna): storno převezme výsledek
        // uvedený u odkazu (`facts.receipt.regime`, strážce ho ověří proti posouzení roku zúčtování). Mimo předmět daně
        // vyrovná ř. 101, zdaněný výnos zůstává ve výsledku hospodaření a základ sníží. Výsledek je povinný vždy: rok
        // zúčtování se může od roku storna lišit postavením a storno, které nejde ověřit, nesmí tiše snížit základ.
        // Týká se jen neosvobozeného daru (osvobozený zůstává osvobozený, ř. 109).
        if (!$manual && ($release['prior_period_reversal'] ?? false) === true && $facts['claim_exemption'] === false
            && ($facts['asset_purpose'] ?? null) === true) {
            $tested = $result['method'] === 'annual_activity_test';
            $regime = $receipt['regime'] ?? null;
            if ($regime === null) self::invalid('U storna výnosu z daru na majetek (řádek fondu ' . (int) ($release['fund_line_id'] ?? 0)
                . ') uveďte výsledek ročního testu činnosti v roce stornovaného zúčtování (zdaněno, nebo mimo předmět daně).', 'facts.receipt.regime');
            $result = match ($regime) {
                'subject' => ['regime' => 'subject', 'method' => 'return', 'legal_basis' => $tested ? 'fund_prior_period_reversal' : 'zdp_23_3a_14_asset'],
                'out_of_scope' => ['regime' => 'out_of_scope', 'method' => 'none', 'legal_basis' => 'zdp_18a_1a_3_19b_3'],
                default => self::invalid('Výsledek ročního testu činnosti v roce stornovaného zúčtování musí být zdanitelný, nebo mimo předmět daně.', 'facts.receipt.regime'),
            };
        }
        if ($manual && !self::matchesStatedFinal($decision, $result)) {
            self::invalid('Doložený režim zúčtování daru z fondu musí souhlasit s rozhodnutím o daru v roce přijetí.', 'final_regime');
        }
        return $result;
    }

    /**
     * Konečný režim a způsob, které pravidla určí sama (úbytek fondu, zúčtování daru z fondu), smí rozhodnutí uvést jen
     * shodné s výsledkem; každé uvedené pole zvlášť. Prázdné pole je neuvedené (NonprofitTaxDecisionFields::normalize
     * na vstupu pravidel). Způsob je u těchto výsledků daný režimem, uvést lze jen režim.
     *
     * @param array{regime:string, method:string} $result
     */
    private static function matchesStatedFinal(array $decision, array $result): bool
    {
        return (!array_key_exists('final_regime', $decision) || $decision['final_regime'] === $result['regime'])
            && (!array_key_exists('final_method', $decision) || $decision['final_method'] === $result['method']);
    }

    /**
     * Odkaz zúčtování fondu na řádek přijetí (`facts.receipt`). Každý zůstatek fondu (i počáteční stav) má v deníku
     * kreditní řádek: bez něj by čerpání nešlo spárovat s rozhodnutím přijetí. Ruční zúčtování (911/648) ho musí
     * uvést u každého titulu, čerpání modulu fondů ho zná ze zdroje a uvedený se s ním musí shodovat.
     *
     * @param array<string,mixed> $release vazba čerpání ze zdrojového řádku (`fund_release`)
     * @return ?array<string,mixed>
     */
    public static function fundReceipt(array $facts, array $release): ?array
    {
        $receipt = $facts['receipt'] ?? null;
        if ($receipt === null) {
            if (($release['mode'] ?? null) === 'manual') self::invalid('Ruční zúčtování fondu musí odkazovat na řádek fondu, ze kterého se čerpá.', 'facts.receipt');
            return null;
        }
        if (!is_array($receipt)) self::invalid('Odkaz na přijetí daru musí být strukturovaný.', 'facts.receipt');
        $line = $receipt['line_id'] ?? null;
        if (!is_int($line) || $line <= 0) self::invalid('Odkaz na přijetí daru musí být řádek deníku.', 'facts.receipt.line_id');
        // Zdroj modulu evidovaný na počátečním stavu, který jen převádí zůstatek (`receipt_carried`), odkazuje na původní
        // přijetí téže analytiky fondu; shodu účtu a strop přijetí hlídá NonprofitGiftElectionGuard.
        if (($release['mode'] ?? null) === 'capital' && $line !== $release['receipt_line_id'] && ($release['receipt_carried'] ?? false) !== true) {
            self::invalid('Čerpání fondu musí odkazovat na přijetí, ze kterého modul fondů čerpá.', 'facts.receipt.line_id');
        }
        return $receipt;
    }

    private static function membership(string $profile, array $facts, array $ordinary): array
    {
        if (!is_bool($facts['qualifying_membership'] ?? null)) self::invalid('Zákonné podmínky osvobození členského příspěvku musí být výslovně posouzené.', 'facts.qualifying_membership');
        return $facts['qualifying_membership'] && in_array($profile, self::PUBLIC_BENEFIT_PROFILES, true)
            ? ['regime' => 'exempt', 'method' => 'none', 'legal_basis' => 'zdp_19_1a_2'] : $ordinary;
    }

    private static function publicGrant(string $profile, array $facts, bool $investment, array $ordinary): array
    {
        if (($facts['public_budget'] ?? null) !== true) self::invalid('Veřejný zdroj dotace musí být doložen.', 'facts.public_budget');
        if ($profile === 'svj') return ['regime' => 'out_of_scope', 'method' => 'none', 'legal_basis' => 'zdp_18_2f_1'];
        if ($profile === 'narrow_vpp' || ($profile === 'broad_vpp' && $investment)) {
            return ['regime' => 'out_of_scope', 'method' => 'none', 'legal_basis' => $profile === 'narrow_vpp' ? 'zdp_18a_1b' : 'zdp_18a_5'];
        }
        return $ordinary;
    }

    private static function interest(string $profile, array $facts, array $ordinary): array
    {
        if (($facts['domestic_bank_account'] ?? null) !== true) self::invalid('Bankovní srážkový režim vyžaduje doložený účet nebo vklad u tuzemské banky.', 'facts.domestic_bank_account');
        if ($profile === 'svj') return self::collectionInterest($facts) ?? ['regime' => 'subject', 'method' => 'final_withholding', 'legal_basis' => 'zdp_36_5b'];
        if ($profile !== 'narrow_vpp') return self::collectionInterest($facts) ?? $ordinary;
        if (!array_key_exists('foundation_endowment', $facts) || !is_bool($facts['foundation_endowment'])) self::invalid('U úroku musí být doloženo, zda jde o nadační jistinu.', 'facts.foundation_endowment');
        if ($facts['foundation_endowment']) {
            if (($facts['foundation_purpose_only'] ?? null) !== true) self::invalid('Osvobození výnosu nadační jistiny vyžaduje doložení použití výhradně pro účel nadace.', 'facts.foundation_purpose_only');
            return ['regime' => 'exempt', 'method' => 'none', 'legal_basis' => 'zdp_19_1r'];
        }
        return self::collectionInterest($facts) ?? ['regime' => 'subject', 'method' => 'final_withholding', 'legal_basis' => 'zdp_36_5'];
    }

    /**
     * Úrok z prostředků veřejné sbírky pořádané k účelům § 15 odst. 1 a § 20 odst. 8 ZDP je osvobozený u každého
     * pořadatele (§ 19 odst. 1 písm. y ZDP). Fakt je nepovinný a bez něj platí dosavadní zařazení: rozhodnutí uložená
     * před jeho zavedením se přepočítají beze změny, proto se verze pravidel (`VERSION`) nemění.
     *
     * @return ?array{regime:string, method:string, legal_basis:string}
     */
    private static function collectionInterest(array $facts): ?array
    {
        $collection = $facts['public_collection'] ?? null;
        if ($collection === null || $collection === false) return null;
        if ($collection !== true) self::invalid('Údaj o veřejné sbírce musí být ano nebo ne.', 'facts.public_collection');
        if (($facts['public_collection_purpose'] ?? null) !== true) self::invalid('Osvobození úroku z veřejné sbírky vyžaduje doložení, že se sbírka koná k účelu podle § 15 odst. 1 nebo § 20 odst. 8 ZDP. Jinak u veřejné sbírky zvolte ne.', 'facts.public_collection_purpose');
        return ['regime' => 'exempt', 'method' => 'none', 'legal_basis' => 'zdp_19_1y'];
    }

    public static function svjClassification(array $source,array $decision,array $classification,string $profile):array
    {
        $owner=$source['svj_owner_facts']??null;$title=$decision['title']??'';
        if($owner===null){if(in_array($title,self::SVJ_OWNER_TITLES,true))self::invalid('Platba SVJ vyžaduje přesný nativní právní podklad.', 'title');return$classification;}
        if($profile!=='svj'||($owner['kind']??null)!==$source['kind'])self::invalid('Právní podklad SVJ nesouhlasí s postavením nebo druhem zdroje.');
        $legal=$owner['legal_basis']??null;$expected=self::svjOwnerTitle($owner)??throw new NonprofitTaxAssessmentException('nonprofit_tax_facts_incomplete','Právní podklad SVJ nemá podporovaný zákonný titul.');
        if($source['kind']==='revenue'){
            if($title!==$expected||$classification['regime']!=='out_of_scope'||$classification['method']!=='none')self::invalid('Doloženou platbu správy nebo služby SVJ nelze posoudit jako zdanitelný příjem.', 'title');
            return['regime'=>'out_of_scope','method'=>'none','legal_basis'=>$legal];
        }
        $related=$owner['related_out_of_scope_cents']??abs($source['amount_cents']);
        // Nulovou uznatelnou část hlídá J6AuthoritativeCalculator::classifyDecision (deductibleZeroReason).
        if(!is_int($related)||$related!==abs($source['amount_cents']))self::invalid('Celý doložený náklad správy nebo služby mimo předmět daně je daňově neuznatelný bez ohledu na čerpání záloh.', 'deductible_cents');
        return$classification;
    }

    public static function cumulativeFundingOverlap(int $funded, int $excluded, int $cost, int $deductible): void
    {
        if ($excluded < max(0, $funded + $deductible - $cost)) {
            self::invalid('Financovaná neuznatelná část nákladu je mezi zdroji nebo opravami použita opakovaně.');
        }
    }

    /** @param ?string $field cesta pole v rozhodnutí řádku ({@see invalid()}) */
    public static function evidence(mixed $value, ?string $field = null): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 2000) self::invalid('Chybí průkazný podklad rozhodnutí.', $field);
        return trim($value);
    }

    public static function canonicalJson(array $value): string
    {
        $sort = static function (array $items) use (&$sort): array {
            if (!array_is_list($items)) ksort($items, SORT_STRING);
            foreach ($items as &$item) if (is_array($item)) $item = $sort($item);
            return $items;
        };
        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function hash(array $value): string
    {
        return hash('sha256', self::canonicalJson($value));
    }

    /**
     * Odmítnutí podkladů posouzení. `$field` je tečková cesta pole v rozhodnutí řádku (`facts.receipt.regime`), které
     * chybu způsobilo: odpověď ho nese (NonprofitTaxAssessmentException::details), editor ukáže chybu u pole.
     */
    public static function invalid(string $message, ?string $field = null): never
    {
        throw new NonprofitTaxAssessmentException('nonprofit_tax_facts_incomplete', $message, field: $field);
    }

    /** Neúplné posouzení konkrétního zdrojového řádku: odpověď nese `source_id` a pole, které je potřeba doplnit, případně další údaje `$context`. */
    public static function invalidRow(string $message, string $sourceId, string $field, array $context = []): never
    {
        throw new NonprofitTaxAssessmentException('nonprofit_tax_facts_incomplete', $message, field: $field, sourceId: $sourceId, context: $context);
    }
}
