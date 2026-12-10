<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Setup;

use MyInvoice\Action\Accounting\AccountingSetupAssistantAction;
use MyInvoice\Repository\AccountingSetupRepository;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Setup\AccountingSetupAnalysisService;
use MyInvoice\Service\Accounting\Setup\AccountingSetupApprovalService;
use MyInvoice\Service\Crm\CrmAggregationService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Rozhodování o návrzích asistenta: schválení po částech s chybou u konkrétního
 * návrhu, odmítnutí, které vydrží do dalšího běhu, a souhrn před schválením.
 * Data jsou syntetická.
 */
#[Group('integration')]
final class SetupProposalDecisionsTest extends BankPostingTestCase
{
    private AccountingSetupRepository $setup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setup = $this->container->get(AccountingSetupRepository::class);
    }

    public function testInvalidProposalIsSkippedAndTheRestIsApproved(): void
    {
        $runId = $this->completedRun($this->supplierId);
        $valid = $this->expenseProposal($this->supplierId, $runId, 'platny', '501.900');
        $invalid = $this->expenseProposal($this->supplierId, $runId, 'synteticky', '501');

        $response = $this->callAction(
            $this->container->get(AccountingSetupAssistantAction::class),
            'approve', 'POST', 'accountant', ['proposal_ids' => [$valid, $invalid]], ['id' => (string) $runId],
        );

        self::assertSame(201, $response['status'], json_encode($response['body'], JSON_UNESCAPED_UNICODE) ?: '');
        self::assertCount(1, $response['body']['errors']);
        self::assertSame($invalid, $response['body']['errors'][0]['proposal_id']);
        self::assertSame('target_account_not_analytic', $response['body']['errors'][0]['code']);
        self::assertSame(1, $response['body']['bundle']['expense_rules_created']);
        self::assertSame('approved', $this->setup->findProposal($this->supplierId, $runId, $valid)['decision']);
        self::assertSame('pending', $this->setup->findProposal($this->supplierId, $runId, $invalid)['decision']);
    }

    public function testAllInvalidSelectionReturnsEveryReason(): void
    {
        $runId = $this->completedRun($this->supplierId);
        $first = $this->expenseProposal($this->supplierId, $runId, 'prvni', '501');
        $second = $this->expenseProposal($this->supplierId, $runId, 'druhy', '999.999');

        $response = $this->callAction(
            $this->container->get(AccountingSetupAssistantAction::class),
            'approve', 'POST', 'accountant', ['proposal_ids' => [$first, $second]], ['id' => (string) $runId],
        );

        self::assertSame(422, $response['status']);
        self::assertSame('target_account_not_analytic', $response['body']['error']['code']);
        self::assertSame([$first, $second], array_column($response['body']['error']['errors'], 'proposal_id'));
    }

    public function testSameRunCanBeApprovedInSeveralSteps(): void
    {
        $runId = $this->completedRun($this->supplierId);
        $first = $this->expenseProposal($this->supplierId, $runId, 'prvni krok', '501.900');
        $second = $this->expenseProposal($this->supplierId, $runId, 'druhy krok', '501.900');
        $approval = $this->container->get(AccountingSetupApprovalService::class);

        $approval->approve($this->supplierId, $runId, [$first], $this->userId);
        $approval->approve($this->supplierId, $runId, [$second], $this->userId);

        $run = $this->setup->findRun($this->supplierId, $runId);
        self::assertSame(2, $run['bundle_count']);
        self::assertSame('approved', $this->setup->findProposal($this->supplierId, $runId, $second)['decision']);
    }

    public function testPreviewSummarisesRulesDocumentsAndPostingChanges(): void
    {
        $runId = $this->completedRun($this->supplierId);
        $expense = $this->expenseProposal($this->supplierId, $runId, 'souhrn', '501.900', 7);
        $this->setup->addProposal($runId, $this->supplierId, 'posting_rule', hash('sha256', 'preview-posting'), 'Předkontace služeb', 0.95, 4, 4000, [
            'rule_key' => 'invoice.services.received',
            'description' => 'Přijaté služby',
            'debit_account_code' => '518.990',
            'credit_account_code' => '321',
        ], ['current_debit' => '518', 'current_credit' => '321']);
        $posting = (int) array_values(array_filter(
            $this->setup->proposals($this->supplierId, $runId),
            static fn (array $p): bool => $p['proposal_type'] === 'posting_rule',
        ))[0]['id'];

        $preview = $this->container->get(AccountingSetupApprovalService::class)
            ->preview($this->supplierId, $runId, [$expense, $posting]);

        self::assertSame(2, $preview['selected']);
        self::assertSame(1, $preview['counts']['expense_rule']);
        self::assertSame(11, $preview['documents']);
        self::assertSame([['518', '321', '518.990', '321']], array_map(
            static fn (array $c): array => [$c['current_debit'], $c['current_credit'], $c['debit'], $c['credit']],
            $preview['posting_changes'],
        ));
        self::assertSame([], $preview['errors']);
        self::assertSame('pending', $this->setup->findProposal($this->supplierId, $runId, $expense)['decision'], 'Souhrn nic nezapisuje.');
    }

    public function testRejectedProposalIsNotOfferedAgainInNextRun(): void
    {
        $supplierId = $this->cloneSupplier('double_entry');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplierId);
        $this->periods->create($supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $this->analyticAccount($supplierId, '501.200', 'Kancelářské potřeby');
        $vendorId = $this->vendorFor($supplierId, 'Syntetický dodavatel papíru');
        foreach (range(1, 5) as $index) {
            $this->postedPurchase($supplierId, $vendorId, "SYN-PAPER-{$index}", 'Kancelářský papír A4', '501.200');
        }

        $first = $this->analyse($supplierId);
        $proposal = $this->historyRule($supplierId, $first);
        self::assertNotNull($proposal, 'Z pěti shodně zaúčtovaných dokladů vznikne pravidlo z historie.');
        self::assertTrue($proposal['is_safe']);

        self::assertSame(1, $this->setup->reject($supplierId, $first, [(int) $proposal['id']], $this->userId));
        self::assertSame('rejected', $this->setup->findProposal($supplierId, $first, (int) $proposal['id'])['decision']);

        $second = $this->analyse($supplierId);
        self::assertNull($this->historyRule($supplierId, $second));
        self::assertSame(1, $this->setup->findRun($supplierId, $second)['summary_json']['rejected_skipped']);
    }

    public function testVendorPostedOnKindDefaultAccountGetsNoRule(): void
    {
        $supplierId = $this->cloneSupplier('double_entry');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplierId);
        $this->periods->create($supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        // 501.900 je výchozí účet předkontace materiálu: doklady dodavatele se tam zaúčtují
        // automaticky i bez pravidla, takže návrh by nic nezměnil.
        $vendorId = $this->vendorFor($supplierId, 'Syntetický dodavatel materiálu');
        foreach (range(1, 5) as $index) {
            $this->postedPurchase($supplierId, $vendorId, "SYN-DEFAULT-{$index}", 'Spotřební materiál', '501.900');
        }

        $runId = $this->analyse($supplierId);
        self::assertNull($this->historyRule($supplierId, $runId), 'Pravidlo na výchozí účet druhu se nenabízí.');
        $history = $this->setup->findRun($supplierId, $runId)['summary_json']['history'];
        self::assertSame(1, $history['default_posting']);
        self::assertSame(1, $history['already_covered']);
    }

    public function testDashboardOffersSafeUndecidedProposalsUntilDecided(): void
    {
        $crm = $this->container->get(CrmAggregationService::class);
        $runId = $this->completedRun($this->supplierId);
        $this->expenseProposal($this->supplierId, $runId, 'nejiste', '501.900');
        self::assertNull($crm->accountingSetupProposalsItem($this->supplierId), 'Nejistý návrh dashboard nenabízí.');

        $this->setup->addProposal($runId, $this->supplierId, 'expense_rule', hash('sha256', 'bezpecne'), 'Pravidlo bezpečné', 0.99, 8, 8000, [
            'name' => 'Pravidlo bezpečné', 'description_contains' => 'bezpecne', 'expense_kind' => 'service',
            'target_account_code' => '501.900', 'learned_from' => 'history',
        ], ['source' => 'history'], true);
        $safe = (int) array_values(array_filter(
            $this->setup->proposals($this->supplierId, $runId),
            static fn (array $p): bool => $p['title'] === 'Pravidlo bezpečné',
        ))[0]['id'];

        $item = $crm->accountingSetupProposalsItem($this->supplierId);
        self::assertNotNull($item);
        self::assertSame('accounting_setup_proposals', $item['type']);
        self::assertSame('/accounting/setup-assistant', $item['link']);
        self::assertStringContainsString('1 pravidlo', $item['title']);
        self::assertContains($item['type'], CrmAggregationService::DISMISSIBLE_ITEM_TYPES);

        $this->setup->reject($this->supplierId, $runId, [$safe], $this->userId);
        self::assertNull($crm->accountingSetupProposalsItem($this->supplierId));
    }

    private function completedRun(int $supplierId): int
    {
        $jobId = $this->container->get(ImportJobRepository::class)->create($supplierId, 'accounting_setup_analysis', [], $this->userId);
        $runId = $this->setup->createRun($supplierId, $jobId, [], 1, $this->userId);
        $this->setup->completeRun($runId, str_repeat('a', 64), str_repeat('b', 64), str_repeat('c', 64), []);
        return $runId;
    }

    private function expenseProposal(int $supplierId, int $runId, string $text, string $target, int $documents = 3): int
    {
        $this->setup->addProposal($runId, $supplierId, 'expense_rule', hash('sha256', $text), 'Pravidlo ' . $text, 0.9, $documents, 1000, [
            'name' => 'Pravidlo ' . $text,
            'description_contains' => $text,
            'expense_kind' => 'service',
            'target_account_code' => $target,
        ], []);
        foreach ($this->setup->proposals($supplierId, $runId) as $proposal) {
            if ($proposal['title'] === 'Pravidlo ' . $text) {
                return (int) $proposal['id'];
            }
        }
        self::fail('Návrh se nezaložil.');
    }

    private function analyse(int $supplierId): int
    {
        $jobId = $this->container->get(ImportJobRepository::class)->create($supplierId, 'accounting_setup_analysis', [
            'date_from' => self::YEAR . '-01-01',
            'date_to' => self::YEAR . '-12-31',
            'use_ai' => false,
        ], $this->userId);
        $this->container->get(AccountingSetupAnalysisService::class)->run($jobId);
        $run = $this->setup->runByJob($jobId);
        self::assertNotNull($run);
        return (int) $run['id'];
    }

    /** @return array<string,mixed>|null */
    private function historyRule(int $supplierId, int $runId): ?array
    {
        foreach ($this->setup->proposals($supplierId, $runId, 'expense_rule') as $proposal) {
            if (($proposal['proposal_json']['learned_from'] ?? null) === 'history') {
                return $proposal;
            }
        }
        return null;
    }

    private function vendorFor(int $supplierId, string $name): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Test 1", "Praha", "11000", ?, "synthetic-vendor@example.test", "cs", ?, 0, 1)'
        )->execute([$supplierId, $name, $this->czId, $this->currencyId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function postedPurchase(int $supplierId, int $vendorId, string $number, string $description, string $account): void
    {
        $issue = self::YEAR . '-03-15';
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, vat_deduction,
                 issue_date, tax_date, due_date, received_at, currency_id, reverse_charge, is_fixed_asset,
                 total_without_vat, total_vat, total_with_vat, status, created_by)
             VALUES (?, ?, ?, "{}", "invoice", "full", ?, ?, ?, ?, ?, 0, 0, 1000, 0, 1000, "received", ?)'
        )->execute([$supplierId, $vendorId, $number, $issue, $issue, $issue, $issue, $this->currencyId, $this->userId]);
        $invoiceId = (int) $this->db->pdo()->lastInsertId();
        $vatRateId = (int) $this->db->pdo()->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                 vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index,
                 vat_classification_code, is_fixed_asset, expense_kind, expense_account_code)
             VALUES (?, ?, 1, "ks", 1000, ?, 0, 1000, 0, 1000, 0, "40", 0, "material", ?)'
        )->execute([$invoiceId, $description, $vatRateId, $account]);
        $this->posting->postDocument($supplierId, 'purchase_invoice', $invoiceId,
            $this->posting->buildFromPurchaseInvoice($supplierId, $invoiceId), [
                'entry_date' => $issue, 'posted' => true,
                'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
            ]);
    }
}
