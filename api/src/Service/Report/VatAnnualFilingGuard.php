<?php

declare(strict_types=1);

namespace MyInvoice\Service\Report;

use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Accounting\PostingException;

final readonly class VatAnnualFilingGuard
{
    public const SUMMARY_KEY = 'vat_coefficient_annual_filing_signature';
    public const ERROR_CODE = 'vat_coefficient_annual_filing_moved';
    public const ERROR_MESSAGE = 'Od sestavení tohoto přiznání se změnilo podání DPH za jiné období téhož roku. Vygenerujte dodatečné přiznání znovu.';

    public function __construct(private TaxSubmissionRepository $submissions) {}

    public static function signatureForRows(array $rows, int $currentSlot): string
    {
        $evidence = [];
        foreach ($rows as $row) {
            if ((int) $row['period_slot'] === $currentSlot) {
                continue;
            }
            $evidence[] = [(int) $row['id'], (int) $row['period_slot'], $row['form_variant'], $row['submitted_at'],
                (int) $row['reference_submission_id'], hash('sha256', (string) $row['xml_content'])];
        }
        return hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR));
    }

    public function signature(int $supplierId, int $year, bool $quarterly, int $currentSlot): string
    {
        return self::signatureForRows($this->submissions->filedDphAnnualChain($supplierId, $year, $quarterly), $currentSlot);
    }

    public function assertCurrent(int $supplierId, array $submission): void
    {
        if (!$this->isCurrent($supplierId, $submission)) {
            throw new PostingException(self::ERROR_CODE, self::ERROR_MESSAGE, 409);
        }
    }

    public function isCurrent(int $supplierId, array $submission): bool
    {
        if (($submission['form_code'] ?? '') !== 'dphdp3' || ($submission['form_variant'] ?? '') !== 'D'
            || in_array($submission['status'] ?? '', ['submitted', 'accepted'], true)) {
            return true;
        }
        $summary = $submission['summary'] ?? json_decode((string) ($submission['summary_json'] ?? ''), true);
        $signature = $summary[self::SUMMARY_KEY] ?? null;
        if ($signature === null) {
            return true;
        }
        $year = (int) $submission['period_year'];
        $quarterly = $submission['period_quarter'] !== null;
        $slot = (int) ($submission['period_quarter'] ?? $submission['period_month']);
        $rows = $this->submissions->filedDphChains($supplierId, [$year]);
        foreach ($rows as $row) {
            if ((bool) $row['quarterly'] !== $quarterly) {
                return false;
            }
        }
        return is_string($signature) && hash_equals($signature, self::signatureForRows($rows, $slot));
    }
}
