<?php

declare(strict_types=1);

namespace MyInvoice\Service\Portfolio;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Payroll\Deadline\PayrollTaxStatementDeadlinePolicy;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;
use MyInvoice\Service\Tax\VatPaymentInstruction;
use PDO;

final class PortfolioAgendaEvidence
{
    public function __construct(private readonly Connection $db) {}

    /** @param array<string,list<int>> $scopes Firmy s agendou a právem na její zdroj. */
    public function load(array $scopes, int $year): array
    {
        $from = sprintf('%04d-01-01', $year);
        $next = sprintf('%04d-01-01', $year + 1);
        $corporate = $this->corporateTaxReturns($scopes['corporate_tax'] ?? [], $year);
        return [
            'filings' => $this->filings($scopes, $year, $corporate),
            'prepared' => $this->filings($scopes, $year, $corporate, false),
            'vat_payments' => $this->vatPayments($scopes['vat'] ?? [], $year),
            'bank_until' => $this->bankUntil(self::union($scopes, ['vat', 'tax_advances']), $year),
            'accounting' => $this->accounting($scopes['accounting'] ?? [], $from, $next),
            'closing' => $this->closing($scopes['closing'] ?? [], $year, $from, $next),
            'payroll' => $this->payroll($scopes['payroll'] ?? [], $from, $next),
            'jmhz' => $this->jmhz($scopes['jmhz'] ?? [], $from, $next),
            'tax_advances' => $this->advances($scopes['tax_advances'] ?? [], $from, $next),
            'employments' => $this->employments(self::union($scopes, ['payroll', 'jmhz']), $year),
            'payroll_statements' => PayrollTaxStatementDeadlinePolicy::statementRequiredForYear($year)
                ? $this->payrollStatements(self::union($scopes, ['payroll_income_tax', 'withholding_tax']), $from, $next) : [],
            'corporate_tax' => $corporate,
            'summary_history' => $this->summaryHistory($scopes['summary_report'] ?? [], $year - 1),
        ];
    }

    public function profiles(array $ids, int $year): array
    {
        $bound = self::slots($ids);
        $profiles = [];
        foreach ($this->rows(
            "SELECT s.id, c.iso2, s.taxpayer_type, s.is_vat_payer, s.vat_period, s.oss_enabled,
                    s.oss_valid_from, s.oss_valid_to, s.accounting_mode,
                    COALESCE(t.flat_tax_band, s.flat_tax_band) AS flat_tax_band
               FROM supplier s JOIN countries c ON c.id = s.country_id
          LEFT JOIN tax_profiles t ON t.supplier_id = s.id AND t.year = ?
              WHERE s.id IN ($bound)",
            [$year, ...$ids],
        ) as $row) {
            $profiles[$row['id']] = $row;
        }
        foreach ($this->rows(
            "SELECT supplier_id, effective_from, is_vat_payer FROM supplier_vat_status_history
              WHERE supplier_id IN ($bound) ORDER BY effective_from",
            $ids,
        ) as $row) {
            $profiles[$row['supplier_id']]['vat_history'][$row['effective_from']] = (bool) $row['is_vat_payer'];
        }
        foreach ($this->rows(
            "SELECT supplier_id, effective_from, accounting_mode FROM supplier_accounting_modes
              WHERE supplier_id IN ($bound) ORDER BY effective_from",
            $ids,
        ) as $row) {
            $profiles[$row['supplier_id']]['accounting_history'][$row['effective_from']] = $row['accounting_mode'];
        }
        return $profiles;
    }

