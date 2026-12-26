<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\TaxEvidence;

use MyInvoice\Service\Accounting\Reports\ReportXlsxExporter;
use MyInvoice\Service\Pdf\TaxEvidenceCashJournalPdfRenderer;
use MyInvoice\Service\TaxEvidence\CashJournalAccounts;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class CashJournalOpeningBalancesTest extends CashJournalTestCase
{
    private function opening(string $key, string $date, float $czk, bool $active = true, ?int $supplier = null,
        string $currency = 'CZK', ?float $amount = null, string $label = 'Pokladna'): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO tax_evidence_openings
                (supplier_id, effective_on, instrument, account_key, label, currency, amount, amount_czk, active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$supplier ?? $this->supplierId, $date, explode(':', $key)[0], $key, $label,
            $currency, $amount ?? $czk, $czk, (int) $active]);
    }

    private function bankKeys(): array
    {
        return (new CashJournalAccounts($this->db))->statementKeys(
            $this->supplierId,
            $this->repo->matchingStatementIds($this->supplierId),
        );
    }

    public function testLatestStateRestartsOnlyOneCashRegisterAndKeepsSameDayMovements(): void
    {
        $sid = $this->supplierId;
        $first = $this->registerId;
        $key = 'cash:' . $first;
        $this->cashDoc('in', 'sale', 2000.0, date: '2098-12-01');
        $this->cashDoc('in', 'sale', 0.01, date: '2098-12-20');
        $this->cashDoc('in', 'sale', 100.12, date: '2099-01-01');
        $this->db->pdo()->prepare("UPDATE cash_registers SET name = 'Prodejna', account_code = '211.123', is_default = 0 WHERE id = ?")->execute([$first]);
        $this->registerId = $this->cashRegister($sid);
        $this->cashDoc('in', 'sale', 99.99, date: '2098-12-10');
        $old = $this->fullYear($sid);
        self::assertSame(2100.0, $old['opening_balance']);
        self::assertSame([], $old['balance_changes']);
        self::assertSame(0.0, $old['balance_adjustment']);
        $this->opening($key, '2098-12-20', 250.0);
        $this->opening($key, '2099-01-01', 12000.0);
        $this->opening($key, '2099-01-02', 90000.0, active: false);
        $this->opening($key, '2100-01-01', 999.0);
        $this->opening($key, '2099-01-02', 80000.0, supplier: $this->cloneSupplier('tax_evidence', false));

        $journal = $this->fullYear($sid);
        self::assertSame(12099.99, $journal['opening_balance']);
        self::assertSame(12200.11, $journal['closing_balance']);
        self::assertSame([12200.11], array_column($journal['rows'], 'running_balance'));
        self::assertSame([], $journal['balance_changes']);
        self::assertSame($old['totals'], $journal['totals']);
        self::assertSame($old['checks'], $journal['checks']);
        self::assertSame(250.01, $this->repo->accountBalancesBefore($sid, '2099-01-01')[$key]);
        self::assertSame(12099.99, $this->repo->openingBalance($sid, '2099-01-01'));
        self::assertSame(12100.12, $this->repo->accountBalancesBefore($sid, '2099-01-02')[$key]);
        $this->registerId = $first;
        $this->cashDoc('in', 'sale', 1000.0, date: '2098-12-27');
        self::assertSame(1250.01, $this->repo->accountBalancesBefore($sid, '2099-01-01')[$key]);
        self::assertSame(12099.99, $this->repo->openingBalance($sid, '2099-01-01'));
        self::assertSame(2099.99, $this->repo->openingBalance($sid, '2098-12-19'));
    }

    public function testMultipleRestartsInsideRangeDoNotChangeTaxableRowsOrVirtualPayments(): void
    {
        $sid = $this->supplierId;
        $cash = 'cash:' . $this->registerId;
        $a = $this->statement($sid, $this->accountA);
        $b = $this->statement($sid, $this->accountA);
        $keys = $this->bankKeys();
        self::assertSame($keys[$a], $keys[$b]);
        $this->invoicePayment($sid, $this->saleInvoice($sid), 50.0, 'manual', date: '2099-01-01');
        $this->bankTx($a, -10.0, ['posted_at' => '2099-01-02']);
        $this->cashDoc('in', 'sale', 121.0, vat: ['base' => 100, 'vat' => 21], date: '2099-01-03');
        $this->bankTx($b, -25.05, ['posted_at' => '2099-01-04']);
        $this->cashDoc('in', 'sale', 1.11, date: '2099-01-05');
        $before = $this->fullYear($sid);

        $this->opening($cash, '2099-01-03', 500.0);
        $this->opening($keys[$a], '2099-01-04', 100.01);
        $this->opening($cash, '2099-01-05', 0.0);
        $this->opening($keys[$a], '2099-12-31', -0.01);
        $data = $this->fullYear($sid);
        self::assertSame($before['totals'], $data['totals']);
        self::assertSame($before['warnings'], $data['warnings']);
        self::assertSame($before['checks'], $data['checks']);
        self::assertSame([50.0, 40.0, 661.0, 745.96, 126.07], array_column($data['rows'], 'running_balance'));
        self::assertSame([0.0, -10.0, 621.0, 74.96], array_column($data['balance_changes'], 'previous_czk'));
        self::assertSame([500.0, 110.01, -621.0, -74.97], array_column($data['balance_changes'], 'difference_czk'));
        self::assertSame(-85.96, $data['balance_adjustment']);
        self::assertSame(51.1, $data['closing_balance']);
        $balances = array_column($data['balances'], null, 'instrument');
        self::assertSame(50.0, $balances['virtual']['closing']);
        self::assertSame(0.0, $balances['virtual']['balance_adjustment']);
        self::assertSame(-35.05, $balances['bank']['movement']);
        self::assertSame(-0.01, $balances['bank']['closing']);
        self::assertSame(1.11, $balances['cash']['closing']);
        self::assertEqualsWithDelta($data['closing_balance'], array_sum(array_column($balances, 'closing')), 0.0001);
        self::assertSame($data['closing_balance'], $this->repo->openingBalance($sid, '2100-01-01'));
        self::assertSame(74.96, $this->repo->accountBalancesBefore($sid, '2099-12-31')[$keys[$a]]);
        $sub = $this->service->build($sid, '2099-01-04', '2099-01-05');
        self::assertSame(771.01, $sub['opening_balance']);
        self::assertSame([745.96, 126.07], array_column($sub['rows'], 'running_balance'));
        self::assertSame([$cash], array_column($sub['balance_changes'], 'account_key'));
    }

    public function testCurrencyBucketsWithSameAccountAreIndependentAndOnlySupersededRatesAreSkipped(): void
    {
        $sid = $this->supplierId;
        $czk = $this->statement($sid, $this->accountA);
        $xts = $this->statement($sid, $this->accountA);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE bank_statements SET currency = 'XTS' WHERE id = ?")->execute([$xts]);
        $this->bankTx($czk, 321.98, ['posted_at' => '2099-05-01']);
        $tx = $this->bankTx($xts, 1000.0, ['posted_at' => '2099-05-01']);
        $payment = $this->invoicePayment($sid, $this->saleInvoice($sid), 1000.0, 'bank', $tx, '2099-05-01');
        $pdo->prepare("UPDATE invoice_payments SET currency = 'XTS' WHERE id = ?")->execute([$payment]);
        $this->bankTx($xts, 2.0, ['posted_at' => '2099-06-01']);
        $pdo->prepare("UPDATE bank_transactions SET currency = 'XTS' WHERE statement_id = ?")->execute([$xts]);
        $pdo->exec("INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES ('2099-06-01', 'XTS', 25.00)");
        $keys = $this->bankKeys();
        self::assertNotSame($keys[$czk], $keys[$xts]);
        $this->opening($keys[$xts], '2099-06-01', 245.67, currency: 'XTS', amount: 10.0);
        $journal = $this->service->build($sid, '2099-06-01', '2099-06-30');
        self::assertSame(567.65, $journal['opening_balance']);
        self::assertSame(617.65, $journal['closing_balance']);
        self::assertNotContains('fx_rate_approximate', array_column($journal['warnings'], 'type'));
        $year = $this->fullYear($sid);
        self::assertContains('fx_rate_approximate', array_column($year['warnings'], 'type'));
        self::assertSame(617.65, $year['closing_balance']);
        self::assertSame(25000.0, $year['balance_changes'][0]['previous_czk']);
        self::assertSame(295.67, $this->repo->accountBalancesBefore($sid, '2099-06-02')[$keys[$xts]]);
    }

    public function testZeroNetChangesAreStillReportedOnAnEmptyDayWithNoPreviousBalances(): void
    {
        $sid = $this->supplierId;
        $statement = $this->statement($sid, $this->accountA);
        $this->opening('cash:' . $this->registerId, '2099-02-01', 100.25);
        $this->opening($this->bankKeys()[$statement], '2099-02-01', -100.25);
        $range = $this->service->build($sid, '2099-01-31', '2099-02-01');
        self::assertSame([], $range['rows']);
        self::assertSame(0.0, $range['opening_balance']);
        self::assertSame(0.0, $range['closing_balance']);
        self::assertSame(0.0, $range['balance_adjustment']);
        self::assertSame([100.25, -100.25], array_column($range['balances'], 'balance_adjustment'));
        self::assertSame([0.0, 0.0], array_column($range['balances'], 'movement'));
        self::assertCount(2, $range['balance_changes']);
        $day = $this->service->build($sid, '2099-02-01', '2099-02-01');
        self::assertSame([], $day['balance_changes']);
        self::assertSame([100.25, -100.25], array_column($day['balances'], 'opening'));
    }

    public function testEmptyJournalStillShowsOpeningAndLastDayChangeInBothExports(): void
    {
        $sid = $this->supplierId;
        $key = 'cash:' . $this->registerId;
        $this->opening($key, '2099-01-01', 100.01);
        $this->opening($key, '2099-12-31', 12.34, label: '=1+2');
        $data = $this->fullYear($sid);
        self::assertSame([], $data['rows']);
        self::assertSame(100.01, $data['opening_balance']);
        self::assertSame(12.34, $data['closing_balance']);
        self::assertSame(-87.67, $data['balances'][0]['balance_adjustment']);
        self::assertSame(0.0, $data['totals']['net']);

        $renderer = new TaxEvidenceCashJournalPdfRenderer();
        $html = (new \ReflectionMethod($renderer, 'renderTemplate'))->invoke($renderer, 'cash_journal.twig', $data);
        foreach (['Počáteční zůstatek', 'Konečný zůstatek', '100,01', '12,34', '-87,67', '=1+2'] as $value) {
            self::assertStringContainsString($value, $html);
        }
        self::assertStringStartsWith('%PDF-', $renderer->render($data));
        $xlsx = (new ReportXlsxExporter())->cashJournal($data);
        $path = tempnam(sys_get_temp_dir(), 'cj-opening-');
        try {
            file_put_contents($path, $xlsx['bytes']);
            $sheet = IOFactory::load($path)->getActiveSheet();
            $last = $sheet->getHighestDataRow();
            self::assertSame(DataType::TYPE_STRING, $sheet->getCell('B' . $last)->getDataType());
            self::assertSame('=1+2', $sheet->getCell('B' . $last)->getValue());
            self::assertSame([100.01, 12.34, -87.67], $sheet->rangeToArray("D{$last}:F{$last}", formatData: false)[0]);
        } finally {
            unlink($path);
        }
    }
}
