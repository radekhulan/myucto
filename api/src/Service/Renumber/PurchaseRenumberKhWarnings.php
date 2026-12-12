<?php

declare(strict_types=1);

namespace MyInvoice\Service\Renumber;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Report\KhSubmittedXmlReader;
use PDO;

final class PurchaseRenumberKhWarnings
{
    public function __construct(private readonly Connection $db) {}

    public function annotate(int $supplierId, array $plan): array
    {
        $dates = [];
        foreach ($plan['changes'] as $row) {
            if ($row['changed']) {
                $dates[] = substr($row['tax_date'] ?: $row['issue_date'], 0, 10);
                $dates[] = substr($row['effective_cost_date'] ?: $row['issue_date'], 0, 10);
            }
        }
        if ($dates === []) {
            return $plan;
        }

        $stmt = $this->db->pdo()->prepare(
            "SELECT period_year, period_month, period_quarter, xml_content
               FROM tax_submissions WHERE supplier_id = ? AND form_code = 'dphkh1'
                AND period_year BETWEEN ? AND ? AND status IN ('submitted','accepted')
                AND validation_status <> 'failed' AND form_variant IN ('B','O','N','E')
              ORDER BY submitted_at DESC, generated_at DESC, id DESC"
        );
        $stmt->execute([$supplierId, (int) substr(min($dates), 0, 4), (int) substr(max($dates), 0, 4)]);
        $filed = [];
        $aggregate = [];
        $periods = [];
        while (($submission = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $period = self::period($submission);
            $xml = (string) $submission['xml_content'];
            if (isset($periods[$period]) || $xml === '' || KhSubmittedXmlReader::isConfirmation($xml)) {
                continue;
            }
            try {
                $sections = KhSubmittedXmlReader::read($xml);
            } catch (\RuntimeException) {
                continue;
            }
            $periods[$period] = true;
            foreach (['A.2', 'B.1', 'B.2'] as $section) {
                foreach ($sections[$section] ?? [] as $row) {
                    $key = self::key($row['doc_number'], $row['counterparty_dic'], $row['tax_date']);
                    if ($key !== null) {
                        $filed[$key] = $section;
                    }
                }
            }
            if (!empty($sections['B.3'])) {
                $aggregate[$period] = true;
            }
        }

        foreach ($plan['changes'] as &$row) {
            if ($row['changed']) {
                $date = substr($row['tax_date'] ?: $row['issue_date'], 0, 10);
                $identity = self::key($row['vendor_invoice_number'], $row['vendor_dic'] ?? null, $date);
                if ($identity !== null && isset($filed[$identity])) {
                    $row['filed_kh_section'] = $filed[$identity];
                } elseif (($row['vat_deduction'] ?? 'none') !== 'none') {
                    $included = substr($row['effective_cost_date'] ?: $date, 0, 7);
                    $quarter = substr($included, 0, 4) . 'Q' . (int) ceil((int) substr($included, 5, 2) / 3);
                    $row['filed_kh_aggregate_period'] = isset($aggregate[$included]) || isset($aggregate[$quarter]);
                }
            }
            unset($row['vendor_dic'], $row['effective_cost_date'], $row['vat_deduction']);
        }
        unset($row);
        return $plan;
    }

    private static function period(array $submission): string
    {
        return $submission['period_month'] === null
            ? $submission['period_year'] . 'Q' . $submission['period_quarter']
            : sprintf('%04d-%02d', $submission['period_year'], $submission['period_month']);
    }

    private static function key(?string $number, ?string $dic, ?string $date): ?string
    {
        $number = mb_strtoupper(trim((string) $number));
        $dic = preg_replace('/^CZ|[^A-Z0-9]/', '', strtoupper((string) $dic));
        return $number !== '' && !empty($dic) && !empty($date) ? "$number|$dic|$date" : null;
    }
}
