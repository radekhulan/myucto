<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Tax\Return\DppoReturnDataProvider;
use MyInvoice\Service\Tax\Return\NonDeductibleCostsService;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Nové podklady pro DPPDP9 VetaF/VetaD/VetaNP (chybějící věty zjištěné porovnáním s reálně
 * podaným přiznáním, viz DppoXmlBuilder): rozpad daňových odpisů podle odpisové skupiny
 * (tabulka B), příznak transakcí se spojenou osobou (spoj_zahr) a výchozí bankovní účet
 * (VetaNP — žádost o vrácení přeplatku). Vlastní minimální schéma, ať se nesahá do sdíleného
 * `createSchema()` v {@see DppoReturnDataProviderTest}.
 */
final class DppoReturnDataProviderNewFieldsTest extends TestCase
{
    private PDO $pdo;
    private DppoReturnDataProvider $provider;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->createSchema();
        \MyInvoice\Tests\Support\AccountDefinitionSqliteFixture::install($this->pdo);

        $config = $this->createStub(\MyInvoice\Infrastructure\Config\Config::class);
        $db = new Connection($config);
        (new \ReflectionClass($db))->getProperty('pdo')->setValue($db, $this->pdo);
        $this->provider = new DppoReturnDataProvider(
            $db,
            new AccountingPeriodRepository($db),
            new NonDeductibleCostsService($db),
        );

