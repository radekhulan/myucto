<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use PDO;

final class PurchaseApprovalRecurringReview
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseApprovalWorkflowSettingsRepository $settings,
        private readonly PurchaseApprovalWorkflowPlanner $planner,
    ) {}

    /** @return array<string,mixed>|null */
    public function review(int $supplierId, int $invoiceId, ?string $limit): ?array
    {
        $pdo = $this->db->pdo();
        $query = $pdo->prepare(
            'SELECT pi.vendor_id, pi.vendor_invoice_number, pi.issue_date, pi.currency_id, pi.document_kind,
                    pi.total_without_vat, pi.total_with_vat, pi.payment_iban, pi.payment_account_number, pi.payment_bank_code, c.code AS currency
               FROM purchase_invoices pi JOIN currencies c ON c.id = pi.currency_id AND c.supplier_id = pi.supplier_id
              WHERE pi.supplier_id = ? AND pi.id = ?',
        );
        $query->execute([$supplierId, $invoiceId]);
        $invoice = $query->fetch(PDO::FETCH_ASSOC);
        if ($invoice === false) return null;

        $date = new DateTimeImmutable($invoice['issue_date']);
        $month = $date->modify('first day of this month');
        $from = $month->format('Y-m-d');
        $to = $month->modify('+1 month')->format('Y-m-d');
        $scope = 'vendor_id = ? AND currency_id = ? AND document_kind = ?
                  AND id <> ? AND status IN (\'draft\',\'received\',\'booked\',\'paid\')';
        $parameters = [$supplierId, $invoice['vendor_id'], $invoice['currency_id'], $invoice['document_kind'], $invoiceId];

        $sum = $pdo->prepare("SELECT COUNT(*) AS document_count, COALESCE(SUM(total_with_vat), 0) AS total
                   FROM purchase_invoices WHERE supplier_id = ? AND $scope AND issue_date >= ? AND issue_date < ?");
        $sum->execute([...$parameters, $from, $to]);
        $period = $sum->fetch(PDO::FETCH_ASSOC);
        $total = round((float) $period['total'] + (float) $invoice['total_with_vat'], 2);

        $matches = $pdo->prepare("SELECT id, vendor_invoice_number, issue_date, total_with_vat
              FROM purchase_invoices WHERE supplier_id = ? AND $scope
                AND issue_date >= ? AND issue_date < ?
                AND ((vendor_invoice_number = ? AND vendor_invoice_number <> '')
                    OR (issue_date >= ? AND total_with_vat = ?))
              ORDER BY issue_date DESC, id DESC LIMIT 10");
        $matches->execute([
            ...$parameters, $month->modify('-12 months')->format('Y-m-d'), $to,
            $invoice['vendor_invoice_number'], $from, $invoice['total_with_vat'],
        ]);

        $previous = $pdo->prepare("SELECT id, vendor_invoice_number, issue_date, total_with_vat,
                        payment_iban, payment_account_number, payment_bank_code FROM purchase_invoices
                    WHERE supplier_id = ? AND $scope AND issue_date >= ? AND issue_date < ? AND status IN ('received','booked','paid')
                    ORDER BY issue_date DESC, id DESC LIMIT 1");
        $previous->execute([...$parameters, $month->modify('-12 months')->format('Y-m-d'), $from]);
        $previousInvoice = $previous->fetch(PDO::FETCH_ASSOC) ?: null;
        $paymentAccount = self::account($invoice);
        $previousAccount = $previousInvoice === null ? null : self::account($previousInvoice);
        return [
            'currency' => $invoice['currency'],
            'period_start' => $from,
            'period_end_exclusive' => $to,
            'period_total' => $total,
            'other_period_documents' => (int) $period['document_count'],
            'limit' => $limit === null ? null : (float) $limit,
            'over_limit' => $limit !== null && $total > (float) $limit,
            'gross_amount_changed' => $previousInvoice !== null
                && $previousInvoice['total_with_vat'] !== $invoice['total_with_vat'],
            'payment_account_changed' => $previousAccount !== null && $previousAccount !== $paymentAccount,
            'previous' => $previousInvoice === null ? null : self::brief($previousInvoice),
            'possible_duplicates' => array_map(self::brief(...), $matches->fetchAll(PDO::FETCH_ASSOC)),
            'split_signal' => $invoice['currency'] === 'CZK' && (float) $invoice['total_without_vat'] > 0
                ? $this->splitSignal($supplierId, $invoice, $scope, $parameters, $date)
                : null,
        ];
    }

    private function splitSignal(int $supplierId, array $invoice, string $scope, array $parameters, DateTimeImmutable $date): ?array
    {
        $settings = $this->settings->get($supplierId);
        if (!$settings['managed']) return null;
        $threshold = $this->planner->nearDocumentThreshold(
            $settings, $invoice['document_kind'], (int) $invoice['vendor_id'], (float) $invoice['total_without_vat'],
        );
        if ($threshold === null) return null;
        $amount = $threshold['amount_czk'];
        $peers = $this->db->pdo()->prepare("SELECT id, vendor_invoice_number, issue_date, total_with_vat, total_without_vat
            FROM purchase_invoices WHERE supplier_id = ? AND $scope AND issue_date >= ? AND issue_date < ?
             AND total_without_vat >= ? AND total_without_vat < ?
             ORDER BY issue_date DESC, id DESC LIMIT 10");
        $peers->execute([
            ...$parameters, $date->modify('-3 days')->format('Y-m-d'), $date->modify('+4 days')->format('Y-m-d'),
            round($amount * 0.9, 2), $amount,
        ]);
        $matches = $peers->fetchAll(PDO::FETCH_ASSOC);
        if ($matches === []) return null;
        $base = (float) $invoice['total_without_vat'];
        foreach ($matches as $row) {
            $base += (float) $row['total_without_vat'];
        }
        if ($base < $amount) return null;
        return [
            'rule_id' => $threshold['id'], 'rule_name' => $threshold['name'], 'threshold_czk' => $amount,
            'combined_base_czk' => round($base, 2),
            'related' => array_map(static fn (array $row): array => self::brief($row)
                + ['total_without_vat' => (float) $row['total_without_vat']], $matches),
        ];
    }

    private static function brief(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'document_number' => $row['vendor_invoice_number'],
            'issue_date' => $row['issue_date'], 'total_with_vat' => (float) $row['total_with_vat'],
        ];
    }

    private static function account(array $row): ?string
    {
        $iban = strtoupper(str_replace(' ', '', (string) $row['payment_iban']));
        if ($iban !== '') return $iban;
        $local = str_replace(' ', '', (string) $row['payment_account_number']);
        return $local !== '' ? $local . '/' . (string) $row['payment_bank_code'] : null;
    }
}
