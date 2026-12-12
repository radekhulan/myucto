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
     * Pole nejvyšší úrovně s prázdným řetězcem nebo null je neuvedené: pravidla část polí čtou přes `array_key_exists`
     * (uvedený konečný režim úbytku fondu nebo zúčtování daru se musí shodovat s výsledkem), takže prázdná hodnota
     * z formuláře by se jinak počítala jako uvedená. Jediné místo této normalizace: uložení rozhodnutí do konceptu
     * (J6AssessmentDraftService::patchDecisions) i vstup pravidel (J6AuthoritativeCalculator::classifyRow
     * a classifyDecision), protože uložené koncepty prázdné hodnoty obsahovat mohou.
     *
     * @param array<string,mixed> $decision
     * @return array<string,mixed>
     */
    public static function normalize(array $decision): array
    {
        foreach (array_keys(self::TOP) as $field) {
            if (array_key_exists($field, $decision) && ($decision[$field] === '' || $decision[$field] === null)) unset($decision[$field]);
        }
        return $decision;
    }

    public static function classify(string $field, bool $inFacts = false): string
    {
        return ($inFacts ? self::FACTS : self::TOP)[$field] ?? self::CHOICE;
    }

    /**
     * Rozdělí payload na část nezávislou na postavení a seznam polí k výslovné revizi.
     *
     * @return array{facts: array<string,mixed>, review: list<string>} review = cesty polí (`facts.claim_exemption`)
     */
    public static function split(array $payload): array
    {
        $kept = [];
        $review = [];
        foreach ($payload as $field => $value) {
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
