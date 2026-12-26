<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6FundingPeriodPlan as Plan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Rozřazení fondů a vazeb uložených k období: tabulky uložení a použití, střety členů a stav po zápisu. */
final class J6FundingPeriodPlanTest extends TestCase
{
    private const string A = 'revenue|line:1';
    private const string B = 'revenue|line:2';
    private const string C = 'revenue|line:3';

    #[DataProvider('applyTable')]
    public function testApplyTable(?array $mine, ?array $saved, bool $replace, string $class): void
    {
        self::assertSame($class, Plan::apply($mine === null ? [] : [self::A => $mine], $saved === null ? [] : [self::A => $saved], $replace)[self::A]['class']);
    }

    public static function applyTable(): iterable
    {
        yield 'nic × platný' => [null, self::saved(1, 'x'), false, 'write'];
        yield 'nic × nesedí' => [null, self::saved(1, 'x', fits: false), true, 'confirm'];
        yield 'nic × zrušený' => [null, self::saved(1, 'x', state: 'cancelled'), false, 'cancelled'];
        yield 'převzatý × týž' => [self::mine('x', 1), self::saved(1, 'x'), false, 'same'];
        yield 'převzatý × týž, nesedí' => [self::mine('x', 1), self::saved(1, 'x', fits: false), false, 'confirm_removed'];
        yield 'převzatý × novější' => [self::mine('x', 1), self::saved(2, 'y'), false, 'update'];
        yield 'převzatý × novější, nesedí' => [self::mine('x', 1), self::saved(2, 'y', fits: false), true, 'confirm_removed'];
        yield 'převzatý × zrušený' => [self::mine('x', 1), self::saved(2, 'x', state: 'cancelled'), false, 'removed'];
        yield 'ruční shodný' => [self::mine('x'), self::saved(1, 'x'), false, 'link'];
        yield 'ruční shodný, nesedí' => [self::mine('x'), self::saved(1, 'x', fits: false), true, 'resave'];
        yield 'ruční jiný' => [self::mine('m'), self::saved(1, 'x'), false, 'manual'];
        yield 'ruční jiný, nahradit' => [self::mine('m'), self::saved(1, 'x'), true, 'replace'];
        yield 'ruční jiný, nahradit, nesedí' => [self::mine('m'), self::saved(1, 'x', fits: false), true, 'manual'];
        yield 'ruční × zrušený' => [self::mine('m'), self::saved(1, 'x', state: 'cancelled'), true, 'kept'];
        yield 'ruční × nic' => [self::mine('m'), null, true, 'manual'];
    }

    #[DataProvider('saveTable')]
    public function testSaveTable(?array $mine, ?array $saved, string $class): void
    {
        self::assertSame($class, Plan::save($mine === null ? [] : [self::A => $mine], $saved === null ? [] : [self::A => $saved])[self::A]['class']);
    }

    public static function saveTable(): iterable
    {
        $error = ['code' => 'x', 'field' => null, 'message' => 'Syntetická chyba'];
        yield 'u období nic' => [self::mine('x'), null, 'new'];
        yield 'u období zrušený' => [self::mine('x'), self::saved(1, 'x', state: 'cancelled'), 'new'];
        yield 'převzatý ze zrušené verze' => [self::mine('x', 1), self::saved(2, 'x', state: 'cancelled'), 'stale'];
        yield 'převzatý ze starší verze má přednost před chybou' => [['error' => $error] + self::mine('x', 1), self::saved(2, 'y'), 'stale'];
        yield 'nevyřízený člen i u shodného' => [['error' => $error] + self::mine('x'), self::saved(1, 'x'), 'refused'];
        yield 'shodný převzatý' => [self::mine('x', 1), self::saved(1, 'x'), 'same'];
        yield 'shodný ruční' => [self::mine('x'), self::saved(1, 'x'), 'link'];
        yield 'jiný obsah' => [self::mine('m'), self::saved(1, 'x'), 'overwrite'];
        yield 'jiné opory' => [['fact_hash' => 'g'] + self::mine('x', 1), self::saved(1, 'x'), 'overwrite'];
        yield 'v konceptu nic' => [null, self::saved(1, 'x'), 'absent'];
    }

