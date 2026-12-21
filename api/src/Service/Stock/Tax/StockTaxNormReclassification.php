<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountDefinitionRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockValuation;
use PDO;

final class StockTaxNormReclassification
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockTaxGuard $guard,
        private readonly PostingService $posting,
        private readonly PostingRuleRepository $rules,
        private readonly AccountDefinitionRepository $accounts,
        private readonly ActivityLogger $audit,
    ) {}

    public function proposal(int $supplierId, array $assessment): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM stock_tax_norm_reclassifications WHERE supplier_id=? AND assessment_id=?');
        $stmt->execute([$supplierId, $assessment['id']]);
        if ($approved = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $approved['lines'] = json_decode($approved['proposed_lines'], true, flags: JSON_THROW_ON_ERROR);
            unset($approved['proposed_lines']);
            return $approved;
        }
        if ($assessment['cancelled_at'] !== null) return null;
        $allocations = array_column($assessment['norm_allocations'], null, 'stock_item_id');
        $stmt = $this->db->pdo()->prepare("SELECT l.stock_item_id,l.value_total,l.accounting_posting_plan,i.item_type
            FROM stock_document_lines l JOIN stock_items i ON i.supplier_id=l.supplier_id AND i.id=l.stock_item_id
            WHERE l.supplier_id=? AND l.document_id=? ORDER BY l.line_no,l.id");
        $stmt->execute([$supplierId, $assessment['stock_document_id']]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($assessment['norm_id'] !== null && $items !== []) {
            $allocations[(int) $items[0]['stock_item_id']] = [
                'norm_qty' => $assessment['norm_qty'], 'loss_qty' => $assessment['proof']['loss_qty'],
            ];
        }
        if ($allocations === []) return null;
        $rules = $this->rules->effectiveMap($supplierId, 'stock.a.normal_loss.');
        $currentRead = $this->db->pdo()->inTransaction();
        $accounts = array_column($this->accounts->listForDate($supplierId, $assessment['expense_on'], $currentRead), null, 'account_code');
        $redirects = $this->posting->singleAnalyticRedirects($supplierId, $assessment['expense_on'], currentRead: $currentRead);
        $defaults = ['goods' => '504', 'material' => '501', 'product' => '583'];
        $used = [];
        $entries = [];
        foreach ($items as $line) {
            $item = (int) $line['stock_item_id'];
            if (!isset($allocations[$item])) continue;
            $allocated = $allocations[$item];
            $plan = $line['accounting_posting_plan'] === null ? [] : json_decode($line['accounting_posting_plan'], true, flags: JSON_THROW_ON_ERROR);
            $credit = $plan['debit'] ?? null;
            $type = $line['item_type'];
            $target = ($rules["stock.a.normal_loss.$type"]['debit_account_code'] ?? null) ?: ($defaults[$type] ?? null);
            $debit = $redirects[$target] ?? $target;
            if (!$this->expenseAccount($accounts, $debit) || !$this->expenseAccount($accounts, $credit)) return null;

            $previous = $used[$item] ?? 0;
            $used[$item] = $previous + StockValuation::valueToC((string) $line['value_total']);
            $norm = StockValuation::qtyToT((string) $allocated['norm_qty']);
            $loss = StockValuation::qtyToT((string) $allocated['loss_qty']);
            $amount = StockValuation::proportionalValue($used[$item], $norm, $loss) - StockValuation::proportionalValue($previous, $norm, $loss);
            if ($amount === 0 || $debit === $credit) continue;
            $key = "$debit/$credit";
            $entries[$key] ??= ['debit' => $debit, 'credit' => $credit, 'cents' => 0];
            $entries[$key]['cents'] += $amount;
        }
        ksort($entries, SORT_STRING);
        $lines = array_values(array_map(static fn (array $line): array => [
            'debit' => $line['debit'], 'credit' => $line['credit'], 'amount' => StockValuation::cToDecimal($line['cents']),
        ], $entries));
        return $lines === [] ? null : ['lines' => $lines, 'fingerprint' => hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR))];
    }

    public function record(int $supplierId, int $assessmentId, array $input, int $actor): int
    {
        return $this->guard->transaction($supplierId, function () use ($supplierId, $assessmentId, $input, $actor): int {
            $pdo = $this->db->pdo();
            $stmt = $pdo->prepare("SELECT a.* FROM stock_tax_assessments a
                JOIN stock_documents d ON d.supplier_id=a.supplier_id AND d.id=a.active_document_id
                    AND d.accounting_revision=a.accounting_revision AND d.status='posted' AND d.origin='inventory'
                WHERE a.supplier_id=? AND a.id=? AND a.income_treatment='approved_norm' FOR UPDATE");
            $stmt->execute([$supplierId, $assessmentId]);
            $assessment = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('stock_tax_document_not_found', 'Schválené inventurní posouzení nebylo nalezeno.', 404);
            $this->guard->period($supplierId, $assessment['expense_on']);
            $assessment['proof'] = json_decode($assessment['proof'], true, flags: JSON_THROW_ON_ERROR);
            $rows = $pdo->prepare('SELECT stock_item_id,norm_qty,loss_qty FROM stock_tax_norm_allocations WHERE supplier_id=? AND assessment_id=?');
            $rows->execute([$supplierId, $assessmentId]);
            $assessment['norm_allocations'] = $rows->fetchAll(PDO::FETCH_ASSOC);
            $proposal = $this->proposal($supplierId, $assessment);
            if ($proposal === null) throw new StockException('stock_tax_norm_reclassification_missing', 'Pro tuto inventuru nebylo možné sestavit návrh přeúčtování.', 409);
            if (!isset($proposal['id'])) {
                $hash = StockTaxGuard::text($input['fingerprint'] ?? null, 64);
                if (!hash_equals($proposal['fingerprint'], $hash) || array_key_exists('journal_entry_id', $input)) {
                    throw new StockException('stock_tax_document_changed', 'Návrh přeúčtování se změnil. Načtěte jeho aktuální stav.', 409);
                }
                $pdo->prepare('INSERT INTO stock_tax_norm_reclassifications (supplier_id,assessment_id,proposed_lines,evidence_ref,approved_by) VALUES (?,?,?,?,?)')
                    ->execute([$supplierId, $assessmentId, json_encode($proposal['lines'], JSON_THROW_ON_ERROR), StockTaxGuard::text($input['evidence_ref'] ?? null), $actor]);
                $id = (int) $pdo->lastInsertId();
                $this->audit->log('stock.tax.norm_reclassification.approved', $actor, 'stock_tax_assessment', $assessmentId,
                    ['proposal_id' => $id], supplierId: $supplierId);
                return $id;
            }
            $id = (int) $proposal['id'];
            if (!array_key_exists('journal_entry_id', $input)) return $id;
            $journal = $input['journal_entry_id'] === null ? null : StockTaxGuard::id($input['journal_entry_id']);
            if ($journal === ($proposal['journal_entry_id'] === null ? null : (int) $proposal['journal_entry_id'])) return $id;
            if ($journal !== null) {
                if ($proposal['journal_entry_id'] !== null) throw new StockException('stock_tax_norm_reclassification_linked', 'Nejprve odpojte původní zápis přeúčtování.', 409);
                $this->assertJournal($supplierId, $journal, $assessment['expense_on'], $proposal['lines']);
            }
            $pdo->prepare('UPDATE stock_tax_norm_reclassifications SET journal_entry_id=? WHERE supplier_id=? AND id=?')->execute([$journal, $supplierId, $id]);
            $this->audit->log('stock.tax.norm_reclassification.journal', $actor, 'stock_tax_assessment', $assessmentId,
                ['proposal_id' => $id, 'journal_entry_id' => $journal], supplierId: $supplierId);
            return $id;
        });
    }

    private function expenseAccount(array $accounts, ?string $code): bool
    {
        $account = $accounts[$code] ?? null;
        return !empty($account['is_active']) && $account['account_type'] === 'expense' && !str_starts_with($code, '59');
    }

    private function assertJournal(int $supplierId, int $journal, string $date, array $lines): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare("SELECT id FROM journal_entries e WHERE e.supplier_id=? AND e.id=? AND e.entry_date=?
            AND e.source_type='manual' AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
            AND NOT EXISTS (SELECT 1 FROM journal_entries x WHERE x.supplier_id=e.supplier_id AND x.reversed_by=e.id)
            AND NOT EXISTS (SELECT 1 FROM journal_pair_reversals x WHERE x.supplier_id=e.supplier_id AND x.entry_id=e.id) FOR UPDATE NOWAIT");
        $stmt->execute([$supplierId, $journal, $date]);
        $found = $stmt->fetchColumn();
        $expected = [];
        foreach ($lines as $line) {
            foreach (['debit','credit'] as $side) {
                $key = $line[$side] . '/' . $side;
                $expected[$key] = ($expected[$key] ?? 0) + StockValuation::valueToC((string) $line['amount']);
            }
        }
        $stmt = $pdo->prepare('SELECT CONCAT(a.account_code,\'/\',l.side), SUM(l.signed_amount)
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.entry_id=? GROUP BY a.account_code,l.side');
        $stmt->execute([$supplierId, $journal]);
        $actual = array_map(static fn (mixed $amount): int => StockValuation::valueToC((string) $amount), $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        ksort($actual, SORT_STRING);
        ksort($expected, SORT_STRING);
        if ($found === false || $expected !== $actual) {
            throw new StockException('stock_tax_norm_reclassification_journal', 'Vyberte ruční zápis k datu výdejky, který přesně odpovídá schváleným částkám a kontacím.');
        }
    }
}
