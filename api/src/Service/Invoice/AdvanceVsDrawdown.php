<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Infrastructure\Database\Connection;

/**
 * Návrh čerpání záloh podle variabilního symbolu (typicky roční vyúčtování dodavatele energií:
 * měsíční zálohy i vyúčtování nesou jako platební VS číslo zákazníka nebo odběrného místa, nebo
 * ho vyúčtování nese jako párovací symbol záloh, viz {@see AdvancePartialDrawdown::finalVsKey()}).
 *
 * Návrh tvoří zálohy téhož odběratele a měny, které {@see AdvancePartialDrawdown::candidates()}
 * označí jako `suggested` (shoda VS, vystavené nejpozději k DUZP faktury, s nevyčerpanou částkou
 * a zaúčtovanou úhradou). Odečítají se celé ({@see AdvancePartialDrawdown::applyFull()}), takže
 * vyúčtování smí skončit přeplatkem ({@see AdvanceOverpaymentPolicy}).
 *
 * Zálohy se stejným VS na kartě JINÉHO odběratele téže firmy (zdvojená karta zákazníka) se jen
 * ukážou jako upozornění s odkazem na kartu: čerpat zálohu jiného odběratele nejde.
 *
 * Všechno je omezené na firmu (`supplier_id`). Oprávnění a zámky období hlídá volající akce.
 */
final class AdvanceVsDrawdown
{
    /** Nejvíc faktur v jednom hromadném náhledu nebo čerpání. */
    /** Dávka hromadné akce: každá faktura stojí desítky dotazů (kandidáti, DDKP, čerpání), UI větší výběr posílá po dávkách. */
    public const MAX_INVOICES = 50;

    private const TOLERANCE = 0.01;
    private const OTHER_CLIENTS_LIMIT = 10;

    /** @var array<int, bool> povolení přeplatku k vrácení podle firmy (v rámci jednoho požadavku) */
    private array $refundAllowed = [];

    public function __construct(
        private readonly Connection $db,
        private readonly AdvancePartialDrawdown $drawdown,
    ) {}

    /** Smí firma vystavit vyúčtování s přeplatkem k vrácení (`supplier.allow_refund_invoices`)? */
    public function refundAllowed(int $supplierId): bool
    {
        return $this->refundAllowed[$supplierId] ??= $this->drawdown->refundAllowed($supplierId);
    }

    /**
     * Návrh pro dialog čerpání záloh jedné faktury.
     *
     * @return array{variable_symbol:?string, suggested_ids:list<int>, suggested_gross:float,
     *               header_advance_paid:float, header_advance_matches:?bool, refund_allowed:bool,
     *               other_clients:list<array{client_id:int, client_name:string, advances:int, total_with_vat:float}>}
     */
    public function suggestions(int $supplierId, int $invoiceId): array
    {
        $invoice = $this->invoice($supplierId, $invoiceId);
        if ($invoice === null) {
            throw new \DomainException('Faktura nenalezena.');
        }
        $suggested = array_values(array_filter(
            $this->drawdown->candidates($supplierId, $invoiceId),
            static fn (array $c): bool => $c['suggested'],
        ));
        $gross = round(array_sum(array_column($suggested, 'available')), 2);
        $header = round((float) ($invoice['advance_paid_amount'] ?? 0), 2);
        $vsKey = AdvancePartialDrawdown::finalVsKey($invoice);
        return [
            'variable_symbol'        => self::displayVs($invoice),
            'suggested_ids'          => array_map(static fn (array $c): int => (int) $c['id'], $suggested),
            'suggested_gross'        => $gross,
            'header_advance_paid'    => $header,
            'header_advance_matches' => abs($header) < self::TOLERANCE ? null : abs($header - $gross) <= self::TOLERANCE,
            'refund_allowed'         => $this->refundAllowed($supplierId),
            'other_clients'          => $this->otherClients($supplierId, (int) $invoice['client_id'], $vsKey),
        ];
    }

    /**
     * Náhled hromadného odečtení záloh podle VS pro vybrané faktury (v pořadí zadání).
     *
     * @param list<int> $invoiceIds
     * @return list<array<string,mixed>>
     */
    public function preview(int $supplierId, array $invoiceIds): array
    {
        $out = [];
        foreach (self::normalizeIds($invoiceIds) as $invoiceId) {
            $out[] = $this->previewOne($supplierId, $invoiceId);
        }
        return $out;
    }

