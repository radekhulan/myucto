<?php

declare(strict_types=1);

namespace MyInvoice\Action\Tax\Return;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Tax\Return\TaxReturnBusy;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * Souběžná změna podkladů přiznání (daňové konstanty, zápisy, jiné přiznání firmy) končí v MariaDB
 * chybou 1020, 1205 nebo 1213 a odvoláním transakce. Neuložilo se nic a akci stačí zopakovat, proto 409.
 * Přiznání se na serveru nezměnilo: formulář po tomto kódu nesmí zahodit rozepsané údaje novým načtením.
 */
final class TaxReturnBusyResponse
{
    public static function from(Response $response, \Throwable $failure): ?Response
    {
        return TransactionFailure::lockConflict($failure) ? Json::error($response, TaxReturnBusy::CODE, TaxReturnBusy::MESSAGE, 409) : null;
    }
}
