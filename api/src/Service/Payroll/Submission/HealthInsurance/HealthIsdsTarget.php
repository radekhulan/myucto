<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\HealthInsurance;

final readonly class HealthIsdsTarget
{
    public function __construct(
        public int $supplierId,
        public string $environment,
        public string $agendaCode,
        public string $period,
        public ?int $revisionId,
    ) {}

    public static function fromBody(mixed $body): self
    {
        $body = is_array($body) ? $body : [];
        $supplierId = $body['supplier_id'] ?? null;
        $environment = $body['environment'] ?? null;
        $agenda = $body['agenda_code'] ?? null;
        $period = $body['period'] ?? null;
        $revisionId = $body['revision_id'] ?? null;
        if (!is_int($supplierId) || $supplierId <= 0
            || !in_array($environment, ['production', 'test'], true)
            || !in_array($agenda, [HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW, HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION], true)
            || !is_string($period) || preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $period) !== 1
            || ($agenda === HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW
                ? !is_int($revisionId) || $revisionId <= 0
                : $revisionId !== null)
        ) {
            throw new \InvalidArgumentException('Doplňte firmu, prostředí, agendu, období a u PPZ revizi připraveného podání.');
        }

        return new self($supplierId, $environment, $agenda, $period, $revisionId);
    }

    /** @param array<string,mixed> $obligation */
    public function matches(int $supplierId, string $environment, array $obligation, string $insurerCode): bool
    {
        return $this->supplierId === $supplierId
            && $this->environment === $environment
            && $this->agendaCode === $obligation['agenda_code']
            && $this->period === substr((string) $obligation['period_start'], 0, 7)
            && ($this->revisionId === null || $obligation['source_event_reference']
                === "payroll_health_payment_overview:{$this->revisionId}:{$insurerCode}");
    }
}
