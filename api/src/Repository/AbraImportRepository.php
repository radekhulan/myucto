<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Service\Migration\Abra\AbraException;
use MyInvoice\Service\Migration\Abra\AbraSource;

final class AbraImportRepository extends AbstractMigrationImportRepository
{
    protected function runsTable(): string { return 'abra_flexi_imports'; }
    protected function mapTable(): string { return 'abra_flexi_import_map'; }
    protected function keyColumn(): string { return 'abra_key'; }
    protected function lockPrefix(): string { return 'abra_flexi'; }
    protected function runMeta(array $meta): array
    {
        return ['agenda_year' => isset($meta['year']) ? (int) $meta['year'] : null];
    }
    protected function nullableIntColumns(): array { return ['agenda_year']; }
    protected function mapConflict(string $kind, string $key): \RuntimeException
    {
        return new AbraException('map_conflict', 'Záznam z ABRA Flexi již byl převeden. Převod se zastavil, aby nevytvořil duplicitu.');
    }

    public function lookup(int $supplierId, string $evidence, string $sourceKey): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT target_type, target_id, source_hash, source_year
            FROM abra_flexi_import_map WHERE supplier_id = ? AND kind = ? AND abra_key = ?');
        $stmt->execute([$supplierId, $evidence, self::sourceKey($sourceKey)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) return null;
        $row['target_id'] = (int) $row['target_id'];
        return $row;
    }

    public function remember(int $supplierId, string $evidence, string $sourceKey, string $hash,
        string $targetType, int $targetId, ?int $year): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) throw new \InvalidArgumentException('Invalid source hash.');
        try {
            $this->db->pdo()->prepare('INSERT INTO abra_flexi_import_map
                (supplier_id, kind, abra_key, source_hash, target_type, target_id, source_year)
                VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
                    $supplierId, $evidence, self::sourceKey($sourceKey), $hash, $targetType, $targetId, $year,
                ]);
        } catch (\PDOException $e) {
            if ((string) $e->getCode() !== '23000') throw $e;
            throw $this->mapConflict($evidence, $sourceKey);
        }
    }

    public function hasImportedData(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM abra_flexi_import_map WHERE supplier_id = ? LIMIT 1');
        $stmt->execute([$supplierId]);
        return $stmt->fetchColumn() !== false;
    }

    public function maxMappedLinkId(int $supplierId): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT MAX(CAST(abra_key AS UNSIGNED)) FROM abra_flexi_import_map
            WHERE supplier_id = ? AND kind = 'vazba' AND abra_key REGEXP '^[0-9]+$'");
        $stmt->execute([$supplierId]);
        return max(0, (int) $stmt->fetchColumn());
    }

    public function refreshBankHash(int $supplierId, string $sourceKey, string $previousHash, string $hash): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $previousHash)
            || !preg_match('/^[a-f0-9]{64}$/D', $hash)) throw new \InvalidArgumentException('Invalid source hash.');
        $stmt = $this->db->pdo()->prepare("UPDATE abra_flexi_import_map SET source_hash = ?
            WHERE supplier_id = ? AND kind = 'banka' AND abra_key = ? AND source_hash = ?");
        $stmt->execute([$hash, $supplierId, self::sourceKey($sourceKey), $previousHash]);
        return $stmt->rowCount() === 1;
    }

    /** Otisk zdroje u záznamu, jehož cíl odpovídá novému stavu zdroje (doklad, pohyb, zápis deníku). */
    public function refreshHash(int $supplierId, string $kind, string $sourceKey, string $previousHash, string $hash): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $previousHash)
            || !preg_match('/^[a-f0-9]{64}$/D', $hash)) throw new \InvalidArgumentException('Invalid source hash.');
        $stmt = $this->db->pdo()->prepare('UPDATE abra_flexi_import_map SET source_hash = ?
            WHERE supplier_id = ? AND kind = ? AND abra_key = ? AND source_hash = ?');
        $stmt->execute([$hash, $supplierId, $kind, self::sourceKey($sourceKey), $previousHash]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Převzaté zápisy deníku vybraných let (klíč zdroje => true).
     *
     * @param list<int> $years
     * @return array<string,bool>
     */
    public function importedJournalKeys(int $supplierId, array $years): array
    {
        $years = array_values(array_filter(array_map('intval', $years), static fn (int $year): bool => $year > 0));
        if ($years === []) return [];
        $stmt = $this->db->pdo()->prepare("SELECT abra_key FROM abra_flexi_import_map
            WHERE supplier_id = ? AND kind = 'ucetni-denik' AND target_type = 'journal_entry'
              AND source_year IN (" . implode(',', array_fill(0, count($years), '?')) . ')');
        $stmt->execute([$supplierId, ...$years]);
        return array_fill_keys(array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)), true);
    }

    /**
     * Převzaté doklady, které zůstaly konceptem ke kontrole DPH (evidence => klíče). Oprava
     * dřívějšího převodu je načte znovu, aby je dokončil novější převod.
     *
     * @return array<string,list<string>>
     */
    public function draftDocumentKeys(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT m.kind, m.abra_key FROM abra_flexi_import_map m
              JOIN purchase_invoices p ON p.supplier_id = m.supplier_id AND p.id = m.target_id
             WHERE m.supplier_id = ? AND m.kind IN ('faktura-prijata', 'zavazek') AND m.target_type = 'purchase_invoice'
               AND p.status = 'draft' AND p.booked_at IS NULL
            UNION ALL
            SELECT m.kind, m.abra_key FROM abra_flexi_import_map m
              JOIN invoices i ON i.supplier_id = m.supplier_id AND i.id = m.target_id
             WHERE m.supplier_id = ? AND m.kind = 'faktura-vydana' AND m.target_type = 'invoice'
               AND i.status = 'draft' AND i.booked_at IS NULL");
        $stmt->execute([$supplierId, $supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['kind']][] = (string) $row['abra_key'];
        }
        return $out;
    }

    /** @return array<string,bool> */
    public function importedEndpointKeys(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT kind, abra_key FROM abra_flexi_import_map
            WHERE supplier_id = ? AND kind IN ('faktura-vydana', 'faktura-prijata', 'prodejka', 'zavazek', 'banka', 'pokladni-pohyb',
                'ostatni-zavazek', 'ostatni-pohledavka')");
        $stmt->execute([$supplierId]);
        $keys = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $keys[AbraSource::evidenceOfMapKind((string) $row['kind']) . '|' . $row['abra_key']] = true;
        }
        return $keys;
    }

    private static function sourceKey(string $key): string
    {
        if ($key === '') throw new \InvalidArgumentException('Source key is required.');
        return mb_strlen($key) <= 190 ? $key : 'sha256:' . hash('sha256', $key);
    }
}
