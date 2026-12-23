<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting\Reports;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Accounting\Reports\YearEndTaxEstimateService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Odhad do konce roku k výsledovce po účtech (interní, načítá se zvlášť, protože
 * přepočítává náhled DPPO).
 *
 *   GET /api/accounting/reports/statement-accounts/tax-estimate?period_id=&as_of=[&accrual_spread=1][&inventory_valuation=1]
 *
 * `as_of` = den výkazu tabulky výsledovky (stejný význam jako u statement-accounts);
 * s ním odpověď nese můstek od VH k tomu dni k zaúčtovanému VH celého období.
 * `accrual_spread=1` = tabulka je s průběžným rozlišením, můstek začíná VH k datu s ním;
 * `inventory_valuation=1` totéž pro průběžné ocenění zásob.
 */
final class YearEndTaxEstimateAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    public function __construct(
        private readonly YearEndTaxEstimateService $estimates,
        private readonly Connection $db,
        private readonly LoggerInterface $log,
    ) {}

    public function get(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;

        $periodId = (int) ($request->getQueryParams()['period_id'] ?? 0);
        if ($periodId <= 0) {
            return Json::error($response, 'validation_failed', 'period_id je povinný.', 422);
        }

        $asOf = trim((string) ($request->getQueryParams()['as_of'] ?? ''));
        if ($asOf !== '' && !IsoDate::isValid($asOf)) {
            return Json::error($response, 'validation_failed', 'as_of musí být datum (YYYY-MM-DD).', 422);
        }

        $spread = trim((string) ($request->getQueryParams()['accrual_spread'] ?? '0'));
        if (!in_array($spread, ['', '0', '1'], true)) {
            return Json::error($response, 'validation_failed', 'accrual_spread musí být 0 nebo 1.', 422);
        }
        $inventory = trim((string) ($request->getQueryParams()['inventory_valuation'] ?? '0'));
        if (!in_array($inventory, ['', '0', '1'], true)) {
            return Json::error($response, 'validation_failed', 'inventory_valuation musí být 0 nebo 1.', 422);
        }

        try {
            $data = $this->estimates->estimate($supplierId, $periodId, $asOf !== '' ? $asOf : null, $spread === '1', $inventory === '1');
        } catch (ReportException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\Throwable $e) {
            $this->log->error('Odhad daně do konce roku se nepodařilo sestavit: ' . $e->getMessage(), ['exception' => $e]);
            return Json::error($response, 'build_failed', 'Odhad se nepodařilo sestavit.', 500);
        }

        // Důvod, proč daň nejde spočítat, jde v odpovědi 200, ne přes Json::error: přeloží se stejně.
        if (is_string($data['message'] ?? null)) {
            $data['message'] = ErrorCatalog::lookup($data['message'], Locale::current());
        }

        return Json::ok($response, $data);
    }
}
