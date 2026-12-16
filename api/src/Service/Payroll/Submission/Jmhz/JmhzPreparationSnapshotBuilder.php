<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

use MyInvoice\Service\Payroll\Component\PayrollExemptIncomeSplit;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\SocialInsurance\SocialPartTimeDiscountReason;

final class JmhzPreparationSnapshotBuilder
{
    /** Úhrn příspěvků zaměstnavatele na produkty spoření na stáří: nese jen osvobozené částky. */
    private const EXEMPT_SAVINGS_TOTAL_ATTRIBUTE = '10417';

    public const LEGACY_BUILDER_VERSION = 'jmhz-preparation-source.v1';
    public const PREVIOUS_V2_BUILDER_VERSION = 'jmhz-preparation-source.v2';
    public const PREVIOUS_BUILDER_VERSION = 'jmhz-preparation-source.v3';
    public const PREVIOUS_V4_BUILDER_VERSION = 'jmhz-preparation-source.v4';
    public const PREVIOUS_V5_BUILDER_VERSION = 'jmhz-preparation-source.v5';
    public const PREVIOUS_V6_BUILDER_VERSION = 'jmhz-preparation-source.v6';
    public const PREVIOUS_V7_BUILDER_VERSION = 'jmhz-preparation-source.v7';
    public const PREVIOUS_V8_BUILDER_VERSION = 'jmhz-preparation-source.v8';
    public const PREVIOUS_V9_BUILDER_VERSION = 'jmhz-preparation-source.v9';
    public const PREVIOUS_V10_BUILDER_VERSION = 'jmhz-preparation-source.v10';
    public const PREVIOUS_V11_BUILDER_VERSION = 'jmhz-preparation-source.v11';
    public const PREVIOUS_V12_BUILDER_VERSION = 'jmhz-preparation-source.v12';
    public const PREVIOUS_V13_BUILDER_VERSION = 'jmhz-preparation-source.v13';
    public const BUILDER_VERSION = 'jmhz-preparation-source.v14';

    /**
     * Tri-state údaje vykonávané pozice, u kterých se NEVYPLNĚNÍ vykládá jako
     * „ne".
     *
     * Výchozí stav sloupců je `unverified` a nic na ně účetní neupozorní —
     * poznala je až u zmrazení hlášení, kde jí dvanáct nálezů (tři údaje krát
     * čtyři zaměstnanci) nepustilo podání. Příspěvek APZ, funkční požitky ani
     * dočasné přidělení přitom drtivá většina firem nemá, takže se nevyplnění
     * bere jako „ne" a nálezem není.
     *
     * ULOŽENÁ HODNOTA SE NEPŘEPISUJE. V evidenci zůstane `unverified`, aby
     * zpětně bylo poznat, že to nikdo výslovně nepotvrdil — na rozdíl od
     * vědomého „ne". Že hodnota v podání vznikla výkladem, nese zmrazený
     * snímek v `jmhz_default_interpretations` u každého vztahu.
     */
    private const DEFAULTED_TRISTATES = [
        'jmhz_apz_contribution_status' => '10232',
        'jmhz_functional_benefits_status' => '10247',
        'jmhz_temporary_assignment_status' => '10251',
    ];

    /** Původ hodnoty v podání: výklad výchozího stavu, ne prohlášení účetní. */
    public const DEFAULT_TRISTATE_BASIS = 'unverified_default_read_as_no';

    private readonly JmhzOrdinaryEvidenceApplicability $ordinaryEvidenceApplicability;
    private ?JmhzScenarioSelectorResolver $scenarioSelector = null;
    private ?JmhzScenarioRequirementSourceCatalog $scenarioRequirements = null;

    public function __construct(?JmhzOrdinaryEvidenceApplicability $ordinaryEvidenceApplicability = null)
    {
        $this->ordinaryEvidenceApplicability = $ordinaryEvidenceApplicability
            ?? new JmhzOrdinaryEvidenceApplicability();
    }

