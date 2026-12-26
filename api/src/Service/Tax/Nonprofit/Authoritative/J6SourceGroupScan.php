<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Skupiny řádků podkladu konceptu J6 pro rozhodnutí po skupinách (#402 bod 6), po chuncích uloženého snímku.
 *
 * Klíč skupiny skládá jen {@see J6SourceGroupKey}, souhrn i seznam řádků skupiny jdou týmž průchodem, takže se počty
 * shodují. Jedno volání přečte nejvýše SCAN_CHUNKS chunků a vrátí kurzor pokračování; souhrn je proto částečný
 * a klient části sčítá podle klíče (čisté sčítání počtů a částek, nic nepočítá z řádků). Na chunk jde jeden dotaz
 * na rozhodnutí konceptu po primárním klíči (řádků chunku je nejvýše 500, dávka `IN` {@see J6InBatch} je větší).
 * Chunky čte a ověřuje volající ({@see J6AssessmentDraftQueryService::sourceChunks()}); rozhodnutí patří k revizi
 * konceptu, kterou volající po průchodu ověří.
 */
final readonly class J6SourceGroupScan
{
    /** Kolik chunků (po nejvýše 500 řádcích) jedno volání nejvýše přečte. */
    public const int SCAN_CHUNKS = 40;

    /** Nejvýše tolik řádků vrátí jedna stránka seznamu skupiny (= dávka PATCH rozhodnutí). */
    public const int MAX_ROWS = 500;

    /**
     * @param int $scanChunks rozpočet chunků na jedno volání (testy ho zmenšují, aby prošly hranici rozpočtu)
     * @param int $rowLimit strop řádků stránky seznamu skupiny (testy ho zmenšují)
     */
    public function __construct(private Connection $db, private int $scanChunks = self::SCAN_CHUNKS, private int $rowLimit = self::MAX_ROWS)
    {
        if ($scanChunks < 1) throw new \InvalidArgumentException('Source group scan budget is invalid.');
        if ($rowLimit < 1 || $rowLimit > self::MAX_ROWS) throw new \InvalidArgumentException('Source group row limit is invalid.');
    }

    /**
     * Částečný souhrn skupin od chunku za pořadím `$after` (-1 = od začátku).
     *
     * Skupina: `key` ({@see J6SourceGroupKey::encode()}) a jeho pole, `account_code`, `rows`, `amount_cents` (součet
     * částek řádků), `decided` (řádky s rozhodnutím konceptu), `writable` (nerozhodnuté bez výjimky = co skupinový zápis
     * zapíše), `exceptions` (důvod => počet řádků), `titles` a `cohorts` (rozhodnutý titul / kohorta => počet řádků).
     * `$watch` vybere skupiny (podle klíče a účtu), jejichž id řádků chce volající znát: `watched` (klíč skupiny => id řádků části).
     * `declared_cohorts` = doložené kohorty druhů činnosti skupin této části (druh činnosti => seznam kohort konceptu).
     *
     * @param callable(int):array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next_cursor:?int} $chunk
     * @param ?callable(array<string,mixed>):bool $watch
     * @return array{groups:list<array<string,mixed>>, declared_cohorts:array<int,list<string>>, watched:array<string,list<string>>, next:?int}
     */
    public function summary(callable $chunk, int $supplierId, int $draftId, int $after, ?callable $watch = null): array
    {
        if ($after < -1) throw new \InvalidArgumentException('Source group cursor is invalid.');
        $groups = [];
        $watched = [];
        $read = 0;
        while (true) {
            $page = $chunk($after);
            ++$read;
            $findings = self::findingCodes($page['findings']);
            $decisions = $this->decisions($supplierId, $draftId, array_column($page['rows'], 'id'));
            foreach ($page['rows'] as $row) {
                $key = J6SourceGroupKey::of($row);
                $encoded = J6SourceGroupKey::encode($key);
                if (!isset($groups[$encoded])) {
                    $groups[$encoded] = ['key' => $encoded] + $key + ['account_code' => $row['account_code'] ?? null, 'rows' => 0,
                        'amount_cents' => 0, 'decided' => 0, 'writable' => 0, 'exceptions' => [], 'titles' => [], 'cohorts' => []];
                    if ($watch !== null && $watch($groups[$encoded])) $watched[$encoded] = [];
                }
                if (isset($watched[$encoded])) $watched[$encoded][] = (string) $row['id'];
                $group = &$groups[$encoded];
                ++$group['rows'];
                $group['amount_cents'] += (int) $row['amount_cents'];
                $exception = J6SourceGroupKey::exception($row, $findings[$row['line_id'] ?? 0] ?? []);
                if ($exception !== null) $group['exceptions'][$exception] = ($group['exceptions'][$exception] ?? 0) + 1;
                $decision = $decisions[(string) $row['id']] ?? null;
                if ($decision !== null) {
                    ++$group['decided'];
                    if ($decision['title'] !== null) $group['titles'][$decision['title']] = ($group['titles'][$decision['title']] ?? 0) + 1;
                    if ($decision['cohort'] !== null) $group['cohorts'][$decision['cohort']] = ($group['cohorts'][$decision['cohort']] ?? 0) + 1;
                } elseif ($exception === null) {
                    ++$group['writable'];
                }
                unset($group);
            }
            $next = $page['next_cursor'];
            if ($next === null || $read >= $this->scanChunks) break;
            $after = $next;
        }
        ksort($groups, SORT_STRING);
        $kinds = array_values(array_unique(array_filter(array_column($groups, 'activity_kind_id'), 'is_int')));
        return ['groups' => array_values($groups), 'declared_cohorts' => $this->declaredCohorts($supplierId, $draftId, $kinds),
            'watched' => $watched, 'next' => $next];
    }

    /**
     * Řádky jedné skupiny od pozice `$position` (`after_ordinal` -1 = od začátku, `row_offset` v chunku): `source_id`,
     * `decision_hash` (otisk uloženého rozhodnutí, null = nerozhodnuto) a `exception` ({@see J6SourceGroupKey::exception()}).
     * `$undecidedOnly` vynechá rozhodnuté řádky. Stránka skončí po `MAX_ROWS` řádcích nebo po rozpočtu chunků, i když
     * má méně řádků (kurzor pokračuje); `next` null = skupina je celá.
     *
     * @param callable(int):array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next_cursor:?int} $chunk
     * @param array{branch:string, account_id:int, activity:?string, activity_kind_id:?int, tax_regime:?string} $key
     * @param array{after_ordinal:int, row_offset:int} $position
     * @return array{rows:list<array{source_id:string, decision_hash:?string, exception:?string}>, next:?array{after_ordinal:int, row_offset:int}}
     */
    public function rows(callable $chunk, int $supplierId, int $draftId, array $key, bool $undecidedOnly, array $position): array
    {
        $after = $position['after_ordinal'];
        $offset = $position['row_offset'];
        if ($after < -1 || $offset < 0) throw new \InvalidArgumentException('Source group cursor is invalid.');
        $wanted = J6SourceGroupKey::encode($key);
        $out = [];
        $read = 0;
        while (true) {
            $page = $chunk($after);
            ++$read;
            $pageRows = $page['rows'];
            $count = count($pageRows);
            if ($offset > $count) throw new \InvalidArgumentException('Source group cursor is invalid.');
            $matching = [];
            for ($index = $offset; $index < $count; ++$index) {
                if (J6SourceGroupKey::encode(J6SourceGroupKey::of($pageRows[$index])) === $wanted) $matching[$index] = $pageRows[$index];
            }
            $findings = $matching === [] ? [] : self::findingCodes($page['findings']);
            $decisions = $this->decisions($supplierId, $draftId, array_column($matching, 'id'));
            foreach ($matching as $index => $row) {
                $decision = $decisions[(string) $row['id']] ?? null;
                if ($undecidedOnly && $decision !== null) continue;
                $out[] = ['source_id' => (string) $row['id'], 'decision_hash' => $decision['record_hash'] ?? null,
                    'exception' => J6SourceGroupKey::exception($row, $findings[$row['line_id'] ?? 0] ?? [])];
                if (count($out) < $this->rowLimit) continue;
                if ($index + 1 < $count) return ['rows' => $out, 'next' => ['after_ordinal' => $after, 'row_offset' => $index + 1]];
                return ['rows' => $out, 'next' => $page['next_cursor'] === null ? null : ['after_ordinal' => $page['next_cursor'], 'row_offset' => 0]];
            }
            if ($page['next_cursor'] === null) return ['rows' => $out, 'next' => null];
            $after = $page['next_cursor'];
            $offset = 0;
            if ($read >= $this->scanChunks) return ['rows' => $out, 'next' => ['after_ordinal' => $after, 'row_offset' => 0]];
        }
    }

    /**
     * Kódy zjištění podle řádku deníku. Zjištění bez řádku (patří k období) žádný řádek z rozhodnutí nevyřazují.
     *
     * @param list<array<string,mixed>> $findings
     * @return array<int,list<string>>
     */
    private static function findingCodes(array $findings): array
    {
        $out = [];
        foreach ($findings as $finding) {
            $line = $finding['line_id'] ?? null;
            if (is_int($line)) $out[$line][] = (string) ($finding['code'] ?? '');
        }
        return $out;
    }

    /**
     * Rozhodnutí konceptu k řádkům chunku: otisk, titul a kohorta. Jeden dotaz po primárním klíči na chunk.
     *
     * @param list<mixed> $sourceIds
     * @return array<string,array{record_hash:string, title:?string, cohort:?string}>
     */
    private function decisions(int $supplierId, int $draftId, array $sourceIds): array
    {
        $ids = array_values(array_unique(array_map('strval', $sourceIds)));
        $out = [];
        foreach (J6InBatch::chunks($ids) as $batch) {
            $stmt = $this->db->pdo()->prepare("SELECT source_id, record_hash, JSON_VALUE(payload_json, '$.title') AS title,
                JSON_VALUE(payload_json, '$.cohort') AS cohort FROM nonprofit_tax_draft_decisions
                WHERE supplier_id=? AND draft_id=? AND source_id IN (" . J6InBatch::marks($batch) . ')');
            $stmt->execute([$supplierId, $draftId, ...$batch]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $out[(string) $row['source_id']] = ['record_hash' => (string) $row['record_hash'],
                    'title' => self::text($row['title']), 'cohort' => self::text($row['cohort'])];
            }
        }
        return $out;
    }

    /**
     * Doložené cenové kohorty druhů činnosti v konceptu (`cohorts` doložení činnosti), jeden dotaz po primárním klíči.
     * Záznam konceptu je uložený jako kanonický JSON (seřazené klíče), takže kohorty jdou v pořadí podle názvu.
     *
     * @param list<int> $kinds
     * @return array<int,list<string>>
     */
    private function declaredCohorts(int $supplierId, int $draftId, array $kinds): array
    {
        $out = [];
        foreach (J6InBatch::chunks(array_map('strval', $kinds)) as $batch) {
            $stmt = $this->db->pdo()->prepare('SELECT activity_kind_id, payload_json FROM nonprofit_tax_draft_activities
                WHERE supplier_id=? AND draft_id=? AND activity_kind_id IN (' . J6InBatch::marks($batch) . ')');
            $stmt->execute([$supplierId, $draftId, ...$batch]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $payload = json_decode((string) $row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                $cohorts = is_array($payload['cohorts'] ?? null) ? array_map('strval', array_keys($payload['cohorts'])) : [];
                $out[(int) $row['activity_kind_id']] = $cohorts;
            }
        }
        ksort($out);
        return $out;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
