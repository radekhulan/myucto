<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return;

use MyInvoice\Bootstrap;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Tenant\TenantDomainContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/** Typ přiznání (položka 04) a účetní vyhláška závěrky přes HTTP: koncept, finalizace, stažené XML, převzetí podání. */
#[Group('integration')]
final class DppoReturnTypeHttpTest extends TestCase
{
    private const IC = '12345679';

    private Connection $db;
    private \Slim\App $app;
    private int $supplierId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $container);
        \MyInvoice\Routes::register($this->app);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        $pdo->exec('DELETE FROM tax_constants WHERE year BETWEEN 2023 AND 2027');
        $pdo->prepare('DELETE FROM ares_cache WHERE ic = ?')->execute([self::IC]);
        $pdo->exec("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                taxpayer_type, ic, dic, accounting_mode)
            SELECT 'Nová firma s.r.o.', 'Zkušební 1', 'Vzorov', '10000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                'typ-priznani@example.com', (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1),
                (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 'po', '" . self::IC . "', 'CZ" . self::IC . "', 'double_entry'");
        $this->supplierId = (int) $pdo->lastInsertId();
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /** @return array<string,array{0:int,1:string,2:string,3:string,4:string}> označení, začátek, konec, typ_zo, struktura */
    public static function foundedPeriods(): array
    {
        return [
            'zkrácený první rok' => [2025, '2025-03-10', '2025-12-31', 'A', 'DPPDP9'],
            'celý kalendářní rok' => [2025, '2025-01-01', '2025-12-31', 'A', 'DPPDP9'],
            'zkrácené období hospodářského roku' => [2024, '2025-02-01', '2025-06-30', 'B', 'DPPDP9'],
            'prodloužené první období' => [2025, '2024-11-10', '2025-12-31', 'D', 'DPPDP9'],
            'o pár dní delší než rok' => [2025, '2024-12-20', '2025-12-31', 'D', 'DPPDP9'],
            'vznik 31. 12. 2025' => [2026, '2025-12-31', '2026-12-31', 'D', 'DPPDP9'],
            'rok 2026' => [2026, '2026-04-01', '2026-12-31', 'A', 'DPPD10'],
        ];
    }

    #[DataProvider('foundedPeriods')]
    public function testFirstPeriodFromFoundationHasTypeM(int $year, string $from, string $to, string $typZo, string $form): void
    {
        $this->founded($from);
        $this->period($year, $from, $to);

        $draft = $this->request('GET', (string) $year)[1];
        self::assertSame(['M', 'founded'], [$draft['podklady']['return_type']['code'], $draft['podklady']['return_type']['source']]);
        self::assertNotContains('unsupported_return_type_undecided', array_column($draft['prefinalize_check']['checks'], 'key'));

        self::assertHeader($this->download("{$year}/xml/preview"), $form, 'M', $typZo);
        [$code, $final] = $this->request('POST', "{$year}/finalize", ['row_version' => $draft['return']['row_version']]);
        self::assertSame([200, 'final'], [$code, $final['return']['status'] ?? null], json_encode($final, JSON_UNESCAPED_UNICODE));
        self::assertHeader($this->download("{$year}/xml"), $form, 'M', $typZo);
    }

    public function testUnknownFoundationAsksAndTheChoiceWins(): void
    {
        $this->period(2025, '2025-03-10', '2025-12-31');

        $draft = $this->request('GET', '2025')[1];
        self::assertSame(['A', true], [$draft['podklady']['return_type']['code'], $draft['podklady']['return_type']['needs_choice']]);
        $finding = array_column($draft['prefinalize_check']['checks'], null, 'key')['unsupported_return_type_undecided'];
        self::assertStringContainsString('Typ přiznání', $finding['value']['action']);

        [$code, $error] = $this->request('PUT', '2025/inputs', ['row_version' => $draft['return']['row_version'], 'inputs' => ['return_type' => 'X']]);
        self::assertSame([422, 'validation_failed'], [$code, $error['error']['code'] ?? null]);
        self::assertNotSame($error['error']['message'], ErrorCatalog::lookup($error['error']['message'], 'en'));

        foreach (['M', 'L', 'B', 'C', 'A'] as $type) {
            [$code, $draft] = $this->request('PUT', '2025/inputs', ['row_version' => $draft['return']['row_version'], 'inputs' => ['return_type' => $type]]);
            self::assertSame(200, $code, json_encode($draft, JSON_UNESCAPED_UNICODE));
            $keys = array_column($draft['prefinalize_check']['checks'], 'key');
            self::assertNotContains('unsupported_return_type_undecided', $keys);
            self::assertNotContains('unsupported_tax_period_short_calendar', $keys);
            self::assertHeader($this->download('2025/xml/preview'), 'DPPDP9', $type, $type === 'L' ? 'B' : 'A');
        }

        // Volba má přednost i před dnem vzniku; prázdná hodnota ji zruší.
        $this->founded('2025-03-10');
        self::assertSame('A', $this->request('GET', '2025')[1]['podklady']['return_type']['code']);
        [, $draft] = $this->request('PUT', '2025/inputs', ['row_version' => $draft['return']['row_version'], 'inputs' => ['return_type' => null]]);
        self::assertSame('M', $draft['podklady']['return_type']['code']);

        // Záznam z ARES se po čase maže, den vzniku drží uložené přiznání.
        $this->db->pdo()->prepare('DELETE FROM ares_cache WHERE ic = ?')->execute([self::IC]);
        self::assertSame('M', $this->request('GET', '2025')[1]['podklady']['return_type']['code']);
    }

    public function testLaterPeriodAndTakenOverBooksStayTypeAWithoutQuestion(): void
    {
        $this->founded('2015-05-01');
        $this->period(2024, '2024-01-01', '2024-12-31');
        $this->period(2025, '2025-01-01', '2025-12-31');
        foreach ([2024, 2025] as $year) {
            $draft = $this->request('GET', (string) $year)[1];
            self::assertSame(['A', false], [$draft['podklady']['return_type']['code'], $draft['podklady']['return_type']['needs_choice']], (string) $year);
            self::assertHeader($this->download("{$year}/xml/preview"), 'DPPDP9', 'A', 'A');
        }

        $this->db->pdo()->prepare('DELETE FROM ares_cache WHERE ic = ?')->execute([self::IC]);
        self::assertTrue($this->request('GET', '2024')[1]['podklady']['return_type']['needs_choice']);
        self::assertFalse($this->request('GET', '2025')[1]['podklady']['return_type']['needs_choice']);
        $this->db->pdo()->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, posted_at, source_type)
            SELECT supplier_id, id, starts_on, NOW(), 'opening' FROM accounting_periods WHERE supplier_id = ? AND fiscal_year = 2024")->execute([$this->supplierId]);
        self::assertFalse($this->request('GET', '2024')[1]['podklady']['return_type']['needs_choice']);
    }

    public function testFoundationInsideThePeriodPointsToThePeriodStart(): void
    {
        $this->founded('2025-03-10');
        $this->period(2025, '2025-01-01', '2025-12-31');

        $draft = $this->request('GET', '2025')[1];
        self::assertSame('A', $draft['podklady']['return_type']['code']);
        self::assertContains('unsupported_return_type_before_foundation', array_column($draft['prefinalize_check']['checks'], 'key'));
    }

    public function testFinalReturnKeepsItsTypeWhenTheFoundationAppearsLater(): void
    {
        $this->period(2025, '2025-03-10', '2025-12-31');
        $draft = $this->request('GET', '2025')[1];
        $this->request('POST', '2025/finalize', ['row_version' => $draft['return']['row_version']]);
        $before = $this->download('2025/xml');
        self::assertHeader($before, 'DPPDP9', 'A', 'A');

        $this->founded('2025-03-10');
        self::assertSame($before, $this->download('2025/xml'));
        [$code, $compared] = $this->upload('2025/reconcile', $before);
        self::assertSame(200, $code);
        self::assertSame([], self::typeNotices($compared['warnings']));
    }

    public function testFiledReturnTypeIsComparedAndTakenOver(): void
    {
        $this->period(2025, '2025-03-10', '2025-12-31');
        $draft = $this->request('GET', '2025')[1];
        $filed = str_replace('typ_dapdpp="A"', 'typ_dapdpp="M"', $this->download('2025/xml/preview'), $count);
        self::assertSame(1, $count);

        $notices = self::typeNotices($this->upload('2025/reconcile', $filed)[1]['warnings']);
        self::assertCount(1, $notices);
        self::assertStringEndsWith('M / A', $notices[0]);

        [$code, $taken] = $this->upload('2025/filed-import', $filed, ['replace_draft' => '1']);
        self::assertSame([200, 'M'], [$code, $taken['proposed']['return_type'] ?? null], json_encode($taken, JSON_UNESCAPED_UNICODE));
        self::assertSame('M', $this->request('GET', '2025')[1]['podklady']['return_type']['code']);
        self::assertSame([], self::typeNotices($this->upload('2025/reconcile', $filed)[1]['warnings']));

        [$code, $preview] = $this->upload('2025/filed-import/preview', str_replace('typ_dapdpp="M"', 'typ_dapdpp="B"', $filed));
        self::assertSame([200, 'B'], [$code, $preview['proposed']['return_type'] ?? null]);

        [$code, $preview] = $this->upload('2025/filed-import/preview', str_replace('typ_dapdpp="M"', 'typ_dapdpp="D"', $filed));
        self::assertSame(200, $code);
        self::assertArrayNotHasKey('return_type', $preview['proposed']);
        self::assertNotSame([], array_filter($preview['notices'], static fn (string $n): bool => str_contains($n, 'zániku bez likvidace')));
    }

    /** @return array<string,array{0:string}> */
    public static function otherDecrees(): array
    {
        return ['banky' => ['501'], 'pojišťovny' => ['502'], 'zdravotní pojišťovny' => ['503']];
    }

    #[DataProvider('otherDecrees')]
    public function testOtherDecreeStopsFinalizationAndSaysWhereToFixIt(string $decree): void
    {
        $this->founded('2015-05-01');
        $this->period(2025, '2025-01-01', '2025-12-31');
        $this->decree($decree);

        $draft = $this->request('GET', '2025')[1];
        self::assertFalse($draft['prefinalize_check']['can_finalize']);
        $check = array_column($draft['prefinalize_check']['checks'], null, 'key')['accounting_decree_xml'];
        self::assertSame(['blocker', $decree], [$check['severity'], $check['value']['decree']]);
        [$code, $error] = $this->request('POST', '2025/finalize', ['row_version' => $draft['return']['row_version']]);
        self::assertSame([422, 'prefinalize_blocked'], [$code, $error['error']['code'] ?? null]);
        self::assertStringContainsString('Nastavení → Daně a účetnictví', $error['error']['message']);
        self::assertStringEndsWith(': ' . $decree, $error['error']['message']);

        $this->decree('500');
        $draft = $this->request('GET', '2025')[1];
        self::assertNotContains('accounting_decree_xml', array_column($draft['prefinalize_check']['checks'], 'key'));
        self::assertSame(200, $this->request('POST', '2025/finalize', ['row_version' => $draft['return']['row_version']])[0]);
        self::assertHeader($this->download('2025/xml'), 'DPPDP9', 'A', 'A');
    }

    /** Přiznání finalizované před opravou nejde stáhnout, hláška vede do nastavení a návrat do konceptu projde. */
    public function testEarlierFinalReturnWithOtherDecreeCanBeReopened(): void
    {
        $this->founded('2015-05-01');
        $this->period(2025, '2025-01-01', '2025-12-31');
        $this->decree('500');
        $draft = $this->request('GET', '2025')[1];
        $final = $this->request('POST', '2025/finalize', ['row_version' => $draft['return']['row_version']])[1];
        $this->decree('501');

        [$code, $error] = $this->request('GET', '2025/xml');
        self::assertSame([422, 'dppo_accounting_framework_not_supported'], [$code, $error['error']['code'] ?? null]);
        self::assertStringContainsString('Nastavení → Daně a účetnictví', $error['error']['message']);
        self::assertStringEndsWith('Decree in the company settings: 501', ErrorCatalog::lookup($error['error']['message'], 'en'));

        [$code, $reopened] = $this->request('POST', '2025/reopen', ['row_version' => $final['return']['row_version'], 'reason' => 'Oprava vyhlášky závěrky']);
        self::assertSame([200, 'draft'], [$code, $reopened['return']['status'] ?? null], json_encode($reopened, JSON_UNESCAPED_UNICODE));
    }

    /** Bez výkazů XML vyhlášku nenese a vydá se, proto se finalizace neblokuje. */
    public function testOtherDecreeWithoutStatementsDoesNotBlock(): void
    {
        $this->founded('2015-05-01');
        $this->period(2025, '2025-01-01', '2025-12-31');
        $this->decree('501');
        $this->db->pdo()->exec("UPDATE statement_versions SET valid_from = '2099-01-01', valid_to = NULL");

        $draft = $this->request('GET', '2025')[1];
        self::assertNotContains('accounting_decree_xml', array_column($draft['prefinalize_check']['checks'], 'key'));
        [$code, $final] = $this->request('POST', '2025/finalize', ['row_version' => $draft['return']['row_version']]);
        self::assertSame(200, $code, json_encode($final, JSON_UNESCAPED_UNICODE));
        self::assertStringNotContainsString('uv_vyhl', $this->download('2025/xml'));
    }

    /** @param list<string> $warnings @return list<string> */
    private static function typeNotices(array $warnings): array
    {
        return array_values(array_filter($warnings, static fn (string $w): bool => str_contains($w, 'jiný typ přiznání')));
    }

    private static function assertHeader(string $xml, string $form, string $type, string $typZo): void
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml), substr($xml, 0, 500));
        $header = $dom->getElementsByTagName('VetaD')->item(0);
        self::assertSame([$form, $type, $typZo], [$header->parentNode->nodeName, $header->getAttribute('typ_dapdpp'), $header->getAttribute('typ_zo')]);
    }

    private function founded(string $date): void
    {
        $this->db->pdo()->prepare('REPLACE INTO ares_cache (ic, payload, fetched_at) VALUES (?, ?, NOW())')
            ->execute([self::IC, json_encode(['data' => ['date_active' => $date]], JSON_THROW_ON_ERROR)]);
    }

    private function decree(string $decree): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'tax_evidence', tax_accounting_decree = ? WHERE id = ?")->execute([$decree, $this->supplierId]);
    }

    private function period(int $year, string $from, string $to): void
    {
        $pdo = $this->db->pdo();
        $period = (new AccountingPeriodRepository($this->db))->create($this->supplierId, $year, $from, $to);
        foreach ([['311', '602', 1000000], ['518', '321', 300000]] as [$debit, $credit, $amount]) {
            $pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, posted_at, source_type) VALUES (?, ?, ?, NOW(), 'manual')")
                ->execute([$this->supplierId, $period, $to]);
            $entry = (int) $pdo->lastInsertId();
            $insert = $pdo->prepare('INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount)
                SELECT ?, supplier_id, id, ?, ? FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
            $insert->execute([$entry, 'debit', $amount, $this->supplierId, $debit]);
            $insert->execute([$entry, 'credit', $amount, $this->supplierId, $credit]);
        }
    }

    private function download(string $path): string
    {
        $response = $this->send('GET', $path);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (string) $response->getBody();
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function upload(string $path, string $xml, array $body = []): array
    {
        $response = $this->send('POST', $path, $body, ['file' => new UploadedFile((new StreamFactory())->createStream($xml), 'podani.xml', 'text/xml', strlen($xml), UPLOAD_ERR_OK)]);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function request(string $method, string $path, array $body = []): array
    {
        $response = $this->send($method, $path, $body);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }

    private function send(string $method, string $path, array $body = [], array $files = []): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle((new ServerRequestFactory())->createServerRequest($method, "/api/tax-return/po/{$path}")
            ->withUploadedFiles($files)
            ->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new EffectiveRole(124, 'Synthetic DPPO', 'staff', true, ['accounting' => 2, 'reports' => 2, 'reports.finalize' => 2, 'reports.reopen' => 2, 'reports.export' => 1], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test')));
    }
}
