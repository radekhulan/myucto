<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Match;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Bank\BankMessageNormalizer;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use MyInvoice\Service\Bank\PurchasePaymentKinds;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Invoice\InvoiceRetention;
use MyInvoice\Service\Invoice\InvoiceOtherItemPayments;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use PDO;

final class MatchCandidateProvider
{
    private const LOCAL_CURRENCY = FxPaymentSettlement::LOCAL_CURRENCY;
    private const AMOUNT_TOLERANCE = FxPaymentSettlement::AMOUNT_TOLERANCE;
    private const DAY_WINDOW = 14;
    private const FALLBACK_DAY_WINDOW = 90;
    private const SPLIT_POOL_PER_CLIENT = 14;
    private const SPLIT_MAX_INVOICES = 6;
    private const FEW_OPEN_DOCUMENTS = 10;
    private const POOL_LIMIT = 300;

    public function __construct(
        private readonly Connection $db,
        private readonly CounterpartyMapService $counterpartyMap,
        private readonly SubsetSumSolver $solver,
        private readonly MatchScorer $scorer,
    ) {}

    /** @param array<string,mixed> $tx @return list<array<string,mixed>> */
    public function candidatesFor(int $supplierId, array $tx): array
    {
        if ($supplierId <= 0 || (int) ($tx['id'] ?? 0) <= 0) return [];
        if (\MyInvoice\Service\Bank\BankNoticeLifecycle::isSuperseded($this->db->pdo(), (int) $tx['id'])) return [];
        $amount = abs((float) ($tx['amount'] ?? 0.0));
        if ($amount <= 0.0) return [];
        if (\MyInvoice\Service\Bank\Card\CardNumberMask::isFioCardSymbol($tx)) {
            $tx['variable_symbol'] = null;
        }
        $incoming = (float) $tx['amount'] > 0.0;
        $side = $incoming ? 'incoming' : 'outgoing';
        $currency = strtoupper((string) ($tx['currency'] ?? $tx['statement_currency'] ?? self::LOCAL_CURRENCY));
        $posted = (string) ($tx['posted_at'] ?? date('Y-m-d'));
        $accountMap = $this->counterpartyMap->lookup(
            $supplierId,
            (string) ($tx['counterparty_account'] ?? ''),
            (string) ($tx['counterparty_bank'] ?? ''),
            $side,
        );
        $rows = $incoming
            ? $this->issuedPool($supplierId, $posted)
            : $this->purchasePool($supplierId, $posted);
        // Firma se stovkami otevřených dokladů: starší doklad se do nejbližších 300 nevejde,
        // i když jeho částka sedí přesně.
        if (count($rows) >= self::POOL_LIMIT) {
            $known = array_fill_keys(array_map('intval', array_column($rows, 'id')), true);
            foreach ($incoming ? $this->issuedPoolScan($supplierId, $posted, $amount) : $this->purchasePool($supplierId, $posted, $amount) as $row) {
                if (!isset($known[(int) $row['id']])) $rows[] = $row;
            }
        }
        $txCard = isset($tx['card_last4']) && \MyInvoice\Service\Bank\Card\CardNumberMask::isValidLast4((string) $tx['card_last4'])
            ? (string) $tx['card_last4']
            : null;
        // Faktury čerpající zálohy jen odpočtovým řádkem (víc záloh, bez vazby dokladu): jeden dotaz.
        $drawingByLines = $incoming
            ? \MyInvoice\Service\Invoice\AdvanceDrawLinks::drawingByLines($this->db->pdo(), array_map(
                static fn (array $row): int => (string) ($row['invoice_type'] ?? '') === 'invoice' && empty($row['parent_invoice_id']) ? (int) $row['id'] : 0,
                $rows,
            ))
            : [];
        $base = [];
        foreach ($rows as $row) {
            // Doklad placený jinou známou kartou firmy není kandidát ani pro návrh (viz StatementMatcher).
            if (!$incoming && $this->cards()->isOtherCard($supplierId, $txCard, $row['card_last4'] ?? null)) {
                continue;
            }
            // Platba neuhrazené zálohy se nenavrhuje na konečnou fakturu, která ji vyúčtovává.
            if (!$incoming && !empty($row['advance_purchase_invoice_id'])
                && (new \MyInvoice\Service\Bank\AdvanceFinalMatchGuard($this->db))
                    ->purchaseViolation($supplierId, (int) $row['id'], $amount) !== null) {
                continue;
            }
            // Zrcadlo vydané strany: platba neuhrazené proformy se nenavrhuje na vyúčtovací fakturu.
            if ($incoming && (string) ($row['invoice_type'] ?? '') === 'invoice'
                && (!empty($row['parent_invoice_id']) || isset($drawingByLines[(int) $row['id']]))
                && (new \MyInvoice\Service\Bank\AdvanceFinalMatchGuard($this->db))
                    ->issuedViolation($supplierId, (int) $row['id'], $amount) !== null) {
                continue;
            }
            $candidate = $this->singleCandidate($tx, $row, $amount, $currency, $posted, $accountMap, $incoming);
            if ($candidate !== null) $base[] = $candidate;
        }

        $this->addUniqueVsTypoSignals($base, (string) ($tx['variable_symbol'] ?? ''));
        $this->addUniqueAmountSignal($base, $rows, $amount, $currency);
        $ranked = [];
        foreach ($base as $candidate) {
            $ranked[] = $this->finalize($candidate);
        }
        if ($incoming) {
            $ranked = array_merge($ranked, $this->splitCandidates($base, $tx, $amount, $currency, $accountMap));
            $known = $this->candidateKeys($ranked);
            foreach ($this->payouts()->candidatesFor($supplierId, $tx, $rows, $amount, $currency, $posted) as $candidate) {
                $candidate = $this->finalize($candidate);
                $key = $this->candidateKeys([$candidate]);
                $same = array_intersect(array_keys($known), array_keys($key));
                if ($same === []) {
                    $ranked[] = $candidate;
                    continue;
                }
                $index = $known[reset($same)];
                if ((float) $candidate['score'] > (float) $ranked[$index]['score']) {
                    $ranked[$index] = $candidate;
                }
            }
        }
        usort($ranked, self::compareRanked(...));
        $ranked = array_slice($ranked, 0, 8);
        foreach ($ranked as &$candidate) unset($candidate['_client_id'], $candidate['_remaining'], $candidate['_converted'], $candidate['_ref_digits'], $candidate['_date_distance'], $candidate['_promoted'], $candidate['_sort_date']);
        unset($candidate);
        return $ranked;
    }

