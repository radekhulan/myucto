<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Množinové načtení podkladů mzdového snapshotu.
 *
 * Snapshot dřív sahal do databáze zvlášť za každou osobu a každý pracovní vztah,
 * takže běh nad ~300 osobami vygeneroval tisíce round-tripů uvnitř jedné transakce
 * a nedoběhl. Tenhle loader načte tytéž řádky jedním dotazem na tabulku (po
 * dávkách nad zmrazenou množinou ID) a seskupí je v PHP.
 *
 * Dvě pravidla, na kterých stojí bajtová shoda snapshotu:
 *
 * 1. `ORDER BY` zůstává PŘESNĚ takový, jaký byl v dotazu za jednu osobu. Podposloupnost
 *    globálně seřazeného výsledku pro jedno ID má totiž stejné pořadí jako samostatný
 *    dotaz — přidávat do řazení skupinový klíč by bylo zbytečné a maskovalo by chybu.
 * 2. Seskupovací sloupec se vybírá pod vlastním aliasem a po seskupení se z řádku
 *    zase odstraní, takže volající dostane bajtově týž řádek jako dřív.
 */
final class PayrollRunSnapshotBatchLoader
{
    /**
     * Velikost dávky. Pět set zaměstnanců může mít více pracovních vztahů;
     * tisíc ID je stále hluboko pod limitem serveru a udrží takový běh v jedné
     * množinové dávce.
     */
    public const CHUNK_SIZE = 1_000;

    /** Alias skupinového klíče — nesmí kolidovat se sloupcem žádné z tabulek. */
    private const GROUP_KEY = 'snapshot_group_key';

    public function __construct(private readonly Connection $db) {}

    /**
     * @param list<int> $employmentIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function hourlyRemunerationTerms(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
        string $periodEnd,
    ): array {
        $rows = $this->fetch(
            'SELECT term.id, term.row_version, term.effective_from, term.effective_to,
                    term.remuneration_type, term.hourly_rate_minor, term.monthly_gross_minor, term.weekly_hours, term.workload_basis_points, term.remuneration_basis_kind, term.remuneration_basis,
                    term.employment_id AS ' . self::GROUP_KEY . '
               FROM payroll_employment_terms term
              WHERE term.supplier_id = ? AND term.employment_id IN (%s)
                AND term.effective_from <= ?
                AND (term.effective_to IS NULL OR term.effective_to >= ?)
                AND EXISTS (SELECT 1 FROM payroll_employment_terms hourly FORCE INDEX (idx_payroll_employment_term_effective)
                     WHERE hourly.supplier_id = term.supplier_id AND hourly.employment_id = term.employment_id
                       AND hourly.remuneration_type = "hourly" AND hourly.effective_from <= ?
                       AND (hourly.effective_to IS NULL OR hourly.effective_to >= ?))
              ORDER BY term.effective_from, term.id',
            [$supplierId],
            $employmentIds,
            [$periodEnd, $periodStart, $periodEnd, $periodStart],
        );
        foreach ($rows as &$row) {
            foreach (['id', 'row_version', 'hourly_rate_minor', 'monthly_gross_minor', 'workload_basis_points'] as $field) {
                $row[$field] = $row[$field] === null ? null : (int) $row[$field];
            }
        }
        unset($row);

        return $this->grouped($rows);
    }

    /** @param list<int> $employmentIds @return array<int,list<array<string,mixed>>> */
    public function remunerationTerms(int $supplierId, array $employmentIds, string $periodStart, string $periodEnd): array
    {
        $rows = $this->fetch(
            'SELECT term.id, term.row_version, term.effective_from, term.effective_to,
                    term.remuneration_type, term.hourly_rate_minor, term.monthly_gross_minor, term.weekly_hours, term.workload_basis_points, term.remuneration_basis_kind, term.remuneration_basis,
                    term.employment_id AS ' . self::GROUP_KEY . '
               FROM payroll_employment_terms term
              WHERE term.supplier_id = ? AND term.employment_id IN (%s)
                AND term.effective_from <= ? AND (term.effective_to IS NULL OR term.effective_to >= ?)
              ORDER BY term.effective_from, term.id',
            [$supplierId], $employmentIds, [$periodEnd, $periodStart],
        );
        foreach ($rows as &$row) foreach (['id', 'row_version', 'hourly_rate_minor', 'monthly_gross_minor', 'workload_basis_points'] as $field) {
            $row[$field] = $row[$field] === null ? null : (int) $row[$field];
        }
        unset($row);
        return $this->grouped($rows);
    }

