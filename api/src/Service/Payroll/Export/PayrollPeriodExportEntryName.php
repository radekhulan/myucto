<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Export;

use MyInvoice\Service\Payroll\Document\PayrollDocumentService;

/**
 * Názvy souborů v archivu mezd: druh dokladu, období a osobní číslo. Jméno
 * osoby v názvu není. ID na konci drží název jedinečný a váže ho na data/payroll.json.
 */
final class PayrollPeriodExportEntryName
{
    /** @param array<string,mixed> $document */
    public static function document(array $document, int $documentId, string $extension): string
    {
        $folder = (bool) ($document['superseded'] ?? false) ? 'documents/nahrazene/' : 'documents/';
        $name = PayrollDocumentService::bundleEntryName(
            (string) ($document['suggested_filename'] ?? ''),
            isset($document['employee_code']) ? (string) $document['employee_code'] : null,
        );

        return $folder . ($name === null ? 'document' : pathinfo($name, PATHINFO_FILENAME))
            . sprintf('-%06d.%s', $documentId, $extension);
    }

    /** @param array<string,mixed> $artifact */
    public static function submissionArtifact(array $artifact, int $submissionId, int $artifactId, string $extension): string
    {
        $agenda = self::slug((string) ($artifact['agenda_code'] ?? '')) ?: 'podani';
        $file = match ((string) ($artifact['artifact_kind'] ?? '')) {
            'receipt_original', 'receipt_parsed' => 'odpoved-uradu',
            'validation_protocol' => 'kontrola',
            default => 'podani',
        };

        return sprintf(
            'submissions/%s/%s-%s-%06d/%s-%06d.%s',
            (string) $artifact['environment'],
            $agenda,
            substr((string) ($artifact['period_start'] ?? ''), 0, 7) ?: 'bez-obdobi',
            $submissionId,
            $file,
            $artifactId,
            $extension,
        );
    }

    public static function payment(string $suggestedFilename, int $exportId, string $extension): string
    {
        if (preg_match('/^([a-z0-9][a-z0-9_-]{0,150})\.([a-z0-9]{1,8})$/D', $suggestedFilename, $match) === 1) {
            return sprintf('payments/%s-%06d.%s', $match[1], $exportId, $match[2]);
        }

        return sprintf('payments/payment-order-%06d.%s', $exportId, $extension);
    }

    private static function slug(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');
    }
}
