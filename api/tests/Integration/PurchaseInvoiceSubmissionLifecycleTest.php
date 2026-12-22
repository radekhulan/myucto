<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Action\Portal\PortalPurchaseInvoiceSubmissionAction;
use MyInvoice\Action\PurchaseInvoice\PurchaseCloudSettingsAction;
use MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceSubmissionAction;
use MyInvoice\Action\PurchaseInvoice\PurchaseCloudMicrosoftBrokerAction;
use MyInvoice\Repository\DocumentRequestRepository;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Repository\PurchaseInvoiceSubmissionRepository;
use MyInvoice\Repository\PurchaseManagedIntakeRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Repository\OAuthSessionRepository;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\OAuth\OAuthClientFlow;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxAuthorization;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxClient;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxItem;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxJournal;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxMicrosoftBusiness;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxMicrosoftPicker;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxRemoteException;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSettingsService;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSettingsStore;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSource;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxWorker;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionUploadService;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionException;
use MyInvoice\Service\PurchaseInvoice\PurchaseManagedIntake;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;

#[Group('integration')]
#[AllowMockObjectsWithoutExpectations]
final class PurchaseInvoiceSubmissionLifecycleTest extends TestCase
{
    private PortalPurchaseInvoiceSubmissionAction $portalAction;
    private PurchaseInvoiceSubmissionAction $inboxAction;
    private PurchaseCloudSettingsAction $cloudAction;
    private Connection $db;
    private DocumentRequestRepository $repo;
    private DocumentRepository $documents;
    private PurchaseInvoiceRepository $purchaseRepo;
    private PurchaseInvoiceSubmissionRepository $submissions;
    private PurchaseInvoiceSubmissionUploadService $upload;
    private DocumentStorage $storage;

