<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Repository\DocumentExtractionRepository;
use MyInvoice\Service\Document\ScanAttach\ScanExtractionNormalizer;
use MyInvoice\Service\Import\AiPdfExtractor;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Support\PaymentMethods;
use PDO;

final class CashIntakeRecommendationService
{
    public function __construct(private readonly Connection $db) {}

    public function recommend(int $supplierId, int $invoiceId): array
    {
        return $this->recommendMany($supplierId, [$invoiceId])[$invoiceId] ?? [];
    }

    public function recommendMany(int $supplierId, array $invoiceIds): array
    {
        $out = [];
        foreach (array_chunk(array_unique(array_map('intval', $invoiceIds)), 100) as $ids) {
            $invoices = $this->loadInvoices($supplierId, $ids);
            if (!$invoices) {
                continue;
            }
            $extractions = (new DocumentExtractionRepository($this->db))->mapOkBySha(
                $supplierId, array_column($invoices, 'pdf_hash'), ScanExtractionNormalizer::SCHEMA_VERSION,
            );
            $suggestions = $this->suggestions($supplierId, $invoices);
            foreach ($invoices as $invoice) {
                $id = (int) $invoice['id'];
                $scan = $extractions[(string) $invoice['pdf_hash']] ?? [];
                $suggestion = $suggestions[$id];
                [$kind, $reason, $hardBlock] = $this->classify($invoice, $scan, $suggestion['description']) + [2 => false];
                $duplicate = (bool) ($invoice['duplicate_pdf'] || $invoice['duplicate_number']
                    || $invoice['duplicate_scan'] || $invoice['duplicate_barcode'] || $invoice['cash_barcode']);
                if ($duplicate) {
                    $reason = 'Stejný doklad už je v přijatých fakturách nebo v pokladně. Zkontrolujte duplicitu.';
                } elseif ($invoice['similar_cash'] && !$hardBlock) {
                    $reason = 'V pokladně už je nákup u stejného dodavatele ve stejný den a za stejnou částku. Ověřte, zda jde o jiný nákup.';
                }
                $original = trim((string) $invoice['pdf_path']) !== '';
                $out[$id] = [
                    'kind' => $kind,
                    'duplicate' => $duplicate,
                    'hard_block' => $hardBlock,
                    'reason' => $reason,
                    'expense_account_code' => $suggestion['account'],
                    'explicit_account' => $suggestion['explicit_account'],
                    'dimensions' => $suggestion['dimensions'],
                    'has_original' => $original,
                    'auto_eligible' => $original && !$duplicate && !$invoice['similar_cash']
                        && $kind === 'cash_receipt' && $this->autoEligible($invoice, $scan),
                ];
            }
        }
        return $out;
    }

