<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\AccountRoleResolver;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Return\JournalTaxOrigin;
use MyInvoice\Service\Tax\Return\NonDeductibleCostsService;
use PDO;

final class NonprofitTaxSourceRepository
{
    /** Role řádků projekce společné alokace, které tvoří pool zdroje (viz neutralJointLineIds). */
    public const array JOINT_POOL_ROLES = ['source', 'compensation', 'cancellation_compensation'];

    public function __construct(
        private readonly Connection $db,
        private readonly AccountingFrameworkService $frameworks,
        private readonly JointAllocationReadRepository $joint,
        private readonly NonprofitTaxAssessmentRepository $assessments,
    ) {}

    public function period(int $supplierId, int $periodId, bool $currentRead = false): array
    {
        if ($currentRead) (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
        $stmt = $this->db->pdo()->prepare('SELECT id, fiscal_year, starts_on, ends_on, status FROM accounting_periods WHERE supplier_id = ? AND id = ?' . $this->lock($currentRead));
        $stmt->execute([$supplierId, $periodId]);
        $period = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$period) throw new NonprofitTaxAssessmentException('nonprofit_tax_period_not_found', 'Účetní období nebylo nalezeno.', 404);
        return $period;
    }

    private ?\MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules $revisionRules = null;

    /** Neutrální stornovaný pár; jedna instance i pro snímky minulých období (paměť zdrojů zrušených dávek). */
    private ?\MyInvoice\Service\Tax\Nonprofit\Snapshot\J6ReversedPairs $reversedPairs = null;

    /** Pravidla, ve kterých se ověřuje aktuálnost revize ({@see \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules::forRevision()}). */
    public function revisionRules(?array $revision, bool $currentRead = false): string
    {
        $this->revisionRules ??= \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules::create($this->db, $this->frameworks, $this->joint);
        return $this->revisionRules->forRevision($revision, $currentRead);
    }

