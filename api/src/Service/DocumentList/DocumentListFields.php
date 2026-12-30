<?php

declare(strict_types=1);

namespace MyInvoice\Service\DocumentList;

use MyInvoice\Repository\InvoiceListDetailsRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Support\Sql\PurchaseSettledExpr;

/**
 * Sloupce Pokročilých filtrů po agendách.
 *
 * Běžné pole je SQL výraz nad řádkem seznamu. Pole se `sources` má u dokladu víc hodnot
 * (účty zápisu, dimenze), nebo se dohledává přes jiné tabulky (partner zápisu v deníku).
 * Podmínka se pak vyhodnotí v nekorelovaných poddotazech, které vrací id dokladu: kladná
 * platí, když vyhoví kterákoliv hodnota, záporná, když nevyhoví žádná.
 *
 * `{supplier}` ve zdroji nahrazuje {@see DocumentListQuery} celočíselným id firmy.
 *
 * @phpstan-type Source array{id:string,value:string,from:string}
 * @phpstan-type Field array{sql:string,type:'text'|'date'|'decimal',sources?:list<Source>,accounting?:bool}
 */
final class DocumentListFields
{
    private const DIMENSION_LABEL = "CONCAT(fdt.name, ': ', IF(fdv.code = fdv.name, fdv.name, CONCAT(fdv.code, ' ', fdv.name)))";

    /** @return array<string, Field> */
    public static function for(string $agenda): array
    {
        static $fields = [];
        return $fields[$agenda] ??= match ($agenda) {
            DocumentListQuery::ISSUED => self::issued(),
            DocumentListQuery::PURCHASE => self::purchase(),
            DocumentListQuery::CASH => self::cash(),
            DocumentListQuery::INTERNAL => self::internal(),
            DocumentListQuery::BANK => self::bank(),
            DocumentListQuery::JOURNAL => self::journal(),
            default => [],
        };
    }

    /** @return array<string, Field> */
    private static function issued(): array
    {
        $snapshot = static fn (string $key): string => "CASE WHEN i.client_snapshot IS NULL THEN c.$key
            WHEN JSON_CONTAINS_PATH(i.client_snapshot, 'one', '$.$key') THEN NULLIF(JSON_VALUE(i.client_snapshot, '$.$key'), '')
            ELSE c.$key END";
        return [
            'number' => self::text('i.varsymbol'), 'partner' => self::text('c.company_name'),
            'partner_ic' => self::text('(' . $snapshot('ic') . ')'),
            'partner_dic' => self::text('(CASE WHEN i.is_consumer_sale = 1 THEN NULL ELSE ' . $snapshot('dic') . ' END)'),
            'country' => self::text('(SELECT fco.iso2 FROM countries fco WHERE fco.id = c.country_id)'),
            'kind' => self::text('i.invoice_type'), 'status' => self::text('i.status'),
            'issued' => self::date('i.issue_date'), 'tax' => self::date('i.effective_tax_date'), 'due' => self::date('i.due_date'),
            'sent' => self::date('DATE(i.sent_at)'), 'paid_on' => self::date('i.paid_at'), 'posted_on' => self::date('DATE(i.booked_at)'),
            'amount' => self::decimal('i.total_with_vat'), 'base' => self::decimal('i.total_without_vat'),
            'vat' => self::decimal('i.total_vat'), 'payable' => self::decimal('i.amount_to_pay'), 'paid' => self::decimal('i.paid_total'),
            'remaining' => self::decimal(InvoiceRepository::remainingSql('i')),
            'currency' => self::text('cur.code'), 'exchange_rate' => self::decimal('i.exchange_rate'),
            'variable_symbol' => self::text('i.payment_variable_symbol'), 'order_number' => self::text('i.supplier_order_number'),
            'payment_method' => self::text("COALESCE(i.payment_method, 'bank_transfer')"),
            'project' => self::text('(SELECT fpr.name FROM projects fpr WHERE fpr.id = i.project_id)'),
            'description' => self::text('i.invoice_description'),
            'note' => self::text("CONCAT_WS(' ', NULLIF(i.note_above_items, ''), NULLIF(i.note_below_items, ''))"),
        ] + self::accounts(self::postedLines('invoice')) + self::dimension(self::documentDimensions('invoice'));
    }

