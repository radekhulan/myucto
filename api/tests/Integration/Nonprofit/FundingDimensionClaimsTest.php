<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaimMath;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingDimensionClaims;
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

    /** R29: kdyby se zápis přece dostal do obou cest, zdroj se zablokuje; dvojí součet neprojde tiše. */
    public function testEntryCountedTwiceBlocksTheSource(): void
    {
        $source = $this->grant();
        [$entry, [$line]] = $this->post([['518', 1000, ['A']]], '2026-05-01', ['purchase_invoice', $this->invoice()]);
        $this->share([$line], '2026-06-30');
        $claims = $this->claims();
        $property = new \ReflectionProperty(FundingDimensionClaims::class, 'affected');
        $property->setValue($claims, array_diff_key((new \ReflectionMethod(FundingDimensionClaims::class, 'affected'))->invoke($claims), [$entry => true]));
        $totals = $claims->totals([$source])[$source];
        self::assertArrayHasKey('counted_twice', $totals['reasons']);
        self::assertSame(['blocks' => true, 'open' => true], FundingDimensionClaims::REASONS['counted_twice']);
        self::assertNotSame([], array_filter(iterator_to_array($claims->claims([$source]), false), static fn(array $claim): bool => isset($claim['reasons']['counted_twice'])));
        self::assertSame([], $this->reasons($source));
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
        $this->work->update($this->supplier, $this->periods[2026], $source, $this->input(['conditions' => $this->conditions(['A']), 'account_prefixes' => ['50']]), $this->detail($source)['source']['row_version'], '', $this->actor);
        $result = $this->outcome($source);
        self::assertSame([50000, false, true], [$result['claimed_cents'], $result['final'], $result['blocked']]);
        self::assertSame(['exception_account'], $this->reasons($source));
        $this->remove($this->group($source)['exception']);
        self::assertSame([], $this->reasons($source));
    }

    /** Dva doklady přesunuté jednou alokací z loňska mají stejný zápis i účet, na stránce se nesmí zaměnit. */
    public function testDocumentsOfOneAllocationStayApart(): void
    {
        $lines = [];
        foreach ([300, 200] as $amount) $lines[] = $this->post([['518', $amount, ['A']]], '2026-05-01', ['purchase_invoice', $this->invoice()])[1][0];
        $next = $this->work->create($this->supplier, $this->periods[2027], $this->input(['conditions' => $this->conditions(['A']), 'valid_from' => '2027-01-01', 'valid_to' => '2027-12-31']), $this->actor)['source']['id'];
        $this->share($lines, '2027-02-01');
        $groups = $this->work->detail($this->supplier, $this->periods[2027], $next)['groups'];
        self::assertCount(2, $groups);
        self::assertCount(2, array_unique(array_column($groups, 'document_key')));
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

    /** A10 (R20): záporný účet dobropisu sníží ostatní účty téhož dokladu, i mimo účty akce. */
    public function testNegativeAccountLowersOtherAccountsOfTheDocument(): void
    {
        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 100, ['A']], ['501', 50, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['501', -70, ['A']]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        $all = $this->grant();
        self::assertSame([80, 80], $this->sums($all));
        self::assertSame(['transferred'], $this->reasons($all));
        self::assertTrue($this->outcome($all)['final']);
        self::assertSame([80, 80], $this->sums($this->grant(['A'], [], ['action_account_prefixes' => ['518'], 'account_prefixes' => ['518']])));
        $this->pdo->exec("UPDATE nonprofit_funding_work_sources SET status = 'cancelled' WHERE id <> $all AND supplier_id = {$this->supplier}");
        $this->expectError(fn() => $this->exception($all, $line, 90), 'funding_work_capacity_exceeded', ['capacity_cents' => 8000]);
    }

    /** A10 (R20): totéž mezi dvěma zápisy jednoho dokladu, které spolu žádná oprava neváže. */
    public function testNegativeAccountLowersOtherEntriesOfTheDocument(): void
    {
        [$first] = $this->post([['518', 100, ['A']]]);
        [$second] = $this->post([['501', -30, ['A']]], '2026-06-05');
        foreach ([$first, $second] as $entry) $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id, doc_type, doc_id, entry_id) VALUES (?, 'invoice', 987654, ?)")->execute([$this->supplier, $entry]);
        $source = $this->grant();
        self::assertSame([70, 70], $this->sums($source));
        self::assertSame(7000, $this->group($source)['net_cents']);
        self::assertSame(['transferred'], $this->reasons($source));
    }

    /** A11: dobropis bez dimenze nárok sníží, i když ho filtr nevidí. */
    public function testCreditNoteWithoutDimensionLowersClaim(): void
    {
        $invoice = $this->invoice();
        $this->post([['518', 1000, ['A' => 0.5, 'B' => 0.5]]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['518', -700]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([300, 300], $this->sums($this->grant()));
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

    /** A30 (R26): dobropis větší než část faktury v platnosti sníží její doklad na nulu a ostatním neublíží. */
    public function testLinkedCorrectionNeverLowersOtherDocuments(): void
    {
        $this->post([['518', 500, ['A']]]);
        $invoice = $this->invoice();
        $this->post([['518', 1000, ['A']]], '2026-06-15', ['purchase_invoice', $invoice]);
        // Převzatá faktura zaúčtovaná dvěma zápisy.
        [$second] = $this->post([['518', 5000, ['A']]], '2026-08-15');
        $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id, doc_type, doc_id, entry_id) VALUES (?, 'purchase_invoice', ?, ?)")->execute([$this->supplier, $invoice, $second]);
        $this->post([['518', -4000, ['A']]], '2026-09-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([500, 500], $this->sums($this->grant(['A'], [], ['valid_to' => '2026-06-30'])));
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

    /** A13, A31 (R21a, R27): pozdější oprava výsledek otevře, vypořádání ho i v uzavřeném období zavře a jde vrátit. */
    public function testLaterCorrectionIsSettledEvenInClosedPeriod(): void
    {
        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 10000, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $source = $this->grant();
        self::assertTrue($this->outcome($source)['final']);
        $this->expectError(fn() => $this->settle($source, $this->group($source), 5000), 'funding_work_nothing_to_settle');
        $this->setPeriodStatus(2026, 'closed');
        [$first] = $this->post([['518', -4000, ['A']]], '2027-03-01', ['purchase_invoice', $this->invoice($invoice)]);
        $open = $this->outcome($source);
        self::assertSame([1000000, false, false, null, [['code' => 'later_correction', 'class' => 'upozorneni', 'open' => true, 'count' => 1, 'cents' => -400000]]],
            [$open['claimed_cents'], $open['final'], $open['blocked'], $open['pay_cents'], $open['reasons']]);
        $this->expectError(fn() => $this->settle($source, $this->group($source), 10000.01), 'funding_work_capacity_exceeded', ['capacity_cents' => 1000000]);
        $this->expectError(fn() => $this->settle($source, ['later_cents' => -1] + $this->group($source), 6000), 'funding_work_version_conflict');
        $this->settle($source, $this->group($source), 6000);
        self::assertSame([6000, 6000], $this->sums($source));
        self::assertSame([true, 1000000], [$this->outcome($source)['final'], $this->outcome($source)['closing']['claimed_cents']]);

        [$second] = $this->post([['518', -1000, ['A']]], '2027-04-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([false, 600000], [$this->outcome($source)['final'], $this->outcome($source)['claimed_cents']]);
        $this->settle($source, $this->group($source), 5000);
        self::assertTrue($this->outcome($source)['final']);
        foreach ([$first, $second] as $note) $this->reverse($note, '2027-05-01');
        self::assertSame([false, 0], [$this->outcome($source)['final'], $this->group($source)['later_cents']]);
        $this->expectError(fn() => $this->exception($source, $line, 100), 'funding_work_period_closed');
        $this->remove($this->group($source)['settlement']);
        self::assertSame([10000, 10000], $this->sums($source));
        self::assertTrue($this->outcome($source)['final']);
        self::assertSame(['settlement_removed', 'settlement_updated', 'settlement_created', 'source_created'], array_column($this->detail($source)['history'], 'action'));
    }

    /** R27: vypořádání a ruční částka se drží zvlášť, platí nižší a zrušení vypořádání vrátí ruční částku. */
    public function testSettlementIsKeptApartFromManualAmount(): void
    {
        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 10000, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $source = $this->grant();
        $this->exception($source, $line, 7000);
        $this->post([['518', -4000, ['A']]], '2027-03-01', ['purchase_invoice', $this->invoice($invoice)]);
        $this->expectError(fn() => $this->settle($source, $this->group($source), 7000.01), 'funding_work_capacity_exceeded');
        $this->settle($source, $this->group($source), 5000);
        self::assertSame(500000, $this->outcome($source)['claimed_cents']);
        $this->setPeriodStatus(2026, 'closed');
        $this->expectError(fn() => $this->remove($this->group($source)['exception']), 'funding_work_period_closed');
        $this->remove($this->group($source)['settlement']);
        self::assertSame(700000, $this->outcome($source)['claimed_cents']);
        self::assertSame(700000, $this->group($source)['exception']['amount_cents']);
    }

    /** A34 a A35 (R34, R35): vypořádání sníží hrazeno i náklady akce, hodnota pro J6 zůstane. */
    public function testSettlementLowersActionCostsButNotTheClosingState(): void
    {
        $invoice = $this->invoice();
        $this->post([['518', 10000, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $source = $this->grant(['A'], [], ['max_share_percent' => '60']);
        $state = fn(): array => array_intersect_key($this->outcome($source), array_flip(['claimed_cents', 'action_cents', 'eligible_cents']));
        $closing = fn(): array => array_intersect_key($this->outcome($source)['closing'], array_flip(['claimed_cents', 'action_cents', 'eligible_cents']));
        $before = ['claimed_cents' => 1000000, 'action_cents' => 1000000, 'eligible_cents' => 600000];
        $this->post([['518', -4000, ['A']]], '2027-03-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertSame([$before, $before], [$state(), $closing()]);
        $this->settle($source, $this->group($source), 6000);
        self::assertSame([['claimed_cents' => 600000, 'action_cents' => 600000, 'eligible_cents' => 360000], $before], [$state(), $closing()]);
        $this->remove($this->group($source)['settlement']);
        self::assertSame([$before, $before], [$state(), $closing()]);

        $half = $this->invoice();
        $this->post([['501', 10000, ['A' => 0.5, 'B' => 0.5]]], '2026-06-01', ['purchase_invoice', $half]);
        $other = $this->grant(['B'], [], ['account_prefixes' => ['518']]);
        self::assertSame([5000, 0], $this->sums($other));
        $this->post([['501', -4000, ['A' => 0.5, 'B' => 0.5]]], '2027-03-01', ['purchase_invoice', $this->invoice($half)]);
        $this->settle($other, $this->group($other, '501'), 0);
        self::assertSame([3000, 0], $this->sums($other));
        self::assertSame(500000, $this->outcome($other)['closing']['action_cents']);
        $this->remove($this->group($other, '501')['settlement']);
        self::assertSame([5000, 0], $this->sums($other));
    }

    /** A14 (R22): dva zdroje se na řádky vejdou celé; s vazbou jiného zdroje se přečerpání ukáže. */
    public function testClaimsAreDistributedToLinesAcrossSources(): void
    {
        [, [$first, $second]] = $this->post([['518', 60, ['A' => 0.5, 'B' => 0.5]], ['518', 40, ['A' => 0.5, 'B' => 0.5]]]);
        [$a, $b] = [$this->grant(['A']), $this->grant(['B'])];
        $assigned = fn(int $source): array => array_column($this->group($source)['lines'], 'assigned_cents', 'line_id');
        self::assertSame([[$first => 3000, $second => 2000], [$first => 3000, $second => 2000]], [$assigned($a), $assigned($b)]);
        self::assertSame([], $this->reasons($a));
        $plain = $this->plain();
        $this->expectError(fn() => $this->allocate($plain, $second, 30), 'funding_work_capacity_exceeded', ['capacity_cents' => 0]);
        $this->pdo->prepare("INSERT INTO nonprofit_funding_work_allocations (supplier_id, source_id, line_id, linked_line_id, entry_id, entry_source_type, account_id, line_amount_cents, entry_date, credit_notes_seen, amount_cents, created_by)
            SELECT l.supplier_id, ?, l.id, l.id, l.entry_id, 'manual', l.account_id, 4000, '2026-06-01', 0, 3000, ? FROM journal_entry_lines l WHERE l.id = ?")->execute([$plain, $this->actor, $second]);
        self::assertSame([['overclaimed'], ['overclaimed']], [$this->reasons($a), $this->reasons($b)]);
        self::assertSame([5000, 5000], [$this->outcome($a)['claimed_cents'], $this->outcome($b)['claimed_cents']]);
        self::assertSame(7000, array_sum($assigned($a)) + array_sum($assigned($b)));
        self::assertSame(0, $this->detail($plain)['totals']['review_count'], 'Zdroj s vazbami se nemění.');
    }

    /** R22: pořadí zdrojů nesmí vytvořit přečerpání, které není; přesun jiného zdroje uvolní řádek. */
    public function testDistributionFindsRoomWheneverItExists(): void
    {
        $result = FundingClaimMath::distribute([1 => 100, 2 => 100], [1 => [10 => 0, 11 => 0], 2 => [10 => 0]], [10 => 100, 11 => 100], [10 => 'g', 11 => 'h'], ['g' => 100, 'h' => 100]);
        self::assertSame([[1 => [11 => 100], 2 => [10 => 100]], [1 => 0, 2 => 0]], [$result['assigned'], $result['unplaced']]);
        // Strop skupiny oprav: řádky 10 a 11 dohromady nesou jen 60.
        $result = FundingClaimMath::distribute([1 => 80, 2 => 60], [1 => [10 => 0, 11 => 0, 12 => 0], 2 => [10 => 0, 11 => 0]], [10 => 50, 11 => 50, 12 => 80], [10 => 'g', 11 => 'g', 12 => 'h'], ['g' => 60, 'h' => 80]);
        self::assertSame([1 => 0, 2 => 0], $result['unplaced']);
        self::assertSame(60, array_sum($result['assigned'][2]));
        $result = FundingClaimMath::distribute([1 => 80, 2 => 60], [1 => [10 => 0], 2 => [10 => 0]], [10 => 100], [10 => 'g'], ['g' => 100]);
        self::assertSame(40, array_sum($result['unplaced']));
    }

    /** A33 (R31): dvě poloviny faktury po dobropisu bez dimenze přesahují čistou částku, ať je druhý zdroj z dimenzí, nebo s vazbou. */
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
        self::assertSame([5000, ['overclaimed'], true], [$this->outcome($a)['claimed_cents'], $this->reasons($a), $this->outcome($a)['blocked']]);
        self::assertSame(2000, $this->outcome($a)['reasons'][0]['cents']);
        if ($dimensions) self::assertSame([5000, ['overclaimed']], [$this->outcome($b)['claimed_cents'], $this->reasons($b)]);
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

    /** A15 (R19): společná alokace dá částku na cílové řádky; přesun z jiného období dá nulu s důvodem. */
    public function testJointAllocationMovesClaimToItsTargets(): void
    {
        $source = $this->grant();
        [, [$same]] = $this->post([['518', 1000, ['A']]], '2026-05-01', ['purchase_invoice', $this->invoice()]);
        $this->share([$same], '2026-06-30');
        $group = $this->group($source);
        self::assertSame([1000, 1000], $this->sums($source));
        self::assertSame([], $this->reasons($source));
        self::assertEqualsCanonicalizing([0, 0, 40000, 60000], array_column($group['lines'], 'assigned_cents'));
        foreach ($group['lines'] as $line) if ($line['assigned_cents'] > 0) self::assertSame('allocation', $line['role']);

        // Náklad roku 2026 přesunutý alokací v roce 2027 patří jen roku 2026.
        [, [$moved]] = $this->post([['501', 300, ['A']]], '2026-05-01', ['purchase_invoice', $this->invoice()]);
        $next = $this->work->create($this->supplier, $this->periods[2027], $this->input(['conditions' => $this->conditions(['A']), 'valid_from' => '2027-01-01', 'valid_to' => '2027-12-31']), $this->actor)['source']['id'];
        $this->share([$moved], '2027-02-01');
        $detail = $this->work->detail($this->supplier, $this->periods[2027], $next);
        self::assertSame(0, $detail['totals']['dimension']['claimed_cents']);
        self::assertSame([['moved_from_other_period', 'upozorneni', false]], array_map(static fn(array $r): array => [$r['code'], $r['class'], $r['open']], $detail['totals']['dimension']['reasons']));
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

    /** Vadné vazby oprav vyřadí jen svůj doklad a řeknou to u všech dotčených zdrojů. */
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
    }
}
