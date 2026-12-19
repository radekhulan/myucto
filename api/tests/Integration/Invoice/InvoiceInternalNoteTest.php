<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\BulkReissueAction;
use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\PublicInvoiceGetAction;
use MyInvoice\Action\Invoice\PublicReceiptAction;
use MyInvoice\Action\Invoice\SetInvoiceTextsAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Export\IsdocExporter;
use MyInvoice\Service\Mail\ApprovalEmailVarsBuilder;
use MyInvoice\Service\Mail\InvoiceEmailVarsBuilder;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Support\PaymentMethods;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Interní poznámka vydané faktury (#389): volitelný text jen pro firmu. Doklad bez ní se
 * chová jako dosud, vynechaný klíč ji nemaže, seznam ji vrací a hledá podle ní, u vystaveného
 * dokladu se mění samostatnou akcí a kopie ji nepřebírá. Soukromí: poznámka není v PDF,
 * veřejné web faktuře, účtence, ISDOC ani v proměnných e-mailů (odeslání, upomínka,
 * schválení výkazu) včetně jejich datových odpovědí.
 *
 * Akce si otevírají vlastní transakce, proto test zapisuje naostro a uklízí v tearDown.
 * Data jsou syntetická.
 */
#[Group('integration')]
final class InvoiceInternalNoteTest extends TestCase
{
    private const NOTE = "Platí přes leasing, kontakt pan Testovací\nPHPUnit-389-tajne";
    private const SECRET = 'PHPUnit-389-tajne';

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
             VALUES (?, "TEST interní poznámka (PHPUnit)", "Testovací 1", "Praha", "11000", ?,
                     "interni-poznamka@example.test", "cs", ?, 1, 0)'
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

    public function testInvoiceWithoutInternalNoteKeepsNull(): void
    {
        $id = $this->createInvoice();

        self::assertNull($this->row($id)['internal_note']);
        $listed = $this->listed(['q' => 'TEST interní poznámka']);
        self::assertArrayHasKey('internal_note', $listed[$id]);
        self::assertNull($listed[$id]['internal_note']);
    }

    public function testInternalNoteRoundTripsAndOmittedKeyKeepsIt(): void
    {
        $id = $this->createInvoice(['internal_note' => "  " . self::NOTE . "  "]);
        self::assertSame(self::NOTE, $this->row($id)['internal_note'], 'Víceřádková poznámka zůstává, jen oříznutá.');

        self::assertSame(200, $this->put($id, ['note_above_items' => 'Jen poznámka'])['status']);
        self::assertSame(self::NOTE, $this->row($id)['internal_note'], 'Vynechaný klíč poznámku nemaže.');

        self::assertSame(200, $this->put($id, ['internal_note' => ''])['status']);
        self::assertNull($this->row($id)['internal_note']);

        self::assertSame(400, $this->put($id, ['internal_note' => str_repeat('x', 5001)])['status']);
    }

    public function testListSearchFindsInternalNote(): void
    {
        $id = $this->createInvoice(['internal_note' => self::NOTE]);
        $other = $this->createInvoice();

        $listed = $this->listed(['q' => 'leasing, kontakt']);
        self::assertSame([$id], array_keys($listed));
        self::assertSame(self::NOTE, $listed[$id]['internal_note']);
        self::assertArrayNotHasKey($other, $listed);
    }

    public function testCloneDoesNotCarryInternalNote(): void
    {
        $id = $this->createInvoice(['internal_note' => self::NOTE]);

        $cloneId = $this->container->get(BulkReissueAction::class)->cloneOne($id, date('Y-m-d'), false, $this->userId);

        self::assertNull($this->row($cloneId)['internal_note']);
    }

    /** BEZ OPRAVY PADÁ: poznámku vystavené faktury nešlo doplnit bez vynucené úpravy dokladu. */
    public function testIssuedInvoiceInternalNoteChangesWithoutForcedEdit(): void
    {
        $id = $this->createInvoice(['invoice_description' => 'Popis zůstane']);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'sent', varsymbol = ?, booked_at = NOW() WHERE id = ?")
            ->execute(['P389' . substr(bin2hex(random_bytes(4)), 0, 8), $id]);
        self::assertSame(409, $this->put($id, ['internal_note' => self::NOTE])['status']);

        $action = $this->container->get(SetInvoiceTextsAction::class);
        $call = fn (array $body): array => self::decode($action($this->request('POST', $body), new Psr7Response(), ['id' => (string) $id]));

        self::assertSame(400, $call(['internal_note' => str_repeat('x', 5001)])['status']);
        $res = $call(['internal_note' => self::NOTE]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame(self::NOTE, $res['body']['internal_note']);
        self::assertSame('Popis zůstane', $res['body']['invoice_description'], 'Neposlaný popis se nemění.');

        $log = $this->db->pdo()->prepare(
            "SELECT payload FROM activity_log WHERE action = 'invoice.texts_changed' AND entity_type = 'invoice' AND entity_id = ? ORDER BY id DESC LIMIT 1"
        );
        $log->execute([$id]);
        $payload = (string) $log->fetchColumn();
        self::assertSame(['fields' => ['internal_note']], json_decode($payload, true));
        self::assertStringNotContainsString(self::SECRET, $payload, 'Auditní stopa nenese text poznámky.');
    }

    /** Poznámka patří do interního kontextu firmy: žádný výstup pro zákazníka ji nenese. */
    public function testInternalNoteNeverLeavesInternalContext(): void
    {
        $id = $this->createInvoice(['internal_note' => self::NOTE, 'language' => 'en']);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', varsymbol = ? WHERE id = ?")
            ->execute(['P389' . substr(bin2hex(random_bytes(4)), 0, 8), $id]);
        $invoice = $this->repo->find($id);
        self::assertIsArray($invoice);
        self::assertSame(self::NOTE, $invoice['internal_note'], 'Fixtura musí poznámku opravdu nést.');

        $html = $this->container->get(InvoicePdfRenderer::class)->renderHtml($invoice, includeCss: false);
        self::assertStringNotContainsString(self::SECRET, $html, 'PDF');

        $public = PublicInvoiceGetAction::buildPayload($invoice, ['company_name' => 'Dodavatel'], ['company_name' => 'Odběratel'], null, null);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($public, JSON_UNESCAPED_UNICODE), 'Web faktura');
        $receipt = PublicReceiptAction::buildPayload($invoice, ['company_name' => 'Dodavatel'], ['company_name' => 'Odběratel'], [], '2099-12-31 00:00:00');
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($receipt, JSON_UNESCAPED_UNICODE), 'Účtenka');

        $mail = $this->container->get(InvoiceEmailVarsBuilder::class);
        foreach ([
            'odeslání' => $mail->build($invoice, false, 'cs'),
            'upomínka' => $mail->buildReminder($invoice, 3, 'cs'),
            'schválení výkazu' => $this->container->get(ApprovalEmailVarsBuilder::class)->build($invoice, 'token', true, 'cs'),
        ] as $label => $vars) {
            self::assertArrayNotHasKey('internal_note', $vars['invoice'], $label);
            self::assertStringNotContainsString(self::SECRET, (string) json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), $label);
        }

        $xml = $this->container->get(IsdocExporter::class)->buildXml($invoice);
        self::assertStringNotContainsString(self::SECRET, $xml, 'ISDOC');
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
