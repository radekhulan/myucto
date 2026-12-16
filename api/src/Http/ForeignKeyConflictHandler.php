<?php

declare(strict_types=1);

namespace MyInvoice\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Záchranná síť pro chyby databáze, které jsou ve skutečnosti chybou dat, ne serveru. Uživatel
 * místo holé 500 „Chyba" dostane srozumitelnou odpověď, dotaz i parametry dál zapíše DbErrorLogger
 * (chyba zůstává v logu, aby šla opravit u zdroje). Ostatní chyby databáze jdou výchozím handlerem.
 *
 *  - 1451 mazání, které neošetřilo navázaný záznam: 409,
 *  - 1406 text delší než sloupec (typicky text z cizího zdroje nebo neošetřené pole formuláře): 422
 *    s názvem sloupce. Zkrácení u zdroje dat řeší volající, tady se jen nepadá na 500.
 */
final class ForeignKeyConflictHandler
{
    private const ER_ROW_IS_REFERENCED = 1451;
    private const ER_DATA_TOO_LONG = 1406;

    /** @param callable(ServerRequestInterface, Throwable, bool, bool, bool): ResponseInterface $fallback */
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private $fallback,
    ) {}

    public function __invoke(
        ServerRequestInterface $request,
        Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails,
    ): ResponseInterface {
        $code = $exception instanceof \PDOException ? (int) ($exception->errorInfo[1] ?? 0) : 0;
        if ($code === self::ER_DATA_TOO_LONG) {
            $column = preg_match("/for column '([A-Za-z0-9_]+)'/", (string) ($exception->errorInfo[2] ?? $exception->getMessage()), $m) === 1 ? $m[1] : null;
            return Json::error(
                $this->responses->createResponse(),
                'value_too_long',
                $column !== null
                    ? sprintf('Text v poli „%s“ je delší, než pole dovoluje. Zkraťte ho a uložte znovu.', $column)
                    : 'Některý text je delší, než pole dovoluje. Zkraťte ho a uložte znovu.',
                422,
                $column !== null ? ['field' => $column] : [],
            );
        }
        if ($code !== self::ER_ROW_IS_REFERENCED) {
            return ($this->fallback)($request, $exception, $displayErrorDetails, $logErrors, $logErrorDetails);
        }

        return Json::error(
            $this->responses->createResponse(),
            'referenced_record',
            'Záznam nelze smazat, protože na něj navazují jiná data. Nic se nesmazalo.',
            409,
        );
    }
}
