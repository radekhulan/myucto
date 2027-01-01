<?php

declare(strict_types=1);

namespace MyInvoice\Service\Portfolio;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Report\EpoSupplierBlockBuilder;
use MyInvoice\Service\Tax\Return\TaxRepresentationService;
use MyInvoice\Service\Tax\TaxOfficeCatalog;

/**
 * Co firmě chybí v nastavení, aby z aplikace mohla podávat: finanční úřad a podepisující osoba
 * u plátců DPH, mzdový modul u firem, které účtují mzdy. Pravidla jsou táž jako u sestavení XML.
 */
final class PortfolioSetupService
{
    /** Jak dlouho zpět se hledají zaúčtované mzdy. */
    private const PAYROLL_LOOKBACK = '-4 months';

    private const OFFICE_LINK = '/admin/settings?tab=accounting#settings-tax-office';
    private const SIGNER_LINK = '/admin/settings?tab=accounting#settings-signer';
    private const PAYROLL_LINK = '/payroll/settings';

    /** Firma s vypnutými mzdami nastavení mezd neotevře, nejdřív je zapne. */
    private const PAYROLL_SWITCH_LINK = '/admin/settings?tab=accounting#settings-payroll';

    public function __construct(
        private readonly Connection $db,
        private readonly TaxRepresentationService $representations,
    ) {}

    /**
     * @param list<int> $taxIds firmy, u kterých uživatel vidí výkazy DPH
     * @param list<int> $payrollIds firmy, u kterých uživatel vidí JMHZ
     * @return array<int, list<array{code:string, link:string}>>
     */
    public function issues(array $taxIds, array $payrollIds, DateTimeImmutable $today): array
    {
        $issues = [];
        if ($taxIds !== []) {
            $suppliers = $this->rows(
                'SELECT id, taxpayer_type, financial_office_code, workplace_code, opr_jmeno, opr_prijmeni, opr_postaveni
                   FROM supplier WHERE id IN ({in}) AND (is_vat_payer = 1 OR is_identified = 1)',
                $taxIds,
            );
            foreach ($suppliers as $supplier) {
                $id = (int) $supplier['id'];
                $office = TaxOfficeCatalog::epoFilingProblem($supplier['financial_office_code'], $supplier['workplace_code']);
                if ($office !== null) {
                    $issues[$id][] = ['code' => $office === 'missing' ? 'tax_office_missing' : 'tax_office_invalid', 'link' => self::OFFICE_LINK];
                }
                if ($supplier['taxpayer_type'] === 'po'
                    && EpoSupplierBlockBuilder::corporateSignerMissing($supplier, ['represented' => false])
                    && EpoSupplierBlockBuilder::corporateSignerMissing($supplier, $this->representations->at($id, $today->format('Y-m-d')))) {
                    $issues[$id][] = ['code' => 'signer_missing', 'link' => self::SIGNER_LINK];
                }
            }
        }
        if ($payrollIds !== []) {
            $wages = $this->rows(
                "SELECT DISTINCT a.supplier_id AS id, s.payroll_enabled
                   FROM chart_of_accounts a
                   JOIN supplier s ON s.id = a.supplier_id
                  WHERE a.supplier_id IN ({in})
                    AND (a.account_code LIKE '521%' OR a.account_code LIKE '522%' OR a.account_code LIKE '523%')
                    AND NOT EXISTS (SELECT 1 FROM payroll_module_state m WHERE m.supplier_id = a.supplier_id AND m.status = 'active')
                    AND EXISTS (SELECT 1 FROM journal_entry_lines l
                                  JOIN journal_entries e ON e.id = l.entry_id
                                 WHERE l.account_id = a.id AND l.supplier_id = a.supplier_id
                                   AND e.entry_date >= ? AND e.entry_date <= ?)",
                $payrollIds,
                [$today->modify(self::PAYROLL_LOOKBACK)->format('Y-m-d'), $today->format('Y-m-d')],
            );
            foreach ($wages as $row) {
                $issues[(int) $row['id']][] = ['code' => 'payroll_missing', 'link' => $row['payroll_enabled'] ? self::PAYROLL_LINK : self::PAYROLL_SWITCH_LINK];
            }
        }

        return $issues;
    }

    /**
     * @param list<int> $ids
     * @param list<mixed> $params
     * @return list<array<string,mixed>>
     */
    private function rows(string $sql, array $ids, array $params = []): array
    {
        $statement = $this->db->pdo()->prepare(str_replace('{in}', implode(',', array_fill(0, count($ids), '?')), $sql));
        $statement->execute([...$ids, ...$params]);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }
}
