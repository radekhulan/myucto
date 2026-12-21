<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\StockDocumentRepository;
use MyInvoice\Repository\StockLandedCostRepository;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\PurchaseInvoice\PurchaseItemReferences;
use MyInvoice\Service\Vat\VatStatusService;
use PDO;

final class StockAcquisitionCostService
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockUnitConverter $units,
        private readonly StockDocumentRepository $docs,
        private readonly StockLandedCostRepository $landedCosts,
        private readonly VatStatusService $vatStatus,
        private readonly StockReferenceGuard $references,
        private readonly PostingService $posting,
    ) {}

    /**
     * Kontext ocenění příjmu z přijaté faktury. Pořizovací cena položky = základ +
     * neodpočitatelná část daně k datu plnění, stejným pravidlem jako zápis dokladu
     * ({@see PostingService::purchaseItemCostsCzk()}): nárok none/proportional, řádkové
     * alokace i samovyměření identifikované osoby bez odpočtu. Položka bez id nebo faktura
     * mimo SSOT spadne na plátcovství k datu (plátce bez DPH, neplátce s DPH).
     *
     * @param array<string,mixed> $invoice řádek faktury (`id`) nebo řádek s `purchase_invoice_id`
     * @return array{field:string, rate:float, costs:array<int,float>}
     */
    public function context(int $supplierId, array $invoice): array
    {
        $date = (string) (($invoice['tax_date'] ?? null) ?: ($invoice['issue_date'] ?? ''));
        if ($date === '') {
            throw new StockException('invalid_document', 'Chybí rozhodné datum pro ocenění příjmu.');
        }
        $payer = $this->vatStatus->isVatPayerAt($supplierId, $date);
        $rate = isset($invoice['exchange_rate']) ? (float) $invoice['exchange_rate'] : 1.0;
        $invoiceId = (int) ($invoice['purchase_invoice_id'] ?? $invoice['id'] ?? 0);
        $pdo = $this->db->pdo();
        $postedDate = $invoiceId > 0
            ? $this->posting->sourcePostingDate($supplierId, 'purchase_invoice', $invoiceId, $pdo->inTransaction()) : null;
        $stockA = StockAccountingMethod::isA($pdo, $supplierId, $postedDate ?? $date, $pdo->inTransaction());
        $costs = [];
        $acquisition = [];
        if ($invoiceId > 0) {
            try {
                $costs = $stockA
                    ? $this->posting->purchaseCostsAfterDiscounts($supplierId, $invoiceId)
                    : $this->posting->purchaseItemCostsCzk($supplierId, $invoiceId);
                if ($stockA) {
                    $acquisition = $this->posting->purchaseStockAcquisitionItems($supplierId, $invoiceId);
                }
            } catch (PostingException $e) {
                if ($stockA) {
                    throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus);
                }
                $costs = [];
            }
        }
        return ['field' => $payer ? 'total_without_vat' : 'total_with_vat', 'rate' => $rate, 'costs' => $costs, 'stock_a' => $stockA, 'acquisition' => $acquisition];
    }

    public function amount(array $context, array $item): float
    {
        $itemId = (int) ($item['id'] ?? 0);
        if (isset($context['acquisition'][$itemId])) {
            return $context['acquisition'][$itemId]['amount'];
        }
        if ($itemId > 0 && isset($context['costs'][$itemId])) {
            // Základ v přesném kurzu, k němu neodpočitatelná daň ze SSOT (ta je v haléřích).
            $net = (float) $item['total_without_vat'] * $context['rate'];
            return $net + ((float) $context['costs'][$itemId] - round($net, 2));
        }
        return (float) $item[$context['field']] * $context['rate'];
    }

    public function unitCost(array $context, array $item): float
    {
        $qty = (float) $item['quantity'];
        return $qty > 0 ? $this->amount($context, $item) / $qty : 0.0;
    }

    public function purchaseInvoiceStockSnapshot(int $supplierId, int $invoiceId): array
    {
        $pdo = $this->db->pdo();
        $links = PurchaseItemReferences::bookedStockDocumentLinks($pdo, $supplierId, $invoiceId);
        if ($links === []) {
            return [];
        }
        $stmt = $pdo->prepare(
            'SELECT p.tax_date, p.issue_date, p.document_kind, l.quantity, l.unit, l.purchase_order_line_id, l.id
               FROM purchase_invoices p JOIN purchase_invoice_items l ON l.purchase_invoice_id = p.id
              WHERE p.supplier_id = ? AND p.id = ?'
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $items = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $acquisition = $this->posting->purchaseStockAcquisitionItems($supplierId, $invoiceId, preferPosted: false);
        $expenses = [];
        $expenseAccounts = [];
        if (in_array('landed', array_column($links, 'kind'), true)) {
            $expenses = $this->posting->purchaseCostsAfterDiscounts($supplierId, $invoiceId);
            $expenseAccounts = $this->posting->purchaseItemExpenseAccounts($supplierId, $invoiceId, currentRead: $pdo->inTransaction());
        }
        $snapshot = [];
        foreach ($links as $link) {
            $id = (int) $link['source_item_id'];
            $item = $items[$id] ?? [];
            unset($item['id']);
            $snapshot[$link['kind'] . '|' . $link['id']] = $item + (
                $link['kind'] === 'landed'
                    ? ['amount' => $expenses[$id] ?? null, 'account_code' => $expenseAccounts[$id] ?? null]
                    : ($acquisition[$id] ?? [])
            );
        }
        return $snapshot;
    }

    /** @return array<int,string> */
    public function linkedReceiptAmounts(int $supplierId, array $header, array $lines): array
    {
        $invoiceId = (int) ($header['purchase_invoice_id'] ?? 0);
        if ($invoiceId <= 0 && ($header['origin'] ?? '') !== 'purchase_invoice') {
            return [];
        }

        $pdo = $this->db->pdo();
        $invoice = $pdo->prepare(
            'SELECT id, document_kind, status, tax_date, issue_date FROM purchase_invoices
              WHERE supplier_id = ? AND id = ? FOR UPDATE'
        );
        $invoice->execute([$supplierId, $invoiceId]);
        $source = $invoice->fetch(PDO::FETCH_ASSOC);
        if ($source === false || !in_array($source['document_kind'], ['invoice', 'receipt'], true)
            || in_array($source['status'], ['draft', 'cancelled'], true)) {
            throw new StockException('invalid_document', 'Příjemka musí odkazovat na platnou přijatou fakturu nebo účtenku.', 409);
        }
        $entryDate = $this->posting->sourcePostingDate($supplierId, 'purchase_invoice', $invoiceId, true)
            ?? PostingService::documentPostingDate($source);
        if (!StockAccountingMethod::isA($pdo, $supplierId, $entryDate, true)) {
            throw new StockException('stock_acquisition_conflict', 'Přijatá faktura a příjemka musí patřit do období způsobu A.', 409);
        }
        try {
            $costs = $this->posting->purchaseStockAcquisitionItems($supplierId, $invoiceId, $entryDate);
        } catch (PostingException $e) {
            throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }

        $items = $pdo->prepare(
            'SELECT l.id, l.quantity, l.unit, l.purchase_order_line_id
               FROM purchase_invoices p JOIN purchase_invoice_items l ON l.purchase_invoice_id = p.id
              WHERE p.supplier_id = ? AND p.id = ?'
        );
        $items->execute([$supplierId, $invoiceId]);
        $byId = array_column($items->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $ratios = $this->units->ratios($supplierId, array_map(static fn (array $line): array => [
            'stock_item_id' => (int) $line['stock_item_id'],
            'unit' => $byId[(int) ($line['purchase_invoice_item_id'] ?? 0)]['unit'] ?? '',
        ], $lines));

        $used = StockPurchaseMatchingService::usedInvoiceItems($pdo, $supplierId, $invoiceId, true);
        $pending = $pdo->prepare('SELECT m.purchase_invoice_item_id FROM stock_purchase_matches m
            JOIN purchase_invoice_items i ON i.id = m.purchase_invoice_item_id
            WHERE m.supplier_id = ? AND i.purchase_invoice_id = ? AND m.reversed_at IS NOT NULL
              AND COALESCE(m.reversed_on, DATE(m.reversed_at)) > ? FOR UPDATE');
        $pending->execute([$supplierId, $invoiceId, $header['doc_date']]);
        $blocked = array_flip($pending->fetchAll(PDO::FETCH_COLUMN));

        $amounts = [];
        foreach ($lines as $i => $line) {
            $id = (int) ($line['purchase_invoice_item_id'] ?? 0);
            $item = $byId[$id] ?? null;
            $cost = $costs[$id] ?? null;
            if ($item === null || $cost === null || (int) $line['stock_item_id'] !== $cost['stock_item_id']
                || (int) ($line['purchase_order_line_id'] ?? 0) !== (int) ($item['purchase_order_line_id'] ?? 0)) {
                throw new StockException('stock_acquisition_conflict', 'Ke každému řádku příjemky přiřaďte stejnou skladovou kartu jako na položce faktury.', 409);
            }
            if (isset($blocked[$id])) {
                throw new StockException('stock_acquisition_conflict', 'Datum příjemky předchází účinnosti storna předchozího párování položky.', 409);
            }
            if (!isset($cost['base_quantity']) && !StockUnitConverter::recognized($item['unit'], $ratios[$i])) {
                throw new StockException('stock_acquisition_conflict', 'Před příjmem opravte jednotku nebo nastavte převod balení na skladové kartě.', 409);
            }
            $totalQty = StockValuation::qtyToT($cost['base_quantity'] ?? StockUnitConverter::applyRatio(
                (string) $item['quantity'], $ratios[$i]['numerator'], $ratios[$i]['denominator'],
            ));
            $quantity = StockValuation::qtyToT($line['qty']);
            $previousQty = ($used[$id]['qty'] ?? 0);
            $totalReceived = $previousQty + $quantity;
            if ($quantity <= 0 || $totalReceived > $totalQty) {
                throw new StockException('over_receipt', 'Množství přesahuje zbývající k příjmu z faktury.', 409);
            }
            $totalValue = StockValuation::valueToC($cost['amount']);
            $target = (int) round($totalValue * ($totalReceived / $totalQty));
            $lineValue = $target - ($used[$id]['value'] ?? 0);
            if ($lineValue < 0) {
                throw new StockException('stock_acquisition_conflict', 'Pořizovací cena se neshoduje s dosavadními příjmy. Zkontrolujte opravy přijaté faktury.', 409);
            }
            $used[$id] = ['qty' => $totalReceived, 'value' => $target];
            $amounts[(int) $line['id']] = StockValuation::cToDecimal($lineValue);
        }
        return $amounts;
    }

    /** @return list<array{key:string,debit_account_code:string,credit_account_code:string,amount:string}> */
    public function landedCostReclassifications(int $supplierId, int $documentId, ?string $correctionDate = null): array
    {
        $costs = $this->landedCosts->listForDocument($supplierId, $documentId);
        if ($costs === []) {
            return [];
        }
        $document = $this->docs->findWithLines($supplierId, $documentId);
        if ($document === null || !StockAccountingMethod::isA($this->db->pdo(), $supplierId, $document['doc_date'], $this->db->pdo()->inTransaction())) {
            return [];
        }

        $invoiceIds = array_values(array_unique(array_filter(array_column($costs, 'purchase_invoice_id'))));
        $itemIds = array_values(array_unique(array_filter(array_column($costs, 'purchase_invoice_item_id'))));
        if ($invoiceIds === [] || $itemIds === []) {
            throw new StockException('stock_landed_cost_source', 'Vedlejší náklad způsobu A musí odkazovat na zaúčtovanou položku přijaté faktury.', 409);
        }
        $pdo = $this->db->pdo();
        $sources = $pdo->prepare(
            "SELECT p.id, l.id AS item_id, l.stock_item_id, l.is_fixed_asset,
                    l.advance_purchase_invoice_id, p.is_fixed_asset AS header_asset
               FROM JSON_TABLE(?, '$[*]' COLUMNS(id BIGINT UNSIGNED PATH '$')) ids
               JOIN purchase_invoice_items l ON l.id = ids.id
               JOIN purchase_invoices p ON p.supplier_id = ? AND p.id = l.purchase_invoice_id
              WHERE p.document_kind IN ('invoice', 'receipt') AND p.status NOT IN ('cancelled', 'draft') AND l.stock_direct_consumption=0
              ORDER BY p.id, l.id FOR UPDATE"
        );
        $itemPayload = json_encode($itemIds, JSON_THROW_ON_ERROR);
        $sources->execute([$itemPayload, $supplierId]);
        $sourceRows = array_column($sources->fetchAll(PDO::FETCH_ASSOC), null, 'item_id');
        $groups = new DocumentPostingGroup($this->db);
        $active = $groups->activeMany($supplierId, 'purchase_invoice', $invoiceIds, $pdo->inTransaction());
        $entries = [];
        foreach ($active as $invoiceId => $group) {
            foreach ($group as $entry) {
                $entries[(int) $entry['id']] = $invoiceId;
            }
        }
        $periodEnd = $pdo->prepare('SELECT ends_on FROM accounting_periods WHERE supplier_id = ? AND starts_on <= ? AND ends_on >= ? ORDER BY starts_on DESC LIMIT 1');
        $periodEnd->execute([$supplierId, $document['doc_date'], $document['doc_date']]);
        $receiptPeriodEnd = $periodEnd->fetchColumn();
        foreach ($active as $group) {
            if ($correctionDate !== null && $group[0]['entry_date'] > $correctionDate) {
                throw new StockException('stock_dated_cost_period',
                    'Datum dodatečného zaúčtování nesmí předcházet zaúčtování přijaté faktury s vedlejším nákladem.', 409);
            }
            if ($correctionDate === null && $receiptPeriodEnd !== false && (string) ($group[0]['entry_date'] ?? '') > (string) $receiptPeriodEnd) {
                throw new StockException('stock_landed_cost_later_period', 'Náklad je zaúčtovaný až v dalším účetním období. K příjemce z dřívějšího období ho nelze zpětně přiřadit. Na konci období ho doložte dohadem, nebo ho ponechte v nákladech.', 409);
            }
        }
        $booked = [];
        foreach ($groups->lines($supplierId, array_keys($entries), $pdo->inTransaction()) as $line) {
            $invoiceId = $entries[(int) $line['entry_id']];
            $code = $line['account_code'];
            $booked[$invoiceId][$code] = ($booked[$invoiceId][$code] ?? 0)
                + ($line['side'] === 'debit' ? 1 : -1) * StockValuation::valueToC($line['amount']);
        }

        $prior = $pdo->prepare(
            "SELECT c.purchase_invoice_item_id, SUM(c.amount) AS amount
               FROM JSON_TABLE(?, '$[*]' COLUMNS(id BIGINT UNSIGNED PATH '$')) ids
               JOIN stock_landed_costs c ON c.supplier_id = ? AND c.purchase_invoice_item_id = ids.id
               JOIN stock_documents d ON d.supplier_id = c.supplier_id AND d.id = c.document_id
              WHERE d.id <> ? AND d.status = 'posted' AND c.replaced_on IS NULL
              GROUP BY c.purchase_invoice_item_id FOR UPDATE"
        );
        $prior->execute([$itemPayload, $supplierId, $documentId]);
        $used = array_map(StockValuation::valueToC(...), array_column($prior->fetchAll(PDO::FETCH_ASSOC), 'amount', 'purchase_invoice_item_id'));

        $lines = $document['lines'];
        $basis = array_map(LandedCostAllocator::receiptBasis(...), $lines);
        $cardIds = array_values(array_unique(array_column($lines, 'stock_item_id')));
        $cards = $pdo->prepare(
            "SELECT i.id, i.item_type FROM stock_items i
               JOIN JSON_TABLE(?, '$[*]' COLUMNS(id BIGINT UNSIGNED PATH '$')) ids ON ids.id = i.id
              WHERE i.supplier_id = ?"
        );
        $cards->execute([json_encode($cardIds, JSON_THROW_ON_ERROR), $supplierId]);
        $types = $cards->fetchAll(PDO::FETCH_KEY_PAIR);
        $debits = [];
        try {
            foreach (array_unique($types) as $type) {
                $debits[$type] = $this->posting->stockAcquisitionAccountCode($supplierId, $type, $document['doc_date'], $pdo->inTransaction());
            }
        } catch (PostingException $e) {
            throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }

        $resolved = [];
        $costAmounts = [];
        $sourceAccounts = [];
        foreach ($costs as $cost) {
            $invoiceId = (int) $cost['purchase_invoice_id'];
            $itemId = (int) $cost['purchase_invoice_item_id'];
            $source = $sourceRows[$itemId] ?? null;
            if ($source === null || (int) $source['id'] !== $invoiceId || $source['stock_item_id'] !== null
                || $source['is_fixed_asset'] || $source['header_asset'] || $source['advance_purchase_invoice_id'] !== null
                || !isset($active[$invoiceId])) {
                throw new StockException('stock_landed_cost_source', 'Vyberte položku zaúčtované přijaté faktury, která ještě není součástí pořízení zásob.', 409);
            }
            try {
                $sourceAccounts[$invoiceId] ??= $this->posting->purchaseItemExpenseAccounts($supplierId, $invoiceId, $active[$invoiceId][0]['entry_date'], $pdo->inTransaction());
                $costAmounts[$invoiceId] ??= $this->posting->purchaseCostsAfterDiscounts($supplierId, $invoiceId);
            } catch (PostingException $e) {
                throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus);
            }
            $credit = $sourceAccounts[$invoiceId][$itemId] ?? '';
            $available = min(StockValuation::valueToC($costAmounts[$invoiceId][$itemId] ?? 0), $booked[$invoiceId][$credit] ?? 0);
            $amount = StockValuation::valueToC($cost['amount']);
            $used[$itemId] = ($used[$itemId] ?? 0) + $amount;
            if (!str_starts_with($credit, '5') || $used[$itemId] > $available) {
                throw new StockException('stock_landed_cost_source', 'Vedlejší náklad přesahuje volnou část nákladové položky přijaté faktury.', 409);
            }
            $parts = LandedCostAllocator::allocate($basis, [['amount' => $amount, 'allocation' => $cost['allocation']]]);
            if ($correctionDate !== null) {
                foreach ($parts as $i => $part) {
                    if ($part === 0) {
                        continue;
                    }
                    $line = $lines[$i];
                    $type = $types[(int) $line['stock_item_id']];
                    $line['item_type'] = $type;
                    $debit = $debits[$type];
                    $key = $itemId . ':' . $line['id'] . ':' . $debit . ':' . $credit;
                    $resolved[$key] ??= ['key' => $key, 'line_id' => (int) $line['id'], 'line' => $line, 'acquisition_account' => $debit,
                        'source_account' => $credit, 'amount' => 0];
                    $resolved[$key]['amount'] += $part;
                }
                continue;
            }
            $byAccount = [];
            foreach ($parts as $i => $part) {
                $debit = $debits[$types[(int) $lines[$i]['stock_item_id']]];
                $byAccount[$debit] = ($byAccount[$debit] ?? 0) + $part;
            }
            foreach ($byAccount as $debit => $part) {
                if ($part !== 0) {
                    $key = 'landed_' . $itemId . '_' . $debit . '_' . $credit;
                    $resolved[$key] ??= [
                        'key' => $key,
                        'debit_account_code' => (string) $debit,
                        'credit_account_code' => $credit,
                        'amount' => '0.00',
                    ];
                    $resolved[$key]['amount'] = StockValuation::cToDecimal(StockValuation::valueToC($resolved[$key]['amount']) + $part);
                }
            }
        }
        return array_values($resolved);
    }

    private function assertLandedCostSources(int $supplierId, array $costs): void
    {
        $pairs = [];
        foreach ($costs as $cost) {
            $invoice = is_array($cost) ? filter_var($cost['purchase_invoice_id'] ?? '', FILTER_VALIDATE_INT) : false;
            $item = is_array($cost) ? filter_var($cost['purchase_invoice_item_id'] ?? '', FILTER_VALIDATE_INT) : false;
            if ($invoice === false || $invoice <= 0 || $item === false || $item <= 0) {
                throw new StockException('stock_landed_cost_source',
                    'U vedlejšího nákladu způsobu A vyberte přijatou fakturu i její položku.', 422);
            }
            $pairs[] = [$invoice, $item];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM JSON_TABLE(?, '$[*]' COLUMNS(
                    invoice_id BIGINT UNSIGNED PATH '$[0]', item_id BIGINT UNSIGNED PATH '$[1]'
                )) source
                JOIN purchase_invoices p ON p.supplier_id = ? AND p.id = source.invoice_id
                JOIN purchase_invoice_items i ON i.purchase_invoice_id = p.id AND i.id = source.item_id AND i.stock_direct_consumption=0"
        );
        $stmt->execute([json_encode($pairs, JSON_THROW_ON_ERROR), $supplierId]);
        if ((int) $stmt->fetchColumn() !== count($pairs)) {
            throw new StockException('stock_landed_cost_source', 'Položka vedlejšího nákladu nepatří k vybrané přijaté faktuře.', 422);
        }
    }

    /**
     * Nahradí uložené vedlejší náklady konceptu příjemky poslaným seznamem (úprava konceptu).
     * Do řádků je rozpustí volající ({@see StockDocumentService::updateDraft()}) spolu s ostatními.
     */
    public function replaceLandedCosts(int $supplierId, int $documentId, array $rawCosts, ?string $correctionDate = null): void
    {
        if ($correctionDate === null) {
            $this->landedCosts->deleteForDocument($supplierId, $documentId);
        } else {
            $this->landedCosts->replaceAt($supplierId, $documentId, $correctionDate);
        }
        $this->applyLandedCosts($supplierId, $documentId, '', $rawCosts, allocate: false, correctionDate: $correctionDate);
    }

    public function applyLandedCosts(int $supplierId, int $documentId, string $docDate, array $rawCosts, bool $allocate = true, ?string $correctionDate = null): void
    {
        if ($rawCosts === []) {
            return;
        }

        $pdo = $this->db->pdo();
        $date = $docDate !== '' ? $docDate : ($this->docs->find($supplierId, $documentId)['doc_date'] ?? '');
        $accountingA = $date !== '' && StockAccountingMethod::isA($pdo, $supplierId, $date, $pdo->inTransaction());
        if ($accountingA) {
            $this->assertLandedCostSources($supplierId, $rawCosts);
        }
        $bad = $this->references->violations($supplierId, [
            'purchase_invoice_id'      => array_map(
                static fn (mixed $rc): mixed => is_array($rc) ? ($rc['purchase_invoice_id'] ?? null) : null,
                $rawCosts,
            ),
            'purchase_invoice_item_id' => array_map(
                static fn (mixed $rc): mixed => is_array($rc) ? ($rc['purchase_invoice_item_id'] ?? null) : null,
                $rawCosts,
            ),
        ]);
        if ($bad !== []) {
            throw new StockException(
                'invalid_reference',
                'Vedlejší náklad odkazuje na záznam mimo vaši firmu.',
                422,
                $bad,
            );
        }

        $costs = [];
        foreach ($rawCosts as $rc) {
            if (!is_array($rc)) {
                continue;
            }
            $amount = (float) ($rc['amount'] ?? 0);
            if ($amount <= 0) {
                continue;
            }
            $customsDocument = $accountingA ? ($rc['customs_document_number'] ?? '') : '';
            if (!is_string($customsDocument) || mb_strlen($customsDocument) > 96) {
                throw new StockException('invalid_document', 'Číslo celního dokladu musí být text o nejvýše 96 znacích.', 422);
            }
            $customsDocument = trim($customsDocument);
            $requested = $rc['allocation'] ?? 'by_value';
            if ($requested === 'by_weight' && !$accountingA) {
                throw new StockException('stock_landed_cost_weight_method', 'Rozpuštění podle hmotnosti je dostupné ve způsobu A.', 422);
            }
            $allocation = in_array($requested, ['by_qty', 'by_weight'], true) ? $requested : 'by_value';
            $amountStr  = number_format($amount, 2, '.', '');
            $this->landedCosts->insert($supplierId, [
                'document_id'              => $documentId,
                'purchase_invoice_id'      => isset($rc['purchase_invoice_id']) && (int) $rc['purchase_invoice_id'] > 0 ? (int) $rc['purchase_invoice_id'] : null,
                'purchase_invoice_item_id' => isset($rc['purchase_invoice_item_id']) && (int) $rc['purchase_invoice_item_id'] > 0 ? (int) $rc['purchase_invoice_item_id'] : null,
                'description'              => trim((string) ($rc['description'] ?? '')) !== '' ? trim((string) $rc['description']) : 'Vedlejší náklad',
                'amount'                   => $amountStr,
                'allocation'               => $allocation,
                'customs_document_number'  => $customsDocument === '' ? null : $customsDocument,
                'applied_on'               => $correctionDate,
            ]);
            $costs[] = ['amount' => StockValuation::valueToC($amountStr), 'allocation' => $allocation];
        }
        if ($costs === [] || !$allocate) {
            return;
        }

        $lines = $this->docs->lines($supplierId, $documentId);
        if ($lines === []) {
            return;
        }
        $allocLines = array_map(static fn (array $line): array =>
            LandedCostAllocator::receiptBasis($line, StockValuation::valueToC($line['value_total'])), $lines);
        $extraPerLine = LandedCostAllocator::allocate($allocLines, $costs);

        foreach ($lines as $i => $l) {
            $extraC    = $extraPerLine[$i] ?? 0;
            $newValueC = StockValuation::valueToC((string) $l['value_total']) + $extraC;
            $this->docs->updateLineValuation(
                $supplierId,
                (int) $l['id'],
                (string) $l['unit_cost'],
                StockValuation::cToDecimal($newValueC),
                StockValuation::cToDecimal($extraC),
                $docDate,
            );
        }
    }

}
