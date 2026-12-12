<?php

declare(strict_types=1);

namespace MyInvoice\Service\Portfolio;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;
use PDO;

final class PortfolioAgendaEvidence
{
    public function __construct(private readonly Connection $db) {}

    /** @param array<string,list<int>> $scopes Firmy s agendou a právem na její zdroj. */
    public function load(array $scopes, int $year): array
    {
        $from = sprintf('%04d-01-01', $year);
        $next = sprintf('%04d-01-01', $year + 1);
        return [
            'filings' => $this->filings($scopes, $year),
            'accounting' => $this->accounting($scopes['accounting'] ?? [], $from, $next),
            'closing' => $this->closing($scopes['closing'] ?? [], $year, $from, $next),
            'payroll' => $this->payroll($scopes['payroll'] ?? [], $from, $next),
            'jmhz' => $this->jmhz($scopes['jmhz'] ?? [], $from, $next),
            'tax_advances' => $this->advances($scopes['tax_advances'] ?? [], $from, $next),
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

    private function filings(array $scopes, int $year): array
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
            "SELECT id, supplier_id, form_code, period_month, period_quarter, status,
                    COALESCE(submitted_at, generated_at) AS filed_at
               FROM tax_submissions
              WHERE supplier_id IN ($boundIds) AND form_code IN ($boundForms) AND period_year = ?
                AND status IN ('submitted','accepted') AND validation_status <> 'failed'
              ORDER BY filed_at DESC, id DESC",
            [...$ids, ...array_keys($forms), $year],
        );
        $result = [];
        foreach ($rows as $row) {
            [$code, $allowed] = $forms[$row['form_code']];
            $supplierId = (int) $row['supplier_id'];
            if (!isset($allowed[$supplierId])) {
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
            "SELECT supplier_id, due_date, COUNT(*) AS total, SUM(status = 'paid') AS completed
               FROM tax_advance_schedules
              WHERE supplier_id IN ($bound) AND advance_kind = 'tax' AND due_date >= ? AND due_date < ?
              GROUP BY supplier_id, due_date ORDER BY due_date",
            [...$ids, $from, $next],
        );
        return $this->grouped($rows, 'due_date');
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
