<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Doklad, kterému zápisy deníku patří, včetně jejich storen a oprav. Dávková obdoba
 * {@see \MyInvoice\Service\Accounting\DocumentPostingGroup::owner()} rozšířená o interní doklady, ostatní
 * položky a řetěz oprav: storno i opravný zápis dvojice nesou druh zdroje původního zápisu, ale ne odkaz
 * na doklad (`source_id` je NULL).
 */
final class JournalEntryDocuments
{
    /** Druh, který deník nezná jako zdroj zápisu: interní doklad se účtuje jako ruční zápis. */
    public const INTERNAL_DOCUMENT = 'internal_document';
    /** Zdroje zápisu, které jsou dokladem s partnerem. Pohyb banky nebo pokladny doklad zápisu nezakryje. */
    private const DOCUMENTS = ['invoice', 'purchase_invoice', 'other_item'];
    /** Pojistka proti cyklu v datech; skutečné řetězy mají jednotky kroků. */
    private const MAX_DEPTH = 64;

    public function __construct(private readonly Connection $db) {}

    /**
     * Platí nejbližší doklad v řetězu oprav. Liší se to od soupisky ({@see JournalEntryRepository::documentSelection()}),
     * která bere začátek řetězu, jen když má vlastní doklad i opravný zápis. Doklad jednoho zápisu určuje postupně:
     * skupina zaúčtování (převzaté doklady s více zápisy), odkaz zápisu, interní doklad a ostatní položka převzatá
     * z jeho řádku. Zápisy bez dokladu ve výsledku nejsou. Patří sem i zápis společné alokace: může nést náklady více
     * dokladů a jeden vlastník by byl nepravdivý, soupiska ho proto dělí po řádcích ({@see JointAllocationLineOrigins}).
     *
     * S `$withPartner` se přeskočí interní doklad bez partnera, aby nezakryl doklad, který partnera má.
     *
     * @param array<int, array{source_type:string, source_id:?int}> $entries id zápisu => jeho vlastní zdroj
     * @return array<int, array{type:string, id:int}>
     */
    public function owners(int $supplierId, array $entries, bool $withPartner = false): array
    {
        $owners = $ends = [];
        $at = [];
        foreach ($entries as $id => $source) $at[$id] = ['id' => $id] + $source;
        for ($depth = 0; $at !== [] && $depth < self::MAX_DEPTH; ++$depth) {
            foreach ([$this->grouped(...), $this->linked(...), $this->internal(...), $this->originItems(...)] as $lookup) {
                $documents = $lookup($supplierId, array_column($at, null, 'id'), $withPartner);
                foreach ($at as $entry => $ancestor) {
                    if (!isset($documents[$ancestor['id']])) continue;
                    $owners[$entry] = $documents[$ancestor['id']];
                    unset($at[$entry]);
                }
            }
            $corrected = $this->corrected($supplierId, array_column($at, null, 'id'));
            foreach ($at as $entry => $ancestor) {
                if (isset($corrected[$ancestor['id']])) {
                    $at[$entry] = $corrected[$ancestor['id']];
                    continue;
                }
                if (in_array($ancestor['source_type'], self::DOCUMENTS, true)) $ends[$entry] = $ancestor;
                unset($at[$entry]);
            }
        }
        $detached = $this->detached($supplierId, array_column($ends, null, 'id'));
        foreach ($ends as $entry => $ancestor) {
            if (isset($detached[$ancestor['id']])) $owners[$entry] = $detached[$ancestor['id']];
        }
        return $owners;
    }

    /** @param array<int, mixed> $entries @return array<int, array{type:string, id:int}> */
    private function grouped(int $supplierId, array $entries): array
    {
        return self::documents($this->rows($supplierId, $entries, 'e.id AS entry_id, d.doc_type AS type, d.doc_id AS id',
            'STRAIGHT_JOIN journal_document_postings d FORCE INDEX (uq_jdp_entry) ON d.supplier_id = e.supplier_id AND d.entry_id = e.id'));
    }

    /** @param array<int, array{source_type:string, source_id:?int}> $entries @return array<int, array{type:string, id:int}> */
    private function linked(int $supplierId, array $entries): array
    {
        return array_map(static fn (array $entry): array => ['type' => $entry['source_type'], 'id' => $entry['source_id']],
            array_filter($entries, static fn (array $entry): bool => $entry['source_id'] !== null && in_array($entry['source_type'], self::DOCUMENTS, true)));
    }

