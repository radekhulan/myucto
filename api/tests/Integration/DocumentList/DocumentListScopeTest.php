<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\DocumentList;

use MyInvoice\Action\Accounting\JournalAction;
use MyInvoice\Action\Invoice\ListInvoicesAction;
use MyInvoice\Action\PurchaseInvoice\ListPurchaseInvoicesAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\CashDocumentRepository;
use MyInvoice\Repository\InternalDocumentRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPackageService;
use MyInvoice\Service\Accounting\Reports\JournalListFilterParser;
use MyInvoice\Service\DocumentList\DocumentListQuery;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class DocumentListScopeTest extends TestCase
{
    private const ON = '2089-03-10';
    private const DUE = '2089-03-20';
    private ContainerInterface $container;
    private PDO $db;
    private int $own;
    private int $foreign;
    private int $author;

    protected function setUp(): void
    {
        if (!is_file(Bootstrap::rootDir() . '/cfg.php')) self::markTestSkipped('Test vyžaduje MariaDB.');
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class)->pdo();
        $suppliers = $this->db->query('SELECT id FROM supplier ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
        if (count($suppliers) < 2) self::markTestSkipped('Test vyžaduje dva zkušební subjekty.');
        [$this->own, $this->foreign] = array_map('intval', $suppliers);
        $this->author = (int) $this->db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $this->author);
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) $this->db->rollBack();
    }

    public function testIssuedAndReceivedInvoiceInsightsCoverOffPageRowsWithoutLeakingForeignData(): void
    {
        foreach ([DocumentListQuery::ISSUED, DocumentListQuery::PURCHASE] as $agenda) {
            $ownClient = $this->addClient($this->own, 'Dodavatel Dokladový');
            $foreignClient = $this->addClient($this->foreign, 'Dodavatel Cizí');
            $ownIds = [];
            for ($n = 1; $n <= 8; $n++) {
                $ownIds[] = $this->addInvoice($agenda, $this->own, $ownClient, "$agenda-$n", "$n.01", $n === 8 ? 'EUR' : 'CZK');
            }
            $foreignId = $this->addInvoice($agenda, $this->foreign, $foreignClient, "$agenda-x", '99.01', 'CZK');
            $result = $this->invoices($agenda, [
                'advanced_filter' => self::query('or', [
                    ['field' => 'due', 'op' => 'gt', 'compareField' => 'issued'],
                    ['field' => 'number', 'op' => 'eq', 'value' => 'cokoliv'],
                ]),
                'filter' => ['date_from' => self::ON, 'date_to' => self::ON],
                'summary_field' => 'amount',
                'summary_selection' => implode(',', [$ownIds[0], $ownIds[7], $foreignId]),
                'filter_options' => 'partner',
                'per_page' => 5,
            ]);
            self::assertSame(8, $result['meta']['total']);
            self::assertCount(5, array_merge(...array_column($result['data'], 'invoices')));
            self::assertSame(['Dodavatel Dokladový'], $result['insights']['options']);
            self::assertSame(['CZK', 'EUR'], array_column($result['insights']['filtered'], 'currency'));
            self::assertSame([7, 1], array_column($result['insights']['filtered'], 'count'));
            self::assertSame(['28.07', '8.01'], array_column($result['insights']['filtered'], 'sum'));
            self::assertSame(['1.01', '8.01'], array_column($result['insights']['selected'], 'sum'));
            self::assertSame([1, 1], array_column($result['insights']['selected'], 'count'));
        }
    }

    public function testCashAndInternalDocumentScopesKeepFiltersAndSelectionsAlongsideLegacyRows(): void
    {
        [$ownRegister, $foreignRegister] = [$this->addRegister($this->own), $this->addRegister($this->foreign)];
        $cash = $this->container->get(CashDocumentRepository::class);
        $internal = $this->container->get(InternalDocumentRepository::class);
        $cashId = $this->addCash($this->own, $ownRegister, '12.30');
        $this->addCash($this->own, $ownRegister, '2.30');
        $foreignCashId = $this->addCash($this->foreign, $foreignRegister, '99.99');
        $this->addInternal($this->own, '12.34');
        $this->addInternal($this->own, '2.34');
        $this->addInternal($this->foreign, '99.99');
        $cashQuery = DocumentListQuery::parse([
            'advanced_filter' => self::query('and', [['field' => 'amount', 'op' => 'lte', 'value' => '-10']]),
            'summary_field' => 'amount', 'summary_selection' => "$cashId,$foreignCashId",
        ], DocumentListQuery::CASH);
        $internalQuery = $this->amounts(DocumentListQuery::INTERNAL);

        $legacy = $cash->listDocuments($this->own, ['register_id' => $ownRegister], 30, 0);
        self::assertCount(2, $legacy['items']);
        self::assertArrayNotHasKey('insights', $legacy);

        $entries = $cash->listDocuments($this->own, ['register_id' => $ownRegister, 'document_list_query' => $cashQuery], 1, 0);
        self::assertSame([$cashId], array_column($entries['items'], 'id'));
        self::assertSame(['-12.30'], array_column($entries['insights']['filtered'], 'sum'));
        self::assertSame(['-12.30'], array_column($entries['insights']['selected'], 'sum'));
        $internalScope = ['from' => self::ON, 'to' => self::ON, 'document_list_query' => $internalQuery];
        $entries = $internal->list($this->own, $internalScope, 1, 1);
        self::assertSame(1, $entries['total']);
        self::assertSame(['12.34'], array_column($entries['insights']['filtered'], 'sum'));
        self::assertCount(1, iterator_to_array($internal->exportRows($this->own, $internalScope)));
    }

    public function testGlobalDimensionMatchesDescendantsAndRejectsForeignValues(): void
    {
        $dimensions = $this->container->get(DimensionService::class);
        $type = $dimensions->createType($this->own, ['code' => 'filter-scope', 'name' => 'Filtr kanceláře']);
        $root = $dimensions->createValue($this->own, (int) $type['id'], ['code' => 'R', 'name' => 'Centrála']);
        $child = $dimensions->createValue($this->own, (int) $type['id'], ['code' => 'P', 'name' => 'Pobočka', 'parent_id' => $root['id']]);
        $foreignType = $dimensions->createType($this->foreign, ['code' => 'filter-scope', 'name' => 'Filtr jiné kanceláře']);
        $foreignValue = $dimensions->createValue($this->foreign, (int) $foreignType['id'], ['code' => 'I', 'name' => 'Jiná firma']);
        $client = $this->addClient($this->own, 'Dodavatel pro globální filtr');
        $rootDoc = $this->addInvoice(DocumentListQuery::ISSUED, $this->own, $client, 'SCOPE-R', '2.15', 'CZK');
        $childDoc = $this->addInvoice(DocumentListQuery::ISSUED, $this->own, $client, 'SCOPE-P', '3.64', 'CZK');
        $this->addInvoice(DocumentListQuery::ISSUED, $this->own, $client, 'SCOPE-OUT', '8.99', 'CZK');
        $assign = $this->db->prepare('INSERT INTO document_dimensions
                (supplier_id, doc_type, doc_id, item_no, dimension_type_id, dimension_value_id)
                VALUES (?, "invoice", ?, 0, ?, ?)');
        $assign->execute([$this->own, $rootDoc, $type['id'], $root['id']]);
        $assign->execute([$this->own, $childDoc, $type['id'], $child['id']]);
        $base = ['global_dimension_value_id' => (string) $root['id'], 'summary_field' => 'amount'];
        $both = $this->invoices(DocumentListQuery::ISSUED, $base);
        self::assertSame(['5.79'], array_column($both['insights']['filtered'], 'sum'));
        $one = $this->invoices(DocumentListQuery::ISSUED, $base + ['global_dimension_descendants' => '0']);
        self::assertSame(['2.15'], array_column($one['insights']['filtered'], 'sum'));
        $response = $this->invoiceResponse(DocumentListQuery::ISSUED, [
            'global_dimension_value_id' => (string) $foreignValue['id'], 'summary_field' => 'amount',
        ]);
        self::assertSame(422, $response->getStatusCode());
    }

    public function testJournalUsesLegacySearchAndAdvancedConditionsForSelectionExportFacetsAndSummaries(): void
    {
        $this->db->prepare("UPDATE supplier SET accounting_mode = 'double_entry', accounting_enabled = 1, dimensions_enabled = 1
                             WHERE id IN (?, ?)")->execute([$this->own, $this->foreign]);
        $ownPeriod = $this->addJournalPeriod($this->own);
        $foreignPeriod = $this->addJournalPeriod($this->foreign);
        [$one, $firstLine] = $this->addJournal($this->own, $ownPeriod, 'J-SCOPE-A', self::ON, '100.10');
        [$two] = $this->addJournal($this->own, $ownPeriod, 'J-SCOPE-B', self::DUE, '300.25');
        $this->addJournal($this->own, $ownPeriod, 'J-SCOPE-C', self::DUE, '602.30');
        [$outside] = $this->addJournal($this->foreign, $foreignPeriod, 'J-SCOPE-Z', self::ON, '900.70');
        $dimensions = $this->container->get(DimensionService::class);
        $type = $dimensions->createType($this->own, ['code' => 'journal-scope', 'name' => 'Kancelář']);
        $parent = $dimensions->createValue($this->own, (int) $type['id'], ['code' => 'A', 'name' => 'Firma']);
        $child = $dimensions->createValue($this->own, (int) $type['id'], ['code' => 'B', 'name' => 'Pobočka', 'parent_id' => $parent['id']]);
        $foreignType = $dimensions->createType($this->foreign, ['code' => 'journal-scope', 'name' => 'Mimo firmu']);
        $foreignValue = $dimensions->createValue($this->foreign, (int) $foreignType['id'], ['code' => 'X', 'name' => 'Jinde']);
        $this->db->prepare("INSERT INTO journal_entry_line_dimensions (supplier_id, line_id, dimension_type_id, dimension_value_id)
                            VALUES (?, ?, ?, ?)")->execute([$this->own, $firstLine, $type['id'], $child['id']]);

        $query = [
            'q' => 'J-SCOPE', 'per_page' => '1', 'page' => '2',
            'advanced_filter' => self::query('or', [
                ['field' => 'entry_date', 'op' => 'eq', 'compareField' => 'issued'],
                ['field' => 'journal_amount', 'op' => 'gte', 'value' => '300.25'],
                ['field' => 'number', 'op' => 'starts', 'value' => str_repeat('ž', 75)],
                ['field' => 'description', 'op' => 'contains', 'value' => str_repeat('ě', 75)],
            ]),
            'filter_options' => 'number', 'summary_field' => 'journal_amount',
            'summary_selection' => "$one,$two,$outside",
        ];
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/')
            ->withQueryParams($query)->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->own)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->author, 'role' => 'accountant']);
        $action = $this->container->get(JournalAction::class);
        $response = $action->list($request, new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $content = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(3, $content['total']);
        self::assertSame([$two], array_column($content['items'], 'id'));
        self::assertSame(['1002.65'], array_column($content['insights']['filtered'], 'sum'));
        self::assertSame(['400.35'], array_column($content['insights']['selected'], 'sum'));
        self::assertSame(['J-SCOPE-A', 'J-SCOPE-B', 'J-SCOPE-C'], $content['insights']['options']);
        self::assertSame(3, $action->bulkSelection($request, $this->own, 5)['total']);

        $scoped = $query + ['global_dimension_value_id' => (string) $parent['id']];
        $response = $action->list($request->withQueryParams($scoped), new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $content = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $content['items']);
        self::assertSame(['100.10'], array_column($content['insights']['filtered'], 'sum'));
        self::assertSame([$one], $action->bulkSelection($request->withQueryParams($scoped), $this->own, 5)['ids']);

        $package = JournalDocumentPackageService::queryFrom($scoped + ['line_account_from' => '5', 'line_account_to' => '5']);
        self::assertSame($query['advanced_filter'], $package['advanced_filter']);
        $selection = $this->container->get(JournalListFilterParser::class)->documentList($package, $this->own);
        self::assertSame([$one], array_map('intval', array_column(
            $this->container->get(JournalEntryRepository::class)->forExport($this->own, $selection['filters'], 5), 'id'
        )));

        $response = $action->list($request->withQueryParams($query + ['global_dimension_value_id' => (string) $foreignValue['id']]), new Response());
        self::assertSame(404, $response->getStatusCode());
    }

    private function addJournalPeriod(int $supplierId): int
    {
        $this->db->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on)
                            VALUES (?, 2089, '2089-01-01', '2089-12-31')")->execute([$supplierId]);
        $period = (int) $this->db->lastInsertId();
        $this->db->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, account_type, name)
                            VALUES (?, '599.994', 'expense', 'Zkušební náklad'), (?, '399.994', 'liability', 'Zkušební závazek')")
            ->execute([$supplierId, $supplierId]);
        return $period;
    }

    private function addJournal(int $supplierId, int $periodId, string $number, string $documentDate, string $amount): array
    {
        $this->db->prepare("INSERT INTO journal_entries (supplier_id, period_id, document_date, entry_date, document_no, description, posted_at, posted_by)
                            VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)")->execute([$supplierId, $periodId, $documentDate, self::ON, $number, 'Rozpis ' . $number, $this->author]);
        $entryId = (int) $this->db->lastInsertId();
        $stmt = $this->db->prepare("INSERT INTO journal_entry_lines (supplier_id, entry_id, account_id, line_no, side, amount)
                                  SELECT supplier_id, ?, id, ?, ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?");
        $stmt->execute([$entryId, 1, 'debit', $amount, $supplierId, '599.994']);
        $firstLine = (int) $this->db->lastInsertId();
        $stmt->execute([$entryId, 2, 'credit', $amount, $supplierId, '399.994']);
        return [$entryId, $firstLine];
    }

    private function invoices(string $agenda, array $query): array
    {
        $response = $this->invoiceResponse($agenda, $query);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function invoiceResponse(string $agenda, array $query): Response
    {
        $action = $this->container->get($agenda === DocumentListQuery::ISSUED ? ListInvoicesAction::class : ListPurchaseInvoicesAction::class);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/')
            ->withQueryParams($query)->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->own)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->author, 'role' => 'accountant']);
        return $action($request, new Response());
    }

    private function addClient(int $supplierId, string $name): int
    {
        $this->db->prepare('INSERT INTO clients
            (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor)
            SELECT id, ?, "Fiktivní 1", "Praha", "11000", country_id, "fixture@example.invalid", "cs", default_currency_id, 1, 1
              FROM supplier WHERE id = ?')->execute([$name, $supplierId]);
        return (int) $this->db->lastInsertId();
    }

    private function addInvoice(string $agenda, int $supplierId, int $clientId, string $number, string $amount, string $currency): int
    {
        $currencyQuery = $this->db->prepare('SELECT id FROM currencies WHERE supplier_id = ? AND code = ?');
        $currencyQuery->execute([$supplierId, $currency]);
        $currencyId = (int) $currencyQuery->fetchColumn();
        self::assertGreaterThan(0, $currencyId);
        if ($agenda === DocumentListQuery::ISSUED) {
            $this->db->prepare('INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date,
                 currency_id, exchange_rate, reverse_charge, total_without_vat, total_vat, total_with_vat,
                 status, vat_classification_code, created_by)
                 VALUES (?, ?, "invoice", ?, ?, ?, ?, ?, 1, 0, ?, 0, ?, "issued", "1", ?)')
                ->execute([$supplierId, $number, $clientId, self::ON, self::ON, self::DUE, $currencyId, $amount, $amount, $this->author]);
        } else {
            $this->db->prepare('INSERT INTO purchase_invoices
                (supplier_id, vendor_id, varsymbol, vendor_invoice_number, document_kind,
                 issue_date, tax_date, due_date, received_at, currency_id, exchange_rate, reverse_charge,
                 vendor_snapshot, total_without_vat, total_vat, total_with_vat, status,
                 vat_classification_code, vat_deduction, created_by)
                 VALUES (?, ?, ?, ?, "invoice", ?, ?, ?, ?, ?, 1, 0, "{}", ?, 0, ?, "received", "40", "full", ?)')
                ->execute([$supplierId, $clientId, $number, $number, self::ON, self::ON, self::DUE, self::ON,
                    $currencyId, $amount, $amount, $this->author]);
        }
        return (int) $this->db->lastInsertId();
    }

    private function addRegister(int $supplierId): int
    {
        $this->db->prepare('INSERT INTO cash_registers (supplier_id, name, currency_code, account_code, is_default)
            VALUES (?, "Test souhrnu", "CZK", "211.994", 0)')->execute([$supplierId]);
        return (int) $this->db->lastInsertId();
    }

    private function addCash(int $supplierId, int $register, string $amount): int
    {
        $this->db->prepare('INSERT INTO cash_documents
                (supplier_id, register_id, doc_type, purpose, issue_date, description, vat_mode, total_amount, currency_code, status, created_by)
            VALUES (?, ?, "out", "other", ?, "Test souhrnu", "none", ?, "CZK", "draft", ?)')
            ->execute([$supplierId, $register, self::ON, $amount, $this->author]);
        return (int) $this->db->lastInsertId();
    }

    private function addInternal(int $supplierId, string $amount): void
    {
        $this->db->prepare('INSERT INTO internal_documents (supplier_id, title, document_date, entry_date, amount, created_by)
            VALUES (?, "Test souhrnu", ?, ?, ?, ?)')->execute([$supplierId, self::ON, self::ON, $amount, $this->author]);
    }

    private function amounts(string $agenda, array $ids = []): DocumentListQuery
    {
        return DocumentListQuery::parse([
            'advanced_filter' => self::query('and', [['field' => 'amount', 'op' => 'gte', 'value' => '10']]),
            'summary_field' => 'amount', 'summary_selection' => implode(',', $ids),
        ], $agenda);
    }

    private static function query(string $join, array $rules): string
    {
        return json_encode(['join' => $join, 'rules' => $rules], JSON_THROW_ON_ERROR);
    }
}
