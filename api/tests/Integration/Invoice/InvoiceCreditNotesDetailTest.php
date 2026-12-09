<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\GetInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Detail faktury vrací dobropisy, které k ní vznikly (`credit_notes`): číslo, datum,
 * částku a stav, i koncepty a stornované. Jen dobropisy téže firmy.
 */
#[Group('integration')]
final class InvoiceCreditNotesDetailTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private GetInvoiceAction $get;
    private int $supplierId = 0;
    private int $foreignSupplierId = 0;
    private int $currencyId = 0;
    private int $foreignCurrencyId = 0;
    private int $clientId = 0;
    private int $foreignClientId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->get = $container->get(GetInvoiceAction::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $countryId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if (in_array(0, [$sourceSupplierId, $this->userId, $countryId], true)) {
            $this->markTestSkipped('Chybí základní data.');
        }

        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $this->foreignSupplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $this->currencyId = $this->currency($this->supplierId);
        $this->foreignCurrencyId = $this->currency($this->foreignSupplierId);
        $this->clientId = $this->client($this->supplierId, $countryId, $this->currencyId);
        $this->foreignClientId = $this->client($this->foreignSupplierId, $countryId, $this->foreignCurrencyId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testInvoiceWithoutCreditNotesReturnsEmptyList(): void
    {
        $invoice = $this->invoice('invoice', 954);

        self::assertSame([], $this->detail($invoice)['credit_notes']);
    }

    public function testListsCreditNotesWithNumberDateAmountAndStatus(): void
    {
        $invoice = $this->invoice('invoice', 954, varsymbol: 'F-954');
        $second = $this->invoice('credit_note', -820, parent: $invoice, varsymbol: 'D-2', issueDate: '2099-03-02');
        $first = $this->invoice('credit_note', -820, parent: $invoice, varsymbol: 'D-1', status: 'paid', issueDate: '2099-03-01');
        // Interní storno i dobropis jiné faktury mezi dobropisy této faktury nepatří.
        $this->invoice('cancellation', -954, parent: $invoice, varsymbol: null);
        $this->invoice('credit_note', -100, parent: $this->invoice('invoice', 100), varsymbol: 'D-X');

        self::assertSame([
            ['id' => $first, 'varsymbol' => 'D-1', 'status' => 'paid', 'issue_date' => '2099-03-01', 'total_with_vat' => -820, 'currency' => 'CZK'],
            ['id' => $second, 'varsymbol' => 'D-2', 'status' => 'issued', 'issue_date' => '2099-03-02', 'total_with_vat' => -820, 'currency' => 'CZK'],
        ], $this->detail($invoice)['credit_notes']);
    }

    public function testCancelledAndDraftCreditNotesAreListedWithTheirStatus(): void
    {
        $invoice = $this->invoice('invoice', 954);
        $issued = $this->invoice('credit_note', -820, parent: $invoice, varsymbol: 'D-1');
        $cancelled = $this->invoice('credit_note', -820, parent: $invoice, varsymbol: 'D-2', status: 'cancelled');
        $draft = $this->invoice('credit_note', -820, parent: $invoice, varsymbol: null, status: 'draft');

        $rows = $this->detail($invoice)['credit_notes'];

        self::assertSame([$issued, $cancelled, $draft], array_column($rows, 'id'));
        self::assertSame(['issued', 'cancelled', 'draft'], array_column($rows, 'status'));
        self::assertNull($rows[2]['varsymbol']);
    }

    public function testCreditNoteOfAnotherCompanyIsNotListed(): void
    {
        $invoice = $this->invoice('invoice', 954);
        $own = $this->invoice('credit_note', -820, parent: $invoice, varsymbol: 'D-1');
        // Rozpadlá vazba (cizí firma ukazuje na naši fakturu) do detailu nesmí prosáknout.
        $this->invoice('credit_note', -820, parent: $invoice, varsymbol: 'CIZI-1', supplier: $this->foreignSupplierId);

        self::assertSame([$own], array_column($this->detail($invoice)['credit_notes'], 'id'));
    }

    /** @return array<string,mixed> */
    private function detail(int $id): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', "/api/invoices/$id")
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
        $response = ($this->get)($request, new Psr7Response(), ['id' => $id]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function invoice(
        string $type,
        float $gross,
        ?int $parent = null,
        ?string $varsymbol = 'auto',
        string $status = 'issued',
        string $issueDate = '2099-03-01',
        ?int $supplier = null,
    ): int {
        $foreign = $supplier !== null && $supplier !== $this->supplierId;
        $base = round($gross / 1.21, 2);
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, parent_invoice_id, client_id, issue_date, tax_date, due_date,
                 currency_id, status, total_without_vat, total_vat, total_with_vat, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, "2099-03-31", ?, ?, ?, ?, ?, ?)'
        )->execute([
            $supplier ?? $this->supplierId,
            $varsymbol === 'auto' ? bin2hex(random_bytes(6)) : $varsymbol,
            $type, $parent,
            $foreign ? $this->foreignClientId : $this->clientId,
            $issueDate, $issueDate,
            $foreign ? $this->foreignCurrencyId : $this->currencyId,
            $status, $base, round($gross - $base, 2), $gross, $this->userId,
        ]);

        return (int) $pdo->lastInsertId();
    }

    private function currency(int $supplierId): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
             VALUES (?, "CZK", "CZK", "Kč", "Česká koruna", "Czech Koruna", 2, 1, 1)'
        )->execute([$supplierId]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    private function client(int $supplierId, int $countryId, int $currencyId): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Syntetický odběratel", "Testovací 1", "Praha", "11000", ?, "", "cs", ?, 1, 0)'
        )->execute([$supplierId, $countryId, $currencyId]);

        return (int) $this->db->pdo()->lastInsertId();
    }
}
