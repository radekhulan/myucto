<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Snapshot;

use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentGraphReceipt;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAssessmentSource;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;

/**
 * Verze pravidel, podle kterých čtečka sestavuje podklady posouzení J6 (stránkovaná hlavička i legacy snímek).
 *
 * Potvrzené posouzení se ověřuje proti podkladům sestaveným podle pravidel, se kterými vzniklo: nová pravidla
 * čtečky platí jen pro nová potvrzení. Výjimku pro posouzení podle {@see BASE} v otevřeném období s řádky fondu
 * určuje {@see J6RevisionRules}: tam posouzení zastará, v uzamčeném období jen upozorní (zahrnout nová pravidla
 * do minulého období je rozhodnutí poplatníka, dodatečné přiznání podle § 141 daňového řádu). Výjimka platí jen
 * pro {@see BASE}; další verze pravidel musí v {@see J6RevisionRules} rozhodnout, zda zastarají i revize podle
 * dřívější nenulové verze.
 *
 * Totéž platí pro rozepsaný koncept ({@see forDraft()}): ověřuje se ve verzi svých podkladů. Koncept podle
 * {@see BASE}, jehož období podle nejnovějších pravidel obsahuje řádky fondu, potvrdit nejde; podklady se obnoví
 * se zachováním použitelných rozhodnutí ({@see J6RevisionRules::forDraft()}).
 *
 * - {@see BASE}: podklady bez přijetí na fond a bez vazby zúčtování fondu (hlavička i snímek bez klíče {@see KEY}).
 * - {@see FUND_GIFTS}: přijetí na fond (911) jako zdroj `receipt`, vazba zúčtování fondu `fund_release`
 *   a zjištění, která k nim patří.
 */
final class J6SourceRules
{
    public const string KEY = 'source_rules';
    public const string BASE = 'base';
    public const string FUND_GIFTS = 'fund-gifts.v1';
    public const string LATEST = self::FUND_GIFTS;

    /** Verze uložená v hlavičce stránkovaného snímku nebo v legacy snímku; bez klíče {@see BASE}. */
    public static function of(array $headerOrSnapshot): string
    {
        $rules = $headerOrSnapshot[self::KEY] ?? self::BASE;
        if (!in_array($rules, [self::BASE, self::FUND_GIFTS], true)) {
            throw new \UnexpectedValueException('J6 source rules version is not supported.');
        }
        return $rules;
    }

    /** Zapíše verzi do hlavičky nebo snímku; {@see BASE} klíč nemá, aby se otisk dřívějších podkladů nezměnil. */
    public static function stamp(array $headerOrSnapshot, string $rules): array
    {
        self::of([self::KEY => $rules]);
        if ($rules !== self::BASE) $headerOrSnapshot[self::KEY] = $rules;
        return $headerOrSnapshot;
    }

    public static function fundGifts(string $rules): bool
    {
        return self::of([self::KEY => $rules]) !== self::BASE;
    }

    /**
     * Pravidla, podle kterých vznikly podklady rozepsaného konceptu (hlavička jeho zmrazeného zdroje). Koncept bez
     * zmrazeného zdroje vznikl před zachycením podkladů, tedy před pravidly fondu ({@see BASE}).
     *
     * @param array{supplier_id:int, period_id:int, source_manifest_id:?int, source_input_hash:string} $draft
     */
    public static function forDraft(array $draft, NonprofitTaxSnapshotManifestRepository $manifests, bool $currentRead): string
    {
        $manifestId = (int) ($draft['source_manifest_id'] ?? 0);
        if ($manifestId <= 0) return self::BASE;
        $manifest = $manifests->manifest((int) $draft['supplier_id'], $manifestId, $currentRead);
        if ($manifest['period_id'] !== (int) $draft['period_id'] || !hash_equals($manifest['input_hash'], (string) $draft['source_input_hash'])) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_reconciliation_failed', 'Účetní podklad konceptu nelze ověřit.', 409);
        }
        return self::of($manifest['header']);
    }

    /**
     * Pravidla, podle kterých se ověřuje aktuálnost revize (řádek `nonprofit_tax_assessments`): potvrzená revize
     * nese verzi ve svém snímku (stránkovaná v hlavičce zmrazeného zdroje), jinak platí nejnovější pravidla.
     */
    public static function forRevision(?array $revision, NonprofitTaxSnapshotManifestRepository $manifests, bool $currentRead): string
    {
        if ($revision === null || ($revision['status'] ?? null) !== 'confirmed') return self::LATEST;
        $receipt = $revision['graph_receipt'] ?? null;
        if ($receipt instanceof J6AssessmentGraphReceipt) {
            $manifestId = $receipt->snapshotManifestId;
        } elseif (!NonprofitDppoAssessmentSource::pagedOnly($revision)) {
            return self::of((array) ($revision['snapshot'] ?? []));
        } else {
            $manifestId = (int) ($revision['source_manifest_id'] ?? 0);
        }
        if ($manifestId <= 0) throw new \UnexpectedValueException('Paged J6 revision has no source manifest.');
        return self::of($manifests->manifest((int) $revision['supplier_id'], $manifestId, $currentRead)['header']);
    }
}
