<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Filtrovaný průchod podklady pracovní plochy J6 po chunkech uloženého snímku. Každý chunk čte a ověřuje
 * volající (stejná stránka jako bez filtru, tedy i stejné ověření otisku); filtr jde jen přes řádky, ne do SQL,
 * protože podklad je uložený jako ověřované JSON chunky. Jedno volání přečte nejvýše SCAN_CHUNKS chunků (filtr jednoho
 * řádku navíc chunk podle rozsahu kurzorů) a vrátí kurzor, od kterého se pokračuje; stránka proto může mít méně řádků než limit i s dalším kurzorem.
 * Bez filtru jde touž cestou stránka pracovní plochy: každý řádek nese na stránce všechna svá zjištění.
 * Zjištění bez vlastního řádku v chunku (např. nejednoznačný zápis fondu, který řádkem podkladu není) patří
 * k období, ne k řádku: filtr je nezahodí a vrátí je právě jednou, za řádky svého chunku. Počítají se do limitu
 * stránky stejně jako řádky, takže řídký filtr přes mnoho chunků nevrátí neomezeně mnoho zjištění.
 */
final readonly class J6SourceFilterScan
{
    /** Kolik chunků (po nejvýše 500 řádcích) jedno volání nejvýše přečte. */
    public const int SCAN_CHUNKS = 40;

    /**
     * @param int $scanChunks rozpočet chunků na jedno volání (testy ho zmenšují, aby prošly hranici rozpočtu)
     * @param int $inBatch nejvýše tolik id v jednom dotazu `IN` ({@see J6InBatch}; testy ho zmenšují)
     */
    public function __construct(private Connection $db, private int $scanChunks = self::SCAN_CHUNKS, private int $inBatch = J6InBatch::SIZE)
    {
        if ($scanChunks < 1) throw new \InvalidArgumentException('Source filter scan budget is invalid.');
        J6InBatch::chunks([], $inBatch);
    }

    /**
     * @param callable(int):array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next_cursor:?int} $chunk
     *        ověřený chunk po daném pořadí (-1 = od začátku)
     * @param array{after_ordinal:int, row_offset:int} $position
     * @return array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next:?array{after_ordinal:int, row_offset:int}}
     */
    public function scan(callable $chunk, J6SourceFilter $filter, int $supplierId, ?int $draftId, array $position, int $limit, ?int $manifestId = null): array
    {
        if ($limit < 1 || $limit > J6SourcePageContext::MAX_ROWS) throw new \InvalidArgumentException('Source filter limit is invalid.');
        if ($filter->decided !== null && $draftId === null) throw new \InvalidArgumentException('Decision filter needs a draft.');
        if ($filter->accountId !== null) $filter = $filter->withAccounts($this->accountFamily($supplierId, $filter->accountId));
        if ($filter->sourceId !== null && $manifestId !== null) return $this->single($chunk, $filter, $supplierId, $draftId, $manifestId, $position);
        $after = $position['after_ordinal'];
        $offset = $position['row_offset'];
        $rows = $findings = [];
        $read = $items = 0;
        while (true) {
            $page = $chunk($after);
            ++$read;
            $pageRows = $page['rows'];
            $rowLines = [];
            foreach ($pageRows as $row) if ($row['line_id'] !== null) $rowLines[$row['line_id']] = true;
            $lineFindings = $periodFindings = [];
            foreach ($page['findings'] as $finding) {
                $line = $finding['line_id'] ?? null;
                if ($line !== null && isset($rowLines[$line])) $lineFindings[$line][] = $finding;
                else $periodFindings[] = $finding;
            }
            // Pozice v chunku: nejdřív řádky, za nimi zjištění bez řádku. Obojí je položka stránky (do limitu),
            // zjištění řádku jdou s ním navíc. Kurzor tak umí skončit i uprostřed zjištění bez řádku.
            $rowCount = count($pageRows);
            $total = $rowCount + count($periodFindings);
            if ($offset > $total) throw new \InvalidArgumentException('Page offset is invalid.');
            $decided = $filter->decided === null || $offset >= $rowCount ? [] : $this->decided($supplierId, (int) $draftId, array_slice($pageRows, $offset));
            for ($index = $offset; $index < $total; ++$index) {
                if ($index < $rowCount) {
                    $row = $pageRows[$index];
                    if (!$filter->matches($row, isset($decided[$row['id']]))) continue;
                    $rows[] = $row;
                    foreach ($lineFindings[$row['line_id']] ?? [] as $finding) $findings[] = $finding;
                } else {
                    $findings[] = $periodFindings[$index - $rowCount];
                }
                if (++$items < $limit) continue;
                // Plná stránka končí hned: kurzor ukazuje na další nepřečtenou pozici (následná stránka může být prázdná).
                if ($index + 1 < $total) return ['rows' => $rows, 'findings' => $findings, 'next' => ['after_ordinal' => $after, 'row_offset' => $index + 1]];
                return ['rows' => $rows, 'findings' => $findings,
                    'next' => $page['next_cursor'] === null ? null : ['after_ordinal' => $page['next_cursor'], 'row_offset' => 0]];
            }
            if ($page['next_cursor'] === null) return ['rows' => $rows, 'findings' => $findings, 'next' => null];
            $after = $page['next_cursor'];
            $offset = 0;
            if ($read >= $this->scanChunks) return ['rows' => $rows, 'findings' => $findings, 'next' => ['after_ordinal' => $after, 'row_offset' => 0]];
        }
    }

    /**
     * Filtr jednoho řádku podkladu (`source_id`): nejdřív chunk podle rozsahu kurzorů ({@see chunkOrdinals()}), bez
     * průchodu snímkem. Řádek, který rozsah nenajde (snímek ho nese, ale deník ho už nemá nebo má s jiným datem či zápisem,
     * nebo řádek v podkladu vůbec není), se dohledá průchodem snímkem se stejným rozpočtem chunků na volání jako
     * {@see scan()}: po vyčerpání rozpočtu vrátí prázdnou stránku s kurzorem, od kterého se pokračuje. Stránka nese řádek
     * a jeho zjištění (zjištění bez řádku k jednomu řádku nepatří); nalezením řádku průchod končí (řádek je ve snímku
     * nejvýš jednou). Chunk přečtený podle rozsahu se počítá do rozpočtu a průchod ho podruhé nečte (pokračuje jeho kurzorem).
     *
     * @return array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next:?array{after_ordinal:int, row_offset:int}}
     */
    private function single(callable $chunk, J6SourceFilter $filter, int $supplierId, ?int $draftId, int $manifestId, array $position): array
    {
        $empty = ['rows' => [], 'findings' => [], 'next' => null];
        if ($position['row_offset'] !== 0 || preg_match('/^line:([1-9][0-9]{0,18})$/D', (string) $filter->sourceId, $match) !== 1) return $empty;
        $line = (int) $match[1];
        $after = $position['after_ordinal'];
        $found = null;
        $read = 0;
        /** @var array<int,?int> $known pořadí před chunkem přečteným podle rozsahu => jeho kurzor dalšího chunku */
        $known = [];
        // Kurzor pokračování ukazuje vždy za přečtený chunk (pořadí ≥ 0), hledání podle rozsahu je jen na začátku.
        if ($after === -1) {
            foreach ($this->chunkOrdinals($supplierId, $manifestId, [$line]) as $ordinal => $_) {
                $page = $chunk($ordinal - 1);
                ++$read;
                $found = self::lineOf($page, $line);
                if ($found !== null) break;
                $known[$ordinal - 1] = $page['next_cursor'];
            }
        }
        while ($found === null) {
            if (array_key_exists($after, $known)) {
                $next = $known[$after];
            } else {
                // Kurzor pokračování musí ukazovat za přečtený chunk (jinak by další volání hledalo podle rozsahu znovu),
                // proto se první chunk snímku čte i po vyčerpání rozpočtu hledáním podle rozsahu.
                if ($read >= $this->scanChunks && $after !== -1) return ['rows' => [], 'findings' => [], 'next' => ['after_ordinal' => $after, 'row_offset' => 0]];
                $page = $chunk($after);
                ++$read;
                $found = self::lineOf($page, $line);
                if ($found !== null) break;
                $next = $page['next_cursor'];
            }
            if ($next === null) return $empty;
            $after = $next;
        }
        $decided = $filter->decided === null ? [] : $this->decided($supplierId, (int) $draftId, [$found['row']]);
        if (!$filter->matches($found['row'], isset($decided[$found['row']['id']]))) return $empty;
        return ['rows' => [$found['row']], 'findings' => $found['findings'], 'next' => null];
    }

    /**
     * Řádek deníku v chunku i s jeho zjištěními, nebo null.
     *
     * @param array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>} $page
     * @return ?array{row:array<string,mixed>, findings:list<array<string,mixed>>}
     */
    private static function lineOf(array $page, int $line): ?array
    {
        foreach ($page['rows'] as $row) {
            if ($row['line_id'] !== $line) continue;
            return ['row' => $row, 'findings' => array_values(array_filter($page['findings'],
                static fn (array $finding): bool => ($finding['line_id'] ?? null) === $line))];
        }
        return null;
    }

    /**
     * Řádky podkladu podle řádků deníku: z každého chunku, jehož rozsah kurzorů řádek obsahuje, jeden ověřený průchod.
     * Klíč řádku (datum, zápis) se bere z dnešního deníku. Řádek, který snímek nese, ale deník ho už nemá nebo má jinak
     * (smazaný nebo odúčtovaný zápis, změněné datum či zápis), se v nalezených chunkách neobjeví: pak se dohledá průchodem
     * zbylými chunky snímku s rozpočtem {@see SCAN_CHUNKS} chunků ({@see movedRows()}, skončí, jakmile jsou nalezené všechny
     * řádky). Průchod si drží jen nalezené řádky; chunky čte přes `$stream` (bez paměti volajícího, jinak by v paměti skončil
     * celý snímek) a chunk už přečtený podle rozsahu nečte znovu (pokračuje jeho kurzorem).
     *
     * @param callable(int):array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next_cursor:?int} $chunk
     *        čtení chunků podle rozsahu (volající si je smí pamatovat)
     * @param ?callable(int):array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next_cursor:?int} $stream
     *        čtení chunků při průchodu snímkem, které si nic nepamatuje; null = `$chunk`
     * @param list<int> $lineIds
     * @param ?callable():array<int,array{row:array<string,mixed>, findings:list<array<string,mixed>>}> $moved místo průchodu
     *        snímkem řádky, které podle rozsahu najít nejde ({@see movedRows()}, volající si je smí pamatovat pro více hledání)
     * @return array<int,array{row:array<string,mixed>, findings:list<array<string,mixed>>}>
     */
    public function rowsByLine(callable $chunk, int $supplierId, int $manifestId, array $lineIds, ?callable $stream = null, ?callable $moved = null): array
    {
        $wanted = array_fill_keys($lineIds, true);
        $out = [];
        /** @var array<int,?int> $read pořadí před přečteným chunkem => jeho kurzor dalšího chunku */
        $read = [];
        $take = static function (array $page) use (&$out, $wanted): void {
            foreach ($page['rows'] as $row) {
                if (isset($wanted[$row['line_id']]) && !isset($out[$row['line_id']])) $out[$row['line_id']] = ['row' => $row, 'findings' => []];
            }
            foreach ($page['findings'] as $finding) {
                $line = $finding['line_id'] ?? null;
                if ($line !== null && isset($out[$line])) $out[$line]['findings'][] = $finding;
            }
        };
        foreach ($this->chunkOrdinals($supplierId, $manifestId, array_keys($wanted)) as $ordinal => $_) {
            $page = $chunk($ordinal - 1);
            $take($page);
            $read[$ordinal - 1] = $page['next_cursor'];
        }
        if ($moved !== null && count($out) < count($wanted)) {
            $other = $moved();
            foreach ($wanted as $line => $_) if (!isset($out[$line]) && isset($other[$line])) $out[$line] = $other[$line];
            return $out;
        }
        $stream ??= $chunk;
        $after = -1;
        $spent = 0;
        while (count($out) < count($wanted)) {
            if (array_key_exists($after, $read)) {
                $next = $read[$after];
            } else {
                if (++$spent > $this->scanChunks) throw J6DraftAvailability::staleSources();
                $page = $stream($after);
                $take($page);
                $next = $page['next_cursor'];
                unset($page);
            }
            if ($next === null) break;
            $after = $next;
        }
        return $out;
    }

    /**
     * Řádky snímku, které {@see rowsByLine()} podle rozsahu nenajde: dnešní deník je nemá, nebo je má s jiným datem či zápisem
     * (klíč chunku). Jeden průchod snímkem přes `$stream` a dotaz po primárním klíči na chunk (po dávkách {@see J6InBatch}); drží jen tyto řádky,
     * ne chunky. Ostatní řádky snímku leží v chunku, jehož rozsah obsahuje jejich dnešní klíč.
     *
     * Průchod čte nejvýš {@see SCAN_CHUNKS} chunků (rozpočet konstruktoru), práce na požadavek tak nezávisí na velikosti snímku.
     * Delší snímek skončí chybou zastaralých podkladů (409 `nonprofit_tax_draft_source_stale`), ne kurzorem pokračování:
     * řádek konceptu, který deník už nemá nebo má jinak, znamená, že se deník od snímku změnil, a náhled i potvrzení
     * týž koncept odmítnou týmž kódem (J6DraftAvailability::staleSources). Nápravou je obnova konceptu, ne další stránka.
     *
     * @param callable(int):array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next_cursor:?int} $stream
     * @return array<int,array{row:array<string,mixed>, findings:list<array<string,mixed>>}>
     */
    public function movedRows(callable $stream, int $supplierId): array
    {
        $out = [];
        $after = -1;
        $spent = 0;
        do {
            if (++$spent > $this->scanChunks) throw J6DraftAvailability::staleSources();
            $page = $stream($after);
            $ids = array_map(static fn (array $row): int => (int) $row['line_id'], $page['rows']);
            $journal = [];
            foreach ($this->journalLines($supplierId, $ids) as $line) $journal[(int) $line['id']] = [(string) $line['entry_date'], (int) $line['entry_id']];
            foreach ($page['rows'] as $row) {
                $line = (int) $row['line_id'];
                if (!isset($out[$line]) && ($journal[$line] ?? null) !== [(string) ($row['date'] ?? ''), (int) ($row['entry_id'] ?? 0)]) $out[$line] = ['row' => $row, 'findings' => []];
            }
            foreach ($page['findings'] as $finding) {
                $line = $finding['line_id'] ?? null;
                if ($line !== null && isset($out[$line])) $out[$line]['findings'][] = $finding;
            }
            $after = $page['next_cursor'];
            unset($page);
        } while ($after !== null);
        return $out;
    }

    /**
     * Pořadí chunků snímku, jejichž rozsah (první a poslední kurzor: datum, zápis, řádek) obsahuje některý z řádků
     * deníku podle jeho data a zápisu. Snímek je řazený podle téhož klíče, takže řádek leží nejvýš v jednom chunku.
     * Řádky deníku po primárním klíči (po dávkách {@see J6InBatch}) a jeden dotaz na kurzory chunků manifestu bez obsahu (index (firma, manifest, pořadí)).
     *
     * @param list<int> $lineIds
     * @return array<int,true>
     */
    private function chunkOrdinals(int $supplierId, int $manifestId, array $lineIds): array
    {
        if ($lineIds === []) return [];
        $keys = array_map(static fn (array $row): array => [(string) $row['entry_date'], (int) $row['entry_id'], (int) $row['id']],
            $this->journalLines($supplierId, $lineIds));
        if ($keys === []) return [];
        $stmt = $this->db->pdo()->prepare('SELECT mc.ordinal, c.first_cursor_json, c.last_cursor_json FROM nonprofit_tax_snapshot_manifest_chunks mc
            JOIN nonprofit_tax_snapshot_chunks c ON c.supplier_id=mc.supplier_id AND c.id=mc.chunk_id
            WHERE mc.supplier_id=? AND mc.manifest_id=? ORDER BY mc.ordinal');
        $stmt->execute([$supplierId, $manifestId]);
        $key = static function (?string $json): ?array {
            if ($json === null) return null;
            $cursor = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            return [(string) $cursor['entry_date'], (int) $cursor['entry_id'], (int) $cursor['line_id']];
        };
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $chunk) {
            $first = $key($chunk['first_cursor_json']);
            $last = $key($chunk['last_cursor_json']);
            foreach ($keys as $line) {
                // Chunk bez kurzorů (prázdný průchod) řádek nenese; jinak rozhoduje rozsah klíče.
                if ($first !== null && $last !== null && ($first <=> $line) <= 0 && ($line <=> $last) <= 0) $out[(int) $chunk['ordinal']] = true;
            }
        }
        return $out;
    }

    /**
     * Datum a zápis řádků deníku po primárním klíči, po dávkách {@see J6InBatch}.
     *
     * @param list<int> $lineIds
     * @return list<array{id:int|string, entry_date:string, entry_id:int|string}>
     */
    private function journalLines(int $supplierId, array $lineIds): array
    {
        $out = [];
        foreach (J6InBatch::chunks($lineIds, $this->inBatch) as $batch) {
            $stmt = $this->db->pdo()->prepare('SELECT l.id, e.entry_date, l.entry_id FROM journal_entry_lines l
                JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
                WHERE l.supplier_id=? AND l.id IN (' . J6InBatch::marks($batch) . ')');
            $stmt->execute([$supplierId, ...$batch]);
            array_push($out, ...$stmt->fetchAll(PDO::FETCH_ASSOC));
        }
        return $out;
    }

    /**
     * Zvolený účet a všechny jeho analytiky podle stromu účtového rozvrhu firmy (`parent_id`). Kód analytiky
     * není vázaný na kód syntetiky (501.100 i 501100), proto rozhoduje vazba na nadřazený účet, ne prefix kódu.
     * Zvolený účet patří do výběru vždy, i když v rozvrhu už není (řádky snímku ho nesou dál).
     * `parent_id` plní všechny cesty, které analytiku zakládají: ruční založení (parent povinný), import osnovy CSV
     * (sloupec nadřízeného účtu), převody MoneyS3/Pohoda/Premier/STEREO přes ChartAccountCreator::createAnalytic,
     * ABRA (bez syntetiky analytiku odmítne), převod MyÚčta (přemapuje FK fk_coa_parent) i automatické analytiky
     * banky, pokladny a karet. Náhradní shoda podle prefixu kódu proto není potřeba a byla by nejednoznačná
     * (501 vs. 5011 jiné syntetiky).
     *
     * @return list<int>
     */
    private function accountFamily(int $supplierId, int $accountId): array
    {
        $stmt = $this->db->pdo()->prepare('WITH RECURSIVE family AS (
                SELECT id FROM chart_of_accounts WHERE supplier_id=? AND parent_id=?
                UNION SELECT c.id FROM chart_of_accounts c JOIN family f ON c.parent_id=f.id WHERE c.supplier_id=?
            ) SELECT id FROM family');
        $stmt->execute([$supplierId, $accountId, $supplierId]);
        return array_values(array_unique([$accountId, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))]));
    }

    /**
     * Řádky chunku, ke kterým koncept má rozhodnutí; dotazy po primárním klíči po dávkách {@see J6InBatch}.
     *
     * @param list<array<string,mixed>> $rows
     * @return array<string,true>
     */
    private function decided(int $supplierId, int $draftId, array $rows): array
    {
        $out = [];
        foreach (J6InBatch::chunks(array_values(array_unique(array_column($rows, 'id'))), $this->inBatch) as $ids) {
            $stmt = $this->db->pdo()->prepare('SELECT source_id FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? AND source_id IN ('
                . J6InBatch::marks($ids) . ')');
            $stmt->execute([$supplierId, $draftId, ...$ids]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(string) $id] = true;
        }
        return $out;
    }
}
