<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionStamper;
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
        private readonly StockWarehouseAnalytics $analytics,
        private readonly DimensionRepository $dimensions,
        private readonly DimensionStamper $stamper,
    ) {}

    public static function usesPerLineJournalText(string $sourceType): bool
    {
        return in_array($sourceType, ['stock', 'stock_adjustment'], true);
    }

    public function purpose(array $document, bool $shipment, bool $return, bool $assemblyReceipt, bool $assemblyIssue, array $lines): ?string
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
        if (!$assemblyIssue && $document['origin'] === 'manual') {
            $default = $document['accounting_purpose'] ?? ($shipment ? 'sale' : null);
            $purposes = array_unique(array_map(static fn (array $line) => $line['accounting_purpose'] ?? $default, $lines));
            if (in_array(null, $purposes, true)) {
                throw new StockException('stock_accounting_purpose_required', 'Vyberte účel každého řádku výdejky.', 422);
            }
            if (count($purposes) === 1) return reset($purposes);
            if (array_intersect($purposes, ['shortage', 'damage', 'disposal', 'donation', 'normal_loss'])) {
                throw new StockException('stock_tax_separate_issue', 'Pro manko, škodu, likvidaci, dar a úbytek do normy vystavte samostatnou výdejku pro každý účel.', 422);
            }
            return 'line_purposes';
        }
        return match (true) {
            $assemblyIssue => 'assembly_issue',
            $document['origin'] === 'invoice' => 'sale',
            $document['origin'] === 'inventory' => 'shortage',
            $shipment => $document['accounting_purpose'] ?? 'sale',
            default => $document['accounting_purpose'] ?? 'line_purposes',
        };
    }

    public function rememberPlan(int $supplierId, array $doc, array $lines, ?string $purpose): void
    {
        if ($purpose === 'opening') {
            return;
        }
        $maps = $this->analytics->map($supplierId, $doc['doc_date'], currentRead: true);
        $source = (int) $doc['warehouse_id'];
        $destination = (int) $doc['warehouse_to_id'];
        if ($doc['doc_type'] === 'transfer' && $source === $destination) {
            return;
        }
        $rules = $this->rules->effectiveMap($supplierId, 'stock.a.');
        $redirects = $this->posting->singleAnalyticRedirects($supplierId, $doc['doc_date'], currentRead: true);
        $inherited = $doc['doc_type'] === 'issue' && $doc['invoice_id'] !== null
            ? $this->stamper->itemDimensions($supplierId, 'invoice', (int) $doc['invoice_id']) : [];
        $dimensionIds = [];
        $byLine = [];
        foreach ($lines as $line) {
            $invoiceDimensions = $inherited[(int) $line['invoice_item_id']] ?? [];
            if (!empty($invoiceDimensions['dimension_splits'])) {
                throw new StockException('stock_dimension_split_unsupported',
                    'Rozpad dimenze faktury rozdělte do samostatných skladových pohybů.', 409,
                    ['line_no' => $line['line_no']]);
            }
            $byLine[$line['id']] = ($line['accounting_dimensions'] ?? []) + ($invoiceDimensions['dimensions'] ?? []);
            array_push($dimensionIds, ...array_values($byLine[$line['id']]));
        }
        $dimensionMap = $this->dimensions->valuesByIds($supplierId, array_values(array_unique($dimensionIds)));
        $plans = [];
        foreach ($lines as $line) {
            $type = $line['item_type'];
            $dimensions = $byLine[$line['id']];
            foreach ($dimensions as $dimensionType => $valueId) {
                $value = $dimensionMap[$valueId] ?? null;
                if ($value === null || (int) $value['type_id'] !== $dimensionType || !$value['is_active']) {
                    throw new StockException('stock_dimension_invalid', 'Řádek výdejky obsahuje neplatnou nebo neaktivní dimenzi.', 422,
                        ['line_no' => $line['line_no']]);
                }
            }
            $linePurpose = $doc['doc_type'] === 'issue' && $doc['origin'] === 'manual' && $purpose !== 'assembly_issue'
                ? ($line['accounting_purpose'] ?? $purpose) : $purpose;
            $defaultStock = StockWarehouseAnalytics::STOCK_ACCOUNTS[$type];
            if ($doc['doc_type'] === 'transfer') {
                $linePurpose = 'transfer';
                $ruleKey = "stock.a.transfer.$type";
                $default = ($rules["stock.a.receipt.$type"]['debit_account_code'] ?? null) ?: $defaultStock;
                $debit = $maps[$destination][$type] ?? $default;
                $credit = $maps[$source][$type] ?? $default;
            } else {
                if ($linePurpose === 'line_purposes') {
                    throw new StockException('stock_accounting_purpose_required', 'Vyberte účel každého řádku výdejky.', 422,
                        ['line_no' => $line['line_no']]);
                }
                $ruleKey = "stock.a.$linePurpose.$type";
                $fallback = self::ACCOUNTS[$type][$linePurpose] ?? throw new StockException(
                    'stock_accounting_purpose_invalid', 'Účel pohybu nelze použít pro daný druh zásoby.', 422,
                    ['line_no' => $line['line_no']],
                );
                $debit = ($rules[$ruleKey]['debit_account_code'] ?? null) ?: $fallback[0];
                $credit = ($rules[$ruleKey]['credit_account_code'] ?? null) ?: $fallback[1];
                $local = $maps[$source][$type] ?? null;
                if ($local !== null) {
                    if ($fallback[0] === $defaultStock) {
                        $debit = $local;
                    } else {
                        $credit = $local;
                    }
                }
            }
            $plans[] = ['id' => (int) $line['id'], 'purpose' => $linePurpose, 'plan' => [
                'rule' => $ruleKey,
                'debit' => $redirects[$debit] ?? $debit,
                'credit' => $redirects[$credit] ?? $credit,
                'dims' => $dimensions,
            ]];
        }
        $this->db->pdo()->prepare("UPDATE stock_document_lines l
            JOIN JSON_TABLE(?, '$[*]' COLUMNS (line_id BIGINT PATH '$.id', purpose VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.purpose',
                plan JSON PATH '$.plan')) p ON p.line_id = l.id
            SET l.accounting_purpose = p.purpose, l.accounting_posting_plan = p.plan
            WHERE l.supplier_id = ? AND l.document_id = ?")
            ->execute([json_encode($plans, JSON_THROW_ON_ERROR), $supplierId, $doc['id']]);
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
                 d.journal_entry_id, d.accounting_revision, d.doc_type, i.item_type,
                 l.line_no, l.accounting_posting_plan, l.value_total AS amount
                FROM stock_documents d
                JOIN stock_document_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
                JOIN stock_items i ON i.supplier_id = l.supplier_id AND i.id = l.stock_item_id
               WHERE d.supplier_id = ? AND d.id IN ($placeholders) AND d.status = 'posted'
                 AND d.history_import_job_id IS NULL AND COALESCE(d.accounting_purpose, '') <> 'opening'
                 AND (l.accounting_posting_plan IS NOT NULL OR (d.doc_type <> 'transfer' AND d.accounting_purpose IS NOT NULL))
               ORDER BY d.id, l.line_no, l.id");
            $stmt->execute([$supplierId, ...$ids]);
            $documents = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $id = (int) $row['id'];
                $documents[$id] ??= $row;
                $plan = $row['accounting_posting_plan'] === null ? null : json_decode($row['accounting_posting_plan'], true, 512, JSON_THROW_ON_ERROR);
                $key = $plan === null ? 'stock.a.' . $row['accounting_purpose'] . '.' . $row['item_type'] : 'stock.line.' . $row['line_no'];
                $documents[$id]['parts'][$key] ??= ['type' => $row['item_type'], 'amount' => 0, 'plan' => $plan];
                $documents[$id]['parts'][$key]['amount'] += StockValuation::valueToC($row['amount']);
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
        $changedReturnLines = [];
        $oldTotal = 0;
        $purpose = $doc['accounting_purpose'];
        $newTotal = 0;
        foreach ($doc['parts'] as $key => $part) {
            $amount = $part['amount'];
            $plan = $part['plan'];
            if ($plan !== null) {
                if ($plan['debit'] === $plan['credit']) {
                    continue;
                }
                $fallback = [$plan['debit'], $plan['credit']];
                $rule = [];
            } else {
                $fallback = self::ACCOUNTS[$part['type']][$purpose] ?? throw new StockException(
                    'stock_accounting_purpose_invalid', 'Účel pohybu nelze použít pro daný druh zásoby.', 422,
                );
                $rule = $rules[$key] ?? [];
            }
            $debitTag = "$key:debit";
            $creditTag = "$key:credit";
            $oldDebit = $previous[$debitTag] ?? [];
            $oldCredit = $previous[$creditTag] ?? [];
            $oldAmount = array_sum($oldDebit);
            $oldTotal += $oldAmount;
            $newTotal += $amount;
            if ($oldAmount === $amount) {
                continue;
            }
            if (str_starts_with((string) ($plan['rule'] ?? ''), 'stock.a.supplier_return.')) {
                $changedReturnLines[] = (int) substr($key, strlen('stock.line.'));
            }
            $debit = array_key_first($oldDebit) ?? (($rule['debit_account_code'] ?? null) ?: $fallback[0]);
            $credit = array_key_first($oldCredit) ?? (($rule['credit_account_code'] ?? null) ?: $fallback[1]);
            $delta = $amount - $oldAmount;
            $value = StockValuation::cToDecimal(abs($delta));
            $dimensions = $plan['dims'] ?? [];
            $resolvedDimensions = $plan['resolved_dimensions'] ?? [];
            $lines[] = ['account_code' => $debit, 'side' => $delta > 0 ? 'debit' : 'credit', 'amount' => $value,
                'line_text' => $debitTag, 'pair_group' => $key, 'dimensions' => $resolvedDimensions['debit'] ?? $dimensions, 'stock_fixed_account' => $oldDebit !== []];
            $lines[] = ['account_code' => $credit, 'side' => $delta > 0 ? 'credit' : 'debit', 'amount' => $value,
                'line_text' => $creditTag, 'pair_group' => $key, 'dimensions' => $resolvedDimensions['credit'] ?? $dimensions, 'stock_fixed_account' => $oldCredit !== []];
        }
        if ($landedCosts !== null) {
            $this->appendLandedCosts($lines, $previous, $landedCosts,
                $this->historicalLandedDimensions($supplierId, (int) $doc['id'], $previous));
        }
        if ($lines === []) {
            return;
        }
        $pdo = $this->db->pdo();
        $id = (int) $doc['id'];
        if ($fresh) {
            $entryId = $this->post($supplierId, 'stock', $id, $doc, $lines, $actorId);
            $this->stampResolvedDimensions($supplierId, $id, $entryId);
            $this->link($supplierId, $id, $entryId);
            $this->notify($supplierId, $id, $entryId, 'post', 0);
            return;
        }

        Tax\StockTaxGuard::assertStockSourceMutable($pdo, $supplierId, $id);
        StockReturnMatchGuard::stock($pdo, $supplierId, $id, $changedReturnLines);
        $revision = (int) $doc['accounting_revision'] + 1;
        $pdo->prepare('INSERT INTO stock_accounting_adjustments
            (supplier_id, document_id, revision, old_amount, new_amount, created_by)
            VALUES (?, ?, ?, ?, ?, ?)')->execute([
                $supplierId, $id, $revision, StockValuation::cToDecimal($oldTotal),
                StockValuation::cToDecimal($newTotal), $actorId,
            ]);
        $adjustmentId = (int) $pdo->lastInsertId();
        $entryId = $this->post($supplierId, 'stock_adjustment', $adjustmentId, $doc, $lines, $actorId);
        $this->stampResolvedDimensions($supplierId, $id, $entryId);
        $pdo->prepare('UPDATE stock_accounting_adjustments SET journal_entry_id = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$entryId, $supplierId, $adjustmentId]);
        $pdo->prepare('UPDATE stock_documents SET accounting_revision = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$revision, $supplierId, $id]);
        $this->notify($supplierId, $id, $entryId, 'adjust', $revision);
    }

    public function datedCostLines(int $supplierId, string $date, array &$components): array
    {
        $maps = $this->analytics->map($supplierId, $date, currentRead: true);
        $rules = $this->rules->effectiveMap($supplierId, 'stock.a.');
        $redirects = $this->posting->singleAnalyticRedirects($supplierId, $date, currentRead: true);
        $rows = [];
        foreach ($components as &$component) {
            $acquisition = $component['acquisition_account'];
            foreach ($component['parts'] as &$part) {
                $type = $part['item_type'];
                $purpose = $part['purpose'] ?? 'receipt';
                if ($part['kind'] === 'expense') {
                    $fallback = self::ACCOUNTS[$type][$purpose][0] ?? null;
                    if ($fallback === null || $purpose === 'assembly_issue') {
                        throw new StockException('stock_dated_cost_lineage', 'U navazujícího výdeje nelze doložit účel pro dodatečné ocenění.', 409,
                            ['target_document_id' => $part['target_document_id'], 'target_line_id' => $part['target_line_id']]);
                    }
                    $account = ($rules["stock.a.$purpose.$type"]['debit_account_code'] ?? null) ?: $fallback;
                    $plan = json_decode($part['posting_plan'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                    $dimensions = $plan['resolved_dimensions']['debit'] ?? $plan['dims'] ?? [];
                } else {
                    $account = $maps[$part['warehouse_id']][$type]
                        ?? ($rules["stock.a.$purpose.$type"]['debit_account_code'] ?? null)
                        ?? self::ACCOUNTS[$type]['receipt'][0];
                    $dimensions = [];
                }
                $part['account_code'] = $redirects[$account] ?? $account;
                $part['counter_account_code'] = $acquisition;
                self::addDatedPair($rows, $part['account_code'], $acquisition, $part['amount_c'], $dimensions);
            }
            unset($part);
            if ($component['source_account'] !== null) {
                self::addDatedPair($rows, $acquisition, $component['source_account'], $component['amount']);
            }
        }
        unset($component);
        return $rows;
    }

    private static function addDatedPair(array &$rows, string $debit, string $credit, int $amount, array $dimensions = []): void
    {
        if ($amount === 0 || $debit === $credit) {
            return;
        }
        $key = 'stock.dated.' . count($rows);
        $value = StockValuation::cToDecimal(abs($amount));
        $rows[] = ['account_code' => $debit, 'side' => $amount > 0 ? 'debit' : 'credit', 'amount' => $value,
            'line_text' => "$key:debit", 'pair_group' => $key, 'stock_fixed_account' => true, 'dimensions' => $dimensions];
        $rows[] = ['account_code' => $credit, 'side' => $amount > 0 ? 'credit' : 'debit', 'amount' => $value,
            'line_text' => "$key:credit", 'pair_group' => $key, 'stock_fixed_account' => true];
    }

    public function postDatedCost(int $supplierId, string $date, array $doc, array $lines, ?int $actorId): int
    {
        $doc['doc_date'] = $date;
        $doc['description'] = mb_substr('Dodatečné ocenění: ' . $doc['doc_number'] . ' ' . $doc['description'], 0, 255);
        return $this->post($supplierId, 'stock_adjustment', null, $doc, $lines, $actorId);
    }

    private function appendLandedCosts(array &$lines, array $previous, array $landedCosts, array $historicalDimensions): void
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
                $dimensions = $historicalDimensions[$tag][$account] ?? null;
                $lines[] = ['account_code' => (string) $account, 'side' => ($delta > 0) === $isDebit ? 'debit' : 'credit',
                    'amount' => StockValuation::cToDecimal(abs($delta)), 'line_text' => $tag,
                    'pair_group' => substr($tag, 0, (int) strrpos($tag, ':')), 'dimensions' => $dimensions ?? [],
                    'stock_fixed_account' => $dimensions !== null];
            }
        }
    }

    public function reverse(int $supplierId, int $originalId, array $counter, ?int $actorId): void
    {
        Tax\StockTaxGuard::assertStockSourceMutable($this->db->pdo(), $supplierId, $originalId);
        $net = $this->journalLines($supplierId, [$originalId])[$originalId] ?? [];
        $landedDimensions = $this->historicalLandedDimensions($supplierId, $originalId, $net);
        $plans = $this->db->pdo()->prepare('SELECT line_no, accounting_posting_plan FROM stock_document_lines
            WHERE supplier_id = ? AND document_id = ? AND accounting_posting_plan IS NOT NULL');
        $plans->execute([$supplierId, $originalId]);
        $dimensions = [];
        while ($row = $plans->fetch(PDO::FETCH_ASSOC)) {
            $plan = json_decode($row['accounting_posting_plan'], true, 512, JSON_THROW_ON_ERROR);
            $key = 'stock.line.' . $row['line_no'];
            $dimensions["$key:debit"] = $plan['resolved_dimensions']['debit'] ?? $plan['dims'];
            $dimensions["$key:credit"] = $plan['resolved_dimensions']['credit'] ?? $plan['dims'];
        }
        $lines = [];
        foreach ($net as $tag => $accounts) {
            $isDebit = str_ends_with($tag, ':debit');
            $key = substr($tag, 0, (int) strrpos($tag, ':'));
            foreach ($accounts as $account => $amount) {
                if ($amount === 0) {
                    continue;
                }
                $lines[] = ['account_code' => (string) $account, 'side' => ($amount < 0) === $isDebit ? 'debit' : 'credit',
                    'amount' => StockValuation::cToDecimal(abs($amount)), 'line_text' => $tag,
                    'pair_group' => $key, 'dimensions' => $dimensions[$tag] ?? $landedDimensions[$tag][$account] ?? [],
                    'stock_fixed_account' => true];
            }
        }
        if ($lines !== []) {
            $id = (int) $counter['id'];
            $entryId = $this->post($supplierId, 'stock', $id, $counter, $lines, $actorId);
            $this->link($supplierId, $id, $entryId);
            $this->notify($supplierId, $originalId, $entryId, 'reverse', null, $id);
        }
    }

    private function notify(int $supplierId, int $documentId, int $entryId, string $operation, ?int $revision, ?int $counter = null): void
    {
        $pdo = $this->db->pdo();
        if (!StockAccountingFeatures::enabled($pdo, $supplierId, 'integrations')) return;
        if ($revision === null) {
            $stmt = $pdo->prepare('SELECT accounting_revision FROM stock_documents WHERE supplier_id = ? AND id = ?');
            $stmt->execute([$supplierId, $documentId]);
            $revision = (int) $stmt->fetchColumn();
        }
        $data = ['stock_document_id' => $documentId, 'journal_entry_id' => $entryId,
            'accounting_operation' => $operation, 'accounting_revision' => $revision];
        if ($counter !== null) $data['reversal_stock_document_id'] = $counter;
        \MyInvoice\Service\Integration\WebhookEvents::enqueue($pdo, $supplierId,
            \MyInvoice\Service\Integration\WebhookEvents::STOCK_ACCOUNTING, $data);
    }

    private function historicalLandedDimensions(int $supplierId, int $documentId, array $amounts): array
    {
        if (array_filter(array_keys($amounts), static fn (string $tag): bool => str_starts_with($tag, 'stock.landed.')) === []) {
            return [];
        }
        $tag = self::journalTagSql();
        $stmt = $this->db->pdo()->prepare("WITH entries AS (
            SELECT journal_entry_id FROM stock_documents WHERE supplier_id = ? AND id = ?
            UNION ALL
            SELECT journal_entry_id FROM stock_accounting_adjustments WHERE supplier_id = ? AND document_id = ?
        )
        SELECT {$tag} AS line_text, a.account_code,
            (SELECT JSON_OBJECTAGG(d.dimension_type_id, d.dimension_value_id) FROM journal_entry_line_dimensions d
             WHERE d.supplier_id = l.supplier_id AND d.line_id = l.id) AS dimensions
        FROM entries e
        JOIN journal_entry_lines l ON l.supplier_id = ? AND l.entry_id = e.journal_entry_id
        JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
        WHERE l.line_text LIKE 'stock.landed.%'");
        $stmt->execute([$supplierId, $documentId, $supplierId, $documentId, $supplierId]);
        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $tag = $row['line_text'];
            $code = $row['account_code'];
            $dimensions = json_decode($row['dimensions'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            ksort($dimensions);
            if (isset($result[$tag][$code]) && $result[$tag][$code] !== $dimensions) {
                throw new StockException('stock_dimension_history_changed',
                    'Stejný vedlejší náklad má v historii různé dimenze. Ověřte původní zápisy.', 409);
            }
            $result[$tag][$code] = $dimensions;
        }
        return $result;
    }

    private function stampResolvedDimensions(int $supplierId, int $documentId, int $entryId): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare("SELECT l.line_text, d.dimension_type_id, d.dimension_value_id
            FROM journal_entry_lines l
            LEFT JOIN journal_entry_line_dimensions d ON d.supplier_id = l.supplier_id AND d.line_id = l.id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND l.line_text LIKE 'stock.line.%'");
        $stmt->execute([$supplierId, $entryId]);
        $resolved = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (preg_match('/^stock\.line\.(\d+):(debit|credit)$/D', $row['line_text'], $match) !== 1) {
                continue;
            }
            $resolved[(int) $match[1]][$match[2]] ??= [];
            if ($row['dimension_type_id'] !== null) {
                $resolved[(int) $match[1]][$match[2]][(int) $row['dimension_type_id']] = (int) $row['dimension_value_id'];
            }
        }
        if ($resolved !== []) {
            $data = [];
            foreach ($resolved as $number => $dimensions) {
                $data[] = ['line_no' => $number, 'dimensions' => $dimensions];
            }
            $pdo->prepare("UPDATE stock_document_lines l
                JOIN JSON_TABLE(?, '$[*]' COLUMNS (line_no INT PATH '$.line_no', dims JSON PATH '$.dimensions')) r
                  ON r.line_no = l.line_no
                SET l.accounting_posting_plan = JSON_SET(l.accounting_posting_plan, '$.resolved_dimensions', JSON_EXTRACT(r.dims, '$'))
                WHERE l.supplier_id = ? AND l.document_id = ?")
                ->execute([json_encode($data, JSON_THROW_ON_ERROR), $supplierId, $documentId]);
        }
    }

    private function journalLines(int $supplierId, array $ids): array
    {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $tag = self::journalTagSql();
        $stmt = $this->db->pdo()->prepare("WITH entries AS (
            SELECT id AS document_id, journal_entry_id FROM stock_documents
             WHERE supplier_id = ? AND id IN ($placeholders) AND journal_entry_id IS NOT NULL
            UNION ALL
            SELECT document_id, journal_entry_id FROM stock_accounting_adjustments
             WHERE supplier_id = ? AND document_id IN ($placeholders)
        )
        SELECT e.document_id, {$tag} AS posting_tag, a.account_code, SUM(IF(l.side = 'debit', l.signed_amount, -l.signed_amount)) AS net_debit
          FROM entries e JOIN journal_entry_lines l ON l.supplier_id = ? AND l.entry_id = e.journal_entry_id
          JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
         GROUP BY e.document_id, posting_tag, a.account_code");
        $stmt->execute([$supplierId, ...$ids, $supplierId, ...$ids, $supplierId]);
        $result = [];
        while ($line = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $amount = StockValuation::valueToC($line['net_debit']);
            $tag = $line['posting_tag'];
            $result[(int) $line['document_id']][$tag][$line['account_code']] = str_ends_with($tag, ':debit') ? $amount : -$amount;
        }
        return $result;
    }

    private static function journalTagSql(): string
    {
        return "CASE WHEN l.pair_no IS NOT NULL AND l.side = 'credit'
                    AND EXISTS (SELECT 1 FROM journal_entry_lines same_pair
                        WHERE same_pair.supplier_id = l.supplier_id AND same_pair.entry_id = l.entry_id AND same_pair.pair_no = l.pair_no
                            AND same_pair.side = 'debit' AND same_pair.line_text = l.line_text)
               THEN CASE
                    WHEN l.line_text LIKE '%:debit' THEN CONCAT(LEFT(l.line_text, CHAR_LENGTH(l.line_text) - 6), ':credit')
                    WHEN l.line_text LIKE '%:credit' THEN CONCAT(LEFT(l.line_text, CHAR_LENGTH(l.line_text) - 7), ':debit')
                    ELSE l.line_text END
               ELSE l.line_text END";
    }

    private function post(int $supplierId, string $source, ?int $sourceId, array $doc, array $lines, ?int $actorId): int
    {
        try {
            $entryId = $this->posting->postDocument($supplierId, $source, $sourceId, $lines, [
                'entry_date' => $doc['doc_date'],
                'document_date' => $doc['doc_date'],
                'document_no' => $doc['doc_number'],
                'description' => $source === 'stock_adjustment'
                    ? mb_substr('Oprava ocenění: ' . $doc['description'], 0, 255)
                    : $doc['description'],
                'posted_by' => $actorId,
                'user_id' => $actorId,
            ]);
            $fixed = array_column(array_filter($lines, static fn (array $line): bool => $line['stock_fixed_account'] ?? false), null, 'line_text');
            if ($fixed !== []) {
                $stmt = $this->db->pdo()->prepare('SELECT l.line_text, a.account_code, d.dimension_type_id, d.dimension_value_id
                    FROM journal_entry_lines l
                    JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
                    LEFT JOIN journal_entry_line_dimensions d ON d.supplier_id = l.supplier_id AND d.line_id = l.id
                    WHERE l.supplier_id = ? AND l.entry_id = ?');
                $stmt->execute([$supplierId, $entryId]);
                $actual = [];
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $tag = $row['line_text'];
                    if (!isset($fixed[$tag])) {
                        continue;
                    }
                    if ((string) $fixed[$tag]['account_code'] !== $row['account_code']) {
                        throw new StockException('stock_account_history_changed', 'Původní účet se přesměroval. Ověřte platnost jeho historické kontace.', 409);
                    }
                    $actual[$tag] ??= [];
                    if ($row['dimension_type_id'] !== null) {
                        $actual[$tag][(int) $row['dimension_type_id']] = (int) $row['dimension_value_id'];
                    }
                }
                foreach ($fixed as $tag => $line) {
                    if (array_key_exists('dimensions', $line) && ($actual[$tag] ?? null) != $line['dimensions']) {
                        throw new StockException('stock_dimension_history_changed', 'Oprava by změnila původní dimenze. Zkontrolujte účinná pravidla účtování.', 409);
                    }
                }
            }
            return $entryId;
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
