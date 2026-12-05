<?php

declare(strict_types=1);

namespace MyInvoice\Action\Document;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\CompanyMessageContextRepository;
use MyInvoice\Repository\DocumentRequestRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Document\CompanyMessageContext;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionException;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionUploadService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CompanyMessageContextAction
{
    public function __construct(
        private readonly CompanyMessageContextRepository $links,
        private readonly CompanyMessageContext $context,
        private readonly DocumentRequestRepository $requests,
        private readonly PurchaseInvoiceSubmissionUploadService $upload,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function find(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->authorize($request, $response)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        $kind = (string) $args['kind'];
        $targetId = CompanyMessageContext::positiveId($args['targetId']);
        $reference = $this->context->resolve($request, $supplierId, $kind, $targetId);
        if ($reference === null) {
            return Json::error($response, 'context_not_found', 'Odkazovaný doklad není dostupný.', 404);
        }
        return Json::ok($response, ($this->links->latestTopic($supplierId, $kind, $targetId) ?? ['topic_id' => null]) + ['context' => $reference]);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->authorize($request, $response)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        $link = $this->links->forTopic($supplierId, CompanyMessageContext::positiveId($args['id']));
        $reference = $link === null ? null : $this->context->resolve($request, $supplierId, $link['kind'], $link['target_id']);
        return Json::ok($response, ['context' => $reference]);
    }

    public function intake(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->authorize($request, $response, AccessLevel::WRITE)) return $denied;
        if (RequestAuthorization::isClientType($request)
            || !RequestAuthorization::allows($request, 'documents.inbox', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'K příchozím dokladům nemáte oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $topicId = CompanyMessageContext::positiveId($args['id']);
        $messageId = CompanyMessageContext::positiveId($args['messageId']);
        $file = $this->links->clientAttachment($supplierId, $topicId, $messageId);
        if ($file === null) {
            return Json::error($response, 'not_found', 'Příloha nebyla nalezena.', 404);
        }

        $documentRequest = null;
        $context = $this->links->forTopic($supplierId, $topicId);
        if (($context['kind'] ?? null) === 'document_request'
            && RequestAuthorization::allows($request, 'documents.requests', AccessLevel::WRITE)) {
            $documentRequest = $this->requests->find($context['target_id'], $supplierId);
        }
        $pendingRequest = ($documentRequest['status'] ?? null) === 'requested';
        $bankTransactionId = $pendingRequest && !empty($documentRequest['bank_transaction_id'])
            ? (int) $documentRequest['bank_transaction_id'] : null;
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = CompanyMessageContext::positiveId($user['id'] ?? null) ?: null;

        try {
            $result = $this->upload->submitBytes(
                $file['attachment_content'],
                $file['attachment_name'],
                $supplierId,
                $userId,
                'staff',
                "Z tématu zpráv #$topicId.",
                bankTransactionId: $bankTransactionId,
            );
        } catch (PurchaseInvoiceSubmissionException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        $submission = $result['submission'];
        $submissionId = (int) $submission['id'];
        $duplicate = $result['duplicate'];
        if ($pendingRequest && in_array($submission['status'], ['submitted', 'processing', 'processed'], true)
            && ($bankTransactionId === null || (int) $submission['bank_transaction_id'] === $bankTransactionId)
            && $this->requests->markSubmitted((int) $documentRequest['id'], $supplierId, $submissionId)
            && $submission['status'] === 'processed' && !empty($submission['purchase_invoice_id'])) {
            $this->requests->markProcessedBySubmission($submissionId, $supplierId, (int) $submission['purchase_invoice_id']);
        }
        $this->logger->log(
            $duplicate ? 'purchase_invoice_submission.duplicate' : 'purchase_invoice_submission.created',
            $userId,
            'purchase_invoice_submission',
            $submissionId,
            ['document_id' => (int) $submission['document_id'], 'company_message_topic_id' => $topicId, 'company_message_id' => $messageId],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );
        return Json::ok($response, ['submission_id' => $submissionId, 'duplicate' => $duplicate], $duplicate ? 200 : 201);
    }

    private function authorize(Request $request, Response $response, AccessLevel $level = AccessLevel::READ): ?Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) return Json::sessionRequired($response);
        if (!RequestAuthorization::allows($request, 'documents.messages', $level)) {
            return Json::error($response, 'forbidden_permission', 'K tématům nemáte oprávnění.', 403);
        }
        return null;
    }
}