    /** @return array<string, Field> */
    private static function purchase(): array
    {
        return [
            'number' => self::text('pi.varsymbol'), 'vendor_number' => self::text('pi.vendor_invoice_number'),
            'partner' => self::text('c.company_name'), 'partner_ic' => self::text('c.ic'),
            'partner_dic' => self::text("COALESCE(CASE WHEN JSON_VALUE(pi.vendor_snapshot, '$.id') IS NULL
                OR JSON_VALUE(pi.vendor_snapshot, '$.id') = pi.vendor_id
                THEN NULLIF(TRIM(JSON_VALUE(pi.vendor_snapshot, '$.dic')), '') END, c.dic)"),
            'country' => self::text('(SELECT fco.iso2 FROM countries fco WHERE fco.id = c.country_id)'),
            'kind' => self::text('pi.document_kind'), 'status' => self::text('pi.status'),
            'issued' => self::date('pi.issue_date'), 'tax' => self::date('pi.list_tax_date'), 'due' => self::date('pi.due_date'),
            'received' => self::date('pi.received_at'), 'payment_ordered' => self::date('DATE(pi.payment_ordered_at)'),
            'paid_on' => self::date('pi.paid_at'), 'posted_on' => self::date('DATE(pi.booked_at)'),
            'amount' => self::decimal('pi.total_with_vat'),
            'base' => self::decimal('pi.total_without_vat'), 'vat' => self::decimal('pi.total_vat'),
            'payable' => self::decimal('pi.amount_to_pay'),
            'paid' => self::decimal('(' . PurchaseSettledExpr::paidAmount('pi') . ')'),
            'remaining' => self::decimal('(' . PurchaseSettledExpr::remainingAmount('pi') . ')'),
            'currency' => self::text('cur.code'), 'exchange_rate' => self::decimal('pi.exchange_rate'),
            'variable_symbol' => self::text('pi.payment_variable_symbol'),
            'payment_method' => self::text("COALESCE(pi.payment_method, 'bank_transfer')"),
            'expense_category' => self::text('(SELECT fec.label FROM expense_categories fec
                WHERE fec.id = pi.expense_category_id AND fec.supplier_id = pi.supplier_id)'),
            'vat_deduction' => self::text('pi.vat_deduction'),
            'project' => self::text('(SELECT fpr.name FROM projects fpr WHERE fpr.id = pi.project_id)'),
            'note' => self::text("CONCAT_WS(' ', NULLIF(pi.note_above_items, ''), NULLIF(pi.note_below_items, ''))"),
        ] + self::accounts(self::postedLines('purchase_invoice')) + self::dimension(self::documentDimensions('purchase_invoice'));
    }

    /** @return array<string, Field> */
    private static function cash(): array
    {
        return [
            'number' => self::text('cd.doc_number'), 'partner' => self::text('cd.partner_name'),
            'partner_ic' => self::text('cd.partner_ic'),
            'kind' => self::text('cd.doc_type'), 'status' => self::text('cd.status'),
            'issued' => self::date('cd.issue_date'), 'tax' => self::date('cd.tax_date'), 'created' => self::date('DATE(cd.created_at)'),
            'description' => self::text('cd.description'), 'amount' => self::decimal('cd.list_signed_amount'),
            'project' => self::text('(SELECT fpr.name FROM projects fpr WHERE fpr.id = cd.project_id)'),
            'created_by' => self::text('(SELECT fu.name FROM users fu WHERE fu.id = cd.created_by)'),
        ] + self::accounts(self::postedLines('cash')) + self::dimension(self::documentDimensions('cash_document'));
    }

