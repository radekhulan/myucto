<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

use MyInvoice\Repository\Payroll\JmhzDeferralRepository;
use MyInvoice\Repository\Payroll\PayrollPeopleRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Service\Payroll\Import\Jmhz\JmhzExternalSubmissionStore;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Submission\PayrollObligationService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionCalendar;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionService;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationChangeSettlement;
use MyInvoice\Service\Report\EpoEnvelope;
use Psr\Clock\ClockInterface;

/**
 * Most mezi ověřenou přípravou JMHZ a platformou podání: z přípravy udělá
 * ZMRAZENÉ podání připravené k odeslání na VREP a jeho datovou větu uloží
 * jako artefakt.
 *
 * Tři rozhodnutí, na kterých celá vrstva stojí:
 *
 * 1. **Kanál je `vrep_apep`, ne ruční nahrání.** Není to jen štítek: ledger
 *    pokusů má databázový trigger vyžadující shodu kanálu pokusu s kanálem
 *    podání, takže špatná hodnota tady udělá z podání něco, co se nedá odeslat.
 * 2. **GUIDy vznikají právě jednou.** Test je generuje při každém běhu nové —
 *    proto je jen testem. Tady se vygenerují, zapíšou do XML a to XML se uloží
 *    jako artefakt; artefakt JE zmrazená pravda, žádná další tabulka na GUIDy
 *    není potřeba. Idempotentní opakování proto XML NESMÍ stavět znovu: nové
 *    GUIDy by pod stejným podáním tiše vyrobily jiný dokument a duplicitu
 *    přijatého podání nelze u ČSSZ vzít zpět.
 * 3. **Co by ČSSZ zamítla, se nezmrazí.** Běží tu tentýž katalog kontrol jako
 *    v testu; nepřipravené podání skončí výjimkou a NEZALOŽÍ SE NIC. Zmrazit
 *    vědomě vadné podání znamená jen odsunout zamítnutí blíž ke lhůtě.
 */
