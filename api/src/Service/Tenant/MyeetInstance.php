<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tenant;

use MyInvoice\Infrastructure\Config\Config;

/**
 * Je tahle instalace MyEET? Rozhoduje konfigurace instance (`myeet.sale_managed`:
 * licence firem prodává a spravuje MyEET), produkční host `eet.myucto.online` je jen
 * doplňková pojistka pro případ chybějící konfigurace. Sandbox MyEET běží na jiném
 * hostu, a proto se nesmí rozpoznávat jen podle hostu.
 */
final class MyeetInstance
{
    public const PRODUCTION_HOST = 'eet.myucto.online';

    public static function is(Config $config): bool
    {
        $host = rtrim(strtolower((string) parse_url((string) $config->get('app.url', ''), PHP_URL_HOST)), '.');

        return $host === self::PRODUCTION_HOST || $config->get('myeet.sale_managed', false) === true;
    }
}
