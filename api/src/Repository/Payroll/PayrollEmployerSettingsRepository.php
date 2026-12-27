<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingFrameworkRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;
use PDO;

final class PayrollEmployerSettingsRepository
{
    private const ACCOUNT_COLUMNS = [
        'employment_gross_debit' => 'employment_gross_debit_account',
        'employment_gross_credit' => 'employment_gross_credit_account',
        'partner_gross_debit' => 'partner_gross_debit_account',
        'partner_gross_credit' => 'partner_gross_credit_account',
        'statutory_gross_debit' => 'statutory_gross_debit_account',
        'statutory_gross_credit' => 'statutory_gross_credit_account',
        'statutory_nonpartner_gross_credit' => 'statutory_nonpartner_gross_credit_account',
        'employer_insurance_debit' => 'employer_insurance_debit_account',
        'social_insurance_credit' => 'social_insurance_credit_account',
        'health_insurance_credit' => 'health_insurance_credit_account',
        'employee_social_insurance_credit' => 'employee_social_insurance_credit_account',
        'employee_health_insurance_credit' => 'employee_health_insurance_credit_account',
        'partner_social_insurance_credit' => 'partner_social_insurance_credit_account',
        'partner_health_insurance_credit' => 'partner_health_insurance_credit_account',
        'employer_social_insurance_credit' => 'employer_social_insurance_credit_account',
        'employer_health_insurance_credit' => 'employer_health_insurance_credit_account',
        'employer_social_insurance_debit' => 'employer_social_insurance_debit_account',
        'employer_health_insurance_debit' => 'employer_health_insurance_debit_account',
        'income_tax_credit' => 'income_tax_credit_account',
        'withholding_tax_credit' => 'withholding_tax_credit_account',
        'other_deductions_credit' => 'other_deductions_credit_account',
        'enforcement_deductions_credit' => 'enforcement_deductions_credit_account',
        'enforcement_fee_revenue_credit' => 'enforcement_fee_revenue_credit_account',
        'partner_settlement_credit' => 'partner_settlement_credit_account',
        'risky_savings_debit' => 'risky_savings_debit_account',
        'risky_savings_credit' => 'risky_savings_credit_account',
        'employee_receivable_debit' => 'employee_receivable_debit_account',
        'non_deductible_benefit_debit' => 'non_deductible_benefit_debit_account',
        'travel_expense_debit' => 'travel_expense_debit_account',
        'accident_insurance_debit' => 'accident_insurance_debit_account',
        'accident_insurance_credit' => 'accident_insurance_credit_account',
    ];

    private const STRING_COLUMNS = [
        'employer_registration_number',
        'social_security_office_code',
        'default_health_insurer_code',
        'payroll_contact_name',
        'payroll_contact_email',
        'payroll_contact_phone',
    ];

    public function __construct(private readonly Connection $db) {}

