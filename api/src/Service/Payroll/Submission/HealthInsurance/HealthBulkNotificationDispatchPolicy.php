<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\HealthInsurance;

use MyInvoice\Service\Payroll\Submission\PayrollSubmissionCalendar;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use Psr\Clock\ClockInterface;

final readonly class HealthBulkNotificationDispatchPolicy
{
    public function __construct(
        private ClockInterface $clock,
        private HealthInsurerChannelCatalog $channels = new HealthInsurerChannelCatalog(),
    ) {}

    public function assertCurrent(string $insurerCode, string $mime, ?string $xsdVersion): void
    {
        $today = PayrollSubmissionCalendar::today($this->clock->now());
        $format = $this->channels->forInsurer($insurerCode)->isdsAttachmentFormatOn($today);
        $requiredMime = match ($format) {
            HealthInsurerIsdsAttachmentFormat::Xml => 'application/xml',
            HealthInsurerIsdsAttachmentFormat::TextPdf => 'application/pdf',
            HealthInsurerIsdsAttachmentFormat::None => null,
        };
        $vzp4 = HealthInsuranceSchemaCatalog::bulkNotificationType($insurerCode, $today)
            === HealthInsuranceSchemaCatalog::HOZ_VZP_4;
        if ($mime === $requiredMime
            && (!$vzp4 || $xsdVersion === HealthInsuranceSchemaCatalog::VZP_HOZ_XSD_VERSION)
        ) {
            return;
        }

        throw new SubmissionChannelException(
            'health_submission_reprepare_required',
            ($vzp4
                ? 'Pro tuto pojišťovnu se nyní používá XML HOZ podle schématu 4.0.'
                : 'Pojišťovna teď přijímá HOZ v jiném formátu přílohy, než v jakém je tato příprava.')
                . ' Na záložce Zdravotní pojišťovny vyberte události a sestavte nové hromadné oznámení (HOZ).'
                . ' Původní přípravu můžete zrušit ve frontě podání.',
            409,
        );
    }

    public function paymentOverviewNeedsReview(
        HealthInsurerChannel $channel,
        HealthInsurerIsdsAttachmentFormat $format,
        ?string $xsdVersion,
    ): bool {
        $today = PayrollSubmissionCalendar::today($this->clock->now());

        return $channel->isdsAttachmentFormatOn($today) !== $format
            || ($format === HealthInsurerIsdsAttachmentFormat::Xml
                && HealthInsuranceSchemaCatalog::paymentOverviewType($channel->insurerCode, $today) === HealthInsuranceSchemaCatalog::PPZ_VZP_11
                && $xsdVersion !== HealthInsuranceSchemaCatalog::VZP_PPZ_XSD_VERSION);
    }
}
