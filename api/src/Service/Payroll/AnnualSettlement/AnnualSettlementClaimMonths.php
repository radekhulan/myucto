<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\AnnualSettlement;

use MyInvoice\Service\Payroll\IncomeTax\StudentTaxCredit;
use MyInvoice\Service\Payroll\IncomeTax\TaxCreditKind;
use MyInvoice\Service\Payroll\IncomeTax\TaxEvidenceStatus;
use MyInvoice\Service\Payroll\IncomeTax\TaxpayerCreditEntitlement;
use MyInvoice\Service\Payroll\PayrollChildReference;

/**
 * Převod evidovaných intervalů nároku na POČET MĚSÍCŮ v roce.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Proč se počítá z evidence, a ne z toho, co se měsíčně uplatnilo
 * ─────────────────────────────────────────────────────────────────────────────
 * Měsíční sleva je podle § 35d odst. 3 omezená výší zálohy — kdo měl v květnu
 * nízkou mzdu, dostal slevu jen částečně. Z uplatněné částky proto nárok zpětně
 * odvodit nejde a dělení dvanáctinou by vyrobilo nesmysl. Zákon navíc říká
 * úplně jinou věc: nárok se posuzuje podle SPLNĚNÍ PODMÍNEK, ne podle výplaty.
 *
 *   § 35ba odst. 3: „…o částku ve výši jedné dvanáctiny za každý kalendářní
 *   měsíc, NA JEHOŽ POČÁTKU byly podmínky pro uplatnění nároku na slevu na dani
 *   splněny."
 *
 *   § 35c odst. 10: „…lze poskytnout daňové zvýhodnění ve výši 1/12 za každý
 *   kalendářní měsíc, NA JEHOŽ POČÁTKU byly splněny podmínky pro jeho uplatnění."
 *
 * Testuje se tedy PRVNÍ DEN měsíce — stejně jako to dělá měsíční větev
 * (EvidenceInterval::includesMonthStart). Nárok vzniklý 20. března se do března
 * nepočítá. Výjimky z druhé věty § 35c odst. 10 (měsíc narození, osvojení,
 * převzetí do péče, zahájení studia) nese u dětí už interval nároku: eviduje
 * se po celých měsících a proti období vyživování ho staví
 * {@see \MyInvoice\Service\Payroll\IncomeTax\ChildCreditClaimWindow}.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Interval evidence je interval PODMÍNEK, ne trvání zaměstnání
 * ─────────────────────────────────────────────────────────────────────────────
 * `effective_from` / `effective_to` v `payroll_person_tax_credit_claims` NESMÍ
 * nést datum nástupu ani výstupu. Nese datum, od kdy (a do kdy) byly splněné
 * podmínky nároku — u invalidity den přiznání invalidního důchodu, u ZTP/P
 * platnost průkazu. § 35ba odst. 3 na trvání pracovního poměru u plátce nijak
 * nenavazuje:
 *
 *   „Poplatník může uplatnit slevu na dani podle odstavce 1 písm. b) až e)
 *   o částku ve výši jedné dvanáctiny za každý kalendářní měsíc, na jehož
 *   počátku byly podmínky pro uplatnění nároku na slevu na dani splněny."
 *
 * Zaměstnanec, který nastoupil 1. července a invalidní důchod pobírá od ledna,
 * má proto v ročním zúčtování DVANÁCT dvanáctin slevy na invaliditu, ne šest.
 * Klíčové proto je, co se do intervalu zapíše: ořezat ho datem nástupu (ať už
 * v UI, v importu, nebo dodatečným ořezem v tomhle kódu) by z ročního zúčtování
 * ukrojilo částku, na kterou poplatník nárok má. Interval se tu tedy VĚDOMĚ
 * nijak neprotíná s obdobím zaměstnání — na rozdíl od prohlášení a rezidentství
 * ({@see AnnualSettlementEvidenceMonths}), kde je vazba na plátce naopak
 * pojmovým znakem.
 *
 * Základní slevu na poplatníka [§ 35ba odst. 1 písm. a)] dvanáctinování NEBERE
 * vůbec — odstavec 3 ji ve výčtu nemá. Proto je ve výsledku vedená jako
 * `prorated = false`.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Fail-closed
 * ─────────────────────────────────────────────────────────────────────────────
 * Nedoložený nárok (§ 38l) se NEPOČÍTÁ ani jako nula — vrací se překážka.
 * Rozdíl je podstatný: nula znamená „nárok nebyl", překážka znamená „nevíme,
 * jestli byl". První by tiše snížilo přeplatek, druhé zúčtování zastaví.
 */
