<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Match;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use PDO;

/**
 * Návrhy pro příchozí platbu, která neodpovídá jedné faktuře:
 *
 * - výplata z terminálu, brány nebo dobírek ({@see GatewayPayout}) za víc faktur
 *   z jednoho nebo několika dnů prodeje, i různých odběratelů a po odečtení poplatku;
 * - průběžná platba na souhrnnou fakturu tržeb měsíce: stejný plátce dřív hradil
 *   faktury téhož odběratele, nebo jde o výplatu a měsíc má jedinou otevřenou fakturu.
 *
 * Vždy jen návrh k potvrzení, automaticky se podle něj nepáruje.
 */
final class PayoutCandidates
{
    /** Nejvyšší poplatek zpracovatele, který se ještě nabídne k zaúčtování. */
    public const MAX_FEE_RATIO = 0.03;
    private const DAYS_BACK = 7;
    private const MAX_SALE_DAYS = 4;
    private const MAX_INVOICES = 60;
    private const SUBSET_POOL = 18;
    private const MAX_SUBSETS = 3;
    private const HISTORY_MIN_PAYMENTS = 2;

    public function __construct(
        private readonly Connection $db,
        private readonly SubsetSumSolver $solver,
    ) {}

    /**
     * @param array<string,mixed> $tx
     * @param list<array<string,mixed>> $rows otevřené vydané doklady v okně platby
     * @return list<array<string,mixed>>
     */
    public function candidatesFor(int $supplierId, array $tx, array $rows, float $amount, string $currency, string $posted): array
    {
        $open = [];
        foreach ($rows as $row) {
            $remaining = round((float) $row['amount_to_pay'] - (float) ($row['paid_total'] ?? 0.0), 2);
            if ($remaining <= 0.0 || (string) $row['invoice_type'] !== 'invoice'
                || strtoupper((string) $row['currency']) !== $currency || empty($row['issue_date'])) {
                continue;
            }
            $open[] = ['converted' => $remaining, 'date' => substr((string) $row['issue_date'], 0, 10), 'row' => $row];
        }
        if ($open === []) return [];
        $posted = substr($posted, 0, 10);
        $payout = GatewayPayout::detect(
            isset($tx['counterparty_name']) ? (string) $tx['counterparty_name'] : null,
            isset($tx['description']) ? (string) $tx['description'] : null,
            $amount,
        );
        $out = $payout === null ? [] : $this->salesOfDays($open, $payout, $amount, $currency, $posted);
        return [...$out, ...$this->monthlyInvoice($supplierId, $tx, $open, $payout, $amount, $currency, $posted)];
    }

    /**
     * @param list<array{converted:float,date:string,row:array<string,mixed>}> $open
     * @return list<array<string,mixed>>
     */
    private function salesOfDays(array $open, GatewayPayout $payout, float $amount, string $currency, string $posted): array
    {
        $byDay = [];
        foreach ($open as $item) $byDay[$item['date']][] = $item;
        $found = [];
        foreach ($this->windows($payout, $posted) as [$from, $to]) {
            $items = [];
            foreach ($byDay as $day => $list) {
                if ($day >= $from && $day <= $to) $items = [...$items, ...$list];
            }
            foreach ($this->groups($items) as $group) {
                $sum = round(array_sum(array_column($group, 'converted')), 2);
                if ($this->fits($sum, $payout, $amount, $currency)) {
                    $found[] = $group;
                }
            }
            if ($found === [] && $payout->gross !== null && count($items) <= self::SUBSET_POOL) {
                // Část dne zaplatili hotově nebo převodem: hrubou tržbu terminálu dá jen výběr faktur.
                $subsets = $this->solver->findSubsets($items, $payout->gross, 0.015, 1, count($items), self::MAX_SUBSETS + 1);
                if (count($subsets) <= self::MAX_SUBSETS) $found = $subsets;
            }
        }
        $unique = [];
        foreach ($found as $items) {
            $candidate = $this->candidate($items, $amount, $currency);
            $unique[implode(',', $candidate['invoice_ids'] ?? [$candidate['invoice_id']])] = $candidate;
        }
        return array_values($unique);
    }

