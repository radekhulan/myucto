<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Roles;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Kontrola Diagnostiky `account_roles`: role účtů, které u některé firmy ukazují na
 * analytiku, jejíž název roli zjevně neodpovídá (PHM na „Drobný hmotný majetek", DPH na
 * výstupu na „DPH vstup snížená sazba"). Typicky firma převedená z jiného programu před
 * zavedením {@see \MyInvoice\Service\Migration\Shared\MigrationAccountRoleReconciler}.
 *
 * Projde všechny firmy s podvojným účetnictvím, i dřív převedené. Čte jen nastavení,
 * předkontace a osnovu ({@see AccountRoleBindings}), deník ani doklady ne. Posuzuje
 * aktuální název účtu ve firmě ({@see AccountRoleMeaning}), takže přejmenování účtu
 * nebo přenastavení role nález odstraní. U DPH navíc rozpor s vlastními předkontacemi
 * po sazbách: role jednoho směru daně na účtu, který firma používá pro opačný směr,
 * je chyba i u účtu s názvem ze šablony (firmy převedené dřív názvy ze zdroje nemají). Nález je varování: účtování nestojí, jen jde
 * na účet s jiným významem. Selhání měření je `skip`.
 */
final class AccountRoleDiagnostics
{
    public const CHECK = 'account_roles';
    public const FINDING_LIMIT = 50;
    private const MANUAL = '999_Reseni_problemu';

    public function __construct(private readonly Connection $db) {}

    /**
     * @param array{summary:array<string,mixed>,checks:list<array<string,mixed>>} $report
     * @return array{summary:array<string,mixed>,checks:list<array<string,mixed>>}
     */
    public function appendTo(array $report): array
    {
        $check = $this->check();
        $report['checks'][] = $check;
        $status = (string) $check['status'];
        $report['summary'][$status] = (int) ($report['summary'][$status] ?? 0) + 1;
        $report['summary']['status'] = ($report['summary']['fail'] ?? 0) > 0
            ? 'fail'
            : (($report['summary']['warn'] ?? 0) > 0 ? 'warn' : 'ok');

        return $report;
    }

    /** @return array<string,mixed> kontrola ve tvaru reportu Diagnostiky */
    public function check(): array
    {
        try {
            $findings = $this->findings();
        } catch (\Throwable) {
            return self::result('skip', '?', [], 0);
        }
        return self::result($findings === [] ? 'ok' : 'warn', (string) count($findings),
            array_slice($findings, 0, self::FINDING_LIMIT), count($findings));
    }

    /**
     * @param list<int>|null $supplierIds null = všechny firmy s podvojným účetnictvím
     * @return list<array{supplier_id:int,supplier:string,role:string,account:string,name:string,where:string}>
     */
    public function findings(?array $supplierIds = null): array
    {
        $names = $this->suppliers($supplierIds);
        if ($names === []) {
            return [];
        }
        $out = [];
        foreach ((new AccountRoleBindings($this->db))->forSuppliers(array_keys($names)) as $supplierId => $bindings) {
            $seen = [];
            foreach ($bindings as $binding) {
                $role = AccountRoleRegistry::get((string) $binding['role']);
                $key = $binding['role'] . '|' . $binding['code'];
                if ($role === null || isset($seen[$key]) || !$binding['account_active']
                    || (!$binding['opposite'] && AccountRoleMeaning::verdict($role, (string) $binding['code'], (string) $binding['account_name']) !== AccountRoleMeaning::CONFLICT)) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = [
                    'supplier_id' => $supplierId,
                    'supplier' => $names[$supplierId],
                    'role' => $role->key,
                    'account' => (string) $binding['code'],
                    'name' => (string) $binding['account_name'],
                    'where' => $role->where,
                ];
            }
        }
        return $out;
    }

    /**
     * @param list<int>|null $supplierIds
     * @return array<int,string>
     */
    private function suppliers(?array $supplierIds): array
    {
        $sql = "SELECT id, COALESCE(NULLIF(display_name, ''), company_name) FROM supplier WHERE accounting_mode = 'double_entry'";
        $params = [];
        if ($supplierIds !== null) {
            if ($supplierIds === []) {
                return [];
            }
            $sql .= ' AND id IN (' . implode(', ', array_fill(0, count($supplierIds), '?')) . ')';
            $params = array_values($supplierIds);
        }
        $stmt = $this->db->pdo()->prepare($sql . ' ORDER BY id');
        $stmt->execute($params);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * @param list<array<string,mixed>> $findings
     * @return array<string,mixed>
     */
    private static function result(string $status, string $actual, array $findings, int $total): array
    {
        return [
            'id' => self::CHECK,
            'status' => $status,
            'actual' => $actual,
            'expected' => '0',
            'info' => '',
            'manual' => self::MANUAL,
            'meta' => [
                'total' => $total,
                'findings' => array_map(static fn (array $f): array => [
                    'severity' => 'warn',
                    'code' => $f['role'],
                    'object' => $f['supplier'] . ' · ' . $f['account'] . ' „' . $f['name'] . '"',
                    'expected' => $f['where'],
                    'actual' => $f['account'],
                ], $findings),
            ],
        ];
    }
}
