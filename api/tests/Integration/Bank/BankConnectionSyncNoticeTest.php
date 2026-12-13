<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\BankConnectionRepository;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Upozornění k úspěšnému načtení nad skutečnou databází: uložení a smazání upozornění,
 * jednorázový zápis prvního dodání dat, smazání upozornění novým připojením a hlášení
 * dlouhého ticha po připojení ČSOB ve veřejném stavu napojení.
 */
#[Group('integration')]
final class BankConnectionSyncNoticeTest extends TestCase
{
    use IsolatedSupplierTrait;

    private ContainerInterface $container;
    private Connection $db;
    private PDO $pdo;
    private int $supplierId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
            $this->pdo = $this->db->pdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $source = (int) ($this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($source === 0) $this->markTestSkipped('Testovací DB nemá firmu.');
        $this->pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $source);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testNoticeIsStoredClearedAndDataReceivedIsWrittenOnce(): void
    {
        $repository = $this->container->get(BankConnectionRepository::class);
        $currencyId = $this->account();
        $connectionId = $repository->ensure($this->supplierId, $currencyId, 'csob');
        $repository->saveValidated($this->supplierId, $connectionId, 'csob', 'enc:v2:synthetic', true, '0000001000000005', '0300', 'CZK');

        $notice = ['code' => 'csob_format_unsupported', 'detail' => 'VYPIS MT940'];
        $repository->recordSyncSuccess($this->supplierId, $connectionId, date('Y-m-d'), $notice, false);
        self::assertSame($notice, $repository->findPublicByCurrency($this->supplierId, $currencyId)['sync_notice']);
        self::assertNull($this->dataReceivedAt($connectionId));

        $repository->recordSyncSuccess($this->supplierId, $connectionId, null, null, true);
        self::assertNull($repository->findPublicByCurrency($this->supplierId, $currencyId)['sync_notice']);
        $first = $this->dataReceivedAt($connectionId);
        self::assertNotNull($first);

        $this->pdo->prepare('UPDATE bank_connections SET data_received_at = ? WHERE id = ?')->execute(['2026-01-05 08:00:00', $connectionId]);
        $repository->recordSyncSuccess($this->supplierId, $connectionId, null, null, true);
        self::assertSame('2026-01-05 08:00:00', $this->dataReceivedAt($connectionId), 'První dodání dat se nepřepisuje.');

        $repository->recordSyncSuccess($this->supplierId, $connectionId, null, $notice, false);
        $repository->saveValidated($this->supplierId, $connectionId, 'csob', 'enc:v2:synthetic', true, '0000001000000005', '0300', 'CZK');
        self::assertNull($repository->findPublicByCurrency($this->supplierId, $currencyId)['sync_notice'], 'Nové připojení upozornění smaže.');
    }

    public function testLongSilenceAfterCsobConnectionIsReportedUntilDataArrive(): void
    {
        $repository = $this->container->get(BankConnectionRepository::class);
        $currencyId = $this->account();
        $connectionId = $repository->ensure($this->supplierId, $currencyId, 'csob');
        $repository->saveValidated($this->supplierId, $connectionId, 'csob', 'enc:v2:synthetic', true, '0000001000000005', '0300', 'CZK');
        $this->pdo->prepare('UPDATE bank_connections SET validated_at = DATE_SUB(NOW(), INTERVAL 30 DAY) WHERE id = ?')->execute([$connectionId]);
        $repository->recordSyncSuccess($this->supplierId, $connectionId, null, null, false);

        $listed = array_values(array_filter($repository->listPublic($this->supplierId), static fn (array $row): bool => $row['id'] === $connectionId));
        self::assertSame('csob_no_files_since_connect', $listed[0]['sync_notice']['code'] ?? null);

        $repository->recordSyncSuccess($this->supplierId, $connectionId, null, null, true);
        self::assertNull($repository->findPublicByCurrency($this->supplierId, $currencyId)['sync_notice']);
    }

    private function dataReceivedAt(int $connectionId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT data_received_at FROM bank_connections WHERE id = ?');
        $stmt->execute([$connectionId]);
        $value = $stmt->fetchColumn();
        return $value === false || $value === null ? null : (string) $value;
    }

    private function account(): int
    {
        $this->pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default,
                account_number, bank_code) VALUES (?, 'CZK', 'CZK test', 'X', 'Test', 'Test', 2, 1, 0, '1000000005', '0300')")
            ->execute([$this->supplierId]);
        return (int) $this->pdo->lastInsertId();
    }
}
