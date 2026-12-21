<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

/**
 * Třídění polí rozhodnutí řádku J6 podle vztahu k postavení poplatníka (#451, obnova konceptu).
 *
 * - fakta (`fact`): skutečnosti o transakci, na postavení nezávisí (právní titul, doklad, veřejný zdroj,
 *   bankovní úrok, nadační jistina, cenová kohorta),
 * - volby a kvalifikace (`choice`): závisí na postavení nebo se jen pro některé postavení vůbec činí
 *   (volba osvobození daru, zákonný účel, kvalifikace členského příspěvku, příslušnost příjmu k činnosti,
 *   právní základ a uznatelná část nákladu),
 * - závěry (`conclusion`): konečný režim a způsob zdanění ručního posouzení.
 *
 * Neznámé pole je volba (fail closed): při změně postavení se nepřenese samo, jen jako návrh k potvrzení.
 * Pravidla, která z polí počítají režim, jsou v NonprofitTaxRules a J6AuthoritativeCalculator::classifyDecision;
 * pole, které tam přibude, musí přibýt i sem (hlídá NonprofitTaxDecisionFieldsTest).
 */
final class NonprofitTaxDecisionFields
{
    public const string FACT = 'fact';
    public const string CHOICE = 'choice';
    public const string CONCLUSION = 'conclusion';

    /** Pole nejvyšší úrovně payloadu rozhodnutí (kromě `facts`). */
    public const array TOP = [
        'title' => self::FACT,
        'evidence' => self::FACT,
        'cohort' => self::FACT,
        'legal_basis' => self::CHOICE,
        'deductible_cents' => self::CHOICE,
        'final_regime' => self::CONCLUSION,
        'final_method' => self::CONCLUSION,
    ];

    /** Pole uvnitř `facts`. */
    public const array FACTS = [
        'public_budget' => self::FACT,
        'domestic_bank_account' => self::FACT,
        'foundation_endowment' => self::FACT,
        'foundation_purpose_only' => self::FACT,
        // Úrok z prostředků veřejné sbírky a její účel jsou skutečnosti o transakci.
        'public_collection' => self::FACT,
        'public_collection_purpose' => self::FACT,
        'gross_interest_cents' => self::FACT,
        'withholding_cents' => self::FACT,
        // Účelové určení daru dárcem na pořízení hmotného majetku je skutečnost o daru, na postavení nezávisí.
        'asset_purpose' => self::FACT,
        // Odkaz úbytku fondu na řádek přijetí daru (vrácení, dar z fondu) je skutečnost o transakci.
        'receipt' => self::FACT,
        'claim_exemption' => self::CHOICE,
        'election_evidence' => self::CHOICE,
        'qualifying_purpose' => self::CHOICE,
        'qualifying_membership' => self::CHOICE,
        'income_treatment' => self::CHOICE,
        'income_attribution_evidence' => self::CHOICE,
    ];

    /**
     * Pole s prázdným řetězcem nebo null je neuvedené, na nejvyšší úrovni i ve `facts` (včetně polí strukturovaného
     * faktu, např. `facts.receipt.regime`): pravidla část polí čtou přes `array_key_exists` (uvedený konečný režim úbytku
     * fondu nebo zúčtování daru se musí shodovat s výsledkem) a uvedený výsledek testu přijetí se s převzatým porovnává,
     * takže prázdná hodnota z formuláře by se jinak počítala jako uvedená. Fakt s prázdným polem nebo strukturou (`[]`)
     * i strukturovaný fakt, který po odebrání prázdných polí nic neobsahuje, je neuvedený celý. Jediné místo této
     * normalizace: uložení rozhodnutí do konceptu (J6AssessmentDraftService::patchDecisions), vstup pravidel
     * (J6AuthoritativeCalculator::classifyRow a classifyDecision), řádek strážce volby daru
     * (NonprofitGiftElectionGuard::electionRow) i třídění polí při obnově ({@see split()}), protože uložené koncepty
     * prázdné hodnoty obsahovat mohou.
     *
     * @param array<string,mixed> $decision
     * @return array<string,mixed>
     */
    public static function normalize(array $decision): array
    {
        foreach (array_keys(self::TOP) as $field) {
            if (array_key_exists($field, $decision) && self::blank($decision[$field])) unset($decision[$field]);
        }
        if (is_array($decision['facts'] ?? null) && !array_is_list($decision['facts'])) {
            foreach ($decision['facts'] as $name => $value) {
                if (is_array($value) && $value !== [] && !array_is_list($value)) {
                    $value = array_filter($value, static fn (mixed $item): bool => !self::blank($item));
                    if ($value === []) {
                        unset($decision['facts'][$name]);
                        continue;
                    }
                    $decision['facts'][$name] = $value;
                } elseif ($value === [] || self::blank($value)) {
                    unset($decision['facts'][$name]);
                }
            }
        }
        return $decision;
    }

    private static function blank(mixed $value): bool
    {
        return $value === '' || $value === null;
    }

    public static function classify(string $field, bool $inFacts = false): string
    {
        return ($inFacts ? self::FACTS : self::TOP)[$field] ?? self::CHOICE;
    }

    /**
     * Rozdělí payload na část nezávislou na postavení a seznam polí k výslovné revizi. Třídí rozhodnutí bez prázdných
     * polí ({@see normalize()}): neuvedené pole revizi nevyžaduje.
     *
     * @return array{facts: array<string,mixed>, review: list<string>} review = cesty polí (`facts.claim_exemption`)
     */
    public static function split(array $payload): array
    {
        $kept = [];
        $review = [];
        foreach (self::normalize($payload) as $field => $value) {
            $field = (string) $field;
            // Prázdná fakta (UI je posílá vždy, uloží se jako []) nic nepřenášejí ani nevyžadují revizi.
            if ($field === 'facts' && $value === []) continue;
            if ($field === 'facts' && is_array($value) && !array_is_list($value)) {
                $facts = [];
                foreach ($value as $name => $item) {
                    if (self::classify((string) $name, true) === self::FACT) $facts[$name] = $item;
                    else $review[] = 'facts.' . $name;
                }
                if ($facts !== []) $kept['facts'] = $facts;
                continue;
            }
            if ($field !== 'facts' && self::classify($field) === self::FACT) $kept[$field] = $value;
            else $review[] = $field;
        }
        sort($review, SORT_STRING);
        return ['facts' => $kept, 'review' => $review];
    }
}
