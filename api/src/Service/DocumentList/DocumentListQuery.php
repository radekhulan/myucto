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

    private const COMPARISONS = ['eq' => '=', 'neq' => '<>', 'lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>='];
    private const NEGATIONS = ['neq' => 'eq', 'not_in' => 'in', 'not_starts' => 'starts', 'not_contains' => 'contains', 'empty' => 'not_empty'];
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
        private readonly bool $accounting = false,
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
        $query = self::parse($params, $agenda, $globalDimension);
        if ($query?->accounting && (!RequestAuthorization::allows($request, 'accounting', AccessLevel::READ)
            || RequestAuthorization::isClientType($request))) {
            throw new InvalidArgumentException('Filtr podle účtu nebo dimenze vyžaduje oprávnění číst účetnictví.');
        }
        return $query;
    }

    public static function parse(array $params, string $agenda, ?DimensionFilter $globalDimension = null): ?self
    {
        $where = '';
        $bound = [];
        $fields = DocumentListFields::for($agenda);
        $used = [];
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
            $used = array_column([...$group['rules'], ...$required], 'field');
        }
        $summary = self::parameter($params, 'summary_field', 32);
        if ($summary !== '' && ($fields[$summary]['type'] ?? null) !== 'decimal') throw self::invalid();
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
        if (($facet !== '' && !isset($fields[$facet])) || ($facetSearch !== '' && $facet === '')) throw self::invalid();
        if ($where === '' && $summary === '' && $facet === '' && $globalDimension === null) return null;
        return new self($agenda, $where, $bound, $summary === '' ? null : $summary, $selection,
            $facet === '' ? null : $facet, $facetSearch, $globalDimension,
            array_filter([...$used, $facet], static fn (string $field): bool => $fields[$field]['accounting'] ?? false) !== []);
    }

    public function predicate(int $supplierId): array
    {
        $where = self::scoped($this->where, $supplierId);
        if ($this->globalDimension === null) return [$where, $this->params];
        [$sql, $params] = match ($this->agenda) {
            self::ISSUED => $this->globalDimension->documentSql('i', 'invoice', $supplierId),
            self::PURCHASE => $this->globalDimension->documentSql('pi', 'purchase_invoice', $supplierId),
            self::CASH => $this->globalDimension->documentSql('cd', 'cash_document', $supplierId),
            self::BANK => $this->globalDimension->documentSql('bt', 'bank_transaction', $supplierId),
            self::INTERNAL => $this->internalDocumentDimension($supplierId),
            self::JOURNAL => $this->globalDimension->entrySql('je', $supplierId),
        };
        return [$where === '' ? $sql : $where . ' AND ' . $sql, [...$this->params, ...$params]];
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
        return DocumentListFields::for($this->agenda)[$this->summaryField]['sql'];
    }

    public function currencyExpression(): string
    {
        return DocumentListFields::for($this->agenda)['currency']['sql'] ?? "'CZK'";
    }

    /**
     * Nabídka hodnot sloupce z dokladů, které prošly ostatními filtry.
     *
     * @param list<mixed> $parameters parametry `$where`
     * @return array{0:string,1:list<mixed>}
     */
    public function facetSql(int $supplierId, string $from, string $where, array $parameters, int $limit): array
    {
        $field = DocumentListFields::for($this->agenda)[$this->facetField];
        $selects = [];
        $bound = [];
        foreach ($field['sources'] ?? [null] as $source) {
            $column = $source['value'] ?? $field['sql'];
            $selects[] = "SELECT DISTINCT $column AS filter_value FROM "
                . ($source === null
                    ? "$from WHERE $where"
                    : self::scoped($source['from'], $supplierId) . " AND {$source['id']} IN (SELECT {$this->idColumn()} FROM $from WHERE $where)")
                . " AND $column IS NOT NULL" . ($this->facetSearch === '' ? '' : " AND $column LIKE ? ESCAPE '='");
            array_push($bound, ...$parameters);
            if ($this->facetSearch !== '') {
                $bound[] = ($this->facetField === 'dimension' ? '%' : '') . self::likePattern($this->facetSearch) . '%';
            }
        }
        return [implode(' UNION ', $selects) . " ORDER BY filter_value LIMIT $limit", $bound];
    }

    private static function scoped(string $sql, int $supplierId): string
    {
        return str_replace('{supplier}', (string) $supplierId, $sql);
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
        $fields = DocumentListFields::for($agenda);
        $field = $rule['field'] ?? null;
        $op = $rule['op'] ?? null;
        if (!is_string($field) || !is_string($op) || !isset($fields[$field])) throw self::invalid();
        ['sql' => $column, 'type' => $type] = $fields[$field];
        $sources = $fields[$field]['sources'] ?? null;
        if (isset($rule['compareField'])) {
            $other = $rule['compareField'];
            if (!is_string($other) || $other === $field || !isset(self::COMPARISONS[$op]) || $sources !== null
                || ($fields[$other]['type'] ?? null) !== $type || isset($fields[$other]['sources'])
                || ($type === 'text' && !in_array($op, ['eq', 'neq'], true))) throw self::invalid();
            return [$column . ' ' . self::COMPARISONS[$op] . ' ' . $fields[$other]['sql'], []];
        }
        if ($sources === null) return self::comparison($column, $type, $op, $rule);

        $negated = isset(self::NEGATIONS[$op]);
        $matches = [];
        $params = [];
        foreach ($sources as $source) {
            [$sql, $one] = self::comparison($source['value'], $type, self::NEGATIONS[$op] ?? $op, $rule);
            $matches[] = self::ID_COLUMNS[$agenda] . ($negated ? ' NOT IN (' : ' IN (') . "SELECT {$source['id']} FROM {$source['from']} AND $sql)";
            array_push($params, ...$one);
        }
        return ['(' . implode($negated ? ' AND ' : ' OR ', $matches) . ')', $params];
    }

    private static function comparison(string $column, string $type, string $op, array $rule): array
    {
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
        if ($type === 'text' && in_array($op, ['contains', 'starts', 'not_contains', 'not_starts'], true)) {
            $pattern = (str_ends_with($op, 'contains') ? '%' : '') . self::likePattern($value) . '%';
            return [isset(self::NEGATIONS[$op]) ? "($column NOT LIKE ? ESCAPE '=' OR $column IS NULL)" : "$column LIKE ? ESCAPE '='", [$pattern]];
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
