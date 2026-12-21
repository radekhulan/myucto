<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountDefinitionRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Repository\VatCoefficientRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockValuation;
use PDO;

final class StockTaxVatReview
{
    public const SOURCE_TYPE = 'stock_tax_vat_review';

    public function __construct(
        private readonly Connection $db,
        private readonly StockTaxGuard $guard,
        private readonly VatCoefficientRepository $coefficients,
        private readonly TaxSubmissionRepository $submissions,
        private readonly ActivityLogger $audit,
    ) {}

    public function record(int $supplierId, int $assessmentId, array $input, int $actor): int
    {
        return $this->guard->transaction($supplierId, function () use ($supplierId, $assessmentId, $input, $actor): int {
            $pdo = $this->db->pdo();
            $q = $pdo->prepare("SELECT vat_on,vat_amount,proof FROM stock_tax_assessments
                WHERE supplier_id=? AND id=? AND cancelled_at IS NULL AND vat_treatment='section77' FOR UPDATE");
            $q->execute([$supplierId, $assessmentId]);
            $original = $q->fetch(PDO::FETCH_ASSOC);
            if (!$original || !$this->guard->hasFiledVatReturn($supplierId, $original['vat_on'], true)
                || StockValuation::valueToC((string) $original['vat_amount']) <= 0) {
                throw new StockException('stock_tax_vat_review_invalid', 'Pro přezkum vyberte původní vyrovnání ve vykázaném období DPH.');
            }
            $q = $pdo->prepare('SELECT * FROM stock_tax_vat_reviews WHERE supplier_id=? AND assessment_id=? FOR UPDATE');
            $q->execute([$supplierId, $assessmentId]);
            $review = $q->fetch(PDO::FETCH_ASSOC);
            $entryId = $input['journal_entry_id'] ?? null;
            if ($review && $entryId !== null) {
                $id = (int) $review['id'];
                $entryId = StockTaxGuard::id($entryId);
                if ($review['journal_entry_id'] !== null) {
                    if ($entryId === (int) $review['journal_entry_id']) return $id;
                    throw new StockException('stock_tax_vat_review_approved', 'Přezkum má schválený opravný zápis.', 409);
                }
                $amount = $this->restorable($supplierId, $assessmentId, $original, true);
                $this->validateJournal($supplierId, $entryId, $review['reviewed_on'], $amount);
                $pdo->prepare('UPDATE stock_tax_vat_reviews SET journal_entry_id=?,approved_amount=?,approved_by=?,approved_at=CURRENT_TIMESTAMP(6) WHERE supplier_id=? AND id=?')
                    ->execute([$entryId, StockValuation::cToDecimal($amount), $actor, $supplierId, $id]);
                $this->audit->log('stock.tax.vat_review.approved', $actor, 'stock_tax_vat_review', $id, ['journal_entry_id' => $entryId], supplierId: $supplierId);
                return $id;
            }
            $reviewedOn = StockTaxGuard::date($input['reviewed_on'] ?? null);
            $reason = StockTaxGuard::text($input['reason'] ?? null, 4000);
            $evidence = StockTaxGuard::text($input['evidence_ref'] ?? null);
            if ($reviewedOn <= $original['vat_on'] || $entryId !== null) StockTaxGuard::invalid();
            $amount = StockValuation::cToDecimal($this->restorable($supplierId, $assessmentId, $original, false));
            if ($review) {
                if ($reviewedOn === $review['reviewed_on'] && $reason === $review['reason'] && $evidence === $review['evidence_ref']
                    && $amount === $review['amount']) return (int) $review['id'];
                throw new StockException('stock_tax_vat_review_exists', 'Přezkum tohoto vyrovnání už je evidovaný.', 409);
            }
            $pdo->prepare('INSERT INTO stock_tax_vat_reviews (supplier_id,assessment_id,original_vat_on,reviewed_on,amount,reason,evidence_ref,reviewed_by)
                VALUES (?,?,?,?,?,?,?,?)')->execute([$supplierId, $assessmentId, $original['vat_on'], $reviewedOn, $amount, $reason, $evidence, $actor]);
            $id = (int) $pdo->lastInsertId();
            $this->audit->log('stock.tax.vat_review.recorded', $actor, 'stock_tax_vat_review', $id, ['assessment_id' => $assessmentId], supplierId: $supplierId);
            return $id;
        });
    }

    private function restorable(int $supplierId, int $assessmentId, array $assessment, bool $approving): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT claimed_vat,deduction_before_section76,section76_provisional_percent,section76_final_percent,claim_on,calculation
            FROM stock_tax_vat_sources WHERE supplier_id=? AND assessment_id=?');
        $stmt->execute([$supplierId, $assessmentId]);
        $sources = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $estimate = json_decode((string) $assessment['proof'], true, flags: JSON_THROW_ON_ERROR)['estimated_vat']['section76'] ?? null;
        if ($estimate !== null) $sources[] = $estimate;
        $sources = array_filter($sources, static fn (array $source): bool => $source['section76_provisional_percent'] !== null && $source['section76_final_percent'] === null);
        $claimYears = array_unique(array_map(static fn (array $source): int => (int) substr($source['claim_on'], 0, 4), $sources));
        $years = $this->coefficients->byYears($supplierId, $claimYears);
        $filed = $this->submissions->filedDphCoefficients($supplierId, $claimYears);
        $amount = StockValuation::valueToC((string) $assessment['vat_amount']);
        foreach ($sources as $source) {
            $year = (int) substr($source['claim_on'], 0, 4);
            $final = $filed[$year]['final_percent'] ?? (($years[$year]['settled_at'] ?? null) === null ? null : $years[$year]['final_percent']);
            if ($final === null) {
                if ($approving) {
                    throw new StockException('stock_tax_vat_review_needs_settlement', 'Před potvrzením přezkumu dokončete roční vypořádání koeficientu původního odpočtu.');
                }
                continue;
            }
            $calculation = json_decode($source['calculation'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $section74b = StockValuation::valueToC((string) ($calculation['section74b_part'] ?? 0));
            $amount += max(0, StockValuation::proportionalValue(StockValuation::valueToC((string) $source['deduction_before_section76']), $final, 100) - $section74b)
                - StockValuation::valueToC((string) $source['claimed_vat']);
        }
        return $amount;
    }

    private function validateJournal(int $supplierId, int $entryId, string $reviewedOn, int $amount): void
    {
        $pdo = $this->db->pdo();
        $q = $pdo->prepare('SELECT e.entry_date FROM journal_entries e WHERE e.supplier_id=? AND e.id=? AND '
            . self::liveJournalSql() . ' FOR UPDATE');
        $q->execute([$supplierId, $entryId]);
        $date = $q->fetchColumn();
        if ($date === false || $date < $reviewedOn) StockTaxGuard::invalid();
        $this->guard->period($supplierId, $date);
        $existing = $pdo->prepare('SELECT id FROM stock_tax_vat_reviews WHERE supplier_id=? AND journal_entry_id=? FOR UPDATE');
        $existing->execute([$supplierId, $entryId]);
        if ($existing->fetchColumn() !== false) {
            throw new StockException('stock_tax_vat_review_journal', 'Zápis už byl použit pro jiný přezkum DPH u zásob.', 409);
        }
        $q = $pdo->prepare("SELECT SUM(IF(a.account_code REGEXP '^343([.]|$)',IF(l.side='debit',l.signed_amount,-l.signed_amount),0)) AS vat
            FROM journal_entries e
            JOIN journal_entry_lines l ON l.supplier_id=e.supplier_id AND l.entry_id=e.id
            " . AccountDefinitionRepository::journalJoin($supplierId) . "
            WHERE e.supplier_id=? AND e.id=?");
        $q->execute([$supplierId, $entryId]);
        if (StockValuation::valueToC((string) $q->fetchColumn()) !== $amount || $amount <= 0) {
            throw new StockException('stock_tax_vat_review_journal', 'Připojte zaúčtovaný opravný doklad s odpovídajícím obnovením odpočtu na účtu 343.');
        }
    }

    public static function liveJournalSql(): string
    {
        return "e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND e.source_type IN ('manual','other_item')
            AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.supplier_id=e.supplier_id AND r.reversed_by=e.id)";
    }
}
