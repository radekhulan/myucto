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
    public const NOT_CONVERTIBLE = 'not_convertible';

    public const REASONS = [
        self::UNSUPPORTED_TYPE => 'soubor není PDF ani podporovaný obrázek',
        self::TOO_LARGE        => 'soubor je na vložení příliš velký',
        self::ENCRYPTED        => 'PDF jde otevřít jen s heslem',
        self::UNKNOWN_ENCRYPTION => 'zašifrované PDF se nepodařilo dešifrovat',
        self::DAMAGED          => 'soubor se nepodařilo přečíst',
        self::NOT_CONVERTIBLE  => 'formát PDF na tomto serveru nejde převést',
    ];

    /**
     * @param array<int,int> $overlays strana → strana téhož souboru s jejími anotacemi
     * @param list<string> $values údaje, které kopie strany neukazuje a vypisují se slovy
     * @param list<string> $missing co v kopii chybí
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

    /**
     * @param array<int,int> $overlays
     * @param list<string> $values
     * @param list<string> $missing
     */
    public static function copy(string $path, int $pages, bool $signed = false, int $objects = 0, array $overlays = [], array $values = [], array $missing = []): self
    {
        clearstatcache(true, $path);
        $cost = (int) filesize($path) + $pages * DocumentMergeLimits::PAGE_COST + $objects * DocumentMergeLimits::OBJECT_COST;
        return new self($path, $pages, $cost, $signed, null, $overlays, $values, $missing);
    }

    public static function skipped(string $reason): self
    {
        return new self(null, 1, 0, false, $reason);
    }
}
