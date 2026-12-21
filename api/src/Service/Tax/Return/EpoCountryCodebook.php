<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/** Číselník Země z EPO (`resources/ciselniky/zeme.txt`), kódy platné k danému dni. */
final class EpoCountryCodebook
{
    /** @var array<string,string>|null dvoupísmenný kód → název, bez ohledu na platnost */
    private static ?array $names = null;

    public static function isValid(string $code, string $date): bool
    {
        foreach (self::records() as [, $from, $to, $country]) {
            if ($country === $code && $from <= $date && ($to === '' || $to >= $date)) {
                return true;
            }
        }
        return false;
    }

    /** Existuje kód v číselníku v kterémkoli období? Vstupy se ukládají dřív, než je období jisté. */
    public static function exists(string $code): bool
    {
        return self::name($code) !== null;
    }

    public static function name(string $code): ?string
    {
        if (self::$names === null) {
            self::$names = [];
            foreach (self::records() as $record) {
                self::$names[$record[3]] = $record[6] ?? $record[5] ?? $record[3];
            }
        }
        return self::$names[$code] ?? null;
    }

    /** @return list<list<string>> */
    private static function records(): array
    {
        static $records = null;
        if ($records === null) {
            $lines = file(dirname(__DIR__, 4) . '/resources/ciselniky/zeme.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $records = array_map(static fn (string $line): array => explode('|', $line), array_slice($lines === false ? [] : $lines, 1));
        }
        return $records;
    }
}
