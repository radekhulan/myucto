<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tenant;

use MyInvoice\Infrastructure\Config\Config;

final class CrossSupplierCopyPolicy
{
    public static function allows(Config $config): bool
    {
        $host = strtolower((string) parse_url((string) $config->get('app.url', ''), PHP_URL_HOST));
        return $host !== 'eet.myucto.online' && $config->get('myeet.isolate_companies', false) !== true;
    }
}
