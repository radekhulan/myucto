<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaimMath;
use MyInvoice\Tests\Support\FundingDimensionFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Výpočet nákladů zdroje z dimenzí a uznatelné dotace (#403), řádky požadavků A2 až A16, A19, A29, A30 a A33 až A35. */
#[Group('integration')]
final class FundingDimensionClaimsTest extends TestCase
{
    use FundingDimensionFixture;

    protected function setUp(): void
    {
        $this->openFixture();
    }

    protected function tearDown(): void
    {
        $this->closeFixture();
    }

    /** A2: přiznáno 60 000, akce 80 000, podíl 60 %; rozhodne podíl a zbytek zaúčtovaného výnosu se vrací. */
    public function testShareOfActionCostsDecidesEligibleGrant(): void
    {
        [, [$income]] = $this->post([['691', -60000]]);
        $this->post([['518', 60000, ['A', 'S']]]);
        $this->post([['501', 20000, ['A1', 'T']]]);
        $source = $this->grant(['A'], ['S'], ['budget_cents' => 6000000, 'max_share_percent' => 60, 'income_line_ids' => [$income]]);
        $result = $this->outcome($source);
        self::assertSame([8000000, 6000000, 4800000, 4800000, ['share'], 1200000, 0, true, false, []],
            [$result['action_cents'], $result['claimed_cents'], $result['share_cents'], $result['eligible_cents'], $result['decided_by'], $result['return_cents'], $result['pay_cents'], $result['final'], $result['blocked'], $result['reasons']]);
        self::assertSame([6000000, 0], [$this->detail($source)['totals']['allocated_cents'], $this->detail($source)['totals']['remaining_cents']]);

        // Podíl z rozpočtu akce: přiznáno 60 000 ze 100 000.
        $ratio = $this->outcome($this->grant(['A'], ['S'], ['budget_cents' => 6000000, 'action_budget_cents' => 10000000]));
        self::assertSame([4800000, ['share']], [$ratio['eligible_cents'], $ratio['decided_by']]);
    }

    /** R9: zlomek se počítá přesně a zaokrouhlí dolů, záporné náklady dají nulu a shoda vypíše všechna omezení. */
    public function testEligibleGrantRoundsDownAndNamesAllLimits(): void
    {
        self::assertSame(['cents' => 33333300000, 'share_cents' => 33333300000, 'decided_by' => ['share']], FundingClaimMath::eligible(100000000000, '33.3333', null, 100000000000, 100000000000));
        self::assertSame(66, FundingClaimMath::eligible(200, null, 300, 100, 100)['cents']);
        self::assertSame(['cents' => 0, 'share_cents' => 0, 'decided_by' => ['share', 'funded']], FundingClaimMath::eligible(200, '50.0000', null, -100, -100));
        self::assertSame(['granted', 'share', 'funded'], FundingClaimMath::eligible(500, '50.0000', null, 1000, 500)['decided_by']);
    }

    /** A3: rozpad řádku dá zdroji jen jeho díl, rozpad v obou typech součin. */
    public function testSplitLineGivesOnlyItsShare(): void
    {
        $this->post([['518', 1000, ['A', 'S' => 0.6, 'T' => 0.4]]]);
        $this->post([['518', 100, ['A' => 0.5, 'B' => 0.5, 'S' => 0.5, 'T' => 0.5]]]);
        self::assertSame([1050, 625], $this->sums($this->grant(['A'], ['S'])));
    }

    /** A4: stejný typ v obou podmínkách nahradí užší hodnota, díl se nenásobí dvakrát; hodnota mimo větev je důvod. */
    public function testSameTypeInBothConditionsNarrowsTheBranch(): void
    {
        $this->post([['518', 1000, ['A1' => 0.5, 'A' => 0.5]]]);
        $source = $this->grant(['A'], ['A1']);
        self::assertSame([1000, 500], $this->sums($source));
        self::assertSame([], $this->reasons($source));
        $this->expectError(fn() => $this->grant(['A'], ['B']), 'funding_work_invalid');
        $this->pdo->prepare('UPDATE dimension_values SET parent_id = ? WHERE id = ?')->execute([$this->values['B'], $this->values['A1']]);
        self::assertSame(['value_outside_branch'], $this->reasons($source));
        self::assertTrue($this->outcome($source)['blocked']);
        self::assertNull($this->outcome($source)['return_cents']);
    }

    /** A5, A6 a A7: částka z dimenzí i výjimka přežije přeúčtování, storno ji nechá ke kontrole. */
    public function testExceptionSurvivesRepostingAndGoesStaleAfterReversal(): void
    {
        $source = $this->grant();
        foreach (['purchase_invoice', 'internal', 'cash'] as $kind) {
            $document = $kind === 'purchase_invoice' ? ['purchase_invoice', $this->invoice()] : ($kind === 'cash' ? ['cash', 987654] : ['manual', null]);
            [$entry, [$line]] = $this->post([['518', 10000, ['A']]], '2026-06-01', $document);
            if ($kind === 'internal') $this->internal($entry);
            self::assertSame([10000, 10000], $this->sums($source), $kind);
            $this->exception($source, $line, 4000);
            self::assertSame([10000, 4000], $this->sums($source), $kind);
            $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE entry_id = ?')->execute([$entry]);
            $this->lines($entry, [['518', 6000, ['A']], ['518', 4000, ['A']]]);
            self::assertSame([10000, 4000], $this->sums($source), $kind);
            $this->reverse($entry, '2026-07-01');
            self::assertSame([0, 0], $this->sums($source), $kind);
            self::assertSame(['exception_stale'], $this->reasons($source));
            self::assertFalse($this->outcome($source)['final']);
            $this->remove($this->group($source)['exception']);
            self::assertSame([], $this->reasons($source));
        }
        // Dimenze změněná při přeúčtování mění výsledek hned.
        [, [$line]] = $this->post([['518', 700, ['A']]]);
        $this->dimensions($line, ['B']);
        self::assertSame([0, 0], $this->sums($source));
    }

    /** A7: doklad zaúčtovaný znovu do nového zápisu si výjimku nechá. */
    public function testExceptionOfOtherDocumentsFollowsTheirNewEntry(): void
    {
        // Interní doklad odkazuje na svůj zápis sám, pokladní doklad přes zdroj zápisu.
        [$first, [$line]] = $this->post([['518', 1000, ['A']]]);
        $document = $this->internal($first);
        [$cash, [$cashLine]] = $this->post([['501', 500, ['A']]], '2026-06-02', ['cash', 5000001]);
        $source = $this->grant();
        $this->exception($source, $line, 400);
        $this->exception($source, $cashLine, 100);
        $this->reverse($first, '2026-07-01');
        [$second] = $this->post([['518', 900, ['A']]], '2026-07-02');
        $this->pdo->prepare('UPDATE internal_documents SET journal_entry_id = ? WHERE id = ?')->execute([$second, $document]);
        $this->reverse($cash, '2026-07-01');
        $this->post([['501', 450, ['A']]], '2026-07-02', ['cash', 5000001]);
        self::assertSame([[1350, 500], []], [$this->sums($source), $this->reasons($source)]);
        self::assertSame([['internal_document:' . $document, 40000], ['cash:5000001', 10000]], [[$this->group($source)['document_key'], $this->group($source)['claimed_cents']], [$this->group($source, '501')['document_key'], $this->group($source, '501')['claimed_cents']]]);
    }

    public function testExceptionFollowsDocumentIntoNewEntry(): void
    {
        $source = $this->grant();
        $invoice = $this->invoice();
        [$entry, [$line]] = $this->post([['518', 10000, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->exception($source, $line, 4000);
        $this->reverse($entry, '2026-07-01');
        $this->post([['518', 9000, ['A']]], '2026-07-02', ['purchase_invoice', $invoice]);
        self::assertSame([9000, 4000], $this->sums($source));
        self::assertSame([], $this->reasons($source));
        self::assertSame(['original', 'reversal', 'reposted'], array_column($this->group($source)['lines'], 'role'));
    }

    /** R29: oprava pod měkkým zámkem původní zápis stornuje, odpojí od dokladu a doklad zaúčtuje znovu; náklad se počítá jednou. */
    #[TestWith(['2026-06-20'])]
    #[TestWith(['2027-01-15'])]
    public function testDetachedEntryIsCountedOnce(string $reversed): void
    {
        $invoice = $this->invoice();
        [$old] = $this->post([['518', 10000, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->reverse($old, $reversed);
        $this->detach($old);
        $this->post([['518', 10000, ['A']]], '2026-06-21', ['purchase_invoice', $invoice]);
        $source = $this->grant();
        $expected = $reversed < '2027' ? 10000 : 20000;
        self::assertSame([$expected, $expected], $this->sums($source));
        self::assertCount(1, $this->detail($source)['groups']);
        self::assertSame($reversed < '2027' ? [] : ['later_correction'], $this->reasons($source));
    }

    /** R29: náklad, jehož společná alokace je zrušená až v dalším období, se počítá jednou. */
    #[TestWith(['2026-11-30'])]
    #[TestWith(['2027-02-10'])]
    public function testCancelledAllocationIsCountedOnce(string $cancelled): void
    {
        $source = $this->grant();
        [, [$line]] = $this->post([['518', 1000, ['A']]], '2026-05-01', ['purchase_invoice', $this->invoice()]);
        $this->unshare($this->share([$line], '2026-06-30'), $cancelled);
        self::assertSame([1000, 1000], $this->sums($source));
        self::assertCount(1, $this->detail($source)['groups']);
    }

    /** R5: ruční částku jde dát jen na způsobilý účet; po zúžení účtů zdroje přestane platit a čeká na kontrolu. */
    public function testManualAmountNeedsAnEligibleAccount(): void
    {
        [, [$service, $energy]] = $this->post([['518', 1000, ['A']], ['502', 500, ['A']]]);
        $source = $this->grant(['A'], [], ['account_prefixes' => ['518']]);
        $this->expectError(fn() => $this->exception($source, $energy, 100), 'funding_work_account_not_eligible', ['account_code' => '502']);
        self::assertSame(100000, $this->outcome($source)['claimed_cents']);
        $this->exception($source, $service, 400);
        self::assertSame(40000, $this->outcome($source)['claimed_cents']);
        $input = $this->input(['conditions' => $this->conditions(['A']), 'account_prefixes' => ['50']]);
        $version = $this->detail($source)['source']['row_version'];
        $keep = [$this->group($source)['exception']['id'] => 'keep'];
        $hash = $this->work->preview($this->supplier, $this->periods[2026], $source, $input, $version, [], $this->actor, $keep)['preview_hash'];
        $this->work->update($this->supplier, $this->periods[2026], $source, $input, $version, '', $this->actor, [], $hash, $keep);
        $result = $this->outcome($source);
        self::assertSame([50000, false, true], [$result['claimed_cents'], $result['final'], $result['blocked']]);
        self::assertSame(['exception_account'], $this->reasons($source));
        $this->remove($this->group($source)['exception']);
        self::assertSame([], $this->reasons($source));
    }

    /** Alokace loňského nákladu je v dalším roce samostatný doklad se součtem nula: zdroji nic nepřidá a nic nehlásí. */
    public function testAllocationOfEarlierCostAddsNothing(): void
    {
        $lines = [];
        foreach ([300, 200] as $amount) $lines[] = $this->post([['518', $amount, ['A']]], '2026-05-01', ['purchase_invoice', $this->invoice()])[1][0];
        $next = $this->work->create($this->supplier, $this->periods[2027], $this->input(['conditions' => $this->conditions(['A']), 'valid_from' => '2027-01-01', 'valid_to' => '2027-12-31']), $this->actor)['source']['id'];
        $this->share($lines, '2027-02-01');
        $detail = $this->work->detail($this->supplier, $this->periods[2027], $next);
        self::assertSame([[], 0, 0, [], true], [$detail['groups'], $detail['totals']['dimension']['claimed_cents'], $detail['totals']['dimension']['action_cents'], $detail['totals']['dimension']['reasons'], $detail['totals']['dimension']['final']]);
    }

    /** Čísla řádků jsou parametry dotazu; dlouhé zápisy se středisky nesmí přerůst jeho mez 65 535 parametrů. */
    public function testLongEntriesFitTheParameterLimit(): void
    {
        foreach (['S', 'T'] as $code) {
            $this->pdo->prepare("INSERT INTO cost_centers(supplier_id, code, name) VALUES (?, ?, ?)")->execute([$this->supplier, $code, 'Synthetic ' . $code]);
            $this->pdo->prepare('UPDATE dimension_values SET cost_center_id = ? WHERE id = ?')->execute([(int) $this->pdo->lastInsertId(), $this->values[$code]]);
        }
        $this->pdo->prepare("UPDATE dimension_types SET kind = 'cost_center' WHERE id = ?")->execute([$this->types['stredisko']]);
        for ($i = 0; $i < 3; ++$i) {
            [$entry] = $this->post([['518', 1, ['A', 'S']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
            $this->pdo->prepare("INSERT INTO journal_entry_lines(supplier_id, entry_id, line_no, account_id, side, amount, is_red_storno) SELECT ?, ?, 10 + seq, ?, 'debit', 1, 0 FROM seq_1_to_23000")->execute([$this->supplier, $entry, $this->accounts['501']]);
        }
        $source = $this->grant(['A', 'S']);
        // Díl cizího zdroje se dočítá jen k vybraným zápisům, tedy podle čísel jejich řádků.
        $this->grant(['B', 'T']);
        $totals = $this->work->sourceTotals($this->supplier, $this->periods[2026], [$source])['sources'][0]['totals'];
        self::assertSame(300, $totals['dimension']['claimed_cents']);
    }

    /** R25: nenavázaný dobropis snižuje součet celý, i když má drobný kladný řádek (haléřové vyrovnání). */
    public function testUnlinkedCreditNoteWithSmallPositiveLineLowersTotal(): void
    {
        $this->post([['518', 1000, ['A']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        $this->post([['518', -500, ['A']], ['549', 0.40, ['A']]], '2026-06-10', ['purchase_invoice', $invoice = $this->invoice()]);
        $source = $this->grant();
        self::assertSame([500.4, 500.4], array_map(floatval(...), $this->sums($source)));
        self::assertFalse($this->outcome($source)['blocked']);
        // Doklad v součtu záporný nemá náklad, na který by se další dobropis omezil.
        $this->post([['518', -100, ['A']]], '2026-06-20', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([400.4, 400.4], array_map(floatval(...), $this->sums($source)));
    }

    /** Náklad přeúčtovaný interním dokladem na jinou akci patří nové akci, původní ho ztrácí. */
    public function testCostMovedBetweenValuesFollowsTheDimension(): void
    {
        $this->post([['518', 1000, ['B']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        $this->internal($this->post([['518', 1000, ['A']], ['518', -1000, ['B']]], '2026-06-15')[0]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        self::assertSame([[1000, 1000], [0, 0]], [$this->sums($a), $this->sums($b)]);
        self::assertSame([true, true], [$this->outcome($a)['final'], $this->outcome($b)['final']]);
    }

    /**
     * Přeúčtování 1 000 Kč faktury s hodnotou B: náklady akce a hrazeno podle dimenzí řádků, žádný zdroj není přečerpaný. Přeúčtování je
     * samostatný interní doklad, nebo druhý zápis téže faktury; řádek bez hodnoty se k dořešení hlásí jen u faktury (nákladový doklad).
     *
     * @param list<array<mixed>> $move @param list<array{0:list<string>,1:list<string>,2:array{0:int,1:int},3?:int}> $sources podmínka akce, hrazeno, náklady akce a hrazeno, případně k dořešení v téže faktuře
     */
    #[TestWith([[['518', 1000, ['A']], ['518', -1000, ['B']]], [[['A'], [], [1000, 1000]]]], 'jen nová akce')]
    #[TestWith([[['518', 1000, ['A']], ['518', -1000, ['B']]], [[['B'], [], [0, 0]]]], 'jen původní akce')]
    #[TestWith([[['518', 400, ['A']], ['518', -400, ['B']]], [[['A'], [], [400, 400]], [['B'], [], [600, 600]]]], 'část')]
    #[TestWith([[['518', 1000, ['A']], ['518', -1000, ['B' => 0.6, 'A' => 0.4]]], [[['A'], [], [600, 600]], [['B'], [], [400, 400]]]], 'rozpad')]
    #[TestWith([[['518', 1000, ['A']], ['518', -1000]], [[['A'], [], [1000, 1000], 1000]]], 'bez hodnoty')]
    #[TestWith([[['501', 1000, ['A']], ['518', -1000, ['B']]], [[['A'], [], [1000, 1000]], [['B'], [], [0, 0]]]], 'jiný účet')]
    #[TestWith([[['518', 1000, ['B', 'S']], ['518', -1000, ['B']]], [[['B'], ['S'], [1000, 1000]]]], 'chybějící středisko')]
    #[TestWith([[['518', 1000, ['B', 'S']], ['518', -1000, ['B', 'T']]], [[['B'], ['S'], [1000, 1000]]]], 'uvnitř akce')]
    #[TestWith([[['518', 1000, ['A', 'S']], ['518', -1000, ['A', 'T']]], [[['A'], ['S'], [0, 1000]], [['B'], [], [1000, 1000]]]], 'hrazeno jiného typu')]
    public function testMovedCostLowersOnlySourcesItBelongsTo(array $move, array $sources): void
    {
        foreach ([false, true] as $own) {
            $this->pdo->exec("UPDATE nonprofit_funding_work_sources SET status = 'cancelled' WHERE supplier_id = {$this->supplier}");
            $this->pdo->exec("UPDATE journal_entries SET posted_at = NULL WHERE supplier_id = {$this->supplier}");
            $invoice = $this->invoice();
            $this->post([['518', 1000, ['B']]], '2026-06-01', ['purchase_invoice', $invoice]);
            [$entry] = $this->post($move, '2026-06-15');
            $own ? $this->attach($invoice, $entry) : $this->internal($entry);
            $ids = array_map(fn(array $source): int => $this->grant($source[0], $source[1]), $sources);
            foreach ($ids as $i => $id) {
                self::assertSame([...$sources[$i][2], $own ? $sources[$i][3] ?? 0 : 0], $this->state($id), json_encode([$own, $i], JSON_THROW_ON_ERROR));
                self::assertNotContains('overclaimed', $this->reasons($id));
            }
        }
    }

    /** Dobropis bez hodnoty k faktuře s přeúčtovaným nákladem: komu patří, neplyne, částka zůstane a čeká na dořešení. */
    public function testMovedCostWithLaterCreditNote(): void
    {
        $invoice = $this->invoice();
        $this->post([['518', 1000, ['B']]], '2026-06-01', ['purchase_invoice', $invoice]);
        [$move] = $this->post([['518', 1000, ['A']], ['518', -1000, ['B']]], '2026-06-15');
        $this->attach($invoice, $move);
        $this->post([['518', -300]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        self::assertSame([[1000, 1000, 300], [0, 0, 300]], [$this->state($a), $this->state($b)]);
        // Storno přeúčtování v dalším roce výsledek nemění, jen upozorní.
        $this->reverse($move, '2027-02-01');
        self::assertSame(['unresolved_correction' => 300, 'later_correction' => -1000], $this->reasonCents($a));
        self::assertSame([-100000, [[-100000, 'reversal']]], [$this->group($a)['later_cents'], array_values(array_filter(array_map(static fn(array $line): array => [$line['funded_share_cents'], $line['role']], $this->group($a)['later_lines']), static fn(array $line): bool => $line[0] !== 0))]);
        $this->post([['518', -200]], '2026-08-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([[1000, 1000, 500], [0, 0, 500]], [$this->state($a), $this->state($b)]);
    }

    /** R31 a R38: náklad přeúčtovaný mimo zdroje nepřidá místo druhému zdroji na tentýž náklad. */
    public function testMovedCostDoesNotHideOverclaim(): void
    {
        $this->value('akce', 'C');
        [, [$line]] = $this->post([['518', 1000, ['A']], ['518', 500, ['B']], ['518', -500, ['B']], ['502', 500, ['C']], ['518', -300, ['C']]]);
        $a = $this->grant(['A']);
        $other = $this->grant(['C']);
        self::assertSame([[1000, 1000], [200, 200]], [$this->sums($a), $this->sums($other)]);
        self::assertSame([[], []], [array_intersect($this->reasons($a), ['overclaimed']), array_intersect($this->reasons($other), ['overclaimed'])]);
        // Na účtu 502 se vejdou obě částky po 200, na celý doklad 1 200 už ne.
        $twin = $this->grant(['C']);
        self::assertSame([[200, 200], true], [$this->sums($twin), in_array('overclaimed', $this->reasons($twin), true)]);
        $this->pdo->exec("UPDATE nonprofit_funding_work_sources SET status = 'cancelled' WHERE id = $twin");
        self::assertNotContains('overclaimed', $this->reasons($a));
        $second = $this->grant(['A', 'B']);
        self::assertContains('overclaimed', $this->reasons($a));
        $this->pdo->exec("UPDATE nonprofit_funding_work_sources SET status = 'cancelled' WHERE id = $second");
        self::assertNotContains('overclaimed', $this->reasons($a));
        $this->expectError(fn() => $this->allocate($this->plain(), $line, 100), 'funding_work_capacity_exceeded');
    }

    /**
     * Bod 4 pravidla: náklad přeúčtovaný samostatným dokladem berou zdroj A i zdroj, který má obě hodnoty. Hlásí se u obou a ruční nula
     * u kteréhokoli z nich ho odstraní; druhému zůstane správná částka.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testOverlapOfMovedCostIsReportedAndSolvedByException(bool $narrow): void
    {
        $this->post([['518', 1000, ['B']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        [$move, [$moved]] = $this->post([['518', 1000, ['A']], ['518', -1000, ['B']]], '2026-06-15');
        $this->internal($move);
        [$a, $both] = [$this->grant(['A']), $this->grant(['A', 'B'])];
        self::assertSame([[1000, 1000], [1000, 1000]], [$this->sums($a), $this->sums($both)]);
        foreach ([$a, $both] as $source) self::assertSame([true, 100000], [$this->outcome($source)['blocked'], array_column($this->outcome($source)['reasons'], 'cents', 'code')['overclaimed']]);
        $this->exception($narrow ? $a : $both, $moved, 0);
        self::assertSame($narrow ? [0, 1000] : [1000, 0], [$this->sums($a)[1], $this->sums($both)[1]]);
        foreach ([$a, $both] as $source) self::assertSame([false, true], [$this->outcome($source)['blocked'], $this->outcome($source)['final']]);
    }

    /** Ruční vazba na řádek původní faktury se s interním dokladem, který náklad přeúčtoval, nepotká: na fakturu neodkazuje. V témže dokladu se ohlásí. */
    public function testLinkBesideMovedCost(): void
    {
        [, [$line]] = $this->post([['518', 1000, ['B']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        [$move, [$moved]] = $this->post([['518', 1000, ['A']], ['518', -1000, ['B']]], '2026-06-15');
        $this->internal($move);
        $a = $this->grant(['A']);
        $this->allocate($this->plain(), $line, 1000);
        self::assertSame([[1000, 1000], []], [$this->sums($a), $this->reasons($a)]);
        $this->expectError(fn() => $this->allocate($this->plain(), $moved, 1000), 'funding_work_capacity_exceeded');
    }

    /** Vazba na kladný řádek přeúčtování a zdroj s oběma hodnotami berou týž náklad, i když zdroji doklad dává nulu. */
    public function testLinkInsideMovedCostIsReported(): void
    {
        [$move, [$moved]] = $this->post([['518', 1000, ['A']], ['518', -1000, ['B']]]);
        $this->internal($move);
        $this->allocate($this->plain(), $moved, 1000);
        $both = $this->grant(['A', 'B']);
        self::assertSame([[0, 0], ['overclaimed']], [$this->sums($both), $this->reasons($both)]);
    }

    /** Bod 2: dobropis hodnoty A snižuje A, ať je na jakémkoli účtu a v jakémkoli pořadí účtů. */
    #[TestWith(['501', '502'])]
    #[TestWith(['502', '501'])]
    public function testCreditNoteLowersItsOwnValue(string $forB, string $forA): void
    {
        $invoice = $this->invoice();
        $this->post([[$forB, 100, ['B']], [$forA, 100, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['518', -50, ['A']]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([[50, 50], [100, 100]], [$this->sums($this->grant(['A'])), $this->sums($this->grant(['B']))]);
    }

    /** Dobropis vyšší než náklad hodnoty na dokladu se na jinou hodnotu nepřenáší: zdroj má záporný díl k dořešení. */
    public function testCreditNoteAboveItsValueIsLeftToTheUser(): void
    {
        $invoice = $this->invoice();
        $this->post([['518', 1000, ['A']], ['518', 500, ['B']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->attach($invoice, $this->post([['518', 1000, ['A1']], ['518', -1000, ['A']]], '2026-06-15')[0]);
        $this->post([['518', -300, ['A']]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        self::assertSame([[700, 700], [500, 500]], [$this->sums($a), $this->sums($b)]);
        $this->post([['518', -900, ['A']]], '2026-08-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([[-200, -200, 200], [500, 500, 0]], [$this->state($a), $this->state($b)]);
    }

    /** Dobropis s akcí, ale bez střediska čeká na dořešení jen u zdroje té akce. */
    public function testCreditNoteWithPartOfValuesConcernsMatchingSource(): void
    {
        $invoice = $this->invoice();
        $this->post([['518', 100, ['A', 'S']], ['518', 100, ['B', 'S']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['518', -30, ['A']]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        [$a, $b] = [$this->grant(['A', 'S']), $this->grant(['B', 'S'])];
        self::assertSame([[100, 100, 30], [100, 100, 0]], [$this->state($a), $this->state($b)]);
    }

    /** Dobropis bez hodnoty u dokladu rozděleného mezi víc hodnot: částka zdroje zůstane a dobropis čeká na dořešení. */
    public function testCreditNoteWithoutValueIsPointedOut(): void
    {
        $invoice = $this->invoice();
        $this->post([['518', 100, ['A' => 0.5, 'B' => 0.5]]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['518', -20]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        $a = $this->grant(['A']);
        self::assertSame([50, 50, 20], $this->state($a));
        self::assertSame(['unresolved_correction' => 20], $this->reasonCents($a));
        self::assertSame([100, 100, 20], $this->state($this->grant(['A', 'B'])));
    }

    /**
     * Bod 1: interní doklad náklad jen přesouvá, zdroj omezený na účty o něj přijde nebo ho získá. Záporný řádek faktury je sleva.
     *
     * @param list<array{0:string,1:int,2:list<string>}> $move @param array{0:int,1:int,2:int} $expected účty 518, účty 501, bez omezení
     */
    #[TestWith([[['501', 1000, ['A']], ['518', -1000, ['A']]], [0, 1000, 1000]], 'celý náklad')]
    #[TestWith([[['501', 400, ['A']], ['518', -400, ['A']]], [600, 400, 1000]], 'část')]
    #[TestWith([[['501', 1000, ['B']], ['518', -1000, ['A']]], [0, 0, 0]], 'účet i dimenze')]
    public function testCostMovedToAnotherAccount(array $move, array $expected): void
    {
        $this->post([['518', 1000, ['A']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        $this->internal($this->post($move, '2026-06-15')[0]);
        $sources = array_map(fn(array $accounts): int => $this->grant(['A'], [], ['account_prefixes' => $accounts, 'action_account_prefixes' => $accounts]), [['518'], ['501'], []]);
        self::assertSame($expected, array_map(fn(int $source): int => $this->sums($source)[1], $sources));
        self::assertSame($expected, array_map(fn(int $source): int => $this->sums($source)[0], $sources));
    }

    /** Sleva faktury na účtu, který zdroj nehradí, náklad nesníží, ale zdroj ji ukáže. */
    public function testDiscountOnAnotherAccountIsPointedOut(): void
    {
        [$entry] = $this->post([['518', 1000, ['A']], ['549', -100, ['A']]], '2026-06-01', ['purchase_invoice', $invoice = $this->invoice()]);
        $source = $this->grant(['A'], [], ['account_prefixes' => ['518'], 'action_account_prefixes' => ['518']]);
        self::assertSame([[1000, 1000, 0], ['discount_elsewhere' => 100]], [$this->state($source), $this->reasonCents($source)]);
        // Zdroj, který hradí i 549, slevu nese sám; záporný účet v dokladu s kladným součtem nic nehlásí.
        $all = $this->grant();
        self::assertSame([[900, 900], ['overclaimed']], [$this->sums($all), $this->reasons($all)]);
        $this->pdo->exec("UPDATE nonprofit_funding_work_sources SET status = 'cancelled' WHERE id = $all");
        // Storno a nové zaúčtování slevu nezdvojí.
        $this->reverse($entry, '2026-07-01');
        $this->post([['518', 1000, ['A']], ['549', -100, ['A']]], '2026-07-02', ['purchase_invoice', $invoice]);
        self::assertSame(100, $this->reasonCents($source)['discount_elsewhere']);
        // Sleva jiné akce zdroj nezajímá.
        $this->post([['518', 1000, ['A']], ['549', -70, ['B']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        self::assertSame(100, $this->reasonCents($source)['discount_elsewhere']);
    }

    /** Sleva faktury patří akci, i když je zaúčtovaná na podakci a na účtu, který zdroj nehradí. */
    public function testDiscountOnAnotherAccountAndSubvalueIsPointedOut(): void
    {
        $this->post([['518', 1000, ['A1']], ['549', -100, ['A']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        $this->grant(['A1'], [], ['account_prefixes' => ['50']]);
        $source = $this->grant(['A'], [], ['account_prefixes' => ['518'], 'action_account_prefixes' => ['518']]);
        self::assertSame([[1000, 1000, 0], ['discount_elsewhere' => 100]], [$this->state($source), $this->reasonCents($source)]);
    }

    /** Dobropis faktury, která sama náklad nenese, nemá co snížit a zůstane zdroji záporný. */
    public function testCreditNoteOfInvoiceWithoutCostStaysNegative(): void
    {
        $invoice = $this->invoice();
        $this->post([['381', 100, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['518', -100, ['A']]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([-100, -100], $this->sums($this->grant()));
    }

    /** Dobropis bez hodnoty může patřit komukoli, kdo z faktury čerpá, i když je na účtu, který má jen jeden zdroj. */
    public function testCreditNoteWithoutValueConcernsAllSourcesOfTheDocument(): void
    {
        $invoice = $this->invoice();
        $this->post([['501', 50, ['A']], ['518', 50, ['B']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['501', -20]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        self::assertSame([[50, 50, 20], [50, 50, 20]], [$this->state($a), $this->state($b)]);
    }

    /** Překryv se hlásí jen zdrojům, kterých se týká; třetí zdroj na témže dokladu zůstane konečný. */
    public function testOverlapLeavesOtherSourcesAlone(): void
    {
        $this->internal($this->post([['518', 1000, ['A1']], ['518', -1000, ['A']], ['518', 500, ['B']]])[0]);
        [$part, $whole, $other] = [$this->grant(['A1']), $this->grant(['A']), $this->grant(['B'])];
        self::assertSame([true, true, false], array_map(fn(int $source): bool => in_array('overclaimed', $this->reasons($source), true), [$part, $whole, $other]));
        self::assertSame([500, 500], $this->sums($other));
    }

    /** Hrazeno a náklady akce mají vlastní účty: přesun mezi nimi sníží jen to, čeho se týká. */
    public function testAccountsOfActionAndSourceAreJudgedSeparately(): void
    {
        $this->post([['518', 1000, ['A']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        $this->internal($this->post([['501', 1000, ['A']], ['518', -1000, ['A']]], '2026-06-15')[0]);
        self::assertSame([1000, 0], $this->sums($this->grant(['A'], [], ['account_prefixes' => ['518']])));
    }

    /** Středisko zadané jen textem je vyplněná hodnota, nenavázaný kód není. */
    public function testMovedCostWithTextualCostCenter(): void
    {
        $center = $this->pdo->prepare('INSERT INTO cost_centers(supplier_id, code, name) VALUES (?, ?, ?)');
        foreach (['S', 'T'] as $code) {
            $center->execute([$this->supplier, $code, 'Synthetic ' . $code]);
            $this->pdo->prepare('UPDATE dimension_values SET cost_center_id = ? WHERE id = ?')->execute([(int) $this->pdo->lastInsertId(), $this->values[$code]]);
        }
        $this->pdo->prepare("UPDATE dimension_types SET kind = 'cost_center' WHERE id = ?")->execute([$this->types['stredisko']]);
        [, [$to, $from]] = $this->post([['518', 1000], ['518', -1000]]);
        $text = $this->pdo->prepare('UPDATE journal_entry_lines SET cost_center = ? WHERE id = ?');
        $text->execute(['S', $to]);
        $text->execute(['T', $from]);
        [$s, $t] = [$this->grant(['S']), $this->grant(['T'])];
        self::assertSame([[1000, 1000], [-1000, -1000]], [$this->sums($s), $this->sums($t)]);
        $text->execute(['Unknown', $from]);
        self::assertSame([[1000, 1000], [0, 0]], [$this->sums($s), $this->sums($t)]);
    }

    /** Vratka bez faktury dá záporné hrazeno; na dotaci ale nezbývá víc, než je její rozpočet. */
    public function testRemainingNeverExceedsTheBudget(): void
    {
        $this->post([['518', -50, ['A']]]);
        $source = $this->grant(['A'], [], ['budget_cents' => 10000]);
        $totals = $this->detail($source)['totals'];
        self::assertSame([-5000, 10000], [$totals['dimension']['claimed_cents'], $totals['remaining_cents']]);
    }

    /** A8 a A9: výjimka platí nejvýš do čisté částky, nula náklad vyřadí a výjimka jde i mimo podmínku akce. */
    public function testExceptionIsLimitedByNetAmount(): void
    {
        $source = $this->grant();
        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 10000, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->exception($source, $line, 6000);
        $note = $this->invoice($invoice);
        $this->post([['518', -4000, ['A']]], '2026-07-01', ['purchase_invoice', $note]);
        self::assertSame([6000, 6000], $this->sums($source));
        $this->post([['518', -1000]], '2026-07-02', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([5000, 5000], $this->sums($source));
        $exception = $this->group($source)['exception'];
        $this->expectError(fn() => $this->exception($source, $line, 5000.01, 'x', $exception['row_version']), 'funding_work_capacity_exceeded', ['capacity_cents' => 500000]);
        $this->expectError(fn() => $this->exception($source, $line, 0, ' ', $exception['row_version']), 'funding_work_invalid');
        $this->expectError(fn() => $this->exception($source, $line, 100), 'funding_work_version_conflict');
        $this->exception($source, $line, 0, 'Synthetic exclusion', $exception['row_version']);
        self::assertSame([5000, 0], $this->sums($source));

        [$outside, [$other]] = $this->post([['501', 300, ['B']]]);
        $this->exception($source, $other, 200, '');
        self::assertSame([5200, 200], $this->sums($source));
        $this->reverse($outside, '2026-08-01');
        self::assertSame([5000, 0], $this->sums($source));
        self::assertSame(['exception_stale'], $this->reasons($source));
    }

    /** A10: záporný účet zůstane záporný a sníží součet zdroje, na ostatní účty dokladu se nepřenáší. */
    public function testNegativeAccountStaysOnItsAccount(): void
    {
        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 100, ['A']], ['501', 50, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['501', -70, ['A']]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        $all = $this->grant();
        self::assertSame([80, 80], $this->sums($all));
        self::assertSame([], $this->reasons($all));
        self::assertTrue($this->outcome($all)['final']);
        self::assertSame([100, 100], $this->sums($this->grant(['A'], [], ['action_account_prefixes' => ['518'], 'account_prefixes' => ['518']])));
        $this->pdo->exec("UPDATE nonprofit_funding_work_sources SET status = 'cancelled' WHERE id <> $all AND supplier_id = {$this->supplier}");
        $this->expectError(fn() => $this->exception($all, $line, 100.01), 'funding_work_capacity_exceeded', ['capacity_cents' => 10000]);
    }

    /** A10: totéž mezi dvěma zápisy jednoho dokladu, které spolu žádná oprava neváže. */
    public function testNegativeAccountOfAnotherEntryStaysOnItsAccount(): void
    {
        [$first] = $this->post([['518', 100, ['A']]]);
        [$second] = $this->post([['501', -30, ['A']]], '2026-06-05');
        foreach ([$first, $second] as $entry) $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id, doc_type, doc_id, entry_id) VALUES (?, 'invoice', 987654, ?)")->execute([$this->supplier, $entry]);
        $source = $this->grant();
        self::assertSame([70, 70], $this->sums($source));
        self::assertSame([10000, -3000], [$this->group($source)['net_cents'], $this->group($source, '501')['net_cents']]);
        self::assertSame([], $this->reasons($source));
    }

    /** A11: dobropis bez dimenze nárok nesníží, ale zdroj ho má k dořešení. */
    public function testCreditNoteWithoutDimensionIsUnresolved(): void
    {
        $invoice = $this->invoice();
        $this->post([['518', 1000, ['A' => 0.5, 'B' => 0.5]]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['518', -700]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([500, 500, 700], $this->state($this->grant()));
    }

    /** A29 (R25): nenavázaný dobropis a ruční Dal snižují součet, neblokují; výjimka 0 je vyřadí jen z hrazeného. */
    public function testUnlinkedCreditNoteLowersTotalWithoutBlocking(): void
    {
        $this->post([['518', 1000, ['A']]]);
        [, [$line]] = $this->post([['518', -300, ['A']]], '2026-07-01', ['purchase_invoice', $this->invoice()]);
        $this->post([['501', -50, ['A']]], '2026-07-02');
        $source = $this->grant();
        self::assertSame([650, 650], $this->sums($source));
        $result = $this->outcome($source);
        self::assertSame([['code' => 'unlinked_correction', 'class' => 'upozorneni', 'open' => false, 'count' => 2, 'cents' => -35000]], $result['reasons']);
        self::assertSame([true, false], [$result['final'], $result['blocked']]);
        $this->expectError(fn() => $this->exception($source, $line, 10), 'funding_work_capacity_exceeded', ['capacity_cents' => 0]);
        $this->exception($source, $line, 0);
        self::assertSame([650, 950], $this->sums($source));
    }

    /** A30: dobropis se řadí k prvnímu zápisu faktury; vyšší než její část v platnosti dá záporný díl k dořešení. */
    public function testCreditNoteFollowsTheFirstEntryOfItsInvoice(): void
    {
        $this->post([['518', 500, ['A']]]);
        $invoice = $this->invoice();
        $this->post([['518', 1000, ['A']]], '2026-06-15', ['purchase_invoice', $invoice]);
        // Převzatá faktura zaúčtovaná dvěma zápisy.
        [$second] = $this->post([['518', 5000, ['A']]], '2026-08-15');
        $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id, doc_type, doc_id, entry_id) VALUES (?, 'purchase_invoice', ?, ?)")->execute([$this->supplier, $invoice, $second]);
        $this->post([['518', -4000, ['A']]], '2026-09-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([-2500, -2500, 3000], $this->state($this->grant(['A'], [], ['valid_to' => '2026-06-30'])));
        self::assertSame([2500, 2500], $this->sums($this->grant()));
    }

    /** A12 (R3a, R26): o platnosti rozhoduje původní zápis; dobropis po platnosti se počítá, faktura před ní ne. */
    public function testValidityFollowsTheOriginalEntry(): void
    {
        $invoice = $this->invoice();
        $this->post([['518', 1000, ['A']]], '2026-06-30', ['purchase_invoice', $invoice]);
        $this->post([['518', -300, ['A']]], '2026-07-15', ['purchase_invoice', $this->invoice($invoice)]);
        [$early] = $this->post([['518', 400, ['A']]], '2026-01-31');
        $this->reverse($early, '2026-03-01');
        $this->post([['518', 50, ['A']]], '2026-01-15');
        // Dobropis v platnosti k faktuře před ní nesníží nic.
        $before = $this->invoice();
        $this->post([['518', 900, ['A']]], '2026-01-10', ['purchase_invoice', $before]);
        $this->post([['518', -200, ['A']]], '2026-03-10', ['purchase_invoice', $this->invoice($before)]);
        $source = $this->grant(['A'], [], ['valid_from' => '2026-02-01', 'valid_to' => '2026-06-30']);
        self::assertSame([700, 700], $this->sums($source));
        self::assertSame([], $this->reasons($source));
    }

    /** A14: dva zdroje dostanou skutečné řádky se svým dílem; s vazbou jiného zdroje se přečerpání ukáže. */
    public function testClaimsCarryTheirLines(): void
    {
        [, [$first, $second]] = $this->post([['518', 60, ['A' => 0.5, 'B' => 0.5]], ['518', 40, ['A' => 0.5, 'B' => 0.5]]]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        $assigned = fn(int $source): array => array_column($this->group($source)['lines'], 'funded_share_cents', 'line_id');
        self::assertSame([[$first => 3000, $second => 2000], [$first => 3000, $second => 2000]], [$assigned($a), $assigned($b)]);
        self::assertSame([], $this->reasons($a));
        $plain = $this->plain();
        $this->expectError(fn() => $this->allocate($plain, $second, 30), 'funding_work_capacity_exceeded', ['capacity_cents' => 0]);
        $this->pdo->prepare("INSERT INTO nonprofit_funding_work_allocations (supplier_id, source_id, line_id, linked_line_id, entry_id, entry_source_type, account_id, line_amount_cents, entry_date, credit_notes_seen, amount_cents, created_by)
            SELECT l.supplier_id, ?, l.id, l.id, l.entry_id, 'manual', l.account_id, 4000, '2026-06-01', 0, 3000, ? FROM journal_entry_lines l WHERE l.id = ?")->execute([$plain, $this->actor, $second]);
        self::assertSame([['overclaimed'], ['overclaimed']], [$this->reasons($a), $this->reasons($b)]);
        self::assertSame([5000, 5000], [$this->outcome($a)['claimed_cents'], $this->outcome($b)['claimed_cents']]);
        self::assertSame(0, $this->detail($plain)['totals']['review_count'], 'Zdroj s vazbami se nemění.');
    }

    /** A33: dvě poloviny faktury po dobropisu bez dimenze: dvě podmínky se nepřekrývají, vazba vedle podmínky čistou částku přesáhne. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testClaimsAboveNetAmountAreReportedForAllDimensionSources(bool $dimensions): void
    {
        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 100, ['A' => 0.5, 'B' => 0.5]]], '2026-06-01', ['purchase_invoice', $invoice]);
        $a = $this->grant(['A']);
        $b = $dimensions ? $this->grant(['B']) : $this->plain();
        if (!$dimensions) $this->allocate($b, $line, 50);
        self::assertSame([], $this->reasons($a));
        $this->post([['518', -20]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame($dimensions ? ['unresolved_correction' => 20] : ['overclaimed' => 20, 'unresolved_correction' => 20], $this->reasonCents($a));
        self::assertSame([5000, true], [$this->outcome($a)['claimed_cents'], $this->outcome($a)['blocked']]);
        if ($dimensions) self::assertSame([50, 50, 20], $this->state($b));
        else self::assertSame(5000, $this->detail($b)['totals']['allocated_cents']);
    }

    /** A18: haléř ze zaokrouhlení dvou rozpadů není přečerpání, dvě podmínky nad stejným řádkem ano. */
    public function testRoundingIsNotOverclaimed(): void
    {
        [, [$line]] = $this->post([['518', 0.10, ['A' => 0.5, 'B' => 0.5, 'S' => 0.5, 'T' => 0.5]]]);
        $sources = array_map(fn(array $values): int => $this->grant($values), [['A', 'S'], ['A', 'T'], ['B', 'S'], ['B', 'T']]);
        self::assertSame(12, array_sum(array_map(fn(int $source): int => $this->outcome($source)['claimed_cents'], $sources)), 'Čtyři díly po 2,5 haléře se zaokrouhlí nahoru.');
        foreach ($sources as $source) self::assertSame([], $this->reasons($source));
        $a = $this->grant(['A']);
        $this->dimensions($line, ['A', 'S']);
        $c = $this->grant(['S']);
        self::assertSame([['overclaimed'], ['overclaimed']], [$this->reasons($a), $this->reasons($c)]);
    }

    /** A15: společná alokace uvnitř hodnoty zdroje nic nemění, ani když přesouvá náklad z jiného období. */
    public function testJointAllocationWithinTheValueChangesNothing(): void
    {
        $source = $this->grant();
        [, [$same]] = $this->post([['518', 1000, ['A']]], '2026-05-01', ['purchase_invoice', $this->invoice()]);
        $this->share([$same], '2026-06-30');
        self::assertSame([1000, 1000, 0], $this->state($source));
        self::assertSame([], $this->reasons($source));
        self::assertSame([$same], array_column($this->group($source)['lines'], 'line_id'));

        // Náklad roku 2026 přesunutý alokací v roce 2027 patří jen roku 2026.
        [, [$moved]] = $this->post([['501', 300, ['A']]], '2026-05-01', ['purchase_invoice', $this->invoice()]);
        $next = $this->work->create($this->supplier, $this->periods[2027], $this->input(['conditions' => $this->conditions(['A']), 'valid_from' => '2027-01-01', 'valid_to' => '2027-12-31']), $this->actor)['source']['id'];
        $this->share([$moved], '2027-02-01');
        $detail = $this->work->detail($this->supplier, $this->periods[2027], $next);
        self::assertSame(0, $detail['totals']['dimension']['claimed_cents']);
        self::assertSame([], $detail['totals']['dimension']['reasons']);
        self::assertTrue($detail['totals']['dimension']['final']);
    }

    /** A16 (R10a, R10b): výnos ke kontrole výsledek otevře, přiřazená vratka sníží zaúčtovaný výnos. */
    public function testIncomeUnderReviewHidesResultAndReturnLowersIncome(): void
    {
        [$entry, [$income]] = $this->post([['691', -60000]]);
        [, [$return]] = $this->post([['691', 12000]], '2026-12-01');
        $this->post([['518', 48000, ['A']]]);
        $source = $this->grant(['A'], [], ['budget_cents' => 6000000, 'income_line_ids' => [$income]]);
        self::assertSame([1200000, 0], [$this->outcome($source)['return_cents'], $this->outcome($source)['pay_cents']]);
        self::assertContains($return, array_column($this->work->incomeCandidates($this->supplier, $this->periods[2026], $source, '', 1)['rows'], 'id'));
        $detail = $this->work->addIncomes($this->supplier, $this->periods[2026], $source, [$return], $this->actor);
        self::assertSame([-1200000, 'ok'], [$detail['incomes'][1]['amount_cents'], $detail['incomes'][1]['state']]);
        self::assertSame([4800000, 0, 0], [$detail['totals']['received_cents'], $this->outcome($source)['return_cents'], $this->outcome($source)['pay_cents']]);
        // Zdroj s vazbami vratku nepřijímá, beze změny proti dnešku.
        $plain = $this->plain();
        self::assertNotContains($return, array_column($this->work->incomeCandidates($this->supplier, $this->periods[2026], $plain, '', 1)['rows'], 'id'));

        $this->reverse($entry, '2026-12-31');
        $result = $this->outcome($source);
        self::assertSame([null, null, false, true, ['income_review']], [$result['return_cents'], $result['pay_cents'], $result['final'], $result['blocked'], array_column($result['reasons'], 'code')]);
    }

    /** Příjem přeúčtovaný na druhou stranu: zdroj bez dimenzí vratku nepřijímá, zdroj z dimenzí ji bere jako změnu částky. */
    public function testIncomeMovedToTheOtherSideKeepsItsReason(): void
    {
        [, [$first, $second]] = $this->post([['691', -600], ['691', -400]]);
        $plain = $this->plain(['income_line_ids' => [$first]]);
        $source = $this->grant(['A'], [], ['income_line_ids' => [$second]]);
        $this->pdo->prepare("UPDATE journal_entry_lines SET side = 'debit' WHERE id IN (?, ?)")->execute([$first, $second]);
        self::assertSame(['not_income', 'line_changed'], [$this->detail($plain)['incomes'][0]['review_reason'], $this->detail($source)['incomes'][0]['review_reason']]);
    }

    /** A19: červené storno se odečte a náklad přeúčtovaný mimo třídu 5 zmizí. */
    public function testRedStornoAndCostMovedOutOfExpenses(): void
    {
        $invoice = $this->invoice();
        [$entry] = $this->post([['518', 1000, ['A']], ['518', -200, ['A'], true]], '2026-06-01', ['purchase_invoice', $invoice]);
        $source = $this->grant();
        self::assertSame([800, 800], $this->sums($source));
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE entry_id = ?')->execute([$entry]);
        $this->lines($entry, [['381', 800, ['A']]]);
        self::assertSame([0, 0], $this->sums($source));
        $this->post([['591', 500, ['A']]]);
        self::assertSame([0, 0], $this->sums($source));
    }

    /** Zacyklené storno zablokuje zdroj, ostatních dokladů se netýká a ruční částku u něj zadat nejde. */
    public function testUnreadableDocumentBlocksOnlyItself(): void
    {
        $this->post([['518', 500, ['A']]]);
        [$first] = $this->post([['518', 100, ['A']]]);
        [$second] = $this->post([['518', -100, ['A']]]);
        foreach ([[$first, $second], [$second, $first]] as [$entry, $by]) $this->pdo->prepare('UPDATE journal_entries SET reversed_by = ? WHERE id = ?')->execute([$by, $entry]);
        $source = $this->grant();
        self::assertSame(['group_unreadable'], $this->reasons($source));
        self::assertSame([500, 500], $this->sums($source));
        self::assertTrue($this->outcome($source)['blocked']);
        $line = (int) $this->pdo->query("SELECT MIN(id) FROM journal_entry_lines WHERE entry_id = $first")->fetchColumn();
        $this->expectError(fn() => $this->exception($source, $line, 10), 'funding_work_document_unreadable');
        self::assertSame([], $this->reasons($this->grant(['B'])));
    }

    /** Na řádek nečitelného dokladu, který zdroj z dimenzí čerpá, nejde přidat ani vazbu a nabídka ho neukáže. */
    public function testUnreadableDocumentRefusesALink(): void
    {
        [$entry, [$line]] = $this->post([['518', 500, ['A']]]);
        foreach ([1, 2] as $_) {
            [$first] = $this->post([['518', 100, ['A']]]);
            $links[] = $first;
        }
        $this->grant();
        $plain = $this->plain();
        $pair = $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?, ?, 1, ?, 1)');
        foreach ([[$entry, $links[0]], [$links[0], $links[1]], [$links[1], $entry]] as [$of, $by]) $pair->execute([$this->supplier, $of, $by]);
        self::assertSame([], $this->work->costCandidates($this->supplier, $this->periods[2026], $plain, '', 1)['rows']);
        $this->expectError(fn() => $this->allocate($plain, $line, 10), 'funding_work_document_unreadable');
    }

    /** Řetěz storen delší než mez se ohlásí stejně jako cyklus, kratší se přečte celý. */
    public function testChainOfReversalsHasAFixedLimit(): void
    {
        [$entry] = $this->post([['518', 100, ['A']]], '2026-05-01');
        $source = $this->grant(['A'], [], ['valid_to' => '2026-05-31']);
        for ($i = 1, $last = $entry; $i <= 64; ++$i) $last = $this->reverse($last, '2026-06-01');
        self::assertSame([[100, 100], []], [$this->sums($source), $this->reasons($source)]);
        $this->reverse($last, '2026-06-01');
        self::assertContains('group_unreadable', $this->reasons($this->grant()));
    }

    /** Vratka zaúčtovaná až v dalším období se ke zdroji nepřiřazuje. */
    public function testIncomeOfLaterPeriodIsRefused(): void
    {
        $source = $this->grant();
        [, [$return]] = $this->post([['691', 100]], '2027-02-01');
        self::assertSame([], $this->work->incomeCandidates($this->supplier, $this->periods[2026], $source, '', 1)['rows']);
        $this->expectError(fn() => $this->work->addIncomes($this->supplier, $this->periods[2026], $source, [$return], $this->actor), 'funding_work_line_other_period');
    }
}
