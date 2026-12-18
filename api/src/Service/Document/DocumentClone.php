<?php

declare(strict_types=1);

namespace MyInvoice\Service\Document;

final class DocumentClone
{
    private const PURCHASE_HEADER = [
        'vendor_id', 'vendor_company_name', 'document_kind', 'currency_id', 'reverse_charge',
        'prices_include_vat', 'is_fixed_asset', 'vat_deduction', 'vat_deduction_percent',
        'tax_deductible', 'language', 'note_above_items', 'note_below_items', 'payment_method',
        'rounding', 'expense_category_id', 'project_id', 'vat_classification_code',
    ];
    private const PURCHASE_ITEM = [
        'description', 'quantity', 'duration_minutes', 'unit', 'unit_price_without_vat', 'vat_rate_id',
        'vat_classification_code', 'is_fixed_asset', 'expense_kind', 'expense_account_code',
        'counter_account_code', 'posting_rule_key', 'stock_item_id', 'seller_item_code', 'item_ean',
        'intrastat_cn8_code', 'intrastat_country_of_origin',
    ];

    public static function sourceId(array &$body): ?int
    {
        if (!array_key_exists('cloned_from_id', $body)) {
            return null;
        }
        $raw = $body['cloned_from_id'];
        unset($body['cloned_from_id']);
        $id = is_int($raw) || is_string($raw) ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($id === false) {
            throw new \InvalidArgumentException('Neplatné ID zdrojového dokladu.');
        }
        return $id;
    }

    public static function internal(array $document, string $today): array
    {
        return [
            'kind' => $document['kind'], 'title' => $document['title'], 'note' => $document['note'],
            'document_date' => $today, 'entry_date' => $today,
            'partner_id' => $document['partner_id'], 'partner_name' => $document['partner_name'],
            'lines' => array_map(
                static fn (array $line): array => self::select($line, ['account_code', 'side', 'amount', 'is_red_storno', 'cost_center', 'dimensions', 'pair_no', 'line_text']),
                $document['lines'],
            ),
            'document_links' => [],
        ];
    }

    public static function cash(array $document, string $today): array
    {
        $purpose = (string) $document['purpose'];
        $linked = in_array($purpose, ['invoice_payment', 'purchase_payment', 'payroll'], true)
            || $document['invoice_id'] !== null || $document['purchase_invoice_id'] !== null;
        $vatLines = $linked ? [] : self::cashVatLines($document);
        return [
            'register_id' => $document['register_id'], 'doc_type' => $document['doc_type'],
            'purpose' => $linked ? 'other' : $purpose,
            'issue_date' => $today, 'tax_date' => $today,
            'description' => $document['description'], 'total_amount' => (float) $document['total_amount'],
            'partner_name' => $document['partner_name'], 'partner_ic' => $document['partner_ic'], 'partner_dic' => $document['partner_dic'],
            'amount_foreign' => $document['amount_foreign'] ?? null, 'fx_rate' => null,
            'vat_mode' => $linked ? 'none' : $document['vat_mode'],
            'vat_lines' => $vatLines,
            'rule_key' => $linked ? null : $document['rule_key'],
            'counter_account_code' => $linked ? null : $document['counter_account_code'],
            'post' => false,
        ];
    }

    private static function cashVatLines(array $document): array
    {
        $lines = array_map(
            static fn (array $line): array => self::select($line, ['vat_rate', 'base_amount', 'vat_amount',
                'vat_deduction', 'vat_deduction_percent', 'tax_treatment', 'is_fixed_asset']),
            $document['vat_lines'],
        );
        $rate = (float) ($document['fx_rate'] ?? 0);
        $foreign = $document['amount_foreign'] ?? null;
        if ($lines === [] || $foreign === null || $rate <= 0.0) {
            return $lines;
        }
        $remaining = (float) $foreign;
        foreach ($lines as &$line) {
            $line['base_amount'] = round((float) $line['base_amount'] / $rate, 2);
            $line['vat_amount'] = round((float) $line['vat_amount'] / $rate, 2);
            $remaining -= $line['base_amount'] + $line['vat_amount'];
        }
        unset($line);
        $last = array_key_last($lines);
        $lines[$last]['vat_amount'] = round($lines[$last]['vat_amount'] + $remaining, 2);
        return $lines;
    }

    public static function purchase(array $document, string $today): array
    {
        return self::select($document, self::PURCHASE_HEADER) + [
            'issue_date' => $today, 'due_date' => $today,
            'tax_date' => null, 'received_at' => null,
            'vendor_invoice_number' => '', 'payment_variable_symbol' => '', 'varsymbol' => null,
            'vendor_is_vat_payer' => $document['vendor_current_is_vat_payer'] ?? null,
            'items' => array_values(array_map(self::purchaseItem(...), array_filter(
                $document['items'], static fn (array $line): bool => empty($line['advance_purchase_invoice_id']),
            ))),
        ];
    }

    private static function purchaseItem(array $item): array
    {
        $kind = $item['item_kind'] ?? 'standard';
        return $kind === 'text'
            ? ['item_kind' => $kind, 'description' => $item['description']]
            : ['item_kind' => $kind] + self::select($item, self::PURCHASE_ITEM);
    }

    private static function select(array $data, array $keys): array
    {
        return array_intersect_key($data, array_fill_keys($keys, true));
    }
}
