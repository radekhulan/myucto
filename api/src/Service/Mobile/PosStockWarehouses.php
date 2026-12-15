<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Stock\StockFifoAccountingService;
use MyInvoice\Service\Stock\StockIssueService;
use Psr\Clock\ClockInterface;

final class PosStockWarehouses
{
    private const OFFLINE_LEASE = 86400;

    public function __construct(
        private readonly Connection $db,
        private readonly StockIssueService $stockIssue,
        private readonly SecretEncryption $encryption,
        private readonly ClockInterface $clock,
    ) {}

    public function stockEnabled(int $supplierId): bool
    {
        return $this->stockIssue->isStockEnabled($supplierId);
    }

    /** @return array{stock_warehouse_token:string, stock_warehouse_token_expires_at:string}|array{} */
    public function lease(int $supplierId, int $userId, int $deviceId, ?int $warehouseId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $now = $this->clock->now();
        $expiry = $now->modify('+' . self::OFFLINE_LEASE . ' seconds');
        try {
            $token = $this->encryption->encryptFor(json_encode([
                'warehouse_id' => $warehouseId, 'issued_at' => $now->getTimestamp(), 'expires_at' => $expiry->getTimestamp(),
            ], JSON_THROW_ON_ERROR), self::context($supplierId, $userId, $deviceId));
        } catch (\RuntimeException) {
            return [];
        }
        return ['stock_warehouse_token' => $token, 'stock_warehouse_token_expires_at' => $expiry->format(DATE_ATOM)];
    }

    public function select(int $supplierId, int $userId, ?array $device, ?string $token, bool $offline, DateTimeImmutable $saleTime): PosStockWarehouse
    {
        $current = isset($device['stock_warehouse_id']) ? (int) $device['stock_warehouse_id'] : null;
        if ($token === null) {
            return new PosStockWarehouse($current, $offline && $current !== null);
        }
        if ($device === null || $userId <= 0 || $this->encryption->keyIdOf($token) === null) {
            return new PosStockWarehouse(null, true);
        }
        try {
            $decoded = $this->encryption->decryptFor($token, self::context($supplierId, $userId, (int) $device['id']));
            $snapshot = json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
        } catch (\RuntimeException|\JsonException) {
            return new PosStockWarehouse(null, true);
        }
        $at = $saleTime->getTimestamp();
        if (!is_array($snapshot) || !is_int($snapshot['issued_at'] ?? null) || !is_int($snapshot['expires_at'] ?? null)
            || $at < $snapshot['issued_at'] - 300 || $at >= $snapshot['expires_at']) {
            return new PosStockWarehouse(null, true);
        }
        return new PosStockWarehouse($snapshot['warehouse_id'] === null ? null : (int) $snapshot['warehouse_id']);
    }

    /**
     * @param list<int|null> $cardIds
     * @return array<int, true>
     */
    public function stockedItems(int $supplierId, array $cardIds): array
    {
        $cardIds = array_values(array_unique(array_filter($cardIds)));
        if ($cardIds === []) {
            return [];
        }

        $markers = implode(', ', array_fill(0, count($cardIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id FROM stock_items WHERE supplier_id = ? AND is_stocked = 1 AND id IN ($markers)");
        $stmt->execute([$supplierId, ...$cardIds]);
        return array_fill_keys($stmt->fetchAll(\PDO::FETCH_COLUMN), true);
    }

    public function requireSellable(int $supplierId, PosStockWarehouse $warehouse): void
    {
        if ($warehouse->invalidContext) {
            throw new QuickReceiptException('pos_stock_warehouse_context',
                'U prodeje se nepodařilo ověřit původní sklad pokladního zařízení. Doklad vyžaduje kontrolu skladového výdeje.', 409);
        }
        if ($warehouse->id === null) {
            return;
        }

        $pdo = $this->db->pdo();
        StockFifoAccountingService::lockSupplierForStock($pdo, $supplierId);
        $stmt = $pdo->prepare(
            'SELECT w.id FROM warehouses w JOIN supplier s ON s.id = w.supplier_id AND s.stock_enabled = 1
              WHERE w.supplier_id = ? AND w.id = ? AND w.is_active = 1 AND w.is_sellable = 1 FOR UPDATE',
        );
        $stmt->execute([$supplierId, $warehouse->id]);
        if (!$this->stockEnabled($supplierId) || $stmt->fetchColumn() === false) {
            throw new QuickReceiptException('pos_stock_warehouse_unavailable',
                'Sklad uložený pro tento prodej není aktivní pro výdej. Ověřte původní sklad v nastavení.', 409);
        }
    }

    public function canAssign(int $supplierId, int $warehouseId): bool
    {
        if (!$this->stockEnabled($supplierId)) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare('SELECT id FROM warehouses WHERE supplier_id = ? AND id = ? AND is_active = 1 AND is_sellable = 1');
        $stmt->execute([$supplierId, $warehouseId]);
        return $stmt->fetchColumn() !== false;
    }

    private static function context(int $company, int $user, int $device): string
    {
        return "pos.stock-warehouse:$company:$user:$device";
    }
}
