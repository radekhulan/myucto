<?php

declare(strict_types=1);

namespace MyInvoice\Service\Oss;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Report\VatLedgerService;
use PDO;

final class OssThresholdItems
{
    public const CLASSIFICATIONS = ['distance_goods', 'tbe_service', 'excluded'];
    // Kurz ECB z 5. 12. 2017 (čl. 59c odst. 5 směrnice 2006/112/ES): 25,653 Kč/EUR.
    public const UNITS_PER_EUR = 2565300;

    public function __construct(private readonly Connection $db) {}

    private function candidates(bool $byId, bool $includeOtherCountries): string
    {
        $period = $byId ? 'i.id = (SELECT invoice_id FROM invoice_items WHERE id = ?)' : 'i.effective_tax_date >= ? AND i.effective_tax_date < ?';
        $invoiceIndex = $byId ? 'PRIMARY' : 'idx_inv_supplier_efftax';
        $destination = $includeOtherCountries ? '' : 'WHERE (country_is_eu = 1 AND country <> \'CZ\') OR reviewed_item IS NOT NULL
                OR country = \'XI\' OR oss_country = \'XI\'
                OR (country = \'GB\' AND UPPER(TRIM(billing_zip)) REGEXP \'^BT[0-9]{1,2} ?[0-9][A-Z]{2}$\')
                OR (oss_country_is_eu = 1 AND oss_country <> \'CZ\')';
        $billingCountry = "UPPER(COALESCE(NULLIF(TRIM(JSON_VALUE(i.client_snapshot, '$.country_iso2')), ''), address_country.iso2))";
        $sign = VatLedgerService::saleTaxSignExpr($this->db, 'i');
        return "WITH scoped AS (
            SELECT i.id FROM invoices i FORCE INDEX ($invoiceIndex) WHERE i.supplier_id = ? AND $period
               AND i.status NOT IN ('draft','cancelled') AND i.invoice_type IN ('invoice','credit_note','cancellation')
               AND i.reverse_charge = 0
        ), discount_groups AS (
            SELECT STRAIGHT_JOIN l.id, l.total_without_vat,
                   SUM(IF(l.item_kind='discount', l.total_without_vat, 0)) OVER g AS discount,
                   SUM(IF(l.item_kind='standard', l.total_without_vat, 0)) OVER g AS group_base,
                   SUM(IF(l.item_kind='standard', l.total_without_vat, 0))
                       OVER (g ORDER BY l.id ROWS UNBOUNDED PRECEDING) AS running_base
              FROM scoped JOIN invoice_items l ON l.invoice_id = scoped.id
             WHERE (SELECT 1 FROM invoice_items dl WHERE dl.invoice_id = scoped.id AND dl.item_kind = 'discount' LIMIT 1) = 1
            WINDOW g AS (PARTITION BY l.invoice_id, l.vat_rate_id, l.vat_classification_code,
                         l.oss_applicable, l.oss_consumer_country, l.oss_rate_type, l.oss_supply_type,
                         l.oss_exchange_rate, l.oss_exchange_rate_date, l.oss_original_period, l.oss_needs_manual_review)
        ), discounts AS (
            SELECT id, ROUND(discount * running_base / NULLIF(group_base,0), 2)
                 - ROUND(discount * (running_base-total_without_vat) / NULLIF(group_base,0), 2) AS share
              FROM discount_groups
        ), candidates AS (
            SELECT STRAIGHT_JOIN ii.id AS invoice_item_id, i.id AS invoice_id, i.varsymbol AS document_number,
                   ii.description, i.effective_tax_date AS tax_date, $billingCountry AS country, co.is_eu AS country_is_eu,
                   ii.oss_consumer_country AS oss_country, oc.is_eu AS oss_country_is_eu,
                   CASE WHEN JSON_EXISTS(i.client_snapshot, '$.zip') THEN JSON_VALUE(i.client_snapshot, '$.zip')
                        ELSE c.zip END AS billing_zip,
                   ($sign) * (ii.total_without_vat + COALESCE(discounts.share, 0)) AS amount, cur.code AS currency,
                   ($sign) * (ii.import_tax_base_czk + COALESCE(ROUND(ii.import_tax_base_czk * discounts.share / NULLIF(ii.total_without_vat, 0), 2), 0)) AS imported_czk, i.exchange_rate,
                   SHA2(JSON_ARRAY(i.supplier_id, i.client_id, i.client_snapshot, i.supplier_snapshot,
                       IF(JSON_VALUE(i.client_snapshot, '$.country_iso2') IS NULL, JSON_ARRAY(c.company_name, c.first_name,
                           c.last_name, c.ic, c.dic, c.street, c.city, c.zip), NULL),
                       co.iso2, c.id, i.invoice_type, i.effective_tax_date, i.exchange_rate,
                       i.import_tax_sign, ($sign), COALESCE(discounts.share, 0), ii.import_tax_base_czk, cur.code, ii.description,
                       ii.quantity, ii.unit, ii.total_without_vat, ii.stock_item_id, ii.warehouse_id,
                       ii.vat_rate_id, ii.vat_rate_snapshot, ii.oss_applicable, ii.oss_supply_type, ii.oss_consumer_country,
                       ii.vat_classification_code, i.vat_classification_code), 256) AS fingerprint,
                   d.invoice_item_id AS reviewed_item, d.item_fingerprint, d.classification AS saved_classification,
                   d.destination_country AS saved_destination
              FROM scoped JOIN invoices i ON i.id = scoped.id
              JOIN invoice_items ii ON ii.invoice_id = i.id
              LEFT JOIN discounts ON discounts.id = ii.id
              JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
              JOIN supplier s ON s.id = i.supplier_id
              JOIN countries supplier_country ON supplier_country.id = s.country_id
              JOIN countries address_country ON address_country.id = c.country_id
         LEFT JOIN countries co ON co.iso2 = $billingCountry
         LEFT JOIN countries oc ON oc.iso2 = ii.oss_consumer_country
              JOIN currencies cur ON cur.id = i.currency_id
         LEFT JOIN vat_rates r ON r.id = ii.vat_rate_id
         LEFT JOIN oss_threshold_item_decisions d ON d.supplier_id = i.supplier_id AND d.invoice_item_id = ii.id
             WHERE ii.item_kind = 'standard' AND ii.advance_invoice_id IS NULL AND ii.total_without_vat <> 0
               AND COALESCE(NULLIF(JSON_VALUE(i.supplier_snapshot, '$.country_iso2'), ''), supplier_country.iso2) = 'CZ'
               AND NULLIF(TRIM(CASE WHEN JSON_EXISTS(i.client_snapshot, '$.dic')
                     THEN JSON_VALUE(i.client_snapshot, '$.dic') ELSE c.dic END), '') IS NULL
               AND COALESCE(r.is_reverse_charge, 0) = 0
               AND COALESCE((
                   SELECT (vc.is_reverse_charge = 1 OR vc.dphdp3_line IN ('20','21','22','23','25'))
                     FROM vat_classifications vc
                    WHERE vc.code = COALESCE(NULLIF(ii.vat_classification_code, ''), i.vat_classification_code)
                      AND (vc.supplier_id = i.supplier_id OR vc.supplier_id IS NULL)
                    ORDER BY vc.supplier_id DESC, vc.id DESC LIMIT 1
               ), 0) = 0
        ), reviewed AS (
            SELECT candidates.*, CASE WHEN BINARY item_fingerprint = BINARY fingerprint THEN saved_classification END AS classification,
                   CASE WHEN BINARY item_fingerprint = BINARY fingerprint THEN saved_destination END AS destination_country
              FROM candidates $destination
        )";
    }

    public function annualTotals(int $supplierId, int $year, float $threshold, string $tomorrow): array
    {
        $units = self::UNITS_PER_EUR;
        $sql = $this->candidates(false, false) . ",
            valued AS (
                SELECT invoice_id, tax_date, destination_country, classification,
                       CASE WHEN currency = 'EUR' THEN amount * $units
                            WHEN currency = 'CZK' THEN amount * 100000
                            WHEN imported_czk IS NOT NULL THEN imported_czk * 100000
                            WHEN exchange_rate > 0 THEN ROUND(amount * exchange_rate, 2) * 100000 END AS units
                  FROM reviewed
            ), supply_documents AS (
                SELECT invoice_id, tax_date, destination_country,
                       SUM(IF(classification IN ('distance_goods','tbe_service'), COALESCE(units,0), 0)) AS units,
                       SUM(IF(classification IN ('distance_goods','tbe_service') AND units IS NULL, 1, 0)) AS unconverted,
                       SUM(IF(classification IS NULL, 1, 0)) AS unclassified
                  FROM valued GROUP BY invoice_id, tax_date, destination_country
            ), running AS (
                SELECT supply_documents.*, SUM(units) OVER (ORDER BY tax_date, invoice_id RANGE UNBOUNDED PRECEDING) AS running_units
                  FROM supply_documents
            )
            SELECT destination_country AS country, SUM(units) AS units, SUM(unconverted) AS unconverted,
                   SUM(unclassified) AS unclassified, MIN(IF(running_units > ? * $units, tax_date, NULL)) AS exceeded_on
              FROM running GROUP BY destination_country ORDER BY SUM(units) DESC, destination_country";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, "$year-01-01", min(($year + 1) . '-01-01', $tomorrow), $threshold]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function page(int $supplierId, int $year, int $page, int $perPage, string $status, bool $includeOtherCountries): array
    {
        $filter = match ($status) {
            'unclassified' => ' WHERE classification IS NULL',
            'classified' => ' WHERE classification IS NOT NULL',
            default => '',
        };
        $cte = $this->candidates(false, $includeOtherCountries);
        $params = [$supplierId, "$year-01-01", ($year + 1) . '-01-01'];
        $db = $this->db->pdo();
        $count = $db->prepare($cte . ' SELECT COUNT(*) FROM reviewed' . $filter);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $offset = ($page - 1) * $perPage;
        $stmt = $db->prepare($cte . ' SELECT invoice_item_id, invoice_id, document_number, description, tax_date, country,
                amount, currency, classification, destination_country, fingerprint FROM reviewed' . $filter
            . " ORDER BY tax_date DESC, invoice_id DESC, invoice_item_id LIMIT $perPage OFFSET $offset");
        $stmt->execute($params);
        $items = [];
        foreach ($stmt as $row) {
            $items[] = [
                'invoice_item_id' => (int) $row['invoice_item_id'], 'invoice_id' => (int) $row['invoice_id'],
                'document_number' => (string) $row['document_number'], 'description' => (string) $row['description'],
                'tax_date' => $row['tax_date'], 'country' => (string) $row['country'],
                'amount' => (float) $row['amount'], 'currency' => $row['currency'],
                'classification' => $row['classification'], 'destination_country' => $row['destination_country'],
                'fingerprint' => $row['fingerprint'],
            ];
        }
        return ['items' => $items, 'page' => $page, 'per_page' => $perPage, 'total' => $total];
    }

    public function classify(int $supplierId, int $itemId, int $userId, string $fingerprint, ?string $classification, ?string $country): void
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $lock = $pdo->prepare('SELECT ii.id FROM invoices i JOIN invoice_items ii ON ii.invoice_id = i.id
                WHERE i.supplier_id = ? AND ii.id = ? FOR UPDATE');
            $lock->execute([$supplierId, $itemId]);
            if (!$lock->fetchColumn()) {
                throw new \OutOfBoundsException('Položka nebyla nalezena.');
            }
            $stmt = $pdo->prepare($this->candidates(true, true) . ' SELECT fingerprint FROM reviewed WHERE invoice_item_id = ?');
            $stmt->execute([$supplierId, $itemId, $itemId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false || !hash_equals($row['fingerprint'], $fingerprint)) {
                throw new \DomainException('Doklad se změnil. Načtěte znovu seznam položek.');
            }
            if ($classification === null) {
                $pdo->prepare('DELETE FROM oss_threshold_item_decisions WHERE supplier_id = ? AND invoice_item_id = ?')
                    ->execute([$supplierId, $itemId]);
            } else {
                if (!in_array($classification, self::CLASSIFICATIONS, true)) {
                    throw new \InvalidArgumentException('Neplatné zařazení plnění.');
                }
                if ($classification !== 'excluded' && !($classification === 'distance_goods' && $country === 'XI')) {
                    $valid = $pdo->prepare("SELECT 1 FROM countries WHERE iso2 = ? AND is_eu = 1 AND iso2 NOT IN ('CZ','XI')");
                    $valid->execute([$country]);
                    if (!$valid->fetchColumn()) {
                        throw new \InvalidArgumentException('Zvolte jiný členský stát EU než Česko.');
                    }
                }
                $pdo->prepare('INSERT INTO oss_threshold_item_decisions
                    (supplier_id, invoice_item_id, classification, destination_country, item_fingerprint, updated_by)
                    VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE classification = VALUES(classification),
                    destination_country = VALUES(destination_country), item_fingerprint = VALUES(item_fingerprint), updated_by = VALUES(updated_by)')
                    ->execute([$supplierId, $itemId, $classification, $classification === 'excluded' ? null : $country, $fingerprint, $userId]);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } finally {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }
}