final readonly class JmhzSubmissionBridgeService
{
    public const AGENDA_CODE = 'JMHZ25';
    public const SOURCE_EVENT_TYPE = 'jmhz_preparation_snapshot';
    private const CHANNEL = 'vrep_apep';
    private const PRODUCT_NAME = 'MyÚčto.cz';
    private const SUBJECT_TYPE = 'payroll_run';

    /**
     * Kontrola 290 je propustná, ale u hlášení po splatnosti pojistného se
     * slevou může ČSSZ slevu neuznat a dopočítat pojistné. Zmrazit takové
     * hlášení jde jen s výslovným potvrzením účetní; bez něj skončí tímhle
     * kódem, podle kterého obrazovka nabídne potvrzení.
     */
    public const LATE_DISCOUNT_CONFIRMATION_CODE = 'jmhz_submission_late_discount_confirmation_required';
    private const LATE_DISCOUNT_CONTROL_ID = 290;

    /** Měsíc, za který řádné hlášení už podal předchozí mzdový program. */
    public const EXTERNAL_SUBMISSION_CODE = 'jmhz_period_submitted_externally';

    /** Do 48 h po přijaté změně údajů (REGZEC A3): odeslat i tak, nebo odložit dotčené. */
    public const REGISTRATION_SETTLING_CODE = 'jmhz_registration_change_settling';

    /**
     * Kód chyby 409 pro obrazovku. Potvrzení slevy po lhůtě a měsíc podaný
     * předchozím programem nesou vlastní kód (obrazovka nabídne potvrzení,
     * resp. odkaz na historii převzatých podání); ostatní je obecný konflikt.
     * Sdílí ho zmrazení hlášení i příprava z měsíčního přehledu.
     */
    public static function clientErrorCode(JmhzXmlException $exception): string
    {
        return in_array(
            $exception->validationCode,
            [self::LATE_DISCOUNT_CONFIRMATION_CODE, self::EXTERNAL_SUBMISSION_CODE, self::REGISTRATION_SETTLING_CODE],
            true,
        ) ? $exception->validationCode : 'conflict';
    }

    public function __construct(
        private JmhzScenario1DocumentService $documents,
        private JmhzScenario1XmlValidator $validator,
        private JmhzScenario1ControlValidator $controls,
        private JmhzSubmissionGuidFactory $guids,
        private PayrollSubmissionRepository $submissionRepository,
        private PayrollSubmissionService $submissions,
        private ClockInterface $clock,
        private PayrollObligationService $obligations,
        private JmhzDeadlinePolicy $deadlines,
        private JmhzDeferralRepository $deferrals,
        /**
         * Historie podání předchozím programem. Volitelná jako ostatní rozšíření
         * platformy: testy mostu ji stavět nemusí a bez ní se nic nekontroluje.
         */
        private ?JmhzExternalSubmissionStore $external = null,
        /**
         * Odstup 48 hodin po přijaté změně údajů zaměstnance (REGZEC A3).
         * Volitelný stejně jako historie podání předchozím programem.
         */
        private ?PayrollRegistrationChangeSettlement $registrationSettlement = null,
        /** Jména dotčených osob v hlášce o blokaci; bez něj zůstane jen počet. */
        private ?PayrollPeopleRepository $people = null,
        /**
         * Rozliší u nálezu čteného ze schváleného běhu, jestli je údaj už
         * opravený a zbývá jen opravná revize. Volitelný jako ostatní rozšíření.
         */
        private ?JmhzFrozenSourceAdvisor $frozenSource = null,
    ) {}

    /**
     * Řádné hlášení za měsíc, za který řádné (nebo opravné) hlášení už podal předchozí
     * mzdový program, ČSSZ zamítne jako duplicitní (kontrola č. 22 katalogu kontrol).
     * Proto se takové podání nezmrazí vůbec; hláška říká, kde se to dá ověřit a opravit.
     */
    private function assertNotSubmittedExternally(int $supplierId, string $environment, string $periodStart): void
    {
        if ($this->external === null) {
            return;
        }
        $period = substr($periodStart, 0, 7);
        $sent = $this->external->sentMonthly($supplierId, $environment, $period);
        if ($sent === null) {
            return;
        }
        $when = $sent['submitted_at'] !== null
            ? ', odesláno ' . (new \DateTimeImmutable((string) $sent['submitted_at']))->format('j. n. Y')
            : '';
        throw new JmhzXmlException(
            self::EXTERNAL_SUBMISSION_CODE,
            sprintf(
                'Za období %s už %s měsíční hlášení podal předchozí mzdový program (%s%s). Druhé řádné hlášení za stejný '
                . 'měsíc ČSSZ zamítne (kontrola č. 22 katalogu kontrol), proto se nepřipraví. Opravné hlášení za tento měsíc '
                . 'navážete v Mzdy → Podání → JMHZ, oddíl Oprava měsíce podaného předchozím programem (původní XML nebo '
                . 'GUID podání a formulářů). Pokud záznam neodpovídá (hlášení ve skutečnosti '
                . 'neodešlo), odeberte ho v Mzdy → Podání → JMHZ, oddíl Podání předchozím programem, a přípravu zopakujte.',
                substr($period, 5, 2) . '/' . substr($period, 0, 4),
                $sent['submission_type'] === 'O' ? 'opravné' : 'řádné',
                $sent['program'] ?? ($sent['source'] === JmhzExternalSubmissionStore::SOURCE_PAMICA ? 'PAMICA' : 'nahrané XML hlášení'),
                $when,
            ),
        );
    }

    /**
     * Hlášení odeslané dřív než 48 hodin po přijaté změně údajů zaměstnance
     * (REGZEC A3) ČSSZ může zamítnout (FAQ ČSSZ, chyba 243), proto se
     * nezmrazí; hláška říká, od kdy to jde.
     */
    private function assertRegistrationChangesSettled(
        int $supplierId,
        string $environment,
        JmhzScenario1NormalizedDocument $document,
        bool $confirmed,
        int $preparationId,
        ?int $officeId,
    ): void {
        if ($this->registrationSettlement === null || $confirmed) {
            return;
        }
        $employmentIds = [];
        foreach ((array) ($document->payload['people'] ?? []) as $person) {
            foreach ((array) (is_array($person) ? ($person['employments'] ?? []) : []) as $employment) {
                $id = is_array($employment) ? ($employment['employment_id'] ?? null) : null;
                if (is_int($id) && $id > 0) {
                    $employmentIds[] = $id;
                }
            }
        }
        $pending = $this->registrationSettlement->pendingUntil(
            $supplierId,
            $environment,
            $employmentIds,
            \DateTimeImmutable::createFromInterface($this->clock->now()),
        );
        if ($pending !== null) {
            throw new JmhzXmlException(
                self::REGISTRATION_SETTLING_CODE,
                PayrollRegistrationChangeSettlement::message(
                    $pending['until'],
                    count($pending['employment_ids']),
                ),
                [],
                [
                    'settling' => [
                        'until' => $pending['until']->format(\DateTimeInterface::ATOM),
                        'employment_ids' => $pending['employment_ids'],
                    ],
                    'deferral' => [
                        'preparation_id' => $preparationId,
                        'environment' => $environment,
                        'office_id' => $officeId,
                        'employment_ids' => $pending['employment_ids'],
                        'count' => count($pending['employment_ids']),
                    ],
                ],
            );
        }
    }

    /**
     * @return array{
     *   submission_id:int,part_id:int,artifact_id:int,
     *   status:string,row_version:int,environment:string,
     *   source_snapshot_hash:string,artifact_sha256:string,created:bool,
     *   submission_guid:string,variable_symbol:string
     * }
     */
    public function bridge(
        int $supplierId,
        int $preparationId,
        ?int $obligationId,
        string $environment,
        ?int $createdBy = null,
        ?int $officeId = null,
        bool $lateDiscountConfirmed = false,
        bool $registrationSettlingConfirmed = false,
    ): array {
        if ($supplierId <= 0
            || $preparationId <= 0
            || ($obligationId !== null && $obligationId <= 0)
            || ($createdBy !== null && $createdBy <= 0)
            || ($officeId !== null && $officeId <= 0)
        ) {
            throw new \InvalidArgumentException(
                'Rozsah JMHZ bridge není platný.',
            );
        }

        // Dokument se řeší JEŠTĚ PŘED transakcí a bez obálky, takže tu žádný
        // GUID nevzniká. Kdyby se sestavoval až uvnitř, nešlo by rozhodnout
        // o idempotenci dřív, než se něco zmrazí.
        $resolution = $this->documents->resolve(
            $supplierId,
            $environment,
            $preparationId,
            $officeId,
        );
        // Ročník hlášení určuje vykazované období, ne den odeslání. Verze bez
        // připnuté specifikace se nezmrazí a nezaloží ani povinnost. Brána
        // běží před výčtem blokací přípravy: za 01/2027 má účetní slyšet, že
        // verze 2027 ještě není, ne nálezy, po jejichž opravě by skončila tady.
        $candidatePeriod = $resolution->candidate?->payload['scope']['period_start'] ?? null;
        if (is_string($candidatePeriod) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $candidatePeriod) === 1) {
            // Totéž platí pro období, které ještě neskončilo: katalog kontrol by
            // ho zastavil až po zaevidování povinnosti a výčtem kontrol 43, 44
            // a 90. Závora to řekne jednou větou a nic nezaloží.
            (new JmhzPreparationGate($this->deadlines, $this->clock))->assertOpen($candidatePeriod);
        }
        if ($resolution->status() !== 'resolved') {
            $payload = JmhzBlockerRemediationPath::payload(
                $resolution->blockers,
                $this->people,
                $supplierId,
                is_string($candidatePeriod) ? $candidatePeriod : $resolution->blockedPeriodStart,
            );
            $candidateRun = $resolution->candidate?->payload['scope']['run_id'] ?? null;
            if ($this->frozenSource !== null && is_int($candidateRun) && $candidateRun > 0) {
                $payload = $this->frozenSource->annotate($supplierId, $candidateRun, $payload);
            }
            throw new JmhzXmlException(
                'jmhz_submission_preparation_blocked',
                'Příprava JMHZ není úplná, podání se nezakládá: '
                    . ($this->people === null
                        ? JmhzBlockerExplainer::describe($resolution->blockers)
                        : JmhzBlockerExplainer::describeNamed($resolution->blockers, $this->people, $supplierId))
                    . self::alreadyFixedSentence($payload),
                $payload,
                self::deferralContext($resolution, $preparationId, $environment, $officeId),
            );
        }
        $document = $resolution->requireResolvedDocument();
        /*
         * Nad 1500 formulářů se hlášení dělí do dílčích balíků
         * ({@see JmhzScenario1XmlSerializer::serializePackages()}). Všechny
         * nesou tentýž GUID podání i datum vyplnění, proto se zmrazují naráz:
         * jedno podání, jedna součást a jeden artefakt na balík. Každý balík
         * se pak odesílá jako samostatné dílčí podání s vlastním protokolem.
         */
        $split = self::formCount($document) > $this->validator->packageFormLimit();
        $snapshotHash = self::snapshotHash($document);
        $runId = self::runId($document);
        $periodStart = self::periodStart($document);
        $obligationId ??= $this->registerRegularObligation(
            $supplierId,
            $preparationId,
            $environment,
            $createdBy,
            $officeId,
            $snapshotHash,
            $runId,
            $periodStart,
        );
        $keys = self::idempotencyKeys(
            $supplierId,
            $environment,
            $obligationId,
            $snapshotHash,
            $officeId,
        );

        return $this->submissionRepository->transaction(function () use (
            $supplierId,
            $preparationId,
            $obligationId,
            $environment,
            $createdBy,
            $officeId,
            $resolution,
            $document,
            $snapshotHash,
            $runId,
            $periodStart,
            $keys,
            $lateDiscountConfirmed,
            $registrationSettlingConfirmed,
            $split,
        ): array {
            if (!$this->submissionRepository->lockSupplier($supplierId)) {
                throw new \DomainException(
                    'Firma JMHZ podání nebyla nalezena.',
                );
            }
            $this->assertObligation(
                $this->submissionRepository->lockObligation(
                    $supplierId,
                    $obligationId,
                    $environment,
                ),
                $runId,
                $periodStart,
                $officeId,
            );

            $submission = $this->submissions->prepare(
                $supplierId,
                $obligationId,
                'regular',
                self::CHANNEL,
                $snapshotHash,
                $keys['submission'],
                null,
                null,
                $createdBy,
                $environment,
            );
            if (!$submission['created']) {
                return $this->replayedResult(
                    $supplierId,
                    $environment,
                    $snapshotHash,
                    $submission,
                    $keys['artifact'],
                    JmhzSpecVersion::forPeriodStart($periodStart),
                );
            }
            // Až za opakováním: už zmrazené podání se vrací beze změny, nové řádné
            // za měsíc podaný předchozím programem nevznikne (výjimka vrátí transakci).
            $this->assertNotSubmittedExternally($supplierId, $environment, $periodStart);
            $this->assertRegistrationChangesSettled(
                $supplierId,
                $environment,
                $document,
                $registrationSettlingConfirmed,
                $preparationId,
                $officeId,
            );

            // Odsud dál se mrazí. GUIDy vznikají právě tady a nikde jinde.
            $envelope = JmhzSubmissionEnvelope::create(
                $this->guids->next(),
                $this->formGuids($document),
                $this->filledAt(),
                self::PRODUCT_NAME,
                EpoEnvelope::appVersion() ?? '0',
            );
            if ($split) {
                $frozen = $this->freezePackages(
                    $supplierId,
                    $environment,
                    $preparationId,
                    $officeId,
                    $createdBy,
                    $resolution,
                    $envelope,
                    $submission,
                    $snapshotHash,
                    $runId,
                    $keys['artifact'],
                    $lateDiscountConfirmed,
                );
                $this->bindDeferrals($supplierId, $environment, $resolution, $submission['id']);

                return $frozen;
            }
            $result = $this->validator->dryRun($resolution, $envelope);
            // XSD hlídá tvar, katalog kontrol obsah. Nepropustná vada nebo
            // nepokrytá kontrola znamená, že by podání ČSSZ neprošlo — a pak
            // se nesmí založit vůbec nic; výjimka vrátí transakci zpět.
            $controls = $this->controls->forVersion(JmhzSpecVersion::forPeriodStart($periodStart))->validate(
                $result['xml'],
                JmhzControlContext::forValidatedDocument(
                    $this->localDate(),
                    $document,
                    $this->documents->priorSavingsMinor($supplierId, $document),
                ),
            );
            if (!$controls->submittable()) {
                throw new JmhzXmlException(
                    'jmhz_submission_controls_failed',
                    'Podání JMHZ neprošlo katalogem kontrol, nezakládá se: '
                        . self::describeControls($controls),
                );
            }
            self::assertLateDiscountConfirmed($controls, $lateDiscountConfirmed);
            $identity = self::frozenIdentity($result['xml']);

            $part = $this->submissions->addPart(
                $supplierId,
                $submission['id'],
                $submission['row_version'],
                self::partReference($preparationId, $officeId),
                self::AGENDA_CODE,
                self::runReference($runId, $officeId),
                'jmhz_preparation',
                self::sourceEventReference($preparationId),
                $snapshotHash,
            );
            $artifact = $this->submissions->storeArtifact(
                $supplierId,
                $submission['id'],
                $part['submission_row_version'],
                $part['id'],
                'outbound_xml',
                'outbound',
                'application/xml',
                $result['xml'],
                $result['schema']['package_key'],
                $controls->catalogKey,
                self::CHANNEL,
                $keys['artifact'],
                $createdBy,
            );
            if (!hash_equals(
                $result['sha256'],
                $artifact['artifact_sha256'],
            )) {
                throw new JmhzXmlException(
                    'jmhz_submission_artifact_mismatch',
                    'Otisk uloženého artefaktu neodpovídá zmrazenému XML JMHZ.',
                );
            }
            $validated = $this->submissions->transition(
                $supplierId,
                $submission['id'],
                $artifact['submission_row_version'],
                'validated',
            );
            $ready = $this->submissions->transition(
                $supplierId,
                $submission['id'],
                $validated['row_version'],
                'ready',
            );
            $this->bindDeferrals($supplierId, $environment, $resolution, $submission['id']);

            return [
                'submission_id' => $submission['id'],
                'part_id' => $part['id'],
                'artifact_id' => $artifact['id'],
                'status' => $ready['status'],
                'row_version' => $ready['row_version'],
                'environment' => $environment,
                'source_snapshot_hash' => $snapshotHash,
                'artifact_sha256' => $artifact['artifact_sha256'],
                'created' => true,
                'submission_guid' => $identity['submission_guid'],
                'variable_symbol' => $identity['variable_symbol'],
            ];
        });
    }

    /**
     * Odložené vztahy se k řádnému hlášení váží v TÉŽE transakci jako jeho
     * zmrazení: formulář, který hlášení vynechalo, musí mít dohledatelnou
     * povinnost doplnit ho opravou. Bez vazby by odložení vypadalo jako
     * vyřízené, jakmile se revize změní.
     */
    private function bindDeferrals(
        int $supplierId,
        string $environment,
        JmhzScenario1Resolution $resolution,
        int $submissionId,
    ): void {
        if ($resolution->exclusion?->purpose !== JmhzFormExclusion::PURPOSE_DEFERRAL) {
            return;
        }
        foreach ($resolution->exclusion->deferralIds as $deferralId) {
            $this->deferrals->insertBinding($supplierId, $deferralId, $environment, $submissionId);
        }
    }

    /**
     * Zmrazení hlášení rozděleného do dílčích balíků.
     *
     * Balíky se staví z jedné obálky (tentýž GUID podání a datum vyplnění,
     * pravidla ČSSZ pro dílčí podání), každý projde XSD i katalogem kontrol
     * a dostane vlastní součást podání (`…:package:N`) s vlastním artefaktem.
     * Stačí jediný nepropustný nález v kterémkoli balíku a nezmrazí se nic.
     *
     * @param array<string,mixed> $submission
     * @return array{
     *   submission_id:int,part_id:int,artifact_id:int,
     *   status:string,row_version:int,environment:string,
     *   source_snapshot_hash:string,artifact_sha256:string,created:bool,
     *   submission_guid:string,variable_symbol:string,
     *   packages:list<array{ordinal:int,part_id:int,artifact_id:int,artifact_sha256:string}>
     * }
     */
    private function freezePackages(
        int $supplierId,
        string $environment,
        int $preparationId,
        ?int $officeId,
        ?int $createdBy,
        JmhzScenario1Resolution $resolution,
        JmhzSubmissionEnvelope $envelope,
        array $submission,
        string $snapshotHash,
        int $runId,
        string $artifactKey,
        bool $lateDiscountConfirmed,
    ): array {
        $built = $this->validator->dryRunPackages($resolution, $envelope);
        $count = count($built['packages']);
        $document = $resolution->requireResolvedDocument();
        $version = JmhzSpecVersion::forPeriodStart(self::periodStart($document));
        $context = JmhzControlContext::forValidatedDocument(
            $this->localDate(),
            $document,
            $this->documents->priorSavingsMinor($supplierId, $document),
        );
        foreach ($built['packages'] as $package) {
            $controls = $this->controls->forVersion($version)->validate(
                $package['xml'],
                $context,
            );
            if (!$controls->submittable()) {
                throw new JmhzXmlException(
                    'jmhz_submission_controls_failed',
                    sprintf(
                        'Dílčí balík %d z %d neprošel katalogem kontrol, podání se nezakládá: %s',
                        $package['ordinal'],
                        $count,
                        self::describeControls($controls),
                    ),
                );
            }
            self::assertLateDiscountConfirmed($controls, $lateDiscountConfirmed);
        }
        $identity = self::frozenIdentity($built['packages'][0]['xml']);
        $rowVersion = (int) $submission['row_version'];
        $packages = [];
        foreach ($built['packages'] as $package) {
            $part = $this->submissions->addPart(
                $supplierId,
                (int) $submission['id'],
                $rowVersion,
                self::packagePartReference($preparationId, $officeId, $package['ordinal']),
                self::AGENDA_CODE,
                self::runReference($runId, $officeId),
                'jmhz_preparation',
                self::sourceEventReference($preparationId),
                $snapshotHash,
            );
            $artifact = $this->submissions->storeArtifact(
                $supplierId,
                (int) $submission['id'],
                $part['submission_row_version'],
                $part['id'],
                'outbound_xml',
                'outbound',
                'application/xml',
                $package['xml'],
                $built['schema']['package_key'],
                JmhzControlSourceCatalog::keyFor($version),
                self::CHANNEL,
                self::packageArtifactKey($artifactKey, $package['ordinal']),
                $createdBy,
            );
            if (!hash_equals($package['sha256'], $artifact['artifact_sha256'])) {
                throw new JmhzXmlException(
                    'jmhz_submission_artifact_mismatch',
                    'Otisk uloženého artefaktu neodpovídá zmrazenému XML JMHZ.',
                );
            }
            $rowVersion = (int) $artifact['submission_row_version'];
            $packages[] = [
                'ordinal' => $package['ordinal'],
                'part_id' => (int) $part['id'],
                'artifact_id' => (int) $artifact['id'],
                'artifact_sha256' => $artifact['artifact_sha256'],
            ];
        }
        $validated = $this->submissions->transition($supplierId, (int) $submission['id'], $rowVersion, 'validated');
        $ready = $this->submissions->transition(
            $supplierId,
            (int) $submission['id'],
            $validated['row_version'],
            'ready',
        );

        return [
            'submission_id' => (int) $submission['id'],
            'part_id' => $packages[0]['part_id'],
            'artifact_id' => $packages[0]['artifact_id'],
            'status' => $ready['status'],
            'row_version' => $ready['row_version'],
            'environment' => $environment,
            'source_snapshot_hash' => $snapshotHash,
            'artifact_sha256' => $packages[0]['artifact_sha256'],
            'created' => true,
            'submission_guid' => $identity['submission_guid'],
            'variable_symbol' => $identity['variable_symbol'],
            'packages' => $packages,
        ];
    }

    public static function packagePartReference(int $preparationId, ?int $officeId, int $ordinal): string
    {
        if ($ordinal <= 0) {
            throw new \InvalidArgumentException('Pořadí dílčího balíku musí být kladné.');
        }

        return self::partReference($preparationId, $officeId) . ":package:{$ordinal}";
    }

    /**
     * Klíč artefaktu a odkaz součásti dílčího balíku. Podle přípony
     * `:package:N` hledá balíky odeslání ({@see JmhzFrozenPayloadReader::packages()}),
     * takže ji musí nést každé rozdělené podání, řádné i opravné.
     */
    public static function packageArtifactKey(string $artifactKey, int $ordinal): string
    {
        return "{$artifactKey}:package:{$ordinal}";
    }

    /**
     * Kolik osob s nálezem lze z řádného hlášení odložit; podle toho obrazovka
     * nabídne „Odložit všechny dotčené".
     *
     * @return array<string,mixed>
     */
    private static function deferralContext(
        JmhzScenario1Resolution $resolution,
        int $preparationId,
        string $environment,
        ?int $officeId,
    ): array {
        $employees = [];
        $employmentEmployee = [];
        $people = $resolution->candidate?->payload['people'] ?? [];
        foreach (is_array($people) ? $people : [] as $person) {
            $employeeId = is_array($person) ? ($person['employee_id'] ?? null) : null;
            foreach ((is_array($person) && is_array($person['employments'] ?? null) ? $person['employments'] : []) as $employment) {
                if (is_int($employeeId) && is_array($employment) && is_int($employment['employment_id'] ?? null)) {
                    $employmentEmployee[$employment['employment_id']] = $employeeId;
                }
            }
        }
        $firm = 0;
        foreach ($resolution->blockers as $blocker) {
            if (!$blocker->deferrable()) {
                $firm++;
                continue;
            }
            $employee = $blocker->entityType === 'employment'
                ? ($employmentEmployee[(int) $blocker->entityId] ?? 'employment:' . $blocker->entityId)
                : $blocker->entityId;
            $employees[(string) $employee] = true;
        }
        if ($employees === []) {
            return [];
        }

        return [
            'deferral' => [
                'preparation_id' => $preparationId,
                'environment' => $environment,
                'office_id' => $officeId,
                'employment_ids' => null,
                'count' => count($employees),
                'firm_blocker_count' => $firm,
            ],
        ];
    }

    private static function formCount(JmhzScenario1NormalizedDocument $document): int
    {
        $declared = $document->payload['header']['individual_form_count'] ?? null;
        if (is_int($declared)) {
            return $declared;
        }
        $count = 0;
        foreach ((array) ($document->payload['people'] ?? []) as $person) {
            $count += is_array($person) ? count((array) ($person['employments'] ?? [])) : 0;
        }

        return $count;
    }

    /**
     * Varování kontroly 290 (sleva po lhůtě) se musí potvrdit dřív, než se
     * hlášení zmrazí. Bez potvrzení skončí zmrazení kódem
     * {@see self::LATE_DISCOUNT_CONFIRMATION_CODE} a nevznikne nic.
     */
    public static function assertLateDiscountConfirmed(
        JmhzControlEvaluationReport $controls,
        bool $confirmed,
    ): void {
        if ($confirmed) {
            return;
        }
        foreach ($controls->warnings() as $finding) {
            if ($finding->controlId === self::LATE_DISCOUNT_CONTROL_ID) {
                throw new JmhzXmlException(
                    self::LATE_DISCOUNT_CONFIRMATION_CODE,
                    $finding->message,
                );
            }
        }
    }

    public static function sourceEventReference(int $preparationId): string
    {
        if ($preparationId <= 0) {
            throw new \InvalidArgumentException(
                'Příprava JMHZ musí být kladné číslo.',
            );
        }

        return "jmhz_preparation:{$preparationId}";
    }

    /**
     * Idempotenční klíč povinnosti nese přípravu i otisk snapshotu, takže DRUHÁ
     * příprava za totéž období (jiná revize běhu) je pro něj nový vstup. Sám
     * o sobě proto duplicitní řádné hlášení nezastaví — udělá to
     * {@see PayrollObligationService::UNIQUE_REGULAR_PERIOD_AGENDAS} a klíč
     * `uq_payroll_obligations_regular_period`. Guard je schválně tam a ne tady:
     * `register()` je společná cesta všech agend, kdežto tenhle most vidí jen
     * JMHZ.
     */
    private function registerRegularObligation(
        int $supplierId,
        int $preparationId,
        string $environment,
        ?int $createdBy,
        ?int $officeId,
        string $snapshotHash,
        int $runId,
        string $periodStart,
    ): int {
        $period = \DateTimeImmutable::createFromFormat('!Y-m-d', $periodStart);
        if (!$period instanceof \DateTimeImmutable
            || $period->format('Y-m-d') !== $periodStart
        ) {
            throw new JmhzXmlException(
                'jmhz_submission_period_missing',
                'Dokument JMHZ nenese platné vykazované období.',
            );
        }
        // Povinnost z dřívější přípravy, která se nezmrazila (podání k ní
        // nevzniklo): nová příprava za totéž období ji převezme. Jinak by ji
        // pojistka jediného řádného hlášení odmítla jako druhé řádné, přestože
        // se za období nic nepodalo.
        $unfiled = $this->submissionRepository->findUnfiledRegularObligationId(
            $supplierId,
            $environment,
            self::AGENDA_CODE,
            self::runReference($runId, $officeId),
            $periodStart,
        );
        if ($unfiled !== null) {
            return $unfiled;
        }
        $window = $this->deadlines->forPeriod($periodStart);
        $officeKey = $officeId === null ? 'all' : (string) $officeId;
        $withdrawnId = $this->submissionRepository->lastWithdrawnRegularSubmissionId(
            $supplierId,
            $environment,
            self::AGENDA_CODE,
            self::runReference($runId, $officeId),
            self::sourceEventReference($preparationId),
            $periodStart,
        );
        $registered = $this->obligations->register(
            $supplierId,
            self::AGENDA_CODE,
            self::SUBJECT_TYPE,
            self::runReference($runId, $officeId),
            $periodStart,
            $period->modify('last day of this month')->format('Y-m-d'),
            'regular',
            self::CHANNEL,
            self::SOURCE_EVENT_TYPE,
            self::sourceEventReference($preparationId),
            $snapshotHash,
            $window->earliestSubmissionOn,
            $window->dueOn,
            $window->calendarBasis,
            $window->rulesetId,
            $window->rulesetHash,
            "jmhz25-regular-obligation:{$supplierId}:{$environment}:"
                . "{$preparationId}:{$officeKey}:{$snapshotHash}"
                . ($withdrawnId === null ? '' : ":after:{$withdrawnId}"),
            $createdBy,
            $createdBy,
            null,
            $environment,
        );

        return (int) $registered['id'];
    }

    /**
     * Předmět povinnosti.
     *
     * Hlášení se podává za REGISTRACI u OSSZ, takže běh přes víc účtáren má víc
     * povinností a víc podání. Oddělit je musí právě tahle reference: klíč
     * `uq_payroll_submissions_regular` pouští na jednu povinnost právě jedno
     * řádné podání, takže dvě registrace pod jednou povinností by se tiše
     * srazily na jedno. Jednoúčtárenský běh (`null`) drží původní tvar, aby
     * povinnosti evidované dřív zůstaly platné.
     */
    public static function runReference(int $runId, ?int $officeId = null): string
    {
        if ($runId <= 0 || ($officeId !== null && $officeId <= 0)) {
            throw new \InvalidArgumentException(
                'Mzdový běh a mzdová účtárna musí být kladná čísla.',
            );
        }

        return $officeId === null
            ? "payroll_run:{$runId}"
            : "payroll_run:{$runId}:office:{$officeId}";
    }

    public static function partReference(
        int $preparationId,
        ?int $officeId = null,
    ): string {
        if ($preparationId <= 0 || ($officeId !== null && $officeId <= 0)) {
            throw new \InvalidArgumentException(
                'Příprava JMHZ a mzdová účtárna musí být kladná čísla.',
            );
        }

        return $officeId === null
            ? "jmhz25:{$preparationId}"
            : "jmhz25:{$preparationId}:office:{$officeId}";
    }

    /**
     * Idempotentní opakování. Vrací PŮVODNÍ artefakt a jeho bajty — XML se tu
     * zásadně nestaví znovu, protože by dostalo nové GUIDy a pod týmž podáním
     * by vznikl jiný dokument, než jaký je zmrazený.
     *
     * @param array{
     *   id:int,status:string,row_version:int,request_fingerprint:string,
     *   source_snapshot_hash:string,submission_kind:string,channel:string,
     *   environment:string,obligation_id:int,corrects_submission_id:?int,
     *   correlation_reference:?string,created:bool
     * } $submission
     * @return array{
     *   submission_id:int,part_id:int,artifact_id:int,
     *   status:string,row_version:int,environment:string,
     *   source_snapshot_hash:string,artifact_sha256:string,created:bool,
     *   submission_guid:string,variable_symbol:string
     * }
     */
    private function replayedResult(
        int $supplierId,
        string $environment,
        string $snapshotHash,
        array $submission,
        string $artifactKey,
        JmhzSpecVersion $version,
    ): array {
        if ($submission['status'] !== 'ready'
            || $submission['channel'] !== self::CHANNEL
            || !hash_equals($snapshotHash, $submission['source_snapshot_hash'])
        ) {
            throw new JmhzXmlException(
                'jmhz_submission_replay_state_invalid',
                'Existující podání JMHZ už není v idempotentním stavu ready.',
            );
        }
        $artifact = $this->submissionRepository
            ->findArtifactByIdempotencyForUpdate(
                $supplierId,
                hash('sha256', $artifactKey, true),
                $environment,
            );
        // Rozdělené hlášení má artefakt za každý balík; podání zastupuje první.
        $packages = $this->submissionRepository->listPackageOutboundXmlArtifacts(
            $supplierId,
            $environment,
            $submission['id'],
        );
        if ($artifact === null && $packages !== []) {
            $artifact = $this->submissionRepository->findArtifactByIdempotencyForUpdate(
                $supplierId,
                hash('sha256', self::packageArtifactKey($artifactKey, 1), true),
                $environment,
            );
        }
        if ($artifact === null
            || $artifact['submission_id'] !== $submission['id']
            || $artifact['part_id'] === null
            || $artifact['artifact_kind'] !== 'outbound_xml'
            || $artifact['direction'] !== 'outbound'
            || $artifact['mime_type'] !== 'application/xml'
            || $artifact['xsd_version'] !== JmhzSchemaCatalog::packageKeyFor($version)
            || $artifact['catalog_version'] !== JmhzControlSourceCatalog::keyFor($version)
            || $artifact['channel'] !== self::CHANNEL
        ) {
            throw new JmhzXmlException(
                'jmhz_submission_replay_mismatch',
                'Zmrazený artefakt podání JMHZ chybí nebo neodpovídá podání.',
            );
        }
        // `artifactBytes()` sám ověřuje délku i SHA-256 proti archivu, takže
        // sem se nedostane nic jiného než přesně to, co se kdysi zmrazilo.
        $identity = self::frozenIdentity(
            $this->submissions->artifactBytes($supplierId, $artifact['id']),
        );

        $result = [
            'submission_id' => $submission['id'],
            'part_id' => $artifact['part_id'],
            'artifact_id' => $artifact['id'],
            'status' => $submission['status'],
            'row_version' => $submission['row_version'],
            'environment' => $environment,
            'source_snapshot_hash' => $snapshotHash,
            'artifact_sha256' => $artifact['artifact_sha256'],
            'created' => false,
            'submission_guid' => $identity['submission_guid'],
            'variable_symbol' => $identity['variable_symbol'],
        ];
        if ($packages !== []) {
            $result['packages'] = $packages;
        }

        return $result;
    }

    /**
     * @param array{
     *   id:int,environment:string,agenda_code:string,subject_type:string,
     *   subject_reference:string,period_start:string,period_end:string,
     *   obligation_kind:string,status:string,row_version:int,
     *   earliest_submission_on:string,due_on:string
     * }|null $obligation
     */
    private function assertObligation(
        ?array $obligation,
        int $runId,
        string $periodStart,
        ?int $officeId = null,
    ): void {
        if ($obligation === null) {
            throw new JmhzXmlException(
                'jmhz_submission_obligation_required',
                'Podání JMHZ vyžaduje předem evidovanou povinnost a lhůtu.',
            );
        }
        if ($obligation['agenda_code'] !== self::AGENDA_CODE
            || $obligation['subject_type'] !== self::SUBJECT_TYPE
            || $obligation['subject_reference'] !== self::runReference($runId, $officeId)
            || $obligation['obligation_kind'] !== 'regular'
            || $obligation['period_start'] !== $periodStart
            || !in_array($obligation['status'], ['open', 'prepared'], true)
        ) {
            throw new JmhzXmlException(
                'jmhz_submission_obligation_scope_mismatch',
                'Evidovaná povinnost neodpovídá mzdovému běhu, období ani agendě JMHZ.',
            );
        }
    }

    /**
     * GUID podání a variabilní symbol se čtou ZE ZMRAZENÉHO XML, ne z dokumentu
     * ani z databáze. Transportní vrstva staví obálku právě kolem těchhle dvou
     * hodnot a GovTalk obálka vyžaduje shodu variabilního symbolu s hlavičkou
     * datové věty — dohledávat je znovu jinde by tu shodu mohlo tiše rozbít.
     *
     * @return array{submission_guid:string,variable_symbol:string}
     */
    private static function frozenIdentity(string $xml): array
    {
        $identity = JmhzFrozenSubmissionIdentity::read($xml);

        return [
            'submission_guid' => $identity->submissionGuid,
            'variable_symbol' => $identity->variableSymbol,
        ];
    }

    /** @return array<int,string> */
    private function formGuids(JmhzScenario1NormalizedDocument $document): array
    {
        $people = $document->payload['people'] ?? null;
        $guids = [];
        if (!is_array($people)) {
            return $guids;
        }
        foreach ($people as $person) {
            $employments = is_array($person)
                ? ($person['employments'] ?? null)
                : null;
            if (!is_array($employments)) {
                continue;
            }
            foreach ($employments as $employment) {
                $employmentId = is_array($employment)
                    ? ($employment['employment_id'] ?? null)
                    : null;
                if (is_int($employmentId) && $employmentId > 0) {
                    $guids[$employmentId] = $this->guids->next();
                }
            }
        }

        return $guids;
    }

    private function filledAt(): string
    {
        return PayrollSubmissionCalendar::filledAt($this->clock->now());
    }

    private function localDate(): string
    {
        return PayrollSubmissionCalendar::today($this->clock->now());
    }

    private static function snapshotHash(
        JmhzScenario1NormalizedDocument $document,
    ): string {
        $provenance = $document->payload['provenance'] ?? null;
        $hash = is_array($provenance)
            ? ($provenance['snapshot_fingerprint'] ?? null)
            : null;
        if (!is_string($hash)
            || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1
        ) {
            throw new JmhzXmlException(
                'jmhz_submission_snapshot_hash_missing',
                'Dokument JMHZ nenese otisk přípravy, ze které vznikl.',
            );
        }

        return $hash;
    }

    private static function runId(
        JmhzScenario1NormalizedDocument $document,
    ): int {
        $scope = $document->payload['scope'] ?? null;
        $runId = is_array($scope) ? ($scope['run_id'] ?? null) : null;
        if (!is_int($runId) || $runId <= 0) {
            throw new JmhzXmlException(
                'jmhz_submission_run_missing',
                'Dokument JMHZ nenese mzdový běh, ke kterému patří.',
            );
        }

        return $runId;
    }

    private static function periodStart(
        JmhzScenario1NormalizedDocument $document,
    ): string {
        $scope = $document->payload['scope'] ?? null;
        $periodStart = is_array($scope)
            ? ($scope['period_start'] ?? null)
            : null;
        if (!is_string($periodStart)
            || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $periodStart) !== 1
        ) {
            throw new JmhzXmlException(
                'jmhz_submission_period_missing',
                'Dokument JMHZ nenese vykazované období.',
            );
        }

        return $periodStart;
    }

    /**
     * Stejné vstupy musí vést na totéž podání, různé nikdy na společné. Otisk
     * přípravy je v klíči proto, že právě on odlišuje dvě podání za totéž
     * období postavená nad jinými daty.
     *
     * ─────────────────────────────────────────────────────────────────────────
     * IDEMPOTENCE — A TÍM I GUID — JE PER REGISTRACI, NE PER REVIZI
     * ─────────────────────────────────────────────────────────────────────────
     * Klíč nese mzdovou účtárnu, protože jedna příprava dá tolik podání, kolik
     * má revize registrací u OSSZ, a otisk přípravy je pro všechny stejný. Bez
     * účtárny v klíči by druhá registrace narazila na idempotentní opakování
     * první: dostala by zpět CIZÍ zmrazený artefakt — tedy cizí GUID i cizí
     * variabilní symbol — místo vlastního podání.
     *
     * Že se tím GUIDy oddělí, plyne z toho, KDE vznikají: `bridge()` je
     * generuje jen na větvi `created === true`. Dva různé klíče proto vedou na
     * dvě zakládající větve a dva různé GUIDy; tentýž klíč vede na
     * `replayedResult()`, který XML nestaví znovu a vrátí původní GUID. Přesně
     * to obojí zadání žádá: dvě registrace ≠ tentýž GUID, opakování téže
     * registrace = tentýž GUID.
     *
     * `null` (jednoúčtárenský běh) záměrně DRŽÍ PŮVODNÍ KLÍČ — bajtově se do
     * kanonického JSONu nepromítne jinak než jako chybějící dimenze, takže se
     * dřív zmrazená podání idempotentně dohledají dál.
     *
     * @return array{submission:string,artifact:string}
     */
    private static function idempotencyKeys(
        int $supplierId,
        string $environment,
        int $obligationId,
        string $snapshotHash,
        ?int $officeId = null,
    ): array {
        $scope = [
            'schema_reference' => 'payroll-jmhz-submission-bridge.v1',
            'supplier_id' => $supplierId,
            'environment' => $environment,
            'obligation_id' => $obligationId,
            'source_snapshot_hash' => $snapshotHash,
        ];
        if ($officeId !== null) {
            $scope['payroll_office_id'] = $officeId;
        }
        $fingerprint = hash('sha256', CanonicalJson::encode($scope));

        return [
            'submission' => "jmhz25-submission:{$fingerprint}",
            'artifact' => "jmhz25-artifact:{$fingerprint}",
        ];
    }

    /**
     * Věta pro případ, kdy účetní údaj už opravila a hlášení se přesto
     * zastavilo: bez ní nepozná, jestli se oprava neuložila, nebo jen chybí
     * opravná revize běhu.
     *
     * @param list<array<string,mixed>> $payload
     */
    private static function alreadyFixedSentence(array $payload): string
    {
        $fixed = 0;
        $open = 0;
        foreach ($payload as $row) {
            if (($row['needs_revision'] ?? false) !== true) {
                continue;
            }
            if (($row['fixed_in_source'] ?? null) === true) {
                ++$fixed;
            } elseif (($row['fixed_in_source'] ?? null) === false) {
                ++$open;
            }
        }
        if ($fixed === 0) {
            return '';
        }

        return $open === 0
            ? ' Údaj je v evidenci už opravený, schválený mzdový běh ale nese původní hodnotu: zbývá jen opravná revize běhu.'
            : ' Část údajů je v evidenci už opravená, schválený mzdový běh ale nese původní hodnoty.';
    }

    private static function describeControls(
        JmhzControlEvaluationReport $report,
    ): string {
        $parts = array_map(
            static fn (JmhzControlFinding $finding): string
                => "kontrola {$finding->controlId} — {$finding->message}",
            [...$report->blocking(), ...$report->coverageGaps()],
        );

        return $parts === [] ? 'důvod neuveden' : implode('; ', $parts);
    }
}
