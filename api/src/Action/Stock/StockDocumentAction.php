<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\StockDocumentRepository;
use MyInvoice\Repository\StockLandedCostRepository;
use MyInvoice\Repository\WarehouseRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Pdf\StockDocumentPdfRenderer;
use MyInvoice\Service\Stock\StockAccountingFeatures;
use MyInvoice\Service\Stock\StockAccountingMethod;
use MyInvoice\Service\Stock\StockDocumentService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockReceiptService;
use MyInvoice\Service\Stock\StockValuation;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Skladové doklady PRI/VYD/PRE — REST API (Epic SKLAD, vzor CashDocumentAction).
 *
 *   GET    /api/stock/documents             — stránkovaný seznam (filtry)
 *   POST   /api/stock/documents             — nový draft
 *   GET    /api/stock/documents/{id}        — detail vč. řádků
 *   PUT    /api/stock/documents/{id}        — úprava draftu
 *   DELETE /api/stock/documents/{id}        — smazání draftu
 *   POST   /api/stock/documents/{id}/post   — zaúčtování draftu
 *   POST   /api/stock/documents/{id}/reverse— storno (protidoklad v původní ceně)
 *   GET    /api/stock/documents/{id}/pdf    — tisk dokladu (PDF)
 */
final class StockDocumentAction
{
    use AccountingActionSupport;
    use GuardsStockEnabled;

    private const MAX_PER_PAGE = 500;

    public function __construct(
        private readonly Connection $db,
        private readonly StockDocumentService $service,
        private readonly StockDocumentRepository $docs,
        private readonly WarehouseRepository $warehouses,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly StockDocumentPdfRenderer $pdfRenderer,
        private readonly StockLandedCostRepository $landedCosts,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $q = $request->getQueryParams();
        $filters = [];
        foreach (['doc_type', 'status', 'origin', 'q', 'from', 'to'] as $key) {
            if (isset($q[$key]) && $q[$key] !== '') {
                $filters[$key] = (string) $q[$key];
            }
        }
        if (!empty($q['warehouse_id'])) {
            $filters['warehouse_id'] = (int) $q['warehouse_id'];
        }
        $limit  = max(1, min(self::MAX_PER_PAGE, (int) ($q['limit'] ?? 100)));
        $offset = max(0, (int) ($q['offset'] ?? 0));
        $filters['limit']  = $limit;
        $filters['offset'] = $offset;

        $rows = $this->docs->list($supplierId, $filters);
        $total = $rows !== [] ? (int) $rows[0]['total_rows'] : 0;
        foreach ($rows as &$r) {
            unset($r['total_rows']);
        }
        unset($r);

        return Json::ok($response, ['items' => $rows, 'total' => $total, 'limit' => $limit, 'offset' => $offset]);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $doc = $this->docs->findWithLines($supplierId, (int) $args['id']);
        if ($doc === null) {
            return Json::error($response, 'not_found', 'Skladový doklad nenalezen.', 404);
        }
        if ($doc['doc_type'] === 'receipt') {
            $doc['sales_invoices'] = $this->docs->salesInvoicesOfReceipt(
                $supplierId,
                (int) $args['id'],
                RequestAuthorization::allows($request, 'invoices', AccessLevel::READ),
            );
            $doc['landed_costs'] = $this->landedCosts->listForDocument($supplierId, (int) $args['id']);
            $doc['landed_costs_revision'] = (int) $doc['landed_costs_revision'];
            $doc['can_update_landed_costs'] = $this->allowsLandedCostUpdate($request)
                && $this->service->canUpdateBookLandedCosts($supplierId, $doc);
            if ($doc['can_update_landed_costs'] && StockAccountingMethod::isA($this->db->pdo(), $supplierId, $doc['doc_date'])
                && StockAccountingFeatures::enabled($this->db->pdo(), $supplierId, 'settlements')
                && RequestAuthorization::allows($request, 'accounting.journal.post', AccessLevel::WRITE)) {
                $doc['dated_costs_enabled'] = true;
            }
            $doc['landed_costs_locked_reason'] = $doc['can_update_landed_costs']
                ? null
                : $this->service->bookLandedCostsLockedReason($supplierId, $doc);
        }
        return Json::ok($response, $this->visibleDocument($request, $doc));
    }

