<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingFrameworkRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\StatementDefinitionRepository;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Accounting\Reports\StatementMapResolver;
use MyInvoice\Service\Accounting\Reports\StatementOverrideService;

/**
 * Založení vlastní syntetiky v účtovém rozvrhu.
 *
 * Rámec 500 řadí účty do rozvahy a výsledovky podle globální mapy trojmístných kódů.
 * Syntetika mimo směrnou osnovu by z výkazů vypadla, proto převezme zařazení vybraného
 * podobného účtu jako výjimku mapování firmy (doladit jde v Mapování účtů do výkazů).
 * Kód ze směrné osnovy dostane typ, stranu a zařazení ze šablony. Rámec 504 řadí účty
 * podle dvoumístné skupiny, stačí kontrola jeho pravidel.
 */
final class ChartSyntheticAccountService
{
    /** Typy účtu podle účtové třídy rámce 500. */
    private const CLASS_TYPES = [
        '0' => ['asset'],
        '1' => ['asset'],
        '2' => ['asset', 'liability'],
        '3' => ['asset', 'liability'],
        '4' => ['equity', 'liability'],
        '5' => ['expense'],
        '6' => ['revenue'],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly StatementDefinitionRepository $definitions,
        private readonly StatementMapResolver $maps,
        private readonly StatementOverrideService $overrides,
    ) {}

