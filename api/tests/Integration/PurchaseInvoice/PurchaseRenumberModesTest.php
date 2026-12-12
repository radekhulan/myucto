<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\PurchaseInvoice;

use MyInvoice\Action\Accounting\RenumberAgendaDocumentsAction;
use MyInvoice\Action\PurchaseInvoice\RenumberPurchaseInvoicesAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\NumberSeries\NumberSeriesService;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceRenumberService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Výchozí režim přečíslování přijatých dokladů a odpovědi akcí přečíslování:
 * doklad nové řady z číselníku výchozí režim neskryje (ponechá ho s důvodem) a zastaralý
 * náhled se hlásí jako `renumber_plan_stale`, ne jako uzavřené období. Vše v transakci.
 */
#[Group('integration')]
final class PurchaseRenumberModesTest extends TestCase
{
    use IsolatedSupplierTrait;

    private ContainerInterface $container;
    private Connection $db;
    private PurchaseInvoiceRepository $repo;
    private int $supplierId = 0;
    private int $vendorId = 0;
    private int $currencyId = 0;
    private int $userId = 0;
    private int $seq = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->repo = $this->container->get(PurchaseInvoiceRepository::class);
        $pdo = $this->db->pdo();
        $source = (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->currencyId = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $czId = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        self::assertGreaterThan(0, $source * $this->userId * $this->currencyId * $czId, 'Testovací DB musí mít firmu, uživatele, CZK a CZ.');

        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare("UPDATE supplier SET purchase_invoice_number_format = NULL, purchase_invoice_numbering = 'shared',
                              purchase_numbering_date_basis = 'issue' WHERE id = ?")->execute([$this->supplierId]);
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, ic, main_email, language,
                                  currency_default_id, is_customer, is_vendor)
             VALUES (?, "Dodavatel řad s.r.o.", "Test 1", "Praha", "11000", ?, "10000004", "rady@example.com", "cs", ?, 0, 1)'
        )->execute([$this->supplierId, $czId, $this->currencyId]);
        $this->vendorId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testDefaultModeKeepsNativeSeriesDocumentWithReason(): void
    {
        $series = $this->container->get(NumberSeriesService::class)
            ->create($this->supplierId, ['doc_kind' => 'purchase', 'name' => 'Provozovna', 'prefix' => 'PV'], $this->userId);
        $legacy = $this->received('2099-08-10');
        $native = $this->received('2099-08-05', (int) $series['id']);
        $otherMonth = $this->received('2099-09-05', (int) $series['id']);
        self::assertStringStartsWith('PV', $this->numberOf($native));

        $plan = $this->container->get(PurchaseInvoiceRenumberService::class)->preview($this->supplierId, '2099-08');

        self::assertSame([$legacy], array_column($plan['changes'], 'id'));
        self::assertSame([$native => 'native_series'], array_column($plan['kept'], 'reason', 'id'),
            'Doklad nové řady z měsíce zůstane v náhledu s důvodem, doklad jiného měsíce ne.');
        self::assertNotContains($otherMonth, array_column($plan['kept'], 'id'));
    }

    public function testStalePlanIsReportedAsStaleNotAsLockedPeriod(): void
    {
        $this->received('2099-08-20');
        $this->received('2099-08-02');
        $this->received('2099-03-20');
        $this->received('2099-03-02');
        // Zámek k datu jen pro březen; srpen zůstává otevřený.
        $this->db->pdo()->prepare(
            'INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)'
        )->execute([$this->supplierId, '2099-03-31']);
        $action = $this->container->get(RenumberPurchaseInvoicesAction::class);

        foreach ([['period' => '2099-08'], ['period' => '2099-08', 'period_to' => '2099-08']] as $body) {
            $response = $action->renumber($this->request($body + ['plan_hash' => 'zastaraly']), new Response());
            self::assertSame(409, $response->getStatusCode());
            self::assertSame('renumber_plan_stale', $this->errorCode($response), 'Zastaralý náhled v režimu ' . json_encode($body));
        }

        $internal = $this->container->get(RenumberAgendaDocumentsAction::class)
            ->internalRenumber($this->request(['period' => '2099-08', 'plan_hash' => 'zastaraly']), new Response());
        self::assertSame(409, $internal->getStatusCode());
        self::assertSame('renumber_plan_stale', $this->errorCode($internal));

        $locked = $action->renumber($this->request(['period' => '2099-03']), new Response());
        self::assertSame(409, $locked->getStatusCode());
        self::assertSame('period_locked', $this->errorCode($locked), 'Uzavřené období zůstává period_locked.');
    }

    /** @param array<string,mixed> $body */
    private function request(array $body): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/purchase-invoices/renumber')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withParsedBody($body);
    }

    private function errorCode(\Psr\Http\Message\ResponseInterface $response): string
    {
        $json = json_decode((string) $response->getBody(), true);
        return (string) ($json['error']['code'] ?? $json['code'] ?? $json['error'] ?? '');
    }

    private function received(string $issueDate, ?int $seriesId = null): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date,
                 due_date, received_at, currency_id, vendor_snapshot, status, created_by, number_series_id)
             VALUES (?, ?, ?, 'invoice', ?, ?, ?, ?, ?, '{}', 'draft', ?, ?)"
        )->execute([$this->supplierId, $this->vendorId, 'RNMODE-' . (++$this->seq), $issueDate, $issueDate,
            $issueDate, $issueDate, $this->currencyId, $this->userId, $seriesId]);
        $id = (int) $pdo->lastInsertId();
        $this->repo->ensureVarsymbol($id, $this->supplierId);
        return $id;
    }

    private function numberOf(int $id): string
    {
        return (string) $this->db->pdo()->query("SELECT varsymbol FROM purchase_invoices WHERE id = {$id}")->fetchColumn();
    }
}
