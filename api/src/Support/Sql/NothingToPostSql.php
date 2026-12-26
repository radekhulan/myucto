<?php

declare(strict_types=1);

namespace MyInvoice\Support\Sql;

use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\Invoice\MultiPurposeVoucher;

/**
 * Doklad bez předpisu, bez čerpání zálohy i bez pohybu mezi účty.
 * Argument je alias (nebo jméno) tabulky `invoices`, nikdy uživatelský vstup.
 */
final class NothingToPostSql
{
    public static function issued(string $invoice): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/D', $invoice) !== 1) {
            throw new \InvalidArgumentException('Neplatný alias.');
        }
        $amount = InvoiceItemKind::sqlAmountLine('ntp');
        $rate = "COALESCE(NULLIF({$invoice}.exchange_rate, 0), 1)";
        $base = "COALESCE(ntp.import_tax_base_czk, ROUND(ntp.total_without_vat * {$rate}, 2))";
        $vat = "COALESCE(ntp.import_tax_vat_czk, ROUND(ntp.total_vat * {$rate}, 2))";
        $revenue = self::revenue($invoice);
        $discount = "CASE WHEN ntp.total_without_vat > 0 AND {$invoice}.discount_percent > 0 THEN
                    COALESCE((SELECT ntp.total_without_vat *
                              SUM(CASE WHEN d.item_kind = 'discount' AND d.revenue_account_code IS NULL AND d.posting_rule_key IS NULL
                                  THEN COALESCE(d.import_tax_base_czk, ROUND(d.total_without_vat * {$rate}, 2)) ELSE 0 END) /
                              NULLIF(SUM(CASE WHEN d.item_kind = 'standard' AND d.total_without_vat > 0 THEN d.total_without_vat ELSE 0 END), 0)
                       FROM invoice_items d WHERE d.invoice_id = ntp.invoice_id AND d.vat_rate_id = ntp.vat_rate_id
                        AND d.vat_classification_code <=> ntp.vat_classification_code), 0)
                    ELSE 0 END";
        $vatRate = "TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM CAST(ntp.vat_rate_snapshot AS DECIMAL(6,2))))";
        $output = self::rule($invoice, "CONCAT('invoice.vat.output.', {$vatRate})");
        $fallback = PostingService::OUTPUT_VAT_ACCOUNT;
        $common = self::rule($invoice, "'invoice.vat.output'");
        return "(CASE WHEN {$invoice}.invoice_type = 'invoice' AND {$invoice}.parent_invoice_id IS NULL
                    AND {$invoice}.total_with_vat = 0 AND {$invoice}.total_without_vat = 0 AND {$invoice}.total_vat = 0
                    AND COALESCE({$invoice}.advance_paid_amount, 0) = 0 AND COALESCE({$invoice}.import_total_with_vat_czk, 0) = 0
                 THEN EXISTS (
                        SELECT 1 FROM invoice_items ntp
                         WHERE ntp.invoice_id = {$invoice}.id AND {$amount}
                        HAVING COUNT(*) > 0 AND COUNT(ntp.advance_invoice_id) = 0
                           AND SUM({$base}) = 0 AND SUM({$vat}) = 0
                   ) AND NOT EXISTS (
                        SELECT 1 FROM invoice_items ntp
                         WHERE ntp.invoice_id = {$invoice}.id AND {$amount} AND {$vat} <> 0
                      GROUP BY CASE WHEN ntp.oss_applicable = 1 THEN 'OSS' ELSE COALESCE({$output}, {$common}, '{$fallback}') END
                        HAVING SUM({$vat}) <> 0
                   ) AND NOT EXISTS (
                        SELECT 1 FROM invoice_items ntp
                         WHERE ntp.invoice_id = {$invoice}.id AND {$amount} AND {$base} <> 0
                           AND (ntp.item_kind <> 'discount' OR ntp.revenue_account_code IS NOT NULL OR ntp.posting_rule_key IS NOT NULL)
                      GROUP BY {$revenue}
                        HAVING ROUND(SUM({$base} + {$discount}), 2) <> 0
                   )
                 ELSE 0 END)";
    }

    private static function rule(string $invoice, string $key): string
    {
        return "(SELECT pr.credit_account_code FROM posting_rules pr
                  WHERE pr.rule_key = {$key} AND pr.is_active = 1
                    AND (pr.supplier_id = {$invoice}.supplier_id OR pr.supplier_id IS NULL)
               ORDER BY pr.supplier_id IS NULL, pr.priority DESC LIMIT 1)";
    }

    private static function revenue(string $invoice): string
    {
        $default = PostingService::DEFAULT_ISSUED_RULE_KEY;
        $header = self::rule($invoice, "COALESCE(NULLIF({$invoice}.revenue_rule_key, ''), '{$default}')");
        $row = self::rule($invoice, 'ntp.posting_rule_key');
        $voucher = MultiPurposeVoucher::untaxedLineSql('ntp', 'si');
        $asset = self::rule($invoice, "'asset.sale.revenue'");
        $smallAsset = self::rule($invoice, "'small_asset.sale.revenue'");
        return "CASE WHEN ntp.asset_id IS NOT NULL THEN COALESCE({$asset}, '641')
                     WHEN ntp.small_asset_id IS NOT NULL THEN COALESCE({$smallAsset}, '642')
                     WHEN EXISTS (SELECT 1 FROM stock_items si WHERE si.id = ntp.stock_item_id
                                   AND si.supplier_id = {$invoice}.supplier_id AND {$voucher}) THEN 'voucher'
                     ELSE COALESCE(
                         ntp.revenue_account_code,
                         CASE WHEN ntp.posting_rule_key IS NOT NULL THEN {$row} END,
                         (SELECT si.revenue_account_code FROM stock_items si
                           WHERE si.id = ntp.stock_item_id AND si.supplier_id = {$invoice}.supplier_id),
                         (SELECT a.revenue_account_code FROM stock_item_categories m
                            JOIN stock_categories c ON c.id = m.category_id AND c.supplier_id = m.supplier_id
                       LEFT JOIN stock_categories a ON a.supplier_id = m.supplier_id AND a.revenue_account_code IS NOT NULL
                                                   AND c.path LIKE CONCAT(a.path, '%')
                           WHERE m.stock_item_id = ntp.stock_item_id AND m.supplier_id = {$invoice}.supplier_id
                        ORDER BY m.is_primary DESC, m.display_order, m.category_id, a.depth DESC LIMIT 1),
                         (SELECT r.target_account_code FROM revenue_classification_rules r
                           WHERE r.supplier_id = {$invoice}.supplier_id AND r.is_active = 1 AND ntp.item_kind = 'standard'
                             AND (r.item_code IS NULL OR LOWER(TRIM(r.item_code)) = LOWER(TRIM(ntp.seller_item_code)))
                             AND (r.vat_rate IS NULL OR r.vat_rate = ntp.vat_rate_snapshot)
                             AND (r.description_contains IS NULL OR
                                  TRIM(REGEXP_REPLACE(LOWER(ntp.description), '[^[:alnum:]]+', ' ')) COLLATE utf8mb4_unicode_ci LIKE
                                  CONCAT('%', TRIM(REGEXP_REPLACE(LOWER(r.description_contains), '[^[:alnum:]]+', ' ')), '%'))
                        ORDER BY r.priority, r.hit_count DESC, r.id LIMIT 1),
                         {$header}, '602')
                 END";
    }
}
