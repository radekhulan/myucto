<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

/** Výpočet, ze kterého je potřeba jen souhrn: řádky zahodí a nic neukládá, otisky a počty účtenky jsou proto prázdné. */
final class J6SummarySink implements J6CalculationSink
{
    private ?J6CalculationHeader $header = null;
    private int $beyond = 0;
    /** @var array<string,true> */
    private array $outOfScope = [];

    /**
     * @param array<string,int> $addbacks ruční připočtení přiznání: náklad => haléře
     * @param array<string,mixed> $watched řádky, u kterých se sleduje režim, podle id
     */
    public function __construct(private readonly array $addbacks, private readonly array $watched) {}

    /** Co se k souhrnu v přiznání přičítá ({@see J6CorrectedCalculation::beyond()}). */
    public function beyond(): int { return $this->beyond; }

    /** Sledované řádky, které po ročním testu nejsou předmětem daně. @return array<string,true> */
    public function outOfScope(): array { return $this->outOfScope; }

    public function begin(J6CalculationHeader $header): void { $this->header = $header; }

    public function appendDecisionPage(array $rows): void {}
    public function appendResultPage(array $rows): void
    {
        $this->beyond += J6CorrectedCalculation::beyond($rows, $this->addbacks);
        foreach ($rows as $row) if (isset($this->watched[$row['id']]) && $row['classification']['regime'] === 'out_of_scope') $this->outOfScope[$row['id']] = true;
    }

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
