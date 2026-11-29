<?php

declare(strict_types=1);

namespace MyInvoice\Service\Oss;

use MyInvoice\Repository\TaxConstantsRepository;
use Psr\Clock\ClockInterface;

final class OssThresholdService
{
    public const WARN_AT_PCT = 80.0;

    public function __construct(
        private readonly OssThresholdItems $items,
        private readonly TaxConstantsRepository $constants,
        private readonly ClockInterface $clock,
    ) {}

    /** Čl. 59c směrnice 2006/112/ES posuzuje běžný a předchozí kalendářní rok samostatně. */
    public function progress(int $supplierId, int $year, ?bool $ossEnabled = null): array
    {
        $tomorrow = $this->clock->now()->modify('tomorrow')->format('Y-m-d');
        $current = $this->annual($supplierId, $year, $tomorrow);
        $previous = $this->annual($supplierId, $year - 1, $tomorrow);
        $current['previous_year'] = $previous;
        $current['exceeded_in_either_year'] = $current['exceeded'] || $previous['exceeded'];
        if ($previous['exceeded']) {
            $current['warnings'][] = sprintf('Práh byl překročen již v roce %d. Podmínka pro použití prahu v roce %d proto není splněna.', $previous['year'], $year);
        }
        if ($previous['unclassified_rows'] || $previous['unconverted_rows']) {
            $current['warnings'][] = sprintf('Pro posouzení roku %d zkontrolujte také neúplný součet za rok %d.', $year, $previous['year']);
        }
        if ($ossEnabled === false && $current['exceeded_in_either_year']) {
            $current['warnings'][] = 'Režim OSS není zapnutý. Ověřte způsob odvodu DPH ve státě spotřeby.';
        } elseif ($ossEnabled === true && !$current['exceeded_in_either_year'] && $current['total_eur'] > 0
            && !$current['unclassified_rows'] && !$previous['unclassified_rows'] && !$current['unconverted_rows'] && !$previous['unconverted_rows']) {
            $current['warnings'][] = 'Dobrovolná registrace do OSS je možná i pod prahem. Ověřte, že registrace firmy platí.';
        }
        return $current;
    }

    private function annual(int $supplierId, int $year, string $tomorrow): array
    {
        $threshold = $this->constants->ossThresholdEur($year);
        $units = 0;
        $exceededOn = null;
        $unclassified = 0;
        $unconverted = 0;
        $countries = [];
        foreach ($this->items->annualTotals($supplierId, $year, $threshold, $tomorrow) as $r) {
            $countryUnits = (int) $r['units'];
            $units += $countryUnits;
            $unclassified += (int) $r['unclassified'];
            $unconverted += (int) $r['unconverted'];
            if ($r['country'] !== null) {
                $countries[] = ['country' => $r['country'], 'amount_eur' => round($countryUnits / OssThresholdItems::UNITS_PER_EUR, 2)];
            }
            if ($r['exceeded_on'] !== null && ($exceededOn === null || $r['exceeded_on'] < $exceededOn)) {
                $exceededOn = $r['exceeded_on'];
            }
        }
        $total = $units / OssThresholdItems::UNITS_PER_EUR;
        $pct = $threshold > 0 ? $total * 100 / $threshold : 0.0;
        $exceeded = $exceededOn !== null;
        $near = !$exceeded && $pct >= self::WARN_AT_PCT;
        $warnings = [];
        if ($exceeded) {
            $warnings[] = sprintf('Potvrzená plnění překročila dne %s roční práh %s EUR.',
                (new \DateTimeImmutable($exceededOn))->format('j. n. Y'), number_format($threshold, 0, ',', ' '));
        } elseif ($near) {
            $warnings[] = sprintf('Potvrzená plnění dosáhla %s %% ročního prahu %s EUR.',
                number_format($pct, 1, ',', ' '), number_format($threshold, 0, ',', ' '));
        }
        if ($unclassified) {
            $warnings[] = sprintf('K posouzení zbývá %d položek. Do potvrzeného součtu zatím nevstoupily.', $unclassified);
        }
        if ($unconverted) {
            $warnings[] = sprintf('U %d potvrzených položek chybí kurz nebo korunový základ. Součet je neúplný.', $unconverted);
        }
        return [
            'year' => $year, 'threshold_eur' => $threshold, 'total_eur' => round($total, 2), 'pct' => round($pct, 1),
            'exceeded' => $exceeded, 'exceeded_on' => $exceededOn, 'near_threshold' => $near, 'by_country' => $countries,
            'unconverted_rows' => $unconverted, 'unclassified_rows' => $unclassified, 'warnings' => $warnings,
        ];
    }
}
