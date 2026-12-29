<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Měsíční úhrny daně a bonusů za firmu pro žádosti podle § 35d odst. 5 a 9 ZDP.
 *
 * Čte JEN skalární souhrny ze zmrazených zákonných výsledků aktuálně
 * schválených revizí — stejný přístup jako {@see PayrollAnnualReportRepository}.
 * Osobní snapshoty se ven nevynášejí, z osob se čtou jen částky, které kořenový
 * souhrn nerozlišuje: daň ze samostatného základu a doplatky ze zúčtování.
 *
 * Období může mít VÍC běhů (unikát je `supplier_id + period_start +
 * office_scope_id`), takže se sčítá napříč všemi. Žádost jde jednomu správci
 * daně za celou firmu, ne za mzdové středisko.
 */
final class PayrollTaxBonusClaimRepository
{
    public function __construct(private readonly Connection $db) {}

    /**
     * Úhrny za jeden kalendářní měsíc.
     *
     * @return list<array{
     *   revision_id:int,
     *   period_start:string,
     *   payment_date:?string,
     *   advance_tax_minor:mixed,
     *   monthly_bonus_minor:mixed,
     *   withholding_tax_minor:mixed
     * }>
     */
    public function approvedMonthlyTotals(int $supplierId, int $year, int $month): array
    {
        $periodStart = sprintf('%04d-%02d-01', $year, $month);
        $statement = $this->db->pdo()->prepare(
            'SELECT revision.id AS revision_id,
                    run.period_start,
                    run.payment_date,
                    JSON_VALUE(tax.result_snapshot_json, "$.advance_tax_minor_units")
                        AS advance_tax_minor,
                    JSON_VALUE(tax.result_snapshot_json, "$.tax_bonus_minor_units")
                        AS monthly_bonus_minor,
                    JSON_VALUE(tax.result_snapshot_json, "$.withholding_tax_minor_units")
                        AS withholding_tax_minor
               FROM payroll_runs run
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = run.supplier_id
                AND revision.run_id = run.id
                AND revision.revision_no = run.current_revision_no
               JOIN payroll_statutory_results tax
                 ON tax.supplier_id = revision.supplier_id
                AND tax.revision_id = revision.id
                AND tax.calculation_kind = "income_tax"
                AND tax.result_status = "calculated"
               JOIN payroll_statutory_results net
                 ON net.supplier_id = revision.supplier_id
                AND net.revision_id = revision.id
                AND net.calculation_kind = "net_pay"
                AND net.result_status = "calculated"
              WHERE run.supplier_id = ?
                AND run.period_start = ?
                AND revision.status = "approved"
              ORDER BY run.id',
        );
        $statement->execute([$supplierId, $periodStart]);

        /** @var list<array{revision_id:int,period_start:string,payment_date:?string,advance_tax_minor:mixed,monthly_bonus_minor:mixed,withholding_tax_minor:mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * Daň ze samostatného základu (§ 6 odst. 4) po osobách, z týchž zmrazených
     * výsledků, ze kterých staví odvod
     * {@see \MyInvoice\Service\Payroll\Payment\PayrollIncomeTaxLiabilityMaterializer}.
     *
     * O tom, zda jde o zálohu, nerozhoduje dotaz, ale
     * {@see \MyInvoice\Service\Payroll\IncomeTax\SeparateTaxBaseRegime}
     * podle klíčů, které se tu vracejí beze změny.
     *
     * @param list<int> $revisionIds
     * @return list<array{
     *   revision_id:int,
     *   separate_base_regime:?string,
     *   calculation_date:?string,
     *   withholding_tax_minor:mixed
     * }>
     */
    public function separateBaseTaxes(int $supplierId, array $revisionIds): array
    {
        if ($revisionIds === []) {
            return [];
        }
        $statement = $this->db->pdo()->prepare(sprintf(
            'SELECT tax.revision_id,
                    JSON_VALUE(person.result_snapshot_json, "$.separate_base_regime") AS separate_base_regime,
                    JSON_VALUE(person.result_snapshot_json, "$.calculation_date") AS calculation_date,
                    JSON_VALUE(person.result_snapshot_json, "$.withholding_tax_minor_units") AS withholding_tax_minor
               FROM payroll_statutory_results tax
               JOIN payroll_statutory_person_results person
                 ON person.supplier_id = tax.supplier_id
                AND person.statutory_result_id = tax.id
              WHERE tax.supplier_id = ?
                AND tax.calculation_kind = "income_tax"
                AND tax.revision_id IN (%s)
              ORDER BY person.id',
            implode(', ', array_fill(0, count($revisionIds), '?')),
        ));
        $statement->execute([$supplierId, ...$revisionIds]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Doplatky ze zúčtování po osobách: co se vyplatilo v čisté mzdě a z čeho se
     * to podle provedeného ročního zúčtování skládá (§ 35d odst. 7).
     *
     * Vrací se i strana, která nemá protějšek, aby neshodu poznal volající.
     *
     * @param list<int> $revisionIds
     * @return list<array{
     *   employee_id:int,
     *   paid_minor:mixed,
     *   payable_minor:mixed,
     *   tax_difference_minor:mixed,
     *   bonus_difference_minor:mixed
     * }>
     */
    public function annualSettlementPayouts(int $supplierId, array $revisionIds): array
    {
        if ($revisionIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($revisionIds), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT person.employee_id,
                    CAST(JSON_VALUE(person.result_snapshot_json, "$.annual_settlement_minor_units") AS SIGNED) AS paid_minor,
                    outcome.payable_minor, outcome.tax_difference_minor, outcome.bonus_difference_minor
               FROM payroll_statutory_results net
               JOIN payroll_statutory_person_results person
                 ON person.supplier_id = net.supplier_id
                AND person.statutory_result_id = net.id
                AND person.result_status = "calculated"
               LEFT JOIN payroll_annual_settlement_outcomes outcome
                 ON outcome.supplier_id = net.supplier_id
                AND outcome.employee_id = person.employee_id
                AND outcome.payout_revision_id = net.revision_id
              WHERE net.supplier_id = ?
                AND net.calculation_kind = "net_pay"
                AND net.revision_id IN (' . $in . ')
                AND (JSON_VALUE(person.result_snapshot_json, "$.annual_settlement_minor_units") > 0
                     OR outcome.id IS NOT NULL)
              UNION ALL
             SELECT outcome.employee_id, NULL,
                    outcome.payable_minor, outcome.tax_difference_minor, outcome.bonus_difference_minor
               FROM payroll_annual_settlement_outcomes outcome
              WHERE outcome.supplier_id = ?
                AND outcome.payout_revision_id IN (' . $in . ')
                AND NOT EXISTS (
                    SELECT 1
                      FROM payroll_statutory_results net
                      JOIN payroll_statutory_person_results person
                        ON person.supplier_id = net.supplier_id
                       AND person.statutory_result_id = net.id
                       AND person.result_status = "calculated"
                     WHERE net.supplier_id = outcome.supplier_id
                       AND net.revision_id = outcome.payout_revision_id
                       AND net.calculation_kind = "net_pay"
                       AND person.employee_id = outcome.employee_id
                )',
        );
        $statement->execute([$supplierId, ...$revisionIds, $supplierId, ...$revisionIds]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
