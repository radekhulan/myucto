<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Payment\PayrollAccidentInsuranceLiabilityMaterializer;
use MyInvoice\Service\Payroll\Payment\PayrollEnforcementLiabilityMaterializer;
use MyInvoice\Service\Payroll\Payment\PayrollHealthInsuranceLiabilityMaterializer;
use MyInvoice\Service\Payroll\Payment\PayrollIncomeTaxLiabilityMaterializer;
use MyInvoice\Service\Payroll\Payment\PayrollInsolvencyLiabilityMaterializer;
use MyInvoice\Service\Payroll\Payment\PayrollNetWageLiabilityMaterializer;
use MyInvoice\Service\Payroll\Payment\PayrollRiskySavingsLiabilityMaterializer;
use MyInvoice\Service\Payroll\Payment\PayrollSocialInsuranceLiabilityMaterializer;
use MyInvoice\Service\Payroll\PayrollProductionGate;

/**
 * Orchestrace platebních závazků schválené revize pro příkaz
 * `prepare_payments`.
 *
 * Rozdíl proti endpointu `POST /api/payroll/revisions/{id}/payments/liabilities`
 * je záměrný: ten je shovívavý a doménové chyby jednotlivých druhů závazků jen
 * posbírá do `preparation_issues`, protože slouží k opakovanému doplňování.
 * Přechod běhu do `payment_ready` ale tvrdí, že platby JSOU připravené — proto
 * je tahle cesta fail-closed: první druh závazku, který se nepodaří vytvořit,
 * shodí celou přípravu a běh zůstane v `posted`.
 *
 * Výjimkou je čtvrtletní zákonné pojištění odpovědnosti: chybějící sazba nebo
 * účet pojistitele nesmí zdržet výplaty ani odvody. Že závazek nevznikl, hlásí
 * přehled plateb ({@see PayrollAccidentInsuranceLiabilityMaterializer::isPending()}).
 */
final class PayrollRunPaymentPreparationService
{
    private const KIND_LABELS = [
        'net_wage' => 'čisté mzdy',
        'health_insurance' => 'zdravotního pojištění',
        'social_insurance' => 'sociálního pojištění',
        'income_tax' => 'daně ze závislé činnosti',
        'insolvency' => 'srážek ve standardním oddlužení',
        'enforcement' => 'exekučních srážek',
        'risky_savings' => 'povinného spoření u rizikové práce',
    ];

    public function __construct(
        private readonly PayrollNetWageLiabilityMaterializer $netWages,
        private readonly PayrollHealthInsuranceLiabilityMaterializer $healthInsurance,
        private readonly PayrollSocialInsuranceLiabilityMaterializer $socialInsurance,
        private readonly PayrollIncomeTaxLiabilityMaterializer $incomeTax,
        private readonly PayrollInsolvencyLiabilityMaterializer $insolvency,
        private readonly PayrollEnforcementLiabilityMaterializer $enforcement,
        private readonly PayrollRiskySavingsLiabilityMaterializer $riskySavings,
        private readonly PayrollAccidentInsuranceLiabilityMaterializer $accidentInsurance,
        private readonly PayrollProductionGate $productionGate,
        private readonly Connection $db,
    ) {}

