<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\EmailProfileRepository;
use MyInvoice\Repository\SigningProfileRepository;
use MyInvoice\Service\Mail\EmailProfileSecretRequiredException;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class EmailProfileRepositoryTest extends TestCase
{
    private PDO $pdo;
    private EmailProfileRepository $profiles;
    private SigningProfileRepository $signingProfiles;
    private int $supplierId;
    private ?int $userId = null;
    /** @var list<int> */
    private array $createdEmailProfiles = [];
    /** @var list<int> */
    private array $createdSigningProfiles = [];

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 3);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php missing');
        }

        try {
            $app = Bootstrap::buildApp();
            $container = $app->getContainer();
            if ($container === null) {
                $this->markTestSkipped('Container not available');
            }
            $this->pdo = $container->get(Connection::class)->pdo();
            $this->profiles = $container->get(EmailProfileRepository::class);
            $this->signingProfiles = $container->get(SigningProfileRepository::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI unavailable: ' . $e->getMessage());
        }

        $references = $this->pdo->query(
            'SELECT
                (SELECT id FROM countries ORDER BY id LIMIT 1) AS country_id,
                (SELECT id FROM currencies ORDER BY id LIMIT 1) AS currency_id,
                (SELECT id FROM vat_rates ORDER BY id LIMIT 1) AS vat_rate_id'
        )->fetch(PDO::FETCH_ASSOC);
        if (!is_array($references)
            || (int) ($references['country_id'] ?? 0) <= 0
            || (int) ($references['currency_id'] ?? 0) <= 0
            || (int) ($references['vat_rate_id'] ?? 0) <= 0
        ) {
            $this->markTestSkipped('Missing supplier codebook prerequisites');
        }
        $supplier = $this->pdo->prepare(
            'INSERT INTO supplier
                (company_name, street, city, zip, country_id, email,
                 default_currency_id, default_vat_rate_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $supplier->execute([
            'Synthetic Email Profile Test ' . bin2hex(random_bytes(4)),
            'Testovací 1',
            'Praha',
            '11000',
            (int) $references['country_id'],
            'email-profile-' . bin2hex(random_bytes(8)) . '@example.invalid',
            (int) $references['currency_id'],
            (int) $references['vat_rate_id'],
        ]);
        $this->supplierId = (int) $this->pdo->lastInsertId();

        $uid = $this->pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $this->userId = $uid !== false && $uid !== null ? (int) $uid : null;
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }

        foreach ($this->createdEmailProfiles as $profileId) {
            $this->pdo->prepare('DELETE FROM email_profiles WHERE id = ?')->execute([$profileId]);
        }
        foreach ($this->createdSigningProfiles as $profileId) {
            $this->pdo->prepare('DELETE FROM signing_profiles WHERE id = ?')->execute([$profileId]);
        }
        if (isset($this->supplierId) && $this->supplierId > 0) {
            $this->pdo->prepare('DELETE FROM supplier WHERE id = ?')->execute([$this->supplierId]);
        }
    }

    public function testInvoiceSenderRequiresAnUnambiguousOptInForActiveLoginInTheSameCompany(): void
    {
        $user = $this->pdo->query('SELECT id, email FROM users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($user);
        $uid = (int) $user['id'];
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$uid, $this->supplierId]);
        $create = function (bool $enabled) use ($user): int {
            $id = $this->profiles->createProfile($this->supplierId, [
                'name' => 'Osobní odesílatel ' . bin2hex(random_bytes(3)),
                'code' => 'itest_' . bin2hex(random_bytes(6)),
                'from_email' => $user['email'],
                'invoice_sender_by_login' => $enabled,
                'is_default' => false,
            ]);
            $this->createdEmailProfiles[] = $id;
            return $id;
        };
        $first = $create(false);
        self::assertNull($this->profiles->invoiceSenderProfile($this->supplierId, $uid));
        $this->profiles->updateProfile($this->supplierId, $first, ['invoice_sender_by_login' => true]);
        self::assertSame($first, $this->profiles->invoiceSenderProfile($this->supplierId, $uid)['id']);
        self::assertNull($this->profiles->invoiceSenderProfile($this->supplierId + 1, $uid));
        self::assertNull($this->profiles->invoiceSenderProfile($this->supplierId, 0));
        $second = $create(true);
        self::assertNull($this->profiles->invoiceSenderProfile($this->supplierId, $uid));
        $this->profiles->updateProfile($this->supplierId, $first, ['is_active' => false]);
        self::assertSame($second, $this->profiles->invoiceSenderProfile($this->supplierId, $uid)['id']);
        $this->profiles->updateProfile($this->supplierId, $second, ['from_email' => 'different@example.invalid']);
        self::assertNull($this->profiles->invoiceSenderProfile($this->supplierId, $uid));
        $this->expectException(\InvalidArgumentException::class);
        $this->profiles->updateProfile($this->supplierId, $second, ['is_default' => true]);
    }

    public function testInvoiceSenderRequiresMembershipInTheCompany(): void
    {
        $user = $this->pdo->query('SELECT id, email FROM users WHERE is_active = 1 ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($user);
        $uid = (int) $user['id'];
        $this->createdEmailProfiles[] = $id = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Osobní odesílatel bez členství',
            'code' => 'itest_' . bin2hex(random_bytes(6)),
            'from_email' => $user['email'],
            'invoice_sender_by_login' => true,
            'is_default' => false,
        ]);

        // Adresa sedí a profil je povolený, ale uživatel ve firmě není: osobní adresa se nepoužije.
        self::assertNull($this->profiles->invoiceSenderProfile($this->supplierId, $uid));
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$uid, $this->supplierId]);
        self::assertSame($id, $this->profiles->invoiceSenderProfile($this->supplierId, $uid)['id']);
    }

    public function testDefaultProfileCannotSwitchToInvoiceSenderAndLeaveCompanyWithoutDefault(): void
    {
        $create = function (bool $default): int {
            $id = $this->profiles->createProfile($this->supplierId, [
                'name' => 'Firemní ' . bin2hex(random_bytes(3)),
                'code' => 'itest_' . bin2hex(random_bytes(6)),
                'from_email' => 'company-' . bin2hex(random_bytes(3)) . '@example.invalid',
                'is_default' => $default,
            ]);
            $this->createdEmailProfiles[] = $id;
            return $id;
        };
        $first = $create(true);
        foreach ([['invoice_sender_by_login' => true, 'is_default' => false], ['invoice_sender_by_login' => true]] as $changes) {
            try {
                $this->profiles->updateProfile($this->supplierId, $first, $changes);
                self::fail('Výchozí profil se nesmí přepnout na osobní odesílání.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('Nejdřív nastavte jako výchozí jiný profil', $e->getMessage());
            }
            self::assertSame($first, $this->profiles->defaultProfile($this->supplierId)['id'] ?? null);
        }

        // Průchozí cesta: jiný profil se stane výchozím, pak jde osobní odesílání zapnout.
        $second = $create(true);
        self::assertTrue($this->profiles->updateProfile($this->supplierId, $first, ['invoice_sender_by_login' => true]));
        self::assertSame($second, $this->profiles->defaultProfile($this->supplierId)['id'] ?? null);
    }

    public function testMicrosoft365SecretPersistsOnlyForTheConfiguredMailbox(): void
    {
        $id = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Syntetický OAuth profil',
            'code' => 'itest_oauth_' . bin2hex(random_bytes(4)),
            'from_email' => 'synthetic@example.test',
            'imap_sent_enabled' => true,
            'imap_auth_mode' => 'microsoft365',
            'imap_username' => 'shared@example.test',
            'imap_oauth_tenant_id' => '11111111-1111-4111-8111-111111111111',
            'imap_oauth_client_id' => '22222222-2222-4222-8222-222222222222',
            'imap_oauth_client_secret' => 'synthetic-secret-one',
            'imap_host' => 'external.example.test',
        ], $this->userId);
        $this->createdEmailProfiles[] = $id;

        $public = $this->profiles->findProfile($this->supplierId, $id);
        self::assertSame('outlook.office365.com', $public['imap_host']);
        self::assertTrue($public['has_imap_oauth_client_secret']);
        self::assertFalse($public['has_imap_password']);
        self::assertArrayNotHasKey('imap_oauth_client_secret', $public);
        self::assertArrayNotHasKey('imap_oauth_client_secret_enc', $public);
        $stored = $this->profiles->findProfile($this->supplierId, $id, false, true)['imap_oauth_client_secret_enc'];
        self::assertStringStartsWith('enc:v2:', $stored);
        $draft = $this->profiles->imapProbeSettingsForDraft($this->supplierId, ['imap_folder' => 'Sent Items'], $id);
        self::assertSame($stored, $draft['imap_oauth_client_secret_enc']);

        try {
            $this->profiles->updateProfile($this->supplierId, $id, ['imap_username' => 'other@example.test']);
            self::fail('Změna schránky vyžaduje znovu zadat Client Secret.');
        } catch (\InvalidArgumentException) {
            self::assertSame('shared@example.test', $this->profiles->findProfile($this->supplierId, $id)['imap_username']);
        }

        $this->profiles->updateProfile($this->supplierId, $id, ['imap_oauth_client_secret' => 'synthetic-secret-two']);
        self::assertNotSame($stored, $this->profiles->findProfile($this->supplierId, $id, false, true)['imap_oauth_client_secret_enc']);
        $this->profiles->updateProfile($this->supplierId, $id, ['imap_sent_enabled' => false]);
        self::assertFalse($this->profiles->findProfile($this->supplierId, $id)['has_imap_oauth_client_secret']);
    }

    public function testCreateUpdateAndDefaultProfile(): void
    {
        $firstId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Integration invoices',
            'code' => 'itest_email_' . bin2hex(random_bytes(4)),
            'from_email' => 'Invoices@Example.test',
            'from_name' => 'Invoices',
        ], $this->userId);
        $this->createdEmailProfiles[] = $firstId;

        $first = $this->profiles->findProfile($this->supplierId, $firstId);
        self::assertNotNull($first);
        self::assertTrue($first['is_default']);
        self::assertSame('invoices@example.test', $first['from_email']);
        self::assertFalse($first['reply_to_enabled']);
        self::assertSame($firstId, $this->profiles->defaultProfile($this->supplierId)['id'] ?? null);

        $secondId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Integration accounting',
            'code' => 'itest_accounting_' . bin2hex(random_bytes(4)),
            'from_email' => 'accounting@example.test',
            'from_name' => 'Accounting',
            'reply_to_email' => 'reply@example.test',
            'is_default' => true,
        ], $this->userId);
        $this->createdEmailProfiles[] = $secondId;

        self::assertSame($secondId, $this->profiles->defaultProfile($this->supplierId)['id'] ?? null);
        self::assertTrue($this->profiles->findProfile($this->supplierId, $secondId)['reply_to_enabled'] ?? false);
        self::assertFalse($this->profiles->findProfile($this->supplierId, $firstId)['is_default'] ?? true);

        $this->profiles->updateProfile($this->supplierId, $firstId, [
            'is_default' => true,
            'dkim_domain' => 'example.test',
            'dkim_selector' => 'myinvoice',
        ]);

        $updatedFirst = $this->profiles->findProfile($this->supplierId, $firstId);
        self::assertTrue($updatedFirst['is_default'] ?? false);
        self::assertSame('example.test', $updatedFirst['dkim_domain'] ?? null);
        self::assertSame('myinvoice', $updatedFirst['dkim_selector'] ?? null);
        self::assertTrue($updatedFirst['dkim_enabled'] ?? false);
        self::assertFalse($this->profiles->findProfile($this->supplierId, $secondId)['is_default'] ?? true);

        $this->profiles->updateProfile($this->supplierId, $firstId, [
            'dkim_enabled' => false,
            'dkim_domain' => 'ignored.example.test',
            'dkim_selector' => 'ignored',
        ]);
        $disabledDkim = $this->profiles->findProfile($this->supplierId, $firstId);
        self::assertFalse($disabledDkim['dkim_enabled'] ?? true);
        self::assertArrayHasKey('dkim_domain', $disabledDkim);
        self::assertArrayHasKey('dkim_selector', $disabledDkim);
        self::assertNull($disabledDkim['dkim_domain']);
        self::assertNull($disabledDkim['dkim_selector']);

        $this->profiles->updateProfile($this->supplierId, $secondId, [
            'reply_to_enabled' => false,
            'reply_to_email' => 'ignored@example.test',
            'reply_to_name' => 'Ignored',
        ]);
        $disabledReplyTo = $this->profiles->findProfile($this->supplierId, $secondId);
        self::assertFalse($disabledReplyTo['reply_to_enabled'] ?? true);
        self::assertArrayHasKey('reply_to_email', $disabledReplyTo);
        self::assertArrayHasKey('reply_to_name', $disabledReplyTo);
        self::assertNull($disabledReplyTo['reply_to_email']);
        self::assertNull($disabledReplyTo['reply_to_name']);
    }

    public function testCanAttachAdminEmailSmimeSigningProfile(): void
    {
        $signingProfileId = $this->signingProfiles->createProfile(
            supplierId: $this->supplierId,
            ownerUserId: null,
            name: 'Integration S/MIME',
            code: 'itest_smime_' . bin2hex(random_bytes(4)),
            allowedUsages: ['email_smime'],
            defaultBackend: 'native',
            createdBy: $this->userId,
        );
        $this->createdSigningProfiles[] = $signingProfileId;

        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Integration signed',
            'code' => 'itest_signed_' . bin2hex(random_bytes(4)),
            'from_email' => 'signed@example.test',
            'signing_profile_id' => $signingProfileId,
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $profile = $this->profiles->findProfile($this->supplierId, $profileId);
        self::assertNotNull($profile);
        self::assertSame($signingProfileId, $profile['signing_profile_id']);
        self::assertSame('Integration S/MIME', $profile['signing_profile_name']);
    }

    public function testSoftDeleteFreesLongCodeForReuse(): void
    {
        $prefix = 'itestdel' . bin2hex(random_bytes(4));
        $code = $prefix . str_repeat('x', 80 - strlen($prefix));

        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Delete long code',
            'code' => $code,
            'from_email' => 'delete-long@example.test',
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        self::assertTrue($this->profiles->softDeleteProfile($this->supplierId, $profileId));
        $deleted = $this->profiles->findProfile($this->supplierId, $profileId, true);
        self::assertNotNull($deleted);
        self::assertNotSame($code, $deleted['code']);
        self::assertLessThanOrEqual(80, strlen((string) $deleted['code']));

        $replacementId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Replacement long code',
            'code' => $code,
            'from_email' => 'replacement-long@example.test',
        ], $this->userId);
        $this->createdEmailProfiles[] = $replacementId;

        self::assertSame($code, $this->profiles->findProfile($this->supplierId, $replacementId)['code'] ?? null);
    }

    public function testSmtpTransportStoresSecretOnlyForInternalUse(): void
    {
        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'SMTP transport',
            'code' => 'itest_smtp_' . bin2hex(random_bytes(4)),
            'from_email' => 'smtp-profile@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp.example.test',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_auth_enabled' => true,
            'smtp_auth_type' => 'LOGIN',
            'smtp_username' => 'smtp-user',
            'smtp_password' => 'smtp-secret',
            'smtp_verify_peer' => false,
            'smtp_verify_peer_name' => false,
            'smtp_allow_self_signed' => true,
            'smtp_timeout' => 45,
            'smtp_keepalive' => true,
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $public = $this->profiles->findProfile($this->supplierId, $profileId);
        self::assertNotNull($public);
        self::assertSame('smtp', $public['transport_type']);
        self::assertSame('smtp.example.test', $public['smtp_host']);
        self::assertSame('LOGIN', $public['smtp_auth_type']);
        self::assertFalse($public['smtp_verify_peer']);
        self::assertFalse($public['smtp_verify_peer_name']);
        self::assertTrue($public['smtp_allow_self_signed']);
        self::assertSame(45, $public['smtp_timeout']);
        self::assertTrue($public['smtp_keepalive']);
        self::assertTrue($public['has_smtp_password']);
        self::assertArrayNotHasKey('smtp_password', $public);

        $internal = $this->profiles->findProfile($this->supplierId, $profileId, false, true);
        self::assertNotNull($internal);
        self::assertSame('smtp-secret', $internal['smtp_password'] ?? null);
    }

    /**
     * XOAUTH2 vkládá do `smtp_password` přístupový token, ne heslo. Token z Entra ID
     * má jednotky tisíc znaků, takže musí projít validací i uložením (issue #70).
     */
    public function testXoauth2AccessTokenSurvivesRoundTrip(): void
    {
        $token = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9.' . str_repeat('AbC0dEf9', 250) . '.signature';
        self::assertGreaterThan(2000, mb_strlen($token));

        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'SMTP XOAUTH2',
            'code' => 'itest_oauth_' . bin2hex(random_bytes(4)),
            'from_email' => 'oauth-profile@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp.example.test',
            'smtp_port' => 587,
            'smtp_encryption' => 'tls',
            'smtp_auth_enabled' => true,
            'smtp_auth_type' => 'XOAUTH2',
            'smtp_username' => 'oauth-user@example.test',
            'smtp_password' => $token,
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $internal = $this->profiles->findProfile($this->supplierId, $profileId, false, true);
        self::assertNotNull($internal);
        self::assertSame('XOAUTH2', $internal['smtp_auth_type']);
        self::assertSame($token, $internal['smtp_password'] ?? null);
    }

    public function testImapSentSettingsStoreSecretOnlyForInternalUse(): void
    {
        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'IMAP Sent profile',
            'code' => 'itest_imap_sent_' . bin2hex(random_bytes(4)),
            'from_email' => 'imap-sent@example.test',
            'imap_sent_enabled' => true,
            'imap_host' => 'imap.example.test',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_validate_cert' => false,
            'imap_username' => 'imap-user',
            'imap_password' => 'imap-secret',
            'imap_folder' => 'Sent Items',
            'imap_create_folder' => true,
            'imap_mark_seen' => false,
            'imap_timeout' => 45,
            'imap_on_failure' => 'fail_send',
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $public = $this->profiles->findProfile($this->supplierId, $profileId);
        self::assertNotNull($public);
        self::assertTrue($public['imap_sent_enabled']);
        self::assertSame('imap.example.test', $public['imap_host']);
        self::assertSame(993, $public['imap_port']);
        self::assertSame('ssl', $public['imap_encryption']);
        self::assertFalse($public['imap_validate_cert']);
        self::assertSame('imap-user', $public['imap_username']);
        self::assertSame('Sent Items', $public['imap_folder']);
        self::assertTrue($public['imap_create_folder']);
        self::assertFalse($public['imap_mark_seen']);
        self::assertSame(45, $public['imap_timeout']);
        self::assertSame('fail_send', $public['imap_on_failure']);
        self::assertTrue($public['has_imap_password']);
        self::assertArrayNotHasKey('imap_password', $public);

        $internal = $this->profiles->findProfile($this->supplierId, $profileId, false, true);
        self::assertNotNull($internal);
        self::assertSame('imap-secret', $internal['imap_password'] ?? null);
    }

    public function testDraftTestProfileDoesNotPersistAndCanReuseStoredSecret(): void
    {
        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Draft SMTP transport',
            'code' => 'itest_draft_base_' . bin2hex(random_bytes(4)),
            'from_email' => 'draft-base@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp-base.example.test',
            'smtp_auth_enabled' => true,
            'smtp_username' => 'base-user',
            'smtp_password' => 'stored-secret',
            'imap_sent_enabled' => true,
            'imap_host' => 'imap-base.example.test',
            'imap_username' => 'base-imap-user',
            'imap_password' => 'stored-imap-secret',
            'imap_folder' => 'Sent',
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $draftCode = 'itest_draft_test_' . bin2hex(random_bytes(4));
        $draft = $this->profiles->profileForDraftTest($this->supplierId, [
            'name' => 'Draft changed',
            'code' => $draftCode,
            'from_email' => 'draft-changed@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp-base.example.test',
            'smtp_auth_enabled' => true,
            'smtp_username' => 'base-user',
            'smtp_password' => '',
            'imap_sent_enabled' => true,
            'imap_host' => 'imap-base.example.test',
            'imap_username' => 'base-imap-user',
            'imap_password' => '',
            'imap_folder' => 'Sent Items',
        ], $profileId);

        self::assertSame($profileId, $draft['id']);
        self::assertSame('draft-changed@example.test', $draft['from_email']);
        self::assertSame('smtp-base.example.test', $draft['smtp_host']);
        self::assertSame('base-user', $draft['smtp_username']);
        self::assertSame('stored-secret', $draft['smtp_password']);
        self::assertTrue($draft['imap_sent_enabled']);
        self::assertSame('imap-base.example.test', $draft['imap_host']);
        self::assertSame('base-imap-user', $draft['imap_username']);
        self::assertSame('stored-imap-secret', $draft['imap_password']);
        self::assertSame('Sent Items', $draft['imap_folder']);

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM email_profiles WHERE supplier_id = ? AND code = ?');
        $stmt->execute([$this->supplierId, $draftCode]);
        self::assertSame(0, (int) $stmt->fetchColumn());

        $stored = $this->profiles->findProfile($this->supplierId, $profileId);
        self::assertSame('draft-base@example.test', $stored['from_email'] ?? null);
        self::assertSame('smtp-base.example.test', $stored['smtp_host'] ?? null);
        self::assertSame('imap-base.example.test', $stored['imap_host'] ?? null);
    }

    /**
     * Žádná role si nesmí uložené heslo přesměrovat na vlastní server —
     * ani zápisem, ani testovacím odesláním, ani IMAP sondou.
     */
    public function testSecretReuseRefusesToForwardStoredPasswordToAnotherServer(): void
    {
        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Strict reuse base',
            'code' => 'itest_strict_reuse_' . bin2hex(random_bytes(4)),
            'from_email' => 'strict-base@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp-base.example.test',
            'smtp_auth_enabled' => true,
            'smtp_username' => 'base-user',
            'smtp_password' => 'stored-secret',
            'imap_sent_enabled' => true,
            'imap_host' => 'imap-base.example.test',
            'imap_username' => 'base-imap-user',
            'imap_password' => 'stored-imap-secret',
            'imap_folder' => 'Sent',
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $draftPayload = [
            'name' => 'Strict reuse draft',
            'code' => 'itest_strict_draft_' . bin2hex(random_bytes(4)),
            'from_email' => 'strict-draft@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'attacker.example.test',
            'smtp_auth_enabled' => true,
            'smtp_username' => 'base-user',
            'smtp_password' => '',
        ];

        try {
            $this->profiles->profileForDraftTest($this->supplierId, $draftPayload, $profileId);
            self::fail('Přesměrovaný testovací profil měl být odmítnut.');
        } catch (EmailProfileSecretRequiredException $e) {
            self::assertSame('smtp_password', $e->field);
        }

        try {
            $this->profiles->imapProbeSettingsForDraft($this->supplierId, [
                'imap_host' => 'attacker.example.test',
                'imap_username' => 'base-imap-user',
                'imap_password' => '',
                'imap_folder' => 'Sent',
            ], $profileId);
            self::fail('Přesměrovaná IMAP sonda měla být odmítnuta.');
        } catch (EmailProfileSecretRequiredException $e) {
            self::assertSame('imap_password', $e->field);
        }

        try {
            $this->profiles->updateProfile($this->supplierId, $profileId, [
                'smtp_host' => 'attacker.example.test',
                'smtp_password' => '',
            ]);
            self::fail('Přesměrovaný zápis profilu měl být odmítnut.');
        } catch (EmailProfileSecretRequiredException $e) {
            self::assertSame('smtp_password', $e->field);
        }

        $stored = $this->profiles->findProfile($this->supplierId, $profileId);
        self::assertSame('smtp-base.example.test', $stored['smtp_host'] ?? null);
    }

    public function testSecretReuseKeepsWorkingWhenTheTargetIsUnchanged(): void
    {
        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Strict reuse unchanged',
            'code' => 'itest_strict_same_' . bin2hex(random_bytes(4)),
            'from_email' => 'strict-same@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp-base.example.test',
            'smtp_auth_enabled' => true,
            'smtp_username' => 'base-user',
            'smtp_password' => 'stored-secret',
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $draft = $this->profiles->profileForDraftTest($this->supplierId, [
            'name' => 'Strict reuse unchanged draft',
            'code' => 'itest_strict_same_draft_' . bin2hex(random_bytes(4)),
            'from_email' => 'strict-same-draft@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp-base.example.test',
            'smtp_auth_enabled' => true,
            'smtp_username' => 'base-user',
            'smtp_password' => '',
        ], $profileId);

        self::assertSame('stored-secret', $draft['smtp_password']);
        self::assertSame('strict-same-draft@example.test', $draft['from_email']);
    }

    public function testClientCanSwitchStoredImapPasswordToMicrosoft365(): void
    {
        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Syntetický IMAP profil',
            'code' => 'itest_imap_switch_' . bin2hex(random_bytes(4)),
            'from_email' => 'synthetic@example.test',
            'imap_sent_enabled' => true,
            'imap_host' => 'legacy.example.test',
            'imap_username' => 'legacy-login',
            'imap_password' => 'stored-imap-password',
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $changes = [
            'imap_auth_mode' => 'microsoft365',
            'imap_username' => 'shared@example.test',
            'imap_password' => null,
            'imap_oauth_tenant_id' => '11111111-1111-4111-8111-111111111111',
            'imap_oauth_client_id' => '22222222-2222-4222-8222-222222222222',
            'imap_oauth_client_secret' => 'synthetic-client-secret',
        ];

        $probe = $this->profiles->imapProbeSettingsForDraft($this->supplierId, $changes, $profileId);
        $draft = $this->profiles->profileForDraftTest($this->supplierId, $changes, $profileId);
        foreach ([$probe, $draft] as $settings) {
            self::assertSame('outlook.office365.com', $settings['imap_host']);
            self::assertSame('shared@example.test', $settings['imap_username']);
            self::assertSame('synthetic-client-secret', $settings['imap_oauth_client_secret']);
            self::assertNull($settings['imap_password']);
        }
        self::assertTrue($this->profiles->findProfile($this->supplierId, $profileId)['has_imap_password']);

        self::assertTrue($this->profiles->updateProfile($this->supplierId, $profileId, $changes));
        $saved = $this->profiles->findProfile($this->supplierId, $profileId);
        self::assertSame('microsoft365', $saved['imap_auth_mode']);
        self::assertSame('shared@example.test', $saved['imap_username']);
        self::assertTrue($saved['has_imap_oauth_client_secret']);
        self::assertFalse($saved['has_imap_password']);
    }

    public function testImapProbeSettingsCanReuseStoredSecretWithoutWholeProfile(): void
    {
        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'IMAP browse base',
            'code' => 'itest_imap_browse_' . bin2hex(random_bytes(4)),
            'from_email' => 'imap-browse@example.test',
            'imap_sent_enabled' => true,
            'imap_host' => 'imap-base.example.test',
            'imap_username' => 'base-user',
            'imap_password' => 'stored-imap-secret',
            'imap_folder' => 'Sent',
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $settings = $this->profiles->imapProbeSettingsForDraft($this->supplierId, [
            'imap_host' => 'imap-base.example.test',
            'imap_username' => 'base-user',
            'imap_password' => '',
            'imap_folder' => 'Sent Items',
            'imap_mark_seen' => false,
            'imap_timeout' => 60,
            'imap_on_failure' => 'fail_send',
        ], $profileId);

        self::assertTrue($settings['imap_sent_enabled']);
        self::assertSame('imap-base.example.test', $settings['imap_host']);
        self::assertSame(993, $settings['imap_port']);
        self::assertSame('ssl', $settings['imap_encryption']);
        self::assertTrue($settings['imap_validate_cert']);
        self::assertSame('base-user', $settings['imap_username']);
        self::assertSame('stored-imap-secret', $settings['imap_password']);
        self::assertSame('Sent Items', $settings['imap_folder']);
        self::assertFalse($settings['imap_mark_seen']);
        self::assertSame(60, $settings['imap_timeout']);
        self::assertSame('fail_send', $settings['imap_on_failure']);
    }

    /**
     * Cíl se porovnává kanonicky, stejně jak ho uloží `normalize()`: host bez
     * ohledu na velikost písmen a okolní mezery, port jako číslo (prázdný = výchozí),
     * typ ověření velkými písmeny. Jiná hodnota je jiný cíl.
     */
    public function testSecretTargetIsComparedCanonically(): void
    {
        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Canonical target',
            'code' => 'itest_canonical_' . bin2hex(random_bytes(4)),
            'from_email' => 'canonical@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp-base.example.test',
            'smtp_auth_enabled' => true,
            'smtp_auth_type' => 'LOGIN',
            'smtp_username' => 'base-user',
            'smtp_password' => 'stored-secret',
            'imap_sent_enabled' => true,
            'imap_host' => 'imap-base.example.test',
            'imap_username' => 'base-imap-user',
            'imap_password' => 'stored-imap-secret',
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $same = $this->profiles->profileForDraftTest($this->supplierId, [
            'smtp_host' => '  SMTP-Base.Example.TEST ',
            'smtp_port' => '587',
            'smtp_auth_type' => 'login',
            'imap_host' => 'IMAP-BASE.example.test',
            'imap_port' => null,
        ], $profileId);
        self::assertSame('stored-secret', $same['smtp_password']);
        self::assertSame('stored-imap-secret', $same['imap_password']);
        self::assertSame('stored-imap-secret', $this->profiles->imapProbeSettingsForDraft($this->supplierId, ['imap_port' => '993'], $profileId)['imap_password']);

        foreach ([
            ['smtp_host' => 'smtp-base.example.test.attacker.test'],
            ['smtp_port' => '588'],
            ['smtp_port' => 25],
            ['smtp_auth_type' => 'plain'],
            ['smtp_username' => 'Base-User'],
            ['smtp_encryption' => 'ssl'],
            ['smtp_allow_self_signed' => true],
            ['imap_port' => 143],
            ['imap_validate_cert' => false],
        ] as $change) {
            try {
                $this->profiles->profileForDraftTest($this->supplierId, $change, $profileId);
                self::fail('Změněný cíl měl vyžadovat heslo: ' . json_encode($change));
            } catch (EmailProfileSecretRequiredException $e) {
                self::assertSame(str_starts_with((string) array_key_first($change), 'imap_') ? 'imap_password' : 'smtp_password', $e->field);
            }
        }
    }

    /**
     * Nepoužité tajemství se nedoplňuje ani nekontroluje — vypnutí ověření nebo
     * přepnutí na globální transport projde bez hesla a heslo se smaže.
     */
    public function testUnusedSecretIsDroppedInsteadOfRequired(): void
    {
        $profileId = $this->profiles->createProfile($this->supplierId, [
            'name' => 'Unused secret',
            'code' => 'itest_unused_' . bin2hex(random_bytes(4)),
            'from_email' => 'unused@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp-base.example.test',
            'smtp_auth_enabled' => true,
            'smtp_username' => 'base-user',
            'smtp_password' => 'stored-secret',
            'imap_sent_enabled' => true,
            'imap_host' => 'imap-base.example.test',
            'imap_username' => 'base-imap-user',
            'imap_password' => 'stored-imap-secret',
        ], $this->userId);
        $this->createdEmailProfiles[] = $profileId;

        $draft = $this->profiles->profileForDraftTest($this->supplierId, [
            'smtp_host' => 'other.example.test', 'smtp_auth_enabled' => false, 'smtp_password' => null,
            'imap_sent_enabled' => false, 'imap_host' => null, 'imap_password' => null,
        ], $profileId);
        self::assertNull($draft['smtp_password']);
        self::assertNull($draft['imap_password']);

        $this->profiles->updateProfile($this->supplierId, $profileId, [
            'transport_type' => 'global', 'smtp_host' => null, 'smtp_password' => null,
            'imap_sent_enabled' => false, 'imap_host' => null, 'imap_password' => null,
        ]);
        $stored = $this->profiles->findProfile($this->supplierId, $profileId);
        self::assertSame('global', $stored['transport_type']);
        self::assertFalse($stored['has_smtp_password']);
        self::assertFalse($stored['has_imap_password']);
    }

    public function testRejectsInvalidEmail(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->profiles->createProfile($this->supplierId, [
            'name' => 'Invalid',
            'code' => 'itest_invalid_' . bin2hex(random_bytes(4)),
            'from_email' => 'not-an-email',
        ], $this->userId);
    }

    public function testRejectsInactiveDefault(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->profiles->createProfile($this->supplierId, [
            'name' => 'Inactive default',
            'code' => 'itest_inactive_' . bin2hex(random_bytes(4)),
            'from_email' => 'inactive@example.test',
            'is_default' => true,
            'is_active' => false,
        ], $this->userId);
    }

    public function testRejectsEnabledReplyToWithoutEmail(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->profiles->createProfile($this->supplierId, [
            'name' => 'Invalid reply to',
            'code' => 'itest_reply_' . bin2hex(random_bytes(4)),
            'from_email' => 'reply-to-required@example.test',
            'reply_to_enabled' => true,
            'reply_to_name' => 'Reply',
        ], $this->userId);
    }

    public function testRejectsEnabledDkimWithoutCompleteIdentity(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->profiles->createProfile($this->supplierId, [
            'name' => 'Invalid DKIM',
            'code' => 'itest_dkim_' . bin2hex(random_bytes(4)),
            'from_email' => 'dkim-required@example.test',
            'dkim_enabled' => true,
            'dkim_domain' => 'example.test',
        ], $this->userId);
    }

    public function testRejectsEnabledSmtpAuthWithoutPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->profiles->createProfile($this->supplierId, [
            'name' => 'Invalid SMTP auth',
            'code' => 'itest_smtp_invalid_' . bin2hex(random_bytes(4)),
            'from_email' => 'smtp-invalid@example.test',
            'transport_type' => 'smtp',
            'smtp_host' => 'smtp.example.test',
            'smtp_auth_enabled' => true,
            'smtp_username' => 'smtp-user',
        ], $this->userId);
    }

    public function testRejectsEnabledImapSentWithoutPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->profiles->createProfile($this->supplierId, [
            'name' => 'Invalid IMAP Sent',
            'code' => 'itest_imap_invalid_' . bin2hex(random_bytes(4)),
            'from_email' => 'imap-invalid@example.test',
            'imap_sent_enabled' => true,
            'imap_host' => 'imap.example.test',
            'imap_username' => 'imap-user',
            'imap_folder' => 'Sent',
        ], $this->userId);
    }
}
