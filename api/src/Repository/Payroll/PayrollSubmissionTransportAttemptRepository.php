<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\NamedLockName;
use PDO;
use PDOException;
use MyInvoice\Support\PeriodFilter;

/**
 * Append-only ledger pokusů o odeslání mzdového podání (migrace 1372).
 *
 * Řádek je důkaz o jednom pokusu, ne stavová proměnná. Identita pokusu — podání,
 * kanál, pořadí, idempotenční klíč a otisk požadavku — je v databázi neměnná,
 * `correlation_reference` i `sent_at` jsou jednorázové přiřazení, stavy
 * `completed`/`expired` jsou terminální a mazat nelze nic. Triggery to vynucují
 * bez ohledu na to, co udělá aplikace; tenhle repozitář s nimi proto nebojuje,
 * jen je respektuje a chyby, které jdou poznat dopředu, hlásí jako doménové
 * (`DomainException`) s čitelnou zprávou místo neprůhledného pádu MariaDB.
 */
final class PayrollSubmissionTransportAttemptRepository
{
    private const TABLE = 'payroll_submission_transport_attempts';

    /**
     * Doptává se i pokus „možná doručeno", pokud má CorrelationID: tam
     * potvrzení převzetí dorazilo a spadl až zápis, protokol se tedy dá
     * dohledat. To je první cesta k rozhodnutí, ne opakované odeslání.
     */
    private const DUE_POLL_CONDITION = 'status IN ("awaiting_protocol", "possibly_delivered")'
        . ' AND correlation_reference IS NOT NULL';

    private const REGISTRATION_DUE_POLL_CONDITION = 'status = "awaiting_protocol"'
        . ' AND correlation_reference IS NOT NULL';

    /** @var list<string> */
    private const JMHZ_AGENDAS = ['JMHZ', 'JMHZ25'];

    /**
     * Agendy registrací, které odesílá
     * {@see \MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationTransportService}.
     *
     * @var list<string>
     */
    public const REGISTRATION_AGENDAS = ['PREZEC26', 'REGZEC25'];

    /**
     * Tvrdý strop stránky historie přenosů. Ledger je append-only, takže roste
     * s každým pokusem o odeslání a nikdy se nezmenší.
     */
    public const LIST_MAX_LIMIT = 200;

    public const LIST_DEFAULT_LIMIT = 50;

    /**
     * Projekce záměrně vynechává `idempotency_key_hash`.
     *
     * Je to BINARY(32), takže by se volajícímu vracel binární balast, který se
     * nedá serializovat do JSON, a hlavně: hash je jediná stopa po klíči, který
     * se v čitelné podobě nikam neukládá. Kdo potřebuje řádek podle klíče, má
     * findByIdempotencyKey(); ven se hash nedostane.
     */
    private const COLUMNS = 'id, supplier_id, environment, submission_id, channel,
                    attempt_no, status, correlation_reference, request_sha256,
                    response_http_status, error_code, error_message,
                    next_retry_at, poll_count, last_polled_at, last_poll_error,
                    sent_at, completed_at, closed_at, close_attempts,
                    close_error, released_at, released_reason, row_version,
                    created_by, created_at, updated_at';

    /** VARCHAR(500) v utf8mb4 — limit je ve ZNACÍCH, ne v bajtech. */
    public const ERROR_MESSAGE_MAX_LENGTH = 500;

    /** @var list<string> */
    private const ENVIRONMENTS = ['production', 'test'];

    /** @var list<string> */
    private const CHANNELS = [
        'manual_upload',
        'isds',
        'vrep_apep',
        'pikr',
        'health_portal',
        'other',
    ];

    /** MariaDB kód duplicitního unikátního klíče. */
    private const DUPLICATE_KEY = 1062;

    public function __construct(private readonly Connection $db)
    {
    }

    public function isAvailable(): bool
    {
        return $this->db->hasTable(self::TABLE);
    }

    /** @return array<string,mixed>|null */
    public function find(
        int $supplierId,
        string $environment,
        int $attemptId,
    ): ?array {
        if (!$this->isAvailable()) {
            return null;
        }

        return $this->findOne(
            'WHERE supplier_id = ? AND environment = ? AND id = ?',
            [$supplierId, $environment, $attemptId],
        );
    }

    /**
     * Vyhledání podle idempotenčního klíče.
     *
     * Klíč se nikdy neukládá v čitelné podobě — v tabulce je jen jeho SHA-256
     * v BINARY(32). Unikát je globální (napříč firmami i prostředími), protože
     * klíč sám tenanta i prostředí obsahuje; scope řádku proto musí ověřit
     * volající, ne tenhle dotaz. Uvnitř open() se to děje.
     *
     * @return array<string,mixed>|null
     */
    public function findByIdempotencyKey(string $idempotencyKey): ?array
    {
        if (!$this->isAvailable()) {
            return null;
        }

        return $this->findOne(
            'WHERE idempotency_key_hash = ?',
            [self::idempotencyHash($idempotencyKey)],
        );
    }

    /** @return array<string,mixed>|null */
    public function findByCorrelation(
        int $supplierId,
        string $environment,
        string $channel,
        string $correlationReference,
    ): ?array {
        if (!$this->isAvailable()) {
            return null;
        }

        return $this->findOne(
            'WHERE supplier_id = ? AND environment = ? AND channel = ?
                AND correlation_reference = ?
              ORDER BY attempt_no DESC
              LIMIT 1',
            [$supplierId, $environment, $channel, $correlationReference],
        );
    }

    /**
     * Poslední pokusy napříč podáními, od nejnovějšího.
     *
     * Uživatel se ptá „co jsem odeslal a v jakém je to stavu", ne „jak dopadlo
     * podání číslo 14". Bez tohohle pohledu by odpověď existovala jen v
     * databázi a nedala by se v aplikaci najít.
     *
     * Období hlášení nese rovnou tenhle seznam. Je to první údaj, podle kterého
     * uživatel řádek pozná („co jsem poslal za červenec"), a doptávat se na něj
     * u každého podání zvlášť by znamenalo jeden HTTP požadavek navíc na řádek.
     * JOIN je LEVÝ ZÁMĚRNĚ: ledger je přírůstkový důkaz, takže pokus, jehož
     * podání už v evidenci není, musí zůstat vidět — bez období, ale vidět.
     *
     * @return list<array<string,mixed>>
     */
    public function listRecent(
        int $supplierId,
        string $environment,
        int $limit = 50,
    ): array {
        if (!$this->isAvailable()) {
            return [];
        }
        self::assertEnvironment($environment);
        // Limit se vkládá do SQL jako celé číslo, ne parametrem: MariaDB
        // v LIMIT vázané parametry nepřijímá. Rozsah je proto omezený tady.
        $limit = max(1, min($limit, 200));
        $statement = $this->db->pdo()->prepare(
            'SELECT ' . self::attemptColumns() . ',
                    obligation.period_start, obligation.period_end,
                    submission.submission_kind,
                    submission.status AS submission_status,
                    submission.corrects_submission_id
               FROM ' . self::TABLE . ' attempt
               LEFT JOIN payroll_submissions submission
                      ON submission.supplier_id = attempt.supplier_id
                     AND submission.id = attempt.submission_id
               LEFT JOIN payroll_obligations obligation
                      ON obligation.supplier_id = submission.supplier_id
                     AND obligation.environment = submission.environment
                     AND obligation.id = submission.obligation_id
              WHERE attempt.supplier_id = ? AND attempt.environment = ?
              ORDER BY attempt.id DESC
              LIMIT ' . $limit,
        );
        $statement->execute([$supplierId, $environment]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = self::normalize($row);
            }
        }

