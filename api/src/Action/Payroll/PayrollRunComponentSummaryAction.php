<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Payroll\Export\PayrollInputXlsxExporter;
use MyInvoice\Service\Payroll\Export\PayrollRunComponentSummaryXlsx;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\Run\PayrollRunComponentSummary;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollRunComponentSummaryAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly PayrollModuleAccess $access,
        private readonly PayrollRunComponentSummary $summary,
        private readonly PayrollRunComponentSummaryXlsx $xlsx,
    ) {}

    /** @param array<string,string> $args */
    public function view(Request $request, Response $response, array $args): Response
    {
        $error = null;
        if (!$this->requirePermission($request, $response, 'payroll', AccessLevel::READ, $error)
            || !$this->requirePayrollEnabled($request, $response, $this->access, $error)
        ) {
            return $error;
        }
        $format = $request->getQueryParams()['format'] ?? 'json';
        if (!in_array($format, ['json', 'xlsx'], true)) {
            return Json::error($response, 'validation_failed', 'Formát souhrnu musí být json nebo xlsx.', 422);
        }
        $runId = (int) ($args['id'] ?? 0);
        $summary = $this->summary->forRun($this->currentSupplierId($request), $runId);
        if ($summary === null) {
            return Json::error($response, 'not_found', 'Mzdový běh neexistuje.', 404);
        }
        if ($format === 'json') {
            return Json::ok($response, $summary);
        }
        if (!$summary['has_result']) {
            return Json::error($response, 'payroll_run_has_no_result', 'Mzdový běh zatím nemá výsledek.', 409);
        }
        $file = 'mzdove-slozky-' . $runId . '-revize-' . $summary['revision_no'] . '.xlsx';
        $response->getBody()->write($this->xlsx->export($summary));

        return $response
            ->withHeader('Content-Type', PayrollInputXlsxExporter::MIME)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $file . '"')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
