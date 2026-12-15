<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Migration\Shared\PartnerIdentityMatcher;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Párování partnera převodu na existující kontakt: izolovaná firma v transakci s rollbackem.
 */
#[Group('integration')]
final class SharedPartnerIdentityMatcherTest extends TestCase
{
    private Connection $db;
    private PartnerIdentityMatcher $matcher;
    private int $supplierId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->matcher = $container->get(PartnerIdentityMatcher::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($currencyId === 0 || $vatRateId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data (currency/vat_rate/country) v DB.');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, ic, default_currency_id, default_vat_rate_id)
             VALUES ("Syntetická firma partneři", "Účetní 1", "Brno", "60200", ?, "partneri@example.invalid", "00000019", ?, ?)'
        )->execute([$czId, $currencyId, $vatRateId]);
        $this->supplierId = (int) $pdo->lastInsertId();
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

    public function testIndexNormalizesIcoAndKeepsOldestActiveContact(): void
    {
        $first = $this->client('Syntetický partner A', '1234567');
        $this->client('Syntetický partner A duplicitní', '01234567');
        $archived = $this->client('Archivovaný', '45274649', archived: true);
        $this->client('Bez IČO', null);
        $this->client('Nečíselné IČO', 'ABC');

        $index = $this->matcher->clientsByIco($this->supplierId);

        self::assertSame($first, $index['01234567'] ?? null);
        self::assertArrayNotHasKey('45274649', $index, "archivovaný kontakt {$archived} se nepáruje");
        self::assertArrayNotHasKey('', $index);
        self::assertCount(1, $index);
    }

    public function testSingleIcoLookupNormalizesStoredValue(): void
    {
        $this->client('Archivovaný', '012 34 567', archived: true);
        $first = $this->client('Syntetický partner D', '123 45 67');
        $this->client('Syntetický partner D duplicitní', '01234567');

        self::assertSame(['id' => $first, 'dic' => ''], $this->matcher->clientByIco($this->supplierId, '01234567'));
        self::assertSame($first, $this->matcher->clientByIco($this->supplierId, '1234567')['id'] ?? null);
        self::assertNull($this->matcher->clientByIco($this->supplierId, '45274649'));
        self::assertNull($this->matcher->clientByIco($this->supplierId, ''));
    }

    public function testNameMatchIsExactAndSkipsArchived(): void
    {
        $this->client('Syntetický partner B', null, archived: true);
        $active = $this->client('Syntetický partner B', null);

        self::assertSame($active, $this->matcher->clientByName($this->supplierId, 'Syntetický partner B'));
        self::assertNull($this->matcher->clientByName($this->supplierId, 'Syntetický partner'));
    }

    public function testFillMissingOnlyFillsBlanks(): void
    {
        $id = $this->client('Syntetický partner C', '01234567', street: '-', phone: '+420 000 000 001');
        $this->matcher->fillMissing($this->supplierId, $id, [
            'dic' => 'cz 01234567', 'street' => 'Nová 1', 'city' => 'Praha', 'zip' => '110 00',
            'email' => 'c@example.invalid', 'phone' => '+420 000 000 999',
        ]);

        $row = $this->db->pdo()->query("SELECT dic, is_vat_payer, street, city, zip, main_email, phone FROM clients WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $row['is_vat_payer'] = (int) $row['is_vat_payer'];
        self::assertSame(['dic' => 'CZ01234567', 'is_vat_payer' => 1, 'street' => 'Nová 1', 'city' => 'Brno', 'zip' => '11000',
            'main_email' => 'c@example.invalid', 'phone' => '+420 000 000 001'], $row);
    }

    public function testVatIdMatchNormalizesStoredValueAndSkipsConflictingIco(): void
    {
        $this->client('Archivovaný zahraniční', null, archived: true, dic: 'DE123456789');
        $foreign = $this->client('Synthetic Supplier GmbH', null, dic: 'de 123 456 789');
        $withIco = $this->client('Syntetický plátce', '45274649', dic: 'CZ45274649');

        self::assertSame($foreign, $this->matcher->clientByVatId($this->supplierId, 'DE123456789'));
        self::assertSame($foreign, $this->matcher->clientByVatId($this->supplierId, 'de-123456789', '01234567'), 'kontakt bez IČO konfliktní není');
        self::assertSame($withIco, $this->matcher->clientByVatId($this->supplierId, 'CZ45274649'));
        self::assertSame($withIco, $this->matcher->clientByVatId($this->supplierId, 'CZ45274649', '45274649'));
        self::assertNull($this->matcher->clientByVatId($this->supplierId, 'CZ45274649', '01234567'), 'jiné IČO = jiný subjekt');
        self::assertNull($this->matcher->clientByVatId($this->supplierId, 'AT987654321'));
        self::assertNull($this->matcher->clientByVatId($this->supplierId, ''));
        self::assertNull($this->matcher->clientByVatId($this->supplierId, 'SKUPINOVE_DPH'));
    }

    public function testVatIdMatchRefusesAmbiguousAndVatGroupIds(): void
    {
        $this->client('Člen skupiny A', '01234567', dic: 'CZ699000017');
        self::assertNull($this->matcher->clientByVatId($this->supplierId, 'CZ699000017'), 'DIČ skupiny DPH subjekt neurčí');

        $this->client('Syntetický partner E', '45274649', dic: 'SK2020000004');
        $this->client('Syntetický partner F', '25596641', dic: 'SK2020000004');
        self::assertNull($this->matcher->clientByVatId($this->supplierId, 'SK2020000004'), 'DIČ vedou kontakty s různými IČO');
        self::assertNotNull($this->matcher->clientByVatId($this->supplierId, 'SK2020000004', '25596641'));
    }

    public function testVatIdSharedByRenamedCardsPrefersSameName(): void
    {
        $old = $this->client('Synthetic Alt GmbH', null, dic: 'AT U12345678');
        $renamed = $this->client('Synthetic Neu GmbH', null, dic: 'ATU12345678');

        self::assertSame($renamed, $this->matcher->clientByVatId($this->supplierId, 'ATU12345678', '', 'synthetic neu gmbh'));
        self::assertSame($old, $this->matcher->clientByVatId($this->supplierId, 'ATU12345678', '', 'Synthetic Alt GmbH'));
        self::assertSame($old, $this->matcher->clientByVatId($this->supplierId, 'ATU12345678', '', 'Jiný název'), 'bez shody názvu nejstarší kontakt');
        self::assertSame($old, $this->matcher->clientByVatId($this->supplierId, 'ATU12345678'));
    }

    public function testFillMissingForeignVatIdKeepsVatPayerFlag(): void
    {
        $id = $this->client('Synthetic Supplier GmbH', null, vatPayer: false);
        $this->matcher->fillMissing($this->supplierId, $id, [
            'dic' => 'DE123456789', 'street' => '', 'city' => '', 'zip' => '', 'email' => '', 'phone' => '',
        ]);

        $row = $this->db->pdo()->query("SELECT dic, is_vat_payer FROM clients WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['dic' => 'DE123456789', 'is_vat_payer' => 0], ['dic' => $row['dic'], 'is_vat_payer' => (int) $row['is_vat_payer']]);
    }

    private function client(string $name, ?string $ico, bool $archived = false, string $street = 'Stará 2', string $phone = '', ?string $dic = null, bool $vatPayer = true): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, ic, dic, is_vat_payer, street, city, zip, country_id, currency_default_id, phone, archived_at)
             SELECT ?, ?, ?, ?, ?, ?, "Brno", "-", country_id, default_currency_id, ?, ? FROM supplier WHERE id = ?'
        )->execute([$this->supplierId, $name, $ico, $dic, $vatPayer ? 1 : 0, $street, $phone !== '' ? $phone : null, $archived ? '2020-01-01 00:00:00' : null, $this->supplierId]);
        return (int) $pdo->lastInsertId();
    }
}
