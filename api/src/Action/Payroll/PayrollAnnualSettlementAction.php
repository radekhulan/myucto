<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\Payroll\PayrollAnnualSettlementConflictException;
use MyInvoice\Repository\Payroll\PayrollAnnualSettlementRepository;
use MyInvoice\Repository\Payroll\PayrollDocumentRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementAnnualClaims;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementClaimsService;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementFilingObligation;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementLateDeclaration;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementPriorEmployers;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementRequest;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementRequestStatus;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementStatute;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementUnavailableException;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualTaxSettlementService;
use MyInvoice\Service\Payroll\PayrollHistoricalPeriodService;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Roční zúčtování záloh a daňového zvýhodnění (§ 38ch ZDP).
 *
 * Čtyři operace: přehled roku, evidence žádosti, náhled výsledku a jeho
 * provedení. Náhled je oddělený od provedení schválně — provedení je právní
 * úkon plátce daně a nesmí se stát jen tím, že se někdo podívá.
 */
final class PayrollAnnualSettlementAction
{
    use PayrollActionSupport;

    private const BULK_MAX_IDS = 1000;

    public function __construct(
        private readonly AnnualTaxSettlementService $settlements,
        private readonly PayrollAnnualSettlementRepository $repository,
        private readonly PayrollModuleAccess $moduleAccess,
        private readonly ActivityLogger $activity,
        private readonly IpMatcher $ipMatcher,
        private readonly PayrollHistoricalPeriodService $historicalPeriods,
        private readonly AnnualSettlementClaimsService $annualClaims,
        private readonly PayrollDocumentRepository $documents,
    ) {}