    /** @return array<string, Field> */
    private static function internal(): array
    {
        $lines = 'internal_documents fd
            JOIN journal_entries fe ON fe.id = fd.journal_entry_id AND fe.supplier_id = fd.supplier_id
                 AND fe.posted_at IS NOT NULL AND fe.reversed_by IS NULL
            JOIN journal_entry_lines fl ON fl.entry_id = fe.id AND fl.supplier_id = fe.supplier_id';
        return [
            'number' => self::text('d.document_no'), 'partner' => self::text('d.partner_name'),
            'kind' => self::text('d.kind'), 'status' => self::text('d.status'),
            'issued' => self::date('d.document_date'), 'entry_date' => self::date('d.entry_date'),
            'description' => self::text('d.title'), 'note' => self::text('d.note'), 'amount' => self::decimal('d.amount'),
        ] + self::accounts([['fd.id', $lines, 'fd.supplier_id = {supplier}']])
          + self::dimension(self::lineDimensions('fd.id', $lines, 'fd.supplier_id = {supplier}'));
    }

    /** @return array<string, Field> */
    private static function bank(): array
    {
        $payroll = ['fpm.bank_transaction_id', "payroll_payment_matches fpm
            JOIN journal_entries fe ON fe.supplier_id = fpm.supplier_id AND fe.source_type = 'payroll_payment' AND fe.source_id = fpm.id
                 AND fe.posted_at IS NOT NULL AND fe.reversed_by IS NULL
            JOIN journal_entry_lines fl ON fl.entry_id = fe.id AND fl.supplier_id = fe.supplier_id",
            'fpm.supplier_id = {supplier} AND fpm.bank_transaction_id IS NOT NULL'];
        return [
            'partner' => self::text('bt.counterparty_name'),
            'counterparty_account' => self::text("NULLIF(CONCAT_WS('/', NULLIF(bt.counterparty_account, ''), NULLIF(bt.counterparty_bank, '')), '')"),
            'direction' => self::text("(CASE WHEN bt.amount < 0 THEN 'out' ELSE 'in' END)"),
            'status' => self::text('bt.match_status'),
            'booked' => self::date('bt.posted_at'), 'amount' => self::decimal('bt.amount'),
            'currency' => self::text("COALESCE(bt.currency, bs.currency, 'CZK')"),
            'variable_symbol' => self::text('bt.variable_symbol'), 'constant_symbol' => self::text('bt.constant_symbol'),
            'specific_symbol' => self::text('bt.specific_symbol'), 'card' => self::text('bt.card_last4'),
            'description' => self::text('bt.description'),
            'own_account' => self::text("NULLIF(CONCAT_WS('/', NULLIF(bs.account_number, ''), NULLIF(bs.bank_code, '')), '')"),
        ] + self::accounts([...self::postedLines('bank'), $payroll]) + self::dimension(self::documentDimensions('bank_transaction'));
    }

    /** @return array<string, Field> */
    private static function journal(): array
    {
        $facts = JournalEntryRepository::DOCUMENT_FACTS;
        $fact = static fn (string $key, string $type = 'text'): array => ['sql' => '', 'type' => $type, 'sources' => [[
            'id' => 'je.id', 'value' => $facts[$key],
            'from' => 'journal_entries je' . JournalEntryRepository::DOCUMENT_SOURCE_JOINS . JournalEntryRepository::DOCUMENT_FACT_JOINS
                . ' WHERE je.supplier_id = {supplier}',
        ]]];
        $lines = 'journal_entry_lines fl';
        $scope = 'fl.supplier_id = {supplier}';
        return [
            'number' => self::text(DocumentListQuery::JOURNAL_DOCUMENT_NUMBER),
            'description' => self::text('je.description'),
            'source' => self::text('je.source_type'),
            'status' => self::text("(CASE WHEN je.reversed_by IS NOT NULL THEN 'reversed' WHEN je.posted_at IS NULL THEN 'draft' ELSE 'posted' END)"),
            'entry_date' => self::date('je.entry_date'), 'issued' => self::date('je.document_date'),
            'tax' => $fact('tax_date', 'date'), 'received' => $fact('received_date', 'date'),
            'due' => $fact('due_date', 'date'), 'paid_on' => $fact('paid_date', 'date'),
            'posted_on' => self::date('DATE(je.posted_at)'), 'created' => self::date('DATE(je.created_at)'),
            'created_by' => self::text('(SELECT fu.name FROM users fu WHERE fu.id = je.posted_by)'),
            'journal_amount' => self::decimal(DocumentListQuery::JOURNAL_ENTRY_AMOUNT),
            'partner' => $fact('partner_name'), 'partner_ic' => $fact('partner_ic'),
            'variable_symbol' => $fact('variable_symbol'), 'vendor_number' => $fact('vendor_document_no'),
            'counterparty_account' => $fact('counterparty_account'),
        ] + self::accounts([['fl.entry_id', $lines, $scope]]) + self::dimension(self::lineDimensions('fl.entry_id', $lines, $scope));
    }

