<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class PayrollTaxpayerDeclarationRepository
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param non-empty-list<int> $employeeIds
     * @return array<int,array<string,mixed>>
     */
    public function people(int $supplierId, array $employeeIds, string $from, string $to): array
    {
        $ids = implode(', ', array_fill(0, count($employeeIds), '?'));
        $statement = $this->db->pdo()->prepare(
            "WITH people AS (
                SELECT employee.id, employee.supplier_id, employee.full_name, employee.birth_date,
                       (SELECT MIN(COALESCE(employment.actual_start_date, employment.start_date))
                          FROM payroll_employments employment
                         WHERE employment.supplier_id = employee.supplier_id AND employment.employee_id = employee.id
                           AND employment.status <> 'no_show'
                           AND (employment.actual_start_date <= ?
                                OR (employment.actual_start_date IS NULL AND employment.start_date <= ?))
                           AND (employment.end_date IS NULL OR employment.end_date >= ?)) AS first_start
                  FROM payroll_employees employee
                 WHERE employee.supplier_id = ? AND employee.id IN ($ids)
            ), dated AS (
                SELECT people.*, GREATEST(COALESCE(people.first_start, ?), ?) AS effective_on
                  FROM people
            )
            SELECT person.id, person.full_name AS legacy_name, person.birth_date AS legacy_birth_date,
                   person.effective_on, person.first_start, identity_row.full_name, identity_row.first_name,
                   identity_row.last_name, identity_row.birth_surname, identity_row.birth_date,
                   identity_row.citizenship_country_code,
                   address_row.street_line, address_row.city, address_row.postal_code, address_row.country_code,
                   residence_row.residence, residence_row.country_code AS tax_country,
                   birth.id AS birth_id, birth.value_ciphertext AS birth_ciphertext, birth.value_hash AS birth_hash,
                   tax.id AS tax_id, tax.value_ciphertext AS tax_ciphertext, tax.value_hash AS tax_hash,
                   supplier.company_name AS employer_name, supplier.display_name AS employer_display_name,
                   supplier.street AS employer_street, supplier.street_number_pop, supplier.street_number_orient,
                   supplier.city AS employer_city,
                   supplier.zip AS employer_postal_code, country.iso2 AS employer_country,
                   EXISTS(SELECT 1 FROM payroll_person_identity_history any_identity
                           WHERE any_identity.supplier_id = person.supplier_id AND any_identity.employee_id = person.id)
                       AS has_identity_history
              FROM dated person
              JOIN supplier ON supplier.id = person.supplier_id
              LEFT JOIN countries country ON country.id = supplier.country_id
              LEFT JOIN payroll_person_identity_history identity_row
                ON identity_row.supplier_id = person.supplier_id AND identity_row.id = (
                    SELECT h.id FROM payroll_person_identity_history h
                     WHERE h.supplier_id = person.supplier_id AND h.employee_id = person.id
                       AND h.effective_from <= person.effective_on
                       AND (h.effective_to IS NULL OR h.effective_to >= person.effective_on)
                     ORDER BY h.effective_from DESC, h.id DESC LIMIT 1)
              LEFT JOIN payroll_person_addresses address_row
                ON address_row.supplier_id = person.supplier_id AND address_row.id = (
                    SELECT a.id FROM payroll_person_addresses a
                     WHERE a.supplier_id = person.supplier_id AND a.employee_id = person.id AND a.address_type = 'residence'
                       AND a.effective_from <= person.effective_on
                       AND (a.effective_to IS NULL OR a.effective_to >= person.effective_on)
                     ORDER BY a.effective_from DESC, a.id DESC LIMIT 1)
              LEFT JOIN payroll_person_tax_residences residence_row
                ON residence_row.supplier_id = person.supplier_id AND residence_row.id = (
                    SELECT r.id FROM payroll_person_tax_residences r
                     WHERE r.supplier_id = person.supplier_id AND r.employee_id = person.id
                       AND r.effective_from <= person.effective_on
                       AND (r.effective_to IS NULL OR r.effective_to >= person.effective_on)
                     ORDER BY r.effective_from DESC, r.id DESC LIMIT 1)
              LEFT JOIN payroll_person_identifiers birth
                ON birth.supplier_id = person.supplier_id AND birth.employee_id = person.id
               AND birth.identifier_type = 'birth_number'
              LEFT JOIN payroll_person_identifiers tax
                ON tax.supplier_id = person.supplier_id AND tax.employee_id = person.id
               AND tax.identifier_type = 'foreign_tax_identifier' AND residence_row.residence = 'non-resident'"
        );
        $statement->execute([$to, $to, $from, $supplierId, ...$employeeIds, $from, $from]);

        return array_column($statement->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }

    /**
     * @param non-empty-array<int,string> $dates Rozhodný den podle osoby
     * @return list<array<string,mixed>>
     */
    public function registrationProfiles(int $supplierId, array $dates): array
    {
        $parts = implode(' UNION ALL ', array_fill(0, count($dates), 'SELECT CAST(? AS UNSIGNED) AS employee_id, CAST(? AS DATE) AS effective_on'));
        $parameters = [];
        foreach ($dates as $employeeId => $effectiveOn) {
            array_push($parameters, $employeeId, $effectiveOn);
        }
        $statement = $this->db->pdo()->prepare(
            "WITH dated AS ($parts)
            SELECT profile.supplier_id, profile.employee_id, profile.employment_id,
                   profile.status, profile.profile_ciphertext, profile.profile_hash
              FROM dated
              JOIN payroll_employments employment
                ON employment.supplier_id = ? AND employment.employee_id = dated.employee_id
               AND employment.status <> 'no_show'
               AND (employment.actual_start_date <= dated.effective_on
                    OR (employment.actual_start_date IS NULL AND employment.start_date <= dated.effective_on))
               AND (employment.end_date IS NULL OR employment.end_date >= dated.effective_on)
              JOIN payroll_registration_a1_profiles profile
                ON profile.supplier_id = employment.supplier_id AND profile.id = (
                    SELECT p.id FROM payroll_registration_a1_profiles p
                     WHERE p.supplier_id = employment.supplier_id AND p.employment_id = employment.id
                       AND p.effective_on <= dated.effective_on
                     ORDER BY p.row_version DESC, p.id DESC LIMIT 1)
             ORDER BY dated.employee_id, profile.effective_on DESC, employment.is_primary DESC, profile.id DESC"
        );
        $statement->execute([...$parameters, $supplierId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function children(int $supplierId, int $employeeId, string $from, string $to): array
    {
        $statement = $this->db->pdo()->prepare(
            "SELECT id, full_name, given_name, family_name, birth_date, birth_number_ciphertext, birth_number_hash,
                    ztp_p, ztp_p_granted_on, student, existence_from
               FROM payroll_dependants
              WHERE supplier_id = ? AND employee_id = ?
                AND relation IN ('child_own', 'child_adopted', 'child_in_care', 'child_of_spouse', 'grandchild')
                AND existence_from <= ? AND (existence_to IS NULL OR existence_to >= ?)
              ORDER BY birth_date, id"
        );
        $statement->execute([$supplierId, $employeeId, $to, $from]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
