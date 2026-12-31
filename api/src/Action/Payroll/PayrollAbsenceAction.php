<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\Payroll\PayrollAbsenceConflictException;
use MyInvoice\Repository\Payroll\PayrollAbsenceOverlapException;
use MyInvoice\Repository\Payroll\PayrollAbsenceRepository;
use MyInvoice\Repository\Payroll\PayrollAverageEarningDeletionRepository;
use MyInvoice\Repository\Payroll\PayrollAverageEarningRepository;
use MyInvoice\Repository\Payroll\PayrollLeaveEntitlementDeletionRepository;
use MyInvoice\Repository\Payroll\PayrollLeaveLedgerDeletionRepository;
use MyInvoice\Repository\Payroll\PayrollLeaveOverdrawException;
use MyInvoice\Repository\Payroll\PayrollLeaveRepository;
use MyInvoice\Repository\Payroll\PayrollSicknessRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Payroll\Absence\AbsenceHolidayTreatment;
use MyInvoice\Service\Payroll\Absence\PayrollAbsenceDecisionService;
use MyInvoice\Service\Payroll\Absence\PayrollAbsenceDecisionException;
use MyInvoice\Service\Payroll\Absence\AutomaticLeaveEntitlementConflictException;
use MyInvoice\Service\Payroll\Absence\AutomaticLeaveEntitlementService;
use MyInvoice\Service\Payroll\Absence\AverageEarningBatchConflictException;
use MyInvoice\Service\Payroll\Absence\AverageEarningBatchService;
use MyInvoice\Service\Payroll\Absence\AverageEarningCalculator;
use MyInvoice\Service\Payroll\Absence\AverageEarningDerivationService;
use MyInvoice\Service\Payroll\Absence\LeaveEntitlementCalculator;
use MyInvoice\Service\Payroll\Absence\PayrollLeaveInputMaterializer;
use MyInvoice\Service\Payroll\Absence\PayrollObstacleInputMaterializer;
use MyInvoice\Service\Payroll\Absence\PayrollObstacleKind;
use MyInvoice\Service\Payroll\Absence\PayrollSicknessInputMaterializer;
use MyInvoice\Service\Payroll\Absence\PayrollAbsenceShiftsMissingException;
use MyInvoice\Service\Payroll\PayrollAbsenceValidator;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\PayrollYearClosedException;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetDomain;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider;
use MyInvoice\Service\Payroll\Submission\Sickness\SicknessCaseFromAbsenceService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollAbsenceAction
{
    use PayrollActionSupport;
    use PayrollDeletionResponse;

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollAbsenceRepository $absences,
        private readonly PayrollAverageEarningRepository $averages,
        private readonly PayrollLeaveRepository $leave,
        private readonly PayrollSicknessRepository $sickness,
        private readonly PayrollAbsenceValidator $validator,
        private readonly AverageEarningCalculator $averageCalculator,
        private readonly AverageEarningDerivationService $averageDerivation,
        private readonly LeaveEntitlementCalculator $leaveCalculator,
        private readonly AutomaticLeaveEntitlementService $automaticLeaveEntitlements,
        private readonly PayrollSicknessInputMaterializer $sicknessInputs,
        private readonly PayrollLeaveInputMaterializer $leaveInputs,
        private readonly PayrollModuleAccess $access,
        private readonly PayrollRulesetProvider $rulesets,
        private readonly PayrollAverageEarningDeletionRepository $averageDeletion,
        private readonly PayrollLeaveLedgerDeletionRepository $ledgerDeletion,
        private readonly PayrollLeaveEntitlementDeletionRepository $entitlementDeletion,
        private readonly IpMatcher $ipMatcher,
        private readonly AverageEarningBatchService $averageBatch,
        private readonly PayrollObstacleInputMaterializer $obstacleInputs,
        private readonly SicknessCaseFromAbsenceService $sicknessCases,
        private readonly PayrollAbsenceDecisionService $decisions,
        private readonly \MyInvoice\Service\Payroll\Absence\ProbableAverageFromRateFiller $probableFromRate,
        private readonly \MyInvoice\Service\Payroll\Absence\ProbableEarningBulkService $probableBulk,
    ) {}

    /**
     * „Doplnit pravděpodobný výdělek ze sazby" pro vztahy mzdového měsíce,
     * kterým chybí schválený průměr ({@see \MyInvoice\Service\Payroll\Absence\ProbableAverageFromRateFiller}).
     */
    public function fillProbableFromRate(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        try {
            $body = $this->body($request);
            $period = $body['period'] ?? null;
            if (!is_string($period) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $period) !== 1) {
                throw new \InvalidArgumentException('Zadejte mzdové období ve tvaru RRRR-MM.');
            }
            $officeId = $body['office_id'] ?? null;
            if ($officeId !== null && (!is_int($officeId) || $officeId <= 0)) {
                throw new \InvalidArgumentException('Mzdová účtárna není platná.');
            }
            $result = $this->probableFromRate->fill(
                $this->currentSupplierId($request),
                $period . '-01',
                $officeId,
                $this->userId($request),
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        }

        return Json::ok($response, $result, 201);
    }

    public function context(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::READ)) !== null) {
            return $error;
        }
        return Json::ok($response, [
            'employments' => $this->absences->employments($this->currentSupplierId($request)),
            'support_status' => 'manual_review',
            'obstacle_kinds' => PayrollObstacleKind::catalog(),
        ]);
    }

    public function list(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::READ, true)) !== null) {
            return $error;
        }
        $query = $request->getQueryParams();
        try {
            [$from, $to, $employmentId, $absenceType] = $this->absenceFilter($query);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        // Počet řádků roste součinem počtu zaměstnanců a délky rozsahu, takže
        // roční filtr u větší firmy vrátí neomezenou odpověď. Strop je tvrdý
        // (ne jen výchozí), aby ho nešlo obejít parametrem z URL.
        $limit = max(1, min(
            PayrollAbsenceRepository::LIST_MAX_LIMIT,
            (int) ($query['limit'] ?? PayrollAbsenceRepository::LIST_DEFAULT_LIMIT),
        ));
        $offset = max(0, (int) ($query['offset'] ?? 0));

        $page = $this->absences->list(
            $this->currentSupplierId($request),
            $from,
            $to,
            $employmentId,
            $limit,
            $offset,
            $absenceType,
        );

        // Klíč `absences` zůstává, aby stávající volající nespadli;
        // `total`/`limit`/`offset` přibyly vedle něj, protože seznam už nemusí
        // být úplný.
        return Json::ok($response, [
            'absences' => $page['items'],
            'total' => $page['total'],
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    public function previewBatchApproval(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        try {
            $supplierId = $this->currentSupplierId($request);
            $body = $this->body($request);
            $rows = $this->batchRows($supplierId, $body, $this->boolean($body['sickness_only'] ?? false));
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        return Json::ok($response, [
            'total' => count($rows),
            'sickness_total' => count(array_filter($rows, PayrollAbsenceRepository::isSickness(...))),
            'selection_token' => self::selectionToken($supplierId, $rows),
        ]);
    }

    public function batchApproval(Request $request, Response $response): Response
    {
        return $this->applyBatch($request, $response, false);
    }

    public function batchSicknessWindow(Request $request, Response $response): Response
    {
        return $this->applyBatch($request, $response, true);
    }

    private function applyBatch(Request $request, Response $response, bool $sicknessWindow): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        $supplierId = $this->currentSupplierId($request);
        $body = $this->body($request);
        $days = null;
        try {
            $rows = $this->batchRows($supplierId, $body, $sicknessWindow || $this->boolean($body['sickness_only'] ?? false));
            if ($sicknessWindow) {
                $mode = $body['mode'] ?? null;
                if ($mode === 'fixed') {
                    $days = $this->requiredNonNegativeInt($body['sickness_window_carried_days'] ?? null, 'sickness_window_carried_days');
                } elseif ($mode !== 'history') {
                    throw new \InvalidArgumentException('Zvolte dopočet z historie nebo společný počet vyčerpaných dnů.');
                }
            }
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        $token = $body['selection_token'] ?? null;
        if (!is_string($token) || !hash_equals(self::selectionToken($supplierId, $rows), $token)) {
            return Json::error($response, 'absence_selection_changed', 'Výběr nepřítomností se změnil. Obnovte náhled dávky.', 409);
        }

        $approved = $updated = $unchanged = 0;
        $warnings = $failures = [];
        $userId = $this->userId($request);
        $sicknessConfirmation = [
            'insurance_eligibility_confirmed' => ($body['insurance_eligibility_confirmed'] ?? false) === true,
            'conflicting_benefit_excluded' => ($body['conflicting_benefit_excluded'] ?? false) === true,
        ];
        foreach ($rows as $item) {
            $item['id'] = (int) $item['id'];
            $item['employment_id'] = (int) $item['employment_id'];
            $item['row_version'] = (int) $item['row_version'];
            try {
                if ($sicknessWindow) {
                    $saved = $this->absences->setSicknessWindowCarriedDays($supplierId, $item['id'], $days, $item['row_version']);
                    if ($saved['row_version'] === $item['row_version']) {
                        $unchanged++;
                    } else {
                        $updated++;
                    }
                    continue;
                }
                $result = $this->decisions->decide(
                    $supplierId,
                    $item['id'],
                    $item['row_version'],
                    'approved',
                    $sicknessConfirmation,
                    $userId,
                    strict: true,
                );
                $approved++;
                foreach ($result['warnings'] as $warning) {
                    $warnings[] = $item + $warning;
                }
            } catch (PayrollAbsenceDecisionException|PayrollAbsenceConflictException|PayrollYearClosedException
                |PayrollLeaveOverdrawException|PayrollAbsenceShiftsMissingException|PayrollAbsenceOverlapException
                |\DomainException|\InvalidArgumentException $e) {
                $failures[] = $item + ['code' => match (true) {
                    $e instanceof PayrollAbsenceDecisionException => $e->reasonCode,
                    $e instanceof PayrollAbsenceConflictException => 'row_version_conflict',
                    $e instanceof PayrollYearClosedException => 'payroll_year_closed',
                    $e instanceof PayrollLeaveOverdrawException => 'leave_overdraw_confirmation_required',
                    $e instanceof PayrollAbsenceShiftsMissingException => 'absence_shifts_missing',
                    $e instanceof PayrollAbsenceOverlapException => 'absence_overlap',
                    default => 'validation_failed',
                }, 'message' => $e->getMessage()] + ($e instanceof PayrollAbsenceShiftsMissingException
                    ? ['employment_id' => $e->employmentId, 'period' => $e->period(), 'calendar_on' => $e->calendarMissing ? $e->dateFrom : null]
                    : []);
            }
        }
        return Json::ok($response, [
            'approved' => $approved,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'failures' => $failures,
            'warnings' => $warnings,
        ]);
    }

    /** @param array<string,mixed> $input @return list<array<string,mixed>> */
    private function batchRows(int $supplierId, array $input, bool $sicknessOnly): array
    {
        [$from, $to, $employmentId, $absenceType] = $this->absenceFilter($input);
        $ids = $input['absence_ids'] ?? null;
        if ($ids !== null) {
            if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > PayrollAbsenceRepository::BATCH_LIMIT) {
                throw new \InvalidArgumentException('Výběr nepřítomností není platný.');
            }
            $ids = array_map(fn (mixed $id): int => $this->requiredPositiveInt($id, 'absence_id'), $ids);
        }
        return $this->absences->batchRows($supplierId, $from, $to, $employmentId, $absenceType, $ids, $sicknessOnly);
    }

    /** @param list<array<string,mixed>> $rows */
    private static function selectionToken(int $supplierId, array $rows): string
    {
        return hash('sha256', $supplierId . ';' . implode(',', array_map(
            static fn (array $row): string => $row['id'] . ':' . $row['row_version'],
            $rows,
        )));
    }

    /** @param array<string,mixed> $input @return array{string,string,?int,?string} */
    private function absenceFilter(array $input): array
    {
        $from = $this->queryDate($input['from'] ?? null, 'from');
        $to = $this->queryDate($input['to'] ?? null, 'to');
        if ($to < $from) {
            throw new \InvalidArgumentException('Konec filtru nesmí předcházet začátku.');
        }
        $employmentId = $this->optionalPositiveInt($input['employment_id'] ?? null, 'employment_id');
        $absenceType = $input['absence_type'] ?? null;
        if ($absenceType !== null && (!is_string($absenceType) || !PayrollAbsenceValidator::isType($absenceType))) {
            throw new \InvalidArgumentException('Druh absence není platný.');
        }
        return [$from, $to, $employmentId, $absenceType];
    }

    public function create(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE, true)) !== null) {
            return $error;
        }
        try {
            $absence = $this->absences->create(
                $this->currentSupplierId($request),
                $this->validator->absence($this->body($request)),
                $this->userId($request),
            );
        } catch (PayrollYearClosedException $e) {
            return self::yearClosedError($response, $e);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (PayrollAbsenceOverlapException $e) {
            return Json::error($response, 'absence_overlap', $e->getMessage(), 409);
        }
        return Json::ok($response, ['absence' => $absence], 201);
    }

    /** @param array<string,string> $args */
    public function decision(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        $supplierId = $this->currentSupplierId($request);
        $body = $this->body($request);
        $id = (int) ($args['id'] ?? 0);
        $decision = '';
        try {
            $version = $this->requiredNonNegativeInt($body['row_version'] ?? null, 'row_version');
            $decision = (string) ($body['decision'] ?? '');
            $result = $this->decisions->decide($supplierId, $id, $version, $decision, $body, $this->userId($request));
        } catch (PayrollYearClosedException $e) {
            return self::yearClosedError($response, $e);
        } catch (PayrollLeaveOverdrawException $e) {
            return Json::error($response, 'leave_overdraw_confirmation_required', $e->getMessage(), 409, [
                'balance_minutes' => $e->balanceMinutes,
                'requested_minutes' => $e->requestedMinutes,
            ]);
        } catch (PayrollAbsenceShiftsMissingException $e) {
            return Json::error($response, 'absence_shifts_missing', $e->getMessage(), 422, [
                'employment_id' => $e->employmentId,
                'period' => $e->period(),
                'calendar_on' => $e->calendarMissing ? $e->dateFrom : null,
            ]);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (PayrollAbsenceOverlapException $e) {
            return Json::error($response, 'absence_overlap', $e->getMessage(), 409);
        } catch (PayrollAbsenceConflictException $e) {
            return Json::error($response, 'row_version_conflict', $e->getMessage(), 409, [
                'current_row_version' => $e->currentVersion,
            ]);
        }
        return Json::ok($response, $result);
    }

    /** @param array<string,string> $args */
    public function cancel(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        $supplierId = $this->currentSupplierId($request);
        $id = (int) ($args['id'] ?? 0);
        $body = $this->body($request);
        try {
            $version = $this->requiredNonNegativeInt($body['row_version'] ?? null, 'row_version');
            $pdo = $this->db->pdo();
            $ownsTransaction = !$pdo->inTransaction();
            if ($ownsTransaction) {
                $pdo->beginTransaction();
            }
            try {
                $before = $this->absences->lockForCancellation($supplierId, $id, $version);
                // Navazující část má okno § 192 ZP spočítané až za touto. Zrušit tuhle pod
                // ní by jí nechalo okno zkrácené o dny, které už neexistují.
                $successor = $before['status'] === 'approved'
                    ? $this->absences->approvedSicknessSuccessor($supplierId, $before)
                    : null;
                if ($successor !== null) {
                    throw new \InvalidArgumentException(sprintf(
                        'Na tuto neschopnost navazuje schválená část %s – %s, jejíž náhrada mzdy počítá '
                        . 's okny obou částí. Zrušte nejdřív navazující část, potom tuto.',
                        $successor['date_from'],
                        $successor['date_to'],
                    ));
                }
                if ($before['status'] === 'approved' && $before['absence_type'] === 'vacation') {
                    $this->leave->reverseTaken($before, $this->userId($request));
                    $this->leaveInputs->reverseForAbsence(
                        $supplierId,
                        $id,
                        $this->userId($request),
                    );
                }
                $absence = $this->absences->cancel(
                    $supplierId,
                    $id,
                    $version,
                    $this->userId($request),
                );
                if (in_array($before['absence_type'], ['dpn', 'quarantine'], true)
                    && $before['status'] === 'approved'
                ) {
                    $this->sicknessInputs->reverseForAbsence(
                        $supplierId,
                        $id,
                        $this->userId($request),
                    );
                }
                if (PayrollObstacleKind::isObstacleType($before['absence_type'])
                    && $before['status'] === 'approved'
                ) {
                    $this->obstacleInputs->reverseForAbsence(
                        $supplierId,
                        $id,
                        $this->userId($request),
                    );
                }
                $sicknessCase = $before['status'] === 'approved'
                    ? $this->sicknessCases->onCancelled($supplierId, $id)
                    : null;
                if ($ownsTransaction) {
                    $pdo->commit();
                }
            } catch (\Throwable $e) {
                if ($ownsTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        } catch (PayrollYearClosedException $e) {
            return self::yearClosedError($response, $e);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (PayrollAbsenceConflictException $e) {
            return Json::error($response, 'row_version_conflict', $e->getMessage(), 409, [
                'current_row_version' => $e->currentVersion,
            ]);
        }
        return Json::ok($response, ['absence' => $absence, 'sickness_case' => $sicknessCase]);
    }

    /**
     * Doplní den porodu k peněžité pomoci v mateřství, i ke schválené.
     *
     * Pravidla (jednou a dost, uzávěrka roku, verze záznamu) drží
     * {@see PayrollAbsenceRepository::recordChildbirth()}.
     *
     * @param array<string,string> $args
     */
    public function childbirth(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        $supplierId = $this->currentSupplierId($request);
        $id = (int) ($args['id'] ?? 0);
        $body = $this->body($request);
        try {
            $version = $this->requiredNonNegativeInt($body['row_version'] ?? null, 'row_version');
            $absence = $this->absences->find($supplierId, $id)
                ?? throw new \InvalidArgumentException('Absence nebyla nalezena.');
            $absence = $this->absences->recordChildbirth(
                $supplierId,
                $id,
                $version,
                $this->validator->childbirthDate($absence, $body['childbirth_date'] ?? null),
                $this->userId($request),
            );
        } catch (PayrollYearClosedException $e) {
            return self::yearClosedError($response, $e);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (PayrollAbsenceConflictException $e) {
            return Json::error($response, 'row_version_conflict', $e->getMessage(), 409, [
                'current_row_version' => $e->currentVersion,
            ]);
        }
        return Json::ok($response, ['absence' => $absence]);
    }

    /**
     * Zápis dnů okna náhrady mzdy (§ 192 ZP) vyčerpaných u DPN/karantény ještě
     * PŘED touhle nepřítomností — u předchozího zaměstnavatele nebo předchozího
     * mzdového programu. Pravidla (jen DPN/karanténa, otevřený rok, absence bez
     * spočítané náhrady) drží {@see PayrollAbsenceRepository::setSicknessWindowCarriedDays()}.
     *
     * @param array<string,string> $args
     */
    public function sicknessWindowCarried(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        $supplierId = $this->currentSupplierId($request);
        $id = (int) ($args['id'] ?? 0);
        $body = $this->body($request);
        try {
            $version = $this->requiredNonNegativeInt($body['row_version'] ?? null, 'row_version');
            $days = $this->requiredNonNegativeInt(
                $body['sickness_window_carried_days'] ?? null,
                'sickness_window_carried_days',
            );
            $absence = $this->absences->setSicknessWindowCarriedDays($supplierId, $id, $days, $version);
        } catch (PayrollYearClosedException $e) {
            return self::yearClosedError($response, $e);
        } catch (\DomainException|\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (PayrollAbsenceConflictException $e) {
            return Json::error($response, 'row_version_conflict', $e->getMessage(), 409, [
                'current_row_version' => $e->currentVersion,
            ]);
        }
        return Json::ok($response, ['absence' => $absence]);
    }

    public function averages(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::READ, true)) !== null) {
            return $error;
        }
        try {
            $employmentId = $this->optionalPositiveInt(
                $request->getQueryParams()['employment_id'] ?? null,
                'employment_id',
            ) ?? throw new \InvalidArgumentException('employment_id je povinné.');
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        return Json::ok($response, [
            'snapshots' => $this->averages->list(
                $this->currentSupplierId($request),
                $employmentId,
            ),
        ]);
    }

    /**
     * Návrh vstupů průměru odvozený z uzavřených mzdových běhů.
     *
     * Jen ČTE — nic neukládá a schválení nenahrazuje. Formulář navržená čísla
     * předvyplní, účetní je smí přepsat a teprve její odeslání průměr založí.
     * Odpověď je proto pod právem `READ`, ne `WRITE`.
     */
    public function averageSuggestion(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::READ, true)) !== null) {
            return $error;
        }
        try {
            $query = $request->getQueryParams();
            $suggestion = $this->averageDerivation->suggest(
                $this->currentSupplierId($request),
                $this->requiredPositiveInt($query['employment_id'] ?? null, 'employment_id'),
                $this->requiredPositiveInt($query['applicable_year'] ?? null, 'applicable_year'),
                $this->requiredPositiveInt($query['applicable_quarter'] ?? null, 'applicable_quarter'),
            );
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }

        return Json::ok($response, ['suggestion' => $suggestion]);
    }

    public function createAverage(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        try {
            $data = $this->validator->average($this->body($request));
            $mismatch = $this->averages->quarterMismatch(
                $this->currentSupplierId($request),
                $data['employment_id'],
                $data['applicable_year'],
                $data['applicable_quarter'],
            );
            if ($mismatch !== null) {
                throw new \InvalidArgumentException($mismatch);
            }
            $applicationDate = sprintf(
                '%04d-%02d-01',
                $data['applicable_year'],
                (($data['applicable_quarter'] - 1) * 3) + 1,
            );
            $result = $this->averageCalculator->calculate(
                $applicationDate,
                $data['gross_earnings_minor'],
                $data['longer_period_allocated_minor'],
                $data['worked_minutes'],
                $data['worked_days'],
                $data['probable_hourly_minor'],
                $data['rationale'],
                // Historický měsíční výpočet zachová původní minimum. Nová hodinová
                // cesta níže samostatně ověří doloženou stanovenou týdenní dobu.
                null,
                $data['worked_duration_units'] ?? null,
            );
            $floorResolver = new \MyInvoice\Service\Payroll\PayrollHourlyAverageFloorResolver($this->db);
            $floorIntervals = $floorResolver->forMany($this->currentSupplierId($request), [$data['employment_id']], $applicationDate, $applicationDate);
            $floorResolver::assertFloorKnown($floorIntervals[$data['employment_id']] ?? [], $applicationDate, $result->averageHourlyMinor);
            $ruleset = $this->rulesets->forDate(
                PayrollRulesetDomain::CompensationAverages,
                $applicationDate,
            );
            $snapshot = $this->averages->create(
                $this->currentSupplierId($request),
                $data['employment_id'],
                $data['applicable_year'],
                $data['applicable_quarter'],
                $data['decisive_from'],
                $data['decisive_to'],
                $data['gross_earnings_minor'],
                $data['longer_period_allocated_minor'],
                $data['worked_minutes'],
                $data['worked_days'],
                $data['rationale'],
                $result,
                $ruleset,
                $this->userId($request),
                $data['worked_duration_units'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        return Json::ok($response, ['snapshot' => $snapshot], 201);
    }

    /** @param array<string,string> $args */
    public function approveAverage(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        try {
            $version = $this->requiredNonNegativeInt(
                $this->body($request)['row_version'] ?? null,
                'row_version',
            );
            $snapshot = $this->averages->approve(
                $this->currentSupplierId($request),
                (int) ($args['id'] ?? 0),
                $version,
                $this->userId($request),
            );
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (PayrollAbsenceConflictException $e) {
            return Json::error($response, 'row_version_conflict', $e->getMessage(), 409, [
                'current_row_version' => $e->currentVersion,
            ]);
        }
        return Json::ok($response, ['snapshot' => $snapshot]);
    }

    public function leaveLedger(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::READ)) !== null) {
            return $error;
        }
        try {
            $query = $request->getQueryParams();
            $employmentId = $this->optionalPositiveInt($query['employment_id'] ?? null, 'employment_id')
                ?? throw new \InvalidArgumentException('employment_id je povinné.');
            $year = $this->optionalPositiveInt($query['year'] ?? null, 'year')
                ?? throw new \InvalidArgumentException('year je povinný.');
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        $supplierId = $this->currentSupplierId($request);
        return Json::ok($response, [
            'entries' => $this->leave->list($supplierId, $employmentId, $year),
            // Revize nároku patří do stejné odpovědi jako kniha — bez nich by
            // uživatel neměl kde spočítaný nárok najít, natož ho smazat.
            'entitlements' => $this->leave->entitlements($supplierId, $employmentId, $year),
            'balance_minutes' => $this->leave->balance($supplierId, $employmentId, $year),
            'balance_known' => $this->leave->balanceIsKnown($supplierId, $employmentId, $year),
            // Hranice, před kterou smí vzniknout ručně zapsané čerpání. Bez ní
            // by formulář nabízel typ, který server odmítne, a uživatel by se
            // o omezení dozvěděl až z chyby.
            'payroll_start_period' => $this->leave->payrollStartPeriod($supplierId),
        ]);
    }

    public function createLeaveEntry(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        $body = $this->body($request);
        try {
            $leaveYear = $this->requiredPositiveInt($body['leave_year'] ?? null, 'leave_year');
            $effectiveDate = $this->queryDate($body['effective_date'] ?? null, 'effective_date');
            $this->validator->assertLeaveEntryPeriod($leaveYear, $effectiveDate);
            $entry = $this->leave->appendManual(
                $this->currentSupplierId($request),
                $this->requiredPositiveInt($body['employment_id'] ?? null, 'employment_id'),
                $leaveYear,
                $effectiveDate,
                trim((string) ($body['entry_type'] ?? '')),
                $this->requiredNonZeroInt($body['minutes_delta'] ?? null, 'minutes_delta'),
                trim((string) ($body['reason'] ?? '')),
                $this->userId($request),
                // § 223 odst. 1 ZP krátí dovolenou o neomluveně zameškané hodiny —
                // vazba na absenci, kvůli které se krátí, je proto doklad položky.
                $this->optionalPositiveInt(
                    $body['source_absence_id'] ?? null,
                    'source_absence_id',
                ),
                // Převzaté čerpání (`taken`) se opisuje z výstupu předchozího
                // mzdového programu — doklad o původu nese tenhle údaj.
                trim((string) ($body['source_reference'] ?? '')) ?: null,
            );
        } catch (PayrollYearClosedException $e) {
            return self::yearClosedError($response, $e);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        return Json::ok($response, ['entry' => $entry], 201);
    }

    public function createEntitlement(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        try {
            $data = $this->validator->entitlement($this->body($request));
            $supplierId = $this->currentSupplierId($request);
            $relationType = $this->leave->employmentRelationType(
                $supplierId,
                $data['employment_id'],
            );
            $result = $this->leaveCalculator->calculate(
                sprintf('%04d-01-01', $data['leave_year']),
                $relationType,
                $data['weekly_minutes'],
                $data['entitlement_weeks'],
                $data['continuous_calendar_days'],
                $data['worked_equivalent_minutes'],
                $data['rationale'],
            );
            $entitlement = $this->leave->recordEntitlement(
                $supplierId,
                $data['employment_id'],
                $data['leave_year'],
                $relationType,
                $data['entitlement_weeks'],
                $data['continuous_calendar_days'],
                $data['worked_equivalent_minutes'],
                $data['rationale'],
                $result,
                $this->userId($request),
            );
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        return Json::ok($response, ['entitlement' => $entitlement], 201);
    }

    public function leaveEntitlementCandidates(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::READ)) !== null) {
            return $error;
        }
        try {
            $query = $request->getQueryParams();
            $year = $this->requiredPositiveInt($query['year'] ?? null, 'year');
            $through = $this->queryDate($query['through'] ?? null, 'through');
            $limit = max(1, min(
                AutomaticLeaveEntitlementService::MAX_LIMIT,
                (int) ($query['limit'] ?? AutomaticLeaveEntitlementService::DEFAULT_LIMIT),
            ));
            $offset = max(0, (int) ($query['offset'] ?? 0));
            $page = $this->automaticLeaveEntitlements->page(
                $this->currentSupplierId($request),
                $year,
                $through,
                $limit,
                $offset,
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        }

        return Json::ok($response, $page);
    }

    public function createAutomaticEntitlements(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        try {
            $body = $this->body($request);
            $year = $this->requiredPositiveInt($body['year'] ?? null, 'year');
            $through = $this->queryDate($body['through'] ?? null, 'through');
            $items = $body['items'] ?? null;
            if (!is_array($items) || !array_is_list($items)) {
                throw new \InvalidArgumentException('Výběr pracovních vztahů není platný.');
            }
            $decisions = $body['absence_decisions'] ?? [];
            if (!is_array($decisions) || ($decisions !== [] && array_is_list($decisions))) {
                throw new \InvalidArgumentException('Posouzení absencí musí být mapa druh absence => započítat / nezapočítat.');
            }
            $result = $this->automaticLeaveEntitlements->calculateBatch(
                $this->currentSupplierId($request),
                $year,
                $through,
                $items,
                $this->userId($request),
                $decisions,
            );
        } catch (AutomaticLeaveEntitlementConflictException $exception) {
            return Json::error(
                $response,
                'leave_entitlement_inputs_changed',
                $exception->getMessage(),
                409,
                ['employment_id' => $exception->employmentId],
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        }

        return Json::ok($response, $result, 201);
    }

    /**
     * Návrhy průměrů za čtvrtletí pro všechny vztahy firmy (stránkovaně).
     *
     * Jen ČTE — stejně jako návrh pro jeden vztah. Založení a schválení je
     * {@see createAutomaticAverages()}.
     */
    public function averageCandidates(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::READ)) !== null) {
            return $error;
        }
        try {
            $query = $request->getQueryParams();
            $page = $this->averageBatch->page(
                $this->currentSupplierId($request),
                $this->requiredPositiveInt($query['year'] ?? null, 'year'),
                $this->requiredPositiveInt($query['quarter'] ?? null, 'quarter'),
                max(1, min(
                    AverageEarningBatchService::MAX_LIMIT,
                    (int) ($query['limit'] ?? AverageEarningBatchService::DEFAULT_LIMIT),
                )),
                max(0, (int) ($query['offset'] ?? 0)),
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        }

        return Json::ok($response, $page);
    }

    /** Založí a schválí vybrané návrhy průměrů ({@see AverageEarningBatchService}). */
    public function createAutomaticAverages(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        try {
            $body = $this->body($request);
            $items = $body['items'] ?? null;
            if (!is_array($items) || !array_is_list($items)) {
                throw new \InvalidArgumentException('Výběr pracovních vztahů není platný.');
            }
            $batch = $this->averageBatch->createBatch(
                $this->currentSupplierId($request),
                $this->requiredPositiveInt($body['year'] ?? null, 'year'),
                $this->requiredPositiveInt($body['quarter'] ?? null, 'quarter'),
                $items,
                $this->userId($request),
            );
        } catch (AverageEarningBatchConflictException $exception) {
            return Json::error(
                $response,
                'average_inputs_changed',
                $exception->getMessage(),
                409,
                ['employment_id' => $exception->employmentId],
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        }

        return Json::ok($response, ['averages' => $batch['approved'], 'skipped' => $batch['skipped']], 201);
    }

    /**
     * „Nastavit pravděpodobný výdělek vybraným" ({@see ProbableEarningBulkService}).
     *
     * Zapisuje podmínky vztahu i průměr, proto chce obě práva. Rozhoduje
     * {@see RequestAuthorization::canSetProbableEarningInBulk()}.
     */
    public function setProbableEarningBulk(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        if (!RequestAuthorization::canSetProbableEarningInBulk($request)) {
            return Json::error(
                $response,
                'forbidden',
                'Pravděpodobný výdělek se ukládá i do podmínek pracovního vztahu; chybí vám právo spravovat pracovní vztahy.',
                403,
            );
        }
        try {
            $body = $this->body($request);
            $ids = $body['employment_ids'] ?? null;
            if (!is_array($ids) || !array_is_list($ids)) {
                throw new \InvalidArgumentException('Výběr pracovních vztahů není platný.');
            }
            $result = $this->probableBulk->apply(
                $this->currentSupplierId($request),
                $this->requiredPositiveInt($body['year'] ?? null, 'year'),
                $this->requiredPositiveInt($body['quarter'] ?? null, 'quarter'),
                $this->requiredPositiveInt($body['probable_hourly_minor'] ?? null, 'probable_hourly_minor'),
                is_string($body['rationale'] ?? null) ? $body['rationale'] : '',
                $ids,
                $this->userId($request),
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                $request->getHeaderLine('User-Agent'),
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        }

        return Json::ok($response, $result);
    }

    /**
     * Smaže špatně zadaný průměrný výdělek, který ještě nikdo neschválil.
     *
     * Právo je `payroll.time.write`, tedy TOTÉŽ, kterým se průměr zakládá.
     * Před schváleným výpočtem a navázanou náhradou chrání blokátory
     * v repozitáři, ne zvláštní právo.
     *
     * @param array<string,string> $args
     */
    public function deleteAverage(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }

        return $this->runDeletion(
            $request,
            $response,
            fn (int $supplierId, int $id, ?int $version, ?int $userId, string $ip, string $agent): array
                => $this->averageDeletion->delete($supplierId, $id, $version, $userId, $ip, $agent),
            (int) ($args['id'] ?? 0),
        );
    }

    /**
     * Smaže ručně zadaný zápis v knize dovolené.
     *
     * @param array<string,string> $args
     */
    public function deleteLeaveEntry(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }

        return $this->runDeletion(
            $request,
            $response,
            fn (int $supplierId, int $id, ?int $version, ?int $userId, string $ip, string $agent): array
                => $this->ledgerDeletion->delete($supplierId, $id, $version, $userId, $ip, $agent),
            (int) ($args['id'] ?? 0),
        );
    }

    /**
     * Smaže poslední revizi nároku na dovolenou i její zápisy v knize.
     *
     * @param array<string,string> $args
     */
    public function deleteEntitlement(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }

        return $this->runDeletion(
            $request,
            $response,
            fn (int $supplierId, int $id, ?int $version, ?int $userId, string $ip, string $agent): array
                => $this->entitlementDeletion->delete($supplierId, $id, $version, $userId, $ip, $agent),
            (int) ($args['id'] ?? 0),
        );
    }

    /** @param \Closure(int,int,?int,?int,string,string):array<string,int> $delete */
    private function runDeletion(
        Request $request,
        Response $response,
        \Closure $delete,
        int $id,
    ): Response {
        try {
            $cascade = $delete(
                $this->currentSupplierId($request),
                $id,
                $this->optionalRowVersion($this->deletionBody($request)['row_version'] ?? null),
                $this->userId($request),
                $this->ipMatcher->clientIpFromRequest($this->deletionServerParams($request)),
                $request->getHeaderLine('User-Agent'),
            );
        } catch (\Throwable $e) {
            return $this->deletionError($response, $e);
        }

        return Json::ok($response, ['deleted' => true, 'cascade' => $cascade]);
    }

    private function authorize(
        Request $request,
        Response $response,
        AccessLevel $level,
        bool $allowBearer = false,
    ): ?Response
    {
        if (!$allowBearer && !RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response, 'Mzdové absence jsou dostupné pouze z přihlášené relace.');
        }
        $permission = $level === AccessLevel::READ ? 'payroll' : 'payroll.time.write';
        $error = null;
        if (!$this->requirePermission($request, $response, $permission, $level, $error)) {
            return $error;
        }
        if (!$this->requirePayrollEnabled($request, $response, $this->access, $error)) {
            return $error;
        }
        return null;
    }

    /** @return array<string,mixed> */
    private function body(Request $request): array
    {
        return (array) ($request->getParsedBody() ?? []);
    }

    private function queryDate(mixed $value, string $field): string
    {
        $text = is_string($value) ? trim($value) : '';
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if ($date === false || $date->format('Y-m-d') !== $text) {
            throw new \InvalidArgumentException(
                $this->fieldLabel($field) . ' musí být platné datum ve formátu RRRR-MM-DD.',
            );
        }
        return $text;
    }

    private function optionalPositiveInt(mixed $value, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        return $this->requiredPositiveInt($value, $field);
    }

    private function requiredPositiveInt(mixed $value, string $field): int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($result === false) {
            throw new \InvalidArgumentException(
                $this->fieldLabel($field) . ' musí být kladné celé číslo.',
            );
        }
        return (int) $result;
    }

    private function requiredNonNegativeInt(mixed $value, string $field): int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($result === false) {
            throw new \InvalidArgumentException(
                $this->fieldLabel($field) . ' musí být nezáporné celé číslo.',
            );
        }
        return (int) $result;
    }

    private function fieldLabel(string $field): string
    {
        return match ($field) {
            'from' => 'Datum od',
            'to' => 'Datum do',
            'through' => 'Datum výpočtu',
            'effective_date' => 'Datum účinnosti',
            'employment_id' => 'Pracovní vztah',
            'leave_year', 'year' => 'Rok',
            'row_version' => 'Verze záznamu',
            'minutes_delta' => 'Změna nároku v minutách',
            'sickness_window_carried_days' => 'Dny okna náhrady vyčerpané předchozím plátcem',
            default => 'Zadaná hodnota',
        };
    }

    private function requiredNonZeroInt(mixed $value, string $field): int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT);
        if ($result === false || (int) $result === 0) {
            throw new \InvalidArgumentException(
                $this->fieldLabel($field) . ' musí být nenulové celé číslo.',
            );
        }
        return (int) $result;
    }

    private function boolean(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOL);
    }
}
