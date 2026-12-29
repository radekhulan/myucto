<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Document;

use MyInvoice\Service\Payroll\AnnualSettlement\AnnualNonTaxableStatute;
use MyInvoice\Service\Payroll\IncomeTax\EuropeanEconomicAreaCountries;
use MyInvoice\Service\Payroll\IncomeTax\SeparateTaxBaseRegime;
use MyInvoice\Service\Payroll\IncomeTax\StudentTaxCredit;

final readonly class AnnualTaxCertificateDocumentData
{
    /**
     * v4 přidává převzatou část roku — měsíce, které MyÚčto nepočítalo a jejichž
     * úhrny jdou z počátečních stavů kumulací ({@see PayrollCarriedOverPeriod}).
     * v5 vede Prohlášení (a děti a invaliditu) i za převzaté měsíce.
     */
    public const SCHEMA_VERSION = 'annual-tax-certificate-document.v5';

    /**
     * @param array{
     *   tax_year:int,
     *   document_kind:PayrollDocumentKind,
     *   form_number:string,
     *   ministry_form:string,
     *   pattern_number:int,
     *   valid_from:string,
     *   valid_to:string,
     *   official_url:string
     * } $form
     * @param list<string> $previousNames
     * @param list<int> $months
     * @param list<int> $taxDeclarationSignedMonths
     * @param array<string,int> $employerProductContributionsMinorUnits
     * @param list<array<string,mixed>> $childTaxBenefits
     * @param list<array<string,mixed>> $disabilityTaxCredits
     * @param array<string,mixed> $annualSettlement
     */
    public function __construct(
        public string $sourceSnapshotSha256,
        public PayrollDocumentKind $kind,
        public int $taxYear,
        public array $form,
        public PayrollDocumentEmployerSnapshot $employer,
        public string $employeeName,
        public string $employeeFirstName,
        public string $employeeLastName,
        public array $previousNames,
        public string $personalIdentifierLabel,
        public string $personalIdentifierValue,
        public string $employeeAddress,
        public array $months,
        public ?string $taxDeclarationStatus,
        public array $taxDeclarationSignedMonths,
        public string $taxResidenceStatus,
        public string $taxResidenceCountryCode,
        public string $issuedAt,
        public ?string $replacesIssuedAt,
        public ?string $correctionReason,
        public array $employerProductContributionsMinorUnits,
        public array $childTaxBenefits,
        public array $disabilityTaxCredits,
        public array $annualSettlement,
        public ?int $nonresidentInsuranceMinorUnits,
        public int $accruedIncomeMinorUnits,
        public int $paidIncomeMinorUnits,
        public int $advanceTaxMinorUnits,
        public int $withholdingTaxMinorUnits,
        public int $taxBonusMinorUnits,
        public string $paymentEvidenceCutoff,
        public string $lastProvenPaymentDate,
        /**
         * Převzatá část roku z předchozího mzdového programu, nebo `null`.
         *
         * Částky za tyhle měsíce JSOU započtené v úhrnech výše — jinak by
         * potvrzení vykazovalo nižší roční příjem, než jaký poplatník měl.
         * Doklad je ale musí umět pojmenovat, protože nevznikly výpočtem
         * MyÚčta; proto tu jsou vedle úhrnů zvlášť.
         *
         * `$months` naopak převzaté měsíce NEOBSAHUJE — váže se na něj platební
         * důkaz a rezidence ze snapshotů vlastních běhů. Podepsané měsíce
         * Prohlášení, děti a invalidita převzaté měsíce obsahovat SMÍ: builder
         * je bere ze zpětně zadané evidence zaměstnance a doklad bez ní
         * nevystaví, takže o převzatém měsíci netvrdí nic nedoloženého.
         *
         * @var ?array<string,mixed>
         */
        public ?array $carriedOver = null,
        public array $studentMonths = [],
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $sourceSnapshotSha256) !== 1) {
            throw new \InvalidArgumentException(
                'Zdrojový otisk daňového potvrzení není platný.',
            );
        }
        if (!in_array($kind, [
            PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            PayrollDocumentKind::TaxableIncomeWithholdingCertificate,
        ], true)) {
            throw new \InvalidArgumentException(
                'Druh daňového potvrzení není podporovaný.',
            );
        }
        if ($form !== AnnualTaxCertificateFormCatalog::resolve($taxYear, $kind)) {
            throw new \InvalidArgumentException(
                'Daňové potvrzení neodpovídá přesnému katalogu formulářů.',
            );
        }
        foreach ([
            'jméno zaměstnance' => $employeeName,
            'křestní jméno zaměstnance' => $employeeFirstName,
            'příjmení zaměstnance' => $employeeLastName,
            'označení osobního identifikátoru' => $personalIdentifierLabel,
            'osobní identifikátor' => $personalIdentifierValue,
            'adresa zaměstnance' => $employeeAddress,
        ] as $label => $text) {
            if (trim($text) === ''
                || trim($text) !== $text
                || mb_strlen($text) > 500
                || preg_match('/[\x00-\x1F\x7F]/u', $text) === 1
            ) {
                throw new \InvalidArgumentException(
                    "Pole {$label} daňového potvrzení není platné.",
                );
            }
        }
        if (count($previousNames) > 20) {
            throw new \InvalidArgumentException(
                'Dřívější jména daňového potvrzení nemají platnou strukturu.',
            );
        }
        foreach ($previousNames as $name) {
            if (trim($name) === ''
                || trim($name) !== $name
                || mb_strlen($name) > 191
            ) {
                throw new \InvalidArgumentException(
                    'Dřívější jméno daňového potvrzení není platné.',
                );
            }
        }
        if ($months === []) {
            throw new \InvalidArgumentException(
                'Daňové potvrzení nemá žádný měsíc zdanitelného příjmu.',
            );
        }
        $seenMonths = [];
        foreach ($months as $month) {
            if ($month < 1
                || $month > 12
                || isset($seenMonths[$month])
            ) {
                throw new \InvalidArgumentException(
                    'Měsíce daňového potvrzení nejsou platné a jednoznačné.',
                );
            }
            $seenMonths[$month] = true;
        }
        $sortedMonths = $months;
        sort($sortedMonths, SORT_NUMERIC);
        if ($sortedMonths !== $months) {
            throw new \InvalidArgumentException(
                'Měsíce daňového potvrzení nejsou seřazené.',
            );
        }
        $isCzechResident = $taxResidenceStatus === 'czech-resident'
            && $taxResidenceCountryCode === 'CZ';
        $isNonresident = $taxResidenceStatus === 'non-resident'
            && preg_match('/^[A-Z]{2}$/D', $taxResidenceCountryCode) === 1
            && $taxResidenceCountryCode !== 'CZ';
        if (!$isCzechResident && !$isNonresident) {
            throw new \InvalidArgumentException(
                'Daňové potvrzení nemá platně doloženou daňovou rezidenci.',
            );
        }
        if ($kind === PayrollDocumentKind::TaxableIncomeWithholdingCertificate
            && $isNonresident
            && !EuropeanEconomicAreaCountries::contains($taxResidenceCountryCode)
        ) {
            throw new \InvalidArgumentException(
                'Srážkové potvrzení lze vystavit jen rezidentovi ČR nebo nerezidentovi EU/EHP.',
            );
        }
        // Prohlášení se posuzuje za všechny vykázané měsíce, tedy i převzaté.
        $reportedMonths = $months;
        $carriedList = is_array($carriedOver['months'] ?? null) ? $carriedOver['months'] : [];
        foreach ($carriedList as $month) {
            if (is_int($month) && !in_array($month, $reportedMonths, true)) {
                $reportedMonths[] = $month;
            }
        }
        sort($reportedMonths, SORT_NUMERIC);
        $signedMonths = [];
        foreach ($taxDeclarationSignedMonths as $month) {
            if (!in_array($month, $reportedMonths, true)
                || isset($signedMonths[$month])
            ) {
                throw new \InvalidArgumentException(
                    'Podepsané měsíce Prohlášení poplatníka nejsou platné.',
                );
            }
            $signedMonths[$month] = true;
        }
        $sortedSignedMonths = $taxDeclarationSignedMonths;
        sort($sortedSignedMonths, SORT_NUMERIC);
        if ($sortedSignedMonths !== $taxDeclarationSignedMonths) {
            throw new \InvalidArgumentException(
                'Podepsané měsíce Prohlášení poplatníka nejsou seřazené.',
            );
        }
        if ($kind === PayrollDocumentKind::TaxableIncomeAdvanceCertificate) {
            if (!in_array($taxDeclarationStatus, [
                'signed',
                'not-signed',
                'mixed',
            ], true)) {
                throw new \InvalidArgumentException(
                    'Stav Prohlášení poplatníka není doložen.',
                );
            }
            if (($taxDeclarationStatus === 'signed'
                    && $taxDeclarationSignedMonths !== $reportedMonths)
                || ($taxDeclarationStatus === 'not-signed'
                    && $taxDeclarationSignedMonths !== [])
                || ($taxDeclarationStatus === 'mixed'
                    && ($taxDeclarationSignedMonths === []
                        || count($taxDeclarationSignedMonths) >= count($reportedMonths)))
            ) {
                throw new \InvalidArgumentException(
                    'Stav Prohlášení neodpovídá podepsaným měsícům.',
                );
            }
        } elseif ($taxDeclarationStatus !== null
            || $taxDeclarationSignedMonths !== []
        ) {
            throw new \InvalidArgumentException(
                'Srážkové potvrzení nesmí uvádět Prohlášení poplatníka.',
            );
        }
        self::timestamp($issuedAt, 'datum vydání');
        if (($replacesIssuedAt === null) !== ($correctionReason === null)) {
            throw new \InvalidArgumentException(
                'Opravné potvrzení vyžaduje datum předchozího vydání i konkrétní důvod.',
            );
        }
        if ($replacesIssuedAt !== null) {
            self::timestamp(
                $replacesIssuedAt,
                'datum nahrazovaného potvrzení',
            );
            if (trim((string) $correctionReason) !== $correctionReason
                || $correctionReason === ''
                || mb_strlen($correctionReason) > 1000
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $correctionReason) === 1
            ) {
                throw new \InvalidArgumentException(
                    'Důvod opravného potvrzení není platný.',
                );
            }
        }
        $expectedProducts = [
            'supplementary_pension',
            'pension_insurance',
            'private_life_insurance',
            'long_term_investment_product',
        ];
        if (array_keys($employerProductContributionsMinorUnits)
            !== $expectedProducts
        ) {
            throw new \InvalidArgumentException(
                'Příspěvky zaměstnavatele nemají strukturu řádku 10.',
            );
        }
        foreach ($employerProductContributionsMinorUnits as $amount) {
            if ($amount !== 0) {
                throw new \InvalidArgumentException(
                    'Nenulový příspěvek zaměstnavatele vyžaduje doložené mapování řádku 10.',
                );
            }
        }
        self::childTaxBenefits($childTaxBenefits, $kind);
        self::disabilityTaxCredits($disabilityTaxCredits, $kind);
        if ($studentMonths !== [] && ($taxYear < (int) substr(StudentTaxCredit::EFFECTIVE_FROM, 0, 4)
            || $kind !== PayrollDocumentKind::TaxableIncomeAdvanceCertificate
            || $studentMonths !== array_values(array_intersect($taxDeclarationSignedMonths, $studentMonths))
        )) {
            throw new \InvalidArgumentException('Měsíce studia neodpovídají podepsanému prohlášení.');
        }
        self::annualSettlement(
            $annualSettlement,
            $kind,
        );
        if ($isNonresident
            && ($childTaxBenefits !== []
                || $disabilityTaxCredits !== [])
        ) {
            throw new \InvalidArgumentException(
                'Nerezident nesmí mít na potvrzení rezidentské slevy.',
            );
        }
        if ($isCzechResident && $nonresidentInsuranceMinorUnits !== null) {
            throw new \InvalidArgumentException(
                'Řádek 14 musí u českého daňového rezidenta zůstat prázdný.',
            );
        }
        if ($isNonresident
            && $kind === PayrollDocumentKind::TaxableIncomeAdvanceCertificate
            && ($nonresidentInsuranceMinorUnits === null
                || $nonresidentInsuranceMinorUnits < 0
                || $nonresidentInsuranceMinorUnits % 100 !== 0)
        ) {
            throw new \InvalidArgumentException(
                'Nerezident musí mít na řádku 14 doložené povinné pojistné v celých Kč.',
            );
        }
        if ($kind === PayrollDocumentKind::TaxableIncomeWithholdingCertificate
            && $nonresidentInsuranceMinorUnits !== null
        ) {
            throw new \InvalidArgumentException(
                'Srážkové potvrzení nemá řádek pro povinné pojistné nerezidenta.',
            );
        }
        foreach ([
            'zúčtovaný příjem' => $accruedIncomeMinorUnits,
            'skutečně vyplacený příjem' => $paidIncomeMinorUnits,
            'záloha na daň' => $advanceTaxMinorUnits,
            'srážková daň' => $withholdingTaxMinorUnits,
            'daňový bonus' => $taxBonusMinorUnits,
        ] as $label => $amount) {
            if ($amount < 0 || $amount > 1_000_000_000_000_000) {
                throw new \InvalidArgumentException(
                    "Částka {$label} daňového potvrzení není platná.",
                );
            }
            if ($amount % 100 !== 0) {
                throw new \InvalidArgumentException(
                    "Částka {$label} není doložitelná v celých Kč.",
                );
            }
        }
        if ($accruedIncomeMinorUnits <= 0
            || $paidIncomeMinorUnits !== $accruedIncomeMinorUnits
        ) {
            throw new \InvalidArgumentException(
                'Skutečně vyplacený příjem není plně doložen.',
            );
        }
        $separateAdvance = SeparateTaxBaseRegime::forTaxYear($taxYear)->isAdvance();
        if (($kind === PayrollDocumentKind::TaxableIncomeAdvanceCertificate || $separateAdvance)
            && $withholdingTaxMinorUnits !== 0
        ) {
            throw new \InvalidArgumentException(
                'Zálohové potvrzení nesmí obsahovat srážkovou daň.',
            );
        }
        if ($kind === PayrollDocumentKind::TaxableIncomeWithholdingCertificate
            && ((!$separateAdvance && $advanceTaxMinorUnits !== 0) || $taxBonusMinorUnits !== 0)
        ) {
            throw new \InvalidArgumentException(
                'Částky daně nebo bonusu neodpovídají formuláři 5460/A.',
            );
        }
        if ($advanceTaxMinorUnits > $paidIncomeMinorUnits
            || $withholdingTaxMinorUnits > $paidIncomeMinorUnits
        ) {
            throw new \InvalidArgumentException(
                'Daň nemůže převýšit doložený příjem.',
            );
        }
        $cutoff = self::date($paymentEvidenceCutoff, 'mezní datum úhrady');
        $lastPayment = self::date(
            $lastProvenPaymentDate,
            'datum poslední doložené úhrady',
        );
        $expectedCutoff = new \DateTimeImmutable(($taxYear + 1) . '-01-31');
        if ($cutoff != $expectedCutoff || $lastPayment > $cutoff) {
            throw new \InvalidArgumentException(
                'Platební důkaz daňového potvrzení nemá platné rozhodné datum.',
            );
        }
        if ($carriedOver !== null) {
            $carriedMonths = $carriedOver['months'] ?? null;
            if (!is_array($carriedMonths)
                || !array_is_list($carriedMonths)
                || $carriedMonths === []
            ) {
                throw new \InvalidArgumentException(
                    'Převzatá část roku nemá seznam měsíců.',
                );
            }
            foreach ($carriedMonths as $month) {
                if (!is_int($month)
                    || $month < 1
                    || $month > 12
                    || in_array($month, $months, true)
                ) {
                    // Překryv by znamenal, že tentýž měsíc je v úhrnu dvakrát:
                    // jednou z vlastního výpočtu a jednou z počátečního stavu.
                    throw new \InvalidArgumentException(
                        'Převzatý měsíc není platný nebo se kryje s měsícem '
                        . 'vlastního výpočtu.',
                    );
                }
            }
            if (!is_string($carriedOver['source_reference'] ?? null)) {
                throw new \InvalidArgumentException(
                    'Převzatá část roku nemá popis zdroje.',
                );
            }
        }
    }

    /** @return array<string,mixed> */
    public function toTemplateData(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'source_snapshot_sha256' => $this->sourceSnapshotSha256,
            'document_kind' => $this->kind->value,
            'is_advance' =>
                $this->kind
                === PayrollDocumentKind::TaxableIncomeAdvanceCertificate,
            'tax_year' => $this->taxYear,
            'form' => [
                'form_number' => (string) $this->form['form_number'],
                'ministry_form' => (string) $this->form['ministry_form'],
                'pattern_number' => (int) $this->form['pattern_number'],
            ],
            'employer' => $this->employer->toArray(),
            'employee' => [
                'name' => $this->employeeName,
                'first_name' => $this->employeeFirstName,
                'last_name' => $this->employeeLastName,
                'previous_names' => $this->previousNames,
                'identifier_label' => $this->personalIdentifierLabel,
                'identifier_value' => $this->personalIdentifierValue,
                'address' => $this->employeeAddress,
            ],
            'months' => $this->months,
            // Řádek 3 se ptá na měsíce, za které jsou uvedené částky — a ty
            // jsou i za část převzatou z předchozího programu. Kdyby tu stály
            // jen vlastní měsíce, doklad by si sám odporoval: úhrn za dvanáct
            // měsíců nad výčtem pěti.
            'months_label' => implode(
                ', ',
                self::monthRanges($this->reportedMonths()),
            ),
            'own_months_label' => implode(
                ', ',
                self::monthRanges($this->months),
            ),
            'carried_over' => $this->carriedOverTemplate(),
            'tax_declaration' => [
                'status' => $this->taxDeclarationStatus,
                'status_label' => match ($this->taxDeclarationStatus) {
                    'signed' => 'učiněno',
                    'not-signed' => 'neučiněno',
                    'mixed' => 'učiněno pouze po část období',
                    null => null,
                    default => throw new \LogicException(
                        'Stav Prohlášení poplatníka není podporovaný.',
                    ),
                },
                'signed_months' => $this->taxDeclarationSignedMonths,
                'signed_months_label' => implode(', ', self::monthRanges(
                    $this->taxDeclarationSignedMonths,
                )),
            ],
            'tax_residence' => [
                'status' => $this->taxResidenceStatus,
                'country_code' => $this->taxResidenceCountryCode,
                'is_czech_resident' =>
                    $this->taxResidenceStatus === 'czech-resident'
                    && $this->taxResidenceCountryCode === 'CZ',
            ],
            'replaces_issued_at' => $this->replacesIssuedAt === null
                ? null
                : self::displayDate($this->replacesIssuedAt),
            'issued_at' => self::displayDate($this->issuedAt),
            'correction_reason' => $this->correctionReason,
            'employer_product_contributions' => array_map(
                self::czk(...),
                $this->employerProductContributionsMinorUnits,
            ),
            'child_tax_benefits' => $this->childTaxBenefits,
            'disability_tax_credits' => $this->disabilityTaxCredits,
            'student_months_label' => implode(', ', self::monthRanges($this->studentMonths)),
            'annual_settlement' => self::annualSettlementTemplate(
                $this->annualSettlement,
            ),
            'nonresident_insurance_czk' =>
                $this->nonresidentInsuranceMinorUnits === null
                    ? null
                    : self::czk($this->nonresidentInsuranceMinorUnits),
            'amounts' => [
                'accrued_income_czk' => self::czk($this->accruedIncomeMinorUnits),
                'paid_income_czk' => self::czk($this->paidIncomeMinorUnits),
                'advance_tax_czk' => self::czk($this->advanceTaxMinorUnits),
                'withholding_tax_czk' => self::czk($this->withholdingTaxMinorUnits),
                'tax_bonus_czk' => self::czk($this->taxBonusMinorUnits),
            ],
            'payment_evidence' => [
                'cutoff' => self::displayDate($this->paymentEvidenceCutoff),
                'last_payment_date' =>
                    self::displayDate($this->lastProvenPaymentDate),
            ],
        ];
    }

    private static function czk(int $minorUnits): int
    {
        return intdiv($minorUnits, 100);
    }

    /**
     * Měsíce, za které doklad vykazuje částky: vlastní i převzaté.
     *
     * @return list<int>
     */
    private function reportedMonths(): array
    {
        $months = $this->months;
        foreach ($this->carriedOver['months'] ?? [] as $month) {
            $months[] = (int) $month;
        }
        sort($months, SORT_NUMERIC);

        return array_values($months);
    }

    /** @return ?array{months_label:string,source_reference:string} */
    private function carriedOverTemplate(): ?array
    {
        if ($this->carriedOver === null) {
            return null;
        }
        $label = $this->carriedOver['months_label'] ?? null;

        return [
            'months_label' => is_string($label) && $label !== ''
                ? $label
                : implode(', ', self::monthRanges(
                    array_map(intval(...), $this->carriedOver['months']),
                )),
            'source_reference' =>
                (string) $this->carriedOver['source_reference'],
        ];
    }

    /** @param list<array<string,mixed>> $rows */
    private static function childTaxBenefits(
        array $rows,
        PayrollDocumentKind $kind,
    ): void {
        if ($kind === PayrollDocumentKind::TaxableIncomeWithholdingCertificate
            && $rows !== []
        ) {
            throw new \InvalidArgumentException(
                'Srážkové potvrzení nesmí obsahovat daňové zvýhodnění na děti.',
            );
        }
        foreach ($rows as $row) {
            if (array_keys($row) !== [
                'name', 'identifier', 'ztpp_period', 'first_child_period',
                'second_child_period', 'third_child_period',
            ] || !self::validText($row['name'] ?? null, 191)
                || !self::validText($row['identifier'] ?? null, 50)
            ) {
                throw new \InvalidArgumentException(
                    'Dítě na řádku 11 nemá úplnou identitu.',
                );
            }
            foreach ([
                'ztpp_period', 'first_child_period', 'second_child_period',
                'third_child_period',
            ] as $field) {
                if (!self::validMonthPeriods($row[$field] ?? null)) {
                    throw new \InvalidArgumentException(
                        'Dítě na řádku 11 nemá platné období uplatnění.',
                    );
                }
            }
            if ($row['first_child_period'] === ''
                && $row['second_child_period'] === ''
                && $row['third_child_period'] === ''
            ) {
                throw new \InvalidArgumentException(
                    'Dítě na řádku 11 nemá žádné období uplatnění.',
                );
            }
        }
    }

    /** @param list<array<string,mixed>> $rows */
    private static function disabilityTaxCredits(
        array $rows,
        PayrollDocumentKind $kind,
    ): void {
        if ($kind === PayrollDocumentKind::TaxableIncomeWithholdingCertificate
            && $rows !== []
        ) {
            throw new \InvalidArgumentException(
                'Srážkové potvrzení nesmí obsahovat slevu na invaliditu nebo ZTP/P.',
            );
        }
        $degrees = ['I. nebo II. stupeň', 'III. stupeň', 'průkaz ZTP/P'];
        foreach ($rows as $row) {
            if (array_keys($row) !== ['period', 'degree']
                || !self::validMonthPeriods($row['period'] ?? null, false)
                || !in_array($row['degree'] ?? null, $degrees, true)
            ) {
                throw new \InvalidArgumentException(
                    'Sleva na řádku 12 nemá platný druh a období.',
                );
            }
        }
    }

    /** @param array<string,mixed> $settlement */
    private static function annualSettlement(
        array $settlement,
        PayrollDocumentKind $kind,
    ): bool {
        $result = self::annualSettlementResult($settlement);
        if ($result !== null
            && $kind !== PayrollDocumentKind::TaxableIncomeAdvanceCertificate
        ) {
            throw new \InvalidArgumentException(
                'Výsledek ročního zúčtování nemá úplnou strukturu řádku 13.',
            );
        }

        return $result !== null;
    }

    /**
     * @param array<string,mixed> $settlement
     * @return array{
     *   tax_overpayment_minor_units:int,
     *   settlement_supplement_minor_units:int,
     *   tax_overpayment_after_credit_minor_units:int,
     *   tax_bonus_difference_minor_units:int,
     *   taxpayer_product_deductions_minor_units:array{
     *     pension_supplementary:int,
     *     supplementary_pension:int,
     *     pension_insurance:int,
     *     private_life_insurance:int,
     *     long_term_investment_product:int
     *   }
     * }|null
     */
    private static function annualSettlementResult(array $settlement): ?array
    {
        if (array_keys($settlement) !== ['performed', 'result']) {
            throw new \InvalidArgumentException(
                'Výsledek ročního zúčtování nemá úplnou strukturu řádku 13.',
            );
        }
        $performed = $settlement['performed'];
        $result = $settlement['result'];
        if ($performed === false && $result === null) {
            return null;
        }
        if ($performed !== true || !is_array($result) || array_is_list($result)) {
            throw new \InvalidArgumentException(
                'Výsledek ročního zúčtování nemá úplnou strukturu řádku 13.',
            );
        }
        $expected = [
            'tax_overpayment_minor_units',
            'settlement_supplement_minor_units',
            'tax_overpayment_after_credit_minor_units',
            'tax_bonus_difference_minor_units',
            'taxpayer_product_deductions_minor_units',
        ];
        if (array_keys($result) !== $expected) {
            throw new \InvalidArgumentException(
                'Výsledek ročního zúčtování nemá úplnou strukturu řádku 13.',
            );
        }
        foreach (array_slice($expected, 0, 3) as $field) {
            if (!is_int($result[$field])
                || $result[$field] < 0
                || $result[$field] % 100 !== 0
            ) {
                throw new \InvalidArgumentException(
                    'Částka ročního zúčtování na řádku 13 není platná.',
                );
            }
        }
        if (!is_int($result['tax_bonus_difference_minor_units'])
            || $result['tax_bonus_difference_minor_units'] % 100 !== 0
        ) {
            throw new \InvalidArgumentException(
                'Rozdíl na daňovém bonusu na řádku 13 není platný.',
            );
        }
        $products = $result['taxpayer_product_deductions_minor_units'];
        if (!is_array($products) || array_keys($products) !== [
            'pension_supplementary', 'supplementary_pension',
            'pension_insurance', 'private_life_insurance',
            'long_term_investment_product',
        ]) {
            throw new \InvalidArgumentException(
                'Odpočty podporovaných produktů na řádku 13 nejsou úplné.',
            );
        }
        foreach ($products as $amount) {
            if (!is_int($amount) || $amount < 0 || $amount % 100 !== 0) {
                throw new \InvalidArgumentException(
                    'Odpočet produktu musí být nezáporný a v celých korunách.',
                );
            }
        }
        if (array_sum($products) > AnnualNonTaxableStatute::RETIREMENT_AND_CARE_LIMIT_MINOR_UNITS) {
            throw new \InvalidArgumentException('Odpočty podporovaných produktů přesahují společný limit.');
        }

        return [
            'tax_overpayment_minor_units' =>
                $result['tax_overpayment_minor_units'],
            'settlement_supplement_minor_units' =>
                $result['settlement_supplement_minor_units'],
            'tax_overpayment_after_credit_minor_units' =>
                $result['tax_overpayment_after_credit_minor_units'],
            'tax_bonus_difference_minor_units' =>
                $result['tax_bonus_difference_minor_units'],
            'taxpayer_product_deductions_minor_units' => [
                'pension_supplementary' => $products['pension_supplementary'],
                'supplementary_pension' => $products['supplementary_pension'],
                'pension_insurance' => $products['pension_insurance'],
                'private_life_insurance' => $products['private_life_insurance'],
                'long_term_investment_product' =>
                    $products['long_term_investment_product'],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $settlement
     * @return array{
     *   performed:bool,
     *   result:?array{
     *     tax_overpayment_czk:int,
     *     settlement_supplement_czk:int,
     *     tax_overpayment_after_credit_czk:int,
     *     tax_bonus_difference_czk:int,
     *     taxpayer_product_deductions_czk:array<string,int>
     *   }
     * }
     */
    private static function annualSettlementTemplate(array $settlement): array
    {
        $result = self::annualSettlementResult($settlement);
        if ($result === null) {
            return ['performed' => false, 'result' => null];
        }
        $products = $result['taxpayer_product_deductions_minor_units'];

        return [
            'performed' => true,
            'result' => [
                'tax_overpayment_czk' => self::czk($result['tax_overpayment_minor_units']),
                'settlement_supplement_czk' => self::czk($result['settlement_supplement_minor_units']),
                'tax_overpayment_after_credit_czk' => self::czk($result['tax_overpayment_after_credit_minor_units']),
                'tax_bonus_difference_czk' => self::czk($result['tax_bonus_difference_minor_units']),
                'taxpayer_product_deductions_czk' => [
                    'pension_supplementary' =>
                        self::czk($products['pension_supplementary']),
                    'supplementary_pension' =>
                        self::czk($products['supplementary_pension']),
                    'pension_insurance' =>
                        self::czk($products['pension_insurance']),
                    'private_life_insurance' =>
                        self::czk($products['private_life_insurance']),
                    'long_term_investment_product' =>
                        self::czk($products['long_term_investment_product']),
                ],
            ],
        ];
    }

    private static function validText(mixed $value, int $maxLength): bool
    {
        return is_string($value)
            && trim($value) === $value
            && $value !== ''
            && mb_strlen($value) <= $maxLength
            && preg_match('/[\x00-\x1F\x7F]/u', $value) !== 1;
    }

    private static function validMonthPeriods(
        mixed $value,
        bool $emptyAllowed = true,
    ): bool {
        if ($value === '' && $emptyAllowed) {
            return true;
        }

        return is_string($value)
            && preg_match(
                '/^(?:[1-9]|1[0-2])(?:–(?:[1-9]|1[0-2]))?(?:, (?:[1-9]|1[0-2])(?:–(?:[1-9]|1[0-2]))?)*$/D',
                $value,
            ) === 1;
    }

    /**
     * @param list<int> $months
     * @return list<string>
     */
    private static function monthRanges(array $months): array
    {
        if ($months === []) {
            return [];
        }
        $ranges = [];
        $start = $months[0];
        $previous = $start;
        foreach (array_slice($months, 1) as $month) {
            if ($month === $previous + 1) {
                $previous = $month;
                continue;
            }
            $ranges[] = $start === $previous
                ? (string) $start
                : "{$start}–{$previous}";
            $start = $month;
            $previous = $month;
        }
        $ranges[] = $start === $previous
            ? (string) $start
            : "{$start}–{$previous}";

        return $ranges;
    }

    private static function date(string $value, string $label): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false
            || ($errors !== false
                && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value
        ) {
            throw new \InvalidArgumentException(
                "Pole {$label} daňového potvrzení není platné datum.",
            );
        }

        return $date;
    }

    private static function displayDate(string $value): string
    {
        $date = str_contains($value, ' ')
            ? self::timestamp($value, 'datum')
            : self::date($value, 'datum');

        return implode('. ', [
            (string) (int) $date->format('d'),
            (string) (int) $date->format('m'),
            $date->format('Y'),
        ]);
    }

    private static function timestamp(
        string $value,
        string $label,
    ): \DateTimeImmutable {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false
            || ($errors !== false
                && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d H:i:s') !== $value
        ) {
            throw new \InvalidArgumentException(
                "Pole {$label} daňového potvrzení není platné datum a čas.",
            );
        }

        return $date;
    }
}
