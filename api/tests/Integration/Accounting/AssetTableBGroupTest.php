<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Assets\AssetException;
use MyInvoice\Service\Accounting\Assets\AssetService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Údaje karty majetku pro tabulku B přílohy č. 1 II. oddílu DPPO: odpisová skupina
 * u mimořádných odpisů § 30a a u neodpisovaného majetku s převzatými daňovými odpisy
 * a příznak fotovoltaiky § 30b. Upozornění přiznání „doplňte odpisovou skupinu“ musí jít
 * na kartě splnit i po prvním daňovém odpisu.
 */
#[Group('integration')]
final class AssetTableBGroupTest extends TestCase
{
    private Connection $db;
    private AssetService $assets;
    private int $supplierId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->assets = $container->get(AssetService::class);
        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->supplierId === 0) {
            $this->markTestSkipped('Chybí firma v testovací DB.');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
    }

    protected function tearDown(): void
    {
        if ($this->inTx && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /** @param array<string,mixed> $overrides */
    private function card(string $number, array $overrides = []): array
    {
        return $this->assets->create($this->supplierId, array_merge([
            'inventory_number' => $number,
            'name' => 'Karta ' . $number,
            'input_price' => 800000.00,
            'acquisition_date' => '2025-03-10',
            'tax_method' => 'straight',
            'tax_group' => 2,
            'acc_useful_life_months' => 60,
        ], $overrides))['asset'];
    }

    /** @return array<string,mixed> */
    private function extraordinary(): array
    {
        return ['tax_method' => 'extraordinary', 'tax_group' => null, 'is_zero_emission' => true, 'is_first_owner' => true];
    }

    private function withTaxEntry(int $assetId): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO depreciation_entries (supplier_id, asset_id, kind, fiscal_year, amount, full_amount, residual_value_end, status)
             VALUES (?, ?, 'tax', 2025, 1000, 1000, 0, 'confirmed')"
        )->execute([$this->supplierId, $assetId]);
    }

    public function testExtraordinaryCardKeepsGroupForTableB(): void
    {
        $derived = $this->card('TB-30A-1', $this->extraordinary());
        self::assertSame(2, $derived['tax_group'], 'Bezemisní vozidlo bez skupiny je ve 2. skupině.');

        $first = $this->card('TB-30A-2', ['tax_group' => 1] + $this->extraordinary());
        self::assertSame(1, $first['tax_group']);

        $this->expectException(AssetException::class);
        $this->card('TB-30A-3', ['tax_group' => 3] + $this->extraordinary());
    }

    public function testMissingGroupCanBeCompletedAfterTaxDepreciation(): void
    {
        $car = $this->card('TB-30A-OLD', $this->extraordinary());
        $this->db->pdo()->prepare('UPDATE assets SET tax_group = NULL WHERE id = ?')->execute([$car['id']]);
        $this->withTaxEntry((int) $car['id']);
        $updated = $this->assets->update($this->supplierId, (int) $car['id'], ['tax_group' => 2])['asset'];
        self::assertSame(2, $updated['tax_group']);

        $plant = $this->card('TB-NONE', ['tax_method' => 'none', 'tax_group' => null]);
        self::assertNull($plant['tax_group']);
        $this->withTaxEntry((int) $plant['id']);
        $updated = $this->assets->update($this->supplierId, (int) $plant['id'], ['tax_group' => 4])['asset'];
        self::assertSame(4, $updated['tax_group'], 'Převzaté odpisy neodpisovaného majetku lze zařadit do skupiny.');

        $this->expectException(AssetException::class);
        $this->assets->update($this->supplierId, (int) $plant['id'], ['tax_group' => 5]);
    }

    public function testSolarFlagIsStoredOnTangibleOnly(): void
    {
        $plant = $this->card('TB-FVE', ['tax_method' => 'none', 'tax_group' => null, 'is_solar_30b' => true]);
        self::assertTrue($plant['is_solar_30b']);
        $this->withTaxEntry((int) $plant['id']);
        $off = $this->assets->update($this->supplierId, (int) $plant['id'], ['is_solar_30b' => false])['asset'];
        self::assertFalse($off['is_solar_30b'], 'Příznak § 30b nemění odpisy, jde měnit i po odpisu.');

        $this->expectException(AssetException::class);
        $this->card('TB-FVE-DNM', ['kind' => 'intangible', 'tax_method' => 'by_accounting', 'tax_group' => null,
            'asset_account_code' => '013', 'is_solar_30b' => true]);
    }
}
