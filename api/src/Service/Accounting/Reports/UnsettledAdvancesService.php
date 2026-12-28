<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Repository\SaldoRepository;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction;
use MyInvoice\Support\Sql\AdvanceDrawSql;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use MyInvoice\Service\Vat\VatStatusService;
use PDO;

/**
 * Nevyúčtované zálohy k datu: vydané proformy (záloha od odběratele) a přijaté zálohové
 * faktury včetně samostatného daňového dokladu k platbě (záloha dodavateli), které konečná
 * faktura zatím nevyúčtovala. Jen čte.
 *
 * Záloha se počítá z dokladů, ne z deníku, a obstojí proto i v daňové evidenci:
 *   - uhrazeno k datu: úhrady zálohy do data (vydané `invoice_payments`, přijaté zaúčtované
 *     párování banky a pokladna), záloha uhrazená bez evidované úhrady celou částkou
 *     (stejné pořadí jako {@see \MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount::paidBase()}),
 *   - DDKP k datu: daňové doklady k přijaté platbě zálohy (vazbou na zálohu i přes úhradu),
 *   - čerpání konečnými fakturami do data, všemi cestami, kterými ho vede systém:
 *       odpočtové řádky § 37a (vydaná strana {@see AdvanceDrawSql}, přijatá
 *       {@see PurchaseAdvanceDeduction}), úhrada zálohy odečtená v hlavičce konečné faktury
 *       (Vystavit fakturu k záloze, Spárovat se zálohou) a čerpání po dvojicích
 *       (`invoice_advance_deductions` / `purchase_advance_deductions`: převod z jiného
 *       programu, Vyrovnat v saldokontu, přijatá faktura s víc zálohami).
 *     Konečná faktura platí od svého data uskutečnění plnění, koncepty a storna se nepočítají.
 *     V podvojném účetnictví platí čerpání po dvojicích ze saldokonta a převodu stejně jako
 *     v saldokontu až od zaúčtování konečné faktury ({@see SaldoRepository::advanceDeductionCountsSql()}).
 *
 * Zbytek zálohy se skládá stejně, jak ji vede zálohový účet: na 324/314 zůstane po DDKP
 * jen základ (daň DDKP jde na 343) a konečná faktura zúčtuje základ svých odpočtových řádků,
 * úhradu bez DDKP v hlavičce a čerpání po dvojicích v Kč. Zbývá tedy
 *   `na účtu` = uhrazeno − DPH z DDKP − (základ odpočtů + hlavička + čerpání po dvojicích)
 * a k tomu nevyčerpaná daň DDKP (DPH DDKP − DPH odpočtů), pokud ze zálohy na účtu ještě
 * něco zbývá. Součet `na účtu` v Kč je proto srovnatelný se zůstatkem 324/314.
 *
 * Množinově: každý agregát je jeden dotaz přes zálohy firmy (indexy podle firmy a vazby
 * dokladu), žádný dotaz v cyklu. Seznam se stránkuje, součty po měnách se počítají v SQL.
 */
final class UnsettledAdvancesService
{
    public const SIDE_ISSUED = 'issued';
    public const SIDE_RECEIVED = 'received';

    public const STATE_UNPAID = 'unpaid';
    public const STATE_PAID_WITHOUT_TAX_DOCUMENT = 'paid_without_tax_document';
    public const STATE_PAID_WITH_TAX_DOCUMENT = 'paid_with_tax_document';
    public const STATE_PAID = 'paid';
    public const STATE_PARTIALLY_DRAWN = 'partially_drawn';
    public const STATE_OVERDRAWN = 'overdrawn';

    public const SORTS = [
        'number'     => 'r.number',
        'partner'    => 'r.partner_name',
        'issue_date' => 'r.issue_date',
        'due_date'   => 'r.due_date',
        'paid_on'    => 'r.paid_on',
        'amount'     => 'r.amount',
        'paid'       => 'r.paid',
        'drawn'      => 'r.drawn',
        'remaining'  => 'r.remaining',
        'age'        => 'r.age_days',
    ];

    public const MAX_PER_PAGE = 500;
    public const EXPORT_MAX_ROWS = 100000;

    private const TOLERANCE = 0.005;
    private const LIVE = "NOT IN ('draft', 'cancelled')";

    public function __construct(
        private readonly Connection $db,
        private readonly ClosingRepository $closing,
    ) {}

    /** Název souboru exportu bez přípony. */
    public static function exportFilename(string $side, string $asOf): string
    {
        return ($side === self::SIDE_ISSUED ? 'nevyuctovane-zalohy-vydane-' : 'nevyuctovane-zalohy-prijate-') . $asOf;
    }

    /** Český popis stavu zálohy pro export. */
    public static function stateLabel(string $state): string
    {
        return match ($state) {
            self::STATE_UNPAID                    => 'Neuhrazená',
            self::STATE_PAID_WITHOUT_TAX_DOCUMENT => 'Uhrazená bez DDKP',
            self::STATE_PAID_WITH_TAX_DOCUMENT    => 'Uhrazená s DDKP, nečerpaná',
            self::STATE_PAID                      => 'Uhrazená, nečerpaná',
            self::STATE_PARTIALLY_DRAWN           => 'Částečně vyúčtovaná',
            self::STATE_OVERDRAWN                 => 'Přečerpaná',
            default                                                   => $state,
        };
    }