    /**
     * @param array<string,mixed> $source
     * @param array<int,array<string,mixed>> $identitySources
     * @param array<int,array<string,mixed>> $mappingSources
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $sourceIssues
     * @param array<int,array<string,mixed>> $eldpSources
     * @param array<int,array<string,mixed>> $ordinaryEvidenceSources ordinary
     *        evidence podle `employment_id` — jedna na KAŽDÝ pracovní vztah
     *        revize, protože se zmrazuje per vztah (viz
     *        {@see JmhzOrdinaryEvidenceBuilder::build()}). Revize přes dvě
     *        mzdové účtárny má vždy ≥2 vztahy, takže jediná evidence na revizi
     *        by víceúčtárenské podání znemožnila.
     * @param array<int,array<string,mixed>>|null $annualEvidenceSources roční
     *        skutečnosti podle `employee_id`, načtené ve stejné transakci
     * @param array<string,mixed>|null $employerAnnualEvidence prosincová
     *        neměnná roční evidence zaměstnavatele
     * @param array<int,array<string,array{given_name:string,family_name:string,birth_date:string}>> $childIdentitySources
     *        jméno a příjmení vyživovaného dítěte podle `employee_id` a
     *        `child_reference`. Nárok sám nese jen neosobní referenci, XSD
     *        (`osobaType`) ale u dítěte jméno vyžaduje — viz
     *        {@see \MyInvoice\Repository\Payroll\PayrollDependantJmhzIdentityRepository}.
     * @param array<int,array<int,string>> $caregiverBirthNumberSources rodné číslo jiné
     *        osoby vyživující tytéž děti (10434) podle `employee_id` a `id` nároku;
     *        zmrazená evidence ho nenese, dohledá se z šifrovaného nároku
     */
    public function build(
        int $supplierId,
        string $environment,
        array $source,
        array $identitySources,
        array $mappingSources,
        array $sourceIssues = [],
        array $eldpSources = [],
        array $ordinaryEvidenceSources = [],
        ?array $annualEvidenceSources = null,
        ?array $employerAnnualEvidence = null,
        array $childIdentitySources = [],
        array $caregiverBirthNumberSources = [],
    ): JmhzPreparationSnapshot {
        if ($supplierId <= 0) {
            throw new \InvalidArgumentException('Firma musi byt kladne cislo.');
        }
        if (!in_array($environment, ['production', 'test'], true)) {
            $this->invalid('jmhz_preparation_environment_invalid', 'Prostredi pripravy JMHZ neni platne.');
        }
        $revision = $this->object($source['revision'] ?? null, 'revision');
        $revisionId = $this->positiveInt($revision['id'] ?? null, 'revision.id');
        $runId = $this->positiveInt($revision['run_id'] ?? null, 'revision.run_id');
        $revisionNo = $this->positiveInt($revision['revision_no'] ?? null, 'revision.revision_no');
        if (($revision['status'] ?? null) !== 'approved'
            || ($revision['current_revision_no'] ?? null) !== $revisionNo
        ) {
            $this->invalid(
                'jmhz_revision_not_current_approved',
                'Priprava JMHZ vyzaduje aktualni schvalenou mzdovou revizi.',
            );
        }
        $periodStart = $this->date($revision['period_start'] ?? null, 'revision.period_start');
        if (!str_ends_with($periodStart, '-01')) {
            $this->invalid('jmhz_period_invalid', 'Obdobi JMHZ nezacina prvnim dnem mesice.');
        }
        $periodEnd = (new \DateTimeImmutable($periodStart))
            ->modify('last day of this month')
            ->format('Y-m-d');
        $input = $this->canonicalSnapshot(
            $revision['input_snapshot_json'] ?? null,
            $revision['input_snapshot_hash'] ?? null,
            'revision.input_snapshot',
        );
        $result = $this->canonicalSnapshot(
            $revision['result_snapshot_json'] ?? null,
            $revision['result_snapshot_hash'] ?? null,
            'revision.result_snapshot',
        );
        if (($input['schema_version'] ?? null) !== 'payroll-run-input.v2'
            || ($input['supplier_id'] ?? null) !== $supplierId
            || ($input['period_start'] ?? null) !== $periodStart
        ) {
            $this->invalid(
                'jmhz_revision_input_mismatch',
                'Zmrazeny vstup neodpovida firme nebo obdobi JMHZ.',
            );
        }
        if (($result['schema_version'] ?? null) !== 'payroll-run-result.v2'
            || ($result['source_snapshot_hash'] ?? null)
                !== ($revision['input_snapshot_hash'] ?? null)
        ) {
            $this->invalid(
                'jmhz_revision_result_mismatch',
                'Vysledek revize nevychazi ze stejneho zmrazeneho vstupu.',
            );
        }
        $resultPeople = $this->indexResultPeople($result);

        $issues = $sourceIssues;

        $normalizedPeople = [];
        $sourceVersions = [];
        $seenEmployments = [];
        $scenarioSet = [];
        $usedOrdinaryEvidence = [];
        $usedAnnualEvidence = [];
        $annualEvidenceProvided = $annualEvidenceSources !== null;
        $annualEvidenceSources ??= [];
        foreach ($this->rows($input['people'] ?? null, 'input.people') as $personIndex => $person) {
            $employee = $this->object($person['employee'] ?? null, "input.people.{$personIndex}.employee");
            $employeeId = $this->positiveInt($employee['id'] ?? null, 'employee.id');
            $annualEvidence = $annualEvidenceSources[$employeeId] ?? null;
            if (!$annualEvidenceProvided && $annualEvidence === null) {
                $annualEvidence = [
                    'tax_year' => (int) substr($periodStart, 0, 4) - 1,
                    'request' => null,
                    'request_evidence' => null,
                    'settlement' => null,
                    'settlement_evidence' => null,
                    'withholding_certificate' => null,
                ];
            }
            if (!is_array($annualEvidence)
                || ($annualEvidence['tax_year'] ?? null)
                    !== ((int) substr($periodStart, 0, 4) - 1)
            ) {
                $this->invalid(
                    'jmhz_annual_evidence_scope_mismatch',
                    'Roční evidence neodpovídá osobě a předchozímu zdaňovacímu období.',
                );
            }
            $usedAnnualEvidence[$employeeId] = $annualEvidence;
            $personResult = $resultPeople[$employeeId] ?? null;
            if (!is_array($personResult)) {
                $this->invalid(
                    'jmhz_result_person_set_mismatch',
                    'Vysledek revize nepokryva presne zmrazene osoby.',
                );
            }
            $employmentResults = $this->indexResultEmployments($personResult);
            $normalizedEmployments = [];
            $primaryEmploymentCount = 0;
            $employmentRows = $this->rows($person['employments'] ?? null, "input.people.{$personIndex}.employments");
            $primaryFlags = JmhzPrimaryEmployment::flags($employmentRows);
            foreach ($employmentRows as $employmentIndex => $entry) {
                $employment = $this->object(
                    $entry['employment'] ?? null,
                    "input.people.{$personIndex}.employments.{$employmentIndex}.employment",
                );
                $employmentId = $this->positiveInt($employment['id'] ?? null, 'employment.id');
                if (($employment['employee_id'] ?? null) !== $employeeId || isset($seenEmployments[$employmentId])) {
                    $this->invalid('jmhz_employment_scope_mismatch', 'Zmrazeny vztah nema jednoznacneho vlastnika.');
                }
                $seenEmployments[$employmentId] = true;
                $isPrimary = $primaryFlags[$employmentIndex] ?? null;
                if ($isPrimary === true) {
                    $primaryEmploymentCount++;
                } elseif ($isPrimary !== false) {
                    $issues[] = $this->issue(
                        'jmhz_primary_employment_unresolved',
                        'employment',
                        $employmentId,
                        ['10495'],
                    );
                }
                $term = $entry['term'] ?? null;
                $deferredType = self::deferredIncomeType($entry, $employment, $periodStart);
                [$scenarioResolution, $scenarioKey, $defaultInterpretations] = $this->resolveTermScenario(
                    $term,
                    $employmentId,
                    $deferredType,
                    $issues,
                    JmhzExternalCodebookCatalog::publishedForPeriod($periodStart, $periodEnd),
                );
                if ($scenarioKey !== null) {
                    $scenarioSet[$scenarioKey] = true;
                }
                // Formulář odloženého příjmu nemá průběh zaměstnání: vztah
                // v měsíci netrvá a pracovní doba neexistuje.
                if ($deferredType === null) {
                    $this->inspectWorkMonth($entry['time_month'] ?? null, $employmentId, $issues);
                }
                $averageRequired = $this->averageRequiredForScenario($scenarioKey);
                $workSummary = is_array($entry['time_month'] ?? null)
                    ? ($entry['time_month']['jmhz_work_summary'] ?? null)
                    : null;
                $eldp = $eldpSources[$employmentId] ?? null;
                if (!is_array($eldp)) {
                    if (!$this->hasSpecificEldpIssue($sourceIssues, $employmentId)) {
                        $issues[] = $this->issue('jmhz_eldp_evidence_missing', 'employment', $employmentId, [
                            '10240', '10241', '10242', '10245', '10354', '10355',
                            '10356', '10357', '10358', '10359', '10360', '10362',
                            '10536', '10366', '10375', '10462', '10463', '10464',
                            '10465', '10466', '10468', '10469', '10473', '10474',
                            '10475',
                        ]);
                    }
                    $eldp = null;
                } else {
                    $this->assertEldpSource(
                        $eldp,
                        $supplierId,
                        $revision,
                        $employeeId,
                        $employmentId,
                        $periodStart,
                        $term,
                        $workSummary,
                    );
                }
                // Ordinary evidence je stejně jako ELDP zmrazená per vztah:
                // chybějící evidence je ADRESNÝ nález na vztahu, ne globální
                // nález na revizi — účetní tak ví, komu ji má doplnit.
                $ordinary = $ordinaryEvidenceSources[$employmentId] ?? null;
                if (!is_array($ordinary)) {
                    if (!$this->hasSpecificOrdinaryEvidenceIssue($sourceIssues, $employmentId)) {
                        $issues[] = $this->issue(
                            'jmhz_ordinary_evidence_missing',
                            'employment',
                            $employmentId,
                            [
                                '10116', '10546', '10408', '10409', '10410',
                                '10347', '10348', '10349', '10270', '10271', '10272',
                            ],
                        );
                    }
                    $ordinary = null;
                } else {
                    try {
                        $this->ordinaryEvidenceApplicability->assertApplicable(
                            $ordinary,
                            $supplierId,
                            $revision,
                            $employeeId,
                            $employmentId,
                            $term,
                        );
                    } catch (JmhzOrdinaryEvidenceApplicabilityException $exception) {
                        $this->invalid($exception->validationCode, $exception->getMessage());
                    }
                    $usedOrdinaryEvidence[$employmentId] = $ordinary;
                }
                $componentMappings = [];
                $exemptIncome = 0;
                $earnings = [
                    '10328' => 0,
                    '10329' => 0,
                    '10330' => 0,
                    '10331' => 0,
                ];
                foreach ($this->rows($entry['inputs'] ?? null, 'employment.inputs') as $inputRow) {
                    $component = $this->object($inputRow['component'] ?? null, 'input.component');
                    $componentId = $this->positiveInt($component['component_id'] ?? null, 'component.component_id');
                    if (!hash_equals(
                        $this->hash(
                            $inputRow['component_snapshot_hash'] ?? null,
                            'input.component_snapshot_hash',
                        ),
                        hash('sha256', CanonicalJson::encode($component)),
                    )) {
                        $this->invalid(
                            'jmhz_component_snapshot_hash_mismatch',
                            'Otisk snapshotu mzdove slozky nesouhlasi.',
                        );
                    }
                    $treatment = $component['jmhz_treatment'] ?? null;
                    /*
                     * Rozhodnutí „co je se zařazením špatně" drží
                     * {@see JmhzComponentSourceRule}, ne tenhle builder — kouká
                     * do něj i kontrola před zahájením běhu, aby se zmrazení
                     * a předběžná kontrola nemohly rozejít v tom, co vadí.
                     */
                    $mapping = $mappingSources[$componentId] ?? null;
                    $componentIssue = JmhzComponentSourceRule::issueCode(
                        $treatment,
                        is_array($mapping) ? $mapping : null,
                        $component['tax_treatment'] ?? null,
                        $component['component_kind'] ?? null,
                        $component['code'] ?? null,
                    );
                    $exemptPart = null;
                    if ($componentIssue !== null) {
                        $issues[] = $this->issue($componentIssue, 'component', $componentId);
                    } elseif ($treatment === 'included'
                        && ($component['tax_treatment'] ?? null) === 'exempt'
                        && is_int($inputRow['amount_minor'] ?? null)
                    ) {
                        /*
                         * Osvobozený příjem (10289) se přičítá NAVÍC, ne místo
                         * zařazení. Do zúčtovaného příjmu celkem (10286) patří —
                         * kontrola 97 ČSSZ jej vede jako jeho podmnožinu — a
                         * některá osvobozená plnění mají ještě vlastní kolonku
                         * v rozpadu: náhrada při dočasné pracovní neschopnosti
                         * se vykazuje jako 10342 A ZÁROVEŇ patří do osvobozené
                         * části. Vyřadit ji tady z rozpadu by ji z náhrad
                         * ztratilo.
                         *
                         * Plnění, které podle § 6 odst. 7 ZDP příjmem vůbec
                         * NENÍ (cestovní náhrada do limitu), se sem nedostane:
                         * má `jmhz_treatment = excluded`, takže neprojde ani do
                         * 10286, ani sem.
                         *
                         * Chybějící částka se neřeší tady — propadne do větve
                         * se zařazením, která ji hlásí jako blokaci, případně
                         * (u složky bez zařazení) zůstane bez dopadu stejně
                         * jako dřív.
                         *
                         * U vstupu v koši osvobození (§ 6 odst. 9 ZDP) se
                         * přičítá jen ZMRAZENÁ OSVOBOZENÁ ČÁST. Pokyny
                         * k vyplnění měsíčního hlášení 1.4.13 popisují 10289
                         * jako „úhrn osvobozených příjmů“; nadlimitní část
                         * je zdanitelný příjem, který patří do 10286 a do
                         * základu zálohy 10297, ne sem. Dřív se přičítala
                         * celá částka vstupu a stravenkový paušál nad limit
                         * se vykázal jako osvobozený celý.
                         */
                        try {
                            $exemptPart = PayrollExemptIncomeSplit::frozenExemptPart(
                                $inputRow,
                                $inputRow['amount_minor'],
                                is_int($inputRow['id'] ?? null) ? $inputRow['id'] : 0,
                            );
                        } catch (\DomainException $exception) {
                            $this->invalid(
                                'jmhz_source_invalid',
                                $exception->getMessage(),
                            );
                        }
                        $exemptIncome = $this->checkedAdd(
                            $exemptIncome,
                            $exemptPart,
                        );
                    }
                    if ($componentIssue === null
                        && $treatment === 'included'
                        && is_array($mapping)
                    ) {
                        $this->assertMapping($mapping, $componentId);
                        $componentMappings[] = $mapping;
                        $amount = $inputRow['amount_minor'] ?? null;
                        if (!is_int($amount)) {
                            // Chybějící/nerozlišená částka zůstává blokací —
                            // to je jiný problém než záporná částka (viz níže).
                            // Kód „negative" v názvu je historický: záporná
                            // částka už se sem NEDOSTANE, ošetřuje ji větev
                            // pod `else` a klamp v resolveru (viz níže).
                            $issues[] = $this->issue(
                                'jmhz_negative_or_deferred_income_unsupported',
                                'component',
                                $componentId,
                            );
                        } else {
                            /*
                             * Záporná částka jedné mzdové složky (např. vratka
                             * přeplatku dovolené) je legitimní vstup — sčítá
                             * se normálně do cílového atributu. Když je pak
                             * SOUČET za atribut záporný, ČSSZ chce místo
                             * blokace hlášení nulu — to řeší SSOT klamp v
                             * JmhzScenario1DocumentResolver::wholeCzk() přes
                             * JmhzScenario1DocumentResolver::NEGATIVE_INCOME_REPORTED_AS_ZERO, ne tady
                             * na úrovni jednotlivé složky.
                             */
                            $targets = [
                                (string) $mapping['target_attribute_id'],
                                ...$this->stringList(
                                    $mapping['ancestor_attribute_ids'] ?? null,
                                    'mapping.ancestor_attribute_ids',
                                ),
                            ];
                            /*
                             * Příspěvek zaměstnavatele na produkty spoření na
                             * stáří (10417 a jeho detail): pokyny 1.4.13 říkají
                             * „uvádí se pouze částky osvobozené dle § 6 odst. 9
                             * písm. m) ZDP“ a částky nad limit „se v tomto
                             * atributu neevidují“. U vstupu v koši osvobození
                             * se sem proto sčítá jen zmrazená osvobozená část,
                             * stejně jako do 10289 výše.
                             */
                            if ($exemptPart !== null
                                && in_array(self::EXEMPT_SAVINGS_TOTAL_ATTRIBUTE, $targets, true)
                            ) {
                                $amount = $exemptPart;
                            }
                            foreach (array_values(array_unique($targets)) as $target) {
                                $earnings[$target] = $this->checkedAdd(
                                    $earnings[$target] ?? 0,
                                    $amount,
                                );
                            }
                        }
                    }
                }
                usort(
                    $componentMappings,
                    static fn (array $left, array $right): int =>
                        (int) ($left['component_definition_id'] ?? 0)
                        <=> (int) ($right['component_definition_id'] ?? 0),
                );
                /*
                 * Měsíc bez zúčtovaného příjmu trvajícího vztahu se hlásí
                 * nulovým formulářem a 10345 je v něm nula (Pravidla podání
                 * JMHZ 1.4.5, kap. 4, viz JmhzZeroReportProfile). Chybějící
                 * průměr (typicky dohoda, která ještě nic nevydělala) proto
                 * takový měsíc nezastaví; existující průměr se vykazuje dál
                 * jako dřív.
                 *
                 * Rozhodují ČÁSTKY VSTUPŮ, ne vektor výdělků: složka bez
                 * mapování do vektoru nepřispěje, a nulový vektor tedy ještě
                 * neznamená nulový příjem.
                 */
                $inputAmounts = array_map(
                    static fn (mixed $row): mixed => is_array($row) ? ($row['amount_minor'] ?? null) : null,
                    $this->rows($entry['inputs'] ?? null, 'employment.inputs'),
                );
                $averageEarning = !$averageRequired
                    || (($entry['average_earning'] ?? null) === null
                        && JmhzZeroReportProfile::isMonthWithoutIncome($inputAmounts, $exemptIncome))
                    ? null
                    : $this->inspectAverageEarning(
                        $entry['average_earning'] ?? null,
                        $employmentId,
                        $periodStart,
                        $issues,
                    );
                $identity = $identitySources[$employmentId] ?? null;
                if (!is_array($identity)) {
                    /*
                     * Jedna příčina = jeden nález. Chybějící snímek identity je
                     * DŮSLEDEK toho, co už zjistil sběr zdrojů (chybí OIČ, chybí
                     * ID PPV, neuzavřený úkol identity…) — a ten nález je
                     * konkrétní. Přisadit k němu obecné „chybí povinný
                     * identifikační údaj" znamená dva řádky se stejným
                     * tlačítkem, které vypadají jako dva úkoly.
                     */
                    if (!self::hasIdentityIssue($issues, $employmentId)) {
                        $issues[] = $this->issue('jmhz_identity_incomplete', 'employment', $employmentId, ['10051', '10228']);
                    }
                    $identity = null;
                } else {
                    $this->assertIdentity(
                        $identity,
                        $environment,
                        $employeeId,
                        $employmentId,
                    );
                }
                $employmentResult = $employmentResults[$employmentId] ?? null;
                if (!is_array($employmentResult)) {
                    $this->invalid(
                        'jmhz_result_employment_set_mismatch',
                        'Vysledek revize nepokryva presne zmrazene pracovni vztahy.',
                    );
                }
                $insurance = $this->inspectDiscounts(
                    $personResult,
                    $employmentId,
                    $issues,
                );
                ksort($earnings, SORT_STRING);
                $normalizedEmployments[] = [
                    'employment_id' => $employmentId,
                    'identity' => $identity,
                    'employment' => $employment,
                    'term' => $term,
                    // Term zůstává PŘESNĚ takový, jaký je v evidenci —
                    // `unverified` se nepřepisuje. Tady vedle je záznam, které
                    // z těch hodnot se do podání promítly výkladem výchozího
                    // stavu, aby nikdo netvrdil za účetní něco, co neřekla.
                    'jmhz_default_interpretations' => $defaultInterpretations,
                    'scenario_resolution' => $scenarioResolution,
                    'eldp' => is_array($eldp) ? $eldp['payload'] : null,
                    'ordinary_evidence' => is_array($ordinary) ? $ordinary['payload'] : null,
                    'work_month' => $entry['time_month'] ?? null,
                    'average_earning' => $averageEarning,
                    'earnings_by_attribute_minor' => $earnings,
                    // Úhrn osvobozených příjmů (10289). Odvozený z daňového
                    // zacházení složek, ne z jejich zařazení do rozpadu mzdy.
                    'exempt_income_minor' => $exemptIncome,
                    'insurance' => $insurance,
                    'calculation' => $employmentResult,
                    'component_mappings' => $componentMappings,
                ];
                $identityVersions = null;
                if (is_array($identity)) {
                    $identityVersions = [
                        'identity_id' => $identity['identity']['id'] ?? null,
                        'identity_row_version' =>
                            $identity['identity']['row_version'] ?? null,
                        'person_external_id' =>
                            $identity['person_external_identifier']['id'] ?? null,
                        'person_external_row_version' =>
                            $identity['person_external_identifier']['row_version'] ?? null,
                        'employment_external_id' =>
                            $identity['employment_external_identifier']['id'] ?? null,
                        'employment_external_row_version' =>
                            $identity['employment_external_identifier']['row_version'] ?? null,
                        'employment_external_source_reference_hash' =>
                            $identity['employment_external_identifier']['source_reference_hash'] ?? null,
                    ];
                }
                $mappingVersions = array_map(
                    static fn (array $mapping): array => [
                        'mapping_id' => $mapping['mapping_id'] ?? null,
                        'mapping_row_version' => $mapping['mapping_row_version'] ?? null,
                        'mapping_hash' => $mapping['mapping_hash'] ?? null,
                    ],
                    $componentMappings,
                );
                $sourceVersions[] = [
                    'employee_id' => $employeeId,
                    'employment_id' => $employmentId,
                    'term_id' => is_array($term) ? ($term['id'] ?? null) : null,
                    'term_row_version' => is_array($term)
                        ? ($term['row_version'] ?? null)
                        : null,
                    'scenario_resolution' => is_array($scenarioResolution)
                        ? [
                            'scenario_row_sha256' =>
                                $scenarioResolution['scenario_row_sha256'] ?? null,
                            'matrix_sha256' =>
                                $scenarioResolution['matrix_sha256'] ?? null,
                            'matrix_row_sha256' =>
                                $scenarioResolution['matrix_row_sha256'] ?? null,
                        ]
                        : null,
                    'work_summary_id' => is_array($workSummary)
                        ? ($workSummary['id'] ?? null)
                        : null,
                    'work_summary_sha256' => is_array($workSummary)
                        ? ($workSummary['summary_sha256'] ?? null)
                        : null,
                    'average_earning_id' => is_array($averageEarning)
                        ? ($averageEarning['id'] ?? null)
                        : null,
                    'average_earning_row_version' => is_array($averageEarning)
                        ? ($averageEarning['row_version'] ?? null)
                        : null,
                    'average_earning_input_hash' => is_array($averageEarning)
                        ? ($averageEarning['input_hash'] ?? null)
                        : null,
                    'eldp_evidence_id' => is_array($eldp) ? ($eldp['id'] ?? null) : null,
                    'eldp_source_manifest_sha256' => is_array($eldp)
                        ? ($eldp['source_manifest_sha256'] ?? null)
                        : null,
                    'eldp_snapshot_fingerprint' => is_array($eldp)
                        ? ($eldp['snapshot_fingerprint'] ?? null)
                        : null,
                    'ordinary_evidence_id' => is_array($ordinary)
                        ? ($ordinary['id'] ?? null)
                        : null,
                    'ordinary_evidence_source_manifest_sha256' => is_array($ordinary)
                        ? ($ordinary['source_manifest_sha256'] ?? null)
                        : null,
                    'ordinary_evidence_snapshot_fingerprint' => is_array($ordinary)
                        ? ($ordinary['snapshot_fingerprint'] ?? null)
                        : null,
                    'identity' => $identityVersions,
                    'mappings' => $mappingVersions,
                ];
            }
            if ($primaryEmploymentCount !== 1) {
                $issues[] = $this->issue(
                    'jmhz_primary_employment_unresolved',
                    'person',
                    $employeeId,
                    ['10495'],
                );
            }
            if (count($employmentResults) !== count($normalizedEmployments)) {
                $this->invalid(
                    'jmhz_result_employment_set_mismatch',
                    'Vysledek revize obsahuje jinou mnozinu pracovnich vztahu.',
                );
            }
            $this->assertSocialRelationshipSet(
                $personResult,
                array_column($normalizedEmployments, 'employment_id'),
            );
            $normalizedPeople[] = [
                'employee_id' => $employeeId,
                'person_summary' => $personResult,
                'annual_evidence' => $annualEvidence,
                'child_credit_evidence' => $this->childCreditEvidence(
                    $person,
                    $childIdentitySources[$employeeId] ?? [],
                    $caregiverBirthNumberSources[$employeeId] ?? [],
                ),
                'employments' => $normalizedEmployments,
            ];
        }
        if ($normalizedPeople === []) {
            $issues[] = $this->issue('jmhz_employment_set_empty', 'revision', $revisionId);
        }
        if (count($resultPeople) !== count($normalizedPeople)) {
            $this->invalid(
                'jmhz_result_person_set_mismatch',
                'Vysledek revize obsahuje jinou mnozinu osob.',
            );
        }
        // Evidence, která patří k vztahu mimo tuhle revizi, je chyba — ne nález.
        // Nesmí projít tiše: zmrazila by se příprava s cizí právní skutečností.
        $foreignEvidence = array_diff_key($ordinaryEvidenceSources, $usedOrdinaryEvidence);
        if ($foreignEvidence !== []) {
            $this->invalid(
                'jmhz_ordinary_evidence_scope_mismatch',
                'Ordinary evidence patri k pracovnimu vztahu mimo pripravovanou revizi.',
            );
        }
        $foreignAnnualEvidence = array_diff_key($annualEvidenceSources, $usedAnnualEvidence);
        if ($foreignAnnualEvidence !== []) {
            $this->invalid(
                'jmhz_annual_evidence_scope_mismatch',
                'Roční evidence patří k osobě mimo připravovanou revizi.',
            );
        }
        ksort($usedOrdinaryEvidence, SORT_NUMERIC);
        $ordinaryPayloads = [];
        $ordinaryVersions = [];
        foreach ($usedOrdinaryEvidence as $employmentId => $ordinary) {
            $ordinaryPayloads[] = $ordinary['payload'];
            $ordinaryVersions[] = [
                'employment_id' => $employmentId,
                'id' => $ordinary['id'] ?? null,
                'source_manifest_sha256' => $ordinary['source_manifest_sha256'] ?? null,
                'snapshot_fingerprint' => $ordinary['snapshot_fingerprint'] ?? null,
            ];
        }
        $annualVersions = [];
        foreach ($usedAnnualEvidence as $employeeId => $evidence) {
            $annualVersions[] = [
                'employee_id' => $employeeId,
                'tax_year' => $evidence['tax_year'],
                'request_id' => $evidence['request']['id'] ?? null,
                'request_row_version' => $evidence['request']['row_version'] ?? null,
                'settlement_revision_id' => $evidence['settlement']['revision_id'] ?? null,
                'settlement_snapshot_hash' => $evidence['settlement']['snapshot_hash'] ?? null,
                'withholding_revision_id' =>
                    $evidence['withholding_certificate']['revision_id'] ?? null,
                'withholding_snapshot_hash' =>
                    $evidence['withholding_certificate']['snapshot_hash'] ?? null,
            ];
        }
        $employerAnnualVersion = null;
        foreach (self::employerAnnualIssues($supplierId, $periodStart, $employerAnnualEvidence) as $annualIssue) {
            $issues[] = $annualIssue;
        }
        if ($employerAnnualEvidence !== null) {
            if (($employerAnnualEvidence['schema_reference'] ?? null)
                    !== JmhzEmployerAnnualEvidenceService::SCHEMA_REFERENCE
                || ($employerAnnualEvidence['report_year'] ?? null)
                    !== (int) substr($periodStart, 0, 4)
                || ($employerAnnualEvidence['spec_manifest_sha256'] ?? null)
                    !== JmhzSpecPackageCatalog::DEFAULT_MANIFEST_SHA256
            ) {
                $this->invalid(
                    'jmhz_employer_annual_evidence_scope_mismatch',
                    'Roční evidence zaměstnavatele neodpovídá připravovanému období.',
                );
            }
            $employerAnnualVersion = [
                'id' => $this->positiveInt(
                    $employerAnnualEvidence['id'] ?? null,
                    'employer_annual_evidence.id',
                ),
                'report_year' => $employerAnnualEvidence['report_year'],
                'revision_no' => $this->positiveInt(
                    $employerAnnualEvidence['revision_no'] ?? null,
                    'employer_annual_evidence.revision_no',
                ),
                'payload_sha256' => $this->hash(
                    $employerAnnualEvidence['payload_sha256'] ?? null,
                    'employer_annual_evidence.payload_sha256',
                ),
                'spec_manifest_sha256' => $employerAnnualEvidence['spec_manifest_sha256'],
            ];
        }
        $registrations = $this->officeRegistrations(
            $source['offices'] ?? null,
            $normalizedPeople,
            $runId,
            $issues,
        );
        $office = count($registrations) === 1
            && $registrations[0]['social_security_variable_symbol'] !== null
                ? $registrations[0]
                : null;

        $issues = $this->normalizeIssues($issues);
        $scenarioSet = array_keys($scenarioSet);
        sort($scenarioSet, SORT_STRING);
        $payload = [
            'schema_reference' => JmhzPreparationSnapshot::CURRENT_SCHEMA_REFERENCE,
            'builder_version' => self::BUILDER_VERSION,
            'scope' => [
                'supplier_id' => $supplierId,
                'environment' => $environment,
                'run_id' => $runId,
                'source_revision_id' => $revisionId,
                'revision_no' => $revisionNo,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'scenario_set' => $scenarioSet,
            ],
            'specification' => [
                'package_key' => JmhzSpecPackageCatalog::DEFAULT_PACKAGE_KEY,
                'spec_manifest_sha256' => JmhzSpecPackageCatalog::DEFAULT_MANIFEST_SHA256,
                'scenario_catalog_key' => JmhzScenarioRequirementSourceCatalog::CATALOG_KEY,
                'scenario_manifest_sha256' => JmhzScenarioRequirementSourceCatalog::MANIFEST_SHA256,
                'control_catalog_key' => JmhzControlSourceCatalog::CATALOG_KEY,
                'control_manifest_sha256' => JmhzControlSourceCatalog::MANIFEST_SHA256,
            ],
            'source_revision' => [
                'input_snapshot_hash' => $this->hash($revision['input_snapshot_hash'] ?? null, 'input_snapshot_hash'),
                'result_snapshot_hash' => $this->hash($revision['result_snapshot_hash'] ?? null, 'result_snapshot_hash'),
                'ruleset_manifest_hash' => $this->hash($revision['ruleset_manifest_hash'] ?? null, 'ruleset_manifest_hash'),
            ],
            'header' => [
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'environment' => $environment,
            ],
            'employer_summary' => [
                'employer' => $input['employer'] ?? null,
                'office' => $office,
                'offices' => $registrations,
            ],
            'people' => $normalizedPeople,
            'ordinary_evidence' => $ordinaryPayloads,
            'employer_annual_evidence' => $employerAnnualEvidence,
            'source_versions' => [
                'office_id' => is_array($office) ? $office['id'] : null,
                'office_ids' => array_column($registrations, 'id'),
                'employments' => $sourceVersions,
                'ordinary_evidence' => $ordinaryVersions,
                'annual_evidence' => $annualVersions,
                'employer_annual_evidence' => $employerAnnualVersion,
            ],
            'readiness_issue_codes' => array_column($issues, 'code'),
            'readiness_issues' => $issues,
        ];

        return new JmhzPreparationSnapshot($payload, $issues);
    }

