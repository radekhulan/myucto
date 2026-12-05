<?php

declare(strict_types=1);

namespace MyInvoice\Action\Document;

use DateTimeImmutable;
use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\ClientDocumentCollectionRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionException;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionUploadService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

final class ClientDocumentCollectionAction
{
    public function __construct(
        private readonly ClientDocumentCollectionRepository $collections,
        private readonly PurchaseInvoiceSubmissionUploadService $upload,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        if ($error = $this->deny($request, $response)) return $error;
        $before = $request->getQueryParams()['before'] ?? null;
        if ($before !== null && (!is_string($before) || !IsoDate::isValid($before))) {
            return Json::error($response, 'validation_failed', 'Neplatné datum.');
        }
        $supplierId = SupplierGuard::currentId($request);
        return Json::ok($response, [
            'settings' => RequestAuthorization::allows($request, 'documents.requests')
                ? $this->collections->settings($supplierId) : null,
            'items' => $this->collections->periods($supplierId, $before),
        ]);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        if ($error = $this->deny($request, $response)) return $error;
        return $this->period($response, SupplierGuard::currentId($request), (int) $args['id']);
    }

    public function saveSettings(Request $request, Response $response): Response
    {
        if ($error = $this->deny($request, $response, 'documents.requests')) return $error;
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) $request->getParsedBody();
        $enabled = $body['enabled'] ?? null;
        $cadence = $body['cadence_months'] ?? null;
        $dueDay = $body['due_day'] ?? null;
        $reminders = $body['reminders_enabled'] ?? false;
        $items = $body['checklist'] ?? null;
        if (!is_bool($enabled) || !in_array($cadence, [1, 3], true) || !is_int($dueDay) || $dueDay < 1 || $dueDay > 28
            || !is_bool($reminders) || !is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 20) {
            return Json::error($response, 'validation_failed', 'Zkontrolujte četnost, den splatnosti a seznam podkladů.');
        }
        $checklist = [];
        foreach ($items as $item) {
            if (!is_string($item) || trim($item) === '' || !mb_check_encoding($item, 'UTF-8') || mb_strlen(trim($item)) > 160) {
                return Json::error($response, 'validation_failed', 'Název podkladu musí mít 1 až 160 znaků.');
            }
            $checklist[] = trim($item);
        }
        if (count(array_unique(array_map(mb_strtolower(...), $checklist))) !== count($checklist)) {
            return Json::error($response, 'validation_failed', 'Každý podklad může být v seznamu jen jednou.');
        }