    private function classify(array $invoice, array $scan, string $items): array
    {
        $data = $scan['payload'] ?? [];
        $payment = is_array($data['payment'] ?? null) ? $data['payment'] : [];
        $settlement = $payment['settlement'] ?? null;
        $text = $invoice['note_above_items'] . "\n" . $invoice['note_below_items'] . "\n" . $items;
        if ($invoice['document_kind'] === 'credit_note' || ($scan['document_kind'] ?? null) === 'credit_note'
            || (float) $invoice['total_with_vat'] < 0 || ($scan['total_with_vat'] ?? 0) < 0
            || preg_match('/\b(vratka|vrácení peněz|refund|dobropis)\b/iu', $text)) {
            return ['refund', 'Vratku nebo dobropis zpracujte samostatně.'];
        }
        if ($settlement === 'atm' || preg_match('/\b(výběr (?:hotovosti|z bankomatu)|ATM withdrawal|cash withdrawal|ATM výběr)\b/iu', $text)) {
            return ['unknown', 'Výběr z bankomatu je převod peněz, nikoli nákup.', true];
        }
        if ($settlement === 'employee' || preg_match('/\b((?:uhradil|zaplatil|platil)[ao]? (?:zaměstnan|pracovní)\w*|ze svého|ze soukromých prostředků|paid by employee)\b/iu', $text)) {
            return ['employee', 'Nákup zaplatil pracovník ze svého. Ověřte vyúčtování se zaměstnancem.'];
        }
        if ($settlement === 'mixed' || preg_match('/\b(cashback|cash back|kombinovaná platba|částečná úhrada)\b/iu', $text)) {
            return ['unknown', 'Kombinovanou nebo částečnou platbu ověřte jednotlivě.', true];
        }
        $method = PaymentMethods::normalizeNullable($payment['method'] ?? null);
        $source = $invoice['payment_method_source'];
        $recorded = in_array($source, ['ai', 'manual'], true) ? $invoice['payment_method'] : null;
        if ($source === 'manual' && $recorded === 'cash' && in_array($method, ['bank_transfer', 'direct_debit', 'card'], true)) {
            $method = null;
        }
        if (!empty($invoice['card_last4']) || !empty($scan['card_last4']) || $recorded === 'card' || $method === 'card') {
            return ['card', 'Doklad uvádí platbu kartou. Zkontrolujte karetní transakci.'];
        }
        if ($invoice['payment_ordered_at'] || in_array($recorded, ['bank_transfer', 'direct_debit'], true)
            || in_array($method, ['bank_transfer', 'direct_debit'], true)) {
            return ['bank', 'Doklad uvádí bankovní úhradu nebo má platební příkaz. Ověřte úhradu v bance.'];
        }
        if ($recorded !== 'cash' || ($method !== null && $method !== 'cash')
            || !in_array($invoice['document_kind'], ['receipt', 'invoice'], true)
            || ($settlement !== null && $settlement !== 'cash_paid')
            || (float) $invoice['amount_to_pay'] <= 0) {
            return ['unknown', 'Hotovostní úhradu nelze spolehlivě určit. Zkontrolujte doklad.'];
        }
        $paid = ($data['already_paid'] ?? null) === true && $method === 'cash'
            && is_numeric($payment['method_confidence'] ?? null) && $payment['method_confidence'] >= 0.7
            && $payment['method_confidence'] <= 1;
        if ($source === 'ai' && !$paid) {
            return ['unknown', 'Forma úhrady je hotovost, ale zaplacení není potvrzené.'];
        }
        return [
            $invoice['document_kind'] === 'receipt' ? 'cash_receipt' : 'cash_invoice',
            $paid ? 'Podle dokladu bylo zaplaceno hotově.' : 'U dokladu je ručně zadaná hotovost. Ověřte skutečnou úhradu.',
        ];
    }

    private function autoEligible(array $invoice, array $scan): bool
    {
        $data = $scan['payload'] ?? [];
        $total = $scan['amount_due'] ?? $scan['total_with_vat'] ?? null;
        return $invoice['status'] === 'draft' && $invoice['payment_method_source'] === 'ai'
            && ($data['payment']['settlement'] ?? null) === 'cash_paid'
            && ($data['payment']['method_confidence'] ?? 0) >= 0.95
            && ($scan['document_kind'] ?? null) === 'receipt'
            && !in_array($scan['company_role'] ?? null, ['vendor', 'both'], true)
            && !empty($invoice['vendor_invoice_number']) && $invoice['vendor_invoice_number'] === ($scan['document_number'] ?? null)
            && $invoice['issue_date'] === ($scan['issue_date'] ?? null)
            && !empty($invoice['ic']) && $invoice['ic'] === ($scan['vendor_ico'] ?? null)
            && $invoice['currency'] === 'CZK' && ($scan['currency'] ?? null) === 'CZK'
            && $total !== null && abs($total - (float) $invoice['total_with_vat']) < 0.005
            && empty($data['advance_reference']) && !$invoice['advance_purchase_invoice_id']
            && (float) $invoice['advance_paid_amount'] === 0.0 && (float) $invoice['settled_outside_amount'] === 0.0
            && !$invoice['vendor_number_seq']
            && in_array(trim((string) $invoice['extraction_warning']), ['', AiPdfExtractor::PAID_PER_DOCUMENT_WARNING], true)
            && (!$invoice['extraction_review'] || json_decode($invoice['extraction_review'], true) === ['paid_per_document' => true]);
    }

