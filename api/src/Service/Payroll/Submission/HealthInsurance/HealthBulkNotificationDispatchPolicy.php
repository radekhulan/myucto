<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\HealthInsurance;

use MyInvoice\Service\Payroll\Submission\PayrollSubmissionCalendar;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use Psr\Clock\ClockInterface;

final readonly class HealthBulkNotificationDispatchPolicy
{
    public function __construct(private ClockInterface $clock) {}

    public function assertCurrent(string $insurerCode, string $mime, ?string $xsdVersion): void
    {
        $today = PayrollSubmissionCalendar::today($this->clock->now());
        if (HealthInsuranceSchemaCatalog::bulkNotificationType($insurerCode, $today) !== HealthInsuranceSchemaCatalog::HOZ_VZP_4
            || ($mime === 'application/xml' && $xsdVersion === HealthInsuranceSchemaCatalog::VZP_HOZ_XSD_VERSION)
        ) {
            return;
        }

        throw new SubmissionChannelException(
            'health_submission_reprepare_required',
            'Pro tuto pojišťovnu se nyní používá XML HOZ podle schématu 4.0. Vyberte události a sestavte nové oznámení. Původní příprava zůstane v historii.',
            409,
        );
    }
}
