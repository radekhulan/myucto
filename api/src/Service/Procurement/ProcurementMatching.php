<?php

declare(strict_types=1);

namespace MyInvoice\Service\Procurement;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalRequirements;
use MyInvoice\Service\PurchaseInvoice\VendorNumberDuplicates;
use MyInvoice\Service\Stock\PurchaseLineStockMatcher;

final class ProcurementMatching
{
    private const ZERO = ['qty' => 0, 'net' => 0, 'gross' => 0];
    private const UNUSABLE = ['source_missing', 'source_changed', 'supplier_changed', 'currency_changed', 'source_expired',
        'source_unavailable', 'stock_changed', 'line_changed', 'different_unit', 'over_amount', 'over_quantity'];

    public function __construct(
        private readonly Connection $db,
        private readonly ProcurementSettings $settings,
        private readonly ProcurementMatchRepository $repo,
        private readonly ProcurementMatchDimensions $dimensions,
        private readonly PurchaseApprovalWorkflowSettingsRepository $approvers,
        private readonly ActivityLogger $logger,
        private readonly PurchaseLineStockMatcher $stockMatcher,
    ) {}

    public function preview(int $supplierId, int $invoiceId, string $search = '', ?int $submitter = null): array
    {
        $settings = $this->settings->get($supplierId);
        if (!$settings['enabled']) return ['enabled' => false];
        $state = $this->load($supplierId, $invoiceId, $settings);
        if ($settings['exclude_self'] && $submitter !== null && isset($state['requesters'][$submitter])
            && $state['invoice']['approval_status'] === 'none') $state['reasons'][] = 'self_approval_excluded';
        $invoice = $state['invoice'];
        $choices = $this->repo->sources($supplierId, $this->repo->candidateIds($supplierId, $invoice, $settings, $search), false);
        $choices += $state['sources'];
        $references = array_filter([
            'order' => $invoice['procurement_order_reference'], 'contract' => $invoice['procurement_contract_reference'],
        ]);
        $suggestionsEnabled = $settings['ai_enabled'] && self::ordinary($invoice) && $invoice['status']==='draft';
        $eligible = [];
        if ($suggestionsEnabled) {
            $spent = $this->repo->previous($supplierId, $invoiceId, $choices, false);
            foreach ($choices as $key=>$choice) {
                if ($choice['approval_run_id'] === null || self::sourceIssues($invoice,$choice,$settings)!==[]) continue;
                $choice['available'] = self::units($choice['net_amount'],2) - ($spent[$key]['net'] ?? 0);
                if ($choice['available'] > 0) $eligible[$key] = $choice;
            }
        }
        $stockProposals = $suggestionsEnabled ? $this->stockMatcher->match($supplierId, (int) $invoice['vendor_id'], $state['items']) : [];
        $lines = [];
        foreach ($state['items'] as $id => $item) {
            $lines[] = [
                'id' => $id, 'description' => $item['description'], 'unit' => $item['unit'],
                'quantity' => $item['quantity'], 'net_amount' => $item['total_without_vat'],
                'parts' => $state['parts'][$id] ?? [], 'issues' => $state['item_issues'][$id] ?? [],
                'suggestion' => !$suggestionsEnabled ? null : self::suggest($item, $eligible, $references, $invoice, $stockProposals[$id]['stock_item_id'] ?? null),
            ];
        }
        return [
            'enabled' => true, 'editable' => self::editable($invoice, $state['allocations']) && self::ordinary($invoice),
            'currency' => $invoice['currency'], 'lines' => $lines, 'references' => (object) $references,
            'choices' => array_values(array_map(self::publicSource(...), $choices)),
            'issues' => $state['reasons'], 'requesters' => array_values($state['requesters']),
            'short_eligible' => $state['reasons'] === [], 'version' => self::version($state),
        ];
    }

