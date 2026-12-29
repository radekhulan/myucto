<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Import\Jmhz\JmhzExternalSubmissionStore;
use MyInvoice\Service\Payroll\Run\PayrollSnapshotHealthInsurers;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionBridgeService;
use PDO;

/**
 * Podklad pro měsíční AGENDOVÉ povinnosti: mzdové běhy období, které už mají
 * schválenou revizi, a pojišťovny, kterých se to období týká.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * Proč se nečte celý vstupní snímek
 * ═══════════════════════════════════════════════════════════════════════════
 * `input_snapshot_json` nese zákonnou evidenci VŠECH lidí běhu — u firmy
 * s pěti sty zaměstnanci megabajty osobních údajů. Potřebné jsou z toho tři
 * číslice na osobu, takže je vytáhne MariaDB stejnou cestou, jakou v PHP
 * prochází {@see PayrollSnapshotHealthInsurers::fromSnapshot()}; obě strany
 * pak výsledek proženou týmž {@see PayrollSnapshotHealthInsurers::normalize()},
 * aby se pravidlo „kód je trojmístný řetězec" nedalo obejít ani z jedné.
 *
 * Čte se jen snímek JEDNÉ revize každého běhu dotázaného období. Historie
 * firmy do dotazu nevstupuje: přehled podání ho volá při každém otevření.
 *
 * Revize se bere NEJVYŠŠÍ SCHVÁLENÁ (`approved`/`superseded`) — tatáž volba
 * jako {@see PayrollRunRepository::latestApprovedRevision()}: opravná revize
 * odsune předchozí do `superseded`, ale ta pořád jednou schválená byla, takže
 * pořadí podle `revision_no` zůstává správné.
 */
final class PayrollMonthlyAgendaDutyRepository
{
    public function __construct(private readonly Connection $db) {}

    /**
     * Běhy období se schválenou revizí — pro každý počet lidí ve snímku
     * a kódy jejich zdravotních pojišťoven.
     *
     * Zrušený běh se nevrací: povinnost z něj nevzniká.
     *
     * @return list<array{
     *   run_id:int,revision_id:int,person_count:int,office_ids:list<int>,insurer_codes:list<string>,insured_codes:?list<string>
     * }>
     */
    public function approvedRunsForPeriod(
        int $supplierId,
        string $periodStart,
    ): array {
        if (!$this->db->hasTable('payroll_run_revisions')) {
            return [];
        }
        // Nejdřív jen ÚZKÉ sloupce: běhy období (index firmy a období) a pořadí
        // jejich schválených revizí (index firmy, běhu a čísla revize). Megabajtový
        // snímek se čte až v druhém kroku, a to jedině u vybrané revize každého
        // běhu. Dřív CTE počítala JSON funkce nad schválenými revizemi CELÉ
        // historie firmy a období filtrovala až potom, takže přehled podání
        // zpomaloval s každým dalším měsícem. `STRAIGHT_JOIN` drží pořadí
        // (nejdřív výběr revizí, pak snímek podle klíče): u malé tabulky si
        // optimalizátor jinak vybral průchod všemi revizemi firmy i se snímky.
        $statement = $this->db->pdo()->prepare(
            'WITH approved AS (
                 SELECT run.id AS run_id,
                        revision.id AS revision_id,
                        ROW_NUMBER() OVER (
                            PARTITION BY run.id
                            ORDER BY revision.revision_no DESC
                        ) AS row_rank
                   FROM payroll_runs run
                   JOIN payroll_run_revisions revision
                     ON revision.supplier_id = run.supplier_id
                    AND revision.run_id = run.id
                  WHERE run.supplier_id = ?
                    AND run.period_start = ?
                    AND run.status <> "cancelled"
                    AND revision.status IN ("approved", "superseded")
             )
             SELECT approved.run_id,
                    approved.revision_id,
                    JSON_LENGTH(snapshot.input_snapshot_json, "$.people")
                        AS person_count,
                    JSON_EXTRACT(snapshot.input_snapshot_json, ?)
                        AS insurer_codes,
                    JSON_EXTRACT(snapshot.input_snapshot_json, "$.people[*].employments[*].employment.office_id")
                        AS office_ids,
                    health.id AS health_result_id,
                    JSON_EXTRACT(health.result_snapshot_json, "$.insurer_liabilities[*].insurer_code")
                        AS insured_codes
               FROM approved
      STRAIGHT_JOIN payroll_run_revisions snapshot
                 ON snapshot.supplier_id = ?
                AND snapshot.id = approved.revision_id
          LEFT JOIN payroll_statutory_results health
                 ON health.supplier_id = snapshot.supplier_id
                AND health.revision_id = snapshot.id
                AND health.calculation_kind = "health_insurance"
                AND health.result_status = "calculated"
              WHERE approved.row_rank = 1
              ORDER BY approved.run_id',
        );
        $statement->execute([
            $supplierId,
            $periodStart,
            PayrollSnapshotHealthInsurers::SNAPSHOT_JSON_PATH,
            $supplierId,
        ]);

