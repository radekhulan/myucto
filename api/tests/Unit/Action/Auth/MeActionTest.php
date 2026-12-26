<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Action\Auth;

use MyInvoice\Action\Auth\MeAction;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\LicenseMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\PasskeyCredentialRepository;
use MyInvoice\Repository\UserSupplierRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Security\PermissionResolver;
use MyInvoice\Service\Auth\MfaOfferService;
use MyInvoice\Service\Auth\MfaPolicyService;
use MyInvoice\Service\Auth\SessionLockPolicy;
use MyInvoice\Service\License\LicenseService;
use MyInvoice\Service\License\LicenseState;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

#[AllowMockObjectsWithoutExpectations]
final class MeActionTest extends TestCase
{
    private function supplierAccess(): \MyInvoice\Service\Tenant\SupplierAccessResolver
    {
        $access = $this->createStub(\MyInvoice\Service\Tenant\SupplierAccessResolver::class);
        $access->method('expiredMyeetSupplierIds')->willReturn([]);
        return $access;
    }

    public function testProfileOmitsExpiredCompaniesAndKeepsTheUserProfile(): void
    {
        $statement = $this->createStub(\PDOStatement::class);
        $statement->method('fetchAll')->willReturn([['id' => 12]]);
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        $db = $this->createStub(Connection::class);
        $db->method('hasColumn')->willReturn(true);
        $db->method('pdo')->willReturn($pdo);
        $memberships = $this->createStub(UserSupplierRepository::class);
        $memberships->method('allowedSupplierIds')->willReturn([12]);
        $access = $this->createMock(\MyInvoice\Service\Tenant\SupplierAccessResolver::class);
        $access->expects(self::once())->method('expiredMyeetSupplierIds')->with(self::anything(), [12])->willReturn([12]);
        $role = new EffectiveRole(2, 'Synthetic staff', 'staff', true);
        $permissions = $this->createMock(PermissionResolver::class);
        $permissions->expects(self::never())->method('resolve');
        $permissions->method('resolveDefault')->willReturn($role);
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2026-11-06 12:00:00 UTC'));
        $config = new Config([]);
        $action = new MeAction($db, $config, $memberships, $permissions,
            $this->createStub(LicenseService::class), $this->createStub(PasskeyCredentialRepository::class),
            new MfaPolicyService($config), $this->createStub(MfaOfferService::class),
            new SessionLockPolicy($config), $clock, $access);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/auth/me')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 10, 'name' => 'Synthetic user', 'email' => 'synthetic@example.invalid'])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 12);
        $response = $action($request, (new ResponseFactory())->createResponse());
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $body['suppliers']);
        self::assertSame(0, $body['current_supplier_id']);
        self::assertSame(10, $body['user']['id']);
        self::assertTrue($body['myeet_company_blocked']);
        self::assertFalse($body['myeet_renewal_available']);
    }

    public function testTechnicalProfileDoesNotReadMembershipOrExposeCommercialOrTenantData(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('pdo');
        $db->expects(self::never())->method('hasColumn');
        $memberships = $this->createMock(UserSupplierRepository::class);
        $memberships->expects(self::never())->method('allowedSupplierIds');
        $license = $this->createMock(LicenseService::class);
        $license->expects(self::never())->method('current');
        $role = new EffectiveRole(19, 'Správce instance', 'instance_admin', true, [], 'instance_admin');
        $permissions = $this->createStub(PermissionResolver::class);
        $permissions->method('resolve')->willReturn($role);
        $permissions->method('resolveDefault')->willReturn($role);
        $credentials = $this->createStub(PasskeyCredentialRepository::class);
        $credentials->method('countActiveForUser')->willReturn(1);
        $offers = $this->createStub(MfaOfferService::class);
        $offers->method('shouldOffer')->willReturn(false);
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2026-10-23 12:00:00 UTC'));
        $config = new Config([]);
        $action = new MeAction($db, $config, $memberships, $permissions, $license, $credentials,
            new MfaPolicyService($config), $offers, new SessionLockPolicy($config), $clock, $this->supplierAccess());
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/auth/me')
            ->withAttribute(AuthMiddleware::ATTR_USER, [
                'id' => 19, 'name' => 'Synthetic technician', 'email' => 'tech@example.invalid',
                'role' => 'readonly', 'role_summary' => ['type' => 'instance_admin', 'system_key' => 'instance_admin'],
                'is_instance_admin' => true, 'is_superadmin' => false,
            ])->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 77)
            ->withAttribute(\MyInvoice\Middleware\TenantDomainMiddleware::ATTR_CONTEXT,
                new \MyInvoice\Service\Tenant\TenantDomainContext('custom', 'synthetic.invalid', 'https://synthetic.invalid', 1, 77, 'all'));
        $response = $action($request, (new ResponseFactory())->createResponse());
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($body['user']['is_instance_admin']);
        self::assertFalse($body['user']['is_superadmin']);
        self::assertFalse($body['user']['can_create_supplier']);
        self::assertSame([], $body['suppliers']);
        self::assertSame(0, $body['current_supplier_id']);
        self::assertNull($body['domain_context']);
        self::assertNull($body['license']);
        self::assertSame([], $body['permissions']);
    }

    public function testResponseContainsMfaAndAuthoritativeSessionState(): void
    {
        $supplierStatement = $this->createMock(\PDOStatement::class);
        $supplierStatement->expects(self::once())
            ->method('fetchAll')
            ->with(\PDO::FETCH_ASSOC)
            ->willReturn([]);
        $pdo = $this->createMock(\PDO::class);
        // Instalace bez sloupce rozpisu slevy (2035) dostane volbu vypnutou, dotaz nespadne.
        $pdo->expects(self::once())
            ->method('prepare')
            ->with(self::logicalAnd(
                self::stringContains('0 AS invoice_pdf_show_line_discount'),
                self::stringContains('NULL AS work_report_display_options'),
                self::stringContains('0 AS default_hourly_rate'),
                self::stringContains('1 AS dashboard_work_reports'),
                self::stringContains('0 AS tags_enabled'),
                self::stringContains('0 AS invoice_internal_note_enabled'),
                self::stringContains('NULL AS stock_fifo_from'),
                self::stringContains('NULL AS stock_fifo_accounting_from'),
                self::stringContains('0 AS simplified_no_bank_transfer'),
                self::stringContains('0 AS allow_zero_invoices'),
                self::stringContains('NULL AS payment_gateway_name'),
            ))
            ->willReturn($supplierStatement);
        $db = $this->createMock(Connection::class);
        // Sloupce kontrolované kvůli instalacím pozadu s migrací: OSS, zjednodušený doklad (2037)
        // rozpis slevy na PDF (2035), zobrazení výkazu (2229) a výkazy práce na úvodní stránce
        // (2312), interní štítky (2349), interní poznámka faktury (2479, pět tady záměrně chybí) a našeptávač popisů položek (2480).
        $db->expects(self::exactly(14))->method('hasColumn')
            ->willReturnCallback(static fn (string $table, string $column): bool =>
                $table === 'supplier' && in_array($column, ['oss_enabled', 'simplified_hide_customer_default'], true));
        $db->expects(self::once())->method('pdo')->willReturn($pdo);

        // MyÚčto filtruje firmy podle membershipu; superadmin projde bez omezení.
        $userSuppliers = $this->createMock(UserSupplierRepository::class);
        $permissions = $this->createMock(PermissionResolver::class);
        $permissions->method('resolve')->willReturn(EffectiveRole::denied());
        $permissions->method('resolveDefault')->willReturn(EffectiveRole::denied());
        $license = $this->createMock(LicenseService::class);

        $credentials = $this->createMock(PasskeyCredentialRepository::class);
        $credentials->expects(self::once())
            ->method('countActiveForUser')
            ->with(17)
            ->willReturn(1);
        $clock = $this->createMock(ClockInterface::class);
        $clock->expects(self::once())
            ->method('now')
            ->willReturn(new \DateTimeImmutable('2026-07-24 12:00:00 UTC'));
        $config = new Config([
            'session' => ['lock_after_minutes' => 15],
            'auth' => [
                'require_mfa' => true,
                'require_totp' => false,
                'allowed_mfa_methods' => ['passkey', 'totp'],
            ],
        ]);
        $offers = $this->createMock(MfaOfferService::class);
        $offers->expects(self::once())->method('shouldOffer')->with(17, true)->willReturn(false);
        $action = new MeAction(
            $db,
            $config,
            $userSuppliers,
            $permissions,
            $license,
            $credentials,
            new MfaPolicyService($config),
            $offers,
            new SessionLockPolicy($config),
            $clock,
            $this->supplierAccess(),
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/auth/me')
            ->withAttribute(AuthMiddleware::ATTR_USER, [
                'id' => 17,
                'email' => 'synthetic@example.invalid',
                'name' => 'Synthetic User',
                'role' => 'admin',
                'is_superadmin' => true,
                'locale' => 'cs',
                'totp_enabled' => true,
                'session_lock_after_minutes' => 5,
            ])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, [
                'csrf_token' => str_repeat('b', 64),
                'assurance_level' => 'strong',
                'auth_method' => 'oidc:entra',
                'expires_at' => (string) (new \DateTimeImmutable('2026-07-24 20:00:00 UTC'))->getTimestamp(),
                'last_user_activity_at' => '2026-07-24 11:58:00.000000',
            ])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);

        $request = $request->withAttribute(LicenseMiddleware::ATTR_STATE, new LicenseState(
            state: LicenseState::ACTIVE,
            instanceId: 'synthetic-instance',
            tier: 'single',
            maxCompanies: 1,
            usersLicensed: 3,
            usersActive: 1,
            companiesActive: 1,
            validUntil: 1_800_000_000,
            trialEndsAt: null,
            overageDeadline: null,
            licenseKey: 'MYU-TEST-0001-AAAA',
            lastCheckAt: '2026-07-24 05:00:00',
            lastCheckOk: true,
            subscription: ['state' => 'past_due'],
            commercial: true,
            managed: true,
        ));

        $response = $action($request, (new ResponseFactory())->createResponse());
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['passkey', 'totp'], $body['user']['mfa_methods']);
        self::assertTrue($body['user']['mfa_enabled']);
        self::assertSame(1, $body['user']['passkey_count']);
        self::assertFalse($body['user']['must_setup_mfa']);
        // Nabídka dobrovolného MFA při `require_mfa = true` neexistuje — kdyby ano,
        // nesla by s sebou tlačítko „pokračovat bez ověření".
        self::assertFalse($body['user']['should_offer_mfa']);
        self::assertTrue($body['require_mfa']);
        self::assertSame(['passkey', 'totp'], $body['allowed_mfa_methods']);
        self::assertSame('active', $body['session_state']);
        self::assertSame(5, $body['lock_after_minutes']);
        self::assertSame('2026-07-24T12:00:00.000000Z', $body['server_time']);
        self::assertSame('2026-07-24T12:03:00.000000Z', $body['idle_expires_at']);
        self::assertSame(str_repeat('b', 64), $body['csrf_token']);
        self::assertSame('past_due', $body['license']['subscription_state']);
        // Podle tohohle frontend po vypršení sezení z Entra tiše obnoví přihlášení.
        self::assertSame(['provider' => 'entra', 'expires_at' => '2026-07-24T20:00:00.000000Z'], $body['sso_session']);
        // Banner obnovy faktoru stojí na metodě přihlášení; bez služby přehledu
        // zůstanou údaje o záložních kódech prázdné, ne vymyšlené.
        self::assertSame('oidc:entra', $body['user']['auth_method']);
        self::assertNull($body['user']['recovery_codes_remaining']);
        self::assertFalse($body['user']['recovery_codes_low']);
        self::assertNull($body['user']['recovery_login']);
    }

    /**
     * Bez tohohle pole frontend o dobrovolné nabídce neví a stránka /setup-mfa se
     * při `require_mfa = false` nikdy nezobrazí — přesně stav před opravou.
     */
    public function testUcetBezFaktoruDostaneNabidkuKdyzSeMfaNevynucuje(): void
    {
        $supplierStatement = $this->createMock(\PDOStatement::class);
        $supplierStatement->method('fetchAll')->willReturn([]);
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willReturn($supplierStatement);
        $db = $this->createMock(Connection::class);
        $db->method('hasColumn')->willReturn(true);
        $db->method('pdo')->willReturn($pdo);

        $permissions = $this->createMock(PermissionResolver::class);
        $permissions->method('resolve')->willReturn(EffectiveRole::denied());
        $permissions->method('resolveDefault')->willReturn(EffectiveRole::denied());
        $credentials = $this->createMock(PasskeyCredentialRepository::class);
        $credentials->method('countActiveForUser')->willReturn(0);
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2026-07-24 12:00:00 UTC'));
        $config = new Config([
            'session' => ['lock_after_minutes' => 15],
            'auth' => [
                'require_mfa' => false,
                'require_totp' => false,
                'allowed_mfa_methods' => ['passkey', 'totp'],
            ],
        ]);
        $offers = $this->createMock(MfaOfferService::class);
        $offers->expects(self::once())->method('shouldOffer')->with(17, false)->willReturn(true);

        $action = new MeAction(
            $db,
            $config,
            $this->createMock(UserSupplierRepository::class),
            $permissions,
            $this->createMock(LicenseService::class),
            $credentials,
            new MfaPolicyService($config),
            $offers,
            new SessionLockPolicy($config),
            $clock,
            $this->supplierAccess(),
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/auth/me')
            ->withAttribute(AuthMiddleware::ATTR_USER, [
                'id' => 17,
                'email' => 'synthetic@example.invalid',
                'name' => 'Synthetic User',
                'role' => 'admin',
                'is_superadmin' => true,
                'locale' => 'cs',
                'totp_enabled' => false,
            ])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, [
                'csrf_token' => str_repeat('b', 64),
                'assurance_level' => 'setup',
            ])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);

        $response = $action($request, (new ResponseFactory())->createResponse());
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertTrue($body['user']['should_offer_mfa']);
        // Nabídka NIC neblokuje — `must_setup_mfa` musí zůstat false i pro setup session.
        self::assertFalse($body['user']['must_setup_mfa']);
        self::assertFalse($body['require_mfa']);
        self::assertNull($body['sso_session'], 'Sezení bez poskytovatele identity se tiše neobnovuje.');
    }

    public function testClientAccountDoesNotReceiveSubscriptionState(): void
    {
        $body = $this->meBodyForClient(new Config([
            'auth' => ['allowed_mfa_methods' => ['passkey', 'totp']],
        ]));

        self::assertNull($body['license']['subscription_state']);
    }

    /**
     * Tlačítko Web faktura v detailu faktury se řídí tímhle polem. Chybějící
     * volba v cfg znamená zapnuto, aby se stávajícím instalacím nic nezměnilo.
     */
    public function testInvoicePublicLinksFlagFollowsInstallationConfig(): void
    {
        $default = $this->meBodyForClient(new Config([
            'auth' => ['allowed_mfa_methods' => ['passkey', 'totp']],
        ]));
        $disabled = $this->meBodyForClient(new Config([
            'auth' => ['allowed_mfa_methods' => ['passkey', 'totp']],
            'invoices' => ['public_links' => false],
        ]));

        self::assertTrue($default['invoice_public_links_enabled']);
        self::assertFalse($disabled['invoice_public_links_enabled']);
    }

    /** Tlačítko Uložit a zaúčtovat v editorech faktur: výchozí vypnuto, zapíná ho volba instalace. */
    public function testSaveAndPostFlagFollowsInstallationConfig(): void
    {
        $default = $this->meBodyForClient(new Config([
            'auth' => ['allowed_mfa_methods' => ['passkey', 'totp']],
        ]));
        $enabled = $this->meBodyForClient(new Config([
            'auth' => ['allowed_mfa_methods' => ['passkey', 'totp']],
            'accounting' => ['save_and_post' => true],
        ]));

        self::assertFalse($default['save_and_post_enabled']);
        self::assertTrue($enabled['save_and_post_enabled']);
    }

    /** Automatický export do Pohody: výchozí vypnuto, zapíná ho volba instalace export.scheduled_pohoda. */
    public function testScheduledPohodaExportFlagFollowsInstallationConfig(): void
    {
        $default = $this->meBodyForClient(new Config([
            'auth' => ['allowed_mfa_methods' => ['passkey', 'totp']],
        ]));
        $enabled = $this->meBodyForClient(new Config([
            'auth' => ['allowed_mfa_methods' => ['passkey', 'totp']],
            'export' => ['scheduled_pohoda' => true],
        ]));

        self::assertFalse($default['scheduled_pohoda_export_enabled']);
        self::assertTrue($enabled['scheduled_pohoda_export_enabled']);
    }

    /** @return array<string,mixed> */
    private function meBodyForClient(Config $config): array
    {
        $db = $this->createMock(Connection::class);
        $userSuppliers = $this->createMock(UserSupplierRepository::class);
        $userSuppliers->method('allowedSupplierIds')->willReturn([]);
        $permissions = $this->createMock(PermissionResolver::class);
        $clientRole = new EffectiveRole(9, 'Klient', 'client', true);
        $permissions->method('resolve')->willReturn($clientRole);
        $permissions->method('resolveDefault')->willReturn($clientRole);
        $credentials = $this->createMock(PasskeyCredentialRepository::class);
        $credentials->method('countActiveForUser')->willReturn(0);
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2026-07-24 12:00:00 UTC'));
        $action = new MeAction(
            $db,
            $config,
            $userSuppliers,
            $permissions,
            $this->createMock(LicenseService::class),
            $credentials,
            new MfaPolicyService($config),
            $this->createMock(MfaOfferService::class),
            new SessionLockPolicy($config),
            $clock,
            $this->supplierAccess(),
        );
        $state = new LicenseState(
            state: LicenseState::ACTIVE,
            instanceId: 'synthetic-instance',
            tier: 'single',
            maxCompanies: 1,
            usersLicensed: 3,
            usersActive: 1,
            companiesActive: 1,
            validUntil: 1_800_000_000,
            trialEndsAt: null,
            overageDeadline: null,
            licenseKey: 'MYU-TEST-0001-AAAA',
            lastCheckAt: '2026-07-24 05:00:00',
            lastCheckOk: true,
            subscription: ['state' => 'past_due'],
            commercial: true,
            managed: true,
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/auth/me')
            ->withAttribute(AuthMiddleware::ATTR_USER, [
                'id' => 42,
                'role_summary' => ['id' => 9, 'name' => 'Klient', 'type' => 'client'],
                'is_superadmin' => false,
                'totp_enabled' => false,
            ])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => str_repeat('c', 64)])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0)
            ->withAttribute(LicenseMiddleware::ATTR_STATE, $state);

        $response = $action($request, (new ResponseFactory())->createResponse());

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
