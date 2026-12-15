<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Tests\Support\J6CalculatorFactory;
use PHPUnit\Framework\TestCase;

/**
 * Pořadí krácení nákladu podle ročního testu činnosti (§ 18a odst. 1 písm. a) a odst. 3, § 25 odst. 1 písm. i) ZDP):
 * čerpání modulu fondů na náklad (`fund_release.mode` = `capital`, `cost_line_id`) krátí náklad stejně jako přímý dar,
 * který náklad financuje (vazba financování). Stejný ekonomický stav – dar 200 v činnosti a náklad hrazený z něj –
 * dává tentýž výsledek skupiny nákladu (režim a náklady testu) i řádku nákladu, u nákladu jiné činnosti i téže činnosti:
 * čerpání daru na majetek v nepodnikatelské činnosti úzkého VPP, jehož režim určí roční test tohoto roku (`pending`),
 * proti přímému daru v testu, s přijetím na fond z dřívějšího roku i s přijetím v témže posouzení.
 * Totéž platí pro zúčtování neosvobozeného daru mimo majetek, které převezme výsledek ročního testu přijetí v témže
 * posouzení (`takeover`): rozhoduje činnost a skupina přijetí.
 */
final class J6CapitalReleaseTestOrderTest extends TestCase
{
    private const string EVIDENCE = 'Syntetický doklad';

    private array $snapshot;
    private array $assessment;

    /**
     * Činnost 2: výnos 500, dar 200, náklad 1 000 (mimo předmět daně). Činnost 1: výnos 500, náklad 600 hrazený darem
     * 200. Náklad činnosti 1 se krátí před jejím testem (600 − 200 = 400 < 500 → předmět daně); krácení až po testu by
     * činnost 1 dalo mimo předmět daně (500 < 600). Činnost nákladu má nižší id, takže ji před činností daru řadí jen
     * závislost činností (bez ní by se řešila první).
     */
    public function testCapitalReleaseReducesCostOfAnotherActivityBeforeItsTestLikeDirectGift(): void
    {
        foreach (['prior', 'tested', 'takeover'] as $receipt) {
            $outcomes = [];
            foreach (['direct', 'capital'] as $variant) {
                $this->start();
                $this->source('line:1', 'revenue', 50000, 2, ['title' => 'nonbusiness']);
                $this->source('line:6', 'expense', 100000, 2, $this->cost(100000));
                $this->source('line:4', 'revenue', 50000, 1, ['title' => 'nonbusiness']);
                $this->source('line:5', 'expense', 60000, 1, $this->cost(60000));
                $this->gift($variant, $receipt, 2, 'line:5', 20000);
                $outcomes[$variant] = $this->outcome(1, 'line:5');
            }
            self::assertSame(['subject', 40000, 'subject', 40000], $outcomes['direct'], $receipt);
            self::assertSame($outcomes['direct'], $outcomes['capital'], $receipt);
        }
    }

    /**
     * Náklad téže činnosti: výnos 500, dar 200, náklad 1 000 hrazený darem 200. Podmíněné řešení s krácením v testu:
     * mimo předmět daně 700 < 800 (potvrdí se), předmět daně 700 < 1 000 (spor) → mimo předmět daně, náklady testu 800.
     */
    public function testCapitalReleaseReducesCostOfItsOwnActivityThroughConditionalCycleLikeDirectGift(): void
    {
        foreach (['prior', 'tested', 'takeover'] as $receipt) {
            $outcomes = [];
            foreach (['direct', 'capital'] as $variant) {
                $this->start();
                $this->source('line:1', 'revenue', 50000, 1, ['title' => 'nonbusiness']);
                $this->source('line:5', 'expense', 100000, 1, $this->cost(100000));
                $this->gift($variant, $receipt, 1, 'line:5', 20000);
                $outcomes[$variant] = $this->outcome(1, 'line:5');
            }
            self::assertSame(['out_of_scope', 80000, 'out_of_scope', 0], $outcomes['direct'], $receipt);
            self::assertSame($outcomes['direct'], $outcomes['capital'], $receipt);
        }
    }

    /**
     * Náklad téže činnosti bez jediného řešení: výnos 0, dar 600, náklad 800. Mimo předmět daně: 600 > 800 − 600
     * (spor), předmět daně: 600 < 800 (spor) → samostatné posouzení u přímého daru i u čerpání modulu fondů.
     */
    public function testCycleWithoutSingleSolutionNeedsReviewForCapitalReleaseLikeDirectGift(): void
    {
        foreach (['prior', 'tested', 'takeover'] as $receipt) {
            foreach (['direct', 'capital'] as $variant) {
                $this->start();
                $this->source('line:5', 'expense', 80000, 1, $this->cost(80000));
                $this->gift($variant, $receipt, 1, 'line:5', 60000);
                self::assertSame('nonprofit_tax_review_required', $this->failure(), $receipt . ' ' . $variant);
            }
        }
    }