    /**
     * Docházkové měsíce podle pracovního vztahu.
     *
     * `payroll_time_months` má UNIQUE (supplier_id, employment_id, period_start),
     * takže na vztah připadá nejvýš jeden řádek — stejně jako u původního fetch().
     *
     * @param list<int> $employmentIds
     * @return array<int,array<string,mixed>>
     */
    public function timeMonths(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
    ): array {
        return $this->single($this->fetch(
            'SELECT month_row.id, month_row.status, month_row.revision_no,
                    month_row.row_version, month_row.approved_at,
                    summary.id AS summary_id,
                    spec.package_key AS spec_package_key,
                    spec.manifest_sha256 AS stored_spec_manifest_sha256,
                    summary.spec_manifest_sha256,
                    summary.scenario_catalog_key,
                    summary.scenario_manifest_sha256,
                    summary.control_catalog_key,
                    summary.control_manifest_sha256,
                    summary.derivation_version,
                    summary.source_snapshot_json,
                    summary.source_snapshot_sha256,
                    summary.standard_fund_millihours,
                    summary.agreed_fund_millihours,
                    summary.weekly_work_centihours,
                    summary.evidence_days,
                    summary.worked_millihours,
                    summary.worked_days,
                    summary.overtime_millihours,
                    summary.conditional_blocks_confirmed,
                    summary.unworked_hours_occurred,
                    summary.work_obstacles_occurred,
                    summary.unworked_total_millihours,
                    summary.unworked_paid_millihours,
                    summary.dpn_without_employer_compensation_millihours,
                    summary.dpn_with_employer_compensation_millihours,
                    summary.vacation_millihours,
                    summary.care_millihours,
                    summary.employee_obstacle_paid_millihours,
                    summary.employer_obstacle_millihours,
                    summary.maternity_millihours,
                    summary.paternity_millihours,
                    summary.parental_millihours,
                    summary.unpaid_leave_millihours,
                    summary.unexcused_millihours,
                    summary.compensatory_time_off_millihours,
                    summary.holiday_millihours,
                    summary.holiday_unpaid_millihours,
                    summary.holiday_time_off_millihours,
                    summary.confirmation_note,
                    summary.provenance_json,
                    summary.summary_sha256,
                    month_row.employment_id AS ' . self::GROUP_KEY . '
               FROM payroll_time_months month_row
               LEFT JOIN payroll_jmhz_work_month_revisions summary
                 ON summary.supplier_id = month_row.supplier_id
                AND summary.time_month_id = month_row.id
                AND summary.time_month_revision_no = month_row.revision_no
               LEFT JOIN payroll_jmhz_spec_packages spec
                 ON spec.id = summary.spec_package_id
              WHERE month_row.supplier_id = ?
                AND month_row.employment_id IN (%s)
                AND month_row.period_start = ?',
            [$supplierId],
            $employmentIds,
            [$periodStart],
        ));
    }

    /**
     * Počty pravidelných složek účinných v měsíci, ze kterých za měsíc ještě
     * nevznikl žádný nezrušený vstup. Běh je nevidí: počítá jen ze vstupů.
     *
     * @param list<int> $employmentIds
     * @return array<int,int>
     */
    public function pendingRecurringCounts(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
        string $periodEnd,
    ): array {
        $counts = [];
        foreach ($this->fetch(
            'SELECT recurring.employment_id AS ' . self::GROUP_KEY . ', COUNT(*) AS pending_count
               FROM payroll_recurring_components recurring
              WHERE recurring.supplier_id = ?
                AND recurring.employment_id IN (%s)
                AND recurring.is_active = 1
                AND recurring.valid_from <= ?
                AND (recurring.valid_to IS NULL OR recurring.valid_to >= ?)
                AND NOT EXISTS (
                    SELECT 1
                      FROM payroll_inputs input
                     WHERE input.supplier_id = recurring.supplier_id
                       AND input.recurring_component_id = recurring.id
                       AND input.period_start = ?
                       AND input.status <> "cancelled"
                )
              GROUP BY recurring.employment_id',
            [$supplierId],
            $employmentIds,
            [$periodEnd, $periodStart, $periodStart],
        ) as $row) {
            $counts[(int) $row[self::GROUP_KEY]] = (int) $row['pending_count'];
        }

        return $counts;
    }