final class AnnualSettlementClaimMonths
{
    /**
     * @param list<array<string,mixed>> $rows řádky payroll_person_tax_credit_claims
     * @param bool $declarationSigned je u tohoto plátce za rozhodné období
     *        podepsané prohlášení k dani (§ 38k odst. 4)? Podpis je uplatněním
     *        slevy na poplatníka — viz {@see TaxpayerCreditEntitlement}.
     * @param list<array<string,mixed>> $declarationRows řádky
     *        payroll_person_tax_declarations; z nich se berou měsíce slevy na
     *        poplatníka, když ji řádek nároku zvlášť nenese
     * @return array{
     *   credits:list<AnnualSettlementCreditMonths>,
     *   blockers:list<AnnualSettlementBlocker>
     * }
     */
    public function credits(
        array $rows,
        int $taxYear,
        bool $declarationSigned,
        array $declarationRows,
    ): array {
        $months = [];
        $blockers = [];
        foreach ($rows as $row) {
            $kind = TaxCreditKind::tryFrom((string) ($row['credit_kind'] ?? ''));
            if ($kind === null) {
                $blockers[] = AnnualSettlementBlocker::CreditEvidenceUnverified;
                continue;
            }
            $covered = $this->coveredMonths(
                (string) ($row['effective_from'] ?? ''),
                self::nullableDate($row['effective_to'] ?? null),
                $taxYear,
            );
            if ($covered === []) {
                continue;
            }
            if (TaxEvidenceStatus::tryFrom((string) ($row['evidence_status'] ?? ''))
                !== TaxEvidenceStatus::Verified
            ) {
                $blockers[] = AnnualSettlementBlocker::CreditEvidenceUnverified;
                continue;
            }
            // Věková hranice ukončí nárok na slevu na studenta vždy; otevřený
            // interval je proto vada evidence, stejně jako v měsíční větvi
            // (`student-credit-interval-open`).
            if (StudentTaxCredit::isStudent($kind) && self::nullableDate($row['effective_to'] ?? null) === null) {
                $blockers[] = AnnualSettlementBlocker::CreditEvidenceUnverified;
                continue;
            }
            foreach ($covered as $month) {
                $months[$kind->value][$month] = true;
            }
        }

        // § 35ba odst. 1 písm. c) a d): základní a rozšířená sleva na invaliditu
        // se navzájem vylučují — nelze být současně invalidní v prvním či druhém
        // a ve třetím stupni. Souběh je vada evidence, ne součet.
        $basic = $months[TaxCreditKind::DisabilityBasic->value] ?? [];
        $extended = $months[TaxCreditKind::DisabilityExtended->value] ?? [];
        if (array_intersect_key($basic, $extended) !== []) {
            $blockers[] = AnnualSettlementBlocker::CreditEvidenceUnverified;
        }
        // § 35bc odst. 2: sleva na studenta je jedna, ať jde o soustavnou přípravu,
        // nebo o doktorské studium. Souběh obou druhů v měsíci je vada evidence.
        $student = $months[TaxCreditKind::Student->value] ?? [];
        $doctoral = $months[TaxCreditKind::StudentDoctoral->value] ?? [];
        if (array_intersect_key($student, $doctoral) !== []) {
            $blockers[] = AnnualSettlementBlocker::CreditEvidenceUnverified;
        }

        // Sleva na poplatníka podle § 35ba odst. 1 písm. a) náleží každému
        // poplatníkovi, který prohlášení podepsal — „nemá na ni nárok" tu
        // žádný legitimní tvar nemá. Dřív tady chybějící řádek nároku při
        // podepsaném prohlášení vracel překážku, zatímco měsíční výpočet slevu
        // tiše vynechal; obě větve teď odvozují slevu z prohlášení stejně
        // ({@see TaxpayerCreditEntitlement}). Bez podpisu plátce ke slevám
        // nepřihlíží (§ 38h odst. 5) a zúčtování padá na DeclarationNotSigned
        // / DeclarationUnverified, takže se tu nic neodvozuje.
        if ($declarationSigned) {
            foreach (TaxpayerCreditEntitlement::signedMonths($declarationRows, $taxYear) as $month) {
                $months[TaxCreditKind::Taxpayer->value][$month] = true;
            }
        }

        $credits = [];
        ksort($months);
        foreach ($months as $kindValue => $set) {
            $credits[] = new AnnualSettlementCreditMonths(
                TaxCreditKind::from($kindValue),
                count($set),
            );
        }

        return ['credits' => $credits, 'blockers' => self::unique($blockers)];
    }

