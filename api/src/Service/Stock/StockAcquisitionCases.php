<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use PDO;

final class StockAcquisitionCases
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockAcquisitionSources $sources,
        private readonly PostingService $posting,
        private readonly PostingRuleRepository $rules,
        private readonly StockAcquisitionReviews $reviews,
    ) {}

    public function overview(int $supplierId, string $date, int $page, int $limit = 25): array
    {
        $pdo = $this->db->pdo();
        $new = StockAccountingMethod::isA($pdo, $supplierId, $date) && StockAccountingFeatures::enabled($pdo, $supplierId, 'settlements');
        $page = max(1, min(100000, $page));
        $limit = max(1, min(100, $limit));
        $source = StockAccountingMethod::isA($pdo, $supplierId, $date)
            ? $this->sources->page($supplierId, $date, $page, $limit)
            : ['items' => [], 'has_more' => false];
        $cases = $this->casePage($supplierId, $date, $page, $limit);
        $people = $pdo->prepare(
            'SELECT u.id, u.name FROM user_suppliers m JOIN users u ON u.id = m.user_id
             WHERE m.supplier_id = ? AND u.is_active = 1 ORDER BY u.name, u.id'
        );
        $people->execute([$supplierId]);
        return ['new_cases_enabled' => $new, 'as_of' => $date, 'page' => $page, 'sources' => $source, 'cases' => $cases,
            'people' => $people->fetchAll(PDO::FETCH_ASSOC)];

    }

    /** @return iterable<array<string,mixed>> */
    public function exportRows(int $supplierId, string $date): iterable
    {
        for ($page = 1; ; $page++) {
            $data = $this->overview($supplierId, $date, $page, 100);
            foreach ($data['sources']['items'] as $row) {
                yield [$row['kind'], $row['doc_number'], $row['source_on'], $row['age_days'], $row['description'],
                    $row['partner_name'], $row['available_quantity'], $row['available_amount'], $row['account_code'],
                    $row['expected_on'], $row['responsible_name'], $row['currency'], $row['exchange_rate'], 'uncovered'];
            }
            foreach ($data['cases']['items'] as $row) {
                yield [$row['kind'], $row['document_no'], $row['decision_on'], $row['age_days'], $row['item_name'],
                    null, $row['remaining_quantity'], $row['remaining_amount'], $row['acquisition_account'],
                    $row['expected_on'], $row['responsible_name'], 'CZK', null, $row['status']];
            }
            if (!$data['sources']['has_more'] && !$data['cases']['has_more']) {
                return;
            }
        }
    }

    public function quote(int $supplierId, string $kind, int $lineId, string $date, ?string $quantity = null): array
    {
        self::assertKind($kind);
        $source = $this->sources->candidate($supplierId, $kind, $lineId, $date);
        $qty = $quantity === null ? StockValuation::qtyToT($source['available_quantity']) : self::quantity($quantity);
        $available = StockValuation::qtyToT($source['available_quantity']);
        if ($qty <= 0 || $qty > $available) {
            throw new StockException('stock_acquisition_ineligible', 'Množství přesahuje volnou část pořízení.', 409);
        }
        $amount = (int) round(StockValuation::valueToC($source['available_amount']) * ($qty / $available));
        if ($amount <= 0) {
            throw new StockException('stock_acquisition_ineligible', 'Vybraná část pořízení nemá kladnou hodnotu v haléřích.', 409);
        }
        $settlement = $this->settlementCode($supplierId, $source['kind'], $source['item_type'], $date);
        $pending = $this->bridgeEntries($supplierId, $date, $source['account_code'], $settlement);
        $exact = [];
        foreach ($pending as $entry) {
            $found = StockValuation::valueToC($entry['debit_total']) === $amount
                && StockValuation::valueToC($entry['credit_total']) === $amount
                && (int) $entry['in_pair'] === (int) $entry['line_count']
                && in_array($entry['source_type'], ['manual', 'opening'], true) && $entry['entry_date'] === $date
                && $entry['pair_reversal'] === null;
            $exact[] = [
                'id' => (int) $entry['id'], 'document_no' => $entry['document_no'], 'entry_date' => $entry['entry_date'],
                'amount' => $entry['debit_total'], 'adoptable' => $found,
            ];
        }
        return $source + [
            'quantity' => StockValuation::tToDecimal($qty), 'amount' => StockValuation::cToDecimal($amount),
            'settlement_account' => $settlement, 'conflicts' => $exact,
        ];
    }

    public function createDraft(
        int $supplierId, string $kind, int $lineId, string $date, ?string $quantity, string $evidence,
        ?string $expected, ?int $responsible, ?int $actor,
    ): array {
        if (trim($evidence) === '' || mb_strlen($evidence) > 500) {
            throw new StockException('invalid_document', 'Zadejte podklad rozhodnutí v délce 1 až 500 znaků.', 422);
        }
        if ($expected !== null && $expected < $date) {
            throw new StockException('invalid_document', 'Očekávaný termín nesmí předcházet dni zaúčtování případu.', 422);
        }
        return $this->transaction($supplierId, function () use (
            $supplierId, $kind, $lineId, $date, $quantity, $evidence, $expected, $responsible, $actor,
        ): array {
            $pdo = $this->db->pdo();
            if (!StockAccountingFeatures::enabled($pdo, $supplierId, 'settlements')
                || !StockAccountingMethod::isA($pdo, $supplierId, $date, currentRead: true)) {
                throw new StockException('stock_acquisition_disabled', 'Nová vypořádání nejsou pro období a firmu povolena.', 409);
            }
            StockAccountingFeatures::assertNoPlannedB($pdo, $supplierId, $date);
            $this->validateResponsible($supplierId, $responsible);
            $plan = $this->quote($supplierId, $kind, $lineId, $date, $quantity);
            $duplicate = $pdo->prepare(
                "SELECT id FROM stock_acquisition_cases WHERE supplier_id = ? AND kind = ? AND status = 'draft'
                    AND (purchase_invoice_item_id = ? OR stock_document_line_id = ?) LIMIT 1 FOR UPDATE"
            );
            $invoiceItem = $kind === 'transit' ? $lineId : null;
            $receiptLine = $kind === 'unbilled' ? $lineId : null;
            $duplicate->execute([$supplierId, $kind, $invoiceItem, $receiptLine]);
            if ($id = $duplicate->fetchColumn()) {
                return $this->caseRow($supplierId, (int) $id);
            }
            $stmt = $pdo->prepare(
                'INSERT INTO stock_acquisition_cases
                    (supplier_id, kind, purchase_invoice_item_id, stock_document_line_id, source_entry_id, stock_item_id,
                     decision_on, expected_on, responsible_user_id, evidence, acquisition_account, settlement_account,
                     quantity, amount, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $supplierId, $kind, $invoiceItem, $receiptLine, $plan['source_entry_id'], $plan['stock_item_id'],
                $date, $expected, $responsible, trim($evidence), $plan['account_code'], $plan['settlement_account'],
                $plan['quantity'], $plan['amount'], $actor,
            ]);
            return $this->caseRow($supplierId, (int) $pdo->lastInsertId());
        });
    }

    public function confirm(int $supplierId, int $caseId, ?int $adoptEntryId, ?int $actor): array
    {
        return $this->transaction($supplierId, function () use ($supplierId, $caseId, $adoptEntryId, $actor): array {
            $pdo = $this->db->pdo();
            $case = $this->caseRow($supplierId, $caseId, true);
            if ($case['status'] === 'confirmed') {
                return $case;
            }
            if ($case['status'] !== 'draft') {
                throw new StockException('stock_acquisition_ineligible', 'Stornovaný návrh znovu nepotvrzujte. Vytvořte nový případ.', 409);
            }
            $date = $case['decision_on'];
            if (!StockAccountingMethod::isA($pdo, $supplierId, $date, currentRead: true)) {
                throw new StockException('stock_acquisition_disabled', 'Případ lze potvrdit pouze v období způsobu A.', 409);
            }
            if ($adoptEntryId === null) {
                $this->assertOpenDate($supplierId, $date);
            }
            $lineId = (int) ($case['purchase_invoice_item_id'] ?? $case['stock_document_line_id']);
            $plan = $this->quote($supplierId, $case['kind'], $lineId, $date, $case['quantity']);
            if ($case['acquisition_account'] !== $plan['account_code'] || $case['settlement_account'] !== $plan['settlement_account']
                || $case['amount'] !== $plan['amount'] || (int) $case['source_entry_id'] !== (int) $plan['source_entry_id']) {
                throw new StockException('stock_acquisition_evidence_conflict', 'Podklad se změnil. Zrušte návrh a načtěte nové částky.', 409);
            }
            $conflicts = array_column($plan['conflicts'], null, 'id');
            if ($adoptEntryId !== null) {
                if (empty($conflicts[$adoptEntryId]['adoptable']) || (new DocumentPostingGroup($this->db))->owner($supplierId, $adoptEntryId, true) !== null) {
                    throw new StockException('stock_acquisition_case_conflict',
                        'Ruční zápis neodpovídá účtům, částce a datu návrhu nebo patří jinému dokladu.', 409);
                }
            } elseif ($conflicts !== []) {
                throw new StockException('stock_acquisition_case_conflict',
                    'V období už jsou ruční nebo jiné zápisy na stejných účtech. Připojte shodný zápis nebo vypořádejte rozdíl.', 409,
                    ['entries' => $plan['conflicts']]);
            }
            $this->appendEvent($supplierId, $case, 'opening', $date, $case['quantity'], $case['amount'], null, null, $adoptEntryId, $actor);
            $pdo->prepare("UPDATE stock_acquisition_cases SET status = 'confirmed', confirmed_at = NOW() WHERE supplier_id = ? AND id = ?")
                ->execute([$supplierId, $caseId]);
            return $this->caseRow($supplierId, $caseId);
        });
    }

    public function detail(int $supplierId, int $caseId, string $date): array
    {
        $case = $this->caseRow($supplierId, $caseId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM stock_acquisition_events WHERE supplier_id = ? AND case_id = ? ORDER BY document_date, id'
        );
        $stmt->execute([$supplierId, $caseId]);
        $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $release = $case['status'] === 'confirmed' && $case['decision_on'] < $date
            ? $this->releaseEvidence($supplierId, $case, $date) : [];
        $reviewContext = $this->reviews->context($supplierId, $case);
        return ['case' => $case, 'events' => $events, 'release_candidates' => $release,
            'decision_period' => $this->dateState($supplierId, $case['decision_on']),
            'review_context' => $reviewContext, 'reviews' => $reviewContext === null ? [] : $this->reviews->list($supplierId, $caseId)];

    }

    public function recordReview(int $supplierId, int $caseId, array $input, ?int $actor): array
    {
        return $this->transaction($supplierId, function () use ($supplierId, $caseId, $input, $actor): array {
            return $this->reviews->record($supplierId, $this->caseRow($supplierId, $caseId, true), $input, $actor);
        });
    }

    public function release(int $supplierId, int $caseId, string $proofKind, int $proofId, string $date, ?int $actor): array
    {
        return $this->transaction($supplierId, function () use ($supplierId, $caseId, $proofKind, $proofId, $date, $actor): array {
            $case = $this->caseRow($supplierId, $caseId, true);
            if ($case['status'] !== 'confirmed' || $date <= $case['decision_on']) {
                throw new StockException('stock_acquisition_ineligible', 'Uvolnění patří po datu potvrzeného zaúčtování případu.', 409);
            }
            $this->assertOpenDate($supplierId, $date);
            $proof = array_column($this->releaseEvidence($supplierId, $case, $date), null, 'key')[$proofKind . ':' . $proofId] ?? null;
            if ($proof === null) {
                throw new StockException('stock_acquisition_ineligible', 'Navázaný příjem nebo faktura už není k uvolnění volná.', 409);
            }
            $usedQty = StockValuation::qtyToT($case['released_quantity']);
            $usedAmount = StockValuation::valueToC($case['released_amount']);
            $qty = min(StockValuation::qtyToT($proof['remaining_quantity']), StockValuation::qtyToT($case['quantity']) - $usedQty);
            if ($qty <= 0) {
                throw new StockException('stock_acquisition_ineligible', 'Případ je už zcela vypořádaný.', 409);
            }
            $target = (int) round(StockValuation::valueToC($case['amount']) * (($usedQty + $qty) / StockValuation::qtyToT($case['quantity'])));
            $amount = StockValuation::cToDecimal($target - $usedAmount);
            if ($target > $usedAmount && $this->bridgeEntries(
                $supplierId, $date, $case['acquisition_account'], $case['settlement_account'], release: true,
            ) !== []) {
                throw new StockException('stock_acquisition_case_conflict',
                    'V období už existuje ruční uvolnění se stejnou kombinací účtů. Před potvrzením vypořádejte tento zápis.', 409);
            }
            return $this->appendEvent($supplierId, $case, 'release', $date, StockValuation::tToDecimal($qty), $amount,
                (int) $proof['stock_document_line_id'], $proof['match_id'] === null ? null : (int) $proof['match_id'], null, $actor);
        });
    }

    public function cancel(int $supplierId, int $caseId, ?int $eventId, string $date, ?int $actor): array
    {
        return $this->transaction($supplierId, function () use ($supplierId, $caseId, $eventId, $date, $actor): array {
            $pdo = $this->db->pdo();
            $case = $this->caseRow($supplierId, $caseId, true);
            if ($case['status'] === 'reversed') {
                return $case;
            }
            if ($case['status'] === 'draft') {
                $pdo->prepare("UPDATE stock_acquisition_cases SET status = 'reversed' WHERE supplier_id = ? AND id = ?")
                    ->execute([$supplierId, $caseId]);
                return $this->caseRow($supplierId, $caseId);
            }
            $filter = $eventId === null ? "kind = 'opening'" : 'id = ?';
            $stmt = $pdo->prepare("SELECT * FROM stock_acquisition_events WHERE supplier_id = ? AND case_id = ? AND {$filter} FOR UPDATE");
            $stmt->execute($eventId === null ? [$supplierId, $caseId] : [$supplierId, $caseId, $eventId]);
            $event = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($event === false) {
                throw new StockException('not_found', 'Událost vypořádání nenalezena.', 404);
            }
            if ($event['reversed_on'] !== null) {
                return $case;
            }
            if ($date < $event['document_date'] || ($event['kind'] === 'opening' && StockValuation::qtyToT($case['released_quantity']) > 0)) {
                throw new StockException('stock_acquisition_case_conflict', 'Nejdříve stornujte dílčí uvolnění a zvolte platné datum storna.', 409);
            }
            $this->assertOpenDate($supplierId, $date);
            if ($event['kind'] === 'release') {
                StockAccountingFeatures::assertNoPlannedB($pdo, $supplierId, $case['decision_on']);
            }
            $reverse = null;
            if ($event['journal_entry_id'] !== null) {
                try {
                    $reverse = $this->posting->reverseAcquisitionEvent($supplierId, (int) $event['journal_entry_id'], (int) $event['id'], [
                        'entry_date' => $date, 'user_id' => $actor, 'posted_by' => $actor,
                        'description' => 'Storno vypořádání pořízení #' . $caseId,
                    ]);
                } catch (PostingException $e) {
                    throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus);
                }
            }
            $pdo->prepare('UPDATE stock_acquisition_events SET reversed_on = ?, reversal_entry_id = ? WHERE supplier_id = ? AND id = ?')
                ->execute([$date, $reverse, $supplierId, $event['id']]);
            if ($event['kind'] === 'opening') {
                $pdo->prepare("UPDATE stock_acquisition_cases SET status = 'reversed' WHERE supplier_id = ? AND id = ?")
                    ->execute([$supplierId, $caseId]);
            }
            return $this->caseRow($supplierId, $caseId);
        });
    }

    private function appendEvent(
        int $supplierId, array $case, string $kind, string $date, string $quantity, string $amount,
        ?int $lineId, ?int $matchId, ?int $adopt, ?int $actor,
    ): array {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO stock_acquisition_events
                (supplier_id, case_id, kind, document_date, quantity, amount, journal_entry_id,
                 stock_document_line_id, stock_purchase_match_id, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$supplierId, $case['id'], $kind, $date, $quantity, $amount, $adopt, $lineId, $matchId, $actor]);
        $eventId = (int) $pdo->lastInsertId();
        $journal = $adopt;
        if ($journal === null && StockValuation::valueToC($amount) > 0) {
            $bridge = $case['kind'] === 'transit';
            $swapped = $kind === 'release';
            $debit = $bridge !== $swapped ? $case['settlement_account'] : $case['acquisition_account'];
            $credit = $bridge !== $swapped ? $case['acquisition_account'] : $case['settlement_account'];
            $caption = $kind === 'release' ? 'Uvolnění pořízení' : ($bridge ? 'Zásoby na cestě' : 'Nevyfakturovaná dodávka');
            try {
                $journal = $this->posting->postDocument($supplierId, 'stock_acquisition', $eventId, [
                    ['account_code' => $debit, 'side' => 'debit', 'amount' => $amount],
                    ['account_code' => $credit, 'side' => 'credit', 'amount' => $amount],
                ], ['entry_date' => $date, 'user_id' => $actor, 'posted_by' => $actor, 'description' => $caption . ' #' . $case['id']]);
            } catch (PostingException $e) {
                throw new StockException($e->errorCode, $e->getMessage(), $e->httpStatus);
            }
            $pdo->prepare('UPDATE stock_acquisition_events SET journal_entry_id = ? WHERE supplier_id = ? AND id = ?')
                ->execute([$journal, $supplierId, $eventId]);
        }
        return ['id' => $eventId, 'case_id' => (int) $case['id'], 'journal_entry_id' => $journal, 'quantity' => $quantity, 'amount' => $amount];
    }

    private function releaseEvidence(int $supplierId, array $case, string $date): array
    {
        $invoiceItem = $case['purchase_invoice_item_id'];
        $receiptLine = $case['stock_document_line_id'];
        $stmt = $this->db->pdo()->prepare(
            "WITH ctx AS (SELECT ? AS sid, CAST(? AS DATE) AS from_on, CAST(? AS DATE) AS as_of,
                                 ? AS invoice_item, ? AS receipt_line, ? AS acquisition_account),
             evidence AS (
                SELECT CONCAT('receipt:', l.id) AS evidence_key, l.id AS stock_document_line_id, NULL AS match_id, l.qty AS qty,
                       d.doc_date AS proof_on, d.doc_number AS document_no, d.journal_entry_id AS proof_entry_id
                  FROM ctx
                  JOIN stock_document_lines l ON l.supplier_id = ctx.sid AND l.purchase_invoice_item_id = ctx.invoice_item
                  JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
                 WHERE d.status = 'posted' AND d.doc_type = 'receipt' AND d.accounting_purpose = 'receipt'
                   AND d.doc_date > ctx.from_on AND d.doc_date <= ctx.as_of
                UNION ALL
                SELECT CONCAT('match:', m.id), l.id, m.id, m.quantity,
                       CASE WHEN ctx.invoice_item IS NOT NULL THEN GREATEST(m.match_date, d.doc_date)
                            ELSE GREATEST(m.match_date, p.issue_date, pf.entry_date) END,
                       IF(ctx.invoice_item IS NOT NULL, d.doc_number, p.vendor_invoice_number),
                       IF(ctx.invoice_item IS NOT NULL, d.journal_entry_id, pf.id)
                  FROM ctx
                  JOIN stock_purchase_matches m ON m.supplier_id = ctx.sid AND m.reversed_at IS NULL
                     AND (m.purchase_invoice_item_id = ctx.invoice_item OR m.stock_document_line_id = ctx.receipt_line)
                  JOIN stock_document_lines l ON l.supplier_id = m.supplier_id AND l.id = m.stock_document_line_id
                  JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id AND d.status = 'posted'
                  JOIN purchase_invoice_items i ON i.id = m.purchase_invoice_item_id
                  JOIN purchase_invoices p ON p.supplier_id = m.supplier_id AND p.id = i.purchase_invoice_id
                  JOIN journal_entries pf ON pf.supplier_id = p.supplier_id AND pf.source_type = 'purchase_invoice'
                   AND pf.source_id = p.id AND pf.posted_at IS NOT NULL AND pf.reversed_by IS NULL
                 WHERE (ctx.invoice_item IS NULL OR d.doc_date > ctx.from_on)
                   AND (ctx.receipt_line IS NULL OR pf.entry_date > ctx.from_on)
                   AND p.status <> 'cancelled'
             )
             SELECT ev.evidence_key AS `key`, ev.stock_document_line_id, ev.match_id, ev.proof_on, ev.document_no,
                    ev.qty - COALESCE(SUM(IF(c.kind = ?, e.quantity, 0)), 0) AS remaining_quantity
               FROM evidence ev CROSS JOIN ctx
               LEFT JOIN stock_acquisition_events e ON e.supplier_id = ctx.sid AND e.kind = 'release' AND e.reversed_on IS NULL
                  AND (e.stock_purchase_match_id = ev.match_id OR (ev.match_id IS NULL AND e.stock_purchase_match_id IS NULL
                        AND e.stock_document_line_id = ev.stock_document_line_id))
               LEFT JOIN stock_acquisition_cases c ON c.supplier_id = e.supplier_id AND c.id = e.case_id
              WHERE ev.proof_on > ctx.from_on AND ev.proof_on <= ctx.as_of
                AND EXISTS (
                    SELECT 1 FROM journal_entries j
                      JOIN journal_entry_lines l ON l.supplier_id = j.supplier_id AND l.entry_id = j.id
                      JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
                     WHERE j.supplier_id = ctx.sid AND j.id = ev.proof_entry_id
                       AND j.posted_at IS NOT NULL AND j.reversed_by IS NULL
                       AND j.entry_date > ctx.from_on AND j.entry_date <= ctx.as_of
                       AND a.account_code = ctx.acquisition_account
                       AND l.side = IF(ctx.invoice_item IS NOT NULL, 'credit', 'debit')
                       AND l.signed_amount > 0
                )
              GROUP BY ev.evidence_key, ev.stock_document_line_id, ev.match_id, ev.proof_on, ev.document_no, ev.qty
              HAVING remaining_quantity > 0
              ORDER BY ev.proof_on, ev.evidence_key"
        );
        $stmt->execute([$supplierId, $case['decision_on'], $date, $invoiceItem, $receiptLine, $case['acquisition_account'], $case['kind']]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function caseRow(int $supplierId, int $caseId, bool $lock = false): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT c.*,
                    COALESCE(SUM(IF(e.kind = \'release\' AND e.reversed_on IS NULL, e.quantity, 0)), 0) AS released_quantity,
                    COALESCE(SUM(IF(e.kind = \'release\' AND e.reversed_on IS NULL, e.amount, 0)), 0) AS released_amount
               FROM stock_acquisition_cases c LEFT JOIN stock_acquisition_events e ON e.supplier_id = c.supplier_id AND e.case_id = c.id
              WHERE c.supplier_id = ? AND c.id = ? GROUP BY c.id' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $caseId]);
        $case = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($case === false) {
            throw new StockException('not_found', 'Případ pořízení nenalezen.', 404);
        }
        return $case;
    }

    private function casePage(int $supplierId, string $date, int $page, int $limit): array
    {
        $take = $limit + 1;
        $skip = ($page - 1) * $limit;
        $stmt = $this->db->pdo()->prepare(
            "WITH ctx AS (SELECT ? AS sid, CAST(? AS DATE) AS as_of), lifecycle AS (
                SELECT e.case_id, SUM(IF(e.kind = 'release', e.quantity, 0)) AS qty,
                       SUM(IF(e.kind = 'release', e.amount, 0)) AS amount, MAX(IF(e.kind = 'opening', 1, 0)) AS active
                  FROM ctx JOIN stock_acquisition_events e ON e.supplier_id = ctx.sid AND e.document_date <= ctx.as_of
                 WHERE e.reversed_on IS NULL OR e.reversed_on > ctx.as_of GROUP BY e.case_id
             )
             SELECT c.id, c.kind, c.decision_on, c.expected_on, c.evidence, c.acquisition_account, c.settlement_account,
                    c.quantity - COALESCE(l.qty, 0) AS remaining_quantity, c.amount - COALESCE(l.amount, 0) AS remaining_amount,
                    CASE WHEN l.active = 1 THEN 'confirmed' WHEN c.status = 'draft' THEN 'draft' ELSE 'inactive' END AS status,
                    DATEDIFF(ctx.as_of, c.decision_on) AS age_days, s.name AS item_name, u.name AS responsible_name,
                    COALESCE(p.vendor_invoice_number, p.varsymbol, d.doc_number) AS document_no
               FROM ctx JOIN stock_acquisition_cases c ON c.supplier_id = ctx.sid AND c.decision_on <= ctx.as_of
               JOIN stock_items s ON s.supplier_id = c.supplier_id AND s.id = c.stock_item_id
               LEFT JOIN lifecycle l ON l.case_id = c.id
               LEFT JOIN user_suppliers owner ON owner.supplier_id = c.supplier_id AND owner.user_id = c.responsible_user_id
               LEFT JOIN users u ON u.id = owner.user_id
               LEFT JOIN purchase_invoice_items i ON i.id = c.purchase_invoice_item_id
               LEFT JOIN purchase_invoices p ON p.supplier_id = c.supplier_id AND p.id = i.purchase_invoice_id
               LEFT JOIN stock_document_lines dl ON dl.supplier_id = c.supplier_id AND dl.id = c.stock_document_line_id
               LEFT JOIN stock_documents d ON d.supplier_id = dl.supplier_id AND d.id = dl.document_id
              WHERE l.active = 1 OR c.status = 'draft'
              ORDER BY c.decision_on DESC, c.id DESC LIMIT {$take} OFFSET {$skip}"
        );
        $stmt->execute([$supplierId, $date]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => array_slice($rows, 0, $limit), 'has_more' => count($rows) > $limit];
    }

    private function bridgeEntries(int $supplierId, string $date, string $acquisition, string $settlement, bool $release = false): array
    {
        $p = $this->db->pdo()->prepare(
            'SELECT e.id, e.entry_date, e.document_no, e.source_type,
                    COUNT(j.id) AS line_count,
                    SUM(IF((a.account_code = ? AND j.side = ?) OR (a.account_code = ? AND j.side = ?), 1, 0)) AS in_pair,
                    SUM(IF(j.side = \'debit\', j.signed_amount, 0)) AS debit_total,
                    SUM(IF(j.side = \'credit\', j.signed_amount, 0)) AS credit_total,
                    MAX(r.entry_id) AS pair_reversal
               FROM accounting_periods p
               JOIN journal_entries e ON e.supplier_id = p.supplier_id AND e.period_id = p.id AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
               JOIN journal_entry_lines j ON j.supplier_id = e.supplier_id AND j.entry_id = e.id
               JOIN chart_of_accounts a ON a.supplier_id = j.supplier_id AND a.id = j.account_id
               LEFT JOIN stock_acquisition_events managed ON managed.supplier_id = e.supplier_id
                    AND (managed.journal_entry_id = e.id OR managed.reversal_entry_id = e.id)
               LEFT JOIN journal_pair_reversals r ON r.supplier_id = e.supplier_id AND r.entry_id = e.id
              WHERE p.supplier_id = ? AND ? BETWEEN p.starts_on AND p.ends_on
                AND e.source_type <> \'stock_acquisition\' AND NOT (e.source_type = \'opening\' AND e.source_id IS NOT NULL)
                AND managed.id IS NULL
              GROUP BY e.id, e.entry_date, e.document_no, e.source_type
              HAVING SUM(a.account_code = ? AND j.side = ?) > 0 AND SUM(a.account_code = ? AND j.side = ?) > 0
              ORDER BY e.entry_date, e.id LIMIT 30'
        );
        $assetCredit = (!str_starts_with($settlement, '389')) !== $release;
        $pair = [$acquisition, $assetCredit ? 'credit' : 'debit', $settlement, $assetCredit ? 'debit' : 'credit'];
        $p->execute([...$pair, $supplierId, $date, ...$pair]);
        return $p->fetchAll(PDO::FETCH_ASSOC);
    }

    private function settlementCode(int $supplierId, string $kind, string $itemType, string $date): string
    {
        $fallback = $kind === 'unbilled' ? '389' : ($itemType === 'material' ? '119' : '139');
        $rule = $this->rules->resolve($supplierId, 'stock.a.' . $kind . '.' . $itemType);
        $code = $rule[$kind === 'unbilled' ? 'credit_account_code' : 'debit_account_code'] ?? $fallback;
        if ($code !== $fallback && !str_starts_with($code, $fallback . '.')) {
            throw new StockException('stock_acquisition_evidence_conflict', 'Předkontace vypořádání odkazuje na nesprávnou syntetiku.', 409);
        }
        return $this->posting->singleAnalyticRedirects($supplierId, $date, $this->db->pdo()->inTransaction())[$code] ?? $code;
    }

    private function dateState(int $supplierId, string $date, bool $currentRead = false): array
    {
        $period = $this->db->pdo()->prepare(
            "SELECT a.id, a.status, s.locked_until FROM accounting_periods a
             LEFT JOIN accounting_supplier_settings s ON s.supplier_id = a.supplier_id
             WHERE a.supplier_id = ? AND ? BETWEEN a.starts_on AND a.ends_on ORDER BY a.starts_on DESC LIMIT 1"
             . ($currentRead ? ' FOR UPDATE' : '')
        );
        $period->execute([$supplierId, $date]);
        $row = $period->fetch(PDO::FETCH_ASSOC);
        return [
            'id' => $row === false ? null : (int) $row['id'], 'status' => $row['status'] ?? null,
            'locked' => isset($row['locked_until']) && $date <= $row['locked_until'],
        ];
    }

    private function assertOpenDate(int $supplierId, string $date): void
    {
        $state = $this->dateState($supplierId, $date, true);
        if ($state['status'] !== 'open' || $state['locked']) {
            throw new StockException('period_not_open', 'Případ lze zaúčtovat jen v otevřeném nezamčeném období. Rozpracovanou uzávěrku nejprve bezpečně přerušte. Koncept zůstane uložený.', 409);
        }
    }

    private function validateResponsible(int $supplierId, ?int $userId): void
    {
        if ($userId === null) {
            return;
        }
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM user_suppliers WHERE supplier_id = ? AND user_id = ?');
        $stmt->execute([$supplierId, $userId]);
        if (!$stmt->fetchColumn()) {
            throw new StockException('invalid_reference', 'Odpovědná osoba musí mít přístup do této firmy.', 422);
        }
    }

    private static function assertKind(string $kind): void
    {
        if (!in_array($kind, ['transit', 'unbilled'], true)) {
            throw new StockException('invalid_document', 'Neplatný druh případu skladového pořízení.', 422);
        }
    }

    private static function quantity(string $value): int
    {
        if (preg_match('/^\d{1,11}(\.\d{1,3})?$/D', $value) !== 1) {
            throw new StockException('invalid_document', 'Zadejte množství nejvýše na tři desetinná místa.', 422);
        }
        return StockValuation::qtyToT($value);
    }

    private function transaction(int $supplierId, callable $work): array
    {
        $pdo = $this->db->pdo();
        return TransactionFailure::retrying($pdo, function () use ($supplierId, $work): array {
            $guard = new DimensionPeriodGuard($this->db);
            return $guard->transaction(function () use ($guard, $supplierId, $work): array {
                $guard->lockPeriods($supplierId);
                return $work();
            });
        });
    }
}
