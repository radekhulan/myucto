<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;

/**
 * Příloha k účetní závěrce — § 18 odst. 1 písm. c) ZoÚ, § 39 / § 39a / § 39b vyhlášky
 * 500/2002 Sb.
 *
 * Systém přílohu neměl vůbec, přestože bez ní závěrka není úplná. Prozrazoval to i sám
 * `ClosingPackageService`, který u povinného jádra § 18 cituje, ale přílohu mezi částmi
 * neměl.
 *
 * ── Co tahle služba dělá ────────────────────────────────────────────────────────────
 * Ví, KTERÉ údaje musí konkrétní účetní jednotka zveřejnit — rozsah se stupňuje podle
 * kategorie (§ 39 všechny, § 39a navíc ty s povinným auditem, § 39b navíc velké) — a
 * říká, co z nich je vyplněné a co chybí. Právě ta odstupňovanost je jádro: mikro účetní
 * jednotku by úplný výčet zbytečně zavalil, zatímco velké by neúplný výčet zastřel
 * povinnost.
 *
 * Část údajů se PŘEDVYPLNÍ z dat, která systém má (název, sídlo, IČO, právní forma,
 * kategorie, průměrný počet zaměstnanců). Zbytek je souvislý text, který systém vymyslet
 * nemůže — účetní metody, události po rozvahovém dni, odměny statutárnímu orgánu.
 *
 * ── Co tahle služba NEDĚLÁ ──────────────────────────────────────────────────────────
 * Nekontroluje OBSAH textu. „Vyplněno" znamená, že tam něco je, ne že je to správně —
 * předstírat věcnou kontrolu formulací by budilo falešnou jistotu. Chybějící povinné
 * sekce hlásí jako neúplnost, ale závěrku neblokuje: příloha se doplňuje v průběhu
 * uzávěrky a tvrdý zákaz by bránil i uložit rozdělanou práci.
 */
final class StatementNotesService
{
    /** § 39 vyhlášky — zveřejňuje KAŽDÁ účetní jednotka. */
    public const SCOPE_ALL = 'all';

    /** § 39a — navíc účetní jednotky s povinným auditem (a střední/velké). */
    public const SCOPE_AUDITED = 'audited';

    /** § 39b — navíc velké účetní jednotky. */
    public const SCOPE_LARGE = 'large';

