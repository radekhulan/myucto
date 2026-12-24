<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

/** Výpočet, ze kterého je potřeba jen souhrn: řádky zahodí a nic neukládá, otisky a počty účtenky jsou proto prázdné. */
final class J6SummarySink implements J6CalculationSink
{
    private ?J6CalculationHeader $header = null;

    public function begin(J6CalculationHeader $header): void { $this->header = $header; }

    public function appendDecisionPage(array $rows): void {}
    public function appendResultPage(array $rows): void {}
    public function appendCoveragePage(array $rows): void {}
    public function appendFundingUsagePage(array $rows): void {}
    public function appendFundingReferencePage(array $rows): void {}
    public function appendFundingHistoryPage(array $rows): void {}

    public function complete(array $summary): J6CalculationReceipt
    {
        $hashes = static fn (string ...$kinds): array => array_fill_keys($kinds, hash('sha256', ''));
        $counts = static fn (string ...$kinds): array => array_fill_keys($kinds, 0);
        $results = ['decision', 'result', 'coverage', 'usage'];
        $evidence = ['funding_reference', 'funding_history'];

        return new J6CalculationReceipt($this->header ?? throw new \LogicException('J6 summary sink is not open.'), [], $hashes(...$results), $counts(...$results), $summary,
            evidenceRootHashes: $hashes(...$evidence), evidenceCounts: $counts(...$evidence));
    }

    public function abort(): void {}
}