    /**
     * @param array{side:string, as_of:string, partner_id?:?int, currency?:?string, min_age?:?int,
     *              include_unpaid?:bool, sort?:string, dir?:string} $filter
     * @return array<string,mixed>
     */
    public function build(int $supplierId, array $filter, int $page = 1, int $perPage = 100): array
    {
        $filter = $this->normalize($filter);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $page = max(1, $page);
        $supplier = $this->supplier($supplierId, $filter['as_of']);

        $rows = $this->query($supplierId, $filter, $supplier, $perPage, ($page - 1) * $perPage);
        $totals = $this->totals($supplierId, $filter, $supplier);

        return [
            'side'            => $filter['side'],
            'as_of'           => $filter['as_of'],
            'filters'         => [
                'partner_id'     => $filter['partner_id'],
                'currency'       => $filter['currency'],
                'min_age'        => $filter['min_age'],
                'include_unpaid' => $filter['include_unpaid'],
                'sort'           => $filter['sort'],
                'dir'            => $filter['dir'],
            ],
            'accounting_mode' => $supplier['accounting_mode'],
            'vat_payer'       => $supplier['vat_payer'],
            'page'            => $page,
            'per_page'        => $perPage,
            'total'           => array_sum(array_column($totals, 'count')),
            'items'           => $rows,
            'totals'          => $totals,
            'reconciliation'  => $this->reconciliation($supplierId, $filter, $supplier),
        ];
    }

    /**
     * Všechny řádky sestavy (export), po dávkách z jednoho dotazu.
     *
     * @param array{side:string, as_of:string, partner_id?:?int, currency?:?string, min_age?:?int,
     *              include_unpaid?:bool, sort?:string, dir?:string} $filter
     * @return array{side:string, as_of:string, items:list<array<string,mixed>>, totals:list<array<string,mixed>>, reconciliation:?array<string,mixed>, truncated:bool}
     */
    public function exportData(int $supplierId, array $filter): array
    {
        $filter = $this->normalize($filter);
        $supplier = $this->supplier($supplierId, $filter['as_of']);
        $rows = $this->query($supplierId, $filter, $supplier, self::EXPORT_MAX_ROWS + 1, 0);
        $truncated = count($rows) > self::EXPORT_MAX_ROWS;
        if ($truncated) {
            array_pop($rows);
        }
        return [
            'side'           => $filter['side'],
            'as_of'          => $filter['as_of'],
            'items'          => $rows,
            'totals'         => $this->totals($supplierId, $filter, $supplier),
            'reconciliation' => $this->reconciliation($supplierId, $filter, $supplier),
            'truncated'      => $truncated,
        ];
    }

    /**
     * @param array<string,mixed> $filter
     * @return array{side:string, as_of:string, partner_id:?int, currency:?string, min_age:?int, include_unpaid:bool, sort:string, dir:string}
     */
    private function normalize(array $filter): array
    {
        $side = (string) ($filter['side'] ?? self::SIDE_ISSUED);
        if (!in_array($side, [self::SIDE_ISSUED, self::SIDE_RECEIVED], true)) {
            throw new \InvalidArgumentException('Neplatná strana sestavy.');
        }
        $asOf = (string) ($filter['as_of'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $asOf) !== 1) {
            throw new \InvalidArgumentException('Neplatné datum.');
        }
        $currency = isset($filter['currency']) && $filter['currency'] !== ''
            ? strtoupper((string) $filter['currency']) : null;
        if ($currency !== null && preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new \InvalidArgumentException('Neplatná měna.');
        }
        $sort = (string) ($filter['sort'] ?? 'issue_date');
        return [
            'side'           => $side,
            'as_of'          => $asOf,
            'partner_id'     => isset($filter['partner_id']) && (int) $filter['partner_id'] > 0 ? (int) $filter['partner_id'] : null,
            'currency'       => $currency,
            'min_age'        => isset($filter['min_age']) ? max(0, (int) $filter['min_age']) : null,
            'include_unpaid' => (bool) ($filter['include_unpaid'] ?? false),
            'sort'           => array_key_exists($sort, self::SORTS) ? $sort : 'issue_date',
            'dir'            => strtolower((string) ($filter['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc',
        ];
    }

    /** @return array{accounting_mode:string, vat_payer:bool} plátce k datu přehledu */
    private function supplier(int $supplierId, string $asOf): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT accounting_mode FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'accounting_mode' => (string) ($row['accounting_mode'] ?? 'tax_evidence'),
            'vat_payer'       => VatStatusService::payerAt($this->db->pdo(), $supplierId, $asOf),
        ];
    }

    /**
     * @param array<string,mixed> $filter
     * @param array{accounting_mode:string, vat_payer:bool} $supplier
     * @return list<array<string,mixed>>
     */
    private function query(int $supplierId, array $filter, array $supplier, int $limit, int $offset): array
    {
        $sql = 'SELECT r.* FROM (' . $this->rowsSql($supplierId, $filter, $supplier, true) . ') r
                 WHERE ' . $this->listedSql($filter) . '
                 ORDER BY ' . self::SORTS[$filter['sort']] . ' ' . strtoupper($filter['dir']) . ', r.id ' . strtoupper($filter['dir']) . '
                 LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        $stmt = $this->db->pdo()->query($sql);
        $out = [];
        // Povinnost daňového dokladu k platbě vzniká dnem úplaty: rozhoduje registrace
        // k první úhradě zálohy (bez úhrady k datu vystavení), ne k datu přehledu.
        $payerAt = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $date = substr((string) ($row['first_paid_on'] ?? $row['issue_date'] ?? $filter['as_of']), 0, 10);
            $payerAt[$date] ??= VatStatusService::payerAt($this->db->pdo(), $supplierId, $date);
            $out[] = $this->mapRow($row, $filter['side'], $payerAt[$date]);
        }
        return $out;
    }

