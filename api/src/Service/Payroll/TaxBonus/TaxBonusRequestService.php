<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\TaxBonus;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollTaxBonusClaimRepository;
use MyInvoice\Service\Payroll\IncomeTax\SeparateTaxBaseRegime;
use MyInvoice\Service\Report\EpoSupplierBlockBuilder;
use MyInvoice\Service\Tax\Return\TaxRepresentationService;

/**
 * Sestaví žádosti o poukázání chybějící částky na daňovém bonusu za jeden
 * kalendářní měsíc — § 35d odst. 5 (DPZMB1) i odst. 9 (DPZDB1).
 *
 * Obě žádosti jsou vázané na MĚSÍC, i když DPZDB1 v tiskopisu uvádí zdaňovací
 * období: `d_bonus` je datum SKUTEČNÉ výplaty a odvod záloh, proti kterému se
 * bonus započítává, je taky měsíční. Doplatek ze zúčtování vyplacený v březnu
 * a doplatek dovyplacený opravnou revizí v červnu jsou proto dvě samostatné
 * žádosti za totéž zdaňovací období, ne jedna sečtená.
 */
final class TaxBonusRequestService
{
    public function __construct(
        private readonly Connection $db,
        private readonly PayrollTaxBonusClaimRepository $repository,
        private readonly TaxBonusClaimCalculator $calculator,
        private readonly TaxBonusRequestXmlBuilder $xmlBuilder,
        private readonly TaxRepresentationService $representation,
    ) {}

    /**
     * Podklad a obě možné žádosti za měsíc — bez generování XML.
     *
     * @return array{
     *   basis:array<string,mixed>,
     *   claims:array<string,array<string,mixed>>,
     *   tax_overpayment:?array{total_minor:int,advances_minor:int,unapplied_minor:int},
     *   warnings:list<string>
     * }
     */
    public function preview(int $supplierId, int $year, int $month): array
    {
        $basis = $this->basis($supplierId, $year, $month);
        $result = $this->calculator->calculate($basis);

        $claims = [];
        foreach (['monthly', 'annual'] as $slot) {
            $claim = $result[$slot];
            if ($claim instanceof TaxBonusClaim) {
                $claims[$claim->formCode] = $claim->toSummary();
            }
        }

        return [
            'basis' => [
                'period_start' => $basis->periodStart,
                'payment_date' => $basis->paymentDate,
                'advance_tax_minor' => $basis->advanceTaxMinor,
                'monthly_bonus_minor' => $basis->monthlyBonusMinor,
                'separate_advance_tax_minor' => $basis->separateAdvanceMinor,
                'annual_settlement_minor' => $basis->annualSettlementMinor(),
                'annual_bonus_minor' => $basis->annualBonusMinor,
                'annual_tax_overpayment_minor' => $basis->annualTaxOverpaymentMinor,
                'unapplied_offset_minor' => $basis->unappliedOffsetMinor(),
                'revision_ids' => $basis->revisionIds,
            ],
            'claims' => $claims,
            'tax_overpayment' => $result['tax_overpayment'],
            'warnings' => $result['warnings'],
        ];
    }

    /**
     * XML jedné žádosti.
     *
     * @param array{verze_sw?:string,verze_pis?:string,zad_typ?:string,kc_ponech?:int,representation_date?:string} $meta
     * @return array{xml:string,summary:array<string,mixed>,warnings:list<string>}
     */
    public function build(
        int $supplierId,
        int $year,
        int $month,
        string $formCode,
        array $meta = [],
    ): array {
        $basis = $this->basis($supplierId, $year, $month);
        $result = $this->calculator->calculate($basis);
        $claim = match ($formCode) {
            TaxBonusClaim::FORM_MONTHLY => $result['monthly'],
            TaxBonusClaim::FORM_ANNUAL => $result['annual'],
            default => throw new \InvalidArgumentException(
                'Neznámý tiskopis žádosti o daňový bonus: ' . $formCode,
            ),
        };
        if (!$claim instanceof TaxBonusClaim) {
            if ($formCode === TaxBonusClaim::FORM_ANNUAL && $basis->annualBonusMinor === 0
                && $basis->annualTaxOverpaymentMinor > 0
            ) {
                throw new \DomainException(
                    'Z ročního zúčtování se vyplatil jen přeplatek na dani, ne doplatek na '
                    . 'daňovém bonusu. Žádost DPZDB1 na něj podat nelze. Přeplatek odečtěte '
                    . 'od dalších odvodů záloh, nebo požádejte finanční úřad o jeho vrácení '
                    . '(§ 38ch odst. 5 ZDP).',
                );
            }
            throw new \DomainException(
                'Za zvolené období není o co žádat — vyplacené bonusy se pokryly '
                . 'ze sražených záloh, nebo mzdový běh nemá datum výplaty.',
            );
        }

        $supplier = EpoSupplierBlockBuilder::loadSupplier($this->db->pdo(), $supplierId);
        $meta['representation'] = $this->representation->atSubmissionDate($supplierId, $meta);
        $built = $this->xmlBuilder->build($supplier, $claim, $meta);

        return [
            'xml' => $built['xml'],
            'summary' => $claim->toSummary(),
            'warnings' => $built['warnings'],
        ];
    }

