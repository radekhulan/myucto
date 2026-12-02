<?php

declare(strict_types=1);

namespace MyInvoice\Action\Document;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\CompanyMessageRepository;
use MyInvoice\Security\RequestAuthorization;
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
    ) {}

    public function list(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $query = $request->getQueryParams();
        return Json::ok($response, $this->messages->topics(
            SupplierGuard::currentId($request),
            $this->userId($request),
            RequestAuthorization::isClientType($request),
            ($query['unread'] ?? null) === '1',
            ($query['archived'] ?? null) === '1',
            $this->positiveId($query['before'] ?? null),
        ));
    }

    public function unread(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $supplierId = SupplierGuard::currentId($request);
        $counts = $this->messages->unreadCounts([$supplierId], $this->userId($request), RequestAuthorization::isClientType($request));
        return Json::ok($response, ['unread_topics' => $counts[$supplierId] ?? 0]);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        $topic = $this->messages->conversation(
            SupplierGuard::currentId($request),
            (int) $args['id'],
            $this->positiveId($request->getQueryParams()['before'] ?? null),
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
        $marked = $this->messages->markRead(SupplierGuard::currentId($request), (int) $args['id'], $this->userId($request), $messageId);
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

        if ($topicId === null && ($title === '' || !mb_check_encoding($title, 'UTF-8') || mb_strlen($title) > 180)) {
            return Json::error($response, 'invalid_title', 'Zadejte název tématu (nejvýše 180 znaků).');
        }
        if (!mb_check_encoding($body, 'UTF-8') || mb_strlen($body) > 10000) {
            return Json::error($response, 'invalid_message', 'Zpráva smí mít nejvýše 10 000 znaků.');
        }

        $file = $request->getUploadedFiles()['file'] ?? null;
        if ($body === '' && ($topicId === null || $file === null)) {
            return Json::error($response, 'message_required', 'Zadejte text zprávy.');
        }

        try {
            $attachment = $file === null ? null : $this->readAttachment($file);
        } catch (DocumentException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }

        $result = $this->messages->send(
            SupplierGuard::currentId($request),
            $this->userId($request),
            RequestAuthorization::isClientType($request),
            $topicId,
            $title,
            $body,
            $attachment,
        );
        if ($result === null) return $this->notFound($response);
        if ($result['archived'] ?? false) {
            return Json::error($response, 'topic_archived', 'Před odpovědí obnovte téma z archivu.', 409);
        }
        return Json::ok($response, $result, 201);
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
