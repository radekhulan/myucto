<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Auth;

use DateTimeImmutable;
use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\ApiScopeMiddleware;
use MyInvoice\Middleware\ApiVersionRewriteMiddleware;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\PermissionMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\UserSupplierRepository;
use MyInvoice\Routes;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\SecurityClock;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\SessionManager;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use stdClass;
use Symfony\Component\Yaml\Yaml;

#[Group('integration')]
final class PublicApiReadContractTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const API_ME = '/api/v1/auth/api-me';
    private const SUPPLIERS = '/api/v1/suppliers';
    private const VERSION = '/api/v1/version';

    private ContainerInterface $container;
    private PDO $pdo;
    private App $app;
    private int $supplier;
    private int $otherSupplier;
    private static ?stdClass $openApi = null;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();

        $seed = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $seed, 'Integrační databáze musí mít dodavatele z ci-seed.php.');
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->otherSupplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare('UPDATE supplier SET display_name = NULL, ic = NULL, dic = NULL WHERE id = ?')
            ->execute([$this->supplier]);

        $this->app = AppFactory::create(new ResponseFactory(), $this->container);
        Routes::register($this->app);
        $this->app->add($this->container->get(ApiScopeMiddleware::class));
        $this->app->add($this->container->get(PermissionMiddleware::class));
        $this->app->add($this->container->get(SupplierScopeMiddleware::class));
        $this->app->add($this->container->get(AuthMiddleware::class));
        $this->app->add(new ApiVersionRewriteMiddleware());
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testBearerTokenBindingIsIndependentOfTheEffectiveSupplier(bool $bound, bool $multipleSuppliers): void
    {
        $memberships = $multipleSuppliers ? [$this->supplier, $this->otherSupplier] : [$this->supplier];
        $user = $this->createUser($memberships);
        $binding = $bound ? $this->supplier : null;
        $expiresAt = $bound ? new DateTimeImmutable('+2 days') : null;
        $token = $this->container->get(ApiTokenService::class)->generateInTransaction(
            $this->pdo, $user, $binding, 'Synthetic contract token', 'read', $expiresAt, seatGate: false,
        );

        $me = $this->assertResponse(self::API_ME, 200, $this->get(self::API_ME, $token['plaintext']));
        self::assertSame('bearer', $me->auth_method);
        self::assertSame($this->supplier, $me->supplier->id);
        self::assertSame($user, $me->user->id);
        self::assertSame('staff', $me->user->role->type);
        self::assertTrue($me->user->role->is_active);
        self::assertNull($me->user->role->system_key);
        self::assertFalse($me->user->is_superadmin);
        self::assertSame($token['id'], $me->token->id);
        self::assertObjectHasProperty('supplier_id', $me->token);
        self::assertSame($binding, $me->token->supplier_id);
        if ($expiresAt === null) {
            self::assertNull($me->token->expires_at);
        } else {
            self::assertIsString($me->token->expires_at);
        }

        $selected = $multipleSuppliers || $bound ? $this->otherSupplier : $this->supplier;
        $withHeader = $this->assertResponse(self::API_ME, 200, $this->get(self::API_ME, $token['plaintext'], $selected));
        self::assertSame($bound ? $this->supplier : $selected, $withHeader->supplier->id);
        self::assertSame($binding, $withHeader->token->supplier_id);

        $list = $this->assertResponse(self::SUPPLIERS, 200, $this->get(self::SUPPLIERS, $token['plaintext'], $selected));
        self::assertSame($bound ? [$this->supplier] : $memberships, array_column($list, 'id'));
        self::assertNull($list[0]->display_name);
        self::assertNull($list[0]->ic);
        self::assertNull($list[0]->dic);
        self::assertEqualsCanonicalizing(
            ['id', 'company_name', 'display_name', 'ic', 'dic', 'is_vat_payer', 'email', 'accounting_mode', 'country_iso', 'clients_count', 'invoices_count'],
            array_keys(get_object_vars($list[0])),
        );

        if ($bound && $multipleSuppliers) {
            $foreign = $this->get(self::SUPPLIERS . '/' . $this->otherSupplier, $token['plaintext'], $this->otherSupplier);
            self::assertSame(404, $foreign->getStatusCode());
            self::assertSame('not_found', json_decode((string) $foreign->getBody(), flags: JSON_THROW_ON_ERROR)->error->code);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testSessionKeepsTokenNull(bool $hasRole): void
    {
        $user = $this->createUser($hasRole ? [$this->supplier] : [], $hasRole);
        $session = $this->container->get(SessionManager::class)->createInTransaction(
            $this->pdo,
            $this->container->get(SecurityClock::class)->capture($this->pdo),
            $user,
            '127.0.0.1',
            'Synthetic API contract',
            SessionAuthContext::basic('password'),
        );
        $me = $this->assertResponse(self::API_ME, 200, $this->get(self::API_ME, session: $session['token']));
        self::assertSame('session', $me->auth_method);
        self::assertNull($me->token);
        if ($hasRole) {
            self::assertSame('staff', $me->user->role->type);
            self::assertSame($this->supplier, $me->supplier->id);
        } else {
            self::assertNull($me->user->role);
            self::assertNull($me->supplier);
        }
    }

    public function testSuppliersSerializesAnEmptyListAsAJsonArray(): void
    {
        $user = $this->createUser([]);
        $request = (new ServerRequestFactory())->createServerRequest('GET', self::SUPPLIERS)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $user]);
        $response = $this->container->get(SettingsAction::class)->listSuppliers($request, new Response());
        self::assertSame([], $this->assertResponse(self::SUPPLIERS, 200, $response));
        self::assertSame('[]', (string) $response->getBody());
    }

    public function testVersionSerializesUncachedAndCachedValues(): void
    {
        $this->pdo->exec("DELETE FROM app_meta WHERE k IN ('latest_version', 'latest_release_url')");
        $empty = $this->assertResponse(self::VERSION, 200, $this->get(self::VERSION));
        self::assertSame(trim((string) file_get_contents(Bootstrap::rootDir() . '/VERSION')), $empty->current);
        self::assertNull($empty->latest);
        self::assertFalse($empty->has_update);
        self::assertNull($empty->release_url);
        $properties = self::responseSpecification(self::VERSION, 200)->content->{'application/json'}->schema->properties;
        self::assertEqualsCanonicalizing(array_keys(get_object_vars($empty)), array_keys(get_object_vars($properties)));

        $this->pdo->exec("INSERT INTO app_meta (k, v) VALUES ('latest_version', '999.0.0'), ('latest_release_url', 'https://example.test/releases/999.0.0')");
        $cached = $this->assertResponse(self::VERSION, 200, $this->get(self::VERSION));
        self::assertSame($empty->current, $cached->current);
        self::assertSame('999.0.0', $cached->latest);
        self::assertTrue($cached->has_update);
        self::assertSame('https://example.test/releases/999.0.0', $cached->release_url);
    }

    #[TestWith([self::API_ME])]
    #[TestWith([self::SUPPLIERS])]
    public function testUnauthorizedExamplesMatchSerializedErrorCodes(string $path): void
    {
        $examples = self::responseSpecification($path, 401)->content->{'application/json'}->examples;
        $anonymous = $this->assertResponse($path, 401, $this->get($path));
        $invalid = $this->assertResponse($path, 401, $this->get($path, 'mi_pat_' . str_repeat('x', 43)));
        self::assertSame('unauthenticated', $anonymous->error->code);
        self::assertEquals($anonymous, $examples->unauthenticated->value);
        self::assertSame('invalid_token', $invalid->error->code);
        self::assertEquals($invalid, $examples->invalid_token->value);
    }

    /** @param list<int> $memberships */
    private function createUser(array $memberships, bool $hasRole = true): int
    {
        $roleId = null;
        if ($hasRole) {
            $this->pdo->exec("INSERT INTO roles (name, role_type, is_active) VALUES ('Synthetic API contract reader', 'staff', 1)");
            $roleId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare("INSERT INTO role_permissions (role_id, permission_key, access_level) VALUES (?, 'profile', 1)")
                ->execute([$roleId]);
        }
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role_id, locale, is_active)
            VALUES (?, ?, 'Synthetic API contract user', ?, 'cs', 1)")
            ->execute(['contract-' . bin2hex(random_bytes(6)) . '@example.test', 'unused-test-password-hash', $roleId]);
        $user = (int) $this->pdo->lastInsertId();
        $this->container->get(UserSupplierRepository::class)->replaceForUser(
            $user,
            array_map(static fn (int $id): array => ['supplier_id' => $id, 'role_id' => null], $memberships),
        );
        return $user;
    }

    private function get(string $path, ?string $bearer = null, ?int $supplier = null, ?string $session = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://example.test' . $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Accept', 'application/json');
        if ($bearer !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $bearer);
        }
        if ($supplier !== null) {
            $request = $request->withHeader('X-Supplier-Id', (string) $supplier);
        }
        if ($session !== null) {
            $cookie = $this->container->get(Config::class)->get('session.cookie_name', '__Host-myinvoice_session');
            $request = $request->withCookieParams([$cookie => $session]);
        }
        return $this->app->handle($request);
    }

    private function assertResponse(string $path, int $status, ResponseInterface $response): mixed
    {
        $body = (string) $response->getBody();
        self::assertSame($status, $response->getStatusCode(), $body);
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        $value = json_decode($body, flags: JSON_THROW_ON_ERROR);
        $schema = clone self::responseSpecification($path, $status)->content->{'application/json'}->schema;
        $schema->components = self::openApi()->components;
        $error = (new CompliantValidator())->validate($value, $schema)->error();
        self::assertNull($error, $error === null ? '' : json_encode((new ErrorFormatter())->format($error), JSON_THROW_ON_ERROR));
        return $value;
    }

    private static function responseSpecification(string $path, int $status): stdClass
    {
        $specification = self::openApi()->paths->{$path}->get->responses->{(string) $status} ?? null;
        self::assertInstanceOf(stdClass::class, $specification, "$path nepopisuje odpověď $status.");
        if (isset($specification->{'$ref'})) {
            $reference = $specification->{'$ref'};
            self::assertStringStartsWith('#/components/responses/', $reference);
            $name = substr($reference, strlen('#/components/responses/'));
            $specification = self::openApi()->components->responses->{$name} ?? null;
            self::assertInstanceOf(stdClass::class, $specification, "Neplatný odkaz $reference.");
        }
        return $specification;
    }

    private static function openApi(): stdClass
    {
        if (self::$openApi === null) {
            $source = (string) file_get_contents(dirname(__DIR__, 3) . '/openapi.yaml');
            self::$openApi = Yaml::parse(
                "paths:\n" . self::sections($source, 2, [self::API_ME, self::SUPPLIERS, self::VERSION])
                . "components:\n  responses:\n" . self::sections($source, 4, ['Unauthorized'])
                . "  schemas:\n" . self::sections($source, 4, ['ApiMe', 'Error', 'SupplierListItem']),
                Yaml::PARSE_OBJECT_FOR_MAP,
            );
        }
        return self::$openApi;
    }

    /** @param list<string> $names */
    private static function sections(string $source, int $indent, array $names): string
    {
        $keys = implode('|', array_map(static fn (string $key): string => preg_quote($key, '~'), $names));
        preg_match_all('~^ {' . $indent . '}(?:' . $keys . '):[^\r\n]*(?:\R(?: {' . ($indent + 1) . ',}\S[^\r\n]*|[ \t]*$))*~m', $source, $blocks);
        return implode("\n", $blocks[0]) . "\n";
    }
}