    /**
     * Výchozí sada předkontací pro firmu, která nastavení mezd ještě nemá.
     *
     * Není to prosté {@see PayrollAccountingDefaults::codes()}: od W7/Ú-08 je
     * výchozí kontace pojistného ANALYTICKÁ (336.100 / 336.200), aby se závazek
     * vůči ČSSZ a vůči zdravotním pojišťovnám na jednom účtu nevynetoval.
     * Analytiky ale v osnově má jen firma, které se osnova seedovala ze
     * šablony po migraci 1618 — nebo která si je založila sama. Od Ú-13 platí
     * totéž pro daň (342.100 záloha / 342.200 srážková, migrace 1648); logika
     * níž je proto obecná, ne vázaná na konkrétní syntetiku.
     *
     * Nabídnout účet, který firma v osnově nemá, by mělo dva zlé následky:
     *  1. `PayrollEmployerSettingsValidator` uložení nastavení odmítne
     *     („Účet 336.100 neexistuje nebo není aktivní.“) — firma by po nasazení
     *     nemohla uložit nastavení mezd vůbec.
     *  2. `PayrollRunSnapshotBuilder` by tentýž účet zmrazil do snapshotu běhu
     *     a zaúčtování by spadlo na `unknown_account` v PostingService.
     *
     * Analytika se proto nabízí jen tehdy, když ji firma reálně má; jinak se
     * degraduje na svou syntetiku, tedy přesně na dosavadní chování. Nic se
     * tím nikomu tiše nemění — účty do osnovy stávajícím firmám VĚDOMĚ
     * nedoplňujeme, protože {@see \MyInvoice\Service\Accounting\Payroll\PayrollPostingAccountResolver}
     * bere existenci 336.100/336.200 v osnově jako projev vůle účetní.
     *
     * @return array<string,string>
     */
    private function defaultAccounts(int $supplierId, string $framework): array
    {
        // Nově zakládaná firma dostane nabídnuté i předkontace, které se jinak
        // zapínají jen výslovně (odměna jednatele bez podílu 523/331); stávající
        // firma je má uložené prázdné a nemění se jí nic.
        $codes = PayrollAccountingDefaults::codes($framework);
        foreach (PayrollAccountingDefaults::EXPLICIT_ONLY_ACCOUNTS as $key) {
            $codes[$key] = PayrollAccountingDefaults::isInsuranceDetail($key)
                ? ''
                : (string) PayrollAccountingDefaults::defaultCode($key);
        }
        $analytics = [];
        foreach ($codes as $key => $code) {
            if ($code !== '' && (str_contains($code, '.') || PayrollAccountingDefaults::isNullable($key))) {
                $analytics[$code] = true;
            }
        }
        if ($analytics === []) {
            return $codes;
        }

        $placeholders = implode(',', array_fill(0, count($analytics), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT account_code
               FROM chart_of_accounts
              WHERE supplier_id = ?
                AND is_active = 1
                AND account_code IN ({$placeholders})"
        );
        $stmt->execute([$supplierId, ...array_keys($analytics)]);
        $available = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
            $available[(string) $code] = true;
        }

        foreach ($codes as $key => $code) {
            if (isset($analytics[$code]) && !isset($available[$code])) {
                // Nenastavitelná předkontace bez účtu v osnově zůstává prázdná
                // (účtuje se jako dřív), analytika degraduje na syntetiku.
                $codes[$key] = PayrollAccountingDefaults::isNullable($key)
                    ? ''
                    : substr($code, 0, 3);
            }
        }

        return $codes;
    }

