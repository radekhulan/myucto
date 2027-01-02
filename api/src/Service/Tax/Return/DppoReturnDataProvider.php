<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\AccountingPeriodStatus;
use MyInvoice\Service\Accounting\Assets\DepreciationPostingService;
use MyInvoice\Service\Accounting\Assets\DisposalResiduals;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\FiscalPeriodKey;

/**
 * Podklady pro DPPO přiznání ({@see DppoReturnCalculator}) z účetního deníku firmy
 * (Epic DP, issue #18). Odděleno od čistého kalkulátoru — tato třída sahá do DB,
 * kalkulátor je testovatelný nad jejím výstupem.
 *
 * Zdroje (podvojné účetnictví, posted zápisy období):
 *   - VH před zdaněním  = Σ výnosy (6xx) − Σ náklady (5xx mimo 59x)
 *   - nedaňové náklady   = Σ nákladů na účtech tax_deductibility='non_deductible' (§25)
 *   - rozdíl odpisů      = odpisy karet majetku za fiscal_year, účetní tak, jak jsou v knihách
 *                          ({@see BookedAccountingDepreciation}, i převzaté z deníku původního programu)
 *   - můstek ZC          = rozdíl účetní a daňové ZC prodaného/likvidovaného majetku
 *   - prodané podíly     = převis 561P nad 661 (§24/2/w, {@see SecuritiesSaleCostLimit})
 *
 * SQL konvence dle ClosingRepository / TaxBaseReportAction (posted_at IS NOT NULL,
 * reversed_by IS NULL, tenant l.supplier_id).
 */
final class DppoReturnDataProvider
{
    /** Účtové skupiny s vysokou pravděpodobností daňové neuznatelnosti (§25) — auto-návrh k ř.40. */
    private const LIKELY_NONDEDUCTIBLE = [
        '513' => 'taxReturn.suggest_513',
        '543' => 'taxReturn.suggest_543',
        '545' => 'taxReturn.suggest_545',
        '549' => 'taxReturn.suggest_549',
        '528' => 'taxReturn.suggest_528',
    ];

