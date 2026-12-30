<?php

declare(strict_types=1);

namespace MyInvoice\Service\License;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;

/**
 * Přehled využití licence pro správce: kolik uživatelů zabírá místo, kolik
 * jich je jen pro čtení a kolik se počítá do Mezd.
 *
 * Jen čte. Počty bere z {@see SeatPolicy} a {@see PayrollUsagePolicy}, nic
 * z nich nepřepočítává po svém. Zařazení jednotlivého uživatele rozhoduje
 * {@see SeatPolicy::occupiesSeat()}, volané jednou za každou odlišnou
 * kombinaci výchozí a per-firemních rolí, ne za každého uživatele.
 *
 * Při `accounting_office` (hostovaná účetní kancelář) se místa dělí na
 * uživatele se zápisem právě v jedné firmě a ostatní pracovníky kanceláře.
 */
final class LicenseUsageOverview
{
    public function __construct(
        private readonly Connection $db,
        private readonly Config $config,
        private readonly SeatPolicy $seatPolicy,
        private readonly PayrollUsagePolicy $payroll,
        private readonly LicenseService $license,
    ) {}

    /** @return array<string,mixed> */
    public function overview(): array
    {
        $userSeats = $this->seatPolicy->countActiveSeats();
        $users = $this->activeUsers();
        $accountingOffice = $this->config->get('accounting_office', false) === true;
        $tokens = $this->writeTokens();
        $counted = $tokens['counted'];

        $split = null;
        if ($accountingOffice) {
            $single = [];
            $office = [];
            foreach ($users as $user) {
                if (!$user['occupies_seat']) continue;
                $row = [
                    'id' => $user['id'],
                    'name' => $user['name'],
                    'email' => $user['email'],
                    'role' => $user['role'],
                    'companies' => $user['companies'],
                ];
                if ($user['companies'] === 1) {
                    $single[] = $row;
                } else {
                    $office[] = $row;
                }
            }
            $singleTokens = $counted ? count($tokens['companies']) : 0;
            $officeTokens = $counted ? $tokens['seats'] - $singleTokens : 0;
            $split = [
                'single_company' => ['count' => count($single) + $singleTokens, 'tokens' => $singleTokens, 'users' => $single],
                'office' => ['count' => count($office) + $officeTokens, 'tokens' => $officeTokens, 'users' => $office],
            ];
        }

        $state = $this->license->current();

        return [
            'active_users' => count($users),
            'seats' => $userSeats + ($counted ? $tokens['seats'] : 0),
            // 0 = licence počet neurčuje (zkušební období, bez licence).
            'seats_licensed' => $state->usersLicensed,
            'read_only' => max(0, count($users) - $userSeats),
            'payroll' => [
                'users' => $this->payroll->countActiveUsers() + ($counted ? $tokens['payroll_users'] : 0),
                'employees' => $this->payroll->countActiveEmployees(),
            ],
            'accounting_office' => $accountingOffice,
            'seat_split' => $split,
            'write_tokens' => $tokens + ['read_only_from' => $state->writeTokensReadOnlyFrom],
        ];
    }

    /**
     * @return array{counted:bool,tokens:int,seats:int,payroll_users:int,companies:list<array<string,mixed>>,multi:list<array<string,mixed>>}
     */
    private function writeTokens(): array
    {
        $all = $this->seatPolicy->activeWriteTokens();
        $companies = [];
        $multi = [];
        foreach ($all as $token) {
            if ($token['supplier_id'] !== null) {
                $id = $token['supplier_id'];
                $companies[$id] ??= ['supplier_id' => $id, 'supplier_name' => $token['supplier_name'], 'tokens' => 0, 'payroll' => false];
                $companies[$id]['tokens']++;
                $companies[$id]['payroll'] = $companies[$id]['payroll'] || $token['payroll'];
                continue;
            }
            $multi[] = [
                'kind' => $token['kind'],
                'id' => $token['id'],
                'name' => $token['name'],
                'user_name' => $token['user_name'],
                'user_email' => $token['user_email'],
                'companies' => $token['companies'],
                'payroll' => $token['payroll'],
            ];
        }
        usort($companies, static fn (array $a, array $b): int => [(string) $a['supplier_name'], $a['supplier_id']] <=> [(string) $b['supplier_name'], $b['supplier_id']]);

        return [
            'counted' => $this->license->current()->boolParam(LicenseState::PARAM_COUNT_WRITE_TOKENS_AS_SEATS),
            'tokens' => count($all),
            'seats' => SeatPolicy::seatUnits($all),
            'payroll_users' => SeatPolicy::seatUnits(array_values(array_filter($all, static fn (array $t): bool => $t['payroll']))),
            'companies' => array_values($companies),
            'multi' => $multi,
        ];
    }

    /**
     * Aktivní uživatelé s počtem firem a tím, zda zabírají místo.
     *
     * @return list<array{id:int,name:string,email:string,role:array{id:int|null,name:string|null,type:string|null},companies:int,occupies_seat:bool}>
     */
    private function activeUsers(): array
    {
        $pdo = $this->db->pdo();
        $statement = $pdo->query(
            'SELECT u.id, u.name, u.email, u.role_id, r.name AS role_name, r.role_type
               FROM users u
               LEFT JOIN roles r ON r.id = u.role_id
              WHERE u.is_active = 1
              ORDER BY u.name, u.id'
        );
        if ($statement === false) {
            throw new \RuntimeException('Seznam aktivních uživatelů se nepodařilo načíst.');
        }
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);

        $statement = $pdo->query(
            'SELECT us.user_id, us.role_id, s.id AS supplier_id
               FROM user_suppliers us
               JOIN users u ON u.id = us.user_id AND u.is_active = 1
               LEFT JOIN supplier s ON s.id = us.supplier_id'
        );
        if ($statement === false) {
            throw new \RuntimeException('Přiřazení uživatelů k firmám se nepodařilo načíst.');
        }
        $companies = [];
        $overrides = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $membership) {
            $userId = (int) $membership['user_id'];
            if ($membership['supplier_id'] !== null) {
                $companies[$userId] = ($companies[$userId] ?? 0) + 1;
            }
            if ($membership['role_id'] !== null) {
                $overrides[$userId][(int) $membership['role_id']] = true;
            }
        }

        $decisions = [];
        $users = [];
        foreach ($rows as $row) {
            $userId = (int) $row['id'];
            $defaultRoleId = $row['role_id'] !== null ? (int) $row['role_id'] : null;
            $overrideRoleIds = array_keys($overrides[$userId] ?? []);
            sort($overrideRoleIds);
            $signature = ($defaultRoleId ?? 0) . ':' . implode(',', $overrideRoleIds);
            $decisions[$signature] ??= $this->seatPolicy->occupiesSeat($defaultRoleId, $overrideRoleIds);
            $users[] = [
                'id' => $userId,
                'name' => (string) $row['name'],
                'email' => (string) $row['email'],
                'role' => [
                    'id' => $defaultRoleId,
                    'name' => $row['role_name'] !== null ? (string) $row['role_name'] : null,
                    'type' => $row['role_type'] !== null ? (string) $row['role_type'] : null,
                ],
                'companies' => $companies[$userId] ?? 0,
                'occupies_seat' => $decisions[$signature],
            ];
        }
        return $users;
    }
}
