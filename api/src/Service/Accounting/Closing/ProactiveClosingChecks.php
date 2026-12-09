<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Vat\VatStatusService;
use PDO;

/**
 * Proaktivní kontroly měsíční kontroly a uzávěrky: věci, které účetní v datech po převodu
 * dělala ručně a které jde hlídat z deníku a dokladů. Každá kontrola vrací tvar
 * `{key, severity, ok, value}` jako ostatní kontroly {@see ClosingService::buildChecks()};
 * nálezy nesou `doc_type`/`doc_id` nebo `account_id`, takže je sdílený renderer prokliká
 * na doklad, zápis deníku nebo kartu účtu.
 *
 * Všechny kontroly jen čtou. Dotazy začínají firmou a jdou po indexech deníku
 * (`ix_jel_closing_by_account`, `idx_je_supplier_entry_date`, `idx_je_supplier_source`)
 * a přijatých faktur (`uq_pi_vendor_invoice`, `idx_pi_tax_date`).
 */
final class ProactiveClosingChecks
{
    /** Průběžné účty, které mají být ke konci měsíce vyrovnané. */
    public const CLEARING_PREFIXES = ['261', '395', '349'];
    /** Účty časového rozlišení, které má vést agenda Časové rozlišení. */
    public const ACCRUAL_PREFIXES = ['381', '383', '384', '385'];
    /** Kolik faktur dodavatele musí být v historii, aby šlo mluvit o obvyklém účtu. */
    private const USUAL_ACCOUNT_MIN_INVOICES = 3;
    /** Podíl faktur na obvyklém účtu (80 %), od kterého je jiný účet odchylka. */
    private const USUAL_ACCOUNT_SHARE = 0.8;
    /** Jak daleko od sebe smí být vystavené dvě faktury, aby šlo o duplicitu. */
    private const DUPLICATE_DAYS = 15;
    /** Párování průběžného účtu s rozdílem: odchylka částek (5 %) a vzdálenost ve dnech. */
    private const NEAR_MATCH_SHARE = 0.05;
    private const NEAR_MATCH_DAYS = 31;

    public function __construct(private readonly Connection $db) {}

    /**
     * Nevyrovnané průběžné účty 261, 395 a 349 k datu s rozpisem: zápisy, které se
     * v období nespárovaly s opačným pohybem stejné částky. Zápisy se nejdřív sečtou
     * na zápis (převod 261 v jednom zápisu se vyruší sám), pak se páruje MD × D stejné
     * částky od nejbližšího data. Zbytek je to, co zůstatek tvoří. Co bylo na účtu před
     * začátkem období bez otevíracího zápisu, se ukáže jako jeden řádek „zůstatek před
     * obdobím", aby součet rozpisu vždy odpovídal zůstatku.
     *
     * Analytiky mezičlenu plateb kartou hlídá samostatná kontrola, proto se vynechávají.
     *
     * @param list<string> $excludedCodes účty, které hlídá jiná kontrola
     * @return array{key:string, severity:string, ok:bool, value:array<string,mixed>}
     */
    public function clearingAccountsBreakdown(int $supplierId, string $periodStart, string $asOf, array $excludedCodes = []): array
    {
        $accounts = $this->accountsByPrefix($supplierId, self::CLEARING_PREFIXES, $excludedCodes);
        $balances = array_fill_keys(self::CLEARING_PREFIXES, 0.0);
        $items = [];
        foreach (self::CLEARING_PREFIXES as $prefix) {
            $ids = array_keys(array_filter($accounts, static fn (array $a): bool => $a['prefix'] === $prefix));
            if ($ids === []) continue;
            $balance = $this->balanceOf($supplierId, $ids, $asOf);
            $balances[$prefix] = $balance;
            if (abs($balance) < 0.005) continue;
            array_push($items, ...$this->unmatchedEntries($supplierId, $ids, $prefix, $periodStart, $asOf, $balance));
        }
        $ok = array_filter($balances, static fn (float $b): bool => abs($b) >= 0.005) === [];
        return [
            'key' => 'clearing_accounts_breakdown',
            'severity' => 'warning',
            'ok' => $ok,
            'value' => $balances + ['count' => count($items), 'items' => $items],
        ];
    }

