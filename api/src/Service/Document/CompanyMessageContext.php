<?php

declare(strict_types=1);

namespace MyInvoice\Service\Document;

use MyInvoice\Repository\BankStatementOwnershipResolver;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\DocumentRequestRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Repository\PurchaseInvoiceSubmissionRepository;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CompanyMessageContext
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly PurchaseInvoiceRepository $invoices,
        private readonly PurchaseInvoiceSubmissionRepository $submissions,
        private readonly DocumentRequestRepository $requests,
        private readonly BankStatementOwnershipResolver $bank,
        private readonly InvoiceRepository $salesInvoices,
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

    /** @return ?array{kind:string,target_id:int,statement_id?:int,invoice?:array} */
    public function resolve(Request $request, int $supplierId, string $kind, int $targetId): ?array
    {
        if ($supplierId <= 0 || $targetId <= 0) {
            return null;
        }
        $reference = ['kind' => $kind, 'target_id' => $targetId];
        if ($kind === 'sales_invoice' || $kind === 'purchase_invoice') {
            $invoice = $this->invoiceSummary($request, $supplierId, $targetId, $kind === 'sales_invoice');
            return $invoice === null ? null : $reference + ['invoice' => $invoice];
        }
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

    private function invoiceSummary(Request $request, int $supplierId, int $invoiceId, bool $sales): ?array
    {
        if (!RequestAuthorization::allows($request, $sales ? 'invoices' : 'purchase_invoices')) {
            return null;
        }
        $invoice = $sales ? $this->salesInvoices->messageContextSummary($invoiceId, $supplierId)
            : $this->invoices->messageContextSummary($invoiceId, $supplierId);
        if ($invoice === null) {
            return null;
        }
        $customer = json_decode((string) $invoice['client_snapshot'], true);
        $vendor = json_decode((string) $invoice['supplier_snapshot'], true);
        $walkIn = $customer['is_walk_in'] ?? $invoice['is_walk_in'] ?? false;
        $paymentVs = $sales ? VariableSymbolNormalizer::forInvoicePayment($invoice)
            : VariableSymbolNormalizer::forPurchasePayment($invoice);
        return [
            'number' => $invoice['varsymbol'] !== '' ? $invoice['varsymbol'] : null,
            'vendor_number' => $invoice['vendor_invoice_number'] ?? null,
            'payment_vs' => $paymentVs !== '' ? $paymentVs : null,
            'vendor_name' => self::partyName($vendor, $invoice['supplier_name']),
            'customer_name' => $walkIn ? null : self::partyName($customer, $invoice['customer_name']),
            'issue_date' => $invoice['issue_date'],
            'total' => (string) $invoice['total_with_vat'],
            'currency' => $invoice['currency'],
            'has_original_pdf' => (bool) $invoice['has_original_pdf'],
        ];
    }

    private static function partyName(mixed $snapshot, ?string $fallback): ?string
    {
        $company = trim((string) ($snapshot['company_name'] ?? ''));
        $person = trim(($snapshot['first_name'] ?? '') . ' ' . ($snapshot['last_name'] ?? ''));
        return $company !== '' ? $company : ($person !== '' ? $person : ($fallback ?: null));
    }

    public static function positiveId(mixed $value): int
    {
        return is_int($value) || is_string($value)
            ? (int) filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : 0;
    }
}
