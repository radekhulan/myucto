<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Payment;

use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;

/**
 * Rozliší změnu platebního účtu instituce od změny samotného závazku.
 *
 * Závazek je neměnný. Úprava účtu, symbolů nebo nastavení účtárny po jeho
 * přípravě částku ani splatnost nemění, a proto opakovanou přípravu nesmí
 * zastavit. Skutečný účet se určuje až při sestavení platebního příkazu
 * {@see PayrollPaymentBatchBuilder}.
 */
final class PayrollLiabilityTargetChange
{
    private const TARGET_FIELDS = [
        'recipient_reference',
        'institution_code',
        'payment_target_id',
        'payment_target_hash',
        'payment_target_row_version',
        'payment_target_verification_hash',
        'payroll_office_code',
        'payroll_office_row_version',
        'employer_settings_row_version',
        'social_security_office_code',
        'variable_symbol',
        'specific_symbol',
        'constant_symbol',
    ];

    /** @param array<string,mixed> $existing řádek z PayrollPaymentLiabilityRepository::findAnyForUpdate() */
    public static function isOnlyChange(
        array $existing,
        string $liabilityKind,
        string $direction,
        string $dueOn,
        int $amountMinor,
        ?int $previousId,
        string $sourceJson,
    ): bool {
        $storedJson = $existing['source_snapshot_json'] ?? null;
        $storedHash = $existing['source_snapshot_hash'] ?? null;
        if (!is_string($storedJson)
            || !is_string($storedHash)
            || !hash_equals($storedHash, hash('sha256', $storedJson))
            || ($existing['employee_id'] ?? null) !== null
            || ($existing['liability_kind'] ?? null) !== $liabilityKind
            || ($existing['direction'] ?? null) !== $direction
            || ($existing['due_on'] ?? null) !== $dueOn
            || ($existing['amount_minor'] ?? null) !== $amountMinor
            || ($existing['previous_liability_id'] ?? null) !== $previousId
        ) {
            return false;
        }

        return self::withoutTarget($storedJson) === self::withoutTarget($sourceJson);
    }

    private static function withoutTarget(string $json): string
    {
        $source = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($source)) {
            throw new \DomainException('Zdroj platebního závazku není objekt.');
        }
        foreach (self::TARGET_FIELDS as $field) {
            unset($source[$field]);
        }

        return CanonicalJson::encode($source);
    }
}
