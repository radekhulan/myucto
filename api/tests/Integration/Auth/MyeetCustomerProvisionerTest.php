<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Auth;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\PermissionResolver;
use MyInvoice\Service\Auth\MyeetCustomerProvisioner;
use MyInvoice\Service\Auth\Oidc\ExternalIdentityRepository;
use MyInvoice\Service\Auth\PasswordHasher;
use MyInvoice\Service\License\LicenseCapacityGate;
use MyInvoice\Service\License\LicenseClient;
use MyInvoice\Service\License\LicenseCompanyLimitExceeded;
use MyInvoice\Service\License\LicenseService;
use MyInvoice\Service\License\LicenseTokenVerifier;
use MyInvoice\Service\License\PayrollUsagePolicy;
use MyInvoice\Service\License\SeatPolicy;
use MyInvoice\Service\Setup\PasswordSetupLinkIssuer;
use MyInvoice\Service\Supplier\SupplierCreator;
use MyInvoice\Service\Tenant\MyeetCompanyAccess;
use MyInvoice\Tests\Support\LicenseTokenTrait;
use Symfony\Component\Clock\NativeClock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Založení firmy MyEET po zaplacení: role správce firmy,
 * předběžná licence do první synchronizace a kapacita licence instance.
 *
 * Spustit: vendor/bin/phpunit --filter=MyeetCustomerProvisionerTest
 */
#[Group('integration')]
final class MyeetCustomerProvisionerTest extends TestCase
{
    use LicenseTokenTrait;

    private ContainerInterface $container;
    private Connection $db;
    private LicenseService $license;
    private MyeetCustomerProvisioner $provisioner;
    private string $instanceId;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(Bootstrap::rootDir() . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        if (!$this->db->hasTable('myeet_checkouts') || !$this->db->hasColumn('myeet_checkouts', 'license_readonly_until')) {
            self::fail('Chybí migrace MyEET — testovací DB není aktuální.');
        }
        $this->license = new LicenseService(
            $this->db,
            new Config(['license' => ['public_key' => $this->licensePublicKeyBase64()]]),
            new LicenseTokenVerifier(),
            $this->createStub(LicenseClient::class),
        );
        $seats = new SeatPolicy($this->db);
        $this->provisioner = new MyeetCustomerProvisioner(
            $this->db,
            $this->container->get(SupplierCreator::class),
            new LicenseCapacityGate($this->db, $this->license, $seats, new PayrollUsagePolicy($this->db)),
            $this->container->get(PasswordHasher::class),
            $this->container->get(PasswordSetupLinkIssuer::class),
            $this->container->get(ExternalIdentityRepository::class),
            $this->license,
            $seats,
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
            $this->license->forgetCachedRow();
        }
    }

    public function testNewCustomerAdministersOnlyTheirCompanyAndMayIssueApiTokens(): void
    {
        $this->setToken(['users' => 100000, 'max_companies' => 100000]);
        $order = $this->order();

        $activation = $this->provisioner->provision($order, null, true);

        self::assertNotNull($activation);
        $pdo = $this->db->pdo();
        $admin = (int) $pdo->query("SELECT id FROM roles WHERE system_key = 'admin' AND role_type = 'staff'")->fetchColumn();
        $user = $pdo->prepare('SELECT role, role_id FROM users WHERE id = ?');
        $user->execute([$activation['user_id']]);
        self::assertSame(['role' => 'admin', 'role_id' => $admin], array_map(
            static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v,
            $user->fetch(\PDO::FETCH_ASSOC),
        ));
        $memberships = $pdo->prepare('SELECT supplier_id, role_id FROM user_suppliers WHERE user_id = ?');
        $memberships->execute([$activation['user_id']]);
        self::assertSame([[(int) $activation['supplier_id'], $admin]], array_map(
            static fn (array $r): array => [(int) $r['supplier_id'], (int) $r['role_id']],
            $memberships->fetchAll(\PDO::FETCH_ASSOC),
        ));

        $role = $this->container->get(PermissionResolver::class)->forRoleId($admin);
        self::assertTrue($role->level('profile.tokens')->allows(AccessLevel::WRITE), 'Přihlášení heslem v aplikaci vyžaduje právo vytvářet API tokeny.');
        self::assertFalse($role->canCreateSupplier(), 'Zákazník MyEET nesmí zakládat další firmy.');
    }

    public function testPaidOrderIsUsableBeforeFirstLicenceSync(): void
    {
        $this->setToken(['users' => 100000, 'max_companies' => 100000]);

        $activation = $this->provisioner->provision($this->order(), null, true);

        $access = (new MyeetCompanyAccess($this->db, new Config(['myeet' => ['sale_managed' => true]]), new NativeClock()))
            ->license((int) $activation['supplier_id']);
        self::assertNotNull($access);
        self::assertEqualsWithDelta(time() + MyeetCustomerProvisioner::PROVISIONAL_LICENSE_SECONDS, $access['valid_until'], 60);
        self::assertSame(0, $access['readonly_until']);

        self::assertTrue($this->provisioner->recordLicense(
            $activation['order_id'], (int) $activation['user_id'], (int) $activation['supplier_id'], time() + 365 * 86400, 1,
        ), 'První synchronizace z prodeje předběžnou platnost přepíše.');
    }

    public function testFullCompanyLimitStopsRegistrationBeforePayment(): void
    {
        $this->setToken(['users' => 100000, 'max_companies' => $this->companies()]);
        $order = $this->order();

        self::assertFalse($this->provisioner->canRegister($order['email'], $order['company']['ico'], null));
    }

