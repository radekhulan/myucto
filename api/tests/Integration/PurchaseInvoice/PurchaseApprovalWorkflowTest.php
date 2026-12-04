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
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Repository\PurchaseInvoiceApprovalRepository;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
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
        foreach (['it_one', 'it_two', 'office', 'director'] as $name) {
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