    /**
     * @param array<string,mixed> $inputSnapshot zmrazený vstupní snapshot revize
     * @return array{liability_ids:list<int>,created_count:int}
     */
    public function prepare(
        int $supplierId,
        int $revisionId,
        int $actorUserId,
        array $inputSnapshot,
    ): array {
        if ($supplierId <= 0 || $revisionId <= 0 || $actorUserId <= 0) {
            throw new \InvalidArgumentException(
                'Firma, revize a uživatel přípravy plateb musí být kladná čísla.',
            );
        }
        $this->productionGate->assertActive($supplierId);
        $this->assertPayoutRules($inputSnapshot, $this->withoutPayout($supplierId, $revisionId));

        $liabilityIds = [];
        $createdCount = 0;
        foreach ([
            'net_wage' => fn (): array => $this->netWages->materialize(
                $supplierId,
                $revisionId,
                $actorUserId,
            ),
            'health_insurance' => fn (): array =>
                $this->healthInsurance->materialize(
                    $supplierId,
                    $revisionId,
                    $actorUserId,
                ),
            'social_insurance' => fn (): array =>
                $this->socialInsurance->materialize(
                    $supplierId,
                    $revisionId,
                    $actorUserId,
                ),
            'income_tax' => fn (): array => $this->incomeTax->materialize(
                $supplierId,
                $revisionId,
                $actorUserId,
            ),
            'insolvency' => fn (): array => $this->insolvency->materialize(
                $supplierId,
                $revisionId,
                $actorUserId,
            ),
            'enforcement' => fn (): array => $this->enforcement->materialize(
                $supplierId,
                $revisionId,
                $actorUserId,
            ),
            'risky_savings' => fn (): array => $this->riskySavings->materialize(
                $supplierId,
                $revisionId,
                $actorUserId,
            ),
        ] as $liabilityKind => $materialize) {
            try {
                $result = $materialize();
            } catch (PayrollRunSnapshotFixableException $exception) {
                // Údaj, který účetní doplní sama: odkaz na místo opravy se musí
                // dostat až do běhu, jinak zůstane jen věta bez cesty dál.
                throw new PayrollRunSnapshotFixableException(
                    $exception->findingCode,
                    sprintf(
                        'Platby nelze připravit: závazky %s se nepodařilo vytvořit. %s',
                        self::KIND_LABELS[$liabilityKind],
                        $exception->getMessage(),
                    ),
                    $exception->remediationPath,
                );
            } catch (\InvalidArgumentException|\DomainException $exception) {
                throw new \DomainException(sprintf(
                    'Platby nelze připravit: závazky %s se nepodařilo vytvořit. %s',
                    self::KIND_LABELS[$liabilityKind],
                    $exception->getMessage(),
                ), previous: $exception);
            }
            $liabilityIds = [...$liabilityIds, ...$result['liability_ids']];
            $createdCount += $result['created_count'];
        }
        try {
            $result = $this->accidentInsurance->materialize(
                $supplierId,
                $revisionId,
                $actorUserId,
            );
            $liabilityIds = [...$liabilityIds, ...$result['liability_ids']];
            $createdCount += $result['created_count'];
        } catch (\InvalidArgumentException|\DomainException) {
        }
        sort($liabilityIds, SORT_NUMERIC);

        return [
            'liability_ids' => array_values(array_unique($liabilityIds)),
            'created_count' => $createdCount,
        ];
    }

    /**
     * Zaměstnanec bez výplatního pravidla shodí alokaci čisté mzdy hluboko
     * uvnitř materializeru vývojářskou hláškou („Výplata musí být nezáporná a
     * mít alokační pravidla."). Účetní z ní nepozná ani koho se to týká, ani co
     * má udělat — proto to zachytíme dopředu nad zmrazeným snapshotem a
     * jmenujeme lidi.
     *
     * @param array<string,mixed> $inputSnapshot
     */
    /**
     * Osoby revize, kterým se nic nevyplácí (výplata po exekucích nulová nebo záporná):
     * závazek čisté mzdy jim nevzniká, takže výplatní pravidlo nepotřebují
     * ({@see PayrollNetWageLiabilityMaterializer}).
     *
     * @return array<int,true>
     */
    private function withoutPayout(int $supplierId, int $revisionId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT employee_id FROM payroll_run_persons
              WHERE supplier_id = ? AND revision_id = ? AND status = 'calculated'
                AND CAST(JSON_VALUE(result_json, '$.payable_after_enforcement_minor') AS SIGNED) <= 0"
        );
        $stmt->execute([$supplierId, $revisionId]);

