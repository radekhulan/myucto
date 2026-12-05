<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Účet a registrovaný klient KB+. Metody nad bank_oauth_sessions slouží jen k dokončení
 * přihlášení zahájených před společnou vrstvou OAuth klienta (oauth_sessions).
 */
final class KbPlusOAuthRepository
{
    public function __construct(private readonly Connection $db) {}

    public function account(int $supplierId, int $currencyId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, supplier_id, code, is_active, account_number, bank_code, iban
               FROM currencies WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $currencyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['supplier_id'] = (int) $row['supplier_id'];
        $row['is_active'] = (bool) $row['is_active'];
        return $row;
    }

    /** @internal Contains encrypted credentials and must never be serialized. */
    public function client(int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT supplier_id, provider, credentials_ciphertext, registered_at
               FROM bank_oauth_clients WHERE supplier_id = ? AND provider = 'kb_plus'"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    public function saveClient(int $supplierId, string $ciphertext, int $userId): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO bank_oauth_clients
                    (supplier_id, provider, credentials_ciphertext, registered_by_user_id, registered_at)
             VALUES (?, 'kb_plus', ?, ?, CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE credentials_ciphertext = VALUES(credentials_ciphertext),
                 registered_by_user_id = VALUES(registered_by_user_id), registered_at = CURRENT_TIMESTAMP"
        )->execute([$supplierId, $ciphertext, $userId]);
    }

    /** Ukončí rozpracované přihlášení účtu z doby před společnou vrstvou OAuth klienta. */
    public function cancelPending(int $supplierId, int $currencyId): void
    {
        $this->db->pdo()->prepare(
            "UPDATE bank_oauth_sessions
                SET status = 'failed', error_code = 'kb_plus_onboarding_restarted', consumed_at = CURRENT_TIMESTAMP(6)
              WHERE supplier_id = ? AND currency_id = ? AND provider = 'kb_plus' AND status = 'pending'"
        )->execute([$supplierId, $currencyId]);
    }

