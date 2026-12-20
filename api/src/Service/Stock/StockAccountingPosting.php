<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use PDO;

final class StockAccountingPosting
{
    public const MANUAL_ISSUE_PURPOSES = ['sale', 'consumption', 'supplier_return', 'shortage', 'damage', 'normal_loss', 'donation', 'disposal'];

    private const ACCOUNTS = [
        'goods' => [
            'receipt' => ['132', '131'], 'sale' => ['504', '132'], 'consumption' => ['501', '132'],
            'supplier_return' => ['131', '132'], 'shortage' => ['549', '132'], 'damage' => ['549', '132'],
            'normal_loss' => ['504', '132'], 'donation' => ['543', '132'], 'disposal' => ['548', '132'],
            'surplus' => ['132', '648'], 'customer_return' => ['132', '504'], 'assembly_issue' => ['501', '132'],
        ],
        'material' => [
            'receipt' => ['112', '111'], 'sale' => ['542', '112'], 'consumption' => ['501', '112'],
            'supplier_return' => ['111', '112'], 'shortage' => ['549', '112'], 'damage' => ['549', '112'],
            'normal_loss' => ['501', '112'], 'donation' => ['543', '112'], 'disposal' => ['548', '112'],
            'surplus' => ['112', '648'], 'customer_return' => ['112', '542'], 'assembly_issue' => ['501', '112'],
        ],
        'product' => [
            'receipt' => ['123', '583'], 'sale' => ['583', '123'], 'consumption' => ['583', '123'],
            'shortage' => ['549', '123'], 'damage' => ['549', '123'], 'normal_loss' => ['583', '123'],
            'donation' => ['543', '123'], 'disposal' => ['548', '123'], 'surplus' => ['123', '583'],
            'customer_return' => ['123', '583'], 'assembly_issue' => ['583', '123'], 'assembly_receipt' => ['123', '583'],
        ],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly PostingService $posting,
        private readonly PostingRuleRepository $rules,
    ) {}

    public function purpose(array $document, bool $shipment, bool $return, bool $assemblyReceipt, bool $assemblyIssue): ?string
    {
        if ($document['doc_type'] === 'transfer') {
            return null;
        }
        if ($document['doc_type'] === 'receipt') {
            return match (true) {
                $assemblyReceipt => 'assembly_receipt',
                $return, in_array($document['origin'], ['invoice', 'credit_note'], true) => 'customer_return',
                $document['origin'] === 'inventory' => 'surplus',
                default => 'receipt',
            };
        }
        return match (true) {
            $assemblyIssue => 'assembly_issue',
            $document['origin'] === 'invoice' => 'sale',
            $document['origin'] === 'inventory' => 'shortage',
            $shipment => $document['accounting_purpose'] ?? 'sale',
            default => $document['accounting_purpose'] ?? throw new StockException(
                'stock_accounting_purpose_required', 'Pro výdej ve způsobu A vyberte účel.', 422,
            ),
        };
    }

    /** @param list<int> $documentIds */
    public function synchronize(int $supplierId, array $documentIds, ?int $actorId, ?int $freshId = null, array $landedCosts = []): void
    {
        $pdo = $this->db->pdo();
        $rules = null;
        $methodByDate = [];
        $documentIds = array_values(array_unique($documentIds));
        sort($documentIds);
        foreach (array_chunk($documentIds, 250) as $ids) {
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("SELECT d.id, d.doc_date, d.doc_number, d.description, d.accounting_purpose,
                 d.journal_entry_id, d.accounting_revision, i.item_type, SUM(l.value_total) AS amount
                FROM stock_documents d
                JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
                JOIN stock_items i ON i.supplier_id = l.supplier_id AND i.id = l.stock_item_id
               WHERE d.supplier_id = ? AND d.id IN ($placeholders) AND d.status = 'posted'
                 AND d.history_import_job_id IS NULL AND d.doc_type <> 'transfer' AND d.accounting_purpose <> 'opening'
               GROUP BY d.id, d.doc_date, d.doc_number, d.description, d.accounting_purpose, d.journal_entry_id,
                        d.accounting_revision, i.item_type ORDER BY d.id, i.item_type");
            $stmt->execute([$supplierId, ...$ids]);
            $documents = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $id = (int) $row['id'];
                $documents[$id] ??= $row;
                $documents[$id]['amounts'][$row['item_type']] = StockValuation::valueToC($row['amount']);
            }
            if ($documents === []) {
                continue;
            }

            $previous = $this->journalLines($supplierId, array_keys($documents));
            $rules ??= $this->rules->effectiveMap($supplierId, 'stock.a.');
            foreach ($documents as $id => $doc) {
                $date = $doc['doc_date'];
                $methodByDate[$date] ??= StockAccountingMethod::isA($pdo, $supplierId, $date, currentRead: true);
                if (!$methodByDate[$date]) {
                    continue;
                }
                $this->synchronizeDocument($supplierId, $doc, $previous[$id] ?? [], $rules, $actorId, $id === $freshId, $landedCosts[$id] ?? null);
            }
        }
    }

