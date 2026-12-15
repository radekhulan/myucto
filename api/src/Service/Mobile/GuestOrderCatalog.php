<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Eshop\Pricing\EffectivePriceResolver;
use PDO;
use Psr\Clock\ClockInterface;

final class GuestOrderCatalog
{
    public const MAX_PRODUCTS = 80;

    public function __construct(
        private readonly Connection $db,
        private readonly EffectivePriceResolver $prices,
        private readonly ClockInterface $clock,
    ) {}

    /** @return array{source:string,products:list<array>} */
    public function search(int $supplierId, string $query): array
    {
        $company = $this->company($supplierId);
        return ['source' => $company['source'], 'products' => $this->products($supplierId, $company, null, $query)];
    }

    /** @return list<array> */
    public function selected(int $supplierId, string $source, array $ids, bool $lock = false): array
    {
        $company = $this->company($supplierId, $lock);
        if ($source !== $company['source']) {
            return [];
        }
        return $this->products($supplierId, $company, $ids, '', $lock);
    }

    /** @return array{source:string,vat:bool} */
    private function company(int $supplierId, bool $lock = false): array
    {
        $query = $this->db->pdo()->prepare('SELECT stock_enabled, is_vat_payer FROM supplier WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$supplierId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new QuickReceiptException('pos_guest_not_found', 'Objednávka není dostupná.', 404);
        }
        return ['source' => (bool) $row['stock_enabled'] ? 'stock' : 'price_list', 'vat' => (bool) $row['is_vat_payer']];
    }

    private function products(int $supplierId, array $company, ?array $ids, string $query, bool $lock = false): array
    {
        if ($ids === []) {
            return [];
        }

        $stock = $company['source'] === 'stock';
        $date = EetValues::local($this->clock->now())->format('Y-m-d');
        $params = [$supplierId];
        $condition = $stock
            ? "p.supplier_id = ? AND p.is_active = 1 AND p.lifecycle_status = 'ready'
               AND p.tracking_mode = 'none' AND p.eet_item_kind = 'standard'"
            : 'p.supplier_id = ? AND p.archived = 0 AND pr.archived = 0 AND pr.unit_price > 0';
        if ($ids !== null) {
            $condition .= ' AND p.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        } elseif ($query !== '') {
            $query = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $code = $stock ? 'p.sku' : 'p.code';
            $condition .= " AND (p.name LIKE ? ESCAPE '!' OR {$code} LIKE ? ESCAPE '!')";
            array_push($params, $query, $query);
        }
        if ($company['vat']) {
            $condition .= " AND v.country = 'CZ' AND v.is_reverse_charge = 0
                AND v.valid_from <= ? AND (v.valid_to IS NULL OR v.valid_to >= ?)";
            array_push($params, $date, $date);
        }

        $source = $stock
            ? 'FROM stock_items p LEFT JOIN vat_rates v ON v.id = p.vat_rate_id'
            : "FROM price_list_items p JOIN price_list_item_prices pr
                    ON pr.supplier_id = p.supplier_id AND pr.price_list_item_id = p.id AND pr.currency_code = 'CZK'
               JOIN vat_rates v ON v.id = p.vat_rate_id";
        $price = $stock ? 'NULL AS price, 0 AS gross' : 'pr.unit_price AS price, p.prices_include_vat AS gross';
        $search = $this->db->pdo()->prepare(
            "SELECT p.id, p.name, p.unit, v.rate_percent, {$price} {$source}
              WHERE {$condition} ORDER BY p.name, p.id LIMIT " . self::MAX_PRODUCTS . ($lock ? ' FOR UPDATE' : '')
        );
        $search->execute($params);
        $rows = $search->fetchAll(PDO::FETCH_ASSOC);
        $resolved = $stock ? $this->prices->resolveMany($supplierId, array_column($rows, 'id'), 'CZK', onDate: $date) : [];

        $products = [];
        foreach ($rows as $item) {
            $id = (int) $item['id'];
            $amount = $stock ? ($resolved[$id]['unit_price'] ?? null) : $item['price'];
            if ($amount === null) {
                continue;
            }

            $rate = $company['vat'] ? (string) $item['rate_percent'] : '0.00';
            $gross = (bool) $item['gross'] ? (string) $amount
                : bcmul((string) $amount, bcadd('1', bcdiv($rate, '100', 6), 6), 8);
            $unitPrice = bcround($gross, 2);
            if (bccomp($unitPrice, '0', 2) <= 0 || bccomp($unitPrice, '10000', 2) > 0) {
                continue;
            }
            $products[] = ['id' => $id, 'name' => $item['name'], 'unit' => $item['unit'],
                'unit_price' => $unitPrice, 'vat_rate' => $rate, 'stock_item_id' => $stock ? $id : null];
        }

        return $products;
    }
}
