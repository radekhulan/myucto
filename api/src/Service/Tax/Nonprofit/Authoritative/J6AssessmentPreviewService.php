<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\J6FundingCapacity;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;

final readonly class J6AssessmentPreviewService
{
    public function __construct(
        private DimensionPeriodGuard $periods,
        private NonprofitTaxDraftRepository $drafts,
        private J6CurrentProviderFactory $sources,
        private J6AuthoritativeCalculator $calculator,
        private J6PreviewCache $cache,
        private J6LegalProfileMatch $legalProfiles,
        private J6DraftGate $gate,
        private J6FundingCapacity $funding,
    ) {}

    public function prepare(J6DraftContext $context): J6CalculationReceipt
    {
        return $this->periods->transaction(function () use ($context): J6CalculationReceipt {
            // Dostupnost náhledu (období, koncept, profil, návrhy přenosu, úplnost snímku) ze stejného místa jako příznak v API.
            ['draft' => $draft, 'legal_context' => $legal] = $this->gate->enter('preview', $context->supplierId, $context->periodId, $context->draftId, $context->actor,
                $context->revision, $context->sourceInputHash);
            $identity = new J6PreviewIdentity($context->actor, $context->supplierId, $context->periodId,
                $context->draftId, $context->revision, $context->sourceInputHash, J6LegalProfileMatch::headHash($legal));
            // Koncept podle dřívějších pravidel v období, které nejnovější pravidla čtou jinak, odmítne stejnou chybou jako příznak (rulesChangedError).
            $rules = $this->sources->draftRules($draft, true);
            try {
                $sink = $this->cache->createSink($identity);
                $receipt = $this->calculator->calculate($this->sources->create($context->supplierId, $context->periodId, true, $rules),
                    new DraftJ6DecisionProvider($this->drafts, $context), $sink, newAssessment: true,
                    origins: $this->funding->origins($context->supplierId, $context->periodId, false));
                return $receipt->withWarnings([...$this->funding->laterCorrections($context->supplierId, $context->periodId, $sink->fundedCosts()),
                    ...J6FundingCapacity::unfundedWarnings($this->funding->unfundedCorrections($context->supplierId, $context->periodId, $sink->unfunded))]);
            } catch (NonprofitTaxAssessmentException $error) {
                // Revizi a otisk konceptu ověřila brána; nesoulad otisku při výpočtu = změněné podklady.
                if ($error->errorCode === 'nonprofit_tax_draft_changed') throw J6DraftAvailability::staleSources();
                throw $error;
            }
        });
    }

    public function page(string $token, J6DraftContext $context, string $kind, int $page): array
    {
        // Nová revize právního profilu náhled zneplatní stejně jako nová revize konceptu.
        return $this->cache->read($token, new J6PreviewIdentity($context->actor, $context->supplierId,
            $context->periodId, $context->draftId, $context->revision, $context->sourceInputHash,
            J6LegalProfileMatch::headHash($this->legalProfiles->context($context->supplierId, $context->periodId))), $kind, $page);
    }
}