    /** @return array<string,mixed> */
    public function get(int $supplierId, ?string $date = null): array
    {
        $columns = implode(', ', array_values(self::ACCOUNT_COLUMNS));
        $stmt = $this->db->pdo()->prepare(
            "SELECT settings.supplier_id, settings.default_office_id,
                    office.code AS default_office_code,
                    settings.employer_registration_number,
                    settings.social_security_office_code,
                    settings.default_health_insurer_code,
                    settings.payroll_contact_name,
                    settings.payroll_contact_email,
                    settings.payroll_contact_phone,
                    settings.wage_rounding, settings.meal_minimum_work_minutes,
                    settings.posting_granularity,
                    {$columns},
                    settings.row_version, settings.created_at, settings.updated_at,
                    (" . AccountingFrameworkRepository::forDateSql() . ") AS accounting_framework
               FROM supplier firm
               LEFT JOIN payroll_employer_settings settings ON settings.supplier_id = firm.id
               LEFT JOIN payroll_offices office
                 ON office.supplier_id = settings.supplier_id
                AND office.id = settings.default_office_id
              WHERE firm.id = ?"
        );
        $stmt->execute([$supplierId, $date ?? date('Y-m-d'), $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || $row['supplier_id'] === null) {
            return [
                'supplier_id' => $supplierId,
                'default_office_code' => null,
                'employer_registration_number' => null,
                'social_security_office_code' => null,
                'default_health_insurer_code' => null,
                'payroll_contact_name' => null,
                'payroll_contact_email' => null,
                'payroll_contact_phone' => null,
                'wage_rounding' => 'ceil',
                'meal_minimum_work_minutes' => null,
                'posting_granularity' => 'summary',
                'accounts' => $this->defaultAccounts($supplierId, $row['accounting_framework'] ?? AccountingFrameworkService::CZ_500),
                'offices' => [],
                'row_version' => 0,
                'created_at' => null,
                'updated_at' => null,
            ];
        }

        $result = [
            'supplier_id' => (int) $row['supplier_id'],
            'default_office_code' => (string) $row['default_office_code'],
        ];
        foreach (self::STRING_COLUMNS as $column) {
            $result[$column] = $row[$column] === null ? null : (string) $row[$column];
        }
        $result['wage_rounding'] = (string) $row['wage_rounding'];
        $result['meal_minimum_work_minutes'] = $row['meal_minimum_work_minutes'] === null ? null : (int) $row['meal_minimum_work_minutes'];
        $result['posting_granularity'] = (string) $row['posting_granularity'];
        $result['accounts'] = [];
        foreach (self::ACCOUNT_COLUMNS as $key => $column) {
            $result['accounts'][$key] = (string) $row[$column];
        }
        $result['offices'] = $this->offices($supplierId);
        $result['row_version'] = (int) $row['row_version'];
        $result['created_at'] = (string) $row['created_at'];
        $result['updated_at'] = (string) $row['updated_at'];

        return $result;
    }

    /**
     * @param array{
     *   default_office_code:string,
     *   employer_registration_number:?string,
     *   social_security_office_code:?string,
     *   default_health_insurer_code:?string,
     *   payroll_contact_name:?string,
     *   payroll_contact_email:?string,
     *   payroll_contact_phone:?string,
     *   wage_rounding?:?string,
     *   posting_granularity?:?string,
     *   accounts:?array<string,string>,
     *   offices:list<array{
     *     code:string,
     *     name:string,
     *     social_security_variable_symbol:?string,
     *     social_security_variable_symbol_provided:bool,
     *     test_social_security_variable_symbol:?string,
     *     is_active:bool
     *   }>
     * } $data
     * @return array<string,mixed>
     */
    public function save(int $supplierId, array $data, int $expectedVersion): array
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $tenantLock = $pdo->prepare(
                'SELECT id FROM supplier WHERE id = ? FOR UPDATE'
            );
            $tenantLock->execute([$supplierId]);
            if ($tenantLock->fetchColumn() === false) {
                throw new \RuntimeException('Firma pro nastavení mezd neexistuje.');
            }

            $lock = $pdo->prepare(
                'SELECT row_version
                   FROM payroll_employer_settings
                  WHERE supplier_id = ?
                  FOR UPDATE'
            );
            $lock->execute([$supplierId]);
            $current = $lock->fetchColumn();
            $currentVersion = $current === false ? 0 : (int) $current;
            if ($currentVersion !== $expectedVersion) {
                throw new PayrollEmployerSettingsConflictException($currentVersion);
            }

            $officeIds = $this->saveOffices($supplierId, $data['offices']);
            $defaultOfficeId = $officeIds[$data['default_office_code']];
            if ($current === false) {
                $this->insertSettings($supplierId, $defaultOfficeId, $data);
            } else {
                $this->updateSettings($supplierId, $defaultOfficeId, $data, $expectedVersion);
            }

            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->get($supplierId);
    }

    /**
     * Doplní kód OSSZ jen tam, kde v nastavení zaměstnavatele chybí.
     *
     * Podmínka je v samotném UPDATE, takže souběžně vyplněnou hodnotu nepřepíše,
     * a zvýšená `row_version` shodí rozpracovaný formulář na konflikt místo toho,
     * aby jeho uložení doplněný kód tiše vrátilo na prázdno.
     */
    public function fillEmptySocialSecurityOfficeCode(int $supplierId, string $code): bool
    {
        $update = $this->db->pdo()->prepare(
            "UPDATE payroll_employer_settings
                SET social_security_office_code = ?, row_version = row_version + 1
              WHERE supplier_id = ?
                AND (social_security_office_code IS NULL OR TRIM(social_security_office_code) = '')"
        );
        $update->execute([$code, $supplierId]);

        return $update->rowCount() === 1;
    }

    /** Doplní registrační číslo zaměstnavatele, jen když chybí (stejně jako kód OSSZ). */
    public function fillEmptyEmployerRegistrationNumber(int $supplierId, string $number): bool
    {
        $update = $this->db->pdo()->prepare(
            "UPDATE payroll_employer_settings
                SET employer_registration_number = ?, row_version = row_version + 1
              WHERE supplier_id = ?
                AND (employer_registration_number IS NULL OR TRIM(employer_registration_number) = '')"
        );
        $update->execute([$number, $supplierId]);

        return $update->rowCount() === 1;
    }

