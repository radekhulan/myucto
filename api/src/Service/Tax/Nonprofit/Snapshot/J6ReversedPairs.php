<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Snapshot;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Repository\ReversedJournalPairs;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Tax\Nonprofit\NonprofitManualFundRelease;
use MyInvoice\Service\Tax\Return\JournalTaxOrigin;
use PDO;

/**
 * Neutrální stornovaný pár v podkladech J6 (od pravidel {@see J6SourceRules::REVERSED_PAIRS}; SSOT pro starší
 * i stránkovanou čtečku). Zápis a jeho storno celého zápisu v témže účetním období nic nepřinášejí ani nestojí, stejně
 * jako řádky společné alokace zrušené v témže období. Pár vybírá {@see ReversedJournalPairs::remainingEntriesSql()} s oknem
 * = účetní období: pravidlo hlavní knihy bez stornovaných zápisů, navíc se zápisem, jehož některé dvojice byly opravené před
 * stornem (stranou páru jsou jen jeho zbylé dvojice, „zápisem“ se dál rozumí tyto řádky). Neutrální je, jen když:
 * - se na každém účtu vyruší všechny řádky obou zápisů (storno s ručně změněnou částkou nebo účtem zůstává),
 * - se řádky výnosů a nákladů (5 a 6 bez 59) vyruší i v každé buňce J6 (účet, činnost, druh, režim a rozpad,
 *   {@see NonprofitTaxSourceRepository::jointCell()}): zrcadlo s jinou činností po stornu přeúčtovává mezi buňkami,
 * - čtečka čte všechny tyto řádky (účet má k datu obou zápisů platnou definici),
 * - žádný řádek není na účtu fondu ani zúčtování fondu (648): storno přijetí na fond a zúčtování fondu zpracovává vazba
 *   přijetí a zúčtování fondu (reversals, pairReversedReceipts, fundReleases), pár by se odečetl dvakrát,
 * - žádný řádek nepatří společné alokaci (zápis alokace nebo jejího zrušení, zdroj aktivní nebo zrušené alokace s datem do konce období):
 *   neutralitu alokace určuje pool zdroje a zrušení ({@see NonprofitTaxSourceRepository::neutralJointLineIds()}).
 * Pak jsou neutrální všechny řádky 5 a 6 bez 59 obou zápisů, jinak žádný. Uznatelnost řádku se neporovnává: účet, jehož
 * definice se mezi zápisy změnila, dával u zrušeného dokladu uznatelný originál a neuznatelné storno (nebo naopak) a zrušený
 * doklad tak měnil daňový základ; neutrální pár ho nemění, i když se základ proti dřívějším pravidlům liší.
 *
 * Stejně se posuzuje stornovaná dvojice jednoduchého zápisu a její zrcadlo v opravném zápisu
 * ({@see ReversedJournalPairs::correctedPairsSql()}): podmínky platí pro řádky dvojice, ostatní dvojice obou zápisů a nová
 * dvojice přeúčtování zůstávají. Storno v dalším období a storno s jinou částkou neutrální nejsou nikdy: výsledek roku nese
 * jen jednu polovinu páru, u jiné částky zbývá skutečný rozdíl. Jejich řádky se posuzují dál.
 */
final class J6ReversedPairs
{
    /**
     * Páry v jedné dávce dotazů: zápisy a řádky jdou do dotazů výčtem a rok s tisíci páry (hromadné storno importu) by
     * překročil limit 65 535 parametrů.
     */
    private const int PAIR_BATCH = 250;
    private const int LINE_BATCH = 500;

    private readonly J6CancelledBatchSources $cancelledSources;

    public function __construct(private readonly Connection $db, ?J6CancelledBatchSources $cancelledSources = null)
    {
        $this->cancelledSources = $cancelledSources ?? new J6CancelledBatchSources($db);
    }