    /**
     * Pravidelné základní mzdy pevnou částkou účinné v měsíci a sjednané
     * měsíční mzdy podmínek vztahu, které platí aspoň část doby jejich
     * účinnosti v měsíci ({@see PayrollRunRecurringBaseWage}). Řádek na
     * dvojici předpis a podmínky; předpis bez podmínek má jeden řádek
     * s prázdnými podmínkami.
     *
     * @param list<int> $employmentIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function recurringBaseWageTerms(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
        string $periodEnd,
    ): array {
        return $this->grouped($this->fetch(
            'SELECT recurring.id AS recurring_id,
                    recurring.amount_minor AS recurring_amount_minor,
                    component.code AS component_code,
                    employment.monthly_gross_minor AS employment_monthly_gross_minor,
                    term.monthly_gross_minor AS term_monthly_gross_minor,
                    term.remuneration_type AS term_remuneration_type,
                    recurring.employment_id AS ' . self::GROUP_KEY . '
               FROM payroll_recurring_components recurring
               JOIN payroll_component_definitions component
                 ON component.supplier_id = recurring.supplier_id
                AND component.id = recurring.component_id
                AND component.component_kind = "base_wage"
               JOIN payroll_employments employment
                 ON employment.supplier_id = recurring.supplier_id
                AND employment.id = recurring.employment_id
               LEFT JOIN payroll_employment_terms term
                 ON term.supplier_id = recurring.supplier_id
                AND term.employment_id = recurring.employment_id
                AND term.effective_from <= LEAST(COALESCE(recurring.valid_to, ?), ?)
                AND (term.effective_to IS NULL OR term.effective_to >= GREATEST(recurring.valid_from, ?))
              WHERE recurring.supplier_id = ?
                AND recurring.employment_id IN (%s)
                AND recurring.is_active = 1
                AND recurring.calculation_kind = "fixed_amount"
                AND recurring.valid_from <= ?
                AND (recurring.valid_to IS NULL OR recurring.valid_to >= ?)
              ORDER BY recurring.employment_id, recurring.id, term.effective_from, term.id',
            [$periodEnd, $periodEnd, $periodStart, $supplierId],
            $employmentIds,
            [$periodEnd, $periodStart],
        ));
    }

    /**
     * Počty nerozhodnutých nepřítomností zasahujících do období podle pracovního
     * vztahu: žádost bez rozhodnutí a schválená nepřítomnost s rozpracovanou
     * opravou. Snímek běhu bere jen schválené ({@see self::absences()}), takže
     * bez téhle kontroly by běh nerozhodnutou nepřítomnost tiše vynechal.
     *
     * @param list<int> $employmentIds
     * @return array<int,int>
     */
    public function undecidedAbsenceCounts(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
        string $periodEnd,
    ): array {
        $counts = [];
        foreach ($this->fetch(
            'SELECT employment_id AS ' . self::GROUP_KEY . ', COUNT(*) AS undecided_count
               FROM payroll_absences
              WHERE supplier_id = ?
                AND employment_id IN (%s)
                AND (status = "requested" OR (status = "approved" AND correction_pending = 1))
                AND date_from <= ?
                AND date_to >= ?
              GROUP BY employment_id',
            [$supplierId],
            $employmentIds,
            [$periodEnd, $periodStart],
        ) as $row) {
            $counts[(int) $row[self::GROUP_KEY]] = (int) $row['undecided_count'];
        }

        return $counts;
    }

    /**
     * Počty neschválených vstupů podle pracovního vztahu.
     *
     * @param list<int> $employmentIds
     * @return array<int,int>
     */
    public function draftInputCounts(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
    ): array {
        $counts = [];
        foreach ($this->fetch(
            'SELECT employment_id AS ' . self::GROUP_KEY . ', COUNT(*) AS draft_count
               FROM payroll_inputs
              WHERE supplier_id = ?
                AND employment_id IN (%s)
                AND period_start = ?
                AND status = "draft"
              GROUP BY employment_id',
            [$supplierId],
            $employmentIds,
            [$periodStart],
        ) as $row) {
            $counts[(int) $row[self::GROUP_KEY]] = (int) $row['draft_count'];
        }

        return $counts;
    }

