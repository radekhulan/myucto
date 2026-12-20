<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration\Abra;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AbraImportRepository;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Migration\Abra\AbraException;
use MyInvoice\Service\Migration\Abra\AbraSource;
use MyInvoice\Service\Migration\Abra\AbraStockOpeningImporter;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class AbraStockOpeningImporterTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private int $supplierId;
    private int $userId;
    private int $warehouseId;
    private int $itemId;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $pdo = $this->db->pdo();
        self::assertTrue(str_ends_with((string) $pdo->query('SELECT DATABASE()')->fetchColumn(), '_test'));
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn());
        $this->userId = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $pdo->prepare('UPDATE supplier SET stock_enabled=1 WHERE id=?')->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO warehouses (supplier_id, code, name, is_active)
            VALUES (?, 'SYN', 'Synthetic warehouse', 1)")->execute([$this->supplierId]);
        $this->warehouseId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO stock_items
            (supplier_id, sku, name, item_type, unit, is_stocked, tracking_mode, is_active)
            VALUES (?, 'SYN-ITEM', 'Synthetic item', 'goods', 'ks', 1, 'none', 1)")
            ->execute([$this->supplierId]);
        $this->itemId = (int) $pdo->lastInsertId();
        $container->get(AbraImportRepository::class)->remember($this->supplierId, 'cenik', '2',
            AbraSource::hash(['synthetic' => true]), 'stock_item', $this->itemId, 2026);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
            $this->db->close();
        }
    }

    public function testExistingQuantityCannotBeCountedTwiceAsOpeningStock(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO stock_levels (supplier_id, warehouse_id, stock_item_id, qty, value_total)
            VALUES (?, ?, ?, 10, 100)')->execute([$this->supplierId, $this->warehouseId, $this->itemId]);
        $row = ['id' => '1', 'cenik@ref' => '/c/demo/cenik/2.json',
            'sklad@ref' => '/c/demo/sklad/3.json', 'stavMJ' => '10', 'stavTuz' => '100'];
        try {
            Bootstrap::buildContainer()->get(AbraStockOpeningImporter::class)
                ->importPage($this->supplierId, $this->userId, [$row], static fn (): bool => false);
            self::fail('Existing stock must block another opening receipt.');
        } catch (AbraException $e) {
            self::assertSame('stock_target_not_empty', $e->errorCode);
        }
        $levels = $pdo->prepare('SELECT qty, value_total FROM stock_levels
            WHERE supplier_id=? AND warehouse_id=? AND stock_item_id=?');
        $levels->execute([$this->supplierId, $this->warehouseId, $this->itemId]);
        self::assertSame(['qty' => '10.000', 'value_total' => '100.00'], $levels->fetch(\PDO::FETCH_ASSOC));
        $docs = $pdo->prepare('SELECT COUNT(*) FROM stock_documents WHERE supplier_id=?');
        $docs->execute([$this->supplierId]);
        self::assertSame(0, (int) $docs->fetchColumn());
    }

    public function testMultipleSourceCardsForOneProductAddOnlyTheirOwnQuantities(): void
    {
        $importer = Bootstrap::buildContainer()->get(AbraStockOpeningImporter::class);
        $first = ['id' => '1', 'cenik@ref' => '/c/demo/cenik/2.json',
            'sklad@ref' => '/c/demo/sklad/3.json', 'stavMJ' => '6', 'stavTuz' => '60'];
        $second = $first;
        $second['id'] = '2';
        $second['stavMJ'] = '4';
        $second['stavTuz'] = '40';

        $firstResult = $importer->importPage($this->supplierId, $this->userId, [$first], static fn (): bool => false);
        $secondResult = $importer->importPage($this->supplierId, $this->userId, [$second], static fn (): bool => false);

        self::assertSame(1, $firstResult['created']);
        self::assertSame(1, $secondResult['created']);
        $level = $this->db->pdo()->prepare('SELECT qty, value_total FROM stock_levels
            WHERE supplier_id=? AND warehouse_id=? AND stock_item_id=?');
        $level->execute([$this->supplierId, $this->warehouseId, $this->itemId]);
        self::assertSame(['qty' => '10.000', 'value_total' => '100.00'], $level->fetch(\PDO::FETCH_ASSOC));
    }

    public function testMethodATakesOverExactOpeningWithoutPurchasePosting(): void
    {
        $container = Bootstrap::buildContainer();
        $pdo = $this->db->pdo();
        $start = date('Y-01-01');
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, accounting_mode = 'double_entry', stock_method = 'A' WHERE id = ?")
            ->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, ?, 'A')")
            ->execute([$this->supplierId, $start]);
        $container->get(AccountingPeriodRepository::class)->create($this->supplierId, (int) date('Y'), $start, date('Y-12-31'));
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId, $start);

        $importer = $container->get(AbraStockOpeningImporter::class);
        $row = ['id' => '1', 'cenik@ref' => '/c/demo/cenik/2.json',
            'sklad@ref' => '/c/demo/sklad/3.json', 'stavMJ' => '7.123', 'stavTuz' => '10.91'];
        $first = $importer->importPage($this->supplierId, $this->userId, [$row], static fn (): bool => false);
        $again = $importer->importPage($this->supplierId, $this->userId, [$row], static fn (): bool => false);
        self::assertSame(1, $first['created']);
        self::assertSame(1, $again['skipped']);
        $docs = $pdo->prepare("SELECT d.accounting_purpose, d.journal_entry_id, l.qty, l.value_total
            FROM stock_documents d JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
            WHERE d.supplier_id = ? AND d.status = 'posted'");
        $docs->execute([$this->supplierId]);
        self::assertSame([
            ['accounting_purpose' => 'opening', 'journal_entry_id' => null, 'qty' => '7.123', 'value_total' => '10.91'],
        ], $docs->fetchAll(\PDO::FETCH_ASSOC));
        $journal = $pdo->prepare("SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ? AND source_type IN ('stock','stock_adjustment')");
        $journal->execute([$this->supplierId]);
        self::assertSame(0, (int) $journal->fetchColumn());
    }
}
