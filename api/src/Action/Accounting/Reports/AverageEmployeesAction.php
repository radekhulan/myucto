<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting\Reports;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Reports\AverageEmployeesService;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Průměrný přepočtený počet zaměstnanců za účetní období (§ 1d odst. 6 ZoÚ): uložený údaj,
 * z čeho se bere, návrh ze mzdové evidence s rozpisem po měsících a vztazích. Rozpis po
 * vztazích (úvazky, rodičovská) vidí jen uživatel s přístupem ke mzdám, ostatním zůstanou
 * měsíční souhrny firmy.
 *
 *   GET /api/accounting/periods/{id}/average-employees — readonly+
 *   PUT /api/accounting/periods/{id}/average-employees — správa období;
 *       body `{avg_employees: number|null}`, null = období vlastní údaj nemá
 */
final class AverageEmployeesAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    private const MAX = 9_999_999.9;

    public function __construct(
        private readonly AverageEmployeesService $employees,
        private readonly AccountingPeriodRepository $periods,
        private readonly IpMatcher $ipMatcher,
        private readonly Connection $db,
    ) {}

    /** @param array{id:string} $args */
    public function get(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $period = $this->periods->findById($supplierId, (int) $args['id']);
        if ($period === null) {
            return Json::error($response, 'not_found', 'Účetní období nenalezeno.', 404);
        }
        return Json::ok($response, $this->payload($request, $supplierId, $period));
    }

    /** @param array{id:string} $args */
    public function update(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireAdmin($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $period = $this->periods->findById($supplierId, (int) $args['id']);
        if ($period === null) {
            return Json::error($response, 'not_found', 'Účetní období nenalezeno.', 404);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        if (!array_key_exists('avg_employees', $body)) {
            return Json::error($response, 'validation_failed', 'avg_employees je povinné (číslo ≥ 0, nebo null).', 422);
        }
        $raw = $body['avg_employees'];
        $value = null;
        if ($raw !== null && $raw !== '') {
            $normalized = is_string($raw) ? str_replace(',', '.', trim($raw)) : $raw;
            if (!is_numeric($normalized) || (float) $normalized < 0 || (float) $normalized > self::MAX) {
                return Json::error($response, 'validation_failed', 'avg_employees musí být číslo od 0 do 9 999 999,9, nebo null.', 422);
            }
            $value = round((float) $normalized, 1);
        }
        $this->employees->setForPeriod($supplierId, (int) $period['id'], $value);
        return Json::ok($response, $this->payload($request, $supplierId, $period));
    }

    /**
     * @param array<string,mixed> $period
     * @return array<string,mixed>
     */
    private function payload(Request $request, int $supplierId, array $period): array
    {
        $resolved = $this->employees->forPeriod($supplierId, $period);
        if ($resolved['suggestion'] !== null) {
            $visible = RequestAuthorization::allows($request, 'payroll', AccessLevel::READ);
            $resolved['suggestion']['employments_hidden'] = !$visible;
            if (!$visible) {
                $resolved['suggestion']['employments'] = [];
            }
        }
        return [
            'period_id' => (int) $period['id'],
            'starts_on' => (string) $period['starts_on'],
            'ends_on' => (string) $period['ends_on'],
        ] + $resolved;
    }
}
