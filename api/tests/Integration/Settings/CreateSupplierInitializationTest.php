<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Settings;

use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Tests\Support\DoubleEntryEntranceState;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Accounting\AccountingFrameworkException;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\ChartOfAccountsTemplate;
use MyInvoice\Service\Accounting\ChartOfAccountsTemplate504;
use MyInvoice\Service\Accounting\PristineChart500;
use MyInvoice\Service\Ares\AresClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Firma založená v aplikaci (POST /api/suppliers) musí vzniknout stejně jako
 * firma z prvotního setupu — obě cesty jdou přes
 * {@see \MyInvoice\Service\Supplier\SupplierInitializer}.
 *
 * Dřív s.r.o. založené v aplikaci naběhlo v daňové evidenci, bez historie režimu,
 * bez směrné osnovy, bez účetního období, bez automatického účtování a plátce bez
 * zdaňovacího období.
 *
 * ⚠️ Registry se po síti NEVOLAJÍ: bez IČ/DIČ se enricher nespustí a scénář
 * s ARESem má předplněnou cache klienta syntetickým IČ.
 */
#[Group('integration')]
final class CreateSupplierInitializationTest extends TestCase
{
    /** Syntetické IČ — odpověď ARESu se předplní do `ares_cache`. */
    private const IC = '00000035';

    private ContainerInterface $container;
    private Connection $db;
    private SettingsAction $settings;
    private int $userId = 0;
    private int $currentSupplierId = 0;

    /** @var list<int> */
    private array $created = [];

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
            $this->settings = $this->container->get(SettingsAction::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->currentSupplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->currentSupplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí supplier/uživatel v DB.');
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        $pdo = $this->db->pdo();
        try {
            foreach ($this->created as $id) {
                $row = $this->supplierRow($id);
                $response = $this->settings->deleteSupplierById(
                    $this->request('DELETE', '/api/suppliers/' . $id)->withParsedBody([
                        'confirm' => trim((string) ($row['ic'] ?? '')) !== '' ? trim((string) $row['ic']) : trim((string) ($row['company_name'] ?? '')),
                    ]),
                    new Psr7Response(),
                    ['id' => (string) $id],
                );
                if ($response->getStatusCode() !== 200) {
                    // Náhradní úklid ve stejném pořadí jako deleteSupplier: vypnutá
                    // kontrola FK jen kvůli měnám, samotná firma až se ZAPNUTOU.
                    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                    $pdo->prepare('DELETE FROM currencies WHERE supplier_id = ?')->execute([$id]);
                    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                    $pdo->prepare('DELETE FROM supplier WHERE id = ?')->execute([$id]);
                }
            }
        } finally {
            $this->created = [];
            $pdo->prepare('DELETE FROM ares_cache WHERE ic = ?')->execute([self::IC]);
        }
    }

    public function testLegalEntityStartsInDoubleEntryWithFullAccountingSetup(): void
    {
        $id = $this->create([
            'company_name'  => '__TEST Založení PO s.r.o.',
            'taxpayer_type' => 'po',
            'is_vat_payer'  => true,
        ]);

        $row = $this->supplierRow($id);
        self::assertSame('po', (string) $row['taxpayer_type']);
        self::assertSame('double_entry', (string) $row['accounting_mode'], 'právnická osoba vede podvojné účetnictví');
        self::assertSame('monthly', (string) $row['vat_period'], 'nový plátce je ze zákona měsíční (§ 99 ZDPH)');
        self::assertSame(1, (int) $row['is_vat_payer']);

        self::assertSame(
            'double_entry',
            $this->scalar('SELECT accounting_mode FROM supplier_accounting_modes WHERE supplier_id = ? AND effective_from = ?', [$id, date('Y-01-01')]),
            'historie účetního režimu musí vzniknout spolu s firmou',
        );
        self::assertSame(
            'cz_500',
            $this->scalar(
                'SELECT accounting_framework FROM supplier_accounting_frameworks WHERE supplier_id = ? AND effective_from = ?',
                [$id, '1900-01-01'],
            ),
            'nová firma musí dostat historický baseline účetního rámce',
        );
        self::assertGreaterThan(0, (int) $this->scalar('SELECT COUNT(*) FROM chart_of_accounts WHERE supplier_id = ?', [$id]), 'podvojné účetnictví bez směrné osnovy je rozbitý stav');
        self::assertSame(1, (int) $this->scalar(
            'SELECT COUNT(*) FROM accounting_periods WHERE supplier_id = ? AND fiscal_year = ?',
            [$id, (int) date('Y')],
        ), 'firma musí mít účetní období pro rok založení');
        self::assertSame(1, (int) $this->scalar(
            'SELECT COUNT(*) FROM supplier_vat_status_history WHERE supplier_id = ? AND is_vat_payer = 1',
            [$id],
        ));

        // Výchozí automatika účetní jednotky — táž jako po setupu / aktivaci.
        self::assertSame(1, (int) $row['auto_post_invoices'], 'automatické účtování vydaných faktur');
        self::assertSame(1, (int) $row['auto_post_purchases'], 'automatické účtování přijatých faktur');
        self::assertSame('full', $this->scalar('SELECT automation_level FROM accounting_supplier_settings WHERE supplier_id = ?', [$id]));
        self::assertGreaterThan(0, (int) $this->scalar("SELECT COUNT(*) FROM auto_posting_policy WHERE supplier_id = ? AND level = 'auto'", [$id]));
    }

