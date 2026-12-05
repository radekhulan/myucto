<?php

declare(strict_types=1);

namespace MyInvoice\Action\Document;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\CompanyMessageRepository;
use MyInvoice\Repository\CompanyMessageWorkloadRepository;
use MyInvoice\Security\RequestAuthorization;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CompanyMessageWorkloadAction
{
    public function __construct(
        private readonly CompanyMessageRepository $messages,
        private readonly CompanyMessageWorkloadRepository $workload,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);

        $supplierId = SupplierGuard::currentId($request);
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        $client = RequestAuthorization::isClientType($request);
        $unread = $this->messages->unreadCounts([$supplierId], $userId, $client);
        $workflow = $this->workload->counts([$supplierId], $userId, $client);
        return Json::ok($response, [
            'unread_topics' => $unread[$supplierId] ?? 0,
            'action_required' => $workflow[$supplierId][$client ? 'waiting_client' : 'staff_action'] ?? 0,
            'overdue' => $workflow[$supplierId]['overdue'] ?? 0,
        ]);
    }
}