    /**
     * Všechny faktury dnů a zvlášť faktury jednotlivých způsobů úhrady: terminál vyplácí jen
     * platby kartou, ostatní faktury téhož dne zaplatili zákazníci jinak.
     *
     * @param list<array{converted:float,date:string,row:array<string,mixed>}> $items
     * @return list<list<array{converted:float,date:string,row:array<string,mixed>}>>
     */
    private function groups(array $items): array
    {
        if ($items === [] || count($items) > self::MAX_INVOICES) return [];
        $byMethod = [];
        foreach ($items as $item) $byMethod[(string) ($item['row']['payment_method'] ?? '')][] = $item;
        return count($byMethod) > 1 ? [$items, ...array_values($byMethod)] : [$items];
    }

    /** @return list<array{0:string,1:string}> */
    private function windows(GatewayPayout $payout, string $posted): array
    {
        if ($payout->saleDate !== null) {
            return [[$payout->saleDate, $payout->saleDate]];
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $posted);
        if ($day === false) return [];
        $windows = [];
        for ($end = 0; $end <= self::DAYS_BACK; $end++) {
            for ($length = 1; $length <= self::MAX_SALE_DAYS && $end + $length - 1 <= self::DAYS_BACK; $length++) {
                $windows[] = [
                    $day->modify('-' . ($end + $length - 1) . ' days')->format('Y-m-d'),
                    $day->modify("-{$end} days")->format('Y-m-d'),
                ];
            }
        }
        return $windows;
    }

