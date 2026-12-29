<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

use MyInvoice\Repository\Payroll\JmhzDeferralRepository;
use MyInvoice\Repository\Payroll\JmhzExternalRootRepository;
use MyInvoice\Repository\Payroll\JmhzPreparationSnapshotRepository;
use MyInvoice\Repository\Payroll\PayrollPeopleRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Submission\PayrollObligationService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionCalendar;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionService;
use MyInvoice\Service\Report\EpoEnvelope;
use Psr\Clock\ClockInterface;

final readonly class JmhzContentCorrectionSubmissionService
{
    private const CHANNEL = 'vrep_apep';

    /** Kanály, kterými smí být odeslané opravované řádné podání. */
    private const ROOT_CHANNELS = ['vrep_apep', 'isds'];

    private const PRODUCT_NAME = 'MyÚčto.cz';

    public function __construct(
        private JmhzScenario1DocumentService $documents,
        private JmhzScenario1XmlValidator $validator,
        private JmhzScenario1ControlValidator $controls,
        private JmhzSubmissionGuidFactory $guids,
        private JmhzEffectiveFormLedgerResolver $effective,
        private JmhzFrozenPayloadReader $frozen,
        private JmhzPreparationSnapshotRepository $preparations,
        private PayrollPeopleRepository $people,
        private PayrollSubmissionRepository $repository,
        private PayrollSubmissionService $submissions,
        private PayrollObligationService $obligations,
        private ClockInterface $clock,
        private JmhzDeadlinePolicy $deadlines,
        private JmhzDeferralRepository $deferrals,
        private ?JmhzExternalRootRepository $externalRoots = null,
    ) {}

    /** @return array<string,mixed> */
    public function preparationCandidates(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
        ?int $officeId = null,
    ): array {
        $this->regularRoot($supplierId, $environment, $regularSubmissionId);
        $this->effective->assertNoReadyCorrection($supplierId, $environment, $regularSubmissionId);
        $obligation = $this->repository->findObligationOfSubmission(
            $supplierId,
            $environment,
            $regularSubmissionId,
        ) ?? throw new \DomainException('K řádnému podání chybí evidovaná povinnost.');
        if ($obligation['subject_type'] !== 'payroll_run'
            || preg_match(
                '/^payroll_run:([1-9][0-9]*)(?::office:([1-9][0-9]*))?$/D',
                $obligation['subject_reference'],
                $matches,
            ) !== 1
        ) {
            throw new \DomainException('Řádné podání nemá jednoznačný mzdový běh.');
        }
        $runId = (int) $matches[1];
        $obligationOfficeId = isset($matches[2]) ? (int) $matches[2] : null;
        if ($officeId !== null && $obligationOfficeId !== null && $officeId !== $obligationOfficeId) {
            throw new \DomainException('Zvolená mzdová účtárna neodpovídá řádnému podání.');
        }
        $effectiveOfficeId = $officeId ?? $obligationOfficeId;

        $rows = [];
        foreach ($this->preparations->listSourceReadyForCorrection(
            $supplierId,
            $environment,
            $runId,
            $obligation['period_start'],
            false,
        ) as $preparation) {
            try {
                [, $document] = $this->context(
                    $supplierId,
                    $environment,
                    $regularSubmissionId,
                    $preparation['id'],
                    $effectiveOfficeId,
                );
            } catch (\DomainException $exception) {
                continue;
            }
            $rows[] = [
                ...$preparation,
                'document_sha256' => $document->sha256(),
            ];
        }

        return [
            'environment' => $environment,
            'submission_id' => $regularSubmissionId,
            'preparations' => $rows,
            'auto_selected_preparation_id' => count($rows) === 1 ? $rows[0]['id'] : null,
            'run_id' => $runId,
            'current_revision_id' => $this->deferrals->currentApprovedRevisionId($supplierId, $runId),
        ];
    }

    /** @return array<string,mixed> */
    public function candidates(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
        int $preparationId,
        ?int $officeId = null,
    ): array {
        [$resolution, $document, $identity, $current] = $this->context(
            $supplierId,
            $environment,
            $regularSubmissionId,
            $preparationId,
            $officeId,
        );
        $set = $this->effective->resolve(
            $supplierId,
            $environment,
            $regularSubmissionId,
            self::externalIds($current),
        );
        $names = $this->people->namesForTenant(
            $supplierId,
            array_values(array_unique(array_column($current, 'employee_id'))),
        );
        // Koho protokol vytkl. Bere se z uložených výsledků formulářů, ne
        // z dotazu na VREP — jinak by u hlášení odeslaného datovkou zůstal
        // seznam bez označení, přestože chyby v evidenci máme.
        $flagged = $this->protocolErrorsByEmployment(
            $supplierId,
            $environment,
            $regularSubmissionId,
        );
        $root = $this->externalRoots?->forSubmission($supplierId, $environment, $regularSubmissionId);
        $changed = $this->changedAcceptedForms(
            $supplierId,
            $environment,
            $regularSubmissionId,
            $resolution,
            $identity,
            $current,
            $set,
        );
        $rows = [];
        foreach ($current as $externalId => $row) {
            $externalId = (string) $externalId;
            $state = $set->forEmployment($externalId);
            $rows[] = [
                'employment_external_identifier' => $externalId,
                'person_external_identifier' => $row['person_external_identifier'],
                'employee_name' => $names[$row['employee_id']] ?? null,
                'effective_state' => $state->state,
                'protocol_error_count' => $flagged[$externalId] ?? 0,
                'action' => $state->state === 'accepted'
                    ? 'correct_values'
                    : 'complete_form',
                // true/false jen u přijatého formuláře, který šlo porovnat;
                // null = neporovnáno (formulář není přijatý, nebo porovnání selhalo).
                'changed' => $state->state === 'accepted' ? ($changed[$externalId] ?? null) : null,
                'required' => ($changed[$externalId] ?? null) !== false,
            ];
        }

        return [
            'environment' => $environment,
            'submission_id' => $regularSubmissionId,
            'preparation_id' => $preparationId,
            'submission_guid' => $identity->submissionGuid,
            'external_root' => $root === null ? null : ['mode' => $root['mode'], 'period' => $root['period']],
            'document_sha256' => $document->sha256(),
            'forms' => $rows,
            'blocked_forms' => array_map(
                static fn (JmhzScenario1Blocker $blocker): array => $blocker->toArray(),
                $resolution->excludedBlockers,
            ),
        ];
    }

    /**
     * @param list<string> $employmentExternalIdentifiers
     * @return array<string,mixed>
     */
    public function freeze(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
        int $preparationId,
        array $employmentExternalIdentifiers,
        ?int $createdBy = null,
        ?int $officeId = null,
    ): array {
        if ($supplierId <= 0 || $regularSubmissionId <= 0 || $preparationId <= 0
            || !in_array($environment, ['test', 'production'], true)
        ) {
            throw new \InvalidArgumentException('Rozsah obsahové opravy JMHZ není platný.');
        }
        $selection = self::selection($employmentExternalIdentifiers);
        $requestHash = hash('sha256', CanonicalJson::encode([
            'schema_reference' => 'payroll-jmhz-content-correction-request.v1',
            'supplier_id' => $supplierId,
            'environment' => $environment,
            'regular_submission_id' => $regularSubmissionId,
            'preparation_id' => $preparationId,
            'office_id' => $officeId,
            'employment_external_identifiers' => $selection,
        ]));
        $submissionKey = 'jmhz25-content-correction-submission:' . $requestHash;
        $artifactKey = 'jmhz25-content-correction-artifact:' . $requestHash;

        return $this->repository->transaction(function () use (
            $supplierId,
            $environment,
            $regularSubmissionId,
            $preparationId,
            $officeId,
            $selection,
            $createdBy,
            $requestHash,
            $submissionKey,
            $artifactKey,
        ): array {
            if (!$this->repository->lockSupplier($supplierId)) {
                throw new \DomainException('Firma JMHZ podání nebyla nalezena.');
            }
            $existing = $this->repository->findSubmissionByIdempotencyForUpdate(
                $supplierId,
                hash('sha256', $submissionKey, true),
                $environment,
            );
            if ($existing !== null) {
                return $this->replayed($supplierId, $environment, $existing, $artifactKey);
            }
            [$resolution, $document, $identity, $current] = $this->context(
                $supplierId,
                $environment,
                $regularSubmissionId,
                $preparationId,
                $officeId,
                $selection,
            );
            // Oprava jde ve verzi období řádného hlášení (za 2026 i v roce 2027).
            JmhzSpecPackageCatalog::requireBuildableForPeriod(sprintf('%04d-%02d-01', $identity->year, $identity->month));
            $set = $this->effective->resolve(
                $supplierId,
                $environment,
                $regularSubmissionId,
                self::externalIds($current),
            );
            $this->assertCompleteSelection(
                $supplierId,
                $environment,
                $regularSubmissionId,
                $resolution,
                $identity,
                $current,
                $set,
                $selection,
            );
            $forms = [];
            $formGuids = [];
            foreach ($selection as $externalId) {
                $source = $current[$externalId] ?? null;
                if ($source === null) {
                    throw new JmhzXmlException(
                        'jmhz_content_correction_source_form_missing',
                        'Aktuální příprava neobsahuje vybraný pracovní vztah.',
                    );
                }
                $state = $set->forEmployment($externalId);
                $employmentId = $source['employment_id'];
                if ($state->state === 'accepted' && $state->formGuid !== null) {
                    $forms[] = JmhzContentCorrectionForm::amendAccepted(
                        $employmentId,
                        $state->formGuid,
                        true,
                        true,
                    );
                    $formGuids[$employmentId] = $state->formGuid;
                    continue;
                }
                $forms[] = match ($state->state) {
                    'rejected' => JmhzContentCorrectionForm::replaceRejected($employmentId, true, true),
                    'cancelled' => JmhzContentCorrectionForm::replaceCancelled($employmentId, true, true),
                    'missing' => JmhzContentCorrectionForm::replaceMissing($employmentId, true, true),
                    default => throw new JmhzXmlException(
                        'jmhz_content_correction_state_invalid',
                        'Vybraný formulář nemá bezpečně opravitelný stav.',
                    ),
                };
                $formGuids[$employmentId] = $this->guids->next();
            }
            $plan = JmhzContentCorrectionPlan::create($forms);
            $envelope = JmhzSubmissionEnvelope::createForExistingSubmission(
                $identity->submissionGuid,
                $formGuids,
                $this->filledAt(),
                self::PRODUCT_NAME,
                EpoEnvelope::appVersion() ?? '0',
            );
            $result = $this->validator->dryRunCorrectionPackages($resolution, $envelope, $plan);
            $this->assertWholeCompanyControls($supplierId, $resolution, $identity, $current, $set);
            $obligation = $this->repository->findObligationOfSubmission(
                $supplierId,
                $environment,
                $regularSubmissionId,
            ) ?? throw new JmhzXmlException(
                'jmhz_submission_obligation_required',
                'K původnímu podání chybí evidovaná povinnost.',
            );
            $correctionObligationId = $this->correctionObligation(
                $supplierId,
                $environment,
                $obligation,
                $regularSubmissionId,
                $preparationId,
                $requestHash,
                $createdBy,
            );
            $submission = $this->submissions->prepare(
                $supplierId,
                $correctionObligationId,
                'correction',
                self::CHANNEL,
                $document->sha256(),
                $submissionKey,
                null,
                $regularSubmissionId,
                $createdBy,
                $environment,
            );
            if (!$submission['created']) {
                return $this->replayed($supplierId, $environment, $submission, $artifactKey);
            }
            /*
             * Nad 1500 opravených součástí je oprava víc dílčích balíků
             * (Pravidla podání JMHZ 1.4.5, kap. 3). Zmrazují se naráz jako
             * u řádného hlášení: jedno podání, součást a artefakt na balík,
             * s příponou `:package:N`, podle které je odeslání najde.
             */
            $split = count($result['packages']) > 1;
            $rowVersion = $submission['row_version'];
            $part = null;
            $artifact = null;
            foreach ($result['packages'] as $package) {
                $packagePart = $this->submissions->addPart(
                    $supplierId,
                    $submission['id'],
                    $rowVersion,
                    $split
                        ? JmhzSubmissionBridgeService::packageArtifactKey(
                            "jmhz25-content-correction:{$preparationId}",
                            $package['ordinal'],
                        )
                        : "jmhz25-content-correction:{$preparationId}",
                    JmhzSubmissionBridgeService::AGENDA_CODE,
                    $obligation['subject_reference'],
                    'jmhz_preparation',
                    JmhzSubmissionBridgeService::sourceEventReference($preparationId),
                    $document->sha256(),
                );
                $packageArtifact = $this->submissions->storeArtifact(
                    $supplierId,
                    $submission['id'],
                    $packagePart['submission_row_version'],
                    $packagePart['id'],
                    'outbound_xml',
                    'outbound',
                    'application/xml',
                    $package['xml'],
                    $result['schema']['package_key'],
                    JmhzControlSourceCatalog::keyFor($identity->specVersion),
                    self::CHANNEL,
                    $split
                        ? JmhzSubmissionBridgeService::packageArtifactKey($artifactKey, $package['ordinal'])
                        : $artifactKey,
                    $createdBy,
                );
                $rowVersion = $packageArtifact['submission_row_version'];
                $part ??= $packagePart;
                $artifact ??= $packageArtifact;
            }
            if ($part === null || $artifact === null) {
                throw new JmhzXmlException(
                    'jmhz_content_correction_without_forms',
                    'Obsahová oprava nevytvořila žádný balík.',
                );
            }
            $validated = $this->submissions->transition(
                $supplierId,
                $submission['id'],
                $rowVersion,
                'validated',
            );
            $ready = $this->submissions->transition(
                $supplierId,
                $submission['id'],
                $validated['row_version'],
                'ready',
            );
            // Odložený vztah, jehož formulář tahle oprava doplňuje, se tím
            // vyřizuje. Vazba drží, KTERÁ oprava to byla; zda ji ČSSZ přijala,
            // se čte ze stavu toho podání.
            $selectedEmploymentIds = [];
            foreach ($selection as $externalId) {
                $selectedEmploymentIds[] = $current[$externalId]['employment_id'];
            }
            foreach ($this->deferrals->bindingsForRegular(
                $supplierId,
                $environment,
                $regularSubmissionId,
                true,
            ) as $binding) {
                if (in_array($binding['employment_id'], $selectedEmploymentIds, true)) {
                    $this->deferrals->completeBinding(
                        $supplierId,
                        $binding['binding_id'],
                        $environment,
                        $submission['id'],
                    );
                }
            }

            return [
                'submission_id' => $submission['id'],
                'part_id' => $part['id'],
                'artifact_id' => $artifact['id'],
                'artifact_sha256' => $artifact['artifact_sha256'],
                'status' => $ready['status'],
                'row_version' => $ready['row_version'],
                'environment' => $environment,
                'created' => true,
                'submission_kind' => 'correction',
                'corrects_submission_id' => $regularSubmissionId,
                'submission_guid' => $identity->submissionGuid,
                'variable_symbol' => $identity->variableSymbol,
                'month' => $identity->month,
                'year' => $identity->year,
            ];
        });
    }

    /**
     * @param list<string> $selection vybrané vztahy (ID PPV); prázdné = výpis kandidátů
     * @return array{JmhzScenario1Resolution,JmhzScenario1NormalizedDocument,JmhzFrozenSubmissionIdentity,array<string,array{employee_id:int,employment_id:int,person_external_identifier:string}>}
     */
    private function context(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
        int $preparationId,
        ?int $officeId,
        array $selection = [],
    ): array {
        if ($supplierId <= 0 || $regularSubmissionId <= 0 || $preparationId <= 0
            || !in_array($environment, ['test', 'production'], true)
        ) {
            throw new \InvalidArgumentException('Rozsah obsahové opravy JMHZ není platný.');
        }
        $this->regularRoot($supplierId, $environment, $regularSubmissionId);
        $obligationOfficeId = $this->obligationOfficeId($supplierId, $environment, $regularSubmissionId);
        $officeId ??= $obligationOfficeId;
        $resolution = $this->documents->resolveForCorrection(
            $supplierId,
            $environment,
            $preparationId,
            $officeId,
            $selection,
        );
        if ($resolution->status() !== 'resolved') {
            throw new JmhzXmlException(
                'jmhz_content_correction_preparation_blocked',
                'Opravu nelze sestavit - nález leží na vybraném vztahu nebo v pojistné části '
                    . 'a souhrnu: '
                    . JmhzBlockerExplainer::describeNamed($resolution->blockers, $this->people, $supplierId),
            );
        }
        $document = $resolution->requireResolvedDocument();
        $identity = $this->frozen->identity($supplierId, $environment, $regularSubmissionId);
        $header = is_array($document->payload['header'] ?? null) ? $document->payload['header'] : [];
        if (($header['year'] ?? null) !== $identity->year
            || ($header['month'] ?? null) !== $identity->month
        ) {
            throw new JmhzXmlException(
                'jmhz_content_correction_scope_mismatch',
                sprintf(
                    'Aktuální příprava je za období %s, opravované řádné hlášení za %02d/%04d.',
                    is_int($header['month'] ?? null) && is_int($header['year'] ?? null)
                        ? sprintf('%02d/%04d', $header['month'], $header['year'])
                        : 'neznámé',
                    $identity->month,
                    $identity->year,
                ),
            );
        }
        $scope = is_array($document->payload['scope'] ?? null) ? $document->payload['scope'] : [];
        if ($obligationOfficeId !== null
            && is_int($scope['office_id'] ?? null)
            && $scope['office_id'] !== $obligationOfficeId
        ) {
            throw new JmhzXmlException(
                'jmhz_content_correction_scope_mismatch',
                'Aktuální příprava patří jiné mzdové účtárně (registraci u OSSZ) než'
                    . ' opravované řádné hlášení.',
            );
        }
        /*
         * Hlavička opravy se bere ze ZMRAZENÉHO řádného hlášení. ČSSZ páruje
         * opravu s původním podáním přes GUID a variabilní symbol (kontrola 22:
         * „idPodani je již použito s jiným variabilním symbolem"). Když se VS
         * účtárny mezitím změnil (oprava překlepu, nová registrace), nesmí se
         * do opravy propsat nový - oprava by se k řádnému hlášení nepřiřadila.
         * Registrace je tatáž, to hlídá kontrola účtárny výš.
         */
        if (($header['variable_symbol'] ?? null) !== $identity->variableSymbol) {
            $payload = $document->payload;
            $payload['header']['variable_symbol'] = $identity->variableSymbol;
            $document = new JmhzScenario1NormalizedDocument($payload);
            $resolution = new JmhzScenario1Resolution(
                $document,
                [],
                $resolution->excludedBlockers,
                $resolution->exclusion,
            );
        }
        $lastCorrectionOn = $this->deadlines->lastCorrectionOn(sprintf(
            '%04d-%02d-01',
            $identity->year,
            $identity->month,
        ));
        if ($this->localDate() > $lastCorrectionOn) {
            throw new JmhzXmlException(
                'jmhz_content_correction_deadline_expired',
                'Desetiletá lhůta pro obsahovou opravu tohoto období uplynula.',
            );
        }

        return [$resolution, $document, $identity, self::currentForms($document)];
    }

    /**
     * Mzdová účtárna, za jejíž registraci se řádné hlášení podalo (z předmětu
     * povinnosti). Jednoúčtárenský běh ji v předmětu nenese.
     */
    private function obligationOfficeId(int $supplierId, string $environment, int $regularSubmissionId): ?int
    {
        $obligation = $this->repository->findObligationOfSubmission(
            $supplierId,
            $environment,
            $regularSubmissionId,
        );
        if ($obligation === null
            || preg_match(
                '/^payroll_run:[1-9][0-9]*(?::office:([1-9][0-9]*))?$/D',
                $obligation['subject_reference'],
                $matches,
            ) !== 1
        ) {
            return null;
        }

        return isset($matches[1]) ? (int) $matches[1] : null;
    }

    /**
     * Chyby vytknuté protokolem, přeložené z GUIDů formulářů na pracovní vztahy.
     *
     * Překlad se dělá až tady, podle zmrazené datové věty každého podání
     * v řetězci. Uložený výsledek formuláře totiž identitu zaměstnance nést
     * nemusí — protokol o zpracování uvádí u chyby jen `idFormulare` — a starší
     * záznamy ji nenesou vůbec. Zmrazená věta ji má vždycky.
     *
     * @return array<string,int> identifikátor vztahu → počet vytknutých chyb
     */
    private function protocolErrorsByEmployment(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
    ): array {
        $chain = $this->repository->jmhzChainForRoot(
            $supplierId,
            $environment,
            $regularSubmissionId,
        );
        $submissionIds = array_map(
            static fn (array $member): int => (int) $member['id'],
            $chain,
        );
        $counts = $this->repository->jmhzProtocolErrorCountsByForm(
            $supplierId,
            $environment,
            $submissionIds,
        );
        if ($counts === []) {
            return [];
        }

        $byEmployment = [];
        foreach ($submissionIds as $memberId) {
            try {
                $forms = $this->frozen->describe($supplierId, $environment, $memberId)['forms'];
            } catch (\Throwable) {
                // Podání bez čitelné zmrazené věty se přeskočí; označení je
                // pomůcka, ne důkaz, a nesmí kvůli němu spadnout celý výběr.
                continue;
            }
            foreach ($forms as $form) {
                $guid = strtoupper((string) ($form['form_guid'] ?? ''));
                $employment = (string) ($form['employment_external_identifier'] ?? '');
                $errors = $counts[$guid] ?? 0;
                if ($guid === '' || $employment === '' || $errors === 0) {
                    continue;
                }
                $byEmployment[$employment] = ($byEmployment[$employment] ?? 0) + $errors;
            }
        }

        return $byEmployment;
    }

    /**
     * @param array<string,array{employee_id:int,employment_id:int,person_external_identifier:string}> $current
     * @param list<string> $selection
     */
    private function assertCompleteSelection(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
        JmhzScenario1Resolution $resolution,
        JmhzFrozenSubmissionIdentity $identity,
        array $current,
        JmhzEffectiveFormSet $set,
        array $selection,
    ): void {
        if ($resolution->excludedBlockers !== []) {
            throw new JmhzXmlException(
                'jmhz_content_correction_full_set_blocked',
                'Před zmrazením opravy vyřešte nálezy na všech vztazích v přípravě.'
                    . ' Jinak nelze ověřit soulad formulářů s pojistnou částí a souhrnem.',
            );
        }
        foreach ($set->forms as $state) {
            if ($state->state === 'accepted' && !isset($current[$state->employmentExternalIdentifier])) {
                throw new JmhzXmlException(
                    'jmhz_content_correction_accepted_form_absent',
                    "Přijatý formulář vztahu {$state->employmentExternalIdentifier} v přípravě chybí."
                        . ' Doplňte vztah do přípravy. Pokud má formulář pozbýt platnosti, použijte storno formuláře.',
                );
            }
        }
        $omitted = array_diff_key($current, array_fill_keys($selection, true));
        $changed = $this->changedAcceptedForms(
            $supplierId,
            $environment,
            $regularSubmissionId,
            $resolution,
            $identity,
            $omitted,
            $set,
        );
        foreach (array_keys($omitted) as $externalId) {
            if (($changed[$externalId] ?? null) !== false) {
                throw new JmhzXmlException(
                    'jmhz_content_correction_required_forms_missing',
                    'Pro soulad s pojistnou částí a souhrnem vyberte všechny formuláře, které se změnily,'
                        . ' chybí nebo je nelze porovnat s přijatým podáním.',
                );
            }
        }
    }

    /**
     * Které přijaté formuláře se proti přijatému podání skutečně změnily.
     *
     * Aktuální příprava se nanečisto sestaví jako oprava všech přijatých
     * formulářů (s jejich původními GUID) a vykazované údaje se porovnají
     * s údaji téhož formuláře ve zmrazeném podání, které
     * ho naposledy přijalo. Bez toho by po opravě jediné osoby účetní dostala
     * k výběru celou firmu. Porovnání je pomůcka výběru: když se nepovede,
     * vrací prázdné pole a formuláře zůstanou neoznačené.
     *
     * @param array<string,array{employee_id:int,employment_id:int,person_external_identifier:string}> $current
     * @return array<string,bool> identifikátor vztahu → změněno
     */
    private function changedAcceptedForms(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
        JmhzScenario1Resolution $resolution,
        JmhzFrozenSubmissionIdentity $identity,
        array $current,
        JmhzEffectiveFormSet $set,
    ): array {
        $forms = [];
        $formGuids = [];
        $accepted = [];
        $root = $this->externalRoots?->forSubmission($supplierId, $environment, $regularSubmissionId);
        foreach ($current as $externalId => $row) {
            $externalId = (string) $externalId;
            $state = $set->forEmployment($externalId);
            if ($state->state !== 'accepted' || $state->formGuid === null || $state->sourceSubmissionId === null) {
                continue;
            }
            if ($state->sourceSubmissionId === $regularSubmissionId
                && ($root['mode'] ?? null) === JmhzExternalCorrectionRootService::MODE_GUIDS
            ) {
                continue;
            }
            $forms[] = JmhzContentCorrectionForm::amendAccepted($row['employment_id'], $state->formGuid, true, true);
            $formGuids[$row['employment_id']] = $state->formGuid;
            $accepted[$externalId] = $state;
        }
        if ($forms === []) {
            return [];
        }
        try {
            $result = $this->validator->dryRunCorrectionPackages(
                $resolution,
                JmhzSubmissionEnvelope::createForExistingSubmission(
                    $identity->submissionGuid,
                    $formGuids,
                    $this->filledAt(),
                    self::PRODUCT_NAME,
                    EpoEnvelope::appVersion() ?? '0',
                ),
                JmhzContentCorrectionPlan::create($forms),
            );
            $now = [];
            foreach ($result['packages'] as $package) {
                $now += JmhzFrozenPayloadReader::formBodiesByGuid((string) $package['xml']);
            }
            $sources = [];
            $changed = [];
            foreach ($accepted as $externalId => $state) {
                $sources[$state->sourceSubmissionId] ??= $this->frozen->formBodies(
                    $supplierId, $environment, $state->sourceSubmissionId,
                );
                $guid = strtoupper((string) $state->formGuid);
                $before = $sources[$state->sourceSubmissionId][$guid] ?? null;
                $after = $now[$guid] ?? null;
                if ($before === null || $after === null) {
                    continue;
                }
                $changed[$externalId] = $before !== $after;
            }

            return $changed;
        } catch (JmhzXmlException) {
            return [];
        }
    }

    /**
     * Identifikátory pracovních vztahů jako ŘETĚZCE.
     *
     * ID PPV je třináctimístné číslo, takže z něj PHP v roli klíče pole udělá
     * `int` — `array_keys()` pak vrátí čísla a přísně typované rozhraní
     * efektivního stavu na nich spadne. Na vymyšleném nečíselném
     * identifikátoru se to nikdy neprojeví, na skutečném vždycky.
     *
     * @param array<array-key,mixed> $current
     * @return list<string>
     */
    private static function externalIds(array $current): array
    {
        return array_map(
            static fn (int|string $key): string => (string) $key,
            array_keys($current),
        );
    }

    /** @return array<string,array{employee_id:int,employment_id:int,person_external_identifier:string}> */
    public static function currentForms(JmhzScenario1NormalizedDocument $document): array
    {
        $forms = [];
        $people = $document->payload['people'] ?? null;
        if (!is_array($people) || !array_is_list($people)) {
            throw new JmhzXmlException('jmhz_content_correction_current_set_invalid', 'Aktuální příprava nemá úplný firemní set formulářů.');
        }
        foreach ($people as $person) {
            // Formulář je za pracovní vztah, osoba v souběhu jich má víc.
            $employments = is_array($person) ? ($person['employments'] ?? null) : null;
            if (!is_array($employments) || $employments === [] || !array_is_list($employments)) {
                throw new JmhzXmlException('jmhz_content_correction_current_set_invalid', 'Aktuální příprava nemá formulář osoby.');
            }
            $employeeId = $person['employee_id'] ?? null;
            foreach ($employments as $employment) {
                if (!is_array($employment)) {
                    throw new JmhzXmlException('jmhz_content_correction_current_set_invalid', 'Aktuální příprava nemá formulář osoby.');
                }
                $identity = is_array($employment['identity'] ?? null) ? $employment['identity'] : [];
                $employmentId = $employment['employment_id'] ?? null;
                $externalId = $identity['employment_external_identifier'] ?? null;
                $personId = $identity['person_external_identifier'] ?? null;
                if (!is_int($employeeId) || !is_int($employmentId)
                    || !is_string($externalId) || $externalId === ''
                    || !is_string($personId) || $personId === '' || isset($forms[$externalId])
                ) {
                    throw new JmhzXmlException('jmhz_content_correction_current_set_invalid', 'Aktuální příprava obsahuje nejednoznačnou identitu formuláře.');
                }
                $forms[$externalId] = [
                    'employee_id' => $employeeId,
                    'employment_id' => $employmentId,
                    'person_external_identifier' => $personId,
                ];
            }
        }
        ksort($forms, SORT_STRING);

        return $forms;
    }

    /** @param array<string,array{employee_id:int,employment_id:int,person_external_identifier:string}> $current */
    private function assertWholeCompanyControls(
        int $supplierId,
        JmhzScenario1Resolution $resolution,
        JmhzFrozenSubmissionIdentity $identity,
        array $current,
        JmhzEffectiveFormSet $set,
    ): void {
        $guids = [];
        foreach ($current as $externalId => $row) {
            $state = $set->forEmployment((string) $externalId);
            $guids[$row['employment_id']] = $state->formGuid ?? $this->guids->next();
        }
        $projection = $this->validator->dryRun(
            $resolution,
            JmhzSubmissionEnvelope::createForExistingSubmission(
                $identity->submissionGuid,
                $guids,
                $this->filledAt(),
                self::PRODUCT_NAME,
                EpoEnvelope::appVersion() ?? '0',
            ),
        );
        $document = $resolution->requireResolvedDocument();
        $report = $this->controls->forVersion($identity->specVersion)->validate(
            $projection['xml'],
            JmhzControlContext::forValidatedDocument(
                $this->localDate(),
                $document,
                $this->documents->priorSavingsMinor($supplierId, $document),
            ),
        );
        if (!$report->submittable()) {
            $findings = array_map(
                static fn (JmhzControlFinding $finding): string
                    => "kontrola {$finding->controlId} — {$finding->message}",
                [...$report->blocking(), ...$report->coverageGaps()],
            );
            throw new JmhzXmlException(
                'jmhz_content_correction_full_set_controls_failed',
                'Souhrn a PVPOJ neprošly kontrolami nad celým efektivním setem firmy: '
                    . ($findings === [] ? 'důvod neuveden' : implode('; ', $findings)),
            );
        }
    }

    /** @param array<string,mixed> $obligation */
    private function correctionObligation(
        int $supplierId,
        string $environment,
        array $obligation,
        int $regularSubmissionId,
        int $preparationId,
        string $requestHash,
        ?int $createdBy,
    ): int {
        $lastCorrectionOn = $this->deadlines->lastCorrectionOn(
            (string) $obligation['period_start'],
        );
        $rulesetId = 'jmhz-correction-10y-from-due-year-v2';
        $registered = $this->obligations->register(
            $supplierId,
            (string) $obligation['agenda_code'],
            (string) $obligation['subject_type'],
            (string) $obligation['subject_reference'],
            (string) $obligation['period_start'],
            (string) $obligation['period_end'],
            'correction',
            self::CHANNEL,
            'jmhz_preparation_snapshot',
            JmhzSubmissionBridgeService::sourceEventReference($preparationId),
            $requestHash,
            (string) $obligation['period_start'],
            $lastCorrectionOn,
            'calendar_days',
            $rulesetId,
            hash('sha256', $rulesetId),
            "jmhz25-content-correction-obligation:{$supplierId}:{$environment}:{$regularSubmissionId}:{$requestHash}",
            $createdBy,
            $createdBy,
            null,
            $environment,
        );

        return $registered['id'];
    }

    /**
     * @param array<string,mixed> $submission
     * @return array<string,mixed>
     */
    private function replayed(int $supplierId, string $environment, array $submission, string $artifactKey): array
    {
        // Rozdělená oprava má artefakt za každý balík; podání zastupuje první.
        $artifact = $this->repository->findArtifactByIdempotencyForUpdate(
            $supplierId,
            hash('sha256', $artifactKey, true),
            $environment,
        ) ?? $this->repository->findArtifactByIdempotencyForUpdate(
            $supplierId,
            hash('sha256', JmhzSubmissionBridgeService::packageArtifactKey($artifactKey, 1), true),
            $environment,
        );
        if ($artifact === null || $artifact['submission_id'] !== $submission['id'] || $artifact['part_id'] === null) {
            throw new JmhzXmlException('jmhz_submission_replay_mismatch', 'Zmrazený artefakt obsahové opravy chybí nebo neodpovídá podání.');
        }
        $rootId = $submission['corrects_submission_id'] ?? null;
        if (!is_int($rootId) || $rootId <= 0) {
            throw new JmhzXmlException('jmhz_submission_replay_mismatch', 'Obsahová oprava nemá jednoznačnou vazbu na řádné podání.');
        }
        $identity = $this->frozen->identity($supplierId, $environment, $rootId);

        return [
            'submission_id' => $submission['id'],
            'part_id' => $artifact['part_id'],
            'artifact_id' => $artifact['id'],
            'artifact_sha256' => $artifact['artifact_sha256'],
            'status' => $submission['status'],
            'row_version' => $submission['row_version'],
            'environment' => $environment,
            'created' => false,
            'submission_kind' => 'correction',
            'corrects_submission_id' => $rootId,
            'submission_guid' => $identity->submissionGuid,
            'variable_symbol' => $identity->variableSymbol,
            'month' => $identity->month,
            'year' => $identity->year,
        ];
    }

    /**
     * @param array<array-key,mixed> $values
     * @return list<string>
     */
    private static function selection(array $values): array
    {
        $selection = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new \InvalidArgumentException('Vyberte alespoň jeden pracovní vztah s platným identifikátorem.');
            }
            $selection[trim($value)] = true;
        }
        // Odstranění duplicit přes klíče pole je levné, ale u číselného ID PPV
        // vrátí `array_keys()` čísla — zpátky na řetězce, jinak se rozbije
        // přísně typované rozhraní efektivního stavu.
        $selection = self::externalIds($selection);
        sort($selection, SORT_STRING);
        if ($selection === []) {
            throw new \InvalidArgumentException('Vyberte alespoň jeden pracovní vztah k obsahové opravě.');
        }

        return $selection;
    }

    private function filledAt(): string
    {
        return PayrollSubmissionCalendar::filledAt($this->clock->now());
    }

    private function localDate(): string
    {
        return PayrollSubmissionCalendar::today($this->clock->now());
    }

    /** @return array<string,mixed> */
    private function regularRoot(
        int $supplierId,
        string $environment,
        int $regularSubmissionId,
    ): array {
        if ($supplierId <= 0 || $regularSubmissionId <= 0
            || !in_array($environment, ['test', 'production'], true)
        ) {
            throw new \InvalidArgumentException('Rozsah obsahové opravy JMHZ není platný.');
        }
        $root = $this->repository->findSubmission($supplierId, $regularSubmissionId);
        if ($root === null || $root['environment'] !== $environment
            || $root['submission_kind'] !== 'regular'
            // VREP i datová schránka jsou u JMHZ rovnocenné kanály podání
            // (ČSSZ pro ně zřídila schránku iie254d). Opravovat jde hlášení
            // odeslané kteroukoli z nich; kanál opravy se volí znovu při
            // odeslání, stejně jako u řádného.
            || !(in_array($root['channel'], self::ROOT_CHANNELS, true)
                || ($root['channel'] === 'other'
                    && $this->externalRoots?->forSubmission($supplierId, $environment, $regularSubmissionId) !== null))
        ) {
            throw new \DomainException('Řádné podání nebylo nalezeno ve stejné firmě a prostředí.');
        }
        if (!in_array($root['status'], ['accepted', 'partially_accepted'], true)) {
            throw new \DomainException(
                'Obsahovou opravu lze navázat jen na přijaté nebo částečně přijaté řádné podání.',
            );
        }

        return $root;
    }
}
