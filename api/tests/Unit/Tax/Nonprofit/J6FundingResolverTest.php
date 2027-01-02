<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6FundingResolver;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6WorkingStore;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Tests\Support\J6CalculatorFactory;
use PHPUnit\Framework\TestCase;

final class J6FundingResolverTest extends TestCase
{
    private J6WorkingStore $store;

    protected function setUp(): void
    {
        $this->store = new J6WorkingStore(J6CalculatorFactory::connection()->pdo());
    }

    protected function tearDown(): void
    {
        if (isset($this->store)) $this->store->closeAndDelete();
    }

    public function testNetPoolAndIndexedLinkStayExactWithoutMemberArray(): void
    {
        $this->source('grant', 'revenue', 10000, 0, 'public_operating_grant', 'out_of_scope');
        $this->source('refund', 'revenue', -4000, 0, 'public_operating_grant', 'out_of_scope');
        $this->source('cost', 'expense', 6000, 6000, 'cost', 'subject');
        $hash = hash('sha256', 'synthetic');
        $this->store->appendPool('revenue', 'grant', ['evidence' => 'Synthetic refund pool'], $hash);
        $this->store->appendMember('revenue', 'grant', 'grant');
        $this->store->appendMember('revenue', 'grant', 'refund');
        $this->store->appendLink('grant', 'cost', ['amount_cents' => 6000, 'evidence' => 'Synthetic drawdown'], $hash);

        (new J6FundingResolver($this->store))->prepare(true);

        $pool = $this->store->prepare("SELECT amount_cents,prior_drawdown_cents FROM {resolved_pools} WHERE pool_kind='revenue' AND anchor='grant'");
        $pool->execute();
        self::assertSame(['amount_cents' => 6000, 'prior_drawdown_cents' => 0], array_map('intval', $pool->fetch(\PDO::FETCH_ASSOC)));
        $pool->closeCursor();
        self::assertSame(6000, (int) $this->store->scalar('SELECT amount_cents FROM {funding_link_eval}'));
    }

    public function testNetPoolCapacityRejectsOneCentOverdraw(): void
    {
        $this->source('grant', 'revenue', 10000, 0, 'public_operating_grant', 'out_of_scope');
        $this->source('refund', 'revenue', -4000, 0, 'public_operating_grant', 'out_of_scope');
        $this->source('cost', 'expense', 7000, 7000, 'cost', 'subject');
        $hash = hash('sha256', 'synthetic');
        $this->store->appendPool('revenue', 'grant', ['evidence' => 'Synthetic refund pool'], $hash);
        $this->store->appendMember('revenue', 'grant', 'grant');
        $this->store->appendMember('revenue', 'grant', 'refund');
        $this->store->appendLink('grant', 'cost', ['amount_cents' => 6001, 'evidence' => 'Synthetic overdraw'], $hash);

        $this->expectException(NonprofitTaxAssessmentException::class);
        (new J6FundingResolver($this->store))->prepare(true);
    }

    /** Konečné režimy se čtou po dávkách id (jeden dotaz na dávku), ne jedním IN přes všechna zúčtování posouzení. */
    public function testResolvedRegimesAreReadInBatches(): void
    {
        $ids = [];
        foreach (['a' => 'subject', 'b' => 'out_of_scope', 'c' => 'exempt', 'd' => 'subject', 'e' => 'out_of_scope'] as $id => $regime) {
            $this->source($id, 'revenue', 100, 0, 'gift', $regime);
            $ids[$id] = $regime;
        }
        $resolver = new J6FundingResolver($this->store);
        $resolver->prepare(true);
        $resolver->resolveActivities();
        // Počet provedených příkazů ve spojení pracovního úložiště (J6WorkingStore::stream): bez id jen režie měření.
        $executed = function (array $ids, int $batch) use ($resolver, &$result): int {
            $count = fn (): int => (int) $this->store->scalar("SELECT VARIABLE_VALUE FROM information_schema.SESSION_STATUS WHERE VARIABLE_NAME='COM_STMT_EXECUTE'");
            $before = $count();
            $result = $resolver->resolvedRegimes($ids, $batch);
            return $count() - $before;
        };
        $overhead = $executed([], 2);
        self::assertSame([], $result);
        $one = $executed(array_keys($ids), J6FundingResolver::REGIME_BATCH) - $overhead;
        self::assertSame($ids, $result);
        $three = $executed(array_keys($ids), 2) - $overhead;
        self::assertSame($ids, $result);
        self::assertGreaterThan(0, $one);
        self::assertSame(3 * $one, $three, 'Pět id po dvou = tři dávky dotazů.');
        self::assertSame(1000, J6FundingResolver::REGIME_BATCH);
    }

