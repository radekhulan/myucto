<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai;

use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\PermissionResolver;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Document\DocumentViewerResolver;
use MyInvoice\Service\Mcp\ClientMcpToolPolicy;
use MyInvoice\Service\Mcp\McpInstanceToolFilter;
use MyInvoice\Service\Mcp\StaffMcpToolPolicy;
use Psr\Http\Message\ServerRequestInterface;

final class AiAssistantHistoryAccess
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly PermissionResolver $roles,
        private readonly ClientMcpToolPolicy $clientTools,
        private readonly StaffMcpToolPolicy $staffTools,
        private readonly McpInstanceToolFilter $instanceTools,
    ) {}

    public function forRequest(ServerRequestInterface $request): AiAssistantHistoryScope
    {
        $role = $this->roles->resolve($request);
        $permissions = $role->permissions;
        ksort($permissions);
        $session = RequestAuthorization::isSessionAuth($request);
        $tools = [];
        if ($session && $role->isActive) {
            $tools = $role->isClientType() ? $this->clientTools->allowed($request)
                : $this->staffTools->allowedForCurrentCompany($request);
            if ($tools === null && !$role->isCompanyAdmin()) {
                $tools = [];
            }
        }
        return new AiAssistantHistoryScope(
            $this->documents,
            DocumentViewerResolver::fromRequest($request),
            $session && RequestAuthorization::allows($request, 'documents', AccessLevel::READ),
            hash('sha256', json_encode([$role->id, $role->type, $role->systemKey, $role->isActive, $permissions], JSON_THROW_ON_ERROR)),
            $session && $role->isActive && !$role->isClientType(),
            $tools,
            $this->instanceTools->unavailable(),
        );
    }
}