    /**
     * Doplní VS ČSSZ výchozí účtárně, která ho nemá a nemá ani historii registrace.
     *
     * Sloupec je jinak jen poslední hodnotou historie registrace
     * ({@see PayrollOfficeRegistrationRepository}); účtárnu s historií proto
     * nechává být. Účinnost se nevymýšlí, historie zůstává prázdná a přidáním
     * první registrace se sloupec srovná podle ní.
     */
    public function fillEmptyDefaultOfficeSocialSecuritySymbol(int $supplierId, string $symbol): bool
    {
        $update = $this->db->pdo()->prepare(
            "UPDATE payroll_offices office
               JOIN payroll_employer_settings settings
                 ON settings.supplier_id = office.supplier_id
                AND settings.default_office_id = office.id
                SET office.social_security_variable_symbol = ?,
                    office.row_version = office.row_version + 1
              WHERE office.supplier_id = ?
                AND (office.social_security_variable_symbol IS NULL
                     OR office.social_security_variable_symbol = '')
                AND NOT EXISTS (
                    SELECT 1
                      FROM payroll_office_registration_versions version
                     WHERE version.supplier_id = office.supplier_id
                       AND version.office_id = office.id
                )"
        );
        $update->execute([$symbol, $supplierId]);

        return $update->rowCount() === 1;
    }

