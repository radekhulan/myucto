<?php

declare(strict_types=1);

namespace MyInvoice\Service\Report;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Repository\VatCoefficientRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Invoice\MultiPurposeVoucher;
use MyInvoice\Service\Stock\StockAccountingMethod;
use MyInvoice\Service\Tax\BadDebt\Section46Service;
use MyInvoice\Service\Tax\BadDebt\Section74bService;

/**
 * Builder XML pro DPH přiznání (DPHDP3) — EPO portál MFČR.
 *
 * Verze EPO: 03.01 (platná 2025-2026).
 *
 * ⚠️ Vygenerované XML je POUZE POMŮCKA. Před odesláním vždy ověřit s účetní
 *    nebo daňovým poradcem. Aplikace nezaručuje regulatorní správnost.
 *
 * Schema: https://adisspr.mfcr.cz/dpr/adis/idpr_pub/dpr_info/schemas.faces
 */
final class DphPriznaniBuilder
{
    public function __construct(
        private readonly Connection $db,
        private readonly VatClassificationMapper $mapper,
        private readonly VatLedgerService $ledger,
        private readonly VatCoefficientRepository $coefficients,
        private readonly TaxSubmissionRepository $submissions,
        private readonly TaxConstantsRepository $constants,
        private readonly Section74bService $section74b,
        private readonly Section46Service $section46,
        private readonly VatDeductionAdjustmentService $deductionAdjustments,
        private readonly \MyInvoice\Service\Accounting\AssetSale\AssetSaleVatAdjustmentService $assetSaleAdjustments,
        private readonly Section79Service $section79,
        private readonly \MyInvoice\Service\Tax\Vat\Section43Service $section43,
        // Společná pravidla pro volbu typu podání (lhůta, základna opravy, perioda) —
        // tatáž brána, jakou používá kontrolní hlášení. Dřív si na ně každé tvrzení
        // odpovídalo po svém a přiznání jich půlku nekontrolovalo vůbec.
        private readonly SubmissionVariantGuard $variantGuard,
    ) {}

    /**
     * Mapa UI variant → EPO `dapdph_forma`. B=řádné, O=opravné (§138, PŘED lhůtou —
     * plný restatement), D=dodatečné (§141, PO lhůtě — pouze rozdíly), E=dodatečné/opravné.
     * O je full jako B; D/E se počítají jako DELTA proti poslední známé dani.
     */
    private const VARIANT_FORMA = [
        'radne'              => 'B',
        'opravne'            => 'O',
        'dodatecne'          => 'D',
        'dodatecne_opravne'  => 'E',
    ];

    /**
     * Řádek přiznání → věta a atributy základu a daně v XML DPHDP3. Zdroj pravdy pro
     * sestavení XML i pro tisk podaného přiznání ({@see TaxSubmissionPrintout}).
     *
     * @var array<string,array{veta:int,base:string,vat:?string,info_vat?:string}>
     */
    public const LINE_MAP = [
        // Veta1 (výstup)
        '1'  => ['veta' => 1, 'base' => 'obrat23',    'vat' => 'dan23'],
        '2'  => ['veta' => 1, 'base' => 'obrat5',     'vat' => 'dan5'],
        '3'  => ['veta' => 1, 'base' => 'p_zb23',     'vat' => 'dan_pzb23'],
        '4'  => ['veta' => 1, 'base' => 'p_zb5',      'vat' => 'dan_pzb5'],
        '5'  => ['veta' => 1, 'base' => 'p_sl23_e',   'vat' => 'dan_psl23_e'],
        '6'  => ['veta' => 1, 'base' => 'p_sl5_e',    'vat' => 'dan_psl5_e'],
        '7'  => ['veta' => 1, 'base' => 'dov_zb23',   'vat' => 'dan_dzb23'],
        '8'  => ['veta' => 1, 'base' => 'dov_zb5',    'vat' => 'dan_dzb5'],
        '10' => ['veta' => 1, 'base' => 'rez_pren23', 'vat' => 'dan_rpren23'],
        '11' => ['veta' => 1, 'base' => 'rez_pren5',  'vat' => 'dan_rpren5'],
        '12' => ['veta' => 1, 'base' => 'p_sl23_z',   'vat' => 'dan_psl23_z'],
        '13' => ['veta' => 1, 'base' => 'p_sl5_z',    'vat' => 'dan_psl5_z'],
        // Veta2 (oddíl C — ostatní plnění s nárokem na odpočet; jen základ, bez daně):
        //   ř.20 dodání zboží do JČS · ř.21 služby do JČS (§9/1) · ř.22 vývoz (§66)
        //   ř.23 dodání nového dopr. prostředku neregistrované osobě
        //   ř.24 vybraná plnění (§ 110b odst. 2) — plnění v režimu OSS (VatLedgerService::
        //        ossSelectedSupplyRows) i ručně klasifikovaná 24z
        //   ř.25 RC dodavatel (§92a) · ř.26 ostatní plnění s nárokem na odpočet
        '20' => ['veta' => 2, 'base' => 'dod_zb',      'vat' => null],
        '21' => ['veta' => 2, 'base' => 'pln_sluzby',  'vat' => null],
        '22' => ['veta' => 2, 'base' => 'pln_vyvoz',   'vat' => null],
        '23' => ['veta' => 2, 'base' => 'dod_dop_nrg', 'vat' => null],
        '24' => ['veta' => 2, 'base' => 'pln_zaslani', 'vat' => null],
        '25' => ['veta' => 2, 'base' => 'pln_rez_pren','vat' => null],
        '26' => ['veta' => 2, 'base' => 'pln_ost',     'vat' => null],
        // Veta3 (oddíl C — doplňující údaje; jen základ, bez daně):
        //   ř.30 pořízení zboží prostřední osobou · ř.31 dodání zboží prostřední osobou
        //   (třístranný obchod § 17). Hodnota z ř.31 jde do souhrnného hlášení s kódem 2.
        '30' => ['veta' => 3, 'base' => 'tri_pozb',   'vat' => null],
        '31' => ['veta' => 3, 'base' => 'tri_dozb',   'vat' => null],
        // ř.33 opr_verit (§46, věřitel) — INFORMATIVNÍ oprava výše daně u nedobytné
        // pohledávky: oprava KLADNĚ, obnova po úhradě (§46e) ZÁPORNĚ (anotace XSD).
        // Nese jen DPH (base slot), vat=null → mimo rekapitulaci ř.62/63; skutečný
        // daňový efekt je na ř.1/2, kam ho míří correctionEntries().
        '33' => ['veta' => 3, 'base' => 'opr_verit',  'vat' => null],
        // ř.34 opr_dluz (§74b, dlužník) — INFORMATIVNÍ oprava odpočtu daně: snížení
        // (odst. 1/3) KLADNĚ, obnova (odst. 2/4) ZÁPORNĚ. Nese jen DPH (base slot),
        // vat=null → do rekapitulace ř.62/63 NEvstupuje (skutečný efekt je na ř.40/41).
        '34' => ['veta' => 3, 'base' => 'opr_dluz',   'vat' => null],
        // Veta5 (oddíl B — krácení nároku na odpočet §76):
        //   ř.50 plnosv_kf = plnění osvobozená od daně bez nároku na odpočet (§51),
        //   sloupec „S nárokem na odpočet" vstupující do koeficientu §76. Jen základ,
        //   bez daně (osvobozené plnění daň nenese). Plný koeficient (koef_p20_*,
        //   ř.52/53) se needituje — mimo rozsah, řeší účetní.
        '50' => ['veta' => 5, 'base' => 'plnosv_kf',  'vat' => null],
        // ř.51 — plnění s nárokem na odpočet vyloučená z koeficientu (§ 76/4),
        // typicky prodej dlouhodobého majetku. Jde o doplňující údaj: stejné plnění
        // zůstává současně na primárním ř.1/2 přes secondary mapping klasifikace.
        '51' => ['veta' => 5, 'base' => 'pln_nkf',    'vat' => null],
        '51b' => ['veta' => 5, 'base' => 'plnosv_nkf', 'vat' => null],
        // Veta4 (odpočet)
        '40' => ['veta' => 4, 'base' => 'pln23',      'vat' => 'odp_tuz23_nar'],
        '41' => ['veta' => 4, 'base' => 'pln5',       'vat' => 'odp_tuz5_nar'],
        '42' => ['veta' => 4, 'base' => 'dov_cu',     'vat' => 'odp_cu_nar'],
        '43' => ['veta' => 4, 'base' => 'nar_zdp23',  'vat' => 'od_zdp23'],
        '44' => ['veta' => 4, 'base' => 'nar_zdp5',   'vat' => 'od_zdp5'],
        '47' => ['veta' => 4, 'base' => 'nar_maj',    'vat' => null, 'info_vat' => 'od_maj'],
        // Veta4 — krácený odpočet § 76 (sloupec „Krácený odpočet", ř.40-44). Klíče
        // 40k/41k/42k (tuzemsko, dovoz) a 43k/44k (zrcadlový odpočet samovyměření)
        // vytváří VatLedgerService pro vat_deduction='reduced'. Základ jde do TÉHOŽ
        // atributu jako plná verze (pln23/pln5/dov_cu/nar_zdp23/nar_zdp5 — jediný sdílený
        // sloupec základu obou variant), daň do krácených atributů (odp_tuz23/odp_tuz5/
        // odp_cu bez _nar, odkr_zdp23/odkr_zdp5). ř.45 krácenou variantu z klasifikací
        // nemá (plní se z vlastní evidence).
        '40k' => ['veta' => 4, 'base' => 'pln23',    'vat' => 'odp_tuz23'],
        '41k' => ['veta' => 4, 'base' => 'pln5',     'vat' => 'odp_tuz5'],
        '42k' => ['veta' => 4, 'base' => 'dov_cu',   'vat' => 'odp_cu'],
        '43k' => ['veta' => 4, 'base' => 'nar_zdp23', 'vat' => 'odkr_zdp23'],
        '44k' => ['veta' => 4, 'base' => 'nar_zdp5',  'vat' => 'odkr_zdp5'],
    ];

    /**
     * Atributy Veta1-5, které NEJSOU peněžní částky (koeficient §76 v %) — v dodatečném
     * přiznání se NEdiffují (procento popisuje období, ne rozdíl), přebírá se nová hodnota.
     */
    private const NON_DIFF_ATTRS = ['koef_p20_nov' => true, 'koef_p20_vypor' => true];

    /** Atributy Veta5 nesoucí krácení odpočtu (ř. 52 a 53). */
    private const REDUCTION_ATTRS = ['koef_p20_nov' => true, 'odp_uprav_kf' => true, 'koef_p20_vypor' => true, 'vypor_odp' => true];

    /**
     * Řádky přiznání, které smí uživatel nastavit na klasifikaci DPH
     * (`vat_classifications.dphdp3_line` / `dphdp3_line_secondary`).
     *
     * Zdroj pravdy pro validaci v {@see \MyInvoice\Action\Codebook\VatClassificationsAction}
     * — drž to v syncu s `$lineMap` v {@see build()}. Řádek mimo tenhle seznam builder
     * nevykreslí a do XML se nedostane (s varováním), takže ho nemá smysl povolit.
     *
     * ZÁMĚRNĚ VYNECHÁNO, ačkoli v $lineMap jsou:
     *   - '34' (opr_dluz, § 74b) — slot `base` u něj nese DAŇ, ne základ; plní ho interní
     *     injekce correctionEntries() (§ 74b). Uživatelem nastavená '34' by tam poslala
     *     ZÁKLAD a daň zahodila → tiše CHYBNÁ hodnota v podaném XML, což je horší než
     *     chybějící řádek.
     *   - '33' (opr_verit, § 46) — stejná past jako '34', jen na věřitelské straně: slot
     *     `base` nese DAŇ a plní ho interní injekce correctionEntries() (§ 46). Oprava
     *     u nedobytné pohledávky se zadává přes {@see Section46Service}, ne klasifikací.
     *   - '40k'/'41k'/'42k' — krácený odpočet § 76; klíče si tvoří VatLedgerService sám
     *     podle vat_deduction='reduced', nenastavují se ručně.
     *
     * @var list<string>
     */
    public const USER_SELECTABLE_LINES = [
        '1', '2', '3', '4', '5', '6', '7', '8', '10', '11', '12', '13',
        '20', '21', '22', '23', '24', '25', '26',
        '30', '31',
        '40', '41', '42', '43', '44', '47',
        '50', '51', '51b',
    ];

