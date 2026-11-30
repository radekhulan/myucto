<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Auth\SecretEncryption;
use PDO;

final class CloudInboxSettingsStore
{
    public function __construct(private readonly Connection $db, private readonly SecretEncryption $crypto) {}

    public function find(int $supplierId, ?string $provider = null): ?array
    {
        if ($provider === null) return $this->forSupplier($supplierId)[0] ?? null;

        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM purchase_invoice_cloud_settings WHERE supplier_id = ? AND provider = ?'
        );
        $stmt->execute([$supplierId, $provider]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::decode($row);
    }

    public function findByRevision(int $supplierId, string $revision): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM purchase_invoice_cloud_settings WHERE supplier_id = ? AND revision = ?'
        );
        $stmt->execute([$supplierId, $revision]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::decode($row);
    }

    public function forSupplier(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM purchase_invoice_cloud_settings WHERE supplier_id = ?
              ORDER BY enabled DESC, verified_at DESC, provider'
        );
        $stmt->execute([$supplierId]);

        return array_map(self::decode(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function decode(array $row): array
    {
        $row['config'] = json_decode($row['config_json'], true, flags: JSON_THROW_ON_ERROR);
        $row['resolved'] = $row['resolved_json'] === null ? null : json_decode($row['resolved_json'], true, flags: JSON_THROW_ON_ERROR);

        return $row;
    }

    /** @return list<array{supplier_id: int, provider: string}> */
    public function enabledSources(): array
    {
        return $this->db->pdo()->query(
            "SELECT settings.supplier_id, settings.provider FROM purchase_invoice_cloud_settings settings
               JOIN supplier ON supplier.id = settings.supplier_id
              WHERE settings.enabled = 1 AND supplier.accounting_enabled = 1 AND supplier.accounting_mode = 'double_entry'
              ORDER BY settings.supplier_id, settings.provider"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function allowsCompany(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM supplier WHERE id = ? AND accounting_enabled = 1 AND accounting_mode = 'double_entry'"
        );
        $stmt->execute([$supplierId]);

        return (bool) $stmt->fetchColumn();
    }

    public function replace(int $supplierId, string $revision, array $config, ?string $encrypted, ?string $previousRevision,
        ?array $resolved = null): void
    {
        $json = json_encode($config, JSON_THROW_ON_ERROR);
        $resolvedJson = $resolved === null ? null : json_encode($resolved, JSON_THROW_ON_ERROR);
        $verified = $resolved !== null;
        if ($previousRevision === null) {
            $this->db->pdo()->prepare(
                'INSERT INTO purchase_invoice_cloud_settings (supplier_id, provider, revision, config_json, credential_enc, resolved_json, verified_at)
                 VALUES (?, ?, ?, ?, ?, ?, IF(?, CURRENT_TIMESTAMP, NULL))'
            )->execute([$supplierId, $config['provider'], $revision, $json, $encrypted, $resolvedJson, (int) $verified]);
            return;
        }

        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_cloud_settings
                SET revision = ?, config_json = ?, credential_enc = ?, resolved_json = ?, verified_at = IF(?, CURRENT_TIMESTAMP, NULL), enabled = 0, paused = 0
              WHERE supplier_id = ? AND provider = ? AND revision = ?'
        )->execute([$revision, $json, $encrypted, $resolvedJson, (int) $verified, $supplierId, $config['provider'], $previousRevision]);
    }

    public function verified(int $supplierId, string $revision, array $resolved, ?string $encrypted): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_cloud_settings SET resolved_json = ?, credential_enc = ?, verified_at = CURRENT_TIMESTAMP
              WHERE supplier_id = ? AND revision = ?'
        )->execute([json_encode($resolved, JSON_THROW_ON_ERROR), $encrypted, $supplierId, $revision]);
    }

    public function enable(int $supplierId, string $revision, bool $enabled): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_cloud_settings
                SET paused = IF(?, 0, enabled OR paused), enabled = ?
              WHERE supplier_id = ? AND revision = ?'
        )->execute([(int) $enabled, (int) $enabled, $supplierId, $revision]);
    }

    /** @param int|null $userId uživatel, podle jehož oprávnění se rozděluje; NULL = vypnuto */
    public function distribute(int $supplierId, string $revision, ?int $userId): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_cloud_settings SET distribute_user_id = ? WHERE supplier_id = ? AND revision = ?'
        )->execute([$userId, $supplierId, $revision]);
    }

    public function delete(int $supplierId, string $revision, string $domain): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'DELETE settings, login FROM purchase_invoice_cloud_settings settings
               LEFT JOIN oauth_sessions login ON login.supplier_id = settings.supplier_id AND login.domain = ?
                 AND login.provider = settings.provider AND login.subject_id = settings.supplier_id
              WHERE settings.supplier_id = ? AND settings.revision = ?'
        );
        $stmt->execute([$domain, $supplierId, $revision]);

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
