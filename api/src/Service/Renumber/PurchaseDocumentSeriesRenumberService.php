<?php

declare(strict_types=1);

namespace MyInvoice\Service\Renumber;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceRenumberService;
use MyInvoice\Service\PurchaseInvoice\PurchaseNumberingDate;
use MyInvoice\Service\PurchaseInvoice\PurchaseNumberSeries;
use PDO;

final class PurchaseDocumentSeriesRenumberService extends AgendaRenumberService
{
    public function __construct(
        Connection $db,
        DocumentLockService $locks,
        ActivityLogger $activity,
        private readonly PurchaseInvoiceRepository $invoices,
        private readonly PurchaseInvoiceRenumberService $legacy,
    ) {
        parent::__construct($db, $locks, $activity);
    }

    protected function auditAction(): string { return 'purchase_invoice.renumbered'; }
    protected function table(): string { return 'purchase_invoices'; }
    protected function numberColumn(): string { return 'varsymbol'; }
    protected function hasRowVersion(): bool { return false; }
    protected function journalSourceType(): ?string { return 'purchase_invoice'; }
    protected function legacyKeepNumberShape(): bool { return true; }

    protected function legacySelectionPrefix(string $legacyKey): string
    {
        if ($legacyKey === 'purchase') {
            return 'legacy:purchase::';
        }
        return str_starts_with($legacyKey, 'purchase:') ? 'legacy:' . $legacyKey . ':' : 'unused:';
    }

    protected function suitableLegacyPattern(string $key, array $row): bool
    {
        $period = str_replace('-', '', substr($row['doc_date'], 0, 7));
        return str_ends_with($key, ':ALL') || str_ends_with($key, ':' . $period)
            || str_ends_with($key, ':' . substr($period, 0, 4));
    }

    protected function normalizeScope(int $supplierId, array $scope): array
    {
        $basis = $scope['date_basis'] ?? PurchaseNumberingDate::stored($this->db, $supplierId);
        if (!PurchaseNumberingDate::isValid($basis)) {
            throw new \InvalidArgumentException('Datum pro přečíslování musí být issue, received nebo tax.');
        }
        return ['date_basis' => $basis];
    }

    protected function seriesPatterns(int $supplierId, array $scope): array
    {
        $patterns = $this->nativePatterns($supplierId, ['purchase']);
        $series = PurchaseNumberSeries::all($this->invoices->purchaseSeriesSettings($supplierId));
        $month = new \DateTimeImmutable($scope['date_from']);
        $end = new \DateTimeImmutable($scope['date_to']);
        for (; $month <= $end; $month = $month->modify('+1 month')) {
            $period = $month->format('Ym');
            foreach ($series as $key => $definition) {
                $template = $definition['template'];
                $counterKey = PurchaseNumberSeries::counterKey($key, $template, $period);
                $bucket = explode(':', $counterKey, 2);
                $patternId = 'legacy:purchase:' . $key . ':' . end($bucket);
                $regex = PurchaseNumberSeries::counterRegex($template, $period);
                if ($regex !== null) {
                    $patterns[$patternId] ??= $regex;
                }
            }
        }
        return $patterns;
    }

    protected function monthRows(int $supplierId, string $from, string $to, array $scope, bool $forUpdate): array
    {
        $basis = $scope['date_basis'];
        $column = 'p.' . PurchaseNumberingDate::column($basis);
        $next = (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d');
        $params = [$supplierId];
        $series = '';
        if ($scope['series_storage'] === 'native') {
            $series = ' AND p.number_series_id = ?';
            $params[] = $scope['number_series_id'];
        } elseif ($scope['series_storage'] === 'legacy') {
            $series = ' AND p.number_series_id IS NULL';
        }
        $dateWhere = "{$column} >= ? AND {$column} < ?";
        $params = [...$params, $from, $next];
        if ($basis !== 'issue') {
            $dateWhere = "(($dateWhere) OR (p.issue_date >= ? AND p.issue_date < ? AND ({$column} IS NULL OR {$column} < '1000-01-01')))";
            $params = [...$params, $from, $next];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT p.id, p.varsymbol, p.number_series_id, p.document_kind, p.issue_date, p.received_at, p.tax_date,
                    p.effective_cost_date, p.vendor_invoice_number,
                    c.company_name, p.status, p.vat_deduction,
                    " . \MyInvoice\Service\Report\VatLedgerService::purchaseCounterpartyDicExpr($this->db, 'p', 'c') . " AS vendor_dic
               FROM purchase_invoices p
               JOIN clients c ON c.supplier_id = p.supplier_id AND c.id = p.vendor_id
              WHERE p.supplier_id = ? {$series} AND {$dateWhere} AND p.varsymbol IS NOT NULL AND p.varsymbol <> ''
              ORDER BY p.id" . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->execute($params);
        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = $row + [
                'number' => $row['varsymbol'],
                'doc_date' => PurchaseNumberingDate::of($row, $basis),
                'date_fallback' => PurchaseNumberingDate::usesFallback($row, $basis),
                'ref_dates' => array_values(array_filter([$row['issue_date'], $row['tax_date'], $row['effective_cost_date'], $row['received_at']])),
                'entry_ids' => [],
                'keep_reason' => null,
            ];
        }
        return $rows;
    }

    protected function describe(array $row): array
    {
        return PurchaseInvoiceRenumberService::describe($row + ['basis_date' => $row['doc_date']]) + [
            'number' => $row['number'],
            'effective_cost_date' => $row['effective_cost_date'],
            'vendor_dic' => $row['vendor_dic'],
            'vat_deduction' => $row['vat_deduction'],
        ];
    }

    protected function rewriteOtherCopies(int $supplierId, int $id, string $old, string $new): void
    {
        $this->legacy->rewriteCopies($supplierId, $id, $old, $new);
    }

    protected function rewriteSharedCopies(int $supplierId, array $moves): void
    {
        $this->legacy->rewritePaymentTexts($supplierId, $moves);
    }
}
