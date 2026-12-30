<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\License;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Cache\RedisFactory;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\DatabaseSecurityClock;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\SessionDeviceClass;
use MyInvoice\Service\Auth\SessionManager;
use MyInvoice\Service\License\LicenseCapacityGate;
use MyInvoice\Service\License\LicenseClient;
use MyInvoice\Service\License\LicenseSeatLimitExceeded;
use MyInvoice\Service\License\LicenseService;
use MyInvoice\Service\License\LicenseState;
use MyInvoice\Service\License\LicenseTokenVerifier;
use MyInvoice\Service\License\LicenseUsageOverview;
use MyInvoice\Service\License\PayrollUsagePolicy;
use MyInvoice\Service\License\SeatPolicy;
use MyInvoice\Service\License\SessionConcurrencyPolicy;
use MyInvoice\Tests\Support\LicenseTokenTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Obecné parametry licence (`params` v tokenu) a dvě funkce, které na nich
 * stojí: limit souběžných relací podle druhu zařízení a započítávání tokenů
 * se zápisem do licenčních míst.
 *
 * Vše běží v jedné transakci, která se na konci vrací.
 */
#[Group('integration')]
final class LicenseParamsTest extends TestCase
{
    use LicenseTokenTrait;

    private const BROWSER_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';
    private const MOBILE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    private Connection $db;
    private Config $config;
    private LicenseService $license;
    private string $instanceId;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(Bootstrap::rootDir() . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        $this->db = Bootstrap::buildContainer()->get(Connection::class);
        if (!$this->db->hasTable('license') || !$this->db->hasColumn('sessions', 'device_class')) {
            self::fail('Chybí migrace license / 2245 — testovací DB není aktuální.');
        }
        $this->config = Config::load(dirname(__DIR__, 4));
        $this->license = new LicenseService(
            $this->db,
            new Config(['license' => ['public_key' => $this->licensePublicKeyBase64()]]),
            new LicenseTokenVerifier(),
            $this->createStub(LicenseClient::class),
        );

        $pdo = $this->db->pdo();
        $this->instanceId = (string) $pdo->query('SELECT instance_id FROM license WHERE id = 1')->fetchColumn();
        $pdo->beginTransaction();
        $this->inTx = true;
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

    public function testParamsFromValidTokenAreExposedAndInvalidOnesDropped(): void
    {
        $this->setToken([
            'max_browser_sessions' => 1,
            'max_mobile_sessions' => 2,
            'count_write_tokens_as_seats' => false,
            'Bad-Code' => 5,
            'nested' => ['x' => 1],
            'text' => '3',
        ]);
        $state = $this->license->current();

        self::assertSame(LicenseState::ACTIVE, $state->state);
        self::assertSame(
            ['max_browser_sessions' => 1, 'max_mobile_sessions' => 2, 'count_write_tokens_as_seats' => false],
            $state->params,
        );
        self::assertSame(2, $state->intParam(LicenseState::PARAM_MAX_MOBILE_SESSIONS));
        self::assertSame(0, $state->intParam('unknown_param'));
    }

    /** Propadlá licence je bezplatný základ: žádný parametr ji nesmí zpřísnit. */
    public function testExpiredLicenseHasNoParams(): void
    {
        $this->setToken(['max_browser_sessions' => 1], ['valid_until' => time() - 60]);
        $state = $this->license->current();

        self::assertSame(LicenseState::DEGRADED, $state->state);
        self::assertSame([], $state->params);
    }

    public function testBrowserLoginOverLimitRevokesOlderBrowserSessionOnly(): void
    {
        $this->setToken(['max_browser_sessions' => 1, 'max_mobile_sessions' => 1]);
        $userId = $this->createWriteUser();
        $sessions = $this->sessions();

        $first = $this->login($sessions, $userId, self::BROWSER_UA);
        $mobile = $this->login($sessions, $userId, self::MOBILE_UA);
        $second = $this->login($sessions, $userId, self::BROWSER_UA);

        self::assertNull($sessions->load($first), 'Starší relace v prohlížeči musí skončit.');
        self::assertTrue($sessions->isSuperseded($first));
        self::assertNotNull($sessions->load($mobile), 'Mobilní relace se limitem prohlížeče nemění.');
        self::assertNotNull($sessions->load($second));
        self::assertFalse($sessions->isSuperseded($second));
    }

    public function testLimitOfTwoKeepsBothSessions(): void
    {
        $this->setToken(['max_browser_sessions' => 2]);
        $userId = $this->createWriteUser();
        $sessions = $this->sessions();

        $first = $this->login($sessions, $userId, self::BROWSER_UA);
        $second = $this->login($sessions, $userId, self::BROWSER_UA);
        $third = $this->login($sessions, $userId, self::BROWSER_UA);

        self::assertNull($sessions->load($first));
        self::assertNotNull($sessions->load($second));
        self::assertNotNull($sessions->load($third));
    }

    /** Bez parametru (starší token, instalace bez licence) se nic neomezuje. */
    public function testWithoutParamSessionsAreUnlimited(): void
    {
        $this->setToken([]);
        $userId = $this->createWriteUser();
        $sessions = $this->sessions();

        $first = $this->login($sessions, $userId, self::BROWSER_UA);
        $second = $this->login($sessions, $userId, self::BROWSER_UA);

        self::assertNotNull($sessions->load($first));
        self::assertNotNull($sessions->load($second));
    }

    public function testDeviceClassFromUserAgent(): void
    {
        self::assertSame(SessionDeviceClass::BROWSER, SessionDeviceClass::fromUserAgent(self::BROWSER_UA));
        self::assertSame(SessionDeviceClass::MOBILE, SessionDeviceClass::fromUserAgent(self::MOBILE_UA));
        self::assertSame(SessionDeviceClass::MOBILE, SessionDeviceClass::fromUserAgent(
            'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Mobile Safari/537.36',
        ));
        self::assertSame(SessionDeviceClass::BROWSER, SessionDeviceClass::fromUserAgent(''));
    }

    public function testWriteTokensCountAsSeatsOnlyWithParam(): void
    {
        $userId = $this->createWriteUser();
        $this->setToken(['count_write_tokens_as_seats' => false], ['users' => 0]);
        $tokens = $this->tokens();
        $pdo = $this->db->pdo();
        $baseline = $this->license->current()->usersActive;

        $tokens->generateInTransaction($pdo, $userId, null, 'zápis', 'read_write');
        $tokens->generateInTransaction($pdo, $userId, null, 'čtení', 'read');
        self::assertSame($baseline, $this->license->current()->usersActive, 'Bez parametru tokeny místa nezabírají.');

        $this->setToken(['count_write_tokens_as_seats' => true], ['users' => 0]);
        self::assertSame($baseline + 1, $this->license->current()->usersActive, 'Počítá se jen token se zápisem.');
    }

    public function testWriteTokensOfOneCompanyCountAsOneSeatAndPayrollFollowsAccess(): void
    {
        $userId = $this->createWriteUser();
        $pdo = $this->db->pdo();
        $suppliers = array_map('intval', $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 2')->fetchAll(\PDO::FETCH_COLUMN));
        if (count($suppliers) < 2) $this->markTestSkipped('Test potřebuje aspoň dvě firmy.');
        [$a, $b] = $suppliers;
        $pdo->prepare('UPDATE supplier SET payroll_enabled = 1 WHERE id = ?')->execute([$a]);
        $pdo->prepare('UPDATE supplier SET payroll_enabled = 0 WHERE id = ?')->execute([$b]);
        $payrollLicence = ['payroll_enabled' => true, 'payroll_tier' => 'small', 'payroll_max_employees' => 100, 'payroll_users_licensed' => 1000];
        $this->setToken(['count_write_tokens_as_seats' => true], ['users' => 0] + $payrollLicence);
        $seats = $this->license->current()->usersActive;
        $payroll = $this->license->current()->payrollUsersActive;
        $tokens = $this->tokens();

        $first = $tokens->generateInTransaction($pdo, $userId, $a, 'firma A 1', 'read_write');
        $tokens->generateInTransaction($pdo, $userId, $a, 'firma A 2', 'read_write');
        self::assertGreaterThan(0, $first['id'], 'Token za branou licence musí mít id (#46).');
        self::assertSame($first['id'], (int) $pdo->query("SELECT id FROM api_tokens WHERE name = 'firma A 1' AND user_id = {$userId}")->fetchColumn());
        $this->license->forgetCachedRow();
        self::assertSame($seats + 1, $this->license->current()->usersActive, 'Více tokenů jedné firmy je jedno místo.');
        self::assertSame($payroll + 1, $this->license->current()->payrollUsersActive);

        $tokens->generateInTransaction($pdo, $userId, $b, 'firma B', 'read_write');
        $this->license->forgetCachedRow();
        self::assertSame($seats + 2, $this->license->current()->usersActive);
        self::assertSame($payroll + 1, $this->license->current()->payrollUsersActive, 'Firma bez Mezd uživatele Mezd nepřidá.');

        $tokens->generateInTransaction($pdo, $userId, null, 'všechny firmy', 'read_write');
        $tokens->generateInTransaction($pdo, $userId, null, 'další integrace', 'read_write');
        $this->license->forgetCachedRow();
        self::assertSame($seats + 3, $this->license->current()->usersActive, 'Token pro všechny firmy je místo sám za sebe.');
        self::assertSame($payroll + 2, $this->license->current()->payrollUsersActive);

        $this->setToken(['count_write_tokens_as_seats' => false], ['users' => 0] + $payrollLicence);
        self::assertSame($payroll, $this->license->current()->payrollUsersActive, 'Bez parametru se tokeny do Mezd nepočítají.');
    }

    public function testCompanyAndUnboundScopesAreSharedEvenAtCapacity(): void
    {
        $pdo = $this->db->pdo();
        $owner = $this->createWriteUser();
        $other = $this->createWriteUser();
        [$a, $b] = array_map('intval', $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 2')->fetchAll(\PDO::FETCH_COLUMN));
        $pdo->exec('UPDATE supplier SET payroll_enabled = 0');
        $pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$owner, $a]);
        $this->setToken(['count_write_tokens_as_seats' => true], ['users' => 0]);
        $baseline = $this->license->current()->usersActive;
        $this->setToken(['count_write_tokens_as_seats' => true], ['users' => $baseline + 2]);
        $tokens = $this->tokens();
        $tokens->generateInTransaction($pdo, $owner, $a, 'A', 'read_write');
        $first = $tokens->generateInTransaction($pdo, $owner, null, 'všechny', 'read_write');
        $tokens->generateInTransaction($pdo, $other, $a, 'A pod dalším účtem', 'read_write');
        $second = $tokens->generateInTransaction($pdo, $other, null, 'další neomezený', 'read_write');
        $tokens->generateInTransaction($pdo, $owner, $b, 'zařízení', 'read_write', createdInProfile: false);
        $tokens->generateInTransaction($pdo, $owner, $b, 'expirováno', 'read_write', new \DateTimeImmutable('-1 day'));
        $readonly = (int) $pdo->query("SELECT id FROM roles WHERE system_key = 'readonly'")->fetchColumn();
        $tokens->generateInTransaction($pdo, $owner, $b, 'čtecí role', 'read_write', roleId: $readonly);
        $usage = (new LicenseUsageOverview($this->db, new Config(['accounting_office' => true]),
            new SeatPolicy($this->db), new PayrollUsagePolicy($this->db), $this->license))->overview();
        self::assertSame($baseline + 2, $usage['seats']);
        self::assertSame(4, $usage['write_tokens']['tokens']);
        self::assertSame(2, $usage['write_tokens']['seats']);
        self::assertSame(1, $usage['seat_split']['single_company']['tokens']);
        self::assertSame(1, $usage['seat_split']['office']['tokens']);
        self::assertSame($usage['seats'], array_sum(array_column($usage['seat_split'], 'count')));
        self::assertSame([$first['id'], $second['id']], array_column($usage['write_tokens']['multi'], 'id'));

        try {
            $tokens->generateInTransaction($pdo, $owner, $b, 'B nad limit', 'read_write');
            self::fail('Další firma musí vyžadovat volné místo.');
        } catch (LicenseSeatLimitExceeded $e) {
            self::assertSame($baseline + 3, $e->after);
        }
        $tokens->revoke($first['id'], $owner);
        self::assertSame($baseline + 2, $this->license->countActiveUsers(true));
        $tokens->revoke($second['id'], $other);
        self::assertSame($baseline + 1, $this->license->countActiveUsers(true));
        $tokens->generateInTransaction($pdo, $owner, $b, 'B po uvolnění', 'read_write');
        self::assertSame($baseline + 2, $this->license->countActiveUsers(true));
    }

    public function testWriteTokenOverSeatLimitIsRejectedButReadTokenPasses(): void
    {
        $userId = $this->createWriteUser();
        $this->setToken(['count_write_tokens_as_seats' => true], ['users' => 0]);
        $occupied = $this->license->current()->usersActive;
        $this->setToken(['count_write_tokens_as_seats' => true], ['users' => $occupied]);
        $tokens = $this->tokens();
        $pdo = $this->db->pdo();

        $read = $tokens->generateInTransaction($pdo, $userId, null, 'čtení', 'read');
        self::assertGreaterThan(0, $read['id']);

        $this->expectException(LicenseSeatLimitExceeded::class);
        $tokens->generateInTransaction($pdo, $userId, null, 'zápis', 'read_write');
    }

    public function testWriteTokenIsNotGatedWithoutParam(): void
    {
        $userId = $this->createWriteUser();
        $this->setToken([], ['users' => 1]);

        $token = $this->tokens()->generateInTransaction($this->db->pdo(), $userId, null, 'zápis', 'read_write');

        self::assertGreaterThan(0, $token['id']);
    }

    /** Překročení: nejdřív lhůta, po ní čtení, po dokoupení zase zápis. */
    public function testCountedTokensTurnReadOnlyAfterGraceAndRecoverAfterPurchase(): void
    {
        $token = $this->overLimitToken();
        $before = time();

        $state = $this->license->trackWriteTokenOverage();
        self::assertNotNull($state->writeTokensReadOnlyFrom);
        self::assertGreaterThanOrEqual($before + 14 * 86400, $state->writeTokensReadOnlyFrom);
        self::assertFalse($state->writeTokensReadOnly());
        self::assertSame(200, $this->write($token));
        self::assertSame($state->writeTokensReadOnlyFrom, $this->license->trackWriteTokenOverage()->writeTokensReadOnlyFrom, 'Lhůta se nesmí počítat znovu.');

        $this->endGrace();
        self::assertTrue($this->license->trackWriteTokenOverage()->writeTokensReadOnly());
        self::assertSame(403, $this->write($token));
        self::assertSame(200, $this->write($token, 'GET'));
        self::assertSame(200, $this->write(['created_in_profile' => 0] + $token), 'Token z přihlášení se nepočítá.');
        self::assertSame(200, $this->write(['audience' => 'mcp'] + $token), 'Připojení MCP se nepočítá.');

        $this->setToken(['count_write_tokens_as_seats' => true], ['users' => 500]);
        self::assertNull($this->license->trackWriteTokenOverage()->writeTokensReadOnlyFrom);
        self::assertNull($this->db->pdo()->query('SELECT write_tokens_read_only_from FROM license WHERE id = 1')->fetchColumn());
        self::assertSame(200, $this->write($token));
    }

    public function testWithoutParamTokensKeepWritingOverLimit(): void
    {
        $token = $this->overLimitToken(false);
        self::assertNull($this->license->trackWriteTokenOverage()->writeTokensReadOnlyFrom);
        self::assertSame(200, $this->write($token));
    }

    /** Propadlá licence lhůtu nemění, po obnovení nezačíná znovu. */
    public function testExpiredLicenseKeepsTheRecordedDate(): void
    {
        $this->overLimitToken();
        $this->license->trackWriteTokenOverage();
        $stored = $this->db->pdo()->query('SELECT write_tokens_read_only_from FROM license WHERE id = 1')->fetchColumn();
        $this->setToken(['count_write_tokens_as_seats' => true], ['users' => 1, 'valid_until' => time() - 60]);

        self::assertNull($this->license->trackWriteTokenOverage()->writeTokensReadOnlyFrom);
        self::assertSame($stored, $this->db->pdo()->query('SELECT write_tokens_read_only_from FROM license WHERE id = 1')->fetchColumn());
    }

    /** Token jen pro čtení se serveru nehlásí, jinak by kvůli němu skončily komerční moduly. */
    public function testReadOnlyTokensAreNotReportedToTheLicenseServer(): void
    {
        $this->overLimitToken();
        $users = (new SeatPolicy($this->db))->countActiveSeats();
        $this->license->trackWriteTokenOverage();

        self::assertSame($users + 1, $this->reportedUsers());
        $this->setToken(['count_write_tokens_as_seats' => true], ['users' => $users, 'status' => 'overage', 'overage_deadline' => time() - 60]);
        self::assertSame($users, $this->reportedUsers(), 'Lhůta serveru skončila dřív než zdejší.');
        $this->setToken(['count_write_tokens_as_seats' => true], ['users' => $users]);
        $this->endGrace();
        self::assertSame($users, $this->reportedUsers());
    }

    public function testBlockedWriteExplainsWhereToBuyAndCheckSeats(): void
    {
        $token = $this->overLimitToken();
        $this->license->trackWriteTokenOverage();
        $this->endGrace();

        foreach ([false, true] as $systemWrite) {
            $body = (string) $this->send(['system_write' => $systemWrite] + $token, 'POST', '/api/invoices')->getBody();
            $error = json_decode($body, true, 16, JSON_THROW_ON_ERROR)['error'];
            self::assertSame('token_license_read_only', $error['code']);
            self::assertStringContainsString('/activation/purchase#upgrade', json_encode($error, JSON_UNESCAPED_SLASHES));
            self::assertStringContainsString('/admin/users?tab=licence', json_encode($error, JSON_UNESCAPED_SLASHES));
        }
    }

    /** @return array<string,mixed> řádek tokenu, jak ho předává AuthMiddleware */
    private function overLimitToken(bool $counted = true): array
    {
        $userId = $this->createWriteUser();
        $this->setToken([], ['users' => 500]);
        $created = $this->tokens()->generateInTransaction($this->db->pdo(), $userId, null, 'zápis', 'read_write');
        $this->setToken(
            ['count_write_tokens_as_seats' => $counted],
            ['users' => (new SeatPolicy($this->db))->countActiveSeats()],
        );
        $token = $this->tokens()->validate($created['plaintext']);
        self::assertIsArray($token);

        return $token;
    }

    private function endGrace(): void
    {
        $this->db->pdo()->exec('UPDATE license SET write_tokens_read_only_from = NOW() - INTERVAL 1 MINUTE WHERE id = 1');
        $this->license->forgetCachedRow();
    }

    private function reportedUsers(): int
    {
        $this->db->pdo()->exec('UPDATE license SET last_check_at = NULL WHERE id = 1');
        $reported = null;
        $client = $this->createStub(LicenseClient::class);
        $client->method('renew')->willReturnCallback(
            static function (string $key, string $instance, int $counter, ?string $nonce, int $users) use (&$reported): array {
                $reported = $users;
                return ['ok' => false, 'error' => 'not_bound'];
            },
        );
        $this->service($client)->renewIfDue();
        self::assertIsInt($reported);

        return $reported;
    }

    private function service(LicenseClient $client): LicenseService
    {
        return new LicenseService(
            $this->db,
            new Config(['license' => ['public_key' => $this->licensePublicKeyBase64()]]),
            new LicenseTokenVerifier(),
            $client,
        );
    }

    /** @param array<string,mixed> $token */
    private function write(array $token, string $method = 'POST'): int
    {
        return $this->send($token, $method, '/api/invoices')->getStatusCode();
    }

    /** @param array<string,mixed> $token */
    private function send(array $token, string $method, string $path): \Psr\Http\Message\ResponseInterface
    {
        $responses = new \Slim\Psr7\Factory\ResponseFactory();
        $scope = new \MyInvoice\Middleware\ApiScopeMiddleware($responses);
        $license = new \MyInvoice\Middleware\LicenseMiddleware(
            $this->service($this->createStub(LicenseClient::class)),
            $responses,
            new \Psr\Log\NullLogger(),
            new \MyInvoice\Service\License\LicenseConsistency($this->db, $this->config, \MyInvoice\Infrastructure\Cache\EntityCache::disabled(), new \Psr\Log\NullLogger()),
        );
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($method, 'https://example.test' . $path)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'bearer')
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_API_TOKEN, $token);
        $ok = new class($responses) implements \Psr\Http\Server\RequestHandlerInterface {
            public function __construct(private readonly \Slim\Psr7\Factory\ResponseFactory $responses) {}
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                return $this->responses->createResponse(200);
            }
        };
        $inner = new class($scope, $ok) implements \Psr\Http\Server\RequestHandlerInterface {
            public function __construct(private readonly \MyInvoice\Middleware\ApiScopeMiddleware $scope, private readonly \Psr\Http\Server\RequestHandlerInterface $next) {}
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                return $this->scope->process($request, $this->next);
            }
        };

        return $license->process($request, $inner);
    }

    private function sessions(): SessionManager
    {
        return new SessionManager(
            $this->db,
            $this->config,
            new DatabaseSecurityClock(),
            new SessionConcurrencyPolicy($this->license),
        );
    }

    private function tokens(): ApiTokenService
    {
        return new ApiTokenService(
            $this->db,
            new RedisFactory($this->config),
            new LicenseCapacityGate($this->db, $this->license, new SeatPolicy($this->db), new PayrollUsagePolicy($this->db)),
        );
    }

    private function login(SessionManager $sessions, int $userId, string $userAgent): string
    {
        $pdo = $this->db->pdo();
        $created = $sessions->createInTransaction(
            $pdo,
            (new DatabaseSecurityClock())->capture($pdo),
            $userId,
            '192.0.2.10',
            $userAgent,
            SessionAuthContext::basic('password'),
        );
        return $created['token'];
    }

    private function createWriteUser(): int
    {
        $pdo = $this->db->pdo();
        $roleId = (int) $pdo->query(
            "SELECT id FROM roles WHERE system_key = 'superadmin' AND is_active = 1 LIMIT 1"
        )->fetchColumn();
        self::assertGreaterThan(0, $roleId);
        $pdo->prepare(
            'INSERT INTO users (email, password_hash, name, role_id, is_active) VALUES (?, ?, ?, ?, 1)'
        )->execute([
            'license-params-' . bin2hex(random_bytes(6)) . '@example.test',
            password_hash('synthetic-test-password', PASSWORD_DEFAULT),
            'Parametry licence',
            $roleId,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $overrides
     */
    private function setToken(array $params, array $overrides = []): void
    {
        $token = $this->signLicenseToken(array_merge([
            'lic'           => 1,
            'iid'           => $this->instanceId,
            'tier'          => 'single',
            'users'         => 3,
            'max_companies' => 5,
            'valid_until'   => time() + 86400,
            'status'        => 'ok',
            'nonce'         => 'nonce-' . bin2hex(random_bytes(4)),
            'params'        => (object) $params,
        ], $overrides));
        $this->db->pdo()->prepare(
            'UPDATE license SET license_key = ?, token = ?, token_payload = NULL WHERE id = 1'
        )->execute(['MYU-TEST-0001-AAAA', $token]);
        $this->license->forgetCachedRow();
    }
}
