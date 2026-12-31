<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

/**
 * Komu patří náklad dokladu, který nese i záporné řádky (#403). Jediné místo s tímto pravidlem, bez databáze, vše v haléřích.
 *
 * 1. Doklad se rozdělí na díly podle hodnot dimenzí. Pro zdroj je díl jeho, prokazatelně mimo (hodnota mimo větev podmínky), nebo
 *    společný (rozhodná hodnota chybí). U dokladu, který není přijatá faktura ani účtenka, je mimo i původní řádek na účtu, který
 *    zdroj nehradí: takový doklad náklad jen přesouvá, kdežto záporný řádek faktury je sleva z celé její ceny.
 * 2. Záporná částka se odečte nejdřív ve svém dílu, mezi účty v pořadí jejich čísel. Platí pro přeúčtování, dobropis i storno.
 * 3. Co se do dílu nevešlo: přeúčtování (původní řádek) zůstane jeho záporným nárokem a na ostatní díly nepřechází. Zbytek dobropisu
 *    a storna přejde na ostatní díly, nejdřív na ty se shodnými hodnotami nebo ze stejné větve podmínek, a doklad tak nejde pod nulu. Oprava bez některé hodnoty
 *    nejde přičíst žádnému dílu, snižuje proto strop dokladu; hodnoty, které vyplněné má, ho zúží na díly, které jim neodporují.
 * 4. Přečerpání se hlídá dvakrát: součet nároků proti čisté částce ({@see self::view()} pro víc zdrojů najednou) a díl kladného řádku
 *    nárokovaný dvakrát (`positive` téhož pohledu), protože u přeúčtování se dvojí nárok v čisté částce ztratí.
 *
 * Rozdělení nezávisí na tom, který zdroj se počítá, součet nároků nepřekrývajících se zdrojů proto dá čistou částku dokladu.
 *
 * Výběr zdroje = `criteria`: typ => povolené hodnoty (klíče pole), `accounts`: účet => zdroj ho hradí.
 *
 * @phpstan-type Selector array{criteria:array<int,array<int,mixed>>,accounts:array<int,bool>}
 */
final class FundingDocumentParts
{
    /** @var array<string,array{values:array<int,int>,accounts:array<int,int>,booked:array<int,int>}> díl => vyplněné hodnoty, částky účtů a totéž, jak je zaúčtované */
    private array $parts = [];

    /**
     * @param list<array{account:int,cents:int,correction:bool,values:array<int,array<int,int>>}> $lines `values` = typ => hodnota => haléře bez znaménka
     * @param array<int,list<array<int,mixed>>> $branches rozhodné typy dimenzí => větve, podle kterých některý zdroj vybírá @param array<int,int> $common účet => částka bez dílu (strop z dřívějších oprav)
     * @param array<int,int> $zero účty dokladu v pevném pořadí, samé nuly
     */
    public function __construct(array $lines, private readonly array $branches, private readonly bool $invoice, private readonly array $common, private readonly array $zero)
    {
        $types = array_keys($branches);
        $original = [];
        foreach ($lines as $line) foreach (self::cells($line['cents'], $line['values'], $types) as $key => [$values, $cents]) {
            $this->parts[$key] ??= ['values' => $values, 'accounts' => []];
            $this->parts[$key]['accounts'][$line['account']] = ($this->parts[$key]['accounts'][$line['account']] ?? 0) + $cents;
            $original[$key] = ($original[$key] ?? 0) + ($line['correction'] ? 0 : $cents);
        }
        ksort($this->parts, SORT_STRING);
        foreach ($this->parts as &$part) $part['booked'] = $part['accounts'];
        unset($part);
        foreach ($this->parts as $key => $part) {
            $rest = -array_sum($part['accounts']) - max(0, -$original[$key]);
            if ($rest > 0) $this->spill($key, $rest, count($part['values']) < count($types));
        }
        // Mimo fakturu se účty dílu nesčítají, záporný řádek tam patří zdroji svého účtu (bod 1).
        if ($invoice) foreach ($this->parts as &$part) {
            $part['accounts'] = FundingClaimMath::transfer(array_replace(array_intersect_key($zero, $part['accounts']), $part['accounts']), true);
        }
        unset($part);
    }

