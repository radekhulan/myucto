<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Absence\PayrollWageProrationService;
use PDO;

/**
 * Kontrola běhu: schválená základní mzda neodpovídá krácení za neodpracovanou dobu.
 *
 * Základ se krátí ve chvíli, kdy vstup vzniká. Dovolená, nemoc nebo jiná
 * nepřítomnost schválená až potom přidá náhradu, ale hotový vstup nezmění:
 * zaměstnanec by dostal celou mzdu i náhradu za tytéž hodiny. Opačně zrušená
 * nepřítomnost nechá mzdu zkrácenou, přestože se odpracovala.
 *
 * Porovnává se vstup s krácením podle dnešní evidence, tedy s týmž výpočtem,
 * který částku navrhuje ({@see PayrollWageProrationService}). Ručně zadaná
 * částka nad sjednanou mzdou je rozhodnutí účetní a nekontroluje se. Nižší
 * ručně zadaná částka se hlásí jen tam, kde byla v měsíci zrušená nepřítomnost;
 * jinak se nedá odlišit od záměru. Mzda převzatá importem se nekontroluje,
 * počítal ji jiný program.
 */
final class PayrollRunBaseWageProration
{
    public const CODE = 'base_wage_not_matching_absences';

    /** Rozdíl do jedné koruny je zaokrouhlení, ne nezkrácená mzda. */
    private const TOLERANCE_MINOR = 100;

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollWageProrationService $proration,
    ) {}

    /**
     * @param list<array<string,mixed>> $employments řádky {@see PayrollRunSnapshotBuilder::employmentRows()}
     * @return list<PayrollRunValidation>
     */
    public function validations(
        int $supplierId,
        array $employments,
        string $periodStart,
        string $periodEnd,
    ): array {
        $monthly = [];
        foreach ($employments as $employment) {
            if ((int) ($employment['monthly_gross_minor'] ?? 0) > 0) {
                $monthly[(int) $employment['employment_id']] = $employment;
            }
        }
        if ($monthly === []) {
            return [];
        }
        $inputs = $this->baseInputs($supplierId, array_keys($monthly), $periodStart);
        if ($inputs === []) {
            return [];
        }
        $facts = $this->monthFacts($supplierId, array_keys($inputs), $periodStart, $periodEnd);
        $validations = [];
        foreach ($inputs as $employmentId => $rows) {
            $employment = $monthly[$employmentId];
            $from = max((string) ($employment['actual_start_date'] ?? $employment['start_date'] ?? $periodStart), $periodStart);
            $to = min((string) ($employment['end_date'] ?? $periodEnd), $periodEnd);
            $window = $from === $periodStart && $to === $periodEnd ? null : ['from' => $from, 'to' => $to];
            $fact = $facts[$employmentId] ?? ['approved' => 0, 'cancelled' => 0, 'import_summary' => 0];
            if ($from > $to || ($window === null && array_sum($fact) === 0)) {
                continue;
            }
            $finding = $this->finding($supplierId, $employment, $rows, $fact, $window, $periodStart);
            if ($finding !== null) {
                $validations[] = $finding;
            }
        }

        return $validations;
    }

    /**
     * @param array<string,mixed> $employment
     * @param list<array{source_kind:string,external_id:string,amount_minor:int,source_snapshot_json:?string}> $rows
     * @param array{approved:int,cancelled:int,import_summary:int} $fact
     * @param array{from:string,to:string}|null $window
     */
    private function finding(
        int $supplierId,
        array $employment,
        array $rows,
        array $fact,
        ?array $window,
        string $periodStart,
    ): ?PayrollRunValidation {
        $employmentId = (int) $employment['employment_id'];
        $agreed = (int) $employment['monthly_gross_minor'];
        $recurring = false;
        if (count($rows) !== 1) {
            return null;
        }
        $row = $rows[0];
        $amount = $row['amount_minor'];
        $full = $agreed;
        if ($row['source_kind'] === 'recurring') {
            $recurring = true;
            $trace = json_decode((string) $row['source_snapshot_json'], true)['trace']['wage_proration'] ?? null;
            $full = is_array($trace) && is_int($trace['monthly_gross_minor'] ?? null)
                ? $trace['monthly_gross_minor']
                : $amount;
        } elseif ($row['source_kind'] !== 'manual' || !str_starts_with($row['external_id'], 'quick-monthly:')) {
            return null;
        }
        if ($amount <= 0 || $amount > $full) {
            return null;
        }
        $period = substr($periodStart, 0, 7);
        $result = $fact['import_summary'] > 0
            ? $this->proration->forImportSummary($supplierId, $employmentId, $period, $full, $window)
            : $this->proration->forMonth($supplierId, $employmentId, $period, $full, $window);
        if ($result['supported'] !== true) {
            return null;
        }
        $expected = $result['amount_minor'] ?? $full;
        $overpaid = $amount - $expected > self::TOLERANCE_MINOR;
        $underpaid = $expected - $amount > self::TOLERANCE_MINOR
            && ($recurring || $fact['cancelled'] > 0);
        if (!$overpaid && !$underpaid) {
            return null;
        }
        $hours = self::hours($result['replaced_minutes']);
        $reason = $overpaid
            ? sprintf(
                'základní mzda %s Kč není zkrácená o %s h nepřítomnosti nebo doby mimo trvání vztahu, '
                . 'podle evidence vychází %s Kč. Náhrada mzdy se přičítá zvlášť, tytéž hodiny by se zaplatily dvakrát.',
                self::money($amount),
                $hours,
                self::money($expected),
            )
            : sprintf(
                'základní mzda %s Kč je zkrácená víc, než odpovídá evidenci nepřítomností, podle ní vychází %s Kč. '
                . 'Nejspíš se nepřítomnost po zadání mzdy zrušila nebo zkrátila.',
                self::money($amount),
                self::money($expected),
            );
        $remedy = $recurring
            ? ' V Mzdových vstupech zrušte vstup pravidelné složky, vytvořte ho znovu a obnovte podklady běhu.'
            : ' Opravte částku v Rychlém měsíčním vstupu, u spočítaného běhu tlačítkem „Opravit vstupy“ u zaměstnance. Je-li záměr, schvalte výjimku.';

        return new PayrollRunValidation(
            'warning',
            self::CODE,
            'employment',
            $employmentId,
            (string) ($employment['full_name'] ?? '') . ': ' . $reason . $remedy,
            $recurring
                ? '/payroll/components?tab=inputs&period=' . $period . '&employment=' . $employmentId
                : '/payroll/quick-inputs?period=' . $period . '&employment=' . $employmentId,
            true,
        );
    }

    /**
     * @param list<int> $employmentIds
     * @return array<int,list<array{source_kind:string,external_id:string,amount_minor:int,source_snapshot_json:?string}>>
     */
    private function baseInputs(int $supplierId, array $employmentIds, string $periodStart): array
    {
        $grouped = [];
        foreach (array_chunk($employmentIds, 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT input.employment_id, input.source_kind, input.external_id,
                        input.amount_minor, input.source_snapshot_json
                   FROM payroll_inputs input
                   JOIN payroll_component_definitions component
                     ON component.supplier_id = input.supplier_id
                    AND component.id = input.component_id
                  WHERE input.supplier_id = ?
                    AND input.employment_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
                    AND input.period_start = ?
                    AND input.status IN ("approved", "locked")
                    AND component.component_kind = "base_wage"
                  ORDER BY input.id'
            );
            $stmt->execute([$supplierId, ...$chunk, $periodStart]);
            while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
                $grouped[(int) $row['employment_id']][] = [
                    'source_kind' => (string) $row['source_kind'],
                    'external_id' => (string) $row['external_id'],
                    'amount_minor' => (int) $row['amount_minor'],
                    'source_snapshot_json' => $row['source_snapshot_json'] === null
                        ? null
                        : (string) $row['source_snapshot_json'],
                ];
            }
        }

        return $grouped;
    }

    /**
     * @param list<int> $employmentIds
     * @return array<int,array{approved:int,cancelled:int,import_summary:int}>
     */
    private function monthFacts(int $supplierId, array $employmentIds, string $periodStart, string $periodEnd): array
    {
        $facts = [];
        foreach (array_chunk($employmentIds, 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT employment.id,
                        EXISTS (SELECT 1 FROM payroll_absences absence
                                 WHERE absence.supplier_id = employment.supplier_id
                                   AND absence.employment_id = employment.id
                                   AND absence.status = "approved"
                                   AND absence.date_from <= ? AND absence.date_to >= ?) AS approved,
                        EXISTS (SELECT 1 FROM payroll_absences absence
                                 WHERE absence.supplier_id = employment.supplier_id
                                   AND absence.employment_id = employment.id
                                   AND absence.status = "cancelled"
                                   AND absence.date_from <= ? AND absence.date_to >= ?) AS cancelled,
                        EXISTS (SELECT 1 FROM payroll_time_months time_month
                                 WHERE time_month.supplier_id = employment.supplier_id
                                   AND time_month.employment_id = employment.id
                                   AND time_month.period_start = ?
                                   AND time_month.work_source = "import_summary") AS import_summary
                   FROM payroll_employments employment
                  WHERE employment.supplier_id = ?
                    AND employment.id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')'
            );
            $stmt->execute([$periodEnd, $periodStart, $periodEnd, $periodStart, $periodStart, $supplierId, ...$chunk]);
            while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
                $facts[(int) $row['id']] = [
                    'approved' => (int) $row['approved'],
                    'cancelled' => (int) $row['cancelled'],
                    'import_summary' => (int) $row['import_summary'],
                ];
            }
        }

        return $facts;
    }

    private static function money(int $minor): string
    {
        return number_format($minor / 100, $minor % 100 === 0 ? 0 : 2, ',', ' ');
    }

    private static function hours(int $minutes): string
    {
        return rtrim(rtrim(number_format($minutes / 60, 2, ',', ' '), '0'), ',');
    }
}
