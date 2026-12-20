<?php

declare(strict_types=1);

namespace MyInvoice\Service\Intrastat;

/**
 * Roční prahy Intrastatu CZ. Každý ročník nese zdroj v klíči `source`; hlídá to
 * IntrastatThresholdsTest. Ročník, který tu chybí, se posuzuje jako neznámý
 * (aplikace stav povinnosti neodhaduje).
 *
 * Práh pro vykazování (nařízení vlády č. 333/2021 Sb., příloha 3 bod 1 a 2): zpravodajská
 * jednotka vykazuje odeslání a přijetí samostatně počínaje referenčním obdobím, ve kterém
 * celková hodnota zboží daného směru od počátku kalendářního roku dosáhla prahu. Údaje
 * z měsíců před dosažením prahu se nevykazují (bod 3). Povinnost pak trvá nejméně celý
 * následující kalendářní rok (ČSÚ, https://csu.gov.cz/zjednodusene-hlaseni).
 *
 * Zjednodušené hlášení (příloha 1 část V): hodnota zboží daného směru nepřesáhla limit
 * a jednotka nevyvezla ani nedovezla zboží ze seznamu ZJEDVYK.
 */
final class IntrastatThresholds
{
    private const YEARS = [
        2024 => [
            'reporting_threshold_czk' => 15_000_000,
            'simplified_limit_czk' => 30_000_000,
            'source' => 'NV č. 333/2021 Sb. ve znění NV č. 442/2023 Sb. (účinnost 1. 1. 2024), příloha 3 bod 1; příloha 1 část V bod 2',
        ],
        2025 => [
            'reporting_threshold_czk' => 15_000_000,
            'simplified_limit_czk' => 30_000_000,
            'source' => 'NV č. 333/2021 Sb. ve znění NV č. 442/2023 Sb., příloha 3 bod 1; příloha 1 část V bod 2',
        ],
        2026 => [
            'reporting_threshold_czk' => 15_000_000,
            'simplified_limit_czk' => 30_000_000,
            'source' => 'NV č. 333/2021 Sb. ve znění NV č. 442/2023 Sb., příloha 3 bod 1; příloha 1 část V bod 2; https://csu.gov.cz/zjednodusene-hlaseni',
        ],
        // Novela celního zákona s účinností od 1. 7. 2027 je k 20. 12. 2026 teprve v Poslanecké
        // sněmovně; do jejího přijetí platí znění NV č. 333/2021 Sb.
        2027 => [
            'reporting_threshold_czk' => 15_000_000,
            'simplified_limit_czk' => 30_000_000,
            'source' => 'NV č. 333/2021 Sb. ve znění NV č. 442/2023 Sb., příloha 3 bod 1; příloha 1 část V bod 2; https://csu.gov.cz/zjednodusene-hlaseni',
        ],
    ];

    /** @return array{reporting_threshold_czk:int,simplified_limit_czk:int,source:string}|null */
    public static function forYear(int $year): ?array
    {
        return self::YEARS[$year] ?? null;
    }

    /** @return list<int> */
    public static function years(): array
    {
        return array_keys(self::YEARS);
    }
}
