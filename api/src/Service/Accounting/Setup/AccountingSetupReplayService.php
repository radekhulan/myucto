<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Setup;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Bank\BankRuleMatcher;
use MyInvoice\Service\Accounting\Expense\ExpenseClassificationService;
use MyInvoice\Service\Accounting\SaldoAccounts;
use PDO;

/**
 * Přehraje návrhy jednoho běhu asistenta na zaúčtované historii firmy a spočítá,
 * jak by pravidla dopadla: přesnost bankovních pravidel proti skutečnému zaúčtování,
 * návrhy na saldokontu, pokrytí otevřené práce a přesnost pravidel nákladů
 * (volitelně jen na dokladech od `testFrom`, tedy mimo období, ze kterého se učilo).
 * Nic nezapisuje.
 */
final class AccountingSetupReplayService
{
    private const PAIRED = ['auto_exact', 'auto_partial', 'manual'];

    public function __construct(
        private readonly Connection $db,
        private readonly BankRuleMatcher $matcher,
        private readonly ExpenseClassificationService $classification,
    ) {}

    /** @return array<string,mixed> */
    public function replay(int $runId, ?string $testFrom = null): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT * FROM accounting_setup_runs WHERE id = ?');
        $stmt->execute([$runId]);
        $run = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($run)) {
            throw new \InvalidArgumentException('run_not_found');
        }
        $supplierId = (int) $run['supplier_id'];
        $scope = json_decode((string) ($run['scope_json'] ?? '{}'), true) ?: [];
        $asOf = (string) ($scope['date_to'] ?? substr((string) $run['created_at'], 0, 10));
        $stmt = $pdo->prepare('SELECT * FROM accounting_setup_proposals WHERE run_id = ? AND supplier_id = ?');
        $stmt->execute([$runId, $supplierId]);
        $proposals = array_map(static function (array $row): array {
            $row['proposal_json'] = json_decode((string) $row['proposal_json'], true) ?: [];
            $row['evidence_json'] = json_decode((string) $row['evidence_json'], true) ?: [];
            $row['is_safe'] = (bool) ($row['is_safe'] ?? false);
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));

        $byType = [];
        foreach ($proposals as $proposal) {
            $byType[$proposal['proposal_type']] = ($byType[$proposal['proposal_type']] ?? 0) + 1;
        }
        $groups = AccountingSetupProposalGrouper::group($proposals);
        return [
            'run_id' => $runId,
            'supplier_id' => $supplierId,
            'as_of' => $asOf,
            'test_from' => $testFrom,
            'proposals' => count($proposals),
            'by_type' => $byType,
            'groups' => count($groups),
            'safe' => count(array_filter($proposals, static fn (array $p): bool => $p['is_safe'])),
            'bank' => $this->bank($supplierId, $proposals, $asOf, $testFrom),
            'expense' => $this->expense($supplierId, $proposals, $testFrom),
        ];
    }

    /** @param list<array<string,mixed>> $proposals @return array<string,mixed> */
    private function bank(int $supplierId, array $proposals, string $asOf, ?string $testFrom): array
    {
        $rules = array_values(array_filter($proposals, static fn (array $p): bool => $p['proposal_type'] === 'bank_rule'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT bt.*, bs.account_number recipient_account, bs.bank_code recipient_bank,
                    hp.line_count, hp.debit_code, hp.credit_code
               FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
               LEFT JOIN (
                    SELECT je.source_id, COUNT(DISTINCT jel.id) line_count,
                           MAX(CASE WHEN jel.side = 'debit' THEN coa.account_code END) debit_code,
                           MAX(CASE WHEN jel.side = 'credit' THEN coa.account_code END) credit_code
                      FROM journal_entries je
                      JOIN journal_entry_lines jel ON jel.entry_id = je.id AND jel.supplier_id = je.supplier_id
                      JOIN chart_of_accounts coa ON coa.id = jel.account_id AND coa.supplier_id = je.supplier_id
                     WHERE je.supplier_id = ? AND je.source_type = 'bank'
                       AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL
                     GROUP BY je.source_id
               ) hp ON hp.source_id = bt.id
              WHERE bs.supplier_id = ? AND COALESCE(bt.currency, bs.currency, 'CZK') = 'CZK'"
        );
        $stmt->execute([$supplierId, $supplierId]);
        $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $out = ['rules' => count($rules), 'saldo' => 0, 'matched_tx' => 0, 'posted' => 0, 'agree' => 0,
            'test_posted' => 0, 'test_agree' => 0, 'paired_tx' => 0, 'conflict_tx' => 0,
            'open_recent_tx' => 0, 'open_recent_covered' => 0];
        $hits = [];
        foreach ($rules as $proposal) {
            $rule = $proposal['proposal_json'] + ['bank_account_id' => null, 'card_payment' => null, 'counterparty_prefix' => null];
            if (SaldoAccounts::isSaldo($rule['debit_account_code'] ?? null) || SaldoAccounts::isSaldo($rule['credit_account_code'] ?? null)) {
                $out['saldo']++;
            }
            foreach ($transactions as $tx) {
                if ((($rule['direction'] ?? '') === 'incoming') !== ((float) $tx['amount'] >= 0)
                    || !$this->matcher->matching($rule, BankRuleMatcher::txFields($tx))) {
                    continue;
                }
                $out['matched_tx']++;
                $hits[(int) $tx['id']][(string) $proposal['id']] = true;
                if (in_array((string) $tx['match_status'], self::PAIRED, true)) {
                    $out['paired_tx']++;
                }
                if ($tx['line_count'] === null) {
                    continue;
                }
                $agree = (int) $tx['line_count'] === 2 && self::samePosting($rule, (string) $tx['debit_code'], (string) $tx['credit_code']);
                $out['posted']++;
                $out['agree'] += (int) $agree;
                if ($testFrom !== null && (string) $tx['posted_at'] >= $testFrom) {
                    $out['test_posted']++;
                    $out['test_agree'] += (int) $agree;
                }
            }
        }
        foreach ($hits as $ruleIds) {
            if (count($ruleIds) > 1) {
                $out['conflict_tx']++;
            }
        }
        $openFrom = (new \DateTimeImmutable(min($asOf, date('Y-m-d'))))->modify('-6 months')->format('Y-m-d');
        foreach ($transactions as $tx) {
            if ((string) $tx['posted_at'] < $openFrom || $tx['line_count'] !== null
                || in_array((string) $tx['match_status'], [...self::PAIRED, 'ignored'], true)) {
                continue;
            }
            $out['open_recent_tx']++;
            $out['open_recent_covered'] += (int) isset($hits[(int) $tx['id']]);
        }
        $out['precision_pct'] = self::pct($out['agree'], $out['posted']);
        $out['test_precision_pct'] = self::pct($out['test_agree'], $out['test_posted']);
        return $out;
    }

    /** @param list<array<string,mixed>> $proposals @return array<string,mixed> */
    private function expense(int $supplierId, array $proposals, ?string $testFrom): array
    {
        $pdo = $this->db->pdo();
        $where = "pi.supplier_id = ? AND pi.status NOT IN ('draft','cancelled')
                  AND pi.document_kind NOT IN ('advance','tax_document') AND pi.vendor_id IS NOT NULL";
        $stmt = $pdo->prepare(
            "SELECT pi.id, coa.account_code, SUM(jel.signed_amount) amount
               FROM purchase_invoices pi
               JOIN journal_entries je ON je.supplier_id = pi.supplier_id
                AND je.source_type = 'purchase_invoice' AND je.active_source_id = pi.id
               JOIN journal_entry_lines jel ON jel.entry_id = je.id AND jel.supplier_id = je.supplier_id
               JOIN chart_of_accounts coa ON coa.id = jel.account_id AND coa.supplier_id = je.supplier_id
              WHERE {$where} AND (coa.account_code LIKE '0%' OR coa.account_code LIKE '1%' OR coa.account_code LIKE '5%')
              GROUP BY pi.id, coa.account_code HAVING SUM(jel.signed_amount) <> 0"
        );
        $stmt->execute([$supplierId]);
        $accounts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $accounts[(int) $row['id']][(string) $row['account_code']] = (float) $row['amount'];
        }
        $dominant = array_map(static fn (array $a): ?string => AccountingHistoryRuleLearner::dominantAccount($a), $accounts);
        $stmt = $pdo->prepare(
            "SELECT pii.description, pii.unit_price_without_vat, pi.id invoice_id, pi.exchange_rate, pi.vendor_id,
                    c.company_name vendor_name, COALESCE(pi.tax_date, pi.issue_date) doc_date
               FROM purchase_invoice_items pii JOIN purchase_invoices pi ON pi.id = pii.purchase_invoice_id
               LEFT JOIN clients c ON c.id = pi.vendor_id AND c.supplier_id = pi.supplier_id
              WHERE {$where}"
        );
        $stmt->execute([$supplierId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rules = [];
        $sources = [];
        foreach ($proposals as $proposal) {
            if ($proposal['proposal_type'] !== 'expense_rule') {
                continue;
            }
            $id = 1_000_000_000 + (int) $proposal['id'];
            $rules[] = $proposal['proposal_json'] + ['id' => $id, 'amount_min' => null, 'amount_max' => null, 'recurring_prepaid' => 0];
            $sources[$id] = (string) ($proposal['evidence_json']['source'] ?? 'unknown');
        }
        $out = ['rules' => count($rules), 'items' => 0, 'hits' => 0, 'exact' => 0, 'synthetic' => 0, 'by_source' => []];
        foreach ($items as $item) {
            $invoiceId = (int) $item['invoice_id'];
            if (($dominant[$invoiceId] ?? null) === null || ($testFrom !== null && (string) $item['doc_date'] < $testFrom)) {
                continue;
            }
            $out['items']++;
            $rate = (float) $item['exchange_rate'] > 0 ? (float) $item['exchange_rate'] : 1.0;
            $suggestion = $this->classification->suggestFromRules(
                $supplierId, (string) $item['description'], $item['vendor_name'], (int) $item['vendor_id'],
                abs((float) $item['unit_price_without_vat']) * $rate, (int) substr((string) $item['doc_date'], 0, 4), $rules,
            );
            if ($suggestion === null || !isset($sources[(int) $suggestion->ruleId])) {
                continue;
            }
            $rule = null;
            foreach ($rules as $candidate) {
                if ((int) $candidate['id'] === (int) $suggestion->ruleId) {
                    $rule = $candidate;
                    break;
                }
            }
            $account = $suggestion->accountCode ?? (trim((string) ($rule['target_account_code'] ?? '')) ?: $suggestion->kind->fallbackAccount());
            $exact = $account === $dominant[$invoiceId];
            $synthetic = substr((string) $account, 0, 3) === substr((string) $dominant[$invoiceId], 0, 3);
            $source = $sources[(int) $suggestion->ruleId];
            $out['hits']++;
            $out['exact'] += (int) $exact;
            $out['synthetic'] += (int) $synthetic;
            $out['by_source'][$source]['hits'] = ($out['by_source'][$source]['hits'] ?? 0) + 1;
            $out['by_source'][$source]['exact'] = ($out['by_source'][$source]['exact'] ?? 0) + (int) $exact;
        }
        $out['precision_pct'] = self::pct($out['exact'], $out['hits']);
        foreach ($out['by_source'] as $source => $stats) {
            $out['by_source'][$source]['precision_pct'] = self::pct($stats['exact'], $stats['hits']);
        }
        return $out;
    }

    /** Bankovní strana „221" v pravidle odpovídá jakékoli analytice 221 v zápisu. */
    private static function samePosting(array $rule, string $debit, string $credit): bool
    {
        $same = static fn (string $ruleCode, string $posted): bool => $ruleCode === $posted
            || ($ruleCode === '221' && str_starts_with(preg_replace('/[^0-9]/', '', $posted) ?? '', '221'));
        return $same(trim((string) ($rule['debit_account_code'] ?? '')), $debit)
            && $same(trim((string) ($rule['credit_account_code'] ?? '')), $credit);
    }

    private static function pct(int $part, int $total): ?float
    {
        return $total > 0 ? round(100 * $part / $total, 1) : null;
    }
}
