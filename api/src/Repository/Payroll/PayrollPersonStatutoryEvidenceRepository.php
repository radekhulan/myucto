<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use DateTimeImmutable;
use InvalidArgumentException;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Payroll\Employment\PayrollOpenAgreements;
use MyInvoice\Service\Payroll\IncomeTax\StudentTaxCredit;
use MyInvoice\Service\Payroll\IncomeTax\TaxCreditKind;
use MyInvoice\Service\Payroll\IncomeTax\TaxDeclarationEffectiveMonth;
use MyInvoice\Service\Payroll\IncomeTax\TaxpayerCreditEntitlement;
use MyInvoice\Service\Payroll\PayrollApprovedPeriodFreeze;
use MyInvoice\Service\Payroll\Pension\PayrollPensionAgeTable;
use MyInvoice\Service\Payroll\Pension\PayrollPensionStatus;
use MyInvoice\Service\Payroll\PayrollPersonStatutoryEvidenceValidator;
use MyInvoice\Service\Payroll\Run\PayrollRunCommand;
use MyInvoice\Service\Payroll\Run\PayrollRunStatus;
use MyInvoice\Service\Payroll\Run\PayrollRunWorkflow;
use PDO;
use UnexpectedValueException;

final class PayrollPersonStatutoryEvidenceRepository
{
    /**
     * Jediný popis kolekcí zákonné evidence osoby.
     *
     * Dotaz za jednu osobu i dávkový dotaz nad celou množinou se z něj GENERUJÍ,
     * takže nemůžou dostat jiné sloupce ani jiné řazení. Kdyby to byly dva SQL
     * literály, rozejdou se — a snapshot mzdového běhu by tiše změnil obsah.
     *
     * @var array<string, array<string, array{table:string, columns:string, order:string}>>
     */
    private const COLLECTIONS = [
        'health' => [
            'coverages' => [
                'table' => 'payroll_person_health_coverage_history',
                'columns' => 'id, jurisdiction, foreign_country_code,
                            jurisdiction_evidence_reference, insurer_status,
                            insurer_code, insurer_evidence_reference,
                            health_evidence_document_id, health_evidence_document_sha256,
                            effective_from, effective_to, row_version',
                'order' => 'effective_from, id',
            ],
            'minimum_reductions' => [
                'table' => 'payroll_person_health_minimum_reductions',
                'columns' => 'id, reason, evidence_reference,
                            effective_from, effective_to, row_version',
                'order' => 'reason, effective_from, id',
            ],
            'month_evidence' => [
                'table' => 'payroll_person_health_month_evidence',
                'columns' => 'id, period_start, top_up_responsibility,
                            top_up_responsibility_evidence_reference,
                            selected_top_up_employer_reference,
                            selected_top_up_employer_evidence_reference,
                            row_version',
                'order' => 'period_start, id',
            ],
            'other_employer_bases' => [
                'table' => 'payroll_person_health_other_employer_bases',
                'columns' => 'id, period_start, employer_reference,
                            assessment_base_minor_units, employment_from,
                            employment_to, evidence_reference, row_version',
                'order' => 'period_start, employer_reference, id',
            ],
        ],
        'income_tax' => [
            'declarations' => [
                'table' => 'payroll_person_tax_declarations',
                'columns' => 'id, status, signed_on, effective_from, effective_to,
                            evidence_reference, row_version',
                'order' => 'effective_from, id',
            ],
            'residences' => [
                'table' => 'payroll_person_tax_residences',
                'columns' => 'id, residence, country_code, effective_from,
                            effective_to, evidence_reference, row_version',
                'order' => 'effective_from, id',
            ],
            'credit_claims' => [
                'table' => 'payroll_person_tax_credit_claims',
                'columns' => 'id, credit_kind, evidence_status, effective_from,
                            effective_to, evidence_reference, row_version',
                'order' => 'credit_kind, effective_from, id',
            ],
            'child_claims' => [
                'table' => 'payroll_person_tax_child_claims',
                'columns' => 'id, child_reference, child_order, credit_status,
                            ztp_p, evidence_status, shared_household_confirmed,
                            other_claimant_excluded,
                            other_household_caregiver_status,
                            other_caregiver_given_name,
                            other_caregiver_family_name,
                            other_caregiver_birth_date,
                            effective_from, effective_to,
                            evidence_reference, row_version',
                // Odkaz `dependant-<id>` se při shodném pořadí řadí číselně (délka, pak text),
                // jako PayrollChildReference::compareByClaimOrder().
                'order' => 'child_order, CHAR_LENGTH(child_reference), child_reference, effective_from, id',
            ],
        ],
        'social' => [
            'jurisdictions' => [
                'table' => 'payroll_person_social_jurisdictions',
                'columns' => 'id, jurisdiction, foreign_country_code,
                            jurisdiction_evidence_reference, a1_status,
                            a1_certificate_reference, a1_valid_until,
                            effective_from, effective_to, row_version',
                'order' => 'effective_from, id',
            ],
            'discount_claims' => [
                'table' => 'payroll_person_social_discount_claims',
                'columns' => 'id, status, effective_from, effective_to,
                            evidence_reference, row_version',
                'order' => 'effective_from, id',
            ],
        ],
    ];

    /**
     * Kolekce, do kterých vede zapisovací cesta z karty osoby.
     *
     * Klíč = jméno sekce v API i v UI, `section`/`collection` ukazuje zpět do
     * `COLLECTIONS`, odkud se bere tabulka i seznam sloupců — editor tak nemůže
     * číst jiné sloupce než snímek mzdového běhu.
     *
     * `fields` jsou VĚCNÉ sloupce (bez `id`, dat účinnosti a `row_version`);
     * jejich hodnoty prochází stejným `PayrollPersonStatutoryEvidenceValidator`em
     * jako čtecí cesta, takže se pravidla nemůžou rozejít.
     *
     * `timeline` říká, jestli řada musí pokrývat čas beze zbytku
     * (`contiguous`, výchozí), nebo jestli je díra legitimní stav (`sparse`).
     *
     * `granularity` říká, jestli se účinnost zadává po celých měsících
     * (`month`, výchozí), nebo po dnech (`day`), viz `assertTimeline()`.
     *
     * `frozen` (výchozí true) říká, jestli řádky zamyká hranice schválené
     * mzdy; `optional_payload`, jestli smí sekce v těle požadavku chybět.
     *
     * @var array<string, array{
     *     section:string,
     *     collection:string,
     *     kind:'interval'|'month',
     *     timeline?:'contiguous'|'sparse',
     *     granularity?:'month'|'day',
     *     frozen?:bool,
     *     optional_payload?:bool,
     *     fields:list<string>
     * }>
     */
    /**
     * Jména sekcí, jak je zná API i UI — pár k unionu
     * `PayrollStatutoryEvidenceSection` ve `web/src/api/payroll.ts`.
     *
     * Musí se krýt s klíči {@see self::EDITABLE}; PHP konstantu nejde odvodit
     * výrazem, tak to hlídá test (`PayrollPersonStatutoryEvidenceApiTest`).
     *
     * @var list<string>
     */
    public const EDITABLE_SECTIONS = [
        'tax_declarations',
        'tax_residences',
        'tax_credit_claims',
        'social_jurisdictions',
        'social_discount_claims',
        'health_coverages',
        'health_month_evidence',
        'health_minimum_reductions',
        'health_other_employer_bases',
        'social_pension_age',
        'social_pensions',
    ];