    /**
     * Přepnutí firmy bez dokladů z daňové evidence do podvojného účetnictví v Nastavení
     * skončí ve stejném stavu jako zřízení firmy v podvojném účetnictví: automatické
     * účtování faktur, preset `full` a řádky Automatiky účtování, forma zápisu, osnova.
     */
    public function testSettingsSwitchToDoubleEntryMatchesNewCompanySetup(): void
    {
        $company = $this->create([
            'company_name'  => '__TEST Vstup PO s.r.o.',
            'taxpayer_type' => 'po',
            'is_vat_payer'  => false,
        ]);
        $person = $this->create([
            'company_name'  => '__TEST Vstup FO',
            'taxpayer_type' => 'fo',
            'is_vat_payer'  => false,
        ]);
        self::assertSame(0, (int) $this->supplierRow($person)['auto_post_invoices'], 'Sanity: daňová evidence deník nevede.');

        $response = $this->settings->updateSupplier(
            (new ServerRequestFactory())->createServerRequest('PUT', '/api/settings/supplier')
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $person)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
                // Zaškrtávátka jsou v daňové evidenci skrytá a přijdou se starou hodnotou.
                ->withParsedBody(['accounting_mode' => 'double_entry', 'auto_post_invoices' => false, 'auto_post_purchases' => false]),
            new Psr7Response(),
        );
        $response->getBody()->rewind();
        self::assertSame(200, $response->getStatusCode(), $response->getBody()->getContents());

