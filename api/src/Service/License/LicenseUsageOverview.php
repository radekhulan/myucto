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
    ) {}

    /** @return array<string,mixed> */
    public function overview(): array
    {
        $seats = $this->seatPolicy->countActiveSeats();
        $users = $this->activeUsers();
        $accountingOffice = $this->config->get('accounting_office', false) === true;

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
            $split = [
                'single_company' => ['count' => count($single), 'users' => $single],
                'office' => ['count' => count($office), 'users' => $office],
            ];
        }

        return [
            'active_users' => count($users),
            'seats' => $seats,
            'read_only' => max(0, count($users) - $seats),
            'payroll' => [
                'users' => $this->payroll->countActiveUsers(),
                'employees' => $this->payroll->countActiveEmployees(),
            ],
            'accounting_office' => $accountingOffice,
            'seat_split' => $split,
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
