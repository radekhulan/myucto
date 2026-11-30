<?php

declare(strict_types=1);

namespace MyInvoice\Action\Oss;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Oss\OssThresholdItems;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class OssThresholdItemsAction
{
    public function __construct(private readonly OssThresholdItems $items) {}

    public function index(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSessionAuth($request) || !RequestAuthorization::allows($request, 'reports', AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'Nemáte oprávnění.', 403);
        }
        $q = $request->getQueryParams();
        $year = filter_var($q['year'] ?? date('Y'), FILTER_VALIDATE_INT);
        $page = filter_var($q['page'] ?? 1, FILTER_VALIDATE_INT);
        $perPage = filter_var($q['per_page'] ?? 50, FILTER_VALIDATE_INT);
        $status = $q['status'] ?? 'all';
        $other = $q['include_domestic'] ?? '0';
        if ($year < 2019 || $year > 2050 || $page < 1 || $page > 10000000 || $perPage < 1 || $perPage > 100
            || !in_array($status, ['all','unclassified','classified'], true) || !in_array($other, ['0','1'], true)) {
            return Json::error($response, 'validation_failed', 'Neplatné období nebo filtr položek.', 400);
        }
        return Json::ok($response, $this->items->page(SupplierGuard::currentId($request), $year, $page, $perPage, $status, $other === '1'));
    }

    public function classify(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::isSessionAuth($request) || !RequestAuthorization::allows($request, 'reports', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Nemáte oprávnění.', 403);
        }
        $data = (array) $request->getParsedBody();
        $fingerprint = $data['fingerprint'] ?? null;
        $classification = $data['classification'] ?? null;
        $country = $data['destination_country'] ?? null;
        if (!array_key_exists('classification', $data) || !in_array($classification, [null, ...OssThresholdItems::CLASSIFICATIONS], true)
            || !is_string($fingerprint) || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1
            || ($country !== null && (!is_string($country) || preg_match('/^[A-Z]{2}$/D', $country) !== 1))) {
            return Json::error($response, 'validation_failed', 'Neplatné zařazení, stát nebo verze položky.', 400);
        }
        $id = (int) $args['id'];
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER);
        try {
            $this->items->classify(SupplierGuard::currentId($request), $id, (int) $user['id'], $fingerprint, $classification, $country);
        } catch (\OutOfBoundsException $e) {
            return Json::error($response, 'not_found', $e->getMessage(), 404);
        } catch (\DomainException $e) {
            return Json::error($response, 'item_changed', $e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }
        return Json::ok($response, ['invoice_item_id' => $id, 'classification' => $classification]);
    }
}
