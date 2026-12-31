<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Payroll\Employment\PayrollOpenAgreements;
use MyInvoice\Service\Payroll\IncomeTax\ChildCreditClaimWindow;
use MyInvoice\Service\Payroll\PayrollApprovedPeriodFreeze;
use MyInvoice\Service\Payroll\PayrollDependantCreditPreview;
use MyInvoice\Service\Payroll\PayrollDependantValidator;
use MyInvoice\Service\Payroll\Security\PayrollRevealPurpose;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveField;
use PDO;

/**
 * Evidence vyživovaných osob (MZ-04-W05).
 *
 * Nárok na daňové zvýhodnění se NEUKLÁDÁ do nové tabulky — zapisuje se do
 * `payroll_person_tax_child_claims` (migrace 1256), tedy přesně tam, odkud ho
 * čte snímek mzdové revize a měsíční výpočet daně. Tady přibyla jen osoba
 * (`payroll_dependants`) a vazba `dependant_id`.
 *
 * @phpstan-import-type DependantInput from \MyInvoice\Service\Payroll\PayrollDependantValidator
 * @phpstan-import-type ClaimInput from \MyInvoice\Service\Payroll\PayrollDependantValidator
 * @phpstan-type DependantsView array{
 *   employee_id:int,
 *   effective_on:string,
 *   frozen_through:?string,
 *   dependants:list<array<string,mixed>>
 * }
 */
