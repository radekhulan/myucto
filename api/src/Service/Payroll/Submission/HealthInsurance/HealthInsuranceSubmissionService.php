<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\HealthInsurance;

use MyInvoice\Repository\Payroll\PayrollHealthNotificationRepository;
use MyInvoice\Repository\Payroll\PayrollInstitutionAccountRepository;
use MyInvoice\Repository\Payroll\PayrollRegistrationIdentityRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Service\Pdf\PayrollHealthBulkNotificationPdfRenderer;
use MyInvoice\Service\Pdf\PayrollHealthPaymentOverviewPdfRenderer;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\InstitutionAccountType;
use MyInvoice\Service\Payroll\PayrollHistoricalPeriodService;
use MyInvoice\Service\Payroll\PayrollPredecessorObligationScope;
use MyInvoice\Service\Payroll\Security\PayrollRevealPurpose;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveField;
use MyInvoice\Service\Payroll\Submission\PayrollAgendaCorrectionPolicy;
use MyInvoice\Service\Payroll\Submission\PayrollObligationService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionCalendar;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionService;
use Psr\Clock\ClockInterface;

/**
 * Most mezi zdravotní agendou a platformou podání MZ-19.
 *
 * Čtyři rozhodnutí, na kterých vrstva stojí:
 *
 * 1. **Povinnost vzniká i tam, kde podání vzniknout nemůže.** Lhůta osmi dnů
 *    běží bez ohledu na to, jestli aplikace umí soubor odeslat. Obligace se
 *    proto zakládá vždy a inbox povinností o ní ví — druhá věc je, kdo ji
 *    splní a jak.
 * 2. **Chybějící XSD nezahazuje artefakt, zastaví ho před stavem `validated`.**
 *    Podání zůstane v `draft` s blokující výhradou ve fázi `xsd`. Účetní tak
 *    vidí soubor i důvod, proč není připravený k odeslání; kdyby se prepare
 *    celý zhroutil, nezůstalo by po něm nic a povinnost by se tvářila jako
 *    nezpracovaná.
 * 3. **Kanál se nehádá.** Portálové API bez veřejně popsané transportní
 *    obálky se nevolá. Doložený formát přílohy PPZ i HOZ lze u pojišťoven s
 *    ověřeným příjemcem připravit do obecné ISDS fronty; odeslání vždy
 *    potvrzuje uživatel a firma může výchozího příjemce překrýt.
 * 4. **Stav `ready` znamená „lze odeslat", ne „odesláno".** Přechod dál patří
 *    potvrzenému ISDS transportu; samotné zařazení do fronty stav nemění.
 * 5. **HOZ se do ISDS fronty ZAŘAZUJE, stejně jako PPZ.** Formát přílohy podle
 *    {@see HealthInsurerChannelCatalog} je pravidlo per pojišťovna, ne per
 *    agenda: `prepareBulkNotification()` proto zmrazuje OBOJÍ (XML i PDF)
 *    přesně jako `preparePaymentOverview()`, a
 *    {@see \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceIsdsSubmissionService::enqueue()}
 *    přijímá obě agendy. Dřívější zákaz vycházel z toho, že XSD anotace pro
 *    HOZ nebyla doložená o nic líp než pro PPZ — jenže transportní OBÁLKA
 *    (co je uvnitř zprávy) je oddělená otázka od formátu PŘÍLOHY (v čem se to
 *    posílá), kterou katalog řeší per pojišťovna. Co doložené NENÍ, je
 *    oficiální formulář HOZ jako AcroForm — proto
 *    {@see \MyInvoice\Service\Pdf\PayrollHealthBulkNotificationPdfRenderer}
 *    vydává vlastní čitelný dokument, ne vyplněný cizí formulář (viz její
 *    docblock).
 */
