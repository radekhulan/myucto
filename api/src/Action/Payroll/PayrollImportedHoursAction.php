<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\Payroll\PayrollTimeConflictException;
use MyInvoice\Repository\Payroll\PayrollTimeLockedException;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Payroll\Absence\AverageEarningBatchService;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\PayrollYearClosedException;
use MyInvoice\Service\Payroll\Time\PayrollImportedHourlyConversion;
use MyInvoice\Service\Payroll\Time\PayrollJmhzWorkSummaryConflictException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollImportedHoursAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly PayrollImportedHourlyConversion $hourlyConversion,
        private readonly PayrollModuleAccess $access,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly AverageEarningBatchService $averageBatch,
    ) {}

    /** @param array<string,string> $args */
    public function __invoke(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response, 'Přepočet je dostupný pouze z přihlášené relace.');
        }
        $error = null;
        if (!$this->requirePayrollEnabled($request, $response, $this->access, $error)) {
            return $error ?? throw new \LogicException('Chybí odpověď brány mzdového modulu.');
        }
        foreach (['payroll.time.write', 'payroll.inputs.write', 'payroll.approve'] as $permission) {
            if (($error = $this->authorize($request, $response, $permission)) !== null) return $error;
        }
        $supplierId = $this->currentSupplierId($request);
        $employmentId = (int) $args['employmentId'];
        $period = (string) $args['period'];
        try {
            $preview = $this->hourlyConversion->preview($supplierId, $employmentId, $period);
            if ($preview['needs_terms'] && ($error = $this->authorize($request, $response, 'payroll.employment.write')) !== null) return $error;
            if ($preview['month_approved'] && ($error = $this->authorize($request, $response, 'payroll.reopen')) !== null) return $error;
            if ($request->getMethod() === 'GET') return Json::ok($response, $preview);

            $input = (array) $request->getParsedBody();
            $token = $input['token'] ?? null;
            $rate = $input['hourly_rate_minor'] ?? null;
            $basis = $input['basis'] ?? null;
            $worked = $input['worked_duration_units'] ?? null;
            $days = $input['worked_days'] ?? null;
            if (($input['confirm_ordinary_month'] ?? null) !== true || !is_string($token)
                || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1 || ($rate !== null && !is_int($rate))
                || ($basis !== null && !is_string($basis)) || !is_int($worked) || ($days !== null && !is_int($days))) {
                throw new \InvalidArgumentException('Zkontrolujte náhled a potvrďte, že v měsíci nebyly přesčasy, příplatky ani nepřítomnosti.');
            }
            $result = $this->hourlyConversion->convert($supplierId, $employmentId, $period, $token, [
                'hourly_rate_minor' => $rate, 'basis' => $basis, 'worked_duration_units' => $worked, 'worked_days' => $days,
            ],
                $this->userId($request), $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'));
            $this->audit($request, 'payroll.time.month_approved', 'payroll_time_month', $result['month']['id'], [
                'period_start' => $result['month']['period_start'], 'employment_id' => $employmentId,
                'revision_no' => $result['month']['revision_no'], 'source' => 'hourly_conversion',
            ]);
            if ($result['cancelled_input_id'] !== null) {
                $this->audit($request, 'payroll.input.cancelled', 'payroll_input', $result['cancelled_input_id'], [
                    'period_start' => $result['month']['period_start'], 'employment_id' => $employmentId, 'source' => 'hourly_conversion',
                ]);
            }
            $this->averageBatch->ensureProbableFromRateAfterTimeChange($supplierId, $employmentId, $result['month']['period_start'], $this->userId($request));
            return Json::ok($response, $result);
        } catch (PayrollTimeConflictException $e) {
            return Json::error($response, 'row_version_conflict', $e->getMessage(), 409, ['current_row_version' => $e->currentVersion]);
        } catch (\MyInvoice\Repository\Payroll\PayrollEmploymentConflictException|\MyInvoice\Repository\Payroll\PayrollInputConflictException|PayrollJmhzWorkSummaryConflictException $e) {
            return Json::error($response, 'row_version_conflict', 'Podklady se změnily. Obnovte náhled přepočtu.', 409);
        } catch (PayrollTimeLockedException|\MyInvoice\Service\Payroll\PayrollRunClosedException $e) {
            return Json::error($response, 'payroll_time_locked', $e->getMessage(), 409);
        } catch (PayrollYearClosedException $e) {
            return self::yearClosedError($response, $e);
        } catch (\OutOfBoundsException $e) {
            return Json::error($response, 'not_found', $e->getMessage(), 404);
        } catch (\DomainException $e) {
            return Json::error($response, 'payroll_hourly_conversion_needs_review', $e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (\PDOException $e) {
            if (!TransactionFailure::lockConflict($e)) throw $e;
            return Json::error($response, 'row_version_conflict', 'Podklady právě zpracovává jiný požadavek. Obnovte náhled přepočtu.', 409);
        }
    }

    private function authorize(Request $request, Response $response, string $permission): ?Response
    {
        $error = null;
        if (!$this->requirePermission($request, $response, $permission, AccessLevel::WRITE, $error)) {
            return $error ?? throw new \LogicException('Chybí chybová odpověď oprávnění.');
        }
        return null;
    }

    /** @param array<string,mixed> $payload */
    private function audit(Request $request, string $action, string $entityType, int $entityId, array $payload): void
    {
        $this->logger->log(
            $action, $this->userId($request), $entityType, $entityId, $payload,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'), $this->currentSupplierId($request),
        );
    }
}
