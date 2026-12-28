<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Assets;

use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Accounting\FiscalPeriodKey;

/**
 * Vstupní DTO výpočetního jádra odpisů (Epic F3, spec §2.1) — čistá data karty
 * majetku bez DB závislostí. Strategie z něj počítají kompletní průběh daňových
 * i účetních odpisů; minulost kotví `confirmedEntries`, budoucnost se dopočítává.
 *
 * `calendar` mapuje datum ↔ label období — pro kalendářní poplatníky (default)
 * je to `year(date)`, pro hospodářský rok posun dle §21a (Epic DP v2).
 */
final class DepreciationContext
{
    public function __construct(
        public readonly float $inputPrice,               // VC §29 (CZK)
        public readonly ?int $taxGroup,                  // 1..6 | null
        public readonly string $firstYearIncrease,       // none|p10|p15|p20
        public readonly bool $isFirstOwner,
        public readonly bool $isM1Vehicle,
        public readonly bool $m1LimitException,
        public readonly ?string $putIntoUseDate,         // Y-m-d | null
        public readonly ?string $disposalDate,           // Y-m-d | null
        public readonly ?int $accUsefulLifeMonths,
        public readonly float $accResidualValue,
        public readonly int $openingTaxYears,
        public readonly float $openingTaxAmount,
        public readonly int $openingAccMonths,
        public readonly float $openingAccAmount,
        /** @var list<array{completed_on:string, amount:float}> TZ vzestupně dle data */
        public readonly array $improvements = [],
        /** @var list<array{fiscal_year:int, kind:string, amount:float, full_amount:float, is_paused:bool, is_half:bool}> potvrzené řádky vzestupně */
        public readonly array $confirmedEntries = [],
        public readonly FiscalCalendar $calendar = new FiscalCalendar(),
        /** @var array<string,mixed>|null přesný budoucí plán převzaté karty */
        public readonly ?array $importedPlan = null,
    ) {}
    public function firstSystemYear(int $fallback): int
    {
        return $this->importedPlan['tax'][0]['fiscal_year']
            ?? $this->calendar->shift($this->putIntoUseDate !== null ? $this->calendar->fiscalYearOfDate($this->putIntoUseDate) : $fallback, $this->openingTaxYears);
    }

    /** Vozidlo M1 v režimu § 30e až 30g ZDP: vstupní cena včetně TZ nad limitem, bez výjimky § 30g odst. 6. */
    public function isLimitedM1Vehicle(float $limit): bool
    {
        if (!$this->isM1Vehicle || $this->m1LimitException) {
            return false;
        }
        $total = $this->inputPrice;
        foreach ($this->improvements as $improvement) {
            if ($this->disposalDate === null || (string) $improvement['completed_on'] <= $this->disposalDate) {
                $total += (float) $improvement['amount'];
            }
        }
        return round($total, 2) > $limit;
    }

    /** První zdaňovací období, za které karta nemá daňový odpis (přerušení § 26 odst. 8 nebo nulový odpis). */
    public function firstInterruptedTaxYear(): ?int
    {
        $years = [];
        foreach ($this->confirmedEntries as $entry) {
            if (($entry['kind'] ?? '') === 'tax' && (!empty($entry['is_paused']) || (float) $entry['full_amount'] < 0.005)) {
                $years[] = (int) $entry['fiscal_year'];
            }
        }
        usort($years, FiscalPeriodKey::compare(...));
        return $years[0] ?? null;
    }

    /** Stejná karta, jako by od daného roku nebyl potvrzený žádný daňový odpis. */
    public function withoutTaxEntriesFrom(int $fiscalYear): self
    {
        return new self(...array_replace(get_object_vars($this), [
            'confirmedEntries' => array_values(array_filter(
                $this->confirmedEntries,
                static fn (array $entry): bool => ($entry['kind'] ?? '') !== 'tax' || FiscalPeriodKey::compare((int) $entry['fiscal_year'], $fiscalYear) < 0,
            )),
        ]));
    }

    /** Jediný převod normalizované cílové karty do výpočetního kontextu. */
    public static function fromAsset(array $asset, FiscalCalendar $calendar, array $improvements = [], array $confirmed = []): self
    {
        return new self(
            inputPrice: (float) $asset['input_price'],
            taxGroup: $asset['tax_group'] === null ? null : (int) $asset['tax_group'],
            firstYearIncrease: (string) $asset['tax_first_year_increase'],
            isFirstOwner: (bool) $asset['is_first_owner'],
            // §30e platí jen pro vozidla pořízená od 1. 1. 2024 (zákon 349/2023 Sb.);
            // u starších M1 se limit 2 mil. neaplikuje.
            isM1Vehicle: (bool) $asset['is_m1_vehicle'] && (string) $asset['acquisition_date'] >= '2024-01-01',
            m1LimitException: (bool) $asset['m1_limit_exception'],
            putIntoUseDate: $asset['put_into_use_date'] === null ? null : (string) $asset['put_into_use_date'],
            disposalDate: ($asset['disposal_date'] ?? null) === null ? null : (string) $asset['disposal_date'],
            accUsefulLifeMonths: $asset['acc_useful_life_months'] === null ? null : (int) $asset['acc_useful_life_months'],
            accResidualValue: (float) $asset['acc_residual_value'],
            openingTaxYears: (int) $asset['opening_tax_years'],
            openingTaxAmount: (float) $asset['opening_tax_amount'],
            openingAccMonths: (int) $asset['opening_acc_months'],
            openingAccAmount: (float) $asset['opening_acc_amount'],
            improvements: $improvements,
            confirmedEntries: $confirmed,
            calendar: $calendar,
            importedPlan: $asset['imported_depreciation_plan'] ?? null,
        );
    }
}
