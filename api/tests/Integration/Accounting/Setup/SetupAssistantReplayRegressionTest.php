<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Setup;

use MyInvoice\Repository\AccountingSetupRepository;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Setup\AccountingSetupAnalysisService;
use MyInvoice\Service\Accounting\Setup\AccountingSetupReplayService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Regrese asistenta nastavení přes přehrání na syntetické historii čisté firmy:
 * úhrady faktur nikdy nedají bankovní pravidlo, pravidelný poplatek ano a pravidla
 * nákladů z historie zopakují skutečné zaúčtování.
 */
#[Group('integration')]
final class SetupAssistantReplayRegressionTest extends BankPostingTestCase
{
    private const OWN_ACCOUNT = '1900000007';

    public function testReplayOfSyntheticHistoryKeepsBankRulesOffSaldoAndExpenseRulesPrecise(): void
    {
        $supplierId = $this->cloneSupplier('double_entry');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplierId);
        $periodId = $this->periods->create($supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $statement = $this->statement(self::OWN_ACCOUNT, '0100', $supplierId);

        // 501.900 je výchozí účet materiálu: pravidlo na něj by nic nezměnilo a nevznikne.
        $this->analyticAccount($supplierId, '501.200', 'Kancelářské potřeby');
        $paper = $this->vendor($supplierId, 'Syntetický papírník');
        $cleaning = $this->vendor($supplierId, 'Syntetický úklid');
        foreach (range(1, 6) as $i) {
            $this->postedPurchase($supplierId, $paper, "SYN-P-{$i}", 'Kancelářský papír', '501.200', 'material', sprintf('%d-%02d-10', self::YEAR, $i));
            $this->postedPurchase($supplierId, $cleaning, "SYN-C-{$i}", 'Úklid kanceláře', '518.990', 'service', sprintf('%d-%02d-12', self::YEAR, $i));
        }

        foreach ([-2, -3, -4, -5] as $monthsAgo) {
            $payment = $this->tx($statement, '2000000018', 1210.0, $monthsAgo, 'Úhrada faktury');
            $this->postBankEntry($supplierId, $periodId, $payment, [['221', 'debit', 1210.0], ['311', 'credit', 1210.0]]);
            $fee = $this->tx($statement, '2000000026', -250.0, $monthsAgo, 'Měsíční poplatek');
            $this->postBankEntry($supplierId, $periodId, $fee, [['568', 'debit', 250.0], ['221', 'credit', 250.0]]);
        }
        $this->tx($statement, '2000000018', 1210.0, -1, 'Úhrada faktury');
        $this->tx($statement, '2000000026', -250.0, -1, 'Měsíční poplatek');

        $jobId = $this->container->get(ImportJobRepository::class)->create($supplierId, 'accounting_setup_analysis', [
            'date_from' => self::YEAR . '-01-01', 'date_to' => self::YEAR . '-12-31', 'use_ai' => false,
        ], $this->userId);
        $this->container->get(AccountingSetupAnalysisService::class)->run($jobId);
        $run = $this->container->get(AccountingSetupRepository::class)->runByJob($jobId);
        self::assertNotNull($run);

        $replay = $this->container->get(AccountingSetupReplayService::class)->replay((int) $run['id']);

        self::assertSame(0, $replay['bank']['saldo'], 'Úhrada faktury nesmí dostat bankovní pravidlo.');
        self::assertSame(1, $replay['bank']['rules'], 'Pravidlo vznikne jen pro pravidelný poplatek.');
        self::assertSame(100.0, $replay['bank']['precision_pct']);
        self::assertSame(1, $replay['bank']['open_recent_covered']);
        self::assertSame(100.0, $replay['expense']['by_source']['history']['precision_pct']);
        self::assertSame(12, $replay['expense']['by_source']['history']['hits']);
        self::assertArrayNotHasKey('catalog', $replay['expense']['by_source'], 'Dodavatel s pravidlem z historie nedostane katalogové pravidlo.');
    }

    private function vendor(int $supplierId, string $name): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Test 1", "Praha", "11000", ?, "synthetic-vendor@example.test", "cs", ?, 0, 1)'
        )->execute([$supplierId, $name, $this->czId, $this->currencyId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function postedPurchase(int $supplierId, int $vendorId, string $number, string $description, string $account, string $kind, string $date): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, vat_deduction,
                 issue_date, tax_date, due_date, received_at, currency_id, reverse_charge, is_fixed_asset,
                 total_without_vat, total_vat, total_with_vat, status, created_by)
             VALUES (?, ?, ?, "{}", "invoice", "full", ?, ?, ?, ?, ?, 0, 0, 1000, 0, 1000, "received", ?)'
        )->execute([$supplierId, $vendorId, $number, $date, $date, $date, $date, $this->currencyId, $this->userId]);
        $invoiceId = (int) $this->db->pdo()->lastInsertId();
        $vatRateId = (int) $this->db->pdo()->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index,
                 vat_classification_code, is_fixed_asset, expense_kind, expense_account_code)
             VALUES (?, ?, 1, "ks", 1000, ?, 0, 1000, 0, 1000, 0, "40", 0, ?, ?)'
        )->execute([$invoiceId, $description, $vatRateId, $kind, $account]);
        $this->posting->postDocument($supplierId, 'purchase_invoice', $invoiceId,
            $this->posting->buildFromPurchaseInvoice($supplierId, $invoiceId), [
                'entry_date' => $date, 'posted' => true,
                'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
            ]);
    }

    private function tx(int $statement, string $counterparty, float $amount, int $monthsAgo, string $description): int
    {
        $date = (new \DateTimeImmutable('first day of this month'))->modify($monthsAgo . ' months')->modify('+9 days');
        return $this->transaction($statement, $amount, [
            'posted_at' => $date->format('Y-m-d'),
            'counterparty_account' => $counterparty,
            'counterparty_bank' => '0100',
            'counterparty_name' => 'Syntetická protistrana ' . $counterparty,
            'description' => $description,
        ]);
    }

    /** @param list<array{0:string,1:string,2:float}> $lines */
    private function postBankEntry(int $supplierId, int $periodId, int $txId, array $lines): void
    {
        $map = $this->accounts->codeToIdMap($supplierId);
        $this->journal->insert([
            'supplier_id' => $supplierId,
            'period_id' => $periodId,
            'entry_date' => self::YEAR . '-06-10',
            'document_no' => 'BANK-' . $txId,
            'description' => 'Syntetické zaúčtování pohybu',
            'source_type' => 'bank',
            'source_id' => $txId,
            'posted_at' => date('Y-m-d H:i:s'),
            'posted_by' => $this->userId,
        ], array_map(static fn (array $line): array => [
            'account_id' => $map[$line[0]]['id'], 'side' => $line[1], 'amount' => $line[2],
        ], $lines));
    }
}
