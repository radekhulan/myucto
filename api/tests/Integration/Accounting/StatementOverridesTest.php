<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\Reports\StatementOverrideAction;
use MyInvoice\Bootstrap;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\StatementDefinitionRepository;
use MyInvoice\Repository\StatementOverrideRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\EntityCategoryService;
use MyInvoice\Service\Accounting\Reports\FinancialStatementService;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Accounting\Reports\StatementMapResolver;
use MyInvoice\Service\Accounting\Reports\StatementOverrideService;
use MyInvoice\Service\Accounting\Reports\StatementOverrideSuggester;
use MyInvoice\Service\Tax\Return\DppoReconciliationService;
use MyInvoice\Service\Tax\Return\FiledDppoPeriod;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response as Psr7Response;
use Slim\Psr7\UploadedFile;

/**
 * Výjimky mapování účtů do výkazů pro konkrétní firmu.
 *
 * Scénář: firma má od společníka půjčku na analytice 365.100 (500 000 Kč, splatná za víc
 * než rok) a běžný závazek ke společníkům na 365.200 (30 000 Kč). Globální mapa dá celou
 * syntetiku 365 do krátkodobých závazků (P.C.II.8.1.). Výjimka na analytiku 365.100 ji musí
 * přesunout do dlouhodobých (P.C.I.9.1.) v rozvaze i v příloze přiznání DPPO, u jiné firmy
 * nesmí změnit nic a návrh z podaného přiznání musí přesun sám najít.
 */
