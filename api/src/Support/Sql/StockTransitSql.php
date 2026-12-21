<?php

declare(strict_types=1);

namespace MyInvoice\Support\Sql;

final class StockTransitSql
{
    public const UNEXPLAINED = "(
        t.bal <= 0 OR LEFT(t.account_code, 3) NOT IN ('119', '139')
        OR t.bal <> COALESCE((
            SELECT SUM(IF(v.kind='opening', v.amount, -v.amount))
            FROM stock_acquisition_cases c
            JOIN stock_acquisition_events v ON v.supplier_id=c.supplier_id AND v.case_id=c.id
            JOIN journal_entries j ON j.supplier_id=v.supplier_id AND j.id=v.journal_entry_id
                AND j.posted_at IS NOT NULL AND j.entry_date=v.document_date
            WHERE c.supplier_id=t.supplier_id AND c.kind='transit' AND c.confirmed_at IS NOT NULL
              AND c.settlement_account=t.account_code AND c.decision_on<=t.ends_on
              AND v.document_date<=t.ends_on AND (v.reversed_on IS NULL OR v.reversed_on>t.ends_on)
        ),0))";
}