        return $rows;
    }

    /**
     * Jedna stránka historie přenosů i s celkovým počtem.
     *
     * `listRecent()` sám o sobě jen mlčky usekne na 200 pokusů. Ledger je
     * přírůstkový a u firmy, která podává každý měsíc za víc pracovišť, se
     * přes dvě stě pokusů dostane během pár let — a uživatel neměl jak poznat,
     * že starší pokusy vůbec existují, ani jak se k nim dostat.
     *
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public function listRecentPage(
        int $supplierId,
        string $environment,
        int $limit = self::LIST_DEFAULT_LIMIT,
        int $offset = 0,
        ?PeriodFilter $period = null,
        ?int $focusSubmissionId = null,
    ): array {
        if (!$this->isAvailable()) {
            return ['items' => [], 'total' => 0, 'years' => []];
        }
        self::assertEnvironment($environment);
        // Strop se klampuje i tady, ne jen na HTTP hranici. Limit i offset se
        // vkládají do SQL jako celá čísla — MariaDB v LIMIT vázané parametry
        // nepřijímá — takže je rozsah omezený právě tady.
        $limit = max(1, min($limit, self::LIST_MAX_LIMIT));
        $offset = max(0, $offset);

        // Filtruje se podle OBDOBÍ HLÁŠENÍ, tedy podle toho, čím je karta
        // v přehledu nadepsaná („Období 01. 08. – 31. 08."), ne podle dne
        // odeslání. Pokus bez podání (osiřelý ledger) období nemá a filtrem
        // proto propadne — to je správně, filtruje se na měsíc hlášení.
        $filter = ($period ?? PeriodFilter::none())->sqlFor(self::periodDateSql());
        $join = ' LEFT JOIN payroll_submissions submission
                      ON submission.supplier_id = attempt.supplier_id
                     AND submission.id = attempt.submission_id
               LEFT JOIN payroll_obligations obligation
                      ON obligation.supplier_id = submission.supplier_id
                     AND obligation.environment = submission.environment
                     AND obligation.id = submission.obligation_id';
        $where = ' WHERE attempt.supplier_id = ? AND attempt.environment = ?' . $filter['sql'];
        $params = [$supplierId, $environment, ...$filter['params']];

        $countStatement = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM ' . self::TABLE . ' attempt' . $join . $where,
        );
        $countStatement->execute($params);
        $total = (int) $countStatement->fetchColumn();
        $priority = '';
        if ($focusSubmissionId !== null) {
            $priority = '(attempt.submission_id = ?) DESC, ';
            $params[] = $focusSubmissionId;
        }

        // `unverified_receipt_id`: protokol dotažený tímhle pokusem (reference
        // protokolu = CorrelationID pokusu), který se uložil neověřený a vedle
        // kterého zatím nestojí ověřený protokol se stejným otiskem. Podle něj
        // obrazovka nabídne „Znovu ověřit protokol".
        $statement = $this->db->pdo()->prepare(
            'SELECT ' . self::attemptColumns() . ',
                    obligation.period_start, obligation.period_end,
                    submission.submission_kind,
                    submission.status AS submission_status,
                    submission.corrects_submission_id,
                    obligation.agenda_code,
                    obligation.subject_reference,
                    obligation.source_event_reference,
                    (SELECT snapshot.action_code
                       FROM payroll_registration_event_snapshots snapshot
                      WHERE snapshot.supplier_id = obligation.supplier_id
                        AND obligation.source_event_reference
                            = CONCAT("payroll_registration_event:", snapshot.id)
                    ) AS registration_event_action,
                    (SELECT MAX(receipt.id)
                       FROM payroll_submission_receipts receipt
                       JOIN payroll_submission_artifacts receipt_artifact
                         ON receipt_artifact.supplier_id = receipt.supplier_id
                        AND receipt_artifact.environment = receipt.environment
                        AND receipt_artifact.submission_id = receipt.submission_id
                        AND receipt_artifact.id = receipt.artifact_id
                        AND receipt_artifact.channel = attempt.channel
                      WHERE receipt.supplier_id = attempt.supplier_id
                        AND receipt.environment = attempt.environment
                        AND receipt.submission_id = attempt.submission_id
                        AND receipt.receipt_reference = attempt.correlation_reference
                        AND receipt.verification_status = "unverified"
                        AND NOT EXISTS (
                            SELECT 1
                              FROM payroll_submission_receipts trusted
                             WHERE trusted.supplier_id = receipt.supplier_id
                               AND trusted.environment = receipt.environment
                               AND trusted.submission_id = receipt.submission_id
                               AND trusted.verification_status = "trusted"
                               AND trusted.summary_hash = receipt.summary_hash
                        )
                    ) AS unverified_receipt_id,
                    -- Dílčí balík rozděleného hlášení, který pokus odeslal
                    -- (podle otisku zmrazeného artefaktu), a počet balíků.
                    -- U nerozděleného podání obojí NULL / 0.
                    (SELECT MIN(CAST(SUBSTRING_INDEX(package_part.part_reference, ":package:", -1) AS UNSIGNED))
                       FROM payroll_submission_parts package_part
                       JOIN payroll_submission_artifacts package_artifact
                         ON package_artifact.supplier_id = package_part.supplier_id
                        AND package_artifact.environment = package_part.environment
                        AND package_artifact.submission_id = package_part.submission_id
                        AND package_artifact.part_id = package_part.id
                        AND package_artifact.artifact_kind = "outbound_xml"
                        AND package_artifact.direction = "outbound"
                      WHERE package_part.supplier_id = attempt.supplier_id
                        AND package_part.environment = attempt.environment
                        AND package_part.submission_id = attempt.submission_id
                        AND package_part.part_reference LIKE "%:package:%"
                        AND package_artifact.artifact_sha256 = attempt.request_sha256
                    ) AS package_ordinal,
                    (SELECT COUNT(*)
                       FROM payroll_submission_parts package_part
                      WHERE package_part.supplier_id = attempt.supplier_id
                        AND package_part.environment = attempt.environment
                        AND package_part.submission_id = attempt.submission_id
                        AND package_part.part_reference LIKE "%:package:%"
                    ) AS package_count
               FROM ' . self::TABLE . ' attempt' . $join . $where . '
              ORDER BY ' . $priority . 'attempt.id DESC
              LIMIT ' . $limit . ' OFFSET ' . $offset,
        );
        $statement->execute($params);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = self::normalize($row);
            }
        }

        return [
            'items' => $rows,
            'total' => $total,
            // Nabídka roků se schválně NEomezuje na ledger pokusů: obrazovka
            // slévá tři zdroje a rok, ve kterém firma jen odeslala datovkou,
            // by se v nabídce vůbec neobjevil — a ta data by nešlo najít.
            'years' => $this->availableYears($supplierId, $environment),
        ];
    }

    /**
     * Den, podle kterého podání patří do měsíce. Registrace zaměstnance mzdové
     * období nemá: `period_start` je první den, kdy ji lze podat, takže nástup
     * k 1. 12. by spadl do listopadu. Rozhoduje den události (`period_end`),
     * stejně jako ve frontě k odeslání.
     */
    private static function periodDateSql(): string
    {
        return 'CASE WHEN obligation.agenda_code IN ("' . implode('", "', self::REGISTRATION_AGENDAS)
            . '") THEN obligation.period_end ELSE obligation.period_start END';
    }

    /** Agenda podání, ke kterému pokus patří; `null` = pokus nebo podání v evidenci není. */
    public function agendaCode(int $supplierId, string $environment, int $attemptId): ?string
    {
        self::assertEnvironment($environment);
        $statement = $this->db->pdo()->prepare(
            'SELECT obligation.agenda_code
               FROM ' . self::TABLE . ' attempt
               JOIN payroll_submissions submission
                 ON submission.supplier_id = attempt.supplier_id
                AND submission.environment = attempt.environment
                AND submission.id = attempt.submission_id
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
              WHERE attempt.supplier_id = ? AND attempt.environment = ? AND attempt.id = ?',
        );
        $statement->execute([$supplierId, $environment, $attemptId]);
        $code = $statement->fetchColumn();

        return is_string($code) ? $code : null;
    }

    /**
     * Uložený protokol, který dotáhl tenhle pokus. Ověřený má přednost před
     * neověřeným, mezi stejnými platí nejnovější.
     *
     * @return array{submission_id:int,receipt_id:int}|null
     */
    public function protocolReceipt(int $supplierId, string $environment, int $attemptId): ?array
    {
        self::assertEnvironment($environment);
        $statement = $this->db->pdo()->prepare(
            'SELECT receipt.submission_id, receipt.id AS receipt_id
               FROM ' . self::TABLE . ' attempt
               JOIN payroll_submission_receipts receipt
                 ON receipt.supplier_id = attempt.supplier_id
                AND receipt.environment = attempt.environment
                AND receipt.submission_id = attempt.submission_id
                AND receipt.correlation_reference = attempt.correlation_reference
              WHERE attempt.supplier_id = ? AND attempt.environment = ? AND attempt.id = ?
              ORDER BY receipt.verification_status = "trusted" DESC, receipt.id DESC
              LIMIT 1',
        );
        $statement->execute([$supplierId, $environment, $attemptId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row)
            ? ['submission_id' => (int) $row['submission_id'], 'receipt_id' => (int) $row['receipt_id']]
            : null;
    }

    /**
     * Roky, které smí nabídnout filtr — staví se z DAT, ne z pevného rozsahu.
     *
     * Bere se ROK OBDOBÍ, protože podle něj se i filtruje. Zdrojem jsou VŠECHNA
     * podání firmy, ne jen ta s pokusem: obrazovka slévá tři seznamy (ledger
     * pokusů, zmrazená podání bez pokusu, podání odeslaná datovou schránkou)
     * a hlášení odeslané datovkou žádný pokus nezakládá. Kdyby se nabídka
     * počítala z ledgeru, takový rok by v ní chyběl a jeho data by nešlo najít.
     *
     * Raději tedy o rok víc než o rok míň: prázdný rok v nabídce znamená
     * prázdný seznam, kdežto chybějící rok znamená data, ke kterým se uživatel
     * nedostane.
     *
     * @param list<string> $agendaCodes
     * @return list<int>
     */
    public function availableYears(int $supplierId, string $environment, array $agendaCodes = []): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        self::assertEnvironment($environment);
        $agendaCodes = array_values(array_unique(array_filter(
            array_map(
                static fn (string $code): string => strtoupper(trim($code)),
                $agendaCodes,
            ),
            static fn (string $code): bool => $code !== '',
        )));
        $agendaFilter = '';
        if ($agendaCodes !== []) {
            $agendaFilter = ' AND obligation.agenda_code IN ('
                . implode(', ', array_fill(0, count($agendaCodes), '?')) . ')';
        }
        $statement = $this->db->pdo()->prepare(
            'SELECT DISTINCT YEAR(' . self::periodDateSql() . ') AS y
               FROM payroll_submissions submission
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
              WHERE submission.supplier_id = ? AND submission.environment = ?'
                . $agendaFilter . '
              ORDER BY y DESC',
        );
        $statement->execute([$supplierId, $environment, ...$agendaCodes]);

        return array_values(array_filter(array_map(
            static fn ($row): int => (int) $row,
            $statement->fetchAll(PDO::FETCH_COLUMN) ?: [],
        )));
    }

    /**
     * Zmrazená podání, která jsou připravená, ale ještě nemají pokus o odeslání.
     * V historii stojí zvlášť od ledgeru: dokud nevznikl pokus, nesmí se podání
     * tvářit jako odeslané, zároveň ale nesmí po přípravě opravného či
     * stornovacího podání zmizet bez cesty k odeslání.
     *
     * ═══════════════════════════════════════════════════════════════════════
     * Proč se agendy PŘEDÁVAJÍ, a ne zadrátují
     * ═══════════════════════════════════════════════════════════════════════
     * Dřív se dotaz ptal natvrdo na `JMHZ25`. Tím byla obrazovka „Stav odeslání"
     * jediným místem, kde se dá zmrazené podání odeslat, a zároveň uměla ukázat
     * jen jednu agendu — NEMPRI a HZUPN se připravily a neměly kde odejít.
     *
     * Rozšířit dotaz na „všechny agendy s doloženým kanálem" ale NELZE: „Stav
     * odeslání" je obrazovka kanálu VREP/APEP (variabilní symbol, doptání na
     * protokol, uzavření transakce) a podání, které tudy odeslat nejde, by tam
     * dostalo tlačítko, které vždycky selže. Volající proto říká, PRO KTERÝ
     * KANÁL se ptá, a předá jeho rozsah agend:
     *
     *   VREP/APEP → jen JMHZ; PREZEC/REGZEC mají vlastní obrazovku
     *               (`PayrollRegistrationTransportAction`) a OZUSPOJ nemá
     *               odesílací adaptér vůbec, takže by tu obě jen mátly.
     *   ISDS      → {@see \MyInvoice\Service\Payroll\Submission\Isds\PayrollIsdsAgendaCatalog},
     *               volané z obrazovky té které agendy.
     *
     * Filtrovat podle sloupce `submission.channel` by bylo lákavé a bylo by to
     * špatně: JMHZ je vedené na `vrep_apep` a přitom se běžně odesílá datovkou,
     * kdežto OZUSPOJ a registrace jsou na `vrep_apep` taky, ale odeslat je tudy
     * neumíme. Kanál v evidenci říká, kde podání VZNIKLO, ne kudy může ven.
     *
     * @param list<string> $agendaCodes neprázdný seznam `agenda_code` povinnosti
     * @return list<array{
     *   submission_id:int,agenda_code:string,submission_kind:string,
     *   submission_status:string,
     *   corrects_submission_id:?int,period_start:string,period_end:string,
     *   created_at:string,outbox_id:?int,outbox_dispatch_state:?string,
     *   outbox_acceptance_state:?string,outbox_external_message_id:?string,
     *   package_count:int,packages_sent:int
     * }>
     */
    public function listReadySubmissions(
        int $supplierId,
        string $environment,
        array $agendaCodes,
        int $limit = 50,
        ?PeriodFilter $period = null,
    ): array {
        if (!$this->isAvailable()) {
            return [];
        }
        self::assertEnvironment($environment);
        $agendaCodes = array_values(array_unique(array_filter(
            array_map(
                static fn (string $code): string => strtoupper(trim($code)),
                $agendaCodes,
            ),
            static fn (string $code): bool => $code !== '',
        )));
        // Prázdný seznam NENÍ „všechno": byla by to tichá změna rozsahu
        // obrazovky pokaždé, když volající zapomene rozsah předat.
        if ($agendaCodes === []) {
            throw new \InvalidArgumentException(
                'Seznam připravených podání potřebuje aspoň jednu agendu.',
            );
        }
        $limit = max(1, min($limit, 100));
        $placeholders = implode(', ', array_fill(0, count($agendaCodes), '?'));
        // Filtr období platí i tady — viz listReadySubmissions().
        $filter = ($period ?? PeriodFilter::none())->sqlFor('obligation.period_start');
        // Dílčí balíky rozděleného hlášení (nad 1500 formulářů). Každý balík
        // je zvlášť zmrazená datová věta a zvlášť odeslaný pokus; který balík
        // už odešel, pozná ledger podle otisku zmrazeného artefaktu — přesně
        // tak, jak to při odeslání dělá JmhzDispatchService::sendPackages().
        $packageArtifact = 'FROM payroll_submission_parts package_part
               JOIN payroll_submission_artifacts package_artifact
                 ON package_artifact.supplier_id = package_part.supplier_id
                AND package_artifact.environment = package_part.environment
                AND package_artifact.submission_id = package_part.submission_id
                AND package_artifact.part_id = package_part.id
                AND package_artifact.id = (
                    SELECT MAX(latest.id)
                      FROM payroll_submission_artifacts latest
                     WHERE latest.supplier_id = package_part.supplier_id
                       AND latest.environment = package_part.environment
                       AND latest.submission_id = package_part.submission_id
                       AND latest.part_id = package_part.id
                       AND latest.artifact_kind = "outbound_xml"
                       AND latest.direction = "outbound"
                )
              WHERE package_part.supplier_id = submission.supplier_id
                AND package_part.environment = submission.environment
                AND package_part.submission_id = submission.id
                AND package_part.part_reference LIKE "%:package:%"';
        $packageSent = 'EXISTS (
                    SELECT 1 FROM ' . self::TABLE . ' package_attempt
                     WHERE package_attempt.supplier_id = submission.supplier_id
                       AND package_attempt.environment = submission.environment
                       AND package_attempt.submission_id = submission.id
                       AND package_attempt.request_sha256 = package_artifact.artifact_sha256
                       AND ' . self::blockingAttemptSql('package_attempt') . '
                )';
        $statement = $this->db->pdo()->prepare(
            'SELECT submission.id AS submission_id,
                    obligation.agenda_code,
                    submission.submission_kind,
                    submission.status AS submission_status,
                    submission.corrects_submission_id,
                    obligation.period_start, obligation.period_end,
                    submission.created_at,
                    outbox.id AS outbox_id,
                    outbox.dispatch_state AS outbox_dispatch_state,
                    outbox.acceptance_state AS outbox_acceptance_state,
                    outbox.external_message_id AS outbox_external_message_id,
                    (SELECT COUNT(*) ' . $packageArtifact . ') AS package_count,
                    (SELECT COUNT(*) ' . $packageArtifact . ' AND ' . $packageSent . ') AS packages_sent
               FROM payroll_submissions submission
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
               -- Blokuje jen pokus, po kterém MOHLA zpráva opustit aplikaci.
               -- Dokud tady stálo prosté `attempt.submission_id = submission.id`,
               -- stačil JEDEN neúspěšný pokus a zmrazené podání navždy zmizelo
               -- z nabídky k odeslání: `submission.status` zůstal `ready`, ale
               -- obrazovka pro něj neměla žádné tlačítko. Účetní pak nemohla
               -- opravné ani stornovací podání odeslat vůbec.
               -- `failed` BEZ `sent_at` znamená, že se odeslání nepovedlo
               -- dřív, než cokoli odešlo (spadlo volání VREP, nezařadilo se
               -- do ISDS fronty) — u ČSSZ po něm nic nezůstalo, takže druhý
               -- pokus nemůže nic zdvojit. Všechny ostatní stavy (včetně
               -- `failed` PO odeslání a `expired`) dál blokují: tam už se
               -- neví, co ČSSZ přijala, a řeší se stornem nebo opravou.
               -- Druhá výjimka je pokus, který účetní VĚDOMĚ ZAHODILA poté, co
               -- viděla odpověď úřadu (`expired` s kódem `abandoned_by_user`).
               -- Důvodů, proč ČSSZ podání nepřijme, je víc, než kolik jich umíme
               -- z protokolu spolehlivě rozpoznat, takže o opakování rozhoduje
               -- člověk, ne automatika podle textu odpovědi.
               -- Třetí výjimka je pokus „možná doručeno", u kterého účetní
               -- výslovně potvrdila opakování (`expired` s kódem
               -- `retry_confirmed_by_user`); sám `possibly_delivered` blokuje.
               -- TOTOŽNÉ pravidlo jako PayrollDispatchGate::attemptAllowsRetry()
               -- (viz blockingAttemptSql() a podmínka ve WHERE).
               LEFT JOIN submission_outbox outbox
                 ON outbox.id = (
                    SELECT MAX(candidate.id)
                      FROM submission_outbox candidate
                      JOIN payroll_submission_artifacts queued_artifact
                        ON queued_artifact.supplier_id = candidate.supplier_id
                       AND queued_artifact.environment = candidate.environment
                       AND queued_artifact.id = candidate.artifact_id
                       AND queued_artifact.submission_id = submission.id
                     WHERE candidate.supplier_id = submission.supplier_id
                       AND candidate.environment = submission.environment
                       AND candidate.channel = "isds"
                       AND candidate.agenda_code = obligation.agenda_code
                       AND candidate.artifact_kind = "payroll_submission"
                       AND NOT ' . PayrollSubmissionRepository::CLOSED_ISDS_OUTBOX_SQL . '
                 )
              WHERE submission.supplier_id = ?
                AND submission.environment = ?
                AND obligation.agenda_code IN (' . $placeholders . ')
                AND (
                    (submission.status = "ready"
                     AND NOT EXISTS (
                        SELECT 1 FROM ' . self::TABLE . ' attempt
                         WHERE attempt.supplier_id = submission.supplier_id
                           AND attempt.environment = submission.environment
                           AND attempt.submission_id = submission.id
                           AND ' . self::blockingAttemptSql('attempt') . '
                     ))
                    -- Rozdělené hlášení, kterému odeslání spadlo uprostřed:
                    -- první balík odešel (podání je `submitted`, po jeho
                    -- protokolu `processing`), další ne. Bez téhle větve
                    -- zmizelo z nabídky a zbylé balíky nešlo doposlat.
                    -- Balík „možná doručeno" nabídku zastaví stejně jako
                    -- u nerozděleného podání: nejdřív se musí dohledat protokol.
                    OR (submission.status IN ("submitted", "processing")
                        AND EXISTS (SELECT 1 ' . $packageArtifact . ' AND NOT ' . $packageSent . ')
                        AND NOT EXISTS (
                            SELECT 1 FROM ' . self::TABLE . ' unresolved
                             WHERE unresolved.supplier_id = submission.supplier_id
                               AND unresolved.environment = submission.environment
                               AND unresolved.submission_id = submission.id
                               AND unresolved.status = "possibly_delivered"
                        ))
                )' . $filter['sql'] . '
              ORDER BY submission.created_at DESC, submission.id DESC
              LIMIT ' . $limit,
        );
        $statement->execute([$supplierId, $environment, ...$agendaCodes, ...$filter['params']]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'submission_id' => (int) $row['submission_id'],
                'agenda_code' => (string) $row['agenda_code'],
                'submission_kind' => (string) $row['submission_kind'],
                'submission_status' => (string) $row['submission_status'],
                'corrects_submission_id' => $row['corrects_submission_id'] === null
                    ? null
                    : (int) $row['corrects_submission_id'],
                'period_start' => (string) $row['period_start'],
                'period_end' => (string) $row['period_end'],
                'created_at' => (string) $row['created_at'],
                'outbox_id' => $row['outbox_id'] === null
                    ? null
                    : (int) $row['outbox_id'],
                'outbox_dispatch_state' => $row['outbox_dispatch_state'] === null
                    ? null
                    : (string) $row['outbox_dispatch_state'],
                'outbox_acceptance_state' => $row['outbox_acceptance_state'] === null
                    ? null
                    : (string) $row['outbox_acceptance_state'],
                'outbox_external_message_id' => $row['outbox_external_message_id'] === null
                    ? null
                    : (string) $row['outbox_external_message_id'],
                'package_count' => (int) $row['package_count'],
                'packages_sent' => (int) $row['packages_sent'],
            ];
        }

        return $rows;
    }

    /**
     * Pokus, po kterém MOHLA zpráva opustit aplikaci, a proto blokuje další
     * odeslání téhož dokumentu. SQL podoba
     * {@see \MyInvoice\Service\Payroll\Submission\PayrollDispatchGate::attemptAllowsRetry()}
     * (negovaná); obě musí zůstat totožné.
     */
    private static function blockingAttemptSql(string $alias): string
    {
        return 'NOT (' . $alias . '.status = "failed" AND ' . $alias . '.sent_at IS NULL)
                AND NOT (' . $alias . '.status = "expired"
                         AND ' . $alias . '.error_code IN ("abandoned_by_user", "retry_confirmed_by_user"))
                AND ' . $alias . '.released_at IS NULL';
    }

    /**
     * Podání, která opustila aplikaci DATOVOU SCHRÁNKOU.
     *
     * ── Proč to musí existovat ──────────────────────────────────────────────
     * Přehled „Stav odeslání" se skládal výhradně z pokusů kanálu VREP a z
     * podání ve stavu `ready`. Hlášení odeslané datovkou ale žádný pokus
     * nezakládá a ze stavu `ready` odejde hned při zařazení do fronty, takže
     * z obrazovky beze stopy zmizelo. S ním zmizela i obě tlačítka, která na
     * kartě podání visí: storno i oprava. Účetní pak neměla jak reagovat na
     * protokol, který jí ČSSZ doručila do schránky.
     *
     * Vrací se jen podání, u kterých je odeslání DOLOŽENÉ řádkem odchozí fronty
     * (`sent` nebo `delivered`). Zpráva, která ve frontě teprve čeká, patří pod
     * „připravená k odeslání", ne mezi odeslaná.
     *
     * @param list<string> $agendaCodes
     * @return list<array{
     *   submission_id:int,agenda_code:string,submission_kind:string,
     *   submission_status:string,corrects_submission_id:?int,
     *   period_start:string,period_end:string,created_at:string,
     *   outbox_id:int,outbox_dispatch_state:string,
     *   outbox_acceptance_state:string,outbox_external_message_id:?string,
     *   outbox_correlation_reference:string,outbox_recipient_box_id:?string,
     *   outbox_sent_at:?string,outbox_delivered_at:?string,
     *   outbox_receipt_attached_at:?string
     * }>
     */
    public function listDispatchedSubmissions(
        int $supplierId,
        string $environment,
        array $agendaCodes,
        int $limit = 50,
        ?PeriodFilter $period = null,
    ): array {
        if (!$this->isAvailable()) {
            return [];
        }
        self::assertEnvironment($environment);
        $agendaCodes = array_values(array_unique(array_filter(
            array_map(
                static fn (string $code): string => strtoupper(trim($code)),
                $agendaCodes,
            ),
            static fn (string $code): bool => $code !== '',
        )));
        if ($agendaCodes === []) {
            throw new \InvalidArgumentException(
                'Seznam odeslaných podání potřebuje aspoň jednu agendu.',
            );
        }
        $limit = max(1, min($limit, 100));
        $placeholders = implode(', ', array_fill(0, count($agendaCodes), '?'));
        $filter = ($period ?? PeriodFilter::none())->sqlFor('obligation.period_start');
        $statement = $this->db->pdo()->prepare(
            'SELECT submission.id AS submission_id,
                    obligation.agenda_code,
                    submission.submission_kind,
                    submission.status AS submission_status,
                    submission.corrects_submission_id,
                    obligation.period_start, obligation.period_end,
                    submission.created_at,
                    outbox.id AS outbox_id,
                    outbox.dispatch_state AS outbox_dispatch_state,
                    outbox.acceptance_state AS outbox_acceptance_state,
                    outbox.external_message_id AS outbox_external_message_id,
                    outbox.correlation_reference AS outbox_correlation_reference,
                    outbox.recipient_box_id AS outbox_recipient_box_id,
                    outbox.sent_at AS outbox_sent_at,
                    outbox.delivered_at AS outbox_delivered_at,
                    outbox.receipt_attached_at AS outbox_receipt_attached_at
               FROM payroll_submissions submission
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
               JOIN submission_outbox outbox
                 ON outbox.id = (
                    SELECT MAX(candidate.id)
                      FROM submission_outbox candidate
                      JOIN payroll_submission_artifacts queued_artifact
                        ON queued_artifact.supplier_id = candidate.supplier_id
                       AND queued_artifact.environment = candidate.environment
                       AND queued_artifact.id = candidate.artifact_id
                       AND queued_artifact.submission_id = submission.id
                     WHERE candidate.supplier_id = submission.supplier_id
                       AND candidate.environment = submission.environment
                       AND candidate.channel = "isds"
                       AND candidate.agenda_code = obligation.agenda_code
                       AND candidate.artifact_kind = "payroll_submission"
                 )
              WHERE submission.supplier_id = ?
                AND submission.environment = ?
                AND obligation.agenda_code IN (' . $placeholders . ')
                AND outbox.dispatch_state IN ("sent", "delivered")
                ' . $filter['sql'] . '
              ORDER BY outbox.sent_at DESC, submission.id DESC
              LIMIT ' . $limit,
        );
        $statement->execute([$supplierId, $environment, ...$agendaCodes, ...$filter['params']]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'submission_id' => (int) $row['submission_id'],
                'agenda_code' => (string) $row['agenda_code'],
                'submission_kind' => (string) $row['submission_kind'],
                'submission_status' => (string) $row['submission_status'],
                'corrects_submission_id' => $row['corrects_submission_id'] === null
                    ? null
                    : (int) $row['corrects_submission_id'],
                'period_start' => (string) $row['period_start'],
                'period_end' => (string) $row['period_end'],
                'created_at' => (string) $row['created_at'],
                'outbox_id' => (int) $row['outbox_id'],
                'outbox_dispatch_state' => (string) $row['outbox_dispatch_state'],
                'outbox_acceptance_state' => (string) $row['outbox_acceptance_state'],
                'outbox_external_message_id' => $row['outbox_external_message_id'] === null
                    ? null
                    : (string) $row['outbox_external_message_id'],
                'outbox_correlation_reference' => (string) $row['outbox_correlation_reference'],
                'outbox_recipient_box_id' => $row['outbox_recipient_box_id'] === null
                    ? null
                    : (string) $row['outbox_recipient_box_id'],
                'outbox_sent_at' => $row['outbox_sent_at'] === null
                    ? null
                    : (string) $row['outbox_sent_at'],
                'outbox_delivered_at' => $row['outbox_delivered_at'] === null
                    ? null
                    : (string) $row['outbox_delivered_at'],
                'outbox_receipt_attached_at' => $row['outbox_receipt_attached_at'] === null
                    ? null
                    : (string) $row['outbox_receipt_attached_at'],
            ];
        }

        return $rows;
    }

    /**
     * Celá historie pokusů jednoho podání v pořadí, v jakém vznikly.
     *
     * @return list<array<string,mixed>>
     */
    public function listForSubmission(
        int $supplierId,
        string $environment,
        int $submissionId,
        bool $forUpdate = false,
    ): array {
        if (!$this->isAvailable()) {
            return [];
        }
        $statement = $this->db->pdo()->prepare(
            'SELECT ' . self::COLUMNS . '
               FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND environment = ? AND submission_id = ?
              ORDER BY attempt_no' . ($forUpdate ? ' FOR UPDATE' : ''),
        );
        $statement->execute([$supplierId, $environment, $submissionId]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = self::normalize($row);
            }
        }

        return $rows;
    }

    public function hasAttemptForUpdate(int $supplierId, string $environment, int $submissionId): bool
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT 1 FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND environment = ? AND submission_id = ?
              LIMIT 1 FOR UPDATE',
        );
        $statement->execute([$supplierId, $environment, $submissionId]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * Další volné pořadové číslo pokusu.
     *
     * Je to jen návrh, ne rezervace — unikát (firma, prostředí, podání, pořadí)
     * rozhodne až při zápisu, takže souběžný pokus se stejným číslem skončí
     * v open() doménovou chybou a volající to zkusí znovu.
     */
    public function nextAttemptNo(
        int $supplierId,
        string $environment,
        int $submissionId,
    ): int {
        if (!$this->isAvailable()) {
            return 1;
        }
        $statement = $this->db->pdo()->prepare(
            'SELECT COALESCE(MAX(attempt_no), 0) + 1
               FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND environment = ? AND submission_id = ?',
        );
        $statement->execute([$supplierId, $environment, $submissionId]);

        return (int) $statement->fetchColumn();
    }

    /**
     * @template T
     * @param callable(bool):T $operation
     * @return T
     */
    public function withVrepDispatchLock(
        int $supplierId,
        string $environment,
        int $submissionId,
        callable $operation,
    ): mixed {
        $pdo = $this->db->pdo();
        $name = NamedLockName::for($this->db, 'payroll_vrep_dispatch', "{$supplierId}:{$environment}:{$submissionId}");
        $lock = $pdo->prepare(
            'SELECT IF(IS_USED_LOCK(?) = CONNECTION_ID(), 0, GET_LOCK(?, 0))',
        );
        $lock->execute([$name, $name]);
        $owned = (int) $lock->fetchColumn() === 1;
        try {
            return $operation($owned);
        } finally {
            if ($owned) {
                $pdo->prepare('DO RELEASE_LOCK(?)')->execute([$name]);
            }
        }
    }

    /** @return array{attempt:array<string,mixed>,created:bool} */
    public function reserveVrep(
        int $supplierId,
        string $environment,
        int $submissionId,
        string $channel,
        int $attemptNo,
        string $idempotencyKey,
        string $requestSha256,
        ?int $createdBy,
    ): array {
        $submissions = new PayrollSubmissionRepository($this->db);

        return $submissions->transaction(function () use (
            $submissions, $supplierId, $environment, $submissionId, $channel, $attemptNo,
            $idempotencyKey, $requestSha256, $createdBy,
        ): array {
            $submission = $submissions->lockSubmission($supplierId, $submissionId);
            if ($submission === null || $submission['environment'] !== $environment) {
                throw new \DomainException('Podání nebylo nalezeno ve stejné firmě a prostředí.');
            }
            if ($submissions->hasActiveIsdsOutbox($supplierId, $environment, $submissionId, forUpdate: true, includeIsdsEvidence: true)) {
                throw new \DomainException('Podání už čeká v odchozí frontě datové schránky nebo jí odešlo. Výsledek přenosu ověřte v odchozí frontě.');
            }

            return $this->insertAttempt(
                $supplierId, $environment, $submissionId, $channel, $attemptNo,
                $idempotencyKey, $requestSha256, $createdBy, true,
            );
        });
    }

    /**
     * Založí pokus ve stavu `prepared`.
     *
     * Souběh na idempotenčním klíči NENÍ chyba — přesně kvůli němu klíč existuje:
     * když unikát spadne, vrátí se existující řádek. Vrátit ho ale smíme jen
     * tehdy, když je to opravdu TÝŽ požadavek. Proto se porovná otisk obsahu
     * (`request_sha256`) i scope (firma, prostředí, podání, kanál): stejný klíč
     * s jiným obsahem není opakování, ale chyba volajícího, a stejný klíč v jiné
     * firmě by byl únik dat mezi tenanty.
     *
     * @return array<string,mixed>
     */
    public function open(
        int $supplierId,
        string $environment,
        int $submissionId,
        string $channel,
        int $attemptNo,
        string $idempotencyKey,
        string $requestSha256,
        ?int $createdBy,
    ): array {
        return $this->insertAttempt(
            $supplierId, $environment, $submissionId, $channel, $attemptNo,
            $idempotencyKey, $requestSha256, $createdBy, false,
        )['attempt'];
    }

    /** @return array{attempt:array<string,mixed>,created:bool} */
    private function insertAttempt(
        int $supplierId,
        string $environment,
        int $submissionId,
        string $channel,
        int $attemptNo,
        string $idempotencyKey,
        string $requestSha256,
        ?int $createdBy,
        bool $reserveDelivery,
    ): array {
        self::assertEnvironment($environment);
        self::assertChannel($channel);
        if ($attemptNo < 1) {
            throw new \DomainException(
                'Pořadové číslo pokusu o odeslání musí být kladné.',
            );
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $requestSha256) !== 1) {
            throw new \DomainException(
                'Otisk požadavku musí být SHA-256 v malých hexadecimálních znacích.',
            );
        }
        $hash = self::idempotencyHash($idempotencyKey);

        try {
            $statement = $this->db->pdo()->prepare(
                'INSERT INTO ' . self::TABLE . '
                    (supplier_id, environment, submission_id, channel,
                     attempt_no, status, idempotency_key_hash, request_sha256,
                     created_by, error_code, error_message)
                 SELECT supplier_id, environment, id, ?, ?, ?, ?, ?, ?, ?, ?
                   FROM payroll_submissions
                  WHERE supplier_id = ? AND environment = ? AND id = ?
                    AND status <> "cancelled_in_time"
                  FOR UPDATE',
            );
            $statement->execute([
                $channel,
                $attemptNo,
                $reserveDelivery ? 'possibly_delivered' : 'prepared',
                $hash,
                $requestSha256,
                $createdBy,
                $reserveDelivery ? 'jmhz_dispatch_send_unresolved' : null,
                $reserveDelivery ? 'Výsledek přenosu zatím nebyl uložen. Ověřte výsledek u ČSSZ.' : null,
                $supplierId,
                $environment,
                $submissionId,
            ]);
            if ($statement->rowCount() !== 1) {
                throw new \DomainException('Podání bylo zrušeno nebo nebylo nalezeno ve stejné firmě a prostředí.');
            }
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== self::DUPLICATE_KEY) {
                throw $exception;
            }

            $attempt = $this->resolveDuplicate(
                $hash,
                $supplierId,
                $environment,
                $submissionId,
                $channel,
                $attemptNo,
                $requestSha256,
            );

            return ['attempt' => $attempt, 'created' => false];
        }

        return ['attempt' => $this->requireById((int) $this->db->pdo()->lastInsertId()), 'created' => true];
    }

    /**
     * Zaznamená odeslání: pokus přechází do `awaiting_protocol` a dostává
     * correlation reference, bez které by se protokol nedal spárovat zpět.
     *
     * `sent_at` se plní časem databáze (UTC), ne časem PHP — ledger má jednu
     * osu času, a to tu, na které běží ostatní důkazní tabulky.
     *
     * @return array<string,mixed>
     */
    public function markSent(
        int $attemptId,
        string $correlationReference,
        int $httpStatus,
        int $expectedVersion,
        ?string $nextRetryAt = null,
    ): array {
        if (
            preg_match(
                '/^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,127}$/D',
                $correlationReference,
            ) !== 1
        ) {
            throw new \DomainException(
                'Correlation reference pokusu o odeslání má nepovolený tvar.',
            );
        }
        self::assertHttpStatus($httpStatus);
        if ($nextRetryAt !== null) {
            $nextRetryAt = self::assertDateTime($nextRetryAt);
        }

        return $this->mutate(
            'SET status = "awaiting_protocol", correlation_reference = ?,
                 response_http_status = ?, sent_at = UTC_TIMESTAMP(),
                 next_retry_at = ?, error_code = NULL, error_message = NULL,
                 row_version = row_version + 1',
            [$correlationReference, $httpStatus, $nextRetryAt],
            $attemptId,
            $expectedVersion,
        );
    }

    /**
     * Zaznamená JEDEN dotaz na výsledek zpracování — ať dopadl jakkoli.
     *
     * Počitadlo roste vždy, i když odpověď nedávala smysl. Právě proto strop
     * pokusů funguje: kdyby se počítaly jen úspěšné dotazy, mlčící protistrana
     * by automatiku nechala běžet donekonečna.
     *
     * `$lastPollError` je věta pro člověka, ne kód: dotaz, který selhal, není
     * selhání PODÁNÍ (to je u ČSSZ a nic se mu nestalo), takže sem nepatří
     * `error_code` ani stav `failed`. Prázdná hodnota znamená, že poslední
     * dotaz odpověď dal.
     *
     * @return array<string,mixed>
     */
    public function recordPoll(
        int $attemptId,
        ?string $nextRetryAt,
        ?string $lastPollError,
        int $expectedVersion,
    ): array {
        if ($nextRetryAt !== null) {
            $nextRetryAt = self::assertDateTime($nextRetryAt);
        }
        $error = $lastPollError === null ? null : trim($lastPollError);
        if ($error === '') {
            $error = null;
        }
        if ($error !== null && mb_strlen($error) > self::ERROR_MESSAGE_MAX_LENGTH) {
            $error = mb_substr($error, 0, self::ERROR_MESSAGE_MAX_LENGTH);
        }

        return $this->mutate(
            'SET poll_count = poll_count + 1, last_polled_at = UTC_TIMESTAMP(),
                 last_poll_error = ?, next_retry_at = ?,
                 row_version = row_version + 1',
            [$error, $nextRetryAt],
            $attemptId,
            $expectedVersion,
        );
    }

    /**
     * Automatika to vzdala. `expired` je terminální stav, takže se pokus už
     * nebude dotazovat sám — a protože nezná výsledek, MUSÍ nést důvod, podle
     * kterého se dá jednat ručně.
     *
     * @return array<string,mixed>
     */
    public function markExpired(
        int $attemptId,
        string $errorCode,
        string $errorMessage,
        int $expectedVersion,
    ): array {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $errorCode) !== 1) {
            throw new \DomainException(
                'Kód důvodu vzdání pokusu musí odpovídat ^[a-z][a-z0-9_]{0,63}$, dostali jsme "'
                . $errorCode . '".',
            );
        }
        $message = trim($errorMessage);
        if ($message === '') {
            throw new \DomainException(
                'Vzdaný pokus o odeslání musí nést i důvod, nejen kód.',
            );
        }
        if (mb_strlen($message) > self::ERROR_MESSAGE_MAX_LENGTH) {
            $message = mb_substr($message, 0, self::ERROR_MESSAGE_MAX_LENGTH);
        }

        return $this->mutate(
            'SET status = "expired", error_code = ?, error_message = ?,
                 next_retry_at = NULL,
                 row_version = row_version + 1',
            [$errorCode, $message],
            $attemptId,
            $expectedVersion,
        );
    }

    /**
     * Uvolní uzavřený pokus k novému odeslání po zahození podání.
     *
     * Dokončený, propadlý ani selhaný pokus se nepřepisuje: stav, kód i text
     * zůstávají jako důkaz a vedle nich se jednou zapíše, kdy a proč účetní
     * pokus uvolnila (migrace 2556).
     *
     * @return array<string,mixed>
     */
    public function markReleased(int $attemptId, string $reason, int $expectedVersion): array
    {
        $message = trim($reason);
        if ($message === '') {
            throw new \DomainException('Uvolnění pokusu k novému odeslání musí nést důvod.');
        }

        return $this->mutate(
            'SET released_at = UTC_TIMESTAMP(), released_reason = ?,
                 row_version = row_version + 1',
            [mb_substr($message, 0, self::ERROR_MESSAGE_MAX_LENGTH)],
            $attemptId,
            $expectedVersion,
        );
    }

    /**
     * Doklad o uzavření transakce u VREP. Podací protokol uzavření vyžaduje,
     * takže neuzavřená transakce je porušení pravidel provozu — a bez zápisu by
     * se nedalo poznat, které transakce ještě otevřené jsou.
     *
     * `closed_at` je jednorázové přiřazení (trigger 1379), takže druhé volání
     * nad už uzavřeným pokusem není no-op, ale chyba; volající to musí ošetřit
     * dřív — {@see \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzDispatchService::close()}.
     *
     * @return array<string,mixed>
     */
    public function markClosed(int $attemptId, int $expectedVersion): array
    {
        $current = $this->requireById($attemptId);
        if ($current['status'] !== 'completed') {
            throw new \DomainException(
                'Uzavřít transakci lze jen u pokusu s dotaženým protokolem.',
            );
        }
        if ($current['closed_at'] !== null) {
            throw new \DomainException(
                'Transakce pokusu o odeslání #' . $attemptId . ' už je uzavřená.',
            );
        }

        return $this->mutate(
            'SET closed_at = UTC_TIMESTAMP(), close_attempts = close_attempts + 1,
                 close_error = NULL, next_retry_at = NULL,
                 row_version = row_version + 1',
            [],
            $attemptId,
            $expectedVersion,
        );
    }

    /**
     * Neúspěšné uzavření. Nesmí vypadat jako uzavřené — `closed_at` zůstává
     * prázdné a v ledgeru je vidět, kolikrát to nevyšlo a proč.
     *
     * @return array<string,mixed>
     */
    public function recordCloseFailure(
        int $attemptId,
        string $error,
        ?string $nextRetryAt,
        int $expectedVersion,
    ): array {
        $message = trim($error);
        if ($message === '') {
            throw new \DomainException(
                'Neúspěšné uzavření transakce musí nést důvod.',
            );
        }
        if (mb_strlen($message) > self::ERROR_MESSAGE_MAX_LENGTH) {
            $message = mb_substr($message, 0, self::ERROR_MESSAGE_MAX_LENGTH);
        }
        if ($nextRetryAt !== null) {
            $nextRetryAt = self::assertDateTime($nextRetryAt);
        }

        return $this->mutate(
            'SET close_attempts = close_attempts + 1, close_error = ?,
                 next_retry_at = ?,
                 row_version = row_version + 1',
            [$message, $nextRetryAt],
            $attemptId,
            $expectedVersion,
        );
    }

    /**
     * Pokusy, které čekají na protokol a mají se znovu zeptat.
     *
     * Dotaz je NAPŘÍČ FIRMAMI, protože běh na pozadí nemá přihlášeného uživatele
     * ani tenanta — scope si dohledá volající z vráceného řádku.
     *
     * Prázdné `next_retry_at` znamená „zeptej se hned", ne „nikdy": pokusy
     * založené před migrací 1379 termín nemají a vynechat je by znamenalo, že
     * na ně automatika nikdy nesáhne.
     *
     * Fronta je jen JMHZ: její worker čte JMHZ identitu a používá třídu
     * CSSZ_JMHZ. Registrační PREZEC/REGZEC pokusy sdílejí ledger, ale mají
     * vlastní frontu {@see self::listDueRegistrationPolls()}, protože se na
     * výsledek ptají přes registrační transport.
     *
     * @return list<array<string,mixed>>
     */
    public function listDuePolls(int $limit = 50): array
    {
        return $this->listDue(
            self::DUE_POLL_CONDITION,
            $limit,
        );
    }

    /**
     * Registrační pokusy (PREZEC/REGZEC), které čekají na protokol.
     *
     * Bere jen `awaiting_protocol`, stejně jako ruční „Zjistit výsledek":
     * registrační transport se u jiného stavu na ČSSZ neptá, takže by pokus
     * „možná doručeno" padal v každém běhu znovu.
     *
     * @return list<array<string,mixed>>
     */
    public function listDueRegistrationPolls(int $limit = 50): array
    {
        return $this->listDue(
            self::REGISTRATION_DUE_POLL_CONDITION,
            $limit,
            self::REGISTRATION_AGENDAS,
        );
    }

    /**
     * Dotažené registrační pokusy s neuzavřenou transakcí.
     *
     * @return list<array<string,mixed>>
     */
    public function listDueRegistrationCloses(int $limit, int $maxCloseAttempts): array
    {
        return $this->listDue(
            self::dueCloseCondition($maxCloseAttempts),
            $limit,
            self::REGISTRATION_AGENDAS,
        );
    }

    /**
     * Dotažené pokusy s neuzavřenou transakcí. Strop pokusů je v dotazu, aby
     * beznadějné uzavírání nezabíralo místo ve frontě.
     *
     * @return list<array<string,mixed>>
     */
    public function listDueCloses(int $limit, int $maxCloseAttempts): array
    {
        return $this->listDue(
            self::dueCloseCondition($maxCloseAttempts),
            $limit,
        );
    }

    public static function hasDueWork(PDO $pdo, int $maxCloseAttempts): bool
    {
        $statement = $pdo->query(
            'SELECT 1 FROM ' . self::TABLE . ' WHERE ('
            . self::dueCondition('(' . self::DUE_POLL_CONDITION . ') OR ('
                . self::dueCloseCondition($maxCloseAttempts) . ')')
            . ') OR ('
            . self::dueCondition(
                '(' . self::REGISTRATION_DUE_POLL_CONDITION . ') OR ('
                    . self::dueCloseCondition($maxCloseAttempts) . ')',
                true,
                self::REGISTRATION_AGENDAS,
            )
            . ') LIMIT 1',
        );

        return $statement === false || $statement->fetchColumn() !== false;
    }

    public static function hasUnfinishedJmhzTransport(PDO $pdo): bool
    {
        $condition = 'status = "awaiting_protocol" OR (status = "completed" AND closed_at IS NULL)';
        $statement = $pdo->query(
            'SELECT 1 FROM ' . self::TABLE . ' WHERE ('
            . self::dueCondition($condition, false)
            . ') OR ('
            . self::dueCondition($condition, false, self::REGISTRATION_AGENDAS)
            . ') LIMIT 1',
        );

        return $statement === false || $statement->fetchColumn() !== false;
    }

    private static function dueCloseCondition(int $maxCloseAttempts): string
    {
        return 'status = "completed" AND closed_at IS NULL
               AND correlation_reference IS NOT NULL
               AND close_attempts < ' . max(1, $maxCloseAttempts);
    }

    /**
     * @param list<string> $agendas
     * @return list<array<string,mixed>>
     */
    private function listDue(string $condition, int $limit, array $agendas = self::JMHZ_AGENDAS): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $limit = max(1, min($limit, 200));
        $statement = $this->db->pdo()->prepare(
            'SELECT ' . self::COLUMNS . '
               FROM ' . self::TABLE . '
              WHERE ' . self::dueCondition($condition, true, $agendas) . '
              ORDER BY next_retry_at IS NOT NULL, next_retry_at, id
              LIMIT ' . $limit,
        );
        $statement->execute();
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = self::normalize($row);
            }
        }

        return $rows;
    }

    /** @param list<string> $agendas */
    private static function dueCondition(
        string $condition,
        bool $respectSchedule = true,
        array $agendas = self::JMHZ_AGENDAS,
    ): string {
        return '(' . $condition . ') AND EXISTS (
                    SELECT 1
                      FROM payroll_submissions due_submission
                      JOIN payroll_obligations due_obligation
                        ON due_obligation.supplier_id = due_submission.supplier_id
                       AND due_obligation.environment = due_submission.environment
                       AND due_obligation.id = due_submission.obligation_id
                     WHERE due_submission.supplier_id = '
                        . self::TABLE . '.supplier_id
                       AND due_submission.environment = '
                        . self::TABLE . '.environment
                       AND due_submission.id = '
                        . self::TABLE . '.submission_id
                       AND due_obligation.agenda_code IN ("'
                        . implode('", "', $agendas) . '")
                )' . ($respectSchedule
                    ? ' AND (next_retry_at IS NULL OR next_retry_at <= UTC_TIMESTAMP())'
                    : '');
    }

    /**
     * Uzavře pokus jako doručený. `completed` je terminální stav, takže tenhle
     * krok je jednosměrný — a smí se udělat jen nad odeslaným pokusem, jinak by
     * v ledgeru vznikl „dokončený" pokus bez důkazu o odeslání.
     *
     * @return array<string,mixed>
     */
    public function markCompleted(int $attemptId, int $expectedVersion): array
    {
        $current = $this->requireById($attemptId);
        if (
            $current['sent_at'] === null
            || $current['correlation_reference'] === null
        ) {
            throw new \DomainException(
                'Dokončit lze jen pokus, který byl odeslán a má correlation reference.',
            );
        }
        // Terminální stav hlídá i trigger, ale ten vrátí SQLSTATE. Sem se ta
        // situace dostane běžně (souběh automatiky a tlačítka), takže si
        // zaslouží větu, ne pád MariaDB.
        // Uživatel vidí pořadí pokusu („Pokus č. 1"), ne interní id řádku.
        if (in_array($current['status'], ['completed', 'expired'], true)) {
            throw new \DomainException(
                'Pokus o odeslání č. ' . (int) $current['attempt_no'] . ' je už uzavřený ('
                . ($current['status'] === 'completed' ? 'protokol dotažen' : 'propadlo')
                . ') a znovu otevřít se nedá.',
            );
        }

        return $this->mutate(
            'SET status = "completed", completed_at = UTC_TIMESTAMP(),
                 row_version = row_version + 1',
            [],
            $attemptId,
            $expectedVersion,
        );
    }

    /**
     * Zaznamená neúspěch. Kód chyby i zpráva jsou povinné — neúspěch bez kódu
     * by z ledgeru udělal nečitelný záznam a znemožnil rozhodnout, jestli se
     * pokus smí opakovat. Tvar kódu i délku zprávy kontrolujeme tady, aby
     * volající dostal větu, a ne SQLSTATE.
     *
     * @return array<string,mixed>
     */
    public function markFailed(
        int $attemptId,
        string $errorCode,
        string $errorMessage,
        ?int $httpStatus,
        ?string $nextRetryAt,
        int $expectedVersion,
    ): array {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $errorCode) !== 1) {
            throw new \DomainException(
                'Kód chyby pokusu o odeslání musí odpovídat ^[a-z][a-z0-9_]{0,63}$, dostali jsme "'
                . $errorCode . '".',
            );
        }
        $message = trim($errorMessage);
        if ($message === '') {
            throw new \DomainException(
                'Neúspěšný pokus o odeslání musí nést i text chyby, nejen kód.',
            );
        }
        // Ořezáváme radši, než abychom kvůli ukecané chybě protistrany přišli
        // o celý záznam o neúspěchu.
        if (mb_strlen($message) > self::ERROR_MESSAGE_MAX_LENGTH) {
            $message = mb_substr($message, 0, self::ERROR_MESSAGE_MAX_LENGTH);
        }
        if ($httpStatus !== null) {
            self::assertHttpStatus($httpStatus);
        }
        if ($nextRetryAt !== null) {
            $nextRetryAt = self::assertDateTime($nextRetryAt);
        }

        return $this->mutate(
            'SET status = "failed", error_code = ?, error_message = ?,
                 response_http_status = ?, next_retry_at = ?,
                 row_version = row_version + 1',
            [$errorCode, $message, $httpStatus, $nextRetryAt],
            $attemptId,
            $expectedVersion,
        );
    }

    /**
     * Zaznamená pokus, u kterého požadavek MOHL dorazit k ČSSZ, ale odpověď
     * se nevrátila nebo se nedala zapsat. Na rozdíl od `failed` bez `sent_at`
     * tenhle stav opakování blokuje, dokud ho účetní výslovně nepotvrdí.
     *
     * CorrelationID se zapíše, jen když ho odpověď nesla (potvrzení převzetí
     * dorazilo, spadl až zápis). Pak podle něj jde protokol dohledat.
     *
     * @return array<string,mixed>
     */
    public function markPossiblyDelivered(
        int $attemptId,
        string $errorCode,
        string $errorMessage,
        ?int $httpStatus,
        ?string $correlationReference,
        int $expectedVersion,
    ): array {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $errorCode) !== 1) {
            throw new \DomainException(
                'Kód chyby pokusu o odeslání musí odpovídat ^[a-z][a-z0-9_]{0,63}$, dostali jsme "'
                . $errorCode . '".',
            );
        }
        $message = trim($errorMessage);
        if ($message === '') {
            throw new \DomainException(
                'Pokus „možná doručeno" musí nést i text chyby, nejen kód.',
            );
        }
        if (mb_strlen($message) > self::ERROR_MESSAGE_MAX_LENGTH) {
            $message = mb_substr($message, 0, self::ERROR_MESSAGE_MAX_LENGTH);
        }
        if ($httpStatus !== null) {
            self::assertHttpStatus($httpStatus);
        }
        if ($correlationReference !== null
            && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,127}$/D', $correlationReference) !== 1
        ) {
            $correlationReference = null;
        }

        // S CorrelationID je převzetí DOLOŽENÉ (potvrzení dorazilo, spadl až
        // zápis), takže pokus dostane i `sent_at` a automatika se podle
        // CorrelationID doptá na protokol. Bez něj doklad o odeslání není.
        return $this->mutate(
            'SET status = "possibly_delivered", error_code = ?, error_message = ?,
                 response_http_status = ?,
                 correlation_reference = COALESCE(correlation_reference, ?),
                 sent_at = CASE WHEN ? IS NOT NULL THEN COALESCE(sent_at, UTC_TIMESTAMP()) ELSE sent_at END,
                 next_retry_at = NULL,
                 row_version = row_version + 1',
            [$errorCode, $message, $httpStatus, $correlationReference, $correlationReference],
            $attemptId,
            $expectedVersion,
        );
    }

    /**
     * Fyzicky smaže řádek pokusu.
     *
     * ⚠️ VÝJIMKA z append-only ledgeru. Zahození pokusu ({@see markExpired})
     * je ta běžná cesta — řádek zůstane i s tím, co úřad odpověděl. Tohle je
     * pro případ, kdy má v přehledu zmizet úplně: pokus, který úřad nikdy
     * nepřijal a nemá k sobě dodejku, je jen šum po nepovedeném odeslání.
     *
     * Co se smí a co ne, rozhoduje
     * {@see \MyInvoice\Service\Payroll\Submission\PayrollSubmissionAttemptDeletionService};
     * tady je jen zápis, který si hlídá verzi řádku, aby nesmazal pokus, který
     * se mezitím pohnul (třeba právě dorazivším protokolem).
     */
    public function delete(int $attemptId, int $expectedVersion): void
    {
        $pdo = $this->db->pdo();
        // Append-only hlídá TRIGGER, ne jen konvence (migrace 1372). Skulina je
        // adresná: session proměnná povolí smazání jednoho konkrétního řádku
        // a hned se uklidí, takže každý jiný DELETE narazí dál. Bez ní by tenhle
        // dotaz spadl na SQLSTATE 45000 — viz migrace 1758.
        $allow = $pdo->prepare('SET @payroll_transport_attempt_delete_allowed = ?');
        $allow->execute([$attemptId]);
        try {
            $statement = $pdo->prepare(
                'DELETE FROM ' . self::TABLE . ' WHERE id = ? AND row_version = ?',
            );
            $statement->execute([$attemptId, $expectedVersion]);
        } catch (\PDOException $exception) {
            if (str_contains($exception->getMessage(), 'are append-only')) {
                throw new \DomainException(
                    'Databáze smazání pokusu odmítla — chybí migrace 1758,'
                    . ' která k tomu ledgeru otevírá adresnou výjimku.',
                    0,
                    $exception,
                );
            }
            throw $exception;
        } finally {
            $pdo->exec('SET @payroll_transport_attempt_delete_allowed = NULL');
        }
        if ($statement->rowCount() === 1) {
            return;
        }

        $current = $this->findOne('WHERE id = ?', [$attemptId]);
        if ($current === null) {
            throw new \DomainException('Pokus o odeslání #' . $attemptId . ' neexistuje.');
        }
        throw new \DomainException(
            'Pokus o odeslání #' . $attemptId
            . ' se mezitím změnil (očekávána verze ' . $expectedVersion
            . ', aktuální ' . (int) $current['row_version'] . '). Načtěte stav znovu.',
        );
    }

    /**
     * Jediná zapisovací cesta: každý UPDATE posouvá `row_version` právě o jedna
     * a zároveň si ho hlídá v podmínce. Když neprojde ani jeden řádek, není to
     * „nic se nezměnilo", ale prohraný souboj o zámek nebo neexistující pokus —
     * a to se musí ozvat, ne tiše projít.
     *
     * @param list<int|string|null> $parameters
     * @return array<string,mixed>
     */
    private function mutate(
        string $assignments,
        array $parameters,
        int $attemptId,
        int $expectedVersion,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . ' ' . $assignments . '
              WHERE id = ? AND row_version = ?',
        );
        $statement->execute([...$parameters, $attemptId, $expectedVersion]);
        if ($statement->rowCount() !== 1) {
            $current = $this->findOne('WHERE id = ?', [$attemptId]);
            if ($current === null) {
                throw new \DomainException(
                    'Pokus o odeslání #' . $attemptId . ' neexistuje.',
                );
            }
            throw new \DomainException(
                'Pokus o odeslání #' . $attemptId
                . ' byl mezitím změněn (očekávána verze ' . $expectedVersion
                . ', aktuální ' . (int) $current['row_version'] . ').',
            );
        }

        return $this->requireById($attemptId);
    }

    /**
     * Rozhodne, co znamená spadlý unikát v open().
     *
     * @return array<string,mixed>
     */
    private function resolveDuplicate(
        string $hash,
        int $supplierId,
        string $environment,
        int $submissionId,
        string $channel,
        int $attemptNo,
        string $requestSha256,
    ): array {
        $existing = $this->findOne(
            'WHERE idempotency_key_hash = ?',
            [$hash],
        );
        if ($existing === null) {
            // Klíč je volný, takže kolidovalo pořadí — někdo si číslo vzal dřív.
            throw new \DomainException(
                'Pokus č. ' . $attemptNo . ' u podání #' . $submissionId
                . ' už existuje; načtěte nové pořadové číslo a opakujte.',
            );
        }
        if (
            (int) $existing['supplier_id'] !== $supplierId
            || $existing['environment'] !== $environment
            || (int) $existing['submission_id'] !== $submissionId
            || $existing['channel'] !== $channel
        ) {
            throw new \DomainException(
                'Idempotenční klíč pokusu o odeslání už patří jinému podání.',
            );
        }
        if ($existing['request_sha256'] !== $requestSha256) {
            throw new \DomainException(
                'Stejný idempotenční klíč nesmí nést jiný obsah požadavku.',
            );
        }

        return $existing;
    }

    /** @return array<string,mixed> */
    private function requireById(int $attemptId): array
    {
        $row = $this->findOne('WHERE id = ?', [$attemptId]);
        if ($row === null) {
            throw new \DomainException(
                'Pokus o odeslání #' . $attemptId . ' neexistuje.',
            );
        }

        return $row;
    }

    /**
     * @param list<int|string> $parameters
     * @return array<string,mixed>|null
     */
    private function findOne(string $where, array $parameters): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . ' ' . $where,
        );
        $statement->execute($parameters);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return self::normalize($row);
    }

    /**
     * @param array<array-key,mixed> $row
     * @return array<string,mixed>
     */
    private static function normalize(array $row): array
    {
        /** @var array<string,mixed> $normalized */
        $normalized = [];
        foreach ($row as $key => $value) {
            $normalized[(string) $key] = $value;
        }
        foreach (
            [
                'id', 'supplier_id', 'submission_id', 'attempt_no',
                'row_version', 'poll_count', 'close_attempts', 'package_count',
            ] as $field
        ) {
            if (array_key_exists($field, $normalized)) {
                $normalized[$field] = (int) $normalized[$field];
            }
        }
        foreach (['response_http_status', 'created_by', 'corrects_submission_id', 'unverified_receipt_id', 'package_ordinal'] as $field) {
            if (array_key_exists($field, $normalized)) {
                $normalized[$field] = $normalized[$field] === null
                    ? null
                    : (int) $normalized[$field];
            }
        }
        // Období a identitu podání přidává jen přehled přes LEVÉ joiny, takže
        // u osiřelého pokusu chybí. Prázdno musí zůstat prázdnem, ne "".
        foreach (
            ['period_start', 'period_end', 'submission_kind', 'submission_status'] as $field
        ) {
            if (array_key_exists($field, $normalized)) {
                $normalized[$field] = $normalized[$field] === null
                    ? null
                    : (string) $normalized[$field];
            }
        }

        return $normalized;
    }

    /**
     * Táž projekce s prefixem tabulky, pro dotaz s JOINem.
     *
     * `id`, `status`, `channel` i `created_at` má každá ze tří spojovaných
     * tabulek, takže nekvalifikovaný seznam by byl dvojznačný. Odvozuje se
     * z COLUMNS, aby se oba seznamy nemohly rozejít.
     */
    private static function attemptColumns(): string
    {
        return implode(', ', array_map(
            static fn (string $column): string => 'attempt.' . trim($column),
            explode(',', self::COLUMNS),
        ));
    }

    private static function idempotencyHash(string $idempotencyKey): string
    {
        if (trim($idempotencyKey) === '') {
            throw new \DomainException(
                'Idempotenční klíč pokusu o odeslání nesmí být prázdný.',
            );
        }

        return hash('sha256', $idempotencyKey, true);
    }

    private static function assertEnvironment(string $environment): void
    {
        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            throw new \DomainException(
                'Neznámé prostředí podání: "' . $environment . '".',
            );
        }
    }

    private static function assertChannel(string $channel): void
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new \DomainException(
                'Neznámý kanál podání: "' . $channel . '".',
            );
        }
    }

    private static function assertHttpStatus(int $httpStatus): void
    {
        if ($httpStatus < 100 || $httpStatus > 599) {
            throw new \DomainException(
                'HTTP status odpovědi je mimo rozsah 100–599: ' . $httpStatus . '.',
            );
        }
    }

    private static function assertDateTime(string $value): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);
        if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $value) {
            throw new \DomainException(
                'Termín dalšího pokusu musí být ve tvaru Y-m-d H:i:s, dostali jsme "'
                . $value . '".',
            );
        }

        return $value;
    }
}
