<?php

declare(strict_types=1);

namespace MyInvoice\Security;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PermissionResolver
{
    /** @var array<string, EffectiveRole> */
    private array $memo = [];

    public function __construct(
        private readonly Connection $db,
        private readonly SupplierAccessResolver $supplierAccess,
        private readonly PermissionCatalog $catalog,
    ) {}

    public function resolve(Request $request): EffectiveRole
    {
        $roleId = $request->getAttribute(AuthMiddleware::ATTR_API_TOKEN)['role_id'] ?? null;
        $owner = $this->resolveOwner($request);
        if ($roleId === null) {
            return $owner;
        }

        $role = $this->forRoleId($roleId);
        if (!$owner->isActive || (!$owner->isSuperadmin() && $owner->type !== 'staff')
            || !$role->isActive || $role->type !== 'staff' || $role->isCompanyAdmin()) {
            return EffectiveRole::denied();
        }
        $permissions = [];
        foreach ($role->permissions as $key => $level) {
            $permissions[$key] = min($level, $owner->level($key)->value);
        }
        return new EffectiveRole($role->id, $role->name, $role->type, true, $permissions, $role->systemKey);
    }

    private function resolveOwner(Request $request): EffectiveRole
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0) return EffectiveRole::denied();

        if (InstanceAdminRoutePolicy::isTechnicalUser($user)) {
            return $this->resolveDefault($request);
        }

        $isSuperadmin = (bool) ($user['is_superadmin'] ?? false)
            || (($user['role_summary']['type'] ?? null) === 'superadmin')
            || (($user['role_summary']['system_key'] ?? null) === 'superadmin');
        if ($isSuperadmin) {
            return new EffectiveRole(
                (int) ($user['role_id'] ?? ($user['role_summary']['id'] ?? 0)),
                (string) ($user['role_summary']['name'] ?? 'Superadmin'),
                'superadmin',
                true,
                [],
                'superadmin',
            );
        }

        $access = $this->supplierAccess->resolve($request);
        if ($access->denied || $access->supplierId <= 0) return EffectiveRole::denied();

        $defaultRoleId = (int) ($user['role_id'] ?? ($user['role_summary']['id'] ?? 0));
        $roleId = $access->roleIdOverride ?? $defaultRoleId;
        if ($roleId <= 0) return EffectiveRole::denied();

        $key = $userId . ':' . $access->supplierId . ':' . $roleId;
        $resolved = $this->memo[$key] ??= $this->load($roleId);
        if ($access->roleIdOverride !== null) {
            $defaultType = (string) ($user['role_summary']['type'] ?? '');
            if ($resolved->isSuperadmin() || $defaultType === '' || $resolved->type !== $defaultType) {
                return EffectiveRole::denied();
            }
        }
        if (($access->myeetLicense['state'] ?? null) === 'readonly'
            || $request->getAttribute(SupplierScopeMiddleware::ATTR_MYEET_READONLY_SUPPLIER_ID) === $access->supplierId) {
            return new EffectiveRole($resolved->id, 'Pouze čtení', $resolved->type, $resolved->isActive,
                array_map(static fn (int $level): int => min($level, AccessLevel::READ->value), $resolved->permissions),
                $resolved->type === 'staff' ? 'readonly' : null);
        }
        return $resolved;
    }

    public function resolveDefault(Request $request): EffectiveRole
    {
        if (($request->getAttribute(AuthMiddleware::ATTR_API_TOKEN)['role_id'] ?? null) !== null) {
            return EffectiveRole::denied();
        }
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0) return EffectiveRole::denied();

        $roleId = (int) ($user['role_id'] ?? ($user['role_summary']['id'] ?? 0));
        if (InstanceAdminRoutePolicy::isTechnicalUser($user)) {
            $role = $roleId > 0 ? $this->load($roleId) : EffectiveRole::denied();
            return $role->isInstanceAdmin() ? $role : EffectiveRole::denied();
        }
        $isSuperadmin = (bool) ($user['is_superadmin'] ?? false)
            || (($user['role_summary']['type'] ?? null) === 'superadmin')
            || (($user['role_summary']['system_key'] ?? null) === 'superadmin');
        if ($isSuperadmin) {
            return new EffectiveRole(
                $roleId,
                (string) ($user['role_summary']['name'] ?? 'Superadmin'),
                'superadmin',
                true,
                [],
                'superadmin',
            );
        }
        return $roleId > 0 ? $this->load($roleId) : EffectiveRole::denied();
    }

    /**
     * Výchozí role uživatele i s oprávněními, bez requestu. Pro akce, které ověřují
     * uživatele samy a nemají přihlášené sezení (výměna hesla za API token).
     */
    public function forRoleId(int $roleId): EffectiveRole
    {
        return $roleId > 0 ? $this->load($roleId) : EffectiveRole::denied();
    }

    private function load(int $roleId): EffectiveRole
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT r.id, r.system_key, r.name, r.role_type, r.is_active,
                    rp.permission_key, rp.access_level
               FROM roles r
          LEFT JOIN role_permissions rp ON rp.role_id = r.id
              WHERE r.id = ?'
        );
        $stmt->execute([$roleId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) return EffectiveRole::denied();

        $first = $rows[0];
        $type = (string) $first['role_type'];
        $permissions = [];
        foreach ($rows as $row) {
            if ($type === 'instance_admin' || ($first['system_key'] ?? null) === 'instance_admin') continue;
            $permissionKey = $row['permission_key'] !== null ? (string) $row['permission_key'] : '';
            $level = (int) ($row['access_level'] ?? 0);
            if ($permissionKey === '' || !$this->catalog->has($permissionKey)) continue;
            if (!$this->catalog->allowsRoleType($permissionKey, $type)) continue;
            if (AccessLevel::tryFrom($level) === null) continue;
            $permissions[$permissionKey] = $level;
        }

        // Stejná hranice jako v PermissionCheckeru platí i pro matici vrácenou UI.
        // Poškozený nebo historický grant nesmí nabízet zakázané akce v prohlížeči.
        if (($permissions['reports.submissions'] ?? 0) > 0) {
            $permissions['reports.submissions'] = AccessLevel::READ->value;
        } elseif ($type === 'client') {
            // Interní role si legacy `reports.submit` bez archivu ponechává (viz PermissionChecker).
            unset($permissions['reports.submit']);
        }

        return new EffectiveRole(
            (int) $first['id'],
            (string) $first['name'],
            $type,
            (int) $first['is_active'] === 1,
            $permissions,
            $first['system_key'] !== null ? (string) $first['system_key'] : null,
        );
    }
}
