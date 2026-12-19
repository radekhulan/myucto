<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\BulkReissueAction;
use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\SetInvoiceTextsAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Support\PaymentMethods;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Popis faktury (#522): volitelný krátký text v hlavičce. Doklad bez popisu se chová
 * jako dosud, vynechaný klíč popis nemaže, seznam ho vrací a hledá podle něj, kopie ho
 * přebírá, u vystaveného dokladu se mění samostatnou akcí a na PDF se netiskne.
 *
 * Akce si otevírají vlastní transakce, proto test zapisuje naostro a uklízí v tearDown.
 * Data jsou syntetická.
 */
#[Group('integration')]
final class InvoiceDescriptionTest extends TestCase
{
    private const DESCRIPTION = 'Dofakturace hodin nad paušál PHPUnit-522';

    private ContainerInterface $container;
    private Connection $db;
    private InvoiceRepository $repo;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $clientId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
            $this->repo = $this->container->get(InvoiceRepository::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query(
            "SELECT id FROM vat_rates WHERE UPPER(COALESCE(country, 'CZ')) = 'CZ' AND is_reverse_charge = 0 AND valid_to IS NULL
              ORDER BY rate_percent DESC, id LIMIT 1"
        )->fetchColumn() ?: 0);
        $stmt = $pdo->prepare("SELECT id FROM currencies WHERE supplier_id = ? AND is_active = 1 AND code = 'CZK' ORDER BY is_default DESC, id LIMIT 1");
        $stmt->execute([$this->supplierId]);
        $this->currencyId = (int) $stmt->fetchColumn();
        $countryId = (int) ($pdo->query("SELECT id FROM countries WHERE UPPER(iso2) = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if (in_array(0, [$this->supplierId, $this->userId, $this->vatRateId, $this->currencyId, $countryId], true)) {
            $this->markTestSkipped('Chybí základní data (supplier, users, sazba, CZK, CZ).');
        }
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "TEST popis faktury (PHPUnit)", "Testovací 1", "Praha", "11000", ?,
                     "popis-faktury@example.test", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, $countryId, $this->currencyId]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->db) || $this->clientId <= 0) {
            return;
        }
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id IN (SELECT id FROM invoices WHERE client_id = ?)')->execute([$this->clientId]);
        $pdo->prepare('DELETE FROM invoices WHERE client_id = ? AND parent_invoice_id IS NOT NULL')->execute([$this->clientId]);
        $pdo->prepare('DELETE FROM invoices WHERE client_id = ?')->execute([$this->clientId]);
        $pdo->prepare('DELETE FROM client_revenue_cache WHERE client_id = ?')->execute([$this->clientId]);
        $pdo->prepare('DELETE FROM clients WHERE id = ?')->execute([$this->clientId]);
        $this->db->close();
    }

    public function testInvoiceWithoutDescriptionKeepsNull(): void
    {
        $id = $this->createInvoice();

        self::assertNull($this->row($id)['invoice_description']);
        $listed = $this->listed(['q' => 'TEST popis faktury']);
        self::assertArrayHasKey('invoice_description', $listed[$id]);
        self::assertNull($listed[$id]['invoice_description']);
    }

    public function testDescriptionRoundTripsAndOmittedKeyKeepsIt(): void
    {
        $id = $this->createInvoice(['invoice_description' => '  ' . self::DESCRIPTION . "\n"]);
        self::assertSame(self::DESCRIPTION, $this->row($id)['invoice_description']);

        $res = $this->put($id, ['note_above_items' => 'Jen poznámka']);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame(self::DESCRIPTION, $this->row($id)['invoice_description'], 'Vynechaný klíč popis nemaže.');

        self::assertSame(200, $this->put($id, ['invoice_description' => ''])['status']);
        self::assertNull($this->row($id)['invoice_description']);

        self::assertSame(400, $this->put($id, ['invoice_description' => str_repeat('x', 256)])['status']);
        self::assertSame(400, $this->createStatus(['invoice_description' => ['pole']]));
    }

    public function testListReturnsAndSearchesDescription(): void
    {
        $id = $this->createInvoice(['invoice_description' => self::DESCRIPTION]);
        $other = $this->createInvoice();

        $listed = $this->listed(['q' => 'nad paušál PHPUnit-522']);
        self::assertSame([$id], array_keys($listed));
        self::assertSame(self::DESCRIPTION, $listed[$id]['invoice_description']);
        self::assertArrayNotHasKey($other, $listed);
    }

    public function testCloneCarriesDescription(): void
    {
        $id = $this->createInvoice(['invoice_description' => self::DESCRIPTION]);

        $cloneId = $this->container->get(BulkReissueAction::class)->cloneOne($id, date('Y-m-d'), false, $this->userId);

        self::assertSame(self::DESCRIPTION, $this->row($cloneId)['invoice_description']);
    }

    /** BEZ OPRAVY PADÁ: popis vystavené faktury šel změnit jen vynucenou úpravou dokladu. */
    public function testIssuedInvoiceDescriptionChangesWithoutForcedEdit(): void
    {
        $id = $this->createInvoice();
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'sent', varsymbol = ?, booked_at = NOW() WHERE id = ?")
            ->execute(['P522' . substr(bin2hex(random_bytes(4)), 0, 8), $id]);
        self::assertSame(409, $this->put($id, ['invoice_description' => self::DESCRIPTION])['status']);

        $action = $this->container->get(SetInvoiceTextsAction::class);
        $call = fn (array $body, ?int $supplierId = null): array => self::decode($action(
            $this->request('POST', $body)->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId ?? $this->supplierId),
            new Psr7Response(),
            ['id' => (string) $id],
        ));

        self::assertSame(400, $call([])['status']);
        self::assertSame(400, $call(['invoice_description' => str_repeat('x', 256)])['status']);
        self::assertSame(404, $call(['invoice_description' => 'Cizí'], $this->supplierId + 1)['status']);

        $res = $call(['invoice_description' => self::DESCRIPTION]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame(self::DESCRIPTION, $res['body']['invoice_description']);
        self::assertSame('sent', $this->row($id)['status']);
        self::assertNotNull($this->row($id)['booked_at']);

        $log = $this->db->pdo()->prepare(
            "SELECT payload FROM activity_log WHERE action = 'invoice.texts_changed' AND entity_type = 'invoice' AND entity_id = ? ORDER BY id DESC LIMIT 1"
        );
        $log->execute([$id]);
        self::assertSame(['fields' => ['invoice_description']], json_decode((string) $log->fetchColumn(), true));

        self::assertNull($call(['invoice_description' => null])['body']['invoice_description']);
    }

    public function testDescriptionIsNotPrintedOnPdf(): void
    {
        $id = $this->createInvoice(['invoice_description' => self::DESCRIPTION]);
        $invoice = $this->repo->find($id);
        self::assertIsArray($invoice);

        $html = $this->container->get(InvoicePdfRenderer::class)->renderHtml($invoice, includeCss: false);

        self::assertStringNotContainsString('PHPUnit-522', $html);
    }

    /** @param array<string,mixed> $extra */
    private function createInvoice(array $extra = []): int
    {
        $created = self::decode($this->container->get(CreateInvoiceAction::class)($this->request('POST', $this->payload($extra)), new Psr7Response()));
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        return (int) $created['body']['id'];
    }

    /** @param array<string,mixed> $extra */
    private function createStatus(array $extra): int
    {
        return $this->container->get(CreateInvoiceAction::class)($this->request('POST', $this->payload($extra)), new Psr7Response())->getStatusCode();
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function payload(array $extra): array
    {
        return $extra + [
            'invoice_type'   => 'invoice',
            'client_id'      => $this->clientId,
            'issue_date'     => date('Y-m-d'),
            'tax_date'       => date('Y-m-d'),
            'due_date'       => date('Y-m-d', strtotime('+14 days')),
            'currency_id'    => $this->currencyId,
            'payment_method' => PaymentMethods::DEFAULT,
            'language'       => 'cs',
            'items'          => [[
                'description'            => 'Konzultace (PHPUnit)',
                'quantity'               => 1,
                'unit'                   => 'ks',
                'unit_price_without_vat' => 1000.0,
                'vat_rate_id'            => $this->vatRateId,
            ]],
        ];
    }

    /**
     * @param array<string,mixed> $filters
     * @return array<int,array<string,mixed>>
     */
    private function listed(array $filters): array
    {
        $result = $this->repo->listGroupedByMonth($filters + [
            'supplier_id' => $this->supplierId, 'client_id' => $this->clientId, 'group_by_month' => false,
        ], 1, 50);
        $rows = [];
        foreach ($result['data'] ?? [] as $group) {
            foreach ($group['invoices'] ?? [] as $invoice) {
                $rows[(int) $invoice['id']] = $invoice;
            }
        }
        return $rows;
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM invoices WHERE id = ?');
        $stmt->execute([$id]);
        return (array) $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int, body:array<string,mixed>}
     */
    private function put(int $id, array $body): array
    {
        return self::decode($this->container->get(UpdateInvoiceAction::class)($this->request('PUT', $body), new Psr7Response(), ['id' => (string) $id]));
    }

    /** @param array<string,mixed> $body */
    private function request(string $method, array $body): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, '/api/invoices')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody($body);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private static function decode(\Psr\Http\Message\ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
