<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai\Assistant;

use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Automation\AutomationFeedService;
use MyInvoice\Service\Automation\AutomationRecommendationJobService;
use MyInvoice\Service\Automation\UnevaluatedBankMovements;
use Psr\Http\Message\ServerRequestInterface as Request;

final class AssistantRuleDiagnostics
{
    public function __construct(
        private readonly AccountingModeRepository $modes,
        private readonly AutomationFeedService $automation,
        private readonly AutomationRecommendationJobService $jobs,
        private readonly UnevaluatedBankMovements $movements,
    ) {}

    public function catalogForRequest(Request $request): AssistantRuleCatalog
    {
        $supplierId = SupplierGuard::currentId($request);
        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        if (!RequestAuthorization::isSessionAuth($request) || $supplierId <= 0 || $userId <= 0) {
            return new AssistantRuleCatalog();
        }
        return new AssistantRuleCatalog(diagnose: fn (string $id): ?array => $this->verify($request, $supplierId, $userId, $id));
    }

    /** @return array<string,mixed>|null */
    private function verify(Request $request, int $supplierId, int $userId, string $id): ?array
    {
        try {
            return match ($id) {
                'automation.bank_evaluation' => $this->automationState($request, $supplierId, $userId),
                'cash.ai_receipts' => $this->receiptsState($request, $supplierId),
                default => null,
            };
        } catch (\Exception) {
            return ['available' => false, 'reason' => 'Podmínky se v aktuální firmě nepodařilo načíst.'];
        }
    }

    /** @return array<string,mixed> */
    private function automationState(Request $request, int $supplierId, int $userId): array
    {
        if (!RequestAuthorization::allows($request, 'accounting')
            || !in_array($supplierId, $this->automation->allowedSupplierIds(
                $userId, RequestAuthorization::isSuperadmin($request), $supplierId, $request,
            ), true)) {
            return ['available' => false, 'reason' => 'K údajům Automatu aktuální firmy nemáte přístup.'];
        }

        $enabled = $this->modes->hasDoubleEntry($supplierId);
        $canWrite = RequestAuthorization::allows($request, 'bank.rules', AccessLevel::WRITE);
        $checks = [
            'double_entry' => ['label' => 'Podvojné účetnictví dostupné pro Automat', 'passed' => $enabled],
            'bank_rules_write' => ['label' => 'Oprávnění vyhodnotit bankovní pohyby', 'passed' => $canWrite],
        ];
        if (!$enabled) {
            return ['available' => true, 'checks' => array_values($checks)];
        }

        $count = $this->movements->countBySupplier([$supplierId])[$supplierId]['count'] ?? 0;
        $job = $this->jobs->latest($supplierId);
        $checks['has_candidates'] = ['label' => 'Existují nevyhodnocené pohyby', 'passed' => $count > 0];
        $checks['idle'] = ['label' => 'Neběží jiné vyhodnocení', 'passed' => !in_array($job['status'] ?? null, ['queued', 'running'], true)];
        return ['available' => true, 'checks' => array_values($checks), 'candidate_count' => $count];
    }

    /** @return array<string,mixed> */
    private function receiptsState(Request $request, int $supplierId): array
    {
        $staff = !RequestAuthorization::isClientType($request);
        $canExtract = $staff && RequestAuthorization::allows($request, 'purchase_invoices.extract', AccessLevel::WRITE);
        $canReceive = $staff && RequestAuthorization::allows($request, 'cash', AccessLevel::READ);
        foreach (['cash.document.write', 'purchase_invoices', 'purchase_invoices.transition', 'documents.upload', 'documents.move'] as $permission) {
            $canReceive = $canReceive && RequestAuthorization::allows($request, $permission, AccessLevel::WRITE);
        }
        $canReceive = $canReceive && RequestAuthorization::allows($request, 'documents');
        $checks = [
            ['label' => 'Oprávnění vytěžit přijatý doklad', 'passed' => $canExtract],
            ['label' => 'Oprávnění přijmout účtenku a připojit originál', 'passed' => $canReceive],
        ];
        if ($staff && RequestAuthorization::allows($request, 'cash')) {
            $mode = $this->modes->forDate($supplierId, date('Y-m-d'));
            $checks[] = ['label' => 'Režim firmy umožňuje pokladnu', 'passed' => in_array($mode, ['double_entry', 'tax_evidence'], true)];
        }
        return ['available' => true, 'checks' => $checks];
    }
}
