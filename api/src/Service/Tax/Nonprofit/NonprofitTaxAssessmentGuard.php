<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;

final class NonprofitTaxAssessmentGuard
{
    public function __construct(
        private readonly NonprofitTaxSourceRepository $sources,
        private readonly NonprofitTaxAssessmentRepository $assessments,
        private readonly AccountingFrameworkService $frameworks,
        private readonly \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentProviderFactory $current,
        private readonly \MyInvoice\Infrastructure\Database\Connection $db,
        private readonly NonprofitLegalProfileService $legalProfiles,
        private readonly J6FundingProjection $results,
    ) {}

    /**
     * U SVJ přidá předkontrolu povinnosti podat přiznání (§ 38mb písm. b) ZDP). Nezařazený
     * příjem posouzení znovu otevře, takže uzavření knih zůstane blokované.
     */
    public function closingCheck(int $supplierId, int $periodId, bool $currentRead = false): array
    {
        $check = $this->assessmentCheck($supplierId, $periodId, $currentRead);
        if (!$check['applicable'] || !$this->isSvj($supplierId, $periodId, $currentRead)) return $check;
        $latest = $check['complete'] ? $this->assessments->latest($supplierId, $periodId, $currentRead) : null;
        $precheck = NonprofitSvjFilingPrecheck::evaluate($latest !== null, $latest !== null ? $this->results->resultPages($latest) : []);
        if ($precheck['reason'] === 'income_unclassified') {
            $check['findings'][] = ['code' => 'svj_income_unclassified'];
            $check['complete'] = false;
        }
        return $check + ['svj_precheck' => $precheck];
    }

    private function isSvj(int $supplierId, int $periodId, bool $currentRead): bool
    {
        $context = $this->legalProfiles->assessmentContext($supplierId, $periodId, $currentRead);
        return ($context['legal_profile']['profile']['kind'] ?? null) === 'svj' || ($context['svj_module_proof'] ?? []) !== [];
    }

    private function assessmentCheck(int $supplierId, int $periodId, bool $currentRead): array
    {
        $period = $this->sources->period($supplierId, $periodId, $currentRead);
        $frameworks = array_values(array_unique($this->frameworks->forInterval($supplierId, $period['starts_on'], $period['ends_on'], $currentRead)));
        if ($frameworks === [AccountingFrameworkService::CZ_500]) return ['applicable' => false, 'complete' => true, 'assessment_id' => null, 'findings' => []];
        if ($frameworks !== [AccountingFrameworkService::CZ_504]) return ['applicable' => true, 'complete' => false, 'assessment_id' => null, 'findings' => [['code' => 'mixed_framework']]];
        $latest = $this->assessments->latest($supplierId, $periodId, $currentRead);
        if (NonprofitDppoAssessmentSource::pagedHistory($this->db, $supplierId, $periodId, $currentRead)) {
            // Stránkovaná revize se ověří proti otisku podkladů; legacy snímek ji doložit neumí.
            // Legacy revize za stránkovaným obdobím aktuální být nemůže.
            // Potvrzená revize se ověřuje podle pravidel čtečky, se kterými vznikla (J6SourceRules).
            $fingerprint = $this->current->fingerprint($supplierId, $periodId, $currentRead,
                rules: $this->current->rules($latest, $currentRead));
            $findings = $fingerprint->findingCount === 0 ? [] : [['code' => 'sources_incomplete']];
            if ($latest === null) $findings[] = ['code' => 'assessment_missing'];
            elseif ($latest['status'] !== 'confirmed') $findings[] = ['code' => 'assessment_withdrawn'];
            elseif (!NonprofitDppoAssessmentSource::pagedOnly($latest) || $latest['ruleset'] !== NonprofitTaxRules::VERSION
                || !hash_equals($latest['input_hash'], $fingerprint->inputHash)) $findings[] = ['code' => 'assessment_stale'];
            return ['applicable' => true, 'complete' => $findings === [], 'assessment_id' => $latest['id'] ?? null,
                'input_hash' => $fingerprint->inputHash, 'findings' => $findings, 'warnings' => $this->warnings($latest, $currentRead),
                'dppo_supported' => false];
        }
        $snapshot = $this->sources->snapshot($supplierId, $periodId, $currentRead, $this->current->rules($latest, $currentRead));
        $findings = $snapshot['findings'];
        if ($latest === null) $findings[] = ['code' => 'assessment_missing'];
        elseif ($latest['status'] !== 'confirmed') $findings[] = ['code' => 'assessment_withdrawn'];
        elseif ($latest['ruleset'] !== NonprofitTaxRules::VERSION || !hash_equals($latest['input_hash'], $snapshot['input_hash'])) $findings[] = ['code' => 'assessment_stale'];
        return ['applicable' => true, 'complete' => $findings === [], 'assessment_id' => $latest['id'] ?? null,
            'input_hash' => $snapshot['input_hash'], 'findings' => $findings, 'warnings' => $this->warnings($latest, $currentRead),
            'dppo_supported' => false];
    }

    /**
     * Upozornění bez blokace: potvrzená revize uzamčeného období vznikla podle pravidel bez fondu, ale podklady dnes
     * řádky fondu obsahují (J6RevisionRules::outdated). Znovu potvrdit nejde; opravu řeší dodatečné přiznání.
     *
     * @return list<array{code:string}>
     */
    private function warnings(?array $latest, bool $currentRead): array
    {
        return $this->current->outdated($latest, $currentRead) ? [['code' => 'fund_rules_outdated']] : [];
    }
}