        $rows = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = [
                'run_id' => (int) $row['run_id'],
                'revision_id' => (int) $row['revision_id'],
                'person_count' => (int) $row['person_count'],
                'office_ids' => array_values(array_unique(array_filter(
                    self::decodeCodes($row['office_ids']),
                    static fn (mixed $id): bool => is_int($id) && $id > 0,
                ))),
                'insurer_codes' => PayrollSnapshotHealthInsurers::normalize(
                    self::decodeCodes($row['insurer_codes']),
                ),
                // Pojišťovny se závazkem ve vypočteném zdravotním výsledku;
                // `null` = výsledek chybí a platí kódy ze snímku.
                'insured_codes' => $row['health_result_id'] === null
                    ? null
                    : PayrollSnapshotHealthInsurers::normalize(self::decodeCodes($row['insured_codes'])),
            ];
        }

        return $rows;
    }

    /** @return array<string,int> */
    public function activeJmhzSubmissions(int $supplierId, string $environment, string $periodStart): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT obligation.subject_reference, submission.id
               FROM payroll_obligations obligation
               JOIN payroll_submissions submission
                 ON submission.supplier_id = obligation.supplier_id
                AND submission.environment = obligation.environment
                AND submission.obligation_id = obligation.id
                AND submission.submission_kind = "regular"
                AND submission.status <> "cancelled_in_time"
              WHERE obligation.supplier_id = ?
                AND obligation.environment = ?
                AND obligation.period_start = ?
                AND obligation.agenda_code = ?
                AND obligation.regular_period_scope_on = obligation.period_start',
        );
        $statement->execute([$supplierId, $environment, $periodStart, JmhzSubmissionBridgeService::AGENDA_CODE]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Období (`RRRR-MM`) v rozsahu, která mají nezrušený běh se schválenou
     * revizí. Úzký dotaz bez snímku: hlídač termínů podle něj vybere měsíce,
     * u kterých má smysl číst {@see self::approvedRunsForPeriod()}.
     *
     * @return list<string>
     */
    public function approvedRunPeriods(
        int $supplierId,
        string $fromPeriodStart,
        string $toPeriodStart,
    ): array {
        if (!$this->db->hasTable('payroll_run_revisions')) {
            return [];
        }
        $statement = $this->db->pdo()->prepare(
            'SELECT DISTINCT DATE_FORMAT(run.period_start, "%Y-%m") AS period
               FROM payroll_runs run
              WHERE run.supplier_id = ?
                AND run.period_start >= ?
                AND run.period_start <= ?
                AND run.status <> "cancelled"
                AND EXISTS (
                    SELECT 1
                      FROM payroll_run_revisions revision
                     WHERE revision.supplier_id = run.supplier_id
                       AND revision.run_id = run.id
                       AND revision.status IN ("approved", "superseded")
                )
              ORDER BY period',
        );
        $statement->execute([$supplierId, $fromPeriodStart, $toPeriodStart]);

        return array_map(
            static fn (mixed $period): string => (string) $period,
            $statement->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    /**
     * Povinnosti agend v evidenci s počátkem období v rozsahu — tytéž dvojice
     * agenda + `subject_reference`, jaké si Měsíční přehled čte z evidence
     * za jeden měsíc. Zrušené se nevyřazují: o zrušené povinnosti mluví dál
     * pramen `submission` (viz {@see \MyInvoice\Service\Payroll\Submission\PayrollMonthlyAgendaDutyService}).
     *
     * @param list<string> $agendaCodes
     * @return list<array{agenda_code:string,subject_reference:string}>
     */
    public function registeredObligations(
        int $supplierId,
        string $environment,
        array $agendaCodes,
        string $fromPeriodStart,
        string $toPeriodStart,
    ): array {
        if ($agendaCodes === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($agendaCodes), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT obligation.agenda_code, obligation.subject_reference
               FROM payroll_obligations obligation
              WHERE obligation.supplier_id = ?
                AND obligation.environment = ?
                AND obligation.period_start >= ?
                AND obligation.period_start <= ?
                AND NOT (obligation.status = "cancelled" AND obligation.obligation_kind = "regular"
                         AND EXISTS (
                             SELECT 1 FROM payroll_submissions s
                              WHERE s.supplier_id = obligation.supplier_id AND s.obligation_id = obligation.id
                                AND s.environment = obligation.environment
                                AND s.submission_kind = "regular" AND s.status = "cancelled_in_time"
                                AND s.submitted_at IS NULL
                         ))
                AND obligation.agenda_code IN (' . $placeholders . ')',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $fromPeriodStart,
            $toPeriodStart,
            ...$agendaCodes,
        ]);

        return array_map(
            static fn (array $row): array => [
                'agenda_code' => (string) $row['agenda_code'],
                'subject_reference' => (string) $row['subject_reference'],
            ],
            $statement->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /**
     * Období (`RRRR-MM`), za která řádné měsíční hlášení podal předchozí
     * program nebo portál ČSSZ mimo MyÚčto a podání stále platí — převzatý
     * doklad (PAMICA, XML) i potvrzení účetní (`manual_attestation`). Totéž
     * pravidlo jako zákaz druhého řádného hlášení
     * ({@see JmhzExternalSubmissionStore::sentMonthly()}).
     *
     * Jen ostré prostředí: zkušební podání nic nepodává a předchozí program
     * testovací hlášení nevede.
     *
     * @param list<string> $periods
     * @return list<string>
     */
    public function externallyFiledMonthlyPeriods(int $supplierId, array $periods): array
    {
        if ($periods === [] || !$this->db->hasTable('payroll_external_jmhz_submissions')) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($periods), '?'));
        $statement = $this->db->pdo()->prepare(
            "SELECT DISTINCT s.period
               FROM payroll_external_jmhz_submissions s
              WHERE s.supplier_id = ? AND s.environment = 'production'
                AND s.document_kind = 'monthly'
                AND s.period IN (" . $placeholders . ")
                AND s.status = 'sent'
                AND (s.submission_type IS NULL OR s.submission_type <> 'S')
                " . JmhzExternalSubmissionStore::inForceSql('s', $this->db->hasTable('payroll_imported_jmhz_protocols')),
        );
        $statement->execute([$supplierId, ...$periods]);

        return array_map(
            static fn (mixed $period): string => (string) $period,
            $statement->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    /**
     * `JSON_EXTRACT` s hvězdičkou vrací JSON pole; když ve snímku neodpovídá
     * ani jedna osoba, vrací `NULL`. Nečitelná hodnota se bere jako prázdná —
     * hlásit povinnost pojišťovně, kterou jsme nepřečetli, by bylo horší než
     * ji nehlásit.
     *
     * @return list<mixed>
     */
    private static function decodeCodes(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }
        try {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? array_values($decoded) : [];
    }
}
