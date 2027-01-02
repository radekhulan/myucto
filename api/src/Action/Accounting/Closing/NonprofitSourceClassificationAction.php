<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting\Closing;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Tax\Nonprofit\NonprofitSourceClassificationService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Hromadné doplnění členění podkladů daňového posouzení (J6) neziskové organizace.
 *
 *   GET  /api/accounting/periods/{periodId}/nonprofit-tax/source-classification          — dřívější rozhodnutí období
 *   POST /api/accounting/periods/{periodId}/nonprofit-tax/source-classification/preview  — náhled plánu (nic nezapisuje)
 *   POST /api/accounting/periods/{periodId}/nonprofit-tax/source-classification          — provedení potvrzeného náhledu
 *
 * Mění dimenze zaúčtovaných řádků, proto jen přihlášená relace s právem zápisu do účetnictví
 * (stejně jako úprava dimenzí zápisu); API token ne.
 */
final class NonprofitSourceClassificationAction
{
    use AccountingActionSupport;

    public function __construct(
        private readonly NonprofitSourceClassificationService $classification,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly Connection $db,
    ) {}

    public function list(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, false, function (int $supplierId) use ($args): array {
            $stmt = $this->db->pdo()->prepare('SELECT b.id, b.filter, b.assignments, b.reason, b.result, b.created_at, u.name AS created_by_name
                FROM nonprofit_source_classification_batches b LEFT JOIN users u ON u.id = b.created_by
                WHERE b.supplier_id = ? AND b.period_id = ? ORDER BY b.id DESC LIMIT 50');
            $stmt->execute([$supplierId, (int) $args['periodId']]);
            $rows = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                foreach (['filter', 'assignments', 'result'] as $key) $row[$key] = $row[$key] === null ? null : json_decode((string) $row[$key], true, 32, JSON_THROW_ON_ERROR);
                $row['id'] = (int) $row['id'];
                $rows[] = $row;
            }
            return ['items' => $rows];
        });
    }

    public function preview(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, true, fn (int $supplierId): array => $this->classification->preview(
            $supplierId, (int) $args['periodId'], (array) ($request->getParsedBody() ?? [])));
    }

    public function apply(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, true, function (int $supplierId) use ($request, $args): array {
            $body = (array) ($request->getParsedBody() ?? []);
            if (($body['confirm'] ?? false) !== true) {
                throw new NonprofitTaxAssessmentException('nonprofit_source_classification_confirm', 'Rozhodnutí je potřeba výslovně potvrdit.', 422);
            }
            $periodId = (int) $args['periodId'];
            $result = $this->classification->apply($supplierId, $periodId, $body, (string) ($body['plan_hash'] ?? ''),
                (string) ($body['reason'] ?? ''), $this->userId($request));
            $this->logger->log('nonprofit_tax.source_classification', $this->userId($request), 'accounting_period', $periodId, [
                'batch_id' => $result['batch_id'], 'filter' => $body['filter'] ?? null, 'values' => $body['values'] ?? null,
                'apply_rules' => (bool) ($body['apply_rules'] ?? false), 'mode' => (string) ($body['mode'] ?? 'values'),
                'kind_from' => $body['kind_from'] ?? null, 'suggest_regime' => !empty($body['suggest_regime']), 'keep_existing' => !empty($body['keep_existing']), 'changed_lines' => $result['changed_lines'],
                'documented_assignments' => $result['documented_assignments'], 'skipped_lines' => $result['skipped_lines'],
            ], $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $supplierId);
            return $result;
        });
    }

    private function run(Request $request, Response $response, bool $write, callable $work): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::error($response, 'nonprofit_tax_session_only', 'Hromadné členění podkladů vyžaduje přihlášenou relaci.', 403);
        }
        if (!($write ? $this->requireWrite($request, $response, $error)
            : $this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $error))) return $error;
        try {
            return Json::ok($response, $work($this->currentSupplierId($request)))->withHeader('Cache-Control', 'private, no-store');
        } catch (NonprofitTaxAssessmentException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus);
        } catch (\InvalidArgumentException) {
            return Json::error($response, 'invalid_input', 'Požadavek na hromadné členění není platný.', 400);
        }
    }
}
