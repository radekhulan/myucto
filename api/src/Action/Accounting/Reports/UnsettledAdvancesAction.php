<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting\Reports;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Reports\ReportXlsxExporter;
use MyInvoice\Service\Accounting\Reports\UnsettledAdvancesService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Export\CsvWriter;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Nevyúčtované zálohy (vydané proformy a přijaté zálohy bez vyúčtování konečnou fakturou),
 * v podvojném účetnictví i v daňové evidenci. Jen čte.
 *
 *   GET /api/accounting/reports/unsettled-advances?side=issued|received&as_of=&partner_id=&currency=
 *       &min_age=&include_unpaid=0|1&sort=&dir=&page=&per_page=
 *   GET /api/accounting/reports/unsettled-advances/export?…&format=csv|xlsx
 */
final class UnsettledAdvancesAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    public function __construct(
        private readonly UnsettledAdvancesService $service,
        private readonly Connection $db,
        private readonly ReportXlsxExporter $xlsx,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly LoggerInterface $log,
    ) {}

    public function get(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireAccountingMode($this->db, $supplierId, $response, $err)) return $err;
        $q = $request->getQueryParams();
        $filter = $this->filter($q, $response, $err);
        if ($filter === null) return $err;
        $page = (int) ($q['page'] ?? 1);
        $perPage = (int) ($q['per_page'] ?? 100);
        if ($page < 1 || $perPage < 1 || $perPage > UnsettledAdvancesService::MAX_PER_PAGE) {
            return Json::error($response, 'validation_failed',
                'page musí být kladné a per_page 1–' . UnsettledAdvancesService::MAX_PER_PAGE . '.', 422);
        }
        return Json::ok($response, $this->service->build($supplierId, $filter, $page, $perPage));
    }

    public function export(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireAccountingMode($this->db, $supplierId, $response, $err)) return $err;
        $q = $request->getQueryParams();
        $filter = $this->filter($q, $response, $err);
        if ($filter === null) return $err;
        $format = strtolower(trim((string) ($q['format'] ?? '')));
        if (!in_array($format, ['csv', 'xlsx'], true)) {
            return Json::error($response, 'validation_failed', "format musí být 'csv' nebo 'xlsx'.", 422);
        }

        try {
            $data = $this->service->exportData($supplierId, $filter);
            $out = $format === 'xlsx'
                ? $this->xlsx->unsettledAdvances($data)
                : $this->csv($data);
        } catch (\Throwable $e) {
            $this->log->error('Export nevyúčtovaných záloh selhal: ' . $e->getMessage(), ['exception' => $e]);
            return Json::error($response, 'build_failed', 'Sestavu se nepodařilo vytvořit.', 500);
        }

        $this->logger->log('report.accounting_export', $this->userId($request), 'report', null,
            ['report' => 'unsettled_advances', 'side' => $filter['side'], 'format' => $format],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'), $supplierId);

        $response->getBody()->write($out['bytes']);
        return $response
            ->withHeader('Content-Type', $out['mime'])
            ->withHeader('Content-Disposition', 'attachment; filename="' . $out['filename'] . '"')
            ->withHeader('Content-Length', (string) strlen($out['bytes']))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * @param array<string,mixed> $q
     * @return ?array{side:string, as_of:string, partner_id:?int, currency:?string, min_age:?int, include_unpaid:bool, sort:string, dir:string}
     */
    private function filter(array $q, Response $response, ?Response &$err): ?array
    {
        $err = null;
        $side = (string) ($q['side'] ?? UnsettledAdvancesService::SIDE_ISSUED);
        if (!in_array($side, [UnsettledAdvancesService::SIDE_ISSUED, UnsettledAdvancesService::SIDE_RECEIVED], true)) {
            $err = Json::error($response, 'validation_failed', "side musí být 'issued' nebo 'received'.", 422);
            return null;
        }
        $asOf = trim((string) ($q['as_of'] ?? ''));
        if ($asOf === '') {
            $asOf = date('Y-m-d');
        } elseif (!IsoDate::isValid($asOf)) {
            $err = Json::error($response, 'validation_failed', 'as_of musí být platné datum ve tvaru RRRR-MM-DD.', 422);
            return null;
        }
        $partner = $q['partner_id'] ?? null;
        if ($partner !== null && $partner !== '' && (!ctype_digit((string) $partner) || (int) $partner <= 0)) {
            $err = Json::error($response, 'validation_failed', 'partner_id musí být kladné celé číslo.', 422);
            return null;
        }
        $currency = strtoupper(trim((string) ($q['currency'] ?? '')));
        if ($currency !== '' && preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            $err = Json::error($response, 'validation_failed', 'currency musí být třípísmenný kód měny.', 422);
            return null;
        }
        $minAge = $q['min_age'] ?? null;
        if ($minAge !== null && $minAge !== '' && (!ctype_digit((string) $minAge) || (int) $minAge > 36500)) {
            $err = Json::error($response, 'validation_failed', 'min_age musí být 0–36500 dní.', 422);
            return null;
        }
        $sort = (string) ($q['sort'] ?? 'issue_date');
        if (!array_key_exists($sort, UnsettledAdvancesService::SORTS)) {
            $err = Json::error($response, 'validation_failed',
                'sort musí být jedno z: ' . implode(', ', array_keys(UnsettledAdvancesService::SORTS)) . '.', 422);
            return null;
        }
        $dir = strtolower((string) ($q['dir'] ?? 'asc'));
        if (!in_array($dir, ['asc', 'desc'], true)) {
            $err = Json::error($response, 'validation_failed', "dir musí být 'asc' nebo 'desc'.", 422);
            return null;
        }
        return [
            'side'           => $side,
            'as_of'          => $asOf,
            'partner_id'     => $partner !== null && $partner !== '' ? (int) $partner : null,
            'currency'       => $currency !== '' ? $currency : null,
            'min_age'        => $minAge !== null && $minAge !== '' ? (int) $minAge : null,
            'include_unpaid' => in_array(strtolower((string) ($q['include_unpaid'] ?? '0')), ['1', 'true'], true),
            'sort'           => $sort,
            'dir'            => $dir,
        ];
    }

    /**
     * @param array{side:string, as_of:string, items:list<array<string,mixed>>, totals:list<array<string,mixed>>} $data
     * @return array{bytes:string, filename:string, mime:string}
     */
    private function csv(array $data): array
    {
        $num = static fn (?float $v): string => $v === null ? '' : number_format($v, 2, ',', '');
        $issued = $data['side'] === UnsettledAdvancesService::SIDE_ISSUED;
        $header = [
            'Doklad', 'Interní číslo', $issued ? 'Odběratel' : 'Dodavatel', 'VS platby', 'Vystaveno', 'Splatnost', 'Měna',
            'Částka', 'Uhrazeno', 'Datum úhrady', 'Neuhrazeno', 'DDKP', 'Konečné faktury', 'Vyúčtováno', 'Zbývá',
            'Zbývá základ (DDKP)', 'Zbývá DPH (DDKP)', 'Zbývá na zálohovém účtu', 'Zbývá na účtu v Kč', 'Stáří (dny)', 'Stav',
        ];
        $rows = (static function () use ($data, $num): \Generator {
            foreach ($data['items'] as $r) {
                yield [
                    CsvWriter::safe($r['number']), CsvWriter::safe($r['internal_number'] ?? ''), CsvWriter::safe($r['partner_name']),
                    CsvWriter::safe($r['payment_vs'] ?? ''), $r['issue_date'], $r['due_date'], $r['currency'],
                    $num($r['amount']), $num($r['paid']), $r['paid_on'] ?? '', $num($r['unpaid']),
                    CsvWriter::safe(implode(', ', array_column($r['tax_documents'], 'number'))),
                    CsvWriter::safe(implode(', ', array_column($r['finals'], 'number'))),
                    $num($r['drawn']), $num($r['remaining']), $num($r['remaining_base']), $num($r['remaining_vat']),
                    $num($r['remaining_on_account']), $num($r['remaining_czk']), (string) $r['age_days'],
                    UnsettledAdvancesService::stateLabel((string) $r['state']),
                ];
            }
            foreach ($data['totals'] as $t) {
                yield [
                    'Celkem ' . $t['currency'], '', '', '', '', '', $t['currency'],
                    $num($t['amount']), $num($t['paid']), '', $num($t['unpaid']), '', '', $num($t['drawn']), $num($t['remaining']),
                    $num($t['remaining_base']), $num($t['remaining_vat']), $num($t['remaining_on_account']), $num($t['remaining_czk']), '', '',
                ];
            }
        })();
        return [
            'bytes'    => CsvWriter::build($header, $rows),
            'filename' => UnsettledAdvancesService::exportFilename($data['side'], $data['as_of']) . '.csv',
            'mime'     => 'text/csv; charset=UTF-8',
        ];
    }
}