    private const EDITABLE = [
        'tax_declarations' => [
            'section' => 'income_tax',
            'collection' => 'declarations',
            'kind' => 'interval',
            'fields' => ['status', 'signed_on', 'evidence_reference'],
        ],
        'tax_residences' => [
            'section' => 'income_tax',
            'collection' => 'residences',
            'kind' => 'interval',
            'fields' => ['residence', 'country_code', 'evidence_reference'],
        ],
        'tax_credit_claims' => [
            'section' => 'income_tax',
            'collection' => 'credit_claims',
            'kind' => 'interval',
            /*
             * Slevy podle § 35ba jsou SOUBĚŽNÉ řady po druzích a žádná z nich
             * není povinná. Souvislost by proto vynucovala výplňový řádek,
             * který nemá jak vypadat — evidence slevy nezná hodnotu
             * „neuplatňuje se“, uplatnění se vyjadřuje existencí řádku.
             * Překryv téhož druhu odmítá validátor (`intervalRows` řadu dělí
             * podle `credit_kind`), takže se tím nic nepovoluje navíc.
             */
            'timeline' => 'sparse',
            'fields' => ['credit_kind', 'evidence_status', 'evidence_reference'],
        ],
        'social_jurisdictions' => [
            'section' => 'social',
            'collection' => 'jurisdictions',
            'kind' => 'interval',
            'fields' => [
                'jurisdiction',
                'foreign_country_code',
                'jurisdiction_evidence_reference',
                'a1_status',
                'a1_certificate_reference',
                'a1_valid_until',
            ],
        ],
        'social_discount_claims' => [
            'section' => 'social',
            'collection' => 'discount_claims',
            'kind' => 'interval',
            'fields' => ['status', 'evidence_reference'],
        ],
        'health_coverages' => [
            'section' => 'health',
            'collection' => 'coverages',
            'kind' => 'interval',
            'fields' => [
                'jurisdiction',
                'foreign_country_code',
                'jurisdiction_evidence_reference',
                'insurer_status',
                'insurer_code',
                'insurer_evidence_reference',
                'health_evidence_document_id',
                'health_evidence_document_sha256',
            ],
        ],
        'health_month_evidence' => [
            'section' => 'health',
            'collection' => 'month_evidence',
            'kind' => 'month',
            'fields' => [
                'top_up_responsibility',
                'top_up_responsibility_evidence_reference',
                'selected_top_up_employer_reference',
                'selected_top_up_employer_evidence_reference',
            ],
        ],
        /*
         * Výjimky z minimálního vyměřovacího základu zdravotního pojištění
         * (§ 3 odst. 8 a 9 zákona č. 592/1992 Sb.).
         *
         * Do téhle sekce dřív nevedla žádná zapisovací cesta: výpočet (tabulku
         * čte HealthMinimumResolver přes snímek běhu) výjimky znal, ale zadat je
         * nešlo. Státnímu pojištěnci, držiteli ZTP/P nebo OSVČ platící zálohy
         * z minima proto mzda tiše dorovnávala pojistné do minima, které
         * nedluží.
         *
         * Řada je `sparse` (výjimka je stav, který většina lidí nemá) a dělí se
         * podle důvodu; překryv téhož důvodu odmítá validátor. Účinnost jde
         * zadat po DNECH: § 3 odst. 9 písm. c) snižuje minimum poměrně podle
         * kalendářních dnů, kdy se osoba stala státním pojištěncem nebo
         * držitelem průkazu ZTP či ZTP/P, a HealthMinimumResolver po dnech
         * počítá. Celoměsíční důvody (OSVČ, pěstoun: § 3 odst. 8 „po celé
         * rozhodné období") hlídá resolver, ne zápis.
         */
        'health_minimum_reductions' => [
            'section' => 'health',
            'collection' => 'minimum_reductions',
            'kind' => 'interval',
            'timeline' => 'sparse',
            'granularity' => 'day',
            'fields' => ['reason', 'evidence_reference'],
        ],
        /*
         * Vyměřovací základ u jiného zaměstnavatele za měsíc (§ 3 odst. 10:
         * minimum se posuzuje z úhrnu základů a doplatek jde přes zvoleného
         * zaměstnavatele). Měsíční evidence se na tyhle řádky odkazuje volbou
         * plátce doplatku, takže se validují v jednom plánu s ní.
         */
        'health_other_employer_bases' => [
            'section' => 'health',
            'collection' => 'other_employer_bases',
            'kind' => 'month',
            'fields' => [
                'employer_reference',
                'assessment_base_minor_units',
                'employment_from',
                'employment_to',
                'evidence_reference',
            ],
        ],
        /*
         * Důchodové údaje osoby (PayrollPensionStatus): den dosažení důchodového
         * věku a pobíraný důchod. Jediný zdroj kódu D a odečtených dob pro roční
         * evidenční list i měsíční hlášení JMHZ.
         *
         * Obě řady jsou `sparse` a zadávají se po DNECH (věk se dovršuje v den
         * narozenin, důchod se přiznává od dne). Do snímku mzdového běhu
         * nepatří (`section` = `pension`, viz PayrollPersonPensionEvidenceRepository),
         * a proto je nezamyká ani hranice schválené mzdy (`frozen` = false):
         * schválená mzda je nečetla a ELDP řez i evidenční list si hodnotu
         * zmrazí sami ve chvíli sestavení. Opravit špatně zapsaný den tak jde
         * i zpětně a projeví se jen v hlášení, které se teprve sestaví.
         *
         * `optional_payload`: starší volající (import, hromadné doplnění) sekce
         * neposílají; chybějící klíč znamená „beze změny", ne „smazat vše".
         */
        'social_pension_age' => [
            'section' => 'pension',
            'collection' => 'age',
            'kind' => 'interval',
            'timeline' => 'sparse',
            'granularity' => 'day',
            'frozen' => false,
            'optional_payload' => true,
            'fields' => ['basis', 'evidence_reference'],
        ],
        'social_pensions' => [
            'section' => 'pension',
            'collection' => 'pensions',
            'kind' => 'interval',
            'timeline' => 'sparse',
            'granularity' => 'day',
            'frozen' => false,
            'optional_payload' => true,
            'fields' => [
                'pension_type_code',
                'early_retirement',
                'reduced_retirement_age',
                'evidence_reference',
            ],
        ],
    ];

    /**
     * Lidské vysvětlení k důkazu. Není v `COLLECTIONS`, protože do snímku
     * mzdového běhu nepatří — reference musí zůstat kanonická (viz validátor),
     * takže „proč to tak je" nemá kam jinam jít.
     */
    private const NOTE_COLUMN = 'evidence_note';

    private const NOTE_MAX_LENGTH = 500;

    /** Alias skupinového klíče; po seskupení se z řádku zase odstraní. */
    private const GROUP_KEY = 'snapshot_group_employee_id';

    private const CHUNK_SIZE = 500;

    private const SAVEPOINT = 'payroll_person_statutory_evidence_save';

