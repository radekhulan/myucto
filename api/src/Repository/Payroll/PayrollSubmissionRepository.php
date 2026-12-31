<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Payroll\PayrollYearCloseGuard;
use MyInvoice\Service\Payroll\Submission\PayrollAgendaGroupCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionStateMachine;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollEmployeeRegistrationDeadlinePolicy;
use PDO;

final class PayrollSubmissionRepository
{
    /**
     * Tvrdý strop stránky přehledu podání. Řádek je jedna povinnost období,
     * takže jich přibývá s počtem agend a pracovišť.
     */
    public const LIST_MAX_LIMIT = 200;

    public const LIST_DEFAULT_LIMIT = 50;

    /**
     * Zařazení agendy do skupiny, kterou ukazuje jeden panel.
     *
     * Klasifikace patří na SERVER, ne na frontend: přehled se stránkuje na
     * serveru, takže kdyby si panel skupinu filtroval až z přijaté stránky,
     * pager by počítal řádky obou agend a tabulka ukazovala jen některé —
     * čísla pod sebou by si odporovala.
     *
     * Samotný předpis ale nepatří ani sem: dřív to byl ručně psaný REGEXP,
     * který se rozešel s konstantami `AGENDA_CODE` (neuměl ročník v kódu).
     * Výraz proto staví {@see PayrollAgendaGroupCatalog} z týchž konstant,
     * které kódy zapisují.
     */
    private static function agendaGroupSql(): string
    {
        return PayrollAgendaGroupCatalog::sqlExpression(
            'obligation.agenda_code',
        );
    }

    /** @var list<string> */
    public const AGENDA_GROUPS = PayrollAgendaGroupCatalog::GROUPS;

    private const OVERVIEW_FROM =
        ' FROM payroll_obligations obligation
               JOIN payroll_submission_deadlines deadline
                 ON deadline.supplier_id = obligation.supplier_id
                AND deadline.environment = obligation.environment
                AND deadline.obligation_id = obligation.id
                AND deadline.deadline_kind = "regular"
               LEFT JOIN (
                    SELECT ranked.*
                      FROM (
                           SELECT submission.id, submission.supplier_id,
                                  submission.environment,
                                  submission.obligation_id,
                                  submission.status,
                                  -- Verze podání jde ven kvůli optimistickému zámku
                                  -- u zahození rozdělaného odeslání: bez ní by šlo
                                  -- zahodit podání, které se mezitím pohnulo.
                                  submission.row_version,
                                  submission.submission_kind,
                                  submission.channel,
                                  submission.submitted_at,
                                  submission.decided_at,
                                  ROW_NUMBER() OVER (
                                      PARTITION BY submission.supplier_id,
                                                   submission.environment,
                                                   submission.obligation_id
                                      ORDER BY submission.created_at DESC,
                                               submission.id DESC
                                  ) AS row_rank
                             FROM payroll_submissions submission
                            WHERE submission.supplier_id = ?
                              AND submission.environment = ?
                      ) ranked
                     WHERE ranked.row_rank = 1
               ) latest_submission
                 ON latest_submission.supplier_id = obligation.supplier_id
                AND latest_submission.environment = obligation.environment
                AND latest_submission.obligation_id = obligation.id
              WHERE obligation.supplier_id = ?
                AND obligation.environment = ?
                AND obligation.period_start <= ?
                AND obligation.period_end >= ?';

    private const OVERVIEW_ORDER =
        ' ORDER BY deadline.due_on ASC,
                       obligation.agenda_code ASC,
                       obligation.id ASC';

    private int $savepointSequence = 0;
    private readonly PayrollYearCloseGuard $yearClose;

