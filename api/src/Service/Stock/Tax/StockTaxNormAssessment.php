<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockValuation;
use PDO;

final class StockTaxNormAssessment
{
    public function __construct(private readonly Connection $db, private readonly StockTaxRegister $register) {}

    public static function eligible(array $document): bool
    {
        return $document['purpose'] === 'normal_loss' || $document['origin'] === 'inventory';
    }

    public function allocate(int $supplierId, array $document, array $input): array
    {
        if (!self::eligible($document)) StockTaxGuard::invalid();
        $items = [];
        foreach ($document['items'] as $line) {
            $item = (int) $line['stock_item_id'];
            $items[$item] ??= ['quantity' => 0, 'amount' => 0];
            $items[$item]['quantity'] += StockValuation::qtyToT((string) $line['qty']);
            $items[$item]['amount'] += StockValuation::valueToC((string) $line['value_total']);
        }
        if (array_key_exists('norm_allocations', $input)) {
            if (isset($input['norm_id']) || isset($input['norm_qty'])) StockTaxGuard::invalid();
            $requested = $input['norm_allocations'];
            if (!is_array($requested) || !array_is_list($requested) || $requested === [] || count($requested) > count($items)) {
                StockTaxGuard::invalid();
            }
        } else {
            if (count($items) !== 1) StockTaxGuard::invalid();
            $requested = [['norm_id' => $input['norm_id'] ?? null,
                'qty' => $input['norm_qty'] ?? StockValuation::tToDecimal(reset($items)['quantity'])]];
        }
        $norms = array_column($this->register->norms($supplierId, $document['doc_date'], (int) $document['warehouse_id'], array_keys($items)), null, 'id');
        $allocations = [];
        foreach ($requested as $row) {
            if (!is_array($row)) StockTaxGuard::invalid();
            $normId = StockTaxGuard::id($row['norm_id'] ?? null);
            $qty = StockValuation::qtyToT(StockTaxGuard::decimal($row['qty'] ?? null, 3));
            $norm = $norms[$normId] ?? throw new StockException('stock_tax_norm_not_found', 'Norma neplatí pro tuto kartu, sklad nebo datum.');
            $item = (int) $norm['stock_item_id'];
            $loss = $items[$item]['quantity'];
            if (isset($allocations[$item]) || $qty <= 0 || $qty > $loss) StockTaxGuard::invalid();
            if ($qty > StockValuation::qtyToT((string) $norm['remaining_qty'])) {
                throw new StockException('stock_tax_norm_exceeded', 'Zadaný úbytek je nad zbývající normou. Zadejte pouze množství v rámci normy.', 409);
            }
            $allocations[$item] = ['norm_id' => $normId, 'norm_qty' => StockValuation::tToDecimal($qty),
                'loss_qty' => StockValuation::tToDecimal($loss), 'book_cost' => StockValuation::cToDecimal($items[$item]['amount'])];
        }
        return $allocations;
    }

    public function save(int $supplierId, int $assessmentId, array $allocations): void
    {
        foreach (array_chunk($allocations, 500, true) as $batch) {
            $params = [];
            foreach ($batch as $item => $allocation) {
                array_push($params, $supplierId, $assessmentId, $item, ...array_values($allocation));
            }
            $placeholders = implode(',', array_fill(0, count($batch), '(?,?,?,?,?,?,?)'));
            $this->db->pdo()->prepare('INSERT INTO stock_tax_norm_allocations
                (supplier_id,assessment_id,stock_item_id,norm_id,norm_qty,loss_qty,book_cost) VALUES ' . $placeholders)->execute($params);
        }
    }

    public function history(int $supplierId, array $assessmentIds): array
    {
        $marks = implode(',', array_fill(0, count($assessmentIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT x.*,i.sku,i.name,i.unit FROM stock_tax_norm_allocations x
            JOIN stock_items i ON i.supplier_id=x.supplier_id AND i.id=x.stock_item_id
            WHERE x.supplier_id=? AND x.assessment_id IN ($marks) ORDER BY i.sku,x.id");
        $stmt->execute([$supplierId, ...$assessmentIds]);
        $history = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $history[$row['assessment_id']][] = $row;
        return $history;
    }

    public static function deductible(array $allocation): int
    {
        return StockValuation::proportionalValue(StockValuation::valueToC((string) $allocation['book_cost']),
            StockValuation::qtyToT((string) $allocation['norm_qty']), StockValuation::qtyToT((string) $allocation['loss_qty']));
    }
}
