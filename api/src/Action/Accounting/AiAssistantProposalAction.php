<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Ai\AccountingAssistantException;
use MyInvoice\Service\Ai\AiAssistantProposalService;
use MyInvoice\Service\Ai\AiAssistantHistoryAccess;
use MyInvoice\Service\Document\DocumentViewerResolver;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as OperationResponse;

final class AiAssistantProposalAction
{
    public function __construct(
        private readonly AiAssistantProposalService $proposals,
        private readonly JournalAction $journal,
        private readonly InternalDocumentAction $internalDocuments,
        private readonly OtherItemAction $otherItems,
        private readonly OtherItemScheduleAction $schedules,
        private readonly AiAssistantHistoryAccess $access,
    ) {}

    public function preview(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, fn (int $supplierId, int $userId): array => $this->proposals->preview(
            $supplierId, $userId, (int) $args['id'], (string) $args['kind'], (int) $args['index'],
            DocumentViewerResolver::fromRequest($request),
            $this->access->forRequest($request),
        ));
    }

    public function apply(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, function (int $supplierId, int $userId) use ($request, $args): array {
            $body = (array) $request->getParsedBody();
            $kind = (string) $args['kind'];
            $revision = $body['revision'] ?? null;
            $mode = $body['mode'] ?? null;
            $edit = $body['journal'] ?? null;
            $permission = match ($kind) {
                'other_item' => 'other_items',
                'journal_entry', 'internal_document' => 'accounting.journal.write',
                default => throw AccountingAssistantException::invalid('Neplatný typ návrhu.'),
            };
            $modes = match ($kind) {
                'other_item' => ['draft'],
                'journal_entry' => ['post'],
                'internal_document' => ['draft', 'post'],
            };
            if (!is_string($revision) || preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1 || !in_array($mode, $modes, true)
                || ($edit !== null && ($kind !== 'journal_entry' || !is_array($edit)))) {
                throw AccountingAssistantException::invalid('Potvrzení návrhu není platné.');
            }
            if (!RequestAuthorization::allows($request, $permission, AccessLevel::WRITE)
                || ($kind === 'journal_entry' && !RequestAuthorization::allows($request, 'accounting', AccessLevel::WRITE))
                || ($kind === 'internal_document' && $mode === 'post'
                    && !RequestAuthorization::allows($request, 'accounting.journal.post', AccessLevel::WRITE))) {
                throw new AccountingAssistantException('forbidden', 'K provedení návrhu nemáte oprávnění.', 403);
            }
            return $this->proposals->apply(
                $supplierId, $userId, (int) $args['id'], $kind, (int) $args['index'],
                DocumentViewerResolver::fromRequest($request), $revision, $mode,
                RequestAuthorization::allows($request, 'documents.move', AccessLevel::WRITE),
                fn (array $proposal): array => $this->write($request, $kind, $mode, $proposal, $edit),
                $this->access->forRequest($request),
            );
        });
    }

    private function write(Request $request, string $kind, string $mode, array $proposal, ?array $edit): array
    {
        if ($kind === 'journal_entry') {
            if ($edit === null && !empty($proposal['dimension_problems'])) {
                throw new AccountingAssistantException('ai_assistant.proposal_invalid', 'Návrh zápisu obsahuje neplatné hodnoty dimenzí.', 422);
            }
            $fields = array_intersect_key($proposal, array_flip(['entry_date', 'description', 'document_no']));
            $body = $edit ?? ($fields + ['lines' => AiAssistantProposalService::journalLines($proposal)]);
            return self::written($this->journal->create($request->withParsedBody($body), new OperationResponse()));
        }
        if ($kind === 'internal_document') {
            if (($proposal['postable'] ?? false) !== true) {
                throw new AccountingAssistantException('ai_assistant.proposal_invalid', 'Návrh interního dokladu obsahuje nevyřešené nesrovnalosti.', 422);
            }
            $body = array_intersect_key($proposal, array_flip(['kind', 'title', 'document_date', 'entry_date', 'partner_id', 'partner_name', 'note']));
            $body['lines'] = AiAssistantProposalService::journalLines($proposal);
            $created = self::written($this->internalDocuments->create($request->withParsedBody($body), new OperationResponse()));
            if ($mode === 'post') {
                return self::written($this->internalDocuments->post($request, new OperationResponse(), ['id' => $created['id']]));
            }
            return $created;
        }
        $body = array_intersect_key($proposal, array_flip([
            'side', 'kind', 'title', 'partner_id', 'partner_name', 'issued_on', 'due_on', 'currency',
            'exchange_rate', 'amount', 'variable_symbol', 'account_code', 'counter_account_code', 'note',
        ]));
        $body['accounting_on'] = $proposal['issued_on'] ?? null;
        $created = self::written($this->otherItems->create($request->withParsedBody($body), new OperationResponse()));
        if (($proposal['installments_valid'] ?? false) && count($proposal['installments'] ?? []) >= 2) {
            self::written($this->schedules->setInstallments($request->withParsedBody(['items' => $proposal['installments']]),
                new OperationResponse(), ['item_id' => $created['id']]));
        }
        return $created;
    }

    private static function written(Response $response): array
    {
        if ($response->getStatusCode() >= 400) {
            throw new AiAssistantProposalWriteFailure($response);
        }
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function run(Request $request, Response $response, callable $operation): Response
    {
        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        if ($userId <= 0 || !RequestAuthorization::isSessionAuth($request)) {
            return Json::sessionRequired($response);
        }
        if (!RequestAuthorization::allows($request, 'accounting', AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'Chybí oprávnění k účetnictví.', 403);
        }
        try {
            return Json::ok($response, $operation(SupplierGuard::currentId($request), $userId));
        } catch (AiAssistantProposalWriteFailure $e) {
            return $e->response;
        } catch (AccountingAssistantException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\PDOException $e) {
            if (!TransactionFailure::lockConflict($e)) {
                throw $e;
            }
            return Json::error($response, 'ai_assistant.proposal_busy', 'Návrh právě zpracovává jiný požadavek. Zkuste potvrzení zopakovat.', 409);
        }
    }
}
