<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotMaterializer;

final readonly class J6AssessmentDraftService
{
    public function __construct(
        private NonprofitTaxDraftRepository $drafts,
        private DimensionPeriodGuard $periods,
        private NonprofitTaxSnapshotMaterializer $materializer,
        private NonprofitTaxSnapshotManifestRepository $snapshots,
        private J6RevisionRules $revisionRules,
        private J6LegalProfileMatch $legalProfiles,
    ) {}

    /** $profile null = postavení převezme potvrzený právní profil DPPO období (J6LegalProfileMatch::adopt). */
    public function openCurrent(int $supplierId, int $periodId, ?array $profile, ?array $method, int $actor): array
    {
        if ($actor <= 0) throw new \InvalidArgumentException('Draft actor is invalid.');
        return $this->periods->transaction(function () use ($supplierId, $periodId, $profile, $method, $actor): array {
            $this->openPeriod($supplierId, $periodId);
            [$sourceManifestId, $sourceInputHash, $header] = $this->capture($supplierId, $periodId, $profile, $method);
            return $this->drafts->open($supplierId, $periodId, $sourceInputHash, $header, $actor, $sourceManifestId);
        });
    }

    public function resetCurrent(int $supplierId, int $periodId, int $draftId, int $expectedRevision,
        ?array $profile, ?array $method, int $actor): array
    {
        if ($actor <= 0 || $draftId <= 0) throw new \InvalidArgumentException('Draft mutation identity is invalid.');
        return $this->periods->transaction(function () use ($supplierId, $periodId, $draftId, $expectedRevision, $profile, $method, $actor): array {
            $this->openPeriod($supplierId, $periodId);
            $draft = $this->drafts->find($supplierId, $draftId, true);
            if ($draft['period_id'] !== $periodId || $draft['created_by'] !== $actor) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_not_found', 'Koncept daňového posouzení nebyl nalezen.', 404);
            }
            [$sourceManifestId, $sourceInputHash, $header] = $this->capture($supplierId, $periodId, $profile, $method);
            return $this->drafts->reset($supplierId, $draftId, $expectedRevision, $sourceInputHash, $header, $sourceManifestId);
        });
    }

    /**
     * Obnoví podklady konceptu, který vznikl podle dřívějších pravidel čtečky a jehož období dnes obsahuje řádky fondu
     * ({@see J6RevisionRules::draftRulesChanged()}). Na rozdíl od {@see resetCurrent()} ponechá rozhodnutí u řádků,
     * které se nezměnily; profil a metoda konceptu zůstávají a ověří se znovu nad novými podklady. Koncept podle
     * platných pravidel se obnovit nedá (začíná se znovu přes {@see resetCurrent()}).
     *
     * @return array{draft:array, summary:array<string,mixed>}
     */
    public function refreshCurrent(int $supplierId, int $periodId, int $draftId, int $expectedRevision, int $actor): array
    {
        if ($actor <= 0 || $draftId <= 0) throw new \InvalidArgumentException('Draft mutation identity is invalid.');
        return $this->periods->transaction(function () use ($supplierId, $periodId, $draftId, $expectedRevision, $actor): array {
            $this->openPeriod($supplierId, $periodId);
            $draft = $this->drafts->find($supplierId, $draftId, true);
            if ($draft['period_id'] !== $periodId || $draft['created_by'] !== $actor) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_not_found', 'Koncept daňového posouzení nebyl nalezen.', 404);
            }
            if ($draft['revision_no'] !== $expectedRevision) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_changed', 'Koncept posouzení mezitím změnila jiná operace.', 409);
            }
            // Bez zmrazeného zdroje nejde poznat, které řádky zůstaly beze změny: obnovení by zahodilo vše, platí jen reset.
            if ($draft['source_manifest_id'] === null) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_source_not_captured', 'Koncept nemá neměnný stránkovaný zdroj.', 409);
            }
            if (!$this->revisionRules->draftRulesChanged($draft, true)) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_rules_unchanged',
                    'Podklady konceptu odpovídají platným pravidlům. Nové podklady načte Zachytit podklady znovu.', 409);
            }
            $header = $draft['header'];
            [$sourceManifestId, $sourceInputHash, $header] = $this->capture($supplierId, $periodId,
                (array) ($header['profile'] ?? []), isset($header['method']) ? (array) $header['method'] : null);
            return $this->drafts->refresh($supplierId, $draftId, $expectedRevision, $sourceInputHash, $header,
                $sourceManifestId, $this->rowHashes($supplierId, $draft['source_manifest_id']), $this->rowHashes($supplierId, $sourceManifestId));
        });
    }

    /** @return \Generator<list<array{0:string,1:string}>> stránky dvojic [id řádku, otisk celého řádku] zmrazených podkladů */
    private function rowHashes(int $supplierId, int $manifestId): \Generator
    {
        $after = -1;
        do {
            $chunks = $this->snapshots->chunkPage($supplierId, $manifestId, $after, 50, true);
            foreach ($chunks as $chunk) {
                $payload = json_decode($chunk['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                $page = [];
                foreach ((array) ($payload['rows'] ?? []) as $row) {
                    if (is_string($row['id'] ?? null)) $page[] = [$row['id'], hash('sha256', NonprofitTaxRules::canonicalJson($row))];
                }
                yield $page;
                $after = (int) $chunk['ordinal'];
            }
        } while (count($chunks) === 50);
    }

    /**
     * Připne aktuální revizi potvrzeného profilu stejného postavení; mění jen hlavičku
     * (revize konceptu +1), rozhodnutí, činnosti a financování zůstanou.
     */
    public function pinLegalProfile(int $supplierId, int $periodId, int $draftId, int $expectedRevision, int $actor): array
    {
        return $this->mutate($supplierId, $periodId, $draftId, $actor, function () use ($supplierId, $periodId, $draftId, $expectedRevision): array {
            $draft = $this->drafts->find($supplierId, $draftId, true);
            $context = $this->legalProfiles->context($supplierId, $periodId, true);
            // Už připnutá aktuální revize: beze změny revize konceptu (opakovaný požadavek nezneplatní náhled).
            if (J6LegalProfileMatch::pinsCurrent($draft['header'], $context)) {
                if ($draft['revision_no'] !== $expectedRevision) {
                    throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_changed', 'Koncept posouzení mezitím změnila jiná operace.', 409);
                }
                return $draft;
            }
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

