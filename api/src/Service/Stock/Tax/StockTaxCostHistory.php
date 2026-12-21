<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

final class StockTaxCostHistory
{
    public static function expenseAdjustmentSql(string $supplier, string $document, string $through, ?string $item = null): string
    {
        $scope = $item === null ? '' : " AND b.stock_item_id=$item";
        return "COALESCE((SELECT SUM(b.amount) FROM stock_dated_cost_breakdown b
            JOIN stock_dated_cost_adjustments j ON j.supplier_id=b.supplier_id AND j.id=b.adjustment_id
            JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
            WHERE b.supplier_id=$supplier AND b.target_document_id=$document AND b.kind='expense'
                AND b.entry_date<=$through$scope AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL),0)";
    }

    public static function recoveryLimitSql(string $assessment, string $datedExpenses): string
    {
        return "GREATEST(0, $assessment.book_cost + $datedExpenses - COALESCE($assessment.compensation_amount,0))";
    }
}
