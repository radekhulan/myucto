<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\AnnualSettlement;

/**
 * Jedno dítě a měsíce, v nichž na ně náleželo daňové zvýhodnění (§ 35c odst. 10).
 *
 * `order` je pořadí pro určení výše (§ 35c odst. 1) v prvním uplatněném měsíci.
 * Když se během roku změní, nese `orderByMonth` pořadí za každý uplatněný měsíc
 * a částka se počítá po měsících. Beze změny zůstává `orderByMonth` prázdné.
 *
 * `ztpPMonths` je podmnožina `months` — dítě může průkaz ZTP/P získat uprostřed
 * roku a § 35c odst. 7 zvyšuje částku jen za tu dobu.
 */
final readonly class AnnualSettlementChildMonths
{
    public function __construct(
        public string $childReference,
        public int $order,
        public int $months,
        public int $ztpPMonths,
        public array $claimedMonths = [],
        public array $ztpPClaimedMonths = [],
        /** @var array<int,int> */
        public array $orderByMonth = [],
    ) {
        if (trim($childReference) === '' || mb_strlen($childReference) > 128) {
            throw new \InvalidArgumentException('Odkaz na dítě není platný.');
        }
        if ($order < 1) {
            throw new \InvalidArgumentException('Pořadí dítěte musí být kladné.');
        }
        if ($months < 1 || $months > AnnualTaxRates::MONTHS_IN_YEAR) {
            throw new \InvalidArgumentException(
                'Počet měsíců vyživování musí být 1 až 12.',
            );
        }
        if ($ztpPMonths < 0 || $ztpPMonths > $months) {
            throw new \InvalidArgumentException(
                'Měsíce s průkazem ZTP/P nesmí přesáhnout měsíce vyživování.',
            );
        }
        $this->validateMonthVector($claimedMonths, $months, 'Měsíce vyživování');
        $this->validateMonthVector(
            $ztpPClaimedMonths,
            $ztpPMonths,
            'Měsíce s průkazem ZTP/P',
        );
        if ($claimedMonths !== []
            && array_diff($ztpPClaimedMonths, $claimedMonths) !== []
        ) {
            throw new \InvalidArgumentException(
                'Měsíce s průkazem ZTP/P musí být podmnožinou měsíců vyživování.',
            );
        }
        if ($orderByMonth !== [] && (
            array_keys($orderByMonth) !== $claimedMonths
            || $orderByMonth[$claimedMonths[0]] !== $order
            || min($orderByMonth) < 1
        )) {
            throw new \InvalidArgumentException('Pořadí dítěte po měsících neodpovídá měsícům vyživování.');
        }
    }

    public function orderInMonth(int $month): int
    {
        return $this->orderByMonth[$month] ?? $this->order;
    }

    /**
     * Počty měsíců podle pořadí, ve kterém na dítě zvýhodnění náleželo.
     *
     * @return array<int,array{months:int,ztp_p_months:int}>
     */
    public function monthsByOrder(): array
    {
        if ($this->orderByMonth === []) {
            return [$this->order => ['months' => $this->months, 'ztp_p_months' => $this->ztpPMonths]];
        }
        $result = [];
        foreach ($this->orderByMonth as $month => $order) {
            $result[$order] ??= ['months' => 0, 'ztp_p_months' => 0];
            $result[$order]['months']++;
            if (in_array($month, $this->ztpPClaimedMonths, true)) {
                $result[$order]['ztp_p_months']++;
            }
        }

        return $result;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'child_reference' => $this->childReference,
            'order' => $this->order,
            'months' => $this->months,
            'ztp_p_months' => $this->ztpPMonths,
            'claimed_months' => $this->claimedMonths,
            'ztp_p_claimed_months' => $this->ztpPClaimedMonths,
            ...($this->orderByMonth === [] ? [] : ['order_by_month' => $this->orderByMonth]),
        ];
    }

    /** @param list<int> $months */
    private function validateMonthVector(
        array $months,
        int $expectedCount,
        string $label,
    ): void {
        if ($months === []) {
            return;
        }
        if (!array_is_list($months)
            || count($months) !== $expectedCount
            || $months !== array_values(array_unique($months))
        ) {
            throw new \InvalidArgumentException("{$label} nejsou platný měsíční vektor.");
        }
        foreach ($months as $month) {
            if (!is_int($month) || $month < 1 || $month > AnnualTaxRates::MONTHS_IN_YEAR) {
                throw new \InvalidArgumentException("{$label} nejsou platný měsíční vektor.");
            }
        }
    }
}