    public function create(Request $request, Response $response): Response
    {
        if (!$this->requireWrite($request, $response, $err)) {
            return $err;
        }
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        try {
            $stockA = StockAccountingMethod::isA($this->db->pdo(), $supplierId, (string) ($body['doc_date'] ?? ''));
            if (($body['origin'] ?? 'manual') !== 'manual' && $stockA) {
                return Json::error($response, 'stock_origin_invalid', 'Ve způsobu A vytvořte navázaný doklad přímo ze zdrojové agendy.', 422);
            }
            if ($stockA && ($body['doc_type'] ?? '') === 'receipt') {
                if (!empty($body['landed_costs'])) {
                    if (!$this->requirePermission($request, $response, 'purchase_invoices', AccessLevel::READ, $err)) {
                        return $err;
                    }
                } else {
                    foreach (is_array($body['lines'] ?? null) ? $body['lines'] : [] as $line) {
                        if (is_numeric($line['extra_cost'] ?? null) && (float) $line['extra_cost'] > 0) {
                            throw new StockException('stock_landed_cost_source',
                                'U vedlejšího nákladu způsobu A vyberte přijatou fakturu i její položku.', 422);
                        }
                    }
                }
            }
            $this->guardCardWriteOptions($request, $supplierId, $body);
            // Ruční zadání: hlídá desetinná místa množství podle jednotky karty (2036).
            $result = $this->service->create($supplierId, $body, $this->userId($request), checkUnitDecimals: true);
            $this->log($request, 'stock.document_created', (int) $result['id'], ['doc_type' => $result['doc_type'] ?? null]);
            return Json::ok($response, $this->visibleDocument($request, $result), 201);
        } catch (\Throwable $e) {
            return $this->mapStockError($response, $e);
        }
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireWrite($request, $response, $err)) {
            return $err;
        }
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $id = (int) $args['id'];
        $body = (array) ($request->getParsedBody() ?? []);
        try {
            $current = $this->docs->findWithLines($supplierId, $id);
            $stockA = $current !== null && StockAccountingMethod::isA(
                $this->db->pdo(), $supplierId, (string) ($body['doc_date'] ?? $current['doc_date']),
            );
            if ($stockA && array_key_exists('landed_costs', $body)
                && !$this->requirePermission($request, $response, 'purchase_invoices', AccessLevel::READ, $err)) {
                return $err;
            }
            if ($current !== null && ($stockA || StockAccountingMethod::isA($this->db->pdo(), $supplierId, (string) $current['doc_date']))) {
                foreach (['origin', 'invoice_id', 'stock_take_id', 'purchase_invoice_id', 'purchase_order_id'] as $key) {
                    if (array_key_exists($key, $body) && (string) $body[$key] !== (string) ($current[$key] ?? '')) {
                        return Json::error($response, 'stock_origin_invalid', 'Vazbu na zdrojový doklad nelze ve způsobu A změnit.', 422);
                    }
                }
            }
            $this->guardCardWriteOptions($request, $supplierId, $body, $id);
            $result = $this->service->updateDraft($supplierId, $id, $body, $this->userId($request), checkUnitDecimals: true);
            $this->log($request, 'stock.document_updated', $id, []);
            return Json::ok($response, $this->visibleDocument($request, $result));
        } catch (\Throwable $e) {
            return $this->mapStockError($response, $e);
        }
    }

    public function previewLandedCosts(Request $request, Response $response, array $args): Response
    {
        return $this->handleLandedCosts($request, $response, $args, true);
    }

    public function updateLandedCosts(Request $request, Response $response, array $args): Response
    {
        return $this->handleLandedCosts($request, $response, $args, false);
    }

    private function handleLandedCosts(Request $request, Response $response, array $args, bool $preview): Response
    {
        if (!$this->allowsLandedCostUpdate($request)) {
            return Json::error($response, 'fifo_landed_costs_forbidden', 'K úpravě vedlejších nákladů je potřeba plný zápis a oprávnění ke skladovým dokladům i účetnictví.', 403);
        }
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $costs = $body['landed_costs'] ?? null;
        if (!is_array($costs) || !array_is_list($costs)) {
            return Json::error($response, 'fifo_landed_costs_invalid', 'Zadejte seznam vedlejších nákladů.', 422);
        }
        $correctionDate = ($body['correction_date'] ?? '') === '' ? null : $body['correction_date'];
        if (!\MyInvoice\Http\IsoDate::isValidOptional($correctionDate)) {
            return Json::error($response, 'stock.error.invalid_document', 'Zkontrolujte datum vypořádání.', 422);
        }
        $expectedRevision = $body['expected_revision'] ?? null;
        if (!is_int($expectedRevision) || $expectedRevision < 0) {
            return Json::error($response, 'fifo_landed_costs_version_required', 'Načtěte aktuální doklad před uložením nákladů.', 422);
        }
        try {
            $document = $this->docs->find($supplierId, (int) $args['id']);
            if ($document !== null && StockAccountingMethod::isA($this->db->pdo(), $supplierId, $document['doc_date'])
                && !$this->requirePermission($request, $response, 'purchase_invoices', AccessLevel::READ, $err)) {
                return $err;
            }
            if ($document !== null && StockAccountingMethod::isA($this->db->pdo(), $supplierId, $document['doc_date'])
                && !$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $err)) {
                return $err;
            }
            if ($preview) {
                return Json::ok($response, $this->service->previewBookLandedCosts(
                    $supplierId, (int) $args['id'], $costs, $this->userId($request), $expectedRevision, $correctionDate,
                ));
            }
            $impact = $body['expected_impact'] ?? null;
            if ($impact !== null && (!is_string($impact) || preg_match('/^[a-f0-9]{64}$/D', $impact) !== 1)) {
                return Json::error($response, 'stock_impact_changed', 'Znovu zobrazte náhled dopadu.', 422);
            }
            $doc = $this->service->updateBookLandedCosts($supplierId, (int) $args['id'], $costs, $this->userId($request), $expectedRevision, $impact, correctionDate: $correctionDate);
            return Json::ok($response, $this->visibleDocument($request, $doc));
        } catch (\Throwable $e) {
            return $this->mapStockError($response, $e);
        }
    }

    private function visibleDocument(Request $request, array $document): array
    {
        if (RequestAuthorization::allows($request, 'accounting', AccessLevel::READ)) {
            return $document;
        }
        foreach ($document['lines'] ?? [] as $index => $line) {
            unset($document['lines'][$index]['accounting_posting_plan']);
        }
        foreach (['original', 'reversal'] as $side) {
            if (isset($document[$side])) {
                $document[$side] = $this->visibleDocument($request, $document[$side]);
            }
        }
        return $document;
    }

    /**
     * Ve způsobu A zapisuje zaúčtování a storno skladového dokladu do deníku. API token
     * ho smí vyvolat jen ve firmě, která zapnula napojení způsobu A pro integrace.
     */
    private function allowsTokenJournalWrite(Request $request, int $supplierId, int $id, Response $response, ?Response &$err): bool
    {
        if (RequestAuthorization::actsAsSession($request)) {
            return true;
        }
        $document = $this->docs->find($supplierId, $id);
        if ($document === null
            || !StockAccountingMethod::isA($this->db->pdo(), $supplierId, (string) $document['doc_date'])
            || StockAccountingFeatures::enabled($this->db->pdo(), $supplierId, 'integrations')) {
            return true;
        }
        $err = Json::error($response, 'token_write_forbidden',
            'Skladový doklad způsobu A se zapisuje do deníku. Přes API token ho lze zaúčtovat nebo stornovat jen se zapnutým napojením způsobu A pro integrace.', 403);
        return false;
    }

    private function allowsLandedCostUpdate(Request $request): bool
    {
        return RequestAuthorization::actsAsSession($request)
            && RequestAuthorization::allows($request, 'stock.documents.write', AccessLevel::WRITE)
            && RequestAuthorization::allows($request, 'accounting', AccessLevel::WRITE);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireWrite($request, $response, $err)) {
            return $err;
        }
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $id = (int) $args['id'];
        try {
            $this->service->deleteDraft($supplierId, $id, $this->userId($request));
            $this->log($request, 'stock.document_deleted', $id, []);
            return Json::ok($response, ['deleted' => true]);
        } catch (\Throwable $e) {
            return $this->mapStockError($response, $e);
        }
    }

    public function post(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireWrite($request, $response, $err)) {
            return $err;
        }
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $id = (int) $args['id'];
        if (!$this->allowsTokenJournalWrite($request, $supplierId, $id, $response, $err)) {
            return $err;
        }
        try {
            $result = $this->service->post(
                $supplierId,
                $id,
                $this->userId($request),
                RequestAuthorization::allows($request, 'stock.items.write', AccessLevel::WRITE),
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                $request->getHeaderLine('User-Agent'),
            );
            $this->log($request, 'stock.document_posted', $id, ['doc_number' => $result['doc_number'] ?? null]);
            return Json::ok($response, $this->visibleDocument($request, $result));
        } catch (\Throwable $e) {
            return $this->mapStockError($response, $e);
        }
    }

    /**
     * Volby zapisující na kartu smí nastavit jen ten, kdo smí upravovat karty. Bez práva lze u konceptu
     * jen ponechat tu, kterou řádek už má se stejným řádkem faktury a stejnou kartou, nebo ji zrušit.
     *
     * @param array<string,mixed> $body
     */
    private function guardCardWriteOptions(Request $request, int $supplierId, array $body, ?int $draftId = null): void
    {
        if (RequestAuthorization::allows($request, 'stock.items.write', AccessLevel::WRITE)) {
            return;
        }
        $lines = is_array($body['lines'] ?? null) ? $body['lines'] : [];
        $key = static fn (array $l): string => (int) ($l['purchase_invoice_item_id'] ?? 0) . '/' . (int) ($l['stock_item_id'] ?? 0);
        $current = null;
        foreach (StockDocumentService::CARD_WRITE_OPTIONS as $option) {
            $chosen = array_filter($lines, static fn (mixed $l): bool => is_array($l) && ($l[$option] ?? false) === true);
            if ($chosen === []) {
                continue;
            }
            $current ??= $draftId === null ? [] : ($this->docs->findWithLines($supplierId, $draftId)['lines'] ?? []);
            $kept = array_map($key, array_filter($current, static fn (array $l): bool => $l[$option] === true));
            foreach ($chosen as $line) {
                if (!in_array($key($line), $kept, true)) {
                    throw new StockException('card_write_forbidden', StockReceiptService::CARD_WRITE_FORBIDDEN, 403);
                }
            }
        }
    }

    public function reverse(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireWrite($request, $response, $err)) {
            return $err;
        }
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $id = (int) $args['id'];
        if (!$this->allowsTokenJournalWrite($request, $supplierId, $id, $response, $err)) {
            return $err;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        try {
            $result = $this->service->reverse($supplierId, $id, [
                'reason' => (string) ($body['reason'] ?? ''),
            ], $this->userId($request));
            $this->log($request, 'stock.document_reversed', $id, [
                'reversal_id' => $result['reversal']['id'] ?? null,
            ]);
            return Json::ok($response, $this->visibleDocument($request, $result));
        } catch (\Throwable $e) {
            return $this->mapStockError($response, $e);
        }
    }

    /** PDF tisk skladového dokladu (PRI/VYD/PRE). */
    public function pdf(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        $id = (int) $args['id'];
        $doc = $this->docs->findWithLines($supplierId, $id);
        if ($doc === null) {
            return Json::error($response, 'not_found', 'Skladový doklad nenalezen.', 404);
        }

        $warehouse   = $this->warehouses->find($supplierId, (int) $doc['warehouse_id']);
        $warehouseTo = $doc['warehouse_to_id'] !== null
            ? $this->warehouses->find($supplierId, (int) $doc['warehouse_to_id'])
            : null;

        $stmt = $this->db->pdo()->prepare(
            'SELECT company_name, street, city, zip, ic, dic FROM supplier WHERE id = ?'
        );
        $stmt->execute([$supplierId]);
        $supplier = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];

        $totalValueC = 0;
        foreach ($doc['lines'] ?? [] as $line) {
            $totalValueC += StockValuation::valueToC((string) ($line['value_total'] ?? '0'));
        }

        $data = [
            'document'     => $doc,
            'warehouse'    => $warehouse,
            'warehouse_to' => $warehouseTo,
            'supplier'     => $supplier,
            'total_value'  => StockValuation::cToDecimal($totalValueC),
        ];

        try {
            $bytes = $this->pdfRenderer->render($data);
        } catch (\Throwable $e) {
            return $this->mapStockError($response, $e);
        }

        $prefixes = ['receipt' => 'PRI', 'issue' => 'VYD', 'transfer' => 'PRE'];
        $prefix   = $prefixes[(string) ($doc['doc_type'] ?? '')] ?? 'SKL';
        $filename = $prefix . '-' . (string) ($doc['doc_number'] ?? $id) . '.pdf';
        $filename = str_replace(['/', '\\', ' '], '-', $filename);

        $response->getBody()->write($bytes);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="' . $filename . '"')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** Výdejky/vratky k FV (Epic SKLAD §7.3 Detail FV) — GET /api/invoices/{id}/stock-documents. */
    public function forInvoice(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        return Json::ok($response, $this->docs->listByInvoice($supplierId, (int) $args['id']));
    }

    /** Příjemky, ze kterých faktura vznikla — GET /api/invoices/{id}/source-receipts. */
    public function sourceReceipts(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) {
            return $err;
        }
        return Json::ok($response, $this->docs->receiptsOfSalesInvoice($supplierId, (int) $args['id']));
    }

    private function log(Request $request, string $action, int $id, array $payload): void
    {
        $this->logger->log(
            $action,
            $this->userId($request),
            'stock_document',
            $id,
            $payload,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            $this->currentSupplierId($request),
        );
    }

    private function mapStockError(Response $response, \Throwable $e): Response
    {
        if ($e instanceof StockException) {
            return Json::error($response, 'stock.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus, ['items' => $e->details]);
        }
        throw $e;
    }
}
