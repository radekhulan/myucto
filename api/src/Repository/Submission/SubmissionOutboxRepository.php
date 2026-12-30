<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Submission;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionTransportAttemptRepository;
use MyInvoice\Service\Payroll\Submission\PayrollDispatchGate;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\AnonymizedCloneSubmissionProvenance;
use MyInvoice\Service\Tax\Return\IncomeTaxSubmissionGate;
use PDO;
use PDOException;
use MyInvoice\Support\PeriodFilter;

/**
 * Odchozí fronta podání (migrace 1381).
 *
 * Projekce {@see COLUMNS} vědomě neobsahuje `idempotency_key_hash` — stejně
 * jako u `PayrollSubmissionTransportAttemptRepository`. Klíč slouží k hlídání
 * duplicit, ne k zobrazování.
 *
 * Všechny mutace jdou přes {@see mutate()} s optimistickým zámkem
 * (`row_version`), protože DB trigger vyžaduje posun právě o jedničku.
 *
 * ── Časy jsou v čase aplikace ───────────────────────────────────────────────
 * Všechny sloupce `*_at` nese fronta v čase aplikace (`app.timezone`, tedy
 * v zóně, kterou {@see Connection} nastavuje spojení), stejně jako výchozí
 * `created_at`. Události se proto zapisují přes `NOW()` a časy z kanálu
 * (doručenka, ruční odeslání) se před zápisem převedou do zóny aplikace.
 * Dřív se události psaly přes `UTC_TIMESTAMP()`: řádek pak vypadal odeslaný
 * hodinu před založením, den podání daňového tvrzení
 * ({@see \MyInvoice\Service\Epo\Isds\TaxSubmissionDispatchProjection}) četl
 * UTC jako místní čas a odeslání krátce po půlnoci posledního dne lhůty
 * vypadalo jako podané včas. Řádky z té doby převedla migrace 2339; značka
 * `time_basis` (výchozí `app`) říká, že řádek už je v čase aplikace.
 */
final class SubmissionOutboxRepository
{
    private const TABLE = 'submission_outbox';

    /** Podle čeho se řadí i filtruje: den odeslání, u nedoslané zprávy založení. */
    private const DATE_EXPRESSION = 'COALESCE(sent_at, created_at)';

    /** Stránka odchozí fronty — stejná velikost jako u příchozích zpráv. */
    public const LIST_DEFAULT_LIMIT = 25;
    public const LIST_MAX_LIMIT = 200;

    private const COLUMNS = 'id, supplier_id, environment, channel, dispatch_mode, agenda_code, recipient_id,
        recipient_box_id, isds_sender_box_id, subject, artifact_kind, artifact_id, artifact_filename, artifact_sha256,
        dispatch_state, acceptance_state, acceptance_evidence_kind, acceptance_note,
        correlation_reference, external_message_id, artifact_validation_status, artifact_validated_at,
        recipient_box_verified_at, receipt_document_id, receipt_signature_status,
        receipt_matched_by, receipt_inbox_message_id, receipt_attached_at,
        confirmed_by, confirmed_at, sent_at,
        delivered_at, accepted_at, rejected_at, failed_at, last_error_code, last_error_message,
        row_version, created_by, created_at, updated_at';

    private const SELECT_MESSAGE = 'SELECT ' . self::COLUMNS . ', '
        . IsdsGatewaySessionRepository::LEGACY_CONCEPT_AT_SQL . ' AS legacy_concept_at FROM ' . self::TABLE . ' o';

    /**
     * Stavy, ve kterých má smysl k podání připojovat doručenku.
     *
     * `ready` je ve výčtu schválně: u ručního odeslání aplikace o odchodu
     * zprávy neví, dokud uživatel nepřinese doručenku. Ta je tedy zároveň
     * důkazem, že podání odešlo.
     */
    private const RECEIPT_OPEN_STATES = ['ready', 'sending', 'send_uncertain', 'sent'];

    /**
     * Druhá příloha téže zprávy: hlavní PDF a k němu XML, oba označené při přípravě
     * podání zdravotní pojišťovně. Spojuje aliasy `artifact` a `companion`.
     */
    public const COMPANION_JOIN_SQL = 'companion.supplier_id = artifact.supplier_id
                AND companion.environment = artifact.environment
                AND companion.submission_id = artifact.submission_id
                AND companion.direction = "outbound"
                AND artifact.catalog_version = "health-isds-attachment.v1:text_pdf"
                AND companion.catalog_version = "health-isds-attachment.v1:xml"';

    public function __construct(private readonly Connection $db) {}

    /** Obě podoby téhož podání se liší jen příponou. */
    public static function companionFilename(string $filename): string
    {
        return preg_replace('/\.pdf$/D', '', $filename) . '.xml';
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withCompanionFilenames(int $supplierId, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row['artifact_kind'] === 'payroll_submission') {
                $ids[] = (int) $row['artifact_id'];
            }
        }
        $paired = [];
        if ($ids !== []) {
            $statement = $this->db->pdo()->prepare(
                'SELECT artifact.id FROM payroll_submission_artifacts artifact
                   JOIN payroll_submission_artifacts companion ON ' . self::COMPANION_JOIN_SQL . '
                  WHERE artifact.supplier_id = ? AND artifact.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
            );
            $statement->execute([$supplierId, ...$ids]);
            $paired = array_flip(array_map(intval(...), $statement->fetchAll(PDO::FETCH_COLUMN)));
        }

