<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\Allocation\JointAllocationJournalProof;
use MyInvoice\Service\Accounting\Allocation\JointAllocationKeyVersion;
use MyInvoice\Service\Accounting\JournalLineAmount;
use PDO;

/**
 * Zdrojový zápis každého řádku společné alokace a jejího zrušení, pro seskupení soupisky dokladů
 * ({@see JournalEntryRepository::documentSelection()}). Zápis alokace je v deníku ruční a může nést náklady
 * více dokladů, proto se původ určuje po řádcích, a to jen z uloženého a ověřeného plánu dávky.
 * Zdrojem alokace nemůže být jiná alokace (JointAllocationUseGuard), stačí tedy jeden krok.
 *
 * Do dotazu soupisky jdou jen čísla: dávka může mít desítky tisíc řádků a parametr musí zůstat malý.
 */
final readonly class JointAllocationLineOrigins
{
    /** Zápisy alokací (`source_entry` NULL, s protějškem ze zrušení) a jejich zdrojové zápisy. */
    public const ENTRIES = "JSON_TABLE(?, '$[*]' COLUMNS(
            entry_id BIGINT PATH '$.entry',
            counterpart_id BIGINT PATH '$.counterpart',
            source_entry BIGINT PATH '$.source',
            source_type VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.type',
            source_id BIGINT PATH '$.id'))";

    /** Řádky deníku, které přesně odpovídají plánu, a zdrojový zápis každého z nich. */
    public const LINES = "JSON_TABLE(?, '$[*]' COLUMNS(line_id BIGINT PATH '$[0]', source_entry BIGINT PATH '$[1]'))";

    /** Snímek nese celé zdrojové řádky i klíč, proto se dávky čtou po blocích omezených velikostí i počtem. */
    private const BLOCK_BYTES = 8 * 1024 * 1024;
    private const BLOCK_BATCHES = 200;

    public function __construct(private Connection $db) {}

    /**
     * Alokace, jejichž zápis nebo zrušení vybírá CTE `sel`. Null, když ve výběru žádná není. Dávka
     * s porušeným snímkem dá jen řádek zápisu bez zdrojů: zápis je alokace, ale jeho původ není doložený.
     *
     * @param string $with CTE s výběrem zápisů `sel` (id)
     * @param list<int|string> $params parametry `$with`
     * @return array{entries:string, lines:string}|null parametry pro {@see self::ENTRIES} a {@see self::LINES}
     */
    public function forSelection(int $supplierId, string $with, array $params): ?array
    {
        $pdo = $this->db->pdo();
        $any = $pdo->prepare('SELECT EXISTS(SELECT 1 FROM joint_allocation_batches WHERE supplier_id = ?)');
        $any->execute([$supplierId]);
        if (!(bool) $any->fetchColumn()) {
            return null;
        }
        $stmt = $pdo->prepare("WITH RECURSIVE {$with}
            SELECT b.id, OCTET_LENGTH(b.snapshot_json) AS size
              FROM (SELECT DISTINCT x.batch_id
                      FROM (SELECT id AS batch_id, journal_entry_id AS entry_id FROM joint_allocation_batches WHERE supplier_id = ? AND journal_entry_id IS NOT NULL
                            UNION ALL
                            SELECT batch_id, reversal_entry_id FROM joint_allocation_cancellations WHERE supplier_id = ? AND reversal_entry_id IS NOT NULL) x
                      JOIN sel ON sel.id = x.entry_id) picked_batches
              JOIN joint_allocation_batches b ON b.id = picked_batches.batch_id");
        $stmt->execute([...$params, $supplierId, $supplierId]);
        $entries = $lines = $block = [];
        $bytes = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $size) {
            if ($block !== [] && ($bytes + (int) $size > self::BLOCK_BYTES || count($block) >= self::BLOCK_BATCHES)) {
                $this->read($supplierId, $block, $entries, $lines);
                [$block, $bytes] = [[], 0];
            }
            $block[] = (int) $id;
            $bytes += (int) $size;
        }
        if ($block === []) {
            return null;
        }
        $this->read($supplierId, $block, $entries, $lines);
        return ['entries' => json_encode($entries, JSON_THROW_ON_ERROR), 'lines' => '[' . implode(',', $lines) . ']'];
    }

    /**
     * @param list<int> $ids
     * @param list<array<string,int|string>> $entries
     * @param list<string> $lines dvojice [řádek, zdrojový zápis] jako hotový JSON
     */
    private function read(int $supplierId, array $ids, array &$entries, array &$lines): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT b.id, b.supplier_id, b.key_version_id, b.target_date, b.preview_hash, b.snapshot_json, b.journal_entry_id, c.reversal_entry_id
              FROM joint_allocation_batches b
         LEFT JOIN joint_allocation_cancellations c ON c.batch_id = b.id AND c.supplier_id = b.supplier_id
             WHERE b.supplier_id = ? AND b.id IN (' . self::marks($ids) . ')');
        $stmt->execute([$supplierId, ...$ids]);
        $expected = [];
        while ($batch = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $plan = self::plan($batch);
            $pair = array_map('intval', array_filter([$batch['journal_entry_id'], $batch['reversal_entry_id']], static fn (mixed $id): bool => $id !== null));
            foreach ($pair as $i => $entry) {
                $counterpart = $pair[1 - $i] ?? null;
                $entries[] = ['entry' => $entry] + ($counterpart === null ? [] : ['counterpart' => $counterpart]);
                foreach ($plan['sources'] as $source) {
                    $entries[] = ['entry' => $entry] + $source;
                }
                $expected[$entry] = $plan['lines'][$i];
            }
        }
        if ($expected === []) {
            return;
        }
        // Řádek se páruje s plánem celým obsahem; co nesedí, zůstane bez zdroje.
        $stmt = $pdo->prepare('SELECT id, entry_id, line_no, account_id, side, amount, is_red_storno FROM journal_entry_lines
             WHERE supplier_id = ? AND entry_id IN (' . self::marks($expected) . ')');
        $stmt->execute([$supplierId, ...array_keys($expected)]);
        while ($line = $stmt->fetch(PDO::FETCH_ASSOC)) {
            [$content, $source] = $expected[(int) $line['entry_id']][(int) $line['line_no']] ?? [null, 0];
            if ($content === self::content($line)) {
                $lines[] = '[' . (int) $line['id'] . ',' . $source . ']';
            }
        }
    }

    /**
     * @param array<string,mixed> $batch
     * @return array{sources:array<int,array<string,int|string>>, lines:array{0:array<int,array{0:string,1:int}>, 1:array<int,array{0:string,1:int}>}}
     *   zdrojové zápisy a podle čísla řádku obsah se zdrojem, nejdřív alokace, pak její zrušení
     */
    private static function plan(array $batch): array
    {
        try {
            $snapshot = JointAllocationKeyVersion::decodeSnapshot($batch);
        } catch (JointAllocationException) {
            return ['sources' => [], 'lines' => [[], []]];
        }
        $rows = array_column($snapshot['source_lines'], null, 'id');
        $sources = $sourceOf = [];
        foreach ($snapshot['plan']['sources'] as $source) {
            $row = $rows[$source['source_line_id']] ?? null;
            $entry = $row === null ? 0 : (int) $row['entry_id'];
            if ($row !== null) {
                $sources[$entry] = ['source' => $entry, 'type' => (string) $row['source_type']]
                    + ($row['source_id'] === null ? [] : ['id' => (int) $row['source_id']]);
            }
            // Kompenzace a za ní cíle, stejné pořadí jako materializedLines().
            array_push($sourceOf, ...array_fill(0, 1 + count($source['targets']), $entry));
        }
        $applied = $cancelled = [];
        foreach (JointAllocationJournalProof::materializedLines($snapshot['plan'], (int) $batch['id'], $snapshot['type_ids']) as $no => $line) {
            if (($sourceOf[$no] ?? 0) === 0) {
                continue;
            }
            $applied[$no] = [self::content($line), $sourceOf[$no]];
            $cancelled[$no] = [self::content(JournalLineAmount::reversal($line)), $sourceOf[$no]];
        }
        return ['sources' => $sources, 'lines' => [$applied, $cancelled]];
    }

    /** @param array<string,mixed> $line */
    private static function content(array $line): string
    {
        return (int) $line['account_id'] . '|' . $line['side'] . '|' . bcadd((string) $line['amount'], '0', 2) . '|' . (empty($line['is_red_storno']) ? 0 : 1);
    }

    /** @param array<mixed> $values */
    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