    /**
     * Registrace u OSSZ, za které se z revize podává.
     *
     * ─────────────────────────────────────────────────────────────────────────
     * Účtárna se bere z PRACOVNÍHO VZTAHU, ne z běhu
     * ─────────────────────────────────────────────────────────────────────────
     * Dřív se variabilní symbol četl z účtárny běhu (`payroll_runs.office_id`).
     * To je ale jen filtr rozsahu běhu: u celofiremního běhu je `NULL` (a taková
     * příprava tedy nikdy nebyla připravená) a u běhu přes víc účtáren by
     * ukazoval na jedinou z nich, takže by se hlášení odeslalo pod cizím
     * variabilním symbolem. Registrace je vlastností účtárny vztahu, proto se
     * účtárny odvozují ze zmrazeného vstupu — stejně jako v
     * {@see JmhzPvpojPreviewBuilder::offices()}, ze kterého vzniká přehled
     * o výši pojistného.
     *
     * Chybějící variabilní symbol zůstává blokujícím nálezem, ale nově je
     * ADRESNÝ: nese `office` a jeho id, takže účetní ví, KTEROU registraci má
     * doplnit. U jednoúčtárenského běhu je to fakticky totéž hlášení jako dřív.
     *
     * @param list<array<string,mixed>> $people normalizované osoby
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @param-out list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @return list<array{
     *   id:int,code:string,name:string,social_security_variable_symbol:?string
     * }>
     */
    private function officeRegistrations(
        mixed $catalog,
        array $people,
        int $runId,
        array &$issues,
    ): array {
        // The live office catalogue is deliberately not a source of a VS here.
        // A locked payroll revision carries the resolved immutable registration.
        unset($catalog);
        $registrations = [];
        $registrationIdentities = [];
        foreach ($people as $person) {
            foreach ($this->rows(
                $person['employments'] ?? null,
                'people.employments',
            ) as $employment) {
                $employmentId = is_int($employment['employment_id'] ?? null)
                    ? $employment['employment_id']
                    : null;
                $source = $employment['employment'] ?? null;
                $officeId = is_array($source) ? ($source['office_id'] ?? null) : null;
                if (!is_int($officeId) || $officeId <= 0) {
                    $issues[] = $this->issue(
                        'jmhz_employment_without_office',
                        'employment',
                        $employmentId,
                        ['10221'],
                    );
                    continue;
                }
                $registration = is_array($source) ? ($source['office_registration'] ?? null) : null;
                if (!is_array($registration)) {
                    $issues[] = $this->issue(
                        'office_registration_history_missing',
                        'office',
                        $officeId,
                        ['10221'],
                    );
                    continue;
                }
                $versionId = $registration['id'] ?? null;
                $hash = $registration['sha256'] ?? null;
                $symbol = $registration['social_security_variable_symbol'] ?? null;
                $identityValid = is_int($versionId) && $versionId > 0
                    && is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash) === 1;
                if (!$identityValid) {
                    $issues[] = $this->issue(
                        'office_registration_history_missing',
                        'office',
                        $officeId,
                        ['10221'],
                    );
                    continue;
                }
                $identity = ['version_id' => $versionId, 'sha256' => $hash];
                if (isset($registrationIdentities[$officeId])
                    && $registrationIdentities[$officeId] !== $identity) {
                    $issues[] = $this->issue(
                        'office_registration_snapshot_mismatch',
                        'office',
                        $officeId,
                        ['10221'],
                    );
                    continue;
                }
                $registrationIdentities[$officeId] = $identity;
                $valid = is_string($symbol) && preg_match('/^[0-9]{10}$/D', $symbol) === 1;
                if (!$valid) {
                    $issues[] = $this->issue(
                        'social_security_variable_symbol_missing',
                        'office',
                        $officeId,
                        ['10221'],
                    );
                }
                $frozen = [
                    'id' => $officeId,
                    'code' => is_string($registration['office_code'] ?? null) ? $registration['office_code'] : '',
                    'name' => is_string($registration['office_name'] ?? null) ? $registration['office_name'] : '',
                    'social_security_variable_symbol' => $valid ? $symbol : null,
                ];
                if (isset($registrations[$officeId])
                    && $registrations[$officeId]['social_security_variable_symbol'] !== $symbol) {
                    $issues[] = $this->issue(
                        'office_registration_snapshot_mismatch',
                        'office',
                        $officeId,
                        ['10221'],
                    );
                    continue;
                }
                $registrations[$officeId] = $frozen;
            }
        }
        if ($registrations === []) {
            $issues[] = $this->issue(
                'social_security_variable_symbol_missing',
                'run',
                $runId,
                ['10221'],
            );
        }
        ksort($registrations, SORT_NUMERIC);