    /**
     * Sekce přílohy. Pořadí odpovídá pořadí ve vyhlášce, ať výstup čte účetní shora dolů.
     *
     * `auto` = systém sekci umí předvyplnit z vlastních dat; ostatní jsou souvislý text.
     *
     * @var array<string, array{scope:string, label:string, legal:string, auto:bool}>
     */
    private const SECTIONS = [
        'entity_identification' => [
            'scope' => self::SCOPE_ALL, 'auto' => true,
            'label' => 'Základní údaje o účetní jednotce',
            'legal' => '§ 39 odst. 1 písm. a) — firma, sídlo, IČO, právní forma, předmět podnikání',
        ],
        'entity_category' => [
            'scope' => self::SCOPE_ALL, 'auto' => true,
            'label' => 'Kategorie účetní jednotky a rozsah závěrky',
            'legal' => '§ 1b–1e ZoÚ; určuje rozsah přílohy i výkazů',
        ],
        'accounting_principles' => [
            'scope' => self::SCOPE_ALL, 'auto' => false,
            'label' => 'Použité obecné účetní zásady, metody a odchylky',
            'legal' => '§ 39 odst. 1 písm. b)',
        ],
        // Písm. b) pokrývá i způsoby oceňování; písm. c) oceňovací model při reálné
        // hodnotě (mikro ÚJ reálnou hodnotu nepoužívají — stačí „nepoužito").
        'valuation_methods' => [
            'scope' => self::SCOPE_ALL, 'auto' => false,
            'label' => 'Způsoby oceňování, odpisování a tvorby opravných položek',
            'legal' => '§ 39 odst. 1 písm. b) a c)',
        ],
        'fx_policy' => [
            'scope' => self::SCOPE_ALL, 'auto' => false,
            'label' => 'Způsob přepočtu cizích měn na českou měnu',
            'legal' => '§ 39 odst. 1 písm. b) ve spojení s § 24 odst. 6 ZoÚ',
        ],
        // Standardní blok příloh od účetních (rozpis majetku, pohledávek, vlastního
        // kapitálu, závazků, rezerv a členění výnosů) — bez něj šablona přílohy
        // neodpovídala praxi a tenhle obsah neměl kam.
        'balance_pl_details' => [
            'scope' => self::SCOPE_ALL, 'auto' => false,
            'label' => 'Doplňující údaje k rozvaze a výkazu zisku a ztráty',
            'legal' => '§ 39 odst. 1 — rozpis významných položek výkazů (majetek, pohledávky, vlastní kapitál, závazky, rezervy, členění výnosů)',
        ],
        'receivables_payables_over_5y' => [
            'scope' => self::SCOPE_ALL, 'auto' => false,
            // Rozvaha dělí pohledávky a závazky na dlouhodobé a krátkodobé podle
            // zbytkové splatnosti, ale ze zůstatku syntetiky to poznat nejde -
            // 321 je jeden účet pro obojí. Aplikace to proto nedopočítává a
            // dlouhodobé řádky zůstávají nulové, dokud firma nepoužije analytiku
            // (321D, 322D, 311D). Účetní to musí vědět dřív, než výkaz odevzdá,
            // takže to stojí přímo u sekce, kde se splatnost popisuje.
            'hint' => 'MyÚčto nedopočítává zbytkovou splatnost ze zůstatků účtů. '
                . 'Dlouhodobé řádky rozvahy zůstávají nulové, pokud dlouhodobou část '
                . 'nevedete na analytice (321D, 322D, 311D). Uveďte tady, že se '
                . 'závazky a pohledávky se zbytkovou splatností nad jeden rok '
                . 'nevykazují samostatně, nebo analytiku doplňte.',
            'label' => 'Pohledávky a závazky se splatností delší než 5 let a kryté zárukou',
            'legal' => '§ 39 odst. 1 písm. d) a e)',
        ],
        // Chyběly dvě povinné sekce § 39 odst. 1: písm. f) — půjčky a zálohy členům
        // orgánů (účetní je uvádějí i jako „žádné"), a písm. g) — mimořádné položky
        // výnosů a nákladů. Bez nich příloha hlásila „úplná", ačkoli zákonný výčet
        // pokrytý nebyl.
        'board_loans_advances' => [
            'scope' => self::SCOPE_ALL, 'auto' => false,
            'label' => 'Zálohy, závdavky, zápůjčky a úvěry členům řídících, kontrolních a správních orgánů',
            'legal' => '§ 39 odst. 1 písm. f) — včetně úrokové sazby a hlavních podmínek',
        ],
        'extraordinary_items' => [
            'scope' => self::SCOPE_ALL, 'auto' => false,
            'label' => 'Výnosy a náklady mimořádné svým objemem nebo původem',
            'legal' => '§ 39 odst. 1 písm. g)',
        ],
        'off_balance_commitments' => [
            'scope' => self::SCOPE_ALL, 'auto' => false,
            'label' => 'Závazky nevykázané v rozvaze (podrozvahová evidence)',
            'legal' => '§ 39 odst. 1 písm. h)',
        ],
        'average_employees' => [
            'scope' => self::SCOPE_ALL, 'auto' => true,
            'label' => 'Průměrný přepočtený počet zaměstnanců',
            'legal' => '§ 39 odst. 1 písm. i)',
        ],
        'subsequent_events' => [
            'scope' => self::SCOPE_ALL, 'auto' => false,
            'label' => 'Události po rozvahovém dni',
            'legal' => '§ 19 odst. 6 ZoÚ',
        ],
        'governing_body_remuneration' => [
            'scope' => self::SCOPE_AUDITED, 'auto' => false,
            'label' => 'Odměny a plnění členům řídících a kontrolních orgánů',
            'legal' => '§ 39a odst. 1 písm. b)',
        ],
        'related_party_transactions' => [
            'scope' => self::SCOPE_AUDITED, 'auto' => false,
            'label' => 'Transakce se spřízněnými stranami',
            'legal' => '§ 39a odst. 1 písm. c)',
        ],
        'deferred_tax_note' => [
            'scope' => self::SCOPE_AUDITED, 'auto' => false,
            'label' => 'Odložená daň — způsob stanovení a rozpis titulů',
            'legal' => '§ 39a; ČÚS 003',
        ],
        'auditor_fees' => [
            'scope' => self::SCOPE_LARGE, 'auto' => false,
            'label' => 'Odměny auditorské společnosti v členění podle druhu služeb',
            'legal' => '§ 39b odst. 1 písm. c)',
        ],
        'revenue_breakdown' => [
            'scope' => self::SCOPE_LARGE, 'auto' => false,
            'label' => 'Rozpis tržeb podle kategorií činnosti a zeměpisných trhů',
            'legal' => '§ 39b odst. 1 písm. a)',
        ],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly EntityCategoryService $categories,
        private readonly AccountingSupplierSettingsRepository $settings,
        private readonly AccountingPeriodRepository $periods,
        private readonly FinancialStatementService $statements,
        private readonly StatementSupplementPolicy $frameworks,
        private readonly DeferredTax504Statement $deferredTax,
        private readonly AverageEmployeesService $employees,
    ) {}