    /**
     * Podaná podání, nebo s `$filed = false` vytvořená, ale zatím nepodaná.
     *
     * @param array<int,array{year:int,ends_on:string}> $corporate {@see corporateTaxReturns()}
     */
    private function filings(array $scopes, int $year, array $corporate, bool $filed = true): array
    {
        $forms = [];
        $ids = [];
        foreach (PortfolioAgendaCatalog::definitions() as $code => $definition) {
            if (isset($definition['form']) && ($scopes[$code] ?? []) !== []) {
                $forms[$definition['form']] = [$code, array_fill_keys($scopes[$code], true)];
                $ids = [...$ids, ...$scopes[$code]];
            }
        }
        if ($forms === []) {
            return [];
        }
        $ids = array_values(array_unique($ids));
        $boundIds = self::slots($ids);
        $boundForms = self::slots($forms);
        $rows = $this->rows(
            "SELECT id, supplier_id, form_code, period_year, period_month, period_quarter,
                    CASE WHEN status IN ('submitted','accepted','rejected') THEN status
                         WHEN validation_status = 'failed' THEN 'invalid' ELSE 'generated' END AS status,
                    COALESCE(submitted_at, generated_at) AS filed_at
               FROM tax_submissions
              WHERE supplier_id IN ($boundIds) AND form_code IN ($boundForms) AND period_year IN (" . self::slots($years = self::yearKeys($year)) . ")
                AND " . ($filed ? "status IN ('submitted','accepted') AND validation_status <> 'failed'" : "status IN ('generated','downloaded','rejected')") . "
              ORDER BY filed_at DESC, id DESC",
            [...$ids, ...array_keys($forms), ...$years],
        );
        $result = [];
        foreach ($rows as $row) {
            [$code, $allowed] = $forms[$row['form_code']];
            $supplierId = (int) $row['supplier_id'];
            if (!isset($allowed[$supplierId]) || (int) $row['period_year'] !== ($code === 'corporate_tax' ? $corporate[$supplierId]['year'] ?? $year : $year)) {
                continue;
            }
            $bucket = match (true) {
                $row['period_month'] !== null && $row['period_quarter'] === null => 'monthly:' . (int) $row['period_month'],
                $row['period_month'] === null && $row['period_quarter'] !== null => 'quarterly:' . (int) $row['period_quarter'],
                $row['period_month'] === null && $row['period_quarter'] === null => 'yearly:1',
                default => null,
            };
            if ($bucket !== null) {
                $result[$supplierId][$code][$bucket] ??= [
                    'status' => $row['status'],
                    'at' => $row['filed_at'],
                    'link' => '/reports/submissions?submission_id=' . (int) $row['id'],
                ];
            }
        }
        return $result;
    }

