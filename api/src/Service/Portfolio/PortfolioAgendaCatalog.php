<?php

declare(strict_types=1);

namespace MyInvoice\Service\Portfolio;

final class PortfolioAgendaCatalog
{
    /** Stavy z evidence, které období uzavírají. */
    public const COMPLETED_SOURCES = ['submitted', 'accepted', 'closed', 'posted', 'paid'];

    public const MANUAL_STATUSES = ['waiting', 'in_progress', 'ready', 'submitted', 'done'];

    private const DEFINITIONS = [
        'vat' => ['cadences' => ['monthly', 'quarterly'], 'permission' => 'reports', 'form' => 'dphdp3', 'link' => '/reports/dph'],
        'control_report' => ['cadences' => ['monthly', 'quarterly'], 'permission' => 'reports', 'form' => 'dphkh1', 'link' => '/reports/kh'],
        'summary_report' => ['cadences' => ['monthly', 'quarterly'], 'permission' => 'reports', 'form' => 'dphshv', 'link' => '/reports/shv'],
        'oss' => ['cadences' => ['quarterly'], 'permission' => 'reports', 'form' => 'ossei1', 'link' => '/reports/oss'],
        'accounting' => ['cadences' => ['monthly', 'quarterly', 'yearly'], 'permission' => 'accounting', 'link' => '/accounting/journal'],
        'payroll' => ['cadences' => ['monthly'], 'permission' => 'payroll', 'link' => '/payroll/runs'],
        'jmhz' => ['cadences' => ['monthly'], 'permission' => 'payroll.submissions', 'link' => '/payroll/submissions'],
        'tax_advances' => ['cadences' => ['monthly', 'quarterly', 'yearly'], 'permission' => 'reports', 'link' => '/reports/income-tax'],
        'corporate_tax' => ['cadences' => ['yearly'], 'permission' => 'reports', 'form' => 'dppdp9', 'link' => '/reports/income-tax'],
        'personal_tax' => ['cadences' => ['yearly'], 'permission' => 'reports', 'form' => 'dpfdp7', 'link' => '/reports/income-tax'],
        'social_insurance' => ['cadences' => ['yearly'], 'permission' => 'reports', 'link' => '/reports/income-tax'],
        'health_insurance' => ['cadences' => ['yearly'], 'permission' => 'reports', 'link' => '/reports/income-tax'],
        'payroll_income_tax' => ['cadences' => ['yearly'], 'permission' => 'payroll.submissions', 'form' => 'dpzvd6', 'link' => '/reports/submissions'],
        'withholding_tax' => ['cadences' => ['yearly'], 'permission' => 'payroll.submissions', 'form' => 'dpsvd2', 'link' => '/reports/submissions'],
        'statistics' => ['cadences' => ['monthly', 'quarterly', 'yearly'], 'permission' => 'dashboard.portfolio'],
        'closing' => ['cadences' => ['yearly'], 'permission' => 'accounting', 'link' => '/accounting/periods'],
        'audit' => ['cadences' => ['yearly'], 'permission' => 'accounting'],
    ];

    public static function definitions(): array
    {
        return self::DEFINITIONS;
    }

    public static function get(string $code): ?array
    {
        return self::DEFINITIONS[$code] ?? null;
    }

    public static function months(string $cadence): int
    {
        return match ($cadence) {
            'monthly' => 1,
            'quarterly' => 3,
            'yearly' => 12,
        };
    }
}
