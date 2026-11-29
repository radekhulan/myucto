<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Infrastructure\Config;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Auth\SystemWriteTokenFeature;
use PHPUnit\Framework\TestCase;

final class ConfigEnvOverridesTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = sys_get_temp_dir() . '/myinvoice-config-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0700, true);
        file_put_contents($this->tmpDir . '/cfg.php', <<<'PHP'
<?php
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'myinvoice',
        'user' => 'root',
        'pass' => 'root',
    ],
    'redis' => [
        'enabled' => false,
        'host' => '127.0.0.1',
        'port' => 6379,
    ],
];
PHP);
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
                continue;
            }
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }

        @unlink($this->tmpDir . '/cfg.php');
        @rmdir($this->tmpDir);

        parent::tearDown();
    }

    public function testMobileOidcRequiresExplicitEnablement(): void
    {
        $variable = 'MYINVOICE_AUTH_MOBILE_OIDC_ENABLED';
        $this->unsetEnv($variable);
        self::assertFalse(Config::load($this->tmpDir)->get('auth.mobile_oidc.enabled', false));
        $this->setEnv($variable, '1');
        self::assertTrue(Config::load($this->tmpDir)->get('auth.mobile_oidc.enabled'));
        $this->setEnv($variable, '0');
        self::assertFalse(Config::load($this->tmpDir)->get('auth.mobile_oidc.enabled'));
    }

    public function testUnresolvedRailwayLikeReferencesAreIgnored(): void
    {
        $this->setEnv('MYSQL_HOST', '${DB_HOST}');
        $this->setEnv('MYSQL_PORT', '${DB_PORT}');
        $this->setEnv('REDIS_URL', '${REDIS_URL}');

        $cfg = Config::load($this->tmpDir);

        self::assertSame('127.0.0.1', $cfg->get('db.host'));
        self::assertSame(3306, $cfg->get('db.port'));
        self::assertSame('127.0.0.1', $cfg->get('redis.host'));
        self::assertSame(6379, $cfg->get('redis.port'));
        self::assertFalse($cfg->get('redis.enabled'));
    }

    public function testSmtpEnvironmentOwnershipMatchesEffectiveOverrides(): void
    {
        foreach (['HOST', 'PORT', 'ENCRYPTION', 'AUTH', 'USER', 'PASS', 'FROM_EMAIL', 'FROM_NAME'] as $key) {
            $this->unsetEnv('MYINVOICE_SMTP_' . $key);
        }
        self::assertFalse(Config::hasEnvironmentOverride('smtp'));
        $this->setEnv('MYINVOICE_SMTP_HOST', '');
        $this->setEnv('MYINVOICE_SMTP_USER', '${SMTP_USER}');
        self::assertFalse(Config::hasEnvironmentOverride('smtp'));
        $this->setEnv('MYINVOICE_SMTP_AUTH', '0');
        self::assertTrue(Config::hasEnvironmentOverride('smtp'));
        $this->unsetEnv('MYINVOICE_SMTP_AUTH');
        $this->setEnv('MYINVOICE_SMTP_HOST', 'relay.example.test');
        self::assertTrue(Config::hasEnvironmentOverride('smtp'));
        self::assertSame('relay.example.test', Config::load($this->tmpDir)->get('smtp.host'));
    }

    public function testValidEnvironmentOverridesStillApply(): void
    {
        $this->setEnv('MYSQL_HOST', 'db.internal');
        $this->setEnv('MYSQL_PORT', '3307');

        $cfg = Config::load($this->tmpDir);

        self::assertSame('db.internal', $cfg->get('db.host'));
        self::assertSame(3307, $cfg->get('db.port'));
    }

    public function testSessionLockDefaultsToDisabledWithoutExplicitConfiguration(): void
    {
        $this->unsetEnv('MYINVOICE_SESSION_LOCK_AFTER_MINUTES');

        $cfg = Config::load($this->tmpDir);

        self::assertSame(0, $cfg->get('session.lock_after_minutes'));
    }

    public function testEmptyEnvDoesNotOverrideConfig(): void
    {
        // Docker Compose dosadí u `KEY: ${VAR}` prázdný řetězec, když VAR
        // v .env chybí. Takový prázdný override nesmí přebít hodnotu z cfg.php.
        $this->setEnv('MYSQL_HOST', '');
        $this->setEnv('MYSQL_PORT', '');

        $cfg = Config::load($this->tmpDir);

        self::assertSame('127.0.0.1', $cfg->get('db.host'));
        self::assertSame(3306, $cfg->get('db.port'));
    }

    public function testOverdueBoundaryDefaultsToTomorrowAndSupportsBooleanEnv(): void
    {
        $this->unsetEnv('MYINVOICE_OVERDUE_INCLUDES_TODAY');
        self::assertFalse(Config::load($this->tmpDir)->get('invoices.overdue_includes_today'));
        $this->setEnv('MYINVOICE_OVERDUE_INCLUDES_TODAY', 'true');
        self::assertTrue(Config::load($this->tmpDir)->get('invoices.overdue_includes_today'));
        $this->setEnv('MYINVOICE_OVERDUE_INCLUDES_TODAY', 'false');
        self::assertFalse(Config::load($this->tmpDir)->get('invoices.overdue_includes_today'));
    }

    public function testSaveAndPostDefaultsToOffAndCanBeEnabledByEnvironment(): void
    {
        $this->unsetEnv('MYINVOICE_ACCOUNTING_SAVE_AND_POST');
        self::assertFalse(Config::load($this->tmpDir)->get('accounting.save_and_post'));
        $this->setEnv('MYINVOICE_ACCOUNTING_SAVE_AND_POST', '1');
        self::assertTrue(Config::load($this->tmpDir)->get('accounting.save_and_post'));
        $this->setEnv('MYINVOICE_ACCOUNTING_SAVE_AND_POST', '0');
        self::assertFalse(Config::load($this->tmpDir)->get('accounting.save_and_post'));
    }

    public function testScheduledPohodaExportDefaultsToOffAndCanBeEnabledByEnvironment(): void
    {
        $this->unsetEnv('MYINVOICE_SCHEDULED_POHODA_EXPORT');
        self::assertFalse(Config::load($this->tmpDir)->get('export.scheduled_pohoda'));
        $this->setEnv('MYINVOICE_SCHEDULED_POHODA_EXPORT', '1');
        self::assertTrue(Config::load($this->tmpDir)->get('export.scheduled_pohoda'));
        $this->setEnv('MYINVOICE_SCHEDULED_POHODA_EXPORT', '0');
        self::assertFalse(Config::load($this->tmpDir)->get('export.scheduled_pohoda'));
    }

    public function testInvoicePublicLinksDefaultOnAndCanBeDisabledByEnvironment(): void
    {
        $this->unsetEnv('MYINVOICE_INVOICE_PUBLIC_LINKS');
        self::assertTrue(Config::load($this->tmpDir)->get('invoices.public_links'));
        $this->setEnv('MYINVOICE_INVOICE_PUBLIC_LINKS', '0');
        self::assertFalse(Config::load($this->tmpDir)->get('invoices.public_links'));
        $this->setEnv('MYINVOICE_INVOICE_PUBLIC_LINKS', 'true');
        self::assertTrue(Config::load($this->tmpDir)->get('invoices.public_links'));
    }

    public function testSystemWriteTokensDefaultOnAndRespectExplicitOptOut(): void
    {
        $this->unsetEnv('MYINVOICE_API_ALLOW_SYSTEM_WRITE_TOKENS');
        $config = Config::load($this->tmpDir);
        self::assertTrue($config->get('api.allow_system_write_tokens'));
        self::assertTrue(new SystemWriteTokenFeature(new Config([]))->isEnabled());

        $feature = new SystemWriteTokenFeature($config);
        self::assertTrue($feature->appliesTo(['scope' => 'read_write', 'allow_system_write' => true]));
        self::assertFalse($feature->appliesTo(['scope' => 'read_write']));
        self::assertFalse($feature->appliesTo(['scope' => 'read', 'allow_system_write' => true]));
        self::assertFalse($feature->appliesTo(['scope' => 'read_write', 'allow_system_write' => true, 'audience' => 'mcp']));

        file_put_contents($this->tmpDir . '/cfg.php', "<?php return ['api' => ['allow_system_write_tokens' => false]];");
        self::assertFalse(new SystemWriteTokenFeature(Config::load($this->tmpDir))->isEnabled());
        $this->setEnv('MYINVOICE_API_ALLOW_SYSTEM_WRITE_TOKENS', '1');
        self::assertTrue(new SystemWriteTokenFeature(Config::load($this->tmpDir))->isEnabled());
        $this->setEnv('MYINVOICE_API_ALLOW_SYSTEM_WRITE_TOKENS', '0');
        self::assertFalse(new SystemWriteTokenFeature(Config::load($this->tmpDir))->isEnabled());
    }

    public function testEpoTestDefaultsOffAndCanBeEnabledByEnvironment(): void
    {
        $cfg = Config::load($this->tmpDir);
        self::assertFalse($cfg->get('epo_test'));

        $this->setEnv('MYINVOICE_EPO_TEST', 'true');
        $this->setEnv(
            'MYINVOICE_EPO_TEST_RECEIPT_SIGNER_FINGERPRINTS_SHA256',
            str_repeat('a', 64) . ', ' . str_repeat('b', 64),
        );
        $cfg = Config::load($this->tmpDir);
        self::assertTrue($cfg->get('epo_test'));
        self::assertSame(
            [str_repeat('a', 64), str_repeat('b', 64)],
            $cfg->get('epo.test_receipt_signer_fingerprints_sha256'),
        );
    }

    public function testWebAuthnPolicyEnvironmentOverridesApply(): void
    {
        $this->setEnv('MYINVOICE_SESSION_LOCK_AFTER_MINUTES', '30');
        $this->setEnv('MYINVOICE_AUTH_REQUIRE_MFA', 'true');
        $this->setEnv('MYINVOICE_AUTH_MFA_METHODS', ' passkey, totp ');
        $this->setEnv('MYINVOICE_AUTH_PASSWORDLESS_LOGIN', 'true');

        $cfg = Config::load($this->tmpDir);

        self::assertSame(30, $cfg->get('session.lock_after_minutes'));
        self::assertTrue($cfg->get('auth.require_mfa'));
        self::assertSame(['passkey', 'totp'], $cfg->get('auth.allowed_mfa_methods'));
        self::assertTrue($cfg->get('auth.passwordless_login.enabled'));
    }

    public function testPasswordlessLoginDefaultsToDisabled(): void
    {
        $this->unsetEnv('MYINVOICE_AUTH_PASSWORDLESS_LOGIN');

        $cfg = Config::load($this->tmpDir);

        self::assertFalse($cfg->get('auth.passwordless_login.enabled'));
    }

    public function testEntraSkipMfaDefaultsOnAndAcceptsEnvironmentOverride(): void
    {
        $this->unsetEnv('MYINVOICE_OIDC_ENTRA_SKIP_MFA');
        self::assertTrue(Config::load($this->tmpDir)->get('auth.oidc.providers.entra.skip_mfa'));
        $this->setEnv('MYINVOICE_OIDC_ENTRA_SKIP_MFA', '0');
        self::assertFalse(Config::load($this->tmpDir)->get('auth.oidc.providers.entra.skip_mfa'));
        $this->setEnv('MYINVOICE_OIDC_ENTRA_SKIP_MFA', 'true');
        self::assertTrue(Config::load($this->tmpDir)->get('auth.oidc.providers.entra.skip_mfa'));
    }

    public function testInvalidSessionLockEnvironmentOverrideIsPreservedForPolicyValidation(): void
    {
        $this->setEnv('MYINVOICE_SESSION_LOCK_AFTER_MINUTES', '15 minutes');

        $cfg = Config::load($this->tmpDir);

        self::assertSame('15 minutes', $cfg->get('session.lock_after_minutes'));
    }

    private function setEnv(string $name, string $value): void
    {
        if (!array_key_exists($name, $this->envBackup)) {
            $current = getenv($name);
            $this->envBackup[$name] = ($current === false) ? false : $current;
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    private function unsetEnv(string $name): void
    {
        if (!array_key_exists($name, $this->envBackup)) {
            $current = getenv($name);
            $this->envBackup[$name] = ($current === false) ? false : $current;
        }
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }
}
