<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxPagedAssessmentRepository;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\J6FundingProjection;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;

/**
 * Jak by uložené posouzení vyšlo s jiným zadáním uznatelnosti. Počítá ho týž výpočet J6 nad týmiž podklady, roční test
 * činnosti i krácení financováním proto platí beze změny. Nic neukládá.
 */
final readonly class J6CorrectedCalculation
{
    public function __construct(
        private NonprofitTaxAssessmentRepository $legacy,
        private NonprofitTaxPagedAssessmentRepository $paged,
        private J6FundingProjection $projection,
        private J6HistoricProviderFactory $historic,
        private J6AuthoritativeCalculator $calculator,
    ) {}

    /**
     * @param array<string,array<string,mixed>> $changes id řádku => změněná pole rozhodnutí
     * @param array<string,true> $unlinked náklady, na které se čerpání nepočítá
     * @return ?int posouzený výsledek v haléřích; null = takové zadání J6 nepřijme
     */
    public function assessedResult(int $supplierId, int $assessmentId, array $changes, array $unlinked = []): ?int
    {
        $revision = $this->legacy->find($supplierId, $assessmentId);
        if (J6FundingProjection::isPaged($revision)) {
            $providers = $this->historic->create($this->paged->binding($this->projection->pagedRow($revision)), J6ReadMode::HISTORIC);
            [$sources, $decisions] = [$providers->sources, $providers->decisions];
        } else {
            $sources = new LegacyArrayJ6SourceProvider($revision['snapshot']);
            $decisions = new LegacyArrayJ6DecisionProvider($revision['assessment'], $sources->context()->supplierId, $sources->context()->periodId, $sources->inputHash());
        }
        try {
            return $this->calculator->calculate($sources, new J6CorrectedDecisionProvider($decisions, $changes, $unlinked), new J6SummarySink())->summary['assessed_result_cents'];
        } catch (NonprofitTaxAssessmentException) {
            return null;
        }
    }
}