final readonly class HealthInsuranceSubmissionService
{
    /** Neměnná značka artefaktu, který jde do datové zprávy; u volby PDF i XML ji nesou oba. */
    public const ISDS_ATTACHMENT_CATALOG_VERSION_PREFIX =
        'health-isds-attachment.v1:';
    public const AGENDA_BULK_NOTIFICATION = HealthInsuranceSchemaCatalog::HOZ;
    public const AGENDA_PAYMENT_OVERVIEW = HealthInsuranceSchemaCatalog::PPZ;

    public const SOURCE_EVENT_NOTIFICATION = 'payroll_health_notification';
    public const SOURCE_EVENT_OVERVIEW = 'payroll_health_payment_overview';
    public const SOURCE_EVENT_BULK_NOTIFICATION = 'payroll_health_bulk_notification';

    private const CHANNEL = 'health_portal';
    private const SUBJECT_EMPLOYMENT = 'employment';
    private const SUBJECT_RUN = 'payroll_run';
    private const SUBJECT_EMPLOYER = 'employer';

    /**
     * Identifikátory, které jsou číslem pojištěnce zdravotní pojišťovny, v pořadí
     * přednosti. EČP mezi nimi záměrně není: je to evidenční číslo ČSSZ.
     */
    private const INSURANCE_NUMBER_TYPES = ['health_insurance_number', 'birth_number'];

    /** Strop stránky je tvrdý — z URL ho zvednout nejde. */
    public const PERIOD_MAX_LIMIT = 200;
    public const PERIOD_DEFAULT_LIMIT = 50;

    public function __construct(
        private PayrollHealthNotificationRepository $facts,
        private PayrollInstitutionAccountRepository $institutionAccounts,
        private PayrollRegistrationIdentityRepository $identities,
        private PayrollSensitiveData $sensitiveData,
        private HealthNotificationDutyResolver $resolver,
        private HealthNotificationDutyCatalog $duties,
        private HealthNotificationCodeCatalog $codes,
        private HealthNotificationDeadlinePolicy $deadlines,
        private HealthInsuranceSchemaCatalog $schemas,
        private HealthInsurerChannelCatalog $channels,
        private HealthInsuranceXmlSerializer $serializer,
        private HealthInsuranceXmlValidator $validator,
        private PayrollHealthPaymentOverviewPdfRenderer $pdfRenderer,
        private PayrollHealthBulkNotificationPdfRenderer $bulkPdfRenderer,
        private ClockInterface $clock,
        private HealthPaymentOverviewService $overviews,
        private PayrollObligationService $obligations,
        private PayrollSubmissionService $submissions,
        private PayrollSubmissionRepository $submissionRepository,
        private SubmissionRecipientRepository $recipients,
        private PayrollHistoricalPeriodService $historicalPeriods,
        private HealthBulkNotificationHistory $bulkHistory,
    ) {}

    /**
     * Co aplikace u zdravotních pojišťoven umí a co ne, i s důvody. Slouží
     * obrazovce, aby nemusela odvozovat schopnosti z chybových hlášek.
     *
     * @return array<string,mixed>
     */
    public function capability(int $supplierId): array
    {
        $documents = [];
        foreach ($this->schemas->documentTypes() as $documentType) {
            $manifest = $this->schemas->manifestFor($documentType);
            $documents[$documentType] = [
                'xsd_version' => $manifest['xsd_version'],
                'namespace' => $manifest['namespace'],
                'root' => $manifest['root'],
                'schema_pinned' => $manifest['available'],
                'schema_sha256' => $manifest['sha256'],
                'schema_url' => $manifest['url'],
            ];
        }
        $channels = [];
        foreach ($this->channels->channels() as $code => $channel) {
            $channels[$code] = $this->channelSettings(
                $supplierId,
                (string) $code,
            );
        }

        return [
            'schema_reference' => 'payroll-health-submission-capability.v1',
            'shared_data_message_since' => '2026-01-01',
            'documents' => $documents,
            'channels' => $channels,
            'automated_dispatch' => [
                'supported' => false,
                'reason_code' =>
                    HealthInsurerChannelCatalog::REASON_PORTAL_DISPATCH_UNAVAILABLE,
            ],
            'isds_dispatch' => [
                'supported' => true,
                'requires_user_confirmation' => true,
                'automatic_inbox' => false,
            ],
            'change_codes' => [
                'total' => count($this->codes->codes()),
                'narrowing_effective_from' =>
                    HealthNotificationDutyCatalog::NARROWING_EFFECTIVE_FROM,
                // Mapování je doložené anotací připnutého XSD, ale jen tam,
                // kde schéma určuje jediný kód; zbytek zůstává fail-closed.
                // Přestup kód určuje až směrem (odhláška „O" u dosavadní,
                // přihláška „P" u nové pojišťovny), a ten povinnost nese vždy.
                'mapping_from_duty_documented' => array_values(array_filter(
                    array_map(
                        fn (HealthNotificationDutyKind $kind): ?string =>
                            $this->codes->isCodeMappingDocumented($kind)
                            || $kind === HealthNotificationDutyKind::InsurerChange
                                ? $kind->value
                                : null,
                        HealthNotificationDutyKind::cases(),
                    ),
                )),
            ],
            'duties' => array_map(
                static fn (HealthNotificationDutyRule $rule): array =>
                    $rule->toArray(),
                $this->duties->rules(),
            ),
            'verification_reference' =>
                HealthNotificationDutyCatalog::VERIFICATION_REFERENCE,
        ];
    }

    /**
     * Uloží, v jakém formátu firma posílá podání pojišťovně datovou schránkou.
     * Platí pro nově připravená podání; výchozí volba odchylku smaže, aby firma
     * dál sledovala výchozí formát katalogu. Volbu, která začne platit až
     * v budoucnu, lze uložit předem, do té doby se podání řídí dnešním pravidlem.
     *
     * @return array{channel:array<string,mixed>,previous:string}
     */
    public function saveIsdsAttachmentFormat(int $supplierId, string $insurerCode, string $format, ?int $userId): array
    {
        $current = $this->channelSettings($supplierId, $insurerCode);
        $choice = $current['isds_attachment_choice'] ?? [
            'format' => $current['isds_attachment_format'],
            'default' => $current['isds_attachment_default'],
            'options' => $current['isds_attachment_options'],
        ];
        if (!in_array($format, $choice['options'], true)) {
            throw new HealthNotificationException(
                'zp_isds_attachment_option_unavailable',
                'Tento formát přílohy pojišťovna pro datovou schránku nepřipouští. Vyberte některý z nabízených.',
            );
        }
        $this->facts->saveIsdsAttachmentFormat(
            $supplierId,
            $insurerCode,
            $format === $choice['default'] ? null : $format,
            $userId,
        );

        return ['channel' => $this->channelSettings($supplierId, $insurerCode), 'previous' => $choice['format']];
    }

    /**
     * Povinnosti plynoucí z jednoho pracovního vztahu ke dni skutečnosti.
     *
     * @return list<array<string,mixed>>
     */
    public function duties(
        int $supplierId,
        int $employmentId,
        string $onDate,
    ): array {
        $duties = $this->resolver->resolve(
            $this->requireFacts($supplierId, $employmentId, $onDate),
        );

        return array_map(
            static fn (HealthNotificationDuty $duty): array => $duty->toArray(),
            $duties,
        );
    }

    /**
     * Přehled oznamovacích povinností za mzdové období.
     *
     * Filtruje i stránkuje SERVER. Filtrovat na klientovi a stránkovat na
     * serveru by znamenalo, že `total` popisuje jiný seznam, než uživatel
     * vidí — a že se filtr uplatní jen na právě načtenou stránku.
     *
     * `total` proto popisuje FILTROVANÝ seznam (ten se stránkuje), zatímco
     * `summary` popisuje CELÉ OBDOBÍ bez ohledu na filtr. Nejsou to dvě
     * odpovědi na tutéž otázku: kdyby souhrn respektoval filtr, dal by se
     * zúžením filtru schovat propadlý termín. UI to musí popsat, ne smíchat.
     *
     * @param array{
     *   insurer_code?:?string,kind?:?string,employment_id?:?int,employee_id?:?int,reported?:?bool,
     *   undocumented_code_only?:?bool
     * } $filters
     * @return array{
     *   period:string,items:list<array<string,mixed>>,total:int,
     *   limit:int,offset:int,summary:array<string,int>,
     *   unresolved_employments:list<array{employment_id:int,full_name:string,employment_code:string,relation_type:string,reason_code:string,reason:string}>
     * }
     */
    public function dutiesForPeriod(
        int $supplierId,
        string $environment,
        string $period,
        array $filters = [],
        int $limit = self::PERIOD_DEFAULT_LIMIT,
        int $offset = 0,
    ): array {
        $set = $this->periodDutySet($supplierId, $period);
        $limit = max(1, min(self::PERIOD_MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $startPeriod = $this->historicalPeriods->startPeriod($supplierId);
        $all = [];
        $dutiesById = [];
        $registrationsById = [];
        foreach ($set['duties'] as $entry) {
            $duty = $entry['duty'];
            $all[] = $this->periodItem(
                $supplierId,
                $duty,
                $entry['full_name'],
            ) + [
                'employment_code' => $entry['employment_code'],
                'relation_type' => $entry['relation_type'],
                // Událost před prvním mzdovým obdobím v MyÚčtu oznamoval
                // předchozí program; není po lhůtě a nic se k ní nepodává.
                'handled_by_predecessor' => PayrollPredecessorObligationScope::eventHandledByPredecessor(
                    $startPeriod,
                    $duty->occurredOn,
                ),
            ];
            if ($duty->reportedByEmployer && $duty->deadline !== null) {
                $dutyId = $duty->sourceEventReference();
                $dutiesById[$dutyId] = $duty;
                $registrationsById[$dutyId] = $this->registrationRowsForDuty(
                    $supplierId,
                    $environment,
                    $duty,
                    null,
                );
            }
        }

        $obligationStates = $this->submissionRepository
            ->obligationStatesBySourceReferences(
                $supplierId,
                $environment,
                self::AGENDA_BULK_NOTIFICATION,
                self::SOURCE_EVENT_NOTIFICATION,
                array_column($all, 'id'),
            );
        foreach ($all as &$item) {
            $state = $obligationStates[$item['id']] ?? null;
            $item['obligation_id'] = $state !== null
                && isset(
                    $dutiesById[$item['id']],
                    $registrationsById[$item['id']],
                )
                && $this->storedStateMatches(
                    $state,
                    $registrationsById[$item['id']],
                    $dutiesById[$item['id']],
                )
                    ? $state['id']
                    : null;
        }
        unset($item);
        $this->decorateBulkNotificationStates($supplierId, $environment, $period, $all, $dutiesById);

        // Souhrn se počítá nad CELÝM obdobím, ne nad filtrem ani nad stránkou —
        // stejně jako u inboxu podání. „Kolik je po lhůtě" nesmí záviset na
        // tom, jaký filtr má účetní zrovna zapnutý; kdyby závisel, dal by se
        // zúžením filtru schovat propadlý termín. `total` v odpovědi naopak
        // popisuje filtrovaný seznam, protože ten stránkuje.
        $summary = [
            'total' => count($all),
            'reported_by_employer' => 0,
            'reported_by_insured' => 0,
            'code_documented' => 0,
            'code_undocumented' => 0,
            'overdue' => 0,
            'handled_by_predecessor' => 0,
        ];
        $today = $this->today();
        foreach ($all as $item) {
            $summary[$item['reported_by_employer']
                ? 'reported_by_employer'
                : 'reported_by_insured']++;
            $summary[$item['change_code']['documented']
                ? 'code_documented'
                : 'code_undocumented']++;
            if ($item['handled_by_predecessor']) {
                $summary['handled_by_predecessor']++;
                continue;
            }
            $dueOn = $item['deadline']['due_on'] ?? null;
            if (is_string($dueOn) && $dueOn < $today) {
                $summary['overdue']++;
            }
        }

        $filtered = array_values(array_filter(
            $all,
            fn (array $item): bool => $this->matchesFilters($item, $filters),
        ));
        usort(
            $filtered,
            static fn (array $a, array $b): int =>
                [$a['occurred_on'], $a['full_name'], $a['kind']]
                <=> [$b['occurred_on'], $b['full_name'], $b['kind']],
        );

        return [
            'period' => $period,
            'environment' => $environment,
            'items' => array_slice($filtered, $offset, $limit),
            'total' => count($filtered),
            'limit' => $limit,
            'offset' => $offset,
            'summary' => $summary,
            'unresolved_employments' => $set['unresolved'],
        ];
    }

    /**
     * Zaeviduje povinnosti, které na zaměstnavatele skutečně dopadají.
     * Povinnost, kterou od 1. 1. 2026 hlásí sám pojištěnec, se do registru
     * NEZAKLÁDÁ — připomínat termín, který zaměstnavatel nemá, je šum.
     *
     * @return list<array<string,mixed>>
     */
    public function registerObligations(
        int $supplierId,
        string $environment,
        int $employmentId,
        string $onDate,
        ?int $createdBy = null,
    ): array {
        return $this->submissionRepository->transaction(function () use (
            $supplierId,
            $environment,
            $employmentId,
            $onDate,
            $createdBy,
        ): array {
            if (!$this->submissionRepository->lockSupplier($supplierId)) {
                throw new HealthNotificationException(
                    'zp_supplier_not_found',
                    'Firma pro evidenci povinností nebyla nalezena.',
                );
            }
            $duties = $this->resolver->resolve(
                $this->requireFacts($supplierId, $employmentId, $onDate),
            );
            $candidates = [];
            foreach ($duties as $duty) {
                if ($duty->reportedByEmployer && $duty->deadline !== null) {
                    $candidates[$duty->sourceEventReference()] = $duty;
                }
            }
            $persisted = $this->persistDuties(
                $supplierId,
                $environment,
                $candidates,
                $createdBy,
            );
            $registered = [];
            foreach ($duties as $duty) {
                $dutyId = $duty->sourceEventReference();
                $record = $persisted[$dutyId] ?? null;
                $registered[] = [
                    'duty_id' => $dutyId,
                    'duty' => $duty->toArray(),
                    'obligation_id' => $record['obligation_id'] ?? null,
                    'created' => $record['created'] ?? false,
                    'skipped_reason_code' => $record === null
                        ? 'zp_duty_not_reported_by_employer'
                        : null,
                ];
            }

            return $registered;
        });
    }

    /** @return array{items:list<array<string,mixed>>,total:int,created:int} */
    public function registerPeriodObligations(
        int $supplierId,
        string $environment,
        string $period,
        ?int $createdBy = null,
    ): array {
        return $this->submissionRepository->transaction(function () use (
            $supplierId,
            $environment,
            $period,
            $createdBy,
        ): array {
            if (!$this->submissionRepository->lockSupplier($supplierId)) {
                throw new HealthNotificationException(
                    'zp_supplier_not_found',
                    'Firma pro evidenci povinností nebyla nalezena.',
                );
            }
            $set = $this->periodDutySet($supplierId, $period);
            if ($set['unresolved'] !== []) {
                throw new HealthNotificationException(
                    'zp_period_contains_unresolved_employments',
                    sprintf(
                        'Povinnosti nelze synchronizovat: u %d pracovních vztahů chybí údaje potřebné k určení zdravotní pojišťovny.',
                        count($set['unresolved']),
                    ),
                );
            }

            $startPeriod = $this->historicalPeriods->startPeriod($supplierId);
            $candidates = [];
            foreach ($set['duties'] as $entry) {
                $duty = $entry['duty'];
                if (PayrollPredecessorObligationScope::eventHandledByPredecessor($startPeriod, $duty->occurredOn)) {
                    continue;
                }
                if ($duty->reportedByEmployer && $duty->deadline !== null) {
                    $candidates[$duty->sourceEventReference()] = $duty;
                }
            }
            $registered = $this->persistDuties(
                $supplierId,
                $environment,
                $candidates,
                $createdBy,
            );

            $items = [];
            foreach (array_keys($candidates) as $dutyId) {
                if (isset($registered[$dutyId])) {
                    $items[] = $registered[$dutyId];
                }
            }

            return [
                'items' => $items,
                'total' => count($items),
                'created' => count(array_filter(
                    $items,
                    static fn (array $item): bool => $item['created'],
                )),
            ];
        });
    }

    /**
     * Sestaví přímo uživatelsky předatelný artefakt podle doloženého formátu
     * konkrétní pojišťovny. Interní JSON přehled se touto cestou nikdy nevydává.
     * U odeslaného přehledu vrací uložený artefakt, který pojišťovna dostala.
     *
     * @return array{bytes:string,mime_type:string,filename:string,sha256:string,format:string}
     */
    public function paymentOverviewDownload(
        int $supplierId,
        int $revisionId,
        string $insurerCode,
    ): array {
        $filed = $this->submissionRepository->liveSubmissionForSourceEvent(
            $supplierId,
            'production',
            self::AGENDA_PAYMENT_OVERVIEW,
            self::SOURCE_EVENT_OVERVIEW,
            self::paymentOverviewReference($revisionId, $insurerCode),
        );
        if ($filed !== null && $filed['filed']) {
            return $this->filedPaymentOverview($supplierId, $insurerCode, $filed);
        }
        $preparedOn = $this->today();
        $source = $this->paymentOverviewSource(
            $supplierId,
            $revisionId,
            $insurerCode,
            $preparedOn,
        );
        $format = HealthInsurerIsdsAttachmentFormat::from((string) $source['channel']['isds_attachment_format']);
        if ($format === HealthInsurerIsdsAttachmentFormat::Xml) {
            $bytes = $this->serializer->serializePaymentOverview(
                $source['payload'],
                $source['document_type'],
            );
            $this->validator->validatePaymentOverview(
                $source['payload'],
                $bytes,
                $source['document_type'],
            );
            $mimeType = 'application/xml';
            $extension = 'xml';
        } elseif ($format->hasPdf()) {
            $bytes = $this->pdfRenderer->renderPayload(
                $source['payload'],
                is_string($source['channel']['insurer_name'] ?? null)
                    ? $source['channel']['insurer_name']
                    : null,
                $preparedOn,
            );
            $mimeType = 'application/pdf';
            $extension = 'pdf';
        } else {
            throw new HealthNotificationException(
                'zp_isds_attachment_undocumented',
                'Pro tuto zdravotní pojišťovnu není k dnešnímu dni doložený formát předatelného přehledu.',
            );
        }

        return [
            'bytes' => $bytes,
            'mime_type' => $mimeType,
            'filename' => sprintf(
                'zp-prehled-%s-%s-revize-%d.%s',
                $source['overview']->period,
                $insurerCode,
                $source['overview']->revisionNo,
                $extension,
            ),
            'sha256' => hash('sha256', $bytes),
            'format' => $format->value,
        ];
    }

    /**
     * Zmrazí přehled o platbě pojistného do odesílatelné podoby. Neodesílá.
     *
     * @return array<string,mixed>
     */
    public function preparePaymentOverview(
        int $supplierId,
        string $environment,
        int $revisionId,
        string $insurerCode,
        ?int $createdBy = null,
    ): array {
        $preparedOn = $this->today();
        $documents = $this->paymentOverviewDocuments(
            $supplierId,
            $revisionId,
            $insurerCode,
            $preparedOn,
        );
        $overview = $documents['overview'];
        $payload = $documents['payload'];
        $documentType = $documents['document_type'];
        $xsdVersion = $this->schemas->manifestFor($documentType)['xsd_version'];
        $xml = $documents['xml'];
        $pdf = $documents['pdf'];
        $channel = $documents['channel'];
        $isdsAttachmentFormat = HealthInsurerIsdsAttachmentFormat::tryFrom(
            (string) ($channel['isds_attachment_format'] ?? ''),
        );
        if ($isdsAttachmentFormat === null
            || $isdsAttachmentFormat === HealthInsurerIsdsAttachmentFormat::None
        ) {
            throw new HealthNotificationException(
                'zp_isds_attachment_undocumented',
                'Pro tuto zdravotní pojišťovnu není k dnešnímu dni doložený formát přílohy datové zprávy.',
            );
        }
        $regularDocuments = null;
        if ($overview->revisionKind === 'correction') {
            $regularPayload = $this->payload(
                $supplierId,
                $overview,
                'regular',
            );
            $regularDocuments = [
                'payload' => $regularPayload,
                'xml' => $this->serializer->serializePaymentOverview(
                    $regularPayload,
                    $documentType,
                ),
                'pdf' => $this->pdfRenderer->renderPayload(
                    $regularPayload,
                    is_string($channel['insurer_name'] ?? null)
                        ? $channel['insurer_name']
                        : null,
                    $preparedOn,
                ),
            ];
        }
        $window = $this->deadlines->forPaymentOverview($overview->period);
        // Opravný přehled má vlastní lhůtu: 8 dnů ode dne zjištění chyby
        // (§ 25 odst. 4 z. 592/1992 Sb.), ne 20. den po mzdovém období —
        // ten bývá u opravy dávno pryč. Použije se jen tehdy, když podání
        // opravdu skončí jako opravné (bez předchůdce jde o řádný přehled).
        $correctiveWindow = $overview->revisionKind === 'correction'
            && $overview->correctionDiscoveredOn !== null
            ? $this->deadlines->forCorrectivePaymentOverview(
                $overview->correctionDiscoveredOn,
            )
            : null;
        $submissionKind = $overview->revisionKind;
        $subjectReference =
            'payroll_run:' . $overview->runId . ':' . $insurerCode;
        $sourceEventReference =
            self::paymentOverviewReference($overview->revisionId, $insurerCode);
        $periodStart = $overview->period . '-01';
        $periodEnd = $window->earliestSubmissionOn;

        return $this->submissionRepository->transaction(function () use (
            $supplierId,
            $environment,
            $insurerCode,
            $overview,
            $payload,
            $xml,
            $pdf,
            $documentType,
            $xsdVersion,
            $window,
            $correctiveWindow,
            $submissionKind,
            $subjectReference,
            $sourceEventReference,
            $periodStart,
            $periodEnd,
            $channel,
            $isdsAttachmentFormat,
            $regularDocuments,
            $createdBy,
        ): array {
            if (!$this->submissionRepository->lockSupplier($supplierId)) {
                throw new HealthNotificationException(
                    'zp_supplier_missing',
                    'Firma přehledu o platbě nebyla nalezena.',
                );
            }
            $correctsSubmissionId = null;
            if ($submissionKind === 'correction') {
                $existingSource = $this->submissionRepository
                    ->submissionForSourceEventForUpdate(
                        $supplierId,
                        $environment,
                        self::AGENDA_PAYMENT_OVERVIEW,
                        self::SOURCE_EVENT_OVERVIEW,
                        $sourceEventReference,
                    );
                if ($existingSource !== null) {
                    if ($existingSource['submission_kind'] === 'regular'
                        && $existingSource['corrects_submission_id'] === null
                    ) {
                        $submissionKind = 'regular';
                    } elseif ($existingSource['submission_kind'] === 'correction'
                        && $existingSource['corrects_submission_id'] !== null
                    ) {
                        $correctsSubmissionId =
                            $existingSource['corrects_submission_id'];
                    } else {
                        throw new HealthNotificationException(
                            'zp_correction_source_conflict',
                            'Zdroj opravného přehledu už patří jinému druhu podání.',
                        );
                    }
                } else {
                    $predecessor = $this->submissionRepository
                        ->latestSubmissionForScopeForUpdate(
                            $supplierId,
                            $environment,
                            self::AGENDA_PAYMENT_OVERVIEW,
                            self::SUBJECT_RUN,
                            $subjectReference,
                            $periodStart,
                            $periodEnd,
                            PayrollAgendaCorrectionPolicy::correctableStatuses(
                                self::AGENDA_PAYMENT_OVERVIEW,
                            ),
                    );
                    if ($predecessor === null) {
                        $submissionKind = 'regular';
                    } else {
                        $correctsSubmissionId = $predecessor['id'];
                    }
                }
            }
            if ($submissionKind === 'regular'
                && $overview->revisionKind === 'correction'
            ) {
                if ($regularDocuments === null) {
                    throw new \LogicException(
                        'Chybí řádná varianta přehledu z opravné mzdové revize.',
                    );
                }
                $payload = $regularDocuments['payload'];
                $xml = $regularDocuments['xml'];
                $pdf = $regularDocuments['pdf'];
            }
            if ($submissionKind === 'correction' && $correctiveWindow !== null) {
                $window = $correctiveWindow;
            }
            $sourceHash = hash('sha256', CanonicalJson::encode([
                'schema_reference' =>
                    'payroll-health-payment-overview-submission.v5',
                'revision_id' => $overview->revisionId,
                'revision_kind' => $submissionKind,
                'corrects_submission_id' => $correctsSubmissionId,
                'insurer_code' => $insurerCode,
                'statutory_result_hash' => $overview->statutoryResultHash,
                'xml_sha256' => hash('sha256', $xml),
                'pdf_template_reference' =>
                    $this->pdfRenderer->templateReference($insurerCode),
                'isds_attachment_rules' => $channel['isds_attachment_rules'],
                'isds_attachment_format' => $isdsAttachmentFormat->value,
            ]));
            $stored = $this->submissionRepository->liveSubmissionForSourceEvent(
                $supplierId,
                $environment,
                self::AGENDA_PAYMENT_OVERVIEW,
                self::SOURCE_EVENT_OVERVIEW,
                $sourceEventReference,
                $submissionKind,
            );
            if ($stored !== null) {
                // Pojišťovna má dostat přehled za tutéž revizi jednou, i když se
                // mezitím změnil formát přílohy. Nahradit jde jen příprava, která
                // nikam neodešla a nečeká ve frontě datové schránky.
                if ($stored['filed']
                    || hash_equals($stored['source_snapshot_hash'], $sourceHash)
                    || $this->submissionRepository->hasActiveIsdsOutbox(
                        $supplierId,
                        $environment,
                        $stored['id'],
                        forUpdate: true,
                        includeIsdsEvidence: true,
                    )
                ) {
                    return $this->storedPaymentOverview(
                        $supplierId,
                        $environment,
                        $overview->revisionId,
                        $overview->period,
                        $insurerCode,
                        $stored,
                        $window,
                    );
                }
                $this->submissions->transition(
                    $supplierId,
                    $stored['id'],
                    $stored['row_version'],
                    'cancelled_in_time',
                );
            }
            $withdrawnId = $this->submissionRepository->lastWithdrawnSubmissionId(
                $supplierId,
                $environment,
                self::AGENDA_PAYMENT_OVERVIEW,
                $subjectReference,
                $sourceEventReference,
                $periodStart,
                $submissionKind,
            );
            $attemptKey = $sourceHash . ($withdrawnId === null ? '' : ":after:{$withdrawnId}");
            $obligation = $this->obligations->register(
                $supplierId,
                self::AGENDA_PAYMENT_OVERVIEW,
                self::SUBJECT_RUN,
                $subjectReference,
                $periodStart,
                $periodEnd,
                $submissionKind,
                self::CHANNEL,
                self::SOURCE_EVENT_OVERVIEW,
                $sourceEventReference,
                $sourceHash,
                $window->earliestSubmissionOn,
                $window->dueOn,
                $window->calendarBasis,
                $window->rulesetId,
                $window->rulesetHash,
                'health-overview-obligation:' . $environment . ':' . $attemptKey,
                null,
                $createdBy,
                null,
                $environment,
            );
            $keys = $this->idempotencyKeys($environment, $attemptKey);
            $submission = $this->submissions->prepare(
                $supplierId,
                $obligation['id'],
                $submissionKind,
                self::CHANNEL,
                $sourceHash,
                $keys['submission'],
                // Revize se jako zdroj NEVÁŽE: platforma na ní trvá jen tehdy,
                // když je otisk podání shodný s otiskem výsledku revize. Otisk
                // přehledu ale váže XML a zdravotní výsledek, ne celý běh —
                // provázat je by znamenalo tvrdit shodu, která neplatí.
                null,
                $correctsSubmissionId,
                $createdBy,
                $environment,
            );
            if (!$submission['created']) {
                return $this->storedPaymentOverview(
                    $supplierId,
                    $environment,
                    $overview->revisionId,
                    $overview->period,
                    $insurerCode,
                    [
                        'id' => (int) $submission['id'],
                        'status' => (string) $submission['status'],
                        'row_version' => (int) $submission['row_version'],
                        'submitted_at' => null,
                        'obligation_id' => $obligation['id'],
                    ],
                    $window,
                );
            }
            $part = $this->submissions->addPart(
                $supplierId,
                (int) $submission['id'],
                (int) $submission['row_version'],
                'ppz:' . $overview->revisionId . ':' . $insurerCode,
                self::AGENDA_PAYMENT_OVERVIEW,
                'payroll_run:' . $overview->runId . ':' . $insurerCode,
                'payroll_revision',
                'payroll_health_payment_overview:' . $overview->revisionId
                    . ':' . $insurerCode,
                $sourceHash,
            );
            $xmlArtifact = $this->submissions->storeArtifact(
                $supplierId,
                (int) $submission['id'],
                (int) $part['submission_row_version'],
                (int) $part['id'],
                'outbound_xml',
                'outbound',
                'application/xml',
                $xml,
                $xsdVersion,
                $isdsAttachmentFormat->hasXml()
                    ? self::isdsAttachmentCatalogVersion(HealthInsurerIsdsAttachmentFormat::Xml)
                    : null,
                self::CHANNEL,
                $keys['xml_artifact'],
                $createdBy,
            );
            if (!hash_equals(
                hash('sha256', $xml),
                (string) $xmlArtifact['artifact_sha256'],
            )) {
                throw new HealthNotificationException(
                    'zp_artifact_mismatch',
                    'Otisk uloženého souboru neodpovídá uložené datové větě.',
                );
            }

            $pdfArtifact = $this->submissions->storeArtifact(
                $supplierId,
                (int) $submission['id'],
                (int) $xmlArtifact['submission_row_version'],
                (int) $part['id'],
                'outbound_pdf',
                'outbound',
                'application/pdf',
                $pdf,
                null,
                $isdsAttachmentFormat->hasPdf()
                    ? self::isdsAttachmentCatalogVersion(HealthInsurerIsdsAttachmentFormat::TextPdf)
                    : null,
                self::CHANNEL,
                $keys['pdf_artifact'],
                $createdBy,
            );
            if (!hash_equals(
                hash('sha256', $pdf),
                (string) $pdfArtifact['artifact_sha256'],
            )) {
                throw new HealthNotificationException(
                    'zp_pdf_artifact_mismatch',
                    'Otisk uloženého PDF neodpovídá uloženému přehledu.',
                );
            }

            $rowVersion = (int) $pdfArtifact['submission_row_version'];
            $status = (string) $submission['status'];
            $validated = false;
            try {
                $this->validator->validatePaymentOverview($payload, $xml, $documentType);
                $validated = true;
            } catch (HealthNotificationException $e) {
                // Bez připnutého XSD se podání nesmí označit za ověřené.
                // Artefakt ale zůstává uložený i s výhradou, aby bylo vidět,
                // co se vyrobilo a proč to není připravené k odeslání.
                $issue = $this->submissions->recordIssue(
                    $supplierId,
                    (int) $submission['id'],
                    $rowVersion,
                    (int) $part['id'],
                    'blocker',
                    'xsd',
                    $e->errorCode,
                    'payroll_revision',
                    (string) $overview->revisionId,
                    ['message' => $e->getMessage()],
                    $createdBy,
                );
                $rowVersion = (int) $issue['submission_row_version'];
            }
            if ($validated) {
                $transition = $this->submissions->transition(
                    $supplierId,
                    (int) $submission['id'],
                    $rowVersion,
                    'validated',
                );
                $ready = $this->submissions->transition(
                    $supplierId,
                    (int) $submission['id'],
                    (int) $transition['row_version'],
                    'ready',
                );
                $rowVersion = (int) $ready['row_version'];
                $status = (string) $ready['status'];
            }

            return [
                'submission_id' => (int) $submission['id'],
                'obligation_id' => $obligation['id'],
                'part_id' => (int) $part['id'],
                'artifact_id' => (int) $xmlArtifact['id'],
                'pdf_artifact_id' => (int) $pdfArtifact['id'],
                'status' => $status,
                'row_version' => $rowVersion,
                'insurer_code' => $insurerCode,
                'period' => $overview->period,
                'agenda_code' => self::AGENDA_PAYMENT_OVERVIEW,
                'supplier_id' => $supplierId,
                'environment' => $environment,
                'revision_id' => $overview->revisionId,
                'artifact_sha256' => (string) $xmlArtifact['artifact_sha256'],
                'pdf_artifact_sha256' =>
                    (string) $pdfArtifact['artifact_sha256'],
                'attachment_format' => $isdsAttachmentFormat->value,
                'created' => true,
                'deadline' => $window->toArray(),
                'schema_validated' => $validated,
                'dispatch' => $this->dispatchDescription(
                    $supplierId,
                    $insurerCode,
                ),
            ];
        });
    }

    /**
     * Nová XML pojišťoven vyžadují ulici. Odchází-li jen PDF, nesmí na ní podání
     * firmy se sídlem v obci bez ulic uvíznout: archivní XML zůstane ve společné
     * struktuře, která prázdnou ulici připouští.
     *
     * @param array<string,mixed> $channel
     */
    private static function hasNoStreetForPdf(array $channel, string $street): bool
    {
        return $channel['isds_attachment_format'] === HealthInsurerIsdsAttachmentFormat::TextPdf->value
            && trim($street) === '';
    }

    private static function paymentOverviewReference(int $revisionId, string $insurerCode): string
    {
        return 'payroll_health_payment_overview:' . $revisionId . ':' . $insurerCode;
    }

    /**
     * @param array{id:int,status:string,row_version:int,submitted_at:?string,obligation_id:int,...} $stored
     * @return array<string,mixed>
     */
    private function storedPaymentOverview(
        int $supplierId,
        string $environment,
        int $revisionId,
        string $period,
        string $insurerCode,
        array $stored,
        HealthNotificationDeadlineWindow $window,
    ): array {
        $artifacts = $this->storedPaymentOverviewArtifacts($supplierId, $environment, $insurerCode, $stored);

        return [
            'submission_id' => $stored['id'],
            'obligation_id' => $stored['obligation_id'],
            'artifact_id' => (int) $artifacts['xml']['id'],
            'pdf_artifact_id' => (int) $artifacts['pdf']['id'],
            'status' => $stored['status'],
            'row_version' => $stored['row_version'],
            'insurer_code' => $insurerCode,
            'period' => $period,
            'agenda_code' => self::AGENDA_PAYMENT_OVERVIEW,
            'supplier_id' => $supplierId,
            'environment' => $environment,
            'revision_id' => $revisionId,
            'artifact_sha256' => (string) $artifacts['xml']['artifact_sha256'],
            'pdf_artifact_sha256' => (string) $artifacts['pdf']['artifact_sha256'],
            'attachment_format' => $artifacts['format']->value,
            'created' => false,
            'deadline' => $window->toArray(),
            'schema_validated' => $this->isSchemaValidatedStatus($stored['status']),
            'dispatch' => $this->dispatchDescription($supplierId, $insurerCode),
        ];
    }

    /**
     * @param array{id:int,submitted_at:?string,...} $stored
     * @return array{xml:array<string,mixed>,pdf:array<string,mixed>,format:HealthInsurerIsdsAttachmentFormat}
     */
    private function storedPaymentOverviewArtifacts(
        int $supplierId,
        string $environment,
        string $insurerCode,
        array $stored,
    ): array {
        $xmlId = $this->submissionRepository->findOutboundXmlArtifactId($supplierId, $environment, $stored['id']);
        $pdfId = $this->submissionRepository->findOutboundPdfArtifactId($supplierId, $environment, $stored['id']);
        $xml = $xmlId === null ? null : $this->submissionRepository->findArtifact($supplierId, $xmlId);
        $pdf = $pdfId === null ? null : $this->submissionRepository->findArtifact($supplierId, $pdfId);
        if ($xml === null || $pdf === null) {
            throw new HealthNotificationException(
                'zp_submission_artifact_missing',
                'Dříve připravené podání nemá oba uložené podklady.',
            );
        }
        // Podání z doby před zmrazováním formátu značku nemá, rozhoduje den odeslání.
        $format = HealthInsurerIsdsAttachmentFormat::fromParts(
            $pdf['catalog_version'] === self::isdsAttachmentCatalogVersion(HealthInsurerIsdsAttachmentFormat::TextPdf),
            $xml['catalog_version'] === self::isdsAttachmentCatalogVersion(HealthInsurerIsdsAttachmentFormat::Xml),
        );
        if ($format === HealthInsurerIsdsAttachmentFormat::None) {
            $format = $this->channels->forInsurer($insurerCode)->isdsAttachmentFormatOn(
                PayrollSubmissionCalendar::dayOfUtc($stored['submitted_at']) ?? $this->today(),
            );
        }

        return ['xml' => $xml, 'pdf' => $pdf, 'format' => $format];
    }

    /**
     * @param array{id:int,submitted_at:?string,...} $stored
     * @return array{bytes:string,mime_type:string,filename:string,sha256:string,format:string}
     */
    private function filedPaymentOverview(int $supplierId, string $insurerCode, array $stored): array
    {
        $artifacts = $this->storedPaymentOverviewArtifacts($supplierId, 'production', $insurerCode, $stored);
        $artifact = $artifacts['format']->hasPdf()
            ? $artifacts['pdf']
            : $artifacts['xml'];
        $id = (int) $artifact['id'];

        return [
            'bytes' => $this->submissions->artifactBytes($supplierId, $id),
            'mime_type' => (string) $artifact['mime_type'],
            'filename' => $this->submissions->artifactFilename($supplierId, $id)
                ?? 'zp-prehled-' . $insurerCode . '-' . $id
                    . ($artifact['mime_type'] === 'application/pdf' ? '.pdf' : '.xml'),
            'sha256' => (string) $artifact['artifact_sha256'],
            'format' => $artifacts['format']->value,
        ];
    }

    /**
     * Přímo uživatelsky předatelný artefakt HOZ za JEDNU pojišťovnu a JEDNO
     * mzdové období. Sestavuje se vždy nanovo ze zdroje, stejně jako
     * {@see self::paymentOverviewDownload()} — schválně se nečte z uloženého
     * artefaktu, aby stažení fungovalo i bez toho, že bylo podání dřív
     * `prepare`nuté.
     *
     * @return array{bytes:string,mime_type:string,filename:string,sha256:string}
     */
    public function bulkNotificationDownload(
        int $supplierId,
        string $period,
        string $insurerCode,
        ?array $dutyIds = null,
        string $environment = 'production',
    ): array {
        $payload = $this->bulkNotificationBundle(
            $supplierId,
            $period,
            $insurerCode,
            $dutyIds,
        )['payload'];
        if ($dutyIds !== null) {
            $delivered = $this->deliveredBulkNotificationLines($supplierId, $environment, 'health_bulk_notification:' . $period . ':' . $insurerCode);
            $this->assertSelectedNotSent($payload, $delivered);
            $payload = HealthBulkNotificationCorrectionGuard::apply($delivered, $payload, false);
        }
        $documentType = HealthInsuranceSchemaCatalog::bulkNotificationType($insurerCode, $this->today());
        $bytes = $this->serializer->serializeBulkNotification($payload, $documentType);
        $this->validator->validateBulkNotification($payload, $bytes, $documentType);

        return [
            'bytes' => $bytes,
            'mime_type' => 'application/xml',
            'filename' => sprintf(
                'zp-hoz-%s-%s.xml',
                $period,
                $insurerCode,
            ),
            'sha256' => hash('sha256', $bytes),
        ];
    }

    /**
     * Zmrazí hromadné oznámení HOZ do odesílatelné podoby.
     *
     * Vyrábí a zmrazí OBOJÍ, XML i PDF, přesně jako
     * {@see preparePaymentOverview()} — kterou z obou příloh datová schránka
     * u konkrétní pojišťovny přijímá, říká
     * {@see HealthInsurerChannelCatalog}. Bez zmrazeného PDF by odeslání
     * u pojišťoven, kam odchází PDF, nemělo co
     * poslat: {@see \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceIsdsSubmissionService::enqueue()}
     * hledá zmrazené přílohy podle formátu, ne podle typu podání.
     */
    public function prepareBulkNotification(
        int $supplierId,
        string $environment,
        string $period,
        string $insurerCode,
        ?int $createdBy = null,
        bool $correction = false,
        ?array $dutyIds = null,
        bool $confirmAddressReview = false,
    ): array {
        $preparedOn = $this->today();
        $bundle = $this->bulkNotificationBundle(
            $supplierId,
            $period,
            $insurerCode,
            $dutyIds,
        );
        $subjectReference =
            'health_bulk_notification:' . $period . ':' . $insurerCode;
        $bounds = $this->periodBounds($period);
        $delivered = $this->deliveredBulkNotificationLines($supplierId, $environment, $subjectReference);
        $payload = $bundle['payload'];
        if ($dutyIds !== null) {
            $this->assertSelectedNotSent($payload, $delivered);
        }
        $payload = HealthBulkNotificationCorrectionGuard::apply($delivered, $payload, $correction);
        if ($dutyIds !== null && !$confirmAddressReview) {
            $this->assertBulkPrintAddressesReviewed($payload->changes);
        }
        $window = $bundle['window'];
        $channel = $this->channelDescription($supplierId, $insurerCode, $preparedOn, bulkNotification: true);
        $documentType = self::hasNoStreetForPdf($channel, $payload->employer->street)
            ? HealthInsuranceSchemaCatalog::HOZ
            : HealthInsuranceSchemaCatalog::bulkNotificationType($insurerCode, $preparedOn);
        $requiresEmployerStreet = $documentType === HealthInsuranceSchemaCatalog::HOZ_VZP_4
            && trim($payload->employer->street) === '';
        $xml = $this->serializer->serializeBulkNotification($payload, $documentType);
        $officialForm = $this->bulkPdfRenderer->decide($payload);
        $pdf = $this->bulkPdfRenderer->renderPayload(
            $payload,
            is_string($channel['insurer_name'] ?? null)
                ? $channel['insurer_name']
                : null,
            $preparedOn,
            $period,
        );
        $isdsAttachmentFormat = HealthInsurerIsdsAttachmentFormat::tryFrom(
            (string) ($channel['isds_attachment_format'] ?? ''),
        ) ?? HealthInsurerIsdsAttachmentFormat::None;

        $sourceHash = hash('sha256', CanonicalJson::encode([
            'schema_reference' =>
                'payroll-health-bulk-notification-submission.v2',
            'period' => $period,
            'insurer_code' => $insurerCode,
            'xml_sha256' => hash('sha256', $xml),
            // ⚠️ ZÁMĚRNĚ ne `hash('sha256', $pdf)`: mPDF vkládá časové
            // razítko do metadat, takže by dvě volání se STEJNÝM obsahem
            // vyrobila JINÝ otisk a druhé zařazení by se netvářilo jako
            // replay, ale jako nové podání — stejná past, které se vyhýbá
            // `preparePaymentOverview()`. Verze šablony postačí, protože
            // sama o sobě určuje tvar PDF.
            'pdf_template_reference' => $this->bulkPdfRenderer->templateReference($payload),
            'isds_attachment_rules' => $channel['isds_attachment_rules'],
            'isds_attachment_format' => $isdsAttachmentFormat->value,
        ]));

        return $this->submissionRepository->transaction(function () use (
            $supplierId,
            $environment,
            $period,
            $insurerCode,
            $payload,
            $xml,
            $pdf,
            $documentType,
            $requiresEmployerStreet,
            $officialForm,
            $isdsAttachmentFormat,
            $window,
            $subjectReference,
            $bounds,
            $sourceHash,
            $createdBy,
        ): array {
            if (!$this->submissionRepository->lockSupplier($supplierId)) {
                throw new HealthNotificationException(
                    'zp_supplier_missing',
                    'Firma hromadného oznámení nebyla nalezena.',
                );
            }
            // Zrušená příprava si svůj klíč drží navždy. Hledá se podle otisku:
            // zrušení jedné dávky HOZ nesmí zdvojit jinou, která čeká dál.
            $withdrawnId = $this->submissionRepository->lastWithdrawnSubmissionId(
                $supplierId,
                $environment,
                self::AGENDA_BULK_NOTIFICATION,
                $subjectReference,
                $subjectReference,
                $bounds['from'],
                sourceHash: $sourceHash,
            );
            $attemptKey = $environment . ':' . $sourceHash
                . ($withdrawnId === null ? '' : ":after:{$withdrawnId}");
            $obligation = $this->obligations->register(
                $supplierId,
                self::AGENDA_BULK_NOTIFICATION,
                self::SUBJECT_EMPLOYER,
                $subjectReference,
                $bounds['from'],
                $bounds['to'],
                'regular',
                self::CHANNEL,
                self::SOURCE_EVENT_BULK_NOTIFICATION,
                $subjectReference,
                $sourceHash,
                $window->earliestSubmissionOn,
                $window->dueOn,
                $window->calendarBasis,
                $window->rulesetId,
                $window->rulesetHash,
                'health-bulk-notification-obligation:' . $attemptKey,
                null,
                $createdBy,
                null,
                $environment,
            );
            $submission = $this->submissions->prepare(
                $supplierId,
                $obligation['id'],
                'regular',
                self::CHANNEL,
                $sourceHash,
                'health-bulk-notification-submission:' . $attemptKey,
                null,
                null,
                $createdBy,
                $environment,
            );
            if (!$submission['created']) {
                $artifactId = $this->submissionRepository
                    ->findOutboundXmlArtifactId(
                        $supplierId,
                        $environment,
                        (int) $submission['id'],
                    );
                $pdfArtifactId = $this->submissionRepository
                    ->findOutboundPdfArtifactId(
                        $supplierId,
                        $environment,
                        (int) $submission['id'],
                    );
                $artifact = $artifactId === null
                    ? null
                    : $this->submissionRepository->findArtifact(
                        $supplierId,
                        $artifactId,
                    );
                $pdfArtifact = $pdfArtifactId === null
                    ? null
                    : $this->submissionRepository->findArtifact(
                        $supplierId,
                        $pdfArtifactId,
                    );
                if ($artifact === null || $pdfArtifact === null) {
                    throw new HealthNotificationException(
                        'zp_submission_artifact_missing',
                        'Dříve připravené hromadné oznámení nemá oba uložené podklady.',
                    );
                }

                return [
                    'submission_id' => (int) $submission['id'],
                    'obligation_id' => $obligation['id'],
                    'artifact_id' => $artifactId,
                    'pdf_artifact_id' => $pdfArtifactId,
                    'status' => (string) $submission['status'],
                    'row_version' => (int) $submission['row_version'],
                    'insurer_code' => $insurerCode,
                    'period' => $period,
                    'agenda_code' => self::AGENDA_BULK_NOTIFICATION,
                    'supplier_id' => $supplierId,
                    'environment' => $environment,
                    'artifact_sha256' => (string) $artifact['artifact_sha256'],
                    'pdf_artifact_sha256' => (string) $pdfArtifact['artifact_sha256'],
                    'changes_count' => count($payload->changes),
                    'created' => false,
                    'official_form' => $officialForm->toArray(),
                    'deadline' => $window->toArray(),
                    'schema_validated' => $this->isSchemaValidatedStatus(
                        (string) $submission['status'],
                    ),
                    'requires_employer_street' => $requiresEmployerStreet,
                    'dispatch' => $this->dispatchDescription(
                        $supplierId,
                        $insurerCode,
                        bulkNotification: true,
                    ),
                ];
            }

            $part = $this->submissions->addPart(
                $supplierId,
                (int) $submission['id'],
                (int) $submission['row_version'],
                'hoz:' . $period . ':' . $insurerCode,
                self::AGENDA_BULK_NOTIFICATION,
                $subjectReference,
                'payroll_period',
                $subjectReference,
                $sourceHash,
            );
            $xmlArtifact = $this->submissions->storeArtifact(
                $supplierId,
                (int) $submission['id'],
                (int) $part['submission_row_version'],
                (int) $part['id'],
                'outbound_xml',
                'outbound',
                'application/xml',
                $xml,
                $this->schemas->manifestFor($documentType)['xsd_version'],
                $isdsAttachmentFormat->hasXml()
                    ? self::isdsAttachmentCatalogVersion(HealthInsurerIsdsAttachmentFormat::Xml)
                    : null,
                self::CHANNEL,
                'health-bulk-notification-xml-artifact:' . $attemptKey,
                $createdBy,
            );
            if (!hash_equals(
                hash('sha256', $xml),
                (string) $xmlArtifact['artifact_sha256'],
            )) {
                throw new HealthNotificationException(
                    'zp_artifact_mismatch',
                    'Otisk uloženého souboru neodpovídá uložené datové větě.',
                );
            }

            // PDF se zmrazuje VŽDY, ne jen u pojišťoven s doloženým PDF
            // formátem — stejně jako u PPZ (viz `preparePaymentOverview()`):
            // slouží i jako čitelný podklad ke stažení, a `outbound_pdf`
            // dostane odesílatelný `isds_attachment_catalog_version` jen
            // tehdy, když je zrovna PDF ta dokumentovaná příloha.
            $pdfArtifact = $this->submissions->storeArtifact(
                $supplierId,
                (int) $submission['id'],
                (int) $xmlArtifact['submission_row_version'],
                (int) $part['id'],
                'outbound_pdf',
                'outbound',
                'application/pdf',
                $pdf,
                null,
                $isdsAttachmentFormat->hasPdf()
                    ? self::isdsAttachmentCatalogVersion(HealthInsurerIsdsAttachmentFormat::TextPdf)
                    : null,
                self::CHANNEL,
                'health-bulk-notification-pdf-artifact:' . $attemptKey,
                $createdBy,
            );
            if (!hash_equals(
                hash('sha256', $pdf),
                (string) $pdfArtifact['artifact_sha256'],
            )) {
                throw new HealthNotificationException(
                    'zp_pdf_artifact_mismatch',
                    'Otisk uloženého PDF neodpovídá uloženému hromadnému oznámení.',
                );
            }

            $rowVersion = (int) $pdfArtifact['submission_row_version'];
            $status = (string) $submission['status'];
            $validated = false;
            try {
                $this->validator->validateBulkNotification($payload, $xml, $documentType);
                $validated = true;
            } catch (HealthNotificationException $e) {
                // Bez připnutého XSD se podání nesmí označit za ověřené —
                // stejná výhrada jako u PPZ (viz bod 2 v docblocku třídy).
                $issue = $this->submissions->recordIssue(
                    $supplierId,
                    (int) $submission['id'],
                    $rowVersion,
                    (int) $part['id'],
                    'blocker',
                    'xsd',
                    $e->errorCode,
                    'payroll_period',
                    $subjectReference,
                    ['message' => $e->getMessage()],
                    $createdBy,
                );
                $rowVersion = (int) $issue['submission_row_version'];
            }
            if ($validated) {
                $transition = $this->submissions->transition(
                    $supplierId,
                    (int) $submission['id'],
                    $rowVersion,
                    'validated',
                );
                $ready = $this->submissions->transition(
                    $supplierId,
                    (int) $submission['id'],
                    (int) $transition['row_version'],
                    'ready',
                );
                $rowVersion = (int) $ready['row_version'];
                $status = (string) $ready['status'];
            }

            return [
                'submission_id' => (int) $submission['id'],
                'obligation_id' => $obligation['id'],
                'part_id' => (int) $part['id'],
                'artifact_id' => (int) $xmlArtifact['id'],
                'pdf_artifact_id' => (int) $pdfArtifact['id'],
                'status' => $status,
                'row_version' => $rowVersion,
                'insurer_code' => $insurerCode,
                'period' => $period,
                'agenda_code' => self::AGENDA_BULK_NOTIFICATION,
                'supplier_id' => $supplierId,
                'environment' => $environment,
                'artifact_sha256' => (string) $xmlArtifact['artifact_sha256'],
                'pdf_artifact_sha256' => (string) $pdfArtifact['artifact_sha256'],
                'changes_count' => count($payload->changes),
                'created' => true,
                'official_form' => $officialForm->toArray(),
                'deadline' => $window->toArray(),
                'schema_validated' => $validated,
                'requires_employer_street' => $requiresEmployerStreet,
                'dispatch' => $this->dispatchDescription(
                    $supplierId,
                    $insurerCode,
                    bulkNotification: true,
                ),
            ];
        });
    }

    /**
     * Dostupnost přímého portálového API pojišťovny.
     *
     * `assertDispatchable()` popisuje přímé portálové podání. Datová
     * schránka má vlastní popis dostupnosti.
     *
     * @return array<string,mixed>
     */
    private function dispatchDescription(
        int $supplierId,
        string $insurerCode,
        bool $bulkNotification = false,
    ): array
    {
        try {
            $this->channels->assertDispatchable($insurerCode);
        } catch (HealthNotificationException $e) {
            return [
                'supported' => false,
                'reason_code' => $e->errorCode,
                'reason' => $e->getMessage(),
                'channel' => $this->channelDescription(
                    $supplierId,
                    $insurerCode,
                    bulkNotification: $bulkNotification,
                ),
            ];
        }
    }

    /**
     * @return array{
     *   duties:list<array{duty:HealthNotificationDuty,full_name:string,employment_code:string,relation_type:string}>,
     *   unresolved:list<array{employment_id:int,full_name:string,employment_code:string,relation_type:string,reason_code:string,reason:string}>
     * }
     */
    private function periodDutySet(int $supplierId, string $period): array
    {
        $window = $this->periodBounds($period);
        $resolved = [];
        $unresolved = [];
        $personChanges = [];
        foreach ($this->facts->listNotificationFacts(
            $supplierId,
            $window['from'],
            $window['to'],
        ) as $row) {
            try {
                $duties = $this->resolver->resolve(
                    $this->factsFromRow($row),
                    $window['from'],
                    $window['to'],
                );
            } catch (HealthNotificationException $exception) {
                $unresolved[] = [
                    'employment_id' => $row['employment_id'],
                    'full_name' => $row['full_name'],
                    'employment_code' => $row['employment_code'],
                    'relation_type' => $row['relation_type'],
                    'reason_code' => $exception->errorCode,
                    'reason' => $exception->getMessage(),
                ];
                continue;
            }
            foreach ($duties as $duty) {
                if ($duty->occurredOn < $window['from']
                    || $duty->occurredOn > $window['to']
                ) {
                    continue;
                }
                // Přestup mezi pojišťovnami je skutečnost OSOBY, ne vztahu:
                // zaměstnanec se dvěma souběžnými vztahy přestupuje jednou
                // a pojišťovna má dostat jednu odhlášku a jednu přihlášku,
                // ne po jedné za každý vztah.
                if ($duty->kind === HealthNotificationDutyKind::InsurerChange) {
                    $personKey = implode('|', [
                        $duty->employeeId,
                        $duty->occurredOn,
                        $duty->insurerDirection ?? '',
                        $duty->insurerCode,
                    ]);
                    if (isset($personChanges[$personKey])) {
                        continue;
                    }
                    $personChanges[$personKey] = true;
                }
                $resolved[] = [
                    'duty' => $duty,
                    'full_name' => $row['full_name'],
                    'employment_code' => $row['employment_code'],
                    'relation_type' => $row['relation_type'],
                ];
            }
        }

        return ['duties' => $resolved, 'unresolved' => $unresolved];
    }

    /**
     * @param array<string,HealthNotificationDuty> $duties
     * @return array<string,array{duty_id:string,obligation_id:int,created:bool}>
     */
    private function persistDuties(
        int $supplierId,
        string $environment,
        array $duties,
        ?int $createdBy,
    ): array {
        $registrations = [];
        foreach ($duties as $dutyId => $duty) {
            $registrations[$dutyId] = $this->registrationRowsForDuty(
                $supplierId,
                $environment,
                $duty,
                $createdBy,
            );
        }
        $existing = $this->submissionRepository
            ->obligationStatesBySourceReferences(
                $supplierId,
                $environment,
                self::AGENDA_BULK_NOTIFICATION,
                self::SOURCE_EVENT_NOTIFICATION,
                array_keys($duties),
            );
        $result = [];
        $newObligations = [];
        foreach ($registrations as $dutyId => $registration) {
            $state = $existing[$dutyId] ?? null;
            if ($state !== null) {
                if (!$this->storedStateMatches(
                    $state,
                    $registration,
                    $duties[$dutyId],
                )) {
                    throw new HealthNotificationException(
                        'zp_registered_duty_changed',
                        'Dříve evidovaná povinnost už neodpovídá aktuálním údajům. Nejprve zkontrolujte změnu pojišťovny, lhůty nebo zrušenou povinnost.',
                    );
                }
                $result[$dutyId] = [
                    'duty_id' => $dutyId,
                    'obligation_id' => $state['id'],
                    'created' => false,
                ];
                continue;
            }
            $newObligations[] = $registration['obligation'];
        }
        if ($newObligations === []) {
            return $result;
        }

        $this->submissionRepository->insertObligationsBatch($newObligations);
        $inserted = $this->submissionRepository
            ->obligationStatesBySourceReferences(
                $supplierId,
                $environment,
                self::AGENDA_BULK_NOTIFICATION,
                self::SOURCE_EVENT_NOTIFICATION,
                array_keys($registrations),
            );
        $newDeadlines = [];
        foreach ($registrations as $dutyId => $registration) {
            if (isset($result[$dutyId])) {
                continue;
            }
            $state = $inserted[$dutyId] ?? null;
            if ($state === null
                || $state['duplicate_count'] !== 1
                || !hash_equals(
                    $state['source_event_hash'],
                    (string) $registration['obligation']['source_event_hash'],
                )
            ) {
                throw new HealthNotificationException(
                    'zp_registered_duty_changed',
                    'Nově evidovanou povinnost se nepodařilo jednoznačně načíst.',
                );
            }
            $deadline = $registration['deadline'];
            $deadline['obligation_id'] = $state['id'];
            $newDeadlines[] = $deadline;
            $result[$dutyId] = [
                'duty_id' => $dutyId,
                'obligation_id' => $state['id'],
                'created' => true,
            ];
        }
        $this->submissionRepository->insertDeadlinesBatch($newDeadlines);

        return $result;
    }

    /**
     * @return array{
     *   obligation:array<string,int|string|null>,
     *   deadline:array<string,int|string|null>
     * }
     */
    private function registrationRowsForDuty(
        int $supplierId,
        string $environment,
        HealthNotificationDuty $duty,
        ?int $createdBy,
    ): array {
        if (!$duty->reportedByEmployer || $duty->deadline === null) {
            throw new \LogicException('Nelze evidovat povinnost pojištěnce.');
        }
        $sourceHash = $this->dutySourceHash($duty);

        return $this->obligations->registrationRows(
            $supplierId,
            self::AGENDA_BULK_NOTIFICATION,
            self::SUBJECT_EMPLOYMENT,
            $duty->subjectReference(),
            $duty->occurredOn,
            $duty->deadline->dueOn,
            'regular',
            self::CHANNEL,
            self::SOURCE_EVENT_NOTIFICATION,
            $duty->sourceEventReference(),
            $sourceHash,
            $duty->deadline->earliestSubmissionOn,
            $duty->deadline->dueOn,
            $duty->deadline->calendarBasis,
            $duty->deadline->rulesetId,
            $duty->deadline->rulesetHash,
            'health-notification:' . $environment . ':' . $sourceHash,
            null,
            $createdBy,
            null,
            $environment,
        );
    }

    /**
     * @param array<string,mixed> $state
     * @param array{
     *   obligation:array<string,int|string|null>,
     *   deadline:array<string,int|string|null>
     * } $registration
     */
    private function storedStateMatches(
        array $state,
        array $registration,
        HealthNotificationDuty $duty,
    ): bool {
        $obligation = $registration['obligation'];
        $deadline = $registration['deadline'];
        if ($state['duplicate_count'] !== 1
            || $state['status'] === 'cancelled'
            || !in_array(
                $state['source_event_hash'],
                [
                    $this->dutySourceHash($duty),
                    $this->legacyDutySourceHash($duty),
                ],
                true,
            )
        ) {
            return false;
        }
        foreach ([
            'subject_type',
            'subject_reference',
            'period_start',
            'period_end',
            'obligation_kind',
            'preferred_channel',
        ] as $field) {
            if ($state[$field] !== $obligation[$field]) {
                return false;
            }
        }
        foreach ([
            'earliest_submission_on',
            'due_on',
            'calendar_basis',
            'ruleset_id',
            'ruleset_hash',
        ] as $field) {
            if ($state[$field] !== $deadline[$field]) {
                return false;
            }
        }
        if (!hash_equals(
            $state['trigger_event_hash'] ?? '',
            $state['source_event_hash'],
        )) {
            return false;
        }
        if (hash_equals(
            $state['source_event_hash'],
            (string) $obligation['source_event_hash'],
        )) {
            return hash_equals(
                $state['request_fingerprint'],
                (string) $obligation['request_fingerprint'],
            ) && hash_equals(
                $state['idempotency_key_hash'],
                (string) $obligation['idempotency_key_hash'],
            );
        }

        $legacyHash = $this->legacyDutySourceHash($duty);

        return hash_equals(
            $state['request_fingerprint'],
            $this->legacyRequestFingerprint(
                $obligation,
                $deadline,
                $legacyHash,
            ),
        ) && hash_equals(
            $state['idempotency_key_hash'],
            hash(
                'sha256',
                'health-notification:'
                    . $obligation['environment'] . ':' . $legacyHash,
                true,
            ),
        );
    }

    /**
     * @param array<string,int|string|null> $obligation
     * @param array<string,int|string|null> $deadline
     */
    private function legacyRequestFingerprint(
        array $obligation,
        array $deadline,
        string $legacyHash,
    ): string {
        return hash('sha256', CanonicalJson::encode([
            'schema_reference' => 'payroll-obligation-register.v1',
            'supplier_id' => $obligation['supplier_id'],
            'environment' => $obligation['environment'],
            'agenda_code' => $obligation['agenda_code'],
            'subject_type' => $obligation['subject_type'],
            'subject_reference' => $obligation['subject_reference'],
            'period_start' => $obligation['period_start'],
            'period_end' => $obligation['period_end'],
            'obligation_kind' => $obligation['obligation_kind'],
            'channel' => $obligation['preferred_channel'],
            'source_event_type' => $obligation['source_event_type'],
            'source_event_reference' => $obligation['source_event_reference'],
            'source_event_hash' => $legacyHash,
            'earliest_submission_on' => $deadline['earliest_submission_on'],
            'due_on' => $deadline['due_on'],
            'calendar_basis' => $deadline['calendar_basis'],
            'ruleset_id' => $deadline['ruleset_id'],
            'ruleset_hash' => $deadline['ruleset_hash'],
            'responsible_user_id' => $obligation['responsible_user_id'],
            'fiction_delivery_days' => $deadline['fiction_delivery_days'],
        ]));
    }

    private function dutySourceHash(HealthNotificationDuty $duty): string
    {
        if ($duty->deadline === null) {
            throw new \LogicException('Povinnost nemá lhůtu.');
        }

        return hash('sha256', CanonicalJson::encode([
            'schema_reference' => 'payroll-health-notification-obligation.v2',
            'employment_id' => $duty->employmentId,
            'kind' => $duty->kind->value,
            'insurer_code' => $duty->insurerCode,
            'occurred_on' => $duty->occurredOn,
            'earliest_submission_on' => $duty->deadline->earliestSubmissionOn,
            'due_on' => $duty->deadline->dueOn,
            'calendar_basis' => $duty->deadline->calendarBasis,
            'ruleset_id' => $duty->deadline->rulesetId,
            'ruleset_hash' => $duty->deadline->rulesetHash,
        ]));
    }

    private function legacyDutySourceHash(HealthNotificationDuty $duty): string
    {
        return hash('sha256', CanonicalJson::encode([
            'schema_reference' => 'payroll-health-notification-obligation.v1',
            'employment_id' => $duty->employmentId,
            'kind' => $duty->kind->value,
            'insurer_code' => $duty->insurerCode,
            'occurred_on' => $duty->occurredOn,
        ]));
    }

    /**
     * Jedna položka přehledu za období: povinnost obohacená o jméno, kanál
     * a o to, jestli se z ní dá vyrobit kód změny.
     *
     * @return array<string,mixed>
     */
    private function periodItem(
        int $supplierId,
        HealthNotificationDuty $duty,
        string $fullName,
    ): array {
        $documented = $this->codes->isDutyCodeDocumented($duty);
        $code = null;
        $codeReason = null;
        try {
            $code = $this->changeCodeFor($supplierId, $duty, null);
        } catch (HealthNotificationException $exception) {
            // Konkrétní důvod, ne obecné „nepodařilo se" — u každého ze tří
            // nedoložených druhů je jiný a uživatel podle něj pozná, jestli
            // chybí doklad, nebo povinnost.
            $codeReason = $exception->getMessage();
        } catch (\DomainException $exception) {
            // Překrývající se historická identita: kód nástupu (P/A/E/C) se
            // bez jednoznačné státní příslušnosti určit nedá.
            $codeReason = $exception->getMessage();
        }
        $channel = null;
        try {
            $channel = $this->channelDescription(
                $supplierId,
                $duty->insurerCode,
                bulkNotification: true,
            );
        } catch (HealthNotificationException $exception) {
            $channel = [
                'insurer_code' => $duty->insurerCode,
                'insurer_name' => null,
                'undocumented_reason_code' => $exception->errorCode,
                'note' => $exception->getMessage(),
            ];
        }

        return [
            'id' => $duty->sourceEventReference(),
            'employment_id' => $duty->employmentId,
            'employee_id' => $duty->employeeId,
            'full_name' => $fullName,
            'kind' => $duty->kind->value,
            'label' => $duty->rule->label,
            'insurer_code' => $duty->insurerCode,
            'insurer_direction' => $duty->insurerDirection,
            'reported_change_on' => $duty->reportedChangeOn(),
            'occurred_on' => $duty->occurredOn,
            'reported_by_employer' => $duty->reportedByEmployer,
            'rule' => $duty->rule->toArray(),
            'deadline' => $duty->deadline?->toArray(),
            'change_code' => [
                'documented' => $documented,
                'code' => $code,
                'reason' => $codeReason,
            ],
            'channel' => $channel,
            'dispatch' => $this->dispatchDescription(
                $supplierId,
                $duty->insurerCode,
                bulkNotification: true,
            ),
        ];
    }

    /**
     * Kanál pro nastavení firmy. Volba do budoucna nepatří do `channelDescription`,
     * protože ten se zmrazuje do zdroje podání a změnil by jeho otisk.
     *
     * @return array<string,mixed>
     */
    private function channelSettings(int $supplierId, string $insurerCode): array
    {
        return [
            ...$this->channelDescription($supplierId, $insurerCode),
            'isds_attachment_choice' => $this->channels->forInsurer($insurerCode)->isdsAttachmentChoice(
                $this->today(),
                HealthInsurerIsdsAttachmentFormat::tryFrom((string) $this->facts->isdsAttachmentFormat($supplierId, $insurerCode)),
            ),
        ];
    }

    /** @return array<string,mixed> */
    private function channelDescription(
        int $supplierId,
        string $insurerCode,
        ?string $onDate = null,
        bool $bulkNotification = false,
    ): array {
        $channel = $this->channels->forInsurer($insurerCode);
        $recipient = $this->channels->findRecipient(
            $this->recipients,
            $supplierId,
            $insurerCode,
            $bulkNotification,
        );
        if ($recipient !== null && !$recipient['is_active']) {
            $recipient = null;
        }

        return $channel->toArray(
            $recipient,
            $onDate ?? $this->today(),
            HealthInsurerIsdsAttachmentFormat::tryFrom((string) $this->facts->isdsAttachmentFormat($supplierId, $insurerCode)),
        );
    }

    /**
     * @param array<string,mixed> $item
     * @param array<string,mixed> $filters
     */
    private function matchesFilters(array $item, array $filters): bool
    {
        if ((isset($filters['employment_id']) && $item['employment_id'] !== $filters['employment_id'])
            || (isset($filters['employee_id']) && $item['employee_id'] !== $filters['employee_id'])
        ) {
            return false;
        }
        $insurer = $filters['insurer_code'] ?? null;
        if (is_string($insurer) && $insurer !== ''
            && $item['insurer_code'] !== $insurer
        ) {
            return false;
        }
        $kind = $filters['kind'] ?? null;
        if (is_string($kind) && $kind !== '' && $item['kind'] !== $kind) {
            return false;
        }
        $reported = $filters['reported'] ?? null;
        if (is_bool($reported) && $item['reported_by_employer'] !== $reported) {
            return false;
        }
        $undocumented = $filters['undocumented_code_only'] ?? null;
        if ($undocumented === true && $item['change_code']['documented']) {
            return false;
        }

        return true;
    }

    /** @return array{from:string,to:string} */
    private function periodBounds(string $period): array
    {
        if (preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $period) !== 1) {
            throw new HealthNotificationException(
                'zp_period_invalid',
                'Mzdové období musí mít tvar RRRR-MM.',
            );
        }
        $from = new \DateTimeImmutable(
            $period . '-01',
            new \DateTimeZone('Europe/Prague'),
        );

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $from->modify('last day of this month')->format('Y-m-d'),
        ];
    }

    /** @param array<string,mixed> $row */
    private function factsFromRow(array $row): HealthNotificationFacts
    {
        return new HealthNotificationFacts(
            employmentId: (int) $row['employment_id'],
            employeeId: (int) $row['employee_id'],
            relationType: (string) $row['relation_type'],
            participates: (bool) $row['participates'],
            insurerCode: $row['insurer_code'],
            startedOn: $row['start_date'],
            endedOn: $row['end_date'],
            previousInsurerCode: $row['previous_insurer_code'],
            insurerChangedOn: $row['insurer_changed_on'],
            maternityLeaveStartedOn: $row['maternity_leave_started_on'],
            parentalLeaveStartedOn: $row['parental_leave_started_on'],
            maternityOrParentalLeaveEndedOn:
                $row['maternity_or_parental_leave_ended_on'],
        );
    }

    /**
     * Sestaví HOZ pro JEDNU pojišťovnu a JEDNO období z povinností, které
     * hlásí zaměstnavatel a mají kód změny doložený anotací XSD
     * ({@see HealthNotificationCodeCatalog::isDutyCodeDocumented()}).
     * Přestup mezi pojišťovnami se do dávky dostane u OBOU pojišťoven: dávka
     * dosavadní pojišťovny nese odhlášku „O", dávka nové přihlášku „P".
     * Nedoložené kódy (oprava, změna údajů) se do dávky nezahrnují —
     * aplikace pro ně kód vyrobit neumí, ne že by je zapomněla.
     *
     * @return array{
     *   payload:HealthBulkNotificationPayload,
     *   window:HealthNotificationDeadlineWindow,
     * }
     */
    private function bulkNotificationBundle(
        int $supplierId,
        string $period,
        string $insurerCode,
        ?array $dutyIds = null,
    ): array {
        $this->schemas->assertInsurerCode($insurerCode);
        $selected = $dutyIds === null ? null : array_fill_keys($dutyIds, true);
        $set = $this->periodDutySet($supplierId, $period);
        if ($selected === null && $set['unresolved'] !== []) {
            throw new HealthNotificationException(
                'zp_period_contains_unresolved_employments',
                sprintf(
                    'Hromadné oznámení nelze sestavit: u %d pracovních vztahů chybí údaje potřebné k určení zdravotní pojišťovny.',
                    count($set['unresolved']),
                ),
            );
        }

        $duties = [];
        $changes = [];
        $problems = [];
        $matched = [];
        $startPeriod = $selected === null ? null : $this->historicalPeriods->startPeriod($supplierId);
        foreach ($set['duties'] as $entry) {
            $duty = $entry['duty'];
            if (!$duty->reportedByEmployer
                || $duty->insurerCode !== $insurerCode
                || !$this->codes->isDutyCodeDocumented($duty)
            ) {
                continue;
            }
            $id = $duty->sourceEventReference();
            if ($selected !== null && !isset($selected[$id])) {
                continue;
            }
            if ($selected !== null && PayrollPredecessorObligationScope::eventHandledByPredecessor(
                $startPeriod,
                $duty->occurredOn,
            )) {
                continue;
            }
            $matched[$id] = true;
            $duties[] = $duty;
            try {
                $changes[] = $this->changeForDuty($supplierId, $duty);
            } catch (HealthNotificationException $exception) {
                $problems[$exception->getMessage()] = $exception;
            }
        }
        if ($selected !== null && array_diff_key($selected, $matched) !== []) {
            throw new HealthNotificationException(
                'zp_bulk_notification_selection_stale',
                'Některá vybraná událost už nepatří do období a pojišťovny nebo se neoznamuje. Obnovte seznam a ověřte výběr.',
            );
        }
        if (count($problems) === 1) {
            throw reset($problems);
        }
        if ($problems !== []) {
            throw new HealthNotificationException(
                'zp_bulk_notification_people_incomplete',
                'Hromadné oznámení nejde sestavit, dokud neopravíte údaje těchto osob: '
                . implode(' ', array_keys($problems)),
            );
        }
        if ($changes === []) {
            throw new HealthNotificationException(
                'zp_bulk_notification_empty',
                'Za zvolené období a pojišťovnu nevznikla žádná věta hromadného oznámení, kterou aplikace umí kódem doložit.',
            );
        }
        usort(
            $changes,
            static fn (
                HealthNotificationChange $a,
                HealthNotificationChange $b,
            ): int => [$a->changedOn, $a->lastName, $a->firstName, $a->insuranceNumber]
                <=> [$b->changedOn, $b->lastName, $b->firstName, $b->insuranceNumber],
        );

        return [
            'payload' => new HealthBulkNotificationPayload(
                insurerCode: $insurerCode,
                employer: $this->requireEmployer(
                    $supplierId,
                    $insurerCode,
                    $period . '-01',
                ),
                changes: $changes,
            ),
            'window' => $this->bulkNotificationWindow($duties),
        ];
    }

    private function deliveredBulkNotificationLines(
        int $supplierId,
        string $environment,
        string $subjectReference,
    ): array {
        return HealthBulkNotificationHistory::deliveredLines(
            $this->bulkHistory->read($supplierId, $environment, $subjectReference),
        );
    }

    /** @param list<HealthNotificationChange> $changes */
    private function assertBulkPrintAddressesReviewed(array $changes): void
    {
        $names = [];
        foreach ($changes as $change) {
            if ($change->address?->printAddressNeedsReview()) {
                $names[] = $change->firstName . ' ' . $change->lastName;
            }
        }
        $names = array_values(array_unique($names));
        if ($names === []) {
            return;
        }

        throw new HealthNotificationException(
            'zp_bulk_notification_address_review_required',
            sprintf(
                'Číslo domu nelze bezpečně oddělit u těchto osob: %s%s. U těchto adres se v PDF vytiskne celý adresní řádek do pole Ulice. Opravte adresu platnou ke dni změny v agendě Mzdy → Zaměstnanci, nebo potvrďte tisk v tomto tvaru.',
                implode(', ', array_slice($names, 0, 10)),
                count($names) > 10 ? sprintf(' a u dalších %d osob', count($names) - 10) : '',
            ),
        );
    }

    private function assertSelectedNotSent(HealthBulkNotificationPayload $payload, array $delivered): void
    {
        $sent = array_fill_keys(array_map(HealthBulkNotificationHistory::lineKey(...), $delivered), true);
        foreach ($payload->changes as $change) {
            if (isset($sent[$change->changeCode . '|' . $change->changedOn . '|' . $change->insuranceNumber])) {
                throw new HealthNotificationException(
                    'zp_bulk_notification_already_sent',
                    'Výběr obsahuje již odeslanou událost. Obnovte seznam a vyberte pouze dosud neodeslané události.',
                );
            }
        }
    }

    private function decorateBulkNotificationStates(
        int $supplierId,
        string $environment,
        string $period,
        array &$items,
        array $duties,
    ): void {
        $byInsurer = [];
        $rank = ['prepared' => 1, 'sent' => 2, 'accepted' => 3];
        foreach ($items as &$item) {
            $code = $item['insurer_code'];
            $item['notification_status'] = null;
            if (!isset($duties[$item['id']]) || !$item['change_code']['documented']) {
                continue;
            }
            if (!array_key_exists($code, $byInsurer)) {
                $byInsurer[$code] = [];
                foreach ($this->bulkHistory->read($supplierId, $environment, 'health_bulk_notification:' . $period . ':' . $code, false) as $document) {
                    $state = match ($document['status']) {
                        'accepted' => 'accepted',
                        'submitted', 'processing', 'partially_accepted', 'correction_required' => 'sent',
                        default => 'prepared',
                    };
                    foreach ($document['lines'] as $line) {
                        if ($line['code'] === 'X' && $state !== 'prepared') {
                            $old = '|' . $line['number'];
                            $byInsurer[$code] = array_filter($byInsurer[$code], static fn (string $key): bool => !str_ends_with($key, $old), ARRAY_FILTER_USE_KEY);
                            continue;
                        }
                        $lineKey = HealthBulkNotificationHistory::lineKey($line);
                        $current = $byInsurer[$code][$lineKey] ?? '';
                        if ($rank[$state] > ($rank[$current] ?? 0)) {
                            $byInsurer[$code][$lineKey] = $state;
                        }
                    }
                }
            }
            if ($byInsurer[$code] === []) {
                continue;
            }
            try {
                $change = $this->changeForDuty($supplierId, $duties[$item['id']]);
                $item['notification_status'] = $byInsurer[$code][$change->changeCode . '|' . $change->changedOn . '|' . $change->insuranceNumber] ?? null;
            } catch (HealthNotificationException | \DomainException) {
                continue;
            }
        }
        unset($item);
    }

    /**
     * Které z daných povinností evidence (řádky `payroll_obligations`) jsou
     * oznámení pojišťovně pokrytá odeslaným hromadným oznámením
     * ({@see self::bulkNotifiedDutyReferences()}). Jediné místo pro hlídač
     * termínů i Měsíční přehled, aby o téže povinnosti neříkaly dvě věci.
     *
     * Pokrytí se zjišťuje jen za měsíce, ve kterých nějaké oznámení je. Když
     * ho za měsíc nejde zjistit (chybí údaje, nečitelný artefakt), oznámení
     * zůstává nepokryté: přehled musí ukázat i to, co ví.
     *
     * @param iterable<array<string,mixed>> $obligations s klíči `source_event_type`,
     *        `source_event_reference` a `period_start`
     * @return array<string,true> klíčem je `source_event_reference`
     */
    public function bulkNotifiedAmong(int $supplierId, string $environment, iterable $obligations): array
    {
        $periods = [];
        foreach ($obligations as $obligation) {
            if ((string) ($obligation['source_event_type'] ?? '') === self::SOURCE_EVENT_NOTIFICATION) {
                $periods[substr((string) $obligation['period_start'], 0, 7)] = true;
            }
        }
        return $this->bulkNotifiedInPeriods(
            $supplierId,
            $environment,
            array_map(strval(...), array_keys($periods)),
        );
    }

    /**
     * Oznámení pokrytá odeslanými hromadnými oznámeními daných měsíců.
     *
     * @param list<string> $periods RRRR-MM
     * @return array<string,true> klíčem je `source_event_reference`
     */
    public function bulkNotifiedInPeriods(int $supplierId, string $environment, array $periods): array
    {
        $covered = [];
        foreach ($periods as $period) {
            try {
                foreach ($this->bulkNotifiedDutyReferences($supplierId, $environment, $period) as $reference) {
                    $covered[$reference] = true;
                }
            } catch (HealthNotificationException | \DomainException | \UnexpectedValueException) {
                continue;
            }
        }

        return $covered;
    }

    /**
     * Povinnosti oznámit událost pojišťovně (`source_event_reference`), které
     * za období splnilo ODESLANÉ hromadné oznámení.
     *
     * Událost u člověka zakládá vlastní povinnost (`employment:{id}`), ale
     * podává se jedině hromadným oznámením za měsíc a pojišťovnu; vlastní
     * podání individuální povinnost nemá nikdy. Bez téhle vazby zůstala po
     * odeslání HOZ otevřená a po termínu vedle hromadného, které ji pokrylo.
     *
     * Pokrytí se nepředpokládá, ale ČTE z toho, co odešlo: věta odeslaného
     * XML (kód změny, den změny, číslo pojištěnce) musí odpovídat větě, kterou
     * by z povinnosti sestavilo oznámení dnes. Událost zapsaná až po odeslání,
     * nebo s opraveným údajem, pokrytá není a dál se hlásí. Uložený stav
     * povinnosti se nepřepisuje: oznámení vrácené k opravě nebo zrušené
     * pokrytí samo vezme zpět.
     *
     * @param string $period RRRR-MM
     * @return list<string>
     */
    public function bulkNotifiedDutyReferences(
        int $supplierId,
        string $environment,
        string $period,
    ): array {
        $bounds = $this->periodBounds($period);
        $byInsurer = [];
        foreach ($this->periodDutySet($supplierId, $period)['duties'] as $entry) {
            $duty = $entry['duty'];
            if ($duty->reportedByEmployer && $this->codes->isDutyCodeDocumented($duty)) {
                $byInsurer[$duty->insurerCode][] = $duty;
            }
        }

        $covered = [];
        foreach ($byInsurer as $insurerCode => $duties) {
            $sent = [];
            foreach ($this->submissionRepository->submissionIdsForScope(
                $supplierId,
                $environment,
                self::AGENDA_BULK_NOTIFICATION,
                self::SUBJECT_EMPLOYER,
                'health_bulk_notification:' . $period . ':' . $insurerCode,
                $bounds['from'],
                $bounds['to'],
                ['submitted', 'processing', 'accepted', 'partially_accepted'],
            ) as $submissionId) {
                $artifactId = $this->submissionRepository->findOutboundXmlArtifactId(
                    $supplierId,
                    $environment,
                    $submissionId,
                );
                if ($artifactId === null) {
                    continue;
                }
                try {
                    $lines = HealthBulkNotificationCorrectionGuard::linesFromXml(
                        $this->submissions->artifactBytes($supplierId, $artifactId),
                    );
                } catch (HealthNotificationException) {
                    continue;
                }
                foreach ($lines as $line) {
                    $sent[$line['code'] . '|' . $line['date'] . '|' . $line['number']] = true;
                }
            }
            if ($sent === []) {
                continue;
            }
            foreach ($duties as $duty) {
                try {
                    $change = $this->changeForDuty($supplierId, $duty);
                } catch (HealthNotificationException) {
                    continue;
                }
                if (isset($sent[$change->changeCode . '|' . $change->changedOn . '|' . $change->insuranceNumber])) {
                    $covered[] = $duty->sourceEventReference();
                }
            }
        }

        return $covered;
    }

    /**
     * Lhůta celé dávky je ta NEJBLIŽŠÍ z lhůt zahrnutých povinností — dávka
     * smí čekat na doplnění dalších vět jen do dne, kdy propadne ta první.
     *
     * @param list<HealthNotificationDuty> $duties
     */
    private function bulkNotificationWindow(
        array $duties,
    ): HealthNotificationDeadlineWindow {
        $window = null;
        foreach ($duties as $duty) {
            if ($duty->deadline === null) {
                continue;
            }
            if ($window === null || $duty->deadline->dueOn < $window->dueOn) {
                $window = $duty->deadline;
            }
        }
        if ($window === null) {
            throw new \LogicException(
                'Hromadné oznámení bez zahrnuté povinnosti nemá lhůtu.',
            );
        }

        return $window;
    }

    /**
     * Věta `zmenaZamestance` pro jednu povinnost.
     *
     * Adresa trvalého pobytu (u cizince místa pobytu) se do věty dává z karty
     * osoby, protože ji zaměstnavatel pojišťovně sděluje ze zákona (§ 10 odst. 1
     * zákona č. 48/1997 Sb.), i když ji schéma činí volitelnou. Karta drží ulici
     * s číslem v jednom poli `street_line`, což je přesně to, co chce prvek
     * `ulice`; nic se tedy nedělí odhadem. Osoba bez adresy v ČR se pošle bez
     * ní: sdělit nejde, co evidence nezná, a zdržet kvůli tomu oznámení
     * s lhůtou by bylo horší než ho podat bez volitelného prvku.
     */
    private function changeForDuty(
        int $supplierId,
        HealthNotificationDuty $duty,
    ): HealthNotificationChange {
        $identity = $this->identities->identityAt(
            $supplierId,
            $duty->employeeId,
            $duty->occurredOn,
        );
        $firstName = is_string($identity['first_name'] ?? null)
            ? trim((string) $identity['first_name'])
            : '';
        $lastName = is_string($identity['last_name'] ?? null)
            ? trim((string) $identity['last_name'])
            : '';
        if ($firstName === '' || $lastName === '') {
            throw new HealthNotificationException(
                'zp_change_identity_missing',
                sprintf(
                    'K %s chybí u zaměstnance jméno nebo příjmení platné k tomuto dni, hromadné oznámení bez nich sestavit nelze. Doplňte je na kartě osoby v Mzdy → Zaměstnanci (/payroll/people?person=%d), oddíl Identita a adresy.',
                    self::czechDate($duty->occurredOn),
                    $duty->employeeId,
                ),
            );
        }

        try {
            $code = $this->changeCodeFor($supplierId, $duty, $identity);
        } catch (HealthNotificationException $exception) {
            throw new HealthNotificationException(
                $exception->errorCode,
                sprintf(
                    '%s %s: %s Karta osoby: /payroll/people?person=%d.',
                    $firstName,
                    $lastName,
                    $exception->getMessage(),
                    $duty->employeeId,
                ),
            );
        }
        $firstRegistrationNumber = null;
        if ($this->codes->isFirstRegistrationCode($code)) {
            try {
                $firstRegistrationNumber = $this->codes->firstRegistrationInsuranceNumber(
                    is_string($identity['sex'] ?? null) ? $identity['sex'] : null,
                    is_string($identity['birth_date'] ?? null)
                        ? $identity['birth_date']
                        : null,
                );
            } catch (HealthNotificationException $exception) {
                throw new HealthNotificationException(
                    $exception->errorCode,
                    sprintf(
                        'Nástup zaměstnance %s %s dne %s se hlásí jako první přihlášení cizince (kód %s): '
                        . 'místo čísla pojištěnce jde pohlaví a datum narození. Doplňte je na kartě '
                        . 'osoby v Mzdy → Zaměstnanci (/payroll/people?person=%d), oddíl Identita a adresy.',
                        $firstName,
                        $lastName,
                        self::czechDate($duty->occurredOn),
                        $code,
                        $duty->employeeId,
                    ),
                );
            }
        }

        $change = new HealthNotificationChange(
            changeCode: $code,
            changedOn: $duty->reportedChangeOn(),
            insuranceNumber: $firstRegistrationNumber !== null
                ? $firstRegistrationNumber
                : $this->insuranceNumberFor(
                    $supplierId,
                    $duty->employeeId,
                    $firstName . ' ' . $lastName,
                ),
            firstName: $firstName,
            lastName: $lastName,
            address: $this->residenceAddressFor(
                $supplierId,
                $duty->employeeId,
                $duty->occurredOn,
            ),
        );
        // Věta se validuje hned tady, kde je znám zaměstnanec: stejná vada
        // zjištěná až při serializaci celého oznámení neřekne, u koho je.
        try {
            $change->assertValid($this->codes);
        } catch (HealthNotificationException $exception) {
            throw new HealthNotificationException(
                $exception->errorCode,
                sprintf(
                    '%s %s (změna %s ke dni %s): %s Opravte údaj na kartě osoby v Mzdy → Zaměstnanci (/payroll/people?person=%d), oddíl Identita a adresy.',
                    $firstName,
                    $lastName,
                    $code,
                    self::czechDate($duty->occurredOn),
                    $exception->getMessage(),
                    $duty->employeeId,
                ),
            );
        }

        return $change;
    }

    /**
     * Adresa trvalého pobytu pro větu HOZ, nebo `null`, když ji osoba v ČR
     * nemá zapsanou. Adresa v cizině se neposílá: prvek `adresa` je určený pro
     * adresu pobytu na území ČR a PSČ je v něm pětimístné.
     */
    private function residenceAddressFor(
        int $supplierId,
        int $employeeId,
        string $onDate,
    ): ?HealthNotificationAddress {
        $address = $this->identities->residenceAddressAt($supplierId, $employeeId, $onDate);
        if ($address === null) {
            return null;
        }
        $country = strtoupper(trim($address['country_code']));
        if ($country !== '' && $country !== 'CZ') {
            return null;
        }
        if (trim($address['street_line']) === '' && trim($address['city']) === '') {
            return null;
        }

        return HealthNotificationAddress::fromStreetLine(
            trim($address['street_line']),
            trim($address['postal_code']),
            trim($address['city']),
        );
    }

    /**
     * Kód změny jedné povinnosti. U nástupu rozhoduje státní příslušnost
     * a přidělené číslo pojištěnce ({@see HealthNotificationCodeCatalog::employmentStartCode()});
     * dřív nástup cizince vždy dostal „P", takže první přihlášení občana EU
     * („E") ani cizince ze třetí země („C") vzniknout nemohlo.
     *
     * @param array<string,mixed>|null $identity identita osoby ke dni skutečnosti
     */
    private function changeCodeFor(
        int $supplierId,
        HealthNotificationDuty $duty,
        ?array $identity,
    ): string {
        if ($duty->kind !== HealthNotificationDutyKind::EmploymentStart) {
            return $this->codes->codeForDuty($duty);
        }
        $identity ??= $this->identities->identityAt(
            $supplierId,
            $duty->employeeId,
            $duty->occurredOn,
        );
        $citizenship = is_array($identity)
            && is_string($identity['citizenship_country_code'] ?? null)
                ? $identity['citizenship_country_code']
                : null;
        $hasInsuranceNumber = false;
        foreach ($this->identities->identifiers($supplierId, $duty->employeeId) as $stored) {
            if (in_array($stored['identifier_type'], self::INSURANCE_NUMBER_TYPES, true)) {
                $hasInsuranceNumber = true;
                break;
            }
        }

        return $this->codes->employmentStartCode(
            $citizenship,
            $hasInsuranceNumber,
            $duty->insurerCode,
        );
    }

    /**
     * Číslo pojištěnce pro větu HOZ.
     *
     * Přednost má číslo přidělené zdravotní pojišťovnou (typ identifikátoru
     * `health_insurance_number`, opsané z průkazu pojištěnce nebo z oznámení
     * pojišťovny), pak rodné číslo. Dokumentace `cisloPojistence` v HOZ XSD
     * říká, že se „zásadně vyplňuje číslo pojištěnce z průkazu pojištěnce",
     * které se většinou shoduje s rodným číslem, a u cizince po prvním
     * přihlášení „číslo pojištěnce (z průkazu pojištěnce nebo z oznámení od
     * příslušné ZP)".
     *
     * Evidenční číslo pojištěnce ČSSZ (EČP) číslem pojištěnce zdravotní
     * pojišťovny NENÍ a jako náhrada se neposílá — pojišťovna by větu přiřadila
     * jinému pojištěnci nebo žádnému. Bez čísla pojištěnce vznikne srozumitelná
     * chyba s výzvou číslo opsat; první přihlášení cizince (kód „E"/„C")
     * číslo nepotřebuje a řeší se jinde.
     */
    private function insuranceNumberFor(
        int $supplierId,
        int $employeeId,
        string $personName,
    ): string {
        $numbers = [];
        $hasEcp = false;
        foreach ($this->identities->identifiers(
            $supplierId,
            $employeeId,
        ) as $stored) {
            if ($stored['identifier_type'] === 'ecp') {
                $hasEcp = true;
                continue;
            }
            if (!in_array(
                $stored['identifier_type'],
                self::INSURANCE_NUMBER_TYPES,
                true,
            )) {
                continue;
            }
            $plaintext = $this->sensitiveData->reveal(
                $stored['value_ciphertext'],
                PayrollSensitiveField::PERSONAL_IDENTIFIER,
                $supplierId,
                $stored['id'],
                PayrollRevealPurpose::SUBMISSION_HEALTH_BULK_NOTIFICATION,
            );
            $hash = $this->sensitiveData->lookupHash(
                $plaintext,
                PayrollSensitiveField::PERSONAL_IDENTIFIER,
                $supplierId,
            );
            if (!hash_equals($stored['value_hash'], $hash)) {
                throw new \RuntimeException(
                    'Otisk čísla pojištěnce neodpovídá ciphertextu.',
                );
            }
            // Karta osoby ukládá RČ v kanonickém tvaru RRMMDD/XXXX;
            // `cisloPojistence` jsou jen číslice (stejně jako u PREZEC).
            // Znovu se tu nevaliduje: tvar pak hlídá věta sama a hlásí
            // ho i se jménem zaměstnance.
            $numbers[$stored['identifier_type']] = (string) preg_replace('/\D/', '', $plaintext);
        }
        foreach (self::INSURANCE_NUMBER_TYPES as $type) {
            if (isset($numbers[$type])) {
                return $numbers[$type];
            }
        }

        throw new HealthNotificationException(
            'zp_change_insurance_number_missing',
            $hasEcp
                ? sprintf(
                    '%s má v evidenci jen EČP. To je evidenční číslo ČSSZ, ne číslo pojištěnce zdravotní pojišťovny, a do hromadného oznámení se neposílá. Opište číslo pojištěnce z průkazu pojištěnce nebo z oznámení zdravotní pojišťovny na jeho kartu v Mzdy → Zaměstnanci (/payroll/people?person=%d), Běžné údaje zaměstnance → Upravit → Další identifikátory.',
                    $personName,
                    $employeeId,
                )
                : sprintf(
                    '%s nemá evidované rodné číslo ani číslo pojištěnce zdravotní pojišťovny, hromadné oznámení bez čísla pojištěnce sestavit nelze. Doplňte jedno z nich na jeho kartě v Mzdy → Zaměstnanci (/payroll/people?person=%d), Běžné údaje zaměstnance → Upravit.',
                    $personName,
                    $employeeId,
                ),
        );
    }

    private function payload(
        int $supplierId,
        HealthPaymentOverview $overview,
        ?string $submissionKind = null,
    ): HealthPaymentOverviewPayload {
        // E-přepážka ČPZP přehled za budoucí měsíc odmítne („Nelze podávat
        // přehled za budoucí nebo jinak nepovolené období"); běžný měsíc
        // projde. Schválený běh budoucího měsíce proto podání nezaloží.
        $currentMonth = substr($this->today(), 0, 7);
        if ($overview->period > $currentMonth) {
            throw new HealthNotificationException(
                'zp_period_in_future',
                sprintf(
                    'Přehled o platbě pojistného za %s nejde podat dřív, než '
                    . 'období nastane - pojišťovna přehled za budoucí měsíc '
                    . 'odmítne. Připravte ho nejdříve v měsíci %s.',
                    $overview->period,
                    $overview->period,
                ),
            );
        }
        $employer = $this->requireEmployer(
            $supplierId,
            $overview->insurerCode,
            $overview->period . '-01',
        );
        $contribution = $overview->totals['total_contribution_minor_units'];
        if ($contribution % 100 !== 0) {
            throw new HealthNotificationException(
                'zp_contribution_not_whole_crowns',
                'Součet pojistného obsahuje haléře, ale datová věta má '
                . 'nonNegativeInteger, tedy celé koruny. Zaokrouhlit smí '
                . 'jen výpočet pojistného, ne podání.',
            );
        }

        return new HealthPaymentOverviewPayload(
            insurerCode: $overview->insurerCode,
            overviewKind: ($submissionKind ?? $overview->revisionKind) === 'correction'
                ? HealthPaymentOverviewPayload::KIND_CORRECTIVE
                : HealthPaymentOverviewPayload::KIND_REGULAR,
            employer: $employer,
            month: (int) substr($overview->period, 5, 2),
            year: (int) substr($overview->period, 0, 4),
            employeeCount: $overview->totals['person_count'],
            assessmentBaseMinorUnits:
                $overview->totals['assessment_base_minor_units'],
            contributionCzk: intdiv($contribution, 100),
        );
    }

    /**
     * @return array{
     *   overview:HealthPaymentOverview,payload:HealthPaymentOverviewPayload,
     *   xml:string,pdf:string,channel:array<string,mixed>,document_type:string
     * }
     */
    private function paymentOverviewDocuments(
        int $supplierId,
        int $revisionId,
        string $insurerCode,
        string $preparedOn,
    ): array {
        $source = $this->paymentOverviewSource(
            $supplierId,
            $revisionId,
            $insurerCode,
            $preparedOn,
        );
        $payload = $source['payload'];
        $channel = $source['channel'];
        $xml = $this->serializer->serializePaymentOverview($payload, $source['document_type']);
        $pdf = $this->pdfRenderer->renderPayload(
            $payload,
            is_string($channel['insurer_name'] ?? null)
                ? $channel['insurer_name']
                : null,
            $preparedOn,
        );

        return $source + [
            'xml' => $xml,
            'pdf' => $pdf,
        ];
    }

    /**
     * @return array{
     *   overview:HealthPaymentOverview,payload:HealthPaymentOverviewPayload,
     *   channel:array<string,mixed>,document_type:string
     * }
     */
    private function paymentOverviewSource(
        int $supplierId,
        int $revisionId,
        string $insurerCode,
        string $preparedOn,
    ): array {
        $this->schemas->assertInsurerCode($insurerCode);
        $overview = $this->overviews->overview(
            $supplierId,
            $revisionId,
            $insurerCode,
        );
        $payload = $this->payload($supplierId, $overview);
        $channel = $this->channelDescription($supplierId, $insurerCode, $preparedOn);

        return [
            'overview' => $overview,
            'payload' => $payload,
            'channel' => $channel,
            'document_type' => self::hasNoStreetForPdf($channel, $payload->employer->street)
                ? HealthInsuranceSchemaCatalog::PPZ
                : HealthInsuranceSchemaCatalog::paymentOverviewType($insurerCode, $preparedOn),
        ];
    }

    private function requireEmployer(
        int $supplierId,
        string $insurerCode,
        string $effectiveOn,
    ): HealthEmployerIdentification {
        $row = $this->facts->findEmployerIdentification($supplierId);
        if ($row === null) {
            throw new HealthNotificationException(
                'zp_supplier_missing',
                'Firma podání nebyla nalezena.',
            );
        }
        // Číslo plátce se z IČO nepočítá, bere se z VS účtu pojišťovny. Zaměstnavatel
        // bez IČO (nebo s víc než 99 účtárnami) dostává od VZP zvláštní číslo plátce
        // NNNNNNNN99 a to se do VS zadává stejně jako běžné. Chybějící IČO proto
        // podání zastaví jen tehdy, když číslo plátce z VS nelze převzít.
        $missingBusinessId = $row['business_id'] === null;

        $identifiers = $this->institutionAccounts->findEffectivePaymentIdentifiers(
            $supplierId,
            InstitutionAccountType::HEALTH_INSURER->value,
            $insurerCode,
            'CZK',
            $effectiveOn,
        );
        // Číslo plátce chybí ze dvou různých důvodů a účetní z nich má udělat dvě
        // různé věci: buď účet pojišťovny vůbec není evidovaný, nebo je, ale bez
        // symbolu. Hláška proto pojmenuje pojišťovnu, období i konkrétní pole,
        // jinak by uživatel hledal po celém nastavení zaměstnavatele.
        $insurer = $this->describeInsurer($supplierId, $insurerCode);
        $effectiveLabel = self::czechDate($effectiveOn);
        if ($identifiers === null) {
            if ($missingBusinessId) {
                throw $this->businessIdMissing();
            }
            throw new HealthNotificationException(
                'zp_payer_account_missing',
                sprintf(
                    'Platební účet %s není k %s evidovaný. Založte ho v Mzdy → Nastavení '
                    . 'zaměstnavatele → Platební účty institucí (typ Zdravotní pojišťovna) '
                    . 'a do pole VS zaměstnavatele zadejte desetimístné číslo plátce, které '
                    . 'vám pojišťovna přidělila při registraci.',
                    $insurer,
                    $effectiveLabel,
                ),
            );
        }
        $payerNumber = preg_replace(
            '/\D+/',
            '',
            (string) ($identifiers['variable_symbol'] ?? ''),
        );
        if (preg_match('/^[0-9]{10}$/', $payerNumber) !== 1) {
            if ($missingBusinessId) {
                throw $this->businessIdMissing();
            }
            throw new HealthNotificationException(
                'zp_payer_number_missing',
                sprintf(
                    'U platebního účtu %s účinného k %s není desetimístné číslo plátce. '
                    . 'Doplňte ho v Mzdy → Nastavení zaměstnavatele → Platební účty institucí '
                    . 'do pole VS zaměstnavatele; pojišťovna ho přidělila při registraci '
                    . 'zaměstnavatele a má přesně deset číslic.',
                    $insurer,
                    $effectiveLabel,
                ),
            );
        }

        return new HealthEmployerIdentification(
            payerNumber: $payerNumber,
            name: $row['name'],
            street: (string) ($row['street'] ?? ''),
            houseNumber: (string) ($row['house_number'] ?? ''),
            postalCode: (string) ($row['postal_code'] ?? ''),
            city: (string) ($row['city'] ?? ''),
            phone: (string) ($row['phone'] ?? ''),
        );
    }

    private function businessIdMissing(): HealthNotificationException
    {
        return new HealthNotificationException(
            'zp_payer_business_id_missing',
            'Firma nemá vyplněné IČO a u pojišťovny není evidované ani číslo plátce. Doplňte IČO '
            . 'v nastavení firmy, nebo - nemá-li firma IČO či má víc než 99 účtáren - zadejte '
            . 'zvláštní číslo plátce ve tvaru NNNNNNNN99, které přidělila VZP, do pole VS '
            . 'zaměstnavatele u platebního účtu pojišťovny (Mzdy → Nastavení zaměstnavatele → '
            . 'Platební účty institucí).',
        );
    }

    /**
     * Pojišťovna do hlášky: kód i název, když ho kanál zná. Samotné "111" účetní
     * nespojí s VZP, samotný název zase nespojí s řádkem v nastavení, kde se
     * eviduje kód.
     */
    private function describeInsurer(int $supplierId, string $insurerCode): string
    {
        try {
            $channel = $this->channelDescription($supplierId, $insurerCode);
            $name = is_string($channel['insurer_name'] ?? null) ? trim($channel['insurer_name']) : '';
        } catch (\Throwable) {
            $name = '';
        }

        return $name !== ''
            ? sprintf('zdravotní pojišťovny %s (%s)', $insurerCode, $name)
            : sprintf('zdravotní pojišťovny %s', $insurerCode);
    }

    /** `2026-08-31` → `31. 8. 2026`. Datum v hlášce má být čitelné, ne ISO. */
    private static function czechDate(string $isoDate): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate);

        return $date === false ? $isoDate : $date->format('j. n. Y');
    }

    private function requireFacts(
        int $supplierId,
        int $employmentId,
        string $onDate,
    ): HealthNotificationFacts {
        if ($supplierId <= 0 || $employmentId <= 0) {
            throw new \InvalidArgumentException(
                'Rozsah zdravotního oznámení není platný.',
            );
        }
        $row = $this->facts->findNotificationFacts(
            $supplierId,
            $employmentId,
            $onDate,
        );
        if ($row === null) {
            throw new \OutOfBoundsException(
                'Pracovní vztah pro zdravotní oznámení nebyl nalezen.',
            );
        }
        // Zrušený nástup a archivovaný vztah oznamovací povinnost nevyrábějí.
        // U `no_show` člověk do práce nikdy nenastoupil — přihlásit ho by
        // znamenalo oznámit pojišťovně pojištěnce, který nevznikl; `archived`
        // je vztah vyřazený z evidence. Doména to nepozná: stav vztahu
        // `HealthNotificationFacts` vůbec nenese, proto se to musí zastavit tady.
        if (in_array($row['status'], ['no_show', 'archived'], true)) {
            throw new HealthNotificationException(
                'zp_employment_not_notifiable',
                'Zrušený nástup ani archivovaný pracovní vztah oznamovací '
                . 'povinnost vůči zdravotní pojišťovně nezakládá.',
            );
        }

        return $this->factsFromRow($row);
    }

    /** @return array{submission:string,xml_artifact:string,pdf_artifact:string} */
    private function idempotencyKeys(
        string $environment,
        string $sourceHash,
    ): array {
        $fingerprint = hash('sha256', CanonicalJson::encode([
            'schema_reference' => 'payroll-health-overview-submission.v1',
            'environment' => $environment,
            'source_hash' => $sourceHash,
        ]));

        return [
            'submission' => 'health-overview-submission:' . $fingerprint,
            'xml_artifact' => 'health-overview-xml-artifact:' . $fingerprint,
            'pdf_artifact' => 'health-overview-pdf-artifact:' . $fingerprint,
        ];
    }

    public static function isdsAttachmentCatalogVersion(
        HealthInsurerIsdsAttachmentFormat $format,
    ): string
    {
        return match ($format) {
            HealthInsurerIsdsAttachmentFormat::Xml,
            HealthInsurerIsdsAttachmentFormat::TextPdf =>
                self::ISDS_ATTACHMENT_CATALOG_VERSION_PREFIX . $format->value,
            HealthInsurerIsdsAttachmentFormat::TextPdfAndXml,
            HealthInsurerIsdsAttachmentFormat::None => throw new \InvalidArgumentException(
                'Značku přílohy ISDS nese právě jeden soubor, XML nebo PDF.',
            ),
        };
    }

    private function today(): string
    {
        return PayrollSubmissionCalendar::today($this->clock->now());
    }

    private function isSchemaValidatedStatus(string $status): bool
    {
        return in_array($status, [
            'validated',
            'prepared',
            'ready',
            'submitted',
            'processing',
            'waiting_for_identity',
            'partially_accepted',
            'accepted',
            'rejected',
            'correction_required',
            'superseded',
            'cancelled_in_time',
        ], true);
    }
}
