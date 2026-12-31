<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementStatute;
use MyInvoice\Service\Payroll\Migration\PayrollEmploymentMonths;
use PDO;
use PDOException;

/**
 * Evidence žádostí o roční zúčtování a rejstřík jeho výsledků.
 *
 * Snapshot výsledku tu NENÍ — ten žije v `payroll_annual_document_revisions`
 * (purpose `annual_settlement_result`), stejně jako mzdový list. Tady je jen
 * to, co se musí dát dotazovat: kdo požádal, co doložil, a co komu vyšlo.
 */
final class PayrollAnnualSettlementRepository
{
    public const LIST_DEFAULT_LIMIT = 25;
    // Strop se klampuje i tady, ne jen na HTTP hranici: repozitář volá i jiný
    // kód než akce a „vypiš všechny lidi firmy" nesmí jít objednat nikudy.
    public const LIST_MAX_LIMIT = 200;
    public const LIST_STATES = ['all', 'requested', 'settled', 'unsettled', 'request_undecided'];

    private const LATE_DECLARATION_FIELDS = [
        'late_declaration_signed_on',
        'late_declaration_months_mask',
        'late_declaration_evidence_reference',
    ];

    public function __construct(private readonly Connection $db) {}

    public function withholdingRevisions(int $supplierId, int $paymentYear): iterable
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT annual.employee_id, annual.tax_year, annual.snapshot_ciphertext,
                    annual.snapshot_hash, annual.source_manifest_hash,
                    (SELECT JSON_OBJECTAGG(MONTH(source.period_start), run.payment_date)
                       FROM payroll_annual_document_sources source
                       JOIN payroll_run_revisions revision ON revision.supplier_id = source.supplier_id
                            AND revision.id = source.run_revision_id
                       JOIN payroll_runs run ON run.supplier_id = revision.supplier_id AND run.id = revision.run_id
                      WHERE source.supplier_id = annual.supplier_id AND source.annual_revision_id = annual.id
                        AND source.employee_id = annual.employee_id) AS payment_dates
               FROM payroll_annual_settlement_outcomes outcome
               JOIN payroll_annual_document_revisions annual
                 ON annual.supplier_id = outcome.supplier_id AND annual.employee_id = outcome.employee_id
                AND annual.id = outcome.annual_revision_id AND annual.tax_year = outcome.tax_year
                AND annual.purpose = "annual_settlement_result"
              WHERE outcome.supplier_id = ? AND outcome.tax_year BETWEEN ? AND ?
                AND (
                    EXISTS (
                        SELECT 1 FROM payroll_statutory_accumulator_entries entry
                         WHERE entry.supplier_id = outcome.supplier_id AND entry.employee_id = outcome.employee_id
                           AND entry.tax_year = outcome.tax_year AND entry.calculation_kind = "income_tax"
                           AND JSON_VALUE(entry.values_json, "$.withholding_tax_minor_units") > 0
                    ) OR EXISTS (
                        SELECT 1 FROM payroll_statutory_accumulator_openings opening
                         WHERE opening.supplier_id = outcome.supplier_id AND opening.employee_id = outcome.employee_id
                           AND opening.tax_year = outcome.tax_year AND opening.calculation_kind = "income_tax"
                           AND JSON_VALUE(opening.values_json, "$.withholding_tax_minor_units") > 0
                    )
                )',
        );
        $statement->execute([$supplierId, $paymentYear - 1, min($paymentYear, 2026)]);
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            yield $row;
        }
    }

    /** @return array<string,mixed>|null */
    public function findRequest(
        int $supplierId,
        int $employeeId,
        int $taxYear,
        bool $forUpdate = false,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_annual_settlement_requests
              WHERE supplier_id = ? AND employee_id = ? AND tax_year = ?'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute([$supplierId, $employeeId, $taxYear]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }
        $request = self::castRequest($row);
        $request['other_household_caregivers'] = $this->otherCaregiversForRequest(
            $supplierId,
            (int) $request['id'],
            $forUpdate,
        );

        return $request;
    }

    /**
     * Založí nebo přepíše žádost. Optimistický zámek přes `row_version` —
     * dvě otevřené karty téhož zaměstnance si nesmí tiše přepsat odpovědi
     * o tom, co poplatník doložil.
     *
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    public function saveRequest(
        int $supplierId,
        int $employeeId,
        int $taxYear,
        array $values,
        ?int $expectedRowVersion,
        ?int $actorUserId,
    ): array {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $existing = $this->findRequest($supplierId, $employeeId, $taxYear, true);
            $late = [];
            foreach (self::LATE_DECLARATION_FIELDS as $field) {
                $late[$field] = array_key_exists($field, $values)
                    ? $values[$field]
                    : ($existing[$field] ?? null);
            }
            $statusChanged = ($existing['request_status'] ?? null) !== $values['request_status'];
            $lateChanged = array_any($late, static fn (mixed $value, string $field): bool =>
                $value !== ($existing[$field] ?? null));
            if (($statusChanged || $lateChanged)
                && $this->findOutcome($supplierId, $employeeId, $taxYear, true) !== null
            ) {
                throw new PayrollAnnualSettlementConflictException($statusChanged
                    ? 'Zúčtování již proběhlo. Stav žádosti nelze zpětně změnit.'
                    : 'Zúčtování již proběhlo. Dodatečné prohlášení k dani nelze zpětně změnit.');
            }
            $caregiverStatus = (string) (
                $values['other_household_caregiver_status']
                ?? $existing['other_household_caregiver_status']
                ?? 'unknown'
            );
            $caregivers = array_key_exists('other_household_caregivers', $values)
                ? (array) $values['other_household_caregivers']
                : (array) ($existing['other_household_caregivers'] ?? []);

            if ($existing === null) {
                if ($expectedRowVersion !== null) {
                    throw new PayrollAnnualSettlementConflictException(
                        'Žádost o roční zúčtování mezitím zanikla.',
                    );
                }
                $statement = $pdo->prepare(
                    'INSERT INTO payroll_annual_settlement_requests
                        (supplier_id, employee_id, tax_year, request_status,
                         requested_on, request_evidence_reference, prior_employers,
                         prior_documents_received_on, filing_obligation,
                         filing_obligation_reason, annual_claims, annual_claims_note,
                         other_household_caregiver_status,
                         late_declaration_signed_on, late_declaration_months_mask,
                         late_declaration_evidence_reference,
                         note, created_by, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                try {
                    $statement->execute([
                        $supplierId,
                        $employeeId,
                        $taxYear,
                        $values['request_status'],
                        $values['requested_on'],
                        $values['request_evidence_reference'],
                        $values['prior_employers'],
                        $values['prior_documents_received_on'],
                        $values['filing_obligation'],
                        $values['filing_obligation_reason'],
                        $values['annual_claims'],
                        $values['annual_claims_note'],
                        $caregiverStatus,
                        ...array_values($late),
                        $values['note'],
                        $actorUserId,
                        $actorUserId,
                    ]);
                } catch (PDOException $exception) {
                    if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                        throw new PayrollAnnualSettlementConflictException(
                            'Žádost o roční zúčtování mezitím založil někdo jiný.',
                            previous: $exception,
                        );
                    }
                    throw $exception;
                }
                $requestId = (int) $pdo->lastInsertId();
            } else {
                $statement = $pdo->prepare(
                    'UPDATE payroll_annual_settlement_requests
                        SET request_status = ?,
                            requested_on = ?,
                            request_evidence_reference = ?,
                            prior_employers = ?,
                            prior_documents_received_on = ?,
                            filing_obligation = ?,
                            filing_obligation_reason = ?,
                            annual_claims = ?,
                            annual_claims_note = ?,
                            other_household_caregiver_status = ?,
                            late_declaration_signed_on = ?,
                            late_declaration_months_mask = ?,
                            late_declaration_evidence_reference = ?,
                            note = ?,
                            updated_by = ?,
                            row_version = row_version + 1
                      WHERE supplier_id = ? AND employee_id = ? AND tax_year = ?
                        AND row_version = ?'
                );
                $statement->execute([
                    $values['request_status'],
                    $values['requested_on'],
                    $values['request_evidence_reference'],
                    $values['prior_employers'],
                    $values['prior_documents_received_on'],
                    $values['filing_obligation'],
                    $values['filing_obligation_reason'],
                    $values['annual_claims'],
                    $values['annual_claims_note'],
                    $caregiverStatus,
                    ...array_values($late),
                    $values['note'],
                    $actorUserId,
                    $supplierId,
                    $employeeId,
                    $taxYear,
                    $expectedRowVersion ?? $existing['row_version'],
                ]);
                if ($statement->rowCount() === 0) {
                    throw new PayrollAnnualSettlementConflictException(
                        'Žádost o roční zúčtování mezitím změnil někdo jiný.',
                    );
                }
                $requestId = (int) $existing['id'];
            }

            $this->replaceOtherCaregivers(
                $supplierId,
                $requestId,
                $caregivers,
                $actorUserId,
            );
            $saved = $this->findRequest($supplierId, $employeeId, $taxYear)
                ?? throw new \RuntimeException('Žádost nelze načíst.');
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return $saved;
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Hromadně nastaví JEN stav žádosti o roční zúčtování.
     *
     * Lidem bez řádku založí žádost s ostatními poli ve výchozím `unknown`,
     * u existujících přepíše pouze `request_status` a zvýší `row_version`.
     * Datum ani doklad se nesahá: `requested` bez data je legitimní
     * rozdělaná evidence, překážku provedení hlídá způsobilost.
     *
     * Cizí nebo neexistující ID celou dávku odmítne (`InvalidArgumentException`),
     * aby se tiše neuložila jen její část.
     *
     * @param list<int> $employeeIds
     * @return array{created:int,updated:int}
     */
    public function bulkSetRequestStatus(
        int $supplierId,
        int $taxYear,
        array $employeeIds,
        string $requestStatus,
        ?int $actorUserId,
    ): array {
        $ids = array_values(array_unique(array_map('intval', $employeeIds)));
        if ($ids === []) {
            return ['created' => 0, 'updated' => 0];
        }
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $created = 0;
            $updated = 0;
            foreach (array_chunk($ids, 500) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));

                $known = $pdo->prepare(
                    'SELECT COUNT(*) FROM payroll_employees
                      WHERE supplier_id = ? AND id IN (' . $placeholders . ')'
                );
                $known->execute([$supplierId, ...$chunk]);
                if ((int) $known->fetchColumn() !== count($chunk)) {
                    throw new \InvalidArgumentException(
                        'Některý ze zaměstnanců neexistuje nebo nepatří do této firmy.',
                    );
                }

                $existing = $pdo->prepare(
                    'SELECT COUNT(*) FROM payroll_annual_settlement_requests
                      WHERE supplier_id = ? AND tax_year = ?
                        AND employee_id IN (' . $placeholders . ')'
                );
                $existing->execute([$supplierId, $taxYear, ...$chunk]);
                $existingCount = (int) $existing->fetchColumn();

                $settled = $pdo->prepare(
                    'SELECT employee_id FROM payroll_annual_settlement_outcomes
                      WHERE supplier_id = ? AND tax_year = ?
                        AND employee_id IN (' . $placeholders . ') LIMIT 1 FOR UPDATE'
                );
                $settled->execute([$supplierId, $taxYear, ...$chunk]);
                if ($settled->fetchColumn() !== false) {
                    throw new \InvalidArgumentException(
                        'Výběr zahrnuje již zúčtovanou osobu. Obnovte seznam a vyberte nezúčtované žádosti.',
                    );
                }

                $rows = implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?)'));
                $params = [];
                foreach ($chunk as $employeeId) {
                    array_push(
                        $params,
                        $supplierId,
                        $employeeId,
                        $taxYear,
                        $requestStatus,
                        $actorUserId,
                        $actorUserId,
                    );
                }
                $pdo->prepare(
                    'INSERT INTO payroll_annual_settlement_requests
                        (supplier_id, employee_id, tax_year, request_status,
                         created_by, updated_by)
                     VALUES ' . $rows . '
                     ON DUPLICATE KEY UPDATE
                        request_status = VALUES(request_status),
                        updated_by = VALUES(updated_by),
                        row_version = row_version + 1'
                )->execute($params);

                $updated += $existingCount;
                $created += count($chunk) - $existingCount;
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return ['created' => $created, 'updated' => $updated];
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<array<string,mixed>> */
    private function otherCaregiversForRequest(
        int $supplierId,
        int $requestId,
        bool $forUpdate = false,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, position, given_name, family_name, birth_date, months_mask
               FROM payroll_annual_settlement_other_caregivers
              WHERE supplier_id = ? AND request_id = ?
              ORDER BY position, id'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute([$supplierId, $requestId]);

        return array_map(
            static function (array $row): array {
                $row['id'] = (int) $row['id'];
                $row['position'] = (int) $row['position'];

                return $row;
            },
            array_values($statement->fetchAll(PDO::FETCH_ASSOC)),
        );
    }

    /** @param list<array<string,mixed>> $rows */
    private function replaceOtherCaregivers(
        int $supplierId,
        int $requestId,
        array $rows,
        ?int $actorUserId,
    ): void {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Evidence jiného pečujícího se ukládá v transakci.');
        }
        $delete = $pdo->prepare(
            'DELETE FROM payroll_annual_settlement_other_caregivers
              WHERE supplier_id = ? AND request_id = ?'
        );
        $delete->execute([$supplierId, $requestId]);

        $insert = $pdo->prepare(
            'INSERT INTO payroll_annual_settlement_other_caregivers
                (supplier_id, request_id, position, given_name, family_name,
                 birth_date, months_mask, created_by, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach (array_values($rows) as $index => $row) {
            $insert->execute([
                $supplierId,
                $requestId,
                $index + 1,
                $row['given_name'],
                $row['family_name'],
                $row['birth_date'],
                $row['months_mask'],
                $actorUserId,
                $actorUserId,
            ]);
        }
    }

    /** @return array<string,mixed>|null */
    /**
     * Žádosti a výsledky ročního zúčtování za rok pro víc osob najednou
     * (stejné zámky jako {@see self::findRequest()} a {@see self::findOutcome()}).
     *
     * @param list<int> $employeeIds
     * @return array{requests:array<int,array<string,mixed>>,outcomes:array<int,array<string,mixed>>}
     */
    public function findManyForYear(
        int $supplierId,
        array $employeeIds,
        int $taxYear,
        bool $forUpdate = false,
    ): array {
        $requests = [];
        $outcomes = [];
        foreach (array_chunk(array_values(array_unique($employeeIds)), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $statement = $this->db->pdo()->prepare(
                'SELECT * FROM payroll_annual_settlement_requests
                  WHERE supplier_id = ? AND tax_year = ? AND employee_id IN (' . $in . ')'
                . ($forUpdate ? ' FOR UPDATE' : '')
            );
            $statement->execute([$supplierId, $taxYear, ...$chunk]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $request = self::castRequest($row);
                $request['other_household_caregivers'] = $this->otherCaregiversForRequest(
                    $supplierId,
                    (int) $request['id'],
                    $forUpdate,
                );
                $requests[(int) $row['employee_id']] = $request;
            }
            $statement = $this->db->pdo()->prepare(
                'SELECT * FROM payroll_annual_settlement_outcomes
                  WHERE supplier_id = ? AND tax_year = ? AND employee_id IN (' . $in . ')'
                . ($forUpdate ? ' FOR UPDATE' : '')
            );
            $statement->execute([$supplierId, $taxYear, ...$chunk]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $outcomes[(int) $row['employee_id']] = self::castOutcome($row);
            }
        }

        return ['requests' => $requests, 'outcomes' => $outcomes];
    }

    private function assertNotSettled(int $supplierId, int $employeeId, int $taxYear): void
    {
        if ($this->findOutcome($supplierId, $employeeId, $taxYear, true) !== null) {
            throw new \DomainException(
                'Roční zúčtování už proběhlo. Změna podkladů by jeho výsledek nezměnila, proto se neuložila.',
            );
        }
    }

    public function findOutcome(
        int $supplierId,
        int $employeeId,
        int $taxYear,
        bool $forUpdate = false,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_annual_settlement_outcomes
              WHERE supplier_id = ? AND employee_id = ? AND tax_year = ?'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute([$supplierId, $employeeId, $taxYear]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::castOutcome($row);
    }

    /**
     * Zapíše výsledek. Kolize na unikátním klíči NENÍ chyba k opravě — je to
     * druhé spuštění téhož zúčtování a musí vrátit ten původní výsledek,
     * ne založit další (§ 38ch odst. 4: jednou za zdaňovací období).
     *
     * @param array<string,mixed> $values
     * @return array{outcome:array<string,mixed>,created:bool}
     */
    public function insertOutcome(
        int $supplierId,
        int $employeeId,
        int $taxYear,
        array $values,
        ?int $actorUserId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO payroll_annual_settlement_outcomes
                (supplier_id, employee_id, tax_year, annual_revision_id, outcome,
                 tax_difference_minor, bonus_difference_minor,
                 settlement_difference_minor, payable_minor,
                 payout_threshold_minor, settled_on, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        try {
            $statement->execute([
                $supplierId,
                $employeeId,
                $taxYear,
                $values['annual_revision_id'],
                $values['outcome'],
                $values['tax_difference_minor'],
                $values['bonus_difference_minor'],
                $values['settlement_difference_minor'],
                $values['payable_minor'],
                $values['payout_threshold_minor'],
                $values['settled_on'],
                $actorUserId,
            ]);
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }
            $existing = $this->findOutcome($supplierId, $employeeId, $taxYear);
            if ($existing === null) {
                throw $exception;
            }

            return ['outcome' => $existing, 'created' => false];
        }

        $outcome = $this->findOutcome($supplierId, $employeeId, $taxYear)
            ?? throw new \RuntimeException('Výsledek ročního zúčtování nelze načíst.');

        return ['outcome' => $outcome, 'created' => true];
    }

    /** Uvolní rok pro nové provedení. Zmrazený doklad zůstává v archivu, další provedení na něj naváže revizí. */
    public function deleteUnpaidOutcome(int $supplierId, int $employeeId, int $taxYear, int $outcomeId): bool
    {
        $statement = $this->db->pdo()->prepare(
            'DELETE FROM payroll_annual_settlement_outcomes
              WHERE supplier_id = ? AND employee_id = ? AND tax_year = ? AND id = ?
                AND payout_run_id IS NULL'
        );
        $statement->execute([$supplierId, $employeeId, $taxYear, $outcomeId]);

        return $statement->rowCount() === 1;
    }

    /**
     * Co se v daném mzdovém období vyplácí (§ 38ch odst. 5, § 35d odst. 8).
     *
     * Okno je dané zákonem z obou stran: dřív než v měsíci provedení zúčtování
     * vyplácet není co, a „nejpozději při zúčtování mzdy za březen po uplynutí
     * zdaňovacího období" je poslední možnost. Výsledek navázaný na JINÝ běh se
     * nevrací — jinak by se přeplatek vyplatil dvakrát. Vlastní běh se vrací
     * dál, aby přepočet revize dal totéž číslo.
     *
     * @return array<int,int> employee_id => částka v haléřích
     */
    public function payableOutcomesForPeriod(
        int $supplierId,
        int $runId,
        string $periodStart,
    ): array {
        $year = AnnualSettlementStatute::payoutWindowTaxYear($periodStart);
        if ($year === null) {
            return [];
        }
        $statement = $this->db->pdo()->prepare(
            'SELECT employee_id, SUM(payable_minor) AS payable_minor
               FROM payroll_annual_settlement_outcomes
              WHERE supplier_id = ?
                AND payable_minor > 0
                AND (payout_run_id IS NULL OR payout_run_id = ?)
                AND settled_on <= ?
                AND tax_year = ?
              GROUP BY employee_id'
        );
        $statement->execute([$supplierId, $runId, self::settledThrough($periodStart, $year), $year]);
        $payouts = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $payouts[(int) $row['employee_id']] = (int) $row['payable_minor'];
        }
        ksort($payouts, SORT_NUMERIC);

        return $payouts;
    }

    /**
     * Zapíše, kterou revizí se doplatek ze zúčtování vyplatil.
     *
     * Nejdřív se vazby toho běhu uvolní. Přepočet revize může seznam zúžit
     * (zaměstnanec z běhu vypadl) a zůstalá vazba by tvrdila, že se vyplatilo
     * něco, co ve výsledku není.
     *
     * @param array<int,int> $payouts employee_id => částka v haléřích
     */
    public function linkPayout(
        int $supplierId,
        int $runId,
        int $revisionId,
        string $periodStart,
        array $payouts,
        bool $keepApproved = false,
    ): void {
        $year = AnnualSettlementStatute::payoutWindowTaxYear($periodStart);
        if ($year === null) {
            return;
        }
        $release = $this->db->pdo()->prepare(
            'UPDATE payroll_annual_settlement_outcomes
                SET payout_run_id = NULL,
                    payout_revision_id = NULL,
                    payout_period_start = NULL
              WHERE supplier_id = ? AND payout_run_id = ?'
            . ($keepApproved ? ' AND NOT EXISTS (
                SELECT 1 FROM payroll_run_revisions r
                 WHERE r.supplier_id = payroll_annual_settlement_outcomes.supplier_id
                   AND r.id = payroll_annual_settlement_outcomes.payout_revision_id
                   AND r.status = "approved"
            )' : '')
        );
        $release->execute([$supplierId, $runId]);
        if ($payouts === []) {
            return;
        }
        if ($keepApproved) {
            $retained = $this->db->pdo()->prepare(
                'SELECT employee_id, payable_minor
                   FROM payroll_annual_settlement_outcomes
                  WHERE supplier_id = ? AND payout_run_id = ? AND tax_year = ?
                  FOR UPDATE'
            );
            $retained->execute([$supplierId, $runId, $year]);
            foreach ($retained->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $employeeId = (int) $row['employee_id'];
                if (($payouts[$employeeId] ?? null) === (int) $row['payable_minor']) {
                    unset($payouts[$employeeId]);
                }
            }
        }
        $link = $this->db->pdo()->prepare(
            'UPDATE payroll_annual_settlement_outcomes
                SET payout_run_id = ?,
                    payout_revision_id = ?,
                    payout_period_start = ?
              WHERE supplier_id = ?
                AND employee_id = ?
                AND payable_minor > 0
                AND payout_run_id IS NULL
                AND settled_on <= ?
                AND tax_year = ? AND payable_minor = ?'
        );
        foreach ($payouts as $employeeId => $amount) {
            $link->execute([
                $runId,
                $revisionId,
                $periodStart,
                $supplierId,
                $employeeId,
                self::settledThrough($periodStart, $year),
                $year,
                $amount,
            ]);
            if ($link->rowCount() !== 1) {
                throw new \DomainException('Výplata ročního zúčtování se změnila. Ověřte ji v ostatních bězích a mzdy přepočítejte.');
            }
        }
    }

    private static function settledThrough(string $periodStart, int $year): string
    {
        if (AnnualSettlementStatute::reportsInJmhz($year) && $periodStart === AnnualSettlementStatute::payoutPeriodStart($year)->format('Y-m-d')) {
            return AnnualSettlementStatute::regularProcessingEnds($year)->format('Y-m-d');
        }

        return (new \DateTimeImmutable($periodStart))->format('Y-m-t');
    }

    public function restorePayouts(int $supplierId, int $runId, string $periodStart, ?array $revision): void
    {
        if (AnnualSettlementStatute::payoutWindowTaxYear($periodStart) === null) {
            return;
        }
        $payouts = [];
        foreach ($revision['result_snapshot']['statutory']['people'] ?? [] as $person) {
            $amount = $person['net_pay']['annual_settlement_minor_units'] ?? 0;
            if ($amount > 0) {
                if (!preg_match('/^employee:([1-9]\d*)$/D', $person['person_reference'] ?? '', $match)) {
                    throw new \DomainException('U doplatku ročního zúčtování chybí vazba na zaměstnance.');
                }
                $payouts[(int) $match[1]] = $amount;
            }
        }
        $this->linkPayout($supplierId, $runId, (int) ($revision['id'] ?? 0), $periodStart, $payouts);
    }

    /**
     * Přehled za rok: zaměstnanci s jejich žádostí a výsledkem.
     *
     * Zaměstnanec BEZ žádosti v seznamu zůstává — prázdný stav je informace
     * („nikdo nepožádal"), ne důvod ho schovat.
     *
     * Stránkuje SERVER. Firma se stovkou lidí posílala celý seznam najednou
     * a obrazovka z něj zobrazila všechno — u ročního zúčtování je to navíc
     * seznam, ve kterém se pracuje adresně (kdo požádal, komu co chybí),
     * takže zúžení a stránka jsou tu užitečnější než úplný výpis.
     *
     * `state` je pojmenované zúžení, ne odvozený součet:
     *  - `requested`   — požádal podle § 38ch odst. 1 a nemá výsledek
     *  - `settled`     — zúčtování je provedené (existuje výsledek)
     *  - `unsettled`   — výsledek neexistuje, ať už požádal, nebo ne
     *  - `request_undecided` — o žádosti není rozhodnuto (řádek chybí nebo
     *    má stav `unknown`) a osoba měla v roce nebo má teď pracovní vztah
     *
     * `$employeeIds` zúží seznam na konkrétní osoby, typicky ty, kvůli kterým
     * stojí měsíční hlášení (odkaz z kontroly před během nebo z testu JMHZ).
     * Bez toho stránka nabídla všechny nerozhodnuté osoby roku, i ty, které
     * v hlášeném měsíci vůbec nepracovaly.
     *
     * @param list<int> $employeeIds
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public function listForYear(
        int $supplierId,
        int $taxYear,
        int $limit,
        int $offset,
        string $search = '',
        string $state = 'all',
        array $employeeIds = [],
    ): array {
        $limit = max(1, min(self::LIST_MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $search = trim($search);
        if (!in_array($state, self::LIST_STATES, true)) {
            throw new \InvalidArgumentException('Zúžení přehledu ročního zúčtování není platné.');
        }
        $conditions = '';
        $filterParams = [];
        if ($search !== '') {
            $conditions .= ' AND (employee.full_name LIKE ? OR EXISTS (
                SELECT 1 FROM payroll_employments search_employment
                 WHERE search_employment.supplier_id = employee.supplier_id
                   AND search_employment.employee_id = employee.id
                   AND search_employment.code LIKE ?))';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search) . '%';
            array_push($filterParams, $like, $like);
        }
        $conditions .= match ($state) {
            'requested' => ' AND request.request_status = "requested" AND outcome.id IS NULL',
            'settled' => ' AND outcome.id IS NOT NULL',
            'unsettled' => ' AND outcome.id IS NULL',
            // Lidé, za které hlášení za leden a únor potřebuje odpověď
            // a nemá ji. Bývalé zaměstnance skončené před rokem vynechá —
            // u firmy s historií by jich byly stovky a hlášení za ně nejde.
            'request_undecided' => ' AND (request.id IS NULL
                    OR request.request_status NOT IN ("requested", "not_requested"))
                AND EXISTS (
                    SELECT 1 FROM payroll_employments undecided_employment
                     WHERE undecided_employment.supplier_id = employee.supplier_id
                       AND undecided_employment.employee_id = employee.id
                       AND (undecided_employment.end_date IS NULL
                            OR undecided_employment.end_date >= ?))',
            default => '',
        };
        if ($state === 'request_undecided') {
            $filterParams[] = sprintf('%04d-01-01', $taxYear);
        } elseif (in_array($state, ['all', 'unsettled'], true) && $employeeIds === []) {
            // Kdo u firmy v roce nepracoval, nemá zde co zúčtovat (§ 38ch odst. 1
            // ZDP žádá posledního plátce toho roku). V seznamu zůstane, kdo už má
            // zapsanou odpověď nebo nemá založený žádný vztah.
            $conditions .= ' AND (request.id IS NOT NULL OR outcome.id IS NOT NULL OR NOT EXISTS (
                SELECT 1 FROM payroll_employments any_employment
                 WHERE any_employment.supplier_id = employee.supplier_id
                   AND any_employment.employee_id = employee.id) OR EXISTS (
                SELECT 1 FROM payroll_employments year_employment
                 WHERE year_employment.supplier_id = employee.supplier_id
                   AND year_employment.employee_id = employee.id
                   AND year_employment.start_date <= ?
                   AND (year_employment.end_date IS NULL OR year_employment.end_date >= ?)))';
            array_push($filterParams, sprintf('%04d-12-31', $taxYear), sprintf('%04d-01-01', $taxYear));
        }
        $employeeIds = array_values(array_unique(array_filter(
            array_map('intval', $employeeIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($employeeIds !== []) {
            $conditions .= ' AND employee.id IN (' . implode(',', array_fill(0, count($employeeIds), '?')) . ')';
            array_push($filterParams, ...$employeeIds);
        }

        $joins =
            '  FROM payroll_employees employee
               LEFT JOIN payroll_annual_settlement_requests request
                 ON request.supplier_id = employee.supplier_id
                AND request.employee_id = employee.id
                AND request.tax_year = ?
               LEFT JOIN payroll_annual_settlement_outcomes outcome
                 ON outcome.supplier_id = employee.supplier_id
                AND outcome.employee_id = employee.id
                AND outcome.tax_year = ?
              WHERE employee.supplier_id = ?' . $conditions;

        $countStatement = $this->db->pdo()->prepare('SELECT COUNT(*) ' . $joins);
        $countStatement->execute([$taxYear, $taxYear, $supplierId, ...$filterParams]);
        $total = (int) $countStatement->fetchColumn();

        $statement = $this->db->pdo()->prepare(
            'SELECT employee.id AS employee_id,
                    employee.full_name AS employee_name,
                    request.request_status,
                    request.requested_on,
                    request.prior_employers,
                    request.filing_obligation,
                    request.annual_claims,
                    request.row_version,
                    outcome.id AS outcome_id,
                    outcome.outcome,
                    outcome.tax_difference_minor,
                    outcome.bonus_difference_minor,
                    outcome.settlement_difference_minor,
                    outcome.payable_minor,
                    outcome.settled_on,
                    outcome.payout_run_id,
                    outcome.payout_revision_id,
                    outcome.payout_period_start,
                    outcome.annual_revision_id
             ' . $joins . '
              ORDER BY employee.full_name, employee.id
              LIMIT ? OFFSET ?'
        );
        $position = 0;
        foreach ([$taxYear, $taxYear, $supplierId] as $value) {
            $statement->bindValue(++$position, $value, PDO::PARAM_INT);
        }
        foreach ($filterParams as $value) {
            $statement->bindValue(++$position, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->bindValue(++$position, $limit, PDO::PARAM_INT);
        $statement->bindValue(++$position, $offset, PDO::PARAM_INT);
        $statement->execute();

        return [
            'items' => array_values(array_map(
                self::castListRow(...),
                $statement->fetchAll(PDO::FETCH_ASSOC),
            )),
            'total' => $total,
        ];
    }

    /**
     * Nároky na slevy podle § 35ba účinné kdykoli během roku.
     *
     * Vrací syrové intervaly; měsíce se počítají v doméně, protože podmínka
     * „na jehož počátku byly splněny podmínky" (§ 35ba odst. 3) je pravidlo,
     * ne dotaz — a v SQL by se nedala otestovat bez databáze.
     *
     * @return list<array<string,mixed>>
     */
    public function creditClaimsForYear(
        int $supplierId,
        int $employeeId,
        int $taxYear,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT credit_kind, evidence_status, effective_from, effective_to
               FROM payroll_person_tax_credit_claims
              WHERE supplier_id = ? AND employee_id = ?
                AND effective_from <= ?
                AND (effective_to IS NULL OR effective_to >= ?)
              ORDER BY credit_kind, effective_from, id'
        );
        $statement->execute([
            $supplierId,
            $employeeId,
            sprintf('%04d-12-31', $taxYear),
            sprintf('%04d-01-01', $taxYear),
        ]);

        return array_values($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Nároky na daňové zvýhodnění účinné kdykoli během roku.
     *
     * @return list<array<string,mixed>>
     */
    public function childClaimsForYear(
        int $supplierId,
        int $employeeId,
        int $taxYear,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT child_reference, child_order, credit_status, ztp_p,
                    evidence_status, shared_household_confirmed,
                    other_claimant_excluded, effective_from, effective_to
               FROM payroll_person_tax_child_claims
              WHERE supplier_id = ? AND employee_id = ?
                AND effective_from <= ?
                AND (effective_to IS NULL OR effective_to >= ?)
              ORDER BY child_reference, effective_from, id'
        );
        $statement->execute([
            $supplierId,
            $employeeId,
            sprintf('%04d-12-31', $taxYear),
            sprintf('%04d-01-01', $taxYear),
        ]);

        return array_values($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param list<string> $childReferences */
    public function childJmhzEvidenceIsComplete(
        int $supplierId,
        int $employeeId,
        array $childReferences,
        array $request,
    ): bool {
        if ($childReferences === []) {
            return true;
        }
        $status = (string) ($request['other_household_caregiver_status'] ?? 'unknown');
        $caregivers = $request['other_household_caregivers'] ?? [];
        if (!is_array($caregivers)
            || ($status === 'none' && $caregivers !== [])
            || ($status === 'present' && $caregivers === [])
            || !in_array($status, ['none', 'present'], true)
        ) {
            return false;
        }

        $statement = $this->db->pdo()->prepare(
            'SELECT given_name, family_name, birth_date
               FROM payroll_dependants
              WHERE supplier_id = ? AND employee_id = ? AND id = ?'
        );
        foreach (array_values(array_unique($childReferences)) as $reference) {
            if (preg_match('/^dependant-([1-9][0-9]*)$/D', $reference, $match) !== 1) {
                return false;
            }
            $statement->execute([$supplierId, $employeeId, (int) $match[1]]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)
                || trim((string) ($row['given_name'] ?? '')) === ''
                || trim((string) ($row['family_name'] ?? '')) === ''
                || !is_string($row['birth_date'] ?? null)
                || $row['birth_date'] === ''
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Potvrzení od předchozích plátců daně za daný rok (§ 38ch odst. 3).
     *
     * @return list<array<string,mixed>>
     */
    public function certificatesForYear(
        int $supplierId,
        int $employeeId,
        int $taxYear,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_annual_settlement_certificates
              WHERE supplier_id = ? AND employee_id = ? AND tax_year = ?
              ORDER BY certificate_reference, id'
        );
        $statement->execute([$supplierId, $employeeId, $taxYear]);

        return array_map(
            self::castCertificate(...),
            array_values($statement->fetchAll(PDO::FETCH_ASSOC)),
        );
    }

    /**
     * Přepíše celý seznam potvrzení za rok.
     *
     * Celý seznam schválně, ne po řádcích: potvrzení dávají smysl jen jako
     * úplná sada za rok (§ 38ch odst. 3 mluví o dokladech od VŠECH předchozích
     * plátců), takže se ukládají jedním úkonem stejně, jako se jedním úkonem
     * zadávají. Uložení po jednom by dovolilo stav, kdy je půlka roku doložená
     * a druhá zmizela.
     *
     * Volá se uvnitř transakce volajícího — smazání a vložení nesmí být vidět
     * odděleně.
     *
     * @param list<array<string,mixed>> $rows
     */
    public function replaceCertificates(
        int $supplierId,
        int $employeeId,
        int $taxYear,
        array $rows,
        ?int $actorUserId,
    ): void {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException(
                'Přepis potvrzení od jiných plátců musí běžet v transakci.',
            );
        }
        $this->assertNotSettled($supplierId, $employeeId, $taxYear);

        $delete = $pdo->prepare(
            'DELETE FROM payroll_annual_settlement_certificates
              WHERE supplier_id = ? AND employee_id = ? AND tax_year = ?'
        );
        $delete->execute([$supplierId, $employeeId, $taxYear]);

        if ($rows === []) {
            return;
        }

        $insert = $pdo->prepare(
            'INSERT INTO payroll_annual_settlement_certificates
                (supplier_id, employee_id, tax_year, certificate_reference,
                 payer_name, payer_tax_identification, received_on,
                 employment_from, employment_to,
                 gross_income_minor, advance_base_minor, advance_tax_minor,
                 credit_35ba_minor, credit_35c_minor, tax_bonus_minor,
                 evidence_status, evidence_reference, note,
                 created_by, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($rows as $row) {
            try {
                $insert->execute([
                    $supplierId,
                    $employeeId,
                    $taxYear,
                    $row['certificate_reference'],
                    $row['payer_name'] ?? null,
                    $row['payer_tax_identification'] ?? null,
                    $row['received_on'] ?? null,
                    $row['employment_from'] ?? null,
                    $row['employment_to'] ?? null,
                    $row['gross_income_minor'] ?? null,
                    $row['advance_base_minor'] ?? null,
                    $row['advance_tax_minor'] ?? null,
                    $row['credit_35ba_minor'] ?? null,
                    $row['credit_35c_minor'] ?? null,
                    $row['tax_bonus_minor'] ?? null,
                    $row['evidence_status'] ?? 'unverified',
                    $row['evidence_reference'] ?? null,
                    $row['note'] ?? null,
                    $actorUserId,
                    $actorUserId,
                ]);
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                    throw new PayrollAnnualSettlementConflictException(
                        'Potvrzení se stejným označením je v seznamu dvakrát.',
                        previous: $exception,
                    );
                }
                throw $exception;
            }
        }
    }

    /**
     * Ročně uplatňované položky a slevu na manžela za rok (§ 38h odst. 6).
     *
     * Slevu na manžela doplňuje o údaje osob z evidence vyživovaných osob
     * (vztah, narození, trvání, ZTP/P), podle kterých se posuzují podmínky
     * nároku. Rodné číslo se nikdy nenačítá.
     *
     * @return array{
     *   deductions:list<array<string,mixed>>,
     *   spouse:?array<string,mixed>,
     *   preschool:list<array<string,mixed>>
     * }
     */
    public function annualClaimsForYear(
        int $supplierId,
        int $employeeId,
        int $taxYear,
    ): array {
        $pdo = $this->db->pdo();
        $deductions = $pdo->prepare(
            'SELECT * FROM payroll_annual_settlement_deductions
              WHERE supplier_id = ? AND employee_id = ? AND tax_year = ?
              ORDER BY sort_order, id'
        );
        $deductions->execute([$supplierId, $employeeId, $taxYear]);

        $spouse = $pdo->prepare(
            'SELECT claim.*,
                    spouse.relation AS spouse_relation,
                    spouse.full_name AS spouse_full_name,
                    spouse.birth_date AS spouse_birth_date,
                    spouse.existence_from AS spouse_existence_from,
                    spouse.existence_to AS spouse_existence_to,
                    spouse.ztp_p AS spouse_ztp_p,
                    child.relation AS child_relation,
                    child.full_name AS child_full_name,
                    child.birth_date AS child_birth_date,
                    child.existence_from AS child_existence_from,
                    child.existence_to AS child_existence_to,
                    child.ztp_p AS child_ztp_p
               FROM payroll_annual_settlement_spouse_claims claim
               JOIN payroll_dependants spouse
                 ON spouse.supplier_id = claim.supplier_id
                AND spouse.id = claim.spouse_dependant_id
               JOIN payroll_dependants child
                 ON child.supplier_id = claim.supplier_id
                AND child.id = claim.child_dependant_id
              WHERE claim.supplier_id = ? AND claim.employee_id = ?
                AND claim.tax_year = ?'
        );
        $spouse->execute([$supplierId, $employeeId, $taxYear]);
        $spouseRow = $spouse->fetch(PDO::FETCH_ASSOC);

        $preschool = $pdo->prepare(
            'SELECT claim.*,
                    child.relation AS child_relation,
                    child.full_name AS child_full_name,
                    child.birth_date AS child_birth_date,
                    child.existence_from AS child_existence_from,
                    child.existence_to AS child_existence_to
               FROM payroll_annual_settlement_preschool_claims claim
               JOIN payroll_dependants child
                 ON child.supplier_id = claim.supplier_id
                AND child.id = claim.child_dependant_id
              WHERE claim.supplier_id = ? AND claim.employee_id = ?
                AND claim.tax_year = ?
              ORDER BY claim.id'
        );
        $preschool->execute([$supplierId, $employeeId, $taxYear]);

        return [
            'deductions' => array_map(
                self::castDeduction(...),
                array_values($deductions->fetchAll(PDO::FETCH_ASSOC)),
            ),
            'spouse' => $spouseRow === false ? null : self::castSpouseClaim($spouseRow),
            'preschool' => array_map(
                self::castPreschoolClaim(...),
                array_values($preschool->fetchAll(PDO::FETCH_ASSOC)),
            ),
        ];
    }

    /**
     * Přepíše celou sadu ročních nároků za rok (položky i slevu na manžela).
     *
     * Celá sada najednou ze stejného důvodu jako {@see self::replaceCertificates()}:
     * § 38h odst. 6 se uplatňuje jako celek a půlka sady by zúčtování zkreslila.
     * Volá se uvnitř transakce volajícího.
     *
     * @param list<array<string,mixed>> $deductions
     * @param array<string,mixed>|null $spouse
     * @param list<array<string,mixed>> $preschool
     */
    public function replaceAnnualClaims(
        int $supplierId,
        int $employeeId,
        int $taxYear,
        array $deductions,
        ?array $spouse,
        ?int $actorUserId,
        array $preschool = [],
    ): void {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException(
                'Přepis ročních nároků musí běžet v transakci.',
            );
        }
        $this->assertNotSettled($supplierId, $employeeId, $taxYear);

        foreach ([
            'payroll_annual_settlement_deductions',
            'payroll_annual_settlement_spouse_claims',
            'payroll_annual_settlement_preschool_claims',
        ] as $table) {
            $delete = $pdo->prepare(
                "DELETE FROM {$table}
                  WHERE supplier_id = ? AND employee_id = ? AND tax_year = ?"
            );
            $delete->execute([$supplierId, $employeeId, $taxYear]);
        }

        if ($deductions !== []) {
            $insert = $pdo->prepare(
                'INSERT INTO payroll_annual_settlement_deductions
                    (supplier_id, employee_id, tax_year, kind, amount_minor,
                     quantity, months_mask, housing_acquired_before_2021,
                     counterparty_name, evidence_status, evidence_reference,
                     note, sort_order, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach (array_values($deductions) as $position => $row) {
                $insert->execute([
                    $supplierId,
                    $employeeId,
                    $taxYear,
                    $row['kind'],
                    $row['amount_minor'] ?? null,
                    $row['quantity'] ?? null,
                    $row['months_mask'] ?? null,
                    !empty($row['housing_acquired_before_2021']) ? 1 : 0,
                    $row['counterparty_name'] ?? null,
                    $row['evidence_status'] ?? 'unverified',
                    $row['evidence_reference'] ?? null,
                    $row['note'] ?? null,
                    $position,
                    $actorUserId,
                    $actorUserId,
                ]);
            }
        }

        if ($spouse !== null) {
            $pdo->prepare(
                'INSERT INTO payroll_annual_settlement_spouse_claims
                    (supplier_id, employee_id, tax_year, spouse_dependant_id,
                     child_dependant_id, months_mask, ztp_p_months_mask,
                     spouse_income_minor, evidence_status, evidence_reference,
                     note, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $supplierId,
                $employeeId,
                $taxYear,
                $spouse['spouse_dependant_id'],
                $spouse['child_dependant_id'],
                $spouse['months_mask'],
                $spouse['ztp_p_months_mask'] ?? 0,
                $spouse['spouse_income_minor'] ?? null,
                $spouse['evidence_status'] ?? 'unverified',
                $spouse['evidence_reference'] ?? null,
                $spouse['note'] ?? null,
                $actorUserId,
                $actorUserId,
            ]);
        }

        if ($preschool !== []) {
            $insert = $pdo->prepare(
                'INSERT INTO payroll_annual_settlement_preschool_claims
                    (supplier_id, employee_id, tax_year, child_dependant_id,
                     facility_kind, facility_name, expenses_minor, households_count,
                     agreed_cap_minor, claimed_by_other_taxpayer,
                     claimed_as_business_expense, grandchild_care_replaces_parents,
                     other_supporting_taxpayer, other_taxpayer_name,
                     other_taxpayer_claimed_minor, other_taxpayer_confirmation_reference,
                     agreement_reference,
                     evidence_status, evidence_reference, note, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($preschool as $row) {
                $insert->execute([
                    $supplierId,
                    $employeeId,
                    $taxYear,
                    $row['child_dependant_id'],
                    $row['facility_kind'],
                    $row['facility_name'] ?? null,
                    $row['expenses_minor'],
                    $row['households_count'] ?? 1,
                    $row['agreed_cap_minor'] ?? null,
                    !empty($row['claimed_by_other_taxpayer']) ? 1 : 0,
                    !empty($row['claimed_as_business_expense']) ? 1 : 0,
                    !empty($row['grandchild_care_replaces_parents']) ? 1 : 0,
                    !empty($row['other_supporting_taxpayer']) ? 1 : 0,
                    $row['other_taxpayer_name'] ?? null,
                    $row['other_taxpayer_claimed_minor'] ?? null,
                    $row['other_taxpayer_confirmation_reference'] ?? null,
                    $row['agreement_reference'] ?? null,
                    $row['evidence_status'] ?? 'unverified',
                    $row['evidence_reference'] ?? null,
                    $row['note'] ?? null,
                    $actorUserId,
                    $actorUserId,
                ]);
            }
        }
    }

    /**
     * Osoby v evidenci zaměstnance pro výběr manžela a dítěte. Bez rodného čísla.
     *
     * @return list<array<string,mixed>>
     */
    public function dependantsForEmployee(int $supplierId, int $employeeId): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, relation, full_name, birth_date, ztp_p
               FROM payroll_dependants
              WHERE supplier_id = ? AND employee_id = ?
              ORDER BY birth_date, id'
        );
        $statement->execute([$supplierId, $employeeId]);

        return array_map(
            static function (array $row): array {
                $row['id'] = (int) $row['id'];
                $row['ztp_p'] = (int) $row['ztp_p'] === 1;

                return $row;
            },
            array_values($statement->fetchAll(PDO::FETCH_ASSOC)),
        );
    }

    /**
     * Patří osoba z evidence tomuto zaměstnanci a firmě?
     *
     * @return array<string,mixed>|null
     */
    public function findDependant(int $supplierId, int $employeeId, int $dependantId): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, relation, full_name, birth_date, existence_from,
                    existence_to, ztp_p
               FROM payroll_dependants
              WHERE supplier_id = ? AND employee_id = ? AND id = ?'
        );
        $statement->execute([$supplierId, $employeeId, $dependantId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Intervaly prohlášení k dani a rezidentství zasahující do roku.
     *
     * Vrací ŘÁDKY, ne vyhodnocený stav: co z nich plyne, rozhoduje
     * {@see \MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementEvidenceMonths}.
     * Posouzení po měsících je pravidlo, ne dotaz — v SQL by se nedalo otestovat
     * bez databáze, stejně jako u nároků na slevy.
     *
     * @return array{
     *   declarations:list<array<string,mixed>>,
     *   residences:list<array<string,mixed>>
     * }
     */
    public function statutoryEvidenceForYear(
        int $supplierId,
        int $employeeId,
        int $taxYear,
    ): array {
        $yearStart = sprintf('%04d-01-01', $taxYear);
        $yearEnd = sprintf('%04d-12-31', $taxYear);

        $declarations = $this->db->pdo()->prepare(
            'SELECT status, effective_from, effective_to, evidence_reference, signed_on
               FROM payroll_person_tax_declarations
              WHERE supplier_id = ? AND employee_id = ?
                AND effective_from <= ?
                AND (effective_to IS NULL OR effective_to >= ?)
              ORDER BY effective_from, id'
        );
        $declarations->execute([$supplierId, $employeeId, $yearEnd, $yearStart]);

        $residences = $this->db->pdo()->prepare(
            'SELECT residence, effective_from, effective_to
               FROM payroll_person_tax_residences
              WHERE supplier_id = ? AND employee_id = ?
                AND effective_from <= ?
                AND (effective_to IS NULL OR effective_to >= ?)
              ORDER BY effective_from, id'
        );
        $residences->execute([$supplierId, $employeeId, $yearEnd, $yearStart]);

        return [
            'declarations' => array_values($declarations->fetchAll(PDO::FETCH_ASSOC)),
            'residences' => array_values($residences->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    public function withholdingGroups(int $supplierId, int $employeeId, array $revisionIds): array
    {
        if ($revisionIds === []) {
            return [];
        }
        $statement = $this->db->pdo()->prepare(sprintf(
            "SELECT revision_id, JSON_EXTRACT(result_json, '$.statutory.income_tax.withholding_groups') AS tax_groups
               FROM payroll_run_persons
              WHERE supplier_id = ? AND employee_id = ? AND revision_id IN (%s)",
            implode(', ', array_fill(0, count($revisionIds), '?')),
        ));
        $statement->execute([$supplierId, $employeeId, ...$revisionIds]);
        $groups = [];
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            $groups[(int) $row['revision_id']] = json_decode($row['tax_groups'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        }

        return $groups;
    }

    /** @return list<array{start_date:?string,end_date:?string}> */
    public function employmentPeriods(
        int $supplierId,
        int $employeeId,
        int $taxYear,
    ): array {
        $statement = $this->db->pdo()->prepare(sprintf(
            'SELECT start_date, end_date
               FROM payroll_employments
              WHERE supplier_id = ? AND employee_id = ?
                AND status IN (%s)
                AND (start_date IS NULL OR start_date <= ?)
                AND (end_date IS NULL OR end_date >= ?)',
            implode(', ', array_fill(0, count(PayrollEmploymentMonths::STATUSES), '?')),
        ));
        $statement->execute([
            $supplierId,
            $employeeId,
            ...PayrollEmploymentMonths::STATUSES,
            sprintf('%04d-12-31', $taxYear),
            sprintf('%04d-01-01', $taxYear),
        ]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Prohlášení k dani a rezidentství účinné k danému dni.
     *
     * ⚠️ Pro roční zúčtování se NEPOUŽÍVÁ. Čtení k jedinému dni (typicky
     * k 31. 12.) dělá z každého, kdo v průběhu roku odešel, nedoloženého
     * nerezidenta. Roční větev proto jde přes {@see statutoryEvidenceForYear()}
     * a posouzení po měsících.
     *
     * @return array{declaration:?string,residence:?string}
     */
    public function statutoryEvidenceOn(
        int $supplierId,
        int $employeeId,
        string $effectiveOn,
    ): array {
        $declaration = $this->db->pdo()->prepare(
            'SELECT status FROM payroll_person_tax_declarations
              WHERE supplier_id = ? AND employee_id = ?
                AND effective_from <= ?
                AND (effective_to IS NULL OR effective_to >= ?)
              ORDER BY effective_from DESC, id DESC
              LIMIT 1'
        );
        $declaration->execute([$supplierId, $employeeId, $effectiveOn, $effectiveOn]);
        $declarationStatus = $declaration->fetchColumn();

        $residence = $this->db->pdo()->prepare(
            'SELECT residence FROM payroll_person_tax_residences
              WHERE supplier_id = ? AND employee_id = ?
                AND effective_from <= ?
                AND (effective_to IS NULL OR effective_to >= ?)
              ORDER BY effective_from DESC, id DESC
              LIMIT 1'
        );
        $residence->execute([$supplierId, $employeeId, $effectiveOn, $effectiveOn]);
        $residenceValue = $residence->fetchColumn();

        return [
            'declaration' => is_string($declarationStatus) ? $declarationStatus : null,
            'residence' => is_string($residenceValue) ? $residenceValue : null,
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castRequest(array $row): array
    {
        foreach (['id', 'supplier_id', 'employee_id', 'tax_year', 'row_version'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (int) $row[$key];
            }
        }

        return $row;
    }

    /**
     * Částky zůstávají `null`, když je potvrzení nenese.
     *
     * Přetypovat je na nulu by znamenalo, že se chybějící údaj tváří jako
     * doložená nula — a přesně z toho by vyšel přeplatek, který poplatníkovi
     * nenáleží. Viz `ExternalEmployerTaxCertificate`.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castCertificate(array $row): array
    {
        foreach ([
            'id', 'supplier_id', 'employee_id', 'tax_year', 'row_version',
            'gross_income_minor', 'advance_base_minor', 'advance_tax_minor',
            'credit_35ba_minor', 'credit_35c_minor', 'tax_bonus_minor',
        ] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (int) $row[$key];
            }
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castDeduction(array $row): array
    {
        foreach (['id', 'supplier_id', 'employee_id', 'tax_year', 'sort_order'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        foreach (['amount_minor', 'quantity', 'months_mask'] as $key) {
            if ($row[$key] !== null) {
                $row[$key] = (int) $row[$key];
            }
        }
        $row['housing_acquired_before_2021'] = (int) $row['housing_acquired_before_2021'] === 1;

        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castSpouseClaim(array $row): array
    {
        foreach ([
            'id', 'supplier_id', 'employee_id', 'tax_year', 'spouse_dependant_id',
            'child_dependant_id', 'months_mask', 'ztp_p_months_mask',
        ] as $key) {
            $row[$key] = (int) $row[$key];
        }
        if ($row['spouse_income_minor'] !== null) {
            $row['spouse_income_minor'] = (int) $row['spouse_income_minor'];
        }
        $row['spouse_ztp_p'] = (int) $row['spouse_ztp_p'] === 1;
        $row['child_ztp_p'] = (int) $row['child_ztp_p'] === 1;

        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castPreschoolClaim(array $row): array
    {
        foreach ([
            'id', 'supplier_id', 'employee_id', 'tax_year', 'child_dependant_id',
            'expenses_minor', 'households_count',
        ] as $key) {
            $row[$key] = (int) $row[$key];
        }
        foreach (['agreed_cap_minor', 'other_taxpayer_claimed_minor'] as $key) {
            if ($row[$key] !== null) {
                $row[$key] = (int) $row[$key];
            }
        }
        foreach ([
            'claimed_by_other_taxpayer', 'claimed_as_business_expense',
            'grandchild_care_replaces_parents', 'other_supporting_taxpayer',
        ] as $key) {
            $row[$key] = (int) $row[$key] === 1;
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castOutcome(array $row): array
    {
        foreach ([
            'id', 'supplier_id', 'employee_id', 'tax_year', 'annual_revision_id',
            'tax_difference_minor', 'bonus_difference_minor',
            'settlement_difference_minor', 'payable_minor',
            'payout_threshold_minor', 'payout_run_id', 'payout_revision_id',
        ] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (int) $row[$key];
            }
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castListRow(array $row): array
    {
        foreach ([
            'employee_id', 'row_version', 'outcome_id', 'annual_revision_id',
            'tax_difference_minor', 'bonus_difference_minor',
            'settlement_difference_minor', 'payable_minor',
            'payout_run_id', 'payout_revision_id',
        ] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (int) $row[$key];
            }
        }

        return $row;
    }
}
