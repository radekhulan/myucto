<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class StockAcquisitionReviews
{
    public function __construct(private readonly Connection $db) {}

    public function context(int $supplierId, array $case): ?array
    {
        if ($case['kind'] !== 'unbilled') {
            return null;
        }
        $pdo = $this->db->pdo();
        $period = $this->period($supplierId, $case['decision_on']);
        $qty = StockValuation::qtyToT($case['released_quantity']);
        $stmt = $pdo->prepare(
            'SELECT l.doc_date FROM stock_document_lines l WHERE l.supplier_id = ? AND l.id = ?'
        );
        $stmt->execute([$supplierId, $case['stock_document_line_id']]);
        $receiptDate = $stmt->fetchColumn();
        $canCorrect = $period !== null && $period['status'] === 'open' && $period['approved_at'] === null
            && $receiptDate !== false && $receiptDate >= $period['starts_on']
            && ($period['locked_until'] === null || $receiptDate > $period['locked_until'])
            && $case['status'] === 'confirmed' && $qty < StockValuation::qtyToT($case['quantity']);
        return [
            'period_ends_on' => $period['ends_on'] ?? null,
            'period_status' => !empty($period['approved_at']) ? 'approved' : ($period['status'] ?? null),
            'period_locked' => $period === null || $period['status'] !== 'open' || $period['approved_at'] !== null
                || ($period['locked_until'] !== null && $case['decision_on'] <= $period['locked_until']),
            'can_correct' => $canCorrect,
        ];
    }

    public function list(int $supplierId, int $caseId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT r.*, IF(e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.entry_date = r.journal_entry_on
                            AND EXISTS (
                                SELECT 1 FROM journal_entry_lines l
                                  JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
                                 WHERE l.supplier_id = e.supplier_id AND l.entry_id = e.id
                                   AND a.account_code IN (c.acquisition_account, c.settlement_account)
                                 HAVING COUNT(DISTINCT a.account_code) = 1 AND MIN(a.account_code) = c.acquisition_account
                                    AND SUM(IF(l.side = 'credit', l.signed_amount, -l.signed_amount)) = r.difference_amount
                            ), 1, 0) AS journal_active
               FROM stock_acquisition_reviews r
               JOIN stock_acquisition_cases c ON c.supplier_id = r.supplier_id AND c.id = r.case_id
               LEFT JOIN journal_entries e ON e.supplier_id = r.supplier_id AND e.id = r.journal_entry_id
              WHERE r.supplier_id = ? AND r.case_id = ? ORDER BY r.discovered_on DESC, r.id DESC"
        );
        $stmt->execute([$supplierId, $caseId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function record(int $supplierId, array $case, array $input, ?int $actor): array
    {
        if ($case['kind'] !== 'unbilled' || $case['status'] !== 'confirmed') {
            throw new StockException('stock_acquisition_ineligible', 'Rozdíl lze posoudit pouze u potvrzené nevyfakturované dodávky.', 409);
        }
        $discovered = $input['discovered_on'] ?? null;
        $followup = $input['followup_on'] ?? null;
        $related = $input['relates_to_year_end'] ?? null;
        $classification = $input['classification'] ?? null;
        $materiality = $input['materiality'] ?? null;
        $decision = $input['decision'] ?? null;
        $amount = $input['difference_amount'] ?? null;
        if (!is_string($discovered) || !IsoDate::isValid($discovered) || $discovered < $case['decision_on']
            || !is_string($followup) || !IsoDate::isValid($followup) || $followup < $discovered
            || !is_bool($related) || !in_array($classification, ['error', 'estimate_change'], true)
            || !in_array($materiality, ['material', 'immaterial'], true)
            || !in_array($decision, ['under_review', 'controlled_correction', 'separate_posting', 'disclosure'], true)
            || !is_string($amount) || preg_match('/^-?[0-9]{1,12}(?:\.[0-9]{1,2})?$/D', $amount) !== 1
            || StockValuation::valueToC($amount) === 0) {
            throw new StockException('stock_acquisition_review_invalid', 'Zkontrolujte data, klasifikaci, významnost, rozdíl a navazující postup.', 422);
        }
        $notes = [];
        foreach (['evidence', 'prior_period_impact', 'current_period_impact', 'decision_note'] as $field) {
            $value = $input[$field] ?? null;
            if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 500) {
                throw new StockException('stock_acquisition_review_invalid', 'Doplňte podklad, rozhodnutí a dopad do obou období.', 422, ['field' => $field]);
            }
            $notes[] = trim($value);
        }
        $affected = $this->period($supplierId, $case['decision_on']);
        $target = $this->period($supplierId, $followup);
        if ($affected === null || $target === null) {
            throw new StockException('stock_acquisition_review_period', 'Pro původní i navazující datum musí existovat účetní období.', 422);
        }
        $context = $this->context($supplierId, $case);
        $locked = $context['period_locked'];
        if ($decision === 'controlled_correction' && (!$context['can_correct'] || !$related)) {
            throw new StockException('stock_acquisition_review_locked', 'Řízená oprava není pro původní období dostupná. Zvolte samostatný zápis, zveřejnění nebo další posouzení.', 409);
        }
        $entry = null;
        if ($decision === 'separate_posting' && !isset($input['journal_entry_id'])
            && ($target['status'] !== 'open' || $target['approved_at'] !== null
                || ($target['locked_until'] !== null && $followup <= $target['locked_until']))) {
            throw new StockException('stock_acquisition_review_period', 'Pro připravovaný zápis zvolte otevřené nezamčené období.', 409);
        }
        if (isset($input['journal_entry_id'])) {
            $entryId = filter_var($input['journal_entry_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($entryId === false || $decision !== 'separate_posting') {
                throw new StockException('stock_acquisition_review_journal', 'Vyberte existující účetní zápis samostatné opravy v navazujícím období.', 422);
            }
            $entry = $this->journal($supplierId, $entryId, (int) $target['id'], $discovered, $case, $amount);
        }

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO stock_acquisition_reviews
                 (supplier_id, case_id, discovered_on, relates_to_year_end, classification, materiality, difference_amount,
                  affected_period_id, affected_period_status, affected_period_locked, followup_on, followup_period_id,
                  decision, evidence, prior_period_impact, current_period_impact, decision_note,
                  journal_entry_id, journal_document_no, journal_entry_on, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $supplierId, $case['id'], $discovered, (int) $related, $classification, $materiality, $amount,
            $affected['id'], $affected['approved_at'] === null ? $affected['status'] : 'approved', (int) $locked,
            $followup, $target['id'], $decision, ...$notes,
            $entry['id'] ?? null, $entry['document_no'] ?? null, $entry['entry_date'] ?? null, $actor,
        ]);
        return ['id' => (int) $pdo->lastInsertId()];
    }

    private function period(int $supplierId, string $date): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT p.id, p.status, p.approved_at, p.starts_on, p.ends_on, s.locked_until
               FROM accounting_periods p
               LEFT JOIN accounting_supplier_settings s ON s.supplier_id = p.supplier_id
              WHERE p.supplier_id = ? AND ? BETWEEN p.starts_on AND p.ends_on ORDER BY p.starts_on DESC LIMIT 1'
        );
        $stmt->execute([$supplierId, $date]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function journal(int $supplierId, int $id, int $periodId, string $discovered, array $case, string $amount): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT j.id, j.document_no, j.entry_date
               FROM journal_entries j
               JOIN journal_entry_lines l ON l.supplier_id = j.supplier_id AND l.entry_id = j.id
               JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
              WHERE j.supplier_id = ? AND j.id = ? AND j.period_id = ? AND j.entry_date >= ?
                AND j.posted_at IS NOT NULL AND j.reversed_by IS NULL
                AND j.source_type IN ('manual', 'other_item', 'stock_adjustment')
                AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.supplier_id = j.supplier_id AND r.reversed_by = j.id)
                AND NOT EXISTS (SELECT 1 FROM stock_acquisition_events e WHERE e.supplier_id = j.supplier_id AND e.journal_entry_id = j.id)
                AND NOT EXISTS (SELECT 1 FROM stock_acquisition_reviews r WHERE r.supplier_id = j.supplier_id AND r.journal_entry_id = j.id)
                AND a.account_code IN (?, ?)
              GROUP BY j.id, j.document_no, j.entry_date
              HAVING COUNT(DISTINCT a.account_code) = 1 AND MIN(a.account_code) = ?
                 AND SUM(IF(l.side = 'credit', l.signed_amount, -l.signed_amount)) = ?
              LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$supplierId, $id, $periodId, $discovered, $case['acquisition_account'], $case['settlement_account'], $case['acquisition_account'], $amount]);
        $entry = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($entry === false) {
            throw new StockException('stock_acquisition_review_journal', 'Vyberte aktivní zápis se správným rozdílem na účtu pořízení bez souvztažného účtu dohadu a bez jiného posouzení.', 409);
        }
        return $entry;
    }
}