    /**
     * Náhled jedné faktury: zálohy k odečtení celé, výsledná částka k úhradě (záporná =
     * přeplatek k vrácení) a důvod, proč se faktura přeskočí (`ready = false`).
     *
     * @return array{invoice_id:int, varsymbol:?string, status:?string, client_id:?int, client_name:?string,
     *               currency:?string, variable_symbol:?string, amount_to_pay:float, advances:list<array{id:int, varsymbol:?string, issue_date:string, available:float}>,
     *               advances_gross:float, amount_to_pay_after:float, overpayment:float, replace_header_advance:bool,
     *               ready:bool, reason:?string, message:?string,
     *               other_clients:list<array{client_id:int, client_name:string, advances:int, total_with_vat:float}>}
     */
    public function previewOne(int $supplierId, int $invoiceId): array
    {
        $invoice = $this->invoice($supplierId, $invoiceId);
        $row = [
            'invoice_id'             => $invoiceId,
            'varsymbol'              => $invoice['varsymbol'] ?? null,
            'status'                 => $invoice['status'] ?? null,
            'client_id'              => isset($invoice['client_id']) ? (int) $invoice['client_id'] : null,
            'client_name'            => $invoice['client_name'] ?? null,
            'currency'               => $invoice['currency'] ?? null,
            'variable_symbol'        => $invoice !== null ? self::displayVs($invoice) : null,
            'amount_to_pay'          => round((float) ($invoice['amount_to_pay'] ?? 0), 2),
            'advances'               => [],
            'advances_gross'         => 0.0,
            'amount_to_pay_after'    => round((float) ($invoice['amount_to_pay'] ?? 0), 2),
            'overpayment'            => 0.0,
            'replace_header_advance' => false,
            'ready'                  => false,
            'reason'                 => null,
            'message'                => null,
            'other_clients'          => [],
        ];
        if ($invoice === null) {
            return self::skip($row, 'not_found', 'Faktura nenalezena.');
        }
        $vsKey = AdvancePartialDrawdown::finalVsKey($invoice);
        if ($vsKey !== '') {
            $row['other_clients'] = $this->otherClients($supplierId, (int) $invoice['client_id'], $vsKey);
        }
        try {
            $candidates = $this->drawdown->candidates($supplierId, $invoiceId);
        } catch (\DomainException $e) {
            return self::skip($row, 'not_drawable', $e->getMessage());
        }
        if ($vsKey === '') {
            return self::skip($row, 'no_variable_symbol', 'Faktura nemá variabilní symbol, podle kterého by šlo zálohy dohledat.');
        }
        $matched = array_values(array_filter($candidates, static fn (array $c): bool => $c['vs_match']));
        $suggested = array_values(array_filter($matched, static fn (array $c): bool => $c['suggested']));
        if ($suggested === []) {
            if (array_filter($matched, static fn (array $c): bool => !$c['receipt_posted'] && (float) $c['available'] > self::TOLERANCE) !== []) {
                return self::skip($row, 'receipt_not_posted', 'Zálohy se stejným VS nemají zaúčtovanou úhradu (banka nebo pokladna). Zaúčtujte nejdřív úhrady záloh.');
            }
            if (array_filter($matched, static fn (array $c): bool => !empty($c['saldo_blocked']) && (float) $c['available'] > self::TOLERANCE) !== []) {
                return self::skip($row, 'saldo_drawn', 'Zálohy se stejným VS čerpá konečná faktura v saldokontu (převod nebo Vyrovnat). Zbytek zálohy vyrovnejte v saldokontu, odpočet na faktuře by čerpání zdvojil.');
            }
            if (array_filter($matched, static fn (array $c): bool => (float) $c['drawn'] > 0.0) !== []) {
                return self::skip($row, 'already_drawn', 'Faktura už zálohy se stejným VS čerpá.');
            }
            return self::skip($row, 'no_match', $row['other_clients'] !== []
                ? 'Zálohy se stejným VS jsou jen na kartě jiného odběratele.'
                : 'Odběratel nemá nevyčerpané zálohy se stejným VS vystavené nebo uhrazené do DUZP faktury.');
        }
        $gross = round(array_sum(array_column($suggested, 'available')), 2);
        $header = round((float) ($invoice['advance_paid_amount'] ?? 0), 2);
        $row['advances'] = array_map(static fn (array $c): array => [
            'id'         => (int) $c['id'],
            'varsymbol'  => $c['varsymbol'],
            'issue_date' => (string) $c['issue_date'],
            'available'  => (float) $c['available'],
        ], $suggested);
        $row['advances_gross'] = $gross;
        if (abs($header) >= self::TOLERANCE) {
            if (abs($header - $gross) > self::TOLERANCE) {
                return self::skip($row, 'header_advance_mismatch', sprintf(
                    'Faktura odečítá v hlavičce úhradu záloh %.2f, zálohy se stejným VS ale dávají %.2f s DPH. Zkontrolujte čerpání v detailu faktury.',
                    $header,
                    $gross,
                ));
            }
            $row['replace_header_advance'] = true;
        }
        $after = round((float) $invoice['amount_to_pay'] - $gross + ($row['replace_header_advance'] ? $header : 0.0), 2);
        $row['amount_to_pay_after'] = $after;
        $row['overpayment'] = $after < 0 ? round(-$after, 2) : 0.0;
        if ($row['overpayment'] > 0.0 && !$this->refundAllowed($supplierId)) {
            return self::skip($row, RefundNotAllowedException::ERROR_CODE, RefundNotAllowedException::forOverpayment($row['overpayment'])->getMessage());
        }
        $row['ready'] = true;
        return $row;
    }

