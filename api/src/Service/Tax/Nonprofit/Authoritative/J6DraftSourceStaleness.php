<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;

/**
 * Zastarání podkladů konceptu: otisk aktuálních podkladů období se liší od otisku snímku konceptu. Jedno pravidlo pro
 * příznak při načtení konceptu (J6NonprofitTaxAction) i pro nabídku přijetí (J6ReceiptCandidates); náhled a potvrzení
 * ověřují totéž průchodem podkladů (J6DraftAvailability::staleSources).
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
            return $this->differs($draft, $hint, $this->revisionRules->capturedRules($draft));
        } catch (NonprofitTaxAssessmentException) {
            return null;
        }
    }

    /**
     * Čtení nad snímkem konceptu, které musí odpovídat dnešnímu deníku (nabídka přijetí počítá kandidáty z řádků snímku,
     * strážce z deníku): zastaralý koncept odmítne 409 `nonprofit_tax_draft_source_stale` jako náhled a potvrzení, chybu
     * pravidel či původu podkladů nechá projít (uživatel dostane skutečný důvod, ne „řádek v konceptu není“). Pravidla
     * ověří jako náhled ({@see J6RevisionRules::forDraft()}): koncept podle dřívějších pravidel v období s řádky fondu
     * odmítne 409 `nonprofit_tax_draft_rules_changed`. Stejná cena jako ověření náhledu (u konceptu podle dřívějších pravidel
     * i sonda řádků fondu podle nejnovějších pravidel); nápovědu
     * z přehledu období nepřijímá, mohla by být starší.
     *
     * @param array<string,mixed> $draft
     */
    public function assertCurrent(array $draft): void
    {
        if ($this->differs($draft, null, $this->revisionRules->forDraft($draft))) throw J6DraftAvailability::staleSources();
    }

    /** @param array<string,mixed> $draft */
    private function differs(array $draft, ?string $hint, string $rules): bool
    {
        $current = ($rules === J6SourceRules::LATEST ? $hint : null)
            ?? $this->current->fingerprint((int) $draft['supplier_id'], (int) $draft['period_id'], rules: $rules)->inputHash;
        return !hash_equals((string) $draft['source_input_hash'], $current);
    }
}
