<?php

declare(strict_types=1);

namespace MyInvoice\Service\Document;

use MyInvoice\Repository\BankStatementOwnershipResolver;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\DocumentRequestRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Repository\PurchaseInvoiceSubmissionRepository;
use MyInvoice\Security\RequestAuthorization;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CompanyMessageContext
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly PurchaseInvoiceRepository $invoices,
        private readonly PurchaseInvoiceSubmissionRepository $submissions,
        private readonly DocumentRequestRepository $requests,
        private readonly BankStatementOwnershipResolver $bank,
    ) {}

    /** @return ?array{kind:string,target_id:int} */
    public function fromInput(Request $request, int $supplierId, array $input): ?array
    {
        if (!array_key_exists('context_type', $input) && !array_key_exists('context_id', $input)) {
            return null;
        }
        $kind = $input['context_type'] ?? null;
        $targetId = self::positiveId($input['context_id'] ?? null);
        if (!is_string($kind) || $targetId === 0) {
            throw new DocumentException('invalid_context', 'Odkaz na doklad je neplatný.');
        }
        if ($this->resolve($request, $supplierId, $kind, $targetId) === null) {
            throw new DocumentException('context_not_found', 'Odkazovaný doklad není dostupný.', 404);
        }
        return ['kind' => $kind, 'target_id' => $targetId];
    }

    /** @return ?array{kind:string,target_id:int,statement_id?:int} */
    public function resolve(Request $request, int $supplierId, string $kind, int $targetId): ?array
    {
        if ($supplierId <= 0 || $targetId <= 0) {
            return null;
        }
        $reference = ['kind' => $kind, 'target_id' => $targetId];
        $client = RequestAuthorization::isClientType($request);
        if ($kind === 'bank_transaction') {
            if (!RequestAuthorization::allows($request, 'bank')) {
                return null;
            }
            $statementId = $this->bank->statementIdsForTransactions($supplierId, [$targetId])[$targetId] ?? null;
            return $statementId === null ? null : $reference + ['statement_id' => $statementId];
        }
        $allowed = match ($kind) {
            'document' => RequestAuthorization::allows($request, 'documents')
                && ($this->documents->find($targetId, $supplierId, DocumentViewerResolver::fromRequest($request))['scope'] ?? null) === 'company',
            'purchase_invoice' => RequestAuthorization::allows($request, 'purchase_invoices')
                && $this->invoices->find($targetId, $supplierId) !== null,
            'incoming_document' => !$client && RequestAuthorization::allows($request, 'documents.inbox')
                && $this->submissions->find($targetId, $supplierId) !== null,
            'document_request' => ($client
                ? RequestAuthorization::allowsClientDocumentPortal($request)
                : RequestAuthorization::allows($request, 'documents.requests'))
                && $this->requests->find($targetId, $supplierId) !== null,
            default => false,
        };
        return $allowed ? $reference : null;
    }

    public static function positiveId(mixed $value): int
    {
        return is_int($value) || is_string($value)
            ? (int) filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : 0;
    }
}