    public function __construct(private readonly Connection $db)
    {
        $this->yearClose = new PayrollYearCloseGuard($db);
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        $savepoint = null;
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        } else {
            $savepoint = 'payroll_submission_' . ++$this->savepointSequence;
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            $result = $callback();
            if ($ownsTransaction) {
                $pdo->commit();
            } elseif ($savepoint !== null) {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }

            return $result;
        } catch (\Throwable $exception) {
            if (TransactionFailure::rollbackIfAborted($pdo, $exception)) {
                throw $exception;
            }
            if ($ownsTransaction) {
                $pdo->rollBack();
            } elseif ($savepoint !== null) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $exception;
        }
    }

    public function lockSupplier(int $supplierId): bool
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT id FROM supplier WHERE id = ? FOR UPDATE',
        );
        $statement->execute([$supplierId]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * Stránka přehledu podání i s celkovým počtem.
     *
     * Dřív měl dotaz natvrdo `LIMIT 200` a odpověď hlásila jako `total` počet
     * řádků PO oříznutí. Číslo tedy vypadalo jako pravda, ale bylo to jen
     * „kolik se vešlo" — a povinnosti za hranicí nešlo ani spočítat, ani
     * zobrazit.
     *
     * @return array{items:list<array{
     *   id:int,environment:string,agenda_code:string,subject_type:string,
     *   subject_reference:string,period_start:string,period_end:string,
     *   obligation_kind:string,preferred_channel:string,status:string,
     *   row_version:int,source_event_type:string,source_event_reference:string,
     *   agenda_group:string,earliest_submission_on:string,due_on:string,
     *   calendar_basis:string,latest_submission:?array{
     *     id:int,status:string,submission_kind:string,channel:string,
     *     submitted_at:?string,decided_at:?string
     *   }
     * }>,total:int}
     */
    public function listOverview(
        int $supplierId,
        string $environment,
        string $periodStart,
        string $periodEnd,
        int $limit = self::LIST_DEFAULT_LIMIT,
        int $offset = 0,
        ?string $agendaGroup = null,
    ): array {
        // Strop se klampuje i tady, ne jen na HTTP hranici.
        $limit = max(1, min(self::LIST_MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $filter = self::agendaFilter($agendaGroup);
        $params = self::overviewParams(
            $supplierId,
            $environment,
            $periodStart,
            $periodEnd,
            $agendaGroup,
        );

        $countStatement = $this->db->pdo()->prepare(
            'SELECT COUNT(*)' . self::OVERVIEW_FROM . $filter,
        );
        $countStatement->execute($params);
        $total = (int) $countStatement->fetchColumn();

        $statement = $this->db->pdo()->prepare(
            'SELECT obligation.id, obligation.environment,
                    obligation.agenda_code, obligation.subject_type,
                    obligation.subject_reference, obligation.period_start,
                    obligation.period_end, obligation.obligation_kind,
                    obligation.preferred_channel, obligation.status,
                    obligation.row_version,
                    obligation.source_event_type,
                    obligation.source_event_reference,
                    ' . self::agendaGroupSql() . ' AS agenda_group,
                    deadline.earliest_submission_on, deadline.due_on,
                    deadline.calendar_basis,
                    latest_submission.id AS submission_id,
                    latest_submission.status AS submission_status,
                    latest_submission.row_version AS submission_row_version,
                    latest_submission.submission_kind,
                    latest_submission.channel AS submission_channel,
                    latest_submission.submitted_at,
                    latest_submission.decided_at,
                    ' . self::LATEST_REJECTION_SETTLED_SQL . ' AS rejection_settled'
            . self::OVERVIEW_FROM
            . $filter
            . self::OVERVIEW_ORDER
            . ' LIMIT ' . $limit . ' OFFSET ' . $offset,
        );
        $statement->execute($params);

        $result = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $row = self::associativeRow($row, 'přehled mzdových podání');
            $submissionId = self::nullableInteger($row, 'submission_id');
            $result[] = [
                'id' => self::integer($row, 'id'),
                'environment' => self::string($row, 'environment'),
                'agenda_code' => self::string($row, 'agenda_code'),
                'subject_type' => self::string($row, 'subject_type'),
                'subject_reference' => self::string(
                    $row,
                    'subject_reference',
                ),
                'period_start' => self::string($row, 'period_start'),
                'period_end' => self::string($row, 'period_end'),
                'obligation_kind' => self::string($row, 'obligation_kind'),
                'preferred_channel' => self::string(
                    $row,
                    'preferred_channel',
                ),
                'status' => self::string($row, 'status'),
                'row_version' => self::integer($row, 'row_version'),
                'source_event_type' => self::string($row, 'source_event_type'),
                'source_event_reference' => self::string($row, 'source_event_reference'),
                'agenda_group' => self::string($row, 'agenda_group'),
                'earliest_submission_on' => self::string(
                    $row,
                    'earliest_submission_on',
                ),
                'due_on' => self::string($row, 'due_on'),
                'calendar_basis' => self::string($row, 'calendar_basis'),
                'rejection_settled' => self::integer($row, 'rejection_settled') === 1,
                'latest_submission' => $submissionId === null
                    ? null
                    : [
                        'id' => $submissionId,
                        'status' => self::string($row, 'submission_status'),
                        'row_version' => self::integer($row, 'submission_row_version'),
                        'submission_kind' => self::string(
                            $row,
                            'submission_kind',
                        ),
                        'channel' => self::string(
                            $row,
                            'submission_channel',
                        ),
                        'submitted_at' => self::nullableString(
                            $row,
                            'submitted_at',
                        ),
                        'decided_at' => self::nullableString(
                            $row,
                            'decided_at',
                        ),
                    ],
            ];
        }

        return ['items' => $result, 'total' => $total];
    }

    /**
     * Lehká projekce CELÉHO filtrovaného rozsahu pro souhrny.
     *
     * Souhrny nad stránkou by lhaly stejně jako dřívější `total`: „kolik toho
     * je po termínu" nesmí záviset na tom, kde je uživatel v seznamu. Tenhle
     * dotaz proto stránku ignoruje, ale nese jen čtyři pole, která posouzení
     * termínu potřebuje — ne celý zobrazovaný řádek.
     *
     * @return list<array{
     *   status:string,earliest_submission_on:string,due_on:string,
     *   submission_status:?string
     * }>
     */
    /**
     * Nejstarší období (`RRRR-MM`) s nesplněnou řádnou povinností některé
     * z daných agend v okně `[$fromPeriodStart, $toPeriodStart]`, jinak `null`.
     * Slouží k volbě výchozího měsíce Měsíčního přehledu.
     *
     * @param list<string> $agendaCodes
     */
    public function oldestOpenRegularPeriod(
        int $supplierId,
        string $environment,
        array $agendaCodes,
        string $fromPeriodStart,
        string $toPeriodStart,
    ): ?string {
        if ($agendaCodes === []) {
            return null;
        }
        $placeholders = implode(', ', array_fill(0, count($agendaCodes), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT MIN(period_start)
               FROM payroll_obligations
              WHERE supplier_id = ?
                AND environment = ?
                AND obligation_kind = "regular"
                AND status NOT IN ("fulfilled", "cancelled")
                AND agenda_code IN (' . $placeholders . ')
                AND period_start BETWEEN ? AND ?',
        );
        $statement->execute([
            $supplierId,
            $environment,
            ...$agendaCodes,
            $fromPeriodStart,
            $toPeriodStart,
        ]);
        $value = $statement->fetchColumn();

        return is_string($value) && $value !== '' ? substr($value, 0, 7) : null;
    }

    public function overviewSummaryRows(
        int $supplierId,
        string $environment,
        string $periodStart,
        string $periodEnd,
        ?string $agendaGroup = null,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT obligation.status, obligation.agenda_code, obligation.subject_reference,
                    deadline.earliest_submission_on, deadline.due_on,
                    latest_submission.status AS submission_status'
            . self::OVERVIEW_FROM
            . self::agendaFilter($agendaGroup),
        );
        $statement->execute(self::overviewParams(
            $supplierId,
            $environment,
            $periodStart,
            $periodEnd,
            $agendaGroup,
        ));

        $rows = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $row = self::associativeRow($row, 'souhrn mzdových podání');
            $rows[] = [
                'status' => self::string($row, 'status'),
                'agenda_code' => self::string($row, 'agenda_code'),
                'subject_reference' => self::string($row, 'subject_reference'),
                'earliest_submission_on' => self::string(
                    $row,
                    'earliest_submission_on',
                ),
                'due_on' => self::string($row, 'due_on'),
                'submission_status' => self::nullableString(
                    $row,
                    'submission_status',
                ),
            ];
        }

        return $rows;
    }

    private static function agendaFilter(?string $agendaGroup): string
    {
        return $agendaGroup === null
            ? ''
            : ' AND ' . self::agendaGroupSql() . ' = ?';
    }

    /** @return list<string> */
    private static function overviewParams(
        int $supplierId,
        string $environment,
        string $periodStart,
        string $periodEnd,
        ?string $agendaGroup,
    ): array {
        $params = [
            (string) $supplierId,
            $environment,
            (string) $supplierId,
            $environment,
            $periodEnd,
            $periodStart,
        ];
        if ($agendaGroup !== null) {
            $params[] = $agendaGroup;
        }

        return $params;
    }

    /**
     * @return array{
     *   id:int,due_on:string,status:string,row_version:int,
     *   request_fingerprint:string
     * }|null
     */
    public function findObligationByIdempotencyForUpdate(
        int $supplierId,
        string $idempotencyKeyHash,
        string $environment = 'production',
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT obligation.id, obligation.status,
                    obligation.row_version, obligation.request_fingerprint,
                    deadline.due_on
               FROM payroll_obligations obligation
               JOIN payroll_submission_deadlines deadline
                 ON deadline.supplier_id = obligation.supplier_id
                AND deadline.obligation_id = obligation.id
                AND deadline.deadline_kind = "regular"
              WHERE obligation.supplier_id = ?
                AND obligation.environment = ?
                AND obligation.idempotency_key_hash = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $environment, $idempotencyKeyHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'mzdovou povinnost');

        return [
            'id' => self::integer($row, 'id'),
            'due_on' => self::string($row, 'due_on'),
            'status' => self::string($row, 'status'),
            'row_version' => self::integer($row, 'row_version'),
            'request_fingerprint' => self::hash(
                $row,
                'request_fingerprint',
            ),
        ];
    }

    /**
     * Živá ŘÁDNÁ povinnost za dané období, tedy ta, kterou chrání
     * `uq_payroll_obligations_regular_period` (migrace 1731).
     *
     * Filtr se ZÁMĚRNĚ ptá na generovaný sloupec `regular_period_scope_on`
     * a nepřepisuje jeho podmínky do PHP: co je „živá řádná povinnost"
     * (druh, agenda, stav, výjimka pro starou duplicitu) definuje výhradně
     * schéma. Kdyby si to aplikace opsala, rozešlo by se to s klíčem a guard
     * by buď pouštěl, co klíč zamítne, nebo zamítal, co klíč pustí.
     *
     * @return array{id:int,status:string,period_start:string}|null
     */
    public function findLiveRegularObligationForUpdate(
        int $supplierId,
        string $environment,
        string $agendaCode,
        string $subjectReference,
        string $periodStart,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, status, period_start
               FROM payroll_obligations
              WHERE supplier_id = ?
                AND environment = ?
                AND agenda_code = ?
                AND subject_reference = ?
                AND regular_period_scope_on = ?
              ORDER BY id
              LIMIT 1
              FOR UPDATE',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $agendaCode,
            $subjectReference,
            $periodStart,
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'mzdovou povinnost');

        return [
            'id' => self::integer($row, 'id'),
            'status' => self::string($row, 'status'),
            'period_start' => self::string($row, 'period_start'),
        ];
    }

    public function lastWithdrawnSubmissionId(
        int $supplierId,
        string $environment,
        string $agendaCode,
        string $subjectReference,
        string $sourceEventReference,
        string $periodStart,
        string $submissionKind = 'regular',
        ?string $sourceHash = null,
    ): ?int {
        $statement = $this->db->pdo()->prepare(
            'SELECT s.id
               FROM payroll_obligations o
               JOIN payroll_submissions s ON s.obligation_id = o.id
                AND s.supplier_id = o.supplier_id AND s.environment = o.environment
              WHERE o.supplier_id = ? AND o.environment = ? AND o.agenda_code = ?
                AND o.subject_reference = ? AND o.source_event_reference = ? AND o.period_start = ?
                AND o.obligation_kind = ? AND o.status = "cancelled"
                AND s.submission_kind = o.obligation_kind AND s.status = "cancelled_in_time"
                AND s.submitted_at IS NULL'
                . ($sourceHash === null ? '' : ' AND s.source_snapshot_hash = ?')
                . ' ORDER BY s.id DESC LIMIT 1',
        );
        $statement->execute([
            $supplierId, $environment, $agendaCode, $subjectReference, $sourceEventReference, $periodStart,
            $submissionKind,
            ...($sourceHash === null ? [] : [$sourceHash]),
        ]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Řádná povinnost období, ke které ještě NIKDY nevzniklo podání.
     *
     * Povinnost se eviduje dřív, než se podání zmrazí. Když zmrazení neprojde
     * (katalog kontrol, datum), povinnost zůstane bez podání. Další příprava
     * z opravené revize ji musí převzít: jako „druhé řádné hlášení" by ji
     * pojistka období odmítla, ačkoli se nic nepodalo.
     */
    public function findUnfiledRegularObligationId(
        int $supplierId,
        string $environment,
        string $agendaCode,
        string $subjectReference,
        string $periodStart,
    ): ?int {
        $statement = $this->db->pdo()->prepare(
            'SELECT obligation.id
               FROM payroll_obligations obligation
              WHERE obligation.supplier_id = ?
                AND obligation.environment = ?
                AND obligation.agenda_code = ?
                AND obligation.subject_reference = ?
                AND obligation.regular_period_scope_on = ?
                AND obligation.status = "open"
                AND NOT EXISTS (
                    SELECT 1
                      FROM payroll_submissions submission
                     WHERE submission.supplier_id = obligation.supplier_id
                       AND submission.obligation_id = obligation.id
                )
              ORDER BY obligation.id
              LIMIT 1',
        );
        $statement->execute([$supplierId, $environment, $agendaCode, $subjectReference, $periodStart]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * @param list<string> $sourceReferences
     * @return array<string,array{
     *   id:int,source_event_hash:string,status:string,duplicate_count:int,
     *   subject_type:string,subject_reference:string,period_start:string,
     *   period_end:string,obligation_kind:string,preferred_channel:string,
     *   request_fingerprint:string,idempotency_key_hash:string,
     *   earliest_submission_on:?string,
     *   due_on:?string,calendar_basis:?string,ruleset_id:?string,
     *   ruleset_hash:?string,trigger_event_hash:?string
     * }>
     */
    public function obligationStatesBySourceReferences(
        int $supplierId,
        string $environment,
        string $agendaCode,
        string $sourceEventType,
        array $sourceReferences,
    ): array {
        $result = [];
        foreach (array_chunk(array_values(array_unique($sourceReferences)), 500) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $statement = $this->db->pdo()->prepare(
                'SELECT o.id, o.source_event_reference, o.source_event_hash,
                        o.status, o.subject_type, o.subject_reference,
                        o.period_start, o.period_end, o.obligation_kind,
                        o.preferred_channel, o.request_fingerprint,
                        o.idempotency_key_hash,
                        d.earliest_submission_on, d.due_on,
                        d.calendar_basis, d.ruleset_id, d.ruleset_hash,
                        d.trigger_event_hash
                   FROM payroll_obligations o
                   LEFT JOIN payroll_submission_deadlines d
                     ON d.supplier_id = o.supplier_id
                    AND d.environment = o.environment
                    AND d.obligation_id = o.id
                    AND d.deadline_kind = "regular"
                  WHERE o.supplier_id = ?
                    AND o.environment = ?
                    AND o.agenda_code = ?
                    AND o.source_event_type = ?
                    AND o.source_event_reference IN (' . $placeholders . ')
                  ORDER BY o.id DESC',
            );
            $statement->execute([
                $supplierId,
                $environment,
                $agendaCode,
                $sourceEventType,
                ...$chunk,
            ]);
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $reference = (string) $row['source_event_reference'];
                if (isset($result[$reference])) {
                    $result[$reference]['duplicate_count']++;
                    continue;
                }
                $result[$reference] = [
                    'id' => (int) $row['id'],
                    'source_event_hash' => (string) $row['source_event_hash'],
                    'status' => (string) $row['status'],
                    'duplicate_count' => 1,
                    'subject_type' => (string) $row['subject_type'],
                    'subject_reference' => (string) $row['subject_reference'],
                    'period_start' => (string) $row['period_start'],
                    'period_end' => (string) $row['period_end'],
                    'obligation_kind' => (string) $row['obligation_kind'],
                    'preferred_channel' => (string) $row['preferred_channel'],
                    'request_fingerprint' => (string) $row['request_fingerprint'],
                    'idempotency_key_hash' => (string) $row['idempotency_key_hash'],
                    'earliest_submission_on' => $row['earliest_submission_on'] === null
                        ? null : (string) $row['earliest_submission_on'],
                    'due_on' => $row['due_on'] === null
                        ? null : (string) $row['due_on'],
                    'calendar_basis' => $row['calendar_basis'] === null
                        ? null : (string) $row['calendar_basis'],
                    'ruleset_id' => $row['ruleset_id'] === null
                        ? null : (string) $row['ruleset_id'],
                    'ruleset_hash' => $row['ruleset_hash'] === null
                        ? null : (string) $row['ruleset_hash'],
                    'trigger_event_hash' => $row['trigger_event_hash'] === null
                        ? null : (string) $row['trigger_event_hash'],
                ];
            }
        }

        return $result;
    }

    public function insertObligation(
        int $supplierId,
        string $environment,
        string $agendaCode,
        string $subjectType,
        string $subjectReference,
        string $periodStart,
        string $periodEnd,
        string $obligationKind,
        string $channel,
        string $sourceEventType,
        string $sourceEventReference,
        string $sourceEventHash,
        string $requestFingerprint,
        string $idempotencyKeyHash,
        ?int $responsibleUserId,
        ?int $createdBy,
    ): int {
        return $this->transaction(function () use (
            $supplierId,
            $environment,
            $agendaCode,
            $subjectType,
            $subjectReference,
            $periodStart,
            $periodEnd,
            $obligationKind,
            $channel,
            $responsibleUserId,
            $sourceEventType,
            $sourceEventReference,
            $sourceEventHash,
            $requestFingerprint,
            $idempotencyKeyHash,
            $createdBy,
        ): int {
            if ($environment === 'production') {
                $this->yearClose->assertOpenForDateRange($supplierId, $periodStart, $periodEnd);
            }
            $statement = $this->db->pdo()->prepare(
                'INSERT INTO payroll_obligations
                    (supplier_id, environment, agenda_code, subject_type,
                     subject_reference, period_start, period_end,
                     obligation_kind, preferred_channel,
                     responsible_user_id, source_event_type,
                     source_event_reference, source_event_hash,
                     request_fingerprint, idempotency_key_hash, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            );
            $statement->execute([
                $supplierId,
                $environment,
                $agendaCode,
                $subjectType,
                $subjectReference,
                $periodStart,
                $periodEnd,
                $obligationKind,
                $channel,
                $responsibleUserId,
                $sourceEventType,
                $sourceEventReference,
                $sourceEventHash,
                $requestFingerprint,
                $idempotencyKeyHash,
                $createdBy,
            ]);

            return (int) $this->db->pdo()->lastInsertId();
        });
    }

    public function insertDeadline(
        int $supplierId,
        string $environment,
        int $obligationId,
        string $deadlineKind,
        string $earliestSubmissionOn,
        string $dueOn,
        string $calendarBasis,
        ?int $fictionDeliveryDays,
        string $rulesetId,
        string $rulesetHash,
        string $triggerEventHash,
        ?int $createdBy,
    ): int {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO payroll_submission_deadlines
                (supplier_id, environment, obligation_id, deadline_kind,
                 earliest_submission_on, due_on, calendar_basis,
                 fiction_delivery_days, ruleset_id, ruleset_hash,
                 trigger_event_hash, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $obligationId,
            $deadlineKind,
            $earliestSubmissionOn,
            $dueOn,
            $calendarBasis,
            $fictionDeliveryDays,
            $rulesetId,
            $rulesetHash,
            $triggerEventHash,
            $createdBy,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * @param list<array{
     *   supplier_id:int,environment:string,agenda_code:string,
     *   subject_type:string,subject_reference:string,period_start:string,
     *   period_end:string,obligation_kind:string,preferred_channel:string,
     *   responsible_user_id:?int,source_event_type:string,
     *   source_event_reference:string,source_event_hash:string,
     *   request_fingerprint:string,idempotency_key_hash:string,created_by:?int
     * }> $rows
     */
    public function insertObligationsBatch(array $rows): void
    {
        $this->transaction(function () use ($rows): void {
            foreach ($rows as $row) {
                if ($row['environment'] === 'production') {
                    $this->yearClose->assertOpenForDateRange(
                        $row['supplier_id'],
                        $row['period_start'],
                        $row['period_end'],
                    );
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                if ($chunk === []) {
                    continue;
                }
                $values = [];
                $parameters = [];
                foreach ($chunk as $row) {
                    $values[] = '(' . implode(',', array_fill(0, 16, '?')) . ')';
                    array_push(
                        $parameters,
                        $row['supplier_id'],
                        $row['environment'],
                        $row['agenda_code'],
                        $row['subject_type'],
                        $row['subject_reference'],
                        $row['period_start'],
                        $row['period_end'],
                        $row['obligation_kind'],
                        $row['preferred_channel'],
                        $row['responsible_user_id'],
                        $row['source_event_type'],
                        $row['source_event_reference'],
                        $row['source_event_hash'],
                        $row['request_fingerprint'],
                        $row['idempotency_key_hash'],
                        $row['created_by'],
                    );
                }
                $statement = $this->db->pdo()->prepare(
                    'INSERT INTO payroll_obligations
                        (supplier_id, environment, agenda_code, subject_type,
                         subject_reference, period_start, period_end,
                         obligation_kind, preferred_channel,
                         responsible_user_id, source_event_type,
                         source_event_reference, source_event_hash,
                         request_fingerprint, idempotency_key_hash, created_by)
                     VALUES ' . implode(',', $values),
                );
                $statement->execute($parameters);
            }
        });
    }

    /**
     * @param list<array{
     *   supplier_id:int,environment:string,obligation_id:int,
     *   deadline_kind:string,earliest_submission_on:string,due_on:string,
     *   calendar_basis:string,fiction_delivery_days:?int,ruleset_id:string,
     *   ruleset_hash:string,trigger_event_hash:string,created_by:?int
     * }> $rows
     */
    public function insertDeadlinesBatch(array $rows): void
    {
        foreach (array_chunk($rows, 200) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $values = [];
            $parameters = [];
            foreach ($chunk as $row) {
                $values[] = '(' . implode(',', array_fill(0, 12, '?')) . ')';
                array_push(
                    $parameters,
                    $row['supplier_id'],
                    $row['environment'],
                    $row['obligation_id'],
                    $row['deadline_kind'],
                    $row['earliest_submission_on'],
                    $row['due_on'],
                    $row['calendar_basis'],
                    $row['fiction_delivery_days'],
                    $row['ruleset_id'],
                    $row['ruleset_hash'],
                    $row['trigger_event_hash'],
                    $row['created_by'],
                );
            }
            $statement = $this->db->pdo()->prepare(
                'INSERT INTO payroll_submission_deadlines
                    (supplier_id, environment, obligation_id, deadline_kind,
                     earliest_submission_on, due_on, calendar_basis,
                     fiction_delivery_days, ruleset_id, ruleset_hash,
                     trigger_event_hash, created_by)
                 VALUES ' . implode(',', $values),
            );
            $statement->execute($parameters);
        }
    }

    public function obligationExistsForUpdate(
        int $supplierId,
        int $obligationId,
        string $environment = 'production',
    ): bool {
        $statement = $this->db->pdo()->prepare(
            'SELECT id
               FROM payroll_obligations
               WHERE supplier_id = ? AND environment = ? AND id = ?
               FOR UPDATE',
        );
        $statement->execute([$supplierId, $environment, $obligationId]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * @return array{
     *   id:int,environment:string,agenda_code:string,subject_type:string,
     *   subject_reference:string,period_start:string,period_end:string,
     *   obligation_kind:string,status:string,row_version:int,
     *   earliest_submission_on:string,due_on:string
     * }|null
     */
    public function lockObligation(
        int $supplierId,
        int $obligationId,
        string $environment,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT obligation.id, obligation.environment,
                    obligation.agenda_code, obligation.subject_type,
                    obligation.subject_reference, obligation.period_start,
                    obligation.period_end, obligation.obligation_kind,
                    obligation.status, obligation.row_version,
                    deadline.earliest_submission_on, deadline.due_on
               FROM payroll_obligations obligation
               JOIN payroll_submission_deadlines deadline
                 ON deadline.supplier_id = obligation.supplier_id
                AND deadline.environment = obligation.environment
                AND deadline.obligation_id = obligation.id
                AND deadline.deadline_kind = "regular"
              WHERE obligation.supplier_id = ?
                AND obligation.environment = ?
                AND obligation.id = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $environment, $obligationId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'mzdovou povinnost');

        return [
            'id' => self::integer($row, 'id'),
            'environment' => self::string($row, 'environment'),
            'agenda_code' => self::string($row, 'agenda_code'),
            'subject_type' => self::string($row, 'subject_type'),
            'subject_reference' => self::string($row, 'subject_reference'),
            'period_start' => self::string($row, 'period_start'),
            'period_end' => self::string($row, 'period_end'),
            'obligation_kind' => self::string($row, 'obligation_kind'),
            'status' => self::string($row, 'status'),
            'row_version' => self::integer($row, 'row_version'),
            'earliest_submission_on' => self::string(
                $row,
                'earliest_submission_on',
            ),
            'due_on' => self::string($row, 'due_on'),
        ];
    }

    /**
     * @return array{
     *   id:int,status:string,row_version:int,request_fingerprint:string,
     *   source_snapshot_hash:string,submission_kind:string,channel:string,
     *   environment:string,obligation_id:int,corrects_submission_id:?int,
     *   correlation_reference:?string
     * }|null
     */
    public function findSubmissionByIdempotencyForUpdate(
        int $supplierId,
        string $idempotencyKeyHash,
        string $environment = 'production',
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, status, row_version, request_fingerprint,
                    source_snapshot_hash, submission_kind, channel,
                    environment, obligation_id, corrects_submission_id,
                    correlation_reference
               FROM payroll_submissions
              WHERE supplier_id = ? AND environment = ?
                AND idempotency_key_hash = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $environment, $idempotencyKeyHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false
            ? null
            : self::submissionRow(
                self::associativeRow($row, 'mzdové podání'),
            );
    }

    /**
     * @return array{
     *   id:int,status:string,row_version:int,request_fingerprint:string,
     *   source_snapshot_hash:string,submission_kind:string,channel:string,
     *   environment:string,obligation_id:int,corrects_submission_id:?int,
     *   correlation_reference:?string
     * }|null
     */
    public function lockSubmission(
        int $supplierId,
        int $submissionId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, status, row_version, request_fingerprint,
                    source_snapshot_hash, submission_kind, channel,
                    environment, obligation_id, corrects_submission_id,
                    correlation_reference
               FROM payroll_submissions
              WHERE supplier_id = ? AND id = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $submissionId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false
            ? null
            : self::submissionRow(
                self::associativeRow($row, 'mzdové podání'),
            );
    }

    /**
     * Všechna řádná i opravná podání jedné povinnosti v daných stavech, bez
     * zámku a od nejstaršího. Čtecí protějšek
     * {@see self::latestSubmissionForScopeForUpdate()}: co pojišťovně odešlo,
     * nese i dřívější podání, ne jen poslední oprava.
     *
     * @param list<string> $statuses
     * @return list<int>
     */
    public function submissionIdsForScope(
        int $supplierId,
        string $environment,
        string $agendaCode,
        string $subjectType,
        string $subjectReference,
        string $periodStart,
        string $periodEnd,
        array $statuses,
    ): array {
        if ($statuses === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT submission.id
               FROM payroll_obligations obligation
               JOIN payroll_submissions submission
                 ON submission.supplier_id = obligation.supplier_id
                AND submission.environment = obligation.environment
                AND submission.obligation_id = obligation.id
              WHERE obligation.supplier_id = ?
                AND obligation.subject_type = ?
                AND obligation.subject_reference = ?
                AND obligation.environment = ?
                AND obligation.agenda_code = ?
                AND obligation.period_start = ?
                AND obligation.period_end = ?
                AND submission.submission_kind IN (\'regular\', \'correction\')
                AND submission.status IN (' . $placeholders . ')
              ORDER BY submission.id ASC',
        );
        $statement->execute([
            $supplierId,
            $subjectType,
            $subjectReference,
            $environment,
            $agendaCode,
            $periodStart,
            $periodEnd,
            ...$statuses,
        ]);

        return array_map(
            static fn (mixed $id): int => (int) $id,
            $statement->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    /** @return list<array{id:int,status:string,xml_artifact_id:?int,dispatch_active:bool}> */
    public function healthBulkNotificationHistory(
        int $supplierId,
        string $environment,
        string $subjectReference,
    ): array {
        $statement = $this->db->pdo()->prepare(
            "SELECT s.id, s.status,
                    (SELECT a.id FROM payroll_submission_artifacts a
                      WHERE a.supplier_id = s.supplier_id AND a.environment = s.environment
                        AND a.submission_id = s.id AND a.artifact_kind = 'outbound_xml'
                        AND a.direction = 'outbound'
                      ORDER BY a.id DESC LIMIT 1) AS xml_artifact_id,
                    EXISTS (SELECT 1 FROM payroll_submission_artifacts a
                             JOIN submission_outbox o
                               ON o.supplier_id = a.supplier_id AND o.environment = a.environment
                              AND o.artifact_kind = 'payroll_submission' AND o.artifact_id = a.id
                            WHERE a.supplier_id = s.supplier_id AND a.environment = s.environment
                              AND a.submission_id = s.id AND a.direction = 'outbound'
                              AND o.dispatch_state IN ('ready', 'sending', 'send_uncertain', 'sent', 'delivered')
                              AND o.acceptance_state <> 'rejected') AS dispatch_active
               FROM payroll_obligations duty
               JOIN payroll_submissions s ON s.supplier_id = duty.supplier_id
                    AND s.environment = duty.environment AND s.obligation_id = duty.id
              WHERE duty.supplier_id = ? AND duty.environment = ? AND duty.subject_type = 'employer'
                AND duty.agenda_code = 'HOZ_2026' AND duty.subject_reference = ?
                AND s.status IN ('ready','submitted','processing','accepted','partially_accepted','correction_required')
              ORDER BY s.id",
        );
        $statement->execute([$supplierId, $environment, $subjectReference]);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'status' => (string) $row['status'],
            'xml_artifact_id' => $row['xml_artifact_id'] === null ? null : (int) $row['xml_artifact_id'],
            'dispatch_active' => (bool) $row['dispatch_active'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param list<string> $statuses
     * @return array{id:int,status:string,submission_kind:string}|null
     */
    public function latestSubmissionForScopeForUpdate(
        int $supplierId,
        string $environment,
        string $agendaCode,
        string $subjectType,
        string $subjectReference,
        string $periodStart,
        string $periodEnd,
        array $statuses,
    ): ?array {
        if ($statuses === []) {
            return null;
        }
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT submission.id, submission.status,
                    submission.submission_kind
               FROM payroll_submissions submission
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
              WHERE submission.supplier_id = ?
                AND submission.environment = ?
                AND obligation.agenda_code = ?
                AND obligation.subject_type = ?
                AND obligation.subject_reference = ?
                AND obligation.period_start = ?
                AND obligation.period_end = ?
                AND submission.submission_kind IN (\'regular\', \'correction\')
                AND submission.status IN (' . $placeholders . ')
              ORDER BY submission.id DESC
              LIMIT 1
              FOR UPDATE',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $agendaCode,
            $subjectType,
            $subjectReference,
            $periodStart,
            $periodEnd,
            ...$statuses,
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'předchozí mzdové podání');

        return [
            'id' => self::integer($row, 'id'),
            'status' => self::string($row, 'status'),
            'submission_kind' => self::string($row, 'submission_kind'),
        ];
    }

    /**
     * Platné podání zdrojové události bez ohledu na formát přílohy: přednost má
     * to, které už odešlo nebo je splněné mimo aplikaci, jinak poslední
     * neodeslané. Odmítnutá a zrušená podání se nevracejí.
     *
     * @return array{
     *   id:int,status:string,row_version:int,source_snapshot_hash:string,
     *   submitted_at:?string,obligation_id:int,filed:bool
     * }|null
     */
    public function liveSubmissionForSourceEvent(
        int $supplierId,
        string $environment,
        string $agendaCode,
        string $sourceEventType,
        string $sourceEventReference,
        ?string $submissionKind = null,
    ): ?array {
        $filed = '(submission.status NOT IN ("draft", "validated", "prepared", "ready")
                    OR obligation.status = "fulfilled")';
        $statement = $this->db->pdo()->prepare(
            'SELECT submission.id, submission.status, submission.row_version,
                    submission.source_snapshot_hash, submission.submitted_at,
                    submission.obligation_id, ' . $filed . ' AS filed
               FROM payroll_submissions submission
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
              WHERE submission.supplier_id = ?
                AND submission.environment = ?
                AND obligation.agenda_code = ?
                AND obligation.source_event_type = ?
                AND obligation.source_event_reference = ?
                AND submission.status NOT IN ("cancelled_in_time", "rejected")'
                . ($submissionKind === null ? '' : ' AND submission.submission_kind = ?')
                . ' ORDER BY filed DESC, submission.id DESC
              LIMIT 1',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $agendaCode,
            $sourceEventType,
            $sourceEventReference,
            ...($submissionKind === null ? [] : [$submissionKind]),
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'platné podání zdrojové události');

        return [
            'id' => self::integer($row, 'id'),
            'status' => self::string($row, 'status'),
            'row_version' => self::integer($row, 'row_version'),
            'source_snapshot_hash' => self::string($row, 'source_snapshot_hash'),
            'submitted_at' => $row['submitted_at'] === null ? null : self::string($row, 'submitted_at'),
            'obligation_id' => self::integer($row, 'obligation_id'),
            'filed' => self::integer($row, 'filed') === 1,
        ];
    }

    /**
     * @return array{id:int,submission_kind:string,corrects_submission_id:?int}|null
     */
    public function submissionForSourceEventForUpdate(
        int $supplierId,
        string $environment,
        string $agendaCode,
        string $sourceEventType,
        string $sourceEventReference,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT submission.id, submission.submission_kind,
                    submission.corrects_submission_id
               FROM payroll_submissions submission
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
              WHERE submission.supplier_id = ?
                AND submission.environment = ?
                AND obligation.agenda_code = ?
                AND obligation.source_event_type = ?
                AND obligation.source_event_reference = ?
              ORDER BY submission.id DESC
              LIMIT 1
              FOR UPDATE',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $agendaCode,
            $sourceEventType,
            $sourceEventReference,
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'podání zdrojové události');

        return [
            'id' => self::integer($row, 'id'),
            'submission_kind' => self::string($row, 'submission_kind'),
            'corrects_submission_id' => self::nullableInteger(
                $row,
                'corrects_submission_id',
            ),
        ];
    }

    /**
     * @return array{
     *   id:int,status:string,row_version:int,request_fingerprint:string,
     *   source_snapshot_hash:string,submission_kind:string,channel:string,
     *   environment:string,obligation_id:int,corrects_submission_id:?int,
     *   correlation_reference:?string
     * }|null
     */
    public function findSubmission(
        int $supplierId,
        int $submissionId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, status, row_version, request_fingerprint,
                    source_snapshot_hash, submission_kind, channel,
                    environment, obligation_id, corrects_submission_id,
                    correlation_reference
               FROM payroll_submissions
              WHERE supplier_id = ? AND id = ?',
        );
        $statement->execute([$supplierId, $submissionId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false
            ? null
            : self::submissionRow(
                self::associativeRow($row, 'mzdové podání'),
            );
    }

    /** @return list<array{id:int,status:string,row_version:int}> */
    public function resolvedCorrectionsForRoot(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, status, row_version
               FROM payroll_submissions
              WHERE supplier_id = ? AND environment = ?
                AND corrects_submission_id = ?
                AND submission_kind = \'correction\'
                AND status IN (\'accepted\', \'partially_accepted\')
              ORDER BY id
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $environment, $regularSubmissionId]);

        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = self::associativeRow($row, 'návazné opravné podání');
            $rows[] = [
                'id' => self::integer($row, 'id'),
                'status' => self::string($row, 'status'),
                'row_version' => self::integer($row, 'row_version'),
            ];
        }

        return $rows;
    }

    /** @return list<array{id:int,status:string,submission_kind:string}> */
    public function jmhzChainForRoot(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, status, submission_kind
               FROM payroll_submissions
              WHERE supplier_id = ? AND environment = ?
                AND (id = ? OR corrects_submission_id = ?)
              ORDER BY CASE WHEN id = ? THEN 0 ELSE 1 END, id',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $regularSubmissionId,
            $regularSubmissionId,
            $regularSubmissionId,
        ]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = self::associativeRow($row, 'řetězec podání JMHZ');
            $rows[] = [
                'id' => self::integer($row, 'id'),
                'status' => self::string($row, 'status'),
                'submission_kind' => self::string($row, 'submission_kind'),
            ];
        }

        return $rows;
    }

    /**
     * @param list<string> $agendaCodes
     * @return list<int> At most two roots are needed to distinguish a match from ambiguity.
     */
    public function vrepJmhzInboxChainRoots(
        int $supplierId,
        string $environment,
        string $periodStart,
        array $agendaCodes,
        ?string $correlation,
    ): array {
        $placeholders = implode(', ', array_fill(0, count($agendaCodes), '?'));
        $correlationFilter = $correlation === null ? '' : '
                AND s.id IN (
                    SELECT id FROM payroll_submissions
                     WHERE supplier_id = ? AND environment = ?
                       AND channel = "vrep_apep" AND correlation_reference = ? AND BINARY correlation_reference = ?
                    UNION
                    SELECT submission_id FROM payroll_submission_transport_attempts
                     WHERE supplier_id = ? AND environment = ?
                       AND channel = "vrep_apep" AND correlation_reference = ?
                       AND BINARY correlation_reference = ?
                       AND sent_at IS NOT NULL
                )';
        $statement = $this->db->pdo()->prepare(
            'SELECT DISTINCT COALESCE(s.corrects_submission_id, s.id) AS root_id
               FROM payroll_obligations o
               JOIN payroll_submissions s
                 ON s.supplier_id = o.supplier_id AND s.environment = o.environment
                AND s.obligation_id = o.id
              WHERE o.supplier_id = ? AND o.environment = ? AND o.period_start = ?
                AND o.agenda_code IN (' . $placeholders . ')
                AND s.channel = "vrep_apep" AND s.submitted_at IS NOT NULL
                ' . $correlationFilter . '
              LIMIT 2',
        );
        $parameters = [$supplierId, $environment, $periodStart, ...$agendaCodes];
        if ($correlation !== null) {
            array_push($parameters, $supplierId, $environment, $correlation, $correlation,
                $supplierId, $environment, $correlation, $correlation);
        }
        $statement->execute($parameters);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function insertSubmission(
        int $supplierId,
        string $environment,
        int $obligationId,
        ?int $correctsSubmissionId,
        string $submissionKind,
        string $channel,
        ?int $sourceRevisionId,
        string $sourceSnapshotHash,
        string $requestFingerprint,
        string $idempotencyKeyHash,
        ?int $createdBy,
    ): int {
        return $this->transaction(function () use (
            $supplierId,
            $environment,
            $obligationId,
            $correctsSubmissionId,
            $submissionKind,
            $channel,
            $sourceRevisionId,
            $sourceSnapshotHash,
            $requestFingerprint,
            $idempotencyKeyHash,
            $createdBy,
        ): int {
            $this->yearClose->assertOpenForObligation($supplierId, $obligationId);
            $statement = $this->db->pdo()->prepare(
                'INSERT INTO payroll_submissions
                    (supplier_id, environment, obligation_id, corrects_submission_id,
                     submission_kind, channel, source_revision_id,
                     source_snapshot_hash, request_fingerprint,
                     idempotency_key_hash, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            );
            $statement->execute([
                $supplierId,
                $environment,
                $obligationId,
                $correctsSubmissionId,
                $submissionKind,
                $channel,
                $sourceRevisionId,
                $sourceSnapshotHash,
                $requestFingerprint,
                $idempotencyKeyHash,
                $createdBy,
            ]);

            return (int) $this->db->pdo()->lastInsertId();
        });
    }

    public function insertPart(
        int $supplierId,
        string $environment,
        int $submissionId,
        string $partReference,
        string $agendaCode,
        string $subjectReference,
        string $sourceEntityType,
        string $sourceEntityReference,
        string $sourceSnapshotHash,
    ): int {
        return $this->transaction(function () use (
            $supplierId,
            $environment,
            $submissionId,
            $partReference,
            $agendaCode,
            $subjectReference,
            $sourceEntityType,
            $sourceEntityReference,
            $sourceSnapshotHash,
        ): int {
            $this->yearClose->assertOpenForSubmission($supplierId, $submissionId);
            $statement = $this->db->pdo()->prepare(
                'INSERT INTO payroll_submission_parts
                    (supplier_id, environment, submission_id, part_reference,
                     agenda_code, subject_reference, source_entity_type,
                     source_entity_reference, source_snapshot_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            );
            $statement->execute([
                $supplierId,
                $environment,
                $submissionId,
                $partReference,
                $agendaCode,
                $subjectReference,
                $sourceEntityType,
                $sourceEntityReference,
                $sourceSnapshotHash,
            ]);

            return (int) $this->db->pdo()->lastInsertId();
        });
    }

    public function partBelongsToSubmission(
        int $supplierId,
        int $submissionId,
        int $partId,
        string $environment = 'production',
    ): bool {
        $statement = $this->db->pdo()->prepare(
            'SELECT id
               FROM payroll_submission_parts
               WHERE supplier_id = ? AND environment = ?
                 AND submission_id = ? AND id = ?
              FOR UPDATE',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $submissionId,
            $partId,
        ]);

        return $statement->fetchColumn() !== false;
    }

    /** @return array{id:int,status:string,row_version:int}|null */
    public function lockPart(
        int $supplierId,
        string $environment,
        int $submissionId,
        int $partId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, status, row_version
               FROM payroll_submission_parts
              WHERE supplier_id = ?
                AND environment = ?
                AND submission_id = ?
                AND id = ?
              FOR UPDATE',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $submissionId,
            $partId,
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'část podání');

        return [
            'id' => self::integer($row, 'id'),
            'status' => self::string($row, 'status'),
            'row_version' => self::integer($row, 'row_version'),
        ];
    }

    public function updatePartStatus(
        int $supplierId,
        string $environment,
        int $submissionId,
        int $partId,
        int $expectedRowVersion,
        string $status,
    ): void {
        $statement = $this->db->pdo()->prepare(
            'UPDATE payroll_submission_parts
                SET status = ?, row_version = row_version + 1
              WHERE supplier_id = ?
                AND environment = ?
                AND submission_id = ?
                AND id = ?
                AND row_version = ?',
        );
        $statement->execute([
            $status,
            $supplierId,
            $environment,
            $submissionId,
            $partId,
            $expectedRowVersion,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new PayrollSubmissionConflictException(
                'Část podání se mezitím změnila.',
            );
        }
    }

    /**
     * @return array{
     *   id:int,submission_id:int,part_id:?int,artifact_kind:string,
     *   direction:string,mime_type:string,byte_size:int,
     *   artifact_sha256:string,xsd_version:?string,
     *   catalog_version:?string,channel:string,environment:string
     * }|null
     */
    public function findArtifactByIdempotencyForUpdate(
        int $supplierId,
        string $idempotencyKeyHash,
        string $environment = 'production',
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, submission_id, part_id, artifact_kind,
                    direction, mime_type, byte_size, artifact_sha256,
                    xsd_version, catalog_version, channel, environment
               FROM payroll_submission_artifacts
              WHERE supplier_id = ? AND environment = ?
                AND idempotency_key_hash = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $environment, $idempotencyKeyHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'soubor podání');

        return [
            'id' => self::integer($row, 'id'),
            'submission_id' => self::integer($row, 'submission_id'),
            'part_id' => self::nullableInteger($row, 'part_id'),
            'artifact_kind' => self::string($row, 'artifact_kind'),
            'direction' => self::string($row, 'direction'),
            'mime_type' => self::string($row, 'mime_type'),
            'byte_size' => self::integer($row, 'byte_size'),
            'artifact_sha256' => self::hash($row, 'artifact_sha256'),
            'xsd_version' => self::nullableString($row, 'xsd_version'),
            'catalog_version' => self::nullableString(
                $row,
                'catalog_version',
            ),
            'channel' => self::string($row, 'channel'),
            'environment' => self::string($row, 'environment'),
        ];
    }

    public function insertArtifact(
        int $supplierId,
        string $environment,
        int $submissionId,
        ?int $partId,
        string $artifactKind,
        string $direction,
        string $mimeType,
        string $contentCiphertext,
        int $byteSize,
        string $artifactSha256,
        ?string $xsdVersion,
        ?string $catalogVersion,
        string $channel,
        string $idempotencyKeyHash,
        ?int $createdBy,
    ): int {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO payroll_submission_artifacts
                (supplier_id, environment, submission_id, part_id, artifact_kind,
                 direction, mime_type, content_ciphertext, byte_size,
                 artifact_sha256, xsd_version, catalog_version, channel,
                 idempotency_key_hash, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $submissionId,
            $partId,
            $artifactKind,
            $direction,
            $mimeType,
            $contentCiphertext,
            $byteSize,
            $artifactSha256,
            $xsdVersion,
            $catalogVersion,
            $channel,
            $idempotencyKeyHash,
            $createdBy,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * ID zmrazené datové věty podání.
     *
     * Běh na pozadí nemá od uživatele nic — ani variabilní symbol, kterým se
     * VREP ptá na výsledek. Jediný zdroj, který ho nese v podobě, jakou ČSSZ
     * skutečně dostala, je artefakt odeslaného XML; dohledávat symbol jinde
     * (nastavení pracovišť) by mohlo tiše sáhnout po jiném.
     *
     * Bere se NEJNOVĚJŠÍ odchozí XML. Podání má běžně jediné; druhé vzniká jen
     * znovuzmrazením po zamítnutí zpracováním (řádné podání dostává nový GUID,
     * {@see \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzRejectedSubmissionRefreezeService}),
     * a odesílat, dotazovat se i navazovat opravu či storno se pak musí na TEN
     * nový dokument. Původní zůstává v archivu jako doklad o prvním odeslání.
     */
    public function findOutboundXmlArtifactId(
        int $supplierId,
        string $environment,
        int $submissionId,
    ): ?int {
        return $this->findOutboundArtifactId(
            $supplierId,
            $environment,
            $submissionId,
            'outbound_xml',
        );
    }

    public function findOutboundPdfArtifactId(
        int $supplierId,
        string $environment,
        int $submissionId,
    ): ?int {
        return $this->findOutboundArtifactId(
            $supplierId,
            $environment,
            $submissionId,
            'outbound_pdf',
        );
    }

    public function findOutboundArtifactIdByCatalogVersion(
        int $supplierId,
        string $environment,
        int $submissionId,
        string $artifactKind,
        string $catalogVersion,
    ): ?int
    {
        if (!in_array($artifactKind, ['outbound_xml', 'outbound_pdf'], true)) {
            throw new \InvalidArgumentException('Druh odchozího souboru není podporovaný.');
        }
        $statement = $this->db->pdo()->prepare(
            'SELECT id
               FROM payroll_submission_artifacts
              WHERE supplier_id = ?
                AND environment = ?
                AND submission_id = ?
                AND artifact_kind = ?
                AND direction = "outbound"
                AND catalog_version = ?
              ORDER BY id
              LIMIT 2',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $submissionId,
            $artifactKind,
            $catalogVersion,
        ]);
        $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) > 1) {
            throw new \UnexpectedValueException(
                'Podání má více souborů se stejnou uloženou volbou přílohy.',
            );
        }

        return $ids === [] ? null : (int) $ids[0];
    }

    /**
     * Dílčí balíky rozděleného hlášení (nad 1500 formulářů): pro každou
     * součást s referencí `…:package:N` nejnovější odchozí XML, seřazené podle
     * pořadí balíku. Prázdný seznam = podání se nedělí a platí
     * {@see self::findOutboundXmlArtifactId()}.
     *
     * @return list<array{ordinal:int,part_id:int,artifact_id:int,artifact_sha256:string}>
     */
    public function listPackageOutboundXmlArtifacts(
        int $supplierId,
        string $environment,
        int $submissionId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT part.id AS part_id, part.part_reference,
                    artifact.id AS artifact_id, artifact.artifact_sha256
               FROM payroll_submission_parts part
               JOIN payroll_submission_artifacts artifact
                 ON artifact.supplier_id = part.supplier_id
                AND artifact.environment = part.environment
                AND artifact.submission_id = part.submission_id
                AND artifact.part_id = part.id
                AND artifact.artifact_kind = "outbound_xml"
                AND artifact.direction = "outbound"
              WHERE part.supplier_id = ?
                AND part.environment = ?
                AND part.submission_id = ?
                AND part.part_reference LIKE "%:package:%"
              ORDER BY part.id, artifact.id',
        );
        $statement->execute([$supplierId, $environment, $submissionId]);
        $byPart = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (preg_match('/:package:(\d+)$/D', (string) $row['part_reference'], $match) !== 1) {
                continue;
            }
            $byPart[(int) $row['part_id']] = [
                'ordinal' => (int) $match[1],
                'part_id' => (int) $row['part_id'],
                'artifact_id' => (int) $row['artifact_id'],
                'artifact_sha256' => (string) $row['artifact_sha256'],
            ];
        }
        $packages = array_values($byPart);
        usort($packages, static fn (array $left, array $right): int => $left['ordinal'] <=> $right['ordinal']);

        return $packages;
    }

    /**
     * Patří CorrelationID některému pokusu o odeslání TOHOTO podání? Dílčí
     * balík rozděleného hlášení se odesílá zvlášť a má vlastní CorrelationID;
     * na podání je zapsané jen CorrelationID prvního balíku. Ledger pokusů
     * ho plní výhradně z potvrzení převzetí ČSSZ, takže vazbu protokolu na
     * podání nese dál vlastní záznam aplikace, ne obsah protokolu.
     */
    public function transportAttemptHasCorrelation(
        int $supplierId,
        string $environment,
        int $submissionId,
        string $correlationReference,
    ): bool {
        $statement = $this->db->pdo()->prepare(
            'SELECT 1
               FROM payroll_submission_transport_attempts
              WHERE supplier_id = ? AND environment = ? AND submission_id = ?
                AND correlation_reference = ?
              LIMIT 1',
        );
        $statement->execute([$supplierId, $environment, $submissionId, $correlationReference]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * Odchozí XML, které nahradilo novější XML téže součásti podání. Vzniká jen
     * znovuzmrazením po zamítnutí
     * ({@see \MyInvoice\Service\Payroll\Submission\Jmhz\JmhzRejectedSubmissionRefreezeService}).
     * Alias `queued_artifact` musí dotaz dodat.
     */
    private const SUPERSEDED_ARTIFACT_SQL = 'EXISTS (
                            SELECT 1
                              FROM payroll_submission_artifacts refrozen
                             WHERE refrozen.supplier_id = queued_artifact.supplier_id
                               AND refrozen.environment = queued_artifact.environment
                               AND refrozen.submission_id = queued_artifact.submission_id
                               AND refrozen.part_id <=> queued_artifact.part_id
                               AND refrozen.artifact_kind = "outbound_xml"
                               AND refrozen.direction = "outbound"
                               AND queued_artifact.artifact_kind = "outbound_xml"
                               AND refrozen.id > queued_artifact.id
                         )';

    /**
     * Zpráva, která odešla datovou schránkou a kterou úřad už definitivně
     * odmítl, takže další odeslání podání nedrží. Dokládá to buď protokol
     * zapsaný u zprávy (`acceptance_state = "rejected"`), nebo novější odchozí
     * XML ({@see self::SUPERSEDED_ARTIFACT_SQL}).
     *
     * Zpráva s neznámým výsledkem odeslání (`sending`, `send_uncertain`) ani
     * zařazená a neodeslaná (`ready`) uzavřená není nikdy.
     *
     * Aliasy `candidate` (odchozí fronta) a `queued_artifact` (její artefakt)
     * musí dotaz dodat.
     */
    public const CLOSED_ISDS_OUTBOX_SQL = '(candidate.dispatch_state IN ("sent", "delivered")
                    AND (candidate.acceptance_state = "rejected"
                         OR ' . self::SUPERSEDED_ARTIFACT_SQL . '))';

    /**
     * Číslo nového podání, které nastoupilo za úřadem odmítnuté: tatáž
     * událost, u hlášení s jediným řádným podáním za období totéž období.
     * Zrušené nové podání nic nenahrazuje.
     *
     * Aliasy `submission` a `obligation` musí dotaz dodat.
     */
    public const REPLACEMENT_SUBMISSION_SQL = '(SELECT MAX(replacement.id)
                 FROM payroll_obligations newer
                 JOIN payroll_submissions replacement
                   ON replacement.supplier_id = newer.supplier_id
                  AND replacement.environment = newer.environment
                  AND replacement.obligation_id = newer.id
                WHERE submission.status = "rejected"
                  AND submission.submission_kind = "regular"
                  AND newer.supplier_id = obligation.supplier_id
                  AND newer.environment = obligation.environment
                  AND newer.agenda_code = obligation.agenda_code
                  AND newer.subject_reference = obligation.subject_reference
                  AND newer.obligation_kind = obligation.obligation_kind
                  AND (newer.source_event_reference = obligation.source_event_reference
                       OR newer.regular_period_scope_on = obligation.period_start)
                  AND replacement.id > submission.id
                  AND replacement.submission_kind = "regular"
                  AND replacement.status <> "cancelled_in_time")';

    /**
     * Odmítnuté podání, které už nic nedluží: nastoupilo za něj nové, nebo jde
     * o přihlášku vztahu, který ČSSZ eviduje (na kartě je jeho ID PPV) a další
     * odeslání by skončilo stejně. Fronta, měsíční přehled, seznam úkolů
     * i provozní přehled se ptají tímto jedním pravidlem.
     *
     * Aliasy `submission` a `obligation` musí dotaz dodat.
     */
    public const SETTLED_REJECTION_SQL = '(submission.status = "rejected" AND ('
        . self::REPLACEMENT_SUBMISSION_SQL . ' IS NOT NULL
           OR (obligation.source_event_reference = CONCAT(
                    "payroll_employment_registration:",
                    SUBSTRING_INDEX(obligation.subject_reference, ":", -1)
                )
            AND EXISTS (
                SELECT 1
                  FROM payroll_employment_external_ids external_id
                 WHERE external_id.supplier_id = obligation.supplier_id
                   AND external_id.environment = obligation.environment
                   AND external_id.employment_id
                       = CAST(SUBSTRING_INDEX(obligation.subject_reference, ":", -1) AS UNSIGNED)
                   AND external_id.identifier_type = "id_ppv"
                   AND external_id.valid_to IS NULL
            ))))';

    /** Totéž nad posledním podáním povinnosti (alias `latest_submission`). */
    public const LATEST_REJECTION_SETTLED_SQL = 'COALESCE((SELECT ' . self::SETTLED_REJECTION_SQL . '
                 FROM payroll_submissions submission
                WHERE submission.supplier_id = latest_submission.supplier_id
                  AND submission.id = latest_submission.id), 0)';

    public function replacementOf(int $supplierId, string $environment, int $submissionId): ?int
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT ' . self::REPLACEMENT_SUBMISSION_SQL . '
               FROM payroll_submissions submission
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
              WHERE submission.supplier_id = ? AND submission.environment = ? AND submission.id = ?',
        );
        $statement->execute([$supplierId, $environment, $submissionId]);
        $id = $statement->fetchColumn();

        return $id === false || $id === null ? null : (int) $id;
    }

    /** Nahradilo tenhle odchozí dokument novější znění téhož podání? */
    public function isSupersededOutboundXml(int $supplierId, string $environment, int $artifactId): bool
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT 1
               FROM payroll_submission_artifacts queued_artifact
              WHERE queued_artifact.supplier_id = ?
                AND queued_artifact.environment = ?
                AND queued_artifact.id = ?
                AND ' . self::SUPERSEDED_ARTIFACT_SQL,
        );
        $statement->execute([$supplierId, $environment, $artifactId]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * Čeká podání v odchozí frontě datové schránky (nebo jí už odešlo)?
     *
     * Totéž zařazení, které ukazuje fronta podání
     * ({@see PayrollSubmissionQueueRepository}); zrušená nebo selhaná položka
     * nic neblokuje, stejně jako zpráva uzavřená zamítnutím
     * ({@see self::CLOSED_ISDS_OUTBOX_SQL}). Druhý kanál (VREP) se nesmí otevřít nad podáním, které
     * už jde datovou schránkou — u ČSSZ by vzniklo dvakrát.
     */
    public function hasActiveIsdsOutbox(
        int $supplierId,
        string $environment,
        int $submissionId,
        bool $forUpdate = false,
        bool $includeIsdsEvidence = false,
        ?int $exceptOutboxId = null,
    ): bool {
        $statement = $this->db->pdo()->prepare(
            'SELECT 1
               FROM submission_outbox candidate
               JOIN payroll_submission_artifacts queued_artifact
                 ON queued_artifact.supplier_id = candidate.supplier_id
                AND queued_artifact.environment = candidate.environment
                AND queued_artifact.id = candidate.artifact_id
                AND queued_artifact.submission_id = ?
              WHERE candidate.supplier_id = ?
                AND candidate.environment = ?
                AND candidate.channel = "isds"
                AND candidate.artifact_kind = "payroll_submission"
                AND NOT ' . self::CLOSED_ISDS_OUTBOX_SQL . '
                AND (candidate.dispatch_state NOT IN ("failed", "cancelled")'
                . ($includeIsdsEvidence ? '
                    OR candidate.sent_at IS NOT NULL
                    OR candidate.external_message_id IS NOT NULL
                    OR EXISTS (
                        SELECT 1 FROM submission_outbox_attempts evidence
                        WHERE evidence.supplier_id = candidate.supplier_id AND evidence.outbox_id = candidate.id
                          AND evidence.external_message_id IS NOT NULL
                    )
                    OR EXISTS (
                        SELECT 1 FROM isds_gateway_sessions gateway
                        WHERE gateway.supplier_id = candidate.supplier_id AND gateway.outbox_id = candidate.id
                          AND (gateway.concept_dm_id IS NOT NULL OR gateway.state = "approved"
                               OR (gateway.state IN ("awaiting_approval", "uncertain")
                                   AND gateway.expires_at >= UTC_TIMESTAMP()))
                    )' : '') . ')
                ' . ($exceptOutboxId !== null ? ' AND candidate.id <> ?' : '') . '
              LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''),
        );
        $statement->execute([$submissionId, $supplierId, $environment, ...($exceptOutboxId === null ? [] : [$exceptOutboxId])]);

        return $statement->fetchColumn() !== false;
    }

    /** @return list<int> */
    public function cancelUnsentPreviousRunSubmissions(int $supplierId, int $runId, int $revisionId): array
    {
        return $this->transaction(function () use ($supplierId, $runId, $revisionId): array {
            $this->lockSupplier($supplierId);
            $agendas = ['JMHZ', ...JmhzSpecVersion::MONTHLY_AGENDA_CODES];
            $agendaPlaceholders = implode(',', array_fill(0, count($agendas), '?'));
            $statement = $this->db->pdo()->prepare(
                'SELECT DISTINCT submission.id, submission.environment, submission.obligation_id,
                        submission.status, submission.row_version, obligation.row_version AS obligation_row_version,
                        approved.approved_at
                   FROM payroll_run_revisions previous
                   JOIN payroll_run_revisions approved
                     ON approved.supplier_id = previous.supplier_id
                    AND approved.run_id = previous.run_id
                    AND approved.id = ? AND approved.status = "approved"
                   JOIN payroll_runs run
                     ON run.supplier_id = previous.supplier_id AND run.id = previous.run_id
                   JOIN payroll_obligations obligation
                     ON obligation.supplier_id = previous.supplier_id
                    AND obligation.period_start = run.period_start
                   JOIN payroll_submissions submission
                     ON submission.supplier_id = obligation.supplier_id
                    AND submission.environment = obligation.environment
                    AND submission.obligation_id = obligation.id
                   LEFT JOIN payroll_jmhz_preparation_snapshots preparation
                     ON preparation.supplier_id = previous.supplier_id
                    AND preparation.environment = submission.environment
                    AND preparation.source_revision_id = previous.id
                    AND obligation.source_event_reference = CONCAT("jmhz_preparation:", preparation.id)
                  WHERE previous.supplier_id = ? AND previous.run_id = ?
                    AND previous.revision_no < approved.revision_no
                    AND submission.status IN ("draft", "validated", "prepared", "ready")
                    AND (
                        (obligation.agenda_code = ?
                         AND (submission.source_revision_id = previous.id
                              OR obligation.source_event_reference LIKE CONCAT("payroll_health_payment_overview:", previous.id, ":%")))
                        OR (obligation.agenda_code IN (' . $agendaPlaceholders . ')
                            AND (submission.source_revision_id = previous.id OR preparation.id IS NOT NULL))
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM payroll_submission_transport_attempts attempt
                         WHERE attempt.supplier_id = submission.supplier_id
                           AND attempt.environment = submission.environment
                           AND attempt.submission_id = submission.id
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM payroll_submission_artifacts artifact
                        JOIN submission_outbox outbox
                          ON outbox.supplier_id = artifact.supplier_id
                         AND outbox.environment = artifact.environment AND outbox.artifact_id = artifact.id
                         AND outbox.channel = "isds" AND outbox.artifact_kind = "payroll_submission"
                         AND outbox.dispatch_state NOT IN ("failed", "cancelled")
                         WHERE artifact.supplier_id = submission.supplier_id
                           AND artifact.environment = submission.environment AND artifact.submission_id = submission.id
                    )
                  ORDER BY submission.id FOR UPDATE',
            );
            $statement->execute([$revisionId, $supplierId, $runId, HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW, ...$agendas]);
            $submissions = $statement->fetchAll(PDO::FETCH_ASSOC);
            $machine = new PayrollSubmissionStateMachine();
            foreach ($submissions as $submission) {
                $machine->assertTransition((string) $submission['status'], 'cancelled_in_time');
                $this->updateSubmissionStatus(
                    $supplierId, (int) $submission['id'], (int) $submission['row_version'],
                    'cancelled_in_time', null, null, (string) $submission['approved_at'],
                );
                $this->updateObligationStatus(
                    $supplierId, (string) $submission['environment'], (int) $submission['obligation_id'],
                    (int) $submission['obligation_row_version'], 'cancelled',
                );
            }

            return array_map(static fn (array $submission): int => (int) $submission['id'], $submissions);
        });
    }

    /**
     * Originál posledního ověřeného protokolu každé součásti podání.
     *
     * Vrací artefakt, ne `remote_status`: ten u protokolu dílčího balíku nese
     * SLOŽENÝ stav celého podání v okamžiku importu (po prvním balíku
     * „zpracovává se"), ne výsledek balíku. Skládat z něj stav znovu by
     * podání nikdy nepustilo dál než do `processing`.
     *
     * @return array<int,int> id součásti → id artefaktu originálu protokolu
     */
    public function latestTrustedReceiptArtifactByPart(
        int $supplierId,
        string $environment,
        int $submissionId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT part_id, artifact_id
               FROM payroll_submission_receipts
              WHERE supplier_id = ? AND environment = ? AND submission_id = ?
                AND part_id IS NOT NULL
                AND verification_status = "trusted"
                AND remote_status IS NOT NULL
              ORDER BY id',
        );
        $statement->execute([$supplierId, $environment, $submissionId]);
        $artifacts = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $artifacts[(int) $row['part_id']] = (int) $row['artifact_id'];
        }

        return $artifacts;
    }

    private function findOutboundArtifactId(
        int $supplierId,
        string $environment,
        int $submissionId,
        string $artifactKind,
    ): ?int {
        if (!in_array($artifactKind, ['outbound_xml', 'outbound_pdf'], true)) {
            throw new \InvalidArgumentException('Druh odchozího souboru není podporovaný.');
        }
        $statement = $this->db->pdo()->prepare(
            'SELECT id
               FROM payroll_submission_artifacts
              WHERE supplier_id = ?
                AND environment = ?
                AND submission_id = ?
                AND artifact_kind = ?
                AND direction = "outbound"
              ORDER BY id DESC
              LIMIT 1',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $submissionId,
            $artifactKind,
        ]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Povinnost a její stav podle podání — bez zámku, pro čtení na pozadí.
     *
     * @return array{
     *   id:int,status:string,row_version:int,agenda_code:string,
     *   subject_type:string,subject_reference:string,source_event_reference:?string,
     *   period_start:string,period_end:string
     * }|null
     */
    public function findObligationOfSubmission(
        int $supplierId,
        string $environment,
        int $submissionId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT obligation.id, obligation.status, obligation.row_version,
                    obligation.agenda_code, obligation.subject_type,
                    obligation.subject_reference, obligation.period_start,
                    obligation.period_end, obligation.source_event_reference
               FROM payroll_submissions submission
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
              WHERE submission.supplier_id = ?
                AND submission.environment = ?
                AND submission.id = ?',
        );
        $statement->execute([$supplierId, $environment, $submissionId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'status' => (string) $row['status'],
            'row_version' => (int) $row['row_version'],
            'agenda_code' => (string) $row['agenda_code'],
            'subject_type' => (string) $row['subject_type'],
            'subject_reference' => (string) $row['subject_reference'],
            'source_event_reference' => self::nullableString($row, 'source_event_reference'),
            'period_start' => (string) $row['period_start'],
            'period_end' => (string) $row['period_end'],
        ];
    }

    /**
     * Na co se váže výsledek podání jednoho formuláře: reference jeho jediné
     * součásti (`sickness:<případ>:<tiskopis>`, `ozuspoj:<záměr>:<druh>`)
     * a okamžik odeslání (UTC). Podání bez součásti nebo s více součástmi
     * vrací `null` — výsledek by se nedal jednoznačně přiřadit.
     *
     * @return array{status:string,submitted_at:?string,part_reference:string}|null
     */
    public function singlePartReceiptTarget(
        int $supplierId,
        string $environment,
        int $submissionId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT submission.status, submission.submitted_at,
                    part.part_reference
               FROM payroll_submissions submission
               JOIN payroll_submission_parts part
                 ON part.supplier_id = submission.supplier_id
                AND part.environment = submission.environment
                AND part.submission_id = submission.id
              WHERE submission.supplier_id = ?
                AND submission.environment = ?
                AND submission.id = ?
              LIMIT 2',
        );
        $statement->execute([$supplierId, $environment, $submissionId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || !is_array($rows[0])) {
            return null;
        }
        $row = $rows[0];

        return [
            'status' => (string) $row['status'],
            'submitted_at' => $row['submitted_at'] === null ? null : (string) $row['submitted_at'],
            'part_reference' => (string) $row['part_reference'],
        ];
    }

    /**
     * Poslední řádek odchozí fronty datové schránky, který k podání patří.
     *
     * Je to jediné místo, kde se dá DOLOŽIT, že zpráva aplikaci opustila:
     * `dispatch_state`, doručenka a datum doručení. Stav podání sám o sobě
     * důkaz není — `submitted` může znamenat i to, že se odeslání teprve
     * zapsalo. Bez tohohle rozlišení by šlo zahodit a podat znovu i podání,
     * které úřad prokazatelně dostal, a účetní by u něj vyrobila duplicitu.
     *
     * Odeslaná zpráva s dokumentem, který po zamítnutí nahradilo nové znění, se
     * nepočítá: o aktuálním znění nic nedokládá.
     *
     * Podání odeslané VREPem tady legitimně nemá nic; jeho stopa jsou pokusy
     * ({@see PayrollSubmissionTransportAttemptRepository}).
     *
     * @return array{
     *   id:int,row_version:int,dispatch_state:string,acceptance_state:string,
     *   dispatch_mode:string,delivered_at:?string,receipt_document_id:?int,
     *   external_message_id:?string,recipient_box_id:?string
     * }|null
     */
    public function findDispatchOutboxForSubmission(
        int $supplierId,
        string $environment,
        int $submissionId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT outbox.id, outbox.row_version, outbox.dispatch_state,
                    outbox.acceptance_state, outbox.dispatch_mode,
                    outbox.delivered_at, outbox.receipt_document_id,
                    outbox.external_message_id, outbox.recipient_box_id
               FROM submission_outbox outbox
               JOIN payroll_submission_artifacts queued_artifact
                 ON queued_artifact.supplier_id = outbox.supplier_id
                AND queued_artifact.environment = outbox.environment
                AND queued_artifact.id = outbox.artifact_id
              WHERE outbox.supplier_id = ?
                AND outbox.environment = ?
                AND outbox.channel = "isds"
                AND outbox.artifact_kind = "payroll_submission"
                AND queued_artifact.submission_id = ?
                AND NOT (outbox.dispatch_state IN ("sent", "delivered")
                         AND ' . self::SUPERSEDED_ARTIFACT_SQL . ')
              -- Nejnovější řádek: opakované zařazení do fronty (zrušený
              -- koncept, druhý pokus) zakládá další, a rozhoduje ten poslední.
              ORDER BY outbox.id DESC
              LIMIT 1',
        );
        $statement->execute([$supplierId, $environment, $submissionId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'row_version' => (int) $row['row_version'],
            'dispatch_state' => (string) $row['dispatch_state'],
            'acceptance_state' => (string) $row['acceptance_state'],
            'dispatch_mode' => (string) $row['dispatch_mode'],
            'delivered_at' => $row['delivered_at'] === null
                ? null
                : (string) $row['delivered_at'],
            'receipt_document_id' => $row['receipt_document_id'] === null
                ? null
                : (int) $row['receipt_document_id'],
            'external_message_id' => $row['external_message_id'] === null
                ? null
                : (string) $row['external_message_id'],
            'recipient_box_id' => $row['recipient_box_id'] === null
                ? null
                : (string) $row['recipient_box_id'],
        ];
    }

    /**
     * Totéž pro celou stránku přehledu najednou.
     *
     * Přehled potřebuje u KAŽDÉHO řádku vědět, jestli je doručení doložené —
     * podle toho se rozhoduje, jestli u něj svítí tlačítko. Volat kvůli tomu
     * {@see self::findDispatchOutboxForSubmission()} v cyklu by při padesáti
     * řádcích znamenalo padesát dotazů.
     *
     * @param  list<int> $submissionIds
     * @return array<int,array{
     *   id:int,row_version:int,dispatch_state:string,acceptance_state:string,
     *   dispatch_mode:string,delivered_at:?string,receipt_document_id:?int,
     *   external_message_id:?string,recipient_box_id:?string
     * }> klíčem je `submission_id`
     */
    public function dispatchOutboxesBySubmission(
        int $supplierId,
        string $environment,
        array $submissionIds,
    ): array {
        $submissionIds = array_values(array_unique(array_filter(
            $submissionIds,
            static fn (int $id): bool => $id > 0,
        )));
        if ($submissionIds === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($submissionIds), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT queued_artifact.submission_id, outbox.id, outbox.row_version,
                    outbox.dispatch_state, outbox.acceptance_state,
                    outbox.dispatch_mode, outbox.delivered_at,
                    outbox.receipt_document_id, outbox.external_message_id,
                    outbox.recipient_box_id
               FROM submission_outbox outbox
               JOIN payroll_submission_artifacts queued_artifact
                 ON queued_artifact.supplier_id = outbox.supplier_id
                AND queued_artifact.environment = outbox.environment
                AND queued_artifact.id = outbox.artifact_id
              WHERE outbox.supplier_id = ?
                AND outbox.environment = ?
                AND outbox.channel = "isds"
                AND outbox.artifact_kind = "payroll_submission"
                AND queued_artifact.submission_id IN (' . $placeholders . ')
                AND NOT (outbox.dispatch_state IN ("sent", "delivered")
                         AND ' . self::SUPERSEDED_ARTIFACT_SQL . ')
              -- Vzestupně, aby poslední zápis do mapy byl ten NEJNOVĚJŠÍ —
              -- stejné pravidlo jako u findDispatchOutboxForSubmission().
              ORDER BY outbox.id ASC',
        );
        $statement->execute([$supplierId, $environment, ...$submissionIds]);

        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $result[(int) $row['submission_id']] = [
                'id' => (int) $row['id'],
                'row_version' => (int) $row['row_version'],
                'dispatch_state' => (string) $row['dispatch_state'],
                'acceptance_state' => (string) $row['acceptance_state'],
                'dispatch_mode' => (string) $row['dispatch_mode'],
                'delivered_at' => $row['delivered_at'] === null
                    ? null
                    : (string) $row['delivered_at'],
                'receipt_document_id' => $row['receipt_document_id'] === null
                    ? null
                    : (int) $row['receipt_document_id'],
                'external_message_id' => $row['external_message_id'] === null
                    ? null
                    : (string) $row['external_message_id'],
                'recipient_box_id' => $row['recipient_box_id'] === null
                    ? null
                    : (string) $row['recipient_box_id'],
            ];
        }

        return $result;
    }

    /**
     * @return array{
     *   id:int,submission_id:int,part_id:?int,content_ciphertext:string,
     *   byte_size:int,artifact_sha256:string,environment:string,
     *   artifact_kind:string,direction:string,mime_type:string,
     *   xsd_version:?string,catalog_version:?string,channel:string
     * }|null
     */
    /**
     * Údaje pro název souboru artefaktu ({@see \MyInvoice\Service\Payroll\Submission\PayrollSubmissionFilename}).
     *
     * @return array{agenda_code:string,period_start:string,subject_reference:string,submission_kind:string,part_id:?int,business_id:?string,mime_type:string}|null
     */
    public function artifactFilenameFacts(int $supplierId, int $artifactId): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT obligation.agenda_code,
                    COALESCE(registration.due_on, obligation.period_start) AS period_start,
                    obligation.subject_reference, submission.submission_kind,
                    artifact.part_id, artifact.mime_type, supplier.ic
               FROM payroll_submission_artifacts artifact
               JOIN payroll_submissions submission
                 ON submission.supplier_id = artifact.supplier_id
                AND submission.environment = artifact.environment
                AND submission.id = artifact.submission_id
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
               LEFT JOIN payroll_submission_deadlines registration
                 ON registration.supplier_id = obligation.supplier_id
                AND registration.environment = obligation.environment
                AND registration.obligation_id = obligation.id
                AND registration.deadline_kind = "regular"
                AND registration.ruleset_id = ?
               JOIN supplier
                 ON supplier.id = artifact.supplier_id
              WHERE artifact.supplier_id = ? AND artifact.id = ?',
        );
        $statement->execute([PayrollEmployeeRegistrationDeadlinePolicy::REGISTRATION_RULESET_ID, $supplierId, $artifactId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !is_array($row)) {
            return null;
        }

        return [
            'agenda_code' => (string) $row['agenda_code'],
            'period_start' => (string) $row['period_start'],
            'subject_reference' => (string) $row['subject_reference'],
            'submission_kind' => (string) $row['submission_kind'],
            'part_id' => $row['part_id'] === null ? null : (int) $row['part_id'],
            'business_id' => $row['ic'] === null ? null : (string) $row['ic'],
            'mime_type' => (string) $row['mime_type'],
        ];
    }

    public function findArtifact(int $supplierId, int $artifactId): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, submission_id, part_id, content_ciphertext,
                    byte_size, artifact_sha256, environment, artifact_kind,
                    direction, mime_type, xsd_version, catalog_version, channel
               FROM payroll_submission_artifacts
              WHERE supplier_id = ? AND id = ?',
        );
        $statement->execute([$supplierId, $artifactId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'soubor podání');

        return [
            'id' => self::integer($row, 'id'),
            'submission_id' => self::integer($row, 'submission_id'),
            'part_id' => self::nullableInteger($row, 'part_id'),
            'content_ciphertext' => self::string(
                $row,
                'content_ciphertext',
            ),
            'byte_size' => self::integer($row, 'byte_size'),
            'artifact_sha256' => self::hash($row, 'artifact_sha256'),
            'environment' => self::string($row, 'environment'),
            'artifact_kind' => self::string($row, 'artifact_kind'),
            'direction' => self::string($row, 'direction'),
            'mime_type' => self::string($row, 'mime_type'),
            'xsd_version' => self::nullableString($row, 'xsd_version'),
            'catalog_version' => self::nullableString(
                $row,
                'catalog_version',
            ),
            'channel' => self::string($row, 'channel'),
        ];
    }

    /**
     * @return array{
     *   id:int,submission_id:int,artifact_id:int,remote_status:?string,
     *   summary_hash:string,request_fingerprint:string
     * }|null
     */
    public function findReceiptByIdempotencyForUpdate(
        int $supplierId,
        string $idempotencyKeyHash,
        string $environment = 'production',
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, submission_id, artifact_id,
                    remote_status, summary_hash, request_fingerprint
               FROM payroll_submission_receipts
              WHERE supplier_id = ? AND environment = ?
                AND idempotency_key_hash = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $environment, $idempotencyKeyHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'protokol podání');

        return [
            'id' => self::integer($row, 'id'),
            'submission_id' => self::integer($row, 'submission_id'),
            'artifact_id' => self::integer($row, 'artifact_id'),
            'remote_status' => self::nullableString($row, 'remote_status'),
            'summary_hash' => self::hash($row, 'summary_hash'),
            'request_fingerprint' => self::hash(
                $row,
                'request_fingerprint',
            ),
        ];
    }

    /**
     * Uložený protokol jednoho podání i s tím, jestli už k témuž dokumentu
     * existuje ověřený protokol.
     *
     * Protokoly jsou neměnné (trigger `trg_payroll_submission_receipt_update`),
     * takže znovu ověřený protokol je NOVÝ řádek se stejným otiskem. Neověřený
     * řádek zůstává v historii a „vyřízený" je právě tehdy, když vedle něj stojí
     * ověřený se stejným `summary_hash`.
     *
     * @return array{
     *   id:int,submission_id:int,artifact_id:int,artifact_channel:string,
     *   receipt_reference:string,correlation_reference:?string,
     *   protocol_code:string,remote_status:?string,verification_status:string,
     *   summary_hash:string,trusted_receipt_id:?int,trusted_remote_status:?string
     * }|null
     */
    public function findStoredReceipt(
        int $supplierId,
        string $environment,
        int $submissionId,
        int $receiptId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT receipt.id, receipt.submission_id, receipt.artifact_id,
                    artifact.channel AS artifact_channel,
                    receipt.receipt_reference, receipt.correlation_reference,
                    receipt.protocol_code, receipt.remote_status,
                    receipt.verification_status, receipt.summary_hash,
                    twin.id AS trusted_receipt_id,
                    twin.remote_status AS trusted_remote_status
               FROM payroll_submission_receipts receipt
               JOIN payroll_submission_artifacts artifact
                 ON artifact.supplier_id = receipt.supplier_id
                AND artifact.environment = receipt.environment
                AND artifact.submission_id = receipt.submission_id
                AND artifact.id = receipt.artifact_id
               LEFT JOIN payroll_submission_receipts twin
                 ON twin.id = (
                    SELECT MIN(candidate.id)
                      FROM payroll_submission_receipts candidate
                     WHERE candidate.supplier_id = receipt.supplier_id
                       AND candidate.environment = receipt.environment
                       AND candidate.submission_id = receipt.submission_id
                       AND candidate.verification_status = "trusted"
                       AND candidate.summary_hash = receipt.summary_hash
                 )
              WHERE receipt.supplier_id = ? AND receipt.environment = ?
                AND receipt.submission_id = ? AND receipt.id = ?',
        );
        $statement->execute([$supplierId, $environment, $submissionId, $receiptId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'protokol podání');

        return [
            'id' => self::integer($row, 'id'),
            'submission_id' => self::integer($row, 'submission_id'),
            'artifact_id' => self::integer($row, 'artifact_id'),
            'artifact_channel' => self::string($row, 'artifact_channel'),
            'receipt_reference' => self::string($row, 'receipt_reference'),
            'correlation_reference' => self::nullableString($row, 'correlation_reference'),
            'protocol_code' => self::string($row, 'protocol_code'),
            'remote_status' => self::nullableString($row, 'remote_status'),
            'verification_status' => self::string($row, 'verification_status'),
            'summary_hash' => self::hash($row, 'summary_hash'),
            'trusted_receipt_id' => $row['trusted_receipt_id'] === null
                ? null
                : self::integer($row, 'trusted_receipt_id'),
            'trusted_remote_status' => self::nullableString($row, 'trusted_remote_status'),
        ];
    }

    public function insertReceipt(
        int $supplierId,
        string $environment,
        int $submissionId,
        ?int $partId,
        int $artifactId,
        string $receiptReference,
        ?string $correlationReference,
        string $protocolCode,
        ?string $remoteStatus,
        string $verificationStatus,
        string $summaryHash,
        string $requestFingerprint,
        string $idempotencyKeyHash,
        string $receivedAt,
        ?int $importedBy,
    ): int {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO payroll_submission_receipts
                (supplier_id, environment, submission_id, part_id, artifact_id,
                  receipt_reference, correlation_reference, protocol_code,
                  remote_status, verification_status, summary_hash,
                  request_fingerprint, idempotency_key_hash,
                  received_at, imported_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $submissionId,
            $partId,
            $artifactId,
            $receiptReference,
            $correlationReference,
            $protocolCode,
            $remoteStatus,
            $verificationStatus,
            $summaryHash,
            $requestFingerprint,
            $idempotencyKeyHash,
            $receivedAt,
            $importedBy,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function insertJmhzProtocolFormOutcome(
        int $supplierId,
        string $environment,
        int $submissionId,
        int $receiptId,
        int $artifactId,
        ?int $partId,
        string $formGuid,
        ?int $protocolStatusCode,
        ?string $protocolStatusName,
        ?string $remoteStatus,
        ?string $externalPersonReference,
        ?string $externalEmploymentReference,
        int $errorCount,
        string $errorsCiphertext,
        string $errorsSha256,
    ): int {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO payroll_jmhz_protocol_form_outcomes
                (supplier_id, environment, submission_id, receipt_id,
                 artifact_id, part_id, form_guid, protocol_status_code,
                 protocol_status_name, remote_status,
                 external_person_reference, external_employment_reference,
                 error_count, errors_ciphertext, errors_sha256)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $submissionId,
            $receiptId,
            $artifactId,
            $partId,
            $formGuid,
            $protocolStatusCode,
            $protocolStatusName,
            $remoteStatus,
            $externalPersonReference,
            $externalEmploymentReference,
            $errorCount,
            $errorsCiphertext,
            $errorsSha256,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public function listJmhzProtocolFormOutcomes(
        int $supplierId,
        string $environment,
        int $receiptId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, supplier_id, environment, submission_id, receipt_id,
                    artifact_id, part_id, form_guid, protocol_status_code,
                    protocol_status_name, remote_status,
                    external_person_reference, external_employment_reference,
                    error_count, errors_ciphertext, errors_sha256, created_at
               FROM payroll_jmhz_protocol_form_outcomes
              WHERE supplier_id = ? AND environment = ? AND receipt_id = ?
              ORDER BY id',
        );
        $statement->execute([$supplierId, $environment, $receiptId]);
        $outcomes = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = self::associativeRow($row, 'výsledek formuláře protokolu JMHZ');
            foreach ([
                'id', 'supplier_id', 'submission_id', 'receipt_id',
                'artifact_id', 'error_count',
            ] as $field) {
                $row[$field] = self::integer($row, $field);
            }
            $row['part_id'] = self::nullableInteger($row, 'part_id');
            $row['protocol_status_code'] = self::nullableInteger(
                $row,
                'protocol_status_code',
            );
            $outcomes[] = $row;
        }

        return $outcomes;
    }

    /**
     * Kolik chyb protokol vytkl kterému PRACOVNÍMU VZTAHU v celém řetězci.
     *
     * Obrazovka opravy podle toho zvýrazní a předvybere právě ty zaměstnance,
     * na které si ČSSZ stěžovala. U padesáti lidí je to rozdíl mezi kliknutím
     * a ručním procházením seznamu.
     *
     * Počítá se jen z DŮVĚRYHODNÝCH protokolů třídy `CSSZ_JMHZ`; neověřený
     * doklad nesmí nikoho označit.
     *
     * Klíčem je GUID FORMULÁŘE, ne identifikátor vztahu. Protokol o zpracování
     * uvádí u chyby jen `idFormulare` a starší uložené výsledky proto identitu
     * zaměstnance vůbec nenesou. Na vztah se to přeloží až u volajícího podle
     * zmrazené datové věty, takže označení funguje i pro protokoly, které se
     * naimportovaly dřív — přeimportovat je nejde, idempotence to správně
     * odmítne.
     *
     * @param list<int> $submissionIds řetězec podání za období
     * @return array<string,int> GUID formuláře → počet vytknutých chyb
     */
    public function jmhzProtocolErrorCountsByForm(
        int $supplierId,
        string $environment,
        array $submissionIds,
    ): array {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $submissionIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT outcome.form_guid AS form_guid,
                    SUM(outcome.error_count) AS errors
               FROM payroll_jmhz_protocol_form_outcomes outcome
               JOIN payroll_submission_receipts receipt
                 ON receipt.supplier_id = outcome.supplier_id
                AND receipt.environment = outcome.environment
                AND receipt.id = outcome.receipt_id
              WHERE outcome.supplier_id = ?
                AND outcome.environment = ?
                AND outcome.submission_id IN (' . $placeholders . ')
                AND outcome.error_count > 0
                AND receipt.verification_status = "trusted"
                AND receipt.protocol_code = "CSSZ_JMHZ"
              GROUP BY outcome.form_guid',
        );
        $statement->execute([$supplierId, $environment, ...$ids]);
        $counts = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row) || !is_string($row['form_guid'] ?? null)) {
                continue;
            }
            $counts[strtoupper((string) $row['form_guid'])] = (int) $row['errors'];
        }

        return $counts;
    }

    /**
     * Formuláře JMHZ, u kterých ověřený protokol ČSSZ doložil OBA zákonné
     * identifikátory — OIČ / IK MPSV (10051) a ID PPV (10228).
     *
     * ── Proč tak úzké síto ──────────────────────────────────────────────────
     * Z těchhle řádků se přebírá identita do evidence, tedy do údaje, kterým
     * pak jede každé další hlášení. Proto musí platit všechno najednou:
     * protokol je `trusted` (podepsaný ČSSZ a spárovaný přes CorrelationID),
     * jeho třída je `CSSZ_JMHZ`, hlášení jako celek ČSSZ přijala aspoň
     * částečně a KONKRÉTNÍ formulář je přijatý. Zamítnutý formulář uvnitř
     * přijatého podání identifikátor nezakládá — ČSSZ ho v takovém případě
     * jen opisuje zpět z toho, co jsme poslali.
     *
     * `EXISTS` místo `JOIN` na části podání je záměr: outcome s `part_id`
     * NULL by se přes JOIN vynásobil počtem částí a tentýž identifikátor by
     * se zpracoval vícekrát.
     *
     * Datum přijetí protokolu je jediné datum, které tahle tabulka zná;
     * `datumProtokolu` z těla protokolu se u výsledků formulářů neukládá.
     * Slouží proto jako platnost od — je to den, kdy nám ČSSZ číslo doložila.
     *
     * @return list<array{
     *   form_guid:string,receipt_reference:?string,effective_on:string,
     *   external_person_reference:string,external_employment_reference:string
     * }>
     */
    public function acceptedJmhzFormIdentityOutcomes(
        int $supplierId,
        string $environment,
        int $submissionId,
        int $receiptId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT outcome.form_guid, receipt.receipt_reference,
                    DATE(receipt.received_at) AS effective_on,
                    outcome.external_person_reference,
                    outcome.external_employment_reference
               FROM payroll_submission_receipts receipt
               JOIN payroll_submissions submission
                 ON submission.supplier_id = receipt.supplier_id
                AND submission.environment = receipt.environment
                AND submission.id = receipt.submission_id
               JOIN payroll_jmhz_protocol_form_outcomes outcome
                 ON outcome.supplier_id = receipt.supplier_id
                AND outcome.environment = receipt.environment
                AND outcome.submission_id = receipt.submission_id
                AND outcome.receipt_id = receipt.id
              WHERE receipt.supplier_id = ?
                AND receipt.environment = ?
                AND receipt.submission_id = ?
                AND receipt.id = ?
                AND receipt.protocol_code = "CSSZ_JMHZ"
                AND receipt.verification_status = "trusted"
                AND receipt.remote_status IN ("accepted", "partially_accepted")
                AND submission.status IN ("accepted", "partially_accepted")
                AND outcome.remote_status = "accepted"
                AND outcome.external_person_reference IS NOT NULL
                AND outcome.external_employment_reference IS NOT NULL
                AND EXISTS (
                    SELECT 1
                      FROM payroll_submission_parts part
                     WHERE part.supplier_id = submission.supplier_id
                       AND part.environment = submission.environment
                       AND part.submission_id = submission.id
                       AND part.agenda_code = "JMHZ25"
                       AND (
                           outcome.part_id IS NULL
                           OR outcome.part_id = part.id
                       )
                )
              ORDER BY outcome.id',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $submissionId,
            $receiptId,
        ]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = self::associativeRow($row, 'identita formuláře JMHZ');
            $rows[] = [
                'form_guid' => self::string($row, 'form_guid'),
                'receipt_reference' => self::nullableString(
                    $row,
                    'receipt_reference',
                ),
                'effective_on' => self::string($row, 'effective_on'),
                'external_person_reference' => self::string(
                    $row,
                    'external_person_reference',
                ),
                'external_employment_reference' => self::string(
                    $row,
                    'external_employment_reference',
                ),
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{
     *   receipt_id:int,verification_status:string,remote_status:?string,
     *   protocol_code:string,form_guid:?string,form_remote_status:?string,
     *   external_person_reference:?string,external_employment_reference:?string
     * }>
     */
    public function listJmhzReceiptEvidenceForSubmission(
        int $supplierId,
        string $environment,
        int $submissionId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT receipt.id AS receipt_id, receipt.verification_status,
                    receipt.remote_status, receipt.protocol_code,
                    outcome.form_guid,
                    outcome.remote_status AS form_remote_status,
                    outcome.external_person_reference,
                    outcome.external_employment_reference
               FROM payroll_submission_receipts receipt
               LEFT JOIN payroll_jmhz_protocol_form_outcomes outcome
                 ON outcome.supplier_id = receipt.supplier_id
                AND outcome.environment = receipt.environment
                AND outcome.receipt_id = receipt.id
              WHERE receipt.supplier_id = ? AND receipt.environment = ?
                AND receipt.submission_id = ?
              ORDER BY receipt.received_at, receipt.id, outcome.id',
        );
        $statement->execute([$supplierId, $environment, $submissionId]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = self::associativeRow($row, 'důkaz protokolu JMHZ');
            $rows[] = [
                'receipt_id' => self::integer($row, 'receipt_id'),
                'verification_status' => self::string($row, 'verification_status'),
                'remote_status' => self::nullableString($row, 'remote_status'),
                'protocol_code' => self::string($row, 'protocol_code'),
                'form_guid' => self::nullableString($row, 'form_guid'),
                'form_remote_status' => self::nullableString($row, 'form_remote_status'),
                'external_person_reference' => self::nullableString(
                    $row,
                    'external_person_reference',
                ),
                'external_employment_reference' => self::nullableString(
                    $row,
                    'external_employment_reference',
                ),
            ];
        }

        return $rows;
    }

    /**
     * @param bool $resetDispatchEvidence smazat stopy po odeslání místo jejich
     *                                    zachování — jen pro návrat podání do
     *                                    předodeslaného stavu, viz níže
     */
    public function updateSubmissionStatus(
        int $supplierId,
        int $submissionId,
        int $expectedRowVersion,
        string $status,
        ?string $correlationReference,
        ?string $submittedAt,
        ?string $decidedAt,
        bool $resetDispatchEvidence = false,
    ): int {
        return $this->transaction(function () use (
            $supplierId,
            $submissionId,
            $expectedRowVersion,
            $status,
            $correlationReference,
            $submittedAt,
            $decidedAt,
            $resetDispatchEvidence,
        ): int {
            if (!in_array($status, ['accepted', 'superseded', 'cancelled_in_time'], true)) {
                $this->yearClose->assertOpenForSubmission($supplierId, $submissionId);
            }
            // Datumy i correlation se normálně jen DOPLŇUJÍ (`COALESCE`): stavový
            // automat chodí dopředu, takže „nepředal jsem hodnotu" znamená
            // „nesahej na to, co už je zapsané". Přesně na tom ale stál slepý
            // konec, kvůli kterému vznikl návrat na `ready`: řádek se vracel do
            // předodeslaného stavu s vyplněným `submitted_at` a zápis padal na
            // `chk_payroll_submissions_dates`. A i kdyby prošel, correlation po
            // původním pokusu by nové odeslání shodila na „Correlation reference
            // podání je neměnná." — druhý slepý konec o krok dál. Vyčištění je
            // proto vědomé a explicitní, ne vedlejší efekt předání NULL.
            $statement = $this->db->pdo()->prepare(
                'UPDATE payroll_submissions
                    SET status = ?,
                        correlation_reference = CASE
                          WHEN ? THEN NULL
                          ELSE COALESCE(?, correlation_reference) END,
                        submitted_at = CASE
                          WHEN ? THEN NULL
                          ELSE COALESCE(?, submitted_at) END,
                        decided_at = CASE
                          WHEN ? THEN NULL
                          ELSE COALESCE(?, decided_at) END,
                        row_version = row_version + 1
                  WHERE supplier_id = ?
                    AND id = ?
                    AND row_version = ?',
            );
            $reset = $resetDispatchEvidence ? 1 : 0;
            $statement->execute([
                $status,
                $reset,
                $correlationReference,
                $reset,
                $submittedAt,
                $reset,
                $decidedAt,
                $supplierId,
                $submissionId,
                $expectedRowVersion,
            ]);
            if ($statement->rowCount() !== 1) {
                throw new PayrollSubmissionConflictException(
                    'Podání se mezitím změnilo.',
                );
            }

            return $expectedRowVersion + 1;
        });
    }

    /**
     * Kanál, kterým podání SKUTEČNĚ odešlo.
     *
     * Zmrazení zakládá podání na výchozím kanálu agendy, jenže datová schránka
     * je u JMHZ rovnocenná cesta a zvolí se až při odeslání. Dokud se sloupec
     * nepřepsal, mířil zbytek řetězce jinam, než kudy zpráva šla: protokol
     * z datovky spadl na „Kanál protokolu neodpovídá podání." a dotaz na stav
     * se marně ptal VREP.
     *
     * Zápis je jednosměrný v tom smyslu, že se dělá proti doloženému odeslání
     * (řádek odchozí fronty), ne podle přání volajícího.
     */
    public function updateSubmissionChannel(
        int $supplierId,
        int $submissionId,
        int $expectedRowVersion,
        string $channel,
    ): int {
        $statement = $this->db->pdo()->prepare(
            'UPDATE payroll_submissions
                SET channel = ?,
                    row_version = row_version + 1
              WHERE supplier_id = ?
                AND id = ?
                AND row_version = ?',
        );
        $statement->execute([
            $channel,
            $supplierId,
            $submissionId,
            $expectedRowVersion,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new PayrollSubmissionConflictException(
                'Podání se mezitím změnilo.',
            );
        }

        return $expectedRowVersion + 1;
    }

    public function bumpSubmissionVersion(
        int $supplierId,
        int $submissionId,
        int $expectedRowVersion,
    ): int {
        $statement = $this->db->pdo()->prepare(
            'UPDATE payroll_submissions
                SET row_version = row_version + 1
              WHERE supplier_id = ?
                AND id = ?
                AND row_version = ?',
        );
        $statement->execute([
            $supplierId,
            $submissionId,
            $expectedRowVersion,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new PayrollSubmissionConflictException(
                'Podání se mezitím změnilo.',
            );
        }

        return $expectedRowVersion + 1;
    }

    public function updateObligationStatus(
        int $supplierId,
        string $environment,
        int $obligationId,
        int $expectedRowVersion,
        string $status,
    ): void {
        $statement = $this->db->pdo()->prepare(
            'UPDATE payroll_obligations
                SET status = ?, row_version = row_version + 1
              WHERE supplier_id = ?
                AND environment = ?
                AND id = ?
                AND row_version = ?',
        );
        $statement->execute([
            $status,
            $supplierId,
            $environment,
            $obligationId,
            $expectedRowVersion,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new PayrollSubmissionConflictException(
                'Povinnost podání se mezitím změnila.',
            );
        }
    }

    public function insertIssue(
        int $supplierId,
        string $environment,
        int $submissionId,
        ?int $partId,
        string $severity,
        string $validationStage,
        string $issueCode,
        ?string $entityType,
        ?string $entityReference,
        ?string $detailsCiphertext,
        ?string $detailsHash,
        ?int $createdBy,
    ): int {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO payroll_submission_issues
                (supplier_id, environment, submission_id, part_id, severity,
                 validation_stage, issue_code, entity_type,
                 entity_reference, details_ciphertext, details_hash,
                 created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $supplierId,
            $environment,
            $submissionId,
            $partId,
            $severity,
            $validationStage,
            $issueCode,
            $entityType,
            $entityReference,
            $detailsCiphertext,
            $detailsHash,
            $createdBy,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function insertAgendaMatrix(
        int $supplierId,
        string $agendaCode,
        string $validFrom,
        ?string $validTo,
        string $replacementMode,
        string $rulesetId,
        string $rulesetHash,
        ?int $createdBy,
    ): int {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO payroll_agenda_matrix
                (supplier_id, agenda_code, valid_from, valid_to,
                 replacement_mode, ruleset_id, ruleset_hash, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([
            $supplierId,
            $agendaCode,
            $validFrom,
            $validTo,
            $replacementMode,
            $rulesetId,
            $rulesetHash,
            $createdBy,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * @return array{
     *   id:int,valid_to:?string,replacement_mode:string,
     *   ruleset_id:string,ruleset_hash:string
     * }|null
     */
    public function findAgendaMatrixByStartForUpdate(
        int $supplierId,
        string $agendaCode,
        string $validFrom,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, valid_to, replacement_mode, ruleset_id, ruleset_hash
               FROM payroll_agenda_matrix
              WHERE supplier_id = ?
                AND agenda_code = ?
                AND valid_from = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $agendaCode, $validFrom]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'řádek matice agendy');

        return [
            'id' => self::integer($row, 'id'),
            'valid_to' => self::nullableString($row, 'valid_to'),
            'replacement_mode' => self::string($row, 'replacement_mode'),
            'ruleset_id' => self::string($row, 'ruleset_id'),
            'ruleset_hash' => self::hash($row, 'ruleset_hash'),
        ];
    }

    public function agendaMatrixOverlapsForUpdate(
        int $supplierId,
        string $agendaCode,
        string $validFrom,
        ?string $validTo,
    ): bool {
        $statement = $this->db->pdo()->prepare(
            'SELECT id
               FROM payroll_agenda_matrix
              WHERE supplier_id = ?
                AND agenda_code = ?
                AND valid_from <= COALESCE(?, "9999-12-31")
                AND COALESCE(valid_to, "9999-12-31") >= ?
              LIMIT 1
              FOR UPDATE',
        );
        $statement->execute([
            $supplierId,
            $agendaCode,
            $validTo,
            $validFrom,
        ]);

        return $statement->fetchColumn() !== false;
    }

    public function effectiveAgendaReplacementMode(
        int $supplierId,
        string $agendaCode,
        string $onDate,
    ): ?string {
        $statement = $this->db->pdo()->prepare(
            'SELECT replacement_mode
               FROM payroll_agenda_matrix
              WHERE supplier_id = ?
                AND agenda_code = ?
                AND valid_from <= ?
                AND (valid_to IS NULL OR valid_to >= ?)
              ORDER BY valid_from DESC
              LIMIT 1',
        );
        $statement->execute([
            $supplierId,
            $agendaCode,
            $onDate,
            $onDate,
        ]);
        $value = $statement->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return array{
     *   status:string,period_start:string,result_snapshot_hash:?string,
     *   run_id:int,office_id:?int
     * }|null
     */
    public function approvedRevisionScope(
        int $supplierId,
        int $revisionId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT revision.status, run.period_start,
                    revision.result_snapshot_hash, run.id AS run_id,
                    run.office_id
               FROM payroll_run_revisions revision
               JOIN payroll_runs run
                 ON run.supplier_id = revision.supplier_id
                AND run.id = revision.run_id
              WHERE revision.supplier_id = ?
                AND revision.id = ?',
        );
        $statement->execute([$supplierId, $revisionId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::associativeRow($row, 'zdrojovou revizi podání');

        return [
            'status' => self::string($row, 'status'),
            'period_start' => self::string($row, 'period_start'),
            'result_snapshot_hash' => self::nullableString(
                $row,
                'result_snapshot_hash',
            ),
            'run_id' => self::integer($row, 'run_id'),
            'office_id' => self::nullableInteger($row, 'office_id'),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{
     *   id:int,status:string,row_version:int,request_fingerprint:string,
     *   source_snapshot_hash:string,submission_kind:string,channel:string,
     *   environment:string,obligation_id:int,corrects_submission_id:?int,
     *   correlation_reference:?string
     * }
     */
    private static function submissionRow(array $row): array
    {
        return [
            'id' => self::integer($row, 'id'),
            'status' => self::string($row, 'status'),
            'row_version' => self::integer($row, 'row_version'),
            'request_fingerprint' => self::hash(
                $row,
                'request_fingerprint',
            ),
            'source_snapshot_hash' => self::hash(
                $row,
                'source_snapshot_hash',
            ),
            'submission_kind' => self::string($row, 'submission_kind'),
            'channel' => self::string($row, 'channel'),
            'environment' => self::string($row, 'environment'),
            'obligation_id' => self::integer($row, 'obligation_id'),
            'corrects_submission_id' => self::nullableInteger(
                $row,
                'corrects_submission_id',
            ),
            'correlation_reference' => self::nullableString(
                $row,
                'correlation_reference',
            ),
        ];
    }

    /** @param array<string,mixed> $row */
    private static function integer(array $row, string $field): int
    {
        $value = $row[$field] ?? null;
        if (!is_int($value) && !is_string($value)) {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není celé číslo.",
            );
        }
        $normalized = filter_var($value, FILTER_VALIDATE_INT);
        if ($normalized === false) {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není celé číslo.",
            );
        }

        return $normalized;
    }

    /** @param array<string,mixed> $row */
    private static function nullableInteger(
        array $row,
        string $field,
    ): ?int {
        return ($row[$field] ?? null) === null
            ? null
            : self::integer($row, $field);
    }

    /** @param array<string,mixed> $row */
    private static function string(array $row, string $field): string
    {
        $value = $row[$field] ?? null;
        if (!is_string($value) || $value === '') {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není neprázdný text.",
            );
        }

        return $value;
    }

    /** @param array<string,mixed> $row */
    private static function nullableString(
        array $row,
        string $field,
    ): ?string {
        $value = $row[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není text.",
            );
        }

        return $value === '' ? null : $value;
    }

    /** @param array<string,mixed> $row */
    private static function hash(array $row, string $field): string
    {
        $value = self::string($row, $field);
        if (preg_match('/^[0-9a-f]{64}$/D', $value) !== 1) {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není SHA-256.",
            );
        }

        return $value;
    }

    /** @return array<string,mixed> */
    private static function associativeRow(
        mixed $value,
        string $context,
    ): array {
        if (!is_array($value) || array_is_list($value)) {
            throw new \UnexpectedValueException(
                "Databáze vrátila neplatný {$context}.",
            );
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException(
                    "Databázový {$context} nemá textové klíče.",
                );
            }
            $result[$key] = $item;
        }

        return $result;
    }
}
