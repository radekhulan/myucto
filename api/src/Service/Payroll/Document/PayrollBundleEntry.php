<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Document;

final readonly class PayrollBundleEntry
{
    public function __construct(
        public int $documentId,
        public PayrollDocumentKind $kind,
        public string $bytes,
        public string $fileSha256,
        public string $mimeType,
        public ?string $entryName = null,
    ) {
        if ($documentId <= 0 || hash('sha256', $bytes) !== $fileSha256) {
            throw new \InvalidArgumentException('Payroll bundle entry integrity check failed.');
        }
        if ($entryName !== null && preg_match('/^[a-z0-9][a-z0-9._-]{0,159}$/D', $entryName) !== 1) {
            throw new \InvalidArgumentException('Payroll bundle entry name is invalid.');
        }
    }
}
