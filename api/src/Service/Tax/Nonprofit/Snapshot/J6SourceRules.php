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
 * Totéž platí pro rozepsaný koncept ({@see forDraft()}): ověřuje se ve verzi svých podkladů. Koncept podle dřívější
 * verze, jehož období nejnovější pravidla čtou jinak (řádky fondu u {@see BASE}, alokace zrušená nebo zápis či dvojice
 * stornovaná v témže období),
 * potvrdit nejde; podklady se obnoví se zachováním použitelných rozhodnutí ({@see J6RevisionRules::forDraft()}).
 *
 * - {@see BASE}: podklady bez přijetí na fond a bez vazby zúčtování fondu (hlavička i snímek bez klíče {@see KEY}).
 * - {@see FUND_GIFTS}: přijetí na fond (911) jako zdroj `receipt`, vazba zúčtování fondu `fund_release`
 *   a zjištění, která k nim patří.
 * - {@see CANCELLED_ALLOCATIONS}: navíc vyřadí společnou alokaci zrušenou v témže období (řádky alokačního zápisu i jejich
 *   zrcadla ve zrušení se vyrovnají v téže buňce, {@see \MyInvoice\Repository\NonprofitTaxSourceRepository::cancelledJointBatchIds()}).
 *   Součet řádků v žádné buňce se tím nemění, jen řádky a otisk podkladů. Revize podle dřívější verze se ověřuje podle
 *   své verze; nejnovějšími pravidly jen v otevřeném období, kde podle své verze podklady sestavit nejde (změněný zdroj
 *   zrušené dávky, 409): pak zastará a potvrdí se znovu. Koncept podle dřívější verze v období se zrušenou alokací
 *   se obnoví; uzamčené období upozornění nedostane ({@see J6RevisionRules}).
 * - {@see REVERSED_PAIRS}: navíc vyřadí zápis a jeho storno celého zápisu v témže období, které se vyruší na každém účtu
 *   i v každé buňce členění, a stejně dvojici stornovanou opravným zápisem ({@see J6ReversedPairs}). Účetní částka žádné buňky se nemění, jen řádky, zjištění a otisk
 *   podkladů. Daňový základ se změnit může: originál a storno mohly mít různou uznatelnost (definice účtu změněná mezi
 *   nimi) nebo různé rozhodnutí v posouzení, a zrušený doklad tak základ ovlivňoval.
 *   Řádek datovaný před první definicí svého účtu stránkovaná čtečka vynechá na každé stránce jako starší čtečka; dřívější
 *   verze ho čtou, když stránka končí před touto definicí.
 *   Revize podle dřívější verze čte pár jako dřív a platí dál; koncept podle dřívější verze v období s takovým párem
 *   se obnoví ({@see J6RevisionRules}).
 *
 * Verze jsou kumulativní: každá obsahuje pravidla všech předchozích ({@see atLeast()}).
 */
final class J6SourceRules
{
    public const string KEY = 'source_rules';
    public const string BASE = 'base';
    public const string FUND_GIFTS = 'fund-gifts.v1';
    public const string CANCELLED_ALLOCATIONS = 'cancelled-allocations.v1';
    public const string REVERSED_PAIRS = 'reversed-pairs.v1';
    public const string LATEST = self::REVERSED_PAIRS;
    /** Podporované verze od nejstarší ({@see BASE} se do hlavičky nezapisuje). */
    public const array VERSIONS = [self::BASE, self::FUND_GIFTS, self::CANCELLED_ALLOCATIONS, self::REVERSED_PAIRS];

    /** Verze uložená v hlavičce stránkovaného snímku nebo v legacy snímku; bez klíče {@see BASE}. */
    public static function of(array $headerOrSnapshot): string
    {
        $rules = $headerOrSnapshot[self::KEY] ?? self::BASE;
        if (!in_array($rules, self::VERSIONS, true)) {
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
        return self::atLeast($rules, self::FUND_GIFTS);
    }

    /** Zrušená společná alokace v témže období je neutrální ({@see CANCELLED_ALLOCATIONS}). */
    public static function cancelledAllocations(string $rules): bool
    {
        return self::atLeast($rules, self::CANCELLED_ALLOCATIONS);
    }

    /** Zápis a jeho storno v témže období jsou neutrální ({@see REVERSED_PAIRS}). */
    public static function reversedPairs(string $rules): bool
    {
        return self::atLeast($rules, self::REVERSED_PAIRS);
    }

    /**
     * Zjištění legacy snímku bez řádků fondu, které tato cesta jen neumí posoudit (`fund_*_requires_paged`): členění
     * jim nechybí a Zjištění podkladů je neukáže.
     *
     * @param list<array{line_id:int, code:string}> $findings
     * @return list<array{line_id:int, code:string}>
     */
    public static function withoutUnsupportedFund(array $findings): array
    {
        return array_values(array_filter($findings, static fn (array $finding): bool => !str_starts_with($finding['code'], 'fund_')));
    }

    /** Obsahuje verze `$rules` pravidla verze `$version`? */
    public static function atLeast(string $rules, string $version): bool
    {
        $index = array_flip(self::VERSIONS);
        return $index[self::of([self::KEY => $rules])] >= $index[self::of([self::KEY => $version])];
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
