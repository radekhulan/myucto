<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Výběr právního titulu v konceptu (NonprofitTaxRules::decisionTitles) a kontrola titulu ve výpočtu
 * (J6AuthoritativeCalculator::classifyDecision) se shodují: každý nabízený titul pravidla přijmou, každý jiný odmítnou.
 * Pro každé postavení (pravidla i ruční metoda s doloženým druhem) a každý druh řádku. Rozhodnutí nese úplná
 * skutková zjištění, aby o přijetí rozhodl jen titul.
 */
final class NonprofitDecisionTitlesTest extends TestCase
{
    private const EVIDENCE = 'Syntetický doklad';

    /** @return iterable<string, array{string, bool, string}> */
    public static function postures(): iterable
    {
        foreach (NonprofitTaxRules::PROFILES as $profile) yield 'pravidla ' . $profile => [$profile, false, $profile];
        foreach ([...NonprofitTaxRules::PROFILES, 'documented'] as $asserted) yield 'ruční ' . $asserted => ['documented', true, $asserted];
    }

    #[DataProvider('postures')]
    public function testOfferedTitlesAreExactlyTheAcceptedOnes(string $profile, bool $manual, string $asserted): void
    {
        $titles = NonprofitTaxRules::decisionTitles($profile, $asserted);
        $all = array_values(array_unique([...NonprofitTaxRules::REVENUE_TITLES, ...NonprofitTaxRules::EXPENSE_TITLES,
            ...NonprofitTaxRules::RECEIPT_TITLES, ...NonprofitTaxRules::FUND_DECREASE_TITLES, 'unknown_title']));
        $kinds = ['revenue' => self::source('revenue'), 'fund_release' => self::source('revenue') + ['fund_release' => ['mode' => 'manual']],
            'expense' => self::source('expense'), 'receipt' => self::source('receipt'), 'fund_decrease' => self::source('fund_decrease')];
        foreach ($kinds as $kind => $source) {
            foreach ($all as $title) {
                self::assertSame(in_array($title, $titles[$kind], true), self::accepted($source, $title, $profile, $manual, $asserted),
                    "{$kind} / {$title}: nabídka a pravidla se liší.");
            }
        }
        // Výnos s nativním podkladem SVJ: jen titul podle podkladu a jen u SVJ.
        foreach (NonprofitTaxRules::SVJ_OWNER_TITLES as $legal => $expected) {
            $source = self::source('revenue') + ['svj_owner_facts' => ['kind' => 'revenue', 'legal_basis' => $legal]];
            foreach ($all as $title) {
                self::assertSame(($titles['svj_owner'][$legal] ?? null) === $title, self::accepted($source, $title, $profile, $manual, $asserted),
                    "svj_owner {$legal} / {$title}: nabídka a pravidla se liší.");
            }
        }
    }

    public function testSvjTitlesOnlyForSvjAndWithholdingCostOnlyForPublicBenefit(): void
    {
        self::assertSame(['zdp_18_2f_2' => 'svj_management_payment', 'zdp_18_2f_3' => 'svj_service_payment'], NonprofitTaxRules::decisionTitles('svj', 'svj')['svj_owner']);
        self::assertSame([], NonprofitTaxRules::decisionTitles('broad_vpp', 'broad_vpp')['svj_owner']);
        self::assertNotContains('withholding_interest_cost', NonprofitTaxRules::decisionTitles('svj', 'svj')['expense']);
        self::assertContains('withholding_interest_cost', NonprofitTaxRules::decisionTitles('narrow_vpp', 'narrow_vpp')['expense']);
    }

