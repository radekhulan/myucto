<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\JournalAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\DocumentAutoPoster;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Firemní volba „Datum zápisu přijatého dokladu" (supplier.purchase_entry_date_basis).
 *
 * Výchozí DUZP zůstává beze změny. Při volbě „datum přijetí" berou datum zápisu z
 * `received_at` náhled zaúčtování i automatické zaúčtování, období DPH zůstává podle
 * VatLedgerService a náhled jen upozorní, když měsíc zápisu a DPH nesouhlasí.
 */
#[Group('integration')]
final class PurchaseEntryDateBasisTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private JournalAction $action;
    private DocumentAutoPoster $autoPoster;

    private int $supplierId = 0;
    private int $vendorId = 0;
    private int $userId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db         = $c->get(Connection::class);
            $this->action     = $c->get(JournalAction::class);
            $this->autoPoster = $c->get(DocumentAutoPoster::class);
            $seeder           = $c->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1")->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if (in_array(0, [$source, $this->userId, $this->currencyId, $czId, $this->vatRateId], true)) {
            $this->markTestSkipped('Chybí základní data.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry', is_vat_payer = 1 WHERE id = ?")->execute([$this->supplierId]);
        $seeder->seedForSupplier($this->supplierId);

        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Dodavatel", "Test 1", "Praha", "11000", ?, "v@example.com", "cs", ?, 0, 1)'
        )->execute([$this->supplierId, $czId, $this->currencyId]);
        $this->vendorId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    /** Výchozí volba: zápis k DUZP, i když doklad přišel o měsíc později. Bez upozornění. */
    public function testDefaultBasisKeepsTaxDate(): void
    {
        $id = $this->purchase('2026-03-28', '2026-04-03');

        $data = $this->preview($id);

        self::assertSame('2026-03-28', $data['entry_date']);
        self::assertSame('2026-03-28', $data['document_date']);
        self::assertNull($data['vat_period_mismatch']);
    }

    /** Datum přijetí: náhled navrhne zápis k přijetí a upozorní na jiný měsíc DPH. */
    public function testReceivedBasisUsesReceivedDateAndWarnsAboutVatMonth(): void
    {
        $this->setBasis('received');
        $id = $this->purchase('2026-03-28', '2026-04-03');

        $data = $this->preview($id);

        self::assertSame('2026-04-03', $data['entry_date']);
        self::assertSame(
            ['entry_date' => '2026-04-03', 'vat_date' => '2026-03-28'],
            $data['vat_period_mismatch'],
        );
    }

    /** Přijetí ve stejném měsíci jako DPH: zápis k přijetí, upozornění není co hlásit. */
    public function testReceivedBasisInSameMonthHasNoWarning(): void
    {
        $this->setBasis('received');
        $id = $this->purchase('2026-03-10', '2026-03-20');

        $data = $this->preview($id);

        self::assertSame('2026-03-20', $data['entry_date']);
        self::assertNull($data['vat_period_mismatch']);
    }

    /** Automatické zaúčtování zapíše ke stejnému datu, jaké ukázal náhled. */
    public function testAutoPostUsesReceivedDate(): void
    {
        $this->setBasis('received');
        $id = $this->purchase('2026-03-28', '2026-04-03');

        $entryId = $this->autoPoster->post($this->supplierId, 'purchase_invoice', $id, ['user_id' => $this->userId]);

        $stmt = $this->db->pdo()->prepare('SELECT entry_date FROM journal_entries WHERE id = ?');
        $stmt->execute([$entryId]);
        self::assertSame('2026-04-03', (string) $stmt->fetchColumn());
    }

    /** Období DPH se volbou nemění: zařazení dokladu v evidenci DPH zůstává stejné. */
    public function testVatClaimDateDoesNotDependOnBasis(): void
    {
        $id = $this->purchase('2026-03-28', '2026-04-03');
        $before = $this->claimDate($id);

        $this->setBasis('received');

        self::assertSame('2026-03-28', $before);
        self::assertSame($before, $this->claimDate($id));
    }

    private function setBasis(string $basis): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET purchase_entry_date_basis = ? WHERE id = ?')
            ->execute([$basis, $this->supplierId]);
    }

    private function claimDate(int $id): string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . VatLedgerService::purchaseClaimDateExpr() . '
               FROM purchase_invoices pi
          LEFT JOIN clients c ON c.id = pi.vendor_id
          LEFT JOIN countries co ON co.id = c.country_id
              WHERE pi.id = ?'
        );
        $stmt->execute([$id]);

        return substr((string) $stmt->fetchColumn(), 0, 10);
    }

    private function purchase(string $taxDate, string $receivedAt): int
    {
        $withVat = 12_100.0;
        $vat = 2_100.0;
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date,
                 due_date, received_at, currency_id, reverse_charge, vendor_snapshot,
                 total_without_vat, total_vat, total_with_vat, status, vat_classification_code,
                 vat_deduction, tax_deductible, created_by)
             VALUES (?, ?, "PP-1", "invoice", ?, ?, ?, ?, ?, 0, "{}", ?, ?, ?, "received", "1", "full", 1, ?)'
        )->execute([
            $this->supplierId, $this->vendorId, $taxDate, $taxDate, $receivedAt, $receivedAt,
            $this->currencyId, $withVat - $vat, $vat, $withVat, $this->userId,
        ]);
        $id = (int) $this->db->pdo()->lastInsertId();

        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit_price_without_vat,
                 vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, "Služby", 1, ?, ?, 21.00, ?, ?, ?, 1)'
        )->execute([$id, $withVat - $vat, $this->vatRateId, $withVat - $vat, $vat, $withVat]);

        return $id;
    }

    /** @return array<string,mixed> */
    private function preview(int $docId): array
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/accounting/journal/posting-preview/purchase-invoices/' . $docId)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
        $res = ($this->action)->postingPreview($req, new Psr7Response(), [
            'source' => 'purchase-invoices',
            'id'     => (string) $docId,
        ]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $res->getBody()->rewind();

        return (array) json_decode((string) $res->getBody(), true);
    }
}
