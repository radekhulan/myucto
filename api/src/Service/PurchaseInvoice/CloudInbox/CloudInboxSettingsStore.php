<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Auth\SecretEncryption;
use PDO;

final class CloudInboxSettingsStore
{
    public function __construct(private readonly Connection $db, private readonly SecretEncryption $crypto) {}

    public function find(int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM purchase_invoice_cloud_settings WHERE supplier_id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;

        $row['config'] = json_decode($row['config_json'], true, flags: JSON_THROW_ON_ERROR);
        $row['resolved'] = $row['resolved_json'] === null ? null : json_decode($row['resolved_json'], true, flags: JSON_THROW_ON_ERROR);

        return $row;
    }

    /** @return list<int> */
    public function enabledSuppliers(): array
    {
        return array_map('intval', $this->db->pdo()->query(
            'SELECT supplier_id FROM purchase_invoice_cloud_settings WHERE enabled = 1 ORDER BY supplier_id'
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    public function replace(int $supplierId, string $revision, array $config, ?string $encrypted): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_cloud_settings (supplier_id, revision, config_json, credential_enc)
             VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE revision = VALUES(revision), config_json = VALUES(config_json),
                credential_enc = VALUES(credential_enc), resolved_json = NULL, verified_at = NULL, enabled = 0, paused = 0'
        )->execute([$supplierId, $revision, json_encode($config, JSON_THROW_ON_ERROR), $encrypted]);
    }

    public function verified(int $supplierId, array $resolved, ?string $encrypted): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_cloud_settings SET resolved_json = ?, credential_enc = ?, verified_at = CURRENT_TIMESTAMP
              WHERE supplier_id = ?'
        )->execute([json_encode($resolved, JSON_THROW_ON_ERROR), $encrypted, $supplierId]);
    }

    public function enable(int $supplierId, bool $enabled): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_cloud_settings
                SET paused = IF(?, 0, enabled OR paused), enabled = ?
              WHERE supplier_id = ?'
        )->execute([(int) $enabled, (int) $enabled, $supplierId]);
    }

    public function delete(int $supplierId, string $revision, string $domain, string $provider): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'DELETE settings, login FROM purchase_invoice_cloud_settings settings
               LEFT JOIN oauth_sessions login ON login.supplier_id = settings.supplier_id AND login.domain = ?
                 AND login.provider = ? AND login.subject_id = settings.supplier_id
              WHERE settings.supplier_id = ? AND settings.revision = ?'
        );
        $stmt->execute([$domain, $provider, $supplierId, $revision]);

        return $stmt->rowCount() > 0;
    }

    public function rotate(int $supplierId, string $revision, #[\SensitiveParameter] string $refreshToken): void
    {
        $stmt = $this->db->pdo()->prepare('UPDATE purchase_invoice_cloud_settings SET credential_enc = ? WHERE supplier_id = ? AND revision = ?');
        $stmt->execute([$this->encrypt($supplierId, $revision, ['refresh_token' => $refreshToken]), $supplierId, $revision]);
        if ($stmt->rowCount() !== 1) throw new CloudInboxRemoteException('credential_rotation_failed');
    }

    public function encrypt(int $supplierId, string $revision, #[\SensitiveParameter] array $credentials): string
    {
        return $this->crypto->encryptFor(json_encode($credentials, JSON_THROW_ON_ERROR), $this->context($supplierId, $revision));
    }

    public function credentials(#[\SensitiveParameter] array $row): array
    {
        if ($row['credential_enc'] === null) return [];

        return json_decode($this->crypto->decryptFor($row['credential_enc'],
            $this->context((int) $row['supplier_id'], $row['revision'])), true, flags: JSON_THROW_ON_ERROR);
    }

    private function context(int $supplierId, string $revision): string
    {
        return "purchase-cloud-settings:{$supplierId}:{$revision}";
    }
}
