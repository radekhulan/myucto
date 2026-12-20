<?php

declare(strict_types=1);

namespace MyInvoice\Service\Portfolio;

use DateTimeImmutable;
use MyInvoice\Service\Payroll\Deadline\PayrollTaxStatementDeadlinePolicy;
use MyInvoice\Service\Payroll\Submission\PayrollStatutoryAgendaCatalog;

final class PortfolioAgendaDefaults
{
    /** Důvody, u kterých evidence určuje i konec agendy (registrace, režim účetnictví, pracovní poměr). */
    private const VALIDITY_REASONS = ['vat', 'corporate_vat', 'oss', 'double_entry', 'employment'];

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

        $advanceCadence = $code === 'tax_advances' ? self::advanceCadence(array_keys($facts[$code][$supplierId] ?? [])) : 'monthly';
        foreach (array_keys($facts[$code][$supplierId] ?? []) as $date) {
            $month = match ($code) {
                'accounting' => $date,
                'payroll', 'jmhz', 'tax_advances' => (int) substr($date, 5, 2),
                default => null,
            };
            if ($month !== null) {
                $month -= ($month - 1) % PortfolioAgendaCatalog::months($advanceCadence);
                self::propose($suggestions, self::start($year, $month), $advanceCadence, $code === 'accounting' ? 'accounting' : $code);
            }
        }
        if (in_array($code, ['payroll', 'jmhz'], true)) {
            foreach (array_keys($facts['employments'][$supplierId] ?? []) as $month) {
                $start = self::start($year, $month);
                if ($code === 'payroll' || $start >= PayrollStatutoryAgendaCatalog::JMHZ_FROM) {
                    self::propose($suggestions, $start, 'monthly', 'employment');
                }
            }
        }
        if ($code === 'payroll_income_tax' && isset($facts['payroll_statements'][$supplierId]['payroll'])) {
            self::propose($suggestions, self::start($year, 1), 'yearly', 'payroll_statement');
        }
        if ($code === 'withholding_tax' && isset($facts['payroll_statements'][$supplierId]['withholding'])) {
            self::propose($suggestions, self::start($year, 1), 'yearly', 'withholding');
        }
        if ($code === 'summary_report' && isset($facts['summary_history'][$supplierId])) {
            $cadence = $facts['summary_history'][$supplierId];
            for ($month = 1; $month <= 12; $month += PortfolioAgendaCatalog::months($cadence)) {
                self::propose($suggestions, self::start($year, $month), $cadence, 'summary_history');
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

    /**
     * Převede návrhy jednoho roku na verze uloženého pravidla (Nastavit automaticky).
     * Verze začíná prvním navrženým obdobím a mění se se změnou periodicity. Kde evidence
     * určuje i konec agendy (zrušení registrace DPH, konec OSS, konec pracovního poměru),
     * přidá vypnutou verzi od prvního nenavrženého období. Vyúčtování daně ze závislé
     * činnosti a srážkové daně se po posledním roce, za který se podává, vypne.
     *
     * @return list<array{effective_from:string,enabled:bool,cadence:string,reason:string}>
     */
    public static function ruleVersions(array $suggestions, string $code, int $year): array
    {
        ksort($suggestions);
        $validity = array_intersect(array_column($suggestions, 'default_reason'), self::VALIDITY_REASONS) !== [];
        $versions = [];
        $cadence = null;
        $previousEnd = null;
        $stopped = false;
        foreach ($suggestions as $start => $suggestion) {
            $gap = $previousEnd !== null && $start > self::nextDay($previousEnd);
            if ($cadence !== null && $gap && $validity) {
                $versions[] = ['effective_from' => self::nextDay($previousEnd), 'enabled' => false, 'cadence' => $cadence, 'reason' => 'validity_ended'];
                $cadence = null;
            }
            if ($cadence !== null && $suggestion['cadence'] !== $cadence && !self::aligned($start, $cadence)) {
                $stopped = true;
                break;
            }
            if ($cadence !== $suggestion['cadence']) {
                $versions[] = ['effective_from' => $start, 'enabled' => true, 'cadence' => $suggestion['cadence'], 'reason' => $suggestion['default_reason']];
                $cadence = $suggestion['cadence'];
            }
            $previousEnd = $suggestion['end'];
        }
        if ($stopped) {
            return $versions;
        }
        if ($cadence !== null && $validity && $previousEnd < self::end(self::start($year, 1), 'yearly')) {
            $versions[] = ['effective_from' => self::nextDay($previousEnd), 'enabled' => false, 'cadence' => $cadence, 'reason' => 'validity_ended'];
        } elseif ($cadence !== null && in_array($code, ['payroll_income_tax', 'withholding_tax'], true)
            && !PayrollTaxStatementDeadlinePolicy::statementRequiredForYear($year + 1)) {
            $versions[] = ['effective_from' => self::start($year + 1, 1), 'enabled' => false, 'cadence' => $cadence, 'reason' => 'statement_abolished'];
        }
        return $versions;
    }

    public static function end(string $start, string $cadence): string
    {
        return (new DateTimeImmutable($start))->modify('+' . PortfolioAgendaCatalog::months($cadence) . ' months -1 day')->format('Y-m-d');
    }

    /**
     * Periodicita záloh podle splatností v roce: pololetní a roční zálohy sleduje jedno roční
     * období, čtvrtletní čtvrtletí, častější měsíce.
     */
    private static function advanceCadence(array $dueDates): string
    {
        $months = count(array_unique(array_map(static fn (string $date): string => substr($date, 0, 7), $dueDates)));
        return match (true) {
            $months > 4 => 'monthly',
            $months > 2 => 'quarterly',
            default => 'yearly',
        };
    }

    private static function nextDay(string $date): string
    {
        return (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }

    public static function aligned(string $date, string $cadence): bool
    {
        return substr($date, 8, 2) === '01' && ((int) substr($date, 5, 2) - 1) % PortfolioAgendaCatalog::months($cadence) === 0;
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
        if (in_array($code, ['social_insurance', 'health_insurance'], true) && $taxpayer === 'fo' && $profile['flat_tax_band'] === 'none') {
            self::propose($suggestions, $startOfYear, 'yearly', 'self_employed');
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
