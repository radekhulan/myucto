<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\PurchaseInvoice;

use DI\Container;
use MyInvoice\Action\PurchaseInvoice\CreatePurchaseInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\DocumentRequestRepository;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Repository\PurchaseInvoiceApprovalRepository;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalDiscussion;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalHandoff;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalRecurringReview;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowAlerts;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflow;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseInvoiceApprovalService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class PurchaseApprovalWorkflowTest extends TestCase
{
    private Container $container;
    private Connection $db;
    private PurchaseApprovalWorkflow $workflow;
    private PurchaseInvoiceApprovalRepository $approvals;
    private int $supplier;
    private int $administrator;
    private int $invoice;
    /** @var array<string,int> */
    private array $users = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            self::markTestSkipped('Vyžaduje testovací databázi.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->workflow = $this->container->get(PurchaseApprovalWorkflow::class);
        $this->approvals = $this->container->get(PurchaseInvoiceApprovalRepository::class);
        $pdo = $this->db->pdo();
        $fixture = $pdo->query('SELECT id, default_currency_id, default_vat_rate_id, country_id FROM supplier ORDER BY id LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($fixture, 'Spusťte ci-seed.php pro testovací databázi.');
        $this->supplier = (int) $fixture['id'];
        $this->administrator = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();

        $pdo->beginTransaction();
        $this->createUsers();
        $this->createInvoice($fixture);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testParallelQuorumsIssueTheDocumentStepExactlyOnceAndRejectRotatedToken(): void
    {
        $first = $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator);
        self::assertSame('pending', $first['state']);
        self::assertCount(3, $first['notifications']);
        self::assertSame([], $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator)['notifications']);
        self::assertSame(0, $this->approvals->pendingCountForApprover($this->supplier, $this->users['director']));

        $one = $this->rowFor('it_one');
        $two = $this->rowFor('it_two');
        $original = array_column($first['notifications'], 'token', 'id')[$one];
        [, $hash, $expires] = PurchaseInvoiceApprovalService::newToken();
        self::assertTrue($this->approvals->rotateToken($this->supplier, $one, $hash, $expires, true));

        try {
            $this->workflow->decideLocked($this->supplier, $this->invoice, $one, 'approve', null, 'email', null, hash('sha256', $original));
            self::fail('Předchozí token po obnově nesmí rozhodnout.');
        } catch (PurchaseApprovalException $e) {
            self::assertSame('not_found', $e->errorCode);
        }

        $it = $this->workflow->decideLocked($this->supplier, $this->invoice, $one, 'approve', null, 'email', null, $hash);
        self::assertSame('pending', $it['state']);
        self::assertSame([], $it['notifications']);
        self::assertSame('cancelled', $this->approvals->find($this->supplier, $two)['status']);

        $office = $this->approve('office');
        self::assertSame('pending', $office['state']);
        self::assertCount(1, $office['notifications']);
        self::assertSame($office['notifications'][0]['id'], $this->rowFor('director'));
        self::assertSame('approved', $this->approve('director')['state']);
        self::assertSame('approved', $this->currentRun()['status']);
        self::assertSame(0, $this->approvals->pendingCount($this->supplier, $this->invoice));
    }

    public function testWorkQueueFindsBlockedCaseWithoutAnyRequestAndFiltersActualDimensions(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO purchase_approval_workflow_runs
                (supplier_id, purchase_invoice_id, round, settings_revision, document_fingerprint, status, issues, requested_by)
             VALUES (?, ?, 1, 1, REPEAT('a', 64), 'blocked',
                '[{\"key\":\"document\",\"code\":\"workflow_no_matching_rule\"}]', ?)",
        )->execute([$this->supplier, $this->invoice, $this->administrator]);
        $filters = ['state' => 'intervention', 'case_status' => 'blocked', 'search' => 'Dodavatel schvalování'];
        $find = fn (array $additional = []): array => $this->approvals->workQueue($this->supplier, $filters + $additional, 1, 50);
        $row = $find(['dimensions' => 'with'])['rows'][0];
        self::assertSame($this->invoice, (int) $row['id']);
        self::assertSame('blocked', $row['case_status']);
        self::assertSame([], $row['tasks']);
        self::assertSame(0, $find(['dimensions' => 'without'])['total']);
        $this->container->get(DimensionAssignmentRepository::class)->replaceDocumentDimensions(
            $this->supplier, 'purchase_invoice', $this->invoice, [], [],
        );
        self::assertSame(1, $find(['dimensions' => 'without', 'due' => 'later'])['total']);
        self::assertSame(0, $find(['due' => 'overdue'])['total']);
        $outOfPage = $this->approvals->workQueue($this->supplier, $filters, 2, 50);
        self::assertSame([], $outOfPage['rows']);
        self::assertSame(1, $outOfPage['total']);
        $otherSupplier = $this->approvals->workQueue($this->supplier + 1, $filters, 1, 50);
        self::assertNotContains($this->invoice, array_map('intval', array_column($otherSupplier['rows'], 'id')));
    }

    public function testWorkQueueShowsOneWaitingCaseWithAllApproversThenReturnedAndAccountant(): void
    {
        $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator);
        $filters = ['search' => 'Dodavatel schvalování'];
        $waiting = $this->approvals->workQueue($this->supplier, $filters + ['state' => 'waiting', 'insights' => '1'], 1, 50);
        self::assertSame(1, $waiting['total']);
        self::assertSame($this->invoice, (int) $waiting['rows'][0]['id']);
        self::assertCount(3, $waiting['rows'][0]['tasks']);
        self::assertCount(3, $waiting['insights']['owners']);
        self::assertSame(1, $waiting['insights']['vendors'][0]['documents']);
        self::assertSame(0, $this->approvals->workQueue(
            $this->supplier, $filters + ['state' => 'waiting', 'owner_user_id' => $this->users['director']], 1, 50,
        )['total']);

        $this->workflow->decideLocked(
            $this->supplier, $this->invoice, $this->rowFor('office'), 'return', 'Chybí objednávka', 'app', $this->users['office'],
        );
        $returned = $this->approvals->workQueue($this->supplier, $filters + ['state' => 'intervention'], 1, 50);
        self::assertSame('returned', $returned['rows'][0]['case_status']);
        self::assertSame('Chybí objednávka', $returned['rows'][0]['comment']);
        self::assertSame(0, $this->approvals->workQueue($this->supplier, $filters + ['state' => 'waiting'], 1, 50)['total']);

        $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator, restart: true);
        foreach (['it_one', 'office', 'director'] as $name) {
            $this->approve($name);
        }
        $accountant = $this->approvals->workQueue($this->supplier, $filters + ['state' => 'accountant'], 1, 50);
        self::assertSame($this->invoice, (int) $accountant['rows'][0]['id']);
        self::assertSame('accountant', $accountant['rows'][0]['case_status']);
    }

    public function testInternalQuestionOnlyVisibleToItsOwnerRecipientAndAccountingAndResolvesOnce(): void
    {
        $this->enableManaged();
        $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator);
        $discussion = $this->container->get(PurchaseApprovalDiscussion::class);
        $result = $discussion->change($this->supplier, $this->invoice, $this->administrator, true, [
            'action' => 'ask', 'assignee_id' => $this->users['office'], 'message' => 'Je dodávka kompletní?',
        ]);
        self::assertCount(1, $result['data']);
        self::assertFalse($result['data'][0]['can_answer']);
        $id = $result['data'][0]['id'];
        $another = $discussion->list($this->supplier, $this->invoice, $this->users['it_one'], false);
        self::assertSame([], $another['data']);

        $queue = $this->approvals->workQueue($this->supplier, ['state' => 'discussion', 'search' => 'Dodavatel schvalování'], 1, 50);
        self::assertSame(1, $queue['total']);
        self::assertSame('discussion', $queue['rows'][0]['case_status']);
        $answer = fn (int $user): array => $discussion->change($this->supplier, $this->invoice, $user, false, [
            'action' => 'answer', 'discussion_id' => $id, 'message' => 'Ano, dle objednávky.',
        ]);
        try {
            $answer($this->users['it_one']);
            self::fail('Jiný řešitel nesmí odpovědět.');
        } catch (PurchaseApprovalException $e) {
            self::assertSame('not_found', $e->errorCode);
        }
        self::assertSame('Ano, dle objednávky.', $answer($this->users['office'])['data'][0]['answer']);
        $closed = $discussion->change($this->supplier, $this->invoice, $this->administrator, true, [
            'action' => 'resolve', 'discussion_id' => $id,
        ]);
        self::assertNotNull($closed['data'][0]['resolved_at']);
        self::assertSame(0, $this->approvals->workQueue($this->supplier, ['state' => 'discussion', 'search' => 'Dodavatel schvalování'], 1, 50)['total']);
        try {
            $answer($this->users['office']);
            self::fail('Do uzavřeného dotazu nelze přidat odpověď.');
        } catch (PurchaseApprovalException $e) {
            self::assertSame('discussion_changed', $e->errorCode);
        }
    }

    public function testClientRequestLinkReusesPortalItemAndKeepsInternalTextPrivate(): void
    {
        $this->enableManaged();
        $requests = $this->container->get(DocumentRequestRepository::class);
        $requestId = $requests->create($this->supplier, [
            'description' => 'Nahrajte prosím dodací list', 'amount' => null, 'context_date' => null,
            'deadline' => null, 'bank_transaction_id' => null,
        ], $this->administrator);
        $discussion = $this->container->get(PurchaseApprovalDiscussion::class);
        $discussion->change($this->supplier, $this->invoice, $this->administrator, true, [
            'action' => 'ask', 'message' => 'Interní poznámka k ceně.',
        ]);
        $link = fn (int $id, bool $rights): array => $discussion->change(
            $this->supplier, $this->invoice, $this->administrator, true,
            ['action' => 'link_client_request', 'document_request_id' => $id],
            viewClientRequests: $rights, linkClientRequests: $rights,
        );
        foreach ([[$requestId, false], [PHP_INT_MAX, true]] as [$id, $rights]) {
            try {
                $link($id, $rights);
                self::fail('Vazba vyžaduje oprávnění a existující žádost této firmy.');
            } catch (PurchaseApprovalException $e) {
                self::assertSame('not_found', $e->errorCode);
            }
        }
        $link($requestId, true);
        $case = $link($requestId, true);
        self::assertSame([$requestId], array_column($case['client_requests'], 'id'));
        self::assertSame('Interní poznámka k ceně.', $case['data'][0]['question']);
        self::assertSame('Nahrajte prosím dodací list', $requests->find($requestId, $this->supplier)['description']);
        self::assertNull($requests->find($requestId, $this->supplier)['purchase_invoice_id']);
        self::assertSame([], $discussion->list($this->supplier, $this->invoice, $this->administrator, true)['client_requests']);
        $unlinked = $discussion->change($this->supplier, $this->invoice, $this->administrator, true, [
            'action' => 'unlink_client_request', 'document_request_id' => $requestId,
        ], viewClientRequests: true, linkClientRequests: true);
        self::assertSame([], $unlinked['client_requests']);
        self::assertNotNull($requests->find($requestId, $this->supplier));
    }

    public function testWorkflowAlertsExposeOnlyCountsForManagedCompanyAndEligibleAudience(): void
    {
        $this->enableManaged();
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET due_date = CURRENT_DATE - INTERVAL 1 DAY WHERE id = ?")
            ->execute([$this->invoice]);
        $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator);
        $this->container->get(PurchaseApprovalDiscussion::class)->change($this->supplier, $this->invoice, $this->administrator, true, [
            'action' => 'ask', 'assignee_id' => $this->users['office'], 'message' => 'Důvěrná interní informace.',
        ]);
        $alerts = $this->container->get(PurchaseApprovalWorkflowAlerts::class);
        $approver = ['approver' => true];
        $office = $alerts->forCompany($this->supplier, $this->users['office'], $approver);
        self::assertSame(['purchase_workflow_discussion', 'purchase_workflow_overdue'], array_column($office, 'type'));
        self::assertSame([1, 1], array_column($office, 'count'));
        self::assertStringNotContainsString('Důvěrná interní informace.', json_encode($office, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        self::assertSame([], $alerts->forCompany($this->supplier, $this->users['office'], []));
        self::assertSame([], $alerts->forCompany($this->supplier + 1, $this->users['office'], $approver));
        self::assertSame([], $alerts->forCompany($this->supplier, $this->users['director'], $approver));
        $repo = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        $config = $repo->get($this->supplier);
        $config['managed'] = false;
        self::assertTrue($repo->save($this->supplier, $config));
        self::assertSame([], $alerts->forCompany($this->supplier, $this->users['office'], $approver));
    }

    public function testHandoffCancelsOriginalAndGivesOnlyConfiguredDelegateTheOpenDecision(): void
    {
        $this->enableManaged();
        $start = $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator);
        $task = $this->rowFor('office');
        $previousToken = array_column($start['notifications'], 'token', 'id')[$task];
        $repo = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        $settings = $repo->get($this->supplier);
        $settings['delegations'][] = [
            'user_id' => $this->users['office'], 'delegate_user_id' => $this->users['deputy'],
            'from' => date('Y-m-d'), 'to' => date('Y-m-d'),
        ];
        self::assertTrue($repo->save($this->supplier, $settings));
        $handoff = $this->container->get(PurchaseApprovalHandoff::class)->transfer($this->supplier, $task, $this->administrator, 'Dovolená');
        self::assertSame($this->users['deputy'], $handoff['user_id']);
        self::assertSame('cancelled', $this->approvals->find($this->supplier, $task)['status']);
        self::assertNull($this->approvals->findByTokenHash(hash('sha256', $previousToken)));
        self::assertSame('pending', $this->approvals->find($this->supplier, $handoff['id'])['status']);
        $this->approve('deputy');
        $this->approve('it_one');
        self::assertSame('approved', $this->approve('director')['state']);
    }

    public function testRecurringReviewComparesMatchingVendorPeriodAndMasksAccountDetails(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE purchase_invoices SET payment_account_number = '1000000005', payment_bank_code = '0800' WHERE id = ?")
            ->execute([$this->invoice]);
        $insert = $pdo->prepare(
            "INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, issue_date, due_date, received_at, currency_id,
                 status, total_with_vat, payment_account_number, payment_bank_code, vendor_snapshot, created_by)
             SELECT supplier_id, vendor_id, vendor_invoice_number, ?, due_date, ?, currency_id,
                    'received', COALESCE(?, total_with_vat), '1000000005', '0100', vendor_snapshot, created_by
              FROM purchase_invoices WHERE id = ?",
        );
        $insert->execute(['2098-02-01', '2098-02-01', 12.34, $this->invoice]);
        $previousId = (int) $pdo->lastInsertId();
        $insert->execute(['2098-03-02', '2098-03-02', null, $this->invoice]);
        $duplicateId = (int) $pdo->lastInsertId();

        $review = $this->container->get(PurchaseApprovalRecurringReview::class);
        $observations = $review->review($this->supplier, $this->invoice, '1.00');
        self::assertSame('2098-03-01', $observations['period_start']);
        self::assertSame(1, $observations['other_period_documents']);
        self::assertTrue($observations['over_limit']);
        self::assertTrue($observations['payment_account_changed']);
        self::assertTrue($observations['gross_amount_changed']);
        self::assertSame($previousId, $observations['previous']['id']);
        self::assertContains($duplicateId, array_column($observations['possible_duplicates'], 'id'));
        self::assertArrayNotHasKey('payment_account_number', $observations['previous']);
        self::assertNull($review->review($this->supplier + 1, $this->invoice, null));
        self::assertNull($observations['split_signal']);

        $this->enableManaged();
        $settingsRepo = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        $settings = $settingsRepo->get($this->supplier);
        $settings['rules'][2]['min_amount_czk'] = 1000;
        self::assertTrue($settingsRepo->save($this->supplier, $settings));
        $pdo->prepare('UPDATE purchase_invoices SET total_without_vat = 950 WHERE id IN (?, ?)')
            ->execute([$this->invoice, $duplicateId]);
        $signal = $review->review($this->supplier, $this->invoice, null)['split_signal'];
        self::assertSame(1000.0, $signal['threshold_czk']);
        self::assertSame(1900.0, $signal['combined_base_czk']);
        self::assertSame([$duplicateId], array_column($signal['related'], 'id'));
        $pdo->prepare('UPDATE purchase_invoices SET total_without_vat = 1000 WHERE id = ?')->execute([$duplicateId]);
        self::assertNull($review->review($this->supplier, $this->invoice, null)['split_signal']);
    }

    private function enableManaged(): void
    {
        $repo = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        $settings = $repo->get($this->supplier);
        $settings['managed'] = true;
        self::assertTrue($repo->save($this->supplier, $settings));
    }

    public function testCashIntakeCreatesApprovalInsteadOfPayingOrConverting(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO cash_registers (supplier_id,name) VALUES (?,?)")
            ->execute([$this->supplier, 'Pokladna Flow ' . $this->invoice]);
        $register = (int) $pdo->lastInsertId();
        $pdo->prepare("UPDATE purchase_invoices SET payment_method='cash', payment_method_source='manual' WHERE id=?")
            ->execute([$this->invoice]);
        $service = $this->container->get(\MyInvoice\Service\PurchaseInvoice\CashIntakeService::class);
        $input = ['invoice_id' => $this->invoice, 'cash_register_id' => $register];
        $direct = $service->preview($this->supplier, $input + ['action' => 'receipt'], true);
        self::assertStringContainsString('schvalování', $direct['blocked']);
        $input['action'] = 'settle';
        $row = $service->preview($this->supplier, $input, true);
        self::assertNull($row['blocked']);
        self::assertFalse($row['auto_ready']);
        $result = $service->process($this->supplier, $this->administrator, $input + ['token' => $row['token']], true);
        self::assertSame(['status' => 'approval', 'cash_document_id' => null], $result);
        self::assertSame(3, $this->approvals->pendingCount($this->supplier, $this->invoice));
        self::assertSame('draft', $pdo->query("SELECT status FROM purchase_invoices WHERE id=$this->invoice")->fetchColumn());
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM cash_documents WHERE register_id=$register")->fetchColumn());
        self::assertNotNull($service->preview($this->supplier, $input, true)['blocked']);
    }

    public function testNormalReceiptGateKeepsFrozenWorkflowAndAcceptsOnlyAfterTheLastDecision(): void
    {
        $service = $this->container->get(PurchaseInvoiceApprovalService::class);
        $gate = $service->gateReceive($this->supplier, $this->invoice, $this->administrator);
        self::assertTrue($gate['approval_requested']);
        self::assertSame(3, $this->approvals->pendingCount($this->supplier, $this->invoice));

        $this->db->pdo()->prepare('UPDATE purchase_approval_workflow_settings SET enabled = 0 WHERE supplier_id = ?')
            ->execute([$this->supplier]);
        foreach (['it_one', 'office'] as $name) {
            $approval = $service->decide($this->supplier, $this->rowFor($name), 'approve', null, 'app', $this->users[$name]);
            self::assertSame('draft', $approval['invoice']['status']);
        }

        $completed = $service->decide(
            $this->supplier, $this->rowFor('director'), 'approve', null, 'app', $this->users['director'],
        );
        self::assertSame('received', $completed['invoice']['status']);
        self::assertSame('approved', $completed['invoice_approval_status']);
        self::assertSame('approved', $this->currentRun()['status']);
    }

    public function testAccountantReceiptAndPaymentReleaseStaySeparateAndDetectBankChanges(): void
    {
        $service = $this->container->get(PurchaseInvoiceApprovalService::class);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE purchase_approval_workflow_settings SET configuration = JSON_MERGE_PATCH(configuration,
            '{\"managed\":true,\"accountant_review\":true,\"hold_payment\":true,\"exclude_self\":false}') WHERE supplier_id = ?")
            ->execute([$this->supplier]);
        $pdo->prepare("UPDATE purchase_invoices SET payment_method = 'bank_transfer', payment_account_number = '123456',
            payment_bank_code = '0100' WHERE id = ?")->execute([$this->invoice]);
        $guard = new \MyInvoice\Service\PurchaseInvoice\Approval\FlowPaymentGuard($this->db);
        self::assertTrue($guard::managed($this->db, $this->supplier));
        self::assertFalse($service->qrAllowed($this->supplier, $this->invoice));
        self::assertTrue($service->gateReceive($this->supplier, $this->invoice, $this->administrator)['approval_requested']);
        foreach (['it_one', 'office', 'director'] as $name) {
            $result = $service->decide($this->supplier, $this->rowFor($name), 'approve', null, 'app', $this->users[$name]);
            self::assertSame('draft', $result['invoice']['status']);
        }
        self::assertSame('approved', $result['invoice_approval_status']);
        self::assertNull($guard->review($this->supplier, $this->invoice));
        $gate = $service->gateReceive($this->supplier, $this->invoice, $this->administrator,
            receiveApproved: function () use ($pdo): void {
                $pdo->prepare("UPDATE purchase_invoices SET status = 'received' WHERE id = ?")->execute([$this->invoice]);
            });
        self::assertTrue($gate['approval_received']);
        $review = $service->overview($this->supplier, $this->invoice)['workflow']['payment_review'];
        self::assertFalse($review['released']);
        self::assertSame([], $guard->versions($this->supplier, [$this->invoice]));
        $update = fn (bool $release, array $check) => $service->changePaymentRelease(
            $this->supplier, $this->invoice, $this->administrator, ['release' => $release] + $check,
        );
        self::assertTrue($update(true, $review)['released']);
        self::assertTrue($service->qrAllowed($this->supplier, $this->invoice));
        self::assertSame([$this->invoice => $review['version']], $guard->versions($this->supplier, [$this->invoice], true));
        $pdo->prepare("UPDATE purchase_invoices SET payment_account_number = '123457' WHERE id = ?")->execute([$this->invoice]);
        self::assertFalse($service->qrAllowed($this->supplier, $this->invoice));
        self::assertSame([], $guard->versions($this->supplier, [$this->invoice]));
        $fresh = $guard->review($this->supplier, $this->invoice);
        self::assertTrue($fresh['changed']);
        try {
            $update(true, $review);
            self::fail('Původní potvrzení nesmí platit pro jiný účet.');
        } catch (PurchaseApprovalException $e) {
            self::assertSame('payment_review_changed', $e->errorCode);
        }
        self::assertTrue($update(true, $fresh)['released']);
        self::assertFalse($update(false, $fresh)['released']);
        self::assertFalse($service->qrAllowed($this->supplier, $this->invoice));
    }

    public function testBatchRequiresIndependentConfirmationAndRevalidatesItsPaymentItems(): void
    {
        $pdo = $this->db->pdo();
        $repo = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        $settings = $repo->get($this->supplier);
        $settings['managed'] = true;
        $settings['batch_limit_czk'] = 1.0;
        self::assertTrue($repo->save($this->supplier, $settings));
        $pdo->prepare("UPDATE purchase_invoices SET status = 'received', payment_method = 'bank_transfer',
            payment_account_number = '123456789', payment_bank_code = '0100', payment_variable_symbol = '54321' WHERE id = ?")
            ->execute([$this->invoice]);
        $service = $this->container->get(\MyInvoice\Service\Payment\PaymentOrderService::class);
        $currency = $pdo->query("SELECT currency_id FROM purchase_invoices WHERE id = $this->invoice")->fetchColumn();
        $batch = $service->create($this->supplier, ['invoice_ids' => [$this->invoice],
            'payer_currency_id' => (int) $currency, 'payment_date' => date('Y-m-d')], $this->administrator);
        $id = $batch['order_id'];
        $view = $batch['view'];
        $version = $view['flow_batch_version'];
        self::assertTrue($view['flow_batch_pending']);
        self::assertFalse($service->approveBatch($this->supplier, $id, $this->administrator, $version));
        self::assertFalse($service->approveBatch($this->supplier + 1, $id, $this->users['director'], $version));
        self::assertFalse($service->approveBatch($this->supplier, $id, $this->users['director'], 'stale'));
        try {
            $service->download($id, $this->supplier, 'csv');
            self::fail('Příkaz bez souhlasu nesmí být exportován.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('schválit', $e->getMessage());
        }
        self::assertTrue($service->approveBatch($this->supplier, $id, $this->users['director'], $version));
        self::assertFalse($service->approveBatch($this->supplier, $id, $this->users['director'], $version));
        self::assertNotNull($service->download($id, $this->supplier, 'csv'));
        $pdo->prepare("UPDATE payment_order_items SET variable_symbol = '54322' WHERE payment_order_id = ?")->execute([$id]);
        self::assertTrue($service->view($id, $this->supplier)['flow_batch_pending']);
        self::assertFalse($service->approveBatch($this->supplier, $id, $this->users['director'], $version));
        $this->expectException(\RuntimeException::class);
        $service->download($id, $this->supplier, 'abo');
    }

    public function testChangedDimensionRunsAgainWhenOtherDimensionApprovalStillApplies(): void
    {
        $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator);
        $this->approve('it_one');
        $this->approve('office');
        $director = $this->rowFor('director');
        $item = $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_items SET unit_price_without_vat = 450, total_without_vat = 450
               WHERE purchase_invoice_id = ? AND order_index = 0',
        );
        $item->execute([$this->invoice]);
        self::assertSame(1, $item->rowCount());

        $updated = $this->workflow->refreshAfterEditLocked($this->supplier, $this->invoice, $this->administrator);
        self::assertSame('pending', $updated['state']);
        self::assertCount(2, $updated['notifications']);
        $overview = $this->workflow->overview($this->supplier, $this->invoice);
        self::assertSame(['pending', 'superseded'], array_column($overview['runs'], 'status'));
        $groups = array_column($overview['runs'][0]['groups'], null, 'name');
        self::assertSame('active', $groups['IT']['status']);
        self::assertSame('approved', $groups['Provoz']['status']);
        self::assertNotNull($groups['Provoz']['reused_from_group_id']);
        self::assertSame('queued', $groups['Finance']['status']);
        self::assertSame('cancelled', $this->approvals->find($this->supplier, $director)['status']);
    }

    public function testReturnRecordsReasonAndRequiresExplicitRestartForTheSameData(): void
    {
        $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator);
        $result = $this->workflow->decideLocked(
            $this->supplier, $this->invoice, $this->rowFor('office'), 'return', 'Doplňte přílohu.', 'app', $this->users['office'],
        );
        self::assertSame('returned', $result['state']);
        $run = $this->currentRun();
        self::assertSame('returned', $run['status']);
        $groups = array_column($run['groups'], null, 'name');
        self::assertSame('Doplňte přílohu.', $groups['Provoz']['decisions'][0]['comment']);
        self::assertSame([], $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator)['notifications']);
        self::assertSame(0, $this->approvals->pendingCount($this->supplier, $this->invoice));
        self::assertCount(3, $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator, true)['notifications']);
        self::assertSame('pending', $this->currentRun()['status']);
    }

    public function testExpiredActorBlocksAllQuorumAndResubmitKeepsExistingVote(): void
    {
        $settings = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        $config = $settings->get($this->supplier);
        $config['rules'][1]['steps'][0]['approvers'][] = ['kind' => 'user', 'id' => $this->users['director']];
        self::assertTrue($settings->save($this->supplier, $config));

        self::assertCount(4, $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator)['notifications']);
        $this->approve('it_one');
        self::assertSame([], $this->approve('office')['notifications']);
        $director = $this->rowFor('director');
        $row = $this->approvals->find($this->supplier, $director);
        $this->db->pdo()->prepare(
            "UPDATE purchase_approval_workflow_groups SET participants = JSON_SET(participants, '$[1].valid_until', '2000-01-01')
              WHERE supplier_id = ? AND id = ?",
        )->execute([$this->supplier, $row['workflow_group_id']]);
        self::assertFalse(PurchaseApprovalWorkflow::actorWithinDelegation($this->approvals->find($this->supplier, $director)));

        try {
            $this->approve('director');
            self::fail('Vypršelý zástup už nesmí rozhodnout.');
        } catch (PurchaseApprovalException $e) {
            self::assertSame('not_found', $e->errorCode);
        }
        $blocked = $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator);
        self::assertSame('blocked', $blocked['state']);
        self::assertSame('workflow_approver_unavailable', $blocked['issues'][0]['code']);
        self::assertSame('cancelled', $this->approvals->find($this->supplier, $director)['status']);

        $restarted = $this->workflow->evaluateLocked($this->supplier, $this->invoice, $this->administrator, true);
        self::assertCount(1, $restarted['notifications']);
        $groups = array_column($this->currentRun()['groups'], null, 'name');
        self::assertSame('approved', $groups['IT']['status']);
        self::assertSame([$this->users['office']], array_column($groups['Provoz']['decisions'], 'user_id'));
        self::assertSame('queued', $groups['Finance']['status']);
        self::assertCount(1, $this->approve('director')['notifications']);
    }

    private function approve(string $actor): array
    {
        return $this->workflow->decideLocked(
            $this->supplier, $this->invoice, $this->rowFor($actor), 'approve', null, 'app', $this->users[$actor],
        );
    }

    private function rowFor(string $actor): int
    {
        $rows = $this->approvals->inbox($this->supplier, $this->users[$actor], 'pending', 1, 25)['rows'];
        self::assertCount(1, $rows);
        return (int) $rows[0]['id'];
    }

    private function currentRun(): array
    {
        return $this->workflow->overview($this->supplier, $this->invoice)['runs'][0];
    }

    private function createUsers(): void
    {
        $pdo = $this->db->pdo();
        $role = (int) $pdo->query("SELECT id FROM roles WHERE system_key = 'readonly' LIMIT 1")->fetchColumn();
        $user = $pdo->prepare(
            "INSERT INTO users (email, password_hash, name, role_id, locale, is_active)
             VALUES (?, 'disabled-test-password', ?, ?, 'cs', 1)",
        );
        $membership = $pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)');
        foreach (['it_one', 'it_two', 'office', 'director', 'deputy'] as $name) {
            $user->execute(['wf-' . bin2hex(random_bytes(5)) . '@example.invalid', $name, $role]);
            $id = (int) $pdo->lastInsertId();
            $membership->execute([$id, $this->supplier]);
            $this->users[$name] = $id;
        }
    }

    private function createInvoice(array $fixture): void
    {
        $pdo = $this->db->pdo();
        $currency = (int) $fixture['default_currency_id'];
        $pdo->prepare(
            "INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, 'Dodavatel schvalování', 'Testovací 1', 'Praha', '11000', ?, 'wf-supplier@example.invalid', 'cs', ?, 0, 1)",
        )->execute([$this->supplier, (int) $fixture['country_id'], $currency]);
        $vendor = (int) $pdo->lastInsertId();
        $body = [
            'vendor_id' => $vendor, 'vendor_invoice_number' => 'WF-' . bin2hex(random_bytes(5)), 'document_kind' => 'invoice',
            'issue_date' => '2098-03-01', 'tax_date' => '2098-03-01', 'due_date' => '2098-03-15', 'currency_id' => $currency,
            'items' => array_map(static fn (int $price): array => [
                'description' => 'Testovací služba', 'quantity' => 1,
                'unit_price_without_vat' => $price, 'vat_rate_id' => (int) $fixture['default_vat_rate_id'],
            ], [300, 500]),
        ];
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/purchase-invoices')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->administrator, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withParsedBody($body);
        $response = ($this->container->get(CreatePurchaseInvoiceAction::class))($request, new Response());
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->invoice = (int) json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['id'];

        $pdo->prepare('UPDATE supplier SET dimensions_enabled = 1 WHERE id = ?')->execute([$this->supplier]);
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name, kind) VALUES (?, 'WF001', 'Schvalování', 'cost_center')")
            ->execute([$this->supplier]);
        $type = (int) $pdo->lastInsertId();
        $value = $pdo->prepare('INSERT INTO dimension_values (supplier_id, type_id, code, name) VALUES (?, ?, ?, ?)');
        $value->execute([$this->supplier, $type, 'IT', 'IT']);
        $it = (int) $pdo->lastInsertId();
        $value->execute([$this->supplier, $type, 'OPS', 'Provoz']);
        $office = (int) $pdo->lastInsertId();
        $this->container->get(DimensionAssignmentRepository::class)->replaceDocumentDimensions(
            $this->supplier, 'purchase_invoice', $this->invoice, [], [1 => [$type => $it], 2 => [$type => $office]],
        );
        $this->approvals->lockInvoice($this->supplier, $this->invoice);

        $makeRule = fn (int $id, string $name, ?int $valueId, string $mode, array $actors): array => [
            'id' => $id, 'name' => $name, 'dimension_value_id' => $valueId, 'document_kind' => null, 'min_amount_czk' => null,
            'steps' => [[
                'name' => $name, 'mode' => $mode,
                'approvers' => array_map(fn (string $actor): array => ['kind' => 'user', 'id' => $this->users[$actor]], $actors),
            ]],
        ];
        self::assertTrue($this->container->get(PurchaseApprovalWorkflowSettingsRepository::class)->save($this->supplier, [
            'enabled' => true, 'revision' => 0, 'groups' => [], 'delegations' => [],
            'rules' => [
                $makeRule(1, 'IT', $it, 'any', ['it_one', 'it_two']),
                $makeRule(2, 'Provoz', $office, 'all', ['office']),
                $makeRule(3, 'Finance', null, 'all', ['director']),
            ],
        ]));
    }
}