    /**
     * Nehmotný majetek pořízený od tohoto dne zákon neodpisuje (zrušení § 32a zákonem
     * č. 609/2020 Sb.); výdajem jsou jeho účetní odpisy podle § 24 odst. 2 písm. v) ZDP.
     */
    public const INTANGIBLE_24V_FROM = '2021-01-01';

    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly NonDeductibleCostsService $nonDeductibleCostsService,
        // Volitelná (autowired v produkci) — zdroj náhledů závěrkových operací pro projekci VH.
        // V unit testech nad SQLite se nepředává (null → projekce se přeskočí, ostatní podklady jedou).
        private readonly ?ClosingService $closing = null,
        // § 23/3/a/11 — volitelná ze stejného důvodu: bez ní se návrh jen přeskočí
        // a ostatní podklady dojedou (unit testy nad SQLite ledger tabulku nemají).
        private readonly ?UnpaidLiabilityService $unpaidLiabilities = null,
        // § 23/7 — volitelná ze stejného důvodu jako předchozí dvě.
        private readonly ?\MyInvoice\Service\Tax\RelatedPartyService $relatedParties = null,
        // Tabulka C přílohy č. 1 II. oddílu (VetaG) — volitelná ze stejného důvodu:
        // bez ní se rozpad zákonných OP a rezerv jen přeskočí a builder varuje.
        private readonly ?LegalProvisionLedgerService $legalProvisions = null,
        // Nezaúčtované odpisy roku do projekce uzávěrky — volitelná ze stejného důvodu jako $closing.
        private readonly ?DepreciationPostingService $depreciationPreview = null,
        private readonly ?\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoDataProvider $nonprofit = null,
        // Zálohy nezapočtené na daň období (§ 38a odst. 1 ZDP), volitelná ze stejného důvodu.
        private readonly ?PaidTaxAdvances $paidAdvances = null,
    ) {}

    /**
     * @param array<string,mixed> $inputs ruční vstupy (income_tax_returns.inputs), smí nést
     *   `bank_account_id` — vybraný účet pro vrácení přeplatku (viz {@see pickBankAccount});
     *   chybí-li/je-li neplatný, použije se výchozí (první v `bank_accounts`)
     * @return array{
     *   period: array{id:int,starts_on:string,ends_on:string}|null,
     *   vh: float, non_deductible_costs: float, non_deductible_provision_release?: float,
     *   depreciation: array{tax:float,accounting:float},
     *   depreciation_by_group: array{tangible:array<int,float>,intangible:float,intangible_from_2021:float,solar_30b:float,unclassified:float},
     *   related_party_country_flag: 'N'|'T'|'Z'|'A',
     *   related_party_appendix: list<array{name:string,country_iso2:string,ic:?string,issued_total:float,received_total:float}>,
     *   bank_account: array{account_number:?string,bank_code:?string,bank_name:?string,iban:?string}|null,
     *   bank_accounts: list<array{id:int,account_number:?string,bank_code:?string,bank_name:?string,iban:?string,is_default:int}>,
     *   disposal_nondeductible_residual: float,
     *   disposal_tax_increase: float, disposal_tax_decrease: float,
     *   non_deductible_groups: array<int|string,float>,
     *   disposal_decrease_groups: array<string,float>, disposal_increase_groups: array<string,float>,
     *   disposals: list<array<string,mixed>>,
     *   securities_cost_excess: float,
     *   securities_sale: array<string,mixed>,
     *   closing_projection: array<string,mixed>,
     *   legal_provisions: array<string,mixed>,
     *   suggestions: array{addbacks:list<array<string,mixed>>,deductions:list<array<string,mixed>>,unpaid_liabilities:array<string,mixed>},
     *   warnings: list<string>
     * }
     */
    public function gather(int $supplierId, int $year, array $inputs = [], ?\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoInputProblems $problems = null, array $keepNegativeLines = []): array
    {
        $decree = (new AccountingDecreeService($this->db))->assertDppoSupported($supplierId, $year);
        $warnings = [];
        $bankAccounts = $this->bankAccounts($supplierId);
        $bankAccount = $this->pickBankAccount($bankAccounts, $inputs['bank_account_id'] ?? null, $warnings);
        $advanceWarnings = $this->paidAdvances?->warnings($supplierId, 'po', $year) ?? [];
        array_push($warnings, ...$advanceWarnings);
        if ($decree === '504') {
            if ($this->nonprofit === null) throw new TaxReturnException('nonprofit_dppo_provider_required', 'Výpočet504 vyžaduje úplný nativní zdroj podkladů.', 422);
            $gathered = $this->nonprofit->gather($supplierId, $year, $inputs, problems: $problems, keepNegativeLines: $keepNegativeLines);
            $gathered['warnings'] = [...(array) ($gathered['warnings'] ?? []), ...$advanceWarnings];
            return $gathered + ['bank_accounts'=>$bankAccounts,'bank_account'=>$bankAccount,'legal_form'=>LossDeductionEligibility::legalForm($this->db->pdo(), $supplierId)];
        }
        $period = $this->periods->findByYear($supplierId, $year);
        // Osobní společnost (v.o.s., k.s.): část základu daně se daní u společníků ({@see PartnershipTaxShare}).
        $partnership = PartnershipTaxShare::forSupplier($this->db->pdo(), $supplierId);
        if ($period === null) {
            return [
                'accounting_decree' => $decree,
                'partnership' => $partnership,
                'legal_form' => LossDeductionEligibility::legalForm($this->db->pdo(), $supplierId),
                'period' => null,
                'vh' => 0.0,
                'non_deductible_costs' => 0.0,
                'non_deductible_groups' => [],
                'depreciation' => ['tax' => 0.0, 'accounting' => 0.0],
                'depreciation_by_group' => ['tangible' => [], 'intangible' => 0.0, 'intangible_from_2021' => 0.0, 'solar_30b' => 0.0, 'unclassified' => 0.0],
                'depreciation_warnings' => [],
                'related_party_country_flag' => 'N',
                'related_party_appendix' => [],
                'bank_account' => $bankAccount,
                'bank_accounts' => $bankAccounts,
                'disposal_nondeductible_residual' => 0.0,
                'disposal_tax_increase' => 0.0,
                'disposal_tax_decrease' => 0.0,
                'disposal_decrease_groups' => [],
                'disposal_increase_groups' => [],
                'disposals' => [],
                'securities_cost_excess' => 0.0,
                'securities_sale' => SecuritiesSaleCostLimit::empty(),
                'closing_projection' => (new ClosingProjectionCalculator())->project(0.0, []) + ['warnings' => []],
                'legal_provisions' => LegalProvisionLedgerService::empty(),
                'suggestions' => ['addbacks' => [], 'deductions' => []],
                'warnings' => array_merge($warnings, [
                    'Pro rok ' . FiscalPeriodKey::label($year) . ' neexistuje účetní období — podklady z deníku nejsou k dispozici. Zkontrolujte, že je zapnuté podvojné účetnictví a účetní období založené.',
                ]),
            ];
        }

        $startsOn = (string) $period['starts_on'];
        $endsOn = (string) $period['ends_on'];

        $vh = $this->profitBeforeTax($supplierId, $startsOn, $endsOn);
        // Rozpuštění účetních rezerv a OP nad jejich tvorbou nesnižuje ř. 40, jde na ř. 112.
        $provisionReleases = $this->nonDeductibleCostsService->provisionReleasesByGroup($supplierId, $startsOn, $endsOn);
        $provisionRelease = round(array_sum($provisionReleases), 2);
        $nonDeductibleGroups = $this->nonDeductibleCostsService->byGroup($supplierId, $startsOn, $endsOn);
        foreach ($provisionReleases as $group => $release) {
            $nonDeductibleGroups[$group] = round(($nonDeductibleGroups[$group] ?? 0.0) + $release, 2);
        }
        $nonDeductible = round(array_sum($nonDeductibleGroups), 2);
        $booked = (new BookedAccountingDepreciation($this->db))->forPeriod($supplierId, $year, $startsOn, $endsOn);
        $dep = $this->depreciation($supplierId, $year, $booked);
        $depWarnings = BookedAccountingDepreciation::warnings($booked);
        $depByGroup = $this->depreciationByGroup($supplierId, $year, $booked['tax_taken_over_by_group']);
        $relatedPartyFlag = $this->relatedPartyCountryFlag($supplierId, $startsOn, $endsOn);
        $relatedPartyAppendix = $this->relatedPartyAppendix($supplierId, $startsOn, $endsOn);
        [$disposalIncrease, $disposalDecrease, $disposals, $disposalWarnings, $disposalDecreaseGroups, $disposalIncreaseGroups] = $this->disposalResiduals($supplierId, $startsOn, $endsOn);
        $securities = (new SecuritiesSaleCostLimit($this->db))->forPeriod($supplierId, $startsOn, $endsOn);
        [$securitiesSuggestion, $securitiesWarnings] = $this->securitiesSaleReview($securities);
        $projection = $this->closingProjection($supplierId, $period, $vh);
        // Tabulka C přílohy č. 1 II. oddílu (VetaG) — zákonné OP k pohledávkám (§8/§8a/§8b/§8c)
        // a zákonné rezervy (§7). Bez služby (unit testy nad SQLite) zůstane prázdný podklad
        // a builder z toho udělá varování, ne tichou nulu.
        $legalProvisions = $this->legalProvisions !== null
            ? $this->legalProvisions->forPeriod($supplierId, (int) $period['id'], $startsOn, $endsOn)
            : LegalProvisionLedgerService::empty();
        $suggestions = [
            'addbacks' => array_merge($this->addbackSuggestions($supplierId, $startsOn, $endsOn), $securitiesSuggestion),
            'deductions' => $this->deductionSuggestions($supplierId, $startsOn, $endsOn),
            // § 23/3/a/11 — dluhy po 30 měsících. Systém je NEPŘIPOČÍTÁVÁ sám: bod 11 má
            // výjimky, které z účetních dat rozpoznat nelze (nedaňový titul, insolvence,
            // sankce, úvěry). Automatika by nadhodnotila základ — stejná chyba jako
            // dnešní podhodnocení, jen opačným směrem.
            'unpaid_liabilities' => $this->unpaidLiabilitySuggestion($supplierId, $year, $endsOn),
            // § 23 odst. 7 — rozdíl proti cenám mezi nespojenými osobami. Úpravu systém
            // NEODVOZUJE: zákon ji ukládá jen tehdy, když rozdíl NENÍ uspokojivě doložen,
            // a doložení (posudek, benchmark, obchodní důvod) leží mimo účetní data.
            // Nabízí tedy to, co eviduje účetní, plus objem transakcí se spojenými osobami
            // jako podklad k posouzení.
            'related_party' => $this->relatedPartySuggestion($supplierId, $year, $startsOn, $endsOn),
        ];

        return [
            'accounting_decree' => $decree,
            'partnership' => $partnership,
            'legal_form' => LossDeductionEligibility::legalForm($this->db->pdo(), $supplierId),
            'period' => [
                'id' => (int) $period['id'],
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                // Existuje starší účetní období? Rozlišuje dva tvary, které z dvojice
                // dat vypadají stejně: první (zkrácený) rok nově vzniklého poplatníka
                // a přechodné období z hospodářského roku na kalendářní, které chce jiný
                // typ přiznání. {@see UnsupportedCaseDetector::checkPeriodShape}
                'is_first' => !$this->periods->existsBefore($supplierId, $startsOn),
            ],
            'vh' => $vh,
            'non_deductible_costs' => $nonDeductible,
            // Rozpad ř. 40 podle účtových skupin pro tabulku A přílohy č. 1 ({@see DppoNonDeductibleTable}).
            'non_deductible_groups' => $nonDeductibleGroups,
            'non_deductible_provision_release' => $provisionRelease,
            'stock_recovery_items' => $this->nonDeductibleCostsService->stockRecoveryAdjustments($supplierId, $startsOn, $endsOn),
            'depreciation' => $dep,
            'depreciation_by_group' => $depByGroup,
            // Upozornění k rozdílu odpisů zvlášť (jsou i ve `warnings`) pro odhad do konce roku.
            'depreciation_warnings' => $depWarnings,
            'related_party_country_flag' => $relatedPartyFlag,
            'related_party_appendix' => $relatedPartyAppendix,
            'bank_account' => $bankAccount,
            'bank_accounts' => $bankAccounts,
            'disposal_nondeductible_residual' => 0.0,
            'disposal_tax_increase' => $disposalIncrease,
            'disposal_tax_decrease' => $disposalDecrease,
            'disposal_decrease_groups' => $disposalDecreaseGroups,
            'disposal_increase_groups' => $disposalIncreaseGroups,
            'disposals' => $disposals,
            // § 24 odst. 2 písm. w) — převis nabývací ceny prodaných podílů nad příjmy
            // z prodeje, automaticky na ř. 40 ({@see SecuritiesSaleCostLimit}).
            'securities_cost_excess' => $securities['addback'],
            'securities_sale' => $securities,
            'closing_projection' => $projection,
            'legal_provisions' => $legalProvisions,
            'suggestions' => $suggestions,
            'warnings' => array_merge($warnings, $depWarnings, $disposalWarnings, $securitiesWarnings),
        ];
    }

    /**
     * FEATURE 1 — projekce dosud NEZAÚČTOVANÝCH závěrkových operací do VH. Zdrojem částek jsou
     * read-only náhledy z {@see ClosingService}; skládá je čistý {@see ClosingProjectionCalculator}.
     * Každý krok se do projekce zahrne JEN pokud ještě není zaúčtovaný (jinak už je ve vh_posted):
     * u 381 podle preview['existing'], u fx podle posted zápisu k rozvahovému dni, u rozpuštění 381
     * z minulého období podle stavu open_next, u odpisů podle depreciation_entries roku (náhled
     * {@see DepreciationPostingService::previewYear()} vrací jen rozdíl proti zaúčtovanému; uzavřený
     * rok se neprojektuje). Bez ClosingService (unit testy) → prázdná projekce.
     *
     * @param array<string,mixed> $period
     * @return array<string,mixed>
     */
    private function closingProjection(int $supplierId, array $period, float $vhPosted): array
    {
        $calc = new ClosingProjectionCalculator();
        if ($this->closing === null) {
            return $calc->project($vhPosted, []) + ['warnings' => []];
        }
        $periodId = (int) $period['id'];
        $endsOn = (string) $period['ends_on'];
        $sources = [];
        $warnings = [];
        // Každý náhled izolovaně: chyba jednoho kroku (např. chybí kontace) nesmí shodit náhled,
        // ale nesmí ani tiše zmizet z projektovaného VH a daně. Vynechaný krok se zaloguje
        // a vrátí v `warnings`, aby náhled hlásil neúplnou projekci.
        $read = static function (string $source, callable $preview) use (&$warnings, $supplierId): void {
            try {
                $preview();
            } catch (\Throwable $e) {
                if (TransactionFailure::aborted($e)) {
                    throw $e;
                }
                error_log(sprintf('DPPO projekce uzávěrky (firma %d): krok %s vynechán: %s: %s', $supplierId, $source, $e::class, $e->getMessage()));
                $warnings[] = ['source' => $source, 'reason' => property_exists($e, 'errorCode') && trim($e->getMessage()) !== ''
                    ? mb_substr(trim($e->getMessage()), 0, 300)
                    : 'Náhled kroku selhal, podrobnosti jsou v logu serveru.'];
            }
        };
        // Odpisy a zásoby jen v neuzavřeném roce: uzavřený rok je má zaúčtované (nebo krok
        // vědomě přeskočený) a jeho náhled se nesmí měnit.
        $open = !AccountingPeriodStatus::isClosed((string) ($period['status'] ?? ''));
        if ($open && $this->depreciationPreview !== null) {
            $read('depreciation', function () use (&$sources, $supplierId, $period): void {
                $sources['depreciation'] = $this->depreciationPreview->previewYear($supplierId, (int) $period['fiscal_year']);
            });
        }
        if ($open) {
            $read('stock', function () use (&$sources, $supplierId, $periodId): void {
                // Zásoby způsobem B: jen dokud není uzávěrkový slot zaúčtovaný (pak je ve vh_posted).
                $stock = $this->closing->stockValuationProjection($supplierId, $periodId);
                if ($stock['applicable'] && !$stock['posted']) {
                    $sources['stock'] = $stock;
                }
            });
        }
        $read('small_asset', function () use (&$sources, $supplierId, $periodId): void {
            $sources['small_asset'] = $this->closing->smallAssetAccrualPreview($supplierId, $periodId);
        });
        $read('prepaid', function () use (&$sources, $supplierId, $periodId): void {
            $sources['prepaid'] = $this->closing->prepaidExpenseAccrualPreview($supplierId, $periodId);
        });
        $read('deferred_revenue', function () use (&$sources, $supplierId, $periodId): void {
            $sources['deferred_revenue'] = $this->closing->deferredRevenueAccrualPreview($supplierId, $periodId);
        });
        $read('fx', function () use (&$sources, $supplierId, $periodId, $endsOn): void {
            // fx jen když ještě NENÍ zaúčtováno k rozvahovému dni (jinak už je ve vh_posted).
            if (!$this->hasPostedFxRevaluation($supplierId, $endsOn)) {
                $sources['fx'] = $this->closing->fxPreview($supplierId, $periodId);
            }
        });
        $read('provisions', function () use (&$sources, $supplierId, $periodId): void {
            $sources['provisions'] = $this->closing->provisionsPreview($supplierId, $periodId);
        });
        $read('estimates', function () use (&$sources, $supplierId, $periodId): void {
            $sources['estimates'] = $this->closing->estimatesSuggest($supplierId, $periodId);
        });
        // Agenda Časové rozlišení: jen v neuzavřeném roce, uzavřený má rozpuštění v deníku.
        if ($open) {
            $read('accrual_agenda', function () use (&$sources, $supplierId, $periodId): void {
                $sources['accrual_agenda'] = $this->closing->accrualAgendaProjection($supplierId, $periodId);
            });
        }
        $read('prior_release', function () use (&$sources, $supplierId, $periodId): void {
            $rel = $this->closing->priorDeferralReleaseProjection($supplierId, $periodId);
            if (($rel['applicable'] ?? false) === true) {
                $sources['prior_release'] = $rel;
            }
        });
        return $calc->project($vhPosted, $sources) + ['warnings' => $warnings];
    }

    /** Je k rozvahovému dni zaúčtované přecenění kurzových rozdílů (aby se fx neprojektovalo dvakrát)? */
    private function hasPostedFxRevaluation(int $supplierId, string $endsOn): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM journal_entries
              WHERE supplier_id = ? AND source_type = 'fx_revaluation'
                AND posted_at IS NOT NULL AND reversed_by IS NULL
                AND entry_date = ? LIMIT 1"
        );
        $stmt->execute([$supplierId, $endsOn]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * FEATURE 2a — auto-návrh PŘIPOČITATELNÝCH položek (§25) k ř.40: obraty účtů, které bývají
     * daňově neuznatelné (513 reprezentace, 543 dary, 545 pokuty/penále, 549 manka a škody, 528),
     * i když nemají tax_deductibility='non_deductible'. Účetní je jen ZVÁŽÍ a potvrdí — systém je
     * NEpřičítá automaticky. `already_non_deductible` = účet už je v auto-součtu ř.40 (nedaňový).
     *
     * @return list<array{account_code:string,name:string,amount:float,hint_key:string,already_non_deductible:bool}>
     */
    private function addbackSuggestions(int $supplierId, string $startsOn, string $endsOn): array
    {
        $prefixes = array_keys(self::LIKELY_NONDEDUCTIBLE);
        $likeSql = implode(' OR ', array_fill(0, count($prefixes), 'a.account_code LIKE ?'));
        $params = array_merge([$supplierId, $startsOn, $endsOn, ClosingSourceId::STOCK_SLOT_BASE], array_map(static fn (string $p): string => $p . '%', $prefixes));
        $stockScope = $this->nonDeductibleCostsService->excludeStockAddbackSuggestions();
        $stockOffset = $this->nonDeductibleCostsService->stockAddbackSuggestionOffset();
        $stmt = $this->db->pdo()->prepare(
            "WITH RECURSIVE " . JournalTaxOrigin::cte($supplierId) . ", per_entry AS (
                SELECT a.account_code,a.name,a.tax_deductibility,
                    SUM(CASE WHEN l.side='debit' THEN l.signed_amount ELSE -l.signed_amount END) - ($stockOffset) AS turnover
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               " . JournalTaxOrigin::join() . "
               " . \MyInvoice\Repository\AccountDefinitionRepository::journalJoin($supplierId) . "
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND " . JournalTaxOrigin::includedSql() . "
                AND a.account_type = 'expense'
                AND (" . $likeSql . "){$stockScope}
              GROUP BY e.id,e.supplier_id,e.source_type,e.reversed_by,a.account_code,a.name,a.tax_deductibility
            ) SELECT account_code,name,tax_deductibility,SUM(turnover) AS turnover FROM per_entry
                GROUP BY account_code,name,tax_deductibility ORDER BY turnover DESC"
        );
        $stmt->execute($params);
        $groups = [];
        foreach ($stmt->fetchAll() as $row) $groups[$row['account_code']][] = $row;
        $out = [];
        foreach ($groups as $rows) {
            $row = $rows[0];
            $total = $reviewable = 0.0;
            foreach ($rows as $segment) {
                $total += (float) $segment['turnover'];
                if ($segment['tax_deductibility'] !== 'non_deductible') $reviewable += (float) $segment['turnover'];
            }
            $already = (int) round($reviewable * 100) === 0;
            $amount = round($already ? $total : $reviewable, 2);
            if (count($rows) > 1) $row['name'] = (new \MyInvoice\Repository\ChartOfAccountsRepository($this->db))->findByCode($supplierId, $row['account_code'], $endsOn)['name'] ?? $row['name'];
            if ((int) round($amount * 100) === 0) {
                continue;
            }
            $group = substr((string) $row['account_code'], 0, 3);
            $out[] = [
                'account_code' => (string) $row['account_code'],
                'name' => (string) $row['name'],
                'amount' => $amount,
                'hint_key' => self::LIKELY_NONDEDUCTIBLE[$group] ?? 'taxReturn.suggest_other',
                'already_non_deductible' => $already,
            ];
        }
        return $out;
    }

    /**
     * Prodej podílů a cenných papírů (§ 24 odst. 2 písm. w) ZDP): převis 561P nad 661 jde
     * na ř. 40 automaticky, zbytek převisu (561C, 561 bez analytiky) jen jako návrh k posouzení
     * — u dluhopisů a papírů oceňovaných reálnou hodnotou je náklad daňový celý (písm. r).
     *
     * @param array<string,mixed> $s výstup {@see SecuritiesSaleCostLimit::forPeriod()}
     * @return array{0:list<array<string,mixed>>,1:list<string>}
     */
    private function securitiesSaleReview(array $s): array
    {
        $fmt = static fn (float $v): string => number_format($v, 2, ',', ' ') . ' Kč';
        $suggestions = [];
        $warnings = [];
        if ($s['addback'] > 0.0) {
            $warnings[] = 'Nabývací cena prodaných podílů (561P, ' . $fmt($s['shares_cost']) . ') převyšuje příjmy '
                . 'z prodeje podílů a cenných papírů (661, ' . $fmt($s['income']) . '). Převis ' . $fmt($s['addback'])
                . ' je podle § 24 odst. 2 písm. w) ZDP nedaňový a připočítá se na ř. 40.';
        }
        if ($s['shares_cost'] > 0.0) {
            $warnings[] = 'Prodej podílů: § 24 odst. 2 písm. w) ZDP omezuje nabývací cenu každého podílu příjmem '
                . 'z jeho vlastního prodeje. Automatický připočet porovnává jen úhrny 561P a 661, je tedy spodní mezí; '
                . 'ztrátu z jednoho podílu kompenzovanou ziskem z jiného připočtěte ruční položkou. Je-li příjem '
                . 'z převodu podílu osvobozen (§ 19 odst. 1 písm. ze) ZDP), je nedaňová celá nabývací cena '
                . 'a příjem patří na ř. 110 — obojí zadejte ručně.';
        }
        if ($s['review_amount'] > 0.0) {
            $suggestions[] = [
                'account_code' => '561',
                'name' => 'Prodané cenné papíry nad příjmy z prodeje',
                'amount' => $s['review_amount'],
                'hint_key' => 'taxReturn.suggest_561',
                'already_non_deductible' => false,
            ];
        }
        return [$suggestions, $warnings];
    }

    /**
     * FEATURE 2b — auto-návrh ODEČITATELNÝCH položek: obrat účtu 543 (dary) jako možný odečet
     * §20/8 ZDP. Daňovou ztrátu minulých let (§34) nabízí FE z karty tax_losses. Návrh, ne
     * automatický odečet.
     *
     * @return list<array{key:string,account_code:string,amount:float,hint_key:string}>
     */
    /**
     * FEATURE — návrh připočtení neuhrazených dluhů po 30 měsících (§ 23/3/a/11) a jejich
     * snížení po úhradě (§ 23/3/c/6). Bez služby (unit testy bez ledger tabulky) vrací
     * prázdný návrh, aby ostatní podklady dojely.
     *
     * @return array<string,mixed>
     */
    private function unpaidLiabilitySuggestion(int $supplierId, int $year, string $endsOn): array
    {
        $empty = ['rows' => [], 'total_increase' => 0.0, 'total_decrease' => 0.0, 'net_delta' => 0.0, 'warnings' => []];
        if ($this->unpaidLiabilities === null) {
            return $empty;
        }
        try {
            $p = $this->unpaidLiabilities->preview($supplierId, $year, $endsOn);
        } catch (\Throwable) {
            // Chybějící migrace nesmí shodit celý náhled přiznání.
            return $empty;
        }

        return [
            'rows'           => $p['rows'],
            'total_increase' => $p['total_increase'],
            'total_decrease' => $p['total_decrease'],
            'net_delta'      => $p['net_delta'],
            'warnings'       => $p['warnings'],
        ];
    }

    /**
     * § 23 odst. 7 ZDP — úpravy základu daně o rozdíl proti cenám mezi nespojenými osobami
     * a podklad k jejich posouzení (objem transakcí, měřitelné cenové odchylky).
     *
     * Bez služby (unit testy bez ledger tabulky) vrací prázdný návrh, aby ostatní podklady
     * dojely — shodně s {@see unpaidLiabilitySuggestion()}.
     *
     * @return array<string,mixed>
     */
    private function relatedPartySuggestion(int $supplierId, int $year, string $startsOn, string $endsOn): array
    {
        $empty = [
            'rows' => [], 'total_increase' => 0.0, 'total_decrease' => 0.0, 'net_delta' => 0.0,
            'transactions_total' => 0.0, 'transactions_count' => 0, 'deviations' => [],
        ];
        if ($this->relatedParties === null) {
            return $empty;
        }
        try {
            $adjustments = $this->relatedParties->adjustments($supplierId, $year);
            $transactions = $this->relatedParties->transactions($supplierId, $startsOn, $endsOn);
            $deviations = $this->relatedParties->priceDeviations($supplierId, $startsOn, $endsOn);
        } catch (\Throwable) {
            // Chybějící migrace nesmí shodit celý náhled přiznání.
            return $empty;
        }

        return $adjustments + [
            'transactions_total' => round(array_sum(array_column($transactions, 'amount')), 2),
            'transactions_count' => count($transactions),
            'deviations'         => $deviations,
        ];
    }

    private function deductionSuggestions(int $supplierId, string $startsOn, string $endsOn): array
    {
        $out = [];
        $donations = $this->accountGroupExpense($supplierId, $startsOn, $endsOn, '543');
        if ((int) round($donations * 100) !== 0) {
            $out[] = [
                'key' => 'donation_543',
                'account_code' => '543',
                'amount' => round($donations, 2),
                'hint_key' => 'taxReturn.suggest_deduct_543',
            ];
        }
        return $out;
    }

    /** Čistý nákladový obrat (debet − kredit) účtové skupiny za období, mimo close_books zápis (skladové sloty §3.4 se počítají). */
    private function accountGroupExpense(int $supplierId, string $startsOn, string $endsOn, string $groupPrefix): float
    {
        $stmt = $this->db->pdo()->prepare(
            "WITH RECURSIVE " . JournalTaxOrigin::cte($supplierId) . " SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0) AS c
               FROM journal_entry_lines l
               JOIN journal_entries e   ON e.id = l.entry_id
               " . JournalTaxOrigin::join() . "
               JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND e.posted_at IS NOT NULL
                AND e.entry_date BETWEEN ? AND ?
                AND " . JournalTaxOrigin::includedSql() . "
                AND a.account_type = 'expense'
                AND a.account_code LIKE ?"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, ClosingSourceId::STOCK_SLOT_BASE, $groupPrefix . '%']);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * VH před zdaněním = Σ (6xx credit−debit) − Σ (5xx mimo 59x debit−credit) = Σ (credit−debit)
     * přes výnosy+náklady mimo 59x.
     *
     * KRITICKÉ: vyloučit JEN close_books zápis (source_type='closing', source_id =
     * period_id < STOCK_SLOT_BASE) — po uzávěrce převádí MD 6xx/D 710 a MD 710/D 5xx
     * výsledkové účty na nulu a jeho řádky na 6xx/5xx (protistrana 710 je typu 'closing',
     * tj. nefiltruje se account_type) by jinak vynulovaly operativní VH. Slotované
     * skladové zápisy §3.4 (source_id >= STOCK_SLOT_BASE, snížení 501/504, manka 549,
     * přebytky 648) do VH PATŘÍ a POČÍTAJÍ SE. Zrcadlí ClosingRepository::plBalances.
     */
    private function profitBeforeTax(int $supplierId, string $startsOn, string $endsOn): float
    {
        return (new DppoBooksFingerprint($this->db))->profitBeforeTax($supplierId, $startsOn, $endsOn);
    }

    /**
     * Uplatněné DAŇOVÉ odpisy za rok rozpadlé podle přílohy č. 1 II. oddílu, tabulka B
     * (řádek karty určuje {@see tableBRow()}). `unclassified` = daňové odpisy hmotného
     * majetku bez odpisové skupiny na kartě — do tabulky B se promítnout nedají, builder
     * z toho udělá varování místo tichého vynechání.
     *
     * @param array{tangible:array<int,float>,intangible:float,intangible_from_2021?:float,solar_30b?:float,unclassified:float} $takenOver daňové
     *   odpisy převzatých měsíců karet „daňový = účetní" ({@see BookedAccountingDepreciation})
     * @return array{tangible: array<int,float>, intangible: float, intangible_from_2021: float, solar_30b: float, unclassified: float}
     */
    private function depreciationByGroup(int $supplierId, int $fiscalYear, array $takenOver): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.kind, a.tax_group, a.tax_method, a.is_solar_30b, a.acquisition_date, a.put_into_use_date,
                    COALESCE(SUM(de.amount), 0) AS total
               FROM depreciation_entries de
               JOIN assets a ON a.id = de.asset_id
              WHERE de.supplier_id = ? AND de.kind = \'tax\' AND de.fiscal_year = ?
              GROUP BY a.id, a.kind, a.tax_group, a.tax_method, a.is_solar_30b, a.acquisition_date, a.put_into_use_date'
        );
        $stmt->execute([$supplierId, $fiscalYear]);
        $out = [
            'tangible' => $takenOver['tangible'],
            'intangible' => (float) $takenOver['intangible'],
            'intangible_from_2021' => (float) ($takenOver['intangible_from_2021'] ?? 0.0),
            'solar_30b' => (float) ($takenOver['solar_30b'] ?? 0.0),
            'unclassified' => (float) $takenOver['unclassified'],
        ];
        foreach ($stmt->fetchAll() as $row) {
            $amount = round((float) $row['total'], 2);
            if ($amount !== 0.0) {
                self::addToTableB($out, $row, $amount);
            }
        }
        return $out;
    }

    /**
     * Řádek tabulky B přílohy č. 1 II. oddílu DPPO, na který patří daňový odpis karty
     * (pokyny k tiskopisu, „K tabulce B"):
     *   - hmotný majetek na řádku své odpisové skupiny 1–6 (`int`), včetně mimořádných
     *     odpisů § 30a (skupina 1 nebo 2; karta bez skupiny je ve 2. skupině, kam patří
     *     bezemisní silniční vozidla);
     *   - fotovoltaika odpisovaná podle § 30b na ř. 9 (`solar_30b`);
     *   - nehmotný majetek pořízený před rokem 2021 na ř. 10 (§ 32a, `intangible`), od roku
     *     2021 na ř. 12 (účetní odpisy podle § 24/2/v, `intangible_from_2021`);
     *   - hmotný majetek bez skupiny `unclassified`.
     * Jediné místo pravidla pro odpisy z řádků odpisů i z převzatých měsíců karet.
     *
     * @param array<string,mixed> $card kind, tax_group, tax_method, is_solar_30b, acquisition_date, put_into_use_date
     */
    public static function tableBRow(array $card): int|string
    {
        if ((string) ($card['kind'] ?? '') === 'intangible') {
            $acquired = (string) ($card['acquisition_date'] ?? $card['put_into_use_date'] ?? '');
            return $acquired !== '' && $acquired >= self::INTANGIBLE_24V_FROM ? 'intangible_from_2021' : 'intangible';
        }
        if (!empty($card['is_solar_30b'])) {
            return 'solar_30b';
        }
        $group = ($card['tax_group'] ?? null) !== null ? (int) $card['tax_group'] : null;
        if ($group === null && (string) ($card['tax_method'] ?? '') === 'extraordinary') {
            $group = 2;
        }
        return $group !== null && $group >= 1 && $group <= 6 ? $group : 'unclassified';
    }

    /**
     * @param array{tangible:array<int,float>,intangible:float,intangible_from_2021:float,solar_30b:float,unclassified:float} $byGroup
     * @param array<string,mixed> $card
     */
    public static function addToTableB(array &$byGroup, array $card, float $amount): void
    {
        $row = self::tableBRow($card);
        if (is_int($row)) {
            $byGroup['tangible'][$row] = round(($byGroup['tangible'][$row] ?? 0.0) + $amount, 2);
            return;
        }
        $byGroup[$row] = round(($byGroup[$row] ?? 0.0) + $amount, 2);
    }

    /**
     * § 23 odst. 7 ZDP (VetaD/spoj_zahr) — uskutečnil poplatník transakce se spojenou
     * osobou (clients.related_party=1) a byla tato osoba tuzemská, nebo zahraniční, nebo
     * obojí? Vlastní dotaz místo volání {@see \MyInvoice\Service\Tax\RelatedPartyService}
     * — ta vrací transakce k lidskému náhledu, ne zemi protistrany; přidávat tam sloupec
     * navíc pro jednoho volajícího by rozšiřovalo cizí rozhraní kvůli DPPO detailu.
     *
     * @return 'N'|'T'|'Z'|'A'
     */
    private function relatedPartyCountryFlag(int $supplierId, string $startsOn, string $endsOn): string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT co.iso2 AS iso2
               FROM invoices i
               JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
               JOIN countries co ON co.id = c.country_id
              WHERE i.supplier_id = ? AND c.related_party = 1
                AND i.status NOT IN ('draft','cancelled')
                AND i.invoice_type IN ('invoice','credit_note','tax_document')
                AND i.effective_tax_date BETWEEN ? AND ?
              UNION ALL
             SELECT co.iso2
               FROM purchase_invoices p
               JOIN clients v ON v.id = p.vendor_id AND v.supplier_id = p.supplier_id
               JOIN countries co ON co.id = v.country_id
              WHERE p.supplier_id = ? AND v.related_party = 1
                AND p.status NOT IN ('draft','cancelled')
                AND p.document_kind IN ('invoice','receipt','credit_note','tax_document')
                AND p.effective_cost_date BETWEEN ? AND ?"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, $supplierId, $startsOn, $endsOn]);
        $hasDomestic = false;
        $hasForeign = false;
        foreach ($stmt->fetchAll() as $row) {
            if (strtoupper((string) $row['iso2']) === 'CZ') {
                $hasDomestic = true;
            } else {
                $hasForeign = true;
            }
        }
        if ($hasDomestic && $hasForeign) {
            return 'A';
        }
        if ($hasForeign) {
            return 'Z';
        }
        if ($hasDomestic) {
            return 'T';
        }
        return 'N';
    }

    /**
     * § 23 odst. 7 ZDP (VetaA) — objem transakcí se spojenými osobami PO PROTISTRANĚ, podklad
     * pro přehled transakcí se spojenými osobami (příloha DPPDP9). Vlastní dotaz místo
     * agregace {@see \MyInvoice\Service\Tax\RelatedPartyService::transactions()} ze stejného
     * důvodu jako u {@see relatedPartyCountryFlag()} — ta vrací transakce k lidskému náhledu
     * (bez ic/země protistrany), přidávat tam sloupce navíc kvůli jednomu DPPO volajícímu by
     * rozšiřovalo cizí rozhraní. Stejné filtry (status, typ dokladu, datumový rozsah) jako
     * {@see relatedPartyCountryFlag()}, aby `spoj_zahr` (VetaD) a VetaA vycházely ze STEJNÉ
     * množiny dokladů — jinak by si mohly odporovat (příznak tvrdí zahraniční spojenou osobu,
     * příloha ji ale nenese, nebo naopak).
     *
     * Aplikace NEROZLIŠUJE druh transakce (služby/licence/úroky/nájem/úvěry/dlouhodobý
     * majetek/zásoby/pohledávky-závazky/podíly na zisku) — na fakturách a přijatých dokladech
     * není žádný takový příznak. Souhrn jde do jediného pole VetaA, které bez odhadu sedí:
     * katalogové „ostatní transakce" (ost_trans_sl1/2 — výnos/náklad, viz DppoXmlBuilder::buildVetaA).
     * Bezúplatná plnění, záruky, cash-pooling a stavy pohledávek/závazků ke konci období
     * (dlouhodobé i krátkodobé) appka neeviduje vůbec — zůstávají v XML prázdné, ne odhadnuté.
     *
     * @return list<array{name:string, country_iso2:string, ic:?string, issued_total:float, received_total:float}>
     */
    private function relatedPartyAppendix(int $supplierId, string $startsOn, string $endsOn): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 'issued' AS direction, c.id AS partner_id, c.company_name AS name, c.ic AS ic,
                    co.iso2 AS country_iso2, ROUND(i.total_without_vat, 2) AS amount
               FROM invoices i
               JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
               JOIN countries co ON co.id = c.country_id
              WHERE i.supplier_id = ? AND c.related_party = 1
                AND i.status NOT IN ('draft','cancelled')
                AND i.invoice_type IN ('invoice','credit_note','tax_document')
                AND i.effective_tax_date BETWEEN ? AND ?
              UNION ALL
             SELECT 'received', v.id, v.company_name, v.ic, co.iso2, ROUND(p.total_without_vat, 2)
               FROM purchase_invoices p
               JOIN clients v ON v.id = p.vendor_id AND v.supplier_id = p.supplier_id
               JOIN countries co ON co.id = v.country_id
              WHERE p.supplier_id = ? AND v.related_party = 1
                AND p.status NOT IN ('draft','cancelled')
                AND p.document_kind IN ('invoice','receipt','credit_note','tax_document')
                AND p.effective_cost_date BETWEEN ? AND ?"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn, $supplierId, $startsOn, $endsOn]);

        $byPartner = [];
        foreach ($stmt->fetchAll() as $row) {
            $id = (int) $row['partner_id'];
            if (!isset($byPartner[$id])) {
                $ic = trim((string) ($row['ic'] ?? ''));
                $byPartner[$id] = [
                    'name' => (string) ($row['name'] ?? ''),
                    'country_iso2' => strtoupper((string) $row['country_iso2']),
                    'ic' => $ic !== '' ? $ic : null,
                    'issued_total' => 0.0,
                    'received_total' => 0.0,
                ];
            }
            $key = (string) $row['direction'] === 'issued' ? 'issued_total' : 'received_total';
            $byPartner[$id][$key] = round($byPartner[$id][$key] + (float) $row['amount'], 2);
        }

        return array_values($byPartner);
    }

    /**
     * Všechny aktivní CZK bankovní účty poplatníka (`currencies`, stejný zdroj jako
     * platební příkazy — {@see \MyInvoice\Repository\PaymentOrderRepository::payerAccounts}),
     * seřazené stejně jako dřívější {@see pickBankAccount} výchozí volba (`is_default DESC,
     * id`) — FE z nich staví nabídku výběru účtu pro vrácení přeplatku (VetaNP), první
     * v pořadí je i výchozí volba, když uživatel nevybere jinak.
     *
     * @return list<array{id:int,account_number:?string,bank_code:?string,bank_name:?string,iban:?string,is_default:int}>
     */
    private function bankAccounts(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, account_number, bank_code, bank_name, iban, is_default
               FROM currencies
              WHERE supplier_id = ? AND code = 'CZK' AND is_active = 1
           ORDER BY is_default DESC, id"
        );
        $stmt->execute([$supplierId]);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Účet pro vrácení přeplatku (VetaNP) — dřív appka vždy tiše vzala první aktivní CZK
     * účet (`is_default DESC, id`), tj. rozhodovala za poplatníka; s víc účty nemusí být
     * ta volba správná (přeplatek nemusí mířit na provozní účet). Teď je to volba uložená
     * v ručních vstupech přiznání (`bank_account_id`, {@see TaxReturnService::sanitizeInputs}),
     * dřívější automatická volba zůstává VÝCHOZÍ (první v `$accounts`), ne jedinou možností.
     *
     * Neplatné/smazané/neaktivní `$requestedId` (starý výběr, účet mezitím zrušen) tiše
     * NEPADÁ — spadne zpátky na výchozí účet a přidá warning, ať si toho účetní všimne a
     * volbu v přiznání obnoví, místo aby přiznání potichu neslo jiný účet, než čekala.
     *
     * @param list<array{id:int,account_number:?string,bank_code:?string,bank_name:?string,iban:?string,is_default:int}> $accounts
     * @param list<string> $warnings
     * @return array{account_number:?string,bank_code:?string,bank_name:?string,iban:?string}|null
     */
    private function pickBankAccount(array $accounts, mixed $requestedId, array &$warnings): ?array
    {
        if ($accounts === []) {
            return null;
        }
        if ($requestedId !== null && $requestedId !== '') {
            $id = (int) $requestedId;
            foreach ($accounts as $row) {
                if ((int) $row['id'] === $id) {
                    return $row;
                }
            }
            $warnings[] = 'Vybraný bankovní účet pro vrácení přeplatku daně (id ' . $id . ') už '
                . 'neexistuje nebo není aktivní CZK účet — použit výchozí účet firmy místo něj. '
                . 'Zkontrolujte volbu bankovního účtu v přiznání (podklady) a uložte ji znovu.';
        }
        return $accounts[0];
    }

    /**
     * Daňové odpisy roku z karet majetku (řádky `depreciation_entries` a u karet „daňový =
     * účetní" převzaté měsíce roku), účetní odpisy karet tak, jak jsou v knihách, i převzaté
     * z deníku původního programu ({@see BookedAccountingDepreciation}).
     *
     * @param array{total:float,tax_taken_over:float} $booked
     * @return array{tax:float,accounting:float}
     */
    private function depreciation(int $supplierId, int $fiscalYear, array $booked): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(amount), 0)
               FROM depreciation_entries
              WHERE supplier_id = ? AND fiscal_year = ? AND kind = 'tax'"
        );
        $stmt->execute([$supplierId, $fiscalYear]);
        return [
            'tax' => round((float) $stmt->fetchColumn() + $booked['tax_taken_over'], 2),
            'accounting' => $booked['total'],
        ];
    }

    /**
     * Můstek účetní a daňové ZC vyřazeného majetku. U daru/škody je účetní ZC
     * už přičtena přes nedaňový účet 543/549, proto se daňová ZC znovu nepřičítá.
     * U prodeje/likvidace se rozdíl promítne do ř. 40 (účetní ZC vyšší) nebo ř. 160
     * (daňová ZC vyšší), viz {@see DppoReturnCalculator}.
     *
     * Obě ZC dodává {@see DisposalResiduals} (jediné místo, kde se určují): účetní ZC
     * i u majetku vyřazeného mimo modul majetku (převzatý deník), daňovou ZC nikdy
     * jako vstupní cenu odpisovaného majetku bez daňové historie — ta je neznámá
     * a můstek se u ní nedopočítá (varování, ne fiktivní odpočet).
     *
     * Pátý prvek rozděluje snížení (ř. 160) podle účtové skupiny nákladu vyřazení —
     * zvláštní příloha k ř. 160 ho podle pokynů vyžaduje. Šestý stejně rozděluje zvýšení
     * (ř. 40) pro tabulku A.
     *
     * @return array{0:float,1:float,2:list<array<string,mixed>>,3:list<string>,4:array<string,float>,5:array<string,float>}
     */
    private function disposalResiduals(int $supplierId, string $startsOn, string $endsOn): array
    {
        $residuals = (new DisposalResiduals($this->db))->forPeriod($supplierId, $startsOn, $endsOn);

        $increase = 0.0;
        $decrease = 0.0;
        $decreaseGroups = [];
        $increaseGroups = [];
        $disposals = [];
        $warnings = $residuals['warnings'];
        $hasLimited = false;
        foreach ($residuals['rows'] as $row) {
            $deductibility = DisposalResiduals::deductibility($row['disposal_type']);
            $bookResidual = $row['book_residual_value'];
            $taxResidual = $row['tax_residual_value'];

            $taxIncrease = 0.0;
            $taxDecrease = 0.0;
            $deductible = $row['tax_deductible_value'];
            if ($deductibility === 'full' && $deductible !== null) {
                $taxIncrease = max(0.0, round($bookResidual - $deductible, 2));
                $taxDecrease = max(0.0, round($deductible - $bookResidual, 2));
                $increase += $taxIncrease;
                $decrease += $taxDecrease;
                if ($taxIncrease > 0.0) {
                    $increaseGroups[$row['expense_group']] = round(($increaseGroups[$row['expense_group']] ?? 0.0) + $taxIncrease, 2);
                }
                if ($taxDecrease > 0.0) {
                    $decreaseGroups[$row['expense_group']] = round(($decreaseGroups[$row['expense_group']] ?? 0.0) + $taxDecrease, 2);
                }
            } elseif ($deductibility === 'limited') {
                $hasLimited = true;
            }

            $disposals[] = [
                'asset_id' => $row['asset_id'],
                'inventory_number' => $row['inventory_number'],
                'name' => $row['name'],
                'disposal_date' => $row['disposal_date'],
                'disposal_type' => $row['disposal_type'],
                'tax_residual_value' => $taxResidual,
                'tax_residual_source' => $row['tax_residual_source'],
                'book_residual_value' => $bookResidual,
                'book_residual_source' => $row['book_residual_source'],
                'journal_residual_value' => $row['journal_residual_value'],
                'expense_group' => $row['expense_group'],
                'deductibility' => $deductibility,
                'non_deductible_part' => $taxResidual !== null && $deductible !== null ? round($taxResidual - $deductible, 2) : 0.0,
                'tax_increase' => $taxIncrease,
                'tax_decrease' => $taxDecrease,
            ];
        }

        if ($hasLimited) {
            $warnings[] = 'U vyřazení typu „škoda" je účetní ZC vedena jako nedaňová. Uznatelnou část do výše náhrad '
                . '(nebo při živelní pohromě dle §24/2/l ZDP) uplatněte ruční snižující položkou §23.';
        }

        return [round($increase, 2), round($decrease, 2), $disposals, $warnings, $decreaseGroups, $increaseGroups];
    }
}