    public function assign(int $supplierId, int $invoiceId, int $actorId, array $input, string $version, ?array $references = null): void
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $invoice = $this->repo->invoice($supplierId, $invoiceId, true);
            $settings = $this->settings->get($supplierId, true);
            if (!$settings['enabled']) throw new ProcurementException('procurement_disabled', 'Párování nákupů není zapnuté.', 409);
            $current = $this->repo->allocations($supplierId, $invoiceId, true);
            if (!self::editable($invoice, $current) || !self::ordinary($invoice)) {
                throw new ProcurementException('procurement_invoice_locked', 'Přiřazení lze měnit u běžného konceptu před schválením.', 409);
            }
            $items = $this->repo->items($invoiceId, true);
            if (!hash_equals(self::version(['invoice' => $invoice, 'items' => $items, 'allocations' => $current]), $version)) {
                throw new ProcurementException('procurement_invoice_changed', 'Faktura nebo přiřazení se změnily. Načtěte aktuální údaje.', 409);
            }
            $parts = self::parse($input);
            $ids = array_values(array_unique(array_column($parts, 'line_id')));
            $sources = $this->repo->sources($supplierId, $ids, true);
            $allocations = $this->buildAllocations($parts, $items, $sources, $current, $invoice, $settings, $actorId);
            $projection = $this->dimensions->projection($supplierId, $items, $sources, $allocations, true);
            $this->dimensions->apply($supplierId, $invoiceId, $items, array_diff_key($projection['expected'], $projection['invalid']));
            $this->syncStockLinks($invoiceId, $items, $current, $allocations, $sources, $this->repo->stock($supplierId, $sources, true), $invoice, $settings);
            $this->repo->replace($supplierId, $invoiceId, $allocations);
            if ($references !== null) {
                $this->repo->setReferences($supplierId, $invoiceId, self::inputReference($references['order'] ?? null), self::inputReference($references['contract'] ?? null));
            }
            $this->logger->log('purchase_invoice.procurement_allocations', $actorId, 'purchase_invoice', $invoiceId, [
                'allocations' => array_map(static fn (array $a): array => array_diff_key($a, ['item_fingerprint' => true]), $allocations),
            ], supplierId: $supplierId);
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if (!TransactionFailure::rollbackIfAborted($pdo,$e) && $own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function shortPlan(int $supplierId, int $invoiceId, bool $lock = false, ?int $submitter = null): ?array
    {
        $settings = $this->settings->get($supplierId);
        if (!$settings['enabled'] || !$settings['short_approval']) return null;
        if ($lock) {
            $settings = $this->settings->get($supplierId, true);
            if (!$settings['enabled'] || !$settings['short_approval']) return null;
        }
        $state = $this->load($supplierId, $invoiceId, $settings, $lock);
        if ($state['reasons'] !== [] || $state['invoice']['status'] !== 'draft') return null;
        if ($settings['exclude_self'] && $submitter !== null && isset($state['requesters'][$submitter])) return null;
        $evidence = [];
        $byRequester = [];
        foreach ($state['allocations'] as $part) {
            $source = $state['sources'][(int) $part['line_id']];
            $requester = (int) $source['requester_id'];
            $details = [
                'document_id' => (int) $source['document_id'], 'document_revision' => (int) $source['revision'],
                'line_id' => (int) $source['id'], 'invoice_item_id' => (int) $part['purchase_invoice_item_id'], 'approval_run_id' => (int) $source['approval_run_id'],
                'quantity' => $part['quantity'], 'net_amount' => $part['net_amount'], 'gross_amount' => $part['gross_amount'],
                'confirmed_by' => $part['confirmed_by'], 'confirmed_at' => $part['confirmed_at'],
                'dimensions' => json_decode((string) $source['dimension_ids'], true),
            ];
            $evidence[] = $details + ['requester_id' => $requester];
            $byRequester[$requester][] = $details;
        }
        ksort($byRequester, SORT_NUMERIC);
        $invoice = $state['invoice'];
        $rate = $invoice['currency'] === 'CZK' ? 1 : (float) $invoice['exchange_rate'];
        $fingerprint = PurchaseApprovalRequirements::fingerprint([
            self::invoiceEvidence($invoice), array_map(self::itemFingerprint(...), $state['items']), $evidence, $settings['revision'], $settings['exclude_self'],
        ]);
        $groups = [];
        foreach ($byRequester as $id => $parts) {
            $groups[] = [
                'key' => 'procurement:requester:' . $id, 'stage' => 0, 'name' => 'Potvrzení žadatele', 'mode' => 'all',
                'dimension_value_id' => null, 'dimension_name' => null, 'rule_id' => null, 'rule_name' => 'Schválený nákup',
                'amount_czk' => round(array_sum(array_column($parts, 'net_amount')) * $rate, 2),
                'fingerprint' => $fingerprint,
                'participants' => [['user_id' => $id, 'principal_user_ids' => [$id], 'name' => $state['requesters'][$id]['name'], 'valid_until' => null]],
            ];
        }
        return ['fingerprint' => $fingerprint, 'groups' => $groups, 'evidence' => $evidence, 'requester_ids' => array_keys($byRequester)];
    }

    public function consume(int $supplierId, int $invoiceId): void
    {
        if (!$this->db->pdo()->inTransaction()) throw new \LogicException('Čerpání nákupu vyžaduje transakci.');
        if (!$this->repo->hasAllocations($supplierId, $invoiceId)) return;
        $settings = $this->settings->get($supplierId, true);
        if (!$settings['enabled']) return;
        $state = $this->load($supplierId, $invoiceId, $settings, true);
        if ($state['invoice']['status'] !== 'draft' || !self::ordinary($state['invoice']) || $state['duplicate']) return;
        $ids = [];
        foreach ($state['parts'] as $itemId => $parts) {
            if (!isset($state['items'][$itemId]) || $state['items'][$itemId]['advance_purchase_invoice_id'] !== null) continue;
            foreach ($parts as $part) {
                if (array_intersect(self::UNUSABLE, $part['issues']) === []) $ids[] = $part['id'];
            }
        }
        $this->repo->markConsumed($supplierId, $invoiceId, $ids);
    }

    private function load(int $supplierId, int $invoiceId, array $settings, bool $lock = false): array
    {
        $invoice = $this->repo->invoice($supplierId, $invoiceId, $lock);
        $items = $this->repo->items($invoiceId, $lock);
        $allocations = $this->repo->allocations($supplierId, $invoiceId, $lock);
        $sources = $this->repo->sources($supplierId, array_values(array_unique(array_column($allocations, 'line_id'))), $lock);
        $previous = $this->repo->previous($supplierId, $invoiceId, $sources, $lock);
        $stock = $this->repo->stock($supplierId, $sources, $lock);
        $dimensions = $this->dimensions->projection($supplierId, $items, $sources, $allocations, $lock);
        $dimensionErrors = $this->dimensions->mismatches($supplierId, $invoice, $items, $dimensions['expected'], $lock);
        $requesters = $this->approvers->approvers($supplierId, array_values(array_unique(array_map('intval', array_column($sources, 'requester_id')))));
        $duplicate = $allocations !== [] && ($this->repo->exactDuplicate($supplierId, $invoice)
            || VendorNumberDuplicates::likely($this->db->pdo(), $supplierId, (int) $invoice['vendor_id'],
                $invoice['vendor_invoice_number'], $invoice['issue_date'], $invoiceId) !== []);
        $reasons = [];
        if (!$settings['short_approval']) $reasons[] = 'short_disabled';
        if (!self::ordinary($invoice)) $reasons[] = 'special_document';
        if ($duplicate) $reasons[] = 'duplicate_invoice';
        if ($invoice['currency'] !== 'CZK' && (float) $invoice['exchange_rate'] <= 0) $reasons[] = 'missing_exchange_rate';
        if ($items === [] || self::units($invoice['total_without_vat'], 2) <= 0) $reasons[] = 'uncovered';

        $byItem = $byLine = [];
        foreach ($allocations as $part) {
            $itemId = (int) $part['purchase_invoice_item_id'];
            $lineId = (int) $part['line_id'];
            $byItem[$itemId][] = $part;
            $byLine[$lineId] ??= self::ZERO;
            $byLine[$lineId]['qty'] += self::units($part['quantity'], 4);
            $byLine[$lineId]['net'] += self::units($part['net_amount'], 2);
            $byLine[$lineId]['gross'] += self::units($part['gross_amount'], 2);
        }
        $parts = $itemIssues = [];
        foreach ($byItem as $itemId => $itemParts) {
            if (!isset($items[$itemId])) {
                $reasons[] = 'line_changed';
                continue;
            }
            foreach ($itemParts as $part) {
                $lineId = (int) $part['line_id'];
                $source = $sources[$lineId] ?? null;
                $delivery = $stock[(int) ($source['purchase_order_line_id'] ?? 0)] ?? null;
                $earlier = $previous[$lineId] ?? self::ZERO;
                $issues = self::partIssues($invoice, $items[$itemId], $source, $part, $delivery, $earlier, $byLine[$lineId], $settings);
                if ($source !== null && !isset($requesters[(int) $source['requester_id']])) $issues[] = 'requester_unavailable';
                $parts[$itemId][] = self::publicPart($part, $source, $delivery, $earlier, $byLine[$lineId], $issues);
                array_push($reasons, ...$issues);
            }
        }
        foreach ($items as $itemId => $item) {
            $itemParts = $byItem[$itemId] ?? [];
            $issues = self::coverage($item, $itemParts, $sources);
            if (isset($dimensions['invalid'][$itemId]) || isset($dimensionErrors[$itemId])) $issues[] = 'dimension_changed';
            if ($item['advance_purchase_invoice_id'] !== null || self::units($item['total_without_vat'], 2) <= 0) $issues[] = 'special_document';
            if ($item['purchase_order_line_id'] !== null && $itemParts === []) $issues[] = 'legacy_link';
            $itemIssues[$itemId] = $issues;
            array_push($reasons, ...$issues);
        }
        if (array_sum(array_map(static fn (array $item): int => self::units($item['total_without_vat'], 2), $items)) !== self::units($invoice['total_without_vat'], 2)
            || array_sum(array_map(static fn (array $item): int => self::units($item['total_with_vat'], 2), $items)) !== self::units($invoice['total_with_vat'], 2)) {
            $reasons[] = 'invoice_totals';
        }
        return compact('invoice', 'items', 'allocations', 'sources', 'parts', 'requesters', 'duplicate')
            + ['item_issues' => $itemIssues, 'reasons' => array_values(array_unique($reasons))];
    }

    private static function partIssues(array $invoice, array $item, ?array $source, array $part, ?array $stock, array $earlier, array $current, array $settings): array
    {
        if ($source === null) return ['source_missing'];
        $issues = self::sourceIssues($invoice, $source, $settings);
        if ($source['approval_run_id'] === null) $issues[] = 'approval_evidence_missing';
        if ((int) $part['document_revision'] !== (int) $source['revision'] || (int) $part['document_id'] !== (int) $source['document_id']) $issues[] = 'source_changed';
        if (!hash_equals($part['item_fingerprint'], self::itemFingerprint($item))) $issues[] = 'line_changed';
        if ($source['stock_item_id'] !== null && ((int) $item['stock_item_id'] !== (int) $source['stock_item_id'] || $source['mode'] !== 'quantity')) $issues[] = 'stock_changed';
        if ($source['stock_item_id'] === null && $item['stock_item_id'] !== null) $issues[] = 'stock_changed';
        $quantity = self::units($part['quantity'], 4);
        if ($source['mode'] === 'quantity' && ($quantity <= 0 || !self::sameUnit($item['unit'], $source['unit']))) $issues[] = 'different_unit';
        if ($earlier['net'] + $current['net'] > self::units($source['net_amount'], 2) || $earlier['gross'] + $current['gross'] > self::units($source['gross_amount'], 2)) $issues[] = 'over_amount';
        if ((float) $item['vat_rate_snapshot'] !== (float) $source['vat_rate']) $issues[] = 'different_vat';
        if ($source['mode'] === 'quantity') {
            $ordered = self::units($source['quantity'], 4);
            if ($source['purchase_order_line_id'] !== null) {
                if ($stock === null || !self::stockMatches($source, $stock)) {
                    $issues[] = 'stock_changed';
                } else {
                    $ordered = min($ordered, self::units($stock['qty_confirmed'] ?? $stock['qty_ordered'], 4) - self::units($stock['qty_cancelled'], 4));
                }
            }
            if ($earlier['qty'] + $current['qty'] > $ordered) $issues[] = 'over_quantity';
            if ($quantity > 0) {
                $allowedPrice = bcmul((string) $source['unit_price'], bcadd('1', bcdiv((string) $settings['price_tolerance'], '100', 8), 8), 8);
                $maxNet = bcround(bcmul((string) $part['quantity'], $allowedPrice, 8), 2);
                if (bccomp($part['net_amount'], $maxNet, 2) > 0) $issues[] = 'over_price';
            }
        }
        if ($source['stock_item_id'] === null) {
            if ($part['confirmed_at'] === null) $issues[] = 'service_not_received';
        } else {
            $received = (int) ($stock['received'] ?? 0);
            $permitted = (int) floor($received * (1 + (float) $settings['qty_tolerance'] / 100));
            if ($received <= 0 || $earlier['qty'] + $current['qty'] > $permitted) $issues[] = 'delivery_missing';
        }
        return $issues;
    }

    private static function stockMatches(array $source, array $stock): bool
    {
        return (int) $stock['order_id'] === (int) $source['purchase_order_id']
            && (int) $stock['vendor_id'] === (int) $source['vendor_id'] && (int) $stock['currency_id'] === (int) $source['currency_id']
            && !in_array($stock['state'], ['draft', 'cancelled'], true) && self::sameUnit($stock['unit'], $source['unit'])
            && (int) $stock['stock_item_id'] === (int) $source['stock_item_id'] && (float) $stock['unit_price'] === (float) $source['unit_price'];
    }

    private static function sourceIssues(array $invoice, array $source, array $settings): array
    {
        $issues = [];
        if ($source['closed_at'] !== null || $source['status'] !== 'approved' || $source['approved_at'] === null
            || ($source['kind'] === 'contract' && (!$settings['contracts_enabled'] || $source['contract_type'] === 'framework'))) $issues[] = 'source_unavailable';
        if ((int) $source['vendor_id'] !== (int) $invoice['vendor_id']) $issues[] = 'supplier_changed';
        if ((int) $source['currency_id'] !== (int) $invoice['currency_id']) $issues[] = 'currency_changed';
        if ($source['document_date'] > $invoice['issue_date'] || ($source['valid_until'] !== null && $source['valid_until'] < $invoice['issue_date'])) $issues[] = 'source_expired';
        if ($source['currency'] !== 'CZK' && (float) $source['exchange_rate'] <= 0) $issues[] = 'missing_exchange_rate';
        return $issues;
    }

    private static function coverage(array $item, array $parts, array $sources): array
    {
        if ($parts === [] || array_sum(array_map(static fn (array $part): int => self::units($part['net_amount'], 2), $parts)) !== self::units($item['total_without_vat'], 2)
            || array_sum(array_map(static fn (array $part): int => self::units($part['gross_amount'], 2), $parts)) !== self::units($item['total_with_vat'], 2)) return ['uncovered'];
        $quantityRequired = false;
        $quantity = 0;
        foreach ($parts as $part) {
            $quantityRequired = $quantityRequired || ($sources[$part['line_id']]['mode'] ?? null) === 'quantity';
            $quantity += self::units($part['quantity'], 4);
        }
        return $quantityRequired && $quantity !== self::units($item['quantity'], 4) ? ['uncovered_quantity'] : [];
    }

    private static function parse(array $input): array
    {
        if (!array_is_list($input) || count($input) > 1000) throw new ProcurementException('invalid_allocations', 'Zadejte nejvýše 1000 přiřazení.');
        $out = [];
        foreach ($input as $part) {
            $item = $part['invoice_item_id'] ?? null;
            $line = $part['line_id'] ?? null;
            if (!is_int($item) || $item < 1 || !is_int($line) || $line < 1 || isset($out[$item][$line]) || !is_bool($part['received'] ?? false)) {
                throw new ProcurementException('invalid_allocation', 'Každou část položky přiřaďte ke zdroji nejvýše jednou.');
            }
            $out[$item][$line] = [
                'purchase_invoice_item_id' => $item, 'line_id' => $line,
                'net_amount' => self::inputDecimal($part['net_amount'] ?? null, 2),
                'quantity' => isset($part['quantity']) ? self::inputDecimal($part['quantity'], 4) : null,
                'received' => $part['received'] ?? false,
            ];
        }
        ksort($out, SORT_NUMERIC);
        $flat = [];
        foreach ($out as $parts) {
            ksort($parts, SORT_NUMERIC);
            array_push($flat, ...array_values($parts));
        }
        return $flat;
    }

    private function buildAllocations(array $parts, array $items, array $sources, array $current, array $invoice, array $settings, int $actor): array
    {
        $old = $running = $out = [];
        foreach ($current as $part) $old[$part['purchase_invoice_item_id']][$part['line_id']] = $part;
        foreach ($parts as $part) {
            $itemId = $part['purchase_invoice_item_id'];
            $lineId = $part['line_id'];
            $item = $items[$itemId] ?? null;
            $source = $sources[$lineId] ?? null;
            if ($item === null || $source === null || array_intersect(['source_unavailable', 'supplier_changed'], self::sourceIssues($invoice, $source, $settings)) !== []) {
                throw new ProcurementException('invalid_allocation_source', 'Položka nebo schválený podklad tohoto dodavatele není dostupný.');
            }
            if ($part['received'] && $source['stock_item_id'] !== null || $source['mode'] === 'quantity' && $part['quantity'] === null) {
                throw new ProcurementException('invalid_allocation_receipt', 'U množstevního podkladu zadejte množství. Ručně lze potvrdit převzetí služby.');
            }
            $net = self::units($item['total_without_vat'], 2);
            $gross = self::units($item['total_with_vat'], 2);
            $before = $running[$itemId] ?? self::ZERO;
            $requested = $before['net'] + self::units($part['net_amount'], 2);
            $qty = $before['qty'] + self::units($part['quantity'], 4);
            if ($requested > $net || $qty > self::units($item['quantity'], 4) || $gross <= 0 || $item['advance_purchase_invoice_id'] !== null) {
                throw new ProcurementException('invalid_allocation_total', 'Částky ani množství alokací nemohou překročit řádek faktury.');
            }
            $grossToDate = (int) bcround(bcdiv(bcmul((string) $gross, (string) $requested, 0), (string) $net, 12), 0);
            $fingerprint = self::itemFingerprint($item);
            $existing = $old[$itemId][$lineId] ?? [];
            $same = ($existing['item_fingerprint'] ?? null) === $fingerprint && (int) ($existing['document_revision'] ?? 0) === (int) $source['revision']
                && $existing['net_amount'] === $part['net_amount'] && $existing['quantity'] === $part['quantity'];
            $out[] = $part + [
                'document_id' => (int) $source['document_id'], 'document_revision' => (int) $source['revision'],
                'gross_amount' => self::decimal($grossToDate - $before['gross'], 2), 'item_fingerprint' => $fingerprint,
                'confirmed_by' => $part['received'] ? ($same && $existing['confirmed_by'] !== null ? $existing['confirmed_by'] : $actor) : null,
                'confirmed_at' => $part['received'] ? ($same && $existing['confirmed_at'] !== null ? $existing['confirmed_at'] : date('Y-m-d H:i:s')) : null,
            ];
            $running[$itemId] = ['net' => $requested, 'qty' => $qty, 'gross' => $grossToDate];
        }
        return $out;
    }

    private function syncStockLinks(int $invoiceId, array $items, array $current, array $allocations,
        array $sources, array $stock, array $invoice, array $settings): void
    {
        $parts = [];
        foreach ($allocations as $part) $parts[$part['purchase_invoice_item_id']][] = $part;
        $managed = array_fill_keys(array_column($current, 'purchase_invoice_item_id'), true);
        $targets = [];
        foreach ($items as $itemId => $item) {
            if (!isset($managed[$itemId]) && !isset($parts[$itemId])) continue;
            $itemParts = $parts[$itemId] ?? [];
            $target = null;
            if (count($itemParts) === 1 && self::coverage($item, $itemParts, $sources) === []) {
                $line = $sources[$itemParts[0]['line_id']];
                $stockLine = $stock[(int) $line['purchase_order_line_id']] ?? null;
                if ($stockLine !== null && self::stockMatches($line, $stockLine) && self::sourceIssues($invoice, $line, $settings) === []
                    && (int) $item['stock_item_id'] === (int) $line['stock_item_id'] && self::sameUnit($item['unit'], $line['unit'])) {
                    $target = (int) $line['purchase_order_line_id'];
                }
            }
            if ((int) $target !== (int) $item['purchase_order_line_id']) $targets[$itemId] = $target;
        }
        if ($targets === []) return;
        $cases = implode(' ', array_fill(0, count($targets), 'WHEN ? THEN ?'));
        $marks = implode(',', array_fill(0, count($targets), '?'));
        $params = [];
        foreach ($targets as $id => $target) array_push($params, $id, $target);
        $this->db->pdo()->prepare(
            "UPDATE purchase_invoice_items SET purchase_order_line_id = CASE id $cases END, procurement_service_confirmed = 0
              WHERE purchase_invoice_id = ? AND id IN ($marks)",
        )->execute([...$params, $invoiceId, ...array_keys($targets)]);
    }

    private static function publicSource(array $source): array
    {
        return [
            'id' => (int) $source['id'], 'document_id' => (int) $source['document_id'], 'kind' => $source['kind'],
            'number' => $source['stock_order_number'] ?? $source['number'], 'title' => $source['title'], 'description' => $source['description'],
            'unit' => $source['unit'], 'mode' => $source['mode'], 'currency' => $source['currency'],
            'stock_item_id' => $source['stock_item_id'] === null ? null : (int) $source['stock_item_id'],
        ];
    }

    private static function publicPart(array $part, ?array $source, ?array $stock, array $earlier, array $current, array $issues): array
    {
        return [
            'id' => (int) $part['id'], 'line_id' => (int) $part['line_id'], 'document_id' => (int) $part['document_id'],
            'source' => $source === null ? null : self::publicSource($source), 'issues' => $issues,
            'quantity' => $part['quantity'], 'net_amount' => $part['net_amount'], 'gross_amount' => $part['gross_amount'],
            'confirmed_at' => $part['confirmed_at'], 'consumed_at' => $part['consumed_at'],
            'ordered_quantity' => ($source['mode'] ?? null) === 'quantity' ? $source['quantity'] : null,
            'ordered_net' => $source['net_amount'] ?? null, 'received_quantity' => $stock === null ? null : self::decimal((int) ($stock['received'] ?? 0), 4),
            'previous_quantity' => ($source['mode'] ?? null) === 'quantity' ? self::decimal($earlier['qty'], 4) : null,
            'previous_net' => self::decimal($earlier['net'], 2),
            'remaining_quantity' => ($source['mode'] ?? null) === 'quantity' ? self::decimal(max(0, self::units($source['quantity'], 4) - $earlier['qty'] - $current['qty']), 4) : null,
            'remaining_net' => $source === null ? null : self::decimal(max(0, self::units($source['net_amount'], 2) - $earlier['net'] - $current['net']), 2),
        ];
    }

    private static function suggest(array $item, array $choices, array $references, array $invoice, ?int $suggestedStock): ?array
    {
        $candidates = $exact = [];
        foreach ($choices as $source) {
            $reference = $references[$source['kind']] ?? '';
            if ($references !== [] && ($reference === '' || (strcasecmp((string) $source['number'], $reference) !== 0
                    && strcasecmp((string) $source['stock_order_number'], $reference) !== 0))
                || (int) $source['currency_id'] !== (int) $invoice['currency_id'] || $source['contract_type'] === 'framework') continue;
            $id = (int) $source['id'];
            if ($references !== []) $candidates[] = $id;
            $itemStock = (int) ($item['stock_item_id'] ?? $suggestedStock);
            $sameStock = $itemStock > 0 && (int) $source['stock_item_id'] === $itemStock;
            $sameDescription = mb_strtolower(trim($source['description'])) === mb_strtolower(trim($item['description']));
            if (($sameStock || ($item['stock_item_id'] === null && $source['stock_item_id'] === null && $sameDescription))
                && ($source['mode'] === 'amount' || self::sameUnit($item['unit'], $source['unit']))
                && $source['available'] >= self::units($item['total_without_vat'],2)
                && (float)$item['vat_rate_snapshot']===(float)$source['vat_rate']) $exact[] = $id;
        }
        if ($references === []) return $exact ? ['status'=>'similar','line_ids'=>$exact] : null;
        if (count($exact) === 1) return ['status' => 'exact', 'line_ids' => $exact];
        if ($candidates !== []) return ['status' => 'candidates', 'line_ids' => $exact !== [] ? $exact : $candidates];
        return ['status' => 'missing', 'line_ids' => []];
    }

    private static function ordinary(array $invoice): bool
    {
        return $invoice['document_kind'] === 'invoice' && $invoice['parent_purchase_invoice_id'] === null
            && $invoice['advance_purchase_invoice_id'] === null && self::units($invoice['advance_paid_amount'], 2) === 0;
    }

    private static function editable(array $invoice, array $allocations): bool
    {
        return $invoice['status'] === 'draft' && in_array($invoice['approval_status'], ['none', 'rejected'], true)
            && array_filter(array_column($allocations, 'consumed_at')) === [];
    }

    private static function sameUnit(string $a, string $b): bool
    {
        return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }

    private static function itemFingerprint(array $item): string
    {
        return PurchaseApprovalRequirements::fingerprint(array_diff_key($item, ['purchase_order_line_id' => true, 'position' => true]));
    }

    private static function invoiceEvidence(array $invoice): array
    {
        return array_diff_key($invoice, array_fill_keys(['status', 'approval_status', 'procurement_order_reference', 'procurement_contract_reference'], true));
    }

    private static function version(array $state): string
    {
        return PurchaseApprovalRequirements::fingerprint([$state['invoice'], $state['items'], $state['allocations']]);
    }

    private static function inputDecimal(mixed $value, int $scale): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) throw new ProcurementException('invalid_allocation_amount', 'Použijte kladnou desetinnou částku nebo množství.');
        $value = (string) $value;
        if (preg_match('/^\d{1,12}(?:\.\d{1,' . $scale . '})?$/D', $value) !== 1 || bccomp($value, '0', $scale) <= 0) {
            throw new ProcurementException('invalid_allocation_amount', 'Použijte kladnou částku na haléře a množství nejvýše na čtyři desetinná místa.');
        }
        return bcadd($value, '0', $scale);
    }

    private static function inputReference(mixed $value): ?string
    {
        if ($value === null) return null;
        if (!is_string($value) || mb_strlen($value) > 120) throw new ProcurementException('invalid_procurement_reference', 'Reference nákupu může mít nejvýše 120 znaků.');
        return trim($value) === '' ? null : trim($value);
    }

    public static function units(null|int|float|string $value, int $scale): int
    {
        return (int) bcmul((string) ($value ?? '0'), (string) (10 ** $scale), 0);
    }

    private static function decimal(int $value, int $scale): string
    {
        return bcdiv((string) $value, (string) (10 ** $scale), $scale);
    }
}