        $this->pdo->exec("INSERT INTO accounting_periods (id, supplier_id, fiscal_year, starts_on, ends_on, status, closed_at, created_at, row_version) VALUES (1,1,2025,'2025-01-01','2025-12-31','open',NULL,'2025-01-01',1)");
    }

    public function testDepreciationByGroupSplitsByTaxGroupKindAndFlagsUnclassified(): void
    {
        $this->asset(1, 'tangible', 1);
        $this->asset(2, 'tangible', 1);
        $this->asset(3, 'tangible', 3);
        $this->asset(4, 'intangible', null);
        $this->asset(5, 'tangible', null); // bez odpisové skupiny — unclassified

        $this->depreciation(1, 1, 'tax', 2025, 1000.0);
        $this->depreciation(2, 2, 'tax', 2025, 500.0);
        $this->depreciation(3, 3, 'tax', 2025, 2000.0);
        $this->depreciation(4, 4, 'tax', 2025, 300.0);
        $this->depreciation(5, 5, 'tax', 2025, 700.0);
        // accounting odpisy se do tabulky B nepočítají — musí se ignorovat.
        $this->depreciation(6, 1, 'accounting', 2025, 999.0);

        $result = $this->provider->gather(1, 2025);

        self::assertSame(1500.0, $result['depreciation_by_group']['tangible'][1]);
        self::assertSame(2000.0, $result['depreciation_by_group']['tangible'][3]);
        self::assertArrayNotHasKey(2, $result['depreciation_by_group']['tangible']);
        self::assertSame(300.0, $result['depreciation_by_group']['intangible']);
        self::assertSame(700.0, $result['depreciation_by_group']['unclassified']);
    }

    public function testIntangibleAcquiredFrom2021IsSeparatedFromParagraph32a(): void
    {
        $this->asset(1, 'intangible', null, '2020-12-31');
        $this->asset(2, 'intangible', null, '2021-01-01');
        $this->asset(3, 'intangible', null, '2023-06-15');
        $this->asset(4, 'tangible', 2, '2023-06-15');

        $this->depreciation(1, 1, 'tax', 2025, 400.0);
        $this->depreciation(2, 2, 'tax', 2025, 1000.0);
        $this->depreciation(3, 3, 'tax', 2025, 250.0);
        $this->depreciation(4, 4, 'tax', 2025, 900.0);

        $byGroup = $this->provider->gather(1, 2025)['depreciation_by_group'];

        self::assertSame(400.0, $byGroup['intangible'], 'ř. 10 jen nehmotný majetek pořízený před rokem 2021 (§ 32a)');
        self::assertSame(1250.0, $byGroup['intangible_from_2021'], 'ř. 12 nehmotný majetek pořízený od roku 2021 (§ 24/2/v)');
        self::assertSame(900.0, $byGroup['tangible'][2]);
        self::assertSame(0.0, $byGroup['unclassified']);
    }

    public function testExtraordinaryAndSolarCardsGoToTheirTableBRows(): void
    {
        $this->asset(1, 'tangible', null, '2025-02-01', 'extraordinary');
        $this->asset(2, 'tangible', 1, '2025-02-01', 'extraordinary');
        $this->asset(3, 'tangible', null, '2023-05-01', 'none', true);
        $this->asset(4, 'tangible', 4, '2023-05-01', 'straight', true);
        $this->asset(5, 'tangible', null, '2023-05-01', 'none');

        $this->depreciation(1, 1, 'tax', 2025, 600.0);
        $this->depreciation(2, 2, 'tax', 2025, 50.0);
        $this->depreciation(3, 3, 'tax', 2025, 2000.0);
        $this->depreciation(4, 4, 'tax', 2025, 300.0);
        $this->depreciation(5, 5, 'tax', 2025, 70.0);

        $byGroup = $this->provider->gather(1, 2025)['depreciation_by_group'];

        self::assertSame(600.0, $byGroup['tangible'][2], '§ 30a bez skupiny na řádku 2. skupiny');
        self::assertSame(50.0, $byGroup['tangible'][1], '§ 30a s 1. skupinou');
        self::assertSame(2300.0, $byGroup['solar_30b'], 'fotovoltaika § 30b na ř. 9 bez ohledu na skupinu');
        self::assertArrayNotHasKey(4, $byGroup['tangible']);
        self::assertSame(70.0, $byGroup['unclassified']);
    }

    public function testRelatedPartyCountryFlagNoneWhenNoTransactions(): void
    {
        $result = $this->provider->gather(1, 2025);
        self::assertSame('N', $result['related_party_country_flag']);
    }

    public function testRelatedPartyCountryFlagDomesticOnly(): void
    {
        $this->country(1, 'CZ');
        $this->client(1, 1, 1, 1); // related_party=1, country CZ
        $this->invoice(1, 1, 1, 'issued', '2025-06-01', 1000.0);

        $result = $this->provider->gather(1, 2025);
        self::assertSame('T', $result['related_party_country_flag']);
    }

    public function testRelatedPartyCountryFlagForeignOnly(): void
    {
        $this->country(2, 'DE');
        $this->client(2, 1, 2, 1);
        $this->purchaseInvoice(1, 1, 2, '2025-06-01', 500.0);

        $result = $this->provider->gather(1, 2025);
        self::assertSame('Z', $result['related_party_country_flag']);
    }

    public function testRelatedPartyCountryFlagBothDomesticAndForeign(): void
    {
        $this->country(1, 'CZ');
        $this->country(2, 'DE');
        $this->client(1, 1, 1, 1);
        $this->client(2, 1, 2, 1);
        $this->invoice(1, 1, 1, 'issued', '2025-06-01', 1000.0);
        $this->purchaseInvoice(1, 1, 2, '2025-06-01', 500.0);

        $result = $this->provider->gather(1, 2025);
        self::assertSame('A', $result['related_party_country_flag']);
    }

    public function testRelatedPartyCountryFlagIgnoresNonRelatedClients(): void
    {
        $this->country(1, 'CZ');
        $this->client(1, 1, 1, 0); // related_party=0
        $this->invoice(1, 1, 1, 'issued', '2025-06-01', 1000.0);

        $result = $this->provider->gather(1, 2025);
        self::assertSame('N', $result['related_party_country_flag']);
    }

    public function testRelatedPartyAppendixEmptyWithoutTransactions(): void
    {
        $result = $this->provider->gather(1, 2025);
        self::assertSame([], $result['related_party_appendix']);
    }

    public function testRelatedPartyAppendixAggregatesIssuedAndReceivedPerPartner(): void
    {
        $this->country(1, 'CZ');
        $this->client(1, 1, 1, 1, 'Dcera s.r.o.', '27604977');
        $this->invoice(1, 1, 1, 'issued', '2025-03-01', 500_000.0);
        $this->invoice(2, 1, 1, 'issued', '2025-06-01', 250_000.0);
        $this->purchaseInvoice(1, 1, 1, '2025-04-01', 300_000.0);

        $rows = $this->provider->gather(1, 2025)['related_party_appendix'];
        self::assertCount(1, $rows);
        self::assertSame('Dcera s.r.o.', $rows[0]['name']);
        self::assertSame('CZ', $rows[0]['country_iso2']);
        self::assertSame('27604977', $rows[0]['ic']);
        self::assertSame(750_000.0, $rows[0]['issued_total'], 'Dvě vydané faktury sečtené dohromady.');
        self::assertSame(300_000.0, $rows[0]['received_total']);
    }

    public function testRelatedPartyAppendixOneRowPerPartnerAcrossCountries(): void
    {
        $this->country(1, 'CZ');
        $this->country(2, 'DE');
        $this->client(1, 1, 1, 1, 'Dcera s.r.o.', null);
        $this->client(2, 1, 2, 1, 'Sister GmbH', 'DE123456789');
        $this->invoice(1, 1, 1, 'issued', '2025-03-01', 500_000.0);
        $this->purchaseInvoice(1, 1, 2, '2025-04-01', 87_500.0);

        $rows = $this->provider->gather(1, 2025)['related_party_appendix'];
        self::assertCount(2, $rows);
        $byName = [];
        foreach ($rows as $r) {
            $byName[$r['name']] = $r;
        }
        self::assertSame('CZ', $byName['Dcera s.r.o.']['country_iso2']);
        self::assertNull($byName['Dcera s.r.o.']['ic']);
        self::assertSame(500_000.0, $byName['Dcera s.r.o.']['issued_total']);
        self::assertSame('DE', $byName['Sister GmbH']['country_iso2']);
        self::assertSame('DE123456789', $byName['Sister GmbH']['ic']);
        self::assertSame(87_500.0, $byName['Sister GmbH']['received_total']);
    }

    public function testRelatedPartyAppendixIgnoresNonRelatedClients(): void
    {
        $this->country(1, 'CZ');
        $this->client(1, 1, 1, 0, 'Nespojená firma s.r.o.', null); // related_party=0
        $this->invoice(1, 1, 1, 'issued', '2025-03-01', 500_000.0);

        self::assertSame([], $this->provider->gather(1, 2025)['related_party_appendix']);
    }

    /**
     * `spoj_zahr` (relatedPartyCountryFlag) a VetaA (relatedPartyAppendix) MUSÍ vycházet ze
     * STEJNÉ množiny dokladů — jinak by si příznak a příloha v XML odporovaly. Obojí tu
     * vzniká ze stejné (jediné) sady faktur, takže flag 'A' (tuzemská i zahraniční) musí
     * přesně odpovídat tomu, že příloha nese jednu CZ a jednu DE položku.
     */
    public function testRelatedPartyCountryFlagAndAppendixAgreeOnSameData(): void
    {
        $this->country(1, 'CZ');
        $this->country(2, 'DE');
        $this->client(1, 1, 1, 1, 'Dcera s.r.o.', null);
        $this->client(2, 1, 2, 1, 'Sister GmbH', null);
        $this->invoice(1, 1, 1, 'issued', '2025-03-01', 500_000.0);
        $this->purchaseInvoice(1, 1, 2, '2025-04-01', 87_500.0);

        $result = $this->provider->gather(1, 2025);
        self::assertSame('A', $result['related_party_country_flag']);
        $countries = array_column($result['related_party_appendix'], 'country_iso2');
        sort($countries);
        self::assertSame(['CZ', 'DE'], $countries, 'Příloha musí nést přesně ty státy, co tvrdí spoj_zahr=A.');
    }

    public function testBankAccountReturnsDefaultCzkAccount(): void
    {
        $this->currency(1, 1, 'CZK', '19-2000145399', '0800', 'Česká spořitelna', null, 0, 1);
        $this->currency(2, 1, 'CZK', '2000145399', '0100', 'Komerční banka', null, 1, 1);
        $this->currency(3, 1, 'EUR', null, null, 'Fio banka', 'CZ0000000000001234567890', 1, 1);

        $result = $this->provider->gather(1, 2025);
        self::assertNotNull($result['bank_account']);
        self::assertSame('2000145399', $result['bank_account']['account_number']);
        self::assertSame('0100', $result['bank_account']['bank_code']);
    }

    public function testBankAccountNullWhenNoCzkCurrency(): void
    {
        $this->currency(1, 1, 'EUR', null, null, 'Fio banka', 'CZ0000000000001234567890', 1, 1);

        $result = $this->provider->gather(1, 2025);
        self::assertNull($result['bank_account']);
    }

    /**
     * `bank_accounts` (task #2 — volba účtu pro vrácení přeplatku místo tichého výběru
     * za poplatníka) nese VŠECHNY aktivní CZK účty, ve stejném pořadí jako dřívější
     * jediná výchozí volba (`is_default DESC, id`) — FE z nich staví nabídku.
     */
    public function testBankAccountsListsAllActiveCzkAccountsInDefaultOrder(): void
    {
        $this->currency(1, 1, 'CZK', '19-2000145399', '0800', 'Česká spořitelna', null, 0, 1);
        $this->currency(2, 1, 'CZK', '2000145399', '0100', 'Komerční banka', null, 1, 1);
        $this->currency(3, 1, 'CZK', '9999999999', '0300', 'ČSOB — neaktivní', null, 0, 0);
        $this->currency(4, 1, 'EUR', null, null, 'Fio banka', 'CZ0000000000001234567890', 1, 1);

        $result = $this->provider->gather(1, 2025);
        self::assertCount(2, $result['bank_accounts']);
        self::assertSame([2, 1], array_column($result['bank_accounts'], 'id'), 'is_default DESC, id — a neaktivní/EUR účet chybí.');
        self::assertSame($result['bank_accounts'][0], $result['bank_account'], 'Beze volby v $inputs je efektivní účet = první (výchozí) v nabídce.');
    }

    /** Explicitní `bank_account_id` v $inputs vybere PŘESNĚ tenhle účet, ne výchozí. */
    public function testBankAccountIdInputSelectsNonDefaultAccount(): void
    {
        $this->currency(1, 1, 'CZK', '19-2000145399', '0800', 'Česká spořitelna', null, 0, 1);
        $this->currency(2, 1, 'CZK', '2000145399', '0100', 'Komerční banka', null, 1, 1);

        $result = $this->provider->gather(1, 2025, ['bank_account_id' => 1]);
        self::assertSame('19-2000145399', $result['bank_account']['account_number']);
        self::assertSame([], $result['warnings']);
    }

    /**
     * Neplatné/smazané `bank_account_id` (starý výběr, účet mezitím zrušen) NESMÍ spadnout
     * — spadne zpátky na výchozí účet a přidá warning, ať si toho účetní všimne.
     */
    public function testBankAccountIdInputFallsBackToDefaultWithWarningWhenAccountGone(): void
    {
        $this->currency(2, 1, 'CZK', '2000145399', '0100', 'Komerční banka', null, 1, 1);

        $result = $this->provider->gather(1, 2025, ['bank_account_id' => 999]);
        self::assertSame('2000145399', $result['bank_account']['account_number']);
        self::assertNotEmpty($result['warnings']);
        self::assertStringContainsString('999', $result['warnings'][0]);
    }

    private function asset(int $id, string $kind, ?int $taxGroup, string $acquired = '2019-01-01', string $method = 'straight', bool $solar = false): void
    {
        $this->pdo->prepare('INSERT INTO assets (id, supplier_id, kind, tax_group, acquisition_date, tax_method, is_solar_30b) VALUES (?,1,?,?,?,?,?)')
            ->execute([$id, $kind, $taxGroup, $acquired, $method, (int) $solar]);
    }

    private function depreciation(int $id, int $assetId, string $kind, int $fiscalYear, float $amount): void
    {
        $this->pdo->prepare('INSERT INTO depreciation_entries (id, supplier_id, asset_id, kind, fiscal_year, amount) VALUES (?,1,?,?,?,?)')
            ->execute([$id, $assetId, $kind, $fiscalYear, $amount]);
    }

    private function country(int $id, string $iso2): void
    {
        $this->pdo->prepare('INSERT INTO countries (id, iso2) VALUES (?,?)')->execute([$id, $iso2]);
    }

    private function client(int $id, int $supplierId, int $countryId, int $relatedParty, string $companyName = '', ?string $ic = null): void
    {
        $this->pdo->prepare('INSERT INTO clients (id, supplier_id, country_id, related_party, company_name, ic) VALUES (?,?,?,?,?,?)')
            ->execute([$id, $supplierId, $countryId, $relatedParty, $companyName, $ic]);
    }

    private function invoice(int $id, int $supplierId, int $clientId, string $status, string $taxDate, float $amount): void
    {
        $this->pdo->prepare(
            "INSERT INTO invoices (id, supplier_id, client_id, status, invoice_type, effective_tax_date, total_without_vat) VALUES (?,?,?,'issued','invoice',?,?)"
        )->execute([$id, $supplierId, $clientId, $taxDate, $amount]);
    }

    private function purchaseInvoice(int $id, int $supplierId, int $vendorId, string $costDate, float $amount): void
    {
        $this->pdo->prepare(
            "INSERT INTO purchase_invoices (id, supplier_id, vendor_id, status, document_kind, effective_cost_date, total_without_vat, tax_deductible) VALUES (?,?,?,'issued','invoice',?,?,1)"
        )->execute([$id, $supplierId, $vendorId, $costDate, $amount]);
    }

    private function currency(int $id, int $supplierId, string $code, ?string $accountNumber, ?string $bankCode, ?string $bankName, ?string $iban, int $isDefault, int $isActive): void
    {
        $this->pdo->prepare(
            'INSERT INTO currencies (id, supplier_id, code, account_number, bank_code, bank_name, iban, is_default, is_active) VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([$id, $supplierId, $code, $accountNumber, $bankCode, $bankName, $iban, $isDefault, $isActive]);
    }

    private function createSchema(): void
    {
        $this->pdo->exec('CREATE TABLE supplier_accounting_modes (supplier_id INTEGER, effective_from TEXT, accounting_mode TEXT)');
        $this->pdo->exec("INSERT INTO supplier_accounting_modes VALUES (1, '1900-01-01', 'double_entry'), (2, '1900-01-01', 'double_entry')");
        $this->pdo->exec('CREATE TABLE supplier_accounting_frameworks (id INTEGER, supplier_id INTEGER, effective_from TEXT, accounting_framework TEXT, created_at TEXT, created_by INTEGER)');
        $this->pdo->exec('CREATE TABLE accounting_periods (id INTEGER, supplier_id INTEGER, fiscal_year INTEGER, starts_on TEXT, ends_on TEXT, status TEXT, closed_at TEXT, created_at TEXT, row_version INTEGER, closed_by INTEGER, approved_at TEXT, approved_by INTEGER, reviewed_at TEXT, reviewed_by INTEGER, approval_body TEXT, approval_decision_ref TEXT, approval_document_hash TEXT, created_reason TEXT)');
        $this->pdo->exec('CREATE TABLE chart_of_accounts (id INTEGER PRIMARY KEY, account_code TEXT, account_type TEXT, tax_deductibility TEXT, name TEXT)');
        $this->pdo->exec('CREATE TABLE journal_entries (id INTEGER PRIMARY KEY, supplier_id INTEGER, entry_date TEXT, source_type TEXT, source_id INTEGER, posted_at TEXT, reversed_by INTEGER, document_no TEXT)');
        $this->pdo->exec('CREATE TABLE journal_entry_lines (id INTEGER PRIMARY KEY, supplier_id INTEGER, entry_id INTEGER, account_id INTEGER, side TEXT, amount REAL, is_red_storno INTEGER GENERATED ALWAYS AS (0) VIRTUAL, signed_amount REAL GENERATED ALWAYS AS (amount) VIRTUAL)');
        $this->pdo->exec('CREATE TABLE purchase_invoices (id INTEGER PRIMARY KEY, supplier_id INTEGER, vendor_id INTEGER, status TEXT, document_kind TEXT, effective_cost_date TEXT, total_without_vat REAL, tax_deductible INTEGER)');
        $this->pdo->exec('CREATE TABLE assets (id INTEGER PRIMARY KEY, supplier_id INTEGER, inventory_number TEXT, name TEXT, kind TEXT, tax_group INTEGER,
            disposal_date TEXT, disposal_type TEXT, disposal_price REAL, input_price REAL, opening_tax_years INTEGER DEFAULT 0, opening_tax_amount REAL DEFAULT 0,
            opening_acc_amount REAL DEFAULT 0, tax_method TEXT, asset_account_code TEXT, accumulated_account_code TEXT, status TEXT,
            disposal_entry_id INTEGER, put_into_use_date TEXT, acquisition_date TEXT, is_solar_30b INTEGER DEFAULT 0, opening_acc_months INTEGER DEFAULT 0)');
        $this->pdo->exec('CREATE TABLE asset_improvements (id INTEGER PRIMARY KEY, supplier_id INTEGER, asset_id INTEGER, completed_on TEXT, amount REAL)');
        $this->pdo->exec('CREATE TABLE depreciation_entries (id INTEGER PRIMARY KEY, supplier_id INTEGER, asset_id INTEGER, kind TEXT, fiscal_year INTEGER, amount REAL, residual_value_end REAL, status TEXT, detail TEXT)');
        $this->pdo->exec('CREATE TABLE invoices (id INTEGER PRIMARY KEY, supplier_id INTEGER, client_id INTEGER, status TEXT, invoice_type TEXT, effective_tax_date TEXT, total_without_vat REAL)');
        $this->pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY, supplier_id INTEGER, country_id INTEGER, related_party INTEGER, company_name TEXT, ic TEXT)');
        $this->pdo->exec('CREATE TABLE countries (id INTEGER PRIMARY KEY, iso2 TEXT)');
        $this->pdo->exec('CREATE TABLE supplier (id INTEGER PRIMARY KEY, legal_form TEXT)');
        $this->pdo->exec('CREATE TABLE currencies (id INTEGER PRIMARY KEY, supplier_id INTEGER, code TEXT, account_number TEXT, bank_code TEXT, bank_name TEXT, iban TEXT, is_default INTEGER, is_active INTEGER)');
    }
}
