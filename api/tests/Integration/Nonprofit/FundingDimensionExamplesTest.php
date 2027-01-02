<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Tests\Support\FundingDimensionFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Dohodnuté příklady nákladů zdroje z dimenzí (#403). Stav zdroje = [náklady akce, hrazeno, k dořešení] v Kč. */
#[Group('integration')]
final class FundingDimensionExamplesTest extends TestCase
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

    /** Příklad 1 a 7: dobropis s hodnotou sníží náklad, storno ho vynuluje, výsledek je konečný. */
    public function testCreditNoteAndReversalWithValue(): void
    {
        [$invoice, $entry] = $this->bill([['518', 1000, ['A']]]);
        $source = $this->grant();
        $this->note($invoice, [['518', -300, ['A']]]);
        self::assertSame([700, 700, 0], $this->state($source));
        [, $second] = $this->bill([['518', 50, ['A']]]);
        $this->reverse($second, '2026-08-01');
        self::assertSame([700, 700, 0], $this->state($source));
        self::assertSame([], $this->reasons($source));
        self::assertGreaterThan(0, $entry);
    }

    /** Příklad 2 a 3: dobropis bez hodnoty čeká na dořešení; vyřídí ho doplněná hodnota, nebo ruční částka, a to jen dokud se doklad nezmění. */
    public function testCreditNoteWithoutValueIsSettledByValueOrManualAmount(): void
    {
        [$invoice, , [$line]] = $this->bill([['518', 1000, ['A']]]);
        [, [$note]] = $this->note($invoice, [['518', -300]]);
        $source = $this->grant();
        self::assertSame([1000, 1000, 300], $this->state($source));
        $this->dimensions($note, ['A']);
        self::assertSame([700, 700, 0], $this->state($source));

        $this->dimensions($note, []);
        $this->exception($source, $line, 700);
        self::assertSame([700, 700, 0], $this->state($source));
        $this->note($invoice, [['518', -100]], '2026-08-01');
        self::assertSame(400, $this->reasonCents($source)['unresolved_correction']);
        self::assertTrue($this->outcome($source)['blocked']);
    }

    /** Příklad 4: dobropis vyšší než náklad hodnoty je k dořešení jen u ní. */
    public function testCreditNoteAboveTheValue(): void
    {
        [$invoice] = $this->bill([['518', 500, ['A']], ['518', 500, ['B']]]);
        $this->note($invoice, [['518', -700, ['B']]]);
        self::assertSame([[500, 500, 0], [-200, -200, 200]], [$this->state($this->grant(['A'])), $this->state($this->grant(['B']))]);
    }

    /** Příklad 5: přesun uvnitř jiné akce v téže faktuře. */
    public function testMoveInsideAnotherAction(): void
    {
        [$invoice] = $this->bill([['518', 1000, ['B']]]);
        $this->attach($invoice, $this->post([['518', 1000, ['A', 'S']], ['518', -1000, ['A', 'T']]], '2026-06-15')[0]);
        self::assertSame([[0, 0, 0], [1000, 1000, 0], [0, -1000, 1000]], [$this->state($this->grant(['A'])), $this->state($this->grant(['B'])), $this->state($this->grant(['A'], ['T']))]);
    }

    /** Příklad 6: storno a nové zaúčtování s hodnotou; stornovaný zápis bez hodnoty se vyruší sám. */
    public function testRepostingWithValue(): void
    {
        [$invoice, $entry] = $this->bill([['518', 1000]]);
        $this->reverse($entry, '2026-07-01');
        $this->post([['518', 1000, ['A']]], '2026-07-01', ['purchase_invoice', $invoice]);
        $source = $this->grant();
        self::assertSame([[1000, 1000, 0], []], [$this->state($source), $this->reasons($source)]);
    }

    /** Příklad 8 a 9: dobropis patří do platnosti podle své faktury. */
    public function testCreditNoteFollowsValidityOfItsInvoice(): void
    {
        [$june] = $this->bill([['518', 1000, ['A']]], '2026-06-10');
        $this->note($june, [['518', -300, ['A']]], '2026-07-10');
        [$may] = $this->bill([['518', 400, ['A']]], '2026-05-10');
        $this->note($may, [['518', -100, ['A']]], '2026-06-20');
        self::assertSame([700, 700, 0], $this->state($this->grant(['A'], [], ['valid_from' => '2026-06-01', 'valid_to' => '2026-06-30'])));
        self::assertSame([0, 0, 0], $this->state($this->grant(['A'], [], ['valid_from' => '2026-07-01'])));
    }

    public function testNextYearCorrectionOnActionOutsideFundedSubset(): void
    {
        [$invoice] = $this->bill([['518', 500, ['A', 'S']], ['518', 500, ['A', 'T']]]);
        $this->note($invoice, [['518', -300, ['A', 'T']]], '2027-02-01');
        $source = $this->grant(['A'], ['S'], ['max_share_percent' => '50']);
        self::assertSame([[1000, 500, 0], ['later_correction' => -300]], [$this->state($source), $this->reasonCents($source)]);
    }

    /** Dobropis v dalším roce na jednom účtu s hrazenou i nehrazenou částí akce: upozornění ukáže celou opravu nákladů akce, ne jen hrazenou část. */
    public function testNextYearCorrectionOfFundedAndUnfundedPartOnOneAccount(): void
    {
        [$invoice] = $this->bill([['518', 500, ['A', 'S']], ['518', 500, ['A', 'T']]]);
        $this->note($invoice, [['518', -100, ['A', 'S']], ['518', -200, ['A', 'T']]], '2027-02-01');
        $source = $this->grant(['A'], ['S'], ['max_share_percent' => '50']);
        self::assertSame([[1000, 500, 0], ['later_correction' => -300]], [$this->state($source), $this->reasonCents($source)]);
        $next = $this->work->create($this->supplier, $this->periods[2027], $this->input(['valid_from' => '2027-01-01', 'valid_to' => '2027-12-31', 'conditions' => $this->conditions(['A'], ['S']), 'max_share_percent' => '50']), $this->actor)['source']['id'];
        // V roce dobropisu je oprava započtená v nároku zdroje, proto jen hrazená část.
        self::assertSame(['earlier_correction' => -10000], array_column($this->work->detail($this->supplier, $this->periods[2027], $next)['totals']['dimension']['reasons'], 'cents', 'code'));
        // Na účtu, který mezi náklady akce nepatří, zbývá oprava hrazené části.
        $other = $this->grant(['A'], ['S'], ['action_account_prefixes' => ['501']]);
        self::assertSame(-100, $this->reasonCents($other)['later_correction']);
    }

    /** Příklad 10 a P9: oprava v dalším roce náklad roku faktury jen ohlásí a sníží náklady roku, do kterého je zaúčtovaná, jako ve Výsledovce. */
    public function testCorrectionInTheNextYear(): void
    {
        [$invoice, $entry] = $this->bill([['518', 1000, ['A']]]);
        $this->note($invoice, [['518', -300, ['A']]], '2027-02-01');
        $source = $this->grant();
        self::assertSame([[1000, 1000, 0], ['later_correction' => -300]], [$this->state($source), $this->reasonCents($source)]);
        $next = $this->work->create($this->supplier, $this->periods[2027], $this->input(['valid_from' => '2027-01-01', 'valid_to' => '2027-12-31', 'conditions' => $this->conditions(['A'])]), $this->actor)['source']['id'];
        $check = function (int $cents) use ($next): void {
            $totals = $this->work->detail($this->supplier, $this->periods[2027], $next)['totals']['dimension'];
            self::assertSame([$cents, $cents, true, false, [['earlier_correction', $cents]]], [$totals['action_cents'], $totals['claimed_cents'], $totals['final'], $totals['blocked'], array_map(static fn(array $r): array => [$r['code'], $r['cents']], $totals['reasons'])]);
        };
        $check(-30000);
        $this->reverse($entry, '2027-03-01');
        $check(-130000);
        self::assertSame([1000, 1000, 0], $this->state($source));
    }

    /** Příklad 11: dobropis bez vazby na fakturu sníží součet a jen upozorní. */
    public function testUnlinkedCreditNote(): void
    {
        $this->bill([['518', 1000, ['A']]]);
        $this->bill([['518', -300, ['A']]]);
        $source = $this->grant();
        self::assertSame([[700, 700, 0], ['unlinked_correction' => -300]], [$this->state($source), $this->reasonCents($source)]);
    }

    /** Příklad 14, P8 a U6: sporný dobropis mají oba zdroje; zdroj s podílem musí při ruční částce zadat i náklady akce. */
    public function testDisputedCreditNoteAndShare(): void
    {
        [$invoice, , [$line]] = $this->bill([['518', 500, ['A']], ['518', 500, ['B']]]);
        $this->note($invoice, [['518', -200]]);
        [$a, $b] = [$this->grant(['A'], [], ['max_share_percent' => '50']), $this->grant(['B'])];
        self::assertSame([[500, 500, 200], [500, 500, 200]], [$this->state($a), $this->state($b)]);
        $this->expectError(fn() => $this->exception($a, $line, 400), 'funding_work_action_required', ['unresolved_cents' => 20000]);
        $this->expectError(fn() => $this->exception($a, $line, 400, action: 800.01), 'funding_work_capacity_exceeded', ['capacity_cents' => 80000]);
        $this->exception($a, $line, 400, action: 400);
        // B má dál celý svůj díl, s ruční částkou A je to o 100 víc, než kolik je po dobropisu nákladu.
        self::assertSame(['overclaimed' => 100], $this->reasonCents($a));
        // Bez podílu náklady akce o ničem nerozhodují a zadat se nemusí.
        $this->exception($b, $line, 400);
        self::assertSame([[400, 400, 0], [500, 400, 0], 20000], [$this->state($a), $this->state($b), $this->outcome($a)['eligible_cents']]);
    }

    /** P1: přeúčtování po konci platnosti má datum původního zápisu, u řetězu nejstaršího; zdroj platný až potom ho nezíská. */
    #[TestWith([1])]
    #[TestWith([3])]
    public function testRepostingKeepsTheOriginalDate(int $times): void
    {
        [$invoice, $entry] = $this->bill([['518', 1000, ['A']]], '2026-06-10');
        for ($i = 0; $i < $times; ++$i) {
            $date = sprintf('2026-%02d-01', 8 + $i);
            $this->reverse($entry, $date);
            [$entry] = $this->post([['518', 1000, ['A']]], $date, ['purchase_invoice', $invoice]);
        }
        $source = $this->grant(['A'], [], ['valid_to' => '2026-06-30']);
        $after = $this->grant(['A'], [], ['valid_from' => '2026-07-01']);
        self::assertSame([[1000, 1000, 0], [0, 0, 0]], [$this->state($source), $this->state($after)]);
        // Další zápis dokladu bez storna má datum vlastní.
        [$plain] = $this->bill([['518', 500, ['A']]], '2026-06-10');
        $this->attach($plain, $this->post([['518', 60, ['A']]], '2026-07-05')[0]);
        self::assertSame([[1500, 1500, 0], [60, 60, 0]], [$this->state($source), $this->state($after)]);
        // Datum původního zápisu převezme za storno jen jeden zápis, další zápis dokladu už má vlastní.
        $this->attach($invoice, $this->post([['518', 200, ['A']]], '2026-12-01')[0]);
        self::assertSame([[1500, 1500, 0], [260, 260, 0]], [$this->state($source), $this->state($after)]);
    }

    /** Dva stornované a dva nové zápisy dostanou obě původní data; zrušené storno žádné datum neuvolní. */
    public function testEveryReversalGivesItsDateToOneEntry(): void
    {
        [$invoice, $first] = $this->bill([['518', 1000, ['A']]], '2026-01-10');
        $this->attach($invoice, $second = $this->post([['518', 300, ['A']]], '2026-03-10')[0]);
        $sources = [$this->grant(['A'], [], ['valid_to' => '2026-01-31']), $this->grant(['A'], [], ['valid_from' => '2026-02-01', 'valid_to' => '2026-04-30']), $this->grant(['A'], [], ['valid_from' => '2026-05-01'])];
        $sums = fn(): array => array_map(fn(int $source): float|int => $this->sums($source)[1], $sources);
        $this->reverse($first, '2026-06-01');
        $this->reverse($second, '2026-06-01');
        foreach ([900, 250, 70] as $amount) $this->attach($invoice, $this->post([['518', $amount, ['A']]], '2026-06-02')[0]);
        self::assertSame([900, 250, 70], $sums());
        [$other, $entry] = $this->bill([['518', 100, ['A']]], '2026-01-10');
        $this->reverse($this->reverse($entry, '2026-06-01'), '2026-06-03');
        $this->attach($other, $this->post([['518', 5, ['A']]], '2026-06-04')[0]);
        self::assertSame([1000, 250, 75], $sums());
    }

    /** Ruční částka překryv zdrojů nevyřídí; vyřídí ho nula nebo rozdělení, které se vejde do dosahu podmínek. */
    public function testManualAmountDoesNotHideAnOverlap(): void
    {
        [, , [$line]] = $this->bill([['518', 1000, ['A']], ['518', 5000, ['B']]]);
        [$a, $b, $c] = [$this->grant(['A']), $this->grant(['A']), $this->grant(['B'])];
        $over = function (int ...$sources): array {
            $batch = array_column($this->work->sourceTotals($this->supplier, $this->periods[2026], $sources)['sources'], null, 'id');
            return array_map(function (int $source) use ($batch): float|int {
                $cents = $this->reasonCents($source);
                self::assertSame($this->work->detail($this->supplier, $this->periods[2026], $source)['totals'], $batch[$source]['totals']);
                return $cents['overclaimed'] ?? 0;
            }, $sources);
        };
        self::assertSame([1000, 1000, 0], $over($a, $b, $c));
        foreach ([[1000, null, 1000], [0, null, 0], [400, 600, 0], [400, 700, 100]] as [$first, $second, $excess]) {
            foreach ([[$a, $first], [$b, $second]] as [$source, $amount]) {
                $exception = $this->group($source)['exception'] ?? null;
                if ($exception !== null) $this->remove($exception);
                if ($amount !== null) $this->exception($source, $line, $amount);
            }
            self::assertSame([$excess, $excess, 0], $over($a, $b, $c), "$first / $second");
        }
        $this->remove($this->group($b)['exception']);
        $this->exception($b, $line, 500);
        $third = $this->grant(['A']);
        $this->exception($third, $line, 300);
        self::assertSame([200, 200, 200, 0], $over($a, $b, $third, $c));
        // Ruční částka nad vlastní podmínku: vedle zdroje s nulou v pořádku, jinak překryv nejvýš do výše nároku.
        $this->pdo->prepare("UPDATE nonprofit_funding_work_sources SET status = 'cancelled' WHERE id IN (?, ?)")->execute([$third, $c]);
        foreach ([[$b, 0, [0, 0]], [$a, 1500, [0, 0]], [$b, 100, [600, 100]]] as [$source, $amount, $expected]) {
            $this->remove($this->group($source)['exception']);
            $this->exception($source, $line, $amount);
            self::assertSame($expected, $over($a, $b));
        }
        // Ruční částka nad vlastní podmínku a nad volný zbytek účtu se ohlásí dál u všech, koho se může týkat.
        [, , [$line]] = $this->bill([['501', 1000, ['S']], ['501', 5000, ['T']]]);
        $this->exception($beyond = $this->grant(['A1']), $line, 500);
        [$rest, , ] = [$this->grant(['T']), $this->grant(['S']), $this->grant(['S'])];
        self::assertSame([1500, 1500], $over($beyond, $rest));
    }

    /** Vazba na řádek je ruční částka, která dosáhne jen na svůj řádek: čerpaný řádek se nenabídne ani neuloží, volný vedle cizího překryvu ano. */
    public function testLinkMeetsOnlySourcesOfItsLine(): void
    {
        [, , [$used, $free]] = $this->bill([['518', 1000, ['A']], ['518', 5000]]);
        $plain = $this->plain();
        $offer = fn(): array => array_map(static fn(int $cents): int => intdiv($cents, 100), array_column($this->work->costCandidates($this->supplier, $this->periods[2026], $plain, '', 1)['rows'], 'capacity_cents', 'id'));
        $a = $this->grant(['A']);
        self::assertSame([$free => 5000], $offer());
        $this->expectError(fn() => $this->allocate($plain, $used, 500), 'funding_work_capacity_exceeded', ['capacity_cents' => 0]);
        // Dva zdroje se na prvním řádku překrývají; druhého řádku ani zdroje na něm se to netýká.
        $twin = $this->grant(['A']);
        self::assertSame([$free => 5000], $offer());
        $this->allocate($plain, $free, 5000);
        self::assertSame([[1000, ['overclaimed' => 1000]], [1000, ['overclaimed' => 1000]]], [[$this->sums($a)[1], $this->reasonCents($a)], [$this->sums($twin)[1], $this->reasonCents($twin)]]);
        // Ruční 400 a 300 nechá na řádku 300.
        $this->exception($a, $used, 400);
        $this->exception($twin, $used, 300);
        self::assertSame([$used => 300], $offer());
        $this->expectError(fn() => $this->allocate($plain, $used, 301), 'funding_work_capacity_exceeded', ['capacity_cents' => 30000]);
        $this->allocate($plain, $used, 300);
        self::assertSame([[], []], [$this->reasons($a), $this->reasons($twin)]);
        // Zvýší-li se nárok zdrojů až po vazbě, ohlásí to oba.
        $this->remove($this->group($a)['exception']);
        self::assertSame([600, 600], [$this->reasonCents($a)['overclaimed'], $this->reasonCents($twin)['overclaimed']]);
    }

    /** Dvě vazby na řádky téhož zdroje: volný zbytek se počítá dohromady, zdroj jiného řádku se neptá. */
    public function testLinksShareTheRoomOfOneSource(): void
    {
        [, , [$first, $second]] = $this->bill([['518', 600, ['A']], ['518', 400, ['A']], ['518', 200, ['B']], ['518', 5000]]);
        [$a, $b, $plain] = [$this->grant(['A']), $this->grant(['B']), $this->plain()];
        $this->exception($a, $first, 500);
        $this->allocate($plain, $first, 300);
        $this->expectError(fn() => $this->allocate($plain, $second, 201), 'funding_work_capacity_exceeded', ['capacity_cents' => 20000]);
        $this->allocate($plain, $second, 200);
        self::assertSame([[], []], [$this->reasons($a), $this->reasons($b)]);
        // Totéž z druhé strany: ruční částka zdroje se musí vejít vedle vazeb na jeho řádcích, i když má účet místo.
        $version = $this->group($a)['exception']['row_version'];
        $this->expectError(fn() => $this->exception($a, $first, 600, version: $version), 'funding_work_capacity_exceeded', ['capacity_cents' => 50000]);
        $this->pdo->prepare('UPDATE nonprofit_funding_work_allocations SET amount_cents = 40000 WHERE linked_line_id = ?')->execute([$second]);
        self::assertSame([['overclaimed' => 200], []], [$this->reasonCents($a), $this->reasonCents($b)], 'Účet má místo, přečerpaný je jen řádek.');
    }

    /** Ruční částka zdroje, který se překryvu na témže dokladu neúčastní, jde zvýšit do výše volného nákladu. */
    public function testForeignOverlapDoesNotBlockAManualAmount(): void
    {
        [, , [, $line]] = $this->bill([['518', 1000, ['A']], ['518', 5000, ['B']]]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        $this->grant(['A']);
        $this->exception($b, $line, 3000);
        $version = $this->group($b)['exception']['row_version'];
        $this->exception($b, $line, 3500, version: $version);
        self::assertSame([3500, []], [$this->sums($b)[1], $this->reasonCents($b)]);
        self::assertSame(['overclaimed' => 1000], $this->reasonCents($a));
    }

    /** Náklady akce samostatného dobropisu ani přesunu nejde ruční částkou vynulovat: snižují dál a upozornění zůstane. */
    public function testActionCostsOfAReductionStay(): void
    {
        $this->bill([['518', 10000, ['A']]]);
        [, , [$note]] = $this->bill([['518', -3000, ['A']]]);
        $source = $this->grant(['A'], [], ['max_share_percent' => '60']);
        $this->exception($source, $note, 0, action: 0);
        self::assertSame([[7000, 10000], ['unlinked_correction' => -3000]], [$this->sums($source), $this->reasonCents($source)]);
    }

    /** Je-li nový náklad už v opravném zápisu dvojice, datum původního převzal on a další zápis dokladu má vlastní. */
    public function testReplacementInsideThePairCorrectionTakesTheDate(): void
    {
        [$invoice, $entry] = $this->bill([['518', 1000, ['A']]], '2026-06-10');
        $this->attach($invoice, $fix = $this->post([['518', -1000, ['A']], ['518', 900, ['A']]], '2026-09-01')[0]);
        $pair = $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no, replacement_pair_no) VALUES (?, ?, 1, ?, 1, ?)');
        $pair->execute([$this->supplier, $entry, $fix, 2]);
        $this->attach($invoice, $this->post([['518', 200, ['A']]], '2026-10-01')[0]);
        $source = $this->grant(['A'], [], ['valid_to' => '2026-06-30']);
        self::assertSame(900, $this->sums($source)[1]);
        $this->pdo->prepare('UPDATE journal_pair_reversals SET replacement_pair_no = NULL WHERE entry_id = ?')->execute([$entry]);
        self::assertSame(1100, $this->sums($source)[1]);
    }

    /** Vazba na užší řádek dvou zdrojů, které jejich řádky už celé vyčerpaly: nenabídne se, neuloží a ruční částku vedle ní nejde zvýšit. */
    public function testLinkCountsOtherLinesOfMeetingSources(): void
    {
        [, , [$first, $second, $free]] = $this->bill([['518', 100, ['A']], ['518', 100, ['A', 'S']], ['518', 100]]);
        [$a, $s, $plain] = [$this->grant(['A']), $this->grant(['S']), $this->plain()];
        $this->exception($a, $first, 100);
        self::assertSame([[], []], [$this->reasons($a), $this->reasons($s)]);
        $offer = fn(): array => array_column($this->work->costCandidates($this->supplier, $this->periods[2026], $plain, '', 1)['rows'], 'capacity_cents', 'id');
        self::assertSame([$free => 10000], $offer());
        $this->expectError(fn() => $this->allocate($plain, $first, 1), 'funding_work_capacity_exceeded', ['capacity_cents' => 0]);
        $this->exception($a, $first, 60, version: $this->group($a)['exception']['row_version']);
        self::assertSame([$first => 4000, $free => 10000], $offer());
        $this->allocate($plain, $first, 40);
        $this->expectError(fn() => $this->exception($a, $first, 61, version: $this->group($a)['exception']['row_version']), 'funding_work_capacity_exceeded', ['capacity_cents' => 6000]);
        self::assertSame([[], []], [$this->reasons($a), $this->reasons($s)]);
    }

    /** Překryv cizích zdrojů na vedlejším řádku volnému zbytku nevadí, ubírá ho jen nárok, který se na vedlejší řádek už nevejde. */
    public function testForeignOverlapLeavesRoomForALink(): void
    {
        $this->value('akce', 'C');
        [, , [$first, , $half]] = $this->bill([['518', 100, ['A']], ['518', 100, ['A', 'S']], ['518', 80, ['B' => 0.5, 'C' => 0.5]], ['518', 70, ['B']]]);
        [$a, $s, , , $plain] = [$this->grant(['A']), $this->grant(['S']), $this->grant(['S']), $this->grant(['B']), $this->plain()];
        $this->exception($a, $first, 50);
        // Zdroj {B} bere ze třetího řádku polovinu a poslední celý; s překryvem ostatních nemá nic společného.
        self::assertSame([$first => 5000, $half => 4000], array_column($this->work->costCandidates($this->supplier, $this->periods[2026], $plain, '', 1)['rows'], 'capacity_cents', 'id'));
        $this->expectError(fn() => $this->allocate($plain, $first, 51), 'funding_work_capacity_exceeded', ['capacity_cents' => 5000]);
        $this->expectError(fn() => $this->allocate($plain, $half, 41), 'funding_work_capacity_exceeded', ['capacity_cents' => 4000]);
        $this->allocate($plain, $first, 50);
        $this->allocate($plain, $half, 40);
        self::assertSame([[], ['overclaimed' => 100]], [$this->reasonCents($a), $this->reasonCents($s)]);
    }

    /** Ruční nula u přesunu: po stornu obou dvojic nezbude nic ani jednomu projektu, s náhradou platí dál jen její úbytek. */
    public function testManualZeroOfAMoveAfterPairReversals(): void
    {
        [$entry, [$to, $from]] = $this->post([['518', 1000, ['A']], ['518', -1000, ['B']]]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        $this->exception($a, $to, 0);
        $this->exception($b, $from, 0);
        self::assertSame([0, -1000], [$this->sums($a)[1], $this->sums($b)[1]]);
        [$fix] = $this->post([['518', -1000, ['A']], ['518', 1000, ['B']]], '2026-09-01');
        $pair = $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?, ?, ?, ?, ?)');
        foreach ([1, 2] as $no) $pair->execute([$this->supplier, $entry, $no, $fix, $no]);
        self::assertSame([0, 0], [$this->sums($a)[1], $this->sums($b)[1]]);
        $this->lines($fix, [['518', 900, ['A']], ['518', -900, ['B']]]);
        self::assertSame([0, -900], [$this->sums($a)[1], $this->sums($b)[1]]);
    }

    /** Haléř ze zaokrouhlení rozpadů se nehlásí, skutečný rozdíl těsně nad ním ano; bez rozdělených řádků se hlásí každý haléř. */
    public function testRoundingIsNotReported(): void
    {
        $half = ['A' => 0.5, 'B' => 0.5];
        [$invoice] = $this->bill([['518', 33.33, $half], ['518', 33.33, $half], ['518', 33.33, $half]]);
        $this->note($invoice, [['518', -99.99, $half]]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        self::assertSame([[], []], [$this->reasons($a), $this->reasons($b)]);
        self::assertEqualsWithDelta(0, $this->sums($a)[1] + $this->sums($b)[1], 0.001);
        // Totéž u dílu bez hodnoty a u dílu, který patří oběma podmínkám.
        foreach ([[[33.33, 33.33, 33.33], [99.99]], [[99.99], [33.33, 33.33, 33.33]]] as $i => [$costs, $credits]) foreach ([['D' => 0.5, 'C' => 0.5], ['D' => 0.5, 'C' => 0.5, 'S' => 0.5, 'T' => 0.5]] as $k => $values) {
            [$code, $other] = ["D$i$k", "C$i$k"];
            $this->value('akce', $code);
            $this->value('akce', $other);
            $named = array_combine(array_map(static fn(string $name): string => ['D' => $code, 'C' => $other][$name] ?? $name, array_keys($values)), $values);
            [$split] = $this->bill([...array_map(static fn(float $cents): array => ['518', $cents, $named], $costs), ...($k === 0 ? [['518', 10, [$code, 'S']], ['518', 10, [$other, 'S']]] : [])]);
            $this->note($split, array_map(static fn(float $cents): array => ['518', -$cents, $named], $credits));
            $sources = $k === 0 ? [$this->grant([$code, 'S']), $this->grant([$other, 'S'])] : array_map($this->grant(...), [[$code], [$code, 'S'], [$other], [$other, 'S']]);
            foreach ($sources as $source) self::assertSame([], $this->reasons($source), "$i/$k");
        }
        // Čtyři rozdělené řádky snesou 0,02 Kč; zbylý dobropis −0,03 Kč už ne.
        $this->note($invoice, [['518', -0.03, ['A']]]);
        self::assertArrayHasKey('unresolved_correction', $this->reasonCents($a));
        $this->value('akce', 'C');
        [$whole] = $this->bill([['518', 100, ['C']]]);
        $this->note($whole, [['518', -100.01, ['C']]]);
        self::assertSame(['unresolved_correction' => 0.01], $this->reasonCents($this->grant(['C'])));
    }

    /**
     * Přesun samostatným interním dokladem je druhý doklad: nula na faktuře se ho netýká. Zdroji s oběma projekty nezmění nic, jednomu ze
     * dvou zdrojů téhož projektu sníží náklady, i když fakturu nečerpal.
     */
    public function testMoveByAnotherDocumentAfterManualZero(): void
    {
        [, , [$line]] = $this->bill([['518', 1000, ['A']]]);
        [$both, $first, $second] = [$this->grant(['A', 'B']), $this->grant(['A']), $this->grant(['A'])];
        foreach ([$both, $second] as $source) $this->exception($source, $line, 0);
        $this->internal($this->post([['518', 1000, ['B']], ['518', -1000, ['A']]])[0]);
        self::assertSame([0, 0, -1000], [$this->sums($both)[1], $this->sums($first)[1], $this->sums($second)[1]]);
        self::assertSame([[], [], []], [$this->reasons($both), $this->reasons($first), $this->reasons($second)]);
    }

    /** Náklad, který na nákladový účet dostala až oprava dvojice, je původní náklad: dobropis bez hodnoty je k dořešení a ruční částka platí. */
    public function testReplacementInsideAPairCorrectionIsACost(): void
    {
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id, account_code, name, account_type) VALUES (?, '042', 'Synthetic', 'asset')")->execute([$this->supplier]);
        $this->accounts['042'] = (int) $this->pdo->lastInsertId();
        [$invoice, $entry] = $this->bill([['042', 1000, ['A']]], '2026-06-10');
        $this->attach($invoice, $fix = $this->post([['042', -1000, ['A']], ['518', 1000, ['A']]], '2026-09-01')[0]);
        $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no, replacement_pair_no) VALUES (?, ?, 1, ?, 1, 2)')->execute([$this->supplier, $entry, $fix]);
        $this->note($invoice, [['518', -300]]);
        $source = $this->grant(['A'], [], ['max_share_percent' => '60']);
        self::assertSame([1000, 1000, 300], $this->state($source));
        $line = (int) $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id WHERE l.entry_id = $fix AND a.account_code = '518'")->fetchColumn();
        $this->exception($source, $line, 700, action: 700);
        self::assertSame([[700, 700, 0], 42000], [$this->state($source), $this->outcome($source)['eligible_cents']]);
    }

    /** Dobropis s jiným střediskem nevyruší překryv s původním střediskem. */
    public function testOverlapsWithDifferentSourcesDoNotCancelOut(): void
    {
        [$invoice] = $this->bill([['518', 500, ['A', 'S']], ['518', 500, ['A']]]);
        $this->note($invoice, [['518', -500, ['A', 'T']]]);
        [$a, $s, $t] = [$this->grant(['A']), $this->grant(['S']), $this->grant(['T'])];
        self::assertSame([['overclaimed' => 500], ['overclaimed' => 500]], [$this->reasonCents($a), $this->reasonCents($s)]);
        self::assertArrayNotHasKey('overclaimed', $this->reasonCents($t));
    }

    /** Pět zdrojů do kruhu se pozná už při uložení poslední ruční částky. */
    public function testRingOfManualAmountsIsRefused(): void
    {
        foreach (range(1, 5) as $i) $this->value('akce', "R$i");
        [, , $lines] = $this->bill([...array_map(static fn(int $i): array => ['518', 100, ["R$i"]], range(1, 5)), ['518', 1000]]);
        $sources = array_map(fn(array $pair): int => $this->grant(["R$pair[0]", "R$pair[1]"]), [[5, 1], [1, 2], [2, 3], [3, 4], [4, 5]]);
        foreach ([150, 60, 150, 60, 80] as $i => $amount) $this->exception($sources[$i], $lines[0], $amount);
        foreach ($sources as $source) self::assertSame([], $this->reasons($source));
        $version = $this->group($sources[4])['exception']['row_version'];
        $this->expectError(fn() => $this->exception($sources[4], $lines[0], 90, version: $version), 'funding_work_capacity_exceeded', ['capacity_cents' => 8000]);
    }

    /** Haléře rozdělených řádků jiných zdrojů neskryjí skutečný překryv. */
    public function testRoundingOfOtherSourcesDoesNotHideAnOverlap(): void
    {
        $this->value('akce', 'C');
        [, , $lines] = $this->bill([...array_fill(0, 40, ['518', 33.33, ['A' => 0.5, 'B' => 0.5]]), ['518', 1000, ['C', 'S']], ['518', 50]]);
        [$c, $s] = [$this->grant(['C']), $this->grant(['S'])];
        foreach (['A', 'B'] as $value) $this->grant([$value]);
        $this->exception($s, $lines[40], 0.3);
        self::assertSame([['overclaimed' => 0.3], ['overclaimed' => 0.3]], [$this->reasonCents($c), $this->reasonCents($s)]);
        $this->exception($c, $lines[40], 999.7);
        self::assertSame([[], []], [$this->reasons($c), $this->reasons($s)]);
        $this->expectError(fn() => $this->exception($s, $lines[40], 0.4, version: $this->group($s)['exception']['row_version']), 'funding_work_capacity_exceeded', ['capacity_cents' => 30]);
    }

    /** Rozpady cizích zdrojů neomluví ruční částku nad náklad; haléř z vlastních rozpadů projde. */
    public function testRoundingOfOtherSourcesDoesNotRaiseTheLimit(): void
    {
        $this->value('akce', 'C');
        [, , $lines] = $this->bill([...array_fill(0, 100, ['518', 10, ['A' => 0.5, 'B' => 0.5]]), ['518', 10, ['C']]]);
        foreach (['A', 'B'] as $value) $this->grant([$value], [], ['account_prefixes' => ['518']]);
        $c = $this->grant(['C']);
        $this->expectError(fn() => $this->exception($c, $lines[100], 10.9), 'funding_work_capacity_exceeded', ['capacity_cents' => 1000]);
        $this->exception($c, $lines[100], 10);
        self::assertSame([], $this->reasons($c));

        // Zdroj, který sám sčítá čtyři rozpůlené řádky, smí být o haléř výš.
        [, , $lines] = $this->bill([...array_fill(0, 4, ['501', 33.33, ['A' => 0.5, 'B' => 0.5]])]);
        [$a, $b] = [$this->grant(['A'], [], ['account_prefixes' => ['501']]), $this->grant(['B'], [], ['account_prefixes' => ['501']])];
        $own = $this->outcome($a)['claimed_cents'];
        $sum = $own + $this->outcome($b)['claimed_cents'];
        self::assertSame(13332, $sum);
        $this->exception($a, $lines[0], $own / 100 + 0.01);
        self::assertSame([[], []], [$this->reasons($a), $this->reasons($b)]);
    }

    /** Souhrn jednoho zdroje dá totéž co všech i u dokladu, na jehož další zápis s rozpadem zdroj nedosáhne. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testSummaryOfOneSourceKnowsDividedLinesItDoesNotReach(bool $fits): void
    {
        $this->value('akce', 'C');
        $invoice = $this->invoice();
        [, [$first]] = $this->post([['518', 1000, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->attach($invoice, $this->post([['518', 1000, ['B' => 0.6, 'C' => 0.4, 'S' => 0.5, 'T' => 0.5]], ...($fits ? [['518', 1000]] : [])], '2026-06-02')[0]);
        $sources = [$this->grant(['A']), $this->grant($fits ? ['A', 'B'] : ['B']), $this->grant(['S'])];
        // Nároky 900 + 700 + 200 se rovnají tomu, na co zdroje dohromady dosáhnou; 600 + 500 mají společných 300.
        foreach ($fits ? [2 => 200, 0 => 900, 1 => 700] : [1 => 600] as $i => $amount) $this->exception($sources[$i], $first, $amount);
        $claims = $this->claims();
        $all = $claims->totals($sources, $index);
        $over = static fn(array $row): int => $row['reasons']['overclaimed'] ?? 0;
        self::assertSame($fits ? [0, 0, 0] : [0, 30000, 30000], array_map(static fn(array $row): int => $row['reasons']['overclaimed']['cents'] ?? 0, array_values($all)));
        foreach ($sources as $source) {
            self::assertEquals($all[$source], $claims->totals([$source])[$source]);
            self::assertSame($all[$source]['reasons']['overclaimed']['cents'] ?? 0, array_sum(array_map($over, $claims->page($source, $index[$source]))));
        }
    }

    /** Ruční částka a překryv na řádku rozděleném podle dvou typů: společně dosáhnou zdroje jen na sjednocení svých dílů. */
    public function testManualOverlapOnDividedLine(): void
    {
        [, , [$line]] = $this->bill([['518', 1000, ['A' => 0.6, 'B' => 0.4, 'S' => 0.5, 'T' => 0.5]], ['518', 5000]]);
        [$a, $s] = [$this->grant(['A']), $this->grant(['S'])];
        $over = fn(int $source): float|int => $this->reasonCents($source)['overclaimed'] ?? 0;
        // Projekt A 600 a středisko S 500 mají společných 300, dohromady dosáhnou na 800.
        $this->exception($a, $line, 300);
        self::assertSame([0, 0], [$over($a), $over($s)]);
        // Projekt B se potkává jen se střediskem; ruční částky u projektu A se to netýká.
        $b = $this->grant(['B']);
        self::assertSame([0, 200, 200], [$over($a), $over($s), $over($b)]);
        $this->pdo->prepare("UPDATE nonprofit_funding_work_sources SET status = 'cancelled' WHERE id = ?")->execute([$b]);
        $this->remove($this->group($a)['exception']);
        $this->exception($a, $line, 500);
        self::assertSame([200, 200], [$over($a), $over($s)]);
    }

    /** P2: storno jedné dvojice po konci platnosti se započte jako storno zápisu a nový náklad v témže zápisu má datum původního. */
    public function testPairReversalCountsAsReversal(): void
    {
        [$entry] = $this->post([['518', 1000, ['A']], ['501', 40, ['A']]], '2026-06-10');
        [$fix] = $this->post([['518', -1000, ['A']]], '2026-09-01');
        $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?, ?, 1, ?, 1)')->execute([$this->supplier, $entry, $fix]);
        $source = $this->grant(['A'], [], ['valid_to' => '2026-06-30']);
        self::assertSame([40, 40, 0], $this->state($source));
        $this->lines($fix, [['518', 900, ['A']]]);
        self::assertSame([940, 940, 0], $this->state($source));
    }

    /** P3: rozdělení režie interním dokladem ani společná alokace nemají co dořešit. */
    public function testOverheadSplitIsNotUnresolved(): void
    {
        $this->bill([['518', 100]]);
        $this->internal($this->post([['518', 60, ['A']], ['518', 40, ['B']], ['518', -100]])[0]);
        foreach (['A' => 60, 'B' => 40] as $value => $amount) {
            $source = $this->grant([$value]);
            self::assertSame([[$amount, $amount, 0], []], [$this->state($source), $this->reasons($source)]);
        }
    }

    /** Alokace, která přesune náklad na jinou akci, a její zrušení až v dalším roce: první rok ho ohlásí, druhý započte. */
    public function testAllocationBetweenActionsCancelledInTheNextYear(): void
    {
        [, , [$line]] = $this->bill([['518', 50, ['A']], ['518', 20, ['A']]], '2026-05-01');
        $batch = $this->share([$line], '2026-06-30');
        $this->unshare($batch, '2027-02-10');
        $this->movePart($batch);
        foreach (['A' => [40, 30], 'B' => [30, -30]] as $value => [$amount, $later]) {
            $source = $this->grant([$value]);
            self::assertSame([[$amount, $amount, 0], ['later_correction' => $later]], [$this->state($source), $this->reasonCents($source)], $value);
            $next = $this->work->create($this->supplier, $this->periods[2027], $this->input(['valid_from' => '2027-01-01', 'valid_to' => '2027-12-31', 'conditions' => $this->conditions([$value])]), $this->actor)['source']['id'];
            $totals = $this->work->detail($this->supplier, $this->periods[2027], $next)['totals']['dimension'];
            self::assertSame([$later * 100, $later * 100, true, false, [['earlier_correction', $later * 100]]], [$totals['action_cents'], $totals['claimed_cents'], $totals['final'], $totals['blocked'],
                array_map(static fn(array $r): array => [$r['code'], $r['cents']], $totals['reasons'])], $value);
        }
    }

    /** Zrušení alokace v témže roce má datum alokace, i když přijde po konci platnosti; nová alokace téhož nákladu má datum vlastní. */
    public function testAllocationBetweenActionsCancelledAfterValidity(): void
    {
        [, , [$line]] = $this->bill([['518', 50, ['A']]], '2026-05-01');
        $batch = $this->share([$line], '2026-06-30');
        $this->unshare($batch, '2026-09-10');
        $this->movePart($batch);
        $sources = [];
        foreach (['A', 'B'] as $value) foreach (['2026-06-30', '2026-12-31'] as $to) $sources[] = $this->grant([$value], [], ['valid_to' => $to]);
        $state = fn(): array => array_map(fn(int $source): array => $this->sums($source), $sources);
        self::assertSame([[50, 50], [50, 50], [0, 0], [0, 0]], $state());
        // Nová alokace je samostatný doklad z října: zdroj platný do června ji nevidí.
        $again = $this->share([$line], '2026-10-31');
        $this->unshare($again, '2026-11-30');
        $this->movePart($again);
        self::assertSame([[50, 50], [50, 50], [0, 0], [0, 0]], $state());
        $this->pdo->prepare('UPDATE journal_entries e JOIN joint_allocation_cancellations c ON c.reversal_entry_id = e.id SET e.posted_at = NULL WHERE c.batch_id = ?')->execute([$again]);
        self::assertSame([[50, 50], [20, 20], [0, 0], [30, 30]], $state());
    }

    /** Přesun nákladu mezi akcemi interním dokladem není dobropis bez vazby. */
    public function testMoveBetweenActionsIsNotAnUnlinkedCorrection(): void
    {
        $this->bill([['518', 1000, ['A']]]);
        $this->internal($this->post([['518', 400, ['B']], ['518', -400, ['A']]])[0]);
        foreach (['A' => 600, 'B' => 400] as $value => $amount) {
            $source = $this->grant([$value]);
            self::assertSame([[$amount, $amount, 0], []], [$this->state($source), $this->reasons($source)]);
        }
    }

    /** P4: dobropis bez střediska, ale s jinou akcí zdroj nezajímá. */
    public function testCreditNoteOfAnotherActionWithoutCenter(): void
    {
        [$invoice] = $this->bill([['518', 100, ['A', 'S']], ['518', 100, ['B', 'S']]]);
        $this->note($invoice, [['518', -30, ['B']]]);
        self::assertSame([[100, 100, 0], [100, 100, 30]], [$this->state($this->grant(['A', 'S'])), $this->state($this->grant(['B', 'S']))]);
    }

    /** P5 a P6: sleva s hodnotou na jiném účtu téhož zdroje je jistá; bez hodnoty ji vyřídí ruční částka na kterémkoli účtu dokladu. */
    public function testDiscountOnAnotherAccountOfTheSource(): void
    {
        [, , [$line, $discount]] = $this->bill([['518', 1000, ['A']], ['549', -100, ['A']]]);
        $source = $this->grant();
        self::assertSame([[900, 900, 0], []], [$this->state($source), $this->reasons($source)]);
        $this->dimensions($discount, []);
        self::assertSame([1000, 1000, 100], $this->state($source));
        $this->exception($source, $line, 900);
        // Nevyplněné náklady akce zůstávají vypočtené.
        self::assertSame([1000, 900, 0], $this->state($source));
        $this->remove($this->group($source)['exception']);
        self::assertSame([1000, 1000, 100], $this->state($source));
    }

    /** U5: nula u nákladového dokladu vyřadí celý díl i s dobropisem, u přesunu nákladu jen kladné díly (P7). */
    public function testManualZeroByKindOfDocument(): void
    {
        [$invoice, , [$line]] = $this->bill([['518', 1000, ['A']]]);
        $this->note($invoice, [['518', -300, ['A']]]);
        $source = $this->grant();
        $this->exception($source, $line, 0);
        self::assertSame([700, 0, 0], $this->state($source));
        $this->exception($source, $line, 0, version: 1, action: 0);
        self::assertSame([0, 0, 0], $this->state($source));

        $this->bill([['518', 2000, ['B']]]);
        [$move, [$moved]] = $this->post([['518', 500, ['A']], ['518', -500, ['B']]]);
        $this->internal($move);
        $both = $this->grant(['A', 'B']);
        self::assertSame(2700, $this->sums($both)[1]);
        $this->exception($both, $moved, 0);
        self::assertSame(2200, $this->sums($both)[1]);
    }

    /** Ruční částka se uloží jen proti stavu, který uživatel viděl. */
    public function testManualAmountRequiresTheSeenState(): void
    {
        [$invoice, $entry, [$line]] = $this->bill([['518', 1000, ['A']]]);
        $source = $this->grant();
        $this->note($invoice, [['518', -300]]);
        $save = fn(int $seen): array => $this->work->saveException($this->supplier, $this->periods[2026], $source, ['line_id' => $line, 'amount_cents' => 70000, 'unresolved_cents' => $seen, 'seen_net_cents' => 70000, 'seen_claimed_cents' => 100000, 'seen_action_cents' => 100000], $this->actor);
        $this->expectError(fn() => $save(0), 'funding_work_version_conflict', ['unresolved_cents' => 30000]);
        $save(30000);
        self::assertSame([700, 700, 0], $this->state($source));
        self::assertGreaterThan(0, $entry);
    }

    /** P10: vazba zdroje bez dimenzí je ruční částka, s nárokem z dimenzí se proto sčítá do čisté částky. */
    public function testLinkCountsAsManualAmount(): void
    {
        [$invoice, , [$line]] = $this->bill([['518', 100, ['A' => 0.5, 'B' => 0.5]]]);
        $source = $this->grant();
        $this->allocate($this->plain(), $line, 50);
        self::assertSame([], $this->reasons($source));
        $this->note($invoice, [['518', -20]]);
        self::assertSame(['overclaimed' => 20, 'unresolved_correction' => 20], $this->reasonCents($source));
    }

    /**
     * Výdejka A 100, úprava téhož dokladu +20 v srpnu a storno protidokladem. Stornovaný doklad dá v témže období nulu, bez storna má úprava
     * vlastní datum, storno v dalším období je jen upozornění.
     *
     * @param array{0:int,1:int,2:int} $state náklady akce, hrazeno, k dořešení @param array<string,int> $reasons
     */
    #[DataProvider('stockCases')]
    public function testReversedStockDocumentGivesZero(bool $adjusted, ?string $reversed, string $to, array $state, array $reasons = []): void
    {
        $this->stockIssue($adjusted, $reversed);
        $source = $this->grant(['A'], [], ['valid_to' => $to]);
        self::assertSame([$state, $reasons], [$this->state($source), $this->reasonCents($source)]);
    }

    public static function stockCases(): iterable
    {
        foreach (['2026-06-30' => 100, '2026-12-31' => 120] as $to => $with) {
            yield "storno, $to" => [false, '2026-09-10', $to, [0, 0, 0]];
            yield "úprava a storno, $to" => [true, '2026-09-10', $to, [0, 0, 0]];
            yield "úprava bez storna, $to" => [true, null, $to, [$with, $with, 0]];
            yield "storno v dalším roce, $to" => [false, '2027-02-10', $to, [100, 100, 0], ['later_correction' => -100]];
            yield "úprava a storno v dalším roce, $to" => [true, '2027-02-10', $to, [$with, $with, 0], ['later_correction' => -120]];
        }
    }

    /** Dodatečné ocenění se rozepisuje na víc dokladů: k žádnému se nepřiřadí a storno jednoho z nich čeká na uživatele, který ho uzavře ruční nulou. */
    #[TestWith(['2026-06-30', 100])]
    #[TestWith(['2026-12-31', 130])]
    public function testReversedStockDocumentWithCostSpreadOverMoreDocuments(string $to, int $amount): void
    {
        [$first, $line] = $this->stockIssue(false, '2026-09-10');
        [$second] = $this->stockIssue(false, null);
        [$entry] = $this->post([['501', 30, ['A']]], '2026-08-15', ['stock_adjustment', null]);
        $this->pdo->prepare("INSERT INTO stock_dated_cost_adjustments(supplier_id, document_id, entry_date, amount, journal_entry_id) VALUES (?, ?, '2026-08-15', 30, ?)")->execute([$this->supplier, $second, $entry]);
        $adjustment = (int) $this->pdo->lastInsertId();
        foreach ([$first => 10, $second => 20] as $document => $share) {
            $this->pdo->prepare("INSERT INTO stock_dated_cost_breakdown(supplier_id, adjustment_id, source_line_id, target_document_id, warehouse_id, stock_item_id, kind, purpose, quantity, amount, account_code, counter_account_code, entry_date)
                VALUES (?, ?, 1, ?, 1, 1, 'expense', 'sale_issue', 1, ?, '501', '131', '2026-08-15')")->execute([$this->supplier, $adjustment, $document, $share]);
        }
        $source = $this->grant(['A'], [], ['valid_to' => $to]);
        self::assertSame([$amount, $amount, 10], $this->state($source));
        $this->exception($source, $line, 0);
        self::assertSame([[$amount, $amount, 0], []], [$this->state($source), $this->reasons($source)]);
    }

    /** Nedá-li stornovaný doklad nulu, nic se nedopočítá a rozdíl čeká na uživatele. */
    public function testReversedStockDocumentThatDoesNotSumToZero(): void
    {
        [$document] = $this->stockIssue(true, '2026-09-10');
        $this->stockAdjustment($document, 2, 5, '2026-10-01');
        self::assertSame([5, 5, 5], $this->state($this->grant(['A'])));
    }

    /** Úprava stornovaného dokladu už neplatí: ruční nula u vratky na sklad čeká na zrušení a nic neodečítá. */
    public function testAdjustmentOfReversedStockDocumentIsNotLive(): void
    {
        $source = $this->grant(['A']);
        $this->stockIssue(true, '2026-09-10', -100, function (int $line) use ($source): void {
            $this->exception($source, $line, 0);
        });
        self::assertSame([[0, 0], ['exception_stale' => 0]], [$this->sums($source), $this->reasonCents($source)]);
    }

    /** Storno celého zápisu, u kterého je zapsaná i oprava dvojice, je pořád celé storno: stornovaný doklad neplatí. */
    public function testWholeReversalHasPrecedenceOverPairReversal(): void
    {
        [, $entry, [$line]] = $this->bill([['518', -300, ['A']]]);
        $source = $this->grant(['A']);
        $this->exception($source, $line, 0);
        self::assertSame(['unlinked_correction'], $this->reasons($source));
        $this->pdo->prepare('INSERT INTO journal_pair_reversals(supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?, ?, 1, ?, 1)')->execute([$this->supplier, $entry, $this->reverse($entry, '2026-09-01')]);
        self::assertSame(['exception_stale' => 0], $this->reasonCents($source));
    }

    /** Ruční nula u faktury, kterou dobropis vynuloval, nahradí celý díl i se zápornou částí. */
    public function testManualZeroOfFullyCreditedInvoice(): void
    {
        [$invoice, , [$line]] = $this->bill([['518', 1000, ['A']]]);
        $source = $this->grant(['A']);
        $this->exception($source, $line, 0);
        $this->note($invoice, [['518', -1000, ['A']]]);
        self::assertSame([0, 0], $this->sums($source));
    }

    /** Dva zdroje s různými typy podmínek se na rozděleném řádku potkají jen společným dílem. */
    public function testOverlapOnDividedLine(): void
    {
        $this->bill([['518', 1000, ['A' => 0.6, 'B' => 0.4, 'S' => 0.5, 'T' => 0.5]]]);
        [$a, $s] = [$this->grant(['A']), $this->grant(['S'])];
        self::assertSame([[600, ['overclaimed' => 300]], [500, ['overclaimed' => 300]]], [[$this->sums($a)[1], $this->reasonCents($a)], [$this->sums($s)[1], $this->reasonCents($s)]]);
    }

    /** P9: storno loňského nákladu vedle letošního zaúčtování téhož dokladu není k dořešení. */
    public function testCorrectionOfEarlierCostBesideCurrentOne(): void
    {
        [$invoice, $entry] = $this->bill([['518', 1000, ['A']]]);
        $source = $this->grant(['A']);
        $this->reverse($entry, '2027-02-01');
        $this->pdo->prepare('UPDATE journal_entries SET source_id = NULL WHERE id = ?')->execute([$entry]);
        $this->attach($invoice, $entry);
        $this->attach($invoice, $this->post([['518', 100, ['A']]], '2027-03-01')[0]);
        $next = $this->work->create($this->supplier, $this->periods[2027], $this->input(['valid_from' => '2027-01-01', 'valid_to' => '2027-12-31', 'conditions' => $this->conditions(['A'])]), $this->actor)['source']['id'];
        $totals = $this->work->detail($this->supplier, $this->periods[2027], $next)['totals']['dimension'];
        self::assertSame([-90000, ['earlier_correction' => -100000]], [$totals['claimed_cents'], array_column($totals['reasons'], 'cents', 'code')]);
        // Nové zaúčtování v dalším roce není oprava loňského nákladu: rok 2026 ukazuje jen storno.
        self::assertSame(['later_correction' => -1000], $this->reasonCents($source));
    }

    /** Středisko zadané jen textem je vyplněná hodnota i u opravy: dobropis jiného střediska zdroj nezpochybní. */
    public function testCreditNoteWithTextualCostCenter(): void
    {
        foreach (['S', 'T'] as $code) {
            $this->pdo->prepare('INSERT INTO cost_centers(supplier_id, code, name) VALUES (?, ?, ?)')->execute([$this->supplier, $code, 'Synthetic ' . $code]);
            $this->pdo->prepare('UPDATE dimension_values SET cost_center_id = ? WHERE id = ?')->execute([(int) $this->pdo->lastInsertId(), $this->values[$code]]);
        }
        $this->pdo->prepare("UPDATE dimension_types SET kind = 'cost_center' WHERE id = ?")->execute([$this->types['stredisko']]);
        [$invoice] = $this->bill([['518', 1000, ['A', 'S']]]);
        [, [$note]] = $this->note($invoice, [['518', -300, ['A']]]);
        $source = $this->grant(['A', 'S']);
        self::assertSame(300, $this->state($source)[2]);
        $this->pdo->prepare("UPDATE journal_entry_lines SET cost_center = 'T' WHERE id = ?")->execute([$note]);
        self::assertSame([1000, 1000, 0], $this->state($source));
    }

    /** Skladová výdejka na A 100. @return array{0:int,1:int} doklad a nákladový řádek */
    private function stockIssue(bool $adjusted, ?string $reversed, int $amount = 100, ?\Closure $before = null): array
    {
        $this->pdo->prepare('INSERT IGNORE INTO warehouses(supplier_id, code, name) VALUES (?, ?, ?)')->execute([$this->supplier, 'SYN', 'Synthetic warehouse']);
        $q = $this->pdo->prepare("SELECT id FROM warehouses WHERE supplier_id = ? AND code = 'SYN'");
        $q->execute([$this->supplier]);
        $warehouse = (int) $q->fetchColumn();
        $document = function (string $type, string $date, float $amount) use ($warehouse): array {
            $this->pdo->prepare("INSERT INTO stock_documents(supplier_id, doc_type, status, doc_date, description, warehouse_id) VALUES (?, ?, 'posted', ?, 'Synthetic stock', ?)")->execute([$this->supplier, $type, $date, $warehouse]);
            $id = (int) $this->pdo->lastInsertId();
            [$entry, [$line]] = $this->post([['501', $amount, ['A']]], $date, ['stock', $id]);
            $this->pdo->prepare('UPDATE stock_documents SET journal_entry_id = ? WHERE id = ?')->execute([$entry, $id]);
            return [$id, $line];
        };
        [$id, $line] = $document('issue', '2026-06-01', $amount);
        if ($adjusted) $this->stockAdjustment($id, 1, 20, '2026-08-01');
        if ($before !== null) $before($line);
        if ($reversed !== null) $this->pdo->prepare("UPDATE stock_documents SET status = 'reversed', reversal_document_id = ? WHERE id = ?")->execute([$document('receipt', $reversed, -$amount - ($adjusted ? 20 : 0))[0], $id]);
        return [$id, $line];
    }

    private function stockAdjustment(int $document, int $revision, float $amount, string $date): void
    {
        $this->pdo->prepare('INSERT INTO stock_accounting_adjustments(supplier_id, document_id, revision, old_amount, new_amount) VALUES (?, ?, ?, 0, ?)')->execute([$this->supplier, $document, $revision, $amount]);
        $id = (int) $this->pdo->lastInsertId();
        [$entry] = $this->post([['501', $amount, ['A']]], $date, ['stock_adjustment', $id]);
        $this->pdo->prepare('UPDATE stock_accounting_adjustments SET journal_entry_id = ? WHERE id = ?')->execute([$entry, $id]);
    }

    /** Souběh nároků s ruční částkou počítá i zápisy dokladu, na které čtený zdroj nedosáhne; detail se nesmí lišit od dávky. */
    public function testManualAmountCountsClaimsInOtherEntriesOfTheDocument(): void
    {
        [$invoice, , [$line]] = $this->bill([['518', 500, ['A']], ['518', 500, ['B']]]);
        $this->note($invoice, [['518', -200, ['B']]]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        $this->exception($a, $line, 500);
        self::assertSame([[500, 500, 0], [], [300, 300, 0], []], [$this->state($a), $this->reasons($a), $this->state($b), $this->reasons($b)]);

        $this->value('akce', 'C');
        [$other, , [$whole]] = $this->bill([['501', 1000, ['A']]]);
        $this->attach($other, $this->post([['501', 300, ['B']], ['501', -300, ['C']]], '2026-06-15')[0]);
        $this->exception($a, $whole, 1000);
        self::assertSame([['overclaimed' => 300], ['overclaimed' => 300]], [$this->reasonCents($a), $this->reasonCents($b)]);
    }

    /** Totéž s vazbou zdroje bez dimenzí. */
    public function testLinkCountsClaimsInOtherEntriesOfTheDocument(): void
    {
        [$invoice, , [$line, $second]] = $this->bill([['518', 500, ['A']], ['518', 500, ['B']]]);
        $this->allocate($this->plain(), $second, 300);
        $this->note($invoice, [['518', -200, ['B']]]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        self::assertSame([['overclaimed' => 300], ['overclaimed' => 300]], [$this->reasonCents($a), $this->reasonCents($b)]);
    }

    /** Zdroj s nedostupnou hodnotou a ruční částkou nesmí shodit výpočet svůj ani ostatních zdrojů na témže dokladu. */
    public function testManualAmountOfSourceWithUnavailableValue(): void
    {
        $repository = $this->c->get(DimensionRepository::class);
        $group = $repository->createGroup('Synthetic group');
        $repository->setSupplierGroup($this->supplier, $group);
        $this->pdo->prepare('INSERT INTO dimension_types(supplier_group_id, code, name) VALUES (?, ?, ?)')->execute([$group, 'syn_group', 'Synthetic group type']);
        $type = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO dimension_values(type_id, supplier_group_id, code, name) VALUES (?, ?, ?, ?)')->execute([$type, $group, 'G', 'Synthetic G']);
        $value = (int) $this->pdo->lastInsertId();
        [, , $lines] = $this->bill([['518', 1000, ['A']], ['549', -100, ['A']]]);
        foreach ($lines as $line) $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id, line_id, dimension_type_id, dimension_value_id, assignment_origin) VALUES (?, ?, ?, ?, 'explicit')")->execute([$this->supplier, $line, $type, $value]);
        $shared = $this->plain(['conditions' => ['action' => [['type_id' => $type, 'value_id' => $value]], 'funded' => []], 'account_prefixes' => ['518']]);
        $this->exception($shared, $lines[0], 100);
        $a = $this->grant(['A'], [], ['account_prefixes' => ['549']]);
        $repository->setSupplierGroup($this->supplier, null);
        self::assertContains('value_unavailable', $this->reasons($shared));
        self::assertNotContains('value_unavailable', $this->reasons($a));
    }

    /** U6: podíl doplněný až po ruční částce vrátí doklad k dořešení, dokud uživatel nezadá i náklady akce. */
    public function testShareAddedAfterManualAmountNeedsActionCosts(): void
    {
        [$invoice, , [$line]] = $this->bill([['518', 500, ['A']], ['518', 500, ['B']]]);
        $this->note($invoice, [['518', -200]]);
        $source = $this->grant(['A']);
        $this->exception($source, $line, 400);
        self::assertSame([500, 400, 0], $this->state($source));
        $this->pdo->prepare('UPDATE nonprofit_funding_work_sources SET max_share_percent = 60 WHERE id = ?')->execute([$source]);
        self::assertSame(200, $this->state($source)[2]);
        $this->exception($source, $line, 400, version: 1, action: 400);
        self::assertSame([400, 400, 0], $this->state($source));
    }

    /** Ruční částka u dokladu k dořešení se neuloží, dokud požadavek neřekne, jakou spornou částku uživatel viděl. */
    public function testManualAmountMustNameTheUnresolvedAmount(): void
    {
        [$invoice, , [$line]] = $this->bill([['518', 1000, ['A']]]);
        $this->note($invoice, [['518', -300]]);
        $source = $this->grant(['A']);
        $this->expectError(fn() => $this->work->saveException($this->supplier, $this->periods[2026], $source, ['line_id' => $line, 'amount_cents' => 50000, 'seen_net_cents' => 70000, 'seen_claimed_cents' => 100000, 'seen_action_cents' => 100000, 'reason' => 'Synthetic', 'expected_version' => null], $this->actor), 'funding_work_version_conflict', ['unresolved_cents' => 30000]);
        self::assertSame([1000, 1000, 300], $this->state($source));
    }

    /** R5: ruční částka dokladu, který vypadl z platnosti zdroje, dá nulu a čeká na zrušení. */
    public function testManualAmountOutsideValidityIsStale(): void
    {
        [, , [$line]] = $this->bill([['518', 1000, ['A']]]);
        $source = $this->grant(['A']);
        $this->exception($source, $line, 600);
        $this->pdo->prepare("UPDATE nonprofit_funding_work_sources SET valid_to = '2026-05-31' WHERE id = ?")->execute([$source]);
        self::assertSame([[0, 0], ['exception_stale' => 600]], [$this->sums($source), $this->reasonCents($source)]);
    }

    /** Navázaný dobropis vyšší než faktura je k dořešení, není to snížení bez vazby. */
    public function testLinkedCreditNoteAboveItsInvoiceIsNotUnlinked(): void
    {
        [$invoice] = $this->bill([['518', 500, ['A']]]);
        $this->note($invoice, [['518', -700, ['A']]]);
        self::assertSame(['unresolved_correction' => 200], $this->reasonCents($this->grant(['A'])));
    }

    /** Náklady akce jsou jen na účtech akce: hrazený náklad jinde je nezvýší, ruční částka jen s vyplněnými náklady akce. */
    public function testActionCostsAreOnlyOnActionAccounts(): void
    {
        [, , [, $line]] = $this->bill([['518', 1000, ['A']], ['501', 500, ['A']]]);
        $source = $this->grant(['A'], [], ['action_account_prefixes' => ['518'], 'max_share_percent' => '60']);
        $eligible = fn(): int => $this->outcome($source)['eligible_cents'];
        self::assertSame([[1000, 1500, 0], 60000], [$this->state($source), $eligible()]);
        $this->exception($source, $line, 300);
        self::assertSame([[1000, 1300, 0], 60000], [$this->state($source), $eligible()]);
        $this->exception($source, $line, 300, version: 1, action: 300);
        self::assertSame([[1300, 1300, 0], 78000], [$this->state($source), $eligible()]);
    }

    /** U6 na účtu mimo účty akce: spor vyřídí ruční částka na účtu akce, a nemá-li doklad žádný, není na co se ptát. */
    public function testDisputeOnAccountOutsideTheAction(): void
    {
        $outside = ['action_account_prefixes' => ['518'], 'max_share_percent' => '60'];
        [$invoice, , [$first, $second]] = $this->bill([['518', 1000, ['A']], ['501', 500, ['A']]]);
        $this->note($invoice, [['501', -200]]);
        $source = $this->grant(['A'], [], $outside);
        $this->exception($source, $second, 300);
        self::assertSame([1000, 1300, 200], $this->state($source));
        $this->exception($source, $first, 1000, action: 1000);
        self::assertSame([1000, 1300, 0], $this->state($source));

        [$other, , [$line]] = $this->bill([['501', 500, ['B']]]);
        $this->note($other, [['501', -200]]);
        $only = $this->grant(['B'], [], $outside);
        $this->exception($only, $line, 300);
        self::assertSame([0, 300, 0], $this->state($only));
    }

    /** U5: co udělá ruční nula, rozhoduje součet nákladů celého dokladu. */
    public function testManualZeroFollowsTheTotalOfTheDocument(): void
    {
        $this->value('akce', 'C');
        // Kladný původní náklad: nahradí celý díl.
        [$invoice, , [$line]] = $this->bill([['518', 1000, ['A']]]);
        $this->note($invoice, [['518', -300, ['A']]]);
        $a = $this->grant(['A']);
        $this->exception($a, $line, 0);
        self::assertSame(0, $this->state($a)[1]);
        // Součet nula: přesun z B na C. Nula vyřadí jen kladný díl, úbytek zůstane.
        $this->bill([['518', 1000, ['B']]]);
        [$move, [$to, $from]] = $this->post([['518', 400, ['C']], ['518', -400, ['B']]]);
        $this->internal($move);
        [$b, $c] = [$this->grant(['B']), $this->grant(['C'])];
        $this->exception($c, $to, 0);
        $this->exception($b, $from, 0);
        self::assertSame([0, 600], [$this->state($c)[1], $this->state($b)[1]]);
        // Záporný součet, i když má doklad i kladný řádek: z hrazeného se vyřadí, náklady akce sníží dál.
        $this->value('akce', 'D');
        [, , [$negative]] = $this->bill([['518', -300, ['D']], ['518', 100, ['D']]]);
        $d = $this->grant(['D']);
        self::assertSame([-200, -200], $this->sums($d));
        $this->exception($d, $negative, 0);
        self::assertSame([-200, 0], $this->sums($d));
    }

    /** Díl 30 Kč dostane v alokaci i v jejím zrušení akci B; řádky alokace se před zrušením měnit nesmí. */
    private function movePart(int $batch): void
    {
        $moved = $this->pdo->query("SELECT l.id FROM joint_allocation_batches b JOIN joint_allocation_cancellations c ON c.batch_id = b.id JOIN journal_entry_lines l ON l.entry_id IN (b.journal_entry_id, c.reversal_entry_id) WHERE b.id = $batch AND l.amount = 30")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(2, $moved);
        foreach ($moved as $id) $this->dimensions((int) $id, ['B']);
    }
}
