<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\IssueInvoiceAction;
use MyInvoice\Action\Invoice\UnmarkPaidAction;
use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Forma úhrady, kterou firma inkasuje už prodejem (`supplier.paid_on_issue_methods`):
 * faktura je vystavením uhrazená. Bez nastavení se nic nemění a aktivní EET nejde obejít.
 */
#[Group('integration')]
final class PaidOnIssueTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private int $supplierId = 0;
    private int $clientId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $pdo = $this->db->pdo();
        $source = (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->currencyId = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $this->vatRateId = (int) $pdo->query(
            'SELECT id FROM vat_rates WHERE rate_percent = 21 AND is_reverse_charge = 0 ORDER BY valid_from DESC LIMIT 1'
        )->fetchColumn();
        $country = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        self::assertGreaterThan(0, min($source, $this->userId, $this->currencyId, $this->vatRateId, $country));

        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare("UPDATE supplier SET stock_enabled = 0, accounting_mode = 'tax_evidence' WHERE id = ?")->execute([$this->supplierId]);
        $this->setVatPayerAt($pdo, $this->supplierId, '1900-01-01', true);
        $pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, currency_default_id, main_email, language, is_customer, is_vendor)
             VALUES (?, "Syntetický odběratel s.r.o.", "Testovací 1", "Praha", "11000", ?, ?, "", "cs", 1, 0)'
        )->execute([$this->supplierId, $country, $this->currencyId]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->db) || $this->supplierId === 0) {
            return;
        }
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        foreach ([
            'DELETE FROM invoice_payments WHERE supplier_id = ?',
            'DELETE ii FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE i.supplier_id = ?',
            'DELETE FROM invoices WHERE supplier_id = ?',
            'DELETE FROM invoice_counters WHERE supplier_id = ?',
            'DELETE FROM eet_settings WHERE supplier_id = ?',
            'DELETE FROM clients WHERE supplier_id = ?',
            'DELETE FROM supplier WHERE id = ?',
        ] as $sql) {
            $this->pdo->prepare($sql)->execute([$this->supplierId]);
        }
        $this->db->close();
    }

    public function testWithoutSettingInvoiceStaysUnpaid(): void
    {
        self::assertSame([], $this->setting());

        self::assertSame('issued', $this->issue('card')['status']);
    }

    public function testSelectedMethodIsPaidOnIssueWithIssueDate(): void
    {
        $this->enable(['card', 'card_online']);

        $invoice = $this->issue('card_online', issueDate: '2026-11-02');

        self::assertSame('paid', $invoice['status']);
        self::assertSame('2026-11-02', substr((string) $invoice['paid_at'], 0, 10));
        self::assertSame(
            [['paid_on' => '2026-11-02', 'amount' => '121.00', 'source' => 'mark_paid', 'created_by' => $this->userId]],
            $this->payments((int) $invoice['id']),
        );
        self::assertSame('issued', $this->issue('cash')['status'], 'Nezaškrtnutá forma čeká na úhradu.');
        self::assertSame('issued', $this->issue('bank_transfer')['status']);
    }

    /** Automatickou úhradu jde vrátit stejně jako ruční označení. */
    public function testPaymentCanBeReverted(): void
    {
        $this->enable(['card']);
        $id = (int) $this->issue('card')['id'];

        $result = $this->call($this->container->get(UnmarkPaidAction::class), $id);

        self::assertSame(200, $result['status'], json_encode($result['body'], JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('issued', $result['body']['status']);
        self::assertSame([], $this->payments($id));
    }

    /** Úhrada zálohové faktury zakládá daňový doklad, proto se sama neoznačí. */
    public function testProformaStaysUnpaid(): void
    {
        $this->enable(['card']);

        self::assertSame('issued', $this->issue('card', type: 'proforma')['status']);
    }

    /** @return iterable<string,array{0:string,1:string}> */
    public static function eetMethods(): iterable
    {
        yield 'hotovost se eviduje vždy' => ['cash', 'issued'];
        yield 'terminál potřebuje okolnosti platby' => ['card', 'issued'];
        yield 'jiný způsob potřebuje upřesnit' => ['other', 'issued'];
        yield 'zápočet potřebuje upřesnit' => ['offset', 'issued'];
        yield 'platební brána evidenci nepodléhá' => ['card_online', 'paid'];
        yield 'dobírka evidenci nepodléhá' => ['cash_on_delivery', 'paid'];
    }

    #[DataProvider('eetMethods')]
    public function testActiveEetIsNotBypassed(string $method, string $status): void
    {
        $this->enable(['card', 'card_online', 'cash', 'cash_on_delivery', 'offset', 'other']);
        self::assertSame('paid', $this->issue($method)['status'], 'Bez EET platí volba pro všechny formy.');
        $this->pdo->prepare(
            "INSERT INTO eet_settings (supplier_id, enabled, environment, eic, active_from, regime)
             VALUES (?, 1, 'playground', 'CZ00000019', '2000-01-01', 'standard')"
        )->execute([$this->supplierId]);

        $invoice = $this->issue($method);

        self::assertSame($status, $invoice['status']);
        self::assertCount($status === 'paid' ? 1 : 0, $this->payments((int) $invoice['id']));
    }

    public function testSettingRejectsMethodsSettledByBank(): void
    {
        $this->enable(['cash']);
        foreach ([['bank_transfer'], ['direct_debit'], ['card', 'neznámá'], [['card']], 'card'] as $invalid) {
            $response = $this->save($invalid);
            self::assertSame(400, $response->getStatusCode(), json_encode($invalid, JSON_UNESCAPED_UNICODE) ?: '');
        }
        self::assertSame(['cash'], $this->setting());

        $this->enable([]);
        self::assertSame([], $this->setting());
    }

    /** @param list<string> $methods */
    private function enable(array $methods): void
    {
        $response = $this->save($methods);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    private function save(mixed $methods): \Psr\Http\Message\ResponseInterface
    {
        return $this->container->get(SettingsAction::class)->updateSupplier(
            $this->request('PUT', '/api/settings/supplier')->withParsedBody(['paid_on_issue_methods' => $methods]),
            new Psr7Response(),
        );
    }

    /** @return list<string> */
    private function setting(): array
    {
        $response = $this->container->get(SettingsAction::class)
            ->getSupplier($this->request('GET', '/api/settings/supplier'), new Psr7Response());

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['paid_on_issue_methods'];
    }

    /** @return array<string,mixed> vystavená faktura */
    private function issue(string $method, string $type = 'invoice', ?string $issueDate = null): array
    {
        $date = $issueDate ?? date('Y-m-d');
        $this->pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, invoice_type, client_id, issue_date, tax_date, due_date, currency_id, language, status,
                 payment_method, total_without_vat, total_vat, total_with_vat, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, "cs", "draft", ?, 100, 21, 121, ?)'
        )->execute([$this->supplierId, $type, $this->clientId, $date, $type === 'proforma' ? null : $date, $date,
            $this->currencyId, $method, $this->userId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit, unit_price_without_vat,
                 vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, "Testovací plnění", 1, "ks", 100, ?, 21, 100, 21, 121, 0)'
        )->execute([$id, $this->vatRateId]);

        $result = $this->call($this->container->get(IssueInvoiceAction::class), $id);
        self::assertSame(200, $result['status'], json_encode($result['body'], JSON_UNESCAPED_UNICODE) ?: '');

        return $result['body'];
    }

    /** @return list<array<string,mixed>> */
    private function payments(int $invoiceId): array
    {
        $stmt = $this->pdo->prepare('SELECT paid_on, amount, source, created_by FROM invoice_payments WHERE invoice_id = ? ORDER BY id');
        $stmt->execute([$invoiceId]);

        return array_map(static fn (array $row): array => [
            'paid_on' => $row['paid_on'], 'amount' => (string) $row['amount'],
            'source' => $row['source'], 'created_by' => (int) $row['created_by'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function call(object $action, int $id): array
    {
        $response = $action($this->request('POST', '/api/invoices/' . $id)->withParsedBody([]), new Psr7Response(), ['id' => (string) $id]);

        return ['status' => $response->getStatusCode(), 'body' => (array) json_decode((string) $response->getBody(), true)];
    }

    private function request(string $method, string $path): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
    }
}
