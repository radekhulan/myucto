<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\AnnualSettlement;

use DateTimeImmutable;
use MyInvoice\Service\Payroll\IncomeTax\TaxDeclarationStatus;
use MyInvoice\Service\Payroll\IncomeTax\TaxpayerCreditEntitlement;

/**
 * Dodatečné prohlášení k dani (§ 38k odst. 7): poplatník ho učiní nejpozději do
 * 15. února následujícího roku a plátce k němu přihlédne až při ročním
 * zúčtování, i u příjmů podle § 6 odst. 4 od tohoto plátce.
 *
 * Měsíční evidence prohlášení ani schválené mzdy se tím nemění. Pro posouzení
 * ročního zúčtování se jen odvodí řádky prohlášení, které v uvedených měsících
 * platí místo nepodepsaných.
 */
final readonly class AnnualSettlementLateDeclaration
{
    /** @param list<int> $months */
    private function __construct(
        public ?DateTimeImmutable $signedOn,
        public array $months,
        public ?string $evidenceReference,
    ) {}

    public static function fromInput(
        ?DateTimeImmutable $signedOn,
        ?string $monthsMask,
        ?string $evidenceReference,
    ): ?self {
        $mask = strtoupper(trim((string) $monthsMask));
        if ($mask !== '' && preg_match('/^[AN]{12}$/D', $mask) !== 1) {
            throw new \InvalidArgumentException('Měsíce dodatečného prohlášení nejsou platné.');
        }
        $evidenceReference = trim((string) $evidenceReference);
        if (mb_strlen($evidenceReference) > 500) {
            throw new \InvalidArgumentException('Odkaz na dodatečné prohlášení může mít nejvýše 500 znaků.');
        }
        $months = [];
        foreach (str_split($mask) as $index => $flag) {
            if ($flag === 'A') {
                $months[] = $index + 1;
            }
        }

        return $signedOn === null && $months === [] && $evidenceReference === ''
            ? null
            : new self($signedOn, $months, $evidenceReference === '' ? null : $evidenceReference);
    }

    public function monthsMask(): ?string
    {
        if ($this->months === []) {
            return null;
        }

        return implode('', array_map(
            fn (int $month): string => in_array($month, $this->months, true) ? 'A' : 'N',
            range(1, AnnualTaxRates::MONTHS_IN_YEAR),
        ));
    }

    /**
     * @param list<array<string,mixed>> $declarationRows měsíční evidence prohlášení
     * @param list<int> $employmentMonths prázdné = o trvání vztahu nic nevíme
     * @return list<AnnualSettlementBlocker>
     */
    public function blockers(
        int $taxYear,
        DateTimeImmutable $today,
        array $declarationRows,
        array $employmentMonths,
    ): array {
        $blockers = [];
        if ($this->signedOn === null || $this->months === [] || $this->evidenceReference === null) {
            $blockers[] = AnnualSettlementBlocker::LateDeclarationIncomplete;
        }
        if ($this->signedOn !== null) {
            $signedOn = $this->signedOn->format('Y-m-d');
            if ($signedOn > AnnualSettlementStatute::requestDeadline($taxYear)->format('Y-m-d')) {
                $blockers[] = AnnualSettlementBlocker::LateDeclarationAfterDeadline;
            } elseif ($signedOn > $today->format('Y-m-d') || $signedOn < sprintf('%04d-01-01', $taxYear)) {
                $blockers[] = AnnualSettlementBlocker::LateDeclarationDateInvalid;
            }
        }
        if (array_intersect($this->months, TaxpayerCreditEntitlement::signedMonths($declarationRows, $taxYear)) !== []) {
            $blockers[] = AnnualSettlementBlocker::LateDeclarationMonthAlreadySigned;
        }
        if ($employmentMonths !== [] && array_diff($this->months, $employmentMonths) !== []) {
            $blockers[] = AnnualSettlementBlocker::LateDeclarationMonthWithoutEmployment;
        }

        return $blockers;
    }

    /**
     * Řádky prohlášení pro roční zúčtování. Podepsané řádky zůstávají, nepodepsané
     * a nedoložené ustoupí v měsících, za které platí dodatečné prohlášení.
     *
     * @param list<array<string,mixed>> $declarationRows
     * @return list<array<string,mixed>>
     */
    public function applyTo(array $declarationRows, int $taxYear): array
    {
        $rows = [];
        foreach ($declarationRows as $row) {
            if (($row['status'] ?? null) === TaxDeclarationStatus::Signed->value) {
                $rows[] = $row;
                continue;
            }
            $covered = TaxpayerCreditEntitlement::signedMonths(
                [[...$row, 'status' => TaxDeclarationStatus::Signed->value]],
                $taxYear,
            );
            if (array_intersect($covered, $this->months) === []) {
                $rows[] = $row;
                continue;
            }
            foreach (array_diff($covered, $this->months) as $month) {
                $rows[] = [...$row, ...self::monthInterval($taxYear, $month)];
            }
        }
        foreach ($this->months as $month) {
            $rows[] = [
                'status' => TaxDeclarationStatus::Signed->value,
                ...self::monthInterval($taxYear, $month),
                'evidence_reference' => $this->evidenceReference,
                'signed_on' => $this->signedOn?->format('Y-m-d'),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => $a['effective_from'] <=> $b['effective_from']);

        return $rows;
    }

    /** @return array{signed_on:?string,months:list<int>,evidence_reference:?string} */
    public function toArray(): array
    {
        return [
            'signed_on' => $this->signedOn?->format('Y-m-d'),
            'months' => $this->months,
            'evidence_reference' => $this->evidenceReference,
        ];
    }

    /** @return array{effective_from:string,effective_to:string} */
    private static function monthInterval(int $taxYear, int $month): array
    {
        $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $taxYear, $month));

        return [
            'effective_from' => $first->format('Y-m-d'),
            'effective_to' => $first->modify('last day of this month')->format('Y-m-d'),
        ];
    }
}
