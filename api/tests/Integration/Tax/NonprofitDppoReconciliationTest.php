<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Service\Accounting\Reports\StatementNotesService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService;
use MyInvoice\Service\Tax\Return\DppoReconciliationService;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Tests\Support\NonprofitDppoAcceptanceFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Porovnání s podaným přiznáním v rámci 504 počítá se stejnými uloženými volbami jako samotné přiznání. */
final class NonprofitDppoReconciliationTest extends TestCase
{
    private NonprofitDppoDataProviderTest $fixture;

    protected function setUp(): void
    {
        $this->fixture = new NonprofitDppoDataProviderTest('testCanonicalJ6AndNativeStatementsUseTrueFiscalInterval');
        $this->invoke('setUp');
    }

    protected function tearDown(): void
    {
        $this->invoke('tearDown');
    }

    /** @return array<string, array{?\Closure(string,string):array<string,mixed>}> uložené vstupy podle zdroje nákladu a členského příspěvku */
    public static function savedInputs(): array
    {
        $evidence = 'Synthetic documented election';
        return [
            'bez uložených vstupů' => [null],
            'jen zálohy' => [static fn (): array => ['tax_paid_advances' => 1000]],
            'snížení základu' => [static fn (): array => ['nonprofit' => ['reduction_kc' => 300000, 'reduction_evidence' => $evidence]]],
            'přičtení nákladu' => [static fn (string $cost): array => ['nonprofit' => ['adjustments' => [['kind' => 'expense_addback',
                'source_id' => $cost, 'amount_cents' => 5000000, 'legal_basis' => 'zdp_25_1', 'evidence' => $evidence]]]]],
            'doložený řádek' => [static fn (string $cost, string $membership): array => ['nonprofit' => ['documented_lines' => [
                $membership => ['line' => 110, 'evidence' => $evidence]]]]],
        ];
    }

    #[DataProvider('savedInputs')]
    public function testOwnReturnMatchesWithSavedInputs(?\Closure $inputs): void
    {
        [$supplier, $container] = array_map($this->property(...), ['supplier', 'container']);
        $returns = $this->saved($inputs);

        $compared = $container->get(DppoReconciliationService::class)
            ->reconcile($supplier, 2026, $returns->previewXml($supplier, 2026, 'po')['xml']);

        self::assertGreaterThan(0, $compared['diff']['matched']);
        self::assertSame([], $compared['warnings']);
        self::assertSame([], self::differences($compared));
    }

    /** Snížení, které po pozdější změně překročilo limit, porovnání nezablokuje: vynechá se a protokol to řekne. */
    public function testInvalidSavedReductionIsLeftOutWithExplanation(): void
    {
        [$supplier, $container] = array_map($this->property(...), ['supplier', 'container']);
        $returns = $this->saved(self::savedInputs()['snížení základu'][0]);
        $xml = $returns->previewXml($supplier, 2026, 'po')['xml'];
        $this->property('db')->pdo()->prepare("UPDATE income_tax_returns SET inputs=JSON_SET(inputs,'$.nonprofit.reduction_kc',300001) WHERE supplier_id=?")
            ->execute([$supplier]);

        $compared = $container->get(DppoReconciliationService::class)->reconcile($supplier, 2026, $xml);

        self::assertCount(1, $compared['warnings']);
        self::assertStringContainsString('porovnání proto počítá bez nich: Snížení', $compared['warnings'][0]);
        self::assertSame([300000.0, 0.0], self::differences($compared)[251]);
    }

    /** Odečet ztráty, kterou evidence nekryje, porovnání vynechá stejně jako rozpracované přiznání. */
    public function testUncoveredLossIsLeftOutLikeInDraft(): void
    {
        $compared = $this->reconcileWithLoss();

        self::assertCount(1, $compared['warnings']);
        self::assertStringContainsString('porovnání proto počítá bez nich', $compared['warnings'][0]);
        self::assertSame([], self::differences($compared));
    }

    /** Krytý odečet v období, pro které přílohu ztrát sestavit nejde, se dál používá a protokol to říká. */
    public function testCoveredLossWithoutAppendixIsStillUsed(): void
    {
        $compared = $this->reconcileWithLoss(50000);

        self::assertCount(1, $compared['warnings']);
        self::assertStringContainsString('uložený odečet použilo', $compared['warnings'][0]);
        self::assertSame([0.0, 50000.0], self::differences($compared)[230]);
    }

    /** Ztráta v evidenci bez uloženého odečtu na porovnání nemá vliv, protokol proto o odečtu nemluví. */
    public function testRegisteredLossWithoutDeductionIsNotReported(): void
    {
        $compared = $this->reconcileWithLoss(50000, 0);

        self::assertSame([], $compared['warnings']);
        self::assertSame([], self::differences($compared));
    }

    /** Nekrytý odečet se vynechá; ztráta v evidenci, ke které příloha sestavit nejde, na tom nic nemění a varování si neodporují. */
    public function testPartlyCoveredLossIsReportedOnlyAsLeftOut(): void
    {
        $compared = $this->reconcileWithLoss(30000);

        self::assertCount(1, $compared['warnings']);
        self::assertStringContainsString('počítá bez nich', $compared['warnings'][0]);
        self::assertStringNotContainsString('odečet použilo', $compared['warnings'][0]);
        self::assertSame([], self::differences($compared));
    }