    /**
     * Sestaví XML pro DPH přiznání za daný měsíc/kvartál.
     *
     * @param string $period 'monthly' (default) nebo 'quarterly' (sumuje celý kvartál)
     * @param string $variant 'radne'|'opravne'|'dodatecne'|'dodatecne_opravne' (C7').
     *        radne/opravne = plné přiznání (B/O), dodatecne/dodatecne_opravne = ROZDÍL
     *        proti poslední známé dani (D/E, § 141 daňového řádu).
     * @param ?string $dZjist datum zjištění důvodů pro dodatečné (Y-m-d) — povinné pro D/E.
     * @param ?string $reason důvody pro podání dodatečného přiznání (§ 141 odst. 5 DŘ) —
     *        jdou do textové přílohy VetaR (kod_sekce='D'); prázdné = doplní se obecný text.
     * @param array<string,mixed>|null $scope období a režim z {@see returnScope()}; sestava DPH
     *        podle dimenze předá svůj, aby srovnávací přiznání počítalo ve stejném režimu
     *        (změna plátce na identifikovanou osobu uvnitř čtvrtletí).
     * @return array{xml: string, summary: array<string, mixed>, warnings: list<string>, missing_rates: list<array<string,mixed>>}
     */
    public function build(
        int $supplierId,
        int $year,
        int $month,
        ?string $period = null,
        string $variant = 'radne',
        ?string $dZjist = null,
        ?string $reason = null,
        ?array $scope = null,
        bool $forDownload = false,
    ): array {
        $forma = self::VARIANT_FORMA[$variant] ?? null;
        if ($forma === null) {
            throw new PostingException('vat_variant_invalid', "Neznámý typ přiznání: {$variant}.", 422);
        }
        $isAmendment = $forma === 'D' || $forma === 'E'; // dodatečné — vykazuje pouze rozdíly
        // d_zjist (§141 DŘ) je pro dodatečné přiznání nezbytné — bez tichého defaultu.
        if ($isAmendment) {
            $dZjist = $this->normalizeDate($dZjist);
            if ($dZjist === null) {
                throw new PostingException(
                    'vat_d_zjist_required',
                    'Dodatečné přiznání vyžaduje datum zjištění důvodů (§ 141 daňového řádu).',
                    422,
                );
            }
        } else {
            $dZjist = null;
        }
        // Období, stav plátcovství k jeho konci a typ P/I určuje returnScope() (sdílí ho
        // sestava DPH podle dimenze, aby počítala za totéž období jako přiznání).
        $scope ??= $this->returnScope($supplierId, $year, $month, $period);
        $rangeStart = $scope['range_start'];
        $statusDate = $scope['status_date'];
        // §141 DŘ: důvody pro dodatečné přiznání nelze zjistit dřív, než období skončilo,
        // ani v budoucnu. Dřív se sem propsalo cokoli, co spolkl DateTimeImmutable —
        // a přitom právě tímhle datem běží lhůta pro podání.
        if ($isAmendment && $dZjist !== null) {
            if ($dZjist < $statusDate) {
                throw new PostingException(
                    'vat_d_zjist_before_period',
                    sprintf(
                        'Datum zjištění důvodů (%s) předchází konci opravovaného období (%s). '
                            . 'Dodatečné přiznání se podává až po skončení období.',
                        $dZjist,
                        $statusDate,
                    ),
                    422,
                );
            }
            // „Nesmí být v budoucnu" má smysl jen u období, které skutečně skončilo — tedy
            // u každého reálného dodatečného přiznání. U období, jehož konec teprve přijde,
            // by kontrola porovnávala dvě budoucí data a jen překážela.
            $today = date('Y-m-d');
            if ($statusDate <= $today && $dZjist > $today) {
                throw new PostingException(
                    'vat_d_zjist_future',
                    'Datum zjištění důvodů nemůže být v budoucnosti.',
                    422,
                );
            }
        }
        $supplier = $scope['supplier'];
        $isIdentified = $scope['identified'];

        $warnings = [];
        if ($isIdentified) {
            $warnings[] = 'Přiznání identifikované osoby (typ I): jen samovyměření z přeshraničních plnění, bez nároku na odpočet. Podává se pouze za měsíce, kdy povinnost vznikla (do 25. dne následujícího měsíce).';
        } elseif (!$supplier['is_vat_payer']
            && !\MyInvoice\Service\Vat\VatStatusService::payerDuring($this->db->pdo(), $supplierId, $rangeStart, $statusDate)
        ) {
            // Plátcovství byť po část období = přiznání za období se podává (zrušení
            // registrace uprostřed období poslední přiznání neruší) — warning patří
            // jen firmě, která nebyla plátcem ani jediný den období.
            $warnings[] = 'Tenant nebyl v průběhu období evidovaný jako plátce DPH — výkaz nemusí být relevantní.';
        }
        array_push($warnings, ...EpoSupplierBlockBuilder::filingSetupWarnings($supplier));
        if (empty($supplier['ic'])) {
            $warnings[] = 'Chybí IČO tenanta.';
        }
        if (empty($supplier['dic'])) {
            $warnings[] = 'Chybí DIČ tenanta.';
        }

        if ($scope['forced_monthly']) {
            $warnings[] = 'Identifikovaná osoba podává vždy za kalendářní měsíc — kvartální volba ignorována.';
        }
        $period = $scope['period'];
        $methodA = (bool) ($scope['method_a'] ?? false);
        $filedPeriod = $scope['filed_period'] ?? null;
        $mixedPeriods = (bool) ($scope['mixed_periods'] ?? false);
        if ($methodA && !$isIdentified && $filedPeriod !== null && $period !== $filedPeriod
            && ($forma !== 'B' || $forDownload || ($period === 'quarterly' ? $month >= 10 : $month === 12))) {
            throw new PostingException('vat_coefficient_period_mismatch', sprintf(
                'Za rok %d je v archivu doloženo %s zdaňovací období. Sestavte přiznání ve stejném období.',
                $year,
                $filedPeriod === 'quarterly' ? 'čtvrtletní' : 'měsíční',
            ), 422);
        }
        [$vatStart, $vatEnd] = [$scope['start'], $scope['end']];
        // Kontroly vydaných dokladů (0 % bez kódu „nezahrnut na ř. 50", 0 % s kódem 1/2,
        // dobropis § 42, platební kalendář § 31a, nejisté OSS na ř. 1/2) hlídají daň na
        // výstupu PLÁTCE. Identifikovaná osoba ani neplátce tuzemská plnění do přiznání
        // nedávají (vydávají doklady mimo DPH), takže by hlásily jen šum. Plátce byť po
        // část období je dál dostane: za tu část přiznání tuzemská plnění nese.
        $payerSalesChecks = !empty($supplier['is_vat_payer'])
            || \MyInvoice\Service\Vat\VatStatusService::payerDuring($this->db->pdo(), $supplierId, $vatStart, $vatEnd);
        // returnRows = kanonické řádky + plnění v režimu OSS na ř. 24 (§ 110b odst. 2).
        // #238: doklady v cizí měně bez kurzu — NEházíme chybu, vrátíme je v
        // `missing_rates` a akce je při stažení doplní z ČNB (náhled jen varuje).
        // Sbírají se v témž průchodu řádků jako součty (řádky se čtou proudem).
        $missingByDoc = [];
        $documentRefs = [];
        $zeroRateSales = [];
        $vatRows = (function () use ($supplierId, $vatStart, $vatEnd, $methodA, &$missingByDoc, &$documentRefs, &$zeroRateSales): \Generator {
            foreach ($this->checkedReturnRows($supplierId, $vatStart, $vatEnd, $methodA) as $r) {
                VatLedgerService::collectMissingExchangeRate($missingByDoc, $r);
                self::collectDocumentRef($documentRefs, $r);
                if (!empty($r['zero_rate_outside_return']) && $r['source'] === 'sale') {
                    $number = (string) ($r['doc_number'] ?? '');
                    $number = $number !== '' ? $number : '#' . $r['invoice_id'];
                    $zeroRateSales[$number] = ($zeroRateSales[$number] ?? 0.0) + (float) $r['base_czk'];
                }
                yield $r;
            }
        })();
        $projection = $this->mapper->dphLineProjection($vatRows);
        $lines = $projection->lines();
        // Položka 0 % na vydaném dokladu s kódem 1/2 do přiznání ani KH nevstupuje
        // ({@see VatLedgerService::isZeroRateOnRateLine()}). Haléřové zaokrouhlení je v pořádku,
        // větší částka bývá osvobozené plnění (ř. 50) se špatně zvoleným kódem.
        foreach ($payerSalesChecks ? $zeroRateSales : [] as $number => $base) {
            if (abs($base) >= 1.0) {
                $warnings[] = sprintf(
                    'Doklad %s obsahuje položky se sazbou 0 %% s kódem pro základní nebo sníženou sazbu (základ %s Kč). '
                        . 'Do ř. 1/2 ani do KH nevstupují. Jde-li o osvobozené plnění, zvolte kód 3 (ř. 50), '
                        . 'jinak „mimo" (mimo předmět daně).',
                    $number,
                    number_format($base, 2, ',', ' '),
                );
            }
        }
        $missingRates = array_values($missingByDoc);
        if ($missingRates !== []) {
            $warnings[] = 'Chybí kurz u dokladů v cizí měně: '
                . implode(', ', VatLedgerService::missingExchangeRateLabels($missingRates))
                . '. Při stažení XML se doplní z ČNB.';
        }
        if ($payerSalesChecks) {
            $this->appendSalesDataWarnings($supplierId, $year, $month, $period, $warnings);
        }
        if ($isIdentified) {
            $lines = self::filterLinesForIdentified($lines, $warnings);
        }
        $accountingLines = array_intersect_key($projection->lines(wholeCzkMirror: false), $lines);
        $quarter = $period === 'quarterly' ? (int) ceil($month / 3) : null;

        // OPRAVNÉ přiznání (§ 138 DŘ) nahrazuje dříve podané řádné — bez základny nemá co
        // nahradit a správce daně ho nemá s čím spárovat. Dodatečné (D/E) si vlastní, bohatší
        // kontrolu dělá {@see loadAmendmentBaseline()} níž, proto se sem pouští jen 'O'.
        if ($forma === 'O') {
            $this->variantGuard->requirePriorSubmission(
                $forma,
                $supplierId,
                'dphdp3',
                $year,
                $quarter !== null ? null : $month,
                $quarter,
                ['B', 'O'],
                'vat_no_prior_submission',
                'Za dané období není evidováno podané řádné přiznání k DPH. Opravné přiznání '
                    . '(§ 138 daňového řádu) nahrazuje dříve podané — první podání za období je '
                    . 'vždy ŘÁDNÉ. Pokud jste řádné přiznání podali, označte jeho snapshot '
                    . 'v Archivu podání jako podaný.',
            );
            if ($methodA) {
                $prior = $this->submissions->findLatestForPeriod(
                    $supplierId, 'dphdp3', $year, $quarter === null ? $month : null, $quarter, ['B', 'O'],
                );
                $this->requireReconstructibleLine14($this->parseBaselineXml((string) ($prior['xml_content'] ?? '')));
            }
        }

        // Evidované opravy § 74b, § 46 a § 43 do řádků přiznání ({@see correctionEntries()}).
        $corrections = $this->correctionEntries($supplierId, $year, $month, $period, $isIdentified, !empty($supplier['is_vat_payer']));
        foreach ($corrections['entries'] as $entry) {
            $this->addToLine($lines, $entry['line'], $entry['base'], $entry['vat'], $entry['label']);
            $this->addToLine($accountingLines, $entry['line'], $entry['base'], $entry['vat'], $entry['label']);
        }
        array_push($warnings, ...$corrections['warnings']);

        // § 43 odst. 1 opravu výslovně směruje do DODATEČNÉHO přiznání. Když se za
        // totéž období staví řádné, oprava sice sedí věcně, ale podá se špatným
        // typem podání — a to je vada, kterou by jinak nikdo nezachytil.
        if (!$isAmendment && $corrections['s43_has_vat']) {
            $warnings[] = 'Za toto období jsou evidované opravy výše daně podle § 43 ZDPH. '
                . 'Ty se podávají v DODATEČNÉM daňovém přiznání za období původního plnění '
                . '(§ 43 odst. 1) — zkontroluj typ podání.';
        }

        // <Pisemnost nazevSW verzeSW> > <DPHDP3 verzePis="03.01">
        [$dom, $dphdp3] = EpoEnvelope::create('DPHDP3', '03.01');

        // ── VetaD: identifikační údaje (typ podání + perioda) ─────────
        // Per EPO XSD: typ_platce je v VetaD, typ_ds v VetaP.
        $vetaD = $dom->createElement('VetaD');
        $vetaD->setAttribute('k_uladis', 'DPH');
        $vetaD->setAttribute('rok', (string) $year);
        if ($quarter !== null) {
            $vetaD->setAttribute('ctvrt', (string) $quarter);
        } else {
            $vetaD->setAttribute('mesic', (string) $month);
        }
        $vetaD->setAttribute('dapdph_forma', $forma); // B=řádné, O=opravné, D=dodatečné, E=dodatečné/opravné
        if ($dZjist !== null) {
            // § 141 DŘ: den zjištění důvodů pro podání dodatečného přiznání (D/E) — DD.MM.YYYY.
            $vetaD->setAttribute('d_zjist', (new \DateTimeImmutable($dZjist))->format('d.m.Y'));
        }
        $vetaD->setAttribute('dokument', 'DP3');   // identifikace typu výkazu
        // P = plátce DPH (default), I = identifikovaná osoba (S = skupina, N = neplátce)
        $vetaD->setAttribute('typ_platce', $isIdentified ? 'I' : 'P');
        // CZ-NACE klasifikace (hlavní ekonomická činnost, 6-digit) — vyplňuje se
        // z `supplier.cz_nace_code`. Hodnotu očekávanou EPO ověřuje uživatel
        // proti číselníku https://mojedane.gov.cz/pmd/dokumentace/ciselniky/ukazka/okec.
        $okec = EpoSupplierBlockBuilder::normalizeOkec((string) ($supplier['cz_nace_code'] ?? ''));
        if ($okec !== null) {
            $vetaD->setAttribute('c_okec', $okec);
        }
        $okecWarning = EpoSupplierBlockBuilder::okecWarning((string) ($supplier['cz_nace_code'] ?? ''));
        if ($okecWarning !== null) {
            $warnings[] = $okecWarning;
        }
        $vetaD->setAttribute('d_poddp', date('d.m.Y')); // datum podání (dnes)
        // trans: „existují údaje pro oddíl C?" — spočteme níže, až budou
        // Veta1-5 sestavené, a setneme přes setAttribute.
        $dphdp3->appendChild($vetaD);

        // ── VetaP: identifikace daňového subjektu ─────────────────────
        $vetaP = $dom->createElement('VetaP');
        EpoSupplierBlockBuilder::fillVetaP($vetaP, $supplier);
        $dphdp3->appendChild($vetaP);

        // ── Veta1 / Veta4: namapování řádků 1-13 (Veta1) a 40-47 (Veta4) ──
        //
        // Mapping odpovídá EPO XSD (api/xsd/dphdp3.xsd), reálně podanému
        // přiznání a oficiálnímu MFČR DPHDP3 formuláři (verze 03.01):
        //
        // Veta1 — DPH na výstupu (vč. samovyměřené u RC):
        //   ř.1  obrat23/dan23           = sale 21 %
        //   ř.2  obrat5/dan5             = sale 12 %
        //   ř.3  p_zb23/dan_pzb23        = pořízení zboží z JČS 21 % (EU)
        //   ř.4  p_zb5/dan_pzb5          = pořízení zboží z JČS 12 % (EU)
        //   ř.5  p_sl23_e/dan_psl23_e    = přijetí služby z EU 21 %
        //   ř.6  p_sl5_e/dan_psl5_e      = přijetí služby z EU 12 %
        //   ř.7  dov_zb23/dan_dzb23      = dovoz zboží 21 %
        //   ř.8  dov_zb5/dan_dzb5        = dovoz zboží 12 %
        //   ř.10 rez_pren23/dan_rpren23  = tuzemský reverse charge 21 %
        //   ř.11 rez_pren5/dan_rpren5    = tuzemský reverse charge 12 %
        //   ř.12 p_sl23_z/dan_psl23_z    = přijetí služby ze 3. země 21 %
        //   ř.13 p_sl5_z/dan_psl5_z      = přijetí služby ze 3. země 12 %
        //
        // Veta4 — Nárok na odpočet daně:
        //   ř.40 pln23/odp_tuz23_nar     = tuzemsko 21 %
        //   ř.41 pln5/odp_tuz5_nar       = tuzemsko 12 %
        //   ř.42 dov_cu/odp_cu_nar       = dovoz CÚ
        //   ř.43 nar_zdp23/od_zdp23      = odpočet ze samovyměřených plnění (ř. 3-13),
        //                                  sloupec „V plné výši", ZÁKLADNÍ sazba (21 %).
        //   ř.44 nar_zdp5/od_zdp5        = totéž ve SNÍŽENÉ sazbě (12 %) — RC řádek s 12%
        //                                  sazbou se sem remapuje ve VatLedgerService (S3).
        //                                  POZOR: odp_rezim/odp_rez_nar je ř.45 (korekce
        //                                  odpočtu dle §75/§77/§79), NE ř.44.
        //   ř.45 odp_rez_nar             = korekce při registraci a jejím zrušení (§ 79/§ 79a)
        //                                  a vyrovnání nebo obnovení odpočtu u zásob (§ 77).
        //                                  Řádek čte obě samostatné evidence níže.
        //   ř.46 odp_sum_nar             = součtový řádek odpočtu (ř.40-45, „V plné výši")
        //   ř.47 nar_maj/od_maj          = hodnota pořízeného majetku a odpočet daně z něj
        //                                  v plné výši (doplňující údaje). Daň je jen
        //                                  informativní (`info_vat`), už je na ř.40-45 a do
        //                                  ř.46/62/63 se znovu nepočítá. Krácený odpočet
        //                                  (odkr_maj) generátor zatím neplní.
        $lineMap = self::LINE_MAP;

        // Base i daň sčítáme NUMERICKY (ne string-set), protože krácené řádky 40k/41k/42k
        // (§ 76) míří na TENTÝŽ atribut základu (pln23/pln5/dov_cu) jako plná verze 40/41/42
        // — sdílený sloupec základu se musí PŘIČÍST, ne přepsat. Daň jde do odlišných
        // atributů (odp_tuz23_nar vs odp_tuz23), tam ke kolizi nedochází. Formát až při emitu.
        $totalDanZdanitelne = 0.0;
        $totalDanOdpNar     = 0.0;  // ř.46 „V plné výši" (odp_sum_nar) — BEZ krácených řádků
        $totalDanOdpKraceny = 0.0;  // ř.46 „Krácený odpočet" (odp_sum_kr) = Σ ř.40k/41k/42k
        $veta1Raw = [];
        $veta2Raw = [];
        $veta3Raw = [];
        $veta4Raw = [];
        $veta5Raw = [];

        foreach ($lines as $lineNum => $data) {
            $lineKey = (string) $lineNum;
            // Řádek mimo lineMap (builder ho neumí vykreslit — např. custom kód na ř.45)
            // se NEvykreslí ANI nezapočítá do rekapitulace. Dřív se tiše přičítal do
            // ř.46/62/63, aniž by byl v detailu → EPO hlásilo nekonzistenci (audit 2026-07).
            //
            // Zahození ale NESMÍ být tiché: `dphdp3_line` je v číselníku klasifikací volný
            // text, takže překlep nebo nepodporovaný řádek jinak zmizí i se základem —
            // v náhledu ho uživatel VIDÍ (summary nese nefiltrovanou projekci), ve staženém
            // XML ne. Varování ten rozpor pojmenuje dřív, než se přiznání podá.
            if (!isset($lineMap[$lineKey])) {
                $warnings[] = sprintf(
                    'Řádek %s (základ %s Kč, daň %s Kč) nemá v generátoru mapování a do XML '
                        . 'se NEPROMÍTNE — zkontroluj dphdp3_line u klasifikace DPH.',
                    $lineKey,
                    number_format((float) $data['base'], 2, ',', ' '),
                    number_format((float) $data['vat'], 2, ',', ' '),
                );
                continue;
            }
            $m = $lineMap[$lineKey];
            $target = &${'veta' . $m['veta'] . 'Raw'};
            $target[$m['base']] = ($target[$m['base']] ?? 0.0) + (float) $data['base'];
            if ($m['vat'] !== null) {
                $target[$m['vat']] = ($target[$m['vat']] ?? 0.0) + (float) $data['vat'];
            }
            if (isset($m['info_vat']) && abs((float) $data['vat']) >= 0.005) {
                $target[$m['info_vat']] = ($target[$m['info_vat']] ?? 0.0) + (float) $data['vat'];
            }
            unset($target);

            // Rekapitulace jen z řádků, které NESOU daň (mají vat atribut). Řádky jen se
            // základem — oddíl C (ř.20-31), osvobozené (ř.50), majetek (ř.47, vat=null) —
            // do ř.62/63 nepatří; jinak by zbloudilá daň na základovém řádku nafoukla ř.62.
            // Sčítáme zaokrouhleně na celé Kč (jak se vykazují), aby ř.62/63 seděly s detailem.
            if ($m['vat'] === null) {
                continue;
            }
            $lineVat = (float) EpoAmount::wholeCzk((float) $data['vat']);
            if ($this->isOutputLine($lineKey)) {
                $totalDanZdanitelne += $lineVat;
            } elseif (str_ends_with($lineKey, 'k')) {
                // Krácené řádky § 76 → samostatný součet „Krácený odpočet" (odp_sum_kr).
                // Z ř.46 „V plné výši" se MUSÍ vyloučit, jinak by se krácená daň počítala
                // 2× (jednou nekráceně, podruhé jako ř.52 odp_uprav_kf).
                $totalDanOdpKraceny += $lineVat;
            } else {
                // Ostatní odpočtové řádky → ř.46 „V plné výši" (odp_sum_nar).
                $totalDanOdpNar += $lineVat;
            }
        }

        $slot = $quarter ?? $month;
        $stockParts = $this->ledger->stockSection77ReducedParts($supplierId, $year, $quarter !== null);
        // ř.45 (odp_rez_nar) — korekce odpočtu při registraci a zrušení registrace
        // (§ 79 / § 79a). Znaménko i období určuje anotace XSD: nárok při registraci
        // KLADNĚ v období, do něhož spadá den vzniku plátcovství, snížení při zrušení
        // ZÁPORNĚ v posledním období registrace. Období proto řídí `effective_on` položky,
        // ne datum pořízení majetku — tady stačí předat hranice období.
        //
        // § 77 doplňuje do ř.45 vyrovnání ke dni zjištění a obnovu v původním zdaňovacím období.
        // Na celé Kč HNED: ř. 46 je součtem řádků tak, jak jsou vyplněné (viz ř. 43 v mapperu).
        $stockCorrections = $this->ledger->stockSection77Corrections($supplierId, $vatStart, $vatEnd);
        foreach ($stockCorrections as $correction) {
            if ($correction['vat_journal_entry_id'] !== null) {
                $this->addToLine($accountingLines, '45', 0.0, (float) $correction['amount'], $correction['label']);
            }
        }
        $line45Correction = (float) EpoAmount::wholeCzk($this->section79->totalForReturn($supplierId, $vatStart, $vatEnd)
            + array_sum(array_column($stockCorrections, 'amount')) + ($stockParts[$slot]['full_offset'] ?? 0.0));
        if ($line45Correction !== 0.0) {
            $veta4Raw['odp_rez_nar'] = $line45Correction;
            // ř.46 je součet ř.40–45 „V plné výši", takže korekce do něj patří — jinak by
            // rekapitulace neseděla na detail a EPO by hlásilo nekonzistenci.
            $totalDanOdpNar += $line45Correction;
        }

        $reduced45 = $stockParts[$slot]['reduced'] ?? 0.0;
        if ($reduced45 !== 0.0) {
            $veta4Raw['odp_rezim'] = $reduced45;
            $totalDanOdpKraceny += $reduced45;
        }

        // ── § 76 krácení: zálohový koeficient (ř.52) + roční vypořádání (ř.53) ──
        $isLastPeriodOfYear = ($quarter === null && $month === 12) || $quarter === 4;
        $provisionalPercent = null;
        $oduprav            = 0.0;   // ř.52 „Odpočet" (odp_uprav_kf) za TOTO období
        $vyporOdp           = 0.0;   // ř.53 „Změna odpočtu" (vypor_odp) — jen poslední období
        $annualCoef         = null;
        $annualFiled        = null;
        $annualFilingRows   = $methodA && $isAmendment
            ? $this->submissions->filedDphAnnualChain($supplierId, $year, $quarter !== null) : null;
        $annualFilingSignature = null;

        // Roční koeficient je potřeba v posledním období roku i tehdy, když TOTO období
        // žádné krácené řádky nemá — vypořádání se počítá z celoročních dat.
        if ($isLastPeriodOfYear) {
            if ($mixedPeriods && !$isIdentified) {
                throw $this->mixedAnnualPeriods($year);
            }
            if ($methodA || $stockParts !== []) {
                $annualFiled = $this->annualFiledData($supplierId, $year, $period, $slot, $annualFilingRows);
                if ($annualFiled === [] && $stockParts === []) $annualFiled = null;
            }
            $annualCoef = $this->annualCoefficient($supplierId, $year, $period, $annualFiled, $stockParts, $methodA, $slot, $lines);
        }
        $settleYear = $annualCoef !== null && ($annualCoef['kr_year'] !== 0.0 || $stockParts !== []);
        $needsCoefficient = $totalDanOdpKraceny !== 0.0 || $settleYear;
        if ($needsCoefficient) {
            // Žádný tichý default (0/100 %) — účetní MUSÍ koeficient explicitně nastavit
            // (nebo se převezme z vypořádaného předchozího roku, § 76 odst. 6).
            $provisionalPercent = $this->coefficients->resolveProvisionalPercent($supplierId, $year);
            if ($provisionalPercent === null) {
                throw new PostingException(
                    'vat_coefficient_missing',
                    "Za rok {$year} jsou přijaté doklady s kráceným nárokem na odpočet dle § 76, "
                        . 'ale není nastaven zálohový koeficient. Zadej koeficient (%) pro daný rok '
                        . '— jinak nelze krácený odpočet (ř. 52) vyčíslit.',
                    422,
                );
            }
        }

        // ř.52 (odp_uprav_kf) = ROUND(ř.46 „Krácený odpočet" × koeficient/100). Uplatní se
        // KAŽDÉ zdaňovací období roku (§ 76 odst. 1). Koeficient (koef_p20_nov, levý sloupec
        // ř.52) proto vykazujeme spolu s ním v každém období — jinak by nešlo částku ověřit
        // (XSD anotace odp_uprav_kf: „součin ř.46 pravý sloupec a koeficientu z ř.52").
        if ($totalDanOdpKraceny !== 0.0) {
            $oduprav = (float) round($totalDanOdpKraceny * $provisionalPercent / 100);
            $veta4Raw['odp_sum_kr']   = $totalDanOdpKraceny;
            $veta5Raw['koef_p20_nov'] = (float) $provisionalPercent;
            $veta5Raw['odp_uprav_kf'] = $oduprav;
        }

        // ř.53 roční vypořádání (§ 76 odst. 7) — jen v posledním zdaňovacím období roku.
        // vypor_odp = ROUND(Σ krácený odpočet za ROK × vypořádací koef/100)
        //             − Σ uplatněných ř.52 (odp_uprav_kf) za všechna období roku.
        // Vypořádací koeficient (koef_p20_vypor) ze skutečných dat celého roku (viz
        // computeAnnualCoefficient). Hodnota může být kladná i záporná.
        if ($settleYear) {
            $annualAtFinal = (float) round($annualCoef['kr_year'] * $annualCoef['final_percent'] / 100);
            $appliedSum = $this->sumAppliedReducedDeduction($supplierId, $year, $period, (int) $provisionalPercent, $annualFiled ?? [], $stockParts);
            $vyporOdp = $annualAtFinal - $appliedSum;
            $veta5Raw['koef_p20_vypor'] = (float) $annualCoef['final_percent'];
            $veta5Raw['vypor_odp']      = $vyporOdp;
        }

        // ř.60 (uprav_odp) — úprava odpočtu u dlouhodobého majetku (§ 78 a násl.).
        // Roční úprava patří do posledního zdaňovacího období kalendářního roku (XSD anotace),
        // jednorázová úprava při prodeji (§ 78d, § 78da) do období prodeje. Hodnota může být záporná.
        $upravOdp = 0.0;
        if (!$isIdentified) {
            $upravOdp = (float) EpoAmount::wholeCzk($this->assetSaleAdjustments->totalForReturn($supplierId, $vatStart, $vatEnd));
            array_push($warnings, ...$this->assetSaleAdjustments->warningsForReturn($supplierId, $vatStart, $vatEnd));
        }
        if ($isLastPeriodOfYear) {
            // Na celé Kč hned, ať ř. 63 = 46 + 52 + 53 + 60 sedí na vyplněné řádky.
            $upravOdp += (float) EpoAmount::wholeCzk($this->deductionAdjustments->totalForReturn(
                $supplierId,
                $year,
                $annualCoef !== null ? (int) $annualCoef['final_percent'] : null,
            ));
            if (!$isIdentified) {
                array_push($warnings, ...$this->deductionAdjustments->warningsForReturn($supplierId, $year,
                    $annualCoef !== null ? (int) $annualCoef['final_percent'] : null));
            }
            // POZOR: `uprav_odp` je atribut Veta6 (rekapitulace), NE Veta5. Na Veta5
            // ho XSD odmítne — ověřeno validací, ne odhadem.
        }

        // ř.63 (odp_zocelk) = ř.46 „V plné výši" + ř.52 „Odpočet" + ř.53 „Změna odpočtu"
        // + ř.60 „Úprava odpočtu" (XSD anotace odp_zocelk). NENÍ to prostý součet všech
        // řádků odpočtu — krácená daň se do celku promítá jen přes ř.52/53, ne nekráceně.
        $totalDanOdpocitatelne = $totalDanOdpNar + $oduprav + $vyporOdp + $upravOdp;

        if ($veta4Raw !== []) {
            // ř.46 (odp_sum_nar) = součet ř.40-45 „V plné výši" (bez krácených řádků). Bez
            // něj EPO hlásí propustnou chybu „Odpočet daně celkem nevyplněn".
            $veta4Raw['odp_sum_nar'] = $totalDanOdpNar;
        }

        $vlastniDan = $totalDanZdanitelne - $totalDanOdpocitatelne;

        // ── Dodatečné přiznání (§ 141 DŘ): pouze ROZDÍLY proti poslední známé dani ──
        // XSD anotace dapdph_forma: „V dodatečném přiznání se uvádí pouze rozdíly od údajů,
        // ze kterých byla stanovena poslední známá daň." Základnou je POSLEDNÍ archivované
        // řádné/opravné (B/O) přiznání téhož období — parsujeme jeho SKUTEČNĚ podané XML,
        // ať se diff počítá proti tomu, co bylo odesláno, ne proti čerstvému přepočtu.
        if (!$isAmendment) {
            foreach (self::selfAssessmentDeductionRoundingNotes($veta4Raw, $year) as $note) {
                $warnings[] = $note;
            }
        }

        $baseline = null;
        $referenceSubmissionId = null;
        $amendedSettlement = null;
        $annualReview = false;
        if ($isAmendment) {
            $baseline = $this->loadAmendmentBaseline($supplierId, $year, $month, $quarter, $forma, $methodA);
            if ($methodA) {
                $this->requireReconstructibleLine14($baseline['veta']);
            }
            $referenceSubmissionId = (int) $baseline['submission_id'];
            $pairs = self::attributePairs($lineMap);
            $veta1Raw = $this->diffElement($veta1Raw, $baseline['veta']['Veta1'] ?? [], $pairs);
            $veta2Raw = $this->diffElement($veta2Raw, $baseline['veta']['Veta2'] ?? [], $pairs);
            $veta3Raw = $this->diffElement($veta3Raw, $baseline['veta']['Veta3'] ?? [], $pairs);
            $veta4Raw = $this->diffElement($veta4Raw, $baseline['veta']['Veta4'] ?? [], $pairs);
            $veta5Raw = $this->diffElement($veta5Raw, $baseline['veta']['Veta5'] ?? [], $pairs);
        }

        if ($isAmendment) {
            $settledPercent = $this->settledCoefficient($supplierId, $year, $methodA);
            $reducedDelta = (float) ($veta4Raw['odp_sum_kr'] ?? 0.0);
            // § 76 odst. 9: změní-li oprava uskutečněných plnění vypořádací koeficient, přepočte
            // se krácený odpočet za celý rok novým koeficientem. Beze změny platí konečný.
            // Ř. 53 patří do období opravovaných výstupů, viz stanovisko GFŘ ke KV 538/23.01.19.
            $newPercent = $settledPercent;
            $correctionCoefficient = null;
            $otherFilings = [];
            $mustVerify = $settledPercent !== null && $methodA
                && self::coefficientBasesChanged(['Veta1' => $veta1Raw, 'Veta2' => $veta2Raw, 'Veta3' => $veta3Raw, 'Veta5' => $veta5Raw]);
            if ($mustVerify) {
                if (!$mixedPeriods && $isLastPeriodOfYear) {
                    $otherFilings = $annualFiled ?? [];
                    if (count($otherFilings) === count(self::annualPeriods($period)) - 1
                        && isset($baseline['veta']['Veta5']['koef_p20_vypor'])) {
                        $correctionCoefficient = $annualCoef;
                    }
                } elseif (!$mixedPeriods) {
                    try {
                        $otherFilings = $this->annualFiledData($supplierId, $year, $period, $slot, $annualFilingRows);
                        if (count($otherFilings) === count(self::annualPeriods($period)) - 1
                            && isset($otherFilings[$quarter === null ? 12 : 4]['Veta5']['koef_p20_vypor'])) {
                            $correctionCoefficient = $this->annualCoefficient($supplierId, $year, $period, $otherFilings, $stockParts, $methodA, $slot, $lines);
                        }
                    } catch (PostingException) {
                        $correctionCoefficient = null;
                    }
                }
                $newPercent = $correctionCoefficient['final_percent'] ?? null;
            }
            $annualReview = $mustVerify && $correctionCoefficient === null;
            $recomputeHere = !$isLastPeriodOfYear && $mustVerify && !$annualReview && $newPercent !== $settledPercent;
            if ($annualReview && $isLastPeriodOfYear) {
                $knownSettlement = $baseline['veta']['Veta5']['vypor_odp'] ?? 0.0;
                $totalDanOdpocitatelne += $knownSettlement - $vyporOdp;
                $vlastniDan = $totalDanZdanitelne - $totalDanOdpocitatelne;
                $vyporOdp = $knownSettlement;
                unset($veta5Raw['vypor_odp'], $veta5Raw['koef_p20_vypor']);
            }
            if ($settledPercent !== null && $annualFilingRows !== null) {
                $annualFilingSignature = VatAnnualFilingGuard::signatureForRows($annualFilingRows, $slot);
            }

            if ($settledPercent !== null && ($methodA || isset($stockParts[$slot])) && (!$annualReview || $reducedDelta === 0.0)) {
                $base5 = $baseline['veta']['Veta5'] ?? [];
                $totalDanOdpKraceny = $reducedDelta;
                $othersApplied = ($appliedSum ?? 0.0) - $oduprav;
                $provisionalPercent = $annualCoef['final_percent'] ?? $newPercent ?? $settledPercent;
                $oduprav = (float) round($reducedDelta * $provisionalPercent / 100);
                // Ostatní položky Veta5 (ř. 50 a 51) zůstávají, nahrazuje se jen krácení.
                $veta5Raw = array_diff_key($veta5Raw, self::REDUCTION_ATTRS);
                if ($reducedDelta !== 0.0) {
                    $veta5Raw['koef_p20_nov'] = (float) $provisionalPercent;
                    $veta5Raw['odp_uprav_kf'] = $oduprav;
                }
                $applied = ($base5['odp_uprav_kf'] ?? 0.0) + $oduprav;
                $vyporOdp = $base5['vypor_odp'] ?? 0.0;
                if ($recomputeHere) {
                    $annualApplied = array_sum(array_map(static fn (array $filed): float =>
                        ($filed['Veta5']['odp_uprav_kf'] ?? 0.0) + ($filed['Veta5']['vypor_odp'] ?? 0.0), $otherFilings));
                    $annualAtFinal = (float) round($correctionCoefficient['kr_year'] * $newPercent / 100);
                    $newSettlement = $annualAtFinal - $annualApplied - $applied;
                    $veta5Raw['koef_p20_vypor'] = (float) $newPercent;
                    $veta5Raw['vypor_odp'] = $newSettlement - $vyporOdp;
                    $vyporOdp = $newSettlement;
                    $amendedSettlement = $correctionCoefficient;
                } elseif ($settleYear && !$annualReview) {
                    $vyporOdp = $annualAtFinal - $othersApplied - $applied;
                    $settlementDelta = $vyporOdp - ($base5['vypor_odp'] ?? 0.0);
                    if ($settlementDelta !== 0.0) {
                        $veta5Raw['koef_p20_vypor'] = (float) $annualCoef['final_percent'];
                        $veta5Raw['vypor_odp'] = $settlementDelta;
                    }
                }
                $totalDanOdpocitatelne = $totalDanOdpNar + $applied + $vyporOdp + $upravOdp;
                $vlastniDan = $totalDanZdanitelne - $totalDanOdpocitatelne;
            } elseif (($totalDanOdpKraceny !== 0.0 || isset($veta5Raw['odp_uprav_kf']))
                && $settledPercent !== null && $settledPercent !== (int) $provisionalPercent) {
                $warnings[] = sprintf(
                    'Dodatečné přiznání za rok %d se dotýká kráceného odpočtu (§ 76), ale rok už '
                        . 'byl vypořádán koeficientem %d %%. Aplikace počítá se zálohovým (%s %%), '
                        . 'ř. 52 ověřte a případně upravte ručně.',
                    $year,
                    $settledPercent,
                    $provisionalPercent === null ? '—' : (string) (int) $provisionalPercent,
                );
            }
            if ($annualReview) {
                $warning = sprintf('V archivu chybí podklady pro ověření vypořádacího koeficientu roku %d (%d %%) po opravě výstupů. '
                    . 'Podle § 76 odst. 9 ověřte a případně doplňte ř. 52 a 53 v dodatečném přiznání za opravované období.',
                    $year, $settledPercent);
                if ($forDownload) {
                    throw new PostingException('vat_coefficient_amendment_review', $warning, 422);
                }
                $warnings[] = $warning;
            }
        }

        // ── Emit Veta1-5 (formátování na celé Kč / % až tady) ───────────
        $emit = function (string $name, array $raw) use ($dom, $dphdp3): void {
            if ($raw === []) return;
            $el = $dom->createElement($name);
            foreach ($raw as $k => $v) $el->setAttribute($k, $this->formatAmount((float) $v));
            $dphdp3->appendChild($el);
        };
        // XSD pořadí Veta1 → Veta2 → Veta3 → Veta4 → Veta5 → Veta6.
        $emit('Veta1', $veta1Raw);
        $emit('Veta2', $veta2Raw);
        $emit('Veta3', $veta3Raw);
        $emit('Veta4', $veta4Raw);
        $emit('Veta5', $veta5Raw);

        // ── Veta6: rekapitulace (XSD pořadí Veta4 → Veta6 → VetaR) ───────
        // ř.62 dan_zocelk = daň na výstupu celkem, ř.63 odp_zocelk = odpočet celkem,
        // ř.64 dano_da = vlastní daň (jen když výstup > odpočet),
        // ř.65 dano_no = nadměrný odpočet (kladné číslo, jen když odpočet > výstup),
        // ř.66 dano = rozdíl proti poslední známé dani (JEN dodatečné, kladná i záporná).
        $lastKnownTax  = null;
        $taxDifference = null;
        $veta6 = $dom->createElement('Veta6');
        if ($isAmendment) {
            // Dodatečné: ř.62/63 nesou ROZDÍL sum, dano_da/dano_no se NEvyplňují (XSD anotace),
            // ř.66 dano = Δř.62 − Δř.63.
            //
            // Rozdíl se počítá ze ZAOKROUHLENÝCH složek, ne jako round(vlastní daň) − poslední
            // známá: round(A−B) ≠ round(A)−round(B), jakmile některá složka není celé číslo
            // (do odpočtu vstupují `vypor_odp` i `oduprav` jako float). Rekapitulace pak
            // neseděla sama se sebou — ř.66 se o korunu rozešlo s ř.62 − ř.63.
            $base6 = $baseline['veta']['Veta6'] ?? [];
            $baseVlastni = round((float) ($base6['dan_zocelk'] ?? 0.0)) - round((float) ($base6['odp_zocelk'] ?? 0.0));
            $deltaOutput = round($totalDanZdanitelne) - round((float) ($base6['dan_zocelk'] ?? 0.0));
            $deltaInput  = round($totalDanOdpocitatelne) - round((float) ($base6['odp_zocelk'] ?? 0.0));
            $lastKnownTax  = $baseVlastni;
            $taxDifference = $deltaOutput - $deltaInput;
            // ř.60 úprava odpočtu (§ 78) se i v dodatečném vykazuje — ROZDÍLEM. Bez ní
            // nesedí kontrola ř.63 = ř.46 + 52 + 53 + 60 a EPO hlásí nekonzistenci
            // (delta ř.63 úpravu obsahuje, ale ř.60 by zůstal prázdný).
            $upravOdpDelta = round($upravOdp) - round((float) ($base6['uprav_odp'] ?? 0.0));
            if ($upravOdpDelta !== 0.0) {
                $veta6->setAttribute('uprav_odp', $this->formatAmount($upravOdpDelta));
            }
            // § 141 DŘ: dodatečné přiznání se podává na ZMĚNU údajů. Když se nezměnilo nic —
            // žádný rozdíl v Veta1-5 ani v rekapitulaci — vzniklo by prázdné podání, které
            // XSD propustí (Veta1-6 mají minOccurs=0) a správce daně nemá jak zpracovat.
            // Tvrdá brzda: prázdné dodatečné se nesmí dostat ven ani ke stažení.
            $hasDetailDiff = $veta1Raw !== [] || $veta2Raw !== [] || $veta3Raw !== []
                || $veta4Raw !== [] || $veta5Raw !== [];
            if (!$hasDetailDiff && $deltaOutput === 0.0 && $deltaInput === 0.0 && $upravOdpDelta === 0.0) {
                throw new PostingException(
                    'vat_amendment_no_change',
                    'Dodatečné přiznání nemá co vykázat — proti poslední známé dani se nezměnil '
                        . 'žádný údaj. Podle § 141 daňového řádu se dodatečné přiznání podává jen '
                        . 'na změnu údajů; nejdřív opravte doklady daného období.',
                    422,
                );
            }
            $veta6->setAttribute('dan_zocelk', $this->formatAmount((float) $deltaOutput));
            $veta6->setAttribute('odp_zocelk', $this->formatAmount((float) $deltaInput));
            $veta6->setAttribute('dano', $this->formatAmount((float) $taxDifference));
        } else {
            $veta6->setAttribute('dan_zocelk', $this->formatAmount($totalDanZdanitelne));
            $veta6->setAttribute('odp_zocelk', $this->formatAmount($totalDanOdpocitatelne));
            // ř.60 úprava odpočtu (§ 78 a násl.) — jen když je nenulová.
            if ($upravOdp !== 0.0) {
                $veta6->setAttribute('uprav_odp', $this->formatAmount($upravOdp));
            }
            // Stejný důvod jako u dodatečného: ř.64/65 musí sedět na ř.62 − ř.63 přesně
            // tak, jak jsou v XML zaokrouhlené, ne na nezaokrouhlený mezivýpočet.
            $vlastniDanRounded = round($totalDanZdanitelne) - round($totalDanOdpocitatelne);
            if ($vlastniDanRounded > 0) {
                $veta6->setAttribute('dano_da', $this->formatAmount($vlastniDanRounded));
            } elseif ($vlastniDanRounded < 0) {
                $veta6->setAttribute('dano_no', $this->formatAmount(-$vlastniDanRounded));
            }
        }
        $dphdp3->appendChild($veta6);

        // ── VetaR: textová příloha ────────────────────────────────────────
        // U dodatečného přiznání sem patří DŮVODY pro jeho podání (§ 141 odst. 5 DŘ):
        // kod_sekce='D', jeden řádek textu = jedna věta, max. 72 znaků (XSD t_prilohy).
        // Bez nich EPO hlásí „Přiznání je označeno jako dodatečné a nejsou vyplněny
        // důvody pro dodatečné podání" (ověřeno zkušebním předáním).
        if ($isAmendment) {
            $reasonText = trim((string) $reason);
            if ($reasonText === '') {
                // Neutrální, věcně pravdivý text — lepší než prázdná příloha, ale vlastní
                // formulace účetní je vždycky lepší, proto zároveň varujeme.
                $reasonText = sprintf(
                    'Oprava údajů zjištěná dne %s; rozdíl proti poslední známé dani %s Kč.',
                    (new \DateTimeImmutable((string) $dZjist))->format('d.m.Y'),
                    $this->formatAmount((float) $taxDifference),
                );
                $warnings[] = 'Dodatečné přiznání nemá vyplněné důvody podání (§ 141 odst. 5 DŘ) '
                    . '— doplnil se obecný text. Popište důvod vlastními slovy, správce daně '
                    . 'obecnou formulaci může rozporovat.';
            }
            $poradi = 0;
            foreach ($this->wrapAttachmentLines($reasonText) as $line) {
                $poradi++;
                $row = $dom->createElement('VetaR');
                $row->setAttribute('poradi', (string) $poradi);
                $row->setAttribute('kod_sekce', 'D');
                $row->setAttribute('t_prilohy', $line);
                $dphdp3->appendChild($row);
            }
        } else {
            $vetaR = $dom->createElement('VetaR');
            $vetaR->setAttribute('poradi', '1');
            $dphdp3->appendChild($vetaR);
        }

        // ⚠️ `trans` NENÍ znaménko daně, ale zaškrtávátko „Neexistují-li údaje
        // pro C. oddíl". EPO podle něj oddíl C buď vykreslí, nebo PŘEŠKRTNE —
        // a přeškrtnutý oddíl obsahovou kontrolou neprojde:
        //
        //   CHYBA 36 — JE ZAŠKRTNUTO, ŽE NEEXISTUJÍ ÚDAJE PRO C. ODDÍL,
        //   NESMÍ BÝT VYPLNĚNY ÚDAJE V ODDÍLE C.
        //
        // Dokud se odvozovalo jen ze znaménka vlastní daně, dostalo přiznání
        // složené výhradně ze samovyměření (daň na výstupu i zrcadlový odpočet
        // ve stejné výši, ř. 64 = 0) hodnotu `N` — a bylo bez ručního zásahu
        // nepodatelné, přestože Veta1 i Veta4 byly vyplněné správně. Totéž
        // hrozilo u nadměrného odpočtu.
        //
        // Proto: máme-li v oddílu C cokoliv vyplněné, `trans` je `A`. `N`
        // zůstává pro období, ve kterém se opravdu nic nestalo. Znaménko daně
        // (u dodatečného rozdíl proti poslední známé) hodnotu už jen posiluje,
        // nikdy ji nesnižuje.
        $sectionCHasData = $veta1Raw !== [] || $veta2Raw !== [] || $veta3Raw !== []
            || $veta4Raw !== [] || $veta5Raw !== [];
        $transBasis = $isAmendment ? (float) $taxDifference : $vlastniDan;
        $vetaD->setAttribute('trans', ($transBasis > 0 || $sectionCHasData) ? 'A' : 'N');

        // Termín podání: 25. den následujícího měsíce po skončení období
        $deadlineMonth = $quarter !== null ? ($quarter * 3 + 1) : ($month + 1);
        $deadlineYear  = $year;
        if ($deadlineMonth > 12) {
            $deadlineMonth -= 12;
            $deadlineYear += 1;
        }
        // § 33/4 DŘ: termín padající na víkend/svátek se posouvá na další pracovní den.
        $deadline = CzechWorkingDays::deadline($deadlineYear, $deadlineMonth);

        // Dodatečné přiznání má vlastní lhůtu: do konce měsíce NÁSLEDUJÍCÍHO po měsíci
        // zjištění (§ 141 odst. 1 DŘ), ne 25. den po skončení zdaňovacího období. Ta by
        // u dodatečného byla dávno v minulosti a UI ji ukazovalo jako „po termínu".
        if ($isAmendment && $dZjist !== null) {
            $deadline = CzechWorkingDays::shiftToWorkingDay(
                (new \DateTimeImmutable($dZjist))->modify('last day of next month')
            )->format('Y-m-d');
        }

        $settlementSummary = $amendedSettlement ?? ($settleYear && !$annualReview ? $annualCoef : null);
        $settlementAmount = $amendedSettlement === null ? $vyporOdp : $veta5Raw['vypor_odp'];
        $summary = [
            'period'                  => sprintf('%04d-%02d', $year, $month),
            'period_type'             => $period,
            'typ_platce'              => $isIdentified ? 'I' : 'P',
            'quarter'                 => $quarter,
            'lines'                   => $lines,
            'accounting_vat_net'      => $this->mapper->dphSummaryTotals($accountingLines)['due'],
            'total_vat_output'        => round($totalDanZdanitelne, 2),
            'total_vat_input'         => round($totalDanOdpocitatelne, 2),
            'tax_due'                 => round($vlastniDan, 2),
            'is_excess_deduction'     => $vlastniDan < 0,
            'submission_deadline'     => $deadline,
            // Podání v řádné lhůtě už evidované → karta termínu nehlásí prodlení. U dodatečného
            // běží vlastní lhůta od zjištění, tam odpočet zůstává.
            'filed_at'                => $isAmendment ? null : $this->variantGuard->filedAt(
                $supplierId, 'dphdp3', $year, $quarter !== null ? null : $month, $quarter, ['B', 'O'],
            ),
            // C7' — typ podání (řádné/opravné/dodatečné) + podklady dodatečného přiznání.
            'variant'                 => $variant,
            'dapdph_forma'            => $forma,
            'is_amendment'            => $isAmendment,
            'd_zjist'                 => $dZjist,
            'last_known_tax'          => $lastKnownTax,
            'tax_difference'          => $taxDifference,
            'reference_submission_id' => $referenceSubmissionId,
            'supplier_vat_period'     => (string) ($supplier['vat_period'] ?? ''),
            // Snapshot dokladů zahrnutých do podání. Fronta změn ho používá i po stornu
            // nebo přesunu DUZP, kdy doklad z aktuální projekce období úplně zmizí.
            'document_refs'           => $this->documentRefs($supplierId, $documentRefs),
            // § 76 krácený nárok na odpočet — informativně pro UI/summary.
            'vat_reduced_deduction'   => round($totalDanOdpKraceny, 2),   // odp_sum_kr (ř.46 krácený)
            'vat_coefficient_percent' => $provisionalPercent,             // zálohový koeficient (ř.52)
            'vat_reduced_applied'     => round($oduprav, 2),              // odp_uprav_kf (ř.52 odpočet)
            'vat_settlement'          => $settlementSummary !== null
                ? [
                    'final_percent' => $settlementSummary['final_percent'],
                    'numerator'     => $settlementSummary['numerator'],
                    'denominator'   => $settlementSummary['denominator'],
                    'vypor_odp'     => round($settlementAmount, 2),
                ]
                : null,
        ];
        if ($annualFilingSignature !== null) {
            $summary[VatAnnualFilingGuard::SUMMARY_KEY] = $annualFilingSignature;
        }

        // Volba typu podání proti lhůtě, proti už podanému období a proti registrované
        // periodě plátce. Tytéž tři otázky řeší kontrolní hlášení — pravidlo i text proto
        // drží společná brána, ne dvě nezávislé kopie (AGENTS.md § účetní vrstva).
        array_push($warnings, ...SubmissionVariantGuard::deadlineWarnings(
            $forma,
            CzechWorkingDays::deadline($deadlineYear, $deadlineMonth),
            'OPRAVNÉ přiznání',
            'DODATEČNÉ přiznání',
            '§ 138 DŘ',
        ));
        array_push($warnings, ...$this->variantGuard->alreadyFiledWarnings(
            $forma,
            $supplierId,
            'dphdp3',
            $year,
            $quarter !== null ? null : $month,
            $quarter,
            'OPRAVNÉ přiznání (§ 138 DŘ)',
            'DODATEČNÉ přiznání (§ 141 DŘ)',
        ));
        array_push($warnings, ...SubmissionVariantGuard::periodMismatchWarnings(
            (string) $period,
            $filedPeriod ?? (string) ($supplier['vat_period'] ?? ''),
        ));

        return [
            'xml'      => $dom->saveXML() ?: '',
            'summary'  => $summary,
            'warnings' => $warnings,
            'missing_rates' => $missingRates,
        ];
    }