    private function basis(int $supplierId, int $year, int $month): TaxBonusClaimBasis
    {
        if ($month < 1 || $month > 12) {
            throw new \InvalidArgumentException('Neplatné mzdové období.');
        }
        $rows = $this->repository->approvedMonthlyTotals($supplierId, $year, $month);
        if ($rows === []) {
            throw new \DomainException(
                'Za zvolený měsíc není schválený mzdový běh s vypočtenou daní.',
            );
        }

        $advance = 0;
        $monthly = 0;
        $withholding = 0;
        $paymentDate = null;
        $revisionIds = [];
        foreach ($rows as $row) {
            $advance += $this->minor($row['advance_tax_minor'], 'úhrn záloh na daň');
            $monthly += $this->minor($row['monthly_bonus_minor'], 'úhrn měsíčních bonusů');
            $withholding += $this->minor(
                $row['withholding_tax_minor'],
                'úhrn daně ze samostatného základu',
            );
            $revisionIds[] = (int) $row['revision_id'];
            $date = $row['payment_date'];
            // Víc běhů v měsíci (mzdová střediska) může mít různé dny výplaty.
            // Bonus je vyplacený nejpozději tím posledním, a dřívější datum by
            // v žádosti tvrdilo výplatu, která tehdy ještě celá neproběhla.
            if (is_string($date) && $date !== ''
                && ($paymentDate === null || $date > $paymentDate)
            ) {
                $paymentDate = $date;
            }
        }

        $separateAdvance = $this->separateAdvance($supplierId, $revisionIds, $withholding);
        [$bonus, $overpayment] = $this->annualSettlement($supplierId, $revisionIds);

        return new TaxBonusClaimBasis(
            sprintf('%04d-%02d-01', $year, $month),
            $paymentDate,
            $advance + $separateAdvance,
            $monthly,
            $bonus,
            $revisionIds,
            $overpayment,
            $separateAdvance,
        );
    }

    /**
     * Zálohy ze samostatného základu podle § 6 odst. 4, které se odvádějí
     * s ostatními zálohami. O tom, zda daň zálohou je, rozhoduje
     * {@see SeparateTaxBaseRegime} stejně jako u závazku k odvodu.
     *
     * @param list<int> $revisionIds
     */
    private function separateAdvance(int $supplierId, array $revisionIds, int $expected): int
    {
        $total = 0;
        $advance = 0;
        foreach ($this->repository->separateBaseTaxes($supplierId, $revisionIds) as $row) {
            $tax = $this->minor($row['withholding_tax_minor'], 'daň ze samostatného základu');
            $total += $tax;
            if (SeparateTaxBaseRegime::fromResultSnapshot($row)->isAdvance()) {
                $advance += $tax;
            }
        }
        if ($total !== $expected) {
            throw new \DomainException(
                'Daň ze samostatného základu (§ 6 odst. 4 ZDP) po zaměstnancích nesouhlasí '
                . 's úhrnem mzdového běhu. Otevřete běh k opravě a přepočítejte ho.',
            );
        }

        return $advance;
    }

    /**
     * Rozdělí vyplacené doplatky ze zúčtování na doplatek na daňovém bonusu
     * a přeplatek na dani (§ 35d odst. 7).
     *
     * Rozdíl na dani a na bonusu se navzájem započítávají, takže doplatek na
     * bonusu nikdy nepřesáhne to, co zaměstnanec skutečně dostal.
     *
     * @param list<int> $revisionIds
     * @return array{0:int,1:int}
     */
    private function annualSettlement(int $supplierId, array $revisionIds): array
    {
        $bonus = 0;
        $overpayment = 0;
        foreach ($this->repository->annualSettlementPayouts($supplierId, $revisionIds) as $row) {
            $paid = $this->minor($row['paid_minor'], 'doplatek ze zúčtování');
            $tax = (int) $row['tax_difference_minor'];
            $topUp = (int) $row['bonus_difference_minor'];
            if ($row['payable_minor'] === null
                || (int) $row['payable_minor'] !== $paid
                || $tax + $topUp !== $paid
            ) {
                throw new \DomainException(
                    'Doplatek ze zúčtování vyplacený ve mzdě nesouhlasí s provedeným ročním '
                    . "zúčtováním (zaměstnanec č. {$row['employee_id']}). Bez shody nejde určit, "
                    . 'kolik z něj je daňový bonus. Zkontrolujte roční zúčtování a mzdový běh '
                    . 'otevřete k opravě a přepočítejte.',
                );
            }
            $bonusPart = min(max(0, $topUp), $paid);
            $bonus += $bonusPart;
            $overpayment += $paid - $bonusPart;
        }

        return [$bonus, $overpayment];
    }

    private function minor(mixed $value, string $label): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (!is_numeric($value)) {
            throw new \DomainException(
                'Zmrazený mzdový výsledek nenese ' . $label . ' jako číslo.',
            );
        }
        $minor = (int) $value;
        if ($minor < 0) {
            throw new \DomainException(ucfirst($label) . ' vyšel záporně.');
        }

        return $minor;
    }
}
