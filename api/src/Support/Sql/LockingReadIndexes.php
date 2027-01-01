<?php

declare(strict_types=1);

namespace MyInvoice\Support\Sql;

/**
 * Zamykající čtení (`FOR UPDATE`) zamkne každý řádek, který projde plán dotazu, i když ho
 * podmínka zahodí. Krátce po hromadném vložení jsou statistiky tabulky nulové a optimalizátor
 * zvolí čtení celé tabulky: jedna firma tak do konce transakce zdrží zápisy všech ostatních.
 * Vyjmenované indexy začínají firmou, dokladem nebo zápisem, takže zámky zůstanou v jedné
 * firmě při jakýchkoli statistikách. Výběr mezi nimi zůstává na optimalizátoru.
 */
final class LockingReadIndexes
{
    private const INDEXES = [
        'invoices' => 'PRIMARY, idx_inv_supplier_parent',
        'invoice_items' => 'PRIMARY, idx_ii_invoice, ix_ii_advance_invoice',
        'invoice_payments' => 'PRIMARY, idx_invpay_supplier, idx_invpay_supplier_invoice_date',
        'bank_transactions' => 'PRIMARY',
        'bank_statements' => 'PRIMARY',
        'journal_entries' => 'PRIMARY, uq_je_supplier_id, idx_je_supplier_source',
        'journal_entry_lines' => 'PRIMARY, idx_jel_entry, idx_jel_supplier_entry, idx_jel_supplier_account',
        'journal_document_postings' => 'uq_jdp_doc_entry, uq_jdp_entry',
        'journal_entry_document_links' => 'uq_jedl_entry_doc, idx_jedl_doc',
        'chart_of_accounts' => 'PRIMARY, uq_coa_supplier_id',
        'clients' => 'PRIMARY',
        'currencies' => 'PRIMARY',
        'payment_matches' => 'idx_pm_supplier_purchase, idx_pm_supplier_invoice, idx_pm_tx',
        'purchase_invoices' => 'PRIMARY, idx_pi_supplier_advance',
        'cash_documents' => 'PRIMARY, uq_cash_document_supplier_id, idx_cashdoc_invoice_payment, idx_cashdoc_supplier_status, idx_cashdoc_purchase',
        'journal_settlement_allocations' => 'uq_jsa_line_doc, ix_jsa_doc',
        'invoice_settlements' => 'PRIMARY, idx_is_doc, fk_is_entry',
        'offset_agreements' => 'PRIMARY',
        'offset_agreement_items' => 'idx_oai_doc',
        'credit_note_offsets' => 'idx_cno_invoice',
        'purchase_advance_deductions' => 'ix_pad_advance, ix_pad_final_source',
    ];

    /**
     * Poddotaz „zálohu čerpá odpočtový řádek" ({@see AdvanceDrawSql::advanceHasDrawLines()}) jde
     * pevně od řádků zálohy k jejich faktuře. Opačné pořadí projde pro každou úhradu všechny
     * faktury firmy, bez indexu firmy dokonce celou tabulku.
     */
    private const ORDERED = ['adv_ii' => 'ix_ii_advance_invoice', 'adv_f' => 'PRIMARY'];

    /**
     * Doplní indexy ke každé tabulce s aliasem ve `FROM` a `JOIN` a pro tento jediný příkaz
     * vypne převod `NOT EXISTS` na předem spočtený seznam: ten by poddotaz spustil bez vazby
     * na řádek, tedy nad celou tabulkou.
     */
    public static function apply(string $sql): string
    {
        return "SET STATEMENT optimizer_switch='exists_to_in=off,materialization=off,semijoin=off' FOR " . preg_replace_callback(
            '/\b(FROM|JOIN)(\s+)(' . implode('|', array_keys(self::INDEXES)) . ')(\s+)(?!ON\b|FORCE\b|WHERE\b)([a-z_]\w*)\b(?!\s+FORCE\b)/i',
            static fn (array $m): string => (isset(self::ORDERED[$m[5]]) && strtoupper($m[1]) === 'JOIN' ? 'STRAIGHT_JOIN' : $m[1])
                . "{$m[2]}{$m[3]}{$m[4]}{$m[5]} FORCE INDEX (" . (self::ORDERED[$m[5]] ?? self::INDEXES[strtolower($m[3])]) . ')',
            $sql,
        );
    }
}