    /**
     * Testovací VS účtáren podle id, jen vyplněné a platné. Testovací prostředí
     * ČSSZ má vlastní přidělený VS, jiný než ostrý.
     *
     * @return array<int,string>
     */
    public function testVariableSymbols(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, test_social_security_variable_symbol
               FROM payroll_offices
              WHERE supplier_id = ? AND test_social_security_variable_symbol IS NOT NULL'
        );
        $stmt->execute([$supplierId]);
        $symbols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $symbol = trim((string) $row['test_social_security_variable_symbol']);
            if (preg_match('/^\d{10}$/D', $symbol) === 1) {
                $symbols[(int) $row['id']] = $symbol;
            }
        }

        return $symbols;
    }

    /**
     * @return list<array{
     *   id:int,
     *   code:string,
     *   name:string,
     *   social_security_variable_symbol:?string,
     *   test_social_security_variable_symbol:?string,
     *   is_active:bool,
     *   row_version:int
     * }>
     */
    private function offices(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, code, name, social_security_variable_symbol,
                    test_social_security_variable_symbol,
                    is_active, row_version
               FROM payroll_offices
              WHERE supplier_id = ?
              ORDER BY is_active DESC, code ASC'
        );
        $stmt->execute([$supplierId]);

        return array_values(array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'social_security_variable_symbol' =>
                    $row['social_security_variable_symbol'] === null
                        ? null
                        : (string) $row['social_security_variable_symbol'],
                'test_social_security_variable_symbol' =>
                    $row['test_social_security_variable_symbol'] === null
                        ? null
                        : (string) $row['test_social_security_variable_symbol'],
                'is_active' => (bool) $row['is_active'],
                'row_version' => (int) $row['row_version'],
            ],
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        ));
    }

    /**
     * @param list<array{
     *   code:string,
     *   name:string,
     *   social_security_variable_symbol:?string,
     *   social_security_variable_symbol_provided:bool,
     *   test_social_security_variable_symbol:?string,
     *   is_active:bool
     * }> $offices
     * @return array<string,int>
     */
    private function saveOffices(int $supplierId, array $offices): array
    {
        $pdo = $this->db->pdo();
        $codes = array_column($offices, 'code');
        if ($codes !== []) {
            $placeholders = implode(', ', array_fill(0, count($codes), '?'));
            $params = array_merge([$supplierId], $codes);
            $pdo->prepare(
                "UPDATE payroll_offices
                    SET is_active = 0, row_version = row_version + 1
                  WHERE supplier_id = ?
                    AND code NOT IN ({$placeholders})
                    AND is_active = 1"
            )->execute($params);
        }

        // Testovací VS je na rozdíl od ostrého (viz syncOfficeSymbol()) přímo
        // zapisovatelný odsud: nemá účinnou historii, je to pevný technický
        // identifikátor pro sandbox ČSSZ.
        $upsert = $pdo->prepare(
            'INSERT INTO payroll_offices
                (supplier_id, code, name, test_social_security_variable_symbol, is_active)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                name = VALUES(name),
                test_social_security_variable_symbol = VALUES(test_social_security_variable_symbol),
                is_active = VALUES(is_active),
                row_version = row_version + 1'
        );
        foreach ($offices as $office) {
            $upsert->execute([
                $supplierId,
                $office['code'],
                $office['name'],
                $office['test_social_security_variable_symbol'],
                (int) $office['is_active'],
            ]);
        }

        $select = $pdo->prepare(
            'SELECT id, code FROM payroll_offices WHERE supplier_id = ?'
        );
        $select->execute([$supplierId]);
        $ids = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[(string) $row['code']] = (int) $row['id'];
        }

        return $ids;
    }

    /** @param array<string,mixed> $data */
    private function insertSettings(int $supplierId, int $defaultOfficeId, array $data): void
    {
        $columns = array_merge(
            ['supplier_id', 'default_office_id', 'wage_rounding', 'posting_granularity', 'meal_minimum_work_minutes'],
            self::STRING_COLUMNS,
            array_values(self::ACCOUNT_COLUMNS),
        );
        $values = [
            $supplierId,
            $defaultOfficeId,
            $data['wage_rounding'] ?? 'ceil',
            $data['posting_granularity'] ?? 'summary',
            $data['meal_minimum_work_minutes'] ?? null,
        ];
        foreach (self::STRING_COLUMNS as $column) {
            $values[] = $data[$column];
        }
        $accounts = $data['accounts'] ?? $this->defaultAccounts(
            $supplierId,
            (new AccountingFrameworkService($this->db, new AccountingFrameworkRepository($this->db)))
                ->forDate($supplierId, date('Y-m-d')),
        );
        $accounts += array_fill_keys(PayrollAccountingDefaults::INSURANCE_DETAIL_ACCOUNTS, '');
        foreach (self::ACCOUNT_COLUMNS as $key => $_column) {
            $values[] = $accounts[$key];
        }

        $this->db->pdo()->prepare(
            'INSERT INTO payroll_employer_settings (' . implode(', ', $columns) . ')
             VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')'
        )->execute($values);
    }

    /** @param array<string,mixed> $data */
    private function updateSettings(
        int $supplierId,
        int $defaultOfficeId,
        array $data,
        int $expectedVersion,
    ): void {
        $assignments = ['default_office_id = ?'];
        $values = [$defaultOfficeId];
        if (($data['wage_rounding'] ?? null) !== null) {
            $assignments[] = 'wage_rounding = ?';
            $values[] = $data['wage_rounding'];
        }
        if (($data['posting_granularity'] ?? null) !== null) {
            $assignments[] = 'posting_granularity = ?';
            $values[] = $data['posting_granularity'];
        }
        if (array_key_exists('meal_minimum_work_minutes', $data)) {
            $assignments[] = 'meal_minimum_work_minutes = ?';
            $values[] = $data['meal_minimum_work_minutes'];
        }
        foreach (self::STRING_COLUMNS as $column) {
            $assignments[] = "{$column} = ?";
            $values[] = $data[$column];
        }
        if ($data['accounts'] !== null) {
            foreach (self::ACCOUNT_COLUMNS as $key => $column) {
                if (!isset($data['accounts'][$key]) && PayrollAccountingDefaults::isInsuranceDetail($key)) {
                    continue;
                }
                $assignments[] = "{$column} = ?";
                $values[] = $data['accounts'][$key];
            }
        }
        $assignments[] = 'row_version = row_version + 1';
        $values[] = $supplierId;
        $values[] = $expectedVersion;

        $update = $this->db->pdo()->prepare(
            'UPDATE payroll_employer_settings SET ' . implode(', ', $assignments)
            . ' WHERE supplier_id = ? AND row_version = ?'
        );
        $update->execute($values);
        if ($update->rowCount() !== 1) {
            throw new PayrollEmployerSettingsConflictException($expectedVersion);
        }
    }
}
