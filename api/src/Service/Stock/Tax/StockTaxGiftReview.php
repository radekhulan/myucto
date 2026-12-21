<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockValuation;
use PDO;

final class StockTaxGiftReview
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockTaxGuard $guard,
        private readonly ActivityLogger $audit,
    ) {}

    public static function eligibleSql(string $alias): string
    {
        return "($alias.purpose='donation' AND JSON_VALUE($alias.proof,'$.gift_count')>0
            AND JSON_VALUE($alias.proof,'$.gift_unit_value') IS NOT NULL)";
    }

    public static function thresholdBasisSql(string $alias): string
    {
        return "IF(JSON_VALUE($alias.proof,'$.gift_matches_book')=1,$alias.book_cost,
            COALESCE(CAST(JSON_VALUE($alias.proof,'$.gift_base_total') AS DECIMAL(17,2)),
                JSON_VALUE($alias.proof,'$.gift_unit_value')*JSON_VALUE($alias.proof,'$.gift_count')))";
    }

    public function detail(int $supplierId, array $assessment, array $adjustments): array
    {
        $proof = $assessment['proof'];
        $count = (int) ($proof['gift_count'] ?? 0);
        if ($count === 0 || $assessment['purpose'] !== 'donation' || !isset($proof['gift_unit_value'])) return [];
        $bookBasis = ($proof['gift_matches_book'] ?? 0) === 1;
        $stmt = $this->db->pdo()->prepare('SELECT * FROM stock_tax_gift_reviews WHERE supplier_id=? AND assessment_id=? ORDER BY revaluation_on,id');
        $stmt->execute([$supplierId, $assessment['id']]);
        $reviews = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $reviews[$row['revaluation_on']][$row['revaluation_amount']] = $row;
        }
        $period = $this->db->pdo()->prepare('SELECT ends_on FROM accounting_periods WHERE supplier_id=? AND starts_on<=? AND ends_on>=? ORDER BY starts_on DESC LIMIT 1');
        $period->execute([$supplierId, $assessment['expense_on'], $assessment['expense_on']]);
        $endsOn = $period->fetchColumn() ?: $assessment['expense_on'];
        $perDay = [];
        foreach ($adjustments as $row) {
            $date = $row['entry_date'];
            $perDay[$date] = ($perDay[$date] ?? 0) + StockValuation::valueToC((string) $row['amount']);
        }
        $basis = $bookBasis ? StockValuation::valueToC((string) $assessment['book_cost'])
            : (isset($proof['gift_base_total']) ? StockValuation::valueToC($proof['gift_base_total'])
                : StockValuation::valueToC($proof['gift_unit_value']) * $count);
        $impact = 0;
        $threshold = $count * 50_000;
        $snapshots = [];
        foreach ($perDay as $date => $amount) {
            $wasOver = $basis + $impact > $threshold;
            $impact += $amount;
            $isOver = $basis + $impact > $threshold;
            if ($amount === 0 || !$wasOver && !$isOver && $basis <= $threshold) continue;
            $amountDecimal = StockValuation::cToDecimal($impact);
            $snapshots[] = ['revaluation_on' => $date, 'revaluation_amount' => $amountDecimal,
                'previous_unit_value' => StockValuation::cToDecimal(StockValuation::proportionalValue($basis + $impact - $amount, 1, $count)),
                'book_unit_value' => StockValuation::cToDecimal(StockValuation::proportionalValue($basis + $impact, 1, $count)),
                'threshold_exceeded' => $isOver, 'estimated_from_net' => !$bookBasis, 'prior_period' => $date > $endsOn, 'review' => $reviews[$date][$amountDecimal] ?? null];
        }
        return array_reverse($snapshots);
    }

    public function record(int $supplierId, int $assessmentId, array $input, int $actor): int
    {
        $date = StockTaxGuard::date($input['revaluation_on'] ?? null);
        $amount = $input['revaluation_amount'] ?? null;
        $unit = StockValuation::cToDecimal(StockValuation::valueToC(StockTaxGuard::decimal($input['unit_value'] ?? null, 2)));
        $reason = StockTaxGuard::text($input['reason'] ?? null, 4000);
        $evidence = StockTaxGuard::text($input['evidence_ref'] ?? null);
        return $this->guard->transaction($supplierId, function () use ($supplierId, $assessmentId, $input, $date, $amount, $unit, $reason, $evidence, $actor): int {
            $pdo = $this->db->pdo();
            $period = $this->guard->period($supplierId, $date);
            $stmt = $pdo->prepare("SELECT a.* FROM stock_tax_assessments a
                JOIN stock_documents d ON d.supplier_id=a.supplier_id AND d.id=a.active_document_id
                    AND d.accounting_revision=a.accounting_revision AND d.status='posted'
                WHERE a.supplier_id=? AND a.id=? AND " . self::eligibleSql('a') . ' FOR UPDATE');
            $stmt->execute([$supplierId, $assessmentId]);
            $assessment = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('stock_tax_document_not_found', 'Posouzení ocenění reklamního předmětu nebylo nalezeno.', 404);
            $assessment['proof'] = json_decode($assessment['proof'], true, flags: JSON_THROW_ON_ERROR);
            $stmt = $pdo->prepare("SELECT b.entry_date,SUM(b.amount) AS amount FROM stock_dated_cost_breakdown b
                JOIN stock_dated_cost_adjustments j ON j.supplier_id=b.supplier_id AND j.id=b.adjustment_id
                JOIN journal_entries e ON e.supplier_id=j.supplier_id AND e.id=j.journal_entry_id
                WHERE b.supplier_id=? AND b.target_document_id=? AND b.kind='expense'
                    AND b.entry_date<=? AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                GROUP BY b.entry_date ORDER BY b.entry_date");
            $stmt->execute([$supplierId, $assessment['stock_document_id'], $date]);
            $snapshots = $this->detail($supplierId, $assessment, $stmt->fetchAll(PDO::FETCH_ASSOC));
            $snapshot = $snapshots[0] ?? null;
            if ($snapshot === null || $snapshot['revaluation_on'] !== $date || $snapshot['revaluation_amount'] !== $amount) {
                throw new StockException('stock_tax_document_changed', 'Přecenění se změnilo. Načtěte jeho aktuální stav.', 409);
            }
            $prior = $assessment['expense_on'] < $period['starts_on']
                ? StockTaxGuard::text($input['prior_period_ref'] ?? null) : null;
            $vat = ($assessment['proof']['gift_vat_basis'] ?? null) === 'economic_gift'
                ? StockTaxGuard::text($input['vat_followup'] ?? null) : null;
            $belowLimit = StockValuation::valueToC($unit) <= 50_000
                && !(!$snapshot['estimated_from_net'] && $unit === $snapshot['book_unit_value'] && $snapshot['threshold_exceeded']);
            $deductible = $belowLimit && in_array($assessment['income_treatment'], ['promotional_gift', 'nondeductible'], true)
                && ($assessment['income_treatment'] === 'promotional_gift' || !empty($assessment['proof']['gift_above_limit']));
            if ($snapshot['review'] !== null) {
                $review = $snapshot['review'];
                if ($review['unit_value'] === $unit && $review['reason'] === $reason && $review['evidence_ref'] === $evidence
                    && $review['prior_period_ref'] === $prior && $review['vat_followup'] === $vat) return (int) $review['id'];
                throw new StockException('stock_tax_gift_review_exists', 'K tomuto ocenění už je uložené jiné posouzení.', 409);
            }
            $pdo->prepare('INSERT INTO stock_tax_gift_reviews
                (supplier_id,assessment_id,revaluation_on,revaluation_amount,unit_value,deductible,reason,evidence_ref,vat_followup,prior_period_ref,reviewed_by)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$supplierId, $assessmentId, $date, $amount, $unit, (int) $deductible, $reason, $evidence, $vat, $prior, $actor]);
            $id = (int) $pdo->lastInsertId();
            $this->audit->log('stock.tax.gift_revaluation.reviewed', $actor, 'stock_tax_assessment', $assessmentId,
                ['review_id' => $id, 'revaluation_on' => $date, 'deductible' => $deductible], supplierId: $supplierId);
            return $id;
        });
    }
}
