<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission;

use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionTransportAttemptRepository;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationSubmissionService;

/**
 * Zrušení zmrazeného, ale NEODESLANÉHO řádného měsíčního hlášení, aby šlo
 * připravit znovu z opravené mzdy.
 *
 * PROČ TO EXISTUJE
 * ------------------------------------------------------------------------------
 * Účetní hlášení zmrazí (připraví k odeslání) a před odesláním opraví mzdový
 * běh. Nová příprava z opravené revize pak zmrazit nejde: za období smí
 * existovat jediné řádné hlášení ({@see PayrollObligationService}) a opravné
 * hlášení lze navázat až na přijaté řádné. Zbývalo odeslat hlášení se starými
 * částkami a hned po přijetí poslat opravné, přestože úřad ještě nic nedostal.
 *
 * CO SE ZRUŠIT SMÍ
 * ------------------------------------------------------------------------------
 * Jen řádné podání v předodeslaném stavu, které nemá pokus s dokladem u úřadu
 * ({@see PayrollDispatchGate::attemptBlocksWithdrawal()}) a nečeká v odchozí
 * frontě datové schránky. Podání, které úřad odmítl a účetní pokus zahodila,
 * zrušit jde: jinak by šlo poslat jen znovu totéž odmítnuté znění. Jakmile se odesílat
 * začalo, rozhoduje o dalším postupu odpověď úřadu a vede tudy zahození pokusu
 * ({@see PayrollSubmissionAbandonService}) nebo opravné hlášení, ne tahle
 * služba. Aplikace nevidí hlášení nahrané na ePortál ručně ze staženého XML,
 * proto zrušení vyžaduje výslovné potvrzení a důvod: druhé řádné hlášení za
 * totéž období úřad odmítne jako duplicitní.
 *
 * CO ZŮSTÁVÁ
 * ------------------------------------------------------------------------------
 * Podání ani jeho zmrazený artefakt se nemažou. Podání přejde do stavu
 * `cancelled_in_time` (včas zrušeno), jeho povinnost do `cancelled`; tím se
 * uvolní období pro nové řádné hlášení. Kdo, kdy a proč zrušil, zapisuje akce
 * do auditu.
 */
final readonly class PayrollUnsentSubmissionWithdrawService
{
    /** Agendy, u kterých jde neodeslanou řádnou přípravu zrušit a sestavit znovu. */
    private const AGENDAS = [
        'JMHZ',
        ...JmhzSpecVersion::MONTHLY_AGENDA_CODES,
        HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
        HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
    ];

    public function __construct(
        private PayrollSubmissionService $submissions,
        private PayrollSubmissionTransportAttemptRepository $attempts,
        private PayrollSubmissionRepository $repository,
    ) {}

    /**
     * Důvod, proč podání zrušit nejde, nebo `null`, když to jde.
     *
     * Čistá funkce nad daty: stejné pravidlo čte fronta podání (nabídka
     * tlačítka) i samotné zrušení.
     */
    public static function blockedReason(
        string $agendaCode,
        string $submissionKind,
        string $submissionStatus,
        int $attemptCount,
        bool $queuedInDataBox,
        bool $initialRegistration = false,
    ): ?string {
        $supported = in_array($agendaCode, self::AGENDAS, true)
            || ($initialRegistration && in_array($agendaCode, JmhzSpecVersion::REGISTRATION_AGENDA_CODES, true));
        if (!$supported || $submissionKind !== 'regular') {
            return 'Zrušit přípravu jde jen u řádného měsíčního hlášení, přehledu o platbě pojistného, hromadného oznámení zaměstnavatele a prvotní přihlášky REGZEC A1.';
        }
        if (!in_array($submissionStatus, PayrollSubmissionStateMachine::PRE_SUBMISSION_STATUSES, true)) {
            return 'Hlášení už bylo odesláno nebo o něm úřad rozhodl. Změny pošlete opravným '
                . 'hlášením; nepřijal-li ho úřad, zahoďte rozdělané odeslání ve frontě podání.';
        }
        if ($attemptCount > 0 || $queuedInDataBox) {
            return 'Hlášení se už odesílalo (má pokus o odeslání nebo čeká v datové schránce). '
                . 'Nepřijal-li ho úřad, zahoďte rozdělané odeslání ve frontě podání; jinak změny '
                . 'pošlete opravným hlášením.';
        }

        return null;
    }

    /**
     * @return array{
     *   submission:array{id:int,status:string,row_version:int},
     *   obligation:array{id:int,agenda_code:string,period_start:string,subject_reference:string}
     * }
     */
    public function withdraw(
        int $supplierId,
        string $environment,
        int $submissionId,
        int $expectedRowVersion,
        string $reason,
    ): array {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('Uveďte důvod zrušení připraveného podání.');
        }

        return $this->repository->transaction(function () use (
            $supplierId,
            $environment,
            $submissionId,
            $expectedRowVersion,
        ): array {
            // Přenos VREP drží stejný zámek do vzniku pokusu. Zrušení musí
            // počítat i s pokusem, který ještě nepřenesl žádné bajty.
            $submission = $this->repository->lockSubmission($supplierId, $submissionId);
            $obligation = $this->repository->findObligationOfSubmission($supplierId, $environment, $submissionId);
            if ($submission === null || $obligation === null || (string) $submission['environment'] !== $environment) {
                throw new \DomainException('Podání nebylo nalezeno ve stejné firmě a prostředí.');
            }
            $blocked = self::blockedReason(
                (string) $obligation['agenda_code'],
                (string) $submission['submission_kind'],
                (string) $submission['status'],
                count(array_filter(
                    $this->attempts->listForSubmission($supplierId, $environment, $submissionId, forUpdate: true),
                    PayrollDispatchGate::attemptBlocksWithdrawal(...),
                )),
                $this->repository->hasActiveIsdsOutbox($supplierId, $environment, $submissionId, forUpdate: true),
                PayrollRegistrationSubmissionService::isA1Source(
                    (string) $obligation['agenda_code'],
                    (string) $obligation['source_event_reference'],
                ),
            );
            if ($blocked !== null) {
                throw new \DomainException($blocked);
            }
            $cancelled = $this->submissions->transition(
                $supplierId,
                $submissionId,
                $expectedRowVersion,
                'cancelled_in_time',
            );
            return [
                'submission' => [
                    'id' => $submissionId,
                    'status' => (string) $cancelled['status'],
                    'row_version' => (int) $cancelled['row_version'],
                ],
                'obligation' => [
                    'id' => (int) $obligation['id'],
                    'agenda_code' => (string) $obligation['agenda_code'],
                    'period_start' => (string) $obligation['period_start'],
                    'subject_reference' => (string) $obligation['subject_reference'],
                ],
            ];
        });
    }
}
