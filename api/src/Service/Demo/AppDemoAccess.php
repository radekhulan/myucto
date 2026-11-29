<?php

declare(strict_types=1);

namespace MyInvoice\Service\Demo;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Auth\LoginPolicyService;
use MyInvoice\Service\Auth\MfaPolicyService;
use PDO;

final class AppDemoAccess
{
    private const RECEIPT_PERMISSIONS = ['invoices.create', 'invoices.issue', 'invoices.mark_paid', 'eet.accept_payment'];

    public function __construct(
        private readonly Config $config,
        private readonly Connection $db,
        private readonly MfaPolicyService $mfaPolicy,
        private readonly LoginPolicyService $loginPolicy,
    ) {}

    public function accountId(): int
    {
        return (int) $this->config->get('app_demo.user_id', 0);
    }

    /** @return array{enabled:bool,email?:string,password?:string} */
    public function status(string $host): array
    {
        $supplierId = (int) $this->config->get('app_demo.supplier_id', 0);
        $email = trim((string) $this->config->get('app_demo.email', ''));
        $password = (string) $this->config->get('app_demo.password', '');
        if (!$this->enabledOn($host) || $supplierId <= 0 || $this->accountId() <= 0
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            return ['enabled' => false];
        }

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "SELECT base.id AS base_role, applied.id AS company_role
               FROM users u
               JOIN user_suppliers m ON m.user_id = u.id AND m.supplier_id = :supplier
               JOIN roles base ON base.id = u.role_id
               JOIN roles applied ON applied.id = COALESCE(m.role_id, u.role_id)
              WHERE u.id = :user AND u.email = :email AND u.is_active = 1 AND u.totp_enabled = 0
                AND base.role_type = 'staff' AND base.system_key IS NULL AND base.is_active = 1
                AND applied.role_type = 'staff' AND applied.system_key IS NULL AND applied.is_active = 1
                AND NOT EXISTS (SELECT 1 FROM webauthn_credentials c WHERE c.user_id = u.id AND c.revoked_at IS NULL)
                AND NOT EXISTS (SELECT 1 FROM user_suppliers other WHERE other.user_id = u.id AND other.supplier_id <> m.supplier_id)"
        );
        $stmt->execute(['supplier' => $supplierId, 'user' => $this->accountId(), 'email' => $email]);
        $roles = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$roles || !$this->validPermissions((int) $roles['base_role'], (int) $roles['company_role']) || !$this->sandboxReady($supplierId)) {
            return ['enabled' => false];
        }
        return ['enabled' => true, 'email' => $email, 'password' => $password];
    }

    public function permitsReceipt(string $host, int $supplierId): bool
    {
        return $this->matchesCompany($host, $supplierId) && $this->sandboxReady($supplierId);
    }

    public function matchesCompany(string $host, int $supplierId): bool
    {
        return $supplierId > 0 && $supplierId === (int) $this->config->get('app_demo.supplier_id', 0) && $this->enabledOn($host);
    }

    public function tokenSupplierId(string $host): ?int
    {
        return $this->status($host)['enabled'] ? (int) $this->config->get('app_demo.supplier_id') : null;
    }

    public function lockReceiptEnvironment(PDO $pdo, int $supplierId): bool
    {
        $stmt = $pdo->prepare('SELECT environment FROM eet_settings WHERE supplier_id = ? AND enabled = 1 FOR UPDATE');
        $stmt->execute([$supplierId]);
        return $stmt->fetchColumn() === 'playground';
    }

    private function enabledOn(string $host): bool
    {
        $expectedHost = strtolower(trim((string) $this->config->get('app_demo.expected_host', '')));
        $expectedDatabase = trim((string) $this->config->get('app_demo.expected_database', ''));
        return $this->config->get('app_demo.enabled', false) === true
            && $this->config->get('auth.password_token.enabled', false) === true
            && !$this->config->get('auth.email_otp.enabled', false)
            && !$this->config->get('demo.enabled', false)
            && !$this->loginPolicy->isEnforced() && !$this->mfaPolicy->isRequired()
            && $expectedHost !== '' && $expectedHost === strtolower($host)
            && $expectedHost === strtolower((string) parse_url((string) $this->config->get('app.url', ''), PHP_URL_HOST))
            && $expectedDatabase !== '' && $expectedDatabase === $this->config->get('db.name');
    }

    private function validPermissions(int $baseRole, int $companyRole): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT role_id, permission_key FROM role_permissions WHERE role_id IN (?, ?) AND access_level >= ?'
        );
        $stmt->execute([$baseRole, $companyRole, AccessLevel::WRITE->value]);
        $writes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $writes[(int) $row['role_id']][] = $row['permission_key'];
        }
        $base = $writes[$baseRole] ?? [];
        $company = $writes[$companyRole] ?? [];
        $allowed = [...self::RECEIPT_PERMISSIONS, 'profile.tokens'];
        return in_array('profile.tokens', $base, true)
            && array_diff(self::RECEIPT_PERMISSIONS, $company) === []
            && array_diff([...$base, ...$company], $allowed) === [];
    }

    private function sandboxReady(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM eet_settings s
               JOIN eet_devices d ON d.id = s.default_device_id AND d.supplier_id = s.supplier_id
               JOIN eet_units u ON u.id = d.unit_id AND u.supplier_id = s.supplier_id
              WHERE s.supplier_id = ? AND s.environment = 'playground' AND s.enabled = 1
                AND s.regime = 'standard' AND s.dispatch_blocked = 0
                AND s.active_from <= CURRENT_DATE AND (s.active_to IS NULL OR s.active_to >= CURRENT_DATE)
                AND d.active = 1 AND d.delegation = 'none' AND u.valid_from <= CURRENT_DATE
                AND (u.valid_to IS NULL OR u.valid_to >= CURRENT_DATE)"
        );
        $stmt->execute([$supplierId]);
        return (bool) $stmt->fetchColumn();
    }
}
