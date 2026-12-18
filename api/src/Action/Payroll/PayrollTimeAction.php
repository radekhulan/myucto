<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\Payroll\PayrollTimeConflictException;
use MyInvoice\Repository\Payroll\PayrollTimeLockedException;
use MyInvoice\Repository\Payroll\PayrollTimeValue;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Payroll\PayrollHistoricalPeriodService;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\Time\PayrollDailyPlanImport;
use MyInvoice\Service\Payroll\Time\PayrollDailyPlanWorkbook;
use MyInvoice\Service\Payroll\Time\PayrollEmploymentCalendarProvisioner;
use MyInvoice\Service\Payroll\Time\PayrollJmhzWorkSummaryConflictException;
use MyInvoice\Service\Payroll\Time\PayrollJmhzWorkSummaryIncompleteException;
use MyInvoice\Service\Payroll\Time\PayrollTimeCsvImportService;
use MyInvoice\Service\Payroll\Time\PayrollTimeService;
use MyInvoice\Service\Payroll\Time\Surcharge\PayrollSurchargeException;
use MyInvoice\Service\Payroll\Time\Surcharge\PayrollSurchargeInputMaterializer;
use MyInvoice\Service\Payroll\Time\Surcharge\PayrollStandbyInputMaterializer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollTimeAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly PayrollTimeService $time,
        private readonly PayrollTimeCsvImportService $imports,
        private readonly PayrollModuleAccess $access,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly Connection $db,
        private readonly PayrollSurchargeInputMaterializer $surchargeInputs,
        private readonly PayrollHistoricalPeriodService $historicalPeriods,
        private readonly PayrollStandbyInputMaterializer $standbyInputs,
        private readonly \MyInvoice\Service\Payroll\Absence\AverageEarningBatchService $averageBatch,
        private readonly PayrollEmploymentCalendarProvisioner $calendars,
        private readonly PayrollDailyPlanImport $dailyPlan,
        private readonly PayrollDailyPlanWorkbook $dailyPlanWorkbook,
    ) {}

    public function month(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll',
            AccessLevel::READ,
            true,
        )) !== null) {
            return $error;
        }
        $query = $request->getQueryParams();
        $period = is_string($query['period'] ?? null)
            ? $query['period']
            : gmdate('Y-m');
        $incomplete = filter_var(
            $query['incomplete'] ?? false,
            FILTER_VALIDATE_BOOL,
        );
        $employmentId = self::narrowingId($query, 'employment_id');
        $supplierId = $this->currentSupplierId($request);
        try {
            return Json::ok($response, [
                ...$this->time->overview(
                    $supplierId,
                    $period,
                    $incomplete,
                    max(1, min(
                        PayrollTimeService::LIST_MAX_LIMIT,
                        (int) ($query['limit'] ?? PayrollTimeService::LIST_DEFAULT_LIMIT),
                    )),
                    max(0, (int) ($query['offset'] ?? 0)),
                    $employmentId,
                    self::searchQuery($query),
                ),
                // Měsíc, který zpracoval předchozí program, se jen OZNAČÍ.
                // Řádky zůstávají i s neschváleným stavem — jsou podkladem pro
                // srovnávací sestavu a pro počáteční stavy kumulací. Mění se
                // jen to, že nevypadají jako nedodělaná práce.
                ...$this->historicalPeriods->describe($supplierId, $period),
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /**
     * Historie docházky jednoho vztahu po měsících.
     *
     * Zúžený seznam (jeden vztah) potřebuje listovat po měsících, ne přepínat
     * měsíc po měsíci. `employment_id` je proto povinné — historie „celé firmy"
     * by byla součin lidí a měsíců, který nikdo nepřečte.
     */
    public function history(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll',
            AccessLevel::READ,
            true,
        )) !== null) {
            return $error;
        }
        $query = $request->getQueryParams();
        $supplierId = $this->currentSupplierId($request);
        try {
            return Json::ok($response, [
                ...$this->time->history(
                    $supplierId,
                    self::narrowingId($query, 'employment_id') ?? 0,
                    self::optionalPeriod($query, 'from'),
                    self::optionalPeriod($query, 'to'),
                    max(1, min(
                        PayrollTimeService::HISTORY_MAX_LIMIT,
                        (int) ($query['limit'] ?? PayrollTimeService::HISTORY_DEFAULT_LIMIT),
                    )),
                    max(0, (int) ($query['offset'] ?? 0)),
                    max(0, min(1_000_000, (int) ($query['manual_summary_offset'] ?? 0))),
                ),
                // Historie jde přes víc měsíců naráz, takže se posílá jen
                // hranice a označení si dělá výpis řádek po řádku sám.
                'payroll_start_period' => $this->historicalPeriods
                    ->startPeriod($supplierId),
            ]);
        } catch (\OutOfBoundsException $e) {
            return Json::error($response, 'not_found', $e->getMessage(), 404);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /** @param array<string,mixed> $query */
    private static function searchQuery(array $query): ?string
    {
        $value = $query['q'] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param array<string,mixed> $query
     */
    private static function optionalPeriod(array $query, string $key): ?string
    {
        $value = $query[$key] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @param array<string,string> $args */
    public function calendarDraft(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, 'payroll.time.write', AccessLevel::WRITE)) !== null) {
            return $error;
        }
        try {
            return Json::ok($response, $this->calendars->versionDraft(
                $this->currentSupplierId($request),
                $this->routeId($args, 'employmentId'),
                $this->string($request->getQueryParams(), 'date'),
                false,
            ));
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /** @param array<string,string> $args */
    public function calendar(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $input = $this->input($request);
            if (($input['from_terms'] ?? false) === true) {
                if (($input['new_version'] ?? false) !== true) {
                    return $this->calendarFromTerms($request, $response, $args, $input);
                }
                $draft = $this->calendars->versionDraft(
                    $this->currentSupplierId($request),
                    $this->routeId($args, 'employmentId'),
                    $this->string($input, 'period') . '-01',
                    true,
                );
                $input = [
                    'row_version' => $input['row_version'] ?? null,
                    'month_row_version' => $input['month_row_version'] ?? null,
                ] + $draft;
            }
            $calendar = $this->time->createCalendar(
                $this->currentSupplierId($request),
                $this->routeId($args, 'employmentId'),
                $input,
                $this->userId($request),
            );
            $this->audit(
                $request,
                'payroll.time.calendar_version_created',
                'payroll_work_calendar',
                PayrollTimeValue::int($calendar['id'] ?? null, 'id'),
                [
                    'employment_id' => PayrollTimeValue::int(
                        $calendar['employment_id'] ?? null,
                        'employment_id',
                    ),
                    'valid_from' => PayrollTimeValue::string(
                        $calendar['valid_from'] ?? null,
                        'valid_from',
                    ),
                    'valid_to' => $calendar['valid_to'],
                    'row_version' => PayrollTimeValue::int(
                        $calendar['row_version'] ?? null,
                        'row_version',
                    ),
                ],
            );
            return Json::ok($response, ['calendar' => $calendar], 201);
        } catch (PayrollTimeLockedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /**
     * Pracovní kalendář podle týdenní pracovní doby z podmínek vztahu, od
     * prvního dne vztahu v měsíci.
     *
     * Tlačítko „Založit pracovní kalendář" dřív zakládalo pondělí až pátek po
     * osmi hodinách od 1. dne měsíce bez ohledu na úvazek, takže zaměstnání
     * malého rozsahu dostalo fond plného úvazku. Pracovní poměr s nástupem
     * uprostřed měsíce bez kalendáře přitom nešel schválit vůbec (dny od
     * nástupu nic nepokrývalo). Kalendář se skládá tímtéž pravidlem jako při
     * importu docházky ({@see PayrollEmploymentCalendarProvisioner}).
     *
     * @param array<string,string> $args
     * @param array<string,mixed> $input
     */
    private function calendarFromTerms(Request $request, Response $response, array $args, array $input): Response
    {
        $period = $input['period'] ?? null;
        if (!is_string($period) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $period) !== 1) {
            throw new \InvalidArgumentException('period musí být měsíc ve tvaru RRRR-MM.');
        }
        $employmentId = $this->routeId($args, 'employmentId');
        $result = $this->calendars->ensureForPeriod(
            $this->currentSupplierId($request),
            $employmentId,
            $period . '-01',
            $this->userId($request),
        );
        if ($result['issue'] !== null) {
            return Json::error(
                $response,
                'payroll_calendar_not_created',
                PayrollEmploymentCalendarProvisioner::issueMessage($result['issue']),
                422,
            );
        }
        if ($result['skipped'] !== null) {
            return Json::error(
                $response,
                'payroll_calendar_not_needed',
                'Dohody a vztahy bez fondu pracovní doby kalendář nepotřebují; fond se odvodí z odpracované doby.',
                422,
            );
        }
        if ($result['created']) {
            $this->audit(
                $request,
                'payroll.time.calendar_version_created',
                'payroll_work_calendar',
                (int) $result['calendar_id'],
                ['employment_id' => $employmentId, 'from_terms' => true],
            );
        }

        return Json::ok($response, [
            'calendar' => ['id' => $result['calendar_id'], 'employment_id' => $employmentId],
            'created' => $result['created'],
        ], $result['created'] ? 201 : 200);
    }

    public function shift(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $result = $this->time->saveShift(
                $this->currentSupplierId($request),
                $this->input($request),
                $this->userId($request),
            );
            $shift = $result['shift'];
            $this->audit(
                $request,
                $shift['status'] === 'published'
                    ? 'payroll.time.shift_published'
                    : 'payroll.time.shift_saved',
                'payroll_shift',
                PayrollTimeValue::int($shift['id'] ?? null, 'id'),
                [
                    'employment_id' => PayrollTimeValue::int(
                        $shift['employment_id'] ?? null,
                        'employment_id',
                    ),
                    'series_key' => PayrollTimeValue::string(
                        $shift['series_key'] ?? null,
                        'series_key',
                    ),
                    'revision_no' => PayrollTimeValue::int(
                        $shift['revision_no'] ?? null,
                        'revision_no',
                    ),
                    'status' => PayrollTimeValue::string($shift['status'] ?? null, 'status'),
                    'remote_work' => PayrollTimeValue::bool(
                        $shift['remote_work'] ?? null,
                        'remote_work',
                    ),
                    'standby_minutes' => PayrollTimeValue::int(
                        $shift['standby_minutes'] ?? null,
                        'standby_minutes',
                    ),
                ],
            );
            return Json::ok($response, $result, 201);
        } catch (PayrollTimeLockedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /** @param array<string,string> $args */
    public function unpublishShifts(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, 'payroll.time.write', AccessLevel::WRITE)) !== null) {
            return $error;
        }
        try {
            $result = $this->time->unpublishShifts(
                $this->currentSupplierId($request),
                $this->routePeriod($args),
                $this->input($request),
                $this->userId($request),
            );
            if ($result['unpublished_shift_ids'] !== []) {
                $month = $result['month'];
                $this->audit($request, 'payroll.time.shifts_unpublished', 'payroll_time_month', (int) $month['id'], [
                    'employment_id' => (int) $month['employment_id'],
                    'period_start' => $month['period_start'],
                    'unpublished_shift_ids' => $result['unpublished_shift_ids'],
                ]);
            }
            return Json::ok($response, $result);
        } catch (\OutOfBoundsException $e) {
            return Json::error($response, 'not_found', $e->getMessage(), 404);
        } catch (PayrollTimeLockedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /**
     * Zrušení chybné směny nebo záznamu času. Oprava jde dál přes uložení
     * s `supersedes_id`; tohle je cesta pro zápis, který tam vůbec neměl být.
     *
     * @param array<string,string> $args
     */
    public function cancel(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $kind = ($args['kind'] ?? '') === 'shifts' ? 'shift' : 'entry';
            $id = $this->routeId($args, 'id');
            $input = $this->input($request);
            $month = $this->time->cancelRecord(
                $this->currentSupplierId($request),
                $kind,
                $id,
                $input,
                $this->userId($request),
            );
            $this->audit(
                $request,
                $kind === 'shift' ? 'payroll.time.shift_cancelled' : 'payroll.time.entry_cancelled',
                $kind === 'shift' ? 'payroll_shift' : 'payroll_time_entry',
                $id,
                ['employment_id' => PayrollTimeValue::int($month['employment_id'] ?? null, 'employment_id')],
            );
            return Json::ok($response, ['month' => $month]);
        } catch (PayrollTimeLockedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    public function entry(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
            true,
        )) !== null) {
            return $error;
        }
        try {
            $result = $this->time->saveEntry(
                $this->currentSupplierId($request),
                $this->input($request),
                $this->userId($request),
            );
            $entry = $result['entry'];
            $this->audit(
                $request,
                'payroll.time.entry_saved',
                'payroll_time_entry',
                PayrollTimeValue::int($entry['id'] ?? null, 'id'),
                [
                    'employment_id' => PayrollTimeValue::int(
                        $entry['employment_id'] ?? null,
                        'employment_id',
                    ),
                    'series_key' => PayrollTimeValue::string(
                        $entry['series_key'] ?? null,
                        'series_key',
                    ),
                    'revision_no' => PayrollTimeValue::int(
                        $entry['revision_no'] ?? null,
                        'revision_no',
                    ),
                    'category' => PayrollTimeValue::string(
                        $entry['category'] ?? null,
                        'category',
                    ),
                    'source_kind' => PayrollTimeValue::string(
                        $entry['source_kind'] ?? null,
                        'source_kind',
                    ),
                ],
            );
            return Json::ok($response, $result, 201);
        } catch (PayrollTimeLockedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /**
     * Dávkový zápis dnů z měsíční mřížky docházky.
     *
     * Odpověď nese i PŘENAČTENOU stránku přehledu, a to ve stejném zúžení
     * (`limit`, `offset`, `employment_id`), v jakém ji má uživatel před sebou.
     * Bez toho by po každém uložení následoval druhý požadavek a mřížka by
     * skočila na první stranu.
     *
     * Audit se zapisuje JEDNOU za dávku. Jednotlivé dny jsou versionované
     * řádky s `created_by`, takže per-den událost by jen nafoukla protokol
     * o 775 řádků za jedno kliknutí.
     */
    public function entryBatch(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $supplierId = $this->currentSupplierId($request);
            $input = $this->input($request);
            $result = $this->time->saveEntryBatch($supplierId, $input, $this->userId($request));
            $this->audit(
                $request,
                'payroll.time.entries_batch_saved',
                'payroll_time_month',
                0,
                [
                    'period' => is_string($input['period'] ?? null) ? $input['period'] : null,
                    'saved' => $result['saved'],
                    'failed' => count($result['failures']),
                    'employment_ids' => array_keys($result['month_row_versions']),
                ],
            );
            $query = $request->getQueryParams();
            $overview = $this->time->overview(
                $supplierId,
                is_string($query['period'] ?? null) ? $query['period'] : gmdate('Y-m'),
                filter_var($query['incomplete'] ?? false, FILTER_VALIDATE_BOOL),
                max(1, min(
                    PayrollTimeService::LIST_MAX_LIMIT,
                    (int) ($query['limit'] ?? PayrollTimeService::LIST_DEFAULT_LIMIT),
                )),
                max(0, (int) ($query['offset'] ?? 0)),
                self::narrowingId($query, 'employment_id'),
                self::searchQuery($query),
            );
            return Json::ok($response, [
                'saved' => $result['saved'],
                'failures' => $result['failures'],
                'month' => $overview,
            ]);
        } catch (PayrollTimeLockedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /**
     * Zápis souhlasu zaměstnance s prací přesčas nad nařízený rozsah
     * (§ 93 odst. 3 zákoníku práce).
     */
    public function overtimeConsent(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $consent = $this->time->saveOvertimeConsent(
                $this->currentSupplierId($request),
                $this->input($request),
                $this->userId($request),
            );
            $this->audit(
                $request,
                'payroll.time.overtime_consent_saved',
                'payroll_overtime_consent',
                PayrollTimeValue::int($consent['id'] ?? null, 'id'),
                [
                    'employment_id' => PayrollTimeValue::int(
                        $consent['employment_id'] ?? null,
                        'employment_id',
                    ),
                    'valid_from' => PayrollTimeValue::string(
                        $consent['valid_from'] ?? null,
                        'valid_from',
                    ),
                    'valid_to' => $consent['valid_to'],
                ],
            );
            return Json::ok($response, ['consent' => $consent], 201);
        } catch (\DomainException $e) {
            return Json::error($response, 'payroll_time_conflict', $e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /**
     * Zápis zákazu práce přesčas u chráněné skupiny (§ 240 odst. 3 zákoníku
     * práce).
     */
    public function overtimeProtection(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $protection = $this->time->saveOvertimeProtection(
                $this->currentSupplierId($request),
                $this->input($request),
                $this->userId($request),
            );
            $this->audit(
                $request,
                'payroll.time.overtime_protection_saved',
                'payroll_overtime_protection',
                PayrollTimeValue::int($protection['id'] ?? null, 'id'),
                [
                    'employment_id' => PayrollTimeValue::int(
                        $protection['employment_id'] ?? null,
                        'employment_id',
                    ),
                    'protection' => PayrollTimeValue::string(
                        $protection['protection'] ?? null,
                        'protection',
                    ),
                    'valid_from' => PayrollTimeValue::string(
                        $protection['valid_from'] ?? null,
                        'valid_from',
                    ),
                    'valid_to' => $protection['valid_to'],
                ],
            );
            return Json::ok($response, ['protection' => $protection], 201);
        } catch (\DomainException $e) {
            return Json::error($response, 'payroll_time_conflict', $e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /**
     * Zápis náhradního volna za práci přesčas (§ 93 odst. 5 zákoníku práce).
     */
    public function overtimeCompensation(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $compensation = $this->time->saveOvertimeCompensation(
                $this->currentSupplierId($request),
                $this->input($request),
                $this->userId($request),
            );
            $this->audit(
                $request,
                'payroll.time.overtime_compensation_saved',
                'payroll_overtime_compensation',
                PayrollTimeValue::int($compensation['id'] ?? null, 'id'),
                [
                    'employment_id' => PayrollTimeValue::int(
                        $compensation['employment_id'] ?? null,
                        'employment_id',
                    ),
                    'overtime_date' => PayrollTimeValue::string(
                        $compensation['overtime_date'] ?? null,
                        'overtime_date',
                    ),
                    'minutes' => PayrollTimeValue::int(
                        $compensation['minutes'] ?? null,
                        'minutes',
                    ),
                ],
            );
            return Json::ok($response, ['compensation' => $compensation], 201);
        } catch (\DomainException $e) {
            return Json::error($response, 'payroll_time_conflict', $e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /** Vyrovnávací období podle § 93 odst. 4 zákoníku práce. */
    public function overtimeAveragingPeriods(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.read',
            AccessLevel::READ,
        )) !== null) {
            return $error;
        }

        return Json::ok($response, [
            'periods' => $this->time->overtimeAveragingPeriods(
                $this->currentSupplierId($request),
            ),
        ]);
    }

    public function overtimeAveragingPeriod(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $period = $this->time->saveOvertimeAveragingPeriod(
                $this->currentSupplierId($request),
                $this->input($request),
                $this->userId($request),
            );
            $this->audit(
                $request,
                'payroll.time.overtime_averaging_period_saved',
                'payroll_overtime_averaging_period',
                PayrollTimeValue::int($period['id'] ?? null, 'id'),
                [
                    'valid_from' => PayrollTimeValue::string(
                        $period['valid_from'] ?? null,
                        'valid_from',
                    ),
                    'weeks' => PayrollTimeValue::int($period['weeks'] ?? null, 'weeks'),
                    'basis' => PayrollTimeValue::string($period['basis'] ?? null, 'basis'),
                ],
            );
            return Json::ok($response, ['period' => $period], 201);
        } catch (\DomainException $e) {
            return Json::error($response, 'payroll_time_conflict', $e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    public function importTemplate(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, 'payroll', AccessLevel::READ)) !== null) {
            return $error;
        }
        $kind = $request->getQueryParams()['kind'] ?? 'entries';
        [$bytes, $filename, $mime] = match ($kind) {
            'entries' => [$this->imports->template(), 'myucto-zaznamy-casu.csv', 'text/csv; charset=utf-8'],
            'daily_plan' => [$this->dailyPlanWorkbook->template(), 'myucto-plan-a-nepritomnosti.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            default => [null, null, null],
        };
        if ($bytes === null) {
            return $this->validation($response, new \InvalidArgumentException('Druh importní šablony není podporován.'));
        }
        $response->getBody()->write($bytes);
        return $response
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** @param array<string,mixed> $input */
    private function dailyPlanImport(Request $request, Response $response, array $input, bool $apply): Response
    {
        try {
            $result = TransactionFailure::retrying($this->db->pdo(), fn (): array => $this->dailyPlan->run(
                $this->currentSupplierId($request), $input, $this->userId($request), $apply,
            ));
            if (!$apply) {
                return Json::ok($response, ['preview' => $result]);
            }
            $this->audit($request, 'payroll.time.daily_plan_import_recorded', 'payroll_time_import', (int) $result['id'], [
                'accepted_rows' => (int) $result['accepted_rows'],
                'rejected_rows' => (int) $result['rejected_rows'],
                'duplicate_rows' => (int) $result['duplicate_rows'],
                'replayed' => ($result['replayed'] ?? false) === true,
            ]);
            return Json::ok($response, ['import' => $result], 201);
        } catch (\DomainException|\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (\PDOException $e) {
            if (TransactionFailure::lockConflict($e)) {
                return Json::error($response, 'payroll_time_conflict', 'Docházku právě mění jiný požadavek. Načtěte nový náhled.', 409);
            }
            throw $e;
        }
    }

    public function previewImport(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $input = $this->input($request);
            if (($input['kind'] ?? null) === 'daily_plan') {
                return $this->dailyPlanImport($request, $response, $input, false);
            }
            $preview = $this->imports->preview(
                $this->currentSupplierId($request),
                $this->string($input, 'period'),
                $this->string($input, 'format'),
                $this->string($input, 'original_name'),
                $this->string($input, 'content'),
            );
            unset($preview['_accepted'], $preview['_errors']);
            return Json::ok($response, ['preview' => $preview]);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    public function import(Request $request, Response $response): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.time.write',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $input = $this->input($request);
            if (($input['kind'] ?? null) === 'daily_plan') {
                return $this->dailyPlanImport($request, $response, $input, true);
            }
            $result = $this->imports->import(
                $this->currentSupplierId($request),
                $this->string($input, 'period'),
                $this->string($input, 'format'),
                $this->string($input, 'original_name'),
                $this->string($input, 'content'),
                $this->userId($request),
            );
            $this->audit(
                $request,
                'payroll.time.import_recorded',
                'payroll_time_import',
                PayrollTimeValue::int($result['id'] ?? null, 'id'),
                [
                    'format' => PayrollTimeValue::string($result['format'] ?? null, 'format'),
                    'status' => PayrollTimeValue::string($result['status'] ?? null, 'status'),
                    'total_rows' => PayrollTimeValue::int(
                        $result['total_rows'] ?? null,
                        'total_rows',
                    ),
                    'accepted_rows' => PayrollTimeValue::int(
                        $result['accepted_rows'] ?? null,
                        'accepted_rows',
                    ),
                    'rejected_rows' => PayrollTimeValue::int(
                        $result['rejected_rows'] ?? null,
                        'rejected_rows',
                    ),
                    'duplicate_rows' => PayrollTimeValue::int(
                        $result['duplicate_rows'] ?? null,
                        'duplicate_rows',
                    ),
                    'replayed' => PayrollTimeValue::bool(
                        $result['replayed'] ?? false,
                        'replayed',
                    ),
                ],
            );
            return Json::ok($response, ['import' => $result], 201);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /** @param array<string,string> $args */
    public function saveManualSummary(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, 'payroll.time.write', AccessLevel::WRITE)) !== null) return $error;
        try {
            $result = $this->time->saveManualSummary($this->currentSupplierId($request), $this->routePeriod($args), $this->input($request), $this->userId($request));
            $this->auditMonth($request, 'payroll.time.manual_summary_saved', $result['month']);
            return Json::ok($response, $result);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (PayrollTimeLockedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    public function restoreEntries(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, 'payroll.time.write', AccessLevel::WRITE)) !== null) return $error;
        try {
            $result = $this->time->restoreEntries($this->currentSupplierId($request), $this->routePeriod($args), $this->input($request), $this->userId($request));
            if ($result['changed']) {
                $this->auditMonth($request, 'payroll.time.source_changed', $result['month']);
            }
            return Json::ok($response, $result);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (PayrollTimeLockedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /**
     * „Počítat ze směn" — zruší neschválené vstupy z importu docházky a přepne
     * zdroj měsíce na docházku. Ruší mzdové vstupy, proto kromě zápisu docházky
     * vyžaduje i právo na zápis mzdových vstupů. Varianta `keep_import_inputs`
     * („Zapisovat směny, částky ponechat") vstupy nemění, stačí jí docházka.
     *
     * @param array<string,string> $args
     */
    public function switchToEntries(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, 'payroll.time.write', AccessLevel::WRITE)) !== null) return $error;
        $input = $this->input($request);
        if (($input['keep_import_inputs'] ?? false) !== true
            && ($error = $this->authorize($request, $response, 'payroll.inputs.write', AccessLevel::WRITE)) !== null) return $error;
        try {
            $supplierId = $this->currentSupplierId($request);
            $result = $this->time->switchImportToEntries($supplierId, $this->routePeriod($args), $input, $this->userId($request));
            if ($result['changed']) {
                $this->auditMonth($request, 'payroll.time.source_changed', $result['month']);
            }
            $result['probable_average'] = $this->averageBatch->ensureProbableFromRateAfterTimeChange(
                $supplierId,
                PayrollTimeValue::int($result['month']['employment_id'] ?? null, 'employment_id'),
                PayrollTimeValue::string($result['month']['period_start'] ?? null, 'period_start'),
                $this->userId($request),
            );
            return Json::ok($response, $result);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (PayrollTimeLockedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (\MyInvoice\Repository\Payroll\PayrollTimeImportInputsApprovedException $e) {
            return Json::error($response, 'import_inputs_approved', $e->getMessage(), 409, ['input_ids' => $e->inputIds]);
        } catch (\MyInvoice\Repository\Payroll\PayrollInputCancellationException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), 409);
        } catch (\MyInvoice\Repository\Payroll\PayrollInputConflictException $e) {
            return Json::error($response, 'row_version_conflict', $e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    public function approve(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.approve',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $supplierId = $this->currentSupplierId($request);
            $pdo = $this->db->pdo();
            $ownsTransaction = !$pdo->inTransaction();
            if ($ownsTransaction) {
                $pdo->beginTransaction();
            }
            try {
                $month = $this->time->approve(
                    $supplierId,
                    $this->routePeriod($args),
                    $this->input($request),
                    $this->userId($request),
                );
                // Zákonné příplatky § 114 až § 118 se do mzdy promítají PRÁVĚ
                // TEĎ, ve stejné transakci jako schválení docházky, a ze stejného
                // důvodu jako náhrada mzdy při DPN v `PayrollAbsenceAction`:
                // schválení evidence je okamžik, kdy se ze skutkového stavu stává
                // nárok. Vázat to na `lock_inputs` by znamenalo, že příplatek
                // vznikne až tehdy, když už se vstupy nesmějí měnit; vázat to na
                // tlačítko v UI by znamenalo, že se na něj dá zapomenout — a to
                // je u zákonného nároku nedoplatek, který nikdo neuvidí.
                //
                // Chybějící podklad shodí i schválení docházky. Je to záměr:
                // měsíc s prací ve svátek bez sjednané zásady nebo s prací ve
                // ztíženém prostředí bez počtu vlivů NENÍ schválitelná evidence,
                // protože se z ní nedá spočítat mzda.
                $surcharges = ($month['work_source'] ?? 'entries') === 'manual_summary' ? ['skipped_reason' => 'manual_summary'] : $this->surchargeInputs->materialize(
                    $supplierId,
                    PayrollTimeValue::int($month['employment_id'] ?? null, 'employment_id'),
                    PayrollTimeValue::string($month['period_start'] ?? null, 'period_start'),
                    $this->userId($request),
                );
                // Odměna za pracovní pohotovost (§ 140 ZP) ze stejného důvodu
                // a ve stejné transakci jako příplatky.
                $standby = ($month['work_source'] ?? 'entries') === 'manual_summary' ? ['skipped_reason' => 'manual_summary'] : $this->standbyInputs->materialize(
                    $supplierId,
                    PayrollTimeValue::int($month['employment_id'] ?? null, 'employment_id'),
                    PayrollTimeValue::string($month['period_start'] ?? null, 'period_start'),
                    $this->userId($request),
                );
                if ($ownsTransaction) {
                    $pdo->commit();
                }
            } catch (\Throwable $e) {
                if ($ownsTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            $this->auditMonth($request, 'payroll.time.month_approved', $month);
            // Až po commitu a bez vlivu na odpověď: chybí-li hodinovému vztahu
            // průměr za čtvrtletí, založí se pravděpodobný výdělek ze sazby.
            $probableAverage = $this->averageBatch->ensureProbableFromRateAfterTimeChange(
                $supplierId,
                PayrollTimeValue::int($month['employment_id'] ?? null, 'employment_id'),
                PayrollTimeValue::string($month['period_start'] ?? null, 'period_start'),
                $this->userId($request),
            );
            return Json::ok($response, [
                'month' => $month,
                'surcharges' => $surcharges,
                'standby' => $standby,
                'probable_average' => $probableAverage,
            ]);
        } catch (PayrollSurchargeException $e) {
            return Json::error($response, $e->reason, $e->getMessage(), 409);
        } catch (PayrollTimeLockedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (PayrollJmhzWorkSummaryConflictException $e) {
            return Json::error(
                $response,
                'payroll_jmhz_work_summary_stale',
                $e->getMessage(),
                409,
            );
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (PayrollJmhzWorkSummaryIncompleteException $e) {
            return $this->incompleteSummary($request, $response, $args, $e);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    /**
     * Neúplný pracovní souhrn: věta jmenuje vztah, chybějící zdroj a krok,
     * odkaz otevře docházku vztahu v měsíci. Hromadné schválení posílá
     * desítky vztahů a obecná hláška nešla přiřadit k žádnému z nich.
     *
     * @param array<string,string> $args
     */
    private function incompleteSummary(
        Request $request,
        Response $response,
        array $args,
        PayrollJmhzWorkSummaryIncompleteException $e,
    ): Response {
        $employmentId = (int) ($this->input($request)['employment_id'] ?? 0);
        $period = (string) ($args['period'] ?? '');
        $label = null;
        if ($employmentId > 0) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT employee.full_name, employment.code
                   FROM payroll_employments employment
                   JOIN payroll_employees employee
                     ON employee.supplier_id = employment.supplier_id
                    AND employee.id = employment.employee_id
                  WHERE employment.supplier_id = ? AND employment.id = ?'
            );
            $stmt->execute([$this->currentSupplierId($request), $employmentId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $label = trim((string) $row['full_name']) . ' (' . trim((string) $row['code']) . ')';
            }
        }

        return Json::error(
            $response,
            'payroll_time_summary_incomplete',
            ($label === null ? '' : $label . ': ') . $e->getMessage(),
            422,
            [
                'employment_id' => $employmentId > 0 ? $employmentId : null,
                'issue_codes' => $e->codes(),
                'remediation_path' => $employmentId > 0
                    ? "/payroll/time?employment={$employmentId}&period={$period}"
                    : null,
            ],
        );
    }

    /** @param array<string,string> $args */
    public function reopen(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize(
            $request,
            $response,
            'payroll.reopen',
            AccessLevel::WRITE,
        )) !== null) {
            return $error;
        }
        try {
            $month = $this->time->reopen(
                $this->currentSupplierId($request),
                $this->routePeriod($args),
                $this->input($request),
                $this->userId($request),
            );
            $this->auditMonth($request, 'payroll.time.month_reopened', $month);
            return Json::ok($response, ['month' => $month]);
        } catch (PayrollTimeConflictException $e) {
            return $this->conflict($response, $e);
        } catch (\InvalidArgumentException $e) {
            return $this->validation($response, $e);
        }
    }

    private function authorize(
        Request $request,
        Response $response,
        string $permission,
        AccessLevel $level,
        bool $allowBearer = false,
    ): ?Response {
        if (!$allowBearer && !RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response, 'Docházka je dostupná pouze z přihlášené relace.');
        }
        $error = null;
        if (!$this->requirePermission($request, $response, $permission, $level, $error)) {
            return $error;
        }
        if (!$this->requirePayrollEnabled($request, $response, $this->access, $error)) {
            return $error;
        }
        return null;
    }

    private function validation(Response $response, \InvalidArgumentException $e): Response
    {
        return Json::error($response, 'validation_failed', $e->getMessage(), 422);
    }

    private function conflict(Response $response, PayrollTimeConflictException $e): Response
    {
        return Json::error($response, 'row_version_conflict', $e->getMessage(), 409, [
            'current_row_version' => $e->currentVersion,
        ]);
    }

    /** @return array<string,mixed> */
    private function input(Request $request): array
    {
        $parsed = $request->getParsedBody();
        if (!is_array($parsed)) {
            return [];
        }
        $result = [];
        foreach ($parsed as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    /** @param array<string,mixed> $input */
    private function string(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value)) {
            throw new \InvalidArgumentException("{$key} je povinné.");
        }
        return $value;
    }

    /** @param array<string,string> $args */
    private function routeId(array $args, string $key): int
    {
        $value = filter_var($args[$key] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($value === false) {
            throw new \InvalidArgumentException("{$key} není platné ID.");
        }
        return (int) $value;
    }

    /** @param array<string,string> $args */
    private function routePeriod(array $args): string
    {
        $period = $args['period'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}$/D', $period)) {
            throw new \InvalidArgumentException('period musí být ve formátu YYYY-MM.');
        }
        return $period;
    }

    /** @param array<string,mixed> $month */
    private function auditMonth(Request $request, string $action, array $month): void
    {
        $this->audit(
            $request,
            $action,
            'payroll_time_month',
            PayrollTimeValue::int($month['id'] ?? null, 'id'),
            [
                'employment_id' => PayrollTimeValue::int(
                    $month['employment_id'] ?? null,
                    'employment_id',
                ),
                'period_start' => PayrollTimeValue::string(
                    $month['period_start'] ?? null,
                    'period_start',
                ),
                'status' => PayrollTimeValue::string($month['status'] ?? null, 'status'),
                'revision_no' => PayrollTimeValue::int(
                    $month['revision_no'] ?? null,
                    'revision_no',
                ),
                'row_version' => PayrollTimeValue::int(
                    $month['row_version'] ?? null,
                    'row_version',
                ),
                'reason_recorded' => in_array($action, [
                    'payroll.time.month_reopened', 'payroll.time.manual_summary_saved', 'payroll.time.source_changed',
                ], true),
            ],
        );
    }

    /** @param array<string,mixed> $payload */
    private function audit(
        Request $request,
        string $action,
        string $entityType,
        int $entityId,
        array $payload,
    ): void {
        $this->logger->log(
            $action,
            $this->userId($request),
            $entityType,
            $entityId,
            $payload,
            $this->ipMatcher->clientIpFromRequest($this->serverParams($request)),
            $request->getHeaderLine('User-Agent'),
            $this->currentSupplierId($request),
        );
    }

    /** @return array<string,mixed> */
    private function serverParams(Request $request): array
    {
        $result = [];
        foreach ($request->getServerParams() as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }
        return $result;
    }
}
