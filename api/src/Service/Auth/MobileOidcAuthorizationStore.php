<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class MobileOidcAuthorizationStore
{
    public function __construct(private readonly Connection $db) {}

    public function start(
        string $session, int $userId, int $identityId, int $supplierId,
        string $provider, string $state, string $challenge, string $redirect,
    ): string {
        $pdo = $this->db->pdo();
        $pdo->exec('DELETE FROM mobile_oidc_authorizations WHERE expires_at <= UTC_TIMESTAMP(6) LIMIT 100');
        $id = bin2hex(random_bytes(32));
        $pdo->prepare(
            'INSERT INTO mobile_oidc_authorizations
                (id_hash, session_hash, user_id, external_identity_id, supplier_id, provider, state, code_challenge, redirect_uri, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 5 MINUTE)'
        )->execute([hash('sha256', $id), hash('sha256', $session), $userId, $identityId, $supplierId, $provider, $state, $challenge, $redirect]);
        return $id;
    }

    public function take(string $id, string $session, int $userId, int $identityId): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'DELETE FROM mobile_oidc_authorizations
              WHERE id_hash = ? AND session_hash = ? AND user_id = ? AND external_identity_id = ? AND expires_at > UTC_TIMESTAMP(6)
              RETURNING supplier_id, provider, state, code_challenge, redirect_uri, expires_at'
        );
        $stmt->execute([hash('sha256', $id), hash('sha256', $session), $userId, $identityId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
