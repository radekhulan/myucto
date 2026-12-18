<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Time;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\Payroll\PayrollAbsenceConflictException;
use MyInvoice\Repository\Payroll\PayrollAbsenceOverlapException;
use MyInvoice\Repository\Payroll\PayrollAbsenceRepository;
use MyInvoice\Repository\Payroll\PayrollLeaveRepository;
use MyInvoice\Repository\Payroll\PayrollTimeConflictException;
use MyInvoice\Repository\Payroll\PayrollTimeLockedException;
use MyInvoice\Repository\Payroll\PayrollTimeRepository;
use MyInvoice\Service\Payroll\Absence\PayrollAbsenceDecisionService;
use MyInvoice\Service\Payroll\PayrollAbsenceValidator;
use MyInvoice\Service\Payroll\PayrollHistoricalPeriodService;
use MyInvoice\Service\Payroll\PayrollYearCloseGuard;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use PDO;

final class PayrollDailyPlanImport
{
    private const TYPES = [
        'směna' => 'shift',
        'dovolená' => 'vacation',
        'lékař' => 'employee_obstacle',
        'nemoc' => 'dpn',
        'očr' => 'ocr',
        'neplacené volno' => 'unpaid_leave',
        'svátek' => 'holiday',
    ];
    private const TZ = 'Europe/Prague';

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollDailyPlanWorkbook $workbook,
        private readonly PayrollTimeService $time,
        private readonly PayrollTimeRepository $timeRepo,
        private readonly PayrollAbsenceRepository $absences,
        private readonly PayrollAbsenceValidator $validator,
        private readonly PayrollAbsenceDecisionService $decisions,
        private readonly PayrollLeaveRepository $leave,
        private readonly PayrollHistoricalPeriodService $historical,
        private readonly PayrollYearCloseGuard $yearClose,
        private readonly CzechHolidayCalendar $holidays,
    ) {}

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function run(int $supplierId, array $input, ?int $userId, bool $apply): array
    {
        $period = $input['period'] ?? null;
        $name = $input['original_name'] ?? null;
        $encoded = $input['content'] ?? null;
        $token = $input['preview_token'] ?? null;
        if (!is_string($period) || !is_string($name) || !is_string($encoded)
            || ($input['format'] ?? null) !== 'xlsx' || strlen($encoded) > 6_666_668
        ) {
            throw new \InvalidArgumentException('Zadejte období a soubor XLSX nejvýše 5 MB.');
        }
        $bytes = base64_decode($encoded, true);
        $name = mb_substr(trim(basename(str_replace('\\', '/', $name))), 0, 191);
        if ($bytes === false || $name === '') {
            throw new \InvalidArgumentException('Soubor XLSX je nečitelný nebo nemá platný název.');
        }
        if ($apply && (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1)) {
            throw new \InvalidArgumentException('Před použitím importu vytvořte náhled.');
        }
        [$periodStart, $periodEnd] = $this->time->periodBounds($period);
        $options = $this->options($input);
        $fileHash = hash('sha256', $bytes);
        $rows = $this->workbook->read($bytes);
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT payroll_daily_plan');
        }
        try {
            $start = $this->historical->startPeriodForUpdate($supplierId);
            if (PayrollHistoricalPeriodService::precedesStart($start, $period)) {
                throw new \InvalidArgumentException('Zvolené období předchází zahájení vedení mezd v MyÚčtu.');
            }
            $this->yearClose->assertOpenForDateRange($supplierId, $periodStart, $periodStart);

            $hash = hash('sha256', CanonicalJson::encode(['daily-plan', $fileHash, $options, $token]), true);
            $previous = $apply ? $this->timeRepo->importByHash($supplierId, $periodStart, $hash) : null;
            if ($previous !== null) {
                $result = ['replayed' => true] + $previous;
            } else {
                $result = $this->process($supplierId, $periodStart, $periodEnd, $rows, $options, $userId);
                $previewToken = hash('sha256', CanonicalJson::encode([
                    $supplierId, $period, $fileHash, $options, $result,
                ]));
                if ($apply && !hash_equals($previewToken, $token)) {
                    throw new \InvalidArgumentException('Podklady nebo volby importu se změnily. Načtěte nový náhled.');
                }
                if ($apply && $result['accepted_rows'] === 0 && $result['duplicate_rows'] === 0) {
                    throw new \InvalidArgumentException('Náhled neobsahuje žádné přijatelné řádky.');
                }
                if ($apply) {
                    $errors = [];
                    foreach ($result['errors'] as $error) {
                        $errors[] = $error + ['row_hash' => hash('sha256', CanonicalJson::encode($error), true)];
                    }
                    $saved = $this->timeRepo->recordImport(
                        $supplierId, $periodStart, 'xlsx', $name, $hash,
                        $result['rejected_rows'] === 0 ? 'imported' : 'partial',
                        $result['total_rows'], $result['accepted_rows'], $result['rejected_rows'],
                        $result['duplicate_rows'], $errors, $userId,
                    );
                    $result = $result + ['id' => (int) $saved['id'], 'format' => 'xlsx', 'status' => $saved['status']];
                } else {
                    $result += ['supported' => true, 'preview_token' => $previewToken, 'period' => $period,
                        'format' => 'xlsx', 'status' => 'preview', 'original_name' => $name];
                }
            }

            if (!$apply && !$own) {
                $pdo->exec('ROLLBACK TO SAVEPOINT payroll_daily_plan');
            }
            if (!$own) {
                $pdo->exec('RELEASE SAVEPOINT payroll_daily_plan');
            } elseif ($apply) {
                $pdo->commit();
            } else {
                $pdo->rollBack();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            } elseif (!$own && $pdo->inTransaction() && !TransactionFailure::aborted($e)) {
                $pdo->exec('ROLLBACK TO SAVEPOINT payroll_daily_plan');
                $pdo->exec('RELEASE SAVEPOINT payroll_daily_plan');
            }
            throw $e;
        }
    }

    /** @param array<string,mixed> $input @return array<string,bool> */
    private function options(array $input): array
    {
        $options = [];
        foreach (['publish_shifts', 'approve_absences', 'insurance_eligibility_confirmed', 'conflicting_benefit_excluded'] as $name) {
            $value = $input[$name] ?? false;
            if (!is_bool($value)) {
                throw new \InvalidArgumentException('Volby importu musí být ano, nebo ne.');
            }
            $options[$name] = $value;
        }
        return $options;
    }

    /**
     * @param list<array<string,string|int>> $rows
     * @param array<string,bool> $options
     * @return array<string,mixed>
     */
    private function process(int $supplierId, string $periodStart, string $periodEnd, array $rows, array $options, ?int $userId): array
    {
        $codes = array_values(array_unique(array_filter(array_column($rows, 'code'), static fn (string $code): bool =>
            preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,63}$/D', $code) === 1)));
        $employments = $this->employments($supplierId, $codes);
        $known = $this->previousRows($supplierId, $periodStart, $periodEnd, $employments);
        $holidays = $this->holidays->forYear((int) substr($periodStart, 0, 4));
        $items = $errors = $preview = [];
        $duplicates = 0;
        foreach ($rows as $raw) {
            try {
                $row = $this->row($raw, $periodStart, $periodEnd, $employments, $holidays);
                $key = self::key($row);
                $fromImport = $known[$key] ?? null;
                if ($fromImport !== null) {
                    if ($fromImport !== $row['hash']) {
                        throw new \InvalidArgumentException('Pro vztah, datum a typ už existuje odlišný řádek importu.');
                    }
                    ++$duplicates;
                    $preview[] = self::previewRow($row, 'duplicate');
                    continue;
                }
                $items[$key][] = $row;
            } catch (\InvalidArgumentException $e) {
                $errors[] = self::error((int) $raw['row_number'], $e);
            }
        }

        $ready = $linkedDuplicates = [];
        foreach ($items as $sameKey) {
            $first = $sameKey[0];
            if (count(array_unique(array_column($sameKey, 'hash'))) > 1) {
                foreach ($sameKey as $row) {
                    $errors[] = self::error($row['row_number'], new \InvalidArgumentException('Soubor obsahuje rozdílné řádky pro stejný vztah, datum a typ.'));
                }
                continue;
            }
            $ready[] = $first;
            $linkedDuplicates[$first['row_number']] = array_slice($sameKey, 1);
        }

        usort($ready, static fn (array $a, array $b): int => [
            $a['type'] === 'shift' ? 0 : 1, $a['employment_id'], $a['type'], $a['date'],
        ] <=> [
            $b['type'] === 'shift' ? 0 : 1, $b['employment_id'], $b['type'], $b['date'],
        ]);
        $groups = $this->groups($ready);
        usort($groups, static fn (array $a, array $b): int => [
            $a[0]['type'] === 'shift' ? 0 : 1, $a[0]['date'], $a[0]['employment_id'], $a[0]['type'],
        ] <=> [
            $b[0]['type'] === 'shift' ? 0 : 1, $b[0]['date'], $b[0]['employment_id'], $b[0]['type'],
        ]);

        $pdo = $this->db->pdo();
        $insert = $pdo->prepare(
            'INSERT INTO payroll_daily_plan_import_rows
                (supplier_id, employment_id, work_on, row_kind, payload_hash, record_id, note)
             VALUES (?, ?, ?, ?, UNHEX(?), ?, ?)'
        );
        $accepted = 0;
        foreach ($groups as $group) {
            $pdo->exec('SAVEPOINT payroll_daily_plan_row');
            try {
                [$recordId, $state] = $this->saveGroup($supplierId, $group, $options, $userId);
                foreach ($group as $row) {
                    $insert->execute([$supplierId, $row['employment_id'], $row['date'], $row['type'], $row['hash'], $recordId, $row['note'] ?: null]);
                    $preview[] = self::previewRow($row, $state);
                    foreach ($linkedDuplicates[$row['row_number']] as $repeat) {
                        ++$duplicates;
                        $preview[] = self::previewRow($repeat, 'duplicate');
                    }
                    ++$accepted;
                }
            } catch (\InvalidArgumentException|\DomainException|PayrollAbsenceConflictException|PayrollAbsenceOverlapException
                |PayrollTimeLockedException|PayrollTimeConflictException $e) {
                $pdo->exec('ROLLBACK TO SAVEPOINT payroll_daily_plan_row');
                foreach ($group as $row) {
                    $errors[] = self::error($row['row_number'], $e);
                    foreach ($linkedDuplicates[$row['row_number']] as $repeat) {
                        $errors[] = self::error($repeat['row_number'], $e);
                    }
                }
            }
            $pdo->exec('RELEASE SAVEPOINT payroll_daily_plan_row');
        }
        usort($preview, static fn (array $a, array $b): int => $a['row_number'] <=> $b['row_number']);
        usort($errors, static fn (array $a, array $b): int => $a['row_number'] <=> $b['row_number']);

        return [
            'total_rows' => count($rows),
            'accepted_rows' => $accepted,
            'rejected_rows' => count($errors),
            'duplicate_rows' => $duplicates,
            'rows' => $preview,
            'errors' => $errors,
        ];
    }

    /** @param list<string> $codes @return array<string,list<array<string,mixed>>> */
    private function employments(int $supplierId, array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($codes), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, code, COALESCE(actual_start_date, start_date) AS started, end_date
               FROM payroll_employments
              WHERE supplier_id = ? AND code IN ($in) AND status NOT IN ('no_show', 'archived')
              ORDER BY id FOR UPDATE"
        );
        $stmt->execute([$supplierId, ...$codes]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[strtolower($row['code'])][] = $row;
        }
        return $result;
    }

    /** @param array<string,list<array<string,mixed>>> $employments @return array<string,string> */
    private function previousRows(int $supplierId, string $from, string $to, array $employments): array
    {
        if ($employments === []) {
            return [];
        }
        $ids = array_column(array_merge(...array_values($employments)), 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT employment_id, work_on AS date, row_kind AS type, LOWER(HEX(payload_hash)) AS hash
               FROM payroll_daily_plan_import_rows
              WHERE supplier_id = ? AND employment_id IN ($in) AND work_on >= ? AND work_on < ?
              FOR UPDATE"
        );
        $stmt->execute([$supplierId, ...$ids, $from, $to]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[self::key($row)] = $row['hash'];
        }
        return $result;
    }

    /** @param array<string,mixed> $raw @param array<string,list<array<string,mixed>>> $employments
     *  @param array<string,mixed> $holidays @return array<string,mixed>
     */
    private function row(array $raw, string $from, string $to, array $employments, array $holidays): array
    {
        if (in_array("\0", $raw, true)) {
            throw new \InvalidArgumentException('V buňce je vzorec nebo chyba Excelu. Vložte přímo hodnotu.');
        }
        $date = $raw['date'];
        if (preg_match('/^(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})$/D', $date, $parts) === 1) {
            $date = sprintf('%04d-%02d-%02d', $parts[3], $parts[2], $parts[1]);
        }
        if (!IsoDate::isValid($date) || $date < $from || $date >= $to) {
            throw new \InvalidArgumentException('Datum musí být platné a patřit do zvoleného kalendářního měsíce.');
        }
        $candidates = array_values(array_filter($employments[strtolower($raw['code'])] ?? [], static fn (array $candidate): bool =>
            ($candidate['started'] === null || $candidate['started'] <= $date)
            && ($candidate['end_date'] === null || $candidate['end_date'] >= $date)));
        if (count($candidates) !== 1) {
            throw new \InvalidArgumentException($candidates === []
                ? 'Osobní číslo neodpovídá pracovnímu vztahu v zadaném dni.'
                : 'Osobní číslo odpovídá více vztahům v zadaném dni.');
        }
        $employment = $candidates[0];
        $type = self::TYPES[mb_strtolower($raw['type'])] ?? null;
        if ($type === null) {
            throw new \InvalidArgumentException('Typ řádku není povolený. Použijte některý z typů v šabloně.');
        }
        if (mb_strlen($raw['note']) > 1000) {
            throw new \InvalidArgumentException('Poznámka může obsahovat nejvýše 1000 znaků.');
        }
        $break = $raw['break_minutes'] === '' ? 0 : filter_var($raw['break_minutes'], FILTER_VALIDATE_INT);
        if ($break === false || $break < 0 || $break > 1440) {
            throw new \InvalidArgumentException('Přestávka musí být nezáporný celý počet minut.');
        }
        $timeGiven = $raw['start'] !== '' || $raw['end'] !== '';
        if (($type === 'holiday' && ($timeGiven || !isset($holidays[$date])))
            || (in_array($type, ['dpn', 'ocr'], true) && $timeGiven)
            || (!$timeGiven && ($type === 'shift' || $break > 0))
        ) {
            throw new \InvalidArgumentException('Směna vyžaduje časy. Nemoc, OČR a zákonný svátek se zadávají po celých dnech.');
        }
        $start = $end = null;
        $net = null;
        $endDate = $date;
        if ($timeGiven) {
            $start = $this->wallTime($date, $raw['start']);
            $end = $this->wallTime($date, $raw['end']);
            if ($type === 'shift' && $end < $start) {
                $endDate = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
                $end = $this->wallTime($endDate, $raw['end']);
            }
            $interval = PayrollTimeInterval::fromIso($start, $end, self::TZ);
            $net = $interval->durationMinutes - $break;
            if ($net <= 0) {
                throw new \InvalidArgumentException('Přestávka musí být kratší než zadaný interval.');
            }
        }
        $data = [
            'date' => $date,
            'end_date' => $endDate,
            'type' => $type,
            'starts_at' => $start,
            'ends_at' => $end,
            'break_minutes' => $break,
            'net_minutes' => $net,
            'note' => $raw['note'],
        ];
        return $data + [
            'employment_id' => (int) $employment['id'],
            'code' => $employment['code'],
            'row_number' => (int) $raw['row_number'],
            'hash' => hash('sha256', CanonicalJson::encode($data)),
        ];
    }

    private function wallTime(string $date, string $value): string
    {
        if (preg_match('/^(\d{1,2}):([0-5]\d)(?::00)?$/D', $value, $parts) !== 1 || (int) $parts[1] > 23) {
            throw new \InvalidArgumentException('Začátek i konec musí být ve tvaru HH:MM.');
        }
        $text = sprintf('%s %02d:%s', $date, $parts[1], $parts[2]);
        $instant = new \DateTimeImmutable($text, new \DateTimeZone(self::TZ));
        if ($instant->format('Y-m-d H:i') !== $text) {
            throw new \InvalidArgumentException('Zadaný čas v časovém pásmu neexistuje.');
        }
        $utc = $instant->getTimestamp();
        foreach ([$utc - 3600, $utc + 3600] as $other) {
            if ($instant->setTimestamp($other)->format('Y-m-d H:i') === $text) {
                throw new \InvalidArgumentException('Zadaný čas se při změně času opakuje. Takovou směnu zadejte ručně.');
            }
        }
        return $instant->format(DATE_ATOM);
    }

    /** @param list<array<string,mixed>> $rows @return list<list<array<string,mixed>>> */
    private function groups(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $last = array_key_last($groups);
            $previous = $last === null ? null : $groups[$last][array_key_last($groups[$last])];
            if ($previous !== null && in_array($row['type'], ['dpn', 'ocr'], true)
                && $previous['type'] === $row['type'] && $previous['employment_id'] === $row['employment_id']
                && (new \DateTimeImmutable($previous['date']))->modify('+1 day')->format('Y-m-d') === $row['date']
            ) {
                $groups[$last][] = $row;
            } else {
                $groups[] = [$row];
            }
        }
        return $groups;
    }

    /**
     * @param non-empty-list<array<string,mixed>> $group
     * @param array<string,bool> $options
     * @return array{?int,string}
     */
    private function saveGroup(int $supplierId, array $group, array $options, ?int $userId): array
    {
        $row = $group[0];
        $employmentId = $row['employment_id'];
        $date = $row['date'];
        $lastDate = $group[array_key_last($group)]['end_date'];
        $month = substr($date, 0, 7) . '-01';
        $monthState = $this->openMonth($supplierId, $employmentId, $month);
        if (substr($lastDate, 0, 7) . '-01' !== $month) {
            $this->openMonth($supplierId, $employmentId, substr($lastDate, 0, 7) . '-01');
            $this->yearClose->assertOpenForDateRange($supplierId, $date, $lastDate);
        }
        if ($row['type'] === 'shift') {
            $this->assertNoShiftOverlap($supplierId, $employmentId, $row['starts_at'], $row['ends_at']);
            $result = $this->time->saveShift($supplierId, $row + [
                'timezone' => self::TZ, 'remote_work' => false, 'standby_minutes' => 0,
                'publish' => $options['publish_shifts'], 'calendar_id' => null, 'supersedes_id' => null,
                'row_version' => 0, 'month_row_version' => $monthState,
            ], $userId);
            return [(int) $result['shift']['id'], $options['publish_shifts'] ? 'published' : 'draft'];
        }
        if ($row['type'] === 'holiday') {
            $zone = new \DateTimeZone(self::TZ);
            $start = new \DateTimeImmutable($date, $zone);
            $this->assertNoShiftOverlap($supplierId, $employmentId, $start->format(DATE_ATOM), $start->modify('+1 day')->format(DATE_ATOM));
            return [null, 'holiday'];
        }
        if ($row['type'] === 'vacation' && $options['approve_absences']
            && !$this->leave->hasDeterminedEntitlement($supplierId, $employmentId, (int) substr($date, 0, 4))
        ) {
            throw new \InvalidArgumentException('Pro automatické schválení dovolené nejdřív určete nárok pracovního vztahu.');
        }

        $data = $this->validator->absence([
            'employment_id' => $employmentId,
            'absence_type' => $row['type'],
            'date_from' => $date,
            'date_to' => $lastDate,
            'timezone_name' => self::TZ,
            'obstacle_kind' => $row['type'] === 'employee_obstacle' ? 'medical_examination' : null,
            'partial_first_minutes' => $row['net_minutes'],
            'note' => $row['note'],
        ]);
        $absence = $this->absences->create($supplierId, $data, $userId);
        $id = (int) $absence['id'];
        if ($options['approve_absences']) {
            $this->decisions->decide($supplierId, $id, (int) $absence['row_version'], 'approved', $options, $userId, strict: true);
        }
        return [$id, $options['approve_absences'] ? 'approved' : 'requested'];
    }

    private function openMonth(int $supplierId, int $employmentId, string $month): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT status, row_version FROM payroll_time_months
              WHERE supplier_id = ? AND employment_id = ? AND period_start = ? FOR UPDATE'
        );
        $stmt->execute([$supplierId, $employmentId, $month]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false && $row['status'] !== 'open') {
            throw new PayrollTimeLockedException('Docházka vztahu je v tomto období už schválená.');
        }

        return (int) ($row['row_version'] ?? 0);
    }

    private function assertNoShiftOverlap(int $supplierId, int $employmentId, string $start, string $end): void
    {
        $utc = new \DateTimeZone('UTC');
        $from = new \DateTimeImmutable($start);
        $to = new \DateTimeImmutable($end);
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM payroll_shifts
              WHERE supplier_id = ? AND employment_id = ? AND status IN ('published', 'draft')
                AND starts_at_utc >= ? AND starts_at_utc < ? AND ends_at_utc > ?
              LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([
            $supplierId, $employmentId,
            $from->setTimezone($utc)->modify('-1 day')->format('Y-m-d H:i:s'),
            $to->setTimezone($utc)->format('Y-m-d H:i:s'),
            $from->setTimezone($utc)->format('Y-m-d H:i:s'),
        ]);
        if ($stmt->fetchColumn() !== false) {
            throw new \InvalidArgumentException('V intervalu už má pracovní vztah směnu.');
        }
    }

    /** @param array<string,mixed> $row */
    private static function key(array $row): string
    {
        return $row['employment_id'] . '|' . $row['date'] . '|' . $row['type'];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function previewRow(array $row, string $state): array
    {
        unset($row['hash'], $row['end_date']);
        return $row + ['status' => $state];
    }

    /** @return array{row_number:int,error_code:string,field_name:null,error_message:string} */
    private static function error(int $number, \Throwable $e): array
    {
        return [
            'row_number' => $number,
            'error_code' => 'daily_plan_row',
            'field_name' => null,
            'error_message' => mb_substr($e->getMessage(), 0, 500),
        ];
    }
}
