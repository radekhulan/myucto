<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxPagedAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAssessmentSource;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use PDO;

/**
 * Jediné pravidlo aktuálnosti stránkované revize J6 přes roky: revize je aktuální, jen když se nezměnily podklady
 * jejího období a aktuální je i každý dřívější rok, ze kterého čerpá zdroj, nebo který z téhož zdroje čerpal před ní.
 * Otisk podkladů revize dřívější roky nezahrnuje (u legacy revize ano, `funding_history` a `funding_reference_sources`
 * jsou součástí snímku), proto se ověřují zvlášť. Ptá se na ně kontrola uzávěrky, DPPO, krytí nákladů, modul účelových
 * zdrojů i nabídka zdrojů dalšího roku.
 *
 * Revize, která nečerpá nebo před kterou žádný zdroj není, se pozná z počtů v uloženém grafu a nic dalšího se kvůli ní
 * nečte. Podklady dřívějšího roku se čtou, jen když se z něj čerpá.
 * Kontroly více revizí v jednom požadavku si předávají `$memo` (období => stav), aby se podklady téhož roku četly jednou.
 *
 * @phpstan-type PriorYear array{period_id:int, starts_on:string, ends_on:string, entry_ids:list<int>, source_count:int}
 */
final readonly class J6RevisionCurrency
{
    /** Kolik zápisů zdroje pojmenuje nález; počet všech je v `source_count`. */
    private const int NAMED_ENTRIES = 5;

    public function __construct(
        private Connection $db,
        private NonprofitTaxPagedAssessmentRepository $assessments,
        private J6HistoricProviderFactory $historic,
        private J6CurrentSourceFingerprinter $fingerprinter,
        private J6RevisionRules $rules,
        private NonprofitTaxSnapshotManifestRepository $manifests,
        private J6LegalProfileMatch $legalProfiles,
        private NonprofitTaxAssessmentRepository $legacy,
        private NonprofitTaxSourceRepository $legacySources,
    ) {}

    /** Potvrzená revize odpovídá dnešním podkladům svého období i dřívějších let, ze kterých čerpá. */
    public function current(array $revision, bool $lock, array &$memo = []): bool
    {
        $state = $this->state($revision, $lock, $memo);
        return $state['exact'] && $state['stale'] === [];
    }

    /**
     * Smí z revize čerpat pozdější rok? Proti {@see current()} uznává i revizi s původním otiskem (#397) a převedenou
     * legacy revizi, pokud se jejich podklady nezměnily, a odmítne revizi, jejíž postavení poplatníka už nesouhlasí
     * s právním profilem jejího období (u legacy revize je profil součástí otisku snímku).
     */
    public function proven(array $revision, bool $lock, array &$memo = []): bool
    {
        $state = $this->state($revision, $lock, $memo);
        return $state['proven'] && $state['stale'] === [];
    }

    /**
     * Dřívější roky, kvůli kterým revize aktuální není: rok, ze kterého čerpá (nebo který z téhož zdroje čerpal před
     * ní), i rok, kvůli kterému není aktuální on. Podklady období samotné revize neověřuje.
     *
     * @return list<PriorYear> od nejstaršího
     */
    public function stalePriorYears(array $revision, bool $lock, array &$memo = []): array
    {
        $stale = [];
        foreach ($this->priorYears($revision, $lock) as $periodId => $year) {
            $latest = $this->assessments->latest((int) $revision['supplier_id'], $periodId, $lock);
            $usable = $latest !== null && $latest['status'] === 'confirmed' && $latest['graph_receipt'] instanceof J6AssessmentGraphReceipt;
            try {
                if ($usable && $this->proven($latest, $lock, $memo)) continue;
            } catch (NonprofitTaxAssessmentException | TaxReturnException) {
                // Podklady nebo právní profil dřívějšího roku dnes doložit nejde (stejně legacy historie financování).
                $usable = false;
            }
            $stale[$periodId] = $year;
            if ($usable) foreach ($memo[$periodId]['stale'] as $cause) $stale[$cause['period_id']] ??= $cause;
        }
        usort($stale, static fn (array $a, array $b): int => [$a['starts_on'], $a['period_id']] <=> [$b['starts_on'], $b['period_id']]);
        return $stale;
    }

    /** @return array{exact:bool, proven:bool, stale:list<PriorYear>} */
    private function state(array $revision, bool $lock, array &$memo): array
    {
        $periodId = (int) $revision['period_id'];
        if (isset($memo[$periodId])) return $memo[$periodId];
        $supplierId = (int) $revision['supplier_id'];
        if (!NonprofitDppoAssessmentSource::pagedOnly($revision)) {
            // Převedená revize nese podklady ve tvaru legacy snímku; doloží je jen on, i s dřívějšími roky a profilem.
            $row = $this->legacy->find($supplierId, (int) $revision['id']);
            $snapshot = $this->legacySources->snapshot($supplierId, $periodId, $lock, $this->legacySources->revisionRules($row, $lock));
            $same = hash_equals($row['input_hash'], $snapshot['input_hash']);
            return $memo[$periodId] = ['exact' => $same, 'proven' => $same, 'stale' => []];
        }
        $receipt = $this->receipt($revision);
        $stored = $receipt->snapshotInputHash;
        $fingerprint = $this->fingerprinter->fingerprint($supplierId, $periodId, $lock, rules: $this->rules->forRevision($revision, $lock));
        // Uložené podklady se čtou jen při neshodě; u revize s obsahovým otiskem vyjde znovu neshoda.
        $proven = (hash_equals($fingerprint->inputHash, $stored)
                || hash_equals($fingerprint->inputHash, $this->manifests->contentInputHash($supplierId, $receipt->snapshotManifestId, $lock)))
            && J6LegalProfileMatch::confirmedConflict($revision['decision_header'] ?? null,
                $this->legalProfiles->context($supplierId, $periodId, $lock)) === null;
        return $memo[$periodId] = ['exact' => $fingerprint->findingCount === 0 && hash_equals($fingerprint->inputHash, $stored),
            'proven' => $proven, 'stale' => $this->stalePriorYears($revision, $lock, $memo)];
    }

    /**
     * Dřívější roky, na kterých stojí čerpání revize, podle podkladů financování uložených při potvrzení.
     *
     * @return array<int,PriorYear> období => rok, vzestupně podle období (pořadí zámků)
     */
    private function priorYears(array $revision, bool $lock): array
    {
        $receipt = $this->receipt($revision);
        if ($receipt->counts['usage'] === 0 || $receipt->evidenceCounts['funding_reference'] === 0) return [];
        $providers = $this->historic->create($this->assessments->binding($revision), J6ReadMode::HISTORIC);
        $anchors = $members = [];
        foreach ($providers->calculation->pages('usage', 500) as $rows) {
            foreach ($rows as $row) {
                if ($row['drawdown_cents'] <= 0) continue;
                $anchors[$row['anchor']] = $members[$row['anchor']] = $members[$row['member_id']] = true;
            }
        }
        if ($members === []) return [];

        $periods = $this->periodsBefore((int) $revision['supplier_id'], (int) $revision['period_id'], $lock);
        $years = [];
        $add = static function (int $periodId) use (&$years, $periods): void {
            $years[$periodId] ??= ['period_id' => $periodId] + $periods[$periodId] + ['entry_ids' => [], 'source_count' => 0];
        };
        foreach ($providers->sources->fundingReferencePages(500) as $rows) {
            foreach ($rows as $row) {
                if (!isset($members[$row['id']])) continue;
                $periodId = self::periodOf($periods, (string) ($row['date'] ?? ''));
                $add($periodId);
                if (!isset($anchors[$row['id']])) continue;
                ++$years[$periodId]['source_count'];
                $entry = (int) ($row['entry_id'] ?? 0);
                if ($entry > 0 && count($years[$periodId]['entry_ids']) < self::NAMED_ENTRIES
                    && !in_array($entry, $years[$periodId]['entry_ids'], true)) $years[$periodId]['entry_ids'][] = $entry;
            }
        }
        if ($years === []) return [];
        // Rok, který z téhož zdroje čerpal dřív: jeho čerpání snížilo zbytek, se kterým tato revize počítá.
        foreach ($providers->sources->fundingHistoryPages(500) as $rows) {
            foreach ($rows as $row) {
                if ($row['drawdown_cents'] > 0 && (isset($members[$row['anchor']]) || isset($members[$row['member_id']]))
                    && isset($periods[$row['period_id']])) $add((int) $row['period_id']);
            }
        }
        ksort($years, SORT_NUMERIC);
        return $years;
    }

    /** @return array<int,array{starts_on:string,ends_on:string}> období končící před začátkem období revize */
    private function periodsBefore(int $supplierId, int $periodId, bool $lock): array
    {
        $bounds = $this->assessments->periodBounds($supplierId, $periodId, $lock);
        $stmt = $this->db->pdo()->prepare('SELECT id,starts_on,ends_on FROM accounting_periods WHERE supplier_id=? AND ends_on<? ORDER BY starts_on');
        $stmt->execute([$supplierId, $bounds['starts_on']]);
        $periods = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $periods[(int) $row['id']] = ['starts_on' => (string) $row['starts_on'], 'ends_on' => (string) $row['ends_on']];
        }
        return $periods;
    }

    /** Rok zdroje určuje datum jeho zápisu. */
    private static function periodOf(array $periods, string $date): int
    {
        foreach ($periods as $id => $period) if ($date >= $period['starts_on'] && $date <= $period['ends_on']) return $id;
        throw new \UnexpectedValueException('J6 funding source has no prior period.');
    }

    private function receipt(array $revision): J6AssessmentGraphReceipt
    {
        $receipt = $revision['graph_receipt'] ?? null;
        if (!$receipt instanceof J6AssessmentGraphReceipt) throw new \UnexpectedValueException('Paged J6 assessment graph is missing.');
        return $receipt;
    }
}
