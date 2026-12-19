<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\InvoiceItemDescriptionRepository;
use MyInvoice\Security\RequestAuthorization;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /api/invoices/item-descriptions?q=…&limit=10
 *
 * Našeptávač popisu položky v editoru vystavené faktury: dříve použité popisy firmy
 * (issue #446). Firma ho zapíná volbou `invoice_item_description_suggest`, bez ní
 * vrací prázdný seznam. Klientská role popisy cizích dokladů firmy nevidí.
 */
final class InvoiceItemDescriptionSuggestAction
{
    public function __construct(
        private readonly InvoiceItemDescriptionRepository $descriptions,
        private readonly Connection $db,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Popisy položek jsou interní.', 403);
        }
        $params = $request->getQueryParams();
        $query = $params['q'] ?? '';
        if (!is_string($query) || mb_strlen($query) > InvoiceItemDescriptionRepository::MAX_QUERY_LENGTH) {
            return Json::error($response, 'validation_failed', 'Neplatný hledaný text.', 422);
        }
        $limit = $params['limit'] ?? 10;
        if ((!is_string($limit) && !is_int($limit)) || filter_var($limit, FILTER_VALIDATE_INT) === false) {
            return Json::error($response, 'validation_failed', 'Neplatný počet výsledků.', 422);
        }
        $supplierId = SupplierGuard::currentId($request);
        if (!$this->enabled($supplierId)) {
            return Json::ok($response, []);
        }
        return Json::ok($response, array_map(
            static fn (string $description): array => ['description' => $description],
            $this->descriptions->suggest($supplierId, $query, (int) $limit),
        ));
    }

    private function enabled(int $supplierId): bool
    {
        if ($supplierId <= 0 || !$this->db->hasColumn('supplier', 'invoice_item_description_suggest')) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare('SELECT invoice_item_description_suggest FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        return (int) $stmt->fetchColumn() === 1;
    }
}
