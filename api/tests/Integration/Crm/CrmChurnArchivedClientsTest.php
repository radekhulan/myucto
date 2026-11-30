<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Crm;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Crm\CrmAggregationService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Riziko ztráty klientů a doporučení „Klienti dlouho bez objednávky“ nesledují
 * archivované klienty (issue #472): jednorázové zákazníky e-shopu firma archivuje
 * hned po založení a v přehledu pro velkoodběratele by překáželi.
 *
 * Metoda: transakce + rollback, delta proti baseline (cizí data v okně nevadí).
 */
#[Group('integration')]
final class CrmChurnArchivedClientsTest extends TestCase
{
    private Connection $db;
    private CrmAggregationService $crm;
    private \PDO $pdo;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $czkId = 0;
    private int $czId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        $c = Bootstrap::buildContainer();
        $this->db = $c->get(Connection::class);
        $this->crm = $c->get(CrmAggregationService::class);
        $this->pdo = $this->db->pdo();
        $this->supplierId = (int) ($this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->czId = (int) ($this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $this->czkId = (int) ($this->pdo->query(
            "SELECT id FROM currencies WHERE supplier_id = {$this->supplierId} AND is_active = 1
              ORDER BY (code = 'CZK') DESC, is_default DESC, id LIMIT 1"
        )->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->userId === 0 || $this->czId === 0 || $this->czkId === 0) {
            $this->markTestSkipped('Chybí supplier/user/country/měna.');
        }
        $this->pdo->beginTransaction();
        $this->inTx = true;
        $this->pdo->prepare('DELETE FROM crm_action_item_dismissals WHERE supplier_id = ?')->execute([$this->supplierId]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testArchivedClientIsNotAChurnRisk(): void
    {
        $baseline = $this->actionCount();
        $active = $this->clientWithInvoice('__churn_active__', 120);
        $archived = $this->clientWithInvoice('__churn_archived__', 120);
        $this->pdo->prepare('UPDATE clients SET archived_at = NOW() WHERE id = ?')->execute([$archived]);

        $ids = array_column($this->crm->churnRisk($this->supplierId, 60, 500), 'client_id');
        self::assertContains($active, $ids, 'Aktivní klient bez objednávky je riziko.');
        self::assertNotContains($archived, $ids, 'Archivovaný klient se v riziku ztráty nesleduje.');

        self::assertSame($baseline + 1, $this->actionCount(), 'Doporučení počítá jen aktivního klienta.');

        // Odklad „historicky“ si pamatuje snapshot stejné definice: archivovaný klient se
        // po odarchivování objeví jako nový.
        $this->crm->dismissActionItem($this->supplierId, $this->userId, 'churn_risk', 'historical');
        self::assertSame(0, $this->actionCount());
        $this->pdo->prepare('UPDATE clients SET archived_at = NULL WHERE id = ?')->execute([$archived]);
        self::assertSame(1, $this->actionCount());
    }

    private function actionCount(): int
    {
        $result = $this->crm->actionItems($this->supplierId, $this->userId);
        foreach ((array) ($result['items'] ?? []) as $item) {
            if (is_array($item) && ($item['type'] ?? null) === 'churn_risk') {
                return (int) ($item['count'] ?? 0);
            }
        }
        return 0;
    }

    private function clientWithInvoice(string $name, int $daysAgo): int
    {
        $this->pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Testovaci 1", "Praha", "11000", ?, "churn@example.test", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, $name, $this->czId, $this->czkId]);
        $clientId = (int) $this->pdo->lastInsertId();
        $date = (new \DateTimeImmutable('today'))->modify("-{$daysAgo} days")->format('Y-m-d');
        $this->pdo->prepare(
            "INSERT INTO invoices
                (invoice_type, varsymbol, client_id, supplier_id, issue_date, tax_date, due_date,
                 currency_id, status, total_without_vat, total_with_vat, paid_total, created_by)
             VALUES ('invoice', ?, ?, ?, ?, ?, ?, ?, 'paid', 1000, 1210, 1210, ?)"
        )->execute(['8' . random_int(1000000, 9999999), $clientId, $this->supplierId, $date, $date, $date, $this->czkId, $this->userId]);
        return $clientId;
    }
}
