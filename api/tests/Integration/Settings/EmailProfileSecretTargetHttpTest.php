<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Settings;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\EmailProfileRepository;
use MyInvoice\Service\Auth\DatabaseSecurityClock;
use MyInvoice\Service\Auth\SessionManager;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Mail\SentMailImapAppender;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Uložené SMTP/IMAP heslo e-mailového profilu je write-only. Role, která má jen
 * samostatně přidělitelné `settings.email_profiles`, ho nesmí poslat na jiný server
 * ani přes oslabené TLS: ani uložením, ani testem konceptu, ani IMAP sondou.
 */
#[Group('integration')]
final class EmailProfileSecretTargetHttpTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private Config $config;
    private SessionManager $sessions;
    private ?App $app = null;
    private int $supplierId = 0;
    private int $roleId = 0;
    private int $userId = 0;
    /** @var array{token:string,csrf_token:string} */
    private array $session;
    private int $profileId = 0;
    /** @var list<array<string,mixed>> */
    private array $mailerProfiles = [];
    /** @var list<array<string,mixed>> */
    private array $imapSettings = [];

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) $this->markTestSkipped('cfg.php missing');
        try {
            $this->config = Config::load($rootDir);
            $this->db = new Connection($this->config);
            $this->sessions = new SessionManager($this->db, $this->config, new DatabaseSecurityClock());
            $source = (int) $this->db->pdo()->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        } catch (\Exception $e) {
            $this->markTestSkipped('DB unavailable: ' . $e->getMessage());
        }
        if ($source <= 0) $this->markTestSkipped('Chybí dodavatel.');
        $pdo = $this->db->pdo();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);

        $pdo->prepare("INSERT INTO roles (name, role_type, is_active) VALUES (?, 'staff', 1)")
            ->execute(['__TEST email profiles only ' . bin2hex(random_bytes(3))]);
        $this->roleId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO role_permissions (role_id, permission_key, access_level) VALUES (?, ?, 2)')
            ->execute([$this->roleId, 'settings.email_profiles']);
        $pdo->prepare(
            "INSERT INTO users (email, password_hash, name, role, role_id, locale, is_active) VALUES (?, ?, ?, 'readonly', ?, 'cs', 1)"
        )->execute([
            '__test_email_secret_' . bin2hex(random_bytes(6)) . '@example.test',
            '$2y$12$abcdefghijklmnopqrstuvABCDEFGHIJKLMNOPQRSTUVWXYZ01234',
            '__TEST email secret',
            $this->roleId,
        ]);
        $this->userId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$this->userId, $this->supplierId]);
        $created = $this->sessions->create($this->userId, '127.0.0.1', '__test_email_secret');
        $this->session = ['token' => (string) $created['token'], 'csrf_token' => (string) $created['csrf_token']];

        $this->app = Bootstrap::buildApp();
        $container = $this->app->getContainer();
        $mailer = $this->createStub(Mailer::class);
        $mailer->method('sendTemplateDetailed')->willReturnCallback(function (...$args): array {
            $this->mailerProfiles[] = (array) ($args[9] ?? []);
            return ['smtp_response' => '250 OK', 'imap_append' => ['status' => 'skipped', 'folder' => null, 'error' => null]];
        });
        $container->set(Mailer::class, $mailer);
        $imap = $this->createStub(SentMailImapAppender::class);
        $imap->method('test')->willReturnCallback(function (?array $settings): array {
            $this->imapSettings[] = (array) $settings;
            return ['ok' => true];
        });
        $imap->method('folders')->willReturnCallback(function (?array $settings): array {
            $this->imapSettings[] = (array) $settings;
            return ['ok' => true, 'folders' => []];
        });
        $container->set(SentMailImapAppender::class, $imap);

        $this->profileId = $this->repository()->createProfile($this->supplierId, [
            'name' => '__TEST secret target',
            'code' => 'secret-target-' . bin2hex(random_bytes(4)),
            'from_email' => 'secret-target@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp-base.example.test',
            'smtp_port' => 587,
            'smtp_encryption' => 'tls',
            'smtp_auth_enabled' => true,
            'smtp_auth_type' => 'LOGIN',
            'smtp_username' => 'base-user',
            'smtp_password' => 'stored-smtp-secret',
            'imap_sent_enabled' => true,
            'imap_host' => 'imap-base.example.test',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'base-imap-user',
            'imap_password' => 'stored-imap-secret',
            'imap_folder' => 'Sent',
            'is_default' => false,
        ]);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) return;
        $pdo = $this->db->pdo();
        if (isset($this->session)) {
            try { $this->sessions->destroy($this->session['token']); } catch (\Throwable) {}
        }
        if ($this->supplierId > 0) {
            $pdo->prepare('DELETE FROM activity_log WHERE supplier_id = ?')->execute([$this->supplierId]);
            $pdo->prepare('DELETE FROM email_profiles WHERE supplier_id = ?')->execute([$this->supplierId]);
            $pdo->prepare('DELETE FROM user_suppliers WHERE supplier_id = ?')->execute([$this->supplierId]);
        }
        if ($this->userId > 0) $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        if ($this->roleId > 0) $pdo->prepare('DELETE FROM roles WHERE id = ?')->execute([$this->roleId]);
        if ($this->supplierId > 0) $pdo->prepare('DELETE FROM supplier WHERE id = ?')->execute([$this->supplierId]);
        $this->db->close();
    }

    public function testStaffCannotPointStoredSmtpSecretToAnotherServer(): void
    {
        $id = $this->profileId;
        $attack = ['smtp_host' => 'attacker.example.test', 'smtp_encryption' => 'none', 'smtp_auth_type' => 'PLAIN', 'smtp_password' => ''];

        $this->assertSecretRequired($this->request('PUT', "/api/settings/email-profiles/{$id}", $attack), 'smtp_password');
        $this->assertSecretRequired($this->request('POST', '/api/settings/email-profiles/test', ['id' => $id] + $attack), 'smtp_password');
        $this->assertSecretRequired(
            $this->request('POST', '/api/settings/email-profiles/test', ['id' => $id, 'profile' => $this->uiPayload($attack)]),
            'smtp_password',
        );
        foreach ([['smtp_port' => 2525], ['smtp_username' => 'other-user'], ['smtp_auth_type' => 'XOAUTH2'], ['smtp_encryption' => 'none']] as $change) {
            $this->assertSecretRequired($this->request('PUT', "/api/settings/email-profiles/{$id}", $this->uiPayload($change)), 'smtp_password');
        }

        self::assertSame([], $this->mailerProfiles, 'Odmítnutý koncept se nesmí pokusit odeslat.');
        $this->assertStoredUnchanged();
    }

    public function testStaffCannotPointStoredImapSecretToAnotherServer(): void
    {
        $id = $this->profileId;
        $attack = ['imap_host' => 'attacker.example.test', 'imap_encryption' => 'none', 'imap_password' => ''];

        foreach ([
            ['PUT', "/api/settings/email-profiles/{$id}", $attack],
            ['POST', '/api/settings/email-profiles/test', ['id' => $id] + $attack],
            ['POST', '/api/settings/email-profiles/imap-test', ['id' => $id] + $attack],
            ['POST', "/api/settings/email-profiles/{$id}/imap-test", $attack],
            ['POST', '/api/settings/email-profiles/folders', ['id' => $id] + $attack],
            ['POST', "/api/settings/email-profiles/{$id}/folders", ['imap_port' => 143, 'imap_password' => '']],
        ] as [$method, $path, $body]) {
            $this->assertSecretRequired($this->request($method, $path, $body), 'imap_password', "{$method} {$path}");
        }

        self::assertSame([], $this->imapSettings, 'Odmítnutá IMAP sonda se nesmí připojit.');
        self::assertSame([], $this->mailerProfiles);
        $this->assertStoredUnchanged();
    }

    public function testWeakeningTlsRequiresThePasswordAgain(): void
    {
        $id = $this->profileId;
        foreach ([['smtp_verify_peer' => false], ['smtp_verify_peer_name' => false], ['smtp_allow_self_signed' => true]] as $change) {
            $this->assertSecretRequired($this->request('PUT', "/api/settings/email-profiles/{$id}", $this->uiPayload($change)), 'smtp_password');
            $this->assertSecretRequired($this->request('POST', '/api/settings/email-profiles/test', ['id' => $id] + $change), 'smtp_password');
        }
        $this->assertSecretRequired($this->request('PUT', "/api/settings/email-profiles/{$id}", ['imap_validate_cert' => false]), 'imap_password');
        $this->assertSecretRequired($this->request('POST', "/api/settings/email-profiles/{$id}/imap-test", ['imap_validate_cert' => false]), 'imap_password');
        $this->assertSecretRequired($this->request('POST', "/api/settings/email-profiles/{$id}/folders", ['imap_validate_cert' => false]), 'imap_password');

        self::assertSame([], $this->mailerProfiles);
        self::assertSame([], $this->imapSettings);
        $this->assertStoredUnchanged();

        $weakened = $this->request('PUT', "/api/settings/email-profiles/{$id}", $this->uiPayload([
            'smtp_verify_peer' => false,
            'smtp_password' => 'retyped-smtp-secret',
            'imap_validate_cert' => false,
            'imap_password' => 'retyped-imap-secret',
        ]));
        self::assertSame(200, $weakened->getStatusCode(), (string) $weakened->getBody());
        $stored = $this->repository()->findProfile($this->supplierId, $id, false, true);
        self::assertFalse($stored['smtp_verify_peer']);
        self::assertSame('retyped-smtp-secret', $stored['smtp_password']);
        self::assertSame('retyped-imap-secret', $stored['imap_password']);

        $hardened = $this->request('PUT', "/api/settings/email-profiles/{$id}", $this->uiPayload(['smtp_verify_peer' => true, 'imap_validate_cert' => true]));
        self::assertSame(200, $hardened->getStatusCode(), 'Zpřísnění TLS heslo znovu nevyžaduje: ' . (string) $hardened->getBody());
        self::assertSame('retyped-smtp-secret', $this->repository()->findProfile($this->supplierId, $id, false, true)['smtp_password']);
    }

    public function testChangingTheTargetWithNewPasswordWorks(): void
    {
        $id = $this->profileId;
        $draft = $this->request('POST', '/api/settings/email-profiles/test', [
            'id' => $id,
            'profile' => $this->uiPayload(['smtp_host' => 'smtp-new.example.test', 'smtp_password' => 'new-smtp-secret']),
        ]);
        self::assertSame(200, $draft->getStatusCode(), (string) $draft->getBody());
        self::assertCount(1, $this->mailerProfiles);
        self::assertSame('smtp-new.example.test', $this->mailerProfiles[0]['smtp_host']);
        self::assertSame('new-smtp-secret', $this->mailerProfiles[0]['smtp_password']);
        $logged = $this->db->pdo()->prepare(
            "SELECT payload FROM activity_log WHERE supplier_id = ? AND action = 'email.sent_profile_test' ORDER BY id DESC LIMIT 1"
        );
        $logged->execute([$this->supplierId]);
        $audit = json_decode((string) $logged->fetchColumn(), true);
        self::assertSame('smtp-new.example.test', $audit['smtp_host'] ?? null, 'Audit konceptu musí nést cílový host.');
        self::assertSame('imap-base.example.test', $audit['imap_host'] ?? null);

        $probe = $this->request('POST', "/api/settings/email-profiles/{$id}/imap-test", [
            'imap_host' => 'imap-new.example.test', 'imap_password' => 'new-imap-secret',
        ]);
        self::assertSame(200, $probe->getStatusCode(), (string) $probe->getBody());
        self::assertSame('imap-new.example.test', $this->imapSettings[0]['imap_host']);
        self::assertSame('new-imap-secret', $this->imapSettings[0]['imap_password']);

        $saved = $this->request('PUT', "/api/settings/email-profiles/{$id}", $this->uiPayload([
            'smtp_host' => 'smtp-new.example.test',
            'smtp_password' => 'new-smtp-secret',
            'imap_host' => 'imap-new.example.test',
            'imap_password' => 'new-imap-secret',
        ]));
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        $stored = $this->repository()->findProfile($this->supplierId, $id, false, true);
        self::assertSame('smtp-new.example.test', $stored['smtp_host']);
        self::assertSame('new-smtp-secret', $stored['smtp_password']);
        self::assertSame('imap-new.example.test', $stored['imap_host']);
        self::assertSame('new-imap-secret', $stored['imap_password']);
    }

    public function testUnchangedFormAndCanonicalTargetKeepStoredSecrets(): void
    {
        $id = $this->profileId;
        $renamed = $this->request('PUT', "/api/settings/email-profiles/{$id}", $this->uiPayload(['name' => '__TEST renamed']));
        self::assertSame(200, $renamed->getStatusCode(), (string) $renamed->getBody());

        $canonical = $this->request('PUT', "/api/settings/email-profiles/{$id}", $this->uiPayload([
            'smtp_host' => ' SMTP-Base.Example.TEST ',
            'smtp_port' => '587',
            'smtp_auth_type' => 'login',
            'imap_host' => 'IMAP-BASE.example.test',
            'imap_port' => '993',
        ]));
        self::assertSame(200, $canonical->getStatusCode(), (string) $canonical->getBody());
        $stored = $this->repository()->findProfile($this->supplierId, $id, false, true);
        self::assertSame('__TEST renamed', $stored['name']);
        self::assertSame('stored-smtp-secret', $stored['smtp_password']);
        self::assertSame('stored-imap-secret', $stored['imap_password']);

        $tested = $this->request('POST', '/api/settings/email-profiles/test', ['id' => $id, 'profile' => $this->uiPayload([])]);
        self::assertSame(200, $tested->getStatusCode(), (string) $tested->getBody());
        self::assertSame('stored-smtp-secret', $this->mailerProfiles[0]['smtp_password']);
    }

    public function testSwitchingToGlobalOrDisablingAuthDropsTheSecretWithoutPassword(): void
    {
        $id = $this->profileId;
        $noAuth = $this->request('PUT', "/api/settings/email-profiles/{$id}", $this->uiPayload([
            'smtp_host' => 'smtp-other.example.test',
            'smtp_auth_enabled' => false,
            'smtp_auth_type' => 'PLAIN',
            'smtp_username' => null,
            'smtp_password' => null,
        ]));
        self::assertSame(200, $noAuth->getStatusCode(), (string) $noAuth->getBody());
        $stored = $this->repository()->findProfile($this->supplierId, $id);
        self::assertFalse($stored['has_smtp_password']);
        self::assertSame('smtp-other.example.test', $stored['smtp_host']);

        $second = $this->repository()->createProfile($this->supplierId, [
            'name' => '__TEST secret global',
            'code' => 'secret-global-' . bin2hex(random_bytes(4)),
            'from_email' => 'secret-global@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp-base.example.test',
            'smtp_auth_enabled' => true,
            'smtp_username' => 'base-user',
            'smtp_password' => 'stored-smtp-secret',
            'imap_sent_enabled' => true,
            'imap_host' => 'imap-base.example.test',
            'imap_username' => 'base-imap-user',
            'imap_password' => 'stored-imap-secret',
            'is_default' => false,
        ]);
        $global = $this->request('PUT', "/api/settings/email-profiles/{$second}", $this->uiPayload([
            'transport_type' => 'global',
            'smtp_host' => null,
            'smtp_port' => null,
            'smtp_encryption' => 'tls',
            'smtp_auth_enabled' => false,
            'smtp_auth_type' => 'PLAIN',
            'smtp_username' => null,
            'smtp_password' => null,
            'smtp_timeout' => null,
            'imap_sent_enabled' => false,
            'imap_host' => null,
            'imap_port' => null,
            'imap_username' => null,
            'imap_password' => null,
            'imap_folder' => null,
        ], $second));
        self::assertSame(200, $global->getStatusCode(), (string) $global->getBody());
        $stored = $this->repository()->findProfile($this->supplierId, $second);
        self::assertSame('global', $stored['transport_type']);
        self::assertFalse($stored['has_smtp_password']);
        self::assertFalse($stored['has_imap_password']);
    }

    public function testSwitchingStoredImapPasswordToMicrosoft365StillWorks(): void
    {
        $id = $this->profileId;
        $changes = [
            'imap_auth_mode' => 'microsoft365',
            'imap_username' => 'shared@example.test',
            'imap_password' => null,
            'imap_oauth_tenant_id' => '11111111-1111-4111-8111-111111111111',
            'imap_oauth_client_id' => '22222222-2222-4222-8222-222222222222',
            'imap_oauth_client_secret' => 'synthetic-client-secret',
        ];
        $probe = $this->request('POST', "/api/settings/email-profiles/{$id}/imap-test", $changes);
        self::assertSame(200, $probe->getStatusCode(), (string) $probe->getBody());
        self::assertSame('outlook.office365.com', $this->imapSettings[0]['imap_host']);
        self::assertNull($this->imapSettings[0]['imap_password']);

        $saved = $this->request('PUT', "/api/settings/email-profiles/{$id}", $changes);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        $stored = $this->repository()->findProfile($this->supplierId, $id);
        self::assertSame('microsoft365', $stored['imap_auth_mode']);
        self::assertFalse($stored['has_imap_password']);
        self::assertTrue($stored['has_imap_oauth_client_secret']);
    }

    private function assertSecretRequired(ResponseInterface $response, string $field, string $context = ''): void
    {
        $body = (string) $response->getBody();
        self::assertSame(400, $response->getStatusCode(), $context . ' ' . $body);
        $error = $this->json($response)['error'] ?? [];
        self::assertSame('secret_required', $error['code'] ?? null, $context . ' ' . $body);
        self::assertSame($field, $error['field'] ?? null, $context . ' ' . $body);
    }

    private function assertStoredUnchanged(): void
    {
        $stored = $this->repository()->findProfile($this->supplierId, $this->profileId, false, true);
        self::assertSame('smtp-base.example.test', $stored['smtp_host']);
        self::assertSame('tls', $stored['smtp_encryption']);
        self::assertSame('LOGIN', $stored['smtp_auth_type']);
        self::assertTrue($stored['smtp_verify_peer']);
        self::assertSame('stored-smtp-secret', $stored['smtp_password']);
        self::assertSame('imap-base.example.test', $stored['imap_host']);
        self::assertTrue($stored['imap_validate_cert']);
        self::assertSame('stored-imap-secret', $stored['imap_password']);
    }

    /**
     * Tělo, které posílá formulář `EmailProfiles.vue` (celý profil, prázdné heslo = null).
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function uiPayload(array $overrides, ?int $profileId = null): array
    {
        $profile = $this->repository()->findProfile($this->supplierId, $profileId ?? $this->profileId);
        $payload = [];
        foreach ([
            'name', 'code', 'from_email', 'from_name', 'reply_to_email', 'reply_to_name', 'reply_to_enabled',
            'dkim_domain', 'dkim_selector', 'dkim_enabled', 'transport_type', 'smtp_host', 'smtp_port',
            'smtp_encryption', 'smtp_auth_enabled', 'smtp_auth_type', 'smtp_username', 'smtp_verify_peer',
            'smtp_verify_peer_name', 'smtp_allow_self_signed', 'smtp_timeout', 'smtp_keepalive', 'sendmail_command',
            'imap_sent_enabled', 'imap_host', 'imap_port', 'imap_encryption', 'imap_validate_cert', 'imap_username',
            'imap_auth_mode', 'imap_folder', 'imap_create_folder', 'imap_mark_seen', 'imap_timeout', 'imap_on_failure',
            'is_default', 'is_active',
        ] as $field) {
            $payload[$field] = $profile[$field] ?? null;
        }
        $payload['smtp_password'] = null;
        $payload['imap_password'] = null;
        $payload['imap_oauth_tenant_id'] = null;
        $payload['imap_oauth_client_id'] = null;
        $payload['imap_oauth_client_secret'] = null;

        return array_replace($payload, $overrides);
    }

    private function repository(): EmailProfileRepository
    {
        return $this->app->getContainer()->get(EmailProfileRepository::class);
    }

    /** @param array<string,mixed>|null $body */
    private function request(string $method, string $path, ?array $body = null): ResponseInterface
    {
        $cookieName = (string) $this->config->get('session.cookie_name', '__Host-myinvoice_session');
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withCookieParams([$cookieName => $this->session['token']])
            ->withHeader('Accept', 'application/json')
            ->withHeader('Origin', rtrim((string) $this->config->get('app.url', ''), '/'))
            ->withHeader('X-CSRF-Token', $this->session['csrf_token'])
            ->withHeader('X-Supplier-Id', (string) $this->supplierId);
        if ($body !== null) {
            $request = $request->withHeader('Content-Type', 'application/json')->withBody(
                (new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)),
            );
        }

        return $this->app->handle($request);
    }

    /** @return array<string,mixed> */
    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true);
        return is_array($decoded) ? $decoded : [];
    }
}