    /**
     * Daň k úhradě podle přiznání k DPH a co z ní pokrývá banka. Za období platí poslední
     * podané řádné nebo opravné přiznání, bez něj poslední vytvořené. Načítá se i konec
     * předchozího roku a vše pozdější, aby se platba přičetla správnému období.
     *
     * @return array<int,array<string,array<string,mixed>>> firma => '2026-01-01:monthly' => úhrada
     */
    private function vatPayments(array $ids, int $year): array
    {
        if ($ids === []) {
            return [];
        }
        $bound = self::slots($ids);
        $chosen = [];
        foreach ($this->rows(
            "SELECT id, supplier_id, period_year, period_month, period_quarter, status IN ('submitted','accepted') AS filed
               FROM tax_submissions
              WHERE supplier_id IN ($bound) AND form_code = 'dphdp3' AND validation_status <> 'failed'
                AND form_variant NOT IN ('D','E') AND status IN ('submitted','accepted','generated','downloaded')
                AND (period_year BETWEEN ? AND ? OR (period_year = ? AND (period_month >= 10 OR period_quarter = 4)))
                AND ((period_month IS NULL) <> (period_quarter IS NULL))
              ORDER BY filed DESC, COALESCE(submitted_at, generated_at) DESC, id DESC",
            [...$ids, $year, $year + 1, $year - 1],
        ) as $row) {
            $quarter = $row['period_quarter'];
            $month = $quarter !== null ? ((int) $quarter - 1) * 3 + 1 : (int) $row['period_month'];
            $key = sprintf('%04d-%02d-01:%s', $row['period_year'], $month, $quarter !== null ? 'quarterly' : 'monthly');
            $chosen[$row['supplier_id']][$key] ??= $row;
        }
        if ($chosen === []) {
            return [];
        }
        $submissions = [];
        foreach ($chosen as $periods) {
            $submissions = [...$submissions, ...array_column($periods, 'id')];
        }
        $described = [];
        foreach (array_chunk($submissions, 200) as $chunk) {
            foreach ($this->rows('SELECT id, form_code, period_year, period_month, period_quarter, xml_content, summary_json
                FROM tax_submissions WHERE id IN (' . self::slots($chunk) . ')', $chunk) as $row) {
                $described[$row['id']] = VatPaymentInstruction::describe($row);
            }
        }
        $ordered = [];
        foreach (array_chunk($submissions, 1000) as $chunk) {
            $ordered += array_column($this->rows(
                'SELECT poi.tax_submission_id, MAX(po.created_at) AS ordered_at
                   FROM payment_order_items poi JOIN payment_orders po ON po.id = poi.payment_order_id
                  WHERE po.archived_at IS NULL AND poi.tax_submission_id IN (' . self::slots($chunk) . ')
                  GROUP BY poi.tax_submission_id',
                $chunk,
            ), 'ordered_at', 'tax_submission_id');
        }
        $payments = VatPaymentInstruction::officePayments($this->db->pdo(), array_keys($chosen), sprintf('%04d-10-01', $year - 1));

        $result = [];
        foreach ($chosen as $supplierId => $periods) {
            $returns = [];
            foreach ($periods as $key => $row) {
                $returns[$key] = ['described' => $described[$row['id']], 'submission' => $row];
            }
            $settled = VatPaymentInstruction::settle($returns, $payments[$supplierId] ?? []);
            foreach ($returns as $key => $return) {
                $tax = $return['described'];
                if ($tax['amendment'] || ($tax['payable'] <= 0 && $tax['refund'] <= 0)) {
                    continue;
                }
                $result[$supplierId][$key] = [
                    'amount' => $tax['payable'] > 0 ? $tax['payable'] : $tax['refund'],
                    'refund' => $tax['payable'] <= 0,
                    'paid' => $settled[$key]['paid'] ?? false,
                    'paid_amount' => $settled[$key]['paid_amount'] ?? 0.0,
                    'paid_at' => $settled[$key]['paid_at'] ?? null,
                    'due_on' => $tax['due_date'],
                    'ordered_at' => $ordered[$return['submission']['id']] ?? null,
                    'filed' => (bool) $return['submission']['filed'],
                    'link' => '/reports/submissions?submission_id=' . (int) $return['submission']['id'],
                ];
            }
        }
        return $result;
    }

    /** Den posledního pohybu z banky. Bez něj se nezaplacená daň nedá odlišit od nenahraného výpisu. */
    private function bankUntil(array $ids, int $year): array
    {
        if ($ids === []) {
            return [];
        }
        return array_column($this->rows(
            'SELECT bs.supplier_id, MAX(bt.posted_at) AS last_on
               FROM bank_statements bs JOIN bank_transactions bt ON bt.statement_id = bs.id
              WHERE bs.supplier_id IN (' . self::slots($ids) . ') AND bt.posted_at >= ?
              GROUP BY bs.supplier_id',
            [...$ids, sprintf('%04d-01-01', $year)],
        ), 'last_on', 'supplier_id');
    }

    private function accounting(array $ids, string $from, string $next): array
    {
        if ($ids === []) {
            return [];
        }
        $bound = self::slots($ids);
        $rows = $this->rows(
            "SELECT supplier_id, MONTH(entry_date) AS month_no, COUNT(*) AS entries
               FROM journal_entries
              WHERE supplier_id IN ($bound) AND entry_date >= ? AND entry_date < ?
                AND posted_at IS NOT NULL AND reversed_by IS NULL
              GROUP BY supplier_id, MONTH(entry_date)",
            [...$ids, $from, $next],
        );
        $result = [];
        foreach ($rows as $row) {
            $result[$row['supplier_id']][$row['month_no']] = (int) $row['entries'];
        }
        return $result;
    }

    private function closing(array $ids, int $year, string $from, string $next): array
    {
        if ($ids === []) {
            return [];
        }
        $bound = self::slots($ids);
        $rows = $this->rows(
            "SELECT p.supplier_id, p.id, p.status, p.closed_at, p.ends_on
               FROM accounting_periods p JOIN supplier s ON s.id = p.supplier_id AND s.accounting_mode = 'double_entry'
              WHERE p.supplier_id IN ($bound) AND p.ends_on >= ? AND p.ends_on < ?
              ORDER BY p.ends_on DESC, p.id DESC",
            [...$ids, $from, $next],
        );
        $result = [];
        foreach ($rows as $row) {
            $result[$row['supplier_id']] ??= [
                'status' => match ($row['status']) { 'closed' => 'closed', 'closing' => 'in_progress', default => null },
                'at' => $row['closed_at'],
                'link' => '/accounting/periods/' . (int) $row['id'] . '/closing',
            ];
        }
        foreach ($this->rows(
            "SELECT c.supplier_id, c.status, c.finalized_at
               FROM tax_evidence_closings c JOIN supplier s ON s.id = c.supplier_id AND s.accounting_mode = 'tax_evidence'
              WHERE c.supplier_id IN ($bound) AND c.year = ?",
            [...$ids, $year],
        ) as $row) {
            $result[$row['supplier_id']] = [
                'status' => $row['status'] === 'final' ? 'closed' : 'in_progress',
                'at' => $row['finalized_at'],
                'link' => '/reports/income-tax?year=' . $year,
            ];
        }
        return $result;
    }

    private function payroll(array $ids, string $from, string $next): array
    {
        if ($ids === []) {
            return [];
        }
        $bound = self::slots($ids);
        $rows = $this->rows(
            "SELECT supplier_id, period_start, COUNT(*) AS total,
                    SUM(status IN ('posted','payment_ready','paid','closed')) AS completed
               FROM payroll_runs
              WHERE supplier_id IN ($bound) AND period_start >= ? AND period_start < ? AND status <> 'cancelled'
              GROUP BY supplier_id, period_start",
            [...$ids, $from, $next],
        );
        return $this->grouped($rows, 'period_start');
    }

    private function jmhz(array $ids, string $from, string $next): array
    {
        if ($ids === []) {
            return [];
        }
        $bound = self::slots($ids);
        $agendas = ['JMHZ', ...JmhzSpecVersion::MONTHLY_AGENDA_CODES];
        $agendaSlots = self::slots($agendas);
        $rows = $this->rows(
            "SELECT o.supplier_id, o.period_start, COUNT(*) AS total,
                    SUM(o.status = 'fulfilled') AS completed,
                    MIN(CASE WHEN o.status <> 'fulfilled' THEN d.due_on END) AS due_on
               FROM payroll_obligations o
          LEFT JOIN payroll_submission_deadlines d ON d.supplier_id = o.supplier_id
                     AND d.environment = o.environment AND d.obligation_id = o.id AND d.deadline_kind = 'regular'
              WHERE o.supplier_id IN ($bound) AND o.environment = 'production' AND o.agenda_code IN ($agendaSlots)
                AND o.period_end >= ? AND o.period_end < ? AND o.status <> 'cancelled'
              GROUP BY o.supplier_id, o.period_start",
            [...$ids, ...$agendas, $from, $next],
        );
        return $this->grouped($rows, 'period_start');
    }

    private function advances(array $ids, string $from, string $next): array
    {
        if ($ids === []) {
            return [];
        }
        $bound = self::slots($ids);
        $rows = $this->rows(
            "SELECT supplier_id, due_date, COUNT(*) AS total, SUM(status = 'paid') AS completed,
                    SUM(amount) AS amount, SUM(CASE WHEN status = 'paid' THEN amount ELSE paid_amount END) AS paid_amount, MAX(paid_on) AS paid_on,
                    COALESCE(MIN(CASE WHEN status <> 'paid' THEN period_year END), MIN(period_year)) AS period_year
               FROM tax_advance_schedules
              WHERE supplier_id IN ($bound) AND advance_kind = 'tax' AND due_date >= ? AND due_date < ?
              GROUP BY supplier_id, due_date ORDER BY due_date",
            [...$ids, $from, $next],
        );
        return $this->grouped($rows, 'due_date');
    }

    /**
     * Měsíce roku, ve kterých firma měla aspoň jeden pracovněprávní vztah. Plánovaný nástup,
     * předregistrace ani nenastoupení se nepočítají; ukončený vztah jen s datem konce.
     */
    private function employments(array $ids, int $year): array
    {
        if ($ids === []) {
            return [];
        }
        $from = sprintf('%04d-01-01', $year);
        $last = sprintf('%04d-12-31', $year);
        $bound = self::slots($ids);
        $rows = $this->rows(
            "SELECT supplier_id, COALESCE(actual_start_date, start_date) AS starts_on, end_date
               FROM payroll_employments
              WHERE supplier_id IN ($bound)
                AND (status IN ('active','suspended') OR (status IN ('ended','archived') AND end_date IS NOT NULL))
                AND (actual_start_date <= ? OR (actual_start_date IS NULL AND start_date <= ?))
                AND (end_date IS NULL OR end_date >= ?)",
            [...$ids, $last, $last, $from],
        );
        $result = [];
        foreach ($rows as $row) {
            $first = max($row['starts_on'], $from);
            $end = $row['end_date'] === null ? $last : min($row['end_date'], $last);
            for ($month = (int) substr($first, 5, 2); $month <= (int) substr($end, 5, 2); ++$month) {
                $result[$row['supplier_id']][$month] = true;
            }
        }
        return $result;
    }

    /**
     * Podklad ročních vyúčtování daně ze závislé činnosti a srážkové daně: mzdy zpracované
     * v roce a schválená revize výpočtu se sraženou daní (stejný zdroj jako tiskopis DPSVD2).
     */
    private function payrollStatements(array $ids, string $from, string $next): array
    {
        if ($ids === []) {
            return [];
        }
        $bound = self::slots($ids);
        $result = [];
        foreach ($this->rows(
            "SELECT DISTINCT supplier_id FROM payroll_runs
              WHERE supplier_id IN ($bound) AND period_start >= ? AND period_start < ? AND status <> 'cancelled'",
            [...$ids, $from, $next],
        ) as $row) {
            $result[$row['supplier_id']]['payroll'] = true;
        }
        foreach ($this->rows(
            "SELECT DISTINCT run.supplier_id
               FROM payroll_runs run
               JOIN payroll_run_revisions revision ON revision.supplier_id = run.supplier_id
                    AND revision.run_id = run.id AND revision.revision_no = run.current_revision_no
               JOIN payroll_statutory_results tax ON tax.supplier_id = revision.supplier_id
                    AND tax.revision_id = revision.id AND tax.calculation_kind = 'income_tax' AND tax.result_status = 'calculated'
              WHERE run.supplier_id IN ($bound) AND run.period_start >= ? AND run.period_start < ? AND run.status <> 'cancelled'
                AND revision.status = 'approved'
                AND CAST(JSON_VALUE(tax.result_snapshot_json, '$.withholding_tax_minor_units') AS SIGNED) > 0",
            [...$ids, $from, $next],
        ) as $row) {
            $result[$row['supplier_id']]['withholding'] = true;
        }
        return $result;
    }

    /**
     * Přiznání DPPO roku $year: označení účetního období a jeho konec, u hospodářského roku tedy až v roce
     * následujícím. Začala-li v roce dvě období (změna účetního roku, vstup do likvidace), je to první
     * nepodané; rok je hotový, až jsou podaná všechna.
     *
     * @return array<int,array{year:int,ends_on:string}>
     */
    private function corporateTaxReturns(array $ids, int $year): array
    {
        if ($ids === []) {
            return [];
        }
        $bound = self::slots($ids);
        $periods = [];
        foreach ($this->rows(
            "SELECT supplier_id, fiscal_year, starts_on, ends_on, before_year_change FROM accounting_periods
              WHERE supplier_id IN ($bound) ORDER BY starts_on DESC",
            $ids,
        ) as $row) {
            $periods[$row['supplier_id']][] = $row;
        }
        $keys = self::yearKeys($year);
        $filed = [];
        foreach ($this->rows(
            "SELECT DISTINCT supplier_id, period_year FROM tax_submissions
              WHERE supplier_id IN ($bound) AND form_code = 'dppdp9' AND period_year IN (" . self::slots($keys) . ")
                AND status IN ('submitted','accepted') AND validation_status <> 'failed'",
            [...$ids, ...$keys],
        ) as $row) {
            $filed[$row['supplier_id']][(int) $row['period_year']] = true;
        }
        $result = [];
        foreach ($this->rows("SELECT id, fiscal_year_start_month FROM supplier WHERE id IN ($bound)", $ids) as $supplier) {
            $own = $periods[$supplier['id']] ?? [];
            $ends = array_intersect_key(array_column($own, 'ends_on', 'fiscal_year'), array_flip($keys));
            asort($ends);
            $open = array_diff_key($ends, $filed[$supplier['id']] ?? []);
            $key = array_key_first($open) ?? array_key_last($ends) ?? $year;
            $stored = $ends[$key] ?? null;
            if ($stored === null) {
                $stored = FiscalCalendar::fromPeriods($own, static fn (): int => max(1, (int) $supplier['fiscal_year_start_month']))
                    ->base()->periodEnd($year);
            }
            $result[(int) $supplier['id']] = ['year' => $key, 'ends_on' => (string) $stored];
        }
        return $result;
    }

    /** @return list<int> označení všech období, která v roce můžou začínat */
    private static function yearKeys(int $year): array
    {
        return array_map(static fn (int $part): int => FiscalPeriodKey::of($year, $part), range(1, FiscalPeriodKey::MAX_PART));
    }

    /** Periodicita posledního podaného souhrnného hlášení za předchozí rok. */
    private function summaryHistory(array $ids, int $year): array
    {
        if ($ids === []) {
            return [];
        }
        $bound = self::slots($ids);
        $result = [];
        foreach ($this->rows(
            "SELECT supplier_id, period_month, period_quarter
               FROM tax_submissions
              WHERE supplier_id IN ($bound) AND form_code = 'dphshv' AND period_year = ?
                AND status IN ('submitted','accepted') AND validation_status <> 'failed'
                AND (period_month IS NOT NULL OR period_quarter IS NOT NULL)
              ORDER BY COALESCE(period_month, period_quarter * 3) DESC, id DESC",
            [...$ids, $year],
        ) as $row) {
            $result[$row['supplier_id']] ??= $row['period_month'] !== null ? 'monthly' : 'quarterly';
        }
        return $result;
    }

    private static function union(array $scopes, array $codes): array
    {
        $ids = [];
        foreach ($codes as $code) {
            $ids = [...$ids, ...($scopes[$code] ?? [])];
        }
        return array_values(array_unique($ids));
    }

    private function grouped(array $rows, string $dateColumn): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[$row['supplier_id']][$row[$dateColumn]] = $row;
        }
        return $result;
    }

    private function rows(string $sql, array $params): array
    {
        $statement = $this->db->pdo()->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function slots(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