    /**
     * Zúčtování s přijetím v ročním testu (911/648) financující náklad TÉŽE činnosti se chová přesně jako dar zaúčtovaný
     * přímo do výnosů (682) v testu: smyčka činnosti do sebe a podmíněné řešení s krácením v testu. Stejný ekonomický
     * stav (dar 200 na fond a zúčtovaný vs. dar 200 přímo) dává tentýž výsledek skupiny, uznatelnou i financovanou část.
     * Činnost: výnos 500, dar 200, náklad 1 000 financovaný 200. Mimo předmět daně: 700 < 800, předmět daně: 700 < 1 000
     * (spor) → jediné řešení mimo předmět daně s náklady testu 800.
     */
    public function testReleaseFundingCostOfReceiptActivityMatchesDirectGiftInTest(): void
    {
        $outcomes = [];
        foreach (['direct', 'release'] as $variant) {
            $this->restart();
            $this->row('revenue', 'revenue', 50000, 0, 'nonbusiness', 'pending', 'A');
            $this->row('cost', 'expense', 100000, 100000, 'nonbusiness_cost', 'pending', 'A');
            $source = $this->gift($variant, 'gift', 20000, 'A');
            $this->link($source, 'cost', 20000);
            $outcomes[$variant] = $this->resolve($variant === 'release' ? ['gift' => 'gift-receipt'] : []);
        }
        self::assertSame(['regime' => 'out_of_scope', 'cost_cents' => 80000, 'deductible' => 0, 'funded_excluded' => 20000],
            $outcomes['direct']['A'] + $outcomes['direct']['rows']['cost']);
        self::assertSame(['out_of_scope', 'out_of_scope'], [$outcomes['direct']['regimes']['gift'], $outcomes['release']['regimes']['gift']]);
        self::assertSame(array_diff_key($outcomes['direct'], ['regimes' => 0]), array_diff_key($outcomes['release'], ['regimes' => 0]));
    }

    /**
     * Přímý dar G v testu financuje 50 nákladu 1 a dar R (přímo, nebo přijetí na fond a ruční zúčtování) 200 nákladu 2
     * téže činnosti; obě varianty mají týž výsledek. Při nákladech 700 (příjmy 600) test nemá řešení ani u přímého daru
     * (mimo předmět daně 600 ≥ 450, předmět daně 600 < 700) → samostatné posouzení u obou; při nákladech 900 jediné řešení
     * mimo předmět daně (600 < 650).
     */
    public function testReleaseAndDirectGiftInTestShareTheConditionalCycleWithAnotherGift(): void
    {
        foreach ([[30000, 40000], [30000, 60000]] as [$first, $second]) {
            $outcomes = [];
            foreach (['direct', 'release'] as $variant) {
                $this->restart();
                $this->row('receipt', 'receipt', 30000, 0, 'gift', 'pending', 'A');
                $this->row('g', 'revenue', 10000, 0, 'gift', 'pending', 'A');
                $this->row('cost-1', 'expense', $first, $first, 'nonbusiness_cost', 'pending', 'A');
                $this->row('cost-2', 'expense', $second, $second, 'nonbusiness_cost', 'pending', 'A');
                $source = $this->gift($variant, 'r', 20000, 'A');
                $this->link('g', 'cost-1', 5000);
                $this->link($source, 'cost-2', 20000);
                try {
                    $outcomes[$variant] = array_diff_key($this->resolve($variant === 'release' ? ['r' => 'r-receipt'] : []), ['regimes' => 0]);
                } catch (NonprofitTaxAssessmentException $failure) {
                    $outcomes[$variant] = $failure->errorCode;
                }
            }
            self::assertSame($outcomes['direct'], $outcomes['release'], 'náklady ' . ($first + $second));
            self::assertSame($first + $second === 70000 ? 'nonprofit_tax_review_required' : 'out_of_scope',
                is_string($outcomes['direct']) ? $outcomes['direct'] : $outcomes['direct']['A']['regime']);
        }
    }