    /**
     * Přijaté faktury s přenesenou daňovou povinností u plátce DPH bez samovyměření:
     * zaúčtovaná faktura, jejíž zápis nemá stranu D na 343 ani 349, a k níž není jiný
     * zápis s D 343 navázaný na fakturu ani ruční zápis s D 343, jehož popis nese
     * číslo faktury (tak samovyměření účtovaly převzaté programy, např. „… FP č. 26FP1519").
     * Nezaúčtované faktury hlásí kontrola nezaúčtovaných dokladů.
     *
     * @return array{key:string, severity:string, ok:bool, value:array<string,mixed>}
     */
    public function reverseChargeWithoutSelfAssessment(int $supplierId, string $from, string $to): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "SELECT pi.id, pi.varsymbol, pi.vendor_invoice_number, pi.tax_date, pi.total_without_vat,
                    COALESCE(c.company_name, JSON_UNQUOTE(JSON_EXTRACT(pi.vendor_snapshot, '$.company_name'))) AS partner_name,
                    je.id AS entry_id
               FROM purchase_invoices pi
               JOIN journal_entries je ON je.supplier_id = pi.supplier_id AND je.source_type = 'purchase_invoice'
                    AND je.source_id = pi.id AND je.reversed_by IS NULL AND je.posted_at IS NOT NULL
          LEFT JOIN clients c ON c.id = pi.vendor_id
              WHERE pi.supplier_id = ? AND pi.tax_date >= ? AND pi.tax_date <= ?
                AND pi.reverse_charge = 1 AND pi.status <> 'cancelled'
                AND NOT EXISTS (
                    SELECT 1 FROM journal_entry_lines l
                      JOIN chart_of_accounts a ON a.id = l.account_id
                     WHERE l.supplier_id = je.supplier_id AND l.entry_id = je.id AND l.side = 'credit'
                       AND (a.account_code LIKE '343%' OR a.account_code LIKE '349%'))
                AND NOT EXISTS (
                    SELECT 1 FROM journal_entry_document_links dl
                      JOIN journal_entries le ON le.id = dl.entry_id AND le.supplier_id = dl.supplier_id AND le.reversed_by IS NULL
                      JOIN journal_entry_lines ll ON ll.entry_id = le.id AND ll.supplier_id = le.supplier_id AND ll.side = 'credit'
                      JOIN chart_of_accounts la ON la.id = ll.account_id AND la.account_code LIKE '343%'
                     WHERE dl.supplier_id = pi.supplier_id AND dl.doc_type = 'purchase_invoice' AND dl.doc_id = pi.id)
              ORDER BY pi.tax_date, pi.id"
        );
        $stmt->execute([$supplierId, $from, $to]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Ruční samovyměření s číslem faktury v popisu: jen v okně kolem DUZP a jen pro
        // kandidáty, takže LIKE běží nad zúženou množinou zápisů jedné firmy.
        $byText = $pdo->prepare(
            "SELECT 1 FROM journal_entries je
               JOIN journal_entry_lines l ON l.entry_id = je.id AND l.supplier_id = je.supplier_id AND l.side = 'credit'
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code LIKE '343%'
              WHERE je.supplier_id = ? AND je.source_type = 'manual' AND je.reversed_by IS NULL
                AND je.entry_date >= ? AND je.entry_date <= ?
                AND (je.description LIKE ? OR je.document_no = ?)
              LIMIT 1"
        );
        $items = [];
        foreach ($rows as $row) {
            if (!VatStatusService::payerAt($pdo, $supplierId, (string) $row['tax_date'])) continue;
            $ref = trim((string) ($row['varsymbol'] ?? ''));
            if ($ref !== '') {
                $date = new \DateTimeImmutable((string) $row['tax_date']);
                $byText->execute([$supplierId, $date->modify('-1 month')->format('Y-m-d'), $date->modify('+2 months')->format('Y-m-d'),
                    '%' . addcslashes($ref, '%_\\') . '%', $ref]);
                if ($byText->fetchColumn() !== false) continue;
            }
            $items[] = [
                'doc_type' => 'purchase_invoice',
                'doc_id' => (int) $row['id'],
                'doc_no' => (string) ($row['vendor_invoice_number'] ?: $row['varsymbol']),
                'doc_date' => (string) $row['tax_date'],
                'partner_name' => $row['partner_name'],
                'amount' => round((float) $row['total_without_vat'], 2),
                'entry_id' => (int) $row['entry_id'],
                'issues' => ['reverse_charge_no_self_assessment'],
            ];
        }
        return [
            'key' => 'reverse_charge_without_self_assessment',
            'severity' => 'warning',
            'ok' => $items === [],
            'value' => ['count' => count($items), 'items' => $items],
        ];
    }

    /**
     * Konec převzatých odpisů: firma má karty majetku a odpisy 551 v deníku z převodu
     * (ruční zápisy) jen do určitého měsíce, od dalšího je musí účtovat modul majetku.
     *
     * - Dva měsíce před koncem převzatých odpisů (a v posledním měsíci) ukáže karty
     *   k přípravě: koncept aktivovat, kartu v užívání ověřit (plán, oprávky).
     * - Skončily-li převzaté odpisy uprostřed účetního roku, modul rok karty s převzatým
     *   řádkem ({"journal":"migration"}) považuje za zaúčtovaný a zbytek roku neodepíše.
     *   Kontrola pak vypíše tyto karty s počtem převzatých měsíců.
     *
     * Jakmile modul po konci převzatých odpisů něco zaúčtuje, je předávka hotová. Karty
     * v konceptu po konci převodu hlásí `draft_assets_551`, chybějící roční odpis
     * `depreciation_missing`. Bez karet nebo bez převzatých odpisů vrací null.
     *
     * @return array{key:string, severity:string, ok:bool, value:array<string,mixed>}|null
     */
    public function depreciationImportEnding(int $supplierId, int $fiscalYear, string $startsOn, string $endsOn, string $asOf): ?array
    {
        $pdo = $this->db->pdo();
        $lastImported = $this->lastImportedDepreciation($supplierId, null);
        if ($lastImported === null) return null;

        $cards = $pdo->prepare(
            "SELECT a.id, a.inventory_number, a.name, a.status, a.input_price, de.months_count, de.detail
               FROM assets a
          LEFT JOIN depreciation_entries de ON de.asset_id = a.id AND de.kind = 'accounting' AND de.fiscal_year = ?
                    AND de.status = 'posted'
              WHERE a.supplier_id = ? AND a.status IN ('draft', 'in_use') AND a.accumulated_account_code IS NOT NULL
              ORDER BY a.status, a.inventory_number, a.id"
        );
        $cards->execute([$fiscalYear, $supplierId]);
        $assets = $cards->fetchAll(PDO::FETCH_ASSOC);
        if ($assets === []) return null;

        $native = $pdo->prepare(
            "SELECT 1 FROM journal_entries WHERE supplier_id = ? AND source_type = 'depreciation'
                AND reversed_by IS NULL AND entry_date > ? LIMIT 1"
        );
        $native->execute([$supplierId, $lastImported]);
        $handedOver = $native->fetchColumn() !== false;
        $monthsAhead = self::monthDiff(substr($asOf, 0, 7), substr($lastImported, 0, 7));

        $items = [];
        $phase = 'ok';
        if (!$handedOver && $monthsAhead >= 0 && $monthsAhead <= 2) {
            $phase = 'ending';
            foreach ($assets as $r) {
                $items[] = self::assetFinding($r, $r['status'] === 'draft' ? 'asset_card_draft' : 'asset_card_in_use');
            }
        } elseif (!$handedOver && $monthsAhead < 0 && $lastImported >= $startsOn && $lastImported < $endsOn) {
            $phase = 'partial_year';
            foreach ($assets as $r) {
                $detail = is_string($r['detail']) ? json_decode($r['detail'], true) : null;
                if ($r['status'] !== 'in_use' || !is_array($detail) || ($detail['journal'] ?? null) !== 'migration') continue;
                $items[] = self::assetFinding($r, 'depreciation_partial_year', ['months' => (int) $r['months_count']]);
            }
        }
        return [
            'key' => 'depreciation_import_ending',
            'severity' => 'warning',
            'ok' => $items === [],
            'value' => [
                'import_last_date' => $lastImported,
                'phase' => $phase,
                'count' => count($items),
                'items' => $items,
            ],
        ];
    }

    /**
     * Odpisy hrozící zdvojením: v účetním roce jsou odpisy 551 převzaté z jiného programu
     * (ruční zápisy) a zároveň (a) modul majetku za týž rok zaúčtoval odpis karty, která
     * byla v užívání už v měsících převzatých odpisů, nebo (b) modul by takové kartě
     * roční odpis teprve zaúčtoval (`$pendingByAsset` = nenulový nezaúčtovaný odpis roku
     * po kartách z {@see \MyInvoice\Service\Accounting\Assets\DepreciationPostingService::previewYear()}).
     * Převzaté odpisy takovou kartu nejspíš už obsahují, takže by se náklad roku započetl
     * podruhé. Karta pořízená až po konci převzatých odpisů se nehlásí. Bez převzatých
     * odpisů v roce vrací null a `$pendingByAsset` se vůbec nevolá.
     *
     * @param callable():array<int,float> $pendingByAsset
     * @return array{key:string, severity:string, ok:bool, value:array<string,mixed>}|null
     */
    public function depreciationDuplicateRisk(int $supplierId, string $startsOn, string $endsOn, callable $pendingByAsset): ?array
    {
        $pdo = $this->db->pdo();
        $imported = $pdo->prepare(
            "SELECT COUNT(DISTINCT je.id), COALESCE(SUM(l.signed_amount), 0), MAX(je.entry_date) FROM journal_entries je
               JOIN journal_entry_lines l ON l.entry_id = je.id AND l.supplier_id = je.supplier_id AND l.side = 'debit'
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code LIKE '551%'
              WHERE je.supplier_id = ? AND je.source_type = 'manual' AND je.reversed_by IS NULL AND je.posted_at IS NOT NULL
                AND je.entry_date >= ? AND je.entry_date <= ?"
        );
        $imported->execute([$supplierId, $startsOn, $endsOn]);
        [$importedCount, $importedAmount, $importedUntil] = $imported->fetch(PDO::FETCH_NUM);
        if ((int) $importedCount === 0) return null;

        $items = [];
        $native = $pdo->prepare(
            "SELECT je.id, je.entry_date, je.document_no, je.description, a.inventory_number,
                    (SELECT SUM(l.signed_amount) FROM journal_entry_lines l WHERE l.entry_id = je.id AND l.supplier_id = je.supplier_id AND l.side = 'debit') AS amount
               FROM journal_entries je
               JOIN depreciation_entries de ON de.id = je.source_id AND de.supplier_id = je.supplier_id
               JOIN assets a ON a.id = de.asset_id
              WHERE je.supplier_id = ? AND je.source_type = 'depreciation' AND je.reversed_by IS NULL
                AND je.entry_date >= ? AND je.entry_date <= ? AND a.put_into_use_date <= ?
              ORDER BY je.entry_date, je.id"
        );
        $native->execute([$supplierId, $startsOn, $endsOn, $importedUntil]);
        foreach ($native->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $items[] = [
                'doc_type' => 'journal_entry',
                'doc_id' => (int) $r['id'],
                'doc_no' => (string) ($r['document_no'] ?: $r['inventory_number']),
                'doc_date' => (string) $r['entry_date'],
                'partner_name' => (string) ($r['description'] ?? ''),
                'amount' => round((float) $r['amount'], 2),
                'issues' => ['depreciation_booked_twice'],
            ];
        }

        $pending = array_filter($pendingByAsset(), static fn (float $amount): bool => $amount > 0.0);
        if ($pending !== []) {
            $ids = array_keys($pending);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $cards = $pdo->prepare(
                "SELECT id, inventory_number, name, status, input_price FROM assets
                  WHERE supplier_id = ? AND id IN ({$in}) AND put_into_use_date <= ?
                  ORDER BY inventory_number, id"
            );
            $cards->execute([$supplierId, ...$ids, $importedUntil]);
            foreach ($cards->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $items[] = ['amount' => $pending[(int) $r['id']]]
                    + self::assetFinding($r, 'depreciation_would_duplicate');
            }
        }
        return [
            'key' => 'depreciation_duplicate_risk',
            'severity' => 'warning',
            'ok' => $items === [],
            'value' => [
                'imported_entry_count' => (int) $importedCount,
                'imported_amount' => round((float) $importedAmount, 2),
                'import_last_date' => (string) $importedUntil,
                'count' => count($items),
                'items' => $items,
            ],
        ];
    }

    /**
     * Zůstatky na 381/383/384/385, ale agenda Časové rozlišení je prázdná: rozlišení
     * se vedlo ručně (typicky převzaté z jiného programu) a rozpouštět ho nikdo nebude.
     * Nález = analytický účet se zůstatkem, akce = převzetí zůstatků do agendy.
     * Firma, která agendu používá, má místo toho kontrolu rozdílu agendy proti knize.
     *
     * @return array{key:string, severity:string, ok:bool, value:array<string,mixed>}|null
     */
    public function accrualAgendaEmpty(int $supplierId, string $asOf): ?array
    {
        $pdo = $this->db->pdo();
        $used = $pdo->prepare("SELECT 1 FROM accrual_items WHERE supplier_id = ? AND status <> 'cancelled' LIMIT 1");
        $used->execute([$supplierId]);
        if ($used->fetchColumn() !== false) return null;

        $accounts = $this->accountsByPrefix($supplierId, self::ACCRUAL_PREFIXES, []);
        if ($accounts === []) return null;
        $ids = array_keys($accounts);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT l.account_id, SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS balance
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.account_id IN ({$in}) AND e.posted_at IS NOT NULL AND e.entry_date <= ?
              GROUP BY l.account_id"
        );
        $stmt->execute([$supplierId, ...$ids, $asOf]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $balance = round((float) $r['balance'], 2);
            if (abs($balance) < 0.005) continue;
            $account = $accounts[(int) $r['account_id']];
            $rows[] = [
                'account_id' => (int) $r['account_id'],
                'account_code' => $account['code'],
                'name' => $account['name'],
                'balance' => $balance,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['account_code'], $b['account_code']));
        return [
            'key' => 'deferrals_agenda_empty',
            'severity' => 'warning',
            'ok' => $rows === [],
            'value' => ['count' => count($rows), 'accounts' => $rows],
        ];
    }

    /**
     * Duplicitní přijaté faktury: stejný dodavatel, číslo dokladu dodavatele, částka
     * a druh dokladu, nestornované, vystavené nejvýš {@see DUPLICATE_DAYS} dní od sebe.
     * Hlásí se faktury vystavené v kontrolovaném rozsahu spolu s jejich dvojčetem (i ze
     * staršího měsíce). Stejné číslo a částka v různých měsících je číslo smlouvy
     * (splátky leasingu, zálohy na energie), ne duplicita, a nehlásí se.
     *
     * @return array{key:string, severity:string, ok:bool, value:array<string,mixed>}
     */
    public function purchaseInvoiceDuplicates(int $supplierId, string $from, string $to): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT DISTINCT b.id, b.vendor_invoice_number, b.issue_date, b.total_with_vat, cur.code AS currency,
                    COALESCE(c.company_name, JSON_UNQUOTE(JSON_EXTRACT(b.vendor_snapshot, '$.company_name'))) AS partner_name,
                    LEAST(a.id, b.id) AS group_id
               FROM purchase_invoices a
               JOIN purchase_invoices b ON b.supplier_id = a.supplier_id AND b.vendor_id = a.vendor_id
                    AND b.vendor_invoice_number = a.vendor_invoice_number
                    AND b.total_with_vat = a.total_with_vat AND b.document_kind = a.document_kind
                    AND b.status <> 'cancelled'
                    AND (b.id = a.id OR ABS(DATEDIFF(b.issue_date, a.issue_date)) <= ?)
          LEFT JOIN clients c ON c.id = b.vendor_id
          LEFT JOIN currencies cur ON cur.id = b.currency_id
              WHERE a.supplier_id = ? AND a.issue_date >= ? AND a.issue_date <= ?
                AND a.status <> 'cancelled' AND a.vendor_id IS NOT NULL AND a.vendor_invoice_number <> ''
                AND EXISTS (SELECT 1 FROM purchase_invoices x
                             WHERE x.supplier_id = a.supplier_id AND x.vendor_id = a.vendor_id
                               AND x.vendor_invoice_number = a.vendor_invoice_number AND x.id <> a.id
                               AND x.total_with_vat = a.total_with_vat AND x.document_kind = a.document_kind
                               AND x.status <> 'cancelled' AND ABS(DATEDIFF(x.issue_date, a.issue_date)) <= ?)
              ORDER BY b.vendor_invoice_number, b.issue_date, b.id"
        );
        $stmt->execute([self::DUPLICATE_DAYS, $supplierId, $from, $to, self::DUPLICATE_DAYS]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $byNumber = [];
        foreach ($rows as $r) {
            $byNumber[$r['vendor_invoice_number'] . '|' . $r['total_with_vat']][(int) $r['id']] = $r;
        }
        $items = [];
        $groups = 0;
        foreach ($byNumber as $group) {
            $groups++;
            $ids = array_keys($group);
            foreach ($group as $id => $r) {
                $items[] = [
                    'doc_type' => 'purchase_invoice',
                    'doc_id' => $id,
                    'doc_no' => (string) $r['vendor_invoice_number'],
                    'doc_date' => (string) $r['issue_date'],
                    'partner_name' => $r['partner_name'],
                    'amount' => round((float) $r['total_with_vat'], 2),
                    'currency' => $r['currency'],
                    'issues' => ['duplicate_purchase_invoice'],
                    'detail' => ['duplicate_purchase_invoice' => ['count' => count($ids)]],
                ];
            }
        }
        return [
            'key' => 'purchase_invoice_duplicates',
            'severity' => 'warning',
            'ok' => $items === [],
            'value' => ['group_count' => $groups, 'count' => count($items), 'items' => $items],
        ];
    }

    /**
     * Přijatá faktura zaúčtovaná na 518, ačkoli dodavatel v posledních 12 měsících
     * účtuje převážně (aspoň 80 % z aspoň 3 faktur) na jiný nákladový účet. Typicky
     * výchozí účet 518 ze zakládání faktury, který účetní pak ručně opravuje (501, 504,
     * 512, 513…). Jen nález s odkazem na fakturu; návrh účtu dělá editor faktury.
     *
     * @return array{key:string, severity:string, ok:bool, value:array<string,mixed>}
     */
    public function vendorUsualAccountDeviation(int $supplierId, string $from, string $to): array
    {
        $pdo = $this->db->pdo();
        $current = $pdo->prepare(
            "SELECT pi.id, pi.vendor_id, pi.vendor_invoice_number, pi.varsymbol, pi.tax_date, pi.total_without_vat,
                    COALESCE(c.company_name, JSON_UNQUOTE(JSON_EXTRACT(pi.vendor_snapshot, '$.company_name'))) AS partner_name,
                    je.id AS entry_id,
                    SUBSTRING_INDEX(GROUP_CONCAT(LEFT(a.account_code, 3) ORDER BY l.signed_amount DESC), ',', 1) AS main_account
               FROM purchase_invoices pi
               JOIN journal_entries je ON je.supplier_id = pi.supplier_id AND je.source_type = 'purchase_invoice'
                    AND je.source_id = pi.id AND je.reversed_by IS NULL AND je.posted_at IS NOT NULL
               JOIN journal_entry_lines l ON l.entry_id = je.id AND l.supplier_id = je.supplier_id AND l.side = 'debit'
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code LIKE '5%'
          LEFT JOIN clients c ON c.id = pi.vendor_id
              WHERE pi.supplier_id = ? AND pi.tax_date >= ? AND pi.tax_date <= ? AND pi.vendor_id IS NOT NULL
                AND pi.status <> 'cancelled'
              GROUP BY pi.id, je.id
             HAVING main_account = '518'"
        );
        $current->execute([$supplierId, $from, $to]);
        $candidates = $current->fetchAll(PDO::FETCH_ASSOC);
        if ($candidates === []) {
            return ['key' => 'purchase_default_518_deviation', 'severity' => 'info', 'ok' => true, 'value' => ['count' => 0, 'items' => []]];
        }

        $vendorIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['vendor_id'], $candidates)));
        $in = implode(',', array_fill(0, count($vendorIds), '?'));
        $historyFrom = (new \DateTimeImmutable($from))->modify('-12 months')->format('Y-m-d');
        $history = $pdo->prepare(
            "SELECT t.vendor_id, t.main_account, COUNT(*) AS n FROM (
                SELECT pi.vendor_id, pi.id,
                       SUBSTRING_INDEX(GROUP_CONCAT(LEFT(a.account_code, 3) ORDER BY l.signed_amount DESC), ',', 1) AS main_account
                  FROM purchase_invoices pi
                  JOIN journal_entries je ON je.supplier_id = pi.supplier_id AND je.source_type = 'purchase_invoice'
                       AND je.source_id = pi.id AND je.reversed_by IS NULL AND je.posted_at IS NOT NULL
                  JOIN journal_entry_lines l ON l.entry_id = je.id AND l.supplier_id = je.supplier_id AND l.side = 'debit'
                  JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code LIKE '5%'
                 WHERE pi.supplier_id = ? AND pi.vendor_id IN ({$in}) AND pi.tax_date >= ? AND pi.tax_date < ?
                   AND pi.status <> 'cancelled'
                 GROUP BY pi.id) t
             GROUP BY t.vendor_id, t.main_account"
        );
        $history->execute([$supplierId, ...$vendorIds, $historyFrom, $from]);
        $byVendor = [];
        foreach ($history->fetchAll(PDO::FETCH_ASSOC) as $h) {
            $byVendor[(int) $h['vendor_id']][(string) $h['main_account']] = (int) $h['n'];
        }

        $items = [];
        foreach ($candidates as $r) {
            $counts = $byVendor[(int) $r['vendor_id']] ?? [];
            $total = array_sum($counts);
            if ($total < self::USUAL_ACCOUNT_MIN_INVOICES) continue;
            arsort($counts);
            $usual = (string) array_key_first($counts);
            if ($usual === '518' || $counts[$usual] / $total < self::USUAL_ACCOUNT_SHARE) continue;
            $items[] = [
                'doc_type' => 'purchase_invoice',
                'doc_id' => (int) $r['id'],
                'doc_no' => (string) ($r['vendor_invoice_number'] ?: $r['varsymbol']),
                'doc_date' => (string) $r['tax_date'],
                'partner_name' => $r['partner_name'],
                'amount' => round((float) $r['total_without_vat'], 2),
                'entry_id' => (int) $r['entry_id'],
                'issues' => ['vendor_usual_account'],
                'detail' => ['vendor_usual_account' => ['account' => $usual, 'usual' => $counts[$usual], 'total' => $total]],
            ];
        }
        return [
            'key' => 'purchase_default_518_deviation',
            'severity' => 'info',
            'ok' => $items === [],
            'value' => ['count' => count($items), 'items' => $items],
        ];
    }

    /**
     * Účty osnovy podle syntetických předpon (včetně analytik).
     *
     * @param list<string> $prefixes
     * @param list<string> $excludedCodes
     * @return array<int, array{prefix:string, code:string, name:string}>
     */
    private function accountsByPrefix(int $supplierId, array $prefixes, array $excludedCodes): array
    {
        $where = implode(' OR ', array_fill(0, count($prefixes), 'account_code LIKE ?'));
        $stmt = $this->db->pdo()->prepare("SELECT id, account_code, name FROM chart_of_accounts WHERE supplier_id = ? AND ({$where})");
        $stmt->execute([$supplierId, ...array_map(static fn (string $p): string => $p . '%', $prefixes)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $code = (string) $r['account_code'];
            if (in_array($code, $excludedCodes, true)) continue;
            $out[(int) $r['id']] = ['prefix' => substr($code, 0, 3), 'code' => $code, 'name' => (string) $r['name']];
        }
        return $out;
    }

    /** @param list<int> $accountIds */
    private function balanceOf(int $supplierId, array $accountIds, string $asOf): float
    {
        $in = implode(',', array_fill(0, count($accountIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END), 0)
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.account_id IN ({$in}) AND e.posted_at IS NOT NULL AND e.entry_date <= ?"
        );
        $stmt->execute([$supplierId, ...$accountIds, $asOf]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Zápisy na účtu od začátku období, které se nespárovaly s opačným pohybem stejné
     * částky. Součet vrácených položek = zůstatek k datu.
     *
     * @param list<int> $accountIds
     * @return list<array<string,mixed>>
     */
    private function unmatchedEntries(int $supplierId, array $accountIds, string $prefix, string $periodStart, string $asOf, float $balance): array
    {
        $in = implode(',', array_fill(0, count($accountIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT e.id, e.entry_date, e.document_no, e.description, e.source_type, e.source_id,
                    SUM(CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END) AS net
               FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.account_id IN ({$in}) AND e.posted_at IS NOT NULL
                AND e.entry_date >= ? AND e.entry_date <= ?
              GROUP BY e.id
             HAVING ABS(net) >= 0.005
              ORDER BY e.entry_date, e.id"
        );
        $stmt->execute([$supplierId, ...$accountIds, $periodStart, $asOf]);
        $open = [];
        $byAmount = [];
        $windowTotal = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cents = (int) round((float) $row['net'] * 100);
            $windowTotal += $cents;
            $key = abs($cents);
            $sign = $cents > 0 ? 1 : -1;
            // Pár s opačným pohybem stejné částky: nejstarší čekající opačného znaménka.
            if (!empty($byAmount[$key][-$sign])) {
                $matched = array_shift($byAmount[$key][-$sign]);
                unset($open[$matched]);
                continue;
            }
            $id = (int) $row['id'];
            $open[$id] = [
                'doc_type' => 'journal_entry',
                'doc_id' => $id,
                'doc_no' => (string) ($row['document_no'] ?? ''),
                'doc_date' => (string) $row['entry_date'],
                'partner_name' => mb_substr((string) ($row['description'] ?? ''), 0, 120),
                'amount' => $cents / 100.0,
                'note' => $prefix,
                'issues' => ['clearing_unmatched'],
                'detail' => ['clearing_unmatched' => ['account' => $prefix, 'source' => (string) $row['source_type']]],
            ];
            $byAmount[$key][$sign][] = $id;
        }
        $items = self::pairNearAmounts(array_values($open), $prefix);
        $before = (int) round($balance * 100) - $windowTotal;
        if ($before !== 0) {
            array_unshift($items, [
                'doc_type' => 'account',
                'doc_id' => min($accountIds),
                'doc_no' => $prefix,
                'doc_date' => $periodStart,
                'amount' => $before / 100.0,
                'note' => $prefix,
                'issues' => ['clearing_before_period'],
                'detail' => ['clearing_before_period' => ['account' => $prefix]],
            ]);
        }
        return $items;
    }

    /** Datum posledního převzatého (ručního) zápisu odpisů 551. */
    private function lastImportedDepreciation(int $supplierId, ?string $until): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT MAX(je.entry_date) FROM journal_entries je
               JOIN journal_entry_lines l ON l.entry_id = je.id AND l.supplier_id = je.supplier_id AND l.side = 'debit'
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code LIKE '551%'
              WHERE je.supplier_id = ? AND je.source_type = 'manual' AND je.reversed_by IS NULL AND je.posted_at IS NOT NULL
                AND je.entry_date <= ?"
        );
        $stmt->execute([$supplierId, $until ?? '9999-12-31']);
        $date = $stmt->fetchColumn();
        return is_string($date) ? $date : null;
    }

    /**
     * @param array<string,mixed> $asset
     * @param array<string,mixed> $detail
     * @return array<string,mixed>
     */
    private static function assetFinding(array $asset, string $issue, array $detail = []): array
    {
        return [
            'doc_type' => 'asset',
            'doc_id' => (int) $asset['id'],
            'doc_no' => (string) ($asset['inventory_number'] ?? ''),
            'partner_name' => (string) ($asset['name'] ?? ''),
            'amount' => round((float) $asset['input_price'], 2),
            'issues' => [$issue],
        ] + ($detail !== [] ? ['detail' => [$issue => $detail]] : []);
    }

    /**
     * Druhé kolo párování průběžného účtu: opačné pohyby, které se liší o pár procent
     * (kurzový rozdíl u převodu v cizí měně, poplatek), do měsíce od sebe. Dvojice se
     * sloučí do jednoho nálezu s rozdílem; odkaz vede na pozdější zápis, protože ten
     * převod uzavírá a k němu patří vyrovnání rozdílu.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private static function pairNearAmounts(array $items, string $prefix): array
    {
        $used = [];
        $out = [];
        foreach ($items as $i => $a) {
            if (isset($used[$i])) continue;
            $best = null;
            foreach ($items as $j => $b) {
                if ($j <= $i || isset($used[$j]) || ($a['amount'] > 0) === ($b['amount'] > 0)) continue;
                $larger = max(abs($a['amount']), abs($b['amount']));
                $diff = abs($a['amount'] + $b['amount']);
                $days = abs((strtotime($b['doc_date']) - strtotime($a['doc_date'])) / 86400);
                if ($diff <= $larger * self::NEAR_MATCH_SHARE && $days <= self::NEAR_MATCH_DAYS
                    && ($best === null || $diff < $best[1])) {
                    $best = [$j, $diff];
                }
            }
            if ($best === null) {
                $out[] = $a;
                continue;
            }
            $b = $items[$best[0]];
            $used[$i] = $used[$best[0]] = true;
            [$first, $later] = $a['doc_date'] <= $b['doc_date'] ? [$a, $b] : [$b, $a];
            $out[] = [
                'amount' => round($a['amount'] + $b['amount'], 2),
                'issues' => ['clearing_difference'],
                'detail' => ['clearing_difference' => [
                    'account' => $prefix,
                    'first_entry_id' => $first['doc_id'],
                    'first_amount' => $first['amount'],
                    'second_amount' => $later['amount'],
                ]],
                'entry_id' => $first['doc_id'],
            ] + $later;
        }
        return $out;
    }

    private static function monthDiff(string $from, string $to): int
    {
        [$fy, $fm] = array_map('intval', explode('-', $from));
        [$ty, $tm] = array_map('intval', explode('-', $to));
        return ($ty - $fy) * 12 + ($tm - $fm);
    }
}
