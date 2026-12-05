<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Repository\Payroll\PayrollEmployerSettingsConflictException;
use MyInvoice\Repository\Payroll\PayrollEmployerSettingsRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Payroll\PayrollEmployerLegacyIdentifierCarryOver;
use MyInvoice\Service\Payroll\PayrollEmployerSettingsValidator;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\PayrollOfficeVariableSymbolInvalidException;
use MyInvoice\Service\Payroll\Submission\Sickness\SicknessCaseFromAbsenceService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollEmployerSettingsAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly PayrollEmployerSettingsRepository $settings,
        private readonly PayrollEmployerSettingsValidator $validator,
        private readonly PayrollModuleAccess $access,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly PayrollEmployerLegacyIdentifierCarryOver $legacyIdentifiers,
        private readonly SicknessCaseFromAbsenceService $sicknessCases,
        private readonly AccountingModeRepository $accountingModes,
    ) {}

    public function get(Request $request, Response $response): Response
    {
        $error = null;
        if (!$this->requireSession($request, $response, $error)) {
            return $this->errorResponse($error);
        }
        if (!$this->requirePermission($request, $response, 'payroll.settings', AccessLevel::READ, $error)) {
            return $this->errorResponse($error);
        }
        if (!$this->requirePayrollEnabled($request, $response, $this->access, $error)) {
            return $this->errorResponse($error);
        }

        $supplierId = $this->currentSupplierId($request);
        return Json::ok($response, ['settings' => $this->settings->get($supplierId) + [
            'posting_accounts_required' => $this->requiresPostingAccounts($supplierId),
        ]]);
    }

    public function onboardingDefaults(Request $request, Response $response): Response
    {
        $error = null;
        if (!$this->requireSession($request, $response, $error)
            || !$this->requirePermission($request, $response, 'payroll', AccessLevel::READ, $error)
            || !$this->requirePayrollEnabled($request, $response, $this->access, $error)) {
            return $this->errorResponse($error);
        }

        $settings = $this->settings->get($this->currentSupplierId($request));
        $offices = [];
        $defaultOfficeId = null;
        foreach ($settings['offices'] as $office) {
            if (!$office['is_active']) {
                continue;
            }
            $offices[] = ['id' => $office['id'], 'code' => $office['code'], 'name' => $office['name']];
            if ($office['code'] === $settings['default_office_code']) {
                $defaultOfficeId = $office['id'];
            }
        }

        return Json::ok($response, [
            'default_office_id' => $defaultOfficeId,
            'default_health_insurer_code' => $settings['default_health_insurer_code'],
            'offices' => $offices,
        ]);
    }

    public function put(Request $request, Response $response): Response
    {
        $error = null;
        if (!$this->requireSession($request, $response, $error)) {
            return $this->errorResponse($error);
        }
        if (!$this->requirePermission($request, $response, 'payroll.settings', AccessLevel::WRITE, $error)) {
            return $this->errorResponse($error);
        }
        if (!$this->requirePayrollEnabled($request, $response, $this->access, $error)) {
            return $this->errorResponse($error);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $version = filter_var($body['row_version'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0],
        ]);
        if ($version === false) {
            return Json::error(
                $response,
                'validation_failed',
                'row_version musí být nezáporné celé číslo.',
                422,
            );
        }

        $supplierId = $this->currentSupplierId($request);
        $postingRequired = $this->requiresPostingAccounts($supplierId);
        try {
            $normalized = $this->validator->validate($supplierId, $body, $postingRequired);
            $this->validator->assertChangedTestVariableSymbols(
                $normalized['offices'],
                $this->settings->get($supplierId)['offices'],
            );
            $settings = $this->settings->save($supplierId, $normalized, (int) $version);
        } catch (PayrollOfficeVariableSymbolInvalidException $e) {
            return Json::error($response, 'payroll_office_variable_symbol_invalid', $e->getMessage(), 422, [
                'office_code' => $e->officeCode,
                'field' => $e->field,
                'reason' => $e->reason,
            ]);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (PayrollEmployerSettingsConflictException $e) {
            return Json::error($response, 'row_version_conflict', $e->getMessage(), 409, [
                'current_row_version' => $e->currentVersion,
            ]);
        }
        // Identifikátory, které firma dosud vedla v Nastavení firmy, se doplní do
        // prázdných míst až teď, kdy nastavení zaměstnavatele existuje.
        if ($this->legacyIdentifiers->settle($supplierId, $this->userId($request))['carried'] !== []) {
            $settings = $this->settings->get($supplierId);
        }
        // Případy dávek přeskočené při schválení absence kvůli chybějícímu
        // kódu OSSZ vzniknou hned, jak kód přibude (§ 97 lhůta běží dál).
        $this->sicknessCases->settleApprovedWithoutCase($supplierId, $this->userId($request));

        $this->logger->log(
            'payroll.employer_settings.updated',
            $this->userId($request),
            'payroll_employer_settings',
            $supplierId,
            [
                'row_version' => $settings['row_version'],
                'default_office_code' => $settings['default_office_code'],
                'office_count' => count($settings['offices']),
            ],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );

        return Json::ok($response, ['settings' => $settings + ['posting_accounts_required' => $postingRequired]]);
    }

    private function requiresPostingAccounts(int $supplierId): bool
    {
        return $this->accountingModes->forDate($supplierId, date('Y-m-d')) === 'double_entry';
    }

    private function requireSession(
        Request $request,
        Response $response,
        ?Response &$error,
    ): bool {
        if (!RequestAuthorization::actsAsSession($request)) {
            $error = Json::sessionRequired($response);
            return false;
        }
        $error = null;
        return true;
    }

    private function errorResponse(?Response $error): Response
    {
        return $error ?? throw new \LogicException('Chybí chybová HTTP odpověď.');
    }
}
