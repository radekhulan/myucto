<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

final class StockLedgerReplay
{
    public static function advance(int $qtyT, int $valueC, array $line): array
    {
        if (($line['doc_type'] ?? null) === 'valuation_adjustment') {
            $delta = StockValuation::valueToC($line['value_total']);
            if ($qtyT <= 0 || $valueC + $delta < 0) {
                throw new StockException('stock_negative_value', 'Úprava ocenění vyžaduje kladné množství a nezápornou hodnotu zásob.', 409);
            }
            return ['qtyT' => $qtyT, 'valueC' => $valueC + $delta, 'lineValueC' => $delta, 'lineUnitCostMicro' => 0];
        }
        $quantity = StockValuation::qtyToT((string) $line['qty']);
        if ($quantity <= 0) {
            throw new StockException('invalid_document', 'Skladová kniha obsahuje neplatné množství.', 422);
        }
        $usesBookFifo = !empty($line['uses_book_fifo']);
        if ($usesBookFifo && (!empty($line['is_reversal']) || $line['status'] === 'reversed')) {
            return ['qtyT' => $qtyT, 'valueC' => $valueC, 'lineValueC' => 0, 'lineUnitCostMicro' => 0];
        }
        $lineValue = StockValuation::valueToC((string) $line['value_total']);
        if ((int) $line['direction'] === 1) {
            return StockValuation::receipt($qtyT, $valueC, $quantity, $lineValue);
        }
        if ($quantity > $qtyT) {
            throw new StockException('insufficient_stock', 'Přepočet by vytvořil záporný stav zásob.', 409);
        }
        if ($usesBookFifo || !empty($line['is_reversal']) || $line['status'] === 'reversed') {
            if ($lineValue > $valueC) {
                throw new StockException('insufficient_stock', 'Přepočet by vytvořil zápornou hodnotu zásob.', 409);
            }
            if ($usesBookFifo && ($lineValue < 0 || ($quantity === $qtyT && $lineValue !== $valueC))) {
                throw new StockException('fifo_accounting_ledger_mismatch', 'Účetní hodnota výdeje nesouhlasí s FIFO zůstatkem.', 409);
            }
            return ['qtyT' => $qtyT - $quantity, 'valueC' => $valueC - $lineValue, 'lineValueC' => $lineValue,
                'lineUnitCostMicro' => StockValuation::avgUnitCostMicro($quantity, $lineValue)];
        }
        return StockValuation::issue($qtyT, $valueC, $quantity);
    }
}
