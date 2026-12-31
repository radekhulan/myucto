<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use MyInvoice\Repository\Payroll\PayrollSigningProfileRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Service\Payroll\Deadline\PayrollDeadlineOverviewService;
use MyInvoice\Service\Payroll\Submission\Eldp\EldpStatementService;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionBridgeService;
use MyInvoice\Service\Payroll\Submission\PayrollDeadlineAssessment;
use MyInvoice\Service\Payroll\Submission\PayrollDispatchCapabilityCatalog;
use MyInvoice\Service\Payroll\Submission\PayrollDeadlineAssessmentService;
use MyInvoice\Service\Payroll\Submission\PayrollMonthlyAgendaDutyService;
use MyInvoice\Service\Payroll\Submission\PayrollMonthlyChecklistService;
use MyInvoice\Service\Payroll\Submission\PayrollStatutoryAgendaCatalog;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationSubmissionService;
use MyInvoice\Service\Submission\Channel\Isds\IsdsTransportAvailabilityResolver;
use PHPUnit\Framework\TestCase;

/**
 * Měsíční přehled je SKLADAČ nad existujícími prameny — testy proto nemluví
 * do žádné databáze, jen ověřují, že se surová data ze zdrojů (dvojníci
 * repozitářů/služeb) správně přeloží na `action.kind` a doprovodný text podle
 * pravidla „právě jedno ze tří": `send` / `generate` / `manual` s důvodem.
 */
final class PayrollMonthlyChecklistServiceTest extends TestCase
{
    private const PERIOD = '2026-07';

