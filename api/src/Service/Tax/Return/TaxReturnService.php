<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Accounting\Reports\EntityCategoryService;
use MyInvoice\Service\Accounting\Reports\FinancialStatementService;
use MyInvoice\Service\Accounting\Reports\StatementSupplementPolicy;
use MyInvoice\Service\Codebook\HealthInsurers;
use MyInvoice\Service\Report\EpoEnvelope;
use MyInvoice\Service\Report\TaxSubmissionArchiver;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoComputation;
use MyInvoice\Service\Validation\XmlSchemaValidator;

/**
 * Orchestrace přiznání k dani z příjmů (Epic DP): načtení podkladů, výpočet řádků,
 * perzistence ručních vstupů (draft/final s CAS), export + archivace validovaného XML.
 * Čisté výpočty deleguje na typové kalkulátory ({@see DppoReturnCalculator} pro PO,
 * {@see DpfoReturnCalculator} pro FO).
 *
 * Druh přiznání (`$variant`, DP v2 fáze 2): řádné / opravné (před lhůtou) / dodatečné
 * (§141 DŘ, po lhůtě). Opravné = plná náhrada řádného. Dodatečné se podává rozdílově
 * vůči poslední známé dani (derivace z předchozího doloženě podaného
 * přiznání, {@see LastKnownTaxBaseline}) + datum zjištění + důvody.
 */
final class TaxReturnService
{
    public function __construct(
        private readonly TaxReturnRepository $returns,
        private readonly TaxConstantsRepository $constants,
        private readonly DppoReturnDataProvider $dppoData,
        private readonly DppoReturnCalculator $dppoCalc,
        private readonly DppoXmlBuilder $dppoXml,
        private readonly DpfoReturnDataProvider $dpfoData,
        private readonly DpfoReturnCalculator $dpfoCalc,
        private readonly DpfoXmlBuilder $dpfoXml,
        private readonly DpfoEpoBusinessValidator $dpfoBusinessValidator,
        private readonly XmlSchemaValidator $xmlValidator,
        private readonly InsuranceSummaryService $insurance,
        private readonly \MyInvoice\Service\Pdf\InsuranceSummaryPdfRenderer $insurancePdf,
        private readonly CsszPrehledXmlBuilder $csszXml,
        private readonly TaxSubmissionArchiver $archiver,
        private readonly TaxLossService $losses,
        private readonly PreFinalizeCheckService $preFinalizeChecks,
        private readonly TaxAdvanceScheduleService $advanceSchedules,
        private readonly \MyInvoice\Service\Pdf\HealthInsuranceOverviewPdfRenderer $healthOverviewPdf,
        private readonly Connection $db,
        // Epic DP — příloha účetní závěrky (VetaUA/UB/UD/UZ) do DPPO XML; jen 'po'.
        private readonly FinancialStatementService $statements,
        private readonly EntityCategoryService $categories,
        private readonly AccountingSupplierSettingsRepository $supplierSettings,
        // Příloha v účetní závěrce (§39 vyhl. 500/2002) jako SKUTEČNĚ připojený soubor
        // (Prilohy/PredepsanaPriloha kod=PP_OPISPUV), ne jen strukturovaná data VetaUA/UB/UD/UZ
        // — viz buildStatementNotesAttachment(). NEŘEŠÍ sama o sobě EPO chybu 2602, viz tam.
        private readonly \MyInvoice\Service\Accounting\Reports\StatementNotesService $statementNotes,
        private readonly \MyInvoice\Service\Pdf\StatementNotesPdfRenderer $statementNotesPdf,
        // Přehledy podle § 18 odst. 2 ZoÚ (peněžní toky / změny vlastního kapitálu) do
        // přílohy DPPO (PredepsanaPriloha kod=PP_PTOK/PP_ZVKAP) — STEJNÉ služby jako
        // uzávěrkový balíček ({@see \MyInvoice\Service\Export\ClosingPackageService}),
        // žádný druhý zdroj dat. Viz buildCashFlowAttachment()/buildEquityChangesAttachment().
        private readonly \MyInvoice\Service\Accounting\Reports\CashFlowStatementService $cashFlowStatement,
        private readonly \MyInvoice\Service\Pdf\CashFlowPdfRenderer $cashFlowPdf,
        private readonly \MyInvoice\Service\Accounting\Reports\EquityChangesStatementService $equityChangesStatement,
        private readonly \MyInvoice\Service\Pdf\EquityChangesPdfRenderer $equityChangesPdf,
        // Zastoupení daňovým poradcem (§29/2 DŘ) do dan_por/pln_moc — viz representationMeta().
        private readonly TaxRepresentationService $representation,
        // Rodná čísla rodiny z daňového profilu (H28): do XML odhalená, ven maskovaná.
        private readonly \MyInvoice\Service\Tax\TaxFamilyIdentifierService $familyIdentifiers,
        // Průměrný přepočtený počet zaměstnanců (tabulka K ř. 2) ze stejného zdroje jako
        // kategorizace a příloha závěrky.
        private readonly \MyInvoice\Service\Accounting\Reports\AverageEmployeesService $averageEmployees,
    ) {}

    /** Rozsah roků, za které jde přiznání a zálohy otevřít. */
    public const MIN_YEAR = 2020;
    public const MAX_YEAR = 2050;

    private const TYPES = ['fo', 'po'];
    private const VARIANTS = ['radne', 'opravne', 'dodatecne'];
    // Bez tečky na konci: formulář za hlášku připojí dvojtečku a texty z `fields`.
    private const INVALID_ITEMS = 'Přiznání se neuložilo, zkontrolujte ruční položky';
    private const NEGATIVE_INCREASE_ITEM = 'Zvyšující položku zadejte kladnou částkou. Opravujete-li jinou položku, upravte přímo její částku. Samostatnou úpravu, která základ daně snižuje, zadejte kladně mezi snižující položky.';
    private const NEGATIVE_DECREASE_ITEM = 'Snižující položku zadejte kladnou částkou. Opravujete-li jinou položku, upravte přímo její částku. Samostatnou úpravu, která základ daně zvyšuje, zadejte kladně mezi zvyšující položky.';
    private const NEGATIVE_DONATION_ITEM = 'Dar zadejte kladnou částkou. Vrátila-li se v témže období jeho část, snižte přímo částku daru. Omylem zadanou položku odeberte.';
    private const ITEM_NOT_NUMBER = 'Částku položky zadejte jako číslo bez mezer, desetinná místa oddělte tečkou.';
    private const ITEM_TOO_LARGE = 'Částka položky je příliš vysoká, nejvyšší možná je 1 000 000 000 000 Kč.';
    private const TOO_MANY_ITEMS = 'Seznam může mít nejvýš 200 položek. Slučte je, nebo některé odeberte.';
    private const TOO_MANY_DONATIONS = 'Dary zadejte nejvýš ve 200 položkách a neslučujte je, limit 2 000 Kč platí pro každý dar zvlášť. Máte-li jich víc, sečtěte si dary od 2 000 Kč, položky odeberte a součet zadejte do souhrnného pole Dary.';
    private const ITEM_TEXT_INVALID = 'Text položky zadejte jako prostý text do 255 znaků.';
    private const ITEM_LINE_INVALID = 'Tento řádek přiznání u položky nelze použít. Zvolte jiný povolený řádek, nebo ho nevyplňujte.';
    private const ITEM_KIND_INVALID = 'Neznámý druh položky. Použijte flat_rate_travel, nebo druh nevyplňujte.';
    private const ITEMS_NOT_LIST = 'Ruční položky pošlete jako seznam.';
    private const ITEM_NOT_OBJECT = 'Položka seznamu musí obsahovat text a částku.';
    private const INVALID_AMOUNTS = 'Přiznání se neuložilo, zkontrolujte zadané částky';
    private const LOSS_NEGATIVE = 'Ztrátu zadejte bez znaménka minus.';
    private const WITHHOLDING_NEGATIVE = 'Sražené zálohy zadejte kladně. Přeplatek vrácený z ročního zúčtování od nich odečtěte.';
    private const INCOME_NEGATIVE = 'Příjem zadejte kladně. Vrácený příjem z minulých let zadejte jako výdaj.';
    private const EXPENSE_NEGATIVE = 'Výdaj zadejte kladně. Vrácený výdaj z minulých let zadejte jako příjem.';
    private const EMPLOYEES_INVALID = 'Počet zaměstnanců zadejte jako číslo od 0 do 1 000 000, desetinná místa oddělte tečkou.';
    private const SECTION_NOT_OBJECT = 'Údaje oddílu pošlete jako objekt s pojmenovanými částkami.';
    private const SECTION10_NOT_LIST = 'Příjmy podle § 10 pošlete jako seznam.';
    private const SECTION10_ITEM_NOT_OBJECT = 'Položka § 10 musí obsahovat příjem a výdaje.';
    private const INVALID_OPENING_LOSS = 'Ztráta se neuložila, zkontrolujte zadané částky';
    private const INVALID_OPENING_LOSS_PERIOD = 'Ztráta se neuložila. Vyplňte začátek i konec období jako platná data, nebo nechte obě pole prázdná, je-li obdobím kalendářní rok.';
    private const INVALID_OPENING_LOSS_YEAR = 'Ztráta se neuložila. Poslední rok uplatnění zadejte jako čtyřmístný rok.';
    private const INVALID_ADVANCE_DECISION = 'Rozhodnutí o zálohách se neuložilo, zkontrolujte výši zálohy';
    private const ADVANCE_REQUIRED = 'Vyplňte výši zálohy. Neplatí-li se žádná, zadejte 0.';
    public const INVALID_ADVANCE_RANGE = 'Rozhodnutí o zálohách se neuložilo, zkontrolujte účinnost';
    private const INVALID_ADVANCE_AMOUNT = 'Výše zálohy se nezměnila, zkontrolujte částku';
    private const INVALID_ADVANCE_PAYMENT = 'Úhrada zálohy se nepotvrdila, zkontrolujte zadané údaje';
    private const ADVANCE_PAYMENT_ZERO = 'Zaplacenou částku zadejte větší než nula, nebo ji nevyplňujte a použije se předepsaná.';
    private const ADVANCE_PAYMENT_BANK_AMOUNT = 'Předpis je spárovaný s platbou z banky v jiné výši. Potvrďte částku z banky, nebo spárování zrušte a zadejte ji ručně.';
    private const ADVANCE_PAYMENT_BANK_DATE = 'Předpis je spárovaný s platbou z banky s jiným datem. Potvrďte datum z banky, nebo spárování zrušte a zadejte ho ručně.';
    private const ADVANCE_REBUILD_FAILED = 'Přepočet skončil neočekávanou chybou. Zopakujte ho. Když selže znovu, obraťte se na správce aplikace, podrobnosti jsou v logu serveru.';
    private const INVALID_DATA = 'Přiznání se neuložilo, zkontrolujte zadané údaje';
    private const TEXT_INVALID = 'Text je delší, než kolik lze uložit. Zkraťte ho.';
    private const CHOICE_INVALID = 'Vyberte hodnotu ze seznamu.';
    private const BANK_ACCOUNT_INVALID = 'Vyberte bankovní účet firmy ze seznamu, nebo pole nechte prázdné.';
    private const FLAG_INVALID = 'Zadejte ano, nebo ne (true, false).';
    private const INVALID_ADVANCE_CONFIRMATION = 'Úhrada záloh se nepotvrdila, zkontrolujte druh zálohy';
    private const ADVANCE_KIND_INVALID = 'Druh zálohy zadejte jako tax, social nebo health. Bez druhu se potvrdí všechny.';
    private const INVALID_ADVANCE_NOTE = 'Rozhodnutí o zálohách se neuložilo, zkontrolujte poznámku';
    private const DATE_INVALID = 'Zadejte existující datum ve tvaru RRRR-MM-DD.';
    /** Částky vstupů přiznání, cesta => hláška u záporné hodnoty. `last_known_*` přidává {@see amountErrors()}. */
    private const AMOUNT_FIELDS = [
        'po' => [
            'tax_paid_advances' => StorableAmount::NEGATIVE,
            'loss_carryforward' => self::LOSS_NEGATIVE,
            'donations' => StorableAmount::NEGATIVE,
            'rnd_deduction' => StorableAmount::NEGATIVE,
            'education_deduction' => StorableAmount::NEGATIVE,
            'stopped_execution_credit' => StorableAmount::NEGATIVE,
        ],
        'fo' => [
            'tax_paid_advances' => StorableAmount::NEGATIVE,
            's6_employment.income' => StorableAmount::NEGATIVE,
            's6_employment.withholding' => self::WITHHOLDING_NEGATIVE,
            's8_capital.base' => StorableAmount::NEGATIVE,
            's9_rental.income' => self::INCOME_NEGATIVE,
            's9_rental.expenses' => self::EXPENSE_NEGATIVE,
            's10_other.income' => self::INCOME_NEGATIVE,
            's10_other.expenses' => self::EXPENSE_NEGATIVE,
            's7_payroll_gross' => StorableAmount::NEGATIVE,
            's16a_separate_base' => StorableAmount::NEGATIVE,
            'social_paid_advances' => StorableAmount::NEGATIVE,
            'health_paid_advances' => StorableAmount::NEGATIVE,
            'loss_carryforward' => self::LOSS_NEGATIVE,
        ],
    ];
    private const MAX_ITEMS = 200;
    private const MAX_TEXT = 255;
    private const MAX_EMPLOYEES = 1_000_000.0;

    /** Druh přiznání → hodnota atributu XML formuláře (PO dapdpp_forma / FO dap_typ). */
    private const FORMA = ['radne' => 'B', 'opravne' => 'O', 'dodatecne' => 'D'];

