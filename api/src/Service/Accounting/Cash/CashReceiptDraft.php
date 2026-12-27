<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Cash;

use MyInvoice\Service\Invoice\InvoiceItemKind;

final class CashReceiptDraft
{
    public static function fromInvoice(array $invoice, array $options): array
    {
        if ($invoice['status'] !== 'draft' || $invoice['document_kind'] !== 'receipt') {
            throw new CashException('receipt_draft_required', 'Na samostatný výdajový pokladní doklad lze převést jen koncept účtenky.', 409);
        }
        if ($invoice['currency'] !== 'CZK' || !empty($invoice['payment_currency_id'])) {
            throw new CashException('receipt_currency', 'Převod účtenky vyžaduje doklad i úhradu v Kč.');
        }
        $total = round((float) $invoice['total_with_vat'], 2);
        if ($total <= 0 || round((float) $invoice['amount_to_pay'], 2) !== $total
            || (float) $invoice['paid_amount'] !== 0.0 || (float) $invoice['advance_paid_amount'] !== 0.0
            || (float) $invoice['settled_outside_amount'] !== 0.0 || !empty($invoice['payment_ordered_at'])
            || !empty($invoice['linked_advances']) || !empty($invoice['advance_purchase_invoice_id'])
            || !empty($invoice['parent_purchase_invoice_id'])) {
            throw new CashException('receipt_settled', 'Převést lze jen kladnou účtenku bez úhrad a záloh.');
        }
        $vendor = (array) ($invoice['vendor_snapshot'] ?? []);
        $country = mb_strtoupper(trim((string) ($vendor['country_iso2'] ?? $vendor['country_code'] ?? $vendor['country'] ?? '')));
        if (!in_array($country, ['', 'CZ', 'ČESKÁ REPUBLIKA', 'ČESKO'], true)
            || !empty($invoice['reverse_charge']) || !empty($invoice['is_fixed_asset'])
            || empty($invoice['tax_deductible']) || !empty($invoice['vat_allocations']) || !empty($invoice['vat_overrides'])
            || !empty($invoice['procurement_order_reference']) || !empty($invoice['procurement_contract_reference'])) {
            throw new CashException('receipt_special', 'Zvláštní daňový režim, rozpis, majetek nebo nákup na objednávku zpracujte přes přijaté doklady.');
        }

        $items = InvoiceItemKind::amountLines($invoice['items']);
        if (!$items || !$invoice['vat_breakdown']) {
            throw new CashException('receipt_items', 'Doplňte položky účtenky.');
        }
        $accounts = [];
        foreach ($items as $item) {
            if (!empty($item['stock_item_id']) || !empty($item['purchase_order_line_id']) || !empty($item['is_fixed_asset'])
                || !empty($item['advance_purchase_invoice_id']) || !empty($item['accrual_from']) || !empty($item['accrual_to'])
                || !empty($item['import_tax_excluded']) || !empty($item['stock_direct_consumption'])
                || !in_array($item['expense_kind'] ?? null, [null, 'service', 'material'], true)) {
                throw new CashException('receipt_item_special', 'Položky se skladem, majetkem, objednávkou, zálohou nebo časovým rozlišením zpracujte přes přijaté doklady.');
            }
            $account = trim((string) ($item['expense_account_code'] ?? ''));
            if ($account !== '') {
                $accounts[] = $account;
            }
        }
        $account = trim((string) ($options['expense_account_code'] ?? ''));
        if ($account === '' && count(array_unique($accounts)) > 1) {
            throw new CashException('receipt_accounts', 'Účtenka má více nákladových účtů. Vyberte jeden pro celý pokladní doklad, nebo použijte přijaté doklady.');
        }
        $vat = self::vatLines($invoice);
        $description = trim('Účtenka ' . $invoice['vendor_invoice_number']);
        $itemText = trim((string) ($items[0]['description'] ?? ''));
        if ($itemText !== '') {
            $description .= ' · ' . $itemText;
        }
        return [
            'register_id' => (int) $options['cash_register_id'],
            'doc_type' => 'out',
            'purpose' => 'purchase',
            'issue_date' => $options['date'],
            'tax_date' => $vat ? $invoice['tax_date'] : null,
            'partner_name' => $vendor['company_name'] ?? $invoice['vendor_company_name'],
            'partner_ic' => $vendor['ic'] ?? $invoice['vendor_ic'],
            'partner_dic' => $invoice['vendor_dic'],
            'description' => mb_substr($description, 0, 255),
            'vat_mode' => $vat ? 'vat' : 'none',
            'total_amount' => $total,
            'vat_lines' => $vat,
            'counter_account_code' => $account !== '' ? $account : ($accounts[0] ?? null),
            'project_id' => $invoice['project_id'] ?? null,
            'post' => false,
        ];
    }

    private static function vatLines(array $invoice): array
    {
        $base = round((float) array_sum(array_column($invoice['vat_breakdown'], 'without_vat')), 2);
        $tax = round((float) array_sum(array_column($invoice['vat_breakdown'], 'vat')), 2);
        $total = round((float) $invoice['total_with_vat'], 2);
        if ((float) $invoice['rounding'] !== 0.0) {
            throw new CashException('receipt_rounding', 'Účtenku se zaokrouhlením uhraďte přes přijaté doklady.');
        }
        if ($base !== round((float) $invoice['total_without_vat'], 2) || $tax !== round((float) $invoice['total_vat'], 2)
            || round($base + $tax, 2) !== $total || $tax < 0) {
            throw new CashException('receipt_totals', 'Součet položek neodpovídá částkám účtenky. Zkontrolujte vytěžení a zaokrouhlení.');
        }
        if (!$invoice['vat_treatment']['tenant_is_vat_payer'] || $tax === 0.0) {
            return [];
        }
        if (empty($invoice['tax_date'])) {
            throw new CashException('receipt_tax_date', 'Na účtence s odpočtem DPH doplňte DUZP.');
        }
        $receiptDate = ($invoice['received_at_source'] ?? '') === 'manual' ? $invoice['received_at'] : '';
        if (substr(max($invoice['issue_date'], $receiptDate), 0, 7) > substr($invoice['tax_date'], 0, 7)) {
            throw new CashException('receipt_claim_date', 'Odpočet DPH patří do pozdějšího měsíce než DUZP. Použijte úhradu přijatého dokladu.');
        }
        if (!$invoice['vendor_is_vat_payer'] || $invoice['vat_deduction'] !== 'full') {
            throw new CashException('receipt_vat', 'Pro samostatný doklad s DPH je třeba dodavatel plátce a plný odpočet.');
        }
        foreach ($invoice['vat_treatment']['items'] as $item) {
            if (!in_array($item['effective_code'], [null, '40', '41'], true)
                || !in_array($item['state'], ['claim', 'unclassified'], true)) {
                throw new CashException('receipt_vat_classification', 'Toto členění DPH vyžaduje zpracování přes přijaté doklady.');
            }
        }
        $lines = [];
        foreach ($invoice['vat_breakdown'] as $row) {
            if ($row['without_vat'] <= 0 || $row['vat'] <= 0) {
                throw new CashException('receipt_vat_mix', 'Kombinaci zdaněných, nezdaněných nebo záporných částek zpracujte přes přijaté doklady.');
            }
            $lines[] = [
                'vat_rate' => (float) $row['vat_rate'],
                'base_amount' => round((float) $row['without_vat'], 2),
                'vat_amount' => round((float) $row['vat'], 2),
            ];
        }
        return $lines;
    }
}