    /**
     * @param list<string> $warnings
     */
    private function appendSalesDataWarnings(int $supplierId, int $year, int $month, string $period, array &$warnings): void
    {
        if ($period === 'quarterly') {
            $quarter = (int) ceil($month / 3);
            $startMonth = ($quarter - 1) * 3 + 1;
            $endMonth = $quarter * 3;
        } else {
            $startMonth = $endMonth = $month;
        }
        $start = sprintf('%04d-%02d-01', $year, $startMonth);
        $end = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $endMonth)))
            ->modify('last day of this month')->format('Y-m-d');

        // Čistě OSS dobropis nesnižuje tuzemskou daň na výstupu (jeho záporná DPH je zahraniční),
        // takže by § 42 varování jen mátlo. Vyžadujeme aspoň jeden ne-OSS řádek.
        $creditNoteOssFilter = $this->db->hasColumn('invoice_items', 'oss_applicable')
            ? "AND EXISTS (SELECT 1 FROM invoice_items cii
                            WHERE cii.invoice_id = invoices.id
                              AND COALESCE(cii.oss_applicable, 0) = 0)"
            : '';
        $creditNotes = $this->db->pdo()->prepare(
            "SELECT varsymbol
               FROM invoices
              WHERE supplier_id = ?
                AND status NOT IN ('draft', 'cancelled')
                AND invoice_type = 'credit_note'
                AND (total_without_vat < 0 OR total_vat < 0)
                AND COALESCE(tax_date, issue_date) BETWEEN ? AND ?
                {$creditNoteOssFilter}
           ORDER BY COALESCE(tax_date, issue_date), id"
        );
        $creditNotes->execute([$supplierId, $start, $end]);
        foreach ($creditNotes->fetchAll(\PDO::FETCH_COLUMN) as $number) {
            $warnings[] = "Dobropis {$number} snižuje daň na výstupu. Ověřte, že datum zařazení odpovídá doručení opravného daňového dokladu nebo vynaložení rozumného úsilí o jeho doručení (§ 42 ZDPH).";
        }

        // Platební / splátkový kalendář (§ 31a ZDPH) — audit VAT klasifikací 2026-08, H-4.
        //
        // Kalendář je plnohodnotný daňový doklad, ale rozpis plateb
        // (`invoice_payment_schedule`) nemá v evidenci DPH žádného konzumenta: doklad
        // vstupuje do ledgeru jako běžná faktura a CELÁ částka se přizná v jednom období
        // podle `effective_tax_date`. Přitom vytištěné PDF i § 31a říkají, že každá platba
        // z rozpisu je samostatným zdanitelným plněním s daní ke dni splatnosti nebo
        // přijetí úplaty (co nastane dřív) — odběratel proto uplatní odpočet po splátkách
        // a kontrolní hlášení se s protistranou rozejde.
        //
        // Rozpad do splátek je změna chování dokladu (storno, částečná úhrada, oprava
        // splátky), ne oprava klasifikace, a dokud není hotový, je jediná poctivá odpověď
        // varování. Vyloučit kalendář z evidence by daň naopak zatajilo, takže se čísla
        // NEMĚNÍ — jen se nahlas řekne, že jsou nejspíš v jednom období navíc.
        if ($this->db->hasColumn('invoice_payment_schedule', 'due_on')) {
            $calendars = $this->db->pdo()->prepare(
                "SELECT i.varsymbol, COUNT(s.id) AS instalments,
                        SUM(CASE WHEN s.due_on < ? OR s.due_on > ? THEN 1 ELSE 0 END) AS outside
                   FROM invoices i
                   JOIN invoice_payment_schedule s ON s.invoice_id = i.id
                  WHERE i.supplier_id = ?
                    AND i.status NOT IN ('draft', 'cancelled')
                    AND i.invoice_type = 'payment_calendar'
                    AND COALESCE(i.tax_date, i.issue_date) BETWEEN ? AND ?
               GROUP BY i.id, i.varsymbol
                 HAVING outside > 0
               ORDER BY i.varsymbol"
            );
            $calendars->execute([$start, $end, $supplierId, $start, $end]);
            foreach ($calendars->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $warnings[] = sprintf(
                    'Platební kalendář %s má %d splátek, z toho %d se splatností mimo toto období, '
                        . 'ale do přiznání i kontrolního hlášení vstupuje CELOU částkou v tomto období. '
                        . 'Podle § 31a ZDPH je každá platba z rozpisu samostatným zdanitelným plněním '
                        . '(daň ke dni splatnosti nebo přijetí úplaty, co nastane dřív) — rozpad do období '
                        . 'systém zatím nedělá. Ověřte zařazení ručně, jinak se KH rozejde s odběratelem.',
                    (string) ($row['varsymbol'] ?? '—'),
                    (int) $row['instalments'],
                    (int) $row['outside'],
                );
            }
        }

        $ossFilter = $this->db->hasColumn('invoice_items', 'oss_applicable')
            ? 'AND COALESCE(ii.oss_applicable, 0) = 0'
            : '';
        // Textový řádek klasifikaci nemá záměrně, nic nevykazuje (InvoiceItemKind).
        $textFilter = $this->db->hasColumn('invoice_items', 'item_kind')
            ? "AND ii.item_kind <> 'text'"
            : '';
        // Prodej víceúčelového poukazu není předmětem daně záměrně: daní se až plnění
        // při uplatnění poukazu (MultiPurposeVoucher). Nejde o zapomenutou klasifikaci.
        $unclassifiedZero = $this->db->pdo()->prepare(
            "SELECT DISTINCT i.varsymbol
               FROM invoices i
               JOIN invoice_items ii ON ii.invoice_id = i.id
          " . MultiPurposeVoucher::stockJoinSql('ii', 'si', 'i.supplier_id') . "
              WHERE i.supplier_id = ?
                AND NOT " . MultiPurposeVoucher::untaxedLineSql('ii', 'si') . "
                AND i.status NOT IN ('draft', 'cancelled')
                AND i.invoice_type NOT IN ('proforma','rent_calendar','advance_calendar')
                AND COALESCE(i.tax_date, i.issue_date) BETWEEN ? AND ?
                AND COALESCE(i.reverse_charge, 0) = 0
                AND ii.vat_rate_snapshot = 0
                {$ossFilter}
                {$textFilter}
                AND ii.vat_classification_code IS NULL
                AND i.vat_classification_code IS NULL
           ORDER BY i.varsymbol"
        );
        $unclassifiedZero->execute([$supplierId, $start, $end]);
        foreach ($unclassifiedZero->fetchAll(\PDO::FETCH_COLUMN) as $number) {
            $warnings[] = "Doklad {$number} obsahuje neklasifikovaný řádek se sazbou 0 %. Řádek nebyl zahrnut na ř. 50; zvolte výslovnou klasifikaci DPH.";
        }

        // Řádky s povoleným „nevím" (mimo OSS, ale označené k ručnímu posouzení). Do
        // přiznání vstupují jako tuzemské plnění — což je zatím jediná možnost, protože
        // OSS řádkem prokazatelně nejsou. Varování je poslední brána před odesláním na
        // EPO: systém sám ví, že si jimi není jistý, a nesmí to zamlčet. Definici „co je
        // nejistý řádek" vlastní VatLedgerService, aby ji filtr v seznamu faktur
        // (`filter[oss_review]`) a tohle varování nemohly vidět jinak.
        $uncertain = $this->ledger->uncertainOssDocuments($supplierId, $start, $end);
        foreach ($uncertain as $doc) {
            $number = $doc['doc_number'] ?? ('#' . $doc['invoice_id']);
            $warnings[] = sprintf(
                'Doklad %s obsahuje %d řádk%s, u kterých se nepodařilo určit místo plnění (OSS). '
                    . 'Vstupují do tuzemského přiznání na ř. 1/2 — ověřte, jestli tam patří. '
                    . 'Najdete je v seznamu faktur pod filtrem „Nejisté místo plnění (OSS)".',
                $number,
                $doc['items'],
                $doc['items'] === 1 ? '' : ($doc['items'] < 5 ? 'y' : 'ů'),
            );
        }
    }

    /**
     * Období a režim přiznání: výchozí periodicita firmy, stav plátcovství k POSLEDNÍMU dni
     * období (EPIC VH-04, oba příznaky z historie — migrace 1181 historizuje i identifikovanou
     * osobu) a identifikovaná osoba (§ 6g–6l ZDPH, issue #94): přiznání typu 'I' vyplňuje
     * JEN samovyměření z přeshraničních přijatých plnění (ř. 3–6, 12–13), BEZ nároku na
     * odpočet, a vždy za kalendářní měsíc (§ 99 se na ni nevztahuje, povinnost vzniká per
     * měsíc dle § 101 odst. 5) — kvartální volba se přepne na měsíc `$month`.
     *
     * Sdílí ho build() i sestava DPH podle dimenze, aby počítaly za totéž období a režim.
     * `range_start`/`status_date` jsou hranice ZVOLENÉHO období (před přepnutím na měsíc).
     *
     * @return array{period:string, start:string, end:string, quarter:?int, range_start:string, status_date:string,
     *               supplier:array<string,mixed>, identified:bool, payer:bool, forced_monthly:bool, method_a:bool,
     *               filed_period:?string, mixed_periods:bool}
     */
    public function returnScope(int $supplierId, int $year, int $month, ?string $period = null): array
    {
        $explicitPeriod = $period !== null;
        $period ??= (string) ($this->loadSupplier($supplierId)['vat_period'] ?? 'monthly');
        if (!in_array($period, ['monthly', 'quarterly'], true)) {
            $period = 'monthly';
        }
        [$rangeStart, $statusDate] = $this->periodRange($year, $month, $period);
        $methodDate = $statusDate;
        $methodA = StockAccountingMethod::isA($this->db->pdo(), $supplierId, $methodDate);
        $monthEnd = $period === 'monthly' ? $methodDate : $this->periodRange($year, $month, 'monthly')[1];
        $useHistory = $methodA || ($methodDate !== $monthEnd && StockAccountingMethod::isA($this->db->pdo(), $supplierId, $monthEnd));
        $filedPeriods = $useHistory ? $this->submissions->filedDphPeriodTypes($supplierId, $year) : [];
        $mixedPeriods = count($filedPeriods) > 1;
        $filedPeriod = $mixedPeriods ? null : ($filedPeriods[0] ?? null);
        if (!$explicitPeriod && $filedPeriod !== null && $filedPeriod !== $period) {
            $period = $filedPeriod;
            [$rangeStart, $statusDate] = $this->periodRange($year, $month, $period);
        }
        $supplier = $this->loadSupplier($supplierId, $statusDate);
        $identified = !$supplier['is_vat_payer'] && !empty($supplier['is_identified']);
        $forced = $identified && $period !== 'monthly';
        if ($forced) {
            $period = 'monthly';
        }
        [$start, $end] = $this->periodRange($year, $month, $period);
        if ($end !== $methodDate) {
            $methodA = StockAccountingMethod::isA($this->db->pdo(), $supplierId, $end);
        }
        return [
            'period' => $period, 'start' => $start, 'end' => $end,
            'quarter' => $period === 'quarterly' ? (int) ceil($month / 3) : null,
            'range_start' => $rangeStart, 'status_date' => $statusDate,
            'supplier' => $supplier, 'identified' => $identified, 'payer' => (bool) $supplier['is_vat_payer'],
            'forced_monthly' => $forced, 'method_a' => $methodA, 'filed_period' => $filedPeriod, 'mixed_periods' => $mixedPeriods,
        ];
    }

    /**
     * Evidované opravy, které přiznání přičítá k řádkům DPHDP3, v pořadí, v jakém je
     * build() přičítá ({@see addToLine()}: nulová oprava řádek nezaloží):
     *
     *   • § 74b ZDPH (dlužník) — snížení (odst. 1/3): ř. 40/41 základ i daň ZÁPORNĚ + ř. 34
     *     opr_dluz KLADNĚ, obnova (odst. 2/4) opačně. Ř. 34 je informativní, efekt nese
     *     ř. 40/41. Korekce míří do sloupce „V plné výši".
     *   • § 46 ZDPH (věřitel, nedobytná pohledávka) — zrcadlo § 74b na výstupu: ř. 1/2
     *     ZÁPORNĚ + informativní ř. 33 opr_verit KLADNĚ, obnova po úhradě (§ 46e) opačně.
     *   • § 43 ZDPH — oprava VÝŠE daně do období PŮVODNÍHO plnění (načítá se podle období,
     *     které se staví), řádek určuje Section43Service (vydaný ř. 1/2, přijatý ř. 40/41,
     *     krácený 40k/41k) — stejný zdroj čte Kniha DPH i KH.
     *
     * Jen skuteční plátci; identifikovaná osoba odpočet ani tuzemská plnění nemá. Sdílí ho
     * sestava DPH podle dimenze (řádek oprav bez vazby na položky dokladu).
     *
     * @return array{entries: list<array{line:string, base:float, vat:float, label:string, kind:string}>,
     *               warnings: list<string>, s43_has_vat: bool}
     */
    public function correctionEntries(int $supplierId, int $year, int $month, string $period, bool $identified, bool $payer): array
    {
        $out = ['entries' => [], 'warnings' => [], 's43_has_vat' => false];
        if ($identified || !$payer) {
            return $out;
        }
        $entry = static fn (string $line, float $base, float $vat, string $label, string $kind): array
            => ['line' => $line, 'base' => $base, 'vat' => $vat, 'label' => $label, 'kind' => $kind];
        $s74b = $this->section74b->periodCorrectionLines($supplierId, $year, $month, $period);
        $out['entries'][] = $entry('40', (float) $s74b['basic']['base'], (float) $s74b['basic']['vat'], 'Oprava odpočtu §74b (21 %)', 's74b');
        $out['entries'][] = $entry('41', (float) $s74b['reduced']['base'], (float) $s74b['reduced']['vat'], 'Oprava odpočtu §74b (12 %)', 's74b');
        $out['entries'][] = $entry('34', (float) $s74b['opr_dluz'], 0.0, 'Oprava odpočtu dlužníka §74b (ř. 34)', 's74b');
        $s46 = $this->section46->periodCorrectionLines($supplierId, $year, $month, $period);
        $out['entries'][] = $entry('1', (float) $s46['basic']['base'], (float) $s46['basic']['vat'], 'Oprava §46 nedobytná pohledávka (21 %)', 's46');
        $out['entries'][] = $entry('2', (float) $s46['reduced']['base'], (float) $s46['reduced']['vat'], 'Oprava §46 nedobytná pohledávka (12 %)', 's46');
        $out['entries'][] = $entry('33', (float) $s46['opr_verit'], 0.0, 'Oprava věřitele §46 (ř. 33)', 's46');
        $s43 = $this->section43->periodCorrectionLines($supplierId, $year, $month, $period);
        foreach ($s43['lines'] as $s43Line => $s43Sum) {
            $out['entries'][] = $entry((string) $s43Line, (float) $s43Sum['base'], (float) $s43Sum['vat'], 'Oprava výše daně §43 (ř. ' . $s43Line . ')', 's43');
            $out['s43_has_vat'] = $out['s43_has_vat'] || $s43Sum['vat'] != 0.0;
        }
        $out['warnings'] = array_values($s43['warnings']);
        return $out;
    }

    /**
     * Řádky povolené identifikované osobě (§ 6g–6l, issue #94): jen samovyměření
     * z přeshraničních přijatých plnění. Cokoli jiného (tuzemské výstupy ř. 1/2,
     * oddíl C ř. 20-31, odpočty ř. 40+ vč. zrcadlového ř. 43 z RC mirroru) IO
     * nevyplňuje — vyhazujeme s warningem, ať uživatel ví, co a proč vypadlo.
     *
     * Vyloučené řádky se vznikem povinnosti, které IO věcně nemá:
     *   ř. 7/8 (dovoz zboží — DPH u neplátce vybírá celní úřad),
     *   ř. 10/11 (tuzemský RC § 92a — jen mezi plátci).
     *
     * @param array<string, array{base:float, vat:float, count:int, label:string}> $lines
     * @param list<string> $warnings by-ref
     * @return array<string, array{base:float, vat:float, count:int, label:string}>
     */
    public static function filterLinesForIdentified(array $lines, array &$warnings): array
    {
        $allowed = ['3', '4', '5', '6', '12', '13'];
        // Zrcadlový odpočet ř. 43 (dphdp3_line_secondary klasifikací 23/24/25)
        // a navázaný doplňující ř. 47 vznikají u IO automaticky z klasifikace —
        // jejich vyřazení JE pointa režimu (IO nemá nárok na odpočet), žádný warning.
        // Ř. 24 (vybraná plnění v OSS, § 110b odst. 2) je oddíl C „s nárokem na odpočet"
        // — IO ho nevyplňuje a plnění v OSS má vlastní přiznání, takže ani tady není
        // co opravovat.
        $silentDrop = ['24', '43', '47'];
        $kept = [];
        foreach ($lines as $line => $data) {
            $key = (string) $line;
            if (in_array($key, $allowed, true)) {
                $kept[$line] = $data;
                continue;
            }
            if (in_array($key, $silentDrop, true)) {
                continue;
            }
            $warnings[] = sprintf(
                'Řádek %s (%s, základ %s Kč) identifikovaná osoba nevyplňuje — vynechán. Zkontroluj klasifikaci dokladů.',
                $key,
                $data['label'],
                number_format($data['base'], 0, ',', ' '),
            );
        }
        return $kept;
    }

    /**
     * Roční vypořádací koeficient § 76 odst. 7 (bez zálohové části) + roční krácený
     * odpočet. Vrací procento zaokrouhlené NAHORU na celé % (§ 76 odst. 5; ≥ 95 % → 100 %),
     * čitatel/jmenovatel (celé Kč, audit stopa) a roční daň krácených řádků (Σ ř.40k/41k/42k).
     *
     * Čitatel   = ř.1,2 (základ) − ř.14 + ř.20-26 (hodnota) + ř.31 − ř.51.
     * Jmenovatel = čitatel + ř.50 − ř.51 bez nároku.
     * Vše z údajů za CELÝ vypořádávaný rok (1.1.–31.12.).
     *
     * Public — sdílí ho i explicitní vypořádání ({@see \MyInvoice\Action\Report\VatCoefficientAction}).
     *
     * @return array{final_percent:int, numerator:int, denominator:int, kr_year:float}
     */
    public function computeAnnualCoefficient(int $supplierId, int $year): array
    {
        $scope = $this->returnScope($supplierId, $year, 12);
        if ($scope['mixed_periods']) {
            throw $this->mixedAnnualPeriods($year);
        }
        $period = $scope['period'];
        $stockParts = $this->ledger->stockSection77ReducedParts($supplierId, $year, $period === 'quarterly');
        $filed = ($scope['method_a'] || $stockParts !== []) ? $this->annualFiledData($supplierId, $year, $period) : null;
        if ($filed === [] && $stockParts === []) $filed = null;
        return $this->annualCoefficient($supplierId, $year, $period, $filed, $stockParts, $scope['method_a']);
    }

    private function mixedAnnualPeriods(int $year): PostingException
    {
        return new PostingException('vat_coefficient_period_conflict',
            "V archivu jsou za rok {$year} doložena měsíční i čtvrtletní přiznání k DPH. Ověřte skutečná zdaňovací období a vypořádání sestavte ručně.", 422);
    }

    private function requireReconstructibleLine14(array $veta): void
    {
        if (!empty($veta['Veta1']['opr_dane_zd']) || !empty($veta['Veta1']['opr_dane_dan'])) {
            throw new PostingException('vat_line_14_manual',
                'Opravované přiznání obsahuje opravu na ř. 14 (§ 42a nebo § 46fa). Její rozpad do ř. 1 a 2 '
                    . 'nelze převzít ze souhrnného XML. Sestavte opravu přiznání ručně s kontrolou ř. 14 a koeficientu dle § 76.', 422);
        }
    }

    private function checkedReturnRows(int $supplierId, string $start, string $end, bool $methodA): \Generator
    {
        $rows = $this->ledger->iterateReturnRows($supplierId, $start, $end, includeDrafts: false);
        if (!$methodA) {
            yield from $rows;
            return;
        }
        foreach ($rows as $row) {
            $correction = $row['kh_bad_debt'] ?? null;
            if ($row['source'] === 'sale' && in_array($correction, ['L', 'F'], true)) {
                $number = $row['doc_number'] ?: '#' . $row['invoice_id'];
                $section = $correction === 'L' ? '§ 42a' : '§ 46fa';
                throw new PostingException('vat_line_14_manual',
                    "Doklad {$number} má příznak {$correction} ({$section}). Příznak v evidenci DPH nedokládá datum původního plnění "
                        . 'ani poslední zdaňovací období registrace. Ověřte je, sestavte dodatečné přiznání ručně v EPO '
                        . 'a zkontrolujte ř. 14 společně s ř. 1 nebo 2 a případným vypořádáním dle § 76.', 422);
            }
            yield $row;
        }
    }

    /**
     * Konečný koeficient vypořádaného roku: z podaného přiznání za poslední období roku,
     * jinak z evidence koeficientů. `null` = rok vypořádaný není.
     */
    private function settledCoefficient(int $supplierId, int $year, bool $methodA): ?int
    {
        $filed = $this->submissions->filedDphCoefficients($supplierId, [$year], $methodA)[$year]['final_percent'] ?? null;
        if ($filed !== null) {
            return (int) $filed;
        }
        $row = $this->coefficients->get($supplierId, $year);
        return ($row['settled_at'] ?? null) !== null && $row['final_percent'] !== null ? (int) $row['final_percent'] : null;
    }

    private function annualFiledData(int $supplierId, int $year, string $period, ?int $currentSlot = null, ?array $chain = null): array
    {
        $filed = [];
        $tips = [];
        $chain ??= $this->submissions->filedDphAnnualChain($supplierId, $year, $period === 'quarterly');
        foreach ($chain as $row) {
            $slot = (int) $row['period_slot'];
            if ($slot === $currentSlot) continue;
            $variant = $row['form_variant'];
            $veta = $this->parseBaselineXml((string) $row['xml_content']);
            if ($veta === [] || $variant === 'E' || ($variant === 'D' && (!isset($tips[$slot]) || $tips[$slot] !== (int) $row['reference_submission_id']))) {
                throw new PostingException('vat_coefficient_filing_chain',
                    'Pro vypořádání koeficientu nelze doložit poslední podané částky za jedno z dřívějších období. Ověřte řetězec podání.', 422);
            }
            $filed[$slot] = $variant === 'D' ? $this->addBaselineDeltas($filed[$slot], $veta) : $veta;
            $tips[$slot] = (int) $row['id'];
        }
        return $filed;
    }

    private function annualCoefficient(
        int $supplierId,
        int $year,
        string $period,
        ?array $annualFiled,
        array $stockParts,
        bool $methodA,
        ?int $currentSlot = null,
        array $currentLines = [],
    ): array
    {
        $fullThreshold = (int) ($this->constants->forYear($year)['vat_coefficient_full_threshold_pct'] ?? 95);
        if ($annualFiled === null) {
            $yl = $methodA ? $this->mapper->projectDphLines($this->checkedReturnRows(
                $supplierId, sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year), true,
            )) : $this->mapper->aggregateForYear($supplierId, $year);
            foreach ([3, 6, 9, 12] as $quarterEnd) {
                $yl = $this->withSection43Lines($yl, $supplierId, $year, $quarterEnd, 'quarterly');
            }
            $krYear = self::reducedDeductionVat($yl);
        } else {
            $yl = [];
            $krYear = 0.0;
            foreach (self::annualPeriods($period) as $slot => $month) {
                if (isset($annualFiled[$slot])) {
                    $veta = $annualFiled[$slot];
                    $krYear += $veta['Veta4']['odp_sum_kr'] ?? 0.0;
                    foreach (self::LINE_MAP as $key => $line) {
                        $yl[$key]['base'] = ($yl[$key]['base'] ?? 0.0) + ($veta['Veta' . $line['veta']][$line['base']] ?? 0.0);
                    }
                    $yl['14']['base'] = ($yl['14']['base'] ?? 0.0) + ($veta['Veta1']['opr_dane_zd'] ?? 0.0);
                } else {
                    if ($slot === $currentSlot) {
                        $lines = $currentLines;
                    } else {
                        [$start, $end] = $this->periodRange($year, $month, $period);
                        $lines = $methodA
                            ? $this->mapper->projectDphLines($this->checkedReturnRows($supplierId, $start, $end, true))
                            : $this->mapper->aggregateForDphPriznani($supplierId, $year, $month, $period);
                        $lines = $this->withSection43Lines($lines, $supplierId, $year, $month, $period);
                    }
                    $krYear += self::reducedDeductionVat($lines) + ($stockParts[$slot]['reduced'] ?? 0.0);
                    foreach ($lines as $key => $line) {
                        $yl[$key]['base'] = ($yl[$key]['base'] ?? 0.0) + (float) EpoAmount::wholeCzk((float) $line['base']);
                    }
                }
            }
        }
        [$citatel, $jmenovatel] = self::coefficientBases(static fn (string $line): float => (float) ($yl[$line]['base'] ?? 0.0));

        if ($jmenovatel <= 0.0) {
            $final = 100; // žádná osvobozená plnění bez nároku (ř.50 = 0) → plný nárok
        } else {
            // § 76 odst. 5: nahoru na celé %. Podíl přesně 7 % dá ve float 7.000000000000001
            // a holé ceil() by z něj udělalo 8 %; round(…, 6) vrací přesnou hodnotu podílu.
            $final = (int) ceil(round($citatel / $jmenovatel * 100.0, 6));
            if ($final >= $fullThreshold) $final = 100;
            if ($final < 0)   $final = 0;
        }

        return [
            'final_percent' => $final,
            'numerator'     => (int) round($citatel),
            'denominator'   => (int) round($jmenovatel),
            'kr_year'       => $krYear,
        ];
    }

    private static function coefficientBases(callable $base): array
    {
        $numerator = $base('1') + $base('2') - $base('14')
            + $base('20') + $base('21') + $base('22') + $base('23') + $base('24') + $base('25') + $base('26')
            + $base('31') - $base('51');
        return [$numerator, $numerator + $base('50') - $base('51b')];
    }

    private static function coefficientBasesChanged(array $veta): bool
    {
        [$numerator, $denominator] = self::coefficientBases(static function (string $line) use ($veta): float {
            if ($line === '14') return (float) ($veta['Veta1']['opr_dane_zd'] ?? 0.0);
            $map = self::LINE_MAP[$line];
            return (float) ($veta['Veta' . $map['veta']][$map['base']] ?? 0.0);
        });
        return $numerator !== 0.0 || $denominator !== 0.0;
    }

    /**
     * Jeden řádek evidence do snapshotu dokladů podání ({@see documentRefs()}).
     *
     * @param array<string, array<string,mixed>> $refs by-ref, klíč = zdroj:id
     * @param array<string,mixed> $row
     */
    private static function collectDocumentRef(array &$refs, array $row): void
    {
        if (($row['code'] ?? null) === null || ($row['dphdp3_line'] ?? null) === null) {
            return;
        }
        $source = ($row['document_kind'] ?? null) === 'cash' ? 'cash' : (string) $row['source'];
        $key = $source . ':' . (int) $row['invoice_id'];
        $refs[$key] = [
            'source'        => $source,
            'invoice_id'    => (int) $row['invoice_id'],
            'document_kind' => $row['document_kind'] !== null ? (string) $row['document_kind'] : null,
            'status'        => (string) $row['status'],
            'tax_date'      => $row['tax_date'] !== null ? (string) $row['tax_date'] : null,
            'updated_at'    => null,
            'total'         => (float) $row['document_total'],
            'vat_lines'     => $refs[$key]['vat_lines'] ?? [],
        ];
        VatPostFilingChangesService::addVatLine($refs[$key]['vat_lines'], $row);
    }

    /**
     * @param array<string, array<string,mixed>> $refs posbírané {@see collectDocumentRef()}
     * @return list<array{source:string, invoice_id:int, document_kind:?string, status:string,
     *                    tax_date:?string, updated_at:?string, total:float}>
     */
    private function documentRefs(int $supplierId, array $refs): array
    {
        foreach (['sale' => 'invoices', 'purchase' => 'purchase_invoices', 'cash' => 'cash_documents'] as $source => $table) {
            $keys = array_keys(array_filter($refs, static fn (array $ref): bool => $ref['source'] === $source));
            if ($keys === []) {
                continue;
            }
            $ids = array_map(static fn (string $key): int => (int) substr($key, strpos($key, ':') + 1), $keys);
            // Po dávkách: firma s desítkami tisíc dokladů v období by jedním IN
            // přetekla limit 65 535 parametrů prepared statementu.
            foreach (array_chunk($ids, 5000) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $this->db->pdo()->prepare(
                    "SELECT id, updated_at FROM {$table} WHERE supplier_id = ? AND id IN ({$ph})"
                );
                $stmt->execute([$supplierId, ...$chunk]);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $key = $source . ':' . (int) $row['id'];
                    $refs[$key]['updated_at'] = $row['updated_at'] !== null ? (string) $row['updated_at'] : null;
                }
            }
        }
        ksort($refs);
        return array_values($refs);
    }

    /** @return array{0:string,1:string} */
    private function periodRange(int $year, int $month, string $period): array
    {
        if ($period === 'quarterly') {
            $quarter = (int) ceil($month / 3);
            $startMonth = ($quarter - 1) * 3 + 1;
            $endMonth = $quarter * 3;
        } else {
            $startMonth = $month;
            $endMonth = $month;
        }
        $start = sprintf('%04d-%02d-01', $year, $startMonth);
        $end = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $endMonth)))
            ->modify('last day of this month')->format('Y-m-d');
        return [$start, $end];
    }

    /**
     * Σ uplatněných krácených odpočtů (ř.52, odp_uprav_kf) za všechna zdaňovací období roku
     * — menšenec vypořádání (§ 76 odst. 7). Každé období zvlášť: ROUND(Σ ř.40k/41k/42k daň ×
     * zálohový koeficient/100), sečteno po obdobích (stejné zaokrouhlení jako reálně uplatněná
     * ř.52). Zálohový koeficient je per rok konstantní.
     */
    private function sumAppliedReducedDeduction(int $supplierId, int $year, string $period, int $provisionalPercent, array $annualFiled, array $stockParts): float
    {
        $sum = 0.0;
        foreach (self::annualPeriods($period) as $slot => $m) {
            if (isset($annualFiled[$slot])) {
                $sum += ($annualFiled[$slot]['Veta5']['odp_uprav_kf'] ?? 0.0)
                    + ($annualFiled[$slot]['Veta5']['vypor_odp'] ?? 0.0);
                continue;
            }
            $lines = $this->mapper->aggregateForDphPriznani($supplierId, $year, $m, $period);
            // Ř. 52 období obsahuje i opravy § 43 na ř. 40k/41k, stejně jako v build().
            $lines = $this->withSection43Lines($lines, $supplierId, $year, $m, $period);
            // Per-line round, shodně s build() ř.46 (odp_sum_kr) — viz computeAnnualCoefficient.
            $kr = self::reducedDeductionVat($lines) + ($stockParts[$slot]['reduced'] ?? 0.0);
            $sum += round($kr * $provisionalPercent / 100);
        }
        return $sum;
    }

    private static function annualPeriods(string $period): array
    {
        return $period === 'quarterly' ? [1 => 3, 2 => 6, 3 => 9, 4 => 12] : array_combine(range(1, 12), range(1, 12));
    }

    /**
     * Přičte k agregátu řádků opravy § 43 za období ({@see Section43Service::periodCorrectionLines()},
     * týž zdroj jako build()), ať roční koeficient i ř. 53 počítají se stejnými řádky jako podané
     * přiznání.
     *
     * @param array<string, array<string,mixed>> $lines
     * @return array<string, array<string,mixed>>
     */
    private function withSection43Lines(array $lines, int $supplierId, int $year, int $month, string $period): array
    {
        foreach ($this->section43->periodCorrectionLines($supplierId, $year, $month, $period)['lines'] as $line => $sum) {
            $line = (string) $line;
            $lines[$line]['base'] = (float) ($lines[$line]['base'] ?? 0.0) + $sum['base'];
            $lines[$line]['vat'] = (float) ($lines[$line]['vat'] ?? 0.0) + $sum['vat'];
        }
        return $lines;
    }

    /**
     * Daň krácených řádků § 76 (sloupec „Krácený odpočet" ř. 40–44) zaokrouhlená PER ŘÁDEK,
     * shodně s ř. 46 odp_sum_kr v build(). Jediné místo, které ví, které klíče jsou krácené.
     *
     * @param array<string, array{vat:float}> $lines
     */
    private static function reducedDeductionVat(array $lines): float
    {
        $sum = 0.0;
        foreach (['40k', '41k', '42k', '43k', '44k'] as $key) {
            $sum += EpoAmount::wholeCzk((float) ($lines[$key]['vat'] ?? 0.0));
        }
        return $sum;
    }

    /**
     * Načti tax-relevantní info o tenantovi. S $statusDate (poslední den období
     * výkazu) je is_vat_payer stavem k tomuto datu, ne živou cache dneška.
     * @return array<string,mixed>
     */
    private function loadSupplier(int $supplierId, ?string $statusDate = null): array
    {
        return EpoSupplierBlockBuilder::loadSupplier($this->db->pdo(), $supplierId, $statusDate);
    }

    // VetaP a normalizeOkec přesunuto do EpoSupplierBlockBuilder (sdíleno s KH/SHV),
    // obálka Pisemnost a čtení VERSION do EpoEnvelope (sdíleno se všemi podáními).

    /**
     * Output lines (DPH na výstupu): 1-29 dle DPHDP3.
     * Input lines (DPH na vstupu, odpočet): 40+ dle DPHDP3.
     */
    private function isOutputLine(string $line): bool
    {
        return (int) $line < 40;
    }

    /**
     * Přičte evidovanou opravu k řádku přiznání. Nulová oprava řádek NEZALOŽÍ — prázdný
     * řádek by ve výkazu budil dojem, že se něco opravovalo.
     *
     * Sdílí ho § 74b, § 46 i § 43 ({@see correctionEntries()}); míří do týchž řádků a musí
     * se tam sčítat, ne přepisovat (za jedno období můžou nastat víc oprav najednou).
     *
     * @param array<string, array{base:float, vat:float, count:int, label:string}> $lines by-ref
     */
    private function addToLine(array &$lines, string $line, float $base, float $vat, string $label): void
    {
        if (round($base, 2) == 0.0 && round($vat, 2) == 0.0) {
            return;
        }
        if (!isset($lines[$line])) {
            $lines[$line] = ['base' => 0.0, 'vat' => 0.0, 'count' => 0, 'label' => $label];
        }
        $lines[$line]['base'] += $base;
        $lines[$line]['vat']  += $vat;
    }

    /**
     * Formátování částky pro EPO XML — celé číslo Kč. Tiskopis 25 5401: „Údaje v daňovém
     * přiznání se uvedou zaokrouhlené na celé koruny."
     */
    private function formatAmount(float $amount): string
    {
        return (string) EpoAmount::wholeCzk($amount);
    }

    /**
     * Rozdílový přepočet jednoho elementu (Veta1-5) pro dodatečné přiznání: delta = round(nová)
     * − round(základna z podaného XML) per atribut. Koeficient §76 (NON_DIFF_ATTRS) se nediffuje
     * (procento, ne částka) — přebírá se nová hodnota. Vypouští atributy s nulovým rozdílem
     * (§ 141 DŘ: „uvádí se pouze rozdíly"); koeficient se ponechá jen když v elementu zbyl
     * nějaký nenulový rozdíl (jinak by osiřel bez odpovídajícího odpočtu).
     *
     * ── Koeficient musí přežít i to, že krácený odpočet z období ZMIZEL ──────────────
     * Dřív se koeficient bral VÝHRADNĚ z nových hodnot. Jenže `koef_p20_nov` se plní jen
     * když `totalDanOdpKraceny > 0`: dodatečné, které jediný krácený doklad vyřadí, tak
     * vygenerovalo `odp_sum_kr="-10000"` a `odp_uprav_kf="-4000"` BEZ koeficientu, kterým
     * se ř.52 ověřuje. XSD to propustí (vše optional), EPO ne. Proto fallback na hodnotu
     * ze základny — procento popisuje období, ne rozdíl, takže převzít to, s čím se ř.52
     * původně počítal, je věcně správně.
     *
     * @param array<string,float> $new      nové (přepočtené) absolutní hodnoty
     * @param array<string,float> $baseline  hodnoty z posledního podaného přiznání
     * @return array<string,float>
     */
    private function diffElement(array $new, array $baseline, array $pairs = []): array
    {
        $out = [];
        $keys = array_unique(array_merge(array_keys($new), array_keys($baseline)));
        $coef = [];
        foreach ($keys as $k) {
            if (isset(self::NON_DIFF_ATTRS[$k])) {
                if (isset($new[$k])) {
                    $coef[$k] = (float) $new[$k];
                } elseif (isset($baseline[$k])) {
                    $coef[$k] = (float) $baseline[$k];
                }
                continue;
            }
            $delta = (float) (EpoAmount::wholeCzk((float) ($new[$k] ?? 0.0)) - EpoAmount::wholeCzk((float) ($baseline[$k] ?? 0.0)));
            if ($delta !== 0.0) {
                $out[$k] = $delta;
            }
        }
        // Základ daně a daň tvoří na řádku DVOJICI: opravím-li sazbu, změní se daň, ale
        // základ zůstane stejný — a jeho nulový rozdíl by z výkazu vypadl. EPO na to hlásí
        // „Je zadána pouze jedna z hodnot základ daně/daň na ř. 01. Musí být zadány obě."
        // (ověřeno zkušebním předáním). Nulu proto u protějšku doplníme.
        // Protějšek se doplní jen tehdy, když na tomhle elementu VŮBEC existuje (v nových
        // datech nebo v základně). Bez té podmínky by u ř. 40, kde plný i krácený odpočet
        // sdílejí základ `pln23`, mohl vzniknout atribut, který v přiznání nemá co dělat.
        foreach ($out as $k => $_) {
            $partner = $pairs[$k] ?? null;
            if ($partner === null || array_key_exists($partner, $out)) {
                continue;
            }
            if (array_key_exists($partner, $new) || array_key_exists($partner, $baseline)) {
                $out[$partner] = 0.0;
            }
        }
        if ($out !== []) {
            foreach ($coef as $k => $v) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /**
     * Upozornění na propustnou výtku EPO k ř. 43/44 (odpočet ze samovyměření).
     *
     * EPO ř. 43/44 kontroluje výpočtem ze ZÁKLADU řádku krát sazba, zaokrouhleným
     * na celé Kč („Přesně vypočtená hodnota součtu daní na ř. 43 je …"). Aplikace
     * tam ale záměrně vyplňuje součet daní přiznaných na ř. 3 až 13: nárok na
     * odpočet je ve výši daně, kterou plátce na výstupu přiznal (§ 72 odst. 2,
     * § 73 odst. 1 písm. b) ZDPH), a samovyměření se tak přesně vyruší. Součet
     * zaokrouhlených daní a zaokrouhlený součet se mohou lišit o koruny, EPO pak
     * vytkne propustnou chybu a podání přijme (ověřeno zkušebním podáním, #264).
     * Hodnota se nemění, uživatel jen ví předem, co ho na portálu čeká.
     *
     * @param array<string,float> $veta4Raw
     * @return list<string>
     */
    private static function selfAssessmentDeductionRoundingNotes(array $veta4Raw, int $year): array
    {
        $rows = ['43' => ['nar_zdp23', ['od_zdp23', 'odkr_zdp23'], 21]];
        // Snížená sazba 12 % platí od 1. 1. 2024; dřív měl ř. 44 dvě sazby a jedním
        // přepočtem ze základu ho ověřit nejde.
        if ($year >= 2024) {
            $rows['44'] = ['nar_zdp5', ['od_zdp5', 'odkr_zdp5'], 12];
        }

        $notes = [];
        foreach ($rows as $line => [$baseAttr, $vatAttrs, $rate]) {
            if (!isset($veta4Raw[$baseAttr])) {
                continue;
            }
            $base = EpoAmount::wholeCzk((float) $veta4Raw[$baseAttr]);
            $vat = 0;
            foreach ($vatAttrs as $vatAttr) {
                $vat += EpoAmount::wholeCzk((float) ($veta4Raw[$vatAttr] ?? 0.0));
            }
            $expected = EpoAmount::wholeCzk($base * $rate / 100);
            if ($base === 0 || $vat === $expected) {
                continue;
            }
            $notes[] = sprintf(
                'Ř. %s: odpočet %s Kč je součet daně přiznané na ř. 3 až 13. EPO ho ověřuje '
                    . 'výpočtem ze základu (%s Kč × %d %% = %s Kč) a kvůli zaokrouhlení jednotlivých '
                    . 'řádků vytkne propustnou chybu. Podání přijme; odpočet ve výši přiznané daně je '
                    . 'správně (§ 72 odst. 2 a § 73 odst. 1 písm. b) ZDPH), hodnotu neupravujte.',
                $line,
                number_format($vat, 0, ',', ' '),
                number_format($base, 0, ',', ' '),
                $rate,
                number_format($expected, 0, ',', ' '),
            );
        }

        return $notes;
    }

    /**
     * Ploché „atribut → jeho protějšek" z mapy řádků ($lineMap): základ ↔ daň.
     *
     * @param array<string,array{veta:int, base:string, vat:?string}> $lineMap
     * @return array<string,string>
     */
    private static function attributePairs(array $lineMap): array
    {
        $pairs = [];
        foreach ($lineMap as $line) {
            $base = $line['base'] ?? null;
            $vat  = $line['vat'] ?? null;
            if (is_string($base) && is_string($vat) && $base !== '' && $vat !== '') {
                $pairs[$base] = $vat;
                $pairs[$vat]  = $base;
            }
        }
        return $pairs;
    }

    /**
     * Základna dodatečného přiznání = „poslední známá daň" téhož období, rekonstruovaná jako
     * ABSOLUTNÍ hodnoty: poslední archivované ŘÁDNÉ/OPRAVNÉ (B/O) přiznání + Σ ROZDÍLŮ všech
     * následujících dodatečných (druh D). Diff nového přiznání se pak počítá proti tomuto
     * kumulativnímu stavu — nikoli proti původnímu řádnému (C7' HIGH fix: 2.+ dodatečné jinak
     * dvakrát vykáže rozdíl už podaný v předchozím dodatečném).
     *
     * Parsuje XML na mapu {Veta1..Veta6 => {atribut => částka}}. Bez B/O základny nelze diff
     * počítat → tvrdá chyba 'no_prior_submission_to_amend'.
     *
     * Opravné dodatečné (druh E) má NÁHRADOVOU (replacement) sémantiku — nahrazuje předchozí
     * dodatečné, nikoli kumuluje. Poslední známou daň nelze bezpečně určit prostým součtem delt,
     * proto (konzervativně, § 141 DŘ) tvrdá chyba místo tiché aproximace: buď se právě staví E,
     * nebo už E v řetězci existuje.
     *
     * @return array{submission_id:int, veta:array<string,array<string,float>>}
     */
    private function loadAmendmentBaseline(int $supplierId, int $year, int $month, ?int $quarter, string $forma, bool $methodA): array
    {
        $prior = $this->submissions->findLatestForPeriod(
            $supplierId,
            'dphdp3',
            $year,
            $quarter !== null ? null : $month,
            $quarter,
            ['B', 'O'],
        );
        if ($prior === null || empty($prior['xml_content'])) {
            throw new PostingException(
                'no_prior_submission_to_amend',
                'Pro dané období neexistuje dřívější řádné/opravné přiznání — dodatečné přiznání '
                    . 'se počítá jako rozdíl proti poslední známé dani, kterou nelze bez základny určit.',
                422,
            );
        }

        $veta   = $this->parseBaselineXml((string) $prior['xml_content']);
        $baseId = (int) $prior['id'];

        // Řetězec předchozích dodatečných přiznání téhož období (chronologicky).
        $chain = $this->submissions->findAmendmentsForPeriod(
            $supplierId,
            'dphdp3',
            $year,
            $quarter !== null ? null : $month,
            $quarter,
        );
        if ($methodA) {
            $priorPosition = [$prior['submitted_at'], $prior['generated_at'], $prior['id']];
            $chain = array_filter($chain, static fn (array $row): bool =>
                [$row['submitted_at'], $row['generated_at'], $row['id']] > $priorPosition);
        }
        $chainHasCorrection = false;
        foreach ($chain as $c) {
            if ((string) ($c['form_variant'] ?? '') === 'E') {
                $chainHasCorrection = true;
                break;
            }
        }
        if ($forma === 'E' || $chainHasCorrection) {
            throw new PostingException(
                'amendment_correction_unsupported',
                'Opravné dodatečné přiznání (druh E) zatím není podporováno — nahrazuje předchozí '
                    . 'dodatečné přiznání a poslední známou daň nelze bezpečně zrekonstruovat součtem '
                    . 'rozdílů. Sestavte jej ručně / s daňovým poradcem.',
                422,
            );
        }

        // 2.+ dodatečné: přičti ROZDÍLY všech předchozích dodatečných (D) k absolutní B/O základně.
        foreach ($chain as $c) {
            if (empty($c['xml_content'])) {
                throw new PostingException(
                    'amendment_baseline_incomplete',
                    'Archivované předchozí dodatečné přiznání nemá uložené XML — poslední známou daň '
                        . 'nelze zrekonstruovat.',
                    422,
                );
            }
            $delta = $this->parseBaselineXml((string) $c['xml_content']);
            if ($methodA && ($delta === [] || (int) ($c['summary']['reference_submission_id'] ?? 0) !== $baseId)) {
                throw new PostingException('vat_coefficient_filing_chain',
                    'Pro dodatečné přiznání chybí doložená návaznost na předchozí podání téhož období. Ověřte řetězec v Archivu podání nebo sestavte opravu ručně v EPO.', 422);
            }
            $veta   = $this->addBaselineDeltas($veta, $delta);
            $baseId = (int) $c['id'];
        }

        return [
            'submission_id' => $baseId,
            'veta'          => $veta,
        ];
    }

    /**
     * Přičte ROZDÍLY jednoho dodatečného přiznání ({Veta => {attr => delta}}) k dosud
     * rekonstruovanému absolutnímu stavu. Koeficient §76 (NON_DIFF_ATTRS) se nesčítá
     * (procento, ne částka; v diffElement se navíc čte jen z nových hodnot, ne ze základny).
     *
     * @param array<string,array<string,float>> $base   dosud rekonstruovaný absolutní stav
     * @param array<string,array<string,float>> $delta  rozdíly z archivovaného dodatečného XML
     * @return array<string,array<string,float>>
     */
    private function addBaselineDeltas(array $base, array $delta): array
    {
        foreach ($delta as $vetaName => $attrs) {
            foreach ($attrs as $k => $v) {
                if (isset(self::NON_DIFF_ATTRS[$k])) {
                    continue;
                }
                $base[$vetaName][$k] = (float) ($base[$vetaName][$k] ?? 0.0) + (float) $v;
            }
        }
        return $base;
    }

    /**
     * Rozparsuje archivované DPHDP3 XML na {elementName => {atribut => částka}} pro Veta1-6.
     *
     * @return array<string,array<string,float>>
     */
    private function parseBaselineXml(string $xml): array
    {
        $out = [];
        $dom = new \DOMDocument();
        if (trim($xml) === '' || !@$dom->loadXML($xml, LIBXML_NONET)) {
            return $out;
        }
        foreach (['Veta1', 'Veta2', 'Veta3', 'Veta4', 'Veta5', 'Veta6'] as $name) {
            $nodes = $dom->getElementsByTagName($name);
            if ($nodes->length === 0) {
                continue;
            }
            $el = $nodes->item(0);
            if (!$el instanceof \DOMElement) {
                continue;
            }
            $attrs = [];
            foreach ($el->attributes as $attr) {
                if (is_numeric($attr->nodeValue)) {
                    $attrs[$attr->nodeName] = (float) $attr->nodeValue;
                }
            }
            $out[$name] = $attrs;
        }
        return $out;
    }

    /**
     * Rozseká text přílohy na řádky po 72 znacích (XSD limit t_prilohy), pokud možno na
     * hranicích slov. Prázdné řádky se vynechávají.
     *
     * @return list<string>
     */
    private function wrapAttachmentLines(string $text): array
    {
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? '';
        if ($text === '') {
            return [];
        }
        $wrapped = wordwrap($text, 72, "\n", true);
        $lines = [];
        foreach (explode("\n", $wrapped) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = mb_substr($line, 0, 72);
            }
        }
        return $lines;
    }

    /** Normalizace vstupního data (Y-m-d) — null pokud prázdné/neplatné. */
    private function normalizeDate(?string $date): ?string
    {
        $date = trim((string) $date);
        if ($date === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($date))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
