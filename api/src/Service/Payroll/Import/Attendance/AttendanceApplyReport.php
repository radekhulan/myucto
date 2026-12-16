<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Import\Attendance;

final class AttendanceApplyReport
{
    /**
     * @param array<string,mixed> $result
     * @param array<string,mixed> $computed
     * @param array<string,mixed>|null $previous
     * @return array<string,mixed>
     */
    public static function build(array $result, array $computed, ?array $previous): array
    {
        $counts = $previous['counts'] ?? [
            'written' => (int) $result['batch']['person_count'],
            'skipped' => count($result['skipped_persons']),
            'inputs_written' => $result['inputs']['created'] + $result['inputs']['updated'],
            'approved' => 0,
            'errors' => 0,
        ];
        $groups = $previous['groups'] ?? [];
        if (!$result['replayed'] || $previous === null) {
            unset($groups['skipped'], $groups['inputs'], $groups['warnings']);
            $counts['inputs_written'] = $result['inputs']['created'] + $result['inputs']['updated'];
            $sources = [];
            foreach ($computed['persons'] as $person) {
                $sources[$person['key']] = implode(', ', array_map(
                    static fn (array $source): string => $source['sheet_id'] . ':' . $source['row'],
                    $person['sources'],
                ));
            }
            foreach ($result['skipped_persons'] as $person) {
                $groups['skipped'][] = self::entry('skipped', $person['reason'], $person['display_name'], $sources[$person['key']] ?? null);
            }
            foreach ($computed['files'] as $file) {
                if (isset($file['error'])) {
                    $groups['inputs'][] = self::entry('error', $file['error'], null, $file['name']);
                }
            }
            foreach ($result['inputs']['errors'] as $error) {
                $groups['inputs'][] = self::entry('error', $error['error_message'], null, $error['source'] ?? (string) $error['row_number']);
            }
            foreach ($computed['persons'] as $person) {
                foreach ($person['warnings'] as $warning) {
                    $groups['warnings'][] = self::entry('warning', $warning, $person['display_name'], $sources[$person['key']] ?? null);
                }
            }
            foreach ($computed['warnings'] as $warning) {
                $groups['warnings'][] = self::entry('warning', $warning);
            }
        }
        foreach ([
            'time_summary' => 'exceptions', 'time_approval' => 'exceptions',
            'hourly_agreement_hours' => 'exceptions', 'absence_compensation' => 'skipped',
            'deductions' => 'conflicts', 'registration' => 'notes', 'probable_earnings' => 'conflicts',
        ] as $key => $field) {
            if (!is_array($result[$key] ?? null)) {
                continue;
            }
            $groups[$key] = [];
            foreach ($result[$key][$field] ?? [] as $issue) {
                $groups[$key][] = self::entry(
                    'error',
                    (string) ($issue['message'] ?? $issue['reason'] ?? ''),
                    $issue['name'] ?? $issue['display_name'] ?? null,
                    null,
                    isset($issue['employment_id']) ? (int) $issue['employment_id'] : null,
                    $issue['meaning'] ?? null,
                    $issue['code'] ?? null,
                );
            }
        }
        if (is_array($result['source_absence_approval'] ?? null)) {
            $groups['source_absence_approval'] = $result['source_absence_approval']['entries'];
        }
        $approvedMonths = ($result['time_approval']['approved'] ?? 0) + ($result['hourly_agreement_hours']['approved'] ?? 0);
        $approvedAbsences = $result['source_absence_approval']['approved'] ?? 0;
        $counts['approved_months'] = max($counts['approved_months'] ?? 0, $approvedMonths);
        $counts['approved_absences'] = max($counts['approved_absences'] ?? 0, $approvedAbsences);
        $counts['approved'] = $counts['approved_months'] + $counts['approved_absences'];
        $entries = array_merge([], ...array_values($groups));
        $counts['errors'] = count(array_filter($entries, static fn (array $entry): bool => $entry['status'] === 'error'));

        return ['counts' => $counts, 'entries' => $entries, 'groups' => $groups];
    }

    /** @return array<string,mixed> */
    private static function entry(
        string $status,
        string $message,
        ?string $person = null,
        ?string $source = null,
        ?int $employmentId = null,
        ?string $meaning = null,
        ?string $code = null,
    ): array {
        return [
            'status' => $status, 'message' => $message, 'person' => $person, 'source' => $source,
            'employment_id' => $employmentId, 'meaning' => $meaning, 'code' => $code,
            'date' => null, 'absence_id' => null,
        ];
    }
}