        return array_map(static fn (array $row): array => $row + [
            'companion_filename' => $row['artifact_kind'] === 'payroll_submission' && isset($paired[(int) $row['artifact_id']])
                ? self::companionFilename((string) $row['artifact_filename'])
                : null,
        ], $rows);
    }

    public function isAvailable(): bool
    {
        return $this->db->hasTable(self::TABLE);
    }

    /**
     * Zařadí podání do fronty. Idempotentní: shodný klíč vrátí existující
     * řádek místo druhého zápisu.
     *
     * @param array{
     *   supplier_id:int, environment:string, channel:string, agenda_code:string,
     *   recipient_id:?int, recipient_box_id:?string, subject:string,
     *   artifact_kind:string, artifact_id:int, artifact_filename:string, artifact_sha256:string,
     *   correlation_reference:string, created_by:?int
     * } $data
     * @return array{row:array<string,mixed>,created:bool}
     */
    public function enqueue(array $data, string $idempotencyKey): array
    {
        return $this->withPayrollChannelReservation(
            $data,
            fn (int $closedId = 0): array => $this->insertMessage(
                $data,
                $closedId > 0 ? $idempotencyKey . '|after:' . $closedId : $idempotencyKey,
            ),
            enqueue: true,
        );
    }

    /** @param array<string,mixed> $data @return array{row:array<string,mixed>,created:bool} */
    private function insertMessage(array $data, string $idempotencyKey): array
    {
        $this->assertAvailable();
        if ($data['artifact_kind'] === 'tax_submission') {
            (new AnonymizedCloneSubmissionProvenance($this->db))->assertDispatchable($data['supplier_id'], $data['artifact_id']);
        }
        $hash = hash('sha256', $idempotencyKey, true);

        try {
            $stmt = $this->db->pdo()->prepare(
                'INSERT INTO ' . self::TABLE . '
                    (supplier_id, environment, channel, agenda_code, recipient_id, recipient_box_id,
                     subject, artifact_kind, artifact_id, artifact_filename, artifact_sha256,
                     idempotency_key_hash, correlation_reference, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $data['supplier_id'],
                $data['environment'],
                $data['channel'],
                $data['agenda_code'],
                $data['recipient_id'],
                $data['recipient_box_id'],
                $data['subject'],
                $data['artifact_kind'],
                $data['artifact_id'],
                $data['artifact_filename'],
                $data['artifact_sha256'],
                $hash,
                $data['correlation_reference'],
                $data['created_by'],
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }
            $existing = $this->findByIdempotencyHash($hash);
            if ($existing === null) {
                // Kolidovala correlation reference, ne idempotenční klíč —
                // to je jiný artefakt se stejnou značkou a musí dostat novou.
                throw new \DomainException('Spisová značka podání se opakuje, vygenerujte novou.');
            }
            if ((int) $existing['supplier_id'] !== $data['supplier_id']) {
                throw new \DomainException('Idempotenční klíč už patří jiné firmě.');
            }
            if ((string) $existing['artifact_sha256'] !== $data['artifact_sha256']) {
                throw new \DomainException(
                    'Stejný idempotenční klíč nesmí nést jiný obsah podání.',
                );
            }
            return ['row' => $existing, 'created' => false];
        }

        $id = (int) $this->db->pdo()->lastInsertId();
        $row = $this->find($data['supplier_id'], $id);
        if ($row === null) {
            throw new \RuntimeException('Podání se zařadilo, ale nepodařilo se ho načíst.');
        }
        return ['row' => $row, 'created' => true];
    }

    /**
     * @template T
     * @param array<string,mixed> $scope
     * @param callable(int):T $write
     * @return T|array{row:array<string,mixed>,created:false}
     */
    private function withPayrollChannelReservation(array $scope, callable $write, bool $enqueue = false): mixed
    {
        if (!PayrollDispatchGate::coversVrepIsdsOutbox($scope)) {
            return $write(0);
        }

        $supplierId = (int) $scope['supplier_id'];
        $environment = (string) $scope['environment'];
        $artifactId = (int) $scope['artifact_id'];
        $lookup = $this->db->pdo()->prepare(
            'SELECT submission_id FROM payroll_submission_artifacts
              WHERE supplier_id = ? AND environment = ? AND id = ?',
        );
        $lookup->execute([$supplierId, $environment, $artifactId]);
        $submissionId = (int) $lookup->fetchColumn();
        if ($submissionId <= 0) {
            throw new SubmissionChannelException('payroll_artifact_context_missing', 'Mzdový podklad nemá autoritativní vazbu na evidované podání.', 409);
        }

        $submissions = new PayrollSubmissionRepository($this->db);
        $attempts = new PayrollSubmissionTransportAttemptRepository($this->db);

        return $submissions->transaction(function () use (
            $submissions, $attempts, $scope, $write, $enqueue, $supplierId, $environment, $artifactId, $submissionId,
        ): mixed {
            $submission = $submissions->lockSubmission($supplierId, $submissionId);
            if ($submission === null || $submission['environment'] !== $environment || $submission['status'] === 'cancelled_in_time') {
                throw new SubmissionChannelException('payroll_submission_not_ready', 'Mzdové podání bylo zrušeno nebo už není dostupné.', 409);
            }
            if ($submissions->isSupersededOutboundXml($supplierId, $environment, $artifactId)) {
                throw new SubmissionChannelException(
                    'payroll_artifact_superseded',
                    'Podání bylo po zamítnutí znovu zmrazeno a tato zpráva nese jeho původní znění. Zrušte ji a zařaďte podání znovu na záložce K odeslání.',
                    409,
                );
            }
            foreach ($attempts->listForSubmission($supplierId, $environment, $submissionId, forUpdate: true) as $attempt) {
                if ($attempt['channel'] === 'vrep_apep' && !PayrollDispatchGate::attemptAllowsRetry($attempt)) {
                    throw new SubmissionChannelException(
                        'payroll_isds_vrep_dispatched',
                        PayrollDispatchGate::possiblyDeliveredReason($attempt)
                            ?? 'Podání už odešlo přes VREP. Výsledek ověřte v historii odeslání.',
                        409,
                    );
                }
            }

            if (!$enqueue) {
                if ($this->knownMessageId($supplierId, (int) $scope['id']) !== null) {
                    throw new SubmissionChannelException(
                        'payroll_isds_already_sent',
                        'K této zprávě už je doložené ID odeslané zprávy. Výsledek ověřte v odchozí frontě.',
                        409,
                    );
                }
                if ($submissions->hasActiveIsdsOutbox(
                    $supplierId, $environment, $submissionId,
                    forUpdate: true, includeIsdsEvidence: true, exceptOutboxId: (int) $scope['id'],
                )) {
                    throw new SubmissionChannelException(
                        'payroll_isds_already_queued',
                        'K podání už je evidovaná jiná odchozí zpráva. Stav ověřte u původní zprávy.',
                        409,
                    );
                }

                return $write(0);
            }
            $latest = $this->db->pdo()->prepare(
                'SELECT id, recipient_id, artifact_sha256, dispatch_state FROM submission_outbox
                  WHERE supplier_id = ? AND environment = ? AND channel = "isds"
                    AND artifact_kind = "payroll_submission" AND artifact_id = ?
                  ORDER BY id DESC LIMIT 1 FOR UPDATE',
            );
            $latest->execute([$supplierId, $environment, $artifactId]);
            $previous = $latest->fetch(PDO::FETCH_ASSOC);
            if ($submissions->hasActiveIsdsOutbox($supplierId, $environment, $submissionId, forUpdate: true, includeIsdsEvidence: true)) {
                if ($previous !== false
                    && !in_array($previous['dispatch_state'], ['failed', 'cancelled'], true)
                    && (int) $previous['recipient_id'] === (int) $scope['recipient_id']
                    && hash_equals($previous['artifact_sha256'], $scope['artifact_sha256'])
                ) {
                    $active = $this->find($supplierId, (int) $previous['id']);
                    if ($active !== null) {
                        return ['row' => $active, 'created' => false];
                    }
                }
                throw new SubmissionChannelException(
                    'payroll_isds_already_queued',
                    'Podání už má zprávu v odchozí frontě. Stav ověřte u původní zprávy.',
                    409,
                );
            }

            return $write($previous === false ? 0 : (int) $previous['id']);
        });
    }

    /** @param callable():?array<string,mixed> $claim @return ?array<string,mixed> */
    private function claimWithPayrollReservation(int $supplierId, int $id, callable $claim): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, supplier_id, environment, channel, agenda_code, artifact_kind, artifact_id, last_error_code
               FROM submission_outbox
              WHERE supplier_id = ? AND id = ? AND channel = "isds" AND artifact_kind = "payroll_submission"',
        );
        $statement->execute([$supplierId, $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return $claim();
        }

        if (($row['last_error_code'] ?? null) === 'verified_not_sent' && PayrollDispatchGate::coversVrepIsdsOutbox($row)) {
            return null;
        }

        return $this->withPayrollChannelReservation($row, $claim);
    }

    /** @return array<string,mixed>|null */
    public function find(int $supplierId, int $id): ?array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            self::SELECT_MESSAGE . ' WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? self::normalize($row) : null;
    }

    /** @return array<string,mixed>|null */
    public function findForDispatch(int $supplierId, int $id): ?array
    {
        $row = $this->find($supplierId, $id);
        if ($row === null || $row['dispatch_state'] !== 'sending' || $row['dispatch_mode'] !== 'gateway' || $row['confirmed_by'] !== null) {
            return $row;
        }

        $stmt = $this->db->pdo()->prepare(
            "UPDATE submission_outbox o
                SET confirmed_by = " . IsdsGatewaySessionRepository::LEGACY_CONCEPT_USER_SQL . ",
                    confirmed_at = ?, dispatch_mode = 'gateway', dispatch_state = 'sending', row_version = row_version + 1
              WHERE o.supplier_id = ? AND o.id = ? AND o.row_version = ?
                AND " . IsdsGatewaySessionRepository::LEGACY_CONCEPT_AT_SQL . " IS NOT NULL"
        );
        $stmt->execute([$row['confirmed_at'], $supplierId, $id, $row['row_version']]);
        return $this->find($supplierId, $id);
    }

    /** @return array<string,mixed>|null */
    public function findByCorrelation(int $supplierId, string $correlationReference): ?array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            self::SELECT_MESSAGE . '
              WHERE supplier_id = ? AND correlation_reference = ?'
        );
        $stmt->execute([$supplierId, $correlationReference]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? self::normalize($row) : null;
    }

    /** @return array<string,mixed>|null */
    public function findByExternalMessageId(int $supplierId, string $channel, string $messageId): ?array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            self::SELECT_MESSAGE . '
              WHERE supplier_id = ? AND channel = ? AND external_message_id = ?'
        );
        $stmt->execute([$supplierId, $channel, $messageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? self::normalize($row) : null;
    }

    public function isdsMessageOwners(int $supplierId, string $environment, string $messageId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT o.id, o.artifact_kind, o.artifact_id FROM submission_outbox o
              WHERE o.supplier_id = ? AND o.environment = ? AND o.channel = 'isds'
                AND (o.external_message_id = ?
                     OR EXISTS (SELECT 1 FROM submission_outbox_attempts a
                                 WHERE a.outbox_id = o.id AND a.supplier_id = o.supplier_id AND a.external_message_id = ?)
                     OR EXISTS (SELECT 1 FROM isds_gateway_sessions g
                                 WHERE g.outbox_id = o.id AND g.supplier_id = o.supplier_id
                                   AND g.environment = o.environment AND g.concept_dm_id = ?))
              LIMIT 2"
        );
        $stmt->execute([$supplierId, $environment, $messageId, $messageId, $messageId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function missingSubmissionTimes(int $supplierId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM tax_submissions WHERE supplier_id = ? AND id IN ($marks)
               AND submitted_at IS NULL AND status NOT IN ('submitted','accepted','rejected')"
        );
        $stmt->execute([$supplierId, ...$ids]);
        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /**
     * Zprávy fronty, které nesou dané artefakty, od nejnovější.
     *
     * @param list<int> $artifactIds
     * @return list<array<string,mixed>>
     */
    public function listForArtifacts(int $supplierId, string $artifactKind, array $artifactIds): array
    {
        $ids = array_values(array_unique(array_filter($artifactIds, static fn (int $id): bool => $id > 0)));
        if ($ids === [] || !$this->isAvailable()) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            self::SELECT_MESSAGE . "
              WHERE supplier_id = ? AND artifact_kind = ? AND artifact_id IN ($placeholders)
              ORDER BY id DESC"
        );
        $stmt->execute([$supplierId, $artifactKind, ...$ids]);
        return array_values(array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []));
    }

    /** @return list<array<string,mixed>> */
    public function listForSupplier(int $supplierId, string $environment, int $limit = 100): array
    {
        $this->assertAvailable();
        $limit = max(1, min(500, $limit));
        $stmt = $this->db->pdo()->prepare(
            self::SELECT_MESSAGE . '
              WHERE supplier_id = ? AND environment = ?
              ORDER BY id DESC LIMIT ' . $limit
        );
        $stmt->execute([$supplierId, $environment]);
        return array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @param non-empty-list<string> $agendaCodes @return list<array<string,mixed>> */
    public function sentPayrollIsdsCandidates(int $supplierId, string $environment, string $periodStart, array $agendaCodes): array
    {
        $codes = implode(', ', array_fill(0, count($agendaCodes), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT x.id, x.artifact_id, x.recipient_box_id, x.external_message_id, x.sent_at
               FROM payroll_obligations o
               JOIN payroll_submissions s ON s.supplier_id = o.supplier_id
                AND s.environment = o.environment AND s.obligation_id = o.id
               JOIN payroll_submission_artifacts a ON a.supplier_id = s.supplier_id
                AND a.environment = s.environment AND a.submission_id = s.id AND a.direction = "outbound"
               JOIN ' . self::TABLE . ' x ON x.supplier_id = a.supplier_id AND x.environment = a.environment
                AND x.artifact_kind = "payroll_submission" AND x.artifact_id = a.id
              WHERE o.supplier_id = ? AND o.environment = ? AND o.period_start = ?
                AND o.agenda_code IN (' . $codes . ') AND x.agenda_code IN (' . $codes . ')
                AND x.channel = "isds" AND x.dispatch_state IN ("sent", "delivered")
                AND x.sent_at IS NOT NULL AND x.external_message_id IS NOT NULL',
        );
        $statement->execute([$supplierId, $environment, $periodStart, ...$agendaCodes, ...$agendaCodes]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Stránka odchozí fronty i s celkovým počtem.
     *
     * Proč vedle {@see listForSupplier()}: ta vrací jen prvních 100 řádků
     * a nic o tom neřekne. Po pár měsících provozu tak starší podání z přehledu
     * TICHE zmizela — obrazovka vypadala kompletně, jen v ní chyběl konec. Ten
     * strop dává smysl leda tam, kde se seznam rovnou zpracovává, ne kde ho
     * čte člověk.
     *
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public function listPageForSupplier(
        int $supplierId,
        string $environment,
        int $limit = self::LIST_DEFAULT_LIMIT,
        int $offset = 0,
        ?PeriodFilter $period = null,
    ): array {
        $this->assertAvailable();
        // Limit i offset se vkládají do SQL jako celá čísla — MariaDB v LIMIT
        // vázané parametry nepřijímá — takže se rozsah omezuje právě tady.
        $limit = max(1, min(self::LIST_MAX_LIMIT, $limit));
        $offset = max(0, $offset);

        // Filtruje se podle DATA ZPRÁVY, tedy podle toho, co je ve výpisu vidět.
        // Nedoslaná zpráva ještě datum odeslání nemá, proto fallback na založení.
        $filter = ($period ?? PeriodFilter::none())->sqlFor(self::DATE_EXPRESSION);
        $where = ' WHERE supplier_id = ? AND environment = ?' . $filter['sql'];
        $params = [$supplierId, $environment, ...$filter['params']];

        $countStatement = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM ' . self::TABLE . $where
        );
        $countStatement->execute($params);

        $stmt = $this->db->pdo()->prepare(
            self::SELECT_MESSAGE . $where . '
              ORDER BY id DESC
              LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute($params);

        return [
            'items' => $this->withCompanionFilenames(
                $supplierId,
                array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []),
            ),
            'total' => (int) $countStatement->fetchColumn(),
            'years' => $this->availableYears($supplierId, $environment),
        ];
    }

    /**
     * Roky, ve kterých firma nějakou zprávu má — nabídka filtru se staví z dat,
     * ne z pevného rozsahu. Prázdný rok v nabídce vede jen k prázdnému seznamu.
     *
     * @return list<int>
     */
    private function availableYears(int $supplierId, string $environment): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT DISTINCT YEAR(' . self::DATE_EXPRESSION . ') AS y FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND environment = ?
              ORDER BY y DESC'
        );
        $stmt->execute([$supplierId, $environment]);

        return array_values(array_filter(array_map(
            static fn ($row): int => (int) $row,
            $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [],
        )));
    }

    /**
     * Podání, u kterých má smysl se ptát na stav (odeslaná bez doručenky
     * a nedořešená po přerušeném odeslání).
     *
     * @return list<array<string,mixed>>
     */
    public function listPollable(int $limit = 50): array
    {
        $this->assertAvailable();
        $limit = max(1, min(200, $limit));
        // `sending` je ve výběru schválně: řádek, který v něm uvízl po pádu
        // procesu, je stejná nevědomost jako `send_uncertain` a musí se dořešit
        // dohledáním, ne zapomenout.
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . '
              WHERE dispatch_state IN (\'sent\', \'send_uncertain\', \'sending\')
              ORDER BY updated_at ASC LIMIT ' . $limit
        );
        $stmt->execute();
        return array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Zabere podání k odeslání. Uspěje právě jednou — na tom stojí ochrana
     * před dvojím podáním u úřadu.
     *
     * Bere i stav `failed`: neúspěšný pokus není konec cesty. Chyby, na kterých
     * odesílání padá nejčastěji — špatná metoda přihlášení, vypršelá relace,
     * odmítnutý certifikát — nastávají PŘED tím, než se zpráva dostane
     * ke zpracování, takže u úřadu nic neleží a zpráva sama je pořád platná.
     * Dokud se z `failed` zabrat nedalo, zůstala připravená zpráva viset bez
     * jediného tlačítka a účetní ji musela zahodit a připravit znovu.
     *
     * Stav `send_uncertain` se tu VĚDOMĚ nebere: tam nevíme, jestli zpráva
     * odešla, a druhý pokus by mohl založit druhé podání. Ten se řeší
     * rekonciliací (`resolveUncertain`), ne opakováním.
     *
     * `$refuseAfterGateway` nevezme zprávu, která neprošla odesílací branou: režim `gateway` jí zůstává,
     * takže by kanálem odešla bez ověření schránky příjemce.
     */
    public function claimForSending(int $supplierId, int $id, int $confirmedBy, ?string $isdsSenderBoxId = null, bool $refuseAfterGateway = false): ?array
    {
        return $this->claimWithPayrollReservation(
            $supplierId,
            $id,
            fn (): ?array => $this->claimForSendingLocked($supplierId, $id, $confirmedBy, $isdsSenderBoxId, $refuseAfterGateway),
        );
    }

    private function claimForSendingLocked(int $supplierId, int $id, int $confirmedBy, ?string $isdsSenderBoxId = null, bool $refuseAfterGateway = false): ?array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . ' o
                SET dispatch_state = \'sending\', confirmed_by = ?, confirmed_at = NOW(),
                    isds_sender_box_id = ?, row_version = row_version + 1
              WHERE supplier_id = ? AND id = ? AND dispatch_state IN (\'ready\', \'failed\')'
            . ($refuseAfterGateway ? " AND NOT (dispatch_state = 'failed' AND dispatch_mode = 'gateway')
                 AND " . IsdsGatewaySessionRepository::LEGACY_CONCEPT_AT_SQL . ' IS NULL' : '')
        );
        $stmt->execute([$confirmedBy, $isdsSenderBoxId, $supplierId, $id]);
        if ($stmt->rowCount() !== 1) {
            return null;
        }
        return $this->find($supplierId, $id);
    }

    /**
     * `failed_at` se maže spolu s kódem a textem chyby: všechny tři popisují
     * TRVAJÍCÍ selhání zprávy (CHECK `chk_submission_outbox_failed` je váže na
     * stav `failed`), ne historii. Historii neúspěšných pokusů nese
     * `submission_outbox_attempts`. Dřív odeslaná zpráva nesla čas
     * předchozího selhání a vypadala jako odeslaná i selhaná zároveň.
     *
     * @return array<string,mixed>
     */
    public function markSent(int $supplierId, int $id, string $externalMessageId, int $expectedVersion): array
    {
        return $this->mutate(
            $supplierId,
            $id,
            'dispatch_state = \'sent\', external_message_id = ?, sent_at = NOW(),
             failed_at = NULL, last_error_code = NULL, last_error_message = NULL',
            [$externalMessageId],
            $expectedVersion,
        );
    }

    /** @return array<string,mixed> */
    public function markUncertain(int $supplierId, int $id, string $errorCode, string $errorMessage, int $expectedVersion): array
    {
        return $this->mutate(
            $supplierId,
            $id,
            'dispatch_state = \'send_uncertain\', last_error_code = ?, last_error_message = ?',
            [$errorCode, mb_substr($errorMessage, 0, 500)],
            $expectedVersion,
        );
    }

    /** @return array<string,mixed> */
    public function markFailed(int $supplierId, int $id, string $errorCode, string $errorMessage, int $expectedVersion): array
    {
        return $this->mutate(
            $supplierId,
            $id,
            'dispatch_state = \'failed\', failed_at = NOW(), last_error_code = ?, last_error_message = ?',
            [$errorCode, mb_substr($errorMessage, 0, 500)],
            $expectedVersion,
        );
    }

    /**
     * Zapíše doručení — a NIC JINÉHO.
     *
     * Osy vyřízení se nedotýká ani náhodou; DB trigger by zápis, který by obojí
     * změnil jedním UPDATE, odmítl. Je to úmysl: doručenka není protokol.
     *
     * @return array<string,mixed>
     */
    public function markDelivered(int $supplierId, int $id, \DateTimeImmutable $deliveredAt, int $expectedVersion): array
    {
        return $this->mutate(
            $supplierId,
            $id,
            'dispatch_state = \'delivered\', delivered_at = ?',
            [self::appTime($deliveredAt)],
            $expectedVersion,
        );
    }

    /**
     * Zapíše rozhodnutí úřadu. `$evidenceKind` je povinné a DB ho vyžaduje
     * také — doručenka pro něj nemá hodnotu, takže se sem nedostane.
     *
     * @return array<string,mixed>
     */
    public function recordAcceptance(
        int $supplierId,
        int $id,
        string $acceptanceState,
        string $evidenceKind,
        ?string $note,
        int $expectedVersion,
    ): array {
        $timeColumn = $acceptanceState === 'accepted' ? 'accepted_at' : 'rejected_at';
        return $this->mutate(
            $supplierId,
            $id,
            'acceptance_state = ?, acceptance_evidence_kind = ?, acceptance_note = ?, '
            . $timeColumn . ' = NOW()',
            [$acceptanceState, $evidenceKind, $note !== null ? mb_substr($note, 0, 500) : null],
            $expectedVersion,
        );
    }

    /**
     * Zapíše výsledek lokální XSD kontroly. Bez ní se podání datovkou
     * neodešle — hlídá to CHECK `chk_submission_outbox_validation_gate`.
     *
     * @return array<string,mixed>
     */
    public function recordValidation(int $supplierId, int $id, string $status, int $expectedVersion): array
    {
        return $this->mutate(
            $supplierId,
            $id,
            'artifact_validation_status = ?, artifact_validated_at = NOW()',
            [$status],
            $expectedVersion,
        );
    }

    /**
     * Zapíše, že schránka příjemce byla ověřena dotazem do ISDS.
     *
     * @return array<string,mixed>
     */
    public function recordRecipientVerified(int $supplierId, int $id, int $expectedVersion): array
    {
        return $this->mutate(
            $supplierId,
            $id,
            'recipient_box_verified_at = NOW()',
            [],
            $expectedVersion,
        );
    }

    /**
     * Připojí archivovanou doručenku k podání (důkaz o dni podání dle § 73 odst. 1 DŘ).
     *
     * `$matchedBy` je auditní stopa, ne dekorace: podle ní se pozná, jestli
     * vazbu našel automat přes přesný identifikátor, nebo ji potvrdil člověk.
     * Přiřazení je jednorázové — hlídá to i DB trigger, takže druhá doručenka
     * první nepřepíše.
     *
     * `receipt_signature_status` tu ZÁMĚRNĚ zůstává `unverified`: CMS podpis
     * ani časové razítko doručenky neověřujeme.
     *
     * @param 'correlation_reference'|'external_message_id'|'manual' $matchedBy
     * @return array<string,mixed>
     */
    public function attachReceipt(
        int $supplierId,
        int $id,
        int $documentId,
        ?int $inboxMessageId,
        string $matchedBy,
        int $expectedVersion,
    ): array {
        return $this->mutate(
            $supplierId,
            $id,
            'receipt_document_id = ?, receipt_inbox_message_id = ?, receipt_matched_by = ?,
             receipt_attached_at = NOW()',
            [$documentId, $inboxMessageId, $matchedBy],
            $expectedVersion,
        );
    }

    /**
     * Přechod `ready` → `sending` pro RUČNÍ odeslání.
     *
     * Liší se od {@see claimForSending()} jedinou věcí, která je ale zásadní:
     * zároveň přepíná `dispatch_mode` na `manual`, a tím vypíná bránu ověření
     * schránky v ISDS. Ta se u ručního odeslání nemá čím naplnit — adresáta
     * vybírá člověk ve své datové schránce. Trigger dovolí `dispatch_mode`
     * změnit jen dokud je řádek `ready`, takže se to musí stát právě tady.
     *
     * @return array<string,mixed>|null null, když už řádek `ready` není
     */
    public function claimForManualSending(int $supplierId, int $id, int $confirmedBy): ?array
    {
        return $this->claimWithPayrollReservation(
            $supplierId,
            $id,
            fn (): ?array => $this->claimForManualSendingLocked($supplierId, $id, $confirmedBy),
        );
    }

    private function claimForManualSendingLocked(int $supplierId, int $id, int $confirmedBy): ?array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . '
                SET dispatch_state = \'sending\', dispatch_mode = \'manual\',
                    confirmed_by = ?, confirmed_at = NOW(),
                    row_version = row_version + 1
              WHERE supplier_id = ? AND id = ? AND dispatch_state = \'ready\''
        );
        $stmt->execute([$confirmedBy, $supplierId, $id]);
        if ($stmt->rowCount() !== 1) {
            return null;
        }

        return $this->find($supplierId, $id);
    }

    /**
     * Přechod `ready` → `sending` pro ODESÍLACÍ BRÁNU ISDS.
     *
     * U přiznání k dani z příjmů se volá PŘED vložením konceptu: od té chvíle zprávu nemůže vzít fronta
     * ani ji zrušit a ostatní odeslání téhož přiznání ji vidí. U ostatních podkladů až po schválení v ISDS,
     * do té doby jejich řádek zůstává `ready` a zamítnutí jde bez následků opakovat.
     *
     * `dispatch_mode = 'gateway'` vypíná bránu ověření schránky v ISDS
     * (`chk_submission_outbox_box_verification_gate`, migrace 1413). Odesílací
     * brána čtení schránky neumí a příjemce místo toho ověřuje samo ISDS
     * v okamžiku schválení. Trigger dovolí `dispatch_mode` změnit jen dokud je
     * řádek `ready`, takže se to musí stát právě tady.
     *
     * @return array<string,mixed>|null null, když už řádek `ready` není
     */
    public function claimForGatewaySending(int $supplierId, int $id, int $confirmedBy): ?array
    {
        return $this->claimWithPayrollReservation(
            $supplierId,
            $id,
            fn (): ?array => $this->claimForGatewaySendingLocked($supplierId, $id, $confirmedBy),
        );
    }

    private function claimForGatewaySendingLocked(int $supplierId, int $id, int $confirmedBy): ?array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . '
                SET dispatch_state = \'sending\', dispatch_mode = \'gateway\',
                    confirmed_by = ?, confirmed_at = NOW(),
                    row_version = row_version + 1
              WHERE supplier_id = ? AND id = ? AND dispatch_state = \'ready\''
        );
        $stmt->execute([$confirmedBy, $supplierId, $id]);
        if ($stmt->rowCount() !== 1) {
            return null;
        }

        return $this->find($supplierId, $id);
    }

    /**
     * Zapíše odeslání, které proběhlo mimo aplikaci.
     *
     * Čas odeslání se NEBERE z hodin serveru: u ručního odeslání se zpráva
     * podala dřív, než jsme se o tom dozvěděli, a `sent_at` z „teď" by se
     * dostalo za `delivered_at` z doručenky — což CHECK `chk_submission_outbox_timeline`
     * správně odmítne.
     *
     * @return array<string,mixed>
     */
    public function markSentManually(
        int $supplierId,
        int $id,
        string $externalMessageId,
        \DateTimeImmutable $sentAt,
        int $expectedVersion,
    ): array {
        return $this->mutate(
            $supplierId,
            $id,
            'dispatch_state = \'sent\', external_message_id = ?, sent_at = ?,
             failed_at = NULL, last_error_code = NULL, last_error_message = NULL',
            [$externalMessageId, self::appTime($sentAt)],
            $expectedVersion,
        );
    }

    /**
     * Podání, ke kterým může nahraná doručenka patřit.
     *
     * ⚠️ Tohle je NABÍDKA ČLOVĚKU, ne párovací pravidlo. Shoda schránky
     * příjemce a časového okna je domněnka; automatická vazba vzniká jedině
     * přes přesný identifikátor (naši spisovou značku nebo dmID). Kdyby se
     * podle téhle nabídky párovalo samo, stačily by dvě podání stejné agendy
     * do stejné schránky k tomu, aby se doručenka přilepila k tomu špatnému.
     *
     * @param ?string $recipientBoxId schránka, do které doručenka míří (z doručenky)
     * @param ?\DateTimeImmutable $around čas dodání z doručenky
     * @return list<array<string,mixed>>
     */
    public function listReceiptCandidates(
        int $supplierId,
        string $environment,
        ?string $recipientBoxId,
        ?\DateTimeImmutable $around,
        int $limit = 20,
    ): array {
        $this->assertAvailable();
        $limit = max(1, min(50, $limit));

        $states = "'" . implode("','", self::RECEIPT_OPEN_STATES) . "'";
        // Přiznání k dani z příjmů může doručenka doložit i po zrušení nebo neúspěchu, viz SubmissionOutboxService::markSentManually().
        $agendas = IncomeTaxSubmissionGate::agendaCodes();
        $closedReturns = implode(',', array_fill(0, count($agendas), '?'));
        $sql = self::SELECT_MESSAGE . '
                 WHERE supplier_id = ? AND environment = ? AND channel = \'isds\'
                   AND (dispatch_state IN (' . $states . ')
                        OR (dispatch_state IN (\'failed\',\'cancelled\') AND artifact_kind = \'tax_submission\' AND agenda_code IN (' . $closedReturns . ')))
                   AND receipt_document_id IS NULL';
        $params = [$supplierId, $environment, ...$agendas];

        if ($recipientBoxId !== null && $recipientBoxId !== '') {
            $sql .= ' AND recipient_box_id = ?';
            $params[] = $recipientBoxId;
        }
        if ($around !== null) {
            // Podání se do fronty zařadí před odesláním, doručenka přijde po něm.
            // Okno je široké schválně — raději nabídnout víc a nechat rozhodnout
            // člověka, než tichým zúžením zatajit ten správný řádek.
            // Dopředná tolerance kryje i to, že `created_at` je serverový čas,
            // kdežto čas v doručence nese vlastní posun.
            $sql .= ' AND created_at BETWEEN DATE_SUB(?, INTERVAL 400 DAY) AND DATE_ADD(?, INTERVAL 7 DAY)';
            $params[] = self::appTime($around);
            $params[] = self::appTime($around);
        }
        // Uzavřená přiznání až za otevřená podání, aby je limit nevytlačil.
        $sql .= " ORDER BY dispatch_state IN ('failed','cancelled'), created_at DESC, id DESC LIMIT " . $limit;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        return array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Odeslané zprávy datovky, které ještě nemají doručenku a jde si o ni říct.
     *
     * Slouží hromadnému stažení: jedno přihlášení do schránky vyřídí všechny
     * čekající dodejky místo toho, aby účetní potvrzovala Mobilní klíč u každé
     * zprávy zvlášť.
     *
     * Do výběru se dostane jen zpráva, u které má dotaz smysl: kanál `isds`
     * (jinde dodejka neexistuje), doložené odeslání a uložené `dmID`, kterým se
     * ISDS ptáme. Bez něj by dotaz stejně skončil chybou, takže takový řádek
     * nemá v dávce co dělat.
     *
     * @return list<array<string,mixed>>
     */
    public function listAwaitingDeliveryReceipt(
        int $supplierId,
        string $environment,
        int $limit = 50,
        ?string $isdsSenderBoxId = null,
    ): array {
        $this->assertAvailable();
        $limit = max(1, min(100, $limit));
        $boxFilter = $isdsSenderBoxId === null ? '' : ' AND (isds_sender_box_id IS NULL OR isds_sender_box_id = ?)';
        $stmt = $this->db->pdo()->prepare(
            self::SELECT_MESSAGE . '
              WHERE supplier_id = ? AND environment = ? AND channel = \'isds\'
                AND receipt_document_id IS NULL
                AND external_message_id IS NOT NULL
                AND external_message_id <> \'\'
                AND dispatch_state IN (\'sent\', \'delivered\')
              ' . $boxFilter . '
              ORDER BY sent_at DESC, id DESC
              LIMIT ' . $limit,
        );
        $params = [$supplierId, $environment];
        if ($isdsSenderBoxId !== null) {
            $params[] = $isdsSenderBoxId;
        }
        $stmt->execute($params);

        return array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @return array<string,mixed> */
    public function cancel(int $supplierId, int $id, int $expectedVersion): array
    {
        return $this->mutate($supplierId, $id, 'dispatch_state = \'cancelled\'', [], $expectedVersion);
    }

    /**
     * Zpráva s neznámým osudem, kterou smí uživatel po vlastním ověření uzavřít jako neodeslanou. Alias je `o`.
     *
     * Vedle nejisté i uvázlá v `sending`: z fronty po 15 minutách jako pokus EPO, z odesílací brány hned po
     * skončení platnosti relace. Je-li známé číslo odeslané zprávy, je odeslání doložené a uzavřít nejde. Samotné číslo
     * vloženého konceptu (`concept_id`) odeslání nedokládá.
     */
    public const NOT_SENT_RESOLVABLE_SQL = "(o.channel = 'isds' AND o.external_message_id IS NULL
        AND (o.dispatch_state = 'send_uncertain'
             OR " . IsdsGatewaySessionRepository::LEGACY_CONCEPT_AT_SQL . " IS NOT NULL
             OR (o.dispatch_state = 'sending' AND (o.dispatch_mode = 'gateway' OR o.confirmed_at <= NOW() - INTERVAL 15 MINUTE)))
        AND NOT EXISTS (SELECT 1 FROM submission_outbox_attempts a
                         WHERE a.supplier_id = o.supplier_id AND a.outbox_id = o.id AND a.external_message_id IS NOT NULL)
        AND NOT EXISTS (SELECT 1 FROM isds_gateway_sessions g
                         WHERE g.supplier_id = o.supplier_id AND g.outbox_id = o.id
                           AND (g.state = 'approved' OR g.concept_dm_id IS NOT NULL OR (" . IsdsGatewaySessionRepository::LIVE_SQL . '))))';

    private const PAYROLL_NOT_SENT_RESOLVABLE_SQL = self::NOT_SENT_RESOLVABLE_SQL
        . " AND o.sent_at IS NULL AND o.receipt_document_id IS NULL
            AND (o.dispatch_mode = 'gateway' OR o.confirmed_at <= NOW() - INTERVAL 15 MINUTE)";

    /** @param list<int> $ids @return array<int,true> */
    public function unresolvedPayrollMessages(int $supplierId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->db->pdo()->prepare(
            "SELECT o.id FROM submission_outbox o WHERE o.supplier_id = ? AND o.id IN ($marks) AND "
                . self::PAYROLL_NOT_SENT_RESOLVABLE_SQL,
        );
        $statement->execute([$supplierId, ...$ids]);

        return array_fill_keys(array_map(intval(...), $statement->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** @return array<string,mixed>|null null = zprávu takto uzavřít nejde nebo se mezitím změnila */
    public function resolveAsNotSent(int $supplierId, int $id, string $message, int $expectedVersion, bool $payroll = false): ?array
    {
        $row = $this->find($supplierId, $id);
        if ($row === null || $row['row_version'] !== $expectedVersion || $row['dispatch_state'] === 'ready') {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . ' o
                SET o.confirmed_by = COALESCE(o.confirmed_by, ' . IsdsGatewaySessionRepository::LEGACY_CONCEPT_USER_SQL . '),
                    o.confirmed_at = ?, o.dispatch_mode = ?, o.dispatch_state = \'failed\', o.failed_at = NOW(),
                    o.last_error_code = \'verified_not_sent\', o.last_error_message = ?, o.row_version = o.row_version + 1
              WHERE o.supplier_id = ? AND o.id = ? AND o.row_version = ? AND '
                . ($payroll ? self::PAYROLL_NOT_SENT_RESOLVABLE_SQL : self::NOT_SENT_RESOLVABLE_SQL)
        );
        $stmt->execute([$row['confirmed_at'], $row['dispatch_mode'], mb_substr($message, 0, 500), $supplierId, $id, $expectedVersion]);

        return $stmt->rowCount() === 1 ? $this->find($supplierId, $id) : null;
    }

    /** Číslo odeslané zprávy, které zná jen pokus o odeslání nebo relace brány, protože zápis do fronty selhal. */
    public function knownMessageId(int $supplierId, int $id): ?string
    {
        return $this->knownMessageIds($supplierId, [$id])[$id] ?? null;
    }

    /**
     * @param list<int> $ids
     * @return array<int,string> ID řádku fronty => číslo zprávy
     */
    public function knownMessageIds(int $supplierId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT outbox_id, external_message_id FROM submission_outbox_attempts WHERE supplier_id = ? AND outbox_id IN ($marks) AND external_message_id IS NOT NULL
             UNION
             SELECT outbox_id, concept_dm_id FROM isds_gateway_sessions WHERE supplier_id = ? AND outbox_id IN ($marks) AND concept_dm_id IS NOT NULL"
        );
        $stmt->execute([$supplierId, ...$ids, $supplierId, ...$ids]);
        $known = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $messageId]) {
            $known[(int) $id] ??= (string) $messageId;
        }

        return $known;
    }

    /** Kdy aplikace zjistila, že zpráva odešla, i když se to do fronty nezapsalo. Čas zápisu do fronty by byl pozdější. */
    public function knownDispatchTime(int $supplierId, int $id): ?\DateTimeImmutable
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT MIN(k.finished_at) FROM (
                SELECT finished_at FROM submission_outbox_attempts WHERE supplier_id = ? AND outbox_id = ? AND outcome = 'sent'
                UNION ALL
                SELECT finished_at FROM isds_gateway_sessions WHERE supplier_id = ? AND outbox_id = ? AND state = 'approved'
             ) k"
        );
        $stmt->execute([$supplierId, $id, $supplierId, $id]);
        $at = $stmt->fetchColumn();

        return $at === false || $at === null ? null : new \DateTimeImmutable((string) $at, new \DateTimeZone('UTC'));
    }

    /**
     * Zprávy, které uživatel ještě může schválit v datové schránce.
     *
     * @param list<int> $ids
     * @return array<int,true>
     */
    public function liveGatewayMessages(int $supplierId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT DISTINCT g.outbox_id FROM isds_gateway_sessions g WHERE g.supplier_id = ? AND g.outbox_id IN ($marks) AND " . IsdsGatewaySessionRepository::LIVE_SQL);
        $stmt->execute([$supplierId, ...$ids]);

        return array_fill_keys(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /**
     * Může zpráva ještě odejít? Buď ji fronta právě odesílá, nebo ji uživatel může schválit v datové schránce.
     * Že není mezi odeslanými, pak nic nedokazuje. Lhůta je stejná jako v {@see NOT_SENT_RESOLVABLE_SQL}.
     */
    public function mayStillBeSent(int $supplierId, int $id): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM ' . self::TABLE . ' o WHERE o.supplier_id = ? AND o.id = ? AND (
                (o.dispatch_state = \'sending\' AND NOT (o.dispatch_mode <=> \'gateway\') AND o.confirmed_at > NOW() - INTERVAL 15 MINUTE)
                OR EXISTS (SELECT 1 FROM isds_gateway_sessions g
                            WHERE g.supplier_id = o.supplier_id AND g.outbox_id = o.id AND ' . IsdsGatewaySessionRepository::LIVE_SQL . '))'
        );
        $stmt->execute([$supplierId, $id]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Kolik záznamů na tuhle zprávu odjinud ukazuje.
     *
     * Slouží {@see \MyInvoice\Service\Submission\SubmissionOutboxDeletionPolicy}
     * k rozhodnutí, jestli zrušená zpráva vůbec smí zmizet. Počítá se i to,
     * co samo o sobě neznamená odeslání (zahájená relace odesílací brány):
     * takový záznam je auditní stopa s `ON DELETE RESTRICT`, takže by mazání
     * stejně skončilo chybou z databáze — a to je horší než tlačítko, které
     * se vůbec nenabídne.
     *
     * `hasTable()` u každé tabulky zvlášť: instalace, kde ještě neproběhly
     * pozdější migrace (1394, 1412, 1583), nemá důvod přijít o mazání.
     *
     * @return array{
     *   inbox_messages:int,defect_notices:int,
     *   gateway_sessions:int,enforcement_dispatches:int
     * }
     */
    public function linkedRecordCounts(int $supplierId, int $id): array
    {
        $this->assertAvailable();

        return [
            'inbox_messages' => $this->countLinked(
                'submission_inbox_messages',
                'SELECT COUNT(*) FROM submission_inbox_messages
                  WHERE supplier_id = ? AND matched_outbox_id = ?',
                [$supplierId, $id],
            ),
            'defect_notices' => $this->countLinked(
                'submission_defect_notices',
                'SELECT COUNT(*) FROM submission_defect_notices
                  WHERE supplier_id = ? AND (outbox_id = ? OR response_outbox_id = ?)',
                [$supplierId, $id, $id],
            ),
            'gateway_sessions' => $this->countLinked(
                'isds_gateway_sessions',
                'SELECT COUNT(*) FROM isds_gateway_sessions
                  WHERE supplier_id = ? AND outbox_id = ?',
                [$supplierId, $id],
            ),
            'enforcement_dispatches' => $this->countLinked(
                'payroll_enforcement_xmlzam_dispatches',
                'SELECT COUNT(*) FROM payroll_enforcement_xmlzam_dispatches
                  WHERE supplier_id = ? AND outbox_id = ?',
                [$supplierId, $id],
            ),
        ];
    }

    /**
     * Trvale smaže zrušenou odchozí zprávu.
     *
     * Podmínky v `WHERE` jsou poslední pojistka, ne hlavní brána: o tom, jestli
     * se mazat smí, rozhoduje {@see \MyInvoice\Service\Submission\SubmissionOutboxDeletionPolicy}
     * nad kompletní stopou. Tady se jen ověří v SAMOTNÉM zápisu, že mezi
     * rozhodnutím a mazáním zpráva neodešla — souběžné odeslání by jinak
     * smazalo doklad.
     *
     * @return bool false, když řádek podmínkám neodpovídá (nebo už není)
     */
    public function deleteCancelled(int $supplierId, int $id): bool
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            'DELETE FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND id = ?
                AND dispatch_state = \'cancelled\'
                AND external_message_id IS NULL
                AND sent_at IS NULL
                AND delivered_at IS NULL
                AND acceptance_state = \'unknown\'
                AND receipt_document_id IS NULL
                AND receipt_inbox_message_id IS NULL'
        );
        $stmt->execute([$supplierId, $id]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Podklad, ze kterého zpráva vznikla, a jeho VLASTNÍ stav.
     *
     * ── Proč to fronta vůbec musí umět říct ─────────────────────────────────
     * „Zrušit" na téhle obrazovce ruší odchozí ZPRÁVU, ne povinnost. Podání
     * samo dál existuje a čeká na odeslání — jenže to je vidět až na jiné
     * obrazovce. Uživatel byl přesvědčený, že zrušením podání smazal, a pak
     * se divil, že mu ho fronta mzdových podání pořád nabízí. Obě obrazovky
     * měly pravdu o něčem jiném a nikde to nebylo napsané.
     *
     * @return array{kind:string,status:string,pending:bool,agenda_code:?string,period:?string}|null
     *         null = podklad neznáme (dokument, smazaný artefakt, chybějící tabulka)
     */
    public function sourceObligation(
        int $supplierId,
        string $environment,
        string $artifactKind,
        int $artifactId,
    ): ?array {
        return match ($artifactKind) {
            'payroll_submission' => $this->payrollSource($supplierId, $environment, $artifactId),
            'tax_submission' => $this->taxSource($supplierId, $artifactId),
            default => null,
        };
    }

    // ───────────────────────── interní ─────────────────────────

    /** @param list<mixed> $params */
    private function countLinked(string $table, string $sql, array $params): int
    {
        if (!$this->db->hasTable($table)) {
            return 0;
        }
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Mzdové podání: `artifact_id` míří na zmrazený artefakt, ne na podání,
     * takže se k povinnosti dojde přes něj. Za „čeká na odeslání" se považují
     * jen stavy PŘED podáním — `submitted` a výš už podané je, i když zpráva
     * z fronty zmizela.
     *
     * @return array{kind:string,status:string,pending:bool,agenda_code:?string,period:?string}|null
     */
    private function payrollSource(int $supplierId, string $environment, int $artifactId): ?array
    {
        if (!$this->db->hasTable('payroll_submission_artifacts')) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT submission.status, submission.submitted_at,
                    obligation.agenda_code, obligation.period_start
               FROM payroll_submission_artifacts artifact
               JOIN payroll_submissions submission
                 ON submission.supplier_id = artifact.supplier_id
                AND submission.environment = artifact.environment
                AND submission.id = artifact.submission_id
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
              WHERE artifact.supplier_id = ? AND artifact.environment = ? AND artifact.id = ?'
        );
        $stmt->execute([$supplierId, $environment, $artifactId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $status = (string) $row['status'];
        $period = (string) $row['period_start'];

        return [
            'kind' => 'payroll_submission',
            'status' => $status,
            'pending' => $row['submitted_at'] === null && in_array(
                $status,
                ['draft', 'validated', 'prepared', 'ready', 'waiting_for_identity'],
                true,
            ),
            'agenda_code' => (string) $row['agenda_code'],
            'period' => substr($period, 0, 7),
        ];
    }

    /**
     * @return array{kind:string,status:string,pending:bool,agenda_code:?string,period:?string}|null
     */
    private function taxSource(int $supplierId, int $artifactId): ?array
    {
        if (!$this->db->hasTable('tax_submissions')) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT status, form_code, period_year, period_month, period_quarter
               FROM tax_submissions WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $artifactId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $period = (string) $row['period_year'];
        if ($row['period_month'] !== null) {
            $period .= '-' . str_pad((string) $row['period_month'], 2, '0', STR_PAD_LEFT);
        } elseif ($row['period_quarter'] !== null) {
            $period .= '-Q' . (string) $row['period_quarter'];
        }
        $status = (string) $row['status'];

        return [
            'kind' => 'tax_submission',
            'status' => $status,
            // `rejected` je taky nesplněná povinnost, ale podané JIŽ BYLO —
            // věta „čeká na odeslání" by u něj lhala.
            'pending' => !in_array($status, ['submitted', 'accepted', 'rejected'], true),
            'agenda_code' => strtoupper((string) $row['form_code']),
            'period' => $period,
        ];
    }

    /** @return array<string,mixed>|null */
    private function findByIdempotencyHash(string $hash): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            self::SELECT_MESSAGE . ' WHERE idempotency_key_hash = ?'
        );
        $stmt->execute([$hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? self::normalize($row) : null;
    }

    /**
     * @param list<mixed> $params
     *
     * @return array<string,mixed>
     */
    private function mutate(int $supplierId, int $id, string $set, array $params, int $expectedVersion): array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . ' SET ' . $set . ', row_version = row_version + 1
              WHERE supplier_id = ? AND id = ? AND row_version = ?'
        );
        $stmt->execute([...$params, $supplierId, $id, $expectedVersion]);
        if ($stmt->rowCount() !== 1) {
            $current = $this->find($supplierId, $id);
            if ($current === null) {
                throw new \DomainException('Podání ve frontě neexistuje.');
            }
            throw new \DomainException(sprintf(
                'Podání se mezitím změnilo (očekávána verze %d, aktuální %d).',
                $expectedVersion,
                (int) $current['row_version'],
            ));
        }
        $row = $this->find($supplierId, $id);
        if ($row === null) {
            throw new \RuntimeException('Podání se změnilo, ale nepodařilo se ho načíst.');
        }
        return $row;
    }

    /**
     * Okamžik z kanálu (ISDS uvádí offset, ruční zadání ho mít nemusí) jako
     * čas aplikace, ve kterém fronta drží všechny sloupce — viz hlavička třídy.
     */
    private static function appTime(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i:s');
    }

    private function assertAvailable(): void
    {
        if (!$this->isAvailable()) {
            throw new \DomainException('Fronta podání není v databázi k dispozici (chybí migrace 1381).');
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function normalize(array $row): array
    {
        $row = IsdsGatewaySessionRepository::projectLegacyConcept($row);
        foreach (['id', 'supplier_id', 'artifact_id', 'row_version'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        foreach (['recipient_id', 'confirmed_by', 'created_by', 'receipt_document_id', 'receipt_inbox_message_id'] as $key) {
            $row[$key] = $row[$key] !== null ? (int) $row[$key] : null;
        }
        return $row;
    }
}