    /**
     * Součty po měnách nad celým filtrem (ne jen stránkou).
     *
     * @param array<string,mixed> $filter
     * @param array{accounting_mode:string, vat_payer:bool} $supplier
     * @return list<array<string,mixed>>
     */
    private function totals(int $supplierId, array $filter, array $supplier): array
    {
        $sql = 'SELECT r.currency, COUNT(*) AS cnt, SUM(r.amount) AS amount, SUM(r.paid) AS paid, SUM(r.unpaid) AS unpaid,
                       SUM(r.drawn) AS drawn, SUM(r.remaining) AS remaining, SUM(r.remaining_base) AS remaining_base,
                       SUM(r.remaining_vat) AS remaining_vat, SUM(r.remaining_oa) AS remaining_on_account,
                       SUM(r.remaining_czk) AS remaining_czk
                  FROM (' . $this->rowsSql($supplierId, $filter, $supplier, true) . ') r
                 WHERE ' . $this->listedSql($filter) . "
                 GROUP BY r.currency
                 ORDER BY r.currency = 'CZK' DESC, r.currency";
        $out = [];
        foreach ($this->db->pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'currency'             => (string) $row['currency'],
                'count'                => (int) $row['cnt'],
                'amount'               => round((float) $row['amount'], 2),
                'paid'                 => round((float) $row['paid'], 2),
                'unpaid'               => round((float) $row['unpaid'], 2),
                'drawn'                => round((float) $row['drawn'], 2),
                'remaining'            => round((float) $row['remaining'], 2),
                'remaining_base'       => round((float) $row['remaining_base'], 2),
                'remaining_vat'        => round((float) $row['remaining_vat'], 2),
                'remaining_on_account' => round((float) $row['remaining_on_account'], 2),
                'remaining_czk'        => round((float) $row['remaining_czk'], 2),
            ];
        }
        return $out;
    }

    /**
     * Kontrola proti zálohovému účtu (jen podvojné účetnictví): zůstatek 324 (přijaté zálohy,
     * dal) nebo 314 (poskytnuté zálohy, má dáti) k datu proti součtu zbytků záloh na účtu v Kč.
     * Počítá se přes všechny zálohy firmy bez filtru odběratele, měny a stáří, jinak by se
     * se zůstatkem účtu porovnávala jen jeho část. Nic neopravuje.
     *
     * @param array<string,mixed> $filter
     * @param array{accounting_mode:string, vat_payer:bool} $supplier
     * @return ?array<string,mixed>
     */
    private function reconciliation(int $supplierId, array $filter, array $supplier): ?array
    {
        if ($supplier['accounting_mode'] !== 'double_entry') {
            return null;
        }
        $all = ['side' => $filter['side'], 'as_of' => $filter['as_of'], 'partner_id' => null, 'currency' => null,
            'min_age' => null, 'include_unpaid' => false, 'sort' => 'issue_date', 'dir' => 'asc'];
        $sql = "SELECT COALESCE(SUM(r.remaining_czk), 0) AS total_czk,
                       SUM(CASE WHEN r.currency <> 'CZK' AND ABS(r.remaining_oa) > " . self::TOLERANCE . " THEN 1 ELSE 0 END) AS foreign_cnt,
                       SUM(CASE WHEN r.remaining_czk IS NULL AND ABS(r.remaining_oa) > " . self::TOLERANCE . ' THEN 1 ELSE 0 END) AS missing_rate_cnt
                  FROM (' . $this->rowsSql($supplierId, $all, $supplier, false) . ') r';
        $row = $this->db->pdo()->query($sql)->fetch(PDO::FETCH_ASSOC) ?: [];
        $code = $filter['side'] === self::SIDE_ISSUED ? '324' : '314';
        $signed = (float) ($this->closing->accountBalances($supplierId, [$code], $filter['as_of'])[$code] ?? 0.0);
        // 324 je pasivní (zůstatek na straně dal), 314 aktivní (má dáti).
        $balance = round($code === '324' ? -$signed : $signed, 2);
        $documents = round((float) ($row['total_czk'] ?? 0), 2);
        $difference = round($balance - $documents, 2);
        return [
            'account_code'        => $code,
            'balance'             => $balance,
            'documents_total_czk' => $documents,
            'difference'          => $difference,
            'matches'             => abs($difference) < 0.01,
            'fx_estimate'         => (int) ($row['foreign_cnt'] ?? 0) > 0,
            'missing_rate_count'  => (int) ($row['missing_rate_cnt'] ?? 0),
        ];
    }

    /** @param array<string,mixed> $filter */
    private function listedSql(array $filter): string
    {
        $tol = self::TOLERANCE;
        $listed = "(r.remaining > {$tol} OR r.remaining < -{$tol}";
        if ($filter['include_unpaid']) {
            // Nezaplacená záloha, kterou zatím žádná konečná faktura nenahradila. Nezaplacenou
            // proformu vyúčtovanou fakturou (odběratel platí až fakturu) sestava neukazuje.
            $listed .= " OR (r.paid <= {$tol} AND r.final_count = 0 AND r.amount - r.paid > {$tol})";
        }
        $listed .= ')';
        if ($filter['min_age'] !== null && $filter['min_age'] > 0) {
            $listed .= ' AND r.age_days >= ' . (int) $filter['min_age'];
        }
        if ($filter['currency'] !== null) {
            $listed .= ' AND r.currency = ' . $this->db->pdo()->quote($filter['currency']);
        }
        return $listed;
    }

    /**
     * Výpočetní vrstvy nad agregáty jedné strany (viz popis třídy).
     *
     * @param array<string,mixed> $filter
     * @param array{accounting_mode:string, vat_payer:bool} $supplier
     */
    private function rowsSql(int $supplierId, array $filter, array $supplier, bool $applyFilters): string
    {
        $tol = self::TOLERANCE;
        $asOf = $this->db->pdo()->quote($filter['as_of']);
        $base = $filter['side'] === self::SIDE_ISSUED
            ? $this->issuedBaseSql($supplierId, $asOf, $filter, $supplier, $applyFilters)
            : $this->receivedBaseSql($supplierId, $asOf, $filter, $supplier, $applyFilters);
        return "SELECT d.*,
                       ROUND(d.remaining_oa + d.remaining_vat, 2) AS remaining,
                       GREATEST(0, ROUND(d.amount - d.paid, 2)) AS unpaid,
                       DATEDIFF({$asOf}, COALESCE(d.first_paid_on, d.issue_date)) AS age_days,
                       CASE WHEN d.currency = 'CZK' THEN d.remaining_oa
                            WHEN d.exchange_rate > 0 THEN ROUND(d.remaining_oa * d.exchange_rate, 2)
                            ELSE NULL END AS remaining_czk
                  FROM (SELECT c.*,
                               ROUND(c.paid - c.td_vat - c.drawn_oa, 2) AS remaining_oa,
                               CASE WHEN c.td_count = 0 OR ROUND(c.paid - c.td_vat - c.drawn_oa, 2) <= {$tol} THEN 0
                                    ELSE GREATEST(0, ROUND(c.td_vat - c.ln_vat, 2)) END AS remaining_vat,
                               CASE WHEN c.td_count = 0 OR ROUND(c.paid - c.td_vat - c.drawn_oa, 2) <= {$tol} THEN 0
                                    ELSE GREATEST(0, ROUND(c.td_base - c.ln_base, 2)) END AS remaining_base
                          FROM (SELECT b.*,
                                       ROUND(b.ln_base + b.hd_amount + b.pair_amount, 2) AS drawn_oa,
                                       ROUND(b.ln_gross + b.hd_amount + b.pair_amount, 2) AS drawn
                                  FROM ({$base}) b) c) d";
    }

    /**
     * Vydané zálohy (proformy) s agregáty úhrad, DDKP a čerpání.
     *
     * @param array<string,mixed> $filter
     * @param array{accounting_mode:string, vat_payer:bool} $supplier
     */
    private function issuedBaseSql(int $s, string $asOf, array $filter, array $supplier, bool $applyFilters): string
    {
        $live = self::LIVE;
        $extra = $applyFilters ? $this->partnerSql('client_id', $filter) : '';
        $advance = static fn (string $x): string => "{$x}.supplier_id = {$s} AND {$x}.invoice_type = 'proforma' AND {$x}.status {$live}"
            . " AND {$x}.issue_date <= {$asOf}" . str_replace('{x}', $x, $extra);
        $adv = $advance('a');
        $final = "f.supplier_id = {$s} AND f.invoice_type = 'invoice' AND f.status {$live} AND f.effective_tax_date <= {$asOf}";
        $deduction = AdvanceDrawSql::deductionLine('ii');
        // Čerpání po dvojicích ze saldokonta a převodu platí v podvojném účetnictví od zaúčtování
        // konečné faktury, stejně jako v saldokontu.
        $pairPosted = $supplier['accounting_mode'] === 'double_entry'
            ? ' AND ' . SaldoRepository::advanceDeductionCountsSql('iad', 'invoice', $asOf) : '';

        return "SELECT p.id, p.client_id AS partner_id, cur.code AS currency,
                       COALESCE(NULLIF(p.varsymbol, ''), CONCAT('#', p.id)) AS number, NULL AS internal_number,
                       p.payment_variable_symbol AS payment_vs, p.issue_date, p.due_date,
                       p.total_with_vat AS amount, p.exchange_rate, NULL AS vendor_is_vat_payer,
                       " . self::partnerNameSql('c') . " AS partner_name,
                       CASE WHEN COALESCE(pay.cnt, 0) > 0 THEN COALESCE(pay.amount, 0)
                            WHEN p.paid_total > 0 AND (p.paid_at IS NULL OR p.paid_at <= {$asOf}) THEN p.paid_total
                            WHEN p.status = 'paid' AND (p.paid_at IS NULL OR p.paid_at <= {$asOf}) THEN p.total_with_vat
                            ELSE 0 END AS paid,
                       CASE WHEN COALESCE(pay.cnt, 0) > 0 THEN pay.first_on
                            WHEN p.paid_at <= {$asOf} THEN p.paid_at END AS first_paid_on,
                       CASE WHEN COALESCE(pay.cnt, 0) > 0 THEN pay.last_on
                            WHEN p.paid_at <= {$asOf} THEN p.paid_at END AS paid_on,
                       td.docs AS tax_documents, COALESCE(td.cnt, 0) AS td_count,
                       COALESCE(td.base, 0) AS td_base, COALESCE(td.vat, 0) AS td_vat,
                       COALESCE(ln.base, 0) AS ln_base, COALESCE(ln.vat, 0) AS ln_vat, COALESCE(ln.gross, 0) AS ln_gross,
                       COALESCE(hd.amount, 0) AS hd_amount, COALESCE(pr.amount, 0) AS pair_amount,
                       fin.docs AS finals, COALESCE(fin.cnt, 0) AS final_count
                  FROM invoices p
                  JOIN currencies cur ON cur.id = p.currency_id
                  LEFT JOIN clients c ON c.id = p.client_id
                  LEFT JOIN (SELECT ip.invoice_id AS adv_id, COUNT(*) AS cnt,
                                    SUM(CASE WHEN ip.paid_on <= {$asOf} THEN ip.amount ELSE 0 END) AS amount,
                                    MIN(CASE WHEN ip.paid_on <= {$asOf} THEN ip.paid_on END) AS first_on,
                                    MAX(CASE WHEN ip.paid_on <= {$asOf} THEN ip.paid_on END) AS last_on
                               FROM invoices a
                               JOIN invoice_payments ip ON ip.invoice_id = a.id AND ip.supplier_id = {$s}
                              WHERE {$adv}
                              GROUP BY ip.invoice_id) pay ON pay.adv_id = p.id
                  LEFT JOIN (SELECT x.adv_id, COUNT(*) AS cnt, SUM(t.total_without_vat) AS base, SUM(t.total_vat) AS vat,
                                    GROUP_CONCAT(CONCAT(t.id, ':', COALESCE(t.varsymbol, '')) ORDER BY t.effective_tax_date, t.id SEPARATOR '|') AS docs
                               FROM (SELECT a.id AS adv_id, t0.id AS td_id
                                       FROM invoices a
                                       JOIN invoices t0 ON t0.supplier_id = {$s} AND t0.parent_invoice_id = a.id
                                      WHERE {$adv} AND t0.invoice_type = 'tax_document'
                                     UNION
                                     SELECT a.id, ip.tax_document_invoice_id
                                       FROM invoices a
                                       JOIN invoice_payments ip ON ip.invoice_id = a.id AND ip.supplier_id = {$s}
                                      WHERE {$adv} AND ip.tax_document_invoice_id IS NOT NULL) x
                               JOIN invoices t ON t.id = x.td_id AND t.supplier_id = {$s}
                              WHERE t.invoice_type = 'tax_document' AND t.status {$live} AND t.effective_tax_date <= {$asOf}
                              GROUP BY x.adv_id) td ON td.adv_id = p.id
                  LEFT JOIN (SELECT dl.adv_id, SUM(-dl.total_without_vat) AS base, SUM(-dl.total_vat) AS vat,
                                    SUM(-dl.total_with_vat) AS gross
                               FROM (SELECT a.id AS adv_id, ii.total_without_vat, ii.total_vat, ii.total_with_vat
                                       FROM invoices a
                                       JOIN invoice_items ii ON ii.advance_invoice_id = a.id
                                       JOIN invoices f ON f.id = ii.invoice_id
                                      WHERE {$adv} AND {$final} AND {$deduction}
                                     UNION ALL
                                     SELECT a.id, ii.total_without_vat, ii.total_vat, ii.total_with_vat
                                       FROM invoices a
                                       JOIN invoices f ON f.supplier_id = {$s} AND f.parent_invoice_id = a.id
                                       JOIN invoice_items ii ON ii.invoice_id = f.id
                                      WHERE {$adv} AND {$final} AND ii.advance_invoice_id IS NULL AND {$deduction}) dl
                              GROUP BY dl.adv_id) ln ON ln.adv_id = p.id
                  LEFT JOIN (SELECT a.id AS adv_id, SUM(f.advance_paid_amount) AS amount
                               FROM invoices a
                               JOIN invoices f ON f.supplier_id = {$s} AND f.parent_invoice_id = a.id
                              WHERE {$adv} AND {$final}
                              GROUP BY a.id) hd ON hd.adv_id = p.id
                  LEFT JOIN (SELECT a.id AS adv_id,
                                    SUM(CASE WHEN acur.code = 'CZK' OR a.exchange_rate IS NULL OR a.exchange_rate <= 0 THEN iad.amount
                                             ELSE ROUND(iad.amount / a.exchange_rate, 2) END) AS amount
                               FROM invoices a
                               JOIN currencies acur ON acur.id = a.currency_id
                               JOIN invoice_advance_deductions iad ON iad.supplier_id = {$s} AND iad.advance_invoice_id = a.id
                               JOIN invoices f ON f.id = iad.final_invoice_id
                              WHERE {$adv} AND {$final}{$pairPosted}
                              GROUP BY a.id) pr ON pr.adv_id = p.id
                  LEFT JOIN (SELECT x.adv_id, COUNT(DISTINCT f.id) AS cnt,
                                    GROUP_CONCAT(DISTINCT CONCAT(f.id, ':', COALESCE(f.varsymbol, '')) ORDER BY f.id SEPARATOR '|') AS docs
                               FROM (SELECT a.id AS adv_id, f0.id AS final_id
                                       FROM invoices a JOIN invoices f0 ON f0.supplier_id = {$s} AND f0.parent_invoice_id = a.id
                                      WHERE {$adv}
                                     UNION
                                     SELECT a.id, ii.invoice_id
                                       FROM invoices a JOIN invoice_items ii ON ii.advance_invoice_id = a.id
                                      WHERE {$adv} AND {$deduction}
                                     UNION
                                     SELECT a.id, iad.final_invoice_id
                                       FROM invoices a
                                       JOIN invoice_advance_deductions iad ON iad.supplier_id = {$s} AND iad.advance_invoice_id = a.id
                                      WHERE {$adv}) x
                               JOIN invoices f ON f.id = x.final_id
                              WHERE {$final}
                              GROUP BY x.adv_id) fin ON fin.adv_id = p.id
                 WHERE " . $advance('p');
    }

    /**
     * Přijaté zálohy: zálohové faktury a samostatné DDKP použité jako záloha (zrcadlo vydané strany).
     *
     * @param array<string,mixed> $filter
     * @param array{accounting_mode:string, vat_payer:bool} $supplier
     */
    private function receivedBaseSql(int $s, string $asOf, array $filter, array $supplier, bool $applyFilters): string
    {
        $live = self::LIVE;
        $tol = self::TOLERANCE;
        $extra = $applyFilters ? $this->partnerSql('vendor_id', $filter) : '';
        $advance = static fn (string $x): string => "{$x}.supplier_id = {$s} AND {$x}.status {$live} AND {$x}.issue_date <= {$asOf}"
            . " AND ({$x}.document_kind = 'advance' OR ({$x}.document_kind = 'tax_document' AND {$x}.parent_purchase_invoice_id IS NULL))"
            . str_replace('{x}', $x, $extra);
        $adv = $advance('a');
        $finalDate = 'COALESCE(f.tax_date, f.issue_date)';
        $final = "f.supplier_id = {$s} AND f.status {$live} AND {$finalDate} <= {$asOf}";
        $bank = PurchaseSettledExpr::bankAmountSql('pm', 'bt', 'bs', 'a', 'acur');
        $cash = PurchaseSettledExpr::cashAmountSql('cd', 'a', 'acur');
        $pairPosted = $supplier['accounting_mode'] === 'double_entry'
            ? " AND (pad.source = 'document' OR " . SaldoRepository::advanceDeductionCountsSql('pad', 'purchase_invoice', $asOf) . ')' : '';
        $docNo = static fn (string $alias): string => "COALESCE(NULLIF({$alias}.vendor_invoice_number, ''), NULLIF({$alias}.varsymbol, ''), CONCAT('#', {$alias}.id))";

        return "SELECT p.id, p.vendor_id AS partner_id, cur.code AS currency,
                       {$docNo('p')} AS number, p.varsymbol AS internal_number,
                       p.payment_variable_symbol AS payment_vs, p.issue_date, p.due_date,
                       p.total_with_vat AS amount, p.exchange_rate, p.vendor_is_vat_payer,
                       " . self::partnerNameSql('c') . " AS partner_name,
                       CASE WHEN p.paid_amount_invoice_ccy > 0 AND (p.paid_at IS NULL OR p.paid_at <= {$asOf}) THEN p.paid_amount_invoice_ccy
                            WHEN COALESCE(bk.amount, 0) + COALESCE(ch.amount, 0) > {$tol} THEN COALESCE(bk.amount, 0) + COALESCE(ch.amount, 0)
                            WHEN p.status = 'paid' AND (p.paid_at IS NULL OR p.paid_at <= {$asOf}) THEN p.total_with_vat
                            ELSE 0 END AS paid,
                       COALESCE(LEAST(bk.first_on, COALESCE(ch.first_on, bk.first_on)), ch.first_on,
                                CASE WHEN p.paid_at <= {$asOf} THEN p.paid_at END) AS first_paid_on,
                       COALESCE(GREATEST(bk.last_on, COALESCE(ch.last_on, bk.last_on)), ch.last_on,
                                CASE WHEN p.paid_at <= {$asOf} THEN p.paid_at END) AS paid_on,
                       CASE WHEN p.document_kind = 'tax_document' THEN CONCAT(p.id, ':', {$docNo('p')}) ELSE td.docs END AS tax_documents,
                       CASE WHEN p.document_kind = 'tax_document' THEN 1 ELSE COALESCE(td.cnt, 0) END AS td_count,
                       CASE WHEN p.document_kind = 'tax_document' THEN p.total_without_vat ELSE COALESCE(td.base, 0) END AS td_base,
                       CASE WHEN p.document_kind = 'tax_document' THEN p.total_vat ELSE COALESCE(td.vat, 0) END AS td_vat,
                       COALESCE(ln.base, 0) AS ln_base, COALESCE(ln.vat, 0) AS ln_vat, COALESCE(ln.gross, 0) AS ln_gross,
                       COALESCE(hd.amount, 0) AS hd_amount, COALESCE(pr.amount, 0) AS pair_amount,
                       fin.docs AS finals, COALESCE(fin.cnt, 0) AS final_count
                  FROM purchase_invoices p
                  JOIN currencies cur ON cur.id = p.currency_id
                  LEFT JOIN clients c ON c.id = p.vendor_id
                  LEFT JOIN (SELECT a.id AS adv_id, SUM({$bank}) AS amount, MIN(bt.posted_at) AS first_on, MAX(bt.posted_at) AS last_on
                               FROM purchase_invoices a
                               JOIN currencies acur ON acur.id = a.currency_id
                               JOIN payment_matches pm ON pm.supplier_id = {$s} AND pm.purchase_invoice_id = a.id
                               JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
                               JOIN bank_statements bs ON bs.id = bt.statement_id
                              WHERE {$adv} AND bt.posted_at <= {$asOf}
                              GROUP BY a.id) bk ON bk.adv_id = p.id
                  LEFT JOIN (SELECT a.id AS adv_id, SUM({$cash}) AS amount, MIN(cd.issue_date) AS first_on, MAX(cd.issue_date) AS last_on
                               FROM purchase_invoices a
                               JOIN currencies acur ON acur.id = a.currency_id
                               JOIN cash_documents cd ON cd.purchase_invoice_id = a.id AND cd.supplier_id = {$s}
                              WHERE {$adv} AND cd.status = 'posted' AND cd.issue_date <= {$asOf}
                              GROUP BY a.id) ch ON ch.adv_id = p.id
                  LEFT JOIN (SELECT a.id AS adv_id, COUNT(*) AS cnt, SUM(t.total_without_vat) AS base, SUM(t.total_vat) AS vat,
                                    GROUP_CONCAT(CONCAT(t.id, ':', {$docNo('t')}) ORDER BY t.issue_date, t.id SEPARATOR '|') AS docs
                               FROM purchase_invoices a
                               JOIN purchase_invoices t ON t.supplier_id = {$s} AND t.parent_purchase_invoice_id = a.id
                              WHERE {$adv} AND t.document_kind = 'tax_document' AND t.status {$live}
                                AND COALESCE(t.tax_date, t.issue_date) <= {$asOf}
                              GROUP BY a.id) td ON td.adv_id = p.id
                  LEFT JOIN (SELECT a.id AS adv_id, SUM(-pii.total_without_vat) AS base, SUM(-pii.total_vat) AS vat,
                                    SUM(-pii.total_with_vat) AS gross
                               FROM purchase_invoices a
                               JOIN purchase_invoice_items pii ON pii.advance_purchase_invoice_id = a.id
                               JOIN purchase_invoices f ON f.id = pii.purchase_invoice_id
                              WHERE {$adv} AND {$final} AND f.id <> a.id AND " . PurchaseAdvanceDeduction::deductionLineSql('pii') . "
                              GROUP BY a.id) ln ON ln.adv_id = p.id
                  LEFT JOIN (SELECT a.id AS adv_id, SUM(LEAST(f.advance_paid_amount, f.total_with_vat)) AS amount
                               FROM purchase_invoices a
                               JOIN purchase_invoices f ON f.supplier_id = {$s} AND f.advance_purchase_invoice_id = a.id
                              WHERE {$adv} AND {$final} AND NOT " . PurchaseAdvanceDeduction::finalHasDeductionSql('f') . "
                              GROUP BY a.id) hd ON hd.adv_id = p.id
                  LEFT JOIN (SELECT a.id AS adv_id,
                                    SUM(COALESCE(pad.amount_foreign,
                                        CASE WHEN acur.code = 'CZK' OR a.exchange_rate IS NULL OR a.exchange_rate <= 0 THEN pad.amount
                                             ELSE ROUND(pad.amount / a.exchange_rate, 2) END)) AS amount
                               FROM purchase_invoices a
                               JOIN currencies acur ON acur.id = a.currency_id
                               JOIN purchase_advance_deductions pad ON pad.supplier_id = {$s} AND pad.advance_invoice_id = a.id
                               JOIN purchase_invoices f ON f.id = pad.final_invoice_id
                              WHERE {$adv} AND {$final}{$pairPosted}
                                AND (pad.source <> 'document'
                                     OR NOT EXISTS (SELECT 1 FROM purchase_invoice_items dx
                                                     WHERE dx.purchase_invoice_id = f.id AND dx.advance_purchase_invoice_id = a.id
                                                       AND dx.total_with_vat < 0))
                              GROUP BY a.id) pr ON pr.adv_id = p.id
                  LEFT JOIN (SELECT x.adv_id, COUNT(DISTINCT f.id) AS cnt,
                                    GROUP_CONCAT(DISTINCT CONCAT(f.id, ':', {$docNo('f')}) ORDER BY f.id SEPARATOR '|') AS docs
                               FROM (SELECT a.id AS adv_id, f0.id AS final_id
                                       FROM purchase_invoices a
                                       JOIN purchase_invoices f0 ON f0.supplier_id = {$s} AND f0.advance_purchase_invoice_id = a.id
                                      WHERE {$adv}
                                     UNION
                                     SELECT a.id, pii.purchase_invoice_id
                                       FROM purchase_invoices a JOIN purchase_invoice_items pii ON pii.advance_purchase_invoice_id = a.id
                                      WHERE {$adv} AND pii.total_with_vat < 0
                                     UNION
                                     SELECT a.id, pad.final_invoice_id
                                       FROM purchase_invoices a
                                       JOIN purchase_advance_deductions pad ON pad.supplier_id = {$s} AND pad.advance_invoice_id = a.id
                                      WHERE {$adv}) x
                               JOIN purchase_invoices f ON f.id = x.final_id
                              WHERE {$final} AND f.id <> x.adv_id
                              GROUP BY x.adv_id) fin ON fin.adv_id = p.id
                 WHERE " . $advance('p');
    }

    /**
     * Filtr partnera a měny nad zálohou; `{x}` nahradí volající aliasem zálohy.
     *
     * @param array<string,mixed> $filter
     */
    private function partnerSql(string $partnerColumn, array $filter): string
    {
        $sql = '';
        if ($filter['partner_id'] !== null) {
            $sql .= " AND {x}.{$partnerColumn} = " . (int) $filter['partner_id'];
        }
        return $sql;
    }

    private static function partnerNameSql(string $alias): string
    {
        return "COALESCE(NULLIF({$alias}.company_name, ''), NULLIF(TRIM(CONCAT_WS(' ', {$alias}.first_name, {$alias}.last_name)), ''), '')";
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function mapRow(array $row, string $side, bool $vatPayer): array
    {
        $paid = round((float) $row['paid'], 2);
        $drawn = round((float) $row['drawn'], 2);
        $remaining = round((float) $row['remaining'], 2);
        $tdCount = (int) $row['td_count'];
        $state = match (true) {
            $remaining < -self::TOLERANCE => self::STATE_OVERDRAWN,
            $paid <= self::TOLERANCE => self::STATE_UNPAID,
            $drawn > self::TOLERANCE => self::STATE_PARTIALLY_DRAWN,
            $tdCount > 0 => self::STATE_PAID_WITH_TAX_DOCUMENT,
            $vatPayer && ($side === self::SIDE_ISSUED || (int) ($row['vendor_is_vat_payer'] ?? 0) === 1)
                => self::STATE_PAID_WITHOUT_TAX_DOCUMENT,
            default => self::STATE_PAID,
        };
        return [
            'id'                   => (int) $row['id'],
            'side'                 => $side,
            'number'               => (string) $row['number'],
            'internal_number'      => $row['internal_number'] !== null && $row['internal_number'] !== '' ? (string) $row['internal_number'] : null,
            'partner_id'           => (int) $row['partner_id'],
            'partner_name'         => (string) $row['partner_name'],
            'payment_vs'           => $row['payment_vs'] !== null && $row['payment_vs'] !== '' ? (string) $row['payment_vs'] : null,
            'issue_date'           => (string) $row['issue_date'],
            'due_date'             => (string) $row['due_date'],
            'currency'             => (string) $row['currency'],
            'amount'               => round((float) $row['amount'], 2),
            'paid'                 => $paid,
            'paid_on'              => $row['paid_on'] !== null ? (string) $row['paid_on'] : null,
            'unpaid'               => round((float) $row['unpaid'], 2),
            'tax_documents'        => self::docs($row['tax_documents'] ?? null),
            'finals'               => self::docs($row['finals'] ?? null),
            'drawn'                => $drawn,
            'remaining'            => $remaining,
            'remaining_base'       => $tdCount > 0 ? round((float) $row['remaining_base'], 2) : null,
            'remaining_vat'        => $tdCount > 0 ? round((float) $row['remaining_vat'], 2) : null,
            'remaining_on_account' => round((float) $row['remaining_oa'], 2),
            'remaining_czk'        => $row['remaining_czk'] !== null ? round((float) $row['remaining_czk'], 2) : null,
            'age_days'             => (int) $row['age_days'],
            'state'                => $state,
        ];
    }

    /** @return list<array{id:int, number:string}> */
    private static function docs(?string $packed): array
    {
        if ($packed === null || $packed === '') {
            return [];
        }
        $out = [];
        foreach (explode('|', $packed) as $part) {
            [$id, $number] = array_pad(explode(':', $part, 2), 2, '');
            if ((int) $id > 0) {
                $out[] = ['id' => (int) $id, 'number' => $number !== '' ? $number : '#' . $id];
            }
        }
        return $out;
    }
}