    /**
     * Příloha k závěrce období: povinné sekce dle kategorie, jejich obsah a co chybí.
     *
     * @return array{
     *   fiscal_year:int, category:string, category_label:string, scopes:list<string>,
     *   sections:list<array{key:string, label:string, legal:string, scope:string,
     *                       auto:bool, content:?string, filled:bool}>,
     *   missing:list<string>, complete:bool
     * }
     */
    public function build(int $supplierId, int $periodId, bool $includeSuggestions = false): array
    {
        $period = $this->periods->findById($supplierId, $periodId);
        if ($period === null) {
            throw new ReportException('period_not_found', 'Účetní období #' . $periodId . ' neexistuje.', 404);
        }
        $fiscalYear = (int) $period['fiscal_year'];
        $is504 = $this->frameworks->framework($supplierId, $periodId) === 'cz_504';
        $categoryInfo504 = $is504 ? $this->categories->evaluate($supplierId, $periodId) : null;
        [$category, $categoryError] = $is504
            ? [(string) $categoryInfo504['category'], null]
            : $this->evaluatedCategory($supplierId, $periodId);
        $full504 = $is504 && ($this->isAudited($supplierId) || $categoryInfo504['scope'] === 'full' || !in_array($category, ['micro', 'small'], true));
        $definitions = $is504 ? StatementNotes504Definition::sections() : self::SECTIONS;
        $scopes = $is504 ? ($full504 ? ['all', 'full504'] : ['all']) : self::scopesFor($category, $this->isAudited($supplierId));
        $storedRows = $this->storedRows($supplierId, $fiscalYear);
        $stored = [];
        foreach ($storedRows as $key => $row) {
            $stored[$key] = $row['content'];
        }
        $auto = $this->autoValues($supplierId, $fiscalYear, $category, $period);
        if ($is504) $auto = $this->auto504($auto, $period);
        $draft = !$is504 && $includeSuggestions
            && in_array($period['status'], ['open', 'closing', 'closed', 'reviewed'], true);
        $needsDetails = $draft && $categoryError === null && !isset($stored['balance_pl_details']);
        $usesTaxOffset = !$is504 && $this->settings->taxAuthorityOffsetAppliesIn($supplierId, $fiscalYear);
        $balance = null;
        if ($needsDetails || $usesTaxOffset) {
            try {
                $balance = $this->statements->balanceSheet($supplierId, $periodId, (string) $period['ends_on'], 'full');
            } catch (ReportException) {
            }
        }
        $offsetText = $usesTaxOffset ? self::taxAuthorityOffsetText($balance) : null;
        $suggestions = [];
        if ($draft) {
            $suggestions['accounting_principles'] = $offsetText;
            $suggestions['fx_policy'] = match ($this->settings->getFxRateMode($supplierId)) {
                'fixed_monthly' => 'V nastavení MyÚčta je pro přepočet dokladů zadán pevný měsíční kurz.',
                'fixed_annual' => 'V nastavení MyÚčta je pro přepočet dokladů zadán pevný roční kurz.',
                default => null,
            };
        }
        if ($needsDetails && $balance !== null) {
            $suggestions['balance_pl_details'] = $this->statementDetailsSuggestion($supplierId, $periodId, $balance);
        }

        $sections = [];
        $missing = [];
        foreach ($definitions as $key => $def) {
            if (!in_array($def['scope'], $scopes, true)) {
                continue;
            }
            // Ručně vyplněný text má přednost před předvyplněním — účetní ho mohla vědomě
            // upřesnit a přepsat ji automatikou by tichou ztrátu.
            $content = $stored[$key] ?? ($def['auto'] ? ($auto[$key] ?? null) : null);
            $filled = $content !== null && trim($content) !== '';
            if (!$filled) {
                $missing[] = $key;
            }
            $sections[] = [
                'key'     => $key,
                'label'   => $def['label'],
                'legal'   => $def['legal'],
                'hint'    => $key === 'accounting_principles' && $offsetText !== null
                    ? 'Rozvaha vykazuje daňové pohledávky a závazky vůči finančnímu úřadu souhrnně, v příloze to uveďte: „' . $offsetText . '"'
                    : ($def['hint'] ?? null),
                'scope'   => $def['scope'],
                'auto'    => $def['auto'],
                'content' => $content,
                'suggestion' => $filled ? null : ($suggestions[$key] ?? null),
                'filled'  => $filled,
                // Rok, ze kterého je text převzatý a účetní ho ještě nepotvrdila.
                'carried_over_from_year' => $storedRows[$key]['carried_over_from_year'] ?? null,
            ];
        }

        if ($is504 && ($deferredNote = $this->deferredTax->note($supplierId, $period)) !== null) $sections[] = $deferredNote;

        // Nabídka převzetí: má smysl jen tehdy, když loni něco vyplněného je a letos
        // je aspoň jedna neautomatická sekce prázdná.
        $previousYear = $this->periods->fiscalCalendar($supplierId)->before($fiscalYear);
        $previous = $this->storedRows($supplierId, $previousYear);
        $carryOverAvailable = 0;
        foreach ($previous as $key => $row) {
            if (!isset($definitions[$key]) || $definitions[$key]['auto'] || trim($row['content']) === '') {
                continue;
            }
            if (trim((string) ($stored[$key] ?? '')) === '') {
                $carryOverAvailable++;
            }
        }

        return ($is504 ? ['accounting_framework' => 'cz_504', 'legal_basis' => StatementNotes504Definition::LEGAL,
            'scope' => $full504 ? 'full' : 'small', 'period' => ['id' => $periodId, 'starts_on' => $period['starts_on'], 'ends_on' => $period['ends_on']]] : []) + [
            'fiscal_year'    => $fiscalYear,
            'category'       => $category,
            'category_label' => self::categoryLabel($category),
            'scopes'         => $scopes,
            'sections'       => $sections,
            'missing'        => $missing,
            'complete'       => $missing === [],
            'carry_over'     => [
                'source_year' => $previousYear,
                'available'   => $carryOverAvailable,
            ],
        ];
    }

