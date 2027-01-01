<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

/**
 * Vejdou se nároky zdrojů a vazby na řádky jednoho účtu dokladu do dílů, na které dosáhnou (#403)? Úloha o největším toku bez databáze:
 * zdroje a vazby žádají, díly řádků mají kapacitu. Co se nevejde, ohraničí nejmenší řez: zdroje, které se o díly přetahují, a o kolik.
 * Tentýž tok dá i volný zbytek řádku. Vše v haléřích.
 *
 * Díl = část řádku, na kterou dosáhne táž skupina zdrojů; klíčem jsou čísla zdrojů oddělená čárkou, '' nečerpá nikdo. Záporný díl
 * (dobropis, přesun) ubere nejdřív dílu týchž zdrojů, potom dílům, které s ním mají zdrojů společných nejvíc. Neumí-li se vyrušit s dílem
 * týchž zdrojů, tok je jen přiblížení, proto se překryv dvojic ověří i z prostého součtu dílů.
 */
final class FundingClaimFlow
{
    /** @var array<string,int> díl => kolik v něm zbývá */
    private array $room = [];
    /** @var array<int|string,array<string,int>> zdroj nebo vazba => díl => strop */
    private array $edges = [];
    /** @var array<string,array<int|string,int>> díl => zdroj nebo vazba => kolik z něj bere */
    private array $used = [];
    /** @var array<int|string,int> zdroj nebo vazba => kolik se nevešlo */
    private array $short = [];
    /** @var array<int,array<int,int>> zdroj => zdroj => o kolik spolu nárokují víc, než na kolik dosáhnou; jen u nevyrušeného záporného dílu */
    private array $pairs = [];
    /** @var array<int,int> zdroj => o kolik nárokuje víc, než na kolik sám dosáhne (ruční částka na cizím dílu účtu) */
    private array $beyond = [];

    /**
     * @param array<int,int> $claims zdroj => kladný nárok
     * @param array<int,array{parts:array<string,int>,cents:int,link:int}> $lines řádek => díly, částka, navázáno
     * @param array<int,int> $divided zdroj => kolik jeho dílů vzniklo zaokrouhlením
     */
    private function __construct(private readonly array $claims, private readonly array $lines, private readonly array $divided)
    {
        $minus = $sums = [];
        foreach ($lines as $line) foreach ($line['parts'] as $part => $cents) {
            $this->room[$part] ??= 0;
            $sums[$part] = ($sums[$part] ?? 0) + $cents;
            if ($cents > 0) $this->room[$part] += $cents;
            elseif ((string) $part !== '') $minus[$part] = ($minus[$part] ?? 0) - $cents;
        }
        $groups = array_map(static fn(string $part): array => $part === '' ? [] : array_flip(explode(',', $part)), array_combine(array_keys($this->room), array_map(strval(...), array_keys($this->room))));
        if (array_any($sums, static fn(int $cents, int|string $part): bool => $cents < 0 && (string) $part !== '')) $this->pairs($sums, $groups);
        foreach ($minus as $part => $cents) {
            $common = array_filter(array_map(static fn(array $ids): int => count(array_intersect_key($ids, $groups[$part])), $groups));
            uksort($common, static fn(int|string $a, int|string $b): int => [$b === $part, $common[$b], count($groups[$a]), (string) $a] <=> [$a === $part, $common[$a], count($groups[$b]), (string) $b]);
            foreach ($common as $from => $_) {
                $taken = min($cents, $this->room[$from]);
                $this->room[$from] -= $taken;
                $cents -= $taken;
            }
        }
        foreach ($groups as $part => $ids) if ($this->room[$part] > 0) foreach ($ids as $id => $_) $this->edges[$id][$part] = PHP_INT_MAX;
        foreach ($claims as $id => $cents) {
            $own = array_sum(array_intersect_key($this->room, $this->edges[$id] ?? []));
            $this->beyond[$id] = max(0, $cents - $own);
            $this->short[$id] = min($cents, $own);
        }
        foreach ($lines as $line => $row) if ($row['link'] > 0) {
            $this->edges["line $line"] = $row['parts'];
            $this->short["line $line"] = $row['link'];
        }
        $this->settle();
    }

    /** Kolik haléřů může dát samotné zaokrouhlení: nejvýš půl za každý sčítaný díl rozděleného řádku. Mění jen hlášení, ne částky. */
    public static function tolerance(int $divided): int
    {
        return intdiv($divided, 2);
    }

