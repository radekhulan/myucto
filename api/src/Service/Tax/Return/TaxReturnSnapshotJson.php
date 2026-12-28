<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Uložený výpočet finálního přiznání (`income_tax_returns.computed`, `income_tax_return_snapshots.snapshot_json`).
 *
 * Přiznání neziskovky v rámci 504 nese rozpis posouzení po řádcích hned třikrát a při tisících řádků by překročilo
 * `max_allowed_packet` databáze i paměť PHP. Velký výpočet se proto ukládá zabalený a shodný rozpis jen jednou.
 * Vyhláška zůstává čitelná, podle ní archiv poznává {@see \MyInvoice\Service\Anonymization\NonprofitDppoArchiveCloneCapture}.
 * Sloupce čtěte jen přes {@see decode()}.
 */
final class TaxReturnSnapshotJson
{
    /** Velikost jednoho uloženého rozpisu, od které se výpočet balí; celý výpočet je asi trojnásobný. */
    public const PACK_FROM_BYTES = 1_048_576;
    private const PACKED = 'deflate-base64';
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    private const ROWS = [
        ['podklady', 'nonprofit_calculation', 'data', 'nonprofit', 'assessment', 'result', 'rows'],
        ['podklady', 'nonprofit', 'assessment', 'result', 'rows'],
        ['computed', 'nonprofit', 'assessment', 'result', 'rows'],
    ];

    /** @param array<string,mixed> $snapshot */
    public static function encode(array $snapshot, int $packFrom = self::PACK_FROM_BYTES): string
    {
        $rows = ($snapshot['podklady']['accounting_decree'] ?? null) === '504' ? self::at($snapshot, self::ROWS[0]) : null;
        $rowsJson = is_array($rows) ? json_encode($rows, self::FLAGS) : '';
        if ($rowsJson === '' || strlen($rowsJson) < $packFrom) {
            return json_encode($snapshot, self::FLAGS);
        }
        $shared = [];
        foreach (self::ROWS as $index => $path) {
            if (self::at($snapshot, $path) === $rows) {
                self::put($snapshot, $path, null);
                $shared[] = $index;
            }
        }
        $json = json_encode($snapshot, self::FLAGS);
        return json_encode([
            'packed' => self::PACKED,
            'podklady' => ['accounting_decree' => '504'],
            'sha256' => hash('sha256', $json . $rowsJson),
            'shared_rows' => $shared,
            'rows' => base64_encode((string) gzdeflate($rowsJson, 6)),
            'data' => base64_encode((string) gzdeflate($json, 6)),
        ], self::FLAGS);
    }

    /** @return array<string,mixed> */
    public static function decode(string $stored): array
    {
        $value = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($value) || ($value['packed'] ?? null) !== self::PACKED) {
            return is_array($value) ? $value : [];
        }
        $json = self::unpack($value['data'] ?? null);
        $rowsJson = self::unpack($value['rows'] ?? null);
        if (!hash_equals((string) ($value['sha256'] ?? ''), hash('sha256', $json . $rowsJson))) {
            throw new \JsonException('Uložený výpočet přiznání je poškozený.');
        }
        $snapshot = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $rows = json_decode($rowsJson, true, 512, JSON_THROW_ON_ERROR);
        foreach ($value['shared_rows'] as $index) {
            self::put($snapshot, self::ROWS[$index], $rows);
        }
        return $snapshot;
    }

    private static function unpack(mixed $data): string
    {
        $json = is_string($data) ? gzinflate((string) base64_decode($data, true)) : false;
        return $json !== false ? $json : throw new \JsonException('Uložený výpočet přiznání je poškozený.');
    }

    /** @param list<string> $path */
    private static function at(array $value, array $path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) return null;
            $value = $value[$key];
        }
        return $value;
    }

    /** @param array<string,mixed> $value @param list<string> $path */
    private static function put(array &$value, array $path, mixed $new): void
    {
        $target = &$value;
        foreach ($path as $key) $target = &$target[$key];
        $target = $new;
    }
}
