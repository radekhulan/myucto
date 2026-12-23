<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotHasher;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotCursor;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotHeaderV2;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotPageV2;

final readonly class J6CurrentProviderFactory
{
    public function __construct(
        private NonprofitTaxSnapshotBatchReader $reader,
        private NonprofitTaxSnapshotHasher $hasher,
        private J6CurrentFundingEvidenceProvider $funding,
        private J6RevisionRules $revisionRules,
    ) {}

    public function create(int $supplierId, int $periodId, bool $currentRead = false, string $rules = J6SourceRules::LATEST): CurrentJ6SourceProvider
    {
        return new CurrentJ6SourceProvider($this->reader,
            new J6ReadContext($supplierId, $periodId, J6ReadMode::CURRENT, currentRead: $currentRead), $this->funding, $rules);
    }

    public function header(int $supplierId, int $periodId, bool $currentRead = false): SnapshotHeaderV2
    {
        return $this->reader->header($supplierId, $periodId, $currentRead);
    }

    public function page(int $supplierId, int $periodId, ?SnapshotCursor $after = null, int $limit = 500,
        bool $currentRead = false, string $rules = J6SourceRules::LATEST): SnapshotPageV2
    {
        return $this->reader->page($supplierId, $periodId, $after, $limit, $currentRead, $rules);
    }

    /** Verze pravidel čtečky, ve které se ověřuje aktuálnost revize ({@see J6RevisionRules::forRevision()}). */
    public function rules(?array $revision, bool $currentRead = false): string
    {
        return $this->revisionRules->forRevision($revision, $currentRead);
    }

    /** Pravidla, ve kterých se ověřuje rozepsaný koncept ({@see J6RevisionRules::forDraft()}). */
    public function draftRules(array $draft, bool $currentRead = false): string
    {
        return $this->revisionRules->forDraft($draft, $currentRead);
    }

    /** Potvrzená revize uzamčeného období nezná řádky fondu, které dnešní podklady obsahují ({@see J6RevisionRules::outdated()}). */
    public function outdated(?array $revision, bool $currentRead = false): bool
    {
        return $this->revisionRules->outdated($revision, $currentRead);
    }

    /**
     * Mají podklady období zjištění, které je třeba opravit? Zjištění jen podle dřívějších pravidel revize opravit nejde
     * a Zjištění podkladů je neukáže: podle platných pravidel jsou podklady úplné, revize jen zastarala. Naopak zjištění,
     * která dřívější pravidla neznala (nejednoznačný zápis fondu), nové potvrzení zastaví. Druhý průchod podklady jen
     * u zastaralé revize podle dřívějších pravidel.
     *
     * @param J6CurrentSourceFingerprint $fingerprint otisk podkladů podle pravidel `$rules` revize
     * @param string|null $revisionHash otisk podkladů, se kterým byla revize potvrzena
     */
    public function sourcesIncomplete(int $supplierId, int $periodId, J6CurrentSourceFingerprint $fingerprint, string $rules,
        ?string $revisionHash, bool $currentRead = false): bool
    {
        if ($rules === J6SourceRules::LATEST || ($revisionHash !== null && hash_equals($revisionHash, $fingerprint->inputHash))) {
            return $fingerprint->findingCount !== 0;
        }
        return $this->hasFindings($supplierId, $periodId, $currentRead);
    }

    /**
     * Mají podklady období s řádky fondu zjištění k opravě? Legacy snímek o řádku fondu ví jen to, že ho neumí posoudit
     * (`fund_*_requires_paged`), ne že je zápis nejednoznačný (`fund_entry_ambiguous`): s ním by nové potvrzení neprošlo.
     * Rozhodnou proto stránkované podklady, které ukazuje i Zjištění podkladů; čtou se jen u snímku s řádky fondu.
     *
     * @param list<array{line_id:int, code:string}> $legacyFindings zjištění legacy snímku
     */
    public function fundSourcesIncomplete(int $supplierId, int $periodId, array $legacyFindings, bool $currentRead = false): bool
    {
        return count(J6SourceRules::withoutUnsupportedFund($legacyFindings)) !== count($legacyFindings)
            && $this->hasFindings($supplierId, $periodId, $currentRead);
    }

    /** Mají podklady období podle platných pravidel zjištění, tedy ta, která ukazuje Zjištění podkladů a brání potvrzení? */
    public function hasFindings(int $supplierId, int $periodId, bool $currentRead = false): bool
    {
        $after = null;
        do {
            $page = $this->page($supplierId, $periodId, $after, 500, $currentRead);
            if ($page->findings !== []) return true;
            $after = $page->nextCursor;
        } while ($after !== null);
        return false;
    }

    /**
     * Otisk dnešních podkladů období podle pravidel, se kterými vznikla revize (potvrzená revize se ověřuje
     * ve své verzi čtečky, jinak platí nejnovější pravidla).
     */
    public function revisionFingerprint(array $revision, bool $currentRead = false, ?callable $onPage = null): J6CurrentSourceFingerprint
    {
        return $this->fingerprint((int) $revision['supplier_id'], (int) $revision['period_id'], $currentRead, $onPage,
            $this->rules($revision, $currentRead));
    }

    /**
     * @param (callable(array $rows, array $findings): void)|null $onPage odběratel obsahu stránek
     *        (obsahový otisk podkladů odložené daně), aby se podklady nečetly dvakrát
     */
    public function fingerprint(int $supplierId, int $periodId, bool $currentRead = false, ?callable $onPage = null,
        string $rules = J6SourceRules::LATEST): J6CurrentSourceFingerprint
    {
        $provider = $this->create($supplierId, $periodId, $currentRead, $rules);
        $header = $provider->header();
        $root = $this->hasher->startRoot();
        $content = $this->hasher->startContent();
        $ordinal = $rows = $findings = 0;
        foreach ($provider->pages(null, 500) as $page) {
            if ($page->rows === [] && $page->findings === []) continue;
            $chunk = $this->hasher->chunk($ordinal, $page);
            $this->hasher->updateRoot($root, $chunk['descriptor']);
            $this->hasher->updateContent($content, $page->rows, $page->findings);
            if ($onPage !== null) $onPage($page->rows, $page->findings);
            $rows += $chunk['descriptor']['row_count'];
            $findings += $chunk['descriptor']['finding_count'];
            ++$ordinal;
        }
        $rootHash = $this->hasher->finishRoot($root, $ordinal);
        $inputHash = $this->hasher->contentInput($header, $this->hasher->header($header), $this->hasher->finishContent($content), $rows, $findings);
        return new J6CurrentSourceFingerprint($header, $inputHash, $rootHash, $rows, $findings, $ordinal);
    }
}
