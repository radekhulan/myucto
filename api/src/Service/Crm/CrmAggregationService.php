<?php

declare(strict_types=1);

namespace MyInvoice\Service\Crm;

use MyInvoice\Infrastructure\Cache\EntityCache;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Accounting\AccountingPeriodHealthService;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Accounting\JournalIntegrityService;
use MyInvoice\Service\Accounting\Obligations\OtherItemForecastService;
use MyInvoice\Service\Invoice\ProformaPaymentDocuments;
use MyInvoice\Service\Invoice\ProformaVatRates;
use MyInvoice\Service\Invoice\TakenOverPayment;
use MyInvoice\Service\Invoice\OverduePolicy;
use MyInvoice\Service\Report\CzechWorkingDays;
use MyInvoice\Service\Procurement\ProcurementReport;
use MyInvoice\Service\Report\TaxReportLink;
use MyInvoice\Service\Accounting\UnbookedDocumentsCounter;
use MyInvoice\Service\License\CommercialFeatureAccess;
use MyInvoice\Service\License\LicenseService;
use MyInvoice\Service\License\LicenseState;
use MyInvoice\Service\Tax\Return\DppoFilingDeadline;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Service\Tax\VatPaymentInstruction;
use MyInvoice\Service\Vat\VatStatusService;
use MyInvoice\Support\Sql\RetentionSql;
use MyInvoice\Support\Sql\PayablePredicate;
use MyInvoice\Support\Sql\AdvanceSettledSql;
use MyInvoice\Support\Sql\CzkAmountExpr;
use MyInvoice\Support\Sql\PurchaseCostSql;

/**
 * CRM dashboard aggregation queries.
 *
 * Čte z `crm_monthly_summary` (pre-aggregated přes sp_recompute_crm_monthly_summary).
 * Plus live queries pro top klienti/vendoři (z invoices/purchase_invoices direct).
 *
 * Period filters:
 *   - 'current_month' / 'last_month' / 'ytd' (year-to-date) / 'last_12m'
 *
 * Multi-currency: vrací breakdown per currency. UI nabídne CurrencyPicker.
 */
final class CrmAggregationService
{
    // $taxReturns je nullable — PHP-DI autowiring volitelný class-param nevyplní
    // (viz Bootstrap.php), proto má explicitní binding s reálnou instancí; testy,
    // které CrmAggregationService staví ručně jen s Connection (a actionItems()
    // nevolají), zůstávají funkční i bez něj (dppoBalanceDueItem() se sama-gatuje).
    public function __construct(
        private readonly Connection $db,
        private readonly ?TaxReturnService $taxReturns = null,
        private readonly ?JournalIntegrityService $journalIntegrity = null,
        // Licence do „Akcí pro tebe" (blížící se konec trialu / překročený rozsah /
        // vypršení). `current()` je čistě lokální — čte řádek `license` a dopočítá stav,
        // žádné volání licenčního serveru, takže feed nezpomalí ani neselže offline.
        private readonly ?LicenseService $license = null,
        // § 6/§ 94 ZDPH (EPIC VH-07) — termín přihlášky k registraci DPH do daňového
        // kalendáře. Volitelný ze stejného důvodu jako $taxReturns (ruční konstrukce
        // v testech jen s Connection); produkční binding v Bootstrapu ho dodává.
        private readonly ?\MyInvoice\Service\Report\VatRegistrationService $vatRegistration = null,
        // Cache náhledu doplatku daně (viz taxBalanceDueItem). Volitelná ze stejného
        // důvodu jako ostatní — ruční konstrukce v testech; produkční binding
        // v Bootstrapu ji dodává. Bez ní se výpočet dělá vždy znovu.
        ?EntityCache $cache = null,
        private readonly OverduePolicy $overduePolicy = new OverduePolicy(new Config([])),
    ) {
        $this->cache = $cache ?? EntityCache::disabled();
    }

    private readonly EntityCache $cache;

    // ── Sjednocená metodika s Tržbami/Náklady (Stats/PurchaseSummary) ──────────
    // Tržby/náklady/zisk se prezentují BEZ DPH pro plátce (DPH je průběžná položka),
    // GROSS jen pro neplátce. Datová báze = DUZP s fallbackem na vystavení, ať
    // období sedí s „Obratem" ve Tržbách. Cash metriky (cashflow, aging) zůstávají
    // gross — řeší se vlastními dotazy níže.
    /** Datum pro zařazení tržby do období (DUZP, fallback vystavení) — jako Stats.
     *  PERSISTENT gen-col effective_tax_date = COALESCE(tax_date, issue_date) (mig. 1009). */
    private const REV_DATE  = "i.effective_tax_date";
    /** Datum nákladu (pozdější z DUZP/vystavení) — jako Náklady.
     *  PERSISTENT gen-col effective_cost_date = GREATEST(COALESCE(tax_date,issue_date),issue_date) (mig. 1010). */
    private const COST_DATE = "pi.effective_cost_date";
    // Veřejné kvůli přehledu firem (PortfolioVolumeCounter), který počítá vydané
    // a přijaté faktury se stejným rozsahem jako CRM.
    public const REV_STATUS  = "('issued', 'sent', 'reminded', 'paid')";
    // tax_document = daňový doklad k přijaté platbě (#89): patří do tržeb; finál
    // k záloze pak nese jen zbytek (záporné odpočtové řádky) → žádné dvojí započtení.
    public const REV_TYPES   = "('invoice', 'credit_note', 'tax_document')";
    public const COST_STATUS = "('received', 'booked', 'paid')";

    /**
     * Datum o `$months` měsíců zpět, BEZ přetečení konce měsíce.
     *
     * `(new DateTimeImmutable())->modify('-1 month')` nad 31. dnem přeteče: 31. 7.
     * mínus měsíc je 31. 6., což se normalizuje na 1. 7. — okno se pak posune
     * o CELÝ měsíc a statistiky za „posledních 12 měsíců" počítaly 29.–31. dne
     * jinak než ve zbytku měsíce. Den se proto ořízne na délku cílového měsíce
     * (31. 7. − 1 měsíc = 30. 6.), jak to odpovídá běžnému chápání „o měsíc zpět".
     */
    private static function monthsBack(\DateTimeImmutable $from, int $months): \DateTimeImmutable
    {
        $anchor = $from->modify('first day of this month')->modify('-' . $months . ' months');
        $day = min((int) $from->format('j'), (int) $anchor->format('t'));
        return $anchor->setDate((int) $anchor->format('Y'), (int) $anchor->format('n'), $day);
    }

    /**
     * Je dodavatel plátce DPH? Určuje net (plátce) vs gross (neplátce) bázi.
     *
     * ZÁMĚRNĚ živý flag (cache „dnes"), ne stav k období: net/gross je prezentační
     * volba KPI napříč obdobími, ne daňová povinnost — DPH povinnosti k období řeší
     * taxDeadlineItems()/nextTaxDeadline()/taxCalendarItems() přes VatStatusService.
     */
    private function isVatPayer(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT is_vat_payer FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Poslední den období výkazu {year, month|quarter} (YYYY-MM-DD) — rozhodné datum
     * plátcovství pro DPH povinnosti (EPIC VH-04).
     *
     * @param array{year:int, month:?int, quarter:?int} $p
     */
    private static function periodEndDate(array $p): string
    {
        $endMonth = $p['month'] ?? ((int) $p['quarter'] * 3);

        return (new \DateTimeImmutable(sprintf('%04d-%02d-01', $p['year'], $endMonth)))
            ->modify('last day of this month')->format('Y-m-d');
    }

    /**
     * Plátcovství kdykoli BĚHEM období výkazu — povinnost podat vzniká i při
     * zrušení registrace uprostřed období (poslední přiznání/KH se pořád podává),
     * proto nestačí stav k poslednímu dni.
     *
     * @param array{year:int, month:?int, quarter:?int} $p
     */
    private static function payerForPeriod(\PDO $pdo, int $supplierId, array $p): bool
    {
        $startMonth = $p['month'] ?? ((int) $p['quarter'] * 3 - 2);
        $start = sprintf('%04d-%02d-01', $p['year'], $startMonth);

        return VatStatusService::payerDuring($pdo, $supplierId, $start, self::periodEndDate($p));
    }

    /** Identifikovaná osoba k poslednímu dni období `$p` (historie stavu DPH, ne živý flag). */
    private static function identifiedForPeriod(\PDO $pdo, int $supplierId, array $p): bool
    {
        return VatStatusService::flagsAt($pdo, $supplierId, self::periodEndDate($p))['is_identified'];
    }

    /**
     * Zálohovou (advance) přijatou fakturu vyřaď z nákladů, pokud není zaplacená
     * NEBO je spárovaná s vyúčtovací fakturou (proti dvojímu započtení) — shodně
     * s PurchaseSummaryAction::advanceCostExclude.
     *
     * ZÁMĚRNĚ OPAČNĚ NEŽ ÚČETNÍ POHLED — nesjednocovat:
     *   - CRM a dashboard jsou INFORMATIVNÍ predikce pro uživatele, takže zaplacená
     *     a dosud nespárovaná záloha do nákladů patří (peníze odešly, vyúčtovací
     *     faktura ještě nedorazila).
     *   - PurchaseInvoiceRepository (měsíční hlavičky seznamu) a ClientRepository jsou
     *     ÚČETNÍ pohled, kde zaplacená záloha náklad nezakládá (sedí na 314) — počítá
     *     se tam naopak nezaplacená jako očekávaný náklad.
     * Táž záloha se proto v CRM a v seznamu chová jinak; je to rozhodnutí, ne chyba
     * (viz private/checks/NALEZY.md, N-019). Hlídá AdvanceCostPredicateParityTest.
     */
    private function advanceCostExclude(): string
    {
        return " AND NOT (COALESCE(pi.document_kind, '') = 'advance'"
             . " AND (pi.status <> 'paid'"
             . ' OR ' . AdvanceSettledSql::purchase('pi') . '))'
             // DDKP (daňový doklad k platbě) není náklad — jen odpočet DPH ze zálohy (343/314);
             // náklad vzniká až u vyúčtovací faktury. Bezpodmínečně ven z nákladů dodavatele.
             . " AND COALESCE(pi.document_kind, '') <> 'tax_document'";
    }

    /** @return array<string,float|int> nulový akumulátor pro merge tržeb a nákladů per měna */
    private function zeroAcc(): array
    {
        return ['rg' => 0.0, 'rn' => 0.0, 'rgc' => 0.0, 'rnc' => 0.0, 'ic' => 0,
                'cg' => 0.0, 'cn' => 0.0, 'cgc' => 0.0, 'cnc' => 0.0, 'pc' => 0];
    }

    /** Sestaví KPI řádek z akumulátoru — vybere net (plátce) / gross (neplátce) do hlavních polí. */
    private function buildKpi(string $currency, array $a, bool $payer, ?string $period): array
    {
        $rev     = $payer ? $a['rn']  : $a['rg'];
        $revCzk  = $payer ? $a['rnc'] : $a['rgc'];
        $cost    = $payer ? $a['cn']  : $a['cg'];
        $costCzk = $payer ? $a['cnc'] : $a['cgc'];
        return [
            'period'          => $period,
            'currency'        => $currency,
            'revenue'         => $rev,
            'revenue_net'     => $a['rn'],
            'costs'           => $cost,
            'costs_net'       => $a['cn'],
            'profit'          => $rev - $cost,
            'revenue_czk'     => $revCzk,
            'revenue_net_czk' => $a['rnc'],
            'costs_czk'       => $costCzk,
            'costs_net_czk'   => $a['cnc'],
            'profit_czk'      => $revCzk - $costCzk,
            'invoice_count'   => $a['ic'],
            'purchase_count'  => $a['pc'],
            'vat_output'      => $a['rg'] - $a['rn'],
            'vat_input'       => $a['cg'] - $a['cn'],
        ];
    }

    /**
     * Živá agregace tržeb + nákladů za půlotevřený interval [$from, $toExcl) per měna.
     * Net pro plátce, gross pro neplátce; stejné predikáty i datová báze jako stránky
     * Tržby (revenue) a Náklady (costs) → čísla sedí mezi sekcemi.
     *
     * $excludeRelated vyřadí doklady se spojenou osobou (příznak `related_party`
     * protistrany) — přehled skupiny bez vnitroskupinových převodů.
     *
     * @return list<array<string,mixed>>
     */
    public function documentRange(int $supplierId, string $from, string $toExclusive, ?string $period = null, bool $excludeRelated = false): array
    {
        $payer = $this->isVatPayer($supplierId);
        $rows = $this->aggregateRange($supplierId, $payer, $from, $toExclusive, $period, $excludeRelated);
        $conversions = [];
        foreach ([
            ['revenue', 'invoices', 'i', self::REV_DATE, ' AND i.status IN ' . self::REV_STATUS . ' AND i.invoice_type IN ' . self::REV_TYPES
                . self::relatedPartyExclude('i', 'client_id', $excludeRelated),
                $payer ? 'i.total_without_vat' : 'i.total_with_vat', ''],
            // Náklad konečné faktury bez odpočtu zálohy z DDKP ({@see PurchaseCostSql}).
            ['costs', 'purchase_invoices', 'pi', self::COST_DATE, ' AND pi.status IN ' . self::COST_STATUS . $this->advanceCostExclude()
                . self::relatedPartyExclude('pi', 'vendor_id', $excludeRelated),
                PurchaseCostSql::cost('pi', $payer), PurchaseCostSql::deductionJoin('pi', $supplierId)],
        ] as [$metric, $table, $alias, $date, $predicate, $amount, $join]) {
            $known = "(cur.code = 'CZK' OR {$alias}.exchange_rate > 0 OR COALESCE({$amount}, 0) = 0)";
            $amountCzk = $table === 'invoices' ? CzkAmountExpr::issuedRevenue($payer, $alias) : CzkAmountExpr::amount($amount, $alias);
            $find = $this->db->pdo()->prepare("SELECT cur.code AS currency,
                SUM(CASE WHEN {$known} THEN COALESCE({$amountCzk}, 0) ELSE 0 END) AS known_amount,
                SUM(CASE WHEN {$known} THEN 1 ELSE 0 END) AS known_count,
                SUM(CASE WHEN {$known} THEN 0 ELSE 1 END) AS missing_count
                FROM {$table} {$alias}{$join} JOIN currencies cur ON cur.id = {$alias}.currency_id
                WHERE {$alias}.supplier_id = ? AND {$date} >= ? AND {$date} < ? {$predicate}
                GROUP BY cur.code");
            $find->execute([$supplierId, $from, $toExclusive]);
            foreach ($find->fetchAll(\PDO::FETCH_ASSOC) as $r) $conversions[$r['currency']][$metric] = $r;
        }
        foreach ($rows as &$row) {
            $missing = 0;
            foreach (['revenue', 'costs'] as $metric) {
                $conversion = $conversions[$row['currency']][$metric] ?? null;
                $row[$metric . '_czk'] = $conversion === null ? 0.0
                    : ((int) $conversion['known_count'] > 0 ? (float) $conversion['known_amount'] : null);
                $missing += (int) ($conversion['missing_count'] ?? 0);
            }
            $row['profit_czk'] = $row['revenue_czk'] !== null && $row['costs_czk'] !== null
                ? $row['revenue_czk'] - $row['costs_czk'] : null;
            $row['conversion_missing'] = $missing;
        }
        unset($row);
        return $rows;
    }

    /**
     * Predikát vyřazující doklady, jejichž protistrana je spojená osoba. Prázdný,
     * když se vyřazovat nemá, takže výchozí dotazy zůstávají beze změny.
     */
    private static function relatedPartyExclude(string $alias, string $column, bool $exclude): string
    {
        if (!$exclude) return '';
        return " AND NOT EXISTS (SELECT 1 FROM clients rp WHERE rp.id = {$alias}.{$column}"
            . " AND rp.supplier_id = {$alias}.supplier_id AND rp.related_party = 1)";
    }

    private function aggregateRange(int $supplierId, bool $payer, string $from, string $toExcl, ?string $period = null, bool $excludeRelated = false): array
    {
        $pdo = $this->db->pdo();
        $acc = [];

        $rev = $pdo->prepare(
            "SELECT cur.code AS currency,
                    SUM(COALESCE(i.total_with_vat, 0))    AS g,
                    SUM(COALESCE(i.total_without_vat, 0)) AS n,
                    SUM(" . CzkAmountExpr::issuedRevenue(false) . ") AS gc,
                    SUM(" . CzkAmountExpr::issuedRevenue(true) . ") AS nc,
                    COUNT(*) AS cnt
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND " . self::REV_DATE . " >= ? AND " . self::REV_DATE . " < ?
                AND i.status IN " . self::REV_STATUS . "
                AND i.invoice_type IN " . self::REV_TYPES . self::relatedPartyExclude('i', 'client_id', $excludeRelated) . "
           GROUP BY cur.code"
        );
        $rev->execute([$supplierId, $from, $toExcl]);
        foreach ($rev->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $c = (string) $r['currency'];
            $acc[$c] = $acc[$c] ?? $this->zeroAcc();
            $acc[$c]['rg'] = (float) $r['g'];  $acc[$c]['rn'] = (float) $r['n'];
            $acc[$c]['rgc'] = (float) $r['gc']; $acc[$c]['rnc'] = (float) $r['nc'];
            $acc[$c]['ic'] = (int) $r['cnt'];
        }

        $cost = $pdo->prepare(
            "SELECT cur.code AS currency,
                    SUM(" . PurchaseCostSql::gross('pi') . ")    AS g,
                    SUM(" . PurchaseCostSql::net('pi') . ") AS n,
                    SUM(" . PurchaseCostSql::gross('pi') . "    * COALESCE(IF(cur.code='CZK',1,pi.exchange_rate),1)) AS gc,
                    SUM(" . PurchaseCostSql::net('pi') . " * COALESCE(IF(cur.code='CZK',1,pi.exchange_rate),1)) AS nc,
                    COUNT(*) AS cnt
               FROM purchase_invoices pi" . PurchaseCostSql::deductionJoin('pi', $supplierId) . "
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ?
                AND " . self::COST_DATE . " >= ? AND " . self::COST_DATE . " < ?
                AND pi.status IN " . self::COST_STATUS . $this->advanceCostExclude()
                    . self::relatedPartyExclude('pi', 'vendor_id', $excludeRelated) . "
           GROUP BY cur.code"
        );
        $cost->execute([$supplierId, $from, $toExcl]);
        foreach ($cost->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $c = (string) $r['currency'];
            $acc[$c] = $acc[$c] ?? $this->zeroAcc();
            $acc[$c]['cg'] = (float) $r['g'];  $acc[$c]['cn'] = (float) $r['n'];
            $acc[$c]['cgc'] = (float) $r['gc']; $acc[$c]['cnc'] = (float) $r['nc'];
            $acc[$c]['pc'] = (int) $r['cnt'];
        }

        ksort($acc);
        $out = [];
        foreach ($acc as $c => $a) {
            $out[] = $this->buildKpi((string) $c, $a, $payer, $period);
        }
        return $out;
    }

    /**
     * SQL predikát pro pohledávkové doklady (co nám klienti dluží), alias `i`.
     * Kromě ostrých faktur a dobropisů zahrnuje i NEZAPLACENÉ NESPÁROVANÉ proformy
     * (proforma bez dceřiného ostrého daňového dokladu) — ty jsou reálný dluh.
     * Spárovaná proforma se vynechá, aby se dluh nepočítal dvakrát (nese ho ostrý doklad).
     * Kombinuj VŽDY se statusem IN ('issued','sent','reminded') — vyřadí zaplacené/storno.
     */
    private function receivableDocTypeSql(): string
    {
        // Zachovej původní množinu (vše kromě proforem) a NAVÍC přidej nespárované
        // proformy (bez dceřiného ostrého daňového dokladu) — ty jsou reálný dluh.
        // Záměrně `!= 'proforma'` (ne IN-list), aby se nezahodily případné jiné typy
        // (cancellation apod.), které sem padaly i dosud. Kombinuj se status filtrem.
        return "(i.invoice_type != 'proforma'"
             . ' OR NOT ' . AdvanceSettledSql::proforma('i') . ')';
    }

    /**
     * Volá sp_recompute_crm_monthly_summary pro daný tenant.
     * Manuálně z admin UI nebo z cron jobu.
     */
    public function recompute(int $supplierId): void
    {
        $this->db->pdo()->prepare('CALL sp_recompute_crm_monthly_summary(?)')->execute([$supplierId]);
    }

    /**
     * Lazy recompute — pokud je crm_monthly_summary starší než $maxAgeSec sekund
     * (nebo prázdná), spustí sp_recompute_crm_monthly_summary.
     * Default 300s = 5 min staleness window.
     */
    public function recomputeIfStale(int $supplierId, int $maxAgeSec = 300): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT MAX(computed_at) FROM crm_monthly_summary WHERE supplier_id = ?"
        );
        $stmt->execute([$supplierId]);
        $lastComputed = $stmt->fetchColumn();
        $needsRecompute = $lastComputed === null || $lastComputed === false
            || (time() - (int) strtotime((string) $lastComputed)) > $maxAgeSec;
        if ($needsRecompute) {
            $this->recompute($supplierId);
            return true;
        }
        return false;
    }

    /** Jeden výřez stejného přehledu; portál i widget používají stejné hranice a agregaci. */
    public function overviewPeriod(int $supplierId, string $period, ?\DateTimeImmutable $now = null): array
    {
        [$from, $to, $label] = self::overviewPeriodRange($period, $now ?? new \DateTimeImmutable('today'));
        return $this->aggregateRange($supplierId, $this->isVatPayer($supplierId), $from, $to, $label);
    }

    /** @return array{string,string,?string} */
    public static function overviewPeriodRange(string $period, \DateTimeImmutable $now): array
    {
        $month = $now->modify('first day of this month');
        $year = (int) $now->format('Y');
        $yearStart = new \DateTimeImmutable(sprintf('%04d-01-01', $year));
        $prevYearStart = new \DateTimeImmutable(sprintf('%04d-01-01', $year - 1));
        [$from, $to, $label] = match ($period) {
            'current_month' => [$month, $month->modify('+1 month'), $month->format('Y-m')],
            'last_month' => [$month->modify('-1 month'), $month, $month->modify('-1 month')->format('Y-m')],
            'ytd' => [$yearStart, $now->modify('+1 day'), null],
            'last_12m' => [$month->modify('-11 months'), $month->modify('+1 month'), null],
            'prev_12m' => [$month->modify('-23 months'), $month->modify('-11 months'), null],
            'prev_year_full' => [$prevYearStart, $yearStart, null],
            'prev_year_ytd' => [$prevYearStart, $now->modify('+1 day')->modify('-1 year'), null],
            default => throw new \InvalidArgumentException('Neplatné období KPI.'),
        };
        return [$from->format('Y-m-d'), $to->format('Y-m-d'), $label];
    }

    /**
     * Overview KPI (per currency):
     *   - current_month / last_month — aktuální a minulý měsíc
     *   - ytd / prev_year_ytd        — od začátku roku + stejné okno loni (fair YoY)
     *   - last_12m / prev_12m        — klouzavých 12 měsíců + předchozích 12 (trailing YoY)
     *   - prev_year_full             — celý předchozí kalendářní rok
     *
     * @return array{
     *   current_month: array<int, array<string,mixed>>,
     *   last_month: array<int, array<string,mixed>>,
     *   ytd: array<int, array<string,mixed>>,
     *   last_12m: array<int, array<string,mixed>>,
     *   prev_12m: array<int, array<string,mixed>>,
     *   prev_year_full: array<int, array<string,mixed>>,
     *   prev_year_ytd: array<int, array<string,mixed>>,
     *   current_month_pipeline: array<int, array<string,mixed>>,
     *   currencies: list<string>
     * }
     */
    public function overview(int $supplierId): array
    {
        $payer = $this->isVatPayer($supplierId);
        $d = static fn (\DateTimeImmutable $x): string => $x->format('Y-m-d');

        $today          = new \DateTimeImmutable('today');
        $firstThisMonth = $today->modify('first day of this month');
        $firstNextMonth = $firstThisMonth->modify('+1 month');
        $yearStart = $today->modify('first day of January');
        $period = function (string $name) use ($supplierId, $payer, $today): array {
            return $this->aggregateRange($supplierId, $payer, ...self::overviewPeriodRange($name, $today));
        };

        return [
            'current_month'  => $period('current_month'),
            'last_month'     => $period('last_month'),
            'ytd'            => $period('ytd'),
            'last_12m'       => $period('last_12m'),
            'prev_12m'       => $period('prev_12m'),
            'prev_year_full' => $period('prev_year_full'),
            'prev_year_ytd'  => $period('prev_year_ytd'),
            'current_month_pipeline' => $this->currentMonthPipeline($supplierId, $payer, $d($firstThisMonth), $d($firstNextMonth)),
            'other_item_result_impact' => (new OtherItemForecastService($this->db))->resultImpact(
                $supplierId, $d($yearStart), $d($yearStart->modify('+1 year'))),
            'currencies'     => $this->listCurrencies($supplierId),
        ];
    }

