<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Stock\StockAccountingFeatures;
use MyInvoice\Service\Stock\StockCutoffEvidence;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockCutoffEvidenceAction
{
    use AccountingActionSupport;
    use GuardsStockEnabled;

    public function __construct(private readonly Connection $db, private readonly StockCutoffEvidence $evidence) {}

    public function list(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $date = $query['date'] ?? null;
        $lineId = filter_var($query['line_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $invoiceId = isset($query['invoice_id']) ? filter_var($query['invoice_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
        if (!is_string($date) || !IsoDate::isValid($date) || $lineId === false || $invoiceId === false) {
            return Json::error($response, 'validation_failed', 'Zadejte platné datum a řádek výdejky.', 422);
        }
        return $this->run($request, $response, fn (int $tenant): array => $this->evidence->list($tenant, $date, $lineId, $invoiceId));
    }

    public function record(Request $request, Response $response): Response
    {
        return $this->run($request, $response, fn (int $tenant): array => [
            'id' => $this->evidence->record($tenant, (array) $request->getParsedBody(), $this->userId($request)),
        ], true);
    }

    public function remove(Request $request, Response $response, array $args): Response
    {
        $date = ((array) $request->getParsedBody())['date'] ?? null;
        if (!is_string($date) || !IsoDate::isValid($date)) {
            return Json::error($response, 'validation_failed', 'Zadejte platné rozhodné datum.', 422);
        }
        return $this->run($request, $response, function (int $tenant) use ($request, $args, $date): array {
            $this->evidence->remove($tenant, (int) $args['id'], $date, $this->userId($request));
            return ['ok' => true];
        }, true);
    }

    private function run(Request $request, Response $response, callable $work, bool $write = false): Response
    {
        $tenant = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $tenant, $response, $error)
            || !$this->requirePermission($request, $response, 'stock', AccessLevel::READ, $error)
            || !$this->requirePermission($request, $response, 'invoices', AccessLevel::READ, $error)
            || !$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $error)
            || ($write && !$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $error))) {
            return $error;
        }
        if ($request->getAttribute('api.versioned') || RequestAuthorization::isBearerAuth($request) || ($write && $this->userId($request) === null)) {
            return Json::error($response, 'token_write_forbidden', 'Evidence k přelomu období je dostupná v aplikaci.', 403);
        }
        if (!StockAccountingFeatures::enabled($this->db->pdo(), $tenant, 'settlements')) {
            return Json::error($response, 'stock_cutoff_unavailable', 'Sestava vyžaduje zapnuté uzávěrkové případy skladu.', 409);
        }
        try {
            return Json::ok($response, $work($tenant));
        } catch (StockException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus);
        }
    }
}
