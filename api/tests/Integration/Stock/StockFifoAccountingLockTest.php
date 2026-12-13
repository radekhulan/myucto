<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\WarehouseRepository;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockFifoAccountingService;
use MyInvoice\Service\Stock\StockFifoService;
use MyInvoice\Service\Stock\StockHistoryImportService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Souběžné pohyby ve firmě s účetním FIFO: první zámek firmy musí být hned výhradní.
 * Sdílený zámek povyšovaný na výhradní (nebo sklad zamčený před firmou) končil
 * deadlockem 1213 u souběžně vystavovaných faktur a inventur.
 */
#[Group('integration')]
final class StockFifoAccountingLockTest extends StockTestCase
{
    public function testFirstStockLockOfAccountingFifoCompanyIsExclusive(): void
    {
        $fifo = $this->createSupplier('double_entry');
        $this->container->get(AccountingPeriodRepository::class)->create($fifo, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(StockFifoAccountingService::class)->configure($fifo, '2099-01-01', $this->userId);
        $fifoWarehouse = $this->warehouse($fifo);
        $average = $this->createSupplier('double_entry');
        $averageWarehouse = $this->warehouse($average);

        $paths = [
            'warehouse' => fn (int $company, int $warehouse) => $this->container->get(WarehouseRepository::class)->lockForStockOperation($company, [$warehouse]),
            'history' => fn (int $company) => StockHistoryImportService::assertNotRunning($this->db->pdo(), $company, 'running'),
        ];
        $result = [];
        foreach ($paths as $name => $lock) {
            foreach (['fifo' => [$fifo, $fifoWarehouse], 'average' => [$average, $averageWarehouse]] as $kind => [$company, $warehouse]) {
                $pdo = $this->db->pdo();
                $pdo->beginTransaction();
                try {
                    $lock($company, $warehouse);
                    $result[$name][$kind] = $this->otherSessionCanShareLock($company);
                } finally {
                    $pdo->rollBack();
                }
            }
        }

        self::assertSame([
            'warehouse' => ['fifo' => false, 'average' => true],
            'history' => ['fifo' => false, 'average' => true],
        ], $result);
    }

    public function testFifoMovementOpensMissingNextYearLikeAverage(): void
    {
        $results = [];
        foreach (['average' => false, 'fifo' => true] as $label => $fifo) {
            $company = $this->createSupplier('double_entry');
            $this->container->get(AccountingPeriodRepository::class)->create($company, 2099, '2099-01-01', '2099-12-31');
            if ($fifo) {
                $this->container->get(StockFifoAccountingService::class)->configure($company, '2099-01-01', $this->userId);
            }
            $warehouse = $this->warehouse($company);
            $item = $this->item($company, 'LOCK-YEAR-' . $label);
            $this->receiveStock($company, $warehouse, $item, '10', 100, '2099-12-10');
            $this->receiveStock($company, $warehouse, $item, '1', 160, '2100-01-04');
            $draft = $this->documents->create($company, [
                'doc_type' => 'issue', 'origin' => 'manual', 'warehouse_id' => $warehouse, 'doc_date' => '2100-01-05', 'description' => 'Výdej',
                'lines' => [['stock_item_id' => $item, 'qty' => '2']],
            ], $this->userId);
            $issue = $this->documents->post($company, (int) $draft['id'], $this->userId);
            $results[$label] = $this->docsRepo->lines($company, (int) $issue['id'])[0]['value_total'];
        }

        self::assertSame(['average' => '210.91', 'fifo' => '200.00'], $results);
    }

    public function testAnalyticFifoIsRefusedOverAccountingFifo(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->container->get(AccountingPeriodRepository::class)->create($company, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(StockFifoAccountingService::class)->configure($company, '2099-01-01', $this->userId);
        try {
            $this->container->get(StockFifoService::class)->configure($company, '2099-06-01', $this->userId);
            self::fail('Analytické FIFO nad účetním FIFO se nemá zapnout.');
        } catch (StockException $error) {
            self::assertSame('fifo_accounting_configured', $error->errorCode);
        }
    }

    public function testPreviewExplainsWhichPeriodToCreateOrUse(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->container->get(AccountingPeriodRepository::class)->create($company, 2099, '2099-01-01', '2099-12-31');
        $accounting = $this->container->get(StockFifoAccountingService::class);
        $hint = static fn (array $preview): array => array_values(array_filter($preview['blockers'],
            static fn (array $blocker): bool => $blocker['code'] === 'period_start_required'))[0] ?? [];

        self::assertSame(['code' => 'period_start_required', 'count' => 1, 'reason' => 'missing', 'fiscal_year' => 2100],
            $hint($accounting->preview($company, '2100-01-01')));
        self::assertSame(['code' => 'period_start_required', 'count' => 1, 'reason' => 'not_start', 'fiscal_year' => 2099, 'starts_on' => '2099-01-01'],
            $hint($accounting->preview($company, '2099-03-01')));
        self::assertSame([], $hint($accounting->preview($company, '2099-01-01')));
    }

    private function otherSessionCanShareLock(int $supplierId): bool
    {
        $connection = Connection::withoutSharedTestConnection(static fn (): Connection => Bootstrap::buildContainer()->get(Connection::class));
        $other = $connection->pdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $other->beginTransaction();
        try {
            $stmt = $other->prepare('SELECT id FROM supplier WHERE id = ? LOCK IN SHARE MODE');
            $stmt->execute([$supplierId]);
            $stmt->fetchAll();
            return true;
        } catch (\PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1205) {
                throw $error;
            }
            return false;
        } finally {
            $other->rollBack();
        }
    }
}