    /**
     * Čerpání nad náklad, ke kterému patří, je chybou podkladů se stejným kódem v kruhové závislosti (náklad téže činnosti)
     * i mimo ni (náklad jiné činnosti), nezávisle na výsledku testu (činnost čerpání mimo předmět daně i zdanitelná).
     */
    public function testCapitalReleaseOverCostFailsWithTheSameCodeInsideAndOutsideCycle(): void
    {
        foreach ([['prior', null], ['tested', null], ['takeover', null], ['takeover', 'out_of_scope']] as [$receipt, $declared]) {
            foreach ([[1, 50000, 'téže činnosti'], [2, 50000, 'jiné činnosti'], [2, 500000, 'jiné činnosti, čerpání zdanitelné']] as [$activity, $revenue, $case]) {
                $this->start();
                $this->source('line:1', 'revenue', $revenue, 1, ['title' => 'nonbusiness']);
                $this->source('line:6', 'expense', 100000, 1, $this->cost(100000));
                $this->source('line:5', 'expense', 10000, $activity, $this->cost(10000));
                $this->gift('capital', $receipt, 1, 'line:5', 20000, $declared);
                self::assertSame('nonprofit_tax_facts_incomplete', $this->failure(), $receipt . ' ' . ($declared ?? '') . ': ' . $case);
                // Neosvobozený dar v testu: hláška nesmí mluvit o osvobozeném daru.
                self::assertSame('Čerpání daru z fondu přesahuje náklad, ke kterému patří.', $this->failureMessage(), $receipt . ': ' . $case);
            }
        }
    }

    /**
     * Čerpání 600 a přímý dar 500 téže činnosti na náklad 1 000: dohromady přesahují náklad. Zůstane-li náklad uznatelný
     * (náklad jiné činnosti), je to chyba podkladů. Je-li náklad v téže činnosti a činnost vyjde mimo předmět daně
     * (další náklad 5 000), je náklad neuznatelný celý a krácení se jen zaznamená, v kruhu i mimo něj stejně.
     */
    public function testCapitalReleaseWithFundingLinkOverCostFailsOnlyWhenCostStaysDeductible(): void
    {
        foreach (['prior', 'tested', 'takeover'] as $receipt) {
            foreach ([2 => 'nonprofit_tax_facts_incomplete', 1 => 'bez chyby'] as $activity => $expected) {
                $this->start();
                $this->source('line:1', 'revenue', 50000, 1, ['title' => 'nonbusiness']);
                $this->source('line:6', 'expense', 500000, 1, $this->cost(500000));
                $this->source('line:4', 'revenue', 500000, 2, ['title' => 'nonbusiness']);
                $this->source('line:5', 'expense', 100000, $activity, $this->cost(100000));
                $this->gift('capital', $receipt, 1, 'line:5', 60000);
                $facts = ['claim_exemption' => false, 'asset_purpose' => false, 'income_treatment' => 'nonbusiness_activity',
                    'income_attribution_evidence' => self::EVIDENCE];
                $this->source('line:7', 'revenue', 50000, 1, ['title' => 'gift', 'facts' => $facts]);
                $this->assessment['funding'][] = ['source_id' => 'line:7', 'cost_id' => 'line:5', 'amount_cents' => 50000, 'evidence' => self::EVIDENCE];
                self::assertSame($expected, $this->failure(), $receipt . ' ' . $activity);
            }
            self::assertSame(['out_of_scope', 0], array_slice($this->outcome(1, 'line:5'), 2), $receipt);
        }
    }