    public function testFullSeatLimitStopsRegistrationBeforePayment(): void
    {
        $this->setToken(['users' => (new SeatPolicy($this->db))->countActiveSeats(), 'max_companies' => 100000]);
        $order = $this->order();

        self::assertFalse($this->provisioner->canRegister($order['email'], $order['company']['ico'], null));
    }

    public function testConflictReasonNamesTakenCompanyAndExistingAccount(): void
    {
        $this->setToken(['users' => 100000, 'max_companies' => 100000]);
        $order = $this->order();
        $this->provisioner->provision($order, null, true);

        self::assertSame('company', $this->provisioner->registrationConflict('jiny-' . $order['email'], $order['company']['ico'], null));
        self::assertSame('account', $this->provisioner->registrationConflict($order['email'], $this->order()['company']['ico'], null));
        self::assertNull($this->provisioner->registrationConflict('jiny-' . $order['email'], $this->order()['company']['ico'], null));
    }

    public function testSecondCompanyIsAssignedToTheVerifiedAccountWithoutTakingAnotherSeat(): void
    {
        $this->setToken(['users' => 100000, 'max_companies' => 100000]);
        $first = $this->order();
        $firstActivation = $this->provisioner->provision($first, null, true);
        self::assertNotNull($firstActivation);
        $userId = $firstActivation['user_id'];
        $seatCount = (new SeatPolicy($this->db))->countActiveSeats();
        $this->setToken(['users' => $seatCount, 'max_companies' => 100000]);

        $second = $this->order();
        $second['email'] = $first['email'];
        self::assertSame('account', $this->provisioner->registrationConflict($second['email'], $second['company']['ico'], null, $userId + 1));
        self::assertNull($this->provisioner->provision($second, null, true));
        self::assertTrue($this->provisioner->canRegister($second['email'], $second['company']['ico'], null, $userId));

        $secondActivation = $this->provisioner->provision($second, null, true, $userId);
        self::assertNotNull($secondActivation);
        self::assertSame($userId, $secondActivation['user_id']);
        self::assertNotSame($firstActivation['supplier_id'], $secondActivation['supplier_id']);
        self::assertSame($seatCount, (new SeatPolicy($this->db))->countActiveSeats());
        self::assertSame($secondActivation['supplier_id'], (int) $this->provisioner->provision($second, null, true, $userId)['supplier_id']);
        self::assertSame('company', $this->provisioner->registrationConflict($second['email'], $second['company']['ico'], null, $userId));

        $memberships = $this->db->pdo()->prepare('SELECT supplier_id FROM user_suppliers WHERE user_id = ? ORDER BY supplier_id');
        $memberships->execute([$userId]);
        self::assertSame([$firstActivation['supplier_id'], $secondActivation['supplier_id']], array_map('intval', $memberships->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testFreeCapacityAllowsRegistration(): void
    {
        $this->setToken(['users' => 100000, 'max_companies' => 100000]);
        $order = $this->order();

        self::assertTrue($this->provisioner->canRegister($order['email'], $order['company']['ico'], null));
    }

    public function testCompanyLimitReachedAfterPaymentCreatesNothing(): void
    {
        $this->setToken(['users' => 100000, 'max_companies' => $this->companies()]);
        $order = $this->order();

        try {
            $this->provisioner->provision($order, null, true);
            self::fail('Nad limitem firem se zákazník nesmí založit.');
        } catch (LicenseCompanyLimitExceeded) {
        }

        $user = $this->db->pdo()->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
        $user->execute([$order['email']]);
        self::assertSame(0, (int) $user->fetchColumn());
        $checkout = $this->db->pdo()->prepare('SELECT COUNT(*) FROM myeet_checkouts WHERE order_id = ?');
        $checkout->execute([$order['order_id']]);
        self::assertSame(0, (int) $checkout->fetchColumn());
    }

    private function companies(): int
    {
        return (int) $this->db->pdo()->query('SELECT COUNT(*) FROM supplier')->fetchColumn();
    }

    /** @return array<string, mixed> */
    private function order(): array
    {
        do {
            $ico = (string) random_int(10000000, 99999999);
            $exists = $this->db->pdo()->prepare('SELECT 1 FROM supplier WHERE ic = ?');
            $exists->execute([$ico]);
        } while ($exists->fetchColumn() !== false);

        return [
            'order_id' => 'ME' . bin2hex(random_bytes(12)),
            'payment_id' => (string) random_int(1000000000, 9999999999),
            'amount_minor' => 99000,
            'currency' => 'CZK',
            'sandbox' => true,
            'paid_at' => gmdate(DATE_ATOM),
            'product' => 'MyEET',
            'identity' => null,
            'company' => [
                'name' => 'Testovací řemeslník s.r.o.',
                'ico' => $ico,
                'dic' => '',
                'street' => 'Testovací 1',
                'city' => 'Praha',
                'zip' => '11000',
                'country' => 'CZ',
            ],
            'email' => 'myeet-' . bin2hex(random_bytes(6)) . '@example.test',
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function setToken(array $overrides): void
    {
        $token = $this->signLicenseToken(array_merge([
            'lic' => 1,
            'iid' => $this->instanceId,
            'tier' => 'single',
            'users' => 3,
            'max_companies' => 5,
            'valid_until' => time() + 86400,
            'status' => 'ok',
            'nonce' => 'nonce-' . bin2hex(random_bytes(4)),
            'params' => (object) [],
        ], $overrides));
        $this->db->pdo()->prepare(
            'UPDATE license SET license_key = ?, token = ?, token_payload = NULL WHERE id = 1'
        )->execute(['MYU-TEST-0001-AAAA', $token]);
        $this->license->forgetCachedRow();
    }
}
