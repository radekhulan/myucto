<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Config\Config;

final class StockInstanceAvailability
{
    public static function allows(Config $config): bool
    {
        $host = strtolower((string) parse_url((string) $config->get('app.url', ''), PHP_URL_HOST));
        return $host !== 'eet.myucto.online' && $config->get('myeet.stock_disabled', false) !== true;
    }

    /** API cesta modulu Sklad, kterou instalace bez skladu nevystaví (normalizovaná cesta `/api/...`). */
    public static function isModulePath(string $path): bool
    {
        return preg_match('#^/api/(?:stock|eshop|catalog|public/shoptet/feed|invoices/[0-9]+/(?:stock-documents|source-receipts)|purchase-invoices/[0-9]+/(?:stock-receipts?|stock-(?:return-)?matches|procurement-review))(?:/|$)#D', $path) === 1;
    }
}
