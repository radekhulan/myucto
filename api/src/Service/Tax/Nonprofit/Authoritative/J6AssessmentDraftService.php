<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxDecisionFields;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotMaterializer;

final readonly class J6AssessmentDraftService
{
    public function __construct(
        private NonprofitTaxDraftRepository $drafts,
        private DimensionPeriodGuard $periods,
        private NonprofitTaxSnapshotMaterializer $materializer,
        private NonprofitTaxSnapshotManifestRepository $snapshots,
        private J6LegalProfileMatch $legalProfiles,
        private J6DraftGate $gate,
        private J6DraftRestorePlanner $planner,
        private J6RestorePreviewCache $restoreCache,
        private J6CurrentProviderFactory $current,
    ) {}

    /** $profile null = postavení převezme potvrzený právní profil DPPO období (J6LegalProfileMatch::adopt). */
    public function openCurrent(int $supplierId, int $periodId, ?array $profile, ?array $method, int $actor): array
    {
        if ($actor <= 0) throw new \InvalidArgumentException('Draft actor is invalid.');
        return $this->periods->transaction(function () use ($supplierId, $periodId, $profile, $method, $actor): array {
            $this->gate->enter('open', $supplierId, $periodId, null, $actor);
            [$sourceManifestId, $sourceInputHash, $header] = $this->capture($supplierId, $periodId, $profile, $method);
            return $this->drafts->open($supplierId, $periodId, $sourceInputHash, $header, $actor, $sourceManifestId);
        });
    }

    public function resetCurrent(int $supplierId, int $periodId, int $draftId, int $expectedRevision,
        ?array $profile, ?array $method, int $actor): array
    {
        if ($actor <= 0 || $draftId <= 0) throw new \InvalidArgumentException('Draft mutation identity is invalid.');
        return $this->periods->transaction(function () use ($supplierId, $periodId, $draftId, $expectedRevision, $profile, $method, $actor): array {
            $this->gate->enter('reset', $supplierId, $periodId, $draftId, $actor, $expectedRevision);
            [$sourceManifestId, $sourceInputHash, $header] = $this->capture($supplierId, $periodId, $profile, $method);
            return $this->drafts->reset($supplierId, $draftId, $expectedRevision, $sourceInputHash, $header, $sourceManifestId);
        });
    }

    /**
     * Připne aktuální revizi potvrzeného profilu stejného postavení; mění jen hlavičku
     * (revize konceptu +1), rozhodnutí, činnosti a financování zůstanou.
     */
    public function pinLegalProfile(int $supplierId, int $periodId, int $draftId, int $expectedRevision, int $actor): array
    {
        return $this->periods->transaction(function () use ($supplierId, $periodId, $draftId, $expectedRevision, $actor): array {
            ['draft' => $draft, 'legal_context' => $context] = $this->gate->enter('pin', $supplierId, $periodId, $draftId, $actor, $expectedRevision);
            // Už připnutá aktuální revize: beze změny revize konceptu (opakovaný požadavek nezneplatní náhled;
            // zastaralou revizi odmítla brána).
            if (J6LegalProfileMatch::pinsCurrent($draft['header'], $context)) return $draft;
            $header = J6LegalProfileMatch::repin($draft['header'], $context);
            NonprofitTaxRules::assessment($header);
            return $this->drafts->replaceHeader($supplierId, $draftId, $expectedRevision, $header);
        });
    }

    public function open(int $supplierId, int $periodId, string $sourceInputHash, array $header, int $actor): array
    {
        $this->validate($sourceInputHash, $header, $actor);
        return $this->periods->transaction(function () use ($supplierId, $periodId, $sourceInputHash, $header, $actor): array {
            $this->openPeriod($supplierId, $periodId);
            return $this->drafts->open($supplierId, $periodId, $sourceInputHash, $header, $actor);
        });
    }

    public function reset(int $supplierId, int $periodId, int $draftId, int $expectedRevision,
        string $sourceInputHash, array $header, int $actor): array
    {
        $this->validate($sourceInputHash, $header, $actor);
        return $this->mutate($supplierId, $periodId, $draftId, $actor,
            fn (): array => $this->drafts->reset($supplierId, $draftId, $expectedRevision, $sourceInputHash, $header));
    }

    public function patchDecisions(int $supplierId, int $periodId, int $draftId, int $expectedRevision,
        array $upserts, array $deletes, int $actor): array
    {
        // Prázdné pole nejvyšší úrovně se neukládá (NonprofitTaxDecisionFields::normalize): uložené rozhodnutí je neuvádí.
        foreach ($upserts as $index => $item) {
            if (is_array($item) && is_array($item['payload'] ?? null)) $upserts[$index]['payload'] = NonprofitTaxDecisionFields::normalize($item['payload']);
        }
        return $this->patch($supplierId, $periodId, $draftId, $expectedRevision, 'decision', $upserts, $deletes, $actor);
    }

    public function patchActivities(int $supplierId, int $periodId, int $draftId, int $expectedRevision,
        array $upserts, array $deletes, int $actor): array
    {
        return $this->patch($supplierId, $periodId, $draftId, $expectedRevision, 'activity', $upserts, $deletes, $actor);
    }

    public function patchFundingPools(int $supplierId, int $periodId, int $draftId, int $expectedRevision,
        array $upserts, array $deletes, int $actor): array
    {
        return $this->patch($supplierId, $periodId, $draftId, $expectedRevision, 'pool', $upserts, $deletes, $actor);
    }

    public function patchFundingLinks(int $supplierId, int $periodId, int $draftId, int $expectedRevision,
        array $upserts, array $deletes, int $actor): array
    {
        return $this->patch($supplierId, $periodId, $draftId, $expectedRevision, 'link', $upserts, $deletes, $actor);
    }

    public function patchFundingMembers(int $supplierId, int $periodId, int $draftId, int $expectedRevision,
        string $poolKind, string $anchor, array $upserts, array $deletes, int $actor): array
    {
        return $this->mutate($supplierId, $periodId, $draftId, $actor,
            fn (): array => $this->drafts->patchMembers($supplierId, $draftId, $expectedRevision, $poolKind, $anchor, $upserts, $deletes));
    }

    /**
     * Náhled obnovy konceptu (#451): plán nad aktuálními podklady a cílovým postavením. Do DB nezapisuje
     * (podklady jen prochází otiskem), stránky tříd uloží do spoolu. Postavení převezme potvrzený profil;
     * bez něj platí postavení z těla, jinak dosavadní postavení konceptu.
     */
    public function restorePreview(int $supplierId, int $periodId, int $draftId, int $expectedRevision,
        ?array $profile, ?array $method, int $actor): array
    {
        return $this->periods->transaction(function () use ($supplierId, $periodId, $draftId, $expectedRevision, $profile, $method, $actor): array {
            ['draft' => $draft, 'legal_context' => $context] = $this->gate->enter('restore', $supplierId, $periodId, $draftId, $actor, $expectedRevision);
            $header = $this->restoreHeader($draft, $context, $profile, $method);
            $plan = $this->planner->plan($draft, $header, function (callable $sink) use ($supplierId, $periodId, $header): string {
                $fingerprint = $this->current->fingerprint($supplierId, $periodId, true, static function (array $rows) use ($sink): void { $sink($rows); });
                $this->validatePosture($header, (array) ($fingerprint->header->data['period'] ?? []));
                return $fingerprint->inputHash;
            });
            try {
                $token = $this->restoreCache->store($this->restoreIdentity($draft, $context, $actor), $plan);
                return ['preview_token' => $token, 'plan_hash' => $plan->planHash, 'counts' => $plan->counts,
                    'posture_changed' => $plan->postureChanged, 'target' => ['profile' => $header['profile'],
                        'legal_profile' => $header['legal_profile'] ?? null, 'method' => isset($header['method'])],
                    'source_changed' => !hash_equals((string) $draft['source_input_hash'], $plan->targetInputHash),
                    'expires_in' => J6RestorePreviewCache::TTL_SECONDS];
            } finally {
                $plan->close();
            }
        });
    }

    public function restorePreviewPage(int $supplierId, int $periodId, int $draftId, int $actor, string $token, string $kind, int $page): array
    {
        $draft = $this->drafts->find($supplierId, $draftId);
        if ($draft['period_id'] !== $periodId || $draft['created_by'] !== $actor) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_not_found', 'Koncept daňového posouzení nebyl nalezen.', 404);
        }
        try {
            return $this->restoreCache->read($token, $this->restoreIdentity($draft, $this->legalProfiles->context($supplierId, $periodId), $actor), $kind, $page);
        } catch (\UnexpectedValueException) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_restore_preview_not_found', 'Náhled obnovy není dostupný. Vytvořte jej znovu.', 404);
        }
    }

    /**
     * Obnova konceptu podle náhledu: pod zámkem období zachytí aktuální podklady, plán spočítá znovu
     * a zapíše ho jen se stejným plan_hash jako v náhledu (jinak 409 a nový náhled).
     *
     * @return array<string,mixed> obnovený koncept a `restore_counts` = počty tříd provedeného plánu (pro záznam v historii)
     */
    public function restore(int $supplierId, int $periodId, int $draftId, int $expectedRevision, string $planHash,
        ?array $profile, ?array $method, int $actor): array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $planHash) !== 1) throw new \InvalidArgumentException('Restore plan hash is invalid.');
        return $this->periods->transaction(function () use ($supplierId, $periodId, $draftId, $expectedRevision, $planHash, $profile, $method, $actor): array {
            ['draft' => $draft, 'legal_context' => $context] = $this->gate->enter('restore', $supplierId, $periodId, $draftId, $actor, $expectedRevision);
            $header = $this->restoreHeader($draft, $context, $profile, $method);
            $source = $this->materializer->materializeCurrent($supplierId, $periodId);
            $manifest = $this->snapshots->manifest($supplierId, $source->id, true);
            $this->validatePosture($header, (array) ($manifest['header']['period'] ?? []));
            $plan = $this->planner->plan($draft, $header, function (callable $sink) use ($supplierId, $source): string {
                foreach ($this->planner->manifestRows($supplierId, $source->id) as $rows) $sink($rows);
                return $source->inputHash;
            });
            try {
                if (!hash_equals($plan->planHash, $planHash)) {
                    throw new NonprofitTaxAssessmentException('nonprofit_tax_restore_plan_changed',
                        'Podklady, postavení nebo koncept se od náhledu obnovy změnily. Vytvořte nový náhled.', 409);
                }
                $restored = $this->drafts->restoreHead($supplierId, $draftId, $expectedRevision, $source->inputHash, $header, $source->id);
                $plan->apply($supplierId, $draftId, $restored['revision_no']);
                return $restored + ['restore_counts' => $plan->counts];
            } finally {
                $plan->close();
            }
        });
    }

    /** @param list<array{record_kind:string, record_key:string}> $apply @param list<array{record_kind:string, record_key:string}> $dismiss */
    public function resolveProposals(int $supplierId, int $periodId, int $draftId, int $expectedRevision, array $apply, array $dismiss, int $actor): array
    {
        return $this->periods->transaction(function () use ($supplierId, $periodId, $draftId, $expectedRevision, $apply, $dismiss, $actor): array {
            $this->gate->enter('resolve', $supplierId, $periodId, $draftId, $actor, $expectedRevision);
            return $this->drafts->resolveProposals($supplierId, $draftId, $expectedRevision, $apply, $dismiss);
        });
    }

    /**
     * Cílová hlavička obnovy. S potvrzeným profilem převezme postavení z něj (tělo smí jen souhlasit);
     * bez profilu platí postavení z těla, jinak dosavadní. Metoda jen z těla jako u resetu: bez ní
     * se koncept obnoví na pravidla (období mimo ověřenou metodiku pak odmítne validatePosture).
     */
    private function restoreHeader(array $draft, array $context, ?array $profile, ?array $method): array
    {
        if ($profile === null && ($context['legal_profile'] ?? null) === null) {
            $profile = $draft['header']['profile'] ?? null;
            // Ruční koncept bez doložené identity si ji doplní z modulu SVJ stejně jako z potvrzeného profilu
            // (posuzované postavení se doplněním identity nemění); jinou identitu modul nepřipouští (adopt). Jen bez postavení v těle:
            // obnova pokračuje v postavení konceptu, kdežto založení a reset tvoří hlavičku z těla a SVJ musí uvést výslovně.
            if ($method !== null && is_array($profile) && ($profile['kind'] ?? null) === 'documented' && !isset($profile['entity_kind'])
                && ($context['svj_module_proof'] ?? []) !== []) {
                $profile['entity_kind'] = 'svj';
            }
        }
        $header = J6LegalProfileMatch::adopt($context, $profile, $method);
        NonprofitTaxRules::assessment($header);
        return $header;
    }

    private function validatePosture(array $header, array $period): void
    {
        isset($header['method']) ? NonprofitTaxRules::documentedProfile($header, $period) : NonprofitTaxRules::profile($header['profile'], $period);
    }

    private function restoreIdentity(array $draft, array $context, int $actor): array
    {
        return ['actor_id' => $actor, 'supplier_id' => $draft['supplier_id'], 'period_id' => $draft['period_id'], 'draft_id' => $draft['id'],
            'draft_revision' => $draft['revision_no'], 'legal_profile_hash' => J6LegalProfileMatch::headHash($context),
            'svj_module' => ($context['svj_module_proof'] ?? []) !== []];
    }

    private function capture(int $supplierId, int $periodId, ?array $profile, ?array $method): array
    {
        if ($this->materializer === null || $this->snapshots === null) throw new \LogicException('Current J6 source capture is not configured.');
        // Profil se čte pod zámkem období (openPeriod) stejně jako při jeho potvrzení.
        $header = J6LegalProfileMatch::adopt($this->legalProfiles->context($supplierId, $periodId, true), $profile, $method);
        NonprofitTaxRules::assessment($header);
        $source = $this->materializer->materializeCurrent($supplierId, $periodId);
        $manifest = $this->snapshots->manifest($supplierId, $source->id, true);
        $period = (array) ($manifest['header']['period'] ?? []);
        $method === null ? NonprofitTaxRules::profile($header['profile'], $period) : NonprofitTaxRules::documentedProfile($header, $period);
        return [$source->id, $source->inputHash, $header];
    }

    private function patch(int $supplierId, int $periodId, int $draftId, int $expectedRevision,
        string $kind, array $upserts, array $deletes, int $actor): array
    {
        return $this->mutate($supplierId, $periodId, $draftId, $actor,
            fn (): array => $this->drafts->patchRecords($supplierId, $draftId, $expectedRevision, $kind, $upserts, $deletes));
    }

    private function mutate(int $supplierId, int $periodId, int $draftId, int $actor, callable $mutation): array
    {
        if ($actor <= 0 || $draftId <= 0) throw new \InvalidArgumentException('Draft mutation identity is invalid.');
        return $this->periods->transaction(function () use ($supplierId, $periodId, $draftId, $actor, $mutation): array {
            $this->openPeriod($supplierId, $periodId);
            $draft = $this->drafts->find($supplierId, $draftId, true);
            if ($draft['period_id'] !== $periodId || $draft['created_by'] !== $actor) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_not_found', 'Koncept daňového posouzení nebyl nalezen.', 404);
            }
            return $mutation();
        });
    }

    private function openPeriod(int $supplierId, int $periodId): void
    {
        $statuses = $this->periods->lockPeriods($supplierId);
        if (!isset($statuses[$periodId])) throw new NonprofitTaxAssessmentException('nonprofit_tax_period_not_found', 'Účetní období nebylo nalezeno.', 404);
        if (!in_array($statuses[$periodId], ['open', 'closing'], true)) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_period_locked', 'V uzamčeném období nelze upravovat koncept daňového posouzení.', 409);
        }
    }

    private function validate(string $sourceInputHash, array $header, int $actor): void
    {
        if ($actor <= 0 || preg_match('/^[a-f0-9]{64}$/D', $sourceInputHash) !== 1
            || !is_array($header['profile'] ?? null) || (isset($header['method']) && !is_array($header['method']))) {
            throw new \InvalidArgumentException('Draft header is invalid.');
        }
        // I hlavička předaná přímo musí mít platný tvar připnutí profilu (NonprofitTaxRules::assessment).
        NonprofitTaxRules::assessment($header);
    }
}