    /**
     * Neutrální řádky párů období.
     *
     * @param array{id:int|string,starts_on:string,ends_on:string} $period
     * @param list<int>|null $originals jen páry celých zápisů s těmito originály (stránka); null = všechny páry období
     * @param list<int>|null $pairEntries jen stornované dvojice těchto zápisů (originál nebo opravný zápis); null = všechny
     * @return array<int,true> id řádků 5 a 6 bez 59
     */
    public function neutralLineIds(int $supplierId, array $period, ?array $originals, ?array $pairEntries, bool $currentRead): array
    {
        $out = [];
        foreach ($this->neutralBatches($supplierId, $period, $originals, $pairEntries, $currentRead) as $lineIds) $out += $lineIds;
        return $out;
    }

    /**
     * Má období neutrální pár, který čtečky čtou? Končí první dávkou, která ho obsahuje. Pár s původem v uzávěrce (storno
     * uzávěrkového zápisu minulého roku a jeho storno) čtečky vynechají podle {@see JournalTaxOrigin}, nerozhoduje proto.
     *
     * @param array{id:int|string,starts_on:string,ends_on:string} $period
     */
    public function exists(int $supplierId, array $period, bool $currentRead): bool
    {
        foreach ($this->neutralBatches($supplierId, $period, null, null, $currentRead) as $lineIds) {
            foreach (array_chunk(array_keys($lineIds), self::LINE_BATCH) as $chunk) {
                $stmt = $this->db->pdo()->prepare('WITH RECURSIVE ' . JournalTaxOrigin::cte($supplierId, $currentRead) . '
                    SELECT l.id FROM journal_entry_lines l FORCE INDEX (PRIMARY)
                    JOIN journal_entries e FORCE INDEX (uq_je_supplier_id) ON e.supplier_id = l.supplier_id AND e.id = l.entry_id
                    ' . JournalTaxOrigin::join() . '
                    WHERE l.supplier_id = ? AND l.id IN (' . self::marks($chunk) . ') AND ' . JournalTaxOrigin::includedSql() . '
                    LIMIT 1' . ($currentRead ? ' FOR UPDATE' : ''));
                $stmt->execute([$supplierId, ...$chunk, ClosingSourceId::STOCK_SLOT_BASE]);
                if ($stmt->fetchColumn() !== false) return true;
            }
        }
        return false;
    }

    /**
     * Neprázdné množiny neutrálních řádků po dávkách párů.
     *
     * @param list<int>|null $originals @param list<int>|null $pairEntries @return \Generator<int,array<int,true>>
     */
    private function neutralBatches(int $supplierId, array $period, ?array $originals, ?array $pairEntries, bool $currentRead): \Generator
    {
        // Zápis vedený v jiném období stránkovaná čtečka nečte, i když jeho datum do období patří.
        $periodId = (int) $period['id'];
        $window = [$supplierId, $period['starts_on'], $period['ends_on']];
        $pairs = [];
        if ($originals !== []) {
            foreach ($this->select(ReversedJournalPairs::remainingEntriesSql() . ' AND o.period_id = ?', [...ReversedJournalPairs::remainingEntriesParams(...$window), $periodId],
                'o.id', $originals, 'o.id', $currentRead) as $row) $pairs[] = [(int) $row['o_id'], (int) $row['s_id']];
        }
        // Zápis stránky může být originálem i opravným zápisem; dva dotazy, každý po svém indexu.
        foreach ($pairEntries === null ? ['pr.entry_id'] : ($pairEntries === [] ? [] : ['pr.entry_id', 'pr.reversal_entry_id']) as $column) {
            foreach ($this->select(ReversedJournalPairs::correctedPairsSql() . ' AND o.period_id = ?', [...ReversedJournalPairs::correctedPairsParams(...$window), $periodId],
                $column, $pairEntries, 'pr.entry_id, pr.pair_no', $currentRead) as $row) {
                $original = $row['o_id'] . ':' . $row['o_pair'];
                $pairs[$original] = [$original, $row['s_id'] . ':' . $row['s_pair']];
            }
        }
        foreach (array_chunk($pairs, self::PAIR_BATCH) as $batch) {
            $neutral = $this->neutralOfPairs($supplierId, $batch, $period['ends_on'], $currentRead);
            if ($neutral !== []) yield $neutral;
        }
    }

    /** @param list<int|string> $params @param list<int>|null $ids omezení sloupce výčtem @return list<array<string,mixed>> */
    private function select(string $sql, array $params, string $column, ?array $ids, string $order, bool $currentRead): array
    {
        if ($ids !== null) $sql .= " AND {$column} IN (" . self::marks($ids) . ')';
        $stmt = $this->db->pdo()->prepare($sql . ' ORDER BY ' . $order . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([...$params, ...($ids ?? [])]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<array{0:int|string,1:int|string}> $pairs nejvýš {@see PAIR_BATCH} párů @return array<int,true> */
    private function neutralOfPairs(int $supplierId, array $pairs, string $until, bool $currentRead): array
    {
        // Klíč strany `zápis` nebo `zápis:dvojice` začíná id zápisu.
        $sides = array_fill_keys(array_merge(...$pairs), true);
        $entryIds = array_values(array_unique(array_map('intval', array_keys($sides))));
        $lines = array_filter($this->lines($supplierId, $entryIds, $currentRead),
            static fn (array $line): bool => isset($sides[$line['entry_id']]) || isset($sides[$line['entry_id'] . ':' . $line['pair_no']]));
        $taxLineIds = array_keys(array_filter($lines, static fn (array $line): bool => NonprofitTaxSourceRepository::taxAccount($line['account_code'])));
        if ($taxLineIds === []) return [];
        // Dvojice originálu opravené před stornem celého zápisu: storno je nezrcadlí, posuzují se jako vlastní pár.
        $corrected = [];
        $originals = array_values(array_filter(array_column($pairs, 0), is_int(...)));
        if ($originals !== []) {
            foreach ($this->select('SELECT pr.entry_id, pr.pair_no FROM journal_pair_reversals pr FORCE INDEX (PRIMARY) WHERE pr.supplier_id = ?', [$supplierId],
                'pr.entry_id', $originals, 'pr.entry_id, pr.pair_no', $currentRead) as $row) $corrected[$row['entry_id'] . ':' . $row['pair_no']] = true;
        }
        return self::neutral($pairs, $lines, $corrected, $this->dimensions($supplierId, $taxLineIds, $currentRead),
            $this->jointLineIds($supplierId, $entryIds, array_keys($lines), $until, $currentRead), NonprofitManualFundRelease::fundAccount());
    }

    /**
     * Čistá část rozhodnutí (bez databáze).
     *
     * @param list<array{0:int|string,1:int|string}> $pairs originál a storno: `zápis`, nebo `zápis:dvojice`
     * @param array<int,array{entry_id:int|string,pair_no:int|string|null,account_id:int|string,account_code:string,side:string,signed_amount:string,defined:int|string|bool}> $lines
     *        všechny řádky zápisů párů podle id
     * @param array<string,true> $corrected dvojice `zápis:dvojice`, které do strany celého zápisu nepatří
     * @param array<int,array<string,mixed>> $dimensions členění řádků 5 a 6 podle id
     * @param array<int,true> $jointLineIds řádky společné alokace
     * @return array<int,true>
     */
    public static function neutral(array $pairs, array $lines, array $corrected, array $dimensions, array $jointLineIds, string $fundAccount): array
    {
        $byEntry = [];
        foreach ($lines as $id => $line) {
            $pair = $line['entry_id'] . ':' . $line['pair_no'];
            if (!isset($corrected[$pair])) $byEntry[(int) $line['entry_id']][(int) $id] = $line;
            if ($line['pair_no'] !== null) $byEntry[$pair][(int) $id] = $line;
        }
        $out = [];
        foreach ($pairs as [$original, $reversal]) {
            $members = ($byEntry[$original] ?? []) + ($byEntry[$reversal] ?? []);
            if (!isset($byEntry[$original], $byEntry[$reversal])) continue;
            $accounts = $cells = $tax = [];
            foreach ($members as $id => $line) {
                if (isset($jointLineIds[$id]) || NonprofitManualFundRelease::fundOrRelease($line['account_code'], $fundAccount)) continue 2;
                $value = self::cents((string) $line['signed_amount']) * ($line['side'] === 'debit' ? 1 : -1);
                $accounts[(int) $line['account_id']] = ($accounts[(int) $line['account_id']] ?? 0) + $value;
                if (!NonprofitTaxSourceRepository::taxAccount($line['account_code'])) continue;
                if (!(bool) $line['defined']) continue 2;
                $cell = (int) $line['account_id'] . '@' . NonprofitTaxSourceRepository::jointCell($dimensions[$id] ?? []);
                $cells[$cell] = ($cells[$cell] ?? 0) + $value;
                $tax[] = $id;
            }
            if (array_filter($accounts) !== [] || array_filter($cells) !== []) continue;
            foreach ($tax as $id) $out[$id] = true;
        }
        return $out;
    }

    /**
     * Všechny řádky zápisů párů. `defined` = účet má k datu zápisu platnou definici (stejný filtr jako ledgerRows starší
     * čtečky, AccountDefinitionRepository::journalJoin, a applyAccountDefinitions stránkované): účet s historií definic
     * platí od první účinnosti, řádek před ní čtečky vynechají a pár by pak nebyl vyrovnaný. Řádky se čtou po indexu
     * zápisu v pevném pořadí: se spojením na odvozenou tabulku definic přeskládal optimalizátor spojení a stránka
     * podkladů četla záznamy úměrně datům jiných firem.
     *
     * @param list<int> $entryIds @return array<int,array<string,mixed>>
     */
    private function lines(int $supplierId, array $entryIds, bool $currentRead): array
    {
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $stmt = $this->db->pdo()->prepare('SELECT STRAIGHT_JOIN l.id, l.entry_id, l.pair_no, l.account_id, l.side, l.signed_amount, e.entry_date, ca.account_code
            FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry)
            JOIN journal_entries e FORCE INDEX (uq_je_supplier_id) ON e.supplier_id = l.supplier_id AND e.id = l.entry_id
            JOIN chart_of_accounts ca FORCE INDEX (uq_coa_supplier_id) ON ca.supplier_id = l.supplier_id AND ca.id = l.account_id
            WHERE l.supplier_id = ? AND l.entry_id IN (' . self::marks($entryIds) . ')
            ORDER BY l.id' . $lock);
        $stmt->execute([$supplierId, ...$entryIds]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['id']] = $row;
        if ($out === []) return [];
        $accounts = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['account_id'], $out)));
        $stmt = $this->db->pdo()->prepare('SELECT account_id, MIN(effective_from) FROM accounting_account_definition_history
            WHERE supplier_id = ? AND account_id IN (' . self::marks($accounts) . ') GROUP BY account_id ORDER BY account_id' . $lock);
        $stmt->execute([$supplierId, ...$accounts]);
        $firstDefinition = array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        foreach ($out as &$row) {
            $from = $firstDefinition[(int) $row['account_id']] ?? null;
            $row['defined'] = $from === null || $from <= $row['entry_date'];
        }
        unset($row);
        return $out;
    }

    /**
     * Řádky zápisů párů, které patří společné alokaci: zápis alokace nebo zrušení, nárok aktivní dávky a zdroj zrušené
     * dávky (nárok se zrušením maže, zdroj zůstává jen v neměnném snímku dávky; zrušení jsou vzácná). Rozhoduje jen dávka
     * s datem do konce období: alokovat jde i řádek uzavřeného roku k datu v dalším roce a taková dávka v posuzovaném roce
     * kompenzaci ani cíle nemá. Bez data by změnila podklady potvrzeného posouzení.
     *
     * @param list<int> $entryIds @param list<int> $lineIds @return array<int,true>
     */
    private function jointLineIds(int $supplierId, array $entryIds, array $lineIds, string $until, bool $currentRead): array
    {
        $lock = $currentRead ? ' FOR UPDATE' : '';
        $marks = self::marks($entryIds);
        $stmt = $this->db->pdo()->prepare("SELECT l.id FROM journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry)
            WHERE l.supplier_id = ? AND l.entry_id IN ({$marks}) AND (
                l.entry_id IN (SELECT b.journal_entry_id FROM joint_allocation_batches b WHERE b.supplier_id = ? AND b.journal_entry_id IN ({$marks}))
                OR l.entry_id IN (SELECT c.reversal_entry_id FROM joint_allocation_cancellations c WHERE c.supplier_id = ? AND c.reversal_entry_id IN ({$marks})))
            ORDER BY l.id" . $lock);
        $stmt->execute([$supplierId, ...$entryIds, $supplierId, ...$entryIds, $supplierId, ...$entryIds]);
        $out = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        foreach (array_chunk($lineIds, self::LINE_BATCH) as $chunk) {
            $stmt = $this->db->pdo()->prepare('SELECT sc.line_id FROM joint_allocation_source_claims sc
                JOIN joint_allocation_batches b FORCE INDEX (PRIMARY) ON b.supplier_id = sc.supplier_id AND b.id = sc.batch_id AND b.target_date <= ?
                WHERE sc.supplier_id = ? AND sc.line_id IN (' . self::marks($chunk) . ') ORDER BY sc.line_id' . $lock);
            $stmt->execute([$until, $supplierId, ...$chunk]);
            $out += array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        }
        // Id všech zrušení firmy, ne jen období: zdroj z tohoto období mohla mít dávka zrušená později.
        // Zrušení jsou vzácná, k jejich dávkám se jde po primárním klíči.
        $stmt = $this->db->pdo()->prepare('SELECT c.batch_id FROM joint_allocation_cancellations c
            JOIN joint_allocation_batches b FORCE INDEX (PRIMARY) ON b.supplier_id = c.supplier_id AND b.id = c.batch_id AND b.target_date <= ?
            WHERE c.supplier_id = ? ORDER BY c.batch_id' . $lock);
        $stmt->execute([$until, $supplierId]);
        $wanted = array_fill_keys($lineIds, true);
        foreach ($this->cancelledSources->forBatches($supplierId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))) as $sources) {
            foreach ($sources as $source) if (isset($wanted[$source])) $out[$source] = true;
        }
        return $out;
    }

    /** Členění řádků pro buňku J6 (tvar jako ve čtečkách: `axes` podle osy, `splits`). @param list<int> $lineIds */
    private function dimensions(int $supplierId, array $lineIds, bool $currentRead): array
    {
        $out = [];
        foreach (array_chunk($lineIds, self::LINE_BATCH) as $chunk) {
            foreach (['journal_entry_line_dimensions' => false, 'journal_entry_line_dimension_splits' => true] as $table => $split) {
                $stmt = $this->db->pdo()->prepare("SELECT STRAIGHT_JOIN d.*, t.system_key FROM {$table} d FORCE INDEX (PRIMARY)
                    JOIN dimension_types t ON t.supplier_id = d.supplier_id AND t.id = d.dimension_type_id
                    WHERE d.supplier_id = ? AND d.line_id IN (" . self::marks($chunk) . ")
                      AND t.system_key IN ('activity','activity_kind','tax_regime')
                    ORDER BY d.line_id, d.dimension_type_id, d.dimension_value_id" . ($currentRead ? ' FOR UPDATE' : ''));
                $stmt->execute([$supplierId, ...$chunk]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if ($split) $out[(int) $row['line_id']]['splits'][] = $row;
                    else $out[(int) $row['line_id']]['axes'][$row['system_key']] = ['type_id' => (int) $row['dimension_type_id'], 'value_id' => (int) $row['dimension_value_id']];
                }
            }
        }
        return $out;
    }

    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private static function cents(string $amount): int
    {
        return (int) bcmul($amount, '100', 0);
    }
}
