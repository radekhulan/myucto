<?php

declare(strict_types=1);

namespace MyInvoice\Action\Automation;

use MyInvoice\Http\Json;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Automation\AutomationRecommendationApplier;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Stav doporučení aktivní firmy (nenabízet, odložit, vrátit) a hromadné založení pravidel. */
final class AutomationRecommendationStateAction
{
    private const MAX_IDS = 200;

    public function __construct(private readonly AutomationRecommendationApplier $applier) {}

    public function apply(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::allows($request, 'bank.rules', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $ids = $this->ids($body['ids'] ?? null);
        if ($ids === null || $ids === []) {
            return Json::error($response, 'ids_required', 'Vyberte alespoň jedno doporučení.', 422);
        }
        $groups = [];
        foreach ((array) ($body['groups'] ?? []) as $id => $choice) {
            if (!is_string($id) || !is_array($choice)) {
                return Json::error($response, 'invalid_groups', 'Neplatná volba skupiny doporučení.', 422);
            }
            $mode = $choice['mode'] ?? 'single';
            $members = isset($choice['members']) ? $this->ids($choice['members']) : null;
            if (!in_array($mode, ['single', 'members'], true) || (isset($choice['members']) && $members === null)
                || (isset($choice['name']) && !is_string($choice['name']))) {
                return Json::error($response, 'invalid_groups', 'Neplatná volba skupiny doporučení.', 422);
            }
            $groups[$id] = ['mode' => $mode] + ($members === null ? [] : ['members' => $members])
                + (isset($choice['name']) ? ['name' => (string) $choice['name']] : []);
        }
        try {
            $result = $this->applier->apply($this->supplierId($request), $this->userId($request), $ids, $groups, $request->getHeaderLine('User-Agent'));
        } catch (\DomainException $e) {
            return $e->getMessage() === 'too_many_rules'
                ? Json::error($response, 'too_many_rules', 'Najednou lze založit nejvýše ' . AutomationRecommendationApplier::MAX_RULES . ' pravidel.', 422)
                : Json::error($response, 'recommendations_not_found', 'Vybraná doporučení už neplatí, obnovte seznam.', 404);
        }
        return Json::ok($response, $result);
    }

    public function dismiss(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $ids = $this->ids($body['ids'] ?? null);
        $status = $body['status'] ?? 'dismissed';
        $until = $body['until'] ?? null;
        if ($ids === null || $ids === [] || !in_array($status, ['dismissed', 'snoozed'], true)) {
            return Json::error($response, 'invalid_body', 'Neplatný požadavek.', 422);
        }
        if ($status === 'snoozed') {
            $until = is_string($until) && $until !== '' ? $until : date('Y-m-d', strtotime('+30 days'));
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $until);
            if ($date === false || $date->format('Y-m-d') !== $until || $until <= date('Y-m-d')) {
                return Json::error($response, 'invalid_until', 'Datum odložení musí být v budoucnosti.', 422);
            }
        }
        $count = $this->applier->dismiss($this->supplierId($request), $this->userId($request), $ids, $status, $status === 'snoozed' ? $until : null);
        return Json::ok($response, ['updated' => $count]);
    }

    public function restore(Request $request, Response $response): Response
    {
        $ids = $this->ids(((array) ($request->getParsedBody() ?? []))['ids'] ?? null);
        if ($ids === null || $ids === []) {
            return Json::error($response, 'invalid_body', 'Neplatný požadavek.', 422);
        }
        return Json::ok($response, ['updated' => $this->applier->restore($this->supplierId($request), $ids)]);
    }

    /** @return list<string>|null */
    private function ids(mixed $raw): ?array
    {
        if (!is_array($raw) || count($raw) > self::MAX_IDS) {
            return null;
        }
        $ids = [];
        foreach ($raw as $id) {
            if (!is_string($id) || !preg_match('/^[a-z_]+:[A-Za-z0-9:]{1,100}$/D', $id)) {
                return null;
            }
            $ids[] = $id;
        }
        return array_values(array_unique($ids));
    }

    private function supplierId(Request $request): int
    {
        return (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
    }

    private function userId(Request $request): int
    {
        return (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
    }
}
