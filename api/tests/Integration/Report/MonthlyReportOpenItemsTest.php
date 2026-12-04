<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Report;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Pdf\MonthlyReportPdfRenderer;
use MyInvoice\Service\Report\MonthlyReportService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class MonthlyReportOpenItemsTest extends TestCase
{
    private PDO $pdo;
    private int $supplier;
    private PostingService $posting;
    private MonthlyReportService $report;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->pdo = $container->get(Connection::class)->pdo();
        $this->posting = $container->get(PostingService::class);
        $this->report = $container->get(MonthlyReportService::class);
        $this->pdo->beginTransaction();
        $this->pdo->exec("INSERT INTO supplier (company_name, street, city, zip, email, country_id,
                            default_currency_id, default_vat_rate_id, accounting_mode)
            SELECT 'Přehled salda test', 'Testovací 1', 'Praha', '11000', 'monthly-open@example.test',
                   (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                   (SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1),
                   (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 'double_entry'");
        $this->supplier = (int) $this->pdo->lastInsertId();
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplier);
        $container->get(AccountingPeriodRepository::class)->create($this->supplier, 2025, '2025-01-01', '2025-12-31');
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testFullListsMatchHistoricalSaldoIncludingItemsBeforeDueDate(): void
    {
        foreach (['receivable' => ['311', '315', '314'], 'payable' => ['321', '325', '324']] as $side => [$primary, $other, $advance]) {
            for ($day = 1; $day <= 12; $day++) {
                $this->post($side, $primary, $side . '-' . $day, sprintf('2025-09-%02d', $day));
            }
            $this->post($side, $other, $side . '-before-due', '2025-11-30');
            $this->post($side, $advance, $side . '-advance', '2025-12-01');
            $this->post($side, $other, $side . '-partial', '2025-10-10', settled: 2.50);
            $this->post($side, $other, $side . '-paid', '2025-10-10', settled: 100.00);
            $this->post($side, $other, $side . '-future', '2025-12-02', date: '2025-11-01');
        }

        $data = $this->report->build($this->supplier, 2025, 10);
        self::assertSame('2025-10-31', $data['period']['as_of']);
        foreach (['receivable' => 'receivables', 'payable' => 'payables'] as $side => $key) {
            $rows = $data[$key . '_open'];
            $byNumber = array_column($rows, null, 'doc_no');
            self::assertCount(15, $rows);
            self::assertCount(10, $data[$key . '_overdue']);
            self::assertSame($side . '-1', $rows[0]['doc_no']);
            self::assertSame(0, $byNumber[$side . '-before-due']['days_overdue']);
            self::assertSame('2025-11-30', $byNumber[$side . '-before-due']['due_date']);
            self::assertSame($side === 'receivable' ? '315' : '325', $byNumber[$side . '-partial']['account_code']);
            self::assertSame($side === 'receivable' ? '314' : '324', $byNumber[$side . '-advance']['account_code']);
            self::assertEqualsWithDelta(97.50, $byNumber[$side . '-partial']['remaining_czk'], 0.001);
            self::assertArrayNotHasKey($side . '-paid', $byNumber);
            self::assertArrayNotHasKey($side . '-future', $byNumber);
        }

        $pdf = new MonthlyReportPdfRenderer();
        $twig = (new \ReflectionMethod(MonthlyReportPdfRenderer::class, 'twig'))->invoke($pdf);
        foreach (['monthly-report.twig', 'monthly-report-504.twig'] as $template) {
            $html = $twig->render($template, $data);
            self::assertStringContainsString('receivable-12', $html);
            self::assertStringContainsString('payable-before-due', $html);
            self::assertStringContainsString('payable-advance', $html);
            self::assertStringNotContainsString('receivable-paid', $html);
            self::assertStringNotContainsString('payable-future', $html);
        }
        self::assertStringStartsWith('%PDF', $pdf->render($data));
    }

    private function post(string $side, string $account, string $number, string $due, float $settled = 0.0, string $date = '2025-09-01'): void
    {
        $debit = $side === 'receivable';
        $counter = $debit ? '648' : '548';
        $this->pdo->prepare("INSERT INTO other_items (supplier_id, side, title, partner_name, issued_on, accounting_on,
                due_on, currency, amount, amount_czk, settled_outside_amount, account_code, counter_account_code,
                status, document_no, posted_at)
            VALUES (?, ?, 'Testovací doklad', 'Testovací partner', ?, ?, ?, 'CZK', 100, 100, ?, ?, ?, 'posted', ?, NOW())")
            ->execute([$this->supplier, $side, $date, $date, $due, $settled, $account, $counter, $number]);
        $this->posting->postDocument($this->supplier, 'other_item', (int) $this->pdo->lastInsertId(), [
            ['account_code' => $account, 'side' => $debit ? 'debit' : 'credit', 'amount' => 100.0],
            ['account_code' => $counter, 'side' => $debit ? 'credit' : 'debit', 'amount' => 100.0],
        ], ['entry_date' => $date, 'posted' => true]);
    }
}