    /** Prohození člena mezi dvěma ručními fondy: po celé akci střet není, ať jdou klíče v kterémkoli pořadí. */
    public function testReplacingSwapsAMemberInAnyOrder(): void
    {
        foreach ([[self::A, self::B], [self::B, self::A]] as [$first, $second]) {
            $plan = Plan::apply([$first => self::mine('m1', members: ['p', 'x']), $second => self::mine('m2', members: ['q'])],
                [$first => self::saved(1, 's1', members: ['p']), $second => self::saved(2, 's2', members: ['q', 'x'])], true);
            self::assertSame(['replace', 'replace'], array_column($plan, 'class'));
        }
    }

    /** Fond, který se měl nahradit, sám skončí střetem a zůstane; jeho člena proto nesmí dostat další. */
    public function testConflictSpreadsThroughAPoolThatStays(): void
    {
        $plan = Plan::apply([self::A => self::mine('m', members: ['p', 'x']), self::C => self::mine('q', members: ['p'])],
            [self::A => self::saved(1, 's1', members: ['p']), self::B => self::saved(2, 's2', members: ['q', 'x'])], true);
        self::assertSame(['class' => 'conflict', 'conflicts' => [self::C]], $plan[self::A]);
        self::assertSame(['class' => 'conflict', 'conflicts' => [self::A]], $plan[self::B]);
    }

    public function testTwoSavedPoolsWithOneMemberAreNotWritten(): void
    {
        $saved = [self::A => self::saved(3, 's1', members: ['p', 'x']), self::B => self::saved(2, 's2', members: ['q', 'x'])];
        self::assertSame(['conflict', 'conflict'], array_column(Plan::apply([], $saved, false), 'class'));
        // Převzatý v poslední verzi zůstane, starší převzatá verze ne.
        self::assertSame(['same', 'conflict'], array_column(Plan::apply([self::A => self::mine('s1', 3, ['p', 'x'])], $saved, false), 'class'));
        self::assertSame(['conflict_removed', 'conflict'], array_column(Plan::apply([self::A => self::mine('s0', 1, ['p'])], $saved, false), 'class'));
        // Nesedí-li opora, platí místo střetu její třída.
        $saved[self::A]['fits'] = false;
        self::assertSame(['confirm', 'conflict'], array_column(Plan::apply([], $saved, false), 'class'));
    }

    /** Týž řádek smí být ve fondu příjmů i nákladů, střet je jen v rámci druhu. */
    public function testKindsDoNotConflict(): void
    {
        $plan = Plan::apply([], ['revenue|line:1' => self::saved(1, 'a', members: ['x']), 'expense|line:1' => self::saved(2, 'b', members: ['x'])], false);
        self::assertSame(['write', 'write'], array_column($plan, 'class'));
    }

    public function testMovingAMemberNeedsTheOtherPoolOverwritten(): void
    {
        $mine = [self::A => self::mine('m1', members: ['p']), self::B => self::mine('m2', members: ['q', 'x'])];
        $saved = [self::A => self::saved(1, 's1', members: ['p', 'x'])];
        self::assertSame([self::A => ['class' => 'overwrite'], self::B => ['class' => 'new_with_overwrite', 'conflicts' => [self::A]]], Plan::save($mine, $saved));
        // Fond, který se uložit nedá, svého člena nepustí.
        $mine[self::A]['error'] = ['code' => 'x'];
        self::assertSame(['refused', 'conflict'], array_column(Plan::save($mine, $saved), 'class'));
        // Fond, který už v konceptu není, u období zůstává.
        unset($mine[self::A]);
        self::assertSame(['absent', 'conflict'], array_column(Plan::save($mine, $saved), 'class'));
    }

