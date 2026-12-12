<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\DocumentList;

use InvalidArgumentException;
use MyInvoice\Service\DocumentList\DocumentListQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentListQueryTest extends TestCase
{
    public function testGroupedRulesUseOnlyDeclaredFieldsAndBindExactValues(): void
    {
        $query = DocumentListQuery::parse(['advanced_filter' => self::expression([
            ['field' => 'due', 'op' => 'gt', 'compareField' => 'issued'],
            ['field' => 'amount', 'op' => 'between', 'values' => ['0.01', '900719925474.099999']],
            ['field' => 'partner', 'op' => 'contains', 'value' => "20%_= '"],
        ]), 'summary_field' => 'amount', 'summary_selection' => '1,2,2,3'], DocumentListQuery::ISSUED);

        self::assertNotNull($query);
        self::assertSame([
            "(i.due_date > i.issue_date OR i.total_with_vat BETWEEN CAST(? AS DECIMAL(20,6)) AND CAST(? AS DECIMAL(20,6)) OR c.company_name LIKE ? ESCAPE '=')",
            ['0.01', '900719925474.099999', "%20=%=_== '%"],
        ], $query->predicate(11));
        self::assertSame([1, 2, 3], $query->selection);
        self::assertSame('cur.code', $query->currencyExpression());
    }

    public function testQuickCellFilterNarrowsAnExistingOrGroup(): void
    {
        $query = DocumentListQuery::parse(['advanced_filter' => json_encode([
            'join' => 'or',
            'rules' => [
                ['field' => 'due', 'op' => 'eq', 'value' => '2027-01-01'],
                ['field' => 'due', 'op' => 'eq', 'value' => '2027-02-01'],
            ],
            'required' => [['field' => 'partner', 'op' => 'neq', 'value' => 'Partner A']],
        ], JSON_THROW_ON_ERROR)], DocumentListQuery::ISSUED);

        self::assertNotNull($query);
        self::assertSame([
            '(i.due_date = ? OR i.due_date = ?) AND ((c.company_name <> ? OR c.company_name IS NULL))',
            ['2027-01-01', '2027-02-01', 'Partner A'],
        ], $query->predicate(11));
    }

    public function testNoOptInPreservesCurrentQuery(): void
    {
        self::assertNull(DocumentListQuery::parse([], DocumentListQuery::CASH));
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidRouteInputsAreRejected(array $params): void
    {
        $this->expectException(InvalidArgumentException::class);
        DocumentListQuery::parse($params, DocumentListQuery::ISSUED);
    }

    public static function invalidInputs(): iterable
    {
        yield 'příliš dlouhý vstup' => [['advanced_filter' => str_repeat('x', 3601)]];
        yield 'non-scalar' => [['advanced_filter' => ['[]']]];
        yield 'broken JSON' => [['advanced_filter' => '{"broken":']];
        yield 'SQL identifier' => [['advanced_filter' => self::expression([['field' => 'amount) OR 1=1 --', 'op' => 'eq', 'value' => '1']])]];
        yield 'SQL operator' => [['advanced_filter' => self::expression([['field' => 'amount', 'op' => 'OR 1=1', 'value' => '1']])]];
        yield 'forbidden field' => [['advanced_filter' => self::expression([['field' => 'supplier_id', 'op' => 'eq', 'value' => '1']])]];
        yield 'bad compare type' => [['advanced_filter' => self::expression([['field' => 'amount', 'op' => 'eq', 'compareField' => 'due']])]];
        yield 'bad date' => [['advanced_filter' => self::expression([['field' => 'due', 'op' => 'eq', 'value' => '2027-02-29']])]];
        yield 'bad number' => [['advanced_filter' => self::expression([['field' => 'amount', 'op' => 'eq', 'value' => '4e9']])]];
        yield 'too many rules' => [['advanced_filter' => self::expression(array_fill(0, 9, ['field' => 'amount', 'op' => 'eq', 'value' => '13']))]];
        yield 'invalid selected ids' => [['summary_field' => 'amount', 'summary_selection' => '1,2,-3']];
        yield 'enum statistics' => [['summary_field' => 'status']];
        yield 'private facet' => [['filter_options' => 'draft_internal_notes']];
    }

    private static function expression(array $rules): string
    {
        return json_encode(['join' => 'or', 'rules' => $rules], JSON_THROW_ON_ERROR);
    }
}
