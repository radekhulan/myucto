<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;

/**
 * Zastarání podkladů konceptu: otisk aktuálních podkladů období se liší od otisku snímku konceptu. Jedno pravidlo pro
 * příznak při načtení konceptu (J6NonprofitTaxAction) i pro nabídku přijetí (J6ReceiptCandidates), která řádek snímku
 * podle dnešního deníku nenajde; náhled a potvrzení ověřují totéž průchodem podkladů (J6DraftAvailability::staleSources).
 */
final readonly class J6DraftSourceStaleness
{
    public function __construct(private J6RevisionRules $revisionRules, private J6CurrentProviderFactory $current) {}

    /**
     * Otisk ve verzi pravidel snímku konceptu. Otisk z přehledu období (`$hint`) vzniká podle nejnovějších pravidel, takže
     * koncept podle dřívějších pravidel ho nepoužije (lišil by se vždy). Řádky fondu, které dřívější pravidla nevidí,
     * ohlásí sonda změny pravidel (J6DraftGate, rules_changed), ne zastarání podkladů.
     *
     * @param array<string,mixed> $draft koncept (supplier_id, period_id, source_manifest_id, source_input_hash)
     * @return ?bool null = nezjištěno (koncept bez snímku, nebo chyba pravidel či původu podkladů, kterou ohlásí náhled)
     */
    public function stale(array $draft, ?string $hint = null): ?bool
    {
        if (!is_int($draft['source_manifest_id'] ?? null)) return null;
        try {
            $rules = $this->revisionRules->capturedRules($draft);
            $current = ($rules === J6SourceRules::LATEST ? $hint : null)
                ?? $this->current->fingerprint((int) $draft['supplier_id'], (int) $draft['period_id'], rules: $rules)->inputHash;
        } catch (NonprofitTaxAssessmentException) {
            return null;
        }
        return !hash_equals((string) $draft['source_input_hash'], $current);
    }
}