    /**
     * Zmrazí automaticky předvyplněné sekce do `statement_notes` — volá se při uzavření
     * knih, stejně jako zmražení kategorie účetní jednotky.
     *
     * Bez toho se příloha schváleného roku MĚNILA spolu s firmou: název, sídlo, IČO
     * i kategorie se braly z aktuálního `supplier`, ne ze stavu k rozvahovému dni.
     * Na ostrých datech byl výstup pro 2024, 2025 i 2026 bitově shodný, přestože jde
     * o tři různé závěrky. Příloha je přitom součástí účetní závěrky a ta se po
     * schválení měnit nesmí.
     *
     * Ručně vyplněný text se NEPŘEPISUJE: účetní ho mohla vědomě upřesnit a automatika
     * by ho tiše přebila. Zmrazí se jen sekce, které vlastní text nemají.
     *
     * Když kategorii účetní jednotky nejde určit, sekce s kategorií se NEZMRAZÍ (náhled
     * smí ukázat nejužší rozsah, ale zmražený text by se už nikdy nepřepsal) a metoda
     * po zmražení ostatních sekcí skončí výjimkou. Uzávěrka pak hlásí varování a schválení
     * zmražení zopakuje ({@see ensureFrozen()}).
     *
     * @return int počet zmražených sekcí
     * @throws ReportException `statement_notes_category_unknown`
     */
    public function freezeAutoValues(int $supplierId, int $fiscalYear, int $periodId, ?int $userId = null): int
    {
        $stored = $this->stored($supplierId, $fiscalYear);
        $is504 = $this->frameworks->framework($supplierId, $periodId) === 'cz_504';
        $categoryError = null;
        if ($is504) {
            $category = (string) $this->categories->evaluate($supplierId, $periodId)['category'];
        } else {
            [$category, $categoryError] = $this->evaluatedCategory($supplierId, $periodId);
        }
        $period = $this->periods->findById($supplierId, $periodId);
        $auto = $this->autoValues($supplierId, $fiscalYear, $category, $period);
        if ($is504) {
            $auto = $this->auto504($auto, $period);
        }

        $frozen = 0;
        foreach ($auto as $key => $content) {
            if ($categoryError !== null && $key === 'entity_category') {
                continue;
            }
            $existing = $stored[$key] ?? null;
            if (($existing !== null && trim($existing) !== '') || trim((string) $content) === '') {
                continue;
            }
            $this->saveSection($supplierId, $fiscalYear, $key, (string) $content, $userId);
            $frozen++;
        }
        if ($categoryError !== null) {
            throw new ReportException(
                'statement_notes_category_unknown',
                'Kategorii účetní jednotky se nepodařilo určit, sekce přílohy s kategorií zůstala nezmražená (' . $categoryError . ').',
            );
        }

        return $frozen;
    }