    /**
     * Kruh přes dvě činnosti se smíšenými hranami: dar 200 činnosti 1 hradí náklad 1 000 činnosti 2 a dar 200 činnosti 2
     * hradí náklad 600 činnosti 1; obě činnosti mají výnos 500. Jediné řešení: činnost 1 předmět daně (náklad testu
     * 600 − 200), činnost 2 mimo předmět daně (náklad 1 000 bez krácení). Hrana čerpáním modulu fondů dává totéž co
     * hrana přímým darem, v libovolné kombinaci.
     */
    public function testMixedCycleOfCapitalReleaseAndDirectGiftMatchesDirectGifts(): void
    {
        $outcomes = [];
        foreach ([['direct', 'direct'], ['capital', 'direct'], ['direct', 'capital'], ['capital', 'capital']] as [$first, $second]) {
            $this->start();
            $this->source('line:1', 'revenue', 50000, 1, ['title' => 'nonbusiness']);
            $this->source('line:5', 'expense', 60000, 1, $this->cost(60000));
            $this->source('line:4', 'revenue', 50000, 2, ['title' => 'nonbusiness']);
            $this->source('line:6', 'expense', 100000, 2, $this->cost(100000));
            $this->edge($first, 1, 'line:6', 20000, 7, 12);
            $this->edge($second, 2, 'line:5', 20000, 8, 13);
            $out = J6CalculatorFactory::legacy()->calculate($this->snapshot, $this->assessment);
            $groups = array_column($out['activities'], null, 'activity_kind_id');
            $outcomes[$first . '+' . $second] = [$groups[1]['regime'], $groups[1]['cost_cents'], $groups[2]['regime'], $groups[2]['cost_cents']];
        }
        self::assertSame(['subject', 40000, 'out_of_scope', 100000], $outcomes['direct+direct']);
        foreach ($outcomes as $case => $outcome) self::assertSame($outcomes['direct+direct'], $outcome, $case);
    }

    /**
     * Dar činnosti `$activity` na náklad `$cost`: přímý dar s vazbou financování (`direct`), čerpání modulu fondů s přijetím
     * z dřívějšího roku (`capital`), nebo ruční zúčtování neosvobozeného daru mimo majetek s přijetím v témže posouzení
     * (`release`, řádek přijetí `$receiptLine`), které převezme výsledek testu přijetí a náklad financuje vazbou financování.
     */
    private function edge(string $variant, int $activity, string $cost, int $amount, int $line, int $receiptLine): void
    {
        $facts = ['claim_exemption' => false, 'asset_purpose' => $variant === 'capital', 'income_treatment' => 'nonbusiness_activity',
            'income_attribution_evidence' => self::EVIDENCE];
        if ($variant === 'direct') {
            $this->source('line:' . $line, 'revenue', $amount, $activity, ['title' => 'gift', 'facts' => $facts]);
            $this->assessment['funding'][] = ['source_id' => 'line:' . $line, 'cost_id' => $cost, 'amount_cents' => $amount, 'evidence' => self::EVIDENCE];
            return;
        }
        if ($variant === 'release') {
            $this->source('line:' . $receiptLine, 'receipt', $amount, $activity, ['title' => 'gift', 'facts' => $facts]);
            $this->source('line:' . $line, 'revenue', $amount, $activity, ['title' => 'gift', 'facts' => ['claim_exemption' => false,
                'asset_purpose' => false, 'receipt' => ['line_id' => $receiptLine]]],
                ['fund_release' => ['mode' => 'manual', 'receipt_line_id' => $receiptLine, 'capital_endowment' => false]]);
            $this->assessment['funding'][] = ['source_id' => 'line:' . $line, 'cost_id' => $cost, 'amount_cents' => $amount, 'evidence' => self::EVIDENCE];
            return;
        }
        $this->source('line:' . $line, 'revenue', $amount, $activity, ['title' => 'gift', 'facts' => $facts + ['receipt' => ['line_id' => $receiptLine]]],
            ['fund_release' => ['mode' => 'capital', 'receipt_line_id' => $receiptLine, 'cost_line_id' => (int) substr($cost, 5), 'capital_endowment' => false]]);
    }

    /**
     * Čerpání 600 (činnost 1 mimo předmět daně) a přímý dar 500 téže činnosti na náklad 1 000 činnosti 2 bez výnosu
     * s dalším nákladem 50: náklad přesahující čerpání a financování se v testu počítá nulou, ne záporně. Činnost 2 tak
     * vyjde mimo předmět daně (0 < 50) a celý náklad je neuznatelný; záporný náklad by jí přidal přebytek a test otočil.
     */
    public function testCostOverdrawnByCapitalReleaseAndFundingCountsAsZeroInTest(): void
    {
        foreach (['prior', 'tested', 'takeover'] as $receipt) {
            foreach (['direct', 'release'] as $funding) {
                $this->start();
                $this->source('line:1', 'revenue', 10000, 1, ['title' => 'nonbusiness']);
                $this->source('line:6', 'expense', 500000, 1, $this->cost(500000));
                $this->source('line:8', 'expense', 5000, 2, $this->cost(5000));
                $this->source('line:5', 'expense', 100000, 2, $this->cost(100000));
                $this->gift('capital', $receipt, 1, 'line:5', 60000);
                $this->edge($funding, 1, 'line:5', 50000, 7, 12);
                self::assertSame(['out_of_scope', 5000, 'out_of_scope', 0], $this->outcome(2, 'line:5'), $receipt . ' ' . $funding);
            }
        }
    }

