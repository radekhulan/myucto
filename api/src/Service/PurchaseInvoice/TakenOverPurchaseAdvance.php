<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\JournalLineAmount;
use MyInvoice\Service\Accounting\PurchasePayableAccount;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use PDO;

final class TakenOverPurchaseAdvance
{
    /**
     * Účty poskytnutých záloh v převzatém zápisu: provozní, na dlouhodobý majetek a na zásoby.
     * MyÚčto samo účtuje zálohy na 314 ({@see \MyInvoice\Service\Accounting\AdvancePaidAccount}),
     * programy, ze kterých se převádí, i na ostatní.
     */
    public const ADVANCE_ACCOUNTS = ['314', '051', '052', '053', '151', '152', '153'];

    public function __construct(private readonly Connection $db) {}

    /**
     * Čerpání zálohy, kterou propojená faktura už odečetla ve zdrojovém účetnictví, v měně
     * zálohy. 0 = zdroj zálohu neodečetl, nebo výši odpočtu zápis nedokládá ({@see deduction()}).
     */
    public function deductedAmount(int $supplierId, int $advanceId, int $finalId): float
    {
        return $this->deduction($supplierId, $advanceId, $finalId)['amount'] ?? 0.0;
    }

    /**
     * Odpočet zálohy v živém převzatém zápisu faktury, tedy kredit na účtu záloh. Null = zdroj
     * ji neodečetl, vazba z převodu fakturu jen doprovází. Zápisy ani vazby převodu tímto čtením
     * nepřepisujeme.
     *
     * `net` true = závazek v zápisu je celá částka faktury, ta je tedy už po odpočtu a podruhé se
     * neodečte. False = faktura je v plné ceně a závazek je o odpočet nižší: hlavička ho po úhradě
     * zálohy odečíst má, nejvýš v téhle výši. Null = zápis zálohu odečítá, ale závazek neodpovídá ani
     * jednomu (víc účtů závazku, jiná částka), takže nejde poznat, jestli je faktura po odpočtu.
     *
     * `amount` null = kolik připadá na tuhle zálohu, zápis nedokládá: valutový řádek bez částky
     * v měně zálohy (částečné čerpání se od kurzového rozdílu nepozná), odpočet vyšší než záloha
     * nebo z více účtů (zápis odečítá víc záloh), záloha s daňovým dokladem k platbě. Čerpání se
     * nedopočítává a záloha zůstává ke kontrole ({@see PurchaseAdvanceDraw::sourceDrawUnverified()}).
     *
     * `header` = uhrazená záloha v hlavičce, se kterou částka k úhradě odpovídá závazku v zápisu (obvykle
     * odpočet všech záloh zápisu dohromady, 0 u faktury už po odpočtu). Null = zápis ji nedokládá.
     * `payable_czk` = ten závazek v Kč, null = zápis má víc účtů závazku nebo žádný.
     *
     * @return array{net:?bool, amount:?float, header:?float, payable_czk:?float}|null
     */
    public function deduction(int $supplierId, int $advanceId, int $finalId): ?array
    {
        return $this->deductions($supplierId, [$finalId => $advanceId])[$finalId] ?? null;
    }

    /**
     * {@see deduction()} pro víc faktur najednou, počet dotazů na jejich počtu nezávisí. Faktura bez
     * živého převzatého zápisu, nebo kterou se zálohou nejde porovnat, ve výsledku chybí; null = zápis
     * má, ale zálohu v něm neodečítá.
     *
     * @param array<int,int> $pairs konečná faktura → záloha
     * @return array<int,array{net:?bool, amount:?float, header:?float, payable_czk:?float}|null>
     */
    public function deductions(int $supplierId, array $pairs): array
    {
        $out = [];
        foreach (array_chunk($pairs, 500, true) as $chunk) {
            $out += $this->deductionChunk($supplierId, $chunk);
        }
        return $out;
    }

    /**
     * @param non-empty-array<int,int> $pairs
     * @return array<int,array{net:?bool, amount:?float, header:?float, payable_czk:?float}|null>
     */
    private function deductionChunk(int $supplierId, array $pairs): array
    {
        $values = implode(', ', array_map(static fn (int $final, int $advance): string => "({$final}, {$advance})", array_keys($pairs), $pairs));
        $stmt = $this->db->pdo()->prepare(
            "WITH pair (final_id, advance_id) AS (VALUES {$values})
             SELECT f.id AS final_id, a.id AS advance_id, a.total_with_vat AS advance_total, f.total_with_vat AS final_total, f.exchange_rate, c.code AS currency,
                    (SELECT COALESCE(SUM(pad.amount), 0) FROM purchase_advance_deductions pad
                      WHERE pad.supplier_id = f.supplier_id AND pad.final_invoice_id = f.id AND pad.advance_invoice_id <> a.id) AS other_czk
               FROM pair
               JOIN purchase_invoices f ON f.id = pair.final_id
               JOIN purchase_invoices a ON a.supplier_id = f.supplier_id AND a.id = pair.advance_id
               JOIN currencies c ON c.id = a.currency_id
              WHERE f.supplier_id = ? AND f.document_kind = 'invoice'
                AND f.status IN ('booked', 'paid', 'received') AND a.document_kind = 'advance'
                AND f.currency_id = a.currency_id AND f.vendor_id = a.vendor_id AND f.total_with_vat > 0
                AND NOT " . PurchaseAdvanceDeduction::finalDeductsAdvanceSql('f', 'a.id')
        );
        $stmt->execute([$supplierId]);
        $rows = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'final_id');
        $entries = array_filter(
            (new DocumentPostingGroup($this->db))->activeMany($supplierId, 'purchase_invoice', array_keys($rows)),
            static fn (array $own, int $finalId): bool => !array_any($own, static fn (array $entry): bool =>
                $entry['posting_doc_id'] !== null && (int) $entry['posting_doc_id'] !== $finalId),
            ARRAY_FILTER_USE_BOTH,
        );
        if ($entries === []) {
            return [];
        }

