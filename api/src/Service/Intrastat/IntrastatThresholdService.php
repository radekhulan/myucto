<?php

declare(strict_types=1);

namespace MyInvoice\Service\Intrastat;

use MyInvoice\Repository\IntrastatDataSource;

/**
 * Sledování prahu pro vykazování Intrastatu a podmínek zjednodušeného hlášení.
 *
 * Součty vycházejí ze stejných pohybů jako výkaz (zaúčtované skladové doklady navázané
 * na fakturu, partner v jiném státě EU) a ze stejné poměrné hodnoty řádku v Kč.
 * Pravidla a prahy jsou v {@see IntrastatThresholds}, seznam zboží vyloučeného ze
 * zjednodušení v {@see SimplifiedReportingExclusions}.
 */
final class IntrastatThresholdService
{
    public const OBLIGATION_NONE = 'none';
    public const OBLIGATION_FROM_MONTH = 'from_month';
    public const OBLIGATION_WHOLE_YEAR = 'whole_year';
    public const OBLIGATION_UNKNOWN = 'unknown';

    private const DIRECTIONS = ['arrival', 'dispatch'];

    private readonly SimplifiedReportingExclusions $exclusions;

    public function __construct(
        private readonly IntrastatDataSource $source,
        ?SimplifiedReportingExclusions $exclusions = null,
    ) {
        $this->exclusions = $exclusions ?? new SimplifiedReportingExclusions();
    }