    /**
     * Všechny kombinace tří fondů nad třemi členy: po zápisu není člen ve dvou zapsaných fondech, nic se neděje mimo
     * vypsanou třídu a výsledek nezávisí na pořadí klíčů.
     */
    public function testNoCombinationLeavesAMemberInTwoPools(): void
    {
        $sets = [['x'], ['y'], ['x', 'y']];
        $mines = [null];
        $saveds = [null];
        foreach ($sets as $i => $members) {
            array_push($mines, self::mine("h{$i}", null, $members), self::mine("h{$i}", 1, $members));
            array_push($saveds, self::saved(1, "h{$i}", members: $members), self::saved(2, "h{$i}", members: $members));
        }
        $saveds[] = self::saved(2, 'h0', 'cancelled', members: ['x']);
        $saveds[] = self::saved(2, 'h2', fits: false, members: ['x', 'y']);
        $pairs = [];
        foreach ($mines as $m) foreach ($saveds as $s) {
            if ($m !== null && $m['origin'] === 1 && ($s === null || ($s['id'] === 1 && $s['record_hash'] !== $m['record_hash']))) continue;
            $pairs[] = [$m, $s];
        }
        $third = [[null, null], [self::mine('h0', null, ['x']), null], [null, self::saved(1, 'h1', members: ['y'])]];
        $cases = 0;
        foreach ($pairs as $a) foreach ($pairs as $b) foreach ($third as $c) {
            $mine = array_filter([self::A => $a[0], self::B => $b[0], self::C => $c[0]]);
            $saved = array_filter([self::A => $a[1], self::B => $b[1], self::C => $c[1]]);
            foreach ([false, true] as $chosen) {
                $cases++;
                $apply = Plan::apply($mine, $saved, $chosen);
                self::assertSame($apply, Plan::apply(array_reverse($mine), array_reverse($saved), $chosen));
                [$draft, $written] = self::after('apply', $apply, $mine, $saved, true);
                self::assertNoSharedMember($written, $draft);

                $save = Plan::save($mine, $saved);
                self::assertSame($save, Plan::save(array_reverse($mine), array_reverse($saved)));
                [$period, $written] = self::after('save', $save, array_filter($saved, static fn (array $r): bool => $r['state'] === 'active'), $mine, $chosen);
                self::assertNoSharedMember($written, $period);
            }
        }
        self::assertGreaterThan(5000, $cases);
    }

    /** @return array{0:array<string,array>, 1:list<string>} stav cíle po zápisu a zapsané klíče */
    private static function after(string $mode, array $plan, array $target, array $source, bool $chosen): array
    {
        $written = [];
        foreach ($plan as $key => $item) {
            $effect = Plan::EFFECTS[$mode][$item['class']];
            if ($effect === 'choice') $effect = $chosen ? 'write' : null;
            if ($effect === 'delete') unset($target[$key]);
            if ($effect !== 'write') continue;
            $target[$key] = $source[$key];
            $written[] = $key;
        }
        return [$target, $written];
    }

    private static function assertNoSharedMember(array $written, array $state): void
    {
        foreach ($written as $key) foreach ($state as $other => $record) {
            if ($other !== $key) self::assertSame([], array_intersect($state[$key]['members'], $record['members']), "{$key} × {$other}");
        }
    }

    private static function mine(string $hash, ?int $origin = null, array $members = ['p']): array
    {
        return ['record_hash' => $hash, 'origin' => $origin, 'members' => $members, 'fact_hash' => 'f'];
    }

    private static function saved(int $id, string $hash, string $state = 'active', bool $fits = true, array $members = ['p']): array
    {
        return ['id' => $id, 'state' => $state, 'record_hash' => $hash, 'fact_hash' => 'f', 'members' => $members, 'fits' => $fits];
    }
}
