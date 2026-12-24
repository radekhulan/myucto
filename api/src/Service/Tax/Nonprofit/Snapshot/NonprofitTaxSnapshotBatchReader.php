<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Snapshot;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\JointAllocationReadRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitFundOpening;
use MyInvoice\Service\Tax\Nonprofit\NonprofitManualFundRelease;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Nonprofit\SourceFacts\NonprofitTaxSourceFactRegistry;
use PDO;

final class NonprofitTaxSnapshotBatchReader
{
    /** Dávka nebo její zrušení k datu v období. */
    private const POOL_DATES = '((b.target_date>=? AND b.target_date<=?) OR (c.target_date>=? AND c.target_date<=?))';

    /** Zdroje zrušených dávek z neměnného snímku ({@see cancelledBatchSources()} a neutrální stornovaný pár). */
    private ?J6CancelledBatchSources $cancelledSources = null;
    /** Neutrální stornovaný pár; jedna instance po dobu života čtečky. */
    private ?J6ReversedPairs $reversedPairs = null;

    public function __construct(
        private readonly Connection $db,
        private readonly AccountingFrameworkService $frameworks,
        private readonly JointAllocationReadRepository $joint,
        private readonly NonprofitTaxSourceFactRegistry $facts,
    ) {}

    /** @param string $rules verze pravidel čtečky ({@see J6SourceRules}); potvrzené posouzení se ověřuje ve své verzi */
    public function header(int $supplierId, int $periodId, bool $currentRead, string $rules = J6SourceRules::LATEST): SnapshotHeaderV2
    {
        $period = $this->period($supplierId, $periodId, $currentRead);
        $frameworks = $this->frameworks->forInterval($supplierId, $period['starts_on'], $period['ends_on'], $currentRead);
        if (array_values(array_unique($frameworks)) !== [AccountingFrameworkService::CZ_504]) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_framework_unsupported', 'Podklad pro neziskové organizace vyžaduje rámec 504 v celém období.');
        }
        unset($period['status']);
        return new SnapshotHeaderV2(J6SourceRules::stamp([
            'schema' => SnapshotHeaderV2::SCHEMA,
            'scope' => 'current-period-source',
            'supplier_id' => $supplierId,
            'period_id' => $periodId,
            'period' => $period,
            'frameworks' => $frameworks,
            'ruleset' => NonprofitTaxRules::VERSION,
            'funding_history_mode' => 'paged_assessment_graph_v1',
            'source_fact_schemas' => $this->facts->schemas(),
        ], $rules));
    }

    private const int HEAD_BATCH = 200;
    private const string LINE_COLUMNS = 'l.id,l.entry_id,l.line_no,l.account_id,l.side,l.signed_amount,l.amount_foreign,l.currency_code,l.fx_rate,
        e.period_id,e.entry_date,e.source_type,e.source_id,e.reversed_by,l.pair_no';

    /**
     * Řádky deníku období v pořadí (entry_date, entry_id, line_id) keyset stránkováním
     * přímo nad deníkem: hlavičky přes idx_je_supplier_entry_date, řádky jen vybraných
     * dokladů přes idx_jel_supplier_entry. Žádná pomocná kopie deníku.
     *
     * @return list<array<string,mixed>>
     */
    private function scanLines(int $supplierId, int $periodId, array $period, ?SnapshotCursor $after, int $take, bool $currentRead): array
    {
        $pdo = $this->db->pdo();
        $lock = $this->lock($currentRead);
        $endsBefore = (new \DateTimeImmutable($period['ends_on']))->modify('+1 day')->format('Y-m-d');
        $scanned = [];
        if ($after !== null) {
            // Dokončení rozpracovaného dokladu z předchozí stránky: řádky po indexu zápisu (nese i id pro řazení), ne
            // rozsahem id přes zbytek řádků firmy.
            $stmt = $pdo->prepare('SELECT STRAIGHT_JOIN ' . self::LINE_COLUMNS . '
                FROM journal_entries e FORCE INDEX (uq_je_supplier_id) JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.supplier_id=e.supplier_id AND l.entry_id=e.id
                WHERE e.supplier_id=? AND e.id=? AND e.period_id=? AND e.entry_date=? AND e.posted_at IS NOT NULL AND l.id>?
                ORDER BY l.id LIMIT ' . $take . $lock);
            $stmt->execute([$supplierId, $after->entryId, $periodId, $after->entryDate, $after->lineId]);
            $scanned = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $afterDate = $after?->entryDate;
        $afterEntry = $after?->entryId;
        while (count($scanned) < $take) {
            $params = [$supplierId, $period['starts_on'], $endsBefore, $periodId];
            $keyset = '';
            if ($afterDate !== null) {
                $keyset = ' AND (e.entry_date>? OR (e.entry_date=? AND e.id>?))';
                array_push($params, $afterDate, $afterDate, $afterEntry);
            }
            $heads = $pdo->prepare('SELECT e.id,e.entry_date FROM journal_entries e FORCE INDEX (idx_je_supplier_entry_date)
                WHERE e.supplier_id=? AND e.entry_date>=? AND e.entry_date<? AND e.period_id=? AND e.posted_at IS NOT NULL' . $keyset . '
                ORDER BY e.entry_date,e.id LIMIT ' . self::HEAD_BATCH . $lock);
            $heads->execute($params);
            $entries = $heads->fetchAll(PDO::FETCH_ASSOC);
            if ($entries === []) break;
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $entries);
            $lines = $pdo->prepare('SELECT STRAIGHT_JOIN ' . self::LINE_COLUMNS . '
                FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry)
                JOIN journal_entries e FORCE INDEX (uq_je_supplier_id) ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
                WHERE l.supplier_id=? AND l.entry_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                  AND e.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                ORDER BY e.entry_date,l.entry_id,l.id LIMIT ' . ($take - count($scanned)) . $lock);
            $lines->execute([$supplierId, ...$ids, ...$ids]);
            foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $row) $scanned[] = $row;
            $last = $entries[array_key_last($entries)];
            $afterDate = $last['entry_date'];
            $afterEntry = (int) $last['id'];
            if (count($entries) < self::HEAD_BATCH) break;
        }
        return $scanned;
    }

    public function page(int $supplierId, int $periodId, ?SnapshotCursor $after = null, int $limit = 500, bool $currentRead = false,
        string $rules = J6SourceRules::LATEST): SnapshotPageV2
    {
        $fundGifts = J6SourceRules::fundGifts($rules);
        if ($limit < 1 || $limit > 500) throw new \InvalidArgumentException('Snapshot page limit must be between 1 and 500.');
        $period = $this->period($supplierId, $periodId, $currentRead);
        if ($after !== null && ($after->entryDate < $period['starts_on'] || $after->entryDate > $period['ends_on'])) {
            throw new \InvalidArgumentException('Snapshot cursor does not belong to the requested period.');
        }
        $scanned = $this->scanLines($supplierId, $periodId, $period, $after, $limit + 1, $currentRead);
        $hasMore = count($scanned) > $limit;
        if ($hasMore) array_pop($scanned);
        if ($scanned === []) return new SnapshotPageV2([], [], null, null, null, 0);
        $firstCursor = $this->cursor($scanned[0]);
        $lastCursor = $this->cursor($scanned[array_key_last($scanned)]);
        $nextCursor = $hasMore ? $lastCursor : null;
        $accounts = $this->accounts($supplierId, $scanned, $currentRead);
        foreach ($scanned as &$row) {
            $account = $accounts[(int) $row['account_id']] ?? null;
            if ($account === null) throw new NonprofitTaxAssessmentException('nonprofit_tax_account_changed', 'Účet zdrojového řádku není dohledatelný.', 409);
            $row += $account;
        }
        unset($row);
        // Pravidla BASE přijetí na fond ani vazbu zúčtování fondu neznají (podklady posouzení potvrzených před nimi).
        $fundEntries = $fundGifts ? $this->fundEntries($supplierId, $scanned, $after, $hasMore, $currentRead) : [];
        $fundEntryIds = array_keys(array_filter($fundEntries, static fn (array $entry): bool => isset($entry['fund'])));
        $reversals = $this->reversals($supplierId, $fundEntryIds, $currentRead);
        $pairReversals = $fundEntryIds === [] ? [] : $this->pairReversedReceipts($supplierId, self::fundAccount(), $fundEntryIds, $currentRead);
        $fund = self::fundAccount();
        // Otevření účtů (počáteční stav i ruční zápis s 961 k prvnímu dni období) jen převádí zůstatky: řádky fondu
        // v něm nejsou přijetím, úbytkem ani nejednoznačným složeným zápisem (NonprofitFundOpening).
        $opening = static fn (array $row): bool => NonprofitFundOpening::isOpening($row['source_type'], $row['entry_date'], $period['starts_on'],
            $fundEntries[(int) $row['entry_id']]['opening_balance'] ?? false, $fundEntries[(int) $row['entry_id']]['profit_loss'] ?? false);
        // Složený zápis bez dvojic, kde kredit fondu stojí proti debetu 648 nebo třídy 9 i jinému debetu, nejde
        // jednoznačně rozdělit na přijetí a převod: nic se nehádá, zápis se musí stornovat a zaúčtovat znovu rozdělený
        // nebo s očíslovanými dvojicemi. Stornovaný zápis už nic nepřináší a jeho storno (smíšený úbytek v zrcadle vypadá
        // jako nejednoznačný kredit) jen ruší původní pohyby, proto zjištění nemá ani jeden.
        $fundFindings = [];
        foreach ($fundGifts ? $scanned : [] as $row) {
            if ($row['side'] === 'credit' && $row['reversed_by'] === null && !isset($reversals[(int) $row['entry_id']]) && str_starts_with($row['account_code'], $fund)
                && !in_array($row['source_type'], self::NON_RECEIPT_ORIGINS, true) && !$opening($row)
                && self::ambiguousCredit($fundEntries[(int) $row['entry_id']] ?? [], $row['pair_no'])) {
                $fundFindings[] = ['line_id' => (int) $row['id'], 'code' => 'fund_entry_ambiguous'];
            }
        }
        $fundRows = !$fundGifts ? [] : array_values(array_filter($scanned, static fn (array $row): bool => str_starts_with($row['account_code'], $fund)
            && !$opening($row)
            && !($row['side'] === 'credit' && self::creditIsTransfer($fundEntries[(int) $row['entry_id']] ?? [], $row['pair_no']))));
        $taxRows = array_values(array_filter($scanned, static fn (array $row): bool => NonprofitTaxSourceRepository::taxAccount($row['account_code'])));
        // Původ zápisů výnosů, nákladů i řádků fondu jedním průchodem řetězcem storen.
        $origins = $taxRows === [] && $fundRows === [] ? [] : $this->journalOrigins($supplierId, array_merge($taxRows, $fundRows), $currentRead);
        // Úbytek fondu proti jinému účtu než 648 a třídě 9 mimo storno a systémové zápisy (např. vrácení daru D911/C221)
        // se nehádá jako záporné přijetí: je řádkem `fund_decrease`, o kterém se rozhoduje (dar poskytnutý z fondu,
        // vrácení přijatého daru s odkazem na přijetí, jiné použití). Oprava chybného přijetí je jeho storno.
        $decreases = [];
        foreach ($fundRows as $row) {
            $entryId = (int) $row['entry_id'];
            if ($row['side'] !== 'debit' || $row['reversed_by'] !== null || isset($reversals[$entryId])
                || array_key_exists((int) $row['id'], $pairReversals)
                || in_array($origins[$entryId]['source_type'], self::NON_RECEIPT_ORIGINS, true)) continue;
            $paired = $row['pair_no'] !== null && isset($fundEntries[$entryId]['pairs'][(int) $row['pair_no']]);
            $scope = $paired ? $fundEntries[$entryId]['pairs'][(int) $row['pair_no']] : ($fundEntries[$entryId] ?? []);
            if (!($scope['other_credit'] ?? false)) continue;
            // Zápis bez dvojic s debetem fondu proti 648 nebo třídě 9 i jinému kreditu (čerpání spolu s úhradou) nejde
            // rozdělit: zjištění jako u složeného přijetí, ne „vrácení daru“.
            $mixed = !$paired && (($scope['release']['credit'] ?? false) || isset($scope['fund']['credit']) || ($scope['equity_credit'] ?? false));
            if ($mixed) $fundFindings[] = ['line_id' => (int) $row['id'], 'code' => 'fund_entry_ambiguous'];
            else $decreases[(int) $row['id']] = true;
        }
        $receipts = $this->receiptRows($supplierId, array_values(array_filter($fundRows,
            static fn (array $row): bool => !isset($decreases[(int) $row['id']]))), $origins, $reversals, $pairReversals, $period['starts_on'], $currentRead);
        foreach ($fundRows as $row) {
            if (!isset($decreases[(int) $row['id']])) continue;
            $origin = $origins[(int) $row['entry_id']];
            $receipts[] = ['id' => 'line:' . $row['id'], 'line_id' => (int) $row['id'], 'entry_id' => (int) $row['entry_id'], 'line_no' => (int) $row['line_no'],
                'account_id' => (int) $row['account_id'], 'account_code' => $row['account_code'], 'date' => $row['entry_date'],
                'kind' => 'fund_decrease', 'amount_cents' => self::cents($row['signed_amount']),
                'activity' => null, 'activity_kind_id' => null, 'tax_regime' => null, 'mandatory_non_deductible' => false,
                'neutral' => false, 'axes' => [], 'provenance' => [],
                'origin' => ['type' => $origin['source_type'], 'id' => $origin['source_id'], 'line_id' => (int) $row['id']],
                'source_type' => $row['source_type'], 'source_id' => $row['source_id'] === null ? null : (int) $row['source_id'],
                'allocation' => null, 'module_facts' => []];
        }
        if ($taxRows === []) return $this->finishPage($supplierId, $receipts, [], $firstCursor, $lastCursor, $nextCursor, count($scanned), $currentRead, $fundFindings);
        $rows = [];
        foreach ($taxRows as $raw) {
            $origin = $origins[(int) $raw['entry_id']];
            if ($origin['source_type'] === 'closing' && ($origin['source_id'] === null || $origin['source_id'] < ClosingSourceId::STOCK_SLOT_BASE)) continue;
            $raw['origin_type'] = $origin['source_type'];
            $raw['origin_id'] = $origin['source_id'];
            $rows[(int) $raw['id']] = $raw;
        }
        if ($rows === []) return $this->finishPage($supplierId, $receipts, [], $firstCursor, $lastCursor, $nextCursor, count($scanned), $currentRead, $fundFindings);
        $this->applyAccountDefinitions($supplierId, $rows, $currentRead, $rules);
        if ($rows === []) return $this->finishPage($supplierId, $receipts, [], $firstCursor, $lastCursor, $nextCursor, count($scanned), $currentRead, $fundFindings);
        // Zápis a jeho storno v témže období (J6ReversedPairs) jsou neutrální. Kandidáti jsou jen zápisy stránky, které
        // jsou stornované nebo stornem (rodič z journalOrigins); bez storna na stránce se čtou jen vazby stornovaných dvojic. O páru se
        // rozhoduje podle obou celých zápisů, i když druhý leží na jiné stránce, takže výsledek nezávisí na hranici stránky.
        // Řádek zúčtování fondu (648) neutrální být nemůže, kandidáta nezakládá: storna zápisů fondu jsou častá a jejich
        // řádky by se jinak četly zbytečně. Ostatní pojistky rozhodují nad celým párem, ne podle řádků stránky.
        $pairOriginals = $pairEntries = [];
        foreach ($rows as $row) {
            if (NonprofitManualFundRelease::fundOrRelease($row['account_code'], $fund)) continue;
            $entryId = (int) $row['entry_id'];
            if ($row['pair_no'] !== null) $pairEntries[$entryId] = $entryId;
            if ($row['reversed_by'] !== null) $pairOriginals[$entryId] = $entryId;
            $parent = $origins[$entryId]['parent_id'];
            if ($parent !== null) $pairOriginals[$parent] = $parent;
        }
        $pairs = J6SourceRules::reversedPairs($rules) && ($pairOriginals !== [] || $pairEntries !== [])
            ? ($this->reversedPairs ??= new J6ReversedPairs($this->db, $this->cancelledSources ??= new J6CancelledBatchSources($this->db)))->neutralLineIds($supplierId, $period, array_values($pairOriginals), array_values($pairEntries), $currentRead) : [];
        $rows = array_diff_key($rows, $pairs);
        if ($rows === []) return $this->finishPage($supplierId, $receipts, [], $firstCursor, $lastCursor, $nextCursor, count($scanned), $currentRead, $fundFindings);
        $dimensions = $this->dimensions($supplierId, array_keys($rows), $currentRead);
        $batchIds = $this->pageBatchIds($supplierId, $rows, $period, $currentRead);
        $projections = $this->projections($supplierId, $batchIds, $currentRead);
        $carrier = $this->carrierMap($projections);
        // Řádky alokace zrušené v témže období (NonprofitTaxSourceRepository::cancelledJointBatchIds) jsou neutrální: jejich
        // původ se nedohledává (zdroj mohl být po zrušení opraven nebo odúčtován).
        $cancelled = $this->cancelledBatchIds($supplierId, $period, $projections, $currentRead, $rules);
        $live = array_filter($rows, static fn (array $row, int $id): bool => !isset($cancelled[(int) ($carrier[$id]['batch_id'] ?? 0)])
            || $carrier[$id]['role'] === 'source', ARRAY_FILTER_USE_BOTH);
        $ultimateIds = $this->ultimateSourceIds($supplierId, $live, $carrier, $projections, $currentRead);
        $originLines = $this->ledgerLinesByIds($supplierId, array_values(array_unique($ultimateIds)), $currentRead, rules: $rules);
        $allTaxRows = $live + $originLines;
        $purchaseDeductibility = $this->purchaseDeductibility($supplierId, $allTaxRows, $currentRead);
        $neutral = $this->neutralLines($supplierId, $period, $rows, $projections, $currentRead, $rules, $cancelled);
        $releases = !$fundGifts ? [] : $this->fundReleases($supplierId, array_filter($live,
            static fn (array $row): bool => str_starts_with($row['account_code'], '6')), $fundEntries, $reversals, $pairReversals, $period['starts_on'], $currentRead);
        // Řádky dávky zrušené v témže období jsou neutrální a nemají konečný zdroj (ultimateSourceIds jen z $live).
        $fundAllocations = !$fundGifts ? [] : $this->jointFundReleaseLines($supplierId, $live, $carrier, $ultimateIds, $currentRead);
        $out = [];
        $findings = $fundFindings;
        foreach ($rows as $id => $row) {
            $projection = $carrier[$id] ?? null;
            // Zdroj se proti snímku dávky zrušené v témže období neověřuje (jako ve starší čtečce); aktivní dávku zdroje ověří pool.
            if ($projection !== null && !($projection['role'] === 'source' && isset($cancelled[(int) $projection['batch_id']]))) {
                NonprofitTaxSourceRepository::assertJointLedgerLine($row, $projection);
            }
            // Alokace zúčtování fondu do podkladu nevstupuje, zdroj zůstává zúčtováním fondu (jointFundReleaseLines).
            if (($fundAllocations[$id] ?? null) === false) continue;
            // Neutrální pool alokace do podkladu nevstupuje (NonprofitTaxSourceRepository::neutralJointLineIds).
            if (isset($neutral[$id]) && !isset($fundAllocations[$id])) continue;
            $kind = str_starts_with($row['account_code'], '6') ? 'revenue' : 'expense';
            $amount = self::cents($row['signed_amount']) * (($row['side'] === 'credit') === ($kind === 'revenue') ? 1 : -1);
            // Členění z alokace nese jen cíl (a jeho zrušení). Zdroj a kompenzace mimo neutrální pool se čtou jako běžné
            // řádky s vlastními dimenzemi, které kompenzace přebírá ze zdroje (stejně jako starší čtečka). Bez projekce
            // v `allocation` a `provenance`, protože stránka zdroje dávku zná jen někdy a obě pole vstupují do otisku.
            $target = $projection !== null && !in_array($projection['role'], NonprofitTaxSourceRepository::JOINT_POOL_ROLES, true);
            $axes = $target ? ($projection['axes'] ?? []) : ($dimensions[$id]['axes'] ?? []);
            $provenance = $target ? $projection : ($dimensions[$id] ?? []);
            $ultimateId = $ultimateIds[$id];
            $ultimate = $originLines[$ultimateId] ?? $row;
            $mandatory = $this->mandatoryNonDeductible($row, $purchaseDeductibility)
                || $this->mandatoryNonDeductible($ultimate, $purchaseDeductibility);
            foreach (['activity', 'activity_kind', 'tax_regime'] as $axis) {
                if (!isset($axes[$axis])) $findings[] = ['line_id' => $id, 'code' => 'missing_' . $axis];
            }
            if (isset($axes['activity']) && !in_array($axes['activity']['semantic_key'], ['main', 'economic'], true)) $findings[] = ['line_id' => $id, 'code' => 'invalid_activity'];
            if (isset($axes['tax_regime']) && !in_array($axes['tax_regime']['semantic_key'], ['subject', 'out_of_scope', 'exempt'], true)) $findings[] = ['line_id' => $id, 'code' => 'invalid_tax_regime'];
            if (!$target) {
                foreach (['activity', 'activity_kind', 'tax_regime'] as $axis) {
                    if (($axes[$axis]['assignment_origin'] ?? 'unknown') === 'unknown') $findings[] = ['line_id' => $id, 'code' => 'unknown_' . $axis . '_origin'];
                }
                if (!empty($dimensions[$id]['splits'])) $findings[] = ['line_id' => $id, 'code' => 'joint_allocation_required'];
            } else {
                $projectionChanged = !empty($dimensions[$id]['splits']);
                foreach ($axes as $axis => $value) {
                    $actual = $dimensions[$id]['axes'][$axis] ?? [];
                    if (($actual['value_id'] ?? null) !== $value['value_id'] || ($actual['type_id'] ?? null) !== $value['type_id']
                        || ($actual['assignment_origin'] ?? null) !== 'module'
                        || ($actual['assignment_origin_ref'] ?? null) !== 'allocation:' . $projection['batch_id']) {
                        $projectionChanged = true;
                    }
                }
                if ($projectionChanged) $findings[] = ['line_id' => $id, 'code' => 'joint_dimensions_changed'];
            }
            // `neutral` zůstává ve tvaru řádku (vždy false), aby se nezměnil otisk podkladů bez alokace.
            $out[] = ['id' => 'line:' . $id, 'line_id' => $id, 'entry_id' => (int) $row['entry_id'], 'line_no' => (int) $row['line_no'],
                'account_id' => (int) $row['account_id'], 'account_code' => $row['account_code'], 'date' => $row['entry_date'],
                'kind' => $kind, 'amount_cents' => $amount, 'activity' => $axes['activity']['semantic_key'] ?? null,
                'activity_kind_id' => isset($axes['activity_kind']) ? (int) $axes['activity_kind']['value_id'] : null,
                'tax_regime' => $axes['tax_regime']['semantic_key'] ?? null, 'mandatory_non_deductible' => $mandatory,
                'neutral' => false, 'axes' => $axes, 'provenance' => $provenance,
                'origin' => ['type' => $ultimate['origin_type'], 'id' => $ultimate['origin_id'], 'line_id' => $ultimateId],
                'source_type' => $row['source_type'], 'source_id' => $row['source_id'] === null ? null : (int) $row['source_id'],
                'allocation' => $target ? $projection : null, 'module_facts' => []];
            // Klíč jen u čerpání fondu: otisk ostatních řádků (a potvrzených posouzení) se nemění.
            if (isset($releases[$id])) $out[array_key_last($out)]['fund_release'] = $releases[$id];
        }
        return $this->finishPage($supplierId, $receipts, $out, $firstCursor, $lastCursor, $nextCursor, count($scanned), $currentRead, $findings);
    }

    /** Systémové zápisy, jejichž kredit fondu není bezúplatným příjmem (počáteční stav, rozdělení zisku, čerpání a storno modulu fondů). */
    private const array NON_RECEIPT_ORIGINS = ['closing', 'opening', 'profit_distribution', 'nonprofit_capital'];

    /**
     * Přijetí na fond (účet role `result.funds`, v rámci 504 911) jako zdroj druhu `receipt`: o daru přijatém na fond
     * se neúčtuje ve výnosech, rozhodnutí o něm (dar, osvobození § 19b, přičtení § 23 odst. 3 písm. a) bod 14)
     * ale patří do období přijetí. Kredit je přijetí, storno přijetí (zápis, který stornuje jiný) jde se znaménkem.
     * Přijetím není kredit fondu proti debetu 648 (storno nebo ruční vrácení zúčtování) ani proti debetu účtu
     * třídy 9 (příděl z výsledku hospodaření 931/932, převod mezi fondy, převod z vlastního jmění).
     * Storno přijetí z dřívějšího období nese `prior_period_reversal`: opravuje se posouzení roku přijetí.
     *
     * @param list<array<string,mixed>> $candidates řádky fondu stránky kromě kreditů proti 648 a třídě 9
     * @param array<int,array{source_type:?string,source_id:?int}> $origins původ zápisů (journalOrigins)
     * @param array<int,array{date:string,lines:array<int,?int>}> $reversals viz reversals()
     * @return list<array<string,mixed>>
     */
    private function receiptRows(int $supplierId, array $candidates, array $origins, array $reversals, array $pairReversals, string $periodStart, bool $currentRead): array
    {
        if ($candidates === []) return [];
        // Druh činnosti řádku fondu potřebuje jen dar úzkého VPP v nepodnikatelské činnosti (roční test § 18a).
        $dimensions = $this->dimensions($supplierId, array_map(static fn (array $row): int => (int) $row['id'], $candidates), $currentRead);
        $out = [];
        foreach ($candidates as $row) {
            $entryId = (int) $row['entry_id'];
            $id = (int) $row['id'];
            $origin = $origins[$entryId];
            if (in_array($origin['source_type'], self::NON_RECEIPT_ORIGINS, true)) continue;
            // Storno přebírá povahu stornovaného řádku: storno přijetí odečte, storno jiného řádku fondu přijetím není.
            // Storno dvojice (opravný zápis bez reversed_by) se posuzuje po řádcích stornovací dvojice.
            if (array_key_exists($id, $pairReversals)) {
                [$reversed, $originalDate] = [$pairReversals[$id]['receipt'], $pairReversals[$id]['date']];
            } elseif (isset($reversals[$entryId])) {
                [$reversed, $originalDate] = [$reversals[$entryId]['lines'][$id] ?? null, $reversals[$entryId]['date']];
            } else {
                [$reversed, $originalDate] = [false, null];
            }
            if ($reversed === null || ($reversed === false && $row['side'] !== 'credit')) continue;
            $receipt = ['id' => 'line:' . $id, 'line_id' => $id, 'entry_id' => $entryId, 'line_no' => (int) $row['line_no'],
                'account_id' => (int) $row['account_id'], 'account_code' => $row['account_code'], 'date' => $row['entry_date'],
                'kind' => 'receipt', 'amount_cents' => self::cents($row['signed_amount']) * ($row['side'] === 'credit' ? 1 : -1),
                'activity' => null, 'activity_kind_id' => isset($dimensions[$id]['axes']['activity_kind'])
                    ? (int) $dimensions[$id]['axes']['activity_kind']['value_id'] : null,
                'tax_regime' => null, 'mandatory_non_deductible' => false,
                'neutral' => false, 'axes' => [], 'provenance' => [],
                // Storno přijetí je týž dar jako stornované přijetí: páruje se s jeho řádkem (stejný titul i volba).
                'origin' => ['type' => $origin['source_type'], 'id' => $origin['source_id'], 'line_id' => $reversed === false ? $id : $reversed],
                'source_type' => $row['source_type'], 'source_id' => $row['source_id'] === null ? null : (int) $row['source_id'],
                'allocation' => null, 'module_facts' => []];
            // Klíč jen u storna z dřívějšího období: otisk ostatních přijetí se nemění.
            if ($originalDate !== null && $originalDate < $periodStart) $receipt['prior_period_reversal'] = true;
            $out[] = $receipt;
        }
        return $out;
    }

    /**
     * Kredit fondu proti debetu 648 (vrácení zúčtování) nebo debetu účtu třídy 9 (příděl, převod) není přijetím.
     * Řádek s dvojicí (`pair_no`) se posuzuje podle protistrany své dvojice: opravný zápis přeúčtování dvojice nese
     * vedle zrcadla původní dvojice i novou dvojici, která může být skutečným přijetím. Řádek bez dvojice podle zápisu.
     */
    private static function creditIsTransfer(array $entry, mixed $pairNo): bool
    {
        $scope = $pairNo !== null && isset($entry['pairs'][(int) $pairNo]) ? $entry['pairs'][(int) $pairNo] : $entry;
        return ($scope['release']['debit'] ?? false) || ($scope['equity_debit'] ?? false);
    }

    /** Kredit fondu bez dvojice v zápisu, kde je vedle debetu 648 nebo třídy 9 i debet jiného účtu (dar spolu s převodem). */
    private static function ambiguousCredit(array $entry, mixed $pairNo): bool
    {
        return $pairNo === null && (($entry['release']['debit'] ?? false) || ($entry['equity_debit'] ?? false))
            && ($entry['other_debit'] ?? false);
    }

    /** @param array<int,array<string,mixed>> $entries */
    private static function markFundLine(array &$entries, int $entryId, mixed $pairNo, string $role, string $side, int $lineId): void
    {
        // Příznaky otevření (NonprofitFundOpening) jen za celý zápis; jinak 961 jako třída 9, třídy 5 a 6 jako jiný účet.
        if ($role === 'opening') {
            $entries[$entryId]['opening_balance'] = true;
            $role = 'equity';
        } elseif ($role === 'profit_loss') {
            $entries[$entryId]['profit_loss'] = true;
            $role = 'other';
        } elseif ($role === 'release') {
            // 648 je účet třídy 6: zápis s ním otevřením není (stejně jako NonprofitFundOpening::entrySql).
            $entries[$entryId]['profit_loss'] = true;
        }
        $scopes = [&$entries[$entryId]];
        if ($pairNo !== null) $scopes[] = &$entries[$entryId]['pairs'][(int) $pairNo];
        foreach ($scopes as &$scope) {
            if ($role === 'fund') NonprofitManualFundRelease::markFund($scope, $side, $lineId);
            elseif ($role === 'release') $scope['release'][$side] = true;
            if ($role === 'other') $scope[$side === 'debit' ? 'other_debit' : 'other_credit'] = true;
            elseif ($role === 'equity' && $side === 'credit') $scope['equity_credit'] = true;
            elseif ($role !== 'release' && $side === 'debit') $scope['equity_debit'] = true;
            $scope ??= [];
        }
        unset($scope);
    }

    /**
     * Zápisy s řádkem fondu, 648 Zúčtování fondů nebo účtu třídy 9, za celý zápis i po dvojicích: první řádek fondu
     * na každé straně, strany výnosu 648, příznak debetu třídy 9 (včetně fondu) a debetu i kreditu jiného účtu
     * ({@see ambiguousCredit()}, úbytek fondu mimo 648 a třídu 9).
     * Zápis rozdělený na hranici stránek
     * (pokračování z minulé stránky a poslední zápis, má-li stránka pokračování) se dočte jedním dotazem, jen obsahuje-li
     * stránka jeho řádek fondu nebo 648.
     *
     * @param list<array<string,mixed>> $scanned
     * @return array<int,array<string,mixed>>
     */
    private function fundEntries(int $supplierId, array $scanned, ?SnapshotCursor $after, bool $hasMore, bool $currentRead): array
    {
        $fund = self::fundAccount();
        $openingBalance = NonprofitFundOpening::openingBalanceAccount();
        $entries = [];
        $touched = [];
        foreach ($scanned as $line) {
            $code = $line['account_code'];
            $role = str_starts_with($code, $fund) ? 'fund' : (str_starts_with($code, self::FUND_RELEASE_ACCOUNT) ? 'release'
                : (str_starts_with($code, $openingBalance) ? 'opening' : (str_starts_with($code, '9') ? 'equity'
                : (str_starts_with($code, '5') || str_starts_with($code, '6') ? 'profit_loss' : 'other'))));
            if ($role === 'fund' || $role === 'release') $touched[(int) $line['entry_id']] = true;
            self::markFundLine($entries, (int) $line['entry_id'], $line['pair_no'], $role, $line['side'], (int) $line['id']);
        }
        $partial = [];
        if ($after !== null) $partial[$after->entryId] = true;
        if ($hasMore && $scanned !== []) $partial[(int) $scanned[array_key_last($scanned)]['entry_id']] = true;
        $partial = array_keys(array_intersect_key($partial, $touched));
        if ($partial !== []) {
            $marks = implode(',', array_fill(0, count($partial), '?'));
            $stmt = $this->db->pdo()->prepare("SELECT STRAIGHT_JOIN l.entry_id, l.pair_no, l.side,
                    CASE WHEN a.account_code LIKE ? THEN 'fund' WHEN a.account_code LIKE ? THEN 'release'
                        WHEN a.account_code LIKE ? THEN 'opening' WHEN a.account_code LIKE '9%' THEN 'equity'
                        WHEN a.account_code LIKE '5%' OR a.account_code LIKE '6%' THEN 'profit_loss' ELSE 'other' END AS role,
                    MIN(l.id) AS line_id
                FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry)
                JOIN chart_of_accounts a FORCE INDEX (uq_coa_supplier_id) ON a.supplier_id=l.supplier_id AND a.id=l.account_id
                WHERE l.supplier_id=? AND l.entry_id IN ({$marks})
                GROUP BY l.entry_id, l.pair_no, l.side, role ORDER BY l.entry_id" . $this->lock($currentRead));
            $stmt->execute([$fund . '%', self::FUND_RELEASE_ACCOUNT . '%', $openingBalance . '%', $supplierId, ...$partial]);
            foreach ($partial as $entryId) unset($entries[$entryId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
                self::markFundLine($entries, (int) $line['entry_id'], $line['pair_no'], $line['role'], $line['side'], (int) $line['line_id']);
            }
        }
        return $entries;
    }

    /**
     * Zúčtování fondu do výnosů (911/648): čerpání modulu fondů nese zdroj, řádek přijetí a náklad,
     * ruční zápis (výnos na 648 Zúčtování fondů s řádkem fondu na opačné straně téhož zápisu) jen řádek fondu.
     * Storno ručního zúčtování (debet 648 proti kreditu fondu) je zúčtování se záporným znaménkem; storno
     * zúčtování z dřívějšího období nese `prior_period_reversal`. Rozhodnutí o daru se pak převezme z přijetí.
     * Události fondů se dotazují jen pro zápisy modulu.
     *
     * @param array<int,array<string,mixed>> $revenues výnosové řádky stránky podle id
     * @param array<int,array<string,mixed>> $fundEntries viz fundEntries()
     * @param array<int,array{date:string,lines:array<int,?int>}> $reversals viz reversals()
     * @return array<int,array<string,mixed>> id řádku výnosu => vazba čerpání
     */
    private function fundReleases(int $supplierId, array $revenues, array $fundEntries, array $reversals, array $pairReversals, string $periodStart, bool $currentRead): array
    {
        if ($revenues === []) return [];
        $lock = $this->lock($currentRead);
        $capitalEntries = [];
        foreach ($revenues as $row) {
            if ($row['source_type'] === 'nonprofit_capital') $capitalEntries[(int) $row['entry_id']] = true;
        }
        $capital = [];
        if ($capitalEntries !== []) {
            $entries = array_keys($capitalEntries);
            $marks = implode(',', array_fill(0, count($entries), '?'));
            // Sdílená podmínka carriedSql pevné indexy nemá záměrně: při nulových statistikách by čtení snížily,
            // při skutečných ho zvyšují, protože databáze pak vložené poddotazy čte celé dopředu.
            $stmt = $this->db->pdo()->prepare("SELECT STRAIGHT_JOIN ev.entry_id, ev.id AS event_id, ev.operation,
                    COALESCE(ev.cost_line_id, orig.cost_line_id) AS cost_line_id, s.id AS capital_source_id, s.kind AS capital_kind,
                    s.source_line_id, JSON_VALUE(s.policy_json, '$.capital_endowment') AS capital_endowment,
                    (" . NonprofitFundOpening::carriedSql('sl', 'se') . ") AS receipt_carried
                FROM nonprofit_capital_events ev FORCE INDEX (uq_nce_entry)
                JOIN nonprofit_capital_sources s FORCE INDEX (uq_ncs_tenant) ON s.supplier_id=ev.supplier_id AND s.id=ev.source_id
                JOIN journal_entry_lines sl FORCE INDEX (PRIMARY) ON sl.supplier_id=s.supplier_id AND sl.id=s.source_line_id
                JOIN journal_entries se FORCE INDEX (uq_je_supplier_id) ON se.supplier_id=sl.supplier_id AND se.id=sl.entry_id
                LEFT JOIN nonprofit_capital_events orig FORCE INDEX (uq_nce_tenant) ON orig.supplier_id=ev.supplier_id AND orig.id=ev.original_id
                WHERE ev.supplier_id=? AND ev.entry_id IN ({$marks}) ORDER BY ev.entry_id" . $lock);
            $stmt->execute([$supplierId, ...$entries]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $event) $capital[(int) $event['entry_id']] = $event;
        }
        $out = [];
        foreach ($revenues as $id => $row) {
            $entryId = (int) $row['entry_id'];
            if ($row['source_type'] === 'nonprofit_capital') {
                $event = $capital[$entryId] ?? throw new NonprofitTaxAssessmentException('nonprofit_tax_account_changed',
                    'Zápis modulu fondů nemá dohledatelnou událost čerpání.', 409);
                // Investiční zdroj (901/649) se zde neřeší: přijetí na vlastní jmění J6 nečte a DPPO majetek se
                // zdrojem odmítá (NonprofitDppoDepreciationAdjustment).
                if ($event['capital_kind'] !== 'fund') continue;
                $out[$id] = ['mode' => 'capital', 'capital_source_id' => (int) $event['capital_source_id'],
                    'event_id' => (int) $event['event_id'], 'operation' => $event['operation'],
                    'receipt_line_id' => (int) $event['source_line_id'],
                    'cost_line_id' => $event['cost_line_id'] === null ? null : (int) $event['cost_line_id']];
                // Klíč jen u fondu kapitálového dovybavení: otisk ostatních čerpání se nemění.
                if (in_array($event['capital_endowment'], ['true', '1'], true)) $out[$id]['capital_endowment'] = true;
                // Zdroj evidovaný na počátečním stavu, který jen převádí zůstatek: čerpání odkáže na původní přijetí.
                if ((bool) $event['receipt_carried']) $out[$id]['receipt_carried'] = true;
            } elseif (str_starts_with($row['account_code'], self::FUND_RELEASE_ACCOUNT)) {
                $fundLine = NonprofitManualFundRelease::fundLineOpposite($fundEntries[$entryId] ?? [], $row['pair_no'] ?? null, $row['side']);
                if ($fundLine === null) continue;
                $out[$id] = ['mode' => 'manual', 'fund_line_id' => $fundLine];
                // Storno celého zápisu i storno dvojice (řádek fondu ve stornovací dvojici) z dřívějšího období.
                $original = $reversals[$entryId]['date'] ?? ($pairReversals[$fundLine]['date'] ?? null);
                if ($original !== null && $original < $periodStart) {
                    $out[$id]['prior_period_reversal'] = true;
                    // Řádek výnosu stornovaného zúčtování (má zařazení v každé revizi, i podle starších pravidel): strážce
                    // volby daru podle něj ověří, že storno převzalo jeho zařazení.
                    $reversed = $reversals[$entryId]['originals'][$id] ?? ($pairReversals[$fundLine]['original'] ?? null);
                    if ($reversed !== null) $out[$id]['reversed_line_id'] = $reversed;
                }
            }
        }
        return $out;
    }

    /** Zúčtování fondů ({@see NonprofitManualFundRelease}). */
    public const string FUND_RELEASE_ACCOUNT = NonprofitManualFundRelease::RELEASE_ACCOUNT;

    /** Účet fondů rámce 504; hlavička snímku jiný rámec odmítne, takže se nemusí dohledávat v databázi. */
    private static function fundAccount(): string
    {
        return NonprofitManualFundRelease::fundAccount();
    }

    /**
     * Stornovací zápisy stránky, které mají řádek fondu: datum stornovaného zápisu a párování řádků fondu.
     * Storno zrcadlí řádky originálu ve stejném pořadí (JournalLineAmount::mirrorLines, bez dvojic stornovaných
     * dříve), řádky fondu se proto párují podle pořadí. Řádek storna => kredit fondu, který byl ve stornovaném
     * zápisu přijetím, jinak null. Systémové zápisy vyřadí už původ storna, storno storna odmítne JournalTaxOrigin.
     *
     * @param list<int> $entryIds
     * `originals` páruje stejně řádky 648 storna s řádky 648 stornovaného zápisu (zúčtování převezme jeho zařazení).
     *
     * @return array<int,array{date:string,lines:array<int,?int>,originals?:array<int,int>}>
     */
    private function reversals(int $supplierId, array $entryIds, bool $currentRead): array
    {
        if ($entryIds === []) return [];
        $fund = self::fundAccount();
        $stmt = $this->db->pdo()->prepare(self::reversalsSql(count($entryIds)) . $this->lock($currentRead));
        $stmt->execute([...$entryIds, $supplierId, self::FUND_RELEASE_ACCOUNT . '%', $supplierId, $fund . '%', $supplierId, $fund . '%']);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $entryId = (int) $row['entry_id'];
            $out[$entryId]['date'] = $row['entry_date'];
            $out[$entryId]['lines'] ??= [];
            if ($row['line_id'] !== null) $out[$entryId]['lines'][(int) $row['line_id']] = $row['receipt'] === null ? null : (int) $row['receipt'];
        }
        if ($out === []) return $out;
        // Řádky 648 storna => řádky 648 stornovaného zápisu podle pořadí (storno zrcadlí řádky originálu, bez dvojic
        // stornovaných dříve): zúčtování storna převezme zařazení stornovaného zúčtování. Seznam storen stránky je malá
        // tabulka a zápisy i řádky se k ní připojují po celém klíči indexu, viz reversalsSql.
        $entries = array_keys($out);
        $stmt = $this->db->pdo()->prepare('WITH ' . self::pageIdsSql(count($entries)) . ", original_lines AS (
                SELECT o.reversed_by AS entry_id, l.id,
                    ROW_NUMBER() OVER (PARTITION BY o.id ORDER BY l.line_no, l.id) AS position
                FROM page p
                STRAIGHT_JOIN journal_entries o FORCE INDEX (idx_je_supplier_reversed_by) ON o.supplier_id=? AND o.reversed_by=p.id
                STRAIGHT_JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.supplier_id=o.supplier_id AND l.entry_id=o.id
                STRAIGHT_JOIN chart_of_accounts a FORCE INDEX (uq_coa_supplier_id) ON a.supplier_id=l.supplier_id AND a.id=l.account_id AND a.account_code LIKE ?
                LEFT JOIN journal_pair_reversals pr FORCE INDEX (PRIMARY) ON pr.supplier_id=l.supplier_id AND pr.entry_id=l.entry_id AND pr.pair_no=l.pair_no
                WHERE pr.entry_id IS NULL
            ), reversal_lines AS (
                SELECT l.entry_id, l.id, ROW_NUMBER() OVER (PARTITION BY l.entry_id ORDER BY l.line_no, l.id) AS position
                FROM page p
                STRAIGHT_JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.supplier_id=? AND l.entry_id=p.id
                STRAIGHT_JOIN chart_of_accounts a FORCE INDEX (uq_coa_supplier_id) ON a.supplier_id=l.supplier_id AND a.id=l.account_id AND a.account_code LIKE ?
            )
            SELECT r.entry_id, r.id, ol.id AS original FROM reversal_lines r
            JOIN original_lines ol ON ol.entry_id=r.entry_id AND ol.position=r.position" . $this->lock($currentRead));
        $stmt->execute([...$entries, $supplierId, self::FUND_RELEASE_ACCOUNT . '%', $supplierId, self::FUND_RELEASE_ACCOUNT . '%']);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['entry_id']]['originals'][(int) $row['id']] = (int) $row['original'];
        return $out;
    }

    /**
     * Storna zápisů fondu stránky (viz reversals). Seznam zápisů stránky je malá tabulka `page` a stornované originály
     * i řádky se k ní připojují po celém klíči indexu (`supplier_id`, `reversed_by` / `entry_id`). Seznam v `IN` delší
     * než `eq_range_index_dive_limit` četl optimalizátor ve výrazech WITH jen podle `supplier_id`, tedy všechny zápisy
     * firmy (stejný důvod jako v journalOriginsSql), a výraz odkazovaný víckrát materializoval pro každý odkaz zvlášť.
     * Dvojice stornované dříve se vylučují dohledáním po primárním klíči: s NOT EXISTS materializoval optimalizátor
     * storna dvojic všech firem. Protistrana přijetí (`d`) se hledá po indexu zápisu: podle statistik volil optimalizátor
     * index (supplier_id, id) a pro každý řádek originálu četl všechny řádky firmy. Účet řádku se dohledává po celém
     * klíči (firma, id): s nulovými statistikami účtového rozvrhu četl optimalizátor pro každý řádek všechny účty firmy. V poddotazu
     * drží pořadí STRAIGHT_JOIN: pevný index sám nebrání začít od účtů firmy.
     */
    private static function reversalsSql(int $count): string
    {
        return 'WITH ' . self::pageIdsSql($count) . ", originals AS (
                SELECT o.id, o.reversed_by, o.entry_date
                FROM page p STRAIGHT_JOIN journal_entries o FORCE INDEX (idx_je_supplier_reversed_by) ON o.supplier_id=? AND o.reversed_by=p.id
            ), original_lines AS (
                SELECT o.reversed_by AS entry_id, CASE WHEN l.side='credit' AND NOT EXISTS (SELECT 1 FROM journal_entry_lines d FORCE INDEX (idx_jel_supplier_entry)
                        STRAIGHT_JOIN chart_of_accounts da FORCE INDEX (uq_coa_supplier_id) ON da.supplier_id=d.supplier_id AND da.id=d.account_id
                        WHERE d.supplier_id=l.supplier_id AND d.entry_id=l.entry_id AND d.side='debit'
                          AND (l.pair_no IS NULL OR d.pair_no=l.pair_no)
                          AND (da.account_code LIKE '9%' OR da.account_code LIKE ?)) THEN l.id END AS receipt,
                    ROW_NUMBER() OVER (PARTITION BY o.id ORDER BY l.line_no, l.id) AS position
                FROM originals o
                STRAIGHT_JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.supplier_id=? AND l.entry_id=o.id
                STRAIGHT_JOIN chart_of_accounts a FORCE INDEX (uq_coa_supplier_id) ON a.supplier_id=l.supplier_id AND a.id=l.account_id AND a.account_code LIKE ?
                LEFT JOIN journal_pair_reversals pr FORCE INDEX (PRIMARY) ON pr.supplier_id=l.supplier_id AND pr.entry_id=l.entry_id AND pr.pair_no=l.pair_no
                WHERE pr.entry_id IS NULL
            ), reversal_lines AS (
                SELECT l.entry_id, l.id, ROW_NUMBER() OVER (PARTITION BY l.entry_id ORDER BY l.line_no, l.id) AS position
                FROM page p
                STRAIGHT_JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.supplier_id=? AND l.entry_id=p.id
                STRAIGHT_JOIN chart_of_accounts a FORCE INDEX (uq_coa_supplier_id) ON a.supplier_id=l.supplier_id AND a.id=l.account_id AND a.account_code LIKE ?
            )
            SELECT o.reversed_by AS entry_id, o.entry_date, r.id AS line_id, ol.receipt
            FROM originals o
            LEFT JOIN reversal_lines r ON r.entry_id=o.reversed_by
            LEFT JOIN original_lines ol ON ol.entry_id=r.entry_id AND ol.position=r.position
            ORDER BY o.reversed_by, r.id";
    }

    /**
     * Seznam id stránky jako výraz WITH `page(id)` (parametry v pořadí id). Typ sloupce se musí určit přetypováním:
     * s holým `(?)` připravený dotaz v MariaDB žádný zápis nespáruje.
     */
    private static function pageIdsSql(int $count): string
    {
        return 'page(id) AS (VALUES ' . implode(',', array_fill(0, $count, '(CAST(? AS UNSIGNED))')) . ')';
    }

    /**
     * Storno vybraných dvojic (PostingService::reversePairs): řádek fondu ve stornovací dvojici opravného zápisu
     * => kredit fondu ve stornované dvojici originálu, který byl přijetím (protistrana dvojice není debet 648
     * ani třídy 9), jinak null; s datem originálu. Nová dvojice přeúčtování je běžný řádek.
     *
     * @param list<int> $entryIds
     * `original` je řádek 648 stornované dvojice (zúčtování převezme jeho zařazení).
     *
     * @return array<int,array{receipt:?int,date:string,original:?int}>
     */
    private function pairReversedReceipts(int $supplierId, string $fund, array $entryIds, bool $currentRead): array
    {
        $marks = implode(',', array_fill(0, count($entryIds), '?'));
        // Čte se od storen dvojic po indexu opravného zápisu a řádky po celém klíči dvojice: podle statistik volil
        // optimalizátor pro řádky index (supplier_id, id) a na každou stránku četl všechny řádky firmy. Zápis originálu
        // ze stejného důvodu po celém klíči (firma, id): jinak ho hledal mezi všemi zápisy firmy.
        $stmt = $this->db->pdo()->prepare("SELECT STRAIGHT_JOIN l.id, MIN(ol.id) AS receipt, MIN(fl.id) AS original, MIN(oe.entry_date) AS entry_date
            FROM journal_pair_reversals r FORCE INDEX (idx_jpr_reversal)
            JOIN journal_entries oe FORCE INDEX (uq_je_supplier_id) ON oe.supplier_id=r.supplier_id AND oe.id=r.entry_id
            JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry_pair) ON l.supplier_id=r.supplier_id AND l.entry_id=r.reversal_entry_id AND l.pair_no=r.reversal_pair_no
            JOIN chart_of_accounts a FORCE INDEX (uq_coa_supplier_id) ON a.supplier_id=l.supplier_id AND a.id=l.account_id AND a.account_code LIKE ?
            LEFT JOIN (journal_entry_lines ol FORCE INDEX (idx_jel_supplier_entry_pair)
                JOIN chart_of_accounts oa FORCE INDEX (uq_coa_supplier_id) ON oa.supplier_id=ol.supplier_id AND oa.id=ol.account_id AND oa.account_code LIKE ?)
              ON ol.supplier_id=r.supplier_id AND ol.entry_id=r.entry_id AND ol.pair_no=r.pair_no AND ol.side='credit'
                AND NOT EXISTS (SELECT 1 FROM journal_entry_lines d FORCE INDEX (idx_jel_supplier_entry_pair)
                    STRAIGHT_JOIN chart_of_accounts da FORCE INDEX (uq_coa_supplier_id) ON da.supplier_id=d.supplier_id AND da.id=d.account_id
                    WHERE d.supplier_id=r.supplier_id AND d.entry_id=r.entry_id AND d.pair_no=r.pair_no AND d.side='debit'
                      AND (da.account_code LIKE '9%' OR da.account_code LIKE ?))
            LEFT JOIN (journal_entry_lines fl FORCE INDEX (idx_jel_supplier_entry_pair)
                JOIN chart_of_accounts fa FORCE INDEX (uq_coa_supplier_id) ON fa.supplier_id=fl.supplier_id AND fa.id=fl.account_id AND fa.account_code LIKE ?)
              ON fl.supplier_id=r.supplier_id AND fl.entry_id=r.entry_id AND fl.pair_no=r.pair_no
            WHERE r.supplier_id=? AND r.reversal_entry_id IN ({$marks}) GROUP BY l.id ORDER BY l.id" . $this->lock($currentRead));
        $stmt->execute([$fund . '%', $fund . '%', self::FUND_RELEASE_ACCOUNT . '%', self::FUND_RELEASE_ACCOUNT . '%', $supplierId, ...$entryIds]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['id']] = ['receipt' => $row['receipt'] === null ? null : (int) $row['receipt'], 'date' => $row['entry_date'],
                'original' => $row['original'] === null ? null : (int) $row['original']];
        }
        return $out;
    }


    /** @param list<array<string,mixed>> $receipts @param list<array<string,mixed>> $rows */
    private function finishPage(int $supplierId, array $receipts, array $rows, ?SnapshotCursor $first, ?SnapshotCursor $last,
        ?SnapshotCursor $next, int $scanned, bool $currentRead, array $findings = []): SnapshotPageV2
    {
        $out = array_merge($rows, $receipts);
        if ($out === []) return new SnapshotPageV2([], $findings, $first, $last, $next, $scanned);
        $facts = $this->facts->capture($supplierId, $out, $currentRead);
        foreach ($out as &$row) $row['module_facts'] = $facts[$row['line_id']] ?? [];
        unset($row);
        return new SnapshotPageV2($out, $findings, $first, $last, $next, $scanned);
    }

    private function period(int $supplierId, int $periodId, bool $currentRead): array
    {
        if ($currentRead) {
            if (!$this->db->pdo()->inTransaction()) throw new \LogicException('Current snapshot reads require a transaction.');
            (new DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
        }
        $stmt = $this->db->pdo()->prepare('SELECT id,fiscal_year,starts_on,ends_on,status FROM accounting_periods WHERE supplier_id=? AND id=?' . $this->lock($currentRead));
        $stmt->execute([$supplierId, $periodId]);
        $period = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($period === false) throw new NonprofitTaxAssessmentException('nonprofit_tax_period_not_found', 'Účetní období nebylo nalezeno.', 404);
        foreach (['id', 'fiscal_year'] as $field) $period[$field] = (int) $period[$field];
        return $period;
    }

    private function cursor(array $row): SnapshotCursor
    {
        return new SnapshotCursor($row['entry_date'], (int) $row['entry_id'], (int) $row['id']);
    }

    /** @param list<array<string,mixed>> $rows @return array<int,array{account_code:string,account_type:string,base_tax_deductibility:string}> */
    private function accounts(int $supplierId, array $rows, bool $currentRead): array
    {
        $ids = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['account_id'], $rows)));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id,account_code,account_type,tax_deductibility AS base_tax_deductibility
            FROM chart_of_accounts FORCE INDEX (uq_coa_supplier_id) WHERE supplier_id=? AND id IN ({$marks}) ORDER BY id" . $this->lock($currentRead));
        $stmt->execute([$supplierId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            unset($row['id']);
            $out[$id] = $row;
        }
        return $out;
    }

    /**
     * Původ zápisů podle kořene řetězce storen a přímý rodič (`parent_id`, zápis, který daný zápis stornuje; jinak null).
     * Rodiče se zjišťují jen jednou pro každý zápis: v řetězci A → B → C na jedné stránce je B zápisem stránky i rodičem C,
     * opakovaný dotaz by ho načetl dvakrát. Nejednoznačný je jen zápis se dvěma různými rodiči.
     *
     * @param list<array<string,mixed>> $rows @return array<int,array{source_type:string,source_id:?int,parent_id:?int}>
     */
    private function journalOrigins(int $supplierId, array $rows, bool $currentRead): array
    {
        $headers = [];
        foreach ($rows as $row) $headers[(int) $row['entry_id']] = ['id' => (int) $row['entry_id'], 'source_type' => $row['source_type'],
            'source_id' => $row['source_id'] === null ? null : (int) $row['source_id'], 'reversed_by' => $row['reversed_by'] === null ? null : (int) $row['reversed_by']];
        $parents = [];
        $asked = [];
        $frontier = array_keys($headers);
        for ($depth = 0; $frontier !== []; ++$depth) {
            if ($depth >= 64) throw new NonprofitTaxAssessmentException('nonprofit_tax_origin_cycle', 'Původ účetního zápisu obsahuje příliš hluboký nebo cyklický řetězec.', 409);
            foreach ($frontier as $id) $asked[$id] = true;
            $stmt = $this->db->pdo()->prepare(self::journalOriginsSql(count($frontier)) . $this->lock($currentRead));
            $stmt->execute([$supplierId, ...$frontier]);
            $next = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $parent) {
                $child = (int) $parent['reversed_by'];
                $parent['id'] = (int) $parent['id'];
                if (isset($parents[$child]) && $parents[$child] !== $parent['id']) {
                    throw new NonprofitTaxAssessmentException('nonprofit_tax_origin_ambiguous', 'Původ účetního zápisu není jednoznačný.', 409);
                }
                $parent['source_id'] = $parent['source_id'] === null ? null : (int) $parent['source_id'];
                $parent['reversed_by'] = $parent['reversed_by'] === null ? null : (int) $parent['reversed_by'];
                $parents[$child] = $parent['id'];
                $headers[$parent['id']] ??= $parent;
                if (!isset($asked[$parent['id']])) $next[$parent['id']] = $parent['id'];
            }
            $frontier = array_values($next);
        }
        $out = [];
        foreach ($rows as $row) {
            $target = (int) $row['entry_id'];
            $seen = [];
            $root = $target;
            while (isset($parents[$root])) {
                if (isset($seen[$root])) throw new NonprofitTaxAssessmentException('nonprofit_tax_origin_cycle', 'Původ účetního zápisu obsahuje cyklus.', 409);
                $seen[$root] = true;
                $root = $parents[$root];
            }
            $out[$target] = ['source_type' => $headers[$root]['source_type'], 'source_id' => $headers[$root]['source_id'], 'parent_id' => $parents[$target] ?? null];
        }
        return $out;
    }

    /**
     * Rodiče zápisů stránky podle storna. Index se vynucuje: pro seznam nad `eq_range_index_dive_limit` odhaduje
     * optimalizátor podle statistik a s `reversed_by IS NULL` u téměř všech zápisů (nulls_equal) volí čtení všech
     * zápisů firmy na každou stránku, takže zachycení podkladů rostlo kvadraticky.
     */
    private static function journalOriginsSql(int $count): string
    {
        return 'SELECT id,source_type,source_id,reversed_by FROM journal_entries FORCE INDEX (idx_je_supplier_reversed_by)
                WHERE supplier_id=? AND reversed_by IN (' . implode(',', array_fill(0, $count, '?')) . ') ORDER BY id';
    }

    /**
     * Definice účtu k datu řádku jako ve starší čtečce (AccountDefinitionRepository::journalJoin): řádek účtu, jehož
     * historie definic začíná až po jeho datu, se vynechá. Čte se celá historie účtů stránky, ne jen do nejvyššího data
     * stránky: jinak by stránka s takovým řádkem pozdější definici neviděla a řádek by vstoupil podle hranice stránky.
     * Verze před {@see J6SourceRules::REVERSED_PAIRS} čtou stránku podkladů jako dřív, aby potvrzená revize nezastarala.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    private function applyAccountDefinitions(int $supplierId, array &$rows, bool $currentRead, string $rules): void
    {
        $accountIds = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['account_id'], $rows)));
        $marks = implode(',', array_fill(0, count($accountIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT * FROM accounting_account_definition_history
            WHERE supplier_id=? AND account_id IN ({$marks}) ORDER BY account_id,effective_from,id" . $this->lock($currentRead));
        $stmt->execute([$supplierId, ...$accountIds]);
        $history = [];
        $until = J6SourceRules::reversedPairs($rules) ? null : max(array_column($rows, 'entry_date'));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $definition) if ($until === null || $definition['effective_from'] <= $until) $history[(int) $definition['account_id']][] = $definition;
        foreach ($rows as $id => &$row) {
            $chosen = null;
            foreach ($history[(int) $row['account_id']] ?? [] as $definition) if ($definition['effective_from'] <= $row['entry_date']) $chosen = $definition;
            if ($chosen !== null) $row['tax_deductibility'] = $chosen['tax_deductibility'];
            elseif (isset($history[(int) $row['account_id']])) unset($rows[$id]);
            else $row['tax_deductibility'] = $row['base_tax_deductibility'];
            unset($row['base_tax_deductibility']);
        }
        unset($row);
    }

    /** @param list<int> $lineIds @return array<int,array<string,mixed>> */
    private function dimensions(int $supplierId, array $lineIds, bool $currentRead): array
    {
        if ($lineIds === []) return [];
        $out = [];
        foreach (['journal_entry_line_dimensions' => false, 'journal_entry_line_dimension_splits' => true] as $table => $split) {
            $stmt = $this->db->pdo()->prepare(self::dimensionsSql($table, count($lineIds)) . $this->lock($currentRead));
            $stmt->execute([$supplierId, ...$lineIds]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $axis = ['type_id' => (int) $row['dimension_type_id'], 'value_id' => (int) $row['dimension_value_id'],
                    'semantic_key' => $row['semantic_key'], 'code' => $row['code'], 'name' => $row['name'],
                    'assignment_origin' => $row['assignment_origin'], 'assignment_origin_ref' => $row['assignment_origin_ref']];
                if ($split) $out[(int) $row['line_id']]['splits'][] = $row;
                else $out[(int) $row['line_id']]['axes'][$row['system_key']] = $axis;
            }
        }
        return $out;
    }

    /**
     * Členění řádků stránky. Čte se od řádků po primárním klíči (`line_id`, …): bez pevného pořadí optimalizátor podle
     * statistik tabulek (typicky hned po hromadném zápisu, např. importu) začínal od tří typů dimenzí a pro každý četl
     * všechna členění typu ve firmě (`idx_*_type_value`) na každou stránku.
     */
    private static function dimensionsSql(string $table, int $count): string
    {
        return "SELECT STRAIGHT_JOIN d.*,t.system_key,v.semantic_key,v.code,v.name FROM {$table} d FORCE INDEX (PRIMARY)
                JOIN dimension_types t ON t.supplier_id=d.supplier_id AND t.id=d.dimension_type_id
                JOIN dimension_values v ON v.supplier_id=d.supplier_id AND v.type_id=t.id AND v.id=d.dimension_value_id
                WHERE d.supplier_id=? AND d.line_id IN (" . implode(',', array_fill(0, $count, '?')) . ") AND t.system_key IN ('activity','activity_kind','tax_regime')
                ORDER BY d.line_id,d.dimension_type_id,d.dimension_value_id";
    }

    /**
     * Neodpovídá deníku zdroj některé dávky zrušené v témže období (zdroj změněný, přeúčtovaný, přepsaný nebo odúčtovaný
     * po zrušení)? Podle pravidel bez {@see J6SourceRules::CANCELLED_ALLOCATIONS} by podklady období skončily 409
     * nonprofit_tax_joint_changed (původ cílů zrušené dávky se ověřuje přes zdroj); cancelled-allocations.v1 takovou dávku
     * vyřadí. Ověří jen zdroje těchto dávek stejným pravidlem jako čtečky
     * ({@see NonprofitTaxSourceRepository::assertJointLedgerLine()}), bez čtení celého období.
     *
     * @param list<int> $batchIds dávky zrušené v témže období ({@see J6RevisionRules::hasCancelledAllocations()})
     */
    public function cancelledSourcesChanged(int $supplierId, array $batchIds, bool $currentRead): bool
    {
        if ($batchIds === []) return false;
        try {
            $sources = [];
            foreach ($this->projections($supplierId, $batchIds, $currentRead) as $projection) foreach ($projection as $lineId => $line) {
                if ($line['role'] === 'source') $sources[(int) $lineId] = $line;
            }
            $ledger = $this->ledgerLinesByIds($supplierId, array_keys($sources), $currentRead, false, J6SourceRules::FUND_GIFTS);
            if (count($ledger) !== count($sources)) return true;
            foreach ($ledger as $lineId => $row) NonprofitTaxSourceRepository::assertJointLedgerLine($row, $sources[$lineId]);
        } catch (NonprofitTaxAssessmentException $failure) {
            if ($failure->errorCode === 'nonprofit_tax_joint_changed') return true;
            throw $failure;
        }
        return false;
    }

    /** @param array<int,array<string,mixed>> $rows @return list<int> */
    private function pageBatchIds(int $supplierId, array $rows, array $period, bool $currentRead): array
    {
        $entryIds = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['entry_id'], $rows)));
        $lineIds = array_keys($rows);
        $batchIds = [];
        $entryMarks = implode(',', array_fill(0, count($entryIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT b.id FROM joint_allocation_batches b
            WHERE b.supplier_id=? AND b.journal_entry_id IN ({$entryMarks}) ORDER BY b.id" . $this->lock($currentRead));
        $stmt->execute([$supplierId, ...$entryIds]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $batchIds[(int) $id] = (int) $id;
        $stmt = $this->db->pdo()->prepare("SELECT batch_id FROM joint_allocation_cancellations
            WHERE supplier_id=? AND reversal_entry_id IN ({$entryMarks}) ORDER BY batch_id" . $this->lock($currentRead));
        $stmt->execute([$supplierId, ...$entryIds]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $batchIds[(int) $id] = (int) $id;
        foreach ($this->poolBatchIds($supplierId, $lineIds, $period, $currentRead) as $id) $batchIds[$id] = $id;
        ksort($batchIds, SORT_NUMERIC);
        return array_values($batchIds);
    }

    /**
     * Dřívější alokace ručního zúčtování fondu (zdroj podle NonprofitManualFundRelease). Nové alokace zúčtování fondu modul
     * alokací odmítá (allocation_source_fund_release); starší alokace přeúčtovala na stejném účtu a cíle v alokačním zápisu
     * řádek fondu nemají. Kdyby vstoupily do podkladu, posoudily by se jako běžný výnos podle buňky klíče bez vazby na přijetí
     * daru a kompenzace by výnos přesunula mezi buňkami, i přes roky. Napojit je na fond nejde: NonprofitGiftElectionGuard
     * sčítá čerpání jako max(0, částka), kladný cíl by čerpal přijetí a záporné zrcadlo zrušení by ho nevrátilo.
     *
     * Podle pravidel s dary přes fond proto alokace zúčtování fondu do posouzení nevstupuje: zdroj zůstává zúčtováním fondu
     * (true, i když by s kompenzací tvořil neutrální pool) a kompenzace, cíle a jejich zrušení se vynechají (false). Výsledek
     * je stejný jako u zúčtování bez alokace a nezávisí na stránce ani na stavu období: rozhoduje jen zápis zdroje. Období
     * s takovou alokací dřív potvrdit nešlo (pád 500), otisky potvrzených revizí se proto nemění. Starší čtečka zúčtování
     * fondu neposuzuje (zjištění fund_release_requires_paged u řádku fondu). Od pravidel cancelled-allocations.v1 volající předává jen $live: řádky
     * dávky zrušené v témže období jsou neutrální (NonprofitTaxSourceRepository::cancelledJointBatchIds), výsledek je stejný.
     *
     * @param array<int,array<string,mixed>> $rows @param array<int,array<string,mixed>> $carrier
     * @param array<int,int> $ultimateIds konečný zdroj řádku
     * @return array<int,bool> řádek alokace zúčtování fondu → zůstává (zdroj) / vynechá se (ostatní role)
     */
    private function jointFundReleaseLines(int $supplierId, array $rows, array $carrier, array $ultimateIds, bool $currentRead): array
    {
        $candidates = [];
        foreach ($rows as $id => $row) {
            // Alokace přeúčtovává jen členění, všechny řádky dávky jsou na účtu zdroje.
            if (isset($carrier[$id]) && str_starts_with($row['account_code'], NonprofitManualFundRelease::RELEASE_ACCOUNT)) $candidates[$id] = $ultimateIds[$id];
        }
        if ($candidates === []) return [];
        $releases = NonprofitManualFundRelease::releaseLines($this->db, $supplierId, array_values(array_unique($candidates)), $currentRead);
        $out = [];
        foreach ($candidates as $id => $sourceId) {
            if (isset($releases[$sourceId])) $out[$id] = $carrier[$id]['role'] === 'source';
        }
        return $out;
    }

    /** @param list<int> $batchIds @return array<int,array<int,array<string,mixed>>> */
    private function projections(int $supplierId, array $batchIds, bool $currentRead): array
    {
        $out = [];
        try {
            foreach (array_chunk($batchIds, 500) as $chunk) foreach ($this->joint->ledgerProjectionsForBatches($supplierId, $chunk, $currentRead) as $id => $projection) $out[$id] = $projection;
        } catch (\MyInvoice\Service\Accounting\Allocation\JointAllocationException $failure) {
            // Jako starší čtečka (buildSnapshot): nesouhlasný alokační zápis je změněný podklad, ne chyba serveru.
            throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', $failure->getMessage(), 409, previous: $failure);
        }
        return $out;
    }

    /** @param array<int,array<int,array<string,mixed>>> $projections @return array<int,array<string,mixed>> */
    private function carrierMap(array $projections): array
    {
        $out = [];
        foreach ($projections as $projection) foreach ($projection as $lineId => $line) {
            if (!isset($out[$lineId]) || ($out[$lineId]['role'] === 'source' && $line['role'] !== 'source')) $out[$lineId] = $line;
            elseif ($out[$lineId]['role'] !== 'source' && $line['role'] !== 'source' && $out[$lineId]['batch_id'] !== $line['batch_id']) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', 'Řádek má více společných alokací.', 409);
            }
        }
        return $out;
    }

    /** @param array<int,array<string,mixed>> $rows @param array<int,array<string,mixed>> $carrier @param array<int,array<int,array<string,mixed>>> $projections @return array<int,int> */
    private function ultimateSourceIds(int $supplierId, array $rows, array &$carrier, array &$projections, bool $currentRead): array
    {
        $frontier = [];
        foreach ($rows as $id => $_) if (isset($carrier[$id]) && $carrier[$id]['role'] !== 'source') $frontier[(int) $carrier[$id]['source_line_id']] = true;
        for ($depth = 0; $frontier !== []; ++$depth) {
            if ($depth >= 64) throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', 'Původ společné alokace obsahuje cyklus.', 409);
            $unknown = array_values(array_filter(array_keys($frontier), static fn (int $id): bool => !isset($carrier[$id])));
            if ($unknown === []) break;
            $batchIds = $this->carrierBatchIdsForLines($supplierId, $unknown, $currentRead);
            if ($batchIds === []) break;
            foreach ($this->projections($supplierId, $batchIds, $currentRead) as $batchId => $projection) $projections[$batchId] = $projection;
            $carrier = $this->carrierMap($projections);
            $next = [];
            foreach ($unknown as $lineId) if (isset($carrier[$lineId]) && $carrier[$lineId]['role'] !== 'source') $next[(int) $carrier[$lineId]['source_line_id']] = true;
            $frontier = $next;
        }
        $out = [];
        foreach ($rows as $id => $_) {
            $lineId = $id;
            $seen = [];
            while (isset($carrier[$lineId]) && $carrier[$lineId]['role'] !== 'source') {
                if (isset($seen[$lineId])) throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', 'Původ společné alokace obsahuje cyklus.', 409);
                $seen[$lineId] = true;
                $lineId = (int) $carrier[$lineId]['source_line_id'];
            }
            $out[$id] = $lineId;
        }
        return $out;
    }

    /** @param list<int> $lineIds @return list<int> */
    private function carrierBatchIdsForLines(int $supplierId, array $lineIds, bool $currentRead): array
    {
        if ($lineIds === []) return [];
        $marks = implode(',', array_fill(0, count($lineIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT DISTINCT COALESCE(b.id,c.batch_id) AS batch_id FROM journal_entry_lines l FORCE INDEX (PRIMARY)
            LEFT JOIN joint_allocation_batches b ON b.supplier_id=l.supplier_id AND b.journal_entry_id=l.entry_id
            LEFT JOIN joint_allocation_cancellations c ON c.supplier_id=l.supplier_id AND c.reversal_entry_id=l.entry_id
            WHERE l.supplier_id=? AND l.id IN ({$marks}) AND (b.id IS NOT NULL OR c.batch_id IS NOT NULL) ORDER BY batch_id" . $this->lock($currentRead));
        $stmt->execute([$supplierId, ...$lineIds]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param list<int> $lineIds
     * @param bool $complete chybějící řádek (i vyřazený filtrem definic účtů) je změněný podklad; jinak se jen vynechá
     * @return array<int,array<string,mixed>>
     */
    private function ledgerLinesByIds(int $supplierId, array $lineIds, bool $currentRead, bool $complete = true, string $rules = J6SourceRules::LATEST): array
    {
        $out = [];
        foreach (array_chunk($lineIds, 500) as $chunk) {
            if ($chunk === []) continue;
            $stmt = $this->db->pdo()->prepare(self::ledgerLinesSql(count($chunk)) . $this->lock($currentRead));
            $stmt->execute([$supplierId, ...$chunk]);
            $raw = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $origins = $this->journalOrigins($supplierId, $raw, $currentRead);
            foreach ($raw as $row) {
                $row['origin_type'] = $origins[(int) $row['entry_id']]['source_type'];
                $row['origin_id'] = $origins[(int) $row['entry_id']]['source_id'];
                $out[(int) $row['id']] = $row;
            }
        }
        // Až po filtru definic účtů: řádek alokace na účtu bez platné definice k datu se nedá doložit (starší čtečka
        // ho nenajde v deníku období a odmítne stejně), jinak by původ cíle tiše převzal cíl sám.
        if ($out !== []) $this->applyAccountDefinitions($supplierId, $out, $currentRead, $rules);
        if ($complete && count($out) !== count(array_unique($lineIds))) {
            throw NonprofitTaxSourceRepository::jointLineMissing('Původní řádek společné alokace není dohledatelný.', array_values(array_diff(array_unique($lineIds), array_keys($out))));
        }
        return $out;
    }

    /**
     * Řádky deníku podle id. Čte se od řádků po primárním klíči: bez pevného pořadí optimalizátor podle statistik tabulek
     * mohl začít od účtů a pro každý účet číst všechny řádky firmy na tom účtu (`idx_jel_supplier_account`) na každou stránku.
     */
    private static function ledgerLinesSql(int $count): string
    {
        return 'SELECT STRAIGHT_JOIN l.id,l.entry_id,l.line_no,l.account_id,l.side,l.signed_amount,l.amount_foreign,l.currency_code,l.fx_rate,
                    e.period_id,e.entry_date,e.source_type,e.source_id,e.reversed_by,a.account_code,a.account_type,a.tax_deductibility AS base_tax_deductibility
                FROM journal_entry_lines l FORCE INDEX (PRIMARY) JOIN journal_entries e FORCE INDEX (uq_je_supplier_id) ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
                JOIN chart_of_accounts a FORCE INDEX (uq_coa_supplier_id) ON a.supplier_id=l.supplier_id AND a.id=l.account_id
                WHERE l.supplier_id=? AND l.id IN (' . implode(',', array_fill(0, $count, '?')) . ') ORDER BY l.id';
    }

    /** @param array<int,array<string,mixed>> $rows @return array<int,bool> */
    private function purchaseDeductibility(int $supplierId, array $rows, bool $currentRead): array
    {
        $ids = [];
        foreach ($rows as $row) if (($row['origin_type'] ?? null) === 'purchase_invoice' && isset($row['origin_id'])) $ids[(int) $row['origin_id']] = (int) $row['origin_id'];
        if ($ids === []) return [];
        $out = [];
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare("SELECT id,tax_deductible FROM purchase_invoices WHERE supplier_id=? AND id IN ({$marks}) ORDER BY id" . $this->lock($currentRead));
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['id']] = (bool) $row['tax_deductible'];
        }
        return $out;
    }

    /** @param array<int,bool> $purchaseDeductibility */
    private function mandatoryNonDeductible(array $row, array $purchaseDeductibility): bool
    {
        return ($row['tax_deductibility'] ?? $row['base_tax_deductibility'] ?? null) === 'non_deductible'
            || (($row['origin_type'] ?? null) === 'purchase_invoice' && isset($row['origin_id']) && ($purchaseDeductibility[(int) $row['origin_id']] ?? true) === false);
    }

    /**
     * Neutrální řádky poolů zdrojů, které stránka obsahuje: zdroj nebo kompenzaci z řádků stránky i zdroje dávek, jejichž
     * řádky stránka zná. Pool zdroje tvoří všechny dávky období (starší čtečka je čte všechny), stránka ale načetla jen dávky
     * svých řádků: doplní se aktivní dávka zdroje (nárok) a zrušené dávky období se zdrojem v poolu (nárok se zrušením maže).
     * Jinak by výsledek závisel na hranici stránky (zdroj na jiné stránce než alokace, alokace zrušená a znovu provedená).
     * Všechny řádky poolů se ověří proti neměnné alokaci, i zdroj mimo období (starší čtečka ho ověřuje jako původ cíle).
     * Řádky období vybírá stejný filtr jako ledgerRows starší čtečky (datum, účty 5 a 6 bez 59; řádek bez platné definice účtu odmítne 409); zaúčtování
     * a vyřazení uzávěrky netřeba kontrolovat: zdroj alokace je podle JointAllocationSourceEligibility zaúčtovaný mimo
     * uzávěrku a otevření a zápisy alokace i jejího zrušení modul vždy zaúčtuje.
     *
     * @param array<int,array<string,mixed>> $rows @param array<int,array<int,array<string,mixed>>> $projections @return array<int,true>
     */
    private function neutralLines(int $supplierId, array $period, array $rows, array $projections, bool $currentRead, string $rules,
        array $cancelled): array
    {
        // $cancelled pokrývá dávky stránky. ultimateSourceIds přidává projekce jen řetězu alokací, který nevzniká: řádek
        // alokace ani zrušení podle JointAllocationSourceEligibility zdrojem další alokace být nemůže.
        $sources = array_fill_keys(array_keys($rows), true);
        $others = [];
        foreach ($projections as $projection) foreach ($projection as $line) {
            $source = (int) $line['source_line_id'];
            if (in_array($line['role'], NonprofitTaxSourceRepository::JOINT_POOL_ROLES, true) && !isset($cancelled[(int) $line['batch_id']])
                && !isset($sources[$source])) $others[$source] = $sources[$source] = true;
        }
        // Dávky zdrojů z řádků stránky načetl už pageBatchIds; dohledávají se jen zdroje mimo stránku.
        if ($others !== []) {
            $missing = $this->projections($supplierId, array_values(array_diff($this->poolBatchIds($supplierId, array_keys($others), $period, $currentRead),
                array_keys($projections))), $currentRead);
            $cancelled += $this->cancelledBatchIds($supplierId, $period, $missing, $currentRead, $rules);
            $projections += $missing;
        }
        $pool = [];
        foreach ($projections as $projection) foreach ($projection as $lineId => $line) {
            if (in_array($line['role'], NonprofitTaxSourceRepository::JOINT_POOL_ROLES, true) && !isset($cancelled[(int) $line['batch_id']])
                && isset($sources[(int) $line['source_line_id']])) $pool[(int) $lineId] = $line;
        }
        $periodLines = [];
        foreach ($pool === [] ? [] : $this->ledgerLinesByIds($supplierId, array_keys($pool), $currentRead, rules: $rules) as $lineId => $row) {
            NonprofitTaxSourceRepository::assertJointLedgerLine($row, $pool[$lineId]);
            if (self::inPeriod($row, $period)) $periodLines[$lineId] = $row;
        }
        return NonprofitTaxSourceRepository::neutralJointLineIds($projections, $periodLines, $cancelled);
    }

    /**
     * Dávky zrušené v témže období podle NonprofitTaxSourceRepository::cancelledJointBatchIds. Rozhoduje o celé dávce, proto
     * se čtou všechny její řádky alokačního zápisu i zrušení, i ty na jiných stránkách (výsledek nezávisí na hranici stránky).
     * Řádky v období se ověří proti neměnné alokaci jako ve starší čtečce.
     *
     * @param array<int,array<int,array<string,mixed>>> $projections @return array<int,true>
     */
    private function cancelledBatchIds(int $supplierId, array $period, array $projections, bool $currentRead, string $rules): array
    {
        if (!J6SourceRules::cancelledAllocations($rules)) return [];
        $lines = [];
        foreach ($projections as $projection) foreach ($projection as $lineId => $line) {
            if ($line['role'] !== 'source' && $line['status'] === 'cancelled') $lines[(int) $lineId] = $line;
        }
        if ($lines === []) return [];
        $periodLines = $dimensions = [];
        foreach ($this->ledgerLinesByIds($supplierId, array_keys($lines), $currentRead, false, $rules) as $lineId => $row) {
            if (!self::inPeriod($row, $period)) continue;
            NonprofitTaxSourceRepository::assertJointLedgerLine($row, $lines[$lineId]);
            $periodLines[$lineId] = $row;
        }
        foreach (array_chunk(array_keys($periodLines), 500) as $chunk) $dimensions += $this->dimensions($supplierId, $chunk, $currentRead);
        return NonprofitTaxSourceRepository::cancelledJointBatchIds($projections, $periodLines, $dimensions, $rules);
    }

    /** Řádek deníku období jako ve starší čtečce (datum, účty 5 a 6 bez 59; definice účtu filtruje ledgerLinesByIds). */
    private static function inPeriod(array $row, array $period): bool
    {
        return $row['entry_date'] >= $period['starts_on'] && $row['entry_date'] <= $period['ends_on']
            && NonprofitTaxSourceRepository::taxAccount($row['account_code']);
    }

    /**
     * Dávky poolů daných zdrojů v období (výběr období jako NonprofitTaxSourceRepository): aktivní dávka zdroje (nárok zdroje
     * má nejvýš jedna) a zrušené dávky se zdrojem mezi danými řádky. Nárok se zrušením maže a zdroje zrušené dávky jsou jen
     * v neměnném snímku (cancelledBatchSources).
     *
     * @param list<int> $sourceIds @return list<int>
     */
    private function poolBatchIds(int $supplierId, array $sourceIds, array $period, bool $currentRead): array
    {
        $batchIds = [];
        $wanted = array_fill_keys(array_map('intval', $sourceIds), true);
        foreach ($this->cancelledBatchSources($supplierId, $period) as $batchId => $sources) {
            foreach ($sources as $source) {
                if (isset($wanted[$source])) {
                    $batchIds[$batchId] = $batchId;
                    break;
                }
            }
        }
        // Souběh s provedením a zrušením alokace serializuje zámek období (lockPeriods); zámek nároků je pojistka i pro zápis
        // mimo službu alokací. Zrušení nalezených dávek zamkne ledgerProjectionsForBatches.
        foreach (array_chunk($sourceIds, 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT sc.batch_id FROM joint_allocation_source_claims sc
                    JOIN joint_allocation_batches b ON b.supplier_id=sc.supplier_id AND b.id=sc.batch_id
                    LEFT JOIN joint_allocation_cancellations c ON c.supplier_id=b.supplier_id AND c.batch_id=b.id
                    WHERE sc.supplier_id=? AND sc.line_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") AND b.journal_entry_id IS NOT NULL
                      AND " . self::POOL_DATES . "
                ORDER BY 1" . $this->lock($currentRead));
            $stmt->execute([$supplierId, ...$chunk, ...self::poolDateRange($period)]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $batchIds[(int) $id] = (int) $id;
        }
        ksort($batchIds, SORT_NUMERIC);
        return array_values($batchIds);
    }

    /** @return list<string> */
    private static function poolDateRange(array $period): array
    {
        return [$period['starts_on'], $period['ends_on'], $period['starts_on'], $period['ends_on']];
    }

    /**
     * Zrušené dávky období → zdrojové řádky z jejich neměnného snímku. Id zrušených dávek se čtou na každé stránce znovu
     * (bez snímku, levně), zdroje ze snímku jen jednou za život čtečky: snímek dávky se po zápisu nemění, takže zapamatované
     * zdroje nezastarají a pozdější zrušení se najde. Dřív se snímky všech zrušení firmy parsovaly na každé stránce.
     * Zrušení firmy jsou výjimečná oprava, sken podle firmy bez snímku je levný.
     *
     * @return array<int,list<int>>
     */
    private function cancelledBatchSources(int $supplierId, array $period): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT c.batch_id FROM joint_allocation_cancellations c
                JOIN joint_allocation_batches b ON b.supplier_id=c.supplier_id AND b.id=c.batch_id
                WHERE c.supplier_id=? AND c.reversal_entry_id IS NOT NULL AND b.journal_entry_id IS NOT NULL AND " . self::POOL_DATES . "
                ORDER BY c.batch_id");
        $stmt->execute([$supplierId, ...self::poolDateRange($period)]);
        return ($this->cancelledSources ??= new J6CancelledBatchSources($this->db))
            ->forBatches($supplierId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function lock(bool $currentRead): string
    {
        if ($currentRead && !$this->db->pdo()->inTransaction()) throw new \LogicException('Current snapshot reads require a transaction.');
        return $currentRead ? ' FOR UPDATE' : '';
    }

    private static function cents(string $amount): int
    {
        $value = bcmul($amount, '100', 0);
        if (bccomp($value, (string) PHP_INT_MAX) > 0 || bccomp($value, (string) PHP_INT_MIN) < 0) NonprofitTaxRules::invalid('Částka překračuje podporovaný rozsah.');
        return (int) $value;
    }
}

