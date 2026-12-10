<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Auth;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Auth\MfaRecoveryCodeService;
use MyInvoice\Service\Auth\MfaRecoveryInsight;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Data pro obnovu faktoru po přihlášení záložním kódem.
 *
 * Vzniklo z provozu: uživatel s nefunkčním přístupovým klíčem se několik týdnů
 * přihlašoval záložními kódy a nový faktor si nezřídil, dokud mu sada skoro
 * nedošla. Testy hlídají práh docházející sady (včetně nuly), poznání, že si
 * uživatel po přihlášení kódem faktor obnovil, a přehled pro správce.
 */
#[Group('integration')]
final class MfaRecoveryInsightTest extends TestCase
{
    private Connection $db;
    private MfaRecoveryCodeService $codes;
    private MfaRecoveryInsight $insight;
    private ActivityLogger $logger;
    private int $userId = 0;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db = $c->get(Connection::class);
            $this->codes = $c->get(MfaRecoveryCodeService::class);
            $this->insight = $c->get(MfaRecoveryInsight::class);
            $this->logger = $c->get(ActivityLogger::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $roleId = (int) $pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $roleId, 'Testovací DB nemá žádnou roli.');
        $pdo->prepare(
            "INSERT INTO users (email, name, password_hash, role_id, locale, is_active)
             VALUES (?, 'Syntetický uživatel záložních kódů', ?, ?, 'cs', 1)"
        )->execute([
            'recovery-insight-' . bin2hex(random_bytes(6)) . '@example.test',
            password_hash('Synthetic recovery insight password', PASSWORD_DEFAULT),
            $roleId,
        ]);
        $this->userId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->userId > 0) {
            $pdo = $this->db->pdo();
            $pdo->prepare('DELETE FROM activity_log WHERE user_id = ?')->execute([$this->userId]);
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
            $this->db->close();
        }
    }

    public function testLowWatermarkIncludesThreeAndZero(): void
    {
        self::assertTrue(MfaRecoveryInsight::isLow(3));
        self::assertTrue(MfaRecoveryInsight::isLow(0));
        self::assertFalse(MfaRecoveryInsight::isLow(4));
    }

    public function testSummaryFlagsLowCodesOnlyForUserWithMfa(): void
    {
        $issued = $this->codes->generate($this->userId);
        foreach (array_slice($issued, 0, 6) as $code) {
            self::assertTrue($this->codes->consume($this->userId, $code));
        }

        $four = $this->insight->sessionSummary($this->userId, ['auth_method' => 'passkey'], true, false);
        self::assertSame(4, $four['recovery_codes_remaining']);
        self::assertFalse($four['recovery_codes_low'], 'Čtyři kódy ještě nejsou docházející sada.');

        self::assertTrue($this->codes->consume($this->userId, $issued[6]));
        $three = $this->insight->sessionSummary($this->userId, ['auth_method' => 'passkey'], true, false);
        self::assertSame(3, $three['recovery_codes_remaining']);
        self::assertTrue($three['recovery_codes_low']);
        self::assertSame('passkey', $three['auth_method']);
        self::assertNull($three['recovery_login'], 'Session z klíče není přihlášení záložním kódem.');

        $noMfa = $this->insight->sessionSummary($this->userId, ['auth_method' => 'password'], false, false);
        self::assertNull($noMfa['recovery_codes_remaining'], 'Účet bez MFA se na sadu vůbec neptá.');
        self::assertFalse($noMfa['recovery_codes_low']);
    }

    public function testEmptySetForUserWithMfaIsLow(): void
    {
        $summary = $this->insight->sessionSummary($this->userId, ['auth_method' => 'totp'], true, true);

        self::assertSame(0, $summary['recovery_codes_remaining']);
        self::assertTrue($summary['recovery_codes_low'], 'Účet s MFA bez jediného kódu musí dostat varování.');
    }

    public function testRecoverySessionReportsFactorRestoredOnlyAfterNewPasskey(): void
    {
        $this->codes->generate($this->userId);
        $loginAt = gmdate('Y-m-d H:i:s', time() - 60) . '.000000';
        $session = ['auth_method' => 'recovery', 'mfa_verified_at' => $loginAt];

        $before = $this->insight->sessionSummary($this->userId, $session, true, false);
        self::assertNotNull($before['recovery_login']);
        self::assertFalse($before['recovery_login']['factor_restored']);
        self::assertSame(10, $before['recovery_codes_remaining']);

        // Klíč založený PŘED přihlášením (ten nefunkční) obnovu nedokazuje.
        $this->insertPasskey(gmdate('Y-m-d H:i:s', time() - 86400 * 20) . '.000000');
        $old = $this->insight->sessionSummary($this->userId, $session, true, false);
        self::assertFalse($old['recovery_login']['factor_restored']);

        $newId = $this->insertPasskey(gmdate('Y-m-d H:i:s') . '.000000');
        $after = $this->insight->sessionSummary($this->userId, $session, true, false);
        self::assertTrue($after['recovery_login']['factor_restored']);

        // Klíč, který neprošel zkušebním ověřením, server odvolá; obnova to není.
        $this->db->pdo()->prepare('UPDATE webauthn_credentials SET revoked_at = UTC_TIMESTAMP(6) WHERE id = ?')
            ->execute([$newId]);
        $revoked = $this->insight->sessionSummary($this->userId, $session, true, false);
        self::assertFalse($revoked['recovery_login']['factor_restored']);
    }

    public function testRecoverySessionReportsFactorRestoredAfterTotpEnabled(): void
    {
        $loginAt = gmdate('Y-m-d H:i:s', time() - 60) . '.000000';
        $session = ['auth_method' => 'recovery', 'mfa_verified_at' => $loginAt];

        $this->logger->log('auth.totp_enabled', $this->userId, 'user', $this->userId);

        $restored = $this->insight->sessionSummary($this->userId, $session, true, true);
        self::assertTrue($restored['recovery_login']['factor_restored']);

        // Bez aktivního TOTP stará stopa zapnutí nic nedokazuje.
        $disabled = $this->insight->sessionSummary($this->userId, $session, true, false);
        self::assertFalse($disabled['recovery_login']['factor_restored']);

        // Zapnutí před přihlášením záložním kódem se nepočítá.
        $later = ['auth_method' => 'recovery', 'mfa_verified_at' => gmdate('Y-m-d H:i:s', time() + 3600) . '.000000'];
        $notYet = $this->insight->sessionSummary($this->userId, $later, true, true);
        self::assertFalse($notYet['recovery_login']['factor_restored']);
    }

    public function testRecentLoginsCountOnlyRecoveryCodeLogins(): void
    {
        self::assertSame(['count' => 0, 'last_at' => null], $this->insight->recentLogins($this->userId));

        $this->logger->log(MfaRecoveryInsight::LOGIN_ACTION, $this->userId, 'user', $this->userId, ['remaining' => 4]);
        $this->logger->log(MfaRecoveryInsight::LOGIN_ACTION, $this->userId, 'user', $this->userId, ['remaining' => 3]);
        $this->logger->log('auth.recovery_code_used', $this->userId, 'user', $this->userId, ['remaining' => 2]);

        $recent = $this->insight->recentLogins($this->userId);
        self::assertSame(2, $recent['count']);
        self::assertNotNull($recent['last_at']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $recent['last_at']);
        self::assertLessThan(300, abs(time() - (int) strtotime((string) $recent['last_at'])), 'Čas posledního přihlášení musí být v UTC.');

        $all = $this->insight->recentLoginsByUser();
        self::assertSame(2, $all[$this->userId]['count'] ?? null);
    }

    private function insertPasskey(string $createdAtUtc): int
    {
        $credentialId = random_bytes(32);
        $this->db->pdo()->prepare(
            'INSERT INTO webauthn_credentials
                (user_id, credential_id, credential_id_hash, public_key, sign_count, label, created_at)
             VALUES (?, ?, ?, ?, 0, ?, ?)'
        )->execute([
            $this->userId,
            $credentialId,
            hash('sha256', $credentialId, true),
            random_bytes(64),
            'Syntetický klíč',
            $createdAtUtc,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }
}
