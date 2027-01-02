<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Accounting\Funding\CostCorrections;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingShare;

/** Nákladové řádky plánu převzetí ({@see J6FundingTakeover}): opravy, řádky v podkladech J6 a krytí mimo vazby konceptu. */
final readonly class J6TakeoverCosts
{
    /**
     * @param array<int,array<string,mixed>> $rows řádky podkladů J6
     * @param array<string,mixed> $decided uznatelná částka podle rozhodnutí konceptu (`line:<id>`), chybí = náklad rozhodnutý není
     * @param array<int,int> $released čerpání modulu fondů na řádek
     * @param array<int,int> $outside krytí mimo J6 i s přímým krytím v zápisu
     * @param array<int,int> $modules krytí mimo J6 bez přímého; to má strop dokladu zvlášť
     */
    public function __construct(private CostCorrections $corrections, private array $rows, private array $decided, private array $released, private array $outside, private array $modules,
        /** Složení fondů podle skupiny a činnosti a opravy řádku: faktura o stovkách řádků by je jinak počítala pro každý řádek znovu. */
        private \ArrayObject $pools = new \ArrayObject(), private \ArrayObject $states = new \ArrayObject()) {}

    /** @return array<string,mixed> {@see CostCorrections::of()}, za řádek jen jednou */
    private function state(int $line): array
    {
        return $this->states[$line] ??= $this->corrections->of($line);
    }

    public function group(int $line): ?string
    {
        return $this->state($line)['group'];
    }

    public function amount(int $line): int
    {
        return $this->rows[$line]['amount_cents'] ?? 0;
    }

    /** @return list<int> řádky, kterými náklad vstupuje do podkladů J6 */
    public function assessed(int $line): array
    {
        return $this->corrections->assessed($line);
    }

    /** Kladný náklad v podkladech J6 platný ke konci období, který ještě nepřevzala společná alokace. */
    public function valid(int $line): bool
    {
        if ($this->amount($line) <= 0 || $this->rows[$line]['kind'] !== 'expense' || $this->corrections->moved($line) || $this->assessed($line) !== [$line]) return false;
        $state = $this->state($line);
        return !$state['reversed'] && !$state['restored'];
    }

    /** Částka řádku převzatého společnou alokací přejde na její cíle podle jejich částek. @return array<int,int> */
    public function passed(int $line, int $cents): array
    {
        $targets = $this->assessed($line);
        if ($targets === [$line]) return [$line => $cents];
        $weights = [];
        foreach ($targets as $target) $weights[$target] = max(0, $this->amount($target));
        ksort($weights);
        return FundingShare::split($cents, $weights) ?? [$line => $cents];
    }

    /**
     * Díly zdroje na řádcích podkladů. Mají-li cíle společné alokace vlastní díl zdroje, řádek, který převzaly, se nepočítá podruhé.
     *
     * @param array<int,int> $shares kladné díly zdroje na řádcích deníku @return array<int,int>
     */
    public function own(array $shares): array
    {
        $out = array_filter($shares, $this->valid(...), ARRAY_FILTER_USE_KEY);
        foreach ($shares as $line => $cents) {
            $targets = $this->assessed($line);
            if ($targets === [$line] || array_intersect_key($shares, array_flip($targets)) !== []) continue;
            foreach ($this->passed($line, $cents) as $target => $part) if ($this->valid($target)) $out[$target] = ($out[$target] ?? 0) + $part;
        }
        return $out;
    }

    public function activity(int $line): string
    {
        return (string) ($this->rows[$line]['activity_kind_id'] ?? '');
    }

    /** @param list<int> $lines */
    public function sameActivity(array $lines): bool
    {
        return count(array_unique(array_map($this->activity(...), $lines))) <= 1;
    }

    /** Všechny náklady jsou rozhodnuté jako plně uznatelné a v jedné činnosti. @param list<int> $lines */
    public function uniform(array $lines): bool
    {
        return $this->sameActivity($lines) && !array_any($lines, fn (int $line): bool => ($this->decided['line:' . $line] ?? null) !== $this->amount($line));
    }

    /**
     * Co k uznatelné části čerpání musí doplnit účetní: náklad bez rozhodnutí, nebo přípustný rozsah u částečně uznatelného nákladu.
     *
     * @return ?array{decided:bool,min_cents:?int,max_cents:?int}
     */
    public function deductible(int $line, int $cents): ?array
    {
        $allowed = $this->decided['line:' . $line] ?? null;
        if (!is_int($allowed)) return ['decided' => false, 'min_cents' => null, 'max_cents' => null];
        if ($allowed === 0 || $allowed === $this->amount($line)) return null;
        return ['decided' => true, 'min_cents' => max(0, $cents + $allowed - $this->amount($line)), 'max_cents' => min($cents, $allowed)];
    }

    /** Proč na řádek čerpat nejde, i kdyby se částka vešla. @return ?array<string,mixed> */
    public function unfit(int $line): ?array
    {
        $blocked = $this->state($line)['blocked'];
        if ($blocked !== null) return ['reason' => 'cost_blocked', 'code' => $blocked];
        if (!$this->valid($line)) return ['reason' => 'cost_missing'];
        $activity = $this->rows[$line]['activity_kind_id'] ?? null;
        foreach ($this->state($line)['required'] as $correction) {
            if (!isset($this->rows[$correction])) return ['reason' => 'correction_missing', 'correction_line_id' => $correction];
            if (($this->rows[$correction]['activity_kind_id'] ?? null) !== $activity) return ['reason' => 'correction_activity', 'allocated' => $this->corrections->fullyAllocated($line)];
        }
        return null;
    }

    /**
     * Fond, bez kterého J6 opravený náklad odmítne: opravy a všechny platné kladné řádky dokladu v téže činnosti, první je kotva.
     *
     * @return ?list<int> null = náklad opravu nemá a fond nepotřebuje
     */
    public function pool(int $line): ?array
    {
        $state = $this->state($line);
        if ($state['required'] === [] && $state['original'] === null) return null;
        $activity = $this->rows[$line]['activity_kind_id'] ?? null;
        $key = $state['group'] . '|' . $activity;
        if ($this->valid($line) && isset($this->pools[$key])) return $this->pools[$key];
        $costs = array_values(array_filter($this->corrections->limits($state['group'])[0]['costs'],
            fn (int $id): bool => $this->valid($id) && ($this->rows[$id]['activity_kind_id'] ?? null) === $activity));
        $corrections = $state['required'];
        foreach ($costs as $id) array_push($corrections, ...$this->state($id)['required']);
        $corrections = array_filter($corrections, fn (int $id): bool => ($this->rows[$id]['activity_kind_id'] ?? null) === $activity);
        sort($costs);
        $corrections = array_values(array_unique(array_diff($corrections, $costs)));
        sort($corrections);
        $pool = [...$costs, ...$corrections];
        if ($this->valid($line)) $this->pools[$key] = $pool;
        return $pool;
    }

    /** Kolik zbývá z čisté částky fondu. @param array<int,int> $uses @param list<int> $lines @return ?int null = člen fondu není v podkladech */
    public function poolFree(array $uses, array $lines): ?int
    {
        $free = 0;
        foreach ($lines as $line) {
            if (!isset($this->rows[$line])) return null;
            $free += $this->amount($line) - ($uses[$line] ?? 0) - ($this->released[$line] ?? 0) - ($this->outside[$line] ?? 0);
        }
        return $free;
    }

    /**
     * Řádky, na kterých by součet vazeb a ostatního krytí převýšil částku řádku, fondu oprav nebo celého dokladu.
     *
     * @param array<int,int> $uses řádek => součet vazeb @param list<int> $lines posuzované řádky
     * @return array<int,array{reason:string,cents:int,free_cents:int}>
     */
    public function overcovered(array $uses, array $lines): array
    {
        $use = fn (int $line): int => ($uses[$line] ?? 0) + ($this->released[$line] ?? 0) + ($this->modules[$line] ?? 0);
        $out = [];
        foreach ($lines as $line) {
            $other = ($this->released[$line] ?? 0) + ($this->outside[$line] ?? 0);
            if ($uses[$line] + $other > $this->amount($line)) {
                $out[$line] = ['reason' => 'line_overcovered', 'cents' => $uses[$line], 'free_cents' => max(0, $this->amount($line) - $other)];
                continue;
            }
            $pool = $this->pool($line);
            if ($pool !== null) {
                $net = array_sum(array_map($this->amount(...), $pool));
                $total = array_sum(array_map(fn (int $id): int => ($uses[$id] ?? 0) + ($this->released[$id] ?? 0) + ($this->outside[$id] ?? 0), $pool));
                if ($total > $net) $out[$line] = ['reason' => 'document_overcovered', 'cents' => $uses[$line], 'free_cents' => max(0, $net - $total + $uses[$line])];
            }
            $state = $this->state($line);
            if (isset($out[$line]) || !$state['corrected']) continue;
            foreach ($this->corrections->limits($state['group']) as $limit) {
                $total = $limit['direct_cents'] + array_sum(array_map($use, $limit['costs']));
                if ($total > $limit['net_cents']) $out[$line] = ['reason' => 'document_overcovered', 'cents' => $uses[$line], 'free_cents' => max(0, $limit['net_cents'] - $total + $uses[$line])];
            }
        }
        return $out;
    }
}
