<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting\Assets;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Accounting\Assets\AssetException;
use MyInvoice\Service\Accounting\Assets\TakenOverDraftActivation;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Hromadné zařazení převzatých karet majetku v konceptu ({@see TakenOverDraftActivation}).
 *
 *   GET  /api/accounting/assets/taken-over-drafts?fiscal_year=YYYY            — náhled (assets READ)
 *   POST /api/accounting/assets/taken-over-drafts/activate {fiscal_year, ids} — zařazení (assets.write,
 *        u karty vyřazené v deníku navíc assets.dispose)
 */
final class TakenOverDraftAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    private const MAX_IDS = 500;

    public function __construct(
        private readonly TakenOverDraftActivation $service,
        private readonly IpMatcher $ipMatcher,
        private readonly LoggerInterface $log,
        private readonly Connection $db,
    ) {}

    public function preview(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $year = $this->year($request->getQueryParams()['fiscal_year'] ?? null);
        if ($year === false) {
            return Json::error($response, 'validation_failed', 'fiscal_year musí být rok.', 422);
        }
        try {
            return Json::ok($response, $this->service->preview($supplierId, $year));
        } catch (\Throwable $e) {
            return $this->serverError($response, $e, 'Náhled zařazení převzatých karet se nepodařilo načíst');
        }
    }

    public function activate(Request $request, Response $response): Response
    {
        if (!$this->requireWrite($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $body = (array) ($request->getParsedBody() ?? []);
        $year = $this->year($body['fiscal_year'] ?? null);
        if ($year === false) {
            return Json::error($response, 'validation_failed', 'fiscal_year musí být rok.', 422);
        }
        $ids = $body['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_IDS
            || array_any($ids, static fn (mixed $id): bool => !is_int($id) && !(is_string($id) && ctype_digit($id)))) {
            return Json::error($response, 'validation_failed', 'ids musí být neprázdný seznam id karet (nejvýš ' . self::MAX_IDS . ').', 422);
        }
        $ids = array_map('intval', $ids);
        try {
            $preview = $this->service->preview($supplierId, $year);
            $disposing = array_any($preview['cards'], static fn (array $c): bool => $c['disposal'] !== null && in_array($c['id'], $ids, true));
            if ($disposing && !$this->requirePermission($request, $response, 'assets.dispose', AccessLevel::WRITE, $err)) return $err;
            return Json::ok($response, $this->service->activate($supplierId, $year, $ids, $this->auditMeta($request)));
        } catch (AssetException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\Throwable $e) {
            return $this->serverError($response, $e, 'Zařazení převzatých karet selhalo');
        }
    }

    private function serverError(Response $response, \Throwable $e, string $logPrefix): Response
    {
        $this->log->error($logPrefix . ': ' . $e->getMessage(), ['exception' => $e]);
        return Json::error($response, 'operation_failed', 'Operaci se nepodařilo dokončit.', 500);
    }

    private function year(mixed $value): int|false|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (int) $value < 1990 || (int) $value > 2100 || (string) (int) $value !== trim((string) $value)) {
            return false;
        }
        return (int) $value;
    }
}
