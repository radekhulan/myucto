<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Pair;

use MyInvoice\Service\Accounting\Payroll\PayrollCalculator;
use MyInvoice\Service\Accounting\Payroll\PayrollPostingService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Mzdy souhrnně za firmu po dvojicích předkontací (521/331, 524/336, 331/336, 331/342).
 * Mzdový modul (revize, PayrollPostingAdapter) pokrývá na úrovni builderu
 * PayrollPostingLineBuilderTest::testSingleEntryLinesArePairsWithTheSameTotals; tady
 * měsíční zápis z rekapitulace, který jde přímo do deníku.
 */
#[Group('integration')]
#[Group('pairs-e2e')]
final class PayrollPairsTest extends PairsTestCase
{
    protected const YEAR = 2026;

    public function testDetailedInsurancePairsUseActiveAccountsAndIgnoreMissingOverrides(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type)
            VALUES (?, '524.911', 'Náklady SP', 'expense'), (?, '524.912', 'Náklady ZP', 'expense'),
                   (?, '336.911', 'Závazek SP', 'liability'), (?, '336.912', 'Závazek ZP', 'liability'),
                   (?, '336.921', 'Srážka SP', 'liability')")
            ->execute(array_fill(0, 5, $this->supplierId));
        $pdo->prepare("INSERT INTO payroll_offices (supplier_id, code, name) VALUES (?, 'MAIN', 'Účtárna')")
            ->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO payroll_employer_settings
            (supplier_id, default_office_id, employer_social_insurance_debit_account, employer_health_insurance_debit_account,
             employer_social_insurance_credit_account, employer_health_insurance_credit_account,
             employee_social_insurance_credit_account, employee_health_insurance_credit_account, health_insurance_credit_account)
            VALUES (?, ?, '524.911', '524.912', '336.911', '336.912', '336.921', '336.999', '336.200')")
            ->execute([$this->supplierId, (int) $pdo->lastInsertId()]);

        $result = $this->container->get(PayrollPostingService::class)
            ->post($this->supplierId, self::YEAR, 6, 40000.00, PayrollCalculator::TYPE_EMPLOYEE, ['user_id' => $this->userId]);
        $pairs = $this->assertEntryPaired($pdo, $this->supplierId, (int) $result['journal_entry_id']);

        self::assertContains(['524.911', '336.911', '9920.00'], $pairs);
        self::assertContains(['524.912', '336.912', '3600.00'], $pairs);
        $deductions = [];
        foreach ($pairs as [$debit, $credit, $amount]) {
            if (str_starts_with($debit, '331') && str_starts_with($credit, '336')) {
                $deductions[$credit] = $amount;
            }
        }
        self::assertSame(['336.921' => '2840.00', '336.200' => '1800.00'], $deductions);
    }

    public function testMonthlyPayrollEntryIsPairedByPostingPairs(): void
    {
        $result = $this->container->get(PayrollPostingService::class)
            ->post($this->supplierId, self::YEAR, 6, 40000.00, PayrollCalculator::TYPE_EMPLOYEE, ['user_id' => $this->userId]);

        $pairs = $this->assertEntryPaired($this->db->pdo(), $this->supplierId, (int) $result['journal_entry_id']);
        $byAccounts = [];
        foreach ($pairs as [$debit, $credit]) {
            $byAccounts[substr($debit, 0, 3) . '/' . substr($credit, 0, 3)] = true;
        }
        self::assertArrayHasKey('521/331', $byAccounts);
        self::assertArrayHasKey('524/336', $byAccounts);
        self::assertArrayHasKey('331/336', $byAccounts);
        self::assertArrayHasKey('331/342', $byAccounts);
    }
}