        $pdo = $this->db->pdo();
        $expected = DoubleEntryEntranceState::of($pdo, $company);
        self::assertSame('full', $expected['automation_level'], 'Sanity: zřízení PO zapne plnou automatiku.');
        self::assertSame($expected, DoubleEntryEntranceState::of($pdo, $person));
    }

    public function testNaturalPersonStaysInTaxEvidence(): void
    {
        $id = $this->create([
            'company_name'  => '__TEST Založení FO',
            'taxpayer_type' => 'fo',
            'is_vat_payer'  => false,
        ]);

        $row = $this->supplierRow($id);
        self::assertSame('tax_evidence', (string) $row['accounting_mode']);
        self::assertNull($row['vat_period'], 'neplátce zdaňovací období nemá');
        self::assertSame('tax_evidence', $this->scalar('SELECT accounting_mode FROM supplier_accounting_modes WHERE supplier_id = ? AND effective_from = ?', [$id, date('Y-01-01')]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM chart_of_accounts WHERE supplier_id = ?', [$id]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM accounting_periods WHERE supplier_id = ?', [$id]));
        self::assertSame(0, (int) $row['auto_post_invoices'], 'daňová evidence deník nevede');
    }

    public function testNaturalPersonTitleIsStoredAndLoadedForEpo(): void
    {
        $id = $this->create([
            'company_name' => '__TEST Titul OSVČ', 'taxpayer_type' => 'fo',
            'person_title' => ' Ing. ', 'is_vat_payer' => false,
        ]);
        self::assertSame('Ing.', $this->supplierRow($id)['person_title']);
        $supplier = \MyInvoice\Service\Report\EpoSupplierBlockBuilder::loadSupplier($this->db->pdo(), $id);
        self::assertSame('Ing.', $supplier['person_title']);
    }

    public function testCreatingSupplierRejectsOverlongTitle(): void
    {
        $before = (int) $this->db->pdo()->query('SELECT COUNT(*) FROM supplier')->fetchColumn();
        $response = $this->settings->createSupplier(
            $this->request('POST', '/api/suppliers')->withParsedBody([
                'company_name' => '__TEST Dlouhý titul', 'street' => 'Testovací 1',
                'city' => 'Zkušební Lhota', 'zip' => '11111', 'email' => 'titul@example.test',
                'person_title' => str_repeat('Ž', 11),
            ]), new Psr7Response(),
        );
        $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        if ($response->getStatusCode() === 201) {
            $this->created[] = (int) ($json['data']['id'] ?? $json['id']);
        }
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('validation_failed', $json['error']['code']);
        self::assertSame($before, (int) $this->db->pdo()->query('SELECT COUNT(*) FROM supplier')->fetchColumn());
    }

    public function testQuarterlyVatPeriodChoiceIsKept(): void
    {
        $id = $this->create([
            'company_name'  => '__TEST Založení čtvrtletní',
            'taxpayer_type' => 'fo',
            'is_vat_payer'  => true,
            'vat_period'    => 'quarterly',
        ]);

        self::assertSame('quarterly', (string) $this->supplierRow($id)['vat_period']);
    }

    public function testLegalFormFromAresMovesCompanyToDoubleEntry(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO ares_cache (ic, payload) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), fetched_at = NOW()'
        )->execute([self::IC, json_encode([
            'normalization_version' => AresClient::NORMALIZATION_VERSION,
            'found' => true, 'data' => ['taxpayer_type' => 'po'],
        ], JSON_UNESCAPED_UNICODE)]);

        // Typ poplatníka NEPŘIŠEL — rozhodne právní forma z ARESu.
        $id = $this->create([
            'company_name' => '__TEST Založení ARES s.r.o.',
            'ic'           => self::IC,
            'is_vat_payer' => false,
        ]);

        $row = $this->supplierRow($id);
        self::assertSame('po', (string) $row['taxpayer_type']);
        self::assertSame('double_entry', (string) $row['accounting_mode']);
        self::assertSame('double_entry', $this->scalar('SELECT accounting_mode FROM supplier_accounting_modes WHERE supplier_id = ? AND effective_from = ?', [$id, date('Y-01-01')]), 'historie nesmí protiřečit režimu firmy');
        self::assertGreaterThan(0, (int) $this->scalar('SELECT COUNT(*) FROM chart_of_accounts WHERE supplier_id = ?', [$id]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM accounting_periods WHERE supplier_id = ? AND fiscal_year = ?', [$id, (int) date('Y')]));
        self::assertSame(1, (int) $row['auto_post_invoices']);
    }

    public function testNonprofitLegalFormFromAresStartsOnFramework504WithChart504(): void
    {
        $this->primeAres(['taxpayer_type' => 'po', 'legal_form' => '706']);

        $id = $this->create([
            'company_name' => '__TEST Založení spolek',
            'ic'           => self::IC,
            'is_vat_payer' => false,
        ]);

        self::assertSame('double_entry', (string) $this->supplierRow($id)['accounting_mode']);
        self::assertSame(
            [['1900-01-01', 'cz_504']],
            $this->frameworkHistory($id),
            'nevýdělečná organizace začíná na rámci vyhlášky 504',
        );
        self::assertSame($this->templateCodes(ChartOfAccountsTemplate504::ACCOUNTS), $this->chartCodes($id));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM posting_rules WHERE supplier_id = ?', [$id]), 'předkontace k analytikám 500 nesmí zůstat');
    }

    public function testCompanyLegalFormFromAresKeepsFramework500AndItsSeededChart(): void
    {
        $this->primeAres(['taxpayer_type' => 'po', 'legal_form' => '112']);

        $id = $this->create([
            'company_name' => '__TEST Založení s.r.o. s právní formou',
            'ic'           => self::IC,
            'is_vat_payer' => false,
        ]);

        self::assertSame([['1900-01-01', 'cz_500']], $this->frameworkHistory($id));
        self::assertSame($this->templateCodes(ChartOfAccountsTemplate::ACCOUNTS), $this->chartCodes($id));
        self::assertGreaterThan(0, (int) $this->scalar('SELECT COUNT(*) FROM posting_rules WHERE supplier_id = ?', [$id]));
    }

    public function testNewCompanyWithUntouchedChartCanSwitchTo504InSettings(): void
    {
        $id = $this->create([
            'company_name'  => '__TEST Založení přepnutí 504',
            'taxpayer_type' => 'po',
            'is_vat_payer'  => false,
        ]);
        $startsOn = (string) $this->scalar('SELECT MIN(starts_on) FROM accounting_periods WHERE supplier_id = ?', [$id]);
        self::assertNotSame('', $startsOn);

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            self::assertTrue((new PristineChart500($this->db))->isPristineForUpdate($id), 'čerstvě založená firma má nedotčenou šablonu 500');
        } finally {
            $pdo->rollBack();
        }

        self::assertTrue($this->container->get(AccountingFrameworkService::class)
            ->changeFromSettings($id, $startsOn, AccountingFrameworkService::CZ_504, $this->userId));
        self::assertSame($this->templateCodes(ChartOfAccountsTemplate504::ACCOUNTS), $this->chartCodes($id));
    }

    /** @return array<string,array{array<string,mixed>,?array{string,string},bool}> sloupce zdroje, záznam s účtem a jeho stav, smí se osnova vyměnit */
    public static function fundingSourcesOnPristineChart(): array
    {
        return [
            'zdroj bez účtů' => [[], null, true],
            'prázdný seznam účtů akce' => [['action_account_prefixes' => '[]'], null, true],
            'účty zdroje' => [['account_prefixes' => '["543"]'], null, false],
            'účty zrušeného zdroje' => [['account_prefixes' => '["543"]', 'status' => 'cancelled'], null, false],
            'účty akce' => [['action_account_prefixes' => '["543"]'], null, false],
            'ruční částka' => [[], ['exceptions', 'active'], false],
            'zrušená ruční částka' => [[], ['exceptions', 'removed'], false],
            'náklad po smazaném zápisu' => [[], ['allocations', 'active'], false],
            'odebraný náklad' => [[], ['allocations', 'removed'], false],
            'výnos po smazaném zápisu' => [[], ['incomes', 'active'], false],
            'odebraný výnos' => [[], ['incomes', 'removed'], false],
        ];
    }

    /**
     * Zdroj čerpání bez jediného zápisu v deníku: vybrané účty by po výměně osnovy znamenaly něco jiného
     * (543 jsou v osnově 500 dary, v osnově 504 odpis nedobytné pohledávky), ruční částka drží účet cizím klíčem
     * a vazba po smazaném zápisu by se bez svého účtu už nedala znovu navázat.
     *
     * @param array<string,mixed> $columns
     * @param ?array{string,string} $link
     */
    #[DataProvider('fundingSourcesOnPristineChart')]
    public function testFundingSourceWithAccountsBlocksSwitchTo504(array $columns, ?array $link, bool $allowed): void
    {
        $id = $this->create([
            'company_name'  => '__TEST Založení zdroj čerpání',
            'taxpayer_type' => 'po',
            'is_vat_payer'  => false,
        ]);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $source = $this->fundingSource($id, $columns);
            if ($link !== null) {
                [$table, $status] = $link;
                $columns = match ($table) {
                    'exceptions' => ['doc_type' => "'purchase_invoice'", 'doc_id' => '1', 'amount_cents' => '10000'],
                    'allocations' => ['linked_line_id' => '1', 'entry_id' => '1', 'line_amount_cents' => '10000', 'amount_cents' => '10000', 'entry_date' => "'2026-06-01'"],
                    'incomes' => ['linked_line_id' => '1', 'entry_id' => '1', 'amount_cents' => '10000', 'entry_date' => "'2026-06-01'"],
                };
                $pdo->prepare("INSERT INTO nonprofit_funding_work_{$table} (supplier_id, source_id, account_id, status, created_by, " . implode(', ', array_keys($columns)) . ')
                    SELECT supplier_id, ?, id, ?, ?, ' . implode(', ', $columns) . ' FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?')
                    ->execute([$source, $status, $this->userId, $id, $table === 'incomes' ? '602' : '518']);
                self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM nonprofit_funding_work_{$table} WHERE source_id = ?", [$source]));
            }
            $this->assertSwitchTo504($id, $allowed);
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    /** Účty položky rozpočtu drží osnovu stejně, i když zdroj sám žádné účty nemá. */
    public function testFundingBudgetItemAccountsBlockSwitchTo504(): void
    {
        $id = $this->create([
            'company_name'  => '__TEST Založení položka rozpočtu',
            'taxpayer_type' => 'po',
            'is_vat_payer'  => false,
        ]);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO nonprofit_funding_work_items (supplier_id, source_id, item_order, title, account_prefixes, limit_cents) VALUES (?, ?, 1, 'Syntetická položka', '[\"543\"]', 10000)")
                ->execute([$id, $this->fundingSource($id, [])]);
            $this->assertSwitchTo504($id, false);
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    public function testExplicitTaxpayerTypeWinsOverAres(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO ares_cache (ic, payload) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), fetched_at = NOW()'
        )->execute([self::IC, json_encode([
            'normalization_version' => AresClient::NORMALIZATION_VERSION,
            'found' => true, 'data' => ['taxpayer_type' => 'po'],
        ], JSON_UNESCAPED_UNICODE)]);

        $id = $this->create([
            'company_name'  => '__TEST Založení explicitní FO',
            'ic'            => self::IC,
            'taxpayer_type' => 'fo',
            'is_vat_payer'  => false,
        ]);

        self::assertSame('tax_evidence', (string) $this->supplierRow($id)['accounting_mode']);
    }

    private function assertSwitchTo504(int $id, bool $allowed): void
    {
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ?', [$id]));
        self::assertSame($allowed, (new PristineChart500($this->db))->isPristineForUpdate($id));
        $code = null;
        try {
            $this->container->get(AccountingFrameworkService::class)->changeFromSettings($id,
                (string) $this->scalar('SELECT MIN(starts_on) FROM accounting_periods WHERE supplier_id = ?', [$id]), AccountingFrameworkService::CZ_504, $this->userId);
        } catch (AccountingFrameworkException $e) {
            $code = $e->errorCode;
        }
        self::assertSame($allowed ? null : AccountingFrameworkService::CONVERSION_REQUIRED, $code);
        self::assertSame($this->templateCodes($allowed ? ChartOfAccountsTemplate504::ACCOUNTS : ChartOfAccountsTemplate::ACCOUNTS), $this->chartCodes($id));
    }

    /** @param array<string,mixed> $columns */
    private function fundingSource(int $id, array $columns): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id)
            SELECT id, 'Syntetický poskytovatel', 'Ukázková 5', 'Praha', '11000', country_id, 'poskytovatel@example.invalid', 'cs', default_currency_id FROM supplier WHERE id = ?")->execute([$id]);
        $provider = (int) $pdo->lastInsertId();
        $row = $columns + ['supplier_id' => $id, 'period_id' => $this->scalar('SELECT MIN(id) FROM accounting_periods WHERE supplier_id = ?', [$id]),
            'provider_id' => $provider, 'kind' => 'operating_grant', 'title' => 'Syntetická dotace', 'budget_cents' => 100000,
            'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31', 'activity_kind_ids' => '[]', 'account_prefixes' => '[]', 'created_by' => $this->userId];
        $pdo->prepare('INSERT INTO nonprofit_funding_work_sources (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));

        return (int) $pdo->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    private function primeAres(array $data): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO ares_cache (ic, payload) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), fetched_at = NOW()'
        )->execute([self::IC, json_encode([
            'normalization_version' => AresClient::NORMALIZATION_VERSION,
            'found' => true, 'data' => $data,
        ], JSON_UNESCAPED_UNICODE)]);
    }

    /** @return list<array{0:string,1:string}> */
    private function frameworkHistory(int $id): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT effective_from, accounting_framework FROM supplier_accounting_frameworks WHERE supplier_id = ? ORDER BY effective_from'
        );
        $stmt->execute([$id]);
        return array_map(static fn (array $row): array => [(string) $row[0], (string) $row[1]], $stmt->fetchAll(\PDO::FETCH_NUM));
    }

    /** @param list<array{code:string}> $accounts @return list<string> */
    private function templateCodes(array $accounts): array
    {
        $codes = array_map(static fn (array $account): string => $account['code'], $accounts);
        sort($codes, SORT_STRING);
        return $codes;
    }

    /** @return list<string> */
    private function chartCodes(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT account_code FROM chart_of_accounts WHERE supplier_id = ?');
        $stmt->execute([$id]);
        $codes = array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        sort($codes, SORT_STRING);
        return $codes;
    }

    /** @param array<string,mixed> $body */
    private function create(array $body): int
    {
        $response = $this->settings->createSupplier(
            $this->request('POST', '/api/suppliers')->withParsedBody($body + [
                'street' => 'Testovací 1',
                'city'   => 'Zkušební Lhota',
                'zip'    => '11111',
                'email'  => 'zalozeni@example.test',
            ]),
            new Psr7Response(),
        );
        $response->getBody()->rewind();
        $raw = $response->getBody()->getContents();
        self::assertSame(201, $response->getStatusCode(), $raw);

        $json = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $id = (int) ($json['data']['id'] ?? $json['id'] ?? 0);
        self::assertGreaterThan(0, $id, $raw);
        $this->created[] = $id;

        return $id;
    }

    private function request(string $method, string $path): ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, $path)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->currentSupplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
    }

    /** @return array<string,mixed> */
    private function supplierRow(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM supplier WHERE id = ?');
        $stmt->execute([$id]);

        return (array) $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /** @param list<mixed> $params */
    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }
}
