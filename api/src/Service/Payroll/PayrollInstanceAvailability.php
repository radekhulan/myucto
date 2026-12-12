<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

use MyInvoice\Infrastructure\Config\Config;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollInstanceAvailability
{
    public const REQUEST_ATTRIBUTE = 'payroll.instance_available';

    public static function allows(Config $config): bool
    {
        $host = strtolower((string) parse_url((string) $config->get('app.url', ''), PHP_URL_HOST));
        return $host !== 'eet.myucto.online' && $config->get('myeet.payroll_disabled', false) !== true;
    }

    public static function allowsRequest(Request $request): bool
    {
        return $request->getAttribute(self::REQUEST_ATTRIBUTE) !== false;
    }
}
