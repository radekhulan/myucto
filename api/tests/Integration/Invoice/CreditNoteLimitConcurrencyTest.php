<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Invoice\CreditNoteLimit;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Dva dobropisy k téže faktuře vystavené naráz nesmí projít oba ({@see CreditNoteLimit}).
 *
 * Souběžné spojení drží zámek faktury, jako ho drží vystavení prvního dobropisu, a ten
 * dobropis vystaví až po krátké pauze. Kontrola druhého dobropisu musí na zámek počkat
 * a součet číst až po vystavení prvního. Souběh se skládá deterministicky stejně jako
 * v {@see PaymentConcurrencyTest}: druhé spojení pošle vícepříkazový dotaz, který server
 * zpracovává dál, zatímco test pokračuje.
 */
#[Group('integration')]
final class CreditNoteLimitConcurrencyTest extends TestCase
{
    private Connection $dbA;
    private Connection $dbB;
    private CreditNoteLimit $limit;
    private int $supplierId = 0;
    private int $clientId = 0;
    private int $currencyId = 0;
    private int $userId = 0;
    private int $threadB = 0;
    /** @var list<PDOStatement> */
    private array $pending = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        $a = Bootstrap::buildContainer();
        $b = Connection::withoutSharedTestConnection(static function () {
            $container = Bootstrap::buildContainer();
            $container->get(Connection::class)->pdo();
            return $container;
        });
        $this->dbA = $a->get(Connection::class);
        $this->dbB = $b->get(Connection::class);
        $this->limit = $a->get(CreditNoteLimit::class);

        $pdo = $this->dbA->pdo();
        $this->threadB = (int) $this->dbB->pdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
        self::assertNotSame((int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(), $this->threadB);

        $country = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $this->currencyId = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $vat = (int) $pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, min($country, $this->currencyId, $vat, $this->userId));

        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute(['Synthetic credit note race', 'Test 1', 'Praha', '11000', $country, uniqid('race-') . '@example.com', $this->currencyId, $vat]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer)
             VALUES (?, "Odběratel s.r.o.", "Test 1", "Praha", "11000", ?, "test@example.com", "cs", ?, 1)'
        )->execute([$this->supplierId, $country, $this->currencyId]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->dbA)) {
            return;
        }
        $this->drainPending();
        foreach ([$this->dbB, $this->dbA] as $db) {
            if ($db->pdo()->inTransaction()) {
                $db->pdo()->rollBack();
            }
        }
        if ($this->supplierId !== 0) {
            $pdo = $this->dbA->pdo();
            $pdo->prepare('DELETE FROM invoices WHERE supplier_id = ? AND parent_invoice_id IS NOT NULL')->execute([$this->supplierId]);
            $pdo->prepare('DELETE FROM invoices WHERE supplier_id = ?')->execute([$this->supplierId]);
            $pdo->prepare('DELETE FROM clients WHERE supplier_id = ?')->execute([$this->supplierId]);
            $pdo->prepare('DELETE FROM supplier WHERE id = ?')->execute([$this->supplierId]);
        }
        $this->dbB->close();
        $this->dbA->close();
    }

    public function testSecondCreditNoteWaitsForInvoiceAndSeesTheFirst(): void
    {
        $this->assertRaceRefused('READ COMMITTED');
    }

    /** Vystavení po schválení bez skladu běží ve výchozí izolaci serveru (MariaDB: REPEATABLE READ). */
    public function testSecondCreditNoteSeesTheFirstUnderRepeatableRead(): void
    {
        $this->assertRaceRefused('REPEATABLE READ');
    }

    private function assertRaceRefused(string $isolation): void
    {
        $invoice = $this->document('invoice', 954.00, null, 'issued');
        $first = $this->document('credit_note', -820.00, $invoice, 'draft');
        $second = $this->document('credit_note', -820.00, $invoice, 'draft');

        $this->background($this->dbB, implode('; ', [
            'START TRANSACTION',
            "SELECT id FROM invoices WHERE id = {$invoice} FOR UPDATE",
            "UPDATE invoices SET status = 'issued', varsymbol = 'RACE-{$first}' WHERE id = {$first}",
            'DO SLEEP(1)',
            'COMMIT',
        ]));
        $this->waitUntilSleeping();

        // Stejně jako vystavení: zámek dobropisu a hned po něm kontrola, v jedné transakci.
        $pdo = $this->dbA->pdo();
        $pdo->exec("SET TRANSACTION ISOLATION LEVEL {$isolation}");
        $pdo->beginTransaction();
        $pdo->prepare('SELECT id FROM invoices WHERE supplier_id = ? AND id = ? FOR UPDATE')->execute([$this->supplierId, $second]);
        $rejected = $this->limit->rejection($this->supplierId, $second);
        $pdo->rollBack();

        $concurrentFailure = $this->drainPending();
        self::assertNull($concurrentFailure, 'Souběžná transakce skončila chybou: ' . ($concurrentFailure?->getMessage() ?? ''));
        self::assertSame('credit_note_exceeds_invoice', $rejected['code'] ?? null, 'Druhý dobropis prošel, i když první byl mezitím vystaven.');
        self::assertStringContainsString('RACE-' . $first, (string) $rejected['message']);
    }

    private function document(string $type, float $total, ?int $parentId, string $status): int
    {
        $pdo = $this->dbA->pdo();
        $pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, parent_invoice_id, client_id, issue_date, tax_date, due_date,
                 currency_id, reverse_charge, total_without_vat, total_vat, total_with_vat,
                 status, vat_classification_code, created_by)
             VALUES (?, ?, ?, ?, ?, "2099-06-15", "2099-06-15", "2099-06-29", ?, 0, ?, ?, ?, ?, "1", ?)'
        )->execute([
            $this->supplierId, $status === 'draft' ? null : uniqid('RACE-'), $type, $parentId, $this->clientId,
            $this->currencyId, round($total / 1.21, 2), round($total - round($total / 1.21, 2), 2), $total, $status, $this->userId,
        ]);

        return (int) $pdo->lastInsertId();
    }

    private function background(Connection $db, string $sql): void
    {
        $pdo = $db->pdo();
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
        $stmt = $pdo->query($sql);
        self::assertInstanceOf(PDOStatement::class, $stmt);
        $this->pending[] = $stmt;
    }

    private function drainPending(): ?PDOException
    {
        $failure = null;
        foreach ($this->pending as $stmt) {
            try {
                while ($stmt->nextRowset()) {
                }
            } catch (PDOException $e) {
                $failure = $e;
            }
        }
        $this->pending = [];

        return $failure;
    }

    /** Počká, až souběžné spojení dojde k `DO SLEEP` (zámek faktury už drží). */
    private function waitUntilSleeping(): void
    {
        $probe = $this->dbA->pdo()->prepare('SELECT STATE FROM information_schema.PROCESSLIST WHERE ID = ?');
        $deadline = microtime(true) + 5;
        do {
            $probe->execute([$this->threadB]);
            if ($probe->fetchColumn() === 'User sleep') {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        self::fail('Souběžná transakce nedošla k čekání: ' . ($this->drainPending()?->getMessage() ?? 'bez chyby'));
    }
}