#[Group('integration')]
final class StatementOverridesTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const YEAR = 2093;
    private const ENDS_ON = self::YEAR . '-12-31';
    /** Hospodářský rok s označením YEAR - 1, který končí v roce YEAR. */
    private const FISCAL_YEAR = [(self::YEAR - 1) . '-07-01', self::YEAR . '-06-30'];
    private const LONG_TERM = 'P.C.I.9.1.';
    private const SHORT_TERM = 'P.C.II.8.1.';

    private Connection $db;
    private FinancialStatementService $statements;
    private StatementDefinitionRepository $definitions;
    private StatementOverrideService $overrides;
    private StatementOverrideSuggester $suggester;
    private StatementMapResolver $maps;
    private EntityCategoryService $categories;
    private StatementOverrideAction $action;
    private PostingService $posting;
    private AccountingPeriodRepository $periods;
    private ChartOfAccountsSeeder $seeder;
    private TaxSubmissionRepository $submissions;

    private int $sourceSupplierId = 0;
    private int $supplierId = 0;
    private int $periodId = 0;
    private int $userId = 0;
    private int $versionId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db          = $c->get(Connection::class);
            $this->statements  = $c->get(FinancialStatementService::class);
            $this->definitions = $c->get(StatementDefinitionRepository::class);
            $this->overrides   = $c->get(StatementOverrideService::class);
            $this->suggester   = $c->get(StatementOverrideSuggester::class);
            $this->maps        = $c->get(StatementMapResolver::class);
            $this->categories  = $c->get(EntityCategoryService::class);
            $this->action      = $c->get(StatementOverrideAction::class);
            $this->posting     = $c->get(PostingService::class);
            $this->periods     = $c->get(AccountingPeriodRepository::class);
            $this->seeder      = $c->get(ChartOfAccountsSeeder::class);
            $this->submissions = $c->get(TaxSubmissionRepository::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->sourceSupplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->sourceSupplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí supplier / user.');
        }
        $version = $this->definitions->findVersion('balance_sheet', self::ENDS_ON);
        if ($version === null) {
            $this->markTestSkipped('Chybí verze rozvahy.');
        }
        $this->versionId = (int) $version['id'];

        $pdo->beginTransaction();
        $this->inTx = true;
        [$this->supplierId, $this->periodId] = $this->createCompanyWithShareholderLoan();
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

    public function testAnalyticOverrideMovesAmountInBalanceSheetAndDppoAppendix(): void
    {
        $before = $this->liabilities($this->supplierId, $this->periodId);
        self::assertEqualsWithDelta(530_000.0, $before[self::SHORT_TERM], 0.01, 'Bez výjimky je celá 365 krátkodobá.');
        self::assertEqualsWithDelta(0.0, $before[self::LONG_TERM], 0.01);

        $this->overrides->save($this->supplierId, $this->versionId, [
            ['account_prefix' => '365.100', 'row_code' => self::LONG_TERM, 'note' => 'Půjčka splatná za 3 roky'],
        ], $this->userId);

        $sheet = $this->statements->balanceSheet($this->supplierId, $this->periodId, self::ENDS_ON, 'full');
        $after = $this->liabilities($this->supplierId, $this->periodId);
        self::assertEqualsWithDelta(500_000.0, $after[self::LONG_TERM], 0.01, 'Analytika s výjimkou je v dlouhodobých závazcích.');
        self::assertEqualsWithDelta(30_000.0, $after[self::SHORT_TERM], 0.01, 'Zbytek syntetiky zůstává krátkodobý.');
        self::assertEqualsWithDelta($before['PASIVA'], $after['PASIVA'], 0.01, 'Přesun mezi řádky nemění pasiva celkem.');
        self::assertTrue($sheet['checks']['balanced'], 'Rozvaha musí zůstat vyrovnaná.');

        // Příloha přiznání DPPO — stejná cesta jako podání (FinancialStatementService → DppoXmlBuilder).
        $appendix = $this->suggester->appAppendix($this->supplierId, $this->periodId);
        self::assertSame(500, $appendix['VetaUD'][43]['kc_sled'] ?? null, 'VetaUD ř. 43 (C.I.9.1. závazky ke společníkům dlouhodobé).');
        self::assertSame(30, $appendix['VetaUD'][57]['kc_sled'] ?? null, 'VetaUD ř. 57 (C.II.8.1. závazky ke společníkům krátkodobé).');
    }

    public function testCompanyWithoutOverridesUsesTheGlobalMapUnchanged(): void
    {
        $version = (array) $this->definitions->findVersionById($this->versionId);
        $global = array_map(
            static fn (array $m): array => $m + ['source' => 'global'],
            $this->definitions->accountMap($this->versionId),
        );
        self::assertSame($global, $this->maps->accountMap($version, $this->supplierId), 'Bez výjimek je sloučená mapa globální mapou.');

        $rows = $this->liabilities($this->supplierId, $this->periodId);
        self::assertEqualsWithDelta(530_000.0, $rows[self::SHORT_TERM], 0.01, 'Analytiky 365.x se bez výjimky sčítají pod syntetiku.');
    }

    public function testOverridesAreIsolatedPerCompany(): void
    {
        [$otherSupplier, $otherPeriod] = $this->createCompanyWithShareholderLoan();

        $saved = $this->overrides->save($this->supplierId, $this->versionId, [
            ['account_prefix' => '365.100', 'row_code' => self::LONG_TERM],
        ], $this->userId);

        self::assertEqualsWithDelta(500_000.0, $this->liabilities($this->supplierId, $this->periodId)[self::LONG_TERM], 0.01);
        $other = $this->liabilities($otherSupplier, $otherPeriod);
        self::assertEqualsWithDelta(0.0, $other[self::LONG_TERM], 0.01, 'Výjimka jedné firmy se nesmí projevit u jiné.');
        self::assertEqualsWithDelta(530_000.0, $other[self::SHORT_TERM], 0.01);

        $list = $this->call('list', 'GET', 'readonly', ['period_id' => (string) $otherPeriod], [], [], $otherSupplier);
        self::assertSame(200, $list['status']);
        self::assertSame([], $list['body']['overrides'], 'Cizí firma výjimku nevidí.');

        $id = (string) $saved[0]['id'];
        $update = $this->call('update', 'PUT', 'accountant', [], ['id' => $id], ['row_code' => self::SHORT_TERM], $otherSupplier);
        self::assertSame(404, $update['status'], 'Cizí firma výjimku neupraví.');
        $delete = $this->call('delete', 'DELETE', 'accountant', [], ['id' => $id], [], $otherSupplier);
        self::assertSame(404, $delete['status'], 'Cizí firma výjimku nesmaže.');
    }

    public function testAccountListShowsWhereAccountsGoAndWhy(): void
    {
        $this->overrides->save($this->supplierId, $this->versionId, [
            ['account_prefix' => '365.100', 'row_code' => self::LONG_TERM],
        ], $this->userId);

        $res = $this->call('list', 'GET', 'readonly', ['period_id' => (string) $this->periodId, 'statement_type' => 'balance_sheet']);
        self::assertSame(200, $res['status']);
        $accounts = array_column($res['body']['accounts'], null, 'account_code');

        self::assertSame(self::LONG_TERM, $accounts['365.100']['mappings'][0]['row_code']);
        self::assertSame('override', $accounts['365.100']['mappings'][0]['source']);
        self::assertSame(self::SHORT_TERM, $accounts['365.200']['mappings'][0]['row_code']);
        self::assertSame('global', $accounts['365.200']['mappings'][0]['source']);
        self::assertEqualsWithDelta(-500_000.0, $accounts['365.100']['balance'], 0.01);
        self::assertNull($res['body']['filed_return'], 'Firma nemá v evidenci podané DPPO.');
    }

    public function testPreviewShowsImpactWithoutSaving(): void
    {
        $res = $this->call('preview', 'POST', 'accountant', [], [], [
            'period_id' => $this->periodId,
            'statement_type' => 'balance_sheet',
            'overrides' => [['account_prefix' => '365.100', 'row_code' => self::LONG_TERM]],
        ]);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE) ?: '');
        $rows = array_column($res['body']['rows'], null, 'row_code');
        self::assertEqualsWithDelta(500_000.0, $rows[self::LONG_TERM]['delta'], 0.01);
        self::assertEqualsWithDelta(-500_000.0, $rows[self::SHORT_TERM]['delta'], 0.01);
        self::assertArrayNotHasKey('PASIVA', $rows, 'Pasiva celkem se nemění.');
        self::assertTrue($res['body']['balanced_after']);

        self::assertSame([], $this->maps->overridesFor($this->supplierId, $this->versionId), 'Náhled nic neuloží.');
    }

    public function testWritesRequireAccountantAndValidateRows(): void
    {
        $body = ['version_id' => $this->versionId, 'overrides' => [['account_prefix' => '365.100', 'row_code' => self::LONG_TERM]]];

        self::assertSame(403, $this->call('save', 'PUT', 'readonly', [], [], $body)['status'], 'Jen pro čtení nesmí zapisovat.');
        self::assertSame(200, $this->call('save', 'PUT', 'accountant', [], [], $body)['status']);

        $bad = $this->call('save', 'PUT', 'accountant', [], [], [
            'version_id' => $this->versionId,
            'overrides' => [['account_prefix' => '365.100', 'row_code' => 'NEEXISTUJE']],
        ]);
        self::assertSame(422, $bad['status']);

        $dup = $this->call('save', 'PUT', 'accountant', [], [], [
            'version_id' => $this->versionId,
            'overrides' => [
                ['account_prefix' => '365.100', 'row_code' => self::LONG_TERM],
                ['account_prefix' => '365.100', 'row_code' => self::SHORT_TERM, 'balance_condition' => 'credit'],
            ],
        ]);
        self::assertSame(422, $dup['status'], 'Dvě výjimky pro stejnou stranu zůstatku jsou chyba.');
    }

    public function testSuggesterFindsTheMoveFromFiledReturn(): void
    {
        // „Podané" přiznání: příloha, jak vyšla s půjčkou správně v dlouhodobých závazcích.
        $this->overrides->save($this->supplierId, $this->versionId, [
            ['account_prefix' => '365.100', 'row_code' => self::LONG_TERM],
        ], $this->userId);
        $filed = $this->suggester->appAppendix($this->supplierId, $this->periodId);
        $this->overrides->save($this->supplierId, $this->versionId, [], $this->userId);

        $out = $this->suggester->suggestFromXml($this->supplierId, $this->periodId, $this->filedXml($filed));

        $byAccount = array_column($out['suggestions'], null, 'account_code');
        self::assertArrayHasKey('365.100', $byAccount, 'Návrh musí najít analytiku, jejíž zůstatek vysvětluje rozdíl.');
        self::assertSame(self::SHORT_TERM, $byAccount['365.100']['from_row_code']);
        self::assertSame(self::LONG_TERM, $byAccount['365.100']['to_row_code']);
        self::assertSame(500, $byAccount['365.100']['amount_thousands']);
        self::assertFalse($byAccount['365.100']['ambiguous']);
        self::assertArrayNotHasKey('365.200', $byAccount, 'Účet, který rozdíl nevysvětluje, se nenavrhuje.');

        self::assertSame([], $this->maps->overridesFor($this->supplierId, $this->versionId), 'Návrh nic nezapisuje.');
    }

    /**
     * Malá (tady mikro) ÚJ může podat rozvahu v PLNÉM rozsahu. Kdyby aplikace svou přílohu
     * postavila ve zkráceném rozsahu podle kategorie, podrobné řádky by jí vyšly nulové
     * a přesun mezi nimi by nešel najít — přesně to se stalo na převedených datech.
     */
    public function testSmallCompanyWithFullFiledReturnStillFindsTheMove(): void
    {
        $this->db->pdo()->prepare('DELETE FROM accounting_supplier_settings WHERE supplier_id = ?')
            ->execute([$this->supplierId]);
        self::assertNotSame('full', $this->categories->statementScope($this->supplierId, $this->periodId),
            'Fixture musí být malá nebo mikro ÚJ.');

        $this->overrides->save($this->supplierId, $this->versionId, [
            ['account_prefix' => '365.100', 'row_code' => self::LONG_TERM],
        ], $this->userId);
        $filed = $this->suggester->appAppendix($this->supplierId, $this->periodId, 'full');
        $this->overrides->save($this->supplierId, $this->versionId, [], $this->userId);

        $out = $this->suggester->suggestFromXml($this->supplierId, $this->periodId, $this->filedXml($filed));

        self::assertSame('full', $out['scope'], 'Rozsah přílohy aplikace se řídí podáním.');
        $byAccount = array_column($out['suggestions'], null, 'account_code');
        self::assertArrayHasKey('365.100', $byAccount);
        self::assertSame(self::LONG_TERM, $byAccount['365.100']['to_row_code']);
    }

    /**
     * Víc analytik jedné syntetiky přesunutých společně („365.*") a dva přesuny do
     * téhož cílového řádku — žádný jednotlivý účet rozdíl sám nevysvětlí.
     */
    public function testGroupedAnalyticsAndSeveralMovesIntoOneRow(): void
    {
        $this->overrides->save($this->supplierId, $this->versionId, [
            ['account_prefix' => '365.', 'row_code' => self::LONG_TERM],
            ['account_prefix' => '379.900', 'row_code' => self::LONG_TERM],
        ], $this->userId);
        $parent = $this->db->pdo()->prepare("SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '379'");
        $parent->execute([$this->supplierId]);
        $this->db->pdo()->prepare(
            "INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active)
             VALUES (?, '379.900', 'Jiné závazky dlouhodobé', 'liability', 'credit', 0, ?, 1)"
        )->execute([$this->supplierId, (int) $parent->fetchColumn()]);
        $this->post($this->supplierId, '311', '379.900', 70_000.00);

        $filed = $this->suggester->appAppendix($this->supplierId, $this->periodId, 'full');
        $this->overrides->save($this->supplierId, $this->versionId, [], $this->userId);

        $out = $this->suggester->suggestFromXml($this->supplierId, $this->periodId, $this->filedXml($filed));
        $prefixes = [];
        foreach ($out['suggestions'] as $s) {
            foreach ($s['overrides'] as $o) {
                $prefixes[$o['account_prefix']] = $o['row_code'];
            }
        }

        self::assertSame(self::LONG_TERM, $prefixes['365.'] ?? null, 'Obě analytiky 365 jako jeden prefix.');
        self::assertSame(self::LONG_TERM, $prefixes['379.900'] ?? null, 'Druhý přesun do stejného řádku.');
    }

    /** Kalendářní rok: podání archivované pod rokem období se najde a návrh z něj vyjde jako dosud. */
    public function testArchivedReturnOfACalendarYearIsFound(): void
    {
        $submission = $this->archiveFiled(self::YEAR, $this->filedXml($this->longTermAppendix()));

        $this->assertSuggestsFrom($submission, self::YEAR);
    }

    /**
     * Hospodářský rok 7/2092 – 6/2093 má označení 2092 a pod ním TaxReturnService archivuje i podané přiznání.
     * Podání za další rok (označení 2093) se nesmí vzít, i když je novější a období končí v roce 2093.
     */
    public function testArchivedReturnOfAFiscalYearIsFoundByThePeriodLabel(): void
    {
        $this->useFiscalYear();
        $own = $this->archiveFiled(self::YEAR - 1, $this->filedXml($this->longTermAppendix(), ...self::FISCAL_YEAR));

        $this->assertSuggestsFrom($own, self::YEAR - 1);

        $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-07-01', (self::YEAR + 1) . '-06-30');
        $this->archiveFiled(self::YEAR, $this->filedXml([], self::YEAR . '-07-01', (self::YEAR + 1) . '-06-30'), (self::YEAR + 1) . '-10-01 10:00:00');

        $this->assertSuggestsFrom($own, self::YEAR - 1);
    }

    /** Je-li podané jen přiznání za další rok, vybrané období podané přiznání nemá. */
    public function testReturnOfTheNextFiscalYearIsNotOfferedForThisOne(): void
    {
        $this->useFiscalYear();
        $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-07-01', (self::YEAR + 1) . '-06-30');
        $this->archiveFiled(self::YEAR, $this->filedXml($this->longTermAppendix(), self::YEAR . '-07-01', (self::YEAR + 1) . '-06-30'));

        self::assertNull($this->suggester->filedReturnForPeriod($this->supplierId, $this->periodId));
        $answer = $this->call('suggestions', 'GET', 'accountant', ['period_id' => (string) $this->periodId]);
        self::assertSame([404, 'filed_return_missing'], [$answer['status'], $answer['body']['error']['code'] ?? null]);
        self::assertSame(StatementOverrideSuggester::FILED_MISSING . (self::YEAR - 1), $answer['body']['error']['message']);
        self::assertStringEndsWith('Period year: ' . (self::YEAR - 1), ErrorCatalog::lookup($answer['body']['error']['message'], 'en'));
    }

    /** Hospodářský rok 7/2092 – 6/2093 a zkrácené období 7/2093 – 12/2093 končí v témže kalendářním roce. */
    public function testTwoPeriodsEndingInTheSameYearAreToldApart(): void
    {
        $this->useFiscalYear();
        $shortId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-07-01', self::ENDS_ON);
        $appendix = $this->longTermAppendix();
        $fiscalXml = $this->filedXml($appendix, ...self::FISCAL_YEAR);
        $shortXml = $this->filedXml($appendix, self::YEAR . '-07-01', self::ENDS_ON);

        $own = $this->upload($this->periodId, $fiscalXml);
        self::assertSame([200, self::YEAR - 1], [$own['status'], $own['body']['year'] ?? null], json_encode($own, JSON_UNESCAPED_UNICODE));
        $short = $this->upload($shortId, $shortXml);
        self::assertSame([200, self::YEAR], [$short['status'], $short['body']['year'] ?? null], json_encode($short, JSON_UNESCAPED_UNICODE));

        foreach ([[$this->periodId, $shortXml, self::YEAR, self::YEAR - 1], [$shortId, $fiscalXml, self::YEAR - 1, self::YEAR]] as [$periodId, $xml, $filed, $selected]) {
            $answer = $this->upload($periodId, $xml);
            self::assertSame([422, 'filed_year_mismatch'], [$answer['status'], $answer['body']['error']['code'] ?? null]);
            self::assertSame(StatementOverrideSuggester::YEAR_MISMATCH . "{$filed} / {$selected}", $answer['body']['error']['message']);
            self::assertStringStartsWith('The return belongs to a different', ErrorCatalog::lookup($answer['body']['error']['message'], 'en'));
        }

        $fiscal = $this->archiveFiled(self::YEAR - 1, $fiscalXml);
        $shortSubmission = $this->archiveFiled(self::YEAR, $shortXml);
        self::assertSame($fiscal, $this->suggester->filedReturnForPeriod($this->supplierId, $this->periodId)['submission_id'] ?? null);
        self::assertSame($shortSubmission, $this->suggester->filedReturnForPeriod($this->supplierId, $shortId)['submission_id'] ?? null);
    }

    /** Neurčitelné nebo cizí období je chyba vstupu s hláškou z {@see FiledDppoPeriod}, ne chyba serveru. */
    public function testUploadedReturnForAnUnknownPeriodIsAnInputError(): void
    {
        $appendix = $this->longTermAppendix();

        $missing = $this->upload($this->periodId, $this->filedXml($appendix, null, null));
        self::assertSame([422, 'filed_period_missing', FiledDppoPeriod::MISSING],
            [$missing['status'], $missing['body']['error']['code'] ?? null, $missing['body']['error']['message'] ?? null]);

        // Jen jedno chybějící nebo neexistující datum; 31. 2. se nesmí přetočit na březen.
        $valid = $this->filedXml($appendix);
        foreach (['', '31.02.' . self::YEAR] as $from) {
            $xml = str_replace('zdobd_od="01.01.' . self::YEAR . '"', 'zdobd_od="' . $from . '"', $valid);
            self::assertNotSame($valid, $xml);
            $answer = $this->upload($this->periodId, $xml);
            self::assertSame([422, 'filed_period_missing'], [$answer['status'], $answer['body']['error']['code'] ?? null], $from);
        }

        // Prodloužené první období, které firma vede od 1. 1.: stejný konec, jiný rok začátku.
        $longer = $this->upload($this->periodId, $this->filedXml($appendix, (self::YEAR - 1) . '-10-01', self::ENDS_ON));
        self::assertSame([422, 'filed_period_differs'], [$longer['status'], $longer['body']['error']['code'] ?? null]);

        $differs = $this->upload($this->periodId, $this->filedXml($appendix, ...self::FISCAL_YEAR));
        self::assertSame([422, 'filed_period_differs'], [$differs['status'], $differs['body']['error']['code'] ?? null]);
        self::assertStringStartsWith(FiledDppoPeriod::DIFFERS, $differs['body']['error']['message']);
    }

    /** Podání z archivu, jehož období už účetnímu období neodpovídá, skončí stejnou chybou jako nahrané. */
    public function testArchivedReturnForAnotherPartOfTheYearIsRefused(): void
    {
        $this->archiveFiled(self::YEAR, $this->filedXml($this->longTermAppendix(), self::YEAR . '-01-01', self::YEAR . '-06-30'));

        $answer = $this->call('suggestions', 'GET', 'accountant', ['period_id' => (string) $this->periodId]);
        self::assertSame([422, 'filed_period_differs'], [$answer['status'], $answer['body']['error']['code'] ?? null]);
    }

    /** Jiný den začátku v témže roce (den vzniku proti 1. 1.) návrh nezastaví, ale upozorní na něj jako porovnání přiznání. */
    public function testDifferentFirstDayOfTheSameYearIsReportedWithTheSuggestions(): void
    {
        $xml = $this->filedXml($this->longTermAppendix());
        self::assertNull($this->upload($this->periodId, $xml)['body']['period_notice']);

        $this->db->pdo()->prepare('UPDATE accounting_periods SET starts_on = ? WHERE id = ?')->execute([self::YEAR . '-03-15', $this->periodId]);
        $answer = $this->upload($this->periodId, $xml);
        self::assertSame(200, $answer['status'], json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertStringStartsWith(FiledDppoPeriod::OTHER_START, (string) $answer['body']['period_notice']);
        self::assertContains('365.100', array_column($answer['body']['suggestions'], 'account_code'));

        $this->archiveFiled(self::YEAR, $xml);
        $archived = $this->call('suggestions', 'GET', 'accountant', ['period_id' => (string) $this->periodId]);
        self::assertSame($answer['body']['period_notice'], $archived['body']['period_notice'] ?? null);
    }

    /** @return array<string,array{0:string,1:string}> den přechodu z vyhlášky 504 na 500, důvod v upozornění */
    public static function priorObstacles(): array
    {
        return [
            'změna uvnitř minulého období' => [(self::YEAR - 1) . '-04-01', 'DPPO vyžaduje stejný účetní rámec v celém skutečném zdaňovacím období.'],
            'celé minulé období podle 504' => [self::YEAR . '-01-01', StatementOverrideSuggester::PRIOR_504],
        ];
    }

    /** Překážka jen v minulém období: návrhy vybraného období zůstanou, důvod vynechání je v upozornění. */
    #[DataProvider('priorObstacles')]
    public function testObstacleInThePriorPeriodKeepsTheSuggestions(string $changedOn, string $reason): void
    {
        $appendix = $this->longTermAppendix();
        $appendix['VetaUD'][1]['kc_min'] = 5;
        $this->periods->create($this->supplierId, self::YEAR - 1, (self::YEAR - 1) . '-01-01', (self::YEAR - 1) . '-12-31');
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM supplier_accounting_frameworks WHERE supplier_id = ?')->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, ?, 'cz_504'), (?, ?, 'cz_500')")
            ->execute([$this->supplierId, (self::YEAR - 1) . '-01-01', $this->supplierId, $changedOn]);

        $answer = $this->upload($this->periodId, $this->filedXml($appendix));
        self::assertSame(200, $answer['status'], json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertContains('365.100', array_column($answer['body']['suggestions'], 'account_code'));
        self::assertNull($answer['body']['prior_period']);
        $notice = StatementOverrideSuggester::PRIOR_SKIPPED . $reason;
        self::assertSame($notice, $answer['body']['period_notice']);
        foreach ([StatementOverrideSuggester::PRIOR_SKIPPED, $reason] as $text) {
            self::assertNotSame($text, ErrorCatalog::lookup($text, 'en'));
        }

        // Období celé podle 504 se neporovná ani po opravě výjimek, chyba výkazu proto důvod nemění.
        $obstacle = (new \ReflectionMethod($this->suggester, 'priorObstacle'))
            ->invoke($this->suggester, $this->supplierId, $this->periodId, new ReportException('statement_mapping_invalid', 'technický text', 422));
        self::assertSame(StatementOverrideSuggester::PRIOR_504, $obstacle);

        // Souběh s jiným dnem začátku: obě upozornění jako samostatné věty.
        $pdo->prepare('UPDATE accounting_periods SET starts_on = ? WHERE id = ?')->execute([self::YEAR . '-03-15', $this->periodId]);
        $both = (string) $this->upload($this->periodId, $this->filedXml($appendix))['body']['period_notice'];
        self::assertStringStartsWith(FiledDppoPeriod::OTHER_START, $both);
        self::assertStringEndsWith('. ' . $notice, $both);
    }

    /** Výkaz minulého období nejde sestavit (výjimka tehdy platila jen pro jednu stranu zůstatku): návrhy zůstanou a důvod není technický. */
    public function testUnbuildablePriorStatementKeepsTheSuggestions(): void
    {
        $appendix = $this->longTermAppendix();
        $appendix['VetaUD'][1]['kc_min'] = 5;
        $this->periods->create($this->supplierId, self::YEAR - 1, (self::YEAR - 1) . '-01-01', (self::YEAR - 1) . '-12-31');
        $this->storeOneSidedOverrides();

        $answer = $this->upload($this->periodId, $this->filedXml($appendix));
        self::assertSame(200, $answer['status'], json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertContains('365.100', array_column($answer['body']['suggestions'], 'account_code'));
        self::assertNull($answer['body']['prior_period']);
        self::assertSame(StatementOverrideSuggester::PRIOR_SKIPPED . StatementOverrideSuggester::PRIOR_UNBUILDABLE, $answer['body']['period_notice']);
        self::assertNotSame(StatementOverrideSuggester::PRIOR_UNBUILDABLE, ErrorCatalog::lookup(StatementOverrideSuggester::PRIOR_UNBUILDABLE, 'en'));

        // Ruční vyhláška 504 u roku bez podvojného účetnictví: důvodem není vyhláška, ale způsob vedení.
        $this->overrides->save($this->supplierId, $this->versionId, [], $this->userId);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET tax_accounting_decree = '504' WHERE id = ?")->execute([$this->supplierId]);
        $pdo->prepare('DELETE FROM supplier_accounting_modes WHERE supplier_id = ?')->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO supplier_accounting_modes (supplier_id, effective_from, accounting_mode) VALUES (?, '1900-01-01', 'tax_evidence'), (?, ?, 'double_entry')")
            ->execute([$this->supplierId, $this->supplierId, self::YEAR . '-01-01']);
        $manual = $this->upload($this->periodId, $this->filedXml($appendix));
        self::assertSame([200, StatementOverrideSuggester::PRIOR_SKIPPED . StatementOverrideSuggester::PRIOR_NOT_DOUBLE_ENTRY],
            [$manual['status'], $manual['body']['period_notice'] ?? null], json_encode($manual, JSON_UNESCAPED_UNICODE));
        self::assertNotSame(StatementOverrideSuggester::PRIOR_NOT_DOUBLE_ENTRY, ErrorCatalog::lookup(StatementOverrideSuggester::PRIOR_NOT_DOUBLE_ENTRY, 'en'));

        // Totéž při přechodu na podvojné účetnictví uprostřed minulého období.
        $pdo->prepare('DELETE FROM supplier_accounting_frameworks WHERE supplier_id = ?')->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, '1900-01-01', 'cz_504'), (?, ?, 'cz_500')")
            ->execute([$this->supplierId, $this->supplierId, self::YEAR . '-01-01']);
        $pdo->prepare("UPDATE supplier_accounting_modes SET effective_from = ? WHERE supplier_id = ? AND accounting_mode = 'double_entry'")
            ->execute([(self::YEAR - 1) . '-07-01', $this->supplierId]);
        $midYear = $this->upload($this->periodId, $this->filedXml($appendix));
        self::assertSame([200, $manual['body']['period_notice']], [$midYear['status'], $midYear['body']['period_notice'] ?? null], json_encode($midYear, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Strany zůstatku se ověřují pro každý rok zvlášť: kreditní výjimka jen pro část let debetní
     * výjimku bez omezení nepokryje.
     */
    public function testEveryYearNeedsBothBalanceSides(): void
    {
        $y = self::YEAR;
        $save = fn (array $years): array => $this->put(array_map(
            static fn (array $o): array => ['account_prefix' => '799', 'row_code' => self::LONG_TERM, 'balance_condition' => $o[0], 'valid_from_year' => $o[1], 'valid_to_year' => $o[2]],
            $years,
        ));
        foreach ([
            [[['debit', null, null], ['credit', $y, null]], ['do roku ' . ($y - 1), '(kreditní)']],
            [[['debit', null, null], ['credit', $y - 1, $y]], ['do roku ' . ($y - 2), 'od roku ' . ($y + 1)]],
            [[['credit', $y - 3, $y], ['debit', $y, $y]], ['v letech ' . ($y - 3) . ' až ' . ($y - 1), '(debetní)']],
            [[['any', null, $y - 2], ['debit', $y - 1, null], ['credit', $y, null]], ['v roce ' . ($y - 1)]],
            [[['debit', null, null]], ['platí jen pro jednu stranu']],
        ] as [$set, $parts]) {
            $answer = $save($set);
            self::assertSame(422, $answer['status'], json_encode($set));
            foreach (['účet 799', ...$parts] as $part) {
                self::assertStringContainsString($part, $answer['body']['error']['message']);
            }
        }
        // Úplné pokrytí v každém roce platnosti projde, i když je složené z víc úseků.
        foreach ([
            [['debit', null, null], ['credit', null, $y - 1], ['credit', $y, null]],
            [['any', null, $y - 1], ['debit', $y, null], ['credit', $y, null]],
        ] as $set) {
            $answer = $save($set);
            self::assertSame(200, $answer['status'], json_encode($answer, JSON_UNESCAPED_UNICODE));
        }
        // Druhou stranu, kterou má mapa výkazu, výjimka doplňovat nemusí.
        self::assertSame(200, $this->put([
            ['account_prefix' => '365.100', 'row_code' => self::LONG_TERM, 'balance_condition' => 'credit', 'valid_from_year' => $y],
        ])['status']);
    }

    /** Sada uložená před kontrolou po letech: editor vadného roku se otevře, řekne co chybí a oprava jde zobrazit i uložit. */
    public function testStoredOneSidedSetCanBeRepaired(): void
    {
        $priorId = $this->periods->create($this->supplierId, self::YEAR - 1, (self::YEAR - 1) . '-01-01', (self::YEAR - 1) . '-12-31');
        $this->storeOneSidedOverrides();
        try {
            $this->statements->balanceSheet($this->supplierId, $priorId, (self::YEAR - 1) . '-12-31', 'full');
            self::fail('Rozvaha vadného roku se sestavit nemá.');
        } catch (ReportException $e) {
            self::assertSame('unpaired_balance_condition_prefix', $e->errorCode);
        }

        $gap = [['account_prefix' => '799', 'missing_side' => 'credit', 'valid_from_year' => null, 'valid_to_year' => self::YEAR - 1]];
        foreach ([$priorId, $this->periodId] as $periodId) {
            $overview = $this->overrides->overview($this->supplierId, $periodId, 'balance_sheet');
            self::assertSame($gap, $overview['one_sided']);
            self::assertNotSame([], $overview['accounts']);
        }

        $fixed = [['account_prefix' => '799', 'row_code' => self::LONG_TERM, 'balance_condition' => 'any']];
        $preview = $this->overrides->preview($this->supplierId, $priorId, 'balance_sheet', $fixed);
        self::assertTrue($preview['before_unavailable']);
        self::assertTrue($preview['balanced_after']);

        $ids = array_column($overview['overrides'], 'id', 'balance_condition');
        $this->overrides->delete($this->supplierId, $ids['credit']);
        $this->overrides->update($this->supplierId, $ids['debit'], ['balance_condition' => 'any']);
        self::assertSame([], $this->overrides->overview($this->supplierId, $priorId, 'balance_sheet')['one_sided']);
        self::assertTrue($this->statements->balanceSheet($this->supplierId, $priorId, (self::YEAR - 1) . '-12-31', 'full')['checks']['balanced']);

        $this->storeOneSidedOverrides();
        self::assertSame(200, $this->put($fixed)['status']);
    }

    /** @param list<array<string,mixed>> $overrides */
    private function put(array $overrides): array
    {
        return $this->call('save', 'PUT', 'accountant', [], [], ['version_id' => $this->versionId, 'overrides' => $overrides]);
    }

    private function storeOneSidedOverrides(): void
    {
        $row = ['account_prefix' => '799', 'row_code' => self::LONG_TERM, 'target' => 'gross', 'follows_prefix' => null, 'sign' => 1, 'note' => null, 'valid_to_year' => null];
        (new StatementOverrideRepository($this->db))->replaceForVersion($this->supplierId, $this->versionId, [
            $row + ['balance_condition' => 'debit', 'valid_from_year' => null],
            $row + ['balance_condition' => 'credit', 'valid_from_year' => self::YEAR],
        ], $this->userId);
    }

    /** Odmítnutí daňovou vrstvou až při sestavení přílohy (změna rámce uvnitř období) je také 422 s důvodem, ne 500. */
    public function testFrameworkChangeInsideThePeriodIsAnInputError(): void
    {
        $xml = $this->filedXml($this->longTermAppendix());
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM supplier_accounting_frameworks WHERE supplier_id = ?')->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, ?, 'cz_504'), (?, ?, 'cz_500')")
            ->execute([$this->supplierId, self::YEAR . '-01-01', $this->supplierId, self::YEAR . '-04-01']);

        $answer = $this->upload($this->periodId, $xml);
        self::assertSame([422, 'nonprofit_dppo_mixed_framework'], [$answer['status'], $answer['body']['error']['code'] ?? null]);
    }

    /** Sloupec minulého období u hospodářského roku: rok návrhu i konec platnosti výjimky jsou označení minulého období. */
    public function testPriorPeriodOfAFiscalYearKeepsItsLabel(): void
    {
        $this->useFiscalYear();
        $nextId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-07-01', (self::YEAR + 1) . '-06-30');
        $prior = [];
        foreach ($this->longTermAppendix() as $sentence => $rows) {
            foreach ($rows as $c => $values) {
                $prior[$sentence][$c] = $sentence === 'VetaUA' ? ['kc_netto_min' => $values['kc_netto'] ?? 0] : ['kc_min' => $values['kc_sled'] ?? 0];
            }
        }

        $answer = $this->upload($nextId, $this->filedXml($prior, self::YEAR . '-07-01', (self::YEAR + 1) . '-06-30'));
        self::assertSame([200, self::YEAR], [$answer['status'], $answer['body']['year'] ?? null], json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertSame(self::YEAR - 1, $answer['body']['prior_period']['year']);
        $byAccount = array_column($answer['body']['prior_period']['suggestions'], null, 'account_code');
        self::assertSame(self::YEAR - 1, $byAccount['365.100']['overrides'][0]['valid_to_year'] ?? null);
    }

    /** Nahrané přiznání jiné firmy se odmítne ještě před obdobím; vlastní archiv se podle IČO neposuzuje. */
    public function testUploadedReturnOfAnotherCompanyIsRefused(): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET ic = '01234567' WHERE id = ?")->execute([$this->supplierId]);
        $appendix = $this->longTermAppendix();
        $withIc = fn (string $ic, string $xml): string => str_replace('</DPPDP9>', '<VetaP rod_c="' . $ic . '"/></DPPDP9>', $xml);

        foreach ([$this->filedXml($appendix), $this->filedXml($appendix, ...self::FISCAL_YEAR)] as $xml) {
            $foreign = $this->upload($this->periodId, $withIc('12345679', $xml));
            self::assertSame([422, 'filed_other_company', DppoReconciliationService::OTHER_COMPANY . '12345679 / 01234567'],
                [$foreign['status'], $foreign['body']['error']['code'] ?? null, $foreign['body']['error']['message'] ?? null]);
        }
        self::assertSame(200, $this->upload($this->periodId, $withIc('1234567', $this->filedXml($appendix)))['status'], 'Úvodní nula nerozhoduje.');

        $this->db->pdo()->prepare("UPDATE supplier SET ic = '' WHERE id = ?")->execute([$this->supplierId]);
        self::assertSame(200, $this->upload($this->periodId, $withIc('12345679', $this->filedXml($appendix)))['status'], 'Bez vlastního IČO firmu porovnat nejde.');
        $this->db->pdo()->prepare("UPDATE supplier SET ic = '01234567' WHERE id = ?")->execute([$this->supplierId]);

        $this->assertSuggestsFrom($this->archiveFiled(self::YEAR, $withIc('12345679', $this->filedXml($appendix))), self::YEAR);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    /** Účetní období fixture jako hospodářský rok 7/2092 – 6/2093; zápisy z 30. 6. 2093 v něm zůstávají. */
    private function useFiscalYear(): void
    {
        $this->db->pdo()->prepare('UPDATE accounting_periods SET fiscal_year = ?, starts_on = ?, ends_on = ? WHERE id = ?')
            ->execute([self::YEAR - 1, ...self::FISCAL_YEAR, $this->periodId]);
    }

    /** @return array<string, array<int, array<string,int>>> příloha s půjčkou 365.100 v dlouhodobých závazcích */
    private function longTermAppendix(): array
    {
        $this->overrides->save($this->supplierId, $this->versionId, [
            ['account_prefix' => '365.100', 'row_code' => self::LONG_TERM],
        ], $this->userId);
        $appendix = $this->suggester->appAppendix($this->supplierId, $this->periodId);
        $this->overrides->save($this->supplierId, $this->versionId, [], $this->userId);

        return $appendix;
    }

    /** Podané přiznání v archivu pod označením účetního roku, jako ho ukládá TaxReturnService. */
    private function archiveFiled(int $year, string $xml, string $submittedAt = self::YEAR . '-09-30 10:00:00'): int
    {
        $id = $this->submissions->archive($this->supplierId, 'dppdp9', $year, null, null, $xml, [], 'passed', [], $this->userId);
        $this->submissions->markSubmitted($id, $this->supplierId, $submittedAt, null, $this->userId);

        return $id;
    }

    private function assertSuggestsFrom(int $submissionId, int $year): void
    {
        $filed = $this->suggester->filedReturnForPeriod($this->supplierId, $this->periodId);
        self::assertSame([$submissionId, $year], [$filed['submission_id'] ?? null, $filed['year'] ?? null]);

        $answer = $this->call('suggestions', 'GET', 'accountant', ['period_id' => (string) $this->periodId]);
        self::assertSame(200, $answer['status'], json_encode($answer, JSON_UNESCAPED_UNICODE));
        self::assertSame([$submissionId, $year], [$answer['body']['source']['submission_id'], $answer['body']['year']]);
        $byAccount = array_column($answer['body']['suggestions'], null, 'account_code');
        self::assertSame(self::LONG_TERM, $byAccount['365.100']['to_row_code'] ?? null);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function upload(int $periodId, string $xml): array
    {
        $file = new UploadedFile((new StreamFactory())->createStream($xml), 'podane.xml', 'application/xml', strlen($xml), UPLOAD_ERR_OK);

        return $this->call('suggestFromUpload', 'POST', 'accountant', ['period_id' => (string) $periodId], files: ['file' => $file]);
    }

    /** @return array{0:int,1:int} supplier, období */
    private function createCompanyWithShareholderLoan(): array
    {
        $pdo = $this->db->pdo();
        $supplierId = $this->createIsolatedSupplier($pdo, $this->sourceSupplierId);
        $this->seeder->seedForSupplier($supplierId);
        $periodId = $this->periods->create($supplierId, self::YEAR, self::YEAR . '-01-01', self::ENDS_ON);
        // Plný rozsah: jinak by malá/mikro ÚJ neposílala podřádky pasiv a přesun by nebyl vidět.
        $pdo->prepare(
            "INSERT INTO accounting_supplier_settings (supplier_id, statement_scope_override) VALUES (?, 'full')
             ON DUPLICATE KEY UPDATE statement_scope_override = 'full'"
        )->execute([$supplierId]);

        $parent = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '365'");
        $parent->execute([$supplierId]);
        $parentId = (int) $parent->fetchColumn();
        self::assertGreaterThan(0, $parentId, 'Osnova musí mít účet 365.');
        $insert = $pdo->prepare(
            "INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active)
             VALUES (?, ?, ?, 'liability', 'credit', 0, ?, 1)"
        );
        $insert->execute([$supplierId, '365.100', 'Půjčka od společníka', $parentId]);
        $insert->execute([$supplierId, '365.200', 'Ostatní závazky ke společníkům', $parentId]);

        $this->post($supplierId, '311', '365.100', 500_000.00);
        $this->post($supplierId, '311', '365.200', 30_000.00);
        $this->post($supplierId, '311', '602', 100_000.00);

        return [$supplierId, $periodId];
    }

    private function post(int $supplierId, string $debit, string $credit, float $amount): void
    {
        $this->posting->postDocument($supplierId, 'manual', null, [
            ['account_code' => $debit, 'side' => 'debit', 'amount' => $amount],
            ['account_code' => $credit, 'side' => 'credit', 'amount' => $amount],
        ], [
            'entry_date'  => self::YEAR . '-06-30',
            'description' => 'Test výjimek mapování ' . $debit . '/' . $credit,
            'posted'      => true,
            'user_id'     => $this->userId,
        ]);
    }

    /** @return array<string,float> pasiva podle kódu řádku */
    private function liabilities(int $supplierId, int $periodId): array
    {
        $out = [];
        foreach ($this->statements->balanceSheet($supplierId, $periodId, self::ENDS_ON, 'full')['liabilities'] as $r) {
            $out[(string) $r['row_code']] = (float) $r['amount'];
        }

        return $out;
    }

    /**
     * Minimální XML podaného přiznání s přílohou — jen to, co návrh čte.
     *
     * @param array<string, array<int, array<string,int>>> $appendix
     */
    private function filedXml(array $appendix, ?string $from = self::YEAR . '-01-01', ?string $to = self::ENDS_ON): string
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $root = $dom->appendChild($dom->createElement('Pisemnost'))->appendChild($dom->createElement('DPPDP9'));
        $vetaD = $dom->createElement('VetaD');
        foreach (['zdobd_od' => $from, 'zdobd_do' => $to] as $attr => $date) {
            if ($date !== null) {
                $vetaD->setAttribute($attr, (new \DateTimeImmutable($date))->format('d.m.Y'));
            }
        }
        $root->appendChild($vetaD);
        foreach ($appendix as $sentence => $rows) {
            foreach ($rows as $cRadku => $values) {
                $el = $dom->createElement($sentence);
                $el->setAttribute('c_radku', (string) $cRadku);
                foreach ($values as $attr => $value) {
                    $el->setAttribute($attr, (string) $value);
                }
                $root->appendChild($el);
            }
        }

        return (string) $dom->saveXML();
    }

    /**
     * @param array<string,string> $query
     * @param array<string,string> $args
     * @param array<string,mixed>  $body
     * @param array<string,UploadedFile> $files
     * @return array{status:int, body:array<string,mixed>}
     */
    private function call(string $method, string $httpMethod, string $role, array $query = [], array $args = [], array $body = [], ?int $supplierId = null, array $files = []): array
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest($httpMethod, '/api/accounting/reports/statement-overrides')
            ->withQueryParams($query)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId ?? $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role]);
        if ($body !== []) {
            $req = $req->withParsedBody($body);
        }
        if ($files !== []) {
            $req = $req->withUploadedFiles($files);
        }
        $resp = $args === []
            ? $this->action->{$method}($req, new Psr7Response())
            : $this->action->{$method}($req, new Psr7Response(), $args);
        $resp->getBody()->rewind();
        $decoded = json_decode((string) $resp->getBody(), true);

        return ['status' => $resp->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
