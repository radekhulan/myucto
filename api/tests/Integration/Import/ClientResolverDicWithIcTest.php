<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Service\Ares\AresClient;
use MyInvoice\Service\Ares\CrpDphClient;
use MyInvoice\Service\Ares\VendorVatPayerResolver;
use MyInvoice\Service\Ares\ViesClient;
use MyInvoice\Service\Import\ClientResolver;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Párování partnera při importu: IČO z dokladu, které žádná karta nemá, nesmí zablokovat
 * hledání podle DIČ, a zahraniční identifikátor se na nové kartě nevede jako IČO.
 * ClientResolver je složený ručně nad offline ARES/VIES (viz ClientResolverDuplicateNormalizationTest).
 */
#[Group('integration')]
final class ClientResolverDicWithIcTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private ClientResolver $resolver;
    private ClientRepository $clients;

    private int $supplierId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db      = $c->get(Connection::class);
            $this->clients = $c->get(ClientRepository::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $offlineConfig = new Config([
            'ares'   => ['api' => '', 'timeout' => 5, 'cache_ttl' => 86400],
            'vies'   => ['rest_api' => '', 'wsdl' => '', 'timeout' => 8, 'cache_ttl' => 86400],
            'crpdph' => ['endpoint' => '', 'timeout' => 8, 'cache_ttl' => 86400],
        ]);
        $ares = new AresClient($offlineConfig, $this->db, new NullLogger());
        $crpdph = new CrpDphClient($offlineConfig, $this->db, new NullLogger());
        $vies = new ViesClient($offlineConfig, $this->db, new NullLogger(), $ares, $crpdph);
        $vatPayer = new VendorVatPayerResolver($ares, $vies, $this->clients);
        $this->resolver = new ClientResolver($this->db, $this->clients, $ares, $vies, $vatPayer);

        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($source === 0) {
            $this->markTestSkipped('Chybí základní data (supplier).');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);

        // Izolovaný dodavatel je klon jen řádku `supplier` — měny jsou per tenant
        // (ClientRepository::create() dohledává currency_default_id přes CZK kód).
        $pdo->prepare(
            'INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
             VALUES (?, "CZK", "CZK", "Kč", "CZK", "CZK", 2, 1, 1)'
        )->execute([$this->supplierId]);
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

    /**
     * Karta založená dřív jen podle DIČ (bez IČO). Doklad nese IČO i DIČ: hledání podle
     * IČO nenajde nic a dřív se tím hledání podle DIČ přeskočilo, vznikla duplicita.
     * Shodné české IČO (DIČ = CZ + IČO) se na kartu doplní.
     */
    public function testCardWithoutIcIsFoundByDicAndGetsConsistentIc(): void
    {
        $existingId = $this->clients->create([
            'company_name' => 'Dodavatel jen s DIČ s.r.o.',
            'dic'          => 'CZ27000001',
            'street'       => 'Ulice 1', 'city' => 'Praha', 'zip' => '11000',
        ], $this->supplierId);

        $result = $this->resolver->resolve([
            'company_name' => 'Dodavatel jen s DIČ s.r.o.',
            'ic'           => '27000001',
            'dic'          => 'CZ27000001',
        ], $this->supplierId);

        self::assertFalse($result['created'], 'Karta bez IČO se musí najít podle DIČ.');
        self::assertSame($existingId, $result['id']);
        self::assertSame('27000001', $this->column($existingId, 'ic'));
    }

    /** IČO, které DIČ karty nepotvrzuje, se na kartu nezapíše, jen se ohlásí. */
    public function testInconsistentIcIsNotWrittenToCardFoundByDic(): void
    {
        $existingId = $this->clients->create([
            'company_name' => 'Skupinový člen s.r.o.',
            'dic'          => 'CZ69900001',
            'street'       => 'Ulice 2', 'city' => 'Brno', 'zip' => '60200',
        ], $this->supplierId);

        $result = $this->resolver->resolve([
            'company_name' => 'Skupinový člen s.r.o.',
            'ic'           => '27000002',
            'dic'          => 'CZ69900001',
        ], $this->supplierId);

        self::assertSame($existingId, $result['id']);
        self::assertNull($this->column($existingId, 'ic'));
        self::assertStringContainsString('nemá IČO', implode(' ', $result['warnings'] ?? []));
    }

    /** Sdílené DIČ (skupinová registrace) nesmí spárovat kartu s jiným IČO. */
    public function testDicDoesNotMatchCardWithDifferentIc(): void
    {
        $this->clients->create([
            'company_name' => 'Člen skupiny A s.r.o.',
            'ic'           => '27000003',
            'dic'          => 'CZ69900002',
            'street'       => 'Ulice 3', 'city' => 'Ostrava', 'zip' => '70200',
        ], $this->supplierId);

        $result = $this->resolver->resolve([
            'company_name' => 'Člen skupiny B s.r.o.',
            'ic'           => '27000004',
            'dic'          => 'CZ69900002',
        ], $this->supplierId);

        self::assertTrue($result['created'], 'Jiné IČO pod stejným DIČ je jiná firma.');
    }

    /** Číslice zahraničního DIČ vrácené jako IČO se na novou kartu jako IČO neuloží. */
    public function testForeignVatDigitsAreNotStoredAsIc(): void
    {
        $result = $this->resolver->resolve([
            'company_name' => 'Fixture Handels GmbH',
            'ic'           => '12345678',
            'dic'          => 'ATU12345678',
            'country_iso2' => 'AT',
        ], $this->supplierId);

        self::assertTrue($result['created']);
        self::assertNull($this->column($result['id'], 'ic'));
        self::assertSame('ATU12345678', $this->column($result['id'], 'dic'));
    }

    /**
     * Identifikátor delší než 8 číslic jde do národního daňového čísla a další doklad
     * téhož dodavatele najde kartu i tak.
     */
    public function testLongForeignIdentifierIsStoredAsTaxNumberAndMatchedAgain(): void
    {
        $vendor = ['company_name' => 'Fixture külföldi Kft.', 'ic' => '12345678902', 'country_iso2' => 'HU'];
        $first = $this->resolver->resolve($vendor, $this->supplierId);
        self::assertTrue($first['created']);
        self::assertNull($this->column($first['id'], 'ic'));
        self::assertSame('12345678902', $this->column($first['id'], 'tax_number'));

        $second = $this->resolver->resolve($vendor + ['company_name' => 'Jiný zápis názvu'], $this->supplierId);
        self::assertFalse($second['created']);
        self::assertSame($first['id'], $second['id']);
    }

    public function testStorableIc(): void
    {
        self::assertSame('27000001', ClientResolver::storableIc('27000001', ['CZ27000001']));
        self::assertSame('12345678', ClientResolver::storableIc('12345678', ['SK2022638992']));
        self::assertNull(ClientResolver::storableIc('12345678', ['DK12345678']));
        self::assertNull(ClientResolver::storableIc('123456789', []));
        self::assertNull(ClientResolver::storableIc(null, []));
    }

    private function column(int $id, string $column): ?string
    {
        $stmt = $this->db->pdo()->prepare("SELECT {$column} FROM clients WHERE id = ?");
        $stmt->execute([$id]);
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? null : (string) $v;
    }
}
