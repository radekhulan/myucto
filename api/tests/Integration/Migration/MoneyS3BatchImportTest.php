<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Action\Admin\Import\MoneyS3BatchAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Repository\MigrationBatchRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Migration\MoneyS3\MoneyS3BatchImporter;
use MyInvoice\Service\Migration\MoneyS3\MoneyS3BatchJobService;
use MyInvoice\Service\Migration\MoneyS3\MoneyS3BatchOptions;
use MyInvoice\Service\Migration\MoneyS3\MoneyS3BatchUploads;
use MyInvoice\Service\Migration\MoneyS3\MoneyS3Exception;
use MyInvoice\Service\Migration\Shared\FiledDppoFiling;
use MyInvoice\Service\Migration\Shared\MigrationBatchActor;
use MyInvoice\Service\Migration\Shared\MigrationBatchRunner;
use MyInvoice\Service\Migration\Shared\MigrationTargetAuthorization;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Tests\Fixtures\MoneyS3\SyntheticAgenda;
use MyInvoice\Tests\Fixtures\MoneyS3\SyntheticTaxAgenda;
use MyInvoice\Tests\Support\OwnedSandboxDatabase;
use MyInvoice\Tests\Support\SavepointStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use MyInvoice\Tests\Support\SyntheticCnbRates;

/**
 * Dávkový převod více záloh Money S3 nad skutečnou DB: firmy podle IČO v záloze se
 * založí, rok „od" se zvolí podle navazujících stavů, pád jedné zálohy nezastaví
 * ostatní, opakovaný běh nic nezdvojí a zkouška nanečisto nezanechá ani firmu.
 * Vše v transakci s rollbackem; ARES ani registr plátců se nevolají.
 */
#[Group('integration')]
final class MoneyS3BatchImportTest extends TestCase
{
    use SyntheticCnbRates;
    use OwnedSandboxDatabase;
    private const ICO_A = '24681351';
    private const ICO_B = '13579240';
    private const LIVE = 'import';
    private const DRY = 'dry_run';
    private const FULL_RIGHTS = ['utilities.import', 'accounting', 'accounting.journal.write', 'settings.company.write', 'accounting.periods.close'];