    /**
     * Kruhová závislost B↔C (dar každé činnosti financuje náklad druhé) a činnost D pod ní (dar z B financuje náklad D):
     * po vyřešení kruhu se vyřeší i D, s nákladem kráceným o dar z B mimo předmět daně (500 ≥ 520 − 50 → předmět daně).
     */
    public function testActivityDependingOnResolvedCycleIsResolvedToo(): void
    {
        foreach (['B', 'C'] as $activity) {
            $this->row('gift-' . $activity, 'revenue', 10000, 0, 'gift', 'pending', $activity);
            $this->row('cost-' . $activity, 'expense', 100000, 100000, 'nonbusiness_cost', 'pending', $activity);
        }
        // Výnos s pevným zařazením ve skupině kruhu: do testu nevstupuje a předpoklad kruhu ho nepřepíše.
        $this->row('taxable-B', 'revenue', 100000, 0, 'nonbusiness', 'subject', 'B');
        $this->row('revenue-D', 'revenue', 50000, 0, 'nonbusiness', 'pending', 'D');
        $this->row('cost-D', 'expense', 52000, 52000, 'nonbusiness_cost', 'pending', 'D');
        $this->link('gift-B', 'cost-C', 5000);
        $this->link('gift-C', 'cost-B', 5000);
        $this->link('gift-B', 'cost-D', 5000);
        $outcome = $this->resolve([]);
        self::assertSame('subject', $outcome['regimes']['taxable-B']);
        self::assertSame(['out_of_scope', 'out_of_scope', 'subject'], [$outcome['B']['regime'], $outcome['C']['regime'], $outcome['D']['regime']]);
        self::assertSame(47000, $outcome['D']['cost_cents']);
        self::assertSame(['deductible' => 47000, 'funded_excluded' => 5000], $outcome['rows']['cost-D']);
    }

    /**
     * Kohorta činnosti v kruhové závislosti bez vlastního zdroje financování dostane výsledek s celou činností: B:y nemá
     * zdroj, přesto se řeší s kruhem B↔C (výnos 500 bez nákladu → předmět daně), ne samostatným posouzením.
     */
    public function testCycleGroupWithoutFundingSourceIsResolvedWithItsActivity(): void
    {
        foreach (['B', 'C'] as $activity) {
            $this->row('gift-' . $activity, 'revenue', 10000, 0, 'gift', 'pending', $activity);
            $this->row('cost-' . $activity, 'expense', 100000, 100000, 'nonbusiness_cost', 'pending', $activity);
        }
        $this->row('cohort-B', 'revenue', 50000, 0, 'nonbusiness', 'pending', 'B', 'y');
        $this->link('gift-B', 'cost-C', 5000);
        $this->link('gift-C', 'cost-B', 5000);
        $groups = $this->groupResults([]);
        self::assertSame(['B:' => 'out_of_scope', 'B:y' => 'subject', 'C:' => 'out_of_scope'], array_map(static fn (array $g): string => $g['regime'], $groups));
    }

    /**
     * Činnost A s cenovými kohortami a, b: dar v kohortě a financuje náklad kohorty b téže činnosti (smyčka činnosti do
     * sebe). Kruh řeší všechny skupiny činnosti podle pravidla smíšených kohort: a (výnos 400 > náklad 200) je ziskem
     * činnosti, proto b s rovností 500 = 500 vychází mimo předmět daně (bez smíšených kohort by byla předmětem daně).
     * Předpoklad a mimo předmět daně (krácení b o 100) se nepotvrdí: a zůstane ziskem.
     */
    public function testCycleWithinOneActivityResolvesAllCohortsByMixedCohortRule(): void
    {
        $this->row('gift-a', 'revenue', 10000, 0, 'gift', 'pending', 'A', 'a');
        $this->row('revenue-a', 'revenue', 30000, 0, 'nonbusiness', 'pending', 'A', 'a');
        $this->row('cost-a', 'expense', 20000, 20000, 'nonbusiness_cost', 'pending', 'A', 'a');
        $this->row('revenue-b', 'revenue', 50000, 0, 'nonbusiness', 'pending', 'A', 'b');
        $this->row('cost-b', 'expense', 50000, 50000, 'nonbusiness_cost', 'pending', 'A', 'b');
        $this->link('gift-a', 'cost-b', 10000);
        $groups = $this->groupResults([]);
        self::assertSame(['A:a' => ['subject', 40000, 20000, 20000], 'A:b' => ['out_of_scope', 50000, 50000, 0]],
            array_map(static fn (array $g): array => [$g['regime'], $g['revenue_cents'], $g['cost_cents'], $g['contribution_cents']], $groups));
    }