    /** @param string $rules verze pravidel čtečky ({@see J6SourceRules}); potvrzená revize se ověřuje ve své verzi */
    public function snapshot(int $supplierId, int $periodId, bool $currentRead = false, string $rules = J6SourceRules::LATEST): array
    {
        $guard = new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db);
        return $guard->transaction(function () use ($guard, $supplierId, $periodId, $rules): array {
            $guard->lockPeriods($supplierId);
            $memo = [];
            return $this->buildSnapshot($supplierId, $periodId, true, $memo, $rules);
        });
    }

    /**
     * Odpovídají dnešní podklady období snímku legacy revize, bez historie financování a právního profilu? Dřívější
     * roky a profil posoudí volající ({@see \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6RevisionCurrency}):
     * otisk celého snímku by zneplatnil i změna roku, ze kterého revize nečerpá.
     *
     * @param array<string,mixed> $revision potvrzená revize s legacy snímkem
     */
    public function ownSourcesMatch(array $revision): bool
    {
        $guard = new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db);
        return $guard->transaction(function () use ($guard, $revision): bool {
            $guard->lockPeriods((int) $revision['supplier_id']);
            $memo = [];
            $current = $this->buildSnapshot((int) $revision['supplier_id'], (int) $revision['period_id'], true, $memo,
                $this->revisionRules($revision, true), false);
            $own = static fn (array $snapshot): string => NonprofitTaxRules::hash(array_diff_key($snapshot,
                array_flip(['input_hash', 'funding_history', 'funding_reference_sources', 'legal_profile', 'svj_module_proof'])));
            return hash_equals($own($revision['snapshot']), $own($current));
        });
    }

    private function buildSnapshot(int $supplierId, int $periodId, bool $currentRead, array &$memo, string $rules, bool $history = true): array
    {
        $memoKey = $periodId . '|' . $rules;
        if (isset($memo[$memoKey])) return $memo[$memoKey];
        $period = $this->period($supplierId, $periodId, $currentRead);
        $frameworks = $this->frameworks->forInterval($supplierId, $period['starts_on'], $period['ends_on'], $currentRead);
        if (array_values(array_unique($frameworks)) !== [AccountingFrameworkService::CZ_504]) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_framework_unsupported', 'Podklad pro neziskové organizace vyžaduje rámec 504 v celém období.');
        }
        unset($period['status']);
        $lock = $this->lock($currentRead);
        $ledger = $this->ledgerRows($supplierId, 'e.entry_date BETWEEN ? AND ?', [$period['starts_on'], $period['ends_on']], $currentRead);
        $byId = array_column($ledger, null, 'id');
        $dimensions = $this->dimensions($supplierId, array_keys($byId), $currentRead);
        $stmt = $this->db->pdo()->prepare('SELECT b.id FROM joint_allocation_batches b
            LEFT JOIN joint_allocation_cancellations c ON c.batch_id = b.id AND c.supplier_id = b.supplier_id
            WHERE b.supplier_id = ? AND b.journal_entry_id IS NOT NULL
                AND (b.target_date BETWEEN ? AND ? OR c.target_date BETWEEN ? AND ?) ORDER BY b.id' . $lock);
        $stmt->execute([$supplierId, $period['starts_on'], $period['ends_on'], $period['starts_on'], $period['ends_on']]);
        $joint = $projections = $attributions = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $batchId) {
            try {
                $projection = $this->joint->ledgerProjection($supplierId, (int) $batchId, $currentRead);
            } catch (\MyInvoice\Service\Accounting\Allocation\JointAllocationException $failure) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', $failure->getMessage(), 409);
            }
            $projections[(string) $batchId] = $projection;
        }
        $cancelled = self::cancelledJointBatchIds($projections, $byId, $dimensions, $rules);
        foreach ($projections as $projection) {
            foreach ($projection as $id => $line) {
                if (!isset($byId[$id])) continue;
                // Zdroj alokace zrušené v témže období se proti jejímu snímku neověřuje: dávka už nic nepřeúčtovává
                // a zdroj jde po zrušení opravit i odúčtovat.
                if ($line['role'] === 'source' && isset($cancelled[(int) $line['batch_id']])) continue;
                $actual = $byId[$id];
                self::assertJointLedgerLine($actual, $line);
                if (!in_array($line['role'], self::JOINT_POOL_ROLES, true)) {
                    if (isset($joint[$id])) throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', 'Řádek má více společných alokací.', 409);
                    $joint[$id] = $line;
                }
                if ($line['role'] !== 'source') $attributions[$id] = $projection[$line['source_line_id']];
            }
        }
        $neutral = self::neutralJointLineIds($projections, $byId, $cancelled);
        // Zápis a jeho storno v témže období (J6ReversedPairs) jsou neutrální stejně jako pool alokace.
        // Jen řádky podkladu: pár s původem v uzávěrce čtečka nečte.
        $neutral += J6SourceRules::reversedPairs($rules)
            ? array_intersect_key(($this->reversedPairs ??= new \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6ReversedPairs($this->db))
                ->neutralLineIds($supplierId, $period, null, null, $currentRead), $byId) : [];
        $sources = $findings = $references = [];
        $accountingResult = 0;
        foreach ($ledger as $line) {
            $id = (int) $line['id'];
            $kind = str_starts_with($line['account_code'], '6') ? 'revenue' : 'expense';
            $amount = self::cents($line['signed_amount']) * (($line['side'] === 'credit') === ($kind === 'revenue') ? 1 : -1);
            $accountingResult += $kind === 'revenue' ? $amount : -$amount;
            if (isset($neutral[$id])) continue;
            $axes = $joint[$id]['axes'] ?? ($dimensions[$id]['axes'] ?? []);
            $provenance = $joint[$id] ?? ($dimensions[$id] ?? []);
            $origin = $line;
            if (isset($attributions[$id])) {
                $sourceId = (int) $attributions[$id]['source_line_id'];
                $origin = $this->sourceOrigin($supplierId, $sourceId, $currentRead, $references);
                self::assertJointLedgerLine($references[$sourceId]['line'], $attributions[$id]);
            }
            foreach (['activity', 'activity_kind', 'tax_regime'] as $axis) {
                if (!isset($axes[$axis])) $findings[] = ['line_id' => $id, 'code' => 'missing_' . $axis];
            }
            if (isset($axes['activity']) && !in_array($axes['activity']['semantic_key'], ['main', 'economic'], true)) $findings[] = ['line_id' => $id, 'code' => 'invalid_activity'];
            if (isset($axes['tax_regime']) && !in_array($axes['tax_regime']['semantic_key'], ['subject', 'out_of_scope', 'exempt'], true)) $findings[] = ['line_id' => $id, 'code' => 'invalid_tax_regime'];
            if (!isset($joint[$id])) {
                foreach (['activity', 'activity_kind', 'tax_regime'] as $axis) {
                    if (($axes[$axis]['assignment_origin'] ?? 'unknown') === 'unknown') $findings[] = ['line_id' => $id, 'code' => 'unknown_' . $axis . '_origin'];
                }
                if (!empty($dimensions[$id]['splits'])) $findings[] = ['line_id' => $id, 'code' => 'joint_allocation_required'];
            } else {
                foreach ($axes as $axis => $value) {
                    $actual = $dimensions[$id]['axes'][$axis] ?? [];
                    if (($actual['value_id'] ?? null) !== $value['value_id'] || ($actual['type_id'] ?? null) !== $value['type_id']
                        || ($actual['assignment_origin'] ?? null) !== 'module'
                        || ($actual['assignment_origin_ref'] ?? null) !== 'allocation:' . $joint[$id]['batch_id']) {
                        $findings[] = ['line_id' => $id, 'code' => 'joint_dimensions_changed'];
                    }
                }
                if (!empty($dimensions[$id]['splits'])) $findings[] = ['line_id' => $id, 'code' => 'joint_dimensions_changed'];
            }
            $sources[] = ['id' => 'line:' . $id, 'line_id' => $id, 'entry_id' => (int) $line['entry_id'],
                'account_id' => (int) $line['account_id'], 'account_code' => $line['account_code'], 'date' => $line['entry_date'],
                'kind' => $kind, 'amount_cents' => $amount, 'activity' => $axes['activity']['semantic_key'] ?? null,
                'activity_kind_id' => isset($axes['activity_kind']) ? (int) $axes['activity_kind']['value_id'] : null,
                'tax_regime' => $axes['tax_regime']['semantic_key'] ?? null,
                'mandatory_non_deductible' => (bool) $line['mandatory_non_deductible'] || (bool) $origin['mandatory_non_deductible'], 'axes' => $axes, 'provenance' => $provenance,
                'origin' => ['type' => $origin['origin_type'], 'id' => $origin['origin_id'], 'line_id' => (int) $origin['id']]];
        }
        // Přijetí na fond a čerpání modulu fondů posuzuje jen stránkovaná cesta (rozhodnutí v roce přijetí
        // a jeho převzetí při čerpání); tato cesta je nezná, proto posouzení s nimi odmítne. Pravidla BASE
        // (posouzení potvrzená před nimi) je neznají vůbec.
        foreach (J6SourceRules::fundGifts($rules) ? $this->fundLines($supplierId, $period, $currentRead) : [] as $line) {
            $findings[] = ['line_id' => (int) $line['id'], 'code' => (bool) $line['is_release'] ? 'fund_release_requires_paged'
                : ($line['side'] === 'debit' && !(bool) $line['is_reversal'] ? 'fund_debit_requires_paged' : 'fund_receipt_requires_paged')];
        }
        [$historical, $fundingReferences] = $history
            ? $this->fundingHistory($supplierId, $periodId, $period['starts_on'], $period['ends_on'], $currentRead, $memo) : [[], []];
        $snapshot = ['supplier_id' => $supplierId, 'period' => $period, 'frameworks' => $frameworks,
            'ruleset' => NonprofitTaxRules::VERSION,
            'assessment_support' => ['automatic' => NonprofitTaxRules::supportsPeriod($period), 'documented_manual' => !NonprofitTaxRules::supportsPeriod($period),
                'automatic_from' => NonprofitTaxRules::AUTOMATIC_FROM, 'automatic_to' => NonprofitTaxRules::AUTOMATIC_TO],
            'sources' => $sources, 'findings' => $findings,
            'accounting_result_cents' => $accountingResult, 'ledger' => $ledger, 'dimensions' => $dimensions,
            'joint_projections' => $projections, 'source_references' => $references, 'neutral_line_ids' => array_keys($neutral),
            'funding_history' => $historical, 'funding_reference_sources' => $fundingReferences];
        $snapshot += (new \MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService($this->db))->assessmentContext($supplierId, $periodId, $currentRead);
        $snapshot = (new \MyInvoice\Service\Tax\Nonprofit\NonprofitSvjSourceFacts($this->db))->attach($supplierId, $snapshot);
        $snapshot = J6SourceRules::stamp($snapshot, $rules);
        $snapshot['input_hash'] = NonprofitTaxRules::hash($snapshot);
        return $memo[$memoKey] = $snapshot;
    }

    private function fundingHistory(int $supplierId, int $periodId, string $startsOn, string $endsOn, bool $currentRead, array &$memo): array
    {
        $history = $references = [];
        foreach ($this->assessments->effectiveOtherPeriods($supplierId, $periodId, $currentRead) as $revision) {
            if (\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAssessmentSource::pagedOnly($revision)) {
                // Stránkovaná revize nemá legacy snímek. Pozdější období historii financování
                // neovlivňuje; předchozí stránkované období legacy výpočet neumí doložit.
                $stmt = $this->db->pdo()->prepare('SELECT ends_on FROM accounting_periods WHERE supplier_id=? AND id=?');
                $stmt->execute([$supplierId, $revision['period_id']]);
                if ((string) $stmt->fetchColumn() >= $startsOn) continue;
                throw new NonprofitTaxAssessmentException('nonprofit_tax_paged_history_required',
                    'Předchozí období je posouzené ve stránkovaném formátu. Navazující posouzení potvrďte také stránkovanou cestou.', 409);
            }
            if ($revision['snapshot']['period']['ends_on'] >= $startsOn) continue;
            try {
                $priorSnapshot = $this->buildSnapshot($supplierId, $revision['period_id'], $currentRead, $memo, $this->revisionRules($revision, $currentRead));
                $current = hash_equals($revision['input_hash'], $priorSnapshot['input_hash']);
            } catch (NonprofitTaxAssessmentException) { $current = false; }
            $history[] = ['assessment_id' => $revision['id'], 'period_id' => $revision['period_id'], 'status' => $revision['status'],
                'input_hash' => $revision['input_hash'], 'current' => $current, 'usage' => $revision['result']['funding_usage'] ?? []];
            foreach (array_merge($revision['result']['rows'], array_values($revision['snapshot']['funding_reference_sources'] ?? [])) as $row) {
                if ($row['kind'] !== 'revenue' || ($row['date'] ?? '') > $endsOn
                    || !in_array($row['decision']['title'] ?? '', \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::FUNDING_SOURCE_TITLES, true)) continue;
                $references[$row['id']] = $row;
                $references[$row['id']]['reference_assessment_id'] = $revision['id'];
                $references[$row['id']]['reference_current'] = false;
                $references[$row['id']]['reference_context_current'] = $current && $revision['status'] === 'confirmed';
                unset($references[$row['id']]['reference_ledger']);
            }
        }
        foreach (array_chunk(array_column($references, 'line_id'), 500) as $ids) {
            $current = $this->ledgerRows($supplierId, 'l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids, $currentRead);
            foreach ($current as $line) {
                $id = 'line:' . $line['id'];
                $amount = self::cents($line['signed_amount']) * ($line['side'] === 'credit' ? 1 : -1);
                $references[$id]['reference_current'] = $references[$id]['reference_context_current'] && $amount === $references[$id]['amount_cents']
                    && (int) $line['account_id'] === $references[$id]['account_id'];
                $references[$id]['reference_ledger'] = $line;
            }
        }
        ksort($references, SORT_STRING);
        return [$history, $references];
    }

    private function sourceOrigin(int $supplierId, int $lineId, bool $currentRead, array &$references, array $seen = []): array
    {
        if (isset($seen[$lineId])) throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', 'Původ společné alokace obsahuje cyklus.', 409);
        if (isset($references[$lineId])) return $references[$lineId]['resolved'];
        $seen[$lineId] = true;
        $rows = $this->ledgerRows($supplierId, 'l.id = ?', [$lineId], $currentRead);
        if (count($rows) !== 1) throw self::jointLineMissing('Původní náklad společné alokace není dohledatelný.', [$lineId]);
        $line = $rows[0];
        $stmt = $this->db->pdo()->prepare('SELECT b.id FROM joint_allocation_batches b
            LEFT JOIN joint_allocation_cancellations c ON c.batch_id = b.id AND c.supplier_id = b.supplier_id
            WHERE b.supplier_id = ? AND (b.journal_entry_id = ? OR c.reversal_entry_id = ?)' . $this->lock($currentRead));
        $stmt->execute([$supplierId, $line['entry_id'], $line['entry_id']]);
        $batchIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($batchIds) > 1) throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', 'Původ nákladu není jednoznačný.', 409);
        $resolved = $line;
        $projection = null;
        if ($batchIds !== []) {
            $projection = $this->joint->ledgerProjection($supplierId, (int) $batchIds[0], $currentRead);
            if (!isset($projection[$lineId]) || $projection[$lineId]['role'] === 'source') throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', 'Původ řádku společné alokace není doložen.', 409);
            self::assertJointLedgerLine($line, $projection[$lineId]);
            $resolved = $this->sourceOrigin($supplierId, (int) $projection[$lineId]['source_line_id'], $currentRead, $references, $seen);
            self::assertJointLedgerLine($references[(int) $projection[$lineId]['source_line_id']]['line'], $projection[$projection[$lineId]['source_line_id']]);
            $resolved['mandatory_non_deductible'] = (bool) $resolved['mandatory_non_deductible'] || (bool) $line['mandatory_non_deductible'];
        }
        $references[$lineId] = ['line' => $line, 'projection' => $projection, 'resolved' => $resolved];
        return $resolved;
    }

    /**
     * Neutrální řádky společné alokace (SSOT pro starší i stránkovanou čtečku podkladů J6). Pool tvoří zdrojový
     * řádek a kompenzace všech dávek se stejným `source_line_id` (aplikace, její zrušení, nové provedení), ale jen
     * řádky v `$periodLines` (deník období, účty 5 a 6 bez 59). Pool s nulovým součtem je jen přeúčtování: částku,
     * původ i daňová fakta nesou cílové řádky, takže do podkladu nevstupuje. Kdyby se jeho řádky rozhodovaly,
     * nesymetrické rozhodnutí by náklad odečetlo dvakrát.
     *
     * Dávka zrušená v témže období ({@see cancelledJointBatchIds()}) do poolu zdroje nepatří a neutrální jsou všechny
     * její řádky alokačního zápisu i zrušení.
     *
     * @param iterable<array<int,array<string,mixed>>> $projections projekce dávek (JointAllocationReadRepository)
     * @param array<int,array<string,mixed>> $periodLines řádky deníku období podle id (`side`, `signed_amount`)
     * @param array<int,true> $cancelledBatchIds dávky zrušené v témže období podle {@see cancelledJointBatchIds()}
     * @return array<int,true>
     */
    public static function neutralJointLineIds(iterable $projections, array $periodLines, array $cancelledBatchIds): array
    {
        $pools = $neutral = [];
        foreach ($projections as $projection) foreach ($projection as $id => $line) {
            if (isset($cancelledBatchIds[(int) $line['batch_id']])) {
                if ($line['role'] !== 'source') $neutral[(int) $id] = true;
                continue;
            }
            if (!isset($periodLines[$id]) || !in_array($line['role'], self::JOINT_POOL_ROLES, true)) continue;
            $pools[(int) $line['source_line_id']][(int) $id] = $periodLines[$id];
        }
        foreach ($pools as $lines) {
            $sum = 0;
            foreach ($lines as $line) $sum += self::cents($line['signed_amount']) * ($line['side'] === 'debit' ? 1 : -1);
            if ($sum === 0) foreach (array_keys($lines) as $id) $neutral[$id] = true;
        }
        return $neutral;
    }

    /**
     * Společné alokace zrušené v témže období (od pravidel {@see J6SourceRules::CANCELLED_ALLOCATIONS}; SSOT pro starší
     * i stránkovanou čtečku). Zrušení zapíše ke každému řádku alokačního zápisu (kompenzace i cíle) zrcadlo se stejným
     * účtem a opačnou částkou. Jsou-li všechny řádky dávky i jejich zrcadla mezi řádky období a každá dvojice má stejné
     * členění pro J6 (činnost, druh, režim včetně rozpadu, {@see jointCell()}), vyrovnají se v téže buňce: dávka nic nepřeúčtovává a do podkladu
     * nevstupuje, ani zdroj se proti jejímu snímku neověřuje (po zrušení ho modul alokací dovolí opravit i odúčtovat).
     * Zrušení v dalším období (cíle v roce N, zrušení v N+1) se nevyrovná v žádném z nich: v roce N alokace platila
     * a zrušení je událostí roku N+1, obě období čtou řádky dávky jako dřív.
     *
     * @param iterable<array<int,array<string,mixed>>> $projections projekce dávek (JointAllocationReadRepository)
     * @param array<int,array<string,mixed>> $periodLines řádky deníku období podle id (stejný výběr jako {@see neutralJointLineIds()})
     * @param array<int,array{axes?:array<string,array<string,mixed>>,splits?:list<array<string,mixed>>}> $dimensions členění řádků podle id
     * @return array<int,true> id dávek
     */
    public static function cancelledJointBatchIds(iterable $projections, array $periodLines, array $dimensions, string $rules): array
    {
        if (!J6SourceRules::cancelledAllocations($rules)) return [];
        $out = $broken = [];
        foreach ($projections as $projection) foreach ($projection as $id => $line) {
            if ($line['role'] === 'source' || $line['status'] !== 'cancelled') continue;
            $batchId = (int) $line['batch_id'];
            $mirror = $line['mirrors_line_id'] ?? null;
            // Každý řádek dávky (i zrcadlo) musí být řádkem období; zrcadlo navíc ve stejné buňce jako jeho řádek.
            if (!isset($periodLines[$id]) || ($mirror !== null
                && self::jointCell($dimensions[(int) $id] ?? []) !== self::jointCell($dimensions[(int) $mirror] ?? []))) {
                $broken[$batchId] = true;
            }
            $out[$batchId] = true;
        }
        return array_diff_key($out, $broken);
    }

    /** Účet výnosů nebo nákladů, který čtečky J6 čtou (5 a 6 bez 59; stejný filtr jako {@see ledgerRows()}). */
    public static function taxAccount(string $code): bool
    {
        return (str_starts_with($code, '5') || str_starts_with($code, '6')) && !str_starts_with($code, '59');
    }

    /**
     * Buňka J6 řádku: hodnoty os činnost, druh a režim a rozpad členění podle podílů (kompenzace přebírá rozpad zdroje
     * a zrcadlo zrušení rozpad svého řádku). Dva řádky se vyrovnají, jen když se shodují v obojím. SSOT i pro neutrální
     * stornovaný pár ({@see \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6ReversedPairs}).
     */
    public static function jointCell(array $dimensions): string
    {
        $cell = [];
        foreach (['activity', 'activity_kind', 'tax_regime'] as $axis) {
            $cell[] = isset($dimensions['axes'][$axis]) ? $dimensions['axes'][$axis]['type_id'] . ':' . $dimensions['axes'][$axis]['value_id'] : '-';
        }
        $splits = [];
        foreach ($dimensions['splits'] ?? [] as $split) {
            $splits[] = (int) $split['dimension_type_id'] . ':' . (int) $split['dimension_value_id'] . ':' . bcadd((string) $split['share'], '0', 10);
        }
        sort($splits, SORT_STRING);
        return implode('|', $cell) . '#' . implode('|', $splits);
    }

    /**
     * Ověření řádku deníku proti projekci společné alokace (účet, strana a částka se znaménkem), SSOT pro obě čtečky
     * podkladů J6 i pojistku zdrojů alokací zrušených v jiném období (JointAllocationLegacyCancellationGuard).
     * Kontext chyby (`joint`) nese dávku a řádek; čitelné označení doplní {@see \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6JointChangeDetails}.
     */
    public static function assertJointLedgerLine(array $actual, array $projected): void
    {
        if (!self::jointLedgerLineMatches($actual, $projected)) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', 'Deník nesouhlasí s neměnnou společnou alokací.', 409,
                context: ['joint' => ['reason' => 'changed', 'batch_id' => (int) $projected['batch_id'], 'line_id' => (int) ($projected['line_id'] ?? $actual['id'] ?? 0),
                    'role' => (string) $projected['role']]]);
        }
    }

    /** @param array{account_id:int|string,side:string,signed_amount:string} $actual @param array<string,mixed> $projected */
    public static function jointLedgerLineMatches(array $actual, array $projected): bool
    {
        return (int) $actual['account_id'] === (int) $projected['account_id'] && $actual['side'] === $projected['side']
            && self::cents((string) $actual['signed_amount']) === (int) $projected['signed_amount_cents'];
    }

    /** Chybějící řádek společné alokace v deníku (smazaný, přepsaný nebo vyřazený filtrem definic účtů). @param list<int> $lineIds */
    public static function jointLineMissing(string $message, array $lineIds): NonprofitTaxAssessmentException
    {
        return new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', $message, 409,
            context: ['joint' => ['reason' => 'missing', 'line_id' => (int) ($lineIds[0] ?? 0), 'line_ids' => array_values(array_map('intval', $lineIds))]]);
    }

    /**
     * Řádky, které stránkovaná cesta čte jako přijetí na fond nebo zúčtování fondu (viz NonprofitTaxSnapshotBatchReader):
     * výnos 648 v zápisu s řádkem fondu (modul fondů i ruční zápis) a kredit fondu mimo systémové zápisy, vrácení
     * zúčtování (debet 648) a převody z třídy 9 (příděl 931/932, převod mezi fondy; složený zápis bez dvojic s dalším
     * debetem se za převod nepovažuje, stránkovaná cesta ho vrátí jako zjištění), případně debet fondu ve stornu
     * takového přijetí (i storno dvojice). Řádek s dvojicí (`pair_no`) se posuzuje podle protistrany své dvojice.
     * Výnos 648 se tu hledá šířeji než {@see \MyInvoice\Service\Tax\Nonprofit\NonprofitManualFundRelease} (řádek
     * fondu na kterékoli straně): nález jen přesměruje na stránkovanou cestu, která páruje přesným kritériem.
     *
     * @return list<array{id:int|string,is_release:int|string}>
     */
    private function fundLines(int $supplierId, array $period, bool $currentRead): array
    {
        $fund = AccountRoleResolver::fromConnection($this->db)
            ->forDate($supplierId, $period['starts_on'])->account('result.funds');
        $stmt = $this->db->pdo()->prepare(self::fundLinesSql($supplierId) . $this->lock($currentRead));
        $stmt->execute([$supplierId, $period['starts_on'], $period['ends_on'], $fund . '%', $fund . '%', $fund . '%', $fund . '%']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Poddotazy na storno (`reversed_by`, `journal_pair_reversals`) jsou omezené na firmu konstantou, ne korelací
     * `x.supplier_id=e.supplier_id`: MariaDB (`exists_to_in`) je převádí na materializaci a korelaci přitom vytáhne ven,
     * takže materializace procházela stornované zápisy (u `o` i s jejich řádky) všech firem.
     */
    private static function fundLinesSql(int $supplierId): string
    {
        return "SELECT l.id, a.account_code LIKE '648%' AS is_release, l.side,
                EXISTS (SELECT 1 FROM journal_entries ro WHERE ro.supplier_id={$supplierId} AND ro.reversed_by=e.id)
                    OR EXISTS (SELECT 1 FROM journal_pair_reversals rp WHERE rp.supplier_id={$supplierId} AND rp.reversal_entry_id=e.id) AS is_reversal
            FROM journal_entries e
            JOIN journal_entry_lines l ON l.supplier_id=e.supplier_id AND l.entry_id=e.id
            JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE e.supplier_id=? AND e.entry_date>=? AND e.entry_date<=? AND e.posted_at IS NOT NULL
              AND (a.account_code LIKE '648%' AND EXISTS (SELECT 1 FROM journal_entry_lines f
                      JOIN chart_of_accounts fa ON fa.supplier_id=f.supplier_id AND fa.id=f.account_id
                      WHERE f.supplier_id=e.supplier_id AND f.entry_id=e.id AND fa.account_code LIKE ?
                        AND (l.pair_no IS NULL OR f.pair_no=l.pair_no))
                OR a.account_code LIKE ? AND e.source_type NOT IN ('closing','profit_distribution','nonprofit_capital')
                  AND NOT " . \MyInvoice\Service\Tax\Nonprofit\NonprofitFundOpening::entrySql('e') . "
                  AND (l.side='credit' AND (NOT EXISTS (SELECT 1 FROM journal_entry_lines r
                      JOIN chart_of_accounts ra ON ra.supplier_id=r.supplier_id AND ra.id=r.account_id
                      WHERE r.supplier_id=e.supplier_id AND r.entry_id=e.id AND r.side='debit' AND (l.pair_no IS NULL OR r.pair_no=l.pair_no)
                        AND (ra.account_code LIKE '648%' OR ra.account_code LIKE '9%'))
                    OR l.pair_no IS NULL AND EXISTS (SELECT 1 FROM journal_entry_lines r
                      JOIN chart_of_accounts ra ON ra.supplier_id=r.supplier_id AND ra.id=r.account_id
                      WHERE r.supplier_id=e.supplier_id AND r.entry_id=e.id AND r.side='debit'
                        AND ra.account_code NOT LIKE '648%' AND ra.account_code NOT LIKE '9%'))
                    OR l.side='debit' AND EXISTS (SELECT 1 FROM journal_entries o
                      JOIN journal_entry_lines ol ON ol.supplier_id=o.supplier_id AND ol.entry_id=o.id AND ol.side='credit'
                      JOIN chart_of_accounts oa ON oa.supplier_id=ol.supplier_id AND oa.id=ol.account_id
                      WHERE o.supplier_id={$supplierId} AND o.reversed_by IS NOT NULL AND o.reversed_by=e.id AND oa.account_code LIKE ?
                        AND NOT EXISTS (SELECT 1 FROM journal_entry_lines od
                          JOIN chart_of_accounts oda ON oda.supplier_id=od.supplier_id AND oda.id=od.account_id
                          WHERE od.supplier_id=o.supplier_id AND od.entry_id=o.id AND od.side='debit'
                            AND (ol.pair_no IS NULL OR od.pair_no=ol.pair_no)
                            AND (oda.account_code LIKE '648%' OR oda.account_code LIKE '9%')))
                    OR l.side='debit' AND e.reversed_by IS NULL
                      AND NOT EXISTS (SELECT 1 FROM journal_entries o WHERE o.supplier_id={$supplierId} AND o.reversed_by IS NOT NULL AND o.reversed_by=e.id)
                      AND NOT EXISTS (SELECT 1 FROM journal_pair_reversals pr WHERE pr.supplier_id={$supplierId}
                          AND pr.reversal_entry_id=e.id AND pr.reversal_pair_no=l.pair_no)
                      AND EXISTS (SELECT 1 FROM journal_entry_lines c
                          JOIN chart_of_accounts ca ON ca.supplier_id=c.supplier_id AND ca.id=c.account_id
                          WHERE c.supplier_id=e.supplier_id AND c.entry_id=e.id AND c.side='credit' AND (l.pair_no IS NULL OR c.pair_no=l.pair_no)
                            AND ca.account_code NOT LIKE '648%' AND ca.account_code NOT LIKE '9%')
                    OR l.side='debit' AND EXISTS (SELECT 1 FROM journal_pair_reversals pr
                      JOIN journal_entry_lines pl ON pl.supplier_id=pr.supplier_id AND pl.entry_id=pr.entry_id AND pl.pair_no=pr.pair_no AND pl.side='credit'
                      JOIN chart_of_accounts pa ON pa.supplier_id=pl.supplier_id AND pa.id=pl.account_id
                      WHERE pr.supplier_id={$supplierId} AND pr.reversal_entry_id=e.id AND pr.reversal_pair_no=l.pair_no AND pa.account_code LIKE ?)))
            ORDER BY l.id";
    }

    private function ledgerRows(int $supplierId, string $filter, array $params, bool $currentRead): array
    {
        $stmt = $this->db->pdo()->prepare('WITH RECURSIVE ' . JournalTaxOrigin::cte($supplierId, $currentRead) . '
            SELECT l.id, l.entry_id, l.account_id, l.side, l.signed_amount, l.amount_foreign, l.currency_code, l.fx_rate,
                e.entry_date, e.source_type, e.source_id, e.reversed_by, a.account_code, a.account_type, a.tax_deductibility,
                ' . JournalTaxOrigin::sourceTypeSql() . ' AS origin_type, ' . JournalTaxOrigin::sourceIdSql() . ' AS origin_id,
                ' . NonDeductibleCostsService::predicate() . ' AS mandatory_non_deductible
            FROM journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
            ' . AccountDefinitionRepository::journalJoin($supplierId, $currentRead) . '
            ' . JournalTaxOrigin::join() . '
            LEFT JOIN purchase_invoices pi ON ' . JournalTaxOrigin::sourceTypeSql() . " = 'purchase_invoice'
                AND pi.id = " . JournalTaxOrigin::sourceIdSql() . ' AND pi.supplier_id = e.supplier_id
            WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL AND ' . $filter . '
                AND ' . JournalTaxOrigin::includedSql() . " AND (a.account_code LIKE '5%' OR a.account_code LIKE '6%')
                AND a.account_code NOT LIKE '59%' ORDER BY l.id" . $this->lock($currentRead));
        $stmt->execute([$supplierId, ...$params, ClosingSourceId::STOCK_SLOT_BASE]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function dimensions(int $supplierId, array $ids, bool $currentRead): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            foreach (['journal_entry_line_dimensions' => false, 'journal_entry_line_dimension_splits' => true] as $table => $split) {
                $stmt = $this->db->pdo()->prepare("SELECT d.*, t.system_key, v.semantic_key, v.code, v.name
                    FROM {$table} d JOIN dimension_types t ON t.id = d.dimension_type_id AND t.supplier_id = d.supplier_id
                    JOIN dimension_values v ON v.id = d.dimension_value_id AND v.supplier_id = d.supplier_id AND v.type_id = t.id
                    WHERE d.supplier_id = ? AND d.line_id IN ({$marks}) AND t.system_key IN ('activity','activity_kind','tax_regime')
                    ORDER BY d.line_id, d.dimension_type_id, d.dimension_value_id" . $this->lock($currentRead));
                $stmt->execute([$supplierId, ...$chunk]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $axis = ['type_id' => (int) $row['dimension_type_id'], 'value_id' => (int) $row['dimension_value_id'],
                        'semantic_key' => $row['semantic_key'], 'code' => $row['code'], 'name' => $row['name'],
                        'assignment_origin' => $row['assignment_origin'], 'assignment_origin_ref' => $row['assignment_origin_ref']];
                    if ($split) $out[(int) $row['line_id']]['splits'][] = $row;
                    else $out[(int) $row['line_id']]['axes'][$row['system_key']] = $axis;
                }
            }
        }
        return $out;
    }

    private function lock(bool $currentRead): string
    {
        if ($currentRead && !$this->db->pdo()->inTransaction()) throw new \LogicException('Current tax source reads require a transaction.');
        return $currentRead ? ' FOR UPDATE' : '';
    }

    private static function cents(string $amount): int
    {
        $value = bcmul($amount, '100', 0);
        if (bccomp($value, (string) PHP_INT_MAX) > 0 || bccomp($value, (string) PHP_INT_MIN) < 0) NonprofitTaxRules::invalid('Částka překračuje podporovaný rozsah.');
        return (int) $value;
    }
}
