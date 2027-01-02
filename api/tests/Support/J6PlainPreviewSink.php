<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationHeader;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationReceipt;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationSink;

/** Náhled výpočtu přes příjemce, který nezná roční test ani upozornění: dokládá, že do otisků nevstupují. */
final class J6PlainPreviewSink implements J6CalculationSink
{
    public function __construct(private J6CalculationSink $inner) {}
    public function begin(J6CalculationHeader $header): void { $this->inner->begin($header); }
    public function appendDecisionPage(array $rows): void { $this->inner->appendDecisionPage($rows); }
    public function appendResultPage(array $rows): void { $this->inner->appendResultPage($rows); }
    public function appendCoveragePage(array $rows): void { $this->inner->appendCoveragePage($rows); }
    public function appendFundingUsagePage(array $rows): void { $this->inner->appendFundingUsagePage($rows); }
    public function appendFundingReferencePage(array $rows): void { $this->inner->appendFundingReferencePage($rows); }
    public function appendFundingHistoryPage(array $rows): void { $this->inner->appendFundingHistoryPage($rows); }
    public function complete(array $summary): J6CalculationReceipt { return $this->inner->complete($summary); }
    public function abort(): void { $this->inner->abort(); }
}
