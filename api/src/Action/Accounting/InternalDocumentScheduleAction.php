<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\InternalDocumentException;
use MyInvoice\Service\Accounting\Recurring\InternalDocumentScheduleService;
use MyInvoice\Service\Accounting\Recurring\RecurringEntryDetector;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Opakované interní doklady (Účetnictví → Interní doklady → Opakování).
 *
 *   GET    /api/accounting/internal-documents/schedules                       - přehled rozvrhů
 *   POST   /api/accounting/internal-documents/schedules                       - nový rozvrh
 *   POST   /api/accounting/internal-documents/schedules/preview               - náhled termínů a popisů
 *   GET    /api/accounting/internal-documents/schedules/candidates            - návrhy z historie ručních zápisů
 *   POST   /api/accounting/internal-documents/schedules/candidates/{sig}/dismiss - návrh už nenabízet
 *   GET    /api/accounting/internal-documents/schedules/{id}                  - detail s výskyty
 *   PUT    /api/accounting/internal-documents/schedules/{id}                  - úprava (i pozastavení)
 *   DELETE /api/accounting/internal-documents/schedules/{id}                  - zrušení (doklady zůstávají)
 *   POST   /api/accounting/internal-documents/schedules/{id}/generate         - založit doklady do dneška
 *
 * Práva jako interní doklad: čtení `accounting`, zápis `accounting.journal.write`.
 * Rozvrh, který doklady rovnou účtuje (`mode = post`), smí nastavit a spustit jen ten,
 * kdo smí účtovat (`accounting.journal.post`): denní úloha pak účtuje jeho jménem.
 */
final class InternalDocumentScheduleAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    public function __construct(
        private readonly InternalDocumentScheduleService $schedules,
        private readonly RecurringEntryDetector $detector,
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        if (!$this->guard($request, $response, 'accounting', AccessLevel::READ, $err)) return $err;
        return $this->run($response, fn () => ['items' => $this->schedules->list($this->currentSupplierId($request))]);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, 'accounting', AccessLevel::READ, $err)) return $err;
        return $this->run($response, fn () => $this->schedules->get($this->currentSupplierId($request), (int) $args['id']));
    }

    public function create(Request $request, Response $response): Response
    {
        if (!$this->guard($request, $response, 'accounting.journal.write', AccessLevel::WRITE, $err)) return $err;
        $body = $this->body($request);
        if (($body['mode'] ?? 'draft') === 'post'
            && !$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $body): array {
            $schedule = $this->schedules->create($this->currentSupplierId($request), $body, $this->userId($request));
            $this->log($request, 'internal_document_schedule.created', $schedule['id'],
                ['mode' => $schedule['mode'], 'frequency' => $schedule['frequency'], 'source_document_id' => $schedule['source_document_id']]);
            return $schedule;
        }, 201);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, 'accounting.journal.write', AccessLevel::WRITE, $err)) return $err;
        $body = $this->body($request);
        $supplierId = $this->currentSupplierId($request);
        $id = (int) $args['id'];
        try {
            $current = $this->schedules->get($supplierId, $id);
        } catch (InternalDocumentException $e) {
            return Json::error($response, 'internal_documents.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        // Zapnout účtování i změnit šablonu rozvrhu, který účtuje, smí jen ten, kdo smí účtovat.
        if ((($body['mode'] ?? $current['mode']) === 'post')
            && !$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $body, $supplierId, $id): array {
            $schedule = $this->schedules->update($supplierId, $id, $body);
            $this->log($request, 'internal_document_schedule.updated', $id,
                array_intersect_key($body, ['status' => 1, 'mode' => 1, 'day_of_month' => 1, 'ends_on' => 1]));
            return $schedule;
        });
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, 'accounting.journal.write', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args): array {
            $id = (int) $args['id'];
            $this->schedules->delete($this->currentSupplierId($request), $id);
            $this->log($request, 'internal_document_schedule.deleted', $id);
            return ['deleted' => true];
        });
    }

    /** Založí doklady s termínem do dneška hned, bez čekání na denní úlohu. */
    public function generate(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, 'accounting.journal.write', AccessLevel::WRITE, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        $id = (int) $args['id'];
        try {
            $current = $this->schedules->get($supplierId, $id);
        } catch (InternalDocumentException $e) {
            return Json::error($response, 'internal_documents.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        if ($current['mode'] === 'post'
            && !$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $supplierId, $id): array {
            $result = $this->schedules->generate($supplierId, $id, date('Y-m-d'), $this->userId($request), $this->auditMeta($request));
            $this->log($request, 'internal_document_schedule.generated', $id,
                ['created' => count($result['created_ids']), 'posted' => count($result['posted_ids'])]);
            return $result + ['schedule' => $this->schedules->get($supplierId, $id)];
        });
    }

    public function preview(Request $request, Response $response): Response
    {
        if (!$this->guard($request, $response, 'accounting', AccessLevel::READ, $err)) return $err;
        return $this->run($response, fn () => ['items' => $this->schedules->preview($this->body($request))]);
    }

    public function candidates(Request $request, Response $response): Response
    {
        if (!$this->guard($request, $response, 'accounting', AccessLevel::READ, $err)) return $err;
        $asOf = (string) ($request->getQueryParams()['as_of'] ?? '');
        $asOf = \MyInvoice\Http\IsoDate::isValid($asOf) ? $asOf : date('Y-m-d');
        return $this->run($response, fn () => ['items' => $this->detector->detect($this->currentSupplierId($request), $asOf), 'as_of' => $asOf]);
    }

    public function dismissCandidate(Request $request, Response $response, array $args): Response
    {
        if (!$this->guard($request, $response, 'accounting.journal.write', AccessLevel::WRITE, $err)) return $err;
        $signature = (string) ($args['signature'] ?? '');
        if (!preg_match('/^[0-9a-f]{40}$/', $signature)) {
            return Json::error($response, 'validation_failed', 'Neplatný návrh.', 422);
        }
        $this->detector->dismiss($this->currentSupplierId($request), $signature, $this->userId($request));
        return Json::ok($response, ['dismissed' => true]);
    }

    private function guard(Request $request, Response $response, string $permission, AccessLevel $level, ?Response &$err): bool
    {
        if (!$this->requirePermission($request, $response, $permission, $level, $err)) return false;
        return $this->requireDoubleEntry($this->db, $this->currentSupplierId($request), $response, $err);
    }

    private function body(Request $request): array
    {
        $body = $request->getParsedBody();
        return is_array($body) ? $body : [];
    }

    private function run(Response $response, callable $call, int $status = 200): Response
    {
        $foreign = $this->db->pdo()->inTransaction();
        try {
            return Json::ok($response, $call(), $status);
        } catch (InternalDocumentException $e) {
            return Json::error($response, 'internal_documents.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (ClosingException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\Throwable $e) {
            if ($foreign && TransactionFailure::aborted($e)) {
                throw $e;
            }
            return $this->mapPostingError($response, $e);
        }
    }

    private function log(Request $request, string $action, int $id, array $details = []): void
    {
        $this->logger->log($action, $this->userId($request), 'internal_document_schedule', $id, $details,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'), $this->currentSupplierId($request));
    }
}
