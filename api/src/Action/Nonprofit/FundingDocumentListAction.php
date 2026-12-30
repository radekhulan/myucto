<?php

declare(strict_types=1);

namespace MyInvoice\Action\Nonprofit;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Accounting\Reports\ReportXlsxExporter;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Soupiska dokladů zdroje financování v XLSX (#356). Interní routy jako zbytek modulu (jen přihlášená
 * relace, ApiScopeMiddleware), právo jako u soupisky z Deníku: `accounting` READ.
 */
final class FundingDocumentListAction
{
    use AccountingActionSupport;

    public function __construct(
        private readonly FundingDocumentListService $service,
        private readonly ReportXlsxExporter $xlsx,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly LoggerInterface $log,
    ) {}

    /** GET /api/accounting/periods/{id}/funding-work/sources/{sid}/document-list */
    public function work(Request $request, Response $response, array $args): Response
    {
        $source = (int) $args['sid'];
        return $this->download($request, $response, ['basis' => 'work'], $source, 'soupiska-dokladu-zdroj-' . $source . '.xlsx',
            fn(int $supplier, ?string $by): array => $this->service->work($supplier, (int) $args['id'], $source, $by));
    }

    /** GET /api/accounting/nonprofit-funding/document-list?source_key=… */
    public function confirmed(Request $request, Response $response): Response
    {
        $key = $request->getQueryParams()['source_key'] ?? null;
        if (!is_string($key) || $key === '') {
            return Json::error($response, 'validation_failed', 'Chybí identifikátor zdroje.', 422);
        }
        // Klíč zdroje je omezený na znaky bezpečné v názvu souboru až na dvojtečku.
        return $this->download($request, $response, ['basis' => 'confirmed', 'source_key' => $key], null, 'soupiska-dokladu-' . preg_replace('/[^A-Za-z0-9_.-]/', '-', $key) . '.xlsx',
            fn(int $supplier, ?string $by): array => $this->service->confirmed($supplier, $key, $by));
    }

    /**
     * @param array<string,string> $audit co se exportovalo, do záznamu aktivity
     * @param callable(int,?string):array<string,mixed> $build
     */
    private function download(Request $request, Response $response, array $audit, ?int $sourceId, string $filename, callable $build): Response
    {
        if (!$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $error)) return $error;
        $supplierId = $this->currentSupplierId($request);
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        try {
            $out = $this->xlsx->journalDocumentList($build($supplierId, trim((string) ($user['name'] ?? '')) ?: null));
        } catch (FundingWorkException|NonprofitTaxAssessmentException|ReportException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\Throwable $e) {
            $this->log->error('Soupisku dokladů zdroje se nepodařilo sestavit: ' . $e->getMessage(), ['exception' => $e]);
            return Json::error($response, 'build_failed', 'Soupisku se nepodařilo vytvořit.', 500);
        }
        $this->logger->log('report.accounting_export', $this->userId($request), 'report', $sourceId,
            ['report' => 'nonprofit_funding_document_list'] + $audit + ['format' => 'xlsx'],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $supplierId);

        $response->getBody()->write($out['bytes']);
        return $response
            ->withHeader('Content-Type', $out['mime'])
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Content-Length', (string) strlen($out['bytes']))
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