        $this->collections->saveSettings($supplierId, $enabled, $cadence, $dueDay, $checklist, $reminders, new DateTimeImmutable('today'));
        $this->log($request, $supplierId, $supplierId, 'settings_saved');
        return Json::ok($response, $this->collections->settings($supplierId));
    }

    public function setItem(Request $request, Response $response, array $args): Response
    {
        if ($error = $this->deny($request, $response, 'documents.submit')) return $error;
        $body = (array) $request->getParsedBody();
        $state = $body['state'] ?? null;
        $submissionId = $body['submission_id'] ?? null;
        if ($submissionId !== null) {
            if (!is_int($submissionId) || $submissionId <= 0 || $state !== null) {
                return Json::error($response, 'validation_failed', 'Neplatné podání.');
            }
            return $this->mutateItem(
                $request, $response, $args,
                fn (int $supplierId, int $itemId): ?Response =>
                    $this->attach($response, $supplierId, $itemId, $submissionId),
                'submission_linked',
            );
        }
        if (!in_array($state, ['missing', 'provided', 'not_applicable'], true)) {
            return Json::error($response, 'validation_failed', 'Neplatný stav podkladu.');
        }
        return $this->mutateItem(
            $request, $response, $args,
            function (int $supplierId, int $itemId) use ($state): ?Response {
                $this->collections->updateItem($supplierId, $itemId, $state);
                return null;
            },
            'item_updated',
        );
    }

    public function upload(Request $request, Response $response, array $args): Response
    {
        if ($error = $this->deny($request, $response, 'documents.submit')) return $error;
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            return Json::error($response, 'no_file', 'Nahrajte soubor v poli "file".');
        }
        return $this->mutateItem(
            $request, $response, $args,
            function (int $supplierId, int $itemId, array $item) use ($request, $response, $file): ?Response {
                $result = $this->upload->submit($file, $supplierId, $this->userId($request), 'portal', $item['label']);
                $result = $this->attach($response, $supplierId, $itemId, (int) $result['submission']['id']);
                if ($result !== null) {
                    throw new PurchaseInvoiceSubmissionException('collection_unavailable_submission', 'Tento soubor nelze přiřadit k podkladům.', 409);
                }
                return null;
            },
            'submission_uploaded',
        );
    }

    public function unlink(Request $request, Response $response, array $args): Response
    {
        if ($error = $this->deny($request, $response, 'documents.submit')) return $error;
        return $this->mutateItem(
            $request, $response, $args,
            function (int $supplierId, int $itemId) use ($args): ?Response {
                $this->collections->unlinkSubmission($supplierId, $itemId, (int) $args['submissionId']);
                return null;
            },
            'submission_unlinked',
        );
    }

    public function submit(Request $request, Response $response, array $args): Response
    {
        if ($error = $this->deny($request, $response, 'documents.submit')) return $error;
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) $args['id'];
        $noDocuments = ((array) $request->getParsedBody())['no_documents'] ?? false;
        if (!is_bool($noDocuments)) return Json::error($response, 'validation_failed', 'Neplatná hodnota.');
        $error = $this->collections->transaction(function () use ($response, $supplierId, $id, $noDocuments): ?Response {
            if ($error = $this->requireState($response, $supplierId, $id, ['pending'])) return $error;
            $counts = $this->collections->itemCounts($supplierId, $id);
            if ($noDocuments && $counts['provided'] !== 0) {
                return Json::error($response, 'collection_documents_present', 'V tomto období už jsou předané podklady.', 409);
            }
            if (!$noDocuments && $counts['missing'] !== 0) {
                return Json::error($response, 'collection_missing_items', 'Nejdřív doplňte zbývající podklady.', 409);
            }
            $this->collections->submit($supplierId, $id, $noDocuments);
            return null;
        });
        if ($error !== null) return $error;
        $this->log($request, $supplierId, $id, $noDocuments ? 'no_documents' : 'submitted');
        return $this->period($response, $supplierId, $id);
    }

    public function review(Request $request, Response $response, array $args): Response
    {
        if ($error = $this->deny($request, $response, 'documents.requests')) return $error;
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) $args['id'];
        $received = ((array) $request->getParsedBody())['received'] ?? null;
        if (!is_bool($received)) return Json::error($response, 'validation_failed', 'Neplatná hodnota.');
        $error = $this->collections->transaction(function () use ($response, $supplierId, $id, $received): ?Response {
            if ($error = $this->requireState($response, $supplierId, $id, $received ? ['submitted'] : ['submitted', 'received'])) {
                return $error;
            }
            $period = $this->collections->period($supplierId, $id);
            if ($received && !(bool) $period['no_documents'] && $this->collections->itemCounts($supplierId, $id)['missing'] !== 0) {
                return Json::error($response, 'collection_missing_items', 'Některé z podkladů od předání přestaly být dostupné.', 409);
            }
            $this->collections->review($supplierId, $id, $received);
            return null;
        });
        if ($error !== null) return $error;
        $this->log($request, $supplierId, $id, $received ? 'received' : 'returned');
        return $this->period($response, $supplierId, $id);
    }

    private function deny(Request $request, Response $response, ?string $writePermission = null): ?Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        if (SupplierGuard::currentId($request) <= 0) {
            return Json::error($response, 'no_supplier', 'Žádná firma není dostupná.', 403);
        }
        $allowed = $writePermission !== null
            ? RequestAuthorization::allows($request, $writePermission, AccessLevel::WRITE)
            : RequestAuthorization::allows($request, 'documents.requests') || RequestAuthorization::allowsClientDocumentPortal($request);
        return $allowed ? null : Json::error($response, 'forbidden_permission', 'Pro tuto akci nemáte oprávnění.', 403);
    }

    /** @param callable(int,int,array):?Response $change */
    private function mutateItem(Request $request, Response $response, array $args, callable $change, string $event): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) $args['id'];
        $itemId = (int) $args['itemId'];
        try {
            $error = $this->collections->transaction(function () use ($response, $supplierId, $id, $itemId, $change): ?Response {
                if ($error = $this->requireState($response, $supplierId, $id, ['pending'])) return $error;
                $item = $this->collections->findItem($supplierId, $id, $itemId);
                if ($item === null) return Json::error($response, 'not_found', 'Podklad nenalezen.', 404);
                return $change($supplierId, $itemId, $item);
            });
        } catch (PurchaseInvoiceSubmissionException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        if ($error !== null) return $error;
        $this->log($request, $supplierId, $id, $event, ['item_id' => $itemId]);
        return $this->period($response, $supplierId, $id);
    }

    private function attach(Response $response, int $supplierId, int $itemId, int $submissionId): ?Response
    {
        if (!$this->collections->linkSubmission($supplierId, $itemId, $submissionId)) {
            return Json::error($response, 'not_found', 'Podání nenalezeno nebo už není dostupné.', 404);
        }
        return null;
    }

    private function requireState(Response $response, int $supplierId, int $id, array $states): ?Response
    {
        $state = $this->collections->lockedState($supplierId, $id);
        if ($state === null) return Json::error($response, 'not_found', 'Období nenalezeno.', 404);
        return in_array($state, $states, true) ? null
            : Json::error($response, 'collection_state_changed', 'Období už je v jiném stavu.', 409);
    }

    private function period(Response $response, int $supplierId, int $id): Response
    {
        $period = $this->collections->period($supplierId, $id);
        return $period === null ? Json::error($response, 'not_found', 'Období nenalezeno.', 404)
            : Json::ok($response, $period);
    }

    private function userId(Request $request): ?int
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        return $userId > 0 ? $userId : null;
    }

    private function log(Request $request, int $supplierId, int $id, string $event, array $payload = []): void
    {
        $this->logger->log(
            'client_document_collection.' . $event,
            $this->userId($request),
            'client_document_collection',
            $id,
            $payload,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );
    }
}
