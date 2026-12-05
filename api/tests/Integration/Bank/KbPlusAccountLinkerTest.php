<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\BankConnectionRepository;
use MyInvoice\Repository\KbPlusOAuthRepository;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Bank\Connector\BankConnectorCallGuard;
use MyInvoice\Service\Bank\Connector\KbPlusAccountLinker;
use MyInvoice\Service\Bank\Connector\KbPlusApiClient;
use MyInvoice\Service\Bank\Connector\KbPlusCredentialVault;
use MyInvoice\Service\OAuth\OAuthClientFlow;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Jeden souhlas KB+ pokrývá víc účtů, často i účty dalších firem. Po připojení jednoho účtu
 * dostanou kopii přístupu ostatní účty ze souhlasu: další účty firmy a účty firem, kde smí
 * uživatel, který souhlas udělil, spravovat bankovní účty. Účet s vlastním souhlasem zůstává.
 */
#[Group('integration')]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class KbPlusAccountLinkerTest extends TestCase
{
    use IsolatedSupplierTrait;

    private ContainerInterface $container;
    private Connection $db;
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
            $this->pdo = $this->db->pdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        if ($this->container->get(SecretEncryption::class)->validateKey() !== null) {
            $this->markTestSkipped('Chybí šifrovací klíč aplikace.');
        }
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testLinksAllAccountsOfTheConsentWhereTheUserMayManageBankAccounts(): void
    {
        $source = (int) ($this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($source === 0) $this->markTestSkipped('Testovací DB nemá firmu.');
        $owner = $this->createIsolatedSupplier($this->pdo, $source);
        $other = $this->createIsolatedSupplier($this->pdo, $source);
        $foreign = $this->createIsolatedSupplier($this->pdo, $source);

        $primaryCurrency = $this->account($owner, '1000000005');
        $sibling = $this->account($owner, '1000000013');
        $notInConsent = $this->account($owner, '1000000064');
        $otherFirm = $this->account($other, '1000000021');
        $foreignFirm = $this->account($foreign, '1000000048');
        $ownConsent = $this->account($other, '1000000056');

        $vault = new KbPlusCredentialVault($this->createStub(KbPlusApiClient::class), new KbPlusOAuthRepository($this->db),
            $this->container->get(SecretEncryption::class), $this->container->get(OAuthClientFlow::class));
        $connections = $this->container->get(BankConnectionRepository::class);
        $primaryConnection = $connections->ensure($owner, $primaryCurrency, 'kb_plus');
        $primary = $this->access($owner, $primaryConnection, 'CZ1801000000001000000005', 'consent-client', 'refresh-new');
        $this->store($vault, $owner, $primaryConnection, $primary);
        $separateConnection = $connections->ensure($other, $ownConsent, 'kb_plus');
        $this->store($vault, $other, $separateConnection,
            $this->access($other, $separateConnection, 'CZ9601000000001000000056', 'own-client', 'own-refresh'));

        $authorization = $this->createMock(CrossSupplierAuthorization::class);
        $authorization->method('suppliersAllowingForUser')->willReturn([$owner, $other]);
        $linker = new KbPlusAccountLinker(new KbPlusOAuthRepository($this->db), $connections, $vault,
            $this->container->get(SecretEncryption::class), $this->container->get(BankConnectorCallGuard::class), $authorization);

        $remote = array_map(static fn (string $iban): array => ['accountId' => 'acc-' . substr($iban, -4), 'iban' => $iban, 'currency' => 'CZK'],
            ['CZ1801000000001000000005', 'CZ9301000000001000000013', 'CZ7101000000001000000021', 'CZ2101000000001000000048',
                'CZ9601000000001000000056']);
        $results = [];
        foreach ($linker->link($primary, $remote, 1) as $row) $results[$row['currency_id']] = $row['status'];

        self::assertSame(KbPlusAccountLinker::LINKED, $results[$sibling] ?? null, 'Další účet firmy ze souhlasu');
        self::assertSame(KbPlusAccountLinker::LINKED, $results[$otherFirm] ?? null, 'Účet jiné firmy, kterou uživatel spravuje');
        self::assertSame(KbPlusAccountLinker::NOT_IN_CONSENT, $results[$notInConsent] ?? null);
        self::assertSame(KbPlusAccountLinker::SEPARATE_CONSENT, $results[$ownConsent] ?? null, 'Vlastní souhlas účtu zůstává');
        self::assertArrayNotHasKey($foreignFirm, $results, 'Firma, kde uživatel bankovní účty nespravuje, se nepropojí.');

        $copy = $this->stored($vault, $other, $otherFirm);
        self::assertSame($owner, $copy['consent_supplier_id'], 'Kopie nese firmu, která souhlas udělila.');
        self::assertSame('CZ7101000000001000000021', $copy['account_iban']);
        self::assertTrue($copy['broker']);
        self::assertTrue(KbPlusCredentialVault::sameConsent($copy, $primary));
        self::assertArrayNotHasKey('consent_supplier_id', $this->stored($vault, $owner, $sibling));

        $again = [];
        foreach ($linker->link($primary, $remote, 1) as $row) $again[$row['currency_id']] = $row['status'];
        self::assertSame(KbPlusAccountLinker::ALREADY_LINKED, $again[$sibling] ?? null);
    }

    private function account(int $supplierId, string $number): int
    {
        $this->pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default,
                account_number, bank_code) VALUES (?, 'CZK', 'Kč', 'Kč', 'Test', 'Test', 2, 1, 0, ?, '0100')")
            ->execute([$supplierId, $number]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function access(int $supplierId, int $connectionId, string $iban, string $clientId, string $refresh): array
    {
        return ['version' => 1, 'supplier_id' => $supplierId, 'connection_id' => $connectionId, 'broker' => true,
            'client_id' => $clientId, 'client_secret' => 'synthetic-secret', 'redirect_uri' => 'https://example.invalid/callback',
            'scope' => 'adaa', 'refresh_token' => $refresh, 'access_token' => 'synthetic-access', 'access_expires_at' => time() + 300,
            'account_id' => 'acc-' . substr($iban, -4), 'account_iban' => $iban, 'account_currency' => 'CZK',
            'call_guard_key' => str_repeat('g', 43), 'api_plan' => 'plus'];
    }

    private function store(KbPlusCredentialVault $vault, int $supplierId, int $connectionId, array $access): void
    {
        $this->pdo->prepare('UPDATE bank_connections SET token_ciphertext = ? WHERE id = ?')->execute([
            $this->container->get(SecretEncryption::class)->encryptFor($vault->encode($access), KbPlusCredentialVault::context($supplierId, $connectionId)),
            $connectionId,
        ]);
    }

    /** @return array<string,mixed> */
    private function stored(KbPlusCredentialVault $vault, int $supplierId, int $currencyId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, token_ciphertext FROM bank_connections WHERE supplier_id = ? AND currency_id = ?');
        $stmt->execute([$supplierId, $currencyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        return $vault->decode($this->container->get(SecretEncryption::class)->decryptFor((string) $row['token_ciphertext'],
            KbPlusCredentialVault::context($supplierId, (int) $row['id'])));
    }
}
