<?php

declare(strict_types=1);

namespace MyInvoice\Http;

use MyInvoice\Repository\EntityTagRepository;
use MyInvoice\Security\RequestAuthorization;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Vynechané pole zachová přiřazení při částečném zápisu i u klientské role. */
final class EntityTagInput
{
    public static function rejectInvalid(Request $request, Response $response, array $body): ?Response
    {
        if (!array_key_exists('tags', $body)) return null;
        if (RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Štítky jsou interní.', 403);
        }
        if (!EntityTagRepository::validNames($body['tags'])) {
            $message = 'Zadejte nejvýše 64 neprázdných štítků po nejvýše 64 znacích.';
            return Json::error($response, 'validation_failed', $message, 400, ['fields' => ['tags' => [$message]]]);
        }
        return null;
    }

    /**
     * Filtr seznamu podle štítků (`''`, `none` nebo ID oddělená čárkou).
     * Vrací chybovou odpověď, nebo null pro platný filtr.
     */
    public static function rejectInvalidFilter(Request $request, Response $response, mixed $filter): ?Response
    {
        if (!EntityTagRepository::validFilter($filter)) {
            return Json::error($response, 'validation_failed', 'Neplatný filtr štítků.', 422);
        }
        if ($filter !== '' && RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Štítky jsou interní.', 403);
        }
        return null;
    }

    /** `include_tags=1` v seznamu; klientská role štítky nevidí. */
    public static function rejectInvalidInclude(Request $request, Response $response, mixed $include): ?Response
    {
        if ($include === '1' && RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Štítky jsou interní.', 403);
        }
        return null;
    }
}