    private function synchronizeDocument(int $supplierId, array $doc, array $previous, array $rules, ?int $actorId, bool $fresh, ?array $landedCosts): void
    {
        $lines = [];
        $oldTotal = 0;
        $purpose = $doc['accounting_purpose'];
        foreach ($doc['amounts'] as $type => $amount) {
            $ruleKey = "stock.a.$purpose.$type";
            $fallback = self::ACCOUNTS[$type][$purpose] ?? throw new StockException(
                'stock_accounting_purpose_invalid', 'Účel pohybu nelze použít pro daný druh zásoby.', 422,
            );
            $debitTag = "$ruleKey:debit";
            $creditTag = "$ruleKey:credit";
            $oldDebit = $previous[$debitTag] ?? [];
            $oldCredit = $previous[$creditTag] ?? [];
            $oldAmount = array_sum($oldDebit);
            $oldTotal += $oldAmount;
            if ($oldAmount === $amount) {
                continue;
            }
            $debit = array_key_first($oldDebit) ?? (($rules[$ruleKey]['debit_account_code'] ?? null) ?: $fallback[0]);
            $credit = array_key_first($oldCredit) ?? (($rules[$ruleKey]['credit_account_code'] ?? null) ?: $fallback[1]);
            $delta = $amount - $oldAmount;
            $value = StockValuation::cToDecimal(abs($delta));
            $lines[] = ['account_code' => $debit, 'side' => $delta > 0 ? 'debit' : 'credit', 'amount' => $value,
                'line_text' => $debitTag, 'pair_group' => $ruleKey];
            $lines[] = ['account_code' => $credit, 'side' => $delta > 0 ? 'credit' : 'debit', 'amount' => $value,
                'line_text' => $creditTag, 'pair_group' => $ruleKey];
        }
        if ($landedCosts !== null) {
            $this->appendLandedCosts($lines, $previous, $landedCosts);
        }
        if ($lines === []) {
            return;
        }
        $pdo = $this->db->pdo();
        $id = (int) $doc['id'];
        if ($fresh) {
            $entryId = $this->post($supplierId, 'stock', $id, $doc, $lines, $actorId);
            $this->link($supplierId, $id, $entryId);
            return;
        }

        $revision = (int) $doc['accounting_revision'] + 1;
        $pdo->prepare('INSERT INTO stock_accounting_adjustments
            (supplier_id, document_id, revision, old_amount, new_amount, created_by)
            VALUES (?, ?, ?, ?, ?, ?)')->execute([
                $supplierId, $id, $revision, StockValuation::cToDecimal($oldTotal),
                StockValuation::cToDecimal(array_sum($doc['amounts'])), $actorId,
            ]);
        $adjustmentId = (int) $pdo->lastInsertId();
        $entryId = $this->post($supplierId, 'stock_adjustment', $adjustmentId, $doc, $lines, $actorId);
        $pdo->prepare('UPDATE stock_accounting_adjustments SET journal_entry_id = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$entryId, $supplierId, $adjustmentId]);
        $pdo->prepare('UPDATE stock_documents SET accounting_revision = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$revision, $supplierId, $id]);
    }

    private function appendLandedCosts(array &$lines, array $previous, array $landedCosts): void
    {
        $targets = [];
        foreach ($landedCosts as $cost) {
            $key = 'stock.landed.' . $cost['key'];
            $amount = StockValuation::valueToC($cost['amount']);
            $debit = $cost['debit_account_code'];
            $credit = $cost['credit_account_code'];
            $targets["$key:debit"][$debit] = ($targets["$key:debit"][$debit] ?? 0) + $amount;
            $targets["$key:credit"][$credit] = ($targets["$key:credit"][$credit] ?? 0) + $amount;
        }
        foreach ($previous as $tag => $accounts) {
            if (str_starts_with($tag, 'stock.landed.')) {
                $targets[$tag] ??= [];
            }
        }
        foreach ($targets as $tag => $accounts) {
            $existing = $previous[$tag] ?? [];
            foreach ($accounts + $existing as $account => $_) {
                $delta = ($accounts[$account] ?? 0) - ($existing[$account] ?? 0);
                if ($delta === 0) {
                    continue;
                }
                $isDebit = str_ends_with($tag, ':debit');
                $lines[] = ['account_code' => (string) $account, 'side' => ($delta > 0) === $isDebit ? 'debit' : 'credit',
                    'amount' => StockValuation::cToDecimal(abs($delta)), 'line_text' => $tag,
                    'pair_group' => substr($tag, 0, (int) strrpos($tag, ':'))];
            }
        }
    }

    public function reverse(int $supplierId, int $originalId, array $counter, ?int $actorId): void
    {
        $net = $this->journalLines($supplierId, [$originalId])[$originalId] ?? [];
        $lines = [];
        foreach ($net as $tag => $accounts) {
            $isDebit = str_ends_with($tag, ':debit');
            foreach ($accounts as $account => $amount) {
                if ($amount === 0) {
                    continue;
                }
                $lines[] = ['account_code' => (string) $account, 'side' => ($amount < 0) === $isDebit ? 'debit' : 'credit',
                    'amount' => StockValuation::cToDecimal(abs($amount)), 'line_text' => $tag,
                    'pair_group' => substr($tag, 0, (int) strrpos($tag, ':'))];
            }
        }
        if ($lines !== []) {
            $id = (int) $counter['id'];
            $entryId = $this->post($supplierId, 'stock', $id, $counter, $lines, $actorId);
            $this->link($supplierId, $id, $entryId);
        }
    }

    private function journalLines(int $supplierId, array $ids): array
    {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("WITH entries AS (
            SELECT id AS document_id, journal_entry_id FROM stock_documents
             WHERE supplier_id = ? AND id IN ($placeholders) AND journal_entry_id IS NOT NULL
            UNION ALL
            SELECT document_id, journal_entry_id FROM stock_accounting_adjustments
             WHERE supplier_id = ? AND document_id IN ($placeholders)
        )
        SELECT e.document_id, l.line_text, a.account_code, SUM(IF(l.side = 'debit', l.signed_amount, -l.signed_amount)) AS net_debit
          FROM entries e JOIN journal_entry_lines l ON l.supplier_id = ? AND l.entry_id = e.journal_entry_id
          JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
         GROUP BY e.document_id, l.line_text, a.account_code");
        $stmt->execute([$supplierId, ...$ids, $supplierId, ...$ids, $supplierId]);
        $result = [];
        while ($line = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $amount = StockValuation::valueToC($line['net_debit']);
            $tag = $line['line_text'];
            $result[(int) $line['document_id']][$tag][$line['account_code']] = str_ends_with($tag, ':debit') ? $amount : -$amount;
        }
        return $result;
    }

    private function post(int $supplierId, string $source, ?int $sourceId, array $doc, array $lines, ?int $actorId): int
    {
        try {
            return $this->posting->postDocument($supplierId, $source, $sourceId, $lines, [
                'entry_date' => $doc['doc_date'],
                'document_date' => $doc['doc_date'],
                'document_no' => $doc['doc_number'],
                'description' => $source === 'stock_adjustment'
                    ? mb_substr('Oprava ocenění: ' . $doc['description'], 0, 255)
                    : $doc['description'],
                'posted_by' => $actorId,
                'user_id' => $actorId,
            ]);
        } catch (PostingException $e) {
            throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->context);
        }
    }

    private function link(int $supplierId, int $documentId, int $entryId): void
    {
        $this->db->pdo()->prepare('UPDATE stock_documents SET journal_entry_id = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$entryId, $supplierId, $documentId]);
    }
}
