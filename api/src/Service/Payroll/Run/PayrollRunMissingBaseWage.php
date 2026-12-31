<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

use MyInvoice\Service\Payroll\Component\PayrollComponentKind;

/**
 * Kontrola běhu: pracovní poměr má v měsíci jen vedlejší vstupy, mzda chybí.
 *
 * ── Co bylo špatně ──────────────────────────────────────────────────────────
 * Vztah bez jediného vstupu hlásí `employment_without_inputs` a pravidelnou
 * složku bez vstupu `recurring_component_without_input`. Pracovní poměr, který
 * měl zadanou třeba jen odměnu nebo stravné, ale základní mzdu ne, neviděla
 * ani jedna kontrola a běh ho bez zmínky spočítal bez mzdy.
 *
 * ── Pravidlo ────────────────────────────────────────────────────────────────
 * Mzda má být tam, kde se pracovalo. Rozhoduje odpracovaná doba schváleného
 * měsíce: s nulou (celý měsíc nemoci, mateřské, neplaceného volna, dovolené
 * nebo překážky) se nehlásí nic. Není-li doba známá, hlásí se jen činný vztah
 * bez schválené nepřítomnosti; částečnou nepřítomnost bez docházky posoudit
 * nejde a chybějící docházku hlásí `time_month_missing`.
 *
 * Mzdou se rozumí základní, hodinová i úkolová mzda a provize. Vlastní složka
 * druhu „jiné" může mzdu nahrazovat, proto se také bere jako zadaná. Zapsaná
 * nula je rozhodnutí účetní, ne mezera. Je to varování, ne závora.
 */
final class PayrollRunMissingBaseWage
{
    public const CODE = 'employment_without_base_wage';

    private const WAGE_KINDS = [
        PayrollComponentKind::BASE_WAGE->value,
        PayrollComponentKind::HOURLY_WAGE->value,
        PayrollComponentKind::TASK_WAGE->value,
        PayrollComponentKind::COMMISSION->value,
        PayrollComponentKind::OTHER->value,
    ];

    /**
     * @param array<string,mixed> $employment řádek {@see PayrollRunSnapshotBuilder::employmentRows()}
     * @param list<array<string,mixed>> $inputs schválené vstupy vztahu ve tvaru snímku
     * @param array<string,mixed>|null $timeMonth pracovní měsíc ve tvaru snímku
     * @param list<array<string,mixed>> $absences schválené nepřítomnosti vztahu v měsíci
     */
    public static function validation(
        array $employment,
        array $inputs,
        ?array $timeMonth,
        array $absences,
        string $periodStart,
    ): ?PayrollRunValidation {
        if (($employment['relation_type'] ?? null) !== 'employment'
            || ($employment['remuneration_type'] ?? null) === 'hourly'
            || $inputs === []
        ) {
            return null;
        }
        foreach ($inputs as $input) {
            if (in_array($input['component']['component_kind'] ?? null, self::WAGE_KINDS, true)) {
                return null;
            }
        }
        $worked = $timeMonth['jmhz_work_summary']['values']['worked_millihours'] ?? null;
        $wageDue = $worked === null
            ? ($employment['employment_status'] ?? null) === 'active' && $absences === []
            : (int) $worked > 0;
        if (!$wageDue) {
            return null;
        }

        $employmentId = (int) $employment['employment_id'];
        $agreed = (int) ($employment['monthly_gross_minor'] ?? 0);
        $name = (string) ($employment['full_name'] ?? '');

        return new PayrollRunValidation(
            'warning',
            self::CODE,
            'employment',
            $employmentId,
            $agreed > 0
                ? sprintf(
                    '%s: pracovní poměr má v období jen vedlejší mzdové složky, základní mzda chybí. '
                    . 'Sjednaná měsíční mzda je %s Kč. Zadejte ji v Rychlém měsíčním vstupu; pokud za '
                    . 'měsíc opravdu nenáleží, zapište u základní složky 0 Kč.',
                    $name,
                    number_format($agreed / 100, $agreed % 100 === 0 ? 0 : 2, ',', ' '),
                )
                : sprintf(
                    '%s: pracovní poměr má v období jen vedlejší mzdové složky, základní mzda chybí '
                    . 'a v podmínkách vztahu není sjednaná ani měsíční mzda. Doplňte mzdu v podmínkách '
                    . 'vztahu a zadejte ji do měsíce; pokud za měsíc opravdu nenáleží, zapište '
                    . 'u základní složky 0 Kč.',
                    $name,
                ),
            $agreed > 0
                ? '/payroll/quick-inputs?period=' . substr($periodStart, 0, 7) . '&employment=' . $employmentId
                : '/payroll/people?person=' . (int) $employment['employee_id'] . '&employment=' . $employmentId
                    . '&panel=employment_terms&field=monthly_gross_minor',
        );
    }
}
