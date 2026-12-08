<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\IssueInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Invoice\VarsymbolGenerator;
use MyInvoice\Service\NumberSeries\NumberSeriesException;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Chybějící šablona číselné řady je řešitelný konfigurační stav: vystavení vrací 422
 * s kódem `numbering_template_missing` a srozumitelnou zprávou, ne 500 `varsymbol_failed`
 * se skrytým důvodem. Instalace s prázdným cfg.php (jen ENV) dostane výchozí šablony
 * z `Config`, takže první fakturu vystaví.
 */
#[Group('integration')]
final class NumberingTemplateMissingTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private int $supplierId = 0;
    private int $clientId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $userId = 0;
    private string $emptyCfgRoot = '';

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query(
            'SELECT id FROM vat_rates WHERE rate_percent = 21 AND is_reverse_charge = 0 ORDER BY valid_from DESC LIMIT 1'
        )->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($sourceSupplierId === 0 || $this->userId === 0 || $this->currencyId === 0 || $this->vatRateId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier/user/currency/vat_rate/country).');
        }

        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $pdo->prepare(
            "UPDATE supplier SET stock_enabled = 0, accounting_mode = 'tax_evidence',
                    invoice_number_format = NULL, proforma_number_format = NULL, credit_note_number_format = NULL
              WHERE id = ?"
        )->execute([$this->supplierId]);
        $this->setVatPayerAt($pdo, $this->supplierId, '1900-01-01', true);

        $pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, currency_default_id,
                 main_email, language, is_customer, is_vendor)
             VALUES (?, "Odběratel Číslování s.r.o.", "Testovací 1", "Praha", "11000", ?, ?, "", "cs", 1, 0)'
        )->execute([$this->supplierId, $czId, $this->currencyId]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->emptyCfgRoot !== '') {
            @unlink($this->emptyCfgRoot . '/cfg.php');
            @rmdir($this->emptyCfgRoot);
        }
        if (!isset($this->db) || $this->supplierId === 0) {
            return;
        }
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $sid = $this->supplierId;
        $pdo->prepare('DELETE ii FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE i.supplier_id = ?')
            ->execute([$sid]);
        $pdo->prepare('DELETE FROM invoices WHERE supplier_id = ?')->execute([$sid]);
        $pdo->prepare('DELETE FROM invoice_counters WHERE supplier_id = ?')->execute([$sid]);
        $pdo->prepare('DELETE FROM clients WHERE supplier_id = ?')->execute([$sid]);
        $pdo->prepare('DELETE FROM supplier WHERE id = ?')->execute([$sid]);
        $this->db->close();
    }

    /** @return array<string, array{0:string}> */
    public static function documentTypes(): array
    {
        return ['faktura' => ['invoice'], 'záloha' => ['proforma']];
    }

    #[DataProvider('documentTypes')]
    public function testIssueWithoutTemplateReturns422WithStableCode(string $type): void
    {
        $id = $this->draft($type);

        $result = $this->issue($id, $this->containerWithoutTemplates());

        self::assertSame(422, $result['status'], json_encode($result['body'], JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('numbering_template_missing', $result['body']['error']['code'] ?? null);
        self::assertStringContainsString('Číslování faktur', (string) ($result['body']['error']['message'] ?? ''));
        self::assertSame('draft', $this->invoiceStatus($id), 'Koncept zůstane konceptem, číslo se nespotřebuje.');
    }

    public function testGeneratorThrowsStableErrorForCreditNote(): void
    {
        $generator = $this->containerWithoutTemplates()->get(VarsymbolGenerator::class);

        try {
            $generator->next($this->supplierId, 'credit_note');
            self::fail('Chybějící šablona musí vyhodit NumberSeriesException.');
        } catch (NumberSeriesException $e) {
            self::assertSame('numbering_template_missing', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
            self::assertStringContainsString('dobropisy', $e->getMessage());
        }
    }

    public function testIssueSucceedsWithDefaultsOfEmptyCfg(): void
    {
        $id = $this->draft('invoice');

        $result = $this->issue($id, $this->containerWithEmptyCfgDefaults());

        self::assertSame(200, $result['status'], json_encode($result['body'], JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('issued', $this->invoiceStatus($id));
        self::assertMatchesRegularExpression('/^\d{2}\d{2}001$/', (string) ($result['body']['varsymbol'] ?? ''));
    }

    private function containerWithoutTemplates(): \DI\Container
    {
        $container = Bootstrap::buildContainer();
        $data = $container->get(Config::class)->all();
        unset($data['varsymbol']);
        $container->set(Config::class, new Config($data));
        return $container;
    }

    /** Chová se jako instalace s prázdným cfg.php: šablony jen z výchozích hodnot `Config`. */
    private function containerWithEmptyCfgDefaults(): \DI\Container
    {
        $this->emptyCfgRoot = sys_get_temp_dir() . '/myinvoice-numbering-' . bin2hex(random_bytes(6));
        mkdir($this->emptyCfgRoot, 0700, true);
        file_put_contents($this->emptyCfgRoot . '/cfg.php', "<?php\n\nreturn [];\n");
        $defaults = Config::load($this->emptyCfgRoot)->get('varsymbol', []);

        $container = Bootstrap::buildContainer();
        $data = $container->get(Config::class)->all();
        unset($data['varsymbol']);
        $data['varsymbol'] = is_array($defaults) ? $defaults : [];
        $container->set(Config::class, new Config($data));
        return $container;
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function issue(int $id, \DI\Container $container): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/invoices/' . $id . '/issue')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody([]);
        $response = $container->get(IssueInvoiceAction::class)($request, new Psr7Response(), ['id' => (string) $id]);
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    private function draft(string $type): int
    {
        $pdo = $this->db->pdo();
        $date = date('Y-m-d');
        $pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, invoice_type, client_id, issue_date, tax_date, due_date,
                 currency_id, language, status, total_without_vat, total_vat, total_with_vat, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, "cs", "draft", 100, 21, 121, ?)'
        )->execute([$this->supplierId, $type, $this->clientId, $date, $date, $date, $this->currencyId, $this->userId]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit, unit_price_without_vat,
                 vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, "Testovací plnění", 1, "ks", 100, ?, 21, 100, 21, 121, 0)'
        )->execute([$id, $this->vatRateId]);
        return $id;
    }

    private function invoiceStatus(int $id): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT status FROM invoices WHERE id = ?');
        $stmt->execute([$id]);
        return (string) $stmt->fetchColumn();
    }
}
