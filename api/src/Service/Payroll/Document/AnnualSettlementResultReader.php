<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Document;

use MyInvoice\Repository\Payroll\PayrollAnnualSettlementRepository;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Payroll\IncomeTax\SeparateTaxBaseRegime;
use MyInvoice\Service\Payroll\IncomeTax\TaxIntegerMath;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;

final readonly class AnnualSettlementResultReader
{
    public function __construct(
        private PayrollAnnualSettlementRepository $settlements,
        private SecretEncryption $encryption,
        private PayrollSensitiveData $sensitiveData,
    ) {}

    public function read(array $revision, int $supplierId, int $employeeId, int $taxYear): array
    {
        $json = $this->encryption->decryptFor(
            $revision['snapshot_ciphertext'],
            AnnualSettlementSnapshotBuilder::encryptionContext(
                $supplierId, $employeeId, $taxYear, $revision['source_manifest_hash'],
            ),
        );
        if (!hash_equals($revision['snapshot_hash'], $this->sensitiveData->keyedFingerprint(
            $json,
            AnnualSettlementSnapshotBuilder::SNAPSHOT_FINGERPRINT_DOMAIN,
            $supplierId,
        ))) {
            throw new \DomainException('Otisk revize ročního zúčtování nesouhlasí s jejím obsahem.');
        }
        $snapshot = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (($snapshot['schema_version'] ?? null) !== AnnualSettlementSnapshotBuilder::SCHEMA_VERSION
            || ($snapshot['tax_year'] ?? null) !== $taxYear
            || !is_array($snapshot['result'] ?? null)
        ) {
            throw new \DomainException('Revize ročního zúčtování má nepodporované schéma.');
        }

        return $snapshot['result'];
    }

    public function linkedTaxByPaymentMonth(int $supplierId, int $paymentYear): array
    {
        $linked = [];
        foreach ($this->settlements->withholdingRevisions($supplierId, $paymentYear) as $revision) {
            $taxYear = (int) $revision['tax_year'];
            $result = $this->read($revision, $supplierId, (int) $revision['employee_id'], $taxYear);
            $included = $result['trace']['separate_base_included'] ?? null;
            if (($result['performed'] ?? false) !== true
                || ($included['regime'] ?? null) !== SeparateTaxBaseRegime::FinalWithholding->value
            ) {
                continue;
            }
            $payments = json_decode($revision['payment_dates'], true, flags: JSON_THROW_ON_ERROR);
            foreach ($included['months'] as $month => $amounts) {
                $date = $payments[$month] ?? sprintf('%04d-%02d-01', $taxYear, $month);
                if ((int) substr($date, 0, 4) !== $paymentYear) {
                    continue;
                }
                $paid = (int) substr($date, 5, 2);
                $linked[$paid] = TaxIntegerMath::add($linked[$paid] ?? 0, $amounts['advance_tax_minor_units']);
            }
        }

        return $linked;
    }
}
