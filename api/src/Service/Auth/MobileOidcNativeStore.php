<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Nonce a jednorázové autorizace nativního přihlášení v mobilní aplikaci.
 * V databázi je jen SHA-256 hodnot, které dostal klient: únik tabulky
 * nedá do ruky nic, co by šlo poslat na API.
 */
final class MobileOidcNativeStore
{
    public const NONCE_TTL = 300;
    public const AUTHORIZATION_TTL = 300;
    public const MAX_FAILED_ATTEMPTS = 5;

    public function __construct(private readonly Connection $db) {}

    public function issueNonce(string $provider): string
    {
        $pdo = $this->db->pdo();
        $pdo->exec('DELETE FROM mobile_oidc_nonces WHERE expires_at <= UTC_TIMESTAMP(6) LIMIT 100');
        $nonce = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pdo->prepare('INSERT INTO mobile_oidc_nonces (nonce_hash, provider, expires_at)
            VALUES (?, ?, UTC_TIMESTAMP(6) + INTERVAL ' . self::NONCE_TTL . ' SECOND)')
            ->execute([hash('sha256', $nonce), $provider]);
        return $nonce;
    }

    /** Spotřebuje nonce vydané pro poskytovatele. Podruhé, po vypršení a pro jiného poskytovatele vrátí false. */
    public function consumeNonce(string $nonce, string $provider): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $nonce) !== 1) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare(
            'DELETE FROM mobile_oidc_nonces WHERE nonce_hash = ? AND provider = ? AND expires_at > UTC_TIMESTAMP(6)'
        );
        $stmt->execute([hash('sha256', $nonce), $provider]);
        return $stmt->rowCount() === 1;
    }

    public function startAuthorization(int $userId, int $identityId, string $provider): string
    {
        $pdo = $this->db->pdo();
        $pdo->exec('DELETE FROM mobile_oidc_native_authorizations WHERE expires_at <= UTC_TIMESTAMP(6) - INTERVAL 1 DAY LIMIT 100');
        $id = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO mobile_oidc_native_authorizations (id_hash, user_id, external_identity_id, provider, expires_at)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL ' . self::AUTHORIZATION_TTL . ' SECOND)')
            ->execute([hash('sha256', $id), $userId, $identityId, $provider]);
        return $id;
    }

    /**
     * Zamkne autorizaci v otevřené transakci. Vrací řádek s `expired`
     * a `used`, nebo null pro neznámou autorizaci.
     *
     * @return array<string,mixed>|null
     */
    public function lockAuthorization(PDO $pdo, string $id): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) {
            return null;
        }
        $stmt = $pdo->prepare(
            'SELECT id_hash, user_id, external_identity_id, provider, failed_attempts, used_at,
                    expires_at <= UTC_TIMESTAMP(6) AS expired
               FROM mobile_oidc_native_authorizations WHERE id_hash = ? FOR UPDATE'
        );
        $stmt->execute([hash('sha256', $id)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    public function markUsed(PDO $pdo, string $idHash, ?string $stepUpMethod): void
    {
        $pdo->prepare('UPDATE mobile_oidc_native_authorizations SET used_at = UTC_TIMESTAMP(6), step_up_method = ? WHERE id_hash = ?')
            ->execute([$stepUpMethod, $idHash]);
    }

    /** Neúspěšné dodatečné ověření. Po {@see MAX_FAILED_ATTEMPTS} pokusech autorizace vyprší. */
    public function recordFailure(PDO $pdo, string $idHash): void
    {
        $pdo->prepare('UPDATE mobile_oidc_native_authorizations
                SET expires_at = IF(failed_attempts + 1 >= ?, UTC_TIMESTAMP(6), expires_at),
                    failed_attempts = failed_attempts + 1
              WHERE id_hash = ?')
            ->execute([self::MAX_FAILED_ATTEMPTS, $idHash]);
    }
}
