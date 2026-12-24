<?php

declare(strict_types=1);

namespace MyInvoice\Action\Tax\Return;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * Souběžná změna podkladů přiznání (daňové konstanty, zápisy, jiné přiznání firmy) končí v MariaDB
 * chybou 1020, 1205 nebo 1213 a odvoláním transakce. Neuložilo se nic a akci stačí zopakovat, proto 409.
 * Přiznání se na serveru nezměnilo: formulář po tomto kódu nesmí zahodit rozepsané údaje novým načtením.
 */
final class TaxReturnBusyResponse
{
    public const CODE = 'tax_return_busy';

    public const MESSAGE = 'Podklady přiznání právě mění jiná operace, akce se proto neprovedla. Zkuste ji za chvíli znovu.';

    public static function from(Response $response, \Throwable $failure): ?Response
    {
        return TransactionFailure::lockConflict($failure) ? Json::error($response, self::CODE, self::MESSAGE, 409) : null;
    }
}
