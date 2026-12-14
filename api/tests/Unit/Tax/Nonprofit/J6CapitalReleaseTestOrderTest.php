<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Tests\Support\J6CalculatorFactory;
use PHPUnit\Framework\TestCase;

/**
 * Pořadí krácení nákladu podle ročního testu činnosti: čerpání modulu fondů na náklad (`fund_release.mode` = `capital`,
 * `cost_line_id`) s přijetím v testu téhož posouzení krátí náklad stejně jako přímý dar v testu, který náklad financuje
 * (vazba financování). Stejný ekonomický stav – dar 200 přímo do výnosů, nebo přijetí 200 na fond a jeho čerpání na
 * náklad – dává tentýž výsledek skupiny nákladu (režim a náklady testu), u nákladu jiné činnosti i téže činnosti.
 */
final class J6CapitalReleaseTestOrderTest extends TestCase
{
    private const string EVIDENCE = 'Syntetický doklad';

    private array $snapshot;
    private array $assessment;

    /**
     * Činnost 1: výnos 500, dar 200, náklad 1 000 (mimo předmět daně). Činnost 2: výnos 500, náklad 600 financovaný darem
     * 200. Náklad činnosti 2 se krátí před jejím testem (600 − 200 = 400 < 500 → předmět daně); krácení až po testu by
     * činnost 2 dalo mimo předmět daně (500 < 600).
     */
    public function testCapitalReleaseReducesCostOfAnotherActivityBeforeItsTestLikeDirectGift(): void
    {
        $outcomes = [];
        foreach (['direct', 'capital'] as $variant) {
            $this->start();
            $this->source('line:1', 'revenue', 50000, 1, ['title' => 'nonbusiness']);
            $this->source('line:6', 'expense', 100000, 1, $this->cost(100000));
            $this->source('line:4', 'revenue', 50000, 2, ['title' => 'nonbusiness']);
            $this->source('line:5', 'expense', 60000, 2, $this->cost(60000));
            $this->gift($variant, 1, 'line:5');
            $outcomes[$variant] = $this->outcome(2, 'line:5');
        }
        self::assertSame(['subject', 40000, 'subject', 40000], $outcomes['direct']);
        self::assertSame($outcomes['direct'], $outcomes['capital']);
    }

    /**
     * Náklad téže činnosti: výnos 500, dar 200, náklad 1 000 financovaný darem 200. Podmíněné řešení s krácením v testu:
     * mimo předmět daně 700 < 800 (potvrdí se), předmět daně 700 < 1 000 (spor) → mimo předmět daně, náklady testu 800.
     */
    public function testCapitalReleaseReducesCostOfItsOwnActivityThroughConditionalCycleLikeDirectGift(): void
    {
        $outcomes = [];
        foreach (['direct', 'capital'] as $variant) {
            $this->start();
            $this->source('line:1', 'revenue', 50000, 1, ['title' => 'nonbusiness']);
            $this->source('line:5', 'expense', 100000, 1, $this->cost(100000));
            $this->gift($variant, 1, 'line:5');
            $outcomes[$variant] = $this->outcome(1, 'line:5');
        }
        self::assertSame(['out_of_scope', 80000, 'out_of_scope', 0], $outcomes['direct']);
        self::assertSame($outcomes['direct'], $outcomes['capital']);
    }

    private function start(): void
    {
        $this->snapshot = ['period' => ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], 'sources' => []];
        $this->assessment = ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'], 'activities' => [], 'decisions' => [], 'funding' => []];
    }

    /** Dar 200 činnosti v testu financující náklad: přímo do výnosů s vazbou financování, nebo přijetí na fond a čerpání modulu fondů. */
    private function gift(string $variant, int $activity, string $cost): void
    {
        $facts = ['claim_exemption' => false, 'asset_purpose' => false, 'income_treatment' => 'nonbusiness_activity',
            'income_attribution_evidence' => self::EVIDENCE];
        if ($variant === 'direct') {
            $this->source('line:2', 'revenue', 20000, $activity, ['title' => 'gift', 'facts' => $facts]);
            $this->assessment['funding'][] = ['source_id' => 'line:2', 'cost_id' => $cost, 'amount_cents' => 20000, 'evidence' => self::EVIDENCE];
            return;
        }
        $this->source('line:2', 'receipt', 20000, $activity, ['title' => 'gift', 'facts' => $facts]);
        $this->source('line:3', 'revenue', 20000, $activity, ['title' => 'gift', 'facts' => ['claim_exemption' => false, 'asset_purpose' => false,
            'receipt' => ['line_id' => 2]]], ['fund_release' => ['mode' => 'capital', 'receipt_line_id' => 2,
            'cost_line_id' => (int) substr($cost, 5), 'capital_endowment' => false]]);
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
}
