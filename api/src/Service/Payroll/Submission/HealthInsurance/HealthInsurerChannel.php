<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\HealthInsurance;

use MyInvoice\Service\Payroll\Submission\PayrollSubmissionCalendar;

final readonly class HealthInsurerChannel
{
    /**
     * `format` je výchozí příloha, `options` všechny, mezi kterými smí firma volit.
     *
     * @param list<array{from:string,to:?string,format:HealthInsurerIsdsAttachmentFormat,options:list<HealthInsurerIsdsAttachmentFormat>}> $isdsAttachmentRules
     */
    public function __construct(
        public string $insurerCode,
        public HealthInsurerChannelKind $kind,
        public ?string $portalUrl,
        public array $isdsAttachmentRules,
        public bool $automatedDispatchDocumented,
        public string $undocumentedReasonCode,
        public string $note,
    ) {}

    public function isdsAttachmentFormatOn(
        string $date,
        ?HealthInsurerIsdsAttachmentFormat $preferred = null,
    ): HealthInsurerIsdsAttachmentFormat {
        $rule = $this->isdsAttachmentRuleOn($date);
        if ($rule === null) {
            return HealthInsurerIsdsAttachmentFormat::None;
        }

        return $preferred !== null && in_array($preferred, $rule['options'], true)
            ? $preferred
            : $rule['format'];
    }

    /** @return list<HealthInsurerIsdsAttachmentFormat> */
    public function isdsAttachmentOptionsOn(string $date): array
    {
        return $this->isdsAttachmentRuleOn($date)['options'] ?? [];
    }

    /**
     * Pravidlo, ve kterém firma volí: platné k danému dni, nebo nejbližší příští,
     * dokud ještě na výběr není. Bez něj pojišťovna volbu nepřipouští.
     *
     * @return array{from:string,to:?string,format:HealthInsurerIsdsAttachmentFormat,options:list<HealthInsurerIsdsAttachmentFormat>}|null
     */
    private function isdsAttachmentChoiceRuleOn(string $date): ?array
    {
        $current = $this->isdsAttachmentRuleOn($date);
        if ($current !== null && count($current['options']) > 1) {
            return $current;
        }
        $next = null;
        foreach ($this->isdsAttachmentRules as $rule) {
            if ($rule['from'] > $date
                && count($rule['options']) > 1
                && ($next === null || $rule['from'] < $next['from'])
            ) {
                $next = $rule;
            }
        }

        return $next;
    }

    /**
     * Volba formátu pro nastavení firmy. `from` je vyplněné, jen když volba
     * začne platit až v budoucnu.
     *
     * @return array{from:?string,format:string,default:string,options:list<string>}|null
     */
    public function isdsAttachmentChoice(
        string $date,
        ?HealthInsurerIsdsAttachmentFormat $preferred = null,
    ): ?array {
        $rule = $this->isdsAttachmentChoiceRuleOn($date);
        if ($rule === null) {
            return null;
        }

        return [
            'from' => $rule['from'] > $date ? $rule['from'] : null,
            'format' => $this->isdsAttachmentFormatOn(max($rule['from'], $date), $preferred)->value,
            'default' => $rule['format']->value,
            'options' => array_map(
                static fn (HealthInsurerIsdsAttachmentFormat $option): string => $option->value,
                $rule['options'],
            ),
        ];
    }

    /** @return array{from:string,to:?string,format:HealthInsurerIsdsAttachmentFormat,options:list<HealthInsurerIsdsAttachmentFormat>}|null */
    private function isdsAttachmentRuleOn(string $date): ?array
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date) !== 1) {
            throw new \InvalidArgumentException(
                'Datum účinnosti přílohy ISDS není platné.',
            );
        }
        foreach ($this->isdsAttachmentRules as $rule) {
            if ($date >= $rule['from']
                && ($rule['to'] === null || $date <= $rule['to'])
            ) {
                return $rule;
            }
        }

        return null;
    }

    /** @return array<string,mixed> */
    public function toArray(
        ?array $recipient = null,
        ?string $onDate = null,
        ?HealthInsurerIsdsAttachmentFormat $preferred = null,
    ): array
    {
        $onDate ??= PayrollSubmissionCalendar::today();
        $format = $this->isdsAttachmentFormatOn($onDate, $preferred);

        return [
            'insurer_code' => $this->insurerCode,
            'insurer_name' => $recipient['name'] ?? null,
            'kind' => $this->kind->value,
            'data_box_id' => $recipient['isds_box_id'] ?? null,
            'business_id' => $recipient['business_id'] ?? null,
            'address' => $recipient['address'] ?? null,
            'recipient_source' => $recipient === null
                ? 'missing'
                : (($recipient['is_system'] ?? false) ? 'system' : 'company'),
            'portal_url' => $this->portalUrl,
            'isds_attachment_format' => $format->value,
            'isds_attachment_default' => $this->isdsAttachmentFormatOn($onDate)->value,
            'isds_attachment_options' => array_map(
                static fn (HealthInsurerIsdsAttachmentFormat $option): string => $option->value,
                $this->isdsAttachmentOptionsOn($onDate),
            ),
            'isds_attachment_rules' => array_map(
                static fn (array $rule): array => [
                    'from' => $rule['from'],
                    'to' => $rule['to'],
                    'format' => $rule['format']->value,
                ],
                $this->isdsAttachmentRules,
            ),
            'accepts_shared_data_message' =>
                $format->hasXml(),
            'automated_dispatch_documented' =>
                $this->automatedDispatchDocumented,
            'undocumented_reason_code' => $this->undocumentedReasonCode,
            'note' => $this->note,
        ];
    }
}
