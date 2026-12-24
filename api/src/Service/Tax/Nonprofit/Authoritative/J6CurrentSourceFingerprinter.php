<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotHasher;

/**
 * Jediný výpočet otisku dnešních podkladů období, se kterým se porovnává otisk potvrzené revize. Stojí mimo
 * {@see J6CurrentProviderFactory}, protože ho potřebuje i {@see J6CurrentFundingEvidenceProvider}, na kterém továrna závisí.
 */
final readonly class J6CurrentSourceFingerprinter
{
    public function __construct(
        private NonprofitTaxSnapshotBatchReader $reader,
        private NonprofitTaxSnapshotHasher $hasher,
    ) {}

    /**
     * @param (callable(array $rows, array $findings): void)|null $onPage odběratel obsahu stránek
     *        (obsahový otisk podkladů odložené daně), aby se podklady nečetly dvakrát
     */
    public function fingerprint(int $supplierId, int $periodId, bool $currentRead = false, ?callable $onPage = null,
        string $rules = J6SourceRules::LATEST): J6CurrentSourceFingerprint
    {
        $provider = new CurrentJ6SourceProvider($this->reader,
            new J6ReadContext($supplierId, $periodId, J6ReadMode::CURRENT, currentRead: $currentRead), rules: $rules);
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

    /**
     * Dokládá otisk uložený při potvrzení tytéž podklady? Revize potvrzená před obsahovým otiskem nese původní otisk
     * nad kořenem stránek ({@see NonprofitTaxSnapshotHasher::input()}); jeho shoda dokládá nezměněné podklady přísněji,
     * proto rok přijetí zůstává zdrojem čerpání dalších let bez nového potvrzení.
     */
    public function proves(J6CurrentSourceFingerprint $current, string $storedHash): bool
    {
        return hash_equals($current->inputHash, $storedHash)
            || hash_equals($this->hasher->input($current->header, $this->hasher->header($current->header), $current->rootHash,
                $current->rowCount, $current->findingCount, $current->chunkCount), $storedHash);
    }
}
