<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use DateTimeImmutable;
use DateTimeZone;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Pos\PosCommercialLicense;
use MyInvoice\Service\Tenant\MyeetCompanyAccess;
use MyInvoice\Service\Tenant\TenantUrlResolver;
use PDO;
use Psr\Clock\ClockInterface;

final class GuestOrders
{
    private const LINK_HOURS = 2;
    private const MAX_ITEMS = 20;
    private const MAX_PENDING = 10;
    private const MAX_SUBMISSIONS = 100;

    public function __construct(
        private readonly Connection $db,
        private readonly GuestOrderCatalog $catalog,
        private readonly GastroOrders $gastro,
        private readonly TenantUrlResolver $urls,
        private readonly MyeetCompanyAccess $companyAccess,
        private readonly PosCommercialLicense $license,
        private readonly ClockInterface $clock,
    ) {}

    public function status(int $supplierId, int $tableId): array
    {
        $table = $this->table($supplierId, $tableId);
        $link = $this->row('SELECT id, expires_at FROM pos_guest_order_links
            WHERE supplier_id = ? AND active_table_id = ? AND expires_at > ?', [$supplierId, $tableId, $this->now()]);
        $stmt = $this->db->pdo()->prepare("SELECT * FROM pos_guest_orders WHERE supplier_id = ? AND table_id = ?
            AND status = 'pending' ORDER BY id ASC LIMIT " . self::MAX_PENDING);
        $stmt->execute([$supplierId, $tableId]);
        return [
            'table' => ['id' => (int) $table['id'], 'label' => $table['label'], 'zone' => $table['zone']],
            'link' => $link === null ? null : ['id' => (int) $link['id'], 'expires_at' => self::iso($link['expires_at'])],
            'pending' => array_map(self::present(...), $stmt->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    public function issue(int $supplierId, int $tableId, int $actorId, mixed $rawSource, mixed $rawIds): array
    {
        $this->license->requireNewSale();
        if (!in_array($rawSource, ['stock', 'price_list'], true)) {
            throw QuickReceiptException::validation('Vyberte katalog pro objednávky.', 'source');
        }
        if (!is_array($rawIds) || !array_is_list($rawIds) || $rawIds === [] || count($rawIds) > GuestOrderCatalog::MAX_PRODUCTS) {
            throw QuickReceiptException::validation('Vyberte jednu až 80 položek veřejné nabídky.', 'item_ids');
        }
        $ids = array_values(array_unique(array_map(static fn ($value): int => GastroOrders::positiveInt($value, 'item_ids'), $rawIds)));
        sort($ids, SORT_NUMERIC);

        $base = $this->urls->canonicalBaseUrl();
        $url = parse_url($base);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https' || empty($url['host'])
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw QuickReceiptException::validation('V nastavení instance doplňte adresu HTTPS pro veřejný odkaz.', 'app_url');
        }

        return $this->mutate(function (PDO $pdo) use ($supplierId, $tableId, $actorId, $rawSource, $ids, $base): array {
            $this->table($supplierId, $tableId, true);
            if (count($this->catalog->selected($supplierId, $rawSource, $ids, true)) !== count($ids)) {
                throw QuickReceiptException::validation('Některá položka už není v nabídce s platnou cenou.', 'item_ids');
            }
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $expires = $now->modify('+' . self::LINK_HOURS . ' hours');
            $this->revokeFor($supplierId, $tableId, $now->format('Y-m-d H:i:s.u'));
            $token = bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO pos_guest_order_links
                (supplier_id, table_id, token_hash, catalog_source, item_ids_json, expires_at, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$supplierId, $tableId, hash('sha256', $token), $rawSource, self::json($ids),
                    $expires->format('Y-m-d H:i:s.u'), $actorId, $now->format('Y-m-d H:i:s.u')]);
            return [
                'id' => (int) $pdo->lastInsertId(),
                'expires_at' => $expires->format(DATE_ATOM),
                'url' => $base . '/pos/order#' . $token,
            ];
        });
    }

    public function revoke(int $supplierId, int $tableId): array
    {
        return $this->mutate(function () use ($supplierId, $tableId): array {
            $this->table($supplierId, $tableId, true);
            $this->revokeFor($supplierId, $tableId, $this->now());
            return $this->status($supplierId, $tableId);
        });
    }

    public function menu(string $token): array
    {
        $link = $this->link($token);
        $supplierId = (int) $link['supplier_id'];
        $table = $this->table($supplierId, (int) $link['table_id']);
        $products = $this->products($link);

        return [
            'table' => ['label' => $table['label'], 'zone' => $table['zone']],
            'products' => array_map(static fn (array $p): array => [
                'id' => $p['id'], 'name' => $p['name'], 'unit' => $p['unit'], 'unit_price' => $p['unit_price'],
            ], $products),
            'catalog_version' => self::catalogVersion($products),
        ];
    }

    public function submit(string $token, array $input): array
    {
        $key = $input['request_id'] ?? null;
        $version = $input['catalog_version'] ?? null;
        if (!is_string($key) || !EetValues::isUuid($key) || !is_string($version) || !preg_match('/^[0-9a-f]{64}$/D', $version)) {
            throw QuickReceiptException::validation('Chybí platný klíč požadavku nebo nabídky.', 'request_id');
        }
        $quantities = self::quantities($input['items'] ?? null);
        $hash = hash('sha256', self::json([$version, $quantities]));
        $preview = $this->link($token);
        $supplierId = (int) $preview['supplier_id'];
        $tableId = (int) $preview['table_id'];

        return $this->mutate(function (PDO $pdo) use ($token, $supplierId, $tableId, $key, $version, $quantities, $hash): array {
            $this->table($supplierId, $tableId, true);
            $link = $this->link($token, true);
            $old = $this->row('SELECT request_hash, status FROM pos_guest_orders
                WHERE supplier_id = ? AND link_id = ? AND client_key = ? FOR UPDATE', [$supplierId, $link['id'], $key]);
            if ($old !== null) {
                if (!hash_equals($old['request_hash'], $hash)) {
                    throw new QuickReceiptException('idempotency_conflict', 'Tato objednávka už byla odeslaná s jinými položkami.', 409);
                }
                return ['status' => $old['status'], 'reference' => self::reference($key)];
            }

            $this->license->requireNewSale();
            $limit = $this->row("SELECT COUNT(*) AS count_pending FROM pos_guest_orders
                WHERE supplier_id = ? AND table_id = ? AND status = 'pending' FOR UPDATE", [$supplierId, $tableId]);
            $totalCount = $this->row('SELECT COUNT(*) AS count_total FROM pos_guest_orders
                WHERE supplier_id = ? AND link_id = ? FOR UPDATE', [$supplierId, $link['id']]);
            if ((int) $limit['count_pending'] >= self::MAX_PENDING || (int) $totalCount['count_total'] >= self::MAX_SUBMISSIONS) {
                throw new QuickReceiptException('pos_guest_queue_full', 'Tento stůl teď další objednávku nepřijme. Oslovte obsluhu.', 409);
            }

            $products = $this->products($link, lock: true);
            if (!hash_equals(self::catalogVersion($products), $version)) {
                throw new QuickReceiptException('pos_guest_menu_changed', 'Nabídka se změnila. Načtěte ji znovu a objednávku zkontrolujte.', 409);
            }
            $available = array_column($products, null, 'id');
            $items = [];
            $total = 0;
            foreach ($quantities as $id => $quantity) {
                $product = $available[$id] ?? null;
                if ($product === null) {
                    throw QuickReceiptException::validation('Vybraná položka není v nabídce.', 'items');
                }
                $total += EetValues::toCents($product['unit_price']) * $quantity;
                $items[] = $product + ['quantity' => $quantity, 'line_id' => EetValues::uuid4()];
            }
            if ($total > 1_000_000) {
                throw QuickReceiptException::validation('Objednávka může být nejvýše za 10 000 Kč.', 'items');
            }
            $pdo->prepare('INSERT INTO pos_guest_orders
                (supplier_id, link_id, table_id, client_key, request_hash, items_json, total_amount, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$supplierId, $link['id'], $tableId, $key, $hash, self::json($items), EetValues::fromCents($total), $this->now()]);
            return ['status' => 'pending', 'reference' => self::reference($key)];
        });
    }

    public function review(int $supplierId, int $requestId, int $actorId, bool $accept, bool $mayReadStock): array
    {
        $original = $this->order($supplierId, $requestId);
        $tableId = (int) $original['table_id'];

        return $this->mutate(function (PDO $pdo) use ($supplierId, $requestId, $actorId, $accept, $tableId, $mayReadStock): array {
            $this->table($supplierId, $tableId, true);
            $order = $this->order($supplierId, $requestId, true);
            $target = $accept ? 'accepted' : 'dismissed';
            if ($order['status'] !== 'pending') {
                if ($order['status'] === $target) {
                    return self::present($order);
                }
                throw new QuickReceiptException('pos_guest_reviewed', 'Objednávku už zpracovala jiná obsluha.', 409);
            }

            $gastroId = null;
            if ($accept) {
                $originalItems = self::decode($order['items_json']);
                if ($order['catalog_source'] === 'stock' && !$mayReadStock) {
                    throw new QuickReceiptException('forbidden', 'K přidání skladové položky nemáte oprávnění.', 403);
                }
                if ($order['created_at'] < $this->clock->now()->setTimezone(new DateTimeZone('UTC'))
                        ->modify('-2 hours')->format('Y-m-d H:i:s.u')) {
                    throw new QuickReceiptException('pos_guest_too_old', 'Starou žádost nelze převzít. Domluvte objednávku s hostem.', 409);
                }
                $prices = array_column($this->catalog->selected(
                    $supplierId, $order['catalog_source'], array_column($originalItems, 'id'), true,
                ), null, 'id');
                $items = [];
                foreach ($originalItems as $item) {
                    $product = $prices[$item['id']] ?? null;
                    if ($product === null || $product !== array_diff_key($item, ['quantity' => true, 'line_id' => true])) {
                        throw new QuickReceiptException('pos_guest_menu_changed', 'Původní nabídka se změnila. Domluvte novou objednávku s hostem.', 409);
                    }
                    $items[] = [
                        'id' => $item['line_id'], 'description' => $item['name'], 'unit' => $item['unit'],
                        'quantity' => $item['quantity'], 'unit_price' => $item['unit_price'],
                        'vat_rate' => $item['vat_rate'], 'stock_item_id' => $item['stock_item_id'], 'kitchen_note' => '',
                    ];
                }

                $current = $this->gastro->open($supplierId, $actorId, $tableId);
                $gastroId = (int) $current['id'];
                $this->gastro->append($supplierId, $actorId, $gastroId, ['version' => $current['version'], 'items' => $items]);
            }

            $pdo->prepare("UPDATE pos_guest_orders SET status = ?, gastro_order_id = ?, reviewed_by = ?, reviewed_at = ?
                WHERE supplier_id = ? AND id = ? AND status = 'pending'")
                ->execute([$target, $gastroId, $actorId, $this->now(), $supplierId, $requestId]);
            return self::present($this->order($supplierId, $requestId, true));
        });
    }

    private function revokeFor(int $supplierId, int $tableId, string $now): void
    {
        $this->db->pdo()->prepare('UPDATE pos_guest_order_links SET revoked_at = ?
            WHERE supplier_id = ? AND active_table_id = ?')->execute([$now, $supplierId, $tableId]);
    }

    private function products(array $link, bool $lock = false): array
    {
        return $this->catalog->selected((int) $link['supplier_id'], $link['catalog_source'], self::decode($link['item_ids_json']), $lock);
    }

    private function link(string $token, bool $lock = false): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw self::missing();
        }
        $link = $this->row('SELECT * FROM pos_guest_order_links
            WHERE token_hash = ? AND revoked_at IS NULL AND expires_at > ?' . ($lock ? ' FOR UPDATE' : ''),
            [hash('sha256', $token), $this->now()]) ?? throw self::missing();
        $license = $this->companyAccess->license((int) $link['supplier_id']);
        if ($license !== null && $license['state'] !== 'active') {
            throw self::missing();
        }
        return $link;
    }

    private function table(int $supplierId, int $tableId, bool $lock = false): array
    {
        return $this->row('SELECT id, label, zone FROM pos_gastro_tables
            WHERE supplier_id = ? AND id = ?' . ($lock ? ' FOR UPDATE' : ''), [$supplierId, $tableId]) ?? throw self::missing();
    }

    private function order(int $supplierId, int $requestId, bool $lock = false): array
    {
        return $this->row('SELECT o.*, l.catalog_source FROM pos_guest_orders o JOIN pos_guest_order_links l
            ON l.supplier_id = o.supplier_id AND l.id = o.link_id
            WHERE o.supplier_id = ? AND o.id = ?' . ($lock ? ' FOR UPDATE' : ''), [$supplierId, $requestId]) ?? throw self::missing();
    }

    private static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'table_id' => (int) $row['table_id'], 'reference' => self::reference($row['client_key']),
            'items' => array_map(static fn (array $item): array => [
                'name' => $item['name'], 'quantity' => $item['quantity'], 'unit' => $item['unit'], 'unit_price' => $item['unit_price'],
            ], self::decode($row['items_json'])),
            'total_amount' => (string) $row['total_amount'],
            'status' => $row['status'], 'created_at' => self::iso($row['created_at']),
            'gastro_order_id' => isset($row['gastro_order_id']) ? (int) $row['gastro_order_id'] : null,
        ];
    }

    private static function quantities(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > self::MAX_ITEMS) {
            throw QuickReceiptException::validation('Přidejte jednu až 20 různých položek.', 'items');
        }
        $items = [];
        foreach ($raw as $item) {
            if (!is_array($item) || !is_int($item['quantity'] ?? null) || ($item['quantity'] < 1 || $item['quantity'] > 50)) {
                throw QuickReceiptException::validation('Zadejte celé množství od 1 do 50.', 'items');
            }
            $id = GastroOrders::positiveInt($item['id'] ?? null, 'items');
            if (isset($items[$id])) {
                throw QuickReceiptException::validation('Položka je v objednávce vícekrát.', 'items');
            }
            $items[$id] = $item['quantity'];
        }
        ksort($items, SORT_NUMERIC);
        return $items;
    }

    private function row(string $sql, array $values): ?array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($values);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function mutate(callable $work): array
    {
        $pdo = $this->db->pdo();
        return TransactionFailure::retrying($pdo, static function () use ($pdo, $work): array {
            $pdo->beginTransaction();
            try {
                $result = $work($pdo);
                $pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        });
    }

    private static function catalogVersion(array $products): string
    {
        return hash('sha256', self::json($products));
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private static function iso(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format(DATE_ATOM);
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function decode(string $value): array
    {
        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function reference(string $key): string
    {
        return strtoupper(substr($key, 0, 8));
    }

    private static function missing(): QuickReceiptException
    {
        return new QuickReceiptException('pos_guest_not_found', 'Objednávka není dostupná.', 404);
    }
}