    /**
     * Dozmrazí automatické sekce přílohy období před zákonným schválením. Uzavření knih
     * je zmrazit mělo, ale jeho selhání knihy nezastaví. Zmražení je idempotentní:
     * uložený text se nepřepisuje, doplní se jen chybějící sekce.
     *
     * @return int počet nově zmražených sekcí
     * @throws ReportException když zmražení ani teď nejde (schválení se pak odmítne)
     */
    public function ensureFrozen(int $supplierId, int $periodId, ?int $userId = null): int
    {
        $period = $this->periods->findById($supplierId, $periodId);
        if ($period === null) {
            throw new ReportException('period_not_found', 'Účetní období #' . $periodId . ' neexistuje.', 404);
        }

        return $this->freezeAutoValues($supplierId, (int) $period['fiscal_year'], $periodId, $userId);
    }

    /**
     * Převezme texty přílohy z předchozího účetního období.
     *
     * Nový rok se u přílohy z velké části opakuje — sídlo, právní forma, způsoby
     * oceňování, odpisové metody — a přepisovat to ručně nemá smysl. Převzetí je ale
     * VĚDOMÝ krok účetní, ne tiché předvyplnění při otevření stránky: loňská věta
     * („v průběhu roku došlo k fúzi", „účetní jednotka nemá závazky po splatnosti")
     * může být letos nepravdivá a příloha je součástí účetní závěrky.
     *
     * Proto se drží tři pravidla:
     *   1) přepisuje se jen to, co je letos PRÁZDNÉ — vlastní text účetní se nikdy
     *      nepřebije,
     *   2) převzatá sekce si nese rok původu, aby účetní poznala, co ještě neprošla,
     *   3) jakmile ji uloží, příznak zmizí a text je její.
     *
     * Automaticky předvyplňované sekce (název, sídlo, kategorie) se nepřebírají —
     * ty se odvozují z dat a loňská hodnota by je jen zastarale zmrazila.
     *
     * @return array{copied:list<string>,source_year:int,available:int}
     */
    public function carryOverFromPreviousYear(int $supplierId, int $fiscalYear, ?int $userId): array
    {
        $definitions = $this->definitionsForYear($supplierId, $fiscalYear);
        $sourceYear = $this->periods->fiscalCalendar($supplierId)->before($fiscalYear);
        $previous = $this->storedRows($supplierId, $sourceYear);
        $current = $this->storedRows($supplierId, $fiscalYear);

        $copied = [];
        foreach ($previous as $key => $row) {
            if (!isset($definitions[$key]) || $definitions[$key]['auto']) {
                continue;
            }
            $existing = $current[$key]['content'] ?? '';
            if (trim($existing) !== '' || trim($row['content']) === '') {
                continue;
            }
            $this->saveSection($supplierId, $fiscalYear, $key, $row['content'], $userId, $sourceYear);
            $copied[] = $key;
        }

        return ['copied' => $copied, 'source_year' => $sourceYear, 'available' => count($previous)];
    }

