<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission;

use MyInvoice\Repository\Payroll\PayrollSigningProfileRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Service\Payroll\Deadline\PayrollDeadlineOverviewService;
use MyInvoice\Service\Payroll\PayrollHistoricalPeriodService;
use MyInvoice\Service\Payroll\PayrollPredecessorObligationScope;
use MyInvoice\Service\Payroll\Submission\Eldp\EldpStatementService;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPredecessorGapService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPreparationGate;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionBridgeService;
use MyInvoice\Service\Payroll\Submission\Ozuspoj\OzuspojSubmissionService;
use MyInvoice\Service\Payroll\Submission\Registration\Change\PayrollRegistrationChangeDetectionService;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationSubmissionService;
use MyInvoice\Service\Payroll\Submission\Regzel\RegzelSubmissionBridgeService;
use MyInvoice\Service\Submission\Channel\Isds\IsdsTransportAvailabilityResolver;

/**
 * Jeden měsíční přehled pro účetní: co přesně vygenerovat a odeslat, kam,
 * jakou cestou, do kdy — a u toho, co odeslat nejde, PROČ.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * Proč tahle třída nic sama negeneruje ani neodesílá
 * ═══════════════════════════════════════════════════════════════════════════
 * Je to ČTECÍ skladač nad třemi existujícími prameny pravdy:
 *
 *   1. {@see PayrollSubmissionRepository::listOverview()} — obligace a jejich
 *      poslední podání za zvolené OBDOBÍ (`period_start`), tentýž dotaz, který
 *      používá záložka „Stav odeslání",
 *   2. {@see PayrollDeadlineOverviewService::itemsForWindow()} — odvody,
 *      checklist, registrační změny, roční vyúčtování a případy nemocenského
 *      pojištění za OKNO due_on = kalendářní měsíc, tentýž pramen jako panel
 *      zákonných termínů,
 *   3. {@see PayrollStatutoryAgendaCatalog} — ověřená matice schopností pro
 *      NEMPRI/HZUPN/ELDP/úrazové pojištění, kterou už používá záložka „Další
 *      povinnosti",
 *   4. {@see PayrollMonthlyAgendaDutyService} — měsíční agendové povinnosti,
 *      které ještě NEMAJÍ založené podání (JMHZ, přehled o platbě pojistného
 *      za každou pojišťovnu období). Bez nich přehled tvrdil „nemáte co dělat"
 *      právě tomu, kdo ještě nezačal.
 *
 * Kdyby si tahle třída data stavěla znovu, rozešla by se s panely, které nad
 * týmiž daty už existují — a účetní by dostala DRUHOU verzi pravdy o tom, co
 * je hotové.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * Proč se odsud neodesílá rovnou
 * ═══════════════════════════════════════════════════════════════════════════
 * Skutečné odeslání (náhled PVPOJ/pojišťovny, volba účtárny, Mobilní klíč,
 * dávkové potvrzení) žije v {@see \MyInvoice\Service\Payroll\Submission\Isds\PayrollIsdsSubmissionService},
 * {@see \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceIsdsSubmissionService}
 * a jejich frontendových panelech — hotové, otestované a bohatší, než co by
 * šlo znovu postavit tady. Tenhle přehled proto místo druhé kopie posílací
 * logiky vrací ODKAZ na existující záložku s předvyplněným obdobím; splňuje
 * to „tlačítko rovnou tam" doslova, jen bez zdvojení pěti set řádků logiky.
 *
 * Odkaz ale musí vést TAM, KDE TO JDE. U nemocenských hlášení vedl na „Stav
 * odeslání", což je obrazovka kanálu VREP/APEP — a tudy NEMPRI ani HZUPN
 * odeslat nejde. Odkaz proto míří na Nemocenské případy.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * Pravidlo pro `action.kind`
 * ═══════════════════════════════════════════════════════════════════════════
 * Každá položka nese PRÁVĚ JEDNU ze tří hodnot:
 *   `send`     — jde to odeslat (automatická brána nebo Mobilní klíč),
 *   `generate` — není to (ještě) vygenerované, nebo to vůbec není podání
 *                (platba, úkon v kartě zaměstnance) — odkaz vede tam, kde
 *                se to udělá,
 *   `manual`   — appka to poslat neumí, `reason` říká PROČ jednou větou.
 *
 * `done=true` navíc znamená, že už není co dělat — `kind` pak popisuje, co by
 * se dělalo, kdyby splněno nebylo (pro konzistenci dat), ale UI místo tlačítka
 * ukáže stav.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * „Splněno" = ODESLÁNO A PŘIJATÉ, ne založené a ne zrušené
 * ═══════════════════════════════════════════════════════════════════════════
 * `done` se odvozuje výhradně z fáze `fulfilled`
 * ({@see PayrollDeadlineAssessmentService}: přijaté podání nebo splněná
 * povinnost). Dřív se za splněnou počítala i fáze `cancelled` — jenže zrušené
 * podání povinnost NESPLNILO. Účetní, která podání zrušila, tak přehled
 * odškrtl a povinnost jí zmizela z očí přesně ve chvíli, kdy ji bylo potřeba
 * připravit znovu.
 *
 * `action.prepare` je nepovinný doplněk akce: nese, co přesně se má založit
 * (agenda, období, pojišťovna), aby tlačítko povinnost vyrobilo na jedno
 * kliknutí místo toho, aby uživatele poslalo obrazovku hledat. Skládá se
 * odsud, ale sestavuje ho
 * {@see PayrollMonthlyAgendaPreparationService} — tahle třída pořád nic
 * negeneruje.
 */
