<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\AnnualSettlement;

use DateTimeImmutable;
use MyInvoice\Service\Payroll\IncomeTax\ExternalEmployerTaxCertificate;
use MyInvoice\Service\Payroll\IncomeTax\TaxDeclarationStatus;
use MyInvoice\Service\Payroll\IncomeTax\TaxResidence;
use MyInvoice\Service\Payroll\Migration\PayrollEmploymentMonths;

/**
 * Posouzení podmínek § 38ch — smí se roční zúčtování vůbec provést?
 *
 * Oddělené od výpočtu schválně. Výpočet je čistá aritmetika nad kumulacemi;
 * tohle je právní posouzení proti kalendáři a evidenci. Kdyby to bylo v jedné
 * třídě, nešlo by otestovat ani jedno bez druhého — a hlavně by se dalo tiše
 * obejít, protože výpočet by uměl vrátit číslo i tam, kde na něj není nárok.
 *
 * Vrací SEZNAM překážek, ne první nalezenou. Uživatel, který má tři chybějící
 * podklady, se o nich má dozvědět najednou, ne třikrát po sobě.
 */
final class AnnualSettlementEligibility
{
    /**
     * @param list<AnnualSettlementBlocker> $externalBlockers
     *        Překážky zjištěné jinde (kumulace chybí, ruleset nepokrývá rok,
     *        zúčtování už proběhlo) — posouzení je jen převezme, aby výsledek
     *        nesl úplný seznam.
     * @param list<AnnualSettlementCreditMonths> $credits
     * @param list<AnnualSettlementChildMonths> $children
     * @return list<AnnualSettlementBlocker>
     */
    public function evaluate(
        AnnualSettlementRequest $request,
        TaxDeclarationStatus $declarationStatus,
        TaxResidence $residence,
        DateTimeImmutable $today,
        array $externalBlockers = [],
        array $credits = [],
        array $children = [],
        bool $enforcementCreditOnly = false,
    ): array {
        $blockers = $externalBlockers;
        $taxYear = $request->taxYear;
        $day = $today->setTime(0, 0);

        // Neúplné dvojice pole+datum. Dřív je odmítal konstruktor žádosti a
        // evidence se kvůli nim vůbec neuložila; posouzení je jediné správné
        // místo — uložit jde cokoli, provést jen to doložené.
        foreach ($request->incompletenessBlockers() as $blocker) {
            $blockers[] = $blocker;
        }

        // § 38ch odst. 1: o zúčtování musí být požádáno, a to do 15. února.
        $blockers = match ($request->status) {
            AnnualSettlementRequestStatus::Requested => $blockers,
            AnnualSettlementRequestStatus::NotRequested,
            AnnualSettlementRequestStatus::Withdrawn,
            AnnualSettlementRequestStatus::Unknown =>
                [...$blockers, AnnualSettlementBlocker::NotRequested],
        };
        if ($request->status === AnnualSettlementRequestStatus::Requested
            && $request->requestedOn !== null
        ) {
            $requested = $request->requestedOn->setTime(0, 0);
            if ($requested > AnnualSettlementStatute::requestDeadline($taxYear)) {
                $blockers[] = AnnualSettlementBlocker::RequestedAfterDeadline;
            } elseif ($requested > $day && $day >= AnnualSettlementStatute::settlementEarliest($taxYear)) {
                $blockers[] = AnnualSettlementBlocker::RequestDateInFuture;
            }
        }

        // § 38k odst. 4 a § 38ch odst. 1: prohlášení k dani u tohoto plátce.
        $blockers = match ($declarationStatus) {
            TaxDeclarationStatus::Signed => $blockers,
            TaxDeclarationStatus::NotSigned =>
                [...$blockers, AnnualSettlementBlocker::DeclarationNotSigned],
            TaxDeclarationStatus::Unverified =>
                [...$blockers, AnnualSettlementBlocker::DeclarationUnverified],
        };

        // § 38ch odst. 3: doklady od všech předchozích plátců do 15. února.
        $blockers = match ($request->priorEmployers) {
            AnnualSettlementPriorEmployers::None,
            AnnualSettlementPriorEmployers::AllDocumented => $blockers,
            AnnualSettlementPriorEmployers::Missing,
            AnnualSettlementPriorEmployers::Unknown =>
                [...$blockers, AnnualSettlementBlocker::PriorEmployerDocumentsMissing],
        };
        if ($request->priorEmployers === AnnualSettlementPriorEmployers::AllDocumented
            && $request->priorDocumentsReceivedOn !== null
        ) {
            $received = $request->priorDocumentsReceivedOn->setTime(0, 0);
            if ($received > AnnualSettlementStatute::priorDocumentsDeadline($taxYear)) {
                $blockers[] = AnnualSettlementBlocker::PriorEmployerDocumentsLate;
            } elseif ($received > $day) {
                $blockers[] = AnnualSettlementBlocker::PriorEmployerDocumentsMissing;
            }
        }

        // § 38ch odst. 1 věta druhá ve spojení s § 38g.
        $blockers = match ($request->filingObligation) {
            AnnualSettlementFilingObligation::None => $blockers,
            AnnualSettlementFilingObligation::Required =>
                [...$blockers, AnnualSettlementBlocker::MustFileTaxReturn],
            AnnualSettlementFilingObligation::Unknown =>
                [...$blockers, AnnualSettlementBlocker::FilingObligationUnknown],
        };

        // § 38h odst. 6: položky uplatňované až ročně. Evidované (`Present`)
        // posoudí výpočet; soulad žádosti s evidencí hlídá služba zúčtování.
        $blockers = match ($request->annualClaims) {
            AnnualSettlementAnnualClaims::None,
            AnnualSettlementAnnualClaims::Present => $blockers,
            AnnualSettlementAnnualClaims::PresentUnsupported =>
                [...$blockers, AnnualSettlementBlocker::AnnualOnlyClaimsUnsupported],
            AnnualSettlementAnnualClaims::Unknown =>
                [...$blockers, AnnualSettlementBlocker::AnnualOnlyClaimsUnknown],
        };

        if ($residence === TaxResidence::Unverified
            || ($residence === TaxResidence::NonResident && (
                $children !== []
                || array_any($credits, static fn (AnnualSettlementCreditMonths $credit): bool =>
                    !$credit->kind->canBeClaimedByNonResident())
                || ($request->annualClaims === AnnualSettlementAnnualClaims::Present && !$enforcementCreditOnly)
            ))
        ) {
            $blockers[] = AnnualSettlementBlocker::NonResident;
        }

        // § 38ch odst. 1 a 4: zúčtování je úkon nad UPLYNULÝM zdaňovacím
        // obdobím. Lhůta má dva konce — dokud rok neskončil, není z čeho
        // počítat úhrn, a roční sleva na poplatníka se přitom nekrátí, takže by
        // z půlky roku vyšel přeplatek, který poplatníkovi nenáleží.
        if ($day < AnnualSettlementStatute::settlementEarliest($taxYear)) {
            $blockers[] = AnnualSettlementBlocker::TaxYearNotFinished;
        }

        if ($day > AnnualSettlementStatute::regularProcessingEnds($taxYear)) {
            $blockers[] = AnnualSettlementBlocker::SettlementDeadlinePassed;
        }

        $unique = [];
        foreach ($blockers as $blocker) {
            $unique[$blocker->value] = $blocker;
        }
        ksort($unique);

        return array_values($unique);
    }

