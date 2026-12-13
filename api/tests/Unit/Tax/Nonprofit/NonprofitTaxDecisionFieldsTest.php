<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxDecisionFields;
use PHPUnit\Framework\TestCase;

final class NonprofitTaxDecisionFieldsTest extends TestCase
{
    /**
     * Každé pole rozhodnutí, které čtou pravidla výpočtu, musí být výslovně zatříděné. Nové pole
     * bez zatřídění by se při změně postavení bralo jako volba (fail closed), ale fakt by se tím
     * zbytečně zahodil; proto se třídění doplňuje spolu s pravidlem. Kontrola hledá zápisy
     * `$facts['x']`, `$decision['x']` a `['facts']['x']` v pravidlech, výpočtu a strážci voleb darů;
     * pole čtené jinou cestou nezachytí (pak platí fail closed výše).
     */
    public function testEveryDecisionFieldReadByTheRulesIsClassified(): void
    {
        $root = dirname(__DIR__, 4) . '/src/Service/Tax/Nonprofit/';
        $source = file_get_contents($root . 'NonprofitTaxRules.php') . file_get_contents($root . 'J6AuthoritativeCalculator.php')
            . file_get_contents($root . 'NonprofitGiftElectionGuard.php');
        preg_match_all("/(?:\\\$facts|\\['facts'\\])\\['([a-z_]+)'\\]/", $source, $facts);
        preg_match_all("/\\\$decision\\['([a-z_]+)'\\]/", $source, $top);
        self::assertNotEmpty($facts[1]);
        foreach (array_unique($facts[1]) as $field) self::assertArrayHasKey($field, NonprofitTaxDecisionFields::FACTS, 'facts.' . $field);
        foreach (array_diff(array_unique($top[1]), ['facts']) as $field) self::assertArrayHasKey($field, NonprofitTaxDecisionFields::TOP, $field);
    }

    /** Prázdný řetězec a null jsou neuvedené na nejvyšší úrovni i ve faktech; strukturovaný fakt bez hodnot zmizí celý. */
    public function testNormalizeDropsBlankTopFieldsAndFacts(): void
    {
        self::assertSame(['title' => 'gift', 'facts' => ['claim_exemption' => false, 'receipt' => ['line_id' => 7]]],
            NonprofitTaxDecisionFields::normalize(['title' => 'gift', 'final_regime' => '', 'facts' => ['claim_exemption' => false,
                'income_treatment' => '', 'asset_purpose' => null, 'receipt' => ['line_id' => 7, 'regime' => '']]]));
        self::assertSame(['title' => 'gift_returned', 'facts' => []],
            NonprofitTaxDecisionFields::normalize(['title' => 'gift_returned', 'facts' => ['receipt' => ['regime' => null]]]));
        self::assertSame(['title' => 'gift', 'facts' => ['claim_exemption' => false]],
            NonprofitTaxDecisionFields::normalize(['title' => 'gift', 'facts' => ['claim_exemption' => false]]));
        // Prázdná struktura (formulář bez vybraného přijetí) je neuvedený fakt.
        self::assertSame(['title' => 'gift', 'facts' => ['claim_exemption' => false]],
            NonprofitTaxDecisionFields::normalize(['title' => 'gift', 'facts' => ['claim_exemption' => false, 'receipt' => []]]));
    }

    /** Třídění pro obnovu čte rozhodnutí bez prázdných polí: neuvedená volba ani závěr revizi nevyžadují. */
    public function testSplitIgnoresBlankChoicesAndConclusions(): void
    {
        self::assertSame(['facts' => ['title' => 'business', 'facts' => ['public_budget' => true]], 'review' => []],
            NonprofitTaxDecisionFields::split(['title' => 'business', 'final_regime' => '', 'legal_basis' => null,
                'facts' => ['public_budget' => true, 'claim_exemption' => null, 'income_treatment' => '', 'receipt' => []]]));
    }

    public function testSplitKeepsFactsAndListsChoicesAndConclusions(): void
    {
        $split = NonprofitTaxDecisionFields::split(['title' => 'gift', 'evidence' => 'Syntetický doklad', 'final_regime' => 'exempt',
            'facts' => ['public_budget' => true, 'claim_exemption' => true, 'unknown_future_fact' => 1]]);
        self::assertSame(['title' => 'gift', 'evidence' => 'Syntetický doklad', 'facts' => ['public_budget' => true]], $split['facts']);
        self::assertSame(['facts.claim_exemption', 'facts.unknown_future_fact', 'final_regime'], $split['review']);
        self::assertSame(NonprofitTaxDecisionFields::CHOICE, NonprofitTaxDecisionFields::classify('unknown_future_field'));
        self::assertSame(['facts' => ['title' => 'business'], 'review' => []], NonprofitTaxDecisionFields::split(['title' => 'business']));
        // UI posílá fakta vždy; prázdná fakta revizi nevyžadují.
        self::assertSame(['facts' => ['title' => 'business'], 'review' => []], NonprofitTaxDecisionFields::split(['title' => 'business', 'facts' => []]));
    }
}
