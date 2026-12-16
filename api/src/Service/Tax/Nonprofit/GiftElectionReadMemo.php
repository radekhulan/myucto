<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

/**
 * Čtení strážce volby daru během jedné nabídky přijetí ({@see NonprofitGiftElectionGuard::receiptCandidates()}).
 * Nabídka pouští kontroly potvrzení pro každého kandidáta zvlášť nad týmž snímkem transakce: stejné řádky deníku,
 * storna a úbytky se tak čtou jednou pro celou stránku (předem po dávkách), ne znovu pro každého kandidáta.
 * Mimo nabídku je neaktivní a každé čtení jde přímo do databáze (potvrzení čte se zámkem).
 */
final class GiftElectionReadMemo
{
    /** @var ?array<string,array<int|string,mixed>> */
    private ?array $maps = null;

    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    public function run(callable $work): mixed
    {
        $outer = $this->maps;
        $this->maps ??= [];
        try {
            return $work();
        } finally {
            $this->maps = $outer;
        }
    }

    public function active(): bool
    {
        return $this->maps !== null;
    }

    /**
     * Mapa podle id: chybějící id se načtou jedním voláním `$load`, id bez záznamu se pamatují jako chybějící.
     *
     * @param list<int> $ids
     * @param callable(list<int>):array<int,mixed> $load
     * @return array<int,mixed>
     */
    public function byId(string $kind, array $ids, callable $load): array
    {
        if ($this->maps === null) return $load($ids);
        $known = $this->maps[$kind] ?? [];
        $missing = [];
        foreach ($ids as $id) if (!array_key_exists($id, $known)) $missing[$id] = $id;
        if ($missing !== []) {
            $loaded = $load(array_values($missing));
            foreach ($missing as $id) $known[$id] = $loaded[$id] ?? null;
            $this->maps[$kind] = $known;
        }
        $out = [];
        foreach ($ids as $id) if ($known[$id] !== null) $out[$id] = $known[$id];
        return $out;
    }

    /** Hodnotu {@see once()} už nabídka načetla. */
    public function has(string $kind): bool
    {
        return $this->maps !== null && array_key_exists($kind, $this->maps['once'] ?? []);
    }

    /**
     * Jedna hodnota (např. pravidla revize podkladu) načtená jednou za nabídku.
     *
     * @template T
     * @param callable():T $load
     * @return T
     */
    public function once(string $kind, callable $load): mixed
    {
        if ($this->maps === null) return $load();
        if (!array_key_exists($kind, $this->maps['once'] ?? [])) $this->maps['once'][$kind] = $load();
        return $this->maps['once'][$kind];
    }
}
