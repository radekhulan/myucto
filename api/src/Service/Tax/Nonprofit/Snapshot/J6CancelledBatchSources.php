<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Snapshot;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Zdrojové řádky zrušených dávek společné alokace z jejich neměnného snímku (nárok zdroje se zrušením maže). SSOT pro
 * pool zdrojů stránkované čtečky i neutrální stornovaný pár ({@see J6ReversedPairs}); které dávky ho zajímají, si vybírá
 * volající. Snímek dávky se po zápisu nemění, takže se parsuje jen jednou za život instance.
 */
final class J6CancelledBatchSources
{
    /** @var array<int,array<int,list<int>>> podle firmy a dávky */
    private array $known = [];

    public function __construct(private readonly Connection $db) {}

    /** @param list<int> $batchIds @return array<int,list<int>> id řádků deníku podle dávky */
    public function forBatches(int $supplierId, array $batchIds): array
    {
        $known = $this->known[$supplierId] ?? [];
        foreach (array_chunk(array_values(array_diff($batchIds, array_keys($known))), 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT b.id, JSON_EXTRACT(b.snapshot_json, '$.plan.sources[*].source_line_id') AS sources
                FROM joint_allocation_batches b FORCE INDEX (PRIMARY)
                WHERE b.supplier_id=? AND b.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") ORDER BY b.id");
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $batch) {
                $known[(int) $batch['id']] = array_map('intval', (array) json_decode((string) ($batch['sources'] ?? '[]'), true, 4, JSON_THROW_ON_ERROR));
            }
        }
        $this->known[$supplierId] = $known;
        return array_intersect_key($known, array_flip($batchIds));
    }
}
