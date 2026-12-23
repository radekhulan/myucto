<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice\Approval;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Repository\PurchaseInvoiceApprovalRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalHandoff;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalRecurringReview;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseInvoiceApprovalService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Schvalování přijatých dokladů manažerem střediska (F6) — interní API.
 *
 *   GET  /api/purchase-invoice-approvals?status=pending|decided&scope=mine|all&page=N
 *   GET  /api/purchase-invoice-approvals/count               — čekající schválení přihlášeného
 *   POST /api/purchase-invoice-approvals/{id}/decide         — {decision, comment?}
 *   POST /api/purchase-invoice-approvals/{id}/remind         — připomínka e-mailem hned
 *   GET  /api/purchase-invoices/{id}/approvals               — kola + co doklad vyžaduje
 *   POST /api/purchase-invoices/{id}/approvals/request       — nové kolo
 *   POST /api/purchase-invoices/{id}/approvals/cancel        — zrušit čekající kolo
 *
 * RBAC: schránka a rozhodnutí = `purchase_invoices.approve` (čtení — jde přidělit
 * i roli jen pro čtení), rozhodnout jde jen VLASTNÍ schválení. Pohled `scope=all`
 * a připomínka = účetní (`purchase_invoices` zápis); odeslání / zrušení kola =
 * `purchase_invoices.transition`. Vše v rámci aktuální firmy.
 */
final class PurchaseInvoiceApprovalAction
{
    private const PER_PAGE = 50;

    public function __construct(
        private readonly PurchaseInvoiceApprovalService $service,
        private readonly PurchaseInvoiceApprovalRepository $repo,
        private readonly IpMatcher $ipMatcher,
        private readonly PurchaseApprovalWorkflowSettingsRepository $settings,
        private readonly PurchaseApprovalHandoff $handoffs,
        private readonly PurchaseApprovalRecurringReview $recurring,
        private readonly \MyInvoice\Service\Procurement\ProcurementSettings $procurement,
        private readonly \MyInvoice\Service\Procurement\ProcurementApprovalStore $purchases,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $status = ($q['status'] ?? 'pending') === 'decided' ? 'decided' : 'pending';
        $scope = ($q['scope'] ?? 'mine') === 'all' ? 'all' : 'mine';
        $supplierId = SupplierGuard::currentId($request);
        $managed = $this->settings->options($supplierId)['managed'];
        if ($scope === 'all' && (!RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::WRITE)
                || ($managed && RequestAuthorization::isClientType($request)))) {
            return Json::error($response, 'forbidden_permission', 'Přehled všech schválení vidí jen účetní.', 403);
        }
        $page = max(1, (int) ($q['page'] ?? 1));
        $result = $this->repo->inbox(
            $supplierId,
            $scope === 'mine' ? $this->userId($request) : null,
            $status,
            $page,
            self::PER_PAGE,
            $managed,
        );
        return Json::ok($response, [
            'data' => array_map([PurchaseInvoiceApprovalService::class, 'serialize'], $result['rows']),
            'meta' => [
                'total' => $result['total'],
                'page' => $page,
                'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            ],
        ]);
    }