    /** @internal Contains encrypted flow data and must never be serialized. */
    public function claim(string $stateHash, int $supplierId, int $userId, string $stage): ?array
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "UPDATE bank_oauth_sessions SET status = 'processing', consumed_at = CURRENT_TIMESTAMP(6)
                  WHERE state_hash = ? AND supplier_id = ? AND user_id = ? AND provider = 'kb_plus'
                    AND stage = ? AND status = 'pending' AND expires_at > CURRENT_TIMESTAMP(6)"
            );
            $stmt->execute([$stateHash, $supplierId, $userId, $stage]);
            if ($stmt->rowCount() !== 1) {
                if ($own) $pdo->rollBack();
                return null;
            }
            $read = $pdo->prepare(
                'SELECT state_hash, supplier_id, currency_id, user_id, stage, secret_ciphertext
                   FROM bank_oauth_sessions WHERE state_hash = ? FOR UPDATE'
            );
            $read->execute([$stateHash]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if ($own) $pdo->commit();
            if ($row === false) {
                return null;
            }
            $row['supplier_id'] = (int) $row['supplier_id'];
            $row['currency_id'] = (int) $row['currency_id'];
            $row['user_id'] = (int) $row['user_id'];
            return $row;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function finish(string $stateHash, bool $success, ?string $errorCode = null): void
    {
        $this->db->pdo()->prepare(
            "UPDATE bank_oauth_sessions SET status = ?, error_code = ?, consumed_at = COALESCE(consumed_at, CURRENT_TIMESTAMP(6))
              WHERE state_hash = ? AND status = 'processing'"
        )->execute([$success ? 'completed' : 'failed', $errorCode, $stateHash]);
    }

    public function publicStatus(int $supplierId, int $currencyId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT stage, status, error_code, expires_at
               FROM bank_oauth_sessions
              WHERE supplier_id = ? AND currency_id = ? AND provider = 'kb_plus'
           ORDER BY created_at DESC LIMIT 1"
        );
        $stmt->execute([$supplierId, $currencyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        if ($row['status'] === 'pending' && strtotime((string) $row['expires_at']) <= time()) {
            $row['status'] = 'expired';
        }
        return $row;
    }

    public function pendingRegistrations(int $supplierId, int $userId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT state_hash, supplier_id, currency_id, user_id, stage, secret_ciphertext
               FROM bank_oauth_sessions
              WHERE supplier_id = ? AND user_id = ? AND provider = 'kb_plus'
                AND stage = 'registration' AND status = 'pending' AND expires_at > CURRENT_TIMESTAMP(6)
              ORDER BY created_at DESC LIMIT 10"
        );
        $stmt->execute([$supplierId, $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function currencyForState(string $stateHash, int $supplierId, int $userId): ?int
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT currency_id FROM bank_oauth_sessions
              WHERE state_hash = ? AND supplier_id = ? AND user_id = ? AND provider = 'kb_plus'"
        );
        $stmt->execute([$stateHash, $supplierId, $userId]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    /** Aktuálně uložený přístup napojení (ciphertext); null, když napojení přístup nemá. */
    public function connectionCredential(int $supplierId, int $connectionId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT token_ciphertext FROM bank_connections
              WHERE supplier_id = ? AND id = ? AND provider = 'kb_plus' AND token_ciphertext IS NOT NULL"
        );
        $stmt->execute([$supplierId, $connectionId]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    public function replaceConnectionCredential(
        int $supplierId,
        int $connectionId,
        string $ciphertext,
    ): bool {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE bank_connections SET token_ciphertext = ?
              WHERE supplier_id = ? AND id = ? AND provider = 'kb_plus' AND token_ciphertext IS NOT NULL"
        );
        $stmt->execute([$ciphertext, $supplierId, $connectionId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Aktivní účty KB (0100) uvedených firem s jejich napojením; kandidáti propojení
     * dalších účtů ze souhlasu ({@see \MyInvoice\Service\Bank\Connector\KbPlusAccountLinker}).
     *
     * @param list<int> $supplierIds
     * @return list<array{supplier_id:int,currency_id:int,code:string,account_number:string,connection_id:?int,provider:?string,token_ciphertext:?string,disconnected:bool}>
     */
    public function linkableAccounts(array $supplierIds): array
    {
        $supplierIds = array_values(array_unique(array_filter(array_map('intval', $supplierIds), static fn (int $id): bool => $id > 0)));
        if ($supplierIds === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare("SELECT c.supplier_id, c.id, c.code,
                COALESCE(NULLIF(c.account_number, ''), c.iban, '') AS account_number,
                bc.id AS connection_id, bc.provider, bc.token_ciphertext, bc.disconnected_at
            FROM currencies c
            LEFT JOIN bank_connections bc ON bc.currency_id = c.id AND bc.supplier_id = c.supplier_id
            WHERE c.supplier_id IN (" . implode(',', array_fill(0, count($supplierIds), '?')) . ")
              AND c.is_active = 1 AND c.bank_code = '0100'
            ORDER BY c.supplier_id, c.id");
        $stmt->execute($supplierIds);
        return array_map(static fn (array $row): array => [
            'supplier_id' => (int) $row['supplier_id'],
            'currency_id' => (int) $row['id'],
            'code' => strtoupper((string) $row['code']),
            'account_number' => (string) $row['account_number'],
            'connection_id' => $row['connection_id'] === null ? null : (int) $row['connection_id'],
            'provider' => $row['provider'] === null ? null : (string) $row['provider'],
            'token_ciphertext' => $row['token_ciphertext'] === null ? null : (string) $row['token_ciphertext'],
            'disconnected' => $row['disconnected_at'] !== null,
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Napojení KB+ všech firem s uloženým přístupem; pro rozeslání obnoveného tokenu
     * kopiím téhož souhlasu ({@see \MyInvoice\Service\Bank\Connector\KbPlusCredentialVault}).
     *
     * @return list<array{id:int,supplier_id:int,token_ciphertext:string}>
     */
    public function allConnectedCredentials(): array
    {
        $stmt = $this->db->pdo()->query("SELECT id, supplier_id, token_ciphertext FROM bank_connections
            WHERE provider = 'kb_plus' AND token_ciphertext IS NOT NULL ORDER BY id");
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'supplier_id' => (int) $row['supplier_id'], 'token_ciphertext' => (string) $row['token_ciphertext'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []);
    }
}
