<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockReportAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\StockVatEvidenceCheck;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Vat\VatClearingService;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class StockVatEvidenceCheckTest extends StockTestCase
{
    private const XML = '<Pisemnost><DPHDP3><Veta4 odp_sum_kr="100"/></DPHDP3></Pisemnost>';

    private function company(): int
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled=1, stock_method='A', stock_a_tax=1 WHERE id=?")->execute([$supplier]);
        $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id,starts_on,method) VALUES (?,'2098-01-01','A')")->execute([$supplier]);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
        return $supplier;
    }

    private function file(int $supplier, int $month, string $xml = self::XML, string $variant = 'B', ?int $reference = null, bool $quarter = false): int
    {
        $repo = $this->container->get(TaxSubmissionRepository::class);
        $id = $repo->archive($supplier, 'dphdp3', 2099, $quarter ? null : $month, $quarter ? $month : null,
            $xml, ['reference_submission_id' => $reference], 'passed', [], $this->userId, $variant);
        $repo->markSubmitted($id, $supplier, '2100-01-01 10:00:00', 'EPO-' . $id, $this->userId);
        return $id;
    }

    private function estimate(int $supplier, int $doc, string $date, string $proof, bool $cancelled = false): void
    {
        $this->db->pdo()->prepare("INSERT INTO stock_tax_assessments
            (supplier_id,stock_document_id,accounting_revision,expense_on,purpose,book_cost,nondeductible,
            income_treatment,request_hash,vat_treatment,vat_on,vat_amount,proof,document_snapshot,approved_by,cancelled_at)
            VALUES (?,?,1,?,'shortage',100,100,'nondeductible',?,'section77',?,21,?,'{}',?,?)")
            ->execute([$supplier, $doc, $date, hash('sha256', (string) $doc), $date, $proof, $this->userId, $cancelled ? '2099-12-31' : null]);
    }

    public function testOnlyActiveEstimatesInPeriodAreListedWithoutChangingThem(): void
    {
        $supplier = $this->company();
        $legacy = '{"estimated_vat":{"approved_amount":"21.00"}}';
        $this->estimate($supplier, 11, '2099-01-01', $legacy);
        $this->estimate($supplier, 12, '2099-12-31', '{"estimated_vat":{"section76":{"deduction_before_section76":null}}}');
        $this->estimate($supplier, 13, '2099-05-01', '{"estimated_vat":{"section76":{"deduction_before_section76":"35.00"}}}');
        $this->estimate($supplier, 14, '2099-01-01', '{}');
        $this->estimate($supplier, 15, '2098-12-31', $legacy);
        $this->estimate($supplier, 16, '2099-12-31', $legacy, true);
        $this->estimate($this->company(), 17, '2099-05-01', $legacy);
        $read = $this->db->pdo()->prepare('SELECT * FROM stock_tax_assessments WHERE supplier_id=? ORDER BY id');
        $read->execute([$supplier]);
        $before = $read->fetchAll();
        $check = $this->container->get(StockVatEvidenceCheck::class);
        $report = $check->inspect($supplier, '2099-01-01', '2099-12-31', true, 0);
        self::assertSame([11, 12], array_column($report['estimates'], 'document_id'));
        self::assertFalse($report['has_more']);
        self::assertSame([], $report['filings']);
        $read->execute([$supplier]);
        self::assertSame($before, $read->fetchAll());
    }

    public function testBrokenXmlAndReferencesUseOnlyEffectiveFiledChainOfSameCompanyAndPeriod(): void
    {
        $supplier = $this->company();
        $jan = $this->file($supplier, 1);
        $first = $this->file($supplier, 1, self::XML, 'D', $jan);
        $this->file($supplier, 1, self::XML, 'D', $first);
        $this->file($supplier, 2, '<invalid/>');
        $this->file($supplier, 2, self::XML, 'O');
        $bad = $this->file($supplier, 3, '');
        $wrong = $this->file($supplier, 4, self::XML, 'D', $jan);
        $this->file($supplier, 5);
        $missing = $this->file($supplier, 5, self::XML, 'D');
        $q = $this->file($supplier, 3, '<Pisemnost><DPHDP3/></Pisemnost>', quarter: true);
        $this->file($this->company(), 3, 'broken');
        $check = $this->container->get(StockVatEvidenceCheck::class);
        $report = $check->inspect($supplier, '2099-01-01', '2099-12-31', true, 0);
        self::assertSame([$bad => 'xml', $wrong => 'reference', $missing => 'reference', $q => 'xml'],
            array_column($report['filings'], 'problem', 'submission_id'));
        self::assertNull($check->inspect($supplier, '2099-01-01', '2099-12-31', false, 0)['filings']);
        self::assertSame([], $check->inspect($supplier, '2099-06-01', '2099-08-31', true, 0)['filings']);
    }

    public function testClearingAndClosingRetainMonthlyFilingsAfterQuarterlySwitch(): void
    {
        $supplier = $this->company();
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, '2099-01-01');
        $post = $this->container->get(PostingService::class);
        foreach (['2099-01-10' => 210, '2099-02-20' => 420] as $date => $amount) {
            $post->postDocument($supplier, 'manual', null, [
                ['account_code' => '311', 'side' => 'debit', 'amount' => $amount],
                ['account_code' => '343.200', 'side' => 'credit', 'amount' => $amount],
            ], ['entry_date' => $date, 'description' => 'DPH na výstupu', 'posted_by' => $this->userId]);
        }
        $this->file($supplier, 1);
        $this->file($supplier, 2);
        $this->db->pdo()->prepare("UPDATE supplier SET vat_period='quarterly' WHERE id=?")->execute([$supplier]);
        $vat = $this->container->get(VatClearingService::class);
        $jan = $vat->status($supplier, 2099, 1);
        self::assertSame('monthly', $jan['period_type']);
        self::assertEquals(210, $jan['output_vat']);
        self::assertSame('quarterly', $vat->vatPeriodFor($supplier, '2100-01-01'));
        $findings = static fn () => $vat->staleForRange($supplier, '2099-01-01', '2099-03-31', new \DateTimeImmutable('2100-01-01'));
        self::assertSame(['2099-01-31', '2099-02-28'], array_column($findings(), 'doc_date'));
        $vat->postForPeriod($supplier, 2099, 1, ['user_id' => $this->userId]);
        self::assertSame(['2099-02-28'], array_column($findings(), 'doc_date'));
        $vat->postForPeriod($supplier, 2099, 2, ['user_id' => $this->userId]);
        self::assertSame([], $findings());
        $this->db->pdo()->prepare("UPDATE stock_accounting_methods SET method='B' WHERE supplier_id=?")->execute([$supplier]);
        self::assertSame('quarterly', $vat->vatPeriodFor($supplier, '2099-01-01'));
    }

    public function testEstimatesArePagedWithStableDateAndIdOrder(): void
    {
        $supplier = $this->company();
        foreach (range(1, 51) as $doc) {
            $this->estimate($supplier, $doc, '2099-05-01', '{"estimated_vat":{"approved_amount":"21.00"}}');
        }
        $check = $this->container->get(StockVatEvidenceCheck::class);
        $first = $check->inspect($supplier, '2099-01-01', '2099-12-31', true, 0);
        $last = $check->inspect($supplier, '2099-01-01', '2099-12-31', true, 50);
        self::assertTrue($first['has_more']);
        self::assertSame(range(1, 50), array_column($first['estimates'], 'document_id'));
        self::assertFalse($last['has_more']);
        self::assertSame([51], array_column($last['estimates'], 'document_id'));
    }

    public function testInternalReportIsOptInAndRespectsDatedSettings(): void
    {
        $supplier = $this->company();
        $this->file($supplier, 4, '');
        $action = $this->container->get(StockReportAction::class);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/stock/reports/accounting')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withQueryParams(['date' => '2099-12-31', 'vat_history' => '1']);
        $read = static fn () => json_decode((string) $action->accounting($request, new Response())->getBody(), true);
        self::assertCount(1, $read()['filings']);
        $staff = $request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Sklad', 'staff', true, ['stock' => 1, 'accounting' => 1]));
        $restricted = $action->accounting($staff, new Response());
        self::assertSame(200, $restricted->getStatusCode());
        self::assertNull(json_decode((string) $restricted->getBody(), true)['filings']);
        $invalid = $request->withQueryParams($request->getQueryParams() + ['offset' => '-1']);
        self::assertSame(422, $action->accounting($invalid, new Response())->getStatusCode());
        $this->db->pdo()->prepare("INSERT INTO stock_accounting_tax_settings (supplier_id,starts_on,enabled) VALUES (?,'2099-01-01',0)")->execute([$supplier]);
        self::assertFalse($read()['enabled']);
        $this->db->pdo()->prepare('DELETE FROM stock_accounting_tax_settings WHERE supplier_id=?')->execute([$supplier]);
        $this->db->pdo()->prepare("UPDATE supplier SET stock_a_tax=0 WHERE id=?")->execute([$supplier]);
        self::assertFalse($read()['enabled']);
        $this->db->pdo()->prepare("UPDATE stock_accounting_methods SET method='B' WHERE supplier_id=?")->execute([$supplier]);
        self::assertSame('B', $read()['method']);
    }
}