final class PayrollDependantRepository
{
    private const SAVEPOINT = 'payroll_dependant_save';
    private const OPEN_END = '9999-12-31';

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollSensitiveData $sensitiveData,
        private readonly PayrollDependantValidator $validator,
        private readonly PayrollDependantCreditPreview $preview,
        private readonly ActivityLogger $activityLogger,
        private readonly PayrollApprovedPeriodFreeze $freeze,
    ) {}

    /** @return DependantsView|null */
    public function overview(
        int $supplierId,
        int $employeeId,
        string $effectiveOn,
    ): ?array {
        $exists = $this->db->pdo()->prepare(
            'SELECT id FROM payroll_employees WHERE supplier_id = ? AND id = ?'
        );
        $exists->execute([$supplierId, $employeeId]);
        if ($exists->fetchColumn() === false) {
            return null;
        }

        $frozenThrough = $this->frozenThrough($supplierId);
        $claimsByDependant = $this->claimRows($supplierId, $employeeId);

        $statement = $this->db->pdo()->prepare(
            'SELECT id, relation, full_name, given_name, family_name,
                    birth_date, birth_number_masked,
                    birth_number_hash, ztp_p, ztp_p_granted_on, student, existence_from,
                    existence_to, note, row_version, created_at, updated_at
               FROM payroll_dependants
              WHERE supplier_id = ? AND employee_id = ?
              ORDER BY birth_date ASC, id ASC'
        );
        $statement->execute([$supplierId, $employeeId]);

        $dependants = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $fetched) {
            $row = $this->assoc($fetched);
            $id = (int) $row['id'];
            $relation = (string) $row['relation'];
            $existenceFrom = (string) $row['existence_from'];
            $existenceTo = $row['existence_to'] === null
                ? null
                : (string) $row['existence_to'];
            $claims = [];
            foreach ($claimsByDependant[$id] ?? [] as $claim) {
                $claims[] = $this->presentClaim(
                    $supplierId,
                    $employeeId,
                    $claim,
                    $relation,
                    (string) $row['birth_date'],
                    $existenceFrom,
                    $existenceTo,
                    $effectiveOn,
                    $frozenThrough,
                    $row['ztp_p_granted_on'] === null ? null : (string) $row['ztp_p_granted_on'],
                );
            }

            $dependants[] = [
                'id' => $id,
                'relation' => $relation,
                'full_name' => (string) $row['full_name'],
                'given_name' => $row['given_name'] === null
                    ? null
                    : (string) $row['given_name'],
                'family_name' => $row['family_name'] === null
                    ? null
                    : (string) $row['family_name'],
                'birth_date' => (string) $row['birth_date'],
                'birth_number_masked' => $row['birth_number_masked'] === null
                    ? null
                    : (string) $row['birth_number_masked'],
                'has_birth_number' => $row['birth_number_hash'] !== null,
                'ztp_p' => (bool) $row['ztp_p'],
                'ztp_p_granted_on' => $row['ztp_p_granted_on'] === null
                    ? null
                    : (string) $row['ztp_p_granted_on'],
                'ztp_p_double_from' => $row['ztp_p_granted_on'] === null
                    ? null
                    : ChildCreditClaimWindow::ztpPEarliestFrom((string) $row['ztp_p_granted_on']),
                'student' => (bool) $row['student'],
                'existence_from' => $existenceFrom,
                'existence_to' => $existenceTo,
                'note' => $row['note'] === null ? null : (string) $row['note'],
                'can_claim_monthly' => in_array(
                    $relation,
                    PayrollDependantValidator::CHILD_RELATIONS,
                    true,
                ),
                'row_version' => (int) $row['row_version'],
                'claims' => $claims,
            ];
        }

        return [
            'employee_id' => $employeeId,
            'effective_on' => $effectiveOn,
            'frozen_through' => $frozenThrough,
            'dependants' => $dependants,
        ];
    }

    /**
     * @param DependantInput $data
     * @return DependantsView
     */
    public function createDependant(
        int $supplierId,
        int $employeeId,
        array $data,
        string $effectiveOn,
        ?int $userId,
        ?string $ip,
        ?string $userAgent,
    ): array {
        return $this->transactional(
            $supplierId,
            $employeeId,
            $effectiveOn,
            function () use ($supplierId, $employeeId, $data, $userId, $ip, $userAgent): void {
                $insert = $this->db->pdo()->prepare(
                    'INSERT INTO payroll_dependants
                        (supplier_id, employee_id, relation, full_name,
                         given_name, family_name, birth_date,
                         ztp_p, ztp_p_granted_on, student, existence_from, existence_to, note,
                         created_by, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $insert->execute([
                    $supplierId,
                    $employeeId,
                    $data['relation'],
                    $data['full_name'],
                    $data['given_name'],
                    $data['family_name'],
                    $data['birth_date'],
                    (int) $data['ztp_p'],
                    $data['ztp_p_granted_on'] ?? null,
                    (int) $data['student'],
                    $data['existence_from'],
                    $data['existence_to'],
                    $data['note'],
                    $userId,
                    $userId,
                ]);
                $id = (int) $this->db->pdo()->lastInsertId();
                if ($data['birth_number'] !== null) {
                    $this->sealBirthNumber(
                        $supplierId,
                        $employeeId,
                        $id,
                        $data['birth_number'],
                    );
                }
                $this->activityLogger->log(
                    'payroll.dependant.created',
                    $userId,
                    'payroll_employee',
                    $employeeId,
                    [
                        'dependant_id' => $id,
                        'relation' => $data['relation'],
                        'has_birth_number' => $data['birth_number'] !== null,
                    ],
                    $ip,
                    $userAgent,
                    $supplierId,
                );
            },
        );
    }

    /**
     * @param DependantInput $data
     * @return DependantsView
     */
    /**
     * Smazání omylem založené vyživované osoby.
     *
     * Evidence uměla osoby jen zakládat a měnit — vyživovaná osoba zapsaná
     * u špatného zaměstnance nebo podruhé se z aplikace nedala odstranit
     * vůbec. „Ukončit vyživování" není náhrada: ukončená osoba zůstane
     * v přehledu, počítá se do pořadí dětí a nese rodné číslo, které pak
     * u správného zaměstnance narazí na jedinečnost.
     *
     * Maže se jen to, o co se ještě nic neopírá: osoba bez jediného nároku.
     * Nárok se maže vlastní cestou ({@see deleteClaim()}), a ta zase hlídá
     * schválenou mzdu.
     *
     * @return DependantsView
     */
    public function deleteDependant(
        int $supplierId,
        int $employeeId,
        int $dependantId,
        int $expectedVersion,
        string $effectiveOn,
        ?int $userId,
        ?string $ip,
        ?string $userAgent,
    ): array {
        return $this->transactional(
            $supplierId,
            $employeeId,
            $effectiveOn,
            function () use (
                $supplierId,
                $employeeId,
                $dependantId,
                $expectedVersion,
                $userId,
                $ip,
                $userAgent,
            ): void {
                $current = $this->lockDependant($supplierId, $employeeId, $dependantId);
                if ((int) $current['row_version'] !== $expectedVersion) {
                    throw new PayrollDependantConflictException((int) $current['row_version']);
                }
                $claims = $this->db->pdo()->prepare(
                    'SELECT COUNT(*)
                       FROM payroll_person_tax_child_claims
                      WHERE supplier_id = ? AND employee_id = ? AND dependant_id = ?'
                );
                $claims->execute([$supplierId, $employeeId, $dependantId]);
                if ((int) $claims->fetchColumn() > 0) {
                    throw new \InvalidArgumentException(
                        'U téhle osoby je evidovaný nárok na daňové zvýhodnění.'
                        . ' Smažte nejdřív ten nárok, teprve pak půjde smazat'
                        . ' i osobu.',
                    );
                }
                $delete = $this->db->pdo()->prepare(
                    'DELETE FROM payroll_dependants
                      WHERE supplier_id = ? AND employee_id = ? AND id = ?'
                );
                $delete->execute([$supplierId, $employeeId, $dependantId]);
                if ($delete->rowCount() !== 1) {
                    throw new PayrollDependantNotFoundException();
                }
                $this->activityLogger->log(
                    'payroll.dependant.deleted',
                    $userId,
                    'payroll_dependant',
                    $dependantId,
                    [
                        'employee_id' => $employeeId,
                        'relation' => (string) $current['relation'],
                        'existence_from' => (string) $current['existence_from'],
                        'existence_to' => $current['existence_to'] === null
                            ? null
                            : (string) $current['existence_to'],
                    ],
                    $ip,
                    $userAgent,
                    $supplierId,
                );
            },
        );
    }

    /**
     * Smazání omylem zapsaného nároku na daňové zvýhodnění.
     *
     * Nárok šel jen ukončit datem nebo nahradit novou verzí — a obojí je
     * u OMYLU špatně: nárok, který nikdy neměl vzniknout (zapsaný u špatného
     * dítěte nebo s obráceným pořadím), zůstával v evidenci a blokoval pořadí
     * i souběh s jiným poplatníkem.
     *
     * Nemaže se, co kryje schválená mzda — ta z nároku vycházela — ani nárok,
     * na který už navazuje novější verze; ta by po smazání ukazovala do prázdna.
     *
     * @return DependantsView
     */
    public function deleteClaim(
        int $supplierId,
        int $employeeId,
        int $dependantId,
        int $claimId,
        int $expectedVersion,
        string $effectiveOn,
        ?int $userId,
        ?string $ip,
        ?string $userAgent,
    ): array {
        return $this->transactional(
            $supplierId,
            $employeeId,
            $effectiveOn,
            function () use (
                $supplierId,
                $employeeId,
                $dependantId,
                $claimId,
                $expectedVersion,
                $userId,
                $ip,
                $userAgent,
            ): void {
                $claim = $this->lockClaim($supplierId, $employeeId, $dependantId, $claimId);
                if ((int) $claim['row_version'] !== $expectedVersion) {
                    throw new PayrollDependantConflictException((int) $claim['row_version']);
                }
                if ($claim['superseded_by_id'] !== null) {
                    throw new \InvalidArgumentException(
                        'Na tenhle nárok navazuje novější verze. Smažte nejdřív'
                        . ' ji, teprve pak půjde smazat i tenhle nárok.',
                    );
                }
                $frozenThrough = $this->frozenThrough($supplierId);
                $from = (string) $claim['effective_from'];
                if ($frozenThrough !== null && $from <= $frozenThrough) {
                    throw new \InvalidArgumentException(sprintf(
                        'Nárok od %s už kryje schválená mzda (do %s), takže ho'
                        . ' nelze smazat; ukončete ho datem, nebo nejdřív'
                        . ' otevřete mzdový běh k opravě.',
                        PayrollOpenAgreements::czechDate($from),
                        PayrollOpenAgreements::czechDate($frozenThrough),
                    ));
                }
                $delete = $this->db->pdo()->prepare(
                    'DELETE FROM payroll_person_tax_child_claims
                      WHERE supplier_id = ? AND employee_id = ?
                        AND dependant_id = ? AND id = ?'
                );
                $delete->execute([$supplierId, $employeeId, $dependantId, $claimId]);
                if ($delete->rowCount() !== 1) {
                    throw new PayrollDependantNotFoundException();
                }
                // Předchozí verze na smazaný nárok ukazovat nesmí — jinak by
                // zůstala „nahrazená" něčím, co už neexistuje, a nešla by ani
                // opravit ({@see saveClaim()} nahrazené nároky odmítá).
                $this->db->pdo()->prepare(
                    'UPDATE payroll_person_tax_child_claims
                        SET superseded_by_id = NULL, row_version = row_version + 1
                      WHERE supplier_id = ? AND employee_id = ? AND superseded_by_id = ?'
                )->execute([$supplierId, $employeeId, $claimId]);
                $this->activityLogger->log(
                    'payroll.dependant_claim.deleted',
                    $userId,
                    'payroll_dependant',
                    $dependantId,
                    [
                        'employee_id' => $employeeId,
                        'claim_id' => $claimId,
                        'effective_from' => $from,
                        'effective_to' => $claim['effective_to'] === null
                            ? null
                            : (string) $claim['effective_to'],
                        'child_order' => (int) $claim['child_order'],
                    ],
                    $ip,
                    $userAgent,
                    $supplierId,
                );
            },
        );
    }

    public function updateDependant(
        int $supplierId,
        int $employeeId,
        int $dependantId,
        array $data,
        int $expectedVersion,
        string $effectiveOn,
        ?int $userId,
        ?string $ip,
        ?string $userAgent,
    ): array {
        return $this->transactional(
            $supplierId,
            $employeeId,
            $effectiveOn,
            function () use (
                $supplierId,
                $employeeId,
                $dependantId,
                $data,
                $expectedVersion,
                $userId,
                $ip,
                $userAgent,
            ): void {
                $current = $this->lockDependant($supplierId, $employeeId, $dependantId);
                if ((int) $current['row_version'] !== $expectedVersion) {
                    throw new PayrollDependantConflictException(
                        (int) $current['row_version'],
                    );
                }

                $claims = $this->claimRows($supplierId, $employeeId)[$dependantId] ?? [];
                if ($claims !== []
                    && !in_array(
                        $data['relation'],
                        PayrollDependantValidator::CHILD_RELATIONS,
                        true,
                    )
                ) {
                    throw new \InvalidArgumentException(
                        'Osoba s evidovaným nárokem na zvýhodnění nemůže mít vztah'
                        . ' manžel/partner; zvýhodnění náleží jen dítěti.',
                    );
                }
                foreach ($claims as $claim) {
                    if ($claim['superseded_by_id'] !== null) {
                        continue;
                    }
                    $this->assertWithinExistence(
                        (string) $claim['effective_from'],
                        $claim['effective_to'] === null
                            ? null
                            : (string) $claim['effective_to'],
                        $data['birth_date'],
                        $data['existence_from'],
                        $data['existence_to'],
                        $claim['claim_reason'] === null
                            ? null
                            : (string) $claim['claim_reason'],
                    );
                    if ((bool) $claim['ztp_p'] && !$data['ztp_p']) {
                        throw new \InvalidArgumentException(
                            'Osobu nelze odznačit jako ZTP/P, dokud existuje nárok'
                            . ' uplatněný v dvojnásobné výši.',
                        );
                    }
                    if ((bool) $claim['ztp_p']) {
                        $this->assertZtpPFrom(
                            (string) $claim['effective_from'],
                            $data['ztp_p_granted_on'] ?? null,
                        );
                    }
                }

                $update = $this->db->pdo()->prepare(
                    'UPDATE payroll_dependants
                        SET relation = ?, full_name = ?, given_name = ?,
                            family_name = ?, birth_date = ?,
                            ztp_p = ?, ztp_p_granted_on = ?, student = ?, existence_from = ?,
                            existence_to = ?, note = ?, updated_by = ?,
                            row_version = row_version + 1
                      WHERE supplier_id = ? AND employee_id = ? AND id = ?
                        AND row_version = ?'
                );
                $update->execute([
                    $data['relation'],
                    $data['full_name'],
                    $data['given_name'],
                    $data['family_name'],
                    $data['birth_date'],
                    (int) $data['ztp_p'],
                    $data['ztp_p_granted_on'] ?? null,
                    (int) $data['student'],
                    $data['existence_from'],
                    $data['existence_to'],
                    $data['note'],
                    $userId,
                    $supplierId,
                    $employeeId,
                    $dependantId,
                    $expectedVersion,
                ]);
                if ($update->rowCount() !== 1) {
                    throw new PayrollDependantConflictException(
                        (int) $this->lockDependant(
                            $supplierId,
                            $employeeId,
                            $dependantId,
                        )['row_version'],
                    );
                }
                if ($data['birth_number'] !== null) {
                    $this->sealBirthNumber(
                        $supplierId,
                        $employeeId,
                        $dependantId,
                        $data['birth_number'],
                    );
                }
                $this->activityLogger->log(
                    'payroll.dependant.updated',
                    $userId,
                    'payroll_employee',
                    $employeeId,
                    [
                        'dependant_id' => $dependantId,
                        'relation' => $data['relation'],
                        'birth_number_replaced' => $data['birth_number'] !== null,
                    ],
                    $ip,
                    $userAgent,
                    $supplierId,
                );
            },
        );
    }

    /**
     * @param ClaimInput $data
     * @return DependantsView
     */
    public function createClaim(
        int $supplierId,
        int $employeeId,
        int $dependantId,
        array $data,
        string $effectiveOn,
        ?int $userId,
        ?string $ip,
        ?string $userAgent,
    ): array {
        return $this->transactional(
            $supplierId,
            $employeeId,
            $effectiveOn,
            function () use (
                $supplierId,
                $employeeId,
                $dependantId,
                $data,
                $userId,
                $ip,
                $userAgent,
            ): void {
                $dependant = $this->lockDependant($supplierId, $employeeId, $dependantId);
                foreach ($this->splitAtZtpPGrant($data, $dependant) as $part) {
                    $this->assertClaimable($supplierId, $employeeId, $dependant, $part, 0);
                    $id = $this->insertClaim(
                        $supplierId,
                        $employeeId,
                        $dependantId,
                        $part,
                        $userId,
                    );
                    $this->activityLogger->log(
                        'payroll.dependant_claim.created',
                        $userId,
                        'payroll_employee',
                        $employeeId,
                        [
                            'dependant_id' => $dependantId,
                            'claim_id' => $id,
                            'child_order' => $part['child_order'],
                            'credit_status' => $part['credit_status'],
                            'ztp_p' => $part['ztp_p'],
                            'effective_from' => $part['effective_from'],
                            'effective_to' => $part['effective_to'],
                        ],
                        $ip,
                        $userAgent,
                        $supplierId,
                    );
                }
            },
        );
    }

    /**
     * Změna nebo ukončení nároku.
     *
     * Zasahuje-li nárok do období zmrazeného schválenou mzdovou revizí, věcná
     * změna historii nepřepíše: původní řádek se ukončí posledním zmrazeným
     * měsícem a vznikne nová účinná verze od následujícího měsíce.
     *
     * @param ClaimInput $data
     * @return DependantsView
     */
    public function saveClaim(
        int $supplierId,
        int $employeeId,
        int $dependantId,
        int $claimId,
        array $data,
        int $expectedVersion,
        string $effectiveOn,
        ?int $userId,
        ?string $ip,
        ?string $userAgent,
    ): array {
        return $this->transactional(
            $supplierId,
            $employeeId,
            $effectiveOn,
            function () use (
                $supplierId,
                $employeeId,
                $dependantId,
                $claimId,
                $data,
                $expectedVersion,
                $userId,
                $ip,
                $userAgent,
            ): void {
                $dependant = $this->lockDependant($supplierId, $employeeId, $dependantId);
                $claim = $this->lockClaim(
                    $supplierId,
                    $employeeId,
                    $dependantId,
                    $claimId,
                );
                if ((int) $claim['row_version'] !== $expectedVersion) {
                    throw new PayrollDependantConflictException(
                        (int) $claim['row_version'],
                    );
                }
                if ($claim['superseded_by_id'] !== null) {
                    throw new \InvalidArgumentException(
                        'Nahrazený nárok už nelze měnit; upravte jeho novější verzi.',
                    );
                }

                $frozenThrough = $this->frozenThrough($supplierId);
                $frozen = $frozenThrough !== null
                    && (string) $claim['effective_from'] <= $frozenThrough;
                $substantive = $this->substantiveChange($claim, $data);

                if ($frozen && (string) $claim['effective_from'] !== $data['effective_from']) {
                    throw new \InvalidArgumentException(
                        'Začátek nároku už je uzamčený schválenou mzdovou revizí'
                        . ' a nelze jej posunout.',
                    );
                }
                if ($frozen && !$substantive
                    && $data['effective_to'] !== null
                    && $data['effective_to'] < $frozenThrough
                ) {
                    throw new \InvalidArgumentException(
                        'Nárok nelze ukončit uvnitř období uzavřeného schválenou'
                        . ' mzdovou revizí.',
                    );
                }

                if ($frozen && $substantive) {
                    $this->supersedeClaim(
                        $supplierId,
                        $employeeId,
                        $dependantId,
                        $claimId,
                        $claim,
                        $dependant,
                        $data,
                        (string) $frozenThrough,
                        $userId,
                        $ip,
                        $userAgent,
                    );

                    return;
                }

                $this->assertClaimable(
                    $supplierId,
                    $employeeId,
                    $dependant,
                    $data,
                    $claimId,
                );
                $update = $this->db->pdo()->prepare(
                    'UPDATE payroll_person_tax_child_claims
                        SET child_order = ?, credit_status = ?,
                            claim_reason = ?, ztp_p = ?,
                            evidence_status = ?, evidence_reference = ?,
                            shared_household_confirmed = ?,
                            other_claimant_excluded = ?,
                            other_household_caregiver_status = ?,
                            other_caregiver_given_name = ?,
                            other_caregiver_family_name = ?,
                            other_caregiver_birth_date = ?,
                            other_caregiver_birth_number_ciphertext = IF(? = 1, other_caregiver_birth_number_ciphertext, NULL),
                            other_caregiver_birth_number_hash = IF(? = 1, other_caregiver_birth_number_hash, NULL),
                            other_caregiver_birth_number_masked = IF(? = 1, other_caregiver_birth_number_masked, NULL),
                            effective_from = ?, effective_to = ?,
                            updated_by = ?, row_version = row_version + 1
                      WHERE supplier_id = ? AND employee_id = ?
                        AND dependant_id = ? AND id = ? AND row_version = ?'
                );
                // Rodné číslo jiné osoby zůstává jen u kladné odpovědi; nové ho po úpravě zapečetí.
                $keepBirthNumber = (int) ($data['other_household_caregiver_status'] === 'present');
                $update->execute([
                    $data['child_order'],
                    $data['credit_status'],
                    $data['claim_reason'],
                    (int) $data['ztp_p'],
                    $data['evidence_status'],
                    $data['evidence_reference'],
                    (int) $data['shared_household_confirmed'],
                    (int) $data['other_claimant_excluded'],
                    $data['other_household_caregiver_status'],
                    $data['other_caregiver_given_name'],
                    $data['other_caregiver_family_name'],
                    $data['other_caregiver_birth_date'],
                    $keepBirthNumber,
                    $keepBirthNumber,
                    $keepBirthNumber,
                    $data['effective_from'],
                    $data['effective_to'],
                    $userId,
                    $supplierId,
                    $employeeId,
                    $dependantId,
                    $claimId,
                    $expectedVersion,
                ]);
                if ($update->rowCount() !== 1) {
                    throw new PayrollDependantConflictException(
                        (int) $this->lockClaim(
                            $supplierId,
                            $employeeId,
                            $dependantId,
                            $claimId,
                        )['row_version'],
                    );
                }
                $this->sealCaregiverBirthNumber($supplierId, $employeeId, $claimId, $data);
                $this->activityLogger->log(
                    'payroll.dependant_claim.updated',
                    $userId,
                    'payroll_employee',
                    $employeeId,
                    [
                        'dependant_id' => $dependantId,
                        'claim_id' => $claimId,
                        'child_order' => $data['child_order'],
                        'credit_status' => $data['credit_status'],
                        'effective_to' => $data['effective_to'],
                    ],
                    $ip,
                    $userAgent,
                    $supplierId,
                );
            },
        );
    }

    /**
     * @param array<string,mixed> $claim
     * @param array<string,mixed> $dependant
     * @param ClaimInput $data
     */
    private function supersedeClaim(
        int $supplierId,
        int $employeeId,
        int $dependantId,
        int $claimId,
        array $claim,
        array $dependant,
        array $data,
        string $frozenThrough,
        ?int $userId,
        ?string $ip,
        ?string $userAgent,
    ): void {
        $nextFrom = (new DateTimeImmutable($frozenThrough))
            ->modify('+1 day')
            ->format('Y-m-d');
        if ($data['effective_to'] !== null && $data['effective_to'] < $nextFrom) {
            throw new \InvalidArgumentException(
                'Nová verze nároku musí platit nejdříve od ' . PayrollOpenAgreements::czechDate($nextFrom) . '.',
            );
        }
        $previousTo = $claim['effective_to'] === null
            ? null
            : (string) $claim['effective_to'];
        if ($previousTo !== null && $previousTo < $frozenThrough) {
            throw new \InvalidArgumentException(
                'Ukončený nárok mimo uzavřené období už nelze nahradit.',
            );
        }

        $close = $this->db->pdo()->prepare(
            'UPDATE payroll_person_tax_child_claims
                SET effective_to = ?, updated_by = ?, row_version = row_version + 1
              WHERE supplier_id = ? AND employee_id = ? AND id = ?'
        );
        $close->execute([
            $frozenThrough,
            $userId,
            $supplierId,
            $employeeId,
            $claimId,
        ]);
        if ($close->rowCount() !== 1) {
            throw new PayrollDependantNotFoundException();
        }

        $replacement = $data;
        $replacement['effective_from'] = $nextFrom;
        // Šifra rodného čísla je vázaná na řádek nároku; nová verze ho od předchozí
        // převezme jen přezapečetěním, pokud ho úprava sama nenese.
        if (($replacement['other_caregiver_birth_number'] ?? null) === null
            && $replacement['other_household_caregiver_status'] === 'present'
            && is_string($claim['other_caregiver_birth_number_ciphertext'] ?? null)
        ) {
            $replacement['other_caregiver_birth_number'] = $this->sensitiveData->reveal(
                (string) $claim['other_caregiver_birth_number_ciphertext'],
                PayrollSensitiveField::PERSONAL_IDENTIFIER,
                $supplierId,
                $claimId,
                PayrollRevealPurpose::RESEAL_NEW_VERSION,
            );
        }
        $this->assertClaimable(
            $supplierId,
            $employeeId,
            $dependant,
            $replacement,
            $claimId,
        );
        $newId = $this->insertClaim(
            $supplierId,
            $employeeId,
            $dependantId,
            $replacement,
            $userId,
        );

        $link = $this->db->pdo()->prepare(
            'UPDATE payroll_person_tax_child_claims
                SET superseded_by_id = ?
              WHERE supplier_id = ? AND employee_id = ? AND id = ?'
        );
        $link->execute([$newId, $supplierId, $employeeId, $claimId]);

        $this->activityLogger->log(
            'payroll.dependant_claim.superseded',
            $userId,
            'payroll_employee',
            $employeeId,
            [
                'dependant_id' => $dependantId,
                'claim_id' => $claimId,
                'replacement_claim_id' => $newId,
                'frozen_through' => $frozenThrough,
                'effective_from' => $nextFrom,
            ],
            $ip,
            $userAgent,
            $supplierId,
        );
    }

    /** @param ClaimInput $data */
    private function insertClaim(
        int $supplierId,
        int $employeeId,
        int $dependantId,
        array $data,
        ?int $userId,
    ): int {
        $insert = $this->db->pdo()->prepare(
            'INSERT INTO payroll_person_tax_child_claims
                (supplier_id, employee_id, dependant_id, child_reference,
                 child_order, credit_status, claim_reason, ztp_p, evidence_status,
                 shared_household_confirmed, other_claimant_excluded,
                 other_household_caregiver_status, other_caregiver_given_name,
                 other_caregiver_family_name, other_caregiver_birth_date,
                 effective_from, effective_to, evidence_reference,
                 created_by, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([
            $supplierId,
            $employeeId,
            $dependantId,
            $this->childReference($dependantId),
            $data['child_order'],
            $data['credit_status'],
            $data['claim_reason'],
            (int) $data['ztp_p'],
            $data['evidence_status'],
            (int) $data['shared_household_confirmed'],
            (int) $data['other_claimant_excluded'],
            $data['other_household_caregiver_status'],
            $data['other_caregiver_given_name'],
            $data['other_caregiver_family_name'],
            $data['other_caregiver_birth_date'],
            $data['effective_from'],
            $data['effective_to'],
            $data['evidence_reference'],
            $userId,
            $userId,
        ]);
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->sealCaregiverBirthNumber($supplierId, $employeeId, $id, $data);

        return $id;
    }

    /**
     * Rodné číslo jiné osoby vyživující tytéž děti (JMHZ 10434), šifrované pro daný
     * řádek nároku. Bez rodného čísla v úpravě se uložené nemění.
     *
     * @param ClaimInput $data
     */
    private function sealCaregiverBirthNumber(int $supplierId, int $employeeId, int $claimId, array $data): void
    {
        $plaintext = $data['other_caregiver_birth_number'] ?? null;
        if (!is_string($plaintext) || $data['other_household_caregiver_status'] !== 'present') {
            return;
        }
        $sealed = $this->sensitiveData->seal(
            $plaintext,
            PayrollSensitiveField::PERSONAL_IDENTIFIER,
            $supplierId,
            $claimId,
        );
        $update = $this->db->pdo()->prepare(
            'UPDATE payroll_person_tax_child_claims
                SET other_caregiver_birth_number_ciphertext = ?,
                    other_caregiver_birth_number_hash = ?,
                    other_caregiver_birth_number_masked = ?
              WHERE supplier_id = ? AND employee_id = ? AND id = ?'
        );
        $update->execute([
            $sealed->ciphertext,
            $sealed->lookupHash,
            $sealed->masked,
            $supplierId,
            $employeeId,
            $claimId,
        ]);
    }

    private function childReference(int $dependantId): string
    {
        return 'dependant-' . $dependantId;
    }

    /**
     * @param array<string,mixed> $dependant
     * @param ClaimInput $data
     */
    private function assertClaimable(
        int $supplierId,
        int $employeeId,
        array $dependant,
        array $data,
        int $excludeClaimId,
    ): void {
        $relation = (string) $dependant['relation'];
        if (!in_array($relation, PayrollDependantValidator::CHILD_RELATIONS, true)) {
            throw new \InvalidArgumentException(
                'Měsíční daňové zvýhodnění lze uplatnit jen na dítě; slevu na'
                . ' manžela/partnera řeší až roční zúčtování.',
            );
        }
        if ($data['ztp_p'] && !(bool) $dependant['ztp_p']) {
            throw new \InvalidArgumentException(
                'Dvojnásobné zvýhodnění vyžaduje, aby osoba byla vedena jako ZTP/P.',
            );
        }
        if ($data['ztp_p']) {
            $this->assertZtpPFrom(
                $data['effective_from'],
                ($dependant['ztp_p_granted_on'] ?? null) === null ? null : (string) $dependant['ztp_p_granted_on'],
            );
        }
        $this->assertWithinExistence(
            $data['effective_from'],
            $data['effective_to'],
            (string) $dependant['birth_date'],
            (string) $dependant['existence_from'],
            $dependant['existence_to'] === null
                ? null
                : (string) $dependant['existence_to'],
            $data['claim_reason'],
        );

        if ($data['evidence_status'] === 'verified'
            && !$this->hasSignedDeclaration(
                $supplierId,
                $employeeId,
                $data['effective_from'],
            )
        ) {
            throw new \InvalidArgumentException(
                'Doložený nárok vyžaduje podepsané prohlášení poplatníka platné'
                . ' k počátku nároku.',
            );
        }

        $dependantId = (int) $dependant['id'];
        $to = $data['effective_to'] ?? self::OPEN_END;

        $overlap = $this->db->pdo()->prepare(
            'SELECT id
               FROM payroll_person_tax_child_claims
              WHERE supplier_id = ? AND employee_id = ? AND dependant_id = ?
                AND id <> ?
                AND effective_from <= ?
                AND COALESCE(effective_to, ?) >= ?
              LIMIT 1'
        );
        $overlap->execute([
            $supplierId,
            $employeeId,
            $dependantId,
            $excludeClaimId,
            $to,
            self::OPEN_END,
            $data['effective_from'],
        ]);
        if ($overlap->fetchColumn() !== false) {
            throw new \InvalidArgumentException(
                'Nárok na totéž dítě se u tohoto poplatníka překrývá s jiným'
                . ' obdobím uplatnění.',
            );
        }

        $order = $this->db->pdo()->prepare(
            'SELECT id
               FROM payroll_person_tax_child_claims
              WHERE supplier_id = ? AND employee_id = ? AND child_order = ?
                AND id <> ?
                AND effective_from <= ?
                AND COALESCE(effective_to, ?) >= ?
              LIMIT 1'
        );
        $order->execute([
            $supplierId,
            $employeeId,
            $data['child_order'],
            $excludeClaimId,
            $to,
            self::OPEN_END,
            $data['effective_from'],
        ]);
        if ($order->fetchColumn() !== false) {
            throw new \InvalidArgumentException(
                'Pořadí dítěte ' . $data['child_order'] . ' už je ve stejném období'
                . ' u tohoto poplatníka obsazené.',
            );
        }

        if ($dependant['birth_number_hash'] !== null) {
            // § 35c odst. 9: v jednom měsíci smí dítě uplatnit jen jeden
            // poplatník. Oba rodiče u téhož zaměstnavatele ale mít totéž dítě
            // v evidenci smí — jeden ho uplatňuje, druhý ho uvádí s „N". Kolizí
            // je proto jen dvojice se STEJNÝM stavem: dva uplatňující, nebo dva,
            // kteří oba tvrdí, že uplatňuje ten druhý.
            $shared = $this->db->pdo()->prepare(
                'SELECT claim.id
                   FROM payroll_person_tax_child_claims claim
                   JOIN payroll_dependants person
                     ON person.supplier_id = claim.supplier_id
                    AND person.id = claim.dependant_id
                  WHERE claim.supplier_id = ?
                    AND claim.employee_id <> ?
                    AND person.birth_number_hash = ?
                    AND claim.credit_status = ?
                    AND claim.superseded_by_id IS NULL
                    AND claim.effective_from <= ?
                    AND COALESCE(claim.effective_to, ?) >= ?
                  LIMIT 1'
            );
            $shared->execute([
                $supplierId,
                $employeeId,
                $dependant['birth_number_hash'],
                $data['credit_status'],
                $to,
                self::OPEN_END,
                $data['effective_from'],
            ]);
            if ($shared->fetchColumn() !== false) {
                throw new \InvalidArgumentException(
                    $data['credit_status'] === 'claimed_by_other'
                        ? 'Totéž dítě už ve stejném období uvádí jiný poplatník'
                            . ' u tohoto zaměstnavatele jako uplatňované někým jiným.'
                            . ' Zvýhodnění musí jeden z nich uplatňovat.'
                        : 'Totéž dítě už ve stejném období uplatňuje jiný poplatník'
                            . ' u tohoto zaměstnavatele.',
                );
            }
        }
    }

    /**
     * Nárok s dvojnásobkem ZTP/P, který začíná dřív, než průkaz platil od
     * počátku měsíce, se při založení rozdělí: do měsíce přiznání běží
     * v základní výši, od prvního celého měsíce dvojnásobně. Účetní tak
     * zadá jeden nárok a pravidlo § 35c odst. 10 se uplatní samo.
     *
     * @param ClaimInput $data
     * @param array<string,mixed> $dependant
     * @return list<ClaimInput>
     */
    private function splitAtZtpPGrant(array $data, array $dependant): array
    {
        $grantedOn = $dependant['ztp_p_granted_on'] ?? null;
        if (!$data['ztp_p'] || $grantedOn === null) {
            return [$data];
        }
        $doubleFrom = ChildCreditClaimWindow::ztpPEarliestFrom((string) $grantedOn);
        if ($data['effective_from'] >= $doubleFrom) {
            return [$data];
        }
        $single = $data;
        $single['ztp_p'] = false;
        if ($data['effective_to'] !== null && $data['effective_to'] < $doubleFrom) {
            return [$single];
        }
        $single['effective_to'] = (new DateTimeImmutable($doubleFrom))
            ->modify('-1 day')
            ->format('Y-m-d');
        $double = $data;
        $double['effective_from'] = $doubleFrom;

        return [$single, $double];
    }

    /**
     * Dvojnásobek ZTP/P nejdřív za měsíc, na jehož počátku průkaz platil
     * (§ 35c odst. 7 a 10 ZDP). Bez evidovaného dne přiznání se nekontroluje.
     */
    private function assertZtpPFrom(string $claimFrom, ?string $grantedOn): void
    {
        if ($grantedOn === null) {
            return;
        }
        $doubleFrom = ChildCreditClaimWindow::ztpPEarliestFrom($grantedOn);
        if ($claimFrom < $doubleFrom) {
            throw new \InvalidArgumentException(sprintf(
                'Dvojnásobné zvýhodnění (ZTP/P) náleží až od %s; průkaz byl přiznán %s'
                . ' a zvýhodnění se uplatní za měsíc, na jehož počátku průkaz platil.'
                . ' Nárok ve dvojnásobné výši zadejte od %s, do té doby v základní výši.',
                (new DateTimeImmutable($doubleFrom))->format('j. n. Y'),
                (new DateTimeImmutable($grantedOn))->format('j. n. Y'),
                (new DateTimeImmutable($doubleFrom))->format('j. n. Y'),
            ));
        }
    }

    /**
     * Období nároku proti období vyživování — pravidlo „na jehož počátku"
     * a jeho výjimky drží {@see ChildCreditClaimWindow}.
     */
    private function assertWithinExistence(
        string $from,
        ?string $to,
        string $birthDate,
        string $existenceFrom,
        ?string $existenceTo,
        ?string $claimReason,
    ): void {
        $earliest = ChildCreditClaimWindow::earliestFrom($birthDate, $existenceFrom, $claimReason);
        if ($from < $earliest) {
            throw new \InvalidArgumentException(sprintf(
                'Nárok může začít nejdříve %s. Vyživování začíná v průběhu měsíce'
                . ' a ten patří do nároku jen v měsíci narození, osvojení, převzetí'
                . ' do péče nebo zahájení studia (zvolte ho jako důvod nároku).',
                $earliest,
            ));
        }
        $latest = ChildCreditClaimWindow::latestTo($existenceTo);
        if ($latest !== null && ($to === null || $to > $latest)) {
            throw new \InvalidArgumentException(sprintf(
                'Nárok nemůže trvat déle než do konce měsíce, ve kterém vyživování'
                . ' končí (nejpozději %s).',
                $latest,
            ));
        }
    }

    private function hasSignedDeclaration(
        int $supplierId,
        int $employeeId,
        string $on,
    ): bool {
        $statement = $this->db->pdo()->prepare(
            "SELECT id
               FROM payroll_person_tax_declarations
              WHERE supplier_id = ? AND employee_id = ?
                AND status = 'signed'
                AND effective_from <= ?
                AND (effective_to IS NULL OR effective_to >= ?)
              LIMIT 1"
        );
        $statement->execute([$supplierId, $employeeId, $on, $on]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * @param array<string,mixed> $claim
     * @param ClaimInput $data
     */
    private function substantiveChange(array $claim, array $data): bool
    {
        return (int) $claim['child_order'] !== $data['child_order']
            || (string) ($claim['credit_status'] ?? 'claimed') !== $data['credit_status']
            || (bool) $claim['ztp_p'] !== $data['ztp_p']
            || (string) $claim['evidence_status'] !== $data['evidence_status']
            || ($claim['evidence_reference'] === null
                ? null
                : (string) $claim['evidence_reference']) !== $data['evidence_reference']
            || ($claim['claim_reason'] === null
                ? null
                : (string) $claim['claim_reason']) !== $data['claim_reason']
            || (bool) $claim['shared_household_confirmed']
                !== $data['shared_household_confirmed']
            || (bool) $claim['other_claimant_excluded']
                !== $data['other_claimant_excluded'];
    }

    private function sealBirthNumber(
        int $supplierId,
        int $employeeId,
        int $dependantId,
        string $plaintext,
    ): void {
        $sealed = $this->sensitiveData->seal(
            $plaintext,
            PayrollSensitiveField::PERSONAL_IDENTIFIER,
            $supplierId,
            $dependantId,
        );
        $update = $this->db->pdo()->prepare(
            'UPDATE payroll_dependants
                SET birth_number_ciphertext = ?, birth_number_hash = ?,
                    birth_number_masked = ?
              WHERE supplier_id = ? AND employee_id = ? AND id = ?'
        );
        $update->execute([
            $sealed->ciphertext,
            $sealed->lookupHash,
            $sealed->masked,
            $supplierId,
            $employeeId,
            $dependantId,
        ]);
        if ($update->rowCount() < 1) {
            throw new PayrollDependantNotFoundException();
        }
    }

    /** @return array<string,mixed> */
    private function lockDependant(
        int $supplierId,
        int $employeeId,
        int $dependantId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, relation, ztp_p, ztp_p_granted_on, birth_date, existence_from, existence_to,
                    birth_number_hash, row_version
               FROM payroll_dependants
              WHERE supplier_id = ? AND employee_id = ? AND id = ?
              FOR UPDATE'
        );
        $statement->execute([$supplierId, $employeeId, $dependantId]);
        $fetched = $statement->fetch(PDO::FETCH_ASSOC);
        if ($fetched === false) {
            throw new PayrollDependantNotFoundException();
        }

        return $this->assoc($fetched);
    }

    /** @return array<string,mixed> */
    private function lockClaim(
        int $supplierId,
        int $employeeId,
        int $dependantId,
        int $claimId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, child_order, credit_status, claim_reason, ztp_p,
                    evidence_status, evidence_reference, shared_household_confirmed,
                    other_claimant_excluded, other_household_caregiver_status,
                    other_caregiver_given_name, other_caregiver_family_name,
                    other_caregiver_birth_date, other_caregiver_birth_number_ciphertext,
                    effective_from, effective_to,
                    superseded_by_id, row_version
               FROM payroll_person_tax_child_claims
              WHERE supplier_id = ? AND employee_id = ? AND dependant_id = ?
                AND id = ?
              FOR UPDATE'
        );
        $statement->execute([$supplierId, $employeeId, $dependantId, $claimId]);
        $fetched = $statement->fetch(PDO::FETCH_ASSOC);
        if ($fetched === false) {
            throw new PayrollDependantNotFoundException();
        }

        return $this->assoc($fetched);
    }

    /** @return array<int,list<array<string,mixed>>> */
    private function claimRows(int $supplierId, int $employeeId): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, dependant_id, child_reference, child_order, credit_status,
                    claim_reason, ztp_p, evidence_status, evidence_reference,
                    shared_household_confirmed, other_claimant_excluded,
                    other_household_caregiver_status, other_caregiver_given_name,
                    other_caregiver_family_name, other_caregiver_birth_date,
                    other_caregiver_birth_number_masked,
                    effective_from, effective_to, superseded_by_id, row_version
               FROM payroll_person_tax_child_claims
              WHERE supplier_id = ? AND employee_id = ? AND dependant_id IS NOT NULL
              ORDER BY effective_from DESC, id DESC'
        );
        $statement->execute([$supplierId, $employeeId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $fetched) {
            $row = $this->assoc($fetched);
            $result[(int) $row['dependant_id']][] = $row;
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $claim
     * @return array<string,mixed>
     */
    private function presentClaim(
        int $supplierId,
        int $employeeId,
        array $claim,
        string $relation,
        string $birthDate,
        string $existenceFrom,
        ?string $existenceTo,
        string $effectiveOn,
        ?string $frozenThrough,
        ?string $ztpPGrantedOn = null,
    ): array {
        $from = (string) $claim['effective_from'];
        $to = $claim['effective_to'] === null ? null : (string) $claim['effective_to'];
        $reference = $this->referenceMonth($effectiveOn, $from, $to);
        $creditStatus = (string) ($claim['credit_status'] ?? 'claimed');
        $claimedByOther = $creditStatus === 'claimed_by_other';

        $blockers = [];
        if (!in_array($relation, PayrollDependantValidator::CHILD_RELATIONS, true)) {
            $blockers[] = 'relation_not_child';
        }
        if ((string) $claim['evidence_status'] !== 'verified') {
            $blockers[] = 'evidence_unverified';
        }
        if (!(bool) $claim['shared_household_confirmed']) {
            $blockers[] = 'shared_household_unconfirmed';
        }
        // U dítěte „N" je souběh s druhým poplatníkem samotný smysl záznamu,
        // ne překážka.
        if (!$claimedByOther && !(bool) $claim['other_claimant_excluded']) {
            $blockers[] = 'other_claimant_not_excluded';
        }
        if (!$this->hasSignedDeclaration($supplierId, $employeeId, $reference)) {
            $blockers[] = 'declaration_missing';
        }
        if (!ChildCreditClaimWindow::contains(
            $from,
            $to,
            $birthDate,
            $existenceFrom,
            $existenceTo,
            $claim['claim_reason'] === null ? null : (string) $claim['claim_reason'],
        )) {
            $blockers[] = 'outside_existence';
        }
        // Starší nárok se ZTP/P zapsaný dřív, než se den přiznání evidoval.
        if ((bool) $claim['ztp_p'] && $ztpPGrantedOn !== null
            && $from < ChildCreditClaimWindow::ztpPEarliestFrom($ztpPGrantedOn)
        ) {
            $blockers[] = 'ztp_p_before_grant';
        }
        if ($claim['superseded_by_id'] !== null) {
            $blockers[] = 'superseded';
        }

        return [
            'id' => (int) $claim['id'],
            'child_reference' => (string) $claim['child_reference'],
            'child_order' => (int) $claim['child_order'],
            'credit_status' => $creditStatus,
            'claim_reason' => $claim['claim_reason'] === null
                ? null
                : (string) $claim['claim_reason'],
            'ztp_p' => (bool) $claim['ztp_p'],
            'evidence_status' => (string) $claim['evidence_status'],
            'evidence_reference' => $claim['evidence_reference'] === null
                ? null
                : (string) $claim['evidence_reference'],
            'shared_household_confirmed' => (bool) $claim['shared_household_confirmed'],
            'other_claimant_excluded' => (bool) $claim['other_claimant_excluded'],
            'other_household_caregiver_status' =>
                (string) ($claim['other_household_caregiver_status'] ?? 'unknown'),
            'other_caregiver_given_name' =>
                $claim['other_caregiver_given_name'] === null
                    ? null
                    : (string) $claim['other_caregiver_given_name'],
            'other_caregiver_family_name' =>
                $claim['other_caregiver_family_name'] === null
                    ? null
                    : (string) $claim['other_caregiver_family_name'],
            'other_caregiver_birth_date' =>
                $claim['other_caregiver_birth_date'] === null
                    ? null
                    : (string) $claim['other_caregiver_birth_date'],
            'other_caregiver_birth_number_masked' =>
                ($claim['other_caregiver_birth_number_masked'] ?? null) === null
                    ? null
                    : (string) $claim['other_caregiver_birth_number_masked'],
            'effective_from' => $from,
            'effective_to' => $to,
            'superseded_by_id' => $claim['superseded_by_id'] === null
                ? null
                : (int) $claim['superseded_by_id'],
            'row_version' => (int) $claim['row_version'],
            'is_frozen' => $frozenThrough !== null && $from <= $frozenThrough,
            'blockers' => $blockers,
            'credit' => $claimedByOther
                ? $this->preview->claimedByOther()
                : $this->preview->monthly(
                    (int) $claim['child_order'],
                    (bool) $claim['ztp_p'],
                    $reference,
                ),
        ];
    }

    private function referenceMonth(string $effectiveOn, string $from, ?string $to): string
    {
        $monthStart = substr($effectiveOn, 0, 7) . '-01';
        if ($monthStart < $from) {
            return $from;
        }
        if ($to !== null && $monthStart > $to) {
            return substr($to, 0, 7) . '-01';
        }

        return $monthStart;
    }

    private function frozenThrough(int $supplierId): ?string
    {
        return $this->freeze->frozenThrough($supplierId);
    }

    /**
     * @param callable():void $work
     * @return DependantsView
     */
    private function transactional(
        int $supplierId,
        int $employeeId,
        string $effectiveOn,
        callable $work,
    ): array {
        $pdo = $this->db->pdo();
        $owns = !$pdo->inTransaction();
        if ($owns) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
        }

        try {
            $this->lockEmployee($supplierId, $employeeId);
            $work();
            $view = $this->overview($supplierId, $employeeId, $effectiveOn)
                ?? throw new PayrollPersonNotFoundException();
            if ($owns) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            }

            return $view;
        } catch (\Throwable $exception) {
            if (TransactionFailure::rollbackIfAborted($pdo, $exception)) {
                throw $exception;
            }
            if ($owns) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            }
            if ($exception instanceof \PDOException
                && (string) $exception->getCode() === '23000'
            ) {
                throw new \InvalidArgumentException(
                    'Evidence vyživovaných osob obsahuje duplicitní záznam'
                    . ' (rodné číslo nebo období nároku).',
                    0,
                    $exception,
                );
            }
            throw $exception;
        }
    }

    private function lockEmployee(int $supplierId, int $employeeId): void
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT id FROM payroll_employees
              WHERE supplier_id = ? AND id = ?
              FOR UPDATE'
        );
        $statement->execute([$supplierId, $employeeId]);
        if ($statement->fetchColumn() === false) {
            throw new PayrollPersonNotFoundException();
        }
    }

    /** @return array<string,mixed> */
    private function assoc(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new \UnexpectedValueException(
                'Databáze vrátila neplatný řádek evidence vyživovaných osob.',
            );
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException(
                    'Databáze vrátila řádek bez textových klíčů.',
                );
            }
            $result[$key] = $item;
        }

        return $result;
    }
}
