<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

/**
 * Filtr stránky podkladů pracovní plochy J6: účet, druh řádku, druh činnosti, jeden řádek podkladu (`source_id`,
 * editor rozhodnutí otevřený mimo načtenou stránku), skupina řádků ({@see J6SourceGroupKey}, výběr řádků skupinového zápisu)
 * a u konceptu stav rozhodnutí.
 * Hodnoty patří do vazby kurzoru, takže kurzor s jiným filtrem neprojde. Účet vybírá i své analytiky
 * ({@see J6SourceFilterScan}: rodinu účtu dosadí přes withAccounts před průchodem).
 */
final readonly class J6SourceFilter
{
    public const array KINDS = ['revenue', 'expense', 'receipt', 'fund_decrease'];

    private function __construct(
        public ?int $accountId,
        public ?string $kind,
        public ?int $activityKindId,
        public ?bool $decided,
        /** @var ?list<int> zvolený účet a jeho analytiky; null = jen přesné `accountId` */
        public ?array $accountIds = null,
        /** Identifikátor řádku podkladu (`line:<id>`). */
        public ?string $sourceId = null,
        /** Kanonický klíč skupiny řádků ({@see J6SourceGroupKey::encode()}). */
        public ?string $group = null,
    ) {}

    /** @param list<int> $accountIds zvolený účet a jeho analytiky */
    public function withAccounts(array $accountIds): self
    {
        if ($this->accountId === null || !in_array($this->accountId, $accountIds, true)) throw new \InvalidArgumentException('Source filter accounts are invalid.');
        return new self($this->accountId, $this->kind, $this->activityKindId, $this->decided, $accountIds, $this->sourceId, $this->group);
    }

    /** @param array<string,mixed> $query parametry požadavku; `decided` jen pokud ho trasa připouští */
    public static function fromQuery(array $query, bool $allowDecided): self
    {
        $decided = self::value($query, 'decided');
        if ($decided !== null && (!$allowDecided || !in_array($decided, ['yes', 'no'], true))) throw new \InvalidArgumentException('Source filter is invalid.');
        $kind = self::value($query, 'kind');
        if ($kind !== null && !in_array($kind, self::KINDS, true)) throw new \InvalidArgumentException('Source filter is invalid.');
        $sourceId = self::value($query, 'source_id');
        if ($sourceId !== null && preg_match('/^line:[1-9][0-9]{0,18}$/D', $sourceId) !== 1) throw new \InvalidArgumentException('Source filter is invalid.');
        $group = self::value($query, 'group');
        if ($group !== null) $group = J6SourceGroupKey::encode(J6SourceGroupKey::decode($group));
        return new self(self::id($query, 'account_id'), $kind, self::id($query, 'activity_kind_id'), $decided === null ? null : $decided === 'yes', null, $sourceId,
            $group);
    }

    public function isEmpty(): bool
    {
        return $this->accountId === null && $this->kind === null && $this->activityKindId === null && $this->decided === null && $this->sourceId === null
            && $this->group === null;
    }

    /** @return array{account_id:?int, kind:?string, activity_kind_id:?int, decided:?bool, source_id:?string, group?:string} */
    public function binding(): array
    {
        return ['account_id' => $this->accountId, 'kind' => $this->kind, 'activity_kind_id' => $this->activityKindId, 'decided' => $this->decided,
            'source_id' => $this->sourceId] + ($this->group === null ? [] : ['group' => $this->group]);
    }

    /** @param array<string,mixed> $row řádek podkladů */
    public function matches(array $row, bool $decided): bool
    {
        return ($this->accountId === null || ($this->accountIds === null ? ($row['account_id'] ?? null) === $this->accountId
                : in_array($row['account_id'] ?? null, $this->accountIds, true)))
            && ($this->kind === null || ($row['kind'] ?? null) === $this->kind)
            && ($this->activityKindId === null || ($row['activity_kind_id'] ?? null) === $this->activityKindId)
            && ($this->decided === null || $decided === $this->decided)
            && ($this->sourceId === null || ($row['id'] ?? null) === $this->sourceId)
            && ($this->group === null || J6SourceGroupKey::encode(J6SourceGroupKey::of($row)) === $this->group);
    }

    private static function value(array $query, string $key): ?string
    {
        if (!array_key_exists($key, $query) || $query[$key] === '') return null;
        if (!is_string($query[$key])) throw new \InvalidArgumentException('Source filter is invalid.');
        return $query[$key];
    }

    private static function id(array $query, string $key): ?int
    {
        $value = self::value($query, $key);
        if ($value === null) return null;
        if (preg_match('/^[1-9][0-9]{0,18}$/D', $value) !== 1) throw new \InvalidArgumentException('Source filter is invalid.');
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($id)) throw new \InvalidArgumentException('Source filter is invalid.');
        return $id;
    }
}