    /**
     * @param list<ExternalEmployerTaxCertificate> $certificates
     * @param list<array{start_date:?string,end_date:?string}> $employments
     * @param list<int> $withoutConflict měsíce, jejichž souběh s předchozím plátcem zúčtování nebrání:
     *        jen příjmy podle § 6 odst. 4 bez prohlášení, nebo žádný zúčtovaný příjem
     * @return list<AnnualSettlementBlocker>
     */
    public function priorEmployerBlockers(
        AnnualSettlementRequest $request,
        array $certificates,
        array $employments,
        DateTimeImmutable $today,
        array $withoutConflict = [],
    ): array {
        if ($request->priorEmployers === AnnualSettlementPriorEmployers::AllDocumented && $certificates === []) {
            return [AnnualSettlementBlocker::PriorEmployerDocumentsMissing];
        }
        if ($request->priorEmployers === AnnualSettlementPriorEmployers::None && $certificates !== []) {
            return [AnnualSettlementBlocker::PriorEmployerDocumentsInconsistent];
        }

        $blockers = [];
        $yearEnd = sprintf('%04d-12-31', $request->taxYear);
        $latestEnd = $employments === [] ? null : max(array_map(
            static fn (array $row): string => $row['end_date'] ?? $yearEnd,
            $employments,
        ));
        foreach ($certificates as $certificate) {
            if ($certificate->receivedOn !== null && $certificate->receivedOn > $today->format('Y-m-d')) {
                $blockers[] = AnnualSettlementBlocker::PriorEmployerDocumentsMissing;
            }
            $from = $certificate->employmentFrom;
            if ($from === null) {
                continue;
            }
            $to = $certificate->employmentTo ?? $yearEnd;
            if ($latestEnd !== null && $from > $latestEnd) {
                $blockers[] = AnnualSettlementBlocker::PriorEmployerDocumentsInconsistent;
                continue;
            }
            foreach ($employments as $row) {
                if ($row['start_date'] === null) {
                    continue;
                }
                $start = max($from, $row['start_date']);
                $end = min($to, $row['end_date'] ?? $yearEnd);
                if ($start > $end) {
                    continue;
                }
                $overlap = PayrollEmploymentMonths::covered(
                    [['start_date' => $start, 'end_date' => $end]], $request->taxYear,
                );
                if (array_diff($overlap, $withoutConflict) !== []) {
                    $blockers[] = AnnualSettlementBlocker::PriorEmployerDocumentsInconsistent;
                    break;
                }
            }
        }

        return $blockers;
    }
}