    /**
     * Dopředné („pipeline") tržby aktuálního měsíce, které JEŠTĚ NEjsou v ostrých tržbách
     * ({@see aggregateRange}) — doplňují dlaždici „Tržby tento měsíc" o očekávané příjmy:
     *   - koncepty:           vydané faktury ve stavu draft (invoice/credit_note/tax_document)
     *   - nespárované proformy: otevřené proformy bez navazujícího ostrého daňového dokladu
     *                           (stejná „unmatched" sémantika jako {@see receivableDocTypeSql})
     *
     * Net pro plátce, gross pro neplátce (shodně s revenue). Per měna + CZK přepočet
     * (revenue_czk pole) pro agregaci „Vše" na klientovi.
     *
     * @return list<array{currency:string, draft_revenue:float, draft_revenue_czk:float,
     *                    draft_count:int, proforma_revenue:float, proforma_revenue_czk:float,
     *                    proforma_count:int}>
     */
    private function currentMonthPipeline(int $supplierId, bool $payer, string $from, string $toExcl): array
    {
        $pdo = $this->db->pdo();
        $zero = static fn (): array => ['dg' => 0.0, 'dn' => 0.0, 'dgc' => 0.0, 'dnc' => 0.0, 'dc' => 0,
                                        'pg' => 0.0, 'pn' => 0.0, 'pgc' => 0.0, 'pnc' => 0.0, 'pc' => 0];
        $acc = [];

        // Koncepty — vydané faktury ve stavu draft (proformy řeší druhý dotaz zvlášť).
        $draft = $pdo->prepare(
            "SELECT cur.code AS currency,
                    SUM(COALESCE(i.total_with_vat,0))    AS g, SUM(COALESCE(i.total_without_vat,0)) AS n,
                    SUM(" . CzkAmountExpr::issuedRevenue(false) . ") AS gc,
                    SUM(" . CzkAmountExpr::issuedRevenue(true) . ") AS nc,
                    COUNT(*) AS cnt
               FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND " . self::REV_DATE . " >= ? AND " . self::REV_DATE . " < ?
                AND i.status = 'draft'
                AND i.invoice_type IN " . self::REV_TYPES . "
           GROUP BY cur.code"
        );
        $draft->execute([$supplierId, $from, $toExcl]);
        foreach ($draft->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $c = (string) $r['currency'];
            $acc[$c] = $acc[$c] ?? $zero();
            $acc[$c]['dg'] = (float) $r['g'];  $acc[$c]['dn'] = (float) $r['n'];
            $acc[$c]['dgc'] = (float) $r['gc']; $acc[$c]['dnc'] = (float) $r['nc'];
            $acc[$c]['dc'] = (int) $r['cnt'];
        }

        // Nespárované proformy — otevřené (issued/sent/reminded) bez dceřiného ostrého dokladu.
        $prof = $pdo->prepare(
            "SELECT cur.code AS currency,
                    SUM(COALESCE(i.total_with_vat,0))    AS g, SUM(COALESCE(i.total_without_vat,0)) AS n,
                    SUM(" . CzkAmountExpr::issuedRevenue(false) . ") AS gc,
                    SUM(" . CzkAmountExpr::issuedRevenue(true) . ") AS nc,
                    COUNT(*) AS cnt
               FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND " . self::REV_DATE . " >= ? AND " . self::REV_DATE . " < ?
                AND i.invoice_type = 'proforma'
                AND i.status IN ('issued', 'sent', 'reminded')
                AND NOT " . AdvanceSettledSql::proforma('i') . "
           GROUP BY cur.code"
        );
        $prof->execute([$supplierId, $from, $toExcl]);
        foreach ($prof->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $c = (string) $r['currency'];
            $acc[$c] = $acc[$c] ?? $zero();
            $acc[$c]['pg'] = (float) $r['g'];  $acc[$c]['pn'] = (float) $r['n'];
            $acc[$c]['pgc'] = (float) $r['gc']; $acc[$c]['pnc'] = (float) $r['nc'];
            $acc[$c]['pc'] = (int) $r['cnt'];
        }

        ksort($acc);
        $out = [];
        foreach ($acc as $c => $a) {
            $out[] = [
                'currency'             => (string) $c,
                'draft_revenue'        => $payer ? $a['dn']  : $a['dg'],
                'draft_revenue_czk'    => $payer ? $a['dnc'] : $a['dgc'],
                'draft_count'          => $a['dc'],
                'proforma_revenue'     => $payer ? $a['pn']  : $a['pg'],
                'proforma_revenue_czk' => $payer ? $a['pnc'] : $a['pgc'],
                'proforma_count'       => $a['pc'],
            ];
        }
        return $out;
    }

    /**
     * Měsíční breakdown za posledních N měsíců (default 12). Per currency.
     *
     * @return list<array{period:string, currency:string, revenue:float, costs:float,
     *                    profit:float, invoice_count:int, purchase_count:int}>
     */
    public function monthlyHistory(int $supplierId, int $monthsBack = 12, ?string $currency = null): array
    {
        $payer = $this->isVatPayer($supplierId);
        $firstThisMonth = (new \DateTimeImmutable('today'))->modify('first day of this month');
        $from   = $firstThisMonth->modify('-' . ($monthsBack - 1) . ' months')->format('Y-m-d');
        $toExcl = $firstThisMonth->modify('+1 month')->format('Y-m-d');
        $pdo = $this->db->pdo();
        $acc = []; // "ym|currency" => zeroAcc

        $rev = $pdo->prepare(
            "SELECT DATE_FORMAT(" . self::REV_DATE . ", '%Y-%m') AS ym, cur.code AS currency,
                    SUM(COALESCE(i.total_with_vat,0)) AS g, SUM(COALESCE(i.total_without_vat,0)) AS n,
                    SUM(" . CzkAmountExpr::issuedRevenue(false) . ") AS gc,
                    SUM(" . CzkAmountExpr::issuedRevenue(true) . ") AS nc,
                    COUNT(*) AS cnt
               FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND " . self::REV_DATE . " >= ? AND " . self::REV_DATE . " < ?
                AND i.status IN " . self::REV_STATUS . " AND i.invoice_type IN " . self::REV_TYPES . "
           GROUP BY ym, cur.code"
        );
        $rev->execute([$supplierId, $from, $toExcl]);
        foreach ($rev->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $k = $r['ym'] . '|' . $r['currency'];
            $acc[$k] = $acc[$k] ?? $this->zeroAcc();
            $acc[$k]['rg'] = (float) $r['g'];  $acc[$k]['rn'] = (float) $r['n'];
            $acc[$k]['rgc'] = (float) $r['gc']; $acc[$k]['rnc'] = (float) $r['nc']; $acc[$k]['ic'] = (int) $r['cnt'];
        }

        $cost = $pdo->prepare(
            "SELECT DATE_FORMAT(" . self::COST_DATE . ", '%Y-%m') AS ym, cur.code AS currency,
                    SUM(" . PurchaseCostSql::gross('pi') . ") AS g, SUM(" . PurchaseCostSql::net('pi') . ") AS n,
                    SUM(" . PurchaseCostSql::gross('pi') . "    * COALESCE(IF(cur.code='CZK',1,pi.exchange_rate),1)) AS gc,
                    SUM(" . PurchaseCostSql::net('pi') . " * COALESCE(IF(cur.code='CZK',1,pi.exchange_rate),1)) AS nc,
                    COUNT(*) AS cnt
               FROM purchase_invoices pi" . PurchaseCostSql::deductionJoin('pi', $supplierId) . " JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ?
                AND " . self::COST_DATE . " >= ? AND " . self::COST_DATE . " < ?
                AND pi.status IN " . self::COST_STATUS . $this->advanceCostExclude() . "
           GROUP BY ym, cur.code"
        );
        $cost->execute([$supplierId, $from, $toExcl]);
        foreach ($cost->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $k = $r['ym'] . '|' . $r['currency'];
            $acc[$k] = $acc[$k] ?? $this->zeroAcc();
            $acc[$k]['cg'] = (float) $r['g'];  $acc[$k]['cn'] = (float) $r['n'];
            $acc[$k]['cgc'] = (float) $r['gc']; $acc[$k]['cnc'] = (float) $r['nc']; $acc[$k]['pc'] = (int) $r['cnt'];
        }

        $rows = [];
        foreach ($acc as $k => $a) {
            [$ym, $cur] = explode('|', (string) $k, 2);
            if ($currency !== null && $cur !== $currency) {
                continue;
            }
            $rows[] = $this->buildKpi($cur, $a, $payer, $ym);
        }
        usort($rows, static fn ($x, $y) => ($x['period'] <=> $y['period']) ?: strcmp($x['currency'], $y['currency']));
        return $rows;
    }

