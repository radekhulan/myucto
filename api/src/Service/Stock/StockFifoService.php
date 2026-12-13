<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
use PDO;

final class StockFifoService
{
    private const BATCH = 128;

    public function __construct(
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
    ) {}

    public function configure(int $supplierId, string $effectiveFrom, ?int $actorId = null, string $openingBasis = 'book'): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveFrom);
        if ($date === false || $date->format('Y-m-d') !== $effectiveFrom) {
            throw new StockException('fifo_invalid_date', 'Zadejte platné datum zahájení FIFO.', 422);
        }
        if (!in_array($openingBasis, ['book', 'history'], true)) {
            throw new StockException('fifo_invalid_opening_basis', 'Zvolte možnost ocenění počátečních zásob.', 422);
        }

        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare('SELECT stock_enabled, stock_fifo_from, stock_fifo_opening_basis, stock_fifo_accounting_from FROM supplier WHERE id = ? FOR UPDATE');
            $stmt->execute([$supplierId]);
            $company = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$company || !(bool) $company['stock_enabled']) {
                throw new StockException('stock_disabled', 'Nejdřív zapněte skladovou evidenci firmy.', 409);
            }
            if ($company['stock_fifo_from'] !== null
                && ($company['stock_fifo_from'] !== $effectiveFrom || $company['stock_fifo_opening_basis'] !== $openingBasis)) {
                throw new StockException('fifo_already_configured', 'Datum zahájení FIFO a ocenění počátečních zásob už byly nastaveny.', 409);
            }
            if ($company['stock_fifo_from'] === null && $company['stock_fifo_accounting_from'] !== null) {
                throw new StockException('fifo_accounting_configured', 'Firma oceňuje sklad účetním FIFO, marže prodejů se počítá z něj.', 409);
            }
            if ($company['stock_fifo_from'] === null) {
                if ($effectiveFrom < date('Y-m-d')) {
                    throw new StockException('fifo_invalid_date', 'FIFO lze zapnout ode dneška nebo od budoucího data.', 422);
                }
                $stmt = $pdo->prepare("SELECT 1 FROM stock_documents
                    WHERE supplier_id = ? AND status IN ('posted', 'reversed') AND doc_date >= ?
                      AND (doc_type <> 'transfer' OR warehouse_id <> warehouse_to_id) LIMIT 1");
                $stmt->execute([$supplierId, $effectiveFrom]);
                if ($stmt->fetchColumn() !== false) {
                    throw new StockException('fifo_existing_movements', 'V tomto datu nebo později už existují skladové pohyby. Zvolte pozdější datum.', 409);
                }
                $stmt = $pdo->prepare("SELECT 1 FROM catalog_jobs
                    WHERE supplier_id = ? AND kind IN (?, ?) AND status IN ('queued', 'running') LIMIT 1");
                $stmt->execute([$supplierId, StockHistoryImportService::APPLY_KIND, StockHistoryImportService::ROLLBACK_KIND]);
                if ($stmt->fetchColumn() !== false) {
                    throw new StockException('fifo_history_import_active', 'Počkejte na dokončení převzetí nebo vrácení skladové historie.', 409);
                }
                $pdo->prepare('UPDATE supplier SET stock_fifo_from = ?, stock_fifo_opening_basis = ? WHERE id = ?')
                    ->execute([$effectiveFrom, $openingBasis, $supplierId]);
                if ($actorId !== null) {
                    $this->logger->log('stock.fifo_activation_configured', $actorId, 'supplier', $supplierId, [
                        'effective_from' => $effectiveFrom,
                        'opening_basis' => $openingBasis,
                    ], supplierId: $supplierId);
                }
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $error) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    public function lockStartDate(int $supplierId): ?string
    {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new StockException('no_transaction', 'Ocenění FIFO vyžaduje otevřenou transakci.', 500);
        }
        $stmt = $pdo->prepare('SELECT stock_fifo_from FROM supplier WHERE id = ? LOCK IN SHARE MODE');
        $stmt->execute([$supplierId]);
        $date = $stmt->fetchColumn();
        return is_string($date) ? $date : null;
    }

    public function guardHistoryImport(int $supplierId): void
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new StockException('no_transaction', 'Převzetí skladové historie vyžaduje otevřenou transakci.', 500);
        }
        $stmt = $this->db->pdo()->prepare('SELECT COALESCE(stock_fifo_from, stock_fifo_accounting_from) FROM supplier WHERE id = ? LOCK IN SHARE MODE');
        $stmt->execute([$supplierId]);
        if (is_string($stmt->fetchColumn())) {
            throw new StockException('fifo_history_import_configured', 'Převzetí a vrácení skladové historie je potřeba dokončit před naplánováním FIFO.', 409);
        }
    }

    /** @param array<string,array{qtyT:int,valueC:int}> $lockedLevels */
    public function prepare(
        int $supplierId,
        ?string $start,
        string $date,
        array $lockedLevels,
    ): bool {
        if ($start === null || $lockedLevels === []) {
            return false;
        }
        $pdo = $this->db->pdo();
        $pairs = [];
        foreach ($lockedLevels as $key => $level) {
            $pairs[$key] = array_map('intval', explode(':', $key));
        }
        $placeholders = implode(', ', array_fill(0, count($pairs), '(?, ?)'));
        $stmt = $pdo->prepare("SELECT warehouse_id, stock_item_id, last_date FROM stock_fifo_pools
            WHERE supplier_id = ? AND (warehouse_id, stock_item_id) IN ($placeholders) FOR UPDATE");
        $stmt->execute([$supplierId, ...array_merge(...array_values($pairs))]);
        $existing = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[$row['warehouse_id'] . ':' . $row['stock_item_id']] = $row['last_date'];
        }
        // Analytické FIFO nemění účetní ocenění: zpětný pohyb (i před zahájením, když už
        // karta vrstvy má) se zařadí podle pořadí zaúčtování a už spočítané marže
        // pozdějších prodejů zůstanou. Blokovat kvůli tomu faktury a storna nelze.
        if ($date < $start && $existing === []) {
            return false;
        }

        $insert = $pdo->prepare('INSERT INTO stock_fifo_pools (supplier_id, warehouse_id, stock_item_id, last_date) VALUES (?, ?, ?, ?)');
        $update = $pdo->prepare('UPDATE stock_fifo_pools SET last_date = ?
            WHERE supplier_id = ? AND warehouse_id = ? AND stock_item_id = ? AND last_date < ?');
        $useHistory = null;
        foreach ($pairs as $key => [$warehouseId, $itemId]) {
            if (isset($existing[$key])) {
                if ($existing[$key] < $date) {
                    $update->execute([$date, $supplierId, $warehouseId, $itemId, $date]);
                }
                continue;
            }
            $insert->execute([$supplierId, $warehouseId, $itemId, $date]);
            $opening = $lockedLevels[$key];
            if ($opening['qtyT'] > 0) {
                $useHistory ??= $this->usesHistory($supplierId);
                $history = $useHistory ? $this->openingFromHistory($supplierId, $warehouseId, $itemId, $start, $opening['qtyT']) : null;
                if ($history === null) {
                    $this->createLayer($supplierId, $warehouseId, $itemId, $start, null, null, 'opening', $opening['qtyT'], $opening['valueC']);
                } else {
                    foreach ($history as $piece) {
                        $this->createLayer($supplierId, $warehouseId, $itemId, $piece['date'], null, $piece['source'],
                            'receipt', $piece['quantity'], $piece['value']);
                    }
                }
            }
        }
        return true;
    }

    private function usesHistory(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT stock_fifo_opening_basis FROM supplier WHERE id = ? LOCK IN SHARE MODE');
        $stmt->execute([$supplierId]);
        return $stmt->fetchColumn() === 'history';
    }

    /** @return ?list<array{date:string,source:int,quantity:int,value:int}> */
    private function openingFromHistory(int $supplierId, int $warehouseId, int $itemId, string $start, int $expectedQty): ?array
    {
        $stmt = $this->db->pdo()->prepare("SELECT l.id, l.doc_date, l.qty, l.value_total,
            d.doc_type, d.origin, d.status, d.invoice_id, d.history_import_job_id,
            EXISTS(SELECT 1 FROM stock_documents o FORCE INDEX (idx_sd_reversal) WHERE o.supplier_id = d.supplier_id AND o.reversal_document_id = d.id) AS is_reversal,
            EXISTS(SELECT 1 FROM product_assemblies a WHERE a.supplier_id = d.supplier_id AND a.receipt_document_id = d.id) AS is_assembly
            FROM stock_document_lines l FORCE INDEX (idx_sdl_valuation_cursor)
            STRAIGHT_JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.stock_item_id = ? AND l.doc_date < ? AND d.status IN ('posted','reversed')
              AND (d.warehouse_id = ? OR d.warehouse_to_id = ?)
              AND NOT (d.doc_type = 'transfer' AND d.warehouse_id = d.warehouse_to_id)
            ORDER BY l.doc_date, l.ledger_booked_at, l.document_id, l.line_no, l.id LIMIT 5001 LOCK IN SHARE MODE");
        $stmt->execute([$supplierId, $itemId, $start, $warehouseId, $warehouseId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 5000) {
            return null;
        }

        $layers = [];
        $head = 0;
        foreach ($rows as $row) {
            if ($row['status'] !== 'posted' || $row['is_reversal'] || $row['history_import_job_id'] !== null || $row['doc_type'] === 'transfer') {
                return null;
            }
            $qty = StockValuation::qtyToT((string) $row['qty']);
            if ($row['doc_type'] === 'receipt') {
                if ($row['invoice_id'] !== null || $row['is_assembly'] || !in_array($row['origin'], ['manual', 'purchase_invoice', 'purchase_order'], true)) {
                    return null;
                }
                $layers[] = [
                    'date' => $row['doc_date'], 'source' => (int) $row['id'], 'quantity' => $qty,
                    'value' => StockValuation::valueToC((string) $row['value_total']),
                ];
                continue;
            }
            while ($qty > 0) {
                if (!isset($layers[$head])) {
                    return null;
                }
                $pick = min($qty, $layers[$head]['quantity']);
                $layers[$head]['value'] -= self::slice($layers[$head]['value'], $pick, $layers[$head]['quantity']);
                $layers[$head]['quantity'] -= $pick;
                $qty -= $pick;
                if ($layers[$head]['quantity'] === 0) {
                    $head++;
                }
            }
        }
        $remaining = array_slice($layers, $head);
        return array_sum(array_column($remaining, 'quantity')) === $expectedQty ? $remaining : null;
    }

    public function recordLine(
        int $supplierId,
        array $doc,
        array $line,
        int $accountingValueC,
        ?int $returnIssueLineId = null,
        ?int $assemblyIssueId = null,
    ): void {
        $lineId = (int) $line['id'];
        $warehouseId = (int) $doc['warehouse_id'];
        $itemId = (int) $line['stock_item_id'];
        $quantityT = StockValuation::qtyToT((string) $line['qty']);
        $date = (string) $doc['doc_date'];

        if ($doc['doc_type'] === 'receipt') {
            if ($returnIssueLineId !== null || in_array($doc['origin'], ['credit_note', 'invoice'], true)) {
                $this->recordReturn($supplierId, $doc, $line, $quantityT, $accountingValueC, $returnIssueLineId);
            } else {
                $value = $accountingValueC;
                $basis = 'receipt';
                if ($assemblyIssueId !== null) {
                    [$value, $basis] = $this->assemblyCost($supplierId, $assemblyIssueId);
                }
                $this->createLayer($supplierId, $warehouseId, $itemId, $date, $lineId, $lineId, $basis, $quantityT, $value);
            }
            return;
        }

        $targetWarehouseId = $doc['doc_type'] === 'transfer' ? (int) $doc['warehouse_to_id'] : null;
        $this->consume($supplierId, $warehouseId, $itemId, $date, $lineId, $quantityT, $targetWarehouseId);
    }

    public function reverseLine(int $supplierId, int $originalLineId, ?array $counterDoc = null, ?array $counterLine = null): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT id, initial_qty_t, initial_value_c, remaining_qty_t, remaining_value_c
            FROM stock_fifo_layers WHERE supplier_id = ? AND created_by_line_id = ? FOR UPDATE');
        $stmt->execute([$supplierId, $originalLineId]);
        $layers = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $traced = $pdo->prepare("SELECT 1 FROM stock_fifo_movements WHERE supplier_id = ? AND stock_document_line_id = ? LIMIT 1");
        $traced->execute([$supplierId, $originalLineId]);
        if ($layers === [] && $traced->fetchColumn() === false) {
            // Původní pohyb FIFO nezachytilo (byl před zahájením a vrstvy karty vznikly
            // až po něm): storno se zapíše jako nový pohyb, aby vrstvy seděly se stavem.
            if ($counterDoc !== null && $counterLine !== null) {
                $this->recordUntracedReversal($supplierId, $counterDoc, $counterLine);
            }
            return;
        }
        foreach ($layers as $layer) {
            if ((int) $layer['initial_qty_t'] !== (int) $layer['remaining_qty_t']
                || (int) $layer['initial_value_c'] !== (int) $layer['remaining_value_c']) {
                throw new StockException('fifo_reversal_layer_consumed',
                    'Část zásoby z dokladu už byla vydána v režimu FIFO. Nejdřív opravte navazující pohyby.', 409);
            }
            $this->setRemaining($supplierId, (int) $layer['id'], 0, 0);
        }

        $stmt = $pdo->prepare("SELECT m.id, m.layer_id, m.quantity_t, m.value_c
            FROM stock_fifo_movements m
            WHERE m.supplier_id = ? AND m.stock_document_line_id = ? AND m.movement_kind = 'issue'
            ORDER BY m.id FOR UPDATE");
        $stmt->execute([$supplierId, $originalLineId]);
        $pieces = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $returns = $this->returnedAmounts($supplierId, array_column($pieces, 'id'));
        $restore = $pdo->prepare('UPDATE stock_fifo_layers
            SET remaining_qty_t = remaining_qty_t + ?, remaining_value_c = remaining_value_c + ?
            WHERE supplier_id = ? AND id = ?');
        foreach ($pieces as $piece) {
            if (isset($returns[(int) $piece['id']])) {
                throw new StockException('fifo_reversal_has_return',
                    'Výdej má navazující přijatou vratku. Nejdřív opravte vratku.', 409);
            }
            $restore->execute([(int) $piece['quantity_t'], (int) $piece['value_c'], $supplierId, (int) $piece['layer_id']]);
        }
    }

    private function recordUntracedReversal(int $supplierId, array $doc, array $line): void
    {
        $warehouseId = (int) $doc['warehouse_id'];
        $itemId = (int) $line['stock_item_id'];
        $quantityT = StockValuation::qtyToT((string) $line['qty']);
        $date = (string) $doc['doc_date'];
        if ($doc['doc_type'] === 'receipt') {
            $this->createLayer($supplierId, $warehouseId, $itemId, $date, (int) $line['id'], null, 'opening',
                $quantityT, StockValuation::valueToC((string) $line['value_total']));
            return;
        }
        $target = $doc['doc_type'] === 'transfer' ? (int) $doc['warehouse_to_id'] : null;
        $this->consume($supplierId, $warehouseId, $itemId, $date, (int) $line['id'], $quantityT, $target);
    }

    private function consume(
        int $supplierId,
        int $warehouseId,
        int $itemId,
        string $date,
        int $lineId,
        int $quantityT,
        ?int $targetWarehouseId,
    ): void {
        $stmt = $this->db->pdo()->prepare('SELECT id, source_line_id, basis, remaining_qty_t, remaining_value_c
            FROM stock_fifo_layers
            WHERE supplier_id = ? AND warehouse_id = ? AND stock_item_id = ? AND is_open = 1
            ORDER BY received_on, id LIMIT ' . self::BATCH . ' FOR UPDATE');
        $needed = $quantityT;
        while ($needed > 0) {
            $stmt->execute([$supplierId, $warehouseId, $itemId]);
            $layers = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($layers === []) {
                throw new StockException('fifo_layer_shortage', 'Skladový stav nelze spárovat s nákladovými vrstvami FIFO.', 409);
            }
            foreach ($layers as $layer) {
                $availableT = (int) $layer['remaining_qty_t'];
                $availableC = (int) $layer['remaining_value_c'];
                $takenT = min($needed, $availableT);
                $takenC = self::slice($availableC, $takenT, $availableT);
                $layerId = (int) $layer['id'];
                $sourceLine = $layer['source_line_id'] === null ? null : (int) $layer['source_line_id'];
                $this->setRemaining($supplierId, $layerId, $availableT - $takenT, $availableC - $takenC);
                $this->movement($supplierId, $lineId, $layerId, 'issue', $takenT, $takenC, $layer['basis'], $sourceLine);
                if ($targetWarehouseId !== null) {
                    $this->createLayer($supplierId, $targetWarehouseId, $itemId, $date, $lineId, $sourceLine, $layer['basis'], $takenT, $takenC);
                }
                $needed -= $takenT;
                if ($needed === 0) {
                    break;
                }
            }
        }
    }

    private function recordReturn(int $supplierId, array $doc, array $line, int $quantity, int $value, ?int $issueLineId): void
    {
        $lineId = (int) $line['id'];
        $warehouseId = (int) $doc['warehouse_id'];
        $itemId = (int) $line['stock_item_id'];
        $date = (string) $doc['doc_date'];
        $remaining = $quantity;
        $pieces = $this->returnSource($supplierId, $doc, $itemId, $issueLineId);
        $returned = $this->returnedAmounts($supplierId, array_column($pieces, 'id'));
        foreach ($pieces as $piece) {
            $movementId = (int) $piece['id'];
            $used = $returned[$movementId] ?? ['quantity_t' => 0, 'value_c' => 0];
            $availableT = (int) $piece['quantity_t'] - (int) $used['quantity_t'];
            if ($availableT <= 0) {
                continue;
            }
            $availableC = (int) $piece['value_c'] - (int) $used['value_c'];
            $takenT = min($availableT, $remaining);
            $takenC = self::slice($availableC, $takenT, $availableT);
            $source = $piece['source_line_id'] === null ? null : (int) $piece['source_line_id'];
            $basis = $piece['basis'];
            $layerId = $this->createLayer($supplierId, $warehouseId, $itemId, $date, $lineId, $source, $basis, $takenT, $takenC);
            $this->movement($supplierId, $lineId, $layerId, 'return', $takenT, $takenC, $basis, $source, $movementId);
            $remaining -= $takenT;
            if ($remaining === 0) {
                return;
            }
        }

        $estimated = self::slice($value, $remaining, $quantity);
        $layer = $this->createLayer($supplierId, $warehouseId, $itemId, $date, $lineId, null, 'estimated', $remaining, $estimated);
        $this->movement($supplierId, $lineId, $layer, 'return', $remaining, $estimated, 'estimated', null);
    }

    /** @return list<array<string,mixed>> */
    private function returnSource(int $supplierId, array $doc, int $itemId, ?int $issueLineId): array
    {
        $pdo = $this->db->pdo();
        if ($issueLineId === null) {
            if ($doc['origin'] !== 'credit_note' || empty($doc['invoice_id'])) {
                return [];
            }
            $stmt = $pdo->prepare('SELECT parent_invoice_id FROM invoices WHERE supplier_id = ? AND id = ?');
            $stmt->execute([$supplierId, (int) $doc['invoice_id']]);
            $parentId = (int) $stmt->fetchColumn();
            if ($parentId <= 0) {
                return [];
            }
        }
        $scope = $issueLineId === null ? 'd.invoice_id = ?' : 'l.id = ?';
        $stmt = $pdo->prepare("SELECT m.id, m.quantity_t, m.value_c, m.basis, m.source_line_id
            FROM stock_document_lines l
            JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            JOIN stock_fifo_movements m ON m.stock_document_line_id = l.id AND m.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.stock_item_id = ? AND $scope
              AND d.doc_type = 'issue' AND d.status = 'posted' AND m.movement_kind = 'issue'
              AND NOT EXISTS (SELECT 1 FROM stock_documents original
                WHERE original.supplier_id = d.supplier_id AND original.reversal_document_id = d.id)
            ORDER BY l.doc_date, l.ledger_booked_at, l.document_id, l.line_no, l.id, m.id FOR UPDATE");
        $stmt->execute([$supplierId, $itemId, $issueLineId ?? $parentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<int|string> $movementIds @return array<int,array{quantity_t:string,value_c:string}> */
    private function returnedAmounts(int $supplierId, array $movementIds): array
    {
        if ($movementIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($movementIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT m.return_of_movement_id, SUM(m.quantity_t) AS quantity_t, SUM(m.value_c) AS value_c
            FROM stock_fifo_movements m
            JOIN stock_document_lines l ON l.supplier_id = m.supplier_id AND l.id = m.stock_document_line_id
            JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
            WHERE m.supplier_id = ? AND m.return_of_movement_id IN ($in) AND d.status = 'posted'
            GROUP BY m.return_of_movement_id FOR UPDATE");
        $stmt->execute([$supplierId, ...$movementIds]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'return_of_movement_id');
    }

    /** @return array{int,string} */
    private function assemblyCost(int $supplierId, int $issueDocumentId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT SUM(m.value_c) AS cost_c,
            MAX(m.basis = 'estimated') AS has_estimated, MAX(m.basis = 'opening') AS has_opening
            FROM stock_document_lines l
            JOIN stock_fifo_movements m ON m.supplier_id = l.supplier_id AND m.stock_document_line_id = l.id
            WHERE l.supplier_id = ? AND l.document_id = ? AND m.movement_kind = 'issue'");
        $stmt->execute([$supplierId, $issueDocumentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row['cost_c'] === null) {
            throw new StockException('fifo_assembly_cost_missing', 'Chybí FIFO ocenění komponent kompletace.', 409);
        }
        $basis = (bool) $row['has_estimated'] ? 'estimated' : ((bool) $row['has_opening'] ? 'opening' : 'receipt');
        return [(int) $row['cost_c'], $basis];
    }

    private function createLayer(
        int $supplierId,
        int $warehouseId,
        int $itemId,
        string $date,
        ?int $createdByLine,
        ?int $sourceLine,
        string $basis,
        int $quantityT,
        int $valueC,
    ): int {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO stock_fifo_layers
            (supplier_id, warehouse_id, stock_item_id, received_on, created_by_line_id, source_line_id, basis,
             initial_qty_t, initial_value_c, remaining_qty_t, remaining_value_c)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$supplierId, $warehouseId, $itemId, $date, $createdByLine, $sourceLine, $basis,
                $quantityT, $valueC, $quantityT, $valueC]);
        return (int) $pdo->lastInsertId();
    }

    private function setRemaining(int $supplierId, int $layerId, int $quantityT, int $valueC): void
    {
        $this->db->pdo()->prepare('UPDATE stock_fifo_layers SET remaining_qty_t = ?, remaining_value_c = ?
            WHERE supplier_id = ? AND id = ?')->execute([$quantityT, $valueC, $supplierId, $layerId]);
    }

    private function movement(
        int $supplierId,
        int $lineId,
        int $layerId,
        string $kind,
        int $quantityT,
        int $valueC,
        string $basis,
        ?int $sourceLine,
        ?int $returnOf = null,
    ): void {
        $this->db->pdo()->prepare('INSERT INTO stock_fifo_movements
            (supplier_id, stock_document_line_id, layer_id, movement_kind, quantity_t, value_c, basis, source_line_id, return_of_movement_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$supplierId, $lineId, $layerId, $kind, $quantityT, $valueC, $basis, $sourceLine, $returnOf]);
    }

    private static function slice(int $valueC, int $partT, int $totalT): int
    {
        if ($partT === $totalT) {
            return $valueC;
        }
        $twiceTotal = bcmul((string) $totalT, '2', 0);
        $numerator = bcadd(bcmul((string) $valueC, bcmul((string) $partT, '2', 0), 0), (string) $totalT, 0);
        return (int) bcdiv($numerator, $twiceTotal, 0);
    }
}
