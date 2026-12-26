<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\License;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Cache\RedisFactory;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\RoutePermissionMap;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\DatabaseSecurityClock;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\SessionManager;
use MyInvoice\Service\License\LicenseClient;
use MyInvoice\Service\License\LicenseService;
use MyInvoice\Service\License\LicenseTokenVerifier;
use MyInvoice\Service\License\LicenseUsageOverview;
use MyInvoice\Service\License\PayrollUsagePolicy;
use MyInvoice\Service\License\SeatPolicy;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Yaml\Yaml;

/**
 * Přehled využití licence musí sčítat přesně na {@see SeatPolicy::countActiveSeats()}.
 *
 * Každé tvrzení o zařazení se ověřuje i opačným případem, aby test neprošel jen
 * proto, že by přehled dal všechny uživatele do jedné skupiny.
 */
#[Group('integration')]
final class LicenseUsageOverviewTest extends TestCase
{
    private Connection $db;
    private Config $config;
    /** @var list<int> */
    private array $users = [];
    /** @var list<int> */
    private array $tokens = [];
    /** @var array<string,int> */
    private array $roles = [];
    /** @var list<int> */
    private array $suppliers = [];

    protected function setUp(): void
    {
        $this->config = Config::load(Bootstrap::rootDir());
        $this->db = new Connection($this->config);
        self::assertStringEndsWith('_test', (string) $this->db->pdo()->query('SELECT DATABASE()')->fetchColumn());
        $this->db->pdo()->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        foreach (['superadmin', 'accountant', 'readonly', 'admin'] as $key) {
            $stmt = $this->db->pdo()->prepare('SELECT id FROM roles WHERE system_key = ? LIMIT 1');
            $stmt->execute([$key]);
            $this->roles[$key] = (int) $stmt->fetchColumn();
            if ($this->roles[$key] <= 0) $this->markTestSkipped('Systémové role nejsou naseedované.');
        }
        $this->suppliers = array_map('intval', $this->db->pdo()->query('SELECT id FROM supplier ORDER BY id LIMIT 2')->fetchAll(\PDO::FETCH_COLUMN));
        if (count($this->suppliers) < 2) $this->markTestSkipped('Test potřebuje aspoň dvě firmy.');
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) return;
        $pdo = $this->db->pdo();
        foreach ($this->tokens as $id) {
            $pdo->prepare('DELETE FROM api_tokens WHERE id = ?')->execute([$id]);
        }
        foreach ($this->users as $id) {
            $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM activity_log WHERE user_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM user_suppliers WHERE user_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        }
        $this->db->close();
    }

    public function testBucketsAddUpToSeatPolicyAndSplitByCompanyCount(): void
    {
        [$a, $b] = $this->suppliers;
        $before = $this->overview(true);

        $single = $this->user('accountant', [[$a, null]]);
        $office = $this->user('accountant', [[$a, null], [$b, null]]);
        $reader = $this->user('readonly', [[$a, null]]);
        $override = $this->user('readonly', [[$a, $this->roles['accountant']]]);
        $inactive = $this->user('accountant', [[$a, null]], false);

        $after = $this->overview(true);
        $seats = (new SeatPolicy($this->db))->countActiveSeats();

        self::assertSame($seats, $after['seats']);
        self::assertSame($before['seats'] + 3, $after['seats']);
        self::assertSame($before['read_only'] + 1, $after['read_only']);
        self::assertSame($after['active_users'], $after['seats'] + $after['read_only']);
        self::assertTrue($after['accounting_office']);

        self::assertFalse($after['write_tokens']['counted']);
        $split = $after['seat_split'];
        self::assertSame($seats, $split['single_company']['count'] + $split['office']['count']);
        self::assertSame($split['single_company']['count'], count($split['single_company']['users']));
        self::assertSame($split['office']['count'], count($split['office']['users']));

        $singleIds = array_column($split['single_company']['users'], 'id');
        $officeIds = array_column($split['office']['users'], 'id');
        self::assertContains($single, $singleIds);
        self::assertNotContains($single, $officeIds);
        self::assertContains($office, $officeIds);
        self::assertNotContains($office, $singleIds);
        self::assertContains($override, $singleIds, 'Zápis přes per-firemní roli zabírá místo.');
        self::assertNotContains($reader, [...$singleIds, ...$officeIds], 'Účet jen pro čtení místo nezabírá.');
        self::assertNotContains($inactive, [...$singleIds, ...$officeIds]);

        $this->assertMatchesOpenApi(json_decode(json_encode($after, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR));

        $row = array_values(array_filter($split['office']['users'], fn (array $user): bool => $user['id'] === $office))[0];
        self::assertSame(2, $row['companies']);
        self::assertSame($this->roles['accountant'], $row['role']['id']);
        self::assertStringEndsWith('@example.test', $row['email']);
    }

    public function testWriteTokensAreGroupedByCompany(): void
    {
        [$a, $b] = $this->suppliers;
        $owner = $this->user('accountant', [[$a, null], [$b, null]]);
        $reader = $this->user('readonly', [[$a, null]]);
        $one = $this->user('accountant', [[$a, null]]);
        $mixed = $this->user('accountant', [[$a, null], [$b, $this->roles['readonly']]]);
        $before = $this->overview(false)['write_tokens'];
        $service = new ApiTokenService($this->db, new RedisFactory($this->config));
        foreach ([[$owner, $a], [$owner, $a], [$owner, $b], [$owner, null], [$one, null], [$reader, $a], [$mixed, $b]] as [$userId, $supplierId]) {
            $this->tokens[] = (int) $service->generate($userId, $supplierId, 'licence-zapis-' . bin2hex(random_bytes(4)), 'read_write', null)['id'];
        }
        $this->tokens[] = (int) $service->generate($owner, $b, 'licence-cteni', 'read', null)['id'];

        $after = $this->overview(false)['write_tokens'];
        self::assertSame($before['tokens'] + 5, $after['tokens'], 'Token účtu jen pro čtení ani token jen pro čtení se nepočítá.');
        self::assertSame($before['seats'] + 3, $after['seats'], 'Firma A, firma B a token pro obě firmy.');
        $companyA = array_values(array_filter($after['companies'], fn (array $c): bool => $c['supplier_id'] === $a))[0];
        $beforeA = array_values(array_filter($before['companies'], fn (array $c): bool => $c['supplier_id'] === $a))[0]['tokens'] ?? 0;
        self::assertSame($beforeA + 2, $companyA['tokens']);
        $multi = array_values(array_filter($after['multi'], fn (array $t): bool => in_array($t['id'], $this->tokens, true)));
        self::assertCount(2, $multi);
        self::assertSame([2, 1], array_column($multi, 'companies'));
        $this->assertMatchesOpenApi(json_decode(json_encode($this->overview(true), JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR));
    }

    public function testSuperadminIsSplitByActualMemberships(): void
    {
        $without = $this->user('superadmin', []);
        $withOne = $this->user('superadmin', [[$this->suppliers[0], null]]);

        $split = $this->overview(true)['seat_split'];
        self::assertContains($without, array_column($split['office']['users'], 'id'));
        self::assertContains($withOne, array_column($split['single_company']['users'], 'id'));
    }

    public function testNoSplitWithoutAccountingOffice(): void
    {
        $overview = $this->overview(false);
        self::assertFalse($overview['accounting_office']);
        self::assertNull($overview['seat_split']);
        self::assertSame((new SeatPolicy($this->db))->countActiveSeats(), $overview['seats']);
        $payroll = new PayrollUsagePolicy($this->db);
        self::assertSame(['users' => $payroll->countActiveUsers(), 'employees' => $payroll->countActiveEmployees()], $overview['payroll']);
    }

    public function testEndpointsAreSuperadminOnly(): void
    {
        $map = new RoutePermissionMap();
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('GET', '/api/admin/users/license-usage')?->kind);
        self::assertSame(RoutePermissionMap::SUPERADMIN, $map->match('GET', '/api/license-usage')?->kind);

        $admin = $this->user('superadmin', []);
        $staff = $this->user('admin', [[$this->suppliers[0], null]]);

        $response = $this->sessionRequest('/api/admin/users/license-usage', $admin);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame((new SeatPolicy($this->db))->countActiveSeats(), $body['seats']);
        self::assertSame(403, $this->sessionRequest('/api/admin/users/license-usage', $staff)->getStatusCode());

        $response = $this->bearerRequest('/api/v1/license-usage', $admin);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertMatchesOpenApi(json_decode((string) $response->getBody(), flags: JSON_THROW_ON_ERROR));
        self::assertSame(403, $this->bearerRequest('/api/v1/license-usage', $staff, $this->suppliers[0])->getStatusCode());
        self::assertSame(403, $this->bearerRequest('/api/v1/admin/users/license-usage', $admin)->getStatusCode());
    }

    private function assertMatchesOpenApi(mixed $value): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/openapi.yaml');
        preg_match_all('~^ {4}(?:LicenseUsage|LicenseUsageBucket):[^\r\n]*(?:\R(?: {5,}\S[^\r\n]*|[ \t]*$))*~m', $source, $blocks);
        self::assertCount(2, $blocks[0], 'Schémata LicenseUsage ve spec chybí.');
        $schemas = Yaml::parse("schemas:\n" . implode("\n", $blocks[0]) . "\n", Yaml::PARSE_OBJECT_FOR_MAP)->schemas;
        $schema = clone $schemas->LicenseUsage;
        $schema->components = (object) ['schemas' => $schemas];
        $error = (new CompliantValidator())->validate($value, $schema)->error();
        self::assertNull($error, $error === null ? '' : json_encode((new ErrorFormatter())->format($error), JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> */
    private function overview(bool $accountingOffice): array
    {
        $config = new Config(['accounting_office' => $accountingOffice] + $this->config->all());
        $license = new LicenseService($this->db, new Config([]), new LicenseTokenVerifier(), $this->createStub(LicenseClient::class));
        return (new LicenseUsageOverview($this->db, $config, new SeatPolicy($this->db), new PayrollUsagePolicy($this->db), $license))->overview();
    }

    /** @param list<array{0:int,1:int|null}> $memberships */
    private function user(string $role, array $memberships, bool $active = true): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO users (email, name, password_hash, role, role_id, locale, is_active)
            VALUES (?, 'Syntetický uživatel licence', ?, ?, ?, 'cs', ?)")
            ->execute([
                'license-usage-' . bin2hex(random_bytes(6)) . '@example.test',
                password_hash('Synthetic licence password', PASSWORD_DEFAULT),
                $role === 'superadmin' ? 'admin' : 'readonly',
                $this->roles[$role],
                $active ? 1 : 0,
            ]);
        $id = (int) $pdo->lastInsertId();
        $this->users[] = $id;
        foreach ($memberships as [$supplierId, $roleId]) {
            $pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id, role_id) VALUES (?, ?, ?)')
                ->execute([$id, $supplierId, $roleId]);
        }
        return $id;
    }

    private function sessionRequest(string $path, int $userId): ResponseInterface
    {
        $session = (new SessionManager($this->db, $this->config, new DatabaseSecurityClock()))->create(
            $userId, '127.0.0.1', 'Synthetic Licence Test',
            SessionAuthContext::strong('totp', new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        );
        $origin = rtrim((string) $this->config->get('app.url'), '/');
        $request = (new ServerRequestFactory())->createServerRequest('GET', $origin . $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Origin', $origin)->withHeader('Accept', 'application/json')
            ->withHeader('X-CSRF-Token', $session['csrf_token'])
            ->withCookieParams([(string) $this->config->get('session.cookie_name', '__Host-myinvoice_session') => $session['token']]);
        return Bootstrap::buildApp()->handle($request);
    }

    private function bearerRequest(string $path, int $userId, ?int $supplierId = null): ResponseInterface
    {
        $token = (new ApiTokenService($this->db, new RedisFactory($this->config)))
            ->generate($userId, $supplierId, 'licence-usage-' . bin2hex(random_bytes(4)), 'read', null);
        $this->tokens[] = (int) $token['id'];
        $origin = rtrim((string) $this->config->get('app.url'), '/');
        $request = (new ServerRequestFactory())->createServerRequest('GET', $origin . $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Accept', 'application/json')
            ->withHeader('Authorization', 'Bearer ' . $token['plaintext']);
        return Bootstrap::buildApp()->handle($request);
    }
}