    /**
     * Totéž v kruhu téže činnosti: výnos 850, čerpání 600 a přímý dar 500 na náklad 1 000, další náklad 2 000. Předpoklad
     * mimo předmět daně: náklad 1 000 se v testu počítá nulou, 1 950 < 2 000 (potvrdí se); ostatní předpoklady vedou ke
     * sporu → mimo předmět daně a náklad neuznatelný celý. Se záporným nákladem (−100) by kruh neměl řešení.
     */
    public function testCostOverdrawnInCycleCountsAsZeroInTest(): void
    {
        foreach (['prior', 'tested', 'takeover'] as $receipt) {
            foreach (['direct', 'release'] as $funding) {
                $this->start();
                $this->source('line:1', 'revenue', 85000, 1, ['title' => 'nonbusiness']);
                $this->source('line:6', 'expense', 200000, 1, $this->cost(200000));
                $this->source('line:5', 'expense', 100000, 1, $this->cost(100000));
                $this->gift('capital', $receipt, 1, 'line:5', 60000);
                $this->edge($funding, 1, 'line:5', 50000, 7, 12);
                self::assertSame(['out_of_scope', 200000, 'out_of_scope', 0], $this->outcome(1, 'line:5'), $receipt . ' ' . $funding);
            }
        }
    }

