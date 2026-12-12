<?php

declare(strict_types=1);

namespace MyInvoice\Service\Portfolio;

use DateTimeImmutable;

final class PortfolioAgendaDefaults
{
    public static function forAgenda(array $profile, array $facts, int $supplierId, string $code, int $year, array $states): array
    {
        $suggestions = [];
        foreach ($states as $start => $values) {
            foreach ($values as $cadence => $state) {
                if ($state['manual_status'] !== null || $state['note'] !== null || $state['deadline_override'] !== null) {
                    self::propose($suggestions, $start, $cadence, 'saved_period');
                }
            }
        }

        foreach (array_keys($facts['filings'][$supplierId][$code] ?? []) as $bucket) {
            [$cadence, $index] = explode(':', $bucket, 2);
            if (in_array($cadence, PortfolioAgendaCatalog::get($code)['cadences'], true)) {
                $month = $cadence === 'quarterly' ? ((int) $index - 1) * 3 + 1 : (int) $index;
                if ($month >= 1 && $month <= 12) {
                    self::propose($suggestions, self::start($year, $month), $cadence, 'filing');
                }
            }
        }

        foreach (array_keys($facts[$code][$supplierId] ?? []) as $date) {
            $month = match ($code) {
                'accounting' => $date,
                'payroll', 'jmhz', 'tax_advances' => (int) substr($date, 5, 2),
                default => null,
            };
            if ($month !== null) {
                self::propose($suggestions, self::start($year, $month), 'monthly', $code === 'accounting' ? 'accounting' : $code);
            }
        }
        if ($code === 'closing' && isset($facts['closing'][$supplierId])) {
            self::propose($suggestions, self::start($year, 1), 'yearly', 'closing');
        }
        if (($profile['iso2'] ?? null) === 'CZ') {
            self::fromProfile($suggestions, $profile, $code, $year);
        }
        ksort($suggestions);
        return $suggestions;
    }

    public static function end(string $start, string $cadence): string
    {
        return (new DateTimeImmutable($start))->modify('+' . PortfolioAgendaCatalog::months($cadence) . ' months -1 day')->format('Y-m-d');
    }

    private static function start(int $year, int $month): string
    {
        return sprintf('%04d-%02d-01', $year, $month);
    }

    private static function propose(array &$suggestions, string $start, string $cadence, string $reason): void
    {
        $end = self::end($start, $cadence);
        foreach ($suggestions as $otherStart => $other) {
            if ($otherStart <= $end && $other['end'] >= $start) {
                if ($otherStart === $start && $other['cadence'] === $cadence && $other['default_reason'] === 'saved_period') {
                    $suggestions[$otherStart]['default_reason'] = $reason;
                }
                return;
            }
        }
        $suggestions[$start] = [
            'effective_from' => $start, 'enabled' => true, 'cadence' => $cadence, 'end' => $end,
            'reminder_days' => 7, 'default_deadline_days' => null, 'row_version' => 0, 'default_reason' => $reason,
        ];
    }

    private static function fromProfile(array &$suggestions, array $profile, string $code, int $year): void
    {
        $startOfYear = self::start($year, 1);
        $taxpayer = $profile['taxpayer_type'];
        if ($code === 'corporate_tax' && $taxpayer === 'po') {
            self::propose($suggestions, $startOfYear, 'yearly', 'corporate_tax');
        }
        if ($code === 'personal_tax' && $taxpayer === 'fo' && $profile['flat_tax_band'] === 'none') {
            self::propose($suggestions, $startOfYear, 'yearly', 'personal_tax');
        }
        $accountingHistory = $profile['accounting_history'] ?? [];
        $accountingFallback = $accountingHistory === [] ? $profile['accounting_mode'] : '';
        if ($code === 'closing' && self::settingAt($accountingHistory, $accountingFallback, self::end($startOfYear, 'yearly')) === 'double_entry') {
            self::propose($suggestions, $startOfYear, 'yearly', 'double_entry');
        }
        if ($code === 'accounting') {
            for ($month = 1; $month <= 12; ++$month) {
                $start = self::start($year, $month);
                if (self::settingAt($accountingHistory, $accountingFallback, $start) === 'double_entry') {
                    self::propose($suggestions, $start, 'monthly', 'double_entry');
                }
            }
        }
        if ($code === 'oss' && ($profile['oss_enabled'] || $profile['oss_valid_to'])) {
            for ($month = 1; $month <= 12; $month += 3) {
                $start = self::start($year, $month);
                if (($profile['oss_valid_from'] === null || $profile['oss_valid_from'] <= self::end($start, 'quarterly'))
                    && ($profile['oss_valid_to'] === null || $profile['oss_valid_to'] >= $start)) {
                    self::propose($suggestions, $start, 'quarterly', 'oss');
                }
            }
        }
        if (in_array($code, ['vat', 'control_report'], true)) {
            $cadence = $code === 'control_report' && $taxpayer === 'po' ? 'monthly' : $profile['vat_period'];
            if ($cadence === null || ($code === 'control_report' && $taxpayer === null && $cadence === 'quarterly')) {
                return;
            }
            for ($month = 1; $month <= 12; $month += PortfolioAgendaCatalog::months($cadence)) {
                $start = self::start($year, $month);
                $end = self::end($start, $cadence);
                $history = $profile['vat_history'] ?? [];
                $payer = self::settingAt($history, $history === [] && (bool) $profile['is_vat_payer'], $start);
                foreach ($history as $date => $registered) {
                    $payer = $payer || ($date > $start && $date <= $end && $registered);
                }
                if ($payer) {
                    self::propose($suggestions, $start, $cadence, $code === 'control_report' && $taxpayer === 'po' ? 'corporate_vat' : 'vat');
                }
            }
        }
    }

    private static function settingAt(array $history, bool|string $fallback, string $date): bool|string
    {
        foreach ($history as $effective => $value) {
            if ($effective > $date) {
                break;
            }
            $fallback = $value;
        }
        return $fallback;
    }
}
