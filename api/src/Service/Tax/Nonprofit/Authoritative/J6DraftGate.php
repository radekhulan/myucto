<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Return\TaxReturnException;

/**
 * Vstup akcí konceptu J6 (#451 bod 3): sestaví stav pro J6DraftAvailability stejně pro příznaky
 * v API (state) i pro akci pod zámkem období (enter), takže příznak a odmítnutí mají jeden zdroj.
 */
final readonly class J6DraftGate
{
    public function __construct(
        private Connection $db,
        private DimensionPeriodGuard $periods,
        private NonprofitTaxDraftRepository $drafts,
        private J6LegalProfileMatch $legalProfiles,
        private NonprofitTaxSnapshotManifestRepository $snapshots,
        private J6RevisionRules $revisionRules,
    ) {}

    /**
     * Zamkne období, načte koncept uživatele (cizí nebo z jiného období = 404), ověří očekávanou revizi
     * (a otisk podkladů) a pak dostupnost akce. Zastaralý požadavek tak dostane 409 nonprofit_tax_draft_changed
     * dřív než věcný důvod, který patří až aktuálnímu konceptu. Volá se uvnitř transakce akce.
     *
     * @return array{draft: ?array, legal_context: array}
     */
    public function enter(string $action, int $supplierId, int $periodId, ?int $draftId, int $actor,
        ?int $expectedRevision = null, ?string $expectedInputHash = null): array
    {
        if ($actor <= 0 || ($draftId !== null && $draftId <= 0)) throw new \InvalidArgumentException('Draft mutation identity is invalid.');
        $statuses = $this->periods->lockPeriods($supplierId);
        $draft = null;
        if ($draftId !== null && isset($statuses[$periodId])) {
            $draft = $this->drafts->find($supplierId, $draftId, true);
            if ($draft['period_id'] !== $periodId || $draft['created_by'] !== $actor) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_not_found', 'Koncept daňového posouzení nebyl nalezen.', 404);
            }
            if (($expectedRevision !== null && $draft['revision_no'] !== $expectedRevision)
                || ($expectedInputHash !== null && !hash_equals((string) $draft['source_input_hash'], $expectedInputHash))) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_changed', 'Koncept posouzení nebo jeho účetní podklad se změnil.', 409);
            }
        }
        // Sondu změny pravidel pod zámkem nedělá: náhled i potvrzení ji udělají při volbě pravidel výpočtu
        // (J6RevisionRules::forDraft) a odmítnou stejnou chybou jako příznak (rulesChangedError).
        $state = $this->state($supplierId, $periodId, $draft, true, true, null, $statuses, false);
        $state['rules_changed'] ??= false;
        J6DraftAvailability::assert($action, $state);
        return ['draft' => $draft, 'legal_context' => $state['legal_context']];
    }

    /** Nevyřízené návrhy přenosu po obnově konceptu (tentýž údaj jako `pending_proposals` ve {@see state()}). */
    public function pendingProposals(int $supplierId, int $draftId): int
    {
        return $this->drafts->pendingProposals($supplierId, $draftId);
    }

    /**
     * Stav pro J6DraftAvailability. Pod zámkem ($currentRead) předá akce stavy období z lockPeriods;
     * pro příznaky v odpovědi se čte bez zámku. Chyba čtení profilu se stane důvodem, ne výjimkou.
     * Sonda změny pravidel ($probeRules) u konceptu podle dřívějších pravidel prochází podklady roku;
     * bez ní je `rules_changed` null (nezjišťováno), u konceptu podle platných pravidel vždy false.
     */
    public function state(int $supplierId, int $periodId, ?array $draft, bool $canEdit, bool $currentRead,
        ?bool $sourceStale = null, ?array $statuses = null, bool $probeRules = true): array
    {
        if ($statuses === null) {
            $stmt = $this->db->pdo()->prepare('SELECT status FROM accounting_periods WHERE supplier_id=? AND id=?');
            $stmt->execute([$supplierId, $periodId]);
            $status = $stmt->fetchColumn();
            $periodStatus = $status === false ? null : (string) $status;
        } else {
            $periodStatus = $statuses[$periodId] ?? null;
        }
        $legal = $error = null;
        if ($periodStatus !== null) {
            try {
                $legal = $this->legalProfiles->context($supplierId, $periodId, $currentRead);
            } catch (TaxReturnException | NonprofitTaxAssessmentException $failure) {
                $error = ['code' => $failure->errorCode, 'message' => $failure->getMessage(), 'status' => $failure->httpStatus];
            }
        }
        $findings = null;
        $rulesChanged = false;
        if ($draft !== null && is_int($draft['source_manifest_id'] ?? null) && $draft['source_manifest_id'] > 0) {
            $manifest = $this->snapshots->manifest($supplierId, $draft['source_manifest_id']);
            if ($manifest['period_id'] !== $draft['period_id'] || !hash_equals($manifest['input_hash'], (string) $draft['source_input_hash'])) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_reconciliation_failed', 'Účetní podklad konceptu nelze ověřit.', 409);
            }
            $findings = $manifest['finding_count'];
            $rulesChanged = $probeRules || $this->revisionRules->capturedRules($draft, $currentRead) !== J6SourceRules::BASE
                ? $this->revisionRules->draftRulesChanged($draft, $currentRead) : null;
        }
        return ['can_edit' => $canEdit, 'period_status' => $periodStatus, 'draft' => $draft, 'legal_context' => $legal,
            'legal_error' => $error, 'source_finding_count' => $findings, 'source_stale' => $sourceStale, 'rules_changed' => $rulesChanged,
            'pending_proposals' => $draft === null ? 0 : $this->drafts->pendingProposals($supplierId, (int) $draft['id'], $currentRead)];
    }
}
