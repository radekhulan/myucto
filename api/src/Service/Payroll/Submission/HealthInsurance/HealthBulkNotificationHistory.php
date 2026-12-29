<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\HealthInsurance;

use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionService;

final readonly class HealthBulkNotificationHistory
{
    public function __construct(
        private PayrollSubmissionRepository $repository,
        private PayrollSubmissionService $submissions,
    ) {}

    public function read(
        int $supplierId,
        string $environment,
        string $subjectReference,
        bool $strict = true,
    ): array {
        $result = [];
        foreach ($this->repository->healthBulkNotificationHistory($supplierId, $environment, $subjectReference) as $row) {
            $artifactId = $row['xml_artifact_id'];
            try {
                $lines = $this->linesAt($supplierId, $artifactId);
            } catch (HealthNotificationException | \DomainException | \UnexpectedValueException $e) {
                if ($strict && ($row['status'] !== 'ready' || $row['dispatch_active'])) {
                    throw $e;
                }
                continue;
            }
            $result[] = $row + ['lines' => $lines];
        }
        return $result;
    }

    public function linesAt(int $supplierId, ?int $artifactId): array
    {
        return HealthBulkNotificationCorrectionGuard::linesFromXml(
            $artifactId === null ? '' : $this->submissions->artifactBytes($supplierId, $artifactId),
        );
    }

    public static function lineKey(array $line): string
    {
        return $line['code'] . '|' . $line['date'] . '|' . $line['number'];
    }

    /** @return list<array{code:string,date:string,number:string,first:string,last:string}> */
    public static function deliveredLines(array $documents): array
    {
        $lines = [];
        foreach ($documents as $document) {
            if ($document['status'] === 'ready') {
                continue;
            }
            foreach ($document['lines'] as $line) {
                if ($line['code'] === 'X') {
                    $lines = array_filter(
                        $lines,
                        static fn (array $old): bool => $old['number'] !== $line['number'],
                    );
                    continue;
                }
                $lines[self::lineKey($line)] = $line;
            }
        }
        return array_values($lines);
    }
}