    /**
     * Pořadí návrhů: skóre, při stejném skóre nejstarší neuhrazený doklad podle splatnosti
     * (opakované platby stejné částky se hradí v pořadí dokladů), pak blízkost data a ID.
     *
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    private static function compareRanked(array $a, array $b): int
    {
        $score = (float) $b['score'] <=> (float) $a['score'];
        if ($score !== 0) return $score;
        $dateA = (string) ($a['_sort_date'] ?? '');
        $dateB = (string) ($b['_sort_date'] ?? '');
        if ($dateA !== '' && $dateB !== '' && $dateA !== $dateB) return strcmp($dateA, $dateB);
        return ((int) ($a['_date_distance'] ?? 9999) <=> (int) ($b['_date_distance'] ?? 9999))
            ?: ((int) ($a['invoice_id'] ?? $a['purchase_invoice_id'] ?? 0) <=> (int) ($b['invoice_id'] ?? $b['purchase_invoice_id'] ?? 0));
    }

    /** Otevřené stavy vydaného dokladu, ze kterých se berou kandidáti. */
    private const ISSUED_OPEN_STATUSES = ['issued', 'sent', 'reminded'];

    /**
     * Nejbližších 300 otevřených vydaných dokladů ke dni platby podle splatnosti
     * (`ORDER BY |splatnost − den platby|, id DESC`), v okně ± FALLBACK_DAY_WINDOW dní
     * podle splatnosti nebo vystavení.
     *
     * Jedno ORDER BY přes celé okno index nepoužije: firma s tisíci otevřených faktur by
     * pro každý pohyb řadila všechny (u 30 000 faktur v jednom měsíci kolem 45 ms na
     * pohyb). Okno se proto dělí na disjunktní větve, které index
     * (supplier_id, status, due_date, id) čte rovnou ve výsledném pořadí: pro každý stav
     * splatnost do dne platby (pozpátku) a po něm, plus doklady se splatností mimo okno
     * a vystavením v něm. Každá větev vrátí svých prvních 300 a ty se seřadí stejným
     * výrazem. Prvních 300 celku je v prvních 300 své větve, takže výsledek je totožný
     * s jedním dotazem přes celé okno. U firmy s malým počtem otevřených dokladů je
     * jednoduchý dotaz rychlejší než sedm větví, proto se větve použijí až od
     * ISSUED_POOL_BRANCHED_FROM otevřených dokladů; obě cesty vrací totéž.
     *
     * @return list<array<string,mixed>>
     */
    private function issuedPool(int $supplierId, string $posted): array
    {
        if (!$this->hasLargeIssuedPool($supplierId)) {
            return $this->issuedPoolScan($supplierId, $posted);
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($posted, 0, 10));
        if ($day === false) {
            return [];
        }
        $from = $day->modify('-' . self::FALLBACK_DAY_WINDOW . ' days')->format('Y-m-d');
        $dayStr = $day->format('Y-m-d');
        $to = $day->modify('+' . self::FALLBACK_DAY_WINDOW . ' days')->format('Y-m-d');
        $base = "SELECT 'invoice' AS candidate_type, i.id, i.client_id, i.varsymbol AS ref, i.payment_variable_symbol AS payment_vs,
                        i.amount_to_pay, i.paid_total, i.invoice_type, i.status,
                        i.exchange_rate, i.import_amount_to_pay_czk, i.issue_date, i.due_date, cur.code AS currency,
                        c.company_name AS party, i.parent_invoice_id, i.retention_amount, i.retention_due_date, i.payment_method
                   FROM invoices i
                   JOIN currencies cur ON cur.id = i.currency_id
                   JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
                  WHERE i.supplier_id = ? AND i.invoice_type IN ('invoice','proforma')
                    AND " . InvoiceOtherItemPayments::notLinkedSql('i');
        $branches = [];
        $params = [];
        foreach (self::ISSUED_OPEN_STATUSES as $status) {
            $branches[] = "SELECT * FROM ({$base} AND i.status = ? AND i.due_date BETWEEN ? AND ?
                             ORDER BY i.due_date DESC, i.id DESC LIMIT 300) b";
            array_push($params, $supplierId, $status, $from, $dayStr);
            $branches[] = "SELECT * FROM ({$base} AND i.status = ? AND i.due_date > ? AND i.due_date <= ?
                             ORDER BY i.due_date ASC, i.id DESC LIMIT 300) b";
            array_push($params, $supplierId, $status, $dayStr, $to);
        }
        $statusList = implode(',', array_fill(0, count(self::ISSUED_OPEN_STATUSES), '?'));
        $branches[] = "SELECT * FROM ({$base} AND i.status IN ({$statusList})
                         AND (i.due_date IS NULL OR i.due_date NOT BETWEEN ? AND ?)
                         AND i.issue_date BETWEEN ? AND ?
                         ORDER BY ABS(DATEDIFF(i.due_date, ?)), i.id DESC LIMIT 300) b";
        array_push($params, $supplierId, ...self::ISSUED_OPEN_STATUSES);
        array_push($params, $from, $to, $from, $to, $dayStr);

        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM (' . implode(' UNION ALL ', $branches) . ') pool
              ORDER BY ABS(DATEDIFF(due_date, ?)), id DESC LIMIT 300'
        );
        $stmt->execute([...$params, $dayStr]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Od tolika otevřených vydaných dokladů se kandidáti čtou po indexovaných větvích. */
    private const ISSUED_POOL_BRANCHED_FROM = 1000;

    /** @var array<int, bool> Velikost se mění pomalu a ovlivňuje jen rychlost, ne výsledek. */
    private array $largeIssuedPool = [];

    private function hasLargeIssuedPool(int $supplierId): bool
    {
        if (!isset($this->largeIssuedPool[$supplierId])) {
            $statuses = implode(',', array_fill(0, count(self::ISSUED_OPEN_STATUSES), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT COUNT(*) FROM invoices WHERE supplier_id = ? AND status IN ({$statuses})"
            );
            $stmt->execute([$supplierId, ...self::ISSUED_OPEN_STATUSES]);
            $this->largeIssuedPool[$supplierId] = (int) $stmt->fetchColumn() >= self::ISSUED_POOL_BRANCHED_FROM;
        }
        return $this->largeIssuedPool[$supplierId];
    }

    /**
     * Týž výsledek jako {@see issuedPool()} jedním dotazem, s částkou jen doklady na ni.
     *
     * @return list<array<string,mixed>>
     */
    private function issuedPoolScan(int $supplierId, string $posted, ?float $exactAmount = null): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 'invoice' AS candidate_type, i.id, i.client_id, i.varsymbol AS ref, i.payment_variable_symbol AS payment_vs,
                    i.amount_to_pay, i.paid_total, i.invoice_type, i.status,
                    i.exchange_rate, i.import_amount_to_pay_czk, i.issue_date, i.due_date, cur.code AS currency,
                    c.company_name AS party, i.parent_invoice_id, i.retention_amount, i.retention_due_date, i.payment_method
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
               JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
              WHERE i.supplier_id = ?
                AND i.status IN ('issued','sent','reminded')
                AND i.invoice_type IN ('invoice','proforma')
                AND " . InvoiceOtherItemPayments::notLinkedSql('i') . "
                AND (ABS(DATEDIFF(i.due_date, ?)) <= ? OR ABS(DATEDIFF(i.issue_date, ?)) <= ?)
                " . ($exactAmount === null ? '' : 'AND ABS(i.amount_to_pay - i.paid_total - ?) < 0.005') . "
              ORDER BY ABS(DATEDIFF(i.due_date, ?)), i.id DESC LIMIT 300"
        );
        $stmt->execute([
            $supplierId, $posted, self::FALLBACK_DAY_WINDOW, $posted, self::FALLBACK_DAY_WINDOW,
            ...($exactAmount === null ? [] : [$exactAmount]), $posted,
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Otevřené přijaté doklady a k nim zálohy uhrazené jen evidenčně, které vyúčtovává
     * konečná faktura. Obě množiny jsou disjunktní (jiný stav), proto jdou dvěma větvemi
     * přes UNION ALL: v jednom WHERE spojeném přes OR s odvozenou tabulkou `fin` MariaDB
     * nepoužila index stavu a procházela všechny přijaté doklady firmy na každý pohyb.
     *
     * S částkou vrátí jen doklady na ni.
     *
     * @return list<array<string,mixed>>
     */
    private function purchasePool(int $supplierId, string $posted, ?float $exactAmount = null): array
    {
        $branch = static fn (string $statusCondition): string =>
            "SELECT 'purchase_invoice' AS candidate_type, p.id, p.vendor_id AS client_id,
                    COALESCE(NULLIF(p.vendor_invoice_number,''), p.varsymbol) AS ref,
                    p.amount_to_pay,
                    (" . PurchaseSettledExpr::settled('p') . ") AS paid_total,
                    p.document_kind AS invoice_type, p.status, p.exchange_rate,
                    p.issue_date, p.due_date, cur.code AS currency, c.company_name AS party, p.card_last4,
                    COALESCE(p.advance_purchase_invoice_id,
                             (SELECT MIN(lnk.advance_invoice_id) FROM purchase_advance_deductions lnk
                               WHERE lnk.supplier_id = p.supplier_id AND lnk.final_invoice_id = p.id
                                 AND lnk.source = '" . PurchaseAdvanceLinks::SOURCE . "')) AS advance_purchase_invoice_id,
                    fin.final_ref
               FROM purchase_invoices p
               JOIN currencies cur ON cur.id = p.currency_id
               JOIN clients c ON c.id = p.vendor_id AND c.supplier_id = p.supplier_id
               -- Konečná faktura, která zálohu vyúčtovává (hlavičkou i jako jedna z víc záloh):
               -- platba pod JEJÍM VS je u neuhrazené zálohy platbou zálohy
               -- (AdvanceFinalMatchGuard ji na fakturu nepustí).
               LEFT JOIN (SELECT l.advance_id,
                                 MIN(COALESCE(NULLIF(f.vendor_invoice_number, ''), f.varsymbol)) AS final_ref
                            FROM (" . PurchaseAdvanceLinks::linksSql((string) $supplierId) . ") l
                            JOIN purchase_invoices f ON f.id = l.final_id
                           WHERE f.supplier_id = ? AND f.status <> 'cancelled'
                           GROUP BY l.advance_id) fin ON fin.advance_id = p.id
              WHERE p.supplier_id = ?
                AND {$statusCondition}
                AND " . PurchasePaymentKinds::bankPayableSql('p') . "
                AND (ABS(DATEDIFF(p.due_date, ?)) <= ? OR ABS(DATEDIFF(p.issue_date, ?)) <= ?)"
                . ($exactAmount === null ? '' : ' AND ABS(p.amount_to_pay - ?) < 0.005');
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM (' . $branch("p.status IN ('received','booked')") . ' UNION ALL '
            // Záloha uhrazená jen evidenčně (stav paid bez jakékoli úhrady), kterou
            // vyúčtovává konečná faktura: platba k ní pořád patří.
            . $branch("p.document_kind = 'advance' AND p.status = 'paid' AND fin.advance_id IS NOT NULL
                       AND ABS(" . PurchaseSettledExpr::settled('p') . ') < 0.005')
            . ') pool ORDER BY ABS(DATEDIFF(due_date, ?)), id DESC LIMIT 300'
        );
        $window = [$posted, self::FALLBACK_DAY_WINDOW, $posted, self::FALLBACK_DAY_WINDOW, ...($exactAmount === null ? [] : [$exactAmount])];
        $stmt->execute([$supplierId, $supplierId, ...$window, $supplierId, $supplierId, ...$window, $posted]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @param array<string,mixed> $tx @param array<string,mixed> $row @param array<string,mixed>|null $map */
    private function singleCandidate(array $tx, array $row, float $amount, string $txCurrency, string $posted, ?array $map, bool $incoming): ?array
    {
        $remaining = round((float) $row['amount_to_pay'] - (float) ($row['paid_total'] ?? 0.0), 2);
        if ($remaining <= 0.0) return null;
        $invoiceCurrency = strtoupper((string) $row['currency']);
        $converted = $this->toTransactionCurrency($remaining, $invoiceCurrency, IssuedCzkAmounts::settlementRate($row), $txCurrency);
        if ($converted === null) return null;
        $converted = round($converted, 2);
        $fx = $invoiceCurrency !== $txCurrency;
        $tol = $fx
            ? FxPaymentSettlement::matchTolerance($converted, self::AMOUNT_TOLERANCE, ($tx['card_last4'] ?? null) !== null)
            : self::AMOUNT_TOLERANCE;
        $signals = [];
        $flags = $fx ? ['currency_mismatch'] : [];
        $vs = VariableSymbolNormalizer::forMatching((string) ($tx['variable_symbol'] ?? ''));
        $refDigits = VariableSymbolNormalizer::forMatching((string) ($row['ref'] ?? ''));
        // Vydaná faktura může nést samostatný platební VS (#249) — shoda s ním je stejně
        // silná jako shoda s číslem dokladu.
        $paymentVsDigits = VariableSymbolNormalizer::forMatching((string) ($row['payment_vs'] ?? ''));
        $vsExact = $vs !== '' && (($refDigits !== '' && $vs === $refDigits) || ($paymentVsDigits !== '' && $vs === $paymentVsDigits));
        // VS konečné faktury, která zálohu vyúčtovává: dokud záloha uhrazená není, je to
        // platba zálohy — návrh míří na zálohu (konečnou fakturu vyřadil strážce výš).
        $finalRefDigits = VariableSymbolNormalizer::forMatching((string) ($row['final_ref'] ?? ''));
        if (!$vsExact && $vs !== '' && $finalRefDigits !== '' && $vs === $finalRefDigits) {
            $vsExact = true;
            $flags[] = 'advance_of_final';
        }
        if ($vsExact) $signals['vs_exact'] = MatchScorer::W_VS_EXACT;
        $amountExact = abs($amount - $converted) <= $tol;
        // Faktura s pozastávkou (migrace 2409): očekávaná platba je částka k úhradě nyní
        // ({@see InvoiceRetention::payableNow()}), ne celý zůstatek včetně pozastávky.
        $amountNow = null;
        if (!$amountExact && (string) $row['candidate_type'] === 'invoice' && InvoiceRetention::has($row)) {
            $payable = InvoiceRetention::payableNow($row, substr($posted, 0, 10));
            if ($payable > 0.0 && $payable < $remaining - 0.005) {
                $convertedNow = $this->toTransactionCurrency($payable, $invoiceCurrency, IssuedCzkAmounts::settlementRate($row), $txCurrency);
                if ($convertedNow !== null && abs($amount - round($convertedNow, 2)) <= $tol) {
                    $amountExact = true;
                    $amountNow = $payable;
                    $flags[] = 'retention_now';
                }
            }
        }
        if ($amountExact) $signals['amount_remaining'] = MatchScorer::W_AMOUNT_REMAINING;
        $message = $this->transactionMessage((string) ($tx['description'] ?? '') . ' ' . (string) ($tx['bank_ref'] ?? ''));
        $rawRefDigits = VariableSymbolNormalizer::digits((string) ($row['ref'] ?? ''));
        if (strlen($rawRefDigits) >= 4 && str_contains($message, $rawRefDigits)) {
            $signals['invoice_no_in_message'] = MatchScorer::W_INVOICE_NO_IN_MSG;
        }
        $promoted = $map !== null && $map['promoted'] && (int) $map['client_id'] === (int) $row['client_id'];
        if ($promoted) $signals['known_account'] = MatchScorer::W_KNOWN_ACCOUNT;
        if ($this->nameSimilarity((string) ($tx['counterparty_name'] ?? ''), (string) ($row['party'] ?? '')) > 0.2) {
            $signals['name_fuzzy'] = MatchScorer::W_NAME_FUZZY;
        }
        $dateDistance = $this->dayDistance($posted, (string) ($row['due_date'] ?? $row['issue_date'] ?? $posted));
        // Kartou se platí při nákupu, ne ke splatnosti.
        if (!$incoming && ($tx['card_last4'] ?? null) !== null && !empty($row['issue_date'])) {
            $dateDistance = min($dateDistance, $this->dayDistance($posted, (string) $row['issue_date']));
        }
        if ($dateDistance <= 5) $signals['due_proximity'] = MatchScorer::W_DUE_PROXIMITY;
        $overpayment = $amountNow !== null ? 0.0 : $amount - $converted;
        if ($overpayment > $tol && ($vsExact || $promoted)) $flags[] = 'overpayment';
        $proforma = $incoming
            ? (string) $row['invoice_type'] === 'proforma'
            : (string) $row['invoice_type'] === 'advance';
        if ($proforma) $flags[] = 'proforma';
        if ($signals === [] || (!isset($signals['amount_remaining']) && !$vsExact && !$promoted)) return null;
        $isIssued = (string) $row['candidate_type'] === 'invoice';
        // Platební brána nebo banka pošle fakturu (s VS nebo číslem ve zprávě) nižší
        // o stržený poplatek: nabídne se rozdíl zaúčtovat na 568 jako u více faktur.
        // Nedoplatek od samotného odběratele poplatek není, proto jen u brány/banky.
        $fee = null;
        if ($isIssued && $incoming && !$fx && !$amountExact && $txCurrency === self::LOCAL_CURRENCY
            && ($vsExact || isset($signals['invoice_no_in_message']))
            && PaymentGatewayCounterparty::matches((string) ($tx['counterparty_name'] ?? ''), $message)) {
            $gap = round($converted - $amount, 2);
            if ($gap > self::AMOUNT_TOLERANCE && $gap <= round($converted * 0.03, 2)) {
                $fee = $gap;
                $flags[] = 'fee_gap';
            }
        }
        return [
            'type' => $isIssued ? 'invoice' : 'purchase_invoice',
            'invoice_id' => $isIssued ? (int) $row['id'] : null,
            'invoice_ids' => null,
            'purchase_invoice_id' => $isIssued ? null : (int) $row['id'],
            'signals' => $signals,
            'flags' => array_values(array_unique($flags)),
            'fee_amount' => $fee,
            'overpayment_amount' => $overpayment > $tol ? round($overpayment, 2) : null,
            'display' => [
                'ref' => ($row['ref'] ?? '') !== '' ? (string) $row['ref'] : null,
                'party' => ($row['party'] ?? '') !== '' ? (string) $row['party'] : null,
                'amount' => $remaining,
                'amount_now' => $amountNow,
                'currency' => $invoiceCurrency,
                'due_date' => $row['due_date'] !== null ? (string) $row['due_date'] : null,
                'paid' => false,
            ],
            '_client_id' => (int) $row['client_id'],
            '_remaining' => $remaining,
            '_converted' => $converted,
            '_ref_digits' => $refDigits,
            '_date_distance' => $dateDistance,
            '_promoted' => $promoted,
            '_sort_date' => substr((string) ($row['due_date'] ?? $row['issue_date'] ?? ''), 0, 10),
        ];
    }

    /** @param list<array<string,mixed>> $candidates */
    private function addUniqueVsTypoSignals(array &$candidates, string $rawVs): void
    {
        $vs = VariableSymbolNormalizer::forMatching($rawVs);
        if ($vs === '' || strlen($vs) < 4) return;
        $matches = [];
        foreach ($candidates as $index => $candidate) {
            $ref = (string) ($candidate['_ref_digits'] ?? '');
            if ($ref !== '' && !isset($candidate['signals']['vs_exact'])
                && isset($candidate['signals']['amount_remaining']) && levenshtein($vs, $ref) <= 1) {
                $matches[] = $index;
            }
        }
        if (count($matches) !== 1) return;
        $index = $matches[0];
        $candidates[$index]['signals']['vs_typo'] = MatchScorer::W_VS_LEVENSHTEIN;
        $candidates[$index]['flags'][] = 'vs_typo';
    }

    /**
     * Platba bez použitelného symbolu a jména: přesná částka, kterou má v celém
     * okně jediný otevřený doklad. Zvedá jen kandidáta, který by jinak zůstal pod hranicí
     * návrhu; o automatickém spárování nerozhoduje.
     *
     * @param list<array<string,mixed>> $candidates
     * @param list<array<string,mixed>> $rows
     */
    private function addUniqueAmountSignal(array &$candidates, array $rows, float $amount, string $currency): void
    {
        // Kulatá částka se opakuje; něco říká, jen když je otevřených dokladů pár.
        if (fmod(round($amount * 100), 10000.0) === 0.0 && count($rows) > self::FEW_OPEN_DOCUMENTS) return;
        $matches = [];
        foreach ($candidates as $index => $candidate) {
            if (isset($candidate['signals']['amount_remaining'])) $matches[] = $index;
        }
        if (count($matches) !== 1) return;
        $index = $matches[0];
        if (($candidates[$index]['display']['currency'] ?? null) !== $currency
            || $this->scorer->score($candidates[$index]['signals']) >= MatchScorer::SUGGEST_SCORE) {
            return;
        }
        $candidates[$index]['signals']['amount_unique'] = MatchScorer::W_AMOUNT_UNIQUE;
    }

    /**
     * @param list<array<string,mixed>> $candidates
     * @return array<string,int>
     */
    private function candidateKeys(array $candidates): array
    {
        $keys = [];
        foreach ($candidates as $index => $candidate) {
            $ids = array_map('intval', ($candidate['type'] ?? '') === 'split'
                ? (array) ($candidate['invoice_ids'] ?? [])
                : [(int) ($candidate['invoice_id'] ?? 0)]);
            sort($ids);
            $keys[implode(',', $ids)] = $index;
        }
        return $keys;
    }

    private ?\MyInvoice\Service\Bank\Card\CardPaymentCandidates $cardCandidates = null;

    private function cards(): \MyInvoice\Service\Bank\Card\CardPaymentCandidates
    {
        return $this->cardCandidates ??= new \MyInvoice\Service\Bank\Card\CardPaymentCandidates($this->db);
    }

    private ?PayoutCandidates $payoutCandidates = null;

    private function payouts(): PayoutCandidates
    {
        return $this->payoutCandidates ??= new PayoutCandidates($this->db, $this->solver);
    }

    /** @param list<array<string,mixed>> $base @param array<string,mixed> $tx @param array<string,mixed>|null $map @return list<array<string,mixed>> */
    private function splitCandidates(array $base, array $tx, float $amount, string $currency, ?array $map): array
    {
        $byClient = [];
        foreach ($base as $candidate) {
            if ($candidate['type'] !== 'invoice' || in_array('currency_mismatch', $candidate['flags'], true)) continue;
            $byClient[(int) $candidate['_client_id']][] = [
                'converted' => (float) $candidate['_converted'],
                'candidate' => $candidate,
            ];
        }
        $out = [];
        foreach ($byClient as $clientId => $items) {
            $items = array_slice($items, 0, self::SPLIT_POOL_PER_CLIENT);
            $exact = $this->solver->findSubsets($items, $amount, self::AMOUNT_TOLERANCE, 2, self::SPLIT_MAX_INVOICES);
            foreach ($exact as $combo) $out[] = $this->buildSplit($combo, $tx, $amount, $currency, $map, (int) $clientId, false);
            if ($currency === self::LOCAL_CURRENCY) {
                $feeTolerance = max(self::AMOUNT_TOLERANCE, round($amount * 0.031, 2));
                $feeCombos = $this->solver->findSubsets($items, $amount, $feeTolerance, 2, self::SPLIT_MAX_INVOICES);
                foreach ($feeCombos as $combo) {
                    $sum = array_sum(array_column($combo, 'converted'));
                    $gap = round($sum - $amount, 2);
                    if ($gap > self::AMOUNT_TOLERANCE && $gap <= round($sum * 0.03, 2)) {
                        $out[] = $this->buildSplit($combo, $tx, $amount, $currency, $map, (int) $clientId, true);
                    }
                }
            }
        }
        $unique = [];
        foreach ($out as $candidate) {
            $key = implode(',', $candidate['invoice_ids']) . ':' . ($candidate['fee_amount'] === null ? 'exact' : 'fee');
            $unique[$key] = $candidate;
        }
        $candidates = array_values($unique);
        $exactCount = count(array_filter($candidates, static fn (array $candidate): bool => $candidate['fee_amount'] === null));
        if ($exactCount > 1) {
            foreach ($candidates as &$candidate) {
                if ($candidate['fee_amount'] === null) $candidate['deterministic_core'] = false;
            }
            unset($candidate);
        }
        return $candidates;
    }

    /** @param list<array{converted:float,candidate:array<string,mixed>}> $combo @param array<string,mixed> $tx @param array<string,mixed>|null $map @return array<string,mixed> */
    private function buildSplit(array $combo, array $tx, float $amount, string $currency, ?array $map, int $clientId, bool $fee): array
    {
        $ids = [];
        $signals = ['subset_sum' => MatchScorer::W_SUBSET_SUM];
        $flags = [];
        $sum = 0.0;
        $refs = [];
        $party = null;
        $due = null;
        $hasProforma = false;
        foreach ($combo as $item) {
            $candidate = $item['candidate'];
            $ids[] = (int) $candidate['invoice_id'];
            $sum += (float) $item['converted'];
            $refs[] = (string) ($candidate['display']['ref'] ?? '');
            $party ??= $candidate['display']['party'] ?? null;
            $due ??= $candidate['display']['due_date'] ?? null;
            if (isset($candidate['signals']['vs_exact'])) $signals['vs_exact'] = MatchScorer::W_VS_EXACT;
            if (isset($candidate['signals']['invoice_no_in_message'])) $signals['invoice_no_in_message'] = MatchScorer::W_INVOICE_NO_IN_MSG;
            if (isset($candidate['signals']['name_fuzzy'])) $signals['name_fuzzy'] = MatchScorer::W_NAME_FUZZY;
            if (isset($candidate['signals']['due_proximity'])) $signals['due_proximity'] = MatchScorer::W_DUE_PROXIMITY;
            if (in_array('proforma', $candidate['flags'], true)) $hasProforma = true;
        }
        if ($map !== null && $map['promoted'] && (int) $map['client_id'] === $clientId) $signals['known_account'] = MatchScorer::W_KNOWN_ACCOUNT;
        if ($fee) $flags[] = 'fee_gap';
        if ($hasProforma) $flags[] = 'proforma';
        $candidate = [
            'type' => 'split', 'invoice_id' => null, 'invoice_ids' => $ids, 'purchase_invoice_id' => null,
            'signals' => $signals, 'flags' => $flags,
            'fee_amount' => $fee ? round($sum - $amount, 2) : null, 'overpayment_amount' => null,
            'display' => ['ref' => implode(', ', array_filter($refs)), 'party' => $party,
                'amount' => round($sum, 2), 'currency' => $currency, 'due_date' => $due, 'paid' => false],
            '_client_id' => $clientId, '_remaining' => round($sum, 2), '_converted' => round($sum, 2),
            '_ref_digits' => '', '_date_distance' => 0, '_promoted' => isset($signals['known_account']),
        ];
        return $this->finalize($candidate);
    }

    /** @param array<string,mixed> $candidate @return array<string,mixed> */
    private function finalize(array $candidate): array
    {
        $candidate['score'] = $this->scorer->score($candidate['signals']);
        $candidate['deterministic_core'] = $this->scorer->hasDeterministicCore($candidate['signals'], $candidate['flags']);
        if (($candidate['type'] ?? '') !== 'split' && !isset($candidate['signals']['amount_remaining'])) {
            $candidate['deterministic_core'] = false;
        }
        return $candidate;
    }

    private function toTransactionCurrency(float $remaining, string $invoiceCurrency, float $rate, string $txCurrency): ?float
    {
        if ($invoiceCurrency === $txCurrency) return $remaining;
        if ($txCurrency === self::LOCAL_CURRENCY && $rate > 0.0) {
            return FxPaymentSettlement::expectedLocalAmount($remaining, $rate);
        }
        return null;
    }

    private function dayDistance(string $a, string $b): int
    {
        $at = strtotime($a); $bt = strtotime($b);
        return $at === false || $bt === false ? 9999 : (int) floor(abs($at - $bt) / 86400);
    }

    private function nameSimilarity(string $a, string $b): float
    {
        $ta = $this->nameTokens($a); $tb = $this->nameTokens($b);
        if ($ta === [] || $tb === []) return 0.0;
        return count(array_intersect($ta, $tb)) / count(array_unique(array_merge($ta, $tb)));
    }

    /** @var array<string, list<string>> */
    private array $nameTokenCache = [];

    /**
     * Tokeny jména pro podobnost. Kandidátů je na pohyb až 300 a jméno pohybu i
     * opakující se odběratelé by se jinak transliterovali znovu pro každý řádek.
     *
     * @return list<string>
     */
    private function nameTokens(string $value): array
    {
        if (isset($this->nameTokenCache[$value])) {
            return $this->nameTokenCache[$value];
        }
        if (count($this->nameTokenCache) >= 5000) {
            $this->nameTokenCache = [];
        }
        $upper = mb_strtoupper($value, 'UTF-8');
        $upper = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $upper) ?: $upper;
        $upper = preg_replace('/[^A-Z0-9]+/', ' ', $upper) ?? '';
        $stop = ['SRO','AS','INC','LTD','LLC','GMBH','VOS','SPOL','THE','AND','CZ','CZE','SK','SVK','DE','DEU','PRAHA','BRNO'];
        return $this->nameTokenCache[$value] = array_values(array_unique(array_filter(
            preg_split('/\s+/', trim($upper)) ?: [],
            static fn (string $v): bool => strlen($v) >= 3 && !in_array($v, $stop, true),
        )));
    }

    private ?string $messageSource = null;
    private string $message = '';

    /** Zpráva pohybu bez mezer pro hledání čísla dokladu; počítá se jednou na pohyb, ne na kandidáta. */
    private function transactionMessage(string $source): string
    {
        if ($this->messageSource !== $source) {
            $this->messageSource = $source;
            $this->message = preg_replace('/\s+/', '', BankMessageNormalizer::normalizeKeepDigits($source)) ?? '';
        }
        return $this->message;
    }
}