    /** Každý vynechaný údaj protokol uvede se zápisem, kterého se týká. */
    public function testOmittedAdjustmentsAreListedWithSource(): void
    {
        [$supplier, $container] = array_map($this->property(...), ['supplier', 'container']);
        $xml = $this->saved(self::savedInputs()['jen zálohy'][0])->previewXml($supplier, 2026, 'po')['xml'];
        $adjustment = static fn (string $evidence): array => ['kind' => 'expense_addback', 'source_id' => 'line:999999999', 'amount_cents' => 100,
            'legal_basis' => 'zdp_25_1', 'evidence' => $evidence];
        $this->property('db')->pdo()->prepare("UPDATE income_tax_returns SET inputs=JSON_SET(inputs,'$.nonprofit',JSON_EXTRACT(?,'$')) WHERE supplier_id=?")
            ->execute([json_encode(['adjustments' => [$adjustment('Synthetic first'), $adjustment('Synthetic second')]], JSON_THROW_ON_ERROR), $supplier]);

        $compared = $container->get(DppoReconciliationService::class)->reconcile($supplier, 2026, $xml);

        self::assertCount(1, $compared['warnings']);
        self::assertStringContainsString('Synthetic first: ', $compared['warnings'][0]);
        self::assertStringContainsString('Synthetic second: ', $compared['warnings'][0]);
    }

    /** Podané XML bez ztráty proti přiznání s uloženým odečtem a ztrátou v evidenci. */
    private function reconcileWithLoss(int $registered = 0, int $deduction = 50000): array
    {
        [$supplier, $container] = array_map($this->property(...), ['supplier', 'container']);
        $xml = $this->saved(self::savedInputs()['jen zálohy'][0])->previewXml($supplier, 2026, 'po')['xml'];
        $pdo = $this->property('db')->pdo();
        $pdo->prepare("UPDATE income_tax_returns SET inputs=JSON_SET(inputs,'$.loss_carryforward',CAST(? AS SIGNED)) WHERE supplier_id=?")->execute([$deduction, $supplier]);
        if ($registered > 0) {
            $pdo->prepare("INSERT INTO tax_losses(supplier_id,taxpayer_type,origin_year,amount) VALUES(?,'po',2024,?)")->execute([$supplier, $registered]);
        }
        return $container->get(DppoReconciliationService::class)->reconcile($supplier, 2026, $xml);
    }

    /** @return array<int, array{float, float}> lišící se řádky: podaná a naše hodnota */
    private static function differences(array $compared): array
    {
        $rows = array_filter($compared['diff']['rows'], static fn (array $row): bool => !$row['match']);
        return array_combine(array_column($rows, 'line'), array_map(static fn (array $row): array => [(float) $row['filed_value'], (float) $row['our_value']], $rows));
    }

    /** Přiznání s podklady, posouzením a uloženými vstupy. */
    private function saved(?\Closure $inputs): TaxReturnService
    {
        [$supplier, $period, $actor, $container] = array_map($this->property(...), ['supplier', 'period', 'actor', 'container']);
        $this->invoke('profile');
        $this->invoke('post', '602', '800000.00');
        $membership = 'line:' . $this->invoke('post', '602', '1000.00');
        $cost = 'line:' . $this->invoke('post', '518', '300000.00');
        $this->confirm($container->get(NonprofitTaxAssessmentService::class), $supplier, $period, $actor, $membership);
        NonprofitDppoAcceptanceFixture::accept($this->property('db'), $supplier, $actor);
        $notes = $container->get(StatementNotesService::class);
        foreach ($notes->build($supplier, $period)['sections'] as $section) {
            $notes->saveSection($supplier, 2026, $section['key'], 'Synthetic reviewed disclosure', $actor);
        }
        $returns = $container->get(TaxReturnService::class);
        if ($inputs !== null) {
            $version = $returns->getReturn($supplier, 2026, 'po', $actor)['return']['row_version'];
            $returns->saveInputs($supplier, 2026, 'po', $inputs($cost, $membership), $version, $actor, partial: true);
        }
        return $returns;
    }

    private function confirm(NonprofitTaxAssessmentService $j6, int $supplier, int $period, int $actor, string $membership): void
    {
        $snapshot = $j6->read($supplier, $period)['snapshot'];
        $assessment = ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Synthetic status'],
            'activities' => [$this->property('kind') => ['evidence' => 'Synthetic activity']], 'decisions' => [], 'funding' => []];
        foreach ($snapshot['sources'] as $row) {
            $assessment['decisions'][$row['id']] = match (true) {
                $row['id'] === $membership => ['title' => 'membership', 'evidence' => 'Synthetic title', 'facts' => ['qualifying_membership' => true]],
                $row['kind'] === 'expense' => ['title' => 'cost', 'evidence' => 'Synthetic title', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => 10000000],
                default => ['title' => 'rent', 'evidence' => 'Synthetic title', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => 0],
            };
        }
        $j6->confirm($supplier, $period, $assessment, $snapshot['input_hash'], 'Synthetic review', 'j6', $actor);
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($this->fixture, $method))->invoke($this->fixture, ...$arguments);
    }

    private function property(string $name): mixed
    {
        return (new \ReflectionProperty($this->fixture, $name))->getValue($this->fixture);
    }
}
