<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollAbsenceRepository;
use MyInvoice\Service\Payroll\Absence\MinimumWageFloor;
use MyInvoice\Service\Payroll\Calculation\PayrollWageRounding;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider;
use MyInvoice\Service\Payroll\Calculation\PayrollWageRoundingPolicy;
use MyInvoice\Service\Payroll\Component\PayrollComponentDefinitionFactory;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Time\CzechHolidayCalendar;
use MyInvoice\Service\Payroll\Time\PayrollCalendarFundService;
use MyInvoice\Service\Payroll\Time\PayrollMonthlyFundService;
use MyInvoice\Service\Payroll\Time\PayrollWorkCalendarSchedule;
use PDO;

final class PayrollMonthlyHolidayCompensation
{
    private const CODE = 'NAHRADA_MZDY_SVATEK';

    /** @var array<string,mixed>|null */
    private ?array $component = null;
    private ?PayrollWageRounding $rounding = null;

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollRulesetProvider $rulesets,
        private readonly int $supplierId,
        private readonly string $periodStart,
        private readonly string $periodEnd,
    ) {}

    /**
     * @param array<string,mixed> $employment
     * @param array<string,mixed>|null $month
     * @param list<array<string,mixed>> $inputs
     * @return list<array<string,mixed>>
     */
    public function apply(array $employment, ?array $month, array $inputs, bool $hasHourlyTerms): array
    {
        $base = [];
        foreach ($inputs as $index => $input) {
            if ($input['component']['component_kind'] === 'base_wage'
                && ($input['source_period_start'] === null || $input['source_period_start'] === $this->periodStart)
                && $input['amount_minor'] >= 0
            ) {
                $base[$index] = $input['amount_minor'];
            }
        }
        if ($base === [] || ($employment['remuneration_type'] ?? 'monthly') !== 'monthly') {
            return $inputs;
        }

        $summary = $month['jmhz_work_summary'] ?? null;
        $from = max($this->periodStart, $employment['actual_start_date'] ?? $employment['start_date'] ?? $this->periodStart);
        $to = min($this->periodEnd, $employment['end_date'] ?? $this->periodEnd);
        if (($month['status'] ?? null) !== 'approved' || $summary === null) {
            if (PayrollWorkCalendarSchedule::holidaysBetween(new CzechHolidayCalendar(), $from, $to) === []) {
                return $inputs;
            }
            throw new \DomainException('Pro náhradu za svátek schvalte pracovní měsíc s doloženým fondem a hodinami svátku.');
        }
        $values = $summary['values'];
        $holiday = (int) ($values['holiday_millihours'] ?? 0);
        if ($holiday <= 0) {
            return $inputs;
        }
        if ($hasHourlyTerms) {
            throw new \DomainException('Měsíc kombinuje hodinové a měsíční odměňování. Ověřte náhradu svátku v podmínkách vztahu.');
        }
        foreach ($inputs as $input) {
            if ($input['component']['code'] === self::CODE
                && ($input['source_period_start'] === null || $input['source_period_start'] === $this->periodStart)
            ) {
                throw new \DomainException('Náhrada za svátek už má samostatný mzdový vstup. Zrušte duplicitní vstup a obnovte podklady.');
            }
        }
        $nominal = (int) ($employment['monthly_gross_minor'] ?? 0);
        $agreed = (int) ($values['agreed_fund_millihours'] ?? 0);
        $fullFund = $agreed;
        if ($from > $this->periodStart || $to < $this->periodEnd) {
            $fullFund = $this->fullMonthFund((int) $employment['employment_id']);
        }
        $unworked = (int) ($values['unworked_total_millihours'] ?? 0);
        if ($nominal <= 0 || $agreed <= 0 || $fullFund < $agreed || $unworked < $holiday || $unworked > $agreed) {
            throw new \DomainException('Pro krácení za svátek doplňte sjednanou měsíční mzdu a ověřte fond i neodpracované hodiny.');
        }

        $average = (int) ($employment['average_hourly_minor'] ?? 0);
        if ($average <= 0 || $employment['average_earning_status'] !== 'approved'
            || $employment['average_earning_support_status'] !== 'supported'
        ) {
            throw new \DomainException('Pro náhradu za svátek doplňte schválený průměrný výdělek za čtvrtletí.');
        }
        $weeklyMinutes = PayrollAbsenceRepository::weeklyMinutesFromHours($employment['weekly_hours'] ?? null);
        $fullWorkload = (int) ($employment['workload_basis_points'] ?? 10_000) === 10_000;
        $statutoryWeeklyMinutes = $fullWorkload && $weeklyMinutes !== null && $weeklyMinutes >= 2250
            ? $weeklyMinutes
            : null;
        $floor = MinimumWageFloor::forDate($this->rulesets, $this->periodStart, $statutoryWeeklyMinutes);
        $averageForCompensation = $floor->apply($average);
        $rounding = $this->rounding ??= PayrollWageRoundingPolicy::forSupplier($this->db, $this->supplierId);
        $round = $rounding->mode();
        $before = $round->roundFraction($nominal * ($agreed - $unworked + $holiday), 100 * $fullFund) * 100;
        $after = $round->roundFraction($nominal * ($agreed - $unworked), 100 * $fullFund) * 100;
        $inputBase = array_sum($base);
        if ($inputBase !== $before && $inputBase !== $after) {
            throw new \DomainException(
                'Schválená základní mzda neodpovídá částce před krácením ani po krácení za svátek. '
                . 'Ověřte sjednanou mzdu a schválené mzdové vstupy, aby se svátek nekrátil dvakrát.',
            );
        }
        $cut = $inputBase - $after;
        $applied = $allocated = 0;
        foreach ($base as $index => $amount) {
            $allocated += $amount;
            $target = $allocated === $inputBase ? $cut : intdiv($cut * $allocated, $inputBase);
            $inputs[$index]['amount_minor'] -= $target - $applied;
            $applied = $target;
        }

        $component = $this->component();
        $baseInputId = $inputs[array_key_first($base)]['id'];
        $source = [
            'base_input_id' => $baseInputId,
            'base_input_ids' => array_map(static fn (int $index): int => $inputs[$index]['id'], array_keys($base)),
            'base_before_minor' => $inputBase,
            'base_cut_minor' => $cut,
            'fund_millihours' => $fullFund,
            'holiday_millihours' => $holiday,
            'average_hourly_minor' => $averageForCompensation,
            'average_snapshot_id' => (int) $employment['average_earning_id'],
            'work_summary_sha256' => $summary['summary_sha256'] ?? null,
            'rounding' => $rounding->traceLabel(),
        ] + $floor->trace($average);
        $inputs[] = [
            'id' => -$baseInputId,
            'amount_minor' => $round->roundFraction($averageForCompensation * $holiday, 100_000) * 100,
            'quantity_milliunits' => $holiday,
            'source_kind' => 'time',
            'source_period_start' => $this->periodStart,
            'component_snapshot_hash' => hash('sha256', CanonicalJson::encode($component)),
            'component' => $component,
            'monthly_holiday_compensation' => $source,
        ];
        return $inputs;
    }

    /** @param array<string,mixed> $input */
    public static function isDerivedInput(array $input): bool
    {
        $baseInputId = $input['monthly_holiday_compensation']['base_input_id'] ?? null;
        return is_int($baseInputId) && $baseInputId > 0
            && ($input['id'] ?? null) === -$baseInputId
            && ($input['component']['code'] ?? null) === self::CODE;
    }

    /** @param array<string,mixed> $result */
    public static function isHolidayResult(array $result): bool
    {
        $id = $result['input_id'] ?? null;
        return is_int($id) && $id < 0 && ($result['component_code'] ?? null) === self::CODE;
    }

    /**
     * @param array<string,mixed> $result
     * @param array<int,array<string,mixed>> $inputs
     */
    public static function derivedResultId(array $result, array $inputs): ?int
    {
        if (!self::isHolidayResult($result)) {
            return null;
        }
        $id = $result['input_id'];
        $input = $inputs[$id] ?? null;
        if ($input === null || ($input['id'] ?? null) !== $id || !self::isDerivedInput($input)
            || ($inputs[-$id]['component']['component_kind'] ?? null) !== 'base_wage'
        ) {
            return null;
        }

        return $id;
    }

    /** @return array<string,mixed> */
    private function component(): array
    {
        if ($this->component !== null) {
            return $this->component;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_component_definitions
              WHERE supplier_id = ? AND code = ? AND is_active = 1
                AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?)
              LIMIT 2',
        );
        $stmt->execute([$this->supplierId, self::CODE, $this->periodStart, $this->periodStart]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $definition = $rows[0] ?? [];
        if (count($rows) !== 1 || $definition['component_kind'] !== 'compensation'
            || $definition['average_earning_treatment'] !== 'excluded'
            || $definition['tax_treatment'] !== 'included' || $definition['social_treatment'] !== 'included'
            || $definition['health_treatment'] !== 'included' || $definition['jmhz_treatment'] !== 'included'
            || $definition['annual_limit_minor'] !== null || $definition['exemption_basket'] !== null
        ) {
            throw new \DomainException('V číselníku ověřte jednu účinnou výchozí složku Náhrada mzdy za svátek.');
        }
        $snapshot = (new PayrollComponentDefinitionFactory())->fromArray($definition)->snapshot();
        return $this->component = $snapshot + [
            'component_id' => (int) $definition['id'],
            'component_row_version' => (int) $definition['row_version'],
            'valid_from' => $definition['valid_from'],
            'valid_to' => $definition['valid_to'],
        ];
    }

    private function fullMonthFund(int $employmentId): int
    {
        $fund = new PayrollMonthlyFundService($this->db, new PayrollCalendarFundService(new CzechHolidayCalendar()));
        $month = $fund->fullMonthMinutes($this->supplierId, $employmentId, substr($this->periodStart, 0, 7));
        $minutes = ($month['fund'] ?? 0) + ($month['holidays'] ?? 0);
        return (int) round($minutes * 1000 / 60);
    }
}
