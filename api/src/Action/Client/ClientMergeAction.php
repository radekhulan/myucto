<?php

declare(strict_types=1);

namespace MyInvoice\Action\Client;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Client\ClientMergeException;
use MyInvoice\Service\Client\ClientMergeService;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Sloučení duplicitní karty partnera do karty `{id}`, která zůstává:
 *
 *   GET  /api/clients/{id}/merge-preview?source_id=…   náhled (počty vazeb, doplněné údaje, překážky)
 *   POST /api/clients/{id}/merge                       { source_id }
 *
 * Obě karty musí patřit aktuální firmě. Zdrojová karta se archivuje a označí, do které
 * karty byla sloučena ({@see ClientMergeService}).
 */
final class ClientMergeAction
{
    public function __construct(
        private readonly ClientMergeService $merge,
        private readonly IpMatcher $ipMatcher,
    ) {}

    /** @param array<string,string> $args */
    public function preview(Request $request, Response $response, array $args): Response
    {
        $sourceId = (int) ($request->getQueryParams()['source_id'] ?? 0);
        try {
            $plan = $this->merge->preview(SupplierGuard::currentId($request), $sourceId, (int) ($args['id'] ?? 0));
        } catch (ClientMergeException $e) {
            return self::error($response, $e);
        }
        if (!RequestAuthorization::canMergeClients($request)) {
            $plan['conflicts'][] = ['code' => 'forbidden', 'message' => 'Ke sloučení karet nemáte oprávnění.', 'params' => []];
            $plan['can_merge'] = false;
        }

        return Json::ok($response, $plan);
    }

    /** @param array<string,string> $args */
    public function merge(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::canMergeClients($request)) {
            return Json::error($response, 'forbidden', 'Ke sloučení karet nemáte oprávnění.', 403);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        try {
            $plan = $this->merge->merge(
                SupplierGuard::currentId($request),
                (int) ($body['source_id'] ?? 0),
                (int) ($args['id'] ?? 0),
                isset($user['id']) ? (int) $user['id'] : null,
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                $request->getHeaderLine('User-Agent'),
            );
        } catch (ClientMergeException $e) {
            return self::error($response, $e);
        }

        return Json::ok($response, [
            'ok'         => true,
            'target_id'  => $plan['target']['id'],
            'source_id'  => $plan['source']['id'],
            'references' => $plan['references'],
            'total'      => $plan['total'],
            'fill'       => array_keys($plan['fill']),
        ]);
    }

    private static function error(Response $response, ClientMergeException $e): Response
    {
        $extra = $e->conflicts !== [] ? ['conflicts' => $e->conflicts] : [];

        return Json::error($response, $e->errorCode, $e->getMessage(), $e->status, $extra);
    }
}
