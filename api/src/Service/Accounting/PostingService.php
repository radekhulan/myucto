<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Repository\DimensionAccountMapRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments;
use MyInvoice\Service\Accounting\Bank\BankDocumentNumber;
use MyInvoice\Service\Accounting\Dimension\DimensionAccountRouter;
use MyInvoice\Service\Accounting\Dimension\DimensionStamper;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionWritePolicy;
use MyInvoice\Service\Accounting\EntryForm\EntryFormService;
use MyInvoice\Service\Accounting\Pair\JournalPairer;
use MyInvoice\Service\Accounting\Pair\PairGroups;
use MyInvoice\Service\Accounting\Pair\JournalPairException;
use MyInvoice\Service\Accounting\Pair\JournalPairInvariant;
use MyInvoice\Service\Accounting\Expense\ExpenseClassificationService;
use MyInvoice\Service\Accounting\Expense\ExpenseAutoClassifier;
use MyInvoice\Service\Accounting\Expense\ExpenseKind;
use MyInvoice\Service\Stock\Tax\StockTaxVat;
use MyInvoice\Service\Accounting\Expense\PurchaseDiscountAllocation;
use MyInvoice\Service\Accounting\Product\IssuedDiscountAllocation;
use MyInvoice\Service\Accounting\Product\ProductPostingDefaults;
use MyInvoice\Service\Accounting\Revenue\RevenueRuleMatcher;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Invoice\AdvanceOverpaymentPolicy;
use MyInvoice\Service\Invoice\InvoiceOtherItemPayments;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\Invoice\MultiPurposeVoucher;
use MyInvoice\Service\Payroll\Payment\PayrollBankEvidenceGuard;
use MyInvoice\Service\Property\Charges\Issuance\IssuancePostingBatchContext;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use MyInvoice\Service\Accounting\Vat\VatPostingAccounts;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Service\Stock\StockAccountingMethod;
use MyInvoice\Service\Stock\StockAccountingPosting;
use MyInvoice\Service\Stock\StockAcquisitionCaseGuard;
use MyInvoice\Service\Stock\StockAcquisitionInvoiceRows;
use MyInvoice\Service\Stock\StockReturnMatchGuard;
use MyInvoice\Service\Stock\StockReturnMatchingService;
use MyInvoice\Service\Stock\StockUnitConverter;
use MyInvoice\Service\Vat\VatRateResolver;
use MyInvoice\Service\Vat\VatStatusService;
use MyInvoice\Support\Sql\AdvanceDrawSql;
use PDO;

/**
 * PostingService — JEDINÝ zdroj pravdy pro zaúčtování do deníku (Epic F1),
 * analogicky k {@see VatLedgerService} pro DPH. Sestaví vyvážený účetní zápis
 * (Σ MD = Σ D), zařadí ho do otevřeného účetního období dle data případu a
 * zapíše hlavičku + řádky v jedné transakci.
 *
 * KLÍČOVÉ INVARIANTY / SÉMANTIKA
 * ------------------------------------------------------------------------------
 * - Podvojnost: Σ MD == Σ D se ověřuje v HALÉŘÍCH (int), NIKDY přes float ==.
 *   Peníze jsou v celém codebase DECIMAL(x,2) ↔ PHP float zaokr. na 2 des. místa;
 *   porovnání součtů proto vždy přes (int) round($amount * 100). Nevyváženost →
 *   {@see UnbalancedEntryException}.
 * - Období: zápis se zařadí do období obsahujícího entry_date. Období MUSÍ být
 *   'open' — 'closing'/'closed' → {@see PostingException} (§35 ZoÚ: uzavřené období
 *   je neměnné). Při účtování lze automaticky založit první období a období po
 *   konci řady ({@see AccountingPeriodProvisioner}). Chybějící starší období
 *   a mezery v řadě vyžadují ruční založení. Existující uzavřené období zápis
 *   odmítne s 'period_not_open'.
 *   Neotevře se rok mimo rozsah 2000–2200 a rok, jehož dopočtené hranice by se
 *   překryly s existující (nepravidelnou) řadou — tam skončí zápis na
 *   'no_accounting_period' a rozhodne účetní.
 * - Idempotence (source_type + source_id): opakované postDocument téhož dokladu
 *   NEDUPLIKUJE. Existující zápis se přepočítá a přepíše IN-PLACE (smaž řádky +
 *   přepiš hlavičku i řádky, row_version++), zachová se stejné entry.id. Přechod
 *   koncept (posted_at NULL) → zaúčtováno je podporován. Oprava zaúčtovaného
 *   zápisu v UZAVŘENÉM období není možná — kontrola otevřenosti období vyhodí
 *   PostingException dřív; korekce po uzávěrce se dělá výhradně přes reverse()
 *   + nový zápis (§35). Manuální zápisy bez source_id se neidempotují (vždy nový).
 * - Audit: každý post/reverse zapíše do activity_log (action accounting.posted /
 *   accounting.reversed) s payloadem (before/after u přepisu).
 */
final class PostingService
{
    /** Automatický zápis v jednoduché formě nejde rozložit na dvojice (doklad zůstal nezaúčtovaný). */
    public const AUTOMATIC_PAIRING_FAILED = 'automatic_pairing_failed';

    public const POSTABLE_ISSUED_INVOICE_TYPES = ['invoice', 'credit_note', 'tax_document', 'penalty'];
    public const ADVANCE_FX_LINE_TEXT = 'Kurzový rozdíl při zúčtování zálohy';

    /**
     * Strop haléřového dorovnání 648/548 (v haléřích). Nad tímto rozdílem hlavička
     * dokladu (total_with_vat) a DPH evidence (základ+daň) prokazatelně nesedí (chybná
     * klasifikace řádku, ručně přepsaný total, §75 bez správného zaokrouhlení) — takový
     * rozdíl se NESMÍ tiše sesypat do 648/výnosu nebo 548/nákladu (masky nekonzistence
     * dat), ale musí jít zpátky k účetní jako chyba dokladu. 2 Kč (dvojnásobek
     * BankPostingService::ROUNDING_TOLERANCE_CENTS, protože sem navíc vstupuje i
     * kurzové zaokrouhlení dvou nezávislých přepočtů — hlavičky a per-řádku).
     */
    private const ROUNDING_TOLERANCE_CENTS = 200;

    /**
     * Zdroje typovaných vlastníků NNO: jejich zápisy hlídají vlastní důkazy řádků, proto
     * je jednoduchá forma nedělí na dvojice (vedou se jako `ineligible`). Zdroje SVJ sem
     * nepatří: jejich důkazy porovnávají zápis po dvojicích
     * ({@see \MyInvoice\Service\Accounting\Pair\TypedJournalPairs}).
     */
    private const PAIR_TYPED_SOURCES = [
        'nonprofit_capital' => true, 'nonprofit_membership' => true,
    ];

    /**
     * Zdroje modulu nemovitostí SVJ: dimenze jednotek si vede modul sám a jeho důkazy
     * (PaymentJournalProof, IssuanceJournalProof) porovnávají zapsané řádky s plánem,
     * proto jim zaúčtování po dvojicích středisko a dimenze na druhou stranu nedoplňuje.
     */
    private const PAIR_OWN_ANALYTICS_SOURCES = [
        'unit_charge' => true, 'unit_payment' => true,
    ];

    /**
     * Fallback účtu pro daň v režimu OSS, když kontace `oss.output.vat` chybí (instance,
     * která ještě nemá migraci 1295). Analytika k 345 (ostatní daně) — daň v režimu
     * jednoho správního místa NENÍ česká daň na výstupu: patří státu spotřeby, do
     * přiznání k DPH ani do KH nevstupuje a odvádí se samostatně. Na 343 by trvale
     * rozbíjela vazbu „zůstatek účtu = přiznání".
     */
    public const OSS_OUTPUT_VAT_ACCOUNT = '345.100';

    /**
     * Analytiky DPH (migrace 1323). Do teď měla KAŽDÁ noha daně holé '343', takže se
     * daň na vstupu a na výstupu na jednom účtu okamžitě vzájemně vynetovala. Účetní
     * je vede odděleně a na konci každého zdaňovacího období je interním dokladem
     * převádí na zúčtovací účet (viz {@see Vat\VatClearingService}):
     *   MD 343.200 / D 343.900  … daň na výstupu za období
     *   MD 343.900 / D 343.100  … daň na vstupu za období
     * Po něm jsou 343.100 i 343.200 za období nulové a na 343.900 leží přesně to, co
     * se odvede (nebo vrátí) — úhrada z banky ho pak vynuluje.
     *
     * Jsou to FALLBACKY: přednost má vždy kontace z `posting_rules` (viz {@see ruleCode()}),
     * ať si tenant může analytiky přepnout nebo zůstat na plochém 343.
     */
    /** Syntetika DPH — prefix, pod který všechny tři analytiky patří. */
    public const VAT_SYNTHETIC = '343';

    public const INPUT_VAT_ACCOUNT = '343.100';
    public const OUTPUT_VAT_ACCOUNT = '343.200';
    public const VAT_SETTLEMENT_ACCOUNT = '343.900';

    /**
     * Výchozí klíče předkontací, když si doklad vlastní nevybere.
     *
     * Konstanty, ne literály, protože se na tytéž hodnoty ptá i čtecí model
     * {@see PostingOriginService} („podle jaké šablony zápis vznikl"). Dva
     * nezávislé literály by se rozešly tiše a UI by ukazovalo předkontaci,
     * podle které se neúčtovalo.
     */
    public const DEFAULT_ISSUED_RULE_KEY = 'invoice.services.issued';
    public const DEFAULT_RECEIVED_RULE_KEY = 'invoice.services.received';
    public const DEFAULT_RECEIVED_ASSET_RULE_KEY = 'invoice.dhm.received';
    public const PENALTY_RULE_KEY = 'invoice.penalty.issued';

    /** @var array<int, ?string> per-request cache supplier_id => locked_until (B8). */
    private array $lockedUntilCache = [];

    /** @var array<string, bool> per-request cache "supplierId|code" => účet je v osnově a aktivní. */
    private array $postableAccountCache = [];

    /** @var array<int, array<string,string>> per-request cache supplier_id => [syntetika => jediná analytika]. */
    private array $singleAnalyticCache = [];

    /**
     * Mapa přesměru čtená aktuálním čtením (`FOR UPDATE`) v probíhající transakci.
     * Zámky drží řádky osnovy a historie definic až do konce transakce, takže je jiná
     * transakce nezmění. Změnu vlastní transakcí i konec transakce pozná čítač
     * {@see \MyInvoice\Infrastructure\Database\LoggingPdo::tableWriteCount()}.
     *
     * @var array{key:string, writes:string, map:array<string,string>}|null
     */
    private ?array $currentAnalyticMemo = null;

    private const SINGLE_ANALYTIC_TABLES = ['chart_of_accounts', 'accounting_account_definition_history', 'accounting_supplier_settings'];

    /** @var array<string,string> per-request cache "supplierId|code" => výsledný nedaňový účet. */
    private array $nonDeductibleAccountCache = [];

    /**
     * Účet, na který builder poslal položku dokladu: "zdroj|id dokladu" => [id položky => kód účtu].
     * Podle něj {@see DimensionStamper} rozdělí výsledkový řádek jen mezi položky, které
     * na něj opravdu patří.
     *
     * @var array<string,array<int,string>>
     */
    private array $itemAccountTrace = [];

    private array $stockAcquisitionTrace = [];

    private ?DimensionStamper $dimensionStamper = null;

    private ?ProductPostingDefaults $productDefaults = null;
    private ?RevenueRuleMatcher $revenueRules = null;
    private ?ItemPostingAccounts $itemPosting = null;
    private ?PartnerSettlementAccount $partnerSettlementAccount = null;

    private ?EntryFormService $entryForms = null;

    /** Posouzení párování posledního prepareDocumentLines() ({@see lastPairOutcome()}). */
    private ?array $pairOutcome = null;

    /**
     * Účtuje doklad, který se právě skládá (buildFromInvoice / buildFromPurchaseInvoice),
     * firma k jeho datu po dvojicích? Jen tehdy dostanou řádky builderu klíče pro
     * JournalPairer; složená firma má řádky přesně jako dřív (i v náhledu a auditu).
     */
    private bool $pairHints = false;

    private ?BankDocumentNumber $bankDocumentNumber = null;

    private ?AdvancePaidAccount $advancePaidAccount = null;

    /**
     * Varování pravidel dimenzí (vynucení `warning`) z posledního {@see postDocument()}.
     *
     * @var list<array{account_code:string, account_name:string, type_id:int, type_name:string, message:string}>
     */
    private array $dimensionWarnings = [];

    /**
     * Syntetiky, u kterých analytiku vybírá KONTEXT dokladu, ne osnova — proto se na ně
     * automatický přesměr {@see singleAnalyticMap()} nikdy nepoužije:
     *
     *  - 221 / 211 … analytika je dána bankovním účtem výpisu, resp. pokladnou dokladu
     *    ({@see Bank\BankAnalyticResolver}, CashRegisterService). Firma může mít dnes
     *    jeden účet a zítra dva; „jediná analytika" je u nich náhodný okamžitý stav a
     *    svést na ni nespárovaný pohyb by zamaskovalo neznámou protistranu.
     *  - 343 … vstup/výstup/zúčtování rozhoduje směr daně ({@see vatPostingCodes()},
     *    Vat\VatClearingService). Se třemi analytikami by přesměr stejně nenaskočil,
     *    ale kdyby si tenant dvě smazal, nesmí zbylá spolknout všechno.
     *  - 345 … šablona pod ním veze 345.100 = DPH v režimu OSS, tedy daň JINÉHO státu.
     *    To je podmnožina, ne náhrada: daň z nemovitostí ani silniční na ni nepatří.
     *    Bez téhle výjimky by přesměr nastal u KAŽDÉHO tenanta hned po naseedování.
     */
    // Veřejná, protože totéž pravidlo potřebuje i náhled „Doplnit podle osnovy"
    // ({@see PostingRuleChartAlignmentService}) — kdyby si seznam okopíroval, rozešel
    // by se s enginem při první změně.
    public const CONTEXT_DRIVEN_SYNTHETICS = ['211', '221', '343', '345'];

    public function __construct(
        private readonly Connection $db,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly AccountingPeriodRepository $periods,
        private readonly PostingRuleRepository $rules,
        private readonly JournalEntryRepository $journal,
        private readonly VatLedgerService $vatLedger,
        private readonly ActivityLogger $activity,
        private readonly ExpenseClassificationService $expenseClassification,
    ) {}

    /**
     * Zakladatel chybějících období. Staví se tady, ne v konstruktoru: potřebuje jen
     * závislosti, které tahle služba už má, a přidání devátého parametru do ctoru by
     * se protáhlo do každého místa, které PostingService skládá ručně. Stejný vzor
     * jako `new UnbookedDocumentsCounter($this->db)` v CrmAggregationService.
     */
    private function provisioner(): AccountingPeriodProvisioner
    {
        return new AccountingPeriodProvisioner($this->db, $this->periods, $this->activity);
    }

    /**
     * Chybějící účetní období → chyba, která uživatele DOVEDE tam, kde se období
     * zakládá. Doteď hláška končila u konstatování „období neexistuje", případně
     * odkazovala na sekci menu, která se tak nejmenuje (viz
     * {@see \MyInvoice\Service\Accounting\AccountingPeriodHealthService}) — účetní
     * pak hledala po záložkách. `entry_date`/`fiscal_year` v kontextu chyby jsou
     * strojová část: rozhraní z nich staví proklik na Uzávěrku s předvyplněným
     * rokem (`web/src/api/errors.ts::accountingPeriodTarget`), stejným vzorem jako
     * `payroll_year_closed`.
     */
    private function noPeriodException(int $supplierId, string $date, string $message): PostingException
    {
        return new PostingException('no_accounting_period', $message, 422, [
            'entry_date'  => $date,
            'fiscal_year' => $this->periods->fiscalCalendar($supplierId)->fiscalYearOfDate($date),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function prepareDocumentLines(int $supplierId, string $sourceType, ?int $sourceId, array $lines, string $entryDate, bool $currentRead = false, bool $keepComposite = false, bool $repost = false, ?bool &$sourceLinesRequired = null, ?array $carryFrom = null): array
    {
        $this->pairOutcome = null;
        // 1) překlad CODE → account_id (v rámci osnovy firmy) + kontrola vyváženosti.
        //    Vyváženost se ověřuje na RESOLVED řádcích (částky zaokr. na 2 des. místa),
        //    tj. přesně na tom, co se uloží — ne na surovém vstupu.
        $codeMap = $this->accounts->codeToIdMap($supplierId, $entryDate, $currentRead);
        $resolved = $this->resolveLines($supplierId, $lines, $codeMap, $sourceType, $entryDate, $currentRead);
        $source = $sourceLinesRequired !== null ? $resolved : null;
        $resolved = $this->stampProjectDimension($supplierId, $sourceType, $sourceId, $resolved);
        $stamper = $this->dimensionStamper();
        $itemAccounts = $this->itemAccountIds($supplierId, $sourceType, $sourceId, $codeMap, $entryDate, $currentRead);
        if ($repost && $sourceType === 'purchase_invoice' && $sourceId !== null && $itemAccounts === null && $stamper->enabled($supplierId)) {
            $itemAccounts = $this->purchaseDimensionAccountIds($supplierId, $sourceId, $codeMap, $entryDate, $currentRead);
        }
        $resolved = $stamper->stamp(
            $supplierId,
            $sourceType,
            $sourceId,
            $resolved,
            $itemAccounts,
            $entryDate,
            $this->takenOverEntries($supplierId, $sourceType, $sourceId, $carryFrom),
            $this->singleAnalyticMap($supplierId, $entryDate, $currentRead),
            $this->dimensionItemAmounts($supplierId, $sourceType, $sourceId),
        );
        $resolved = self::withoutStampHints($resolved);
        // Účtotvorná dimenze (migrace 1952): hodnota dimenze přepíše výsledkovou syntetiku
        // na analytiku z mapy, rozpad typu rozdělí řádek po analytikách. Až po razítkování
        // a rozpadech dokladu — rozhoduje výsledná dimenze řádku, ať ji dal doklad, položka,
        // produkt, pravidlo nebo volající (mzdy, ruční zápis). Bez mapy beze změny.
        // Časové rozlišení (odklad a rozpuštění 381/384) bere účet i dimenze z živého zápisu
        // dokladu, ze kterého částku přesouvá; dnešní mapa ho přesměrovat nesmí, jinak by se
        // odkládalo z analytiky, na které náklad či výnos neleží. Stejně drobný majetek
        // (381/501): účet bere ze zápisu dokladu, jinak účet pravidla. Řádek bez dokladu
        // dimenzi nemá (výchozí hodnoty pravidel podle účtu pro uzávěrku neplatí,
        // DimensionRuleService::RULE_SOURCES), takže by ho mapa ani dřív nepřesměrovala.
        $routed = in_array($sourceType, ['deferred_revenue_accrual', 'prepaid_expense_accrual', 'small_asset_accrual'], true)
            ? $resolved
            : (new DimensionAccountRouter($this->db))
                ->apply($supplierId, $resolved, $entryDate, $this->singleAnalyticMap($supplierId, $entryDate, $currentRead), $currentRead);
        if ($routed !== $resolved) {
            $resolved = $this->dimensionStamper()->linkColumns($supplierId, $routed);
        }
        // Pravidla dimenzí podle účtu (Firma → Dimenze → Pravidla): povinná dimenze
        // s vynucením `error` zápis odmítne, `warning` se vrátí přes dimensionWarnings().
        $this->dimensionWarnings = [];

        self::assertBalanced($resolved); // v haléřích; UnbalancedEntryException při nerovnosti

        if ($source !== null) {
            $shape = static fn (array $line): array => [$line['account_id'], $line['side'], self::cents($line['amount'])];
            $sourceLinesRequired = array_map($shape, $source) !== array_map($shape, $resolved);
        }

        return $this->pairLines($supplierId, $sourceType, $entryDate, $resolved, $currentRead, $keepComposite);
    }

    /**
     * Zápisy faktury, ze kterých nové zaúčtování přenese převzaté dimenze ({@see DimensionStamper}).
     * Bez zadání jsou to její živé zápisy: přepis na místě i náhled tak dají totéž co přeúčtování.
     *
     * @param list<int>|null $carryFrom zápisy, které volající právě stornoval
     * @return list<int>
     */
    private function takenOverEntries(int $supplierId, string $sourceType, ?int $sourceId, ?array $carryFrom): array
    {
        if ($sourceId === null || !in_array($sourceType, ['invoice', 'purchase_invoice'], true)) return [];
        return array_map('intval', $carryFrom ?? array_keys((new DocumentPostingGroup($this->db))
            ->sourceEntries($supplierId, $sourceType, $sourceId, $this->db->pdo()->inTransaction(), true)));
    }

    /**
     * Jednoduchý (párový) zápis: ve firmě, která má k `entry_date` jednoduchou formu,
     * rozloží vyvážené řádky na dvojice ({@see JournalPairer}). Tím jdou dvojicemi všechny
     * cesty přes PostingService najednou, včetně náhledu zápisu v editoru dokladu.
     *
     * Složená forma: řídicí klíče builderu (`pair_group`, `pair_role`) i `pair_no` se
     * zahodí a řádky jsou přesně jako dřív. Nerozdělitelný zápis (M : N bez pravidla):
     * ruční zápis se odmítne (`pairing_required`), automatický taky
     * ({@see AUTOMATIC_PAIRING_FAILED}) a doklad zůstane nezaúčtovaný. Výjimkou je mzdový
     * předpis, který se zaúčtuje složeně a posouzení si přečte postDocumentOnce()
     * z {@see $pairOutcome}.
     * Typovaní vlastníci (SVJ předpisy) a importy (`$keepComposite`) zůstávají složené.
     *
     * @param list<array<string,mixed>> $resolved
     * @return list<array<string,mixed>>
     */
    private function pairLines(int $supplierId, string $sourceType, string $entryDate, array $resolved, bool $currentRead, bool $keepComposite): array
    {
        $form = $this->entryForms()->formAt($supplierId, $entryDate, $currentRead);
        if (!$form->isSingle()) {
            $hasPairs = false;
            foreach ($resolved as $line) {
                if (isset($line['pair_no'])) {
                    $hasPairs = true;
                    break;
                }
            }
            if ($hasPairs) {
                throw new PostingException(
                    JournalPairInvariant::COMPOSITE_FORM,
                    JournalPairInvariant::message(JournalPairInvariant::COMPOSITE_FORM),
                );
            }
            return JournalPairer::stripPairKeys($resolved);
        }
        if ($keepComposite || isset(self::PAIR_TYPED_SOURCES[$sourceType])) {
            $this->pairOutcome = ['status' => 'ineligible', 'reason' => $keepComposite ? 'import' : 'typed_owner'];
            return JournalPairer::stripPairKeys($resolved);
        }
        try {
            $result = JournalPairer::pair($resolved, preserveLineText: StockAccountingPosting::usesPerLineJournalText($sourceType));
        } catch (JournalPairException $e) {
            throw new PostingException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->context);
        }
        if ($result['status'] === JournalPairer::STATUS_PAIRED) {
            // Středisko, zakázka a dimenze dvojice i na saldokontní straně (311, 321, …),
            // aby přehledy a rozvaha po dimenzi seděly po dvojicích.
            return isset(self::PAIR_OWN_ANALYTICS_SOURCES[$sourceType])
                ? $result['lines']
                : JournalPairer::shareAnalytics($result['lines']);
        }
        $reason = (string) ($result['reason'] ?? JournalPairer::REASON_MANY_TO_MANY);
        if ($sourceType === 'manual') {
            throw new PostingException(
                'pairing_required',
                'Zápis v období s jednoduchou formou zápisu musí být po dvojicích (účet MD, účet Dal, částka).',
                422,
                ['reason' => $reason],
            );
        }
        // Platí i pro mzdový předpis: ten skládá dvojice sám (PayrollPostingLineBuilder::
        // singleEntryLines, přeřazení střediska jako storno a nová dvojice), takže M : N
        // z něj znamená chybu a předpis zůstane nezaúčtovaný.
        throw self::automaticPairingFailed($sourceType, $reason);
    }

    /**
     * Automatický zápis v jednoduché formě, který nejde rozložit na dvojice, se do deníku
     * nezapíše: doklad zůstane nezaúčtovaný (fronta doúčtování, ruční zaúčtování po
     * dvojicích) a automatika ho zaloguje jako každou jinou chybu zaúčtování.
     */
    public static function automaticPairingFailed(string $sourceType, string $reason): PostingException
    {
        return new PostingException(
            self::AUTOMATIC_PAIRING_FAILED,
            'Zápis dokladu nejde v jednoduché formě rozložit na dvojice MD/Dal. Doklad zůstal nezaúčtovaný: '
                . 'zaúčtujte ho ručně po dvojicích nebo upravte předkontaci.',
            422,
            ['reason' => $reason, 'source_type' => $sourceType],
        );
    }

    /**
     * Posouzení posledního {@see prepareDocumentLines()}: null = dvojice nebo složená forma,
     * jinak stav pro `journal_entry_pair_status` (zápis zůstal v jednoduché formě složený).
     *
     * @return array{status:string, reason:string}|null
     */
    public function lastPairOutcome(): ?array
    {
        return $this->pairOutcome;
    }

    private function entryForms(): EntryFormService
    {
        return $this->entryForms ??= new EntryFormService(
            $this->db,
            $this->activity,
            new \MyInvoice\Repository\AccountingModeRepository($this->db),
            new \MyInvoice\Security\FrameworkScopePolicy($this->db),
        );
    }

    /**
     * Sestaví a zapíše vyvážený účetní zápis. Vrací id zápisu (existující při
     * re-postu, nový jinak).
     *
     * @param 'invoice'|'purchase_invoice'|'bank'|'cash'|'asset'|'manual'|'closing'|'opening'|'payroll'|'payroll_payment'|'payroll_travel'|'payroll_accident_insurance'|'vat_clearing' $sourceType
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float|int|string, cost_center?:?string}> $lines
     * @param array{
     *     entry_date:string, document_date?:?string, document_no?:?string, description?:?string,
     *     posted?:bool, posted_at?:?string, posted_by?:?int, user_id?:?int, ip?:?string, user_agent?:?string,
     *     expected_row_version?:?int
     * } $meta
     *
     * @throws UnbalancedEntryException když Σ MD ≠ Σ D
     * @throws PostingException při chybějícím účtu / zavřeném / chybějícím období
     */
    public function postDocument(int $supplierId, string $sourceType, ?int $sourceId, array $lines, array $meta, ?int $rewriteEntryId = null): int
    {
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): int => $this->postDocumentOnce($supplierId, $sourceType, $sourceId, $lines, $meta, rewriteEntryId: $rewriteEntryId),
        );
    }

    public function preflightPropertyIssuanceBatch(int $supplierId, array $documents): IssuancePostingBatchContext
    {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction() || $documents === []) {
            throw new \LogicException('Property issuance batch preflight requires an owning transaction.');
        }
        $periodStatuses = (new DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
        (new SystemDimensionWritePolicy($this->db))->lockContext($supplierId);
        (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->lockContext($supplierId);
        (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->acquire($supplierId);
        $lockedUntil = $this->lockedUntilForUpdate($supplierId);
        $dates = [];
        $ids = [];
        foreach ($documents as $document) {
            $sourceId = (int) ($document['source_id'] ?? 0);
            $lines = $document['lines'] ?? null;
            $meta = $document['meta'] ?? null;
            $entryDate = is_array($meta) ? (string) ($meta['entry_date'] ?? '') : '';
            if ($sourceId < 1 || !is_array($lines) || $lines === [] || !is_array($meta) || $entryDate === '' || isset($ids[$sourceId])) {
                throw new \LogicException('Invalid property issuance batch document.');
            }
            if ($lockedUntil !== null && $entryDate <= $lockedUntil) {
                throw new PostingException('date_locked', 'Datum účetního případu ' . $entryDate . ' je uzamčené k ' . $lockedUntil
                    . ' (podané daňové přiznání / ruční zámek období) — do zamčeného data nelze účtovat. Zámek posuň v nastavení účetnictví (smí správce nebo role s právem posunout zámek).');
            }
            $dates[$entryDate] = true;
            $ids[$sourceId] = true;
        }
        $sourceIds = array_keys($ids);
        sort($sourceIds, SORT_NUMERIC);
        foreach (array_chunk($sourceIds, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare("SELECT source_id FROM journal_entries WHERE supplier_id=? AND source_type='unit_charge' AND source_id IN ({$marks}) AND posted_at IS NOT NULL AND reversed_by IS NULL ORDER BY source_id FOR UPDATE");
            $stmt->execute([$supplierId, ...$chunk]);
            if ($stmt->fetchColumn() !== false) throw new \LogicException('Property issuance batch source already has an active journal entry.');
        }
        $periods = [];
        ksort($dates, SORT_STRING);
        foreach (array_keys($dates) as $entryDate) {
            $period = $this->periods->findForDateForUpdate($supplierId, $entryDate);
            if ($period === null) {
                $this->provisioner()->ensureOpenPeriodForDate($supplierId, $entryDate, AccountingPeriodProvisioner::REASON_POSTING, null);
                $period = $this->periods->findForDateForUpdate($supplierId, $entryDate);
            }
            if ($period === null) throw $this->noPeriodException($supplierId, $entryDate, 'Pro datum ' . $entryDate . ' neexistuje účetní období.');
            if ($period['status'] !== 'open') {
                throw new PostingException('period_not_open', 'Účetní období ' . FiscalPeriodKey::label((int) $period['fiscal_year']) . ' je ve stavu "' . $period['status'] . '" — do uzavřeného období nelze účtovat (§35 ZoÚ).');
            }
            $periodStatuses[(int) $period['id']] = (string) $period['status'];
            $periods[$entryDate] = $period;
        }
        $prepared = [];
        foreach ($documents as $document) {
            $sourceId = (int) $document['source_id'];
            $meta = $document['meta'];
            $entryDate = (string) $meta['entry_date'];
            $resolved = $this->prepareDocumentLines($supplierId, 'unit_charge', $sourceId, $document['lines'], $entryDate, true);
            $prepared[] = [
                'source_id' => $sourceId,
                'entry_date' => $entryDate,
                'period' => $periods[$entryDate],
                'request_hash' => IssuancePostingBatchContext::requestHash($supplierId, $sourceId, $document['lines'], $meta),
                'resolved_hash' => \MyInvoice\Service\Property\PropertyInput::hash($resolved),
                'resolved_lines' => $resolved,
                'header' => [
                    'period_id' => (int) $periods[$entryDate]['id'],
                    'document_date' => $meta['document_date'] ?? null,
                    'document_no' => $meta['document_no'] ?? null,
                    'description' => $meta['description'] ?? null,
                    'posted_by' => $meta['posted_by'] ?? null,
                ],
            ];
        }
        foreach (array_keys($dates) as $entryDate) {
            $lines = [];
            foreach ($prepared as $document) if ($document['entry_date'] === $entryDate) array_push($lines, ...$document['resolved_lines']);
            (new SystemDimensionWritePolicy($this->db))->assertJournal([
                'supplier_id' => $supplierId,
                'period_id' => (int) $periods[$entryDate]['id'],
                'entry_date' => $entryDate,
                'source_type' => 'unit_charge',
                'source_id' => null,
                'posted_at' => date('Y-m-d H:i:s'),
            ], $lines);
        }
        return IssuancePostingBatchContext::begin($this->db, $supplierId, $periodStatuses, $lockedUntil, $prepared);
    }

    public function postPropertyIssuanceBatchDocument(IssuancePostingBatchContext $context, int $supplierId, int $sourceId, array $lines, array $meta): int
    {
        return $this->postDocumentOnce($supplierId, 'unit_charge', $sourceId, $lines, $meta, $context);
    }

    /**
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float|int|string, cost_center?:?string}> $lines
     * @param array<string,mixed> $meta
     */
    private function postDocumentOnce(int $supplierId, string $sourceType, ?int $sourceId, array $lines, array $meta, ?IssuancePostingBatchContext $batchContext = null, ?int $rewriteEntryId = null): int
    {
        if ($lines === []) {
            throw new PostingException('empty_entry', 'Účetní zápis nemá žádné řádky.');
        }
        $entryDate = (string) ($meta['entry_date'] ?? '');
        if ($entryDate === '') {
            throw new PostingException('missing_entry_date', 'Chybí datum účetního případu (meta.entry_date).');
        }
        if ($sourceType === 'payroll') {
            $this->assertPayrollPostingContext($supplierId, $sourceId);
        }


        // R7 (Epic F4): flag allow_closing_period smí nastavit VÝHRADNĚ ClosingService —
        // závěrkové zápisy k ends_on se účtují do období ve stavu 'closing' (nikdy closed/approved).
        $allowClosing = !empty($meta['allow_closing_period']);
        $allowedStatuses = $allowClosing ? ['open', 'closing'] : ['open'];

        $posted   = (bool) ($meta['posted'] ?? true);
        $postedBy = $posted ? ($meta['posted_by'] ?? null) : null;

        // 2)+3) zápis v transakci. EP-3 (souběh účtování × uzávěrky): období pro entry_date
        //   se načítá AŽ UVNITŘ transakce a POD řádkovým zámkem (SELECT … FOR UPDATE), takže
        //   souběžná uzávěrka (ClosingService::start/closeBooks… drží týž řádek období přes
        //   lockPeriod → findForUpdate) se SERIALIZUJE: buď tento zápis zamkne období první a
        //   uzávěrka počká, nebo uzávěrka commitne přechod na 'closing'/'closed' a tento zápis
        //   pak POD zámkem uvidí nový stav a odmítne (period_not_open). Dřív se stav ověřoval
        //   PŘED začátkem transakce, takže zápis mohl propadnout do právě uzavíraného období.
        //   Původní zápis může ležet v jiném období než nové datum. Proto se před deníkem
        //   zamknou období firmy a pro přepis se zachovají jejich aktuální stavy.
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $batchDocument = $batchContext?->claim($this->db, $supplierId, (int) $sourceId, $lines, $meta);
            if ($batchContext === null) {
                $periodStatuses = (new DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
                (new SystemDimensionWritePolicy($this->db))->lockContext($supplierId);
                (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->lockContext($supplierId);
                (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->acquire($supplierId);
            } else {
                $periodStatuses = $batchContext->periodStatuses($this->db);
            }
            if ($sourceId !== null && $sourceType === 'invoice') {
                // Fakturu krytou ostatní pohledávkou (migrace 2246) účtuje zápis pohledávky.
                // Čte se až pod zámkem období, který drží i navázání faktury.
                $document = $pdo->prepare('SELECT status, other_item_id FROM invoices WHERE id = ? AND supplier_id = ? LOCK IN SHARE MODE');
                $document->execute([$sourceId, $supplierId]);
                $invoice = $document->fetch(PDO::FETCH_ASSOC);
                if ($invoice !== false && $invoice['status'] === 'cancelled') {
                    throw new PostingException('document_not_postable', 'Stornovanou vydanou fakturu nelze zaúčtovat.');
                }
                if ($invoice !== false && $invoice['other_item_id'] !== null) {
                    throw self::coveredByOtherItemException($sourceId);
                }
            }
            if ($sourceId !== null && in_array($sourceType, ['invoice', 'purchase_invoice'], true)) {
                $group = (new DocumentPostingGroup($this->db))->active($supplierId, $sourceType, $sourceId, true);
                // Zaúčtovat již převzatý doklad je idempotentní jen pro cesty, které
                // pouze zajišťují zaúčtování a výslovně o to požádají. Přepis patří do
                // výslovného přeúčtování, které nejprve vyřeší CELOU skupinu.
                if (DocumentPostingGroup::hasOwnedEntries($group) && empty($meta['explicit_repost'])
                    && !empty($meta['posting_group_idempotent'])) {
                    $this->dimensionWarnings = [];
                    if ($ownTx) $pdo->commit();
                    return (int) $group[0]['id'];
                }
                // Jediný přímý zápis dokladu se přepíše na místě jako před zavedením
                // skupin a vazba vlastnictví na něm zůstane. Rozdělený předpis nebo
                // ruční člen bez zdroje by přepis zdvojil, proto volající dostane chybu.
                if (DocumentPostingGroup::hasOwnedEntries($group) && !(empty($meta['explicit_repost'])
                    && DocumentPostingGroup::isSingleDirectEntry($group, $sourceType, $sourceId))) {
                    throw new PostingException('posting_group_requires_repost',
                        'Doklad má převzaté zaúčtování. Přeúčtujte celou skupinu z detailu dokladu.', 409);
                }
            }
            if ($sourceType === 'bank' && $sourceId !== null) {
                (new PayrollBankEvidenceGuard($this->db))->assertAvailableForBankPosting($sourceId);
            }
            $period = $batchDocument['period'] ?? $this->periods->findForDateForUpdate($supplierId, $entryDate);
            if ($period === null) {
                // Provisioner ověří, zda je možné období při účtování doplnit.
                // Stav období dál čteme pod zámkem kvůli souběhu s uzávěrkou.
                $this->provisioner()->ensureOpenPeriodForDate(
                    $supplierId,
                    $entryDate,
                    AccountingPeriodProvisioner::REASON_POSTING,
                    isset($meta['user_id']) ? (int) $meta['user_id'] : null,
                );
                $period = $this->periods->findForDateForUpdate($supplierId, $entryDate);
            }
            if ($period === null) {
                throw $this->noPeriodException($supplierId, $entryDate, 'Pro datum ' . $entryDate . ' neexistuje účetní období.');
            }
            if (!in_array($period['status'], $allowedStatuses, true)) {
                throw new PostingException(
                    'period_not_open',
                    'Účetní období ' . FiscalPeriodKey::label((int) $period['fiscal_year']) . ' je ve stavu "' . $period['status']
                        . '" — do uzavřeného období nelze účtovat (§35 ZoÚ).',
                );
            }
            $periodStatuses[(int) $period['id']] = (string) $period['status'];
            StockAcquisitionCaseGuard::assertUnclaimedBridge($pdo, $supplierId, $sourceType, $entryDate, $lines);

            // B8 (audit 2026-07): měkký zámek k datu (soft-close) — jemnější než celý rok.
            // Datum <= locked_until je zamčené (podané DPH přiznání / ruční zámek). Zámek je
            // tvrdá brána bez bypassu z requestu (§35) — opravu zamčeného zápisu řeší storno
            // protizápisem do otevřeného data (viz reverse()), ne obcházení tohoto zámku.
            //
            // Jediná výjimka: přepis EXISTUJÍCÍHO zápisu, který jen přesouvá částky mezi účty
            // téže třídy bez daňového dopadu ({@see TaxNeutralReclassification}). Zámek chrání
            // podané DPH a to se tím nemění. Flag `tax_neutral_rewrite` nastavuje výhradně
            // DocumentRepostService a sám nic nepovolí — podmínky se ověřují znovu níž,
            // pod zámkem řádku zápisu (assertTaxNeutralRewrite).
            $lockedUntil = $batchContext?->lockedUntil($this->db) ?? $this->lockedUntilForUpdate($supplierId);
            $dateLocked = $lockedUntil !== null && $entryDate <= $lockedUntil;
            $taxNeutralRewrite = $dateLocked && !empty($meta['tax_neutral_rewrite']);
            // Druhá výjimka: zápis kroku uzávěrky. DPH za prosinec bývá podané dřív, než se
            // uzavírá rok, a zámek k 31. 12. by pak zastavil každý závěrkový zápis. DPH se počítá
            // z dokladů, ne z deníku, takže ho tyto zápisy nemění. Flag nastavuje jen ClosingService.
            $closingStepInLock = $dateLocked && $allowClosing;
            // Třetí výjimka: zúčtování DPH ke konci období s podaným přiznáním
            // ({@see \MyInvoice\Service\Accounting\Vat\FiledVatClearingLock}). Flag nastavuje
            // jen VatClearingService u vědomého spuštění a sám nic nepovolí: podání se ověří tady.
            $vatClearingInLock = $dateLocked && !$taxNeutralRewrite && !$closingStepInLock
                && $sourceType === Vat\VatClearingService::SOURCE_TYPE
                && !empty($meta['vat_clearing_filed_lock'])
                && (new Vat\FiledVatClearingLock($this->db))->allows($supplierId, $entryDate);
            // Čtvrtá výjimka: zápis bez vlivu na DPH v datu, které zamklo podané DPH. Flag nastavuje
            // ruční zápis, interní doklad a oprava data bankovního pohybu, řádky se ověří níž.
            // Zámek nastavený ručně k jinému datu platí bez výjimky.
            $vatFreeInLock = $dateLocked && !$taxNeutralRewrite && !$closingStepInLock && !$vatClearingInLock
                && !empty($meta['vat_free_in_lock']) && $rewriteEntryId === null
                && in_array($sourceType, ['manual', 'bank'], true)
                && $this->lockedByFiledVat($supplierId, (string) $lockedUntil);
            if ($dateLocked && !$taxNeutralRewrite && !$closingStepInLock && !$vatClearingInLock && !$vatFreeInLock) {
                throw self::dateLockedException($entryDate, (string) $lockedUntil);
            }

            // Importy převzaté historie zůstávají složené i v jednoduché formě; o rozdělení
            // rozhodne převod zápisů (`entry_form_override` = 'composite').
            $keepComposite = ($meta['entry_form_override'] ?? null) === 'composite';
            if (isset($batchDocument['resolved_lines'])) {
                // Dávka předpisů SVJ skládala řádky (i dvojice) už v preflightu.
                $resolved = $batchDocument['resolved_lines'];
                $pairOutcome = null;
                if (array_filter($resolved, static fn (array $l): bool => isset($l['pair_no'])) === []
                    && $this->entryForms()->formAt($supplierId, $entryDate, true)->isSingle()) {
                    throw self::automaticPairingFailed($sourceType, JournalPairer::REASON_MANY_TO_MANY);
                }
            } else {
                $carryFrom = $meta['carry_dimensions_from'] ?? $meta['inherit_line_trace_from'] ?? null;
                $resolved = $this->prepareDocumentLines($supplierId, $sourceType, $sourceId, $lines, $entryDate, true, $keepComposite,
                    repost: !empty($meta['explicit_repost']),
                    carryFrom: $carryFrom === null ? null : array_map('intval', (array) $carryFrom));
                $pairOutcome = $this->pairOutcome;
            }

            if ($vatFreeInLock) {
                $violation = TaxNeutralReclassification::newEntryViolation(
                    $resolved,
                    $this->accounts->idToAccountMap($supplierId, $entryDate, true),
                    $this->incomeTaxFiledForDate($supplierId, $entryDate),
                );
                if ($violation !== null) {
                    throw self::dateLockedException($entryDate, (string) $lockedUntil, TaxNeutralReclassification::describe($violation));
                }
            }

            // Přeúčtování ručními řádky přebírá aktuální stopu i ze stornovaného zdroje.
            // Čtení patří až za zámky období a nastavení, stejně jako ostatní čtení deníku.
            if (!empty($meta['inherit_line_trace_from'])) {
                $traceIds = array_map('intval', (array) $meta['inherit_line_trace_from']);
                $resolved = $this->inheritLineTrace(
                    $supplierId,
                    (new DocumentPostingGroup($this->db))->lines($supplierId, $traceIds, true),
                    $resolved,
                    $entryDate,
                );
            }

            // Popis zápisu: když ho volající nedodá (auto-post / bulk / ruční post bez
            // textu), dopočítá se deterministický default z dat dokladu — deník nesmí
            // zůstat s prázdným popisem („—"). Explicitní popis (storno/oprava/uzávěrka)
            // má vždy přednost a nechává se beze změny.
            $description = $meta['description'] ?? null;
            if ($description === null || trim((string) $description) === '') {
                $description = $this->defaultDescription($supplierId, $sourceType, $sourceId);
            }
            // Číslo bankovního dokladu určuje jen řada účtu a měsíc zápisu, nikdy volající:
            // jinak by každá cesta (párování, pravidlo, převod, kreditka, přeúčtování) mohla
            // číslovat po svém a po novém importu výpisu by týž pohyb dostal jiné číslo.
            $bankDocument = BankDocumentNumber::numbersSource($sourceType) && $sourceId !== null;
            $documentNo = $bankDocument
                ? $this->bankDocumentNumber()->forTransaction($supplierId, $sourceId, $entryDate)
                : ($meta['document_no'] ?? null);
            // Zápis faktury nese číslo dokladu i tehdy, když ho volající nedodá (automatické
            // zaúčtování po vystavení, přeúčtování zápisu bez čísla) — viz DocumentEntryNumber.
            if (($documentNo === null || trim((string) $documentNo) === '') && $sourceId !== null) {
                $documentNo = (new DocumentEntryNumber($this->db))->forDocument($supplierId, $sourceType, $sourceId);
            }
            $header = [
                'supplier_id'   => $supplierId,
                'period_id'     => (int) $period['id'],
                'entry_date'    => $entryDate,
                'document_date' => $meta['document_date'] ?? null,
                'document_no'   => $documentNo,
                'description'   => $description,
                'source_type'   => $sourceType,
                'source_id'     => $sourceId,
                'posted_at'     => $posted ? ($meta['posted_at'] ?? date('Y-m-d H:i:s')) : null,
                'posted_by'     => $postedBy,
            ];
            if ($pairOutcome !== null) {
                // Zápis zůstal v jednoduché formě složený: zapisovač řádků ho přijme jen
                // s posouzením a zaznamená ho do journal_entry_pair_status.
                $header['pair_status'] = $pairOutcome['status'];
                $header['pair_status_reason'] = $pairOutcome['reason'];
            }
            if ($batchContext !== null) $header['issuance_posting_batch_context'] = $batchContext;

            // Idempotence se ptá na AKTIVNÍ zápis dokladu (migrace 1752). Stornovaný
            // zápis se úmyslně NEBERE: §35 ZoÚ opravuje po stornu novým zápisem, ne
            // mutací stornovaného — a přesně to říká i docblock rewriteExisting(). Dokud
            // se sem tahal poslední (byť stornovaný) zápis, skončilo přeúčtování
            // stornovaného dokladu chybou `entry_reversed` a doklad se nedal zaúčtovat
            // znovu vůbec. Kontrola `entry_reversed` v rewriteExisting zůstává jako
            // pojistka pro volající, kteří si existující zápis dohledají jinak.
            $existing = $rewriteEntryId !== null
                ? $this->journal->findForUpdate($rewriteEntryId, $supplierId)
                : ($sourceId === null ? null : $this->journal->findActiveBySourceForUpdate($supplierId, $sourceType, $sourceId));

            if ($rewriteEntryId !== null) {
                if ($existing === null || $existing['posted_at'] === null
                    || $existing['source_type'] !== $sourceType || $existing['source_id'] !== $sourceId
                    || $existing['entry_date'] !== $entryDate || (int) $existing['period_id'] !== (int) $period['id']) {
                    throw new PostingException('version_conflict', 'Původní zaúčtování dokladu se mezitím změnilo.', 409);
                }
                $header = array_replace($header, array_intersect_key($existing, array_flip([
                    'document_date', 'document_no', 'description', 'posted_at', 'posted_by',
                ])));
            }

            if ($existing !== null) {
                if ($batchContext !== null) throw new \LogicException('Property issuance batch source changed after preflight.');
                if ($sourceType === 'payroll') {
                    throw new PostingException(
                        'payroll_rewrite_forbidden',
                        'Zaúčtovaný mzdový předpis je neměnný; oprava patří do nové revize.',
                    );
                }
                if ($bankDocument && $this->bankDocumentNumber()->isTakenOver($supplierId, (int) $existing['id'])) {
                    $header['document_no'] = $existing['document_no'];
                }
                $existing['lines'] = $this->journal->linesForEntry((int) $existing['id'], $supplierId, true);
                if ($taxNeutralRewrite) {
                    $this->assertTaxNeutralRewrite($supplierId, $existing, $entryDate, $resolved);
                    $resolved = $this->inheritLineTrace($supplierId, $existing['lines'], $resolved, $entryDate);
                }
                $entryId = $this->rewriteExisting(
                    $supplierId,
                    $existing,
                    $header,
                    $resolved,
                    $periodStatuses,
                    $lockedUntil,
                    $allowClosing,
                    isset($meta['expected_row_version']) ? (int) $meta['expected_row_version'] : null,
                    $taxNeutralRewrite || $closingStepInLock
                        || ($vatClearingInLock && (string) ($existing['entry_date'] ?? '') === $entryDate),
                );
                $auditPayload = [
                    'source_type' => $sourceType,
                    'source_id'   => $sourceId,
                    'reposted'    => true,
                    'before'      => ['posted_at' => $existing['posted_at'], 'lines' => $existing['lines'] ?? []],
                    'after'       => ['posted_at' => $header['posted_at'], 'lines' => $resolved],
                ];
            } else {
                if ($taxNeutralRewrite) {
                    // Výjimka ze zámku platí jen pro přepis zápisu, který už existuje.
                    throw new PostingException(
                        'date_locked',
                        'Datum účetního případu ' . $entryDate . ' je uzamčené k ' . $lockedUntil
                            . ' a doklad nemá zápis, který by se dal přepsat — nový zápis do zamčeného data nelze.',
                    );
                }
                $this->dimensionWarnings = $this->dimensionStamper()->rules()->check($supplierId, $sourceType, $resolved, $entryDate);
                try {
                    $entryId = $this->journal->insert($header, $resolved);
                } catch (\PDOException $e) {
                    // Souběžný request stihl vložit zápis pro týž zdroj dřív (unique
                    // uq_je_supplier_source) → převeď na idempotentní přepis místo duplicity.
                    if (($e->errorInfo[0] ?? null) !== '23000' || $sourceId === null) {
                        throw $e;
                    }
                    // ZAMYKAJÍCÍ čtení: prostý findBySource by v REPEATABLE READ vracel
                    // snapshot z počátku transakce, kde vítězný (čerstvě commitnutý) řádek
                    // ještě není → null a re-throw. FOR UPDATE přečte poslední commitnutou
                    // verzi, takže retry dostane AKTUÁLNÍ vítězný zápis, ne stale/null.
                    $raced = $this->journal->findActiveBySourceForUpdate($supplierId, $sourceType, $sourceId);
                    if ($raced === null) {
                        throw $e;
                    }
                    if ($sourceType === 'payroll') {
                        throw new PostingException(
                            'payroll_rewrite_forbidden',
                            'Zaúčtovaný mzdový předpis je neměnný; oprava patří do nové revize.',
                        );
                    }
                    $raced['lines'] = $this->journal->linesForEntry((int) $raced['id'], $supplierId, true);
                    $entryId = $this->rewriteExisting(
                        $supplierId,
                        $raced,
                        $header,
                        $resolved,
                        $periodStatuses,
                        $lockedUntil,
                        $allowClosing,
                        isset($meta['expected_row_version']) ? (int) $meta['expected_row_version'] : null,
                    );
                }
                $auditPayload = [
                    'source_type' => $sourceType,
                    'source_id'   => $sourceId,
                    'reposted'    => false,
                    'lines'       => $resolved,
                ];
            }

            $this->activity->log(
                'accounting.posted',
                $meta['user_id'] ?? null,
                'journal_entry',
                $entryId,
                $auditPayload,
                $meta['ip'] ?? null,
                $meta['user_agent'] ?? null,
                $supplierId,
            );
            if ($vatClearingInLock) {
                $this->activity->log(
                    'accounting.vat_clearing_lock_exception',
                    $meta['user_id'] ?? null,
                    'journal_entry',
                    $entryId,
                    [
                        'reason'       => Vat\FiledVatClearingLock::REASON,
                        'entry_date'   => $entryDate,
                        'locked_until' => $lockedUntil,
                        'source_id'    => $sourceId,
                    ],
                    $meta['ip'] ?? null,
                    $meta['user_agent'] ?? null,
                    $supplierId,
                );
            }

            if ($posted && $sourceType === 'purchase_invoice' && $sourceId !== null
                && StockAccountingMethod::isA($pdo, $supplierId, $entryDate, currentRead: true)) {
                $amounts = $this->stockAcquisitionTrace[$supplierId][$sourceId] ?? [];
                (new StockAcquisitionInvoiceRows($this->db, new StockUnitConverter($this->db)))
                    ->write($supplierId, $sourceId, $entryId, $amounts);
            }
            if ($batchContext !== null) $batchContext->complete($this->db, (int) $sourceId);

            if ($ownTx) {
                $pdo->commit();
            }
            return $entryId;
        } catch (\Throwable $e) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $e) && $ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Vymění v ŽIVÉM zaúčtovaném zápisu dokladu jen vybrané řádky — ostatní řádky (jejich
     * dimenze, rozpady, ruční přeúčtování) i hlavička včetně posted_at/posted_by zůstávají.
     * Pro dorovnání jedné části kontace, kterou určuje jiný doklad (zúčtování zálohy
     * podle její úhrady), kde by přepis celého zápisu přes {@see postDocument()} zahodil
     * dimenze řádků a rozpady podle položek.
     *
     * Stejné pojistky jako přepis zápisu (§35): otevřené období zápisu, nezamčené datum,
     * nestornovaný zápis, optimistický zámek `expectedRowVersion`, a podvojnost — vyměněné
     * řádky musí mít stejný rozdíl MD − D jako ty odebrané. Nové řádky se razítkují
     * dimenzemi dokladu stejně jako při zaúčtování.
     *
     * @param list<int> $removeLineIds řádky zápisu, které se odeberou
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float|int|string, cost_center?:?string}> $addLines
     * @param array{user_id?:?int, ip?:?string, user_agent?:?string} $meta
     * @return int id zápisu
     *
     * @throws PostingException entry_not_found | version_conflict | period_not_open | date_locked | unbalanced_entry
     */
    public function replaceEntryLines(
        int $supplierId,
        string $sourceType,
        int $sourceId,
        int $expectedRowVersion,
        array $removeLineIds,
        array $addLines,
        array $meta = [],
    ): int {
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): int => $this->replaceEntryLinesOnce($supplierId, $sourceType, $sourceId, $expectedRowVersion, $removeLineIds, $addLines, $meta),
        );
    }

    /**
     * @param list<int> $removeLineIds
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float|int|string, cost_center?:?string}> $addLines
     * @param array{user_id?:?int, ip?:?string, user_agent?:?string} $meta
     */
    private function replaceEntryLinesOnce(
        int $supplierId,
        string $sourceType,
        int $sourceId,
        int $expectedRowVersion,
        array $removeLineIds,
        array $addLines,
        array $meta,
    ): int {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $periodStatuses = (new DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
            (new SystemDimensionWritePolicy($this->db))->lockContext($supplierId);
            (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->lockClaims($supplierId);
            (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->acquire($supplierId);
            $lockedUntil = $this->lockedUntilForUpdate($supplierId);
            $entry = $this->journal->findActiveBySourceForUpdate($supplierId, $sourceType, $sourceId);
            if ($entry === null || ($entry['posted_at'] ?? null) === null) {
                throw new PostingException('entry_not_found', 'Doklad nemá živý zaúčtovaný zápis.', 404);
            }
            $this->guardStockPosting($supplierId, $entry);
            $entryId = (int) $entry['id'];
            if ((int) ($entry['row_version'] ?? -1) !== $expectedRowVersion) {
                throw new PostingException('version_conflict', 'Zápis #' . $entryId . ' se mezitím změnil — načtěte aktuální stav.', 409);
            }
            if (($periodStatuses[(int) $entry['period_id']] ?? null) !== 'open') {
                throw new PostingException('period_not_open', 'Zápis #' . $entryId . ' je v období, které není otevřené (§35 ZoÚ).');
            }
            $entryDate = (string) $entry['entry_date'];
            if ($lockedUntil !== null && $entryDate <= $lockedUntil) {
                throw new PostingException('date_locked', 'Zápis #' . $entryId . ' má datum ' . $entryDate . ' v zamčeném období (zámek k ' . $lockedUntil . ').');
            }

            $existing = [];
            foreach ($this->journal->linesForEntry($entryId, $supplierId, true) as $line) {
                $existing[(int) $line['id']] = $line;
            }
            $removedCents = 0;
            foreach ($removeLineIds as $lineId) {
                $line = $existing[(int) $lineId] ?? null;
                if ($line === null) {
                    throw new PostingException('entry_not_found', 'Řádek #' . (int) $lineId . ' do zápisu #' . $entryId . ' nepatří.', 404);
                }
                $removedCents += JournalLineAmount::signedCents($line) * ($line['side'] === 'debit' ? 1 : -1);
            }

            $codeMap = $this->accounts->codeToIdMap($supplierId, $entryDate, true);
            $resolved = $addLines === [] ? [] : $this->resolveLines($supplierId, $addLines, $codeMap, $sourceType, $entryDate, true);
            if ($resolved !== []) {
                $resolved = $this->stampProjectDimension($supplierId, $sourceType, $sourceId, $resolved);
                $resolved = $this->dimensionStamper()->stamp(
                    $supplierId,
                    $sourceType,
                    $sourceId,
                    $resolved,
                    $this->itemAccountIds($supplierId, $sourceType, $sourceId, $codeMap, $entryDate, true),
                    $entryDate,
                    // Vyměněný řádek převzatého dokladu nese dál hodnoty, které doklad neukazuje.
                    [$entryId],
                    itemAmounts: $this->dimensionItemAmounts($supplierId, $sourceType, $sourceId),
                    carryLines: array_map('intval', $removeLineIds),
                );
                $resolved = self::withoutStampHints($resolved);
                // Pravidla dimenzí podle účtu stejně jako postDocument: vynucená dimenze
                // (`error`) na 321/314 výměnu odmítne, `warning` se vrátí přes dimensionWarnings().
                $this->dimensionWarnings = $this->dimensionStamper()->rules()->check($supplierId, $sourceType, $resolved, $entryDate);
            }
            $addedCents = 0;
            foreach ($resolved as $line) {
                $addedCents += JournalLineAmount::signedCents($line)
                    * ($line['side'] === 'debit' ? 1 : -1);
            }
            if ($addedCents !== $removedCents) {
                throw new PostingException('unbalanced_entry', 'Výměna řádků zápisu #' . $entryId . ' by porušila podvojnost.');
            }

            [$removeIds, $writeLines, $pairHeader, $renumber] = $this->pairReplacement(
                $supplierId, $entryId, $entryDate, $existing, array_map('intval', $removeLineIds), $resolved,
            );
            $this->journal->replaceSomeLines($entryId, $supplierId, $expectedRowVersion, $removeIds, $writeLines, $pairHeader, $renumber);
            $this->activity->log(
                'accounting.posted',
                $meta['user_id'] ?? null,
                'journal_entry',
                $entryId,
                [
                    'source_type' => $sourceType,
                    'source_id'   => $sourceId,
                    'reposted'    => true,
                    'partial'     => true,
                    'removed'     => array_values(array_intersect_key($existing, array_flip(array_map('intval', $removeLineIds)))),
                    'added'       => array_map(static fn (array $line): array => array_diff_key($line, ['dimension_carry_lines' => 1]), $resolved),
                ],
                $meta['ip'] ?? null,
                $meta['user_agent'] ?? null,
                $supplierId,
            );
            if ($ownTx) {
                $pdo->commit();
            }
            return $entryId;
        } catch (\Throwable $e) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $e) && $ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Výměna části řádků v zápisu po dvojicích: odebírá se vždy CELÁ dvojice (partner
     * odebraného řádku se vrací jako nový řádek), nové řádky se rozloží na dvojice
     * ({@see JournalPairer}) a jejich čísla obsadí uvolněná čísla dvojic, aby zápis držel
     * čísla 1..n. Dvojice s číslem nad n se přečíslují dolů (ne ta, na kterou odkazuje
     * storno dvojice). Zápis bez dvojic zůstává složený se svým posouzením. Složená forma:
     * řádky beze změny.
     *
     * @param array<int,array<string,mixed>> $existing živé řádky zápisu podle id
     * @param list<int> $removeIds
     * @param list<array<string,mixed>> $resolved nové řádky
     * @return array{0:list<int>, 1:list<array<string,mixed>>, 2:array<string,mixed>, 3:array<int,int>}
     *         odebrané řádky, zapisované řádky, hlavička posouzení, přečíslování zachovaných dvojic
     */
    private function pairReplacement(int $supplierId, int $entryId, string $entryDate, array $existing, array $removeIds, array $resolved): array
    {
        $paired = false;
        foreach ($existing as $line) {
            if (isset($line['pair_no'])) {
                $paired = true;
                break;
            }
        }
        $single = $this->entryForms()->formAt($supplierId, $entryDate, true)->isSingle();
        if (!$paired) {
            foreach ($resolved as $i => $line) {
                if (isset($line['pair_no'])) {
                    throw new PostingException(JournalPairInvariant::COMPOSITE_FORM, JournalPairInvariant::message(JournalPairInvariant::COMPOSITE_FORM));
                }
                unset($resolved[$i]['pair_group'], $resolved[$i]['pair_role']);
            }
            if (!$single) {
                return [$removeIds, $resolved, [], []];
            }
            $stmt = $this->db->pdo()->prepare('SELECT status, reason FROM journal_entry_pair_status WHERE supplier_id = ? AND entry_id = ?');
            $stmt->execute([$supplierId, $entryId]);
            $status = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $header = in_array($status['status'] ?? null, JournalPairInvariant::UNPAIRED_STATUSES, true)
                ? ['pair_status' => $status['status'], 'pair_status_reason' => $status['reason']]
                : ['pair_status' => 'composite_mn', 'pair_status_reason' => 'partial_replace'];
            return [$removeIds, JournalPairer::stripPairKeys($resolved), $header, []];
        }

        $remove = array_fill_keys($removeIds, true);
        $removedPairs = [];
        foreach ($removeIds as $lineId) {
            $removedPairs[(int) ($existing[$lineId]['pair_no'] ?? 0)] = true;
        }
        $partners = [];
        foreach ($existing as $lineId => $line) {
            if (!isset($remove[$lineId]) && isset($line['pair_no'], $removedPairs[(int) $line['pair_no']])) {
                $partners[] = $line;
                $remove[$lineId] = true;
            }
        }
        $carried = array_map(static function (array $line): array {
            unset($line['id'], $line['entry_id'], $line['supplier_id'], $line['line_no'], $line['pair_no']);
            return $line;
        }, $partners === [] ? [] : $this->currentDimensionLines($supplierId, $partners));
        try {
            $result = JournalPairer::pair([...$resolved, ...$carried]);
        } catch (JournalPairException $e) {
            throw new PostingException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->context);
        }
        if ($result['status'] !== JournalPairer::STATUS_PAIRED) {
            throw new PostingException(
                'pairing_required',
                'Vyměněné řádky zápisu #' . $entryId . ' nejde rozložit na dvojice.',
                422,
                ['reason' => $result['reason'] ?? null],
            );
        }
        if ($single) {
            $result['lines'] = JournalPairer::shareAnalytics($result['lines']);
        }

        $retained = [];
        foreach ($existing as $lineId => $line) {
            if (!isset($remove[$lineId]) && isset($line['pair_no'])) {
                $retained[(int) $line['pair_no']] = true;
            }
        }
        $preset = [];
        foreach ($resolved as $line) {
            $pairNo = JournalPairInvariant::pairNoOf($line);
            if ($pairNo !== null) {
                if (isset($retained[$pairNo])) {
                    throw new PostingException(JournalPairInvariant::NUMBERING, JournalPairInvariant::message(JournalPairInvariant::NUMBERING));
                }
                $preset[$pairNo] = true;
            }
        }
        $generated = [];
        foreach ($result['lines'] as $line) {
            if (!isset($preset[(int) $line['pair_no']])) {
                $generated[(int) $line['pair_no']] = true;
            }
        }
        $n = count($retained) + count($preset) + count($generated);
        $occupied = $retained + $preset;
        $free = array_values(array_diff(range(1, max(1, $n)), array_keys($occupied)));
        $overflow = array_values(array_filter(array_keys($occupied), static fn (int $no): bool => $no > $n));
        sort($overflow);
        $map = [];
        foreach (array_keys($generated) as $i => $no) {
            $map[$no] = $free[$i];
        }
        $renumber = [];
        $newPreset = [];
        foreach ($overflow as $i => $no) {
            $target = $free[count($generated) + $i];
            if (isset($preset[$no])) {
                $newPreset[$no] = $target;
            } else {
                $renumber[$no] = $target;
            }
        }
        if ($renumber !== [] && array_intersect(array_keys($renumber), $this->journal->reversedPairNos($supplierId, $entryId)) !== []) {
            throw new PostingException('pair_renumber_blocked', 'Zápis #' . $entryId . ' má stornovanou dvojici, kterou by výměna musela přečíslovat.', 409);
        }
        $lines = array_map(static function (array $line) use ($map, $newPreset): array {
            $no = (int) $line['pair_no'];
            $line['pair_no'] = $map[$no] ?? $newPreset[$no] ?? $no;
            return $line;
        }, $result['lines']);

        return [array_keys($remove), $lines, $single ? [] : ['pairs_inherited' => true], $renumber];
    }

    /**
     * Vytvoří zrcadlový (storno) zápis k existujícímu — prohodí strany řádků,
     * zaúčtuje do otevřeného období data storna a naváže original.reversed_by.
     * Neměnnost po uzávěrce (§35): původní zápis se nemaže, opravuje se protizápisem.
     *
     * @param array{entry_date?:string, description?:?string, posted_by?:?int, user_id?:?int, ip?:?string, user_agent?:?string} $meta
     * @return int id storno zápisu
     *
     * @throws PostingException zápis neexistuje / už stornován / období storna není otevřené
     */
    public function reverse(int $supplierId, int $entryId, array $meta = []): int
    {
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): int => $this->reverseOnce($supplierId, $entryId, $meta),
        );
    }

    public function reverseAcquisitionEvent(int $supplierId, int $entryId, int $eventId, array $meta): int
    {
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): int => $this->reverseOnce($supplierId, $entryId, $meta, acquisitionEventId: $eventId),
        );
    }

    public function reverseStockReturnMatch(int $supplierId, int $entryId, int $matchId, array $meta): int
    {
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): int => $this->reverseOnce($supplierId, $entryId, $meta, stockReturnMatchId: $matchId),
        );
    }

    public function reverseStockTaxVat(int $supplierId, int $entryId, int $assessmentId, array $meta): int
    {
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): int => $this->reverseOnce($supplierId, $entryId, $meta, stockTaxVatAssessmentId: $assessmentId),
        );
    }

    /**
     * Zápis, který vrací jen průvodce uzávěrkou (vrácení kroku), ne ruční storno: každý
     * zápis uzávěrky (`closing`, i skladové sloty) a otevření účtů založené aplikací
     * (`opening` se source_id = otevírané období, krok Otevření nového roku). Převzaté
     * otevírací zápisy z migrace (`opening` bez source_id) jdou stornovat ručně, jinak by
     * chybně převzatý počáteční stav nešlo opravit.
     *
     * @param array<string,mixed> $entry řádek journal_entries (source_type, source_id)
     */
    public static function isWizardOnlyReversal(array $entry): bool
    {
        $source = (string) ($entry['source_type'] ?? '');
        return $source === 'closing' || ($source === 'opening' && ($entry['source_id'] ?? null) !== null);
    }

    /**
     * Ruční storno z účetního deníku (API i rozhraní). Odmítne zápisy podle
     * {@see isWizardOnlyReversal()}: storno uzávěrky nese týž zdroj bez source_id, takže by
     * se tvářilo jako uzavření knih a zmrazilo dimenze období. Tyto zápisy vrací průvodce
     * uzávěrkou.
     *
     * @param array{entry_date?:string, description?:?string, posted_by?:?int, user_id?:?int, ip?:?string, user_agent?:?string} $meta
     * @throws PostingException `closing_reversal_forbidden` (409), jinak jako {@see reverse()}
     */
    public function reverseManual(int $supplierId, int $entryId, array $meta = []): int
    {
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): int => $this->reverseOnce($supplierId, $entryId, $meta, null, null, true),
        );
    }

    /**
     * Storno celého předpisu dokladu. Bez entry_date se každý člen ruší ke svému
     * původnímu datu; úhrady ani informativní vazby se do skupiny nenačítají.
     * @return array<int,int> id původního zápisu => id protizápisu
     */
    public function reverseDocument(int $supplierId, string $docType, int $docId, array $meta = []): array
    {
        return TransactionFailure::retrying($this->db->pdo(), fn (): array =>
            (new DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $docType, $docId, $meta): array {
                (new DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
                $entries = (new DocumentPostingGroup($this->db))->active($supplierId, $docType, $docId, true);
                $result = [];
                foreach ($entries as $entry) {
                    $result[(int) $entry['id']] = $this->reverseOnce($supplierId, (int) $entry['id'], $meta);
                }
                return $result;
            }),
        );
    }

    /**
     * Storno vybraných dvojic jednoduchého zápisu opravným zápisem (kritérium f). Datum,
     * období a zámky přesně jako {@see reverse()}; originál zůstává jako celek nestornovaný
     * a vazby jdou do `journal_pair_reversals`. S `$replacement` (jen pro jednu dvojici)
     * nese opravný zápis i novou dvojici přeúčtování se stejnou částkou.
     * Pravidla, kdy je storno dvojice dovolené (doklady, mzdy), drží volající
     * ({@see Pair\JournalPairCorrectionService}).
     *
     * @param list<int> $pairNos
     * @param array{entry_date?:string, description?:?string, posted_by?:?int, user_id?:?int, ip?:?string, user_agent?:?string} $meta
     * @param array{debit_account_code:string, credit_account_code:string, line_text?:?string}|null $replacement
     * @return int id opravného zápisu
     */
    public function reversePairs(int $supplierId, int $entryId, array $pairNos, array $meta = [], ?array $replacement = null): int
    {
        $pairNos = array_values(array_unique(array_map('intval', $pairNos)));
        if ($pairNos === [] || ($replacement !== null && count($pairNos) !== 1)) {
            throw new PostingException('validation_failed', 'Vyberte dvojice ke stornu (přeúčtovat jde jen jedna dvojice).');
        }
        return TransactionFailure::retrying(
            $this->db->pdo(),
            fn (): int => $this->reverseOnce($supplierId, $entryId, $meta, $pairNos, $replacement),
        );
    }

    /**
     * @param array{entry_date?:string, description?:?string, posted_by?:?int, user_id?:?int, ip?:?string, user_agent?:?string} $meta
     * @param list<int>|null $pairNos null = storno celého zápisu
     * @param array{debit_account_code:string, credit_account_code:string, line_text?:?string}|null $replacement
     */
    private function reverseOnce(
        int $supplierId, int $entryId, array $meta, ?array $pairNos = null, ?array $replacement = null, bool $manual = false,
        ?int $acquisitionEventId = null, ?int $stockReturnMatchId = null, ?int $stockTaxVatAssessmentId = null,
    ): int
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
        (new SystemDimensionWritePolicy($this->db))->lockContext($supplierId);
            (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->lockClaims($supplierId);
        (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->assertEntriesMutable($supplierId, [$entryId]);
        $lockedUntil = $this->lockedUntilForUpdate($supplierId);
        $periodForDate = function (string $date) use ($supplierId, $meta): ?array {
            $period = $this->periods->findForDateForUpdate($supplierId, $date);
            if ($period === null) {
                $this->provisioner()->ensureOpenPeriodForDate(
                    $supplierId,
                    $date,
                    AccountingPeriodProvisioner::REASON_POSTING,
                    isset($meta['user_id']) ? (int) $meta['user_id'] : null,
                );
                $period = $this->periods->findForDateForUpdate($supplierId, $date);
            }
            return $period;
        };
        (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->assertPostingEntriesMutable($supplierId, [$entryId]);
        $original = $this->journal->findForUpdate($entryId, $supplierId);
        if ($original === null) {
            throw new PostingException('entry_not_found', 'Účetní zápis #' . $entryId . ' neexistuje.', 404);
        }
        $this->guardStockPosting($supplierId, $original, $acquisitionEventId, $stockReturnMatchId, $stockTaxVatAssessmentId);
        if ($manual && self::isWizardOnlyReversal($original)) {
            throw new PostingException(
                'closing_reversal_forbidden',
                'Zápis uzávěrky nebo otevření účtů založený průvodcem uzávěrkou nejde stornovat ručně. Vraťte příslušný krok v průvodci (Uzávěrka, Vzít krok zpět).',
                409,
            );
        }
        if (($original['source_type'] ?? null) === 'payroll') {
            throw new PostingException(
                'payroll_reversal_forbidden',
                'Mzdový předpis se opravuje výhradně novou mzdovou revizí a rozdílovým zápisem.',
            );
        }
        if ($original['reversed_by'] !== null) {
            throw new PostingException('already_reversed', 'Zápis #' . $entryId . ' už byl stornován.');
        }
        // Storno má smysl jen pro ZAÚČTOVANÝ zápis; koncept (posted_at NULL) se
        // opraví/smaže rovnou, ne protizápisem (audit C-5).
        if (($original['posted_at'] ?? null) === null) {
            throw new PostingException('entry_not_posted', 'Zápis #' . $entryId . ' je koncept — storno se dělá jen u zaúčtovaného zápisu.');
        }
        /** @var list<array<string,mixed>> $origLines */
        $origLines = $original['lines'] ?? [];
        if ($origLines === []) {
            throw new PostingException('empty_entry', 'Zápis #' . $entryId . ' nemá řádky ke stornu.');
        }

        // B8: storno MUSÍ být možné i pro zamčený doklad, ale protizápis (mirror) se má
        // zaúčtovat do OTEVŘENÉHO (nezamčeného) data. Když volající datum storna nezadá
        // a původní datum je zamčené, posuneme protizápis na dnešek; explicitně zadané
        // zamčené datum odmítneme (date_locked). Zavřené/uzavírané období (§35) je tvrdší
        // zámek a řeší se kontrolou stavu období níž — proto se date-lock posuzuje jen
        // když je období otevřené.
        $explicitDate = (isset($meta['entry_date']) && (string) $meta['entry_date'] !== '')
            ? (string) $meta['entry_date'] : null;
        $reversalDate = $explicitDate ?? (string) $original['entry_date'];
        // R7 (Epic F4): storno dohadu/čas. rozlišení z uzávěrkového průvodce ve stavu 'closing'.
        $allowedStatuses = !empty($meta['allow_closing_period']) ? ['open', 'closing'] : ['open'];

        $period = $periodForDate($reversalDate);
        if ($period === null) {
            throw $this->noPeriodException($supplierId, $reversalDate, 'Pro datum storna ' . $reversalDate . ' neexistuje účetní období.');
        }
        $periodOpen = in_array($period['status'], $allowedStatuses, true);

        // Storno závěrkového zápisu smí do zamčeného data ze stejného důvodu jako zápis sám.
        if ($periodOpen && $lockedUntil !== null && $reversalDate <= $lockedUntil && empty($meta['allow_closing_period'])) {
            if ($explicitDate !== null) {
                throw new PostingException(
                    'date_locked',
                    'Datum storna ' . $reversalDate . ' je uzamčené k ' . $lockedUntil
                        . ' — storno musí být datované do otevřeného (nezamčeného) data.',
                );
            }
            $today = date('Y-m-d');
            if ($today <= $lockedUntil) {
                throw new PostingException(
                    'date_locked',
                    'Zámek období k ' . $lockedUntil . ' zasahuje i aktuální datum — storno nelze '
                        . 'zaúčtovat do otevřeného data. Posuň zámek zpět v nastavení účetnictví (smí správce nebo role s právem posunout zámek).',
                );
            }
            $reversalDate = $today;
            $period = $periodForDate($reversalDate);
            if ($period === null) {
                // Auto-posun protizápisu na dnešek, ale pro dnešní datum není založené
                // účetní období a ani ho nelze automaticky otevřít (řada dnešek přeskakuje
                // nebo firma nemá jediné období).
                throw $this->noPeriodException(
                    $supplierId,
                    $reversalDate,
                    'Storno zamčeného zápisu se má zaúčtovat k dnešku (' . $reversalDate
                        . '), ale pro toto datum neexistuje otevřené účetní období — '
                        . 'založ účetní období pro aktuální rok v Účetnictví → Uzávěrka, nebo zadej '
                        . 'datum storna do otevřeného (nezamčeného) období ručně.',
                );
            }
            $periodOpen = in_array($period['status'], $allowedStatuses, true);
        }

        if (!$periodOpen) {
            throw new PostingException('period_not_open', 'Období storna je "' . $period['status'] . '" — storno nelze zaúčtovat.');
        }

        // Eurová úhrada ostatní položky (banka i zápočet interním dokladem nebo přiřazeným
        // zápisem) se ruší jen celým zápisem a ne zpětně pod pozdější úhradou či přeceněním.
        if (in_array($original['source_type'], ['bank', 'manual'], true)) {
            $fx = $pdo->prepare('SELECT other_item_id, payment_on FROM other_item_allocations
                WHERE supplier_id = ? AND fx_entry_id = ? AND reversed_on IS NULL');
            $fx->execute([$supplierId, $entryId]);
            // Jeden zápis může hradit víc eurových položek; storno musí sedět na každou z nich.
            foreach ($fx->fetchAll(\PDO::FETCH_ASSOC) as $allocation) {
                if ($pairNos !== null || $reversalDate < $allocation['payment_on']) {
                    throw new PostingException('foreign_item_payment_reversal',
                        'Eurovou úhradu lze stornovat jen celým protizápisem v den platby nebo později.', 409);
                }
                try {
                    (new OtherItemForeignBalance($this->db))->assertNotBackdated(
                        $supplierId, (int) $allocation['other_item_id'], $reversalDate);
                } catch (OtherItemException $e) {
                    throw new PostingException($e->errorCode, $e->getMessage(), $e->httpStatus);
                }
            }
        }
        if ($pairNos !== null && $original['source_type'] === 'other_item'
            && array_any($origLines, static fn (array $line): bool => ($line['currency_code'] ?? null) === 'EUR')) {
            throw new PostingException('foreign_item_posting_reversal',
                'Předpis v EUR lze stornovat jen celý z detailu ostatní položky.', 409);
        }
        if ($pairNos === null && in_array($original['source_type'], ['other_item', 'manual', 'opening'], true)
            && array_any($origLines, static fn (array $line): bool => ($line['currency_code'] ?? null) === 'EUR')) {
            $this->assertOtherItemEuroOriginReversible($supplierId, $entryId, $original);
        }

        // Běžný protizápis obrací stranu. Červené storno už nese záporný obrat,
        // proto se ruší kladným řádkem na stejné straně.
        // Dimenze se přenáší ze stejného důvodu jako zakázka — storno musí odečíst
        // tam, kam původní řádek přičetl.
        // Zakázka se do storna MUSÍ přenést, jinak by protizápis náklad akce odečetl
        // z „bez zakázky" a v marži by původní řádek zůstal navždy. Zrcadlo skládá
        // jediné místo JournalLineAmount::mirrorLines() (storno celého zápisu i dvojic).
        // Dvojice, které už stornovalo nebo přeúčtovalo storno dvojice, se nezrcadlí znovu.
        $reversedPairs = array_flip($this->journal->reversedPairNos($supplierId, $entryId));
        if ($pairNos !== null) {
            $wanted = array_flip($pairNos);
            $origLines = array_values(array_filter(
                $origLines,
                static fn (array $line): bool => isset($line['pair_no'], $wanted[(int) $line['pair_no']]),
            ));
            if (count($origLines) !== 2 * count($pairNos)) {
                throw new PostingException('pair_not_found', 'Zápis #' . $entryId . ' nemá všechny vybrané dvojice.', 404);
            }
            foreach ($pairNos as $pairNo) {
                if (isset($reversedPairs[$pairNo])) {
                    throw new PostingException('pair_already_reversed', 'Dvojice #' . $pairNo . ' už byla stornována nebo přeúčtována.', 409);
                }
            }
            // Storno dvojic jen opravným zápisem: rozpad na doklad (fakturu, zápočet ostatní
            // položky) by vyrovnání dál počítal, ač hlavní kniha řádek zrušila. Storno celého
            // zápisu rozpad smí, saldokonto ho po datu storna nepočítá.
            (new JournalSettlementUseGuard($this->db))->assertLinesUnallocated($supplierId, $entryId, $origLines);
        } elseif ($reversedPairs !== []) {
            $origLines = array_values(array_filter(
                $origLines,
                static fn (array $line): bool => !isset($line['pair_no']) || !isset($reversedPairs[(int) $line['pair_no']]),
            ));
            if ($origLines === []) {
                throw new PostingException('empty_entry', 'Všechny dvojice zápisu #' . $entryId . ' už jsou stornované.');
            }
        }
        $assignments = new DimensionAssignmentRepository($this->db);
        $origLineIds = array_map(static fn (array $l): int => (int) ($l['id'] ?? 0), $origLines);
        $mirror = JournalLineAmount::mirrorLines(
            $origLines,
            $assignments->lineDimensions($supplierId, $origLineIds, true),
            $assignments->lineSplits($supplierId, $origLineIds, true),
            $assignments->lineOrigins($supplierId, $origLineIds, true),
            $assignments->lineSplitOrigins($supplierId, $origLineIds, true),
        );

        $header = [
            'supplier_id'   => $supplierId,
            'period_id'     => (int) $period['id'],
            'entry_date'    => $reversalDate,
            'document_date' => $original['document_date'] ?? null,
            'document_no'   => $original['document_no'] !== null
                ? mb_substr('STORNO ' . $original['document_no'], 0, 50)
                : null,
            'description'   => $meta['description'] ?? ('Storno účetního zápisu #' . $entryId),
            'source_type'   => (string) $original['source_type'],
            // source_id ZÁMĚRNĚ NULL — storno není zdrojový doklad, jinak by findBySource
            // idempotence našla storno místo originálu. Vazba je přes reversed_by.
            'source_id'     => null,
            'posted_at'     => date('Y-m-d H:i:s'),
            'posted_by'     => $meta['posted_by'] ?? null,
        ];

            if ($pairNos !== null) {
                $replacementLines = [];
                if ($replacement !== null) {
                    $amount = $origLines[0]['amount'];
                    $codeMap = $this->accounts->codeToIdMap($supplierId, $reversalDate, true);
                    $replacementLines = $this->resolveLines($supplierId, [
                        ['account_code' => (string) $replacement['debit_account_code'], 'side' => 'debit', 'amount' => $amount,
                            'line_text' => $replacement['line_text'] ?? null],
                        ['account_code' => (string) $replacement['credit_account_code'], 'side' => 'credit', 'amount' => $amount,
                            'line_text' => $replacement['line_text'] ?? null],
                    ], $codeMap, (string) $original['source_type'], $reversalDate, true);
                    if ((int) $replacementLines[0]['account_id'] === (int) $replacementLines[1]['account_id']) {
                        throw new PostingException(JournalPairInvariant::SAME_ACCOUNT, JournalPairInvariant::message(JournalPairInvariant::SAME_ACCOUNT));
                    }
                }
                $header['description'] = $meta['description'] ?? ('Storno dvojic účetního zápisu #' . $entryId);
                $reversalId = $this->journal->insertPairReversal(
                    $header, $mirror, $entryId, $pairNos, $replacementLines,
                    isset($meta['user_id']) ? (int) $meta['user_id'] : null,
                );
                $this->activity->log(
                    'accounting.reversed',
                    $meta['user_id'] ?? null,
                    'journal_entry',
                    $reversalId,
                    ['original_entry_id' => $entryId, 'reversal_entry_id' => $reversalId, 'pair_nos' => $pairNos,
                        'replacement' => $replacement, 'lines' => $mirror],
                    $meta['ip'] ?? null,
                    $meta['user_agent'] ?? null,
                    $supplierId,
                );
                if ($ownTx) {
                    $pdo->commit();
                }
                return $reversalId;
            }
            $reversalId = $this->journal->insertReversal($header, $mirror, $entryId);
            if ($reversedPairs !== []) {
                $this->reverseReplacementPairs($supplierId, $entryId, ['entry_date' => $reversalDate] + $meta);
            }
            if (in_array((string) $original['source_type'], ['bank', 'cash'], true)
                && $original['source_id'] !== null) {
                $column = $original['source_type'] === 'bank' ? 'bank_transaction_id' : 'cash_document_id';
                $released = $pdo->prepare(
                    "UPDATE other_item_allocations SET reversed_on = ?
                      WHERE supplier_id = ? AND {$column} = ? AND reversed_on IS NULL"
                );
                $released->execute([$reversalDate, $supplierId, (int) $original['source_id']]);
                if ($released->rowCount() > 0) {
                    InvoiceOtherItemPayments::syncForItems($pdo, $supplierId,
                        InvoiceOtherItemPayments::itemsOfPayment($pdo, $supplierId, $column, (int) $original['source_id']));
                }
            }
            // Vyrovnání ostatní položky zápisem (zápočet, migrace 2351): storno zápisu stornuje
            // i úhradu položky ke dni storna, stejně jako u banky a pokladny. Rozpad řádku
            // zůstává, saldokonto k dřívějšímu dni vyrovnání dál počítá.
            $offsetItems = $pdo->prepare(
                "SELECT DISTINCT a.other_item_id FROM journal_settlement_allocations ja
                   JOIN other_item_allocations a ON a.journal_allocation_id = ja.id AND a.supplier_id = ja.supplier_id
                  WHERE ja.supplier_id = ? AND ja.entry_id = ? AND ja.doc_type = 'other_item' AND a.reversed_on IS NULL"
            );
            $offsetItems->execute([$supplierId, $entryId]);
            $offsetItemIds = array_map('intval', $offsetItems->fetchAll(\PDO::FETCH_COLUMN));
            if ($offsetItemIds !== []) {
                $pdo->prepare(
                    "UPDATE other_item_allocations a
                       JOIN journal_settlement_allocations ja ON ja.id = a.journal_allocation_id AND ja.supplier_id = a.supplier_id
                        SET a.reversed_on = ?
                      WHERE ja.supplier_id = ? AND ja.entry_id = ? AND ja.doc_type = 'other_item' AND a.reversed_on IS NULL"
                )->execute([$reversalDate, $supplierId, $entryId]);
                InvoiceOtherItemPayments::syncForItems($pdo, $supplierId, $offsetItemIds);
            }

            $this->activity->log(
                'accounting.reversed',
                $meta['user_id'] ?? null,
                'journal_entry',
                $reversalId,
                ['original_entry_id' => $entryId, 'reversal_entry_id' => $reversalId, 'lines' => $mirror],
                $meta['ip'] ?? null,
                $meta['user_agent'] ?? null,
                $supplierId,
            );

            if ($ownTx) {
                $pdo->commit();
            }
            return $reversalId;
        } catch (\Throwable $e) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $e) && $ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function guardStockPosting(int $supplierId, array $entry, ?int $acquisitionEventId = null, ?int $stockReturnMatchId = null, ?int $stockTaxVatAssessmentId = null): void
    {
        StockAcquisitionCaseGuard::posting($this->db->pdo(), $supplierId, $entry, $acquisitionEventId);
        if ($entry['source_type'] === StockReturnMatchingService::SOURCE || $stockReturnMatchId !== null) {
            if ($stockReturnMatchId === null || $entry['source_type'] !== StockReturnMatchingService::SOURCE
                || (int) $entry['source_id'] !== $stockReturnMatchId) {
                throw new PostingException('stock_return_match_managed', 'Zápis opravte ve vypořádání vratky dodavateli.', 409);
            }
            StockReturnMatchGuard::journal($this->db->pdo(), $supplierId, (int) $entry['id'], $stockReturnMatchId);
        }
        if ($stockTaxVatAssessmentId !== null && ($entry['source_type'] !== StockTaxVat::SOURCE_TYPE
            || (int) $entry['source_id'] !== $stockTaxVatAssessmentId)) {
            throw new PostingException('stock_posting_managed', 'Zápis vyrovnání odpočtu nepatří k tomuto posouzení zásob.', 409);
        }
        if ($entry['source_type'] === 'stock_tax' || ($entry['source_type'] === StockTaxVat::SOURCE_TYPE
            && $stockTaxVatAssessmentId === null)) {
            throw new PostingException('stock_posting_managed', 'Pohyb zásob a jeho ocenění opravte ve skladu.', 409);
        }
        if (\MyInvoice\Service\Stock\Tax\StockTaxGuard::compensationInUse($this->db, $supplierId, (int) $entry['id'])) {
            throw new PostingException('stock_tax_compensation_in_use', 'Před změnou zápisu zrušte schválenou náhradu zásob nebo související posouzení.', 409);
        }
    }

    /**
     * Storno celého zápisu po přeúčtování dvojice opravným zápisem: originál zrcadlí jen
     * dvojice, které nikdo nestornoval, ale nová dvojice přeúčtování žije v opravném
     * zápisu. Aby storno zrušilo CELÝ doklad (všechny dvojice), stornuje se i ona, a pokud
     * byla sama přeúčtovaná dál, pak její poslední náhrada. Čisté storno dvojice (bez
     * náhrady) už je zrušené a nic dalšího nepotřebuje. Složený zápis sem nevstoupí.
     *
     * @param array<string,mixed> $meta
     */
    private function assertOtherItemEuroOriginReversible(int $supplierId, int $entryId, array $entry): void
    {
        $native = $entry['source_type'] === 'other_item';
        $origin = $native ? 'oi.id = ?' : "EXISTS (SELECT 1 FROM journal_settlement_allocations oa
            WHERE oa.supplier_id = oi.supplier_id AND oa.doc_type = 'other_item'
              AND oa.doc_id = oi.id AND oa.kind = 'origin' AND oa.released_on IS NULL AND oa.entry_id = ?)";
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM other_items oi
            WHERE oi.supplier_id = ? AND oi.currency = 'EUR' AND oi.deleted_at IS NULL AND {$origin}
              AND (EXISTS (SELECT 1 FROM other_item_allocations a WHERE a.supplier_id = oi.supplier_id
                            AND a.other_item_id = oi.id AND a.fx_entry_id IS NOT NULL AND a.reversed_on IS NULL)
                OR EXISTS (SELECT 1 FROM other_item_fx_revaluations f
                            JOIN journal_entries fe ON fe.supplier_id = f.supplier_id AND fe.id = f.journal_entry_id
                           WHERE f.supplier_id = oi.supplier_id AND f.other_item_id = oi.id
                             AND fe.posted_at IS NOT NULL AND fe.reversed_by IS NULL))
            LIMIT 1");
        $stmt->execute([$supplierId, $native ? (int) $entry['source_id'] : $entryId]);
        if ($stmt->fetchColumn() !== false) {
            throw new PostingException('foreign_item_origin_used',
                'Předpis v EUR má účinnou úhradu nebo přecenění. Nejprve stornujte úhradu nebo vraťte přecenění v uzávěrce.', 409);
        }
    }

    private function reverseReplacementPairs(int $supplierId, int $entryId, array $meta): void
    {
        $links = $this->db->pdo()->prepare(
            'SELECT r.reversal_entry_id, r.replacement_pair_no
               FROM journal_pair_reversals r
               JOIN journal_entries e ON e.supplier_id = r.supplier_id AND e.id = r.reversal_entry_id
              WHERE r.supplier_id = ? AND r.entry_id = ? AND r.replacement_pair_no IS NOT NULL
                AND e.reversed_by IS NULL
              ORDER BY r.pair_no'
        );
        $links->execute([$supplierId, $entryId]);
        foreach ($links->fetchAll(PDO::FETCH_ASSOC) as $link) {
            $this->reverseLivePair($supplierId, (int) $link['reversal_entry_id'], (int) $link['replacement_pair_no'], $meta);
        }
    }

    /** @param array<string,mixed> $meta */
    private function reverseLivePair(int $supplierId, int $entryId, int $pairNo, array $meta): void
    {
        $next = $this->db->pdo()->prepare(
            'SELECT r.reversal_entry_id, r.replacement_pair_no
               FROM journal_pair_reversals r
               JOIN journal_entries e ON e.supplier_id = r.supplier_id AND e.id = r.reversal_entry_id
              WHERE r.supplier_id = ? AND r.entry_id = ? AND r.pair_no = ? AND e.reversed_by IS NULL'
        );
        $next->execute([$supplierId, $entryId, $pairNo]);
        $link = $next->fetch(PDO::FETCH_ASSOC);
        if ($link === false) {
            try {
                $this->reverseOnce($supplierId, $entryId, $meta, [$pairNo]);
            } catch (PostingException $e) {
                // Rozpad leží na opravném zápisu přeúčtované dvojice, ne na stornovaném zápisu:
                // hláška musí říct, kde je a kde ho zrušit, jinak ho uživatel hledá v původním.
                if ($e->errorCode !== JournalSettlementUseGuard::CODE) throw $e;
                throw new PostingException(JournalSettlementUseGuard::CODE,
                    'Zápis nejde stornovat celý: přeúčtovaná dvojice leží v opravném zápisu #' . $entryId
                        . ' (dvojice ' . $pairNo . ') a její řádek je rozepsaný na doklad saldokonta. ' . $e->getMessage(),
                    409, ['correction_entry_id' => $entryId, 'pair_no' => $pairNo]);
            }
            return;
        }
        if ($link['replacement_pair_no'] !== null) {
            $this->reverseLivePair($supplierId, (int) $link['reversal_entry_id'], (int) $link['replacement_pair_no'], $meta);
        }
    }

    private function assertPayrollPostingContext(
        int $supplierId,
        ?int $revisionId,
    ): void {
        if ($revisionId === null || $revisionId <= 0) {
            throw new PostingException(
                'payroll_posting_context_required',
                'Mzdový předpis vyžaduje připravenou dávku schválené revize.',
            );
        }
        $statement = $this->db->pdo()->prepare(
            'SELECT batch.status, batch.journal_entry_id
               FROM payroll_posting_batches batch
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = batch.supplier_id
                AND revision.id = batch.revision_id
                AND revision.run_id = batch.run_id
               JOIN payroll_runs run
                 ON run.supplier_id = revision.supplier_id
                AND run.id = revision.run_id
              WHERE batch.supplier_id = ?
                AND batch.revision_id = ?
                AND revision.status = "approved"
                AND run.current_revision_no = revision.revision_no
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $revisionId]);
        $context = $statement->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($context)) {
            throw new PostingException(
                'payroll_posting_context_required',
                'Mzdový předpis vyžaduje připravenou dávku schválené revize.',
            );
        }
        $status = $context['status'] ?? null;
        $journalEntryId = $context['journal_entry_id'] ?? null;
        if ($status !== 'prepared'
            && !($status === 'posted' && $journalEntryId !== null)
        ) {
            throw new PostingException(
                'payroll_posting_context_required',
                'Mzdový předpis vyžaduje připravenou dávku schválené revize.',
            );
        }
    }

    private function currentDimensionLines(int $supplierId, array $lines): array
    {
        $assignments = new DimensionAssignmentRepository($this->db);
        $lineIds = array_column($lines, 'id');
        $dimensions = $assignments->lineDimensions($supplierId, $lineIds, true);
        $splits = $assignments->lineSplits($supplierId, $lineIds, true);
        foreach ($lines as $i => $line) {
            $lineId = (int) $line['id'];
            $lines[$i]['dimensions'] = $dimensions[$lineId] ?? [];
            $lines[$i]['dimension_splits'] = $splits[$lineId] ?? [];
        }
        return $lines;
    }

    /**
     * Idempotentní přepis existujícího zápisu (re-post téhož dokladu). Před přepisem
     * vynucuje dvě neměnnostní pojistky (§35 ZoÚ), které surový replace() neměl:
     *   - HIGH: zápis už STORNOVANÝ (reversed_by != NULL) se NEpřepisuje — jinak by
     *     zůstal viset protizápis na staré částky → nevyrovnané knihy. Oprava po
     *     stornu se dělá novým zápisem, ne mutací stornovaného.
     *   - HIGH: zápis, jehož SOUČASNÉ období je zavřené/uzavírané, nelze přepsat ani
     *     přesunout do jiného období — do uzavřeného období se nesahá (kontrola nového
     *     entry_date už proběhla ve postDocument; tady hlídáme staré období zápisu).
     *
     * @param array<string,mixed> $existing zápis z findBySource (+ načtené 'lines')
     * @param array<string,mixed> $header
     * @param list<array{account_id:int, side:'debit'|'credit', amount:float|string, cost_center:?string}> $resolved
     * @param array<int,string> $periodStatuses stavy načtené pod zámkem před deníkem
     */
    private function rewriteExisting(
        int $supplierId,
        array $existing,
        array $header,
        array $resolved,
        array $periodStatuses,
        ?string $lockedUntil,
        bool $allowClosing = false,
        ?int $expectedRowVersion = null,
        bool $taxNeutralRewrite = false,
    ): int
    {
        $entryId = (int) $existing['id'];
        $sourceType = (string) $existing['source_type'];
        $this->guardStockPosting($supplierId, $existing);
        if ($sourceType === 'bank') {
            $paid = $this->db->pdo()->prepare('SELECT 1 FROM other_item_allocations
                WHERE supplier_id = ? AND fx_entry_id = ? LIMIT 1');
            $paid->execute([$supplierId, $entryId]);
            if ($paid->fetchColumn() !== false) {
                throw new PostingException('foreign_payment_managed',
                    'Zaúčtovanou EUR úhradu lze opravit stornem z detailu ostatní položky.', 409);
            }
        } elseif (in_array($sourceType, ['other_item', 'manual', 'opening'], true)
            && array_any($existing['lines'] ?? [], static fn (array $line): bool => ($line['currency_code'] ?? null) === 'EUR')) {
            $origin = $this->db->pdo()->prepare("SELECT 1 FROM journal_settlement_allocations oa
                JOIN other_items oi ON oi.id = oa.doc_id AND oi.supplier_id = oa.supplier_id AND oi.currency = 'EUR'
                WHERE oa.supplier_id = ? AND oa.entry_id = ? AND oa.kind = 'origin'
                  AND oa.doc_type = 'other_item' AND oa.released_on IS NULL LIMIT 1");
            $origin->execute([$supplierId, $entryId]);
            if ($sourceType === 'other_item' || $origin->fetchColumn() !== false) {
                throw new PostingException('foreign_item_origin_used',
                    'Předpis v EUR je podkladem ostatní položky. Opravte jej stornem a novým zápisem.', 409);
            }
        }

        if ($expectedRowVersion !== null && (int) ($existing['row_version'] ?? -1) !== $expectedRowVersion) {
            throw new PostingException(
                'version_conflict',
                'Zápis mezitím změnil jiný uživatel - načtěte aktuální stav.',
                409,
            );
        }

        if (($existing['reversed_by'] ?? null) !== null) {
            throw new PostingException(
                'entry_reversed',
                'Zápis #' . $entryId . ' je stornovaný — přepis není možný (§35). '
                    . 'Opravu zaúčtuj novým zápisem.',
            );
        }

        // B8: re-post do zamčeného data se odmítne stejně jako u zavřeného období —
        // hlídá se PŮVODNÍ datum zápisu (existing.entry_date). Oprava zamčeného zápisu
        // se dělá výhradně přes storno + nový zápis do otevřeného data. Výjimkou je daňově
        // neutrální přesun mezi účty, který postDocument ověřil (assertTaxNeutralRewrite).
        $origDate = (string) ($existing['entry_date'] ?? '');
        if (!$taxNeutralRewrite && $lockedUntil !== null && $origDate !== '' && $origDate <= $lockedUntil) {
            throw new PostingException(
                'date_locked',
                'Zápis #' . $entryId . ' má datum ' . $origDate . ' v uzamčeném období (zámek k '
                    . $lockedUntil . ') — re-post do zamčeného data není možný. '
                    . 'Oprava přes storno + nový zápis do otevřeného data.',
            );
        }

        // R7 (Epic F4): re-run závěrkového kroku přepisuje zápis v období 'closing'.
        $allowedStatuses = $allowClosing ? ['open', 'closing'] : ['open'];
        $currentStatus = $periodStatuses[(int) $existing['period_id']] ?? null;
        if (!in_array($currentStatus, $allowedStatuses, true)) {
            throw new PostingException(
                'period_not_open',
                'Zápis #' . $entryId . ' je v období "' . $currentStatus
                    . '" — do uzavřeného období nelze zasahovat (§35 ZoÚ).',
            );
        }

        $this->dimensionWarnings = $this->dimensionStamper()->rules()->check(
            $supplierId,
            (string) $header['source_type'],
            $resolved,
            (string) $header['entry_date'],
            SystemDimensionWritePolicy::canRetainEntryAssignments($header, $existing)
                ? $this->currentDimensionLines($supplierId, $existing['lines']) : [],
        );
        $this->journal->replace($entryId, $header, $resolved);
        return $entryId;
    }

    /**
     * Pojistka k výjimce ze zámku k datu. Přepis na místě smí jen týž zápis, k témuž datu,
     * a jen když {@see TaxNeutralReclassification} potvrdí, že se mění pouze účty v rámci
     * třídy bez daňového dopadu. Ověřuje se tady znovu, pod zámkem řádku zápisu: flag od
     * volajícího sám nestačí a mezi náhledem a potvrzením se zápis mohl změnit.
     *
     * @param array<string,mixed> $existing zápis včetně načtených 'lines'
     * @param list<array{account_id:int, side:string, amount:float|string}> $resolved
     */
    private function assertTaxNeutralRewrite(int $supplierId, array $existing, string $entryDate, array $resolved): void
    {
        $reason = null;
        if ((string) ($existing['entry_date'] ?? '') !== $entryDate) {
            $reason = 'oprava by změnila datum zápisu';
        } else {
            $violation = TaxNeutralReclassification::violation(
                $existing['lines'] ?? [],
                $resolved,
                $this->accounts->idToAccountMap($supplierId, $entryDate, true),
                $this->incomeTaxFiledForDate($supplierId, $entryDate),
            );
            $reason = $violation === null ? null : TaxNeutralReclassification::describe($violation);
        }
        if ($reason !== null) {
            throw new PostingException(
                'date_locked',
                'Zápis #' . (int) $existing['id'] . ' má datum ' . $entryDate . ' v uzamčeném období. Na místě ho lze '
                    . 'přepsat jen přesunem mezi účty téže třídy bez daňového dopadu, ale ' . $reason
                    . '. Oprava přes storno + nový zápis do otevřeného data.',
            );
        }
    }

    /**
     * Je podané přiznání k dani z příjmů, do kterého zápis s tímto datem patří? DPPO se archivuje pod
     * označením účetního období (u hospodářského roku jiné než rok data), DPFO vždy pod kalendářním rokem.
     * Dokud podané není, smí daňově neutrální přepis měnit i třídu účtu a daňovou
     * uznatelnost — základ daně se teprve spočítá ({@see TaxNeutralReclassification}). Veřejné kvůli DocumentRepostService,
     * který se ptá dopředu v náhledu.
     */
    public function incomeTaxFiledForDate(int $supplierId, string $date): bool
    {
        $period = $this->periods->findForDate($supplierId, $date);
        $fiscalYear = $period !== null ? (int) $period['fiscal_year'] : $this->periods->fiscalCalendar($supplierId)->fiscalYearOfDate($date);
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM tax_submissions
              WHERE supplier_id = ? AND ((form_code = 'dppdp9' AND period_year = ?) OR (form_code = 'dpfdp7' AND period_year = ?))
                AND (status IN ('submitted', 'accepted') OR submitted_at IS NOT NULL)
              LIMIT 1"
        );
        $stmt->execute([$supplierId, $fiscalYear, (int) substr($date, 0, 4)]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Cizoměnová stopa (a středisko) z původních řádků do opravených. SSOT pro přepis
     * na místě i pro přeúčtování stornem a novým zápisem: ručně zadané řádky stopu
     * neznají a bez ní by oprava tiše smazala podklad kurzových rozdílů a přecenění.
     *
     * Nejdřív řádky beze změny (týž účet, strana i částka) převezmou stopu doslova. Pak
     * saldokontní řádek (31x/32x), jehož částka se změnila: když na tomtéž účtu a straně
     * zůstal právě jeden původní řádek se stopou, cizí částka se přepočte poměrem nové
     * a původní korunové částky (kurz zůstává). Saldokonto rozdělené do více zápisů
     * převzaté skupiny lze sloučit,
     * pokud všechny části nesou tutéž měnu a kurz a jejich součet přesně odpovídá
     * jedinému novému řádku. Jinak víc kandidátů zůstává nejednoznačných.
     *
     * @param list<array<string,mixed>> $existingLines
     * @param list<array<string,mixed>> $resolved
     * @return list<array<string,mixed>>
     */
    private function inheritLineTrace(int $supplierId, array $existingLines, array $resolved, string $entryDate): array
    {
        [$resolved, $pool, $matched] = self::carryOverExactTrace($existingLines, $resolved);
        // Slučování částí platí jen pro předpis rozdělený do více zápisů (převzatá
        // skupina). Jediný zápis si drží původní pravidlo: kandidát je jen řádek
        // se stopou a nenulovou částkou a musí být právě jeden.
        $multiEntry = count(array_unique(array_map(
            static fn (array $l): int => (int) ($l['entry_id'] ?? 0),
            $existingLines,
        ))) > 1;
        if (!$multiEntry) {
            $pool = array_values(array_filter($pool, static fn (array $l): bool => ($l['currency_code'] ?? null) !== null
                && ($l['amount_foreign'] ?? null) !== null && self::cents($l['amount']) !== 0));
        }
        if ($pool === []) {
            return $resolved;
        }
        $accounts = $this->accounts->idToAccountMap($supplierId, $entryDate, true);
        foreach ($resolved as $i => $line) {
            if (isset($matched[$i]) || ($line['currency_code'] ?? null) !== null) {
                continue;
            }
            $code = (string) ($accounts[(int) $line['account_id']]['code'] ?? '');
            if (!in_array(substr($code, 0, 2), ['31', '32'], true)) {
                continue;
            }
            $candidates = array_filter(
                $pool,
                static fn (array $old): bool => (int) $old['account_id'] === (int) $line['account_id']
                    && (string) $old['side'] === (string) $line['side']
                    && (bool) ($old['is_red_storno'] ?? false) === (bool) ($line['is_red_storno'] ?? false),
            );
            if ($candidates === [] || count(array_filter($candidates, static fn (array $old): bool =>
                ($old['currency_code'] ?? null) === null || ($old['amount_foreign'] ?? null) === null
                    || self::cents($old['amount']) === 0)) > 0) {
                continue;
            }
            $old = array_values($candidates)[0];
            if (count($candidates) > 1 && !$multiEntry) {
                continue;
            }
            if (count($candidates) > 1) {
                // Import může mít závazek zvlášť pro základ a DPH. Stopu lze převzít
                // pouze za celou stejnorodou částku, nikdy odhadovat mezi více řádky.
                $targets = array_filter($resolved, static fn (array $target): bool =>
                    (int) $target['account_id'] === (int) $line['account_id']
                    && (string) $target['side'] === (string) $line['side']
                    && (bool) ($target['is_red_storno'] ?? false) === (bool) ($line['is_red_storno'] ?? false));
                $compatible = array_filter($candidates, static fn (array $candidate): bool =>
                    $candidate['currency_code'] === $old['currency_code']
                    && ($candidate['fx_rate'] === null) === ($old['fx_rate'] === null)
                    && (float) $candidate['fx_rate'] === (float) $old['fx_rate']);
                $amountCents = array_sum(array_map(static fn (array $candidate): int => self::cents($candidate['amount']), $candidates));
                if (count($targets) !== 1 || count($compatible) !== count($candidates)
                    || $amountCents !== self::cents($line['amount'])) {
                    continue;
                }
                $old['amount'] = $amountCents / 100;
                $old['amount_foreign'] = array_sum(array_column($candidates, 'amount_foreign'));
            }
            $resolved[$i]['currency_code'] = $old['currency_code'];
            $resolved[$i]['fx_rate'] = $old['fx_rate'] ?? null;
            $resolved[$i]['amount_foreign'] = round(
                (float) $old['amount_foreign'] * (float) $line['amount'] / (float) $old['amount'],
                2,
            );
        }
        return $resolved;
    }

    /**
     * @param list<array<string,mixed>> $existingLines
     * @param list<array<string,mixed>> $resolved
     * @return array{0:list<array<string,mixed>>, 1:list<array<string,mixed>>, 2:array<int,true>}
     *         opravené řádky, nespárované původní řádky, indexy řádků spárovaných doslova
     */
    private static function carryOverExactTrace(array $existingLines, array $resolved): array
    {
        $matched = [];
        $pool = $existingLines;
        foreach ($resolved as $i => $line) {
            foreach ($pool as $j => $old) {
                if ((int) $old['account_id'] !== (int) $line['account_id']
                    || (string) $old['side'] !== (string) $line['side']
                    || (bool) ($old['is_red_storno'] ?? false) !== (bool) ($line['is_red_storno'] ?? false)
                    || self::cents($old['amount']) !== self::cents($line['amount'])
                ) {
                    continue;
                }
                if (!isset($line['currency_code']) && ($old['currency_code'] ?? null) !== null) {
                    $resolved[$i]['currency_code'] = $old['currency_code'];
                    $resolved[$i]['fx_rate'] = $old['fx_rate'] ?? null;
                    $resolved[$i]['amount_foreign'] = $old['amount_foreign'] ?? null;
                }
                if (($line['cost_center'] ?? null) === null && ($old['cost_center'] ?? null) !== null) {
                    $resolved[$i]['cost_center'] = $old['cost_center'];
                }
                $matched[$i] = true;
                unset($pool[$j]);
                break;
            }
        }
        return [$resolved, array_values($pool), $matched];
    }

    // ── build helpers (vrací řádky; zápis dělá postDocument → jednotkově testovatelné) ──

    /**
     * Sestaví řádky pro vydanou fakturu: 311 (odběratelé) / 6xx (výnos) + 343 (DPH).
     * Základ i daň se berou z {@see VatLedgerService} (jediný zdroj DPH), zaokr. rozdíl
     * (haléřové zaokrouhlení faktury) padne na 648/548, aby seděla podvojnost.
     *
     * Dobropis (invoice_type='credit_note', poznatelný i podle záporného total_with_vat)
     * má všechny strany OTOČENÉ oproti běžné faktuře (311 D / 6xx MD / 343 MD) a částky
     * v abs() — ledger u dobropisu vrací base_czk/vat_czk se stejným (záporným)
     * znaménkem jako doklad, takže $net/$vat/$totalCzk zůstávají signed až do sestavení
     * řádků (audit B4).
     *
     * @param array{rule_key?:string, cost_center?:?string, item_classification_overrides?:array<int,array{expense_kind:string,expense_account_code:?string}>} $opts
     * @return list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}>
     */
    public function buildFromInvoice(int $supplierId, int $invoiceId, array $opts = [], ?string &$documentSaldo = null): array
    {
        $documentSaldo = null;
        unset($this->itemAccountTrace['invoice|' . $invoiceId]);
        $inv = $this->fetchDocHeader('invoices', $supplierId, $invoiceId);
        if ($inv === null) {
            throw new PostingException('entry_not_found', 'Vydaná faktura #' . $invoiceId . ' neexistuje.', 404);
        }
        if (in_array((string) ($inv['status'] ?? ''), ['draft', 'cancelled'], true)) {
            throw new PostingException(
                'document_not_postable',
                'Vydanou fakturu #' . $invoiceId . ' ve stavu "' . ($inv['status'] ?? '') . '" nelze zaúčtovat.',
            );
        }

        // Účtovatelnost podle TYPU dokladu. Konstanta existovala už dřív, ale jen ji
        // ČETLI volající (fronty „k zaúčtování", backfill) — sem se nikdy nepromítla,
        // takže typ mimo seznam propadl do běžné větve a zaúčtoval se jako faktura.
        // Konkrétně `cancellation` (interní storno): `ClosingRepository::unpostedInvoices`
        // ho vylučuje, PDF ho značí „Storno (interní)", ale `buildFromInvoice` ho pustil
        // na 311/602/343 — fantomový výnos i daň na výstupu. V ostrých datech 0 výskytů
        // (sonda private/scripts/cancellation_exposure.php), takže díra byla latentní.
        // Kontrola je záměrně proti SEZNAMU, ne proti jedné hodnotě: nová hodnota enumu
        // z budoucí migrace tak neprojde mlčky, ale narazí. Zrcadlí `advance_payment_only`
        // na přijaté větvi. `proforma` sem spadá taky — dřív selhala až o kus níž na
        // prázdné rekapitulaci DPH, což byla správná odpověď z nesprávného důvodu.
        $invoiceType = (string) ($inv['invoice_type'] ?? 'invoice');
        if (!in_array($invoiceType, self::POSTABLE_ISSUED_INVOICE_TYPES, true)) {
            throw new PostingException(
                'document_not_postable',
                'Vydaný doklad #' . $invoiceId . ' typu "' . $invoiceType . '" se do deníku neúčtuje.',
            );
        }
        if (($inv['other_item_id'] ?? null) !== null) {
            throw self::coveredByOtherItemException($invoiceId);
        }

        // DDKP (daňový doklad k přijaté platbě, §28/2/d ZDPH) NENÍ běžná faktura:
        // zákazník už zaplatil zálohu (zaúčtováno 221/324), doklad jen přiznává DPH ze
        // zálohy → 324/343, ŽÁDNÉ 311, ŽÁDNÝ výnos 602 (viz buildAdvanceVatDocumentLines).
        $this->assertNotXlsxOpeningDocument($supplierId, 'invoice', $invoiceId);
        if ($invoiceType === 'tax_document' && OpeningBalanceDocuments::isInOpening($this->db->pdo(), $supplierId, 'invoice', $invoiceId)) {
            throw self::openingTaxDocumentException('Daňový doklad k přijaté platbě #' . $invoiceId);
        }
        if (in_array($invoiceType, ['tax_document', 'penalty'], true)) {
            // Doklad bez pohledávky: protiúčet z řádků tu nemá kam jít, chyba je hlasitá.
            $this->itemCounterAccount(
                $supplierId, 'sale', $invoiceId, $inv, $opts,
                self::documentPostingDate($inv, isset($opts['entry_date']) ? (string) $opts['entry_date'] : null),
                (bool) ($opts['current_read'] ?? $this->db->pdo()->inTransaction()),
            );
        }
        if ((string) ($inv['invoice_type'] ?? 'invoice') === 'tax_document') {
            return $this->buildAdvanceVatDocumentLines($supplierId, $invoiceId, $inv, $opts);
        }

        // Penalizační faktura (úrok z prodlení, NV 351/2013): celá částka je výnos
        // 644 (smluvní pokuty a úroky z prodlení), MIMO předmět DPH (§2 ZDPH → žádná
        // noha 343, doklad není v DPH evidenci — VatLedgerService ho vylučuje).
        if ((string) ($inv['invoice_type'] ?? 'invoice') === 'penalty') {
            return $this->buildPenaltyInvoiceLines($supplierId, $invoiceId, $inv, $opts);
        }

        [$net, $vat, , $vatByRate] = $this->ledgerTotals(
            $supplierId,
            'sale',
            $invoiceId,
            (string) ($inv['tax_date'] ?? $inv['issue_date']),
            (string) $inv['issue_date'],
        );

        $entryDate = self::documentPostingDate($inv, isset($opts['entry_date']) ? (string) $opts['entry_date'] : null);
        $currentRead = (bool) ($opts['current_read'] ?? $this->db->pdo()->inTransaction());
        $this->pairHints = $this->entryForms()->formAt($supplierId, $entryDate, $currentRead)->isSingle();
        $rate    = $this->fxRate($inv);
        $totalCzk = IssuedCzkAmounts::gross($inv, $rate);

        // OSS (§110 a násl. ZDPH) — VatLedgerService OSS řádky z DPH evidence VYLUČUJE
        // (patří do přiznání státu spotřeby, ne do českého), takže do $net/$vat vůbec
        // nepřitečou a doklad se o ně musí doplnit ZVLÁŠŤ. Bez toho hlavička (která OSS
        // obsahuje) neseděla na základ+daň a doklad končil na 'totals_mismatch',
        // resp. u čistě OSS dokladu rovnou na 'document_not_postable'.
        [$ossNet, $ossVat] = $this->ossItemTotals($invoiceId, $rate);
        // Víceúčelový poukaz evidence DPH vyřazuje stejně jako OSS, doklad se o něj doplní
        // zvlášť; rozpad výnosu ho pošle na přijaté zálohy.
        $voucherNet = $this->voucherItemNet($supplierId, $invoiceId, $rate);

        // Vyúčtování zálohy s daňovými doklady k platbě (§ 37a): odpočtové řádky snížily
        // základ vyúčtování o základ DDKP, jenže DDKP účtoval jen daň (324/343), výnos
        // nikdy. Základ, který vyúčtování SKUTEČNĚ odečetlo, proto patří zpátky do výnosu
        // i do předpisu 311, jinak by plně předplacené vyúčtování vyšlo na nulu a na 324
        // by navždy zůstal základ. Bere se z odpočtových řádků dokladu, ne z DDKP, aby
        // se výnos nemohl započítat dvakrát (viz advanceDeduction).
        $deduction = $this->advanceDeduction($supplierId, $invoiceId, $inv, $rate);
        $net = round($net + $deduction['base'], 2);
        $totalCzk = round($totalCzk + $deduction['base'], 2);

        // Po složkách, ne součtem: zboží s daní minus řádek bez daně dá dohromady nulu, daň ale
        // do přiznání vstupuje a v deníku být musí.
        $zeroInvoice = $invoiceType === 'invoice' && self::cents($totalCzk) === 0;
        if (!$zeroInvoice && array_filter([$net, $vat, $ossNet, $ossVat, $voucherNet], static fn (float $v): bool => self::cents($v) !== 0) === []) {
            throw new PostingException('document_not_postable', 'Faktura #' . $invoiceId . ' nemá DPH řádky k zaúčtování (proforma/storno?).');
        }

        $isCreditNote = ((string) ($inv['invoice_type'] ?? 'invoice') === 'credit_note') || $totalCzk < 0.0;

        // Výnosový účet: explicitní opts['rule_key'] vyhrává; jinak volitelný příznak na
        // hlavičce faktury (revenue_rule_key, např. asset.sale.revenue → 311/641 u prodeje
        // dlouhodobého majetku); default invoice.services.issued (602). Řeší se TADY, ne u
        // jednotlivých volajících, aby doklad účtoval stejně bez ohledu na cestu (auto-post,
        // ruční post, re-post po editaci) a stávající faktury (revenue_rule_key NULL) se nehnuly.
        $rule = $this->rules->resolve($supplierId, $opts['rule_key'] ?? self::issuedHeaderRuleKey($inv));
        $receivable = $rule['debit_account_code'] ?? '311';
        $revenue    = $rule['credit_account_code'] ?? '602';
        $cc = $opts['cost_center'] ?? null;
        // Protiúčet zadaný na řádcích (zaúčtování při zadání faktury) nahradí pohledávku
        // předkontace, bez něj pohledávka z karty odběratele ({@see PartnerSettlementAccount}).
        // Bez obojího zůstává zápis beze změny.
        $itemCounter = $this->itemCounterAccount($supplierId, 'sale', $invoiceId, $inv, $opts, $entryDate, $currentRead);
        if ($itemCounter !== null && $deduction['active']) {
            throw new PostingException(
                'counter_account_with_advance',
                'Doklad zúčtovává zálohu, protiúčet na řádku u něj nelze použít. Zaúčtujte ho s protiúčtem z předkontace dokladu.',
                422,
            );
        }
        $receivable = $this->partnerSettlement()->saleReceivable(
            $supplierId,
            $inv,
            $itemCounter,
            fn (): bool => isset($opts['rule_key'])
                || ($this->issuedSettlesProforma($supplierId, (int) ($inv['parent_invoice_id'] ?? 0))
                    && $this->advanceSettlementAccounts($supplierId, 'sale')['on_saldo']),
            (string) $receivable,
            fn (): string => $this->ruleCode($supplierId, self::DEFAULT_ISSUED_RULE_KEY, 'debit', '311'),
            self::postedSaldoOpt($opts),
        );

        // Rozpad výnosu po POLOŽKÁCH (1177) — zrcadlo nákladové strany z §DM. Faktura běžně
        // míchá prodej majetku se službami a jedna noha by celý základ poslala na jeden účet.
        // Váhy se počítají jen když je aspoň jedna položka navázaná na kartu majetku; jinak
        // zůstane null a doklad se zaúčtuje jednou nohou jako dosud (byte-identické chování).
        // Explicitní rule_key od volajícího je adresný pokyn pro CELÝ doklad (ruční zaúčtování
        // s vybranou předkontací) → rozpad se pak nedělá; hlavičkový revenue_rule_key naopak
        // slouží jen jako výchozí účet NEklasifikovaných řádků, takže rozpad neruší.
        // Odpočtové řádky § 37a se do vah nepočítají: nejsou prodejem ničeho, jejich základ
        // se výnosu vrací výš a rozdělí se podle skutečných položek. Jinak by odpočet bez
        // karty majetku spadl zápornou vahou na 602 a výnos z prodeje majetku by se rozjel.
        $weights = isset($opts['rule_key'])
            ? null
            : $this->revenueWeights($supplierId, $invoiceId, $rate, $revenue, $entryDate, $currentRead, $deduction['item_ids']);

        // Normálně 311 MD / 6xx+343 D; dobropis obrací obě strany (§ vratka výnosu i DPH).
        $receivableSide = $isCreditNote ? 'credit' : 'debit';
        $otherSide      = $isCreditNote ? 'debit'  : 'credit';
        // Daň s opačným znaménkem než doklad (vyúčtování menší než záloha s DDKP: odpočet
        // vrací víc daně, než kolik nese plnění) patří na opačnou stranu — shodně
        // s otočenými skupinami v appendSplit. Slepé abs() by zápis rozvážilo.
        $vatSide = static fn (float $v): string => (($v < 0.0) !== $isCreditNote) ? $receivableSide : $otherSide;

        $lines = [];
        // Saldokonto 311 nese i cizí měnu/kurz/částku (§4/12 — přecenění §24/6). U vyúčtování
        // zálohy s DDKP je předpis vyšší o vrácený základ, cizoměnová stopa musí sedět s ním.
        if (self::cents($totalCzk) !== 0) {
            $lines[] = $this->withForeign(
                $this->line($receivable, $receivableSide, abs($totalCzk), $cc),
                $inv,
                $rate,
                $deduction['active'] ? (float) $inv['total_with_vat'] + $deduction['foreign_base'] : null,
            );
        }
        // Výnos je výnos bez ohledu na to, kterému státu patří daň — OSS základ jde na
        // TÝŽ výnosový účet (a do téhož rozpadu; revenueWeights počítá váhy ze VŠECH
        // položek dokladu, tedy i z těch OSS, takže by rozpad jinak nesouhlasil).
        $revenueTotal = $net + $ossNet + $voucherNet;
        if ($zeroInvoice && self::cents($revenueTotal) === 0) {
            if ($weights !== null && self::cents(array_sum($weights)) === 0) {
                foreach ($weights as $code => $amount) {
                    if (self::cents($amount) !== 0) {
                        $lines[] = $this->line((string) $code, $amount < 0 ? 'debit' : 'credit', abs($amount), $cc);
                    }
                }
            }
        } else {
            if ($weights !== null && count($weights) > 1 && self::cents(array_sum($weights)) === 0) {
                $weights = null;
            }
            $this->appendSplit($lines, $weights, $revenue, self::sideBySign($revenueTotal, $otherSide, $isCreditNote), $revenueTotal, $cc);
        }
        $outputAccounts = $this->vatPostingCodes($supplierId, 'output');
        $this->appendVatLines($lines, $vatByRate, $outputAccounts, $vat, $otherSide, $isCreditNote, $cc);
        // Daň odváděná do jiného členského státu na vlastní účet (kontace oss.output.vat,
        // default analytika 345.100). Tohle je celý smysl rozdělení: na 343 zůstane přesně
        // to, co jde do přiznání k DPH, takže zůstatek účtu jde s přiznáním srovnat.
        if ($ossVat !== 0.0) {
            $ossAccount = $this->ruleCode($supplierId, 'oss.output.vat', 'credit', self::OSS_OUTPUT_VAT_ACCOUNT);
            $lines[] = $this->line($ossAccount, $vatSide($ossVat), abs($ossVat), $cc);
        }
        if ($lines === []) {
            throw new PostingException('document_not_postable', 'Faktura #' . $invoiceId . ' nemá žádné částky k zaúčtování.');
        }
        $ledgerTotal = $net + $vat + $ossNet + $ossVat + $voucherNet;
        $this->appendRounding($lines, $supplierId, $totalCzk, $ledgerTotal, $cc, $isCreditNote || ($zeroInvoice && $ledgerTotal < 0));

        // Vyúčtovací faktura z proformy (parent_invoice_id → proforma): DOPLŇ zúčtování
        // skutečně přijaté zálohy 324 MD / 311 D (self-balanced pár — nemění vyváženost
        // vlastní faktury). Běžná faktura bez proformy zůstává beze změny.
        $documentSaldo = $receivable;
        $this->appendAdvanceSettlementSale($supplierId, $inv, $lines, $receivable, abs($totalCzk), $deduction, $entryDate);

        return $lines;
    }

    /**
     * Řádky DDKP (daňový doklad k přijaté platbě proformy): 324 MD (čerpání přijaté
     * zálohy o DPH) / 343 D (DPH na výstupu), rule_key 'advance.received.vatdocument'.
     * Obě strany nesou POUZE částku daně — DDKP nenese výnos (602) ani nezakládá
     * pohledávku (311), jen carve-out DPH ze zálohy zaúčtované dřív na 324. Základ/daň
     * z {@see VatLedgerService} (jediný zdroj DPH; tax_document je v evidenci, na rozdíl
     * od proformy). Žádné haléřové dorovnání — pár je vyvážený z konstrukce (obě strany
     * = daň), hlavička DDKP (total_with_vat = brutto úplaty) se záměrně nedorovnává.
     *
     * OSS se tady VĚDOMĚ neřeší (na rozdíl od {@see buildFromInvoice}): DDKP se vystavuje
     * k přijaté záloze na tuzemské plnění, kdežto v režimu OSS se daň přiznává ke dni
     * přijetí úplaty přímo v OSS přiznání a samostatný daňový doklad k záloze se nevydává.
     * Kdyby přesto DDKP nesl jen OSS řádky, ledger nevrátí žádnou daň a doklad skončí
     * HLASITĚ na 'document_not_postable' — nikdy tiše bez daňové nohy.
     *
     * @param array<string,mixed> $inv
     * @param array{rule_key?:string, cost_center?:?string, debit_account_code?:string} $opts
     * @return list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}>
     */
    private function buildAdvanceVatDocumentLines(int $supplierId, int $invoiceId, array $inv, array $opts): array
    {
        [, $vat, , $vatByRate] = $this->ledgerTotals(
            $supplierId,
            'sale',
            $invoiceId,
            (string) ($inv['tax_date'] ?? $inv['issue_date']),
            (string) $inv['issue_date'],
        );
        $ruleKey = $opts['rule_key'] ?? 'advance.received.vatdocument';
        $taxAccounts = $this->vatPostingCodes($supplierId, 'output', $ruleKey);
        $amounts = VatPostingAccounts::split($vatByRate, $taxAccounts['rates'], $taxAccounts['common'], $vat);
        if ($amounts === []) {
            throw new PostingException(
                'document_not_postable',
                'Daňový doklad k přijaté platbě #' . $invoiceId . ' nemá DPH k zaúčtování '
                    . '(neplátce / reverse charge / nulová sazba?) — DDKP bez daně se neúčtuje.',
            );
        }
        $draw = $this->ruleCode($supplierId, $ruleKey, 'debit', '324');
        if ($ruleKey === 'advance.received.vatdocument' && !empty($inv['parent_invoice_id'])) {
            $draw = OpeningBalanceDocuments::importedAccount($this->db->pdo(), $supplierId, 'invoice', (int) $inv['parent_invoice_id'])['account_code'] ?? $draw;
        }
        $cc = $opts['cost_center'] ?? null;
        $lines = [];
        foreach ($amounts as $code => $amount) {
            $drawLine = $this->line($draw, self::sideBySign($amount, 'debit', false), abs($amount), $cc);
            $vatLine = $this->line((string) $code, self::sideBySign($amount, 'credit', false), abs($amount), $cc);
            array_push($lines, $drawLine, $vatLine);
        }
        return count($amounts) > 1 ? PairGroups::consecutive($lines, 'advance_vat') : $lines;
    }

    /**
     * Řádky penalizační faktury (úrok z prodlení, NV 351/2013): 311 MD (pohledávka)
     * / 644 D (smluvní pokuty a úroky z prodlení). Úrok z prodlení je MIMO předmět
     * DPH (§2 ZDPH — není plnění), takže se NEúčtuje žádná noha 343 a doklad není
     * v DPH evidenci (VatLedgerService::fetchSales penalty vylučuje). Základ = daň =
     * celá částka dokladu (total_with_vat, DPH = 0). Bez haléřového dorovnání —
     * jediný výnosový řádek přesně kryje pohledávku.
     *
     * @param array<string,mixed> $inv
     * @param array{rule_key?:string, cost_center?:?string} $opts
     * @return list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}>
     */
    private function buildPenaltyInvoiceLines(int $supplierId, int $invoiceId, array $inv, array $opts): array
    {
        $rate     = $this->fxRate($inv);
        $totalCzk = IssuedCzkAmounts::gross($inv, $rate);
        if (self::cents($totalCzk) === 0) {
            throw new PostingException('document_not_postable', 'Penalizační faktura #' . $invoiceId . ' má nulovou částku.');
        }

        $rule       = $this->rules->resolve($supplierId, $opts['rule_key'] ?? self::PENALTY_RULE_KEY);
        $revenue    = $rule['credit_account_code'] ?? '644';
        // Pohledávka z karty odběratele stejně jako u faktury ({@see PartnerSettlementAccount}).
        // Protiúčet řádku penále nezná (itemCounterAccount ho odmítne), ruční předkontace
        // má přednost. Bez nastavení beze změny.
        $receivable = $this->partnerSettlement()->saleReceivable(
            $supplierId,
            $inv,
            null,
            fn (): bool => isset($opts['rule_key']),
            (string) ($rule['debit_account_code'] ?? '311'),
            fn (): string => $this->ruleCode($supplierId, self::PENALTY_RULE_KEY, 'debit', '311'),
            self::postedSaldoOpt($opts),
        );
        $cc = $opts['cost_center'] ?? null;

        // Dobropis penalizace (záporná částka) obrací strany.
        $isCredit       = $totalCzk < 0.0;
        $receivableSide = $isCredit ? 'credit' : 'debit';
        $revenueSide    = $isCredit ? 'debit'  : 'credit';

        return [
            $this->withForeign($this->line($receivable, $receivableSide, abs($totalCzk), $cc), $inv, $rate),
            $this->line($revenue, $revenueSide, abs($totalCzk), $cc),
        ];
    }

    /**
     * Zálohová platba (money leg proti účtu záloh, NE proti saldokontu faktury — proforma
     * / zálohová PF není daňový doklad a nemá zaúčtovaný předpis, který by se párem uzavíral):
     *   received (vydaná strana): moneyAccount MD / 324 D  ('advance.received.collection')
     *   paid     (přijatá strana): 314 MD / moneyAccount D ('advance.paid.payment', účet zálohy
     *            podle karty dodavatele dokladu `purchase_invoice_id`, {@see AdvancePaidAccount::forPayment})
     * Částka = částka platby (může být i částečná úhrada zálohy — běžné). Bankovní i pokladní
     * úhrady jsou v1 CZK-only, takže money leg nenese cizoměnovou stopu.
     *
     * @param 'received'|'paid' $direction
     * @param array{rule_key?:string, cost_center?:?string, purchase_invoice_id?:?int} $opts
     * @return list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}>
     */
    public function buildFromAdvancePayment(int $supplierId, string $direction, string $moneyAccount, float $amount, array $opts = []): array
    {
        $amt = round(abs($amount), 2);
        if (self::cents($amt) <= 0) {
            throw new PostingException('nonpositive_amount', 'Zálohová platba musí mít kladnou částku.');
        }
        $cc = $opts['cost_center'] ?? null;

        if ($direction === 'received') {
            $adv = $this->ruleCode($supplierId, $opts['rule_key'] ?? 'advance.received.collection', 'credit', '324');
            return [
                $this->line($moneyAccount, 'debit', $amt, $cc),
                $this->line($adv, 'credit', $amt, $cc),
            ];
        }
        if ($direction === 'paid') {
            $adv = isset($opts['rule_key'])
                ? $this->ruleCode($supplierId, $opts['rule_key'], 'debit', '314')
                : $this->advancePaid()->forPayment($supplierId, isset($opts['purchase_invoice_id']) ? (int) $opts['purchase_invoice_id'] : null);
            return [
                $this->line($adv, 'debit', $amt, $cc),
                $this->line($moneyAccount, 'credit', $amt, $cc),
            ];
        }
        throw new PostingException('invalid_advance_direction', 'Neplatný směr zálohové platby: ' . $direction . '.');
    }

    public static function documentPostingDate(array $document, ?string $entryDate = null): string
    {
        return \MyInvoice\Repository\AccountDefinitionRepository::date($entryDate ?? (string) ($document['tax_date'] ?? $document['issue_date'] ?? ''));
    }


    /**
     * Sestaví řádky pro přijatou fakturu: 5xx|042 (náklad/majetek) + 343 (odpočet) / 321.
     * U tuzemského reverse-charge (§92) se DPH samovyměří: 343 MD (odpočet) i 343 D
     * (povinnost) ze stejné částky, takže se vyruší a závazek 321 je jen základ.
     *
     * vat_deduction (§75) řídí zdroj základu/daně a jejich rozúčtování:
     *  - 'full' (default): base/vat z {@see VatLedgerService} (jediný zdroj DPH), beze
     *    změny oproti původnímu chování.
     *  - 'none' (bez nároku): VatLedgerService takový doklad z DPH evidence úplně
     *    vyřazuje (vrátil by [0,0] → nepostovatelné), takže se base/vat berou přímo
     *    z purchase_invoice_items; DPH se neuplatňuje vůbec, celá částka vč. daně jde
     *    na nákladový/majetkový účet, ŽÁDNÝ řádek 343.
     *  - 'proportional': base/vat taky z položek (VatLedgerService by je krátil na
     *    vat_deduction_percent, což je správné pro DPH evidenci, ale ne pro účetní
     *    náklad); 343 MD nese jen poměrnou (uplatněnou) část daně, neuplatněná část se
     *    PŘIČTE k nákladu (nesmí tiše zmizet v haléřovém dorovnání).
     * Kombinace RC + 'none'/'proportional' (samovyměření z pořízení bez plného nároku)
     * není podporovaná — vyžaduje ruční zápis, aby nedošlo k tiché chybě ve výpočtu.
     *
     * Dobropis (document_kind='credit_note', poznatelný i podle záporného
     * total_with_vat) obrací strany všech řádků (321 MD / 5xx+343 D) a amounty jsou
     * v abs() — viz buildFromInvoice, stejná signed-until-the-end logika (audit B4).
     *
     * @param array{rule_key?:string, cost_center?:?string} $opts
     * @return list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}>
     */
    /**
     * Nárok na odpočet, se kterým se přijatá faktura účtuje. Odběratel, který k datu
     * plnění není plátce (ani identifikovaná osoba nemá u tuzemského plnění nárok),
     * odpočet neuplatní: daň je součástí nákladu, i když doklad nese výchozí `full`
     * (issue #246, 343 u neplátce). Totéž platí pro samovyměření identifikované osoby
     * (§ 108 ZDPH): daň přizná na výstupu (343 D), odpočet ř. 43 ale nemá, takže
     * samovyměřená daň jde do nákladu a 343 MD nevzniká (přiznání typu I ř. 43 vynechá).
     *
     * @param array<string,mixed> $pi
     */
    /** Je firma plátcem DPH k DUZP přijatého dokladu (bez DUZP k datu vystavení)? */
    private function purchasePayerAtTaxDate(int $supplierId, array $pi): bool
    {
        $date = (string) ($pi['tax_date'] ?? $pi['issue_date'] ?? '');
        return $date === '' || VatStatusService::payerAt($this->db->pdo(), $supplierId, $date);
    }

    private function effectivePurchaseVatDeduction(int $supplierId, array $pi): string
    {
        $stored = (string) ($pi['vat_deduction'] ?? 'full');
        if ($stored === 'none') {
            return $stored;
        }
        $date = (string) ($pi['tax_date'] ?? $pi['issue_date'] ?? '');
        if ($date === '') {
            return $stored;
        }

        return VatStatusService::payerAt($this->db->pdo(), $supplierId, $date) ? $stored : 'none';
    }

    public function buildFromPurchaseInvoice(int $supplierId, int $purchaseInvoiceId, array $opts = [], ?string &$documentSaldo = null, ?array &$acquisitionItems = null): array
    {
        $documentSaldo = null;
        $acquisitionItems = [];
        unset($this->itemAccountTrace['purchase_invoice|' . $purchaseInvoiceId], $this->stockAcquisitionTrace[$supplierId][$purchaseInvoiceId]);
        $pi = $this->fetchDocHeader('purchase_invoices', $supplierId, $purchaseInvoiceId);
        if ($pi === null) {
            throw new PostingException('entry_not_found', 'Přijatá faktura #' . $purchaseInvoiceId . ' neexistuje.', 404);
        }
        if (in_array((string) ($pi['status'] ?? ''), ['draft', 'cancelled'], true)) {
            throw new PostingException(
                'document_not_postable',
                'Přijatou fakturu #' . $purchaseInvoiceId . ' ve stavu "' . ($pi['status'] ?? '') . '" nelze zaúčtovat.',
            );
        }
        if ((string) ($pi['document_kind'] ?? '') === 'advance') {
            throw new PostingException(
                'advance_payment_only',
                'Přijatá zálohová výzva se neúčtuje jako předpis. Zaúčtujte její úhradu z banky nebo pokladny na účet 314.',
                422,
            );
        }
        // DDKP k POSKYTNUTÉ záloze (daňový doklad k přijaté platbě, § 28 ZDPH) — jen odpočet
        // DPH ze zálohy 343/314, NIKDY náklad. Musí být PŘED běžnou větví, jinak by se základ
        // chybně naúčtoval na 518 (dvojí náklad s vyúčtovací fakturou). Zrcadlo vydané strany
        // (invoice_type='tax_document' → buildAdvanceVatDocumentLines).
        $this->assertNotXlsxOpeningDocument($supplierId, 'purchase_invoice', $purchaseInvoiceId);
        if ((string) ($pi['document_kind'] ?? '') === 'tax_document'
            && OpeningBalanceDocuments::isInOpening($this->db->pdo(), $supplierId, 'purchase_invoice', $purchaseInvoiceId)) {
            throw self::openingTaxDocumentException('Přijatý daňový doklad k platbě #' . $purchaseInvoiceId);
        }
        if ((string) ($pi['document_kind'] ?? '') === 'tax_document') {
            // DDKP nemá závazek: protiúčet z řádků tu nemá kam jít, chyba je hlasitá.
            $this->itemCounterAccount(
                $supplierId, 'purchase', $purchaseInvoiceId, $pi, $opts,
                self::documentPostingDate($pi, isset($opts['entry_date']) ? (string) $opts['entry_date'] : null),
                (bool) ($opts['current_read'] ?? $this->db->pdo()->inTransaction()),
            );
            return $this->buildPurchaseAdvanceVatDocumentLines($supplierId, $purchaseInvoiceId, $pi, $opts);
        }
        $entryDate = self::documentPostingDate($pi, isset($opts['entry_date']) ? (string) $opts['entry_date'] : null);
        $currentRead = (bool) ($opts['current_read'] ?? $this->db->pdo()->inTransaction());
        $this->pairHints = $this->entryForms()->formAt($supplierId, $entryDate, $currentRead)->isSingle();
        $opts['entry_date'] = $entryDate;
        $opts['current_read'] = $currentRead;
        $stockItems = $this->purchaseStockAccounts($supplierId, $purchaseInvoiceId, $entryDate, $currentRead);
        $debitOverride = array_key_exists('debit_account_code', $opts)
            ? $this->validatePurchaseDebitOverride($supplierId, (string) $opts['debit_account_code'], $entryDate, $currentRead)
            : null;

        $rate         = $this->fxRate($pi);
        $totalCzk     = round((float) $pi['total_with_vat'] * $rate, 2);
        $isRc         = (bool) $pi['reverse_charge'];
        $isFixedAsset = (bool) ($pi['is_fixed_asset'] ?? false);
        $taxDeductible = (bool) ($pi['tax_deductible'] ?? true);
        $vatDeduction = $this->effectivePurchaseVatDeduction($supplierId, $pi);

        // Odpočet poskytnuté zálohy s DDKP (záporný řádek se základem a daní DDKP,
        // {@see PurchaseAdvanceDeduction}). Zrcadlo vydané strany ({@see advanceDeduction}):
        // základ odpočtu nejde na náklad, vrací se do nákladu i závazku a zálohu z 314
        // zúčtuje {@see appendAdvanceSettlementPurchase}. Daň odpočtu vrací odpočet z DDKP.
        // Krácený nárok § 76 se v průběhu roku účtuje jako plný (celá daň na 343, krácení
        // až vypořádacím koeficientem), takže zálohu vyúčtuje stejně. Poměrný nárok § 75,
        // bez nároku a přenesení povinnosti mění daň už v zápisu dokladu: zůstávají ruční.
        $deduction = $this->purchaseAdvanceDeduction($supplierId, $purchaseInvoiceId, $pi, $rate);
        // Neplátce k DUZP konečné faktury daňové doklady k zálohám neuplatňuje: záloha leží
        // na 314 v plné výši a odpočet zálohy vrací do nákladu i závazku celou částku s DPH.
        $nonPayerDeduction = $deduction['active'] && !$isRc && !$this->purchasePayerAtTaxDate($supplierId, $pi);
        if ($deduction['active'] && !$nonPayerDeduction && ($isRc || !in_array($vatDeduction, ['full', 'reduced'], true))) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Přijatá faktura #' . $purchaseInvoiceId . ' odečítá zálohu s daňovým dokladem k platbě, ale nemá plný ani krácený '
                    . 'nárok na odpočet nebo jde o přenesenou daňovou povinnost. Takové vyúčtování zálohy se automaticky neúčtuje, '
                    . 'zaúčtujte ho ručně.',
            );
        }
        $totalCzk = round($totalCzk + ($nonPayerDeduction ? $deduction['gross'] : $deduction['base']), 2);
        $isCreditNote = ((string) ($pi['document_kind'] ?? 'invoice') === 'credit_note') || $totalCzk < 0.0;

        // Rozúčtování nároku podle druhu plnění má smysl jen u plátce; neplátci jde
        // celá daň do nákladu bez ohledu na uložené rozúčtování.
        $allocations = $vatDeduction === 'none' && (string) ($pi['vat_deduction'] ?? 'full') !== 'none'
            ? []
            : $this->purchaseVatAllocations($supplierId, $purchaseInvoiceId);
        if ($allocations !== []) {
            if ($deduction['active']) {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    'Přijatá faktura #' . $purchaseInvoiceId . ' odečítá zálohu s daňovým dokladem k platbě a zároveň má '
                        . 'rozúčtování DPH podle druhu plnění. Takové vyúčtování zálohy se automaticky neúčtuje, zaúčtujte ho ručně.',
                );
            }
            $lines = $this->buildAllocatedPurchaseInvoiceLines(
                $supplierId, $pi, $allocations, $opts, $documentSaldo, $stockItems, $acquisitionItems,
            );
            $this->stockAcquisitionTrace[$supplierId][$purchaseInvoiceId] = $acquisitionItems;
            return $lines;
        }

        if ($vatDeduction === 'full' || $isRc) {
            [$net, $vat, $selfAssessedVat, $vatByRate, $selfAssessedByRate] = $this->purchaseLedgerTotals($supplierId, $purchaseInvoiceId, $pi, $rate, $vatDeduction);
        } else {
            [$net, $vat, $vatByRate] = $this->purchaseItemTotals($pi, $rate);
            $selfAssessedVat = 0.0;
        }
        $net = round($net + $deduction['base'], 2);
        if ($net + $vat === 0.0) {
            throw new PostingException('document_not_postable', 'Přijatá faktura #' . $purchaseInvoiceId . ' nemá řádky k zaúčtování.');
        }

        $defaultKey = $isFixedAsset ? self::DEFAULT_RECEIVED_ASSET_RULE_KEY : self::DEFAULT_RECEIVED_RULE_KEY;
        $rule = $this->rules->resolve($supplierId, $opts['rule_key'] ?? $defaultKey);
        $expense = $debitOverride ?? ($rule['debit_account_code'] ?? ($isFixedAsset ? '042' : '518'));
        if (!$taxDeductible) {
            $expense = $this->nonDeductibleExpenseAccount($supplierId, $expense, $entryDate, $currentRead);
        }
        $itemCounter = $this->itemCounterAccount($supplierId, 'purchase', $purchaseInvoiceId, $pi, $opts, $entryDate, $currentRead);
        if ($itemCounter !== null && $deduction['active']) {
            throw new PostingException(
                'counter_account_with_advance',
                'Doklad zúčtovává zálohu, protiúčet na řádku u něj nelze použít. Zaúčtujte ho s protiúčtem z předkontace dokladu.',
                422,
            );
        }
        $payable = $this->partnerSettlement()->purchasePayable(
            $supplierId,
            $pi,
            $itemCounter,
            fn (): bool => isset($opts['rule_key']) || $this->purchaseAdvanceOnSaldo($supplierId, $pi),
            fn (): string => $this->purchasePayable($supplierId, $pi, $rule, $defaultKey),
            self::postedSaldoOpt($opts),
        );
        $cc = $opts['cost_center'] ?? null;

        $pct = max(0.0, min(100.0, (float) ($pi['vat_deduction_percent'] ?? 100))) / 100.0;

        // §DM: rozpad nákladu po POLOŽKÁCH (faktura běžně míchá majetek i služby). Váhy se
        // počítají jen když je aspoň jedna položka klasifikovaná — jinak zůstane null a
        // doklad se zaúčtuje jednou nohou jako dosud (byte-identické chování).
        // Ruční/AI override účtu je adresný pokyn pro CELÝ doklad → rozpad se pak nedělá.
        $itemBreakdown = $stockItems === [] ? null : [];
        $weights = $debitOverride !== null && $itemBreakdown === null
            ? null
            : $this->purchaseExpenseWeights(
                $supplierId,
                $purchaseInvoiceId,
                $rate,
                $isRc,
                $vatDeduction,
                $pct,
                $expense,
                $taxDeductible,
                $entryDate,
                $currentRead,
                (array) ($opts['item_classification_overrides'] ?? []),
                $isFixedAsset,
                $deduction['item_ids'],
                $stockItems,
                $itemBreakdown,
                $debitOverride,
            );

        // Normálně 5xx/042 MD + 343 MD / 321 D; dobropis obrací obě strany.
        $expenseSide   = $isCreditNote ? 'credit' : 'debit';
        $payableSide   = $isCreditNote ? 'debit'  : 'credit';
        $totalOnCredit = !$isCreditNote;

        $lines = [];
        $inputAccounts = $vatDeduction === 'none' ? null : $this->vatPostingCodes($supplierId, 'input');
        $appendExpenses = function (float $amount) use (
            &$lines, &$acquisitionItems, $itemBreakdown, $weights, $expense, $expenseSide, $isCreditNote, $cc,
            $supplierId, $purchaseInvoiceId, $stockItems, $pi,
        ): void {
            if ($itemBreakdown === null) {
                $this->appendSplit($lines, $weights, $expense, self::sideBySign($amount, $expenseSide, $isCreditNote), $amount, $cc);
                return;
            }
            $sign = VatLedgerService::purchaseDocumentSign((string) $pi['document_kind'], (float) $pi['total_with_vat']);
            $amounts = $this->purchaseItemCostsCzk($supplierId, $purchaseInvoiceId, sourceSelfTax: true);
            $amounts = array_map(static fn (float $cost): float => $cost * $sign, array_intersect_key($amounts, $itemBreakdown['accounts']));
            $this->balancePurchaseAmounts($amounts, $amount);
            $this->appendStockPurchaseExpenses(
                $lines, $amounts, $itemBreakdown, $stockItems, $cc, $acquisitionItems,
            );
        };
        if ($isRc) {
            // Vendor fakturuje bez DPH → závazek = základ; daň se samovyměří na 343 (obě strany).
            // Smíšený doklad nese vedle řádků § 92a i tuzemský řádek s daní dodavatele: ta je
            // běžným odpočtem a je součástí závazku, samovyměřuje se jen daň RC řádků.
            //
            // Povinnost přiznat daň (§ 108) na nároku nezávisí (§ 72/4): výstup je vždy v plné
            // výši. Odpočet se řídí nárokem — bez nároku nic, poměrný § 75 procentem, krácený
            // § 76 v plné výši (krácení koeficientem jde souhrnně přes přiznání, ř. 43k/52).
            // Neodpočitatelná část daně je nákladem stejně jako u tuzemského dokladu bez nároku.
            [$supplierVat, $deductibleSelfAssessed, $deductibleSupplierVat, $nonDeductibleVat] = self::reverseChargeVatSplit($vat, $selfAssessedVat, $vatDeduction, $pct);
            $appendExpenses(round($net + $nonDeductibleVat, 2));
            $outputAccounts = $this->vatPostingCodes($supplierId, 'output');
            $share = $vatDeduction === 'proportional' ? $pct : 1.0;
            $rcGroup = $inputAccounts !== null && self::cents($deductibleSelfAssessed) === self::cents($selfAssessedVat)
                ? 'reverse_charge' : null;
            $rateAccounts = ($inputAccounts['rates'] ?? []) + $outputAccounts['rates'];
            if ($rcGroup !== null && array_intersect_key($selfAssessedByRate, $rateAccounts) !== []) {
                foreach ($selfAssessedByRate as $key => $amount) {
                    $amount = round($amount, 2);
                    if ($amount === 0.0) {
                        continue;
                    }
                    $input = $inputAccounts['rates'][$key] ?? $inputAccounts['common'];
                    $output = $outputAccounts['rates'][$key] ?? $outputAccounts['common'];
                    $lines[] = $this->pairHint($this->line($input, self::sideBySign($amount, $expenseSide, $isCreditNote), abs($amount), $cc), 'pair_group', $rcGroup . ':' . $key);
                    $lines[] = $this->pairHint($this->line($output, self::sideBySign($amount, $payableSide, $isCreditNote), abs($amount), $cc), 'pair_group', $rcGroup . ':' . $key);
                }
            } else {
                if ($inputAccounts !== null) {
                    $this->appendVatLines($lines, $selfAssessedByRate, $inputAccounts, $deductibleSelfAssessed, $expenseSide, $isCreditNote, $cc, $share, $rcGroup);
                }
                $this->appendVatLines($lines, $selfAssessedByRate, $outputAccounts, $selfAssessedVat, $payableSide, $isCreditNote, $cc, group: $rcGroup);
            }
            if ($inputAccounts !== null) {
                $this->appendVatLines($lines, $vatByRate, $inputAccounts, $deductibleSupplierVat, $expenseSide, $isCreditNote, $cc, $share);
            }
            $lines[] = $this->withForeign($this->line($payable, $payableSide, abs($totalCzk), $cc), $pi, $rate);
            $this->appendRounding($lines, $supplierId, $totalCzk, $net + $supplierVat, $cc, $totalOnCredit);
        } elseif ($vatDeduction === 'none') {
            $expenseAmount = round($net + $vat + ($nonPayerDeduction ? $deduction['vat'] : 0.0), 2);
            $appendExpenses($expenseAmount);
            $lines[] = $this->withForeign(
                $this->line($payable, $payableSide, abs($totalCzk), $cc),
                $pi,
                $rate,
                $nonPayerDeduction ? (float) $pi['total_with_vat'] + $deduction['foreign_gross'] : null,
            );
            $this->appendRounding($lines, $supplierId, $totalCzk, $expenseAmount, $cc, $totalOnCredit);
        } elseif ($vatDeduction === 'proportional') {
            $deductibleVat    = round($vat * $pct, 2);
            $nonDeductibleVat = round($vat - $deductibleVat, 2);
            $expenseAmount    = round($net + $nonDeductibleVat, 2);
            $appendExpenses($expenseAmount);
            $this->appendVatLines($lines, $vatByRate, $inputAccounts, $deductibleVat, $expenseSide, $isCreditNote, $cc, $pct);
            $lines[] = $this->withForeign($this->line($payable, $payableSide, abs($totalCzk), $cc), $pi, $rate);
            $this->appendRounding($lines, $supplierId, $totalCzk, $expenseAmount + $deductibleVat, $cc, $totalOnCredit);
        } elseif ($deduction['active']) {
            // Daň konečné faktury a vrácení odpočtu z DDKP jako dva řádky 343: v účtu je
            // vidět plná daň plnění i daň, kterou už uplatnil DDKP. Součet = daň z evidence.
            // Základ i daň obsahují záporný odpočtový řádek (plný nárok z evidence, krácený
            // z položek, {@see purchaseItemTotals}), proto se odpočet výš přičítá jen jednou.
            $appendExpenses($net);
            $ownVat = round($vat + $deduction['vat'], 2);
            $deductionByRate = $deduction['vat_by_rate'];
            foreach ($deductionByRate as $key => $amount) {
                $vatByRate[$key] = ($vatByRate[$key] ?? 0.0) + $amount;
            }
            $this->appendVatLines($lines, $vatByRate, $inputAccounts, $ownVat, $expenseSide, $isCreditNote, $cc);
            $this->appendVatLines($lines, $deductionByRate, $inputAccounts, -$deduction['vat'], $expenseSide, $isCreditNote, $cc, -1.0);
            $lines[] = $this->withForeign(
                $this->line($payable, $payableSide, abs($totalCzk), $cc),
                $pi,
                $rate,
                (float) $pi['total_with_vat'] + $deduction['foreign_base'],
            );
            $this->appendRounding($lines, $supplierId, $totalCzk, $net + $vat, $cc, $totalOnCredit);
        } else {
            $appendExpenses($net);
            $this->appendVatLines($lines, $vatByRate, $inputAccounts, $vat, $expenseSide, $isCreditNote, $cc);
            $lines[] = $this->withForeign($this->line($payable, $payableSide, abs($totalCzk), $cc), $pi, $rate);
            $this->appendRounding($lines, $supplierId, $totalCzk, $net + $vat, $cc, $totalOnCredit);
        }

        // Finální PF navázaná na zaplacenou zálohu (advance_purchase_invoice_id): DOPLŇ
        // zúčtování skutečně zaplacené zálohy 321 MD / 314 D (self-balanced pár).
        $documentSaldo = $payable;
        $this->appendAdvanceSettlementPurchase($supplierId, $pi, $lines, $payable, $entryDate, $deduction);
        $this->stockAcquisitionTrace[$supplierId][$purchaseInvoiceId] = $acquisitionItems;

        return $lines;
    }

    /**
     * Řádky DDKP k POSKYTNUTÉ záloze (daňový doklad k přijaté platbě z pohledu odběratele,
     * § 28 ZDPH): 343 MD (odpočet DPH ze zálohy) / 314 D (snížení poskytnuté zálohy o DPH),
     * rule_key 'advance.paid.vatdocument'. Zrcadlo vydané strany {@see buildAdvanceVatDocumentLines}
     * (324 MD / 343 D). Nese POUZE částku daně — DDKP nezakládá náklad (5xx) ani závazek (321);
     * základ zůstává na 314 a náklad vzniká teprve u vyúčtovací faktury. Základ/daň z
     * {@see VatLedgerService} (tax_document JE v evidenci odpočtu, na rozdíl od zálohové výzvy
     * 'advance', kterou fetchPurchases vylučuje). Období odpočtu se řídí received_at jen u ruční
     * PF (received_at_source='manual', § 73/1/a) — shodně s běžnou přijatou fakturou. Žádné
     * haléřové dorovnání — pár je vyvážený z konstrukce (obě strany = daň).
     *
     * @param array<string,mixed> $pi hlavička DDKP (z fetchDocHeader)
     * @param array{rule_key?:string, cost_center?:?string} $opts
     * @return list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}>
     */
    private function buildPurchaseAdvanceVatDocumentLines(int $supplierId, int $purchaseInvoiceId, array $pi, array $opts): array
    {
        // Reverse charge (§92 / pořízení z JČS) nemá „daňový doklad k přijaté platbě": dodavatel
        // DPH nefakturuje a záloha se na 314 nezdaňuje. VatLedgerService by u RC s total_vat=0
        // samovyměřil nenulovou daň, takže by guard cents($vat)===0 níže NEzabral a doklad by se
        // mis-postnul jako jednonohé 343/314 bez protinohy samovyměření → odmítni, ať to účetní
        // zaúčtuje ručním zápisem.
        if ((bool) ($pi['reverse_charge'] ?? false)) {
            throw new PostingException(
                'ddkp_reverse_charge_unsupported',
                'Daňový doklad k poskytnuté záloze #' . $purchaseInvoiceId . ' v režimu přenesené daňové '
                    . 'povinnosti (reverse charge) se automaticky neúčtuje — zaúčtuj ho ručním zápisem.',
            );
        }
        if (!$this->purchasePayerAtTaxDate($supplierId, $pi)) {
            throw new PostingException(
                'document_not_postable',
                'Daňový doklad k poskytnuté záloze #' . $purchaseInvoiceId . ' se neúčtuje: firma není k jeho DUZP plátcem DPH '
                    . 'a daň ze zálohy neuplatňuje. Zálohu vyúčtuje konečná faktura v plné výši.',
            );
        }
        $receivedAt = ((string) ($pi['received_at_source'] ?? '') === 'manual')
            ? ($pi['received_at'] !== null ? (string) $pi['received_at'] : null)
            : null;
        [, $vat, , $vatByRate] = $this->ledgerTotals(
            $supplierId,
            'purchase',
            $purchaseInvoiceId,
            (string) ($pi['tax_date'] ?? $pi['issue_date']),
            (string) $pi['issue_date'],
            $receivedAt,
        );
        $ruleKey = $opts['rule_key'] ?? 'advance.paid.vatdocument';
        $taxAccounts = $this->vatPostingCodes($supplierId, 'input', $ruleKey);
        $amounts = VatPostingAccounts::split($vatByRate, $taxAccounts['rates'], $taxAccounts['common'], $vat);
        if ($amounts === []) {
            throw new PostingException(
                'document_not_postable',
                'Daňový doklad k poskytnuté záloze #' . $purchaseInvoiceId . ' nemá DPH k zaúčtování '
                    . '(neplátce / nulová sazba?) — DDKP bez daně se neúčtuje.',
            );
        }
        // Účet DPH zálohy z karty dodavatele (např. 314.611), jinak D předkontace.
        $draw = $this->ruleCode($supplierId, $ruleKey, 'credit', '314');
        $draw = $this->advancePaid()->forVatDocument(
            $supplierId,
            $purchaseInvoiceId,
            $draw,
            $ruleKey === AdvancePaidAccount::VAT_DOCUMENT_RULE
                ? $draw
                : $this->ruleCode($supplierId, AdvancePaidAccount::VAT_DOCUMENT_RULE, 'credit', '314'),
        );
        if ($ruleKey === AdvancePaidAccount::VAT_DOCUMENT_RULE && !empty($pi['parent_purchase_invoice_id'])) {
            $draw = OpeningBalanceDocuments::importedAccount($this->db->pdo(), $supplierId, 'purchase_invoice', (int) $pi['parent_purchase_invoice_id'])['account_code'] ?? $draw;
        }
        $cc = $opts['cost_center'] ?? null;
        $lines = [];
        foreach ($amounts as $code => $amount) {
            $drawLine = $this->line($draw, self::sideBySign($amount, 'credit', false), abs($amount), $cc);
            $vatLine = $this->line((string) $code, self::sideBySign($amount, 'debit', false), abs($amount), $cc);
            array_push($lines, $vatLine, $drawLine);
        }
        return count($amounts) > 1 ? PairGroups::consecutive($lines, 'advance_vat') : $lines;
    }

    /**
     * §DM — váhy pro rozpad nákladové strany na účty podle `expense_kind` položek.
     *
     * Vrací `účet => váha` (CZK, se znaménkem), nebo NULL když se rozpad dělat NEMÁ:
     *   - žádná položka není klasifikovaná (NULL u všech) → dosavadní jedna noha,
     *   - doklad nemá položky,
     *   - |Σ vah| ≈ 0 → podíly by byly nesmysl (dělení nulou) → radši jedna noha.
     *
     * Neklasifikované položky na částečně klasifikovaném dokladu padnou na `$defaultAccount`
     * (dnešní chování: 518, resp. 042 u hlavičkového DHM), takže rozpad vždy pokryje celý základ.
     *
     * Váha = podíl položky na TÉ ČÁSTCE, která se rozpadá — proto se počítá podle větve DPH:
     *   full/RC        → základ
     *   none           → základ + celá daň (daň se kapitalizuje do nákladu)
     *   proportional   → základ + neuplatnitelná část daně
     * Jinak by se u položek s různou sazbou rozpad rozešel s poměrem, který větev účtuje.
     *
     * @return array<string,float>|null
     */
    private function purchaseExpenseWeights(
        int $supplierId,
        int $purchaseInvoiceId,
        float $rate,
        bool $isRc,
        string $vatDeduction,
        float $pct,
        string $defaultAccount,
        bool $taxDeductible,
        string $entryDate,
        bool $currentRead,
        array $itemOverrides = [],
        bool $isFixedAsset = false,
        array $deductionItemIds = [],
        array $stockItems = [],
        ?array &$itemBreakdown = null,
        ?string $documentDebitOverride = null,
    ): ?array {
        $suggestions = $this->expenseClassification->suggestForInvoice($supplierId, $purchaseInvoiceId, $entryDate, $currentRead);
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, description, vat_rate_snapshot, expense_kind, expense_account_code, posting_rule_key,
                    expense_classification_source, total_without_vat, total_vat, stock_item_id, is_fixed_asset
               FROM purchase_invoice_items
              WHERE purchase_invoice_id = ? AND ' . InvoiceItemKind::sqlAmountLine()
        );
        $stmt->execute([$purchaseInvoiceId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // Odpočet zálohy není nákupem ničeho: jeho základ se do nákladu vrací výš a rozdělí
        // se podle skutečných položek (zrcadlo revenueWeights na vydané straně).
        if ($deductionItemIds !== []) {
            $items = array_values(array_filter(
                $items,
                static fn (array $r): bool => !in_array((int) $r['id'], $deductionItemIds, true),
            ));
        }
        if ($items === []) {
            return null;
        }
        // Výchozí nákladový účet produktu > kategorie (F1) — až za účtem položky a druhem výdaje.
        // Pořízení dlouhodobého majetku (hlavička nebo položka is_fixed_asset) jde na 042 /
        // účet majetku: výchozí nákladový účet karty (stroj vedený na skladě s 501) by
        // investici poslal do nákladů, proto se tam vrstva produktu nepoužije.
        $productAccounts = $isFixedAsset ? [] : $this->productDefaults()->accountsFor(
            $supplierId,
            array_map(static fn (array $r): int => !empty($r['is_fixed_asset']) ? 0 : (int) ($r['stock_item_id'] ?? 0), $items),
        );

        // Slevový řádek nemá vlastní účet: jde na účty zlevněných položek (SSOT
        // PurchaseDiscountAllocation, tentýž rozpad používá evidence drobného majetku).
        $discounts = PurchaseDiscountAllocation::forStockPosting($this->db->pdo(), $supplierId, $purchaseInvoiceId, $items, $stockItems !== []);

        $serviceAccounts = $isFixedAsset ? [] : $this->serviceCostAccounts($supplierId, $purchaseInvoiceId, $entryDate);

        $anyClassified = false;
        $weights = [];
        $itemAccounts = [];
        $itemWeights = [];
        foreach ($items as $row) {
            $kindValue = $row['expense_kind'] !== null ? (string) $row['expense_kind'] : null;
            $override = trim((string) ($row['expense_account_code'] ?? ''));
            // Předkontace řádku doplní účet MD, který řádek sám nemá; ruční účet má přednost.
            $override = $override === ''
                ? $this->itemPosting()->ruleItemAccount($supplierId, $row['posting_rule_key'] ?? null, 'purchase')
                : $override;

            $approved = $itemOverrides[(int) $row['id']] ?? null;
            if (is_array($approved)) {
                $approvedKind = ExpenseKind::tryFromNullable((string) ($approved['expense_kind'] ?? ''));
                if ($approvedKind !== null) {
                    $kindValue = $approvedKind->value;
                }
                $approvedAccount = trim((string) ($approved['expense_account_code'] ?? ''));
                $override = $approvedAccount === '' ? null : $approvedAccount;
            }
            // Služba SVJ v rozvahovém profilu jde na 315.2xx bez ohledu na druh výdaje i návrh
            // klasifikátoru; přebije ji jen účet, který účetní zadala na položce sama.
            $rowId = (int) $row['id'];
            $stock = $stockItems[$rowId] ?? null;
            if ($stock !== null) {
                $explicit = $approved !== null || !empty($row['posting_rule_key'])
                    || empty($row['expense_classification_source']);
                $requested = $explicit ? $override : null;
                if ($requested !== null && $requested !== $stock['account_code'] && $requested !== $stock['synthetic']) {
                    throw new PostingException('stock_acquisition_conflict', 'Účet pořízení položky ' . $row['description']
                        . ' určuje skladová předkontace. Upravte kolidující účet položky.', 422);
                }
                $itemAccounts[$rowId] = $stock['account_code'];
                continue;
            }

            $serviceAccount = $override === null ? ($serviceAccounts[$rowId] ?? null) : null;
            if ($serviceAccount !== null) {
                $override = $serviceAccount;
            }

            // Náhled i samotné zaúčtování musí použít jistý návrh stejně jako auto-post,
            // ale bez zápisu do dokladu. Ruční volba účetní (účet i samotný druh) má vždy
            // přednost — stejné pravidlo jako zápis automatu (ExpenseAutoClassifier).
            $suggestion = $suggestions[(int) $row['id']] ?? null;
            $manual = ExpenseAutoClassifier::isManualClassification(
                $row['expense_kind'] !== null ? (string) $row['expense_kind'] : null,
                $override,
                $row['expense_classification_source'] !== null ? (string) $row['expense_classification_source'] : null,
            );
            if ($approved === null && $serviceAccount === null && !$manual && $suggestion !== null && !empty($suggestion['auto'])) {
                $kindValue = (string) $suggestion['expense_kind'];
                $suggestedAccount = trim((string) ($suggestion['expense_account_code'] ?? ''));
                $override = $suggestedAccount === '' ? null : $suggestedAccount;
            }
            $kind = ExpenseKind::tryFromNullable($kindValue);

            // Dvě různé osy: `expense_kind` = CO to je (evidence, sestavy, práh §26/2),
            // `expense_account_code` = KAM to jde. Pojistné je druhem SLUŽBA, ale vyhláška
            // 500/2002 ho řadí na 548 (F.5. Jiné provozní náklady), ne na 518 (A.3. Služby).
            // Účet na řádku proto přebíjí odvození z druhu.
            $productAccount = $productAccounts[(int) ($row['stock_item_id'] ?? 0)]['expense']['code'] ?? null;
            if ($override !== null || $kind !== null || $productAccount !== null) {
                $anyClassified = true;   // adresný účet (i z produktu) je klasifikace sám o sobě
            }
            $account = match (true) {
                $documentDebitOverride !== null => $documentDebitOverride,
                $override !== null => $this->validatePurchaseDebitOverride($supplierId, $override, $entryDate, $currentRead),
                $kind !== null => $this->accountForExpenseKind($supplierId, $kind),
                $productAccount !== null => $this->validatePurchaseDebitOverride(
                    $supplierId,
                    $this->validateItemAccount($supplierId, $productAccount, ProductPostingDefaults::KIND_EXPENSE, $entryDate, $currentRead),
                    $entryDate,
                    $currentRead,
                ),
                default => $defaultAccount,
            };
            if (!$taxDeductible && $serviceAccount === null) {
                $account = $this->nonDeductibleExpenseAccount($supplierId, $account, $entryDate, $currentRead);
            }

            $net = round((float) $row['total_without_vat'] * $rate, 2);
            $vat = round((float) $row['total_vat'] * $rate, 2);
            $w = $isRc ? $net : self::purchaseItemCost($net, $vat, $vatDeduction, $pct);
            $itemAccounts[(int) $row['id']] = $account;
            $itemWeights[(int) $row['id']] = $w;
        }

        if ($itemBreakdown !== null) {
            $itemBreakdown = ['accounts' => $itemAccounts, 'discounts' => $discounts];
        }
        foreach ($itemAccounts as $itemId => $account) {
            $shares = $discounts[$itemId] ?? null;
            if ($shares === null) {
                $weights[$account] = round(($weights[$account] ?? 0.0) + ($itemWeights[$itemId] ?? 0.0), 2);
                continue;
            }
            // Váha slevy se rozdělí na účty cílových položek; do stopy řádku (dimenze)
            // jde účet té, na kterou připadá největší díl.
            $main = null;
            foreach ($shares as $targetId => $share) {
                $targetAccount = $itemAccounts[$targetId];
                $weights[$targetAccount] = round(($weights[$targetAccount] ?? 0.0) + ($itemWeights[$itemId] ?? 0.0) * $share, 2);
                if ($main === null || $share > $shares[$main]) {
                    $main = $targetId;
                }
            }
            $itemAccounts[$itemId] = $itemAccounts[$main];
        }
        foreach ($itemAccounts as $itemId => $account) {
            $this->itemAccountTrace['purchase_invoice|' . $purchaseInvoiceId][$itemId] = $account;
        }

        if (!$anyClassified) {
            return null;
        }
        if (count($weights) === 1) {
            // Všechno na jeden účet → rozpad by vyrobil tutéž jedinou nohu, jen oklikou.
            // Vracíme váhy i tak: účet z klasifikace se MUSÍ prosadit proti $defaultAccount.
            return $weights;
        }
        if (abs(array_sum($weights)) < 0.005) {
            return null;
        }
        return $weights;
    }

    /** Účet pro druh výdaje — z `posting_rules` (tenant si ho může přesměrovat), ne natvrdo. */
    /** @return array<int,string> id položky => účet 315.2xx služby SVJ v rozvahovém profilu */
    private function serviceCostAccounts(int $supplierId, int $purchaseInvoiceId, string $entryDate): array
    {
        $policy = new \MyInvoice\Service\Property\Services\ServiceCostAccountPolicy($this->db);
        if (!$policy->appliesTo($supplierId, $entryDate)) {
            return [];
        }
        $dims = [];
        foreach ($this->dimensionStamper()->itemDimensions($supplierId, 'purchase_invoice', $purchaseInvoiceId) as $itemId => $line) {
            $dims[(int) $itemId] = (array) ($line['dimensions'] ?? []);
        }
        return $policy->forItems($supplierId, $entryDate, $dims);
    }

    private function accountForExpenseKind(int $supplierId, ExpenseKind $kind): string
    {
        $rule = $this->rules->resolve($supplierId, $kind->ruleKey());
        return (string) ($rule['debit_account_code'] ?? $kind->fallbackAccount());
    }

    /**
     * Váhy pro rozpad VÝNOSOVÉ strany podle vazby položek na karty majetku (migrace 1177).
     * Zrcadlo {@see purchaseExpenseWeights}, jen klasifikace není enum druhu, ale vazba na
     * kartu — z ní plyne účet:
     *
     *   asset_id       → 641 (tržba z prodeje dlouhodobého majetku, rule asset.sale.revenue)
     *   small_asset_id → 642 (tržba z prodeje materiálu — drobný majetek se pořízením
     *                    zaúčtoval na 501, nikdy nebyl na 02x, takže 641 mu nepatří)
     *   účet položky / produktu / kategorie (F1, migrace 1948) → ten účet
     *   bez vazby      → $defaultAccount (hlavičkový revenue_rule_key, default 602)
     *
     * Vrací NULL, když doklad nemá položky nebo žádná položka není navázaná.
     *
     * SLEVOVÉ ŘÁDKY (item_kind='discount') se generují z hlavičky po sazbě DPH a kódu
     * a rozpouštějí se poměrně do zlevněných položek téže sazby ({@see IssuedDiscountAllocation},
     * zrcadlo {@see PurchaseDiscountAllocation}) — sleva tak snižuje výnos na účtu, kam šlo
     * zlevněné zboží, ne předkontaci dokladu.
     *
     * @param list<int> $excludeItemIds odpočtové řádky § 37a (viz {@see advanceDeduction})
     * @return array<string,float>|null
     */
    private function revenueWeights(int $supplierId, int $invoiceId, float $rate, string $defaultAccount, string $entryDate, bool $currentRead, array $excludeItemIds = []): ?array
    {
        $items = $this->issuedItemRows($supplierId, $invoiceId);
        if ($items === []) {
            return null;
        }

        $items = array_values(array_filter(
            $items,
            static fn (array $row): bool => !in_array((int) $row['id'], $excludeItemIds, true),
        ));
        [$itemAccounts, $weights, $anyClassified] = $this->issuedItemAccountsAndWeights($supplierId, $items, $rate, $defaultAccount, $entryDate, $currentRead);
        foreach ($itemAccounts as $itemId => $account) {
            $this->itemAccountTrace['invoice|' . $invoiceId][$itemId] = $account;
        }

        return $anyClassified ? $weights : null;
    }

    /**
     * Účet a váha každé položky vydané faktury. Slevový řádek z hlavičky bez vlastního
     * účtu se rozpustí poměrně do zlevněných položek ({@see IssuedDiscountAllocation}) —
     * jeho váha jde na jejich účty a do stopy (dimenze) dostane účet té s největším dílem.
     *
     * @param list<array<string,mixed>> $items z {@see issuedItemRows()}
     * @return array{0:array<int,string>, 1:array<string,float>, 2:bool} položka => účet, účet => váha, je něco klasifikované
     */
    private function issuedItemAccountsAndWeights(int $supplierId, array $items, float $rate, string $defaultAccount, string $entryDate, bool $currentRead): array
    {
        $anyClassified = false;
        $itemAccounts = [];
        $itemWeights = [];
        foreach ($items as $row) {
            $anyClassified = $anyClassified || $row['asset_id'] !== null || $row['small_asset_id'] !== null
                || $row['item_revenue_account'] !== null || self::isVoucherAdvanceItem($row);
            $itemAccounts[(int) $row['id']] = $this->issuedItemRevenueAccount($supplierId, $row, $defaultAccount, $entryDate, $currentRead);
            $itemWeights[(int) $row['id']] = IssuedCzkAmounts::itemBase($row, $rate);
        }
        $discounts = IssuedDiscountAllocation::allocate(array_values(array_filter(
            $items,
            static fn (array $row): bool => ($row['item_kind'] ?? 'standard') !== 'discount' || $row['item_revenue_account'] === null,
        )));
        $splitZero = $discounts !== [] && self::cents(array_sum($itemWeights)) === 0;
        $precision = $splitZero ? 10 : 2;
        $weights = [];
        foreach ($itemAccounts as $itemId => $account) {
            $shares = $discounts[$itemId] ?? null;
            if ($shares === null) {
                $weights[$account] = round(($weights[$account] ?? 0.0) + $itemWeights[$itemId], $precision);
                continue;
            }
            $main = null;
            foreach ($shares as $targetId => $share) {
                $target = $itemAccounts[$targetId];
                $weights[$target] = round(($weights[$target] ?? 0.0) + $itemWeights[$itemId] * $share, $precision);
                if ($main === null || $share > $shares[$main]) {
                    $main = $targetId;
                }
            }
            $itemAccounts[$itemId] = $itemAccounts[$main];
        }
        if ($splitZero) {
            $weights = array_map(static fn (float $weight): float => round($weight, 2), $weights);
            $residual = self::cents(array_sum($weights));
            if ($residual !== 0) {
                $absolute = array_map('abs', $weights);
                $largest = array_search(max($absolute), $absolute, true);
                $weights[$largest] = round($weights[$largest] - $residual / 100, 2);
            }
        }
        return [$itemAccounts, $weights, $anyClassified];
    }

    /** @param array<string,mixed> $inv */
    private static function issuedHeaderRuleKey(array $inv): string
    {
        return ($inv['revenue_rule_key'] ?? null) !== null && (string) $inv['revenue_rule_key'] !== ''
            ? (string) $inv['revenue_rule_key']
            : self::DEFAULT_ISSUED_RULE_KEY;
    }

    /**
     * Výnosový účet řádku vydané faktury: asset_id → 641, small_asset_id → 642, účet
     * položky > produktu > kategorie ({@see issuedItemRows()}), jinak $defaultAccount.
     * asset_id má přednost — kdyby řádek nesl obojí (aplikační invariant to zakazuje,
     * CHECK ho kvůli FK ON DELETE SET NULL vynutit nejde), rozhodne dražší majetek.
     *
     * @param array{asset_id:mixed,small_asset_id:mixed,item_revenue_account:?string} $item
     */
    private function issuedItemRevenueAccount(int $supplierId, array $item, string $defaultAccount, string $entryDate, bool $currentRead): string
    {
        if ($item['asset_id'] !== null) {
            return $this->ruleCode($supplierId, 'asset.sale.revenue', 'credit', '641');
        }
        if ($item['small_asset_id'] !== null) {
            return $this->ruleCode($supplierId, 'small_asset.sale.revenue', 'credit', '642');
        }
        if (self::isVoucherAdvanceItem($item)) {
            return $this->voucherAdvanceAccount($supplierId);
        }
        if ($item['item_revenue_account'] !== null) {
            if (in_array($item['item_revenue_source'] ?? null, ['item', 'rule'], true)) {
                try {
                    return (string) $this->productDefaults()->validateIssuedItemAccount($supplierId, (string) $item['item_revenue_account'], $entryDate, $currentRead);
                } catch (\InvalidArgumentException $e) {
                    throw new PostingException('invalid_item_account', $e->getMessage(), 422);
                }
            }
            return $this->validateItemAccount($supplierId, (string) $item['item_revenue_account'], ProductPostingDefaults::KIND_REVENUE, $entryDate, $currentRead);
        }
        return $defaultAccount;
    }

    /**
     * Položky vydané faktury s účtem z položky, jinak z produktu a jeho kategorie, jinak
     * z pravidel výnosů (`item_revenue_account`, NULL = předkontace dokladu).
     *
     * Pravidla výnosů ({@see RevenueRuleMatcher}) jdou až za produktem: karta je konkrétní
     * nastavení, pravidlo podle sazby nebo textu obecné. Importovaná položka bez karty
     * dostane účet z pravidla už při importu a nese ho jako účet položky; tady pravidla
     * doplní položky, které účet nemají (doklady starší než pravidlo, ruční doklady).
     * Slevový, textový řádek ani prodej majetku pravidlo nebere.
     *
     * @return list<array<string,mixed>>
     */
    private function issuedItemRows(int $supplierId, int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ii.id, ii.small_asset_id, ii.asset_id, ii.total_without_vat, ii.revenue_account_code, ii.posting_rule_key, ii.stock_item_id,
                    ii.item_kind, ii.vat_rate_id, ii.vat_classification_code, ii.description, ii.seller_item_code,
                    ii.vat_rate_snapshot, ii.total_vat, ii.import_tax_base_czk, si.eet_item_kind
               FROM invoice_items ii
          LEFT JOIN stock_items si ON si.id = ii.stock_item_id AND si.supplier_id = ?
              WHERE ii.invoice_id = ?'
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $products = $this->productDefaults()->accountsFor(
            $supplierId,
            array_map(static fn (array $r): int => (int) ($r['stock_item_id'] ?? 0), $items),
        );
        $unresolved = [];
        foreach ($items as $i => $row) {
            // Předkontace řádku doplní účet Dal, který řádek sám nemá; ruční účet má přednost.
            $own = ProductPostingDefaults::code($row['revenue_account_code'] ?? null)
                ?? $this->itemPosting()->ruleItemAccount($supplierId, $row['posting_rule_key'] ?? null, 'sale');
            $product = $products[(int) ($row['stock_item_id'] ?? 0)]['revenue']['code'] ?? null;
            $items[$i]['item_revenue_account'] = $own ?? $product;
            $items[$i]['item_revenue_source'] = $own !== null ? 'item' : ($product !== null ? 'product' : null);
            if ($own === null && $product === null && ($row['item_kind'] ?? 'standard') === 'standard'
                && $row['asset_id'] === null && $row['small_asset_id'] === null && !self::isVoucherAdvanceItem($row)) {
                $unresolved[$i] = $row;
            }
        }
        foreach ($this->revenueRules()->match($supplierId, $unresolved) as $i => $hit) {
            $items[$i]['item_revenue_account'] = $hit['account'];
            $items[$i]['item_revenue_source'] = 'rule';
        }
        return $items;
    }

    private function revenueRules(): RevenueRuleMatcher
    {
        return $this->revenueRules ??= new RevenueRuleMatcher($this->db);
    }

    /**
     * Účet z položky, produktu nebo kategorie se ověří i při zaúčtování: od uložení
     * karty mohl z rozvrhu zmizet nebo být deaktivován. Chyba je hlasitá, ne tichý
     * návrat na předkontaci.
     *
     * @param ProductPostingDefaults::KIND_* $kind
     */
    private function validateItemAccount(int $supplierId, string $code, string $kind, ?string $entryDate = null, bool $currentRead = false): string
    {
        try {
            return (string) $this->productDefaults()->validateAccount($supplierId, $code, $kind, $entryDate, $currentRead);
        } catch (\InvalidArgumentException $e) {
            throw new PostingException('invalid_item_account', $e->getMessage(), 422);
        }
    }

    private function productDefaults(): ProductPostingDefaults
    {
        return $this->productDefaults ??= new ProductPostingDefaults($this->db);
    }

    /**
     * Kurz a výnosové účty řádků vydané faktury tak, jak je zaúčtuje {@see buildFromInvoice}
     * bez explicitní předkontace. Pro uzávěrku (časové rozlišení výnosů 384), která musí
     * odložit výnos z téhož účtu, na který ho faktura zaúčtovala.
     *
     * @return array{rate:float, accounts:array<int,string>}
     */
    public function issuedItemRevenueAccounts(int $supplierId, int $invoiceId, ?string $entryDate = null, bool $currentRead = false): array
    {
        $inv = $this->fetchDocHeader('invoices', $supplierId, $invoiceId);
        if ($inv === null) {
            throw new PostingException('entry_not_found', 'Vydaná faktura #' . $invoiceId . ' neexistuje.', 404);
        }
        $entryDate = self::documentPostingDate($inv, $entryDate ?? $this->sourcePostingDate($supplierId, 'invoice', $invoiceId, $currentRead));
        $rule = $this->rules->resolve($supplierId, self::issuedHeaderRuleKey($inv));
        $default = (string) ($rule['credit_account_code'] ?? '602');
        $rate = $this->fxRate($inv);
        [$accounts] = $this->issuedItemAccountsAndWeights($supplierId, $this->issuedItemRows($supplierId, $invoiceId), $rate, $default, $entryDate, $currentRead);
        return ['rate' => $rate, 'accounts' => $accounts];
    }

    /**
     * Nákladové účty řádků přijaté faktury tak, jak je zaúčtuje {@see buildFromPurchaseInvoice}
     * bez ručního přebití účtu: účet položky > druh výdaje (i jistý automatický návrh) >
     * produkt > kategorie > předkontace, nedaňová analytika, sleva na účtu zlevněné položky.
     * SSOT pro uzávěrku (časové rozlišení nákladů 381), která musí odložit náklad z téhož
     * účtu, na který ho faktura zaúčtovala.
     *
     * @return array<int,string> id položky => kód účtu
     */
    public function purchaseItemExpenseAccounts(int $supplierId, int $purchaseInvoiceId, ?string $entryDate = null, bool $currentRead = false): array
    {
        $pi = $this->fetchDocHeader('purchase_invoices', $supplierId, $purchaseInvoiceId);
        if ($pi === null) {
            throw new PostingException('entry_not_found', 'Přijatá faktura #' . $purchaseInvoiceId . ' neexistuje.', 404);
        }
        $entryDate = self::documentPostingDate($pi, $entryDate ?? $this->sourcePostingDate($supplierId, 'purchase_invoice', $purchaseInvoiceId, $currentRead));
        $isFixedAsset = (bool) ($pi['is_fixed_asset'] ?? false);
        $taxDeductible = (bool) ($pi['tax_deductible'] ?? true);
        $rule = $this->rules->resolve($supplierId, $isFixedAsset ? self::DEFAULT_RECEIVED_ASSET_RULE_KEY : self::DEFAULT_RECEIVED_RULE_KEY);
        $expense = $rule['debit_account_code'] ?? ($isFixedAsset ? '042' : '518');
        if (!$taxDeductible) {
            $expense = $this->nonDeductibleExpenseAccount($supplierId, $expense, $entryDate, $currentRead);
        }
        $stockItems = $this->purchaseStockAccounts($supplierId, $purchaseInvoiceId, $entryDate, $currentRead);
        $key = 'purchase_invoice|' . $purchaseInvoiceId;
        unset($this->itemAccountTrace[$key]);
        $this->purchaseExpenseWeights(
            $supplierId,
            $purchaseInvoiceId,
            $this->fxRate($pi),
            (bool) $pi['reverse_charge'],
            $this->effectivePurchaseVatDeduction($supplierId, $pi),
            max(0.0, min(100.0, (float) ($pi['vat_deduction_percent'] ?? 100))) / 100.0,
            $expense,
            $taxDeductible,
            $entryDate,
            $currentRead,
            [],
            $isFixedAsset,
            [],
            $stockItems,
        );
        $accounts = $this->itemAccountTrace[$key] ?? [];
        unset($this->itemAccountTrace[$key]);
        return $accounts;
    }

    /** @return array<int,array{account_code:string,amount:float,stock_item_id:int}> */
    public function purchaseStockAcquisitionItems(int $supplierId, int $purchaseInvoiceId, ?string $entryDate = null, bool $preferPosted = true): array
    {
        $currentRead = $this->db->pdo()->inTransaction();
        $entryDate ??= $this->sourcePostingDate($supplierId, 'purchase_invoice', $purchaseInvoiceId, $currentRead);
        if ($preferPosted && $entryDate !== null) {
            $posted = (new StockAcquisitionInvoiceRows($this->db, new StockUnitConverter($this->db)))
                ->posted($supplierId, $purchaseInvoiceId, $entryDate);
            if ($posted !== []) {
                return $posted;
            }
        }
        $items = [];
        $saldo = null;
        $this->buildFromPurchaseInvoice(
            $supplierId, $purchaseInvoiceId, ['entry_date' => $entryDate, 'current_read' => $currentRead], $saldo, $items,
        );
        return $items;
    }

    public function stockAcquisitionAccountCode(int $supplierId, string $type, string $date, bool $currentRead): string
    {
        $synthetic = match ($type) {
            'material' => '111',
            'goods' => '131',
            default => throw new PostingException('stock_acquisition_conflict', 'Nakupované hotové výrobky přiřaďte ke kartě zboží.', 422),
        };
        $code = $this->ruleCode($supplierId, 'stock.a.receipt.' . $type, 'credit', $synthetic);
        if ($code !== $synthetic && !str_starts_with($code, $synthetic . '.')) {
            throw new PostingException('stock_acquisition_conflict', 'Účet pořízení ve skladové předkontaci musí patřit pod účet ' . $synthetic . '.', 422);
        }
        $map = $this->singleAnalyticMap($supplierId, $date, $currentRead);
        return $map[$code] ?? $code;
    }

    /** @return array<int,float> */
    public function purchaseCostsAfterDiscounts(int $supplierId, int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT l.id, l.description, l.expense_kind, l.expense_account_code, l.vat_rate_snapshot, l.total_without_vat
               FROM purchase_invoices p JOIN purchase_invoice_items l ON l.purchase_invoice_id = p.id
              WHERE p.supplier_id = ? AND p.id = ? AND ' . InvoiceItemKind::sqlAmountLine('l') . '
              ORDER BY l.order_index, l.id'
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $date = $this->sourcePostingDate($supplierId, 'purchase_invoice', $invoiceId, $this->db->pdo()->inTransaction())
            ?? self::documentPostingDate($this->fetchDocHeader('purchase_invoices', $supplierId, $invoiceId) ?? []);
        $stockItems = $this->purchaseStockAccounts($supplierId, $invoiceId, $date, $this->db->pdo()->inTransaction());
        $discounts = PurchaseDiscountAllocation::forStockPosting($this->db->pdo(), $supplierId, $invoiceId, $rows, $stockItems !== []);
        return $this->applyPurchaseDiscountAmounts($this->purchaseItemCostsCzk($supplierId, $invoiceId, sourceSelfTax: true), $discounts);
    }

    /** @return array<int,array{account_code:string,synthetic:string,stock_item_id:int}> */
    private function purchaseStockAccounts(int $supplierId, int $purchaseInvoiceId, string $entryDate, bool $currentRead): array
    {
        $pdo = $this->db->pdo();
        $methodA = StockAccountingMethod::isA($pdo, $supplierId, $entryDate, $currentRead);
        $direct = $pdo->prepare("SELECT l.id,l.stock_item_id,l.purchase_order_line_id,p.document_kind FROM purchase_invoice_items l
            JOIN purchase_invoices p ON p.id=l.purchase_invoice_id
            WHERE p.supplier_id=? AND p.id=? AND l.stock_direct_consumption=1");
        $direct->execute([$supplierId, $purchaseInvoiceId]);
        $directItems = [];
        foreach ($direct->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!$methodA || $row['document_kind'] !== 'invoice' || $row['purchase_order_line_id'] !== null
                || !\MyInvoice\Service\Stock\StockDirectConsumption::permitted($pdo, $supplierId, (int) $row['stock_item_id'], $entryDate)) {
                throw new PostingException('stock_direct_consumption_unavailable', 'Pro tuto položku není k datu účtování schválená přímá spotřeba.', 409);
            }
            $directItems[(int) $row['id']] = true;
        }
        if (!$methodA) return [];

        $stmt = $pdo->prepare(
            'SELECT l.id, l.description, l.expense_kind, p.is_fixed_asset OR l.is_fixed_asset AS is_fixed_asset,
                    l.stock_item_id AS invoice_stock_item_id, o.stock_item_id AS ordered_stock_item_id,
                    i.id AS stock_item_id, i.item_type
               FROM purchase_invoices p
               JOIN purchase_invoice_items l ON l.purchase_invoice_id = p.id
               LEFT JOIN purchase_order_lines o ON o.supplier_id = p.supplier_id AND o.id = l.purchase_order_line_id
               JOIN stock_items i ON i.supplier_id = p.supplier_id AND i.id = COALESCE(l.stock_item_id, o.stock_item_id)
              WHERE p.supplier_id = ? AND p.id = ? AND l.advance_purchase_invoice_id IS NULL
                AND i.item_type <> \'service\' AND ' . InvoiceItemKind::sqlAmountLine('l') . '
              ORDER BY l.order_index, l.id'
        );
        $stmt->execute([$supplierId, $purchaseInvoiceId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $lookup = [];
        $items = [];
        foreach ($rows as $row) {
            $type = (string) $row['item_type'];
            if (!in_array($type, ['goods', 'material'], true)) {
                throw new PostingException('stock_acquisition_conflict', 'Nakupované hotové výrobky přiřaďte ke kartě zboží. Položka: '
                    . $row['description'] . '.', 422);
            }
            if ($row['is_fixed_asset'] || $row['expense_kind'] === 'service'
                || ($row['invoice_stock_item_id'] !== null && $row['ordered_stock_item_id'] !== null
                    && (int) $row['invoice_stock_item_id'] !== (int) $row['ordered_stock_item_id'])) {
                throw new PostingException('stock_acquisition_conflict', 'Položka ' . $row['description']
                    . ' má rozporné označení zásoby, služby, majetku nebo skladové karty objednávky.', 422);
            }

            if (isset($directItems[(int) $row['id']])) {
                $items[(int) $row['id']] = ['account_code' => '501', 'synthetic' => '501', 'stock_item_id' => (int) $row['stock_item_id'], 'direct_consumption' => true];
                continue;
            }
            $synthetic = $type === 'material' ? '111' : '131';
            $code = $lookup[$type] ??= $this->stockAcquisitionAccountCode($supplierId, $type, $entryDate, $currentRead);
            $items[(int) $row['id']] = ['account_code' => $code, 'synthetic' => $synthetic, 'stock_item_id' => (int) $row['stock_item_id']];
        }
        return $items;
    }

    private function balancePurchaseAmounts(array &$amounts, float $total): void
    {
        $residual = self::cents($total) - self::cents(array_sum($amounts));
        if ($residual === 0 || $amounts === []) {
            return;
        }
        $ids = array_keys($amounts);
        usort($ids, static fn (int $a, int $b): int => abs($amounts[$b]) <=> abs($amounts[$a]));
        $amounts[$ids[0]] = round($amounts[$ids[0]] + $residual / 100, 2);
    }

    private function applyPurchaseDiscountAmounts(array $amounts, array $discounts): array
    {
        foreach ($discounts as $discountId => $shares) {
            foreach ($this->distribute($amounts[$discountId], $shares) as $id => $discount) {
                $amounts[$id] = round($amounts[$id] + $discount, 2);
            }
            unset($amounts[$discountId]);
        }
        return $amounts;
    }

    private function appendStockPurchaseExpenses(
        array &$lines, array $amounts, array $breakdown, array $stockItems, ?string $cc, ?array &$acquisitionItems,
    ): void {
        $amounts = $this->applyPurchaseDiscountAmounts($amounts, $breakdown['discounts']);
        $grouped = [];
        foreach ($amounts as $id => $amount) {
            $code = $breakdown['accounts'][$id];
            $grouped[$code] = round(($grouped[$code] ?? 0.0) + $amount, 2);
        }
        foreach ($stockItems as $id => $stock) {
            if (empty($stock['direct_consumption']) && array_key_exists($id, $amounts)) {
                $acquisitionItems[$id] = ['account_code' => $stock['account_code'], 'amount' => $amounts[$id], 'stock_item_id' => $stock['stock_item_id']];
            }
        }
        foreach ($grouped as $code => $amount) {
            if (self::cents($amount) !== 0) {
                $lines[] = $this->line((string) $code, $amount < 0 ? 'credit' : 'debit', abs($amount), $cc);
            }
        }
    }

    private function purchaseStockAllocationWeights(int $supplierId, int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT l.id, l.description, l.expense_kind, l.expense_account_code, l.vat_rate_snapshot, l.total_without_vat
               FROM purchase_invoices p JOIN purchase_invoice_items l ON l.purchase_invoice_id = p.id
              WHERE p.supplier_id = ? AND p.id = ? AND ' . InvoiceItemKind::sqlAmountLine('l') . '
              ORDER BY l.order_index, l.id'
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $byRate = [];
        foreach ($rows as $row) {
            $byRate[VatRateResolver::rateKey((float) $row['vat_rate_snapshot'])][(int) $row['id']] = (float) $row['total_without_vat'];
        }
        $discounts = PurchaseDiscountAllocation::allocate($rows);
        $rowRates = [];
        foreach ($byRate as $rate => $weights) {
            $rowRates += array_fill_keys(array_keys($weights), $rate);
        }
        foreach ($discounts as $discountId => $shares) {
            $discountRate = $rowRates[$discountId];
            foreach ($this->distribute($byRate[$discountRate][$discountId], $shares) as $id => $discount) {
                $byRate[$rowRates[$id]][$id] += $discount;
            }
            unset($byRate[$discountRate][$discountId]);
        }
        return $byRate;
    }

    /**
     * Účetní náklad položek přijaté faktury v Kč: základ a neodpočitatelná část daně, stejným
     * pravidlem jako zápis dokladu ({@see buildFromPurchaseInvoice}). Historický status plátce
     * čte {@see effectivePurchaseVatDeduction}, kurz je kurz dokladu. Daň z účetních alokací
     * a ze samovyměření se k položkám neváže, proto se rozdělí poměrem: alokace podle daně
     * položek, samovyměření podle základu jako rozpad nákladu v zápisu dokladu.
     *
     * SSOT pro časové rozlišení nákladů (381), které musí odložit tutéž hodnotu, kterou doklad
     * zaúčtoval. Haléřové dorovnání dokladu se do nákladu položky nepočítá.
     *
     * @return array<int,float> id položky => náklad v Kč
     */
    public function purchaseItemCostsCzk(int $supplierId, int $purchaseInvoiceId, bool $sourceSelfTax = false): array
    {
        $pi = $this->fetchDocHeader('purchase_invoices', $supplierId, $purchaseInvoiceId);
        if ($pi === null) {
            throw new PostingException('entry_not_found', 'Přijatá faktura #' . $purchaseInvoiceId . ' neexistuje.', 404);
        }
        $rate = $this->fxRate($pi);
        $vatDeduction = $this->effectivePurchaseVatDeduction($supplierId, $pi);
        $pct = max(0.0, min(100.0, (float) ($pi['vat_deduction_percent'] ?? 100))) / 100.0;

        $stmt = $this->db->pdo()->prepare(
            'SELECT id, total_without_vat, total_vat FROM purchase_invoice_items WHERE purchase_invoice_id = ? AND ' . InvoiceItemKind::sqlAmountLine()
        );
        $stmt->execute([$purchaseInvoiceId]);
        $nets = [];
        $vats = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $nets[(int) $row['id']] = round((float) $row['total_without_vat'] * $rate, 2);
            $vats[(int) $row['id']] = round((float) $row['total_vat'] * $rate, 2);
        }
        if ($nets === []) {
            return [];
        }

        if ((bool) ($pi['reverse_charge'] ?? false)) {
            if (!in_array($vatDeduction, ['none', 'proportional'], true)) {
                return $nets;
            }
            // Ocenění položek pro odklad nákladu je v uloženém znaménku položek (stejně jako
            // `prepaidExpenseNetCzk`), zápis dokladu ve znaménku evidence DPH. U dobropisu
            // s kladnými součty se proto daň z knihy vrací zpět do znaménka položek.
            $sign = VatLedgerService::purchaseDocumentSign((string) ($pi['document_kind'] ?? ''), (float) ($pi['total_with_vat'] ?? 0));
            $sourceRows = $sourceSelfTax ? [] : null;
            [, $vat, $selfAssessedVat] = $this->purchaseLedgerTotals($supplierId, $purchaseInvoiceId, $pi, $rate, $vatDeduction, $sourceRows);
            if ($sourceRows !== null) {
                $deductibleShare = $vatDeduction === 'proportional' ? $pct : 0.0;
                foreach ($nets as $itemId => $net) {
                    $nets[$itemId] = self::purchaseItemCost($net, $vats[$itemId], $vatDeduction, $pct);
                }
                foreach ($sourceRows as $row) {
                    $id = (int) ($row['line_id'] ?? 0);
                    if (($row['line_source'] ?? '') === 'purchase_item' && isset($nets[$id]) && VatLedgerService::isSelfAssessedRow($row)) {
                        $vatCzk = $sign * (float) $row['vat_czk'];
                        $nets[$id] = round($nets[$id] + $vatCzk - round($vatCzk * $deductibleShare, 2), 2);
                    }
                }
                return $nets;
            }
            [, , , $nonDeductibleVat] = self::reverseChargeVatSplit($sign * $vat, $sign * $selfAssessedVat, $vatDeduction, $pct);
            return $this->addDistributedVat($nets, $nonDeductibleVat, $nets);
        }

        // Stejná podmínka jako v zápisu: neplátci jde celá daň do nákladu bez ohledu na alokace.
        $allocations = $vatDeduction === 'none' && (string) ($pi['vat_deduction'] ?? 'full') !== 'none'
            ? []
            : $this->purchaseVatAllocations($supplierId, $purchaseInvoiceId);
        if ($allocations !== []) {
            $nonDeductibleVat = 0.0;
            foreach ($allocations as $allocation) {
                $vat = round((float) $allocation['vat_amount'] * $rate, 2);
                $nonDeductibleVat = round($nonDeductibleVat + $vat - self::allocationDeductibleVat($allocation, $vat), 2);
            }
            return $this->addDistributedVat($nets, $nonDeductibleVat, abs(array_sum($vats)) < 0.005 ? $nets : $vats);
        }

        $costs = [];
        foreach ($nets as $itemId => $net) {
            $costs[$itemId] = self::purchaseItemCost($net, $vats[$itemId], $vatDeduction, $pct);
        }
        return $costs;
    }

    /**
     * @param array<int,float> $nets
     * @param array<int,float> $weights
     * @return array<int,float>
     */
    private function addDistributedVat(array $nets, float $vat, array $weights): array
    {
        if (self::cents($vat) === 0) {
            return $nets;
        }
        foreach ($this->distribute($vat, $weights) as $itemId => $part) {
            $nets[$itemId] = round($nets[$itemId] + $part, 2);
        }
        return $nets;
    }

    /** Náklad položky bez samovyměření a účetních alokací: základ + neodpočitatelná část daně. */
    private static function purchaseItemCost(float $net, float $vat, string $vatDeduction, float $pct): float
    {
        return match ($vatDeduction) {
            'none' => round($net + $vat, 2),
            'proportional' => round($net + round($vat * (1.0 - $pct), 2), 2),
            default => $net,
        };
    }

    /**
     * Základ, daň a samovyměřená daň dokladu pro větev plného nároku a přenesení povinnosti.
     *
     * @param array<string,mixed> $pi
     * @return array{0:float,1:float,2:float,3:array,4:array}
     */
    private function purchaseLedgerTotals(
        int $supplierId, int $purchaseInvoiceId, array $pi, float $rate, string $vatDeduction, ?array &$sourceRows = null,
    ): array
    {
        // received_at do okna jen u ruční PF (received_at_source='manual'), kde ho
        // VatLedgerService zohledňuje v období odpočtu (§ 73/1/a) — jinak by scanner
        // minul řádek zařazený do pozdějšího roku (přelom roku, audit C6').
        $receivedAt = ((string) ($pi['received_at_source'] ?? '') === 'manual')
            ? ($pi['received_at'] !== null ? (string) $pi['received_at'] : null)
            : null;
        [$net, $vat, $selfAssessedVat, $vatByRate, $selfAssessedByRate] = $this->ledgerTotals(
            $supplierId,
            'purchase',
            $purchaseInvoiceId,
            (string) ($pi['tax_date'] ?? $pi['issue_date']),
            (string) $pi['issue_date'],
            $receivedAt,
            $sourceRows,
        );
        // Kniha DPH tuzemské řádky bez nároku vyřadí a u § 75 je zkrátí, samovyměření
        // ale nechá celé. Pro zápis je proto doklad z položek a z knihy jen samovyměřená daň.
        if ((bool) $pi['reverse_charge'] && in_array($vatDeduction, ['none', 'proportional'], true)) {
            [$net, $itemVat, $vatByRate] = $this->purchaseItemTotals($pi, $rate);
            $vat = round($itemVat + $selfAssessedVat, 2);
        }
        return [$net, $vat, $selfAssessedVat, $vatByRate, $selfAssessedByRate];
    }

    /**
     * Rozdělení daně dokladu s přenesením povinnosti podle nároku.
     *
     * @return array{0:float,1:float,2:float,3:float} daň dodavatele, odpočet ze samovyměření, odpočet z daně dodavatele, neodpočitatelná daň
     */
    private static function reverseChargeVatSplit(float $vat, float $selfAssessedVat, string $vatDeduction, float $pct): array
    {
        $supplierVat = round($vat - $selfAssessedVat, 2);
        $deductibleShare = match ($vatDeduction) {
            'none' => 0.0,
            'proportional' => $pct,
            default => 1.0,
        };
        $deductibleSelfAssessed = round($selfAssessedVat * $deductibleShare, 2);
        $deductibleSupplierVat = round($supplierVat * $deductibleShare, 2);
        $nonDeductibleVat = round($selfAssessedVat - $deductibleSelfAssessed + $supplierVat - $deductibleSupplierVat, 2);
        return [$supplierVat, $deductibleSelfAssessed, $deductibleSupplierVat, $nonDeductibleVat];
    }

    /** @param array<string,mixed> $allocation */
    private static function allocationDeductibleVat(array $allocation, float $vat): float
    {
        return match ((string) $allocation['vat_deduction']) {
            'none' => 0.0,
            'proportional' => round($vat * max(0.0, min(100.0, (float) $allocation['vat_deduction_percent'])) / 100, 2),
            default => $vat,
        };
    }

    /**
     * Strana řádku podle znaménka jeho částky vůči směru dokladu (#326). Směr dokladu
     * určuje znaménko celkové částky; řádek s opačným znaménkem (záporný základ u kladné
     * faktury, třeba vrácené zálohované obaly 0 % převáží zboží 21 %) patří na opačnou
     * stranu. Slepé abs() by ho zapsalo na normální stranu a zápis by se rozvážil
     * o dvojnásobek částky. Při shodném znaménku vrací `$normalSide` beze změny.
     *
     * @param 'debit'|'credit' $normalSide
     * @return 'debit'|'credit'
     */
    private static function sideBySign(float $amount, string $normalSide, bool $isCreditNote): string
    {
        if (self::cents($amount) === 0 || ($amount < 0.0) === $isCreditNote) {
            return $normalSide;
        }
        return $normalSide === 'debit' ? 'credit' : 'debit';
    }

    /**
     * Druhová strana dokladu (náklad u přijaté, výnos u vydané): buď jedna noha (dosud),
     * nebo rozpad dle vah z klasifikace položek.
     *
     * Σ rozpadu se MUSÍ rovnat $amount na haléř — $amount je autoritativní (u plného odpočtu
     * pochází z VatLedgerService, ne ze součtu položek). Proto se rozděluje $amount podle vah,
     * ne že by se sečetly položky: jinak by se 343 i 321 pohnuly a DPH by se rozešlo s podáním.
     *
     * @param list<array<string,mixed>> $lines
     * @param array<string,float>|null $weights
     */
    private function appendSplit(array &$lines, ?array $weights, string $account, string $side, float $amount, ?string $cc): void
    {
        if ($weights === null) {
            $lines[] = $this->line($account, $side, abs($amount), $cc);
            return;
        }
        foreach ($this->distribute($amount, $weights) as $code => $part) {
            if (self::cents($part) === 0) {
                continue;
            }
            // Skupina, která vyjde OPAČNÝM znaménkem než celek, patří na OPAČNOU stranu.
            // Reálný případ (Alza PF 105): monitor 34 919,26 → 501, ale řádky „Sleva na
            // dopravné" a „Služba Sleva" dají na 518 dohromady −100,00. Slepé abs() z toho
            // udělalo 518 MD 100,00 místo D — zápis se rozvážil o dvojnásobek (200,00)
            // a zaúčtování spadlo na assertBalanced.
            //
            // Porovnává se se ZNAMÉNKEM $amount, ne s nulou: u dobropisu je záporné všechno
            // a $side už je překlopená volajícím, takže pravidlo „záporné = opačná strana"
            // by tam otočilo úplně každý řádek.
            $flipped = ($part < 0) !== ($amount < 0);
            $lineSide = $flipped ? ($side === 'debit' ? 'credit' : 'debit') : $side;

            // (string): číslo účtu '501' je numerický string, takže ho PHP jako klíč pole
            // tiše přetypuje na int 501 (kdežto '042' kvůli nule zůstane stringem). Bez
            // přetypování sem přiteče int a line() spadne na TypeError.
            $lines[] = $this->line((string) $code, $lineSide, abs($part), $cc);
        }
    }

    /**
     * Rozdělí $total podle vah tak, aby Σ výsledku byla PŘESNĚ $total (v haléřích).
     *
     * Zaokrouhlovací zbytek dostane účet s největší absolutní vahou — největší nosič nejmíň
     * zkreslí. Bez tohoto kroku by Σ nohou nesedělo na základ a appendRounding by rozdíl
     * poslal na 548/648, tedy by se haléře tvářily jako provozní náklad.
     *
     * @param array<string,float> $weights
     * @return array<string,float>
     */
    private function distribute(float $total, array $weights): array
    {
        $sumW = array_sum($weights);
        if (abs($sumW) < 0.005) {
            return $weights === [] ? [] : [array_key_first($weights) => $total];
        }

        $totalCents = self::cents($total);
        $out = [];
        $assigned = 0;
        foreach ($weights as $code => $w) {
            $c = (int) round($totalCents * ($w / $sumW));
            $out[$code] = $c;
            $assigned += $c;
        }

        $residual = $totalCents - $assigned;
        if ($residual !== 0) {
            $biggest = array_key_first($weights);
            $max = -1.0;
            foreach ($weights as $code => $w) {
                if (abs($w) > $max) {
                    $max = abs($w);
                    $biggest = $code;
                }
            }
            $out[$biggest] += $residual;
        }

        return array_map(static fn(int $c): float => $c / 100, $out);
    }

    private function validatePurchaseDebitOverride(int $supplierId, string $code, string $entryDate, bool $currentRead): string
    {
        try {
            $code = (string) $this->productDefaults()->validateDocumentItemAccount($supplierId, $code, $entryDate, $currentRead);
        } catch (\InvalidArgumentException $e) {
            throw new PostingException('invalid_override', $e->getMessage(), 422);
        }
        if ($code === '') {
            throw new PostingException('invalid_override', 'Navržený účet nelze použít pro náklad přijaté faktury.', 422);
        }
        // Syntetika s analytikami se na náklad nepoužívá (klasifikátor zná jen „511").
        return $this->expenseClassification->analyticForExpenseAccount($supplierId, $code, $entryDate, $currentRead);
    }

    /**
     * Zachová věcný druh nákladu a přepne pouze jeho daňovou analytiku. Konkrétní
     * účet již označený jako nedaňový (např. 513/528/543) má vždy přednost.
     * Chybějící nebo uživatelem jinak klasifikovaná .990 analytika znamená bezpečný
     * fallback na původní účet; hlavička dokladu stále zajistí přičtení v DPFO/DPPO.
     */
    private function nonDeductibleExpenseAccount(int $supplierId, string $accountCode, string $entryDate, bool $currentRead): string
    {
        $cacheKey = $supplierId . '|' . $entryDate . '|' . $accountCode;
        if (!$currentRead && isset($this->nonDeductibleAccountCache[$cacheKey])) {
            return $this->nonDeductibleAccountCache[$cacheKey];
        }

        $candidate = ChartOfAccountsTemplate::nonDeductibleAnalyticFor($accountCode);
        if ($candidate === null || $candidate === $accountCode) {
            return $currentRead ? $accountCode : ($this->nonDeductibleAccountCache[$cacheKey] = $accountCode);
        }

        // Přednost má šablonová analytika (518.990). Když ji firma nemá aktivní, použije se
        // jiná aktivní nedaňová analytika téže syntetiky (např. 518.999), u více ta s nejnižším kódem.
        $stmt = $this->db->pdo()->prepare(
            "SELECT source.tax_deductibility AS source_tax_deductibility,
                    target.account_code AS target_account_code
               FROM " . \MyInvoice\Repository\AccountDefinitionRepository::relation($entryDate, $supplierId, $currentRead) . " source
          LEFT JOIN " . \MyInvoice\Repository\AccountDefinitionRepository::relation($entryDate, $supplierId, $currentRead) . " target
                 ON target.supplier_id = source.supplier_id
                AND (target.account_code = ? OR target.account_code LIKE CONCAT(?, '.%'))
                AND target.account_type = 'expense'
                AND target.tax_deductibility = 'non_deductible'
                AND target.is_active = 1
              WHERE source.supplier_id = ? AND source.account_code = ? AND source.is_active = 1
              ORDER BY target.account_code = ? DESC, target.account_code
              LIMIT 1"
        );
        $stmt->execute([$candidate, substr($candidate, 0, 3), $supplierId, $accountCode, $candidate]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (string) $row['source_tax_deductibility'] === 'non_deductible') {
            return $currentRead ? $accountCode : ($this->nonDeductibleAccountCache[$cacheKey] = $accountCode);
        }

        $target = $row['target_account_code'] !== null ? (string) $row['target_account_code'] : $accountCode;
        return $currentRead ? $target : ($this->nonDeductibleAccountCache[$cacheKey] = $target);
    }

    /**
     * @param array<string,mixed> $pi
     * @param list<array<string,mixed>> $allocations
     * @param array{cost_center?:?string} $opts
     * @return list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}>
     */
    private function buildAllocatedPurchaseInvoiceLines(
        int $supplierId, array $pi, array $allocations, array $opts, ?string &$documentSaldo, array $stockItems, ?array &$acquisitionItems,
    ): array
    {
        $entryDate = self::documentPostingDate($pi, isset($opts['entry_date']) ? (string) $opts['entry_date'] : null);
        $currentRead = (bool) ($opts['current_read'] ?? $this->db->pdo()->inTransaction());
        if ((bool) ($pi['reverse_charge'] ?? false)) {
            throw new PostingException(
                'rc_partial_deduction_unsupported',
                'Účetní alokace nelze automaticky zaúčtovat u reverse charge dokladu.',
            );
        }
        $rate = $this->fxRate($pi);
        $totalCzk = round((float) $pi['total_with_vat'] * $rate, 2);
        $isCreditNote = ((string) ($pi['document_kind'] ?? 'invoice') === 'credit_note') || $totalCzk < 0.0;
        $debitSide = $isCreditNote ? 'credit' : 'debit';
        $payableSide = $isCreditNote ? 'debit' : 'credit';
        $cc = $opts['cost_center'] ?? null;
        $lines = [];
        $allocatedCzk = 0.0;
        $inputAccounts = $this->vatPostingCodes($supplierId, 'input');
        $allocationWeights = $stockItems === [] ? [] : $this->purchaseStockAllocationWeights($supplierId, (int) $pi['id']);
        $stockAmounts = array_fill_keys(array_keys($stockItems), 0.0);
        $covered = [];

        // Alokace nesou znaménko tak, jak je zadal uživatel; dobropis s kladnými součty
        // dostane znaménko dokladu z evidence DPH stejně jako {@see purchaseItemTotals()}.
        $sign = VatLedgerService::purchaseDocumentSign((string) ($pi['document_kind'] ?? ''), (float) ($pi['total_with_vat'] ?? 0));
        foreach ($allocations as $allocation) {
            $base = round($sign * (float) $allocation['base_amount'] * $rate, 2);
            $vat = round($sign * (float) $allocation['vat_amount'] * $rate, 2);
            $deductibleVat = self::allocationDeductibleVat($allocation, $vat);
            $accountAmount = round($base + ($vat - $deductibleVat), 2);
            $key = VatRateResolver::rateKey((float) $allocation['vat_rate']);
            $expenseAmount = $accountAmount;
            $weights = $allocationWeights[$key] ?? [];
            if (array_intersect_key($weights, $stockItems) !== []) {
                if (abs(array_sum($weights)) < 0.005 && abs($accountAmount) >= 0.005
                    || (string) ($allocation['usage_type'] ?? '') === 'personal') {
                    throw new PostingException('stock_acquisition_conflict', 'Účetní alokaci DPH nelze jednoznačně přiřadit ke skladovému pořízení.', 422);
                }
                $covered += $weights;
                foreach (array_intersect_key($this->distribute($accountAmount, $weights), $stockItems) as $id => $part) {
                    $stockAmounts[$id] = round($stockAmounts[$id] + $part, 2);
                    $expenseAmount = round($expenseAmount - $part, 2);
                }
            }
            if ($expenseAmount !== 0.0) {
                $accountCode = (string) ($allocation['account_code'] ?? '');
                if ($accountCode === '') {
                    $accountCode = match ((string) ($allocation['usage_type'] ?? '')) {
                        'personal' => '355',
                        'non_deductible' => '513',
                        default => '518',
                    };
                }
                if (!(bool) ($pi['tax_deductible'] ?? true)
                    || (string) ($allocation['tax_treatment'] ?? '') === 'non_deductible') {
                    $accountCode = $this->nonDeductibleExpenseAccount($supplierId, $accountCode, $entryDate, $currentRead);
                }
                $lines[] = $this->line($accountCode, self::sideBySign($expenseAmount, $debitSide, $isCreditNote), abs($expenseAmount), $cc);
            }
            if ($deductibleVat !== 0.0) {
                $code = $inputAccounts['rates'][$key] ?? $inputAccounts['common'];
                $lines[] = $this->line($code, self::sideBySign($deductibleVat, $debitSide, $isCreditNote), abs($deductibleVat), $cc);
            }
            $allocatedCzk = round($allocatedCzk + $accountAmount + $deductibleVat, 2);
        }

        if ($stockItems !== []) {
            foreach ($allocationWeights as $weights) {
                foreach (array_diff_key(array_intersect_key($weights, $stockItems), $covered) as $weight) {
                    if ($weight !== 0.0) {
                        throw new PostingException('stock_acquisition_conflict', 'Účetní alokace DPH nepokrývají všechny sazby nakupovaných zásob.', 422);
                    }
                }
            }
            $stockAccounts = array_column($stockItems, 'account_code');
            $itemAccounts = array_combine(array_keys($stockItems), $stockAccounts);
            $this->itemAccountTrace['purchase_invoice|' . $pi['id']] = $itemAccounts;
            $this->appendStockPurchaseExpenses(
                $lines, $stockAmounts, ['accounts' => $itemAccounts, 'discounts' => []], $stockItems, $cc, $acquisitionItems,
            );
        }

        $rule = $this->rules->resolve($supplierId, self::DEFAULT_RECEIVED_RULE_KEY);
        $payable = $this->partnerSettlement()->purchasePayable(
            $supplierId,
            $pi,
            $this->itemCounterAccount($supplierId, 'purchase', (int) $pi['id'], $pi, $opts, $entryDate, $currentRead),
            fn (): bool => isset($opts['rule_key']) || $this->purchaseAdvanceOnSaldo($supplierId, $pi),
            fn (): string => $this->purchasePayable($supplierId, $pi, $rule, self::DEFAULT_RECEIVED_RULE_KEY),
            self::postedSaldoOpt($opts),
        );
        $lines[] = $this->withForeign($this->line($payable, $payableSide, abs($totalCzk), $cc), $pi, $rate);
        $this->appendRounding($lines, $supplierId, $totalCzk, $allocatedCzk, $cc, !$isCreditNote);
        $documentSaldo = $payable;
        $this->appendAdvanceSettlementPurchase($supplierId, $pi, $lines, $payable, $entryDate);
        return $lines;
    }

    /**
     * Závazek přijatého dokladu: účet z předkontace, u účtenky případně účet z nastavení
     * firmy ({@see PurchasePayableAccount::forPosting}). Výchozí závazek se bere
     * z výchozí předkontace téhož druhu dokladu, takže ruční předkontace s jiným
     * závazkem zůstává beze změny.
     *
     * @param array<string,mixed> $pi
     * @param array<string,mixed>|null $rule
     */
    private function purchasePayable(int $supplierId, array $pi, ?array $rule, string $defaultKey): string
    {
        $rulePayable = (string) ($rule['credit_account_code'] ?? PurchasePayableAccount::DEFAULT_PAYABLE);
        if ((string) ($pi['document_kind'] ?? '') !== 'receipt') {
            return $rulePayable;
        }
        $default = $this->rules->resolve($supplierId, $defaultKey);
        return (new PurchasePayableAccount($this->db))->forPosting(
            $supplierId,
            $pi,
            $rulePayable,
            (string) ($default['credit_account_code'] ?? PurchasePayableAccount::DEFAULT_PAYABLE),
        );
    }

    /**
     * Saldokontní účet zápisu, který volající před přeúčtováním stornuje
     * (`opts['posted_saldo_account']`, {@see PartnerSettlementAccount::postedSettlementAccount}).
     * Bez něj se uhrazený doklad drží účtu svého živého zápisu.
     *
     * @param array<string,mixed> $opts
     */
    private static function postedSaldoOpt(array $opts): ?string
    {
        $code = $opts['posted_saldo_account'] ?? null;
        return is_string($code) && $code !== '' ? $code : null;
    }

    private function partnerSettlement(): PartnerSettlementAccount
    {
        return $this->partnerSettlementAccount ??= new PartnerSettlementAccount($this->db, $this->rules);
    }

    /**
     * Zúčtovává přijatý doklad zálohu, kterou firma vede přímo na saldokontu (předkontace
     * zúčtování se stejnými účty)? Úhrada takové zálohy leží na závazku z předkontace,
     * doklad proto zůstává na něm, ne na účtu podle partnera.
     *
     * @param array<string,mixed> $pi
     */
    private function purchaseAdvanceOnSaldo(int $supplierId, array $pi): bool
    {
        $advance = (int) ($pi['advance_purchase_invoice_id'] ?? 0) > 0
            || (new PurchaseAdvanceLinks($this->db))->isMulti($supplierId, (int) $pi['id']);
        return $advance && $this->advanceSettlementAccounts($supplierId, 'purchase')['on_saldo'];
    }

    private function itemPosting(): ItemPostingAccounts
    {
        return $this->itemPosting ??= new ItemPostingAccounts($this->db, $this->rules);
    }

    /**
     * Protiúčet (závazek / pohledávka) zadaný na řádcích dokladu ({@see ItemPostingAccounts}).
     * NULL = řádky ho neurčují a platí předkontace dokladu, tedy dosavadní zápis beze změny.
     *
     * Explicitní `rule_key` od volajícího je pokyn pro celý doklad (ruční zaúčtování
     * s vybranou předkontací), proto protiúčet řádků přebíjí — stejně jako rozpad účtů.
     * U dokladu, který zúčtovává zálohu, určuje saldokonto pro celý doklad i zúčtování
     * jeho hlavičková předkontace.
     *
     * @param 'purchase'|'sale' $direction
     * @param array<string,mixed> $doc hlavička z {@see fetchDocHeader}
     * @param array<string,mixed> $opts
     */
    private function itemCounterAccount(int $supplierId, string $direction, int $docId, array $doc, array $opts, string $entryDate, bool $currentRead): ?string
    {
        if (isset($opts['rule_key'])) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            $direction === 'purchase'
                ? 'SELECT counter_account_code, posting_rule_key FROM purchase_invoice_items
                    WHERE purchase_invoice_id = ? AND (counter_account_code IS NOT NULL OR posting_rule_key IS NOT NULL)
                      AND ' . InvoiceItemKind::sqlAmountLine()
                : 'SELECT counter_account_code, posting_rule_key FROM invoice_items
                    WHERE invoice_id = ? AND (counter_account_code IS NOT NULL OR posting_rule_key IS NOT NULL)'
        );
        $stmt->execute([$docId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return null;
        }
        $counter = $this->itemPosting()->documentCounterAccount($supplierId, $rows, $direction, $entryDate, $currentRead);
        if ($counter === null) {
            return null;
        }
        $blocker = $this->counterAccountBlocker($supplierId, $direction, $docId, $doc);
        if ($blocker !== null) {
            throw $blocker;
        }

        return $counter;
    }

    /**
     * Proč doklad nemůže nést protiúčet na řádcích (null = může): doklad bez saldokonta
     * (DDKP, penále), nebo doklad, který zúčtovává zálohu. Jediné pravidlo pro zaúčtování
     * ({@see itemCounterAccount}) i pro přeúčtování saldokontního účtu
     * ({@see SettlementAccountRebook}), které nový účet ukládá právě do protiúčtu řádků.
     *
     * @param 'purchase'|'sale' $direction
     * @param array<string,mixed> $doc hlavička z {@see fetchDocHeader}
     */
    private function counterAccountBlocker(int $supplierId, string $direction, int $docId, array $doc): ?PostingException
    {
        $kind = $direction === 'purchase' ? (string) ($doc['document_kind'] ?? 'invoice') : (string) ($doc['invoice_type'] ?? 'invoice');
        if (in_array($kind, ['tax_document', 'penalty'], true)) {
            return new PostingException(
                'counter_account_not_applicable',
                'Doklad tohoto druhu nemá ' . ($direction === 'purchase' ? 'závazek' : 'pohledávku') . ', protiúčet na řádku u něj nelze použít.',
                422,
            );
        }
        $advance = $direction === 'purchase'
            ? (int) ($doc['advance_purchase_invoice_id'] ?? 0) > 0
                || (new PurchaseAdvanceLinks($this->db))->isMulti($supplierId, $docId)
            : $this->issuedSettlesProforma($supplierId, (int) ($doc['parent_invoice_id'] ?? 0));
        if ($advance) {
            return new PostingException(
                'counter_account_with_advance',
                'Doklad zúčtovává zálohu, protiúčet na řádku u něj nelze použít. Zaúčtujte ho s protiúčtem z předkontace dokladu.',
                422,
            );
        }
        return null;
    }

    /**
     * Veřejná podoba {@see counterAccountBlocker} pro doklad podle id.
     *
     * @param 'invoice'|'purchase_invoice' $sourceType
     */
    public function documentCounterAccountBlocker(int $supplierId, string $sourceType, int $docId): ?PostingException
    {
        $doc = $this->fetchDocHeader($sourceType === 'invoice' ? 'invoices' : 'purchase_invoices', $supplierId, $docId);
        if ($doc === null) {
            return new PostingException('entry_not_found', 'Doklad #' . $docId . ' neexistuje.', 404);
        }
        return $this->counterAccountBlocker($supplierId, $sourceType === 'invoice' ? 'sale' : 'purchase', $docId, $doc);
    }

    /**
     * Saldokontní účet dokladu (závazek přijatého, pohledávka vydaného), na který by doklad
     * šel, kdyby se teď zaúčtoval znovu z dokladu: týž výpočet jako zaúčtování
     * (`$documentSaldo` z {@see buildFromInvoice} / {@see buildFromPurchaseInvoice}).
     * NULL = doklad saldokonto nemá (penále, DDKP) nebo se z dokladu sestavit nedá.
     *
     * @param 'invoice'|'purchase_invoice' $sourceType
     */
    public function documentSettlementAccount(int $supplierId, string $sourceType, int $docId, bool $currentRead = false): ?string
    {
        $saldo = null;
        try {
            if ($sourceType === 'invoice') {
                $this->buildFromInvoice($supplierId, $docId, ['current_read' => $currentRead], $saldo);
            } else {
                $this->buildFromPurchaseInvoice($supplierId, $docId, ['current_read' => $currentRead], $saldo);
            }
        } catch (PostingException) {
            return null;
        }
        return $saldo === null ? null : $this->redirectedAccountCode($supplierId, $saldo, null, $currentRead);
    }

    /** Vydaná faktura navázaná na proformu (vyúčtování zálohy). Dobropis na fakturu sem nepatří. */
    private function issuedSettlesProforma(int $supplierId, int $parentId): bool
    {
        if ($parentId <= 0) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare('SELECT invoice_type FROM invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$parentId, $supplierId]);

        return $stmt->fetchColumn() === 'proforma';
    }

    /** @return list<array<string,mixed>> */
    private function purchaseVatAllocations(int $supplierId, int $purchaseInvoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT description, usage_type, vat_rate, base_amount, vat_amount,
                    total_amount, vat_deduction, vat_deduction_percent,
                    tax_treatment, account_code, vat_classification_code
               FROM purchase_invoice_vat_allocations
              WHERE supplier_id = ? AND purchase_invoice_id = ?
              ORDER BY order_index, id'
        );
        $stmt->execute([$supplierId, $purchaseInvoiceId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    // ── zálohový cyklus (zúčtování skutečně přijaté/zaplacené zálohy) ─────────

    /**
     * Doplní k vyúčtovací faktuře řádek zúčtování přijaté zálohy 324 MD / 311 D za
     * SKUTEČNĚ přijatou zálohu (součet živých inkasních zápisů 324 navázaných na proformu,
     * NE nominál proformy — ta může být zaplacená jen zčásti). Snižuje pohledávku 311 o
     * zálohu a nuluje závazek ze zálohy 324. Běžná faktura (bez proformy) i nezaplacená
     * proforma → beze změny.
     *
     * Proforma s daňovým dokladem k platbě (DDKP): DDKP už z 324 odčerpal daň (324/343),
     * takže se zúčtovává jen zbytek zálohy = přijato − daň DDKP ({@see advanceDeduction}).
     * Odečtený základ přitom {@see buildFromInvoice} vrátil do předpisu 311 i výnosu, takže
     * zúčtování ho z 311 zase vyrovná. DDKP musí být zaúčtovaný — jinak by se zbytek zálohy
     * spočítal z daně, která na 324 ještě neleží, a zúčtování by 324 přečerpalo.
     *
     * Faktura čerpající víc záloh ({@see AdvanceDrawSql}) zúčtuje každou zálohu zvlášť jejím
     * základem a hlídá přečerpání po zálohách ({@see multiAdvanceDeduction}).
     *
     * Hlasitou chybou (advance_settlement_ambiguous) je proforma s víc než jednou
     * vyúčtovací fakturou (nejednoznačná částka) a proforma s DDKP, u které po odečtení
     * jeho daně nezbývá žádná zaúčtovaná úhrada k zúčtování.
     *
     * Záloha přijatá před otevřením knih (proforma i DDKP navázané na otevírací zápis)
     * nemá bankovní ani pokladní zápis: přijatou zálohu tvoří úhrady převzaté z počátečních
     * stavů ({@see advanceReceived}) a daň převzatého DDKP se bere jako odčerpaná
     * ({@see advanceTaxDocuments}), takže se zúčtuje zůstatek 324 z otevíracího zápisu.
     *
     * @param array<string,mixed> $inv hlavička vyúčtovací faktury (z fetchDocHeader)
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}> $lines
     * @param float $receivable předpis na 311 v tomhle zápisu (strop zúčtování)
     * @param array{active:bool, partial:bool, multi:bool, base:float, foreign_base:float, drawn_vat:float, item_ids:list<int>, groups:list<array<string,mixed>>} $deduction
     */
    private function appendAdvanceSettlementSale(int $supplierId, array $inv, array &$lines, string $documentSaldo, float $receivable, array $deduction, string $entryDate): void
    {
        if ((string) ($inv['invoice_type'] ?? 'invoice') !== 'invoice') {
            return; // jen finální vyúčtovací faktura (ne dobropis/proforma/DDKP)
        }
        if ($deduction['multi']) {
            // Faktura čerpající zálohy odpočtovými řádky (víc záloh, nebo zálohu bez vazby dokladu):
            // každá záloha se zúčtuje svým základem jako postupné čerpání. Základ odpočtů nad
            // předpisem 311 (předpis = plnění s DPH − daň odpočtů, takže základ > předpis právě
            // když odpočty s DPH převyšují plnění) je vyúčtování s přeplatkem. Jednoznačné je jen
            // u záloh dočerpaných celých ({@see AdvanceOverpaymentPolicy}): pak se každá záloha
            // zúčtuje celým základem a přeplatek zůstane na 311 faktury (dal) k vrácení.
            $overpaid = $deduction['base'] > $receivable + self::ADVANCE_DEDUCTION_TOLERANCE_CZK;
            if ($overpaid && !AdvanceOverpaymentPolicy::allows(
                $receivable,
                $deduction['base'],
                array_column($deduction['groups'], 'remaining_after'),
                self::ADVANCE_DEDUCTION_TOLERANCE_CZK,
            )) {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    sprintf(
                        'Vyúčtovací faktura #%d čerpá zálohy se základem %.2f Kč, ale její předpis je jen %.2f Kč, '
                            . 'odpočty záloh tedy převyšují plnění faktury a některou zálohu faktura nečerpá celou. '
                            . 'Přeplatek nejde přiřadit, dokud se zálohy nečerpají celé. Odečti zálohy celé, sniž '
                            . 'čerpání záloh na plnění faktury, nebo zaúčtuj ručně.',
                        (int) $inv['id'],
                        $deduction['base'],
                        $receivable,
                    ),
                );
            }
            foreach ($deduction['groups'] as $group) {
                $this->appendPartialAdvanceSettlementSale($supplierId, (int) $inv['id'], $group['advance_id'], $group['parent'], $lines, $documentSaldo, $overpaid ? null : $receivable, $group);
            }
            return;
        }
        $parentId = (int) ($inv['parent_invoice_id'] ?? 0);
        if ($parentId <= 0) {
            return;
        }
        $parent = $this->fetchDocHeader('invoices', $supplierId, $parentId);
        if ($parent === null || (string) ($parent['invoice_type'] ?? '') !== 'proforma') {
            return; // parent není proforma → nejde o zálohový cyklus
        }

        if ($deduction['partial']) {
            $this->appendPartialAdvanceSettlementSale($supplierId, (int) $inv['id'], $parentId, $parent, $lines, $documentSaldo, $receivable, $deduction);
            return;
        }

        if ($this->activeFinalInvoiceCount($supplierId, $parentId) > 1) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Proforma #' . $parentId . ' má víc než jednu vyúčtovací fakturu — výši zúčtování '
                    . 'zálohy nelze jednoznačně určit, zaúčtuj ji ručně.',
            );
        }

        if (!$deduction['active'] && $this->appendTracedBankAdvanceSettlement($supplierId, 'sale', $parent, $inv, $lines, $documentSaldo, $entryDate)) {
            return;
        }
        $received = $this->receivedAdvanceCzk($supplierId, $parent);
        $remaining = round($received - $deduction['drawn_vat'], 2);
        if ($deduction['active'] && self::cents($remaining) <= 0) {
            // Vyúčtování už základ zálohy odečetlo a vrátilo do předpisu 311 — bez zúčtování
            // by na 311 zůstal jako fantomová pohledávka a na účtu zálohy celý základ.
            // Typicky úhrada zálohy není zaúčtovaná bankou/pokladnou (ruční úhrada, cizí
            // měna bez bankovního zápisu).
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Proforma #' . $parentId . ' má daňový doklad k platbě, ale k ní není zaúčtovaná úhrada '
                    . 'zálohy (banka/pokladna) převyšující jeho daň — zúčtování zálohy nelze určit, '
                    . 'zaúčtuj úhradu zálohy nebo zúčtování ručně.',
            );
        }
        $received = min($remaining, $receivable);
        if (($inv['import_advance_paid_czk'] ?? null) !== null && (float) $inv['import_advance_paid_czk'] > 0) {
            $received = min($received, IssuedCzkAmounts::advancePaid($inv));
        }
        if (self::cents($received) <= 0) {
            return; // proforma nezaplacena / žádné inkaso na 324 → běžná faktura beze změny
        }

        ['debit' => $draw, 'credit' => $recv, 'on_saldo' => $onSaldo] = $this->receivedAdvanceSettlementAccounts($supplierId, $parentId, $documentSaldo);
        if ($onSaldo) {
            // Záloha vedená přímo na pohledávce (předkontace 311/311): pár MD 311 / D 311
            // se vyruší, na saldo ani výsledek nemá vliv a jen zdvojí obrat zápisu.
            // Vyrovnání zálohy tu nese sám předpis na 311 proti inkasu zálohy.
            return;
        }
        $lines[] = $this->pairHint($this->line($draw, 'debit', $received, null), 'pair_group', 'advance');
        $lines[] = $this->pairHint($this->line($recv, 'credit', $received, null), 'pair_group', 'advance');
    }

    /**
     * Zúčtování zálohy čerpané postupně víc fakturami ({@see advanceDeduction} s `partial`).
     * Každá faktura zúčtuje 324 MD / 311 D jen základ, který sama odečetla — ten
     * {@see buildFromInvoice} vrátil do předpisu 311 i výnosu. Daň zálohy z 324 odčerpal
     * už DDKP, takže součet zúčtování všech faktur s daní DDKP vyrovná celou přijatou zálohu.
     *
     * Strop je zaúčtovaná úhrada zálohy po odečtu daně DDKP a základu, který zúčtovaly
     * ostatní faktury téže proformy; co nad něj zbývá, je nezaúčtovaná úhrada a zúčtování
     * nejde určit (hlasitě, stejně jako u celého vyúčtování).
     *
     * @param array<string,mixed> $parent hlavička proformy
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}> $lines
     * @param ?float $receivable strop zúčtování (předpis 311); null = vyúčtování s přeplatkem
     *               záloh čerpaných celých, zúčtuje se celý základ ({@see AdvanceOverpaymentPolicy})
     * @param array{base:float, drawn_vat:float} $deduction čerpání téhle zálohy fakturou
     */
    private function appendPartialAdvanceSettlementSale(
        int $supplierId,
        int $invoiceId,
        int $parentId,
        array $parent,
        array &$lines,
        string $documentSaldo,
        ?float $receivable,
        array $deduction,
    ): void {
        $received = $this->receivedAdvanceCzk($supplierId, $parent);
        $available = round($received - $deduction['drawn_vat'] - $this->otherFinalsDrawnBase($supplierId, $parentId, $invoiceId), 2);
        if ($deduction['base'] > $available + self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                sprintf(
                    'Proforma #%d: faktura čerpá ze zálohy základ %.2f Kč, ale zaúčtovaná úhrada zálohy po odečtu '
                        . 'daně daňových dokladů a čerpání ostatních faktur pokrývá jen %.2f Kč — zaúčtuj úhradu '
                        . 'zálohy (banka/pokladna) nebo zúčtování ručně.',
                    $parentId,
                    $deduction['base'],
                    max(0.0, $available),
                ),
            );
        }
        $amount = $receivable === null ? $deduction['base'] : min($deduction['base'], $receivable);
        if (self::cents($amount) <= 0) {
            return;
        }
        ['debit' => $draw, 'credit' => $recv, 'on_saldo' => $onSaldo] = $this->receivedAdvanceSettlementAccounts($supplierId, $parentId, $documentSaldo);
        if ($onSaldo) {
            return;
        }
        $lines[] = $this->pairHint($this->line($draw, 'debit', $amount, null), 'pair_group', 'advance');
        $lines[] = $this->pairHint($this->line($recv, 'credit', $amount, null), 'pair_group', 'advance');
    }

    /**
     * Základ odečtený ze zálohy ostatními vystavenými nestornovanými fakturami proformy (v Kč).
     * Odpočtové řádky zálohy určuje {@see AdvanceDrawSql::advanceLines()}.
     */
    private function otherFinalsDrawnBase(int $supplierId, int $proformaId, int $invoiceId): float
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT d.final_id, d.exchange_rate,
                    -SUM(CASE WHEN d.import_tax_base_czk IS NULL THEN d.total_without_vat ELSE 0 END) AS base,
                    -SUM(COALESCE(d.import_tax_base_czk, 0)) AS base_czk
               FROM (' . AdvanceDrawSql::advanceLines('?', '?') . ") d
              WHERE d.status NOT IN ('draft', 'cancelled') AND d.final_id <> ?
              GROUP BY d.final_id, d.exchange_rate"
        );
        $stmt->execute([$proformaId, $supplierId, $supplierId, $proformaId, $invoiceId]);
        $sum = 0.0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rate = (float) ($row['exchange_rate'] ?? 0) > 0 ? (float) $row['exchange_rate'] : 1.0;
            $sum += (float) $row['base_czk'] + round((float) $row['base'] * $rate, 2);
        }
        return round($sum, 2);
    }

    /**
     * Doplní k finální PF řádek zúčtování poskytnuté zálohy 321 MD / 314 D za SKUTEČNĚ
     * zaplacenou zálohu (součet živých úhradových zápisů 314 navázaných na zálohu). Snižuje
     * závazek 321 o zálohu a nuluje pohledávku ze zálohy 314. Vazbu hlavičkou má záloha jen
     * jednu (UNIQUE); čerpá-li zálohu i jiná faktura (řádkem čerpání), tahle zúčtuje jen
     * zbytek po ní ({@see PurchaseAdvanceDraw}).
     *
     * Záloha s daňovým dokladem k platbě (DDKP): DDKP už z 314 odčerpal daň (343/314),
     * takže se zúčtovává jen zbytek zálohy = zaplaceno − daň DDKP. Konečná faktura musí
     * zálohu odečíst odpočtovým řádkem ({@see PurchaseAdvanceDeduction}) se základem
     * a daní DDKP; {@see buildFromPurchaseInvoice} pak základ odpočtu vrátí do nákladu
     * i závazku a daň odpočtu zapíše jako vrácení odpočtu z DDKP. Bez odpočtového řádku
     * by konečná faktura v evidenci DPH uplatnila daň zálohy podruhé, proto se neúčtuje.
     *
     * @param array<string,mixed> $pi hlavička finální PF (z fetchDocHeader)
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}> $lines
     * @param array{active:bool, base:float, foreign_base:float, vat:float, gross:float, item_ids:list<int>}|null $deduction
     */
    private function appendAdvanceSettlementPurchase(int $supplierId, array $pi, array &$lines, string $documentSaldo, string $entryDate, ?array $deduction = null): void
    {
        $deduction ??= self::noPurchaseDeduction();
        if ((string) ($pi['document_kind'] ?? 'invoice') !== 'invoice') {
            return; // jen běžná finální PF (ne dobropis/záloha)
        }
        $advId = (int) ($pi['advance_purchase_invoice_id'] ?? 0);
        if ($advId <= 0) {
            $this->appendMultiAdvanceSettlementPurchase($supplierId, $pi, $lines, $documentSaldo, $deduction, $entryDate);
            return;
        }
        $adv = $this->fetchDocHeader('purchase_invoices', $supplierId, $advId);
        if ($adv === null) {
            return;
        }
        $advKind = (string) ($adv['document_kind'] ?? '');
        // Vyúčtovat lze zálohovou fakturu (advance), ale i SAMOSTATNÝ daňový doklad k platbě
        // (§28/8 ZDPH — typicky nákup kartou, kdy žádná zálohová faktura nevzniká).
        // PurchaseInvoiceRepository::linkAdvance() dovoluje navázat oba (viz tamní
        // $advanceIsStandaloneDdkp) — PostingService je musí rozeznat stejně, jinak
        // zúčtování finální PF navázané na samostatný DDKP tiše proběhne BEZ zúčtování
        // 321/314 a zůstatek na 314 zůstane navždy otevřený beze stopy chyby.
        $advIsStandaloneDdkp = $advKind === 'tax_document' && ($adv['parent_purchase_invoice_id'] ?? null) === null;
        if ($advKind !== 'advance' && !$advIsStandaloneDdkp) {
            return;
        }

        // Je-li záloha (nebo je-li sama zálohou) DDKP, byla už část 314 vyčerpána o DPH
        // (343/314). Zúčtování 321/314 na PLNOU zaplacenou zálohu by 314 přečerpalo o už
        // uplatněnou daň, zúčtovává se proto jen zbytek zálohy po dani DDKP.
        //
        // Konečnou fakturu píše dodavatel, takže o tom, kolik zálohy odečetla, rozhoduje
        // jen výslovně označený odpočtový řádek ({@see PurchaseAdvanceDeduction}), nikdy
        // odhad z částek. Faktura bez něj nese daň zálohy v plné výši: v evidenci DPH by
        // se uplatnila podruhé a zúčtování nejde určit. Hláška spočítá, o kolik.
        $taxDocsIgnored = $this->nonPayerIgnoresTaxDocuments($supplierId, $pi, $advId, $advIsStandaloneDdkp);
        if (!$taxDocsIgnored && $this->purchaseTaxDocumentIds($supplierId, $advId, $advIsStandaloneDdkp) !== []) {
            $this->appendDeductedAdvanceSettlementPurchase($supplierId, $pi, $adv, $advIsStandaloneDdkp, $lines, $documentSaldo, $deduction, $entryDate);
            return;
        }
        if ($taxDocsIgnored && $deduction['active']) {
            $this->appendNonPayerDeductedAdvanceSettlementPurchase($supplierId, $pi, $adv, $lines, $documentSaldo, $deduction, $entryDate);
            return;
        }
        if ((new PurchaseAdvanceDeduction($this->db))->isOpeningAdvance($supplierId, $advId)) {
            $this->assertOpeningAdvanceNotNonPayer($supplierId, $pi, $advId, $deduction);
            $this->appendOpeningAdvanceSettlementPurchase($supplierId, $pi, $adv, $lines, $documentSaldo, $deduction);
            return;
        }
        if ($deduction['active']) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Přijatá faktura #' . (int) $pi['id'] . ' odečítá řádkem zálohu #' . $advId . ', která nemá daňový doklad '
                    . 'k platbě. Řádkem se odečítá jen záloha s daňovým dokladem; uhrazenou zálohu bez něj odečte '
                    . 'faktura v hlavičce (Uhrazená záloha). Zrušte označení odpočtu zálohy na řádku.',
            );
        }

        // Zálohu sdílenou víc fakturami čerpá tahle jen ze zbytku po ostatních (PurchaseAdvanceDraw).
        $before = (new PurchaseAdvanceDraw($this->db))->drawnByOthers($supplierId, $advId, (int) $pi['id']);
        if ($this->appendTracedBankAdvanceSettlement($supplierId, 'purchase', $adv, $pi, $lines, $documentSaldo, $entryDate, before: $before)) {
            return;
        }
        $paid = min(
            $this->postedAdvancePaid($supplierId, $adv, $entryDate) - round($before * $this->fxRate($adv), 2),
            abs((float) ($pi['total_with_vat'] ?? 0) * $this->fxRate($pi)),
        );
        if (self::cents($paid) <= 0) {
            return;
        }

        ['debit' => $draw, 'credit' => $advAcc, 'on_saldo' => $onSaldo] = $this->purchaseAdvanceSettlementAccounts($supplierId, $advId, $documentSaldo);
        if ($onSaldo) {
            // Zrcadlo vydané strany: záloha vedená přímo na závazku, pár se vyruší.
            return;
        }
        $lines[] = $this->pairHint($this->line($draw, 'debit', $paid, null), 'pair_group', 'advance');
        $lines[] = $this->pairHint($this->line($advAcc, 'credit', $paid, null), 'pair_group', 'advance');
    }

    /**
     * Odpočet zálohy bez DDKP v hlavičce cizoměnové faktury. Účet zálohy se
     * odúčtuje v hodnotě platby, saldokonto v hodnotě konečné faktury.
     * Rozdíl se zachytí jednou na konečné faktuře.
     *
     * @param 'sale'|'purchase' $side
     * @param array<string,mixed> $advance
     * @param array<string,mixed> $final
     * @param list<array<string,mixed>> $lines
     */
    private function appendTracedBankAdvanceSettlement(
        int $supplierId, string $side, array $advance, array $final, array &$lines, string $documentSaldo, string $entryDate,
        ?float $deducted = null, float $before = 0.0,
    ): bool {
        $currency = (string) ($advance['currency_code'] ?? 'CZK');
        $deducted ??= min((float) ($final['advance_paid_amount'] ?? 0), (float) $final['total_with_vat']);
        if ($currency === 'CZK' || $currency !== ($final['currency_code'] ?? null) || self::cents($deducted) <= 0) {
            return false;
        }
        $receipt = $this->tracedAdvance($supplierId, $side, $advance);
        if ($receipt['foreign'] <= 0.0) {
            return false;
        }

        $isSale = $side === 'sale';
        $evidence = new AdvanceSettlementEvidenceReader($this->db);
        $legacyTotal = $isSale
            ? $evidence->advanceReceived($supplierId, (int) $advance['id'])
            : $evidence->postedAdvancePaid($supplierId, $advance, $this->fxRate(...), refundsUntil: $this->accountingPeriodEnd($supplierId, $entryDate));
        $legacyBank = $isSale ? $receipt['foreign'] : self::tracedLegacyValue($receipt, $this->fxRate($advance));
        if (self::cents($legacyTotal - $legacyBank) !== 0) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Záloha kombinuje cizoměnovou bankovní úhradu a jiné úhrady. Zúčtujte zálohu ručně.',
            );
        }

        $foreign = min($deducted, $receipt['foreign']);
        // Zálohu čerpanou víc fakturami oceňuje každé čerpání postupně (PurchaseAdvanceDraw),
        // dohromady tak přesně korunami, které za zálohu odešly.
        $historical = $isSale
            ? round($foreign / $receipt['foreign'] * $receipt['czk'], 2)
            : PurchaseAdvanceDraw::czkPart($receipt['foreign'], $receipt['czk'], $before, $foreign);
        $foreign = $isSale ? $foreign : min($foreign, max(0.0, $receipt['foreign'] - $before));
        $nominal = round($foreign * $this->fxRate($final), 2);
        ['debit' => $debit, 'credit' => $credit, 'on_saldo' => $onSaldo] = $side === 'purchase'
            ? $this->purchaseAdvanceSettlementAccounts($supplierId, (int) $advance['id'], $documentSaldo)
            : $this->receivedAdvanceSettlementAccounts($supplierId, (int) $advance['id'], $documentSaldo);
        if ($onSaldo) {
            if (self::cents($historical - $nominal) !== 0) {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    'Záloha je účtovaná přímo na saldokonto a její kurz se liší od kurzu faktury. Zúčtujte zálohu ručně.',
                );
            }
            return true;
        }
        $settlement = [
            $this->line($debit, 'debit', $isSale ? $historical : $nominal, null),
            $this->line($credit, 'credit', $isSale ? $nominal : $historical, null),
        ];
        (new FxSettlementPosting($this->db, $this->rules, $this->journal))->appendFxDifference($settlement, $supplierId, $entryDate);
        if (isset($settlement[2])) {
            $settlement[2]['line_text'] = self::ADVANCE_FX_LINE_TEXT;
        }
        foreach ($settlement as $line) {
            $lines[] = $this->pairHint($line, 'pair_group', 'advance');
        }
        return true;
    }

    /**
     * Část zálohy (v její měně), kterou konečná faktura čerpá řádkem čerpání
     * ({@see PurchaseAdvanceLinks::sync()}). Řádek bez částky v měně zálohy u korunové
     * zálohy nese korunami, u cizoměnové se přepočte kurzem zálohy.
     *
     * @param array<string,mixed> $advance
     */
    private function linkedAdvanceDraw(int $supplierId, int $finalId, int $advanceId, array $advance): float
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT amount, amount_foreign FROM purchase_advance_deductions
              WHERE supplier_id = ? AND final_invoice_id = ? AND advance_invoice_id = ? AND source = ?'
        );
        $stmt->execute([$supplierId, $finalId, $advanceId, PurchaseAdvanceLinks::SOURCE]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return 0.0;
        }
        if ($row['amount_foreign'] !== null) {
            return round((float) $row['amount_foreign'], 2);
        }
        $rate = $this->fxRate($advance);
        return round((float) $row['amount'] / ($rate > 0.0 ? $rate : 1.0), 2);
    }

    /**
     * Dohledané bankovní úhrady poskytnuté zálohy oceněné tak, jak je sčítá
     * {@see AdvanceSettlementEvidenceReader::postedAdvancePaid()}: úhrady v měně zálohy
     * jejím kurzem, korunové úhrady jejich korunami.
     *
     * @param array{foreign:float, czk:float, native_foreign?:float, local_czk?:float} $traced
     */
    private static function tracedLegacyValue(array $traced, float $advanceRate): float
    {
        return round(round(($traced['native_foreign'] ?? $traced['foreign']) * $advanceRate, 2) + ($traced['local_czk'] ?? 0.0), 2);
    }

    /**
     * @param 'sale'|'purchase' $side
     * @param array<string,mixed> $advance
     * @return array{foreign:float, czk:float}
     */
    private function tracedAdvance(int $supplierId, string $side, array $advance): array
    {
        $accounts = $side === 'purchase'
            ? $this->purchaseAdvanceSettlementAccounts($supplierId, (int) $advance['id'])
            : $this->receivedAdvanceSettlementAccounts($supplierId, (int) $advance['id']);
        $code = $accounts[$side === 'sale' ? 'debit' : 'credit'];
        return (new AdvanceSettlementEvidenceReader($this->db))->tracedBankAdvance(
            $supplierId, $side, (int) $advance['id'], (string) $advance['currency_code'],
            $this->redirectedAccountCode($supplierId, $code),
        );
    }

    /**
     * Zúčtování zálohy z počátečních stavů ({@see PurchaseAdvanceDeduction::advanceFromOpeningSql()}):
     * zálohová faktura převzatá z předchozího programu, kde proběhla úhrada i DDKP. DPH z ní
     * je uplatněná a na 314 leží jen základ, v MyÚčtu ale DDKP ani úhrada zaúčtované nejsou.
     * Faktura ji proto musí odečíst odpočtovým řádkem s DPH, jak ji uvádí doklad dodavatele;
     * daň řádku vrací odpočet (343 D) stejně jako u zálohy s DDKP.
     *
     * Zálohu může odečítat i víc konečných faktur postupně (vyúčtování energií po odběrných
     * místech), včetně převzatých faktur s čerpáním z převodu ({@see PurchaseAdvanceDraw::ledgerDrawnByOthers()}):
     *   - odpočty této faktury s ostatními (s DPH, v Kč) nesmí převýšit zálohu o víc než
     *     {@see ADVANCE_DEDUCTION_TOLERANCE_CZK} (místo kontroly proti DDKP),
     *   - zálohu nesmí současně odečítat hlavička (`advance_paid_amount`),
     *   - částečný odpočet nad částku faktury jen u vyúčtování s přeplatkem
     *     ({@see PurchaseAdvanceDeduction::assertPartialWithinInvoice()}).
     * Zúčtuje se základ odpočtu 321 MD / 314 D. Odpočet, který zálohu vyčerpá, zúčtuje přesný
     * zbytek základu zálohy po ostatních fakturách, takže 314 zálohy skončí na nule.
     *
     * @param array<string,mixed> $pi
     * @param array<string,mixed> $adv
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}> $lines
     * @param array{active:bool, base:float, foreign_base:float, vat:float, gross:float, item_ids:list<int>} $deduction odpočet této zálohy
     */
    private function appendOpeningAdvanceSettlementPurchase(int $supplierId, array $pi, array $adv, array &$lines, string $documentSaldo, array $deduction, bool $headerHoldsOtherAdvances = false): void
    {
        $advId = (int) $adv['id'];
        $finalId = (int) $pi['id'];
        $advanceDeduction = new PurchaseAdvanceDeduction($this->db);
        $advRate = $this->fxRate($adv);
        $advanceGross = round((float) ($adv['total_with_vat'] ?? 0) * $advRate, 2);
        $proposal = $advanceDeduction->openingAdvanceLine($supplierId, $advId);
        $advanceBase = $proposal !== null ? round(-$proposal['base'] * $advRate, 2) : $advanceGross;
        if (!$deduction['active']) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Záloha #' . $advId . ' je převzatá v počátečních stavech: DPH z ní byla uplatněná v předchozím programu '
                    . 'a na účtu záloh zůstal jen základ. Konečná faktura #' . $finalId . ' ji musí odečíst řádkem s DPH, '
                    . 'jak ji uvádí doklad dodavatele (' . number_format($advanceGross, 2, ',', ' ') . ' Kč). Doplňte na fakturu '
                    . 'odpočet zálohy („Doplnit odpočet zálohy").',
            );
        }
        $others = $advanceDeduction->drawnByOthersCzk($supplierId, $advId, $finalId);
        $othersGross = round($others['base'] + $others['vat'], 2);
        $sumGross = round($deduction['gross'] + $othersGross, 2);
        if (self::cents($deduction['gross']) <= 0 || $sumGross > $advanceGross + self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                sprintf(
                    'Konečná faktura #%d odečítá zálohu #%d z počátečních stavů částkou %.2f Kč s DPH, ostatní konečné faktury '
                        . '%.2f Kč, ale záloha je na %.2f Kč. Odpočty zálohy nesmí dohromady převýšit její částku. Opravte '
                        . 'odpočtový řádek, nebo zaúčtujte ručně.',
                    $finalId,
                    $advId,
                    $deduction['gross'],
                    $othersGross,
                    $advanceGross,
                ),
            );
        }
        if (!$headerHoldsOtherAdvances && self::cents((float) ($pi['advance_paid_amount'] ?? 0)) !== 0) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Konečná faktura #' . $finalId . ' odečítá zálohu odpočtovým řádkem a zároveň v hlavičce (Uhrazená záloha '
                    . number_format((float) $pi['advance_paid_amount'], 2, ',', ' ') . '). Záloha by se odečetla dvakrát. '
                    . 'Uhrazenou zálohu v hlavičce vynulujte.',
            );
        }
        $exhausts = abs($sumGross - $advanceGross) <= self::ADVANCE_DEDUCTION_TOLERANCE_CZK;
        try {
            PurchaseAdvanceDeduction::assertPartialWithinInvoice(
                '#' . $advId,
                $deduction['gross'],
                round((float) ($pi['total_with_vat'] ?? 0) * $this->fxRate($pi) + $deduction['gross'], 2),
                $exhausts,
                self::ADVANCE_DEDUCTION_TOLERANCE_CZK,
                $advanceDeduction->finalAllowsOverpayment($supplierId, $finalId),
            );
        } catch (\MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException $e) {
            throw new PostingException('advance_settlement_ambiguous', 'Konečná faktura #' . $finalId . ': ' . $e->getMessage());
        }
        $amount = $deduction['base'];
        if ($exhausts) {
            $rest = round($advanceBase - $others['base'], 2);
            if (abs($rest - $deduction['base']) <= self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
                $amount = $rest;
            }
        }
        if (self::cents($amount) <= 0) {
            return;
        }
        ['debit' => $draw, 'credit' => $advAcc, 'on_saldo' => $onSaldo] = $this->purchaseAdvanceSettlementAccounts($supplierId, $advId, $documentSaldo);
        if ($onSaldo) {
            return;
        }
        $lines[] = $this->pairHint($this->line($draw, 'debit', $amount, null), 'pair_group', 'advance');
        $lines[] = $this->pairHint($this->line($advAcc, 'credit', $amount, null), 'pair_group', 'advance');
    }

    /**
     * Zúčtování záloh konečné faktury, která vyúčtovává víc záloh ({@see PurchaseAdvanceLinks}).
     * Každá záloha dostane vlastní pár 321 MD / 314 D podle stejných pravidel jako jediná
     * záloha v hlavičce:
     *   - záloha s DDKP zbytkem po dani DDKP, který musí sedět se základem JEJÍCH
     *     odpočtových řádků ({@see appendDeductedAdvanceSettlementPurchase}),
     *   - záloha z počátečních stavů základem svých odpočtových řádků
     *     ({@see appendOpeningAdvanceSettlementPurchase}),
     *   - záloha bez DDKP zaúčtovanou úhradou (faktura ji odečítá v hlavičce jako uhrazenou
     *     zálohu). Bez stropu výší faktury: přeplatek záloh nad vyúčtované plnění zůstane
     *     na 321 jako pohledávka za dodavatelem, stejně jako u zálohy s DDKP. Stejnou částku
     *     zapisuje do řádku čerpání a hlavičky {@see PurchaseAdvanceLinks::sync()}.
     * Odpočtový řádek zálohy, kterou faktura nevyúčtovává, odmítl už {@see purchaseAdvanceDeduction}.
     *
     * @param array<string,mixed> $pi
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}> $lines
     * @param array{active:bool, base:float, foreign_base:float, vat:float, gross:float, item_ids:list<int>, by_advance?:array<int,array<string,mixed>>} $deduction
     */
    private function appendMultiAdvanceSettlementPurchase(int $supplierId, array $pi, array &$lines, string $documentSaldo, array $deduction, string $entryDate): void
    {
        $advanceIds = (new PurchaseAdvanceLinks($this->db))->advanceIds($supplierId, (int) $pi['id']);
        if ($advanceIds === []) {
            return;
        }
        foreach ($advanceIds as $advId) {
            $adv = $this->fetchDocHeader('purchase_invoices', $supplierId, $advId);
            if ($adv === null) {
                continue;
            }
            $advKind = (string) ($adv['document_kind'] ?? '');
            $advIsStandaloneDdkp = $advKind === 'tax_document' && ($adv['parent_purchase_invoice_id'] ?? null) === null;
            if ($advKind !== 'advance' && !$advIsStandaloneDdkp) {
                continue;
            }
            $own = $deduction['by_advance'][$advId] ?? self::noPurchaseDeduction();
            $taxDocsIgnored = $this->nonPayerIgnoresTaxDocuments($supplierId, $pi, $advId, $advIsStandaloneDdkp);
            if (!$taxDocsIgnored && $this->purchaseTaxDocumentIds($supplierId, $advId, $advIsStandaloneDdkp) !== []) {
                $this->appendDeductedAdvanceSettlementPurchase($supplierId, $pi, $adv, $advIsStandaloneDdkp, $lines, $documentSaldo, $own, $entryDate, true);
                continue;
            }
            if ($taxDocsIgnored && $own['active']) {
                $this->appendNonPayerDeductedAdvanceSettlementPurchase($supplierId, $pi, $adv, $lines, $documentSaldo, $own, $entryDate, true);
                continue;
            }
            if ((new PurchaseAdvanceDeduction($this->db))->isOpeningAdvance($supplierId, $advId)) {
                $this->assertOpeningAdvanceNotNonPayer($supplierId, $pi, $advId, $own);
                $this->appendOpeningAdvanceSettlementPurchase($supplierId, $pi, $adv, $lines, $documentSaldo, $own, true);
                continue;
            }
            if ($own['active']) {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    'Přijatá faktura #' . (int) $pi['id'] . ' odečítá řádkem zálohu #' . $advId . ', která nemá daňový doklad '
                        . 'k platbě. Řádkem se odečítá jen záloha s daňovým dokladem; uhrazenou zálohu bez něj odečte '
                        . 'faktura v hlavičce (Uhrazená záloha). Zrušte označení odpočtu zálohy na řádku.',
                );
            }
            $draws = new PurchaseAdvanceDraw($this->db);
            if ($draws->isShared($supplierId, $advId, (int) $pi['id'])) {
                // Záloha sdílená s jinou fakturou: tahle čerpá svou část (řádek čerpání,
                // PurchaseAdvanceLinks::sync), oceněnou postupně z úhrad zálohy. U cizí měny
                // jde rozdíl proti kurzu této faktury na 563/663.
                $share = $this->linkedAdvanceDraw($supplierId, (int) $pi['id'], $advId, $adv);
                $before = $draws->drawnByOthers($supplierId, $advId, (int) $pi['id']);
                if (self::cents($share) <= 0) {
                    continue;
                }
                if ($this->appendTracedBankAdvanceSettlement($supplierId, 'purchase', $adv, $pi, $lines, $documentSaldo, $entryDate, $share, $before)) {
                    continue;
                }
                $paid = $draws->czkValue($supplierId, $adv, $before, $share);
            } else {
                $paid = $this->postedAdvancePaid($supplierId, $adv, $entryDate);
            }
            ['debit' => $draw, 'credit' => $advAcc, 'on_saldo' => $onSaldo] = $this->purchaseAdvanceSettlementAccounts($supplierId, $advId, $documentSaldo);
            if (self::cents($paid) <= 0 || $onSaldo) {
                continue;
            }
            $lines[] = $this->pairHint($this->line($draw, 'debit', $paid, null), 'pair_group', 'advance');
            $lines[] = $this->pairHint($this->line($advAcc, 'credit', $paid, null), 'pair_group', 'advance');
        }
    }

    private function receivedAdvanceSettlementAccounts(int $supplierId, int $advanceId, ?string $documentSaldo = null): array
    {
        $accounts = $this->advanceSettlementAccounts($supplierId, 'sale', $documentSaldo);
        $imported = OpeningBalanceDocuments::importedAccount($this->db->pdo(), $supplierId, 'invoice', $advanceId);
        if ($imported !== null) {
            $accounts['debit'] = $imported['account_code'];
            $accounts['on_saldo'] = $accounts['debit'] === $accounts['credit'];
        }
        return $accounts;
    }

    /**
     * Účet zálohy dává předkontace, účet saldokonta dává předpis konečné faktury.
     * Shodné účty v předkontaci znamenají zálohu vedenou přímo na saldokontu.
     * V takovém případě necháváme oba kódy z pravidla, aby se pár vynechal.
     *
     * @param 'sale'|'purchase' $side
     * @return array{debit:string, credit:string, on_saldo:bool}
     */
    public function advanceSettlementAccounts(int $supplierId, string $side, ?string $documentSaldo = null): array
    {
        $accounts = $side === 'sale'
            ? [
                'debit'  => $this->ruleCode($supplierId, 'advance.received.settlement', 'debit', '324'),
                'credit' => $this->ruleCode($supplierId, 'advance.received.settlement', 'credit', '311'),
            ]
            : [
                'debit'  => $this->ruleCode($supplierId, 'advance.paid.settlement', 'debit', '321'),
                'credit' => $this->ruleCode($supplierId, 'advance.paid.settlement', 'credit', '314'),
            ];
        $accounts['on_saldo'] = $accounts['debit'] === $accounts['credit'];
        if ($documentSaldo !== null && !$accounts['on_saldo']) {
            $accounts[$side === 'sale' ? 'credit' : 'debit'] = $documentSaldo;
        }
        return $accounts;
    }

    /**
     * Sestaví konečnou fakturu a vrátí účty zúčtování i v případě, kdy zatím nemá žádný pár.
     *
     * @param 'sale'|'purchase' $side
     * @return array{lines:list<array<string,mixed>>, accounts:array{debit:string, credit:string, on_saldo:bool}}
     */
    public function buildFinalAdvanceSettlement(int $supplierId, string $side, int $finalId, string $entryDate): array
    {
        $saldo = null;
        $opts = ['entry_date' => $entryDate];
        $lines = $side === 'sale'
            ? $this->buildFromInvoice($supplierId, $finalId, $opts, $saldo)
            : $this->buildFromPurchaseInvoice($supplierId, $finalId, $opts, $saldo);
        return ['lines' => $lines, 'accounts' => $this->advanceSettlementAccounts($supplierId, $side, $saldo)];
    }

    /**
     * Účet přijatých záloh na víceúčelové poukazy a kredit (§ 37c ZDPH): na něj jde prodej
     * poukazu z položky vydané faktury ({@see MultiPurposeVoucher::isUntaxedLine()}) a z něj se poukaz
     * čerpá zápočtem při uplatnění ({@see InvoiceSettlementService::settleVoucherRedemption()}).
     * Vlastní analytika přijatých záloh „Prodané poukazy a kredit" ({@see VoucherLiabilityAccount}),
     * chybějící se dohraje do osnovy.
     */
    public function voucherAdvanceAccount(int $supplierId): string
    {
        return (new VoucherLiabilityAccount($this->db, $this->rules, $this->accounts))->ensure($supplierId);
    }

    /**
     * Jde řádek vydané faktury na přijaté zálohy jako prodej víceúčelového poukazu?
     *
     * Definice je ve SSOT {@see MultiPurposeVoucher::isUntaxedLine()}. Prodej majetku má
     * přednost (účet z karty majetku), proto ho tahle podmínka vyřazuje dřív. Řádek
     * s daní (chybná data z doby před validací sazby) zůstává výnosem, jinak by se daň
     * z téhož plnění vybrala podruhé při uplatnění.
     *
     * Výjimka ze zákazu saldokontních účtů na položce ({@see SettlementAccounts}) platí jen
     * pro tento druh řádku, ne pro účet 324 obecně.
     *
     * @param array<string,mixed> $row řádek z {@see issuedItemRows()}
     */
    private static function isVoucherAdvanceItem(array $row): bool
    {
        return $row['asset_id'] === null && $row['small_asset_id'] === null
            && MultiPurposeVoucher::isUntaxedLine($row);
    }

    /**
     * Skutečně přijatá záloha k proformě v Kč = součet ALOKOVANÝCH částek plateb navázaných na
     * proformu (invoice_payments.amount z banky + cash_documents.total_amount z pokladny),
     * ale JEN z těch, jejichž úhradový zápis v deníku je ŽIVÝ (source bank/cash, reversed_by
     * IS NULL). Sčítá se alokace ke KONKRÉTNÍ proformě, ne řádky účtu 324 celého zápisu —
     * sloučená úhrada na víc proforem nese v jednom zápisu víc 324 řádků, a entry-wide součet
     * by cizí zálohu přesčítal (a při vyúčtování druhé proformy načetl tentýž zápis znovu).
     *
     * K tomu úhrady proformy převzaté z počátečních stavů (záloha přijatá před otevřením
     * knih, zůstatek nese otevírací zápis na 324,
     * {@see AdvanceSettlementEvidenceReader::openingAdvanceReceived()}). U dohledané
     * cizoměnové bankovní úhrady se použije skutečná korunová hodnota z deníku.
     */
    private function receivedAdvanceCzk(int $supplierId, array $proforma): float
    {
        $evidence = new AdvanceSettlementEvidenceReader($this->db);
        // Převzatá proforma s korunami ze zdroje: přijatá záloha v Kč podle zdroje.
        if (($proforma['import_amount_to_pay_czk'] ?? null) !== null) {
            $account = OpeningBalanceDocuments::importedAccount($this->db->pdo(), $supplierId, 'invoice', (int) $proforma['id'])['account_code']
                ?? $this->ruleCode($supplierId, 'advance.received.collection', 'credit', '324');
            return $evidence->importedAdvanceReceivedCzk($supplierId, (int) $proforma['id'], $account);
        }
        $received = $evidence->advanceReceived($supplierId, (int) $proforma['id']);
        if (self::cents($received) <= 0 || ($proforma['currency_code'] ?? 'CZK') === 'CZK') {
            return $received;
        }
        $traced = $this->tracedAdvance($supplierId, 'sale', $proforma);
        $untraced = $received - $traced['foreign'];
        return $traced['czk'] + (self::cents($untraced) === 0 ? 0.0 : round($untraced * $this->fxRate($proforma), 2));
    }

    /**
     * Skutečně zaplacená poskytnutá záloha k zálohové PF V KČ = součet ALOKOVANÝCH úhrad
     * navázaných na zálohu (payment_matches.amount z banky + cash_documents.total_amount
     * z pokladny) z ŽIVÝCH zápisů. Symetrie k {@see postedAdvanceReceived}: jedna odchozí
     * platba smí přes payment_matches uhradit víc dokladů → sčítáme jen alokaci k této
     * záloze, ne 314 celého zápisu.
     *
     * Alokace je v MĚNĚ POHYBU (banka) resp. POKLADNY, ne v měně zálohy. Korunová částka
     * se bere, jak je. U doložené bankovní úhrady se bere korunová hodnota z deníku,
     * u starších zápisů bez stopy v měně zálohy se použije kurz zálohy. Úhradu v jiné cizí měně nejde
     * jednoznačně ocenit — zúčtování se pak neúčtuje automaticky. Dřív se cizoměnová
     * alokace sčítala jako koruny: záloha 100 EUR zaplacená z eurového účtu zúčtovala
     * na 321/314 sto korun.
     *
     * Vratka od dodavatele zálohu snižuje, ale jen v účetním období zápisu konečné faktury
     * (`$entryDate`) a dřívějších: vrácení v lednu nesmí změnit zúčtování v prosincovém zápisu.
     *
     * @param array<string,mixed> $advance hlavička zálohy (z fetchDocHeader)
     */
    private function postedAdvancePaid(int $supplierId, array $advance, string $entryDate): float
    {
        $isCzk = ($advance['currency_code'] ?? 'CZK') === 'CZK';
        $account = $isCzk ? $this->redirectedAccountCode($supplierId,
            $this->purchaseAdvanceSettlementAccounts($supplierId, (int) $advance['id'])['credit']) : null;
        $paid = (new AdvanceSettlementEvidenceReader($this->db))->postedAdvancePaid(
            $supplierId, $advance, $this->fxRate(...), $account, $this->accountingPeriodEnd($supplierId, $entryDate),
        );
        if ($isCzk) {
            return $paid;
        }
        $traced = $this->tracedAdvance($supplierId, 'purchase', $advance);
        return $traced['foreign'] <= 0.0
            ? $paid
            : round($paid + $traced['czk'] - self::tracedLegacyValue($traced, $this->fxRate($advance)), 2);
    }

    /** Poslední den účetního období, do kterého datum spadá (null = období neexistuje). */
    public function accountingPeriodEnd(int $supplierId, string $date): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ends_on FROM accounting_periods WHERE supplier_id = ? AND ? BETWEEN starts_on AND ends_on ORDER BY starts_on DESC LIMIT 1'
        );
        $stmt->execute([$supplierId, $date]);
        $end = $stmt->fetchColumn();
        return $end === false ? null : (string) $end;
    }

    /**
     * B8 (audit 2026-07): měkký zámek účtování k datu (accounting_supplier_settings.locked_until).
     * Per-request cache — v rámci jednoho postDocument/reverse je stav konzistentní.
     */
    private function lockedUntil(int $supplierId): ?string
    {
        if (!array_key_exists($supplierId, $this->lockedUntilCache)) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT locked_until FROM accounting_supplier_settings WHERE supplier_id = ?'
            );
            $stmt->execute([$supplierId]);
            $v = $stmt->fetchColumn();
            $this->lockedUntilCache[$supplierId] = ($v === false || $v === null) ? null : (string) $v;
        }
        return $this->lockedUntilCache[$supplierId];
    }

    /**
     * Zámek k datu bez cache — pro kontrolu nanečisto, která má narazit na tentýž
     * zámek jako ostrý zápis ({@see postDocument}), aniž by cokoli zamykala.
     */
    public function currentLockedUntil(int $supplierId): ?string
    {
        unset($this->lockedUntilCache[$supplierId]);
        return $this->lockedUntil($supplierId);
    }

    /** Faktura navázaná na ostatní pohledávku vlastní zápis nemá, účtuje ji zápis pohledávky. */
    public static function coveredByOtherItemException(int $invoiceId): PostingException
    {
        return new PostingException(
            'invoice_covered_by_other_item',
            'Vydaná faktura #' . $invoiceId . ' je navázaná na ostatní pohledávku, která ji zaúčtovala. Vlastní zápis faktura nemá.',
            409,
        );
    }

    /**
     * DDKP převzatý z počátečních stavů ({@see OpeningBalanceDocuments}) vlastní zápis mít
     * nesmí: jeho daň přiznal předchozí systém a otevírací zápis ji už nese. Zaúčtování
     * by ji přiznalo podruhé.
     */
    private static function openingTaxDocumentException(string $label): PostingException
    {
        return new PostingException(
            'document_in_opening_balance',
            $label . ' je převzatý z počátečních stavů: jeho daň přiznal předchozí systém a nese ji otevírací zápis. '
                . 'Nezaúčtovává se. Má-li se zaúčtovat, nejdřív zrušte jeho označení jako převzatého z počátečních stavů.',
            409,
        );
    }

    private function assertNotXlsxOpeningDocument(int $supplierId, string $docType, int $id): void
    {
        if (OpeningBalanceDocuments::wasXlsxImported($this->db->pdo(), $supplierId, $docType, $id)) {
            throw new PostingException('document_in_opening_balance', 'Souhrnný doklad z počátečních stavů nelze samostatně zaúčtovat.', 409);
        }
    }

    /** Odmítnutí zápisu do zamčeného data; text sdílí ostrý zápis i kontrola nanečisto. */
    public static function dateLockedException(string $entryDate, string $lockedUntil, ?string $reason = null): PostingException
    {
        return new PostingException(
            'date_locked',
            'Datum účetního případu ' . $entryDate . ' je uzamčené k ' . $lockedUntil
                . ' (podané daňové přiznání / ruční zámek období) — do zamčeného data nelze účtovat. '
                . ($reason === null ? '' : 'Projde jen zápis bez vlivu na podanou daň, ale ' . $reason . '. ')
                . 'Zámek posuňte v Měsíční kontrole tlačítkem Uzamknout k datu (smí správce nebo role s právem posunout zámek).',
        );
    }

    /** Vznikl zámek podáním DPH? Podání ho posouvá na poslední den svého období. */
    private function lockedByFiledVat(int $supplierId, string $lockedUntil): bool
    {
        return (new \DateTimeImmutable($lockedUntil))->format('Y-m-t') === $lockedUntil
            && (new \MyInvoice\Service\Vat\FiledVatPeriodLookup(new \MyInvoice\Repository\TaxSubmissionRepository($this->db)))
                ->describe($supplierId, $lockedUntil, includeSummaryReport: true, currentRead: true) !== null;
    }

    private function lockedUntilForUpdate(int $supplierId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT locked_until
               FROM accounting_supplier_settings
              WHERE supplier_id = ?
              FOR UPDATE',
        );
        $stmt->execute([$supplierId]);
        $value = $stmt->fetchColumn();
        $lockedUntil = $value === false || $value === null
            ? null
            : (string) $value;
        $this->lockedUntilCache[$supplierId] = $lockedUntil;

        return $lockedUntil;
    }

    /** @param array<string,int|string> $params */
    private function scalarFloat(string $sql, array $params): float
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return (float) $stmt->fetchColumn();
    }

    /** Tolerance souladu odpočtových řádků s DDKP (haléřové zaokrouhlení v režimu brutto cen). */
    private const ADVANCE_DEDUCTION_TOLERANCE_CZK = 1.0;

    /**
     * Odpočet zálohy § 37a, který vyúčtovací faktura SKUTEČNĚ nese, a daň, kterou živé DDKP
     * proformy odčerpaly z účtu zálohy.
     *
     *   - `base` / `foreign_base`: Σ základu odpočtových řádků (záporné řádky mimo slevové)
     *     jako kladné číslo, v Kč a v měně dokladu. Tenhle základ se vrací do výnosu a předpisu.
     *     Bere se z dokladu, ne z DDKP: odpočet smazaný v konceptu nebo ručně navázané
     *     vyúčtování bez odpočtu by jinak přičetly výnos podruhé.
     *   - `drawn_vat`: Σ daně ze zaúčtovaných DDKP (DPH evidence, stejný zdroj jako
     *     zaúčtování DDKP) — přesně to, co DDKP z účtu zálohy odčerpal.
     *   - `item_ids`: odpočtové řádky, které se nepočítají do vah rozpadu výnosu.
     *   - `groups`: čerpání po zálohách u faktury, která čerpá víc záloh nebo zálohu jinou
     *     než z hlavičky ({@see AdvanceDrawSql}); pak je `multi` = true a každá záloha se
     *     zúčtuje zvlášť svým základem ({@see appendAdvanceSettlementSale}).
     *
     * Aktivní jen u vyúčtování proformy, která má živý DDKP („živý" = ne draft, ne storno;
     * vazba přes parent_invoice_id i přes invoice_payments.tax_document_invoice_id — stejná
     * definice jako ve FinalFromProformaCreator). Hlasité chyby:
     *   - odpočtové řádky nesedí s DDKP (chybí, jsou upravené, ručně navázané vyúčtování)
     *     → advance_settlement_ambiguous: výnos ani zúčtování zálohy nejde určit,
     *   - DDKP s daní není zaúčtovaný → advance_tax_document_unposted,
     *   - DDKP nese jen daň OSS → advance_tax_document_oss (samostatně se neúčtuje, v režimu
     *     OSS se daňový doklad k záloze nevydává).
     *
     * @param array<string,mixed> $inv hlavička vyúčtovací faktury
     * @return array{active:bool, partial:bool, multi:bool, base:float, foreign_base:float, drawn_vat:float, item_ids:list<int>,
     *               groups:list<array{advance_id:int, parent:array<string,mixed>, base:float, foreign_base:float, drawn_vat:float}>}
     */
    private function advanceDeduction(int $supplierId, int $invoiceId, array $inv, float $rate): array
    {
        $none = ['active' => false, 'partial' => false, 'multi' => false, 'base' => 0.0, 'foreign_base' => 0.0,
            'drawn_vat' => 0.0, 'item_ids' => [], 'groups' => []];
        if ((string) ($inv['invoice_type'] ?? 'invoice') !== 'invoice') {
            return $none;
        }
        $parentId = (int) ($inv['parent_invoice_id'] ?? 0);
        $parent = $parentId > 0 ? $this->fetchDocHeader('invoices', $supplierId, $parentId) : null;
        $parentProforma = $parent !== null && (string) ($parent['invoice_type'] ?? '') === 'proforma' ? $parentId : 0;

        // Odpočtové řádky po zálohách: vyznačená záloha řádku, jinak záloha z hlavičky.
        $items = $this->db->pdo()->prepare(
            'SELECT id, advance_invoice_id, total_without_vat, total_vat, import_tax_base_czk, import_tax_vat_czk
               FROM invoice_items ii
              WHERE ii.invoice_id = ? AND ' . AdvanceDrawSql::deductionLine('ii')
        );
        $items->execute([$invoiceId]);
        $rows = $items->fetchAll(\PDO::FETCH_ASSOC);
        $byAdvance = [];
        foreach ($rows as $row) {
            $advance = (int) ($row['advance_invoice_id'] ?? 0) ?: $parentProforma;
            if ($advance > 0) {
                $byAdvance[$advance][] = $row;
            }
        }
        if (array_diff(array_keys($byAdvance), [$parentProforma]) !== []) {
            return $this->multiAdvanceDeduction($supplierId, $invoiceId, $inv, $rate, $parentProforma, $byAdvance);
        }
        if ($parentProforma === 0) {
            return $none;
        }

        [$taxDocs, $ddkpGross, $drawnVat] = $this->advanceTaxDocuments($supplierId, $parentId);
        if ($taxDocs === 0) {
            return $none;
        }

        // Jediná záloha (z hlavičky): všechny odpočtové řádky faktury jsou její.
        [$base, $foreignBase, $gross, $ids] = self::deductionTotals($rows, $rate);

        // Celé vyúčtování jedinou fakturou odečítá přesně DDKP. Jinak jde o postupné čerpání
        // zálohy víc fakturami (AdvancePartialDrawdown): každá nese kladný odpočet a všechny
        // dohromady nesmí odečíst víc, než DDKP přiznaly. Faktura bez odpočtu (smazaný
        // v konceptu, ručně navázaná) zůstává nejednoznačná v obou případech.
        $partial = false;
        if (abs($gross - $ddkpGross) > self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
            $drawnTotal = $this->advanceDrawnGross($supplierId, $parentId, $invoiceId, $gross, $rate);
            // Odečet úhrad bez DDKP v hlavičce (advance_paid_amount) patří jen k celému
            // vyúčtování — při postupném čerpání by zúčtování nešlo rozdělit mezi faktury.
            $partial = self::cents($gross) > 0
                && self::cents($this->advancePaidOff($supplierId, $invoiceId)) === 0
                && $drawnTotal <= $ddkpGross + self::ADVANCE_DEDUCTION_TOLERANCE_CZK;
            if (!$partial) {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    sprintf(
                        'Vyúčtovací faktura #%d odečítá zálohu %.2f Kč, ale daňové doklady k platbě proformy #%d '
                            . 'přiznaly %.2f Kč (všechny vyúčtovací faktury proformy odečítají %.2f Kč). '
                            . 'Odpočtové řádky (§ 37a) musí odpovídat vystaveným daňovým dokladům, nebo při postupném '
                            . 'čerpání zálohy nesmí dohromady přesáhnout jejich částku — jinak nejde určit výnos ani '
                            . 'zúčtování zálohy. Oprav odpočtové řádky, nebo zaúčtuj ručně.',
                        $invoiceId,
                        $gross,
                        $parentId,
                        $ddkpGross,
                        $drawnTotal,
                    ),
                );
            }
        }

        return [
            'active'       => true,
            'partial'      => $partial,
            'multi'        => false,
            'base'         => round($base, 2),
            'foreign_base' => round($foreignBase, 2),
            'drawn_vat'    => round($drawnVat, 2),
            'item_ids'     => $ids,
            'groups'       => [],
        ];
    }

    /**
     * Faktura čerpá víc záloh (nebo zálohu odlišnou od hlavičky): každá záloha musí mít
     * živý DDKP, faktura z ní odečítá kladný odpočet a všechny faktury dohromady z ní
     * nesmí odečíst víc, než DDKP přiznaly. Každá záloha se pak zúčtuje svým základem
     * stejně jako postupné čerpání. Odečet úhrady bez DDKP v hlavičce (advance_paid_amount)
     * nejde mezi zálohy rozdělit, a záloha z hlavičky bez vlastních odpočtových řádků taky ne.
     *
     * @param array<int, list<array<string,mixed>>> $byAdvance odpočtové řádky po zálohách
     * @return array{active:bool, partial:bool, multi:bool, base:float, foreign_base:float, drawn_vat:float, item_ids:list<int>,
     *               groups:list<array{advance_id:int, parent:array<string,mixed>, base:float, foreign_base:float, drawn_vat:float, remaining_after:float}>}
     */
    private function multiAdvanceDeduction(int $supplierId, int $invoiceId, array $inv, float $rate, int $parentProforma, array $byAdvance): array
    {
        if ($parentProforma > 0 && !isset($byAdvance[$parentProforma])) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Vyúčtovací faktura #' . $invoiceId . ' čerpá odpočtovými řádky zálohy ' . implode(', ', array_map(static fn (int $id): string => '#' . $id, array_keys($byAdvance)))
                    . ', ale záloha z hlavičky #' . $parentProforma . ' na ní žádný odpočet nemá, zúčtování záloh nejde určit. '
                    . 'Oprav čerpání záloh v detailu faktury, nebo zaúčtuj ručně.',
            );
        }
        if (self::cents($this->advancePaidOff($supplierId, $invoiceId)) !== 0) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Vyúčtovací faktura #' . $invoiceId . ' čerpá víc záloh a zároveň odečítá v hlavičce úhradu zálohy bez daňového '
                    . 'dokladu. Odečet úhrady nejde přiřadit žádné ze záloh. Zruš odečet úhrady, nebo zaúčtuj ručně.',
            );
        }
        ksort($byAdvance);
        $groups = [];
        $allIds = [];
        $sumBase = 0.0;
        $sumForeign = 0.0;
        $sumVat = 0.0;
        foreach ($byAdvance as $advanceId => $rows) {
            $header = $this->fetchDocHeader('invoices', $supplierId, $advanceId);
            if ($header === null || (string) ($header['invoice_type'] ?? '') !== 'proforma') {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    'Odpočtový řádek vyúčtovací faktury #' . $invoiceId . ' čerpá doklad #' . $advanceId
                        . ', který není zálohovou fakturou firmy. Zúčtování zálohy nejde určit.',
                );
            }
            [$taxDocs, $ddkpGross, $drawnVat] = $this->advanceTaxDocuments($supplierId, $advanceId);
            if ($taxDocs === 0) {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    'Vyúčtovací faktura #' . $invoiceId . ' čerpá zálohu #' . $advanceId . ', která nemá živý daňový doklad '
                        . 'k platbě. Odpočtem § 37a lze čerpat jen zálohu s daňovým dokladem.',
                );
            }
            [$base, $foreignBase, $gross, $ids] = self::deductionTotals($rows, $rate);
            $drawnTotal = $this->advanceDrawnGross($supplierId, $advanceId, $invoiceId, $gross, $rate);
            if (self::cents($gross) <= 0 || $drawnTotal > $ddkpGross + self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    sprintf(
                        'Vyúčtovací faktura #%d odečítá ze zálohy #%d %.2f Kč, ale její daňové doklady k platbě přiznaly '
                            . '%.2f Kč (všechny vyúčtovací faktury zálohy odečítají %.2f Kč). Odpočty jedné zálohy nesmí '
                            . 'dohromady přesáhnout její daňové doklady. Oprav čerpání záloh, nebo zaúčtuj ručně.',
                        $invoiceId,
                        $advanceId,
                        $gross,
                        $ddkpGross,
                        $drawnTotal,
                    ),
                );
            }
            $groups[] = [
                'advance_id'     => $advanceId,
                'parent'         => $header,
                'base'           => round($base, 2),
                'foreign_base'   => round($foreignBase, 2),
                'drawn_vat'      => round($drawnVat, 2),
                // Zbytek zálohy po čerpání všech nestornovaných faktur ({@see AdvanceOverpaymentPolicy}).
                'remaining_after' => round($ddkpGross - $drawnTotal, 2),
            ];
            $allIds = [...$allIds, ...$ids];
            $sumBase += $base;
            $sumForeign += $foreignBase;
            $sumVat += $drawnVat;
        }

        return [
            'active'       => true,
            'partial'      => true,
            'multi'        => true,
            'base'         => round($sumBase, 2),
            'foreign_base' => round($sumForeign, 2),
            'drawn_vat'    => round($sumVat, 2),
            'item_ids'     => $allIds,
            'groups'       => $groups,
        ];
    }

    /**
     * Živé DDKP proformy: počet, Σ částky s daní (v Kč, i OSS) a Σ daně zaúčtovaných DDKP
     * (DPH evidence, stejný zdroj jako zaúčtování DDKP). Nezaúčtovaný DDKP s daní je hlasitá
     * chyba, stejně jako DDKP jen s daní OSS.
     *
     * DDKP převzatý z počátečních stavů ({@see OpeningBalanceDocuments}) se jako uplatněný
     * bere bez vlastního zápisu: daň přiznal předchozí systém a otevírací zápis nese na 324
     * už jen zálohu po dani. Zaúčtovat ho nejde ({@see buildFromInvoice}).
     *
     * @return array{0:int, 1:float, 2:float}
     */
    private function advanceTaxDocuments(int $supplierId, int $proformaId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT td.id, td.varsymbol, td.tax_date, td.issue_date, "
                    . DocumentPostingGroup::activePostingExistsSql("'invoice'", 'td.id', 'td.supplier_id') . " AS posted, "
                    . OpeningBalanceDocuments::inOpeningSql('invoice', 'td') . " AS in_opening
               FROM invoices td
              WHERE td.supplier_id = ? AND td.invoice_type = 'tax_document'
                AND td.status NOT IN ('draft', 'cancelled')
                AND (td.parent_invoice_id = ?
                     OR td.id IN (SELECT p.tax_document_invoice_id FROM invoice_payments p
                                   WHERE p.invoice_id = ? AND p.tax_document_invoice_id IS NOT NULL))
              ORDER BY td.id"
        );
        $stmt->execute([$supplierId, $proformaId, $proformaId]);
        $taxDocs = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $ddkpGross = 0.0;
        $drawnVat = 0.0;
        foreach ($taxDocs as $td) {
            $label = ($td['varsymbol'] ?: '#' . $td['id']);
            [$tdNet, $tdVat] = $this->ledgerTotals(
                $supplierId,
                'sale',
                (int) $td['id'],
                (string) ($td['tax_date'] ?? $td['issue_date']),
                (string) $td['issue_date'],
            );
            $tdHeader = $this->fetchDocHeader('invoices', $supplierId, (int) $td['id']);
            [$tdOssNet, $tdOssVat] = $this->ossItemTotals((int) $td['id'], $this->fxRate($tdHeader ?? []));
            $ddkpGross += $tdNet + $tdVat + $tdOssNet + $tdOssVat;

            if ((int) $td['posted'] !== 1 && (int) $td['in_opening'] !== 1) {
                if (self::cents($tdVat) === 0 && self::cents($tdOssVat) !== 0) {
                    throw new PostingException(
                        'advance_tax_document_oss',
                        'Daňový doklad k přijaté platbě ' . $label . ' k proformě #' . $proformaId . ' nese jen daň OSS. '
                            . 'Samostatně se neúčtuje: v režimu OSS se daň z úplaty přiznává v OSS přiznání '
                            . 'a daňový doklad k záloze se nevydává. Doklad stornuj a vyúčtování vystav bez něj, '
                            . 'nebo zúčtuj zálohu ručním zápisem.',
                    );
                }
                if (self::cents($tdVat) !== 0) {
                    throw new PostingException(
                        'advance_tax_document_unposted',
                        'Daňový doklad k přijaté platbě ' . $label . ' k proformě #' . $proformaId
                            . ' není zaúčtovaný — zaúčtuj ho před vyúčtovací fakturou.',
                    );
                }
                continue; // bez daně (neplátce): ze zálohy nic neodčerpal
            }
            $drawnVat += $tdVat;
        }

        return [count($taxDocs), $ddkpGross, $drawnVat];
    }

    /**
     * Σ základu (Kč, po řádcích), základu v měně dokladu a částky s daní (Kč) odpočtových řádků.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{0:float, 1:float, 2:float, 3:list<int>}
     */
    private static function deductionTotals(array $rows, float $rate): array
    {
        $foreignBase = 0.0;
        $base = 0.0;
        $gross = 0.0;
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['id'];
            $foreignBase += -(float) $row['total_without_vat'];
            $base -= IssuedCzkAmounts::itemBase($row, $rate);
            $gross -= ($row['import_tax_base_czk'] ?? null) !== null || ($row['import_tax_vat_czk'] ?? null) !== null
                ? IssuedCzkAmounts::itemBase($row, $rate) + IssuedCzkAmounts::itemVat($row, $rate)
                : round(((float) $row['total_without_vat'] + (float) $row['total_vat']) * $rate, 2);
        }
        return [$base, $foreignBase, $gross, $ids];
    }

    private function advancePaidOff(int $supplierId, int $invoiceId): float
    {
        $stmt = $this->db->pdo()->prepare('SELECT advance_paid_amount FROM invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$invoiceId, $supplierId]);
        return (float) $stmt->fetchColumn();
    }

    /**
     * Σ odpočtu zálohy (s DPH, v Kč) na všech nestornovaných vyúčtovacích fakturách proformy.
     * Odpočet vyúčtovávané faktury se bere z jejích řádků už spočítaný (`$ownGross`), ostatní
     * faktury kurzem dokladu vyúčtovávané faktury — postupné čerpání je jen ve stejné měně.
     * Odpočtové řádky zálohy určuje {@see AdvanceDrawSql::advanceLines()}.
     */
    private function advanceDrawnGross(int $supplierId, int $proformaId, int $invoiceId, float $ownGross, float $rate): float
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT -COALESCE(SUM(CASE WHEN d.import_tax_base_czk IS NULL AND d.import_tax_vat_czk IS NULL
                                      THEN d.total_with_vat ELSE 0 END), 0) AS foreign_gross,
                    -COALESCE(SUM(COALESCE(d.import_tax_base_czk, 0) + COALESCE(d.import_tax_vat_czk, 0)), 0) AS gross_czk
               FROM (' . AdvanceDrawSql::advanceLines('?', '?') . ") d
              WHERE d.status <> 'cancelled' AND d.final_id <> ?"
        );
        $stmt->execute([$proformaId, $supplierId, $supplierId, $proformaId, $invoiceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return round($ownGross + (float) $row['gross_czk'] + round((float) $row['foreign_gross'] * $rate, 2), 2);
    }

    /** Nestornované vyúčtovací faktury proformy: vazba dokladu nebo vyznačený odpočtový řádek. */
    private function activeFinalInvoiceCount(int $supplierId, int $proformaId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM (' . AdvanceDrawSql::finalIds('?', '?') . ") fx
               JOIN invoices i ON i.id = fx.id
              WHERE i.supplier_id = ? AND i.status <> 'cancelled'"
        );
        $stmt->execute([$supplierId, $proformaId, $proformaId, $supplierId, $supplierId]);
        return (int) $stmt->fetchColumn();
    }
    /** @return array{active:bool, base:float, foreign_base:float, vat:float, gross:float, item_ids:list<int>} */
    private static function noPurchaseDeduction(): array
    {
        return ['active' => false, 'base' => 0.0, 'foreign_base' => 0.0, 'foreign_gross' => 0.0, 'vat' => 0.0, 'gross' => 0.0, 'item_ids' => []];
    }

    /**
     * Odpočet poskytnuté zálohy, který přijatá faktura SKUTEČNĚ nese: Σ odpočtových řádků
     * ({@see PurchaseAdvanceDeduction}) jako kladná čísla, základ a daň v Kč po řádcích
     * (stejné zaokrouhlení jako vydaná strana v {@see deductionTotals}) a základ v měně
     * dokladu pro cizoměnovou stopu závazku. Shodu s DDKP hlídá
     * {@see appendDeductedAdvanceSettlementPurchase}.
     *
     * Hlasitě odmítá odpočet na jiném dokladu než konečné faktuře a odpočet zálohy, kterou
     * faktura nevyúčtovává: jedinou zálohu nese hlavička, víc záloh řádky čerpání
     * ({@see PurchaseAdvanceLinks}). `by_advance` = tentýž odpočet po zálohách pro
     * zúčtování každé zálohy zvlášť.
     *
     * @param array<string,mixed> $pi
     * @return array{active:bool, base:float, foreign_base:float, vat:float, gross:float, item_ids:list<int>,
     *               by_advance?:array<int,array{active:bool, base:float, foreign_base:float, vat:float, gross:float, item_ids:list<int>}>}
     */
    private function purchaseAdvanceDeduction(int $supplierId, int $purchaseInvoiceId, array $pi, float $rate): array
    {
        $rows = (new PurchaseAdvanceDeduction($this->db))->deductionRows($purchaseInvoiceId);
        if ($rows === []) {
            return self::noPurchaseDeduction();
        }
        if ((string) ($pi['document_kind'] ?? 'invoice') !== 'invoice') {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Přijatý doklad #' . $purchaseInvoiceId . ' nese odpočet zálohy, ale zálohu vyúčtovává jen konečná faktura. '
                    . 'Zrušte označení odpočtu zálohy na řádku.',
            );
        }
        $headerAdvance = (int) ($pi['advance_purchase_invoice_id'] ?? 0);
        $linked = $headerAdvance > 0 ? [$headerAdvance] : (new PurchaseAdvanceLinks($this->db))->advanceIds($supplierId, $purchaseInvoiceId);
        $base = 0.0;
        $foreignBase = 0.0;
        $foreignGross = 0.0;
        $vat = 0.0;
        $ids = [];
        $byAdvance = [];
        $vatByRate = [];
        foreach ($rows as $row) {
            $advanceId = $row['advance_purchase_invoice_id'];
            if (!in_array($advanceId, $linked, true)) {
                throw new PostingException(
                    'advance_settlement_ambiguous',
                    'Přijatá faktura #' . $purchaseInvoiceId . ' odečítá řádkem zálohu #' . $advanceId
                        . ($headerAdvance > 0
                            ? ', ale vyúčtovává zálohu #' . $headerAdvance . '.'
                            : ($linked !== []
                                ? ', ale vyúčtovává zálohy #' . implode(', #', $linked) . '.'
                                : ', ale není se zálohou propojená.'))
                        . ' Propojte fakturu se zálohou, kterou odečítá, nebo opravte odpočtový řádek.',
                );
            }
            $rowBase = round(-$row['total_without_vat'] * $rate, 2);
            $rowVat = round(-$row['total_vat'] * $rate, 2);
            $ids[] = $row['id'];
            $foreignBase += -$row['total_without_vat'];
            $foreignGross += -$row['total_with_vat'];
            $base += $rowBase;
            $vat += $rowVat;
            $key = VatRateResolver::rateKey($row['vat_rate_snapshot']);
            $vatByRate[$key] = ($vatByRate[$key] ?? 0.0) + $rowVat;
            $byAdvance[$advanceId] ??= self::noPurchaseDeduction();
            $byAdvance[$advanceId]['active'] = true;
            $byAdvance[$advanceId]['item_ids'][] = $row['id'];
            $byAdvance[$advanceId]['foreign_base'] = round($byAdvance[$advanceId]['foreign_base'] - $row['total_without_vat'], 2);
            $byAdvance[$advanceId]['base'] = round($byAdvance[$advanceId]['base'] + $rowBase, 2);
            $byAdvance[$advanceId]['vat'] = round($byAdvance[$advanceId]['vat'] + $rowVat, 2);
            $byAdvance[$advanceId]['gross'] = round($byAdvance[$advanceId]['base'] + $byAdvance[$advanceId]['vat'], 2);
        }
        return [
            'active'       => true,
            'base'         => round($base, 2),
            'foreign_base' => round($foreignBase, 2),
            'foreign_gross' => round($foreignGross, 2),
            'vat'          => round($vat, 2),
            'gross'        => round($base + $vat, 2),
            'item_ids'     => $ids,
            'by_advance'   => $byAdvance,
            'vat_by_rate'  => $vatByRate,
        ];
    }

    /** @return list<int> živé DDKP zálohy ({@see PurchaseAdvanceDeduction::taxDocuments()}) */
    private function purchaseTaxDocumentIds(int $supplierId, int $advanceId, bool $advanceIsStandaloneDdkp): array
    {
        $ids = array_map(
            static fn (array $r): int => (int) $r['id'],
            (new PurchaseAdvanceDeduction($this->db))->taxDocuments($supplierId, $advanceId),
        );
        // Samostatný DDKP ve stavu konceptu nic neuplatnil: zúčtuje se jako běžná záloha.
        return $advanceIsStandaloneDdkp ? array_values(array_intersect($ids, [$advanceId])) : $ids;
    }

    /**
     * Zúčtování zálohy s DDKP na konečné faktuře, která zálohu odečítá odpočtovým řádkem.
     *
     *   - DDKP s daní musí být zaúčtované (jinak by zbytek zálohy vyšel z daně, která
     *     na 314 ještě neleží),
     *   - odpočet (základ i daň, v Kč) musí sedět s DDKP v toleranci
     *     {@see ADVANCE_DEDUCTION_TOLERANCE_CZK}, stejně jako na vydané straně,
     *   - zálohu nesmí současně odečítat hlavička (`advance_paid_amount`),
     *   - zaúčtovaná úhrada zálohy po dani DDKP (= zbytek zálohy na 314) musí sedět se
     *     základem odpočtu; jinak část zálohy faktura nevyúčtovává a zúčtování nejde určit.
     *
     * Zúčtuje se celý zbytek zálohy 321 MD / 314 D, takže 314 zálohy skončí na nule.
     * Převyšuje-li záloha plnění, zůstane přeplatek na 321 jako pohledávka za dodavatelem
     * (konečná faktura má zápornou částku k úhradě). Zálohu odečítanou postupně víc
     * fakturami, nebo touto jen zčásti, zúčtuje {@see appendPartialDeductedAdvanceSettlementPurchase}.
     *
     * @param array<string,mixed> $pi
     * @param array<string,mixed> $adv
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}> $lines
     * @param array{active:bool, base:float, foreign_base:float, vat:float, gross:float, item_ids:list<int>} $deduction
     */
    private function appendDeductedAdvanceSettlementPurchase(int $supplierId, array $pi, array $adv, bool $advIsStandaloneDdkp, array &$lines, string $documentSaldo, array $deduction, string $entryDate, bool $headerHoldsOtherAdvances = false): void
    {
        $advId = (int) $adv['id'];
        $finalId = (int) $pi['id'];
        $what = $advIsStandaloneDdkp
            ? 'Doklad #' . $advId . ' je samostatný daňový doklad k platbě (DDKP)'
            : 'Poskytnutá záloha #' . $advId . ' má daňový doklad k platbě (DDKP)';
        $ddkpNet = 0.0;
        $ddkpVat = 0.0;
        $unposted = null;
        foreach ($this->purchaseTaxDocumentIds($supplierId, $advId, $advIsStandaloneDdkp) as $ddkpId) {
            $header = $advIsStandaloneDdkp ? $adv : $this->fetchDocHeader('purchase_invoices', $supplierId, $ddkpId);
            if ($header === null) {
                continue;
            }
            [$tdNet, $tdVat] = $this->purchaseLedgerTotals($supplierId, $ddkpId, $header, $this->fxRate($header), 'full');
            if ($unposted === null && self::cents($tdVat) !== 0
                && !(new DocumentPostingGroup($this->db))->hasActive($supplierId, 'purchase_invoice', $ddkpId)) {
                $unposted = $ddkpId;
            }
            $ddkpNet += $tdNet;
            $ddkpVat += $tdVat;
        }
        $ddkpNet = round($ddkpNet, 2);
        $ddkpVat = round($ddkpVat, 2);

        if (!$deduction['active']) {
            $finalVat = round((float) ($pi['total_vat'] ?? 0) * $this->fxRate($pi), 2);
            throw new PostingException(
                'advance_settlement_ambiguous',
                $what . ', ale konečná faktura #' . $finalId . ' zálohu neodečítá. DPH z DDKP '
                    . number_format($ddkpVat, 2, ',', ' ') . ' Kč je už uplatněná, faktura by ji s DPH '
                    . number_format($finalVat, 2, ',', ' ') . ' Kč uplatnila podruhé (doúčtovat zbývá jen '
                    . number_format(round($finalVat - $ddkpVat, 2), 2, ',', ' ') . ' Kč). Doplňte na fakturu odpočet zálohy '
                    . '(v detailu faktury „Doplnit odpočet zálohy z DDKP"), jak ho uvádí doklad dodavatele.',
            );
        }
        if ($unposted !== null) {
            throw new PostingException(
                'advance_tax_document_unposted',
                'Daňový doklad k platbě #' . $unposted . ' k záloze #' . $advId . ' není zaúčtovaný — zaúčtujte ho před konečnou fakturou.',
            );
        }
        // Zálohu odečítá víc konečných faktur, nebo tahle jen její část: postupné čerpání.
        // Vyúčtování jedinou fakturou celým DDKP zůstává beze změny níž.
        $others = (new PurchaseAdvanceDeduction($this->db))->drawnByOthersCzk($supplierId, $advId, $finalId);
        if (self::cents($others['base']) !== 0 || self::cents($others['vat']) !== 0
            || abs($deduction['base'] - $ddkpNet) > self::ADVANCE_DEDUCTION_TOLERANCE_CZK
            || abs($deduction['vat'] - $ddkpVat) > self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
            $this->appendPartialDeductedAdvanceSettlementPurchase(
                $supplierId, $pi, $adv, $advIsStandaloneDdkp, $lines, $documentSaldo, $deduction,
                $ddkpNet, $ddkpVat, $others, $entryDate, $headerHoldsOtherAdvances,
            );
            return;
        }
        if (abs($deduction['base'] - $ddkpNet) > self::ADVANCE_DEDUCTION_TOLERANCE_CZK
            || abs($deduction['vat'] - $ddkpVat) > self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                sprintf(
                    'Konečná faktura #%d odečítá zálohu se základem %.2f Kč a DPH %.2f Kč, ale daňové doklady k platbě '
                        . 'zálohy #%d uvádějí základ %.2f Kč a DPH %.2f Kč. Odpočet zálohy musí odpovídat daňovým dokladům, '
                        . 'jinak nejde určit náklad ani zúčtování zálohy. Opravte odpočtový řádek, nebo zaúčtujte ručně.',
                    $finalId,
                    $deduction['base'],
                    $deduction['vat'],
                    $advId,
                    $ddkpNet,
                    $ddkpVat,
                ),
            );
        }
        // Faktura s víc zálohami nese v hlavičce uhrazené zálohy BEZ DDKP; ty se zúčtují
        // každá zvlášť a tuhle zálohu hlavička neodečítá.
        if (!$headerHoldsOtherAdvances && self::cents((float) ($pi['advance_paid_amount'] ?? 0)) !== 0) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Konečná faktura #' . $finalId . ' odečítá zálohu odpočtovým řádkem a zároveň v hlavičce (Uhrazená záloha '
                    . number_format((float) $pi['advance_paid_amount'], 2, ',', ' ') . '). Záloha by se odečetla dvakrát. '
                    . 'Uhrazenou zálohu v hlavičce vynulujte.',
            );
        }

        $remaining = round($this->postedAdvancePaid($supplierId, $adv, $entryDate) - $ddkpVat, 2);
        if (self::cents($remaining) <= 0) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                $what . ', ale k záloze není zaúčtovaná úhrada (banka/pokladna) převyšující jeho daň — zúčtování zálohy '
                    . 'nelze určit. Zaúčtujte úhradu zálohy, nebo zúčtování ručně.',
            );
        }
        if (abs($remaining - $deduction['base']) > self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                sprintf(
                    'Záloha #%d: zaúčtovaná úhrada po odečtu DPH daňových dokladů je %.2f Kč, ale konečná faktura #%d '
                        . 'odečítá základ %.2f Kč. Část zálohy by na účtu záloh zůstala bez vyúčtování (nebo by se přečerpala). '
                        . 'Zkontrolujte úhradu zálohy a odpočtový řádek, nebo zaúčtujte ručně.',
                    $advId,
                    $remaining,
                    $finalId,
                    $deduction['base'],
                ),
            );
        }

        ['debit' => $draw, 'credit' => $advAcc, 'on_saldo' => $onSaldo] = $this->purchaseAdvanceSettlementAccounts($supplierId, $advId, $documentSaldo);
        if ($onSaldo) {
            return; // záloha vedená přímo na závazku, pár se vyruší
        }
        $lines[] = $this->pairHint($this->line($draw, 'debit', $remaining, null), 'pair_group', 'advance');
        $lines[] = $this->pairHint($this->line($advAcc, 'credit', $remaining, null), 'pair_group', 'advance');
        $this->appendAdvanceVatTransfer($supplierId, $advId, $advIsStandaloneDdkp, $advAcc, $lines);
    }

    /**
     * Zúčtování zálohy s DDKP, kterou konečné faktury odečítají postupně: každá nese odpočtové
     * řádky jen za svou část DDKP ({@see PurchaseAdvanceDeduction::drawdown()}). Zrcadlo vydané
     * strany ({@see appendPartialAdvanceSettlementSale}):
     *   - odpočet téhle faktury i všech konečných faktur zálohy dohromady (základ i daň, v Kč)
     *     nesmí převýšit DDKP o víc než {@see ADVANCE_DEDUCTION_TOLERANCE_CZK},
     *   - zálohu nesmí současně odečítat hlavička (`advance_paid_amount`),
     *   - zaúčtovaná úhrada zálohy po dani DDKP a základu ostatních faktur musí základ
     *     odpočtu pokrýt,
     *   - odpočet, který zálohu nevyčerpá, nesmí převýšit částku faktury před odpočtem
     *     ({@see PurchaseAdvanceDeduction::assertPartialWithinInvoice()}), ledaže je faktura
     *     označená jako vyúčtování s přeplatkem (`advance_overpayment`).
     * Zúčtuje se základ odpočtu 321 MD / 314 D. Faktura, jejíž odpočet zálohu vyčerpá,
     * zúčtuje přesný zbytek zálohy na 314 stejně jako vyúčtování jedinou fakturou, takže 314
     * skončí na nule i při haléřových rozdílech odpočtových řádků. Daň DDKP vedenou na jiném
     * účtu 314 převede ({@see appendAdvanceVatTransfer}) jen v podílu daně téhle faktury.
     *
     * @param array<string,mixed> $pi
     * @param array<string,mixed> $adv
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}> $lines
     * @param array{active:bool, base:float, foreign_base:float, vat:float, gross:float, item_ids:list<int>} $deduction odpočet téhle faktury
     * @param array{base:float, vat:float} $others odpočet zálohy ostatními konečnými fakturami v Kč
     */
    private function appendPartialDeductedAdvanceSettlementPurchase(
        int $supplierId,
        array $pi,
        array $adv,
        bool $advIsStandaloneDdkp,
        array &$lines,
        string $documentSaldo,
        array $deduction,
        float $ddkpNet,
        float $ddkpVat,
        array $others,
        string $entryDate,
        bool $headerHoldsOtherAdvances,
    ): void {
        $advId = (int) $adv['id'];
        $finalId = (int) $pi['id'];
        $sumBase = round($deduction['base'] + $others['base'], 2);
        $sumVat = round($deduction['vat'] + $others['vat'], 2);
        if (self::cents($deduction['base']) <= 0
            || $sumBase > $ddkpNet + self::ADVANCE_DEDUCTION_TOLERANCE_CZK
            || $sumVat > $ddkpVat + self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                sprintf(
                    'Konečná faktura #%d odečítá zálohu se základem %.2f Kč a DPH %.2f Kč, všechny konečné faktury zálohy #%d '
                        . 'dohromady základ %.2f Kč a DPH %.2f Kč, ale daňové doklady k platbě zálohy uvádějí základ %.2f Kč '
                        . 'a DPH %.2f Kč. Odpočty zálohy nesmí dohromady převýšit daňové doklady, jinak nejde určit náklad '
                        . 'ani zúčtování zálohy. Opravte odpočtové řádky, nebo zaúčtujte ručně.',
                    $finalId,
                    $deduction['base'],
                    $deduction['vat'],
                    $advId,
                    $sumBase,
                    $sumVat,
                    $ddkpNet,
                    $ddkpVat,
                ),
            );
        }
        if (!$headerHoldsOtherAdvances && self::cents((float) ($pi['advance_paid_amount'] ?? 0)) !== 0) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Konečná faktura #' . $finalId . ' odečítá zálohu odpočtovým řádkem a zároveň v hlavičce (Uhrazená záloha '
                    . number_format((float) $pi['advance_paid_amount'], 2, ',', ' ') . '). Záloha by se odečetla dvakrát. '
                    . 'Uhrazenou zálohu v hlavičce vynulujte.',
            );
        }

        $available = round($this->postedAdvancePaid($supplierId, $adv, $entryDate) - $ddkpVat - $others['base'], 2);
        $exhausts = abs($sumBase - $ddkpNet) <= self::ADVANCE_DEDUCTION_TOLERANCE_CZK
            && abs($sumVat - $ddkpVat) <= self::ADVANCE_DEDUCTION_TOLERANCE_CZK;
        // Částečné čerpání jen do částky faktury před odpočtem téhle zálohy (v Kč), přeplatek
        // smí vzniknout jen u čerpání, které zálohu vyčerpá.
        try {
            PurchaseAdvanceDeduction::assertPartialWithinInvoice(
                '#' . $advId,
                $deduction['gross'],
                round((float) ($pi['total_with_vat'] ?? 0) * $this->fxRate($pi) + $deduction['gross'], 2),
                $exhausts,
                self::ADVANCE_DEDUCTION_TOLERANCE_CZK,
                (new PurchaseAdvanceDeduction($this->db))->finalAllowsOverpayment($supplierId, $finalId),
            );
        } catch (\MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException $e) {
            throw new PostingException('advance_settlement_ambiguous', 'Konečná faktura #' . $finalId . ': ' . $e->getMessage());
        }
        if ($exhausts ? abs($available - $deduction['base']) > self::ADVANCE_DEDUCTION_TOLERANCE_CZK
                      : $deduction['base'] > $available + self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                sprintf(
                    'Záloha #%d: zaúčtovaná úhrada po odečtu DPH daňových dokladů a základu, který odečítají ostatní konečné '
                        . 'faktury, je %.2f Kč, ale konečná faktura #%d odečítá základ %.2f Kč%s. Část zálohy by na účtu záloh '
                        . 'zůstala bez vyúčtování (nebo by se přečerpala). Zkontrolujte úhradu zálohy a odpočtové řádky, '
                        . 'nebo zaúčtujte ručně.',
                    $advId,
                    max(0.0, $available),
                    $finalId,
                    $deduction['base'],
                    $exhausts ? ' a zálohu tím vyčerpává' : '',
                ),
            );
        }
        $amount = $exhausts ? $available : $deduction['base'];

        ['debit' => $draw, 'credit' => $advAcc, 'on_saldo' => $onSaldo] = $this->purchaseAdvanceSettlementAccounts($supplierId, $advId, $documentSaldo);
        if ($onSaldo || self::cents($amount) <= 0) {
            return;
        }
        $lines[] = $this->pairHint($this->line($draw, 'debit', $amount, null), 'pair_group', 'advance');
        $lines[] = $this->pairHint($this->line($advAcc, 'credit', $amount, null), 'pair_group', 'advance');
        $this->appendAdvanceVatTransfer($supplierId, $advId, $advIsStandaloneDdkp, $advAcc, $lines, [
            'total'  => $ddkpVat,
            'before' => $others['vat'],
            'draw'   => $exhausts ? round($ddkpVat - $others['vat'], 2) : $deduction['vat'],
        ]);
    }

    /**
     * Neplátce k DUZP konečné faktury daňové doklady k zálohám neuplatňuje: DDKP zálohy se
     * u něj neúčtují (nemají daň v evidenci) a záloha leží na 314 v plné zaplacené výši.
     * Zaúčtovaný DDKP (z doby registrace) znamená uplatněnou daň, pak platí běžná pravidla.
     */
    private function nonPayerIgnoresTaxDocuments(int $supplierId, array $pi, int $advanceId, bool $advanceIsStandaloneDdkp): bool
    {
        $ids = $this->purchaseTaxDocumentIds($supplierId, $advanceId, $advanceIsStandaloneDdkp);
        if ($ids === [] || $this->purchasePayerAtTaxDate($supplierId, $pi)) {
            return false;
        }
        $groups = new DocumentPostingGroup($this->db);
        foreach ($ids as $id) {
            if ($groups->hasActive($supplierId, 'purchase_invoice', $id)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Záloha z počátečních stavů nese v předchozím programu uplatněnou daň. U neplátce
     * k DUZP konečné faktury nejde poznat, jestli na 314 leží základ, nebo celá záloha.
     */
    private function assertOpeningAdvanceNotNonPayer(int $supplierId, array $pi, int $advanceId, array $deduction): void
    {
        if ($deduction['active'] && !$this->purchasePayerAtTaxDate($supplierId, $pi)) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Přijatá faktura #' . (int) $pi['id'] . ' odečítá řádkem zálohu #' . $advanceId . ' z počátečních stavů, '
                    . 'ale firma není k jejímu DUZP plátcem DPH. Vyúčtování takové zálohy se automaticky neúčtuje, '
                    . 'zaúčtujte ho ručně.',
            );
        }
    }

    /**
     * Zúčtování zálohy na konečné faktuře neplátce, která zálohu odečítá odpočtovým řádkem.
     * Odpočet vrátil do nákladu i závazku celou částku s DPH ({@see buildFromPurchaseInvoice}),
     * zúčtuje se proto celá zaplacená záloha 321 MD / 314 D a musí s odpočtem sedět.
     *
     * @param array<string,mixed> $pi
     * @param array<string,mixed> $adv
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}> $lines
     * @param array{active:bool, base:float, foreign_base:float, vat:float, gross:float, item_ids:list<int>} $deduction
     */
    private function appendNonPayerDeductedAdvanceSettlementPurchase(int $supplierId, array $pi, array $adv, array &$lines, string $documentSaldo, array $deduction, string $entryDate, bool $headerHoldsOtherAdvances = false): void
    {
        $advId = (int) $adv['id'];
        $finalId = (int) $pi['id'];
        if (!$headerHoldsOtherAdvances && self::cents((float) ($pi['advance_paid_amount'] ?? 0)) !== 0) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                'Konečná faktura #' . $finalId . ' odečítá zálohu odpočtovým řádkem a zároveň v hlavičce (Uhrazená záloha '
                    . number_format((float) $pi['advance_paid_amount'], 2, ',', ' ') . '). Záloha by se odečetla dvakrát. '
                    . 'Uhrazenou zálohu v hlavičce vynulujte.',
            );
        }
        $paid = round($this->postedAdvancePaid($supplierId, $adv, $entryDate), 2);
        if (abs($paid - $deduction['gross']) > self::ADVANCE_DEDUCTION_TOLERANCE_CZK) {
            throw new PostingException(
                'advance_settlement_ambiguous',
                sprintf(
                    'Záloha #%d: zaúčtovaná úhrada je %.2f Kč, ale konečná faktura #%d odečítá zálohu %.2f Kč s DPH. '
                        . 'Část zálohy by na účtu záloh zůstala bez vyúčtování (nebo by se přečerpala). '
                        . 'Zkontrolujte úhradu zálohy a odpočtový řádek, nebo zaúčtujte ručně.',
                    $advId,
                    $paid,
                    $finalId,
                    $deduction['gross'],
                ),
            );
        }
        ['debit' => $draw, 'credit' => $advAcc, 'on_saldo' => $onSaldo] = $this->purchaseAdvanceSettlementAccounts($supplierId, $advId, $documentSaldo);
        if ($onSaldo || self::cents($deduction['gross']) <= 0) {
            return;
        }
        $lines[] = $this->pairHint($this->line($draw, 'debit', $deduction['gross'], null), 'pair_group', 'advance');
        $lines[] = $this->pairHint($this->line($advAcc, 'credit', $deduction['gross'], null), 'pair_group', 'advance');
    }

    /**
     * Účty zúčtování poskytnuté zálohy `$advanceId`: MD saldokonto konečné faktury, D účet,
     * na který šla úhrada zálohy ({@see AdvancePaidAccount::settlementCredit}). Záloha vedená
     * přímo na saldokontu (stejné účty v předkontaci zúčtování) zůstává beze změny.
     *
     * @return array{debit:string, credit:string, on_saldo:bool}
     */
    private function purchaseAdvanceSettlementAccounts(int $supplierId, int $advanceId, ?string $documentSaldo = null): array
    {
        $accounts = $this->advanceSettlementAccounts($supplierId, 'purchase', $documentSaldo);
        if (!$accounts['on_saldo']) {
            $accounts['credit'] = $this->advancePaid()->settlementCredit(
                $supplierId,
                $advanceId,
                $accounts['credit'],
                fn (string $code): string => $this->redirectedAccountCode($supplierId, $code),
            );
        }
        return $accounts;
    }

    /**
     * Daň DDKP zálohy, kterou DDKP připsal na jiný účet 314 než úhrada zálohy (karta
     * dodavatele: záloha 314.610, DPH zálohy 314.611), se při zúčtování převede na účet
     * zálohy: 314.611 MD / 314.610 D. Úhrada, DDKP a zúčtování pak nechají obě analytiky
     * na nule. Leží-li daň na účtu úhrady (výchozí stav, vše na 314), nepřidává se nic.
     * Při postupném čerpání (`$share`) převede každá faktura jen podíl daně, kterou odečítá:
     * rozdílem zaokrouhlených kumulativních podílů ({@see PurchaseAdvanceDraw::czkPart()}),
     * takže všechny faktury dohromady převedou přesně daň DDKP.
     *
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}> $lines
     * @param array{total:float, before:float, draw:float}|null $share daň DDKP, odečtená ostatními fakturami a touto
     */
    private function appendAdvanceVatTransfer(int $supplierId, int $advId, bool $advIsStandaloneDdkp, string $advAcc, array &$lines, ?array $share = null): void
    {
        $target = $this->redirectedAccountCode($supplierId, $advAcc);
        $credits = $this->advancePaid()->postedVatDocumentCredits(
            $supplierId,
            $this->purchaseTaxDocumentIds($supplierId, $advId, $advIsStandaloneDdkp),
            substr($advAcc, 0, 3),
        );
        foreach ($credits as $code => $amount) {
            $code = (string) $code;
            if ($code === $advAcc || $code === $target) {
                continue;
            }
            if ($share !== null) {
                $amount = PurchaseAdvanceDraw::czkPart($share['total'], (float) $amount, $share['before'], $share['draw']);
                if (self::cents($amount) === 0) {
                    continue;
                }
            }
            $vatSide = $amount > 0 ? 'debit' : 'credit';
            $lines[] = $this->pairHint($this->line($code, $vatSide, abs($amount), null), 'pair_group', 'advance_vat');
            $lines[] = $this->pairHint($this->line($advAcc, $vatSide === 'debit' ? 'credit' : 'debit', abs($amount), null), 'pair_group', 'advance_vat');
        }
    }

    private function advancePaid(): AdvancePaidAccount
    {
        return $this->advancePaidAccount ??= new AdvancePaidAccount($this->db, $this->rules);
    }

    /** Kód účtu z kontace (per-tenant override) se strany + fallback. */
    private function ruleCode(int $supplierId, string $ruleKey, string $side, string $fallback): string
    {
        $rule = $this->rules->resolve($supplierId, $ruleKey);
        $code = $rule[$side . '_account_code'] ?? null;
        return is_string($code) && $code !== '' ? $code : $fallback;
    }

    /**
     * Společná kontace a účty podle sazby pro faktury i pokladnu. Samovyměření používá
     * odpočet na vstupu a přiznanou daň na výstupu podle téže sazby. Bez rozpisu
     * sazeb DDKP používá svou dosavadní kontaci. OSS má vlastní kontaci 345.100.
     * Ruční interní doklady účtují na účty zadané přímo na jejich řádcích.
     *
     * @return array{common:string,rates:array<int|string,string>}
     */
    public function vatPostingCodes(int $supplierId, string $direction, ?string $advanceRule = null): array
    {
        $key = 'invoice.vat.' . $direction;
        $side = VatPostingAccounts::SIDES[$direction];
        $rules = $this->rules->effectiveMap($supplierId, $key);
        $rates = VatPostingAccounts::byRate($rules)[$direction];
        $fallback = VatPostingAccounts::FALLBACKS[$direction];
        $common = $advanceRule !== null && $rates === []
            ? $this->ruleCode($supplierId, $advanceRule, $side, $fallback)
            : VatPostingAccounts::common($rules, $direction);
        if ($common !== self::VAT_SYNTHETIC && !$this->isPostableAccount($supplierId, $common)
            && $this->isPostableAccount($supplierId, self::VAT_SYNTHETIC)) {
            $common = self::VAT_SYNTHETIC;
        }
        return ['common' => $common, 'rates' => $rates];
    }

    private function appendVatLines(
        array &$lines,
        array $byRate,
        array $accounts,
        float $total,
        string $side,
        bool $isCreditNote,
        ?string $costCenter,
        float $share = 1.0,
        ?string $group = null,
    ): void {
        foreach (VatPostingAccounts::split($byRate, $accounts['rates'], $accounts['common'], $total, $share) as $code => $amount) {
            $line = $this->line((string) $code, self::sideBySign($amount, $side, $isCreditNote), abs($amount), $costCenter);
            $lines[] = $group === null ? $line : $this->pairHint($line, 'pair_group', $group);
        }
    }

    /**
     * Kód účtu po přesměrování syntetiky na její jedinou analytiku — pro NÁHLED kontace.
     *
     * Přesměr dělá {@see resolveLines()} až v okamžiku zápisu, takže návrh ve frontě
     * ukazoval syrové kódy z pravidla („261/221") a v deníku pak vznikl zápis jiný
     * („261.100/221.400"). Náhled, který ukazuje něco jiného, než co se zapíše, je
     * v účetnictví nepřijatelný, a druhá kopie pravidla přesměru by se s originálem
     * rozešla — proto se sem pouští TÁŽ mapa, jakou používá zaúčtování.
     */
    public function redirectedAccountCode(int $supplierId, string $code, ?string $date = null, bool $currentRead = false): string
    {
        return $this->singleAnalyticMap($supplierId, $date, $currentRead)[$code] ?? $code;
    }

    /**
     * Řádky NÁHLEDU zápisu s kódy účtů po přesměrování syntetiky na její jedinou analytiku
     * k datu zápisu ({@see redirectedAccountCode()}). Sdílený vstup pro všechny veřejné
     * náhledy, které vracejí `lines[].account_code`; hlídá to `PreviewLinesRedirectGuardTest`.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    public function previewLines(int $supplierId, array $lines, ?string $date): array
    {
        return array_map(function (array $line) use ($supplierId, $date): array {
            if (isset($line['account_code']) && is_string($line['account_code']) && $line['account_code'] !== '') {
                $line['account_code'] = $this->redirectedAccountCode($supplierId, $line['account_code'], $date);
            }
            return $line;
        }, array_values($lines));
    }

    /**
     * Syntetiky z náhledu zápisu, pod kterými má osnova víc běžných analytik — pro
     * VAROVÁNÍ v náhledu. Syntetiku s jedinou analytikou zápis přesměruje sám
     * ({@see singleAnalyticMap()}), u více analytik ale zůstane na syntetice a účetní
     * ji pak v přehledech po analytikách nenajde. Typicky předkontace míří na syntetiku,
     * kterou firma mezitím rozdělila; opravuje se v Předkontacích. Běžná analytika je
     * tatáž jako u přesměru: tečkovaná, daňově uznatelná a ne účelová (321D, 518.990
     * ani analytiky karet varování nespouštějí).
     *
     * @param list<string> $codes kódy účtů z náhledu (po přesměrování)
     * @return list<string> syntetiky s analytikami, seřazené
     */
    public function syntheticsWithAnalytics(int $supplierId, array $codes, string $date): array
    {
        $codes = array_values(array_unique(array_filter($codes, static fn (string $c): bool => preg_match('/^[0-9]{3}$/', $c) === 1)));
        if ($codes === []) {
            return [];
        }
        $defs = \MyInvoice\Repository\AccountDefinitionRepository::relation($date, $supplierId);
        $ph = implode(',', array_fill(0, count($codes), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT p.account_code
               FROM {$defs} p
               JOIN {$defs} c ON c.supplier_id = p.supplier_id AND c.parent_id = p.id AND c.is_active = 1
              WHERE p.supplier_id = ? AND p.account_code IN ({$ph})
                AND c.tax_deductibility = 'deductible'
                AND c.account_code REGEXP '^[0-9]{3}[.][0-9]{1,6}$'
                AND NOT " . self::dedicatedAnalyticSql('c', 'p') . "
              GROUP BY p.id, p.account_code
             HAVING COUNT(*) >= 2
              ORDER BY p.account_code"
        );
        $stmt->execute([$supplierId, ...$codes]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Náhled účtotvorné dimenze pro návrh kontace: které výsledkové řádky zaúčtování
     * přesune ze syntetiky na analytiky a s jakými částkami. Počítá se TOUŽ cestou jako
     * {@see postDocument()} (překlad účtů, razítko dimenzí, mapa), nic se nezapisuje.
     *
     * Návrh sám zůstává na syntetice schválně: řádky z dialogu se posílají zpět
     * k zaúčtování a teprve tam je dimenze dokladu rozdělí. Kdyby návrh nesl už
     * analytiky, razítko by výsledkový řádek analytiky rozdělilo podle položek znovu.
     *
     * @param list<array<string,mixed>> $lines řádky z builderu (account_code, side, amount)
     * @return list<array{account_code:string, side:string, amount:float, targets:list<array{account_code:string, amount:float}>}>
     */
    public function dimensionRoutingPreview(int $supplierId, string $sourceType, ?int $sourceId, array $lines, string $entryDate): array
    {
        $router = new DimensionAccountRouter($this->db);
        $context = $router->context($supplierId, $entryDate);
        if ($context === null || $lines === []) {
            return [];
        }
        $codeMap = $this->accounts->codeToIdMap($supplierId, $entryDate);
        $resolved = $this->resolveLines($supplierId, $lines, $codeMap, $sourceType, $entryDate);
        $resolved = $this->dimensionStamper()->stamp(
            $supplierId,
            $sourceType,
            $sourceId,
            $resolved,
            $this->itemAccountIds($supplierId, $sourceType, $sourceId, $codeMap, $entryDate, false),
            $entryDate,
        );
        $single = $this->singleAnalyticMap($supplierId, $entryDate);
        $out = [];
        foreach ($resolved as $line) {
            $routed = $router->apply($supplierId, [$line], $entryDate, $single);
            if (count($routed) === 1 && (int) $routed[0]['account_id'] === (int) $line['account_id']) {
                continue;
            }
            $from = (string) $context['accounts'][(int) $line['account_id']]['code'];
            $key = $from . '|' . $line['side'];
            $out[$key] ??= ['account_code' => $from, 'side' => (string) $line['side'], 'amount' => 0.0, 'targets' => []];
            $out[$key]['amount'] = round($out[$key]['amount'] + (float) $line['amount'], 2);
            foreach ($routed as $part) {
                $to = (string) $context['accounts'][(int) $part['account_id']]['code'];
                $out[$key]['targets'][$to] = round(($out[$key]['targets'][$to] ?? 0.0) + (float) $part['amount'], 2);
            }
        }
        return array_values(array_map(static function (array $row): array {
            ksort($row['targets']);
            $targets = [];
            foreach ($row['targets'] as $code => $amount) {
                $targets[] = ['account_code' => (string) $code, 'amount' => $amount];
            }
            $row['targets'] = $targets;
            return $row;
        }, $out));
    }

    /**
     * Celá mapa přesměru (syntetika => jediná analytika) — pro účtotvornou dimenzi,
     * která musí poznat řádek, jejž přesměr poslal ze syntetiky na analytiku.
     *
     * @return array<string,string>
     */
    public function singleAnalyticRedirects(int $supplierId, ?string $date = null, bool $currentRead = false): array
    {
        return $this->singleAnalyticMap($supplierId, $date, $currentRead);
    }

    /**
     * Mapa „trojmístná syntetika → její JEDINÁ aktivní daňová analytika" pro firmu.
     *
     * PROČ. Jakmile syntetika dostane potomka, nesmí se na ni dál účtovat — součet
     * analytik by neseděl na syntetiku a v hlavní knize by účet měl vlastní zůstatek
     * vedle svých dětí. Kontace se přesměrovat dají (a jsou), ale spousta účtů se
     * v enginu volí NATVRDO podle druhu operace: 511 u servisu vozidla, 563/663
     * u kurzových rozdílů, 648/548 u haléřového dorovnání, 261 u převodu mezi
     * vlastními účty. Honit každý literál zvlášť je nekonečná práce; když má
     * syntetika právě jednu analytiku, je odpověď jednoznačná — patří tam.
     *
     * KDY SE PŘESMĚR NEDĚLÁ (a proč se to nedá zjednodušit):
     *  - firma přepínač vypnula (`accounting_supplier_settings.single_analytic_redirect`),
     *  - nedaňová analytika se nepočítá — tu smí vybrat jen daňový příznak dokladu,
     *  - syntetika má 0 nebo 2+ aktivních daňových analytik → volba není jednoznačná, řeší ji
     *    kontace nebo kontext (proto se nic nemění firmám bez analytik — ty mají 0),
     *  - jde o {@see CONTEXT_DRIVEN_SYNTHETICS} (221/211/343/345),
     *  - analytika NENÍ v tečkovaném tvaru `NNN.NNN`. Tahle podmínka je zásadní:
     *    šablona osnovy veze pod 311 účet `311D` (dlouhodobé pohledávky) a pod 461
     *    účet `461K` (krátkodobá část úvěrů). Obojí je ÚZCE ÚČELOVÁ podmnožina, ne
     *    náhrada syntetiky — bez téhle podmínky by se úplně všechny pohledávky
     *    každého tenanta přesypaly na 311D. Tečkovaný tvar naproti tomu znamená
     *    „běžná analytika" v konvenci, kterou drží zbytek osnovy (501.100, 221.100).
     *
     * @return array<string,string> kód syntetiky → kód analytiky (prázdné = neměň nic)
     */
    private function singleAnalyticMap(int $supplierId, ?string $date = null, bool $currentRead = false): array
    {
        $date ??= date('Y-m-d');
        $cacheKey = $supplierId . '|' . $date;
        if (!$currentRead && isset($this->singleAnalyticCache[$cacheKey])) {
            return $this->singleAnalyticCache[$cacheKey];
        }
        $pdo = $this->db->pdo();
        $writes = null;
        if ($currentRead && $pdo instanceof \MyInvoice\Infrastructure\Database\LoggingPdo && $pdo->statementsTracked() && $pdo->inTransaction()) {
            $writes = implode('|', array_map($pdo->tableWriteCount(...), self::SINGLE_ANALYTIC_TABLES));
            $memo = $this->currentAnalyticMemo;            if ($memo !== null && $memo['key'] === $cacheKey && $memo['writes'] === $writes) {
                return $memo['map'];
            }
        }
        if (!$this->singleAnalyticRedirectEnabled($supplierId)) {
            if (!$currentRead) return $this->singleAnalyticCache[$cacheKey] = [];
            return $this->rememberCurrentAnalyticMap($cacheKey, $writes, []);
        }
        $excluded = implode(', ', array_fill(0, count(self::CONTEXT_DRIVEN_SYNTHETICS), '?'));
        $stmt = $this->db->pdo()->prepare(\MyInvoice\Infrastructure\Database\SubqueryCache::OFF .
            "SELECT p.account_code AS synthetic, MIN(c.account_code) AS analytic
               FROM " . \MyInvoice\Repository\AccountDefinitionRepository::relation($date, $supplierId, $currentRead) . " p
               JOIN " . \MyInvoice\Repository\AccountDefinitionRepository::relation($date, $supplierId, $currentRead) . " c
                 ON c.supplier_id = p.supplier_id AND c.parent_id = p.id AND c.is_active = 1
              WHERE p.supplier_id = ?
                AND p.is_active = 1
                AND p.account_code REGEXP '^[0-9]{3}$'
                AND p.account_code NOT IN ({$excluded})
                AND c.tax_deductibility = 'deductible'
                AND NOT " . self::dedicatedAnalyticSql('c', 'p') . "
              GROUP BY p.id, p.account_code
             HAVING COUNT(*) = 1
                AND MIN(c.account_code) REGEXP '^[0-9]{3}[.][0-9]{1,6}$'"
        );
        $stmt->execute([$supplierId, ...self::CONTEXT_DRIVEN_SYNTHETICS]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(string) $row['synthetic']] = (string) $row['analytic'];
        }

        return $currentRead ? $this->rememberCurrentAnalyticMap($cacheKey, $writes, $map) : ($this->singleAnalyticCache[$cacheKey] = $map);
    }

    /**
     * @param array<string,string> $map
     * @return array<string,string>
     */
    private function rememberCurrentAnalyticMap(string $cacheKey, ?string $writes, array $map): array
    {
        $this->currentAnalyticMemo = $writes === null ? null : ['key' => $cacheKey, 'writes' => $writes, 'map' => $map];
        return $map;
    }

    /**
     * SQL podmínka „analytika $child pod syntetikou $parent je VYHRAZENÁ jedné agendě" —
     * taková analytika nikdy není jedinou analytikou syntetiky pro přesměr, ani kandidátem
     * náhledu „Doplnit podle osnovy" ({@see PostingRuleChartAlignmentService}). Obě místa
     * volají tuhle jedinou definici, ať se náhled s enginem nerozejdou.
     *
     *  - analytika mezičlenu platební karty (378.101 …): přesměr by na ni poslal cizí zápisy
     *    na 378 a zůstatek karty by přestal odpovídat nevypořádaným platbám,
     *  - záchranná analytika neevidovaných karet (378/261/395 .199),
     *  - analytika úvěrového účtu kreditní karty (231.101 …): holé 231 z jiného zápisu
     *    (bankovní úvěr) by jinak skončilo na dluhu kreditky,
     *  - analytika mezičlenu úvěrového účtu kreditní karty (378.1xx, stejná řada jako karty),
     *  - analytika prodaných poukazů a kreditu (324.900, {@see VoucherLiabilityAccount}):
     *    přesměr by na ni poslal zálohy z proforem a zůstatek by přestal říkat, kolik
     *    poukazů zbývá vyčerpat.
     */
    public static function dedicatedAnalyticSql(string $child, string $parent): string
    {
        return "(EXISTS (
                    SELECT 1 FROM payment_cards pc
                     WHERE pc.supplier_id = {$child}.supplier_id AND pc.analytic_suffix IS NOT NULL
                       AND {$child}.account_code = CONCAT({$parent}.account_code, '.', pc.analytic_suffix)
                )
                OR ({$parent}.account_code IN ('378', '261', '395') AND EXISTS (
                    SELECT 1 FROM credit_card_accounts ccc
                     WHERE ccc.supplier_id = {$child}.supplier_id AND ccc.clearing_suffix IS NOT NULL
                       AND {$child}.account_code = CONCAT({$parent}.account_code, '.', ccc.clearing_suffix)
                ))
                OR ({$parent}.account_code IN ('378', '261', '395') AND {$child}.account_code = CONCAT({$parent}.account_code, '.199'))
                OR EXISTS (
                    SELECT 1 FROM credit_card_accounts cca
                     WHERE cca.supplier_id = {$child}.supplier_id AND cca.analytic_suffix IS NOT NULL
                       AND {$child}.account_code = CONCAT('231.', cca.analytic_suffix)
                )
                OR " . VoucherLiabilityAccount::dedicatedAnalyticSql($child, $parent) . ")";
    }

    /**
     * Přepínač přesměru (migrace 1326). Default zapnuto — firmy bez analytik se
     * nezmění tak jako tak (nemají co přesměrovat) a firma, která si jedinou
     * analytiku vědomě založila, ji chce používat. Kill switch je tu pro případ,
     * kdy je jediná analytika naopak úzce účelová a syntetika má zůstat výchozí.
     */
    private function singleAnalyticRedirectEnabled(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT single_analytic_redirect FROM accounting_supplier_settings WHERE supplier_id = ?'
        );
        $stmt->execute([$supplierId]);
        $value = $stmt->fetchColumn();

        // Chybějící řádek nastavení = firma si nic neměnila → platí default (zapnuto).
        return $value === false || (bool) $value;
    }

    /** Je kód v osnově firmy a aktivní? Per-request cache — volá se na každý daňový řádek. */
    private function isPostableAccount(int $supplierId, string $code): bool
    {
        $key = $supplierId . '|' . $code;
        if (!array_key_exists($key, $this->postableAccountCache)) {
            $account = $this->accounts->findByCode($supplierId, $code);
            $this->postableAccountCache[$key] = $account !== null && !empty($account['is_active']);
        }

        return $this->postableAccountCache[$key];
    }

    // ── vyváženost (pure — jednotkově testovatelné bez DB) ────────────────────

    /**
     * Součty stran v haléřích (int) — peníze se NIKDY neporovnávají přes float.
     *
     * @param list<array{side:'debit'|'credit', amount:float|int|string, is_red_storno?:bool}> $lines
     * @return array{debit:int, credit:int}
     */
    public static function balanceCents(array $lines): array
    {
        $debit = 0;
        $credit = 0;
        foreach ($lines as $line) {
            $cents = JournalLineAmount::signedCents($line);
            if ($line['side'] === 'debit') {
                $debit += $cents;
            } else {
                $credit += $cents;
            }
        }
        return ['debit' => $debit, 'credit' => $credit];
    }

    /**
     * Ověří Σ MD == Σ D v haléřích. Nevyváženost → UnbalancedEntryException.
     *
     * @param list<array{side:'debit'|'credit', amount:float|int|string, is_red_storno?:bool}> $lines
     */
    public static function assertBalanced(array $lines): void
    {
        $b = self::balanceCents($lines);
        if ($b['debit'] !== $b['credit']) {
            throw new UnbalancedEntryException($b['debit'], $b['credit']);
        }
    }

    /** Peníze → haléře (int). */
    private static function cents(float|int|string $amount): int
    {
        return JournalLineAmount::cents($amount);
    }

    /**
     * Zakázky, ke kterým byl doklad podle auditní stopy zařazený dřív (0 = bez zakázky).
     * Starší záznamy o přijatých fakturách firmu nenesou; doklad firmě patří, jeho zápisy už jsou zamčené.
     *
     * @return array<int,true>
     */
    private function formerProjects(int $supplierId, string $sourceType, int $sourceId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT JSON_VALUE(payload, '$.from') AS project_from,
                JSON_VALUE(payload, '$.linked_entries_checked') AS linked_entries_checked FROM activity_log
            WHERE entity_type = ? AND entity_id = ? AND (supplier_id = ? OR supplier_id IS NULL) AND action = ?
              AND JSON_CONTAINS_PATH(payload, 'one', '$.from')");
        $stmt->execute([$sourceType, $sourceId, $supplierId, $sourceType . '.project_changed']);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $event) {
            if ($event['linked_entries_checked']) return [];
            $out[(int) $event['project_from']] = true;
        }
        return $out;
    }

    /**
     * Starší přeřazení míjelo celý navazující zápis. Historická zakázka musí být jediná a pokrýt
     * každý zdrojový řádek. Pokud už zápis sleduje nynější zakázku, jeho odchylky jsou ruční.
     *
     * @param list<array<string,mixed>> $lines
     * @param array<int,int> $map řádek navazujícího zápisu => řádek zdroje
     * @param array<int,int> $inherited řádek bez ruční výjimky => zakázka před změnou
     * @param array<int,true> $history
     */
    private static function missedProject(array $lines, array $map, array $inherited, array $history): ?int
    {
        if ($history === []) return null;
        $candidate = null;
        $covered = [];
        foreach ($lines as $line) {
            $source = $map[(int) $line['id']] ?? null;
            $project = (int) $line['project_id'];
            if ($source === null || !isset($inherited[$source]) || $inherited[$source] === $project) return null;
            if (!isset($history[$project])) continue;
            if ($candidate !== null && $candidate !== $project) return null;
            $candidate = $project;
            $covered[$source] = true;
        }
        return array_diff_key(array_flip($map), $covered) === [] ? $candidate : null;
    }

    /**
     * Přepíše zakázku na řádcích JIŽ zaúčtovaného dokladu (issue #29).
     *
     * Zařazení dokladu k zakázce může přijít až po zaúčtování. Před uzavřením
     * knih se promítne i přes zámek účetního data. Uzavřené knihy ale uchovávají
     * dimenzované závěrkové a počáteční zůstatky, proto se jejich zakázka nemění.
     *
     * Storna a opravné zápisy dvojic zdroj nemají (`source_id` je u nich ZÁMĚRNĚ NULL, viz reverse()),
     * ale nesou zakázku řádků, které ruší nebo nahrazují. Přepíšou se s nimi stejně jako dimenze
     * ({@see \MyInvoice\Service\Accounting\Dimension\LinkedEntryDimensions}), jinak by se dvojice po zakázce
     * nevynulovala. Ruční rozdíl proti konkrétnímu řádku zdroje zůstane i v dalších opravách.
     *
     * @param 'invoice'|'purchase_invoice'|'cash' $sourceType
     * @return int počet přerazítkovaných řádků deníku
     */
    public function restampProjectDimension(int $supplierId, string $sourceType, int $sourceId, ?int $projectId): int
    {
        if (!isset(self::PROJECT_DIMENSION_SOURCES[$sourceType])) {
            return 0;
        }
        $guard = new DimensionPeriodGuard($this->db);
        return $guard->transaction(function () use ($guard, $supplierId, $sourceType, $sourceId, $projectId): int {
            $projectId = $projectId !== null && $projectId > 0 ? $projectId : null;
            (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->lockClaims($supplierId);
            (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->acquire($supplierId);
            $entries = $guard->lockSources($supplierId, [[$sourceType, $sourceId]]);
            $find = $this->db->pdo()->prepare(
                'SELECT id, project_id FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ? FOR UPDATE'
            );
            $update = $this->db->pdo()->prepare('UPDATE journal_entry_lines SET project_id = ? WHERE supplier_id = ? AND id = ?');
            $changed = 0;
            $links = new \MyInvoice\Service\Accounting\Dimension\LinkedEntryDimensions($this->db);
            $linked = $links->correctionEntryIds($supplierId, array_keys($entries));
            $history = $linked === [] ? [] : $this->formerProjects($supplierId, $sourceType, $sourceId);
            $maps = $inherited = [];
            foreach ($entries + $guard->lockEntries($supplierId, $linked) as $entryId => $entry) {
                if ($linked !== []) {
                    foreach ($links->followers($supplierId, $entryId, requireMatch: true) as $targetId => $parents) {
                        $maps[$targetId] = ($maps[$targetId] ?? []) + $parents;
                    }
                }
                $find->execute([$supplierId, $entryId]);
                $lines = $find->fetchAll(PDO::FETCH_ASSOC);
                $direct = isset($entries[$entryId]);
                $map = $maps[$entryId] ?? [];
                $missed = $direct ? null : self::missedProject($lines, $map, $inherited, $history);
                foreach ($lines as $line) {
                    $id = (int) $line['id'];
                    $before = $line['project_id'] === null ? null : (int) $line['project_id'];
                    if (!$direct) {
                        $expected = $missed ?? $inherited[$map[$id] ?? 0] ?? null;
                        if ($expected !== (int) $before) continue;
                    }
                    if ($linked !== []) $inherited[$id] = (int) $before;
                    if ($before === $projectId) continue;
                    try {
                        $guard->assertMutable($entry);
                        (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->assertPostingLinesMutable($supplierId, [$id]);
                        (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->assertLinesMutable($supplierId, [$id]);
                        (new \MyInvoice\Service\Accounting\Allocation\JointAllocationUseGuard($this->db))->assertLinesMutable($supplierId, [$id]);
                    } catch (PostingException|\MyInvoice\Service\Accounting\Allocation\JointAllocationException|\MyInvoice\Service\Accounting\Dimension\DimensionException $e) {
                        // Bránit může i protizápis nebo opravný zápis, který uživatel z dokladu nevidí.
                        throw \MyInvoice\Service\Accounting\Dimension\DimensionException::from($e, $e->getMessage() . (str_contains($e->getMessage(), '#') ? '' : ' Zápis: #' . $entryId));
                    }
                    $update->execute([$projectId, $supplierId, $id]);
                    $changed += $update->rowCount();
                }
            }
            return $changed;
        });
    }

    /**
     * Promítne změněné dimenze dokladu do jeho už zaúčtovaných řádků (Firma → Dimenze).
     * Stejně jako {@see restampProjectDimension()} zachovává dimenze uzavřených knih.
     *
     * `$keepLineTypes` a `$released` viz {@see DimensionStamper::restamp()}.
     *
     * Výjimka nekryje účtotvornou dimenzi: změna, která by přesunula řádek na jinou
     * analytiku, se nepřerazítkuje a vrátí `needs_repost` + `account_change`.
     *
     * @param array<int,?int> $released
     * @param list<int> $releaseDefaultLines viz {@see DimensionStamper::restamp()}
     * @param array<int,array{before:list<?int>, after:list<?int>}> $documentChange viz {@see DimensionStamper::takenOverLine()}
     * @param array<int,array<int,true>>|null $restoredEmpty viz {@see DimensionStamper::restamp()}
     * @param list<int> $restoredEntries viz {@see DimensionStamper::restamp()}
     * @return array{lines:int, needs_repost:bool, account_change:bool, kept_empty:array<int,array<int,true>>}
     */
    public function restampDimensions(int $supplierId, string $sourceType, int $sourceId, bool $keepLineTypes = false, array $released = [], array $releaseDefaultLines = [], ?array $previousHeader = null, array $documentChange = [], ?array $restoredEmpty = null, array $restoredEntries = [], bool $cancelledPair = false, ?array $previousDocument = null, bool $keepManual = false): array
    {
        return $this->dimensionStamper()->restamp(
            $supplierId,
            $sourceType,
            $sourceId,
            $keepLineTypes,
            $released,
            $this->singleAnalyticMap($supplierId),
            $releaseDefaultLines,
            match ($sourceType) {
                'purchase_invoice' => fn (string $date): array => $this->purchaseDimensionAccountIds(
                    $supplierId, $sourceId, $this->accounts->codeToIdMap($supplierId, $date, true), $date, true,
                ),
                'invoice' => fn (string $date): array => $this->issuedDimensionAccountIds($supplierId, $sourceId, $date),
                default => null,
            },
            $previousHeader,
            $documentChange,
            $this->dimensionItemAmounts($supplierId, $sourceType, $sourceId),
            $restoredEmpty,
            $restoredEntries,
            $cancelledPair,
            $previousDocument,
            $keepManual,
        );
    }

    /**
     * Datum přímého zápisu zdroje, ze kterého se sestavuje předpis. Zápisy vlastněné skupinou se
     * záměrně nepočítají: převzatý doklad bez přímého zápisu se sestavuje k datu dokladu, dimenze
     * a skutečné účty skupiny čte {@see DocumentPostingGroup}.
     */
    public function sourcePostingDate(int $supplierId, string $sourceType, int $sourceId, bool $currentRead = false): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT MAX(e.entry_date) AS entry_date FROM journal_entries e
              WHERE e.supplier_id = ? AND e.source_type = ? AND e.source_id = ? AND e.reversed_by IS NULL AND e.posted_at IS NOT NULL' . ($currentRead ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $sourceType, $sourceId]);
        $date = $stmt->fetchColumn();
        return $date === false || $date === null ? null : (string) $date;
    }


    /**
     * Účty položek dokladu po účtotvorné dimenzi: kód účtu položky (z builderu, např.
     * {@see purchaseItemExpenseAccounts()}) => kódy, na kterých položka v deníku leží,
     * s podíly. Bez účtotvorné dimenze (nebo bez zápisu dokladu) vrací účet beze změny.
     *
     * Volá ho časové rozlišení (381/384): náklad či výnos se musí odložit a rozpustit na
     * téže analytice, na které leží — jinak by analytika šla do minusu a jiná zůstala
     * neodložená. Rozhoduje proto SKUTEČNÝ živý zápis dokladu, ne aktuální mapa:
     *
     *  - Syntetika položky bez řádků mapy, nebo pod kterou zápis nenese žádnou analytiku
     *    téhož druhu a uznatelnosti, zůstává beze změny (běžný doklad, nedaňová
     *    analytika z builderu apod.).
     *  - Jinak se spočítá rozdělení položky podle jejích dimenzí a mapy platné k datu
     *    zápisu ({@see DimensionStamper::itemDimensions()} + pravidla, totéž co zaúčtování).
     *    Leží-li všechny cílové analytiky opravdu v zápisu, platí toto rozdělení (položky
     *    s různým střediskem se tak odkládají každá ze své analytiky).
     *  - Když ne (mapa nebo dimenze se po zaúčtování změnily, doklad se nepřeúčtoval),
     *    použije se poměr, v jakém zápis syntetiku položky a její analytiky z mapy
     *    skutečně nese.
     *
     * @param 'invoice'|'purchase_invoice' $sourceType
     * @param array<int,string> $itemCodes id položky => kód účtu
     * @return array<int,array<string,float>> id položky => kód => podíl (součet 1)
     */
    public function itemAccountsByDimension(int $supplierId, string $sourceType, int $sourceId, array $itemCodes): array
    {
        $identity = array_map(static fn (string $code): array => [$code => 1.0], $itemCodes);
        $mapRepo = new DimensionAccountMapRepository($this->db);
        $mapTargets = $mapRepo->allTargets($supplierId);
        if ($mapTargets === []) {
            return $identity;
        }
        $entries = (new DocumentPostingGroup($this->db))->active($supplierId, $sourceType, $sourceId);
        if ($entries === []) {
            return $identity;
        }
        $entryDate = max(array_map(static fn (array $entry): string => (string) $entry['entry_date'], $entries));
        $posted = $this->postedAccountAmounts($supplierId, array_map(static fn (array $entry): int => (int) $entry['id'], $entries));
        $accounts = $mapRepo->accounts($supplierId, $entryDate);
        $codeMap = $this->accounts->codeToIdMap($supplierId, $entryDate);
        $single = $this->singleAnalyticMap($supplierId, $entryDate);
        $origins = [];
        foreach ($single as $synthetic => $analytic) {
            if (isset($codeMap[$synthetic], $codeMap[$analytic])) {
                $origins[(int) $codeMap[$analytic]['id']] = (int) $codeMap[$synthetic]['id'];
            }
        }

        // Položky, jejichž syntetika má v zápisu analytiku z mapy.
        $lines = [];
        $families = [];
        foreach ($itemCodes as $itemId => $code) {
            $accountId = (int) ($codeMap[$single[$code] ?? $code]['id'] ?? 0);
            $synthetic = $origins[$accountId] ?? $accountId;
            if (!isset($mapTargets[$synthetic], $accounts[$synthetic])) {
                continue;
            }
            // Syntetika a její analytiky téhož druhu a uznatelnosti, které zápis nese —
            // i analytika z dřívější podoby mapy (nedaňovou analytiku z builderu ne).
            $family = [];
            foreach ($posted as $member => $amount) {
                $account = $accounts[$member] ?? null;
                $inFamily = $member === $synthetic || ($account !== null && $account['parent_id'] === $synthetic
                    && $account['tax_deductibility'] === $accounts[$synthetic]['tax_deductibility']
                    && $account['account_type'] === $accounts[$synthetic]['account_type']);
                if ($inFamily && $amount > 0.0) {
                    $family[$member] = $amount;
                }
            }
            if ($accountId <= 0 || array_diff_key($family, [$synthetic => 1, $accountId => 1]) === []) {
                continue;
            }
            $families[$itemId] = $family;
            $lines[$itemId] = ['account_id' => $accountId, 'side' => 'debit', 'amount' => 1.0];
        }
        if ($lines === []) {
            return $identity;
        }

        $context = (new DimensionAccountRouter($this->db))->context($supplierId, (string) $entryDate);
        if ($context !== null) {
            $itemDims = $this->dimensionStamper()->itemDimensions($supplierId, $sourceType, $sourceId);
            foreach ($lines as $itemId => $line) {
                $lines[$itemId] = $line + ($itemDims[$itemId] ?? []);
            }
            $keys = array_keys($lines);
            $lines = array_combine($keys, $this->dimensionStamper()->rules()->applyDefaults(
                $supplierId,
                $sourceType,
                $sourceId,
                array_values($lines),
                (string) $entryDate,
            ));
        }

        $out = $identity;
        foreach ($lines as $itemId => $line) {
            $family = $families[$itemId];
            $targets = $context === null ? [] : DimensionAccountRouter::targets(
                $line,
                $context['type_id'],
                $context['mask'],
                $context['accounts'],
                $context['map'],
                $origins,
            );
            if ($targets === [] || array_diff_key($targets, $family) !== []) {
                // Rozdělení podle dnešní mapy v zápisu není — platí poměr zápisu.
                $total = array_sum($family);
                $targets = array_map(static fn (float $amount): float => $amount / $total, $family);
            }
            $out[$itemId] = [];
            foreach ($targets as $accountId => $share) {
                $out[$itemId][(string) $accounts[$accountId]['code']] = $share;
            }
        }
        return $out;
    }

    /**
     * Obrat živých zápisů dokladu po účtech (absolutní hodnota) — podklad pro časové
     * rozlišení účtotvorné dimenze.
     *
     * @param non-empty-list<int> $entryIds
     * @return array<int,float> id účtu => částka
     */
    private function postedAccountAmounts(int $supplierId, array $entryIds): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT l.account_id, ABS(SUM(l.signed_amount)) AS amount
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
              WHERE e.supplier_id = ? AND e.id IN (' . implode(',', array_fill(0, count($entryIds), '?')) . ')
              GROUP BY l.account_id'
        );
        $stmt->execute([$supplierId, ...$entryIds]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['account_id']] = round((float) $r['amount'], 2);
        }
        return $out;
    }

    // ── interní ───────────────────────────────────────────────────────────────

    private function bankDocumentNumber(): BankDocumentNumber
    {
        return $this->bankDocumentNumber ??= new BankDocumentNumber($this->db);
    }

    private function dimensionStamper(): DimensionStamper
    {
        return $this->dimensionStamper ??= new DimensionStamper($this->db);
    }

    /**
     * Varování pravidel dimenzí z posledního zaúčtování (prázdné = žádné).
     *
     * @return list<array{account_code:string, account_name:string, type_id:int, type_name:string, message:string}>
     */
    public function dimensionWarnings(): array
    {
        return $this->dimensionWarnings;
    }

    /**
     * Stopa builderu (položka => kód účtu) převedená na id účtů osnovy, se stejným
     * přesměrováním na jedinou analytiku, jakým prošly řádky v resolveLines().
     *
     * @param array<string, array{id:int, is_active:bool, account_type:string}> $codeMap
     * @return array<int,int>|null
     */
    private function itemAccountIds(int $supplierId, string $sourceType, ?int $sourceId, array $codeMap, string $entryDate, bool $currentRead = false): ?array
    {
        $trace = $sourceId !== null ? ($this->itemAccountTrace[$sourceType . '|' . $sourceId] ?? null) : null;
        return $trace === null ? null : $this->dimensionAccountIds($supplierId, $trace, $codeMap, $entryDate, $currentRead);
    }

    private function purchaseDimensionAccountIds(int $supplierId, int $invoiceId, array $codeMap, string $entryDate, bool $currentRead): array
    {
        try {
            $accounts = $this->purchaseItemExpenseAccounts($supplierId, $invoiceId, $entryDate, $currentRead);
        } catch (PostingException) {
            return [];
        }

        return $this->dimensionAccountIds($supplierId, $accounts, $codeMap, $entryDate, $currentRead);
    }

    /** @return array<int,int> */
    private function issuedDimensionAccountIds(int $supplierId, int $invoiceId, string $entryDate): array
    {
        try {
            $accounts = $this->issuedItemRevenueAccounts($supplierId, $invoiceId, $entryDate, true)['accounts'];
        } catch (PostingException) {
            return [];
        }

        return $this->dimensionAccountIds($supplierId, $accounts, $this->accounts->codeToIdMap($supplierId, $entryDate, true), $entryDate, true);
    }

    /**
     * Kurz dokladu a částky, za které mohl položky zaúčtovat původní program: převzatý korunový základ, u přijaté
     * faktury náklad podle nároku na odpočet ({@see purchaseItemCostsCzk()}) nebo celá cena s daní. Základ
     * položek podle dokladu zná razítko samo.
     * Počítá se, až když ho {@see DimensionStamper} potřebuje (převzatý doklad s různými položkami).
     *
     * @return (\Closure():array{rate:float, amounts:list<array<int,float>>})|null
     */
    private function dimensionItemAmounts(int $supplierId, string $sourceType, ?int $sourceId): ?\Closure
    {
        if ($sourceId === null || !in_array($sourceType, ['invoice', 'purchase_invoice'], true)) return null;
        return function () use ($supplierId, $sourceType, $sourceId): array {
            $purchase = $sourceType === 'purchase_invoice';
            $rate = 1.0;
            $amounts = [];
            try {
                $rate = $this->fxRate($this->fetchDocHeader($purchase ? 'purchase_invoices' : 'invoices', $supplierId, $sourceId) ?? []);
                // Korunovou částku položky mohl převod uložit přímo z původního programu.
                $stmt = $this->db->pdo()->prepare('SELECT id, total_without_vat, total_vat, import_tax_base_czk FROM ' . ($purchase
                    ? 'purchase_invoice_items WHERE purchase_invoice_id = ?' : 'invoice_items WHERE invoice_id = ?'));
                $stmt->execute([$sourceId]);
                $rows = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
                $amounts = [array_map(static fn (array $row): float => IssuedCzkAmounts::itemBase($row, $rate), $rows)];
                if ($purchase) {
                    $amounts[] = array_map(static fn (array $row): float => round(((float) $row['total_without_vat'] + (float) $row['total_vat']) * $rate, 2), $rows);
                    $amounts[] = $this->purchaseItemCostsCzk($supplierId, $sourceId, sourceSelfTax: true);
                }
            } catch (PostingException) {
                // Doklad bez kurzu nebo bez nákladu podle odpočtu: porovná se jen to, co je známé.
            }
            return ['rate' => $rate, 'amounts' => $amounts];
        };
    }

    /**
     * Pomocné klíče razítka ({@see DimensionStamper::stamp()}) do zápisu ani do auditního záznamu nepatří.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    private static function withoutStampHints(array $lines): array
    {
        $hints = ['current_dimensions' => 1, 'current_dimension_origins' => 1, 'split_siblings' => 1];
        return array_map(static fn (array $line): array => isset($line['split_siblings']) ? array_diff_key($line, $hints) : $line, $lines);
    }

    private function dimensionAccountIds(int $supplierId, array $accounts, array $codeMap, string $entryDate, bool $currentRead): array
    {
        $out = [];
        foreach ($accounts as $itemId => $code) {
            $code = $this->redirectedAccountCode($supplierId, (string) $code, $entryDate, $currentRead);
            if (isset($codeMap[$code])) {
                $out[(int) $itemId] = (int) $codeMap[$code]['id'];
            }
        }
        return $out;
    }

    /**
     * Zdrojové doklady, které zakázku (`project_id`) na hlavičce nesou — sloupec je
     * u všech tří stejný, liší se jen tabulka.
     *
     * Bankovní pohyb tu ZÁMĚRNĚ není: úhrada je rozvahový pohyb (321/311 × 221), do
     * výsledovky nevstupuje, a dimenze na ní by jen zdvojila náklad už zaúčtovaný
     * fakturou. Uzávěrkové a odpisové zápisy dimenzi nemají z podstaty (jsou souhrnné).
     */
    private const PROJECT_DIMENSION_SOURCES = [
        'invoice'          => 'invoices',
        'purchase_invoice' => 'purchase_invoices',
        'cash'             => 'cash_documents',
    ];

    /**
     * Dorazítkuje řádky zakázkou ze zdrojového dokladu (issue #29).
     *
     * Proč centrálně tady a ne v každém builderu: zápis vzniká šesti cestami
     * (auto-post, ruční zaúčtování z JournalAction, aktivační backfill, pokladna,
     * doúčtování historie…) a dimenze, kterou razítkuje jen část z nich, dělá
     * výsledovku po zakázkách nepoužitelnou — chybějící náklad se v ní neprojeví
     * jako nula, ale jako falešně vyšší marže.
     *
     * Řádky, které si zakázku přinesly z builderu, zůstávají beze změny.
     *
     * @param list<array<string,mixed>> $resolved
     * @return list<array<string,mixed>>
     */
    private function stampProjectDimension(int $supplierId, string $sourceType, ?int $sourceId, array $resolved): array
    {
        $table = self::PROJECT_DIMENSION_SOURCES[$sourceType] ?? null;
        if ($table === null || $sourceId === null) {
            return $resolved;
        }

        $stmt = $this->db->pdo()->prepare(
            "SELECT project_id FROM {$table} WHERE id = ? AND supplier_id = ?"
        );
        $stmt->execute([$sourceId, $supplierId]);
        $projectId = $stmt->fetchColumn();
        if ($projectId === false || $projectId === null) {
            return $resolved;
        }
        $projectId = (int) $projectId;

        foreach ($resolved as $i => $line) {
            if (($line['project_id'] ?? null) === null) {
                $resolved[$i]['project_id'] = $projectId;
            }
        }
        return $resolved;
    }

    /**
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float|int|string, cost_center?:?string}> $lines
     * @param array<string, array{id:int, is_active:bool, account_type:string}> $codeMap
     * @param 'invoice'|'purchase_invoice'|'bank'|'cash'|'asset'|'manual'|'closing'|'opening'|'payroll'|'payroll_payment'|'payroll_travel'|'payroll_accident_insurance'|'vat_clearing' $sourceType
     * @return list<array{account_id:int, side:'debit'|'credit', amount:string, cost_center:?string}>
     */
    private function resolveLines(int $supplierId, array $lines, array $codeMap, string $sourceType, string $entryDate, bool $currentRead = false): array
    {
        $out = [];
        $sawOffbalance = false;
        $sawOnBalance = false;
        $singleAnalytics = $this->singleAnalyticMap($supplierId, $entryDate, $currentRead);
        foreach ($lines as $i => $line) {
            $code = (string) $line['account_code'];
            // Syntetika s JEDINOU analytikou → účtuj na tu analytiku (viz singleAnalyticMap()).
            // Uzavření knih nuluje zůstatek přímo toho účtu, na kterém leží: přesměr by na
            // syntetice s vlastním zůstatkem nechal zbytek a týž by s opačným znaménkem dal na analytiku.
            if ($sourceType !== 'closing' || str_starts_with($code, '7')) {
                $code = $singleAnalytics[$code] ?? $code;
            }
            if (!isset($codeMap[$code])) {
                throw new PostingException(
                    'unknown_account',
                    'Účet ' . $code . ' není v účtové osnově. Založte ho v Účetnictví > Účtová osnova, nebo v nastavení účtování zvolte jiný účet.',
                );
            }
            $account = $codeMap[$code];
            if (!$account['is_active']) {
                throw new PostingException(
                    'account_inactive',
                    'Účet ' . $code . ' je v osnově deaktivovaný — nelze na něj nově účtovat.',
                );
            }
            // R7/B7: 70x (701/702/710) patří výhradně uzávěrce (ClosingService); podrozvaha
            // (75x/79x) se smí účtovat jen jednostranně proti jiné podrozvaze (§ nikdy proti
            // rozvaze/výsledovce, jinak by se zdvojila do bilance/VZZ).
            if ($account['account_type'] === 'closing' && !in_array($sourceType, ['closing', 'opening'], true)) {
                throw new PostingException(
                    'closing_account_forbidden',
                    'Účet ' . $code . ' je závěrkový — smí se použít jen v uzávěrkovém zápisu, ne v "' . $sourceType . '".',
                );
            }
            if ($account['account_type'] === 'offbalance') {
                $sawOffbalance = true;
            } else {
                $sawOnBalance = true;
            }
            $side = $line['side'];
            if ($side !== 'debit' && $side !== 'credit') {
                throw new PostingException('invalid_side', 'Neplatná strana řádku #' . $i . ': ' . (string) $side . '.');
            }
            try {
                $rawAmount = $line['amount'] ?? null;
                if (!is_float($rawAmount) && !is_int($rawAmount) && !is_string($rawAmount)) {
                    throw new \InvalidArgumentException('Invalid amount type.');
                }
                $amount = JournalLineAmount::decimal($rawAmount);
                $cents = self::cents($amount);
            } catch (\InvalidArgumentException) {
                throw new PostingException('nonpositive_amount', 'Řádek #' . $i . ' (' . $code . ') nemá platnou kladnou částku.');
            }
            if ($cents <= 0) {
                throw new PostingException('nonpositive_amount', 'Řádek #' . $i . ' (' . $code . ') má nekladnou částku ' . $amount . '.');
            }
            $resolvedLine = [
                'account_id'  => $account['id'],
                'side'        => $side,
                'amount'      => $amount,
                'is_red_storno' => (bool) ($line['is_red_storno'] ?? false),
                'cost_center' => $line['cost_center'] ?? null,
                // Zakázka (issue #29): builder ji smí určit per řádek (rozúčtování jednoho
                // dokladu na víc akcí); co nechá NULL, dorazítkuje stampProjectDimension()
                // ze zdrojového dokladu.
                'project_id'  => isset($line['project_id']) && (int) $line['project_id'] > 0
                    ? (int) $line['project_id']
                    : null,
            ];
            // Dimenze řádku (Firma → Dimenze): typ => hodnota, zvalidované volajícím
            // (ruční zápis); dokladové dimenze dorazítkuje DimensionStamper.
            if (!empty($line['dimensions']) && is_array($line['dimensions'])) {
                $resolvedLine['dimensions'] = array_map('intval', $line['dimensions']);
            }
            // Rozpad řádku mezi víc hodnot typu (typ => hodnota => podíl), zvalidovaný volajícím.
            if (!empty($line['dimension_splits']) && is_array($line['dimension_splits'])) {
                $resolvedLine['dimension_splits'] = $line['dimension_splits'];
            }
            foreach (['dimension_origins', 'dimension_split_origins'] as $field) {
                if (isset($line[$field]) && is_array($line[$field])) $resolvedLine[$field] = $line[$field];
            }
            // Zdrojové řádky dokladu, ze kterých časové rozlišení dimenze převzalo; ověřuje je
            // SystemDimensionWritePolicy::carriedAccrualAssignments() a do deníku se neukládají.
            // U faktur je určuje jen DimensionStamper::carryTakenOver().
            if (isset($line['dimension_carry_lines']) && is_array($line['dimension_carry_lines']) && !in_array($sourceType, ['invoice', 'purchase_invoice'], true)) {
                $resolvedLine['dimension_carry_lines'] = array_values(array_map('intval', $line['dimension_carry_lines']));
            }
            // cizoměnová stopa (jen saldokontní řádky cizoměnových dokladů)
            if (isset($line['currency_code'])) {
                $resolvedLine['currency_code']  = $line['currency_code'];
                $resolvedLine['fx_rate']        = $line['fx_rate'] ?? null;
                $resolvedLine['amount_foreign'] = $line['amount_foreign'] ?? null;
            }
            // Klíče jednoduchého zápisu (kontrakt JournalPairer): dvojici skládá až
            // prepareDocumentLines(); složená forma řídicí klíče zahodí.
            foreach (['pair_no', 'pair_group', 'pair_role', 'pair_link'] as $field) {
                if (isset($line[$field]) && $line[$field] !== '') {
                    $resolvedLine[$field] = $line[$field];
                }
            }
            if (isset($line['line_text']) && trim((string) $line['line_text']) !== '') {
                $resolvedLine['line_text'] = mb_substr(trim((string) $line['line_text']), 0, 255);
            }
            // Přeúčtování: dimenze shodného původního řádku, které razítko
            // ponechá místo nového rozdělení podle položek ({@see DocumentRepostService}).
            if (isset($line['current_dimensions'], $line['split_siblings']) && is_array($line['current_dimensions'])) {
                $resolvedLine['current_dimensions'] = array_map('intval', $line['current_dimensions']);
                $resolvedLine['current_dimension_origins'] = (array) ($line['current_dimension_origins'] ?? []);
                $resolvedLine['split_siblings'] = (int) $line['split_siblings'];
            }
            $out[] = $resolvedLine;
        }
        if ($sawOffbalance && $sawOnBalance) {
            throw new PostingException(
                'offbalance_account_mixed',
                'Podrozvahový účet (75x/79x) nelze v jednom zápisu kombinovat s rozvahovým/výsledkovým — podrozvaha se účtuje jednostranně proti jiné podrozvaze (typicky 799).',
            );
        }
        return $out;
    }

    /**
     * Součet základu a daně (CZK) z VatLedgerService pro jeden doklad (vat_deduction
     * 'full' — jediný případ, kdy je ledger korektním zdrojem, viz buildFromPurchaseInvoice).
     *
     * Okno roku NENÍ jen GREATEST(docDate, issueDate): VatLedgerService zařazuje tuzemská
     * plnění dle GREATEST, ale zahraniční reverse-charge (fetchPurchases, issue #117)
     * VĚDOMĚ dle samotného tax_date (DUZP), bez ohledu na issue_date — viz komentář tam.
     * Kdyby tady scanner sledoval jen GREATEST, doklad se zahraničním RC a issue_date až
     * v následujícím roce (běžné — zahraniční dodavatel fakturuje s odstupem) by ledger
     * zařadil do dřívějšího roku (dle tax_date), ale scanner by hledal v tom pozdějším
     * (dle issue_date) → řádek by nenašel → 'document_not_postable' (audit B2 doaudit,
     * nález 2). Řešení: naskenovat CELÉ rozpětí MIN..MAX(docDate, issueDate) — filtr níž
     * je stejně přesně na invoice_id, širší okno tedy nemůže míchat cizí doklady, jen
     * nemůže minout ten správný bez ohledu na to, které přesné pravidlo ledger použil.
     *
     * Třetí rozměr okna je $receivedAt (audit C6'): u ruční přijaté faktury
     * (received_at_source='manual') zařazuje VatLedgerService odpočet dle
     * GREATEST(received_at, DUZP, vystavení) — § 73/1/a, doklad fyzicky přijat později.
     * Když received_at spadá do POZDĚJŠÍHO roku než DUZP i vystavení (běžné na přelomu
     * roku: prosincové DUZP, lednové přijetí), ledger řádek zařadí do onoho pozdějšího
     * roku, ale scanner by ho bez tohoto rozšíření minul → 'document_not_postable'.
     * Proto received_at (jen manual) vstupuje do min/max stejně jako docDate/issueDate.
     *
     * Třetí prvek je ta část daně, která je samovyměřením ({@see VatLedgerService::isSelfAssessedRow()}).
     * Zbytek daně je daň dodavatele k odpočtu, i na dokladu s příznakem přenesení v hlavičce.
     *
     * @param 'sale'|'purchase' $source
     * @return array{0:float,1:float,2:float,3:array,4:array} základ, daň, samovyměření, daň dodavatele a samovyměření podle sazby
     */
    private function ledgerTotals(
        int $supplierId, string $source, int $invoiceId, string $docDate, string $issueDate, ?string $receivedAt = null, ?array &$sourceRows = null,
    ): array
    {
        $dates = [$docDate, $issueDate];
        if ($receivedAt !== null && $receivedAt !== '') {
            $dates[] = $receivedAt;
        }
        $startYear = (int) substr(min($dates), 0, 4);
        $endYear   = (int) substr(max($dates), 0, 4);
        $start = sprintf('%04d-01-01', $startYear);
        $end   = sprintf('%04d-12-31', $endYear);
        $net = 0.0;
        $vat = 0.0;
        $selfAssessed = 0.0;
        $vatByRate = $selfAssessedByRate = [];
        $rows = $this->vatLedger->documentRows($supplierId, $source, $invoiceId, $start, $end, true, sourceLines: $sourceRows !== null);
        if ($sourceRows !== null) {
            $sourceRows = $rows;
        }
        foreach ($rows as $row) {
            if ($row['source'] === $source && (int) $row['invoice_id'] === $invoiceId) {
                $net += (float) $row['base_czk'];
                $vat += (float) $row['vat_czk'];
                $key = VatRateResolver::rateKey((float) $row['vat_rate']);
                if (VatLedgerService::isSelfAssessedRow($row)) {
                    $selfAssessed += (float) $row['vat_czk'];
                    $selfAssessedByRate[$key] = ($selfAssessedByRate[$key] ?? 0.0) + (float) $row['vat_czk'];
                } else {
                    $vatByRate[$key] = ($vatByRate[$key] ?? 0.0) + (float) $row['vat_czk'];
                }
            }
        }
        return [round($net, 2), round($vat, 2), round($selfAssessed, 2), $vatByRate, $selfAssessedByRate];
    }

    /**
     * Součet základu a daně (CZK) přímo z položek přijaté faktury — pro vat_deduction
     * 'none'/'proportional', kde VatLedgerService doklad z DPH evidence buď úplně
     * vyřazuje ('none'), nebo krátí na vat_deduction_percent ('proportional'); pro
     * účetní zápis ale potřebujeme PLNOU částku dokladu (audit B1), ne DPH pohled.
     *
     * Znaménko dokladu je totéž jako v evidenci DPH ({@see VatLedgerService::purchaseDocumentSign}):
     * dobropis uložený s kladnými součty snižuje náklad. Bez něj by kladné částky položek
     * u dobropisu skončily na MD vedle závazku na MD (nevyvážený zápis).
     *
     * @param array<string,mixed> $pi hlavička dokladu (id, document_kind, total_with_vat)
     * @return array{0:float,1:float,2:array} základ, daň a daň podle sazby
     */
    private function purchaseItemTotals(array $pi, float $rate): array
    {
        $sign = VatLedgerService::purchaseDocumentSign((string) ($pi['document_kind'] ?? ''), (float) ($pi['total_with_vat'] ?? 0));
        $stmt = $this->db->pdo()->prepare(
            'SELECT total_without_vat, total_vat, vat_rate_snapshot FROM purchase_invoice_items WHERE purchase_invoice_id = ? AND ' . InvoiceItemKind::sqlAmountLine()
        );
        $stmt->execute([(int) $pi['id']]);
        $net = 0.0;
        $vat = 0.0;
        $vatByRate = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $net += round($sign * (float) $row['total_without_vat'] * $rate, 2);
            $amount = round($sign * (float) $row['total_vat'] * $rate, 2);
            $vat += $amount;
            $key = VatRateResolver::rateKey((float) $row['vat_rate_snapshot']);
            $vatByRate[$key] = ($vatByRate[$key] ?? 0.0) + $amount;
        }
        return [round($net, 2), round($vat, 2), $vatByRate];
    }

    /**
     * Základ a daň OSS řádků vydané faktury (CZK) — pro daň v režimu jednoho správního
     * místa (§110 a násl. ZDPH). Zdrojem jsou POLOŽKY, ne hlavička: OSS je příznak na
     * řádku, takže jeden doklad běžně míchá tuzemské plnění s plněním do jiného
     * členského státu a hlavičkový `total_vat` obojí slévá dohromady.
     *
     * Proč zvlášť a ne přes {@see VatLedgerService}: ledger je jediný zdroj ČESKÉ DPH
     * evidence a OSS řádky z ní vědomě vyřazuje (nepatří do přiznání ani do KH). Pro
     * účetní zápis ale doklad potřebujeme CELÝ, jinak neodpovídá hlavičce — stejná
     * situace jako {@see purchaseItemTotals} u §75.
     *
     * Zaokrouhlení je per řádek (ne až ze součtu), aby součet seděl s váhami
     * z {@see revenueWeights}, které se počítají stejně — jinak by rozpad výnosu
     * vyšel o haléře jinak než základ, který se rozděluje.
     *
     * Instance bez OSS schématu (chybí migrace 0137) vrací [0,0] → zápis vypadá
     * přesně jako dřív.
     *
     * @return array{0:float,1:float} [ossNet, ossVat]
     */
    private function ossItemTotals(int $invoiceId, float $rate): array
    {
        if (!$this->db->hasColumn('invoice_items', 'oss_applicable')) {
            return [0.0, 0.0];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT total_without_vat, total_vat, import_tax_base_czk, import_tax_vat_czk
               FROM invoice_items
              WHERE invoice_id = ? AND COALESCE(oss_applicable, 0) = 1'
        );
        $stmt->execute([$invoiceId]);
        $net = 0.0;
        $vat = 0.0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $net += IssuedCzkAmounts::itemBase($row, $rate);
            $vat += IssuedCzkAmounts::itemVat($row, $rate);
        }
        return [round($net, 2), round($vat, 2)];
    }

    /**
     * Základ řádků víceúčelových poukazů v CZK ({@see MultiPurposeVoucher::isUntaxedLine()}).
     * Evidence DPH je vyřazuje (převod poukazu není plněním), zápis ale potřebuje doklad
     * CELÝ: poukaz jde rozpadem výnosu na přijaté zálohy ({@see voucherAdvanceAccount()}).
     * Zrcadlo {@see ossItemTotals()}, zaokrouhlení per řádek ze stejného důvodu.
     */
    private function voucherItemNet(int $supplierId, int $invoiceId, float $rate): float
    {
        if (!$this->db->hasColumn('stock_items', 'eet_item_kind')) {
            return 0.0;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT ii.total_without_vat, ii.import_tax_base_czk
               FROM invoice_items ii
               ' . MultiPurposeVoucher::stockJoinSql('ii', 'si', '?') . '
              WHERE ii.invoice_id = ? AND ' . MultiPurposeVoucher::untaxedLineSql('ii', 'si')
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $net = 0.0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $net += IssuedCzkAmounts::itemBase($row, $rate);
        }
        return round($net, 2);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function fetchDocHeader(string $table, int $supplierId, int $id): ?array
    {
        $isPurchase = $table === 'purchase_invoices';
        // whitelisted table names (interní volání) — ne z uživatelského vstupu
        $stmt = $this->db->pdo()->prepare(
            "SELECT d.id, d.status, d.issue_date, d.tax_date, d.currency_id, d.exchange_rate, d.reverse_charge,
                    d.total_without_vat, d.total_vat, d.total_with_vat, d.rounding, d.advance_paid_amount,
                    cur.code AS currency_code,
                    " . ($isPurchase ? 'd.is_fixed_asset' : '0 AS is_fixed_asset') . ",
                    " . ($isPurchase ? "'invoice' AS invoice_type" : 'd.invoice_type') . ",
                    " . ($isPurchase ? 'd.document_kind' : "'invoice' AS document_kind") . ",
                    " . ($isPurchase
                        ? 'd.advance_purchase_invoice_id, NULL AS parent_invoice_id, d.parent_purchase_invoice_id'
                        : 'd.parent_invoice_id, NULL AS advance_purchase_invoice_id, NULL AS parent_purchase_invoice_id') . ",
                    " . ($isPurchase ? 'd.vat_deduction, d.vat_deduction_percent' : "'full' AS vat_deduction, 100 AS vat_deduction_percent") . ",
                    " . ($isPurchase ? 'd.tax_deductible' : '1 AS tax_deductible') . ",
                    " . ($isPurchase ? 'd.received_at, d.received_at_source' : 'NULL AS received_at, NULL AS received_at_source') . ",
                    " . ($isPurchase ? 'NULL AS revenue_rule_key' : 'd.revenue_rule_key') . ",
                    " . ($isPurchase ? 'NULL AS other_item_id' : 'd.other_item_id, d.amount_to_pay, d.import_total_with_vat_czk,
                         d.import_amount_to_pay_czk, d.import_advance_paid_czk') . "
               FROM {$table} d
               LEFT JOIN currencies cur ON cur.id = d.currency_id
              WHERE d.id = ? AND d.supplier_id = ?"
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Deterministický default popisu zápisu, když volající žádný nedodá (auto-post
     * přes {@see DocumentAutoPoster}, bulk zaúčtování, ruční post bez textu) — deník
     * jinak zůstane s prázdným POPISEM („—").
     *
     * Skládání samo žije v {@see JournalDescriptionBuilder} — je to SSOT sdílená
     * s bankovní a pokladní cestou i se zpětným dogenerováním, aby se popis
     * ve všech cestách deníku tvořil stejně. Neznámý typ, ruční zápis bez zdroje
     * nebo chybějící doklad → null (chování beze změny).
     */
    private function defaultDescription(int $supplierId, string $sourceType, ?int $sourceId): ?string
    {
        return $this->descriptions()->forSource($supplierId, $sourceType, $sourceId);
    }

    /**
     * Skládačka popisů. Staví se tady, ne v konstruktoru — stejný důvod i vzor jako
     * {@see provisioner()}: potřebuje jen spojení, které tahle služba už má, a další
     * parametr ctoru by se protáhl do každého místa, které PostingService skládá ručně.
     */
    private function descriptions(): JournalDescriptionBuilder
    {
        return new JournalDescriptionBuilder($this->db);
    }

    /**
     * Kurz dokladu k účetní měně. Zrcadlí VatLedgerService: doklad v CZK má VŽDY
     * kurz 1.0, i kdyby v exchange_rate byla omylem nenulová hodnota — jinak by
     * totalCzk (z hlavičky) neseděl na base/vat z ledgeru (rate 1.0) a rozdíl by
     * spadl do 648/548 (audit C-4). Doklad v CIZÍ měně bez kurzu (NULL/≤0) NELZE
     * ocenit v Kč → PostingException('missing_exchange_rate', 422); tichý fallback
     * na 1.0 by zaúčtoval nominál cizí měny jako CZK (audit H1). Stejnou bránu má
     * i VatLedgerService::normalize().
     *
     * @param array<string,mixed> $doc
     *
     * @throws PostingException doklad v cizí měně nemá vyplněný kurz
     */
    private function fxRate(array $doc): float
    {
        if (($doc['currency_code'] ?? 'CZK') === 'CZK') {
            return 1.0;
        }
        $rate = $doc['exchange_rate'] ?? null;
        if ($rate === null || (float) $rate <= 0) {
            throw new PostingException(
                'missing_exchange_rate',
                'Doklad v cizí měně (' . (string) ($doc['currency_code'] ?? '?') . ') nemá vyplněný směnný kurz — '
                    . 'doplň kurz k datu účetního případu; bez něj nelze doklad ocenit v Kč (§4/12 ZoÚ).',
            );
        }
        return (float) $rate;
    }

    /**
     * @return array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}
     */
    private function line(string $code, string $side, float $amount, ?string $cc): array
    {
        $l = ['account_code' => $code, 'side' => $side, 'amount' => round($amount, 2)];
        if ($cc !== null) {
            $l['cost_center'] = $cc;
        }
        /** @var array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string} $l */
        return $l;
    }

    /**
     * Klíč kontraktu JournalPairer (`pair_group`, `pair_role`) do řádku builderu, jen když
     * firma skládaný doklad účtuje po dvojicích ({@see $pairHints}).
     *
     * @param array<string,mixed> $line
     * @return array<string,mixed>
     */
    private function pairHint(array $line, string $key, string $value): array
    {
        return $this->pairHints ? $line + [$key => $value] : $line;
    }

    /**
     * Doplní řádku (typicky saldokonto 311/321) cizoměnovou stopu, pokud doklad
     * NENÍ v účetní měně (CZK). U CZK dokladu ponechá řádek bez měny (NULL =
     * účetní měna, není co přeceňovat). amount_foreign = celková částka dokladu
     * v jeho měně (§4/12 souběžné vedení; podklad pro přecenění §24/6).
     *
     * @param array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string} $line
     * @param array<string,mixed> $doc
     * @return array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string, currency_code?:string, fx_rate?:float, amount_foreign?:float}
     */
    private function withForeign(array $line, array $doc, float $rate, ?float $foreignAmount = null): array
    {
        $code = (string) ($doc['currency_code'] ?? 'CZK');
        if ($code === 'CZK') {
            return $line;
        }
        $line['currency_code']  = $code;
        $line['fx_rate']        = $rate;
        // abs(): u dobropisu (B4) je resolved 'amount' taky abs (strany se obrací
        // přes side, ne přes znaménko) — cizoměnová stopa musí nést stejnou magnitudu.
        // $foreignAmount přebije hlavičku tam, kde se předpis od ní liší (vyúčtování
        // zálohy s DDKP nese i vrácený základ odpočtových řádků).
        $line['amount_foreign'] = abs(round($foreignAmount ?? (float) $doc['total_with_vat'], 2));
        return $line;
    }

    /**
     * Doúčtuje haléřové zaokrouhlení, aby seděla podvojnost. Rozdíl = totalCzk (částka
     * z hlavičky dokladu) − ledgerTotal (základ+daň, jak je skutečně rozúčtovaná na
     * ostatních řádcích).
     *
     * Sémantika je odvozená z VYDANÉ faktury (celková částka na straně MD: 311 total /
     * D 6xx+343): kladný rozdíl = chybí na straně D → 648 (ostatní provozní výnos),
     * záporný → 548 (ostatní provozní náklad). U PŘIJATÉ faktury (a u dobropisu vydané
     * faktury) je geometrie zrcadlová (celková částka na straně D), takže stejný rozdíl
     * míří na OPAČNOU stranu — proto $totalOnCredit otočí znaménko, ať dorovnání padne
     * správně (548 MD = zaokrouhlovací náklad / 648 D = zaokrouhlovací výnos), a ne aby
     * se nevyváženost zdvojnásobila do UnbalancedEntryException (audit H2).
     *
     * Strop {@see ROUNDING_TOLERANCE_CENTS}: nad něj rozdíl NENÍ haléřové zaokrouhlení,
     * ale prokazatelný nesoulad hlavičky dokladu s DPH evidencí/položkami — tichý zápis
     * na 648/548 by takovou chybu jen maskoval jako výnos/náklad (audit B3). Místo toho
     * PostingException, ať si účetní doklad opraví.
     *
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float, cost_center?:?string}> $lines
     */
    private function appendRounding(array &$lines, int $supplierId, float $totalCzk, float $ledgerTotal, ?string $cc, bool $totalOnCredit = false): void
    {
        // abs(): u dobropisu (a zrcadlově u přijaté faktury) jsou totalCzk/ledgerTotal
        // SIGNED (záporné), ale skutečně zaúčtované řádky vždy abs() — porovnání musí
        // jet nad stejnou (nezápornou) magnitudou jako řádky, jinak dvojitá negace
        // (záporné vstupy + $totalOnCredit flip) vrátí dorovnání na špatnou stranu a
        // MÍSTO vynulování nevyváženosti ji zdvojnásobí (audit B4 doaudit, nález 1).
        $diff = abs($totalCzk) - abs($ledgerTotal);
        if ($totalOnCredit) {
            $diff = -$diff;
        }
        $cents = self::cents($diff);
        if ($cents === 0) {
            return;
        }
        if (abs($cents) > self::ROUNDING_TOLERANCE_CENTS) {
            throw new PostingException(
                'totals_mismatch',
                sprintf(
                    'Doklad nesedí: hlavička %.2f Kč vs. základ+DPH %.2f Kč (rozdíl %.2f Kč přesahuje toleranci %.2f Kč) — zkontroluj položky/DPH klasifikaci dokladu.',
                    $totalCzk,
                    $ledgerTotal,
                    $totalCzk - $ledgerTotal,
                    self::ROUNDING_TOLERANCE_CENTS / 100,
                ),
            );
        }
        // `pair_role` = haléřový řádek: v jednoduchém zápisu se páruje postupně s velkým
        // řádkem své strany (JournalPairer, krok c). Složená forma klíč zahodí.
        $account = DocumentRoundingAccounts::resolve($this->rules, $supplierId, $cents < 0);
        if ($cents > 0) {
            $lines[] = $this->pairHint($this->line($account, 'credit', $cents / 100, $cc), 'pair_role', JournalPairer::ROLE_ROUNDING);
        } else {
            $lines[] = $this->pairHint($this->line($account, 'debit', -$cents / 100, $cc), 'pair_role', JournalPairer::ROLE_ROUNDING);
        }
    }
}
