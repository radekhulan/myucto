<?php

declare(strict_types=1);

namespace MyInvoice\Service\Intrastat;

/**
 * Číselník ČSÚ ZJEDVYK: zboží, které není určeno pro zjednodušené vykazování
 * (sdělení ČSÚ č. 497/2021 Sb. a jeho aktualizace, naposledy č. 260/2026 Sb. s účinností
 * od 1. 1. 2027). Data jsou v `api/resources/ciselniky/zjedvyk.tsv` s platností po rocích.
 *
 * Číselník se aktualizuje vždy k 1. 1., proto se rok po posledním známém stavu
 * nepovažuje za pokrytý: kód by v něm mohl přibýt.
 */
final class SimplifiedReportingExclusions
{
    private const RESOURCE = __DIR__ . '/../../../resources/ciselniky/zjedvyk.tsv';

    /** První a poslední rok, pro který je v souboru ověřený stav číselníku. */
    public const FIRST_YEAR = 2022;
    public const LAST_YEAR = 2027;

    /** @var array<string, array{from:int,to:?int,name:string}>|null */
    private static ?array $rows = null;

    public function covers(int $year): bool
    {
        return $year >= self::FIRST_YEAR && $year <= self::LAST_YEAR && $this->rows() !== [];
    }

    public function isExcluded(int $year, string $code): bool
    {
        $row = $this->rows()[$code] ?? null;
        return $row !== null && $year >= $row['from'] && ($row['to'] === null || $year <= $row['to']);
    }

    public function name(string $code): ?string
    {
        return $this->rows()[$code]['name'] ?? null;
    }

    /** @return array<string, array{from:int,to:?int,name:string}> */
    private function rows(): array
    {
        if (self::$rows !== null) {
            return self::$rows;
        }
        $rows = [];
        $handle = is_file(self::RESOURCE) ? fopen(self::RESOURCE, 'rb') : false;
        if ($handle !== false) {
            while (($line = fgets($handle)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '' || $line[0] === '#') {
                    continue;
                }
                $cols = explode("\t", $line, 4);
                if (count($cols) < 3 || preg_match('/^[0-9]{8}$/D', $cols[0]) !== 1) {
                    continue;
                }
                $rows[$cols[0]] = [
                    'from' => (int) $cols[1],
                    'to' => $cols[2] === '' ? null : (int) $cols[2],
                    'name' => $cols[3] ?? '',
                ];
            }
            fclose($handle);
        }

        return self::$rows = $rows;
    }
}