    private \Psr\Container\ContainerInterface $container;
    private Connection $db;
    private MoneyS3BatchImporter $importer;
    private string $tmp = '';
    private int $userId = 0;
    private int $officeId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        $ownsTransactions = in_array('fulltext-transactions', $this->groups(), true);
        try {
            $this->container = Bootstrap::buildContainer();
            $this->useSyntheticCnbRates($this->container);
            if ($ownsTransactions) {
                $this->container->set(Config::class, self::sandboxConfig('money_batch_preview'));
                $this->container->set(Connection::class, self::sandboxConnection('money_batch_preview'));
            }
            $this->db = $this->container->get(Connection::class);
            $this->importer = $this->container->get(MoneyS3BatchImporter::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->userId === 0 || $currencyId === 0 || $vatRateId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data (user/currency/vat_rate/country) v DB.');
        }
        $existing = $pdo->prepare("SELECT COUNT(*) FROM supplier WHERE TRIM(LEADING '0' FROM ic) IN (?, ?)");
        $existing->execute([self::ICO_A, self::ICO_B]);
        if ((int) $existing->fetchColumn() > 0) {
            $this->markTestSkipped('Testovací DB už obsahuje firmu se syntetickým IČO dávky.');
        }

        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ms3batch_' . bin2hex(random_bytes(5));
        mkdir($this->tmp, 0755, true);
        SyntheticAgenda::writeLzFiles($this->tmp . '/alfa.lz', SyntheticAgenda::forCompany(SyntheticAgenda::files(), self::ICO_A, 'Dávková alfa s.r.o.'));
        SyntheticAgenda::writeLzFiles($this->tmp . '/beta.lz', SyntheticAgenda::forCompany(SyntheticAgenda::filesWithOpeningReclass(), self::ICO_B, 'Dávková beta s.r.o.', 'Vzorová 3', 'Jihlava', '586 01'));
        file_put_contents($this->tmp . '/rozbita.lz', 'tohle není záloha');

        if (!$ownsTransactions) {
            $pdo->beginTransaction();
        }
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
             VALUES ("Účetní kancelář dávky", "Účetní 1", "Brno", "60200", ?, "kancelar@example.invalid", ?, ?)'
        )->execute([$czId, $currencyId, $vatRateId]);
        $this->officeId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && !$this->db->pdo()->inTransaction()) {
            $this->purgeSyntheticCnbRates($this->db);
        }
        if ($this->officeId > 0) {
            foreach (glob(MoneyS3BatchUploads::store()->base($this->officeId) . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                MoneyS3BatchUploads::store()->purge($this->officeId, basename($dir));
            }
            foreach (glob(MoneyS3BatchUploads::filingsDir($this->officeId) . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir(MoneyS3BatchUploads::filingsDir($this->officeId));
            @rmdir(MoneyS3BatchUploads::store()->base($this->officeId));
        }
        if (isset($this->db)) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            MoneyS3BatchImporter::removeTree($this->tmp);
        }
    }

    public function testBatchCreatesCompaniesAndOneBrokenBackupDoesNotStopOthers(): void
    {
        $options = $this->importer->prepareBatch($this->options(self::LIVE, ['group_name' => 'Skupina dávky', 'related_parties' => true]), [self::ICO_A, self::ICO_B]);
        self::assertNotNull($options->groupId, 'Ostrá dávka skupinu založí na začátku.');
        self::assertEqualsCanonicalizing([self::ICO_A, self::ICO_B], $options->relatedPartyIcos);

        $results = $this->runBatch(['alfa.lz', 'rozbita.lz', 'beta.lz'], $options);

        self::assertSame([MigrationBatchRunner::FAILED], [$results[1]['status']]);
        self::assertStringContainsString('ZIP', (string) $results[1]['error']);
        foreach ([0, 2] as $i) {
            self::assertContains($results[$i]['status'], [MigrationBatchRunner::COMPLETED, MigrationBatchRunner::COMPLETED_WITH_WARNINGS], json_encode($results[$i], JSON_UNESCAPED_UNICODE));
            self::assertSame('created', $results[$i]['company_action']);
            self::assertSame(['K1' => true, 'K2' => true, 'K3' => true, 'K4' => true], $results[$i]['summary']['criteria']['total']);
        }
        self::assertSame(MigrationBatchRunner::COMPLETED_WITH_WARNINGS, MigrationBatchRunner::batchStatus(array_column($results, 'status')));

        // Rok „od" automaticky: v agendě A roky navazují (vše), v B nenavazuje 2024 → 2025.
        self::assertNull($results[0]['from_year']);
        self::assertSame(2025, $results[2]['from_year']);
        self::assertSame([2025], $results[2]['summary']['years']);

        $a = $this->supplierRow(self::ICO_A);
        self::assertSame('Dávková alfa s.r.o.', $a['company_name']);
        self::assertSame('double_entry', $a['accounting_mode']);
        self::assertSame($options->groupId, (int) $a['supplier_group_id']);
        self::assertSame((int) $a['id'], $results[0]['target_supplier_id']);
        $b = $this->supplierRow(self::ICO_B);
        self::assertSame('Jihlava', $b['city']);
        self::assertGreaterThan(0, $this->rows('journal_entries', (int) $a['id']));
        self::assertSame(1, $this->rows('money_s3_imports', (int) $a['id']), 'Protokol převodu zůstává u firmy jako u průvodce jedné firmy.');
    }

    /**
     * „Z dalšího roku jen počáteční stavy" s „od roku" i „do roku" automaticky nad zálohou,
     * ve které konečné stavy 2024 nesedí na počáteční stavy 2025. Rok 2025 je určený jen pro
     * počáteční stavy, „od roku" na něj nepadne: převede se rok 2024 a z roku 2025 jen
     * otevírací zápis, doklady, banka ani deník 2025 nepřibudou.
     */
    public function testOpeningOnlyYearIsNotPickedAsFromYear(): void
    {
        $results = $this->runBatch(['beta.lz'], $this->options(self::LIVE, ['opening_only_next' => true]));

        $r = $results[0];
        $dump = json_encode($r, JSON_UNESCAPED_UNICODE) ?: '';
        self::assertContains($r['status'], [MigrationBatchRunner::COMPLETED, MigrationBatchRunner::COMPLETED_WITH_WARNINGS], $dump);
        self::assertNull($r['from_year'], $dump);
        self::assertSame([2024], $r['summary']['years'], $dump);
        self::assertSame([['year' => 2024, 'status' => 'mismatch'], ['year' => 2025, 'status' => 'opening_only']], $r['summary']['closing'], $dump);
        $supplierId = (int) $r['target_supplier_id'];
        self::assertGreaterThan(0, $this->rows('journal_entries', $supplierId, "entry_date < '2025-01-01'"));
        self::assertSame(1, $this->rows('journal_entries', $supplierId, "entry_date >= '2025-01-01' AND source_type = 'opening'"));
        self::assertSame(0, $this->rows('journal_entries', $supplierId, "entry_date >= '2025-01-01' AND source_type <> 'opening'"));
        self::assertSame(0, $this->rows('invoices', $supplierId, "issue_date >= '2025-01-01'"));
        self::assertSame(0, $this->rows('purchase_invoices', $supplierId, "issue_date >= '2025-01-01'"));
        self::assertSame(0, $this->rows('cash_documents', $supplierId, "issue_date >= '2025-01-01'"));
    }

    public function testBatchCreatesNonprofitCompanyInFramework504WithoutRegistry(): void
    {
        $files = SyntheticAgenda::forCompany(SyntheticAgenda::filesNonprofit(), self::ICO_A, 'Syntetický spolek');
        SyntheticAgenda::writeLzFiles($this->tmp . '/spolek.lz', $files);
        [$result] = $this->runBatch(['spolek.lz'], $this->options(self::LIVE));
        self::assertTrue($result['summary']['converted'], json_encode($result, JSON_UNESCAPED_UNICODE));
        self::assertSame('created', $result['company_action']);
        $supplier = $this->supplierRow(self::ICO_A);
        self::assertSame('double_entry', $supplier['accounting_mode']);
        self::assertSame(1, $this->rows('supplier_accounting_frameworks', (int) $supplier['id'], "accounting_framework = 'cz_504'"));
        self::assertSame(1, $this->rows('chart_of_accounts', (int) $supplier['id'], "account_code = '901'"));
        self::assertSame(0, $this->rows('chart_of_accounts', (int) $supplier['id'], "account_code = '411'"));
    }

    public function testRepeatedBatchUpdatesExistingCompaniesWithoutDuplicatesOrSkipsThem(): void
    {
        $first = $this->runBatch(['alfa.lz'], $this->options(self::LIVE));
        $supplierId = (int) $first[0]['target_supplier_id'];
        $entries = $this->rows('journal_entries', $supplierId);
        $invoices = $this->rows('purchase_invoices', $supplierId);

        $again = $this->runBatch(['alfa.lz'], $this->options(self::LIVE, ['existing' => MoneyS3BatchOptions::EXISTING_UPDATE]));
        self::assertSame('existing', $again[0]['company_action']);
        self::assertSame($supplierId, $again[0]['target_supplier_id']);
        self::assertContains($again[0]['status'], [MigrationBatchRunner::COMPLETED, MigrationBatchRunner::COMPLETED_WITH_WARNINGS]);
        self::assertSame($entries, $this->rows('journal_entries', $supplierId), 'Opakovaný převod nic nezdvojí.');
        self::assertSame($invoices, $this->rows('purchase_invoices', $supplierId));
        self::assertSame(1, $this->rows('supplier', null, "TRIM(LEADING '0' FROM ic) = '" . self::ICO_A . "'"), 'Druhá firma se stejným IČO nevznikne.');

        $skipped = $this->runBatch(['alfa.lz'], $this->options(self::LIVE));
        self::assertSame(MigrationBatchRunner::SKIPPED, $skipped[0]['status']);
        self::assertSame($supplierId, $skipped[0]['target_supplier_id']);
    }

    #[Group('fulltext-transactions')]
    public function testDryRunLeavesNeitherCompanyNorRun(): void
    {
        $before = $this->rows('supplier', null);
        $pdo = $this->db->pdo();
        $counters = SavepointStatus::read($pdo);
        $pdo->beginTransaction();
        try {
            $this->rows('supplier', null);
            try {
                $this->runBatch(['alfa.lz'], $this->options(self::DRY));
                self::fail('Vnořená zkouška dávky musí být odmítnuta.');
            } catch (\LogicException $e) {
                self::assertSame('Dávková zkouška Money S3 vyžaduje vlastní transakci.', $e->getMessage());
            }
            self::assertTrue($pdo->inTransaction());
            self::assertSame($counters, SavepointStatus::read($pdo));
        } finally {
            $pdo->rollBack();
        }
        $results = $this->runBatch(['alfa.lz', 'beta.lz'], $this->options(self::DRY));

        foreach ($results as $r) {
            self::assertContains($r['status'], [MigrationBatchRunner::COMPLETED, MigrationBatchRunner::COMPLETED_WITH_WARNINGS], json_encode($r, JSON_UNESCAPED_UNICODE));
            self::assertNull($r['target_supplier_id']);
            self::assertNull($r['run_id']);
            self::assertSame('dry_run', $r['summary']['protocol']['mode'], 'Protokol zkoušky je jen v souhrnu dávky.');
        }
        self::assertSame($before, $this->rows('supplier', null));
        self::assertSame(0, $this->rows('money_s3_imports', null, "agenda_ico IN ('" . self::ICO_A . "', '" . self::ICO_B . "')"));
    }

    public function testCompanyOutsideUsersReachIsNotTouched(): void
    {
        $first = $this->runBatch(['alfa.lz'], $this->options(self::LIVE));
        $foreign = (int) $first[0]['target_supplier_id'];

        $actor = new MigrationBatchActor($this->userId, [$this->officeId], true, true);
        $results = $this->runBatch(['alfa.lz'], $this->options(self::LIVE, ['existing' => MoneyS3BatchOptions::EXISTING_UPDATE]), $actor);
        self::assertSame(MigrationBatchRunner::FAILED, $results[0]['status']);
        self::assertStringContainsString('nemáte oprávnění zapisovat', (string) $results[0]['error']);
        self::assertSame(MigrationTargetAuthorization::TARGET_FORBIDDEN, $results[0]['summary']['access_denied']['code']);
        self::assertSame(1, $this->rows('money_s3_imports', $foreign));

        $skipped = $this->runBatch(['alfa.lz'], $this->options(self::LIVE), $actor);
        self::assertSame(MigrationBatchRunner::SKIPPED, $skipped[0]['status'], 'S volbou „přeskočit" firma bez oprávnění není chyba.');
        self::assertNull($skipped[0]['error']);
        self::assertNull($skipped[0]['target_supplier_id']);

        $noCreate = new MigrationBatchActor($this->userId, null, false, false);
        $results = $this->runBatch(['beta.lz'], $this->options(self::LIVE), $noCreate);
        self::assertSame(MigrationBatchRunner::FAILED, $results[0]['status']);
        self::assertStringContainsString('zakládat firmy nemáte', (string) $results[0]['error']);
    }

    /**
     * Agendu vedenou v Money jako daňová evidence dávka převede do nové firmy v daňové
     * evidenci: firmu do podvojného účetnictví nepřepne a deník nezaloží.
     */
    public function testTaxRecordsAgendaIsConvertedIntoTaxEvidenceCompany(): void
    {
        SyntheticAgenda::writeLzFiles($this->tmp . '/evidence.lz',
            SyntheticAgenda::forCompany(SyntheticTaxAgenda::files(), self::ICO_A, 'Dávková evidence s.r.o.'));

        $results = $this->runBatch(['evidence.lz'], $this->options(self::LIVE));

        self::assertContains($results[0]['status'], [MigrationBatchRunner::COMPLETED, MigrationBatchRunner::COMPLETED_WITH_WARNINGS], json_encode($results[0], JSON_UNESCAPED_UNICODE) ?: '');
        $supplier = $this->supplierRow(self::ICO_A);
        self::assertSame('tax_evidence', $supplier['accounting_mode'] ?? null);
        $supplierId = (int) $supplier['id'];
        self::assertSame(0, $this->rows('journal_entries', $supplierId));
        self::assertSame(0, $this->rows('supplier_accounting_modes', $supplierId, "accounting_mode = 'double_entry'"));
        self::assertSame(2, $this->rows('invoices', $supplierId));
    }

    /**
     * Agenda, která se v Money z podvojného účetnictví vrátila do daňové evidence: dávka by
     * firmu založila a převod ji přepnul do podvojného i pro roky daňové evidence. Odmítne
     * ji dřív, než firmu založí.
     */
    public function testAgendaReturnedToTaxRecordsIsRefusedBeforeCompanyIsCreated(): void
    {
        SyntheticAgenda::writeLzFiles($this->tmp . '/navrat.lz',
            SyntheticAgenda::forCompany(SyntheticTaxAgenda::filesReturnedToTaxRecords(), self::ICO_A, 'Dávkový návrat s.r.o.'));

        $results = $this->runBatch(['navrat.lz'], $this->options(self::LIVE));

        self::assertSame(MigrationBatchRunner::FAILED, $results[0]['status'], json_encode($results[0], JSON_UNESCAPED_UNICODE) ?: '');
        self::assertStringContainsString('znovu daňovou evidenci', (string) $results[0]['error']);
        self::assertSame(0, $this->rows('supplier', null, "TRIM(LEADING '0' FROM ic) = '" . self::ICO_A . "'"));
    }

    public function testFiledDppoGivesIdentityAndIsTakenOverAfterConversion(): void
    {
        $xml = $this->filedXml(2024, self::ICO_A);
        $filings = [['filing' => FiledDppoFiling::parse($xml), 'xml' => $xml, 'file' => 'dppo-2024.xml']];
        // Přiznání cizí firmy dávka k firmě nepřiřadí.
        $other = $this->filedXml(2024, '11223341');
        $filings[] = ['filing' => FiledDppoFiling::parse($other), 'xml' => $other, 'file' => 'cizi.xml'];

        $results = $this->runBatch(['alfa.lz'], $this->options(self::LIVE), null, $filings);

        $r = $results[0];
        self::assertSame([2024], $r['summary']['filings_available']);
        self::assertSame('po', $r['summary']['identity']['taxpayer_type']);
        self::assertSame(2024, $r['summary']['filings'][0]['year']);
        self::assertContains($r['summary']['filings'][0]['status'], ['created', 'replaced']);
        $return = $this->container->get(TaxReturnRepository::class)->find((int) $r['target_supplier_id'], 2024, 'po');
        self::assertNotNull($return);
        self::assertSame('B', $return['inputs']['filed_source']['forma']);
    }

    /** Firma vznikla během roku, převedené období začíná 1. 1.: přiznání se převezme a dávka na rozdíl upozorní. */
    public function testFiledDppoWithOtherStartIsTakenOverWithNotice(): void
    {
        $targetId = $this->existingSupplier(self::ICO_A);
        $xml = str_replace('01.01.2024', '15.03.2024', $this->filedXml(2024, self::ICO_A));

        $r = $this->runBatch(['alfa.lz'], $this->options(self::LIVE, ['existing' => MoneyS3BatchOptions::EXISTING_UPDATE]), null,
            [['filing' => FiledDppoFiling::parse($xml), 'xml' => $xml, 'file' => 'vznik.xml']])[0];

        self::assertSame($targetId, (int) $r['target_supplier_id']);
        self::assertSame([[2024, 'created']], array_map(static fn (array $f): array => [$f['year'], $f['status']], $r['summary']['filings']));
        self::assertStringContainsString('15. 3. 2024 – 31. 12. 2024 / 1. 1. 2024 – 31. 12. 2024', implode(' ', $r['summary']['notices']));
    }

    /** Hospodářský rok: rok určí převedená období a odmítnuté podání nezastaví převzetí ostatních. */
    public function testFiledDppoOfFiscalYearsIsTakenOverAndRefusedOneDoesNotStopTheRest(): void
    {
        [$targetId, $r] = $this->fiscalFilings(self::LIVE);

        self::assertSame([[2024, 'created'], [2025, 'created']],
            array_map(static fn (array $f): array => [$f['year'], $f['status']], $r['summary']['filings']));
        foreach ([2024 => '2025-07-31', 2025 => '2026-07-31'] as $year => $end) {
            self::assertSame($end, $this->container->get(TaxReturnRepository::class)->find($targetId, $year, 'po')['inputs']['filed_source']['period_to']);
        }
    }

    /** Zkouška nanečisto ukáže stejný výběr podání i odmítnutí jako ostrý převod a nic nepřevezme. */
    #[Group('fulltext-transactions')]
    public function testDryRunShowsYearsAndRefusedFilingsOfFiscalYears(): void
    {
        $targetId = 0;
        try {
            [$targetId, $r] = $this->fiscalFilings(self::DRY);
            self::assertArrayNotHasKey('filings', $r['summary']);
            self::assertSame(0, $this->rows('income_tax_returns', $targetId), 'Zkouška převzetí vrátí zpět.');
        } finally {
            $this->db->pdo()->exec("DELETE FROM supplier WHERE TRIM(LEADING '0' FROM ic) = '" . self::ICO_A . "'");
        }
    }

    /** Stejné podání převzaté dřív pod rok konce období: dávka upozorní na možnou dvojí ztrátu. */
    public function testFiledDppoAlreadyTakenIntoAnotherYearIsReported(): void
    {
        $xml = $this->filedXml(2024, self::ICO_A);
        $this->container->get(TaxReturnRepository::class)->create($this->existingSupplier(self::ICO_A), 2023, 'po', ['filed_source' => ['period_to' => '2024-12-31']], $this->userId);

        $r = $this->runBatch(['alfa.lz'], $this->options(self::LIVE, ['existing' => MoneyS3BatchOptions::EXISTING_UPDATE]), null,
            [['filing' => FiledDppoFiling::parse($xml), 'xml' => $xml, 'file' => 'podani.xml']])[0];

        self::assertStringContainsString('Přiznání DPPO 2024: Podání za stejné období už je převzaté', implode(' ', $r['summary']['notices']));
    }

    /** Přiznání uplatňuje ztrátu, kterou evidence nezná: dávka to napíše do upozornění. */
    public function testFiledDppoWithUnknownLossIsReported(): void
    {
        $calc = (new DppoReturnCalculator())->compute(['vh' => 10_000], ['loss_carryforward' => 4_000], TaxConstants::forYear(2024));
        $xml = $this->filedXml(2024, self::ICO_A, $calc);
        $r = $this->runBatch(['alfa.lz'], $this->options(self::LIVE), null, [['filing' => FiledDppoFiling::parse($xml), 'xml' => $xml, 'file' => 'podani.xml']])[0];

        self::assertStringContainsString('Přiznání DPPO 2024: Podání uplatňuje na ř. 230 ztrátu 4 000 Kč', implode(' ', $r['summary']['notices']));
    }

    /** Převod, který nedoběhl, přiznání nepřevezme a řekne to. */
    public function testFiledDppoIsReportedWhenConversionDoesNotFinish(): void
    {
        $xml = $this->filedXml(2024, self::ICO_A);
        $r = $this->importer->importCompany($this->tmp . '/alfa.lz', $this->tmp . '/work-zruseno', $this->options(self::LIVE),
            new MigrationBatchActor($this->userId, null, true, false), [['filing' => FiledDppoFiling::parse($xml), 'xml' => $xml, 'file' => 'podani.xml']],
            cancel: static fn (): bool => true);

        self::assertFalse($r['summary']['converted']);
        self::assertStringContainsString('převod firmy nedoběhl', implode(' ', $r['summary']['notices']));
        self::assertSame(0, $this->rows('income_tax_returns', (int) $r['target_supplier_id']));
    }

    /** Zkouška převezme podání i u firmy, kterou sama zakládá, a nic po ní nezůstane. */
    #[Group('fulltext-transactions')]
    public function testDryRunTakesOverFilingOfNewCompanyAndRollsBack(): void
    {
        $tables = ['supplier', 'income_tax_returns', 'tax_losses', 'accounting_periods'];
        $before = array_map(fn (string $table): int => $this->rows($table, null), $tables);
        $xml = $this->filedXml(2024, self::ICO_A);

        $r = $this->runBatch(['alfa.lz'], $this->options(self::DRY), null, [['filing' => FiledDppoFiling::parse($xml), 'xml' => $xml, 'file' => 'podani.xml']])[0];

        self::assertSame([2024], $r['summary']['filings_available'], json_encode($r['summary']['notices'], JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame($before, array_map(fn (string $table): int => $this->rows($table, null), $tables));
    }

    /** @return array<string,array{0:string,1:string,2:string}> příprava firmy, stav v ostrém běhu, upozornění */
    public static function filingsNotTakenOver(): array
    {
        $return = "INSERT INTO income_tax_returns (supplier_id, year, taxpayer_type, status, inputs) VALUES (%d, 2024, 'po', '%s', '{}')";

        return [
            'finální přiznání' => [str_replace("'%s'", "'final'", $return), 'failed', 'Přiznání DPPO 2024 se nepřevzalo: Přiznání za tento rok je finální'],
            'rozpracované přiznání' => [str_replace("'%s'", "'draft'", $return), 'kept', 'Přiznání DPPO 2024: rozpracované přiznání už existuje'],
            'firma vedená jako fyzická osoba' => ["UPDATE supplier SET taxpayer_type = 'fo' WHERE id = %d", 'failed', 'Přiznání DPPO 2024 se nepřevzalo: '],
        ];
    }

    #[DataProvider('filingsNotTakenOver')]
    public function testFiledDppoNotTakenOverIsReported(string $prepare, string $status, string $notice): void
    {
        $r = $this->filingNotTakenOver(self::LIVE, $prepare, $notice);
        self::assertSame([$status], array_column($r['summary']['filings'], 'status'));
    }

    /** Zkouška hlásí totéž co ostrý převod a rok nenabídne k převzetí. */
    #[Group('fulltext-transactions')]
    #[DataProvider('filingsNotTakenOver')]
    public function testDryRunReportsFilingNotTakenOver(string $prepare, string $status, string $notice): void
    {
        try {
            $r = $this->filingNotTakenOver(self::DRY, $prepare, $notice);
            self::assertSame([], $r['summary']['filings_available']);
        } finally {
            $this->db->pdo()->exec("DELETE FROM supplier WHERE TRIM(LEADING '0' FROM ic) = '" . self::ICO_A . "'");
        }
    }

    /** @return array<string,mixed> */
    private function filingNotTakenOver(string $mode, string $prepare, string $notice): array
    {
        $this->db->pdo()->exec(sprintf($prepare, $this->existingSupplier(self::ICO_A)));
        $xml = $this->filedXml(2024, self::ICO_A);
        $r = $this->runBatch(['alfa.lz'], $this->options($mode, ['existing' => MoneyS3BatchOptions::EXISTING_UPDATE]), null,
            [['filing' => FiledDppoFiling::parse($xml), 'xml' => $xml, 'file' => 'podani.xml']])[0];
        self::assertTrue($r['summary']['converted'], json_encode($r, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertStringContainsString($notice, implode(' ', $r['summary']['notices']));

        return $r;
    }

    /** @return array{0:int,1:array<string,mixed>} firma s rokem od srpna a výsledek dávky se čtyřmi podáními */
    private function fiscalFilings(string $mode): array
    {
        SyntheticAgenda::writeLzFiles($this->tmp . '/hospodarsky.lz', SyntheticAgenda::forCompany(SyntheticAgenda::filesFiscalYearFromAugust(), self::ICO_A, 'Dávková alfa s.r.o.'));
        $targetId = $this->existingSupplier(self::ICO_A);
        $this->db->pdo()->prepare('UPDATE supplier SET fiscal_year_start_month = 8 WHERE id = ?')->execute([$targetId]);
        $filings = [];
        foreach (['odmitnute.xml' => ['01.07.2024', '30.06.2025'], 'prvni.xml' => ['01.08.2024', '31.07.2025'], 'druhe.xml' => ['01.08.2025', '31.07.2026'], 'bez-dat.xml' => ['', '']] as $file => $dates) {
            $xml = str_replace(['01.01.2024', '31.12.2024'], $dates, $this->filedXml(2024, self::ICO_A));
            $filings[] = ['filing' => FiledDppoFiling::parse($xml), 'xml' => $xml, 'file' => $file];
        }

        $r = $this->runBatch(['hospodarsky.lz'], $this->options($mode, ['existing' => MoneyS3BatchOptions::EXISTING_UPDATE, 'from_year' => 2024]), null, $filings)[0];

        self::assertTrue($r['summary']['converted'], json_encode($r, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame([2024, 2025], $r['summary']['filings_available']);
        $notices = implode(' ', $r['summary']['notices']);
        self::assertStringContainsString('odmitnute.xml se nepřevezme', $notices);
        self::assertStringContainsString('1. 7. 2024 – 30. 6. 2025 / 1. 8. 2024 – 31. 7. 2025', $notices);
        self::assertStringContainsString('bez-dat.xml se nepřevezme', $notices);

        return [$targetId, $r];
    }

    public function testBatchJobFromWizardRunsItemsAndKeepsSummary(): void
    {
        $tokenA = $this->stageUpload('alfa.lz');
        $tokenB = $this->stageUpload('beta.lz');
        $action = $this->container->get(MoneyS3BatchAction::class);

        $list = $this->json($action->listUploads($this->request([]), (new ResponseFactory())->createResponse()));
        self::assertCount(2, $list['items']);
        self::assertSame('none', $list['items'][0]['company']['access']);

        $start = $action->start($this->request(['tokens' => [$tokenA, $tokenB], 'mode' => 'import', 'from_year' => 'auto']), (new ResponseFactory())->createResponse());
        self::assertSame(201, $start->getStatusCode(), (string) $start->getBody());
        $jobId = (int) $this->json($start)['job_id'];
        self::assertSame(2, $this->json($start)['companies']);

        $this->container->get(MoneyS3BatchJobService::class)->run($jobId);

        $job = $this->container->get(ImportJobRepository::class)->find($jobId, $this->officeId);
        self::assertContains($job['status'], ['completed', 'completed_with_warnings'], (string) ($job['last_error'] ?? ''));
        $items = $this->container->get(MigrationBatchRepository::class)->items($jobId, $this->officeId);
        self::assertSame([self::ICO_A, self::ICO_B], array_column($items, 'agenda_ico'));
        foreach ($items as $item) {
            self::assertContains($item['status'], ['completed', 'completed_with_warnings'], (string) $item['error']);
            self::assertNotNull($item['target_supplier_id']);
            self::assertTrue($item['summary']['criteria']['total']['K1']);
        }
        self::assertSame(2025, $items[1]['from_year']);
        self::assertDirectoryDoesNotExist(MoneyS3BatchUploads::store()->dir($this->officeId, $tokenA), 'Záloha převedené firmy se uklidí.');

        $detail = $this->json($action->job($this->request([]), (new ResponseFactory())->createResponse(), ['id' => (string) $jobId]));
        self::assertCount(2, $detail['items']);
        self::assertSame('Dávková alfa s.r.o.', $detail['items'][0]['target_name']);
    }

    public function testLiveBatchCreatingCompaniesNeedsTheRight(): void
    {
        $token = $this->stageUpload('alfa.lz');
        $action = $this->container->get(MoneyS3BatchAction::class);
        $role = new EffectiveRole(9, 'Účetní', 'staff', true, ['utilities.import' => 2, 'accounting.journal.write' => 2, 'settings.company.write' => 2, 'accounting.periods.close' => 2], 'admin');

        $denied = $action->start($this->request(['tokens' => [$token], 'mode' => 'import'], $role), (new ResponseFactory())->createResponse());
        self::assertSame(403, $denied->getStatusCode());
        self::assertSame('forbidden_permission', $this->json($denied)['error']['code']);

        $dry = $action->start($this->request(['tokens' => [$token], 'mode' => 'dry_run'], $role), (new ResponseFactory())->createResponse());
        self::assertSame(201, $dry->getStatusCode(), 'Zkouška nanečisto firmu nezaloží natrvalo, smí ji spustit i účetní.');
    }

    /**
     * Uživatel je členem cílové firmy, ale jeho přepsaná role v ní nemá zápis do deníku ani
     * nastavení firmy. Dávka kvůli tomu nespadne celá, ale do firmy se nic nezapíše.
     */
    public function testLiveItemIntoCompanyWithRestrictiveRoleOverrideWritesNothing(): void
    {
        $targetId = $this->existingSupplier(self::ICO_A);
        $userId = $this->batchUser($this->role(self::FULL_RIGHTS), [$targetId => $this->role(['utilities.import'])]);
        $token = $this->stageUpload('alfa.lz');
        $before = $this->supplierById($targetId);

        $start = $this->container->get(MoneyS3BatchAction::class)->start(
            $this->requestForUser($userId, ['tokens' => [$token], 'mode' => self::LIVE, 'existing' => MoneyS3BatchOptions::EXISTING_UPDATE, 'close_history' => true]),
            (new ResponseFactory())->createResponse(),
        );
        self::assertSame(201, $start->getStatusCode(), (string) $start->getBody());
        $item = $this->runJob((int) $this->json($start)['job_id']);

        self::assertSame(MigrationBatchRunner::FAILED, $item['status']);
        self::assertSame(MigrationTargetAuthorization::TARGET_FORBIDDEN, $item['summary']['access_denied']['code'] ?? null, (string) $item['error']);
        self::assertContains('accounting.journal.write', $item['summary']['access_denied']['rights']);
        self::assertNull($item['target_supplier_id']);
        $this->assertNothingWritten($targetId, $before);
    }

    /** Zkouška nanečisto do firmy jen s členstvím nesmí v protokolu ukázat data té firmy. */
    public function testDryRunIntoMemberOnlyCompanyIsRefusedWithoutProtocol(): void
    {
        $targetId = $this->existingSupplier(self::ICO_A);
        $userId = $this->batchUser($this->role(self::FULL_RIGHTS), [$targetId => $this->role(['invoices'], AccessLevel::READ)]);
        $token = $this->stageUpload('alfa.lz');

        $start = $this->container->get(MoneyS3BatchAction::class)->start(
            $this->requestForUser($userId, ['tokens' => [$token], 'mode' => self::DRY, 'existing' => MoneyS3BatchOptions::EXISTING_UPDATE]),
            (new ResponseFactory())->createResponse(),
        );
        self::assertSame(201, $start->getStatusCode(), (string) $start->getBody());
        $item = $this->runJob((int) $this->json($start)['job_id']);

        self::assertSame(MigrationBatchRunner::FAILED, $item['status']);
        self::assertSame(MigrationTargetAuthorization::TARGET_FORBIDDEN, $item['summary']['access_denied']['code'] ?? null, (string) $item['error']);
        self::assertArrayNotHasKey('protocol', $item['summary'], 'Zkouška bez práv nesmí uložit protokol s daty cílové firmy.');
        self::assertArrayNotHasKey('criteria', $item['summary']);
        self::assertNull($item['target_supplier_id']);
    }

    /** Role odebraná mezi zařazením dávky a zpracováním položky: worker do firmy nezapíše. */
    public function testRoleRevokedAfterQueueingStopsTheWrite(): void
    {
        $targetId = $this->existingSupplier(self::ICO_A);
        $targetRole = $this->role(self::FULL_RIGHTS);
        $userId = $this->batchUser($this->role(self::FULL_RIGHTS), [$targetId => $targetRole]);
        $token = $this->stageUpload('alfa.lz');
        $before = $this->supplierById($targetId);

        $start = $this->container->get(MoneyS3BatchAction::class)->start(
            $this->requestForUser($userId, ['tokens' => [$token], 'mode' => self::LIVE, 'existing' => MoneyS3BatchOptions::EXISTING_UPDATE, 'close_history' => true]),
            (new ResponseFactory())->createResponse(),
        );
        self::assertSame(201, $start->getStatusCode(), (string) $start->getBody());
        // Sdílené resolvery procesu si roli zapamatují; odebrání se musí projevit i tak.
        self::assertNotNull($this->container->get(CrossSupplierAuthorization::class)->backgroundRequestFor($userId, $targetId));
        $this->db->pdo()->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission_key = 'accounting.journal.write'")->execute([$targetRole]);

        $item = $this->runJob((int) $this->json($start)['job_id']);

        self::assertSame(MigrationBatchRunner::FAILED, $item['status']);
        self::assertSame(MigrationTargetAuthorization::TARGET_FORBIDDEN, $item['summary']['access_denied']['code'] ?? null, (string) $item['error']);
        $this->assertNothingWritten($targetId, $before);
    }

    /** Členství odebrané po zařazení dávky: worker do firmy nezapíše. */
    public function testMembershipRemovedAfterQueueingStopsTheWrite(): void
    {
        $targetId = $this->existingSupplier(self::ICO_A);
        $userId = $this->batchUser($this->role(self::FULL_RIGHTS), [$targetId => null]);
        $token = $this->stageUpload('alfa.lz');
        $before = $this->supplierById($targetId);

        $start = $this->container->get(MoneyS3BatchAction::class)->start(
            $this->requestForUser($userId, ['tokens' => [$token], 'mode' => self::LIVE, 'existing' => MoneyS3BatchOptions::EXISTING_UPDATE]),
            (new ResponseFactory())->createResponse(),
        );
        self::assertSame(201, $start->getStatusCode(), (string) $start->getBody());
        self::assertNotNull($this->container->get(CrossSupplierAuthorization::class)->backgroundRequestFor($userId, $targetId));
        $this->db->pdo()->prepare('DELETE FROM user_suppliers WHERE user_id = ? AND supplier_id = ?')->execute([$userId, $targetId]);

        $item = $this->runJob((int) $this->json($start)['job_id']);

        self::assertSame(MigrationBatchRunner::FAILED, $item['status']);
        self::assertSame(MigrationTargetAuthorization::TARGET_FORBIDDEN, $item['summary']['access_denied']['code'] ?? null, (string) $item['error']);
        $this->assertNothingWritten($targetId, $before);
    }

    /** „Přeskočit existující" s firmou bez práv: položka se přeskočí bez chyby, dávka nespadne. */
    public function testSkipWithCompanyWithoutRightsIsNoError(): void
    {
        $targetId = $this->existingSupplier(self::ICO_A);
        $userId = $this->batchUser($this->role(self::FULL_RIGHTS), [$targetId => $this->role(['utilities.import'])]);
        $token = $this->stageUpload('alfa.lz');
        $action = $this->container->get(MoneyS3BatchAction::class);

        $list = $this->json($action->listUploads($this->requestForUser($userId, []), (new ResponseFactory())->createResponse()));
        self::assertSame(MoneyS3BatchAction::ACCESS_NO_RIGHTS, $list['items'][0]['company']['access'], 'Průvodce ukáže, že k firmě chybí práva.');

        $start = $action->start(
            $this->requestForUser($userId, ['tokens' => [$token], 'mode' => self::LIVE, 'existing' => MoneyS3BatchOptions::EXISTING_SKIP]),
            (new ResponseFactory())->createResponse(),
        );
        self::assertSame(201, $start->getStatusCode(), (string) $start->getBody());
        $jobId = (int) $this->json($start)['job_id'];
        $item = $this->runJob($jobId);

        self::assertSame(MigrationBatchRunner::SKIPPED, $item['status']);
        self::assertNull($item['error']);
        self::assertSame(0, $this->rows('money_s3_imports', $targetId));
        $job = $this->container->get(ImportJobRepository::class)->find($jobId, $this->officeId);
        self::assertSame('completed', $job['status']);
    }

    /** Uživatel s právy ve více firmách převede dávkou všechny. */
    public function testLiveBatchIntoSeveralCompaniesWithRightsWorks(): void
    {
        $a = $this->existingSupplier(self::ICO_A);
        $b = $this->existingSupplier(self::ICO_B);
        $full = $this->role(self::FULL_RIGHTS);
        $userId = $this->batchUser($this->role(self::FULL_RIGHTS), [$a => $full, $b => null]);
        $tokens = [$this->stageUpload('alfa.lz'), $this->stageUpload('beta.lz')];

        $start = $this->container->get(MoneyS3BatchAction::class)->start(
            $this->requestForUser($userId, ['tokens' => $tokens, 'mode' => self::LIVE, 'existing' => MoneyS3BatchOptions::EXISTING_UPDATE, 'close_history' => true]),
            (new ResponseFactory())->createResponse(),
        );
        self::assertSame(201, $start->getStatusCode(), (string) $start->getBody());
        $jobId = (int) $this->json($start)['job_id'];
        $this->container->get(MoneyS3BatchJobService::class)->run($jobId);

        $items = $this->container->get(MigrationBatchRepository::class)->items($jobId, $this->officeId);
        foreach ($items as $item) {
            self::assertContains($item['status'], [MigrationBatchRunner::COMPLETED, MigrationBatchRunner::COMPLETED_WITH_WARNINGS], (string) $item['error']);
            self::assertSame('existing', $item['company_action']);
        }
        self::assertSame([$a, $b], array_column($items, 'target_supplier_id'));
        self::assertGreaterThan(0, $this->rows('journal_entries', $a));
        self::assertGreaterThan(0, $this->rows('journal_entries', $b));
    }

    /**
     * @param list<string> $files
     * @param list<array{filing:FiledDppoFiling,xml:string,file?:string}> $filings
     * @return list<array<string,mixed>>
     */
    private function runBatch(array $files, MoneyS3BatchOptions $options, ?MigrationBatchActor $actor = null, array $filings = []): array
    {
        $actor ??= new MigrationBatchActor($this->userId, null, true, false);
        return (new MigrationBatchRunner())->run(
            $files,
            fn (string $file, int $i): array => $this->importer->importCompany($this->tmp . '/' . $file, $this->tmp . '/work' . $i, $options, $actor, $filings),
            static fn (\Throwable $e): string => $e instanceof MoneyS3Exception ? $e->getMessage() : throw $e,
        );
    }

    /** @param array<string,mixed> $extra */
    private function options(string $mode, array $extra = []): MoneyS3BatchOptions
    {
        return MoneyS3BatchOptions::fromArray(['mode' => $mode, 'from_year' => 'auto', 'use_registry' => false] + $extra);
    }

    private function stageUpload(string $file): string
    {
        $store = MoneyS3BatchUploads::store();
        $token = $store->newToken();
        mkdir($store->dir($this->officeId, $token), 0755, true);
        copy($this->tmp . '/' . $file, MoneyS3BatchUploads::backupPath($this->officeId, $token));
        $ico = $file === 'alfa.lz' ? self::ICO_A : self::ICO_B;
        $store->writeMeta($this->officeId, $token, [
            'token' => $token, 'file_name' => $file, 'uploaded_at' => date('c'), 'uploaded_by' => $this->userId,
            'agenda' => ['ico' => $ico, 'name' => $file === 'alfa.lz' ? 'Dávková alfa s.r.o.' : 'Dávková beta s.r.o.', 'backup_at' => '10.01.2026 08:15'],
        ]);
        return $token;
    }

    private function existingSupplier(string $ico): int
    {
        $this->db->pdo()->prepare(
            "INSERT INTO supplier (company_name, ic, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
             SELECT CONCAT('Syntetická cílová firma ', ?), ?, street, city, zip, country_id, 'cil@example.invalid', default_currency_id, default_vat_rate_id
               FROM supplier WHERE id = ?"
        )->execute([$ico, $ico, $this->officeId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param list<string> $permissions */
    private function role(array $permissions, AccessLevel $level = AccessLevel::WRITE): int
    {
        $this->db->pdo()->prepare("INSERT INTO roles (name, role_type, is_active) VALUES (?, 'staff', 1)")
            ->execute(['Syntetická role dávky ' . bin2hex(random_bytes(4))]);
        $roleId = (int) $this->db->pdo()->lastInsertId();
        $insert = $this->db->pdo()->prepare('INSERT INTO role_permissions (role_id, permission_key, access_level) VALUES (?, ?, ?)');
        foreach ($permissions as $permission) {
            $insert->execute([$roleId, $permission, $level->value]);
        }
        return $roleId;
    }

    /**
     * Uživatel s výchozí rolí, členem kanceláře (bez přepsané role) a cílových firem.
     *
     * @param array<int,?int> $targets firma → přepsaná role (null = výchozí)
     */
    private function batchUser(int $defaultRoleId, array $targets): int
    {
        $this->db->pdo()->prepare(
            "INSERT INTO users (email, password_hash, name, role_id, locale, is_active)
             VALUES (?, 'disabled-test-password', 'Syntetický uživatel dávky', ?, 'cs', 1)"
        )->execute(['money-batch-' . bin2hex(random_bytes(6)) . '@example.invalid', $defaultRoleId]);
        $userId = (int) $this->db->pdo()->lastInsertId();
        $assign = $this->db->pdo()->prepare('INSERT INTO user_suppliers (user_id, supplier_id, role_id) VALUES (?, ?, ?)');
        $assign->execute([$userId, $this->officeId, null]);
        foreach ($targets as $supplierId => $roleId) {
            $assign->execute([$userId, $supplierId, $roleId]);
        }
        return $userId;
    }

    /**
     * Požadavek v kanceláři za skutečného uživatele s rolí z databáze (jako po middlewaru).
     *
     * @param array<string,mixed> $body
     */
    private function requestForUser(int $userId, array $body): \Psr\Http\Message\ServerRequestInterface
    {
        $authorization = $this->container->get(CrossSupplierAuthorization::class);
        $user = $authorization->activeUser($userId);
        self::assertNotNull($user);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/admin/imports/money-s3/batch/start')
            ->withAttribute(AuthMiddleware::ATTR_USER, $user);
        $scoped = $authorization->scopedRequest($request, $this->officeId);
        self::assertNotNull($scoped);
        return $scoped->withParsedBody($body);
    }

    /** @return array<string,mixed> jediná položka dávky po doběhnutí jobu */
    private function runJob(int $jobId): array
    {
        $this->container->get(MoneyS3BatchJobService::class)->run($jobId);
        $items = $this->container->get(MigrationBatchRepository::class)->items($jobId, $this->officeId);
        self::assertCount(1, $items);
        return $items[0];
    }

    /** @param array<string,mixed> $before */
    private function assertNothingWritten(int $supplierId, array $before): void
    {
        self::assertSame(0, $this->rows('money_s3_imports', $supplierId), 'Bez oprávnění nesmí vzniknout běh převodu.');
        foreach (['journal_entries', 'invoices', 'purchase_invoices', 'cash_documents', 'clients'] as $table) {
            self::assertSame(0, $this->rows($table, $supplierId), "Bez oprávnění nesmí do firmy přibýt {$table}.");
        }
        $after = $this->supplierById($supplierId);
        unset($before['updated_at'], $after['updated_at']);
        self::assertSame($before, $after, 'Nastavení firmy se bez oprávnění nesmí změnit.');
    }

    /** @return array<string,mixed> */
    private function supplierById(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        return (array) $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function filedXml(int $year, string $ic, ?array $calc = null): string
    {
        $calc ??= (new DppoReturnCalculator())->compute(['vh' => 10_000], [], TaxConstants::forYear($year));
        return (new DppoXmlBuilder())->build([
            'company_name' => 'Dávková alfa s.r.o.', 'street' => 'Účetní 12', 'city' => 'Brno', 'zip' => '60200',
            'country_iso2' => 'CZ', 'ic' => $ic, 'dic' => 'CZ' . $ic, 'taxpayer_type' => 'po', 'financial_office_code' => '451',
        ], $year, $calc)['xml'];
    }

    /** @param array<string,mixed> $body */
    private function request(array $body, ?EffectiveRole $role = null): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/admin/imports/money-s3/batch/start')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->officeId)
            ->withAttribute('auth.effective_role', $role ?? new EffectiveRole(1, 'Superadmin', 'superadmin', true, [], 'superadmin'))
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withParsedBody($body);
    }

    /** @return array<string,mixed> */
    private function json(ResponseInterface $response): array
    {
        return (array) json_decode((string) $response->getBody(), true);
    }

    /** @return array<string,mixed> */
    private function supplierRow(string $ico): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT * FROM supplier WHERE TRIM(LEADING '0' FROM ic) = ?");
        $stmt->execute([$ico]);
        return (array) $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function rows(string $table, ?int $supplierId, string $where = '1=1'): int
    {
        $sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}" . ($supplierId !== null ? ' AND ' . ($table === 'supplier' ? 'id' : 'supplier_id') . ' = ' . $supplierId : '');
        return (int) $this->db->pdo()->query($sql)->fetchColumn();
    }
}

