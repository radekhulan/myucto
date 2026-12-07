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
use MyInvoice\Service\Import\InvoiceImportService;
use MyInvoice\Service\Import\IssuedImportMode;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Režim převzetí vydaných dokladů z Pohoda XML ({@see IssuedImportMode}).
 *
 * Dva nahlášené případy z převodu firmy z jiného systému:
 *
 *  1. Odběratel s IČO VYSTAVITELE. Faktura polskému odběrateli nese správné jméno, adresu
 *     a DIČ PL…, ale omylem IČO vlastní firmy. Dohledání podle IČO (karta / ARES) z něj
 *     udělalo vlastní firmu s DIČ CZ… a faktura vypadla z přiznání i ze souhrnného hlášení.
 *     Odběratelem vlastní firma jen kvůli IČO být nesmí v ŽÁDNÉM režimu.
 *  2. Sazba bez daně u plnění do zahraničí. Položka pro slovenskou firmu nese sazbu 21 %,
 *     ale daň 0. Automatický režim daň dopočítá (dosavadní chování) a upozorní; přísný
 *     převezme doklad bez daně, zemi odběratele vezme z DIČ a plnění nezařadí jako tuzemské.
 *
 * ARES a VIES běží OFFLINE (prázdné URL), registr se plní jen do cache — test nesahá
 * na síť. Syntetické firmy, IČO i DIČ; rok 2096 mimo dosah ostatních fixture, vše
 * v transakci vrácené v tearDown.
 */
