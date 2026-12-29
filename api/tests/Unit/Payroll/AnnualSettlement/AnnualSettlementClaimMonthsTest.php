<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\AnnualSettlement;

use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementBlocker;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementClaimMonths;
use MyInvoice\Service\Payroll\IncomeTax\TaxCreditKind;
use PHPUnit\Framework\TestCase;

/**
 * Převod evidovaných intervalů na měsíce podle § 35ba odst. 3 a § 35c odst. 10.
 *
 * Podmínka „na jehož POČÁTKU byly splněny podmínky" je tu to jediné podstatné —
 * a zároveň to, co se nejsnáz udělá špatně.
 */
final class AnnualSettlementClaimMonthsTest extends TestCase
{
    private const YEAR = 2026;

    public function testFullYearClaimCountsTwelveMonths(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [$this->creditRow('taxpayer', '2020-01-01', null)],
            self::YEAR,
            true,
            [$this->signedDeclaration('2020-01-01')],
        );

        self::assertSame([], $result['blockers']);
        self::assertCount(1, $result['credits']);
        self::assertSame(TaxCreditKind::Taxpayer, $result['credits'][0]->kind);
        self::assertSame(12, $result['credits'][0]->months);
    }

    /**
     * Nárok vzniklý uprostřed měsíce se do toho měsíce NEPOČÍTÁ — § 35ba
     * odst. 3 testuje počátek měsíce. Nárok od 20. března proto začíná dubnem.
     */
    public function testClaimStartingMidMonthSkipsThatMonth(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [$this->creditRow('ztp-p', sprintf('%04d-03-20', self::YEAR), null)],
            self::YEAR,
            false,
            [],
        );

        self::assertSame([], $result['blockers']);
        self::assertSame(9, $result['credits'][0]->months);
    }

    /** Nárok, který skončil 31. srpna, se počítá včetně srpna. */
    public function testClaimEndingAtMonthEndCountsThatMonth(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [$this->creditRow(
                'disability-basic',
                sprintf('%04d-01-01', self::YEAR),
                sprintf('%04d-08-31', self::YEAR),
            )],
            self::YEAR,
            false,
            [],
        );

        self::assertSame(8, $result['credits'][0]->months);
    }

    /** Dva navazující intervaly téže slevy se sčítají bez dvojího započtení. */
    public function testOverlappingIntervalsAreCountedOnce(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [
                $this->creditRow(
                    'taxpayer',
                    sprintf('%04d-01-01', self::YEAR),
                    sprintf('%04d-06-30', self::YEAR),
                ),
                $this->creditRow(
                    'taxpayer',
                    sprintf('%04d-05-01', self::YEAR),
                    null,
                ),
            ],
            self::YEAR,
            true,
            [$this->signedDeclaration('2020-01-01')],
        );

        self::assertSame([], $result['blockers']);
        self::assertCount(1, $result['credits']);
        self::assertSame(12, $result['credits'][0]->months);
    }

    /** § 38l: nedoložený nárok se nepočítá ani jako nula — zastaví zúčtování. */
    public function testUnverifiedCreditEvidenceBlocks(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [$this->creditRow('taxpayer', '2020-01-01', null, 'unverified')],
            self::YEAR,
            false,
            [],
        );

        self::assertSame(
            [AnnualSettlementBlocker::CreditEvidenceUnverified->value],
            self::codes($result['blockers']),
        );
        self::assertSame([], $result['credits']);
    }

    /** § 35ba odst. 1 písm. c) a d): obě invalidity současně nejdou. */
    public function testOverlappingDisabilityCreditsBlock(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [
                $this->creditRow('disability-basic', '2020-01-01', null),
                $this->creditRow('disability-extended', '2020-01-01', null),
            ],
            self::YEAR,
            false,
            [],
        );

        self::assertSame(
            [AnnualSettlementBlocker::CreditEvidenceUnverified->value],
            self::codes($result['blockers']),
        );
    }

    /**
     * UI-14: podepsané prohlášení JE uplatněním slevy na poplatníka. Řádek
     * nároku navíc není potřeba — sleva vznikne z prohlášení, stejně jako
     * v měsíční větvi, a nic se neblokuje.
     */
    public function testSignedDeclarationClaimsTaxpayerCreditWithoutClaimRow(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [$this->creditRow('ztp-p', sprintf('%04d-01-01', self::YEAR), null)],
            self::YEAR,
            true,
            [$this->signedDeclaration('2020-01-01')],
        );

        self::assertSame([], $result['blockers']);
        $months = [];
        foreach ($result['credits'] as $credit) {
            $months[$credit->kind->value] = $credit->months;
        }
        self::assertSame(['taxpayer' => 12, 'ztp-p' => 12], $months);
    }

    /** Bez jediného řádku nároku: sleva na poplatníka za měsíce s podpisem. */
    public function testSignedDeclarationWithoutAnyCreditRowClaimsTaxpayerCredit(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [],
            self::YEAR,
            true,
            [
                $this->declarationRow('not-signed', sprintf('%04d-01-01', self::YEAR), sprintf('%04d-02-28', self::YEAR)),
                $this->signedDeclaration(sprintf('%04d-03-01', self::YEAR)),
            ],
        );

        self::assertSame([], $result['blockers']);
        self::assertCount(1, $result['credits']);
        self::assertSame(TaxCreditKind::Taxpayer, $result['credits'][0]->kind);
        self::assertSame(10, $result['credits'][0]->months);
    }

    /**
     * W28 / V-19. § 35ba odst. 3 váže dvanáctiny na SPLNĚNÍ PODMÍNEK, ne na
     * trvání zaměstnání u plátce: „…o částku ve výši jedné dvanáctiny za každý
     * kalendářní měsíc, na jehož počátku byly podmínky pro uplatnění nároku na
     * slevu na dani splněny."
     *
     * Zaměstnanec, který nastoupil 1. července a invalidní důchod pobírá od
     * ledna, má proto DVANÁCT dvanáctin slevy na invaliditu, ne šest. Ořezat
     * interval datem nástupu by mu ukrojilo polovinu slevy — tenhle test to
     * uzamyká. Interval nároku se tedy vědomě nijak neprotíná s obdobím
     * zaměstnání (na rozdíl od prohlášení a rezidentství).
     */
    public function testDisabilityCreditIsNotClippedByTheHireDate(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [
                // Nárok na slevu na invaliditu trvá celý rok…
                $this->creditRow('disability-basic', '2019-05-01', null),
                // …i když u tohohle plátce zaměstnání začalo až v červenci.
                $this->creditRow('taxpayer', sprintf('%04d-07-01', self::YEAR), null),
            ],
            self::YEAR,
            true,
            [$this->signedDeclaration(sprintf('%04d-07-01', self::YEAR))],
        );

        self::assertSame([], $result['blockers']);
        $months = [];
        foreach ($result['credits'] as $credit) {
            $months[$credit->kind->value] = $credit->months;
        }
        self::assertSame(12, $months['disability-basic'] ?? null);
        self::assertSame(6, $months['taxpayer'] ?? null);
    }

    /**
     * Nepodepsané prohlášení je legitimní stav — zúčtování stejně padá na
     * DeclarationNotSigned, takže tady se druhá překážka nevyrábí.
     */
    public function testUnsignedDeclarationWithoutTaxpayerCreditDoesNotBlockHere(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits([], self::YEAR, false, []);

        self::assertSame([], $result['blockers']);
        self::assertSame([], $result['credits']);
    }

    /**
     * Nedoložený řádek nároku dál zastaví zúčtování — stejně jako v měsíční
     * větvi (`tax_credit_evidence_unverified`). Slevu na poplatníka ale nese
     * podepsané prohlášení, takže druhá překážka „chybí sleva" nevzniká.
     */
    public function testUnverifiedTaxpayerCreditWithSignedDeclarationBlocksOnce(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [$this->creditRow('taxpayer', '2020-01-01', null, 'unverified')],
            self::YEAR,
            true,
            [$this->signedDeclaration('2020-01-01')],
        );

        self::assertSame(
            [AnnualSettlementBlocker::CreditEvidenceUnverified->value],
            self::codes($result['blockers']),
        );
    }

    /**
     * Zaměstnanec, který nastoupil v půli roku: sleva na poplatníka se podle
     * § 35ba odst. 1 písm. a) nekrátí, takže stačí jediný měsíc nároku — ale
     * ten řádek tam být musí.
     */
    public function testTaxpayerCreditForPartOfYearSatisfiesTheEvidenceCheck(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [$this->creditRow('taxpayer', sprintf('%04d-07-01', self::YEAR), null)],
            self::YEAR,
            true,
            [$this->signedDeclaration(sprintf('%04d-07-01', self::YEAR))],
        );

        self::assertSame([], $result['blockers']);
        self::assertSame(6, $result['credits'][0]->months);
    }

    /** Interval mimo zdaňovací období nepřidá ani měsíc, ani překážku. */
    public function testClaimOutsideTheYearIsIgnored(): void
    {
        $result = (new AnnualSettlementClaimMonths())->credits(
            [$this->creditRow(
                'taxpayer',
                sprintf('%04d-01-01', self::YEAR + 1),
                null,
                'unverified',
            )],
            self::YEAR,
            false,
            [],
        );

        self::assertSame([], $result['blockers']);
        self::assertSame([], $result['credits']);
    }

    /**
     * Děti jdou v pořadí id dítěte. Odkaz `dependant-<id>` řazený jako text by dal
     * `dependant-100` před `dependant-99` a roční zúčtování by ukázalo 2. dítě před 1.
     */
    public function testChildrenFollowNumericDependantIdAcrossDigitBoundary(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [
                $this->childRow('dependant-100', 2, sprintf('%04d-01-01', self::YEAR), null),
                $this->childRow('dependant-99', 1, sprintf('%04d-01-01', self::YEAR), null),
            ],
            self::YEAR,
        );

        self::assertSame([], $result['blockers']);
        self::assertSame(
            ['dependant-99', 'dependant-100'],
            array_map(static fn ($child): string => $child->childReference, $result['children']),
        );
    }

    /** Odkaz jiného tvaru (převzatá data) zúčtování neshodí a řadí se podle pořadí nároku jako ostatní. */
    public function testChildReferenceOfOtherShapeFollowsClaimOrder(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [
                $this->childRow('dependant-5', 2, sprintf('%04d-01-01', self::YEAR), null),
                $this->childRow('child-a', 1, sprintf('%04d-01-01', self::YEAR), null),
            ],
            self::YEAR,
        );

        self::assertSame([], $result['blockers']);
        self::assertSame(
            ['child-a', 'dependant-5'],
            array_map(static fn ($child): string => $child->childReference, $result['children']),
        );
    }

    /**
     * Issue #420: dítě zadané dřív (nižší id) je 2. dítě, dítě zadané později 1. dítě.
     * Roční zúčtování je uvádí v pořadí nároku (§ 35c odst. 1), ne v pořadí id. Dítě „N"
     * stojí podle svého pořadí mezi ostatními.
     */
    public function testChildrenFollowClaimOrderNotDependantId(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [
                $this->childRow('dependant-7', 3, sprintf('%04d-01-01', self::YEAR), null),
                $this->childRow('dependant-8', 1, sprintf('%04d-01-01', self::YEAR), null),
                $this->childRow('dependant-3', 2, sprintf('%04d-01-01', self::YEAR), null, otherExcluded: 0, creditStatus: 'claimed_by_other'),
            ],
            self::YEAR,
        );

        self::assertSame([], $result['blockers']);
        self::assertSame(
            ['dependant-8', 'dependant-7'],
            array_map(static fn ($child): string => $child->childReference, $result['children']),
        );
        self::assertSame(['dependant-3'], array_column($result['claimed_by_other'], 'child_reference'));
    }

    /** § 35c odst. 7: měsíce s průkazem ZTP/P jsou podmnožinou měsíců nároku. */
    public function testChildZtpPMonthsAreASubsetOfClaimedMonths(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [
                $this->childRow(
                    'child-a',
                    1,
                    sprintf('%04d-01-01', self::YEAR),
                    sprintf('%04d-06-30', self::YEAR),
                    ztpP: 0,
                ),
                $this->childRow(
                    'child-a',
                    1,
                    sprintf('%04d-07-01', self::YEAR),
                    null,
                    ztpP: 1,
                ),
            ],
            self::YEAR,
        );

        self::assertSame([], $result['blockers']);
        self::assertCount(1, $result['children']);
        self::assertSame(12, $result['children'][0]->months);
        self::assertSame(6, $result['children'][0]->ztpPMonths);
        self::assertSame(range(1, 12), $result['children'][0]->claimedMonths);
        self::assertSame(range(7, 12), $result['children'][0]->ztpPClaimedMonths);
        self::assertSame(range(1, 12), $result['children'][0]->toArray()['claimed_months']);
        self::assertSame(range(7, 12), $result['children'][0]->toArray()['ztp_p_claimed_months']);
    }

    /** § 35c odst. 10: pořadí se posuzuje po měsících, mladší dítě po starším postoupí. */
    public function testChildOrderMayChangeWithinTheYear(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [
                $this->childRow('dependant-1', 1, '2020-01-01', sprintf('%04d-06-30', self::YEAR)),
                $this->childRow('dependant-2', 2, '2020-01-01', sprintf('%04d-06-30', self::YEAR)),
                $this->childRow('dependant-2', 1, sprintf('%04d-07-01', self::YEAR), null, ztpP: 1),
            ],
            self::YEAR,
        );

        self::assertSame([], self::codes($result['blockers']));
        [$older, $younger] = $result['children'];
        self::assertSame([], $older->orderByMonth);
        self::assertArrayNotHasKey('order_by_month', $older->toArray());
        self::assertSame(2, $younger->order);
        self::assertSame([2, 1], [$younger->orderInMonth(6), $younger->orderInMonth(7)]);
        self::assertSame([
            2 => ['months' => 6, 'ztp_p_months' => 0],
            1 => ['months' => 6, 'ztp_p_months' => 6],
        ], $younger->monthsByOrder());
    }

    /** @param list<array{0:string,1:int,2:string,3:?string}> $rows */
    #[\PHPUnit\Framework\Attributes\DataProvider('conflictingMonthlyOrders')]
    public function testMonthlyOrderMustFormASequenceInEveryMonth(array $rows): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            array_map(fn (array $row): array => $this->childRow(...$row), $rows),
            self::YEAR,
        );

        self::assertSame([AnnualSettlementBlocker::ChildClaimConflict->value], self::codes($result['blockers']));
    }

    public static function conflictingMonthlyOrders(): iterable
    {
        yield 'samotné druhé dítě od července' => [[
            ['dependant-1', 1, '2020-01-01', self::YEAR . '-06-30'],
            ['dependant-2', 2, '2020-01-01', null],
        ]];
        yield 'dvě první děti v červenci' => [[
            ['dependant-1', 1, '2020-01-01', self::YEAR . '-07-31'],
            ['dependant-2', 2, '2020-01-01', self::YEAR . '-06-30'],
            ['dependant-2', 1, self::YEAR . '-07-01', null],
        ]];
        yield 'dvě pořadí téhož dítěte v měsíci' => [[
            ['dependant-1', 1, '2020-01-01', null],
            ['dependant-1', 2, self::YEAR . '-07-01', null],
        ]];
    }

    /** Mezera v pořadí znamená, že se na dítě zapomnělo — částka by byla jiná. */
    public function testGapInChildOrderBlocks(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [
                $this->childRow('child-a', 1, '2020-01-01', null),
                $this->childRow('child-c', 3, '2020-01-01', null),
            ],
            self::YEAR,
        );

        self::assertSame(
            [AnnualSettlementBlocker::ChildClaimConflict->value],
            self::codes($result['blockers']),
        );
    }

    /** § 35c odst. 9 a § 38l odst. 3 písm. c): bez potvrzení nárok doložený není. */
    public function testUnconfirmedHouseholdBlocks(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [$this->childRow(
                'child-a',
                1,
                '2020-01-01',
                null,
                sharedHousehold: 0,
            )],
            self::YEAR,
        );

        self::assertSame(
            [AnnualSettlementBlocker::ChildClaimConflict->value],
            self::codes($result['blockers']),
        );
        self::assertSame([], $result['children']);
    }

    /**
     * § 35c odst. 1 a 9: první dítě domácnosti uplatňuje jiná osoba, zaměstnanec
     * druhé. Dítě „N" drží pořadí 1, takže mezera nevzniká; do částky nejde,
     * roční JMHZ ho ale musí uvést (10451).
     */
    public function testChildClaimedByOtherFillsTheOrderGap(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [
                $this->childRow(
                    'child-a',
                    1,
                    '2020-01-01',
                    null,
                    otherExcluded: 0,
                    creditStatus: 'claimed_by_other',
                ),
                $this->childRow('child-b', 2, '2020-01-01', null),
            ],
            self::YEAR,
        );

        self::assertSame([], $result['blockers']);
        self::assertCount(1, $result['children']);
        self::assertSame('child-b', $result['children'][0]->childReference);
        self::assertSame(2, $result['children'][0]->order);
        self::assertSame(
            [['child_reference' => 'child-a', 'order' => 1, 'months' => range(1, 12)]],
            $result['claimed_by_other'],
        );
    }

    /** Bez dítěte „N" je samotné druhé dítě mezerou v pořadí. */
    public function testSecondChildAloneStillBlocks(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [$this->childRow('child-b', 2, '2020-01-01', null)],
            self::YEAR,
        );

        self::assertSame(
            [AnnualSettlementBlocker::ChildClaimConflict->value],
            self::codes($result['blockers']),
        );
    }

    /** Kdo uvádí jen děti „N", zvýhodnění nemá — nic se nepočítá ani neblokuje. */
    public function testOnlyChildrenClaimedByOtherYieldNothing(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [$this->childRow(
                'child-a',
                2,
                '2020-01-01',
                null,
                otherExcluded: 0,
                creditStatus: 'claimed_by_other',
            )],
            self::YEAR,
        );

        self::assertSame([], $result['blockers']);
        self::assertSame([], $result['children']);
        self::assertSame([], $result['claimed_by_other']);
    }

    /** Dítě „N" nesmí zároveň tvrdit, že zvýhodnění nikdo jiný neuplatňuje. */
    public function testChildClaimedByOtherWithExclusionBlocks(): void
    {
        $result = (new AnnualSettlementClaimMonths())->children(
            [
                $this->childRow(
                    'child-a',
                    1,
                    '2020-01-01',
                    null,
                    creditStatus: 'claimed_by_other',
                ),
                $this->childRow('child-b', 2, '2020-01-01', null),
            ],
            self::YEAR,
        );

        self::assertContains(
            AnnualSettlementBlocker::ChildClaimConflict->value,
            self::codes($result['blockers']),
        );
    }

    /** @return array<string,mixed> */
    private function creditRow(
        string $kind,
        string $from,
        ?string $to,
        string $evidence = 'verified',
    ): array {
        return [
            'credit_kind' => $kind,
            'evidence_status' => $evidence,
            'effective_from' => $from,
            'effective_to' => $to,
        ];
    }

    /** @return array<string,mixed> */
    private function signedDeclaration(string $from): array
    {
        return $this->declarationRow('signed', $from, null);
    }

    /** @return array<string,mixed> */
    private function declarationRow(string $status, string $from, ?string $to): array
    {
        return [
            'status' => $status,
            'effective_from' => $from,
            'effective_to' => $to,
        ];
    }

    /** @return array<string,mixed> */
    private function childRow(
        string $reference,
        int $order,
        string $from,
        ?string $to,
        int $ztpP = 0,
        int $sharedHousehold = 1,
        int $otherExcluded = 1,
        string $evidence = 'verified',
        string $creditStatus = 'claimed',
    ): array {
        return [
            'child_reference' => $reference,
            'child_order' => $order,
            'credit_status' => $creditStatus,
            'ztp_p' => $ztpP,
            'evidence_status' => $evidence,
            'shared_household_confirmed' => $sharedHousehold,
            'other_claimant_excluded' => $otherExcluded,
            'effective_from' => $from,
            'effective_to' => $to,
        ];
    }

    /**
     * @param list<AnnualSettlementBlocker> $blockers
     * @return list<string>
     */
    private static function codes(array $blockers): array
    {
        return array_map(
            static fn (AnnualSettlementBlocker $blocker): string => $blocker->value,
            $blockers,
        );
    }
}