    /**
     * ID pro řádky, které teprve vzniknou.
     *
     * Validátor vyžaduje kladné `id` i `row_version` už při kontrole — a to je
     * dobře, protože jinak by se čtecí a zápisová cesta validovaly jinak. Nové
     * řádky proto dostanou jen pro tu kontrolu náhradní ID; do SQL se nikdy
     * nedostane, INSERT si nechá vygenerovat vlastní.
     */
    private const PLANNED_ID_BASE = 1_000_000_000;

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollPersonStatutoryEvidenceValidator $validator,
        private readonly PayrollApprovedPeriodFreeze $freeze,
        private readonly ActivityLogger $activityLogger,
        private readonly PayrollRunWorkflow $workflow = new PayrollRunWorkflow(),
    ) {}

    /**
     * Musí řada sekce navazovat den po dni (bez děr)? Hromadná doplnění podle
     * toho volí začátek věty za skončenou poslední větou.
     */
    public static function isContiguous(string $section): bool
    {
        $spec = self::EDITABLE[$section]
            ?? throw new InvalidArgumentException("Neznámá sekce zákonné evidence {$section}.");

        return ($spec['timeline'] ?? 'contiguous') === 'contiguous';
    }

    /**
     * Tabulka editovatelné sekce — pro dotazy nad celou množinou osob
     * (hromadné doplnění evidence), aby jméno tabulky nežilo na dvou místech.
     */
    public static function sectionTable(string $section): string
    {
        $spec = self::EDITABLE[$section]
            ?? throw new InvalidArgumentException("Neznámá sekce zákonné evidence {$section}.");

        return self::collectionOf($spec)['table'];
    }

    /**
     * Tabulka a sloupce editovatelné sekce. Důchodové řady nejsou
     * v `COLLECTIONS` (ty tvoří snímek mzdového běhu), drží je jejich čtecí
     * repozitář.
     *
     * @param array{section:string,collection:string} $spec
     * @return array{table:string,columns:string,order:string}
     */
    private static function collectionOf(array $spec): array
    {
        return $spec['section'] === 'pension'
            ? PayrollPersonPensionEvidenceRepository::COLLECTIONS[$spec['collection']]
            : self::COLLECTIONS[$spec['section']][$spec['collection']];
    }

    /** @return array<string,mixed>|null */
    public function snapshot(
        int $supplierId,
        int $employeeId,
        string $effectiveOn,
    ): ?array {
        $exists = $this->db->pdo()->prepare(
            'SELECT 1
               FROM payroll_employees
              WHERE supplier_id = ? AND id = ?'
        );
        $exists->execute([$supplierId, $employeeId]);
        if ($exists->fetchColumn() === false) {
            return null;
        }

        $raw = [];
        foreach (self::COLLECTIONS as $section => $collections) {
            foreach ($collections as $key => $collection) {
                $raw[$section][$key] = $this->rows(
                    sprintf(
                        'SELECT %s FROM %s WHERE supplier_id = ? AND employee_id = ?
                          ORDER BY %s',
                        $collection['columns'],
                        $collection['table'],
                        $collection['order'],
                    ),
                    [$supplierId, $employeeId],
                );
            }
        }

        return $this->validator->normalize($employeeId, $effectiveOn, $raw);
    }

    /**
     * Dávkový protějšek snapshot(): jedenáct dotazů na CELOU množinu osob místo
     * jedenácti na každou z nich.
     *
     * Výsledek je pro každou osobu bajtově shodný se samostatným snapshot():
     * seskupovací sloupec jde do SELECTu pod vlastním aliasem a po seskupení se
     * z řádku odstraní, `ORDER BY` zůstává beze změny — podposloupnost globálně
     * seřazeného výsledku pro jednu osobu má totéž pořadí jako dotaz za ni samotnou.
     *
     * @param list<int> $employeeIds
     * @return array<int,array<string,mixed>> klíčováno ID osoby; osoby, které
     *     firmě nepatří, ve výsledku chybí (jako null z snapshot())
     */
    public function snapshotMany(
        int $supplierId,
        array $employeeIds,
        string $effectiveOn,
    ): array {
        $known = $this->existingEmployeeIds($supplierId, $employeeIds);
        if ($known === []) {
            return [];
        }

        $grouped = [];
        foreach (self::COLLECTIONS as $section => $collections) {
            foreach ($collections as $key => $collection) {
                $grouped[$section][$key] = $this->groupedRows($collection, $supplierId, $known);
            }
        }

        $result = [];
        foreach ($known as $employeeId) {
            $raw = [];
            foreach ($grouped as $section => $collections) {
                foreach ($collections as $key => $rows) {
                    $raw[$section][$key] = $rows[$employeeId] ?? [];
                }
            }
            $result[$employeeId] = $this->validator->normalize(
                $employeeId,
                $effectiveOn,
                $raw,
            );
        }

        return $result;
    }

    /**
     * Podklad pro editor zákonné evidence na kartě osoby.
     *
     * Na rozdíl od `snapshot()` vrací CELOU historii (uživatel musí vidět, co
     * kdy platilo), a k tomu blokátory k datu snímku — tedy přesně ty klíče,
     * kterými `PayrollRunStatutoryInputAssembler` shodí mzdový běh do ručního
     * posouzení. Bez nich by stránka jen ukazovala prázdné tabulky a nedala by
     * odpověď na otázku „proč mi neprojde srpen".
     *
     * @return array<string,mixed>|null null = osoba téhle firmě nepatří
     */
    public function editorView(
        int $supplierId,
        int $employeeId,
        string $effectiveOn,
    ): ?array {
        if (!$this->employeeExists($supplierId, $employeeId)) {
            return null;
        }

        $sections = [];
        foreach (array_keys(self::EDITABLE) as $key) {
            $sections[$key] = $this->editorRows($supplierId, $employeeId, $key);
        }
        $frozenThrough = $this->freeze->frozenThrough($supplierId);
        try {
            $snapshot = $this->snapshot($supplierId, $employeeId, $effectiveOn);
        } catch (InvalidArgumentException) {
            $snapshot = null;
        }

        return [
            'employee_id' => $employeeId,
            'effective_on' => $effectiveOn,
            'frozen_through' => $frozenThrough,
            // Co z evidence plyne, i když to žádný řádek nenese. Sleva na
            // poplatníka vzniká podpisem prohlášení — editor ji ukazuje v sekci
            // slev ze STEJNÉHO pravidla, podle kterého ji počítá mzda.
            'derived' => [
                'taxpayer_credit' => TaxpayerCreditEntitlement::fromDeclarationStatus(
                    $snapshot['income_tax']['declaration']['status'] ?? null,
                ),
                // Jen nabídka pro formulář: zapisuje ji účetní, ne server.
                'pension_age_suggestion' => $this->pensionAgeSuggestion($supplierId, $employeeId),
                'tax_declaration_checks' => $this->taxDeclarationChecks(
                    $supplierId,
                    $employeeId,
                    $sections['tax_declarations'],
                ),
            ],
            // Bez tohohle editor ví, že je historie zamčená, ale ne ČÍM —
            // uživatel by musel sám najít mzdový běh, který hranici drží,
            // a odejít ho otevřít jinam. Dotaz je stejně tak jako tak jeden.
            'frozen_runs' => $this->frozenRuns($supplierId, $frozenThrough),
            'sections' => $sections,
            // Starší klienti četli základy u jiného zaměstnavatele odsud,
            // dokud nebyly editovatelnou sekcí (`health_other_employer_bases`).
            'other_employer_bases' => $this->rows(
                sprintf(
                    'SELECT %s FROM %s WHERE supplier_id = ? AND employee_id = ?
                      ORDER BY %s',
                    self::COLLECTIONS['health']['other_employer_bases']['columns'],
                    self::COLLECTIONS['health']['other_employer_bases']['table'],
                    self::COLLECTIONS['health']['other_employer_bases']['order'],
                ),
                [$supplierId, $employeeId],
            ),
            'blockers' => $this->blockers($snapshot, $effectiveOn),
        ];
    }

    /**
     * Uloží celou zákonnou evidenci osoby jedním krokem.
     *
     * ## Proč jeden společný zápis a ne endpoint na řádek
     *
     * Kolekce jsou ČASOVÉ ŘADY a jejich pravidla (žádný překryv, žádná díra)
     * platí nad celou řadou, ne nad řádkem. Kdyby se řádky ukládaly po jednom,
     * musel by mezistav pravidla porušovat — uživatel by musel hádat pořadí
     * kroků. Tělo požadavku proto popisuje CÍLOVÝ stav a rozdíl si spočítá
     * server.
     *
     * ## Jak se verzuje v čase
     *
     * 1. Řádek, který začal PŘED koncem posledního schváleného období, je
     *    zmrazený: jeho začátek se nesmí posunout, nesmí se smazat a věcná
     *    změna se do něj nezapíše. Místo toho se uzavře posledním zmrazeným
     *    dnem a nová právní skutečnost vznikne jako NOVÝ řádek od následujícího
     *    dne — historie schválené mzdy se tak nikdy nepřepíše.
     * 2. Doplnit CHYBĚJÍCÍ řádek do zmrazeného období naopak jde. Nic tím
     *    nepřepisuje (schválená revize si drží vlastní snímek) a je to přesně
     *    ten úkon, kvůli kterému uživatel na stránku přišel.
     * 3. Řádky jedné řady musí na sebe navazovat den po dni. Díra v řadě není
     *    „nevyplněno", ale měsíc, ve kterém mzdový běh spadne do ručního
     *    posouzení — a to je lepší odmítnout při zápisu než objevit při výpočtu.
     * 4. Účinnost se zadává po celých měsících. Čtecí cesta totiž vyhodnocuje
     *    evidenci k prvnímu dni měsíce (daně) nebo přes celý kalendářní měsíc
     *    (pojistné), takže změna uprostřed měsíce by se buď ztratila, nebo by
     *    ve snímku vyrobila dvě současně platné verze. Výjimkou jsou výjimky
     *    z minima zdravotního pojištění, které se čtou po dnech (viz EDITABLE).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function save(
        int $supplierId,
        int $employeeId,
        array $payload,
        string $effectiveOn,
        ?int $userId,
        ?string $ip,
        ?string $userAgent,
    ): array {
        $pdo = $this->db->pdo();
        $owns = !$pdo->inTransaction();
        if ($owns) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
        }

        try {
            $this->lockEmployee($supplierId, $employeeId);
            $frozenThrough = $this->freeze->frozenThrough($supplierId);

            $plans = [];
            $deletions = [];
            foreach (self::EDITABLE as $key => $spec) {
                $current = [];
                foreach ($this->editorRows($supplierId, $employeeId, $key) as $row) {
                    $current[(int) $row['id']] = $row;
                }
                $input = ($spec['optional_payload'] ?? false) === true
                    && !array_key_exists($key, is_array($payload['sections'] ?? null) ? $payload['sections'] : [])
                    ? array_values($current)
                    : $this->inputRows($payload, $key);
                [$plans[$key], $deletions[$key]] = $this->planCollection(
                    $key,
                    $spec,
                    $current,
                    $input,
                    ($spec['frozen'] ?? true) ? $frozenThrough : null,
                );
            }

            foreach (self::EDITABLE as $key => $spec) {
                if ($spec['kind'] === 'interval') {
                    $this->assertTimeline(
                        $key,
                        $plans[$key],
                        ($spec['timeline'] ?? 'contiguous') === 'contiguous',
                        ($spec['granularity'] ?? 'month') === 'month',
                    );
                }
            }
            $this->assertPlannedEvidenceIsValid(
                $employeeId,
                $plans,
                $effectiveOn,
            );
            $this->assertStudentCreditAgeLimits(
                $supplierId,
                $employeeId,
                $plans['tax_credit_claims'],
            );
            $this->resolveHealthEvidenceDocuments($supplierId, $employeeId, $plans);

            $counts = $this->executePlan(
                $supplierId,
                $employeeId,
                $plans,
                $deletions,
                $userId,
            );
            $this->activityLogger->log(
                'payroll.person_statutory_evidence.saved',
                $userId,
                'payroll_employee',
                $employeeId,
                $counts + [
                    'effective_on' => $effectiveOn,
                    'frozen_through' => $frozenThrough,
                ],
                $ip,
                $userAgent,
                $supplierId,
            );

            $view = $this->editorView($supplierId, $employeeId, $effectiveOn)
                ?? throw new PayrollPersonNotFoundException();
            if ($owns) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            }

            return $view;
        } catch (\Throwable $exception) {
            if (TransactionFailure::rollbackIfAborted($pdo, $exception)) {
                throw $exception;
            }
            if ($owns) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            }
            if ($exception instanceof \PDOException
                && (string) $exception->getCode() === '23000'
            ) {
                throw new InvalidArgumentException(
                    'Zákonná evidence obsahuje záznam, který databáze odmítla'
                    . ' jako duplicitní nebo vnitřně rozporný.',
                    0,
                    $exception,
                );
            }
            throw $exception;
        }
    }

    /**
     * @param array{section:string,collection:string,kind:'interval'|'month',fields:list<string>} $spec
     * @param array<int,array<string,mixed>> $current
     * @param list<array<string,mixed>> $input
     * @return array{0:list<array<string,mixed>>,1:list<int>}
     */
    private function planCollection(
        string $key,
        array $spec,
        array $current,
        array $input,
        ?string $frozenThrough,
    ): array {
        $plan = [];
        $seen = [];
        foreach ($input as $index => $row) {
            $values = $this->inputValues($key, $spec['fields'], $row, $index);
            $note = $this->inputNote($key, $row, $index);
            $id = $this->inputId($key, $row, $index);

            if ($id === null) {
                $plan[] = $this->plannedRow(
                    null,
                    null,
                    $spec['kind'] === 'month'
                        ? ['period_start' => $this->requiredDate($key, $row, 'period_start')]
                        : [
                            'effective_from' => $this->requiredDate($key, $row, 'effective_from'),
                            'effective_to' => $this->optionalDate($key, $row, 'effective_to'),
                        ],
                    $values,
                    $note,
                    true,
                );
                continue;
            }
            $existing = $current[$id] ?? throw new InvalidArgumentException(sprintf(
                'Záznam %d v evidenci „%s“ u této osoby neexistuje.',
                $id,
                $key,
            ));
            if (isset($seen[$id])) {
                throw new InvalidArgumentException(sprintf(
                    'Záznam %d je v evidenci „%s“ poslán dvakrát.',
                    $id,
                    $key,
                ));
            }
            $seen[$id] = true;
            $this->assertVersion($key, $id, $row, $existing);

            $substantive = false;
            foreach ($spec['fields'] as $field) {
                // Otisk dokladu klient nikdy neposílá (inputValues() ho nuluje)
                // a odvozuje se až z DMS v resolveHealthEvidenceDocuments().
                // Věcnou změnu pozná porovnání ID dokladu; kdyby se porovnával
                // i otisk, každé uložení nezměněného řádku s dokladem by se
                // tvářilo jako změna a ve zmrazeném období řádek rozdělilo.
                if ($field === 'health_evidence_document_sha256') {
                    continue;
                }
                if ($this->nullableText($existing[$field] ?? null) !== $values[$field]) {
                    $substantive = true;
                    break;
                }
            }

            if ($spec['kind'] === 'month') {
                $plan[] = $this->plannedMonthUpdate(
                    $key,
                    $id,
                    $existing,
                    $row,
                    $values,
                    $note,
                    $substantive,
                    $frozenThrough,
                );
                continue;
            }
            foreach ($this->plannedIntervalUpdate(
                $key,
                $spec,
                $id,
                $existing,
                $row,
                $values,
                $note,
                $substantive,
                $frozenThrough,
            ) as $planned) {
                $plan[] = $planned;
            }
        }

        $deletions = [];
        foreach ($current as $id => $existing) {
            if (isset($seen[$id])) {
                continue;
            }
            $start = (string) ($spec['kind'] === 'month'
                ? $existing['period_start']
                : $existing['effective_from']);
            if ($frozenThrough !== null && $start <= $frozenThrough) {
                throw new InvalidArgumentException(sprintf(
                    'Záznam v evidenci „%s“ od %s spadá do období uzavřeného'
                    . ' schválenou mzdou; smazat ho nelze, jde jen ukončit.',
                    $key,
                    PayrollOpenAgreements::czechDate($start),
                ));
            }
            $deletions[] = $id;
        }

        return [$plan, $deletions];
    }

    /**
     * @param array{section:string,collection:string,kind:'interval'|'month',fields:list<string>} $spec
     * @param array<string,mixed> $existing
     * @param array<string,mixed> $row
     * @param array<string,?string> $values
     * @return list<array<string,mixed>>
     */
    private function plannedIntervalUpdate(
        string $key,
        array $spec,
        int $id,
        array $existing,
        array $row,
        array $values,
        ?string $note,
        bool $substantive,
        ?string $frozenThrough,
    ): array {
        $existingFrom = (string) $existing['effective_from'];
        $existingTo = $this->nullableText($existing['effective_to'] ?? null);
        $from = $this->requiredDate($key, $row, 'effective_from');
        $to = $this->optionalDate($key, $row, 'effective_to');
        $frozen = $frozenThrough !== null && $existingFrom <= $frozenThrough;

        if (!$frozen) {
            return [$this->plannedRow(
                $id,
                (int) $existing['row_version'],
                ['effective_from' => $from, 'effective_to' => $to],
                $values,
                $note,
                $substantive || $from !== $existingFrom || $to !== $existingTo,
            )];
        }

        if ($from !== $existingFrom) {
            throw new InvalidArgumentException(sprintf(
                'Začátek záznamu v evidenci „%s“ je uzavřený schválenou mzdou'
                . ' (do %s) a nelze ho posunout.',
                $key,
                (string) $frozenThrough,
            ));
        }
        if (!$substantive) {
            if ($to !== $existingTo && $to !== null && $to < $frozenThrough) {
                throw new InvalidArgumentException(sprintf(
                    'Záznam v evidenci „%s“ nelze ukončit uvnitř období'
                    . ' uzavřeného schválenou mzdou (do %s).',
                    $key,
                    (string) $frozenThrough,
                ));
            }

            return [$this->plannedRow(
                $id,
                (int) $existing['row_version'],
                ['effective_from' => $existingFrom, 'effective_to' => $to],
                $values,
                $note,
                $to !== $existingTo,
            )];
        }

        if ($existingTo !== null && $existingTo < $frozenThrough) {
            throw new InvalidArgumentException(sprintf(
                'Záznam v evidenci „%s“ už skončil uvnitř období uzavřeného'
                . ' schválenou mzdou; jeho obsah se měnit nesmí.',
                $key,
            ));
        }
        $next = (new DateTimeImmutable((string) $frozenThrough))
            ->modify('+1 day')
            ->format('Y-m-d');
        if ($to !== null && $to < $next) {
            throw new InvalidArgumentException(sprintf(
                'Nová verze záznamu v evidenci „%s“ musí platit nejdříve od %s.',
                $key,
                $next,
            ));
        }

        $historical = [];
        foreach ($spec['fields'] as $field) {
            $historical[$field] = $this->nullableText($existing[$field] ?? null);
        }

        return [
            $this->plannedRow(
                $id,
                (int) $existing['row_version'],
                ['effective_from' => $existingFrom, 'effective_to' => $frozenThrough],
                $historical,
                $this->nullableText($existing[self::NOTE_COLUMN] ?? null),
                true,
            ),
            $this->plannedRow(
                null,
                null,
                ['effective_from' => $next, 'effective_to' => $to],
                $values,
                $note,
                true,
            ),
        ];
    }

    /**
     * @param array<string,mixed> $existing
     * @param array<string,mixed> $row
     * @param array<string,?string> $values
     * @return array<string,mixed>
     */
    private function plannedMonthUpdate(
        string $key,
        int $id,
        array $existing,
        array $row,
        array $values,
        ?string $note,
        bool $substantive,
        ?string $frozenThrough,
    ): array {
        $existingStart = (string) $existing['period_start'];
        $start = $this->requiredDate($key, $row, 'period_start');
        $noteChanged = $note !== $this->nullableText($existing[self::NOTE_COLUMN] ?? null);
        $changed = $substantive || $noteChanged || $start !== $existingStart;
        // Měsíční evidence NENÍ interval — jednotkou je celý měsíc, takže není
        // kam odsunout novou verzi. Zmrazený měsíc proto zůstává, jak byl.
        if ($changed && $frozenThrough !== null && $existingStart <= $frozenThrough) {
            throw new InvalidArgumentException(sprintf(
                'Měsíční evidence za %s spadá do období uzavřeného schválenou'
                . ' mzdou a měnit ji nelze.',
                substr($existingStart, 0, 7),
            ));
        }

        return $this->plannedRow(
            $id,
            (int) $existing['row_version'],
            ['period_start' => $start],
            $values,
            $note,
            $changed,
        );
    }

    /**
     * @param array<string,?string> $dates
     * @param array<string,?string> $values
     * @return array<string,mixed>
     */
    private function plannedRow(
        ?int $id,
        ?int $version,
        array $dates,
        array $values,
        ?string $note,
        bool $touched,
    ): array {
        return [
            'id' => $id,
            'expected_version' => $version,
            'values' => $values,
            'note' => $note,
            'touched' => $touched,
        ] + $dates;
    }

    /**
     * Řada musí na sebe navazovat den po dni.
     *
     * Kontroluje se jen hranice, za kterou tenhle zápis odpovídá (aspoň jeden
     * z dvojice se mění). Starší díru, kterou uživatel nemůže zavřít (leží ve
     * zmrazeném období), by jinak nešlo obejít a stránka by se stala
     * nepoužitelnou právě pro data, kvůli kterým vznikla.
     *
     * Zarovnání na celé měsíce platí pro řadu zadávanou po měsících
     * (`$monthAligned`); navazování jen pro tu, která musí pokrývat čas beze
     * zbytku (`$contiguous`).
     *
     * @param list<array<string,mixed>> $plan
     */
    private function assertTimeline(
        string $key,
        array $plan,
        bool $contiguous,
        bool $monthAligned = true,
    ): void {
        $rows = $plan;
        usort(
            $rows,
            static fn (array $left, array $right): int =>
                (string) $left['effective_from'] <=> (string) $right['effective_from'],
        );
        $previous = null;
        foreach ($rows as $row) {
            $from = (string) $row['effective_from'];
            $to = $row['effective_to'] === null ? null : (string) $row['effective_to'];
            if ($row['touched'] === true && $monthAligned) {
                $this->assertMonthAligned($key, $from, $to);
            }
            if (!$contiguous) {
                continue;
            }
            if ($previous === null) {
                $previous = $row;
                continue;
            }
            if ($previous['touched'] !== true && $row['touched'] !== true) {
                $previous = $row;
                continue;
            }
            $previousTo = $previous['effective_to'] === null
                ? null
                : (string) $previous['effective_to'];
            if ($previousTo === null) {
                throw new InvalidArgumentException(sprintf(
                    'Evidence „%s“ má od %s otevřený záznam, na který nemůže'
                    . ' navazovat další; nejdřív ho ukončete.',
                    $key,
                    (string) $previous['effective_from'],
                ));
            }
            $expected = (new DateTimeImmutable($previousTo))
                ->modify('+1 day')
                ->format('Y-m-d');
            if ($from !== $expected) {
                throw new InvalidArgumentException(sprintf(
                    'Evidence „%s“ musí na sebe navazovat: po %s má následující'
                    . ' záznam začít %s, ne %s.',
                    $key,
                    PayrollOpenAgreements::czechDate($previousTo),
                    PayrollOpenAgreements::czechDate($expected),
                    PayrollOpenAgreements::czechDate($from),
                ));
            }
            $previous = $row;
        }
    }

    private function assertMonthAligned(string $key, string $from, ?string $to): void
    {
        if ($key === 'social_jurisdictions' && (substr($from, 8, 2) !== '01'
            || ($to !== null && (new DateTimeImmutable($to))->format('Y-m-t') !== $to))) {
            throw new InvalidArgumentException(
                'Změnu příslušnosti k sociálnímu pojištění uprostřed měsíce zatím nelze zpracovat. '
                . 'Neměňte skutečná data podle dokladů. Před schválením vyřešte tento měsíc s mzdovou účetní mimo automatický výpočet.',
            );
        }
        if (substr($from, 8, 2) !== '01') {
            throw new InvalidArgumentException(sprintf(
                'Evidence „%s“ se zadává po celých měsících: začátek %s musí'
                . ' být první den měsíce.',
                $key,
                PayrollOpenAgreements::czechDate($from),
            ));
        }
        if ($to === null) {
            return;
        }
        $lastDay = (new DateTimeImmutable($to))
            ->modify('last day of this month')
            ->format('Y-m-d');
        if ($to !== $lastDay) {
            throw new InvalidArgumentException(sprintf(
                'Evidence „%s“ se zadává po celých měsících: konec %s musí být'
                . ' poslední den měsíce (%s).',
                $key,
                PayrollOpenAgreements::czechDate($to),
                PayrollOpenAgreements::czechDate($lastDay),
            ));
        }
    }

    /**
     * Plánovaný stav musí projít TÝMŽ validátorem jako čtecí cesta.
     *
     * Validátor kontroluje řádek vždy jen k jednomu datu, takže se volá ke
     * každému začátku účinnosti — každý plánovaný řádek tak projde svou
     * typovou kontrolou aspoň jednou. Kolekce, do kterých editor nepíše, jdou
     * do kontroly prázdné: jinak by rozbitý řádek jiné agendy (třeba nároku na
     * dítě) blokoval opravu prohlášení k dani. Základy u jiného zaměstnavatele,
     * na které se měsíční evidence odkazuje, jsou editovatelná sekce, takže
     * jdou do kontroly v PLÁNOVANÉ podobě. Volba plátce doplatku tak může
     * ukazovat na základ zapsaný týmž uložením.
     *
     * @param array<string,list<array<string,mixed>>> $plans
     */
    private function assertPlannedEvidenceIsValid(
        int $employeeId,
        array $plans,
        string $effectiveOn,
    ): void {
        $raw = [
            'health' => [
                'coverages' => [],
                'minimum_reductions' => [],
                'month_evidence' => [],
                'other_employer_bases' => [],
            ],
            'income_tax' => [
                'declarations' => [],
                'residences' => [],
                'credit_claims' => [],
                'child_claims' => [],
            ],
            'social' => ['jurisdictions' => [], 'discount_claims' => []],
        ];

        $dates = [$effectiveOn => true];
        $planned = self::PLANNED_ID_BASE;
            foreach (self::EDITABLE as $key => $spec) {
            foreach ($plans[$key] as $row) {
                $candidate = $row['values'];
                if ($spec['kind'] === 'month') {
                    $candidate['period_start'] = $row['period_start'];
                    $dates[(string) $row['period_start']] = true;
                } else {
                    $candidate['effective_from'] = $row['effective_from'];
                    $candidate['effective_to'] = $row['effective_to'];
                    $dates[(string) $row['effective_from']] = true;
                }
                $candidate['id'] = $row['id'] ?? ++$planned;
                $candidate['row_version'] = $row['expected_version'] ?? 1;
                $raw[$spec['section']][$spec['collection']][] = $candidate;
            }
        }

        $pension = $raw['pension'] ?? [];
        unset($raw['pension']);
        foreach (array_keys($dates) as $date) {
            $this->validator->normalize($employeeId, (string) $date, $raw);
        }
        // Důchodové řady nejsou časový snímek k datu: platí jako celek, a tak
        // se ověří jednou a týmž pravidlem, kterým je čtou ELDP i JMHZ.
        PayrollPensionStatus::normalize($pension['age'] ?? [], $pension['pensions'] ?? []);
    }

    /**
     * DMS vazba není klientský údaj: klient smí vybrat jen ID aktivního
     * firemního dokumentu, jeho otisk se vždy přečte pod zámkem ze serveru.
     * Tím nejde připojit doklad cizí firmy ani podstrčit jiný hash.
     *
     * Staré textové reference zůstávají metadaty. Nový řádek, který textovou
     * referenci uvádí, ale musí mít i skutečný DMS důkaz.
     *
     * @param array<string,list<array<string,mixed>>> $plans
     */
    private function resolveHealthEvidenceDocuments(int $supplierId, int $employeeId, array &$plans): void
    {
        foreach ($plans['health_coverages'] as &$row) {
            $values = &$row['values'];
            $documentId = $this->positiveDocumentId(
                $values['health_evidence_document_id'] ?? null,
            );
            $existingDocument = $row['id'] === null
                ? null
                : $this->existingHealthEvidenceDocument($supplierId, $employeeId, (int) $row['id']);

            if ($existingDocument !== null && $documentId === null) {
                $values['health_evidence_document_id'] = (string) $existingDocument['id'];
                $values['health_evidence_document_sha256'] = $existingDocument['sha256'];
                continue;
            }
            /*
             * Připojený doklad JDE vyměnit.
             *
             * Býval neměnný „po připojení" (a stejně to hlídal i trigger,
             * migrace 1602). Kdo připojil špatný sken, neměl jak ho opravit:
             * řádek se nedal změnit a smazat ho lze jen mimo období uzavřené
             * schválenou mzdou. Věcná ochrana je jinde a beze změny — řádek
             * ve zmrazeném období se nepřepisuje, ale uzavírá a nová verze
             * vzniká jako další řádek (viz plannedIntervalUpdate()). Doklad
             * se pořád ověřuje: musí to být aktivní dokument této firmy
             * a otisk se čte ze serveru, ne z požadavku.
             */
            if ($documentId === null) {
                if ($row['id'] === null
                    && $values['insurer_evidence_reference'] !== null
                ) {
                    throw new InvalidArgumentException(
                        'Nový důkaz zdravotního pojištění musí obsahovat dokument z úložiště.',
                    );
                }
                $values['health_evidence_document_id'] = null;
                $values['health_evidence_document_sha256'] = null;
                continue;
            }

            $document = $this->db->pdo()->prepare(
                'SELECT id, sha256
                   FROM documents
                  WHERE supplier_id = ? AND id = ? AND deleted_at IS NULL
                  FOR UPDATE',
            );
            $document->execute([$supplierId, $documentId]);
            $reference = $document->fetch(PDO::FETCH_ASSOC);
            if ($reference === false || !is_string($reference['sha256'] ?? null)) {
                throw new InvalidArgumentException(
                    'Důkaz zdravotního pojištění musí být aktivní dokument této firmy.',
                );
            }
            $values['health_evidence_document_id'] = (string) $documentId;
            $values['health_evidence_document_sha256'] = $reference['sha256'];
        }
        unset($row, $values);
    }

    private function positiveDocumentId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($id)) {
            throw new InvalidArgumentException('ID důkazu zdravotního pojištění musí být kladné celé číslo.');
        }
        return $id;
    }

    /** @return array{id:int,sha256:string}|null */
    private function existingHealthEvidenceDocument(
        int $supplierId,
        int $employeeId,
        int $coverageId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT health_evidence_document_id, health_evidence_document_sha256
               FROM payroll_person_health_coverage_history
              WHERE supplier_id = ? AND employee_id = ? AND id = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $employeeId, $coverageId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row['health_evidence_document_id'] === null
            || !is_string($row['health_evidence_document_sha256'] ?? null)
        ) {
            return null;
        }

        return [
            'id' => (int) $row['health_evidence_document_id'],
            'sha256' => $row['health_evidence_document_sha256'],
        ];
    }

    /**
     * @param array<string,list<array<string,mixed>>> $plans
     * @param array<string,list<int>> $deletions
     * @return array{inserted:int,updated:int,deleted:int}
     */
    private function executePlan(
        int $supplierId,
        int $employeeId,
        array $plans,
        array $deletions,
        ?int $userId,
    ): array {
        $counts = ['inserted' => 0, 'updated' => 0, 'deleted' => 0];
            foreach (self::EDITABLE as $key => $spec) {
            $table = self::collectionOf($spec)['table'];
            $dateColumns = $spec['kind'] === 'month'
                ? ['period_start']
                : ['effective_from', 'effective_to'];

            // Nejdřív mazání: uvolní unikátní klíč (firma, osoba, začátek), na
            // který se může trefit řádek posunutý v témže uložení.
            foreach ($deletions[$key] as $id) {
                $delete = $this->db->pdo()->prepare(sprintf(
                    'DELETE FROM %s WHERE supplier_id = ? AND employee_id = ? AND id = ?',
                    $table,
                ));
                $delete->execute([$supplierId, $employeeId, $id]);
                $counts['deleted'] += $delete->rowCount();
            }

            foreach ($plans[$key] as $row) {
                $columns = [...$spec['fields'], ...$dateColumns, self::NOTE_COLUMN];
                $values = [];
                foreach ($spec['fields'] as $field) {
                    $values[] = $row['values'][$field];
                }
                foreach ($dateColumns as $column) {
                    $values[] = $row[$column];
                }
                $values[] = $row['note'];

                if ($row['id'] === null) {
                    $insert = $this->db->pdo()->prepare(sprintf(
                        'INSERT INTO %s (supplier_id, employee_id, %s, created_by, updated_by)
                         VALUES (?, ?, %s, ?, ?)',
                        $table,
                        implode(', ', $columns),
                        implode(', ', array_fill(0, count($columns), '?')),
                    ));
                    $insert->execute([$supplierId, $employeeId, ...$values, $userId, $userId]);
                    $counts['inserted']++;
                    continue;
                }
                if ($row['touched'] !== true) {
                    continue;
                }
                $update = $this->db->pdo()->prepare(sprintf(
                    'UPDATE %s SET %s, updated_by = ?, row_version = row_version + 1
                      WHERE supplier_id = ? AND employee_id = ? AND id = ?
                        AND row_version = ?',
                    $table,
                    implode(' = ?, ', $columns) . ' = ?',
                ));
                $update->execute([
                    ...$values,
                    $userId,
                    $supplierId,
                    $employeeId,
                    $row['id'],
                    $row['expected_version'],
                ]);
                if ($update->rowCount() !== 1) {
                    throw new PayrollPersonStatutoryEvidenceConflictException(
                        $key,
                        (int) $row['id'],
                        $this->currentVersion($table, $supplierId, $employeeId, (int) $row['id']),
                    );
                }
                $counts['updated']++;
            }
        }

        return $counts;
    }

    /**
     * Blokátory k datu snímku pojmenované STEJNĚ jako v assembleru mzdového
     * běhu — jinak by stránka tvrdila něco jiného než chyba u výpočtu.
     *
     * Záměrně jen PODMNOŽINA toho, co hlásí PayrollRunStatutoryInputAssembler:
     * editor odpovídá na „chybí nebo je neověřená evidence, kterou tu jde
     * doplnit". Assembler navíc posuzuje věci, které z evidence samotné poznat
     * nejdou (roční součty, vztahy, mzdové složky, rozpor A1 s příslušností),
     * a čte je ze zmrazeného snímku běhu, ne z živých tabulek — sloučit obojí do
     * jedné metody by editor svázalo se snímkem běhu. Kontrakt drží dvě věci:
     * stejné kódy, a to, že assembler hlásí u osoby VŠECHNY chybějící položky
     * naráz (i slevu důchodce vedle chybějící příslušnosti), takže účetní na
     * obou místech vidí týž seznam.
     *
     * @param array<string,mixed>|null $snapshot snímek k datu; null = rozporný
     * @return list<string>
     */
    private function blockers(?array $snapshot, string $effectiveOn): array
    {
        if ($snapshot === null) {
            return ['statutory_evidence_snapshot_missing_or_mismatched'];
        }

        $blockers = [];
        $declaration = $snapshot['income_tax']['declaration'] ?? null;
        if (!is_array($declaration)) {
            $blockers[] = 'tax_declaration_evidence_missing';
        } elseif (($declaration['status'] ?? null) === 'unverified') {
            $blockers[] = 'tax_declaration_evidence_unverified';
        }
        $residence = $snapshot['income_tax']['residence'] ?? null;
        if (!is_array($residence)) {
            $blockers[] = 'tax_residence_evidence_missing';
        } elseif (($residence['residence'] ?? null) === 'unverified') {
            $blockers[] = 'tax_residence_evidence_unverified';
        }
        $jurisdiction = $snapshot['social']['jurisdiction'] ?? null;
        if (!is_array($jurisdiction)) {
            $blockers[] = 'social_jurisdiction_evidence_missing';
        } elseif (($jurisdiction['jurisdiction'] ?? null) === 'unverified') {
            $blockers[] = 'social_jurisdiction_evidence_unverified';
        } elseif (($jurisdiction['jurisdiction'] ?? null) === 'foreign_regime_verified'
            && ($jurisdiction['a1_status'] ?? null) === 'verified'
        ) {
            $monthEnd = (new \DateTimeImmutable($effectiveOn))->modify('last day of this month')->format('Y-m-d');
            if (!\MyInvoice\Service\Payroll\SocialInsurance\SocialA1Coverage::coversMonth($jurisdiction, $monthEnd)) {
                $blockers[] = 'social_a1_expired';
            }
        }
        // Chybějící záznam slevy pracujícího důchodce = sleva neuplatněná,
        // stejně jako v PayrollRunStatutoryInputAssembler::socialPerson().
        $discount = $snapshot['social']['working_pensioner_discount'] ?? null;
        if (is_array($discount) && ($discount['status'] ?? null) === 'unverified') {
            $blockers[] = 'working_pensioner_discount_evidence_unverified';
        }
        $coverage = $snapshot['health']['coverage'] ?? null;
        if (!is_array($coverage)) {
            $blockers[] = 'health_coverage_evidence_missing';
        } else {
            if (($coverage['jurisdiction'] ?? null) === 'unverified') {
                $blockers[] = 'health_jurisdiction_evidence_unverified';
            }
            if (($coverage['insurer_status'] ?? null) === 'unverified') {
                $blockers[] = 'health_insurer_evidence_unverified';
            }
        }
        foreach ($snapshot['health']['minimum_reductions'] ?? [] as $reduction) {
            if (is_array($reduction) && ($reduction['reason'] ?? null) === 'unverified') {
                $blockers[] = 'health_minimum_reduction_unverified';
                break;
            }
        }

        return $blockers;
    }

    /**
     * Mzdové běhy, které drží hranici zmrazení.
     *
     * Hranice je MAXIMUM `period_start` schválených běhů zaokrouhlené na konec
     * měsíce ({@see PayrollApprovedPeriodFreeze}), takže ji drží běhy právě
     * z toho měsíce — a je-li jich víc (běh na účtárnu), drží ji všechny.
     * Otevřít jeden z nich hranici neposune, proto se vrací celý seznam.
     *
     * `command` je příkaz, kterým se běh otevře k opravě. Bere se z workflow,
     * ne z vlastního seznamu stavů: druhá kopie pravidla by nabízela tlačítko,
     * které server odmítne.
     *
     * @return list<array{id:int,row_version:int,status:string,period_start:string,command:?string}>
     */
    private function frozenRuns(int $supplierId, ?string $frozenThrough): array
    {
        if ($frozenThrough === null) {
            return [];
        }
        $monthStart = substr($frozenThrough, 0, 8) . '01';
        $rows = $this->rows(
            "SELECT DISTINCT run.id, run.row_version, run.status, run.period_start
               FROM payroll_run_revisions revision
               JOIN payroll_runs run
                 ON run.supplier_id = revision.supplier_id
                AND run.id = revision.run_id
              WHERE revision.supplier_id = ?
                AND revision.status = 'approved'
                AND run.status NOT IN ('correction_pending', 'reopened')
                AND run.period_start BETWEEN ? AND ?
              ORDER BY run.id",
            [$supplierId, $monthStart, $frozenThrough],
        );

        $runs = [];
        foreach ($rows as $row) {
            $status = PayrollRunStatus::tryFrom((string) $row['status']);
            $command = null;
            if ($status !== null) {
                foreach ($this->workflow->availableCommands($status) as $available) {
                    if ($available === PayrollRunCommand::REQUEST_CORRECTION
                        || $available === PayrollRunCommand::REOPEN
                    ) {
                        $command = $available->value;
                        break;
                    }
                }
            }
            $runs[] = [
                'id' => (int) $row['id'],
                'row_version' => (int) $row['row_version'],
                'status' => (string) $row['status'],
                'period_start' => (string) $row['period_start'],
                'command' => $command,
            ];
        }

        return $runs;
    }

    /** @return list<array<string,mixed>> */
    private function editorRows(int $supplierId, int $employeeId, string $key): array
    {
        $collection = self::collectionOf(self::EDITABLE[$key]);

        return $this->rows(
            sprintf(
                'SELECT %s, %s FROM %s WHERE supplier_id = ? AND employee_id = ?
                  ORDER BY %s',
                $collection['columns'],
                self::NOTE_COLUMN,
                $collection['table'],
                $collection['order'],
            ),
            [$supplierId, $employeeId],
        );
    }

    /**
     * @param array<string,mixed> $payload
     * @return list<array<string,mixed>>
     */
    private function inputRows(array $payload, string $key): array
    {
        $sections = $payload['sections'] ?? null;
        if (!is_array($sections)) {
            throw new InvalidArgumentException('Tělo požadavku musí mít objekt „sections“.');
        }
        $value = $sections[$key] ?? null;
        if ($value === null) {
            throw new InvalidArgumentException("Kolekce „{$key}“ v těle požadavku chybí.");
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException("Kolekce „{$key}“ musí být seznam.");
        }
        $rows = [];
        foreach ($value as $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new InvalidArgumentException("Kolekce „{$key}“ obsahuje neplatný záznam.");
            }
            $normalized = [];
            foreach ($row as $field => $item) {
                if (is_string($field)) {
                    $normalized[$field] = $item;
                }
            }
            $rows[] = $normalized;
        }

        return $rows;
    }

    /**
     * @param list<string> $fields
     * @param array<string,mixed> $row
     * @return array<string,?string>
     */
    private function inputValues(string $key, array $fields, array $row, int $index): array
    {
        $values = [];
        foreach ($fields as $field) {
            if ($field === 'health_evidence_document_sha256') {
                // Otisk se nikdy nebere z HTTP; resolveHealthEvidenceDocuments()
                // ho odvodí z uzamčeného DMS řádku.
                $values[$field] = null;
                continue;
            }
            if ($field === 'health_evidence_document_id') {
                $values[$field] = $this->nullableText($row[$field] ?? null);
                continue;
            }
            $value = $row[$field] ?? null;
            // Celé číslo (vyměřovací základ v haléřích) přichází z editoru
            // i od serverových volajících, kteří posílají zpět řádky editorView.
            if (is_int($value)) {
                $value = (string) $value;
            }
            if ($value !== null && !is_string($value)) {
                throw new InvalidArgumentException(sprintf(
                    'Pole „%s“ v %d. záznamu evidence „%s“ musí být text nebo null.',
                    $field,
                    $index + 1,
                    $key,
                ));
            }
            $values[$field] = $this->nullableText($value);
        }

        return $values;
    }

    /** @param array<string,mixed> $row */
    private function inputNote(string $key, array $row, int $index): ?string
    {
        $value = $row[self::NOTE_COLUMN] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new InvalidArgumentException(sprintf(
                'Poznámka v %d. záznamu evidence „%s“ musí být text.',
                $index + 1,
                $key,
            ));
        }
        $note = $this->nullableText($value);
        if ($note !== null && mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'Poznámka v %d. záznamu evidence „%s“ je delší než %d znaků.',
                $index + 1,
                $key,
                self::NOTE_MAX_LENGTH,
            ));
        }

        return $note;
    }

    /** @param array<string,mixed> $row */
    private function inputId(string $key, array $row, int $index): ?int
    {
        $value = $row['id'] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($id)) {
            throw new InvalidArgumentException(sprintf(
                'ID v %d. záznamu evidence „%s“ musí být kladné celé číslo.',
                $index + 1,
                $key,
            ));
        }

        return $id;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $existing
     */
    private function assertVersion(string $key, int $id, array $row, array $existing): void
    {
        $version = filter_var(
            $row['row_version'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );
        if (!is_int($version)) {
            throw new InvalidArgumentException(sprintf(
                'Záznam %d v evidenci „%s“ musí nést row_version.',
                $id,
                $key,
            ));
        }
        if ($version !== (int) $existing['row_version']) {
            throw new PayrollPersonStatutoryEvidenceConflictException(
                $key,
                $id,
                (int) $existing['row_version'],
            );
        }
    }

    /** @param array<string,mixed> $row */
    private function requiredDate(string $key, array $row, string $field): string
    {
        $value = $this->nullableText($row[$field] ?? null);
        if ($value === null || !$this->isDate($value)) {
            throw new InvalidArgumentException(sprintf(
                'Pole „%s“ v evidenci „%s“ musí být datum ve tvaru RRRR-MM-DD.',
                $field,
                $key,
            ));
        }

        return $value;
    }

    /** @param array<string,mixed> $row */
    private function optionalDate(string $key, array $row, string $field): ?string
    {
        $value = $this->nullableText($row[$field] ?? null);
        if ($value === null) {
            return null;
        }
        if (!$this->isDate($value)) {
            throw new InvalidArgumentException(sprintf(
                'Pole „%s“ v evidenci „%s“ musí být datum ve tvaru RRRR-MM-DD.',
                $field,
                $key,
            ));
        }

        return $value;
    }

    private function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function nullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim(is_string($value) ? $value : (string) $value);

        return $text === '' ? null : $text;
    }

    private function currentVersion(
        string $table,
        int $supplierId,
        int $employeeId,
        int $id,
    ): int {
        $statement = $this->db->pdo()->prepare(sprintf(
            'SELECT row_version FROM %s WHERE supplier_id = ? AND employee_id = ? AND id = ?',
            $table,
        ));
        $statement->execute([$supplierId, $employeeId, $id]);

        return (int) $statement->fetchColumn();
    }

    /**
     * Věková hranice slevy na studenta (§ 35bc odst. 2 ZDP) podle data narození.
     *
     * Validátor evidence vidí jen řádek, ne osobu, a datum narození do snímku
     * mzdového běhu nepatří. Kontrola proto stojí na zápisové cestě: interval
     * nároku je interval PODMÍNEK ({@see \MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementClaimMonths}),
     * takže když se sem nedostane měsíc po dovršení věku, nedostane se ani do
     * měsíčního výpočtu, ani do ročního zúčtování. Podmínky drží
     * {@see StudentTaxCredit}.
     *
     * @param list<array<string,mixed>> $plan
     */
    private function assertStudentCreditAgeLimits(int $supplierId, int $employeeId, array $plan): void
    {
        $birthDate = false;
        foreach ($plan as $row) {
            $kind = TaxCreditKind::tryFrom((string) ($row['values']['credit_kind'] ?? ''));
            if ($row['touched'] !== true || $kind === null || !StudentTaxCredit::isStudent($kind)) {
                continue;
            }
            if ($birthDate === false) {
                $birthDate = $this->birthDate($supplierId, $employeeId);
            }
            $problem = StudentTaxCredit::intervalProblem(
                $kind,
                (string) $row['effective_from'],
                $row['effective_to'] === null ? null : (string) $row['effective_to'],
                $birthDate,
            );
            if ($problem !== null) {
                throw new InvalidArgumentException($problem);
            }
        }
    }

    /**
     * Datum narození z poslední identity osoby, jinak z karty zaměstnance
     * (tam je jen jako náhrada chybějícího rodného čísla).
     */
    private function birthDate(int $supplierId, int $employeeId): ?string
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT COALESCE(
                        (SELECT identity.birth_date
                           FROM payroll_person_identity_history identity
                          WHERE identity.supplier_id = employee.supplier_id
                            AND identity.employee_id = employee.id
                            AND identity.birth_date IS NOT NULL
                          ORDER BY identity.effective_from DESC, identity.id DESC
                          LIMIT 1),
                        employee.birth_date
                    )
               FROM payroll_employees employee
              WHERE employee.supplier_id = ? AND employee.id = ?'
        );
        $statement->execute([$supplierId, $employeeId]);
        $value = $statement->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Den dosažení důchodového věku, který z data narození a pohlaví plyne
     * jednoznačně ({@see PayrollPensionAgeTable}); jinak `null`.
     */
    private function pensionAgeSuggestion(int $supplierId, int $employeeId): ?string
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT birth_date, sex FROM payroll_person_identity_history
              WHERE supplier_id = ? AND employee_id = ? AND birth_date IS NOT NULL
              ORDER BY effective_from DESC, id DESC
              LIMIT 1'
        );
        $statement->execute([$supplierId, $employeeId]);
        $identity = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($identity)) {
            return null;
        }

        return PayrollPensionAgeTable::suggest(
            (string) $identity['birth_date'],
            $identity['sex'] === null ? null : (string) $identity['sex'],
        );
    }

    /**
     * Skutečné dny nástupu vztahů osob u plátce (bez nenastoupených), vstup
     * pro lhůtu 30 dnů po nástupu ({@see TaxDeclarationEffectiveMonth}).
     *
     * @param list<int> $employeeIds
     * @return array<int,list<string>> klíčováno ID osoby
     */
    public function employmentStarts(int $supplierId, array $employeeIds): array
    {
        $starts = [];
        foreach (array_chunk($employeeIds, self::CHUNK_SIZE) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($this->rows(
                "SELECT employee_id, COALESCE(actual_start_date, start_date) AS started_on
                   FROM payroll_employments
                  WHERE supplier_id = ? AND employee_id IN ({$in})
                    AND status <> 'no_show'
                    AND COALESCE(actual_start_date, start_date) IS NOT NULL",
                [$supplierId, ...$chunk],
            ) as $row) {
                $starts[(int) $row['employee_id']][] = (string) $row['started_on'];
            }
        }

        return $starts;
    }

    /**
     * První měsíc prohlášení poplatníka podepsaného k danému dni (§ 38k ZDP)
     * pro formulář zákonné evidence: nástupy osoby a hranici schválené mzdy
     * dodá evidence, pravidlo drží {@see TaxDeclarationEffectiveMonth}.
     *
     * @return array{
     *     signed_on:string,tax_year:int,legal_from:string,basis:string,entry:?string,
     *     open_from:string,frozen:bool,frozen_through:?string
     * }|null null = osoba firmě nepatří
     */
    public function taxDeclarationStart(int $supplierId, int $employeeId, string $signedOn): ?array
    {
        if (!$this->employeeExists($supplierId, $employeeId)) {
            return null;
        }
        $frozenThrough = $this->freeze->frozenThrough($supplierId);

        return ['signed_on' => $signedOn]
            + TaxDeclarationEffectiveMonth::forSignature(
                $signedOn,
                $this->employmentStarts($supplierId, [$employeeId])[$employeeId] ?? [],
                $frozenThrough,
            )
            + ['frozen_through' => $frozenThrough];
    }

    /**
     * Rozpor podepsaných vět prohlášení se zákonným prvním měsícem
     * (§ 38k ZDP). Jen upozornění pro editor: větu uloží účetní, jak ji
     * zadala, protože může mít doklad, který server nezná.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array{id:int,legal_from:?string,basis:string,warning:string}>
     */
    private function taxDeclarationChecks(int $supplierId, int $employeeId, array $rows): array
    {
        $signed = array_filter(
            $rows,
            static fn (array $row): bool => ($row['status'] ?? null) === 'signed'
                && is_string($row['signed_on'] ?? null)
                && $row['signed_on'] !== '',
        );
        if ($signed === []) {
            return [];
        }
        $starts = $this->employmentStarts($supplierId, [$employeeId])[$employeeId] ?? [];
        $checks = [];
        foreach ($signed as $row) {
            $check = TaxDeclarationEffectiveMonth::check(
                (string) $row['effective_from'],
                (string) $row['signed_on'],
                $starts,
            );
            if ($check['warning'] !== null) {
                $checks[] = ['id' => (int) $row['id']] + $check;
            }
        }

        return $checks;
    }

    private function employeeExists(int $supplierId, int $employeeId): bool
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT 1 FROM payroll_employees WHERE supplier_id = ? AND id = ?'
        );
        $statement->execute([$supplierId, $employeeId]);

        return $statement->fetchColumn() !== false;
    }

    private function lockEmployee(int $supplierId, int $employeeId): void
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT id FROM payroll_employees
              WHERE supplier_id = ? AND id = ?
              FOR UPDATE'
        );
        $statement->execute([$supplierId, $employeeId]);
        if ($statement->fetchColumn() === false) {
            throw new PayrollPersonNotFoundException();
        }
    }

    /**
     * @param list<int> $employeeIds
     * @return list<int> podmnožina patřící firmě, v pořadí vstupu
     */
    private function existingEmployeeIds(int $supplierId, array $employeeIds): array
    {
        $unique = array_values(array_unique($employeeIds));
        if ($unique === []) {
            return [];
        }
        $found = [];
        foreach (array_chunk($unique, self::CHUNK_SIZE) as $chunk) {
            $stmt = $this->db->pdo()->prepare(sprintf(
                'SELECT id FROM payroll_employees
                  WHERE supplier_id = ? AND id IN (%s)',
                implode(', ', array_fill(0, count($chunk), '?')),
            ));
            $stmt->execute([$supplierId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $found[(int) $row['id']] = true;
            }
        }

        return array_values(array_filter(
            $unique,
            static fn (int $id): bool => isset($found[$id]),
        ));
    }

    /**
     * @param array{table:string, columns:string, order:string} $collection
     * @param list<int> $employeeIds
     * @return array<int,list<array<string,mixed>>>
     */
    private function groupedRows(
        array $collection,
        int $supplierId,
        array $employeeIds,
    ): array {
        $grouped = [];
        foreach (array_chunk($employeeIds, self::CHUNK_SIZE) as $chunk) {
            $rows = $this->rows(
                sprintf(
                    'SELECT %s, employee_id AS %s FROM %s
                      WHERE supplier_id = ? AND employee_id IN (%s)
                      ORDER BY %s',
                    $collection['columns'],
                    self::GROUP_KEY,
                    $collection['table'],
                    implode(', ', array_fill(0, count($chunk), '?')),
                    $collection['order'],
                ),
                [$supplierId, ...$chunk],
            );
            foreach ($rows as $row) {
                $key = (int) $row[self::GROUP_KEY];
                unset($row[self::GROUP_KEY]);
                $grouped[$key][] = $row;
            }
        }

        return $grouped;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string,mixed>>
     */
    private function rows(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fetched) {
            if (!is_array($fetched)) {
                throw new UnexpectedValueException(
                    'Databáze vrátila neplatný řádek zákonné evidence osoby.',
                );
            }
            $row = [];
            foreach ($fetched as $key => $value) {
                if (!is_string($key)
                    || (!is_string($value) && !is_int($value)
                        && !is_bool($value) && $value !== null)
                ) {
                    throw new UnexpectedValueException(
                        'Databáze vrátila neplatnou hodnotu zákonné evidence osoby.',
                    );
                }
                $row[$key] = $value;
            }
            $result[] = $row;
        }

        return $result;
    }
}