#[Group('integration')]
final class IssuedImportStrictModeTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const TAX_DATE    = '2096-05-15';
    private const PERIOD_FROM = '2096-05-01';
    private const PERIOD_TO   = '2096-05-31';

    private const SUPPLIER_IC   = '12345679';
    private const SUPPLIER_DIC  = 'CZ12345679';
    private const SUPPLIER_NAME = 'Testovací vystavitel s.r.o.';

    private const PL_NAME = 'Testowy Odbiorca sp. z o.o.';
    private const PL_DIC  = 'PL1234567890';
    private const SK_NAME = 'Testovacia firma s.r.o.';
    private const SK_IC   = '87654321';
    private const SK_DIC  = 'SK2020123456';

    private Connection $db;
    private InvoiceImportService $import;
    private VatLedgerService $vatLedger;

    private int $supplierId = 0;
    private int $userId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db = $c->get(Connection::class);
            $offline = new Config([
                'ares'   => ['api' => '', 'timeout' => 5, 'cache_ttl' => 86400],
                'vies'   => ['rest_api' => '', 'wsdl' => '', 'timeout' => 8, 'cache_ttl' => 86400],
                'crpdph' => ['endpoint' => '', 'timeout' => 8, 'cache_ttl' => 86400],
            ]);
            $clients = $c->get(ClientRepository::class);
            $ares = new AresClient($offline, $this->db, new NullLogger());
            $crpdph = new CrpDphClient($offline, $this->db, new NullLogger());
            $vies = new ViesClient($offline, $this->db, new NullLogger(), $ares, $crpdph);
            $c->set(ClientResolver::class, new ClientResolver(
                $this->db, $clients, $ares, $vies, new VendorVatPayerResolver($ares, $vies, $clients),
            ));
            $this->import = $c->get(InvoiceImportService::class);
            $this->vatLedger = $c->get(VatLedgerService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($source === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier / users).');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare('UPDATE supplier SET ic = ?, dic = ?, company_name = ?, oss_enabled = 0 WHERE id = ?')
            ->execute([self::SUPPLIER_IC, self::SUPPLIER_DIC, self::SUPPLIER_NAME, $this->supplierId]);
        $this->setVatPayerAt($pdo, $this->supplierId, '1900-01-01', true);
        foreach ([['CZK', 'Kč', true], ['EUR', '€', false]] as [$code, $symbol, $default]) {
            $pdo->prepare(
                'INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
                 VALUES (?, ?, ?, ?, ?, ?, 2, 1, ?)'
            )->execute([$this->supplierId, $code, $code, $symbol, $code, $code, $default ? 1 : 0]);
        }
        $pdo->prepare(
            'INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE rate = VALUES(rate)'
        )->execute([self::TAX_DATE, 'EUR', 25.0]);

        // ARES pod IČO vystavitele vrací vystavitele — přesně to, co z polského odběratele
        // udělalo vlastní firmu.
        $pdo->prepare(
            'INSERT INTO ares_cache (ic, payload, fetched_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), fetched_at = NOW()'
        )->execute([self::SUPPLIER_IC, json_encode([
            'normalization_version' => AresClient::NORMALIZATION_VERSION,
            'found' => true,
            'data'  => [
                'company_name' => self::SUPPLIER_NAME,
                'ic'           => self::SUPPLIER_IC,
                'dic'          => self::SUPPLIER_DIC,
                'street'       => 'Vystavitelská 1',
                'city'         => 'Praha',
                'zip'          => '11000',
                'country_iso2' => 'CZ',
                'is_vat_payer' => true,
            ],
        ], JSON_UNESCAPED_UNICODE)]);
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
     * Případ 1, OBA režimy: odběratel s IČO vystavitele nesmí skončit jako vlastní firma.
     * FAIL-BEFORE: odběratelem byla karta z ARES (jméno vystavitele, DIČ CZ…, země CZ)
     * a řádek bez daně neměl klasifikaci, takže chyběl v přiznání i v souhrnném hlášení.
     */
    public function testCustomerWithIssuerIcIsNeverTheIssuerInAutoMode(): void
    {
        $this->assertCustomerWithIssuerIcKeptFromDocument(IssuedImportMode::AUTO, '26PL0001');
    }

    public function testCustomerWithIssuerIcIsNeverTheIssuerInStrictMode(): void
    {
        $this->assertCustomerWithIssuerIcKeptFromDocument(IssuedImportMode::STRICT, '26PL0002');
    }

    /**
     * Případ 1, přísný režim obecně: karta pod IČO z dokladu je JINÁ firma (jiné DIČ i jméno).
     * Automatický režim páruje podle IČO jako dosud, přísný převezme odběratele podle dokladu
     * a nesoulad ohlásí. FAIL-BEFORE: přísný režim neexistoval, doklad dostal cizí kartu.
     */
    public function testStrictModeDoesNotPairByIcWhenDocumentContradictsTheCard(): void
    {
        $foreign = $this->client('Jiná tuzemská firma s.r.o.', 'CZ', '25596641', 'CZ25596641');

        $auto = $this->importOne($this->pohodaZeroRated('26PL0003', '25596641'), IssuedImportMode::AUTO);
        self::assertSame('created', $auto['status'], (string) ($auto['reason'] ?? ''));
        self::assertSame($foreign, (int) $auto['client_id'], 'Automatický režim páruje podle IČO beze změny.');

        $strict = $this->importOne($this->pohodaZeroRated('26PL0004', '25596641'), IssuedImportMode::STRICT);
        self::assertSame('created', $strict['status'], (string) ($strict['reason'] ?? ''));
        self::assertNotSame($foreign, (int) $strict['client_id'], 'Přísný režim nesmí doklad přiřadit kartě, kterou doklad vyvrací.');
        $card = $this->clientCard((int) $strict['client_id']);
        self::assertSame(self::PL_NAME, $card['company_name']);
        self::assertSame(self::PL_DIC, $card['dic']);
        self::assertSame('PL', $card['iso2']);
        self::assertStringContainsString('Nesoulad IČO a údajů odběratele', implode("\n", $strict['warnings']));
    }

    /**
     * Případ 2, automatický režim: dosavadní chování (daň se dopočítá ze sazby), ale nově
     * s varováním. FAIL-BEFORE: rozpor sazby a daně v reportu chyběl úplně.
     */
    public function testAutoModeRecomputesVatButWarnsAboutZeroVatInFile(): void
    {
        $r = $this->importOne($this->pohodaSlovakZeroVat('26SK0001'), IssuedImportMode::AUTO);
        self::assertSame('created', $r['status'], (string) ($r['reason'] ?? ''));

        $invoice = $this->invoice((int) $r['invoice_id']);
        self::assertEqualsWithDelta(157.5, (float) $invoice['total_vat'], 0.001);
        self::assertEqualsWithDelta(907.5, (float) $invoice['total_with_vat'], 0.001);
        self::assertStringContainsString('ale daň 750,00 je nulová', implode("\n", $r['warnings']));
    }

    /**
     * Případ 2, přísný režim: částky přesně podle souboru (DPH 0, celkem 750), země SK
     * z DIČ, plnění zařazené jako dodání zboží do JČS, ne tuzemské. FAIL-BEFORE: daň
     * 157,50, celkem 907,50, odběratel v ČR a řádek na ř. 1 přiznání (kód 1).
     */
    public function testStrictModeKeepsZeroVatAndForeignCountryFromDocument(): void
    {
        $r = $this->importOne($this->pohodaSlovakZeroVat('26SK0002'), IssuedImportMode::STRICT);
        self::assertSame('created', $r['status'], (string) ($r['reason'] ?? ''));
        $invoiceId = (int) $r['invoice_id'];

        $invoice = $this->invoice($invoiceId);
        self::assertEqualsWithDelta(0.0, (float) $invoice['total_vat'], 0.001, 'Daň se nesmí dopočítat.');
        self::assertEqualsWithDelta(750.0, (float) $invoice['total_with_vat'], 0.001);

        $card = $this->clientCard((int) $r['client_id']);
        self::assertSame('SK', $card['iso2'], 'Země odběratele z DIČ dokladu, ne výchozí ČR.');
        self::assertSame(self::SK_DIC, $card['dic']);

        $codes = $this->ledgerCodes($invoiceId);
        self::assertNotEmpty($codes, 'Doklad v evidenci DPH chybí — pak test netvrdí nic.');
        self::assertNotContains('1', $codes, 'Plnění do zahraničí nesmí být tuzemské (ř. 1, A.4).');
        self::assertSame(['20'], array_values(array_unique($codes)), 'Dodání zboží do JČS (ř. 20, souhrnné hlášení).');

        $warnings = implode("\n", $r['warnings']);
        self::assertStringContainsString('daň jsme nedopočítávali', $warnings);
        self::assertStringContainsString('dodání zboží do jiného členského státu', $warnings);
        self::assertStringContainsString('prefixu jeho DIČ (SK)', implode("\n", $r['notes']));
    }

    // ── pomocné ──────────────────────────────────────────────────────────────

    private function assertCustomerWithIssuerIcKeptFromDocument(string $mode, string $number): void
    {
        $r = $this->importOne($this->pohodaZeroRated($number, self::SUPPLIER_IC), $mode);
        self::assertSame('created', $r['status'], (string) ($r['reason'] ?? ''));

        $card = $this->clientCard((int) $r['client_id']);
        self::assertSame(self::PL_NAME, $card['company_name'], 'Odběratelem se stala vlastní firma.');
        self::assertSame(self::PL_DIC, $card['dic']);
        self::assertSame('PL', $card['iso2']);
        self::assertNotSame(self::SUPPLIER_IC, (string) $card['ic']);

        $codes = $this->ledgerCodes((int) $r['invoice_id']);
        self::assertSame(['20'], array_values(array_unique($codes)),
            'Dodání zboží polskému plátci patří na ř. 20 a do souhrnného hlášení.');
        self::assertStringContainsString('IČO vaší vlastní firmy', implode("\n", $r['warnings']));
    }

    /** @return array<string,mixed> */
    private function importOne(string $xml, string $mode): array
    {
        $out = $this->import->importBundle(
            [['name' => 'doklady.xml', 'content' => $xml]],
            $this->supplierId,
            $this->userId,
            'issued',
            null,
            null,
            'draft',
            null,
            $mode,
        );
        self::assertCount(1, $out['results']);

        return $out['results'][0] + ['warnings' => [], 'notes' => []];
    }

    /** @return array<string,mixed> */
    private function invoice(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM invoices WHERE id = ?');
        $stmt->execute([$id]);

        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed> */
    private function clientCard(int $id): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT c.*, UPPER(co.iso2) AS iso2 FROM clients c LEFT JOIN countries co ON co.id = c.country_id WHERE c.id = ?'
        );
        $stmt->execute([$id]);

        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @return list<string> klasifikační kódy řádků dokladu v kanonické evidenci DPH */
    private function ledgerCodes(int $invoiceId): array
    {
        $codes = [];
        foreach ($this->vatLedger->rows($this->supplierId, self::PERIOD_FROM, self::PERIOD_TO) as $row) {
            if (($row['source'] ?? '') === 'sale' && (int) ($row['invoice_id'] ?? 0) === $invoiceId) {
                $codes[] = (string) ($row['code'] ?? '');
            }
        }

        return $codes;
    }

    private function client(string $name, string $iso2, ?string $ic, ?string $dic): int
    {
        $pdo = $this->db->pdo();
        $countryId = (int) ($pdo->query("SELECT id FROM countries WHERE UPPER(iso2) = '" . $iso2 . "' LIMIT 1")->fetchColumn() ?: 0);
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, ic, dic, street, city, zip, country_id, language,
                                  currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, ?, ?, "Testovací 1", "Praha", "11000", ?, "cs",
                     (SELECT id FROM currencies WHERE supplier_id = ? AND code = "CZK"), 1, 0)'
        )->execute([$this->supplierId, $name, $ic, $dic, $countryId ?: null, $this->supplierId]);

        return (int) $pdo->lastInsertId();
    }

    /** Faktura polskému plátci bez daně (dodání zboží do JČS), IČO odběratele volitelné. */
    private function pohodaZeroRated(string $number, string $customerIc): string
    {
        $ic = self::SUPPLIER_IC;
        $name = self::PL_NAME;
        $dic = self::PL_DIC;
        $date = self::TAX_DATE;

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <dat:dataPack xmlns:dat="http://www.stormware.cz/schema/version_2/data.xsd"
                          xmlns:inv="http://www.stormware.cz/schema/version_2/invoice.xsd"
                          xmlns:typ="http://www.stormware.cz/schema/version_2/type.xsd"
                          version="2.0" ico="{$ic}">
              <dat:dataPackItem version="2.0">
                <inv:invoice version="2.0">
                  <inv:invoiceHeader>
                    <inv:invoiceType>issuedInvoice</inv:invoiceType>
                    <inv:number><typ:numberRequested>{$number}</typ:numberRequested></inv:number>
                    <inv:symVar>{$number}</inv:symVar>
                    <inv:date>{$date}</inv:date>
                    <inv:dateTax>{$date}</inv:dateTax>
                    <inv:dateDue>2096-06-15</inv:dateDue>
                    <inv:text>Dodání zboží do Polska</inv:text>
                    <inv:partnerIdentity>
                      <typ:address>
                        <typ:company>{$name}</typ:company>
                        <typ:ico>{$customerIc}</typ:ico>
                        <typ:dic>{$dic}</typ:dic>
                        <typ:street>Ulica 1</typ:street>
                        <typ:city>Warszawa</typ:city>
                        <typ:zip>00-001</typ:zip>
                        <typ:country><typ:ids>PL</typ:ids></typ:country>
                      </typ:address>
                    </inv:partnerIdentity>
                  </inv:invoiceHeader>
                  <inv:invoiceDetail>
                    <inv:invoiceItem>
                      <inv:text>Zboží</inv:text>
                      <inv:quantity>1</inv:quantity>
                      <inv:unit>kg</inv:unit>
                      <inv:rateVAT>none</inv:rateVAT>
                      <inv:homeCurrency>
                        <typ:unitPrice>1000</typ:unitPrice>
                        <typ:price>1000</typ:price>
                        <typ:priceVAT>0</typ:priceVAT>
                        <typ:priceSum>1000</typ:priceSum>
                      </inv:homeCurrency>
                    </inv:invoiceItem>
                  </inv:invoiceDetail>
                  <inv:invoiceSummary>
                    <inv:homeCurrency>
                      <typ:priceNone>1000</typ:priceNone>
                    </inv:homeCurrency>
                  </inv:invoiceSummary>
                </inv:invoice>
              </dat:dataPackItem>
            </dat:dataPack>
            XML;
    }

    /**
     * Faktura slovenské firmě v EUR: položka se sazbou 21 %, ale s nulovou daní, země
     * odběratele v dokladu chybí (nese ji jen DIČ SK…).
     */
    private function pohodaSlovakZeroVat(string $number): string
    {
        $ic = self::SUPPLIER_IC;
        $name = self::SK_NAME;
        $skIc = self::SK_IC;
        $dic = self::SK_DIC;
        $date = self::TAX_DATE;

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <dat:dataPack xmlns:dat="http://www.stormware.cz/schema/version_2/data.xsd"
                          xmlns:inv="http://www.stormware.cz/schema/version_2/invoice.xsd"
                          xmlns:typ="http://www.stormware.cz/schema/version_2/type.xsd"
                          version="2.0" ico="{$ic}">
              <dat:dataPackItem version="2.0">
                <inv:invoice version="2.0">
                  <inv:invoiceHeader>
                    <inv:invoiceType>issuedInvoice</inv:invoiceType>
                    <inv:number><typ:numberRequested>{$number}</typ:numberRequested></inv:number>
                    <inv:symVar>{$number}</inv:symVar>
                    <inv:date>{$date}</inv:date>
                    <inv:dateTax>{$date}</inv:dateTax>
                    <inv:dateDue>2096-06-15</inv:dateDue>
                    <inv:text>Dodání zboží na Slovensko</inv:text>
                    <inv:partnerIdentity>
                      <typ:address>
                        <typ:company>{$name}</typ:company>
                        <typ:ico>{$skIc}</typ:ico>
                        <typ:dic>{$dic}</typ:dic>
                        <typ:street>Testovacia 1</typ:street>
                        <typ:city>Bratislava</typ:city>
                        <typ:zip>811 01</typ:zip>
                      </typ:address>
                    </inv:partnerIdentity>
                  </inv:invoiceHeader>
                  <inv:invoiceDetail>
                    <inv:invoiceItem>
                      <inv:text>Zboží</inv:text>
                      <inv:quantity>1</inv:quantity>
                      <inv:unit>kg</inv:unit>
                      <inv:rateVAT>high</inv:rateVAT>
                      <inv:percentVAT>21</inv:percentVAT>
                      <inv:foreignCurrency>
                        <typ:unitPrice>750</typ:unitPrice>
                        <typ:price>750</typ:price>
                        <typ:priceVAT>0</typ:priceVAT>
                        <typ:priceSum>750</typ:priceSum>
                      </inv:foreignCurrency>
                    </inv:invoiceItem>
                  </inv:invoiceDetail>
                  <inv:invoiceSummary>
                    <inv:foreignCurrency>
                      <typ:currency><typ:ids>EUR</typ:ids></typ:currency>
                      <typ:rate>25</typ:rate>
                      <typ:amount>1</typ:amount>
                      <typ:priceSum>750</typ:priceSum>
                    </inv:foreignCurrency>
                  </inv:invoiceSummary>
                </inv:invoice>
              </dat:dataPackItem>
            </dat:dataPack>
            XML;
    }
}
