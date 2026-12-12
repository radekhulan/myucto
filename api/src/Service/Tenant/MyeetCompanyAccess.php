<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tenant;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use Psr\Clock\ClockInterface;

final class MyeetCompanyAccess
{
    /** @var array<int, array{state: string, valid_until: int, readonly_until: int}|null> */
    private array $licenses = [];

    public function __construct(
        private readonly Connection $db,
        private readonly Config $config,
        private readonly ClockInterface $clock,
    ) {}

    /** @param list<int> $supplierIds */
    public function preload(array $supplierIds): void
    {
        if ($this->config->get('myeet.sale_managed', false) !== true) {
            return;
        }
        $ids = array_values(array_filter($supplierIds, fn (int $id): bool => $id > 0 && !array_key_exists($id, $this->licenses)));
        if ($ids === []) {
            return;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT supplier_id, MAX(license_valid_until) AS valid_until, MAX(license_readonly_until) AS readonly_until
               FROM myeet_checkouts WHERE supplier_id IN ($marks) AND sale_managed = 1 GROUP BY supplier_id"
        );
        $stmt->execute($ids);
        $now = $this->clock->now()->getTimestamp();
        foreach ($ids as $id) {
            $this->licenses[$id] = null;
        }
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $valid = (int) $row['valid_until'];
            $readonly = (int) $row['readonly_until'];
            $this->licenses[(int) $row['supplier_id']] = [
                'state' => $valid > $now ? 'active' : ($readonly > $now ? 'readonly' : 'expired'),
                'valid_until' => $valid,
                'readonly_until' => $readonly,
            ];
        }
    }

    /** @return array{state: string, valid_until: int, readonly_until: int}|null */
    public function license(int $supplierId): ?array
    {
        $this->preload([$supplierId]);
        return $this->licenses[$supplierId] ?? null;
    }
}
