<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Settings;

use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Kód finančního úřadu a územního pracoviště se při uložení Nastavení firmy ověřuje proti
 * číselníku EPO ({@see \MyInvoice\Service\Tax\TaxOfficeCatalog}). Čtyřmístný kód úřadu
 * z mzdových podání (2000 místo 451) ani pracoviště jiného úřadu EPO nepřijme; dřív se
 * uložily bez výhrady a chyba se ukázala až v podání.
 */
#[Group('integration')]
final class TaxOfficeCodeValidationTest extends TestCase
{
    private Connection $db;
    private SettingsAction $settings;
    private int $supplierId = 0;
    private int $userId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->settings = $container->get(SettingsAction::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí supplier/user v DB.');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testValidOfficeAndWorkplaceAreSaved(): void
    {
        $resp = $this->save(['financial_office_code' => '451', 'workplace_code' => '2001']);
        self::assertSame(200, $resp->getStatusCode(), (string) $resp->getBody());
    }

    public function testOfficeCodeOutsideEpoCodebookIsRejected(): void
    {
        $resp = $this->save(['financial_office_code' => '2000', 'workplace_code' => null]);
        self::assertSame(422, $resp->getStatusCode());
        self::assertStringContainsString('2000', (string) $resp->getBody());
    }

    public function testWorkplaceOfAnotherOfficeIsRejected(): void
    {
        $resp = $this->save(['financial_office_code' => '451', 'workplace_code' => '2301']);
        self::assertSame(422, $resp->getStatusCode());
        self::assertStringContainsString('2301', (string) $resp->getBody());
    }

    private function save(array $body): Psr7Response
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest('PUT', '/api/settings/supplier')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody($body);

        return $this->settings->updateSupplier($req, new Psr7Response());
    }
}
