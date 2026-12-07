<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Repository\Payroll\PayrollHeadcountSourceRepository;

/**
 * Jediný zdroj průměrného přepočteného počtu zaměstnanců (§ 1d odst. 6 ZoÚ, metodika ČSÚ)
 * pro kategorizaci účetní jednotky ({@see EntityCategoryService}), přílohu účetní závěrky
 * ({@see StatementNotesService}) i tabulku K přiznání k DPPO (`VetaS/poc_zam`).
 *
 * Pořadí: údaj uložený k období → výchozí údaj z nastavení firmy → návrh ze mzdové evidence
 * (s varováním, že ho nikdo nepotvrdil) → nic. Uložený údaj vyhrává i tehdy, když se od
 * návrhu liší; rozdíl se ale hlásí, aby nulu nebo loňské číslo nikdo nepřehlédl.
 */
final class AverageEmployeesService
{
    public const SOURCE_PERIOD = 'period';
    public const SOURCE_SUPPLIER = 'supplier';
    public const SOURCE_PAYROLL = 'payroll';
    public const SOURCE_NONE = 'none';

    /** @var array<int,bool> */
    private array $hasPayroll = [];

    public function __construct(
        private readonly AccountingPeriodRepository $periods,
        private readonly AccountingSupplierSettingsRepository $settings,
        private readonly PayrollHeadcountSourceRepository $payroll,
    ) {}

    /**
     * Návrh ze mzdové evidence za období, null když firma mzdy v MyÚčtu nevede.
     *
     * @return array<string,mixed>|null viz {@see AverageEmployeesCalculator::compute()}
     */
    public function suggest(int $supplierId, string $from, string $to): ?array
    {
        // Pamatuje se jen kladná odpověď: firma, která mzdy právě začala vést, se pozná hned.
        if (!isset($this->hasPayroll[$supplierId])) {
            if (!$this->payroll->hasEmployments($supplierId)) {
                return null;
            }
            $this->hasPayroll[$supplierId] = true;
        }
        $data = $this->payroll->load($supplierId, $from, $to);
        return AverageEmployeesCalculator::compute(
            $from,
            $to,
            $data['employments'],
            $data['terms'],
            $data['absences'],
            $data['takeover'],
            $data['native_months'],
        );
    }

    /**
     * @param array{id:int|string,starts_on:string,ends_on:string} $period
     * @param bool $compare spočítat návrh i k uloženému údaji (kvůli upozornění na rozdíl)
     * @return array{
     *     value:?float, source:string, period_value:?float, supplier_value:?int,
     *     suggestion:?array<string,mixed>, mismatch:bool, warning:?string
     * }
     */
    public function forPeriod(int $supplierId, array $period, bool $compare = true): array
    {
        $periodValue = $this->periods->getAvgEmployees($supplierId, (int) $period['id']);
        $supplierValue = $this->settings->get($supplierId)['avg_employees'];
        $stored = $periodValue ?? ($supplierValue === null ? null : (float) $supplierValue);
        $source = $periodValue !== null ? self::SOURCE_PERIOD : ($supplierValue !== null ? self::SOURCE_SUPPLIER : self::SOURCE_NONE);

        $suggestion = ($stored === null || $compare)
            ? $this->suggest($supplierId, (string) $period['starts_on'], (string) $period['ends_on'])
            : null;

        $value = $stored;
        $mismatch = false;
        $warning = null;
        if ($stored === null && $suggestion !== null) {
            $value = (float) $suggestion['value'];
            $source = self::SOURCE_PAYROLL;
            $warning = sprintf(
                'Průměrný přepočtený počet zaměstnanců za období %s – %s není potvrzený, použil se návrh ze mzdové evidence %s. '
                . 'Potvrďte ho v Účetnictví → Uzávěrka → Nastavení uzávěrky a výkazů tlačítkem „Použít návrh", nebo zadejte vlastní údaj.',
                self::date((string) $period['starts_on']),
                self::date((string) $period['ends_on']),
                self::number((float) $suggestion['value']),
            );
        } elseif ($stored !== null && $suggestion !== null && abs($stored - (float) $suggestion['value']) >= 0.05) {
            $mismatch = true;
            $warning = sprintf(
                'Uložený průměrný přepočtený počet zaměstnanců %s%s se liší od návrhu ze mzdové evidence %s za období %s – %s. '
                . 'Ověřte ho v Účetnictví → Uzávěrka → Nastavení uzávěrky a výkazů (rozpis návrhu, „Použít návrh").',
                self::number($stored),
                $source === self::SOURCE_SUPPLIER ? ' (výchozí údaj firmy pro všechna období)' : '',
                self::number((float) $suggestion['value']),
                self::date((string) $period['starts_on']),
                self::date((string) $period['ends_on']),
            );
        }

        return [
            'value' => $value,
            'source' => $source,
            'period_value' => $periodValue,
            'supplier_value' => $supplierValue,
            'suggestion' => $suggestion,
            'mismatch' => $mismatch,
            'warning' => $warning,
        ];
    }

    public function setForPeriod(int $supplierId, int $periodId, ?float $value): void
    {
        $this->periods->setAvgEmployees($supplierId, $periodId, $value === null ? null : round($value, 1));
    }

    /** Česky, jedno desetinné místo podle metodiky ČSÚ; celé číslo bez desetin. */
    public static function number(float $value): string
    {
        $rounded = round($value, 1);
        return number_format($rounded, $rounded === floor($rounded) ? 0 : 1, ',', "\u{00A0}");
    }

    private static function date(string $iso): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
        return $d === false ? $iso : $d->format('j. n. Y');
    }
}
