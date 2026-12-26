<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6InBatch;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use PDO;

/**
 * Rozhodnutí a činnosti uložené k období (#402 bod 8). Tabulka se jen doplňuje: platí nejvyšší verze klíče, zrušení je
 * verze se stavem `cancelled`. Stav období pro souběh je nejvyšší id jeho záznamu ({@see head()}).
 */
final class NonprofitTaxPeriodRecordRepository
{
    public const int MAX_BATCH = 500;

    /** Platná (nejvyšší) verze klíče; řádek `r`. */
    private const LATEST = 'NOT EXISTS(SELECT 1 FROM nonprofit_tax_period_records n WHERE n.supplier_id=r.supplier_id AND n.period_id=r.period_id
        AND n.posture_key=r.posture_key AND n.record_kind=r.record_kind AND n.record_key=r.record_key AND n.version_no>r.version_no)';

    /** Stav záznamu `r`, ze kterého vzniklo rozhodnutí konceptu: `current` platná verze, `superseded` starší nebo zrušená. Jediné znění pro koncept i obnovu. */
    public const string ORIGIN_STATE = "CASE WHEN r.state='active' AND " . self::LATEST . " THEN 'current' ELSE 'superseded' END";

    private const COLUMNS = 'r.id,r.posture_key,r.record_kind,r.record_key,r.version_no,r.state,r.payload_json,r.record_hash,r.fact_hash,
        r.activity_kind_id,r.row_json,r.note,r.created_by,r.created_at';

    private const AUTHOR = ',u.name AS author';

    public function __construct(private readonly Connection $db) {}

    /** Nejvyšší id záznamu období, 0 = nic uloženého. Zápis ho čte zamykacím čtením pod zámkem období. */
    public function head(int $supplierId, int $periodId, bool $currentRead = false): int
    {
        if ($currentRead) $this->transactionRequired();
        $stmt = $this->db->pdo()->prepare('SELECT r.id FROM nonprofit_tax_period_records r FORCE INDEX (ix_ntpr_state) WHERE r.supplier_id=? AND r.period_id=? AND r.state=? ORDER BY r.id DESC LIMIT 1'
            . ($currentRead ? ' FOR UPDATE' : ''));
        $head = 0;
        foreach (['active', 'cancelled'] as $state) {
            $stmt->execute([$supplierId, $periodId, $state]);
            $head = max($head, (int) $stmt->fetchColumn());
        }
        return $head;
    }

    public function assertHead(int $supplierId, int $periodId, int $expected): void
    {
        if ($this->head($supplierId, $periodId, true) !== $expected) throw self::changed();
    }

    public static function changed(): NonprofitTaxAssessmentException
    {
        return new NonprofitTaxAssessmentException('nonprofit_tax_period_records_changed',
            'Rozhodnutí uložená k období mezitím někdo změnil. Načtěte je znovu.', 409);
    }

    /**
     * Nejvyšší verze zadaných klíčů, i zrušené. Jména autorů se čtou zvlášť: zamykací čtení by jinak zamklo i řádky uživatelů
     * a souběžné přihlášení autora by zápis odvolalo.
     *
     * @param list<string> $keys
     * @return array<string,array<string,mixed>> podle klíče záznamu
     */
    public function latest(int $supplierId, int $periodId, string $posture, string $kind, array $keys, bool $currentRead = false): array
    {
        $out = [];
        foreach (J6InBatch::chunks($keys) as $batch) {
            $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . ' FROM nonprofit_tax_period_records r
                WHERE r.supplier_id=? AND r.period_id=? AND r.posture_key=? AND r.record_kind=? AND r.record_key IN (' . J6InBatch::marks($batch) . ')
                  AND ' . self::LATEST . ($currentRead ? ' LOCK IN SHARE MODE' : ''));
            $stmt->execute([$supplierId, $periodId, $posture, $kind, ...$batch]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(string) $row['record_key']] = self::decode($row);
        }
        $names = $this->authors(array_column($out, 'created_by'));
        foreach ($out as &$record) $record['author'] = $names[$record['created_by']] ?? null;
        return $out;
    }

    /**
     * Které ze zadaných klíčů mají platný záznam (nejvyšší verze není zrušená); jen klíče, bez obsahu. Klíče jdou jedním
     * dotazem jako JSON, každý se hledá zvlášť v indexu verzí: část souhrnu skupin jich má až 20 000 a spojení začaté
     * záznamy by četlo všechna rozhodnutí období.
     *
     * @param list<string> $keys
     * @return array<string,true>
     */
    public function active(int $supplierId, int $periodId, string $posture, string $kind, array $keys): array
    {
        if ($keys === []) return [];
        $stmt = $this->db->pdo()->prepare("SELECT r.record_key FROM JSON_TABLE(?, '$[*]' COLUMNS(record_key VARCHAR(330) CHARACTER SET ascii COLLATE ascii_bin PATH '$')) k
            STRAIGHT_JOIN nonprofit_tax_period_records r FORCE INDEX (uq_ntpr_version) ON r.supplier_id=? AND r.period_id=? AND r.posture_key=? AND r.record_kind=?
              AND r.record_key=k.record_key
            WHERE r.state='active' AND " . self::LATEST);
        $stmt->execute([json_encode($keys, JSON_THROW_ON_ERROR), $supplierId, $periodId, $posture, self::kind($kind)]);
        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /** @param list<?int> $ids @return array<int,string> */
    private function authors(array $ids): array
    {
        $names = [];
        foreach (J6InBatch::chunks(array_values(array_unique(array_filter($ids)))) as $batch) {
            $stmt = $this->db->pdo()->prepare('SELECT id,name FROM users WHERE id IN (' . J6InBatch::marks($batch) . ')');
            $stmt->execute($batch);
            $names += $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        return $names;
    }

    /**
     * Platné záznamy období v pořadí uložení (id), nebo klíče, jejichž nejvyšší verze je zrušená. Uložení jde po chuncích podkladu, sousední záznamy proto leží v týchž chuncích.
     * Index se vynucuje: kvůli řazení a LIMIT by optimalizátor (12.3) šel po primárním klíči přes záznamy všech období a firem.
     *
     * @param ?string $group klíč skupiny řádku v době uložení
     * @param 'active'|'cancelled' $state
     * @return list<array<string,mixed>>
     */
    public function page(int $supplierId, int $periodId, ?string $posture, ?string $kind, int $after, int $limit, ?string $group = null, string $state = 'active'): array
    {
        if ($limit < 1 || $limit > self::MAX_BATCH || $after < 0) throw new \InvalidArgumentException('Period record page is invalid.');
        $where = $posture === null ? '' : ' AND r.posture_key=?';
        $params = [$supplierId, $periodId, $state, $after];
        // Pár činností se vybere už v položkách klíče verzí; přes index stavu by se kvůli nim četly celé řádky všech rozhodnutí období.
        $index = in_array($kind, ['activity', 'pool', 'link'], true) ? 'uq_ntpr_version' : 'ix_ntpr_state';
        if ($posture !== null) $params[] = $posture;
        // Bez druhu jen rozhodnutí a činnosti: fondy a vazby mají vlastní seznam, `all` vrátí vše (zrušené).
        if ($kind === null) $where .= " AND r.record_kind IN ('decision','activity')";
        elseif ($kind !== 'all') {
            $where .= ' AND r.record_kind=?';
            $params[] = self::kind($kind);
        }
        if ($group !== null) {
            $where .= " AND r.record_kind='decision' AND JSON_VALUE(r.row_json,'$.group') COLLATE utf8mb4_nopad_bin=?";
            $params[] = $group;
        }
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . self::AUTHOR . " FROM nonprofit_tax_period_records r FORCE INDEX ({$index}) LEFT JOIN users u ON u.id=r.created_by
            WHERE r.supplier_id=? AND r.period_id=? AND r.state=? AND r.id>?{$where} AND " . self::LATEST . " ORDER BY r.id LIMIT {$limit}");
        $stmt->execute($params);
        return array_map(self::decode(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Nejvyšší verze všech klíčů druhu, i zrušené, v pořadí klíče. Fondů a vazeb jsou nejvýš tisíce a střety členů se posuzují
     * přes všechny; čtou se po stránkách klíčů, aby optimalizátor nečetl rozhodnutí celého období.
     *
     * @return array<string,array<string,mixed>>
     */
    public function all(int $supplierId, int $periodId, string $posture, string $kind, bool $currentRead = false): array
    {
        if ($currentRead) $this->transactionRequired();
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . ' FROM nonprofit_tax_period_records r FORCE INDEX (uq_ntpr_version)
            WHERE r.supplier_id=? AND r.period_id=? AND r.posture_key=? AND r.record_kind=? AND r.record_key>? AND ' . self::LATEST . '
            ORDER BY r.record_key LIMIT ' . self::MAX_BATCH . ($currentRead ? ' LOCK IN SHARE MODE' : ''));
        $out = [];
        $after = '';
        do {
            $stmt->execute([$supplierId, $periodId, $posture, self::kind($kind), $after]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) $out[$after = (string) $row['record_key']] = self::decode($row);
        } while (count($rows) === self::MAX_BATCH);
        $names = $this->authors(array_column($out, 'created_by'));
        foreach ($out as &$record) $record['author'] = $names[$record['created_by']] ?? null;
        return $out;
    }

    /** Postavení, pod kterými má období uložený fond nebo vazbu, i zrušené. @return list<string> */
    public function fundingPostures(int $supplierId, int $periodId, bool $currentRead = false): array
    {
        if ($currentRead) $this->transactionRequired();
        $stmt = $this->db->pdo()->prepare("SELECT DISTINCT r.posture_key FROM nonprofit_tax_period_records r FORCE INDEX (uq_ntpr_version)
            WHERE r.supplier_id=? AND r.period_id=? AND r.record_kind IN ('pool','link') ORDER BY r.posture_key" . ($currentRead ? ' LOCK IN SHARE MODE' : ''));
        $stmt->execute([$supplierId, $periodId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Záznam, který je nejvyšší verzí svého klíče, i zrušený; starší verze znamená souběžnou změnu (409). */
    public function current(int $supplierId, int $periodId, int $id): array
    {
        $record = $this->byIds($supplierId, $periodId, [$id])[$id] ?? throw self::notFound();
        if (!$record['latest']) throw self::changed();
        return $record;
    }

    /** Verze klíče záznamu $id od nejnovější. @return list<array<string,mixed>> */
    public function history(int $supplierId, int $periodId, int $id): array
    {
        $record = $this->byIds($supplierId, $periodId, [$id])[$id] ?? throw self::notFound();
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . self::AUTHOR . ' FROM nonprofit_tax_period_records r LEFT JOIN users u ON u.id=r.created_by
            WHERE r.supplier_id=? AND r.period_id=? AND r.posture_key=? AND r.record_kind=? AND r.record_key=? ORDER BY r.version_no DESC LIMIT ' . self::MAX_BATCH);
        $stmt->execute([$supplierId, $periodId, $record['posture_key'], $record['record_kind'], $record['record_key']]);
        return array_map(self::decode(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Kolik platných rozhodnutí období stojí na doložení druhů činnosti (tolik jich přestane platit jeho zrušením).
     * Index se vynucuje: řádky s JSON jsou dlouhé a optimalizátor by jinak kvůli jednomu období četl celou tabulku.
     *
     * @param list<string> $activityKinds
     * @return array<string,array<string,int>> postavení => druh => počet
     */
    public function dependents(int $supplierId, int $periodId, array $activityKinds): array
    {
        $out = [];
        foreach (J6InBatch::chunks($activityKinds) as $batch) {
            $stmt = $this->db->pdo()->prepare('SELECT r.posture_key,r.activity_kind_id,COUNT(*) FROM nonprofit_tax_period_records r FORCE INDEX (ix_ntpr_state)
                WHERE r.supplier_id=? AND r.period_id=? AND r.activity_kind_id IN (' . J6InBatch::marks($batch) . ") AND r.record_kind='decision' AND r.state='active'
                  AND " . self::LATEST . ' GROUP BY r.posture_key,r.activity_kind_id');
            $stmt->execute([$supplierId, $periodId, ...$batch]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$posture, $kind, $count]) $out[$posture][(string) $kind] = (int) $count;
        }
        return $out;
    }

    /**
     * Platná rozhodnutí období podle druhu činnosti, na kterém stojí, a cenové kohorty ('' = bez kohorty).
     *
     * @return array<string,array<string,int>> druh => kohorta => počet
     */
    public function cohorts(int $supplierId, int $periodId, string $posture): array
    {
        return $this->cohortCounts("nonprofit_tax_period_records r FORCE INDEX (ix_ntpr_state) WHERE r.supplier_id=? AND r.period_id=? AND r.activity_kind_id IS NOT NULL
            AND r.posture_key=? AND r.record_kind='decision' AND r.state='active' AND " . self::LATEST, [$supplierId, $periodId, $posture]);
    }

    /** Totéž pro rozhodnutí převzatá do konceptu. @return array<string,array<string,int>> druh => kohorta => počet */
    public function adoptedCohorts(int $supplierId, int $draftId): array
    {
        return $this->cohortCounts('nonprofit_tax_draft_decisions d JOIN nonprofit_tax_period_records r ON r.supplier_id=d.supplier_id AND r.id=d.period_record_id
            WHERE d.supplier_id=? AND d.draft_id=? AND r.activity_kind_id IS NOT NULL', [$supplierId, $draftId]);
    }

    /** @return array<string,array<string,int>> */
    private function cohortCounts(string $from, array $params): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT r.activity_kind_id,COALESCE(JSON_VALUE(r.payload_json,'$.cohort'),'') COLLATE utf8mb4_nopad_bin AS cohort_key,
            COUNT(*) FROM {$from} GROUP BY r.activity_kind_id,cohort_key");
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$kind, $cohort, $count]) $out[(string) $kind][(string) $cohort] = (int) $count;
        return $out;
    }

    /**
     * Další verze klíče. Volá se pod zámkem období po {@see assertHead()}; $previous je nejvyšší verze klíče, nebo null.
     *
     * @param array{payload:array, record_hash:string, fact_hash?:?string, activity_kind_id?:?string, row?:?array} $record
     */
    public function append(int $supplierId, int $periodId, string $posture, string $kind, string $key, array $record, ?array $previous,
        int $actor, string $state = 'active', ?string $note = null): int
    {
        $this->transactionRequired();
        $stmt = $this->db->pdo()->prepare('INSERT INTO nonprofit_tax_period_records(supplier_id,period_id,posture_key,record_kind,record_key,version_no,state,
            payload_json,record_hash,fact_hash,activity_kind_id,row_json,note,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$supplierId, $periodId, $posture, self::kind($kind), $key, ($previous['version_no'] ?? 0) + 1, $state,
            NonprofitTaxRules::canonicalJson($record['payload']), $record['record_hash'], $record['fact_hash'] ?? null, $record['activity_kind_id'] ?? null,
            ($record['row'] ?? null) === null ? null : NonprofitTaxRules::canonicalJson($record['row']), $note, $actor]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Zruší platné záznamy. Id, které už není platnou nejvyšší verzí, znamená souběžnou změnu (409).
     *
     * @param list<int> $ids
     */
    public function cancel(int $supplierId, int $periodId, array $ids, string $note, int $actor): void
    {
        $this->transactionRequired();
        if ($ids === [] || count($ids) > self::MAX_BATCH || count(array_unique($ids)) !== count($ids)) throw new \InvalidArgumentException('Record ids are invalid.');
        $records = $this->byIds($supplierId, $periodId, $ids);
        if (count($records) !== count($ids)) throw self::notFound();
        foreach ($records as $record) {
            if (!$record['latest'] || $record['state'] !== 'active') throw self::changed();
            $this->append($supplierId, $periodId, $record['posture_key'], $record['record_kind'], $record['record_key'], $record, $record, $actor, 'cancelled', $note);
        }
    }

    /** @param list<int> $ids @return array<int,array<string,mixed>> */
    private function byIds(int $supplierId, int $periodId, array $ids): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . self::AUTHOR . ',' . self::LATEST . ' AS latest FROM nonprofit_tax_period_records r
            LEFT JOIN users u ON u.id=r.created_by WHERE r.supplier_id=? AND r.period_id=? AND r.id IN (' . J6InBatch::marks($ids) . ')');
        $stmt->execute([$supplierId, $periodId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['id']] = ['latest' => (int) $row['latest'] === 1] + self::decode($row);
        return $out;
    }

    private static function notFound(): NonprofitTaxAssessmentException
    {
        return new NonprofitTaxAssessmentException('nonprofit_tax_period_record_not_found', 'Rozhodnutí uložené k období nebylo nalezeno.', 404);
    }

    private static function kind(string $kind): string
    {
        return in_array($kind, ['decision', 'activity', 'pool', 'link'], true) ? $kind : throw new \InvalidArgumentException('Period record kind is invalid.');
    }

    private function transactionRequired(): void
    {
        if (!$this->db->pdo()->inTransaction()) throw new \LogicException('Period record mutation or current read requires a transaction.');
    }

    private static function decode(array $row): array
    {
        unset($row['latest']);
        foreach (['id', 'version_no'] as $field) $row[$field] = (int) $row[$field];
        $row['created_by'] = $row['created_by'] === null ? null : (int) $row['created_by'];
        $row['payload'] = json_decode((string) $row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
        $row['row'] = $row['row_json'] === null ? null : json_decode((string) $row['row_json'], true, flags: JSON_THROW_ON_ERROR);
        unset($row['payload_json'], $row['row_json']);
        return $row;
    }
}