    /**
     * Neměnné úplné nároky a rozdíly vstupů; spojení přes FK je jediný důkaz původu.
     * @param list<int> $employmentIds
     * @return array{inputs:array<int,array<string,mixed>>,latest:array<int,list<array<string,mixed>>>,invalid:array<int,list<int>>}
     */
    public function hourlyFrozenClaims(int $supplierId, array $employmentIds, string $periodStart): array
    {
        $rows = $this->fetch(
            'WITH ranked AS (
                SELECT materialization.*, ROW_NUMBER() OVER (PARTITION BY materialization.claim_id ORDER BY materialization.sequence_no DESC) AS position
                  FROM payroll_hourly_wage_materializations materialization FORCE INDEX (idx_hourly_wage_materialization_employment)
                 WHERE materialization.supplier_id = ? AND materialization.employment_id IN (%s) AND materialization.accounting_period_start = ?
            ) SELECT ranked.*, claim.purpose, claim.claim_source, claim.work_period_start, HEX(ranked.evidence_hash) AS evidence_hex,
                     HEX(ranked.source_snapshot_hash) AS snapshot_hex, input.status AS input_status,
                     input.amount_minor AS input_amount, input.component_snapshot_json AS input_component_snapshot, input.source_snapshot_json AS input_snapshot_json,
                     HEX(input.source_snapshot_hash) AS input_snapshot_hex
                FROM ranked STRAIGHT_JOIN payroll_hourly_wage_claims claim ON claim.supplier_id = ranked.supplier_id AND claim.id = ranked.claim_id
                LEFT JOIN payroll_inputs input ON input.supplier_id = ranked.supplier_id AND input.id = ranked.input_id
               WHERE ranked.position = 1 OR input.status IN ("approved", "locked")
               ORDER BY ranked.employment_id, claim.purpose, ranked.sequence_no',
            [$supplierId], $employmentIds, [$periodStart],
        );
        $result = ['inputs' => [], 'latest' => [], 'invalid' => []];
        foreach ($rows as $row) {
            $id = (int) $row['employment_id'];
            $snapshot = (string) $row['source_snapshot_json'];
            $decoded = json_decode($snapshot, true);
            $claim = is_array($decoded) ? ($decoded['claim'] ?? null) : null;
            $valid = $row['claim_source'] === 'hourly_calculation'
                && hash_equals(strtolower((string) $row['snapshot_hex']), hash('sha256', $snapshot))
                && is_array($claim) && ($claim['purpose'] ?? null) === $row['purpose']
                && ($claim['ready'] ?? false) === true && ($claim['payable_minor'] ?? null) === (int) $row['full_amount_minor']
                && ($claim['worked_duration_units'] ?? null) === (int) $row['full_duration_units'];
            $inputId = $row['input_id'] === null ? null : (int) $row['input_id'];
            if ($inputId === null) $valid = $valid && (int) $row['delta_amount_minor'] === 0;
            else {
                $component = json_decode((string) ($row['input_component_snapshot'] ?? ''), true);
                $valid = $valid && is_array($component) && ($component['code'] ?? null) === ($claim['component_code'] ?? null)
                && in_array($row['input_status'], ['approved', 'locked'], true)
                && (int) $row['input_amount'] === (int) $row['delta_amount_minor']
                && is_string($row['input_snapshot_json']) && hash_equals($snapshot, $row['input_snapshot_json'])
                && hash_equals(strtolower((string) $row['input_snapshot_hex']), hash('sha256', $snapshot));
            }
            if (!$valid) { $result['invalid'][$id][] = (int) $row['id']; continue; }
            $dto = ['schema_version' => 'hourly-payslip-source.v1', 'input_id' => $inputId,
                'claim_id' => (int) $row['claim_id'], 'purpose' => (string) $row['purpose'],
                'work_period_start' => (string) $row['work_period_start'], 'sequence_no' => (int) $row['sequence_no'],
                'evidence_hash' => strtolower((string) $row['evidence_hex']), 'full_claim' => $claim,
                'previous_payable_minor' => (int) $row['full_amount_minor'] - (int) $row['delta_amount_minor'],
                'previous_worked_duration_units' => (int) $row['full_duration_units'] - (int) $row['duration_delta_units'],
                'delta_amount_minor' => (int) $row['delta_amount_minor'], 'worked_duration_delta_units' => (int) $row['duration_delta_units'],
                ...(isset($decoded['entitlement_context']) ? ['calculation_context' => $decoded['entitlement_context']] : []),
                ...(isset($decoded['minimum_wage']) ? ['minimum_wage' => $decoded['minimum_wage']] : [])];
            if ($inputId !== null) $result['inputs'][$inputId] = $dto;
            if ((int) $row['position'] === 1) $result['latest'][$id][] = $dto;
        }
        return $result;
    }

    /**
     * Schválené mzdové vstupy podle pracovního vztahu.
     *
     * @param list<int> $employmentIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function inputs(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
    ): array {
        return $this->grouped($this->fetch(
            'SELECT id, amount_minor, quantity_milliunits, source_kind, external_id,
                    source_period_start, component_snapshot_json,
                    HEX(component_snapshot_hash) AS component_snapshot_hash,
                    benefit_basket, benefit_exempt_minor, benefit_taxable_minor,
                    benefit_allocation_json,
                    employment_id AS ' . self::GROUP_KEY . '
               FROM payroll_inputs
              WHERE supplier_id = ?
                AND employment_id IN (%s)
                AND period_start = ?
                AND status IN ("approved", "locked")
              ORDER BY id',
            [$supplierId],
            $employmentIds,
            [$periodStart],
        ));
    }

    /**
     * Schválené absence a jejich stornované verze čekající na přepočet.
     *
     * @param list<int> $employmentIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function absences(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
        string $periodEnd,
    ): array {
        // Okno náhrady mzdy a potvrzení nároku na nemocenské ze schváleného
        // výpočtu náhrady DPN: z nich měsíční hlášení dělí vyloučené dny
        // § 18 odst. 7 na 10474 a 10475.
        return $this->grouped($this->fetch(
            'SELECT absence.id, absence.absence_type, absence.date_from, absence.date_to,
                    absence.status, absence.row_version,
                    absence.expected_childbirth_date, absence.childbirth_date,
                    absence.lone_carer,
                    absence.partial_first_minutes, absence.partial_last_minutes,
                    absence.timezone_name, absence.compensation_policy,
                    absence.obstacle_kind, absence.compensation_rate_basis_points,
                    absence.average_snapshot_id, absence.decided_at,
                    sickness.compensation_window_from,
                    sickness.compensation_window_to,
                    sickness.insurance_eligibility_confirmed,
                    absence.employment_id AS ' . self::GROUP_KEY . '
               FROM payroll_absences absence
               LEFT JOIN payroll_sickness_events sickness
                 ON sickness.supplier_id = absence.supplier_id
                AND sickness.absence_id = absence.id
              WHERE absence.supplier_id = ?
                AND absence.employment_id IN (%s)
                AND (absence.status = "approved"
                     OR (absence.status = "cancelled" AND absence.correction_pending = 1))
                AND absence.date_from <= ?
                AND absence.date_to >= ?
              ORDER BY absence.date_from, absence.id',
            [$supplierId],
            $employmentIds,
            [$periodEnd, $periodStart],
        ));
    }

    /**
     * Účinné dohody o srážkách podle zaměstnance.
     *
     * @param list<int> $employeeIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function deductionAgreements(
        int $supplierId,
        array $employeeIds,
        string $effectiveOn,
    ): array {
        return $this->grouped($this->fetch(
            'SELECT id, agreement_reference, title, deduction_kind, legal_basis,
                    creditor_is_employer, jmhz_target, priority_no,
                    requested_minor, total_limit_minor, withheld_total_minor,
                    taken_over_withheld_minor,
                    valid_from, valid_to, delivered_on, row_version,
                    employee_id AS ' . self::GROUP_KEY . '
               FROM payroll_deduction_agreements
              WHERE supplier_id = ?
                AND employee_id IN (%s)
                AND status = "active"
                AND valid_from <= ?
                AND (valid_to IS NULL OR valid_to >= ?)
              ORDER BY priority_no, id',
            [$supplierId],
            $employeeIds,
            [$effectiveOn, $effectiveOn],
        ));
    }

    /**
     * Aktivní výplatní pravidla podle zaměstnance — se zámkem, jako dřív.
     *
     * Pořadí zamykání zůstává „nejdřív pravidla, pak účty"; uvnitř tabulky teď
     * zámky padnou v jednom průchodu indexu místo N samostatných dotazů.
     *
     * @param list<int> $employeeIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function payoutRules(int $supplierId, array $employeeIds): array
    {
        return $this->grouped($this->fetch(
            'SELECT id, allocation_reference, destination_kind,
                    destination_reference, allocation_kind, amount_minor,
                    basis_points, priority_no, row_version,
                    employee_id AS ' . self::GROUP_KEY . '
               FROM payroll_payout_rules
              WHERE supplier_id = ?
                AND employee_id IN (%s)
                AND is_active = 1
              ORDER BY priority_no, id
              FOR UPDATE',
            [$supplierId],
            $employeeIds,
            [],
        ));
    }

    /**
     * Účinné výplatní účty podle zaměstnance — se zámkem, jako dřív.
     *
     * @param list<int> $employeeIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function payoutAccounts(
        int $supplierId,
        array $employeeIds,
        string $paymentDate,
    ): array {
        return $this->grouped($this->fetch(
            'SELECT id, label, LOWER(HEX(bank_account_hash)) AS bank_account_hash,
                    bank_account_masked, allocation_basis_points,
                    effective_from, effective_to, row_version,
                    verification_source, verified_on, verified_by,
                    employee_id AS ' . self::GROUP_KEY . '
               FROM payroll_person_accounts
              WHERE supplier_id = ?
                AND employee_id IN (%s)
                AND is_active = 1
                AND effective_from <= ?
                AND (effective_to IS NULL OR effective_to >= ?)
              ORDER BY id
              FOR UPDATE',
            [$supplierId],
            $employeeIds,
            [$paymentDate, $paymentDate],
        ));
    }

    /**
     * Dimenze (středisko / zakázka / činnost) přiřazené pracovnímu vztahu.
     *
     * Do snapshotu vstupují kvůli `default_account_code`: ten určuje nákladový účet
     * hrubé mzdy a zaúčtování jede nad ZMRAZENÝM snapshotem. Kdyby se dimenze četly
     * až při účtování, přeúčtování historické revize by použilo dnešní přiřazení
     * střediska a vyrobilo jiné zaúčtování než původní — přesně to, co snapshot
     * existuje aby vyloučil.
     *
     * @param list<int> $employmentIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function employmentDimensions(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
        string $periodEnd,
    ): array {
        // Firemní hodnota se bere jen tehdy, když ji firma vidí (vlastní, nebo
        // ze skupiny firem) — vazbu cizí hodnoty by deník uložil bez námitek,
        // FK hlídá jen dvojici typ–hodnota.
        return $this->grouped($this->fetch(
            'SELECT d.dimension_type, d.code, d.name, d.default_account_code,
                    ed.share_percent,
                    GREATEST(ed.valid_from, d.valid_from) AS effective_from,
                    LEAST(COALESCE(ed.valid_to, "9999-12-31"),
                          COALESCE(d.valid_to, "9999-12-31")) AS effective_to,
                    dv.type_id AS company_dimension_type_id,
                    dv.id AS company_dimension_value_id,
                    ed.employment_id AS ' . self::GROUP_KEY . '
               FROM payroll_employment_dimensions ed
               JOIN payroll_dimensions d
                 ON d.supplier_id = ed.supplier_id
                AND d.id = ed.dimension_id
               JOIN supplier s
                 ON s.id = ed.supplier_id
          LEFT JOIN dimension_values dv
                 ON dv.id = d.dimension_value_id
                AND (dv.supplier_id = s.id
                     OR (dv.supplier_group_id IS NOT NULL
                         AND dv.supplier_group_id = s.supplier_group_id))
              WHERE ed.supplier_id = ?
                AND ed.employment_id IN (%s)
                AND ed.valid_from <= ?
                AND (ed.valid_to IS NULL OR ed.valid_to >= ?)
                AND d.is_active = 1
                AND d.valid_from <= ?
                AND (d.valid_to IS NULL OR d.valid_to >= ?)
              ORDER BY d.dimension_type, d.code, d.id, ed.valid_from',
            [$supplierId],
            $employmentIds,
            [$periodEnd, $periodStart, $periodEnd, $periodStart],
        ));
    }

    /**
     * Sloupce záměru, které se zmrazují do snímku vstupů běhu. Cokoli dalšího
     * z {@see self::discountIntentRecords()} slouží jen validacím — přidat to do
     * snímku by změnilo `input_hash` všech dosavadních revizí.
     */
    private const DISCOUNT_INTENT_SNAPSHOT_KEYS = [
        'status', 'intent_from', 'intent_to', 'accepted_on', 'discount_reason',
    ];

    /**
     * Doložený záměr uplatňovat slevu na pojistném (OZUSPOJ) podle vztahu.
     *
     * Vrací JEN stavy, které záměr skutečně dokládají — `accepted` a `ended`.
     * Rozpracovaný ani odmítnutý záměr se do zmrazeného vstupu nedostane, aby
     * z něj nešlo omylem počítat slevu; § 7a odst. 5 váže nárok na okamžik
     * DORUČENÍ oznámení ČSSZ, ne na to, že ho někdo v aplikaci vyplnil.
     *
     * `environment = "production"` je záměrné: záměr podaný do testovacího
     * prostředí ČSSZ nezaložil nikomu žádný nárok a nesmí zlevnit skutečné
     * pojistné.
     *
     * @param list<int> $employmentIds
     * @return array<int,array<string,mixed>>
     */
    public function discountIntents(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
        string $periodEnd,
    ): array {
        return array_map(
            self::snapshotDiscountIntent(...),
            $this->discountIntentRecords($supplierId, $employmentIds, $periodStart, $periodEnd),
        );
    }

    /**
     * Totéž co {@see self::discountIntents()}, ale včetně údajů, které do
     * snímku nepatří (`employee_informed_on` a `predecessor_source` pro
     * validaci poučení zaměstnance podle § 23d odst. 2). Jediný dotaz, ať se
     * počet round-tripů snímku nezvýší.
     *
     * @param list<int> $employmentIds
     * @return array<int,array<string,mixed>>
     */
    public function discountIntentRecords(
        int $supplierId,
        array $employmentIds,
        string $periodStart,
        string $periodEnd,
    ): array {
        return $this->single($this->fetch(
            'SELECT status, intent_from, intent_to, accepted_on,
                    discount_reason, employee_informed_on, predecessor_source,
                    employment_id AS ' . self::GROUP_KEY . '
               FROM payroll_discount_intents
              WHERE supplier_id = ?
                AND environment = "production"
                AND employment_id IN (%s)
                AND status IN ("accepted", "ended")
                AND intent_from <= ?
                AND (intent_to IS NULL OR intent_to >= ?)
              ORDER BY intent_from DESC, id DESC',
            [$supplierId],
            $employmentIds,
            [$periodEnd, $periodStart],
        ));
    }

    /**
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    public static function snapshotDiscountIntent(array $record): array
    {
        return array_intersect_key($record, array_flip(self::DISCOUNT_INTENT_SNAPSHOT_KEYS));
    }

    /**
     * Spustí dotaz po dávkách a vrátí spojený výsledek.
     *
     * @param list<mixed> $leading parametry PŘED seznamem ID
     * @param list<int> $ids
     * @param list<mixed> $trailing parametry ZA seznamem ID
     * @return list<array<string,mixed>>
     */
    private function fetch(
        string $sql,
        array $leading,
        array $ids,
        array $trailing,
    ): array {
        $unique = array_values(array_unique($ids));
        if ($unique === []) {
            return [];
        }
        $rows = [];
        foreach (array_chunk($unique, self::CHUNK_SIZE) as $chunk) {
            $statement = $this->db->pdo()->prepare(
                sprintf($sql, implode(', ', array_fill(0, count($chunk), '?'))),
            );
            $statement->execute([...$leading, ...$chunk, ...$trailing]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<int,list<array<string,mixed>>>
     */
    private function grouped(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $key = (int) $row[self::GROUP_KEY];
            unset($row[self::GROUP_KEY]);
            $grouped[$key][] = $row;
        }

        return $grouped;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function single(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $key = (int) $row[self::GROUP_KEY];
            unset($row[self::GROUP_KEY]);
            $indexed[$key] ??= $row;
        }

        return $indexed;
    }
}
