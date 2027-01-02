<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Assets\AssetException;
use MyInvoice\Service\Accounting\Assets\DisposalResiduals;
use MyInvoice\Service\Accounting\AssetSale\AssetSaleVatAdjustmentService;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Jednorázová úprava odpočtu při prodeji (§ 78d, § 78da ZDPH) a limit § 24 odst. 2 písm. t) ZDP. Částky jsou spočtené ručně. */
#[Group('integration')]
final class AssetSaleVatAdjustmentTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $connection;
    private \PDO $pdo;
    private AssetSaleVatAdjustmentService $service;
    private DphPriznaniBuilder $builder;
    private int $supplier;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->connection = $container->get(Connection::class);
        $this->pdo = $this->connection->pdo();
        $this->service = $container->get(AssetSaleVatAdjustmentService::class);
        $this->builder = $container->get(DphPriznaniBuilder::class);
        $this->pdo->beginTransaction();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn());
        $this->setVatPayerAt($this->pdo, $this->supplier, '1900-01-01', true);
        $this->pdo->prepare("UPDATE supplier SET taxpayer_type = 'po', vat_period = 'monthly' WHERE id = ?")->execute([$this->supplier]);
    }

    protected function tearDown(): void
    {
        $this->pdo->rollBack();
    }

    /** @return iterable<string, array{float,int,int,string,int,string,float}> */
    public static function amounts(): iterable
    {
        // Budova 2022, DPH 2 100 000, plný odpočet, osvobozený prodej 2027: zbývá 2027 až 2031 = 5 let.
        yield 'budova osvobozeně' => [2100000.0, 100, 0, '2022-06-01', 10, '2027-03-15', -1050000.0];
        // Auto 2024 bez odpočtu, DPH 105 000, zdanitelný prodej 2026: zbývá 2026 až 2028 = 3 roky.
        yield 'auto zdanitelně' => [105000.0, 0, 100, '2024-02-01', 5, '2026-09-01', 63000.0];
        // Krácený odpočet 60 %, DPH 50 000, prodej v posledním roce lhůty: 1/5 ze 40 %.
        yield 'poslední rok lhůty' => [50000.0, 60, 100, '2022-12-31', 5, '2026-01-01', 4000.0];
        yield 'rok pořízení se počítá celý' => [50000.0, 100, 0, '2026-01-10', 5, '2026-11-01', -50000.0];
        yield 'po lhůtě' => [50000.0, 100, 0, '2021-12-31', 5, '2026-01-01', 0.0];
        yield 'rozdíl 10 bodů' => [50000.0, 90, 100, '2025-01-01', 5, '2026-01-01', 0.0];
        yield 'rozdíl 11 bodů' => [50000.0, 89, 100, '2025-01-01', 5, '2026-01-01', 4400.0];
        yield 'plný odpočet a zdanitelný prodej' => [50000.0, 100, 100, '2025-01-01', 5, '2026-01-01', 0.0];
    }

    #[DataProvider('amounts')]
    public function testAmount(float $vat, int $original, int $supply, string $acquired, int $years, string $sold, float $expected): void
    {
        self::assertSame($expected, AssetSaleVatAdjustmentService::amount($vat, $original, $supply, $acquired, $years, $sold));
    }

    public function testSavedAdjustmentGoesToLine60OfTheSaleMonthOnly(): void
    {
        $asset = $this->soldAsset('2022-06-01', '2027-03-15', '021.000');
        self::assertSame('needs_input', $this->service->forAsset($this->supplier, $asset)['state']);
        self::assertStringContainsString('§ 78d', implode(' ', $this->builder->build($this->supplier, 2027, 3)['warnings']));

        $saved = $this->service->save($this->supplier, $asset, 0, [
            $this->row(['input_vat' => 2100000, 'period_years' => 10]),
            // Významná oprava dokončená 2025: 42 000 × 8 / 10.
            $this->row(['kind' => 'repair', 'label' => 'Oprava střechy', 'acquired_on' => '2025-05-01', 'input_vat' => 42000, 'period_years' => 10]),
        ], null);
        self::assertSame(['saved', -1083600.0, [5, 8]], [$saved['state'], $saved['total'], array_column($saved['items'], 'remaining_years')]);

        $march = $this->builder->build($this->supplier, 2027, 3);
        $veta6 = simplexml_load_string($march['xml'])->DPHDP3->Veta6;
        self::assertSame(['-1083600', '-1083600', '1083600'], [(string) $veta6['uprav_odp'], (string) $veta6['odp_zocelk'], (string) $veta6['dano_da']]);
        self::assertStringNotContainsString('§ 78d', implode(' ', $march['warnings']));
        foreach ([2, 4, 12] as $month) {
            self::assertStringNotContainsString('uprav_odp', $this->builder->build($this->supplier, 2027, $month)['xml'], "Měsíc {$month}");
        }
    }

    /** Návrh z dokladů: nákup s plným odpočtem 21 000 Kč, osvobozený prodej ve druhém roce, zbývají 4 roky z 5. */
    public function testProposalComesFromPurchaseAndSaleInvoice(): void
    {
        $asset = $this->soldAsset('2026-02-01', '2027-03-15', '022.000', 100000.0);
        $one = fn (string $sql): int => (int) $this->pdo->query($sql)->fetchColumn();
        $currency = $one("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1");
        $rate = $one('SELECT id FROM vat_rates ORDER BY id LIMIT 1');
        $country = $one("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1");
        $this->pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, currency_default_id, main_email, language, is_customer, is_vendor)
            VALUES (?, 'Partner', 'Ulice 1', 'Praha', '11000', ?, ?, '', 'cs', 1, 1)")->execute([$this->supplier, $country, $currency]);
        $client = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO purchase_invoices (supplier_id, vendor_id, vendor_invoice_number, issue_date, tax_date, received_at, due_date, currency_id, status, total_without_vat, total_vat, total_with_vat, vat_deduction, vendor_snapshot, own_snapshot, created_by)
            VALUES (?, ?, 'N-1', '2026-02-01', '2026-02-01', '2026-02-01', '2026-02-15', ?, 'received', 100000, 21000, 121000, 'full', '{}', '{}', ?)")->execute([$this->supplier, $client, $currency, $one('SELECT MIN(id) FROM users')]);
        $purchase = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO purchase_invoice_items (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat)
            VALUES (?, 'Stroj', 1, 'ks', 100000, ?, 21, 100000, 21000, 121000)")->execute([$purchase, $rate]);
        $this->pdo->prepare("INSERT INTO invoices (supplier_id, invoice_type, client_id, varsymbol, issue_date, tax_date, due_date, currency_id, language, status, total_without_vat, total_vat, total_with_vat, created_by)
            VALUES (?, 'invoice', ?, '2703150001', '2027-03-15', '2027-03-15', '2027-03-29', ?, 'cs', 'issued', 50000, 0, 50000, ?)")->execute([$this->supplier, $client, $currency, $one('SELECT MIN(id) FROM users')]);
        $sale = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index, asset_id, vat_classification_code)
            VALUES (?, 'Stroj', 1, 'ks', 50000, ?, 0, 50000, 0, 50000, 0, ?, '3')")->execute([$sale, $rate, $asset]);
        $this->pdo->prepare('UPDATE assets SET purchase_invoice_id = ?, sale_invoice_id = ? WHERE id = ?')->execute([$purchase, $sale, $asset]);

        $proposal = $this->service->forAsset($this->supplier, $asset);
        self::assertSame(['proposed', 0, -16800.0], [$proposal['state'], $proposal['supply_ratio_pct'], $proposal['total']]);
        self::assertSame([21000.0, 100, 4], [$proposal['items'][0]['input_vat'], $proposal['items'][0]['original_ratio_pct'], $proposal['items'][0]['remaining_years']]);
        self::assertSame(0.0, $this->service->totalForReturn($this->supplier, '2027-03-01', '2027-03-31'), 'Nepotvrzený návrh do přiznání nejde.');
        self::assertStringContainsString('je nutné snížit odpočet o 16 800,00 Kč', implode(' ', $this->service->warningsForReturn($this->supplier, '2027-03-01', '2027-03-31')));

        $this->pdo->prepare("UPDATE purchase_invoices SET vat_deduction = 'reduced' WHERE id = ?")->execute([$purchase]);
        self::assertSame('needs_input', $this->service->forAsset($this->supplier, $asset)['state'], 'U kráceného nároku aplikace původní koeficient nehádá.');
    }

    public function testRestoredCardLeavesTheReturn(): void
    {
        $asset = $this->soldAsset('2022-06-01', '2027-03-15', '021.000');
        $this->service->save($this->supplier, $asset, 0, [$this->row(['input_vat' => 1000, 'period_years' => 10])], null);
        $this->pdo->prepare("UPDATE assets SET status = 'in_use', disposal_date = NULL, disposal_type = NULL WHERE id = ?")->execute([$asset]);
        self::assertSame(0.0, $this->service->totalForReturn($this->supplier, '2027-01-01', '2027-12-31'));
        self::assertSame('not_applicable', $this->service->forAsset($this->supplier, $asset)['state']);
    }

    public function testInvalidRowsAreRejected(): void
    {
        $asset = $this->soldAsset('2022-06-01', '2027-03-15', '021.000');
        foreach ([['original_ratio_pct' => 101], ['acquired_on' => '2027-04-01'], ['input_vat' => -1], ['period_years' => 7], ['kind' => 'repair', 'period_years' => 5]] as $bad) {
            try {
                $this->service->save($this->supplier, $asset, 0, [$this->row($bad)], null);
                self::fail(json_encode($bad));
            } catch (AssetException $e) {
                self::assertSame('validation_failed', $e->errorCode);
            }
        }
        $this->expectException(AssetException::class);
        $this->service->save($this->supplier + 100000, $asset, 0, [$this->row([])], null);
    }

    /** Pozemek se ztrátou: s.r.o. uplatní celou cenu, fyzická osoba jen příjem. Ostatní majetek bez odpisů omezuje i s.r.o. */
    public function testSaleLossOfNonDepreciableAssetIsLimited(): void
    {
        $this->soldAsset('2020-01-01', '2027-03-15', '031.000', 1000000.0, 700000.0);
        $this->soldAsset('2020-01-01', '2027-03-16', '032.000', 100000.0, 40000.0);
        $this->soldAsset('2020-01-01', '2027-03-17', '032.000', 100000.0, 150000.0);
        $this->soldAsset('2020-01-01', '2027-03-18', '032.000', 100000.0, null);
        $residuals = new DisposalResiduals($this->connection);

        $company = $residuals->forPeriod($this->supplier, '2027-01-01', '2027-12-31');
        self::assertSame([1000000.0, 40000.0, 100000.0, 100000.0], array_column($company['rows'], 'tax_deductible_value'));
        self::assertCount(2, array_filter($company['warnings'], static fn (string $w): bool => str_contains($w, 'písm. t)')));

        $this->pdo->prepare("UPDATE supplier SET taxpayer_type = 'fo' WHERE id = ?")->execute([$this->supplier]);
        self::assertSame(700000.0, $residuals->forPeriod($this->supplier, '2027-01-01', '2027-12-31')['rows'][0]['tax_deductible_value']);
    }

    /** @param array<string,mixed> $over @return array<string,mixed> */
    private function row(array $over): array
    {
        return $over + ['kind' => 'asset', 'label' => 'Budova', 'acquired_on' => '2022-06-01', 'period_years' => 10, 'input_vat' => 1000, 'original_ratio_pct' => 100];
    }

    private function soldAsset(string $acquired, string $sold, string $account, float $price = 10000000.0, ?float $salePrice = null): int
    {
        $this->pdo->prepare(
            "INSERT INTO assets (supplier_id, inventory_number, name, kind, asset_account_code, accumulated_account_code, input_price,
                                 acquisition_date, put_into_use_date, status, tax_method, disposal_date, disposal_type, disposal_price)
             VALUES (?, ?, 'Majetek', 'tangible', ?, ?, ?, ?, ?, 'disposed', 'none', ?, 'sold', ?)"
        )->execute([$this->supplier, 'P-' . bin2hex(random_bytes(4)), $account, str_starts_with($account, '03') ? null : '081.000',
            $price, $acquired, $acquired, $sold, $salePrice]);

        return (int) $this->pdo->lastInsertId();
    }
}
