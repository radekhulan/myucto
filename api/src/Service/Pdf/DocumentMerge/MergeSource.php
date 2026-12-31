<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/** Výsledek kontroly souboru: PDF připravené ke kopírování stran, nebo důvod, proč kopie nejde vytvořit. */
final readonly class MergeSource
{
    public const UNSUPPORTED_TYPE = 'unsupported_type';
    public const TOO_LARGE = 'too_large';
    public const ENCRYPTED = 'encrypted';
    public const UNKNOWN_ENCRYPTION = 'unknown_encryption';
    public const DAMAGED = 'damaged';

    private const TEXT_LENGTH = 1000;
    private const ROW_LENGTH = 90;
    private const PAGE_ROWS = 50;

    public const REASONS = [
        self::UNSUPPORTED_TYPE   => 'soubor není PDF ani obrázek, který jde vložit',
        self::TOO_LARGE          => 'soubor je příliš velký nebo by jeho vložení trvalo příliš dlouho',
        self::ENCRYPTED          => 'soubor je chráněný heslem a bez hesla ho nejde otevřít',
        self::UNKNOWN_ENCRYPTION => 'soubor je zabezpečený způsobem, který vložení neumožňuje',
        self::DAMAGED            => 'soubor je poškozený nebo ho nejde přečíst',
    ];

    /**
     * @param array<int,int> $overlays strana → strana téhož souboru s jejími anotacemi
     * @param list<string> $values údaje, které kopie strany neukazuje a vypisují se slovy
     * @param list<string> $missing čím se kopie liší od originálu
     */
    private function __construct(
        public ?string $path,
        public int $pages,
        public int $cost,
        public bool $signed,
        public ?string $reason,
        public array $overlays = [],
        public array $values = [],
        public array $missing = [],
    ) {}

    /** Odhad stran, které na oddělovací straně zabere text o souboru. */
    public function textPages(): int
    {
        $rows = 0;
        foreach ([...$this->values, ...$this->missing] as $text) {
            $rows += 1 + intdiv(min(strlen($text), self::TEXT_LENGTH), self::ROW_LENGTH);
        }
        return intdiv($rows, self::PAGE_ROWS);
    }

    /**
     * @param array<int,int> $overlays
     * @param list<string> $values
     * @param list<string> $missing
     * @param int $extraBytes data, která jsou v souboru jednou, ale do výsledku se zapíšou opakovaně
     */
    public static function copy(string $path, int $pages, bool $signed = false, int $objects = 0, array $overlays = [], array $values = [], array $missing = [], int $extraBytes = 0): self
    {
        clearstatcache(true, $path);
        $cost = (int) filesize($path) + $extraBytes + array_sum(array_map(strlen(...), $values)) + $pages * DocumentMergeLimits::PAGE_COST + $objects * DocumentMergeLimits::OBJECT_COST;
        return new self($path, $pages, $cost, $signed, null, $overlays, $values, $missing);
    }

    public function withMissing(string $text): self
    {
        return new self($this->path, $this->pages, $this->cost, $this->signed, $this->reason, $this->overlays, $this->values, [...$this->missing, $text]);
    }

    public function textBytes(): int
    {
        return array_sum(array_map(strlen(...), $this->values));
    }

    /** Kopie bez výpisu údajů, které na stranách nejsou vidět. */
    public function withoutValues(): self
    {
        return new self($this->path, $this->pages, $this->cost, $this->signed, $this->reason, $this->overlays, [],
            [...$this->missing, 'údaje z polí a poznámek, balíček jich má příliš mnoho']);
    }

    public static function skipped(string $reason): self
    {
        return new self(null, 1, 0, false, $reason);
    }
}