    /**
     * @param array<int,int> $claims @param array<int,array{parts:array<string,int>,cents:int,link:int}> $lines @param array<int,int> $divided viz konstruktor
     * @param bool $whole i volný zbytek řádků
     * @return array{over:array<int,int>,disputed:int,named:int,tolerance:int,groups:list<array{sources:array<int,true>,lines:list<int>}>,free:array<int,int>} `over` zdroj => společný přesah, nejvýš jeho nárok,
     *     `disputed` o kolik se přetahují samotné zdroje, `named` přesah jmenovaných zdrojů bez vazeb (co přidá vazba, patří celému účtu),
     *     `tolerance` zaokrouhlení jen těch zdrojů, kterým se nárok nevešel, a těch, se kterými se o díly přetahují,
     *     `groups` kdo se přetahuje: zdroje a řádky s vazbou,
     *     `free` řádek => kolik na něj jde ještě navázat (záporné = o kolik je přečerpaný)
     */
    public static function solve(array $claims, array $lines, array $divided, bool $whole): array
    {
        $flow = new self($claims, $lines, $divided);
        $over = [];
        $groups = $flow->conflicts();
        foreach ($groups as [$ids, $cents]) foreach ($ids as $id => $_) $over[$id] = max($over[$id] ?? 0, min($cents, $claims[$id]));
        ksort($over);
        $near = array_filter($flow->beyond);
        foreach (array_keys(array_filter($flow->short)) as $node) $near += $flow->send($node, 1)[1];
        return ['over' => $over, 'disputed' => array_sum(array_intersect_key($flow->short, $claims)), 'named' => array_sum(array_map(static fn(array $group): int => $group[1] - array_sum(array_diff_key(array_intersect_key($flow->short, $group[2]), $claims)), $groups)), 'tolerance' => $flow->rounding($near),
            'groups' => array_map(static fn(array $group): array => ['sources' => $group[0], 'lines' => array_values(array_map(static fn(string $node): int => (int) substr($node, 5), array_filter(array_keys($group[2]), is_string(...))))], $groups), 'free' => $whole ? $flow->free() : []];
    }

    /** Dvojice zdrojů, které se potkají a podle součtu dílů se do nich nevejdou. @param array<int|string,int> $sums @param array<int|string,array<int,mixed>> $groups */
    private function pairs(array $sums, array $groups): void
    {
        $own = $both = [];
        foreach ($groups as $part => $ids) foreach ($ids = array_keys(array_intersect_key($ids, $this->claims)) as $i => $id) {
            $own[$id] = ($own[$id] ?? 0) + $sums[$part];
            foreach (array_slice($ids, $i + 1) as $other) $both[min($id, $other)][max($id, $other)] = ($both[min($id, $other)][max($id, $other)] ?? 0) + $sums[$part];
        }
        foreach ($both as $id => $others) foreach ($others as $other => $cents) {
            $over = $this->claims[$id] + $this->claims[$other] - $own[$id] - $own[$other] + $cents;
            if ($cents > 0 && $over > 0) $this->pairs[$id][$other] = $over;
        }
    }

    /** Skupiny zdrojů, které se nevejdou do svých dílů, a o kolik. @return list<array{0:array<int,true>,1:int,2:array<int|string,true>}> zdroje, přesah, zdroje i vazby */
    private function conflicts(): array
    {
        $groups = [];
        foreach (array_keys(array_filter($this->short)) as $node) {
            $nodes = $this->send($node, 1)[1];
            foreach ($groups as $i => $group) if (array_intersect_key($group, $nodes) !== []) {
                $nodes += $group;
                unset($groups[$i]);
            }
            $groups[] = $nodes;
        }
        $out = [];
        foreach ($groups as $nodes) $out[] = [$ids = array_intersect_key($nodes, $this->claims), array_sum(array_intersect_key($this->short, $nodes)) + array_sum(array_intersect_key($this->beyond, $ids)), $nodes];
        // Nárok nad vlastní díly se počítá jen spolu se zdrojem, se kterým se potká.
        foreach (array_filter($this->beyond) as $id => $_) foreach ($this->claims as $other => $_) {
            if ($other === $id || array_intersect_key($this->edges[$id] ?? [], $this->edges[$other] ?? []) === [] || array_any($out, static fn(array $group): bool => isset($group[0][$id], $group[0][$other]))) continue;
            $try = clone $this;
            $try->edges['both'] = $this->edges[$id] + $this->edges[$other];
            [$room, $nodes] = $try->send('both', PHP_INT_MAX);
            $ids = array_intersect_key($nodes, $this->claims) + [$id => true, $other => true];
            $out[] = [$ids, array_sum(array_intersect_key($this->beyond, $ids)) - $room, $ids];
        }
        foreach ($this->pairs as $id => $others) foreach ($others as $other => $cents) {
            if (!array_any($out, static fn(array $group): bool => isset($group[0][$id], $group[0][$other]))) $out[] = [$ids = [$id => true, $other => true], $cents, $ids];
        }
        return array_values(array_filter($out, fn(array $group): bool => $group[1] > $this->rounding($group[0])));
    }

