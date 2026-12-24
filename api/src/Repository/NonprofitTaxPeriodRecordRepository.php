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

    private const COLUMNS = 'r.id,r.posture_key,r.record_kind,r.record_key,r.version_no,r.state,r.payload_json,r.record_hash,r.fact_hash,
        r.activity_kind_id,r.row_json,r.note,r.created_by,r.created_at,u.name AS author';

    public function __construct(private readonly Connection $db) {}

    /** Nejvyšší id záznamu období, 0 = nic uloženého. Zápis ho čte zamykacím čtením pod zámkem období. */
    public function head(int $supplierId, int $periodId, bool $currentRead = false): int
    {
        if ($currentRead) $this->transactionRequired();
        $stmt = $this->db->pdo()->prepare('SELECT id FROM nonprofit_tax_period_records WHERE supplier_id=? AND period_id=? ORDER BY id DESC LIMIT 1'
            . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $periodId]);
        return (int) $stmt->fetchColumn();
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
     * Nejvyšší verze zadaných klíčů, i zrušené.
     *
     * @param list<string> $keys
     * @return array<string,array<string,mixed>> podle klíče záznamu
     */
    public function latest(int $supplierId, int $periodId, string $posture, string $kind, array $keys, bool $currentRead = false): array
    {
        $out = [];
        foreach (J6InBatch::chunks($keys) as $batch) {
            $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . ' FROM nonprofit_tax_period_records r LEFT JOIN users u ON u.id=r.created_by
                WHERE r.supplier_id=? AND r.period_id=? AND r.posture_key=? AND r.record_kind=? AND r.record_key IN (' . J6InBatch::marks($batch) . ')
                  AND ' . self::LATEST . ($currentRead ? ' LOCK IN SHARE MODE' : ''));
            $stmt->execute([$supplierId, $periodId, $posture, $kind, ...$batch]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(string) $row['record_key']] = self::decode($row);
        }
        return $out;
    }

    /**
     * Platné záznamy období v pořadí uložení (id). Uložení jde po chuncích podkladu, sousední záznamy proto leží v týchž chuncích.
     *
     * @return list<array<string,mixed>>
     */
    public function page(int $supplierId, int $periodId, ?string $posture, ?string $kind, int $after, int $limit): array
    {
        if ($limit < 1 || $limit > self::MAX_BATCH || $after < 0) throw new \InvalidArgumentException('Period record page is invalid.');
        $where = $posture === null ? '' : ' AND r.posture_key=?';
        $params = [$supplierId, $periodId, $after];
        if ($posture !== null) $params[] = $posture;
        if ($kind !== null) {
            $where .= ' AND r.record_kind=?';
            $params[] = self::kind($kind);
        }
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . " FROM nonprofit_tax_period_records r LEFT JOIN users u ON u.id=r.created_by
            WHERE r.supplier_id=? AND r.period_id=? AND r.id>?{$where} AND r.state='active' AND " . self::LATEST . " ORDER BY r.id LIMIT {$limit}");
        $stmt->execute($params);
        return array_map(self::decode(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Verze klíče záznamu $id od nejnovější. @return list<array<string,mixed>> */
    public function history(int $supplierId, int $periodId, int $id): array
    {
        $record = $this->byIds($supplierId, $periodId, [$id])[$id] ?? throw self::notFound();
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . ' FROM nonprofit_tax_period_records r LEFT JOIN users u ON u.id=r.created_by
            WHERE r.supplier_id=? AND r.period_id=? AND r.posture_key=? AND r.record_kind=? AND r.record_key=? ORDER BY r.version_no DESC LIMIT ' . self::MAX_BATCH);
        $stmt->execute([$supplierId, $periodId, $record['posture_key'], $record['record_kind'], $record['record_key']]);
        return array_map(self::decode(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Kolik platných rozhodnutí období stojí na doložení druhu činnosti; s $cohorts jen ta s některou z kohort. */
    public function dependents(int $supplierId, int $periodId, string $posture, string $activityKind, ?array $cohorts = null): int
    {
        if ($cohorts === []) return 0;
        $where = $cohorts === null ? '' : " AND JSON_VALUE(r.payload_json,'$.cohort') IN (" . J6InBatch::marks($cohorts) . ')';
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM nonprofit_tax_period_records r WHERE r.supplier_id=? AND r.period_id=? AND r.activity_kind_id=?
            AND r.posture_key=? AND r.record_kind='decision' AND r.state='active'{$where} AND " . self::LATEST);
        $stmt->execute([$supplierId, $periodId, $activityKind, $posture, ...($cohorts ?? [])]);
        return (int) $stmt->fetchColumn();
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
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . ',' . self::LATEST . ' AS latest FROM nonprofit_tax_period_records r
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
        return in_array($kind, ['decision', 'activity'], true) ? $kind : throw new \InvalidArgumentException('Period record kind is invalid.');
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
