<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Http\GuardsDocumentLock;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException;
use MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceLink;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Vazba přijatého daňového dokladu k platbě (DDKP) na uhrazenou zálohu z detailu DDKP,
 * bez úpravy celého dokladu (zaúčtovaný DDKP by editor přeúčtoval).
 *
 *   GET    /api/purchase-invoices/{id}/tax-document-advance  zálohy téhož dodavatele a měny s návrhem
 *   POST   /api/purchase-invoices/{id}/tax-document-advance  {advance_id} naváže
 *   DELETE /api/purchase-invoices/{id}/tax-document-advance  zruší vazbu
 *
 * Kontroly a dopady vazby jsou v {@see PurchaseTaxDocumentAdvanceLink}: vazba nemění zápis
 * DDKP ani DPH, proto ji nezastaví zaúčtování DDKP, podané ani uzavřené období (stejně jako
 * u vydaných). Klientovi zamčený doklad mění jen účetní ({@see GuardsDocumentLock}).
 */
final class TaxDocumentAdvanceAction
{
    use GuardsDocumentLock;

    public function __construct(
        private readonly PurchaseInvoiceRepository $repo,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly DocumentLockService $locks,
        private readonly Connection $db,
    ) {}

    public function candidates(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $existing = $this->taxDocument($supplierId, (int) ($args['id'] ?? 0));
        if ($existing === null) {
            return Json::error($response, 'not_found', 'Daňový doklad k platbě nenalezen.', 404);
        }
        return Json::ok($response, [
            'candidates' => (new PurchaseTaxDocumentAdvanceLink($this->db))->candidates($supplierId, (int) $existing['id']),
        ]);
    }

    public function link(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $existing = $this->taxDocument($supplierId, (int) ($args['id'] ?? 0));
        if ($existing === null) {
            return Json::error($response, 'not_found', 'Daňový doklad k platbě nenalezen.', 404);
        }
        $id = (int) $existing['id'];
        if ($deny = $this->denyIfLocked($request, $response, $this->locks->forPurchaseInvoice($existing), 'purchase_invoice', $id, clientOnly: true)) {
            return $deny;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $advanceId = is_numeric($body['advance_id'] ?? null) ? (int) $body['advance_id'] : 0;
        if ($advanceId <= 0) {
            return Json::error($response, 'invalid_advance', 'Chybí advance_id.', 400);
        }
        try {
            (new PurchaseTaxDocumentAdvanceLink($this->db))->link($supplierId, $id, $advanceId);
        } catch (PurchaseAdvanceLinkException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->status);
        }
        $this->log($request, 'purchase_invoice.tax_document_advance_linked', $id, ['advance_id' => $advanceId]);
        return Json::ok($response, $this->repo->find($id, $supplierId));
    }

    public function unlink(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $existing = $this->taxDocument($supplierId, (int) ($args['id'] ?? 0));
        if ($existing === null) {
            return Json::error($response, 'not_found', 'Daňový doklad k platbě nenalezen.', 404);
        }
        $id = (int) $existing['id'];
        if ($deny = $this->denyIfLocked($request, $response, $this->locks->forPurchaseInvoice($existing), 'purchase_invoice', $id, clientOnly: true)) {
            return $deny;
        }
        try {
            $advanceId = (new PurchaseTaxDocumentAdvanceLink($this->db))->unlink($supplierId, $id);
        } catch (PurchaseAdvanceLinkException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->status);
        }
        $this->log($request, 'purchase_invoice.tax_document_advance_unlinked', $id, ['advance_id' => $advanceId]);
        return Json::ok($response, $this->repo->find($id, $supplierId));
    }

    /** @return array<string,mixed>|null */
    private function taxDocument(int $supplierId, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $existing = $this->repo->find($id, $supplierId);
        return $existing !== null && ($existing['document_kind'] ?? '') === 'tax_document' ? $existing : null;
    }

    /** @param array<string,mixed> $payload */
    private function log(Request $request, string $action, int $id, array $payload): void
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $this->logger->log($action, isset($user['id']) ? (int) $user['id'] : null, 'purchase_invoice', $id, $payload,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'),
            SupplierGuard::currentId($request));
    }
}