    /**
     * Čerpání s pevným zdanitelným zařazením (příjem zdaňovaný samostatně) náklad nekrátí, kontrola čerpání nad náklad se
     * na ně proto nevztahuje; vztahuje se jen na čerpání, které náklad krátí nebo krátit může (výsledek testu).
     */
    public function testFixedSubjectCapitalReleaseOverCostDoesNotRestrictCost(): void
    {
        $this->start();
        $this->source('line:1', 'revenue', 50000, 1, ['title' => 'nonbusiness']);
        $this->source('line:5', 'expense', 10000, 2, $this->cost(10000));
        $this->source('line:3', 'revenue', 20000, 1, ['title' => 'gift', 'facts' => ['claim_exemption' => false, 'asset_purpose' => true,
            'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => self::EVIDENCE, 'receipt' => ['line_id' => 2]]],
            ['fund_release' => ['mode' => 'capital', 'receipt_line_id' => 2, 'cost_line_id' => 5, 'capital_endowment' => false]]);
        self::assertSame('bez chyby', $this->failure());
    }

    /**
     * Činnost daru vyjde předmětem daně (výnos 5 000, dar 200, náklad 1 000): zdanitelný dar náklad činnosti 2 (výnos 700,
     * náklad 600, předmět daně) nekrátí, uznatelných zůstane 600. Čerpání i zúčtování s převzetím výsledku přijetí (neuvedeným
     * i uvedeným „předmět daně“) dávají totéž co přímý dar; převzaté zúčtování přijetí zdaněného v témže roce se podruhé
     * nezahrnuje (§ 23 odst. 4 písm. d) ZDP).
     */
    public function testSubjectGiftDoesNotRestrictCostLikeDirectGift(): void
    {
        $outcomes = [];
        foreach (['direct' => 'prior', 'capital' => 'tested', 'takeover' => 'takeover', 'declared' => 'takeover'] as $case => $receipt) {
            $this->start();
            $this->source('line:1', 'revenue', 500000, 1, ['title' => 'nonbusiness']);
            $this->source('line:6', 'expense', 100000, 1, $this->cost(100000));
            $this->source('line:4', 'revenue', 70000, 2, ['title' => 'nonbusiness']);
            $this->source('line:5', 'expense', 60000, 2, $this->cost(60000));
            $this->gift($case === 'direct' ? 'direct' : 'capital', $receipt, 1, 'line:5', 20000, $case === 'declared' ? 'subject' : null);
            $out = J6CalculatorFactory::legacy()->calculate($this->snapshot, $this->assessment);
            $rows = array_column($out['rows'], null, 'id');
            $outcomes[$case] = $this->outcome(2, 'line:5');
            $release = $rows[$case === 'direct' ? 'line:2' : 'line:3']['classification'];
            self::assertSame('subject', $release['regime'], $case);
            if (in_array($case, ['takeover', 'declared'], true)) self::assertSame(['already_taxed', 'zdp_23_4d'], [$release['method'], $release['legal_basis']], $case);
        }
        self::assertSame(['subject', 60000, 'subject', 60000], $outcomes['direct']);
        foreach ($outcomes as $case => $outcome) self::assertSame($outcomes['direct'], $outcome, $case);
    }

    private function start(): void
    {
        $this->snapshot = ['period' => ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], 'sources' => []];
        $this->assessment = ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'], 'activities' => [], 'decisions' => [], 'funding' => []];
    }

    /**
     * Dar činnosti v testu hradící náklad: přímo do výnosů s vazbou financování, nebo čerpání modulu fondů na náklad.
     * Čerpání je dar na majetek, jehož výnos jde do testu tohoto roku; přijetí na fond je z dřívějšího roku (`prior`),
     * nebo řádek téhož posouzení (`tested`). U `takeover` je čerpání neosvobozený dar mimo majetek s přijetím v témže
     * posouzení, jehož výsledek testu převezme; `$declared` je u něj uvedený výsledek testu přijetí (`receipt.regime`).
     */
    private function gift(string $variant, string $receipt, int $activity, string $cost, int $amount, ?string $declared = null): void
    {
        $facts = ['claim_exemption' => false, 'asset_purpose' => false, 'income_treatment' => 'nonbusiness_activity',
            'income_attribution_evidence' => self::EVIDENCE];
        if ($variant === 'direct') {
            $this->source('line:2', 'revenue', $amount, $activity, ['title' => 'gift', 'facts' => $facts]);
            $this->assessment['funding'][] = ['source_id' => 'line:2', 'cost_id' => $cost, 'amount_cents' => $amount, 'evidence' => self::EVIDENCE];
            return;
        }
        $release = ['fund_release' => ['mode' => 'capital', 'receipt_line_id' => 2, 'cost_line_id' => (int) substr($cost, 5), 'capital_endowment' => false]];
        if ($receipt === 'takeover') {
            $this->source('line:2', 'receipt', $amount, $activity, ['title' => 'gift', 'facts' => $facts]);
            $this->source('line:3', 'revenue', $amount, $activity, ['title' => 'gift', 'facts' => ['claim_exemption' => false,
                'asset_purpose' => false, 'receipt' => ['line_id' => 2] + ($declared === null ? [] : ['regime' => $declared])]], $release);
            return;
        }
        $facts = ['asset_purpose' => true] + $facts;
        if ($receipt === 'tested') $this->source('line:2', 'receipt', $amount, $activity, ['title' => 'gift', 'facts' => $facts]);
        $this->source('line:3', 'revenue', $amount, $activity, ['title' => 'gift', 'facts' => $facts + ['receipt' => ['line_id' => 2]]], $release);
    }

    private function cost(int $deductible): array
    {
        return ['title' => 'nonbusiness_cost', 'deductible_cents' => $deductible, 'legal_basis' => 'zdp_24_1'];
    }

    private function source(string $id, string $kind, int $amount, int $activity, array $decision, array $extra = []): void
    {
        $this->snapshot['sources'][] = $extra + ['id' => $id, 'line_id' => (int) substr($id, 5), 'kind' => $kind, 'amount_cents' => $amount,
            'activity' => 'main', 'activity_kind_id' => $activity, 'tax_regime' => 'subject'];
        $this->assessment['activities'][$activity] ??= ['evidence' => 'Věcně samostatná činnost ' . $activity];
        $this->assessment['decisions'][$id] = $decision + ['evidence' => self::EVIDENCE];
    }

    /** @return array{0:string, 1:int, 2:string, 3:int} režim a náklady testu skupiny, režim a uznatelná část nákladu */
    private function outcome(int $activity, string $cost): array
    {
        $out = J6CalculatorFactory::legacy()->calculate($this->snapshot, $this->assessment);
        $groups = array_column($out['activities'], null, 'activity_kind_id');
        $rows = array_column($out['rows'], null, 'id');
        self::assertArrayHasKey($activity, $groups, json_encode($out['activities']));
        return [$groups[$activity]['regime'], $groups[$activity]['cost_cents'], $rows[$cost]['classification']['regime'], $rows[$cost]['deductible_cents']];
    }

    private function failureMessage(): ?string
    {
        try {
            J6CalculatorFactory::legacy()->calculate($this->snapshot, $this->assessment);
        } catch (NonprofitTaxAssessmentException $failure) {
            return $failure->getMessage();
        }
        return null;
    }

    private function failure(): string
    {
        try {
            J6CalculatorFactory::legacy()->calculate($this->snapshot, $this->assessment);
        } catch (NonprofitTaxAssessmentException $failure) {
            return $failure->errorCode;
        }
        return 'bez chyby';
    }
}