    /**
     * Kruh o jedné skupině (dar X financuje náklad X) a pod ním řetězec deseti činností se zdroji (dar X financuje náklad
     * Y1, dar Yi náklad Yi+1, dar Y10 náklad Z): předpoklad se týká jen skupiny kruhu, činnosti pod ním se řeší po něm
     * postupně, s náklady krácenými podle vyřešených zdrojů. Zdroje pod kruhem se do stropu předpokladů kruhu nepočítají.
     */
    public function testCycleOfOneGroupWithLongChainBelowIsResolved(): void
    {
        $this->row('gift-X', 'revenue', 10000, 0, 'gift', 'pending', 'X');
        $this->row('revenue-X', 'revenue', 100000, 0, 'nonbusiness', 'pending', 'X');
        $this->row('cost-X', 'expense', 50000, 50000, 'nonbusiness_cost', 'pending', 'X');
        $this->link('gift-X', 'cost-X', 5000);
        $previous = 'X';
        foreach ([...array_map(static fn (int $i): string => 'Y' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), range(1, 10)), 'Z'] as $activity) {
            if ($activity !== 'Z') $this->row('gift-' . $activity, 'revenue', 1000, 0, 'gift', 'pending', $activity);
            $this->row('cost-' . $activity, 'expense', 100000, 100000, 'nonbusiness_cost', 'pending', $activity);
            $this->link('gift-' . $previous, 'cost-' . $activity, 500);
            $previous = $activity;
        }
        $groups = $this->groupResults([]);
        self::assertCount(12, $groups);
        self::assertSame(['subject', 110000, 50000], [$groups['X:']['regime'], $groups['X:']['revenue_cents'], $groups['X:']['cost_cents']]);
        self::assertSame(100000, $groups['Y01:']['cost_cents'], 'Dar X je zdaněný, náklad Y1 nekrátí.');
        foreach (['Y02:', 'Y10:', 'Z:'] as $group) {
            self::assertSame(['out_of_scope', 99500], [$groups[$group]['regime'], $groups[$group]['cost_cents']], $group . ': krácený darem mimo předmět daně.');
        }
    }

    /**
     * Výnos s pevným zařazením ve skupině kruhu (zdanitelný 300) do testu nevstupuje a předpoklad kruhu ho nepřepíše:
     * dar 200, výnos 500, náklad 1 000 hrazený darem → mimo předmět daně (700 < 800), pevný výnos zůstane zdanitelný.
     */
    public function testCycleDoesNotOverwriteFixedRevenueOfItsGroup(): void
    {
        $this->row('gift-X', 'revenue', 20000, 0, 'gift', 'pending', 'X');
        $this->row('revenue-X', 'revenue', 50000, 0, 'nonbusiness', 'pending', 'X');
        $this->row('fixed-X', 'revenue', 30000, 0, 'nonbusiness', 'subject', 'X');
        $this->row('cost-X', 'expense', 100000, 100000, 'nonbusiness_cost', 'pending', 'X');
        $this->link('gift-X', 'cost-X', 20000);
        $out = $this->resolve();
        self::assertSame(['regime' => 'out_of_scope', 'cost_cents' => 80000], $out['X']);
        self::assertSame('subject', $out['regimes']['fixed-X']);
        self::assertSame('out_of_scope', $out['regimes']['gift-X']);
    }

    /**
     * Více kruhů po sobě: dva nezávislé kruhy jedné činnosti (id 9 a 10, řetězcově v opačném pořadí) a kruh D↔E pod
     * kruhem B↔C (dar C hradí i náklad D). Kruh B↔C: B předmět daně (náklad 600 − 200), C mimo předmět daně (1 000).
     * Kruh D↔E po něm s nákladem D krácený darem C: D předmět daně (600 − 100 − 200), E mimo předmět daně (1 000).
     */
    public function testIndependentCyclesAndCycleBelowCycleAreResolvedInTurn(): void
    {
        foreach (['9', '10'] as $activity) {
            $this->row('gift-' . $activity, 'revenue', 20000, 0, 'gift', 'pending', $activity);
            $this->row('revenue-' . $activity, 'revenue', 50000, 0, 'nonbusiness', 'pending', $activity);
            $this->row('cost-' . $activity, 'expense', 100000, 100000, 'nonbusiness_cost', 'pending', $activity);
            $this->link('gift-' . $activity, 'cost-' . $activity, 20000);
        }
        foreach ([['B', 'C'], ['D', 'E']] as [$first, $second]) {
            $this->row('revenue-' . $first, 'revenue', 50000, 0, 'nonbusiness', 'pending', $first);
            $this->row('gift-' . $first, 'revenue', 20000, 0, 'gift', 'pending', $first);
            $this->row('cost-' . $first, 'expense', 60000, 60000, 'nonbusiness_cost', 'pending', $first);
            $this->row('revenue-' . $second, 'revenue', 50000, 0, 'nonbusiness', 'pending', $second);
            $this->row('gift-' . $second, 'revenue', 20000, 0, 'gift', 'pending', $second);
            $this->row('cost-' . $second, 'expense', 100000, 100000, 'nonbusiness_cost', 'pending', $second);
            $this->link('gift-' . $first, 'cost-' . $second, 20000);
            $this->link('gift-' . $second, 'cost-' . $first, 20000);
        }
        $this->row('gift2-C', 'revenue', 10000, 0, 'gift', 'pending', 'C');
        $this->link('gift2-C', 'cost-D', 10000);
        $groups = $this->groupResults();
        $out = array_map(static fn (array $group): array => [$group['regime'], $group['cost_cents']], $groups);
        self::assertSame(['10:' => ['out_of_scope', 80000], '9:' => ['out_of_scope', 80000], 'B:' => ['subject', 40000],
            'C:' => ['out_of_scope', 100000], 'D:' => ['subject', 30000], 'E:' => ['out_of_scope', 100000]], $out);
    }

    /**
     * Kruh jedné činnosti s 11 kohortami, z nichž každá krátí náklad činnosti (přímým darem, čerpáním modulu fondů
     * i zúčtováním s převzetím výsledku přijetí, `takeover`), má víc než deset podmíněných předpokladů: samostatné
     * posouzení u všech druhů hran stejně. U převzetí vstupuje do kruhu skupina přijetí.
     */
    public function testCycleWithMoreThanTenConditionalGroupsNeedsReviewForEveryEdgeKind(): void
    {
        foreach (['direct', 'capital', 'takeover'] as $variant) {
            $this->store->closeAndDelete();
            $this->store = new J6WorkingStore(J6CalculatorFactory::connection()->pdo());
            $this->row('revenue-X', 'revenue', 10000000, 0, 'nonbusiness', 'pending', 'X');
            $releases = $takeovers = [];
            foreach (range(1, 11) as $i) {
                $cohort = 'k' . $i;
                if ($variant === 'takeover') {
                    // Přijetí v testu kohorty, zúčtování nese režim až od něj (do převzetí pevný, mimo test).
                    $this->row('gift-' . $cohort . '-receipt', 'receipt', 10000, 0, 'gift', 'pending', 'X', $cohort);
                    $this->row('gift-' . $cohort, 'revenue', 10000, 0, 'gift', 'out_of_scope', 'X', $cohort);
                    $takeovers['gift-' . $cohort] = 'gift-' . $cohort . '-receipt';
                } else {
                    $this->row('gift-' . $cohort, 'revenue', 10000, 0, 'gift', 'pending', 'X', $cohort);
                }
                $this->row('cost-' . $cohort, 'expense', 20000, 20000, 'nonbusiness_cost', 'pending', 'X', $cohort);
                if ($variant === 'direct') $this->link('gift-' . $cohort, 'cost-' . $cohort, 10000);
                else $releases['gift-' . $cohort] = ['cost' => 'cost-' . $cohort, 'amount' => 10000, 'base' => 20000];
            }
            $resolver = new J6FundingResolver($this->store);
            $resolver->deferReceiptTests($takeovers);
            $resolver->deferCapitalReleases($releases);
            $resolver->prepare($variant === 'direct');
            try {
                $resolver->resolveActivities();
                self::fail($variant . ': očekáváno samostatné posouzení');
            } catch (NonprofitTaxAssessmentException $failure) {
                self::assertSame('nonprofit_tax_review_required', $failure->errorCode, $variant);
            }
        }
    }

    /** @param array<string,string> $releases zúčtování => přijetí v testu @return array<string,array<string,mixed>> výsledky skupin podle skupiny */
    private function groupResults(array $releases = []): array
    {
        $resolver = new J6FundingResolver($this->store);
        $resolver->deferReceiptTests($releases);
        $resolver->prepare(true);
        $resolver->resolveActivities();
        $out = [];
        foreach ($resolver->activityRows() as $group) $out[$group['group']] = $group;
        ksort($out);
        return $out;
    }

    /** Zúčtování daru s přijetím v ročním testu se do součtu uznatelných částí počítá: může náklad krátit, i když to před testem není jisté. */
    public function testOverlapInputCountsReleaseWithReceiptInTest(): void
    {
        $this->row('cost', 'expense', 100000, 50000, 'nonbusiness_cost', 'pending', 'A');
        $this->row('grant', 'revenue', 40000, 0, 'public_operating_grant', 'out_of_scope', 'A');
        foreach (['grant' => 40000, $this->gift('release', 'gift', 40000, 'A') => 10001] as $source => $part) {
            $this->store->appendLink($source, 'cost', ['amount_cents' => 40000, 'deductible_funded_cents' => $part, 'evidence' => 'Synthetic link'], hash('sha256', $source));
        }
        $resolver = new J6FundingResolver($this->store);
        $resolver->deferReceiptTests(['gift' => 'gift-receipt']);
        $resolver->deferCapitalReleases([]);
        $resolver->prepare(true);
        $this->expectExceptionObject(NonprofitTaxAssessmentException::fundingOverlapExceeded('cost', 50001, 50000, 0));
        $resolver->assertOverlapInput();
    }

    private function restart(): void
    {
        $this->store->closeAndDelete();
        $this->store = new J6WorkingStore(J6CalculatorFactory::connection()->pdo());
    }

    /** Dar činnosti v testu: přímo ve výnosech, nebo přijetí na fond (`<id>-receipt`) a zúčtování `<id>`. Vrací zdroj financování. */
    private function gift(string $variant, string $id, int $amount, string $activity): string
    {
        if ($variant === 'release') {
            $this->row($id . '-receipt', 'receipt', $amount, 0, 'gift', 'pending', $activity);
            $this->row($id, 'revenue', $amount, 0, 'gift', 'out_of_scope', $activity);
        } else {
            $this->row($id, 'revenue', $amount, 0, 'gift', 'pending', $activity);
        }
        return $id;
    }

    private function link(string $source, string $cost, int $amount): void
    {
        $this->store->appendLink($source, $cost, ['amount_cents' => $amount, 'evidence' => 'Synthetic link'], hash('sha256', $source . $cost));
    }

    /**
     * Celé vyhodnocení financování: výsledek skupin podle činnosti a uznatelná a financovaná část nákladů.
     *
     * @param array<string,string> $releases zúčtování => přijetí v testu
     * @return array<string,mixed>
     */
    private function resolve(array $releases = []): array
    {
        $resolver = new J6FundingResolver($this->store);
        $resolver->deferReceiptTests($releases);
        $resolver->prepare(true);
        $resolver->resolveActivities();
        $out = [];
        foreach ($resolver->activityRows() as $group) {
            $out[$group['activity_kind_id']] = ['regime' => $group['regime'], 'cost_cents' => $group['cost_cents']];
        }
        foreach ($resolver->finalRows() as $row) {
            $out['regimes'][$row['id']] = $row['classification']['regime'];
            if ($row['kind'] === 'expense') $out['rows'][$row['id']] = ['deductible' => $row['deductible_cents'], 'funded_excluded' => $row['funded_excluded_cents']];
        }
        ksort($out);
        return $out;
    }

    private function row(string $id, string $kind, int $amount, int $deductible, string $title, string $regime, string $activity, string $cohort = ''): void
    {
        $this->store->appendSource(['id' => $id, 'kind' => $kind, 'amount_cents' => $amount,
            'deductible_cents' => $deductible, 'activity_kind_id' => $activity, 'group' => $activity . ':' . $cohort,
            'classification' => ['regime' => $regime, 'method' => $kind === 'expense' ? 'cost' : 'none'],
            'decision' => ['title' => $title, 'cohort' => $cohort]], true);
    }

    private function source(string $id, string $kind, int $amount, int $deductible, string $title, string $regime): void
    {
        $this->store->appendSource(['id' => $id, 'kind' => $kind, 'amount_cents' => $amount,
            'deductible_cents' => $deductible, 'activity_kind_id' => 1, 'group' => '1:',
            'classification' => ['regime' => $regime, 'method' => $kind === 'revenue' ? 'none' : 'cost'],
            'decision' => ['title' => $title]], true);
    }
}