    /**
     * Top klienti by revenue za posledních N měsíců.
     *
     * @return list<array{client_id:int, company_name:string, revenue:float,
     *                    invoice_count:int, currency:string, percent_share:float}>
     */
    public function topClients(int $supplierId, int $monthsBack = 12, int $limit = 10, ?string $currency = null): array
    {
        // CZK přepočet přes i.exchange_rate — multi-currency klienti se neroztrhnou na N řádků
        // a ranking je správný napříč měnami (1000 EUR > 20 000 CZK).
        // Parametr $currency zachován pro BC (ignoruje se — vždy ranking v CZK).
        unset($currency);
        // Net pro plátce (DPH se vrací), gross pro neplátce — shodně s ostatními tržbami.
        $rev = $this->isVatPayer($supplierId) ? 'i.total_without_vat' : 'i.total_with_vat';
        $start = self::monthsBack(new \DateTimeImmutable('today'), $monthsBack)->format('Y-m-01');
        $params = [$supplierId, $start];
        $sql = "
            SELECT i.client_id, c.company_name,
                   SUM(" . CzkAmountExpr::issuedRevenue($rev === 'i.total_without_vat') . ") AS revenue_czk,
                   COUNT(*) AS invoice_count,
                   GROUP_CONCAT(DISTINCT cur.code ORDER BY cur.code SEPARATOR ',') AS currencies,
                   SUM(SUM(" . CzkAmountExpr::issuedRevenue($rev === 'i.total_without_vat') . ")) OVER () AS total_all
              FROM invoices i
              JOIN clients c ON c.id = i.client_id
              JOIN currencies cur ON cur.id = i.currency_id
             WHERE i.supplier_id = ?
               AND i.issue_date >= ?
               AND i.status NOT IN ('draft', 'cancelled')
               AND i.invoice_type NOT IN ('proforma','rent_calendar','advance_calendar')
          GROUP BY i.client_id, c.company_name
          ORDER BY revenue_czk DESC
             LIMIT " . (int) $limit;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(function ($r) {
            $rev = (float) $r['revenue_czk'];
            $total = (float) $r['total_all'];
            return [
                'client_id'     => (int) $r['client_id'],
                'company_name'  => (string) $r['company_name'],
                'revenue'       => $rev,
                'invoice_count' => (int) $r['invoice_count'],
                'currency'      => 'CZK',
                'currencies'    => (string) $r['currencies'],
                'percent_share' => $total > 0 ? round(($rev / $total) * 100, 2) : 0.0,
            ];
        }, $rows);
    }

    /**
     * Yearly aggregation per currency (revenue + costs + profit + counts).
     * Vrací všechny roky, kde tenant měl aspoň jednu řádku v crm_monthly_summary.
     *
     * @return list<array{year:int, currency:string, revenue:float, costs:float, profit:float, invoice_count:int, purchase_count:int}>
     */
    public function yearlyHistory(int $supplierId, ?string $currency = null): array
    {
        $payer = $this->isVatPayer($supplierId);
        $pdo = $this->db->pdo();
        $acc = []; // "year|currency" => zeroAcc

        $rev = $pdo->prepare(
            "SELECT YEAR(" . self::REV_DATE . ") AS yr, cur.code AS currency,
                    SUM(COALESCE(i.total_with_vat,0)) AS g, SUM(COALESCE(i.total_without_vat,0)) AS n,
                    COUNT(*) AS cnt
               FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND i.status IN " . self::REV_STATUS . " AND i.invoice_type IN " . self::REV_TYPES . "
           GROUP BY yr, cur.code"
        );
        $rev->execute([$supplierId]);
        foreach ($rev->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $k = $r['yr'] . '|' . $r['currency'];
            $acc[$k] = $acc[$k] ?? $this->zeroAcc();
            $acc[$k]['rg'] = (float) $r['g']; $acc[$k]['rn'] = (float) $r['n']; $acc[$k]['ic'] = (int) $r['cnt'];
        }

        $cost = $pdo->prepare(
            "SELECT YEAR(" . self::COST_DATE . ") AS yr, cur.code AS currency,
                    SUM(" . PurchaseCostSql::gross('pi') . ") AS g, SUM(" . PurchaseCostSql::net('pi') . ") AS n,
                    COUNT(*) AS cnt
               FROM purchase_invoices pi" . PurchaseCostSql::deductionJoin('pi', $supplierId) . " JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ?
                AND pi.status IN " . self::COST_STATUS . $this->advanceCostExclude() . "
           GROUP BY yr, cur.code"
        );
        $cost->execute([$supplierId]);
        foreach ($cost->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $k = $r['yr'] . '|' . $r['currency'];
            $acc[$k] = $acc[$k] ?? $this->zeroAcc();
            $acc[$k]['cg'] = (float) $r['g']; $acc[$k]['cn'] = (float) $r['n']; $acc[$k]['pc'] = (int) $r['cnt'];
        }

        $rows = [];
        foreach ($acc as $k => $a) {
            [$yr, $cur] = explode('|', (string) $k, 2);
            if ($currency !== null && $cur !== $currency) {
                continue;
            }
            $rv = $payer ? $a['rn'] : $a['rg'];
            $ct = $payer ? $a['cn'] : $a['cg'];
            $rows[] = [
                'year'           => (int) $yr,
                'currency'       => $cur,
                'revenue'        => $rv,
                'costs'          => $ct,
                'profit'         => $rv - $ct,
                'invoice_count'  => $a['ic'],
                'purchase_count' => $a['pc'],
            ];
        }
        usort($rows, static fn ($x, $y) => ($y['year'] <=> $x['year']) ?: strcmp($x['currency'], $y['currency']));
        return $rows;
    }

    /**
     * Top vendors by costs.
     */
    public function topVendors(int $supplierId, int $monthsBack = 12, int $limit = 10, ?string $currency = null): array
    {
        // CZK přepočet přes pi.exchange_rate — multi-currency vendor se neroztrhne.
        // Parametr $currency zachován pro BC (ignoruje se — vždy ranking v CZK).
        unset($currency);
        // Net pro plátce (vstupní DPH je odpočitatelná), gross pro neplátce — jako Náklady.
        $cost = PurchaseCostSql::cost('pi', $this->isVatPayer($supplierId));
        $start = self::monthsBack(new \DateTimeImmutable('today'), $monthsBack)->format('Y-m-01');
        $params = [$supplierId, $start];
        $sql = "
            SELECT pi.vendor_id, c.company_name,
                   SUM(COALESCE($cost, 0) * COALESCE(IF(cur.code = 'CZK', 1, pi.exchange_rate), 1)) AS costs_czk,
                   COUNT(*) AS purchase_count,
                   GROUP_CONCAT(DISTINCT cur.code ORDER BY cur.code SEPARATOR ',') AS currencies,
                   SUM(SUM(COALESCE($cost, 0) * COALESCE(IF(cur.code = 'CZK', 1, pi.exchange_rate), 1))) OVER () AS total_all
              FROM purchase_invoices pi" . PurchaseCostSql::deductionJoin('pi', $supplierId) . "
              JOIN clients c ON c.id = pi.vendor_id
         LEFT JOIN currencies cur ON cur.id = pi.currency_id
             WHERE pi.supplier_id = ?
               AND pi.issue_date >= ?
               AND pi.status NOT IN ('draft', 'cancelled')
               " . $this->advanceCostExclude() . "
          GROUP BY pi.vendor_id, c.company_name
          ORDER BY costs_czk DESC
             LIMIT " . (int) $limit;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(function ($r) {
            $costs = (float) $r['costs_czk'];
            $total = (float) $r['total_all'];
            return [
                'vendor_id'      => (int) $r['vendor_id'],
                'company_name'   => (string) $r['company_name'],
                'costs'          => $costs,
                'purchase_count' => (int) $r['purchase_count'],
                'currency'       => 'CZK',
                'currencies'     => (string) ($r['currencies'] ?? 'CZK'),
                'percent_share'  => $total > 0 ? round(($costs / $total) * 100, 2) : 0.0,
            ];
        }, $rows);
    }

    /**
     * Měny, ve kterých má dodavatel faktury nebo otevřené ostatní položky.
     *
     * @return list<string>
     */
    private function listCurrencies(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT DISTINCT code FROM (
                SELECT cur.code AS code FROM invoices i JOIN currencies cur ON cur.id = i.currency_id
                 WHERE i.supplier_id = ? AND i.status IN " . self::REV_STATUS . " AND i.invoice_type IN " . self::REV_TYPES . "
                UNION
                SELECT cur.code AS code FROM purchase_invoices pi JOIN currencies cur ON cur.id = pi.currency_id
                 WHERE pi.supplier_id = ? AND pi.status IN " . self::COST_STATUS . "
                UNION
                SELECT oi.currency AS code FROM other_items oi
                 WHERE oi.supplier_id = ? AND oi.deleted_at IS NULL
                   AND oi.status IN ('draft', 'confirmed', 'posted')
             ) t ORDER BY code"
        );
        $stmt->execute([$supplierId, $supplierId, $supplierId]);
        return array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'code');
    }

    /**
     * Aging buckets pro nezaplacené vystavené faktury.
     * Klasifikuje po splatnosti: not_due, 0-30, 31-60, 61-90, 90+
     *
     * @return list<array{bucket:string, currency:string, count:int, total:float}>
     */
    public function agingReceivables(int $supplierId, bool $excludeRelated = false): array
    {
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        // Pozastávka je samostatná splátka se svou splatností ({@see RetentionSql::trancheJoin()});
        // bez data splatnosti patří mezi nesplatné.
        $due = RetentionSql::trancheDueDate('i');
        $amt = 'COALESCE(' . RetentionSql::trancheOutstanding('i') . ', 0)';
        $sql = "
            SELECT
                CASE
                    WHEN {$due} IS NULL OR {$due} > ? THEN 'not_due'
                    WHEN DATEDIFF(?, {$due}) <= 30  THEN 'overdue_30'
                    WHEN DATEDIFF(?, {$due}) <= 60  THEN 'overdue_60'
                    WHEN DATEDIFF(?, {$due}) <= 90  THEN 'overdue_90'
                    ELSE 'overdue_90_plus'
                END AS bucket,
                COALESCE(c.code, 'CZK') AS currency,
                COUNT(*) AS cnt,
                SUM({$amt}) AS total
              FROM invoices i" . RetentionSql::trancheJoin('i') . "
         LEFT JOIN currencies c ON c.id = i.currency_id
             WHERE i.supplier_id = ?
               AND i.status IN ('issued', 'sent', 'reminded')
               AND " . $this->receivableDocTypeSql() . "
               AND (i.invoice_type NOT IN ('rent_calendar','advance_calendar') AND (i.invoice_type NOT IN ('invoice','proforma','tax_document') OR i.amount_to_pay - i.paid_total > 0))
               AND " . RetentionSql::trancheOpen('i') . self::relatedPartyExclude('i', 'client_id', $excludeRelated) . "
          GROUP BY bucket, currency
          ORDER BY currency, FIELD(bucket, 'not_due', 'overdue_30', 'overdue_60', 'overdue_90', 'overdue_90_plus')
        ";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$today, $today, $today, $today, $supplierId]);
        return array_map(fn ($r) => [
            'bucket'   => (string) $r['bucket'],
            'currency' => (string) $r['currency'],
            'count'    => (int) $r['cnt'],
            'total'    => (float) $r['total'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Aging buckets pro nezaplacené přijaté faktury (závazky).
     */
    public function agingPayables(int $supplierId, bool $excludeRelated = false): array
    {
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        $sql = "
            SELECT
                CASE
                    WHEN pi.due_date > ? THEN 'not_due'
                    WHEN DATEDIFF(?, pi.due_date) <= 30  THEN 'overdue_30'
                    WHEN DATEDIFF(?, pi.due_date) <= 60  THEN 'overdue_60'
                    WHEN DATEDIFF(?, pi.due_date) <= 90  THEN 'overdue_90'
                    ELSE 'overdue_90_plus'
                END AS bucket,
                COALESCE(c.code, 'CZK') AS currency,
                COUNT(*) AS cnt,
                SUM(GREATEST(" . PayablePredicate::remainingExpression('pi') . ", 0)) AS total
              FROM purchase_invoices pi
         LEFT JOIN currencies c ON c.id = pi.currency_id
             WHERE pi.supplier_id = ?
               AND pi.status IN ('received', 'booked')" . PayablePredicate::excludeAdvanceVatDocument()
                . PayablePredicate::excludeFullySettled() . self::relatedPartyExclude('pi', 'vendor_id', $excludeRelated) . "
          GROUP BY bucket, currency
          ORDER BY currency, FIELD(bucket, 'not_due', 'overdue_30', 'overdue_60', 'overdue_90', 'overdue_90_plus')
        ";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$today, $today, $today, $today, $supplierId]);
        return array_map(fn ($r) => [
            'bucket'   => (string) $r['bucket'],
            'currency' => (string) $r['currency'],
            'count'    => (int) $r['cnt'],
            'total'    => (float) $r['total'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Jednotlivé vydané faktury po splatnosti, které nejsou uhrazené — tytéž predikáty jako
     * {@see agingReceivables()}, jen po dokladech (kontrola úplnosti dokladů v daňové evidenci).
     *
     * @return list<array{doc_id:int,doc_no:string,partner_name:string,issue_date:string,due_date:string,
     *     currency:string,remaining:float,remaining_czk:float}>
     */
    public function overdueReceivableItems(int $supplierId, string $today): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id, COALESCE(i.varsymbol, '') AS doc_no, COALESCE(cl.company_name, '') AS partner_name,
                    i.issue_date, i.due_date, COALESCE(c.code, 'CZK') AS currency,
                    COALESCE(i.amount_to_pay, 0) - COALESCE(i.paid_total, 0) AS remaining,
                    " . CzkAmountExpr::issuedRemaining('i', 'c') . " AS remaining_czk,
                    i.retention_amount
               FROM invoices i
          LEFT JOIN currencies c ON c.id = i.currency_id
          LEFT JOIN clients cl ON cl.id = i.client_id
              WHERE i.supplier_id = ?
                AND i.status IN ('issued', 'sent', 'reminded')
                AND " . $this->receivableDocTypeSql() . "
                AND (i.invoice_type NOT IN ('rent_calendar','advance_calendar') AND (i.invoice_type NOT IN ('invoice','proforma','tax_document') OR i.amount_to_pay - i.paid_total > 0))
                AND i.due_date < ?
                AND " . RetentionSql::overdueGuard('i', '<', '?') . "
           ORDER BY i.due_date, i.id"
        );
        $stmt->execute([$supplierId, $today, $today]);

        return array_map(static fn (array $r): array => [
            'doc_id' => (int) $r['id'],
            'doc_no' => (string) $r['doc_no'],
            'partner_name' => (string) $r['partner_name'],
            'issue_date' => (string) $r['issue_date'],
            'due_date' => (string) $r['due_date'],
            'currency' => (string) $r['currency'],
            'remaining' => round((float) $r['remaining'], 2),
            'remaining_czk' => round((float) $r['remaining_czk'], 2),
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Jednotlivé přijaté faktury po splatnosti bez úhrady — predikáty {@see agingPayables()}.
     *
     * @return list<array{doc_id:int,doc_no:string,partner_name:string,issue_date:string,due_date:string,
     *     currency:string,remaining:float,remaining_czk:float}>
     */
    public function overduePayableItems(int $supplierId, string $today): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id, COALESCE(pi.vendor_invoice_number, '') AS doc_no, COALESCE(v.company_name, '') AS partner_name,
                    pi.issue_date, pi.due_date, COALESCE(c.code, 'CZK') AS currency,
                    GREATEST(" . PayablePredicate::remainingExpression('pi') . ", 0) AS remaining,
                    CASE WHEN COALESCE(c.code, 'CZK') = 'CZK' THEN 1 ELSE COALESCE(pi.exchange_rate, 1) END AS rate
               FROM purchase_invoices pi
          LEFT JOIN currencies c ON c.id = pi.currency_id
          LEFT JOIN clients v ON v.id = pi.vendor_id
              WHERE pi.supplier_id = ?
                AND pi.status IN ('received', 'booked')" . PayablePredicate::excludeAdvanceVatDocument()
                . PayablePredicate::excludeFullySettled() . "
                AND pi.due_date < ?
           ORDER BY pi.due_date, pi.id"
        );
        $stmt->execute([$supplierId, $today]);

        return array_map(static fn (array $r): array => [
            'doc_id' => (int) $r['id'],
            'doc_no' => (string) $r['doc_no'],
            'partner_name' => (string) $r['partner_name'],
            'issue_date' => (string) $r['issue_date'],
            'due_date' => (string) $r['due_date'],
            'currency' => (string) $r['currency'],
            'remaining' => round((float) $r['remaining'], 2),
            'remaining_czk' => round((float) $r['remaining'] * (float) $r['rate'], 2),
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * DSO (Days Sales Outstanding) za posledních N měsíců.
     * Vrátí průměrný počet dní mezi issue_date a paid_at u zaplacených faktur.
     *
     * @return array{avg_days:float, sample_size:int, period_months:int}
     */
    public function daysSalesOutstanding(int $supplierId, int $monthsBack = 12): array
    {
        $start = self::monthsBack(new \DateTimeImmutable('today'), $monthsBack)->format('Y-m-d');
        $stmt = $this->db->pdo()->prepare(
            "SELECT AVG(DATEDIFF(paid_at, issue_date)) AS avg_days, COUNT(*) AS sample
               FROM invoices
              WHERE supplier_id = ?
                AND status = 'paid'
                AND paid_at IS NOT NULL
                AND issue_date >= ?
                AND invoice_type NOT IN ('proforma','rent_calendar','advance_calendar')"
        );
        $stmt->execute([$supplierId, $start]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        return [
            'avg_days'      => round((float) ($row['avg_days'] ?? 0), 1),
            'sample_size'   => (int) ($row['sample'] ?? 0),
            'period_months' => $monthsBack,
        ];
    }

    /**
     * Payment punctuality — % faktur zaplacených včas (před nebo na due_date).
     */
    public function paymentPunctuality(int $supplierId, int $monthsBack = 12): array
    {
        $start = self::monthsBack(new \DateTimeImmutable('today'), $monthsBack)->format('Y-m-d');
        $stmt = $this->db->pdo()->prepare(
            "SELECT
                SUM(CASE WHEN paid_at <= " . RetentionSql::finalDueDate('invoices') . " THEN 1 ELSE 0 END) AS on_time,
                SUM(CASE WHEN paid_at >  " . RetentionSql::finalDueDate('invoices') . " THEN 1 ELSE 0 END) AS late,
                COUNT(*) AS total
             FROM invoices
            WHERE supplier_id = ?
              AND status = 'paid'
              AND paid_at IS NOT NULL
              AND issue_date >= ?
              AND invoice_type NOT IN ('proforma','rent_calendar','advance_calendar')"
        );
        $stmt->execute([$supplierId, $start]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $total = (int) ($row['total'] ?? 0);
        return [
            'on_time'        => (int) ($row['on_time'] ?? 0),
            'late'           => (int) ($row['late'] ?? 0),
            'total'          => $total,
            'on_time_pct'    => $total > 0 ? round((((int) $row['on_time']) / $total) * 100, 1) : 0.0,
            'period_months'  => $monthsBack,
        ];
    }

    /**
     * Concentration risk — % share top klienta v revenue.
     * "Pareto" warning: pokud TOP 1 klient > 40 %, jeden klient > 30 %, …
     */
    public function clientConcentration(int $supplierId, int $monthsBack = 12, ?string $currency = null): array
    {
        $clients = $this->topClients($supplierId, $monthsBack, 50, $currency);
        if (empty($clients)) {
            return ['top1_share' => 0, 'top3_share' => 0, 'top5_share' => 0, 'total_clients' => 0,
                    'pareto_80_count' => 0, 'risk_level' => 'low'];
        }
        // Per currency group — vezmu jen first currency (UI volá per měna)
        $cur = $currency ?? $clients[0]['currency'];
        $filtered = array_values(array_filter($clients, fn ($c) => $c['currency'] === $cur));

        $top1 = $filtered[0]['percent_share'] ?? 0;
        $top3 = array_sum(array_slice(array_column($filtered, 'percent_share'), 0, 3));
        $top5 = array_sum(array_slice(array_column($filtered, 'percent_share'), 0, 5));

        // Pareto — kolik klientů dělá 80%
        $pareto80 = 0;
        $cumul = 0;
        foreach ($filtered as $c) {
            $cumul += $c['percent_share'];
            $pareto80++;
            if ($cumul >= 80) break;
        }

        $riskLevel = $top1 > 40 ? 'high' : ($top1 > 25 ? 'medium' : 'low');

        return [
            'top1_share'      => round($top1, 1),
            'top3_share'      => round($top3, 1),
            'top5_share'      => round($top5, 1),
            'total_clients'   => count($filtered),
            'pareto_80_count' => $pareto80,
            'risk_level'      => $riskLevel,
            'currency'        => $cur,
        ];
    }

    /**
     * Vendor concentration risk — % nákladů z top dodavatele.
     * Analogie clientConcentration(), ale nad přijatými fakturami (závislost na dodavateli).
     *
     * @return array{top1_share: float, top3_share: float, top5_share: float, total_vendors: int,
     *               pareto_80_count: int, risk_level: string, currency: string}
     */
    public function vendorConcentration(int $supplierId, int $monthsBack = 12, ?string $currency = null): array
    {
        $vendors = $this->topVendors($supplierId, $monthsBack, 50, $currency);
        if (empty($vendors)) {
            return ['top1_share' => 0, 'top3_share' => 0, 'top5_share' => 0, 'total_vendors' => 0,
                    'pareto_80_count' => 0, 'risk_level' => 'low', 'currency' => 'CZK'];
        }
        $cur = $vendors[0]['currency'];

        $top1 = $vendors[0]['percent_share'] ?? 0;
        $top3 = array_sum(array_slice(array_column($vendors, 'percent_share'), 0, 3));
        $top5 = array_sum(array_slice(array_column($vendors, 'percent_share'), 0, 5));

        // Pareto — kolik dodavatelů dělá 80 % nákladů
        $pareto80 = 0;
        $cumul = 0;
        foreach ($vendors as $v) {
            $cumul += $v['percent_share'];
            $pareto80++;
            if ($cumul >= 80) break;
        }

        $riskLevel = $top1 > 40 ? 'high' : ($top1 > 25 ? 'medium' : 'low');

        return [
            'top1_share'      => round($top1, 1),
            'top3_share'      => round($top3, 1),
            'top5_share'      => round($top5, 1),
            'total_vendors'   => count($vendors),
            'pareto_80_count' => $pareto80,
            'risk_level'      => $riskLevel,
            'currency'        => $cur,
        ];
    }

    /**
     * DPO (Days Payable Outstanding) za posledních N měsíců.
     * Průměrný počet dní mezi vystavením přijaté faktury a její úhradou dodavateli.
     * Doplněk k DSO — spolu dávají pracovní kapitálový cyklus (DSO − DPO).
     *
     * @return array{avg_days: float, sample_size: int, period_months: int}
     */
    public function daysPayableOutstanding(int $supplierId, int $monthsBack = 12): array
    {
        $start = self::monthsBack(new \DateTimeImmutable('today'), $monthsBack)->format('Y-m-d');
        $stmt = $this->db->pdo()->prepare(
            "SELECT AVG(DATEDIFF(paid_at, issue_date)) AS avg_days, COUNT(*) AS sample
               FROM purchase_invoices
              WHERE supplier_id = ?
                AND status = 'paid'
                AND paid_at IS NOT NULL
                AND issue_date >= ?"
        );
        $stmt->execute([$supplierId, $start]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        return [
            'avg_days'      => round((float) ($row['avg_days'] ?? 0), 1),
            'sample_size'   => (int) ($row['sample'] ?? 0),
            'period_months' => $monthsBack,
        ];
    }

    /**
     * Expense breakdown po kategoriích (vyžaduje expense_categories assignment).
     *
     * @return list<array{category_id:?int, code:?string, label:?string, total:float, count:int, percent:float}>
     */
    public function expenseBreakdown(int $supplierId, int $monthsBack = 12, ?string $currency = null): array
    {
        // CZK přepočet — bez něj sumace EUR+CZK ve stejné kategorii dává nesmysl
        // (100 EUR + 50 000 CZK = 50 100). Parametr $currency BC, vždy CZK.
        unset($currency);
        $cost = PurchaseCostSql::cost('pi', $this->isVatPayer($supplierId));
        $start = self::monthsBack(new \DateTimeImmutable('today'), $monthsBack)->format('Y-m-d');
        $params = [$supplierId, $start];
        $sql = "
            SELECT pi.expense_category_id, ec.code, ec.label,
                   SUM(COALESCE($cost, 0) * COALESCE(IF(cur.code = 'CZK', 1, pi.exchange_rate), 1)) AS total,
                   COUNT(*) AS cnt
              FROM purchase_invoices pi" . PurchaseCostSql::deductionJoin('pi', $supplierId) . "
         LEFT JOIN expense_categories ec ON ec.id = pi.expense_category_id
         LEFT JOIN currencies cur ON cur.id = pi.currency_id
             WHERE pi.supplier_id = ?
               AND pi.issue_date >= ?
               AND pi.status NOT IN ('draft', 'cancelled')
               " . $this->advanceCostExclude() . "
          GROUP BY pi.expense_category_id, ec.code, ec.label
          ORDER BY total DESC
        ";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $sum = array_sum(array_column($rows, 'total'));
        return array_map(fn ($r) => [
            'category_id' => $r['expense_category_id'] !== null ? (int) $r['expense_category_id'] : null,
            'code'        => $r['code'] !== null ? (string) $r['code'] : null,
            'label'       => $r['label'] !== null ? (string) $r['label'] : null,
            'total'       => (float) $r['total'],
            'count'       => (int) $r['cnt'],
            'percent'     => $sum > 0 ? round(((float) $r['total'] / $sum) * 100, 1) : 0.0,
        ], $rows);
    }

    /**
     * Revenue breakdown po kategoriích tržeb (vyžaduje revenue_categories assignment).
     * Symetrie k {@see expenseBreakdown} pro vydané faktury.
     *
     * @return list<array{category_id:?int, code:?string, label:?string, total:float, count:int, percent:float}>
     */
    public function revenueBreakdown(int $supplierId, int $monthsBack = 12, ?string $currency = null): array
    {
        // CZK přepočet — bez něj sumace EUR+CZK ve stejné kategorii dává nesmysl.
        // Parametr $currency BC, vždy CZK (jako expenseBreakdown).
        unset($currency);
        $rev = $this->isVatPayer($supplierId) ? 'i.total_without_vat' : 'i.total_with_vat';
        $start = self::monthsBack(new \DateTimeImmutable('today'), $monthsBack)->format('Y-m-d');
        $params = [$supplierId, $start];
        $sql = "
            SELECT i.revenue_category_id, rc.code, rc.label,
                   SUM(" . CzkAmountExpr::issuedRevenue($rev === 'i.total_without_vat') . ") AS total,
                   COUNT(*) AS cnt
              FROM invoices i
         LEFT JOIN revenue_categories rc ON rc.id = i.revenue_category_id
         LEFT JOIN currencies cur ON cur.id = i.currency_id
             WHERE i.supplier_id = ?
               AND i.issue_date >= ?
               AND i.status NOT IN ('draft', 'cancelled')
               AND i.invoice_type NOT IN ('proforma','rent_calendar','advance_calendar')  -- proformy vynechat (nejsou daňový doklad)
          GROUP BY i.revenue_category_id, rc.code, rc.label
          ORDER BY total DESC
        ";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $sum = array_sum(array_column($rows, 'total'));
        return array_map(fn ($r) => [
            'category_id' => $r['revenue_category_id'] !== null ? (int) $r['revenue_category_id'] : null,
            'code'        => $r['code'] !== null ? (string) $r['code'] : null,
            'label'       => $r['label'] !== null ? (string) $r['label'] : null,
            'total'       => (float) $r['total'],
            'count'       => (int) $r['cnt'],
            'percent'     => $sum > 0 ? round(((float) $r['total'] / $sum) * 100, 1) : 0.0,
        ], $rows);
    }

    /**
     * Customer churn risk — klienti, kteří neměli fakturu 60+ dní. Archivovaní klienti
     * (typicky jednorázoví zákazníci e-shopu, issue #472) se nesledují.
     *
     * @return list<array{client_id:int, company_name:string, last_invoice_date:string,
     *                    days_since:int, total_revenue:float, currency:string}>
     */
    public function churnRisk(int $supplierId, int $thresholdDays = 60, int $limit = 20): array
    {
        // GROUP BY jen po klientovi (ne per currency) — multi-currency klient byl rozdělen
        // do N řádků (jedna měna = jedna pozice v listu, partial revenue). CZK přepočet.
        $rev = $this->isVatPayer($supplierId) ? 'i.total_without_vat' : 'i.total_with_vat';
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        $stmt = $this->db->pdo()->prepare(
            "SELECT c.id AS client_id, c.company_name,
                    MAX(i.issue_date) AS last_invoice_date,
                    DATEDIFF(?, MAX(i.issue_date)) AS days_since,
                    SUM(" . CzkAmountExpr::issuedRevenue($rev === 'i.total_without_vat') . ") AS total_revenue,
                    GROUP_CONCAT(DISTINCT cur.code ORDER BY cur.code SEPARATOR ',') AS currencies
               FROM clients c
               JOIN invoices i ON i.client_id = c.id AND i.status NOT IN ('draft', 'cancelled')
          LEFT JOIN currencies cur ON cur.id = i.currency_id
              WHERE c.supplier_id = ?
                AND i.invoice_type NOT IN ('proforma','rent_calendar','advance_calendar')
                AND c.is_customer = 1
                AND c.archived_at IS NULL
           GROUP BY c.id, c.company_name
             HAVING DATEDIFF(?, MAX(i.issue_date)) > ?
           ORDER BY days_since ASC
              LIMIT " . (int) $limit
        );
        $stmt->execute([$today, $supplierId, $today, $thresholdDays]);
        return array_map(fn ($r) => [
            'client_id'         => (int) $r['client_id'],
            'company_name'      => (string) $r['company_name'],
            'last_invoice_date' => (string) $r['last_invoice_date'],
            'days_since'        => (int) $r['days_since'],
            'total_revenue'     => (float) $r['total_revenue'],
            'currency'          => 'CZK',
            'currencies'        => (string) ($r['currencies'] ?? 'CZK'),
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Klienti 90+ dní bez faktury pro doporučení „Klienti dlouho bez objednávky“ i jeho
     * odklad (snapshot id). Jedna definice pro obě místa; archivovaní klienti se
     * nesledují stejně jako v {@see churnRisk()}.
     *
     * @return list<int>
     */
    private function churnActionClientIds(int $supplierId, string $today): array
    {
        $stmt = $this->db->pdo()->prepare(
            "WITH last_invoice AS (
                SELECT client_id, MAX(issue_date) AS last_date
                  FROM invoices
                 WHERE supplier_id = ?
                   AND status NOT IN ('draft', 'cancelled')
                 GROUP BY client_id
              )
              SELECT li.client_id FROM last_invoice li
              JOIN clients c ON c.id = li.client_id
             WHERE DATEDIFF(?, li.last_date) >= 90
               AND c.archived_at IS NULL"
        );
        $stmt->execute([$supplierId, $today]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Action items widget — daily TODO list pro user.
     *
     * Pokud je předán $userId, aplikuje per-user dismissals (day/week/forever/historical).
     * Pro mode=historical: vrátí item jen pokud existuje NOVÉ id, které není v baseline.
     *
     * @return array{
     *   items: list<array{type:string, severity:string, title:string, hint:string, link:string, count?:int, days?:int}>,
     *   total: int
     * }
     */
    public function actionItems(
        int $supplierId, ?int $userId = null, ?\DateTimeImmutable $now = null,
        bool $canManageBankConnections = false, bool $canRematchBank = false, array $workflowAudience = [],
    ): array
    {
        $items = [
            ...(new \MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowAlerts($this->db))
                ->forCompany($supplierId, $userId ?? 0, $workflowAudience),
            ...$this->bankSyncActionItems($supplierId, $canManageBankConnections),
            ...$this->bankProcessingActionItems($supplierId, $canRematchBank, $now),
        ];
        $pdo = $this->db->pdo();
        $nowDt = $now ?? new \DateTimeImmutable();
        $today = $nowDt->format('Y-m-d');

        // Load dismissals once
        $dismissals = $this->loadDismissals($supplierId, $userId);

        $overdueOperator = $this->overduePolicy->comparisonOperator();

        // 1. Overdue vystavené faktury — pošli upomínku.
        // Stejná pohledávková sémantika jako cílový seznam /invoices?overdue=1
        // (InvoiceRepository): vč. nezaplacených NESPÁROVANÝCH proforem, vyřazení
        // finálních dokladů k zaplacené proformě (amount_to_pay = 0). Drží count = seznam.
        $stmt = $pdo->prepare(
            "SELECT i.id FROM invoices i
              WHERE i.supplier_id = ?
                AND " . \MyInvoice\Support\Sql\ReceivablePredicate::overdueOpen('i', $overdueOperator)
        );
        $stmt->execute([$supplierId]);
        $overdueIds = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $overdueIds = $this->filterByDismissal($overdueIds, $dismissals, 'overdue_invoices');
        $overdueCount = count($overdueIds);
        if ($overdueCount > 0) {
            $items[] = [
                'type'     => 'overdue_invoices',
                'severity' => $overdueCount > 5 ? 'high' : 'medium',
                'title'    => 'Pošli upomínky',
                'hint'     => sprintf('%d %s po splatnosti', $overdueCount,
                    $overdueCount === 1 ? 'faktura' : ($overdueCount < 5 ? 'faktury' : 'faktur')),
                'link'     => '/invoices?overdue=1',
                'count'    => $overdueCount,
            ];
        }

        // 1b. Nespárované příchozí platby z banky — spáruj s vystavenými fakturami.
        // Scope banky řeší BankStatementOwnershipResolver (SEC-01) — starý predikát
        // podle shody account_number pouštěl do dashboardu i cizí transakce.
        // Jen příchozí (amount > 0) za posledních 90 dní, aby se nevynořovaly prastaré
        // poplatky; starší šum lze i tak skrýt přes dismiss „historická". Vlastní převody
        // a mzdy fakturu nečekají, takže je vynechává NonInvoiceBankTransactionScope.
        $stmt = $pdo->prepare(
            "SELECT bt.id FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.match_status = 'unmatched'
                AND " . \MyInvoice\Service\Bank\BankNoticeLifecycle::activeSql('bt') . "
                AND bt.amount > 0
                AND bt.posted_at >= DATE_SUB(?, INTERVAL 90 DAY)
                AND NOT " . \MyInvoice\Service\Bank\NonInvoiceBankTransactionScope::sql((int) $supplierId, 'bt.id') . "
                AND " . \MyInvoice\Repository\BankStatementOwnershipResolver::sql()
        );
        $stmt->execute(array_merge(
            [$today],
            \MyInvoice\Repository\BankStatementOwnershipResolver::params($supplierId),
        ));
        $bankIds = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $bankIds = $this->filterByDismissal($bankIds, $dismissals, 'bank_unmatched');
        $bankCount = count($bankIds);
        if ($bankCount > 0) {
            $items[] = [
                'type'     => 'bank_unmatched',
                'severity' => $bankCount > 5 ? 'high' : 'medium',
                'title'    => 'Spáruj platby z banky',
                'hint'     => sprintf('%d nespárovaných příchozích %s z výpisů', $bankCount,
                    $bankCount === 1 ? 'platba' : ($bankCount < 5 ? 'platby' : 'plateb')),
                'link'     => '/bank',
                'count'    => $bankCount,
            ];
        }

        // 1b. Avíza, která se nepodařilo rozparsovat. Pohyb se do evidence vůbec
        // nedostal, takže nechybí jen v párování — nevidí ho ani kontrola „platba bez
        // dokladu" a v součtu výpisu po něm nezůstane stopa. Dosud se o tom uživatel
        // dozvěděl jen z červeného řádku v seznamu avíz, kam se ale nedívá, dokud něco
        // nehledá. Typická příčina je šablona banky, kterou parser nezná (chybějící
        // variabilní symbol, jiný formát datumu), takže to samo nezmizí.
        // Seznam avíz je záložka jen pro správu bankovních účtů, ostatním by odkaz nic neukázal.
        // Odložení „historická" se váže na konkrétní zprávy (snímek v snapshotCurrentIds),
        // nově propadlé avízo se tak objeví i poté, co uživatel ty starší odklidil.
        $noticeIds = $canManageBankConnections ? $this->filterByDismissal(
            $this->unprocessedBankNoticeIds($supplierId, $today), $dismissals, 'bank_notice_unprocessed',
        ) : [];
        $noticeCount = count($noticeIds);
        if ($noticeCount > 0) {
            $items[] = [
                'type'      => 'bank_notice_unprocessed',
                'severity'  => 'high',
                'title'     => '',
                'title_key' => 'crm.action_items.bank_notice_unprocessed_title',
                'hint'      => '',
                // Hint se v widgetu překládá bez parametrů, počet ukazuje `count`.
                'hint_key'  => 'crm.action_items.bank_notice_unprocessed',
                'link'      => '/bank?tab=email',
                'count'     => $noticeCount,
            ];
        }

        // 2. Recurring s next_run_date v <= 3 dnech (nové faktury k vystavení)
        $stmt = $pdo->prepare(
            "SELECT id FROM recurring_invoice_templates
              WHERE supplier_id = ?
                AND (end_date IS NULL OR end_date >= ?)
                AND next_run_date IS NOT NULL
                AND next_run_date <= DATE_ADD(?, INTERVAL 3 DAY)
                AND next_run_date >= ?"
        );
        $stmt->execute([$supplierId, $today, $today, $today]);
        $recurringIds = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $recurringIds = $this->filterByDismissal($recurringIds, $dismissals, 'recurring_due');
        $recurringCount = count($recurringIds);
        if ($recurringCount > 0) {
            $items[] = [
                'type'     => 'recurring_due',
                'severity' => 'medium',
                'title'    => 'Vystav pravidelné faktury',
                'hint'     => sprintf('%d %s má vystavit v příštích 3 dnech', $recurringCount,
                    $recurringCount === 1 ? 'recurring fakturace' : 'recurring fakturací'),
                'link'     => '/recurring',
                'count'    => $recurringCount,
            ];
        }

        $vatReviewIds = $this->filterByDismissal(
            (new \MyInvoice\Repository\RecurringTemplateRepository($this->db))->vatReviewIds($supplierId),
            $dismissals,
            'recurring_vat_review',
        );
        if ($vatReviewIds !== []) {
            $items[] = [
                'type'      => 'recurring_vat_review',
                'severity'  => 'high',
                'title'     => '',
                'title_key' => 'crm.action_items.recurring_vat_review_title',
                'hint'      => '',
                'hint_key'  => 'crm.action_items.recurring_vat_review',
                'link'      => count($vatReviewIds) === 1 ? '/recurring/' . $vatReviewIds[0] : '/recurring',
                'count'     => count($vatReviewIds),
            ];
        }

        // 3. Přijaté faktury po splatnosti — zaplatit dodavateli
        $stmt = $pdo->prepare(
            "SELECT pi.id FROM purchase_invoices pi
              WHERE pi.supplier_id = ?
                AND pi.status IN ('received', 'booked')" . PayablePredicate::excludeAdvanceVatDocument()
                . PayablePredicate::excludeFullySettled() . "
                AND pi.due_date {$overdueOperator} CURDATE()"
        );
        $stmt->execute([$supplierId]);
        $payablesIds = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $payablesIds = $this->filterByDismissal($payablesIds, $dismissals, 'overdue_payables');
        $payablesCount = count($payablesIds);
        if ($payablesCount > 0) {
            $items[] = [
                'type'     => 'overdue_payables',
                'severity' => $payablesCount > 3 ? 'high' : 'medium',
                'title'    => 'Zaplať dodavatelům',
                'hint'     => sprintf('%d nezaplacených přijatých %s po splatnosti', $payablesCount,
                    $payablesCount === 1 ? 'faktura' : 'faktur'),
                'link'     => '/purchase-invoices?overdue=1',
                'count'    => $payablesCount,
            ];
        }

        // 3b. Koncepty přijatých faktur — naimportované (API/AI/PDF) zůstávají ve stavu
        // draft kvůli upomínkám/kontrole; vyzvi k revizi a zaúčtování.
        // Koncept čekající na schválení manažerem střediska (F6) účetní nevyřizuje —
        // čeká na schvalovatele, takže do „ke kontrole" nepatří.
        $stmt = $pdo->prepare(
            "SELECT id FROM purchase_invoices WHERE supplier_id = ? AND status = 'draft' AND approval_status <> 'pending'"
        );
        $stmt->execute([$supplierId]);
        $purchaseDraftIds = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $purchaseDraftIds = $this->filterByDismissal($purchaseDraftIds, $dismissals, 'purchase_drafts');
        $purchaseDraftCount = count($purchaseDraftIds);
        if ($purchaseDraftCount > 0) {
            $items[] = [
                'type'     => 'purchase_drafts',
                'severity' => 'low',
                'title'    => 'Zkontroluj koncepty přijatých faktur',
                'hint'     => sprintf('%d %s čeká na revizi/zaúčtování', $purchaseDraftCount,
                    $purchaseDraftCount === 1 ? 'koncept' : ($purchaseDraftCount < 5 ? 'koncepty' : 'konceptů')),
                'link'     => '/purchase-invoices?status=draft',
                'count'    => $purchaseDraftCount,
            ];
        }

        // 3c. Schvalování přijatých dokladů manažerem střediska (F6): přihlášenému
        // schvalovateli jeho čekající schválení, účetní zamítnuté koncepty.
        $approvalRepo = new \MyInvoice\Repository\PurchaseInvoiceApprovalRepository($this->db);
        if ($userId !== null && $userId > 0) {
            $approvalIds = $this->filterByDismissal(
                $approvalRepo->pendingIdsForApprover($supplierId, $userId), $dismissals, 'purchase_approvals_pending');
            if ($approvalIds !== []) {
                $n = count($approvalIds);
                $items[] = [
                    'type'     => 'purchase_approvals_pending',
                    'severity' => $n > 5 ? 'high' : 'medium',
                    'title'    => 'Doklady ke schválení: ' . $n,
                    'hint'     => sprintf('%d %s čeká na vaše schválení', $n,
                        $n === 1 ? 'doklad' : ($n < 5 ? 'doklady' : 'dokladů')),
                    'link'     => '/purchase-approvals',
                    'count'    => $n,
                ];
            }
        }
        $rejectedIds = $this->filterByDismissal($approvalRepo->rejectedInvoiceIds($supplierId), $dismissals, 'purchase_approvals_rejected');
        if ($rejectedIds !== []) {
            $n = count($rejectedIds);
            $items[] = [
                'type'     => 'purchase_approvals_rejected',
                'severity' => 'medium',
                'title'    => 'Zamítnuté doklady: ' . $n,
                'hint'     => sprintf('%d %s zamítl schvalovatel. Upravte a pošlete znovu, nebo stornujte', $n,
                    $n === 1 ? 'doklad' : ($n < 5 ? 'doklady' : 'dokladů')),
                'link'     => '/purchase-invoices?approval_status=rejected',
                'count'    => $n,
            ];
        }

        // 3b'. Uhrazené zálohy čekající na doklad — JEN v ručním režimu (issue #39,
        // migrace 1566). V ostatních režimech koncept vzniká sám a v seznamu dokladů
        // je vidět, takže by tahle položka jen duplikovala to, co už uživatel má.
        //
        // Tohle NENÍ kosmetika: § 28 ZDPH dává na vystavení daňového dokladu k přijaté
        // platbě 15 dnů ode dne přijetí úplaty. Bez konceptu v seznamu nemá ruční režim
        // nic, co by na běžící lhůtu upozornilo — platba by zapadla do výpisu a lhůta
        // by uplynula potichu. Proto je severity odstupňovaná podle STÁŘÍ nejstarší
        // nevyřízené platby, ne podle počtu: jedna zapomenutá dva týdny je horší než
        // pět včerejších. Platba, ze které daň přiznal původní program (úhrada minulého roku z POHODY, platby
        // převzaté z Money S3), doklad nečeká ({@see TakenOverPayment::isTaxDeclaredByOrigin()}).
        //
        // V automatických režimech doklad vzniká sám, kromě zálohy převzaté bez sazeb DPH,
        // jejíž DDKP sazbu plnění neurčují ({@see ProformaVatRates}): automatika ji odmítne
        // a úkol je jediné místo, kde je to vidět.
        $awaiting = $this->proformasAwaitingDocument($supplierId);
        $awaitingIds = $this->filterByDismissal(array_keys($awaiting), $dismissals, 'proforma_awaiting_document');
        $awaitingCount = count($awaitingIds);
        if ($awaitingCount > 0) {
            $oldestDays = 0;
            foreach ($awaitingIds as $id) {
                $paidOn = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $awaiting[$id]);
                if ($paidOn !== false) {
                    $oldestDays = max($oldestDays, (int) $paidOn->diff($nowDt)->days);
                }
            }
            $items[] = [
                'type'     => 'proforma_awaiting_document',
                // 15 dnů je zákonná lhůta; nad 10 dnů je nejvyšší čas, po lhůtě je zle.
                'severity' => $oldestDays > 15 ? 'high' : ($oldestDays > 10 ? 'medium' : 'low'),
                'title'    => 'Vystav doklad k přijaté záloze',
                'hint'     => sprintf(
                    '%d %s bez dokladu%s',
                    $awaitingCount,
                    $awaitingCount === 1 ? 'uhrazená záloha' : ($awaitingCount < 5 ? 'uhrazené zálohy' : 'uhrazených záloh'),
                    $oldestDays > 0 ? sprintf(', nejstarší %d dnů (lhůta 15)', $oldestDays) : '',
                ),
                'link'     => '/invoices?type=proforma&paid=1',
                'count'    => $awaitingCount,
            ];
        }

        // 3c. Zbývá zaúčtovat — vystavené (FV) + přijaté (PF) doklady bez zaúčtování
        // (booked_at IS NULL), plus fronta návrhů zaúčtování z banky. JEN pro firmy
        // v podvojném účetnictví (accounting_mode='double_entry') — v daňové evidenci
        // je booked_at vždy NULL a „zaúčtování do deníku" nedává smysl.
        //
        // WHERE predikát `booked_at IS NULL` je shodný s filtrem `booked=0` v seznamech
        // (ListInvoicesAction / ListPurchaseInvoicesAction, Epic 0.9) — prokliky vedou
        // rovnou na ?booked=0. Navíc scope na finalizované bookovatelné doklady:
        // vynechání draft/cancelled (koncept se řeší purchase_drafts / se ještě vystaví)
        // a proforem (zálohovka není daňový doklad, do deníku se neúčtuje → booked_at
        // by u ní zůstal NULL napořád a kartu by falešně nafukoval). Proto se count může
        // mírně lišit od syrového ?booked=0 listu (ten typové/stavové guardy nemá).
        //
        // Banka: bankovní transakce NEMAJÍ vlastní booked_at, takže ekvivalent
        // `booked_at IS NULL` je „neexistuje živý journal_entry (source_type='bank')" —
        // přesně to počítá BankPostingSuggestionRepository::unpostedCount(), na jehož
        // seznam proklik vede a který plní i badge tabu „K zaúčtování".
        $modeStmt = $pdo->prepare('SELECT accounting_mode, taxpayer_type FROM supplier WHERE id = ?');
        $modeStmt->execute([$supplierId]);
        $supplierModeRow = $modeStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $isDoubleEntry = (string) ($supplierModeRow['accounting_mode'] ?? '') === 'double_entry'
            && $this->keepsJournal();
        $taxpayerType = (string) ($supplierModeRow['taxpayer_type'] ?? '');
        if ($isDoubleEntry && !$this->isFullyDismissed($dismissals, 'unbooked_documents')) {
            // Rozsah i prokliky drží UnbookedDocumentsCounter — jeden zdroj pro tuhle kartu
            // i pro přehled firem (/portfolio). Dva opisy téhož součtu se rozešly s cílem
            // prokliku: přehled hlásil 7 a vedl na `/invoices?booked=0`, kde bylo 0 faktur,
            // protože všech 7 položek byly bankovní pohyby.
            $breakdown = (new UnbookedDocumentsCounter($this->db))->breakdown($supplierId);
            $unbookedTotal = UnbookedDocumentsCounter::totalOf($breakdown);
            if ($unbookedTotal > 0) {
                $partLabels = ['invoices' => 'vydaných', 'purchase_invoices' => 'přijatých', 'bank' => 'z banky'];
                $parts = [];
                foreach ($breakdown as $b) {
                    $parts[] = sprintf('%d %s', $b['count'], $partLabels[$b['key']]);
                }
                $items[] = [
                    'type'      => 'unbooked_documents',
                    'severity'  => $unbookedTotal > 10 ? 'medium' : 'low',
                    'title'     => 'Zaúčtuj doklady',
                    'hint'      => implode(' + ', $parts) . ' k zaúčtování',
                    'link'      => $breakdown[0]['link'],
                    'count'     => $unbookedTotal,
                    'breakdown' => $breakdown,
                ];
            }
        }

        // 3d. Integrita deníku (A6) — poslední výsledek nočního integrity jobu
        // (cron-journal-integrity-check → journal_integrity_findings). JEN podvojné
        // účetnictví. Nepočítá se nic naživo; čte se poslední uložený běh, ať plný
        // sweep deníku nezdržuje dashboard request. Vysoká závažnost — díra v
        // konzistenci doklad ↔ deník je účetně vážná (sirotčí zápis, Σ MD ≠ Σ D,
        // booked_at bez zápisu a naopak, doklad ≠ zápis částkou). Proklik do deníku.
        if ($isDoubleEntry && $this->journalIntegrity !== null && !$this->isFullyDismissed($dismissals, 'journal_integrity')) {
            try {
                // Přes službu, ne vlastním SQL: latestFindings() filtruje na MAX(checked_at),
                // takže se do karty nepřimíchají osiřelé počty z DŘÍVĚJŠÍHO běhu (typ, který
                // cron už neprodukuje, nebo částečný/zkolabovaný běh). Vlastní dotaz tady
                // tenhle guard neměl a byl to druhý, rozcházející se opis téhož čtení.
                $intRows = $this->journalIntegrity->latestFindings($supplierId);
                $integrityTotal = 0;
                $intBreakdown = [];
                $singleLink = null;
                foreach ($intRows as $row) {
                    $cnt = (int) $row['finding_count'];
                    if ($cnt <= 0) {
                        continue;
                    }
                    $integrityTotal += $cnt;
                    $link = $this->journalIntegrityLink($cnt, $row['detail'], (string) $row['finding_type']);
                    // Odkaz posledního NENULOVÉHO typu. Když je nenulový právě jeden
                    // (běžný případ), použije ho i hlavní odkaz karty.
                    $singleLink = $link;
                    $intBreakdown[] = [
                        'key'   => (string) $row['finding_type'],
                        'count' => $cnt,
                        'link'  => $link,
                    ];
                }
                if ($integrityTotal > 0) {
                    $items[] = [
                        'type'      => 'journal_integrity',
                        'severity'  => 'high',
                        'title'     => 'Zkontroluj integritu deníku',
                        'hint'      => sprintf('%d %s konzistence doklad ↔ deník', $integrityTotal,
                            $integrityTotal === 1 ? 'nález' : ($integrityTotal < 5 ? 'nálezy' : 'nálezů')),
                        // Hlavní odkaz karty vede tam, kde nález uvidíš: u jediného
                        // nenulového typu na jeho deep-link (jeden zápis), resp. na
                        // filtr deníku (víc nálezů). Podmínka SMÍ koukat jen na
                        // $intBreakdown, ne na $intRows — ty nesou VŠECHNY typy
                        // posledního běhu včetně nulových (jeden řádek per typ), takže
                        // count($intRows) === 1 nebylo nikdy splněno a karta mířila na
                        // nefiltrovaný deník i u jediného nálezu.
                        'link'      => (count($intBreakdown) === 1 && $singleLink !== null)
                            ? $singleLink
                            : '/accounting/journal',
                        'count'     => $integrityTotal,
                        'breakdown' => $intBreakdown,
                    ];
                }
            } catch (\Throwable $e) {
                // journal_integrity_findings ještě neexistuje (migrace 1034 nedoběhla)
                // nebo jiná chyba — dashboard nesmí spadnout kvůli diagnostické kartě.
            }
        }

        // 3e. Účetní období — bez něj se nedá zaúčtovat NIC, a doteď se to poznalo až
        // ve chvíli, kdy někdo klikl na „Zaúčtovat" a dostal hlášku odkazující na sekci
        // menu, která neexistuje. Tři různé stavy, tři různé nápravy — rozlišuje je
        // {@see AccountingPeriodHealthService}:
        //   - `no_periods`        … firma neprošla setupem → pošli ji do PRŮVODCŮ
        //                           (aktivace účetnictví, případně zaúčtování banky),
        //                           ne na prázdný seznam období, kde by musela sama
        //                           uhodnout hranice prvního roku,
        //   - `current_missing`   … zapomenutý přelom roku → jedno kliknutí na Uzávěrku
        //                           (období navíc vznikne samo při prvním zaúčtování,
        //                           viz AccountingPeriodProvisioner),
        //   - `documents_outside` … doklady mimo založená období → zkontrolovat data
        //                           dokladů a rozsah účetnictví.
        // Vysoká závažnost u prvních dvou je záměr: není to fronta práce, je to
        // zablokované účtování.
        if ($isDoubleEntry && !$this->isFullyDismissed($dismissals, 'accounting_period_missing', historicalAsForever: false)) {
            $health = (new AccountingPeriodHealthService($this->db))->diagnose($supplierId, $today);
            $occurrence = self::accountingPeriodOccurrence($health);
            if ($occurrence !== null && $this->filterByDismissal([$occurrence], $dismissals, 'accounting_period_missing') !== []) {
                $breakdown = [];
                if ($health['state'] === 'no_periods') {
                    $title = 'Založ účetní období';
                    $hint = 'Bez otevřeného účetního období nejde zaúčtovat žádný doklad — spusť průvodce aktivací účetnictví.';
                    $link = '/admin/accounting-activation';
                    $breakdown[] = ['key' => 'accounting_activation', 'link' => '/admin/accounting-activation'];
                    if ($health['has_bank_data']) {
                        // Druhý průvodce se nabízí jen firmě, která nějaké bankovní
                        // pohyby má — odkaz na prázdnou frontu je horší než žádný.
                        $breakdown[] = ['key' => 'bank_posting_wizard', 'link' => '/automation?wizard=1'];
                    }
                    $breakdown[] = ['key' => 'accounting_periods', 'link' => '/accounting/periods'];
                } elseif ($health['state'] === 'current_missing') {
                    $title = 'Otevři účetní období pro letošek';
                    $hint = sprintf(
                        'Poslední období končí %s a dnešek (%s) do žádného nespadá — otevři navazující rok.',
                        (string) $health['latest_ends_on'],
                        $today,
                    );
                    $link = '/accounting/periods';
                } else {
                    $title = 'Doklady mimo účetní období';
                    $hint = sprintf(
                        '%d %s k zaúčtování má datum mimo založená období (%s–%s). Zkontroluj data dokladů a rozsah účetnictví.',
                        $health['outside_count'],
                        $health['outside_count'] === 1 ? 'doklad' : ($health['outside_count'] < 5 ? 'doklady' : 'dokladů'),
                        (string) $health['outside_min_date'],
                        (string) $health['outside_max_date'],
                    );
                    $link = '/accounting/periods';
                    $breakdown[] = ['key' => 'accounting_activation', 'link' => '/admin/accounting-activation'];
                }
                $items[] = array_filter([
                    'type'      => 'accounting_period_missing',
                    'severity'  => $health['severity'],
                    'title'     => $title,
                    'hint'      => $hint,
                    'link'      => $link,
                    'count'     => $health['outside_count'] > 0 ? $health['outside_count'] : null,
                    'breakdown' => $breakdown === [] ? null : $breakdown,
                ], static fn (mixed $v): bool => $v !== null);
            }
        }

        // 4. Reports deadlines — DPH přiznání + Kontrolní hlášení se podávají 25. dne
        // po skončení zdaňovacího období. Respektuje periodicitu dodavatele
        // (supplier.vat_period + taxpayer_type) — viz taxDeadlineItems().
        // (date-based, historical mode chová se jako forever na aktuální období)
        foreach ($this->taxDeadlineItems($supplierId, $nowDt) as $taxItem) {
            if (!$this->isFullyDismissed($dismissals, (string) $taxItem['type'])) {
                $items[] = $taxItem;
            }
        }
        if (!$this->isFullyDismissed($dismissals, 'vat_payment', historicalAsForever: false)) {
            $payments = $this->vatPaymentItemsBySubmission($supplierId, $nowDt);
            foreach ($this->filterByDismissal(array_keys($payments), $dismissals, 'vat_payment') as $id) {
                $items[] = $payments[$id];
            }
        }

        // 4b. Souhrnné hlášení (SH) — také se podává 25. následujícího měsíce, ale JEN
        // pokud za uplynulý měsíc existují EU B2B plnění (dodání zboží/služeb do JČS
        // plátci s DIČ, kódy 20/22/31 nebo reverse charge na EU odběratele). Bez nich
        // se SH nepodává — proto se akce zobrazí jen když je co reportovat.
        // Pozn.: kontrolujeme měsíční periodu; čtvrtletní filtry (jen služby) mohou být
        // mírně přepomenuty, lze skrýt přes dismiss.
        if (!$this->isFullyDismissed($dismissals, 'shv_deadline')) {
            $now = new \DateTimeImmutable($today);
            $deadlineDate = CzechWorkingDays::deadline((int) $now->format('Y'), (int) $now->format('n'));
            $daysToDeadline = self::daysUntil($now, $deadlineDate);
            if ($daysToDeadline >= -3 && $daysToDeadline <= 7) {
                if ($this->hasEuSuppliesForMonthBefore($supplierId, $now)) {
                    $items[] = [
                        'type'     => 'shv_deadline',
                        'severity' => $daysToDeadline < 0 ? 'high' : ($daysToDeadline <= 2 ? 'high' : 'medium'),
                        'title'    => 'Souhrnné hlášení za uplynulý měsíc',
                        'hint'     => $daysToDeadline < 0
                            ? sprintf('Termín byl %d dní zpět — podej co nejdříve!', abs($daysToDeadline))
                            : sprintf('Máš EU plnění — termín podání za %d %s (do %s)', $daysToDeadline,
                                $daysToDeadline === 1 ? 'den' : ($daysToDeadline < 5 ? 'dny' : 'dní'),
                                $deadlineDate),
                        'link'     => TaxReportLink::forPeriod('/reports/shv', $this->periodForMonthlyDeadline($deadlineDate)),
                        'days'     => $daysToDeadline,
                    ];
                }
            }
        }

        // 4b2. EET OFF: přihlášení k přirážce místo evidence tržeb se podává do 10. dne
        // roku a pozdní oznámení je neúčinné. Vedení EET je volba firmy, proto jde
        // upozornění trvale skrýt (Netýká se mě).
        if (!$this->isFullyDismissed($dismissals, 'eet_off_deadline')) {
            $eetOff = $this->eetOffDeadlineItem($supplierId, $nowDt);
            if ($eetOff !== null) {
                $items[] = $eetOff;
            }
        }

        // 4b3. Pokladní certifikát EET: bez platného certifikátu se evidence tržeb zastaví.
        if (!$this->isFullyDismissed($dismissals, 'eet_certificate_expiry', historicalAsForever: false)) {
            $eetCertificate = $this->eetCertificateExpiryItem($supplierId, $nowDt);
            if ($eetCertificate !== null) {
                $items[] = $eetCertificate;
            }
        }

        // 4b4. Asistent nastavení účetnictví připravil bezpečné návrhy pravidel
        // (noční analýza nebo ruční běh), o kterých ještě nikdo nerozhodl.
        if ($isDoubleEntry && !$this->isFullyDismissed($dismissals, 'accounting_setup_proposals', historicalAsForever: false)) {
            $setupProposals = $this->accountingSetupProposalsItem($supplierId);
            if ($setupProposals !== null) {
                $items[] = $setupProposals;
            }
        }

        // 4c. Doplatek DPPO se tady ZÁMĚRNĚ NEPOČÍTÁ — má vlastní endpoint,
        //     viz taxBalanceDueItem(). Je to živá projekce závěrkových operací přes
        //     celý rok a naměřeno dělala 444 z 473 ms celého feedu, tedy 94 %.
        //     Dashboard by na jednu dlaždici čekal půl vteřiny, i když zbytek je hotový
        //     za desítky milisekund. Frontend si ji dotahuje zvlášť a doplní do seznamu.

        // 4d. Nezaplacené (nadcházející/po splatnosti) zálohy na daň §38a — z fronty
        // předpisů (tax_advance_schedules, E9); po #46 má předpis stav zaplaceno
        // (paid_amount/status) + auto-párování dle účtu FÚ, takže `status='planned'`
        // spolehlivě znamená nezaplaceno. Okno 60 dní dopředu (shodné s Daňovým
        // kalendářem) + libovolně staré nezaplacené (už po splatnosti).
        if ($isDoubleEntry && $taxpayerType === 'po' && !$this->isFullyDismissed($dismissals, 'tax_advance_due')) {
            $advStmt = $pdo->prepare(
                "SELECT due_date, amount FROM tax_advance_schedules
                  WHERE supplier_id = ? AND taxpayer_type = 'po' AND advance_kind = 'tax' AND status = 'planned'
                    AND due_date <= DATE_ADD(?, INTERVAL 14 DAY)
                  ORDER BY due_date"
            );
            $advStmt->execute([$supplierId, $today]);
            $advRows = $advStmt->fetchAll(\PDO::FETCH_ASSOC);
            if ($advRows !== []) {
                $advTotal = 0.0;
                $hasOverdue = false;
                foreach ($advRows as $advRow) {
                    $advTotal += round((float) $advRow['amount'], 2);
                    if ((string) $advRow['due_date'] < $today) {
                        $hasOverdue = true;
                    }
                }
                $nearestDue = (string) $advRows[0]['due_date'];
                $nearestDays = self::daysUntil($nowDt, $nearestDue);
                $advCount = count($advRows);
                $items[] = [
                    'type'     => 'tax_advance_due',
                    'severity' => $hasOverdue || $nearestDays <= 7 ? 'high' : 'medium',
                    'title'    => 'Zaplať zálohu na daň (§38a)',
                    'hint'     => $hasOverdue
                        ? sprintf('%d %s v celkové výši %s Kč — nejbližší splatnost %s (po splatnosti)', $advCount,
                            $advCount === 1 ? 'záloha' : ($advCount < 5 ? 'zálohy' : 'záloh'),
                            number_format($advTotal, 0, ',', ' '), $nearestDue)
                        : sprintf('%d %s v celkové výši %s Kč — nejbližší splatnost %s', $advCount,
                            $advCount === 1 ? 'záloha' : ($advCount < 5 ? 'zálohy' : 'záloh'),
                            number_format($advTotal, 0, ',', ' '), $nearestDue),
                    'link'     => '/reports/income-tax',
                    'count'    => $advCount,
                ];
            }
        }

        // 5. Klienti dlouho bez objednávky (90+ dní)
        $churnIds = $this->churnActionClientIds($supplierId, $today);
        $churnIds = $this->filterByDismissal($churnIds, $dismissals, 'churn_risk');
        $churnCount = count($churnIds);
        if ($churnCount > 0) {
            $items[] = [
                'type'     => 'churn_risk',
                'severity' => 'low',
                'title'    => 'Kontaktuj neaktivní klienty',
                'hint'     => sprintf('%d %s 90+ dní bez objednávky', $churnCount,
                    $churnCount === 1 ? 'klient je' : 'klientů je'),
                'link'     => '/crm#churn-risk',
                'count'    => $churnCount,
            ];
        }

        // 6. Licence — konec trialu, překročený rozsah, vypršení. Banner v layoutu je
        // pasivní (uživatel ho přeskočí očima), tohle je položka v seznamu úkolů, kterou
        // musí odbavit nebo vědomě skrýt. Blížící se konec trialu je jediná varianta
        // s termínem; ostatní stavy už dopad MAJÍ, proto bez odpočtu.
        if ($licenseItem = $this->licenseItem($dismissals, $nowDt)) {
            $items[] = $licenseItem;
        }

        // Připravené měsíční hlášení, které nikdo neodeslal.
        //
        // Odeslání zůstává ručním potvrzením záměrně: je to právní úkon
        // přičitatelný zaměstnavateli a poslední okamžik, kdy si člověk může
        // všimnout, že je něco špatně. Zapomenout na něj ale znamená propásnout
        // zákonnou lhůtu (20. den následujícího měsíce), takže dokud podání
        // není odeslané, patří mezi úkoly.
        //
        // Jen `vrep_apep`: podání na portál zdravotní pojišťovny aplikace
        // odeslat neumí — žádná ze sedmi nemá zveřejněné strojové rozhraní —
        // a vyzývat k úkonu, který se odsud udělat nedá, je horší než mlčet.
        // Jen `production`: testovací podání nikdo podávat nemusí.
        $unsentIds = $this->filterByDismissal($this->unsentJmhzIds($supplierId), $dismissals, 'jmhz_unsent');
        if ($unsentIds !== []) {
            $items[] = [
                'type'     => 'jmhz_unsent',
                'severity' => 'high',
                'title'    => 'Odešli měsíční hlášení',
                'hint'     => sprintf(
                    '%d připraveno k odeslání na ČSSZ',
                    count($unsentIds),
                ),
                'link'     => '/payroll/submissions',
                'count'    => count($unsentIds),
            ];
        }

        return [
            'items' => $items,
            'total' => count($items),
            'dismissed_count' => count($dismissals),
            // Klientské položky (např. instalace na plochu) server nevytváří, jejich odložení
            // si ale drží tady; klient podle tohoto seznamu pozná, že je nemá nabízet.
            'dismissed_types' => array_keys($dismissals),
        ];
    }

    public function bankSyncActionItems(int $supplierId, bool $canManageBankConnections): array
    {
        if (!$canManageBankConnections) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT bc.id, bc.currency_id, bc.last_sync_error_code, c.label, c.code
               FROM bank_connections bc
               JOIN currencies c ON c.id = bc.currency_id AND c.supplier_id = bc.supplier_id
              WHERE bc.supplier_id = ? AND bc.enabled = 1 AND bc.token_ciphertext IS NOT NULL
                AND c.is_active = 1 AND bc.last_sync_status = 'error'
           ORDER BY bc.id"
        );
        $stmt->execute([$supplierId]);
        $items = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'type' => 'bank_sync_error_' . (int) $row['id'],
                'severity' => 'high',
                'title' => trim((string) $row['label']) . ' (' . $row['code'] . ')',
                'title_key' => 'crm.action_items.bank_sync_title',
                'hint' => '',
                'hint_key' => $row['last_sync_error_code'] === 'statement_reconciliation_required'
                    ? 'crm.action_items.bank_sync_reconciliation' : 'crm.action_items.bank_sync_failed',
                'link' => '/bank?tab=accounts&currency_id=' . (int) $row['currency_id'],
                'count' => 1,
                'dismissible' => false,
            ];
        }
        return $items;
    }

    /**
     * Výpisy, jejichž pohyby import uložil, ale nezpracoval (párování, zaúčtování).
     * Opakované nahrání souboru je nezpracuje, pomůže jen „Znovu spárovat" u výpisu.
     *
     * @return list<array<string,mixed>>
     */
    public function bankProcessingActionItems(int $supplierId, bool $canRematchBank, ?\DateTimeImmutable $now = null): array
    {
        if (!$canRematchBank) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT bs.id, bs.file_name, bs.statement_date
               FROM bank_statements bs
              WHERE ' . \MyInvoice\Repository\BankStatementOwnershipResolver::sql() . '
                AND ' . \MyInvoice\Service\Bank\BankApiMonthlyStatements::visibleSql() . '
                AND ' . \MyInvoice\Service\Bank\StatementTransactionScope::existsSql('bs.id', 'bt',
                    \MyInvoice\Service\Bank\StatementProcessingState::failedSql('bt', $now)) . '
           ORDER BY bs.statement_date DESC, bs.id DESC
              LIMIT 5'
        );
        $stmt->execute(\MyInvoice\Repository\BankStatementOwnershipResolver::params($supplierId));
        $items = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'type' => 'bank_statement_processing_' . (int) $row['id'],
                'severity' => 'high',
                'title' => trim((string) $row['file_name']) !== '' ? (string) $row['file_name'] : (string) $row['statement_date'],
                'title_key' => 'crm.action_items.bank_processing_title',
                'hint' => '',
                'hint_key' => 'crm.action_items.bank_processing_failed',
                'link' => '/bank/' . (int) $row['id'],
                'count' => 1,
                'dismissible' => false,
            ];
        }
        return $items;
    }

    /** @return array<int, ?string> Datum nejstarší úplaty pro každou zálohu čekající na doklad. */
    private function proformasAwaitingDocument(int $supplierId): array
    {
        $pdo = $this->db->pdo();
        $manualMode = ProformaPaymentDocuments::modeForSupplier($pdo, $supplierId) === ProformaPaymentDocuments::MODE_MANUAL;
        if (!$manualMode) {
            $stmt = $pdo->prepare("SELECT 1 FROM money_s3_import_map WHERE supplier_id = ? AND kind = 'invoice' LIMIT 1");
            $stmt->execute([$supplierId]);
            if ($stmt->fetchColumn() === false) {
                return [];
            }
        }

        // Daňový doklad k přijaté platbě (§ 28) vystavuje jen plátce k datu platby a ne
        // u zálohy s přenesenou daňovou povinností ({@see \MyInvoice\Service\Invoice\PaymentTaxDocumentCreator}).
        // Neplátci a identifikované osobě lhůta neběží, úkol by jen strašil.
        $payerAtPayment = \MyInvoice\Service\Vat\VatStatusService::payerAtExpr('i.supplier_id', 'p.paid_on', '1');
        $stmt = $pdo->prepare(
            "SELECT i.id, MIN(p.paid_on) AS oldest_payment
               FROM invoices i
               JOIN invoice_payments p ON p.invoice_id = i.id AND NOT " . TakenOverPayment::isTaxDeclaredByOriginSql('p') . "
                                      AND {$payerAtPayment} = 1
              WHERE i.supplier_id = ?
                AND i.invoice_type = 'proforma'
                AND COALESCE(i.reverse_charge, 0) = 0
                AND i.status <> 'cancelled'" . ($manualMode ? '' : ' AND ' . ProformaVatRates::withoutRatesSql('i')) . "
                AND NOT EXISTS (SELECT 1 FROM invoices ch
                                 WHERE ch.parent_invoice_id = i.id
                                   AND ch.invoice_type IN ('invoice', 'tax_document')
                                   AND ch.status <> 'cancelled')
              GROUP BY i.id"
        );
        $stmt->execute([$supplierId]);
        return $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /** @return list<int> */
    private function unsentJmhzIds(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.id
               FROM payroll_submissions s
               JOIN payroll_obligations o
                 ON o.id = s.obligation_id AND o.supplier_id = s.supplier_id
              WHERE s.supplier_id = ?
                AND s.status = 'ready'
                AND s.channel = 'vrep_apep'
                AND s.environment = 'production'
                AND o.agenda_code LIKE 'JMHZ%'"
        );
        $stmt->execute([$supplierId]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    private static function accountingPeriodOccurrence(array $health): ?string
    {
        return match ($health['state']) {
            'no_periods' => 'no_periods:' . $health['accounting_starts_on'],
            'current_missing' => 'current_missing:' . $health['latest_ends_on'] . ':' . substr($health['current_date'], 0, 4),
            'documents_outside' => implode(':', [
                'documents_outside', $health['outside_count'], $health['outside_min_date'], $health['outside_max_date'],
            ]),
            default => null,
        };
    }

    /**
     * Položka „Akcí pro tebe" ke stavu licence.
     *
     * Okno pro trial je 7 dní předem — banner v layoutu naskakuje až od 5 dní a uživatel,
     * který se do aplikace dívá obden, tak o končícím trialu nemusí vědět skoro do konce.
     * Aktivní ani doživotní licence nic negeneruje.
     *
     * @param array<string,mixed> $dismissals
     * @return array<string,mixed>|null
     */
    private function licenseItem(array $dismissals, \DateTimeImmutable $now): ?array
    {
        if ($this->isFullyDismissed($dismissals, 'license', historicalAsForever: false)) {
            return null;
        }
        $warning = $this->licenseWarning($now);
        if ($warning === null || $this->filterByDismissal([$warning['occurrence']], $dismissals, 'license') === []) {
            return null;
        }
        return $warning['item'];
    }

    /** @return array{occurrence: string, item: array<string,mixed>}|null */
    private function licenseWarning(\DateTimeImmutable $now): ?array
    {
        try {
            $state = $this->license?->current();
        } catch (\Throwable) {
            return null;   // stav licence nesmí shodit celý feed úkolů
        }
        if ($state === null || ($item = self::licenseActionItem($state, $now->getTimestamp())) === null) {
            return null;
        }

        $occurrence = match ($state->state) {
            LicenseState::TRIAL, LicenseState::TRIAL_EXPIRED => 'trial:' . $state->trialEndsAt,
            LicenseState::OVERAGE => 'overage:' . $state->overageDeadline,
            default => $state->state . ':' . $state->validUntil,
        };
        return ['occurrence' => $occurrence, 'item' => $item];
    }

    /**
     * Vede firma deník doopravdy? Podvojný režim sám nestačí: bez licence se doklady
     * nezaúčtují a karty „Zaúčtuj doklady", integrita deníku či doplatek DPPO by
     * vybízely k práci v modulu, který je zamčený (issue #146). Bez LicenseService
     * (ruční konstrukce v testech) platí totéž co v CommercialFeatureAccess: otevřeno.
     */
    private function keepsJournal(): bool
    {
        return $this->license === null || (new CommercialFeatureAccess($this->license))->isAvailable();
    }

    /**
     * Čistý překlad stavu licence na položku seznamu — bez DB a bez času „teď" z okolí,
     * aby šel otestovat na hraničních dnech (poslední den trialu, propadlý deadline).
     *
     * @return array<string,mixed>|null
     */
    public static function licenseActionItem(LicenseState $state, int $ts): ?array
    {
        $daysTo = static fn (?int $at): ?int => $at === null
            ? null
            : (int) ceil(($at - $ts) / 86400);

        [$severity, $title, $hint, $days] = match ($state->state) {
            LicenseState::TRIAL => (function () use ($state, $daysTo): array {
                $left = $daysTo($state->trialEndsAt);
                if ($left === null || $left > 7) {
                    return ['', '', '', null];
                }
                return [
                    $left <= 2 ? 'high' : 'medium',
                    'Zkušební období končí',
                    $left <= 0
                        ? 'Trial vyprší dnes — bez aktivace přestanou být dostupné účetní moduly.'
                        : sprintf('Zbývá %d %s. Po vypršení přestanou být dostupné účetní moduly.',
                            $left, $left === 1 ? 'den' : ($left < 5 ? 'dny' : 'dní')),
                    $left,
                ];
            })(),
            LicenseState::TRIAL_EXPIRED => [
                'high',
                'Zkušební období skončilo',
                'Účetní moduly nejsou dostupné. Fakturace funguje dál.',
                null,
            ],
            LicenseState::DEGRADED => [
                'high',
                'Licence vypršela',
                'Účetní moduly nejsou dostupné. Fakturace funguje dál.',
                null,
            ],
            LicenseState::OVERAGE => (function () use ($state, $daysTo): array {
                $left = $daysTo($state->overageDeadline);
                $counts = sprintf('%d z %d uživatelů', $state->usersActive, $state->usersLicensed);
                if ($state->maxCompanies !== null) {
                    $counts .= sprintf(', %d z %d firem', $state->companiesActive, $state->maxCompanies);
                }
                return [
                    $left !== null && $left <= 3 ? 'high' : 'medium',
                    'Překročený rozsah licence',
                    $left !== null
                        ? sprintf('%s. Rozšiř předplatné do %d dní, jinak se obnova pozastaví.', $counts, max($left, 0))
                        : $counts . '. Rozšiř předplatné, jinak se obnova pozastaví.',
                    $left,
                ];
            })(),
            default => ['', '', '', null],
        };

        if ($severity === '') {
            return null;
        }

        return [
            // Jeden typ pro všechny stavy: uživatel skrývá „upozornění na licenci",
            // ne konkrétní stav, a přechodem trial → vypršelo by mu skrytí jinak spadlo.
            'type'     => 'license',
            'severity' => $severity,
            'title'    => $title,
            'hint'     => $hint,
            // Stav licence vidí i admin bez práva nakupovat; odtud vede odkaz dál.
            'link'     => '/activation/license',
            'days'     => $days,
        ];
    }

    /**
     * Daňové termíny (DPH přiznání + Kontrolní hlášení) podle periodicity dodavatele.
     *
     * Pravidla (zákon 235/2004 Sb.):
     *   - **DPH přiznání** — měsíční plátce: 25. dne následujícího měsíce za uplynulý
     *     měsíc; čtvrtletní plátce: 25. dne měsíce po skončení čtvrtletí (Q1→25.4,
     *     Q2→25.7, Q3→25.10, Q4→25.1).
     *   - **Kontrolní hlášení (§101e)** — právnická osoba (PO) VŽDY měsíčně; fyzická
     *     osoba (FO) ve lhůtě pro přiznání → kopíruje DPH periodu.
     *
     * DPH a KH se sloučí do jedné položky jen když mají shodné období i termín
     * (měsíční plátce, nebo čtvrtletní FO). U čtvrtletní PO se KH (měsíční) a DPH
     * (čtvrtletní) zobrazí jako dvě samostatné položky s odlišnou periodou.
     *
     * Položka se zobrazí jen v okně −3..+$maxDaysAhead dní kolem termínu
     * (default +7 pro action items; portál F6 používá širší okno 35 dní).
     *
     * @return list<array<string,mixed>>
     */
    public function taxDeadlineItems(int $supplierId, \DateTimeImmutable $now, int $maxDaysAhead = 7): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT is_vat_payer, is_identified, taxpayer_type, vat_period FROM supplier WHERE id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];

        $taxpayerType = (string) ($row['taxpayer_type'] ?? '');
        $vatPeriod = ((string) ($row['vat_period'] ?? 'monthly')) === 'quarterly' ? 'quarterly' : 'monthly';
        // KH: PO vždy měsíčně; FO kopíruje DPH periodu.
        $khMonthly = $taxpayerType === 'po' || $vatPeriod === 'monthly';

        $m = (int) $now->format('n');
        $y = (int) $now->format('Y');

        // DPH termín + popis období
        if ($vatPeriod === 'monthly') {
            $dphActive = true;
            $dphDeadline = CzechWorkingDays::deadline($y, $m);
            $dphPeriod = 'za uplynulý měsíc';
        } else {
            // Čtvrtletní termín existuje jen v měsících 1/4/7/10.
            $dphActive = in_array($m, [1, 4, 7, 10], true);
            $dphDeadline = CzechWorkingDays::deadline($y, $m);
            $endedQuarter = $m === 1 ? 4 : (int) (($m - 1) / 3); // 4→Q1, 7→Q2, 10→Q3, 1→Q4
            $quarterYear = $m === 1 ? $y - 1 : $y;
            $dphPeriod = sprintf('za %d. čtvrtletí %d', $endedQuarter, $quarterYear);
        }

        // Sloučit DPH+KH? Jen pokud sdílí periodu (měsíční plátce nebo čtvrtletní FO).
        $combine = $vatPeriod === 'monthly' || !$khMonthly;

        // Už archivované podání (tax_submissions) do "Akcí pro tebe" nepatří — stejný
        // zdroj i logika period jako v taxCalendarItems() (badge „Podáno"). KH kopíruje
        // periodu DPH jen u čtvrtletního FO; jinak je měsíční.
        $khDeadline = CzechWorkingDays::deadline($y, $m);
        $dphP = $vatPeriod === 'monthly'
            ? $this->periodForMonthlyDeadline($dphDeadline)
            : $this->periodForQuarterlyDeadline($dphDeadline);
        $khP = $khMonthly ? $this->periodForMonthlyDeadline($khDeadline) : $dphP;

        // EPIC VH-04: povinnost výkazu se váže na stav plátcovství k POSLEDNÍMU DNI
        // období, ne na živý flag — firma odregistrovaná k 1. 1. má v lednu pořád podat
        // za prosinec; nově registrovaná naopak za období před registrací povinnost nemá.
        $pdo = $this->db->pdo();
        $dphPayer = self::payerForPeriod($pdo, $supplierId, $dphP);
        $khPayer  = self::payerForPeriod($pdo, $supplierId, $khP);
        // Identifikovaná osoba také k poslednímu dni období (historie nese is_identified).
        $identified = !$dphPayer && self::identifiedForPeriod($pdo, $supplierId, $this->periodForMonthlyDeadline($khDeadline));
        if (!$dphPayer && !$khPayer && !$identified) {
            return [];
        }

        $items = [];
        if ($identified) {
            // Identifikovaná osoba: přiznání (typ I) vždy měsíčně a JEN za měsíce, kdy
            // povinnost vznikla (přeshraniční přijatá plnění); KH nepodává (§ 101c).
            $ioP = $this->periodForMonthlyDeadline($khDeadline);
            if ($this->submittedAt($supplierId, 'dphdp3', $ioP['year'], $ioP['month'], $ioP['quarter']) === null
                && $this->hasForeignRcPurchasesForMonthBefore($supplierId, new \DateTimeImmutable($khDeadline))
            ) {
                $item = $this->buildDeadlineItem('tax_deadline', 'DPH přiznání (identifikovaná osoba) za uplynulý měsíc',
                    $khDeadline, TaxReportLink::forPeriod('/reports/dph', $ioP), $now, $maxDaysAhead);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
            return $items;
        }

        $dphSubmitted = $this->submittedAt($supplierId, 'dphdp3', $dphP['year'], $dphP['month'], $dphP['quarter']) !== null;
        $khSubmitted = $this->submittedAt($supplierId, 'dphkh1', $khP['year'], $khP['month'], $khP['quarter']) !== null;

        if ($combine) {
            // Sloučená položka zmizí, až když jsou podané OBĚ povinnosti (DPH i KH).
            if ($dphPayer && $dphActive && !($dphSubmitted && $khSubmitted)) {
                $title = $vatPeriod === 'monthly'
                    ? 'DPH + KH za uplynulý měsíc'
                    : 'DPH + KH ' . $dphPeriod;
                $item = $this->buildDeadlineItem('tax_deadline', $title, $dphDeadline, TaxReportLink::forPeriod('/reports/dph', $dphP), $now, $maxDaysAhead);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
        } else {
            // Čtvrtletní PO: KH měsíčně + DPH čtvrtletně, dvě samostatné položky.
            if ($khPayer && !$khSubmitted) {
                $khItem = $this->buildDeadlineItem('kh_deadline', 'Kontrolní hlášení za uplynulý měsíc',
                    $khDeadline, TaxReportLink::forPeriod('/reports/kh', $khP), $now, $maxDaysAhead);
                if ($khItem !== null) {
                    $items[] = $khItem;
                }
            }
            if ($dphPayer && $dphActive && !$dphSubmitted) {
                $dphItem = $this->buildDeadlineItem('tax_deadline', 'DPH ' . $dphPeriod,
                    $dphDeadline, TaxReportLink::forPeriod('/reports/dph', $dphP), $now, $maxDaysAhead);
                if ($dphItem !== null) {
                    $items[] = $dphItem;
                }
            }
        }

        return $items;
    }

    /**
     * Sestaví action item pro daňový termín, nebo null mimo okno −3..+$maxDaysAhead dní.
     *
     * @return array<string,mixed>|null
     */
    private function buildDeadlineItem(string $type, string $title, string $deadline, string $link, \DateTimeImmutable $now, int $maxDaysAhead = 7): ?array
    {
        $days = self::daysUntil($now, $deadline);
        if ($days < -3 || $days > $maxDaysAhead) {
            return null;
        }
        return [
            'type'     => $type,
            'severity' => $days < 0 ? 'high' : ($days <= 2 ? 'high' : 'medium'),
            'title'    => $title,
            'hint'     => $days < 0
                ? sprintf('Termín byl %d dní zpět — podej co nejdříve!', abs($days))
                : sprintf('Termín podání za %d %s (do %s)', $days,
                    $days === 1 ? 'den' : ($days < 5 ? 'dny' : 'dní'),
                    $deadline),
            'link'     => $link,
            'days'     => $days,
        ];
    }

    /**
     * Zjistí, zda dodavatel měl za měsíc PŘED $referenceDate (typicky termín SHV, tj.
     * "first day of last month" od reference) EU B2B plnění zakládající povinnost
     * Souhrnného hlášení. Sdíleno mezi actionItems() (4b) a taxCalendarItems()
     * (Fáze F, audit 2026-07, P2/S).
     */
    private function hasEuSuppliesForMonthBefore(int $supplierId, \DateTimeImmutable $referenceDate): bool
    {
        $prevMonth = $referenceDate->modify('first day of last month');
        $periodStart = $prevMonth->format('Y-m-01');
        $periodEnd = $prevMonth->format('Y-m-t');
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1
               FROM invoices i
               JOIN clients c ON c.id = i.client_id
          LEFT JOIN countries co ON co.id = c.country_id
               JOIN invoice_items ii ON ii.invoice_id = i.id
              WHERE i.supplier_id = ?
                AND i.status IN ('issued','sent','reminded','paid')
                AND i.invoice_type IN ('invoice','credit_note','tax_document')
                AND COALESCE(co.is_eu, 0) = 1
                AND COALESCE(co.iso2, 'CZ') <> 'CZ'
                AND c.dic IS NOT NULL AND c.dic <> ''
                AND i.effective_tax_date BETWEEN ? AND ?
                AND (
                      COALESCE(ii.vat_classification_code, i.vat_classification_code) IN ('20','22','31')
                      OR i.reverse_charge = 1
                    )
              LIMIT 1"
        );
        $stmt->execute([$supplierId, $periodStart, $periodEnd]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Měla firma za měsíc PŘED $referenceDate přijatá přeshraniční plnění (zahraniční
     * dodavatel + reverse charge / kódy 23, 24, 24e)? U identifikované osoby zakládají
     * povinnost podat přiznání typu I za daný měsíc (§ 101 odst. 5) — bez nich se
     * přiznání nepodává, takže se termín nezobrazuje. Zrcadlo hasEuSuppliesForMonthBefore
     * na nákupní straně (EPIC VH-04).
     */
    private function hasForeignRcPurchasesForMonthBefore(int $supplierId, \DateTimeImmutable $referenceDate): bool
    {
        $prevMonth = $referenceDate->modify('first day of last month');
        $periodStart = $prevMonth->format('Y-m-01');
        $periodEnd = $prevMonth->format('Y-m-t');
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1
               FROM purchase_invoices pi
               JOIN clients c ON c.id = pi.vendor_id
          LEFT JOIN countries co ON co.id = c.country_id
              WHERE pi.supplier_id = ?
                AND pi.status IN ('received','booked','paid')
                AND COALESCE(co.iso2, 'CZ') <> 'CZ'
                AND (
                      pi.reverse_charge = 1
                      OR COALESCE(pi.vat_classification_code, '') IN ('23','24','24e')
                    )
                AND COALESCE(pi.tax_date, pi.issue_date) BETWEEN ? AND ?
              LIMIT 1"
        );
        $stmt->execute([$supplierId, $periodStart, $periodEnd]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Doplatek/přeplatek DPPO pro action item 4c — viz volání v actionItems(). Zkusí
     * nejdřív naposledy SKONČENÉ účetní období (finalizované = skutečná povinnost, splatnost
     * už běží nebo proběhla); pokud tam není nezaplacený doplatek, zkusí živou projekci
     * BĚŽÍCÍHO období (draft). Vrací null, když ani jeden nemá kladný (nezaplacený)
     * doplatek, nebo když $taxReturns není k dispozici (viz konstruktor).
     */
    /**
     * Doplatek DPPO jako samostatná položka „Akcí pro tebe" — vlastní endpoint
     * `GET /api/crm/action-items/tax-balance`.
     *
     * Vyčleněno z {@see actionItems()}, protože jde o živou projekci závěrkových
     * operací přes celý rok: naměřeno 444 ms z 473 ms celého feedu. Dashboard
     * díky tomu naběhne za desítky milisekund a dlaždice s daní se doplní, až
     * dopočítá.
     *
     * Gating je stejný jako dřív uvnitř feedu: jen podvojné účetnictví a právnická
     * osoba (FO/daňová evidence mají vlastní widget „co mi zbyde"), a jen když si
     * uživatel kartu natrvalo neodklikl.
     *
     * `$sideEffects = false` je čtení API tokenem: zálohy se nepárují.
     *
     * @return array<string,mixed>|null
     */
    public function taxBalanceDueItem(int $supplierId, ?int $userId = null, ?\DateTimeImmutable $now = null, bool $sideEffects = true): ?array
    {
        $nowDt = $now ?? new \DateTimeImmutable();

        $modeStmt = $this->db->pdo()->prepare('SELECT accounting_mode, taxpayer_type FROM supplier WHERE id = ?');
        $modeStmt->execute([$supplierId]);
        $row = $modeStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        if ((string) ($row['accounting_mode'] ?? '') !== 'double_entry' || (string) ($row['taxpayer_type'] ?? '') !== 'po'
            || !$this->keepsJournal()) {
            return null;
        }
        if ($this->isFullyDismissed($this->loadDismissals($supplierId, $userId), 'dppo_balance_due')) {
            return null;
        }

        // Výsledek se drží v cache: je to projekce celoročního účetnictví (naměřeno
        // 444–560 ms) a mezi dvěma načteními dashboardu se skoro nikdy nezmění.
        // Ruší ho automaticky jakýkoli zápis do účetních tabulek — detekce je na
        // úrovni PDO, viz EntityCache, takže na ni nejde zapomenout.
        //
        // Klíč nese datum, ne jen rok: výsledek závisí na „dnešku" (která lhůta
        // je aktuální, kolik dní zbývá), takže o půlnoci musí zestárnout sám.
        //
        // Čtení tokenem má vlastní klíč: aplikace by z jeho výsledku zálohy nespárovala.
        $key = sprintf('crm:tax_balance:%d:%s%s', $supplierId, $nowDt->format('Y-m-d'), $sideEffects ? '' : ':readonly');

        return $this->cache->remember(
            EntityCache::GROUP_ACCOUNTING,
            $key,
            fn (): ?array => $this->dppoBalanceDueItem($supplierId, $nowDt, $sideEffects),
        );
    }

    private function dppoBalanceDueItem(int $supplierId, \DateTimeImmutable $now, bool $sideEffects): ?array
    {
        if ($this->taxReturns === null) {
            return null;
        }
        $today = $now->format('Y-m-d');
        $yearAgo = $now->modify('-1 year')->format('Y-m-d');
        $ended = $running = null;
        foreach ((new DppoFilingDeadline($this->db))->periods($supplierId, $today) as $period) {
            if ($period['ends_on'] < $today) {
                $ended = $period['ends_on'] >= $yearAgo ? $period : null;
            } elseif ($period['starts_on'] <= $today) {
                $running = $period;
            }
        }

        if ($ended !== null) {
            $prev = $this->safeBalancePreview($supplierId, $ended['year'], 'po', $sideEffects);
            if ($prev !== null && $prev['balance_due'] > 0.5) {
                $deadline = $this->dppoDeadlineForPeriod($supplierId, $prev['filing_deadline_input'], $ended['ends_on'], $ended);
                return $this->buildDppoBalanceDueItem($prev['balance_due'], $deadline, $now, $ended['year']);
            }
        }

        if ($running === null || $this->currentDppoDeadlineIsDistant($supplierId, $running, $now)) {
            return null;
        }

        $current = $this->safeBalancePreview($supplierId, $running['year'], 'po', $sideEffects);
        if ($current !== null && $current['balance_due'] > 0.5) {
            $deadline = $this->dppoDeadlineForPeriod($supplierId, $current['filing_deadline_input'], $running['ends_on'], $running);
            return $this->buildDppoBalanceDueItem($current['balance_due'], $deadline, $now, $running['year']);
        }
        return null;
    }

    /** @param array{year:int, starts_on:string, ends_on:string, fixed_deadline:?string} $period */
    private function currentDppoDeadlineIsDistant(int $supplierId, array $period, \DateTimeImmutable $now): bool
    {
        try {
            $stmt = $this->db->pdo()->prepare(
                "SELECT JSON_VALUE(inputs, '$.filing_deadline') AS filing_deadline
                   FROM income_tax_returns
                  WHERE supplier_id = ? AND year = ? AND taxpayer_type = 'po'
                    AND variant = 'radne' AND variant_seq = 1"
            );
            $stmt->execute([$supplierId, $period['year']]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row === false) {
                return true;
            }
            $deadline = $this->dppoDeadlineForPeriod(
                $supplierId,
                trim((string) ($row['filing_deadline'] ?? '')),
                $period['ends_on'],
                $period,
            );
            return self::daysUntil($now, $deadline) > 14;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Obalí {@see TaxReturnService::balanceDuePreview()} — chyba výpočtu nesmí shodit dashboard. */
    private function safeBalancePreview(int $supplierId, int $year, string $type, bool $sideEffects): ?array
    {
        if ($this->taxReturns === null) {
            return null;
        }
        try {
            return $this->taxReturns->balanceDuePreview($supplierId, $year, $type, $sideEffects);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Lhůta pro podání zadaná ručně v řádném přiznání DPPO, potvrzuje tedy, že šestiměsíční termín platí. */
    private function manualFilingDeadline(int $supplierId, int $periodYear): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(inputs, '$.filing_deadline')) FROM income_tax_returns
              WHERE supplier_id = ? AND year = ? AND taxpayer_type = 'po' AND variant = 'radne'"
        );
        $stmt->execute([$supplierId, $periodYear]);
        $date = (string) $stmt->fetchColumn();

        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 ? $date : null;
    }

    /**
     * Splatnost doplatku DPPO za účetní období končící $endsOn = lhůta podání přiznání
     * ({@see DppoFilingDeadline::forPeriodEnd()}). Ruční vstup má přednost.
     *
     * @param array{ends_on:string, fixed_deadline:?string}|null $period období z {@see DppoFilingDeadline::periods()}, je-li už načtené
     */
    public function dppoDeadlineForPeriod(int $supplierId, string $manualDeadline, string $endsOn, ?array $period = null): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $manualDeadline) === 1) {
            return $manualDeadline;
        }
        $deadlines = new DppoFilingDeadline($this->db);

        return $period !== null ? $deadlines->forPeriod($supplierId, $period) : $deadlines->forPeriodEnd($supplierId, $endsOn);
    }

    /** @return array<string,mixed> */
    private function buildDppoBalanceDueItem(float $balanceDue, string $deadline, \DateTimeImmutable $now, int $periodYear): ?array
    {
        $days = self::daysUntil($now, $deadline);
        // Připomínku ukaž až ~14 dní před splatností (nebo po splatnosti). Doplatek
        // splatný měsíce dopředu (běžící draft rok, ~1.5.N+1) na dashboard nepatří —
        // jen zbytečně straší; hodí se pár dní/týdnů před termínem.
        if ($days > 14) {
            return null;
        }
        $amountFmt = number_format($balanceDue, 0, ',', ' ');
        return [
            'type'     => 'dppo_balance_due',
            'severity' => $days < 0 ? 'high' : ($days <= 14 ? 'high' : 'medium'),
            'title'    => 'Doplatek daně z příjmů',
            'hint'     => $days < 0
                ? sprintf('DPPO %s: doplatek %s Kč — splatnost byla %s (%d dní zpět)', FiscalPeriodKey::label($periodYear), $amountFmt, $deadline, abs($days))
                : sprintf('DPPO %s: doplatek %s Kč — splatnost %s (za %d %s)', FiscalPeriodKey::label($periodYear), $amountFmt, $deadline, $days,
                    $days === 1 ? 'den' : ($days < 5 ? 'dny' : 'dní')),
            'link'     => TaxReportLink::forPeriod('/reports/income-tax', ['year' => $periodYear, 'month' => null, 'quarter' => null]),
            'days'     => $days,
        ];
    }

    /**
     * Nejbližší 25. den měsíčního/čtvrtletního cyklu (Y-m-d), počítáno DOPŘEDU od
     * $now (na rozdíl od buildDeadlineItem, který jen filtruje okolo AKTUÁLNÍHO
     * měsíce). Používá se pro "nejbližší termín" napříč firmami (Přehled firem,
     * Fáze F) i pro širší kalendářní okno (taxCalendarItems).
     */
    private function nextPeriodicDeadline(\DateTimeImmutable $now, string $period): string
    {
        $today = $now->format('Y-m-d');
        if ($period !== 'quarterly') {
            $thisMonth = CzechWorkingDays::deadline((int) $now->format('Y'), (int) $now->format('n'));
            if ($today <= $thisMonth) {
                return $thisMonth;
            }
            $next = $now->modify('first day of next month');
            return CzechWorkingDays::deadline((int) $next->format('Y'), (int) $next->format('n'));
        }
        $m = (int) $now->format('n');
        $y = (int) $now->format('Y');
        foreach ([1, 4, 7, 10] as $dm) {
            if ($dm < $m) {
                continue;
            }
            $candidate = CzechWorkingDays::deadline($y, $dm);
            if ($dm > $m || $today <= $candidate) {
                return $candidate;
            }
        }
        return sprintf('%04d-01-25', $y + 1);
    }

    /**
     * Nejbližší pracovní den. Dřív si tahle metoda držela vlastní zjednodušený
     * kalendář (víkendy a 1. 5.), který pro jediné dnešní volání — posun
     * elektronického termínu DP od 1. 5. — vracel shodné výsledky, protože
     * z 1. 5. se nedá dojít dál než na 4. 5. Pro jakékoli jiné datum by ale
     * tichý neúplný kalendář vrátil dřívější termín, než jaký zákon dává.
     */
    private function nextBusinessDayCz(string $ymd): string
    {
        return CzechWorkingDays::shiftToWorkingDay(new \DateTimeImmutable($ymd))
            ->format('Y-m-d');
    }

    /** Počet dnů do data. Počítá se od začátku dne: v poledne je do zítřka jeden den, ne nula. */
    private static function daysUntil(\DateTimeImmutable $now, string $date): int
    {
        return (int) $now->setTime(0, 0)->diff(new \DateTimeImmutable($date))->format('%r%a');
    }

    /**
     * Nejbližší termín DPH/KH/SHV napříč typy (bez ohledu na okno ±N dní) —
     * pro "Přehled firem" (cross-supplier dashboard, Fáze F, audit 2026-07 P2/M).
     * Vrací null, pokud firma není plátce DPH.
     *
     * @return array{label:string, date:string, days:int, shv_pending:bool}|null
     */
    public function nextTaxDeadline(int $supplierId, \DateTimeImmutable $now): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT is_vat_payer, is_identified, taxpayer_type, vat_period FROM supplier WHERE id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $taxpayerType = (string) ($row['taxpayer_type'] ?? '');
        $vatPeriod = ((string) ($row['vat_period'] ?? 'monthly')) === 'quarterly' ? 'quarterly' : 'monthly';
        $khMonthly = $taxpayerType === 'po' || $vatPeriod === 'monthly';

        $dphDate = $this->nextPeriodicDeadline($now, $vatPeriod);
        $khDate  = $this->nextPeriodicDeadline($now, $khMonthly ? 'monthly' : 'quarterly');
        $shvDate = $this->nextPeriodicDeadline($now, 'monthly');

        // EPIC VH-04: povinnost se váže na stav plátcovství k POSLEDNÍMU DNI období
        // příslušného termínu, ne na živý flag. Identifikovaná osoba stejně (historie).
        $pdo = $this->db->pdo();
        $dphP = $vatPeriod === 'quarterly'
            ? $this->periodForQuarterlyDeadline($dphDate)
            : $this->periodForMonthlyDeadline($dphDate);
        $khP = $khMonthly
            ? $this->periodForMonthlyDeadline($khDate)
            : $this->periodForQuarterlyDeadline($khDate);
        $dphPayer = self::payerForPeriod($pdo, $supplierId, $dphP);
        $khPayer  = self::payerForPeriod($pdo, $supplierId, $khP);
        $identified = !$dphPayer
            && self::identifiedForPeriod($pdo, $supplierId, $this->periodForMonthlyDeadline($this->nextPeriodicDeadline($now, 'monthly')));

        if ($identified) {
            // Identifikovaná osoba: měsíční přiznání typu I jen za měsíce se vznikem
            // povinnosti (přijatá přeshraniční plnění), KH nikdy, SH při EU dodávkách.
            $ioDate = $this->nextPeriodicDeadline($now, 'monthly');
            $ioPending = $this->hasForeignRcPurchasesForMonthBefore($supplierId, new \DateTimeImmutable($ioDate));
            $shvPending = $this->hasEuSuppliesForMonthBefore($supplierId, new \DateTimeImmutable($ioDate));
            if (!$ioPending && !$shvPending) {
                return null;
            }
            $labels = [];
            if ($ioPending) {
                $labels[] = 'DPH';
            }
            if ($shvPending) {
                $labels[] = 'SH';
            }
            $days = self::daysUntil($now, $ioDate);
            return [
                'label'       => implode(' + ', $labels),
                'date'        => $ioDate,
                'days'        => $days,
                'shv_pending' => $shvPending,
            ];
        }

        if (!$dphPayer && !$khPayer) {
            return null;
        }

        $shvPayer = self::payerForPeriod($pdo, $supplierId, $this->periodForMonthlyDeadline($shvDate));
        $shvPending = $shvPayer && $this->hasEuSuppliesForMonthBefore($supplierId, new \DateTimeImmutable($shvDate));

        // Nejbližší termín jen z povinností, které k danému období skutečně existují.
        $candidates = [];
        if ($dphPayer) {
            $candidates['DPH'] = $dphDate;
        }
        if ($khPayer) {
            $candidates['KH'] = $khDate;
        }
        if ($shvPending) {
            $candidates['SH'] = $shvDate;
        }
        $earliest = min($candidates);
        $labels = array_keys(array_filter($candidates, static fn (string $d): bool => $d === $earliest));

        $days = self::daysUntil($now, $earliest);
        return [
            'label'       => implode(' + ', $labels),
            'date'        => $earliest,
            'days'        => $days,
            'shv_pending' => $shvPending,
        ];
    }

    /** @return array{year:int, month:?int, quarter:?int} */
    private function periodForMonthlyDeadline(string $deadlineYmd): array
    {
        $prev = (new \DateTimeImmutable($deadlineYmd))->modify('first day of last month');
        return ['year' => (int) $prev->format('Y'), 'month' => (int) $prev->format('n'), 'quarter' => null];
    }

    /** @return array{year:int, month:?int, quarter:?int} */
    private function periodForQuarterlyDeadline(string $deadlineYmd): array
    {
        $d = new \DateTimeImmutable($deadlineYmd);
        $m = (int) $d->format('n');
        $y = (int) $d->format('Y');
        $q = match ($m) {
            1 => 4,
            4 => 1,
            7 => 2,
            10 => 3,
            default => 1,
        };
        $qy = $m === 1 ? $y - 1 : $y;
        return ['year' => $qy, 'month' => null, 'quarter' => $q];
    }

    /**
     * Datum doloženého podání (tax_submissions ve stavu submitted/accepted) pro dané
     * období, nebo null. Vygenerovaný či stažený XML podání není (migrace 1110),
     * stejné pravidlo drží VatStatusGuard.
     */
    private function submittedAt(int $supplierId, string $formCode, int $periodYear, ?int $periodMonth, ?int $periodQuarter): ?string
    {
        $sql = "SELECT COALESCE(submitted_at, generated_at) FROM tax_submissions
                 WHERE supplier_id = ? AND form_code = ? AND period_year = ?
                   AND status IN ('submitted', 'accepted')";
        $params = [$supplierId, $formCode, $periodYear];
        if ($periodMonth === null) {
            $sql .= ' AND period_month IS NULL';
        } else {
            $sql .= ' AND period_month = ?';
            $params[] = $periodMonth;
        }
        if ($periodQuarter === null) {
            $sql .= ' AND period_quarter IS NULL';
        } else {
            $sql .= ' AND period_quarter = ?';
            $params[] = $periodQuarter;
        }
        $sql .= ' ORDER BY submitted_at DESC, generated_at DESC LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /**
     * Platební údaje z podaného přiznání k DPH za období a stav úhrady podle výpisů.
     * Bere poslední podané řádné/opravné přiznání: dodatečné tvrdí jen rozdíl a jeho
     * úhradu od úhrady původní daně podle výpisu spolehlivě odlišit nejde.
     *
     * @param array{year:int,month:?int,quarter:?int} $p
     * @return array<string,mixed>|null null = nic se nehradí ani nevrací
     */
    private function vatPaymentForPeriod(int $supplierId, array $p): ?array
    {
        $sql = "SELECT id, supplier_id, form_code, period_year, period_month, period_quarter, xml_content, summary_json
                  FROM tax_submissions
                 WHERE supplier_id = ? AND form_code = 'dphdp3' AND period_year = ?
                   AND status IN ('submitted', 'accepted')";
        $params = [$supplierId, $p['year']];
        $sql .= $p['month'] === null ? ' AND period_month IS NULL' : ' AND period_month = ?';
        if ($p['month'] !== null) {
            $params[] = $p['month'];
        }
        $sql .= $p['quarter'] === null ? ' AND period_quarter IS NULL' : ' AND period_quarter = ?';
        if ($p['quarter'] !== null) {
            $params[] = $p['quarter'];
        }
        $stmt = $this->db->pdo()->prepare($sql . ' ORDER BY submitted_at DESC, id DESC');
        $stmt->execute($params);

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $described = VatPaymentInstruction::describe($row);
            if ($described['amendment'] ?? false) {
                continue;
            }
            if ($described['payable'] <= 0 && $described['refund'] <= 0) {
                return null;
            }
            $paid = VatPaymentInstruction::findPayment($this->db->pdo(), $supplierId, $described, $row);
            return [
                'submission_id'   => (int) $row['id'],
                'payable'         => $described['payable'],
                'refund'          => $described['refund'],
                'due_date'        => $described['due_date'],
                'account'         => $described['account']['account'] ?? null,
                'office_name'     => $described['account']['office_name'] ?? null,
                'variable_symbol' => $described['variable_symbol'],
                'paid'            => $paid['paid'] ?? false,
                'paid_amount'     => $paid['paid_amount'] ?? 0.0,
                'paid_at'         => $paid['paid_at'] ?? null,
            ];
        }
        return null;
    }

    /**
     * „Zaplaťte DPH": podané přiznání s daní k úhradě, kterou výpisy ještě nepokrývají.
     * Drží se i po lhůtě podání (nezaplacená daň je po splatnosti), nejdéle 60 dní.
     *
     * @return list<array<string,mixed>>
     */
    public function vatPaymentItems(int $supplierId, \DateTimeImmutable $now): array
    {
        return array_values($this->vatPaymentItemsBySubmission($supplierId, $now));
    }

    /** @return array<int, array<string,mixed>> */
    private function vatPaymentItemsBySubmission(int $supplierId, \DateTimeImmutable $now): array
    {
        $items = [];
        $unpaid = VatPaymentInstruction::unpaidReturns(
            $this->db->pdo(),
            $supplierId,
            $now->modify('-150 days')->format('Y-m-d'),
        );
        foreach ($unpaid as $payment) {
            if ($payment['due_date'] === null) {
                continue;
            }
            $days = self::daysUntil($now, $payment['due_date']);
            if ($days < -60) {
                continue;
            }
            $period = $payment['period_quarter'] !== null
                ? sprintf('%d. čtvrtletí %d', $payment['period_quarter'], $payment['period_year'])
                : sprintf('%d/%d', (int) $payment['period_month'], $payment['period_year']);
            $amount = number_format((float) $payment['payable'] - (float) ($payment['payment']['paid_amount'] ?? 0), 0, ',', ' ');
            $items[$payment['submission_id']] = [
                'type'     => 'vat_payment',
                'severity' => $days <= 3 ? 'high' : 'medium',
                'title'    => 'Zaplaťte DPH za ' . $period,
                'hint'     => sprintf(
                    '%s Kč na účet %s, VS %s, %s %s',
                    $amount,
                    (string) ($payment['account']['account'] ?? '?'),
                    (string) ($payment['variable_symbol'] ?? '?'),
                    $days < 0 ? 'splatnost byla' : 'splatnost',
                    $payment['due_date'],
                ),
                'link'     => '/purchase-invoices/payment-orders',
                'days'     => $days,
            ];
        }
        return $items;
    }

    /**
     * Rozšířený daňový kalendář pro dashboard widget (Fáze F, audit 2026-07, P2/S):
     * DPH/KH/SH (širší okno než actionItems) + nadcházející zálohy na daň/pojistné
     * (E9, tax_advance_schedules) + roční termín DPFO/DPPO. Každá položka nese
     * `submitted`/`submitted_at` podle archivu tax_submissions (u záloh místo toho
     * `status` planned|paid — zálohy se "podávají" platbou, ne přiznáním).
     *
     * Roční termín DP: papírový (1. 4.) i elektronický (1. 5. posunutý na pracovní den)
     * zvlášť. Firma s daňovým poradcem nebo povinným auditem vidí navíc šestiměsíční
     * termín (1. 7.). Že přiznání opravdu podá poradce, z evidence jisté není, položka proto
     * nese `condition`, dokud u přiznání DPPO není lhůta zadaná ručně.
     * Hospodářský rok počítá obojí od konce účetního období ({@see DppoFilingDeadline}).
     * Vynechává OSVČ v paušálním režimu (flat_tax_band <> 'none') — ty DPFO nepodávají.
     *
     * @return list<array<string,mixed>>
     */
    public function taxCalendarItems(int $supplierId, \DateTimeImmutable $now, int $maxDaysAhead = 90): array
    {
        $items = [];
        $today = $now->format('Y-m-d');

        $stmt = $this->db->pdo()->prepare(
            'SELECT is_vat_payer, is_identified, taxpayer_type, vat_period, flat_tax_band FROM supplier WHERE id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $taxpayerType = (string) ($row['taxpayer_type'] ?? '');
        $vatPeriod = ((string) ($row['vat_period'] ?? 'monthly')) === 'quarterly' ? 'quarterly' : 'monthly';
        $flatTaxBand = (string) ($row['flat_tax_band'] ?? 'none');

        // EPIC VH-04: povinnost DPH/KH/SH se váže na stav plátcovství k POSLEDNÍMU DNI
        // období daného termínu (VatStatusService), ne na živý flag. Identifikovaná
        // osoba (k poslednímu dni období, historie): měsíční přiznání typu I
        // jen za měsíce se vznikem povinnosti, KH nikdy, SH při EU dodávkách.
        $pdo = $this->db->pdo();
        $monthlyDate = $this->nextPeriodicDeadline($now, 'monthly');
        $payerRecent = self::payerForPeriod($pdo, $supplierId, $this->periodForMonthlyDeadline($monthlyDate));
        $ioMode = !$payerRecent && self::identifiedForPeriod($pdo, $supplierId, $this->periodForMonthlyDeadline($monthlyDate));
        if ($ioMode) {
            $vatPeriod = 'monthly'; // IO podává vždy za kalendářní měsíc (§ 101/5)
        }

        // (Guard kryje i kvartální plátce: období kvartálního termínu končí nejdřív
        //  s obdobím měsíčního, takže payerRecent=false ⇒ ani kvartální povinnost není;
        //  registrace uprostřed roku kvartál stejně vylučuje — § 99a odst. 3.)
        if ($payerRecent || $ioMode) {
            $khMonthly = $taxpayerType === 'po' || $vatPeriod === 'monthly';

            $dphDate = $this->nextPeriodicDeadline($now, $vatPeriod);
            $dphDays = self::daysUntil($now, $dphDate);
            if ($dphDays >= -3 && $dphDays <= $maxDaysAhead) {
                $p = $vatPeriod === 'quarterly' ? $this->periodForQuarterlyDeadline($dphDate) : $this->periodForMonthlyDeadline($dphDate);
                $dphDue = $ioMode
                    ? $this->hasForeignRcPurchasesForMonthBefore($supplierId, new \DateTimeImmutable($dphDate))
                    : self::payerForPeriod($pdo, $supplierId, $p);
                if ($dphDue) {
                    $sub = $this->submittedAt($supplierId, 'dphdp3', $p['year'], $p['month'], $p['quarter']);
                    $payment = $sub !== null ? $this->vatPaymentForPeriod($supplierId, $p) : null;
                    $items[] = array_filter([
                        'type'         => 'tax_deadline',
                        'title'        => 'DPH přiznání',
                        'deadline'     => $dphDate,
                        'days'         => $dphDays,
                        'link'         => $payment !== null
                            ? '/reports/submissions?submission_id=' . $payment['submission_id']
                            : TaxReportLink::forPeriod('/reports/dph', $p),
                        'period'       => $p,
                        'submitted'    => $sub !== null,
                        'submitted_at' => $sub,
                        'payment'      => $payment,
                    ], static fn (mixed $v, string $k): bool => $k !== 'payment' || $v !== null, ARRAY_FILTER_USE_BOTH);
                }
            }

            $khDate = $this->nextPeriodicDeadline($now, $khMonthly ? 'monthly' : 'quarterly');
            $khDays = self::daysUntil($now, $khDate);
            if ($khDays >= -3 && $khDays <= $maxDaysAhead && !$ioMode) {
                $p = $khMonthly ? $this->periodForMonthlyDeadline($khDate) : $this->periodForQuarterlyDeadline($khDate);
                if (self::payerForPeriod($pdo, $supplierId, $p)) {
                    $sub = $this->submittedAt($supplierId, 'dphkh1', $p['year'], $p['month'], $p['quarter']);
                    $items[] = [
                        'type'         => 'kh_deadline',
                        'title'        => 'Kontrolní hlášení',
                        'deadline'     => $khDate,
                        'days'         => $khDays,
                        'link'         => TaxReportLink::forPeriod('/reports/kh', $p),
                        'period'       => $p,
                        'submitted'    => $sub !== null,
                        'submitted_at' => $sub,
                    ];
                }
            }

            $shvDate = $this->nextPeriodicDeadline($now, 'monthly');
            $shvDays = self::daysUntil($now, $shvDate);
            if ($shvDays >= -3 && $shvDays <= $maxDaysAhead
                && ($ioMode || self::payerForPeriod($pdo, $supplierId, $this->periodForMonthlyDeadline($shvDate)))
                && $this->hasEuSuppliesForMonthBefore($supplierId, new \DateTimeImmutable($shvDate))
            ) {
                $p = $this->periodForMonthlyDeadline($shvDate);
                $sub = $this->submittedAt($supplierId, 'dphshv', $p['year'], $p['month'], $p['quarter']);
                $items[] = [
                    'type'         => 'shv_deadline',
                    'title'        => 'Souhrnné hlášení',
                    'deadline'     => $shvDate,
                    'days'         => $shvDays,
                    'link'         => TaxReportLink::forPeriod('/reports/shv', $p),
                    'period'       => $p,
                    'submitted'    => $sub !== null,
                    'submitted_at' => $sub,
                ];
            }
        }

        // Zálohy na daň/pojistné (E9) — planned = ještě nezaplacené, v okně.
        $advStmt = $this->db->pdo()->prepare(
            "SELECT id, advance_kind, due_date, amount, status
               FROM tax_advance_schedules
              WHERE supplier_id = ? AND status = 'planned'
                AND due_date <= DATE_ADD(?, INTERVAL ? DAY)
                AND due_date >= DATE_SUB(?, INTERVAL 3 DAY)
              ORDER BY due_date"
        );
        $advStmt->execute([$supplierId, $today, $maxDaysAhead, $today]);
        $kindLabels = ['tax' => 'Záloha na daň', 'social' => 'Záloha na sociální pojištění', 'health' => 'Záloha na zdravotní pojištění'];
        foreach ($advStmt->fetchAll(\PDO::FETCH_ASSOC) as $adv) {
            $dueDate = (string) $adv['due_date'];
            $days = self::daysUntil($now, $dueDate);
            $items[] = [
                'type'         => 'tax_advance',
                'title'        => $kindLabels[(string) $adv['advance_kind']] ?? 'Záloha',
                'deadline'     => $dueDate,
                'days'         => $days,
                'link'         => '/reports/income-tax',
                'amount'       => round((float) $adv['amount'], 2),
                'submitted'    => null,
                'status'       => (string) $adv['status'],
            ];
        }

        // Roční termín DPFO/DPPO, i za ještě běžící období, padne-li jeho termín do okna.
        if ($taxpayerType === 'po' || ($taxpayerType === 'fo' && $flatTaxBand === 'none')) {
            $y = (int) $now->format('Y');
            $formCode = $taxpayerType === 'po' ? 'dppdp9' : 'dpfdp7';
            $taxLabel = $taxpayerType === 'po' ? 'DPPO' : 'DPFO';
            $filingDeadlines = new DppoFilingDeadline($this->db);
            $filings = $taxpayerType === 'po' ? $filingDeadlines->periods($supplierId, $today) : array_map(
                static fn (int $year): array => ['year' => $year, 'ends_on' => $year . '-12-31', 'fixed_deadline' => null], [$y - 1, $y]);
            foreach ($filings as $filing) {
                $periodYear = $filing['year'];
                $endsOn = $filing['ends_on'];
                $period = ['year' => $periodYear, 'month' => null, 'quarter' => null];
                $sub = null;
                $subLoaded = false;
                $conditional = false;
                $ways = $filing['fixed_deadline'] !== null ? ['papírově i elektronicky' => $filing['fixed_deadline']]
                    : ['papírově' => DppoFilingDeadline::paper($endsOn), 'elektronicky' => DppoFilingDeadline::electronic($endsOn)];
                if ($filing['fixed_deadline'] === null && self::daysUntil($now, DppoFilingDeadline::extended($endsOn)) >= -3
                    && self::daysUntil($now, $ways['papírově']) <= $maxDaysAhead && $filingDeadlines->isExtended($supplierId, $endsOn)) {
                    $manual = $taxpayerType === 'po' ? $this->manualFilingDeadline($supplierId, $periodYear) : null;
                    $conditional = $manual === null;
                    $ways['s poradcem nebo auditem'] = $manual ?? DppoFilingDeadline::extended($endsOn);
                }
                foreach ($ways as $way => $deadline) {
                    $days = self::daysUntil($now, $deadline);
                    if ($days < -3 || $days > $maxDaysAhead) {
                        continue;
                    }
                    // Obě varianty sdílí stejný archiv (jedno podání za period_year) — vypočti jednou.
                    if (!$subLoaded) {
                        $sub = $this->submittedAt($supplierId, $formCode, $periodYear, null, null);
                        $subLoaded = true;
                    }
                    $items[] = [
                        'type'         => 'income_tax_deadline',
                        'title'        => "Přiznání $taxLabel ($way)",
                        'deadline'     => $deadline,
                        'days'         => $days,
                        'link'         => TaxReportLink::forPeriod('/reports/income-tax', $period),
                        'period'       => $period,
                        'submitted'    => $sub !== null,
                        'submitted_at' => $sub,
                    ] + ($conditional && $way === 's poradcem nebo auditem'
                        ? ['condition' => 'advisor_or_audit', 'condition_link' => '/admin/settings?tab=accounting'] : []);
                }
            }
        }

        // § 94 odst. 1 ZDPH (EPIC VH-07) — přihláška k registraci DPH: do 10
        // pracovních dnů ode dne překročení obratu (znění od 1. 1. 2025). Jen když
        // hlídač § 6 hlásí překročení a firma k dnešku plátcem není (registrací
        // v historii plátcovství položka sama zmizí). U dolního limitu den
        // překročení služba neeviduje → informativní termín = den vzniku
        // plátcovství (1. leden). Bez spodního okna: povinnost nepodáním nezaniká.
        if ($this->vatRegistration !== null && empty($row['is_vat_payer'])) {
            try {
                $reg = $this->vatRegistration->evaluate($supplierId, (int) $now->format('Y'));
                // Obrat LOŇSKA zakládá plátcovství od 1. ledna letoška (§ 6/1) —
                // novoroční reset obratu nesmí termín zhasnout před registrací.
                if (!in_array($reg['status'], ['exceeded_low', 'exceeded_high'], true)) {
                    $prev = $this->vatRegistration->evaluate($supplierId, (int) $now->format('Y') - 1);
                    if (in_array($prev['status'], ['exceeded_low', 'exceeded_high'], true)) {
                        $reg = $prev;
                    }
                }
            } catch (\Throwable) {
                $reg = null;
            }
            if ($reg !== null && $reg['applicable']
                && in_array($reg['status'], ['exceeded_low', 'exceeded_high'], true)
            ) {
                $dl = $this->vatRegistration->applicationDeadline(
                    $reg['crossed_low_on'] ?? null, $reg['becomes_payer_on']
                );
                if ($dl !== null) {
                    $days = self::daysUntil($now, $dl['deadline']);
                    if ($days <= $maxDaysAhead) {
                        $items[] = [
                            'type'      => 'vat_registration_deadline',
                            'title'     => $dl['basis'] === 'statutory'
                                ? 'Přihláška k registraci DPH (§ 94 — 10 pracovních dnů od překročení obratu)'
                                : sprintf('Přihláška k registraci DPH (obrat překročen, plátcem od %s — informativní termín)',
                                    (string) $reg['becomes_payer_on']),
                            'deadline'  => $dl['deadline'],
                            'days'      => $days,
                            'link'      => '/admin/settings',
                            'submitted' => null,
                        ];
                    }
                }
            }
        }

        usort($items, static fn (array $a, array $b) => $a['deadline'] <=> $b['deadline']);
        return $items;
    }

    /**
     * Vrátí dismissals pro daného user (klíčované item_type).
     * Auto-promaže expirované záznamy day/week.
     *
     * @return array<string, array{mode:string, dismissed_until:?string, baseline_ids:?list<int|string>}>
     */
    private function loadDismissals(int $supplierId, ?int $userId): array
    {
        if ($userId === null || $userId <= 0) {
            return [];
        }
        $pdo = $this->db->pdo();
        // Auto-cleanup expired temporary dismissals
        $cleanup = $pdo->prepare(
            "DELETE FROM crm_action_item_dismissals
              WHERE supplier_id = ? AND user_id = ?
                AND mode IN ('day','week')
                AND dismissed_until IS NOT NULL
                AND dismissed_until < NOW()"
        );
        $cleanup->execute([$supplierId, $userId]);

        $stmt = $pdo->prepare(
            "SELECT item_type, mode, dismissed_until, baseline_ids
               FROM crm_action_item_dismissals
              WHERE supplier_id = ? AND user_id = ?"
        );
        $stmt->execute([$supplierId, $userId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $baseline = null;
            if ($row['baseline_ids'] !== null) {
                $decoded = json_decode((string) $row['baseline_ids'], true);
                $baseline = is_array($decoded)
                    ? array_values(array_filter($decoded, static fn (mixed $id): bool => is_int($id) || is_string($id)))
                    : null;
            }
            $out[(string) $row['item_type']] = [
                'mode'            => (string) $row['mode'],
                'dismissed_until' => $row['dismissed_until'] !== null ? (string) $row['dismissed_until'] : null,
                'baseline_ids'    => $baseline,
            ];
        }
        return $out;
    }

    /**
     * Vrací jen ID, která mají být zobrazená.
     * - day/week: pokud dismissed_until je v budoucnosti → []
     * - forever: → []
     * - historical: vrátí ID, která NEJSOU v baseline (= "nová")
     *
     * @template T of int|string
     * @param list<T> $currentIds
     * @param array<string, array{mode:string, dismissed_until:?string, baseline_ids:?list<int|string>}> $dismissals
     * @return list<T>
     */
    private function filterByDismissal(array $currentIds, array $dismissals, string $itemType): array
    {
        if (!isset($dismissals[$itemType])) {
            return $currentIds;
        }
        $d = $dismissals[$itemType];
        $mode = $d['mode'];
        if ($mode === 'day' || $mode === 'week') {
            // dismissed_until v budoucnosti = hide; jinak by byl už vyčištěn loadDismissals
            if ($d['dismissed_until'] !== null && strtotime($d['dismissed_until']) > time()) {
                return [];
            }
            return $currentIds;
        }
        if ($mode === 'forever') {
            return [];
        }
        if ($mode === 'historical') {
            $baseline = $d['baseline_ids'] ?? [];
            $baselineSet = array_flip($baseline);
            return array_values(array_filter($currentIds, static fn (int|string $id): bool => !isset($baselineSet[$id])));
        }
        return $currentIds;
    }

    /**
     * Odkaz na konkrétní nález integrity deníku. `journal_integrity_findings.detail`
     * nese JSON vzorek nálezů (viz migrace 1034) — u JEDINÉHO nálezu z něj složíme
     * deep-link, aby uživatel neskončil na nefiltrovaném seznamu celého deníku.
     *
     * Volba parametru je daná typem nálezu:
     *   - `entry_id` (preferováno — Journal.vue rovnou rozbalí detail zápisu). Chybí
     *     u `booked_without_entry`, kde zápis z definice neexistuje.
     *   - `source_type` + `source_id` jako fallback. NEPOUŽITELNÉ u `orphan_entry`,
     *     kde `source_id` ukazuje na neexistující doklad — tam ale `entry_id` je.
     *
     * U VÍC nálezů `amount_mismatch` míří odkaz na filtr `?integrity=amount_mismatch`
     * (JournalAction si seznam zápisů dopočítá naživo) — deník umí filtrovat jen na
     * jedno ID, takže bez toho uživatel skončil na nefiltrovaném seznamu a neměl jak
     * zjistit, které zápisy nesedí. Ostatní typy takový filtr zatím nemají a padají
     * na nefiltrovaný deník jako dřív.
     */
    private function journalIntegrityLink(int $count, mixed $detailJson, string $findingType = ''): string
    {
        $base = '/accounting/journal';
        if ($count > 1 && $findingType === JournalIntegrityService::TYPE_AMOUNT_MISMATCH) {
            return $base . '?integrity=' . JournalIntegrityService::TYPE_AMOUNT_MISMATCH;
        }
        if ($count !== 1 || !is_string($detailJson) || $detailJson === '') {
            return $base;
        }
        $sample = json_decode($detailJson, true);
        if (!is_array($sample) || !isset($sample[0]) || !is_array($sample[0])) {
            return $base;
        }
        $first = $sample[0];
        $entryId = (int) ($first['entry_id'] ?? 0);
        if ($entryId > 0) {
            return $base . '?entry_id=' . $entryId;
        }
        $sourceType = (string) ($first['source_type'] ?? '');
        $sourceId   = (int) ($first['source_id'] ?? 0);
        if ($sourceId > 0 && in_array($sourceType, ['invoice', 'purchase_invoice'], true)) {
            return $base . '?source_type=' . $sourceType . '&source_id=' . $sourceId;
        }
        return $base;
    }

    /**
     * True pro trvalé nebo aktivní dočasné skrytí. Karty bez identifikátoru výskytu
     * zachovávají původní chování, kdy je historical skryje trvale.
     */
    private function isFullyDismissed(array $dismissals, string $itemType, bool $historicalAsForever = true): bool
    {
        if (!isset($dismissals[$itemType])) {
            return false;
        }
        $d = $dismissals[$itemType];
        if ($d['mode'] === 'forever' || ($historicalAsForever && $d['mode'] === 'historical')) {
            return true;
        }
        if (($d['mode'] === 'day' || $d['mode'] === 'week')
            && $d['dismissed_until'] !== null
            && strtotime($d['dismissed_until']) > time()) {
            return true;
        }
        return false;
    }

    /**
     * Typy karet, které smí uživatel skrýt.
     *
     * ⚠️ Musí obsahovat KAŽDÝ typ, který feed vydá bez `'dismissible' => false`.
     * Widget nabídne nabídku skrytí právě takovým kartám, takže typ, který tu
     * chybí, se v UI skrýt nabídne a volání skončí chybou „Invalid item_type".
     * Dynamické typy s ID (`bank_sync_error_<id>`, `bank_statement_processing_<id>`)
     * se skrývat nedají a jsou proto označené `dismissible => false`.
     */
    /** Kolik dní před koncem platnosti pokladního certifikátu EET upozorňovat. */
    private const EET_CERTIFICATE_NOTICE_DAYS = 30;

    /**
     * Upozornění na konec platnosti pokladního certifikátu EET. Jen u firmy se zapnutou
     * evidencí a jen pro certifikát jejího prostředí; rozhoduje nejdéle platný aktivní
     * certifikát, takže po nahrání nového upozornění samo zmizí. CA EET doporučuje
     * požádat o nový certifikát 2 až 3 týdny předem.
     *
     * @return array<string,mixed>|null
     */
    public function eetCertificateExpiryItem(int $supplierId, \DateTimeImmutable $now): ?array
    {
        if (!$this->db->hasTable('eet_settings') || !$this->db->hasTable('eet_certificates')) {
            return null;
        }
        $pdo = $this->db->pdo();
        $settings = $pdo->prepare('SELECT enabled, environment FROM eet_settings WHERE supplier_id = ?');
        $settings->execute([$supplierId]);
        $row = $settings->fetch(\PDO::FETCH_ASSOC) ?: [];
        if (empty($row['enabled'])) {
            return null;
        }
        $environment = (string) $row['environment'];

        $cert = $pdo->prepare(
            "SELECT MAX(not_after) FROM eet_certificates
              WHERE supplier_id = ? AND environment = ? AND status = 'active'"
        );
        $cert->execute([$supplierId, $environment]);
        $notAfter = $cert->fetchColumn();
        if ($notAfter === false || $notAfter === null) {
            return null;
        }
        $expiresAt = new \DateTimeImmutable((string) $notAfter);
        $seconds = $expiresAt->getTimestamp() - $now->getTimestamp();
        $days = (int) floor($seconds / 86400);
        if ($days >= self::EET_CERTIFICATE_NOTICE_DAYS) {
            return null;
        }
        $label = $environment === 'playground' ? ' (playground)' : '';

        return [
            'type'     => 'eet_certificate_expiry',
            'severity' => $days < 7 ? 'high' : 'medium',
            'title'    => $seconds <= 0
                ? sprintf('Pokladní certifikát EET%s vypršel %s', $label, $expiresAt->format('j. n. Y'))
                : sprintf('Pokladní certifikát EET%s platí do %s', $label, $expiresAt->format('j. n. Y')),
            'hint'     => $seconds <= 0
                ? 'Bez platného certifikátu se tržby neodešlou. V MOJE eet požádejte o nový certifikát a nahrajte ho v Nastavení EET.'
                : 'V MOJE eet požádejte o nový certifikát (doporučeno 2 až 3 týdny předem) a nahrajte ho v Nastavení EET.',
            'link'     => '/eet/settings',
            'days'     => max($days, 0),
        ];
    }

    /**
     * Nerozhodnuté bezpečné návrhy z posledního dokončeného běhu asistenta nastavení
     * (pravidla z dlouhodobě shodného účtování). Po schválení nebo odmítnutí zmizí.
     *
     * @return array<string,mixed>|null
     */
    public function accountingSetupProposalsItem(int $supplierId): ?array
    {
        if (!$this->db->hasTable('accounting_setup_runs')) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT r.id,
                    (SELECT COUNT(*) FROM accounting_setup_proposals p
                      WHERE p.supplier_id = r.supplier_id AND p.run_id = r.id
                        AND p.decision = 'pending' AND p.is_safe = 1) safe_count
               FROM accounting_setup_runs r
              WHERE r.supplier_id = ? AND r.completed_at IS NOT NULL
              ORDER BY r.id DESC LIMIT 1"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $count = is_array($row) ? (int) $row['safe_count'] : 0;
        if ($count === 0) {
            return null;
        }
        $noun = $count === 1 ? 'pravidlo' : ($count < 5 ? 'pravidla' : 'pravidel');
        return [
            'type'     => 'accounting_setup_proposals',
            'severity' => 'low',
            'title'    => sprintf('Asistent nastavení navrhuje %d %s účtování', $count, $noun),
            'hint'     => 'Pravidla vycházejí z dokladů, které jste dlouhodobě účtovali stejně. Po kontrole a schválení se další doklady předkontují samy.',
            'link'     => '/accounting/setup-assistant',
            'days'     => null,
        ];
    }

    /** Okno upozornění na přihlášení k EET OFF (dní před lhůtou). */
    private const EET_OFF_NOTICE_DAYS = 45;

    /**
     * Upozornění na lhůtu pro přihlášení k režimu EET OFF (přirážka k paušální záloze
     * místo evidence tržeb). Režim je jen pro fyzické osoby v 1. pásmu paušálního
     * režimu; oznámení se podává do 10. dne zdaňovacího období (posun na pracovní den)
     * a po lhůtě je neúčinné, proto se po termínu už neukazuje. Firma, která tržby
     * eviduje (zapnutá evidence ve standardním režimu) nebo je z evidence vyňatá,
     * upozornění nedostane.
     *
     * @return array<string,mixed>|null
     */
    public function eetOffDeadlineItem(int $supplierId, \DateTimeImmutable $now): ?array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT taxpayer_type, flat_tax_band FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        if (($row['taxpayer_type'] ?? '') !== 'fo' || ($row['flat_tax_band'] ?? 'none') !== 'band1') {
            return null;
        }

        if ($this->db->hasTable('eet_settings')) {
            $eet = $pdo->prepare('SELECT enabled, regime FROM eet_settings WHERE supplier_id = ?');
            $eet->execute([$supplierId]);
            $settings = $eet->fetch(\PDO::FETCH_ASSOC) ?: [];
            $regime = (string) ($settings['regime'] ?? 'standard');
            if ($regime === 'exempt' || ($regime === 'standard' && !empty($settings['enabled']))) {
                return null;
            }
        }

        $today = new \DateTimeImmutable($now->format('Y-m-d'));
        $year = (int) $today->format('Y');
        $deadline = CzechWorkingDays::shiftToWorkingDay(new \DateTimeImmutable(sprintf('%04d-01-10', $year)));
        if ($today > $deadline) {
            $year++;
            $deadline = CzechWorkingDays::shiftToWorkingDay(new \DateTimeImmutable(sprintf('%04d-01-10', $year)));
        }
        $days = (int) $today->diff($deadline)->format('%r%a');
        if ($days < 0 || $days > self::EET_OFF_NOTICE_DAYS) {
            return null;
        }

        return [
            'type'     => 'eet_off_deadline',
            'severity' => $days <= 7 ? 'high' : 'medium',
            'title'    => sprintf('EET OFF na rok %d: oznámení do %s', $year, $deadline->format('j. n. Y')),
            'hint'     => 'Místo evidence tržeb se lze přihlásit k přirážce 1 400 Kč měsíčně k paušální záloze '
                . '(1. pásmo paušálu, loňské příjmy do 1 mil. Kč). Oznámení se podává finančnímu úřadu, '
                . 'pozdější podání je neúčinné. Pokud EET OFF nechcete nebo tržby evidovat nemusíte, upozornění skryjte.',
            'link'     => '/eet/settings',
            'days'     => $days,
        ];
    }

    public const DISMISSIBLE_ITEM_TYPES = [
        'overdue_invoices', 'bank_unmatched', 'recurring_due', 'recurring_vat_review', 'overdue_payables',
        'purchase_drafts', 'unbooked_documents', 'journal_integrity', 'tax_deadline', 'kh_deadline',
        'shv_deadline', 'churn_risk', 'dppo_balance_due', 'tax_advance_due',
        'purchase_approvals_pending', 'purchase_approvals_rejected', 'bank_notice_unprocessed', 'pwa_install',
        'license', 'proforma_awaiting_document', 'accounting_period_missing', 'jmhz_unsent', 'vat_payment',
        'eet_off_deadline', 'eet_certificate_expiry', 'accounting_setup_proposals',
    ];

    /**
     * Uloží dismissal pro user + item_type.
     * Mode 'historical' → snapshotuje aktuální set ID daného typu.
     * Mode 'day' / 'week' → spočítá dismissed_until.
     * Mode 'forever' → dismissed_until = NULL.
     */
    public function dismissActionItem(int $supplierId, int $userId, string $itemType, string $mode): void
    {
        $validModes = ['day', 'week', 'forever', 'historical'];
        if (!in_array($itemType, self::DISMISSIBLE_ITEM_TYPES, true)) {
            throw new \InvalidArgumentException("Invalid item_type: {$itemType}");
        }
        if (!in_array($mode, $validModes, true)) {
            throw new \InvalidArgumentException("Invalid mode: {$mode}");
        }

        $dismissedUntil = null;
        if ($mode === 'day') {
            $dismissedUntil = (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s');
        } elseif ($mode === 'week') {
            $dismissedUntil = (new \DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');
        }

        $baselineJson = null;
        if ($mode === 'historical') {
            $ids = $this->snapshotCurrentIds($supplierId, $itemType);
            $baselineJson = json_encode($ids, JSON_THROW_ON_ERROR);
        }

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "INSERT INTO crm_action_item_dismissals
                (supplier_id, user_id, item_type, mode, dismissed_until, baseline_ids)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                mode = VALUES(mode),
                dismissed_until = VALUES(dismissed_until),
                baseline_ids = VALUES(baseline_ids),
                created_at = CURRENT_TIMESTAMP"
        );
        $stmt->execute([$supplierId, $userId, $itemType, $mode, $dismissedUntil, $baselineJson]);
    }

    /**
     * Smaže dismissal pro user + item_type (restore notification).
     */
    public function restoreActionItem(int $supplierId, int $userId, string $itemType): void
    {
        $stmt = $this->db->pdo()->prepare(
            "DELETE FROM crm_action_item_dismissals
              WHERE supplier_id = ? AND user_id = ? AND item_type = ?"
        );
        $stmt->execute([$supplierId, $userId, $itemType]);
    }

    /**
     * Smaže VŠECHNY dismissals pro user — full restore.
     */
    public function restoreAllActionItems(int $supplierId, int $userId): int
    {
        $stmt = $this->db->pdo()->prepare(
            "DELETE FROM crm_action_item_dismissals WHERE supplier_id = ? AND user_id = ?"
        );
        $stmt->execute([$supplierId, $userId]);
        return $stmt->rowCount();
    }

    /**
     * Vrátí počet aktivních dismissals pro user (pro UI: zobrazit "obnovit X skrytých").
     */
    public function dismissedCount(int $supplierId, int $userId): int
    {
        // Auto-cleanup expirovaných day/week
        $this->db->pdo()->prepare(
            "DELETE FROM crm_action_item_dismissals
              WHERE supplier_id = ? AND user_id = ?
                AND mode IN ('day','week') AND dismissed_until IS NOT NULL AND dismissed_until < NOW()"
        )->execute([$supplierId, $userId]);
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM crm_action_item_dismissals WHERE supplier_id = ? AND user_id = ?"
        );
        $stmt->execute([$supplierId, $userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return list<int|string>
     */
    private function snapshotCurrentIds(int $supplierId, string $itemType): array
    {
        $pdo = $this->db->pdo();
        $now = new \DateTimeImmutable();
        $today = $now->format('Y-m-d');
        switch ($itemType) {
            case 'overdue_invoices':
                $overdueOperator = $this->overduePolicy->comparisonOperator();
                // Musí přesně zrcadlit dotaz v actionItems() (vč. nespárovaných proforem),
                // jinak by se po „historická" dismiss vynořily proformy jako „nové".
                $stmt = $pdo->prepare(
                    "SELECT i.id FROM invoices i
                      WHERE i.supplier_id = ?
                        AND i.status IN ('issued','sent','reminded')
                        AND i.due_date {$overdueOperator} CURDATE()
                        AND (i.invoice_type != 'proforma'
                             OR NOT " . AdvanceSettledSql::proforma('i') . ")
                        AND (i.invoice_type NOT IN ('rent_calendar','advance_calendar') AND (i.invoice_type NOT IN ('invoice','proforma','tax_document') OR i.amount_to_pay - i.paid_total > 0))
                        AND " . RetentionSql::overdueGuard('i', $overdueOperator)
                );
                $stmt->execute([$supplierId]);
                break;
            case 'bank_unmatched':
                $stmt = $pdo->prepare(
                    "SELECT bt.id FROM bank_transactions bt
                       JOIN bank_statements bs ON bs.id = bt.statement_id
                      WHERE bt.match_status = 'unmatched'
                        AND " . \MyInvoice\Service\Bank\BankNoticeLifecycle::activeSql('bt') . "
                        AND bt.amount > 0
                        AND bt.posted_at >= DATE_SUB(?, INTERVAL 90 DAY)
                        AND NOT " . \MyInvoice\Service\Bank\NonInvoiceBankTransactionScope::sql((int) $supplierId, 'bt.id') . "
                        AND " . \MyInvoice\Repository\BankStatementOwnershipResolver::sql()
                );
                // SEC-01: shodný scope jako v buildFeed() — jinak by drill-down
                // ukázal transakce, které agregace nezapočítala.
                $stmt->execute(array_merge(
                    [$today],
                    \MyInvoice\Repository\BankStatementOwnershipResolver::params($supplierId),
                ));
                break;
            case 'recurring_due':
                $stmt = $pdo->prepare(
                    "SELECT id FROM recurring_invoice_templates
                      WHERE supplier_id = ?
                        AND (end_date IS NULL OR end_date >= ?)
                        AND next_run_date IS NOT NULL
                        AND next_run_date <= DATE_ADD(?, INTERVAL 3 DAY)
                        AND next_run_date >= ?"
                );
                $stmt->execute([$supplierId, $today, $today, $today]);
                break;
            case 'overdue_payables':
                $overdueOperator = $this->overduePolicy->comparisonOperator();
                // Zrcadlí actionItems() i seznam /purchase-invoices?overdue=1.
                $stmt = $pdo->prepare(
                    "SELECT pi.id FROM purchase_invoices pi
                      WHERE pi.supplier_id = ?
                        AND pi.status IN ('received','booked')" . PayablePredicate::excludeAdvanceVatDocument()
                        . PayablePredicate::excludeFullySettled() . "
                        AND pi.due_date {$overdueOperator} CURDATE()"
                );
                $stmt->execute([$supplierId]);
                break;
            case 'purchase_drafts':
                $stmt = $pdo->prepare(
                    "SELECT id FROM purchase_invoices WHERE supplier_id = ? AND status = 'draft' AND approval_status <> 'pending'"
                );
                $stmt->execute([$supplierId]);
                break;
            case 'recurring_vat_review':
                return (new \MyInvoice\Repository\RecurringTemplateRepository($this->db))->vatReviewIds($supplierId);
            case 'purchase_approvals_rejected':
                return (new \MyInvoice\Repository\PurchaseInvoiceApprovalRepository($this->db))->rejectedInvoiceIds($supplierId);
            case 'churn_risk':
                return $this->churnActionClientIds($supplierId, $today);
            case 'bank_notice_unprocessed':
                return $this->unprocessedBankNoticeIds($supplierId, $today);
            case 'proforma_awaiting_document':
                return array_keys($this->proformasAwaitingDocument($supplierId));
            case 'jmhz_unsent':
                return $this->unsentJmhzIds($supplierId);
            case 'vat_payment':
                return array_keys($this->vatPaymentItemsBySubmission($supplierId, $now));
            case 'accounting_period_missing':
                $occurrence = $this->keepsJournal()
                    ? self::accountingPeriodOccurrence((new AccountingPeriodHealthService($this->db))->diagnose($supplierId, $today))
                    : null;
                return $occurrence === null ? [] : [$occurrence];
            case 'license':
                $warning = $this->licenseWarning($now);
                return $warning === null ? [] : [$warning['occurrence']];
            case 'tax_deadline':
            case 'kh_deadline':
            case 'shv_deadline':
                return []; // date-based, žádné ID
            default:
                return [];
        }
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Avíza za posledních 180 dnů, která parser nepřečetl (`parse_failed`). Starší
     * zprávu, kterou nikdo půl roku neřešil, už položka nenabízí.
     *
     * @return list<int>
     */
    private function unprocessedBankNoticeIds(int $supplierId, string $today): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM bank_email_processed_messages
              WHERE supplier_id = ?
                AND status = 'parse_failed'
                AND message_date >= DATE_SUB(?, INTERVAL 180 DAY)
              ORDER BY id DESC"
        );
        $stmt->execute([$supplierId, $today]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Cash flow forecast — predicted in/out per week dopředu.
     *
     * @return array{
     *   currency: string,
     *   weeks: list<array{week_start:string, week_end:string, in:float, out:float, net:float, running:float}>,
     *   total_in: float, total_out: float, total_net: float
     * }
     */
    public function cashFlowForecast(int $supplierId, int $weeksAhead = 4, string $currency = 'CZK', bool $includeDrafts = false): array
    {
        $pdo = $this->db->pdo();
        $today = new \DateTimeImmutable('today');

        // Hranice týdenních bucketů — identická logika jako dřív: 1. týden začíná
        // dneškem (ne pondělím), další týdny Po–Ne. Buckety jsou souvislé (konec
        // týdne + 1 den = začátek dalšího), takže každé due_date padne právě do jednoho.
        $bounds = [];
        for ($w = 0; $w < $weeksAhead; $w++) {
            $weekStart = $today->modify("+{$w} weeks")->modify('Monday this week');
            if ($w === 0) {
                $weekStart = $today;
            }
            $weekEnd = $weekStart->modify('Sunday this week');
            if ($w === 0 && $weekEnd < $weekStart) {
                $weekEnd = $weekStart->modify('+6 days');
            }
            $bounds[] = [$weekStart, $weekEnd];
        }

        if ($bounds === []) {
            return [
                'currency'  => $currency,
                'weeks'     => [],
                'total_in'  => 0.0,
                'total_out' => 0.0,
                'total_net' => 0.0,
            ];
        }

        $globalStart = $bounds[0][0]->format('Y-m-d');
        $globalEnd   = $bounds[count($bounds) - 1][1]->format('Y-m-d');

        // CASE mapující due_date na index bucketu (vzor SummaryAction::dueBuckets) —
        // jeden GROUP BY dotaz na stranu místo 2×weeksAhead dotazů v PHP smyčce.
        $buildCase = static function (string $alias) use ($bounds): string {
            $sql = '';
            foreach (array_keys($bounds) as $idx) {
                $sql .= " WHEN {$alias}.due_date BETWEEN ? AND ? THEN {$idx}";
            }
            return $sql;
        };
        $caseParams = [];
        foreach ($bounds as [$s, $e]) {
            $caseParams[] = $s->format('Y-m-d');
            $caseParams[] = $e->format('Y-m-d');
        }

        // In: nezaplacené vystavené faktury s due_date v okně — očekávané inkaso =
        // zbývající částka (amount_to_pay - paid_total): částečné úhrady i odpočty
        // záloh už dorazily, podruhé nepřitečou (#89).
        // Pozastávka přiteče až k vlastní splatnosti ({@see RetentionSql::trancheJoin()}).
        $trancheDue = RetentionSql::trancheDueDate('i');
        $inStmt = $pdo->prepare(
            "SELECT CASE" . str_replace('i.due_date', $trancheDue, $buildCase('i')) . " END AS bucket,
                    SUM(" . RetentionSql::trancheOutstanding('i') . ") AS amt
               FROM invoices i" . RetentionSql::trancheJoin('i') . "
          LEFT JOIN currencies c ON c.id = i.currency_id
              WHERE i.supplier_id = ?
                AND i.status IN ('issued', 'sent', 'reminded')
                AND i.invoice_type NOT IN ('proforma','rent_calendar','advance_calendar')
                AND (i.invoice_type NOT IN ('invoice','tax_document') OR i.amount_to_pay - i.paid_total > 0)
                AND " . RetentionSql::trancheOpen('i') . "
                AND {$trancheDue} BETWEEN ? AND ?
                AND COALESCE(c.code, 'CZK') = ?
           GROUP BY bucket"
        );
        $inStmt->execute([...$caseParams, $supplierId, $globalStart, $globalEnd, $currency]);
        $inByBucket = [];
        foreach ($inStmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if ($r['bucket'] === null) continue;
            $inByBucket[(int) $r['bucket']] = (float) $r['amt'];
        }

        $draftByBucket = [];
        $unscheduledDraftCount = 0;
        if ($includeDrafts) {
            // Pouze uložené částky konceptů; ruční přenos z výkazů se zde neopakuje.
            $draftStmt = $pdo->prepare(
                "SELECT CASE{$buildCase('i')} END AS bucket,
                        SUM(i.amount_to_pay - i.paid_total) AS amt
                   FROM invoices i
              LEFT JOIN currencies c ON c.id = i.currency_id
                  WHERE i.supplier_id = ? AND " . DraftCashFlow::eligibleSql() . "
                    AND i.due_date BETWEEN ? AND ?
                    AND COALESCE(c.code, 'CZK') = ?
               GROUP BY bucket"
            );
            $draftStmt->execute([...$caseParams, $supplierId, $globalStart, $globalEnd, $currency]);
            foreach ($draftStmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if ($row['bucket'] !== null) $draftByBucket[(int) $row['bucket']] = (float) $row['amt'];
            }
            $unscheduled = $pdo->prepare(
                "SELECT COUNT(*) FROM invoices i
              LEFT JOIN currencies c ON c.id = i.currency_id
                  WHERE i.supplier_id = ? AND " . DraftCashFlow::eligibleSql() . "
                    AND (i.due_date IS NULL OR i.due_date < ?)
                    AND COALESCE(c.code, 'CZK') = ?"
            );
            $unscheduled->execute([$supplierId, $globalStart, $currency]);
            $unscheduledDraftCount = (int) $unscheduled->fetchColumn();
        }

        // Out: nezaplacené přijaté faktury s due_date v okně.
        $outStmt = $pdo->prepare(
            "SELECT CASE{$buildCase('pi')} END AS bucket,
                    SUM(GREATEST(" . PayablePredicate::remainingExpression('pi') . ", 0)) AS amt
               FROM purchase_invoices pi
          LEFT JOIN currencies c ON c.id = pi.currency_id
              WHERE pi.supplier_id = ?
                AND pi.status IN ('received', 'booked')" . PayablePredicate::excludeAdvanceVatDocument()
                . PayablePredicate::excludeFullySettled() . "
                AND pi.due_date BETWEEN ? AND ?
                AND COALESCE(c.code, 'CZK') = ?
           GROUP BY bucket"
        );
        $outStmt->execute([...$caseParams, $supplierId, $globalStart, $globalEnd, $currency]);
        $outByBucket = [];
        foreach ($outStmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if ($r['bucket'] === null) continue;
            $outByBucket[(int) $r['bucket']] = (float) $r['amt'];
        }

        $procurementOut = [];
        foreach ((new ProcurementReport($this->db))->forecast($supplierId, $globalStart, $globalEnd, $currency) as $item) {
            foreach ($bounds as $idx => [$start, $end]) {
                if ($item['due_date'] < $start->format('Y-m-d') || $item['due_date'] > $end->format('Y-m-d')) continue;
                $procurementOut[$idx] = ($procurementOut[$idx] ?? 0.0) + (float)$item['amount'];
                $outByBucket[$idx] = ($outByBucket[$idx] ?? 0.0) + (float)$item['amount'];
                break;
            }
        }

        foreach ((new OtherItemForecastService($this->db))->dueBetween($supplierId, $globalStart, $globalEnd, $currency) as $item) {
            foreach ($bounds as $idx => [$start, $end]) {
                if ($item['due_on'] < $start->format('Y-m-d') || $item['due_on'] > $end->format('Y-m-d')) continue;
                if ($item['side'] === 'receivable') $inByBucket[$idx] = ($inByBucket[$idx] ?? 0.0) + $item['remaining'];
                else $outByBucket[$idx] = ($outByBucket[$idx] ?? 0.0) + $item['remaining'];
                break;
            }
        }

        $weeks = [];
        $running = 0.0;
        $totalIn = 0.0;
        $totalOut = 0.0;
        foreach ($bounds as $idx => [$weekStart, $weekEnd]) {
            $in  = $inByBucket[$idx]  ?? 0.0;
            $out = $outByBucket[$idx] ?? 0.0;
            $net = $in - $out;
            $running += $net;
            $totalIn += $in;
            $totalOut += $out;

            $weeks[] = [
                'week_start' => $weekStart->format('Y-m-d'),
                'week_end'   => $weekEnd->format('Y-m-d'),
                'in'         => round($in, 2),
                'out'        => round($out, 2),
                'net'        => round($net, 2),
                'running'    => round($running, 2),
            ];
        }

        $forecast = [
            'currency'  => $currency,
            'weeks'     => $weeks,
            'total_in'  => round($totalIn, 2),
            'total_out' => round($totalOut, 2),
            'total_net' => round($totalIn - $totalOut, 2),
        ];
        if ($procurementOut) {
            $forecast['total_procurement_out'] = round(array_sum($procurementOut), 2);
            foreach ($procurementOut as $idx => $amount) $forecast['weeks'][$idx]['procurement_out'] = round($amount, 2);
        }
        if ($includeDrafts) {
            foreach ($forecast['weeks'] as $idx => &$week) {
                $week['draft_in'] = round($draftByBucket[$idx] ?? 0.0, 2);
            }
            unset($week);
            $forecast['total_draft_in'] = round(array_sum($draftByBucket), 2);
            $forecast['unscheduled_draft_count'] = $unscheduledDraftCount;
        }
        return DraftCashFlow::withOutlook($forecast);
    }

    /**
     * Late payment risk score per klient — kdo platí pozdě.
     *
     * Score 0-100:
     *   0 = nikdy late
     *   100 = vždy late, dlouho
     *
     * Formula: late_rate * 50 + min(50, avg_days_late) → cap 100
     *
     * @return list<array{
     *   client_id:int, company_name:string, total_paid:int, late_count:int,
     *   late_rate:float, avg_days_late:float, score:int, risk_level:string
     * }>
     */
    public function lateRisk(int $supplierId, int $limit = 10): array
    {
        $stmt = $this->db->pdo()->prepare(
            "WITH paid_invoices AS (
                SELECT i.client_id,
                       i.due_date,
                       i.paid_at,
                       DATEDIFF(i.paid_at, " . RetentionSql::finalDueDate('i') . ") AS days_late
                  FROM invoices i
                 WHERE i.supplier_id = ?
                   AND i.status = 'paid'
                   AND i.paid_at IS NOT NULL
                   AND " . RetentionSql::finalDueDate('i') . " IS NOT NULL
                   AND i.invoice_type NOT IN ('proforma','rent_calendar','advance_calendar')
              )
              SELECT pi.client_id,
                     c.company_name,
                     COUNT(*) AS total_paid,
                     SUM(CASE WHEN pi.days_late > 0 THEN 1 ELSE 0 END) AS late_count,
                     AVG(CASE WHEN pi.days_late > 0 THEN pi.days_late ELSE NULL END) AS avg_days_late
                FROM paid_invoices pi
                JOIN clients c ON c.id = pi.client_id
            GROUP BY pi.client_id, c.company_name
              HAVING total_paid >= 2
            ORDER BY (SUM(CASE WHEN pi.days_late > 0 THEN 1 ELSE 0 END) / COUNT(*)) DESC,
                     avg_days_late DESC
              LIMIT ?"
        );
        $stmt->execute([$supplierId, $limit]);
        return array_map(function ($r) {
            $totalPaid = (int) $r['total_paid'];
            $lateCount = (int) $r['late_count'];
            $lateRate = $totalPaid > 0 ? ($lateCount / $totalPaid) : 0.0;
            $avgDaysLate = $r['avg_days_late'] !== null ? (float) $r['avg_days_late'] : 0.0;
            $score = (int) min(100, $lateRate * 50 + min(50, $avgDaysLate));
            $riskLevel = $score >= 50 ? 'high' : ($score >= 20 ? 'medium' : 'low');
            return [
                'client_id'     => (int) $r['client_id'],
                'company_name'  => (string) $r['company_name'],
                'total_paid'    => $totalPaid,
                'late_count'    => $lateCount,
                'late_rate'     => round($lateRate, 3),
                'avg_days_late' => round($avgDaysLate, 1),
                'score'         => $score,
                'risk_level'    => $riskLevel,
            ];
        }, $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Reminder effectiveness — funnel jaké % faktur platí po 1./2./3. upomínce.
     *
     * @return array{
     *   total_paid: int,
     *   no_reminder: int,        — zaplaceno bez upomínky
     *   after_first: int,        — zaplaceno po 1. upomínce
     *   after_second: int,       — po 2. (eskalovaně)
     *   after_third_plus: int,   — po 3+ (vážně problémové)
     *   never_paid: int,         — odeslané upomínky, ale dosud nezaplaceno
     *   avg_reminders_to_paid: float
     * }
     */
    public function reminderEffectiveness(int $supplierId, int $monthsBack = 12): array
    {
        $start = (new \DateTimeImmutable())->modify("-{$monthsBack} months")->format('Y-m-d');
        $pdo = $this->db->pdo();

        // Count reminders per invoice (z `invoices.reminder_count` denorm sloupce)
        $stmt = $pdo->prepare(
            "SELECT i.id AS invoice_id,
                    i.status,
                    COALESCE(i.reminder_count, 0) AS reminder_count
               FROM invoices i
              WHERE i.supplier_id = ?
                AND i.status IN ('paid', 'sent', 'reminded')
                -- tax_document je auto-paid bez upomínek — do statistiky účinnosti nepatří
                AND i.invoice_type NOT IN ('proforma', 'tax_document','rent_calendar','advance_calendar')
                AND i.issue_date >= ?"
        );
        $stmt->execute([$supplierId, $start]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $result = [
            'total_paid' => 0, 'no_reminder' => 0, 'after_first' => 0,
            'after_second' => 0, 'after_third_plus' => 0, 'never_paid' => 0,
        ];
        $reminderCountSumPaid = 0;
        foreach ($rows as $r) {
            $cnt = (int) $r['reminder_count'];
            if ($r['status'] === 'paid') {
                $result['total_paid']++;
                $reminderCountSumPaid += $cnt;
                if ($cnt === 0) $result['no_reminder']++;
                elseif ($cnt === 1) $result['after_first']++;
                elseif ($cnt === 2) $result['after_second']++;
                else $result['after_third_plus']++;
            } elseif ($cnt > 0) {
                $result['never_paid']++;
            }
        }
        $result['avg_reminders_to_paid'] = $result['total_paid'] > 0
            ? round($reminderCountSumPaid / $result['total_paid'], 2)
            : 0.0;

        return $result;
    }

    /**
     * Invoice → paid time histogram — distribuce (paid_at - issue_date) v dnech.
     *
     * Buckets: 0-7, 8-14, 15-30, 31-60, 61+
     *
     * @return array{
     *   buckets: list<array{label:string, count:int, percent:float, min:int, max:?int}>,
     *   total_invoices: int,
     *   median_days: ?int,
     *   p90_days: ?int
     * }
     */
    public function paymentTimeHistogram(int $supplierId, int $monthsBack = 12): array
    {
        $start = (new \DateTimeImmutable())->modify("-{$monthsBack} months")->format('Y-m-d');
        $stmt = $this->db->pdo()->prepare(
            "SELECT DATEDIFF(paid_at, issue_date) AS days
               FROM invoices
              WHERE supplier_id = ?
                AND status = 'paid'
                AND paid_at IS NOT NULL
                AND invoice_type NOT IN ('proforma','rent_calendar','advance_calendar')
                AND issue_date >= ?
                AND paid_at >= issue_date"
        );
        $stmt->execute([$supplierId, $start]);
        $days = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $total = count($days);
        if ($total === 0) {
            return ['buckets' => [], 'total_invoices' => 0, 'median_days' => null, 'p90_days' => null];
        }

        $buckets = [
            ['label' => '0–7 dní', 'min' => 0, 'max' => 7, 'count' => 0],
            ['label' => '8–14 dní', 'min' => 8, 'max' => 14, 'count' => 0],
            ['label' => '15–30 dní', 'min' => 15, 'max' => 30, 'count' => 0],
            ['label' => '31–60 dní', 'min' => 31, 'max' => 60, 'count' => 0],
            ['label' => '61+ dní', 'min' => 61, 'max' => null, 'count' => 0],
        ];
        foreach ($days as $d) {
            foreach ($buckets as $i => $b) {
                if ($d >= $b['min'] && ($b['max'] === null || $d <= $b['max'])) {
                    $buckets[$i]['count']++;
                    break;
                }
            }
        }
        foreach ($buckets as $i => $b) {
            $buckets[$i]['percent'] = round(($b['count'] / $total) * 100, 1);
        }

        sort($days);
        $medianIdx = (int) floor($total / 2);
        $p90Idx = (int) floor($total * 0.9);
        return [
            'buckets'        => $buckets,
            'total_invoices' => $total,
            'median_days'    => $days[$medianIdx] ?? null,
            'p90_days'       => $days[$p90Idx] ?? null,
        ];
    }
}