    /**
     * Větev řádku podkladu (decision_kinds v odpovědích plochy) je ta, kterou použije validace: tituly větve ze schématu
     * pravidla na takovém řádku přijmou, odkaz na přijetí patří jen ke zúčtování fondu a platba SVJ má jediný titul.
     */
    public function testDecisionBranchOfEachSourceKind(): void
    {
        $base = self::source('revenue');
        $cases = [
            [$base, ['decision_kind' => 'revenue']],
            [['fund_release' => ['mode' => 'manual']] + $base, ['decision_kind' => 'fund_release']],
            [['fund_release' => ['mode' => 'capital', 'receipt_line_id' => 7]] + $base, ['decision_kind' => 'fund_release']],
            [['svj_owner_facts' => ['kind' => 'revenue', 'legal_basis' => 'zdp_18_2f_2']] + $base, ['decision_kind' => 'svj_owner', 'decision_title_fixed' => 'svj_management_payment']],
            [['svj_owner_facts' => ['kind' => 'revenue', 'legal_basis' => 'zdp_18_2f_3']] + $base, ['decision_kind' => 'svj_owner', 'decision_title_fixed' => 'svj_service_payment']],
            [['svj_owner_facts' => ['kind' => 'revenue', 'legal_basis' => 'jiný']] + $base, ['decision_kind' => 'svj_owner', 'decision_title_fixed' => null]],
            [self::source('expense'), ['decision_kind' => 'expense', 'deductible_fixed_zero' => false]],
            [['mandatory_non_deductible' => true] + self::source('expense'), ['decision_kind' => 'expense', 'deductible_fixed_zero' => true]],
            [['svj_owner_facts' => ['kind' => 'expense', 'legal_basis' => 'zdp_18_2f_3']] + self::source('expense'), ['decision_kind' => 'expense', 'deductible_fixed_zero' => true]],
            [self::source('receipt'), ['decision_kind' => 'receipt']],
            [self::source('fund_decrease'), ['decision_kind' => 'fund_decrease']],
            [self::source('jiný'), ['decision_kind' => null]],
        ];
        $titles = NonprofitTaxRules::decisionTitles('svj', 'svj');
        $all = array_values(array_unique([...NonprofitTaxRules::REVENUE_TITLES, ...NonprofitTaxRules::EXPENSE_TITLES,
            ...NonprofitTaxRules::RECEIPT_TITLES, ...NonprofitTaxRules::FUND_DECREASE_TITLES]));
        foreach ($cases as [$source, $expected]) {
            $branch = NonprofitTaxRules::decisionBranch($source);
            self::assertSame($expected, $branch, json_encode($source));
            $offered = match ($branch['decision_kind']) {
                null => [],
                'svj_owner' => array_filter([$branch['decision_title_fixed']]),
                default => $titles[$branch['decision_kind']],
            };
            foreach ($all as $title) {
                self::assertSame(in_array($title, $offered, true), self::accepted($source, $title, 'svj', false, 'svj'),
                    json_encode($source) . " / {$title}: větev řádku a validace se liší.");
            }
        }
    }

    private static function source(string $kind): array
    {
        return ['id' => 'line:1', 'line_id' => 1, 'kind' => $kind, 'amount_cents' => 10000];
    }

    private static function accepted(array $source, string $title, string $profile, bool $manual, string $asserted): bool
    {
        try {
            J6AuthoritativeCalculator::classifyDecision($source, self::decision($source, $title, $manual), $profile, $manual, $asserted);
            return true;
        } catch (NonprofitTaxAssessmentException) {
            return false;
        }
    }

    /** Rozhodnutí s úplnými zjištěními pro daný titul a druh řádku (u ruční metody konečný režim, který titulu odpovídá). */
    private static function decision(array $source, string $title, bool $manual): array
    {
        $facts = ['claim_exemption' => false, 'asset_purpose' => false, 'income_treatment' => 'separate_taxable_income',
            'income_attribution_evidence' => self::EVIDENCE, 'qualifying_membership' => false, 'public_budget' => true,
            'domestic_bank_account' => true, 'foundation_endowment' => false, 'gross_interest_cents' => $source['amount_cents'], 'withholding_cents' => 0];
        if (isset($source['fund_release']) || $source['kind'] === 'fund_decrease') $facts['receipt'] = ['line_id' => 7];
        $decision = ['title' => $title, 'evidence' => self::EVIDENCE, 'legal_basis' => self::EVIDENCE, 'facts' => $facts];
        if ($source['kind'] === 'expense') return $decision + ['deductible_cents' => 0] + ($manual ? ['final_regime' => 'subject'] : []);
        // Zúčtování daru z fondu převezme režim z přijetí (uvedený by se musel shodovat), ostatní tituly ho při ruční metodě dokládají.
        if (!$manual || $source['kind'] === 'fund_decrease' || (isset($source['fund_release']) && $title === 'gift')) return $decision;
        $outOfScope = $title === 'not_income' || isset($source['svj_owner_facts']);
        return $decision + ($outOfScope ? ['final_regime' => 'out_of_scope', 'final_method' => 'none']
            : ['final_regime' => 'subject', 'final_method' => $source['kind'] === 'receipt' ? 'unbooked_addition' : 'return']);
    }
}