    /** Zbytek opravy, který se do dílu nevešel, na ostatní díly (bod 3). */
    private function spill(string $from, int $rest, bool $partial): void
    {
        $tiers = [];
        $own = $this->parts[$from]['values'];
        foreach ($this->parts as $key => $part) {
            $total = array_sum($part['accounts']);
            if ($key === $from || $total <= 0) continue;
            $same = count(array_intersect_assoc($own, $part['values']));
            $near = 0;
            foreach (array_intersect_key($own, $part['values']) as $type => $value) $near += $value === $part['values'][$type] ? 1 + count($this->branches[$type])
                : count(array_filter($this->branches[$type], static fn(array $branch): bool => isset($branch[$value], $branch[$part['values'][$type]])));
            // Díl, od kterého se oprava bez některé hodnoty prokazatelně neliší, ji unese jako společný strop.
            if ($partial && $same === count(array_intersect_key($own, $part['values']))) $rest -= $total;
            else $tiers[$near][$key] = $total;
        }
        krsort($tiers);
        foreach ($tiers as $totals) {
            if ($rest <= 0) return;
            $taken = min($rest, array_sum($totals));
            foreach (self::share($taken, $totals) as $key => $cents) {
                foreach ([[$key, -$cents], [$from, $cents]] as [$part, $change]) $this->parts[$part]['accounts'] = $this->shift($this->parts[$part]['accounts'], $change);
            }
            $rest -= $taken;
        }
        // Oprava vyšší než celý doklad: přebytek žádný jiný doklad nesníží.
        if ($rest > 0) $this->parts[$from]['accounts'] = $this->shift($this->parts[$from]['accounts'], $rest);
    }

    /** Změní částku dílu: snížení ubere kladné účty, zvýšení záporné, v pořadí účtů. @param array<int,int> $accounts @return array<int,int> */
    private function shift(array $accounts, int $change): array
    {
        $accounts = array_replace(array_intersect_key($this->zero, $accounts), $accounts);
        $sign = $change <=> 0;
        $left = abs($change);
        foreach ($accounts as $account => $cents) {
            $taken = min($left, max(0, -$sign * $cents));
            $accounts[$account] += $sign * $taken;
            $left -= $taken;
        }
        return $accounts;
    }

    /**
     * Pohled zdroje, nebo víc zdrojů dohromady (díl je jejich, patří-li aspoň jednomu).
     *
     * @param list<array{criteria:array<int,array<int,mixed>>,accounts:array<int,bool>}> $selectors
     * @param array<int,true> $excluded účty, jejichž kladnou částku zdroj podle ruční částky nula nehradí; co mu na dokladu ubývá, mu zůstane
     * @param ?int $before kolik části mimo zdroj doklad nesl ke konci období; co se tam vrátí později, zdroji strop nezvedne
     * @return array{claim:array<int,int>,net:array<int,int>,transferred:array<int,int>,positive:array<int,int>,missing:int,borne:int,outside:int} po účtech: nárok, strop dokladu,
     *     přesun mezi účty a díly, kladné díly zdroje; `missing` = oprava bez hodnoty, `borne` = kolik z ní zdroj nese
     */
    public function view(array $selectors, array $excluded = [], ?int $before = null): array
    {
        $own = $outside = $positive = $booked = $this->zero;
        $common = $this->common + $this->zero;
        $places = [];
        foreach ($this->parts as $key => $part) foreach ($part['accounts'] as $account => $cents) {
            $place = $this->place($part['values'], $account, $selectors);
            if ($place > 0 && $cents > 0) {
                if (self::funded($account, $selectors)) $positive[$account] += $cents;
                if (isset($excluded[$account])) $place = -1;
            }
            if ($place > 0) $booked[$account] += $part['booked'][$account] ?? 0;
            if ($place > 0) $own[$account] += $cents;
            elseif ($place === 0) $common[$account] += $cents;
            else $outside[$account] += $cents;
            $places[$place][$key][$account] = $cents;
        }
        $claim = FundingClaimMath::transfer($own, true);
        $negative = array_sum($claim) < 0;
        // Část mimo zdroj jeho strop nesníží pod nulu a zápornému nároku ho nezakryje.
        $rest = $negative ? $this->zero : FundingClaimMath::transfer($outside, false);
        if ($before !== null) $rest = FundingClaimMath::cap($rest, $before);
        $sums = $this->zero;
        foreach ($sums as $account => $_) $sums[$account] = $claim[$account] + $common[$account] + $rest[$account];
        $net = FundingClaimMath::transfer($sums, true);
        $transferred = $limited = $this->zero;
        foreach ($claim as $account => $cents) {
            $limited[$account] = $negative ? max($cents, min(0, $net[$account])) : min($cents, max(0, $net[$account]));
            $transferred[$account] = $net[$account] - $sums[$account] + $cents - $booked[$account];
        }
        // Oprava s vyplněnou hodnotou nemůže patřit dílům s jinou; co jiné díly neunesou, nese zdroj.
        if (!$negative && isset($places[0])) $limited = $this->bear($limited, array_sum($claim), $places, array_sum($rest));
        $borne = $negative ? 0 : array_sum($claim) - array_sum($limited);
        foreach ($limited as $account => $_) if (!self::funded($account, $selectors)) $limited[$account] = 0;
        return ['claim' => $limited, 'net' => $net, 'transferred' => $transferred, 'positive' => $positive, 'missing' => max(0, -array_sum($common)), 'borne' => $borne, 'outside' => array_sum($rest)];
    }

