<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Run\PayrollRunInputSnapshot;
use MyInvoice\Service\Payroll\Run\PayrollRunIssueGuidance;
use MyInvoice\Service\Payroll\Run\PayrollRunPersonSummary;
use MyInvoice\Service\Payroll\Run\PayrollRunSocialCapAllocation;
use MyInvoice\Service\Payroll\Run\PayrollRunValidationMessageFormatter;
use PDO;

final class PayrollRunRepository
{
    public function __construct(private readonly Connection $db) {}

    /**
     * Verze vstupního snapshotu, od které běh umí materializovat výplaty.
     * Jediná definice pro SQL v seznamu i pro PHP test v detailu.
     */
    private const INPUT_SCHEMA_WITH_PAYOUTS = 'payroll-run-input.v2';

    /** Strop stránky seznamu — víc než rok a půl období naráz nikdo nečte. */
    public const LIST_MAX_LIMIT = 50;

    public const LIST_DEFAULT_LIMIT = 12;

    /** Kolik měsíců zpět se díry před během hledají; víc je chyba nastavení, ne díra. */
    private const MISSING_PERIODS_LIMIT = 24;

    /**
     * Souhrn aktuální revize uložený u běhu (sloupce `summary_*`, migrace 2285).
     * Platí jen pro revizi, ke které vznikl: ukazuje-li běh na jinou, čte se
     * hodnota postaru ze snímku. Zastaralý souhrn tak nikdy nevrátí cizí číslo,
     * jen přijde o zrychlení.
     */
    private const SUMMARY_IS_CURRENT = 'run.summary_revision_id = revision.id';