    /**
     * Uloží text sekce. `$carriedOverFromYear` vyplňuje jen převzetí z minulého roku
     * ({@see carryOverFromPreviousYear()}); ruční uložení ho vždy shodí na null, čímž
     * účetní text potvrdí jako svůj.
     */
    public function saveSection(
        int $supplierId,
        int $fiscalYear,
        string $key,
        ?string $content,
        ?int $userId,
        ?int $carriedOverFromYear = null,
    ): void
    {
        $definitions = $this->definitionsForYear($supplierId, $fiscalYear);
        if (!isset($definitions[$key])) {
            throw new \InvalidArgumentException('Neznámá sekce přílohy: ' . $key);
        }
        $content = $content !== null && trim($content) !== '' ? $content : null;

        if ($content === null) {
            $this->db->pdo()->prepare(
                'DELETE FROM statement_notes WHERE supplier_id = ? AND fiscal_year = ? AND section_key = ?'
            )->execute([$supplierId, $fiscalYear, $key]);

            return;
        }

        $this->db->pdo()->prepare(
            'INSERT INTO statement_notes (supplier_id, fiscal_year, section_key, content, updated_by, carried_over_from_year)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE content = VALUES(content), updated_by = VALUES(updated_by),
                                     carried_over_from_year = VALUES(carried_over_from_year)'
        )->execute([$supplierId, $fiscalYear, $key, $content, $userId, $carriedOverFromYear]);
    }

    /**
     * Rozsahy, které se na jednotku vztahují. Povinný audit vytahuje § 39a i u menší
     * jednotky — proto se nerozhoduje jen podle kategorie.
     *
     * @return list<string>
     */
    public static function scopesFor(string $category, bool $audited): array
    {
        $scopes = [self::SCOPE_ALL];
        if ($audited || in_array($category, ['medium', 'large'], true)) {
            $scopes[] = self::SCOPE_AUDITED;
        }
        if ($category === 'large') {
            $scopes[] = self::SCOPE_LARGE;
        }

        return $scopes;
    }

    /** @return array<string,string> */
    private function stored(int $supplierId, int $fiscalYear): array
    {
        $out = [];
        foreach ($this->storedRows($supplierId, $fiscalYear) as $key => $row) {
            $out[$key] = (string) $row['content'];
        }

        return $out;
    }

