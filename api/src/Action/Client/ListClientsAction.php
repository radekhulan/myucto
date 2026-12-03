<?php

declare(strict_types=1);

namespace MyInvoice\Action\Client;

use MyInvoice\Http\EntityTagInput;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\EntityTagRepository;
use MyInvoice\Repository\TagTarget;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Repository\StockPriceLevelRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ListClientsAction
{
    public function __construct(
        private readonly ClientRepository $repo,
        private readonly Config $config,
        private readonly StockPriceLevelRepository $priceLevels,
        private readonly EntityTagRepository $tags,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $role = (string) ($q['role'] ?? 'all');
        if (!in_array($role, ['all', 'customers', 'vendors'], true)) {
            $role = 'all';
        }
        $filters = [
            'q'                   => isset($q['q']) ? trim((string) $q['q']) : '',
            'archived'            => !empty($q['filter']['archived']),
            'role'                => $role,
            'expense_category_id' => isset($q['expense_category_id']) ? (int) $q['expense_category_id'] : 0,
            'supplier_id'         => (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0),
        ];
        // Cenová hladina (1833): 0 = bez hladiny („Default"), jinak id hladiny firmy.
        if (isset($q['price_level']) && $q['price_level'] !== '') {
            $raw = is_scalar($q['price_level']) ? (string) $q['price_level'] : '';
            $levelId = ctype_digit($raw) ? (int) $raw : -1;
            if ($levelId < 0 || ($levelId > 0 && $this->priceLevels->find($filters['supplier_id'], $levelId) === null)) {
                return Json::error($response, 'invalid_price_level', 'Cenová hladina nepatří této firmě.', 422);
            }
            $filters['price_level'] = $levelId;
        }
        // Interní štítky: filtr `tag_ids` (průnik, `none` = bez štítku), `include_tags=1`
        // doplní štítky do řádků (sloupec Štítky). Fulltext `q` hledá i v názvu štítku.
        $tagIds = $q['tag_ids'] ?? '';
        if ($error = EntityTagInput::rejectInvalidFilter($request, $response, $tagIds)) {
            return $error;
        }
        $includeTags = ($q['include_tags'] ?? null) === '1';
        if ($error = EntityTagInput::rejectInvalidInclude($request, $response, $q['include_tags'] ?? null)) {
            return $error;
        }
        $filters['tag_ids'] = $tagIds;
        $filters['search_tags'] = !RequestAuthorization::isClientType($request);

        $page = max(1, (int) ($q['page'] ?? 1));
        $default = (int) $this->config->get('pagination.clients_per_page', 50);
        $perPage = min(200, max(5, (int) ($q['per_page'] ?? $default)));
        $sort = (string) ($q['sort'] ?? 'name');

        $result = $this->repo->list($filters, $page, $perPage, $sort);
        if ($includeTags) {
            $result['data'] = $this->tags->attach(TagTarget::Client, $filters['supplier_id'], $result['data']);
        }
        return Json::ok($response, $result);
    }
}
