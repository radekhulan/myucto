<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/**
 * Úplnost souboru TIFF podle jeho tabulek. Imagick chybějící strany ani uříznutá data nehlásí: vrátí
 * jen strany, které našel, a zbytek obrazu nechá černý. Vadu uvnitř komprimovaných dat tabulky neprozradí.
 */
final readonly class TiffStructure
{
    private const MAX_PAGES = 1000;
    /** Tabulky pozic dat se u všech stran dohromady čtou jen do této velikosti, mohou být společné. */
    private const MAX_TABLE_BYTES = 32 * 1024 * 1024;
    /** Druh hodnoty → [velikost, formát pro unpack v pořadí bajtů II a MM]. */
    private const TYPES = [3 => [2, 'v', 'n'], 4 => [4, 'V', 'N'], 13 => [4, 'V', 'N'], 16 => [8, 'P', 'J']];
    /** Pozice a délky dat: po pruzích a po dlaždicích. */
    private const DATA = [273 => 279, 324 => 325];

    /** @param list<int> $cut pořadí stran (od 0), jejichž data v souboru nejsou celá */
    private function __construct(public array $cut, public bool $complete) {}

    public static function of(string $path): self
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            return new self([], true);
        }
        try {
            return self::read($file, (int) (fstat($file)['size'] ?? 0));
        } finally {
            fclose($file);
        }
    }

    /** @param resource $file */
    private static function read($file, int $size): self
    {
        $head = (string) fread($file, 16);
        $little = str_starts_with($head, 'II');
        $big = strlen($head) === 16 && unpack($little ? 'v' : 'n', $head, 2)[1] === 43;
        $pointer = $big ? 8 : 4;
        $entrySize = $big ? 20 : 12;
        $number = static fn (string $bytes, int $width): int => (int) unpack(match ($width) {
            2       => $little ? 'v' : 'n',
            4       => $little ? 'V' : 'N',
            default => $little ? 'P' : 'J',
        }, $bytes)[1];
        $at = static function (int $offset, int $length) use ($file, $size): ?string {
            if ($offset < 0 || $length < 0 || $offset > $size - $length) {
                return null;
            }
            if ($length === 0) {
                return '';
            }
            fseek($file, $offset);
            $bytes = stream_get_contents($file, $length);
            return $bytes !== false && strlen($bytes) === $length ? $bytes : null;
        };
        $first = $at($big ? 8 : 4, $pointer);
        $offset = $first === null ? 0 : $number($first, $pointer);
        $cut = $seen = [];
        $budget = self::MAX_TABLE_BYTES;
        for ($page = 0; $offset !== 0 && $page < self::MAX_PAGES; $page++) {
            $count = isset($seen[$offset]) ? null : $at($offset, $big ? 8 : 2);
            $seen[$offset] = true;
            $entries = $count === null ? 0 : $number($count, $big ? 8 : 2);
            $table = $entries < 1 || $entries > 0xFFFF ? null : $at($offset + ($big ? 8 : 2), $entries * $entrySize + $pointer);
            if ($table === null) {
                return new self($cut, false);
            }
            $tags = [];
            foreach (str_split(substr($table, 0, $entries * $entrySize), $entrySize) as $entry) {
                $tag = $number(substr($entry, 0, 2), 2);
                if (isset(self::DATA[$tag]) || in_array($tag, self::DATA, true)) {
                    $tags[$tag] = $entry;
                }
            }
            $values = static function (?string $entry) use ($number, $at, $pointer, $little, &$budget): ?array {
                [$width, $le, $be] = $entry === null ? [0, '', ''] : self::TYPES[$number(substr($entry, 2, 2), 2)] ?? [0, '', ''];
                if ($width === 0) {
                    return [];
                }
                $length = $number(substr($entry, 4, $pointer), $pointer) * $width;
                if ($length > $budget) {
                    return [];
                }
                $budget -= $length;
                $field = substr($entry, 4 + $pointer);
                $bytes = $length <= $pointer ? substr($field, 0, $length) : $at($number($field, $pointer), $length);
                return match ($bytes) {
                    null    => null,
                    ''      => [],
                    default => array_values(unpack(($little ? $le : $be) . '*', $bytes)),
                };
            };
            foreach (self::DATA as $offsets => $lengths) {
                $positions = $values($tags[$offsets] ?? null);
                $sizes = $values($tags[$lengths] ?? null);
                $whole = $positions !== null && $sizes !== null;
                foreach ($positions ?? [] as $i => $position) {
                    // Pruh bez dat (délka 0) je v řídkém TIFF v pořádku.
                    $whole = $whole && (($sizes[$i] ?? 1) === 0 || $position + ($sizes[$i] ?? 1) <= $size);
                }
                if (!$whole) {
                    $cut[$page] = $page;
                }
            }
            $offset = $number(substr($table, -$pointer), $pointer);
        }
        return new self(array_values($cut), true);
    }
}
