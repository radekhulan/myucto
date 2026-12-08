<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Portfolio;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Portfolio\PortfolioCheckService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Akutní pruh přehledu firem nesmí počítat kontroly mimo {@see PortfolioCheckService::ACUTE_KEYS}.
 * Posouzení daně neziskové organizace (rámec 504) čte podklady aktuálním čtením se zámkem
 * období. V produkci tak souběžné kontroly víc firem čekaly na zámky (1,5 s na dotaz)
 * a přehled firem čekal na výsledek, který stejně zahodil.
 */
#[Group('integration')]
final class PortfolioCheckLockFreeTest extends TestCase
{
    private Connection $db;
    private ?Connection $locker = null;
    private int $supplierId = 0;
    private string $framework = '';

    protected function setUp(): void
    {
        $this->db = Bootstrap::buildContainer()->get(Connection::class);
        $pdo = $this->db->pdo();
        $row = $pdo->query("SELECT p.supplier_id, p.id FROM accounting_periods p JOIN supplier s ON s.id = p.supplier_id
            WHERE s.accounting_mode = 'double_entry' AND p.status = 'open' ORDER BY p.supplier_id, p.starts_on LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            self::markTestSkipped('Testovací DB nemá firmu s otevřeným účetním obdobím (api/bin/ci-seed.php).');
        }
        $this->supplierId = (int) $row['supplier_id'];
        $stmt = $pdo->prepare('SELECT accounting_framework FROM supplier_accounting_frameworks WHERE supplier_id = ? ORDER BY effective_from LIMIT 1');
        $stmt->execute([$this->supplierId]);
        $this->framework = (string) $stmt->fetchColumn();
        $pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_504' WHERE supplier_id = ?")->execute([$this->supplierId]);
    }

    protected function tearDown(): void
    {
        if ($this->locker !== null) {
            if ($this->locker->pdo()->inTransaction()) {
                $this->locker->pdo()->rollBack();
            }
            $this->locker->close();
        }
        if ($this->supplierId > 0 && $this->framework !== '') {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $pdo->prepare('UPDATE supplier_accounting_frameworks SET accounting_framework = ? WHERE supplier_id = ?')
                ->execute([$this->framework, $this->supplierId]);
        }
    }

    public function testAcuteChecksOfNonprofitDoNotWaitForPeriodLocks(): void
    {
        $periodStmt = $this->db->pdo()->prepare("SELECT * FROM accounting_periods WHERE supplier_id = ? AND status = 'open' ORDER BY starts_on LIMIT 1");
        $periodStmt->execute([$this->supplierId]);
        $period = $periodStmt->fetch(\PDO::FETCH_ASSOC);

        // Souběžná operace (uzávěrka, zaúčtování, jiná kontrola) drží zámek období firmy.
        $config = Config::load(Bootstrap::rootDir());
        $this->locker = Connection::withoutSharedTestConnection(static fn (): Connection => new Connection($config));
        $this->locker->pdo()->beginTransaction();
        $this->locker->pdo()->prepare('SELECT id FROM accounting_periods WHERE supplier_id = ? FOR UPDATE')->execute([$this->supplierId]);
        $this->db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $closing = Bootstrap::buildContainer()->get(ClosingService::class);
        $started = hrtime(true);
        $checks = $closing->buildChecks($this->supplierId, $period, (string) $period['starts_on'], (string) $period['ends_on'], 0, PortfolioCheckService::ACUTE_KEYS);
        $elapsedMs = (hrtime(true) - $started) / 1e6;

        $keys = array_column($checks, 'key');
        self::assertNotContains('nonprofit_tax_assessment', $keys);
        self::assertContains('journal_unbalanced', $keys);
        self::assertLessThan(900, $elapsedMs, 'Akutní kontroly nesmí čekat na zámek období jiné transakce.');
    }
}