        $entryIds = array_merge(...array_map(static fn (array $own): array => array_column($own, 'id'), array_values($entries)));
        $in = implode(',', array_fill(0, count($entryIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT e.id AS entry_id, a.account_code, l.side, l.signed_amount, l.signed_amount_foreign, l.currency_code
               FROM journal_entries e
          LEFT JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
          LEFT JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
                AND (a.account_code LIKE '3%' OR LEFT(a.account_code, 3) IN ('" . implode("', '", self::ADVANCE_ACCOUNTS) . "'))
              WHERE e.supplier_id = ? AND e.id IN ({$in}) AND " . TakenOverRecord::journalEntrySql('e')
        );
        $stmt->execute([$supplierId, ...$entryIds]);
        $lines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $lines[(int) $line['entry_id']][] = $line;
        }
        $byLines = (new PurchaseAdvanceDeduction($this->db))->requiringDeductionLine($supplierId, array_map(intval(...), array_column($rows, 'advance_id')));
        $out = [];
        foreach ($entries as $finalId => $own) {
            $ownLines = array_intersect_key($lines, array_flip(array_column($own, 'id')));
            if (count($ownLines) === count($own)) {
                $out[$finalId] = self::fromLines($rows[$finalId], array_merge(...$ownLines), in_array((int) $rows[$finalId]['advance_id'], $byLines, true));
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $pair faktura a záloha
     * @param list<array<string,mixed>> $lines řádky živých převzatých zápisů faktury
     * @param bool $byLine zálohu odečítají odpočtové řádky (DDKP, počáteční stavy)
     * @return array{net:?bool, amount:?float, header:?float, payable_czk:?float}|null
     */
    private static function fromLines(array $pair, array $lines, bool $byLine): ?array
    {
        // Závazek stojí na straně Dal; časové rozlišení nákladu (381) a podobné účty třídy 3 jen na Má dáti.
        $codes = array_values(array_filter(array_unique(array_column(array_filter($lines, static fn (array $l): bool => $l['side'] === 'credit'), 'account_code'))));
        $payableCode = PurchasePayableAccount::payableFromCodes($codes);
        $currency = $pair['currency'];
        $inCurrency = $currency !== 'CZK';
        $deducted = $payable = $deductedCzk = $payableCzk = 0;
        $advanceAccounts = [];
        foreach ($lines as $line) {
            $code = $line['account_code'] ?? '';
            $onAdvance = in_array(substr($code, 0, 3), self::ADVANCE_ACCOUNTS, true);
            if (!$onAdvance && $code !== $payableCode) {
                continue;
            }
            $sign = $line['side'] === 'credit' ? 1 : -1;
            $czk = $sign * JournalLineAmount::cents($line['signed_amount']);
            if ($line['currency_code'] !== $currency || $line['signed_amount_foreign'] === null) {
                $inCurrency = false;
            }
            $foreign = $inCurrency ? $sign * JournalLineAmount::cents($line['signed_amount_foreign']) : 0;
            if ($onAdvance) {
                $advanceAccounts[$code] = true;
                $deductedCzk += $czk;
                $deducted += $foreign;
            } else {
                $payableCzk += $czk;
                $payable += $foreign;
            }
        }
        if ($deductedCzk <= 0 || $deductedCzk <= JournalLineAmount::cents($pair['other_czk'])) {
            return null;
        }
        if ($payableCode === null) {
            return ['net' => null, 'amount' => null, 'header' => null, 'payable_czk' => null];
        }
        $home = ['payable_czk' => $payableCzk / 100.0];
        $total = JournalLineAmount::cents($pair['final_total']);
        if ($currency === 'CZK') {
            [$deducted, $payable] = [$deductedCzk, $payableCzk];
        } elseif (!$inCurrency) {
            // Bez částek v měně zálohy jde ověřit jen to, zda závazek odpovídá celé faktuře, nebo faktuře po odpočtu.
            $expected = $total * (float) $pair['exchange_rate'];
            $matches = static fn (int $czk): bool => $expected > 0.0 && abs($czk - $expected) <= FxPaymentSettlement::AMOUNT_TOLERANCE * 100;
            return match (true) {
                $matches($payableCzk) => ['net' => true, 'amount' => null, 'header' => 0.0] + $home,
                $matches($payableCzk + $deductedCzk) => ['net' => false, 'amount' => null, 'header' => null] + $home,
                default => ['net' => null, 'amount' => null, 'header' => null] + $home,
            };
        }
        $net = $payable === $total;
        if (!$net && $payable !== $total - $deducted) {
            // Odpočet neodpovídá, závazek ale pořád říká, kolik má na faktuře zbývat k úhradě.
            return ['net' => null, 'amount' => null, 'header' => $payable >= 0 && $payable <= $total ? ($total - $payable) / 100.0 : null] + $home;
        }
        $header = $net ? 0.0 : $deducted / 100.0;
        if (count($advanceAccounts) !== 1 || $deducted <= 0 || (float) $pair['other_czk'] > 0.0
            || $deducted > JournalLineAmount::cents($pair['advance_total'])
            || $byLine) {
            return ['net' => $net, 'amount' => null, 'header' => $header] + $home;
        }
        return ['net' => $net, 'amount' => $deducted / 100.0, 'header' => $header] + $home;
    }
}