        return array_values($registrations);
    }

    /**
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @param-out list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @return array<string,mixed>|null
     */
    private function inspectAverageEarning(
        mixed $value,
        int $employmentId,
        string $periodStart,
        array &$issues,
    ): ?array {
        if ($value === null) {
            $issues[] = $this->issue(
                'jmhz_average_hourly_earning_missing',
                'employment',
                $employmentId,
                ['10345'],
            );
            return null;
        }
        $average = $this->object($value, 'employment.average_earning');
        $year = (int) substr($periodStart, 0, 4);
        $quarter = intdiv((int) substr($periodStart, 5, 2) - 1, 3) + 1;
        if (($average['applicable_year'] ?? null) !== $year
            || ($average['applicable_quarter'] ?? null) !== $quarter
            || ($average['status'] ?? null) !== 'approved'
        ) {
            $this->invalid(
                'jmhz_average_hourly_earning_mismatch',
                'Prumerny hodinovy vydelek neodpovida obdobi nebo neni schvaleny.',
            );
        }
        $this->positiveInt($average['id'] ?? null, 'average_earning.id');
        $this->positiveInt(
            $average['row_version'] ?? null,
            'average_earning.row_version',
        );
        $this->positiveInt(
            $average['revision_no'] ?? null,
            'average_earning.revision_no',
        );
        $this->hash($average['ruleset_hash'] ?? null, 'average_earning.ruleset_hash');
        $this->hash($average['input_hash'] ?? null, 'average_earning.input_hash');
        if (!is_string($average['ruleset_id'] ?? null)
            || trim($average['ruleset_id']) === ''
            || !in_array($average['source_kind'] ?? null, ['actual', 'probable'], true)
            || !is_int($average['average_hourly_minor'] ?? null)
            || $average['average_hourly_minor'] <= 0
        ) {
            $this->invalid(
                'jmhz_average_hourly_earning_invalid',
                'Zmrazeny prumerny hodinovy vydelek nema platna data.',
            );
        }
        if (($average['support_status'] ?? null) !== 'supported') {
            $issues[] = $this->issue(
                'jmhz_average_hourly_earning_unverified',
                'employment',
                $employmentId,
                ['10345'],
            );
        }

        return $average;
    }

    /**
     * Chybějící roční údaje zaměstnavatele: do 12/2026 v prosinci typy
     * kolektivních smluv (10214), forma vlastnictví (10220) a průměrné počty
     * zaměstnanců (10038, 10039, 10452); od verze 2027 typy kolektivních
     * smluv v každém měsíci. Jediné pravidlo pro přípravu hlášení i kontrolu
     * před během, aby se prosincová blokace neozvala až po schválení mzdy.
     *
     * @param array<string,mixed>|null $employerAnnualEvidence
     * @return list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}>
     */
    public static function employerAnnualIssues(int $supplierId, string $periodStart, ?array $employerAnnualEvidence): array
    {
        if ($employerAnnualEvidence !== null) {
            return [];
        }
        $issue = static function (string $code, array $attributeIds) use ($supplierId): array {
            sort($attributeIds, SORT_STRING);

            return ['code' => $code, 'entity_type' => 'supplier', 'entity_id' => $supplierId, 'attribute_ids' => $attributeIds];
        };
        if (substr($periodStart, 5, 2) === '12') {
            return [
                $issue('jmhz_employer_annual_collective_agreement_missing', ['10214']),
                $issue('jmhz_employer_annual_ownership_missing', ['10220']),
                $issue('jmhz_employer_annual_ozp_summary_missing', ['10038', '10039', '10452']),
            ];
        }
        if (JmhzSpecVersion::forPeriodStart($periodStart) === JmhzSpecVersion::V2027) {
            return [$issue('jmhz_employer_annual_collective_agreement_missing', ['10214'])];
        }

        return [];
    }

    /**
     * Nálezy podmínek vztahu (pracoviště 10229 až 10231, tristavy, APZ,
     * dočasné přidělení, kategorizace rizika, druh činnosti a scénář
     * formuláře), jak je zjistí příprava hlášení, nad vztahem ze snímku
     * vstupů mzdového běhu. Kontrola před během se ptá touto cestou, aby
     * chybějící místo výkonu práce nebo činnost ohlásila už před výpočtem,
     * ne až příprava hlášení po schválení mzdy.
     *
     * Nevyhlášený číselník obcí a států není nález vztahu: kontrola před
     * během ho hlásí jednou za firmu
     * ({@see \MyInvoice\Service\Payroll\Run\PayrollRunJmhzReadinessProbe::inspect()}).
     * Vztah bez účinných podmínek hlásí už validace snímku běhu
     * (`missing_effective_employment_term`), proto se tu nevrací podruhé.
     *
     * @param array<string,mixed> $entry vztah ze snímku vstupů
     * @return list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}>
     */
    public function termReadinessIssues(array $entry, int $employmentId, string $periodStart): array
    {
        $term = $entry['term'] ?? null;
        if (!is_array($term) || array_is_list($term)) {
            return [];
        }
        $employment = is_array($entry['employment'] ?? null) ? $entry['employment'] : [];
        $periodEnd = (new \DateTimeImmutable($periodStart))->modify('last day of this month')->format('Y-m-d');
        $issues = [];
        $this->resolveTermScenario(
            $term,
            $employmentId,
            self::deferredIncomeType($entry, $employment, $periodStart),
            $issues,
            JmhzExternalCodebookCatalog::publishedForPeriod($periodStart, $periodEnd),
        );

        return array_values(array_filter(
            $issues,
            static fn (array $issue): bool => $issue['code'] !== 'jmhz_workplace_codebooks_not_published',
        ));
    }

    /**
     * Výběr scénáře formuláře a kontrola podmínek vztahu; jediné místo pro
     * přípravu hlášení i kontrolu před během.
     *
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @param-out list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @return array{0:?array<string,mixed>,1:?string,2:list<array<string,string>>}
     *         [rozhodnutí scénáře, klíč scénáře, výklady výchozího stavu]
     */
    private function resolveTermScenario(
        mixed $term,
        int $employmentId,
        ?string $deferredType,
        array &$issues,
        bool $codebooksPublished,
    ): array {
        $scenarioResolution = null;
        $scenarioKey = null;
        $defaultInterpretations = [];
        if (!is_array($term) || array_is_list($term)) {
            $issues[] = $this->issue('effective_term_missing', 'employment', $employmentId);
        } else {
            /*
             * Odložený příjem (scénář 8) se vybírá ručně: podle druhu
             * činnosti by vztah spadl do běžného formuláře, jenže ten
             * za měsíc po skončení vztahu podat nejde (kontrola 348,
             * PPV mimo vykazované období).
             */
            $selection = $this->scenarioSelector()->resolve(
                is_string($term['activity_code'] ?? null)
                    ? $term['activity_code']
                    : null,
                is_string($term['jmhz_relationship_detail_code'] ?? null)
                    ? $term['jmhz_relationship_detail_code']
                    : null,
                $deferredType === null ? null : 'scenario_8',
            );
            $defaultInterpretations = $this->inspectTerm(
                $term,
                $employmentId,
                $issues,
                is_string($selection['evidence']['scenario_key'] ?? null)
                    ? $selection['evidence']['scenario_key']
                    : null,
                $codebooksPublished,
            );
            if (in_array(
                $deferredType,
                \MyInvoice\Repository\Payroll\PayrollDeferredIncomeRepository::SUPPORTED_TYPES,
                true,
            ) && $selection['supported']) {
                $selection['preparation_supported'] = true;
            }
            if (!$selection['supported']) {
                $issueCode = $selection['issue_code'];
                if (!is_string($issueCode)) {
                    throw new \UnexpectedValueException('Resolver scénáře JMHZ nevrátil blocker.');
                }
                $issues[] = $this->issue(
                    $issueCode,
                    'employment',
                    $employmentId,
                    $selection['attribute_ids'],
                );
            } else {
                $scenarioResolution = $selection['evidence'];
                $scenarioKey = $scenarioResolution['scenario_key'] ?? null;
                if (!is_string($scenarioKey)) {
                    throw new \UnexpectedValueException('Resolver scénáře JMHZ nevrátil klíč scénáře.');
                }
                if (!$selection['preparation_supported']) {
                    $issueCode = $selection['readiness_issue_code'];
                    if (!is_string($issueCode)) {
                        throw new \UnexpectedValueException('Resolver scénáře JMHZ nevrátil readiness blocker.');
                    }
                    $issues[] = $this->issue(
                        $issueCode,
                        'employment',
                        $employmentId,
                        $selection['readiness_attribute_ids'],
                    );
                }
            }
        }

        return [$scenarioResolution, $scenarioKey, $defaultInterpretations];
    }

    /**
     * Požaduje hlášení u tohoto vztahu průměrný hodinový výdělek (10345)?
     *
     * Rozhoduje scénář vztahu: například formulář `cinnostKS` (scénář 3,
     * společník nebo jednatel) pole vůbec nemá. Předběžná kontrola před během
     * se ptá tady, aby nežádala nic, co zmrazení hlášení nevyžaduje. Vztah,
     * jehož scénář určit nejde, se bere jako povinný.
     *
     * @param array<string,mixed> $entry vztah ze snímku vstupů
     */
    public function averageEarningRequired(array $entry, string $periodStart): bool
    {
        $term = $entry['term'] ?? null;
        $employment = $entry['employment'] ?? null;
        if (!is_array($term) || array_is_list($term) || !is_array($employment)) {
            return true;
        }
        $selection = $this->scenarioSelector()->resolve(
            is_string($term['activity_code'] ?? null) ? $term['activity_code'] : null,
            is_string($term['jmhz_relationship_detail_code'] ?? null)
                ? $term['jmhz_relationship_detail_code']
                : null,
            self::deferredIncomeType($entry, $employment, $periodStart) === null ? null : 'scenario_8',
        );
        $scenarioKey = $selection['supported'] ? ($selection['evidence']['scenario_key'] ?? null) : null;

        return $this->averageRequiredForScenario(is_string($scenarioKey) ? $scenarioKey : null);
    }

    private function averageRequiredForScenario(?string $scenarioKey): bool
    {
        return $scenarioKey === null || $this->scenarioRequiresAttribute($scenarioKey, '10345');
    }

    private function scenarioRequiresAttribute(string $scenarioKey, string $attributeId): bool
    {
        $this->scenarioRequirements ??= JmhzScenarioRequirementSourceCatalog::load();
        foreach ($this->scenarioRequirements->requirementsForMatrix($scenarioKey) as $requirement) {
            if ($requirement->attributeId === $attributeId) {
                return $requirement->requirement === JmhzFieldRequirementKind::Required;
            }
        }

        return false;
    }

    private function scenarioSelector(): JmhzScenarioSelectorResolver
    {
        return $this->scenarioSelector ??= JmhzScenarioSelectorResolver::load();
    }

    /**
     * @param array<string,mixed> $result
     * @return array<int,array<string,mixed>>
     */
    private function indexResultPeople(array $result): array
    {
        $indexed = [];
        foreach ($this->rows($result['people'] ?? null, 'result.people') as $person) {
            $employeeId = $this->positiveInt(
                $person['employee_id'] ?? null,
                'result.employee_id',
            );
            if (isset($indexed[$employeeId])) {
                $this->invalid(
                    'jmhz_result_person_set_mismatch',
                    'Vysledek revize obsahuje osobu vicekrat.',
                );
            }
            $indexed[$employeeId] = $person;
        }
        ksort($indexed, SORT_NUMERIC);
        return $indexed;
    }

    /**
     * @param array<string,mixed> $person
     * @return array<int,array<string,mixed>>
     */
    private function indexResultEmployments(array $person): array
    {
        $indexed = [];
        foreach ($this->rows(
            $person['employments'] ?? null,
            'result.person.employments',
        ) as $employment) {
            $employmentId = $this->positiveInt(
                $employment['employment_id'] ?? null,
                'result.employment_id',
            );
            if (isset($indexed[$employmentId])) {
                $this->invalid(
                    'jmhz_result_employment_set_mismatch',
                    'Vysledek revize obsahuje pracovni vztah vicekrat.',
                );
            }
            $indexed[$employmentId] = $employment;
        }
        ksort($indexed, SORT_NUMERIC);
        return $indexed;
    }

    /**
     * @param array<string,mixed> $personResult
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @param-out list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @return array<string,mixed>|null
     */
    private function inspectDiscounts(
        array $personResult,
        int $employmentId,
        array &$issues,
    ): ?array {
        $statutory = $personResult['statutory'] ?? null;
        $social = is_array($statutory)
            ? ($statutory['social_insurance'] ?? null)
            : null;
        if (!is_array($social) || array_is_list($social)
            || ($social['status'] ?? null) !== 'calculated'
        ) {
            $issues[] = $this->issue(
                'jmhz_social_result_not_calculated',
                'employment',
                $employmentId,
                ['10370', '10371', '10481', '10482'],
            );
            return null;
        }
        /*
         * Sleva pracujícího důchodce (§ 7d a § 7e ZPSZ) přípravu neblokuje.
         * Částka je součástí zmrazeného výsledku osoby (`person_summary`)
         * a na formulář ji přiřadí resolver jedinému vztahu, který nese
         * pojistné osoby
         * ({@see JmhzScenario1DocumentResolver::employeeSocialDiscount()}).
         * Tady se jen hlídá, že výsledek částku opravdu nese — chybějící
         * údaj není nula.
         */
        $employeeDiscount = $social['working_pensioner_discount_minor_units'] ?? null;
        if (!is_int($employeeDiscount) || $employeeDiscount < 0) {
            $issues[] = $this->issue(
                'jmhz_social_result_not_calculated',
                'employment',
                $employmentId,
            );
        }
        $matched = null;
        foreach ($this->rows(
            $social['relationships'] ?? null,
            'social_insurance.relationships',
        ) as $relationship) {
            if (($relationship['relationship_id'] ?? null)
                === "employment:{$employmentId}"
            ) {
                if ($matched !== null) {
                    $this->invalid(
                        'jmhz_social_relationship_mismatch',
                        'Socialni vysledek obsahuje vztah vicekrat.',
                    );
                }
                $matched = $relationship;
            }
        }
        if ($matched === null) {
            $this->invalid(
                'jmhz_social_relationship_mismatch',
                'Socialni vysledek nepokryva pracovni vztah.',
            );
        }
        $this->inspectPartTimeDiscount($matched, $employmentId, $issues);
        return $matched;
    }

    /**
     * Uplatněná sleva podle § 7a se v měsíčním hlášení vykazuje třemi
     * položkami u dotčené součásti: příznakem 10372, rozsahem kratší
     * pracovní nebo služební doby 10373 a písmenem důvodu 10374. Blokuje se
     * proto jen to, co skutečně chybí — nárok, který limity § 7a odst. 3
     * vyloučily, se v podání neuplatňuje a XML pro něj žádnou položku nenese.
     *
     * @param array<string,mixed> $relationship
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @param-out list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     */
    private function inspectPartTimeDiscount(
        array $relationship,
        int $employmentId,
        array &$issues,
    ): void {
        $evidence = $relationship['part_time_employer_discount'] ?? null;
        if ($evidence === 'not_claimed') {
            return;
        }
        if ($evidence !== 'verified') {
            $issues[] = $this->issue(
                'jmhz_employer_part_time_discount_unverified',
                'employment',
                $employmentId,
                ['10372'],
            );
            return;
        }
        $outcome = $relationship['part_time_employer_discount_outcome'] ?? null;
        if ($outcome !== null && $outcome !== 'applied') {
            return;
        }
        if ($outcome === null) {
            $issues[] = $this->issue(
                'jmhz_employer_part_time_discount_outcome_missing',
                'employment',
                $employmentId,
                ['10372'],
            );
            return;
        }
        $reason = SocialPartTimeDiscountReason::tryFrom(
            is_string($relationship['part_time_employer_discount_reason'] ?? null)
                ? $relationship['part_time_employer_discount_reason']
                : '',
        );
        if ($reason === null) {
            $issues[] = $this->issue(
                'jmhz_employer_part_time_discount_reason_missing',
                'employment',
                $employmentId,
                ['10374'],
            );
            return;
        }
        if (!$reason->requiresShorterWorkingTime()) {
            return;
        }
        // Kontrola 138 ČSSZ žádá 10373 právě u důvodů A až F. Sjednaná týdenní
        // doba je jediný pramen té hodnoty; bez ní se sleva vykázat nedá.
        $weekly = $relationship['agreed_weekly_working_millihours'] ?? null;
        if (!is_int($weekly) || $weekly <= 0 || $weekly % 10 !== 0) {
            $issues[] = $this->issue(
                'jmhz_employer_part_time_discount_working_time_missing',
                'employment',
                $employmentId,
                ['10373'],
            );
        }
    }

    /**
     * @param array<string,mixed> $personResult
     * @param list<int> $employmentIds
     */
    private function assertSocialRelationshipSet(
        array $personResult,
        array $employmentIds,
    ): void {
        $statutory = $this->object(
            $personResult['statutory'] ?? null,
            'person_result.statutory',
        );
        $social = $this->object(
            $statutory['social_insurance'] ?? null,
            'person_result.statutory.social_insurance',
        );
        $actual = [];
        foreach ($this->rows(
            $social['relationships'] ?? null,
            'social_insurance.relationships',
        ) as $relationship) {
            $relationshipId = $relationship['relationship_id'] ?? null;
            if (!is_string($relationshipId)
                || preg_match('/^employment:([1-9][0-9]*)$/D', $relationshipId, $matches) !== 1
            ) {
                $this->invalid(
                    'jmhz_social_relationship_mismatch',
                    'Socialni vysledek obsahuje neplatny vztah.',
                );
            }
            $actual[] = (int) $matches[1];
        }
        sort($actual, SORT_NUMERIC);
        sort($employmentIds, SORT_NUMERIC);
        if ($actual !== $employmentIds) {
            $this->invalid(
                'jmhz_social_relationship_mismatch',
                'Socialni vysledek neobsahuje presne zmrazene pracovni vztahy.',
            );
        }
    }

    /**
     * @param array<string,mixed> $eldp
     * @param array<string,mixed> $revision
     */
    private function assertEldpSource(
        array $eldp,
        int $supplierId,
        array $revision,
        int $employeeId,
        int $employmentId,
        string $periodStart,
        mixed $term,
        mixed $workSummary,
    ): void {
        $payload = $this->object($eldp['payload'] ?? null, 'eldp.payload');
        $scope = $this->object($payload['scope'] ?? null, 'eldp.scope');
        $sourceRevision = $this->object($payload['source_revision'] ?? null, 'eldp.source_revision');
        $sourceEvidence = $this->object($payload['source_evidence'] ?? null, 'eldp.source_evidence');
        $scenarioKey = $scope['scenario_key'];
        $scenarioResolution = $sourceEvidence['scenario_resolution'] ?? null;
        // Mimo scénář 1 a odložený příjem nese řez zařazení scénáře, které
        // se musí shodovat s rozsahem; jinak by ELDP zůstal z jiného formuláře.
        $classifiedScenario = $scenarioKey !== 'scenario_1' && $scenarioKey !== 'scenario_8';
        if ($classifiedScenario) {
            $scenarioResolution = $this->object(
                $scenarioResolution,
                'eldp.source_evidence.scenario_resolution',
            );
        }
        $sections = $this->rows($payload['eldp_sections'] ?? null, 'eldp.sections');
        $revisionId = $this->positiveInt($revision['id'] ?? null, 'revision.id');
        // Odložený příjem (scénář 8) nemá pracovní souhrn: vztah v měsíci
        // netrvá. Místo toho musí zmrazený řez nést období odloženého příjmu.
        $deferred = $scenarioKey === 'scenario_8';
        if (($payload['schema_reference'] ?? null) !== JmhzEldpEvidenceSnapshot::SCHEMA_REFERENCE
            || ($scope['supplier_id'] ?? null) !== $supplierId
            || ($scope['source_revision_id'] ?? null) !== $revisionId
            || ($scope['employee_id'] ?? null) !== $employeeId
            || ($scope['employment_id'] ?? null) !== $employmentId
            || ($scope['period_start'] ?? null) !== $periodStart
            || !JmhzScenarioFormProfile::isOrdinaryDocumentScenario($scenarioKey)
            || ($classifiedScenario
                && ($scenarioResolution['scenario_key'] ?? null) !== $scenarioKey)
            || ($sourceRevision['input_snapshot_hash'] ?? null) !== ($revision['input_snapshot_hash'] ?? null)
            || ($sourceRevision['result_snapshot_hash'] ?? null) !== ($revision['result_snapshot_hash'] ?? null)
            || ($sourceRevision['ruleset_manifest_hash'] ?? null) !== ($revision['ruleset_manifest_hash'] ?? null)
            || !is_array($term) || array_is_list($term)
            || ($sourceEvidence['term_id'] ?? null) !== ($term['id'] ?? null)
            || ($sourceEvidence['term_row_version'] ?? null) !== ($term['row_version'] ?? null)
            || (!$deferred
                && (!is_array($workSummary) || array_is_list($workSummary)
                    || ($sourceEvidence['work_summary_id'] ?? null) !== ($workSummary['id'] ?? null)
                    || ($sourceEvidence['work_summary_sha256'] ?? null) !== ($workSummary['summary_sha256'] ?? null)))
            || ($deferred && !is_array($payload['deferred_income'] ?? null))
            // Dvě sekce má jen měsíc, ve kterém zaměstnanec dovršil důchodový věk.
            || !in_array(count($sections), [1, 2], true)
            || !is_int($eldp['id'] ?? null)
            || !is_string($eldp['source_manifest_sha256'] ?? null)
            || !is_string($eldp['snapshot_fingerprint'] ?? null)
        ) {
            $this->invalid('jmhz_eldp_evidence_mismatch', 'Evidence ELDP neodpovídá zmrazenému pracovnímu vztahu.');
        }
    }

    /**
     * Potvrzený typ odloženého příjmu (JMHZ 10548) vztahu skončeného před
     * vykazovaným měsícem, jinak `null`.
     *
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $employment
     */
    private static function deferredIncomeType(array $entry, array $employment, string $periodStart): ?string
    {
        $deferred = $entry['deferred_income'] ?? null;
        $type = is_array($deferred) ? ($deferred['deferred_type'] ?? null) : null;
        $endDate = $employment['end_date'] ?? null;
        if (!is_string($type) || !is_string($endDate) || $endDate >= $periodStart) {
            return null;
        }

        return $type;
    }

    /** @return list<string> */
    private function stringList(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->invalid('jmhz_source_invalid', "{$field} musi byt seznam.");
        }
        $result = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                $this->invalid('jmhz_source_invalid', "{$field} obsahuje neplatnou hodnotu.");
            }
            $result[] = $item;
        }
        return $result;
    }

    private function checkedAdd(int $left, int $right): int
    {
        if ($right > 0 && $left > PHP_INT_MAX - $right) {
            $this->invalid('jmhz_amount_overflow', 'Agregace castky JMHZ pretekla.');
        }
        return $left + $right;
    }

    /** @param array<string,mixed> $mapping */
    private function assertMapping(array $mapping, int $componentId): void
    {
        if ($mapping['component_definition_id'] !== $componentId
            || $mapping['package_key']
                !== JmhzSpecPackageCatalog::DEFAULT_PACKAGE_KEY
            || $mapping['spec_manifest_sha256']
                !== JmhzSpecPackageCatalog::DEFAULT_MANIFEST_SHA256
        ) {
            $this->invalid(
                'jmhz_component_mapping_mismatch',
                'Mapovani mzdove slozky neodpovida pripnutemu baliku JMHZ.',
            );
        }
        $mappingHash = $this->hash(
            $mapping['mapping_hash'] ?? null,
            'mapping.mapping_hash',
        );
        $expected = [
            'supplier_id' => $mapping['supplier_id'] ?? null,
            'component_definition_id' => $mapping['component_definition_id'],
            'mapping_id' => $mapping['mapping_id'] ?? null,
            'mapping_row_version' => $mapping['mapping_row_version'] ?? null,
            'package_key' => $mapping['package_key'],
            'spec_manifest_sha256' => $mapping['spec_manifest_sha256'],
            'target_attribute_id' => $mapping['target_attribute_id'] ?? null,
            'target_xsd_mapping' => $mapping['target_xsd_mapping'] ?? null,
            'parent_attribute_id' => $mapping['parent_attribute_id'] ?? null,
            'ancestor_attribute_ids' => $mapping['ancestor_attribute_ids'] ?? null,
            'aggregation_role' => $mapping['aggregation_role'] ?? null,
            'aggregation_scope' => $mapping['aggregation_scope'] ?? null,
            'topology_hash' => $mapping['topology_hash'] ?? null,
        ];
        if (!hash_equals(
            $mappingHash,
            hash('sha256', CanonicalJson::encode($expected)),
        )) {
            $this->invalid(
                'jmhz_component_mapping_hash_mismatch',
                'Otisk mapovani mzdove slozky nesouhlasi.',
            );
        }
    }

    /**
     * Patří citlivá identita opravdu téhle osobě, vztahu a prostředí?
     *
     * Identifikátory od ČSSZ (OIČ 10051 a ID PPV 10228) SMĚJÍ CHYBĚT. ČSSZ je
     * přiděluje sama až protokolem o přijetí registrace, takže první hlášení
     * za nově registrovaného zaměstnance se podává jmennou větví
     * `identifikaceType` (viz {@see JmhzScenario1XmlSerializer::identification()}).
     * Historie jména a datumů chybět nesmí nikdy — bez ní nejde postavit ani
     * jmenná větev.
     *
     * Když identifikátory jsou, platí VŠECHNY dosavadní kontroly beze změny.
     * Do podání se přitom dostávají jen jako dvojice, takže se i ověřuje jako
     * dvojice: polovina větve A je stejná chyba jako cizí identifikátor.
     *
     * @param array<string,mixed> $identity
     */
    private function assertIdentity(
        array $identity,
        string $environment,
        int $employeeId,
        int $employmentId,
    ): void {
        $person = $identity['person_external_identifier'] ?? null;
        $employment = $identity['employment_external_identifier'] ?? null;
        $jmhzEmployment = $identity['jmhz_employment_external_identifier'] ?? null;
        $history = $identity['identity'] ?? null;
        if (!is_array($history)
            || ($identity['jmhz_environment'] ?? null) !== $environment
            || ($history['employee_id'] ?? null) !== $employeeId
        ) {
            $this->invalid(
                'jmhz_identity_scope_mismatch',
                'Citliva identita JMHZ neodpovida osobe, vztahu nebo prostredi.',
            );
        }
        // Registrační čtení ID PPV zůstává ve snímku i tehdy, když ho JMHZ
        // čtení nevrátilo (ČSSZ nepřidělila OIČ). Nese provenienci, a proto se
        // kontroluje samo o sobě — do podání se bez OIČ nepromítne.
        if (is_array($employment)
            && (($employment['identifier_type'] ?? null) !== 'id_ppv'
                || ($employment['environment'] ?? null) !== $environment
                || ($employment['employment_id'] ?? null) !== $employmentId
                || ($employment['employee_id'] ?? null) !== $employeeId)
        ) {
            $this->invalid(
                'jmhz_identity_scope_mismatch',
                'Citliva identita JMHZ neodpovida osobe, vztahu nebo prostredi.',
            );
        }
        if ($person === null && $jmhzEmployment === null) {
            return;
        }
        if (!is_array($person) || !is_array($employment) || !is_array($jmhzEmployment)
            || ($person['identifier_type'] ?? null) !== 'ik_mpsv'
            || ($jmhzEmployment['id'] ?? null) !== ($employment['id'] ?? null)
            || ($jmhzEmployment['value'] ?? null) !== ($employment['value'] ?? null)
        ) {
            $this->invalid(
                'jmhz_identity_scope_mismatch',
                'Citliva identita JMHZ neodpovida osobe, vztahu nebo prostredi.',
            );
        }
    }

    /**
     * @param array<string,mixed> $term
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @param-out list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @return list<array{field:string,attribute_id:string,stored_value:string,applied_value:string,basis:string}>
     *         výklady výchozího stavu, které se zapíšou do zmrazeného snímku
     *
     * Vykonávanou pozici (místo výkonu práce 10229 až 10231, APZ, funkční
     * požitky, dočasné přidělení) nesou jen formuláře, jejichž matice ji vede.
     * Vězeň, jiný příjem a pronájem síly (scénáře 4 až 6) ji nemají, takže
     * chybějící pracoviště jejich hlášení nezastaví. Bez zařazení scénáře
     * (`null`) se kontroluje vše jako dřív.
     */
    private function inspectTerm(
        array $term,
        int $employmentId,
        array &$issues,
        ?string $scenarioKey = null,
        bool $codebooksPublished = true,
    ): array {
        $carriesPosition = $scenarioKey === null || $this->scenarioRequiresAttribute($scenarioKey, '10229');
        if ($carriesPosition && ($term['jmhz_external_codebooks_verified_for_period'] ?? null) !== true) {
            /*
             * Číselník obcí a států pro vykazovaný měsíc v aplikaci vůbec
             * není (období od 01/2027 do vyhlášení číselníku pro rok 2027):
             * pracoviště nejde ověřit ani se správným kódem a oprava na kartě
             * vztahu nepomůže. Jiný kód, aby účetní nedostala radu „doplňte
             * obec", která nic nevyřeší.
             */
            $issues[] = $this->issue(
                $codebooksPublished ? 'jmhz_workplace_codebooks_unverified' : 'jmhz_workplace_codebooks_not_published',
                'employment',
                $employmentId,
                ['10229', '10230', '10231'],
            );
        }
        $defaultInterpretations = [];
        foreach ($carriesPosition ? self::DEFAULTED_TRISTATES : [] as $field => $attributeId) {
            $value = $term[$field] ?? null;
            if ($value === 'unverified') {
                // Nevyplněno = „ne". Neblokuje, ale v podání musí být poznat,
                // že hodnota vznikla výkladem, ne prohlášením účetní.
                $defaultInterpretations[] = [
                    'field' => $field,
                    'attribute_id' => $attributeId,
                    'stored_value' => 'unverified',
                    'applied_value' => 'no',
                    'basis' => self::DEFAULT_TRISTATE_BASIS,
                ];
                continue;
            }
            if (!in_array($value, ['yes', 'no'], true)) {
                // Sem spadne jen poškozený nebo chybějící údaj — enum sloupce
                // jiné hodnoty než unverified/no/yes nepřipouští.
                $issues[] = $this->issue('jmhz_verified_boolean_missing', 'employment', $employmentId, [$attributeId]);
            }
        }
        if (($term['jmhz_apz_contribution_status'] ?? null) === 'yes'
            && !is_string($term['jmhz_apz_instrument_code'] ?? null)
        ) {
            $issues[] = $this->issue('jmhz_apz_instrument_missing', 'employment', $employmentId, ['10233']);
        }
        /*
         * Dočasné přidělení (10251 = ANO) potřebuje identifikaci uživatele,
         * jinak ho kontrola 103 ČSSZ odmítne. Uživatel se vyplňuje na kartě
         * pracovního vztahu; termín zmrazený dřív, než ho vztah nesl, ho nemá.
         */
        if (($term['jmhz_temporary_assignment_status'] ?? null) === 'yes'
            && !in_array($term['jmhz_assignment_user_kind'] ?? null, ['ico', 'foreign'], true)
        ) {
            $issues[] = $this->issue('jmhz_temporary_assignment_user_missing', 'employment', $employmentId, ['10252', '10492', '10493', '10494']);
        }
        /*
         * Riziková práce a záchranáři/HZS podniku (§ 5a odst. 1 písm. b, c):
         * hodiny 10273 jsou odpracované hodiny vztahu a kód 10274 plyne ze
         * sazbové kategorie: u písm. c) je to vždy 1 (kategorie 4), u písm. b)
         * musí účetní vybrat 6 nebo 7.
         */
        if (($term['social_employer_rate_category'] ?? null) === 'rescue_and_company_fire_service'
            && !in_array($term['jmhz_risk_categorization_code'] ?? null, ['6', '7'], true)
        ) {
            $issues[] = $this->issue('jmhz_risk_categorization_missing', 'employment', $employmentId, ['10274']);
        }

        return $defaultInterpretations;
    }

    /**
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @param-out list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     */
    private function inspectWorkMonth(mixed $timeMonth, int $employmentId, array &$issues): void
    {
        if (!is_array($timeMonth) || array_is_list($timeMonth)
            || ($timeMonth['status'] ?? null) !== 'approved'
        ) {
            $issues[] = $this->issue('jmhz_work_month_not_approved', 'employment', $employmentId, ['10259', '10260', '10261', '10265', '10268']);
            return;
        }
        $summary = $timeMonth['jmhz_work_summary'] ?? null;
        if (!is_array($summary) || array_is_list($summary)
            || ($timeMonth['jmhz_work_summary_status'] ?? null) !== 'frozen_work_summary'
            || !in_array(
                $summary['derivation_version'] ?? null,
                \MyInvoice\Service\Payroll\Time\PayrollJmhzWorkMonthSummaryBuilder::CONDITIONAL_VERSIONS,
                true,
            )
        ) {
            $issues[] = $this->issue('jmhz_work_summary_v2_missing', 'employment', $employmentId, ['10259', '10260', '10261', '10265', '10268']);
        }
    }

    /**
     * Má ten vztah už KONKRÉTNÍ nález k identitě pro ČSSZ?
     *
     * Sběr zdrojů ({@see JmhzPreparationSnapshotService::supplements()}) hlásí
     * přesnou příčinu (`jmhz_identity_oic_missing`, `jmhz_identity_id_ppv_missing`,
     * `jmhz_identity_unresolved`, …). Obecný nález se pak už nepřidává.
     *
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     */
    private static function hasIdentityIssue(array $issues, int $employmentId): bool
    {
        foreach ($issues as $issue) {
            if ($issue['entity_type'] === 'employment'
                && $issue['entity_id'] === $employmentId
                && str_starts_with($issue['code'], 'jmhz_identity_')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $attributeIds
     * @return array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}
     */
    private function issue(
        string $code,
        string $entityType,
        ?int $entityId,
        array $attributeIds = [],
    ): array
    {
        sort($attributeIds, SORT_STRING);
        return ['code' => $code, 'entity_type' => $entityType, 'entity_id' => $entityId, 'attribute_ids' => $attributeIds];
    }

    /**
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $sourceIssues
     */
    private function hasSpecificEldpIssue(array $sourceIssues, int $employmentId): bool
    {
        foreach ($sourceIssues as $issue) {
            if ($issue['entity_type'] === 'employment'
                && $issue['entity_id'] === $employmentId
                && str_starts_with($issue['code'], 'jmhz_eldp_')
                && $issue['code'] !== 'jmhz_eldp_evidence_missing'
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $sourceIssues
     */
    private function hasSpecificOrdinaryEvidenceIssue(array $sourceIssues, int $employmentId): bool
    {
        foreach ($sourceIssues as $issue) {
            if ($issue['entity_type'] === 'employment'
                && $issue['entity_id'] === $employmentId
                && str_starts_with($issue['code'], 'jmhz_ordinary_evidence_')
                && $issue['code'] !== 'jmhz_ordinary_evidence_missing'
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}> $issues
     * @return list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}>
     */
    private function normalizeIssues(array $issues): array
    {
        usort($issues, static fn (array $left, array $right): int => [
            $left['code'], $left['entity_type'], $left['entity_id'] ?? 0, implode(',', $left['attribute_ids']),
        ] <=> [
            $right['code'], $right['entity_type'], $right['entity_id'] ?? 0, implode(',', $right['attribute_ids']),
        ]);
        $unique = [];
        foreach ($issues as $issue) {
            $unique[CanonicalJson::encode($issue)] = $issue;
        }
        return array_values($unique);
    }

    /** @return array<string,mixed> */
    private function canonicalSnapshot(mixed $json, mixed $expectedHash, string $field): array
    {
        if (!is_string($json) || $json === '') {
            $this->invalid('jmhz_snapshot_missing', "{$field} chybi.");
        }
        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new JmhzPreparationSnapshotException('jmhz_snapshot_invalid', "{$field} neni platny JSON.", $exception);
        }
        $object = $this->object($decoded, $field);
        $canonical = CanonicalJson::encode($object);
        if ($canonical !== $json || !hash_equals($this->hash($expectedHash, $field), hash('sha256', $canonical))) {
            $this->invalid('jmhz_snapshot_hash_mismatch', "Otisk {$field} nesouhlasi.");
        }
        return $object;
    }

    /**
     * Zmrazení měsíčního bloku JMHZ `zvyhodneniDetiMesic` (10439, 10440, 10453).
     *
     * Nároky bere ze zmrazené zákonné evidence mzdové revize, ne z živé
     * tabulky — jinak by se podání rozešlo s výpočtem, ze kterého vzniklo.
     * Identita dítěte se dohledává zvlášť (nárok ji nenese) a zmrazují se
     * jméno, příjmení a datum narození pro obsahové kontroly 114, 128 a 215.
     *
     * Nedoložený nárok (`evidence_status = unverified`) se vynechává stejně
     * jako ve výpočtu daně — kalkulátor ho do zvýhodnění nepustí, takže by
     * v podání stálo dítě, které se v částce neprojevilo.
     *
     * @param array<string,mixed> $person řádek `input.people[]`
     * @param array<string,array{given_name:string,family_name:string,birth_date:string}> $identities
     * @param array<int,string> $caregiverBirthNumbers `id` nároku → rodné číslo jiné vyživující osoby
     * @return array<string,mixed>
     */
    private function childCreditEvidence(array $person, array $identities, array $caregiverBirthNumbers = []): array
    {
        // Chybějící evidence se NEVYKLÁDÁ jako „bez dětí": prázdný seznam
        // proti nenulovému zvýhodnění resolver zastaví jako rozpor podkladu.
        $evidence = $person['statutory_evidence'] ?? null;
        $incomeTax = is_array($evidence) && !array_is_list($evidence)
            ? $evidence['income_tax'] ?? null
            : null;
        $claims = is_array($incomeTax) && !array_is_list($incomeTax)
            ? $incomeTax['child_claims'] ?? null
            : null;
        $children = [];
        $statuses = [];
        $caregivers = [];
        foreach ($this->rows(
            $claims ?? [],
            'statutory_evidence.income_tax.child_claims',
        ) as $claim) {
            if (($claim['evidence_status'] ?? null) !== 'verified') {
                continue;
            }
            $reference = is_string($claim['child_reference'] ?? null)
                ? $claim['child_reference']
                : null;
            $order = $claim['child_order'] ?? null;
            if ($reference === null || !is_int($order) || $order < 1) {
                $this->invalid(
                    'jmhz_child_claim_invalid',
                    'Zmrazeny narok na zvyhodneni na dite nema referenci a poradi.',
                );
            }
            $status = is_string($claim['other_household_caregiver_status'] ?? null)
                ? $claim['other_household_caregiver_status']
                : 'unknown';
            $statuses[$status] = true;
            if ($status === 'present') {
                $caregiver = [
                    'given_name' => (string) ($claim['other_caregiver_given_name'] ?? ''),
                    'family_name' => (string) ($claim['other_caregiver_family_name'] ?? ''),
                    'birth_date' => (string) ($claim['other_caregiver_birth_date'] ?? ''),
                ];
                $birthNumber = is_int($claim['id'] ?? null) ? ($caregiverBirthNumbers[$claim['id']] ?? null) : null;
                if (is_string($birthNumber)) {
                    $caregiver['birth_number'] = $birthNumber;
                }
                $caregivers[] = $caregiver;
            }
            $child = [
                'reference' => $reference,
                'identity' => $identities[$reference] ?? null,
                'order' => $order,
                'ztp_p' => ($claim['ztp_p'] ?? null) === true,
            ];
            // Dítě „N" (10440): pořadí v domácnosti drží, zvýhodnění na ně
            // uplatňuje jiná osoba. Klíč se píše JEN u něj, aby zmrazené
            // podklady s uplatněnými dětmi zůstaly beze změny; chybějící
            // klíč resolver čte jako uplatněné dítě.
            if (($claim['credit_status'] ?? 'claimed') === 'claimed_by_other') {
                $child['credit_claimed'] = false;
            }
            $children[] = $child;
        }
        usort(
            $children,
            static fn (array $left, array $right): int =>
                [$left['order'], $left['reference']]
                <=> [$right['order'], $right['reference']],
        );
        $unique = [];
        foreach ($caregivers as $caregiver) {
            // Tutéž osobu jmenuje každý nárok domácnosti; rodné číslo nemusí nést všechny.
            $key = $caregiver['given_name'] . '|' . $caregiver['family_name'] . '|' . $caregiver['birth_date'];
            if (!isset($unique[$key]) || isset($caregiver['birth_number'])) {
                $unique[$key] = $caregiver;
            }
        }
        ksort($unique);

        /*
         * Nezodpovězený nárok (`unknown`) vedle zodpovězeného není rozpor:
         * otázka míří na TUTÉŽ domácnost, takže odpověď u jednoho nároku platí
         * pro všechny. Typicky jde o dítě „N", u kterého je jiná osoba povinná,
         * a vlastní dítě, u kterého účetní otázku nevyplnila.
         */
        if (count($statuses) > 1) {
            unset($statuses['unknown']);
        }

        return [
            // Odporující si odpovědi (`none` proti `present`) se nesjednocují,
            // jen zmrazí — rozhodnout je musí účetní, ne serializér.
            'other_household_caregiver_status' => match (true) {
                $children === [] => 'none',
                count($statuses) > 1 => 'inconsistent',
                default => (string) array_key_first($statuses),
            },
            'other_household_caregivers' => array_values($unique),
            'children' => $children,
        ];
    }

    /**
     * Nález k otázce, zda tytéž děti vyživuje i jiná osoba (10453), nad
     * zmrazenou evidencí nároků na děti. Jediné pravidlo pro sestavení
     * hlášení ({@see JmhzScenario1DocumentResolver}) i kontrolu před během.
     *
     * Otázka se týká jen osoby, která zvýhodnění na aspoň jedno dítě sama
     * uplatňuje; dítě „N" (uplatňuje jiná osoba) ji samo nezakládá.
     *
     * @param array<string,mixed> $evidence výstup {@see self::childCreditEvidence()}
     */
    public static function childCaregiverIssueCode(array $evidence): ?string
    {
        $children = is_array($evidence['children'] ?? null) ? $evidence['children'] : [];
        $claimed = array_filter(
            $children,
            static fn (mixed $child): bool => is_array($child) && ($child['credit_claimed'] ?? true) !== false,
        );
        if ($claimed === []) {
            return null;
        }
        $status = $evidence['other_household_caregiver_status'] ?? null;
        if (in_array($status, ['none', 'present'], true)) {
            return null;
        }

        // `unknown` = otázku nikdo nezodpověděl, `inconsistent` = nároky si
        // u téže domácnosti odporují; obojí musí rozhodnout účetní.
        return $status === 'inconsistent'
            ? 'jmhz_scenario1_child_credit_caregiver_inconsistent'
            : 'jmhz_scenario1_child_credit_caregiver_unknown';
    }

    /**
     * Totéž nad osobou ze snímku vstupů běhu, nasucho pro kontrolu před během:
     * po schválení mzdy stojí doplnění odpovědi opravnou revizi.
     *
     * @param array<string,mixed> $person řádek `input.people[]`
     */
    public function childCaregiverReadinessIssue(array $person): ?string
    {
        try {
            return self::childCaregiverIssueCode($this->childCreditEvidence($person, []));
        } catch (JmhzPreparationSnapshotException $exception) {
            // Nárok bez dítěte nebo pořadí by přípravu hlášení zastavil stejně.
            return $exception->validationCode;
        }
    }

    /** @return array<string,mixed> */
    private function object(mixed $value, string $field): array
    {
        if (!is_array($value) || array_is_list($value)) {
            $this->invalid('jmhz_source_invalid', "{$field} musi byt objekt.");
        }
        return $value;
    }

    /** @return list<array<string,mixed>> */
    private function rows(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->invalid('jmhz_source_invalid', "{$field} musi byt seznam.");
        }
        foreach ($value as $row) {
            if (!is_array($row) || array_is_list($row)) {
                $this->invalid('jmhz_source_invalid', "{$field} obsahuje neplatny radek.");
            }
        }
        return $value;
    }

    private function positiveInt(mixed $value, string $field): int
    {
        if (!is_int($value) || $value <= 0) {
            $this->invalid('jmhz_source_invalid', "{$field} musi byt kladne cele cislo.");
        }
        return $value;
    }

    private function date(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            $this->invalid('jmhz_source_invalid', "{$field} neni platne datum.");
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            $this->invalid('jmhz_source_invalid', "{$field} neni platne datum.");
        }
        return $value;
    }

    private function hash(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/^[0-9a-f]{64}$/D', $value) !== 1) {
            $this->invalid('jmhz_source_invalid', "{$field} neni platny SHA-256.");
        }
        return $value;
    }

    private function invalid(string $code, string $message): never
    {
        throw new JmhzPreparationSnapshotException($code, $message);
    }
}