    private function fits(float $sum, GatewayPayout $payout, float $amount, string $currency): bool
    {
        if ($payout->gross !== null) {
            return abs($sum - $payout->gross) < 0.015;
        }
        $gap = round($sum - $amount, 2);
        $maxFee = $currency === FxPaymentSettlement::LOCAL_CURRENCY ? round($sum * self::MAX_FEE_RATIO, 2) : 0.0;
        return $gap > -0.015 && $gap <= max(0.015, $maxFee);
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    private function candidate(array $items, float $amount, string $currency): array
    {
        usort($items, static fn (array $a, array $b): int => (int) $a['row']['id'] <=> (int) $b['row']['id']);
        $sum = round(array_sum(array_column($items, 'converted')), 2);
        $fee = round($sum - $amount, 2);
        $ids = array_map(static fn (array $item): int => (int) $item['row']['id'], $items);
        $parties = array_values(array_unique(array_map(static fn (array $item): string => (string) ($item['row']['party'] ?? ''), $items)));
        $clients = array_unique(array_map(static fn (array $item): int => (int) $item['row']['client_id'], $items));
        $single = count($items) === 1;
        $signals = ['payout_sum' => MatchScorer::W_PAYOUT_SUM];
        if ($fee <= FxPaymentSettlement::AMOUNT_TOLERANCE) $signals['amount_remaining'] = MatchScorer::W_AMOUNT_REMAINING;
        return [
            'type' => $single ? 'invoice' : 'split',
            'invoice_id' => $single ? $ids[0] : null,
            'invoice_ids' => $single ? null : $ids,
            'purchase_invoice_id' => null,
            'signals' => $signals,
            'flags' => $fee > FxPaymentSettlement::AMOUNT_TOLERANCE ? ['payout', 'fee_gap'] : ['payout'],
            'fee_amount' => $fee > FxPaymentSettlement::AMOUNT_TOLERANCE ? $fee : null,
            'overpayment_amount' => null,
            'display' => [
                'ref' => implode(', ', array_map(static fn (array $item): string => (string) ($item['row']['ref'] ?? ''), $items)),
                'party' => count($clients) === 1 ? ($parties[0] ?: null) : null,
                'amount' => $sum, 'amount_now' => null, 'currency' => $currency,
                'due_date' => $items[0]['row']['due_date'] !== null ? (string) $items[0]['row']['due_date'] : null,
                'paid' => false,
            ],
            '_date_distance' => 0,
        ];
    }

    /**
     * @param array<string,mixed> $tx
     * @param list<array{converted:float,date:string,row:array<string,mixed>}> $open
     * @return list<array<string,mixed>>
     */
    private function monthlyInvoice(int $supplierId, array $tx, array $open, ?GatewayPayout $payout, float $amount, string $currency, string $posted): array
    {
        // Souhrnná faktura se vystavuje ke konci měsíce prodejů nebo hned po něm, poslední
        // výplata přijde začátkem dalšího měsíce.
        $month = substr($posted, 0, 7);
        $previous = date('Y-m', (int) strtotime($month . '-01 -1 day'));
        $sameMonth = [];
        foreach ($open as $item) {
            if ($item['converted'] <= $amount + FxPaymentSettlement::AMOUNT_TOLERANCE) continue;
            $issued = substr($item['date'], 0, 7);
            if ($issued === $month || ($issued === $previous && (int) substr($posted, 8, 2) <= 5)) $sameMonth[] = $item;
        }
        if ($sameMonth === []) return [];
        $payer = $this->payerClient($supplierId, $tx, $posted);
        if ($payer !== null) {
            $items = array_values(array_filter($sameMonth, static fn (array $item): bool => (int) $item['row']['client_id'] === $payer));
        } else {
            $items = $payout !== null && count($sameMonth) === 1 ? $sameMonth : [];
        }
        // Výplata za prodeje bývá za kalendářní měsíc: přednost má faktura měsíce platby.
        $current = array_values(array_filter($items, static fn (array $item): bool => str_starts_with($item['date'], $month)));
        if ($current !== []) $items = $current;
        $out = [];
        foreach (array_slice($items, 0, 3) as $item) {
            $row = $item['row'];
            $out[] = [
                'type' => 'invoice', 'invoice_id' => (int) $row['id'], 'invoice_ids' => null, 'purchase_invoice_id' => null,
                'signals' => ['payer_history' => $payer !== null ? MatchScorer::W_PAYER_HISTORY : MatchScorer::SUGGEST_SCORE],
                'flags' => ['partial_payment'],
                'fee_amount' => null, 'overpayment_amount' => null,
                'display' => [
                    'ref' => ($row['ref'] ?? '') !== '' ? (string) $row['ref'] : null,
                    'party' => ($row['party'] ?? '') !== '' ? (string) $row['party'] : null,
                    'amount' => $item['converted'], 'amount_now' => null, 'currency' => $currency,
                    'due_date' => $row['due_date'] !== null ? (string) $row['due_date'] : null, 'paid' => false,
                ],
                '_date_distance' => abs((int) ((strtotime($item['date']) - strtotime($posted)) / 86400)),
            ];
        }
        return $out;
    }

    /**
     * Odběratel, jehož faktury dosud hradil tento plátce. Platí jen jednoznačná historie:
     * účet zpracovatele karet, přes který chodí platby různých odběratelů, nic neříká.
     *
     * @param array<string,mixed> $tx
     */
    private function payerClient(int $supplierId, array $tx, string $posted): ?int
    {
        $account = trim((string) ($tx['counterparty_account'] ?? ''));
        $name = trim((string) ($tx['counterparty_name'] ?? ''));
        if ($account === '' && $name === '') return null;
        $stmt = $this->db->pdo()->prepare(
            'SELECT i.client_id, COUNT(DISTINCT bt.id) AS n
               FROM bank_transactions bt
               JOIN invoice_payments ip ON ip.bank_transaction_id = bt.id
               JOIN invoices i ON i.id = ip.invoice_id
              WHERE i.supplier_id = ? AND bt.id <> ? AND bt.amount > 0
                AND bt.posted_at BETWEEN DATE_SUB(?, INTERVAL 1 YEAR) AND ?
                AND ' . ($account !== '' ? 'bt.counterparty_account = ? AND COALESCE(bt.counterparty_bank, \'\') = ?' : 'bt.counterparty_name = ?') . '
              GROUP BY i.client_id LIMIT 2'
        );
        $stmt->execute([
            $supplierId, (int) $tx['id'], $posted, $posted,
            ...($account !== '' ? [$account, trim((string) ($tx['counterparty_bank'] ?? ''))] : [$name]),
        ]);
        $clients = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return count($clients) === 1 && (int) $clients[0]['n'] >= self::HISTORY_MIN_PAYMENTS ? (int) $clients[0]['client_id'] : null;
    }
}