    /** Kolik jde na řádek ještě navázat, aniž by ubylo ostatním. @return array<int,int> */
    private function free(): array
    {
        $out = $same = [];
        foreach ($this->lines as $line => ['parts' => $parts, 'cents' => $cents, 'link' => $link]) {
            if ($cents <= 0) continue;
            $part = $link === 0 && count($parts) === 1 ? array_key_first($parts) : null;
            if ($part === null || !isset($same[$part])) {
                $try = clone $this;
                $node = "line $line";
                if ($link > 0) $try->release($node);
                $try->edges[$node] = $part === null ? $parts : [$part => PHP_INT_MAX];
                [$sent, $nodes] = $try->send($node, $part === null ? $cents : PHP_INT_MAX);
                if ($part !== null) $same[$part] = $sent;
            }
            $room = min($cents, $part === null ? $sent : $same[$part]) - $link;
            $out[$line] = $room < 0 && -$room <= $this->rounding($nodes) ? 0 : $room;
        }
        return $out;
    }

    /** Uvolní díly vazby a doplní z nich ostatní. */
    private function release(string $node): void
    {
        foreach ($this->used as $part => $nodes) if (isset($nodes[$node])) {
            $this->room[$part] += $nodes[$node];
            unset($this->used[$part][$node]);
        }
        unset($this->short[$node]);
        $this->settle();
    }

    /** Rozdělí díly mezi ty, komu něco chybí; zdroje mají přednost před vazbami. */
    private function settle(): void
    {
        foreach (array_filter($this->short) as $node => $cents) $this->short[$node] -= $this->send($node, $cents)[0];
    }

    /**
     * Pošle do dílů nejvýš danou částku, a je-li to potřeba, přesune ostatní na jejich jiné díly.
     *
     * @return array{0:int,1:array<int|string,mixed>} kolik se vešlo a všichni, kdo se o plné díly přetahují
     */
    private function send(int|string $node, int $cents): array
    {
        for ($sent = 0; $sent < $cents; $sent += $step) {
            $via = [];
            $seen = [$node => null];
            $end = null;
            for ($queue = [$node], $i = 0; $end === null && $i < count($queue); ++$i) {
                foreach ($this->edges[$queue[$i]] ?? [] as $part => $limit) {
                    if (isset($via[$part]) || $limit <= ($this->used[$part][$queue[$i]] ?? 0)) continue;
                    $via[$part] = $queue[$i];
                    if ($this->room[$part] > 0) {
                        $end = $part;
                        break;
                    }
                    foreach ($this->used[$part] ?? [] as $other => $_) if (!array_key_exists($other, $seen)) {
                        $seen[$other] = $part;
                        $queue[] = $other;
                    }
                }
            }
            if ($end === null) return [$sent, array_fill_keys(array_keys($seen), true)];
            $step = min($cents - $sent, $this->room[$end]);
            for ($part = $end; $part !== null; $part = $seen[$from]) {
                $from = $via[$part];
                $step = min($step, $this->edges[$from][$part] - ($this->used[$part][$from] ?? 0), $seen[$from] === null ? PHP_INT_MAX : $this->used[$seen[$from]][$from]);
            }
            $this->room[$end] -= $step;
            for ($part = $end; $part !== null; $part = $seen[$from]) {
                $from = $via[$part];
                $this->used[$part][$from] = ($this->used[$part][$from] ?? 0) + $step;
                if ($seen[$from] !== null && ($this->used[$seen[$from]][$from] -= $step) === 0) unset($this->used[$seen[$from]][$from]);
            }
        }
        return [$sent, [$node => true]];
    }

    /** @param array<int|string,mixed> $nodes */
    private function rounding(array $nodes): int
    {
        return self::tolerance(array_sum(array_intersect_key($this->divided, $nodes)));
    }
}