    private function loadInvoices(int $supplierId, array $ids): array
    {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $other = static fn (string $match): string =>
            "EXISTS (SELECT 1 FROM purchase_invoices o
                      WHERE o.supplier_id = p.supplier_id AND o.id <> p.id AND $match
                        AND (o.status <> 'cancelled' OR EXISTS (
                            SELECT 1 FROM purchase_cash_intake link
                            JOIN cash_documents c ON c.supplier_id = link.supplier_id AND c.id = link.cash_document_id
                            WHERE link.supplier_id = o.supplier_id AND link.purchase_invoice_id = o.id
                              AND c.status <> 'reversed')))";
        $pdf = $other("p.pdf_hash <> '' AND o.pdf_hash = p.pdf_hash");
        $barcode = $other("p.external_barcode <> '' AND o.external_barcode = p.external_barcode");
        $number = $other("p.vendor_invoice_number <> '' AND o.vendor_id = p.vendor_id
            AND o.vendor_invoice_number = p.vendor_invoice_number AND o.issue_date = p.issue_date
            AND o.currency_id = p.currency_id AND o.total_with_vat = p.total_with_vat
            AND o.document_kind IN ('invoice','receipt') AND p.document_kind IN ('invoice','receipt')");
        $stmt = $this->db->pdo()->prepare(
            "SELECT p.id, p.vendor_invoice_number, p.vendor_number_seq, p.document_kind, p.issue_date, p.total_with_vat,
                    p.amount_to_pay, p.advance_paid_amount, p.advance_purchase_invoice_id, p.settled_outside_amount,
                    p.payment_method_source, p.payment_method, p.payment_ordered_at, p.card_last4, p.status,
                    p.pdf_path, p.pdf_hash, p.extraction_warning, p.extraction_review, p.note_above_items, p.note_below_items,
                    v.ic, cur.code AS currency, $pdf AS duplicate_pdf, $number AS duplicate_number, $barcode AS duplicate_barcode,
                    EXISTS (SELECT 1 FROM documents d
                            JOIN document_links l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
                            JOIN cash_documents cd ON cd.supplier_id = l.supplier_id AND cd.id = l.entity_id
                            WHERE d.supplier_id = p.supplier_id AND d.sha256 = p.pdf_hash AND p.pdf_hash <> ''
                              AND d.deleted_at IS NULL AND d.scope = 'company' AND l.entity_type = 'cash_document'
                              AND cd.status <> 'reversed' AND cd.doc_type = 'out') AS duplicate_scan,
                    EXISTS (SELECT 1 FROM cash_documents cd WHERE cd.supplier_id = p.supplier_id
                              AND cd.external_barcode = p.external_barcode AND p.external_barcode <> ''
                              AND cd.status <> 'reversed' AND cd.doc_type = 'out') AS cash_barcode,
                    EXISTS (SELECT 1 FROM cash_documents cd WHERE cd.supplier_id = p.supplier_id
                              AND v.ic <> '' AND cd.partner_ic = v.ic AND cd.issue_date = p.issue_date
                              AND cd.purpose = 'purchase' AND cd.status IN ('draft','posted') AND cd.doc_type = 'out'
                              AND cd.currency_code = cur.code AND COALESCE(cd.amount_foreign, cd.total_amount) = p.total_with_vat) AS similar_cash,
                    (SELECT h.id FROM purchase_invoices h WHERE h.supplier_id = p.supplier_id AND h.vendor_id = p.vendor_id
                       AND h.issue_date <= p.issue_date AND h.id <> p.id AND h.status IN ('booked','paid')
                       AND h.document_kind IN ('invoice','receipt') ORDER BY h.issue_date DESC, h.id DESC LIMIT 1) AS previous_invoice,
                    (SELECT cd.id FROM cash_documents cd WHERE cd.supplier_id = p.supplier_id AND cd.partner_ic = v.ic
                       AND v.ic <> '' AND cd.purpose = 'purchase' AND cd.status = 'posted' AND cd.doc_type = 'out'
                       AND cd.issue_date <= p.issue_date ORDER BY cd.issue_date DESC, cd.id DESC LIMIT 1) AS previous_cash
               FROM purchase_invoices p
               JOIN clients v ON v.id = p.vendor_id AND v.supplier_id = p.supplier_id
               JOIN currencies cur ON cur.id = p.currency_id AND cur.supplier_id = p.supplier_id
              WHERE p.supplier_id = ? AND p.id IN ($in)"
        );
        $stmt->execute([$supplierId, ...$ids]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function suggestions(int $supplierId, array $invoices): array
    {
        $current = array_column($invoices, 'id');
        $ids = [
            'purchase_invoice' => array_unique([...$current, ...array_filter(array_column($invoices, 'previous_invoice'))]),
            'cash_document' => array_unique(array_filter(array_column($invoices, 'previous_cash'))),
        ];
        $dims = new DimensionRepository($this->db);
        $enabled = $dims->enabled($supplierId);
        $dimensions = $codes = $dates = $descriptions = [];
        foreach ($ids as $type => $docIds) {
            if (!$docIds) {
                continue;
            }
            $in = implode(',', array_fill(0, count($docIds), '?'));
            $cash = $type === 'cash_document';
            $from = $cash
                ? 'cash_documents d'
                : 'purchase_invoices d LEFT JOIN purchase_invoice_items i ON i.purchase_invoice_id = d.id AND ' . InvoiceItemKind::sqlAmountLine('i');
            $fields = $cash
                ? 'd.counter_account_code AS code, NULL AS description'
                : 'i.expense_account_code AS code, i.description';
            $stmt = $this->db->pdo()->prepare(
                "SELECT d.id, d.issue_date, $fields, a.id AS account_id
                   FROM $from
                   LEFT JOIN chart_of_accounts a ON a.supplier_id = d.supplier_id
                    AND a.is_active = 1 AND a.account_type = 'expense' AND a.account_code LIKE '5%'
                    AND a.account_code = " . ($cash ? 'd.counter_account_code' : 'i.expense_account_code') . "
                  WHERE d.supplier_id = ? AND d.id IN ($in)"
            );
            $stmt->execute([$supplierId, ...$docIds]);
            foreach ($stmt as $row) {
                $id = (int) $row['id'];
                $dates[$type][$id] = $row['issue_date'];
                if (trim((string) $row['code']) !== '') {
                    $codes[$type][$id][$row['code']] = $row['account_id'] ? $row['code'] : null;
                }
                if (!$cash && $row['description']) {
                    $descriptions[$id][] = $row['description'];
                }
            }
            $stmt = $this->db->pdo()->prepare(
                "SELECT e.active_source_id, a.account_code, a.is_active
                   FROM journal_entries e
                   JOIN journal_entry_lines l ON l.entry_id = e.id AND l.supplier_id = e.supplier_id
                   JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = e.supplier_id
                  WHERE e.supplier_id = ? AND e.source_type = ? AND e.active_source_id IN ($in)
                    AND a.account_type = 'expense' AND a.account_code LIKE '5%'"
            );
            $stmt->execute([$supplierId, $cash ? 'cash' : 'purchase_invoice', ...$docIds]);
            foreach ($stmt as $row) {
                $codes[$type][$row['active_source_id']][$row['account_code']] = $row['is_active'] ? $row['account_code'] : null;
            }
            if ($enabled) {
                [$typeSql, $typeParams] = $dims->visibleSql($supplierId, 't');
                [$valueSql, $valueParams] = $dims->visibleSql($supplierId, 'v');
                $stmt = $this->db->pdo()->prepare(
                    "SELECT d.doc_id, d.dimension_type_id, d.dimension_value_id, d.item_no
                       FROM document_dimensions d
                       JOIN dimension_types t ON t.id = d.dimension_type_id AND t.is_active = 1 AND t.show_on_documents = 1
                       JOIN dimension_values v ON v.id = d.dimension_value_id AND v.type_id = t.id AND v.is_active = 1
                      WHERE d.supplier_id = ? AND d.doc_type = ? AND d.doc_id IN ($in)
                        AND $typeSql AND $valueSql ORDER BY d.item_no"
                );
                $stmt->execute([$supplierId, $type, ...$docIds, ...$typeParams, ...$valueParams]);
                foreach ($stmt as $row) {
                    $id = (int) $row['doc_id'];
                    if ((int) $row['item_no'] === 0) {
                        $dimensions[$type][$id][(int) $row['dimension_type_id']] = (int) $row['dimension_value_id'];
                    } else {
                        $dimensions[$type][$id] = [];
                    }
                }
            }
        }
        $out = [];
        foreach ($invoices as $invoice) {
            $id = (int) $invoice['id'];
            $prior = (int) $invoice['previous_invoice'];
            $cashId = (int) $invoice['previous_cash'];
            $type = 'purchase_invoice';
            if (($dates['cash_document'][$cashId] ?? '') >= ($dates['purchase_invoice'][$prior] ?? '')) {
                $type = 'cash_document';
                $prior = $cashId;
            }
            $accounts = $codes['purchase_invoice'][$id] ?? $codes[$type][$prior] ?? [];
            $out[$id] = [
                'account' => count($accounts) === 1 ? reset($accounts) : null,
                'explicit_account' => !empty($codes['purchase_invoice'][$id]),
                'dimensions' => $dimensions['purchase_invoice'][$id] ?? $dimensions[$type][$prior] ?? [],
                'description' => implode("\n", $descriptions[$id] ?? []),
            ];
        }
        return $out;
    }
}