    public function count(Request $request, Response $response): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $canApprove = RequestAuthorization::allows($request, 'purchase_invoices.approve', AccessLevel::READ);
        $canWorkQueue = $this->canWorkQueue($request);
        if (!RequestAuthorization::actsAsSession($request) || RequestAuthorization::isClientType($request)
            || (!$canApprove && !$canWorkQueue && !RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ))) {
            return Json::error($response, 'forbidden_permission', 'Schvalování dokladů není pro tuto roli dostupné.', 403);
        }
        $managed = $this->settings->options($supplierId)['managed'];
        $procurement = $managed ? $this->procurement->get($supplierId) : null;
        $pending = $canApprove ? $this->repo->pendingCountForApprover($supplierId, $this->userId($request)) : 0;
        if ($canApprove && !empty($procurement['enabled'])) {
            $pending += $this->purchases->taskCount($supplierId, $this->userId($request), $procurement['contracts_enabled']);
        }
        return Json::ok($response, [
            'supplier_id' => $supplierId,
            'pending' => $pending,
            'workflow_enabled' => $this->service->workflowEnabledFor($supplierId),
            'managed_enabled' => $managed,
            'procurement_enabled' => $procurement['enabled'] ?? false,
            'procurement_alerts_enabled' => !empty($procurement['enabled']) && $procurement['alerts_enabled'],
            'can_work_queue' => $managed && $canWorkQueue,
        ]);
    }

    public function workQueue(Request $request, Response $response): Response
    {
        if (!$this->canWorkQueue($request)) {
            return Json::error($response, 'forbidden_permission', 'Fronta oběhu je dostupná účetním této firmy.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        if (!$this->settings->options($supplierId)['managed']) {
            return Json::error($response, 'not_found', 'Řízený oběh dokladů není zapnutý.', 404);
        }
        $query = $request->getQueryParams();
        $filters = [];
        $choices = [
            'state' => ['intervention', 'waiting', 'accountant', 'discussion', 'payment', 'done'],
            'case_status' => ['blocked', 'returned', 'rejected'],
            'due' => ['overdue', 'soon', 'later'],
            'dimensions' => ['without', 'with'],
            'document_kind' => ['invoice', 'receipt', 'credit_note', 'advance', 'tax_document'],
            'insights' => ['1'],
        ];
        foreach ($choices as $key => $values) {
            if (!isset($query[$key])) continue;
            if (!in_array($query[$key], $values, true)) {
                return Json::error($response, 'validation_failed', "Neplatný filtr $key.", 422);
            }
            $filters[$key] = $query[$key];
        }
        foreach (['page', 'owner_user_id', 'vendor_id'] as $key) {
            if (!isset($query[$key])) continue;
            $number = filter_var($query[$key], FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => $key === 'page' ? 1000000 : PHP_INT_MAX],
            ]);
            if ($number === false) {
                return Json::error($response, 'validation_failed', "Neplatný filtr $key.", 422);
            }
            $filters[$key] = $number;
        }
        if (isset($query['search'])) {
            if (!is_string($query['search']) || mb_strlen($query['search']) > 150) {
                return Json::error($response, 'validation_failed', 'Hledaný text může mít nejvýše 150 znaků.', 422);
            }
            $search = trim($query['search']);
            if ($search !== '') $filters['search'] = $search;
        }
        $page = (int) ($filters['page'] ?? 1);
        $result = $this->repo->workQueue($supplierId, $filters, $page, self::PER_PAGE);
        return Json::ok($response, [
            'data' => array_map(self::serializeCase(...), $result['rows']),
            'meta' => [
                'total' => $result['total'],
                'page' => $page,
                'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            ],
            'insights' => $result['insights'],
        ]);
    }

    public function recurringReview(Request $request, Response $response, array $args): Response
    {
        if (!$this->canWorkQueue($request)) {
            return Json::error($response, 'forbidden_permission', 'Kontrola výdajů je dostupná účetním této firmy.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        if (!$this->settings->options($supplierId)['managed']) {
            return Json::error($response, 'not_found', 'Řízený oběh dokladů není zapnutý.', 404);
        }
        $limit = $request->getQueryParams()['limit'] ?? null;
        if ($limit !== null && (!is_string($limit) || !preg_match('/\A\d{1,12}(?:\.\d{1,2})?\z/D', $limit))) {
            return Json::error($response, 'validation_failed', 'Zadejte nezápornou částku s přesností na dvě desetinná místa.', 422);
        }
        $review = $this->recurring->review($supplierId, (int) ($args['id'] ?? 0), $limit);
        return $review === null
            ? Json::error($response, 'not_found', 'Přijatá faktura nenalezena.', 404)
            : Json::ok($response, $review);
    }

    private function canWorkQueue(Request $request): bool
    {
        return RequestAuthorization::actsAsSession($request) && !RequestAuthorization::isClientType($request)
            && RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::WRITE);
    }

    private static function serializeCase(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'vendor_id' => (int) $row['vendor_id'],
            'document_number' => $row['document_number'],
            'supplier_name' => $row['supplier_name'],
            'document_kind' => $row['document_kind'],
            'due_date' => $row['due_date'],
            'total_without_vat' => (float) $row['total_without_vat'],
            'total_with_vat' => (float) $row['total_with_vat'],
            'currency' => $row['currency'],
            'invoice_status' => $row['invoice_status'],
            'approval_status' => $row['approval_status'],
            'case_status' => $row['case_status'],
            'since' => $row['since'],
            'age_days' => max(0, (int) $row['age_days']),
            'overdue' => (bool) $row['overdue'],
            'requester' => $row['requester_id'] === null ? null : [
                'id' => (int) $row['requester_id'],
                'name' => (string) $row['requester_name'],
            ],
            'issues' => $row['issues'] === null ? [] : json_decode($row['issues'], true, flags: JSON_THROW_ON_ERROR),
            'comment' => $row['comment'],
            'tasks' => $row['tasks'],
        ];
    }

    public function decide(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        return $this->run($response, fn (): array => $this->service->decide(
            SupplierGuard::currentId($request),
            (int) ($args['id'] ?? 0),
            (string) ($body['decision'] ?? ''),
            isset($body['comment']) && is_scalar($body['comment']) ? (string) $body['comment'] : null,
            'app',
            $this->userId($request),
            $this->ip($request),
            $request->getHeaderLine('User-Agent'),
        ));
    }

    public function remind(Request $request, Response $response, array $args): Response
    {
        return $this->run($response, function () use ($request, $args): array {
            $id = (int) ($args['id'] ?? 0);
            $supplierId = SupplierGuard::currentId($request);
            $this->service->remind($supplierId, $id, $this->userId($request));
            return PurchaseInvoiceApprovalService::serialize((array) $this->repo->find($supplierId, $id));
        });
    }

    public function handoff(Request $request, Response $response, array $args): Response
    {
        if (!$this->canWorkQueue($request) || !RequestAuthorization::allows($request, 'purchase_invoices.transition', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden_permission', 'Schvalovací úkol smí předat jen oprávněný pracovník.', 403);
        }
        $body = (array) $request->getParsedBody();
        return $this->run($response, fn (): array => $this->handoffs->transfer(
            SupplierGuard::currentId($request), (int) ($args['id'] ?? 0), $this->userId($request),
            is_string($body['reason'] ?? null) ? $body['reason'] : '',
        ));
    }

    public function forInvoice(Request $request, Response $response, array $args): Response
    {
        if ($deny = $this->sessionOnly($request, $response)) {
            return $deny;
        }
        return $this->run($response, fn (): array => $this->visibleOverview($request, $this->service->overview(
            SupplierGuard::currentId($request),
            $this->invoiceId($request, $args),
            $this->userId($request),
        )));
    }

    public function request(Request $request, Response $response, array $args): Response
    {
        if ($deny = $this->sessionOnly($request, $response)) {
            return $deny;
        }
        return $this->run($response, fn (): array => $this->visibleOverview($request, $this->service->request(
            SupplierGuard::currentId($request),
            $this->invoiceId($request, $args),
            $this->userId($request),
            $this->ip($request),
            $request->getHeaderLine('User-Agent'),
        )));
    }

    public function cancel(Request $request, Response $response, array $args): Response
    {
        if ($deny = $this->sessionOnly($request, $response)) {
            return $deny;
        }
        return $this->run($response, fn (): array => $this->visibleOverview($request, $this->service->cancel(
            SupplierGuard::currentId($request),
            $this->invoiceId($request, $args),
            $this->userId($request),
            $this->ip($request),
            $request->getHeaderLine('User-Agent'),
            !RequestAuthorization::isClientType($request),
        )));
    }

    private function visibleOverview(Request $request, array $overview): array
    {
        if (RequestAuthorization::isClientType($request) && isset($overview['workflow'])) {
            unset($overview['workflow']);
            $overview['data'] = array_values(array_filter($overview['data'], static fn (array $row): bool => !isset($row['workflow_group_id'])));
        }
        return $overview;
    }

    /**
     * Interní API: cesty pod /api/purchase-invoices jsou jinak dostupné i API tokenem,
     * schvalování ale do veřejného API nepatří (odeslání ke schválení přes API řeší
     * přechod do stavu „přijato").
     */
    private function sessionOnly(Request $request, Response $response): ?Response
    {
        return RequestAuthorization::actsAsSession($request)
            ? null
            : Json::error($response, 'forbidden', 'Tato operace vyžaduje přihlášenou relaci.', 403);
    }

    /** @param callable():array<string,mixed> $fn */
    private function run(Response $response, callable $fn): Response
    {
        try {
            return Json::ok($response, $fn());
        } catch (PurchaseApprovalException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
    }

    /** @param array<string,string> $args */
    private function invoiceId(Request $request, array $args): int
    {
        $id = (int) ($args['id'] ?? 0);
        $stmtOk = $id > 0 && $this->repo->invoiceExists(SupplierGuard::currentId($request), $id);
        if (!$stmtOk) {
            throw new PurchaseApprovalException('not_found', 'Přijatá faktura nenalezena.', 404);
        }
        return $id;
    }

    private function userId(Request $request): int
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        return (int) ($user['id'] ?? 0);
    }

    private function ip(Request $request): string
    {
        return $this->ipMatcher->clientIpFromRequest($request->getServerParams());
    }
}
