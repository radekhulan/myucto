<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return;

use MyInvoice\Bootstrap;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Migration\Shared\FiledDppoFiling;
use MyInvoice\Service\Migration\Shared\FiledDppoImporter;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Service\Tenant\TenantDomainContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * Podané přiznání patří k roku účetního období se stejnými daty, ne k roku, ve kterém období končí.
 * Porovnání i převzetí jdou přes HTTP, aby test kryl i výběr roku na obrazovce.
 */
#[Group('integration')]
final class FiledDppoPeriodHttpTest extends TestCase
{
    private Connection $db;
    private \Psr\Container\ContainerInterface $container;
    private \Slim\App $app;
    private int $supplierId = 0;
    private int $periodId = 0;
    private int $userId = 0;
    /** 1 = účetnictví se ziskem 700 000 Kč, -1 = se ztrátou 700 000 Kč */
    private int $profit = 1;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $this->container);
        \MyInvoice\Routes::register($this->app);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        $pdo->exec('DELETE FROM tax_constants WHERE year BETWEEN 2023 AND 2027');
        $pdo->exec("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                taxpayer_type, ic, dic, accounting_mode)
            SELECT 'Hospodářský rok s.r.o.', 'Zkušební 1', 'Vzorov', '10000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                'rok-podani@example.com', (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1),
                (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 'po', '12345679', 'CZ12345679', 'double_entry'");
        $this->supplierId = (int) $pdo->lastInsertId();
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /** @return array<string,array{0:int,1:string,2:string}> označení, začátek, konec */
    public static function periods(): array
    {
        return [
            'hospodářský rok' => [2025, '2025-07-01', '2026-06-30'],
            'zkrácené první období hospodářského roku' => [2023, '2024-03-01', '2024-07-31'],
            'kalendářní rok' => [2024, '2024-01-01', '2024-12-31'],
            'zkrácený první rok' => [2024, '2024-03-10', '2024-12-31'],
            'prodloužené první období' => [2024, '2023-11-10', '2024-12-31'],
        ];
    }

    #[DataProvider('periods')]
    public function testOwnReturnIsComparedAndTakenOver(int $year, string $from, string $to): void
    {
        $xml = $this->filedXml($year, $from, $to);

        [$code, $compared] = $this->upload($year, 'reconcile', $xml);
        self::assertSame(200, $code, json_encode($compared, JSON_UNESCAPED_UNICODE));
        self::assertSame(0, $compared['diff']['mismatched']);

        [$code, $preview] = $this->upload($year, 'filed-import/preview', $xml);
        self::assertSame([200, $year], [$code, $preview['year'] ?? null], json_encode($preview, JSON_UNESCAPED_UNICODE));

        [$code, $taken] = $this->upload($year, 'filed-import', $xml);
        self::assertSame([200, $year], [$code, $taken['year'] ?? null], json_encode($taken, JSON_UNESCAPED_UNICODE));
        $stored = $this->container->get(\MyInvoice\Repository\TaxReturnRepository::class)->find($this->supplierId, $year, 'po');
        self::assertSame($to, $stored['inputs']['filed_source']['period_to']);
    }

    /** Přiznání za 7/2024 – 6/2025 patří k roku 2024. Do roku 2025 (7/2025 – 6/2026) nesmí projít, i když v roce 2025 končí. */
    public function testReturnOfThePreviousFiscalYearIsRefusedForTheNextOne(): void
    {
        $xml = $this->filedXml(2024, '2024-07-01', '2025-06-30');
        $this->books(2025, '2025-07-01', '2026-06-30');

        foreach (['reconcile', 'filed-import/preview', 'filed-import'] as $action) {
            [$code, $answer] = $this->upload(2025, $action, $xml);
            self::assertSame([422, 'reconcile_year_mismatch'], [$code, $answer['error']['code'] ?? null], $action);
            self::assertStringContainsString('za rok 2024', $answer['error']['message']);
        }
        self::assertSame(200, $this->upload(2024, 'reconcile', $xml)[0]);
    }

    /** @return array<string,array{0:array{0:int,1:string,2:string},1:array{0:int,1:string,2:string},2:string,3:string}> podání, období firmy, texty rozmezí */
    public static function differentPeriods(): array
    {
        return [
            'podání za hospodářský rok, firma vede kalendářní' => [[2025, '2025-07-01', '2026-06-30'], [2025, '2025-01-01', '2025-12-31'], '1. 7. 2025 – 30. 6. 2026', '1. 1. 2025 – 31. 12. 2025'],
            'prodloužené první období, firma vede kalendářní' => [[2024, '2023-11-10', '2024-12-31'], [2024, '2024-01-01', '2024-12-31'], '10. 11. 2023 – 31. 12. 2024', '1. 1. 2024 – 31. 12. 2024'],
            'stejný začátek, jiný konec' => [[2024, '2024-01-01', '2024-12-31'], [2024, '2024-01-01', '2024-11-30'], '1. 1. 2024 – 31. 12. 2024', '1. 1. 2024 – 30. 11. 2024'],
            'rok má v aplikaci jiné období bez překryvu' => [[2024, '2024-06-01', '2024-12-31'], [2024, '2024-01-01', '2024-05-31'], '1. 6. 2024 – 31. 12. 2024', '1. 1. 2024 – 31. 5. 2024'],
        ];
    }

    #[DataProvider('differentPeriods')]
    public function testDifferentPeriodIsRefusedWithBothRanges(array $filed, array $own, string $filedRange, string $ownRange): void
    {
        $xml = $this->filedXml(...$filed);
        $this->db->pdo()->prepare('UPDATE accounting_periods SET fiscal_year = ?, starts_on = ?, ends_on = ? WHERE id = ?')->execute([...$own, $this->periodId]);

        foreach (['reconcile', 'filed-import/preview', 'filed-import'] as $action) {
            [$code, $answer] = $this->upload($own[0], $action, $xml);
            self::assertSame([422, 'filed_period_differs'], [$code, $answer['error']['code'] ?? null], $action);
            self::assertStringEndsWith($filedRange . ' / ' . $ownRange, $answer['error']['message']);
        }
        $english = ErrorCatalog::lookup($answer['error']['message'], 'en');
        self::assertStringStartsWith('The tax period of the filed return', $english);
        self::assertStringEndsWith($filedRange . ' / ' . $ownRange, $english);
    }

    /** @return array<string,array{0:array{0:int,1:string,2:string},1:string,2:string}> podání, začátek v aplikaci, rozmezí */
    public static function otherStarts(): array
    {
        return [
            'vznik 15. 3., období od 1. 1.' => [[2024, '2024-03-15', '2024-12-31'], '2024-01-01', '15. 3. 2024 – 31. 12. 2024 / 1. 1. 2024 – 31. 12. 2024'],
            'celý rok, období od prvního zápisu deníku' => [[2024, '2024-01-01', '2024-12-31'], '2024-01-05', '1. 1. 2024 – 31. 12. 2024 / 5. 1. 2024 – 31. 12. 2024'],
            'hospodářský rok' => [[2025, '2025-08-20', '2026-06-30'], '2025-07-01', '20. 8. 2025 – 30. 6. 2026 / 1. 7. 2025 – 30. 6. 2026'],
        ];
    }

    #[DataProvider('otherStarts')]
    public function testOtherStartInTheSameYearPassesWithNotice(array $filed, string $ownStart, string $ranges): void
    {
        $xml = $this->filedXml(...$filed);
        $this->db->pdo()->prepare('UPDATE accounting_periods SET starts_on = ? WHERE id = ?')->execute([$ownStart, $this->periodId]);

        foreach (['reconcile' => 'warnings', 'filed-import/preview' => 'notices', 'filed-import' => 'notices'] as $action => $key) {
            [$code, $answer] = $this->upload($filed[0], $action, $xml);
            self::assertSame(200, $code, $action . ' ' . json_encode($answer, JSON_UNESCAPED_UNICODE));
            self::assertCount(1, array_filter($answer[$key], static fn (string $n): bool => str_ends_with($n, 'účetní období: ' . $ranges)), $action);
        }
    }

    /** Převzatou ztrátu hospodářského roku i její uplatnění v dalším roce jde finalizovat: evidence ztrát zná označení období. */
    public function testTakenOverLossOfFiscalYearCanBeFinalizedAndApplied(): void
    {
        $returns = $this->container->get(TaxReturnService::class);
        $finalize = function (int $year) use ($returns): string {
            $draft = $returns->getReturn($this->supplierId, $year, 'po', $this->userId);

            return (string) $returns->finalize($this->supplierId, $year, 'po', (int) $draft['return']['row_version'], $this->userId)['return']['status'];
        };
        $this->profit = -1;
        $loss = $this->filedXml(2025, '2025-07-01', '2026-06-30');
        [$code, $taken] = $this->upload(2025, 'filed-import', $loss);
        self::assertSame(200, $code, json_encode($taken, JSON_UNESCAPED_UNICODE));
        self::assertEqualsWithDelta(700000.0, $taken['losses']['year_loss'], 0.01);
        self::assertSame('final', $finalize(2025));

        $this->profit = 1;
        $this->books(2026, '2026-07-01', '2027-06-30');
        $draft = $returns->getReturn($this->supplierId, 2026, 'po', $this->userId);
        $returns->saveInputs($this->supplierId, 2026, 'po', ['loss_carryforward' => 200000], (int) ($draft['return']['row_version'] ?? 0), $this->userId);
        $applied = $returns->buildXml($this->supplierId, 2026, 'po')['xml'];
        $this->db->pdo()->exec("DELETE FROM income_tax_returns WHERE supplier_id = {$this->supplierId} AND year = 2026");
        [$code, $taken] = $this->upload(2026, 'filed-import', $applied);
        self::assertSame(200, $code, json_encode($taken, JSON_UNESCAPED_UNICODE));
        self::assertEqualsWithDelta(200000.0, $taken['losses']['applied'], 0.01);
        // Opakované převzetí s přepsáním konceptu doplní uplatnění, které v evidenci chybí.
        $this->db->pdo()->exec("DELETE FROM tax_loss_applications WHERE supplier_id = {$this->supplierId}");
        self::assertSame('replaced', $this->container->get(FiledDppoImporter::class)->apply($this->supplierId, $applied, $this->userId, 2026, replaceDraft: true)['status']);
        self::assertSame('final', $finalize(2026));
        self::assertSame('200000.00', $this->db->pdo()->query("SELECT SUM(amount) FROM tax_loss_applications WHERE supplier_id = {$this->supplierId}")->fetchColumn());
    }

    /** Dřívější převzetí zapsalo hospodářský rok pod rok konce: nové převzetí na dvojí ztrátu upozorní. */
    public function testSamePeriodTakenOverIntoAnotherYearIsReported(): void
    {
        $xml = $this->filedXml(2025, '2025-07-01', '2026-06-30');
        $this->container->get(\MyInvoice\Repository\TaxReturnRepository::class)->create($this->supplierId, 2026, 'po',
            ['filed_source' => ['forma' => 'B', 'period_to' => '2026-06-30', 'file_sha1' => str_repeat('a', 40)]], $this->userId);
        foreach (['filed-import/preview', 'filed-import'] as $action) {
            self::assertContains(FiledDppoImporter::ALREADY_TAKEN . '2026', $this->upload(2025, $action, $xml)[1]['notices'], $action);
        }
    }

    public function testNoticeFollowsTheUserLanguage(): void
    {
        $xml = $this->filedXml(2024, '2024-03-15', '2024-12-31');
        $this->db->pdo()->exec("UPDATE accounting_periods SET starts_on = '2024-01-01' WHERE id = {$this->periodId}");
        $locale = Locale::current();
        Locale::set('en');
        try {
            foreach (['reconcile' => 'warnings', 'filed-import/preview' => 'notices'] as $action => $key) {
                self::assertStringContainsString('The filed return starts on a different day', implode(' ', $this->upload(2024, $action, $xml)[1][$key]), $action);
            }
        } finally {
            Locale::set($locale);
        }
    }

    /** Úvodní nula IČO z podání jiné firmy nedělá: rozhoduje období. */
    public function testLeadingZeroOfCompanyIdIsNotAnotherCompany(): void
    {
        $xml = str_replace('"12345679"', '"1234567"', $this->filedXml(2024, '2024-01-01', '2024-12-31'));
        $this->db->pdo()->exec("UPDATE supplier SET ic = '01234567' WHERE id = {$this->supplierId}");
        $this->db->pdo()->exec("UPDATE accounting_periods SET ends_on = '2024-11-30' WHERE id = {$this->periodId}");
        foreach (['reconcile', 'filed-import/preview', 'filed-import'] as $action) {
            self::assertSame('filed_period_differs', $this->upload(2024, $action, $xml)[1]['error']['code'] ?? null, $action);
        }
    }

    /** Odmítnuté opravné přiznání: starší řádné už neplatí, proto se místo něj nepřevezme. Podání za jiné období se nezamlčí. */
    public function testOlderFilingIsNotTakenOverInsteadOfRefusedNewerOne(): void
    {
        $regular = $this->filedXml(2024, '2024-01-01', '2024-12-31');
        $corrected = str_replace(['dapdpp_forma="B"', '01.01.2024'], ['dapdpp_forma="O"', '10.11.2023'], $regular);
        // Dodatečné bez obou dat rok neurčuje: vypíše se a ostatní roky nezastaví.
        $undated = str_replace(['dapdpp_forma="B"', '01.01.2024', '31.12.2024'], ['dapdpp_forma="D"', '', ''], $regular);
        $overlapping = str_replace(['01.01.2024', '31.12.2024'], ['01.07.2024', '30.06.2025'], $regular);
        $entry = static fn (string $xml, string $file): array => ['filing' => FiledDppoFiling::parse($xml), 'xml' => $xml, 'file' => $file];
        $names = static fn (array $failed): array => array_map(static fn (array $f): string => $f['entry']['file'], $failed);
        $importer = $this->container->get(FiledDppoImporter::class);

        [$byYear, $failed] = $importer->latestPerYear($this->supplierId, [$entry($regular, 'radne.xml'), $entry($corrected, 'opravne.xml')], '12345679');
        self::assertSame([], $byYear);
        self::assertSame(['opravne.xml', 'radne.xml'], $names($failed));
        self::assertStringContainsString('Pozdější přiložené podání', $failed[1]['reason']);

        // Rozhoduje nejnovější podání období, ať jsou soubory v jakémkoli pořadí; při shodě formy jméno souboru.
        $amended = static fn (string $from, string $found): string => str_replace(['dapdpp_forma="B"', 'zdobd_od="01.01.2024"'],
            ['dapdpp_forma="D" d_zjist="' . $found . '"', 'zdobd_od="' . $from . '"'], $regular);
        $all = [$entry($regular, 'r.xml'), $entry($corrected, 'o.xml'), $entry($amended('01.01.2024', '01.03.2026'), 'd1.xml'), $entry($amended('10.11.2023', '01.06.2026'), 'd2.xml')];
        foreach ([$all, array_reverse($all), [$all[2], $all[0], $all[3], $all[1]]] as $order) {
            [$byYear, $failed] = $importer->latestPerYear($this->supplierId, $order, '12345679');
            self::assertSame([], $byYear);
            self::assertSame(['d2.xml', 'o.xml', 'd1.xml'], $names($failed));
        }
        // Opravné 1. 1. 2024 – 31. 12. 2025 mohlo patřit k oběma rokům: dodatečné 2025 je novější a platí, řádné 2024 ne.
        $of2025 = str_replace(['01.01.2024', '31.12.2024'], ['01.01.2025', '31.12.2025'], $regular);
        $mistyped = str_replace(['dapdpp_forma="B"', '31.12.2024'], ['dapdpp_forma="O"', '31.12.2025'], $regular);
        $all = [$entry(str_replace('dapdpp_forma="B"', 'dapdpp_forma="D" d_zjist="01.06.2026"', $of2025), 'd25.xml'), $entry($mistyped, 'o25.xml'), $entry($of2025, 'r25.xml'), $entry($regular, 'r24.xml')];
        foreach ([$all, array_reverse($all)] as $order) {
            [$byYear, $failed] = $importer->latestPerYear($this->supplierId, $order, '12345679');
            self::assertSame([2025 => 'd25.xml'], array_map(static fn (array $e): string => $e['file'], $byYear));
            self::assertSame(['o25.xml', 'r24.xml'], $names($failed));
        }
        // A naopak: platí dodatečné 2024, řádné 2025 ne.
        $all[0] = $entry(str_replace('dapdpp_forma="B"', 'dapdpp_forma="D" d_zjist="01.06.2026"', $regular), 'd24.xml');
        foreach ([$all, array_reverse($all)] as $order) {
            [$byYear, $failed] = $importer->latestPerYear($this->supplierId, $order, '12345679');
            self::assertSame([2024 => 'd24.xml'], array_map(static fn (array $e): string => $e['file'], $byYear));
            self::assertSame(['o25.xml', 'r25.xml'], $names($failed));
        }
        [$byYear, $failed] = $importer->latestPerYear($this->supplierId, [$entry($regular, 'radne.xml'), $entry($undated, 'bez-dat.xml')], '12345679');
        self::assertSame([[2024], ['bez-dat.xml']], [array_keys($byYear), $names($failed)]);
        $valid = str_replace('dapdpp_forma="B"', 'dapdpp_forma="O"', $regular);
        $byName = static fn (array $e): string => $e['file'];
        self::assertSame([], $importer->latestPerYear($this->supplierId, [$entry($valid, 'opravne-1.xml'), $entry($corrected, 'opravne-2.xml')], '12345679', $byName)[0]);
        self::assertSame([2024], array_keys($importer->latestPerYear($this->supplierId, [$entry($valid, 'opravne-2.xml'), $entry($corrected, 'opravne-1.xml')], '12345679', $byName)[0]));

        [$byYear, $failed] = $importer->latestPerYear($this->supplierId, [$entry($valid, 'platne.xml'), $entry($overlapping, 'jine-obdobi.xml')], '12345679');
        self::assertSame([2024], array_keys($byYear));
        self::assertSame(['jine-obdobi.xml'], $names($failed));
    }

    /** Podání zasahuje do dvou období: rok není jednoznačný, ani když jedno z nich končí stejným dnem. */
    public function testReturnAcrossTwoPeriodsIsRefusedWithAllRanges(): void
    {
        $xml = str_replace(['01.07.2024', '30.06.2025'], ['01.01.2025', '31.12.2025'], $this->filedXml(2024, '2024-07-01', '2025-06-30'));
        $this->books(2025, '2025-07-01', '2025-12-31');

        foreach (['reconcile', 'filed-import/preview', 'filed-import'] as $action) {
            [$code, $answer] = $this->upload(2025, $action, $xml);
            self::assertSame([422, 'filed_period_differs'], [$code, $answer['error']['code'] ?? null], $action);
            self::assertStringEndsWith(': 1. 1. 2025 – 31. 12. 2025 / 1. 7. 2024 – 30. 6. 2025, 1. 7. 2025 – 31. 12. 2025', $answer['error']['message']);
        }
    }

    /** @return array<string,array{0:int,1:string,2:string,3:?string}> označení, začátek, konec, chybové rozmezí */
    public static function withoutPeriod(): array
    {
        return [
            'kalendářní rok' => [2024, '2024-01-01', '2024-12-31', null],
            'zkrácený první rok' => [2024, '2024-03-10', '2024-12-31', null],
            'hospodářský rok' => [2025, '2025-07-01', '2026-06-30', '1. 7. 2025 – 30. 6. 2026'],
            'prodloužené první období' => [2024, '2023-11-10', '2024-12-31', '10. 11. 2023 – 31. 12. 2024'],
            'zkrácené období končící v červenci' => [2024, '2024-03-01', '2024-07-31', '1. 3. 2024 – 31. 7. 2024'],
        ];
    }

    /** Bez účetního období počítá aplikace kalendářní rok, jiné podání by proto dostalo cizí období i sazbu. */
    #[DataProvider('withoutPeriod')]
    public function testWithoutAccountingPeriodOnlyCalendarYearIsAccepted(int $year, string $from, string $to, ?string $refused): void
    {
        $xml = $this->filedXml($year, $from, $to);
        foreach (['journal_entry_lines', 'journal_entries', 'income_tax_returns', 'accounting_periods'] as $table) {
            $this->db->pdo()->exec("DELETE FROM {$table} WHERE supplier_id = {$this->supplierId}");
        }

        foreach (['reconcile', 'filed-import/preview', 'filed-import'] as $action) {
            [$code, $answer] = $this->upload((int) substr($to, 0, 4), $action, $xml);
            if ($refused === null) {
                self::assertSame(200, $code, $action . ' ' . json_encode($answer, JSON_UNESCAPED_UNICODE));
                continue;
            }
            self::assertSame([422, 'filed_period_unknown'], [$code, $answer['error']['code'] ?? null], $action);
            self::assertStringEndsWith('Nejdřív založte účetní období s těmito daty: ' . $refused, $answer['error']['message']);
        }
    }

    /** @return array<string,array{0:string,1:string}> hledaný a nahrazený údaj XML */
    public static function badDates(): array
    {
        return [
            'chybí začátek' => ['zdobd_od="01.01.2024"', ''],
            'chybí konec' => ['zdobd_do="31.12.2024"', ''],
            'neexistující datum' => ['zdobd_od="01.01.2024"', 'zdobd_od="31.02.2024"'],
            'konec před začátkem' => ['zdobd_do="31.12.2024"', 'zdobd_do="31.12.2023"'],
        ];
    }

    #[DataProvider('badDates')]
    public function testMissingOrInvalidDateIsAnErrorNotAGuess(string $search, string $replace): void
    {
        $xml = $this->filedXml(2024, '2024-01-01', '2024-12-31');
        self::assertStringContainsString($search, $xml);
        $xml = str_replace($search, $replace, $xml);

        foreach (['reconcile', 'filed-import/preview', 'filed-import'] as $action) {
            [$code, $answer] = $this->upload(2024, $action, $xml);
            self::assertSame([422, 'filed_period_missing'], [$code, $answer['error']['code'] ?? null], $action);
        }
    }

    /** U podání jiné firmy je rozhodující firma, ne rada založit období. */
    public function testReturnOfAnotherCompanyIsRefusedBeforeItsPeriod(): void
    {
        $xml = $this->filedXml(2025, '2025-07-01', '2026-06-30');
        $this->db->pdo()->exec("UPDATE accounting_periods SET starts_on = '2025-01-01', ends_on = '2025-12-31' WHERE id = {$this->periodId}");
        $this->db->pdo()->exec("UPDATE supplier SET ic = '87654321' WHERE id = {$this->supplierId}");

        foreach (['reconcile', 'filed-import/preview', 'filed-import'] as $action) {
            [$code, $answer] = $this->upload(2025, $action, $xml);
            self::assertSame([422, 'filed_other_company'], [$code, $answer['error']['code'] ?? null], $action);
        }
        $this->db->pdo()->exec("UPDATE accounting_periods SET starts_on = '2025-07-01', ends_on = '2026-06-30' WHERE id = {$this->periodId}");
        [$code, $answer] = $this->upload(2025, 'reconcile', $xml);
        self::assertSame(200, $code, 'Porovnat cizí podání se stejným obdobím jde dál, s upozorněním.');
        self::assertStringContainsString('IČO aktuální firmy: 12345679 ', implode(' ', $answer['warnings']));
    }

    /** Přechod na kalendářní rok: dvě období končí v roce 2025, hromadné převzetí nesmí žádné vynechat. */
    public function testBulkTakeoverKeepsBothPeriodsEndingInOneYear(): void
    {
        $fiscal = $this->filedXml(2024, '2024-07-01', '2025-06-30');
        $short = $this->filedXml(2025, '2025-07-01', '2025-12-31');
        $entry = static fn (string $xml, string $file): array => ['filing' => FiledDppoFiling::parse($xml), 'xml' => $xml, 'file' => $file];
        $prolonged = str_replace(['01.07.2025', '31.12.2025'], ['01.02.2020', '30.06.2021'], $short);
        $foreign = str_replace('12345679', '87654321', $short);

        // Podání s chybným obdobím se vypíše, i když ho nahradilo opravné.
        $replaced = str_replace('31.12.2025', '30.11.2025', $short);
        $corrected = preg_replace('/dapdpp_forma="B"/', 'dapdpp_forma="O"', $short, -1, $changed);
        self::assertSame(1, $changed);

        [$byYear, $failed, $notices] = $this->container->get(FiledDppoImporter::class)->latestPerYear($this->supplierId,
            [$entry($short, 'b.xml'), $entry($fiscal, 'a.xml'), $entry($prolonged, 'c.xml'), $entry($foreign, 'd.xml'), $entry($replaced, 'e.xml'), $entry($corrected, 'f.xml')], '12345679');

        self::assertSame([2024 => 'a.xml', 2025 => 'f.xml'], array_map(static fn (array $e): string => $e['file'], $byYear));
        self::assertSame(['c.xml', 'e.xml'], array_map(static fn (array $f): string => $f['entry']['file'], $failed));
        self::assertStringEndsWith('1. 2. 2020 – 30. 6. 2021', $failed[0]['reason']);
        self::assertSame([], $notices);
    }

    public function testCorrectedAmendmentWinsOnSameDiscoveryDateRegardlessOfFilename(): void
    {
        $xml = $this->filedXml(2025, '2025-07-01', '2026-06-30');
        $entry = static function (string $form, string $date, string $name) use ($xml): array {
            $data = str_replace('dapdpp_forma="B"', 'dapdpp_forma="' . $form . '" d_zjist="' . $date . '"', $xml);
            return ['filing' => FiledDppoFiling::parse($data), 'file' => $name];
        };
        $entries = [$entry('D', '05.10.2026', 'z.xml'), $entry('E', '05.10.2026', 'a.xml')];
        $pick = fn (array $files) => $this->container->get(FiledDppoImporter::class)->latestPerYear(
            $this->supplierId, $files, '12345679', static fn (array $row): string => $row['file']
        )[0][2025]['file'];
        self::assertSame('a.xml', $pick($entries));
        self::assertSame('a.xml', $pick(array_reverse($entries)));
        $entries[] = $entry('D', '06.10.2026', 'b.xml');
        self::assertSame('b.xml', $pick($entries));
    }

    public function testImportDoesNotOverwriteDraftChangedAfterPreview(): void
    {
        $xml = $this->filedXml(2025, '2025-07-01', '2026-06-30');
        [$code, $preview] = $this->upload(2025, 'filed-import/preview', $xml);
        self::assertSame(200, $code);
        $old = $preview['current']['row_version'];
        $saved = $this->container->get(TaxReturnService::class)->saveInputs($this->supplierId, 2025, 'po',
            ['manual_increase_items' => [['text' => 'Nový náklad', 'amount' => 100]]], $old, $this->userId);
        [$code, $error] = $this->upload(2025, 'filed-import', $xml, ['row_version' => (string) $old]);
        self::assertSame([409, 'version_conflict'], [$code, $error['error']['code'] ?? null]);
        $stored = $this->container->get(\MyInvoice\Repository\TaxReturnRepository::class)->find($this->supplierId, 2025, 'po');
        self::assertSame('Nový náklad', $stored['inputs']['manual_increase_items'][0]['text']);
        self::assertSame(400, $this->upload(2025, 'filed-import', $xml, ['row_version' => 'abc'])[0]);
        self::assertSame(200, $this->upload(2025, 'filed-import', $xml, ['row_version' => (string) $saved['return']['row_version']])[0]);
    }

    public static function legacyOwners(): array
    {
        return [['radne', true], ['opravne', false]];
    }

    #[DataProvider('legacyOwners')]
    public function testLossAlreadyRegisteredForSamePeriodCannotBeCreatedTwice(string $variant, bool $linked): void
    {
        $this->profit = -1;
        $xml = $this->filedXml(2025, '2025-07-01', '2026-06-30');
        $legacy = $this->container->get(\MyInvoice\Repository\TaxReturnRepository::class)->create($this->supplierId, 2026, 'po',
            ['filed_source' => ['forma' => 'B', 'period_to' => '2026-06-30', 'file_sha1' => sha1($xml)]], $this->userId, $variant);
        $this->container->get(\MyInvoice\Service\Tax\Return\TaxLossService::class)
            ->reconcileFinalize($this->supplierId, 'po', 2026, 700000, 0, $linked ? (int) $legacy['id'] : null);
        [$code, $error] = $this->upload(2025, 'filed-import', $xml);
        self::assertSame('700000.00', $this->db->pdo()->query("SELECT SUM(amount) FROM tax_losses WHERE supplier_id = {$this->supplierId}")->fetchColumn());
        self::assertSame([409, 'filed_loss_duplicate'], [$code, $error['error']['code'] ?? null]);
        $preview = $this->upload(2025, 'filed-import/preview', $xml)[1];
        self::assertStringContainsString('2026', $preview['blocked']);
        self::assertSame([['year' => 2026, 'variant' => $variant, 'variant_seq' => 1, 'status' => 'draft', 'row_version' => 1, 'filed' => true]], $preview['conflicts']);

        self::assertSame([409, 'version_conflict'], $this->cancel($preview['conflicts'][0], 7));
        self::assertSame([200, null], $this->cancel($preview['conflicts'][0]));
        self::assertSame([409, 'filed_import_missing'], $this->cancel($preview['conflicts'][0], 2));
        [$code, $taken] = $this->upload(2025, 'filed-import', $xml);
        self::assertSame([200, [], null], [$code, $taken['conflicts'] ?? null, $taken['blocked']], json_encode($taken, JSON_UNESCAPED_UNICODE));
        self::assertSame([['origin_year' => 2025, 'amount' => '700000.00']], $this->db->pdo()->query("SELECT origin_year, amount FROM tax_losses WHERE supplier_id = {$this->supplierId}")->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** Zrušení odebere jen to, co patří převzetí: poznámky, zálohy z banky a ručně zapsaná ztráta zůstanou. */
    public function testCancelKeepsWhatTheTakeoverDoesNotOwn(): void
    {
        $returns = $this->container->get(\MyInvoice\Repository\TaxReturnRepository::class);
        $source = ['forma' => 'B', 'period_to' => '2025-12-31', 'file_sha1' => str_repeat('a', 40), 'year' => 2025];
        $returns->create($this->supplierId, 2025, 'po', ['notes' => 'Poznámka', 'tax_paid_advances' => 5000, 'tax_paid_advances_auto' => 5000,
            'loss_carryforward' => 100, 'donation_items' => [['text' => 'Dar', 'amount' => 3000]], 'filed_source' => $source], $this->userId);
        $this->db->pdo()->exec("INSERT INTO tax_losses (supplier_id, taxpayer_type, origin_year, origin_starts_on, origin_ends_on, period_proof_kind, amount)
            VALUES ({$this->supplierId}, 'po', 2025, '2025-01-01', '2025-12-31', 'opening_declared', 900)");
        self::assertSame([200, null], $this->cancel(['year' => 2025, 'variant' => 'radne', 'variant_seq' => 1, 'row_version' => 1]));
        $inputs = $returns->find($this->supplierId, 2025, 'po')['inputs'];
        ksort($inputs);
        self::assertEquals(['notes' => 'Poznámka', 'tax_paid_advances' => 5000, 'tax_paid_advances_auto' => 5000], $inputs);
        self::assertSame('900.00', $this->db->pdo()->query("SELECT amount FROM tax_losses WHERE supplier_id = {$this->supplierId}")->fetchColumn());
    }

    public function testFinalReturnMustBeReopenedBeforeCancelling(): void
    {
        $this->profit = -1;
        self::assertSame(200, $this->upload(2025, 'filed-import', $this->filedXml(2025, '2025-07-01', '2026-06-30'))[0]);
        $service = $this->container->get(TaxReturnService::class);
        $at = static fn (array $state): array => ['year' => 2025, 'variant' => 'radne', 'variant_seq' => 1, 'row_version' => (int) $state['return']['row_version']];
        $final = $at($service->finalize($this->supplierId, 2025, 'po', $service->getReturn($this->supplierId, 2025, 'po', $this->userId)['return']['row_version'], $this->userId));
        self::assertSame([409, 'return_finalized'], $this->cancel($final));
        self::assertSame([200, null], $this->cancel($at($service->reopen($this->supplierId, 2025, 'po', $final['row_version'], $this->userId))));
        self::assertSame(0, (int) $this->db->pdo()->query("SELECT COUNT(*) FROM tax_losses WHERE supplier_id = {$this->supplierId}")->fetchColumn());
    }

    public function testLossApplicationInLegacyPeriodCannotBeRepeated(): void
    {
        $returns = $this->container->get(TaxReturnService::class);
        $losses = $this->container->get(\MyInvoice\Service\Tax\Return\TaxLossService::class);
        $this->profit = -1;
        $loss = $this->filedXml(2024, '2024-07-01', '2025-06-30');
        self::assertSame(200, $this->upload(2024, 'filed-import', $loss)[0]);
        $this->profit = 1;
        $this->books(2025, '2025-07-01', '2026-06-30');
        $draft = $returns->getReturn($this->supplierId, 2025, 'po', $this->userId);
        $returns->saveInputs($this->supplierId, 2025, 'po', ['loss_carryforward' => 200000], (int) $draft['return']['row_version'], $this->userId);
        $xml = $returns->buildXml($this->supplierId, 2025, 'po')['xml'];
        $legacy = $this->container->get(\MyInvoice\Repository\TaxReturnRepository::class)->create($this->supplierId, 2026, 'po',
            ['filed_source' => ['forma' => 'B', 'period_to' => '2026-06-30', 'file_sha1' => sha1($xml)]], $this->userId);
        $losses->reconcileFinalize($this->supplierId, 'po', 2026, 0, 200000, (int) $legacy['id']);
        [$code, $error] = $this->upload(2025, 'filed-import', $xml);
        self::assertSame([409, 'filed_loss_duplicate'], [$code, $error['error']['code'] ?? null]);
        self::assertSame('200000.00', $this->db->pdo()->query("SELECT SUM(amount) FROM tax_loss_applications WHERE supplier_id = {$this->supplierId}")->fetchColumn());

        $origin = $this->container->get(\MyInvoice\Repository\TaxReturnRepository::class)->find($this->supplierId, 2024, 'po');
        self::assertSame([409, 'loss_already_applied'], $this->cancel($origin));
        self::assertSame('700000.00', $this->db->pdo()->query("SELECT SUM(amount) FROM tax_losses WHERE supplier_id = {$this->supplierId}")->fetchColumn());

        $conflicts = $this->upload(2025, 'filed-import/preview', $xml)[1]['conflicts'];
        self::assertSame([2026], array_column($conflicts, 'year'));
        self::assertSame([200, null], $this->cancel($conflicts[0]));
        self::assertSame(200, $this->upload(2025, 'filed-import', $xml)[0]);
        self::assertSame([['applied_year' => 2025, 'amount' => '200000.00']], $this->db->pdo()->query("SELECT applied_year, amount FROM tax_loss_applications WHERE supplier_id = {$this->supplierId}")->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** Ztráta převzatá pod rok konce a z něj už uplatněná: náhled nabídne obě přiznání, uplatnění první. */
    public function testChainOfLegacyTakeoversCanBeCancelledFromTheNewest(): void
    {
        $returns = $this->container->get(\MyInvoice\Repository\TaxReturnRepository::class);
        $losses = $this->container->get(\MyInvoice\Service\Tax\Return\TaxLossService::class);
        $this->profit = -1;
        $xml = $this->filedXml(2024, '2024-07-01', '2025-06-30');
        foreach ([[2025, 700000, 0], [2026, 0, 200000]] as [$year, $loss, $applied]) {
            $legacy = $returns->create($this->supplierId, $year, 'po', ['filed_source' => ['forma' => 'B', 'period_to' => $year . '-06-30', 'file_sha1' => sha1((string) $year)]], $this->userId);
            $losses->reconcileFinalize($this->supplierId, 'po', $year, $loss, $applied, (int) $legacy['id']);
        }
        $conflicts = $this->upload(2024, 'filed-import/preview', $xml)[1]['conflicts'];
        self::assertSame([2026, 2025], array_column($conflicts, 'year'));
        self::assertSame([409, 'loss_already_applied'], $this->cancel($conflicts[1]));
        self::assertSame([200, null], $this->cancel($conflicts[0]));
        self::assertSame([200, null], $this->cancel($conflicts[1]));
        self::assertSame(200, $this->upload(2024, 'filed-import', $xml)[0]);
    }

    public static function importedVariants(): array
    {
        return [['O', 'opravne', 1], ['D', 'dodatecne', 1], ['E', 'dodatecne', 2]];
    }

    #[DataProvider('importedVariants')]
    public function testImportedLossUsesSelectedVariantAsOwner(string $form, string $variant, int $seq): void
    {
        $this->profit = -1;
        $xml = str_replace('dapdpp_forma="B"', 'dapdpp_forma="' . $form . '"', $this->filedXml(2025, '2025-07-01', '2026-06-30'));
        if ($seq === 2) {
            $this->container->get(TaxReturnService::class)->getReturn($this->supplierId, 2025, 'po', $this->userId, $variant, 1);
        }
        $this->container->get(FiledDppoImporter::class)->apply($this->supplierId, $xml, $this->userId, 2025, $variant, $seq);
        $owner = $this->container->get(\MyInvoice\Repository\TaxReturnRepository::class)->find($this->supplierId, 2025, 'po', $variant, $seq);
        self::assertNotNull($owner);
        self::assertSame((int) $owner['id'], (int) $this->db->pdo()->query("SELECT source_return_id FROM tax_losses WHERE supplier_id = {$this->supplierId}")->fetchColumn());
    }

    public function testDraftEditPreservesImportedLossSourceUntilFinalization(): void
    {
        $this->profit = -1;
        $xml = $this->filedXml(2025, '2025-07-01', '2026-06-30');
        self::assertSame(200, $this->upload(2025, 'filed-import', $xml)[0]);
        $service = $this->container->get(TaxReturnService::class);
        $draft = $service->getReturn($this->supplierId, 2025, 'po', $this->userId)['return'];
        $saved = $service->saveInputs($this->supplierId, 2025, 'po', ['notes' => 'Kontrola', 'filed_source' => ['year' => 2026]],
            $draft['row_version'], $this->userId, partial: true)['return'];
        self::assertSame($draft['inputs']['filed_source'], $saved['inputs']['filed_source'] ?? null);
        self::assertSame('final', $service->finalize($this->supplierId, 2025, 'po', $saved['row_version'], $this->userId)['return']['status']);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function upload(int $year, string $action, string $xml, array $body = []): array
    {
        $file = new UploadedFile((new StreamFactory())->createStream($xml), 'podani.xml', 'text/xml', strlen($xml), UPLOAD_ERR_OK);

        return $this->post("{$year}/{$action}", $body, ['file' => $file]);
    }

    /** @return array{0:int,1:?string} stav odpovědi a kód chyby */
    private function cancel(array $return, ?int $version = null): array
    {
        [$code, $answer] = $this->post("{$return['year']}/filed-import/cancel?variant={$return['variant']}&seq={$return['variant_seq']}",
            ['row_version' => $version ?? (int) $return['row_version']]);

        return [$code, $answer['error']['code'] ?? null];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function post(string $path, array $body, array $files = []): array
    {
        $response = $this->app->handle((new ServerRequestFactory())->createServerRequest('POST', "/api/tax-return/po/{$path}")
            ->withUploadedFiles($files)
            ->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new EffectiveRole(124, 'Synthetic DPPO', 'staff', true, ['accounting' => 2, 'reports' => 2], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test')));

        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }

    /** XML přiznání, jak ho aplikace sama sestaví pro účetní období s těmito daty. */
    private function filedXml(int $year, string $from, string $to): string
    {
        $this->books($year, $from, $to);
        $returns = $this->container->get(TaxReturnService::class);
        $returns->getReturn($this->supplierId, $year, 'po', $this->userId);

        return $returns->buildXml($this->supplierId, $year, 'po')['xml'];
    }

    private function books(int $year, string $from, string $to): void
    {
        $this->periodId = (new AccountingPeriodRepository($this->db))->create($this->supplierId, $year, $from, $to);
        foreach ([['311', '602', $this->profit > 0 ? 1000000 : 300000], ['518', '321', $this->profit > 0 ? 300000 : 1000000]] as [$debit, $credit, $amount]) {
            $pdo = $this->db->pdo();
            $pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, posted_at, source_type) VALUES (?, ?, ?, NOW(), 'manual')")
                ->execute([$this->supplierId, $this->periodId, $to]);
            $entry = (int) $pdo->lastInsertId();
            $insert = $pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount)
                SELECT ?, supplier_id, id, ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
            $insert->execute([$entry, 'debit', $amount, $this->supplierId, $debit]);
            $insert->execute([$entry, 'credit', $amount, $this->supplierId, $credit]);
        }
    }
}
