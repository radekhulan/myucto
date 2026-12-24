<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxPagedAssessmentRepository;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\J6FundingProjection;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;

/**
 * Jak by uložené posouzení vyšlo s jiným zadáním. Počítá ho týž výpočet J6, roční test činnosti, kohorty i krácení
 * financováním proto platí beze změny. Nic neukládá.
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
     * @param array<string,int> $addbacks ruční připočtení přiznání: náklad => haléře
     * @return ?array{cents:int,out_of_scope:array<string,true>} výsledek podle {@see total()} a opravené řádky mimo předmět daně;
     *     null = takové zadání J6 nepřijme
     */
    public function result(int $supplierId, int $assessmentId, J6Correction $correction, array $addbacks): ?array
    {
        $revision = $this->legacy->find($supplierId, $assessmentId);
        if (J6FundingProjection::isPaged($revision)) {
            $providers = $this->historic->create($this->paged->binding($this->projection->pagedRow($revision)), J6ReadMode::HISTORIC);
            [$sources, $decisions] = [$providers->sources, $providers->decisions];
        } else {
            $sources = new LegacyArrayJ6SourceProvider($revision['snapshot']);
            $decisions = new LegacyArrayJ6DecisionProvider($revision['assessment'], $sources->context()->supplierId, $sources->context()->periodId, $sources->inputHash());
        }
        $corrected = new J6CorrectedSourceProvider($sources, $correction);
        $sink = new J6SummarySink($addbacks, $correction->decisions);
        try {
            $summary = $this->calculator->calculate($corrected, new J6CorrectedDecisionProvider($decisions, $corrected, $correction), $sink)->summary;
        } catch (NonprofitTaxAssessmentException) {
            return null;
        }

        return ['cents' => $summary['assessed_result_cents'] + $sink->beyond(), 'out_of_scope' => $sink->outOfScope()];
    }

    /**
     * Posouzený výsledek s tím, co se k němu v přiznání podle řádků J6 přičítá ({@see beyond()}).
     *
     * @param array<string,mixed> $result výsledek J6
     * @param array<string,int> $addbacks
     */
    public static function total(array $result, array $addbacks): int
    {
        return $result['assessed_result_cents'] + self::beyond($result['rows'], $addbacks);
    }

    /**
     * Neosvobozené dary přijaté na fond (ř. 30, {@see \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge::build()})
     * a ruční připočtení, nejvýš do uznatelné části nákladu (ř. 40).
     *
     * @param iterable<array<string,mixed>> $rows
     * @param array<string,int> $addbacks
     */
    public static function beyond(iterable $rows, array $addbacks): int
    {
        $total = 0;
        foreach ($rows as $row) {
            if ($row['kind'] === 'receipt') {
                if ($row['classification']['method'] === 'unbooked_addition' && ($row['prior_period_reversal'] ?? false) !== true) $total += $row['amount_cents'];
            } elseif (isset($addbacks[$row['id']])) {
                $total += min($addbacks[$row['id']], max(0, $row['deductible_cents']));
            }
        }

        return $total;
    }
}