    /**
     * Roční protějšek {@see \MyInvoice\Service\Payroll\IncomeTax\MonthlyEmploymentIncomeTaxCalculator}
     * — obě větve musí o pořadí rozhodovat stejně.
     *
     * Pořadí se určuje za společně hospodařící domácnost (§ 35c odst. 1), a to
     * včetně dětí s „N" (`credit_status = claimed_by_other`), na které
     * zvýhodnění uplatňuje jiná osoba. Ty proto vstupují do kontroly pořadí,
     * ale ne do částky: v `children` jsou jen děti s aspoň jedním uplatněným
     * měsícem, děti uvedené jen s „N" vrací zvlášť `claimed_by_other` — roční
     * JMHZ je musí uvést s maskou „N" (10451), aby pořadí ostatních dětí
     * nestálo na mezeře.
     *
     * @param list<array<string,mixed>> $rows řádky payroll_person_tax_child_claims
     * @return array{
     *   children:list<AnnualSettlementChildMonths>,
     *   claimed_by_other:list<array{child_reference:string,order:int,months:list<int>}>,
     *   blockers:list<AnnualSettlementBlocker>
     * }
     */
    public function children(array $rows, int $taxYear): array
    {
        $byChild = [];
        $blockers = [];
        foreach ($rows as $row) {
            $reference = (string) ($row['child_reference'] ?? '');
            $covered = $this->coveredMonths(
                (string) ($row['effective_from'] ?? ''),
                self::nullableDate($row['effective_to'] ?? null),
                $taxYear,
            );
            if ($reference === '' || $covered === []) {
                continue;
            }
            if (TaxEvidenceStatus::tryFrom((string) ($row['evidence_status'] ?? ''))
                !== TaxEvidenceStatus::Verified
            ) {
                $blockers[] = AnnualSettlementBlocker::ChildEvidenceUnverified;
                continue;
            }
            $creditStatus = (string) ($row['credit_status'] ?? 'claimed');
            if (!in_array($creditStatus, ['claimed', 'claimed_by_other'], true)) {
                $blockers[] = AnnualSettlementBlocker::ChildClaimConflict;
                continue;
            }
            $claimedByOther = $creditStatus === 'claimed_by_other';
            // § 38l odst. 3 písm. c) a § 35c odst. 9: bez potvrzení o společně
            // hospodařící domácnosti a bez vyloučení souběžného uplatnění druhým
            // poplatníkem nárok doložený není. U dítěte „N" zvýhodnění druhý
            // poplatník uplatňuje — tam se naopak vyloučení tvrdit nesmí.
            if ((int) ($row['shared_household_confirmed'] ?? 0) !== 1
                || (int) ($row['other_claimant_excluded'] ?? 0) !== ($claimedByOther ? 0 : 1)
            ) {
                $blockers[] = AnnualSettlementBlocker::ChildClaimConflict;
                continue;
            }
            $order = (int) ($row['child_order'] ?? 0);
            if ($order < 1) {
                $blockers[] = AnnualSettlementBlocker::ChildClaimConflict;
                continue;
            }
            $ztpP = (int) ($row['ztp_p'] ?? 0) === 1;
            if (!isset($byChild[$reference])) {
                $byChild[$reference] = [
                    'orders' => [],
                    'months' => [],
                    'ztp_p' => [],
                    'other_months' => [],
                ];
            }
            foreach ($covered as $month) {
                // Dítě má v jednom měsíci jedno pořadí. Dva řádky s různým
                // pořadím za týž měsíc si odporují.
                if (($byChild[$reference]['orders'][$month] ?? $order) !== $order) {
                    $blockers[] = AnnualSettlementBlocker::ChildClaimConflict;
                    continue;
                }
                $byChild[$reference]['orders'][$month] = $order;
                if ($claimedByOther) {
                    $byChild[$reference]['other_months'][$month] = true;
                    continue;
                }
                $byChild[$reference]['months'][$month] = true;
                if ($ztpP) {
                    $byChild[$reference]['ztp_p'][$month] = true;
                }
            }
        }

        // Pořadí id dítěte, ne textu odkazu (PayrollChildReference).
        $byChild = PayrollChildReference::sortByDependantId($byChild);
        $children = [];
        $claimedByOtherChildren = [];
        $orders = [];
        $monthsWithClaim = [];
        foreach ($byChild as $reference => $data) {
            // Týž měsíc nemůže být uplatněný a zároveň „N".
            if (array_intersect_key($data['months'], $data['other_months']) !== []) {
                $blockers[] = AnnualSettlementBlocker::ChildClaimConflict;
                continue;
            }
            // § 35c odst. 10: nárok i výše se posuzují za každý měsíc zvlášť,
            // pořadí se tedy může během roku změnit (starší dítě dostuduje).
            foreach ($data['orders'] as $month => $order) {
                $orders[$month][] = $order;
            }
            ksort($data['orders']);
            if ($data['months'] === []) {
                $otherMonths = array_map('intval', array_keys($data['other_months']));
                sort($otherMonths);
                $claimedByOtherChildren[] = [
                    'child_reference' => (string) $reference,
                    'order' => $data['orders'][$otherMonths[0]],
                    'months' => $otherMonths,
                ];
                continue;
            }
            $claimedMonths = array_map('intval', array_keys($data['months']));
            sort($claimedMonths);
            $ztpPClaimedMonths = array_map('intval', array_keys($data['ztp_p']));
            sort($ztpPClaimedMonths);
            $claimedOrders = array_intersect_key($data['orders'], $data['months']);
            foreach (array_keys($claimedOrders) as $month) {
                $monthsWithClaim[$month] = true;
            }
            $children[] = new AnnualSettlementChildMonths(
                (string) $reference,
                $claimedOrders[$claimedMonths[0]],
                count($claimedMonths),
                count($ztpPClaimedMonths),
                $claimedMonths,
                $ztpPClaimedMonths,
                count(array_unique($claimedOrders)) > 1 ? $claimedOrders : [],
            );
        }

        // Výstup v pořadí nároku (§ 35c odst. 1), při shodě podle id dítěte. Kontroly výše
        // procházejí děti v pořadí id, aby blokátor nezávisel na pořadí řádků.
        usort($children, static fn (AnnualSettlementChildMonths $a, AnnualSettlementChildMonths $b): int =>
            PayrollChildReference::compareByClaimOrder($a->order, $a->childReference, $b->order, $b->childReference));
        usort($claimedByOtherChildren, static fn (array $a, array $b): int =>
            PayrollChildReference::compareByClaimOrder($a['order'], $a['child_reference'], $b['order'], $b['child_reference']));

        // Pořadí musí v každém měsíci tvořit souvislou řadu od jedné bez opakování,
        // stejně jako v měsíční větvi (`tax-child-order-gap`). Mezera znamená, že se
        // buď na dítě zapomnělo, nebo je pořadí špatně; obojí mění částku. V měsíci,
        // kdy poplatník žádné dítě neuplatňuje, se pořadí neposuzuje.
        foreach (array_intersect_key($orders, $monthsWithClaim) as $monthOrders) {
            sort($monthOrders);
            if ($monthOrders !== range(1, count($monthOrders))) {
                $blockers[] = AnnualSettlementBlocker::ChildClaimConflict;
                break;
            }
        }

        return [
            'children' => $children,
            'claimed_by_other' => $children === [] ? [] : $claimedByOtherChildren,
            'blockers' => self::unique($blockers),
        ];
    }

    /**
     * Měsíce roku, na jejichž POČÁTKU interval platil.
     *
     * @return list<int>
     */
    private function coveredMonths(
        string $effectiveFrom,
        ?string $effectiveTo,
        int $taxYear,
    ): array {
        $months = [];
        for ($month = 1; $month <= AnnualTaxRates::MONTHS_IN_YEAR; $month++) {
            $monthStart = sprintf('%04d-%02d-01', $taxYear, $month);
            if ($effectiveFrom <= $monthStart
                && ($effectiveTo === null || $effectiveTo >= $monthStart)
            ) {
                $months[] = $month;
            }
        }

        return $months;
    }

    private static function nullableDate(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param list<AnnualSettlementBlocker> $blockers
     * @return list<AnnualSettlementBlocker>
     */
    private static function unique(array $blockers): array
    {
        $unique = [];
        foreach ($blockers as $blocker) {
            $unique[$blocker->value] = $blocker;
        }
        ksort($unique);

        return array_values($unique);
    }
}
