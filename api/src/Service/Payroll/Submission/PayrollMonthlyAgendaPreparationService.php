<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission;

use MyInvoice\Repository\Payroll\PayrollMonthlyAgendaDutyRepository;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPreparationGate;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPreparationSnapshotService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzPvpojPreviewService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionBridgeService;

/**
 * PŘÍPRAVA MĚSÍČNÍ POVINNOSTI NA JEDNO KLIKNUTÍ.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * Proč to není „uzávěrka podání předvytvoří"
 * ═══════════════════════════════════════════════════════════════════════════
 * Podání je dokument se zmrazeným artefaktem a spisovou značkou. Kdyby ho
 * zakládala uzávěrka, vznikaly by koncepty, které se musí rušit pokaždé, když
 * se v běhu cokoliv doopraví. Povinnost proto v přehledu žije bez dokumentu
 * ({@see PayrollMonthlyAgendaDutyService}) a dokument vzniká až tehdy, když
 * o něj někdo POŽÁDÁ — jenže bez toho, aby si musel sám najít správnou
 * obrazovku, správnou revizi a správnou účtárnu. Pohodlí předvytvoření bez
 * jeho ceny.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * Vlastní logika tu není žádná
 * ═══════════════════════════════════════════════════════════════════════════
 * Volají se TYTÉŽ služby, které používají obrazovky agend
 * ({@see JmhzPreparationSnapshotService} + {@see JmhzSubmissionBridgeService},
 * {@see HealthInsuranceSubmissionService::preparePaymentOverview()}), včetně
 * jejich kontrol a idempotence. Druhá cesta k témuž dokumentu by dřív nebo
 * později vyrobila jiný dokument.
 */
