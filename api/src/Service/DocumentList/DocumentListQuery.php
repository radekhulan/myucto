<?php

declare(strict_types=1);

namespace MyInvoice\Service\DocumentList;

use InvalidArgumentException;
use MyInvoice\Http\IsoDate;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;
use MyInvoice\Service\Accounting\Dimension\DimensionFilterQuery;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DocumentListQuery
{
    public const ISSUED = 'issued';
    public const PURCHASE = 'purchase';
    public const CASH = 'cash';
    public const INTERNAL = 'internal';
    public const BANK = 'bank';
    public const JOURNAL = 'journal';
    public const JOURNAL_ENTRY_AMOUNT =
        "(SELECT COALESCE(SUM(jel.signed_amount), 0) FROM journal_entry_lines jel
            WHERE jel.entry_id = je.id AND jel.side = 'debit')";
    public const JOURNAL_DOCUMENT_NUMBER =
        "COALESCE(je.document_no,
            (SELECT i.varsymbol FROM invoices i WHERE je.source_type = 'invoice' AND i.id = je.source_id AND i.supplier_id = je.supplier_id),
            (SELECT pi.vendor_invoice_number FROM purchase_invoices pi WHERE je.source_type = 'purchase_invoice' AND pi.id = je.source_id AND pi.supplier_id = je.supplier_id),
            (SELECT pi.varsymbol FROM purchase_invoices pi WHERE je.source_type = 'purchase_invoice' AND pi.id = je.source_id AND pi.supplier_id = je.supplier_id))";
    public const MAX_SELECTION = 200;
    public const MAX_FILTER_LENGTH = 3600;

    /** @var array<string, array<string, array{string, 'text'|'date'|'decimal'}>> */
    private const FIELDS = [
        self::ISSUED => [
            'number' => ['i.varsymbol', 'text'], 'partner' => ['c.company_name', 'text'],
            'kind' => ['i.invoice_type', 'text'], 'status' => ['i.status', 'text'],
            'issued' => ['i.issue_date', 'date'], 'tax' => ['i.effective_tax_date', 'date'], 'due' => ['i.due_date', 'date'],
            'amount' => ['i.total_with_vat', 'decimal'], 'base' => ['i.total_without_vat', 'decimal'],
            'vat' => ['i.total_vat', 'decimal'], 'payable' => ['i.amount_to_pay', 'decimal'], 'paid' => ['i.paid_total', 'decimal'],
            'currency' => ['cur.code', 'text'], 'variable_symbol' => ['i.payment_variable_symbol', 'text'],
            'description' => ['i.invoice_description', 'text'],
        ],
        self::PURCHASE => [
            'number' => ['pi.varsymbol', 'text'], 'vendor_number' => ['pi.vendor_invoice_number', 'text'],
            'partner' => ['c.company_name', 'text'], 'kind' => ['pi.document_kind', 'text'], 'status' => ['pi.status', 'text'],
            'issued' => ['pi.issue_date', 'date'], 'tax' => ['pi.list_tax_date', 'date'], 'due' => ['pi.due_date', 'date'],
            'received' => ['pi.received_at', 'date'], 'amount' => ['pi.total_with_vat', 'decimal'],
            'base' => ['pi.total_without_vat', 'decimal'], 'vat' => ['pi.total_vat', 'decimal'],
            'payable' => ['pi.amount_to_pay', 'decimal'], 'currency' => ['cur.code', 'text'],
            'variable_symbol' => ['pi.payment_variable_symbol', 'text'],
        ],
        self::CASH => [
            'number' => ['cd.doc_number', 'text'], 'partner' => ['cd.partner_name', 'text'],
            'kind' => ['cd.doc_type', 'text'], 'status' => ['cd.status', 'text'],
            'issued' => ['cd.issue_date', 'date'], 'tax' => ['cd.tax_date', 'date'],
            'description' => ['cd.description', 'text'], 'amount' => ['cd.list_signed_amount', 'decimal'],
        ],
        self::INTERNAL => [
            'number' => ['d.document_no', 'text'], 'partner' => ['d.partner_name', 'text'],
            'kind' => ['d.kind', 'text'], 'status' => ['d.status', 'text'],
            'issued' => ['d.document_date', 'date'], 'entry_date' => ['d.entry_date', 'date'],
            'description' => ['d.title', 'text'], 'amount' => ['d.amount', 'decimal'],
        ],
        self::BANK => [
            'partner' => ['bt.counterparty_name', 'text'], 'status' => ['bt.match_status', 'text'],
            'booked' => ['bt.posted_at', 'date'], 'amount' => ['bt.amount', 'decimal'],
            'currency' => ["COALESCE(bt.currency, bs.currency, 'CZK')", 'text'],
            'variable_symbol' => ['bt.variable_symbol', 'text'], 'description' => ['bt.description', 'text'],
        ],
        self::JOURNAL => [
            'number' => [self::JOURNAL_DOCUMENT_NUMBER, 'text'],
            'description' => ['je.description', 'text'],
            'entry_date' => ['je.entry_date', 'date'], 'issued' => ['je.document_date', 'date'],
            'journal_amount' => [self::JOURNAL_ENTRY_AMOUNT, 'decimal'],
        ],
    ];

    private const COMPARISONS = ['eq' => '=', 'neq' => '<>', 'lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>='];
    private const ID_COLUMNS = [self::ISSUED => 'i.id', self::PURCHASE => 'pi.id', self::CASH => 'cd.id', self::INTERNAL => 'd.id', self::BANK => 'bt.id', self::JOURNAL => 'je.id'];

    /** @param list<int> $selection */
    private function __construct(
        private readonly string $agenda,
        private readonly string $where,
        private readonly array $params,
        public readonly ?string $summaryField,
        public readonly array $selection,
        public readonly ?string $facetField,
        public readonly string $facetSearch,
        private readonly ?DimensionFilter $globalDimension,
    ) {}

    public static function fromRequest(Request $request, string $agenda, ?DimensionService $dimensions): ?self
    {
        $params = $request->getQueryParams();
        $globalDimension = null;
        if (array_key_exists('global_dimension_value_id', $params)) {
            if ($dimensions === null || !RequestAuthorization::allows($request, 'accounting', AccessLevel::READ)
                || RequestAuthorization::isClientType($request)) {
                throw new InvalidArgumentException('Filtr společnosti podle dimenze tu není k dispozici.');
            }
            try {
                $globalDimension = DimensionFilterQuery::parse(
                    $dimensions, SupplierGuard::currentId($request), $params['global_dimension_value_id'], $params['global_dimension_descendants'] ?? null,
                );
            } catch (DimensionException $e) {
                throw new InvalidArgumentException($e->getMessage(), previous: $e);
            }
        }
        return self::parse($params, $agenda, $globalDimension);
    }

    public static function parse(array $params, string $agenda, ?DimensionFilter $globalDimension = null): ?self
    {
        $where = '';
        $bound = [];
        $source = self::parameter($params, 'advanced_filter', self::MAX_FILTER_LENGTH);
        if ($source !== '') {
            try {
                $group = json_decode($source, true, 6, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw self::invalid();
            }
            $required = is_array($group) ? ($group['required'] ?? []) : [];
            if (!is_array($group) || !in_array($group['join'] ?? null, ['and', 'or'], true)
                || !is_array($group['rules'] ?? null) || !array_is_list($group['rules'])
                || !is_array($required) || !array_is_list($required) || count($group['rules']) + count($required) > 8) {
                throw self::invalid();
            }
            [$ruleSql, $ruleParams] = self::groupConditions($agenda, $group['rules'], $group['join']);
            [$requiredSql, $requiredParams] = self::groupConditions($agenda, $required, 'and');
            $where = implode(' AND ', array_filter([$ruleSql, $requiredSql]));
            $bound = [...$ruleParams, ...$requiredParams];
        }
        $summary = self::parameter($params, 'summary_field', 32);
        if ($summary !== '' && (self::FIELDS[$agenda][$summary][1] ?? null) !== 'decimal') throw self::invalid();
        $selection = [];
        $selected = self::parameter($params, 'summary_selection', 4200);
        if ($selected !== '') {
            $ids = explode(',', $selected);
            if ($summary === '' || count($ids) > self::MAX_SELECTION) throw self::invalid();
            foreach ($ids as $id) {
                if (!preg_match('/^[1-9][0-9]{0,17}$/D', $id)) throw self::invalid();
                $selection[] = (int) $id;
            }
            $selection = array_values(array_unique($selection));
        }
        $facet = self::parameter($params, 'filter_options', 32);
        $facetSearch = self::parameter($params, 'filter_option_search', 160);
        if (($facet !== '' && !isset(self::FIELDS[$agenda][$facet])) || ($facetSearch !== '' && $facet === '')) throw self::invalid();
        if ($where === '' && $summary === '' && $facet === '' && $globalDimension === null) return null;
        return new self($agenda, $where, $bound, $summary === '' ? null : $summary, $selection,
            $facet === '' ? null : $facet, $facetSearch, $globalDimension);
    }

    public function predicate(int $supplierId): array
    {
        if ($this->globalDimension === null) return [$this->where, $this->params];
        [$sql, $params] = match ($this->agenda) {
            self::ISSUED => $this->globalDimension->documentSql('i', 'invoice', $supplierId),
            self::PURCHASE => $this->globalDimension->documentSql('pi', 'purchase_invoice', $supplierId),
            self::CASH => $this->globalDimension->documentSql('cd', 'cash_document', $supplierId),
            self::BANK => $this->globalDimension->documentSql('bt', 'bank_transaction', $supplierId),
            self::INTERNAL => $this->internalDocumentDimension($supplierId),
            self::JOURNAL => $this->globalDimension->entrySql('je', $supplierId),
        };
        return [$this->where === '' ? $sql : $this->where . ' AND ' . $sql, [...$this->params, ...$params]];
    }

    private function internalDocumentDimension(int $supplierId): array
    {
        [$sql, $params] = $this->globalDimension->entrySql('filter_entry', $supplierId);
        return ["EXISTS (SELECT 1 FROM journal_entries filter_entry
                         WHERE filter_entry.supplier_id = d.supplier_id AND filter_entry.id = d.journal_entry_id AND $sql)", $params];
    }

    public function idColumn(): string
    {
        return self::ID_COLUMNS[$this->agenda];
    }

    public function summaryExpression(): string
    {
        return self::FIELDS[$this->agenda][$this->summaryField][0];
    }

    public function currencyExpression(): string
    {
        return self::FIELDS[$this->agenda]['currency'][0] ?? "'CZK'";
    }

    public function facetExpression(): string
    {
        return self::FIELDS[$this->agenda][$this->facetField][0];
    }

    public static function likePattern(string $value): string
    {
        return strtr($value, ['=' => '==', '%' => '=%', '_' => '=_']);
    }

    private static function groupConditions(string $agenda, array $rules, string $join): array
    {
        $clauses = [];
        $params = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) throw self::invalid();
            [$clause, $one] = self::condition($agenda, $rule);
            $clauses[] = $clause;
            array_push($params, ...$one);
        }
        return [$clauses === [] ? '' : '(' . implode($join === 'and' ? ' AND ' : ' OR ', $clauses) . ')', $params];
    }

    private static function condition(string $agenda, array $rule): array
    {
        $field = $rule['field'] ?? null;
        $op = $rule['op'] ?? null;
        if (!is_string($field) || !is_string($op) || !isset(self::FIELDS[$agenda][$field])) throw self::invalid();
        [$column, $type] = self::FIELDS[$agenda][$field];
        if (isset($rule['compareField'])) {
            $other = $rule['compareField'];
            if (!is_string($other) || $other === $field || !isset(self::COMPARISONS[$op])
                || (self::FIELDS[$agenda][$other][1] ?? null) !== $type
                || ($type === 'text' && !in_array($op, ['eq', 'neq'], true))) throw self::invalid();
            return [$column . ' ' . self::COMPARISONS[$op] . ' ' . self::FIELDS[$agenda][$other][0], []];
        }
        if ($op === 'empty' || $op === 'not_empty') {
            $empty = $type === 'text' ? "($column IS NULL OR $column = '')" : "$column IS NULL";
            return [$op === 'empty' ? $empty : 'NOT (' . $empty . ')', []];
        }
        if (in_array($op, ['in', 'not_in', 'between'], true)) {
            $values = $rule['values'] ?? null;
            if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > 12) throw self::invalid();
            $values = array_map(static fn (mixed $value): string => self::validateValue($type, $value), $values);
            if ($op === 'between') {
                if (count($values) !== 2 || $type === 'text') throw self::invalid();
                $placeholder = self::placeholder($type);
                return ["$column BETWEEN $placeholder AND $placeholder", $values];
            }
            $marks = implode(',', array_fill(0, count($values), self::placeholder($type)));
            return [$op === 'in' ? "$column IN ($marks)" : "($column NOT IN ($marks) OR $column IS NULL)", $values];
        }
        $value = self::validateValue($type, $rule['value'] ?? null);
        if ($type === 'text' && ($op === 'contains' || $op === 'starts')) {
            return ["$column LIKE ? ESCAPE '='", [($op === 'contains' ? '%' : '') . self::likePattern($value) . '%']];
        }
        if (!isset(self::COMPARISONS[$op]) || ($type === 'text' && !in_array($op, ['eq', 'neq'], true))) throw self::invalid();
        $sql = $column . ' ' . self::COMPARISONS[$op] . ' ' . self::placeholder($type);
        return [$op === 'neq' ? "($sql OR $column IS NULL)" : $sql, [$value]];
    }

    private static function placeholder(string $type): string
    {
        return $type === 'decimal' ? 'CAST(? AS DECIMAL(20,6))' : '?';
    }

    private static function validateValue(string $type, mixed $value): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > 160
            || ($type === 'date' && !IsoDate::isValid($value))
            || ($type === 'decimal' && !preg_match('/^-?[0-9]{1,14}(?:\.[0-9]{1,6})?$/D', $value))) throw self::invalid();
        return $value;
    }

    private static function parameter(array $params, string $key, int $maxLength): string
    {
        $value = $params[$key] ?? '';
        if (!is_string($value) || strlen($value) > $maxLength) throw self::invalid();
        return $value;
    }

    private static function invalid(): InvalidArgumentException
    {
        return new InvalidArgumentException('Pokročilý filtr obsahuje neplatný sloupec, operátor nebo hodnotu.');
    }
}
