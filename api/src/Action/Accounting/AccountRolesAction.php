<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\Roles\AccountRole;
use MyInvoice\Service\Accounting\Roles\AccountRoleBindings;
use MyInvoice\Service\Accounting\Roles\AccountRoleMeaning;
use MyInvoice\Service\Accounting\Roles\AccountRoleRegistry;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Role účtů firmy (Účetní nastavení → Role účtů).
 *
 *   GET /api/accounting/account-roles           — všechny role, účet, na který ukazují, a posouzení názvu
 *   PUT /api/accounting/account-roles/{role}    — účet role z nastavení účetnictví (PHM, servis vozidel)
 *
 * Měnit tu jde jen role vedené v nastavení účetnictví. Předkontace a mzdy mají vlastní
 * obrazovky (cesta je v `where`), aby se jedna kontace nenastavovala na dvou místech.
 */
final class AccountRolesAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    public function __construct(
        private readonly Connection $db,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly ActivityLogger $activity,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;

        return Json::ok($response, ['roles' => $this->roles($supplierId)]);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireWrite($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;

        $role = AccountRoleRegistry::get((string) ($args['role'] ?? ''));
        if ($role === null) {
            return Json::error($response, 'not_found', 'Role účtu neexistuje.', 404);
        }
        if ($role->kind !== AccountRole::KIND_SETTING) {
            return Json::error($response, 'validation_failed', 'Účet této role se nastavuje v ' . $role->where . '.', 422);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $code = trim((string) ($body['account_code'] ?? ''));
        $code = $code === '' ? null : $code;
        if ($code !== null) {
            $account = $this->accounts->findByCode($supplierId, $code);
            if ($account === null || empty($account['is_active']) || !empty($account['is_synthetic'])) {
                return Json::error($response, 'validation_failed', 'Vyberte aktivní analytický účet z osnovy firmy.', 422);
            }
        }

        $column = (string) $role->setting;
        $stmt = $this->db->pdo()->prepare("SELECT {$column} FROM accounting_supplier_settings WHERE supplier_id = ?");
        $stmt->execute([$supplierId]);
        $before = $stmt->fetchColumn();
        $this->db->pdo()->prepare(
            "INSERT INTO accounting_supplier_settings (supplier_id, {$column}) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE {$column} = VALUES({$column})"
        )->execute([$supplierId, $code]);

        $this->activity->log(
            'accounting.account_role_changed',
            $this->userId($request),
            'supplier',
            $supplierId,
            ['role' => $role->key, 'before' => $before === false ? null : $before, 'after' => $code],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );

        return Json::ok($response, ['roles' => $this->roles($supplierId)]);
    }

    /** @return list<array<string,mixed>> */
    private function roles(int $supplierId): array
    {
        $bindings = [];
        foreach ((new AccountRoleBindings($this->db))->forSupplier($supplierId) as $binding) {
            $bindings[$binding['role']][] = $binding;
        }
        $out = [];
        foreach (AccountRoleRegistry::all() as $role) {
            $accounts = [];
            foreach ($bindings[$role->key] ?? [] as $binding) {
                $accounts[] = [
                    'account_code' => $binding['code'],
                    'account_name' => $binding['account_name'],
                    'origin' => $binding['origin'],
                    'own' => $binding['own'],
                    'rule_key' => $binding['rule_key'],
                    'verdict' => $binding['opposite'] ? AccountRoleMeaning::CONFLICT
                        : AccountRoleMeaning::verdict($role, (string) $binding['code'], (string) $binding['account_name']),
                ];
            }
            $out[] = [
                'key' => $role->key,
                'kind' => $role->kind,
                'default_code' => $role->defaultCode,
                'editable' => $role->kind === AccountRole::KIND_SETTING,
                'accounts' => $accounts,
            ];
        }
        return $out;
    }
}
