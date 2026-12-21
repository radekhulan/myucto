<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Stock\StockAccountingTaxSettings;
use MyInvoice\Service\Tax\Return\NonDeductibleCostsService;
use PDO;

final class StockVatEvidenceCheck
{
    private const PAGE_SIZE = 50;

    public function __construct(private readonly Connection $db) {}

    public function inspect(int $supplierId, string $from, string $to, bool $readFilings, int $offset): array
    {
        $pdo = $this->db->pdo();
        if (!StockAccountingTaxSettings::enabledForDate($pdo, $supplierId, $to)) {
            return ['enabled' => false];
        }
        $query = $pdo->prepare("SELECT stock_document_id AS document_id, vat_on
            FROM stock_tax_assessments
            WHERE supplier_id=? AND vat_on BETWEEN ? AND ? AND cancelled_at IS NULL
              AND vat_treatment='section77' AND JSON_QUERY(proof,'$.estimated_vat') IS NOT NULL
              AND COALESCE(JSON_VALUE(proof,'$.estimated_vat.section76.deduction_before_section76'),0) <= 0
            ORDER BY vat_on,id LIMIT ? OFFSET ?");
        $query->bindValue(1, $supplierId, PDO::PARAM_INT);
        $query->bindValue(2, $from);
        $query->bindValue(3, $to);
        $query->bindValue(4, self::PAGE_SIZE + 1, PDO::PARAM_INT);
        $query->bindValue(5, $offset, PDO::PARAM_INT);
        $query->execute();
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $gifts = new NonDeductibleCostsService($this->db);
        $pending = $pdo->prepare("SELECT MIN(a.stock_document_id)
            FROM stock_tax_norm_reclassifications r
            JOIN stock_tax_assessments a ON a.supplier_id=r.supplier_id AND a.id=r.assessment_id
            WHERE r.supplier_id=? AND r.journal_entry_id IS NULL
              AND a.expense_on BETWEEN ? AND ? AND a.cancelled_at IS NULL");
        $pending->execute([$supplierId, $from, $to]);
        return [
            'enabled' => true,
            'unlinked_norm_document' => (int) $pending->fetchColumn() ?: null,
            'pending_gifts' => $gifts->stockGiftThresholdChanges($supplierId, $from, $to)
                + $gifts->stockGiftThresholdChanges($supplierId, $from, $to, false),
            'estimates' => array_slice($rows, 0, self::PAGE_SIZE),
            'has_more' => count($rows) > self::PAGE_SIZE,
            'filings' => $readFilings ? $this->filings($supplierId, $from, $to) : null,
        ];
    }

    private function filings(int $supplierId, string $from, string $to): array
    {
        $archive = new TaxSubmissionRepository($this->db);
        $issues = [];
        $years = range((int) substr($from, 0, 4), (int) substr($to, 0, 4));
        $tips = [];
        foreach ($archive->filedDphChains($supplierId, $years) as $row) {
            $year = (int) $row['period_year'];
            $quarterly = (bool) $row['quarterly'];
            $key = $year . ':' . (int) $quarterly . ':' . $row['period_slot'];
            $slot = (int) $row['period_slot'];
            $month = $quarterly ? $slot * 3 : $slot;
            $end = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('Y-m-t');
            if ($end < $from || $end > $to) continue;
            $id = (int) $row['id'];
            $xml = simplexml_load_string((string) $row['xml_content'], options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $readable = $xml !== false && $xml->xpath('/Pisemnost/DPHDP3/*[self::Veta1 or self::Veta2 or self::Veta3 or self::Veta4 or self::Veta5 or self::Veta6]');
            $linked = !in_array($row['form_variant'], ['D', 'E'], true)
                || (isset($tips[$key]) && (int) $row['reference_submission_id'] === $tips[$key]);
            if (!$readable || !$linked) {
                $issues[] = ['submission_id' => $id, 'period_end' => $end, 'problem' => !$readable ? 'xml' : 'reference'];
            }
            $tips[$key] = $id;
        }
        return $issues;
    }
}