final readonly class PayrollMonthlyChecklistService
{
    public function __construct(
        private PayrollSubmissionRepository $submissions,
        private PayrollDeadlineOverviewService $deadlines,
        private PayrollDeadlineAssessmentService $assessments,
        private PayrollStatutoryAgendaCatalog $statutoryCatalog,
        private IsdsTransportAvailabilityResolver $transportAvailability,
        private PayrollMonthlyAgendaDutyService $agendaDuties,
        private ?JmhzPredecessorGapService $predecessorGaps = null,
        private ?PayrollAwaitingRunDutyService $awaitingRuns = null,
        private ?PayrollSigningProfileRepository $signingProfiles = null,
        // Závora přípravy měsíčního hlášení (období neskončilo, ročník nejde
        // sestavit). Volitelná jako ostatní rozšíření: bez ní se nic nezhasíná.
        private ?JmhzPreparationGate $jmhzGate = null,
        // Vypořádání povinností mimo vlastní podání (předchozí program,
        // hromadné oznámení pojišťovně) — tatáž pravidla jako hlídač termínů.
        private ?PayrollHistoricalPeriodService $historicalPeriods = null,
        private ?HealthInsuranceSubmissionService $healthNotifications = null,
        private ?PayrollObligationSubjectResolver $subjects = null,
    ) {}

    /**
     * @return array{
     *   environment:string,period:string,window:array{from:string,to:string},
     *   summary:array{total:int,send:int,generate:int,manual:int,done:int},
     *   items:list<array<string,mixed>>
     * }
     */
    public function checklist(
        int $supplierId,
        string $environment,
        string $period,
        ?int $userId = null,
    ): array {
        if ($supplierId <= 0) {
            throw new \InvalidArgumentException(
                'Firma měsíčního přehledu podání není platná.',
            );
        }
        if (!in_array($environment, ['production', 'test'], true)) {
            throw new \InvalidArgumentException(
                'Prostředí měsíčního přehledu podání musí být production nebo test.',
            );
        }
        [$periodStart, $periodEnd] = self::periodBounds($period);
        // Dostupnost ISDS transportu závisí jen na firmě a prostředí, ne na
        // konkrétním řádku — počítá se tu JEDNOU a dál se předává jako
        // parametr (třída je `readonly`, takže si to nemůže schovat do
        // vlastní mutovatelné vlastnosti).
        // Uživatel jde dovnitř kvůli osobnímu profilu Mobilního klíče — kdo si
        // ho uložil, odesílá datovkou, i když firma nemá vyplněné ID schránky.
        $transport = $this->transportAvailability->resolve($supplierId, $environment, $userId);
        $signingReady = $this->signingProfiles?->find($supplierId, $environment) !== null;

        $registered = self::withoutSettledRegistrations(
            $this->monthlyObligations($supplierId, $environment, $periodStart, $periodEnd),
        );
        $outsideHoz = $this->openHozOutsidePeriod($supplierId, $environment, $periodStart, $periodEnd);

        // Odchozí zprávy datové schránky k posledním podáním — JEDNÍM dotazem.
        // Z nich se čte skutečný kanál odeslaného podání a doložené doručení.
        $outboxes = $this->submissions->dispatchOutboxesBySubmission(
            $supplierId,
            $environment,
            array_values(array_filter(array_map(
                static fn (array $row): int => (int) ($row['latest_submission']['id'] ?? 0),
                [...$registered, ...$outsideHoz],
            ))),
        );

        $items = [
            ...$this->withUnfiledJmhzPreparation(
                $this->submissionRows(
                    $this->withSubjects(
                        $supplierId,
                        $this->withoutSettledElsewhere($supplierId, $environment, $registered),
                    ),
                    $transport,
                    $outboxes,
                    $environment,
                    $signingReady,
                ),
            ),
            ...array_map(
                static fn (array $row): array => $row + ['outside_period' => true],
                $this->submissionRows($outsideHoz, $transport, $outboxes, $environment, $signingReady),
            ),
            ...$this->agendaDutyRows($supplierId, $period, $registered, $transport, $environment, $signingReady),
            ...$this->deadlineRows($supplierId, $environment, $periodStart, $periodEnd),
            ...$this->predecessorJmhzRows($supplierId, $environment, $period),
            ...$this->awaitingRunRows($supplierId, $period, $transport, $environment, $signingReady),
        ];
        // Jednotný tvar řádku napříč prameny: podání a odchozí zprávu mají
        // jen řádky evidence, ostatní nesou prázdné hodnoty.
        $items = array_map(
            static fn (array $item): array => $item + [
                'outside_period' => false,
                'submission_id' => null,
                'dispatchable' => false,
                'send_blocked' => null,
                'dispatch_mode' => null,
                'dispatch_modes' => [],
                'dispatch' => null,
                'fulfilled_by_delivery' => false,
            ],
            $items,
        );
        usort(
            $items,
            static fn (array $a, array $b): int
                => [$a['done'], $a['due_on'], $a['source'], $a['agenda_label']]
                <=> [$b['done'], $b['due_on'], $b['source'], $b['agenda_label']],
        );

        $summary = ['total' => count($items), 'send' => 0, 'generate' => 0, 'manual' => 0, 'await' => 0, 'done' => 0];
        foreach ($items as $item) {
            if ($item['done'] === true) {
                ++$summary['done'];
                continue;
            }
            ++$summary[(string) $item['action']['kind']];
        }

        return [
            'environment' => $environment,
            'period' => $period,
            'suggested_period' => $this->suggestedPeriod($supplierId, $environment),
            'window' => ['from' => $periodStart, 'to' => $periodEnd],
            'summary' => $summary,
            'items' => $items,
        ];
    }

    /**
     * Povinnosti z evidence, které splnil někdo jiný než vlastní podání:
     * událost vyřízená předchozím programem
     * ({@see PayrollPredecessorObligationScope::storedObligationHandledByPredecessor()})
     * a oznámení pojišťovně pokryté odeslaným hromadným oznámením
     * ({@see HealthInsuranceSubmissionService::bulkNotifiedAmong()}). Tatáž
     * pravidla jako hlídač termínů; kdyby je tady přehled neznal, hlásil by
     * jako nesplněné to, o čem Termíny mlčí. Doplněk k evidenci (agendové
     * povinnosti) dál vychází z CELÉ evidence, filtr se týká jen výpisu.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withoutSettledElsewhere(int $supplierId, string $environment, array $rows): array
    {
        $startPeriod = $this->historicalPeriods?->startPeriod($supplierId);
        $bulkNotified = $this->healthNotifications?->bulkNotifiedAmong($supplierId, $environment, $rows) ?? [];

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => !PayrollPredecessorObligationScope::storedObligationHandledByPredecessor(
                $startPeriod,
                (string) ($row['source_event_type'] ?? ''),
                (string) $row['period_start'],
                (string) $row['due_on'],
                $row['latest_submission']['status'] ?? null,
            ) && !(
                ($row['source_event_type'] ?? null) === HealthInsuranceSubmissionService::SOURCE_EVENT_NOTIFICATION
                && isset($bulkNotified[(string) ($row['source_event_reference'] ?? '')])
            ),
        ));
    }

    /**
     * Přihláška zaměstnance zakládá při každém novém znění další povinnost
     * k téže události. V přehledu zůstává jen poslední; odmítnuté podání,
     * které už nic nedluží, vynechává totéž pravidlo jako fronta
     * ({@see PayrollSubmissionRepository::SETTLED_REJECTION_SQL}).
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function withoutSettledRegistrations(array $rows): array
    {
        $latest = [];
        foreach ($rows as $row) {
            if (self::isEmployeeRegistration((string) $row['agenda_code'])) {
                $event = (string) ($row['source_event_reference'] ?? '');
                $latest[$event] = max($latest[$event] ?? 0, (int) $row['id']);
            }
        }

        return array_values(array_filter(
            $rows,
            static function (array $row) use ($latest): bool {
                if (($row['rejection_settled'] ?? false) === true) {
                    return false;
                }
                $event = (string) ($row['source_event_reference'] ?? '');

                return $event === ''
                    || !self::isEmployeeRegistration((string) $row['agenda_code'])
                    || ($row['latest_submission']['status'] ?? null) !== 'cancelled_in_time'
                    || (int) $row['id'] === $latest[$event];
            },
        ));
    }

    private static function isEmployeeRegistration(string $agendaCode): bool
    {
        return in_array(
            PayrollDispatchCapabilityCatalog::canonical($agendaCode),
            [
                PayrollRegistrationSubmissionService::AGENDA_PREZEC,
                PayrollRegistrationSubmissionService::AGENDA_REGZEC,
            ],
            true,
        );
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withSubjects(int $supplierId, array $rows): array
    {
        if ($this->subjects === null || $rows === []) {
            return $rows;
        }
        foreach ($this->subjects->resolve($supplierId, $rows) as $index => $subject) {
            $rows[$index]['subject_label'] = $subject['subject_label'];
        }

        return $rows;
    }

    /** @return list<array<string,mixed>> */
    private function monthlyObligations(
        int $supplierId,
        string $environment,
        string $periodStart,
        string $periodEnd,
    ): array {
        $rows = [];
        $offset = 0;
        $limit = PayrollSubmissionRepository::LIST_MAX_LIMIT;
        do {
            $page = $this->submissions->listOverview(
                $supplierId, $environment, $periodStart, $periodEnd, $limit, $offset, null,
            );
            array_push($rows, ...$page['items']);
            $count = count($page['items']);
            $offset += $count;
        } while ($count === $limit && $offset < $page['total']);

        return self::currentMonthlyObligations($rows);
    }

    private static function currentMonthlyObligations(array $rows): array
    {
        $current = [];
        $activeOffices = [];
        $withdrawnOffices = [];
        foreach ($rows as $row) {
            $agenda = $row['agenda_code'];
            $subject = $row['subject_reference'];
            $monthly = JmhzSpecVersion::isMonthlyAgenda($agenda);
            $withdrawn = $row['status'] === 'cancelled'
                && ($row['latest_submission']['status'] ?? null) === 'cancelled_in_time'
                && ($row['latest_submission']['submission_kind'] ?? null) === 'regular'
                && ($row['latest_submission']['submitted_at'] ?? null) === null;
            if ($monthly && str_starts_with($subject, 'payroll_run:')) {
                $run = $agenda . ':' . explode(':office:', $subject, 2)[0];
                if ($withdrawn) {
                    if (($withdrawnOffices[$run][$subject]['id'] ?? 0) < $row['id']) {
                        $withdrawnOffices[$run][$subject] = $row;
                    }
                    continue;
                }
                $activeOffices[$run][$subject] = true;
            }
            if ($withdrawn && $agenda === HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW
                && str_starts_with($subject, 'payroll_run:')) {
                continue;
            }
            $current[] = $row;
        }
        foreach ($withdrawnOffices as $run => $offices) {
            if (isset($activeOffices[$run])) {
                foreach (array_diff_key($offices, $activeOffices[$run]) as $office) {
                    $current[] = $office;
                }
            }
        }

        return $current;
    }

    /**
     * Otevřené povinnosti hromadného oznámení pojišťovně (HOZ) z OKOLNÍCH
     * měsíců. Oznámení běží v osmidenních lhůtách od události, takže může
     * hořet i tehdy, když účetní pracuje na předchozím měsíci. Stránka Podání
     * má jedno období; tyhle řádky ho doplní, místo aby vedle něj stál druhý
     * výběr měsíce.
     *
     * @return list<array<string,mixed>>
     */
    private function openHozOutsidePeriod(
        int $supplierId,
        string $environment,
        string $periodStart,
        string $periodEnd,
    ): array {
        $from = (new \DateTimeImmutable($periodStart))->modify('-3 months')->format('Y-m-01');
        $to = (new \DateTimeImmutable($periodStart))->modify('+1 month')->format('Y-m-t');
        $rows = $this->submissions->listOverview(
            $supplierId,
            $environment,
            $from,
            $to,
            PayrollSubmissionRepository::LIST_MAX_LIMIT,
            0,
            PayrollAgendaGroupCatalog::GROUP_HEALTH,
        )['items'];

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool
                => PayrollDispatchCapabilityCatalog::canonical((string) $row['agenda_code'])
                    === HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION
                && !in_array((string) $row['status'], ['fulfilled', 'cancelled'], true)
                && ((string) $row['period_start'] < $periodStart || (string) $row['period_start'] > $periodEnd),
        ));
    }

    /**
     * Měsíc, na kterém má přehled otevřít: nejstarší s nesplněným měsíčním
     * hlášením (JMHZ, přehled o platbě, hromadné oznámení) za posledních
     * dvanáct měsíců, jinak předchozí měsíc — mzdy se podávají zpětně.
     */
    private function suggestedPeriod(int $supplierId, string $environment): string
    {
        $previous = new \DateTimeImmutable('first day of previous month');
        $oldest = $this->submissions->oldestOpenRegularPeriod(
            $supplierId,
            $environment,
            [
                JmhzSubmissionBridgeService::AGENDA_CODE,
                HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
                HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
            ],
            $previous->modify('-11 months')->format('Y-m-01'),
            $previous->format('Y-m-01'),
        );

        return $oldest ?? $previous->format('Y-m');
    }

    /**
     * Agendové povinnosti období: JMHZ, ELDP, OZUSPOJ, REGZEL, registrace
     * u ČSSZ, zdravotní agenda a PŘIPRAVENÁ nemocenská
     * hlášení — tentýž dotaz jako záložka „Stav odeslání", jen BEZ filtru na
     * jednu skupinu.
     *
     * ═══════════════════════════════════════════════════════════════════════
     * Proč se NEMPRI a HZUPN nekříží s pramenem `sickness_case`
     * ═══════════════════════════════════════════════════════════════════════
     * Prameny jsou disjunktní KONSTRUKCÍ, ne filtrem:
     *
     *   * povinnost v `payroll_obligations` u nemocenského hlášení vzniká až
     *     v {@see \MyInvoice\Service\Payroll\Submission\Sickness\SicknessSubmissionService::prepare()},
     *     takže sem se dostane jen PŘIPRAVENÉ podání,
     *   * {@see \MyInvoice\Service\Payroll\Deadline\PayrollDeadlineOverviewService}
     *     naopak případ s vyplněným `*_submission_id` přeskakuje, takže ze
     *     zdroje `sickness_case` přijdou jen NEPŘIPRAVENÁ.
     *
     * Dřív se sem NEMPRI a HZUPN vůbec nepouštěly. Připravené hlášení tím
     * z přehledu ZMIZELO: z termínů vypadlo (je připravené) a mezi povinnosti
     * se nedostalo (bylo vyfiltrované) — přesně ve chvíli, kdy zbýval jediný
     * krok, totiž odeslat ho.
     *
     * ═══════════════════════════════════════════════════════════════════════
     * ZRUŠENÉ podání zůstává mezi nesplněnými
     * ═══════════════════════════════════════════════════════════════════════
     * Řádek ve zrušeném stavu tenhle pramen vypisuje dál a `done` u něj je
     * `false` — povinnost zrušením nezanikla, jen se k ní musí vyrobit nový
     * dokument. Akce proto vede na PŘÍPRAVU, ne na odeslání; historie
     * zrušeného podání (spisová značka, důvod) zůstává na obrazovce agendy.
     *
     * ═══════════════════════════════════════════════════════════════════════
     * ODESLANÉ podání se o kanálu nepoučuje
     * ═══════════════════════════════════════════════════════════════════════
     * Když zpráva už odešla, nezáleží na tom, jakou cestu by aplikace nabídla
     * DNES — dřív tu u přehledu VZP odeslaného Mobilním klíčem svítila věta
     * „firma nemá datovou schránku". Odeslaný řádek proto ukáže kanál, kterým
     * zpráva SKUTEČNĚ odešla, a akci `await` (čeká se na doručení nebo na
     * výsledek), ne návod k odeslání.
     *
     * @param list<array<string,mixed>> $registered
     * @param array{automatic:bool,channel:string,reason:?string} $transport
     * @param array<int,array<string,mixed>> $outboxes
     * @return list<array<string,mixed>>
     */
    private function submissionRows(
        array $registered,
        array $transport,
        array $outboxes = [],
        string $environment = 'production',
        bool $signingReady = false,
    ): array {
        $rows = [];
        $gate = new PayrollDispatchGate();
        foreach ($registered as $row) {
            $channels = $gate->channels(
                (new PayrollDispatchCapabilityCatalog())->forAgenda((string) $row['agenda_code']),
                $environment,
                $signingReady,
            );
            $assessment = $this->assessments->assess(
                $row['earliest_submission_on'],
                $row['due_on'],
                $row['status'],
                $row['latest_submission']['status'] ?? null,
            );
            $done = $assessment->phase === 'fulfilled';
            $cancelled = $assessment->phase === 'cancelled';
            $generated = $row['latest_submission'] !== null && !$cancelled;
            $description = $this->submissionAgendaDescription(
                (string) $row['agenda_code'],
                (string) $row['subject_reference'],
                $transport,
            );
            $latestId = isset($row['latest_submission']['id'])
                ? (int) $row['latest_submission']['id']
                : null;
            $latestStatus = $row['latest_submission']['status'] ?? null;
            $outbox = $latestId === null ? null : ($outboxes[$latestId] ?? null);
            $dispatched = is_string($latestStatus)
                && in_array($latestStatus, self::DISPATCHED_STATUSES, true);
            $deliveryProof = PayrollSubmissionDeliveryProof::reason($outbox);
            if ($dispatched || $done) {
                $description['channel'] = self::dispatchedChannel(
                    $outbox,
                    $row['latest_submission']['channel'] ?? null,
                    $description['channel'],
                );
            } else {
                // JMHZ odejde frontou přes VREP, když je zvolený podpisový
                // certifikát — sloupec „Jakou cestou" nesmí tvrdit datovku.
                $description['channel'] = $this->plannedChannel(
                    (string) $row['agenda_code'],
                    $description['channel'],
                    $environment,
                    $signingReady,
                );
            }
            if ($dispatched && !$done) {
                $description['action'] = [
                    'kind' => 'await',
                    'label' => $outbox !== null && $deliveryProof === null
                        ? 'Čeká na doručení'
                        : 'Čeká na výsledek',
                    'path' => $description['tab_path'],
                    'reason' => null,
                ];
            }

            if ($latestStatus === 'rejected' && !$done) {
                $description['action'] = [
                    'kind' => 'generate',
                    'label' => 'Opravit odmítnuté podání',
                    'path' => $description['tab_path'],
                    'reason' => 'Úřad podání odmítl. Důvod najdete u podání; opravte údaj a podejte znovu.',
                ];
            }

            $sendBlocked = $dispatched || $done
                ? null
                : self::sendBlocked((string) $row['agenda_code'], $environment);
            if ($sendBlocked !== null && $description['action']['kind'] === 'send') {
                $description['action'] = [
                    ...$description['action'],
                    'kind' => 'manual',
                    'label' => 'Otevřít podání',
                    'reason' => $sendBlocked,
                ];
            }

            $rows[] = [
                'key' => 'submission:' . $row['id'],
                'send_blocked' => $sendBlocked,
                'submission_id' => $latestId,
                // Připravené podání, které jde odeslat frontou podání
                // (VREP u JMHZ, datová schránka u PPZ/HOZ) — klient podle toho
                // nabízí „Odeslat" přímo v přehledu.
                'dispatchable' => !$done
                    && $sendBlocked === null
                    && !$cancelled
                    && is_string($latestStatus)
                    && in_array($latestStatus, ['validated', 'prepared', 'ready'], true)
                    && (new PayrollDispatchCapabilityCatalog())
                        ->forAgenda((string) $row['agenda_code'])
                        ->isDispatchable(),
                // Kudy podání odejde frontou ve výchozím stavu a mezi čím
                // může účetní volit ({@see PayrollDispatchGate::channels()}) —
                // pro potvrzení „co → komu → jakou cestou".
                'dispatch_mode' => $channels['default'],
                'dispatch_modes' => $channels['modes'],
                'dispatch' => self::dispatchSummary($outbox),
                'fulfilled_by_delivery' => $done
                    && in_array($deliveryProof, ['delivered', 'receipt'], true)
                    && self::settlementPolicy()->settlesOnDelivery((string) $row['agenda_code']),
                'source' => 'submission',
                'agenda_code' => $row['agenda_code'],
                // Lidský název dodává frontend přes i18n z `agenda_code`
                // (viz `agendaLabel()` v panelu) — tohle pole se u agendových
                // povinností nečte, zůstává tu jen kvůli jednotnému tvaru
                // řádku napříč prameny.
                'agenda_label' => $row['agenda_code'],
                'subject' => $row['subject_label'] ?? PayrollObligationSubjectFormatter::humanSubject(
                    (string) $row['agenda_code'],
                    (string) $row['subject_reference'],
                ),
                // Přihláška patří ke dni nástupu, ne k měsíci: její období
                // začíná prvním dnem, kdy ji lze podat.
                'period' => self::isEmployeeRegistration((string) $row['agenda_code'])
                    ? null
                    : substr($row['period_start'], 0, 7),
                'earliest_submission_on' => $row['earliest_submission_on'],
                'due_on' => $row['due_on'],
                'phase' => $assessment->phase,
                'days_to_due' => $assessment->daysToDue,
                'is_overdue' => $assessment->isOverdue,
                'status' => $row['latest_submission']['status'] ?? $row['status'],
                'document' => $description['document'],
                'recipient' => self::withApplicable($description['recipient']),
                'channel' => self::withApplicable($description['channel']),
                'done' => $done,
                'action' => $done || $generated
                    ? self::withoutPreparation($description['action'])
                    : self::withoutPreparation([
                        'kind' => 'generate',
                        'label' => $cancelled
                            ? 'Připravit znovu'
                            : 'Připravit podání',
                        'path' => $description['tab_path'],
                        // Zrušené podání povinnost nesplnilo. Bez téhle věty
                        // vypadá řádek jako chyba („vždyť jsem to zrušil"),
                        // místo aby řekl, co po zrušení zbývá udělat.
                        'reason' => $cancelled
                            ? 'Podání bylo zrušeno, povinnost tím ale nezanikla'
                                . '; připravte a odešlete nové.'
                            : null,
                    ]),
            ];
        }

        return $rows;
    }

    /**
     * Hlášení JMHZ za PŘEVZATÝ měsíc, které nikdo nepodal (Q15-17). MyÚčto
     * převzatý měsíc nepočítá, takže mu nevznikne ani `agenda_duty`; bez
     * tohohle řádku Měsíční přehled tvrdil „žádná otevřená položka", přestože
     * lhůta dávno uplynula. Pravidlo drží {@see JmhzPredecessorGapService}.
     *
     * @return list<array<string,mixed>>
     */
    private function predecessorJmhzRows(int $supplierId, string $environment, string $period): array
    {
        if ($this->predecessorGaps === null) {
            return [];
        }
        $rows = [];
        foreach ($this->predecessorGaps->missing($supplierId, $environment, $period) as $gap) {
            [$year, $month] = explode('-', $gap['period']);
            $label = (int) $month . '/' . $year;
            $rows[] = [
                'key' => 'predecessor_jmhz:' . $gap['period'],
                'source' => 'predecessor_jmhz',
                'agenda_code' => JmhzSubmissionBridgeService::AGENDA_CODE,
                'agenda_label' => JmhzSubmissionBridgeService::AGENDA_CODE,
                'subject' => 'převzatý měsíc – hlášení nebylo podáno',
                'period' => $gap['period'],
                'earliest_submission_on' => $gap['earliest_submission_on'],
                'due_on' => $gap['due_on'],
                'phase' => $gap['phase'],
                'days_to_due' => $gap['days_to_due'],
                'is_overdue' => $gap['is_overdue'],
                'status' => 'open',
                'document' => ['format' => 'XML (JMHZ, jednotné měsíční hlášení zaměstnavatele)', 'note' => ''],
                'recipient' => self::withApplicable(['label' => 'ČSSZ', 'note' => '']),
                'channel' => self::withApplicable([
                    'label' => null,
                    'note' => 'Podává program, který mzdy za měsíc zpracoval.',
                ]),
                'done' => false,
                'action' => [
                    'kind' => 'manual',
                    'label' => 'Otevřít podání předchozím programem',
                    'path' => '/payroll/submissions/jmhz',
                    // Hlášení, které předchozí program připravil a odeslání nezaznamenal, mohlo
                    // odejít mimo něj (XML na ePortálu ČSSZ). Výzva k podání by vedla k druhému
                    // řádnému hlášení, které ČSSZ zamítne; proto nejdřív ověřit.
                    'reason' => $gap['prepared_not_sent']
                        ? sprintf(
                            'Hlášení za %s není v historii jako odeslané. Předchozí mzdový program ho připravil, ale nemá '
                            . 'záznam o odeslání ani doručenku; mohlo se podat mimo něj, typicky jako XML na ePortálu ČSSZ. '
                            . 'Než ho podáte, ověřte na ePortálu ČSSZ nebo v datové schránce, zda ho ČSSZ nemá. Bylo-li podané, '
                            . 'potvrďte to v oddílu Podání předchozím programem tlačítkem Potvrdit podání mimo MyÚčto. Jinak ho '
                            . 'podejte z předchozího programu; MyÚčto měsíc nepočítá, takže hlášení nepřipraví.',
                            $label,
                        )
                        : sprintf(
                            'Hlášení za %s nebylo podáno. Měsíc zpracoval předchozí mzdový program a MyÚčto ho '
                            . 'nepočítá, takže hlášení nepřipraví. Podejte ho z předchozího programu. Když už '
                            . 'odešlo, nahrajte odeslané hlášení (XML) v Mzdy → Zaměstnanci → Importy → JMHZ nebo zopakujte převod '
                            . 's novým exportem; MyÚčto ho pak bude evidovat jako podané.',
                            $label,
                        ),
                ],
            ];
        }

        return $rows;
    }

    /**
     * Měsíc vedení mezd bez schváleného běhu (C-2). Povinnosti JMHZ a přehledů
     * o platbě pojistného vzniknou až ze schváleného běhu, do té doby o nich
     * přehled mlčel a tvrdil „žádná otevřená položka". Pravidlo drží
     * {@see PayrollAwaitingRunDutyService}.
     *
     * @return list<array<string,mixed>>
     */
    private function awaitingRunRows(
        int $supplierId,
        string $period,
        array $transport = ['automatic' => false, 'channel' => 'manual_upload', 'reason' => null],
        string $environment = 'production',
        bool $signingReady = false,
    ): array {
        if ($this->awaitingRuns === null) {
            return [];
        }
        // Cesta odeslání je známá už teď: stejná jako u připraveného hlášení.
        // Dřív tu sloupec „Jakou cestou" říkal „neznámo".
        $channel = $this->plannedChannel(
            PayrollAwaitingRunDutyService::agendaCode(),
            $this->submissionAgendaDescription(PayrollAwaitingRunDutyService::agendaCode(), 'payroll_run:0', $transport)['channel'],
            $environment,
            $signingReady,
        );
        $rows = [];
        foreach ($this->awaitingRuns->missing($supplierId, $period) as $gap) {
            [$year, $month] = explode('-', $gap['period']);
            $rows[] = [
                'key' => 'awaiting_run:' . $gap['period'],
                'source' => 'awaiting_run',
                'agenda_code' => PayrollAwaitingRunDutyService::agendaCode(),
                'agenda_label' => PayrollAwaitingRunDutyService::agendaCode(),
                'subject' => sprintf('čeká na schválený mzdový běh (%d vztahů)', $gap['employment_count']),
                'period' => $gap['period'],
                'earliest_submission_on' => $gap['earliest_submission_on'],
                'due_on' => $gap['due_on'],
                'phase' => $gap['phase'],
                'days_to_due' => $gap['days_to_due'],
                'is_overdue' => $gap['is_overdue'],
                'status' => 'pending',
                'document' => ['format' => 'XML (JMHZ, jednotné měsíční hlášení zaměstnavatele)', 'note' => ''],
                'recipient' => self::withApplicable(['label' => 'ČSSZ a zdravotní pojišťovny', 'note' => '']),
                'channel' => self::withApplicable($channel),
                'done' => false,
                'action' => [
                    'kind' => 'generate',
                    'label' => 'Otevřít mzdový běh',
                    'path' => '/payroll/runs?period=' . $gap['period'],
                    'reason' => sprintf(
                        'Za %d/%s ještě není schválený mzdový běh. Hlášení JMHZ i přehledy o platbě pojistného '
                        . 'pro zdravotní pojišťovny vzniknou z jeho schválení. Lhůta pro JMHZ je od %s do %s.',
                        (int) $month,
                        $year,
                        (new \DateTimeImmutable($gap['earliest_submission_on']))->format('j. n. Y'),
                        (new \DateTimeImmutable($gap['due_on']))->format('j. n. Y'),
                    ),
                    'prepare' => null,
                ],
            ];
        }

        return $rows;
    }

    /**
     * Měsíční agendové povinnosti, ke kterým v evidenci ještě NENÍ řádek.
     *
     * Doplněk k {@see self::submissionRows()} nad TOUTÉŽ stránkou evidence —
     * disjunktnost proto neplyne z filtru, ale z toho, že jeden pramen vypisuje
     * existující řádky a druhý ty chybějící. Podrobně
     * {@see PayrollMonthlyAgendaDutyService}.
     *
     * Prostředí se sem ZÁMĚRNĚ nepředává. Povinnost vzniká ze schváleného
     * mzdového běhu, a ten prostředí nemá — zákon nezajímá, jestli si účetní
     * podání zkoušela na testu. Přepínač test/ostré tedy povinnost schovat
     * nemůže; ovlivňuje jen to, ve kterém prostředí se hledá už založené
     * podání, protože `$registered` je čtené právě za jedno prostředí.
     * Zkušební podání na testu tak ostrou povinnost neodškrtne.
     *
     * @param list<array<string,mixed>> $registered
     * @param array{automatic:bool,channel:string,reason:?string} $transport
     * @return list<array<string,mixed>>
     */
    private function agendaDutyRows(
        int $supplierId,
        string $period,
        array $registered,
        array $transport,
        string $environment = 'production',
        bool $signingReady = false,
    ): array {
        $rows = [];
        foreach ($this->agendaDuties->unprepared(
            $supplierId,
            $period,
            array_map(
                static fn (array $row): array => [
                    'agenda_code' => (string) $row['agenda_code'],
                    'subject_reference' => (string) $row['subject_reference'],
                ],
                $registered,
            ),
        ) as $duty) {
            $agendaCode = (string) $duty['agenda_code'];
            // Popis (formát, příjemce, kanál) je TÝŽ jako u povinnosti, která
            // už řádek má — jinak by se stejná agenda popisovala dvakrát jinak
            // podle toho, jestli se na ni už kliklo.
            $description = $this->submissionAgendaDescription(
                $agendaCode,
                $duty['insurer_code'] === null
                    ? 'payroll_run:' . $duty['run_id']
                    : 'payroll_run:' . $duty['run_id'] . ':' . $duty['insurer_code'],
                $transport,
            );

            $action = [
                'kind' => 'generate',
                'label' => 'Připravit',
                'path' => $description['tab_path'],
                'reason' => null,
                // Tohle je ten rozdíl proti pouhému odkazu: klient volá
                // přípravu rovnou pro tuhle agendu, tohle období a tuhle
                // pojišťovnu, a teprve pak otevře `path` s hotovým
                // podáním.
                'prepare' => [
                    'agenda_code' => $agendaCode,
                    'period' => $duty['period'],
                    'insurer_code' => $duty['insurer_code'],
                ],
            ];

            $rows[] = [
                'key' => $duty['key'],
                'send_blocked' => self::sendBlocked($agendaCode, $environment),
                'source' => 'agenda_duty',
                'agenda_code' => $agendaCode,
                'agenda_label' => $agendaCode,
                'subject' => $duty['subject'],
                'period' => $duty['period'],
                'earliest_submission_on' => $duty['earliest_submission_on'],
                'due_on' => $duty['due_on'],
                'phase' => $duty['phase'],
                'days_to_due' => $duty['days_to_due'],
                'is_overdue' => $duty['is_overdue'],
                'status' => 'not_prepared',
                'document' => $description['document'],
                'recipient' => self::withApplicable($description['recipient']),
                'channel' => self::withApplicable($this->plannedChannel(
                    $agendaCode,
                    $description['channel'],
                    $environment,
                    $signingReady,
                )),
                'done' => false,
                'action' => $agendaCode === JmhzSubmissionBridgeService::AGENDA_CODE
                    ? $this->withJmhzGate($action)
                    : $action + ['prepare_blocked' => null],
            ];
        }

        return $rows;
    }

    /**
     * Povinnost JMHZ v evidenci, ke které ještě NEVZNIKLO podání.
     *
     * Vznikne, když se příprava zastaví až na katalogu kontrol: povinnost se
     * eviduje dřív než zmrazené podání. Řádek pak říkal „Otevřeno" a posílal
     * na záložku JMHZ, která posílala zpátky sem. Nabízí proto TUTÉŽ přípravu
     * jako povinnost bez evidence a pravdivý stav „Nepřipraveno"; příprava
     * povinnost převezme ({@see JmhzSubmissionBridgeService}).
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withUnfiledJmhzPreparation(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if ($row['agenda_code'] !== JmhzSubmissionBridgeService::AGENDA_CODE
                || $row['submission_id'] !== null
                || $row['done'] === true
                || $row['status'] !== 'open'
                || !is_string($row['period'] ?? null)
            ) {
                continue;
            }
            $rows[$index]['status'] = 'not_prepared';
            $rows[$index]['action'] = $this->withJmhzGate([
                'kind' => 'generate',
                'label' => 'Připravit',
                'path' => $row['action']['path'] ?? null,
                'reason' => null,
                'prepare' => [
                    'agenda_code' => JmhzSubmissionBridgeService::AGENDA_CODE,
                    'period' => $row['period'],
                    'insurer_code' => null,
                ],
            ]);
        }

        return $rows;
    }

    /**
     * Doplní k přípravě měsíčního hlášení důvod, proč ji teď spustit nejde
     * ({@see JmhzPreparationGate}). Klient podle `prepare_blocked` tlačítka
     * zneaktivní a větu ukáže u řádku; jinak by účetní klikla a dostala chybu.
     *
     * @param array<string,mixed> $action
     * @return array<string,mixed>
     */
    private function withJmhzGate(array $action): array
    {
        $period = $action['prepare']['period'] ?? null;
        $blocked = is_string($period) ? $this->jmhzGate?->blocked($period . '-01') : null;
        $action['prepare_blocked'] = $blocked;
        if ($blocked !== null) {
            $action['reason'] = $blocked['message'];
        }

        return $action;
    }

    /**
     * Kudy podání agendy odejde, dokud neodešlo: tatáž volba jako při odeslání
     * frontou ({@see PayrollDispatchGate::channels()}). Jedno místo pro řádek
     * s připraveným podáním, povinnost bez podání i měsíc čekající na běh,
     * aby tentýž řádek neuváděl v jednom stavu datovou schránku a v jiném VREP.
     *
     * @param array{label:?string,note:string} $fallback popis kanálu agendy
     * @return array{label:?string,note:string}
     */
    private function plannedChannel(string $agendaCode, array $fallback, string $environment, bool $signingReady): array
    {
        $channels = (new PayrollDispatchGate())->channels(
            (new PayrollDispatchCapabilityCatalog())->forAgenda($agendaCode),
            $environment,
            $signingReady,
        );

        return str_starts_with($channels['default'], 'vrep_')
            ? ['label' => self::VREP_CHANNEL_LABEL, 'note' => '']
            : $fallback;
    }

    /**
     * Stavy podání, ve kterých zpráva už odešla a čeká se na doručení nebo na
     * výsledek úřadu.
     */
    private const DISPATCHED_STATUSES = ['submitted', 'processing', 'waiting_for_identity'];

    /** Proč podání agendy ve zvoleném prostředí odeslat nejde, i když ho připravit lze. */
    private static function sendBlocked(string $agendaCode, string $environment): ?string
    {
        $capability = (new PayrollDispatchCapabilityCatalog())->forAgenda($agendaCode);

        return $capability->isDispatchable()
            ? PayrollDispatchGate::environmentReason($capability, $environment)
            : null;
    }

    private const REGISTRATION_TAB = '/payroll/submissions/registration_a1';

    private const VREP_CHANNEL_LABEL = 'VREP ČSSZ (podpisový certifikát)';

    private static function settlementPolicy(): PayrollSubmissionSettlementPolicy
    {
        return new PayrollSubmissionSettlementPolicy(new PayrollDispatchCapabilityCatalog());
    }

    /**
     * Kanál, kterým zpráva SKUTEČNĚ odešla. Odchozí fronta existuje jen
     * u datové schránky, podání přes VREP nese kanál samo; jinak zůstává
     * popis agendy, ale bez poznámky o tom, jak by se odesílalo dnes.
     *
     * @param array<string,mixed>|null $outbox
     * @param array{label:?string,note:string} $fallback
     * @return array{label:?string,note:string}
     */
    private static function dispatchedChannel(?array $outbox, mixed $submissionChannel, array $fallback): array
    {
        if ($outbox !== null) {
            return ['label' => 'datová schránka', 'note' => ''];
        }
        if (is_string($submissionChannel) && str_starts_with($submissionChannel, 'vrep_')) {
            return ['label' => self::VREP_CHANNEL_LABEL, 'note' => ''];
        }

        return ['label' => $fallback['label'], 'note' => ''];
    }

    /**
     * Stav odchozí zprávy datové schránky pro řádek — klient podle něj
     * nabízí „Načíst doručenky" a ukazuje, kdy zpráva dorazila.
     *
     * @param array<string,mixed>|null $outbox
     * @return array{outbox_id:int,dispatch_state:string,delivered_at:?string,has_receipt:bool,delivery_proof:?string}|null
     */
    private static function dispatchSummary(?array $outbox): ?array
    {
        if ($outbox === null) {
            return null;
        }

        return [
            'outbox_id' => (int) $outbox['id'],
            'dispatch_state' => (string) $outbox['dispatch_state'],
            'delivered_at' => isset($outbox['delivered_at']) ? (string) $outbox['delivered_at'] : null,
            'has_receipt' => ($outbox['receipt_document_id'] ?? null) !== null,
            'delivery_proof' => PayrollSubmissionDeliveryProof::reason($outbox),
        ];
    }

    /**
     * `prepare` je nepovinný doplněk, ale tvar řádku musí být jednotný napříč
     * prameny — jinak by klient musel u každé položky hádat, jestli klíč
     * existuje.
     *
     * @param array{kind:string,label:string,path:?string,reason:?string} $action
     * @return array<string,mixed>
     */
    private static function withoutPreparation(array $action): array
    {
        return $action + ['prepare' => null, 'prepare_blocked' => null];
    }

    /**
     * Odvody, checklist, registrační změny, roční vyúčtování a nemocenské
     * případy — okno je KALENDÁŘNÍ MĚSÍC podle DUE_ON, ne podle období, ke
     * kterému se povinnost vztahuje. Tyhle prameny (na rozdíl od agendových
     * povinností výš) nejsou vázané na jedno mzdové období: lhůta u člověka
     * nebo splatnost odvodu může padnout do vybraného měsíce, i když se týká
     * jiného mzdového běhu.
     *
     * @return list<array<string,mixed>>
     */
    private function deadlineRows(
        int $supplierId,
        string $environment,
        string $periodStart,
        string $periodEnd,
    ): array {
        $period = substr($periodStart, 0, 7);
        $rows = [];
        foreach ($this->deadlines->itemsForWindow(
            $supplierId,
            $environment,
            $periodStart,
            $periodEnd,
        ) as $item) {
            $source = (string) $item['source'];
            if ($source === 'submission') {
                // Pokryto bohatší cestou v submissionRows(); viz docblock.
                continue;
            }
            $description = match ($source) {
                'levy' => $this->levyDescription($item),
                'checklist' => $this->checklistDescription($item),
                'registration_change' => $this->registrationChangeDescription($item),
                'tax_statement' => $this->taxStatementDescription($item),
                'sickness_case' => $this->sicknessCaseDescription($item, $period),
                default => throw new \LogicException(
                    'Neznámý pramen mzdového termínu: ' . $source,
                ),
            };
            $rows[] = [
                'key' => $source . ':' . $item['reference'],
                'source' => $source,
                'agenda_code' => $description['agenda_code'],
                'agenda_label' => $description['agenda_label'],
                'subject' => $item['subject'],
                'period' => $item['period'],
                'due_on' => $item['due_on'],
                'phase' => $item['phase'],
                'days_to_due' => $item['days_to_due'],
                'is_overdue' => $item['is_overdue'],
                'status' => $description['status'],
                'document' => $description['document'],
                'recipient' => self::withApplicable($description['recipient']),
                'channel' => self::withApplicable($description['channel']),
                'done' => false,
                'action' => self::withoutPreparation($description['action']),
            ];
        }

        return $rows;
    }

    /**
     * Popis konkrétní agendové povinnosti (formát, příjemce, kanál, akce).
     *
     * Statická data tu smí být jen tam, kde jsou OVĚŘENÁ přímo v kódu agendy
     * (viz odkazy v jednotlivých větvích) — dvě agendy (JMHZ, zdravotní) mají
     * kanál DYNAMICKÝ podle {@see IsdsTransportAvailabilityResolver}, tedy
     * bez toho, aby se dal předem napsat jako řetězec. Neznámý `agendaCode`
     * (starý/legacy kód bez živého generátoru) dostane poctivé „neznámo",
     * ne smyšlený popis.
     *
     * @param array{automatic:bool,channel:string,reason:?string} $transport
     * @return array{
     *   document:array{format:?string,note:string},
     *   recipient:array{label:?string,note:string},
     *   channel:array{label:?string,note:string},
     *   action:array{kind:string,label:string,path:?string,reason:?string},
     *   tab_path:?string
     * }
     */
    private function submissionAgendaDescription(
        string $agendaCode,
        string $subjectReference,
        array $transport,
    ): array {
        return match ($agendaCode) {
            // Odesílací cesta: {@see \MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzIsdsSubmissionService}.
            JmhzSubmissionBridgeService::AGENDA_CODE => $this->isdsAgendaDescription(
                'XML (JMHZ, jednotné měsíční hlášení zaměstnavatele)',
                'ČSSZ',
                '/payroll/submissions/jmhz',
                $transport,
            ),
            // Nemocenská hlášení: kanál ISDS je doložený až do tvaru zprávy
            // ({@see \MyInvoice\Service\Payroll\Submission\Sickness\SicknessChannelCatalog})
            // a odesílá se z karty případu
            // ({@see \MyInvoice\Service\Payroll\Submission\Sickness\SicknessSubmissionService::enqueueDataBox()}).
            // VREP/APEP je pro ně druhý kanál (Class CSSZ_NEM_PRI), ale jejich
            // protokol se zapisuje u případu, takže odkaz vede na Nemocenské
            // případy, ne na „Stav odeslání".
            'NEMPRI', 'HZUPN' => $this->isdsAgendaDescription(
                'XML (' . $agendaCode . ', hlášení zaměstnavatele o dávce nemocenského pojištění)',
                'ČSSZ (nebo místně příslušná OSSZ)',
                '/payroll/submissions/sickness',
                $transport,
            ),
            // {@see EldpStatementService} — „Odesílá člověk, ne tahle
            // služba": kanál `other`, žádný transport na to nesahá.
            EldpStatementService::AGENDA_CODE => [
                'document' => ['format' => 'XML (evidenční list důchodového pojištění)', 'note' => ''],
                'recipient' => ['label' => 'ČSSZ', 'note' => ''],
                'channel' => ['label' => null, 'note' => 'Aplikace XML sestaví a zvaliduje, ale odeslání nemá zapojené.'],
                'action' => [
                    'kind' => 'manual',
                    'label' => 'Otevřít evidenční listy',
                    'path' => '/payroll/submissions/eldp',
                    'reason' => 'Aplikace evidenční list jen sestaví; odešlete ho ručně datovou schránkou nebo přes VREP.',
                ],
                'tab_path' => '/payroll/submissions/eldp',
            ],
            // {@see OzuspojSubmissionService} — kanál `vrep_apep`, adaptér
            // pro automatické odeslání zatím nevznikl.
            OzuspojSubmissionService::AGENDA_CODE => [
                'document' => ['format' => 'XML (oznámení záměru uplatňovat slevu / jeho skončení)', 'note' => ''],
                'recipient' => ['label' => 'ČSSZ', 'note' => ''],
                'channel' => ['label' => null, 'note' => 'VREP/APEP ČSSZ přijímá, appka pro něj ale nemá odesílací adaptér.'],
                'action' => [
                    'kind' => 'manual',
                    'label' => 'Otevřít záměr slevy',
                    'path' => '/payroll/submissions/discount_intents',
                    'reason' => 'XML se v appce připraví, odešlete ho ručně datovou schránkou nebo přes VREP/APEP.',
                ],
                'tab_path' => '/payroll/submissions/discount_intents',
            ],
            // {@see RegzelSubmissionBridgeService} — kanál je explicitně
            // `manual_upload`.
            RegzelSubmissionBridgeService::AGENDA_CODE => [
                'document' => ['format' => 'XML (REGZELDOPL, doplňující věta registrace zaměstnavatele)', 'note' => ''],
                'recipient' => ['label' => 'ČSSZ', 'note' => ''],
                'channel' => ['label' => null, 'note' => 'Kanál je ručně nahrávaný (manual_upload).'],
                'action' => [
                    'kind' => 'manual',
                    'label' => 'Otevřít REGZEL',
                    'path' => '/payroll/submissions/regzel',
                    'reason' => 'XML si aplikace jen připraví ke stažení; nahrajte ho ručně do datové schránky.',
                ],
                'tab_path' => '/payroll/submissions/regzel',
            ],
            PayrollRegistrationSubmissionService::AGENDA_PREZEC,
            PayrollRegistrationSubmissionService::AGENDA_REGZEC => [
                'document' => ['format' => 'XML (registrace zaměstnance u ČSSZ)', 'note' => ''],
                'recipient' => ['label' => 'ČSSZ', 'note' => ''],
                'channel' => ['label' => self::VREP_CHANNEL_LABEL, 'note' => ''],
                'action' => [
                    'kind' => 'send',
                    'label' => 'Otevřít přihlášky zaměstnanců',
                    'path' => self::REGISTRATION_TAB,
                    'reason' => null,
                ],
                'tab_path' => self::REGISTRATION_TAB,
            ],
            // Prvotní registrace zaměstnavatele nemá datovou větu ani XSD.
            PayrollRegistrationSubmissionService::AGENDA_EMPLOYER_REGISTRATION => [
                'document' => ['format' => null, 'note' => ''],
                'recipient' => ['label' => 'ČSSZ', 'note' => ''],
                'channel' => ['label' => null, 'note' => 'Podává se na místně příslušné OSSZ.'],
                'action' => [
                    'kind' => 'manual',
                    'label' => 'Otevřít REGZEL',
                    'path' => '/payroll/submissions/regzel',
                    'reason' => 'První přihlášku zaměstnavatele podejte na místně příslušné OSSZ; MyÚčto hlídá jen lhůtu.',
                ],
                'tab_path' => '/payroll/submissions/regzel',
            ],
            // {@see HealthInsuranceSubmissionService} — odesílací cesta
            // {@see \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceIsdsSubmissionService}.
            HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
            HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW => $this->isdsAgendaDescription(
                'XML nebo PDF podle toho, co pojišťovna přijímá',
                PayrollObligationSubjectFormatter::humanSubject($agendaCode, $subjectReference)
                    ?? 'zdravotní pojišťovna zaměstnance',
                '/payroll/submissions/health',
                $transport,
            ),
            default => [
                'document' => ['format' => null, 'note' => 'Neznámo; aplikace pro tuhle agendu nemá ověřený generátor.'],
                'recipient' => ['label' => null, 'note' => ''],
                'channel' => ['label' => null, 'note' => ''],
                'action' => [
                    'kind' => 'manual',
                    'label' => 'Otevřít podání',
                    'path' => '/payroll/submissions/other',
                    'reason' => 'Aplikace pro tuhle agendu nemá ověřenou cestu generování ani odeslání; ověřte ručně.',
                ],
                'tab_path' => '/payroll/submissions/other',
            ],
        };
    }

    /**
     * Společný tvar pro agendy s dynamickým ISDS transportem (JMHZ, zdravotní).
     *
     * Dostupnost se počítá JEDNOU za firmu a prostředí v {@see self::checklist()}
     * a sem se předává parametrem — resolver na konkrétním řádku vůbec
     * nezávisí, takže by bylo zbytečné (a u `readonly` třídy nemožné bez
     * druhé pomocné třídy) volat ho znovu pro každou položku.
     *
     * @param array{automatic:bool,channel:string,reason:?string} $transport
     * @return array{
     *   document:array{format:?string,note:string},
     *   recipient:array{label:?string,note:string},
     *   channel:array{label:?string,note:string},
     *   action:array{kind:string,label:string,path:?string,reason:?string},
     *   tab_path:?string
     * }
     */
    private function isdsAgendaDescription(
        string $format,
        ?string $recipient,
        string $tabPath,
        array $transport,
    ): array {
        return [
            'document' => ['format' => $format, 'note' => ''],
            'recipient' => ['label' => $recipient, 'note' => ''],
            'channel' => [
                'label' => match ($transport['channel']) {
                    'gateway' => 'datová schránka, odesílací brána',
                    'mobile_key' => 'datová schránka, Mobilní klíč',
                    default => 'datová schránka',
                },
                // Odeslat datovkou jde vždy: jménem a heslem nebo SMS kódem
                // se účetní přihlásí bez čehokoli uloženého. Brána a uložený
                // profil Mobilního klíče jsou jen pohodlnější cesty.
                'note' => $transport['automatic'] || $transport['channel'] === 'mobile_key'
                    ? ''
                    : 'Způsob přihlášení k datové schránce zvolíte při odeslání.',
            ],
            'action' => ['kind' => 'send', 'label' => 'Odeslat', 'path' => $tabPath, 'reason' => null],
            'tab_path' => $tabPath,
        ];
    }

    /** @param array<string,mixed> $item */
    private function levyDescription(array $item): array
    {
        $kind = (string) $item['title'];
        $label = match ($kind) {
            'social_insurance' => 'Sociální pojištění (odvod)',
            'health_insurance' => 'Zdravotní pojištění (odvod)',
            'advance_tax' => 'Záloha na daň z příjmů ze závislé činnosti',
            'withholding_tax' => 'Srážková daň',
            'statutory_insurance' => 'Zákonné pojištění odpovědnosti zaměstnavatele (úrazové)',
            default => $kind,
        };
        $note = $kind === 'statutory_insurance'
            ? 'Čtvrtletní platba: aplikace ji spočítá, ale nikam ji neodesílá; jde jen o úhradu.'
            : '';

        return [
            'agenda_code' => $kind,
            'agenda_label' => $label,
            'status' => 'open',
            'document' => ['format' => null, 'note' => 'Bez dokumentu: jde o platbu, ne o podání.' . ($note !== '' ? ' ' . $note : '')],
            'recipient' => ['label' => (string) $item['subject'], 'note' => ''],
            'channel' => ['label' => 'bankovní převod', 'note' => 'ABO/SEPA export v modulu Platby.'],
            'action' => [
                'kind' => 'generate',
                'label' => 'Otevřít platby',
                'path' => $item['path'],
                'reason' => null,
            ],
        ];
    }

    /**
     * `$item['title']` nese `item_key` — {@see PayrollDeadlineOverviewService::checklistItems()}
     * ho posílá pod klíčem `title`, ne `item_key`.
     *
     * @param array<string,mixed> $item
     */
    private function checklistDescription(array $item): array
    {
        if ((string) $item['title'] === 'eldp_submission') {
            $description = $this->submissionAgendaDescription(
                EldpStatementService::AGENDA_CODE,
                '',
                ['automatic' => false, 'channel' => 'other', 'reason' => null],
            );
            $query = [
                'person' => (int) $item['employee_id'],
                'employment' => (int) $item['employment_id'],
            ];
            if (!empty($item['employment_end_date'])) {
                $query['year'] = (int) substr((string) $item['employment_end_date'], 0, 4);
            }
            $description['action']['path'] .= '?' . http_build_query($query);

            return $description + [
                'agenda_code' => (string) $item['title'],
                'agenda_label' => (string) $item['title'],
                'status' => 'pending',
            ];
        }

        $path = (string) $item['title'] === 'termination_document'
            ? '/payroll/people?' . http_build_query([
                'person' => (int) $item['employee_id'],
                'employment' => (int) $item['employment_id'],
                'panel' => 'exit_documents',
            ])
            : $item['path'];

        return [
            'agenda_code' => (string) $item['title'],
            'agenda_label' => (string) $item['title'],
            'status' => 'pending',
            'document' => ['format' => null, 'note' => 'Úkon v kartě zaměstnance, ne samostatné podání.'],
            // Úkon v kartě zaměstnance nikam neodchází — příjemce jako pojem
            // na něj nesedí, ne že bychom ho neznali.
            'recipient' => ['label' => null, 'note' => '', 'applicable' => false],
            'channel' => ['label' => null, 'note' => 'Vyřídí se v kartě zaměstnance.'],
            'action' => [
                'kind' => 'generate',
                'label' => 'Otevřít kartu zaměstnance',
                'path' => $path,
                'reason' => null,
            ],
        ];
    }

    /** @param array<string,mixed> $item */
    private function registrationChangeDescription(array $item): array
    {
        $isRegistration = (string) $item['title'] === PayrollRegistrationChangeDetectionService::DUTY_REGISTRATION;

        if ($isRegistration) {
            return [
                'agenda_code' => (string) $item['title'],
                'agenda_label' => 'Změna registrace u ČSSZ (REGZEC)',
                'status' => 'pending',
                'document' => ['format' => 'XML (registrace zaměstnance u ČSSZ)', 'note' => ''],
                'recipient' => ['label' => 'ČSSZ', 'note' => ''],
                'channel' => ['label' => self::VREP_CHANNEL_LABEL, 'note' => ''],
                'action' => [
                    'kind' => 'generate',
                    'label' => 'Otevřít kartu zaměstnance',
                    'path' => $item['path'],
                    'reason' => null,
                ],
            ];
        }

        return [
            'agenda_code' => (string) $item['title'],
            'agenda_label' => 'Oznámení změny zdravotní pojišťovně',
            'status' => 'pending',
            'document' => ['format' => null, 'note' => ''],
            'recipient' => ['label' => 'zdravotní pojišťovna', 'note' => ''],
            'channel' => ['label' => null, 'note' => 'Vyřídí se v kartě zaměstnance / záložce Zdravotní.'],
            'action' => [
                'kind' => 'generate',
                'label' => 'Otevřít kartu zaměstnance',
                'path' => $item['path'],
                'reason' => null,
            ],
        ];
    }

    /** @param array<string,mixed> $item */
    private function taxStatementDescription(array $item): array
    {
        return [
            'agenda_code' => (string) $item['form_code'],
            'agenda_label' => (string) $item['form_code'] . ' (roční vyúčtování daně)',
            'status' => 'pending',
            'document' => ['format' => (string) $item['form_code'] . ' (XML)', 'note' => ''],
            'recipient' => ['label' => 'Finanční úřad', 'note' => ''],
            'channel' => ['label' => 'EPO / datová schránka', 'note' => 'Mimo modul Mzdy.'],
            'action' => [
                'kind' => 'generate',
                'label' => 'Otevřít přípravu vyúčtování',
                'path' => $item['path'],
                'reason' => null,
            ],
        ];
    }

    /**
     * NEMPRI má JEDINOU period-závislou větev v {@see PayrollStatutoryAgendaCatalog}:
     * před rokem 2025 je `capability` `not_supported` (legacy varianta), jinak
     * `prepared_only`. Bez tohohle dotazu by staré období dostalo tlačítko
     * „Připravit", i když appka tuhle variantu vědomě neumí — přesně ten druh
     * tvrzení, co si tenhle přehled nesmí dovolit.
     *
     * @param array<string,mixed> $item
     */
    private function sicknessCaseDescription(array $item, string $period): array
    {
        $agenda = (string) $item['title'];
        $matrix = $this->statutoryCatalog->forPeriod($period);
        $entry = null;
        foreach ($matrix['agendas'] as $candidate) {
            if ($candidate['agenda_code'] === $agenda) {
                $entry = $candidate;
                break;
            }
        }

        if ($entry !== null && $entry['capability'] === 'not_supported') {
            return [
                'agenda_code' => $agenda,
                'agenda_label' => $agenda,
                'status' => 'not_supported',
                'document' => ['format' => null, 'note' => 'Aplikace tuhle variantu podání nepodporuje.'],
                // Appka tenhle případ vůbec nesestaví — příjemce ani kanál na
                // něj proto nesedí; PROČ appka nepomůže, říká `action.reason`.
                'recipient' => ['label' => null, 'note' => '', 'applicable' => false],
                'channel' => ['label' => null, 'note' => '', 'applicable' => false],
                'action' => [
                    'kind' => 'manual',
                    'label' => 'Vyřídit mimo aplikaci',
                    'path' => null,
                    'reason' => $this->statutoryReasonText((string) $entry['reason_code']),
                ],
            ];
        }

        // Případ, ze kterého se ještě nepřipravilo podání. Chybí tedy KROK
        // PŘÍPRAVY, ne odeslání — kanál se popisuje pravdivě už tady, aby se
        // účetní nedozvěděla až po přípravě, že „odeslání uděláte ručně“,
        // což od zavedení {@see \MyInvoice\Service\Payroll\Submission\Sickness\SicknessSubmissionService::enqueueDataBox()}
        // není pravda.
        return [
            'agenda_code' => $agenda,
            'agenda_label' => $agenda,
            'status' => 'not_prepared',
            'document' => ['format' => 'XML (' . $agenda . ')', 'note' => ''],
            'recipient' => ['label' => 'ČSSZ (nebo místně příslušná OSSZ)', 'note' => ''],
            'channel' => [
                'label' => 'datová schránka',
                'note' => 'Appka XML připraví, zvaliduje a zařadí k odeslání datovou schránkou.',
            ],
            'action' => [
                'kind' => 'generate',
                'label' => 'Připravit v Nemocenských případech',
                'path' => '/payroll/submissions/sickness',
                'reason' => null,
                // Případ a podání, aby přehled uměl podání připravit i hromadně
                // (táž cesta jako tlačítko Připravit v případu dávky).
                'sickness' => [
                    'case_id' => (int) $item['case_id'],
                    'document' => (string) $item['document_kind'],
                ],
            ],
        ];
    }

    /**
     * Věta pro `reason_code` z {@see PayrollStatutoryAgendaCatalog}. Katalog
     * nese jen strojový kód (frontendová záložka „Další povinnosti" ho
     * překládá přes i18n); tenhle přehled skládá text na serveru, takže
     * potřebuje vlastní mapování. Neznámý kód dostane obecnou, ale pravdivou
     * větu — ne vymyšlenou specifickou.
     */
    private function statutoryReasonText(string $reasonCode): string
    {
        return match ($reasonCode) {
            'nempri_legacy_variant_not_supported' =>
                'Aplikace tuhle historickou variantu NEMPRI (před rokem 2025) nepodporuje; vyřiďte ji mimo aplikaci.',
            default => 'Appka pro tenhle případ nemá podporovanou cestu (kód ' . $reasonCode . '); ověřte a vyřiďte ručně.',
        };
    }

    /**
     * `applicable=false` je jiná informace než chybějící `label` — „tahle
     * položka nikam neodchází, otázka na příjemce/kanál na ni nesedí" místo
     * „nevíme, ale mělo by tu něco být". Popisné funkce nastavují `applicable`
     * jen tam, kde je vědomě `false`; jinak (výchozí, i skutečně NEZNÁMÉ
     * případy jako neznámá agenda) doplní tenhle wrapper `true` — chybějící
     * `label` s `applicable=true` je poctivé „neznámo, ověřte".
     *
     * @param array{label:?string,note:string,applicable?:bool} $field
     * @return array{label:?string,note:string,applicable:bool}
     */
    private static function withApplicable(array $field): array
    {
        return $field + ['applicable' => true];
    }

    /** @return array{string,string} */
    private static function periodBounds(string $period): array
    {
        if (preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $period) !== 1) {
            throw new \InvalidArgumentException(
                'Období měsíčního přehledu musí mít formát RRRR-MM.',
            );
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $period . '-01');
        if (!$start instanceof \DateTimeImmutable) {
            throw new \InvalidArgumentException(
                'Období měsíčního přehledu není platné.',
            );
        }

        return [
            $start->format('Y-m-d'),
            $start->modify('last day of this month')->format('Y-m-d'),
        ];
    }
}