    /**
     * `payment_materialization_supported` ze vstupního snímku: schéma v2 a KAŽDÁ
     * osoba nese pole `payout_accounts`. Wildcard `$.people[*].payout_accounts`
     * vrací v MariaDB pole všech nalezených hodnot (i pro jedinou osobu), takže
     * osoba bez klíče sníží počet a porovnání délek je úplný test „nikomu
     * nechybí". Prázdné `people` dá 0 = 0, tedy true, stejně jako PHP cyklus
     * v {@see self::supportsPaymentMaterialization()}. Jediná vědomá odchylka:
     * `payout_accounts` uložené jako objekt místo pole tu projde; snapshot
     * builder pole zapisuje vždy.
     */
    private const PAYMENT_MATERIALIZATION_FROM_SNAPSHOT =
        '(revision.input_snapshot_json IS NOT NULL
          AND JSON_VALUE(revision.input_snapshot_json, "$.schema_version")
              = "' . self::INPUT_SCHEMA_WITH_PAYOUTS . '"
          AND JSON_TYPE(JSON_QUERY(revision.input_snapshot_json, "$.people")) = "ARRAY"
          AND JSON_LENGTH(revision.input_snapshot_json, "$.people")
              = COALESCE(JSON_LENGTH(JSON_EXTRACT(
                    revision.input_snapshot_json, "$.people[*].payout_accounts"
                )), 0))';

    /** Sloupce `payroll_runs`, které jsou jen uložený souhrn a ven se neposílají. */
    private const SUMMARY_COLUMNS = [
        'summary_revision_id',
        'summary_person_count',
        'summary_payment_materialization',
        'summary_cash_payable_minor',
        'summary_enforcement_withheld_minor',
        'summary_payable_after_enforcement_minor',
    ];

    /**
     * Měsíce od začátku vedení mezd (`payroll_module_state.start_period`) před
     * `$periodStart`, za které neexistuje žádný nezrušený běh — vypočtený ani
     * převzatý. Prázdné, když firma začátek nemá nebo období leží před ním.
     *
     * @return list<string> období `YYYY-MM` vzestupně
     */
    public function missingPreviousPeriods(int $supplierId, string $periodStart): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT start_period FROM payroll_module_state WHERE supplier_id = ?'
        );
        $stmt->execute([$supplierId]);
        $start = $stmt->fetchColumn();
        if (!is_string($start) || $start === '' || substr($start, 0, 7) >= substr($periodStart, 0, 7)) {
            return [];
        }
        $cursor = new \DateTimeImmutable(substr($start, 0, 7) . '-01');
        $end = new \DateTimeImmutable(substr($periodStart, 0, 7) . '-01');
        $expected = [];
        while ($cursor < $end && count($expected) < self::MISSING_PERIODS_LIMIT) {
            $expected[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 month');
        }
        if ($expected === []) {
            return [];
        }
        $present = $this->db->pdo()->prepare(
            'SELECT DISTINCT period_start
               FROM payroll_runs
              WHERE supplier_id = ?
                AND status <> "cancelled"
                AND period_start IN (' . implode(',', array_fill(0, count($expected), '?')) . ')'
        );
        $present->execute([$supplierId, ...$expected]);
        $have = array_flip(array_map(
            static fn (mixed $value): string => substr((string) $value, 0, 10),
            $present->fetchAll(PDO::FETCH_COLUMN),
        ));

        return array_values(array_map(
            static fn (string $period): string => substr($period, 0, 7),
            array_filter($expected, static fn (string $period): bool => !isset($have[$period])),
        ));
    }

    /**
     * Seznam mzdových běhů — VÝHRADNĚ lehká data.
     *
     * ── Co se opravovalo ────────────────────────────────────────────────────────
     * Dotaz tahal `revision.input_snapshot_json` i `revision.result_snapshot_json`
     * (oba LONGTEXT) pro VŠECHNY běhy firmy a oba `json_decode`oval do paměti.
     * Období je přitom volitelné, takže `GET /payroll/runs` bez filtru načetl
     * kompletní mzdovou historii firmy — u firmy se stovkou zaměstnanců a pár lety
     * provozu to znamená stovky megabajtů a pád na `memory_limit`. Ze vstupního
     * snapshotu se přitom používal JEDINÝ boolean a z výsledkového tři částky.
     *
     * ── Co se dělá teď ──────────────────────────────────────────────────────────
     * Oba LONGTEXTy zůstávají v databázi a seznam je nečte vůbec: tři součty
     * a příznak materializace výplat má běh uložené ve sloupcích `summary_*`
     * (zapisují je {@see self::insertRevision()} a {@see self::saveCalculation()}).
     * I vytažení čtyř hodnot přes `JSON_VALUE` totiž znamenalo, že MariaDB
     * u každého běhu na stránce prošla megabajtový snímek několikrát (u 150
     * osob desítky milisekund na běh). Ze snímku se čte jen tehdy, když
     * uložený souhrn nepatří aktuální revizi ({@see self::SUMMARY_IS_CURRENT}).
     *
     * Osobní rozpad v seznamu ZÁMĚRNĚ není; stránkuje ho
     * {@see PayrollRunPeopleRepository}.
     *
     * @return array{items: list<array<string,mixed>>, total: int}
     */
    public function list(
        int $supplierId,
        ?string $periodStart = null,
        int $limit = self::LIST_DEFAULT_LIMIT,
        int $offset = 0,
    ): array {
        $limit = max(1, min(self::LIST_MAX_LIMIT, $limit));
        $offset = max(0, $offset);

        $where = ' WHERE run.supplier_id = ?';
        $params = [$supplierId];
        if ($periodStart !== null) {
            $where .= ' AND run.period_start = ?';
            $params[] = $periodStart;
        }

        $countStmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM payroll_runs run' . $where,
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = 'SELECT run.*,
                       revision.id AS revision_id,
                       revision.revision_no,
                       revision.revision_kind,
                       revision.status AS revision_status,
                       revision.calculated_by,
                       revision.reviewed_by,
                       revision.approved_by,
                       CASE WHEN ' . self::SUMMARY_IS_CURRENT . '
                            THEN run.summary_payment_materialization
                            ELSE ' . self::PAYMENT_MATERIALIZATION_FROM_SNAPSHOT . '
                       END AS payment_materialization_supported,
                       (revision.result_snapshot_json IS NOT NULL) AS has_result_snapshot,
                       CASE WHEN ' . self::SUMMARY_IS_CURRENT . '
                            THEN run.summary_cash_payable_minor
                            ELSE JSON_VALUE(revision.result_snapshot_json, "$.totals.cash_payable_minor")
                       END AS total_cash_payable_minor,
                       CASE WHEN ' . self::SUMMARY_IS_CURRENT . '
                            THEN run.summary_enforcement_withheld_minor
                            ELSE JSON_VALUE(revision.result_snapshot_json, "$.totals.enforcement_withheld_minor")
                       END AS total_enforcement_withheld_minor,
                       CASE WHEN ' . self::SUMMARY_IS_CURRENT . '
                            THEN run.summary_payable_after_enforcement_minor
                            ELSE JSON_VALUE(revision.result_snapshot_json, "$.totals.payable_after_enforcement_minor")
                       END AS total_payable_after_enforcement_minor
                  FROM payroll_runs run
             LEFT JOIN payroll_run_revisions revision
                    ON revision.supplier_id = run.supplier_id
                   AND revision.run_id = run.id
                   AND revision.revision_no = run.current_revision_no'
            . $where
            . ' ORDER BY run.period_start DESC, run.office_scope_id, run.id
                 LIMIT ? OFFSET ?';

        $stmt = $this->db->pdo()->prepare($sql);
        $position = 1;
        foreach ($params as $param) {
            $stmt->bindValue($position++, $param);
        }
        $stmt->bindValue($position++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($position, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $run = self::castRun($row);
            $run['revision_id'] = $row['revision_id'] === null
                ? null
                : (int) $row['revision_id'];
            $run['revision_no'] = $row['revision_no'] === null
                ? null
                : (int) $row['revision_no'];
            $run['revision_kind'] = $row['revision_kind'];
            $run['revision_status'] = $row['revision_status'];
            $run['payment_materialization_supported'] =
                (bool) (int) $row['payment_materialization_supported'];
            $run['result_snapshot'] = self::listTotals($row);
            foreach (['calculated_by', 'reviewed_by', 'approved_by'] as $field) {
                $run[$field] = $row[$field] === null ? null : (int) $row[$field];
            }
            foreach ([
                'has_result_snapshot',
                'total_cash_payable_minor',
                'total_enforcement_withheld_minor',
                'total_payable_after_enforcement_minor',
            ] as $scratch) {
                unset($run[$scratch]);
            }
            $items[] = $run;
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Jeden běh se SOUHRNEM výsledku: součty, zákonný souhrn zaměstnavatele
     * a počet osob. Výsledky jednotlivých osob tu nejsou; u 150 lidí dělaly
     * z jedné odpovědi 2,8 MB a stránkuje je {@see PayrollRunPeopleRepository}.
     * Osoby z výsledkového snímku vyřízne MariaDB (`JSON_REMOVE`), do PHP se
     * megabajtový snímek nedekóduje. Vstupní snímek se nevrací vůbec: nese
     * osobní údaje všech zaměstnanců a žádná obrazovka ho nezobrazuje.
     *
     * @return array<string,mixed>|null
     */
    public function detail(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT run.*,
                    revision.id AS revision_id,
                    revision.revision_no,
                    revision.revision_kind,
                    revision.status AS revision_status,
                    JSON_REMOVE(
                        revision.result_snapshot_json, "$.people", "$.statutory.people"
                    ) AS result_summary_json,
                    CASE WHEN ' . self::SUMMARY_IS_CURRENT . '
                         THEN run.summary_payment_materialization
                         ELSE ' . self::PAYMENT_MATERIALIZATION_FROM_SNAPSHOT . '
                    END AS payment_materialization_supported,
                    CASE WHEN ' . self::SUMMARY_IS_CURRENT . '
                         THEN run.summary_person_count
                         ELSE JSON_LENGTH(revision.input_snapshot_json, "$.people")
                    END AS person_count,
                    revision.calculated_by,
                    revision.reviewed_by,
                    revision.approved_by
               FROM payroll_runs run
          LEFT JOIN payroll_run_revisions revision
                 ON revision.supplier_id = run.supplier_id
                AND revision.run_id = run.id
                AND revision.revision_no = run.current_revision_no
              WHERE run.supplier_id = ? AND run.id = ?',
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $run = self::castRun($row);
        $run['revision_id'] = $row['revision_id'] === null ? null : (int) $row['revision_id'];
        $run['revision_no'] = $row['revision_no'] === null ? null : (int) $row['revision_no'];
        $run['revision_kind'] = $row['revision_kind'];
        $run['revision_status'] = $row['revision_status'];
        $run['payment_materialization_supported'] =
            (bool) (int) $row['payment_materialization_supported'];
        $run['result_snapshot'] = self::resultSummary(
            $row['result_summary_json'],
            $row['person_count'],
        );
        foreach (['calculated_by', 'reviewed_by', 'approved_by'] as $field) {
            $run[$field] = $row[$field] === null ? null : (int) $row[$field];
        }
        unset($run['result_summary_json'], $run['person_count']);

        return $run;
    }

    /**
     * Souhrn výsledku revize bez osob, v témž tvaru jako `result_snapshot`
     * (`totals`, `statutory` bez `people`), doplněný o `person_count`.
     *
     * @return array<string,mixed>|null
     */
    private static function resultSummary(mixed $summaryJson, mixed $personCount): ?array
    {
        if (!is_string($summaryJson) || $summaryJson === '') {
            return null;
        }
        $summary = json_decode($summaryJson, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($summary)) {
            return null;
        }
        $summary['person_count'] = $personCount === null ? null : (int) $personCount;

        return $summary;
    }

    /**
     * Revize pro odpověď příkazu běhu: hlavička, stav, otisky a souhrn výsledku.
     * Oba snímky (u 150 osob dohromady přes 10 MB) v odpovědi nejsou; kdo
     * potřebuje osoby, čte je stránkovaně z {@see PayrollRunPeopleRepository}.
     *
     * @param array<string,mixed>|null $revision výsledek {@see self::currentRevision()}
     * @return array<string,mixed>|null
     */
    public static function revisionSummary(?array $revision): ?array
    {
        if ($revision === null) {
            return null;
        }
        $result = $revision['result_snapshot'] ?? null;
        $input = $revision['input_snapshot'] ?? null;
        $personCount = is_array($input) && is_array($input['people'] ?? null)
            ? count($input['people'])
            : null;
        if (is_array($result)) {
            unset($result['people']);
            if (is_array($result['statutory'] ?? null)) {
                unset($result['statutory']['people']);
            }
            $result['person_count'] = $personCount;
        } else {
            $result = null;
        }
        unset(
            $revision['input_snapshot'],
            $revision['input_snapshot_json'],
            $revision['result_snapshot_json'],
        );
        $revision['result_snapshot'] = $result;

        return $revision;
    }

    /**
     * Zmenšený `result_snapshot` pro seznam: `null`, když revize výsledek nemá,
     * jinak jen blok `totals`. Tvar odpovědi tak zůstává týž jako dřív, jen bez
     * osobního rozpadu — frontend čte `result_snapshot?.totals` beze změny.
     *
     * @param array<string,mixed> $row
     * @return array{totals: array<string,int|null>}|null
     */
    private static function listTotals(array $row): ?array
    {
        if ((int) $row['has_result_snapshot'] !== 1) {
            return null;
        }

        return [
            'totals' => [
                'cash_payable_minor' => self::nullableMinor($row['total_cash_payable_minor']),
                'enforcement_withheld_minor' => self::nullableMinor($row['total_enforcement_withheld_minor']),
                'payable_after_enforcement_minor' => self::nullableMinor(
                    $row['total_payable_after_enforcement_minor'],
                ),
            ],
        ];
    }

    private static function nullableMinor(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    /** @return array<string,mixed> */
    public function createOrGet(
        int $supplierId,
        string $periodStart,
        string $paymentDate,
        ?int $officeId,
        ?int $actorUserId,
    ): array {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO payroll_runs
                (supplier_id, office_id, period_start, payment_date,
                 created_by, updated_by)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $stmt->execute([
            $supplierId,
            $officeId,
            $periodStart,
            $paymentDate,
            $actorUserId,
            $actorUserId,
        ]);
        $id = (int) $pdo->lastInsertId();
        if ($id <= 0) {
            $find = $pdo->prepare(
                'SELECT id FROM payroll_runs
                  WHERE supplier_id = ? AND period_start = ?
                    AND office_scope_id = COALESCE(?, 0)
                    AND period_slot IS NOT NULL'
            );
            $find->execute([$supplierId, $periodStart, $officeId]);
            $id = (int) $find->fetchColumn();
        }
        $run = $this->find($supplierId, $id)
            ?? throw new \RuntimeException('Mzdový běh se nepodařilo načíst.');
        if ((string) $run['payment_date'] !== $paymentDate) {
            throw new \DomainException(sprintf(
                'Mzdový běh č. %d za toto období už existuje s datem výplaty %s. Nový běh se '
                    . 'nezakládá: v Mzdy → Mzdové běhy otevřete běh č. %d a klikněte na „Změnit datum '
                    . 'výplaty“ (jde to až do schválení, i u zrušeného běhu).',
                $id,
                (new \DateTimeImmutable((string) $run['payment_date']))->format('j. n. Y'),
                $id,
            ));
        }
        if ($stmt->rowCount() === 1) {
            $this->insertEvent(
                $supplierId,
                $id,
                null,
                'created',
                null,
                'draft',
                $actorUserId,
                null,
                [
                    'period_start' => $periodStart,
                    'payment_date' => $paymentDate,
                    'office_id' => $officeId,
                ],
            );
        }
        return $run;
    }

    /**
     * Běhy za TOTÉŽ období, ale s jiným rozsahem účtárny.
     *
     * PROČ: běh je klíčovaný na `(firma, období, office_scope_id)`, takže
     * s jiným `office_id` vznikne za jeden měsíc druhý běh a rezervace období
     * tomu nebrání.
     *
     * Rozdělení na účtárny je legitimní, takže se to nezakazuje. Účetní se to
     * ale musí dozvědět v okamžiku, kdy druhý běh zakládá, ne až u uzávěrky.
     *
     * @return list<array{id:int,office_scope_id:int,status:string}>
     */
    public function siblingRunsInOtherOfficeScope(
        int $supplierId,
        string $periodStart,
        ?int $officeId,
    ): array {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, office_scope_id, status
               FROM payroll_runs
              WHERE supplier_id = ?
                AND period_start = ?
                AND office_scope_id <> COALESCE(?, 0)
              ORDER BY id'
        );
        $stmt->execute([$supplierId, $periodStart, $officeId]);
        /** @var list<array{id:int,office_scope_id:int,status:string}> $rows */
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'office_scope_id' => (int) $row['office_scope_id'],
            'status' => (string) $row['status'],
        ], $rows);
    }

    /** @return array<string,mixed>|null */
    public function find(int $supplierId, int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_runs WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $runId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::castRun($row);
    }

    /**
     * @param list<int> $runIds
     * @return array<int,array{employment_id:int,revision_id:int}>
     */
    public function activeEmploymentRepairs(int $supplierId, array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($runIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT run_id, employment_id, revision_id
               FROM payroll_run_employment_repairs
              WHERE supplier_id = ? AND run_id IN ({$in}) AND active_key = 1"
        );
        $stmt->execute([$supplierId, ...$runIds]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['run_id']] = [
                'employment_id' => (int) $row['employment_id'],
                'revision_id' => (int) $row['revision_id'],
            ];
        }

        return $result;
    }

    /** @return array<string,mixed>|null */
    public function lock(int $supplierId, int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_runs
              WHERE supplier_id = ? AND id = ?
              FOR UPDATE'
        );
        $stmt->execute([$supplierId, $runId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::castRun($row);
    }

    public function canDelete(
        int $supplierId,
        int $runId,
    ): ?PayrollRunDeletionDecision {
        $stmt = $this->db->pdo()->prepare(
            'SELECT run.status,
                    run.row_version,
                    run.current_revision_no,
                    ownership.processor AS ownership_processor,
                    ownership.source_type AS ownership_source_type,
                    ownership.source_id AS ownership_source_id,
                    (
                        SELECT MIN(sibling.id)
                          FROM payroll_runs sibling
                         WHERE sibling.supplier_id = run.supplier_id
                           AND sibling.period_start = run.period_start
                           AND sibling.id <> run.id
                           AND sibling.period_slot IS NOT NULL
                    ) AS replacement_owner_run_id,
                    (
                        SELECT COUNT(*)
                          FROM payroll_generated_documents document
                         WHERE document.supplier_id = run.supplier_id
                           AND document.run_id = run.id
                    ) AS document_count,
                    (
                        SELECT COUNT(*)
                          FROM payroll_posting_batches posting
                         WHERE posting.supplier_id = run.supplier_id
                           AND posting.run_id = run.id
                           -- Jen SKUTEČNĚ zaúčtovaná dávka. Dávka ve stavu
                           -- `prepared` do deníku nikdy nedošla, takže žádnou
                           -- účetní stopu nepředstavuje — a přesto běh dělala
                           -- nesmazatelným.
                           AND posting.journal_entry_id IS NOT NULL
                    ) AS posting_count,
                    (
                        SELECT COUNT(*)
                          FROM payroll_run_revisions payment_revision
                         WHERE payment_revision.supplier_id = run.supplier_id
                           AND payment_revision.run_id = run.id
                           AND (
                               EXISTS (
                                   SELECT 1
                                     FROM payroll_payment_liabilities liability
                                    WHERE liability.supplier_id = payment_revision.supplier_id
                                      AND liability.revision_id = payment_revision.id
                               )
                               OR EXISTS (
                                   SELECT 1
                                     FROM payroll_payout_allocations allocation
                                    WHERE allocation.supplier_id = payment_revision.supplier_id
                                      AND allocation.revision_id = payment_revision.id
                               )
                               OR EXISTS (
                                   SELECT 1
                                     FROM payroll_deduction_ledger deduction
                                    WHERE deduction.supplier_id = payment_revision.supplier_id
                                      AND deduction.revision_id = payment_revision.id
                               )
                           )
                    ) AS payment_count,
                    (
                        SELECT COUNT(*)
                          FROM payroll_submissions submission
                          JOIN payroll_run_revisions submission_revision
                            ON submission_revision.supplier_id = submission.supplier_id
                           AND submission_revision.id = submission.source_revision_id
                         WHERE submission_revision.supplier_id = run.supplier_id
                           AND submission_revision.run_id = run.id
                    ) AS submission_count,
                    (
                        SELECT COUNT(*)
                          FROM payroll_run_revisions revision
                         WHERE revision.supplier_id = run.supplier_id
                           AND revision.run_id = run.id
                    ) AS revision_count,
                    /*
                     * Revize, které se neměnnost opravdu týká. Od migrace 1723
                     * je `approved`/`superseded` jediný stav, který DELETE
                     * odmítá i na úrovni databáze — podle takové revize se už
                     * mohlo počítat, účtovat a podávat. Rozpracovaná revize
                     * neplatila nikdy a blokuje z jiného důvodu (viz níže).
                     */
                    (
                        SELECT COUNT(*)
                          FROM payroll_run_revisions frozen_revision
                         WHERE frozen_revision.supplier_id = run.supplier_id
                           AND frozen_revision.run_id = run.id
                           AND frozen_revision.status IN ("approved", "superseded")
                    ) AS frozen_revision_count,
                    (
                        SELECT COUNT(*)
                          FROM payroll_run_commands command_receipt
                         WHERE command_receipt.supplier_id = run.supplier_id
                           AND command_receipt.run_id = run.id
                    ) AS command_count,
                    (
                        SELECT COUNT(*)
                          FROM payroll_run_events event
                         WHERE event.supplier_id = run.supplier_id
                           AND event.run_id = run.id
                    ) AS event_count,
                    (
                        SELECT COUNT(*)
                          FROM payroll_run_events event
                         WHERE event.supplier_id = run.supplier_id
                           AND event.run_id = run.id
                           AND event.event_type = "created"
                           AND event.revision_id IS NULL
                           AND event.from_status IS NULL
                           AND event.to_status = "draft"
                           AND event.reason IS NULL
                           AND event.actor_user_id <=> run.created_by
                    ) AS created_event_count,
                    (
                        SELECT MIN(event.id)
                          FROM payroll_run_events event
                         WHERE event.supplier_id = run.supplier_id
                           AND event.run_id = run.id
                           AND event.event_type = "created"
                           AND event.revision_id IS NULL
                           AND event.from_status IS NULL
                           AND event.to_status = "draft"
                           AND event.reason IS NULL
                           AND event.actor_user_id <=> run.created_by
                    ) AS created_event_id,
                    (
                        SELECT COUNT(*)
                          FROM payroll_period_ownership stale_ownership
                         WHERE stale_ownership.supplier_id = run.supplier_id
                           AND stale_ownership.source_id = run.id
                           AND (
                               stale_ownership.period_start <> run.period_start
                               OR stale_ownership.processor <> "payroll"
                               OR stale_ownership.source_type <> "payroll_run"
                           )
                    ) AS conflicting_ownership_count
               FROM payroll_runs run
          LEFT JOIN payroll_period_ownership ownership
                 ON ownership.supplier_id = run.supplier_id
                AND ownership.period_start = run.period_start
              WHERE run.supplier_id = ? AND run.id = ?',
        );
        $stmt->execute([$supplierId, $runId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        foreach ([
            ['document_count', 'payroll_run_has_documents', 'Běh už nejde smazat, protože má vydané dokumenty.'],
            ['posting_count', 'payroll_run_has_posting', 'Běh už nejde smazat, protože je zaúčtovaný.'],
            ['payment_count', 'payroll_run_has_payments', 'Běh už nejde smazat, protože z něj vznikly platby.'],
            ['submission_count', 'payroll_run_has_submissions', 'Běh už nejde smazat, protože z něj vzniklo podání.'],
            [
                'frozen_revision_count',
                'payroll_run_has_revision',
                'Mzdový běh má schválenou revizi, podle které se už mohlo '
                    . 'účtovat a podávat; smazat ho nelze. Opravu proveďte '
                    . 'přes „Vyžádat opravu“ a „Otevřít opravu“.',
            ],
        ] as [$field, $code, $message]) {
            if ((int) $row[$field] > 0) {
                return PayrollRunDeletionDecision::blocked($code, $message);
            }
        }
        /*
         * Rozpracovaná revize (`snapshot`/`calculated`/`reviewed`) neplatila
         * nikdy a od migrace 1723 ji databáze smazat dovolí. Tahle vrstva ji
         * přesto zatím blokuje: úklid po ní znamená odemknout `payroll_inputs`
         * a smazat snapshot graf i spočítané výsledky, a to je samostatná
         * práce. Dokud není hotová, musí hláška aspoň říct, kudy ven — zrušení
         * běhu je plnohodnotná cesta, po ní běh nedrží období ani neblokuje
         * uzávěrku roku.
         */
        if ((int) $row['revision_count'] > 0
            || (int) $row['current_revision_no'] !== 0
        ) {
            return PayrollRunDeletionDecision::blocked(
                'payroll_run_has_working_revision',
                $row['status'] === 'cancelled'
                    ? 'Zrušený běh s historií výpočtu nelze smazat. Vstupy jsou uvolněné a uzávěrku roku neblokuje. Po opravě zvolte „Začít z opravených vstupů“.'
                    : 'Běh s historií výpočtu nelze smazat. Volba „Zrušit běh“ uvolní vstupy. Po opravě pokračujte přes „Začít z opravených vstupů“. Datum výplaty upravíte tlačítkem „Změnit datum výplaty“.',
            );
        }
        $status = (string) $row['status'];
        if (!in_array($status, ['draft', 'cancelled'], true)) {
            return PayrollRunDeletionDecision::blocked(
                'payroll_run_status_not_deletable',
                'Mzdový běh v tomto stavu nelze smazat.',
            );
        }
        if ((int) $row['created_event_count'] !== 1
            || (int) $row['created_event_id'] <= 0
        ) {
            return PayrollRunDeletionDecision::blocked(
                'payroll_run_has_event_history',
                'Mzdový běh nemá platnou počáteční auditní událost.',
            );
        }

        $cancelCommandId = null;
        $cancelEventId = null;
        if ($status === 'draft') {
            if ((int) $row['row_version'] !== 1) {
                return PayrollRunDeletionDecision::blocked(
                    'payroll_run_has_command_history',
                    'Koncept mzdového běhu nemá počáteční verzi.',
                );
            }
            if ((int) $row['command_count'] !== 0) {
                return PayrollRunDeletionDecision::blocked(
                    'payroll_run_has_command_history',
                    'Koncept mzdového běhu už obsahuje historii příkazů.',
                );
            }
            if ((int) $row['event_count'] !== 1) {
                return PayrollRunDeletionDecision::blocked(
                    'payroll_run_has_event_history',
                    'Koncept mzdového běhu nemá pouze počáteční auditní událost.',
                );
            }
        } else {
            if ((int) $row['row_version'] !== 2) {
                return PayrollRunDeletionDecision::blocked(
                    'payroll_run_has_command_history',
                    'Zrušený mzdový běh nemá kanonickou verzi po zrušení.',
                );
            }
            if ((int) $row['command_count'] !== 1) {
                return PayrollRunDeletionDecision::blocked(
                    'payroll_run_has_command_history',
                    'Zrušený mzdový běh nemá jediný kanonický příkaz zrušení.',
                );
            }
            if ((int) $row['event_count'] !== 2) {
                return PayrollRunDeletionDecision::blocked(
                    'payroll_run_has_event_history',
                    'Zrušený mzdový běh nemá pouze počáteční událost a událost zrušení.',
                );
            }
            $cancelCommandId = $this->canonicalCancelCommandId(
                $supplierId,
                $runId,
                (int) $row['row_version'],
            );
            if ($cancelCommandId === null) {
                return PayrollRunDeletionDecision::blocked(
                    'payroll_run_has_command_history',
                    'Příkaz zrušení mzdového běhu není kanonický.',
                );
            }
            $cancelEventId = $this->canonicalCancelEventId(
                $supplierId,
                $runId,
                (int) $row['row_version'],
                $cancelCommandId,
            );
            if ($cancelEventId === null) {
                return PayrollRunDeletionDecision::blocked(
                    'payroll_run_has_event_history',
                    'Auditní událost zrušení mzdového běhu není kanonická.',
                );
            }
        }
        if ((int) $row['conflicting_ownership_count'] > 0) {
            return PayrollRunDeletionDecision::blocked(
                'payroll_run_period_ownership_conflict',
                'Rezervace mzdového období neodpovídá tomuto běhu.',
            );
        }

        $ownsPeriod = $row['ownership_source_id'] !== null
            && (int) $row['ownership_source_id'] === $runId;
        if ($ownsPeriod
            && (
                (string) $row['ownership_processor'] !== 'payroll'
                || (string) $row['ownership_source_type'] !== 'payroll_run'
            )
        ) {
            return PayrollRunDeletionDecision::blocked(
                'payroll_run_period_ownership_conflict',
                'Rezervace mzdového období neodpovídá tomuto běhu.',
            );
        }

        return PayrollRunDeletionDecision::allowed(
            (int) $row['created_event_id'],
            $cancelEventId,
            $cancelCommandId,
            $ownsPeriod,
            $row['replacement_owner_run_id'] === null
                ? null
                : (int) $row['replacement_owner_run_id'],
        );
    }

    private function canonicalCancelCommandId(
        int $supplierId,
        int $runId,
        int $rowVersion,
    ): ?int {
        $stmt = $this->db->pdo()->prepare(
            'SELECT command_receipt.id
               FROM payroll_runs run
               JOIN payroll_run_commands command_receipt
                 ON command_receipt.supplier_id = run.supplier_id
                AND command_receipt.run_id = run.id
              WHERE run.supplier_id = ?
                AND run.id = ?
                AND run.status = "cancelled"
                AND run.row_version = ?
                AND run.row_version = 2
                AND run.current_revision_no = 0
                AND command_receipt.command_name = "cancel"
                AND command_receipt.revision_id IS NULL
                AND command_receipt.expected_row_version = 1
                AND command_receipt.from_status = "draft"
                AND command_receipt.to_status = "cancelled"
                AND command_receipt.actor_user_id <=> run.updated_by
                AND JSON_UNQUOTE(
                    JSON_EXTRACT(command_receipt.result_json, "$.run_id")
                ) = CAST(run.id AS CHAR)
                AND JSON_UNQUOTE(
                    JSON_EXTRACT(command_receipt.result_json, "$.from_status")
                ) = "draft"
                AND JSON_UNQUOTE(
                    JSON_EXTRACT(command_receipt.result_json, "$.to_status")
                ) = "cancelled"
                AND CAST(JSON_UNQUOTE(
                    JSON_EXTRACT(command_receipt.result_json, "$.row_version")
                ) AS UNSIGNED) = run.row_version',
        );
        $stmt->execute([$supplierId, $runId, $rowVersion]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function canonicalCancelEventId(
        int $supplierId,
        int $runId,
        int $rowVersion,
        int $commandId,
    ): ?int {
        $stmt = $this->db->pdo()->prepare(
            'SELECT cancel_event.id
               FROM payroll_runs run
               JOIN payroll_run_commands command_receipt
                 ON command_receipt.supplier_id = run.supplier_id
                AND command_receipt.run_id = run.id
                AND command_receipt.id = ?
               JOIN payroll_run_events cancel_event
                 ON cancel_event.supplier_id = run.supplier_id
                AND cancel_event.run_id = run.id
              WHERE run.supplier_id = ?
                AND run.id = ?
                AND run.status = "cancelled"
                AND run.row_version = ?
                AND run.row_version = 2
                AND run.current_revision_no = 0
                AND cancel_event.event_type = "cancel"
                AND cancel_event.revision_id IS NULL
                AND cancel_event.from_status = "draft"
                AND cancel_event.to_status = "cancelled"
                AND cancel_event.actor_user_id <=> command_receipt.actor_user_id
                AND cancel_event.reason IS NOT NULL
                AND TRIM(cancel_event.reason) <> ""
                AND JSON_UNQUOTE(
                    JSON_EXTRACT(cancel_event.metadata_json, "$.request_hash")
                ) = command_receipt.request_hash
                AND JSON_UNQUOTE(
                    JSON_EXTRACT(
                        cancel_event.metadata_json,
                        "$.idempotency_key_hash"
                    )
                ) = LOWER(HEX(command_receipt.idempotency_key_hash))
                AND CAST(JSON_UNQUOTE(
                    JSON_EXTRACT(cancel_event.metadata_json, "$.row_version")
                ) AS UNSIGNED) = run.row_version',
        );
        $stmt->execute([$commandId, $supplierId, $runId, $rowVersion]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function enableEmptyRunDeleteGuard(
        int $supplierId,
        int $runId,
        int $rowVersion,
        int $eventId,
        ?int $cancelEventId,
        ?int $cancelCommandId,
    ): void {
        $stmt = $this->db->pdo()->prepare(
            'SET @payroll_empty_run_delete_supplier_id = ?,
                 @payroll_empty_run_delete_run_id = ?,
                 @payroll_empty_run_delete_row_version = ?,
                 @payroll_empty_run_delete_event_id = ?,
                 @payroll_empty_run_delete_cancel_event_id = ?,
                 @payroll_empty_run_delete_cancel_command_id = ?',
        );
        $stmt->execute([
            $supplierId,
            $runId,
            $rowVersion,
            $eventId,
            $cancelEventId,
            $cancelCommandId,
        ]);
    }

    public function clearEmptyRunDeleteGuard(): void
    {
        $this->db->pdo()->exec(
            'SET @payroll_empty_run_delete_supplier_id = NULL,
                 @payroll_empty_run_delete_run_id = NULL,
                 @payroll_empty_run_delete_row_version = NULL,
                 @payroll_empty_run_delete_event_id = NULL,
                 @payroll_empty_run_delete_cancel_event_id = NULL,
                 @payroll_empty_run_delete_cancel_command_id = NULL',
        );
    }

    public function deleteCanonicalCancelEvent(
        int $supplierId,
        int $runId,
        int $rowVersion,
        int $createdEventId,
        int $cancelEventId,
        int $cancelCommandId,
    ): bool {
        $stmt = $this->db->pdo()->prepare(
            'DELETE cancel_event
               FROM payroll_run_events cancel_event
               JOIN payroll_runs run
                 ON run.supplier_id = cancel_event.supplier_id
                AND run.id = cancel_event.run_id
               JOIN payroll_run_events created_event
                 ON created_event.supplier_id = run.supplier_id
                AND created_event.run_id = run.id
                AND created_event.id = ?
               JOIN payroll_run_commands command_receipt
                 ON command_receipt.supplier_id = run.supplier_id
                AND command_receipt.run_id = run.id
                AND command_receipt.id = ?
          LEFT JOIN payroll_run_events other_event
                 ON other_event.supplier_id = run.supplier_id
                AND other_event.run_id = run.id
                AND other_event.id NOT IN (created_event.id, cancel_event.id)
          LEFT JOIN payroll_run_commands other_command
                 ON other_command.supplier_id = run.supplier_id
                AND other_command.run_id = run.id
                AND other_command.id <> command_receipt.id
          LEFT JOIN payroll_run_revisions revision
                 ON revision.supplier_id = run.supplier_id
                AND revision.run_id = run.id
          LEFT JOIN payroll_generated_documents document
                 ON document.supplier_id = run.supplier_id
                AND document.run_id = run.id
          LEFT JOIN payroll_posting_batches posting
                 ON posting.supplier_id = run.supplier_id
                AND posting.run_id = run.id
              WHERE run.supplier_id = ?
                AND run.id = ?
                AND run.status = "cancelled"
                AND run.row_version = ?
                AND run.row_version = 2
                AND run.current_revision_no = 0
                AND cancel_event.id = ?
                AND cancel_event.event_type = "cancel"
                AND cancel_event.revision_id IS NULL
                AND cancel_event.from_status = "draft"
                AND cancel_event.to_status = "cancelled"
                AND cancel_event.actor_user_id <=> command_receipt.actor_user_id
                AND cancel_event.reason IS NOT NULL
                AND TRIM(cancel_event.reason) <> ""
                AND command_receipt.command_name = "cancel"
                AND command_receipt.revision_id IS NULL
                AND command_receipt.expected_row_version = 1
                AND command_receipt.from_status = "draft"
                AND command_receipt.to_status = "cancelled"
                AND command_receipt.actor_user_id <=> run.updated_by
                AND JSON_UNQUOTE(
                    JSON_EXTRACT(cancel_event.metadata_json, "$.request_hash")
                ) = command_receipt.request_hash
                AND JSON_UNQUOTE(
                    JSON_EXTRACT(
                        cancel_event.metadata_json,
                        "$.idempotency_key_hash"
                    )
                ) = LOWER(HEX(command_receipt.idempotency_key_hash))
                AND CAST(JSON_UNQUOTE(
                    JSON_EXTRACT(cancel_event.metadata_json, "$.row_version")
                ) AS UNSIGNED) = run.row_version
                AND created_event.event_type = "created"
                AND created_event.revision_id IS NULL
                AND created_event.from_status IS NULL
                AND created_event.to_status = "draft"
                AND created_event.reason IS NULL
                AND created_event.actor_user_id <=> run.created_by
                AND other_event.id IS NULL
                AND other_command.id IS NULL
                AND revision.id IS NULL
                AND document.id IS NULL
                AND posting.id IS NULL',
        );
        $stmt->execute([
            $createdEventId,
            $cancelCommandId,
            $supplierId,
            $runId,
            $rowVersion,
            $cancelEventId,
        ]);

        return $stmt->rowCount() === 1;
    }

    public function deleteCanonicalCancelCommand(
        int $supplierId,
        int $runId,
        int $rowVersion,
        int $createdEventId,
        int $cancelCommandId,
    ): bool {
        $stmt = $this->db->pdo()->prepare(
            'DELETE command_receipt
               FROM payroll_run_commands command_receipt
               JOIN payroll_runs run
                 ON run.supplier_id = command_receipt.supplier_id
                AND run.id = command_receipt.run_id
               JOIN payroll_run_events created_event
                 ON created_event.supplier_id = run.supplier_id
                AND created_event.run_id = run.id
                AND created_event.id = ?
          LEFT JOIN payroll_run_events other_event
                 ON other_event.supplier_id = run.supplier_id
                AND other_event.run_id = run.id
                AND other_event.id <> created_event.id
          LEFT JOIN payroll_run_commands other_command
                 ON other_command.supplier_id = run.supplier_id
                AND other_command.run_id = run.id
                AND other_command.id <> command_receipt.id
          LEFT JOIN payroll_run_revisions revision
                 ON revision.supplier_id = run.supplier_id
                AND revision.run_id = run.id
          LEFT JOIN payroll_generated_documents document
                 ON document.supplier_id = run.supplier_id
                AND document.run_id = run.id
          LEFT JOIN payroll_posting_batches posting
                 ON posting.supplier_id = run.supplier_id
                AND posting.run_id = run.id
              WHERE run.supplier_id = ?
                AND run.id = ?
                AND run.status = "cancelled"
                AND run.row_version = ?
                AND run.row_version = 2
                AND run.current_revision_no = 0
                AND command_receipt.id = ?
                AND command_receipt.command_name = "cancel"
                AND command_receipt.revision_id IS NULL
                AND command_receipt.expected_row_version = 1
                AND command_receipt.from_status = "draft"
                AND command_receipt.to_status = "cancelled"
                AND command_receipt.actor_user_id <=> run.updated_by
                AND JSON_UNQUOTE(
                    JSON_EXTRACT(command_receipt.result_json, "$.run_id")
                ) = CAST(run.id AS CHAR)
                AND JSON_UNQUOTE(
                    JSON_EXTRACT(command_receipt.result_json, "$.from_status")
                ) = "draft"
                AND JSON_UNQUOTE(
                    JSON_EXTRACT(command_receipt.result_json, "$.to_status")
                ) = "cancelled"
                AND CAST(JSON_UNQUOTE(
                    JSON_EXTRACT(command_receipt.result_json, "$.row_version")
                ) AS UNSIGNED) = run.row_version
                AND created_event.event_type = "created"
                AND created_event.revision_id IS NULL
                AND created_event.from_status IS NULL
                AND created_event.to_status = "draft"
                AND created_event.reason IS NULL
                AND created_event.actor_user_id <=> run.created_by
                AND other_event.id IS NULL
                AND other_command.id IS NULL
                AND revision.id IS NULL
                AND document.id IS NULL
                AND posting.id IS NULL',
        );
        $stmt->execute([
            $createdEventId,
            $supplierId,
            $runId,
            $rowVersion,
            $cancelCommandId,
        ]);

        return $stmt->rowCount() === 1;
    }

    public function deleteInitialEvent(
        int $supplierId,
        int $runId,
        int $rowVersion,
        int $eventId,
    ): bool {
        $stmt = $this->db->pdo()->prepare(
            'DELETE event
               FROM payroll_run_events event
               JOIN payroll_runs run
                 ON run.supplier_id = event.supplier_id
                AND run.id = event.run_id
          LEFT JOIN payroll_run_events other_event
                 ON other_event.supplier_id = event.supplier_id
                AND other_event.run_id = event.run_id
                AND other_event.id <> event.id
          LEFT JOIN payroll_run_revisions revision
                 ON revision.supplier_id = run.supplier_id
                AND revision.run_id = run.id
          LEFT JOIN payroll_run_commands command_receipt
                 ON command_receipt.supplier_id = run.supplier_id
                AND command_receipt.run_id = run.id
          LEFT JOIN payroll_generated_documents document
                 ON document.supplier_id = run.supplier_id
                AND document.run_id = run.id
          LEFT JOIN payroll_posting_batches posting
                 ON posting.supplier_id = run.supplier_id
                AND posting.run_id = run.id
              WHERE event.supplier_id = ?
                AND event.run_id = ?
                AND event.id = ?
                AND run.row_version = ?
                AND run.status IN ("draft", "cancelled")
                AND (
                    (run.status = "draft" AND run.row_version = 1)
                    OR (run.status = "cancelled" AND run.row_version = 2)
                )
                AND run.current_revision_no = 0
                AND event.event_type = "created"
                AND event.revision_id IS NULL
                AND event.from_status IS NULL
                AND event.to_status = "draft"
                AND event.reason IS NULL
                AND event.actor_user_id <=> run.created_by
                AND other_event.id IS NULL
                AND revision.id IS NULL
                AND command_receipt.id IS NULL
                AND document.id IS NULL
                AND posting.id IS NULL',
        );
        $stmt->execute([$supplierId, $runId, $eventId, $rowVersion]);

        return $stmt->rowCount() === 1;
    }

    public function transferOrReleasePeriodOwnership(
        int $supplierId,
        string $periodStart,
        int $runId,
        ?int $replacementRunId,
    ): void {
        if ($replacementRunId !== null) {
            $stmt = $this->db->pdo()->prepare(
                'UPDATE payroll_period_ownership
                    SET source_id = ?, updated_at = CURRENT_TIMESTAMP
                  WHERE supplier_id = ? AND period_start = ?
                    AND processor = "payroll"
                    AND source_type = "payroll_run"
                    AND source_id = ?',
            );
            $stmt->execute([
                $replacementRunId,
                $supplierId,
                $periodStart,
                $runId,
            ]);
        } else {
            $stmt = $this->db->pdo()->prepare(
                'DELETE FROM payroll_period_ownership
                  WHERE supplier_id = ? AND period_start = ?
                    AND processor = "payroll"
                    AND source_type = "payroll_run"
                    AND source_id = ?',
            );
            $stmt->execute([$supplierId, $periodStart, $runId]);
        }
        if ($stmt->rowCount() !== 1) {
            throw new PayrollRunDeletionException(
                'payroll_run_period_ownership_conflict',
                'Rezervace mzdového období se mezitím změnila.',
            );
        }
    }

    public function deleteEmptyRunRow(
        int $supplierId,
        int $runId,
        int $rowVersion,
    ): bool {
        $stmt = $this->db->pdo()->prepare(
            'DELETE run
               FROM payroll_runs run
          LEFT JOIN payroll_run_revisions revision
                 ON revision.supplier_id = run.supplier_id
                AND revision.run_id = run.id
          LEFT JOIN payroll_run_commands command_receipt
                 ON command_receipt.supplier_id = run.supplier_id
                AND command_receipt.run_id = run.id
          LEFT JOIN payroll_run_events event
                 ON event.supplier_id = run.supplier_id
                AND event.run_id = run.id
          LEFT JOIN payroll_generated_documents document
                 ON document.supplier_id = run.supplier_id
                AND document.run_id = run.id
          LEFT JOIN payroll_posting_batches posting
                 ON posting.supplier_id = run.supplier_id
                AND posting.run_id = run.id
              WHERE run.supplier_id = ?
                AND run.id = ?
                AND run.row_version = ?
                AND run.status IN ("draft", "cancelled")
                AND (
                    (run.status = "draft" AND run.row_version = 1)
                    OR (run.status = "cancelled" AND run.row_version = 2)
                )
                AND run.current_revision_no = 0
                AND revision.id IS NULL
                AND command_receipt.id IS NULL
                AND event.id IS NULL
                AND document.id IS NULL
                AND posting.id IS NULL',
        );
        $stmt->execute([$supplierId, $runId, $rowVersion]);

        return $stmt->rowCount() === 1;
    }

    /** @return array<string,mixed>|null */
    public function currentRevision(int $supplierId, int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT revision.*
               FROM payroll_runs run
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = run.supplier_id
                AND revision.run_id = run.id
                AND revision.revision_no = run.current_revision_no
              WHERE run.supplier_id = ? AND run.id = ?'
        );
        $stmt->execute([$supplierId, $runId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::castRevision($row);
    }

    /**
     * Vstupní snímek aktuální revize a čas jejího vzniku, bez výsledkového
     * snímku. Seznam běhů ho potřebuje u otevřeného běhu k porovnání podkladů
     * ({@see \MyInvoice\Service\Payroll\Run\PayrollRunSourceDriftDetector});
     * číst a dekódovat kvůli tomu i megabajtový výsledek by bylo zbytečné.
     *
     * @return array{input_snapshot:array<string,mixed>,created_at:string}|null
     */
    public function currentInputSnapshot(int $supplierId, int $runId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT revision.input_snapshot_json, revision.created_at
               FROM payroll_runs run
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = run.supplier_id
                AND revision.run_id = run.id
                AND revision.revision_no = run.current_revision_no
              WHERE run.supplier_id = ? AND run.id = ?'
        );
        $stmt->execute([$supplierId, $runId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $snapshot = json_decode((string) $row['input_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);

        return is_array($snapshot)
            ? ['input_snapshot' => $snapshot, 'created_at' => (string) $row['created_at']]
            : null;
    }

    /** @return array<string,mixed>|null */
    public function revision(int $supplierId, int $revisionId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_run_revisions WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $revisionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::castRevision($row);
    }

    /** @return array<string,mixed>|null */
    public function latestApprovedRevision(
        int $supplierId,
        int $runId,
        ?int $beforeRevisionNo = null,
    ): ?array
    {
        $beforeSql = $beforeRevisionNo === null ? '' : ' AND revision_no < ?';
        $params = [$supplierId, $runId];
        if ($beforeRevisionNo !== null) {
            $params[] = $beforeRevisionNo;
        }
        $stmt = $this->db->pdo()->prepare(
            // `superseded` se počítá taky: je to revize, která JEDNOU schválená
            // byla, jen ji později nahradila opravná. Bez ní by pojistka
            // „běžná revize nesmí měnit dříve schválené srážky" přestala
            // platit ve chvíli, kdy se předchozí schválená revize odsune.
            // Odsunout jde vždy jen STARŠÍ revizi, takže nejvyšší revision_no
            // je pořád ta aktuálně schválená — pořadí zůstává správné.
            'SELECT * FROM payroll_run_revisions
              WHERE supplier_id = ? AND run_id = ?
                AND status IN ("approved", "superseded")'
                . $beforeSql . '
              ORDER BY revision_no DESC
              LIMIT 1'
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::castRevision($row);
    }

    /** @return list<array<string,mixed>> */
    public function revisions(int $supplierId, int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, supplier_id, run_id, revision_no, previous_revision_id,
                    revision_kind, status, schema_version, ruleset_manifest_hash,
                    input_snapshot_hash, result_snapshot_hash, calculated_by,
                    reviewed_by, approved_by, calculated_at, reviewed_at, approved_at,
                    created_at,
                    (input_snapshot_json IS NOT NULL) AS has_input_snapshot,
                    (result_snapshot_json IS NOT NULL) AS has_result_snapshot
               FROM payroll_run_revisions
              WHERE supplier_id = ? AND run_id = ?
              ORDER BY revision_no'
        );
        $stmt->execute([$supplierId, $runId]);
        return array_values(array_map(
            self::castRevisionSummary(...),
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        ));
    }

    /**
     * @return array{
     *   run_id:int,
     *   revisions:list<array<string,mixed>>,
     *   events:list<array<string,mixed>>
     * }|null
     */
    public function history(int $supplierId, int $runId): ?array
    {
        $runStmt = $this->db->pdo()->prepare(
            'SELECT id FROM payroll_runs WHERE supplier_id = ? AND id = ?',
        );
        $runStmt->execute([$supplierId, $runId]);
        if ($runStmt->fetchColumn() === false) {
            return null;
        }

        $revisionStmt = $this->db->pdo()->prepare(
            'SELECT revision.id, revision.revision_no, revision.previous_revision_id,
                    revision.revision_kind, revision.status,
                    revision.ruleset_manifest_hash, revision.input_snapshot_hash,
                    revision.result_snapshot_hash, revision.calculated_at,
                    revision.reviewed_at, revision.approved_at, revision.created_at,
                    previous.id AS diff_parent_revision_id,
                    previous.input_snapshot_hash AS diff_parent_input_snapshot_hash,
                    previous.ruleset_manifest_hash AS diff_parent_ruleset_manifest_hash,
                    previous.result_snapshot_hash AS diff_parent_result_snapshot_hash,
                    JSON_VALUE(revision.result_snapshot_json,
                        "$.totals.cash_payable_minor") AS diff_cash_payable_after,
                    JSON_VALUE(previous.result_snapshot_json,
                        "$.totals.cash_payable_minor") AS diff_cash_payable_before,
                    JSON_VALUE(revision.result_snapshot_json,
                        "$.totals.enforcement_withheld_minor") AS diff_enforcement_withheld_after,
                    JSON_VALUE(previous.result_snapshot_json,
                        "$.totals.enforcement_withheld_minor") AS diff_enforcement_withheld_before,
                    JSON_VALUE(revision.result_snapshot_json,
                        "$.totals.payable_after_enforcement_minor") AS diff_payable_after_enforcement_after,
                    JSON_VALUE(previous.result_snapshot_json,
                        "$.totals.payable_after_enforcement_minor") AS diff_payable_after_enforcement_before
               FROM payroll_run_revisions revision
          LEFT JOIN payroll_run_revisions previous
                 ON previous.supplier_id = revision.supplier_id
                AND previous.run_id = revision.run_id
                AND previous.id = revision.previous_revision_id
              WHERE revision.supplier_id = ? AND revision.run_id = ?
              ORDER BY revision.revision_no',
        );
        $revisionStmt->execute([$supplierId, $runId]);

        return [
            'run_id' => $runId,
            'revisions' => array_values(array_map(
                self::castHistoryRevision(...),
                $revisionStmt->fetchAll(PDO::FETCH_ASSOC),
            )),
            'events' => $this->historyEvents($supplierId, $runId),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function events(int $supplierId, int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_run_events
              WHERE supplier_id = ? AND run_id = ?
              ORDER BY id'
        );
        $stmt->execute([$supplierId, $runId]);
        return array_values(array_map(
            static function (array $row): array {
                $row['id'] = (int) $row['id'];
                $row['run_id'] = (int) $row['run_id'];
                $row['revision_id'] = $row['revision_id'] === null
                    ? null
                    : (int) $row['revision_id'];
                $row['actor_user_id'] = $row['actor_user_id'] === null
                    ? null
                    : (int) $row['actor_user_id'];
                $row['metadata'] = json_decode(
                    (string) $row['metadata_json'],
                    true,
                    flags: JSON_THROW_ON_ERROR,
                );
                return $row;
            },
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        ));
    }

    /**
     * Sloupce validace i s tím, kdo k ní schválil výjimku.
     *
     * Jméno schvalovatele se dotahuje JOINem: samotné `overridden_by` je číslo,
     * které na kartě běhu nikomu nic neřekne — a věta „schválil Jan Novák" je
     * celý smysl toho, že se schvalovatel eviduje.
     *
     * Osobní číslo a druh vztahu se vrací jen u osoby s více vztahy: text nálezu
     * nese pouze jméno a sám se měnit nesmí, protože podle něj se přenášejí
     * schválené výjimky ({@see self::carryOverOverrides()}).
     */
    private const VALIDATION_SELECT =
        'SELECT validation.*, actor.name AS overridden_by_name,
                employment.code AS employment_code,
                employment.relation_type AS employment_relation_type
           FROM payroll_run_validations validation
      LEFT JOIN users actor ON actor.id = validation.overridden_by
      LEFT JOIN payroll_employments employment
             ON validation.entity_type = "employment"
            AND employment.supplier_id = validation.supplier_id
            AND employment.id = validation.entity_id
            AND EXISTS (
                SELECT 1
                  FROM payroll_employments sibling
                 WHERE sibling.supplier_id = employment.supplier_id
                   AND sibling.employee_id = employment.employee_id
                   AND sibling.id <> employment.id
            )';

    /** @return list<array<string,mixed>> */
    public function validations(int $supplierId, int $revisionId): array
    {
        $stmt = $this->db->pdo()->prepare(
            self::VALIDATION_SELECT
            . ' WHERE validation.supplier_id = ? AND validation.revision_id = ?
                ORDER BY FIELD(validation.severity, "blocker", "warning", "info"),
                         validation.id'
        );
        $stmt->execute([$supplierId, $revisionId]);
        return array_values(array_map(
            self::castValidation(...),
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        ));
    }

    /** @return array<string,mixed>|null */
    public function validation(int $supplierId, int $validationId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            self::VALIDATION_SELECT
            . ' WHERE validation.supplier_id = ? AND validation.id = ?'
        );
        $stmt->execute([$supplierId, $validationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::castValidation($row);
    }

    /**
     * Validace i s během, ke kterému patří, pod zámkem.
     *
     * `payroll_run_validations` nese jen `revision_id`, takže příslušnost k běhu
     * z URL se musí ověřit přes revizi — jinak by šlo cizí validací hýbat přes
     * vlastní běh. `FOR UPDATE` drží řádek do konce transakce, aby dva souběžné
     * zápisy výjimky nepřepsaly jeden druhého.
     *
     * @return array<string,mixed>|null
     */
    public function lockValidation(int $supplierId, int $validationId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT validation.*, revision.run_id, revision.status AS revision_status
               FROM payroll_run_validations validation
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = validation.supplier_id
                AND revision.id = validation.revision_id
              WHERE validation.supplier_id = ? AND validation.id = ?
              FOR UPDATE'
        );
        $stmt->execute([$supplierId, $validationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['run_id'] = (int) $row['run_id'];
        return self::castValidation($row);
    }

    /**
     * Zapíše schválení výjimky.
     *
     * Podmínky v `WHERE` nejsou ozdoba: `requires_override = 1` zabrání tomu, aby
     * někdo „odklidil" blokující nález, a `overridden_at IS NULL` udělá ze zápisu
     * jednorázovou akci — druhý souběžný pokus ovlivní nula řádků a volající se
     * o tom dozví, místo aby tiše přepsal cizí odůvodnění.
     */
    public function applyValidationOverride(
        int $supplierId,
        int $validationId,
        string $reason,
        int $actorUserId,
    ): bool {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_run_validations
                SET override_reason = ?, overridden_by = ?, overridden_at = NOW()
              WHERE supplier_id = ? AND id = ?
                AND requires_override = 1
                AND overridden_at IS NULL'
        );
        $stmt->execute([$reason, $actorUserId, $supplierId, $validationId]);
        return $stmt->rowCount() === 1;
    }

    /** Odvolá schválenou výjimku; historii nese `payroll_run_events`. */
    public function clearValidationOverride(
        int $supplierId,
        int $validationId,
    ): bool {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_run_validations
                SET override_reason = NULL, overridden_by = NULL, overridden_at = NULL
              WHERE supplier_id = ? AND id = ?
                AND requires_override = 1
                AND overridden_at IS NOT NULL'
        );
        $stmt->execute([$supplierId, $validationId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castValidation(array $row): array
    {
        foreach (['id', 'revision_id'] as $field) {
            $row[$field] = (int) $row[$field];
        }
        foreach (['entity_id', 'overridden_by'] as $field) {
            $row[$field] = ($row[$field] ?? null) === null
                ? null
                : (int) $row[$field];
        }
        $row['requires_override'] = (bool) $row['requires_override'];
        $subjects = isset($row['subject_ids_json']) && is_string($row['subject_ids_json'])
            ? json_decode($row['subject_ids_json'], true)
            : null;
        $row['subject_ids'] = is_array($subjects)
            ? array_values(array_map('intval', $subjects))
            : [];
        unset($row['subject_ids_json']);
        return $row;
    }

    /** @return array{blockers:int,unresolved_overrides:int} */
    public function validationCounts(int $supplierId, int $revisionId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT
                SUM(severity = "blocker") AS blockers,
                SUM(
                    severity = "warning"
                    AND requires_override = 1
                    AND overridden_at IS NULL
                ) AS unresolved_overrides
               FROM payroll_run_validations
              WHERE supplier_id = ? AND revision_id = ?'
        );
        $stmt->execute([$supplierId, $revisionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return [
            'blockers' => (int) ($row['blockers'] ?? 0),
            'unresolved_overrides' => (int) ($row['unresolved_overrides'] ?? 0),
        ];
    }

    /**
     * Mají kontroly snímku revize přesně tytéž nálezy jako nově sestavený snímek?
     *
     * Otisk vstupů (`input_snapshot_hash`) kontroly snímku nezahrnuje: nález jako
     * „neschválená docházka" nebo blokátor hodinové mzdy se může změnit, i když
     * data osob zůstala stejná. Obnova podkladů je beze změny jen tehdy, když
     * sedí otisk i nálezy; jinak by v revizi zůstal starý blokátor a cesta ven
     * by nevedla. Nálezy, které zapisuje až výpočet (exekuce, zákonný výpočet),
     * se neporovnávají: přepočet je nahradí sám.
     *
     * @param list<\MyInvoice\Service\Payroll\Run\PayrollRunValidation> $validations
     */
    public function snapshotValidationsMatch(int $supplierId, int $revisionId, array $validations): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT severity, code, entity_type, entity_id, message, remediation_path,
                    requires_override, subject_ids_json
               FROM payroll_run_validations
              WHERE supplier_id = ? AND revision_id = ?
                AND code NOT IN ("enforcement_manual_review", "statutory_calculation_manual_review", "social_cap_allocation_applied")'
        );
        $stmt->execute([$supplierId, $revisionId]);
        $stored = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $subjects = $row['subject_ids_json'] === null
                ? []
                : json_decode((string) $row['subject_ids_json'], true, flags: JSON_THROW_ON_ERROR);
            $stored[] = self::validationFingerprint(
                (string) $row['severity'],
                (string) $row['code'],
                (string) $row['entity_type'],
                $row['entity_id'] === null ? null : (int) $row['entity_id'],
                (string) $row['message'],
                $row['remediation_path'] === null ? null : (string) $row['remediation_path'],
                (int) $row['requires_override'] === 1,
                is_array($subjects) ? array_map('intval', $subjects) : [],
            );
        }
        $fresh = array_map(
            static fn ($validation): string => self::validationFingerprint(
                $validation->severity,
                $validation->code,
                $validation->entityType,
                $validation->entityId,
                $validation->message,
                $validation->remediationPath,
                $validation->requiresOverride,
                $validation->subjectIds,
            ),
            $validations,
        );
        sort($stored);
        sort($fresh);

        return $stored === $fresh;
    }

    /** @param list<int> $subjectIds */
    private static function validationFingerprint(
        string $severity,
        string $code,
        string $entityType,
        ?int $entityId,
        string $message,
        ?string $remediationPath,
        bool $requiresOverride,
        array $subjectIds,
    ): string {
        return CanonicalJson::encode([
            'code' => $code,
            'entity_id' => $entityId,
            'entity_type' => $entityType,
            'message' => $message,
            'remediation_path' => $remediationPath,
            'requires_override' => $requiresOverride,
            'severity' => $severity,
            'subject_ids' => array_values($subjectIds),
        ]);
    }

    /**
     * @param array<string,mixed> $result
     */
    public function replaceEnforcementValidations(
        int $supplierId,
        int $revisionId,
        array $result,
    ): void {
        $delete = $this->db->pdo()->prepare(
            'DELETE FROM payroll_run_validations
              WHERE supplier_id = ? AND revision_id = ?
                AND code = "enforcement_manual_review"'
        );
        $delete->execute([$supplierId, $revisionId]);
        $insert = $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_validations
                (supplier_id, revision_id, severity, code, entity_type,
                 entity_id, message, remediation_path, requires_override)
             VALUES (?, ?, "blocker", "enforcement_manual_review", ?,
                     ?, ?, ?, 0)'
        );
        foreach ($result['people'] ?? [] as $person) {
            if (!is_array($person) || array_is_list($person)) {
                throw new \UnexpectedValueException('Výsledek osoby není platný.');
            }
            $enforcement = $person['enforcement'] ?? null;
            $enforcementResult = is_array($enforcement)
                ? ($enforcement['result'] ?? null)
                : null;
            if (!is_array($enforcementResult)
                || ($enforcementResult['status'] ?? null) !== 'manual_review'
                || self::enforcementOnlyAwaitsStatutoryResult($person)
            ) {
                continue;
            }
            $issues = $enforcementResult['issues'] ?? [];
            foreach (PayrollRunValidationMessageFormatter::enforcementDetails(
                is_array($issues) ? $issues : [],
                (int) ($person['employee_id'] ?? 0),
            ) as $detail) {
                $insert->execute([
                    $supplierId,
                    $revisionId,
                    $detail['entity_type'],
                    $detail['entity_id'],
                    $detail['message'],
                    $detail['remediation_path'],
                ]);
            }
        }
    }

    /**
     * Osoba bez exekuce, insolvence i dohody o srážkách, jejíž zákonný výpočet
     * není uzavřený, dostala od srážek jediný důvod: „chybí čistá mzda". Ten je
     * jen ozvěnou zákonné validace té osoby a běh blokuje ta. Hlásit ho znovu
     * znamenalo u běhu s 225 lidmi bez evidence dalších 225 blokujících řádků,
     * přestože nikdo z nich exekuci neměl.
     *
     * Osoba, která pohledávku, insolvenci nebo dohodu MÁ, řádek dostane dál —
     * i když je jediným důvodem chybějící čistá mzda: srážka na ni čeká
     * a účetní to má vidět.
     *
     * Bez čisté mzdy se osoba bez srážek nedostane do výsledku „nic se
     * nesráží", a tak jí kalkulačka připíše i ostatní nálezy, které se srážek
     * jen týkají (např. pravidla exekučních srážek pro rok výplaty). U osoby,
     * která nic srážet nemá, jsou stejnou ozvěnou: po doplnění zákonného
     * výpočtu skončí „nic se nesráží" bez nich. Hlásit je znamenalo poslat
     * účetní ke správci pro pravidla srážek, zatímco skutečně chyběly
     * počáteční roční úhrny (leden nového roku).
     *
     * @param array<string,mixed> $person
     */
    private static function enforcementOnlyAwaitsStatutoryResult(array $person): bool
    {
        $statutory = $person['statutory'] ?? null;
        if (!is_array($statutory)
            || ($statutory['status'] ?? null) === 'calculated'
        ) {
            return false;
        }
        $enforcement = is_array($person['enforcement'] ?? null)
            ? $person['enforcement']
            : [];
        $issues = is_array($enforcement['result'] ?? null)
            ? ($enforcement['result']['issues'] ?? null)
            : null;
        if (!is_array($issues) || !in_array(PayrollRunValidationMessageFormatter::NET_PAY_ISSUE, $issues, true)) {
            return false;
        }
        $input = is_array($enforcement['input'] ?? null) ? $enforcement['input'] : null;
        if ($input === null) {
            return false;
        }

        return ($input['claims'] ?? null) === []
            && !array_key_exists('voluntary_agreements', $input)
            && is_array($input['insolvency'] ?? null)
            && ($input['insolvency']['mode'] ?? null) === 'none';
    }

    /** @param array<string,mixed> $result */
    public function replaceStatutoryValidations(
        int $supplierId,
        int $revisionId,
        array $result,
    ): void {
        $delete = $this->db->pdo()->prepare(
            'DELETE FROM payroll_run_validations
              WHERE supplier_id = ? AND revision_id = ?
                AND code IN ("statutory_calculation_manual_review", "social_cap_allocation_applied")'
        );
        $delete->execute([$supplierId, $revisionId]);
        $statutory = $result['statutory'] ?? null;
        if (!is_array($statutory) || array_is_list($statutory)) {
            return;
        }
        $this->recordAppliedSocialCapAllocations($supplierId, $revisionId, $statutory['people'] ?? []);
        if (($statutory['status'] ?? null) === 'calculated') {
            return;
        }
        $insert = $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_validations
                (supplier_id, revision_id, severity, code, entity_type,
                 entity_id, message, remediation_path, requires_override)
             VALUES (?, ?, "blocker", "statutory_calculation_manual_review",
                     ?, ?, ?, ?, 0)'
        );
        // Vztahy, u kterých revize hlásí neschválené vstupy: chybějící schválenou
        // složku u nich zákonné posouzení znovu neopakuje.
        $drafts = $this->db->pdo()->prepare(
            'SELECT entity_id
               FROM payroll_run_validations
              WHERE supplier_id = ? AND revision_id = ?
                AND code = "draft_inputs_present"
                AND entity_type = "employment"
                AND entity_id IS NOT NULL'
        );
        $drafts->execute([$supplierId, $revisionId]);
        $draftInputEmployments = [];
        foreach ($drafts->fetchAll(PDO::FETCH_COLUMN) as $employmentId) {
            $draftInputEmployments[(int) $employmentId] = true;
        }
        $details = PayrollRunValidationMessageFormatter::statutoryDetails($statutory, $draftInputEmployments);
        if (PayrollHealthCoverageLaterRecord::concerns($details)) {
            $details = $this->withLaterHealthCoverage($supplierId, $revisionId, $details);
        }
        foreach ($details as $detail) {
            $insert->execute([
                $supplierId,
                $revisionId,
                $detail['entity_type'],
                $detail['entity_id'],
                $detail['message'],
                $detail['remediation_path'],
            ]);
        }
    }

    /** @param list<array<string,mixed>> $people */
    private function recordAppliedSocialCapAllocations(int $supplierId, int $revisionId, array $people): void
    {
        $rows = [];
        $params = [];
        foreach ($people as $person) {
            $social = $person['social_insurance'] ?? null;
            $evidence = $person['social_cap_allocation_evidence_reference'] ?? null;
            $capped = $social['capped_assessment_base_minor_units'] ?? 0;
            if (($social['status'] ?? null) !== 'calculated' || $evidence === null
                || $capped <= 0 || $capped >= $social['participating_assessment_base_minor_units']
            ) {
                continue;
            }
            $employeeId = PayrollRunIssueGuidance::reference($person['person_reference'], 'employee');
            $rows[] = '(?, ?, "info", "social_cap_allocation_applied", "employee", ?, ?, ?, 0)';
            array_push(
                $params, $supplierId, $revisionId, $employeeId,
                sprintf('Zbytek ročního stropu %s Kč byl rozdělen podle doloženého pořadí.', number_format($capped / 100, 2, ',', ' ')),
                PayrollRunSocialCapAllocation::REMEDIATION_PATH,
            );
        }
        if ($rows === []) {
            return;
        }
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_validations
                (supplier_id, revision_id, severity, code, entity_type, entity_id, message, remediation_path, requires_override)
             VALUES ' . implode(', ', $rows)
        )->execute($params);
    }

    /**
     * Chybějící zdravotní pojištění: hláška řekne, od kdy je pojišťovna u osoby
     * zapsaná, pokud ji má až od pozdějšího měsíce než běh.
     *
     * @param list<array<string,mixed>> $details
     * @return list<array<string,mixed>>
     */
    private function withLaterHealthCoverage(int $supplierId, int $revisionId, array $details): array
    {
        $period = $this->db->pdo()->prepare(
            'SELECT run.period_start
               FROM payroll_run_revisions revision
               JOIN payroll_runs run ON run.supplier_id = revision.supplier_id AND run.id = revision.run_id
              WHERE revision.supplier_id = ? AND revision.id = ?'
        );
        $period->execute([$supplierId, $revisionId]);
        $periodStart = $period->fetchColumn();
        if (!is_string($periodStart)) {
            return $details;
        }

        return array_values((new PayrollHealthCoverageLaterRecord($this->db))
            ->annotate($supplierId, substr($periodStart, 0, 10), $details));
    }

    /** @return array<string,mixed>|null */
    public function commandReceipt(int $supplierId, string $keyHashBinary): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_run_commands
              WHERE supplier_id = ? AND idempotency_key_hash = ?'
        );
        $stmt->execute([$supplierId, $keyHashBinary]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        foreach (['id', 'run_id', 'expected_row_version'] as $field) {
            $row[$field] = (int) $row[$field];
        }
        $row['revision_id'] = $row['revision_id'] === null
            ? null
            : (int) $row['revision_id'];
        $row['result'] = json_decode(
            (string) $row['result_json'],
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        return $row;
    }

    public function insertRevision(
        int $supplierId,
        int $runId,
        int $revisionNo,
        ?int $previousRevisionId,
        string $kind,
        PayrollRunInputSnapshot $snapshot,
        string $idempotencyKeyHash,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, previous_revision_id,
                 revision_kind, status, schema_version, ruleset_manifest_hash,
                 input_snapshot_json, input_snapshot_hash, idempotency_key_hash)
             VALUES (?, ?, ?, ?, ?, "snapshot", ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $supplierId,
            $runId,
            $revisionNo,
            $previousRevisionId,
            $kind,
            (string) $snapshot->data['schema_version'],
            $snapshot->rulesetManifestHash,
            $snapshot->json,
            $snapshot->hash,
            $idempotencyKeyHash,
        ]);
        $revisionId = (int) $this->db->pdo()->lastInsertId();
        $this->supersedeAbandonedRevisions($supplierId, $runId, $revisionId);
        $this->storeRevisionSummary($supplierId, $runId, $revisionId, $snapshot);

        return $revisionId;
    }

    /**
     * Souhrn nové revize u běhu: počet osob a příznak materializace výplat ze
     * vstupního snímku, součty prázdné do výpočtu. Nová revize je vždy ta, na
     * kterou běh vzápětí ukáže, takže souhrn předchozí revize už nikdo nečte.
     */
    private function storeRevisionSummary(
        int $supplierId,
        int $runId,
        int $revisionId,
        PayrollRunInputSnapshot $snapshot,
    ): void {
        $people = $snapshot->data['people'] ?? null;
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_runs
                SET summary_revision_id = ?,
                    summary_person_count = ?,
                    summary_payment_materialization = ?,
                    summary_cash_payable_minor = NULL,
                    summary_enforcement_withheld_minor = NULL,
                    summary_payable_after_enforcement_minor = NULL
              WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([
            $revisionId,
            is_array($people) ? count($people) : 0,
            self::supportsPaymentMaterialization($snapshot->data) ? 1 : 0,
            $supplierId,
            $runId,
        ]);
    }

    /**
     * Starší NEschválené revize téhož běhu se založením nové ODSUNOU.
     *
     * Běh má právě jednu živou revizi — tu, na kterou ukazuje
     * `payroll_runs.current_revision_no` ({@see currentRevision()}). Každá
     * starší revize, která se nikdy neschválila, je tím pádem mrtvá: žádný
     * příkaz už na ni nesáhne a dokončit ji nejde.
     *
     * Do téhle opravy takové revize zůstávaly navždy ve stavu `calculated`.
     * U opravné revize (`correction`) to mělo tvrdý následek: uzávěrka roku
     * počítá otevřené korekce právě přes `revision_kind = "correction"` se
     * stavem `snapshot`/`calculated`/`reviewed`
     * ({@see PayrollYearCloseRepository::openCorrectionCount()}), takže jedna
     * zahozená rozpracovaná korekce zablokovala uzávěrku roku NATRVALO —
     * a z aplikace z toho nevedla cesta ven, protože běh mezitím pokračoval
     * jinou revizí a tuhle už nešlo ani schválit, ani zrušit.
     *
     * Stav je `abandoned`, ne `superseded` (migrace 1715): `superseded` čte
     * celá řada cest jako „tohle kdysi platilo“
     * (`status IN ("approved","superseded")` u dokumentů, ročních tiskopisů
     * a exportů období) a zahozená revize neplatila nikdy.
     *
     * Zahazuje se jen to, co bylo opravdu opuštěné: nižší číslo revize a stav
     * před schválením. Schválené revize řeší
     * {@see supersedePreviousApprovedRevisions()} až při schválení nové —
     * do té doby musí platit ta stará, protože z ní jede účetnictví i JMHZ.
     *
     * @return int počet zahozených revizí
     */
    public function supersedeAbandonedRevisions(
        int $supplierId,
        int $runId,
        int $currentRevisionId,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_run_revisions abandoned
               JOIN payroll_run_revisions current
                 ON current.supplier_id = abandoned.supplier_id
                AND current.run_id = abandoned.run_id
                AND current.id = ?
                SET abandoned.status = "abandoned",
                    abandoned.superseded_at = NOW(),
                    abandoned.superseded_by_revision_id = current.id
              WHERE abandoned.supplier_id = ?
                AND abandoned.run_id = ?
                AND abandoned.id <> current.id
                AND abandoned.revision_no < current.revision_no
                AND abandoned.status IN ("snapshot", "calculated", "reviewed")'
        );
        $stmt->execute([$currentRevisionId, $supplierId, $runId]);

        return $stmt->rowCount();
    }

    /**
     * Zrušení běhu zahodí i jeho rozdělané revize.
     *
     * {@see supersedeAbandonedRevisions()} ošetřilo jen jednu ze dvou cest,
     * kterými rozpracovaná OPRAVNÁ revize zůstane viset — tu, kde ji přebije
     * novější revize. Druhá cesta je ZRUŠENÍ běhu: `CANCEL` měnil jen stav
     * běhu a živé revize se nedotkl. Účetní, která otevřela opravu a pak
     * zjistila, že opravovat nebylo co, běh zrušila — a `openCorrectionCount()`
     * tu revizi počítal dál, takže uzávěrka mzdového roku byla NATRVALO
     * zablokovaná. Zrušený běh už novou revizi nezaloží, takže z toho
     * nevedla cesta ven jinudy než ručním zásahem do databáze.
     *
     * Nástupce se nestampuje — žádný není a vymyslet ho by byla lež. Migrace
     * 1722 ho proto u zrušeného běhu nevyžaduje.
     *
     * ZÁMĚRNĚ JEN OPRAVNÉ revize. Uzávěrku blokují právě a jen ty
     * ({@see PayrollYearCloseRepository::openCorrectionCount()}); rozdělaná
     * ŘÁDNÁ revize zrušeného běhu neblokuje nic, a zahodit ji tady by zbytečně
     * zahodilo i vazbu na nástupce, kterou u cesty přes `REOPEN` stampuje
     * {@see supersedeAbandonedRevisions()}. Zahazuje se tedy jen to, co jinak
     * škodí — ne všechno, na co dosáhneme.
     *
     * Volá se AŽ PO tom, co je běh ve stavu `cancelled`: trigger se na ten
     * stav dívá, takže dřív by zápis neprošel.
     *
     * @return int počet zahozených revizí
     */
    public function abandonRevisionsOnCancel(
        int $supplierId,
        int $runId,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_run_revisions revision
               JOIN payroll_runs run
                 ON run.supplier_id = revision.supplier_id
                AND run.id = revision.run_id
                AND run.status = "cancelled"
                SET revision.status = "abandoned",
                    revision.superseded_at = NOW()
              WHERE revision.supplier_id = ?
                AND revision.run_id = ?
                AND revision.revision_kind = "correction"
                AND revision.status IN ("snapshot", "calculated", "reviewed")'
        );
        $stmt->execute([$supplierId, $runId]);

        return $stmt->rowCount();
    }

    public function insertSnapshotGraph(
        int $supplierId,
        int $revisionId,
        PayrollRunInputSnapshot $snapshot,
    ): void {
        $periodStart = $this->periodStartForRevision($supplierId, $revisionId);
        $personInsert = $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_persons
                (supplier_id, revision_id, period_start, employee_id)
             VALUES (?, ?, ?, ?)'
        );
        $employmentInsert = $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_employments
                (supplier_id, revision_id, period_start, employee_id, employment_id,
                 input_json, input_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($snapshot->data['people'] as $person) {
            if (!is_array($person) || !is_array($person['employee'] ?? null)) {
                throw new \UnexpectedValueException('Podklad osoby není platný.');
            }
            $employeeId = (int) $person['employee']['id'];
            $personInsert->execute([$supplierId, $revisionId, $periodStart, $employeeId]);
            foreach ($person['employments'] ?? [] as $employment) {
                if (!is_array($employment)
                    || !is_array($employment['employment'] ?? null)
                ) {
                    throw new \UnexpectedValueException('Podklad vztahu není platný.');
                }
                $json = CanonicalJson::encode($employment);
                $employmentInsert->execute([
                    $supplierId,
                    $revisionId,
                    $periodStart,
                    $employeeId,
                    (int) $employment['employment']['id'],
                    $json,
                    hash('sha256', $json),
                ]);
            }
        }
        $validationInsert = $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_validations
                (supplier_id, revision_id, severity, code, entity_type,
                 entity_id, message, remediation_path, requires_override,
                 subject_ids_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($snapshot->validations as $validation) {
            $validationInsert->execute([
                $supplierId,
                $revisionId,
                $validation->severity,
                $validation->code,
                $validation->entityType,
                $validation->entityId,
                $validation->message,
                $validation->remediationPath,
                $validation->requiresOverride ? 1 : 0,
                $validation->subjectIds === []
                    ? null
                    : json_encode(array_values($validation->subjectIds), JSON_THROW_ON_ERROR),
            ]);
        }
    }

    private function periodStartForRevision(int $supplierId, int $revisionId): string
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT run.period_start
               FROM payroll_run_revisions revision
               JOIN payroll_runs run
                 ON run.supplier_id = revision.supplier_id
                AND run.id = revision.run_id
              WHERE revision.supplier_id = ? AND revision.id = ?'
        );
        $statement->execute([$supplierId, $revisionId]);
        $periodStart = $statement->fetchColumn();
        if (!is_string($periodStart) || $periodStart === '') {
            throw new \DomainException('Revize mzdového běhu nemá platné období.');
        }

        return $periodStart;
    }

    public function lockApprovedInputs(
        int $supplierId,
        int $revisionId,
        string $periodStart,
        ?int $officeId,
    ): void {
        $officeSql = $officeId === null ? '1 = 1' : 'employment.office_id = ?';
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_inputs input
               JOIN payroll_employments employment
                 ON employment.supplier_id = input.supplier_id
                AND employment.id = input.employment_id
               JOIN payroll_run_employments frozen
                 ON frozen.supplier_id = input.supplier_id
                AND frozen.revision_id = ?
                AND frozen.employment_id = input.employment_id
                SET input.status = "locked",
                    input.row_version = input.row_version + 1
              WHERE input.supplier_id = ?
                AND input.period_start = ?
                AND input.status = "approved"
                AND ' . $officeSql
        );
        $stmt->execute([
            $revisionId,
            $supplierId,
            $periodStart,
            ...($officeId === null ? [] : [$officeId]),
        ]);
    }

    /**
     * Opravná revize a zrušení neschváleného běhu vrací uzamčené vstupy období
     * do stavu schválený, aby je šlo opravit nebo zrušit. Schválený výsledek
     * drží vlastní snímek vstupů, zámek se obnoví schválením opravné revize
     * ({@see lockApprovedInputs()}).
     *
     * Odemykají se jen vstupy zaměstnání zmrazených v revizích tohoto běhu,
     * stejně jako je zamyká {@see lockApprovedInputs()}. Za totéž období může
     * běžet i běh jiného rozsahu účtárny ({@see siblingRunsInOtherOfficeScope()});
     * vstup, který drží jeho schválená revize nebo rozdělaná revize jeho
     * nezrušeného běhu, zůstává zamčený. Dřív se odemykalo podle období
     * a účtárny, takže zrušení běhu bez účtárny odemklo i vstupy schváleného
     * běhu jiné účtárny.
     */
    public function unlockInputsForCorrection(
        int $supplierId,
        int $runId,
        string $periodStart,
    ): void {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_inputs input
                SET input.status = "approved",
                    input.row_version = input.row_version + 1
              WHERE input.supplier_id = ?
                AND input.period_start = ?
                AND input.status = "locked"
                AND EXISTS (
                      SELECT 1
                        FROM payroll_run_revisions own
                        JOIN payroll_run_employments frozen
                          ON frozen.supplier_id = own.supplier_id
                         AND frozen.revision_id = own.id
                       WHERE own.supplier_id = input.supplier_id
                         AND own.run_id = ?
                         AND frozen.employment_id = input.employment_id
                         AND frozen.period_start = input.period_start
                    )
                AND NOT EXISTS (
                      SELECT 1
                        FROM payroll_runs other
                        JOIN payroll_run_revisions held
                          ON held.supplier_id = other.supplier_id
                         AND held.run_id = other.id
                        JOIN payroll_run_employments frozen
                          ON frozen.supplier_id = held.supplier_id
                         AND frozen.revision_id = held.id
                       WHERE other.supplier_id = input.supplier_id
                         AND other.period_start = input.period_start
                         AND other.id <> ?
                         AND frozen.employment_id = input.employment_id
                         AND frozen.period_start = input.period_start
                         AND (held.status = "approved"
                              OR (other.status <> "cancelled"
                                  AND held.status IN ("snapshot", "calculated", "reviewed")))
                    )'
        );
        $stmt->execute([
            $supplierId,
            $periodStart,
            $runId,
            $runId,
        ]);
    }

    /**
     * Převezme do nové revize výjimky, které účetní schválila v předchozí.
     *
     * Každá obnova podkladů i oprava zakládá novou revizi s vlastní sadou
     * kontrol, takže výjimky se musely zadávat znovu, s důvodem aspoň dvacet
     * znaků, po každé obnově. Převezme se jen výjimka u kontroly se STEJNÝM
     * kódem, vztahem (entitou), seznamem dotčených osob a doslova stejným
     * textem: jakmile se situace změní, text se změní taky a rozhodnutí se
     * dělá znovu. Původní autor, čas i důvod zůstávají; převzetí zapíše
     * volající do historie běhu jako „převzato z revize N".
     *
     * @return list<array{validation_id:int,source_validation_id:int,code:string}>
     */
    public function carryOverOverrides(int $supplierId, int $revisionId, int $sourceRevisionId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT target.id AS validation_id,
                    source.id AS source_validation_id,
                    target.code,
                    source.override_reason,
                    source.overridden_by,
                    source.overridden_at
               FROM payroll_run_validations target
               JOIN payroll_run_validations source
                 ON source.supplier_id = target.supplier_id
                AND source.revision_id = ?
                AND source.code = target.code
                AND source.entity_type = target.entity_type
                AND source.entity_id <=> target.entity_id
                AND source.message = target.message
                AND source.subject_ids_json <=> target.subject_ids_json
                AND source.requires_override = 1
                AND source.overridden_at IS NOT NULL
              WHERE target.supplier_id = ?
                AND target.revision_id = ?
                AND target.requires_override = 1
                AND target.overridden_at IS NULL
              ORDER BY target.id, source.id'
        );
        $stmt->execute([$sourceRevisionId, $supplierId, $revisionId]);
        $update = $this->db->pdo()->prepare(
            'UPDATE payroll_run_validations
                SET override_reason = ?, overridden_by = ?, overridden_at = ?
              WHERE supplier_id = ? AND id = ?
                AND requires_override = 1
                AND overridden_at IS NULL'
        );
        $carried = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $update->execute([
                (string) $row['override_reason'],
                $row['overridden_by'] === null ? null : (int) $row['overridden_by'],
                (string) $row['overridden_at'],
                $supplierId,
                (int) $row['validation_id'],
            ]);
            if ($update->rowCount() === 1) {
                $carried[] = [
                    'validation_id' => (int) $row['validation_id'],
                    'source_validation_id' => (int) $row['source_validation_id'],
                    'code' => (string) $row['code'],
                ];
            }
        }

        return $carried;
    }

    /** Stav, ze kterého byla vyžádaná poslední oprava běhu. */
    public function correctionRequestedFrom(int $supplierId, int $runId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT from_status
               FROM payroll_run_events
              WHERE supplier_id = ? AND run_id = ?
                AND event_type = "request_correction"
                AND to_status = "correction_pending"
              ORDER BY id DESC
              LIMIT 1'
        );
        $stmt->execute([$supplierId, $runId]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Číslo příští revize běhu: o jedno vyšší než nejvyšší existující. */
    public function nextRevisionNo(int $supplierId, int $runId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(MAX(revision_no), 0) + 1
               FROM payroll_run_revisions
              WHERE supplier_id = ? AND run_id = ?'
        );
        $stmt->execute([$supplierId, $runId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Stav, do kterého se běh vrátí po zahození opravy: stav před poslední
     * žádostí o opravu, ale jen pokud po ní žádné schválení nenásledovalo.
     * Žádost starší než poslední schválení patří k jiné, už dokončené opravě.
     */
    public function correctionDiscardTarget(int $supplierId, int $runId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT request.from_status
               FROM payroll_run_events request
              WHERE request.supplier_id = ? AND request.run_id = ?
                AND request.event_type = "request_correction"
                AND request.to_status = "correction_pending"
                AND NOT EXISTS (
                      SELECT 1
                        FROM payroll_run_events approval
                       WHERE approval.supplier_id = request.supplier_id
                         AND approval.run_id = request.run_id
                         AND approval.event_type = "approve"
                         AND approval.id > request.id
                    )
              ORDER BY request.id DESC
              LIMIT 1'
        );
        $stmt->execute([$supplierId, $runId]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Zahodí rozpracované revize nad schválenou revizí běhu a jako nástupce
     * zapíše tu schválenou: platit bude zase ona. Trigger revizí nástupce
     * vyžaduje, u zahozené opravy je jím právě schválený základ.
     *
     * @return list<int> zahozené revize
     */
    public function abandonRevisionsAboveApproved(
        int $supplierId,
        int $runId,
        int $approvedRevisionId,
        int $approvedRevisionNo,
    ): array {
        $select = $this->db->pdo()->prepare(
            'SELECT id
               FROM payroll_run_revisions
              WHERE supplier_id = ? AND run_id = ?
                AND revision_no > ?
                AND status IN ("snapshot", "calculated", "reviewed")
              ORDER BY revision_no
              FOR UPDATE'
        );
        $select->execute([$supplierId, $runId, $approvedRevisionNo]);
        $ids = array_values(array_map('intval', $select->fetchAll(PDO::FETCH_COLUMN)));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_run_revisions
                SET status = "abandoned",
                    superseded_at = NOW(),
                    superseded_by_revision_id = ?
              WHERE supplier_id = ? AND run_id = ?
                AND revision_no > ?
                AND status IN ("snapshot", "calculated", "reviewed")'
        );
        $stmt->execute([$approvedRevisionId, $supplierId, $runId, $approvedRevisionNo]);

        return $ids;
    }

    /**
     * Znovu zamkne vstupy, se kterými schválená revize počítala — podle jejich
     * id ve snímku, ne podle vztahu. Vstup přidaný až v zahozené opravě
     * zůstane schválený a odemčený, aby ho vzala příští oprava.
     *
     * @param array<string,mixed> $inputSnapshot
     * @return int počet znovu zamčených vstupů
     */
    public function relockRevisionInputs(int $supplierId, string $periodStart, array $inputSnapshot): int
    {
        $ids = [];
        foreach ($inputSnapshot['people'] ?? [] as $person) {
            foreach (is_array($person) ? ($person['employments'] ?? []) : [] as $employment) {
                foreach (is_array($employment) ? ($employment['inputs'] ?? []) : [] as $input) {
                    if (is_array($input) && is_int($input['id'] ?? null)) {
                        $ids[$input['id']] = true;
                    }
                }
            }
        }
        if ($ids === []) {
            return 0;
        }
        $locked = 0;
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare(
                'UPDATE payroll_inputs
                    SET status = "locked",
                        row_version = row_version + 1
                  WHERE supplier_id = ?
                    AND period_start = ?
                    AND status = "approved"
                    AND id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')'
            );
            $stmt->execute([$supplierId, $periodStart, ...$chunk]);
            $locked += $stmt->rowCount();
        }

        return $locked;
    }

    /**
     * Souhrn běhu znovu ze schválené revize (počet osob, materializace výplat
     * i součty), když se na ni běh vrací po zahození opravy.
     *
     * @param array<string,mixed> $revision
     */
    public function restoreRevisionSummary(int $supplierId, int $runId, array $revision): void
    {
        $input = $revision['input_snapshot'] ?? null;
        $result = $revision['result_snapshot'] ?? null;
        $people = is_array($input) ? ($input['people'] ?? null) : null;
        $totals = is_array($result) && is_array($result['totals'] ?? null) ? $result['totals'] : [];
        $this->db->pdo()->prepare(
            'UPDATE payroll_runs
                SET summary_revision_id = ?,
                    summary_person_count = ?,
                    summary_payment_materialization = ?,
                    summary_cash_payable_minor = ?,
                    summary_enforcement_withheld_minor = ?,
                    summary_payable_after_enforcement_minor = ?
              WHERE supplier_id = ? AND id = ?'
        )->execute([
            (int) $revision['id'],
            is_array($people) ? count($people) : 0,
            self::supportsPaymentMaterialization($input) ? 1 : 0,
            self::summaryMinor($totals, 'cash_payable_minor'),
            self::summaryMinor($totals, 'enforcement_withheld_minor'),
            self::summaryMinor($totals, 'payable_after_enforcement_minor'),
            $supplierId,
            $runId,
        ]);
    }

    /**
     * Nové datum výplaty běhu, který ještě nemá schválenou revizi. Verzi řádku
     * posune až následný {@see updateRun()} v téže transakci; trigger z migrace
     * 1632 datum schváleného běhu nepustí ani tak.
     */
    public function setPaymentDate(int $supplierId, int $runId, int $expectedVersion, string $paymentDate): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_runs
                SET payment_date = ?
              WHERE supplier_id = ? AND id = ? AND row_version = ?'
        );
        $stmt->execute([$paymentDate, $supplierId, $runId, $expectedVersion]);
        if ($stmt->rowCount() !== 1) {
            $current = $this->find($supplierId, $runId);
            throw new PayrollRunConflictException(
                $current === null ? 0 : (int) $current['row_version'],
            );
        }
    }

    public function revisionHasEmployee(int $supplierId, int $revisionId, int $employeeId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM payroll_run_persons
              WHERE supplier_id = ? AND revision_id = ? AND employee_id = ?
              LIMIT 1'
        );
        $stmt->execute([$supplierId, $revisionId, $employeeId]);

        return $stmt->fetchColumn() !== false;
    }

    public function employeeOfEmployment(int $supplierId, int $employmentId): ?int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT employee_id FROM payroll_employments WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $employmentId]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (int) $value;
    }

    /** @return list<int> */
    public function activeExclusionEmployeeIds(int $supplierId, int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT employee_id
               FROM payroll_run_exclusions
              WHERE supplier_id = ? AND run_id = ? AND active_key = 1
              ORDER BY employee_id'
        );
        $stmt->execute([$supplierId, $runId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Všechny vztahy aktivně vyřazených osob — i ty, které vznikly až po
     * vyřazení. Kontrola zastaralých podkladů je nesmí počítat jako nové.
     *
     * @return list<int>
     */
    public function excludedEmploymentIds(int $supplierId, int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT employment.id
               FROM payroll_run_exclusions exclusion
               JOIN payroll_employments employment
                 ON employment.supplier_id = exclusion.supplier_id
                AND employment.employee_id = exclusion.employee_id
              WHERE exclusion.supplier_id = ? AND exclusion.run_id = ?
                AND exclusion.active_key = 1
              ORDER BY employment.id'
        );
        $stmt->execute([$supplierId, $runId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function insertExclusion(
        int $supplierId,
        int $runId,
        int $employeeId,
        string $reason,
        int $actorUserId,
        int $revisionNo,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_exclusions
                (supplier_id, run_id, employee_id, reason, excluded_by, excluded_revision_no)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$supplierId, $runId, $employeeId, mb_substr($reason, 0, 500), $actorUserId, $revisionNo]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function liftExclusions(
        int $supplierId,
        int $runId,
        ?int $employeeId,
        int $actorUserId,
        string $liftReason,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_run_exclusions
                SET lifted_at = NOW(), lifted_by = ?, lift_reason = ?
              WHERE supplier_id = ? AND run_id = ? AND active_key = 1'
            . ($employeeId === null ? '' : ' AND employee_id = ?')
        );
        $stmt->execute([
            $actorUserId,
            $liftReason,
            $supplierId,
            $runId,
            ...($employeeId === null ? [] : [$employeeId]),
        ]);

        return $stmt->rowCount();
    }

    /** Schválená revize šla bez vyřazených osob; vyřazení tím končí. */
    public function settleExclusions(int $supplierId, int $runId, int $revisionId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_run_exclusions
                SET settled_revision_id = ?
              WHERE supplier_id = ? AND run_id = ? AND active_key = 1'
        );
        $stmt->execute([$revisionId, $supplierId, $runId]);

        return $stmt->rowCount();
    }

    /**
     * Vyřazení osob z běhu pro obrazovku: aktivní a ta, se kterými odešla
     * schválená revize, jež je pořád platná (osoba čeká na doplatek opravou).
     *
     * @return list<array<string,mixed>>
     */
    public function exclusions(int $supplierId, int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT exclusion.id, exclusion.employee_id, employee.full_name,
                    exclusion.reason, exclusion.excluded_at, exclusion.excluded_by,
                    actor.name AS excluded_by_name, exclusion.excluded_revision_no,
                    exclusion.settled_revision_id, settled.revision_no AS settled_revision_no
               FROM payroll_run_exclusions exclusion
               JOIN payroll_employees employee
                 ON employee.supplier_id = exclusion.supplier_id
                AND employee.id = exclusion.employee_id
          LEFT JOIN users actor ON actor.id = exclusion.excluded_by
          LEFT JOIN payroll_run_revisions settled
                 ON settled.supplier_id = exclusion.supplier_id
                AND settled.id = exclusion.settled_revision_id
              WHERE exclusion.supplier_id = ? AND exclusion.run_id = ?
                AND exclusion.lifted_at IS NULL
                AND (exclusion.settled_revision_id IS NULL OR settled.status = "approved")
              ORDER BY employee.full_name, exclusion.id'
        );
        $stmt->execute([$supplierId, $runId]);

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'employee_id' => (int) $row['employee_id'],
            'full_name' => (string) $row['full_name'],
            'reason' => (string) $row['reason'],
            'excluded_at' => (string) $row['excluded_at'],
            'excluded_by' => $row['excluded_by'] === null ? null : (int) $row['excluded_by'],
            'excluded_by_name' => $row['excluded_by_name'] === null ? null : (string) $row['excluded_by_name'],
            'excluded_revision_no' => (int) $row['excluded_revision_no'],
            'active' => $row['settled_revision_id'] === null,
            'settled_revision_no' => $row['settled_revision_no'] === null ? null : (int) $row['settled_revision_no'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Po obnově podkladů odemkne vstupy vztahů, které nová revize už nezná.
     *
     * Vztah, který po zámku z běhu vypadl (nenastoupil, ukončený, přesunutý),
     * měl vstupy zamčené předchozí revizí a nová revize je nepustila: hláška
     * „vstupy zrušte" nešla provést a pomohlo až zrušení běhu a nové zadání
     * výjimek. Odemyká se jen to, co zamkla některá revize tohoto běhu,
     * a nic, co drží jiný běh téhož období (stejná podmínka jako
     * {@see unlockInputsForCorrection()}).
     */
    public function unlockInputsOutsideRevision(
        int $supplierId,
        int $runId,
        int $revisionId,
        string $periodStart,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_inputs input
                SET input.status = "approved",
                    input.row_version = input.row_version + 1
              WHERE input.supplier_id = ?
                AND input.period_start = ?
                AND input.status = "locked"
                AND EXISTS (
                      SELECT 1
                        FROM payroll_run_revisions own
                        JOIN payroll_run_employments frozen
                          ON frozen.supplier_id = own.supplier_id
                         AND frozen.revision_id = own.id
                       WHERE own.supplier_id = input.supplier_id
                         AND own.run_id = ?
                         AND own.id <> ?
                         AND frozen.employment_id = input.employment_id
                         AND frozen.period_start = input.period_start
                    )
                AND NOT EXISTS (
                      SELECT 1
                        FROM payroll_run_employments current_frozen
                       WHERE current_frozen.supplier_id = input.supplier_id
                         AND current_frozen.revision_id = ?
                         AND current_frozen.employment_id = input.employment_id
                    )
                AND NOT EXISTS (
                      SELECT 1
                        FROM payroll_run_revisions approved
                        JOIN payroll_run_employments frozen
                          ON frozen.supplier_id = approved.supplier_id
                         AND frozen.revision_id = approved.id
                       WHERE approved.supplier_id = input.supplier_id
                         AND approved.run_id = ?
                         AND approved.status = "approved"
                         AND frozen.employment_id = input.employment_id
                         AND frozen.period_start = input.period_start
                    )
                AND NOT EXISTS (
                      SELECT 1
                        FROM payroll_runs other
                        JOIN payroll_run_revisions held
                          ON held.supplier_id = other.supplier_id
                         AND held.run_id = other.id
                        JOIN payroll_run_employments frozen
                          ON frozen.supplier_id = held.supplier_id
                         AND frozen.revision_id = held.id
                       WHERE other.supplier_id = input.supplier_id
                         AND other.period_start = input.period_start
                         AND other.id <> ?
                         AND frozen.employment_id = input.employment_id
                         AND frozen.period_start = input.period_start
                         AND (held.status = "approved"
                              OR (other.status <> "cancelled"
                                  AND held.status IN ("snapshot", "calculated", "reviewed")))
                    )'
        );
        $stmt->execute([
            $supplierId,
            $periodStart,
            $runId,
            $revisionId,
            $revisionId,
            $runId,
            $runId,
        ]);

        return $stmt->rowCount();
    }

    /**
     * @param array<string,mixed> $result
     */
    public function saveCalculation(
        int $supplierId,
        int $revisionId,
        array $result,
        int $actorUserId,
    ): void {
        $json = CanonicalJson::encode($result);
        $hash = hash('sha256', $json);
        $updateRevision = $this->db->pdo()->prepare(
            'UPDATE payroll_run_revisions
                SET status = "calculated",
                    result_snapshot_json = ?,
                    result_snapshot_hash = ?,
                    calculated_by = ?,
                    calculated_at = NOW(),
                    reviewed_by = NULL,
                    reviewed_at = NULL
              WHERE supplier_id = ? AND id = ?
                AND status IN ("snapshot", "calculated", "reviewed")'
        );
        $updateRevision->execute([
            $json,
            $hash,
            $actorUserId,
            $supplierId,
            $revisionId,
        ]);
        if ($updateRevision->rowCount() !== 1) {
            throw new \DomainException('Revizi nelze v aktuálním stavu přepočítat.');
        }
        // Součty do souhrnu běhu, jen patří-li souhrn této revizi (jinak se
        // v seznamu dál čtou ze snímku, viz SUMMARY_IS_CURRENT).
        $totals = is_array($result['totals'] ?? null) ? $result['totals'] : [];
        $this->db->pdo()->prepare(
            'UPDATE payroll_runs run
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = run.supplier_id
                AND revision.run_id = run.id
                SET run.summary_cash_payable_minor = ?,
                    run.summary_enforcement_withheld_minor = ?,
                    run.summary_payable_after_enforcement_minor = ?
              WHERE revision.supplier_id = ? AND revision.id = ?
                AND ' . self::SUMMARY_IS_CURRENT
        )->execute([
            self::summaryMinor($totals, 'cash_payable_minor'),
            self::summaryMinor($totals, 'enforcement_withheld_minor'),
            self::summaryMinor($totals, 'payable_after_enforcement_minor'),
            $supplierId,
            $revisionId,
        ]);

        $employmentUpdate = $this->db->pdo()->prepare(
            'UPDATE payroll_run_employments
                SET result_json = ?, result_hash = ?, status = "calculated"
              WHERE supplier_id = ? AND revision_id = ? AND employment_id = ?'
        );
        $personUpdate = $this->db->pdo()->prepare(
            'UPDATE payroll_run_persons
                SET result_json = ?, result_hash = ?, status = "calculated",
                    ' . implode(', ', array_map(
                        static fn (string $column): string => $column . ' = ?',
                        PayrollRunPersonSummary::COLUMNS,
                    )) . '
              WHERE supplier_id = ? AND revision_id = ? AND employee_id = ?'
        );
        foreach ($result['people'] ?? [] as $person) {
            if (!is_array($person)) {
                throw new \UnexpectedValueException('Výsledek osoby není platný.');
            }
            foreach ($person['employments'] ?? [] as $employment) {
                if (!is_array($employment)) {
                    throw new \UnexpectedValueException('Výsledek vztahu není platný.');
                }
                $employmentJson = CanonicalJson::encode($employment);
                $employmentUpdate->execute([
                    $employmentJson,
                    hash('sha256', $employmentJson),
                    $supplierId,
                    $revisionId,
                    (int) $employment['employment_id'],
                ]);
                /*
                 * `rowCount()` u MySQL vrací ZMĚNĚNÉ řádky, ne nalezené
                 * (`PDO::MYSQL_ATTR_FOUND_ROWS` se nezapíná — přepnout ho
                 * globálně by změnilo sémantiku každého UPDATE v aplikaci).
                 * Přepočet, který dá tentýž výsledek, tedy nezmění nic a vrátí
                 * nulu — a to je NORMÁLNÍ stav: `calculate` běží nad zmrazeným
                 * snímkem, takže opakované spuštění beze změny vstupů má stejný
                 * výsledek vyjít. Hláška „výsledek se nepodařilo uložit" na to
                 * posílala účetní hledat chybu, která žádná nebyla.
                 *
                 * Chyba je až víc než jeden dotčený řádek: to by znamenalo, že
                 * klíč nerozlišuje revizi a vztah.
                 */
                if ($employmentUpdate->rowCount() > 1) {
                    throw new \RuntimeException('Výsledek vztahu se uložil víc než jednou.');
                }
            }
            $personJson = CanonicalJson::encode($person);
            $personUpdate->execute([
                $personJson,
                hash('sha256', $personJson),
                ...array_values(PayrollRunPersonSummary::fromResult($person)),
                $supplierId,
                $revisionId,
                (int) $person['employee_id'],
            ]);
            // Totéž co u vztahu výš: nula znamená „shodný výsledek", ne chybu.
            if ($personUpdate->rowCount() > 1) {
                throw new \RuntimeException('Výsledek osoby se uložil víc než jednou.');
            }
        }
    }

    public function markRevisionReviewed(
        int $supplierId,
        int $revisionId,
        int $actorUserId,
    ): void {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_run_revisions
                SET status = "reviewed", reviewed_by = ?, reviewed_at = NOW()
              WHERE supplier_id = ? AND id = ? AND status = "calculated"'
        );
        $stmt->execute([$actorUserId, $supplierId, $revisionId]);
        if ($stmt->rowCount() !== 1) {
            throw new \DomainException('Revizi nelze označit za zkontrolovanou.');
        }
    }

    public function markRevisionApproved(
        int $supplierId,
        int $revisionId,
        int $actorUserId,
    ): void {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_run_revisions
                SET status = "approved", approved_by = ?, approved_at = NOW()
              WHERE supplier_id = ? AND id = ? AND status = "reviewed"'
        );
        $stmt->execute([$actorUserId, $supplierId, $revisionId]);
        if ($stmt->rowCount() !== 1) {
            throw new \DomainException('Revizi nelze schválit.');
        }
    }

    public function clearAbsenceCorrectionPending(int $supplierId, int $approvedRevisionId): int
    {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE payroll_run_revisions approving
               JOIN JSON_TABLE(approving.input_snapshot_json, '$.people[*].employments[*]' COLUMNS (
                   employment_id BIGINT PATH '$.employment.id',
                   NESTED PATH '$.cancelled_absence_versions[*]' COLUMNS (
                       absence_id BIGINT PATH '$.id', absence_version INT PATH '$.row_version'
                   )
               )) proof
               JOIN payroll_absences absence
                 ON absence.supplier_id = approving.supplier_id AND absence.id = proof.absence_id
                AND absence.employment_id = proof.employment_id AND absence.row_version = proof.absence_version
                SET absence.correction_pending = 0,
                    absence.row_version = absence.row_version + 1
              WHERE approving.supplier_id = ? AND approving.id = ? AND approving.status = 'approved'
                AND absence.status = 'cancelled' AND absence.correction_pending = 1
                AND NOT EXISTS (
                    SELECT 1
                      FROM payroll_runs affected_run
                      JOIN payroll_run_revisions affected_revision
                        ON affected_revision.supplier_id = affected_run.supplier_id
                       AND affected_revision.run_id = affected_run.id
                       AND affected_revision.status IN ('approved', 'superseded')
                      JOIN JSON_TABLE(affected_revision.input_snapshot_json, '$.people[*].employments[*]' COLUMNS (
                          employment_id BIGINT PATH '$.employment.id',
                          NESTED PATH '$.absences[*]' COLUMNS (absence_id BIGINT PATH '$.id')
                      )) original
                        ON original.employment_id = absence.employment_id AND original.absence_id = absence.id
                     WHERE affected_run.supplier_id = absence.supplier_id
                       AND affected_run.run_kind = 'calculated' AND affected_run.status <> 'cancelled'
                       AND affected_run.period_start BETWEEN DATE_FORMAT(absence.date_from, '%Y-%m-01')
                                                         AND absence.date_to
                       AND NOT EXISTS (
                           SELECT 1
                             FROM payroll_runs fixed_run
                             JOIN payroll_run_revisions fixed_revision
                               ON fixed_revision.supplier_id = fixed_run.supplier_id
                              AND fixed_revision.run_id = fixed_run.id
                              AND fixed_revision.status IN ('approved', 'superseded')
                             JOIN JSON_TABLE(fixed_revision.input_snapshot_json, '$.people[*].employments[*]' COLUMNS (
                                 employment_id BIGINT PATH '$.employment.id',
                                 NESTED PATH '$.cancelled_absence_versions[*]' COLUMNS (
                                     absence_id BIGINT PATH '$.id', absence_version INT PATH '$.row_version'
                                 )
                             )) correction
                               ON correction.employment_id = absence.employment_id
                              AND correction.absence_id = absence.id AND correction.absence_version = absence.row_version
                            WHERE fixed_run.supplier_id = affected_run.supplier_id
                              AND fixed_run.period_start = affected_run.period_start
                              AND fixed_run.run_kind = 'calculated' AND fixed_run.status <> 'cancelled'
                       )
                )",
        );
        $stmt->execute([$supplierId, $approvedRevisionId]);

        return $stmt->rowCount();
    }

    /**
     * Zrušené absence s příznakem čekající opravy, které už žádná platná mzda neobsahuje.
     *
     * Rozhoduje snímek platné schválené revize: dokud v něm absence je, mzda ji
     * započítala a oprava teprve přijde. Není-li v žádném, oprava už proběhla, nebo
     * nebylo co opravovat (převzatý měsíc). Snímky pořízené před zavedením
     * `cancelled_absence_versions` jiný důkaz nemají, {@see clearAbsenceCorrectionPending()}
     * je proto nezhasne.
     *
     * @return list<array{id:int,supplier_id:int,absence_type:string,date_from:string,date_to:string,row_version:int}>
     */
    public function settledAbsenceCorrections(?int $supplierId = null): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT absence.id, absence.supplier_id, absence.absence_type,
                    absence.date_from, absence.date_to, absence.row_version
               FROM payroll_absences absence
              WHERE absence.status = 'cancelled' AND absence.correction_pending = 1
                AND (? IS NULL OR absence.supplier_id = ?)
                AND EXISTS (
                    SELECT 1 FROM payroll_runs run
                      JOIN payroll_run_revisions revision
                        ON revision.supplier_id = run.supplier_id AND revision.run_id = run.id
                       AND revision.status = 'approved'
                     WHERE run.supplier_id = absence.supplier_id AND run.status <> 'cancelled'
                       AND run.period_start BETWEEN DATE_FORMAT(absence.date_from, '%Y-%m-01') AND absence.date_to
                )
                AND NOT EXISTS (
                    SELECT 1 FROM payroll_runs run
                      JOIN payroll_run_revisions revision
                        ON revision.supplier_id = run.supplier_id AND revision.run_id = run.id
                       AND revision.status = 'approved'
                      JOIN JSON_TABLE(revision.input_snapshot_json, '$.people[*].employments[*]' COLUMNS (
                          employment_id BIGINT PATH '$.employment.id',
                          NESTED PATH '$.absences[*]' COLUMNS (absence_id BIGINT PATH '$.id')
                      )) included
                        ON included.employment_id = absence.employment_id AND included.absence_id = absence.id
                     WHERE run.supplier_id = absence.supplier_id AND run.run_kind = 'calculated'
                       AND run.status <> 'cancelled'
                       AND run.period_start BETWEEN DATE_FORMAT(absence.date_from, '%Y-%m-01') AND absence.date_to
                )
              ORDER BY absence.supplier_id, absence.date_from, absence.id",
        );
        $stmt->execute([$supplierId, $supplierId]);

        return array_map(static fn (array $row): array => [
            ...$row,
            'id' => (int) $row['id'],
            'supplier_id' => (int) $row['supplier_id'],
            'row_version' => (int) $row['row_version'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function clearSettledAbsenceCorrection(int $supplierId, int $absenceId, int $rowVersion): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE payroll_absences
                SET correction_pending = 0, row_version = row_version + 1
              WHERE supplier_id = ? AND id = ? AND row_version = ?
                AND status = 'cancelled' AND correction_pending = 1",
        );
        $stmt->execute([$supplierId, $absenceId, $rowVersion]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Starší schválené revize téhož běhu se schválením nové ODSUNOU.
     *
     * Bez toho existovaly po opravné revizi DVĚ revize ve stavu `approved`
     * a generátor dokumentů si mohl vybrat kteroukoli — zaměstnanec pak dostal
     * předkorekční výplatní pásku, přestože účetnictví i JMHZ už jely z nové.
     * Stav `superseded` byl v ENUM od začátku, jen ho nikdo nenastavoval.
     *
     * Už vydané dokumenty tím platit nepřestávají: visí na `revision_id`
     * a čtou se z archivu vygenerovaných dokumentů, ne přes tenhle stav.
     * Odsunutá revize je jen zdroj, ze kterého se nesmí generovat NOVÉ.
     *
     * @return int počet odsunutých revizí
     */
    public function supersedePreviousApprovedRevisions(
        int $supplierId,
        int $runId,
        int $approvedRevisionId,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_run_revisions previous
               JOIN payroll_run_revisions approved
                 ON approved.supplier_id = previous.supplier_id
                AND approved.run_id = previous.run_id
                AND approved.id = ?
                AND approved.status = "approved"
                SET previous.status = "superseded",
                    previous.superseded_at = NOW(),
                    previous.superseded_by_revision_id = approved.id
              WHERE previous.supplier_id = ?
                AND previous.run_id = ?
                AND previous.id <> approved.id
                AND previous.revision_no < approved.revision_no
                AND previous.status = "approved"'
        );
        $stmt->execute([$approvedRevisionId, $supplierId, $runId]);

        return $stmt->rowCount();
    }

    /** @return array<string,mixed> */
    public function updateRun(
        int $supplierId,
        int $runId,
        int $expectedVersion,
        string $status,
        ?int $currentRevisionNo,
        int $actorUserId,
    ): array {
        $revisionSql = $currentRevisionNo === null
            ? ''
            : ', current_revision_no = ?';
        $params = [$status];
        if ($currentRevisionNo !== null) {
            $params[] = $currentRevisionNo;
        }
        $params = [
            ...$params,
            $actorUserId,
            $supplierId,
            $runId,
            $expectedVersion,
        ];
        $stmt = $this->db->pdo()->prepare(
            'UPDATE payroll_runs
                SET status = ?' . $revisionSql . ',
                    updated_by = ?,
                    row_version = row_version + 1
              WHERE supplier_id = ? AND id = ? AND row_version = ?'
        );
        $stmt->execute($params);
        if ($stmt->rowCount() !== 1) {
            $current = $this->find($supplierId, $runId);
            throw new PayrollRunConflictException(
                $current === null ? 0 : (int) $current['row_version'],
            );
        }
        return $this->find($supplierId, $runId)
            ?? throw new \RuntimeException('Aktualizovaný mzdový běh nebyl nalezen.');
    }

    /**
     * @param array<string,mixed> $metadata
     */
    public function insertEvent(
        int $supplierId,
        int $runId,
        ?int $revisionId,
        string $eventType,
        ?string $fromStatus,
        ?string $toStatus,
        ?int $actorUserId,
        ?string $reason,
        array $metadata,
    ): int {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_events
                (supplier_id, run_id, revision_id, event_type, from_status,
                 to_status, actor_user_id, reason, metadata_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $supplierId,
            $runId,
            $revisionId,
            $eventType,
            $fromStatus,
            $toStatus,
            $actorUserId,
            $reason,
            CanonicalJson::encode($metadata),
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * @param array<string,mixed> $result
     */
    public function insertCommandReceipt(
        int $supplierId,
        int $runId,
        ?int $revisionId,
        string $commandName,
        string $keyHashBinary,
        string $requestHash,
        int $expectedVersion,
        string $fromStatus,
        string $toStatus,
        array $result,
        int $actorUserId,
    ): void {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO payroll_run_commands
                (supplier_id, run_id, revision_id, command_name,
                 idempotency_key_hash, request_hash, expected_row_version,
                 from_status, to_status, result_json, actor_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $supplierId,
            $runId,
            $revisionId,
            $commandName,
            $keyHashBinary,
            $requestHash,
            $expectedVersion,
            $fromStatus,
            $toStatus,
            CanonicalJson::encode($result),
            $actorUserId,
        ]);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castRun(array $row): array
    {
        foreach ([
            'id',
            'supplier_id',
            'office_scope_id',
            'current_revision_no',
            'row_version',
        ] as $field) {
            $row[$field] = (int) $row[$field];
        }
        foreach (['office_id', 'created_by', 'updated_by'] as $field) {
            $row[$field] = $row[$field] === null ? null : (int) $row[$field];
        }
        // Uložený souhrn je vnitřní zrychlení seznamu, ne údaj běhu.
        foreach (self::SUMMARY_COLUMNS as $field) {
            unset($row[$field]);
        }
        unset($row['period_slot']);
        return $row;
    }

    /** @param array<string,mixed> $totals */
    private static function summaryMinor(array $totals, string $key): ?int
    {
        $value = $totals[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castRevision(array $row): array
    {
        foreach (['id', 'supplier_id', 'run_id', 'revision_no'] as $field) {
            $row[$field] = (int) $row[$field];
        }
        foreach ([
            'previous_revision_id',
            'calculated_by',
            'reviewed_by',
            'approved_by',
        ] as $field) {
            $row[$field] = $row[$field] === null ? null : (int) $row[$field];
        }
        foreach (['input_snapshot_json', 'result_snapshot_json'] as $field) {
            $row[str_replace('_json', '', $field)] = $row[$field] === null
                ? null
                : json_decode(
                    (string) $row[$field],
                    true,
                    flags: JSON_THROW_ON_ERROR,
                );
        }
        unset($row['idempotency_key_hash']);
        return $row;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function castRevisionSummary(array $row): array
    {
        foreach (['id', 'supplier_id', 'run_id', 'revision_no'] as $field) {
            $row[$field] = (int) $row[$field];
        }
        foreach ([
            'previous_revision_id',
            'calculated_by',
            'reviewed_by',
            'approved_by',
        ] as $field) {
            $row[$field] = $row[$field] === null ? null : (int) $row[$field];
        }
        foreach (['has_input_snapshot', 'has_result_snapshot'] as $field) {
            $row[$field] = (bool) (int) $row[$field];
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{
     *   id:int,
     *   revision_no:int,
     *   previous_revision_id:?int,
     *   revision_kind:string,
     *   status:string,
     *   created_at:string,
     *   calculated_at:?string,
     *   reviewed_at:?string,
     *   approved_at:?string,
     *   ruleset_manifest_hash:string,
     *   input_snapshot_hash:string,
     *   result_snapshot_hash:?string,
     *   totals:array<string,?int>,
     *   diff_from_previous:?array<string,mixed>
     * }
     */
    private static function castHistoryRevision(array $row): array
    {
        $diff = self::historyDiff($row);

        return [
            'id' => (int) $row['id'],
            'revision_no' => (int) $row['revision_no'],
            'previous_revision_id' => $row['previous_revision_id'] === null
                ? null
                : (int) $row['previous_revision_id'],
            'revision_kind' => (string) $row['revision_kind'],
            'status' => (string) $row['status'],
            'created_at' => (string) $row['created_at'],
            'calculated_at' => $row['calculated_at'],
            'reviewed_at' => $row['reviewed_at'],
            'approved_at' => $row['approved_at'],
            'ruleset_manifest_hash' => (string) $row['ruleset_manifest_hash'],
            'input_snapshot_hash' => (string) $row['input_snapshot_hash'],
            'result_snapshot_hash' => $row['result_snapshot_hash'],
            'totals' => [
                'cash_payable_minor' => self::nullableMinor(
                    $row['diff_cash_payable_after'],
                ),
                'enforcement_withheld_minor' => self::nullableMinor(
                    $row['diff_enforcement_withheld_after'],
                ),
                'payable_after_enforcement_minor' => self::nullableMinor(
                    $row['diff_payable_after_enforcement_after'],
                ),
            ],
            'diff_from_previous' => $diff,
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed>|null */
    private static function historyDiff(array $row): ?array
    {
        if ($row['diff_parent_revision_id'] === null) {
            return null;
        }

        return [
            'input_changed' =>
                $row['input_snapshot_hash'] !== $row['diff_parent_input_snapshot_hash'],
            'ruleset_changed' =>
                $row['ruleset_manifest_hash'] !== $row['diff_parent_ruleset_manifest_hash'],
            'result_changed' =>
                $row['result_snapshot_hash'] !== $row['diff_parent_result_snapshot_hash'],
            'totals' => [
                'cash_payable_minor' => self::historyTotal(
                    $row['diff_cash_payable_before'],
                    $row['diff_cash_payable_after'],
                ),
                'enforcement_withheld_minor' => self::historyTotal(
                    $row['diff_enforcement_withheld_before'],
                    $row['diff_enforcement_withheld_after'],
                ),
                'payable_after_enforcement_minor' => self::historyTotal(
                    $row['diff_payable_after_enforcement_before'],
                    $row['diff_payable_after_enforcement_after'],
                ),
            ],
        ];
    }

    /** @return array{before:?int,after:?int,delta:?int} */
    private static function historyTotal(mixed $before, mixed $after): array
    {
        $before = self::nullableMinor($before);
        $after = self::nullableMinor($after);

        return [
            'before' => $before,
            'after' => $after,
            'delta' => $before === null || $after === null ? null : $after - $before,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function historyEvents(int $supplierId, int $runId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT event.id, event.revision_id, event.event_type, event.from_status,
                    event.to_status, event.reason, actor.name AS actor_name,
                    event.created_at
               FROM payroll_run_events event
          LEFT JOIN users actor ON actor.id = event.actor_user_id
              WHERE event.supplier_id = ? AND event.run_id = ?
              ORDER BY event.id',
        );
        $stmt->execute([$supplierId, $runId]);

        return array_values(array_map(
            static function (array $row): array {
                $row['id'] = (int) $row['id'];
                $row['revision_id'] = $row['revision_id'] === null
                    ? null
                    : (int) $row['revision_id'];

                return $row;
            },
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        ));
    }

    private static function supportsPaymentMaterialization(mixed $snapshot): bool
    {
        if (!is_array($snapshot) || array_is_list($snapshot)
            || ($snapshot['schema_version'] ?? null) !== self::INPUT_SCHEMA_WITH_PAYOUTS
        ) {
            return false;
        }
        $people = $snapshot['people'] ?? null;
        if (!is_array($people) || !array_is_list($people)) {
            return false;
        }
        foreach ($people as $person) {
            if (!is_array($person) || array_is_list($person)
                || !array_key_exists('payout_accounts', $person)
                || !is_array($person['payout_accounts'])
                || !array_is_list($person['payout_accounts'])
            ) {
                return false;
            }
        }

        return true;
    }
}
