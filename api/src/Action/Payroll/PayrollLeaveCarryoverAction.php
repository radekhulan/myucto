<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Payroll\Absence\PayrollLeaveCarryoverService;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\PayrollYearClosedException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollLeaveCarryoverAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly PayrollLeaveCarryoverService $carryover,
        private readonly PayrollModuleAccess $access,
    ) {}

    public function candidates(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, 'payroll', AccessLevel::READ)) !== null) {
            return $error;
        }
        try {
            $items = $this->carryover->candidates(
                $this->currentSupplierId($request),
                (int) ($request->getQueryParams()['year'] ?? 0),
            );
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }

        return Json::ok($response, ['items' => $items]);
    }

    public function apply(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, 'payroll.time.write', AccessLevel::WRITE)) !== null) {
            return $error;
        }
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        try {
            $created = $this->carryover->apply(
                $this->currentSupplierId($request),
                is_int($body['year'] ?? null) ? $body['year'] : 0,
                self::items($body['items'] ?? null),
                $this->userId($request),
            );
        } catch (PayrollYearClosedException $e) {
            return self::yearClosedError($response, $e);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (\DomainException $e) {
            return Json::error($response, 'leave_carryover_changed', $e->getMessage(), 409);
        }

        return Json::ok($response, ['created' => $created], 201);
    }

    private function authorize(Request $request, Response $response, string $permission, AccessLevel $level): ?Response
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response);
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

    /** @return list<array{employment_id:int,minutes:int}> */
    private static function items(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \InvalidArgumentException('Výběr pracovních vztahů není platný.');
        }
        $items = [];
        foreach ($value as $item) {
            if (!is_array($item) || !is_int($item['employment_id'] ?? null) || !is_int($item['minutes'] ?? null)) {
                throw new \InvalidArgumentException('Výběr pracovních vztahů není platný.');
            }
            $items[] = ['employment_id' => $item['employment_id'], 'minutes' => $item['minutes']];
        }

        return $items;
    }
}
