<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Service\Tax\DpfoCalculator;
use MyInvoice\Service\Tax\TaxFamilyIdentifierService;

final class DpfoEpoBusinessValidator
{
    /** @return list<string> */
    public function validate(array $result, array $podklady): array
    {
        $errors = [];
        $s7 = (array) ($result['s7'] ?? []);
        // Činnosti a NACE posuzuje jen u přílohy, která se do podání skutečně dostane
        // ({@see DpfoAppendix1Rule}, stejné pravidlo jako DpfoXmlBuilder). Bez věcné
        // náplně se Příloha č. 1 nepřikládá a nulové činnosti z profilu nic nedokládají.
        $appendix1 = DpfoAppendix1Rule::hasContent($s7);
        $activities = $appendix1 ? (array) ($s7['activities'] ?? []) : [];
        if ($appendix1 && $activities === []
            && ((float) ($s7['income'] ?? 0) > 0 || ($s7['expense_mode'] ?? '') === 'pausal')) {
            // U paušálu je hlavní činnost ve 2. oddílu části B povinná vždy, když příloha
            // vzniká (zkušební EPO: „jsou uplatněny výdaje procentem z příjmů, a přesto
            // není u hlavní činnosti v 2. oddílu části B uvedena výše příjmů/výdajů").
            $errors[] = 'DPFO: chybí položkový seznam činností §7.';
        }
        $activityIncome = 0.0;
        foreach ($activities as $activity) {
            if (!is_array($activity)) {
                continue;
            }
            $nace = preg_replace('/\D/', '', (string) ($activity['nace_code'] ?? ''));
            if ($nace === '' || strlen($nace) > 6) {
                $errors[] = 'DPFO: každá činnost §7 musí mít platný CZ-NACE.';
            }
            $activityIncome += (float) ($activity['income'] ?? 0);
        }
        if ($activities !== [] && abs($activityIncome - (float) ($s7['income'] ?? 0)) > 0.01) {
            $errors[] = 'DPFO: součet příjmů činností §7 nesouhlasí s řádkem 101.';
        }

        $profile = (array) ($podklady['profile'] ?? []);
        $modeConflict = DpfoCalculator::section7ExpenseModeConflict(
            array_values((array) ($podklady['activities'] ?? $activities)),
            ($podklady['accounting_mode'] ?? '') === 'double_entry' || !array_key_exists('use_actual_expenses', $profile)
                ? null : !empty($profile['use_actual_expenses']),
        );
        if ($modeConflict !== null) {
            $errors[] = 'DPFO: ' . $modeConflict;
        }

        $sourceActivities = $appendix1 ? (array) ($podklady['activities'] ?? $activities) : [];
        $sourceIncome = 0.0;
        $sourceActualExpenses = 0.0;
        $hasActualActivity = false;
        foreach ($sourceActivities as $activity) {
            if (!is_array($activity)) {
                continue;
            }
            $sourceIncome += (float) ($activity['income'] ?? 0);
            if (($activity['expense_mode'] ?? 'pausal') === 'actual') {
                $hasActualActivity = true;
                $sourceActualExpenses += (float) ($activity['expenses'] ?? 0);
            }
        }
        if ($sourceActivities !== [] && abs(round($sourceIncome - (float) ($podklady['s7_income'] ?? 0), 2)) > 0.01) {
            $errors[] = 'DPFO: příjmy přiřazené činnostem §7 nesouhlasí s peněžním deníkem.';
        }
        if ($hasActualActivity && abs(round($sourceActualExpenses - (float) ($podklady['s7_expenses'] ?? 0), 2)) > 0.01) {
            $errors[] = 'DPFO: skutečné výdaje přiřazené činnostem §7 nesouhlasí s peněžním deníkem.';
        }

        // §10: každá položka musí nést kód druhu příjmu podle § 10 odst. 1 ZDP
        // (sloupec 1 tabulky 2. oddílu Přílohy č. 2, `kod_dr_prij10`). Bez něj úřad
        // podání vytkne — a slovní popis ho nenahradí, ten je samostatný údaj.
        // Číselník je {@see Section10Codebook}; kód `kod10` (P/S/Z/N) je opravdu
        // volitelný, ten se tady nevynucuje.
        $missingKindCode = false;
        $missingDescription = false;
        foreach ((array) ($result['s10_items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (!Section10Codebook::isKind(Section10Codebook::normalizeKind($item['kind_code'] ?? ''))) {
                $missingKindCode = true;
            }
            // Popis druhu příjmu — `text` je dnešní klíč, `kind` historický (rozeditované
            // koncepty a starší uložená přiznání).
            if (trim((string) ($item['text'] ?? $item['kind'] ?? '')) === '') {
                $missingDescription = true;
            }
            if ((float) ($item['allowed_expenses'] ?? 0) > (float) ($item['income'] ?? 0) + 0.01) {
                $errors[] = 'DPFO: výdaje §10 překročily příjmy stejného druhu.';
            }
        }
        if ($missingKindCode) {
            $errors[] = 'DPFO: každý příjem §10 musí mít vybraný kód druhu příjmu podle § 10 odst. 1 zákona (A–H).';
        }
        if ($missingDescription) {
            $errors[] = 'DPFO: každý příjem §10 musí mít uveden samostatný druh.';
        }

        $family = (array) ($result['family'] ?? []);
        // Dítě bez uplatněných měsíců (prázdné `months`) je platný řádek tabulky č. 2 —
        // pokyny do ní řadí i děti bez zvýhodnění (nulové počty), např. kvůli slevě na
        // manžela/ku. Úplnost se proto posuzuje jen podle identifikace.
        foreach ((array) ($family['children'] ?? []) as $child) {
            if (!is_array($child)
                || trim((string) ($child['first_name'] ?? '')) === ''
                || trim((string) ($child['last_name'] ?? '')) === ''
                || (!TaxFamilyIdentifierService::hasBirthNumber($child) && empty($child['birth_date']))) {
                $errors[] = 'DPFO: neúplné identifikační údaje dítěte.';
                break;
            }
        }
        $spouse = $family['spouse'] ?? null;
        if (is_array($spouse) && (
            trim((string) ($spouse['first_name'] ?? '')) === ''
            || trim((string) ($spouse['last_name'] ?? '')) === ''
            || (!TaxFamilyIdentifierService::hasBirthNumber($spouse) && empty($spouse['birth_date']))
            || empty($spouse['income_proved'])
            || empty($spouse['shared_household_proved'])
            || empty($spouse['child_under_three_proved'])
        )) {
            $errors[] = 'DPFO: nárok na manželskou slevu není úplně doložen.';
        }
        // § 35bb ZDP a pokyny k tab. č. 2: sleva na manžela/ku se váže na dítě, které v roce
        // nebylo starší 3 let a musí být v tabulce dětí i bez uplatněného zvýhodnění. Zkušební
        // EPO bez něj slevu odmítá kritickou chybou. Dítě bez data narození (jen rodné číslo)
        // se počítá jako vyhovující — věk z rodného čísla tu neověřujeme.
        $fields = (array) ($result['fields'] ?? []);
        $year = (int) ($podklady['year'] ?? 0);
        if ($year > 0 && ((float) ($fields['kc_op15_1c'] ?? 0) > 0 || (float) ($fields['kc_manztpp'] ?? 0) > 0)) {
            $youngestAllowed = sprintf('%04d-01-01', $year - 3);
            $hasYoungChild = false;
            foreach ((array) ($family['children'] ?? []) as $child) {
                $birth = is_array($child) ? trim((string) ($child['birth_date'] ?? '')) : '';
                if (is_array($child) && ($birth === '' || substr($birth, 0, 10) >= $youngestAllowed)) {
                    $hasYoungChild = true;
                    break;
                }
            }
            if (!$hasYoungChild) {
                $errors[] = 'DPFO: sleva na manžela/manželku vyžaduje v tabulce dětí vyživované dítě, které v roce '
                    . 'nebylo starší 3 let — doplňte ho v daňovém profilu (Děti) i bez uplatněného zvýhodnění.';
            }
        }

        $closing = $s7['closing'] ?? null;
        if (DpfoTaxEvidenceRule::declaresTaxEvidence((string) ($s7['accounting_mode'] ?? ''), (string) ($s7['expense_mode'] ?? ''))) {
            if (!is_array($closing) || ($closing['status'] ?? '') !== 'final') {
                $errors[] = 'DPFO: chybí dokončená roční uzávěrka daňové evidence.';
            } elseif ((array) ($closing['unsupported_cases'] ?? []) !== []) {
                $errors[] = 'DPFO: uzávěrka obsahuje nepodporované situace vyžadující ruční zpracování.';
            }
        }

        $summary = (array) ($result['summary'] ?? []);
        if ((float) ($summary['child_bonus'] ?? 0) > 0
            && (float) ($summary['bonus_qualifying_income'] ?? 0) < (float) ($podklady['child_bonus_min_income'] ?? 0)) {
            $errors[] = 'DPFO: daňový bonus nesplňuje minimální příjmový test.';
        }
        return array_values(array_unique($errors));
    }
}
