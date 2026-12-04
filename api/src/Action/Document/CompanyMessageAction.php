<?php

declare(strict_types=1);

namespace MyInvoice\Action\Document;

use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\CompanyMessageRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Document\CompanyMessageContext;
use MyInvoice\Service\Document\DocumentException;
use MyInvoice\Service\Document\DocumentStorage;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

final class CompanyMessageAction
{
    private const MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly CompanyMessageRepository $messages,
        private readonly DocumentStorage $documents,
        private readonly CompanyMessageContext $context,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $query = $request->getQueryParams();
        $workflow = is_string($query['workflow'] ?? null) ? $query['workflow'] : '';
        if ($workflow !== '' && !in_array($workflow, CompanyMessageRepository::FILTERS, true)) {
            return Json::error($response, 'invalid_workflow_filter', 'Neplatný filtr témat.');
        }
        $search = is_string($query['search'] ?? null) && mb_check_encoding($query['search'], 'UTF-8')
            ? mb_substr(trim($query['search']), 0, 180) : '';
        return Json::ok($response, $this->messages->topics(
            SupplierGuard::currentId($request),
            $this->userId($request),
            RequestAuthorization::isClientType($request),
            ($query['unread'] ?? null) === '1',
            ($query['archived'] ?? null) === '1',
            $this->positiveId($query['before'] ?? null),
            $workflow,
            $search,
        ));
    }

    public function unread(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $supplierId = SupplierGuard::currentId($request);
        $counts = $this->messages->unreadCounts([$supplierId], $this->userId($request), RequestAuthorization::isClientType($request));
        return Json::ok($response, ['unread_topics' => $counts[$supplierId] ?? 0]);
    }

    public function latestOpen(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        return Json::ok($response, ['topic_id' => $this->messages->latestOpenTopic(SupplierGuard::currentId($request))]);
    }

    public function deadlines(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $month = $request->getQueryParams()['month'] ?? null;
        if ($month !== null && (!is_string($month) || !preg_match('/^[1-9][0-9]{3}-(?:0[1-9]|1[0-2])$/D', $month))) {
            return Json::error($response, 'invalid_month', 'Zadejte platný měsíc.');
        }

        return Json::ok($response, $this->messages->deadlineCalendar(
            SupplierGuard::currentId($request), RequestAuthorization::isClientType($request), $month,
        ));
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $topic = $this->messages->conversation(
            SupplierGuard::currentId($request),
            (int) $args['id'],
            $this->positiveId($request->getQueryParams()['before'] ?? null),
            RequestAuthorization::isClientType($request),
        );
        return $topic === null ? $this->notFound($response) : Json::ok($response, $topic);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->send($request, $response, null);
    }

    public function reply(Request $request, Response $response, array $args): Response
    {
        return $this->send($request, $response, (int) $args['id']);
    }

    public function assignees(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        if (!$this->canManageWorkflow($request)) return $this->workflowForbidden($response);

        return Json::ok($response, ['items' => $this->messages->assignees(SupplierGuard::currentId($request))]);
    }

    public function updateWorkflow(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        if (!$this->canManageWorkflow($request)) return $this->workflowForbidden($response);

        $input = (array) ($request->getParsedBody() ?? []);
        $version = $this->positiveId($input['workflow_version'] ?? null);
        if ($version === 0) return Json::error($response, 'invalid_workflow_version', 'Neplatná verze tématu.');

        $patch = [];
        if (array_key_exists('workflow_status', $input)) {
            $state = $input['workflow_status'];
            if (!in_array($state, CompanyMessageRepository::STATES, true)) {
                return Json::error($response, 'invalid_workflow_status', 'Neplatný stav tématu.');
            }
            $patch['workflow_status'] = $state;
        }
        if (array_key_exists('assignee_user_id', $input)) {
            $assignee = $input['assignee_user_id'] === null ? null : $this->positiveId($input['assignee_user_id']);
            if ($assignee === 0) return Json::error($response, 'invalid_assignee', 'Vyberte platného řešitele.');
            $patch['assignee_user_id'] = $assignee;
        }
        if (array_key_exists('due_on', $input)) {
            $dueOn = $input['due_on'];
            if ($dueOn !== null && !$this->isValidDueOn($dueOn)) {
                return Json::error($response, 'invalid_due_on', 'Zadejte platný termín.');
            }
            $patch['due_on'] = $dueOn;
        }
        if (array_key_exists('notify_by_email', $input)) {
            if (!is_bool($input['notify_by_email'])) {
                return Json::error($response, 'invalid_email_notification', 'Zvolte, zda se má k tématu upozorňovat e-mailem.');
            }
            $patch['notify_by_email'] = $input['notify_by_email'];
        }
        if ($patch === []) return Json::error($response, 'empty_workflow_update', 'Zadejte změnu tématu.');

        $result = $this->messages->updateWorkflow(SupplierGuard::currentId($request), (int) $args['id'], $this->userId($request), $version, $patch);
        return match ($result) {
            'not_found' => $this->notFound($response),
            'archived' => Json::error($response, 'topic_archived', 'Před úpravou obnovte téma z archivu.', 409),
            'stale' => Json::error($response, 'topic_changed', 'Téma se mezitím změnilo. Zkontrolujte aktuální stav a zkuste akci znovu.', 409),
            'invalid_assignee' => Json::error($response, 'invalid_assignee', 'Zvolený řešitel nemá právo zapisovat do zpráv této firmy.'),
            default => $response->withStatus(204),
        };
    }

    public function archive(Request $request, Response $response, array $args): Response
    {
        return $this->setArchived($request, $response, (int) $args['id'], true);
    }

    public function restore(Request $request, Response $response, array $args): Response
    {
        return $this->setArchived($request, $response, (int) $args['id'], false);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        if (!RequestAuthorization::allows($request, 'documents.messages')) {
            return Json::error($response, 'forbidden_permission', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        $deleted = $this->messages->delete(SupplierGuard::currentId($request), (int) $args['id']);
        return $deleted ? $response->withStatus(204) : $this->notFound($response);
    }

    private function setArchived(Request $request, Response $response, int $topicId, bool $archived): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $updated = $this->messages->setArchived(SupplierGuard::currentId($request), $topicId, $archived);
        return $updated ? $response->withStatus(204) : $this->notFound($response);
    }

    public function markRead(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $body = (array) ($request->getParsedBody() ?? []);
        $messageId = $this->positiveId($body['message_id'] ?? null);
        if ($messageId === 0) return Json::error($response, 'validation_failed', 'Neplatný požadavek.');
        $marked = $this->messages->markRead(
            SupplierGuard::currentId($request), (int) $args['id'], $this->userId($request), $messageId, RequestAuthorization::isClientType($request),
        );
        return $marked ? $response->withStatus(204) : $this->notFound($response);
    }

    public function download(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $file = $this->messages->attachment(SupplierGuard::currentId($request), (int) $args['id'], (int) $args['messageId']);
        if ($file === null) return Json::error($response, 'not_found', 'Soubor nenalezen.', 404);

        $encodedName = rawurlencode($file['attachment_name']);
        $response->getBody()->write($file['attachment_content']);
        return $response
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Disposition', "attachment; filename*=UTF-8''$encodedName")
            ->withHeader('Content-Length', (string) strlen($file['attachment_content']))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    private function send(Request $request, Response $response, ?int $topicId): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $input = (array) ($request->getParsedBody() ?? []);
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $body = is_string($input['body'] ?? null) ? trim($input['body']) : '';
        $isClient = RequestAuthorization::isClientType($request);
        $expectsReply = in_array($input['expects_reply'] ?? null, [true, '1'], true);
        $internal = in_array($input['internal'] ?? null, [true, '1'], true);
        $notifyByEmail = true;
        $dueOn = null;
        if (array_key_exists('notify_by_email', $input)) {
            if (!$this->canManageWorkflow($request)) return $this->workflowForbidden($response);
            if ($topicId !== null || !in_array($input['notify_by_email'], [true, false, '0', '1'], true)) {
                return Json::error($response, 'invalid_email_notification', 'Zvolte, zda se má k novému tématu upozorňovat e-mailem.');
            }
            $notifyByEmail = in_array($input['notify_by_email'], [true, '1'], true);
        }
        if (array_key_exists('due_on', $input)) {
            if (!$this->canManageWorkflow($request)) return $this->workflowForbidden($response);
            $dueOn = $input['due_on'];
            if ($topicId !== null || ($dueOn !== null && !$this->isValidDueOn($dueOn))) {
                return Json::error($response, 'invalid_due_on', 'Zadejte platný termín pro nové téma.');
            }
        }

        if ($topicId === null && ($title === '' || !mb_check_encoding($title, 'UTF-8') || mb_strlen($title) > 180)) {
            return Json::error($response, 'invalid_title', 'Zadejte název tématu (nejvýše 180 znaků).');
        }
        if (!mb_check_encoding($body, 'UTF-8') || mb_strlen($body) > 10000) {
            return Json::error($response, 'invalid_message', 'Zpráva smí mít nejvýše 10 000 znaků.');
        }

        $file = $request->getUploadedFiles()['file'] ?? null;
        if (($internal || $expectsReply) && !$this->canManageWorkflow($request)) {
            return $this->workflowForbidden($response);
        }
        if ($internal && ($topicId === null || $file !== null || $expectsReply)) {
            return Json::error($response, 'invalid_internal_note', 'Interní poznámka se přidává k existujícímu tématu a nesmí mít přílohu ani vyžadovat odpověď.');
        }
        if ($body === '' && ($topicId === null || $file === null)) {
            return Json::error($response, 'message_required', 'Zadejte text zprávy.');
        }

        $supplierId = SupplierGuard::currentId($request);
        try {
            $context = $topicId === null ? $this->context->fromInput($request, $supplierId, $input) : null;
            $attachment = $file === null ? null : $this->readAttachment($file);
        } catch (DocumentException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }

        $result = $this->messages->send(
            $supplierId,
            $this->userId($request),
            $isClient,
            $topicId,
            $title,
            $body,
            $attachment,
            $expectsReply,
            $internal,
            $context,
            $notifyByEmail,
            $dueOn,
        );
        if ($result === null) return $this->notFound($response);
        if ($result['archived'] ?? false) {
            return Json::error($response, 'topic_archived', 'Před odpovědí obnovte téma z archivu.', 409);
        }
        return Json::ok($response, $result, 201);
    }

    private function isValidDueOn(mixed $value): bool
    {
        return is_string($value) && IsoDate::isValid($value) && $value >= '1000-01-01';
    }

    private function canManageWorkflow(Request $request): bool
    {
        return !RequestAuthorization::isClientType($request)
            && RequestAuthorization::allows($request, 'documents.messages', AccessLevel::WRITE);
    }

    private function workflowForbidden(Response $response): Response
    {
        return Json::error($response, 'forbidden_permission', 'Pro tuto akci nemáte oprávnění.', 403);
    }

    private function readAttachment(mixed $file): array
    {
        if (!$file instanceof UploadedFileInterface) {
            throw new DocumentException('upload_failed', 'Nahrání souboru se nezdařilo.', 400);
        }
        if ($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE
            || $file->getSize() > self::MAX_ATTACHMENT_BYTES) {
            throw new DocumentException('file_too_large', 'Příloha může mít nejvýše 10 MiB.', 413);
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new DocumentException('upload_failed', 'Nahrání souboru se nezdařilo.', 400);
        }
        $bytes = $file->getStream()->read(self::MAX_ATTACHMENT_BYTES + 1);
        if (strlen($bytes) > self::MAX_ATTACHMENT_BYTES) {
            throw new DocumentException('file_too_large', 'Příloha může mít nejvýše 10 MiB.', 413);
        }
        if ($bytes === '') throw new DocumentException('empty_file', 'Soubor je prázdný.', 400);

        $originalName = (string) $file->getClientFilename();
        $name = $this->documents->sanitizeFilename(str_replace(chr(92), '/', mb_scrub($originalName, 'UTF-8')));
        $name = mb_scrub($name, 'UTF-8');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
        $this->documents->classify(pathinfo($originalName, PATHINFO_EXTENSION), $mime);
        return ['name' => $name, 'content' => $bytes];
    }

    private function positiveId(mixed $value): int
    {
        return is_int($value) || is_string($value)
            ? (int) filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : 0;
    }

    private function userId(Request $request): int
    {
        return (int) $request->getAttribute(AuthMiddleware::ATTR_USER)['id'];
    }

    private function notFound(Response $response): Response
    {
        return Json::error($response, 'not_found', 'Téma nebo zpráva nebyly nalezeny.', 404);
    }
}