    /** @param array<int, mixed> $entries @return array<int, array{type:string, id:int}> */
    private function internal(int $supplierId, array $entries, bool $withPartner): array
    {
        $documents = array_map(static fn (array $document): array => ['type' => self::INTERNAL_DOCUMENT, 'id' => $document['id']],
            (new InternalDocumentRepository($this->db))->forJournalEntries($supplierId, array_keys($entries)));
        if (!$withPartner || $documents === []) return $documents;
        $ids = array_values(array_unique(array_column($documents, 'id')));
        $stmt = $this->db->pdo()->prepare('SELECT id FROM internal_documents WHERE supplier_id = ? AND partner_id IS NOT NULL AND id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, ...$ids]);
        $partnered = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
        return array_filter($documents, static fn (array $document): bool => isset($partnered[$document['id']]));
    }

    /**
     * Ostatní položka převzatá ze zůstatku nemá vlastní zápis, její předpis leží v řádku tohoto zápisu
     * ({@see \MyInvoice\Service\Accounting\AccountingDocument\DocumentJournalEntries::otherItemOrigin()}), dokud ho
     * storno položky neuvolní. Zápis jí patří, jen když předpisy položek tvoří celou aspoň jednu jeho stranu
     * (518/321), a pro partnera musí být všechny téhož partnera. Položka z jednoho řádku souhrnného zápisu (mzdy,
     * počáteční stavy) o ostatních řádcích nic neříká. Porovnání po účtech zároveň vyřadí předpis, kterému řádek mezitím nesedí účtem nebo stranou.
     *
     * @param array<int, mixed> $entries
     * @return array<int, array{type:string, id:int}>
     */
    private function originItems(int $supplierId, array $entries, bool $withPartner): array
    {
        $origins = [];
        foreach ($this->rows($supplierId, $entries, 'e.id AS entry_id, a.side, a.account_id, SUM(a.amount) AS amount, MIN(o.id) AS id,
                MIN(COALESCE(o.partner_id, 0)) AS partner_from, MAX(COALESCE(o.partner_id, 0)) AS partner_to',
            "STRAIGHT_JOIN journal_settlement_allocations a FORCE INDEX (uq_jsa_line_doc) ON a.supplier_id = e.supplier_id AND a.entry_id = e.id
                    AND a.doc_type = 'other_item' AND a.kind = 'origin' AND a.released_on IS NULL
               STRAIGHT_JOIN other_items o FORCE INDEX (PRIMARY) ON o.id = a.doc_id AND o.supplier_id = a.supplier_id",
            'GROUP BY e.id, a.side, a.account_id') as $row) {
            $origins[(int) $row['entry_id']][$row['side']][(int) $row['account_id']] = $row;
        }
        $lines = [];
        foreach ($this->rows($supplierId, $origins, 'e.id AS entry_id, l.side, l.account_id, SUM(l.signed_amount) AS amount',
            'STRAIGHT_JOIN journal_entry_lines l FORCE INDEX (ix_jel_closing_by_entry) ON l.supplier_id = e.supplier_id AND l.entry_id = e.id',
            'GROUP BY e.id, l.side, l.account_id') as $row) {
            $lines[(int) $row['entry_id']][$row['side']][(int) $row['account_id']] = $row['amount'];
        }
        $out = [];
        foreach ($origins as $entry => $sides) {
            $items = array_merge(...array_map(array_values(...), array_values($sides)));
            if ($withPartner && count(array_unique([...array_column($items, 'partner_from'), ...array_column($items, 'partner_to')])) !== 1) continue;
            foreach ($sides as $side => $accounts) {
                if (array_column($accounts, 'amount', 'account_id') != ($lines[$entry][$side] ?? [])) continue;
                $out[$entry] = ['type' => 'other_item', 'id' => (int) min(array_column($accounts, 'id'))];
            }
        }
        return $out;
    }

    /**
     * Zápis, který opravný zápis stornuje nebo opravuje.
     *
     * @param array<int, mixed> $entries
     * @return array<int, array{id:int, source_type:string, source_id:?int}>
     */
    private function corrected(int $supplierId, array $entries): array
    {
        $columns = 'e.id AS entry_id, o.id, o.source_type, o.source_id';
        $rows = [
            ...$this->rows($supplierId, $entries, $columns, 'STRAIGHT_JOIN journal_entries o FORCE INDEX (idx_je_supplier_reversed_by)
                  ON o.supplier_id = e.supplier_id AND o.reversed_by = e.id'),
            ...$this->rows($supplierId, $entries, $columns, 'STRAIGHT_JOIN journal_pair_reversals r FORCE INDEX (idx_jpr_reversal)
                  ON r.supplier_id = e.supplier_id AND r.reversal_entry_id = e.id
               STRAIGHT_JOIN journal_entries o FORCE INDEX (PRIMARY) ON o.id = r.entry_id AND o.supplier_id = r.supplier_id'),
        ];
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['entry_id']] = ['id' => (int) $row['id'], 'source_type' => (string) $row['source_type'],
                'source_id' => $row['source_id'] === null ? null : (int) $row['source_id']];
        }
        return $out;
    }

    /**
     * Oprava dokladu v uzavřeném období původní zápis stornuje a odpojí ({@see JournalEntryRepository::detachSource()}),
     * odkaz na doklad pak zůstává jen v historii verzované tabulky. Platí poslední. Instalace, které verzování deníku
     * chybí ({@see \MyInvoice\Service\System\Schema\JournalVersioningSelfHeal}), historii nemá a dotaz by skončil chybou.
     *
     * @param array<int, mixed> $entries
     * @return array<int, array{type:string, id:int}>
     */
    private function detached(int $supplierId, array $entries): array
    {
        if ($entries === [] || !$this->versioned()) return [];
        return self::documents($this->rows($supplierId, $entries, 'e.id AS entry_id, e.source_type AS type, e.source_id AS id', '',
            'AND e.source_id IS NOT NULL ORDER BY e.id, e.row_end', 'FOR SYSTEM_TIME ALL'));
    }

    /**
     * Opačný směr k {@see detached()}: zápisy, které k dokladům kdy patřily a dnes na žádný doklad neodkazují. Kterému
     * dokladu zápis patří, rozhoduje dál {@see owners()} (platí poslední odkaz).
     *
     * @param list<int> $documentIds
     * @return list<int>
     */
    public function detachedEntries(int $supplierId, string $type, array $documentIds): array
    {
        if ($documentIds === [] || !$this->versioned()) return [];
        $out = [];
        foreach (array_chunk($documentIds, 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare('SELECT DISTINCT h.id FROM journal_entries FOR SYSTEM_TIME ALL h FORCE INDEX (idx_je_supplier_source)
                   JOIN journal_entries e FORCE INDEX (PRIMARY) ON e.id = h.id AND e.supplier_id = h.supplier_id AND e.source_id IS NULL
                  WHERE h.supplier_id = ? AND h.source_type = ? AND h.source_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute([$supplierId, $type, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(int) $id] = (int) $id;
        }
        return array_values($out);
    }

    private function versioned(): bool
    {
        return $this->db->pdo()->query("SELECT TABLE_TYPE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'journal_entries'")->fetchColumn() === 'SYSTEM VERSIONED';
    }

    /**
     * Dotaz řídí zápisy stránky a zbytek se dohledává celým klíčem indexu; s podmínkou přímo na dohledávané
     * tabulce by delší seznam `IN` četl podle statistik všechny řádky firmy.
     *
     * @param array<int, mixed> $entries klíčem je id zápisu
     * @return list<array<string, mixed>>
     */
    private function rows(int $supplierId, array $entries, string $columns, string $join, string $tail = '', string $versions = ''): array
    {
        if ($entries === []) return [];
        $in = implode(',', array_fill(0, count($entries), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT {$columns} FROM journal_entries {$versions} e FORCE INDEX (PRIMARY)
               {$join} WHERE e.supplier_id = ? AND e.id IN ({$in}) {$tail}");
        $stmt->execute([$supplierId, ...array_keys($entries)]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<array<string, mixed>> $rows @return array<int, array{type:string, id:int}> */
    private static function documents(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) $out[(int) $row['entry_id']] = ['type' => (string) $row['type'], 'id' => (int) $row['id']];
        return $out;
    }
}