    /**
     * @param array{account_code?:mixed,name?:mixed,account_type?:mixed,normal_side?:mixed,tax_deductibility?:mixed,statement_like?:mixed} $input
     * @return array{account:array<string,mixed>,mapped_from:?string,overrides:int}
     */
    public function create(int $supplierId, array $input, ?int $actor): array
    {
        $code = trim((string) ($input['account_code'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        if (preg_match('/^[0-9]{3}$/D', $code) !== 1) {
            throw new AccountDefinitionException('synthetic_code_invalid', 422,
                'Syntetický účet musí mít třímístný číselný kód.');
        }
        if ($name === '' || mb_strlen($name) > 190) {
            throw new AccountDefinitionException('synthetic_name_invalid', 422, 'Zadejte název účtu (nejvýše 190 znaků).');
        }

        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            if ($this->accounts->codeExists($supplierId, $code, true)) {
                throw new AccountDefinitionException('duplicate_account', 409, 'Účet s tímto kódem už v osnově existuje.');
            }
            $today = date('Y-m-d');
            $framework = (new AccountingFrameworkService($this->db, new AccountingFrameworkRepository($this->db)))->forDate($supplierId, $today);
            $result = $framework === AccountingFrameworkService::CZ_504
                ? $this->create504($supplierId, $code, $name, $input, $actor, $today)
                : $this->create500($supplierId, $code, $name, $input, $actor, $today);
            if ($own) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array{account:array<string,mixed>,mapped_from:?string,overrides:int} */
    private function create500(int $supplierId, string $code, string $name, array $input, ?int $actor, string $today): array
    {
        $template = array_column(ChartOfAccountsTemplate::ACCOUNTS, null, 'code')[$code] ?? null;
        if ($template !== null && empty($template['parent_code'])) {
            // Kód směrné osnovy: typ, strana i zařazení ve výkazech jsou dané šablonou.
            $id = $this->insert($supplierId, $code, $name, (string) $template['type'], $template['normal_side'],
                $this->deductibility($input, (string) $template['type'], ChartOfAccountsTemplate::taxDeductibility($code)), $actor, $today);
            return ['account' => $this->accounts->findById($supplierId, $id), 'mapped_from' => null, 'overrides' => 0];
        }

        $class = $code[0];
        $offbalance = in_array(substr($code, 0, 2), ['75', '76', '77', '78', '79'], true);
        $allowed = $offbalance ? ['offbalance'] : (self::CLASS_TYPES[$class] ?? []);
        if ($allowed === []) {
            throw new AccountDefinitionException('synthetic_class_unsupported', 422,
                'Vlastní syntetiku lze založit jen v účtových třídách 0 až 6 nebo v podrozvaze 75 až 79.');
        }
        $type = (string) ($input['account_type'] ?? ($allowed[0] ?? ''));
        if (!in_array($type, $allowed, true)) {
            throw new AccountDefinitionException('synthetic_type_invalid', 422,
                'Typ účtu neodpovídá účtové třídě ' . $class . ' (povoleno: ' . implode(', ', $allowed) . ').');
        }
        $side = $this->side($input, $type);
        $tax = $this->deductibility($input, $type, 'deductible');
        if ($offbalance) {
            $id = $this->insert($supplierId, $code, $name, $type, $side, $tax, $actor, $today);
            return ['account' => $this->accounts->findById($supplierId, $id), 'mapped_from' => null, 'overrides' => 0];
        }

        $like = trim((string) ($input['statement_like'] ?? ''));
        $source = $like === '' ? null : $this->accounts->findByCode($supplierId, $like);
        if ($source === null || !empty($source['parent_id']) || (string) $source['account_type'] !== $type || $like[0] !== $class) {
            throw new AccountDefinitionException('synthetic_statement_like_invalid', 422,
                'Vyberte syntetický účet stejné třídy a typu, podle kterého se nový účet zařadí do výkazů.');
        }
        $id = $this->insert($supplierId, $code, $name, $type, $side, $tax, $actor, $today);
        $created = 0;
        foreach ($this->statementVersions($supplierId, $type, $today) as $version) {
            $entries = StatementMapResolver::longestMatching($this->maps->accountMap($version, $supplierId), $like);
            if ($entries === []) {
                throw new AccountDefinitionException('synthetic_statement_like_unmapped', 422,
                    'Účet ' . $like . ' nemá zařazení ve výkazu, vyberte jiný.');
            }
            foreach ($entries as $entry) {
                try {
                    $this->overrides->create($supplierId, (int) $version['id'], [
                        'account_prefix'    => $code,
                        'row_code'          => (string) $entry['row_code'],
                        'target'            => $entry['target'] ?? null,
                        'follows_prefix'    => $entry['follows_prefix'] ?? null,
                        'balance_condition' => (string) ($entry['balance_condition'] ?? 'any'),
                        'sign'              => (int) ($entry['sign'] ?? 1),
                        'note'              => 'Zařazení převzaté z účtu ' . $like . ' při založení syntetiky',
                    ], $actor);
                } catch (ReportException $e) {
                    throw new AccountDefinitionException('synthetic_statement_mapping_failed', 422,
                        'Zařazení do výkazů se nepodařilo převzít: ' . $e->getMessage());
                }
                $created++;
            }
        }

        if ($type === 'expense') {
            // Účelové členění výsledovky: funkce nákladu je přiřazení firmy, ne globální mapa.
            $function = $this->db->pdo()->prepare('SELECT function_code FROM statement_function_map
                WHERE supplier_id = ? AND ? LIKE CONCAT(account_prefix, \'%\') ORDER BY CHAR_LENGTH(account_prefix) DESC LIMIT 1');
            $function->execute([$supplierId, $like]);
            $functionCode = $function->fetchColumn();
            if (is_string($functionCode) && $functionCode !== '') {
                $this->definitions->setFunctionMapping($supplierId, $code, $functionCode, $actor);
            }
        }

        return ['account' => $this->accounts->findById($supplierId, $id), 'mapped_from' => $like, 'overrides' => $created];
    }

    /** @return array{account:array<string,mixed>,mapped_from:?string,overrides:int} */
    private function create504(int $supplierId, string $code, string $name, array $input, ?int $actor, string $today): array
    {
        $default = ChartOfAccounts504Policy::defaultAccount($code);
        $type = (string) ($input['account_type'] ?? ($default['type'] ?? ''));
        $side = $default !== null && !array_key_exists('normal_side', $input) ? $default['normal_side'] : $this->side($input, $type);
        $error = ChartOfAccounts504Policy::validationError($code, $type, $side);
        if ($error !== null) {
            throw new AccountDefinitionException('synthetic_504_invalid', 422, $error);
        }
        $id = $this->insert($supplierId, $code, $name, $type, $side,
            $this->deductibility($input, $type, ChartOfAccountsTemplate504::taxDeductibility($code)), $actor, $today);
        return ['account' => $this->accounts->findById($supplierId, $id), 'mapped_from' => null, 'overrides' => 0];
    }

    private function insert(int $supplierId, string $code, string $name, string $type, ?string $side, string $tax, ?int $actor, string $today): int
    {
        return $this->accounts->insert($supplierId, [
            'account_code'      => $code,
            'name'              => $name,
            'account_type'      => $type,
            'normal_side'       => $side,
            'is_synthetic'      => true,
            'parent_id'         => null,
            'is_active'         => true,
            'tax_deductibility' => $tax,
        ], $today, $actor);
    }

    private function side(array $input, string $type): ?string
    {
        if (array_key_exists('normal_side', $input)) {
            $side = $input['normal_side'];
            if (!in_array($side, ['debit', 'credit', null], true)) {
                throw new AccountDefinitionException('synthetic_side_invalid', 422, "normal_side musí být 'debit', 'credit' nebo null.");
            }
            if (!in_array($type, ['asset', 'liability', 'offbalance'], true) && $side !== $this->defaultSide($type)) {
                throw new AccountDefinitionException('synthetic_side_invalid', 422, 'U tohoto typu účtu je strana daná typem.');
            }
            return $side;
        }
        return $this->defaultSide($type);
    }

    private function defaultSide(string $type): ?string
    {
        return match ($type) {
            'asset', 'expense' => 'debit',
            'liability', 'equity', 'revenue' => 'credit',
            default => null,
        };
    }

    private function deductibility(array $input, string $type, string $default): string
    {
        $value = $input['tax_deductibility'] ?? null;
        if ($value === null) {
            return $type === 'expense' ? $default : 'deductible';
        }
        if (!in_array($value, ['deductible', 'non_deductible'], true) || $type !== 'expense') {
            throw new AccountDefinitionException('synthetic_tax_invalid', 422, 'Daňovou uznatelnost lze zvolit jen u nákladového účtu.');
        }
        return $value;
    }

    /**
     * Verze výkazu pro otevřená období firmy (a dnešek), aby nový účet měl zařazení ve všech
     * výkazech, které se ještě sestavují.
     *
     * @return list<array<string,mixed>>
     */
    private function statementVersions(int $supplierId, string $type, string $today): array
    {
        $statement = in_array($type, ['revenue', 'expense'], true) ? 'income_statement' : 'balance_sheet';
        $stmt = $this->db->pdo()->prepare("SELECT ends_on FROM accounting_periods WHERE supplier_id = ? AND status IN ('open', 'closing')");
        $stmt->execute([$supplierId]);
        $dates = array_unique([$today, ...$stmt->fetchAll(\PDO::FETCH_COLUMN)]);
        $versions = [];
        foreach ($dates as $date) {
            $version = $this->definitions->findVersion($statement, (string) $date);
            if ($version !== null) {
                $versions[(int) $version['id']] = $version;
            }
        }
        if ($versions === []) {
            throw new AccountDefinitionException('statement_version_missing', 422, 'Pro otevřená období chybí verze mapování výkazu.');
        }
        return array_values($versions);
    }
}