    /** @return array<string,array{content:string,carried_over_from_year:?int}> */
    private function storedRows(int $supplierId, int $fiscalYear): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT section_key, content, carried_over_from_year
               FROM statement_notes WHERE supplier_id = ? AND fiscal_year = ?'
        );
        $stmt->execute([$supplierId, $fiscalYear]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['section_key']] = [
                'content' => (string) $r['content'],
                'carried_over_from_year' => $r['carried_over_from_year'] !== null
                    ? (int) $r['carried_over_from_year']
                    : null,
            ];
        }

        return $out;
    }

    /**
     * Sekce, které systém umí předvyplnit z vlastních dat. Zbytek přílohy jsou souvislé
     * formulace, které z účetnictví odvodit nelze.
     *
     * @return array<string,string>
     */
    private function autoValues(int $supplierId, int $fiscalYear, string $category, ?array $period = null): array
    {
        $out = [];

        $stmt = $this->db->pdo()->prepare(
            'SELECT company_name, street, city, zip, ic, dic FROM supplier WHERE id = ?'
        );
        $stmt->execute([$supplierId]);
        $s = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($s !== false) {
            $parts = array_filter([
                (string) $s['company_name'],
                trim((string) $s['street'] . ', ' . (string) $s['zip'] . ' ' . (string) $s['city'], ' ,'),
                $s['ic'] !== null && $s['ic'] !== '' ? 'IČO: ' . (string) $s['ic'] : null,
                $s['dic'] !== null && $s['dic'] !== '' ? 'DIČ: ' . (string) $s['dic'] : null,
            ]);
            $out['entity_identification'] = implode("\n", $parts);
        }

        $out['entity_category'] = 'Kategorie účetní jednotky: ' . self::categoryLabel($category)
            . ($this->isAudited($supplierId) ? '; podléhá povinnému auditu.' : '; nepodléhá povinnému auditu.');

        // Stejný údaj jako pro kategorizaci a DPPO ({@see AverageEmployeesService}) — jiné číslo
        // na dvou místech závěrky by byl rozpor. Nepotvrzený návrh ze mzdové evidence se do
        // přílohy nepropisuje: sekce zůstane chybějící, dokud ho účetní nepotvrdí.
        if ($period !== null) {
            $avg = $this->employees->forPeriod($supplierId, $period, false);
            if ($avg['value'] !== null && $avg['source'] !== AverageEmployeesService::SOURCE_PAYROLL) {
                $out['average_employees'] = 'Průměrný přepočtený počet zaměstnanců v období: '
                    . AverageEmployeesService::number($avg['value']) . '.';
            }
        }

        return $out;
    }

    private function statementDetailsSuggestion(int $supplierId, int $periodId, array $balance): ?string
    {
        $checks = $balance['checks'];
        if (!$checks['balanced'] || !$checks['profit_matches'] || $checks['unmapped_accounts'] !== []
            || $checks['negative_net_rows'] !== []) {
            return null;
        }

        try {
            $income = $this->statements->incomeStatement($supplierId, $periodId, $balance['as_of'], 'full');
        } catch (ReportException) {
            return null;
        }
        if (!$income['checks']['profit_matches'] || $income['checks']['unmapped_accounts'] !== []) {
            return null;
        }

        $assets = array_column($balance['assets'], 'net', 'row_code');
        $liabilities = array_column($balance['liabilities'], 'amount', 'row_code');
        $amounts = [
            'Aktiva celkem (netto)' => $checks['assets_net'],
            'Stálá aktiva (netto)' => $assets['B.'] ?? null,
            'Vlastní kapitál' => $liabilities['P.A.'] ?? null,
            'Rezervy' => $liabilities['P.B.'] ?? null,
            'Závazky' => $liabilities['P.C.'] ?? null,
            'Čistý obrat' => $income['checks']['net_turnover'],
            'Výsledek hospodaření za účetní období' => $income['checks']['profit_current'],
        ];
        $lines = [];
        foreach ($amounts as $label => $amount) {
            if ($amount !== null && (float) $amount !== 0.0) {
                $lines[] = $label . ': ' . self::formatAmount((float) $amount);
            }
        }

        return $lines === [] ? null : 'Podklady k ' . date('j. n. Y', strtotime($balance['as_of'])) . ":\n" . implode("\n", $lines);
    }

    private static function taxAuthorityOffsetText(?array $balance): string
    {
        $text = 'Pohledávky a závazky vůči finančnímu úřadu (daň z příjmů, daň z přidané hodnoty a ostatní daně) '
            . 'se splatností do jednoho roku jsou v rozvaze vykázány souhrnně podle § 58 odst. 2 vyhlášky č. 500/2002 Sb.';
        $amounts = $balance['checks']['tax_authority_offset'] ?? null;
        if (isset($amounts['current'], $amounts['previous'])) {
            $text .= sprintf(
                ' Souhrnně vykázaná částka činí %s v běžném a %s v minulém účetním období.',
                self::formatAmount((float) $amounts['current']),
                self::formatAmount((float) $amounts['previous']),
            );
        }
        return $text;
    }

    private static function formatAmount(float $amount): string
    {
        return number_format($amount, 2, ',', ' ') . ' Kč';
    }

    private function definitionsForYear(int $supplierId, int $fiscalYear): array
    {
        $period = $this->periods->findByYear($supplierId, $fiscalYear);
        return $period !== null && $this->frameworks->framework($supplierId, (int) $period['id']) === 'cz_504'
            ? StatementNotes504Definition::sections() : self::SECTIONS;
    }

    private function auto504(array $auto, array $period): array
    {
        $date = static fn (string $value): string => (new \DateTimeImmutable($value))->format('d.m.Y');
        return ['n504_identification' => $auto['entity_identification'] ?? '',
            'n504_category' => $auto['entity_category'] ?? '',
            'n504_period' => 'Účetní období od ' . $date($period['starts_on']) . ' do ' . $date($period['ends_on']) . '.'];
    }

    /**
     * Kategorie účetní jednotky pro přílohu. Bez dat pro kategorizaci se náhled drží
     * nejužšího rozsahu (nadsadit povinnosti jednotce, o které nic nevíme, by přílohu
     * jen zaplevelilo); druhý prvek pak nese důvod, aby se náhradní kategorie nezmrazila.
     *
     * @return array{0:string, 1:?string} kategorie, chyba vyhodnocení (null = vyhodnoceno)
     */
    private function evaluatedCategory(int $supplierId, int $periodId): array
    {
        try {
            return [(string) ($this->categories->evaluate($supplierId, $periodId)['category'] ?? 'micro'), null];
        } catch (\Throwable $e) {
            return ['micro', $e->getMessage() . self::conflictingAccountsHint($e)];
        }
    }

    /**
     * Nesoulad čistého obratu mezi druhovým a účelovým členěním nese v kontextu konkrétní
     * účty ({@see NetTurnoverReadService}). Bez nich hláška při schválení závěrky říká jen
     * „ověřte nastavení" a účetní neví, který účet hledat.
     */
    private static function conflictingAccountsHint(\Throwable $e): string
    {
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur instanceof ReportException && is_array($cur->context['accounts'] ?? null) && $cur->context['accounts'] !== []) {
                $codes = array_slice(array_map(static fn (array $a): string => (string) $a['account_code'], $cur->context['accounts']), 0, 10);
                return ' Účty s rozdílem: ' . implode(', ', $codes) . '.';
            }
        }
        return '';
    }

    private function isAudited(int $supplierId): bool
    {
        return (bool) ($this->settings->get($supplierId)['statutory_audit'] ?? false);
    }

    private static function categoryLabel(string $category): string
    {
        return match ($category) {
            'micro'  => 'mikro',
            'small'  => 'malá',
            'medium' => 'střední',
            'large'  => 'velká',
            default  => $category,
        };
    }
}
