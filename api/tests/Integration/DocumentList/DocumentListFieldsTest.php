<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\DocumentList;

use InvalidArgumentException;
use MyInvoice\Bootstrap;
use MyInvoice\Http\InvoiceListFilters;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\BankPostingSuggestionRepository;
use MyInvoice\Repository\CashDocumentRepository;
use MyInvoice\Repository\InternalDocumentRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\DocumentList\DocumentListFields;
use MyInvoice\Service\DocumentList\DocumentListQuery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Účet MD a Dal, dimenze, směr pohybu a další sloupce Pokročilých filtrů ve všech agendách. */
#[Group('integration')]
final class DocumentListFieldsTest extends TestCase
{
    private const ON = '2089-03-10';
    private const AGENDAS = [DocumentListQuery::ISSUED, DocumentListQuery::PURCHASE, DocumentListQuery::CASH,
        DocumentListQuery::INTERNAL, DocumentListQuery::BANK, DocumentListQuery::JOURNAL];

    private ContainerInterface $container;
    private PDO $db;
    private int $own;
    private int $foreign;
    private int $author;
    /** @var array<int, int> */
    private array $periods = [];

    protected function setUp(): void
    {
        if (!is_file(Bootstrap::rootDir() . '/cfg.php')) self::markTestSkipped('Test vyžaduje MariaDB.');
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class)->pdo();
        $suppliers = $this->db->query('SELECT id FROM supplier ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
        if (count($suppliers) < 2) self::markTestSkipped('Test vyžaduje dva zkušební subjekty.');
        [$this->own, $this->foreign] = array_map('intval', $suppliers);
        $this->author = (int) $this->db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->db->beginTransaction();
        $this->db->prepare("UPDATE supplier SET accounting_mode = 'double_entry', accounting_enabled = 1, dimensions_enabled = 1
                             WHERE id IN (?, ?)")->execute([$this->own, $this->foreign]);
        foreach ([$this->own, $this->foreign] as $supplier) {
            $this->periods[$supplier] = $this->insert('accounting_periods', ['supplier_id' => $supplier, 'fiscal_year' => 2089,
                'starts_on' => '2089-01-01', 'ends_on' => '2089-12-31']);
            foreach (['518.991' => 'expense', '518.992' => 'expense', '321.991' => 'liability'] as $code => $type) {
                $this->insert('chart_of_accounts', ['supplier_id' => $supplier, 'account_code' => $code, 'account_type' => $type, 'name' => "Účet $code"]);
            }
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) $this->db->rollBack();
    }

    /** @return iterable<string, array{string}> */
    public static function agendas(): iterable
    {
        foreach (self::AGENDAS as $agenda) yield $agenda => [$agenda];
    }

    /** @return iterable<string, array{string}> */
    public static function documentAgendas(): iterable
    {
        foreach (self::agendas() as $agenda => $case) {
            if ($agenda !== DocumentListQuery::JOURNAL) yield $agenda => $case;
        }
    }

    #[DataProvider('agendas')]
    public function testAccountFilterFollowsValidPosting(string $agenda): void
    {
        $first = $this->document($agenda, $this->own, 'A', '518.991');
        $second = $this->document($agenda, $this->own, 'B', '518.992');
        $plain = $agenda === DocumentListQuery::JOURNAL ? null : $this->document($agenda, $this->own, 'C', null);
        $this->document($agenda, $this->foreign, 'X', '518.991');
        $all = array_values(array_filter([$first, $second, $plain]));
        $unposted = array_values(array_filter([$plain]));

        self::assertSame([$first, $second], $this->ids($agenda, ['field' => 'debit_account', 'op' => 'starts', 'value' => '518.99']));
        self::assertSame([$first], $this->ids($agenda, ['field' => 'debit_account', 'op' => 'eq', 'value' => '518.991']));
        self::assertSame(array_values(array_diff($all, [$first])), $this->ids($agenda, ['field' => 'debit_account', 'op' => 'neq', 'value' => '518.991']));
        self::assertSame($unposted, $this->ids($agenda, ['field' => 'debit_account', 'op' => 'not_starts', 'value' => '518.99']));
        self::assertSame($unposted, $this->ids($agenda, ['field' => 'debit_account', 'op' => 'empty']));
        self::assertSame([], $this->ids($agenda, ['field' => 'debit_account', 'op' => 'starts', 'value' => '321']));
        self::assertSame([$first, $second], $this->ids($agenda, ['field' => 'credit_account', 'op' => 'in', 'values' => ['321.991', '379']]));
        self::assertSame([$second], $this->ids($agenda, ['field' => 'debit_account', 'op' => 'not_empty'],
            ['field' => 'debit_account', 'op' => 'not_in', 'values' => ['518.991']]));
        self::assertSame(['518.991', '518.992'], $this->options($agenda, 'debit_account', '518.99'));
    }

    #[DataProvider('documentAgendas')]
    public function testReversedPostingNoLongerCountsForDocuments(string $agenda): void
    {
        $id = $this->document($agenda, $this->own, 'A', '518.991');
        $reversal = $this->entry($this->own, 'STORNO', '518.992', 'manual', null);
        $this->db->prepare("UPDATE journal_entries SET reversed_by = ? WHERE supplier_id = ? AND document_no = 'Z-A'")->execute([$reversal, $this->own]);

        self::assertSame([], $this->ids($agenda, ['field' => 'debit_account', 'op' => 'eq', 'value' => '518.991']));
        self::assertSame([$id], $this->ids($agenda, ['field' => 'debit_account', 'op' => 'empty']));
    }

    #[DataProvider('agendas')]
    public function testDimensionFilterFindsAssignedSplitAndMissingValues(string $agenda): void
    {
        $header = $this->document($agenda, $this->own, 'A', '518.991');
        $split = $this->document($agenda, $this->own, 'B', '518.991');
        $none = $this->document($agenda, $this->own, 'C', '518.991');
        $type = $this->insert('dimension_types', ['supplier_id' => $this->own, 'code' => 'fld', 'name' => 'Pobočka', 'kind' => 'custom']);
        $value = fn (string $code, string $name): int => $this->insert('dimension_values',
            ['supplier_id' => $this->own, 'type_id' => $type, 'code' => $code, 'name' => $name]);
        [$prague, $brno] = [$value('P1', 'Praha'), $value('B1', 'Brno')];
        $this->assign($agenda, $header, 'A', $type, $prague, null);
        $this->assign($agenda, $split, 'B', $type, $prague, '0.6');
        $this->assign($agenda, $split, 'B', $type, $brno, '0.4');

        self::assertSame([$header, $split], $this->ids($agenda, ['field' => 'dimension', 'op' => 'contains', 'value' => 'Praha']));
        self::assertSame([$split], $this->ids($agenda, ['field' => 'dimension', 'op' => 'eq', 'value' => 'Pobočka: B1 Brno']));
        self::assertSame([$header, $none], $this->ids($agenda, ['field' => 'dimension', 'op' => 'not_contains', 'value' => 'Brno']));
        self::assertSame([$none], $this->ids($agenda, ['field' => 'dimension', 'op' => 'empty']));
        self::assertSame(['Pobočka: B1 Brno', 'Pobočka: P1 Praha'], $this->options($agenda, 'dimension'));
        self::assertSame(['Pobočka: P1 Praha'], $this->options($agenda, 'dimension', 'Praha'));
    }

    /** Každé pole musí projít skutečným dotazem seznamu, nabídkou hodnot i souhrnem a negace doplnit výsledek do celku. */
    #[DataProvider('agendas')]
    public function testEveryFieldRunsInTheRealList(string $agenda): void
    {
        $ids = [$this->document($agenda, $this->own, 'A', '518.991'), $this->document($agenda, $this->own, 'B', '518.992')];
        $values = ['text' => 'A', 'date' => self::ON, 'decimal' => '100'];
        foreach (DocumentListFields::for($agenda) as $name => $field) {
            foreach ([['eq', 'neq'], ['empty', 'not_empty'], ...($field['type'] === 'text' ? [['contains', 'not_contains']] : [])] as [$op, $negation]) {
                $rule = ['field' => $name, 'op' => $op, 'value' => $values[$field['type']]];
                $matched = $this->ids($agenda, $rule);
                $rest = $this->ids($agenda, ['op' => $negation] + $rule);
                self::assertSame([], array_intersect($matched, $rest), "$agenda.$name $op");
                $union = [...$matched, ...$rest];
                sort($union);
                self::assertSame($ids, $union, "$agenda.$name $op");
            }
            $this->options($agenda, $name, 'A');
            if ($field['type'] === 'decimal') {
                $insights = $this->read($agenda, ['summary_field' => $name])['insights'] ?? [];
                self::assertSame([2], array_column($insights['filtered'], 'count'), "$agenda.$name");
            }
        }
    }

    public function testBankDirectionAndJournalPartner(): void
    {
        $out = $this->document(DocumentListQuery::BANK, $this->own, 'A', null);
        $in = $this->document(DocumentListQuery::BANK, $this->own, 'B', null, '250.00');
        self::assertSame([$in], $this->ids(DocumentListQuery::BANK, ['field' => 'direction', 'op' => 'eq', 'value' => 'in']));
        self::assertSame([$out], $this->ids(DocumentListQuery::BANK, ['field' => 'direction', 'op' => 'eq', 'value' => 'out']));

        $invoice = $this->document(DocumentListQuery::PURCHASE, $this->own, 'P', '518.991');
        $entry = (int) $this->db->query("SELECT id FROM journal_entries WHERE source_type = 'purchase_invoice' AND source_id = $invoice")->fetchColumn();
        $rows = $this->read(DocumentListQuery::JOURNAL, ['advanced_filter' => self::rules(
            ['field' => 'partner', 'op' => 'eq', 'value' => 'Partner P'], ['field' => 'due', 'op' => 'eq', 'value' => self::ON],
        )])['items'];
        self::assertSame([$entry], array_column($rows, 'id'));
        self::assertSame('Partner P', $rows[0]['partner_name']);
    }

    public function testAccountingFieldsNeedAccountingPermission(): void
    {
        $request = fn (array $query, string $role) => (new ServerRequestFactory())->createServerRequest('GET', '/')->withQueryParams($query)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->own)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->author, 'role' => $role]);
        foreach (['debit_account', 'credit_account', 'dimension'] as $field) {
            foreach ([['advanced_filter' => self::rules(['field' => $field, 'op' => 'empty'])], ['filter_options' => $field],
                ['advanced_filter' => json_encode(['join' => 'and', 'rules' => [], 'required' => [['field' => $field, 'op' => 'empty']]], JSON_THROW_ON_ERROR)]] as $query) {
                self::assertIsArray(InvoiceListFilters::issued($request($query, 'accountant')), $field);
                self::assertIsString(InvoiceListFilters::issued($request($query, 'client')), $field);
                self::assertIsString(InvoiceListFilters::purchase($request($query, 'client')), $field);
            }
        }
        self::assertIsArray(InvoiceListFilters::issued($request(['filter_options' => 'partner'], 'client')));
    }

    public function testRelatedFieldsCannotBeComparedWithAnotherColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DocumentListQuery::parse(['advanced_filter' => self::rules(['field' => 'number', 'op' => 'eq', 'compareField' => 'debit_account'])], DocumentListQuery::ISSUED);
    }

    private function document(string $agenda, int $supplier, string $mark, ?string $debit, string $amount = '-100.00'): int
    {
        $partner = fn (): int => $this->insert('clients', ['supplier_id' => $supplier, 'company_name' => "Partner $mark", 'street' => 'Fiktivní 1', 'city' => 'Praha',
            'zip' => '11000', 'country_id' => (int) $this->db->query("SELECT country_id FROM supplier WHERE id = $supplier")->fetchColumn(),
            'main_email' => 'fixture@example.invalid', 'language' => 'cs', 'currency_default_id' => $this->currency($supplier), 'is_customer' => 1, 'is_vendor' => 1]);
        $amounts = ['total_without_vat' => 100, 'total_vat' => 0, 'total_with_vat' => 100, 'created_by' => $this->author];
        $dates = ['issue_date' => self::ON, 'tax_date' => self::ON, 'due_date' => self::ON];
        [$source, $id] = match ($agenda) {
            DocumentListQuery::ISSUED => ['invoice', $this->insert('invoices', ['supplier_id' => $supplier, 'client_id' => $partner(), 'varsymbol' => "FV$mark",
                'invoice_type' => 'invoice', 'currency_id' => $this->currency($supplier), 'exchange_rate' => 1, 'status' => 'issued'] + $dates + $amounts)],
            DocumentListQuery::PURCHASE => ['purchase_invoice', $this->insert('purchase_invoices', ['supplier_id' => $supplier, 'vendor_id' => $partner(),
                'varsymbol' => "FP$mark", 'vendor_invoice_number' => "D$mark", 'document_kind' => 'invoice', 'received_at' => self::ON,
                'currency_id' => $this->currency($supplier), 'vendor_snapshot' => '{}', 'status' => 'received', 'vat_deduction' => 'full'] + $dates + $amounts)],
            DocumentListQuery::CASH => ['cash', $this->insert('cash_documents', ['supplier_id' => $supplier, 'register_id' => $this->register($supplier),
                'doc_type' => 'out', 'purpose' => 'other', 'doc_number' => "PD$mark", 'issue_date' => self::ON, 'description' => 'Zkouška', 'vat_mode' => 'none',
                'total_amount' => 100, 'currency_code' => 'CZK', 'status' => $debit === null ? 'draft' : 'posted', 'created_by' => $this->author])],
            DocumentListQuery::INTERNAL => ['manual', $this->insert('internal_documents', ['supplier_id' => $supplier, 'title' => "Doklad $mark",
                'document_date' => self::ON, 'entry_date' => self::ON, 'amount' => 100, 'status' => $debit === null ? 'draft' : 'posted', 'created_by' => $this->author])],
            DocumentListQuery::BANK => ['bank', $this->insert('bank_transactions', ['statement_id' => $this->statement($supplier), 'posted_at' => self::ON,
                'amount' => $amount, 'currency' => 'CZK', 'counterparty_name' => "Partner $mark", 'import_fingerprint' => hash('sha256', "$supplier-$mark-" . uniqid('', true))])],
            DocumentListQuery::JOURNAL => ['manual', null],
        };
        if ($debit === null) return (int) $id;
        $entry = $this->entry($supplier, "Z-$mark", $debit, $source, $agenda === DocumentListQuery::INTERNAL ? null : $id);
        if ($agenda === DocumentListQuery::INTERNAL) {
            $this->db->prepare('UPDATE internal_documents SET journal_entry_id = ? WHERE id = ?')->execute([$entry, $id]);
        }
        return (int) ($id ?? $entry);
    }

    private function entry(int $supplier, string $number, string $debit, string $sourceType, ?int $sourceId): int
    {
        $entry = $this->insert('journal_entries', ['supplier_id' => $supplier, 'period_id' => $this->periods[$supplier], 'entry_date' => self::ON,
            'document_no' => $number, 'source_type' => $sourceType, 'source_id' => $sourceId, 'posted_at' => '2089-03-11 10:00:00', 'posted_by' => $this->author]);
        foreach ([[1, 'debit', $debit], [2, 'credit', '321.991']] as [$line, $side, $code]) {
            $this->db->prepare('INSERT INTO journal_entry_lines (supplier_id, entry_id, account_id, line_no, side, amount)
                SELECT supplier_id, ?, id, ?, ?, 100 FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?')
                ->execute([$entry, $line, $side, $supplier, $code]);
        }
        return $entry;
    }

    private function assign(string $agenda, int $id, string $mark, int $type, int $value, ?string $share): void
    {
        $row = ['supplier_id' => $this->own, 'dimension_type_id' => $type, 'dimension_value_id' => $value] + ($share === null ? [] : ['share' => $share]);
        $docType = [DocumentListQuery::ISSUED => 'invoice', DocumentListQuery::PURCHASE => 'purchase_invoice',
            DocumentListQuery::CASH => 'cash_document', DocumentListQuery::BANK => 'bank_transaction'][$agenda] ?? null;
        if ($docType !== null) {
            $this->insert($share === null ? 'document_dimensions' : 'document_dimension_splits', $row + ['doc_type' => $docType, 'doc_id' => $id, 'item_no' => 1]);
            return;
        }
        $line = (int) $this->db->query("SELECT l.id FROM journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id
            WHERE e.supplier_id = {$this->own} AND e.document_no = 'Z-$mark' AND l.side = 'debit'")->fetchColumn();
        $this->insert($share === null ? 'journal_entry_line_dimensions' : 'journal_entry_line_dimension_splits', $row + ['line_id' => $line]);
    }

    /** @return list<int> */
    private function ids(string $agenda, array ...$rules): array
    {
        $result = $this->read($agenda, ['advanced_filter' => self::rules(...$rules)]);
        $rows = isset($result['data']) ? array_merge([], ...array_map(static fn (array $group): array => $group['invoices'], $result['data'])) : $result['items'];
        $ids = array_map(static fn (array $row): int => (int) ($row['transaction']['id'] ?? $row['id']), $rows);
        sort($ids);
        return $ids;
    }

    /** @return list<string> */
    private function options(string $agenda, string $field, string $search = ''): array
    {
        return $this->read($agenda, ['filter_options' => $field, 'filter_option_search' => $search])['insights']['options'];
    }

    private function read(string $agenda, array $params): array
    {
        $query = DocumentListQuery::parse($params, $agenda);
        $scope = ['supplier_id' => $this->own, 'date_from' => self::ON, 'date_to' => self::ON, 'document_list_query' => $query];
        return match ($agenda) {
            DocumentListQuery::ISSUED => $this->container->get(InvoiceRepository::class)->listGroupedByMonth($scope, 1, 50),
            DocumentListQuery::PURCHASE => $this->container->get(PurchaseInvoiceRepository::class)->listGroupedByMonth($scope, 1, 50),
            DocumentListQuery::CASH => $this->container->get(CashDocumentRepository::class)
                ->listDocuments($this->own, ['from' => self::ON, 'to' => self::ON, 'document_list_query' => $query], 50, 0),
            DocumentListQuery::INTERNAL => $this->container->get(InternalDocumentRepository::class)
                ->list($this->own, ['from' => self::ON, 'to' => self::ON, 'document_list_query' => $query], 1, 50),
            DocumentListQuery::BANK => $this->container->get(BankPostingSuggestionRepository::class)
                ->paginateUnposted($this->own, 50, 0, ['scope' => 'all', 'year' => 2089, 'document_list_query' => $query]),
            DocumentListQuery::JOURNAL => $this->container->get(JournalEntryRepository::class)
                ->paginate($this->own, ['date_from' => self::ON, 'date_to' => self::ON, 'document_list' => $query], 50, 0),
        };
    }

    private static function rules(array ...$rules): string
    {
        return json_encode(['join' => 'and', 'rules' => $rules], JSON_THROW_ON_ERROR);
    }

    private function currency(int $supplier): int
    {
        return (int) $this->db->query("SELECT id FROM currencies WHERE supplier_id = $supplier AND code = 'CZK' LIMIT 1")->fetchColumn();
    }

    private function register(int $supplier): int
    {
        return $this->insert('cash_registers', ['supplier_id' => $supplier, 'name' => 'Zkušební ' . uniqid(), 'currency_code' => 'CZK',
            'account_code' => '211.' . random_int(100, 999), 'is_default' => 0]);
    }

    private function statement(int $supplier): int
    {
        return $this->insert('bank_statements', ['supplier_id' => $supplier, 'source' => 'gpc', 'file_name' => 'zkouska.gpc',
            'file_hash' => hash('sha256', uniqid('', true)), 'account_number' => '1000000005', 'bank_code' => '0100', 'currency' => 'CZK',
            'statement_number' => '1', 'statement_date' => self::ON, 'prev_balance' => 0, 'curr_balance' => 0, 'transaction_count' => 1]);
    }

    private function insert(string $table, array $row): int
    {
        $this->db->prepare(sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', array_keys($row)), implode(', ', array_fill(0, count($row), '?'))))
            ->execute(array_values($row));
        return (int) $this->db->lastInsertId();
    }
}
