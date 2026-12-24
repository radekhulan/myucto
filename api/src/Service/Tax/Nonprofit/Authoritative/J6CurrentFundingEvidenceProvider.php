<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxPagedAssessmentRepository;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules;
use PDO;

final readonly class J6CurrentFundingEvidenceProvider implements J6FundingEvidenceProvider
{
    public function __construct(
        private Connection $db,
        private NonprofitTaxPagedAssessmentRepository $assessments,
        private J6HistoricProviderFactory $historic,
        private J6CurrentSourceFingerprinter $fingerprinter,
        private J6RevisionRules $revisionRules,
    ) {}

    public function fundingReferencePages(J6ReadContext $context, int $limit = 500): iterable
    {
        $this->context($context, $limit);
        $page = [];
        foreach ($this->history($context) as [$assessment, $current]) {
            $providers = $this->historic->create($this->assessments->binding($assessment), J6ReadMode::HISTORIC);
            foreach ($providers->calculation->pages('result', $limit) as $rows) {
                foreach ($rows as $row) {
                    if (($row['kind'] ?? null) !== 'revenue'
                        || !in_array($row['decision']['title'] ?? null,
                            \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::FUNDING_SOURCE_TITLES, true)) continue;
                    $row['reference_assessment_id'] = $assessment['id'];
                    $row['reference_context_current'] = $current;
                    $row['reference_current'] = $current;
                    $page[] = $row;
                    if (count($page) === $limit) {
                        yield $page;
                        $page = [];
                    }
                }
            }
        }
        if ($page !== []) yield $page;
    }

    public function fundingHistoryPages(J6ReadContext $context, int $limit = 500): iterable
    {
        $this->context($context, $limit);
        $page = [];
        foreach ($this->history($context) as [$assessment, $current]) {
            $providers = $this->historic->create($this->assessments->binding($assessment), J6ReadMode::HISTORIC);
            foreach ($providers->calculation->pages('usage', $limit) as $rows) {
                foreach ($rows as $row) {
                    $row['assessment_id'] = $assessment['id'];
                    $row['period_id'] = $assessment['period_id'];
                    $row['status'] = $assessment['status'];
                    $row['current'] = $current;
                    $page[] = $row;
                    if (count($page) === $limit) {
                        yield $page;
                        $page = [];
                    }
                }
            }
        }
        if ($page !== []) yield $page;
    }

    private function history(J6ReadContext $context): iterable
    {
        $stmt = $this->db->pdo()->prepare('SELECT starts_on FROM accounting_periods WHERE supplier_id=? AND id=? FOR UPDATE');
        $stmt->execute([$context->supplierId, $context->periodId]);
        $startsOn = $stmt->fetchColumn();
        if (!is_string($startsOn)) throw new \OutOfBoundsException('J6 funding period was not found.');
        $after = 0;
        do {
            $rows = $this->assessments->effectiveBeforePage($context->supplierId, $context->periodId, $startsOn, $after, 100, true);
            foreach ($rows as $assessment) {
                $after = $assessment['period_id'];
                if ($assessment['status'] !== 'confirmed') continue;
                $receipt = $assessment['graph_receipt'];
                if (!$receipt instanceof J6AssessmentGraphReceipt) $this->assessments->binding($assessment);
                $current = hash_equals($receipt->snapshotInputHash, $this->fingerprinter->fingerprint($context->supplierId,
                    $assessment['period_id'], true, rules: $this->revisionRules->forRevision($assessment, true))->inputHash);
                yield [$assessment, $current];
            }
        } while (count($rows) === 100);
    }

    private function context(J6ReadContext $context, int $limit): void
    {
        if (!in_array($context->mode, [J6ReadMode::CURRENT, J6ReadMode::FROZEN_CURRENT], true)
            || !$context->currentRead || !$this->db->pdo()->inTransaction()
            || $limit < 1 || $limit > 500) {
            throw new \LogicException('Current J6 funding evidence requires a locked owner transaction.');
        }
    }
}