final readonly class PayrollMonthlyAgendaPreparationService
{
    public function __construct(
        private PayrollMonthlyAgendaDutyService $duties,
        private PayrollMonthlyAgendaDutyRepository $repository,
        private JmhzPreparationSnapshotService $jmhzPreparations,
        private JmhzSubmissionBridgeService $jmhzBridge,
        private JmhzPvpojPreviewService $jmhzOffices,
        private HealthInsuranceSubmissionService $health,
        private JmhzPreparationGate $jmhzGate,
    ) {}

    /**
     * @return array{
     *   agenda_code:string,period:string,insurer_code:?string,
     *   prepared:int,submission_ids:list<int>,path:string
     * }
     */
    public function prepare(
        int $supplierId,
        string $environment,
        string $period,
        string $agendaCode,
        ?string $insurerCode,
        ?int $userId,
        bool $lateDiscountConfirmed = false,
        bool $registrationSettlingConfirmed = false,
    ): array {
        if (!in_array($environment, ['production', 'test'], true)) {
            throw new \InvalidArgumentException(
                'Prostředí přípravy měsíční povinnosti musí být production nebo test.',
            );
        }
        $duties = $this->matchingDuties($supplierId, $period, $agendaCode, $insurerCode);

        return match ($agendaCode) {
            JmhzSubmissionBridgeService::AGENDA_CODE => $this->prepareJmhz(
                $supplierId,
                $environment,
                $period,
                $duties,
                $userId,
                $lateDiscountConfirmed,
                $registrationSettlingConfirmed,
            ),
            HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW =>
                $this->prepareHealthPaymentOverview(
                    $supplierId,
                    $environment,
                    $period,
                    (int) $duties[0]['revision_id'],
                    (string) $duties[0]['insurer_code'],
                    $userId,
                ),
            default => throw new \InvalidArgumentException(
                'Agendu ' . $agendaCode . ' měsíční přehled připravit neumí.',
            ),
        };
    }

    /** @param list<array<string,mixed>> $duties */
    private function prepareJmhz(
        int $supplierId,
        string $environment,
        string $period,
        array $duties,
        ?int $userId,
        bool $lateDiscountConfirmed,
        bool $registrationSettlingConfirmed,
    ): array {
        $this->jmhzGate->assertOpen($period . '-01');
        $active = $this->repository->activeJmhzSubmissions($supplierId, $environment, $period . '-01');
        $submissionIds = [];
        $skippedOffices = [];
        $warnings = [];
        foreach ($duties as $duty) {
            $runId = (int) $duty['run_id'];
            $revisionId = (int) $duty['revision_id'];
            $officeIds = $duty['office_ids'] === [] ? [null] : $duty['office_ids'];
            $missing = [];
            foreach ($officeIds as $officeId) {
                $reference = JmhzSubmissionBridgeService::runReference($runId, $officeId);
                $id = $active[$reference] ?? (count($officeIds) === 1
                    ? ($active[JmhzSubmissionBridgeService::runReference($runId)] ?? null)
                    : null);
                if ($id === null) {
                    $missing[] = $officeId;
                } else {
                    $submissionIds[$reference] = $id;
                }
            }
            if ($missing === []) {
                continue;
            }

            $offices = array_values(array_filter(
                $this->jmhzOffices->offices($supplierId, $revisionId),
                static fn (array $office): bool => in_array((int) $office['office_id'], $missing, true),
            ));
            ['offices' => $offices, 'skipped' => $blocked, 'warning' => $warning] = self::partitionOffices($offices);
            foreach ($blocked as $office) {
                $skippedOffices[] = ['office_id' => (int) $office['office_id'], 'name' => (string) $office['name']];
            }
            if ($warning !== null) {
                $warnings[] = $warning;
            }

            $preparation = $this->jmhzPreparations->freeze($supplierId, $revisionId, $environment, null, $userId);
            foreach ($offices === [] ? [null] : $offices as $office) {
                $officeId = $office === null ? null : (int) $office['office_id'];
                $frozen = $this->jmhzBridge->bridge(
                    $supplierId,
                    (int) $preparation['id'],
                    null,
                    $environment,
                    $userId,
                    $officeId,
                    $lateDiscountConfirmed,
                    $registrationSettlingConfirmed,
                );
                $submissionIds[JmhzSubmissionBridgeService::runReference($runId, $officeId)] = (int) $frozen['submission_id'];
            }
        }

        ksort($submissionIds, SORT_NATURAL);

        return [
            'agenda_code' => JmhzSubmissionBridgeService::AGENDA_CODE,
            'period' => $period,
            'insurer_code' => null,
            'prepared' => count($submissionIds),
            'submission_ids' => array_values($submissionIds),
            'path' => '/payroll/submissions/jmhz',
            'skipped_offices' => $skippedOffices,
            'warning' => $warnings === [] ? null : implode(' ', $warnings),
        ];
    }

    /**
     * Účtárny, za které se hlášení zmrazí, a ty, které nemají variabilní
     * symbol ČSSZ. Nemá-li ho žádná, příprava skončí výjimkou.
     *
     * @param list<array<string,mixed>> $offices
     * @return array{offices:list<array<string,mixed>>,skipped:list<array<string,mixed>>,warning:?string}
     */
    public static function partitionOffices(array $offices): array
    {
        $blocked = array_values(array_filter(
            $offices,
            static fn (array $office): bool => ($office['submittable'] ?? false) !== true,
        ));
        if ($blocked === []) {
            return ['offices' => $offices, 'skipped' => [], 'warning' => null];
        }
        $partial = count($blocked) < count($offices);
        $message = 'Mzdová účtárna '
            . implode(', ', array_map(
                static fn (array $office): string => (string) $office['name'],
                $blocked,
            ))
            . ' nemá desetimístný variabilní symbol u ČSSZ, takže za ni '
            . 'hlášení uzamknout nejde. Doplňte ho v Mzdy → Nastavení '
            . 'zaměstnavatele → Mzdové účtárny.'
            . ($partial
                ? ' Hlášení za ostatní účtárny se připravilo; za tuto ho po doplnění '
                    . 'symbolu připravte v Mzdy → Podání → JMHZ.'
                : '');
        if (!$partial) {
            throw new \DomainException($message);
        }

        return [
            'offices' => array_values(array_filter(
                $offices,
                static fn (array $office): bool => ($office['submittable'] ?? false) === true,
            )),
            'skipped' => $blocked,
            'warning' => $message,
        ];
    }

    /**
     * @return array{
     *   agenda_code:string,period:string,insurer_code:?string,
     *   prepared:int,submission_ids:list<int>,path:string
     * }
     */
    private function prepareHealthPaymentOverview(
        int $supplierId,
        string $environment,
        string $period,
        int $revisionId,
        string $insurerCode,
        ?int $userId,
    ): array {
        $prepared = $this->health->preparePaymentOverview(
            $supplierId,
            $environment,
            $revisionId,
            $insurerCode,
            $userId,
        );

        return [
            'agenda_code' => HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
            'period' => $period,
            'insurer_code' => $insurerCode,
            'prepared' => 1,
            'submission_ids' => [(int) $prepared['submission_id']],
            'path' => '/payroll/submissions/health',
        ];
    }

    /**
     * Povinnost se hledá v TÉMŽE katalogu, ze kterého ji přehled vypsal —
     * klient tedy nemůže poslat revizi ani běh, na které se přehled nikdy
     * neodkázal.
     *
     * @return list<array<string,mixed>>
     */
    private function matchingDuties(
        int $supplierId,
        string $period,
        string $agendaCode,
        ?string $insurerCode,
    ): array {
        $matches = array_values(array_filter(
            $this->duties->all($supplierId, $period),
            static fn (array $duty): bool => $duty['agenda_code'] === $agendaCode
                && $duty['insurer_code'] === $insurerCode,
        ));
        if ($matches !== []) {
            return $matches;
        }

        throw new \DomainException(
            'Za období ' . $period . ' žádná taková nepřipravená povinnost '
            . 'není; mzdový běh nemusí být schválený, nebo je podání už '
            . 'založené. Načtěte přehled znovu.',
        );
    }
}