        return array_fill_keys(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)), true);
    }

    /**
     * @param array<int,true> $withoutPayout osoby, kterým se nic nevyplácí
     */
    private function assertPayoutRules(array $inputSnapshot, array $withoutPayout = []): void
    {
        $people = self::missingPayoutRules($inputSnapshot, $withoutPayout);
        if ($people === []) {
            return;
        }
        throw new PayrollRunSnapshotFixableException(
            'payout_rule_missing',
            self::missingPayoutRulesMessage($people),
            self::missingPayoutRulesPath($people, $inputSnapshot),
        );
    }

    /** @param list<array{entity_type:string,entity_id:int,label:string}> $people */
    public static function missingPayoutRulesMessage(array $people): string
    {
        $missing = array_column($people, 'label');
        sort($missing, SORT_STRING);

        return sprintf(
            count($missing) === 1
                ? 'Platby nelze připravit: %s nemá nastavené výplatní pravidlo, '
                    . 'takže není kam poslat čistou mzdu. Na kartě zaměstnance '
                    . 'doplňte výplatní pravidlo. Pak u běhu zvolte Vyžádat opravu '
                    . 'a mzdy přepočítejte, aby se pravidlo použilo v nové revizi.'
                : 'Platby nelze připravit: výplatní pravidlo chybí těmto lidem: %s. '
                    . 'Není kam poslat jejich čistou mzdu. Doplňte jim výplatní '
                    . 'pravidlo v kartě zaměstnance, pak u mzdového běhu '
                    . 'vyžádejte opravu a znovu ho spočítejte - do uložených '
                    . 'podkladů se nová pravidla dostanou až novou revizí.',
            implode(', ', $missing),
        );
    }

    /**
     * Jedna osoba vede na svou kartu, více osob na seznam zúžený právě na ně.
     *
     * @param list<array{entity_type:string,entity_id:int,label:string}> $people
     * @param array<string,mixed> $inputSnapshot
     */
    public static function missingPayoutRulesPath(array $people, array $inputSnapshot): string
    {
        $periodStart = $inputSnapshot['period_start'] ?? null;
        $paymentDate = $inputSnapshot['payment_date'] ?? null;
        if (count($people) > 1 && is_string($periodStart) && is_string($paymentDate)) {
            return PayrollRunIssueGuidance::peopleListPath('payout_rule_missing', $periodStart, $paymentDate);
        }

        return PayrollRunIssueGuidance::describe(
            'payout_rule_missing',
            count($people) === 1 ? $people[0]['entity_id'] : null,
        )['remediation_path'];
    }

    /**
     * @param array<string,mixed> $inputSnapshot
     * @param array<int,true> $withoutPayout osoby, kterým se nic nevyplácí
     * @return list<array{entity_type:string,entity_id:int,label:string}>
     */
    public static function missingPayoutRules(array $inputSnapshot, array $withoutPayout = []): array
    {
        $people = $inputSnapshot['people'] ?? null;
        if (!is_array($people)) {
            return [];
        }
        $missing = [];
        foreach ($people as $person) {
            if (!is_array($person) || array_is_list($person)) {
                continue;
            }
            $employee = $person['employee'] ?? null;
            if (!is_array($employee) || array_is_list($employee)) {
                continue;
            }
            $employeeId = $employee['id'] ?? null;
            if (!is_int($employeeId) || $employeeId <= 0) {
                continue;
            }
            $rules = $person['payout_rules'] ?? null;
            if ((is_array($rules) && $rules !== []) || isset($withoutPayout[$employeeId])) {
                continue;
            }
            $name = $employee['full_name'] ?? null;
            $missing[] = [
                'entity_type' => 'employee',
                'entity_id' => $employeeId,
                'label' => is_string($name) && trim($name) !== ''
                    ? trim($name)
                    : "zaměstnanec č. {$employeeId}",
            ];
        }

        return $missing;
    }
}