    private int $supplierA = 0;
    private int $supplierB = 0;
    private int $userId = 0;
    private int $currencyId = 0;
    private int $czId = 0;
    private bool $inTx = false;
    /** @var list<string> */
    private array $createdFiles = [];
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 3);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db           = $container->get(Connection::class);
            $this->repo          = $container->get(DocumentRequestRepository::class);
            $this->documents     = $container->get(DocumentRepository::class);
            $this->purchaseRepo  = $container->get(PurchaseInvoiceRepository::class);
            $this->submissions   = $container->get(PurchaseInvoiceSubmissionRepository::class);
            $this->upload        = $container->get(PurchaseInvoiceSubmissionUploadService::class);
            $this->storage       = $container->get(DocumentStorage::class);
            $this->portalAction = $container->get(PortalPurchaseInvoiceSubmissionAction::class);
            $this->inboxAction = $container->get(PurchaseInvoiceSubmissionAction::class);
            $this->cloudAction = $container->get(PurchaseCloudSettingsAction::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $baseSupplier = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code='CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->czId       = (int) ($pdo->query("SELECT id FROM countries WHERE iso2='CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($baseSupplier === 0 || $this->userId === 0 || $this->currencyId === 0 || $this->czId === 0) {
            $this->markTestSkipped('Chybí základní data v DB.');
        }
        if ($pdo->query("SHOW TABLES LIKE 'purchase_invoice_submissions'")->fetchColumn() === false) {
            $this->markTestSkipped('Chybí migrace purchase_invoice_submissions (1404).');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        $mk = static function (string $name) use ($pdo, $baseSupplier): int {
            $stmt = $pdo->prepare(
                'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                                       accounting_enabled, accounting_mode)
                 SELECT ?, "Testovací", "Praha", "11000", country_id, ?, default_currency_id, default_vat_rate_id,
                        1, "double_entry"
                   FROM supplier WHERE id = ?'
            );
            $stmt->execute([$name, strtolower(str_replace(' ', '', $name)) . '@example.com', $baseSupplier]);
            return (int) $pdo->lastInsertId();
        };
        $this->supplierA = $mk('DocReq Firma A');
        $this->supplierB = $mk('DocReq Firma B');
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
        foreach (array_unique($this->createdFiles) as $path) {
            if (is_file($path)) @unlink($path);
            @rmdir(dirname($path));
            @rmdir(dirname(dirname($path)));
        }
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) @unlink($path);
        }
    }

    public function testPortalCloudSettingsRequireSeparatePermissionAndEligibleCompany(): void
    {
        $path = PurchaseCloudSettingsAction::PORTAL_PATH;
        $request = $this->inboxRequest('GET', $path, 'client')->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        $factory = new ResponseFactory();
        self::assertSame(403, $this->cloudAction->get($request, $factory->createResponse())->getStatusCode());
        $role = new EffectiveRole(21, 'Client manager', 'client', true, [
            'documents.submit' => 2,
            'documents.cloud_settings' => 2,
        ]);
        $authorized = $request->withAttribute('auth.effective_role', $role)->withQueryParams(['all' => '1']);
        $response = $this->cloudAction->get($authorized, $factory->createResponse());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['google', 'sharepoint', 'onedrive'], array_keys(json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)));
        $localSetup = $authorized->withMethod('POST')->withUri($authorized->getUri()->withPath($path . '/microsoft'))
            ->withParsedBody(['command' => 'business_save_local', 'drive_id' => 'drive', 'folder' => 'folder']);
        self::assertSame(403, $this->cloudAction->microsoft($localSetup, $factory->createResponse())->getStatusCode());
        $staffPath = $authorized->withUri($authorized->getUri()->withPath('/api/purchase-invoice-submissions/cloud-settings'));
        self::assertSame(403, $this->cloudAction->get($staffPath, $factory->createResponse())->getStatusCode());
        $portalPath = $authorized->withUri($authorized->getUri()->withPath($path . '-other'));
        self::assertSame(403, $this->cloudAction->get($portalPath, $factory->createResponse())->getStatusCode());
        $bearer = $authorized->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer');
        self::assertSame(403, $this->cloudAction->get($bearer, $factory->createResponse())->getStatusCode());

        $pdo = $this->db->pdo();
        foreach (['accounting_mode = "tax_evidence"', 'accounting_enabled = 0, accounting_mode = "double_entry"'] as $update) {
            $pdo->prepare("UPDATE supplier SET $update WHERE id = ?")->execute([$this->supplierA]);
            $denied = $this->cloudAction->get($authorized, $factory->createResponse());
            self::assertSame(403, $denied->getStatusCode());
            self::assertStringContainsString('wrong_accounting_mode', (string) $denied->getBody());
        }
    }

    public function testCloudSettingsEncryptCredentialsAndEnableOnlyAfterFolderVerification(): void
    {
        $config = new Config(['app' => ['secret_encryption_key' => base64_encode(str_repeat('x', 32))]]);
        $crypto = new SecretEncryption($config);
        $store = new CloudInboxSettingsStore($this->db, $crypto);
        $journal = new CloudInboxJournal($this->db, $crypto);
        $flow = new OAuthClientFlow(new OAuthSessionRepository($this->db), $crypto, $this->db, $config);
        $mock = new MockHandler([
            new Response(200, [], '{"access_token":"synthetic-google-access-token","expires_in":3600}'),
            new Response(200, [], '{"id":"input","name":"Vstupní doklady","mimeType":"application/vnd.google-apps.folder","capabilities":{"canListChildren":true}}'),
            new Response(200, [], '{"files":[]}'),
        ]);
        $service = new CloudInboxSettingsService($store, $flow, $journal, new Client(['handler' => HandlerStack::create($mock)]));
        $saved = $service->save($this->supplierA, [
            'provider' => 'google', 'folder' => 'https://drive.google.com/drive/folders/input?resourcekey=synthetic-link-key',
            'credential' => '{"type":"authorized_user","client_id":"synthetic-client-id","client_secret":"synthetic-client-secret","refresh_token":"synthetic-refresh-token"}',
        ]);
        $revision = $saved['revision'];
        $connection = ['supplier_id' => $this->supplierA, 'provider' => 'google'];
        self::assertSame('input', $saved['config']['folder']);
        self::assertTrue($saved['credentials_saved']);
        self::assertFalse($saved['paused']);
        self::assertStringNotContainsString('synthetic-', json_encode($saved, JSON_THROW_ON_ERROR));
        self::assertStringStartsWith('enc:v2:', $store->find($this->supplierA)['credential_enc']);
        self::assertNull($service->get($this->supplierB)['config']);
        self::assertNotContains($connection, $store->enabledSources());

        try {
            $service->setEnabled($this->supplierA, $revision, true);
            self::fail('Unverified source enabled.');
        } catch (CloudInboxRemoteException $error) {
            self::assertSame('verification_required', $error->errorCode);
        }

        $verified = $service->verify($this->supplierA, $revision);
        self::assertNotNull($verified['verified_at']);
        self::assertSame('Vstupní doklady', $verified['folder_name']);
        self::assertNull($verified['archive_name']);
        self::assertSame('input', $verified['config']['folder']);
        $active = $service->setEnabled($this->supplierA, $revision, true);
        self::assertTrue($active['enabled']);
        self::assertContains($connection, $store->enabledSources());
        $stmt = $this->db->pdo()->prepare('UPDATE supplier SET accounting_enabled = ? WHERE id = ?');
        $stmt->execute([0, $this->supplierA]);
        self::assertNotContains($connection, $store->enabledSources());
        self::assertSame(['skipped' => 'wrong_accounting_mode'],
            $service->run($this->supplierA, new CloudInboxWorker($journal, $this->upload, $this->storage)));
        $stmt->execute([1, $this->supplierA]);
        $encrypted = $store->find($this->supplierA)['credential_enc'];
        $paused = $service->setEnabled($this->supplierA, $revision, false);
        self::assertSame(array_replace($active, ['enabled' => false, 'paused' => true]), $paused);
        self::assertSame($paused, $service->get($this->supplierA));
        self::assertSame($paused, $service->setEnabled($this->supplierA, $revision, false));
        self::assertSame($encrypted, $store->find($this->supplierA)['credential_enc']);
        self::assertNotContains($connection, $store->enabledSources());
        self::assertSame(['skipped' => 'source_disabled'],
            $service->run($this->supplierA, new CloudInboxWorker($journal, $this->upload, $this->storage)));
        self::assertSame($active, $service->setEnabled($this->supplierA, $revision, true));
        self::assertContains($connection, $store->enabledSources());

        $source = CloudInboxSource::fromConfig(['supplier_id' => $this->supplierA] + $active['config']);
        $item = new CloudInboxItem('remote-id', 'scan.pdf', 'first', null, 1024, '2026-11-01T00:00:00Z', 'input');
        $journal->record($source, $item, null, null);
        $changed = $service->save($this->supplierA, ['revision' => $revision, 'provider' => 'google', 'folder' => 'new-folder']);
        self::assertFalse($changed['enabled']);
        self::assertFalse($changed['paused']);
        self::assertNull($changed['verified_at']);
        self::assertTrue($changed['credentials_saved']);
        self::assertNotContains($connection, $store->enabledSources());
        try {
            $service->delete($this->supplierA, $revision);
            self::fail('A stale revision deleted the current settings.');
        } catch (CloudInboxRemoteException $error) {
            self::assertSame('settings_changed', $error->errorCode);
        }
        self::assertSame($changed, $service->get($this->supplierA));
        self::assertSame($service->get($this->supplierB), $service->delete($this->supplierA, $changed['revision']));
        self::assertNull($store->find($this->supplierA));
        self::assertNotEmpty($journal->knownItems($source, [$item]));
        self::assertCount(0, $mock);
    }

    public function testCloudSettingsSharePointRenewsRejectedTokenWhenVerifyingSavedArchive(): void
    {
        $config = new Config(['app' => ['secret_encryption_key' => base64_encode(str_repeat('x', 32))]]);
        $crypto = new SecretEncryption($config);
        $store = new CloudInboxSettingsStore($this->db, $crypto);
        $journal = new CloudInboxJournal($this->db, $crypto);
        $flow = new OAuthClientFlow(new OAuthSessionRepository($this->db), $crypto, $this->db, $config);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $request = openssl_csr_new(['commonName' => 'synthetic-sharepoint.invalid'], $key, ['digest_alg' => 'sha256']);
        self::assertNotFalse($request);
        $certificate = openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha256']);
        self::assertNotFalse($certificate);
        self::assertTrue(openssl_x509_export($certificate, $certificatePem));
        self::assertTrue(openssl_pkey_export($key, $privateKeyPem));

        $json = static fn (array $data): Response => new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
        $mock = new MockHandler([
            $json(['access_token' => 'synthetic-token-1']), new Response(401),
            $json(['access_token' => 'synthetic-token-2']), new Response(401),
            $json(['access_token' => 'synthetic-token-3']),
            $json(['id' => 'input', 'folder' => []]), $json(['id' => 'archive', 'folder' => []]), $json(['value' => []]),
            $json(['access_token' => 'synthetic-token-4']), new Response(403),
        ]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $service = new CloudInboxSettingsService($store, $flow, $journal, new Client(['handler' => $stack]));
        $saved = $service->save($this->supplierA, [
            'provider' => 'sharepoint', 'folder' => 'input', 'archive' => 'archive', 'drive_id' => 'drive',
            'library_url' => 'https://example-my.sharepoint.com/my?id=%2Fpersonal%2Ffinance%2FDocuments%2FImport&share=synthetic',
            'client_id' => '00000000-0000-4000-8000-000000000001', 'tenant_id' => '00000000-0000-4000-8000-000000000002',
            'certificate' => $certificatePem, 'private_key' => $privateKeyPem,
        ]);
        self::assertSame('https://example-my.sharepoint.com/personal/finance/Documents', $saved['config']['library_url']);
        self::assertNull($saved['verified_at']);
        $verified = $service->verify($this->supplierA, $saved['revision']);
        self::assertNotNull($verified['verified_at']);
        self::assertFalse($verified['enabled']);
        self::assertSame('archive', $store->find($this->supplierA, 'sharepoint')['resolved']['archive']);
        self::assertSame('Bearer synthetic-token-1', $history[1]['request']->getHeaderLine('Authorization'));
        self::assertSame('Bearer synthetic-token-2', $history[3]['request']->getHeaderLine('Authorization'));
        self::assertSame('Bearer synthetic-token-3', $history[5]['request']->getHeaderLine('Authorization'));
        self::assertCount(8, $history);

        try {
            $service->verify($this->supplierA, $saved['revision']);
            self::fail('Verification retried an explicit Graph permission denial.');
        } catch (CloudInboxRemoteException $error) {
            self::assertSame('remote_http_403', $error->errorCode);
        }
        self::assertCount(10, $history);
        self::assertCount(0, $mock);
    }

    public function testCloudSettingsOneDriveLoginIsBoundToTheInitiatingUserAndCompany(): void
    {
        $config = new Config(['app' => ['secret_encryption_key' => base64_encode(str_repeat('x', 32))]]);
        $crypto = new SecretEncryption($config);
        $store = new CloudInboxSettingsStore($this->db, $crypto);
        $journal = new CloudInboxJournal($this->db, $crypto);
        $flow = new OAuthClientFlow(new OAuthSessionRepository($this->db), $crypto, $this->db, $config);
        $json = static fn (array $data): Response => new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
        $mock = new MockHandler([
            $json(['device_code' => 'synthetic-device-code', 'user_code' => 'SYNTH-001',
                'verification_uri' => 'https://www.microsoft.com/link', 'expires_in' => 600, 'interval' => 1]),
            $json(['access_token' => 'synthetic-access-token', 'refresh_token' => 'synthetic-refresh-token', 'expires_in' => 3600]),
            $json(['id' => '0abc1234567890de', 'driveType' => 'personal']),
            $json(['id' => 'input', 'folder' => [], 'parentReference' => ['driveId' => '0ABC1234567890DE']]),
            $json(['id' => 'input', 'folder' => []]),
            $json(['value' => []]),
            $json(['device_code' => 'synthetic-second-code', 'user_code' => 'SYNTH-002',
                'verification_uri' => 'https://www.microsoft.com/link', 'expires_in' => 600, 'interval' => 1]),
        ]);
        $service = new CloudInboxSettingsService($store, $flow, $journal, new Client(['handler' => HandlerStack::create($mock)]));
        $folder = 'https://onedrive.live.com/my?id=%2Fpersonal%2F0abc1234567890de%2FDocuments%2FImport';
        $source = ['provider' => 'onedrive', 'folder' => $folder . '&viewid=synthetic',
            'client_id' => '00000000-0000-4000-8000-000000000001'];
        $saved = $service->save($this->supplierA, $source);
        self::assertSame($folder, $saved['config']['folder']);
        $revision = $saved['revision'];
        $otherRevision = $service->save($this->supplierB, $source)['revision'];
        $google = $service->save($this->supplierA, ['provider' => 'google', 'folder' => 'google-input']);
        $googleRevision = $google['revision'];
        $store->verified($this->supplierA, $googleRevision, $google['config'], null);
        $googleActive = $service->setEnabled($this->supplierA, $googleRevision, true);
        $login = $service->startPersonal($this->supplierA, $this->userId, $revision);
        self::assertSame('SYNTH-001', $login['user_code']);
        self::assertStringNotContainsString('synthetic-device-code', json_encode($login, JSON_THROW_ON_ERROR));

        foreach ([[$this->supplierA, $this->userId + 1, $revision], [$this->supplierB, $this->userId, $otherRevision]] as [$supplier, $user, $version]) {
            try {
                $service->pollPersonal($supplier, $user, $version, $login['session']);
                self::fail('Another user or company could poll the device code.');
            } catch (CloudInboxRemoteException $error) {
                self::assertSame('onedrive_login_expired', $error->errorCode);
            }
        }
        sleep(1);
        $result = $service->pollPersonal($this->supplierA, $this->userId, $revision, $login['session']);
        self::assertFalse($result['pending']);
        self::assertNotNull($result['settings']['verified_at']);
        self::assertTrue($result['settings']['credentials_saved']);
        self::assertStringNotContainsString('synthetic-refresh-token', json_encode($result, JSON_THROW_ON_ERROR));
        $resolved = $store->find($this->supplierA, 'onedrive')['resolved'];
        self::assertSame('0abc1234567890de', $resolved['drive_id']);
        self::assertSame('input', $resolved['folder']);
        self::assertNull($store->find($this->supplierB, 'onedrive')['resolved']);
        $oneDriveActive = $service->setEnabled($this->supplierA, $revision, true);
        $states = $service->getAll($this->supplierA);
        self::assertSame($googleActive, $states['google']);
        self::assertSame($oneDriveActive, $states['onedrive']);
        self::assertNull($states['sharepoint']['revision']);
        self::assertContains(['supplier_id' => $this->supplierA, 'provider' => 'google'], $store->enabledSources());
        self::assertContains(['supplier_id' => $this->supplierA, 'provider' => 'onedrive'], $store->enabledSources());
        self::assertTrue($service->setEnabled($this->supplierA, $googleRevision, false)['paused']);
        self::assertSame($oneDriveActive, $service->get($this->supplierA, 'onedrive'));
        self::assertSame($googleActive, $service->setEnabled($this->supplierA, $googleRevision, true));
        $pending = $service->startPersonal($this->supplierA, $this->userId, $revision);
        $sessions = new OAuthSessionRepository($this->db);
        self::assertNull($service->delete($this->supplierA, $googleRevision)['revision']);
        self::assertSame($oneDriveActive, $service->get($this->supplierA, 'onedrive'));
        self::assertSame('pending', $sessions->find($pending['session'])['status']);
        self::assertFalse($service->delete($this->supplierA, $revision)['credentials_saved']);
        self::assertNull($sessions->find($pending['session']));
        self::assertNull($sessions->find($login['session']));
        self::assertSame($otherRevision, $service->get($this->supplierB)['revision']);
        self::assertCount(0, $mock);
    }

    public function testSharedMicrosoftLoginUsesBundledClientIdWhenMissingOrEmpty(): void
    {
        $clientId = '6d15d48c-145e-467d-a34b-facc87a8f66c';
        $device = json_encode([
            'device_code' => 'synthetic-device', 'user_code' => 'SYNTH-101', 'interval' => 1, 'expires_in' => 600,
            'verification_uri' => 'https://www.microsoft.com/link',
        ], JSON_THROW_ON_ERROR);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], $device), new Response(200, [], $device)]));
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack]);

        foreach (['onedrive' => [], 'sharepoint' => ['client_id' => '']] as $provider => $microsoft) {
            $config = new Config([
                'app' => ['secret_encryption_key' => base64_encode(str_repeat('x', 32))],
                'purchase_invoice' => ['cloud_inbox' => ['microsoft' => $microsoft]],
            ]);
            $crypto = new SecretEncryption($config);
            $store = new CloudInboxSettingsStore($this->db, $crypto);
            $flow = new OAuthClientFlow(new OAuthSessionRepository($this->db), $crypto, $this->db, $config);
            $picker = new CloudInboxMicrosoftPicker($config, $flow, $store, $http);
            self::assertSame($clientId, $picker->clientId());
            $picker->start($this->supplierA, $this->userId, false, $provider);
        }

        foreach (['consumers', 'organizations'] as $index => $tenant) {
            $request = $history[$index]['request'];
            self::assertSame("/{$tenant}/oauth2/v2.0/devicecode", $request->getUri()->getPath());
            parse_str((string) $request->getBody(), $parameters);
            self::assertSame($clientId, $parameters['client_id']);
        }
    }

    public function testCloudSettingsManagedPersonalAndBusinessKeepTheirOwnFoldersAndCredentials(): void
    {
        $clientId = '00000000-0000-4000-8000-000000000001';
        $tenant = '00000000-0000-4000-8000-000000000002';
        $brokerUrl = 'https://broker.example.test' . CloudInboxMicrosoftBusiness::BROKER_PATH;
        $config = new Config(['app' => ['secret_encryption_key' => base64_encode(str_repeat('x', 32))],
            'purchase_invoice' => ['cloud_inbox' => ['microsoft' => [
                'client_id' => $clientId, 'broker_url' => $brokerUrl,
                'companies' => [$this->supplierA => ['tenant_id' => $tenant, 'token' => str_repeat('b', 64),
                    'drive_id' => 'business-drive', 'folder' => 'business-input', 'archive' => 'business-archive']],
            ]]]]);
        $crypto = new SecretEncryption($config);
        $store = new CloudInboxSettingsStore($this->db, $crypto);
        $flow = new OAuthClientFlow(new OAuthSessionRepository($this->db), $crypto, $this->db, $config);
        $existing = ['provider' => 'onedrive', 'client_id' => $clientId, 'drive_id' => 'personal', 'folder' => 'input', 'archive' => ''];
        $previous = str_repeat('a', 32);
        $oldCredentials = $store->encrypt($this->supplierA, $previous, ['refresh_token' => 'previous-personal-refresh']);
        $store->replace($this->supplierA, $previous, $existing, $oldCredentials, null, resolved: $existing);
        $store->enable($this->supplierA, $previous, true);
        $priorSource = CloudInboxSource::fromConfig(['supplier_id' => $this->supplierA] + $existing);

        $json = static fn (array $data): Response => new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
        $broker = new MockHandler([
            $json(['id' => 'business-input', 'name' => 'Import', 'folder' => []]),
            $json(['id' => 'business-archive', 'name' => 'Importováno', 'folder' => []]), $json(['value' => []]),
        ]);
        $personalBefore = $store->find($this->supplierA, 'onedrive');
        $settings = new CloudInboxSettingsService($store, $flow, new CloudInboxJournal($this->db, $crypto),
            new Client(['handler' => HandlerStack::create($broker)]), new CloudInboxMicrosoftBusiness($config));
        $businessState = $settings->saveManagedBusiness($this->supplierA, null, true, null);
        self::assertSame('business-input', $businessState['config']['folder']);
        self::assertSame('business-archive', $businessState['config']['archive']);
        self::assertSame('Import', $businessState['folder_name']);
        self::assertSame($personalBefore, $store->find($this->supplierA, 'onedrive'));
        $settings->setEnabled($this->supplierA, $businessState['revision'], true);
        $businessBefore = $store->find($this->supplierA, 'sharepoint');
        self::assertSame([], $store->credentials($businessBefore));
        self::assertCount(0, $broker);

        $mock = new MockHandler([
            $json(['device_code' => 'synthetic-device', 'user_code' => 'SYNTH-101', 'interval' => 1, 'expires_in' => 600,
                'verification_uri' => 'https://www.microsoft.com/link']),
            $json(['access_token' => 'synthetic-access', 'refresh_token' => 'synthetic-refresh', 'expires_in' => 3600]),
            $json(['id' => 'personal', 'driveType' => 'personal']),
            $json(['value' => [['id' => 'input', 'name' => 'Import', 'folder' => []], ['id' => 'file', 'name' => 'scan.pdf'],
                ['id' => 'remote', 'name' => 'Remote', 'folder' => [], 'remoteItem' => []]]]),
            $json(['id' => 'input', 'name' => 'Import', 'folder' => []]), $json(['value' => []]),
            $json(['access_token' => 'synthetic-read-access', 'refresh_token' => 'synthetic-refresh', 'expires_in' => 3600]),
        ]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack]);
        $picker = new CloudInboxMicrosoftPicker($config, $flow, $store, $http);

        $login = $picker->start($this->supplierA, $this->userId, false);
        parse_str((string) $history[0]['request']->getBody(), $deviceQuery);
        self::assertSame($clientId, $deviceQuery['client_id']);
        self::assertSame('offline_access Files.Read', $deviceQuery['scope']);
        self::assertTrue((bool) $store->find($this->supplierA, 'onedrive')['enabled']);
        sleep(1);
        self::assertSame(['pending' => false], $picker->poll($this->supplierA, $this->userId, $login['session']));
        self::assertSame(['folders' => [['id' => 'input', 'name' => 'Import']], 'next' => null],
            $picker->folders($this->supplierA, $this->userId, $login['session'], null, null));
        self::assertSame($previous, $store->find($this->supplierA, 'onedrive')['revision']);
        $picker->save($this->supplierA, $this->userId, $login['session'], 'input', '', null);
        self::assertSame($businessBefore, $store->find($this->supplierA, 'sharepoint'));
        $row = $store->find($this->supplierA, 'onedrive');
        self::assertTrue($row['config']['microsoft_managed']);
        self::assertSame('Import', $row['resolved']['folder_name']);
        self::assertNull($row['resolved']['archive_name']);
        self::assertNotNull($row['verified_at']);
        self::assertFalse((bool) $row['enabled']);
        $source = CloudInboxSource::fromConfig(['supplier_id' => $this->supplierA] + $row['resolved']);
        self::assertSame($priorSource->key, $source->key);
        self::assertStringStartsWith('enc:v2:', $row['credential_enc']);
        $auth = new CloudInboxAuthorization($http, new CloudInboxJournal($this->db, $crypto));
        self::assertSame('synthetic-read-access', $auth->accessToken($source, $store->credentials($row)));
        parse_str((string) $history[6]['request']->getBody(), $refresh);
        self::assertSame('offline_access Files.Read', $refresh['scope']);
        self::assertNull($flow->open($login['session'], $this->supplierA, $this->userId, 'purchase_cloud_inbox', 'onedrive', $this->supplierA));
        self::assertCount(0, $mock);
    }

    public function testCloudSettingsWorkLoginUsesDelegatedSharePointAccessAndCannotBeOpenedAsPersonal(): void
    {
        $clientId = '00000000-0000-4000-8000-000000000001';
        $config = new Config(['app' => ['secret_encryption_key' => base64_encode(str_repeat('x', 32))],
            'purchase_invoice' => ['cloud_inbox' => ['microsoft' => ['client_id' => $clientId]]]]);
        $crypto = new SecretEncryption($config);
        $store = new CloudInboxSettingsStore($this->db, $crypto);
        $flow = new OAuthClientFlow(new OAuthSessionRepository($this->db), $crypto, $this->db, $config);
        $personal = ['provider' => 'onedrive', 'client_id' => $clientId, 'drive_id' => 'personal', 'folder' => 'personal-input'];
        $store->replace($this->supplierA, str_repeat('a', 32), $personal, null, null, resolved: $personal);
        $personalBefore = $store->find($this->supplierA, 'onedrive');

        $json = static fn (array $data): Response => new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
        $folder = ['id' => 'work-input', 'name' => 'Import', 'folder' => []];
        $site = 'corp.sharepoint.com,00000000-0000-4000-8000-000000000005,00000000-0000-4000-8000-000000000006';
        $mock = new MockHandler([
            $json(['device_code' => 'work-device', 'user_code' => 'WORK-001', 'interval' => 1, 'expires_in' => 600,
                'verification_uri' => 'https://login.microsoft.com/device']),
            $json(['access_token' => 'work-access', 'refresh_token' => 'work-refresh', 'expires_in' => 3600]),
            $json(['value' => [['id' => $site, 'displayName' => 'Finance']]]),
            $json(['value' => [['id' => 'work-library', 'name' => 'Doklady', 'driveType' => 'documentLibrary']]]),
            $json(['id' => 'work-library', 'driveType' => 'documentLibrary']),
            $json(['value' => [$folder]]), $json($folder), $json(['value' => []]),
            $json(['access_token' => 'work-renewed', 'refresh_token' => 'work-refresh', 'expires_in' => 3600]),
        ]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack]);
        $picker = new CloudInboxMicrosoftPicker($config, $flow, $store, $http);
        $login = $picker->start($this->supplierA, $this->userId, false, 'sharepoint', discover: true);
        self::assertNull($flow->open($login['session'], $this->supplierA, $this->userId, 'purchase_cloud_inbox', 'onedrive', $this->supplierA));
        parse_str((string) $history[0]['request']->getBody(), $requested);
        self::assertSame('offline_access Files.Read.All Sites.Read.All', $requested['scope']);
        self::assertSame('/organizations/oauth2/v2.0/devicecode', $history[0]['request']->getUri()->getPath());
        sleep(1);
        self::assertSame(['pending' => false, 'choose_library' => true], $picker->poll($this->supplierA, $this->userId, $login['session'], 'sharepoint'));
        self::assertSame(['items' => [['id' => $site, 'name' => 'Finance']], 'next' => null],
            $picker->workLocations($this->supplierA, $this->userId, $login['session'], null, 'Finance', null));
        self::assertSame(['items' => [['id' => 'work-library', 'name' => 'Doklady']], 'next' => null],
            $picker->workLocations($this->supplierA, $this->userId, $login['session'], $site, null, null));
        $picker->chooseWorkLibrary($this->supplierA, $this->userId, $login['session'], 'work-library');
        self::assertSame('/v1.0/drives/work-library', $history[4]['request']->getUri()->getPath());
        self::assertSame(['folders' => [['id' => 'work-input', 'name' => 'Import']], 'next' => null],
            $picker->folders($this->supplierA, $this->userId, $login['session'], null, null, 'sharepoint'));
        $picker->save($this->supplierA, $this->userId, $login['session'], 'work-input', '', null, 'sharepoint');
        self::assertSame($personalBefore, $store->find($this->supplierA, 'onedrive'));
        $row = $store->find($this->supplierA, 'sharepoint');
        self::assertSame('Import', $row['resolved']['folder_name']);
        $source = CloudInboxSource::fromConfig(['supplier_id' => $this->supplierA] + $row['resolved']);
        self::assertTrue($source->workLibrary);
        $auth = new CloudInboxAuthorization($http, new CloudInboxJournal($this->db, $crypto));
        self::assertSame('work-renewed', $auth->accessToken($source, $store->credentials($row)));
        self::assertSame('/organizations/oauth2/v2.0/token', $history[8]['request']->getUri()->getPath());
        parse_str((string) $history[8]['request']->getBody(), $refreshRequest);
        self::assertSame('offline_access Files.Read.All', $refreshRequest['scope']);
        self::assertCount(0, $mock);
    }

    public function testCloudSettingsCentralMicrosoftRestrictsDownloadMoveAndConsentToProvisionedConnection(): void
    {
        $bearer = str_repeat('b', 64);
        $unmappedBearer = str_repeat('d', 64);
        $tenant = '00000000-0000-4000-8000-000000000002';
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'broker.example.test'], $key);
        $certificate = openssl_csr_sign($csr, null, $key, 1);
        $keyPath = tempnam(sys_get_temp_dir(), 'cloud-broker-key');
        $certPath = tempnam(sys_get_temp_dir(), 'cloud-broker-cert');
        array_push($this->temporaryFiles, $keyPath, $certPath);
        self::assertTrue(openssl_pkey_export_to_file($key, $keyPath));
        self::assertTrue(openssl_x509_export_to_file($certificate, $certPath));
        $config = new Config(['app' => ['url' => 'https://broker.example.test', 'secret_encryption_key' => base64_encode(str_repeat('x', 32))],
            'purchase_invoice' => ['cloud_inbox' => ['microsoft' => [
                'client_id' => '00000000-0000-4000-8000-000000000001', 'private_key_file' => $keyPath, 'certificate_file' => $certPath,
                'broker_connections' => [
                    hash('sha256', $bearer) => ['tenant_id' => $tenant, 'drive_id' => 'drive', 'folder' => 'input', 'archive' => 'archive'],
                    hash('sha256', $unmappedBearer) => ['tenant_id' => $tenant],
                ],
            ]]]]);
        $json = static fn (array $data): Response => new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
        $metadata = ['id' => 'file', 'name' => 'test.pdf', 'file' => [], 'eTag' => '"revision"', 'parentReference' => ['id' => 'input']];
        $token = static fn (): Response => $json(['access_token' => 'synthetic-graph-token']);
        $mock = new MockHandler([
            $token(), $json(array_replace($metadata, ['parentReference' => ['id' => 'other-company']])),
            $token(), $json($metadata), new Response(302, ['Location' => 'https://example.sharepoint.com/download']),
            $token(), $json($metadata),
            $token(), $json($metadata), $json(array_replace($metadata, ['parentReference' => ['id' => 'archive']])),
        ]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $business = new CloudInboxMicrosoftBusiness($config);
        $broker = new PurchaseCloudMicrosoftBrokerAction($business, new CloudInboxJournal($this->db, new SecretEncryption($config)),
            new Client(['handler' => $stack]));
        $post = static function (array $packet, string $secret = '') use ($broker, $bearer): \Psr\Http\Message\ResponseInterface {
            $request = (new ServerRequestFactory())->createServerRequest('POST', CloudInboxMicrosoftBusiness::BROKER_PATH)
                ->withHeader(CloudInboxMicrosoftBusiness::TOKEN_HEADER, $secret === '' ? $bearer : $secret)->withParsedBody($packet);
            return $broker($request, (new ResponseFactory())->createResponse());
        };
        self::assertSame(403, $post(['method' => 'CONSENT'], str_repeat('c', 64))->getStatusCode());
        self::assertSame(200, $post(['method' => 'CONSENT'], $unmappedBearer)->getStatusCode());
        self::assertSame(403, $post(['method' => 'GET', 'path' => '/v1.0/drives/drive/items/input/children'], $unmappedBearer)->getStatusCode());
        $link = json_decode((string) $post(['method' => 'CONSENT'])->getBody(), true, flags: JSON_THROW_ON_ERROR)['url'];
        parse_str((string) parse_url($link, PHP_URL_QUERY), $consent);
        self::assertSame('https://broker.example.test' . CloudInboxMicrosoftBusiness::CALLBACK_PATH, $consent['redirect_uri']);
        $accepted = ['state' => $consent['state'], 'tenant' => $tenant, 'admin_consent' => 'True'];
        self::assertTrue($business->validConsentReturn($accepted));
        self::assertFalse($business->validConsentReturn(array_replace($accepted, ['tenant' => str_repeat('x', 36)])));
        $callback = static function (array $query) use ($broker): \Psr\Http\Message\ResponseInterface {
            $request = (new ServerRequestFactory())->createServerRequest('GET', CloudInboxMicrosoftBusiness::CALLBACK_PATH)
                ->withQueryParams($query);

            return $broker->consentReturn($request, (new ResponseFactory())->createResponse());
        };
        self::assertSame(200, $callback($accepted)->getStatusCode());
        $inboxLink = json_decode((string) $post(['method' => 'CONSENT', 'return_to_inbox' => true])->getBody(),
            true, flags: JSON_THROW_ON_ERROR)['url'];
        parse_str((string) parse_url($inboxLink, PHP_URL_QUERY), $inboxConsent);
        $inboxAccepted = array_replace($accepted, ['state' => $inboxConsent['state'], 'return_to_inbox' => 'https://other.example']);
        $returned = $callback($inboxAccepted);
        self::assertSame(303, $returned->getStatusCode());
        self::assertSame('/purchase-invoices/incoming?tab=cloud&microsoft=business', $returned->getHeaderLine('Location'));
        self::assertSame('no-referrer', $returned->getHeaderLine('Referrer-Policy'));
        $invalid = $callback(array_replace($inboxAccepted, ['tenant' => str_repeat('x', 36)]));
        self::assertSame(400, $invalid->getStatusCode());
        self::assertSame('', $invalid->getHeaderLine('Location'));
        $redirect = 'https://myucto.cz/oauth/microsoft/callback';
        $relayed = new CloudInboxMicrosoftBusiness(new Config([
            'app' => ['url' => 'https://broker.example.test', 'secret_encryption_key' => base64_encode(str_repeat('x', 32))],
            'purchase_invoice' => ['cloud_inbox' => ['microsoft' => ['consent_redirect_uri' => $redirect]]],
        ]));
        $relayedLink = $relayed->consentUrl($tenant, $business->central($bearer)->clientId);
        parse_str((string) parse_url($relayedLink, PHP_URL_QUERY), $relayedConsent);
        self::assertSame($redirect, $relayedConsent['redirect_uri']);
        self::assertStringEndsWith('.broker.example.test', $relayedConsent['state']);
        $relayedState = substr($relayedConsent['state'], 0, -strlen('.broker.example.test'));
        self::assertTrue($relayed->validConsentReturn(array_replace($accepted, ['state' => $relayedState])));
        self::assertFalse($relayed->validConsentReturn(array_replace($accepted, ['state' => $relayedConsent['state']])));
        self::assertSame(403, $post(['method' => 'GET', 'path' => '/v1.0/drives/other/items/input/children'])->getStatusCode());
        $file = '/v1.0/drives/drive/items/file';
        self::assertSame(404, $post(['method' => 'GET', 'path' => $file . '/content'])->getStatusCode());
        self::assertSame('https://example.sharepoint.com/download',
            $post(['method' => 'GET', 'path' => $file . '/content'])->getHeaderLine('Location'));
        self::assertSame(403, $post(['method' => 'PATCH', 'path' => $file, 'if_match' => '"revision"', 'target' => 'elsewhere'])->getStatusCode());
        self::assertSame(200, $post(['method' => 'PATCH', 'path' => $file, 'if_match' => '"revision"', 'target' => 'archive'])->getStatusCode());
        self::assertSame('PATCH', $history[count($history) - 1]['request']->getMethod());
        self::assertCount(0, $mock);

        $localConfig = new Config([
            'app' => ['url' => 'https://broker.example.test', 'secret_encryption_key' => base64_encode(str_repeat('x', 32))],
            'purchase_invoice' => ['cloud_inbox' => ['microsoft' => [
                'client_id' => $business->central($bearer)->clientId, 'private_key_file' => $keyPath, 'certificate_file' => $certPath,
                'broker_url' => 'https://broker.example.test' . CloudInboxMicrosoftBusiness::BROKER_PATH,
                'companies' => [$this->supplierA => ['tenant_id' => $tenant, 'token' => $unmappedBearer]],
                'broker_connections' => [hash('sha256', $unmappedBearer) => ['tenant_id' => $tenant, 'local_supplier_id' => $this->supplierA]],
            ]]],
        ]);
        $crypto = new SecretEncryption($localConfig);
        $store = new CloudInboxSettingsStore($this->db, $crypto);
        $localBusiness = new CloudInboxMicrosoftBusiness($localConfig, $store);
        $localGraph = new MockHandler([
            $token(), new Response(403),
            $token(), $json(['id' => 'local-input', 'name' => 'Firemní vstup', 'folder' => []]), $json(['value' => []]),
        ]);
        $service = new CloudInboxSettingsService($store,
            new OAuthClientFlow(new OAuthSessionRepository($this->db), $crypto, $this->db, $localConfig),
            new CloudInboxJournal($this->db, $crypto), new Client(['handler' => HandlerStack::create($localGraph)]), $localBusiness);
        self::assertTrue($service->managedBusiness($this->supplierA, true)['local_folder_setup']);
        self::assertFalse($service->managedBusiness($this->supplierA)['local_folder_setup']);
        self::assertNull($localBusiness->central($unmappedBearer));
        $folders = ['drive_id' => 'local-drive', 'folder' => 'local-input', 'archive' => ''];
        try {
            $service->saveManagedBusiness($this->supplierA, null, false, null, $folders);
            self::fail('Složka odmítnutá Microsoftem nesmí být přiřazena.');
        } catch (CloudInboxRemoteException $exception) {
            self::assertSame('remote_http_403', $exception->errorCode);
        }
        self::assertNull($localBusiness->central($unmappedBearer));
        self::assertSame('Firemní vstup', $service->saveManagedBusiness($this->supplierA, null, false, null, $folders)['folder_name']);
        self::assertSame('local-drive', $localBusiness->central($unmappedBearer)->driveId);
        self::assertSame('local-input', $localBusiness->local($this->supplierA)['folder']);
        self::assertNull($localBusiness->local($this->supplierB));
        self::assertCount(0, $localGraph);
    }

    public function testCloudArchiveFailureRetriesOnlyTheMove(): void
    {
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => $this->supplierA, 'provider' => 'google',
            'folder' => 'https://drive.google.com/drive/folders/input', 'archive' => 'archive',
        ]);
        $bytes = "%PDF-1.4\n% synthetic cloud " . bin2hex(random_bytes(8));
        $file = [
            'id' => 'remote-id', 'name' => 'scan.pdf', 'size' => strlen($bytes),
            'headRevisionId' => 'first', 'sha256Checksum' => hash('sha256', $bytes), 'parents' => ['input'],
        ];
        $input = ['id' => 'input', 'driveId' => 'shared', 'mimeType' => 'application/vnd.google-apps.folder',
            'capabilities' => ['canListChildren' => true, 'canMoveChildrenWithinDrive' => true]];
        $archive = array_replace($input, ['id' => 'archive', 'capabilities' => ['canAddChildren' => true]]);
        $archived = array_replace($file, ['parents' => ['archive']]);
        $meta = static fn (array $data): Response => new Response(200, ['ETag' => '"original"'], json_encode($data, JSON_THROW_ON_ERROR));
        $mock = new MockHandler([
            $meta($input), $meta(['files' => [$file]]), new Response(200, [], $bytes), $meta($file),
            $meta($input), $meta($input), $meta($archive), $meta($file), new Response(403), $meta(['files' => [$file]]),
            $meta($input), $meta($input), $meta($archive), $meta($file), $meta($archived), $meta(['files' => []]),
        ]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new CloudInboxClient(new Client(['handler' => $stack]), $source, 'synthetic-token');
        $journal = new CloudInboxJournal($this->db, Bootstrap::buildContainer()->get(SecretEncryption::class));
        $worker = new CloudInboxWorker($journal, $this->upload, $this->storage);

        self::assertSame(1, $worker->run($source, $client)['received']);
        $row = $this->submissions->findByHash($this->supplierA, hash('sha256', $bytes));
        self::assertNotNull($row);
        $this->trackSubmissionFile($row);
        self::assertSame('cloud', $row['submitted_via']);
        self::assertSame([], $journal->readyToArchive($source));
        self::assertNull($this->submissions->findByHash($this->supplierB, hash('sha256', $bytes)));

        $invoiceId = $this->createPurchaseInvoiceDraft($this->supplierA, 'CLOUD-ARCHIVE-TEST');
        self::assertTrue($this->submissions->claimForManual($row['id'], $this->supplierA));
        self::assertTrue($this->submissions->complete($row['id'], $this->supplierA, $invoiceId, $this->userId, 'manual'));
        $failed = $worker->run($source, $client);
        self::assertSame(['remote_http_403'], $failed['errors']);
        self::assertSame(0, $failed['received']);
        self::assertSame(0, $failed['duplicates']);
        self::assertCount(1, $journal->readyToArchive($source));

        $retried = $worker->run($source, $client);
        self::assertSame(1, $retried['archived']);
        self::assertSame(0, $retried['received']);
        self::assertSame([], $journal->readyToArchive($source));
        self::assertSame(1, $this->submissions->paginate($this->supplierA, null, 10, 0, 'cloud')['total']);
        $downloads = array_filter($history, static fn (array $entry): bool => str_contains($entry['request']->getUri()->getQuery(), 'alt=media'));
        $moves = array_values(array_filter($history, static fn (array $entry): bool => $entry['request']->getMethod() === 'PATCH'));
        self::assertCount(1, $downloads);
        self::assertCount(2, $moves);
        self::assertSame('"original"', $moves[1]['request']->getHeaderLine('If-Match'));
        self::assertCount(0, $mock);
    }

    public function testCloudArchiveWaitsForEveryPartOfSplitPdf(): void
    {
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => $this->supplierA, 'provider' => 'google', 'folder' => 'input', 'archive' => 'archive',
        ]);
        $item = new CloudInboxItem('cloud-pdf', 'scans.pdf', 'revision', null, 1, '', 'input');
        $parent = $this->submission('cloud');
        $first = $this->submission('cloud');
        $second = $this->submission('cloud');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE purchase_invoice_submissions SET status = 'processed', extraction_source = 'pdf_split'
            WHERE supplier_id = ? AND id = ?")->execute([$this->supplierA, $parent['id']]);
        $setPart = $pdo->prepare('UPDATE purchase_invoice_submissions SET split_parent_id = ?, split_page_range = ?
            WHERE supplier_id = ? AND id = ?');
        $setPart->execute([$parent['id'], '1', $this->supplierA, $first['id']]);
        $setPart->execute([$parent['id'], '2', $this->supplierA, $second['id']]);

        $journal = new CloudInboxJournal($this->db, Bootstrap::buildContainer()->get(SecretEncryption::class));
        $journal->record($source, $item, $parent['id'], null);
        $invoiceA = $this->createPurchaseInvoiceDraft($this->supplierA, 'CLOUD-SPLIT-FIRST');
        self::assertTrue($this->submissions->claimForManual($first['id'], $this->supplierA));
        self::assertTrue($this->submissions->complete($first['id'], $this->supplierA, $invoiceA, $this->userId, 'manual'));
        self::assertSame([], $journal->readyToArchive($source));

        $invoiceB = $this->createPurchaseInvoiceDraft($this->supplierA, 'CLOUD-SPLIT-SECOND');
        self::assertTrue($this->submissions->claimForManual($second['id'], $this->supplierA));
        self::assertTrue($this->submissions->complete($second['id'], $this->supplierA, $invoiceB, $this->userId, 'manual'));
        self::assertSame(['cloud-pdf'], array_column($journal->readyToArchive($source), 'item_id'));
    }

    public function testStaffRejectionRequiresReasonAndCanRejectReturnedDocument(): void
    {
        $row = $this->submission('staff');
        $request = $this->inboxRequest('POST', '/reject')->withParsedBody(['reason' => '   ']);
        $response = $this->inboxAction->reject($request, (new ResponseFactory())->createResponse(), ['id' => $row['id']]);
        self::assertSame(400, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('submitted', $this->submissions->find($row['id'], $this->supplierA)['status']);
        self::assertTrue($this->submissions->needsInformation($row['id'], $this->supplierA, 'Doplňte originál.'));
        $response = $this->inboxAction->reject($request->withParsedBody(['reason' => '  Není účetním dokladem.  ']), (new ResponseFactory())->createResponse(), ['id' => $row['id']]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $rejected = $this->submissions->find($row['id'], $this->supplierA);
        self::assertSame('rejected', $rejected['status']);
        self::assertSame('Není účetním dokladem.', $rejected['status_reason']);
        self::assertNull($this->documentDeletedAt($row['document_id']));
        self::assertFileExists($this->createdFiles[0]);
        self::assertNull($rejected['purchase_invoice_id']);
        $response = $this->portalAction->list($this->clientRequest('GET'), (new ResponseFactory())->createResponse());
        $items = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['items'];
        self::assertSame('Není účetním dokladem.', $items[0]['status_reason']);
    }

    public function testClientCanDeleteOnlyOwnPendingDocumentAndReopensRequest(): void
    {
        $row = $this->submission();
        $requestId = $this->repo->create($this->supplierA, ['description' => 'Synthetic missing document'], $this->userId);
        self::assertTrue($this->repo->markSubmitted($requestId, $this->supplierA, $row['id']));
        $list = $this->portalAction->list($this->clientRequest('GET'), (new ResponseFactory())->createResponse());
        $items = json_decode((string) $list->getBody(), true, flags: JSON_THROW_ON_ERROR)['items'];
        self::assertTrue($items[0]['can_delete']);
        $response = $this->portalAction->delete($this->clientRequest('DELETE'), (new ResponseFactory())->createResponse(), ['id' => $row['id']]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertNull($this->submissions->find($row['id'], $this->supplierA));
        self::assertNotNull($this->documentDeletedAt($row['document_id']));
        self::assertFileExists($this->createdFiles[0]);
        $request = $this->repo->find($requestId, $this->supplierA);
        self::assertSame('requested', $request['status']);
        self::assertNull($request['submission_id']);
        $audit = $this->db->pdo()->prepare("SELECT COUNT(*) FROM activity_log WHERE supplier_id = ? AND entity_type = 'purchase_invoice_submission' AND entity_id = ? AND action = 'purchase_invoice_submission.deleted'");
        $audit->execute([$this->supplierA, $row['id']]);
        self::assertSame(1, (int) $audit->fetchColumn());
    }

    public function testDeleteOwnershipTenantAndPermissionsFailClosed(): void
    {
        $row = $this->submission();
        $this->db->pdo()->prepare("INSERT INTO users (email, password_hash, name, locale, is_active) VALUES (?, 'disabled-test-password', 'Synthetic other submitter', 'cs', 1)")->execute(['submission-other-' . bin2hex(random_bytes(8)) . '@example.invalid']);
        $otherId = (int) $this->db->pdo()->lastInsertId();
        $foreign = $this->clientRequest('DELETE')->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $otherId, 'role' => 'client']);
        self::assertSame(404, $this->portalAction->delete($foreign, (new ResponseFactory())->createResponse(), ['id' => $row['id']])->getStatusCode());
        $foreignList = $this->portalAction->list($foreign, (new ResponseFactory())->createResponse());
        $items = json_decode((string) $foreignList->getBody(), true, flags: JSON_THROW_ON_ERROR)['items'];
        self::assertFalse($items[0]['can_delete']);
        $tenant = $this->clientRequest('DELETE')->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierB);
        self::assertSame(404, $this->portalAction->delete($tenant, (new ResponseFactory())->createResponse(), ['id' => $row['id']])->getStatusCode());
        $readOnly = $this->clientRequest('DELETE')->withAttribute('auth.effective_role', new EffectiveRole(1, 'client', 'client', true, ['documents.submit' => AccessLevel::READ->value], 'client'));
        self::assertSame(403, $this->portalAction->delete($readOnly, (new ResponseFactory())->createResponse(), ['id' => $row['id']])->getStatusCode());
        // Interní role předává jen s právem `documents.submit` na zápis; účetní fronta ho nenahradí.
        foreach ([['documents.submit' => AccessLevel::READ->value], ['documents.inbox' => AccessLevel::WRITE->value]] as $permissions) {
            $staff = $this->clientRequest('DELETE')->withAttribute('auth.effective_role', new EffectiveRole(1, 'staff', 'staff', true, $permissions, 'accountant'));
            self::assertSame(403, $this->portalAction->delete($staff, (new ResponseFactory())->createResponse(), ['id' => $row['id']])->getStatusCode());
        }
        self::assertNull($this->documentDeletedAt($row['document_id']));
        $superadmin = $foreign->withAttribute('auth.effective_role', new EffectiveRole(1, 'superadmin', 'superadmin', true, [], 'superadmin'));
        self::assertSame(200, $this->portalAction->delete($superadmin, (new ResponseFactory())->createResponse(), ['id' => $row['id']])->getStatusCode());
    }

    public function testDeleteGuardsProcessingHistoryAndFinancialLink(): void
    {
        foreach (['processing', 'processed', 'started', 'running', 'invoice'] as $state) {
            $row = $this->submission();
            $stmt = $this->db->pdo()->prepare('UPDATE purchase_invoice_submissions SET status = ?, processing_started_at = ?, extraction_status = ?, purchase_invoice_id = ? WHERE id = ?');
            $stmt->execute([in_array($state, ['started', 'running', 'invoice'], true) ? 'submitted' : $state, $state === 'started' ? '2099-01-01 00:00:00' : null, $state === 'running' ? 'running' : 'not_started', $state === 'invoice' ? $this->createPurchaseInvoiceDraft($this->supplierA, 'SYNTHETIC-GUARD') : null, $row['id']]);
            $response = $this->portalAction->delete($this->clientRequest('DELETE'), (new ResponseFactory())->createResponse(), ['id' => $row['id']]);
            self::assertSame(409, $response->getStatusCode(), $state . ': ' . (string) $response->getBody());
            self::assertNotNull($this->submissions->find($row['id'], $this->supplierA));
            self::assertNull($this->documentDeletedAt($row['document_id']));
        }
    }

    /**
     * Odmítnuté nebo vrácené předání z něj doklad nevytvořilo. Klient ho musí
     * umět z přehledu odklidit sám, ne jen nahradit; náhrada po smazání
     * odmítnutého předání zůstane jako samostatné podání.
     */
    public function testClientCanDeleteOwnRejectedOrReturnedSubmission(): void
    {
        $rejected = $this->submission();
        self::assertTrue($this->submissions->reject($rejected['id'], $this->supplierA, 'Nejde o účetní doklad.'));
        $returned = $this->submission();
        self::assertTrue($this->submissions->needsInformation($returned['id'], $this->supplierA, 'Doplňte originál.'));
        $list = $this->portalAction->list($this->clientRequest('GET'), (new ResponseFactory())->createResponse());
        foreach (json_decode((string) $list->getBody(), true, flags: JSON_THROW_ON_ERROR)['items'] as $item) {
            self::assertTrue($item['can_delete'], (string) $item['status']);
        }

        $replacement = $this->clientRequest('POST')->withUploadedFiles(['file' => $this->uploadedFile('replacement.pdf', "%PDF-1.4
% synthetic replacement " . bin2hex(random_bytes(8)))]);
        $response = $this->portalAction->resubmit($replacement, (new ResponseFactory())->createResponse(), ['id' => $rejected['id']]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $new = $this->submissions->find((int) json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['items'][0]['id'], $this->supplierA);
        $this->trackSubmissionFile($new);

        foreach ([$rejected, $returned] as $row) {
            $response = $this->portalAction->delete($this->clientRequest('DELETE'), (new ResponseFactory())->createResponse(), ['id' => $row['id']]);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            self::assertNull($this->submissions->find($row['id'], $this->supplierA));
            self::assertNotNull($this->documentDeletedAt($row['document_id']));
        }
        $kept = $this->submissions->find((int) $new['id'], $this->supplierA);
        self::assertSame('submitted', $kept['status']);
        self::assertNull($kept['supersedes_submission_id']);
    }

    public function testRejectedDocumentCanBeReplacedOnceWithHistoryPreserved(): void
    {
        $row = $this->submission();
        self::assertTrue($this->submissions->reject($row['id'], $this->supplierA, 'Nesprávný originál.'));
        $request = $this->clientRequest('POST')->withUploadedFiles(['file' => $this->uploadedFile('replacement.pdf', "%PDF-1.4\n% synthetic replacement " . bin2hex(random_bytes(8)))]);
        $response = $this->portalAction->resubmit($request, (new ResponseFactory())->createResponse(), ['id' => $row['id']]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $items = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['items'];
        $new = $this->submissions->find((int) $items[0]['id'], $this->supplierA);
        $this->trackSubmissionFile($new);
        self::assertSame($row['id'], $new['supersedes_submission_id']);
        self::assertSame('submitted', $new['status']);
        $old = $this->submissions->find($row['id'], $this->supplierA);
        self::assertSame('rejected', $old['status']);
        self::assertSame('Nesprávný originál.', $old['status_reason']);
        self::assertNull($this->documentDeletedAt($row['document_id']));
        $repeat = $this->clientRequest('POST')->withUploadedFiles(['file' => $this->uploadedFile('another.pdf', "%PDF-1.4\n% synthetic repeat " . bin2hex(random_bytes(8)))]);
        self::assertSame(409, $this->portalAction->resubmit($repeat, (new ResponseFactory())->createResponse(), ['id' => $row['id']])->getStatusCode());
    }

    public function testConditionalDeleteRechecksOwnershipAndClaimedStatus(): void
    {
        $row = $this->submission();
        self::assertNull($this->submissions->deleteFromQueue($row['id'], $this->supplierA, $this->userId + 1000000, true));
        self::assertNotNull($this->submissions->find($row['id'], $this->supplierA));
        self::assertTrue($this->submissions->claimForManual($row['id'], $this->supplierA));
        self::assertNull($this->submissions->deleteFromQueue($row['id'], $this->supplierA, $this->userId, true));
        self::assertSame('processing', $this->submissions->find($row['id'], $this->supplierA)['status']);
        self::assertNull($this->documentDeletedAt($row['document_id']));
    }

    /**
     * Přerušené vytěžení (požadavek nedoběhl) nechalo podání ve stavu `processing`:
     * fronta ho neukázala mezi čekajícími a nešlo vytěžit znovu ani smazat.
     */
    public function testInterruptedExtractionReturnsToQueueAndCanBeRetriedOrDeleted(): void
    {
        $row = $this->submission('staff');
        $markStale = $this->db->pdo()->prepare(
            "UPDATE purchase_invoice_submissions
                SET status = 'processing', extraction_status = 'running',
                    processing_started_at = NOW() - INTERVAL " . (PurchaseInvoiceSubmissionRepository::STALE_PROCESSING_MINUTES + 1) . ' MINUTE
              WHERE id = ?'
        );
        $markStale->execute([$row['id']]);

        self::assertTrue($this->submissions->find($row['id'], $this->supplierA)['processing_stale']);
        self::assertContains($row['id'], $this->pendingIds());

        self::assertTrue($this->submissions->claimForExtraction($row['id'], $this->supplierA), 'Přerušené vytěžení jde spustit znovu.');
        self::assertFalse($this->submissions->find($row['id'], $this->supplierA)['processing_stale']);
        self::assertNotContains($row['id'], $this->pendingIds(), 'Právě běžící vytěžení mezi čekajícími není.');
        self::assertFalse($this->submissions->claimForExtraction($row['id'], $this->supplierA), 'Běžící vytěžení se nesmí spustit podruhé.');

        $markStale->execute([$row['id']]);
        $response = $this->inboxAction->delete($this->inboxRequest('DELETE', '/api/purchase-invoice-submissions/' . $row['id']), (new ResponseFactory())->createResponse(), ['id' => $row['id']]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertNull($this->submissions->find($row['id'], $this->supplierA));
    }

    /** @return list<int> */
    private function pendingIds(): array
    {
        return array_map(static fn (array $i): int => (int) $i['id'], $this->submissions->paginate($this->supplierA, 'submitted', 100, 0)['items']);
    }

    public function testFailedStaffDeleteRollsBackRequestReopening(): void
    {
        $row = $this->submission();
        $requestId = $this->repo->create($this->supplierA, ['description' => 'Synthetic processing request'], $this->userId);
        self::assertTrue($this->repo->markSubmitted($requestId, $this->supplierA, $row['id']));
        self::assertTrue($this->submissions->claimForManual($row['id'], $this->supplierA));
        $response = $this->inboxAction->delete($this->inboxRequest('DELETE', '/api/purchase-invoice-submissions/' . $row['id']), (new ResponseFactory())->createResponse(), ['id' => $row['id']]);
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        $request = $this->repo->find($requestId, $this->supplierA);
        self::assertSame('uploaded', $request['status']);
        self::assertSame($row['id'], (int) $request['submission_id']);
        self::assertSame('processing', $this->submissions->find($row['id'], $this->supplierA)['status']);
        self::assertNull($this->documentDeletedAt($row['document_id']));
    }

    public function testPendingSubmissionCannotTrashFinancialOriginOrResolvedRequest(): void
    {
        $row = $this->submission();
        $invoiceId = $this->createPurchaseInvoiceDraft($this->supplierA, 'SYNTHETIC-LINKED-ORIGIN');
        (new \MyInvoice\Repository\DocumentLinkRepository($this->db))->attach($this->supplierA, $row['document_id'], 'purchase_invoice', $invoiceId);
        $response = $this->portalAction->delete($this->clientRequest('DELETE'), (new ResponseFactory())->createResponse(), ['id' => $row['id']]);
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertNotNull($this->purchaseRepo->find($invoiceId, $this->supplierA));
        self::assertNull($this->documentDeletedAt($row['document_id']));
        self::assertNotNull($this->submissions->find($row['id'], $this->supplierA));
        $list = $this->portalAction->list($this->clientRequest('GET'), (new ResponseFactory())->createResponse());
        self::assertFalse(json_decode((string) $list->getBody(), true, flags: JSON_THROW_ON_ERROR)['items'][0]['can_delete']);

        $resolvedRow = $this->submission();
        $requestId = $this->repo->create($this->supplierA, ['description' => 'Synthetic resolved request'], $this->userId);
        self::assertTrue($this->repo->markSubmitted($requestId, $this->supplierA, $resolvedRow['id']));
        self::assertTrue($this->repo->resolve($requestId, $this->supplierA, $this->userId));
        $response = $this->portalAction->delete($this->clientRequest('DELETE'), (new ResponseFactory())->createResponse(), ['id' => $resolvedRow['id']]);
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('resolved', $this->repo->find($requestId, $this->supplierA)['status']);
        self::assertSame($resolvedRow['id'], (int) $this->repo->find($requestId, $this->supplierA)['submission_id']);
        self::assertNull($this->documentDeletedAt($resolvedRow['document_id']));
    }

    public function testManagedIntakeGroupsRelatedFilesAndTracksRepeatDeliveryWithoutNewSubmission(): void
    {
        $container = Bootstrap::buildContainer();
        $intake = $container->get(PurchaseManagedIntake::class);
        $invoiceId = $this->createPurchaseInvoiceDraft($this->supplierA, 'intake-01');
        $this->enableManagedIntake($this->supplierA);
        $rootBytes = "%PDF-1.4\n% managed primary " . bin2hex(random_bytes(6));
        $primary = $this->upload->submitBytes($rootBytes, 'invoice.pdf', $this->supplierA, null, 'email', deliveryRef: 'message-1')['submission'];
        $this->trackSubmissionFile($primary);
        $attachment = $this->upload->submitBytes("%PDF-1.4\n% managed attachment " . bin2hex(random_bytes(6)), 'proof.pdf',
            $this->supplierA, null, 'email', deliveryRef: 'message-1')['submission'];
        $this->trackSubmissionFile($attachment);
        $retry = $this->upload->submitBytes($rootBytes, 'invoice.pdf', $this->supplierA, null, 'email', deliveryRef: 'message-1');
        $portal = $this->upload->submitBytes($rootBytes, 'invoice-again.pdf', $this->supplierA, $this->userId, 'portal', deliveryRef: 'portal-1');
        self::assertTrue($retry['duplicate']);
        self::assertTrue($portal['duplicate']);
        self::assertSame($primary['id'], $portal['submission']['id']);
        $evidence = $intake->evidence($this->supplierA, $primary['id']);
        self::assertSame([$attachment['id']], array_map('intval', array_column($evidence['related'], 'id')));
        self::assertSame(['portal', 'email'], array_column($evidence['deliveries'], 'source'));
        self::assertSame([true, false], array_column($evidence['deliveries'], 'duplicate'));
        self::assertNull($intake->evidence($this->supplierB, $primary['id']));

        $intake->link($this->supplierA, $primary['id'], $attachment['id'], 'supporting');
        self::assertFalse($this->submissions->claimForExtraction($attachment['id'], $this->supplierA));
        self::assertFalse($this->submissions->claimForManual($attachment['id'], $this->supplierA));
        self::assertSame([$primary['id']], array_column($this->submissions->paginate($this->supplierA, 'submitted', 10, 0)['items'], 'id'));
        self::assertSame(['supporting'], array_column($intake->evidence($this->supplierA, $primary['id'])['attachments'], 'kind'));

        $this->db->pdo()->prepare("UPDATE purchase_invoice_submissions SET status = 'processed', purchase_invoice_id = ? WHERE id = ?")
            ->execute([$invoiceId, $primary['id']]);
        $invoiceEvidence = $container->get(PurchaseManagedIntakeRepository::class)->invoiceEvidence($this->supplierA, $invoiceId);
        self::assertCount(1, $invoiceEvidence);
        self::assertSame('proof.pdf', $invoiceEvidence[0]['attachments'][0]['original_name']);
        $intake->link($this->supplierA, $primary['id'], $attachment['id'], null);
        self::assertTrue($this->submissions->claimForManual($attachment['id'], $this->supplierA));
    }

    public function testManagedIntakeAiLimitAppliesPerCompanyAndPreservesLegacyMode(): void
    {
        $repo = Bootstrap::buildContainer()->get(PurchaseManagedIntakeRepository::class);
        $repo->saveSettings($this->supplierA, ['email'], 1);
        $repo->reserveAiAttempt($this->supplierA, 'cloud');
        self::assertSame(0, $repo->settings($this->supplierA)['attempts']);
        $this->enableManagedIntake($this->supplierA);
        try {
            $repo->reserveAiAttempt($this->supplierA, 'cloud');
            self::fail('Zakázaný zdroj se nesmí vytěžit.');
        } catch (PurchaseInvoiceSubmissionException $e) {
            self::assertSame('intake_ai_source_disabled', $e->errorCode);
        }
        $repo->reserveAiAttempt($this->supplierA, 'email');
        $repo->reserveAiAttempt($this->supplierB, 'email');
        self::assertSame(1, $repo->settings($this->supplierA)['attempts']);
        self::assertSame(0, $repo->settings($this->supplierB)['attempts']);
        try {
            $repo->reserveAiAttempt($this->supplierA, 'email');
            self::fail('Z vyčerpaného limitu nesmí vzniknout nový pokus.');
        } catch (PurchaseInvoiceSubmissionException $e) {
            self::assertSame('intake_ai_limit_reached', $e->errorCode);
        }
    }

    private function enableManagedIntake(int $supplierId): void
    {
        $this->db->pdo()->prepare('INSERT INTO purchase_approval_workflow_settings (supplier_id, enabled, revision, configuration) VALUES (?, 1, 1, ?)')
            ->execute([$supplierId, '{"managed":true}']);
    }

    private function clientRequest(string $method): \Psr\Http\Message\ServerRequestInterface
    {
        return $this->inboxRequest($method, '/api/portal/purchase-invoice-submissions', 'client');
    }

    private function submission(string $via = 'portal'): array
    {
        $row = $this->upload->submit($this->uploadedFile('synthetic.pdf', "%PDF-1.4\n% synthetic lifecycle " . bin2hex(random_bytes(8))), $this->supplierA, $this->userId, $via)['submission'];
        $this->trackSubmissionFile($row);
        return $row;
    }

    private function documentDeletedAt(int $id): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT deleted_at FROM documents WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$id, $this->supplierA]);
        return $stmt->fetchColumn() ?: null;
    }

    private function inboxRequest(string $method, string $path, string $role = 'admin')
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, $path)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierA)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role]);
    }

    private function uploadedFile(string $name, string $contents): UploadedFile
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'docreq');
        $this->temporaryFiles[] = $tmpFile;
        file_put_contents($tmpFile, $contents);
        return new UploadedFile(
            $tmpFile,
            $name,
            'application/octet-stream',
            (int) filesize($tmpFile),
            UPLOAD_ERR_OK,
        );
    }

    private function createPurchaseInvoiceDraft(int $supplierId, string $vendorInvoiceNumber): int
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id,
                                  main_email, language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Test 1", "Praha", "11000", ?, "vendor@example.com", "cs", ?, 0, 1)'
        );
        $stmt->execute([$supplierId, 'DocReq Vendor', $this->czId, $this->currencyId]);
        $vendorId = (int) $pdo->lastInsertId();

        return $this->purchaseRepo->createDraft([
            'vendor_id'             => $vendorId,
            'vendor_invoice_number' => $vendorInvoiceNumber,
            'document_kind'         => 'invoice',
            'issue_date'            => '2099-06-10',
            'tax_date'              => '2099-06-10',
            'due_date'              => '2099-06-24',
            'currency_id'           => $this->currencyId,
        ], $this->userId, $supplierId);
    }

    /** @param array<string,mixed> $submission */
    private function trackSubmissionFile(array $submission): void
    {
        $this->createdFiles[] = $this->storage->pathFor(
            (int) $submission['supplier_id'],
            (string) $submission['document_sha256'],
            (string) $submission['document_filename'],
        );
    }
}