    /**
     * Zálohy se stejným VS na kartách jiných odběratelů firmy (upozornění na zdvojenou kartu
     * zákazníka). VS zálohy je platební VS, jinak její číslo, shodně s `vs_match` kandidátů
     * ({@see AdvancePartialDrawdown::candidates()}). Obě větve jdou po indexech
     * `(supplier_id, payment_variable_symbol_match_key)` a `(supplier_id, varsymbol_match_key)`.
     *
     * @return list<array{client_id:int, client_name:string, advances:int, total_with_vat:float}>
     */
    public function otherClients(int $supplierId, int $clientId, string $vsKey): array
    {
        if ($vsKey === '') {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT p.client_id,
                    COALESCE(NULLIF(c.company_name, ''), TRIM(CONCAT_WS(' ', c.first_name, c.last_name))) AS client_name,
                    COUNT(*) AS advances, SUM(p.total_with_vat) AS total_with_vat
               FROM (SELECT id FROM invoices
                      WHERE supplier_id = ? AND payment_variable_symbol_match_key = ? AND invoice_type = 'proforma'
                     UNION
                     SELECT id FROM invoices
                      WHERE supplier_id = ? AND varsymbol_match_key = ? AND payment_variable_symbol_match_key IS NULL
                        AND invoice_type = 'proforma') m
               JOIN invoices p ON p.id = m.id
               JOIN clients c ON c.id = p.client_id AND c.supplier_id = p.supplier_id
              WHERE p.status NOT IN ('draft', 'cancelled') AND p.client_id <> ?
              GROUP BY p.client_id, client_name
              ORDER BY advances DESC, p.client_id
              LIMIT " . self::OTHER_CLIENTS_LIMIT
        );
        $stmt->execute([$supplierId, $vsKey, $supplierId, $vsKey, $clientId]);
        return array_map(static fn (array $r): array => [
            'client_id'      => (int) $r['client_id'],
            'client_name'    => (string) $r['client_name'],
            'advances'       => (int) $r['advances'],
            'total_with_vat' => round((float) $r['total_with_vat'], 2),
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param list<mixed> $ids
     * @return list<int>
     */
    public static function normalizeIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $out[(int) $id] = true;
            }
        }
        if (count($out) > self::MAX_INVOICES) {
            throw new \InvalidArgumentException(sprintf('Najednou lze zpracovat nejvýš %d faktur.', self::MAX_INVOICES));
        }
        return array_keys($out);
    }

    /** @return ?array<string,mixed> */
    private function invoice(int $supplierId, int $invoiceId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id, i.client_id, i.status, i.invoice_type, i.varsymbol, i.payment_variable_symbol, i.advance_pairing_symbol,
                    i.amount_to_pay, i.advance_paid_amount, cur.code AS currency,
                    COALESCE(NULLIF(c.company_name, ''), TRIM(CONCAT_WS(' ', c.first_name, c.last_name))) AS client_name
               FROM invoices i
               LEFT JOIN currencies cur ON cur.id = i.currency_id
               LEFT JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
              WHERE i.id = ? AND i.supplier_id = ?"
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $invoice */
    private static function displayVs(array $invoice): ?string
    {
        foreach (['advance_pairing_symbol', 'payment_variable_symbol', 'varsymbol'] as $key) {
            $vs = trim((string) ($invoice[$key] ?? ''));
            if ($vs !== '') {
                return $vs;
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function skip(array $row, string $reason, string $message): array
    {
        return ['ready' => false, 'reason' => $reason, 'message' => $message] + $row;
    }
}
