<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDecisionProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AuthoritativeSourceProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationReceipt;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationSink;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CostOrigins;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;

/** Výpočet, který na pokyn testu vynechá pravidla nového posouzení: uložené posouzení mohlo vzniknout dřív, než platila. */
final class EarlierRulesJ6Calculator extends J6AuthoritativeCalculator
{
    public bool $earlierRules = false;

    public function calculate(J6AuthoritativeSourceProvider $sources, J6AssessmentDecisionProvider $decisions, J6CalculationSink $sink,
        ?string $expectedPreviewHash = null, bool $newAssessment = false, ?J6CostOrigins $origins = null): J6CalculationReceipt
    {
        return parent::calculate($sources, $decisions, $sink, $expectedPreviewHash, $newAssessment && !$this->earlierRules, $origins);
    }
}
