<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Filtrovaný průchod podklady pracovní plochy J6 po chunkech uloženého snímku. Každý chunk čte a ověřuje
 * volající (stejná stránka jako bez filtru, tedy i stejné ověření otisku); filtr jde jen přes řádky, ne do SQL,
 * protože podklad je uložený jako ověřované JSON chunky. Jedno volání přečte nejvýše SCAN_CHUNKS chunků
 * a vrátí kurzor, od kterého se pokračuje; stránka proto může mít méně řádků než limit i s dalším kurzorem.
 * Zjištění bez vlastního řádku v chunku (např. nejednoznačný zápis fondu, který řádkem podkladu není) patří
 * k období, ne k řádku: filtr je nezahodí a vrátí je jednou, na stránce, která chunk dočte.
 */
final readonly class J6SourceFilterScan
{
    /** Kolik chunků (po nejvýše 500 řádcích) jedno volání nejvýše přečte. */
    public const int SCAN_CHUNKS = 40;

    /** @param int $scanChunks rozpočet chunků na jedno volání (testy ho zmenšují, aby prošly hranici rozpočtu) */
    public function __construct(private Connection $db, private int $scanChunks = self::SCAN_CHUNKS)
    {
        if ($scanChunks < 1) throw new \InvalidArgumentException('Source filter scan budget is invalid.');
    }

    /**
     * @param callable(int):array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next_cursor:?int} $chunk
     *        ověřený chunk po daném pořadí (-1 = od začátku)
     * @param array{after_ordinal:int, row_offset:int} $position
     * @return array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next:?array{after_ordinal:int, row_offset:int}}
     */
    public function scan(callable $chunk, J6SourceFilter $filter, int $supplierId, ?int $draftId, array $position, int $limit): array
    {
        if ($limit < 1 || $limit > J6SourcePageContext::MAX_ROWS) throw new \InvalidArgumentException('Source filter limit is invalid.');
        if ($filter->decided !== null && $draftId === null) throw new \InvalidArgumentException('Decision filter needs a draft.');
        $after = $position['after_ordinal'];
        $offset = $position['row_offset'];
        $rows = $findings = [];
        $read = 0;
        while (true) {
            $page = $chunk($after);
            ++$read;
            $pageRows = $page['rows'];
            if ($offset > count($pageRows)) throw new \InvalidArgumentException('Page offset is invalid.');
            $decided = $filter->decided === null ? [] : $this->decided($supplierId, (int) $draftId, array_slice($pageRows, $offset));
            $rowLines = [];
            foreach ($pageRows as $row) if ($row['line_id'] !== null) $rowLines[$row['line_id']] = true;
            $lineFindings = $periodFindings = [];
            foreach ($page['findings'] as $finding) {
                $line = $finding['line_id'] ?? null;
                if ($line !== null && isset($rowLines[$line])) $lineFindings[$line][] = $finding;
                else $periodFindings[] = $finding;
            }
            for ($index = $offset, $count = count($pageRows); $index < $count; ++$index) {
                $row = $pageRows[$index];
                if (!$filter->matches($row, isset($decided[$row['id']]))) continue;
                if (count($rows) === $limit) return ['rows' => $rows, 'findings' => $findings, 'next' => ['after_ordinal' => $after, 'row_offset' => $index]];
                $rows[] = $row;
                foreach ($lineFindings[$row['line_id']] ?? [] as $finding) $findings[] = $finding;
            }
            // Chunk je dočtený (na této stránce, ne na předchozí přerušené limitem): jeho zjištění bez řádku jednou.
            array_push($findings, ...$periodFindings);
            if ($page['next_cursor'] === null) return ['rows' => $rows, 'findings' => $findings, 'next' => null];
            $after = $page['next_cursor'];
            $offset = 0;
            if ($read >= $this->scanChunks) return ['rows' => $rows, 'findings' => $findings, 'next' => ['after_ordinal' => $after, 'row_offset' => 0]];
        }
    }

    /**
     * Řádky chunku, ke kterým koncept má rozhodnutí; jeden dotaz po primárním klíči na chunk.
     *
     * @param list<array<string,mixed>> $rows
     * @return array<string,true>
     */
    private function decided(int $supplierId, int $draftId, array $rows): array
    {
        $ids = array_values(array_unique(array_column($rows, 'id')));
        if ($ids === []) return [];
        $stmt = $this->db->pdo()->prepare('SELECT source_id FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? AND source_id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, $draftId, ...$ids]);
        return array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }
}
