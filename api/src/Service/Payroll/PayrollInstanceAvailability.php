<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\License\CommercialFeatureAccess;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollInstanceAvailability
{
    public const REQUEST_ATTRIBUTE = 'payroll.instance_available';

    public static function allows(Config $config): bool
    {
        $host = strtolower((string) parse_url((string) $config->get('app.url', ''), PHP_URL_HOST));
        return $host !== 'eet.myucto.online' && $config->get('myeet.payroll_disabled', false) !== true;
    }

    /** API cesta modulu Mzdy, kterou instalace bez mezd nevystaví (normalizovaná cesta `/api/...`). */
    public static function isModulePath(string $path): bool
    {
        return CommercialFeatureAccess::restrictsPayrollPath($path)
            || preg_match('#^/api/(?:accounting/(?:reports/payroll-sheet|payroll-posting-imports)|public/payroll-document|admin/diagnostics/payroll-archive|license/payroll)(?:/|$)#D', $path) === 1;
    }

    public static function allowsRequest(Request $request): bool
    {
        return $request->getAttribute(self::REQUEST_ATTRIBUTE) !== false;
    }
}
