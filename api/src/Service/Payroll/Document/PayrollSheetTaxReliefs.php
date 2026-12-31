<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Document;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\IncomeTax\TaxCreditKind;
use MyInvoice\Service\Payroll\Migration\PayrollTakeoverCoverage;
use MyInvoice\Service\Payroll\PayrollChildReference;
use MyInvoice\Service\Payroll\Security\PayrollRevealPurpose;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveField;
use PDO;

/**
 * § 38j odst. 2 písm. d) ZDP: osoby, na které se uplatňuje sleva nebo daňové
 * zvýhodnění, a důvody uznání slev a nezdanitelných částí základu daně.
 *
 * Měsíční nároky se čtou ze zmrazených vstupů schválených revizí, roční
 * z výsledku ročního zúčtování. Dnešní evidence dodává jen jméno a rodné číslo
 * osoby, na kterou zmrazený nárok ukazuje.
 */
final readonly class PayrollSheetTaxReliefs
{
    private const CREDIT_LABELS = [
        'taxpayer' => 'Základní sleva na poplatníka (§ 35ba odst. 1 písm. a), podepsané prohlášení',
        'disability-basic' => 'Základní sleva na invaliditu (§ 35ba odst. 1 písm. c), invalidita I. nebo II. stupně',
        'disability-extended' => 'Rozšířená sleva na invaliditu (§ 35ba odst. 1 písm. d), invalidita III. stupně',
        'ztp-p' => 'Sleva na držitele průkazu ZTP/P (§ 35ba odst. 1 písm. e)',
        'student' => 'Sleva na studenta (§ 35ba odst. 1 písm. f), soustavná příprava na budoucí povolání',
        'student-doctoral' => 'Sleva na studenta (§ 35ba odst. 1 písm. f), prezenční doktorské studium',
    ];

    public function __construct(
        private Connection $db,
        private PayrollSensitiveData $sensitiveData,
    ) {}

    /**
     * @param array<int,list<array<string,mixed>>> $incomeTaxByMonth zmrazená daňová evidence po měsících
     * @param array<string,mixed>|null $settlement snapshot provedeného ročního zúčtování
     * @return list<array{reason:string,person:string,identifier:string,months:string,amount_minor_units:?int}>
     */
    public function build(
        int $supplierId,
        int $employeeId,
        string $employeeName,
        string $employeeIdentifier,
        array $incomeTaxByMonth,
        ?array $settlement,
    ): array {
        $credits = [];
        $children = [];
        foreach ($incomeTaxByMonth as $month => $evidences) {
            foreach ($evidences as $incomeTax) {
                if (($incomeTax['declaration']['status'] ?? null) !== 'signed') {
                    continue;
                }
                $credits[TaxCreditKind::Taxpayer->value][$month] = $month;
                foreach (self::rows($incomeTax['credit_claims'] ?? null) as $claim) {
                    $kind = TaxCreditKind::tryFrom((string) ($claim['credit_kind'] ?? ''));
                    if ($kind !== null && ($claim['evidence_status'] ?? null) === 'verified') {
                        $credits[$kind->value][$month] = $month;
                    }
                }
                foreach (self::rows($incomeTax['child_claims'] ?? null) as $claim) {
                    $reference = (string) ($claim['child_reference'] ?? '');
                    if ($reference === ''
                        || ($claim['evidence_status'] ?? null) !== 'verified'
                        || ($claim['credit_status'] ?? 'claimed') === 'claimed_by_other'
                    ) {
                        continue;
                    }
                    $order = min(3, max(1, (int) ($claim['child_order'] ?? 1)));
                    $children[$order][$reference][(int) (bool) ($claim['ztp_p'] ?? false)][$month] = $month;
                }
            }
        }

        $rows = [];
        foreach (self::CREDIT_LABELS as $kind => $label) {
            if (isset($credits[$kind])) {
                $rows[] = self::row($label, $employeeName, $employeeIdentifier, $credits[$kind]);
            }
        }
        ksort($children);
        foreach ($children as $order => $dependants) {
            foreach (PayrollChildReference::sortByDependantId($dependants) as $reference => $byDisability) {
                $dependantId = PayrollChildReference::dependantId((string) $reference);
                [$name, $identifier] = $dependantId === null
                    ? [sprintf('neuvedena, nárok má jen označení „%s“', $reference), 'neuvedeno']
                    : $this->dependant($supplierId, $employeeId, $dependantId);
                foreach ($byDisability as $disabled => $months) {
                    $rows[] = self::row(
                        sprintf(
                            'Daňové zvýhodnění na %s (§ 35c)%s',
                            [1 => 'první dítě', 2 => 'druhé dítě', 3 => 'třetí a další dítě'][$order],
                            $disabled ? ', průkaz ZTP/P' : '',
                        ),
                        $name,
                        $identifier,
                        $months,
                    );
                }
            }
        }

        return [...$rows, ...$this->annual($supplierId, $employeeId, $employeeName, $employeeIdentifier, $settlement)];
    }

    /**
     * @param array<string,mixed>|null $settlement
     * @return list<array{reason:string,person:string,identifier:string,months:string,amount_minor_units:?int}>
     */
    private function annual(
        int $supplierId,
        int $employeeId,
        string $employeeName,
        string $employeeIdentifier,
        ?array $settlement,
    ): array {
        if ($settlement === null || !is_array($settlement['result'] ?? null)) {
            return [];
        }
        $rows = [];
        $spouse = is_array($settlement['spouse_row'] ?? null) ? $settlement['spouse_row'] : null;
        if ($spouse !== null) {
            $dependantId = PayrollChildReference::dependantId((string) ($spouse['spouse']['reference'] ?? ''))
                ?? throw new \DomainException('Sleva na manžela v ročním zúčtování nemá platný odkaz na osobu.');
            [$name, $identifier] = $this->dependant($supplierId, $employeeId, $dependantId);
            $months = (int) ($spouse['months'] ?? 0);
            $rows[] = [
                'reason' => 'Sleva na manžela pečujícího o dítě (§ 35ba odst. 1 písm. b), roční zúčtování'
                    . ((int) ($spouse['ztp_p_months'] ?? 0) > 0 ? ', průkaz ZTP/P' : ''),
                'person' => $name,
                'identifier' => $identifier,
                'months' => 'počet měsíců: ' . $months,
                'amount_minor_units' => (int) ($spouse['amount_minor_units'] ?? 0),
            ];
        }
        foreach (self::rows($settlement['result']['trace']['credits']['preschool']['children'] ?? null) as $child) {
            $dependantId = PayrollChildReference::dependantId((string) ($child['child_reference'] ?? ''))
                ?? throw new \DomainException('Sleva za umístění dítěte nemá platný odkaz na osobu.');
            [$name, $identifier] = $this->dependant($supplierId, $employeeId, $dependantId);
            $rows[] = [
                'reason' => 'Sleva za umístění dítěte (§ 35bd), roční zúčtování',
                'person' => $name,
                'identifier' => $identifier,
                'months' => 'celý rok',
                'amount_minor_units' => (int) ($child['amount_minor_units'] ?? 0),
            ];
        }
        foreach (AnnualClaimsPrintBreakdown::fromResult($settlement['result'])['rows'] as $claim) {
            if (str_contains($claim['label'], '§ 35bd')) {
                continue;
            }
            $rows[] = [
                'reason' => $claim['label'] . ', roční zúčtování',
                'person' => $employeeName,
                'identifier' => $employeeIdentifier,
                'months' => 'celý rok',
                'amount_minor_units' => $claim['amount_minor_units'],
            ];
        }

        return $rows;
    }

    /** @return array{0:string,1:string} */
    private function dependant(int $supplierId, int $employeeId, int $dependantId): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT full_name, birth_date, birth_number_ciphertext
               FROM payroll_dependants
              WHERE supplier_id = ? AND employee_id = ? AND id = ?
              FOR UPDATE'
        );
        $statement->execute([$supplierId, $employeeId, $dependantId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \DomainException('Pro mzdový list chybí v evidenci osoba, na kterou se uplatnila sleva.');
        }
        $identifier = $row['birth_number_ciphertext'] === null
            ? 'nar. ' . (new \DateTimeImmutable((string) $row['birth_date']))->format('j. n. Y')
            : $this->sensitiveData->reveal(
                (string) $row['birth_number_ciphertext'],
                PayrollSensitiveField::PERSONAL_IDENTIFIER,
                $supplierId,
                $dependantId,
                PayrollRevealPurpose::DOCUMENT_PAYROLL_SHEET,
            );

        return [(string) $row['full_name'], $identifier];
    }

    /**
     * @param array<int,int> $months
     * @return array{reason:string,person:string,identifier:string,months:string,amount_minor_units:null}
     */
    private static function row(string $reason, string $person, string $identifier, array $months): array
    {
        return [
            'reason' => $reason,
            'person' => $person,
            'identifier' => $identifier,
            'months' => PayrollTakeoverCoverage::monthRanges(array_values($months)),
            'amount_minor_units' => null,
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