    /** @return array<string,mixed> */
    public function status(int $supplierId, int $year, string $direction): array
    {
        if (!in_array($direction, self::DIRECTIONS, true)) {
            throw new IntrastatInputException([[
                'severity' => 'error', 'code' => 'direction_invalid', 'message' => 'Směr musí být arrival nebo dispatch.',
            ]]);
        }
        $declarant = $this->source->declarant($supplierId);
        if ($declarant === null) {
            throw new IntrastatInputException([[
                'severity' => 'error', 'code' => 'supplier_not_found', 'message' => 'Firma nebyla nalezena.',
            ]]);
        }
        $scope = new IntrastatCountryScope($declarant['country_iso2'], $this->source->euCountryCodes());

        $rules = IntrastatThresholds::forYear($year);
        $previousRules = IntrastatThresholds::forYear($year - 1);
        $current = $this->yearTotals($supplierId, $year, $direction, $scope);
        $previous = $this->yearTotals($supplierId, $year - 1, $direction, $scope);

        $reachedMonth = $rules !== null ? self::firstMonthAtLeast($current['months'], $rules['reporting_threshold_czk']) : null;
        $previousReachedMonth = $previousRules !== null
            ? self::firstMonthAtLeast($previous['months'], $previousRules['reporting_threshold_czk'])
            : null;
        $previousReached = $previousRules !== null ? $previousReachedMonth !== null : null;

        if ($rules === null) {
            $obligation = self::OBLIGATION_UNKNOWN;
            $fromMonth = null;
        } elseif ($previousReached === true) {
            $obligation = self::OBLIGATION_WHOLE_YEAR;
            $fromMonth = 1;
        } elseif ($reachedMonth !== null) {
            $obligation = self::OBLIGATION_FROM_MONTH;
            $fromMonth = $reachedMonth;
        } elseif ($previousReached === null) {
            $obligation = self::OBLIGATION_UNKNOWN;
            $fromMonth = null;
        } else {
            $obligation = self::OBLIGATION_NONE;
            $fromMonth = null;
        }

        $warnings = [];
        if ($rules === null) {
            $warnings[] = self::warning('threshold_unknown', sprintf(
                'Prahy Intrastatu pro rok %d nejsou v aplikaci ověřené. Povinnost posuďte podle aktuálních pravidel ČSÚ.',
                $year,
            ));
        } elseif ($previousRules === null) {
            $warnings[] = self::warning('previous_threshold_unknown', sprintf(
                'Práh pro rok %d není v aplikaci ověřený. Pokračování povinnosti z předchozího roku nelze posoudit.',
                $year - 1,
            ));
        }
        $incomplete = $current['incomplete'] + ($obligation === self::OBLIGATION_WHOLE_YEAR ? 0 : $previous['incomplete']);
        if ($incomplete > 0) {
            $warnings[] = self::warning('threshold_incomplete_rows', sprintf(
                'U %d řádků pohybů chybí stát partnera, kurz nebo fakturovaná hodnota. Do součtu nevstoupily a součet může být nižší než skutečnost.',
                $incomplete,
            ));
        }

        return [
            'year' => $year,
            'direction' => $direction,
            'reporting_threshold_czk' => $rules['reporting_threshold_czk'] ?? null,
            'simplified_limit_czk' => $rules['simplified_limit_czk'] ?? null,
            'source' => $rules['source'] ?? null,
            'total_czk' => $current['total'],
            'months' => self::monthRows($current['months']),
            'reached_month' => $reachedMonth,
            'obligation' => $obligation,
            'obligation_from_month' => $fromMonth,
            'previous_year' => [
                'year' => $year - 1,
                'total_czk' => $previous['total'],
                'reporting_threshold_czk' => $previousRules['reporting_threshold_czk'] ?? null,
                'reached_month' => $previousReachedMonth,
            ],
            'simplified' => $this->simplified($year, $obligation, $fromMonth, $rules, $previousRules, $current, $previous, $warnings),
            'incomplete_rows' => $incomplete,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param array{reporting_threshold_czk:int,simplified_limit_czk:int,source:string}|null $rules
     * @param array{reporting_threshold_czk:int,simplified_limit_czk:int,source:string}|null $previousRules
     * @param array{months:array<int,int>,codes:array<int,array<string,true>>,total:int,incomplete:int} $current
     * @param array{months:array<int,int>,codes:array<int,array<string,true>>,total:int,incomplete:int} $previous
     * @param list<array{code:string,message:string}> $warnings
     * @return array{possible:?bool,reasons:list<string>,filing_period:?string,full_reporting_from_month:?int,excluded_goods:list<array{code:string,name:?string,year:int}>}
     */
    private function simplified(
        int $year,
        string $obligation,
        ?int $fromMonth,
        ?array $rules,
        ?array $previousRules,
        array $current,
        array $previous,
        array &$warnings,
    ): array {
        $result = [
            'possible' => null,
            'reasons' => [],
            'filing_period' => null,
            'full_reporting_from_month' => null,
            'excluded_goods' => [],
        ];
        if ($rules === null || $fromMonth === null) {
            $result['possible'] = $obligation === self::OBLIGATION_NONE ? false : null;
            return $result;
        }

        $years = $obligation === self::OBLIGATION_WHOLE_YEAR ? [$year - 1, $year] : [$year];
        foreach ($years as $checkedYear) {
            if (!$this->exclusions->covers($checkedYear)) {
                $result['reasons'][] = 'exclusions_list_missing';
                $warnings[] = self::warning('exclusions_list_missing', sprintf(
                    'Číselník ZJEDVYK pro rok %d není v aplikaci. Nárok na zjednodušené hlášení ověřte podle aktuálního sdělení ČSÚ.',
                    $checkedYear,
                ));
                return $result;
            }
        }

        $blocked = false;
        if ($obligation === self::OBLIGATION_WHOLE_YEAR) {
            if ($previousRules === null || $previous['total'] > $previousRules['simplified_limit_czk']) {
                $result['reasons'][] = 'previous_year_over_limit';
                $blocked = true;
            }
            $previousExcluded = $this->excludedGoods($year - 1, $previous['codes'], 12);
            if ($previousExcluded !== []) {
                $result['reasons'][] = 'previous_year_excluded_goods';
                $result['excluded_goods'] = $previousExcluded;
                $blocked = true;
            }
        }

        $endsMonth = null;
        $cumulative = 0;
        for ($month = 1; $month <= 12; ++$month) {
            $cumulative += $current['months'][$month];
            $overLimit = $cumulative > $rules['simplified_limit_czk'];
            $excluded = $this->excludedGoods($year, [$month => $current['codes'][$month]], $month);
            if ($overLimit || $excluded !== []) {
                $endsMonth = $month;
                $result['reasons'][] = $overLimit ? 'current_year_over_limit' : 'current_year_excluded_goods';
                $result['excluded_goods'] = [...$result['excluded_goods'], ...$excluded];
                break;
            }
        }

        $result['possible'] = !$blocked && ($endsMonth === null || $endsMonth > $fromMonth);
        $result['filing_period'] = $result['possible'] ? sprintf('%04d-%02d', $year, $fromMonth) : null;
        $result['full_reporting_from_month'] = $result['possible'] ? $endsMonth : null;
        if ($result['possible']) {
            $result['reasons'] = [];
        }

        return $result;
    }

    /**
     * @param array<int,array<string,true>> $codesByMonth
     * @return list<array{code:string,name:?string,year:int}>
     */
    private function excludedGoods(int $year, array $codesByMonth, int $untilMonth): array
    {
        $found = [];
        foreach ($codesByMonth as $month => $codes) {
            if ($month > $untilMonth) {
                continue;
            }
            foreach (array_keys($codes) as $code) {
                $code = (string) $code;
                if (!isset($found[$code]) && $this->exclusions->isExcluded($year, $code)) {
                    $found[$code] = ['code' => $code, 'name' => $this->exclusions->name($code), 'year' => $year];
                }
            }
        }
        return array_values($found);
    }

    /** @return array{months:array<int,int>,codes:array<int,array<string,true>>,total:int,incomplete:int} */
    private function yearTotals(int $supplierId, int $year, string $direction, IntrastatCountryScope $scope): array
    {
        $months = array_fill(1, 12, 0);
        $codes = array_fill(1, 12, []);
        $incomplete = 0;
        $rows = $this->source->monthlyTotals(
            $supplierId,
            sprintf('%04d-01-01', $year),
            sprintf('%04d-01-01', $year + 1),
            $direction,
        );
        foreach ($rows as $row) {
            $month = (int) $row['month'];
            if ($month < 1 || $month > 12) {
                continue;
            }
            $class = $scope->classify((string) $row['partner_country']);
            if ($class === IntrastatCountryScope::OUT_OF_SCOPE) {
                continue;
            }
            if ($class === IntrastatCountryScope::MISSING) {
                $incomplete += (int) $row['line_count'];
                continue;
            }
            $months[$month] += (int) $row['value_czk'];
            $incomplete += (int) $row['incomplete_count'];
            $code = strtoupper((string) preg_replace('/\s+/u', '', (string) ($row['cn8_code'] ?? '')));
            if ($code !== '') {
                $codes[$month][$code] = true;
            }
        }

        return ['months' => $months, 'codes' => $codes, 'total' => array_sum($months), 'incomplete' => $incomplete];
    }

    /** @param array<int,int> $months */
    private static function firstMonthAtLeast(array $months, int $threshold): ?int
    {
        $cumulative = 0;
        foreach ($months as $month => $value) {
            $cumulative += $value;
            if ($cumulative >= $threshold) {
                return $month;
            }
        }
        return null;
    }

    /**
     * @param array<int,int> $months
     * @return list<array{month:int,value_czk:int,cumulative_czk:int}>
     */
    private static function monthRows(array $months): array
    {
        $rows = [];
        $cumulative = 0;
        foreach ($months as $month => $value) {
            $cumulative += $value;
            $rows[] = ['month' => $month, 'value_czk' => $value, 'cumulative_czk' => $cumulative];
        }
        return $rows;
    }

    /** @return array{code:string,message:string} */
    private static function warning(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }
}