    /** @param array<int,int> $claim nárok po stropu dokladu @param int $total nárok před ním @param array<int,array<string,array<int,int>>> $places místo => díl => účet => částka @param int $outside co nese část mimo zdroj @return array<int,int> */
    private function bear(array $claim, int $total, array $places, int $outside): array
    {
        $room = [];
        foreach ([0, -1] as $place) foreach ($places[$place] ?? [] as $key => $accounts) if (($sum = array_sum($accounts)) > 0) $room[$place][$key] = $sum;
        $own = $this->zero;
        foreach ($places[0] as $key => $accounts) {
            $left = -array_sum($accounts);
            if ($left <= 0) continue;
            $values = $this->parts[$key]['values'];
            foreach ($room as $place => $parts) foreach ($parts as $other => $size) {
                $known = $this->parts[$other]['values'];
                if (count(array_intersect_assoc($values, $known)) !== count(array_intersect_key($values, $known))) continue;
                $taken = max(0, min($left, $size, $place < 0 ? $outside : PHP_INT_MAX));
                $room[$place][$other] -= $taken;
                $left -= $taken;
                if ($place < 0) $outside -= $taken;
            }
            if ($left > 0) $own = self::merge($own, self::share($left, array_filter(array_map(static fn(int $cents): int => max(0, -$cents), $accounts))));
        }
        // Strop dokladu mohl část už odečíst; zbytek ubere nejdřív účet opravy, pak ostatní v pořadí účtů.
        $left = array_sum($claim) - max(0, $total - array_sum($own));
        foreach ([$own, $claim] as $limits) foreach ($limits as $account => $limit) {
            $taken = max(0, min($left, $limit, $claim[$account]));
            $claim[$account] -= $taken;
            $left -= $taken;
        }
        return $claim;
    }

    /** @param array<int,int> $a @param array<int,int> $b @return array<int,int> */
    private static function merge(array $a, array $b): array
    {
        foreach ($b as $account => $cents) $a[$account] += $cents;
        return $a;
    }

    /** @param list<array{criteria:array<int,array<int,mixed>>,accounts:array<int,bool>}> $selectors */
    private static function funded(int $account, array $selectors): bool
    {
        return array_any($selectors, static fn(array $selector): bool => $selector['accounts'][$account]);
    }

    /** @param array<int,int> $values @param list<array{criteria:array<int,array<int,mixed>>,accounts:array<int,bool>}> $selectors @return int 1 díl zdroje, 0 společný, -1 mimo */
    private function place(array $values, int $account, array $selectors): int
    {
        $place = -1;
        foreach ($selectors as $selector) if ($this->invoice || $selector['accounts'][$account]) $place = max($place, self::matches($values, $selector['criteria']));
        return $place;
    }

    /** @param array<int,int> $values @param array<int,array<int,mixed>> $criteria */
    private static function matches(array $values, array $criteria): int
    {
        $place = 1;
        foreach ($criteria as $type => $allowed) {
            if (!isset($values[$type])) $place = 0;
            elseif (!isset($allowed[$values[$type]])) return -1;
        }
        return $place;
    }

    /**
     * Rozdělí řádek mezi kombinace hodnot rozhodných typů; součet dá řádek na haléř.
     *
     * @param array<int,array<int,int>> $values @param list<int> $types @return array<string,array{0:array<int,int>,1:int}>
     */
    private static function cells(int $cents, array $values, array $types): array
    {
        $cells = ['' => [[], abs($cents)]];
        foreach ($types as $type) {
            $next = [];
            $parts = $values[$type] ?? [];
            ksort($parts);
            foreach ($cells as $key => [$cell, $size]) {
                if ($parts === []) $next[$key . '-|'] = [$cell, $size];
                else foreach (self::share($size, $parts) as $value => $part) if ($part !== 0) $next[$key . $value . '|'] = [$cell + [$type => $value], $part];
            }
            $cells = $next;
        }
        return array_map(static fn(array $cell): array => [$cell[0], $cell[1] * ($cents <=> 0)], $cells);
    }

    /**
     * Rozdělí částku v poměru vah na celé haléře, zbytek dostanou největší zlomky.
     *
     * @template K of array-key
     * @param array<K,int> $weights @return array<K,int>
     */
    private static function share(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        if ($total === $amount) return $weights;
        $out = $rest = [];
        foreach ($weights as $key => $weight) {
            $product = bcmul((string) $amount, (string) $weight, 0);
            $out[$key] = (int) bcdiv($product, (string) $total, 0);
            $rest[$key] = (int) bcmod($product, (string) $total, 0);
        }
        arsort($rest, SORT_NUMERIC);
        foreach (array_slice(array_keys($rest), 0, $amount - array_sum($out)) as $key) ++$out[$key];
        return $out;
    }
}
