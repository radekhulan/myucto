<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Action\Tax\Return\TaxReturnAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Routes;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Anonymization\PlaceholderFiles;
use MyInvoice\Service\Tax\Return\DppoStatementPdf;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Service\Tenant\TenantDomainContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;

/** Endpoint vlastního PDF závěrky přes směrovač a CSRF, a finalizace s nárokem po lhůtě § 34 odst. 4 ZDP. */
#[Group('integration')]
final class DppoStatementPdfHttpTest extends TestCase
{
    private const YEAR = 2026;

    private ContainerInterface $container;
    private Connection $db;
    private TaxReturnService $returns;
    /** @var App<ContainerInterface|null> */
    private App $app;
    private int $userId = 0;
    /** @var list<int> */
    private array $suppliers = [];
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->returns = $this->container->get(TaxReturnService::class);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        foreach (['První', 'Druhá'] as $name) {
            $pdo->prepare("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                    taxpayer_type, ic, dic, financial_office_code, accounting_mode)
                SELECT ?, 'Zkušební 1', 'Vzorov', '10000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1), 'priloha@example.com',
                    (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1), (SELECT id FROM vat_rates ORDER BY id LIMIT 1),
                    'po', '12345678', 'CZ12345678', '451', 'double_entry'")->execute([$name . ' zkušební s.r.o.']);
            $id = $this->suppliers[] = (int) $pdo->lastInsertId();
            $this->container->get(AccountingPeriodRepository::class)->create($id, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
            $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($id);
        }
        $this->app = AppFactory::create(new ResponseFactory(), $this->container);
        Routes::register($this->app);
        $this->app->add($this->container->get(CsrfMiddleware::class));
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testUploadDownloadAndRemoval(): void
    {
        // Obsah jen textový, ale větší než jedno čtení ze streamu (8 kB u síťových a obalených streamů).
        $pdf = PlaceholderFiles::pdf();
        $pdf = str_replace('startxref', '%' . str_repeat('A', 60_000) . "\nstartxref", $pdf);
        $version = $this->version();

        self::assertSame([404, 'statement_pdf_missing'], $this->error($this->send('GET')));
        [$status, $body] = $this->send('POST', ['mode' => 'upload', 'row_version' => $version], $pdf);
        self::assertSame(200, $status, $body);
        $state = json_decode($body, true);
        self::assertSame(hash('sha256', $pdf), $state['return']['inputs']['statement_pdf']['sha256']);
        [$status, $body, $headers] = $this->send('GET');
        self::assertSame([200, $pdf], [$status, $body]);
        self::assertSame(['application/pdf', 'nosniff', 'private, no-store'],
            [$headers['Content-Type'][0], $headers['X-Content-Type-Options'][0], $headers['Cache-Control'][0]]);

        self::assertSame([409, 'version_conflict'], $this->error($this->send('POST', ['mode' => 'automatic', 'row_version' => $version])));
        self::assertSame(200, $this->send('POST', ['mode' => 'automatic', 'row_version' => $version + 1])[0]);
        self::assertSame([404, 'statement_pdf_missing'], $this->error($this->send('GET')));
    }

    public function testRejectedRequestsKeepTheReturnUnchanged(): void
    {
        $pdf = PlaceholderFiles::pdf();
        $version = $this->version();
        $upload = ['mode' => 'upload', 'row_version' => $version];
        self::assertSame(403, $this->send('POST', $upload, $pdf, ['csrf' => ''])[0]);
        self::assertSame(403, $this->send('POST', $upload, $pdf, ['auth' => 'bearer'])[0]);
        self::assertSame(403, $this->send('POST', $upload, $pdf, ['permissions' => ['reports' => 1, 'reports.export' => 2]])[0]);
        self::assertSame(403, $this->send('GET', [], null, ['permissions' => ['reports' => 2]])[0]);
        foreach ([
            [400, 'invalid_return', $upload, $pdf, ['path' => 'fo/2026/statement-pdf']],
            [400, 'invalid_return', $upload, $pdf, ['query' => ['variant' => 'dodatecne']]],
            [400, 'invalid_mode', ['mode' => 'automatic', 'row_version' => $version], $pdf, []],
            [400, 'invalid_version', ['mode' => 'upload'], $pdf, []],
            [422, 'invalid_statement_pdf', $upload, $pdf, ['name' => 'zaverka.txt']],
            [422, 'invalid_statement_pdf', $upload, null, []],
            [413, 'statement_pdf_too_large', $upload, str_repeat('x', DppoStatementPdf::MAX_BYTES + 1), []],
            [409, 'version_conflict', $upload, $pdf, ['supplier' => 1]],
        ] as [$status, $code, $body, $file, $options]) {
            self::assertSame([$status, $code], $this->error($this->send('POST', $body, $file, $options)), $code);
        }
        self::assertSame($version, $this->version());
        self::assertSame([404, 'statement_pdf_missing'], $this->error($this->send('GET')));
    }

    public function testClaimAfterDeadlineBlocksFinalizationWithGuidance(): void
    {
        $id = $this->suppliers[0];
        $this->container->get(PostingService::class)->postDocument($id, 'manual', null, [
            ['account_code' => '221', 'side' => 'debit', 'amount' => 10000], ['account_code' => '602', 'side' => 'credit', 'amount' => 10000],
        ], ['entry_date' => self::YEAR . '-03-10', 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $claim = ['starts_on' => '2022-01-01', 'ends_on' => '2022-12-31', 'entitlement' => 5000, 'used_before' => 0, 'applied' => 5000];
        $saved = $this->returns->saveInputs($id, self::YEAR, 'po', ['rnd_deduction' => 5000, 'rnd_periods' => [$claim]], $this->version(), $this->userId);
        $check = array_column($saved['prefinalize_check']['checks'], null, 'key')['deduction_deadline'];
        self::assertSame(['blocker', false], [$check['severity'], $check['ok']]);
        try {
            $this->returns->finalize($id, self::YEAR, 'po', (int) $saved['return']['row_version'], $this->userId);
            self::fail('Nárok po lhůtě měl finalizaci zablokovat.');
        } catch (TaxReturnException $e) {
            self::assertSame('prefinalize_blocked', $e->errorCode);
            self::assertStringContainsString('01.01.2022 až 31.12.2022', $e->getMessage());
            self::assertStringContainsString('zaškrtněte Nárok na zbytek zanikl', $e->getMessage());
        }

        $claim = ['starts_on' => '2023-01-01', 'ends_on' => '2023-12-31'] + $claim;
        $saved = $this->returns->saveInputs($id, self::YEAR, 'po', ['rnd_deduction' => 5000, 'rnd_periods' => [$claim]], (int) $saved['return']['row_version'], $this->userId);
        self::assertTrue(array_column($saved['prefinalize_check']['checks'], 'ok', 'key')['deduction_deadline']);
        self::assertSame('final', $this->returns->finalize($id, self::YEAR, 'po', (int) $saved['return']['row_version'], $this->userId)['return']['status']);
    }

    public function testDatabasePacketLimitIsExplained(): void
    {
        $method = new \ReflectionMethod(TaxReturnAction::class, 'run');
        $error = new \PDOException("Got a packet bigger than 'max_allowed_packet' bytes");
        $error->errorInfo = ['08S01', 1153, ''];
        $response = $method->invoke($this->container->get(TaxReturnAction::class), (new ResponseFactory())->createResponse(), static fn() => throw $error);
        self::assertSame([413, 'database_packet_limit'], $this->error([$response->getStatusCode(), (string) $response->getBody()]));
    }

    private function version(): int
    {
        return (int) $this->returns->getReturn($this->suppliers[0], self::YEAR, 'po', $this->userId)['return']['row_version'];
    }

    /** @return array{0:int,1:string} */
    private function error(array $response): array
    {
        return [$response[0], json_decode($response[1], true)['error']['code'] ?? ''];
    }

    /** @return array{0:int,1:string,2:array<string,list<string>>} */
    private function send(string $method, array $body = [], ?string $file = null, array $options = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/tax-return/' . ($options['path'] ?? 'po/2026/statement-pdf'))
            ->withQueryParams($options['query'] ?? [])->withParsedBody($body);
        if ($file !== null) {
            $path = $this->files[] = (string) tempnam(sys_get_temp_dir(), 'dppo-pdf');
            file_put_contents($path, $file);
            $request = $request->withUploadedFiles(['file' => new UploadedFile($path, $options['name'] ?? 'zaverka.pdf', 'application/pdf', strlen($file), UPLOAD_ERR_OK)]);
        }
        $request = $request->withAttribute(AuthMiddleware::ATTR_METHOD, $options['auth'] ?? 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'zkouska'])
            ->withAttribute('auth.effective_role', new EffectiveRole(123, 'Zkouška', 'staff', true, $options['permissions'] ?? ['reports' => 2, 'reports.export' => 1]))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->suppliers[$options['supplier'] ?? 0])
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')->withHeader('X-CSRF-Token', $options['csrf'] ?? 'zkouska');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), (string) $response->getBody(), $response->getHeaders()];
    }
}