    /**
     * Kompletní stav přiznání pro FE: uložené vstupy + vypočtené řádky + podklady + warnings.
     * Idempotentně založí prázdný draft, pokud ještě neexistuje (aby vstupy měly kam persistovat).
     *
     * @return array<string,mixed>
     */
    public function getReturn(int $supplierId, int $year, string $type, ?int $userId, string $variant = 'radne', int $variantSeq = 1, bool $sideEffects = true, bool $tolerateInvalidInputs = false): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type);
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $this->assertVariant($variant);
        $seq = $this->resolveSeq($supplierId, $year, $type, $variant, $variantSeq);
        $row = $this->returns->find($supplierId, $year, $type, $variant, $seq);
        if ($row === null) {
            $inherited = $this->inheritedInputs($supplierId, $year, $type, $variant, $seq);
            // Čtení přes API token koncept nezakládá: vrátí se neuložený řádek.
            $row = $sideEffects
                ? $this->returns->create($supplierId, $year, $type, $inherited, $userId, $variant, $seq)
                : [
                    'year' => $year, 'taxpayer_type' => $type, 'variant' => $variant, 'variant_seq' => $seq,
                    'status' => 'draft', 'row_version' => 0, 'inputs' => $inherited, 'computed' => null,
                    'last_submission_id' => null, 'final_snapshot_id' => null,
                    'finalized_at' => null, 'finalized_by' => null, 'updated_at' => null,
                ];
        } elseif ($variant !== 'radne' && $row['status'] === 'draft' && (int) $row['row_version'] === 1
            && ($row['inputs'] === [] || isset($row['inputs']['inherited_from']))) {
            // Jen otevřené a dosud neuložené: předchozí přiznání se mezitím mohlo změnit.
            $inherited = $this->inheritedInputs($supplierId, $year, $type, $variant, $seq);
            if ($inherited !== $row['inputs']) {
                if ($sideEffects) $this->returns->refreshInherited($supplierId, (int) $row['id'], $inherited);
                $row['inputs'] = $inherited;
            }
        }

        // Párování dle účtu FÚ AUTOMATICKY při náhledu řádného přiznání: reálně zaplacené
        // zálohy §38a (dle předčíslí účtu FÚ + VS = DIČ) se chytnou bez ručního „Spárovat
        // platby". Jen JISTÉ (exact) shody se zapíšou do zaplacených záloh a předvyplní do
        // prázdného pole; nejisté/doplatky zůstanou jako návrh k potvrzení. Best-effort —
        // nikdy nesmí shodit náhled; po prefillu se řádek načte znovu, aby ho výpočet viděl.
        if ($sideEffects && $row['status'] !== 'final' && $variant === 'radne') {
            $this->autoMatchAdvancesQuietly($supplierId, $year, $type);
            $row = $this->returns->find($supplierId, $year, $type, $variant, $seq) ?? $row;
        }

        $native = null;
        if ($this->isNonprofit($supplierId,$year,$type) && $row['status'] === 'final') {
            $native = $row['final_snapshot_id'] === null ? null : $this->returns->snapshot($supplierId,(int)$row['final_snapshot_id']);
            if ($native === null || \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::hash((array)$row['computed']) !== \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::hash((array)$native['snapshot_json'])) throw new TaxReturnException('nonprofit_dppo_stored_proof_invalid','Finální přiznání504 vyžaduje úplný shodný nativní snapshot.',409);
            \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStoredProof::verify($native['snapshot_json'],$native['source_manifest'],$native['xml_content']);
        }
        $stored = is_array($row['computed'] ?? null) ? (array) $row['computed'] : [];
        if ($row['status'] === 'final' && $type !== 'po' && !is_array($stored['computed'] ?? null)) {
            throw new TaxReturnException('final_snapshot_required', 'Finální přiznání nemá uložený výpočet. Vraťte ho do rozpracovaného stavu, ověřte a znovu finalizujte.', 409);
        }
        $computation = $row['status'] === 'final' && isset($stored['computed'])
            ? [
                'result' => (array) $stored['computed'],
                'podklady' => (array) ($stored['podklady'] ?? []),
                'warnings' => (array) ($stored['warnings'] ?? []),
            ]
            : ($tolerateInvalidInputs
                ? $this->computeDraft($supplierId, $year, $type, (array) $row['inputs'], $variant, $seq)[0]
                : $this->compute($supplierId, $year, $type, (array) $row['inputs'], $variant, variantSeq: $seq));
        if ($row['status'] !== 'final' && $variant === 'radne') {
            $computation['warnings'] = array_values(array_unique(array_merge($computation['warnings'], self::paidAdvancesMismatchWarnings(
                $this->resolvePaidAdvances($supplierId, $year, $type, (array) $row['inputs'])['mismatch'],
            ))));
        }
        if ($native !== null) {
            array_push($computation['warnings'], ...DppoReturnCalculator::storedReturnWarnings($computation['podklady'], (string) $native['xml_content']));
        }

        if ($type === 'po' && $row['status'] === 'final'
            && ($row['final_snapshot_id'] === null || $this->returns->snapshot($supplierId, (int) $row['final_snapshot_id']) === null)) {
            if ($this->isNonprofit($supplierId,$year,$type)) throw new TaxReturnException('nonprofit_dppo_stored_proof_invalid','Finální504 nelze rekonstruovat bez původního nativního důkazu.',409);
            $computation = $this->legacyDppoComputation($supplierId, $year, $row, $variant);
        }

        // Předfinalizační kontrola (E10): u finálního přiznání vrať uložený snapshot,
        // u draftu ji spočítej živě, aby FE panel ukázal aktuální stav před finalizací.
        $prefinalize = null;
        if ($row['status'] === 'final' && isset($row['computed']['prefinalize_check'])) {
            $prefinalize = $row['computed']['prefinalize_check'];
        } else {
            $prefinalize = $this->preFinalizeChecks->run($supplierId, $year, $type, (array) $row['inputs'], $computation);
        }

        $booksAssessment = $type === 'po' && $row['status'] === 'final'
            ? (new DppoBooksFingerprint($this->db))->assess($supplierId, $year, $row['books_fingerprint'] ?? null,
                is_array($row['computed']) ? $row['computed'] : [], (array) $row['inputs'])
            : null;

        // Finální přiznání drží částky, se kterými bylo spočítané; pozdější podání je nemění.
        $storedBlock = $row['status'] === 'final' ? (array) ($computation['result']['amendment'] ?? []) : [];
        $lastKnown = match (true) {
            $variant !== 'dodatecne' => [],
            $storedBlock !== [] => ['tax' => $storedBlock['last_known_tax'] ?? null, 'loss' => $storedBlock['last_known_loss'] ?? null],
            default => $computation['last_known'] ?? [],
        };

        return [
            'return' => $this->publicRow($row),
            'form_code' => $type === 'po' ? 'dppdp9' : 'dpfdp7',
            'variant' => $variant,
            'variant_seq' => $seq,
            'available_variants' => $this->returns->listVariants($supplierId, $year, $type),
            'last_known_tax_suggested' => $lastKnown['tax'] ?? null,
            'last_known_loss_suggested' => $lastKnown['loss'] ?? null,
            // Finalizované DPPO: odpovídá účetnictví období ještě stavu při finalizaci?
            // null = nelze posoudit (koncept, DPFO, finalizace bez otisku i bez uloženého VH).
            // Důvod a u přiznání bez otisku rozdíl VH viz books_current_reason / books_vh.
            'books_current' => $booksAssessment['current'] ?? null,
            'books_current_reason' => $booksAssessment['reason'] ?? null,
            'books_vh' => isset($booksAssessment['vh_difference']) ? [
                'stored' => $booksAssessment['stored_vh'],
                'current' => $booksAssessment['current_vh'],
                'difference' => $booksAssessment['vh_difference'],
            ] : null,
            // Rodná čísla rodiny jen maskovaná (H28) — i u starších finálních přiznání,
            // jejichž uložený výpočet je ještě nese otevřeně.
            'computed' => $this->familyIdentifiers->maskResult($computation['result']),
            'podklady' => $this->familyIdentifiers->maskPodklady($computation['podklady']),
            'warnings' => $computation['warnings'],
            'tax_losses' => $this->losses->card($supplierId, $year, $type),
            'prefinalize_check' => $prefinalize,
            'snapshot' => $row['final_snapshot_id'] !== null
                ? $this->snapshotMetadata($supplierId, (int) $row['final_snapshot_id'])
                : null,
            'constants_year' => $type === 'po' ? TaxPeriodShape::constantsYear((new \MyInvoice\Repository\AccountingPeriodRepository($this->db))->findByYear($supplierId, $year), $year) : $year,
            // Uložené vstupy, které zneplatnila pozdější změna jinde: `computed` je bez nich, tedy předběžný.
            ...isset($computation['podklady']['nonprofit_calculation']) ? [
                'preliminary' => ($computation['podklady']['invalid_inputs'] ?? []) !== [],
                'invalid_inputs' => $computation['podklady']['invalid_inputs'] ?? [],
            ] : [],
            ...isset($computation['podklady']['nonprofit_calculation']) ? ['nonprofit_filing_proof_hash' => $computation['podklady']['nonprofit_calculation']['filing_proof_hash']] : [],
        ];
    }

    /**
     * Lehký náhled doplatku/přeplatku pro dashboard „Akce pro tebe" (Epic #48/DPPO
     * reminder) — stejná matematika jako {@see getReturn()} (vč. tichého auto-párování
     * záloh dle účtu FÚ u řádného přiznání), ale BEZ prefinalizační kontroly (na
     * dashboardu není potřeba, ušetří pár dotazů navíc) a BEZ vytvoření prázdného
     * draftu, když přiznání pro daný rok ještě vůbec nezaložili — čistě čtecí náhled.
     *
     * Finalizované přiznání čte přímo uložený `computed` snapshot (bez recompute);
     * draft se přepočítá živě z aktuálních účetních dat (stejné číslo jako na
     * /reports/income-tax).
     *
     * Bez `$sideEffects` (API token) se zálohy nepárují a zaplacené se doplní jen v paměti.
     *
     * @return array{balance_due: float, filing_deadline_input: string, status: string}|null
     *   null = přiznání pro daný rok/typ ještě neexistuje (nic k zobrazení)
     */
    public function balanceDuePreview(int $supplierId, int $year, string $type, bool $sideEffects = true): ?array
    {
        $this->assertType($type);
        $row = $this->returns->find($supplierId, $year, $type, 'radne', 1);
        if ($row === null) {
            return null;
        }
        $this->assertAccountingDecree($supplierId, $year, $type);
        if ($row['status'] === 'final') {
            $result = (array) ($row['computed']['computed'] ?? []);
            return [
                'balance_due' => round((float) ($result['balance_due'] ?? 0), 2),
                'filing_deadline_input' => trim((string) ($row['inputs']['filing_deadline'] ?? '')),
                'status' => 'final',
            ];
        }

        if ($sideEffects) {
            $this->autoMatchAdvancesQuietly($supplierId, $year, $type);
            $row = $this->returns->find($supplierId, $year, $type, 'radne', 1) ?? $row;
        }
        $inputs = (array) $row['inputs'];
        if (!$sideEffects) {
            $inputs = $this->resolvePaidAdvances($supplierId, $year, $type, $inputs)['inputs'];
        }
        $computation = $this->compute($supplierId, $year, $type, $inputs, 'radne');
        return [
            'balance_due' => round((float) ($computation['result']['balance_due'] ?? 0), 2),
            'filing_deadline_input' => trim((string) ($row['inputs']['filing_deadline'] ?? '')),
            'status' => 'draft',
        ];
    }

    /**
     * Výpočet pro peněžní predikci bez zakládání draftu a bez automatického párování záloh.
     * U rozpracovaného DPPO zahrnuje také dosud nezaúčtované závěrkové projekce.
     * @return array{balance_due:float,filing_deadline_input:string,status:string}|null
     */
    public function balanceDueReadOnly(int $supplierId, int $year, string $type): ?array
    {
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $row = $this->returns->find($supplierId, $year, $type, 'radne', 1);
        if ($row === null) {
            return null;
        }
        $this->assertAccountingDecree($supplierId, $year, $type);
        $result = $row['status'] === 'final'
            ? (array) ($row['computed']['computed'] ?? [])
            : $this->compute($supplierId, $year, $type,
                $this->resolvePaidAdvances($supplierId, $year, $type, (array) $row['inputs'])['inputs'], 'radne')['result'];
        $balanceDue = (float) ($result['balance_due'] ?? 0);
        $projection = $result['projection'] ?? null;
        if ($type === 'po' && $row['status'] === 'draft' && is_array($projection)
            && ($projection['is_projection'] ?? false) === true) {
            $balanceDue = (float) ($projection['projected_tax'] ?? 0)
                - (float) ($result['advances_paid'] ?? 0);
        }
        return [
            'balance_due' => round($balanceDue, 2),
            'filing_deadline_input' => trim((string) ($row['inputs']['filing_deadline'] ?? '')),
            'status' => (string) $row['status'],
        ];
    }

    /**
     * Náhled řádného přiznání jen ke čtení: stejný výpočet jako {@see getReturn()} nad
     * uloženými ručními vstupy (úpravy §23–§25, ztráta, dary, slevy), ale bez založení
     * draftu a bez párování záloh s bankou. getReturn před výpočtem doplní do PRÁZDNÉHO
     * pole zaplacených záloh jisté (exact) spárované zálohy z evidence; tady se totéž
     * udělá jen v paměti, aby čísla seděla se stránkou náhledu. Finalizované přiznání
     * vrací uložený výpočet.
     *
     * @return array{status:'none'|'draft'|'final', result:array<string,mixed>, podklady:array<string,mixed>,
     *     advances_source:'return'|'schedules'|'none', advances_mismatch:array<string,array{return:float,evidence:float}>}
     */
    public function previewReadOnly(int $supplierId, int $year, string $type): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type);
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $row = $this->returns->find($supplierId, $year, $type, 'radne', 1);
        $stored = $row !== null && is_array($row['computed'] ?? null) ? (array) $row['computed'] : [];
        if ($row !== null && $row['status'] === 'final' && is_array($stored['computed'] ?? null)) {
            $paid = (float) ($stored['computed']['advances_paid'] ?? 0);
            return [
                'status' => 'final',
                'result' => $this->familyIdentifiers->maskResult((array) $stored['computed']),
                'podklady' => $this->familyIdentifiers->maskPodklady((array) ($stored['podklady'] ?? [])),
                'advances_source' => $paid > 0 ? 'return' : 'none',
                'advances_mismatch' => [],
            ];
        }

        $read = $this->readOnlyInputs($supplierId, $year, $type);
        $computation = $this->compute($supplierId, $year, $type, $read['inputs'], 'radne');

        return [
            'status' => $read['status'],
            'result' => $this->familyIdentifiers->maskResult($computation['result']),
            'podklady' => $this->familyIdentifiers->maskPodklady($computation['podklady']),
            'advances_source' => $read['advances_source'],
            'advances_mismatch' => $read['advances_mismatch'],
        ];
    }

    /**
     * Ruční vstupy řádného přiznání tak, jak s nimi počítá náhled jen ke čtení: uložené
     * vstupy a do PRÁZDNÉHO pole zaplacených záloh na daň jisté spárované zálohy z evidence
     * § 38a (jen v paměti, nic se neukládá). Sdílí ho {@see previewReadOnly()} a odhad daně
     * daňové evidence, aby oba počítaly se stejnými zálohami.
     *
     * @return array{inputs:array<string,mixed>, status:'none'|'draft'|'final', advances_source:'return'|'schedules'|'none',
     *     advances_sources:array<string,string>, advances_mismatch:array<string,array{return:float,evidence:float}>}
     */
    public function readOnlyInputs(int $supplierId, int $year, string $type): array
    {
        $this->assertType($type);
        $row = $this->returns->find($supplierId, $year, $type, 'radne', 1);
        $inputs = $row !== null ? (array) $row['inputs'] : [];
        if ($row !== null && $row['status'] !== 'draft') {
            return [
                'inputs' => $inputs,
                'status' => (string) $row['status'],
                'advances_source' => (float) ($inputs['tax_paid_advances'] ?? 0) > 0.0 ? 'return' : 'none',
                'advances_sources' => [],
                'advances_mismatch' => [],
            ];
        }
        $resolved = $this->resolvePaidAdvances($supplierId, $year, $type, $inputs);

        return [
            'inputs' => $resolved['inputs'],
            'status' => $row === null ? 'none' : (string) $row['status'],
            'advances_source' => $resolved['sources']['tax'] ?? 'none',
            'advances_sources' => $resolved['sources'],
            'advances_mismatch' => $resolved['mismatch'],
        ];
    }

    /**
     * Uloží ruční vstupy (draft, CAS na row_version). Vrací aktualizovaný stav.
     *
     * @param array<string,mixed> $inputs
     * @return array<string,mixed>
     */
    public function saveInputs(int $supplierId, int $year, string $type, array $inputs, int $expectedRowVersion, ?int $userId, string $variant = 'radne', int $variantSeq = 1, bool $partial = false): array
    {
        return \MyInvoice\Infrastructure\Database\TransactionFailure::retrying($this->db->pdo(), fn (): array => $this->saveInputsOnce($supplierId, $year, $type, $inputs, $expectedRowVersion, $userId, $variant, $variantSeq, $partial));
    }

    private function saveInputsOnce(int $supplierId, int $year, string $type, array $inputs, int $expectedRowVersion, ?int $userId, string $variant = 'radne', int $variantSeq = 1, bool $partial = false): array
    {
        if ($type === 'po' && (new AccountingDecreeService($this->db))->forYear($supplierId, $year) === '504') {
            return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $year, $type, $inputs, $expectedRowVersion, $userId, $variant, $variantSeq, $partial): array {
                (new \MyInvoice\Service\Property\Payments\PaymentLocks($this->db))->acquire($supplierId);
                return $this->saveInputsInTransaction($supplierId, $year, $type, $inputs, $expectedRowVersion, $userId, $variant, $variantSeq, $partial);
            });
        }
        return $this->saveInputsInTransaction($supplierId, $year, $type, $inputs, $expectedRowVersion, $userId, $variant, $variantSeq, $partial);
    }

    public function changeStatementPdf(int $supplierId, int $year, string $variant, int $seq, int $version, int $userId, ?string $pdf): array
    {
        $this->assertAccountingDecree($supplierId, $year, 'po');
        $this->assertSupplierType($supplierId, 'po');
        $this->assertVariant($variant);
        $metadata = $pdf === null ? null : DppoStatementPdf::inspect($pdf);
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $year, $variant, $seq, $version, $userId, $pdf, $metadata): array {
            if ($this->isNonprofit($supplierId, $year, 'po')) {
                (new \MyInvoice\Service\Property\Payments\PaymentLocks($this->db))->acquire($supplierId);
            }
            $row = $this->returns->find($supplierId, $year, 'po', $variant, $seq, true);
            if ($row === null || (int) $row['row_version'] !== $version) {
                throw new TaxReturnException('version_conflict', 'Načtěte znovu aktuální verzi přiznání.', 409);
            }
            if ($row['status'] !== 'draft') {
                throw new TaxReturnException('return_finalized', 'Přílohu lze změnit jen u rozpracovaného přiznání.', 409);
            }
            $inputs = $row['inputs'];
            if ($metadata === null) {
                unset($inputs['statement_pdf']);
            } else {
                $inputs['statement_pdf'] = $metadata;
            }
            if (!$this->returns->setStatementPdf($supplierId, (int) $row['id'], $version, $inputs, $pdf)) {
                throw new TaxReturnException('version_conflict', 'Přiznání se změnilo. Načtěte ho znovu.', 409);
            }
            return $this->getReturn($supplierId, $year, 'po', $userId, $variant, $seq, false, tolerateInvalidInputs: true);
        });
    }

    public function downloadStatementPdf(int $supplierId, int $year, string $variant, int $seq): array
    {
        $this->assertVariant($variant);
        $row = $this->returns->find($supplierId, $year, 'po', $variant, $seq);
        if (!isset($row['inputs']['statement_pdf'])) {
            throw new TaxReturnException('statement_pdf_missing', 'Vlastní PDF není přiloženo.', 404);
        }
        return DppoStatementPdf::attachment($year, $this->returns->statementPdf($supplierId, $year, $variant, $seq), $row['inputs']['statement_pdf']);
    }

    private function saveInputsInTransaction(int $supplierId, int $year, string $type, array $inputs, int $expectedRowVersion, ?int $userId, string $variant, int $variantSeq, bool $partial): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type);
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $this->assertVariant($variant);
        $nonprofit = $this->isNonprofit($supplierId, $year, $type);
        $seq = $this->resolveSeq($supplierId, $year, $type, $variant, $variantSeq);
        $existing = $this->returns->find($supplierId, $year, $type, $variant, $seq);
        // Před sloučením s uloženými vstupy: posuzuje se jen to, co přišlo teď.
        self::assertInputsStorable($type, $inputs, $nonprofit, $variant, (array) ($existing['inputs'] ?? []));
        if ($partial) {
            unset($inputs['filed_source']);
            $inputs = self::mergeStoredInputs(
                $existing !== null ? (array) ($existing['inputs'] ?? []) : $this->inheritedInputs($supplierId, $year, $type, $variant, $seq),
                $inputs,
            );
        }
        $clean = $this->sanitizeInputs($type, $inputs, $variant);
        if ($type === 'po' && isset($existing['inputs']['statement_pdf'])) {
            $clean['statement_pdf'] = $existing['inputs']['statement_pdf'];
        }
        if ($type === 'po') {
            // Den vzniku se uloží s přiznáním: záznam z ARES se po čase maže a typ přiznání by se bez něj vrátil na A.
            $returnType = $this->dppoReturnType($supplierId, $year, (array) ($existing['inputs'] ?? []), $variant);
            if ($returnType['first_period'] && $returnType['founded_on'] !== null) $clean['founded_on'] = $returnType['founded_on'];
        }
        if ($nonprofit) {
            if (($userId ?? 0) <= 0) throw new TaxReturnException('nonprofit_dppo_session_required', 'Přiznání 504 vyžaduje oprávněnou uživatelskou relaci.', 403);
            $clean['puz_to_registry'] = false;
            $this->assertNoNewInvalidInputs($supplierId, $year, $type, $clean, (array) ($existing['inputs'] ?? []), $variant);
        }

        if ($existing === null) {
            if ($expectedRowVersion !== 0) {
                throw new TaxReturnException('version_conflict', 'Přiznání bylo mezitím založeno jinde — načtěte znovu.', 409);
            }
            $this->returns->create($supplierId, $year, $type, $clean, $userId, $variant, $seq);
            return $this->getReturn($supplierId, $year, $type, $userId, $variant, $seq, tolerateInvalidInputs: true);
        }
        if ($existing['status'] === 'final') {
            throw new TaxReturnException('return_finalized', 'Přiznání je uzamčené (finální). Nejprve ho vraťte do rozpracovaného stavu.', 409);
        }
        $updated = $this->returns->updateInputs($supplierId, $year, $type, $clean, $expectedRowVersion, $variant, $seq);
        if ($updated === null) {
            throw new TaxReturnException('version_conflict', 'Přiznání bylo mezitím změněno (jiná verze) — načtěte znovu.', 409);
        }
        return $this->getReturn($supplierId, $year, $type, $userId, $variant, $seq, tolerateInvalidInputs: true);
    }

    /**
     * Částečný update vstupů (issue #113, PUT .../inputs): vynechaný klíč drží uloženou
     * hodnotu, vnořené objekty (s6_employment, s9_rental, …) se slučují po klíčích,
     * seznamy položek poslané v těle nahrazují celé. Převzetí podání (FiledDppoImporter)
     * dál přepisuje celé vstupy — sám si skládá úplnou sadu.
     *
     * `s10_items` a starší souhrn `s10_other` tvoří jeden oddíl: poslaný jeden z nich bez
     * druhého nahrazuje celý § 10. Jinak by se souhrn přičetl k uloženým položkám znovu
     * (opakované PUT staršího klienta se jen souhrnem by ho započítalo dvakrát).
     *
     * @param array<string,mixed> $stored
     * @param array<string,mixed> $sent
     * @return array<string,mixed>
     */
    private static function mergeStoredInputs(array $stored, array $sent): array
    {
        // Prázdný objekt oddílu nemění nic, JSON `{}` je tu k nerozeznání od prázdného seznamu.
        foreach (['s6_employment', 's8_capital', 's9_rental', 's10_other'] as $section) {
            if (($sent[$section] ?? null) === []) {
                unset($sent[$section]);
            }
        }
        if (array_key_exists('s10_items', $sent) && !array_key_exists('s10_other', $sent)) {
            unset($stored['s10_other']);
        }
        if (array_key_exists('s10_other', $sent) && !array_key_exists('s10_items', $sent)) {
            unset($stored['s10_items']);
        }
        foreach ($sent as $key => $value) {
            if (is_array($value) && !array_is_list($value) && is_array($stored[$key] ?? null) && !array_is_list($stored[$key])) {
                $stored[$key] = array_replace($stored[$key], $value);
            } else {
                $stored[$key] = $value;
            }
        }
        return $stored;
    }

    /**
     * Zmrazí přiznání: uloží snapshot vypočtených řádků, status → final.
     *
     * @return array<string,mixed>
     */
    /**
     * Ruční zaevidování daňové ztráty z let před MyÚčtem (karta Daňové ztráty přiznání roku
     * `$year`). Vrací aktualizovanou kartu ztrát pro tento rok.
     *
     * @param array<string,mixed> $body origin_year, amount, applied_before, applied_until_year, starts_on, ends_on
     * @return array<string,mixed>
     */
    public function registerOpeningLoss(int $supplierId, int $year, string $type, int $originYear, array $body): array
    {
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        if (FiscalPeriodKey::compare($originYear, $year) >= 0) {
            throw new TaxReturnException('loss_opening_invalid', 'Ručně se eviduje ztráta z let před přiznáním (rok vzniku před rokem ' . FiscalPeriodKey::label($year) . ').', 422);
        }
        foreach (['amount' => self::LOSS_NEGATIVE, 'applied_before' => StorableAmount::NEGATIVE] as $field => $negativeMessage) {
            $error = StorableAmount::error($body[$field] ?? null, $negativeMessage, tooLarge: StorableAmount::LOSS_TOO_LARGE, max: StorableAmount::MAX_COLUMN);
            if ($error !== null) {
                throw new TaxReturnException('loss_opening_invalid', self::INVALID_OPENING_LOSS, 422, fields: [$field => $error]);
            }
        }
        $starts = $body['starts_on'] ?? null;
        $ends = $body['ends_on'] ?? null;
        $calendarYear = IsoDate::isBlank($starts) && IsoDate::isBlank($ends);
        if (!$calendarYear && !(is_string($starts) && IsoDate::isValid($starts) && is_string($ends) && IsoDate::isValid($ends))) {
            throw new TaxReturnException('loss_opening_invalid', self::INVALID_OPENING_LOSS_PERIOD, 422);
        }
        $until = $body['applied_until_year'] ?? null;
        if ($until === '') {
            $until = null;
        }
        if ($until !== null && preg_match('/^\d{4}[2-9]?$/D', is_int($until) || is_string($until) ? (string) $until : '') !== 1) {
            throw new TaxReturnException('loss_opening_invalid', self::INVALID_OPENING_LOSS_YEAR, 422);
        }
        $this->losses->registerOpening(
            $supplierId,
            $type,
            $originYear,
            (float) ($body['amount'] ?? 0),
            (float) ($body['applied_before'] ?? 0),
            $until === null ? null : (int) $until,
            $calendarYear ? null : $starts,
            $calendarYear ? null : $ends,
        );
        return $this->losses->card($supplierId, $year, $type);
    }

    /** @return array<string,mixed> aktualizovaná karta ztrát roku `$year` */
    public function deleteOpeningLoss(int $supplierId, int $year, string $type, int $originYear): array
    {
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $this->losses->deleteOpening($supplierId, $type, $originYear);
        return $this->losses->card($supplierId, $year, $type);
    }

    public function finalize(int $supplierId, int $year, string $type, int $expectedRowVersion, ?int $userId, string $variant = 'radne', int $variantSeq = 1, ?string $expectedNonprofitFilingProofHash = null): array
    {
        return $this->oneAtATime(fn (): array => $this->finalizeOnce($supplierId, $year, $type, $expectedRowVersion, $userId, $variant, $variantSeq, $expectedNonprofitFilingProofHash));
    }

    /**
     * Uzamčení a znovuotevření přiznání běží v instalaci po jednom. Zamykací čtení ztrát firmy, která žádnou nemá,
     * drží v InnoDB mezeru indexu i pro ostatní firmy; souběžná uzamčení by se vyřazovala deadlockem, dokud by
     * nevyčerpala opakování. Když se zámek nedočká, akce proběhne bez něj a chrání ji dál jen opakování.
     *
     * @template T
     * @param callable():T $operation
     * @return T
     */
    private function oneAtATime(callable $operation): mixed
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) return $operation();
        $name = \MyInvoice\Infrastructure\Database\NamedLockName::for($this->db, 'tax_return_lock');
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 20)');
        $lock->execute([$name]);
        $held = (int) $lock->fetchColumn() === 1;
        $lock->closeCursor();
        try {
            return \MyInvoice\Infrastructure\Database\TransactionFailure::retrying($pdo, $operation);
        } finally {
            if ($held) $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    private function finalizeOnce(int $supplierId, int $year, string $type, int $expectedRowVersion, ?int $userId, string $variant = 'radne', int $variantSeq = 1, ?string $expectedNonprofitFilingProofHash = null): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type, Dppo504CapabilityService::FINALIZE);
        if ($type === 'po' && (new AccountingDecreeService($this->db))->forYear($supplierId, $year) === '504') {
            return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $year, $type, $expectedRowVersion, $userId, $variant, $variantSeq, $expectedNonprofitFilingProofHash): array {
                (new \MyInvoice\Service\Property\Payments\PaymentLocks($this->db))->acquire($supplierId);
                return $this->finalizeInTransaction($supplierId, $year, $type, $expectedRowVersion, $userId, $variant, $variantSeq, $expectedNonprofitFilingProofHash);
            });
        }
        if (!$this->db->pdo()->inTransaction()) $this->db->pdo()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(fn (): array =>
            $this->finalizeInTransaction($supplierId, $year, $type, $expectedRowVersion, $userId, $variant, $variantSeq)
        );
    }

    private function finalizeInTransaction(int $supplierId, int $year, string $type, int $expectedRowVersion, ?int $userId, string $variant, int $variantSeq, ?string $expectedNonprofitFilingProofHash = null): array
    {
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $this->assertVariant($variant);
        $this->losses->lockNativeContext($supplierId, $type);
        $seq = $this->resolveSeq($supplierId, $year, $type, $variant, $variantSeq);
        $row = $this->returns->find($supplierId, $year, $type, $variant, $seq, true);
        if ($row === null) {
            $row = $this->returns->create($supplierId, $year, $type, $this->inheritedInputs($supplierId, $year, $type, $variant, $seq), $userId, $variant, $seq);
            $expectedRowVersion = (int) $row['row_version'];
        }
        if ($row['status'] === 'final') {
            throw new TaxReturnException('already_final', 'Přiznání je již finální.', 409);
        }
        $computation = $this->compute($supplierId, $year, $type, (array) $row['inputs'], $variant, lockConstants: true, variantSeq: $seq);
        $nonprofit = isset($computation['podklady']['nonprofit_calculation']);
        if ($nonprofit && (($userId ?? 0) <= 0 || !is_string($expectedNonprofitFilingProofHash) || !hash_equals($computation['podklady']['nonprofit_calculation']['filing_proof_hash'], $expectedNonprofitFilingProofHash))) {
            throw new TaxReturnException('nonprofit_dppo_filing_proof_changed', 'Podklady přiznání se změnily. Načtěte výpočet a znovu potvrďte jeho aktuální důkaz.', 409);
        }
        $lastBefore = $this->returns->findLastFinalized($supplierId, $year, $type, null, true);
        $previousOwnerId = $lastBefore === null ? null : (int) $lastBefore['id'];
        [$candidateYearLoss, $candidateLoss] = $this->lossFigures($type, $computation['result']);
        $candidatePlan = $this->losses->allocationPlan($supplierId, $type, $year, $candidateLoss, $previousOwnerId, (int) $row['id']);
        $this->losses->assertExact($candidatePlan);
        if(isset($computation['podklady']['nonprofit_calculation']))DppoLossAppendix::assertPlan($computation['podklady']['nonprofit_calculation']['data']['loss_appendix'],$candidatePlan,$candidateYearLoss);
        $preFinalize = $this->preFinalizeChecks->run($supplierId, $year, $type, (array) $row['inputs'], $computation);
        if (($preFinalize['can_finalize'] ?? true) !== true) {
            $blocking = array_values(array_filter($preFinalize['checks'], static fn (array $c): bool =>
                ($c['severity'] ?? '') === PreFinalizeCheckService::BLOCKING && !($c['ok'] ?? false)));
            throw new TaxReturnException('prefinalize_blocked', self::blockingMessage($blocking), 422);
        }
        $snapshot = [
            'computed' => $computation['result'],
            'podklady' => $computation['podklady'],
            'warnings' => $computation['warnings'],
            // E10: předfinalizační kontrolní checklist uložený spolu se snapshotem přiznání.
            'prefinalize_check' => PreFinalizeCheckService::stored($preFinalize),
            'finalized_year' => $year,
            'variant' => $variant,
            'variant_seq' => $seq,
        ];
        $snapshotXml = null;
        $businessErrors = [];
        if ($type === 'fo') {
            $businessErrors = $this->dpfoBusinessValidator->validate($computation['result'], $computation['podklady']);
            $supplier = $this->loadSupplier($supplierId);
            // Finalizace probíhá PRÁVĚ TEĎ (finalized_at = NOW() níže) — zastoupení
            // se čte k dnešku, ne k datu žádného předchozího řádku.
            $meta = ['verze_sw' => $this->loadAppVersion() ?? '0']
                + $this->amendmentXmlMeta($type, $variant, $computation['result'])
                + $this->representationMeta($supplierId, null)
                + $this->dpfoNetTurnoverMeta($supplierId, $year, $computation['podklady']);
            // Rodná čísla rodiny jsou náležitostí podání: odhalí se jen pro sestavení XML,
            // uložený výpočet (snapshot níže) je nese dál jen maskovaná (H28).
            $built = $this->dpfoXml->build(
                $supplier,
                $year,
                $this->familyIdentifiers->withFilingIdentifiers($supplierId, $year, $computation['result']),
                $meta,
                $this->dpfoStatementAppendix($supplierId, $year, $computation['podklady']),
            );
            $snapshotXml = $built['xml'];
            $snapshot['warnings'] = array_values(array_unique(array_merge($snapshot['warnings'], $built['warnings'])));
            $xsd = $this->xmlValidator->validate($snapshotXml, 'dpfdp7');
        } else {
            $built = $this->buildDppoXml($supplierId, $year, (array) $row['inputs'], $computation, $variant, $seq);
            $snapshotXml = $built['xml'];
            $snapshot['warnings'] = array_values(array_unique($built['warnings']));
            $xsd = $this->xmlValidator->validate($snapshotXml, 'dppdp9');
        }
        $snapshot['xml_validation'] = $xsd;
        if ($nonprofit && $xsd['status'] !== 'passed') throw new TaxReturnException('nonprofit_dppo_xml_invalid', 'Nativní přiznání 504 musí projít úplnou kontrolou XSD.', 422);
        $validationErrors = array_merge($businessErrors, (array) $xsd['errors']);
        $snapshot['warnings'] = array_values(array_unique(array_merge(
            $snapshot['warnings'],
            $businessErrors,
            $xsd['status'] === 'passed' ? [] : ['Kontrola XSD: ' . ($xsd['errors'] !== []
                ? implode(' ', $xsd['errors'])
                : 'Schéma není dostupné, XML před podáním ověřte v portálu EPO.')],
        )));
        $effectiveResult = $computation['result'];
        $effectiveReturnId = (int) ($row['id'] ?? 0) ?: null;
        if ($lastBefore !== null && $this->variantPosition((string) $lastBefore['variant'], (int) $lastBefore['variant_seq'])
            > $this->variantPosition($variant, $seq)) {
            $previousSnapshot = (array) ($lastBefore['computed'] ?? []);
            $effectiveResult = (array) ($previousSnapshot['computed'] ?? []);
            $effectiveReturnId = (int) ($lastBefore['id'] ?? 0) ?: null;
        }
        $nonprofitEffective = $nonprofit && $effectiveReturnId === (int) $row['id'];
        if ($nonprofitEffective) {
            (new \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingsService($this->db))->preparePeriodReplacement($supplierId, (int) $computation['podklady']['period']['id'], (int) $userId, 'finalize-' . $row['id'] . '-' . $expectedRowVersion);
        }
        if ($nonprofit) \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStoredProof::verify($snapshot, $computation['podklady']['source_manifest'], $snapshotXml);
        [$yearLoss, $appliedLoss] = $this->lossFigures($type, $effectiveResult);
        try {
            $this->losses->assertLossAmountCanBeSet($supplierId, $type, $year, $yearLoss);
        } catch (\DomainException $e) {
            throw new TaxReturnException('loss_already_applied', $e->getMessage(), 409);
        }
        $effectiveChanged = $effectiveReturnId === (int) $row['id'];
        $effectivePlan = $effectiveChanged ? $candidatePlan
            : $this->losses->currentAllocationPlan($supplierId, $type, $year, $appliedLoss, $previousOwnerId);
        $originPeriod=$nonprofit?(array)($computation['podklady']['period']??[]):null;
        if ($effectiveChanged) $this->losses->reconcileExact($effectivePlan, $yearLoss, $originPeriod);
        $snapshotId = null;
        if ($snapshotXml !== null) {
            $snapshotId = $this->returns->createSnapshot(
                (int) $row['id'],
                $supplierId,
                $snapshot,
                (array) ($computation['podklady']['source_manifest'] ?? []),
                $snapshotXml,
                $businessErrors === [] && $xsd['status'] === 'passed' ? 'passed' : 'failed',
                $validationErrors,
                $userId ?? 0,
            );
        }
        $updated = $this->returns->finalize(
            $supplierId,
            $year,
            $type,
            $snapshot,
            $expectedRowVersion,
            $variant,
            $seq,
            $snapshotId,
            $userId,
            $type === 'po' ? (new DppoBooksFingerprint($this->db))->forYear($supplierId, $year) : null,
        );
        if ($updated === null) {
            throw new TaxReturnException('version_conflict', 'Přiznání bylo mezitím změněno — načtěte znovu.', 409);
        }
        $this->losses->assertPersistedPlan($effectivePlan);
        if ($nonprofitEffective) (new \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingsLedger($this->db))->registerFinal($supplierId, (int) $snapshotId, (int) $userId);

        if ($variant === 'radne') {
            // E9 — z finalizovaného řádného přiznání vygeneruj předpisy záloh na příští rok
            // (daň §38a / OSVČ soc.+zdrav.). Nikdy nesmí shodit finalizaci — best-effort.
            try {
                $this->advanceSchedules->generateFromReturn(
                    $supplierId, $year, $type, (int) ($row['id'] ?? 0) ?: null, $computation['result']
                );
            } catch (\Throwable $e) {
                // Předpisy záloh jsou pomůcka; selhání jejich generování neblokuje přiznání. Odvolaná transakce
                // (1020/1213) ale vzala i finalizaci, tu musí dostat vlastník transakce.
                if (\MyInvoice\Infrastructure\Database\TransactionFailure::aborted($e)) throw $e;
            }
        }

        return $this->getReturn($supplierId, $year, $type, $userId, $variant, $seq, tolerateInvalidInputs: true);
    }

    /**
     * E9 — ručně (re)vygeneruje předpisy záloh na PŘÍŠTÍ rok (year+1) z řádného přiznání
     * roku $year. #42: bere i DRAFT (nejen finalizované) a respektuje override rozhodnutím
     * FÚ, takže předpisy vzniknou i bez finalizace přiznání. @return array<string,int>
     */
    public function generateAdvanceSchedules(int $supplierId, int $year, string $type): array
    {
        $this->assertType($type);
        $counts = ['tax' => 0, 'social' => 0, 'health' => 0];
        foreach ($this->advanceSchedules->advanceYears($supplierId, $type, $year) as $periodYear) {
            foreach ($this->rebuildAdvancesForPeriod($supplierId, $periodYear, $type, true) as $kind => $count) {
                $counts[$kind] = ($counts[$kind] ?? 0) + $count;
            }
        }
        return $counts;
    }

    /**
     * E9/#42 — (re)vygeneruje předpisy záloh PRO rok $periodYear z řádného přiznání roku
     * $periodYear-1 (draft i final) a/nebo z override rozhodnutím FÚ. Umožní náhled a
     * párování záloh roku Y i bez finalizace přiznání roku Y-1. @return array<string,int>
     */
    public function generateAdvanceSchedulesForPeriod(int $supplierId, int $periodYear, string $type): array
    {
        $this->assertType($type);
        return $this->rebuildAdvancesForPeriod($supplierId, $periodYear, $type, true);
    }

    /**
     * Jádro generování předpisů pro $periodYear: predikce z ř. 340 posledního řádného
     * přiznání roku $periodYear-1 (draft/final, když existuje) + override rozhodnutím FÚ
     * (má přednost, žije nezávisle na finalizaci — #43/#42). Když není ani přiznání ani
     * override a $throwIfNoSource, hodí 409; jinak (přepočet po změně rozhodnutí) předpisy jen
     * vyprázdní a chyba přehledu pojistného nevadí. @return array<string,int>
     */
    private function rebuildAdvancesForPeriod(int $supplierId, int $periodYear, string $type, bool $throwIfNoSource): array
    {
        $sourceYear = $this->advanceSchedules->sourceYear($supplierId, $type, $periodYear);
        $row = $this->returns->find($supplierId, $sourceYear, $type, 'radne', 1);
        $override = $this->advanceSchedules->activeTaxOverride($supplierId, $type, $periodYear);
        if ($row === null && $override === null) {
            if ($throwIfNoSource) {
                throw new TaxReturnException(
                    'no_advance_source',
                    sprintf('Předpisy záloh na rok %s nelze vygenerovat — chybí řádné přiznání za rok %s i rozhodnutí FÚ o výši záloh.', FiscalPeriodKey::label($periodYear), FiscalPeriodKey::label($sourceYear)),
                    409,
                );
            }
            // Cleanup: nic ke generování → vyprázdni naplánované předpisy.
            $row = null;
        }
        $result = [];
        if ($row !== null) {
            $result = $row['status'] === 'final'
                ? (array) ($row['computed']['computed'] ?? [])
                : $this->compute($supplierId, $sourceYear, $type, (array) $row['inputs'], 'radne')['result'];
        }
        return $this->advanceSchedules->generateFromReturn(
            $supplierId, $sourceYear, $type, $row !== null ? ((int) ($row['id'] ?? 0) ?: null) : null, $result, !$throwIfNoSource, $periodYear
        );
    }

    /**
     * E9 — předpisy záloh za rok (period_year), volitelně jen daný typ. @return array<string,mixed>
     */
    public function advanceScheduleList(int $supplierId, int $periodYear, ?string $type = null, bool $sideEffects = true): array
    {
        if ($type !== null) {
            $this->assertType($type);
            // Karta záloh: spáruj reálné platby dle účtu FÚ automaticky (best-effort), ať
            // se zaplacené zálohy zobrazí bez ručního „Spárovat platby". Čtení přes API
            // token jen čte.
            if ($sideEffects) {
                $this->autoMatchAdvancesQuietly($supplierId, $periodYear, $type);
            }
        }
        return ['year' => $periodYear, 'schedules' => $this->advanceSchedules->listForYear($supplierId, $periodYear, $type)];
    }

    /**
     * Automatické párování záloh dle účtu FÚ (best-effort). Obalí {@see matchAdvancePayments()}
     * try/catch — párování je pomůcka a nikdy nesmí shodit náhled přiznání ani kartu záloh.
     */
    private function autoMatchAdvancesQuietly(int $supplierId, int $periodYear, string $type): void
    {
        $inTransaction = $this->db->pdo()->inTransaction();
        try {
            // Bez čekání: drží-li řádek uložení nebo finalizace, náhled se načte hned a platby spáruje další čtení.
            $this->matchAdvances($supplierId, $periodYear, $type, wait: false);
        } catch (\Throwable $e) {
            // Párování je pomůcka; jeho selhání nesmí ovlivnit načtení náhledu/karty. Odvolaná vnější transakce
            // (1020/1213, uložení přiznání 504) ale vzala i rozepsaný zápis, tu musí dostat její vlastník.
            if ($inTransaction && \MyInvoice\Infrastructure\Database\TransactionFailure::aborted($e)) throw $e;
        }
    }

    /**
     * E9 — spáruje bankovní platby s předpisy záloh za rok $periodYear a předvyplní
     * zaplacené zálohy do rozpracovaného přiznání téhož roku. @return array<string,mixed>
     */
    public function matchAdvancePayments(int $supplierId, int $periodYear, string $type): array
    {
        $this->assertType($type);
        return $this->matchAdvances($supplierId, $periodYear, $type, wait: true);
    }

    /** `$wait` = výslovný požadavek uživatele, false = párování při čtení. @return array<string,mixed> */
    private function matchAdvances(int $supplierId, int $periodYear, string $type, bool $wait): array
    {
        return $this->withReturnLock($supplierId, $periodYear, $type, function () use ($supplierId, $periodYear, $type, $wait): array {
            $result = $this->advanceSchedules->matchPayments($supplierId, $periodYear, $type, explicit: $wait);
            // F3 (adversariální review 2026-07): NEpřepisuje ruční hodnoty tiše — zapisuje jen
            // do prázdných polí; kde už je ruční vstup, vrátí ho v `skipped` jako návrh k ověření.
            $applied = $this->returns->applyAutoMatchedAdvancesIfEmpty($supplierId, $periodYear, $type, $result['totals'],
                earlierAutoValues: $this->earlierAutoAdvanceTotals($supplierId, $periodYear, $type));
            $result['applied'] = $applied['applied'];
            $result['skipped_existing'] = $applied['skipped'];
            $result['conflict'] = $applied['conflict'];
            $result['return_prefilled'] = $applied['applied'] !== [];
            return $result;
        }, $wait);
    }

    /**
     * Změna předpisů záloh a předvyplnění přiznání jako jedna akce: konflikt v druhé části nesmí nechat první část
     * uloženou. Řádek přiznání se zamyká první, stejně jako při uložení přiznání, které předpisy páruje až potom.
     *
     * @template T
     * @param callable():T $work
     * @param bool $wait false = drží-li řádek někdo jiný, skončí hned chybou 1205
     * @return T
     */
    private function withReturnLock(int $supplierId, int $year, string $type, callable $work, bool $wait = true): mixed
    {
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $year, $type, $work, $wait): mixed {
            $this->returns->lockRegular($supplierId, $year, $type, $wait);
            return $work();
        });
    }

    /** @return list<int> období, na která se z přiznání za rok odvozují zálohy */
    public function advanceYears(int $supplierId, int $year, string $type): array
    {
        $this->assertType($type);
        return $this->advanceSchedules->advanceYears($supplierId, $type, $year);
    }

    /**
     * Zálohy na daň roku $periodYear bez zápisu, pro sestavy ({@see TaxAdvanceScheduleService::taxAdvancesReadOnly()}).
     *
     * @param array<string,mixed> $computationResult výpočet přiznání za předchozí rok
     * @return list<array{due_date:string,amount:float,status:string}>
     */
    public function taxAdvancesReadOnly(int $supplierId, int $periodYear, string $type, array $computationResult): array
    {
        $this->assertType($type);
        return $this->advanceSchedules->taxAdvancesReadOnly($supplierId, $type, $periodYear, $computationResult);
    }

    /** E9 — nadcházející zálohy pro dashboard. @return array<string,mixed> */
    public function upcomingAdvances(int $supplierId, int $limit = 12): array
    {
        return ['items' => $this->advanceSchedules->upcoming($supplierId, $limit)];
    }

    // Pozn.: per-rok override metody (#43, advances/override singulár) byly odstraněny —
    // plně je nahradil id-based CRUD s rozsahem OD-DO (#46 níže).

    // ── #46 — rozhodnutí FÚ s rozsahem OD-DO: id-based CRUD napříč roky ─────────

    /**
     * E9/#46 — globální přehled rozhodnutí FÚ (§174) NAPŘÍČ ROKY + předpis placení záloh
     * napříč roky se stavem (zaplaceno/nezaplaceno/po splatnosti). Předpisy se před výpisem
     * auto-spárují s bankou (best-effort) pro každý rok, ať stav sedí bez ručního párování.
     * Čtení přes API token jen čte, stejně jako {@see advanceScheduleList()}.
     * @return array<string,mixed>
     */
    public function advanceOverridesOverview(int $supplierId, string $type, bool $sideEffects = true): array
    {
        $this->assertType($type);
        if ($sideEffects) {
            foreach ($this->advanceSchedules->scheduleYears($supplierId, $type) as $year) {
                $this->autoMatchAdvancesQuietly($supplierId, $year, $type);
            }
        }
        return [
            'overrides' => $this->advanceSchedules->listTaxOverrides($supplierId, $type),
            'schedules' => $this->advanceSchedules->listAllYears($supplierId, $type),
        ];
    }

    /**
     * E9/#46 — založí rozhodnutí FÚ s rozsahem OD-DO a přepočítá dotčené roky. Validaci
     * rozsahu/překryvu řeší doménová služba (hodí TaxReturnException). @return array<string,mixed>
     * @param array<string,mixed> $body
     */
    public function createAdvanceOverrideEntry(int $supplierId, string $type, array $body): array
    {
        $this->assertType($type);
        $decision = $this->advanceDecision($body);
        $result = $this->withAdvanceRebuild($supplierId, function () use ($supplierId, $type, $decision): array {
            $saved = $this->advanceSchedules->createTaxOverride($supplierId, $type, ...$decision);
            return ['override' => $saved] + $this->rebuildOverrideRanges($supplierId, $type, $saved);
        });
        return $this->advanceOverridesOverview($supplierId, $type) + $result;
    }

    /**
     * E9/#46 — upraví rozhodnutí FÚ a přepočítá dotčené roky (staré i nové rozsahy).
     * @param array<string,mixed> $body @return array<string,mixed>
     */
    public function updateAdvanceOverrideEntry(int $supplierId, string $type, int $id, array $body): array
    {
        $this->assertType($type);
        $result = $this->withAdvanceRebuild($supplierId, function () use ($supplierId, $type, $id, $body): array {
            $before = $this->findAdvanceDecision($supplierId, $type, $id);
            if ($before === null) {
                throw new TaxReturnException('override_not_found', 'Rozhodnutí FÚ nebylo nalezeno.', 404);
            }
            // Vynechaný klíč = uložená hodnota (issue #113); explicitní null zůstává nullem.
            $body += array_intersect_key(
                $before,
                array_flip(['effective_from', 'effective_to', 'amount', 'periodicity', 'note', 'source']),
            );
            $saved = $this->advanceSchedules->updateTaxOverride($supplierId, $id, ...$this->advanceDecision($body));
            // Přepočet zahodí ručně upravenou výši předpisů, změna poznámky ho proto nespustí.
            $schedule = static fn (array $decision): array => array_map(
                static fn (string $key): string => (string) ($decision[$key] ?? ''),
                ['effective_from', 'effective_to', 'amount', 'periodicity'],
            );
            return ['override' => $saved] + ($schedule($before) !== $schedule($saved)
                ? $this->rebuildOverrideRanges($supplierId, $type, $before, $saved)
                : $this->rebuildOverrideRanges($supplierId, $type));
        });
        return $this->advanceOverridesOverview($supplierId, $type) + $result;
    }

    /**
     * E9/#46 — smaže rozhodnutí FÚ dle id a přepočítá roky, které pokrývalo (zpět na predikci).
     * @return array<string,mixed>
     */
    public function deleteAdvanceOverrideEntry(int $supplierId, string $type, int $id): array
    {
        $this->assertType($type);
        $result = $this->withAdvanceRebuild($supplierId, function () use ($supplierId, $type, $id): array {
            $before = $this->findAdvanceDecision($supplierId, $type, $id);
            $deleted = $this->advanceSchedules->deleteTaxOverrideById($supplierId, $id);
            return ['deleted' => $deleted] + $this->rebuildOverrideRanges($supplierId, $type, ...($before === null ? [] : [$before]));
        });
        return $this->advanceOverridesOverview($supplierId, $type) + $result;
    }

    /**
     * Rozhodnutí podle id, null = neexistuje. Rozhodnutí druhého typu poplatníka se nesmí změnit ani smazat:
     * přepočetly by se předpisy typu z cesty a předpisy rozhodnutí by zůstaly staré.
     * @return array<string,mixed>|null
     */
    private function findAdvanceDecision(int $supplierId, string $type, int $id): ?array
    {
        $decision = $this->advanceSchedules->findTaxOverride($supplierId, $id);
        if ($decision !== null && $decision['taxpayer_type'] !== $type) {
            throw new TaxReturnException('override_not_found', 'Rozhodnutí FÚ nebylo nalezeno.', 404);
        }
        return $decision;
    }

    /**
     * Zápis rozhodnutí FÚ a přepočet předpisů jsou jedna transakce: skončí-li přepočet na zámku,
     * neuloží se ani rozhodnutí a celou akci jde zopakovat.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    private function withAdvanceRebuild(int $supplierId, callable $work): mixed
    {
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $work): mixed {
            $lock = $this->db->pdo()->prepare('SELECT id FROM supplier WHERE id = ? FOR UPDATE');
            $lock->execute([$supplierId]);
            $lock->fetchColumn();
            return $work();
        });
    }

    /**
     * Přepočítá předpisy pro každé zdaňovací období, které rozsah rozhodnutí protíná; u PO
     * s hospodářským rokem patří datum k roku, ve kterém období začalo
     * (best-effort — přepočet je pomůcka, nesmí shodit zápis rozhodnutí; výjimkou je souběh,
     * viz {@see withAdvanceRebuild()}). Rok, který spočítat nejde, zůstane beze změny a vrátí se
     * i s důvodem v `failed_years`; zopakuje ho {@see generateAdvanceSchedulesForPeriod()}.
     *
     * Konec účinnosti může být libovolně daleko (9999-12-31), každý rok stojí jeden přepočet v transakci se
     * zámkem firmy. Nové předpisy proto vzniknou jen pro roky, které jde otevřít ({@see MIN_YEAR}, {@see MAX_YEAR}),
     * a pro první rok rozhodnutí jako u otevřeného konce. Roky, které už předpisy mají, se přepočtou všechny
     * až do konce účinnosti, u otevřeného konce bez omezení. Jinak by po změně nebo smazání rozhodnutí zůstaly staré.
     * @param array<string,mixed> ...$overrides stará i nová podoba rozhodnutí, společné roky se přepočtou jednou
     * @return array{recalculated_years:list<int>, failed_years:list<array{year:int,code:string,message:string}>}
     */
    private function rebuildOverrideRanges(int $supplierId, string $type, array ...$overrides): array
    {
        $years = array_unique(array_merge([], ...array_map(fn (array $o): array => $this->overrideYears($supplierId, $type, $o), $overrides)));
        sort($years);
        $done = $failed = [];
        foreach ($years as $year) {
            try {
                // Vlastní savepoint: spolknutá chyba nesmí nechat předpisy roku přepsané jen zčásti.
                (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(
                    fn (): array => $this->rebuildAdvancesForPeriod($supplierId, $year, $type, false)
                );
                $done[] = $year;
            } catch (\Throwable $e) {
                // Souběh jde zopakovat, spolknutý by nechal staré předpisy, i když se dají hned přepočítat.
                if (\MyInvoice\Infrastructure\Database\TransactionFailure::lockConflict($e)) throw $e;
                $known = $e instanceof TaxReturnException || $e instanceof \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException
                    || $e instanceof \MyInvoice\Service\Accounting\PostingException;
                if (!$known) {
                    error_log(sprintf('Přepočet záloh na daň po změně rozhodnutí FÚ selhal (firma #%d, %s %d): %s', $supplierId, $type, $year, $e));
                }
                $failed[] = [
                    'year' => $year,
                    'code' => $known ? $e->errorCode : 'server_error',
                    'message' => \MyInvoice\I18n\ErrorCatalog::lookup($known ? $e->getMessage() : self::ADVANCE_REBUILD_FAILED, \MyInvoice\I18n\Locale::current()),
                ];
            }
        }
        return ['recalculated_years' => $done, 'failed_years' => $failed];
    }

    /**
     * Zdaňovací období, kterých se rozhodnutí týká, viz {@see rebuildOverrideRanges()}.
     *
     * @param array<string,mixed> $override
     * @return list<int>
     */
    private function overrideYears(int $supplierId, string $type, array $override): array
    {
        $fromYear = (int) substr((string) ($override['effective_from'] ?? ''), 0, 4);
        $toRaw = $override['effective_to'] ?? null;
        $toYear = $toRaw !== null && $toRaw !== '' ? (int) substr((string) $toRaw, 0, 4) : $fromYear;
        if ($fromYear <= 0) {
            return [];
        }
        if ($type === 'po') {
            $calendar = (new \MyInvoice\Repository\AccountingPeriodRepository($this->db))->fiscalCalendar($supplierId);
            $fromYear = $calendar->fiscalYearOfDate((string) $override['effective_from']);
            $toYear = $toRaw ? $calendar->fiscalYearOfDate((string) $toRaw) : $fromYear;
            $toYear = FiscalPeriodKey::compare($toYear, $fromYear) < 0 ? $fromYear : $toYear;
        }
        $open = $toRaw === null || $toRaw === '';
        $years = array_filter(
            $this->advanceSchedules->scheduleYears($supplierId, $type),
            static fn (int $year): bool => FiscalPeriodKey::compare($year, $fromYear) >= 0 && ($open || FiscalPeriodKey::compare($year, $toYear) <= 0),
        );
        $years[] = $fromYear;
        for ($year = max($fromYear, self::MIN_YEAR); FiscalPeriodKey::compare($year, $toYear) <= 0 && FiscalPeriodKey::isValid($year, self::MIN_YEAR, self::MAX_YEAR);) {
            $years[] = $year;
            $year = isset($calendar) ? $calendar->next($year) : $year + 1;
        }
        return array_values($years);
    }

    /**
     * Rozhodnutí FÚ z požadavku ve tvaru parametrů {@see TaxAdvanceScheduleService::createTaxOverride()}.
     * Hodnotu, která nejde uložit beze změny, odmítne.
     *
     * @param array<string,mixed> $body
     * @return array{effectiveFrom:string, effectiveTo:?string, amount:float, periodicity:string, note:?string, source:string}
     */
    private function advanceDecision(array $body): array
    {
        $amount = $body['amount'] ?? null;
        self::assertAdvanceAmount($amount, self::INVALID_ADVANCE_DECISION, self::ADVANCE_REQUIRED);
        if (self::textTooLong($body['note'] ?? '', 255)) {
            throw new TaxReturnException('advance_note_invalid', self::INVALID_ADVANCE_NOTE, 422, fields: ['note' => self::TEXT_INVALID]);
        }
        $choice = static fn (string $key, string $default): string => match (true) {
            !array_key_exists($key, $body) => $default,
            is_string($body[$key]) => $body[$key],
            default => '',
        };
        return [
            'effectiveFrom' => $this->requireDate($body['effective_from'] ?? null),
            'effectiveTo' => $this->optionalDate($body['effective_to'] ?? null, 'effective_to', 'invalid_range', self::INVALID_ADVANCE_RANGE),
            'amount' => $this->money($amount),
            'periodicity' => $choice('periodicity', 'quarterly'),
            'note' => $this->text($body['note'] ?? '', 255) ?: null,
            'source' => $choice('source', 'fu_decision'),
        ];
    }

    /** `$required` = hláška pro prázdnou částku, null prázdnou připouští. */
    private static function assertAdvanceAmount(mixed $amount, string $message, ?string $required = null): void
    {
        $error = StorableAmount::isBlank($amount) ? $required : StorableAmount::advanceError($amount);
        if ($error !== null) {
            throw new TaxReturnException('advance_amount_invalid', $message, 422, fields: ['amount' => $error]);
        }
    }

    /** Datum OD je povinné; prázdné/neplatné → TaxReturnException. */
    private function requireDate(mixed $v): string
    {
        return $this->optionalDate($v, 'effective_from', 'invalid_range', self::INVALID_ADVANCE_RANGE)
            ?? throw new TaxReturnException('invalid_range', self::INVALID_ADVANCE_RANGE, 422, fields: ['effective_from' => 'Účinnost OD je povinná (YYYY-MM-DD).']);
    }

    /** Nepovinné datum: prázdné → null, neexistující nebo nečitelné → TaxReturnException. */
    private function optionalDate(mixed $v, string $field, string $code, string $message): ?string
    {
        if (IsoDate::isBlank($v)) {
            return null;
        }
        if (!is_string($v) || !IsoDate::isValid($v)) {
            throw new TaxReturnException($code, $message, 422, fields: [$field => self::DATE_INVALID]);
        }
        return $v;
    }

    /** E9/#43 — ruční úprava předepsané výše NEzaplaceného předpisu. @return array<string,mixed> */
    public function updateAdvanceAmount(int $supplierId, int $periodYear, string $type, int $scheduleId, float $amount): array
    {
        $this->assertType($type);
        $this->assertScheduleBelongs($supplierId, $periodYear, $type, $scheduleId);
        self::assertAdvanceAmount($amount, self::INVALID_ADVANCE_AMOUNT);
        if (!$this->advanceSchedules->updatePlannedAmount($supplierId, $scheduleId, $amount)) {
            throw new TaxReturnException('not_planned', 'Výši lze upravit jen u dosud nezaplaceného předpisu.', 409);
        }
        return ['schedules' => $this->advanceSchedules->listForYear($supplierId, $periodYear, $type)];
    }

    /**
     * E9/#43 — ruční potvrzení úhrady předpisu (bez bankovní transakce) + předvyplnění
     * reálně zaplacených záloh do rozpracovaného přiznání. Prázdná částka znamená předepsanou,
     * prázdné datum splatnost. U předpisu spárovaného s platbou v jiné výši potvrdí platbu tak, jak
     * přišla z banky; jinou částku ani datum k ní zapsat nejde. @return array<string,mixed>
     */
    public function confirmAdvancePaid(int $supplierId, int $periodYear, string $type, int $scheduleId, mixed $amount, mixed $paidOn): array
    {
        $this->assertType($type);
        $this->assertScheduleBelongs($supplierId, $periodYear, $type, $scheduleId);
        self::assertAdvanceAmount($amount, self::INVALID_ADVANCE_PAYMENT);
        $amount = StorableAmount::isBlank($amount) ? null : $this->money($amount);
        // Nulu propustí společná kontrola záloh, zaplacená částka ale nulová být nemůže.
        if ($amount === 0.0) {
            throw new TaxReturnException('advance_amount_invalid', self::INVALID_ADVANCE_PAYMENT, 422, fields: ['amount' => self::ADVANCE_PAYMENT_ZERO]);
        }
        $paidOn = $this->optionalDate($paidOn, 'paid_on', 'advance_paid_on_invalid', self::INVALID_ADVANCE_PAYMENT);
        return $this->withReturnLock($supplierId, $periodYear, $type, function () use ($supplierId, $periodYear, $type, $scheduleId, $amount, $paidOn): array {
            $schedule = $this->advanceSchedules->findSchedule($supplierId, $scheduleId) ?? [];
            if (($schedule['status'] ?? '') === 'paid' && $schedule['match_confidence'] === 'uncertain') {
                $fields = array_filter([
                    'amount' => $amount !== null && abs($amount - $schedule['paid_amount']) >= 0.005 ? self::ADVANCE_PAYMENT_BANK_AMOUNT : null,
                    'paid_on' => $paidOn !== null && $paidOn !== $schedule['paid_on'] ? self::ADVANCE_PAYMENT_BANK_DATE : null,
                ]);
                if ($fields !== []) {
                    throw new TaxReturnException('advance_payment_bank_mismatch', self::INVALID_ADVANCE_PAYMENT, 422, fields: $fields);
                }
                $confirmed = $this->advanceSchedules->confirmUncertain($supplierId, $scheduleId);
            } else {
                $confirmed = $this->advanceSchedules->confirmPaidManual($supplierId, $scheduleId, $amount, $paidOn);
            }
            if (!$confirmed) {
                throw new TaxReturnException('not_planned', 'Potvrdit lze jen dosud nezaplacený předpis.', 409);
            }
            return $this->advancesResultWithPrefill($supplierId, $periodYear, $type);
        });
    }

    /**
     * E9/#43 — hromadné „vše zaplaceno" pro rok/typ (volitelně druh) + předvyplnění
     * přiznání. Prázdný druh znamená všechny, neznámý se odmítne. @return array<string,mixed>
     */
    public function confirmAllAdvancesPaid(int $supplierId, int $periodYear, string $type, mixed $kind): array
    {
        $this->assertType($type);
        $kind = StorableAmount::isBlank($kind) ? null : $kind;
        if ($kind !== null && !in_array($kind, ['tax', 'social', 'health'], true)) {
            throw new TaxReturnException('advance_kind_invalid', self::INVALID_ADVANCE_CONFIRMATION, 422, fields: ['kind' => self::ADVANCE_KIND_INVALID]);
        }
        return $this->withReturnLock($supplierId, $periodYear, $type, function () use ($supplierId, $periodYear, $type, $kind): array {
            $count = $this->advanceSchedules->confirmAllPaidManual($supplierId, $type, $periodYear, $kind);
            return $this->advancesResultWithPrefill($supplierId, $periodYear, $type) + ['confirmed' => $count];
        });
    }

    /**
     * E9/#43 — vrátí ručně potvrzený nebo s bankou spárovaný předpis do 'planned' a sníží předvyplněné
     * zaplacené zálohy v rozpracovaném přiznání. @return array<string,mixed>
     */
    public function unconfirmAdvance(int $supplierId, int $periodYear, string $type, int $scheduleId): array
    {
        $this->assertType($type);
        $this->assertScheduleBelongs($supplierId, $periodYear, $type, $scheduleId);
        return $this->withReturnLock($supplierId, $periodYear, $type, function () use ($supplierId, $periodYear, $type, $scheduleId): array {
            if (!$this->advanceSchedules->unconfirmManual($supplierId, $scheduleId)) {
                throw new TaxReturnException('not_paid', 'Zrušit úhradu lze jen u zaplaceného předpisu.', 409);
            }
            return $this->advancesResultWithPrefill($supplierId, $periodYear, $type);
        });
    }

    /**
     * Předvyplní jisté (exact) zaplacené zálohy do rozpracovaného přiznání téhož roku a
     * vrátí aktuální seznam předpisů + info o aplikaci. @return array<string,mixed>
     */
    private function advancesResultWithPrefill(int $supplierId, int $periodYear, string $type): array
    {
        $totals = $this->advanceSchedules->paidTotals($supplierId, $type, $periodYear);
        $applied = $this->returns->applyAutoMatchedAdvancesIfEmpty($supplierId, $periodYear, $type, $totals['exact'],
            earlierAutoValues: $this->earlierAutoAdvanceTotals($supplierId, $periodYear, $type));
        return [
            'schedules' => $this->advanceSchedules->listForYear($supplierId, $periodYear, $type),
            'totals' => $totals['exact'],
            'applied' => $applied['applied'],
            'skipped_existing' => $applied['skipped'],
            'conflict' => $applied['conflict'],
            'return_prefilled' => $applied['applied'] !== [],
        ];
    }

    /** @return array<string,list<float>> {@see PaidAdvancesPrefill::earlierTotals()} */
    private function earlierAutoAdvanceTotals(int $supplierId, int $periodYear, string $type): array
    {
        return PaidAdvancesPrefill::earlierTotals($this->advanceSchedules->listForYear($supplierId, $periodYear, $type));
    }

    /**
     * Zaplacené zálohy, se kterými počítá rozpracované přiznání a každé čtení bez zápisu
     * (náhled, odhad daně ve výkazech a v daňové evidenci, predikce peněz). Prázdné pole
     * i dřívější předvyplnění z párování ({@see PaidAdvancesPrefill}) nahradí jistě spárované
     * zálohy z evidence, jen v paměti. Ruční údaj zůstane; liší-li se od evidence, vrátí se
     * v `mismatch`, aby ho přiznání i odhady ukázaly.
     *
     * @param array<string,mixed> $inputs
     * @return array{inputs:array<string,mixed>, sources:array<string,'return'|'schedules'|'none'>,
     *     mismatch:array<string,array{return:float,evidence:float}>}
     */
    public function resolvePaidAdvances(int $supplierId, int $year, string $type, array $inputs): array
    {
        $exact = (array) ($this->advanceSchedules->paidTotals($supplierId, $type, $year)['exact'] ?? []);
        $earlier = null;
        $sources = [];
        $mismatch = [];
        foreach (PaidAdvancesPrefill::FIELDS as $kind => $field) {
            if ($type === 'po' && $kind !== 'tax') {
                continue;
            }
            $stored = round(max(0.0, (float) ($inputs[$field] ?? 0)), 2);
            $evidence = round(max(0.0, (float) ($exact[$kind] ?? 0)), 2);
            if ($stored <= 0.0) {
                if ($evidence > 0.0) {
                    $inputs[$field] = $evidence;
                }
                $sources[$kind] = $evidence > 0.0 ? 'schedules' : 'none';
                continue;
            }
            if (abs($stored - $evidence) < 0.005) {
                $sources[$kind] = 'return';
                continue;
            }
            $earlier ??= $this->earlierAutoAdvanceTotals($supplierId, $year, $type);
            if (PaidAdvancesPrefill::isEarlierPrefill($inputs, $field, $evidence, $earlier[$kind] ?? [])) {
                $inputs[$field] = $evidence;
                $sources[$kind] = 'schedules';
                continue;
            }
            $sources[$kind] = 'return';
            if ($evidence > 0.0) {
                $mismatch[$kind] = ['return' => $stored, 'evidence' => $evidence];
            }
        }
        return ['inputs' => $inputs, 'sources' => $sources, 'mismatch' => $mismatch];
    }

    /**
     * Varování přiznání: ruční zaplacené zálohy nesedí na jistě spárované zálohy z evidence.
     *
     * @param array<string,array{return:float,evidence:float}> $mismatch
     * @return list<string>
     */
    public static function paidAdvancesMismatchWarnings(array $mismatch): array
    {
        $labels = ['tax' => 'na daň', 'social' => 'na sociální pojištění', 'health' => 'na zdravotní pojištění'];
        $fmt = static fn (float $v): string => number_format($v, 2, ',', ' ');
        $out = [];
        foreach ($mismatch as $kind => $m) {
            $out[] = sprintf(
                'Zaplacené zálohy %s v přiznání (%s Kč) se liší od zaplacených záloh v evidenci záloh (%s Kč). '
                . 'Ověřte částku v poli Zaplacené zálohy na záložce Úpravy a odpočty; když ji smažete, převezme se z evidence.',
                $labels[$kind] ?? $kind, $fmt($m['return']), $fmt($m['evidence']),
            );
        }
        return $out;
    }

    /** Ověří, že předpis existuje, patří supplerovi a odpovídá typu/roku (jinak 404). */
    private function assertScheduleBelongs(int $supplierId, int $periodYear, string $type, int $scheduleId): void
    {
        $schedule = $this->advanceSchedules->findSchedule($supplierId, $scheduleId);
        if ($schedule === null
            || (string) $schedule['taxpayer_type'] !== $type
            || (int) $schedule['period_year'] !== $periodYear) {
            throw new TaxReturnException('schedule_not_found', 'Předpis zálohy nenalezen.', 404);
        }
    }

    /**
     * Vytáhne z výsledku kalkulátoru [ztráta vzniklá v roce, uplatněná ztráta minulých let]
     * pro evidenci §34. FO: úhrn §7–§10 (ř. 41) záporný = ztráta; PO: záporný základ ř. 200.
     *
     * @param array<string,mixed> $result
     * @return array{0:float,1:float}
     */
    private function lossFigures(string $type, array $result): array
    {
        $summary = (array) ($result['summary'] ?? []);
        if ($type === 'po') {
            // Ztráta společnosti: u v.o.s. a k.s. jen část, která nepřipadá společníkům
            // (ř. 220, § 34 odst. 2 ZDP), {@see PartnershipTaxShare}.
            $base = (float) ($summary['base_after_partners'] ?? $summary['base'] ?? 0);
            // § 34 odst. 3: ztráta o.p.s. (mimo výjimky) se nestanoví k odečtu v dalších letech.
            $yearLoss = $base < 0 && ($summary['loss_deduction_excluded'] ?? false) !== true ? round(-$base, 2) : 0.0;
        } else {
            $yearLoss = round(max(0.0, (float) ($summary['year_tax_loss'] ?? 0)), 2);
        }
        $applied = round(max(0.0, (float) ($summary['loss_applied'] ?? 0)), 2);
        return [$yearLoss, $applied];
    }

    private function variantPosition(string $variant, int $seq): int
    {
        return match ($variant) {
            'dodatecne' => 300000 + max(1, $seq),
            'opravne' => 200000,
            default => 100000,
        };
    }

    /** Vrátí finální přiznání zpět do draftu. @return array<string,mixed> */
    public function reopen(int $supplierId, int $year, string $type, int $expectedRowVersion, ?int $userId, string $variant = 'radne', int $variantSeq = 1): array
    {
        return $this->oneAtATime(fn (): array => $this->reopenOnce($supplierId, $year, $type, $expectedRowVersion, $userId, $variant, $variantSeq));
    }

    private function reopenOnce(int $supplierId, int $year, string $type, int $expectedRowVersion, ?int $userId, string $variant = 'radne', int $variantSeq = 1): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type);
        if ($type === 'po' && (new AccountingDecreeService($this->db))->forYear($supplierId, $year) === '504') {
            return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $year, $type, $expectedRowVersion, $userId, $variant, $variantSeq): array {
                (new \MyInvoice\Service\Property\Payments\PaymentLocks($this->db))->acquire($supplierId);
                if (($userId ?? 0) <= 0) throw new TaxReturnException('nonprofit_dppo_session_required', 'Změna přiznání vyžaduje oprávněnou uživatelskou relaci.', 403);
                return $this->reopenInTransaction($supplierId, $year, $type, $expectedRowVersion, $userId, $variant, $variantSeq);
            });
        }
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(fn (): array =>
            $this->reopenInTransaction($supplierId, $year, $type, $expectedRowVersion, $userId, $variant, $variantSeq)
        );
    }

    /** Smaže nepoužitý koncept opravného nebo dodatečného přiznání. @return array{deleted:true,variant:string,variant_seq:int} */
    public function deleteDraft(int $supplierId, int $year, string $type, int $expectedRowVersion, string $variant, int $variantSeq): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type);
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $this->assertVariant($variant);
        if ($variant === 'radne') {
            throw new TaxReturnException('return_delete_regular', 'Smazat lze jen rozpracované opravné nebo dodatečné přiznání.', 409);
        }
        return \MyInvoice\Infrastructure\Database\TransactionFailure::retrying($this->db->pdo(), fn (): array => (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $year, $type, $expectedRowVersion, $variant, $variantSeq): array {
            $this->losses->lockNativeContext($supplierId, $type);
            $seq = $this->resolveSeq($supplierId, $year, $type, $variant, $variantSeq);
            $row = $this->returns->find($supplierId, $year, $type, $variant, $seq, true);
            if ($row === null) {
                throw new TaxReturnException('return_not_found', 'Přiznání neexistuje, možná ho už někdo smazal. Načtěte stránku znovu.', 404);
            }
            if ($variant === 'dodatecne' && $seq !== $this->returns->maxVariantSeq($supplierId, $year, $type, 'dodatecne')) {
                throw new TaxReturnException('return_delete_order', 'Nejdřív smažte pozdější dodatečné přiznání.', 409);
            }
            if ((int) $row['row_version'] !== $expectedRowVersion) {
                throw new TaxReturnException('version_conflict', 'Přiznání bylo mezitím změněno (jiná verze) — načtěte znovu.', 409);
            }
            if (!$this->returns->deleteDraft($supplierId, (int) $row['id'], $expectedRowVersion)) {
                throw new TaxReturnException('return_delete_used', 'Přiznání, které už bylo uzamčené nebo stažené do archivu podání, smazat nejde.', 409);
            }
            return ['deleted' => true, 'variant' => $variant, 'variant_seq' => $seq];
        }));
    }

    private function reopenInTransaction(int $supplierId, int $year, string $type, int $expectedRowVersion, ?int $userId, string $variant, int $variantSeq): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type);
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $this->assertVariant($variant);
        $this->losses->lockNativeContext($supplierId, $type);
        $seq = $this->resolveSeq($supplierId, $year, $type, $variant, $variantSeq);
        $row = $this->returns->find($supplierId, $year, $type, $variant, $seq, true);
        if ($row === null || $row['status'] !== 'final') {
            throw new TaxReturnException('not_final', 'Přiznání není ve finálním stavu.', 409);
        }
        $lastFinal = $this->returns->findLastFinalized($supplierId, $year, $type, (int) $row['id'], true);
        $effectiveBefore = $this->returns->findLastFinalized($supplierId, $year, $type, null, true);
        $previousYearLoss = 0.0;
        $previousAppliedLoss = 0.0;
        if ($lastFinal !== null) {
            $snapshot = (array) ($lastFinal['computed'] ?? []);
            [$previousYearLoss, $previousAppliedLoss] = $this->lossFigures($type, (array) ($snapshot['computed'] ?? []));
        }
        try {
            $this->losses->assertLossAmountCanBeSet($supplierId, $type, $year, $previousYearLoss);
        } catch (\DomainException $e) {
            throw new TaxReturnException('loss_already_applied', $e->getMessage(), 409);
        }
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $nonprofit = $type === 'po' && (new AccountingDecreeService($this->db))->forYear($supplierId, $year) === '504';
            if ($nonprofit) {
                $current = $this->returns->findLastFinalized($supplierId, $year, $type);
                if ((int) ($current['id'] ?? 0) === (int) $row['id']) (new \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingsService($this->db))->preparePeriodReplacement($supplierId, (int) $row['computed']['podklady']['period']['id'], (int) $userId, 'reopen-' . $row['id'] . '-' . $expectedRowVersion);
            }
            $previousOwnerId = $effectiveBefore === null ? null : (int) $effectiveBefore['id'];
            $nextOwnerId = $lastFinal === null ? null : (int) $lastFinal['id'];
            $effectiveChanged = $previousOwnerId !== $nextOwnerId;
            $plan = $effectiveChanged
                ? $this->losses->allocationPlan($supplierId, $type, $year, $previousAppliedLoss, $previousOwnerId, $nextOwnerId)
                : $this->losses->currentAllocationPlan($supplierId, $type, $year, $previousAppliedLoss, $previousOwnerId);
            $originPeriod=$lastFinal!==null&&isset($lastFinal['computed']['podklady']['nonprofit_calculation'])?(array)($lastFinal['computed']['podklady']['period']??[]):null;
            if ($effectiveChanged) $this->losses->reconcileExact($plan, $previousYearLoss, $originPeriod);
            $updated = $this->returns->reopen($supplierId, $year, $type, $expectedRowVersion, $variant, $seq);
            if ($updated === null) {
                throw new TaxReturnException('version_conflict', 'Přiznání bylo mezitím změněno — načtěte znovu.', 409);
            }
            if ($nonprofit) (new \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingsService($this->db))->restoreEffective($supplierId, $year, (int) $userId, 'reopen-' . $row['id'] . '-' . $expectedRowVersion);
            $this->losses->assertPersistedPlan($plan);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $this->getReturn($supplierId, $year, $type, $userId, $variant, $seq, tolerateInvalidInputs: true);
    }

    /**
     * Sestaví validované EPO XML přiznání (DPPDP9/DPFDP7) BEZ archivace a bez zápisu do
     * tax_submissions — pro uzávěrkový balíček a náhledy. Sdílí přesně tentýž build jako
     * {@see generateXml()}, aby balíček i samostatný export produkovaly IDENTICKÉ XML
     * (jedna cesta, žádný duplicitní generátor).
     *
     * @return array{xml:string,form_code:string,filename:string,summary:array<string,mixed>,warnings:list<string>,variant:string,variant_seq:int}
     */
    public function previewXml(int $supplierId, int $year, string $type, string $variant = 'radne', int $variantSeq = 1): array
    {
        return $this->previewXmlWithComputation($supplierId, $year, $type, $variant, $variantSeq)['built'];
    }

    /**
     * Roční úhrn čistého obratu (§ 1d odst. 2 ZoÚ) pro Přílohu 1 DPFO u FO s účetnictvím —
     * ze stejného výkazu zisku a ztráty a stejným přepočtem na rok jako DPPO (kc_dpp_i1),
     * {@see NetTurnoverProjection}, {@see EntityCategoryPeriodPolicy}. Mimo účetnictví prázdné.
     *
     * @param array<string,mixed> $podklady
     * @return array{net_turnover_annual_kc?:string,net_turnover_finding?:string}
     */
    private function dpfoNetTurnoverMeta(int $supplierId, int $year, array $podklady): array
    {
        if (($podklady['accounting_mode'] ?? '') !== 'double_entry') {
            return [];
        }
        $period = (new \MyInvoice\Repository\AccountingPeriodRepository($this->db))->findByYear($supplierId, $year);
        if ($period === null) {
            return ['net_turnover_finding' => 'period_missing'];
        }
        try {
            // Výchozí datum období jako u DPPO: uzavřené ke konci, rozběhnuté k dnešku. Neúplný
            // rok se do ročního úhrnu nepřepočítává ({@see DppoXmlBuilder} net_turnover_period_incomplete).
            $statement = $this->statements->incomeStatement($supplierId, (int) $period['id'], null, 'full');
        } catch (\Throwable) {
            return ['net_turnover_finding' => 'statement_failed'];
        }
        $turnover = \MyInvoice\Service\Accounting\Reports\NetTurnoverProjection::fromStatementDecimal($statement);
        if ($turnover['finding'] !== null) {
            return ['net_turnover_finding' => (string) $turnover['finding']];
        }
        if (array_key_exists('as_of', $statement) && $statement['as_of'] !== (string) $period['ends_on']) {
            return ['net_turnover_finding' => 'net_turnover_period_incomplete'];
        }
        try {
            return ['net_turnover_annual_kc' => \MyInvoice\Service\Accounting\Reports\EntityCategoryPeriodPolicy::annualTurnoverWhole(
                $turnover['amount'], (string) $period['starts_on'], (string) $period['ends_on'],
            )];
        } catch (\InvalidArgumentException) {
            return ['net_turnover_finding' => 'net_turnover_period_invalid'];
        }
    }

    /**
     * Účetní výkazy pro DPFDP7 FO s podvojným účetnictvím (VetaUA/UB/UD,
     * {@see StatementAppendixBuilder}): rozvaha a VZZ účetního období roku ze stejného
     * zdroje jako příloha DPPO ({@see buildDppoAppendix()}). Mimo účetnictví prázdné.
     * Nezdar se nevynechává potichu, jde ven jako varování přiznání.
     *
     * @param array<string,mixed> $podklady
     * @return array<string,mixed>
     */
    private function dpfoStatementAppendix(int $supplierId, int $year, array $podklady): array
    {
        if (($podklady['accounting_mode'] ?? '') !== 'double_entry') {
            return [];
        }
        $period = (new \MyInvoice\Repository\AccountingPeriodRepository($this->db))->findByYear($supplierId, $year);
        if ($period === null) {
            return ['warnings' => [
                'Účetní výkazy (rozvaha a výkaz zisku a ztráty) nebyly k přiznání připojeny — chybí účetní období roku '
                . FiscalPeriodKey::label($year) . '. Založte ho v Účetnictví → Účetní období a přiznání vygenerujte znovu.',
            ]];
        }
        try {
            // Výchozí datum období stejně jako příloha DPPO: uzavřené ke konci, rozběhnuté k dnešku.
            $endsOn = null;
            $appendix = [
                'balance_sheet' => $this->statements->balanceSheet($supplierId, (int) $period['id'], $endsOn, 'auto'),
                'income_statement' => $this->statements->incomeStatement($supplierId, (int) $period['id'], $endsOn, 'full'),
                'category' => $this->categories->evaluate($supplierId, (int) $period['id']),
                'settings' => $this->supplierSettings->get($supplierId),
                'warnings' => [],
            ];
        } catch (\Throwable $e) {
            return ['warnings' => [
                'Účetní výkazy (rozvaha a výkaz zisku a ztráty) se nepodařilo sestavit (' . $e->getMessage()
                . '). Ověřte mapování výkazů v Účetnictví → Výkazy a přiznání vygenerujte znovu.',
            ]];
        }
        array_push($appendix['warnings'], ...self::unbalancedSheetWarnings($appendix['balance_sheet']));
        // Opis přílohy v účetní závěrce (PP_OPISPUV) stejnou cestou jako u DPPO.
        $usedBytes = 0;
        $this->attachIfWithinBudget(
            $appendix,
            'statement_notes_attachment',
            'Příloha v účetní závěrce',
            $this->buildStatementNotesAttachment($supplierId, (int) $period['id'], $period),
            $usedBytes,
        );
        return $appendix;
    }

    /**
     * Pracovní XML DPFO spolu s výpočtem, ze kterého vzniklo. Veřejný {@see previewXml()}
     * vrací jen `built`, pracovní PDF sestava ({@see reportSource()}) čte obojí, aby neměla
     * vlastní druhý výpočet.
     *
     * @return array{built: array<string,mixed>, computation: array{result: array<string,mixed>, podklady: array<string,mixed>, warnings: list<string>}}
     */
    private function previewXmlWithComputation(int $supplierId, int $year, string $type, string $variant, int $variantSeq): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type, Dppo504CapabilityService::EXPORT_XML);
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        if ($type === 'po') {
            $buildPreview = function () use ($supplierId, $year, $type, $variant, $variantSeq): array {
                $this->assertVariant($variant);
                $seq = $this->resolveSeq($supplierId, $year, $type, $variant, $variantSeq);
                $row = $this->returns->find($supplierId, $year, $type, $variant, $seq);
                $inputs = (array) ($row['inputs'] ?? []);
                $computation = $this->compute($supplierId, $year, $type, $inputs, $variant, variantSeq: $seq);
                $built = $this->buildDppoXml($supplierId, $year, $inputs, $computation, $variant, $seq);
                $xsd = $this->xmlValidator->validate($built['xml'], 'dppdp9');
                $built['form_code'] = 'dppdp9-preview';
                $built['filename'] = sprintf('%s-%04d-pracovni.xml', $built['epo_form_code'], $year);
                $built['xsd_status'] = $xsd['status'];
                $built['business_errors'] = [];
                $built['warnings'] = array_values(array_unique(array_merge($built['warnings'], $xsd['errors'])));
                return ['computation' => $computation, 'built' => $built];
            };
            if (!$this->isNonprofit($supplierId, $year, $type)) {
                return $buildPreview();
            }
            return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $buildPreview): array {
                (new \MyInvoice\Service\Property\Payments\PaymentLocks($this->db))->acquire($supplierId);

                return $buildPreview();
            });
        }
        $this->assertVariant($variant);
        $seq = $this->resolveSeq($supplierId, $year, $type, $variant, $variantSeq);
        $row = $this->returns->find($supplierId, $year, $type, $variant, $seq);
        $inputs = $row !== null ? (array) $row['inputs'] : [];
        $computation = $this->compute($supplierId, $year, $type, $inputs, $variant, variantSeq: $seq);
        // Pracovní náhled, nic zmrazené — zastoupení k dnešku (viz representationMeta()).
        $meta = ['verze_sw' => $this->loadAppVersion() ?? '0']
            + $this->amendmentXmlMeta($type, $variant, $computation['result'])
            + $this->representationMeta($supplierId, null)
            + $this->dpfoNetTurnoverMeta($supplierId, $year, $computation['podklady']);
        $supplier = $this->loadSupplier($supplierId);
        $built = $this->dpfoXml->build(
            $supplier,
            $year,
            $this->familyIdentifiers->withFilingIdentifiers($supplierId, $year, $computation['result']),
            $meta,
            $this->dpfoStatementAppendix($supplierId, $year, $computation['podklady']),
        );
        $businessErrors = $this->dpfoBusinessValidator->validate($computation['result'], $computation['podklady']);
        $unsupported = UnsupportedCaseDetector::detectForSupplier(
            $supplier, 'fo', $computation['podklady'], $computation['result'], $inputs
        );
        $xsd = $this->xmlValidator->validate($built['xml'], 'dpfdp7');
        $xsdErrors = $xsd['status'] === 'failed' ? $xsd['errors'] : [];
        return ['computation' => $computation, 'built' => [
            'xml' => $built['xml'],
            'form_code' => 'dpfdp7-preview',
            'filename' => sprintf('dpfdp7-%04d-pracovni.xml', $year),
            'summary' => (array) ($computation['result']['summary'] ?? []),
            'warnings' => array_merge(
                $computation['warnings'],
                $built['warnings'],
                self::unsupportedCaseWarnings($unsupported),
                $businessErrors,
                $xsdErrors,
            ),
            'business_errors' => $businessErrors,
            'unsupported_cases' => $unsupported,
            'xsd_status' => $xsd['status'],
            'variant' => $variant,
            'variant_seq' => $seq,
        ]];
    }

    public function buildXml(int $supplierId, int $year, string $type, string $variant = 'radne', int $variantSeq = 1): array
    {
        return $this->buildXmlWithComputation($supplierId, $year, $type, $variant, $variantSeq)['built'];
    }

    /**
     * Jediná cesta k XML přiznání, která vrací i výpočet, ze kterého XML vzniklo (u
     * finálního přiznání výpočet uložený ve snapshotu). {@see buildXml()} bere jen `built`;
     * pracovní PDF sestava ({@see reportSource()}) bere obojí.
     *
     * @return array{built: array<string,mixed>, computation: array{result: array<string,mixed>, podklady: array<string,mixed>, warnings: list<string>}, is_final:bool}
     */
    private function buildXmlWithComputation(int $supplierId, int $year, string $type, string $variant, int $variantSeq, bool $requireFinalNonprofit = false): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type, Dppo504CapabilityService::COMPUTE);
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $this->assertVariant($variant);
        $seq = $this->resolveSeq($supplierId, $year, $type, $variant, $variantSeq);
        $row = $this->returns->find($supplierId, $year, $type, $variant, $seq);
        if ($requireFinalNonprofit && ($row['status'] ?? null) !== 'final' && $this->isNonprofit($supplierId, $year, $type)) {
            throw new TaxReturnException('final_snapshot_required', 'Archivace504 vyžaduje potvrzené finální přiznání. Pro kontrolu použijte pracovní náhled.', 409);
        }
        if ($type === 'po' && $row !== null && $row['status'] === 'final'
            && ($row['final_snapshot_id'] === null || $this->returns->snapshot($supplierId, (int) $row['final_snapshot_id']) === null)) {
            if ($this->isNonprofit($supplierId,$year,$type)) throw new TaxReturnException('nonprofit_dppo_stored_proof_invalid','Finální504 nelze rekonstruovat bez původního nativního důkazu.',409);
            $computation = $this->legacyDppoComputation($supplierId, $year, $row, $variant);
            return [
                'built' => $this->buildDppoXml($supplierId, $year, (array) $row['inputs'], $computation, $variant, $seq),
                'computation' => $computation,
                'is_final' => true,
            ];
        }
        if ($type === 'fo' || ($row !== null && $row['status'] === 'final')) {
            if ($row === null || $row['status'] !== 'final' || $row['final_snapshot_id'] === null) {
                throw new TaxReturnException('final_snapshot_required', 'Finální XML nemá uložený snapshot. Použijte původní XML v archivu podání, nebo přiznání vraťte do rozpracovaného stavu, ověřte a znovu finalizujte.', 409);
            }
            $stored = $this->returns->snapshot($supplierId, (int) $row['final_snapshot_id']);
            if ($stored === null) {
                throw new TaxReturnException('snapshot_not_found', 'Finální snapshot přiznání nebyl nalezen.', 409);
            }
            if ($type === 'po') {
                (new AccountingDecreeService($this->db))->assertDppoExportSupported($supplierId, [
                    'form_code' => 'dppdp9', 'period_year' => $year, 'xml_content' => $stored['xml_content'],
                ]);
            }
            $snapshot = (array) $stored['snapshot_json'];
            $xmlForm = 'dpfdp7';
            if ($type === 'po') {
                $document = \MyInvoice\Service\Xml\SafeXmlLoader::tryLoad((string) $stored['xml_content']);
                $xmlForm = strtolower(($document === null ? null : DppoEpoForm::element($document))?->tagName ?? 'DPPDP9');
            }
            $summary = (array) (($snapshot['computed']['summary'] ?? []));
            $summary['variant'] = $variant;
            $summary['warnings'] = (array) ($snapshot['warnings'] ?? []);
            if ($type === 'po') {
                array_push($summary['warnings'], ...DppoReturnCalculator::storedReturnWarnings((array) ($snapshot['podklady'] ?? []), (string) $stored['xml_content']));
            }
            $suffix = $variant === 'radne' ? '' : '-' . $variant . ($variant === 'dodatecne' && $seq > 1 ? '-' . $seq : '');
            return [
                'built' => [
                    'xml' => (string) $stored['xml_content'],
                    'form_code' => $type === 'po' ? 'dppdp9' : 'dpfdp7',
                    'epo_form_code' => $xmlForm,
                    'filename' => sprintf('%s-%04d%s.xml', $xmlForm, $year, $suffix),
                    'summary' => $summary,
                    'warnings' => $summary['warnings'],
                    'business_errors' => $type === 'fo' ? (array) $stored['business_errors'] : [],
                    'variant' => $variant,
                    'variant_seq' => $seq,
                ],
                'computation' => [
                    'result' => (array) ($snapshot['computed'] ?? []),
                    'podklady' => (array) ($snapshot['podklady'] ?? []),
                    'warnings' => (array) ($snapshot['warnings'] ?? []),
                ],
                'is_final' => true,
            ];
        }
        $this->assertAccountingDecree($supplierId, $year, $type, Dppo504CapabilityService::EXPORT_XML);
        $inputs = $row !== null ? (array) $row['inputs'] : [];

        $computation = $this->compute($supplierId, $year, $type, $inputs, $variant, variantSeq: $seq);
        return [
            'built' => $this->buildDppoXml($supplierId, $year, $inputs, $computation, $variant, $seq),
            'computation' => $computation,
            'is_final' => false,
        ];
    }

    /**
     * Strukturovaný mezivýsledek přiznání pro pracovní PDF sestavu (není podáním).
     *
     * Sestava nesmí mít vlastní výpočet: XML i výpočet se berou ze STEJNÉ cesty jako
     * export ({@see buildXmlWithComputation()}, u rozpracovaného DPFO pracovní XML
     * {@see previewXmlWithComputation()}). Finální přiznání tak dá sestavu z uloženého
     * snapshotu, rozpracované z téhož výpočtu, ze kterého by vzniklo stažené XML.
     * Čistě čtecí: nezakládá draft, nepáruje zálohy a nic nearchivuje.
     *
     * @return array{type:string, year:int, variant:string, variant_seq:int, status:string,
     *   finalized_at:?string, form_code:string, xml:string, warnings:list<string>,
     *   computation: array{result: array<string,mixed>, podklady: array<string,mixed>, warnings: list<string>},
     *   inputs: array<string,mixed>, tax_losses: array<string,mixed>, supplier: array<string,string>,
     *   snapshot: ?array<string,mixed>}
     */
    public function reportSource(int $supplierId, int $year, string $type, string $variant = 'radne', int $variantSeq = 1): array
    {
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $this->assertVariant($variant);
        $seq = $this->resolveSeq($supplierId, $year, $type, $variant, $variantSeq);
        $row = $this->returns->find($supplierId, $year, $type, $variant, $seq);
        $isFinal = $row !== null && $row['status'] === 'final';

        $source = ($type === 'fo' || $this->isNonprofit($supplierId, $year, $type)) && !$isFinal
            ? $this->previewXmlWithComputation($supplierId, $year, $type, $variant, $seq)
            : $this->buildXmlWithComputation($supplierId, $year, $type, $variant, $seq);
        $built = $source['built'];

        $inputs = $row !== null ? (array) $row['inputs'] : [];
        if ($type === 'fo') {
            $inputs = Section10Codebook::mergeLegacyAggregate($inputs);
        }
        $supplier = $this->loadSupplier($supplierId);

        return [
            'type' => $type,
            'year' => $year,
            'variant' => $variant,
            'variant_seq' => $seq,
            'status' => $isFinal ? 'final' : 'draft',
            'finalized_at' => $isFinal ? ($row['finalized_at'] ?? null) : null,
            'form_code' => $type === 'po' ? 'dppdp9' : 'dpfdp7',
            'xml' => (string) $built['xml'],
            'warnings' => array_values(array_unique(array_map('strval', (array) ($built['warnings'] ?? [])))),
            'computation' => $source['computation'],
            'inputs' => $inputs,
            'tax_losses' => $this->losses->card($supplierId, $year, $type),
            'supplier' => [
                'name' => (string) ($supplier['company_name'] ?? ''),
                'ic' => (string) ($supplier['ic'] ?? ''),
                'dic' => (string) ($supplier['dic'] ?? ''),
            ],
            'snapshot' => $isFinal && $row['final_snapshot_id'] !== null
                ? $this->snapshotMetadata($supplierId, (int) $row['final_snapshot_id'])
                : null,
        ];
    }

    private function legacyDppoComputation(int $supplierId, int $year, array $row, string $variant): array
    {
        $stored = (array) ($row['computed'] ?? []);
        $hasComputed = is_array($stored['computed'] ?? null);
        $computation = $hasComputed
            ? ['result' => $stored['computed'], 'podklady' => (array) ($stored['podklady'] ?? []), 'warnings' => (array) ($stored['warnings'] ?? [])]
            : $this->compute($supplierId, $year, 'po', (array) $row['inputs'], $variant);
        if (!$hasComputed) $computation['podklady']['return_type'] = ['code' => DppoReturnType::REGULAR, 'needs_choice' => false] + $computation['podklady']['return_type'];
        $computation['warnings'][] = $hasComputed
            ? 'Starší finální DPPO nemá uložené původní XML. Daň zůstává podle uloženého výpočtu, údaje firmy a přílohy se sestavují z aktuálních dat. Před podáním export ověřte.'
            : 'Starší finální DPPO nemá uložené původní XML ani výpočet. Náhled i export se sestavují z aktuálních dat. Před podáním ověřte výpočet a přílohy.';
        $computation['warnings'] = array_values(array_unique($computation['warnings']));
        return $computation;
    }

    private function buildDppoXml(int $supplierId, int $year, array $inputs, array $computation, string $variant, int $seq): array
    {
        $type = 'po';
        $supplier = $this->loadSupplier($supplierId);
        $manualDecree = $supplier['tax_accounting_decree'] ?? null;
        $supplier['tax_accounting_decree'] = (new AccountingDecreeService($this->db))->assertDppoSupported($supplierId, $year, Dppo504CapabilityService::EXPORT_XML);
        $appVersion = $this->loadAppVersion();
        $amendMeta = $this->amendmentXmlMeta($type, $variant, $computation['result']);

        $meta = ['verze_sw' => $appVersion ?? '0', 'accounting_decree' => $supplier['tax_accounting_decree']]
            + $this->periodMeta($supplierId, $computation['podklady']['period'] ?? null, $computation['podklady']['return_type']['code'] ?? DppoReturnType::REGULAR)
            + $amendMeta
            + $this->representationMeta($supplierId, null)
            // Žádost o předání Přílohy do sbírky listin (pr11_puz) — výchozí ANO, viz
            // sanitizeInputs()/DppoXmlBuilder::buildVetaUZ. Nikdy neuložený draft ($inputs
            // == []) čte klíč jako chybějící → default true stejně jako po sanitizaci.
            + ['puz_to_registry' => (bool) ($inputs['puz_to_registry'] ?? true)]
            // Typ poplatníka (typ_popldpp) z nastavení firmy místo dřívější natvrdo
            // zapsané „1". Nepotvrzený typ zůstává „1" jako dřív, ale detektor
            // nepodporovaných případů na to u rizikové firmy upozorní.
            + ['typ_popldpp' => TaxpayerTypeCodebook::normalize($supplier['epo_taxpayer_code'] ?? null)
                ?? TaxpayerTypeCodebook::DEFAULT_CODE];
        $customPdf = isset($inputs['statement_pdf'])
            ? DppoStatementPdf::attachment($year, $this->returns->statementPdf($supplierId, $year, $variant, $seq), $inputs['statement_pdf'])
            : null;
        if ($supplier['tax_accounting_decree'] === '504') {
            $record = $computation['podklady']['nonprofit_calculation'];
            $supplier = $record['entity_proof']['supplier'] + ['tax_accounting_decree' => '504'];
            $built = (new \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoArchiveBuilder($this->dppoXml, $this->statementNotesPdf))->build($record, $computation['result'], $meta, $customPdf);
            $appendixWarnings = [];
        } else {
            $appendix = $this->buildDppoAppendix($supplierId, (array) ($computation['podklady']['period'] ?? []), $year, $customPdf);
            if ($customPdf !== null && !isset($appendix['statement_notes_attachment'])) {
                throw new TaxReturnException('statement_pdf_unattached', 'Vlastní PDF nelze připojit bez sestavených výkazů. Ověřte účetní období a mapování výkazů.');
            }
            $appendixWarnings = (array) ($appendix['warnings'] ?? []);
            unset($appendix['warnings']);
            $appendix['loss_appendix'] = $computation['podklady']['loss_appendix'] ?? null;
            $built = $this->dppoXml->build($supplier, $year, $computation['result'], $meta, $appendix);
        }
        $formCode = 'dppdp9';
        $summaryForm = $built['epo_form_code'];

        // Detektor dostane ruční vyhlášku firmy; s rámcem ji srovná sám (501–503 rámec nevyjádří).
        $detectorSupplier = $supplier['tax_accounting_decree'] === '504'
            ? $supplier
            : ['tax_accounting_decree' => $manualDecree] + $supplier;
        $unsupported = UnsupportedCaseDetector::detectForSupplier(
            $detectorSupplier,
            $type,
            ['accounting_decree' => $supplier['tax_accounting_decree']] + $computation['podklady'],
            $computation['result'],
            $inputs
        );

        $summary = $computation['result']['summary'] ?? [];
        $summary['variant'] = $variant;
        $summary['warnings'] = array_merge(
            $computation['warnings'],
            $built['warnings'],
            $appendixWarnings,
            self::unsupportedCaseWarnings($unsupported),
        );

        $variantSuffix = $variant === 'radne'
            ? ''
            : '-' . $variant . ($variant === 'dodatecne' && $seq > 1 ? '-' . $seq : '');

        return [
            'xml' => $built['xml'],
            'form_code' => $formCode,
            'epo_form_code' => $summaryForm,
            'filename' => sprintf('%s-%04d%s.xml', $summaryForm, $year, $variantSuffix),
            'summary' => $summary,
            'warnings' => $summary['warnings'],
            'unsupported_cases' => $unsupported,
            'variant' => $variant,
            'variant_seq' => $seq,
        ];
    }

    /**
     * @param list<array{key:string,severity:string,message:string,action:string}> $findings
     * @return list<string>
     */
    private static function unsupportedCaseWarnings(array $findings): array
    {
        $out = [];
        foreach ($findings as $finding) {
            $prefix = 'Nepodporovaný případ: ';
            $out[] = $prefix . $finding['message'] . ' ' . $finding['action'];
        }

        return $out;
    }

    /**
     * Vydá EPO XML a výsledek kontroly. Rozpracované DPPO a DPFO se známými
     * věcnými chybami se stahují pro kontrolu, bez záznamu v archivu podání.
     *
     * @return array{xml:string,form_code:string,filename:string,validation_status:string,validation_errors:list<string>,business_errors:list<string>,submission_id:int}
     */
    public function generateXml(int $supplierId, int $year, string $type, ?int $userId, string $variant = 'radne', int $variantSeq = 1, bool $sideEffects = true): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type);
        $source = $this->buildXmlWithComputation($supplierId, $year, $type, $variant, $variantSeq, requireFinalNonprofit: true);
        $built = $source['built'];
        $businessErrors = $built['business_errors'] ?? [];
        if ($source['is_final'] && $businessErrors === []) {
            $archived = $this->archiver->archive(
                $supplierId, $built['form_code'], $year, null, null,
                $built['xml'], ['variant' => $variant, 'variant_seq' => (int) $built['variant_seq']] + $built['summary'], $userId,
                $sideEffects,
                self::FORMA[$variant] ?? 'B',
            );
        } else {
            $validation = $this->xmlValidator->validate($built['xml'], $built['form_code']);
            $archived = [
                'submission_id' => null,
                'validation_status' => $validation['status'],
                'validation_errors' => $validation['errors'],
            ];
        }
        if ($sideEffects && $archived['submission_id'] !== null) {
            $this->returns->setLastSubmission($supplierId, $year, $type, (int) $archived['submission_id'], $variant, (int) $built['variant_seq']);
        }

        return [
            'xml' => $built['xml'],
            'form_code' => $built['form_code'],
            'filename' => $built['filename'],
            'validation_status' => (string) $archived['validation_status'],
            'validation_errors' => (array) $archived['validation_errors'],
            'business_errors' => $businessErrors,
            'submission_id' => (int) $archived['submission_id'],
        ];
    }

    /**
     * Meta pro amendment (opravné/dodatečné) do XML builderů: forma/typ přiznání
     * + u dodatečného datum zjištění, důvody a rozdílové řádky (PO: iv1/iv2/iv3, FO: ř. 78 až 83).
     *
     * @param array<string,mixed> $result výstup kalkulátoru (s attach. amendment blokem)
     * @return array<string,mixed>
     */
    private function amendmentXmlMeta(string $type, string $variant, array $result): array
    {
        $forma = self::FORMA[$variant] ?? 'B';
        $meta = $type === 'po' ? ['dapdpp_forma' => $forma] : ['dap_typ' => $forma];
        if ($variant !== 'dodatecne') {
            return $meta;
        }
        $amend = (array) ($result['amendment'] ?? []);
        if (!empty($amend['d_zjist'])) {
            $meta['d_zjist'] = (string) $amend['d_zjist'];
        }
        if (!empty($amend['reason'])) {
            $meta['duvod'] = (string) $amend['reason'];
        }
        if ($type === 'po') {
            // IV. oddíl DPPDP9: iv1 = nově zjištěná daň (ř.340), iv2 = poslední známá,
            // iv3 = rozdíl. Celá čísla Kč. iv3 se odvozuje AŽ z zaokrouhlených iv1/iv2,
            // aby platila cross-kontrola EPO iv3 = iv1 − iv2 (žádný drift o 1 Kč z haléřů).
            $iv1 = (int) round((float) ($amend['new_tax'] ?? 0));
            $iv2 = (int) round((float) ($amend['last_known_tax'] ?? 0));
            $meta['kc_dppiv1'] = $iv1;
            $meta['kc_dppiv2'] = $iv2;
            $meta['kc_dppiv3'] = $iv1 - $iv2;
            // Ř. 4 až 6: daňová ztráta v absolutních hodnotách, jen s věcnou náplní.
            $iv4 = (int) round((float) ($amend['new_loss'] ?? 0));
            $iv5 = (int) round((float) ($amend['last_known_loss'] ?? 0));
            if ($iv4 > 0 || $iv5 > 0) {
                $meta['kc_dppiv4'] = $iv4;
                $meta['kc_dppiv5'] = $iv5;
                $meta['kc_dppiv6'] = $iv4 - $iv5;
            }
        } else {
            // 6. oddíl DPFDP7, ř. 78 až 83; rozdíly ze zaokrouhlených částek.
            $known = (int) round((float) ($amend['last_known_tax'] ?? 0));
            $found = (int) round((float) ($amend['new_tax'] ?? 0));
            $meta += ['kc_pzdp' => $known, 'kc_zjidp' => $found, 'kc_rozdil_dp' => $found - $known];
            $knownLoss = (int) round((float) ($amend['last_known_loss'] ?? 0));
            $foundLoss = (int) round((float) ($amend['new_loss'] ?? 0));
            if ($knownLoss > 0 || $foundLoss > 0) {
                $meta += ['kc_pzzt' => $knownLoss, 'kc_zjizt' => $foundLoss, 'kc_rozdil_zt' => $foundLoss - $knownLoss];
            }
        }
        return $meta;
    }

    /**
     * Meta pro zastoupení daňovým poradcem (`dan_por`/`pln_moc` + `zast_*`, viz
     * {@see TaxRepresentationService}). Datum "k čemu" je JEDNO místo pro všechny
     * volající: u finalizovaného přiznání (`$finalizedAt` != null) stav K DATU
     * FINALIZACE — jednou zmrazené přiznání nesmí měnit obsah podle toho, jestli
     * firma dnes (třeba o rok později) pořád má/nemá poradce; u draftu/náhledu
     * stav K DNEŠKU, protože nic zmrazené ještě není.
     *
     * @return array{representation: array<string,mixed>}
     */
    private function representationMeta(int $supplierId, ?string $finalizedAt): array
    {
        $date = $finalizedAt !== null ? substr($finalizedAt, 0, 10) : date('Y-m-d');

        return ['representation' => $this->representation->at($supplierId, $date)];
    }

    /**
     * Meta pro DPPO XML z reálného účetního období (hospodářský rok). Odvozuje
     * datumy zdaňovacího období (dd.mm.rrrr, vedoucí nuly dle EPO konvence) a typ_zo
     * dle §21a: A = kalendářní rok, B = hospodářský rok, D = období delší než 12 měsíců.
     *
     * @param array{starts_on?:string,ends_on?:string}|null $period
     * @return array{typ_dapdpp:string,zdobd_od?:string,zdobd_do?:string,typ_zo?:string}
     */
    private function periodMeta(int $supplierId, ?array $period, string $returnType): array
    {
        $meta = ['typ_dapdpp' => $returnType];
        if ($period === null || empty($period['starts_on']) || empty($period['ends_on'])) {
            return $meta;
        }
        $startsOn = substr((string) $period['starts_on'], 0, 10);
        $endsOn = substr((string) $period['ends_on'], 0, 10);
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startsOn);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $endsOn);
        if ($start === false || $end === false) {
            return $meta;
        }
        // typ_zo §21a odvozuje {@see TaxPeriodShape} — společné místo pro metu do
        // builderu i pro varování u atypického období (dřív tu byl tichý
        // fallback na „A", takže se přiznání s nerozpoznaným obdobím vydalo bez hlesu).
        return $meta + [
            'zdobd_od' => $start->format('d.m.Y'),
            'zdobd_do' => $end->format('d.m.Y'),
            'typ_zo' => TaxPeriodShape::typZoFor($startsOn, $endsOn, $returnType,
                $returnType === DppoReturnType::LIQUIDATION_ENTRY ? $this->liquidatedYearEnd($supplierId, $startsOn) : null),
        ];
    }

    /** Konec účetního roku, který vstup do likvidace rozdělil, nebo null, když období rozdělené není. */
    private function liquidatedYearEnd(int $supplierId, string $startsOn): ?string
    {
        $calendar = (new \MyInvoice\Repository\AccountingPeriodRepository($this->db))->fiscalCalendar($supplierId);
        $year = $calendar->fiscalYearOfDate($startsOn);

        return $calendar->isBeforeSplit($year) ? $calendar->periodEnd($calendar->next($year)) : null;
    }

    /**
     * @param array<string,mixed> $inputs
     * @return array{code:string,source:string,first_period:bool,founded_on:?string,needs_choice:bool}
     */
    public function dppoReturnType(int $supplierId, int $year, array $inputs, string $variant): array
    {
        // Opravné a dodatečné přiznání přebírá volbu z řádného, dokud nemá vlastní.
        $regular = $variant === 'radne' ? [] : (array) ($this->returns->find($supplierId, $year, 'po')['inputs'] ?? []);

        return (new DppoReturnType($this->db))->resolve(
            $supplierId,
            (new \MyInvoice\Repository\AccountingPeriodRepository($this->db))->findByYear($supplierId, $year),
            $inputs,
            $regular,
        );
    }

    /**
     * Podklady pro přílohu účetní závěrky (Epic DP — VetaUA/UB/UD/UZ, viz
     * private/APPENDIX-XML-MAPPING-SPEC.md). Best-effort: appendix je aditivní nadstavba
     * nad hlavní II. oddíl přiznání — chyba při čtení podkladů (chybějící mapování výkazů,
     * neuzavřené období apod.) appendix jen vynechá, nezpůsobí pád generování XML.
     *
     * VZZ se čte vždy v rozsahu 'full' bez ohledu na kategorii ÚJ (spec §6.c/§7.c) — oba
     * reálně ověřené vzorky (mikro ÚJ) podávaly VZZ v plném rozsahu, zkrácení je jen
     * dobrovolná volba účetního nad rámec zákonného minima.
     *
     * Best-effort NEZNAMENÁ tiché: dřív se chybějící/nezdařená příloha jen vynechala
     * (`return []`), takže přiznání odešlo bez VetaUA/UB/UD/UZ a nikdo se to nedozvěděl,
     * dokud to EPO nevytklo jako chybu 2602 „Není vložena příloha účetní závěrky" (reálné
     * podání 30. 8. 2026). Důvod vynechání teď jde ven přes `warnings`, ať to účetní vidí
     * v UI dřív, než podá.
     *
     * Přílohu v účetní závěrce (§ 39 vyhlášky — souvislý text: účetní metody, události po
     * rozvahovém dni…, kterou účetní vyplňuje v Účetnictví → Uzávěrka → Příloha v účetní
     * závěrce, {@see \MyInvoice\Service\Accounting\Reports\StatementNotesService}) proto
     * podání nese i jako SKUTEČNĚ PŘILOŽENÝ SOUBOR (`Prilohy/PredepsanaPriloha` kod=`PP_OPISPUV`,
     * dppdp9.xsd:6180/6234) — jiný obsah než rozpad rozvahy/VZZ po řádcích výše. Samostatný
     * krok, viz {@see buildStatementNotesAttachment()}.
     *
     * Ručně vyplněný vzor v EPO (ověřený fakt — zadavatel doložil snímkem, viz
     * DANE-PLAN.md) ukázal, že tahle příloha patří do PŘEDEPSANÉ přílohy s kódem
     * `PP_OPISPUV` (jeden řádek v tabulce příloh EPO), NE do obecné přílohy bez kódu —
     * dřív se stavěla jako `ObecnaPriloha`, což je špatná přihrádka.
     *
     * Stejnou cestou (`Prilohy/PredepsanaPriloha`) nese podání i další dvě přílohy, KDYŽ
     * je pro danou ÚJ § 18 odst. 2 ZoÚ vyžaduje (viz StatementSupplementPolicy):
     * přehled o peněžních tocích (`PP_PTOK`, {@see buildCashFlowAttachment()}) a přehled
     * o změnách vlastního kapitálu (`PP_ZVKAP`, {@see buildEquityChangesAttachment()}).
     * `PP_UZMUS` (IFRS závěrka) se NESTAVÍ — aplikace IFRS nepodporuje.
     *
     * POZOR — tohle NEODSTRAŇUJE chybu 2602: ověřeno proti zkušebnímu EPO 31. 8. 2026,
     * výtka „Není vložena příloha účetní závěrky" se s přiloženým souborem i bez něj
     * chová IDENTICKY (DANE-PLAN.md dodatek 13, §13.3) — příčinu se nepodařilo zjistit
     * (viz tam), přiložení souboru zůstává správné samo o sobě (§39 vyhláška), jen to není
     * lék na 2602. Přesun z ObecnaPriloha na PredepsanaPriloha/PP_OPISPUV na tohle nemá vliv
     * — je to strukturální oprava (správná přihrádka v EPO), ne pokus o odstranění 2602.
     *
     * @param array{id?:int,starts_on?:string,ends_on?:string} $period
     * @return array{balance_sheet?:array<string,mixed>,income_statement?:array<string,mixed>,category?:array<string,mixed>,settings?:array<string,mixed>,employees?:array{value:?float,source:string,warning:?string}|null,statement_notes_attachment?:array{content:string,filename:string,label:string},cash_flow_attachment?:array{content:string,filename:string,label:string},equity_changes_attachment?:array{content:string,filename:string,label:string},warnings:list<string>}
     */
    private function buildDppoAppendix(int $supplierId, array $period, int $fiscalYear = 0, ?array $customPdf = null): array
    {
        $periodId = (int) ($period['id'] ?? 0);
        if ($periodId <= 0) {
            return ['warnings' => [
                'Příloha účetní závěrky (VetaUA/UB/UD/UZ) nebyla k přiznání připojena — '
                . 'chybí navázané účetní období. EPO to při skutečném podání vytkne jako '
                . 'chybu 2602 „Není vložena příloha účetní závěrky". Vyberte/uzavřete '
                . 'účetní období v Účetnictví → Uzávěrka a přiznání vygenerujte znovu.',
            ]];
        }
        // Počet zaměstnanců (VetaS) nezávisí na výkazech: tabulka K ho nese i tehdy, když se
        // příloha závěrky sestavit nepodaří. Selhání zjištění nesmí shodit sestavení přiznání,
        // VetaS pak dosadí výchozí údaj firmy, případně 0 s varováním EPO 1704.
        $employeeWarnings = [];
        try {
            $employees = $this->averageEmployeesFor($supplierId, $periodId);
        } catch (\Throwable $e) {
            $employees = null;
            $employeeWarnings[] = 'Průměrný přepočtený počet zaměstnanců za období se nepodařilo zjistit ('
                . $e->getMessage() . '). Ověřte ho v Účetnictví → Uzávěrka → Nastavení uzávěrky a výkazů.';
        }
        try {
            $appendix = [
                'balance_sheet' => $this->statements->balanceSheet($supplierId, $periodId, null, 'auto'),
                'income_statement' => $this->statements->incomeStatement($supplierId, $periodId, null, 'full'),
                'category' => $this->categories->evaluate($supplierId, $periodId),
                'settings' => $this->supplierSettings->get($supplierId),
                'employees' => $employees,
                'warnings' => $employeeWarnings,
            ];
        } catch (\Throwable $e) {
            return ['employees' => $employees, 'warnings' => [
                'Příloha účetní závěrky (VetaUA/UB/UD/UZ) se nepodařilo sestavit ('
                . $e->getMessage() . ') — EPO to při skutečném podání vytkne jako chybu 2602 '
                . '„Není vložena příloha účetní závěrky". Ověřte, že je účetní období '
                . 'uzavřené a výkazy (rozvaha/VZZ) mají platné mapování, a přiznání '
                . 'vygenerujte znovu.',
                ...$employeeWarnings,
            ]];
        }

        array_push($appendix['warnings'], ...self::unbalancedSheetWarnings($appendix['balance_sheet']));

        // Rok pro pojmenování/popis příloh — přednost má explicitně předaný rok podání
        // (zdaňovací období DPPO nemusí být kalendářní), fallback na rok konce účetního
        // období, když volající rok nepředal (zpětná kompatibilita se stávajícími testy
        // přes reflexi, které tenhle parametr nezadávají).
        $attachmentYear = $fiscalYear > 0 ? $fiscalYear : (int) substr((string) ($period['ends_on'] ?? ''), 0, 4);

        // Součet velikosti e-příloh se hlídá napříč VŠEMI třemi (ne jen u jedné) — proto
        // sdílený $usedBytes, viz attachIfWithinBudget().
        $usedBytes = 0;
        $this->attachIfWithinBudget(
            $appendix,
            'statement_notes_attachment',
            'Příloha v účetní závěrce',
            $customPdf === null ? $this->buildStatementNotesAttachment($supplierId, $periodId, $period) : ['file' => $customPdf, 'warning' => null],
            $usedBytes,
        );

        if (StatementSupplementPolicy::requiredForCategory($appendix['category']['category'])) {
            $this->attachIfWithinBudget(
                $appendix,
                'cash_flow_attachment',
                'Přehled o peněžních tocích',
                $this->buildCashFlowAttachment($supplierId, $periodId, $attachmentYear),
                $usedBytes,
            );
            $this->attachIfWithinBudget(
                $appendix,
                'equity_changes_attachment',
                'Přehled o změnách vlastního kapitálu',
                $this->buildEquityChangesAttachment($supplierId, $periodId, $attachmentYear),
                $usedBytes,
            );
        }

        return $appendix;
    }

    /**
     * @param array<string,mixed> $balanceSheet
     * @return list<string>
     */
    private static function unbalancedSheetWarnings(array $balanceSheet): array
    {
        $checks = (array) ($balanceSheet['checks'] ?? []);
        if (!isset($checks['assets_net'], $checks['liabilities_total'])
            || abs((float) $checks['assets_net'] - (float) $checks['liabilities_total']) < PreFinalizeCheckService::EPS) {
            return [];
        }
        return [sprintf(
            'Rozvaha v příloze přiznání se nerovná (aktiva %s Kč, pasiva %s Kč). Obvykle v ní chybí výsledek '
            . 'hospodaření předchozího roku, jehož uzávěrka není dokončená. Zkontrolujte ji v Účetnictví → Rozvaha, '
            . 'uzavřete předchozí období a přiznání vygenerujte znovu.',
            number_format((float) $checks['assets_net'], 2, ',', ' '),
            number_format((float) $checks['liabilities_total'], 2, ',', ' '),
        )];
    }

    /**
     * Součet velikosti všech e-příloh (`Prilohy/PredepsanaPriloha`) v JEDNOM podání smí
     * být podle dokumentace XSD (dppdp9.xsd:6211) nejvýš 10 240 kB — kontroluje se na
     * velikost SOUBORU (před base64), protože to je částka, kterou dokumentace jmenuje.
     */
    private const STATEMENT_NOTES_MAX_BYTES = DppoStatementPdf::MAX_BYTES;

    /**
     * Připojí e-přílohu k appendixu, jen když se s dosavadním součtem vejde do limitu
     * `STATEMENT_NOTES_MAX_BYTES` — limit XSD (dppdp9.xsd:6211) je na SOUČET všech e-příloh
     * podání, ne na jednu, takže se musí hlídat SPOLEČNÝM `$usedBytes` napříč voláními pro
     * všechny tři možné přílohy (viz buildDppoAppendix()), ne nezávisle per příloha.
     * Warning z `$built` (chyba sestavení/renderu, nekompletní obsah) se propíše vždy,
     * bez ohledu na to, jestli přiložení proběhlo.
     *
     * @param array<string,mixed> $appendix
     * @param array{file:?array{content:string,filename:string,label:string},warning:?string} $built
     */
    private function attachIfWithinBudget(array &$appendix, string $key, string $label, array $built, int &$usedBytes): void
    {
        if ($built['warning'] !== null) {
            $appendix['warnings'][] = $built['warning'];
        }
        $file = $built['file'];
        if ($file === null) {
            return;
        }
        $size = strlen((string) $file['content']);
        if ($usedBytes + $size > self::STATEMENT_NOTES_MAX_BYTES) {
            $appendix['warnings'][] = sprintf(
                '%s má %s kB — se součtem dosavadních e-příloh podání (%s kB) by přesáhl '
                . 'limit 10 240 kB, proto se K PŘIZNÁNÍ NEPŘIPOJIL(A) (raději vůbec než přes '
                . 'limit). Podejte přiznání a přílohu doručte finančnímu úřadu samostatně '
                . '(mimo XML podání).',
                $label,
                number_format($size / 1024, 0, ',', ' '),
                number_format($usedBytes / 1024, 0, ',', ' '),
            );
            return;
        }
        $appendix[$key] = $file;
        $usedBytes += $size;
    }

    /**
     * Vyrobí PDF „Příloha v účetní závěrce" (§ 18/1/c ZoÚ, § 39/39a/39b vyhl. 500/2002,
     * {@see \MyInvoice\Service\Accounting\Reports\StatementNotesService::build()} +
     * {@see \MyInvoice\Service\Pdf\StatementNotesPdfRenderer}) pro vložení do podání jako
     * `Prilohy/PredepsanaPriloha` kod=`PP_OPISPUV` — dokument, který zákon k závěrce žádá
     * (viz {@see buildDppoAppendix()} nad touto metodou).
     *
     * NEŘEŠÍ EPO chybu 2602 „Není vložena příloha účetní závěrky" — ověřeno proti
     * zkušebnímu EPO 31. 8. 2026, výtka se s přiloženým souborem i bez něj chová
     * IDENTICKY (DANE-PLAN.md dodatek 13). Přiložit soubor je přesto správné samo o
     * sobě (dokumentuje splnění § 39), varovné texty níže proto NEslibují, že 2602 zmizí.
     *
     * Soubor VĚDOMĚ nevloží (vrátí `file: null` + `warning`), místo aby ho tiše
     * ořízla/vynechala, ve dvou situacích:
     *   1) příloha není kompletní (účetní nevyplnila některou z povinných sekcí) —
     *      vložit prázdný/poloprázdný dokument do ostrého podání by bylo HORŠÍ než ho
     *      nevložit vůbec (vypadalo by to jako splněná povinnost, ačkoli není);
     *   2) načtení/render selže.
     * Limit velikosti e-příloh (10 240 kB SOUČTOVĚ, ne per soubor) hlídá až volající
     * {@see attachIfWithinBudget()} — tahle metoda ho sama neřeší, protože v okamžiku
     * jejího běhu ještě neví, kolik místa zabraly ostatní přílohy.
     *
     * @param array{starts_on?:string,ends_on?:string} $period
     * @return array{file:?array{content:string,filename:string,label:string},warning:?string}
     */
    private function buildStatementNotesAttachment(int $supplierId, int $periodId, array $period): array
    {
        $decree = (new AccountingDecreeService($this->db))->forYear($supplierId, (int) ($period['fiscal_year'] ?? substr($period['ends_on'], 0, 4)));
        $path = sprintf(
            'Účetnictví → Uzávěrka a přiznání → Příloha v účetní závěrce (/accounting/periods/%d/statement-notes).',
            $periodId,
        );
        try {
            $notes = $this->statementNotes->build($supplierId, $periodId);
        } catch (\Throwable $e) {
            return ['file' => null, 'warning' =>
                'Příloha v účetní závěrce (§ 39 vyhlášky 500/2002 Sb.) se nepodařilo načíst ('
                . $e->getMessage() . ') — k přiznání se PŘIPOJIT NEMOHLA jako soubor. Ověřte v: ' . $path];
        }

        if ($notes['missing'] !== []) {
            return ['file' => null, 'warning' =>
                'Příloha v účetní závěrce (§ 39 vyhlášky 500/2002 Sb.) není vyplněná celá — chybí '
                . count($notes['missing']) . ' povinných sekcí, proto se k přiznání NEPŘIPOJILA jako '
                . 'soubor. Doplňte v: ' . $path];
        }

        try {
            $pdf = $this->statementNotesPdf->render([
                'notes'  => $notes,
                'entity' => $this->statements->entityHeader($supplierId),
                'period' => ['starts_on' => $period['starts_on'] ?? null, 'ends_on' => $period['ends_on'] ?? null],
            ]);
        } catch (\Throwable $e) {
            return ['file' => null, 'warning' =>
                'Příloha v účetní závěrce (§ 39 vyhlášky 500/2002 Sb.) se nepodařilo vyrenderovat '
                . 'do PDF (' . $e->getMessage() . ') — k přiznání se NEPŘIPOJILA jako soubor. '
                . 'Vygenerujte přiznání znovu; opakuje-li se to, ověřte obsah v: ' . $path];
        }

        $fiscalYear = (int) ($notes['fiscal_year'] ?? 0);
        return ['file' => [
            'content'  => $pdf,
            'filename' => sprintf('priloha-ucetni-zaverky-%d.pdf', $fiscalYear),
            // Rámec 500 drží původní název přílohy v podání (§ 39); 504 cituje jen vyhlášku.
            'label'    => $decree === '500'
                ? sprintf('Příloha v účetní závěrce za rok %s (§ 39 vyhl. 500/2002 Sb.)', FiscalPeriodKey::label($fiscalYear))
                : sprintf('Příloha v účetní závěrce za rok %s (vyhl. %s/2002 Sb.)', FiscalPeriodKey::label($fiscalYear), $decree),
        ], 'warning' => null];
    }

    /**
     * Přehled o peněžních tocích (§ 18 odst. 2 ZoÚ, § 40–43 vyhl. 500/2002 Sb.) jako
     * `Prilohy/PredepsanaPriloha` kod=`PP_PTOK`. STEJNÝ zdroj dat jako uzávěrkový balíček
     * ({@see \MyInvoice\Service\Export\ClosingPackageService}, část `cash_flow`) — žádný
     * druhý generátor, jen jiný výstupní kontejner (příloha DPPO místo souboru v ZIPu).
     *
     * Volá se, pokud {@see StatementSupplementPolicy::requiredForCategory()} vrátí true (přehled je pro tuto
     * ÚJ povinný) — proto je selhání sestavení/renderu vždy warning „je povinný, ale…",
     * ne tiché vynechání.
     *
     * @return array{file:?array{content:string,filename:string,label:string},warning:?string}
     */
    private function buildCashFlowAttachment(int $supplierId, int $periodId, int $fiscalYear): array
    {
        try {
            $data = $this->cashFlowStatement->build($supplierId, $periodId);
            $data['entity'] = $this->statements->entityHeader($supplierId);
            $pdf = $this->cashFlowPdf->render($data);
        } catch (\Throwable $e) {
            return ['file' => null, 'warning' =>
                'Přehled o peněžních tocích (§ 18 odst. 2 ZoÚ) je pro tuto účetní jednotku '
                . 'povinnou součástí závěrky, ale nepodařilo se ho sestavit (' . $e->getMessage()
                . ') — k přiznání se NEPŘIPOJIL. Ověřte v Účetnictví → Uzávěrka → Přehledy podle '
                . '§ 18/2 a přiznání vygenerujte znovu.'];
        }
        // Nesedící přehled (chybný protiúčet apod.) se přesto přiloží — stejné chování
        // jako uzávěrkový balíček (viz ClosingPackageService::run()): vada v datech se
        // hlásí warningem, ne tichým vynecháním povinné přílohy.
        $warning = ($data['reconciles'] ?? true) !== true
            ? 'Přehled o peněžních tocích v příloze DPPO nesedí (počáteční stav + čistý tok '
                . '≠ konečný stav) — přiložen je i tak, ale ověřte účtování peněžních prostředků.'
            : null;
        return ['file' => [
            'content'  => $pdf,
            'filename' => sprintf('prehled-penezni-toky-%d.pdf', $fiscalYear),
            'label'    => sprintf('Přehled o peněžních tocích za rok %s (§ 18 odst. 2 ZoÚ)', FiscalPeriodKey::label($fiscalYear)),
        ], 'warning' => $warning];
    }

    /**
     * Přehled o změnách vlastního kapitálu (§ 18 odst. 2 ZoÚ, § 44 vyhl. 500/2002 Sb.)
     * jako `Prilohy/PredepsanaPriloha` kod=`PP_ZVKAP`. Stejná logika jako
     * {@see buildCashFlowAttachment()} (stejný zdroj dat jako uzávěrkový balíček, volá
     * se jen když je přehled povinný, nesedící přehled se přiloží s warningem).
     *
     * @return array{file:?array{content:string,filename:string,label:string},warning:?string}
     */
    private function buildEquityChangesAttachment(int $supplierId, int $periodId, int $fiscalYear): array
    {
        try {
            $data = $this->equityChangesStatement->build($supplierId, $periodId);
            $data['entity'] = $this->statements->entityHeader($supplierId);
            $pdf = $this->equityChangesPdf->render($data);
        } catch (\Throwable $e) {
            return ['file' => null, 'warning' =>
                'Přehled o změnách vlastního kapitálu (§ 18 odst. 2 ZoÚ) je pro tuto účetní '
                . 'jednotku povinnou součástí závěrky, ale nepodařilo se ho sestavit ('
                . $e->getMessage() . ') — k přiznání se NEPŘIPOJIL. Ověřte v Účetnictví → '
                . 'Uzávěrka → Přehledy podle § 18/2 a přiznání vygenerujte znovu.'];
        }
        $warning = ($data['reconciles'] ?? true) !== true
            ? 'Přehled o změnách vlastního kapitálu v příloze DPPO nesedí u některé složky '
                . '— přiložen je i tak, ale ověřte účtování vlastního kapitálu.'
            : null;
        return ['file' => [
            'content'  => $pdf,
            'filename' => sprintf('prehled-zmeny-vlastniho-kapitalu-%d.pdf', $fiscalYear),
            'label'    => sprintf('Přehled o změnách vlastního kapitálu za rok %s (§ 18 odst. 2 ZoÚ)', FiscalPeriodKey::label($fiscalYear)),
        ], 'warning' => $warning];
    }

    /** Přehledy pojistného OSVČ (jen FO). @return array<string,mixed> */
    public function getInsurance(int $supplierId, int $year, string $type): array
    {
        $this->assertType($type);
        if ($type !== 'fo') {
            throw new TaxReturnException('invalid_type', 'Přehledy pojistného jsou jen pro fyzické osoby (OSVČ).', 400);
        }
        return $this->insurance->build($supplierId, $year)
            + ['cssz_xml_available' => CsszPrehledXmlBuilder::supportsYear($year)];
    }

    /** PDF Přehledů pojistného OSVČ. @return array{pdf:string,filename:string} */
    public function insurancePdf(int $supplierId, int $year, string $type): array
    {
        $summary = $this->getInsurance($supplierId, $year, $type);
        $supplier = $this->loadSupplier($supplierId);
        $pdf = $this->insurancePdf->render([
            'summary' => $summary,
            'supplier' => [
                'name' => (string) ($supplier['company_name'] ?? ''),
                'ic' => (string) ($supplier['ic'] ?? ''),
                'dic' => (string) ($supplier['dic'] ?? ''),
            ],
        ]);
        return ['pdf' => $pdf, 'filename' => sprintf('prehledy-pojistne-%04d.pdf', $year)];
    }

    /**
     * E11 — PDF „Přehled OSVČ pro zdravotní pojišťovnu" ve struktuře oficiálního formuláře.
     * Čísla (VZ, pojistné, zálohy, doplatek) ze STEJNÉHO zdroje jako sociální přehled
     * ({@see InsuranceSummaryService::build()} → větev `health`), aby platila parita.
     *
     * @return array{pdf:string,filename:string}
     */
    public function healthInsurancePdf(int $supplierId, int $year, string $type): array
    {
        $summary = $this->getInsurance($supplierId, $year, $type);
        $supplier = $this->loadSupplierHealth($supplierId);
        $pdf = $this->healthOverviewPdf->render([
            'summary' => $summary,
            'supplier' => $supplier,
            'insurer' => $this->healthInsurer((string) ($supplier['health_insurance_code'] ?? '')),
        ]);
        return ['pdf' => $pdf, 'filename' => sprintf('prehled-osvc-zp-%04d.pdf', $year)];
    }

    /**
     * Číselník je sdílený s mzdovou agendou ({@see HealthInsurers}).
     * Tady zůstává tolerantní: neznámý kód se do PDF vytiskne bez názvu,
     * aby se Přehled OSVČ pro ZP dal vygenerovat i s rozpracovaným nastavením.
     *
     * @return array{code:string,name:string}
     */
    private function healthInsurer(string $code): array
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        return ['code' => $code, 'name' => HealthInsurers::name($code) ?? ''];
    }

    /** @return array<string,mixed> */
    private function loadSupplierHealth(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.company_name, s.street, s.city, s.zip,
                    s.ic, s.dic, s.email, s.phone,
                    s.street_number_pop, s.street_number_orient,
                    s.health_insurance_number, s.health_insurance_code
               FROM supplier s WHERE s.id = ?"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new TaxReturnException('supplier_not_found', 'Firma nenalezena.', 404);
        }
        return $row;
    }

    /**
     * Vygeneruje validovanou datovou větu ČSSZ „Přehled OSVČ" (XML) a zarchivuje
     * (tax_submissions, form_code podle ročníku z {@see CsszPrehledForm}: 2025 = 'osvc25',
     * 2026 = 'osvc26'). Jen FO/OSVČ. Přímé odeslání = uživatel.
     *
     * @return array{xml:string,form_code:string,filename:string,validation_status:string,validation_errors:list<string>,submission_id:int,warnings:list<string>}
     */
    public function generateCsszXml(int $supplierId, int $year, string $type, ?int $userId): array
    {
        $this->assertType($type);
        if ($type !== 'fo') {
            throw new TaxReturnException('invalid_type', 'Přehled ČSSZ je jen pro fyzické osoby (OSVČ).', 400);
        }
        $formCode = CsszPrehledForm::formCode($year);
        $summary = $this->insurance->build($supplierId, $year);
        $supplier = $this->loadSupplierCssz($supplierId);
        $meta = [
            'productVersion' => $this->loadAppVersion() ?? '0',
            'typ' => 'N',
            'fill_date' => (new \DateTimeImmutable())->format('Y-m-d'),
            // OSVC26 oddíl H: ř. 41 „daňové přiznání podává daňový poradce" ze stejného
            // zdroje jako `dan_por` v DPFO ({@see representationMeta()}).
            'tax_advisor' => TaxRepresentationService::isTaxAdvisor(
                $this->representationMeta($supplierId, null)['representation'],
            ),
        ];
        $built = $this->csszXml->build($supplier, $year, $summary, $meta);

        $archived = $this->archiver->archive(
            $supplierId, $formCode, $year, null, null,
            $built['xml'], ['insurance' => 'social', 'warnings' => $built['warnings']], $userId,
        );

        return [
            'xml' => $built['xml'],
            'form_code' => $formCode,
            'filename' => sprintf('prehled-osvc-cssz-%04d.xml', $year),
            'validation_status' => (string) $archived['validation_status'],
            'validation_errors' => (array) $archived['validation_errors'],
            'submission_id' => (int) $archived['submission_id'],
            'warnings' => $built['warnings'],
        ];
    }

    // ── Interní ────────────────────────────────────────────────────────────

    public function isNonprofit(int $supplierId, int $year, string $type): bool
    {return $type === 'po' && (new AccountingDecreeService($this->db))->forYear($supplierId, $year) === '504';}

    public function nonprofitEntityProof(int $supplierId, int $periodId): array
    {
        // Kategorie ÚJ (§ 1b ZoÚ) jde do VetaD.kat_uj; EPO ji vyžaduje i u neziskové organizace.
        // Nezdar vyhodnocení podání nezastaví, kat_uj pak chybí stejně jako dřív.
        try {
            $category = $this->categories->evaluate($supplierId, $periodId);
        } catch (\Throwable) {
            $category = null;
        }
        return ['supplier' => $this->loadSupplier($supplierId), 'representation' => $this->representationMeta($supplierId, null), 'settings' => $this->supplierSettings->get($supplierId), 'employees' => $this->averageEmployeesFor($supplierId, $periodId), 'notes' => $this->statementNotes->build($supplierId, $periodId), 'entity_header' => $this->statements->entityHeader($supplierId), 'category' => $category];
    }

    /**
     * Zaměstnanci účetního období pro VetaS bez rozpisu návrhu (ten do podání ani do
     * uloženého dokladu neztratitelného podání nepatří).
     *
     * @return array{value:?float,source:string,warning:?string}|null
     */
    private function averageEmployeesFor(int $supplierId, int $periodId): ?array
    {
        $period = (new \MyInvoice\Repository\AccountingPeriodRepository($this->db))->findById($supplierId, $periodId);
        if ($period === null) {
            return null;
        }
        $resolved = $this->averageEmployees->forPeriod($supplierId, $period);
        return ['value' => $resolved['value'], 'source' => $resolved['source'], 'warning' => $resolved['warning']];
    }

    /** @param list<int> $keepNegativeLines důkaz v podobě starších záznamů se záporným řádkem (jen pro porovnání podkladů s takovým záznamem)
     *  @param bool $lockConstants se zámkem konstant musí být otevřená transakce */
    public function currentNonprofitProof(int $supplierId,int $year,array $inputs,array $keepNegativeLines=[],bool $lockConstants=true):array
    {
        $record=$this->compute($supplierId,$year,'po',$inputs,keepNegativeLines:$keepNegativeLines,lockConstants:$lockConstants)['podklady']['nonprofit_calculation']??null;if(!is_array($record))throw new TaxReturnException('nonprofit_dppo_stored_proof_invalid','Aktuální důkaz DPPO 504 nelze sestavit.',409);return$record;
    }

    private function assertAccountingDecree(int $supplierId, int $year, string $type, string $operation = Dppo504CapabilityService::COMPUTE): void
    {
        if ($type === 'po') {
            (new AccountingDecreeService($this->db))->assertDppoSupported($supplierId, $year, $operation);
        }
    }

    /**
     * Text chyby finalizace blokované předfinalizační kontrolou.
     *
     * @param list<array<string,mixed>> $checks nesplněné blokující kontroly
     */
    private static function blockingMessage(array $checks): string
    {
        $parts = [];
        foreach ($checks as $check) {
            $value = (array) ($check['value'] ?? []);
            $parts[] = $check['key'] === 'draft_assets_551'
                ? sprintf(
                    'Karty majetku v konceptu (%d) mají v deníku roku účetní odpisy %s Kč, ke kterým přiznání nemá daňový odpis. '
                    . 'Karty doplňte a zařaďte do užívání (Majetek), pak přiznání finalizujte.',
                    (int) ($value['assets'] ?? 0),
                    number_format((float) ($value['amount'] ?? 0), 2, ',', ' '),
                )
                : ($check['key'] === 'accounting_decree_xml' ? \MyInvoice\I18n\ErrorCatalog::lookup(AccountingDecreeService::OTHER_DECREE . $value['decree'], \MyInvoice\I18n\Locale::current())
                    : ($check['key'] === \MyInvoice\Service\Accounting\Closing\MisclassifiedClosingEntries::CHECK_KEY
                    ? sprintf(
                        'Deník roku obsahuje %d ručních zápisů, které převádějí výsledkové účty na 710/702 (uzávěrka původního programu). '
                        . 'Výsledek hospodaření je bez nich nulový. Přeznačte je na převzatou uzávěrku nebo je stornujte, pak přiznání finalizujte.',
                        (int) ($value['transfers_pl'] ?? 0),
                    )
                    : ($check['key'] === 'period_status'
                        ? 'Pro rok přiznání neexistuje účetní období, přiznání by neslo nuly nepodložené účetnictvím. '
                            . 'Založte účetní období roku, nebo přiznání podané jinde převezměte (záložka Export, Rekonciliace proti podanému přiznání).'
                        : ($check['key'] === 'nonprofit_notes'
                            ? 'Příloha účetní závěrky 504 není úplná, nevyplněných částí: ' . (int) ($value['missing'] ?? 0) . '. Doplňte ji v uzávěrce (Příloha v účetní závěrce), nebo k přiznání nahrajte vlastní PDF.'
                        : (in_array($check['key'], ['deduction_deadline', 'cost_corrections'], true)
                            ? implode(' ', (array) ($value['issues'] ?? []))
                            : 'Předfinalizační kontrola ' . $check['key'] . ' blokuje finalizaci.')))));
        }
        // Jen hlášky oprav nákladů a vyhlášky jsou přeložené, ostatní zůstávají i s úvodem česky.
        $intro = 'Přiznání nejde finalizovat.';
        if (in_array(array_column($checks, 'key'), [['cost_corrections'], ['accounting_decree_xml']], true)) $intro = \MyInvoice\I18n\ErrorCatalog::lookup($intro, \MyInvoice\I18n\Locale::current());

        return $intro . ' ' . implode(' ', $parts);
    }

    /**
     * @param array<string,mixed> $inputs
     * @param bool $lockConstants u DPPO 504 zamkne do konce transakce konstanty, ze kterých se počítá daň i lhůty ztráty:
     *        uložení vstupů, finalizace, brána podání a použití daňové úspory. Čtení nezamyká.
     *        Odečet ztráty zamyká konstanty navíc sám ({@see TaxLossService::allocationPlan()}), i u vyhlášky 500 a DPFO.
     * @param ?int $variantSeq pořadí dodatečného přiznání, podle něj se hledá předchozí podané. Null má dopočet
     *        finálního přiznání bez uloženého výpočtu, jehož rozdíl se dál počítá z posledního finálního, a volání,
     *        která rozdílový blok nečtou.
     * @return array{result:array<string,mixed>,podklady:array<string,mixed>,warnings:list<string>,
     *   last_known?:array{source:?string,tax:?float,loss:?float,final_differs:bool}}
     */
    private function compute(int $supplierId, int $year, string $type, array $inputs, string $variant = 'radne', ?\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoInputProblems $problems = null, array $keepNegativeLines = [], bool $lockConstants = false, ?int $variantSeq = null): array
    {
        $this->assertAccountingDecree($supplierId, $year, $type);
        try {
            // DPPO: sazba a konstanty roku prvního dne zdaňovacího období (prodloužené první
            // období 10. 11. 2026 – 31. 12. 2027 s labelem 2027 bere konstanty 2026).
            $const = $type === 'po'
                ? $this->constants->forTaxPeriod((new \MyInvoice\Repository\AccountingPeriodRepository($this->db))->findByYear($supplierId, $year), $year)
                : $this->constants->forExactYear($year);
        } catch (\OutOfRangeException $e) {
            throw new TaxReturnException('missing_tax_constants', $e->getMessage(), 422);
        }

        if ($type === 'po') {
            if ($problems === null) {
                $data = $this->dppoData->gather($supplierId, $year, $inputs, keepNegativeLines: $keepNegativeLines);
            } else {
                $data = $problems->gathered(fn (): array => $this->dppoData->gather($supplierId, $year, $problems->inputs(), $problems));
                $inputs = $problems->inputs();
            }
            // Až po podkladech firmy: zápisy různých firem tak berou společný řádek konstant ve stejném pořadí jako dosud.
            if ($lockConstants && $data['accounting_decree'] === '504') {
                try {
                    $const = $this->constants->forTaxPeriod($data['period'], $year, true);
                } catch (\OutOfRangeException $e) {
                    throw new TaxReturnException('missing_tax_constants', $e->getMessage(), 422);
                }
            }
            $result = $this->dppoCalc->compute($data, $inputs, $const);
            $newTax = (float) ($result['summary']['total_tax'] ?? 0);
            $podklady = [
                'accounting_decree' => $data['accounting_decree'],
                // Právní forma: formulář podle ní nabízí výjimku z § 34 odst. 3 (o.p.s.)
                // a odkaz do nastavení firmy, když chybí.
                'legal_form' => $data['legal_form'] ?? null,
                'period' => $data['period'],
                'return_type' => $this->dppoReturnType($supplierId, $year, $inputs, $variant),
                'vh' => $data['vh'],
                'non_deductible_costs' => $data['non_deductible_costs'],
                ...isset($data['non_deductible_groups']) ? ['non_deductible_groups' => $data['non_deductible_groups']] : [],
                'depreciation' => $data['depreciation'],
                'depreciation_warnings' => $data['depreciation_warnings'] ?? [],
                'disposal_nondeductible_residual' => $data['disposal_nondeductible_residual'],
                'disposals' => $data['disposals'],
                'securities_sale' => $data['securities_sale'] ?? SecuritiesSaleCostLimit::empty(),
                // Feature 1 (projekce VH) + Feature 2 (auto-návrhy §25/§20/§34) pro náhled DPPO.
                'closing_projection' => $data['closing_projection'] ?? null,
                'suggestions' => $data['suggestions'] ?? ['addbacks' => [], 'deductions' => []],
                // Volba bankovního účtu pro vrácení přeplatku (VetaNP) — appka dřív vybírala
                // za poplatníka (první aktivní CZK účet); FE z `bank_accounts` staví výběr,
                // `bank_account` je efektivně použitý (výchozí, nebo `inputs.bank_account_id`).
                'bank_account' => $data['bank_account'] ?? null,
                'bank_accounts' => $data['bank_accounts'] ?? [],
            ];
            if ($data['accounting_decree'] === '504') {
                [$yearLoss,$appliedLoss]=$this->lossFigures('po',$result);
                try {
                    $data['loss_appendix']=$this->losses->dppoAppendixCard($supplierId,$year,$data['period'],$appliedLoss,$yearLoss,$lockConstants);
                } catch (TaxReturnException $e) {
                    if ($problems === null || !$problems->lossAppendixFailed($e)) throw $e;
                    $data['loss_appendix']=DppoLossAppendix::unavailable($data['period']);
                }
                $data['source_manifest']['loss_appendix_hash']=$data['loss_appendix']['proof_hash'];
                $capture = \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStoredProof::capture($data, $inputs, $const, $this->nonprofitEntityProof($supplierId, (int) $data['period']['id']), $podklady['return_type']['code']);
                $podklady += ['nonprofit' => $data['nonprofit'], 'statements' => $data['statements'], 'nonprofit_calculation' => $capture];
                $podklady['source_manifest'] = $data['source_manifest'] + ['nonprofit_filing_proof_hash' => $capture['filing_proof_hash'], 'nonprofit_data_manifest_hash' => \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::hash($data['source_manifest'])];
            }
            $warnings = array_merge($data['warnings'], $result['warnings']);
            $periodStart = (string) ($data['period']['starts_on'] ?? sprintf('%04d-01-01', $year));
            if (!EpoFormPeriods::dppoAcceptsStart($periodStart, $podklady['return_type']['code'], $data['period']['ends_on'] ?? null)) {
                $warnings[] = EpoFormPeriods::dppoUnsupportedWarning($periodStart);
            }
        } else {
            // DPFO — §6–§10, Příloha 1 §7 (kasová báze / paušál / VH pro double_entry).
            // Dřív uložené vstupy mohou nést jednořádkový agregát § 10; převede se na
            // položku i tady, aby přepočet starého draftu nešel bez podkladu Přílohy č. 2.
            $inputs = Section10Codebook::mergeLegacyAggregate($inputs);
            $data = $this->dpfoData->gather($supplierId, $year, $inputs);
            $result = $this->dpfoCalc->compute($data, $inputs, (array) $data['profile'], $const);
            // Příloha k ř. 44 (VetaM) z evidence ztrát; pokryje-li celý odpočet, odpadá
            // výzva k ručnímu doložení samostatné přílohy.
            $lossAppendix = $this->losses->dpfoAppendixRows($supplierId, $year, (float) ($result['fields']['kc_ztrata2'] ?? 0));
            if ($lossAppendix !== []) {
                $result['loss_appendix'] = $lossAppendix;
                $result['warnings'] = array_values(array_filter(
                    (array) $result['warnings'],
                    static fn (string $w): bool => !str_contains($w, 'povinnou samostatnou přílohu'),
                ));
            }
            // Ř. 79 (pokyny DPFDP7): daň po slevách včetně § 16a, daňový bonus záporně. `tax` je jen ř. 74.
            $newTax = (float) ($result['summary']['final_tax'] ?? 0);
            $podklady = [
                'year' => $year,
                's7_income' => $data['s7_income'],
                's7_expenses' => $data['s7_expenses'],
                's7_base' => $data['s7_base'],
                'expense_mode' => $data['expense_mode'],
                'expense_rate' => $data['expense_rate'],
                'is_vat_payer' => $data['is_vat_payer'],
                'accounting_mode' => $data['accounting_mode'],
                'profile' => $data['profile'],
                'profile_saved' => $data['profile_saved'] ?? true,
                'activities' => $data['activities'] ?? [],
                'closing' => $data['closing'] ?? null,
                'blocking_issues' => $data['blocking_issues'] ?? [],
                'source_manifest' => $data['source_manifest'] ?? [],
                'child_bonus_min_income' => $const['child_bonus_min_income'] ?? 0,
                // Číselník druhů ostatních příjmů § 10 (sloupec 1 a 5 Přílohy č. 2) —
                // jediný zdroj pravdy je {@see Section10Codebook}, formulář ani API si
                // seznam písmen nedrží vlastní.
                'section10_codebook' => Section10Codebook::forApi(),
                // Mzdy (`kc_dpfmz18`): co nabídla mzdová agenda, aby formulář ukázal,
                // odkud předvyplněná hodnota je a že jde ručně přebít.
                'payroll_gross' => $data['payroll_gross'] ?? null,
            ];
            $warnings = array_merge($data['warnings'], $result['warnings']);
            if (!EpoFormPeriods::dpfoAcceptsYear($year)) {
                $warnings[] = EpoFormPeriods::dpfoUnsupportedWarning($year);
            }
        }

        // Fáze E nález N2: zadaná ztráta k uplatnění (§34) MUSÍ jít proti evidenci
        // (tax_losses) — bez kontroly by fat-finger vstup (např. 1 200 000 místo 120 000)
        // prošel kalkulátorem (ten jen ořízne do výše ř. 41/§7-10, ne proti evidenci) a
        // v XML/kc_ztrata2 by se uplatnila neexistující ztráta → podhodnocená daň beze stopy.
        // Při výpočtu jde o VÝRAZNÉ varování; finalizace pak odpočet nad evidencí odmítne
        // s 409 loss_allocation_insufficient (TaxLossService::assertExact). Historickou ztrátu
        // vzniklou před zavedením evidence je proto nutné do evidence nejprve doplnit.
        $requestedLoss = max(0.0, (float) ($inputs['loss_carryforward'] ?? 0));
        if ($requestedLoss > 0.0) {
            $available = (float) ($this->losses->card($supplierId, $year, $type)['available_total'] ?? 0.0);
            if ($requestedLoss > $available + 0.01) {
                $warnings[] = 'POZOR: zadaná ztráta k uplatnění (' . number_format($requestedLoss, 0, ',', ' ')
                    . ' Kč) PŘESAHUJE evidovanou dostupnou ztrátu (' . number_format($available, 0, ',', ' ')
                    . ' Kč, karta Daňové ztráty §34). Ověřte částku PŘED finalizací přiznání — pokud jde o '
                    . 'historickou ztrátu vzniklou před zavedením evidence v systému, doplňte ji nejprve do evidence.';
            }
        }

        // Odečet ztráty musí jít přiřadit k evidovaným ztrátám stejně, jako to udělá finalizace
        // ({@see TaxLossService::allocationPlan()}); jinak by předfinalizační kontrola pustila
        // přiznání, které finalizace odmítne (409/422).
        [$yearLossPreview, $appliedLossPreview] = $this->lossFigures($type, $result);
        if ($appliedLossPreview > 0.0) {
            $lastFinal = $this->returns->findLastFinalized($supplierId, $year, $type);
            $owner = $this->returns->find($supplierId, $year, $type, $variant);
            $problem = $this->losses->previewAllocationProblem($supplierId, $type, $year, $appliedLossPreview,
                $lastFinal === null ? null : (int) $lastFinal['id'], $owner === null ? null : (int) $owner['id']);
            if ($problem !== null) {
                $podklady['loss_allocation_error'] = $problem;
            }
        }
        // Tabulka E přílohy č. 1 (DPPO 500): ř. 230 musí souhlasit se sloupcem 4 celkem (XSD).
        if ($type === 'po' && ($podklady['accounting_decree'] ?? '500') !== '504' && is_array($podklady['period'] ?? null)
            && !isset($podklady['loss_allocation_error'])) {
            try {
                $podklady['loss_appendix'] = $this->losses->dppoLedgerAppendixCard($supplierId, $year, (array) $podklady['period'], $appliedLossPreview, $yearLossPreview);
            } catch (TaxReturnException $e) {
                $podklady['loss_allocation_error'] = ['code' => $e->errorCode, 'message' => $e->getMessage()];
            }
        }

        // Dodatečné přiznání — rozdílový blok vůči poslední známé dani.
        $lastKnown = [];
        if ($variant === 'dodatecne') {
            $lastKnown = $variantSeq !== null
                ? (new LastKnownTaxBaseline($this->db))->forAdditional($supplierId, $year, $type, $variantSeq)
                : [
                    'source' => null, 'final_differs' => false,
                    'tax' => $this->returns->findLastKnownTax($supplierId, $year, $type, false),
                    'loss' => $this->returns->findLastKnownLoss($supplierId, $year, $type),
                ];
            $newLoss = $type === 'po'
                ? max(0.0, -(float) ($result['summary']['base_after_partners'] ?? $result['summary']['base'] ?? 0))
                : (float) ($result['summary']['year_tax_loss'] ?? 0);
            $amend = $this->amendmentBlock($inputs, $newTax, $newLoss, $lastKnown);
            if ($type === 'fo' && (float) ($result['summary']['separate_base_tax'] ?? 0) > 0.0) {
                $amend['warnings'][] = 'Dodatečné přiznání: ř. 79 a 80 už obsahují daň ze samostatného základu podle § 16a, kterou v EPO doplňujete ručně. '
                    . 'Ověřte, že ji obsahuje i poslední známá daň na ř. 78, pokud jste ji uvedli v podaném přiznání.';
            }
            $result['amendment'] = $amend;
            if (!empty($amend['warnings'])) {
                $warnings = array_merge($warnings, $amend['warnings']);
            }
        }

        return ['result' => $result, 'podklady' => $podklady, 'warnings' => $warnings] + ($lastKnown === [] ? [] : ['last_known' => $lastKnown]);
    }

    /**
     * Výpočet konceptu, který neskončí na uloženém vstupu zneplatněném změnou jinde: počítá bez něj a vypíše ho
     * v `podklady.invalid_inputs`. Při vadné příloze ztrát uložené údaje použije a vypíše jen důvod (`removal` je null). Výsledek je předběžný a finalizaci blokuje {@see PreFinalizeCheckService}. Jen pro
     * zobrazení a opravu konceptu; finalizace, XML, zálohy a uzávěrka volají přísný {@see compute()}.
     *
     * @param array<string,mixed> $inputs
     * @return array{0:array{result:array<string,mixed>,podklady:array<string,mixed>,warnings:list<string>},1:?\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoInputProblems}
     */
    private function computeDraft(int $supplierId, int $year, string $type, array $inputs, string $variant, ?int $variantSeq = null, bool $lockConstants = false): array
    {
        if (!$this->isNonprofit($supplierId, $year, $type)) {
            return [$this->compute($supplierId, $year, $type, $inputs, $variant, lockConstants: $lockConstants, variantSeq: $variantSeq), null];
        }
        [$computation, $invalid, $problems] = \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoInputProblems::run($inputs,
            fn (\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoInputProblems $collector): array => $this->compute($supplierId, $year, $type, $collector->inputs(), $variant, $collector, lockConstants: $lockConstants, variantSeq: $variantSeq));
        if ($invalid !== []) {
            $computation['podklady']['invalid_inputs'] = $this->withSources($supplierId, $invalid);
            array_unshift($computation['warnings'], array_filter($invalid, static fn (array $item): bool => $item['removal'] !== null) !== []
                ? 'Předběžný výpočet: některé uložené údaje přiznání už neplatí a daň je spočítaná bez nich. Opravte je nebo odstraňte, do té doby přiznání nejde finalizovat.'
                : 'Předběžný výpočet: přílohu daňových ztrát nejde sestavit, přiznání proto nejde finalizovat. Uložené údaje se ve výpočtu použily.');
        }
        return [$computation, $problems];
    }

    /**
     * Stejný výpočet, jaký ukazuje rozpracované přiznání neziskovky v rámci 504, včetně vynechání neplatných uložených
     * údajů (`podklady.invalid_inputs`). Mimo rámec 504 vrací null.
     *
     * @param array<string,mixed> $inputs
     * @return array{result:array<string,mixed>,podklady:array<string,mixed>,warnings:list<string>}|null
     */
    public function nonprofitDraft(int $supplierId, int $year, array $inputs, string $variant = 'radne', ?int $variantSeq = null): ?array
    {
        return $this->isNonprofit($supplierId, $year, 'po') ? $this->computeDraft($supplierId, $year, 'po', $inputs, $variant, $variantSeq)[0] : null;
    }

    /**
     * Doplní, kterého zápisu nebo majetku se neplatná úprava či doložený řádek týká.
     *
     * @param list<array<string,mixed>> $invalid
     * @return list<array<string,mixed>>
     */
    private function withSources(int $supplierId, array $invalid): array
    {
        $lines = $assets = [];
        foreach ($invalid as $item) {
            $source = $item['kind'] === 'documented_line' ? $item['id'] : ($item['kind'] === 'adjustment' ? ($item['value']['source_id'] ?? '') : '');
            if (is_string($source) && preg_match('/^line:([1-9]\d{0,18})$/D', $source, $m) === 1) $lines[$item['kind'] . ':' . $item['id']] = (int) $m[1];
            if ($item['kind'] === 'adjustment' && is_int($item['value']['asset_id'] ?? null)) $assets['adjustment:' . $item['id']] = $item['value']['asset_id'];
        }
        $load = function (string $sql, array $ids) use ($supplierId): array {
            if ($ids === []) return [];
            $q = $this->db->pdo()->prepare(sprintf($sql, implode(',', array_fill(0, count($ids), '?'))));
            $q->execute([$supplierId, ...$ids]);
            return $q->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
        };
        $entries = $load("SELECT l.id, COALESCE(NULLIF(e.document_no,''),e.description) AS document, e.entry_date AS `date`, a.account_code AS account, NULL AS asset
            FROM journal_entry_lines l JOIN journal_entries e ON e.id=l.entry_id JOIN chart_of_accounts a ON a.id=l.account_id
            WHERE l.supplier_id=? AND l.id IN (%s)", array_values(array_unique($lines)));
        $names = $load("SELECT id, NULL AS document, NULL AS `date`, NULL AS account, CONCAT_WS(' ', inventory_number, name) AS asset
            FROM assets WHERE supplier_id=? AND id IN (%s)", array_values(array_unique($assets)));
        return array_map(static function (array $item) use ($lines, $assets, $entries, $names): array {
            $key = $item['kind'] . ':' . $item['id'];
            return $item + ['source' => $entries[$lines[$key] ?? 0] ?? $names[$assets[$key] ?? 0] ?? null];
        }, $invalid);
    }

    /**
     * Uložení 504 nesmí přinést neplatný vstup. Hodnota, která byla neplatná už uložená a uživatel ji nezměnil, uložení
     * jiného pole nebrání: jinak by při dvou neplatných vstupech nešel opravit ani jeden.
     *
     * @param array<string,mixed> $clean
     * @param array<string,mixed> $stored
     */
    private function assertNoNewInvalidInputs(int $supplierId, int $year, string $type, array $clean, array $stored, string $variant): void
    {
        $after = $this->computeDraft($supplierId, $year, $type, $clean, $variant, lockConstants: true)[1];
        if ($after === null || !$after->any()) return;
        try {
            $before = $this->computeDraft($supplierId, $year, $type, $stored, $variant)[1];
        } catch (TaxReturnException) {
            $before = null;
        }
        $new = $before === null ? $after->firstError() : $after->firstNewAgainst($before);
        if ($new !== null) throw $new;
    }

    /**
     * Rozdílový blok dodatečného přiznání: poslední známá daň (ruční vstup má přednost,
     * jinak {@see LastKnownTaxBaseline}), nově zjištěná daň, rozdíl.
     * Totéž pro daňovou ztrátu (DPPO IV. oddíl ř. 4 až 6, DPFO ř. 81 až 83).
     *
     * @param array<string,mixed> $inputs
     * @param float $newTax DPFO daňový bonus záporně
     * @param float $newLoss daňová ztráta v absolutní hodnotě (DPPO ř. 220, DPFO ř. 61)
     * @param array{source:?string,tax:?float,loss:?float,final_differs:bool} $baseline
     * @return array{new_tax:float,last_known_tax:float,tax_difference:float,d_zjist:string,reason:string,warnings:list<string>,
     *   new_loss:float,last_known_loss:float,loss_difference:float}
     */
    private function amendmentBlock(array $inputs, float $newTax, float $newLoss, array $baseline): array
    {
        $warnings = [];
        $manualLast = isset($inputs['last_known_tax']) ? (float) $inputs['last_known_tax'] : null;
        $manualLoss = isset($inputs['last_known_loss']) ? (float) $inputs['last_known_loss'] : null;
        $derivedLast = $baseline['tax'];
        $lastKnown = $manualLast ?? $derivedLast ?? 0.0;

        array_push($warnings, ...self::baselineWarnings($baseline, $manualLast, $manualLoss));
        if ($manualLast === null && $derivedLast === null && $baseline['source'] !== LastKnownTaxBaseline::UNKNOWN) {
            $warnings[] = 'Dodatečné přiznání: není k dispozici poslední známá daň (žádné finalizované '
                . 'řádné/opravné přiznání za období) — zadejte ji ručně, jinak se rozdíl počítá proti nule.';
        }
        $newTax = round($newTax, 2);
        $lastKnown = round($lastKnown, 2);
        $diff = round($newTax - $lastKnown, 2);
        $lastLoss = round($manualLoss ?? $baseline['loss'] ?? 0.0, 2);
        $lossDiff = round($newLoss - $lastLoss, 2);
        if ($lossDiff > 0) {
            $warnings[] = 'Dodatečné přiznání na vyšší daňovou ztrátu (rozdíl ' . number_format($lossDiff, 0, ',', ' ')
                . ' Kč) — lze podat jen za podmínek § 141 odst. 2 daňového řádu.';
        }
        if ($diff < 0) {
            $warnings[] = 'Dodatečné přiznání na nižší daň (rozdíl ' . number_format($diff, 0, ',', ' ')
                . ' Kč) — lze podat jen za podmínek § 141 odst. 2 daňového řádu.';
        } elseif ($diff === 0.0 && $lossDiff === 0.0) {
            $warnings[] = 'Dodatečné přiznání nemění poslední známou daň ani ztrátu (rozdíl 0 Kč) — bez rozdílu '
                . 'ho podejte, jen když měníte jiné údaje (§ 141 odst. 4 daňového řádu); jinak ověřte vstupy.';
        }
        $dZjist = $this->date($inputs['d_zjist'] ?? '');
        if ($dZjist === '') {
            $warnings[] = 'Dodatečné přiznání vyžaduje datum zjištění důvodů (§141 DŘ) — doplňte ho.';
        }
        return [
            'new_tax' => $newTax,
            'last_known_tax' => $lastKnown,
            'tax_difference' => $diff,
            'd_zjist' => $dZjist,
            'reason' => $this->text($inputs['amend_reason'] ?? '', 2000),
            'warnings' => $warnings,
            'new_loss' => round($newLoss, 2),
            'last_known_loss' => $lastLoss,
            'loss_difference' => $lossDiff,
        ];
    }

    /**
     * Upozornění na původ poslední známé daně a ztráty. Starší koncepty mají předvyplněnou částku
     * uloženou jako ruční, proto text neříká, že ji zadal uživatel, a chybějící doklad o podání se hlásí i s ní.
     *
     * @param array{source:?string,tax:?float,loss:?float,final_differs:bool} $baseline
     * @return list<string>
     */
    private static function baselineWarnings(array $baseline, ?float $manualTax, ?float $manualLoss): array
    {
        $changed = static fn (?float $manual, ?float $derived): bool => $manual !== null && $derived !== null && abs($manual - $derived) >= 0.005;
        $overridden = $changed($manualTax, $baseline['tax']) || $changed($manualLoss, $baseline['loss']);
        $what = 'Dodatečné přiznání: ';
        $kc = static fn (?float $amount): string => number_format((float) $amount, 0, ',', ' ') . ' Kč';
        $amounts = 'daň ' . $kc($baseline['tax']) . ', ztráta ' . $kc($baseline['loss']);

        return match (true) {
            $baseline['source'] === LastKnownTaxBaseline::UNKNOWN && ($manualTax === null || $manualLoss === null) =>
                [$what . 'poslední známou daň a ztrátu z podaných přiznání nejde spolehlivě určit. '
                    . 'Zadejte je ručně podle podaného přiznání nebo rozhodnutí finančního úřadu, jinak se rozdíl počítá proti nule.'],
            $baseline['source'] === LastKnownTaxBaseline::UNKNOWN =>
                [$what . 'uloženou poslední známou daň a ztrátu nejde ověřit, z podaných přiznání ji nejde spolehlivě určit. '
                    . 'Zkontrolujte ji podle podaného přiznání nebo rozhodnutí finančního úřadu.'],
            $baseline['source'] === LastKnownTaxBaseline::FINAL && $overridden =>
                [$what . 'uložená poslední známá daň nebo ztráta se liší od finálního přiznání (' . $amounts
                    . '), které v archivu podání nemá doklad o podání. Ověřte ji podle podaného přiznání nebo rozhodnutí finančního úřadu.'],
            $baseline['source'] === LastKnownTaxBaseline::FINAL =>
                [$what . 'poslední známá daň je z finálního přiznání, které v archivu podání nemá doklad o podání. '
                    . 'Ověřte, že bylo podané s těmito částkami.'],
            $baseline['source'] === LastKnownTaxBaseline::FILED && $overridden =>
                [$what . 'uložená poslední známá daň nebo ztráta se liší od podaného přiznání (' . $amounts
                    . '). Pole vymažte a přiznání uložte, aplikace pak použije podané částky. Jinou částku ponechte, jen když ji doložíte, třeba rozhodnutím finančního úřadu.'],
            $baseline['source'] === LastKnownTaxBaseline::FILED && $baseline['final_differs'] =>
                [$what . 'poslední finální přiznání má jiné částky než podané, rozdíl se počítá proti podanému. '
                    . 'Pokud jste podali i to finální, zaznamenejte jeho podání v archivu podání.'],
            default => [],
        };
    }

    /** Klíče ručních vstupů, které přiznání zná; ostatní uložení zahodí a vrátí v `ignored_inputs`. */
    private const KNOWN_INPUTS = [
        'common' => ['tax_paid_advances', 'tax_paid_advances_auto', 'social_paid_advances_auto', 'health_paid_advances_auto', 'notes',
            'loss_carryforward', 'manual_increase_items', 'manual_decrease_items', 'inherited_from',
            'amend_reason', 'd_zjist', 'last_known_tax', 'last_known_loss'],
        'po' => ['nonprofit', 'loss_exception_34_3', 'return_type', 'donations', 'donation_items', 'rnd_deduction', 'education_deduction',
            'rnd_periods', 'rnd_group', 'education_periods', 'foreign_exempt_items', 'foreign_tax_full', 'foreign_tax_states', 'separate_base_items',
            'disabled_employees_avg', 'disabled_employees_severe_avg', 'stopped_execution_credit', 'general_partner_share_pct', 'filing_deadline',
            'nace_code', 'bank_account_id', 'puz_to_registry', 'filed_source', 'statement_pdf', 'founded_on'],
        'fo' => ['s6_employment', 's8_capital', 's9_rental', 's10_other', 's10_items', 's7_payroll_gross', 's16a_separate_base',
            'social_paid_advances', 'health_paid_advances'],
    ];
    private const KNOWN_SECTIONS = [
        's6_employment' => ['income', 'withholding'], 's8_capital' => ['base'],
        's9_rental' => ['income', 'expenses', 'expense_mode'], 's10_other' => ['income', 'expenses'],
    ];

    /**
     * Vstupy z požadavku, které přiznání nezná (překlep, pole jiného typu přiznání), a proto se neuložily.
     *
     * @param array<array-key,mixed> $inputs
     * @return list<string>
     */
    public static function ignoredInputs(string $type, array $inputs): array
    {
        $known = array_flip([...self::KNOWN_INPUTS['common'], ...(self::KNOWN_INPUTS[$type] ?? [])]);
        $ignored = [];
        foreach ($inputs as $key => $value) {
            if (!isset($known[$key])) {
                $ignored[] = mb_substr((string) $key, 0, 80);
                continue;
            }
            foreach (isset(self::KNOWN_SECTIONS[$key]) && is_array($value) ? array_keys($value) : [] as $part) {
                if (!in_array($part, self::KNOWN_SECTIONS[$key], true)) {
                    $ignored[] = $key . '.' . mb_substr((string) $part, 0, 80);
                }
            }
        }
        return array_slice($ignored, 0, 100);
    }

    /**
     * Sanitizace ručních vstupů — whitelist klíčů per typ (plán §2.2). Neznámé klíče
     * se zahodí, částky se coercují na nezáporná čísla. Pro opravné/dodatečné přidává
     * důvody podání (§141 DŘ) a u dodatečného poslední známou daň + datum zjištění.
     *
     * @param array<string,mixed> $inputs
     * @return array<string,mixed>
     */
    private function sanitizeInputs(string $type, array $inputs, string $variant = 'radne'): array
    {
        $out = [];
        // Společné
        $out['tax_paid_advances'] = $this->money($inputs['tax_paid_advances'] ?? 0);
        $out['notes'] = $this->text($inputs['notes'] ?? '', 2000);
        // Značka předvyplnění zaplacených záloh z párování platí jen, dokud pole nikdo neupravil:
        // ruční hodnotu pak párování nepřepíše ({@see TaxReturnRepository::applyAutoMatchedAdvancesIfEmpty()}).
        foreach (['tax_paid_advances', 'social_paid_advances', 'health_paid_advances'] as $field) {
            if (isset($inputs[$field . '_auto']) && abs($this->money($inputs[$field . '_auto']) - $this->money($inputs[$field] ?? 0)) < 0.005) {
                $out[$field . '_auto'] = $this->money($inputs[$field . '_auto']);
            }
        }

        if ($type === 'po') {
            if (array_key_exists('nonprofit', $inputs)) {
                $n = $inputs['nonprofit'];
                if (!is_array($n) || array_diff(array_keys($n), ['reduction_kc','reduction_evidence','documented_lines','adjustments']) !== [] || (isset($n['reduction_kc']) && (!is_int($n['reduction_kc']) || $n['reduction_kc'] < 0)) || (isset($n['reduction_evidence']) && !is_string($n['reduction_evidence'])) || (isset($n['documented_lines']) && !is_array($n['documented_lines'])) || (isset($n['adjustments']) && (!is_array($n['adjustments']) || !array_is_list($n['adjustments'])))) throw new TaxReturnException('nonprofit_dppo_inputs_invalid', 'Volby 504 musí obsahovat přesné doložené údaje.', 422);
                $out['nonprofit'] = $n;
            }
            $out['manual_increase_items'] = $this->items($inputs['manual_increase_items'] ?? [], DppoReturnCalculator::INCREASE_ITEM_LINES);
            $out['manual_decrease_items'] = $this->items($inputs['manual_decrease_items'] ?? [], DppoReturnCalculator::DECREASE_ITEM_LINES);
            $out['loss_carryforward'] = $this->money($inputs['loss_carryforward'] ?? 0);
            // § 34 odst. 3 — výjimka o.p.s. (vysoká škola, poskytovatel zdravotních služeb).
            $exception = $inputs['loss_exception_34_3'] ?? null;
            if ($exception !== null && $exception !== '' && !in_array($exception, LossDeductionEligibility::EXCEPTIONS, true)) {
                throw new TaxReturnException('validation_failed', 'Výjimka z § 34 odst. 3 je jen vysoká škola nebo poskytovatel zdravotních služeb.', 422);
            }
            $out['loss_exception_34_3'] = $exception === '' ? null : $exception;
            // Typ přiznání (položka 04), prázdné = podle dne vzniku firmy ({@see DppoReturnType}).
            $returnType = $inputs['return_type'] ?? null;
            if ($returnType !== null && $returnType !== '') {
                if (!in_array($returnType, DppoReturnType::CHOICES, true)) {
                    throw new TaxReturnException('validation_failed', 'Typ přiznání je A (za zdaňovací období), M (od vzniku firmy), L (před změnou zdaňovacího období), B (při vstupu do likvidace) nebo C (v průběhu likvidace).', 422);
                }
                $out['return_type'] = $returnType;
            }
            $out['donations'] = $this->money($inputs['donations'] ?? 0);
            // Položkové dary §20/8 (min. 2 000 Kč/dar) — preferováno před agregátem `donations`.
            $out['donation_items'] = $this->items($inputs['donation_items'] ?? []);
            // Odečty §34 odst. 4 — výzkum a vývoj (ř. 242, §34a–34e) a odborné vzdělávání
            // (ř. 243, §34f–34h). {@see DppoReturnCalculator::compute()} je čte, whitelist
            // je ale neměl: účetní odečet zadala, uložení ho tiše zahodilo a přiznání
            // vyšlo s vyšší daní, aniž by o tom cokoli hlásilo.
            $out['rnd_deduction'] = $this->money($inputs['rnd_deduction'] ?? 0);
            $out['education_deduction'] = $this->money($inputs['education_deduction'] ?? 0);
            $out += DppoDeductionAppendix::inputs($inputs);
            $out += DppoForeignIncome::inputs($inputs);
            $out['disabled_employees_avg'] = max(0.0, (float) ($inputs['disabled_employees_avg'] ?? 0));
            $out['disabled_employees_severe_avg'] = max(0.0, (float) ($inputs['disabled_employees_severe_avg'] ?? 0));
            // § 35 odst. 4 — sleva za zastavenou exekuci (ř. 3 tabulky H, `kc_dpp_f3`).
            // Z účetnictví se odvodit nedá (nárok zakládá usnesení exekutora), proto vstup.
            $out['stopped_execution_credit'] = $this->money($inputs['stopped_execution_credit'] ?? 0);
            // Komanditní společnost: podíl komplementářů na zisku podle společenské smlouvy (%),
            // ř. 201 ({@see PartnershipTaxShare}). Prázdné = zákonná polovina.
            $share = $inputs['general_partner_share_pct'] ?? null;
            if ($share !== null && $share !== '' && (!is_numeric($share) || (float) $share < 0 || (float) $share > 100)) {
                throw new TaxReturnException('validation_failed', 'Podíl komplementářů na zisku zadejte v procentech 0 až 100.', 422);
            }
            $out['general_partner_share_pct'] = $share === null || $share === '' ? null : round((float) $share, 4);
            $out['filing_deadline'] = $this->checkedDate($inputs['filing_deadline'] ?? '');
            $out['nace_code'] = $this->text($inputs['nace_code'] ?? '', 10);
            // Účet pro vrácení přeplatku (VetaNP) — volba poplatníka místo tichého výběru
            // prvního aktivního CZK účtu; viz DppoReturnDataProvider::pickBankAccount().
            // null = žádná explicitní volba, ponechá se dosavadní výchozí chování.
            $rawBankAccountId = $inputs['bank_account_id'] ?? null;
            $out['bank_account_id'] = ($rawBankAccountId !== null && $rawBankAccountId !== '' && is_numeric($rawBankAccountId))
                ? (int) $rawBankAccountId : null;
            // Žádost o předání Přílohy účetní závěrky do sbírky listin (VetaUZ/pr11_puz) —
            // výchozí ANO (rozhodnutí zadavatele 31. 8. 2026, viz DppoXmlBuilder::buildVetaUZ),
            // ruční vstup umožňuje vypnout.
            $out['puz_to_registry'] = filter_var($inputs['puz_to_registry'] ?? true, FILTER_VALIDATE_BOOLEAN);
            // Evidence, že vstupy vznikly převzetím podaného přiznání (FiledDppoImporter).
            $source = $inputs['filed_source'] ?? null;
            if (is_array($source) && $this->text($source['forma'] ?? '', 1) !== '') {
                $out['filed_source'] = [
                    'forma' => $this->text($source['forma'] ?? '', 1),
                    'verze_pis' => $this->text($source['verze_pis'] ?? '', 10),
                    'period_to' => $this->date($source['period_to'] ?? ''),
                    'file_sha1' => $this->text($source['file_sha1'] ?? '', 40),
                    'imported_at' => $this->text($source['imported_at'] ?? '', 25),
                ] + (is_int($source['year'] ?? null) ? ['year' => $source['year']] : []);
            }
        } else {
            // DPFO — sekce §6/§8/§9/§10 (typované) + zálohy pojistného (pro přehledy DP4).
            $s6 = (array) ($inputs['s6_employment'] ?? []);
            $out['s6_employment'] = [
                'income' => $this->money($s6['income'] ?? 0),
                'withholding' => $this->money($s6['withholding'] ?? 0),
            ];
            $s8 = (array) ($inputs['s8_capital'] ?? []);
            $out['s8_capital'] = ['base' => $this->money($s8['base'] ?? 0)];
            $s9 = (array) ($inputs['s9_rental'] ?? []);
            $out['s9_rental'] = [
                'income' => $this->money($s9['income'] ?? 0),
                'expenses' => $this->money($s9['expenses'] ?? 0),
                // Způsob uplatnění výdajů (§ 9 odst. 4) — jde do `vyd9proc` v podání.
                // Neuloženou hodnotu bere přiznání jako skutečné výdaje, což je stav
                // před zavedením volby.
                'expense_mode' => ($s9['expense_mode'] ?? '') === 'pausal' ? 'pausal' : 'actual',
            ];
            $s10 = (array) ($inputs['s10_other'] ?? []);
            $out['s10_other'] = [
                'income' => $this->money($s10['income'] ?? 0),
                'expenses' => $this->money($s10['expenses'] ?? 0),
            ];
            $out['s10_items'] = $this->section10Items($inputs['s10_items'] ?? []);
            // Zrušený jednořádkový agregát § 10 se převede na položku, aby se vyplněné
            // číslo do podání skutečně dostalo — dřív ho stavěč XML zahazoval, viz
            // {@see Section10Codebook::mergeLegacyAggregate}.
            $out = Section10Codebook::mergeLegacyAggregate($out);
            // Mzdy (Příloha 1, `kc_dpfmz18`) — ruční přebití údaje ze mzdové agendy.
            // Prázdný vstup (null) znamená „vezmi hodnotu z modulu Mzdy", ne nulu.
            $payrollGross = $inputs['s7_payroll_gross'] ?? null;
            $out['s7_payroll_gross'] = StorableAmount::isBlank($payrollGross)
                ? null : $this->money($payrollGross);
            // Samostatný základ daně §16a (zahraniční podíly na zisku, sazba 15 %) —
            // {@see DpfoReturnCalculator::compute()} ho čte, whitelist ho neměl, takže
            // volba podle §16a odst. 1 se uložením ztratila. Do XML se nezapisuje
            // (chybí atributy v XSD), kalkulátor na to upozorňuje varováním.
            $out['s16a_separate_base'] = $this->money($inputs['s16a_separate_base'] ?? 0);
            $out['social_paid_advances'] = $this->money($inputs['social_paid_advances'] ?? 0);
            $out['health_paid_advances'] = $this->money($inputs['health_paid_advances'] ?? 0);
            // Odečet daňové ztráty minulých let §34 (ř. 44) — ruční vstup, návrh FIFO z evidence.
            $out['loss_carryforward'] = $this->money($inputs['loss_carryforward'] ?? 0);
            // §23 ruční položky (Fáze E nález N1) — u FO se použijí jen pro accounting_mode=
            // double_entry (§7 z VH, DpfoReturnDataProvider::vhBase); pro paušál/kasovou bázi
            // se ignorují (žádný VH základ, na který by se dalo navázat).
            $out['manual_increase_items'] = $this->items($inputs['manual_increase_items'] ?? []);
            $out['manual_decrease_items'] = $this->items($inputs['manual_decrease_items'] ?? []);
        }

        // Opravné/dodatečné: důvody podání (§141 DŘ). Dodatečné: poslední známá daň + datum zjištění.
        if ($variant === 'opravne' || $variant === 'dodatecne') {
            $out['amend_reason'] = $this->text($inputs['amend_reason'] ?? '', 2000);
        }
        if ($variant === 'dodatecne') {
            if (!StorableAmount::isBlank($inputs['last_known_tax'] ?? null)) {
                // DPFO ř. 78: poslední známý daňový bonus se uvádí se záporným znaménkem.
                $negative = $type === 'fo' && round((float) $inputs['last_known_tax'], 2) < 0.0;
                $out['last_known_tax'] = $negative ? -$this->money(-(float) $inputs['last_known_tax']) : $this->money($inputs['last_known_tax']);
            }
            if (!StorableAmount::isBlank($inputs['last_known_loss'] ?? null)) {
                $out['last_known_loss'] = $this->money($inputs['last_known_loss']);
            }
            $out['d_zjist'] = $this->checkedDate($inputs['d_zjist'] ?? '');
        }

        return $out;
    }

    /**
     * Vstup, který nejde uložit beze změny, uložení odmítne a vypíše všechna chybná pole najednou.
     *
     * @param array<string,mixed> $inputs
     * @param array<string,mixed> $stored dosud uložené vstupy
     */
    private static function assertInputsStorable(string $type, array $inputs, bool $nonprofit, string $variant, array $stored): void
    {
        $items = self::itemErrors($type, $inputs, $nonprofit);
        $amounts = self::amountErrors($type, $inputs, $variant);
        $dates = self::dateErrors($type, $inputs, $variant, $stored) + self::detailErrors($type, $inputs, $variant, $stored);
        if ($items !== [] || $amounts !== [] || $dates !== []) {
            $message = $dates !== [] ? self::INVALID_DATA : ($amounts === [] ? self::INVALID_ITEMS : self::INVALID_AMOUNTS);
            throw new TaxReturnException('tax_return_items_invalid', $message, 422, fields: $items + $amounts + $dates);
        }
    }

    /**
     * Texty a volby, které by {@see sanitizeInputs()} ořízla nebo nahradila výchozí hodnotou.
     *
     * @param array<string,mixed> $inputs
     * @param array<string,mixed> $stored
     * @return array<string,string>
     */
    private static function detailErrors(string $type, array $inputs, string $variant, array $stored): array
    {
        $errors = [];
        $texts = ['notes' => 2000] + ($type === 'po' ? ['nace_code' => 10] : []) + ($variant === 'radne' ? [] : ['amend_reason' => 2000]);
        foreach ($texts as $field => $max) {
            if (($inputs[$field] ?? null) !== ($stored[$field] ?? null) && self::textTooLong($inputs[$field] ?? '', $max)) {
                $errors[$field] = self::TEXT_INVALID;
            }
        }
        if ($type === 'po') {
            $account = $inputs['bank_account_id'] ?? null;
            if (!StorableAmount::isBlank($account) && filter_var($account, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                $errors['bank_account_id'] = self::BANK_ACCOUNT_INVALID;
            }
            $flag = $inputs['puz_to_registry'] ?? null;
            if ($flag !== null && (!is_scalar($flag) || filter_var($flag, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null)) {
                $errors['puz_to_registry'] = self::FLAG_INVALID;
            }
            foreach (['foreign_exempt_items', 'separate_base_items'] as $list) {
                foreach (is_array($inputs[$list] ?? null) ? $inputs[$list] : [] as $i => $row) {
                    if (is_array($row) && is_string($row['text'] ?? null) && self::textTooLong($row['text'], 255)) {
                        $errors["{$list}.{$i}.text"] = self::TEXT_INVALID;
                    }
                }
            }
            return $errors;
        }
        $rental = is_array($inputs['s9_rental'] ?? null) ? $inputs['s9_rental'] : [];
        if (!StorableAmount::isBlank($rental['expense_mode'] ?? null) && !in_array($rental['expense_mode'], ['actual', 'pausal'], true)) {
            $errors['s9_rental.expense_mode'] = self::CHOICE_INVALID;
        }
        foreach (is_array($inputs['s10_items'] ?? null) ? $inputs['s10_items'] : [] as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            $text = $item['text'] ?? ($item['kind'] ?? '');
            $kind = $item['kind_code'] ?? null;
            // Starší klient posílal v `kind_code` volný popis, bez textu se zachrání do něj ({@see section10Items()}).
            $legacyText = is_string($kind) && StorableAmount::isBlank($text) && mb_strlen(trim($kind)) > 1;
            if (!StorableAmount::isBlank($kind) && !$legacyText && (!is_scalar($kind) || Section10Codebook::normalizeKind($kind) === '')) {
                $errors["s10_items.{$i}.kind_code"] = self::CHOICE_INVALID;
            }
            $code = $item['code'] ?? null;
            if (!StorableAmount::isBlank($code) && (!is_scalar($code) || Section10Codebook::normalizeCode($code) === '')) {
                $errors["s10_items.{$i}.code"] = self::CHOICE_INVALID;
            }
            if (self::textTooLong($legacyText ? $kind : $text, 255)) {
                $errors["s10_items.{$i}.text"] = self::TEXT_INVALID;
            }
            if (self::textTooLong($item['evidence_ref'] ?? '', 190)) {
                $errors["s10_items.{$i}.evidence_ref"] = self::TEXT_INVALID;
            }
        }
        return $errors;
    }

    private static function textTooLong(mixed $value, int $max): bool
    {
        return !is_scalar($value) || mb_strlen(trim((string) $value)) > $max;
    }

    /**
     * Neexistující datum by {@see date()} posunula (31. 2. na 3. 3.) a nečitelné smazala. Datum s časem projde,
     * uloží se z něj den. Dřív uložená hodnota poslaná beze změny uložení ostatních polí nebrání.
     *
     * @param array<string,mixed> $inputs
     * @param array<string,mixed> $stored
     * @return array<string,string>
     */
    private static function dateErrors(string $type, array $inputs, string $variant, array $stored): array
    {
        $errors = [];
        foreach ([...($type === 'po' ? ['filing_deadline'] : []), ...($variant === 'dodatecne' ? ['d_zjist'] : [])] as $field) {
            $value = $inputs[$field] ?? null;
            if (IsoDate::isBlank($value) || $value === ($stored[$field] ?? null)) {
                continue;
            }
            if (!is_string($value) || preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T ]\d{2}:\d{2}.*)?$/D', trim($value), $m) !== 1 || !IsoDate::isValid($m[1])) {
                $errors[$field] = self::DATE_INVALID;
            }
        }
        return $errors;
    }

    /**
     * Částky mimo ruční položky. Předpis u nich o znaménku většinou mlčí, odmítnutí záporu je volba programu;
     * výslovně ho pokyny vylučují u poslední známé ztráty a výslovně předepisují u poslední známé daně DPFO (daňový bonus, ř. 78).
     *
     * @param array<string,mixed> $inputs
     * @return array<string,string>
     */
    private static function amountErrors(string $type, array $inputs, string $variant): array
    {
        $fields = self::AMOUNT_FIELDS[$type];
        if ($variant === 'dodatecne') {
            $fields += ['last_known_tax' => $type === 'po' ? StorableAmount::NEGATIVE : null, 'last_known_loss' => self::LOSS_NEGATIVE];
        }
        $errors = [];
        foreach ($fields as $path => $negativeMessage) {
            [$key, $part] = explode('.', $path) + [1 => null];
            $value = $inputs[$key] ?? null;
            if ($part !== null) {
                if ($value !== null && (!is_array($value) || ($value !== [] && array_is_list($value)))) {
                    $errors[$key] = self::SECTION_NOT_OBJECT;
                    continue;
                }
                $value = $value[$part] ?? null;
            }
            $error = StorableAmount::error($value, $negativeMessage);
            if ($error !== null) {
                $errors[$path] = $error;
            }
        }
        if ($type === 'po') {
            foreach (['disabled_employees_avg', 'disabled_employees_severe_avg'] as $key) {
                $value = $inputs[$key] ?? null;
                if (!StorableAmount::isBlank($value) && (!is_numeric($value) || (float) $value < 0.0 || (float) $value > self::MAX_EMPLOYEES)) {
                    $errors[$key] = self::EMPLOYEES_INVALID;
                }
            }
            return $errors;
        }
        return $errors + self::section10Errors($inputs);
    }

    /**
     * @param array<string,mixed> $inputs
     * @return array<string,string>
     */
    private static function section10Errors(array $inputs): array
    {
        $items = $inputs['s10_items'] ?? [];
        if (!is_array($items) || !array_is_list($items)) {
            return ['s10_items' => self::SECTION10_NOT_LIST];
        }
        $errors = [];
        $count = 0;
        foreach ($items as $i => $item) {
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                $errors['s10_items.' . $i] = self::SECTION10_ITEM_NOT_OBJECT;
                continue;
            }
            $filled = false;
            foreach (['income' => self::INCOME_NEGATIVE, 'expenses' => self::EXPENSE_NEGATIVE] as $part => $negativeMessage) {
                $error = StorableAmount::error($item[$part] ?? null, $negativeMessage);
                if ($error !== null) {
                    $errors['s10_items.' . $i . '.' . $part] = $error;
                }
                $filled = $filled || $error !== null || round((float) ($item[$part] ?? 0), 2) !== 0.0;
            }
            foreach (['kind_code', 'code', 'text', 'kind'] as $part) {
                $filled = $filled || !StorableAmount::isBlank($item[$part] ?? null);
            }
            // Prázdné řádky formuláře se neukládají, do počtu nepatří.
            $count += $filled ? 1 : 0;
        }
        // Starší souhrn se uloží jako další položka ({@see Section10Codebook::mergeLegacyAggregate()}).
        $legacy = is_array($inputs['s10_other'] ?? null) ? $inputs['s10_other'] : [];
        foreach (['income', 'expenses'] as $part) {
            if (is_numeric($legacy[$part] ?? null) && round((float) $legacy[$part], 2) > 0.0) {
                $count++;
                break;
            }
        }
        if ($count > self::MAX_ITEMS) {
            $errors['s10_items'] = self::TOO_MANY_ITEMS;
        }
        return $errors;
    }

    /**
     * Ruční položku, kterou nejde uložit beze změny, uložení odmítne: zápornou, nečíselnou nebo
     * příliš vysokou částku, dlouhý text, neznámý řádek nebo druh, jiný tvar než seznam položek a seznam nad
     * {@see MAX_ITEMS}. {@see money()} by částku tiše přepsala
     * a přiznání by vyšlo jinak, než účetní zadal. Prázdná částka je nula.
     *
     * Odmítnutí záporné částky je volba programu, ne předpisu. Zahraniční příjmy sem nepatří,
     * ztrátu provozovny přijímají záporně ({@see DppoForeignIncome::inputs()}).
     *
     * @param array<string,mixed> $inputs
     * @return array<string,string>
     */
    private static function itemErrors(string $type, array $inputs, bool $nonprofit): array
    {
        $negative = [
            'manual_increase_items' => self::NEGATIVE_INCREASE_ITEM,
            'manual_decrease_items' => self::NEGATIVE_DECREASE_ITEM,
        ] + ($type === 'po' ? ['donation_items' => self::NEGATIVE_DONATION_ITEM] : []);
        // Jen DPPO má u úprav základu řádek; dary a DPFO ho nemají.
        $lines = $type === 'po' ? [
            'manual_increase_items' => DppoReturnCalculator::INCREASE_ITEM_LINES,
            'manual_decrease_items' => DppoReturnCalculator::DECREASE_ITEM_LINES,
        ] : [];
        $fields = [];
        foreach ($negative as $list => $negativeMessage) {
            $errors = [];
            $count = 0;
            $items = $inputs[$list] ?? [];
            if (!is_array($items) || !array_is_list($items)) {
                $errors[$list] = self::ITEMS_NOT_LIST;
                $items = [];
            }
            foreach ($items as $i => $item) {
                if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                    $errors[$list . '.' . $i] = self::ITEM_NOT_OBJECT;
                    continue;
                }
                $error = StorableAmount::error($item['amount'] ?? null, $negativeMessage, self::ITEM_NOT_NUMBER, self::ITEM_TOO_LARGE);
                if ($error !== null) {
                    $errors[$list . '.' . $i . '.amount'] = $error;
                }
                $text = $item['text'] ?? '';
                if (!is_scalar($text) || mb_strlen(trim((string) $text)) > self::MAX_TEXT) {
                    $errors[$list . '.' . $i . '.text'] = self::ITEM_TEXT_INVALID;
                    $text = 'neplatný';
                }
                if (!self::itemLineAllowed($item['line'] ?? null, $lines[$list] ?? [])) {
                    $errors[$list . '.' . $i . '.line'] = self::ITEM_LINE_INVALID;
                }
                $kind = $item['kind'] ?? '';
                if (!is_string($kind) || !in_array(trim($kind), ['', DppoReturnCalculator::KIND_FLAT_RATE_TRAVEL], true)) {
                    $errors[$list . '.' . $i . '.kind'] = self::ITEM_KIND_INVALID;
                }
                // Prázdné řádky formuláře se neukládají, do počtu nepatří.
                $count += $error !== null || round((float) ($item['amount'] ?? 0), 2) !== 0.0 || trim((string) $text) !== '' ? 1 : 0;
            }
            if ($count > self::MAX_ITEMS) {
                $errors[$list] = $list === 'donation_items' ? self::TOO_MANY_DONATIONS : self::TOO_MANY_ITEMS;
            }
            if ($errors !== [] && $nonprofit && $list !== 'donation_items') {
                // Přiznání 504 ruční úpravy základu nepřijímá, opravená položka by neprošla také.
                throw NonprofitDppoComputation::manualItemsUnsupported();
            }
            $fields += $errors;
        }
        return $fields;
    }

    /** @param list<int> $lines */
    private static function itemLineAllowed(mixed $line, array $lines): bool
    {
        if ($line === null || (is_string($line) && trim($line) === '')) {
            return true;
        }
        return is_numeric($line) && (float) $line === (float) (int) $line && in_array((int) $line, $lines, true);
    }

    /**
     * Ruční položky §23 (a dary §20/8) — text + částka, u položek §23 navíc explicitní
     * druh `kind`.
     *
     * `kind` se dřív zahazoval, přestože {@see DppoReturnCalculator::isFlatRateTravelItem()}
     * mu dává PŘEDNOST před rozpoznáváním podle textu. Zůstávala tak funkční jen ta
     * heuristika, kterou má `kind` nahradit — a kalkulátor uživatele vyzýval, ať položku
     * označí, což ale nešlo natrvalo udělat. Propouští se jen ZNÁMÝ druh: neznámý řetězec
     * by heuristiku vypnul, aniž by ji cokoli nahradilo.
     *
     * `line` je řádek přiznání, na který položka patří (u DPPO položek převzatých
     * z podaného přiznání); propouští se jen řádek z `$lines`.
     *
     * Neplatný vstup zastaví už {@see assertInputsStorable()}.
     *
     * @param mixed $items
     * @param list<int> $lines
     * @return list<array{text:string,amount:float,kind?:string,line?:int}>
     */
    private function items(mixed $items, array $lines = []): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $amount = $this->money($item['amount'] ?? 0);
            $text = $this->text($item['text'] ?? '', self::MAX_TEXT);
            if ($amount === 0.0 && $text === '') {
                continue;
            }
            $row = ['text' => $text, 'amount' => $amount];
            if ($this->text($item['kind'] ?? '', 30) === DppoReturnCalculator::KIND_FLAT_RATE_TRAVEL) {
                $row['kind'] = DppoReturnCalculator::KIND_FLAT_RATE_TRAVEL;
            }
            $line = $item['line'] ?? null;
            if (is_numeric($line) && in_array((int) $line, $lines, true)) {
                $row['line'] = (int) $line;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Položky § 10 (Příloha č. 2, VetaJ). `kind_code` je písmenný druh příjmu A–H a
     * `code` volitelný kód P/S/Z/N podle {@see Section10Codebook} — číselník je jediný
     * zdroj pravdy, neznámé písmeno se zahodí (radši prázdný atribut a výtka než odhad).
     *
     * @return list<array{kind_code:string,code:string,text:string,income:float,expenses:float,evidence_ref:string}>
     */
    private function section10Items(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $income = $this->money($item['income'] ?? 0);
            $expenses = $this->money($item['expenses'] ?? 0);
            $kind = Section10Codebook::normalizeKind($item['kind_code'] ?? '');
            $code = Section10Codebook::normalizeCode($item['code'] ?? '');
            // `kind` je historický název pole z formuláře: ten posílal popis druhu
            // příjmu pod klíčem, který se tady nikdy nečetl, takže se text při uložení
            // tiše zahodil. Formulář posílá `text`, tohle je pojistka pro rozeditované
            // koncepty. Zpětná kompatibilita: `kind_code` dřív nesl volný popis (číselník
            // se nevedl) — cokoli, co není písmeno číselníku, se proto zachrání do popisu,
            // ať se uložený text zavedením číselníku neztratí.
            $text = $this->text($item['text'] ?? ($item['kind'] ?? ''), 255);
            $legacyKind = $this->text($item['kind_code'] ?? '', 255);
            if ($text === '' && $kind === '' && $legacyKind !== '') {
                $text = $legacyKind;
            }
            if ($income === 0.0 && $expenses === 0.0 && $kind === '' && $code === '' && $text === '') {
                continue;
            }
            $out[] = [
                'kind_code' => $kind,
                'code' => $code,
                'text' => $text,
                'income' => $income,
                'expenses' => $expenses,
                'evidence_ref' => $this->text($item['evidence_ref'] ?? '', 190),
            ];
        }
        return $out;
    }

    /** Nezáporná částka zaokrouhlená na haléře, shora omezená. Poslaný vstup mimo meze odmítne už {@see assertInputsStorable()}. */
    private function money(mixed $v): float
    {
        return min(StorableAmount::MAX_RETURN, max(0.0, round((float) $v, 2)));
    }

    private function text(mixed $v, int $max): string
    {
        return mb_substr(trim((string) $v), 0, $max);
    }

    /** Datum, které prošlo {@see dateErrors()}. Neplatné tu může být jen dřív uložené a nezměněné, to zůstane, jak je. */
    private function checkedDate(mixed $v): string
    {
        $s = is_scalar($v) ? trim((string) $v) : '';
        $day = substr($s, 0, 10);
        return IsoDate::isValid($day) ? $day : $s;
    }

    /** Normalizuje datum na ISO YYYY-MM-DD; prázdné/neplatné → ''. */
    private function date(mixed $v): string
    {
        $s = trim((string) $v);
        if ($s === '') {
            return '';
        }
        $day = substr($s, 0, 10);
        return IsoDate::isValid($day) ? $day : '';
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function publicRow(array $row): array
    {
        $inputs = (array) $row['inputs'];
        if ((string) $row['taxpayer_type'] === 'fo') {
            // Formulář legacy pole § 10 už nemá — převedeme ho na položku i při čtení,
            // aby účetní viděla, kam se dřív zadané číslo přesunulo (uloží se při
            // nejbližším Uložit, viz sanitizeInputs()).
            $inputs = Section10Codebook::mergeLegacyAggregate($inputs);
        }
        return [
            'year' => (int) $row['year'],
            'type' => (string) $row['taxpayer_type'],
            'variant' => (string) ($row['variant'] ?? 'radne'),
            'variant_seq' => (int) ($row['variant_seq'] ?? 1),
            'status' => (string) $row['status'],
            'row_version' => (int) $row['row_version'],
            'inputs' => $inputs,
            'last_submission_id' => $row['last_submission_id'] ?? null,
            'final_snapshot_id' => $row['final_snapshot_id'] ?? null,
            'finalized_at' => $row['finalized_at'] ?? null,
            'finalized_by' => $row['finalized_by'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /** @return array<string,mixed>|null */
    private function snapshotMetadata(int $supplierId, int $snapshotId): ?array
    {
        $snapshot = $this->returns->snapshot($supplierId, $snapshotId);
        if ($snapshot === null) {
            return null;
        }
        return [
            'id' => $snapshot['id'],
            'revision_no' => $snapshot['revision_no'],
            'source_sha256' => $snapshot['source_sha256'],
            'xml_sha256' => $snapshot['xml_sha256'],
            'business_status' => $snapshot['business_status'],
            'finalized_at' => $snapshot['finalized_at'],
            'finalized_by' => $snapshot['finalized_by'],
        ];
    }

    private function assertType(string $type): void
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new TaxReturnException('invalid_type', 'Neplatný typ přiznání (fo|po).', 400);
        }
    }

    private function assertSupplierType(int $supplierId, string $type): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT taxpayer_type FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $actual = $stmt->fetchColumn();
        if ($actual === false) {
            throw new TaxReturnException('supplier_not_found', 'Firma nenalezena.', 404);
        }
        $actual = strtolower(trim((string) $actual));
        if ($actual !== '' && $actual !== $type) {
            throw new TaxReturnException('taxpayer_type_mismatch', 'Typ přiznání neodpovídá typu poplatníka firmy.', 422);
        }
    }

    private function assertVariant(string $variant): void
    {
        if (!in_array($variant, self::VARIANTS, true)) {
            throw new TaxReturnException('invalid_variant', 'Neplatný druh přiznání (radne|opravne|dodatecne).', 400);
        }
    }

    /**
     * Vstupy nového opravného nebo dodatečného přiznání podle předchozího: bez nich by dary, odečty a ruční úpravy
     * chyběly a rozdíl daně by vyšel jen kvůli tomu. Údaje, které patří jedinému podání, se nepřebírají.
     * Zdroj nese `inherited_from`, první uložení ho odstraní ({@see sanitizeInputs()}).
     *
     * @return array<string,mixed>
     */
    private function inheritedInputs(int $supplierId, int $year, string $type, string $variant, int $seq): array
    {
        $source = $this->returns->findPredecessor($supplierId, $year, $type, $variant, $seq);
        $inputs = array_diff_key((array) ($source['inputs'] ?? []), array_flip([
            'amend_reason', 'd_zjist', 'last_known_tax', 'last_known_loss', 'filed_source', 'statement_pdf', 'inherited_from',
        ]));
        return $inputs === [] ? [] : $inputs + ['inherited_from' => ['variant' => $source['variant'], 'variant_seq' => $source['variant_seq']]];
    }

    /**
     * Pořadí přiznání (E8): řádné/opravné mají vždy 1. Dodatečné 1..N — smí se
     * zobrazit/založit jen existující pořadí nebo bezprostředně následující (max+1),
     * aby nevznikaly díry v řetězu dodatečných přiznání (§141 DŘ).
     */
    private function resolveSeq(int $supplierId, int $year, string $type, string $variant, int $requestedSeq): int
    {
        if ($variant !== 'dodatecne') {
            return 1;
        }
        $max = $this->returns->maxVariantSeq($supplierId, $year, $type, 'dodatecne');
        if ($requestedSeq <= 0) {
            // Auto: zobraz poslední existující dodatečné; když žádné není, založ č. 1.
            return max(1, $max);
        }
        if ($requestedSeq > $max + 1) {
            throw new TaxReturnException(
                'invalid_variant_seq',
                sprintf('Dodatečné přiznání č. %d nelze založit — nejdřív podejte předchozí (poslední existující č. %d).', $requestedSeq, $max),
                400,
            );
        }
        return $requestedSeq;
    }

    /**
     * E10 — předfinalizační kontrolní checklist (bez perzistence, pro FE panel).
     *
     * @return array<string,mixed>
     */
    public function prefinalizeCheck(int $supplierId, int $year, string $type, string $variant = 'radne', int $variantSeq = 1): array
    {
        $this->assertType($type);
        $this->assertSupplierType($supplierId, $type);
        $this->assertVariant($variant);
        $seq = $this->resolveSeq($supplierId, $year, $type, $variant, $variantSeq);
        $row = $this->returns->find($supplierId, $year, $type, $variant, $seq);
        $inputs = $row !== null ? (array) $row['inputs'] : [];
        $computation = $this->computeDraft($supplierId, $year, $type, $inputs, $variant, $seq)[0];
        return $this->preFinalizeChecks->run($supplierId, $year, $type, $inputs, $computation);
    }

    /** @return array<string,mixed> */
    private function loadSupplier(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.id, s.company_name, s.street, s.city, s.zip,
                    COALESCE(c.iso2, 'CZ') AS country_iso2,
                    s.ic, s.dic, s.taxpayer_type, s.financial_office_code,
                    s.workplace_code, s.cz_nace_code, s.phone, s.email,
                    s.street_number_pop, s.street_number_orient,
                    s.opr_jmeno, s.opr_prijmeni, s.opr_postaveni, s.person_title,
                    -- Vědomé příznaky poplatníka (migrace 1782) — čte je
                    -- {@see UnsupportedCaseDetector} i typ poplatníka do XML.
                    s.epo_taxpayer_code, s.tax_entity_status, s.tax_entity_status_date,
                    s.tax_accounting_decree, s.tax_investment_incentive, s.tax_atad_cfc,
                    s.tax_public_benefit, s.tax_cooperating_person, s.tax_foreign_income_credit
               FROM supplier s
          LEFT JOIN countries c ON c.id = s.country_id
              WHERE s.id = ?"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new TaxReturnException('supplier_not_found', 'Firma nenalezena.', 404);
        }
        return $row;
    }

    /** Supplier row s identifikátory pro ČSSZ přehled OSVČ (vsdp/dep, datovka, kontakty). */
    private function loadSupplierCssz(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.id, s.company_name, s.street, s.city, s.zip,
                    COALESCE(c.iso2, 'CZ') AS country_iso2,
                    s.dic, s.email, s.phone, s.data_box_id,
                    s.street_number_pop, s.street_number_orient,
                    s.cssz_vsdp, s.cssz_ossz_code, s.health_insurance_number,
                    s.opr_jmeno, s.opr_prijmeni, s.person_title
               FROM supplier s
          LEFT JOIN countries c ON c.id = s.country_id
              WHERE s.id = ?"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new TaxReturnException('supplier_not_found', 'Firma nenalezena.', 404);
        }
        return $row;
    }

    /** Verze pro `verzeSW` v podání — SSOT je {@see EpoEnvelope::appVersion}. */
    private function loadAppVersion(): ?string
    {
        return EpoEnvelope::appVersion();
    }
}