    /** @param array<string,string> $args */
    public function list(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, AccessLevel::READ, $error)) {
            return $error;
        }
        $year = self::year($args);
        if ($year === null) {
            return self::invalid($response);
        }
        $supplierId = $this->currentSupplierId($request);
        $query = $request->getQueryParams();
        // Strop je tvrdý, ne jen výchozí — z URL ho zvednout nejde.
        $limit = max(1, min(
            PayrollAnnualSettlementRepository::LIST_MAX_LIMIT,
            (int) ($query['limit'] ?? PayrollAnnualSettlementRepository::LIST_DEFAULT_LIMIT),
        ));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        $search = is_string($query['search'] ?? null) ? trim($query['search']) : '';
        $state = is_string($query['state'] ?? null) ? trim($query['state']) : 'all';
        $employeeIds = self::employeeIdsFilter($query['employees'] ?? null);
        if ($employeeIds === null) {
            return self::invalid($response);
        }
        try {
            $page = $this->repository->listForYear(
                $supplierId,
                $year,
                $limit,
                $offset,
                $search,
                $state,
                $employeeIds,
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error(
                $response,
                'validation_failed',
                $exception->getMessage(),
                422,
            );
        }

        return Json::ok($response, [
            'tax_year' => $year,
            'request_deadline' =>
                AnnualSettlementStatute::requestDeadline($year)->format('Y-m-d'),
            'settlement_deadline' =>
                AnnualSettlementStatute::settlementDeadline($year)->format('Y-m-d'),
            'payout_period' =>
                AnnualSettlementStatute::payoutPeriodStart($year)->format('Y-m'),
            'payout_threshold_minor' =>
                AnnualSettlementStatute::PAYOUT_THRESHOLD_MINOR_UNITS,
            'items' => $page['items'],
            'total' => $page['total'],
            'limit' => $limit,
            'offset' => $offset,
            'search' => $search,
            'state' => $state,
            'employees' => $employeeIds,
            // První měsíc mezd v MyÚčtu: rok před ním zúčtoval předchozí
            // program a stránka ho nemá nabízet jako výchozí.
            'payroll_start_period' => $this->historicalPeriods->startPeriod($supplierId),
        ]);
    }

    /** @param array<string,string> $args */
    public function preview(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, AccessLevel::READ, $error)) {
            return $error;
        }
        $year = self::year($args);
        $employeeId = (int) ($args['employeeId'] ?? 0);
        if ($year === null || $employeeId <= 0) {
            return self::invalid($response);
        }
        try {
            $preview = $this->settlements->preview(
                $this->currentSupplierId($request),
                $employeeId,
                $year,
            );
        } catch (AnnualSettlementUnavailableException $exception) {
            return Json::error(
                $response,
                'annual_settlement_unavailable',
                $exception->getMessage(),
                422,
            );
        } catch (\DomainException|\InvalidArgumentException $exception) {
            return Json::error(
                $response,
                'validation_failed',
                $exception->getMessage(),
                422,
            );
        }

        $revisionId = (int) ($preview['already_settled']['annual_revision_id'] ?? 0);
        $document = $revisionId > 0
            ? $this->documents->findSettlementArtifact($this->currentSupplierId($request), $revisionId, $employeeId, $year)
            : null;

        return Json::ok($response, [
            'tax_year' => $year,
            'employee_id' => $employeeId,
            'request' => $preview['request'],
            'result' => $preview['result']->jsonSerialize(),
            'credit_rows' => $preview['credit_rows'],
            'child_rows' => $preview['child_rows'],
            'certificates' => $preview['certificates'],
            'annual_claims' => $preview['annual_claims'],
            'already_settled' => $preview['already_settled'],
            'document' => $document === null ? null : self::publicDocument($document),
        ]);
    }

    /**
     * Zápis potvrzení od předchozích plátců daně (§ 38ch odst. 3).
     *
     * Pod `payroll.approve`, ne pod `payroll.documents`. Ta čísla jdou přímo do
     * úhrnu, ze kterého vychází přeplatek — kdo je smí zadat, ten fakticky
     * rozhoduje o penězích, stejně jako ten, kdo zúčtování provede. Volněji by
     * to znamenalo, že zúčtování sice schvaluje jeden člověk, ale podklad pro
     * jeho výsledek může beze stopy změnit kdokoli s právem na tisk.
     *
     * @param array<string,string> $args
     */
    public function saveCertificates(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response, 'Tento endpoint je dostupný pouze z přihlášené webové session.');
        }
        if (!$this->approvalGuard($request, $response, AccessLevel::WRITE, $error)) {
            return $error;
        }
        $year = self::year($args);
        $employeeId = (int) ($args['employeeId'] ?? 0);
        $userId = $this->userId($request);
        if ($year === null || $employeeId <= 0 || $userId === null) {
            return self::invalid($response);
        }
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $rows = $body['certificates'] ?? null;
        if (!is_array($rows)) {
            return self::invalid($response);
        }
        $clean = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                return self::invalid($response);
            }
            $clean[] = $row;
        }
        $supplierId = $this->currentSupplierId($request);

        try {
            $saved = $this->settlements->saveCertificates(
                $supplierId,
                $employeeId,
                $year,
                $clean,
                $userId,
            );
        } catch (PayrollAnnualSettlementConflictException $exception) {
            return Json::error($response, 'row_version_conflict', $exception->getMessage(), 409);
        } catch (\DomainException|\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        }

        $this->activity->log(
            'payroll.annual_settlement_certificates_saved',
            $userId,
            'payroll_employee',
            $employeeId,
            ['tax_year' => $year, 'count' => count($saved)],
            $this->ipMatcher->clientIpFromRequest(self::serverParams($request)),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );

        return Json::ok($response, [
            'tax_year' => $year,
            'employee_id' => $employeeId,
            'certificates' => $saved,
        ]);
    }

    /**
     * Zápis ročně uplatňovaných položek (§ 38h odst. 6) — celá sada za rok.
     *
     * Pod `payroll.approve` ze stejného důvodu jako potvrzení: částky jdou přímo
     * do základu daně, ze kterého vychází přeplatek.
     *
     * @param array<string,string> $args
     */
    public function saveAnnualClaims(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response, 'Tento endpoint je dostupný pouze z přihlášené webové session.');
        }
        if (!$this->approvalGuard($request, $response, AccessLevel::WRITE, $error)) {
            return $error;
        }
        $year = self::year($args);
        $employeeId = (int) ($args['employeeId'] ?? 0);
        $userId = $this->userId($request);
        if ($year === null || $employeeId <= 0 || $userId === null) {
            return self::invalid($response);
        }
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $deductions = $body['deductions'] ?? [];
        $spouse = $body['spouse'] ?? null;
        $preschool = $body['preschool'] ?? [];
        if (!is_array($deductions)
            || ($spouse !== null && !is_array($spouse))
            || !is_array($preschool)
        ) {
            return self::invalid($response);
        }
        $supplierId = $this->currentSupplierId($request);

        try {
            $saved = $this->annualClaims->save(
                $supplierId,
                $employeeId,
                $year,
                array_values($deductions),
                $spouse,
                $userId,
                array_values($preschool),
            );
        } catch (\DomainException|\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        }

        $this->activity->log(
            'payroll.annual_settlement_claims_saved',
            $userId,
            'payroll_employee',
            $employeeId,
            [
                'tax_year' => $year,
                'deductions' => count($saved['deductions']),
                'spouse' => $saved['spouse'] !== null,
                'preschool' => count($saved['preschool']),
            ],
            $this->ipMatcher->clientIpFromRequest(self::serverParams($request)),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );

        return Json::ok($response, [
            'tax_year' => $year,
            'employee_id' => $employeeId,
            'deductions' => $saved['deductions'],
            'spouse' => $saved['spouse'],
            'preschool' => $saved['preschool'],
        ]);
    }

    /** @param array<string,string> $args */
    public function saveRequest(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response, 'Tento endpoint je dostupný pouze z přihlášené webové session.');
        }
        if (!$this->guard($request, $response, AccessLevel::WRITE, $error)) {
            return $error;
        }
        $year = self::year($args);
        $employeeId = (int) ($args['employeeId'] ?? 0);
        if ($year === null || $employeeId <= 0) {
            return self::invalid($response);
        }
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $status = AnnualSettlementRequestStatus::tryFrom(
            (string) ($body['request_status'] ?? ''),
        );
        $prior = AnnualSettlementPriorEmployers::tryFrom(
            (string) ($body['prior_employers'] ?? ''),
        );
        $filing = AnnualSettlementFilingObligation::tryFrom(
            (string) ($body['filing_obligation'] ?? ''),
        );
        $claims = AnnualSettlementAnnualClaims::tryFrom(
            (string) ($body['annual_claims'] ?? ''),
        );
        if ($status === null || $prior === null || $filing === null || $claims === null) {
            return self::invalid($response);
        }

        $caregiverStatus = (string) ($body['other_household_caregiver_status'] ?? 'unknown');
        try {
            ['rows' => $caregivers, 'warnings' => $caregiverWarnings] = self::caregivers(
                $caregiverStatus,
                $body['other_household_caregivers'] ?? [],
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error(
                $response,
                'validation_failed',
                $exception->getMessage(),
                422,
            );
        }

        // Sestavením domény se vynutí tytéž podmínky, jaké hlídají CHECK
        // constrainty — validace tak žije jednou, ne zvlášť v akci a v databázi.
        try {
            $candidate = new AnnualSettlementRequest(
                $year,
                $status,
                self::date($body['requested_on'] ?? null),
                self::text($body['request_evidence_reference'] ?? null),
                $prior,
                self::date($body['prior_documents_received_on'] ?? null),
                $filing,
                self::text($body['filing_obligation_reason'] ?? null),
                $claims,
                self::text($body['annual_claims_note'] ?? null),
                self::text($body['note'] ?? null),
                lateDeclaration: AnnualSettlementLateDeclaration::fromInput(
                    self::date($body['late_declaration_signed_on'] ?? null),
                    self::text($body['late_declaration_months_mask'] ?? null),
                    self::text($body['late_declaration_evidence_reference'] ?? null),
                ),
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error(
                $response,
                'validation_failed',
                $exception->getMessage(),
                422,
            );
        }

        $expectedRowVersion = isset($body['row_version'])
            ? (int) $body['row_version']
            : null;
        try {
            $saved = $this->repository->saveRequest(
                $this->currentSupplierId($request),
                $employeeId,
                $year,
                [
                    'request_status' => $candidate->status->value,
                    'requested_on' => $candidate->requestedOn?->format('Y-m-d'),
                    'request_evidence_reference' => $candidate->requestEvidenceReference,
                    'prior_employers' => $candidate->priorEmployers->value,
                    'prior_documents_received_on' =>
                        $candidate->priorDocumentsReceivedOn?->format('Y-m-d'),
                    'filing_obligation' => $candidate->filingObligation->value,
                    'filing_obligation_reason' => $candidate->filingObligationReason,
                    'annual_claims' => $candidate->annualClaims->value,
                    'annual_claims_note' => $candidate->annualClaimsNote,
                    'other_household_caregiver_status' => $caregiverStatus,
                    'other_household_caregivers' => $caregivers,
                    'note' => $candidate->note,
                    ...array_intersect_key($candidate->toArray(), $body, [
                        'late_declaration_signed_on' => true,
                        'late_declaration_months_mask' => true,
                        'late_declaration_evidence_reference' => true,
                    ]),
                ],
                $expectedRowVersion,
                $this->userId($request),
            );
        } catch (PayrollAnnualSettlementConflictException $exception) {
            return Json::error(
                $response,
                'row_version_conflict',
                $exception->getMessage(),
                409,
            );
        }

        // Uložení proběhlo. Co se do něj nevešlo, se říká vedle výsledku —
        // nikdy místo něj, aby rozdělaná práce nezmizela kvůli hlášce.
        return Json::ok($response, [
            'request' => $saved,
            'warnings' => $caregiverWarnings,
        ]);
    }

    /**
     * Hromadné nastavení stavu žádosti (typicky „nepožádal" u stovek brigádníků).
     * Mění jen `request_status`; neznámé nebo cizí ID odmítne celou dávku (422).
     *
     * @param array<string,string> $args
     */
    public function saveRequestsBulk(
        Request $request,
        Response $response,
        array $args,
    ): Response {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response, 'Tento endpoint je dostupný pouze z přihlášené webové session.');
        }
        if (!$this->guard($request, $response, AccessLevel::WRITE, $error)) {
            return $error;
        }
        $year = self::year($args);
        if ($year === null) {
            return self::invalid($response);
        }
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $status = AnnualSettlementRequestStatus::tryFrom(
            (string) ($body['request_status'] ?? ''),
        );
        if ($status === null || !in_array($status, [
            AnnualSettlementRequestStatus::Requested,
            AnnualSettlementRequestStatus::NotRequested,
        ], true)) {
            return Json::error(
                $response,
                'validation_failed',
                'Hromadně lze nastavit jen stav „požádal" nebo „nepožádal".',
                422,
            );
        }
        $rawIds = $body['employee_ids'] ?? null;
        if (!is_array($rawIds) || $rawIds === [] || count($rawIds) > self::BULK_MAX_IDS) {
            return Json::error(
                $response,
                'validation_failed',
                sprintf('Zadejte 1 až %d zaměstnanců.', self::BULK_MAX_IDS),
                422,
            );
        }
        $ids = [];
        foreach ($rawIds as $id) {
            if (is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) === 1) {
                $id = (int) $id;
            }
            if (!is_int($id) || $id <= 0) {
                return Json::error(
                    $response,
                    'validation_failed',
                    'Seznam zaměstnanců obsahuje neplatné ID.',
                    422,
                );
            }
            $ids[] = $id;
        }

        $supplierId = $this->currentSupplierId($request);
        $userId = $this->userId($request);
        try {
            $result = $this->repository->bulkSetRequestStatus(
                $supplierId,
                $year,
                $ids,
                $status->value,
                $userId,
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        }

        $this->activity->log(
            'payroll.annual_settlement_requests_bulk_set',
            $userId,
            'payroll_annual_settlement',
            null,
            [
                'tax_year' => $year,
                'request_status' => $status->value,
                'created' => $result['created'],
                'updated' => $result['updated'],
            ],
            $this->ipMatcher->clientIpFromRequest(self::serverParams($request)),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );

        return Json::ok($response, [
            'tax_year' => $year,
            'request_status' => $status->value,
            'created' => $result['created'],
            'updated' => $result['updated'],
        ]);
    }

    /** @param array<string,string> $args */
    public function settle(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response, 'Tento endpoint je dostupný pouze z přihlášené webové session.');
        }
        if (!$this->approvalGuard($request, $response, AccessLevel::WRITE, $error)) {
            return $error;
        }
        $year = self::year($args);
        $employeeId = (int) ($args['employeeId'] ?? 0);
        $userId = $this->userId($request);
        if ($year === null || $employeeId <= 0 || $userId === null) {
            return self::invalid($response);
        }
        $supplierId = $this->currentSupplierId($request);

        try {
            $settled = $this->settlements->settle(
                $supplierId,
                $employeeId,
                $year,
                $userId,
            );
        } catch (AnnualSettlementUnavailableException $exception) {
            return Json::error(
                $response,
                'annual_settlement_unavailable',
                $exception->getMessage(),
                422,
            );
        } catch (\DomainException|\InvalidArgumentException $exception) {
            return Json::error(
                $response,
                'validation_failed',
                $exception->getMessage(),
                422,
            );
        } catch (\Throwable) {
            return Json::error(
                $response,
                'annual_settlement_failed',
                'Roční zúčtování se nepodařilo provést. Zkontrolujte schválené '
                . 'mzdy za celý rok a zákonnou evidenci zaměstnance.',
                409,
            );
        }

        // Odmítnutí NENÍ chyba serveru: je to řádná odpověď na otázku, jestli
        // zúčtování provést lze. Vrací se 200 se seznamem překážek, aby je UI
        // uměl vypsat všechny najednou.
        if (!$settled['result']->performed) {
            return Json::ok($response, [
                'tax_year' => $year,
                'employee_id' => $employeeId,
                'performed' => false,
                'result' => $settled['result']->jsonSerialize(),
                'already_settled' => $settled['outcome'],
            ]);
        }

        if ($settled['created']) {
            $this->activity->log(
                'payroll.annual_settlement_performed',
                $userId,
                'payroll_employee',
                $employeeId,
                [
                    'tax_year' => $year,
                    'outcome' => $settled['result']->outcome?->value,
                    'settlement_difference_minor' =>
                        $settled['result']->settlementDifferenceMinorUnits,
                    'payable_minor' => $settled['result']->payableMinorUnits,
                ],
                $this->ipMatcher->clientIpFromRequest(self::serverParams($request)),
                $request->getHeaderLine('User-Agent'),
                $supplierId,
            );
        }

        return Json::ok($response, [
            'tax_year' => $year,
            'employee_id' => $employeeId,
            'performed' => true,
            'created' => $settled['created'],
            'result' => $settled['result']->jsonSerialize(),
            'outcome' => $settled['outcome'],
            'document' => self::publicDocument($settled['document'] ?? []),
        ], $settled['created'] ? 201 : 200);
    }

    /** @param array<string,string> $args */
    public function cancel(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response, 'Tento endpoint je dostupný pouze z přihlášené webové session.');
        }
        if (!$this->approvalGuard($request, $response, AccessLevel::WRITE, $error)) {
            return $error;
        }
        $year = self::year($args);
        $employeeId = (int) ($args['employeeId'] ?? 0);
        $userId = $this->userId($request);
        $body = (array) $request->getParsedBody();
        $outcomeId = (int) ($body['outcome_id'] ?? 0);
        $reason = is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
        if ($year === null || $employeeId <= 0 || $userId === null || $outcomeId <= 0) {
            return self::invalid($response);
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            return Json::error($response, 'validation_failed', 'Uveďte důvod zrušení, nejvýš 500 znaků.', 422);
        }
        $supplierId = $this->currentSupplierId($request);
        try {
            $outcome = $this->settlements->cancel($supplierId, $employeeId, $year, $outcomeId);
        } catch (\DomainException $exception) {
            return Json::error($response, 'annual_settlement_cancel_refused', $exception->getMessage(), 409);
        }
        $this->activity->log(
            'payroll.annual_settlement_cancelled',
            $userId,
            'payroll_employee',
            $employeeId,
            [
                'tax_year' => $year,
                'reason' => $reason,
                'settled_on' => $outcome['settled_on'],
                'outcome' => $outcome['outcome'],
                'payable_minor' => $outcome['payable_minor'],
            ],
            $this->ipMatcher->clientIpFromRequest(self::serverParams($request)),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );

        return Json::ok($response, ['tax_year' => $year, 'employee_id' => $employeeId, 'cancelled' => true]);
    }

    /**
     * Peněžní rozhodnutí — provedení zúčtování i zadání podkladu, ze kterého
     * vychází úhrn. Obojí pod `payroll.approve`, ne pod `payroll.documents`.
     */
    private function approvalGuard(
        Request $request,
        Response $response,
        AccessLevel $level,
        ?Response &$error,
    ): bool {
        return $this->permissionGuard($request, $response, 'payroll.approve', $level, $error);
    }

    private function guard(
        Request $request,
        Response $response,
        AccessLevel $level,
        ?Response &$error,
    ): bool {
        return $this->permissionGuard($request, $response, 'payroll.documents', $level, $error);
    }

    private function permissionGuard(
        Request $request,
        Response $response,
        string $permission,
        AccessLevel $level,
        ?Response &$error,
    ): bool {
        if (!$this->requirePermission(
            $request,
            $response,
            $permission,
            $level,
            $error,
        ) || !$this->requirePayrollEnabled(
            $request,
            $response,
            $this->moduleAccess,
            $error,
        )) {
            $error ??= Json::error(
                $response,
                'forbidden',
                'Pro tuto akci nemáte oprávnění.',
                403,
            );

            return false;
        }

        return true;
    }

    /** @param array<string,string> $args */
    private static function year(array $args): ?int
    {
        $year = (int) ($args['year'] ?? 0);

        return $year >= 2000 && $year <= 2199 ? $year : null;
    }

    /**
     * Zúžení na osoby z odkazu (`employees=1,2,3`). Prázdné = bez zúžení,
     * `null` = neplatný výčet.
     *
     * @return list<int>|null
     */
    private static function employeeIdsFilter(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (!is_string($value) || preg_match('/^\d+(,\d+)*$/D', $value) !== 1) {
            return null;
        }
        $ids = array_values(array_unique(array_map('intval', explode(',', $value))));
        if (count($ids) > self::BULK_MAX_IDS || in_array(0, $ids, true)) {
            return null;
        }

        return $ids;
    }

    private static function invalid(Response $response): Response
    {
        return Json::error(
            $response,
            'validation_failed',
            'Požadavek na roční zúčtování není platný.',
            422,
        );
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));

        return $date === false || $date->format('Y-m-d') !== trim($value)
            ? null
            : $date;
    }

    private static function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Jiní pečující ve společné domácnosti — rozdělaný seznam se ukládá.
     *
     * Dřív stačil jediný nedopsaný řádek (chybějící datum narození, prázdné
     * příjmení) a odmítlo se ULOŽENÍ CELÉHO formuláře ročního zúčtování,
     * včetně všeho ostatního, co účetní vyplnila. Stejně dopadla odpověď
     * „ano, uplatňovala i jiná osoba“, dokud k ní nebyl dopsaný celý člověk.
     *
     * Nově se uloží, co je úplné, a o zbytku se řekne. Úplnost hlídá až
     * provedení zúčtování: `child_jmhz_evidence_incomplete` je překážka, která
     * nepustí zmrazení ročního podkladu s děravou evidencí — kontrola je tedy
     * krok před provedením, ne podmínka uložení.
     *
     * @return array{
     *     rows:list<array{given_name:string,family_name:string,birth_date:string,months_mask:string}>,
     *     warnings:list<string>
     * }
     */
    private static function caregivers(string $status, mixed $value): array
    {
        if (!in_array($status, ['unknown', 'none', 'present'], true)) {
            throw new \InvalidArgumentException('Stav jiného pečujícího není platný.');
        }
        if (!is_array($value)) {
            throw new \InvalidArgumentException('Seznam jiných pečujících není platný.');
        }
        if (count($value) > 100) {
            throw new \InvalidArgumentException(
                'Seznam jiných pečujících může obsahovat nejvýše 100 osob.',
            );
        }

        $rows = [];
        $warnings = [];
        foreach (array_values($value) as $index => $row) {
            $position = $index + 1;
            if (!is_array($row)) {
                $warnings[] = sprintf(
                    '%d. jiný pečující se neuložil; údaj nemá očekávaný tvar.',
                    $position,
                );
                continue;
            }
            $givenName = self::text($row['given_name'] ?? null);
            $familyName = self::text($row['family_name'] ?? null);
            $birthDate = self::date($row['birth_date'] ?? null);
            $monthsMask = strtoupper(trim((string) ($row['months_mask'] ?? '')));

            $missing = [];
            if ($givenName === null) {
                $missing[] = 'jméno';
            } elseif (mb_strlen($givenName) > 100) {
                $missing[] = 'jméno kratší než 100 znaků';
            }
            if ($familyName === null) {
                $missing[] = 'příjmení';
            } elseif (mb_strlen($familyName) > 100) {
                $missing[] = 'příjmení kratší než 100 znaků';
            }
            if ($birthDate === null) {
                $missing[] = 'datum narození';
            }
            if (preg_match('/^[AN]{12}$/D', $monthsMask) !== 1
                || !str_contains($monthsMask, 'A')
            ) {
                $missing[] = 'aspoň jeden měsíc uplatnění';
            }
            if ($missing !== []) {
                $warnings[] = sprintf(
                    '%d. jiný pečující se neuložil, chybí: %s.',
                    $position,
                    implode(', ', $missing),
                );
                continue;
            }

            $rows[] = [
                'given_name' => (string) $givenName,
                'family_name' => (string) $familyName,
                'birth_date' => $birthDate->format('Y-m-d'),
                'months_mask' => $monthsMask,
            ];
        }

        // Odpověď „ano“ bez jediné osoby je legitimní rozdělaná práce: účetní
        // ví, že někdo další dítě uplatňoval, a jméno dohledá. Uloží se, jen
        // se zúčtování neprovede, dokud osoba nepřibude.
        if ($status === 'present' && $rows === []) {
            $warnings[] = 'U odpovědi „ano“ zatím není uvedený žádný jiný pečující. '
                . 'Podklady jsou uložené, ale zúčtování bez něj neproběhne.';
        }
        // Přepnutí odpovědi zpět na „ne“ nesmí uložení odmítnout — řádky se
        // jen nezapíšou, protože k téhle odpovědi nepatří.
        if ($status !== 'present' && $rows !== []) {
            $warnings[] = 'Seznam jiných pečujících patří jen k odpovědi „ano“, '
                . 'proto se neuložil. Přepněte odpověď, pokud tam osoby patří.';
            $rows = [];
        }

        return ['rows' => $rows, 'warnings' => $warnings];
    }

    /** @return array<string,mixed> */
    private static function serverParams(Request $request): array
    {
        $result = [];
        foreach ($request->getServerParams() as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $document
     * @return array<string,mixed>
     */
    private static function publicDocument(array $document): array
    {
        $keys = [
            'id', 'annual_revision_id', 'annual_revision_no', 'tax_year', 'purpose',
            'employee_id', 'employee_name', 'document_kind', 'document_revision_no',
            'file_sha256', 'size_bytes', 'mime_type', 'suggested_filename', 'created_at',
        ];
        $result = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $document)) {
                $result[$key] = $document[$key];
            }
        }

        return $result;
    }
}