    public function testGeneratedJmhzWithGatewayAvailableCanBeSentDirectly(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
                latestSubmissionStatus: 'ready',
            )],
            transport: ['automatic' => true, 'channel' => 'gateway', 'reason' => null],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame('send', $item['action']['kind']);
        self::assertSame('/payroll/submissions/jmhz', $item['action']['path']);
        self::assertNull($item['action']['reason']);
        self::assertFalse($item['done']);
    }

    public function testUngeneratedJmhzOffersGenerateNotSend(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
                latestSubmissionStatus: null,
            )],
            transport: ['automatic' => true, 'channel' => 'gateway', 'reason' => null],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame('generate', $item['action']['kind']);
        self::assertSame('/payroll/submissions/jmhz', $item['action']['path']);
    }

    /**
     * Bez brány a bez uloženého Mobilního klíče se datovkou odeslat DÁ:
     * jménem a heslem nebo SMS kódem bez čehokoli uloženého. Dřív tu svítilo
     * „firma nemá odesílací bránu — odešlete ručně" a tlačítko Odeslat
     * spadlo na chybějící podpisový certifikát VREP.
     */
    public function testGeneratedJmhzWithoutCertificateIsSentViaDataBox(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
                latestSubmissionStatus: 'ready',
            )],
            transport: ['automatic' => false, 'channel' => 'manual_upload', 'reason' => 'isds_transport_unavailable'],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame('send', $item['action']['kind']);
        self::assertNull($item['action']['reason']);
        self::assertSame(PayrollDispatchCapabilityCatalog::MODE_ISDS_PAYROLL, $item['dispatch_mode']);
        self::assertSame([PayrollDispatchCapabilityCatalog::MODE_ISDS_PAYROLL], $item['dispatch_modes']);
        self::assertSame('datová schránka', $item['channel']['label']);
    }

    /**
     * Se zvoleným podpisovým certifikátem zůstává výchozí VREP a datovka je
     * na výběr. Sloupec „Jakou cestou" pak nesmí tvrdit datovou schránku.
     */
    public function testJmhzWithCertificateDefaultsToVrepAndOffersDataBox(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
                latestSubmissionStatus: 'ready',
            )],
            signingProfile: true,
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame(PayrollDispatchCapabilityCatalog::MODE_VREP_JMHZ, $item['dispatch_mode']);
        self::assertSame(
            [PayrollDispatchCapabilityCatalog::MODE_VREP_JMHZ, PayrollDispatchCapabilityCatalog::MODE_ISDS_PAYROLL],
            $item['dispatch_modes'],
        );
        self::assertStringContainsString('VREP', $item['channel']['label']);
    }

    /** ELDP nemá zapojený transport vůbec — appka XML jen sestaví. */
    public function testEldpIsAlwaysManualRegardlessOfTransport(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: EldpStatementService::AGENDA_CODE,
                latestSubmissionStatus: 'ready',
            )],
            transport: ['automatic' => true, 'channel' => 'gateway', 'reason' => null],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame('manual', $item['action']['kind']);
        self::assertStringContainsString('VREP', $item['action']['reason']);
    }

    /**
     * PŘIPRAVENÉ nemocenské hlášení musí být v přehledu vidět jako „odeslat",
     * ne jako „vyřiďte ručně".
     *
     * Dřív se povinnosti s agendou NEMPRI/HZUPN z pramene `submission`
     * VYFILTROVÁVALY s odůvodněním, že je bohatěji dodá zdroj `sickness_case`.
     * Jenže ten připravený případ přeskakuje (má `*_submission_id`), takže
     * hlášení z přehledu úplně zmizelo — přesně ve chvíli, kdy zbýval jediný
     * krok: odeslat ho.
     */
    public function testPreparedNempriObligationOffersSendWhenTransportIsAvailable(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(agendaCode: 'NEMPRI', latestSubmissionStatus: 'ready')],
            transport: ['automatic' => true, 'channel' => 'gateway', 'reason' => null],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame('NEMPRI', $item['agenda_code']);
        self::assertSame('send', $item['action']['kind']);
        self::assertSame('/payroll/submissions/sickness', $item['action']['path']);
        self::assertNull($item['action']['reason']);
        self::assertStringContainsString('datová schránka', $item['channel']['label']);
    }

    /**
     * Ani bez brány a doložené schránky to není `manual`: jménem a heslem
     * nebo SMS se k datovce přihlásí kdokoli, kdo ke schránce má přístup.
     */
    public function testPreparedHzupnWithoutStoredTransportStillOffersSend(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(agendaCode: 'HZUPN', latestSubmissionStatus: 'ready')],
            transport: ['automatic' => false, 'channel' => 'manual_upload', 'reason' => 'isds_transport_unavailable'],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame('send', $item['action']['kind']);
        self::assertSame('/payroll/submissions/sickness', $item['action']['path']);
        self::assertStringContainsString('zvolíte při odeslání', $item['channel']['note']);
    }

    /**
     * Nepřipravený případ zůstává u pramene `sickness_case` — dvakrát se
     * tatáž povinnost objevit nesmí. Prameny jsou disjunktní konstrukcí:
     * povinnost v evidenci vzniká až přípravou a `PayrollDeadlineOverviewService`
     * naopak případ s vyplněným `*_submission_id` přeskočí.
     */
    public function testUnpreparedSicknessCaseStaysInTheDeadlineSourceOnly(): void
    {
        $service = $this->service(deadlineItems: [$this->sicknessItem('NEMPRI')]);

        $result = $service->checklist(11, 'production', self::PERIOD);
        self::assertCount(1, $result['items']);
        self::assertSame('sickness_case', $result['items'][0]['source']);
    }

    public function testAccidentInsuranceLevyIsPaymentOnlyWithNoDocument(): void
    {
        $service = $this->service(deadlineItems: [$this->levyItem('statutory_insurance')]);

        $item = $this->onlyItem($service, 'levy');
        self::assertNull($item['document']['format']);
        self::assertStringContainsString('platbu', $item['document']['note']);
        self::assertSame('generate', $item['action']['kind']);
        self::assertSame('/payroll/payments', $item['action']['path']);
    }

    public function testSocialInsuranceLevyLabelDoesNotClaimAccidentInsurance(): void
    {
        $service = $this->service(deadlineItems: [$this->levyItem('social_insurance')]);

        $item = $this->onlyItem($service, 'levy');
        self::assertSame('Sociální pojištění (odvod)', $item['agenda_label']);
    }

    public function testSicknessCaseInCurrentPeriodOffersGenerate(): void
    {
        $service = $this->service(deadlineItems: [$this->sicknessItem('NEMPRI')]);

        $item = $this->onlyItem($service, 'sickness_case');
        self::assertSame('generate', $item['action']['kind']);
        self::assertSame('/payroll/submissions/sickness', $item['action']['path']);
        // Přehled umí podání připravit i hromadně: nese případ a druh podání.
        self::assertSame(['case_id' => 1, 'document' => 'nempri'], $item['action']['sickness']);
    }

    /**
     * Legacy NEMPRI (před rokem 2025) je v {@see PayrollStatutoryAgendaCatalog}
     * `not_supported` — přehled to musí zjistit, ne slepě nabídnout tlačítko
     * generovat pro variantu, kterou appka neumí.
     */
    public function testLegacyNempriBeforeSupportedYearIsManual(): void
    {
        $service = $this->service(deadlineItems: [
            $this->sicknessItem('NEMPRI', dueOn: '2024-06-05'),
        ]);

        $result = $service->checklist(11, 'production', '2024-06');
        $item = $result['items'][0];
        self::assertSame('sickness_case', $item['source']);
        self::assertSame('manual', $item['action']['kind']);
        self::assertStringContainsString('nepodporuje', $item['action']['reason']);
    }

    public function testTaxStatementPointsToFinanceOfficeViaEpo(): void
    {
        $service = $this->service(deadlineItems: [$this->taxStatementItem()]);

        $item = $this->onlyItem($service, 'tax_statement');
        self::assertSame('Finanční úřad', $item['recipient']['label']);
        self::assertSame('generate', $item['action']['kind']);
    }

    public function testRegistrationChangeForRegzecIsPreparedOnEmployeeCard(): void
    {
        $service = $this->service(deadlineItems: [
            $this->registrationChangeItem('regzec_change'),
        ]);

        $item = $this->onlyItem($service, 'registration_change');
        self::assertSame('generate', $item['action']['kind']);
        self::assertNull($item['action']['reason']);
        self::assertStringNotContainsString('náhled', $item['document']['format']);
    }

    public function testHealthInsurerChangeStaysGenerateInApp(): void
    {
        $service = $this->service(deadlineItems: [
            $this->registrationChangeItem('health_insurer_change'),
        ]);

        $item = $this->onlyItem($service, 'registration_change');
        self::assertSame('generate', $item['action']['kind']);
    }

    public function testSummaryCountsEveryPendingItemExactlyOnce(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
                latestSubmissionStatus: 'ready',
            )],
            deadlineItems: [$this->levyItem('statutory_insurance')],
            transport: ['automatic' => true, 'channel' => 'gateway', 'reason' => null],
        );

        $result = $service->checklist(11, 'production', self::PERIOD);
        self::assertSame(2, $result['summary']['total']);
        self::assertSame(1, $result['summary']['send']);
        self::assertSame(1, $result['summary']['generate']);
        self::assertSame(0, $result['summary']['manual']);
        self::assertSame(0, $result['summary']['done']);
    }

    public function testFulfilledSubmissionCountsAsDoneNotAsAction(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
                latestSubmissionStatus: 'accepted',
                obligationStatus: 'fulfilled',
            )],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertTrue($item['done']);
        $result = $service->checklist(11, 'production', self::PERIOD);
        self::assertSame(1, $result['summary']['done']);
        self::assertSame(0, $result['summary']['send'] + $result['summary']['generate'] + $result['summary']['manual']);
    }

    public function testHealthAgendaParsesInsurerCodeFromSubjectReference(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
                latestSubmissionStatus: 'ready',
                subjectReference: 'payroll_run:8:111',
            )],
            transport: ['automatic' => false, 'channel' => 'mobile_key', 'reason' => null],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame('VZP (111)', $item['recipient']['label']);
        self::assertSame('send', $item['action']['kind']);
    }

    /**
     * `subject_reference` je interní složený klíč (`payroll_run:8:office:4`).
     * Firma s víc účtárnami potřebuje vědět, které řádek se týká — proto se
     * u JMHZ/REGZEL rozpozná a zobrazí jako „mzdová účtárna 4", ne syrově.
     */
    public function testJmhzSubjectShowsOfficeNotRawReference(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
                latestSubmissionStatus: 'ready',
                subjectReference: 'payroll_run:8:office:4',
            )],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame('mzdová účtárna 4', $item['subject']);
    }

    /**
     * Bez rozpoznaného tvaru (typicky `employment:37` u ELDP/OZUSPOJ/PREZEC/
     * REGZEC, nebo JMHZ za celou firmu bez účtárny) appka jméno osoby ani
     * účtárny nezná — radši nic než syrové interní ID.
     */
    public function testUnrecognizedSubjectReferenceIsSuppressedNotShownRaw(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: EldpStatementService::AGENDA_CODE,
                latestSubmissionStatus: 'ready',
                subjectReference: 'employment:37',
            )],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertNull($item['subject']);
    }

    /**
     * Zdravotní pojišťovnu už jmenuje sloupec „Kam" — opakovat ji i jako
     * předmět by bylo zbytečné dvojení, ne doplněk.
     */
    /**
     * `PayrollObligationSubjectFormatter` je teď sdílená s inboxem a přehledem
     * podání — ani jeden z nich nemá sloupec „Kam", takže formátovač musí
     * kód pojišťovny vrátit vždy, ne ho tady zamlčet kvůli dvojení se sloupcem
     * „Kam", který mají jen tenhle přehled a checklist.
     */
    public function testHealthBulkNotificationSubjectShowsInsurerCode(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
                latestSubmissionStatus: 'ready',
                subjectReference: 'health_bulk_notification:2026-08:111',
            )],
            transport: ['automatic' => true, 'channel' => 'gateway', 'reason' => null],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame('VZP (111)', $item['subject']);
    }

    /**
     * Úkon v kartě zaměstnance nikam neodchází — příjemce na něj nesedí.
     * „Netýká se" je jiná informace než „neznámo, ověřte".
     */
    public function testChecklistItemRecipientIsNotApplicableNotUnknown(): void
    {
        $service = $this->service(deadlineItems: [$this->checklistItem('tax_declaration')]);

        $item = $this->onlyItem($service, 'checklist');
        self::assertFalse($item['recipient']['applicable']);
        // Kanál naopak MÁ smysluplný text — appka ho nesmí zahodit.
        self::assertTrue($item['channel']['applicable']);
        self::assertSame('Vyřídí se v kartě zaměstnance.', $item['channel']['note']);
    }

    public function testEldpChecklistOpensStatementForThePersonEmploymentAndEndYear(): void
    {
        $deadline = $this->checklistItem('eldp_submission');
        $deadline['employment_end_date'] = '2025-12-31';
        $service = $this->service(deadlineItems: [$deadline]);

        $item = $this->onlyItem($service, 'checklist');

        self::assertSame(
            '/payroll/submissions/eldp?person=3&employment=4&year=2025',
            $item['action']['path'],
        );
        self::assertSame('Otevřít evidenční listy', $item['action']['label']);
        self::assertStringNotContainsString('kartě zaměstnance', $item['document']['note']);
        self::assertStringNotContainsString('kartě zaměstnance', $item['channel']['note']);
    }

    public function testTerminationChecklistOpensExitDocumentsForTheCorrectEmployment(): void
    {
        $service = $this->service(deadlineItems: [$this->checklistItem('termination_document')]);

        $item = $this->onlyItem($service, 'checklist');

        self::assertSame(
            '/payroll/people?person=3&employment=4&panel=exit_documents',
            $item['action']['path'],
        );
    }

    public function testRegzecChangeGoesThroughVrep(): void
    {
        $service = $this->service(deadlineItems: [$this->registrationChangeItem('regzec_change')]);

        $item = $this->onlyItem($service, 'registration_change');
        self::assertStringContainsString('VREP', (string) $item['channel']['label']);
        self::assertTrue($item['recipient']['applicable']);
    }

    /**
     * Každé nové znění přihlášky zakládá další povinnost k téže události.
     * V přehledu zůstává poslední znění se skutečným kanálem a cestou
     * k opravě; vztah s ID PPV už nic nedluží.
     */
    /** Schránky pojišťoven jsou jen ostré: v testu jde oznámení připravit, ne odeslat. */
    public function testHealthAgendasAreNotOfferedForSendingInTheTestEnvironment(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
                latestSubmissionStatus: 'ready',
                subjectReference: 'health_bulk_notification:2026-07:111',
            )],
            agendaDuties: [$this->agendaDuty(HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW, '111')],
        );

        foreach ($service->checklist(11, 'test', self::PERIOD)['items'] as $item) {
            self::assertFalse($item['dispatchable']);
            self::assertStringContainsString('ostré', (string) $item['send_blocked']);
        }
        $production = $service->checklist(11, 'production', self::PERIOD)['items'];
        self::assertSame([null, null], array_column($production, 'send_blocked'));
        self::assertContains(true, array_column($production, 'dispatchable'));
    }

    public function testRegistrationShowsOnlyTheLatestVersionWithRepairPath(): void
    {
        $row = fn (int $id, int $employment, string $status, string $obligation = 'open', bool $settled = false): array => [
            ...$this->submissionRow(
                agendaCode: PayrollRegistrationSubmissionService::AGENDA_REGZEC,
                latestSubmissionStatus: $status,
                obligationStatus: $obligation,
                subjectReference: 'payroll_employment:' . $employment,
            ),
            'id' => $id,
            'rejection_settled' => $settled,
            'source_event_type' => 'payroll_employment_registration',
            'source_event_reference' => 'payroll_employment_registration:' . $employment,
        ];
        $service = $this->service(
            submissionRows: [
                $row(1, 1, 'rejected', settled: true),
                $row(2, 1, 'cancelled_in_time', 'cancelled'),
                $row(3, 1, 'accepted', 'fulfilled'),
                $row(4, 2, 'rejected', settled: true),
                $row(5, 2, 'rejected'),
                $row(6, 3, 'rejected', settled: true),
            ],
            signingProfile: true,
        );

        $items = $service->checklist(11, 'production', self::PERIOD)['items'];
        self::assertSame(
            ['submission:5', 'submission:3'],
            array_column($items, 'key'),
        );
        $rejected = array_column($items, null, 'key')['submission:5'];
        self::assertSame('generate', $rejected['action']['kind']);
        self::assertSame('/payroll/submissions/registration_a1', $rejected['action']['path']);
        self::assertStringContainsString('odmítl', $rejected['action']['reason']);
        self::assertStringContainsString('VREP', $rejected['channel']['label']);
        self::assertNull($rejected['period']);
    }

    /**
     * Legacy NEMPRI appka vůbec nesestaví — příjemce i kanál jsou proto
     * „netýká se", ne „neznámo, ověřte" (to by tvrdilo, že appka jen neví).
     */
    public function testLegacyNempriRecipientAndChannelAreNotApplicable(): void
    {
        $service = $this->service(deadlineItems: [
            $this->sicknessItem('NEMPRI', dueOn: '2024-06-05'),
        ]);

        $result = $service->checklist(11, 'production', '2024-06');
        $item = $result['items'][0];
        self::assertFalse($item['recipient']['applicable']);
        self::assertFalse($item['channel']['applicable']);
    }

    /**
     * Skutečně NEZNÁMÁ agenda (appka pro ni nemá ověřený popis) musí zůstat
     * „neznámo" — `applicable` tu je (a musí zůstat) `true`, jinak by přehled
     * tvrdil, že se otázka na příjemce netýká, což neví.
     */
    public function testUnknownAgendaKeepsApplicableTrue(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: 'DZMH',
                latestSubmissionStatus: 'ready',
            )],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertNull($item['recipient']['label']);
        self::assertTrue($item['recipient']['applicable']);
        self::assertNull($item['channel']['label']);
        self::assertTrue($item['channel']['applicable']);
    }

    public function testInvalidPeriodIsRejected(): void
    {
        $service = $this->service();

        $this->expectException(\InvalidArgumentException::class);
        $service->checklist(11, 'production', 'not-a-period');
    }

    /**
     * NULY MÍSTO PRÁCE.
     *
     * Uzavřený srpen bez jediného podání vracel prázdný přehled a větu „za
     * zvolené období nemá firma žádnou otevřenou položku" — přestože nebylo
     * podané ani JMHZ, ani přehled o platbě pojistného. Povinnost, kterou nikdo
     * neuvidí, není hlídaná.
     */
    public function testUnpreparedAgendaDutyIsListedWithConcreteDeadline(): void
    {
        $service = $this->service(
            agendaDuties: [$this->agendaDuty(JmhzSubmissionBridgeService::AGENDA_CODE)],
        );

        $item = $this->onlyItem($service, 'agenda_duty');
        self::assertSame(JmhzSubmissionBridgeService::AGENDA_CODE, $item['agenda_code']);
        self::assertSame('not_prepared', $item['status']);
        self::assertSame('2026-08-20', $item['due_on']);
        self::assertSame(self::PERIOD, $item['period']);
        self::assertFalse($item['done']);
    }

    /**
     * Sloupec „Jakou cestou" říká u nepřipravené povinnosti totéž, co pak
     * odeslání opravdu udělá: se zvoleným podpisovým certifikátem VREP, bez
     * něj datová schránka. Dřív řádek tvrdil datovou schránku, dokud se podání
     * nepřipravilo, a potom VREP.
     */
    public function testUnpreparedJmhzDutyNamesTheSameChannelAsThePreparedSubmission(): void
    {
        $withCertificate = $this->onlyItem($this->service(
            agendaDuties: [$this->agendaDuty(JmhzSubmissionBridgeService::AGENDA_CODE)],
            signingProfile: true,
        ), 'agenda_duty');
        self::assertSame('VREP ČSSZ (podpisový certifikát)', $withCertificate['channel']['label']);

        $withoutCertificate = $this->onlyItem($this->service(
            agendaDuties: [$this->agendaDuty(JmhzSubmissionBridgeService::AGENDA_CODE)],
        ), 'agenda_duty');
        self::assertSame('datová schránka', $withoutCertificate['channel']['label']);
    }

    /**
     * Povinnost v evidenci, ke které nevzniklo podání (příprava se zastavila
     * až na katalogu kontrol): řádek je „Nepřipraveno" a nabízí přípravu.
     * Dřív „Otevřeno" s odkazem na záložku JMHZ, která vedla zpět do přehledu.
     */
    public function testJmhzObligationWithoutSubmissionIsNotPreparedAndPreparable(): void
    {
        $item = $this->onlyItem($this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
                latestSubmissionStatus: null,
            )],
        ), 'submission');

        self::assertSame('not_prepared', $item['status']);
        self::assertSame(
            ['agenda_code' => JmhzSubmissionBridgeService::AGENDA_CODE, 'period' => self::PERIOD, 'insurer_code' => null],
            $item['action']['prepare'],
        );
        self::assertNull($item['action']['prepare_blocked']);
    }

    /**
     * Akce nesmí být odkaz „najděte si to" — musí povinnost připravit na jedno
     * kliknutí, a to za TU agendu, TO období a TU pojišťovnu.
     */
    public function testAgendaDutyCarriesOneClickPreparation(): void
    {
        $service = $this->service(
            agendaDuties: [$this->agendaDuty('PPZ_2026', '201')],
        );

        $item = $this->onlyItem($service, 'agenda_duty');
        self::assertSame([
            'agenda_code' => 'PPZ_2026',
            'period' => self::PERIOD,
            'insurer_code' => '201',
        ], $item['action']['prepare']);
        self::assertSame('/payroll/submissions/health', $item['action']['path']);
        self::assertSame('VZP (201)', $item['subject']);
    }

    /** Dvě pojišťovny = dvě položky, každá se svou pojišťovnou. */
    public function testEachInsurerGetsItsOwnRow(): void
    {
        $service = $this->service(agendaDuties: [
            $this->agendaDuty('PPZ_2026', '111'),
            $this->agendaDuty('PPZ_2026', '201'),
        ]);

        $items = array_values(array_filter(
            $service->checklist(11, 'production', self::PERIOD)['items'],
            static fn (array $item): bool => $item['source'] === 'agenda_duty',
        ));
        self::assertCount(2, $items);
        self::assertSame(
            ['111', '201'],
            array_map(
                static fn (array $item): string => (string) $item['action']['prepare']['insurer_code'],
                $items,
            ),
        );
    }

    /**
     * ZRUŠENÉ podání povinnost NESPLNILO.
     *
     * Dřív se fáze `cancelled` počítala mezi splněné, takže se řádek odškrtl
     * zeleným „Hotovo" a účetní, která podání zrušila, o povinnosti přišla
     * přesně ve chvíli, kdy ji bylo potřeba připravit znovu.
     */
    public function testCancelledSubmissionStaysUnfulfilledAndOffersNewPreparation(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
                latestSubmissionStatus: 'cancelled_in_time',
                obligationStatus: 'cancelled',
            )],
            transport: ['automatic' => true, 'channel' => 'gateway', 'reason' => null],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertFalse($item['done'], 'Zrušené podání povinnost nesplnilo.');
        self::assertSame('generate', $item['action']['kind']);
        self::assertSame('Připravit znovu', $item['action']['label']);
        self::assertStringContainsString('nezanikla', (string) $item['action']['reason']);
        self::assertSame(0, $service->checklist(11, 'production', self::PERIOD)['summary']['done']);
    }

    public function testOneWithdrawnOfficeStaysVisibleUntilItsOwnReplacementIsReady(): void
    {
        $withdrawn = $this->submissionRow('JMHZ25', 'cancelled_in_time', 'cancelled', 'payroll_run:5:office:1');
        $active = $this->submissionRow('JMHZ25', 'ready', 'prepared', 'payroll_run:5:office:2');
        $active['id'] = 8;
        $active['latest_submission']['id'] = 32;
        $before = $this->service(submissionRows: [$withdrawn, $active])->checklist(11, 'test', self::PERIOD);
        self::assertEqualsCanonicalizing([31, 32], array_column($before['items'], 'submission_id'));
        $replacement = $this->submissionRow('JMHZ25', 'ready', 'prepared', 'payroll_run:5:office:1');
        $replacement['id'] = 9;
        $replacement['latest_submission']['id'] = 33;
        $after = $this->service(submissionRows: [$replacement, $withdrawn, $active])->checklist(11, 'test', self::PERIOD);
        self::assertEqualsCanonicalizing([32, 33], array_column($after['items'], 'submission_id'));
    }

    public function testWithdrawnHistoryCannotHideAnActiveOfficeOrItsSibling(): void
    {
        $rows = [];
        for ($id = 1; $id <= PayrollSubmissionRepository::LIST_MAX_LIMIT + 1; ++$id) {
            $withdrawn = $this->submissionRow('JMHZ25', 'cancelled_in_time', 'cancelled', 'payroll_run:5:office:1');
            $withdrawn['id'] = $id;
            $withdrawn['latest_submission']['id'] = $id;
            $rows[] = $withdrawn;
        }
        $active = $this->submissionRow('JMHZ25', 'ready', 'prepared', 'payroll_run:5:office:2');
        $active['id'] = $id;
        $active['latest_submission']['id'] = $id;
        $rows[] = $active;

        $service = $this->service(submissionRows: $rows);
        $items = $service->checklist(11, 'test', self::PERIOD)['items'];
        self::assertEqualsCanonicalizing([$id - 1, $id], array_column($items, 'submission_id'));
        self::assertSame($items, $service->checklist(11, 'test', self::PERIOD)['items']);
    }

    /** Přijaté podání je splněné — to je jediná cesta k „Hotovo". */
    public function testAcceptedSubmissionIsDone(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
                latestSubmissionStatus: 'accepted',
                obligationStatus: 'fulfilled',
            )],
        );

        self::assertTrue($this->onlyItem($service, 'submission')['done']);
    }

    /** JMHZ podané přes VREP nemá odchozí zprávu; sloupec nesmí tvrdit datovou schránku. */
    public function testFiledJmhzShowsTheChannelItActuallyWentThrough(): void
    {
        $row = $this->submissionRow(
            agendaCode: JmhzSubmissionBridgeService::AGENDA_CODE,
            latestSubmissionStatus: 'accepted',
            obligationStatus: 'fulfilled',
        );
        $row['latest_submission']['channel'] = 'vrep_apep';

        $item = $this->onlyItem($this->service(submissionRows: [$row]), 'submission');

        self::assertStringContainsString('VREP', (string) $item['channel']['label']);
        self::assertStringNotContainsString('datová schránka', (string) $item['channel']['label']);
    }

    /**
     * Odeslaný přehled VZP: dřív u něj svítila věta „firma nemá nastavenou
     * odesílací bránu ani datovou schránku", přestože zpráva právě odešla
     * Mobilním klíčem. Odeslaný řádek čeká na doručení a o kanálu nepoučuje.
     */
    public function testDispatchedOverviewWaitsForDeliveryWithoutChannelAdvice(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
                latestSubmissionStatus: 'submitted',
                obligationStatus: 'submitted',
            )],
            outboxes: [31 => [
                'id' => 4,
                'dispatch_state' => 'sent',
                'acceptance_state' => 'unknown',
                'delivered_at' => null,
                'receipt_document_id' => null,
            ]],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertSame('await', $item['action']['kind']);
        self::assertSame('Čeká na doručení', $item['action']['label']);
        self::assertNull($item['action']['reason']);
        self::assertSame('datová schránka', $item['channel']['label']);
        self::assertSame('', $item['channel']['note']);
        self::assertSame(4, $item['dispatch']['outbox_id']);
        self::assertSame(31, $item['submission_id']);
        self::assertFalse($item['fulfilled_by_delivery']);
        self::assertSame(1, $service->checklist(11, 'production', self::PERIOD)['summary']['await']);
    }

    /**
     * Připravené podání odesílatelné frontou nese `dispatchable`, aby šlo
     * odeslat přímo z přehledu; odeslané ani ELDP (aplikace ho neodesílá) ne.
     */
    public function testPreparedDispatchableSubmissionIsMarkedForSending(): void
    {
        $ready = $this->onlyItem($this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
                latestSubmissionStatus: 'ready',
            )],
        ), 'submission');
        self::assertTrue($ready['dispatchable']);

        $sent = $this->onlyItem($this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
                latestSubmissionStatus: 'submitted',
            )],
        ), 'submission');
        self::assertFalse($sent['dispatchable']);

        $eldp = $this->onlyItem($this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: EldpStatementService::AGENDA_CODE,
                latestSubmissionStatus: 'ready',
            )],
        ), 'submission');
        self::assertFalse($eldp['dispatchable']);
    }

    /**
     * Stránka Podání má jedno období. Otevřené hromadné oznámení pojišťovně
     * z jiného měsíce (osmidenní lhůta) se ukáže jako samostatný řádek,
     * ne přes druhý výběr období.
     */
    public function testOpenHozFromAnotherMonthIsListedOutsidePeriod(): void
    {
        $hoz = $this->submissionRow(
            agendaCode: HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
            latestSubmissionStatus: null,
        );
        $hoz['id'] = 99;
        $hoz['period_start'] = '2026-08-01';
        $hoz['period_end'] = '2026-08-31';
        $closed = $hoz;
        $closed['id'] = 100;
        $closed['status'] = 'fulfilled';

        $result = $this->service(healthRows: [$hoz, $closed])->checklist(11, 'production', self::PERIOD);

        $outside = array_values(array_filter($result['items'], static fn (array $item): bool => $item['outside_period']));
        self::assertCount(1, $outside);
        self::assertSame('submission:99', $outside[0]['key']);
        self::assertSame('2026-08', $outside[0]['period']);
    }

    /** Bez nesplněného měsíce přehled navrhne předchozí měsíc. */
    public function testSuggestedPeriodFallsBackToPreviousMonth(): void
    {
        $result = $this->service()->checklist(11, 'production', self::PERIOD);

        self::assertSame(
            (new \DateTimeImmutable('first day of previous month'))->format('Y-m'),
            $result['suggested_period'],
        );
    }

    /** Doručený přehled se splněnou povinností nese, že ho splnilo doručení. */
    public function testDeliveredOverviewIsMarkedAsFulfilledByDelivery(): void
    {
        $service = $this->service(
            submissionRows: [$this->submissionRow(
                agendaCode: HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
                latestSubmissionStatus: 'submitted',
                obligationStatus: 'fulfilled',
            )],
            outboxes: [31 => [
                'id' => 4,
                'dispatch_state' => 'delivered',
                'acceptance_state' => 'unknown',
                'delivered_at' => '2026-08-25 10:00:00',
                'receipt_document_id' => 9,
            ]],
        );

        $item = $this->onlyItem($service, 'submission');
        self::assertTrue($item['done']);
        self::assertTrue($item['fulfilled_by_delivery']);
        self::assertTrue($item['dispatch']['has_receipt']);
    }

    /**
     * @param list<array<string,mixed>> $submissionRows
     * @param list<array<string,mixed>> $deadlineItems
     * @param array{automatic:bool,channel:string,reason:?string} $transport
     * @param list<array<string,mixed>> $agendaDuties
     */
    private function service(
        array $submissionRows = [],
        array $deadlineItems = [],
        array $transport = ['automatic' => false, 'channel' => 'manual_upload', 'reason' => 'isds_transport_unavailable'],
        array $agendaDuties = [],
        array $outboxes = [],
        array $healthRows = [],
        bool $signingProfile = false,
    ): PayrollMonthlyChecklistService {
        $submissions = $this->createStub(PayrollSubmissionRepository::class);
        $submissions->method('listOverview')->willReturnCallback(
            static fn (int $supplierId, string $environment, string $from, string $to, int $limit, int $offset, ?string $group): array
                => $group === 'health'
                    ? ['items' => $healthRows, 'total' => count($healthRows)]
                    : ['items' => array_slice($submissionRows, $offset, $limit), 'total' => count($submissionRows)],
        );
        $submissions->method('dispatchOutboxesBySubmission')->willReturn($outboxes);

        $deadlines = $this->createStub(PayrollDeadlineOverviewService::class);
        $deadlines->method('itemsForWindow')->willReturn($deadlineItems);

        $assessments = $this->createStub(PayrollDeadlineAssessmentService::class);
        $assessments->method('assess')->willReturnCallback(
            // Zjednodušená kopie pravidel skutečné služby — jen ty tři fáze,
            // které přehled rozlišuje (`fulfilled` / `cancelled` / zbytek).
            static function (string $earliest, string $due, string $status, ?string $submissionStatus): PayrollDeadlineAssessment {
                $phase = match (true) {
                    $status === 'cancelled' || $submissionStatus === 'cancelled_in_time' => 'cancelled',
                    $status === 'fulfilled' || $submissionStatus === 'accepted' => 'fulfilled',
                    default => 'open',
                };

                return new PayrollDeadlineAssessment($phase, 5, false, false);
            },
        );

        $transportAvailability = $this->createStub(IsdsTransportAvailabilityResolver::class);
        $transportAvailability->method('resolve')->willReturn($transport);

        $duties = $this->createStub(PayrollMonthlyAgendaDutyService::class);
        $duties->method('unprepared')->willReturn($agendaDuties);

        return new PayrollMonthlyChecklistService(
            $submissions,
            $deadlines,
            $assessments,
            new PayrollStatutoryAgendaCatalog(),
            $transportAvailability,
            $duties,
            signingProfiles: $this->signingProfiles($signingProfile),
        );
    }

    private function signingProfiles(bool $present): PayrollSigningProfileRepository
    {
        $profiles = $this->createStub(PayrollSigningProfileRepository::class);
        $profiles->method('find')->willReturn($present ? ['credential_id' => 1] : null);

        return $profiles;
    }

    /** @return array<string,mixed> */
    private function agendaDuty(
        string $agendaCode,
        ?string $insurerCode = null,
    ): array {
        return [
            'key' => 'agenda_duty:' . $agendaCode . ':5'
                . ($insurerCode === null ? '' : ':' . $insurerCode),
            'agenda_code' => $agendaCode,
            'insurer_code' => $insurerCode,
            'subject' => $insurerCode === null ? null : 'VZP (' . $insurerCode . ')',
            'run_id' => 5,
            'revision_id' => 9,
            'period' => self::PERIOD,
            'due_on' => '2026-08-20',
            'earliest_submission_on' => '2026-08-01',
            'phase' => 'open',
            'days_to_due' => 5,
            'is_overdue' => false,
            'deadline_source' => 'calendar_days',
            'deadline_ruleset_id' => 'x',
        ];
    }

    /** @return array<string,mixed> */
    private function onlyItem(PayrollMonthlyChecklistService $service, string $source): array
    {
        $items = $service->checklist(11, 'production', self::PERIOD)['items'];
        $matching = array_values(array_filter(
            $items,
            static fn (array $item): bool => $item['source'] === $source,
        ));
        self::assertCount(1, $matching, "Očekávána právě jedna položka zdroje `{$source}`.");

        return $matching[0];
    }

    /** @return array<string,mixed> */
    private function submissionRow(
        string $agendaCode,
        ?string $latestSubmissionStatus,
        string $obligationStatus = 'open',
        string $subjectReference = 'office:synthetic',
    ): array {
        return [
            'id' => 7,
            'environment' => 'production',
            'agenda_code' => $agendaCode,
            'subject_type' => 'office',
            'subject_reference' => $subjectReference,
            'period_start' => self::PERIOD . '-01',
            'period_end' => self::PERIOD . '-31',
            'obligation_kind' => 'regular',
            'preferred_channel' => 'manual_upload',
            'status' => $obligationStatus,
            'row_version' => 1,
            'agenda_group' => 'jmhz',
            'earliest_submission_on' => self::PERIOD . '-01',
            'due_on' => '2026-08-20',
            'calendar_basis' => 'calendar_days',
            'latest_submission' => $latestSubmissionStatus === null ? null : [
                'id' => 31,
                'status' => $latestSubmissionStatus,
                'submission_kind' => 'regular',
                'channel' => 'isds',
                'submitted_at' => null,
                'decided_at' => null,
            ],
        ];
    }

    /** @return array<string,mixed> */
    /** @return array<string,mixed> */
    private function checklistItem(string $itemKey): array
    {
        return [
            'source' => 'checklist',
            'reference' => 'payroll_checklist_item:1',
            'title' => $itemKey,
            'subject' => 'Cyril Syntetický',
            'period' => null,
            'due_on' => '2026-08-15',
            'phase' => 'open',
            'days_to_due' => 15,
            'is_overdue' => false,
            'employment_id' => 4,
            'employee_id' => 3,
            'checklist_phase' => 'onboarding',
            'deadline_source' => null,
            'deadline_source_status' => null,
            'path' => '/payroll/people/3',
        ];
    }

    private function levyItem(string $liabilityKind): array
    {
        return [
            'source' => 'levy',
            'reference' => 'payroll_liability:1',
            'title' => $liabilityKind,
            'subject' => 'institution:' . $liabilityKind . ':123',
            'period' => self::PERIOD,
            'due_on' => '2026-08-31',
            'phase' => 'open',
            'days_to_due' => 20,
            'is_overdue' => false,
            'remaining_minor' => 10_000,
            'run_id' => 8,
            'path' => '/payroll/payments',
        ];
    }

    /** @return array<string,mixed> */
    private function sicknessItem(string $agenda, string $dueOn = '2026-07-15'): array
    {
        return [
            'source' => 'sickness_case',
            'reference' => 'payroll_sickness_case:1',
            'title' => $agenda,
            'subject' => 'Cyril Syntetický',
            'period' => null,
            'due_on' => $dueOn,
            'phase' => 'open',
            'days_to_due' => 5,
            'is_overdue' => false,
            'case_id' => 1,
            'document_kind' => strtolower($agenda),
            'benefit_kind' => 'sickness',
            'employment_id' => 4,
            'employee_id' => 3,
            'status' => 'open',
            'deadline_source' => '§ 97',
            'deadline_source_status' => 'statute_verified',
            'deadline_ruleset_id' => 'x',
            'path' => '/payroll/submissions',
        ];
    }

    /** @return array<string,mixed> */
    private function taxStatementItem(): array
    {
        return [
            'source' => 'tax_statement',
            'reference' => 'tax_statement:dpzvd6:2025',
            'title' => 'dpzvd6',
            'subject' => '§ 38j odst. 4',
            'period' => null,
            'due_on' => '2026-03-20',
            'phase' => 'open',
            'days_to_due' => 10,
            'is_overdue' => false,
            'form_code' => 'dpzvd6',
            'statement_year' => 2025,
            'statutory_due_on' => '2026-03-02',
            'electronic_due_on' => '2026-03-20',
            'extendable' => false,
            'deadline_source' => '§ 38j',
            'deadline_source_status' => 'statute_verified',
            'deadline_ruleset_id' => 'x',
            'path' => '/payroll#payroll-tax-statement',
        ];
    }

    /** @return array<string,mixed> */
    private function registrationChangeItem(string $dutyKind): array
    {
        return [
            'source' => 'registration_change',
            'reference' => 'payroll_registration_change_proposal:1',
            'title' => $dutyKind,
            'subject' => 'Cyril Syntetický',
            'period' => null,
            'due_on' => '2026-07-18',
            'phase' => 'open',
            'days_to_due' => 3,
            'is_overdue' => false,
            'employment_id' => 4,
            'employee_id' => 3,
            'proposal_id' => 1,
            'action_code' => null,
            'detected_on' => '2026-07-10',
            'deadline_source' => 'x',
            'deadline_source_status' => 'statute_verified',
            'deadline_ruleset_id' => 'x',
            'path' => '/payroll/people/3',
        ];
    }
}
