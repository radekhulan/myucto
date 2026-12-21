<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Assets\AssetService;
use MyInvoice\Service\Accounting\Assets\DepreciationPostingService;
use MyInvoice\Service\Accounting\Assets\DisposalResiduals;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoReturnDataProvider;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Prodej vozidla M1 nad limitem § 30e s přerušeným odpisováním v přiznání DPPO.
 *
 * VC 3 000 000 Kč, skupina 2, rovnoměrně, zařazení 2. 1. 2024, 2025 přerušeno, prodej 1. 3. 2026.
 * Účetně 60 měsíců po 50 000 od 2/2024: do 3/2026 odepsáno 26 × 50 000 = 1 300 000, účetní ZC 1 700 000.
 * Daňová ZC podle § 30g odst. 3 ZDP 1 668 750, z odpisového plánu 2 336 250.
 */
#[Group('integration')]
final class InterruptedVehicleDisposalTest extends TestCase
{
    private Connection $db;
    private AssetService $assets;
    private DepreciationPostingService $depreciation;
    private DppoReturnDataProvider $provider;
    private int $supplierId = 0;
    private int $userId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->assets = $container->get(AssetService::class);
            $this->depreciation = $container->get(DepreciationPostingService::class);
            $this->provider = $container->get(DppoReturnDataProvider::class);
            $periods = $container->get(AccountingPeriodRepository::class);
            $seeder = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $country = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $currency = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRate = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->userId === 0 || $country === 0 || $currency === 0 || $vatRate === 0) {
            $this->markTestSkipped('Chybí základní data v DB.');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, accounting_mode)
             VALUES ("Vozidlo test s.r.o.", "Testovací 1", "Praha", "11000", ?, "vozidlo@example.com", ?, ?, "double_entry")'
        )->execute([$country, $currency, $vatRate]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $seeder->seedForSupplier($this->supplierId);
        foreach ([2024, 2025, 2026] as $year) {
            $periods->create($this->supplierId, $year, $year . '-01-01', $year . '-12-31');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testLimitedVehicleUsesResidualWithoutInterruptionInReturn(): void
    {
        [$assetId, $data, $lines] = $this->soldVehicle(['is_m1_vehicle' => true]);

        $disposal = $data['disposals'][0];
        self::assertSame(1668750.0, (float) $disposal['tax_residual_value']);
        self::assertSame(DisposalResiduals::TAX_SOURCE_SECTION_30G, $disposal['tax_residual_source']);
        self::assertSame(1700000.0, (float) $disposal['book_residual_value']);
        self::assertSame(222500.0, (float) $data['depreciation']['tax'], 'Půlodpis roku prodeje se pravidlem nemění.');
        // Účetní ZC 1 700 000 − daňová 1 668 750 zvyšuje základ; z plánu by ho 636 250 snižovalo.
        self::assertSame(31250.0, (float) $lines[40]);
        self::assertSame(0.0, (float) ($lines[160] ?? 0));
        self::assertStringContainsString('§ 30g odst. 3 ZDP', implode("\n", $data['warnings'] ?? []) . implode("\n", $data['disposal_warnings'] ?? []));

        $summary = $this->assets->planForAsset($this->assets->get($this->supplierId, $assetId))['asset_summary'];
        self::assertSame(2336250.0, $summary['tax_residual'], 'Odpisový plán karty zůstává beze změny.');
        self::assertSame(1668750.0, $summary['disposal_tax_residual']);
    }

    #[DataProvider('unlimitedVehicles')]
    public function testOtherAssetsKeepResidualFromPlan(array $card): void
    {
        [$assetId, $data, $lines] = $this->soldVehicle($card);

        self::assertSame(2336250.0, (float) $data['disposals'][0]['tax_residual_value']);
        self::assertSame(DisposalResiduals::TAX_SOURCE_ENTRIES, $data['disposals'][0]['tax_residual_source']);
        self::assertSame(636250.0, (float) $lines[160]);
        self::assertNull($this->assets->planForAsset($this->assets->get($this->supplierId, $assetId))['asset_summary']['disposal_tax_residual']);
    }

    public static function unlimitedVehicles(): iterable
    {
        yield 'není M1' => [['is_m1_vehicle' => false]];
        yield 'M1 s výjimkou' => [['is_m1_vehicle' => true, 'm1_limit_exception' => true]];
    }

    /** @return array{0:int, 1:array<string,mixed>, 2:array<int|string,mixed>} */
    private function soldVehicle(array $card): array
    {
        $created = $this->assets->create($this->supplierId, $card + [
            'inventory_number' => 'M1-001', 'name' => 'Osobní vozidlo', 'input_price' => 3000000.0,
            'acquisition_date' => '2024-01-02', 'tax_method' => 'straight', 'tax_group' => 2,
            'acc_useful_life_months' => 60,
        ], ['user_id' => $this->userId]);
        $assetId = (int) $created['asset']['id'];
        $by = ['user_id' => $this->userId, 'posted_by' => $this->userId];
        $this->assets->putIntoUse($this->supplierId, $assetId, '2024-01-02', true, $by);
        $this->depreciation->bookYear($this->supplierId, 2024, $by);
        $this->assets->pauseYear($this->supplierId, $assetId, 2025);
        $this->depreciation->bookYear($this->supplierId, 2025, $by);
        $this->assets->dispose($this->supplierId, $assetId, ['date' => '2026-03-01', 'type' => 'sold', 'price' => 1500000], $by);

        $data = $this->provider->gather($this->supplierId, 2026);
        $result = (new DppoReturnCalculator())->compute($data, [], TaxConstants::forYear(2026));
        return [$assetId, $data, array_column($result['lines'], 'value', 'line')];
    }
}