    /**
     * Řádky platného zaúčtování dokladu, stejný výběr jako sloupce MD a Dal v seznamu faktur
     * ({@see InvoiceListDetailsRepository}).
     *
     * @return list<array{string,string,string}> id dokladu, FROM, WHERE
     */
    private static function postedLines(string $sourceType): array
    {
        return [['fe.source_id', 'journal_entries fe
            JOIN journal_entry_lines fl ON fl.entry_id = fe.id AND fl.supplier_id = fe.supplier_id',
            "fe.supplier_id = {supplier} AND fe.source_type = '$sourceType' AND fe.source_id IS NOT NULL
             AND fe.posted_at IS NOT NULL AND fe.reversed_by IS NULL"]];
    }

    /** @return list<Source> */
    private static function documentDimensions(string $docType): array
    {
        return array_map(static fn (string $table): array => [
            'id' => 'fdd.doc_id', 'value' => self::DIMENSION_LABEL,
            'from' => "$table fdd JOIN dimension_types fdt ON fdt.id = fdd.dimension_type_id
                JOIN dimension_values fdv ON fdv.id = fdd.dimension_value_id
                WHERE fdd.supplier_id = {supplier} AND fdd.doc_type = '$docType'",
        ], ['document_dimensions', 'document_dimension_splits']);
    }

    /** @return list<Source> */
    private static function lineDimensions(string $id, string $lines, string $where): array
    {
        return array_map(static fn (string $table): array => [
            'id' => $id, 'value' => self::DIMENSION_LABEL,
            'from' => "$lines JOIN $table fdd ON fdd.line_id = fl.id
                JOIN dimension_types fdt ON fdt.id = fdd.dimension_type_id
                JOIN dimension_values fdv ON fdv.id = fdd.dimension_value_id WHERE $where",
        ], ['journal_entry_line_dimensions', 'journal_entry_line_dimension_splits']);
    }

    /**
     * @param list<array{string,string,string}> $lineSources
     * @return array<string, Field>
     */
    private static function accounts(array $lineSources): array
    {
        $side = static fn (string $side): array => ['sql' => '', 'type' => 'text', 'accounting' => true,
            'sources' => array_map(static fn (array $source): array => [
                'id' => $source[0], 'value' => 'fa.account_code',
                'from' => "{$source[1]} JOIN chart_of_accounts fa ON fa.id = fl.account_id AND fa.supplier_id = fl.supplier_id
                    WHERE {$source[2]} AND fl.side = '$side'",
            ], $lineSources)];
        return ['debit_account' => $side('debit'), 'credit_account' => $side('credit')];
    }

    /**
     * @param list<Source> $sources
     * @return array<string, Field>
     */
    private static function dimension(array $sources): array
    {
        return ['dimension' => ['sql' => '', 'type' => 'text', 'accounting' => true, 'sources' => $sources]];
    }

    /** @return Field */
    private static function text(string $sql): array
    {
        return ['sql' => $sql, 'type' => 'text'];
    }

    /** @return Field */
    private static function date(string $sql): array
    {
        return ['sql' => $sql, 'type' => 'date'];
    }

    /** @return Field */
    private static function decimal(string $sql): array
    {
        return ['sql' => $sql, 'type' => 'decimal'];
    }
}
