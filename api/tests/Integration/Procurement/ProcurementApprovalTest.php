<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Procurement;

use MyInvoice\Action\PurchaseInvoice\Approval\PurchaseApprovalWorkflowSettingsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Repository\PurchaseInvoiceApprovalRepository;
use MyInvoice\Service\Procurement\ProcurementApproval;
use MyInvoice\Service\Procurement\ProcurementException;
use MyInvoice\Service\Procurement\ProcurementMatching;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflow;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowConfiguration;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseInvoiceApprovalService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class ProcurementApprovalTest extends TestCase
{
    private Connection $db;
    private ContainerInterface $container;
    private ProcurementApproval $approval;
    private int $supplier;
    private int $currency;
    private int $vat;
    private int $vendor;
    private int $type;
    private array $users = [];
    private array $dimensions = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) self::markTestSkipped('Vyžaduje testovací databázi.');
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->approval = $this->container->get(ProcurementApproval::class);
        $pdo = $this->db->pdo();
        $fixture = $pdo->query('SELECT id, default_currency_id, default_vat_rate_id, country_id FROM supplier ORDER BY id LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($fixture);
        $this->supplier = (int) $fixture['id'];
        $this->currency = (int) $fixture['default_currency_id'];
        $this->vat = (int) $fixture['default_vat_rate_id'];
        $pdo->beginTransaction();

        $role = (int) $pdo->query("SELECT id FROM roles WHERE system_key = 'readonly' LIMIT 1")->fetchColumn();
        $create = $pdo->prepare("INSERT INTO users (email, password_hash, name, role_id, locale, is_active)
            VALUES (?, 'disabled-test-password', ?, ?, 'cs', 1)");
        $membership = $pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)');
        foreach (['buyer', 'requester_a', 'requester_b', 'owner_a', 'owner_b', 'delegate', 'director', 'outsider'] as $name) {
            $create->execute(['proc-' . bin2hex(random_bytes(6)) . '@example.invalid', $name, $role]);
            $this->users[$name] = (int) $pdo->lastInsertId();
            if ($name !== 'outsider') $membership->execute([$this->users[$name], $this->supplier]);
        }

        $pdo->prepare('UPDATE supplier SET dimensions_enabled = 1 WHERE id = ?')->execute([$this->supplier]);
        $pdo->prepare("INSERT INTO dimension_types (supplier_id, code, name, kind) VALUES (?, ?, 'Středisko nákupu', 'cost_center')")
            ->execute([$this->supplier, 'pr-' . bin2hex(random_bytes(4))]);
        $this->type = (int) $pdo->lastInsertId();
        $dimension = $pdo->prepare('INSERT INTO dimension_values (supplier_id, type_id, code, name, responsible_user_id) VALUES (?, ?, ?, ?, ?)');
        foreach (['a', 'b'] as $label) {
            $dimension->execute([$this->supplier, $this->type, strtoupper($label), $label, $this->users['owner_' . $label]]);
            $this->dimensions[$label] = (int) $pdo->lastInsertId();
        }

        $pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id,
                main_email, language, currency_default_id, is_customer, is_vendor)
             VALUES (?, 'Dodavatel nákupu', 'Testovací 1', 'Praha', '11000', ?, 'proc-vendor@example.invalid', 'cs', ?, 0, 1)")
            ->execute([$this->supplier, $fixture['country_id'], $this->currency]);
        $this->vendor = (int) $pdo->lastInsertId();

        $pdo->prepare('INSERT INTO procurement_settings (supplier_id, enabled, contracts_enabled, short_approval, revision)
                VALUES (?, 1, 1, 1, 1)
                ON DUPLICATE KEY UPDATE enabled = 1, contracts_enabled = 1, short_approval = 1')
            ->execute([$this->supplier]);
        $settings = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        $configuration = PurchaseApprovalWorkflowConfiguration::validate([
            'enabled' => true, 'managed' => true, 'accountant_review' => true, 'hold_payment' => true,
            'exclude_self' => false, 'revision' => $settings->get($this->supplier)['revision'],
            'groups' => [['id' => 1, 'name' => 'Vedení', 'user_ids' => [$this->users['director']]]],
            'delegations' => [[
                'user_id' => $this->users['owner_a'], 'delegate_user_id' => $this->users['delegate'],
                'from' => date('Y-m-d'), 'to' => date('Y-m-d'),
            ]],
            'fallback_steps' => [$this->step('Kontrola účetní', 'user', $this->users['director'])],
            'rules' => [
                [
                    'id' => 1, 'name' => 'Střediska', 'dimension_type_id' => $this->type,
                    'document_kind' => 'order', 'steps' => [$this->step('Vedoucí střediska', 'dimension_owner')],
                ],
                [
                    'id' => 2, 'name' => 'Celkový limit', 'min_amount_czk' => 100000,
                    'document_kind' => 'order', 'steps' => [$this->step('Ředitel', 'group', 1)],
                ],
                [
                    'id' => 3, 'name' => 'Schvalující žadatel', 'document_kind' => 'contract',
                    'steps' => [$this->step('Žadatel', 'user', $this->users['requester_a'])],
                ],
            ],
        ], $settings->approvers($this->supplier), $settings->dimensionValues($this->supplier), $settings->dimensionTypes($this->supplier));
        self::assertTrue($settings->save($this->supplier, $configuration));
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testTheWholeOrderThresholdWaitsForBothCentersAndOnlyChangedScopesNeedApprovalAgain(): void
    {
        $document = $this->document();
        $this->lines($document, 60000);
        $preview = $this->approval->preview($this->supplier, $document, $this->users['buyer']);
        self::assertSame([], $preview['errors']);
        self::assertSame(100000.0, $preview['amount_czk']);
        $routes = array_column($preview['groups'], null, 'key');
        self::assertSame(60000.0, $routes['dimension:' . $this->dimensions['a'] . ':0']['amount_czk']);
        self::assertSame(40000.0, $routes['dimension:' . $this->dimensions['b'] . ':0']['amount_czk']);
        self::assertSame(1, $routes['document:0']['stage']);
        self::assertSame([$this->users['owner_a']], $routes['dimension:' . $this->dimensions['a'] . ':0']['participants'][0]['principal_user_ids']);
        $run = $this->approval->submit($this->supplier, $document, $this->users['buyer']);
        self::assertSame($run['id'], $this->approval->submit($this->supplier, $document, $this->users['buyer'])['id']);
        self::assertSame([], $this->taskList('director'));
        self::assertSame([], $this->taskList('owner_a'));

        $firstTask = $this->taskList('delegate')[0]['id'];
        try {
            $this->approval->decide($this->supplier, $document, $firstTask, $this->users['outsider'], 'approve');
            self::fail('Cizí osoba nesmí schválit nákup.');
        } catch (ProcurementException $exception) {
            self::assertSame(404, $exception->httpStatus);
        }
        $this->vote($document, 'delegate');
        self::assertSame([], $this->taskList('director'));
        $this->vote($document, 'owner_b');
        self::assertSame('approved', $this->vote($document, 'director')['status']);

        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE procurement_documents SET revision = 2, status = 'draft', total_net = 101000, total_gross = 122210, approved_at = NULL
            WHERE supplier_id = ? AND id = ?")->execute([$this->supplier, $document]);
        $pdo->prepare('DELETE FROM procurement_lines WHERE supplier_id = ? AND document_id = ?')->execute([$this->supplier, $document]);
        $this->lines($document, 61000);
        try {
            $this->approval->decide($this->supplier, $document, $firstTask, $this->users['delegate'], 'approve');
            self::fail('Starý úkol nesmí zasáhnout do nové revize.');
        } catch (ProcurementException $exception) {
            self::assertSame('approval_document_changed', $exception->errorCode);
        }

        $revision = $this->approval->submit($this->supplier, $document, $this->users['buyer']);
        $newGroups = array_column($revision['groups'], null, 'key');
        self::assertSame('approved', $newGroups['dimension:' . $this->dimensions['b'] . ':0']['status']);
        self::assertNotNull($newGroups['dimension:' . $this->dimensions['b'] . ':0']['reused_from_group_id']);
        self::assertSame([], $this->taskList('owner_b'));
        self::assertSame('queued', $newGroups['document:0']['status']);
        self::assertSame([], $this->taskList('director'));
        $this->vote($document, 'delegate');
        self::assertSame('approved', $this->vote($document, 'director')['status']);
        $history = $this->approval->history($this->supplier, $document)['data'];
        self::assertSame([2, 1], array_column($history, 'revision'));
        self::assertEquals(60000, $history[1]['snapshot']['lines'][0]['net_amount']);
        self::assertEquals(61000, $history[0]['snapshot']['lines'][0]['net_amount']);
    }

    public function testContractCannotBeApprovedByItsRequesterEvenIfInvoiceSelfApprovalIsEnabled(): void
    {
        $document = $this->document('contract');
        $this->lines($document, 60000);
        $preview = $this->approval->preview($this->supplier, $document, $this->users['buyer']);
        self::assertSame(3, $preview['groups'][0]['rule_id']);
        self::assertSame([['key' => 'document:0', 'code' => 'self_approval_excluded']], $preview['errors']);
        self::assertSame('blocked', $this->approval->submit($this->supplier, $document, $this->users['buyer'])['status']);
        self::assertSame([], $this->taskList('requester_a'));
    }

    public function testShortInvoiceRouteRequiresBothRequestersAndRechecksSourceBeforeTheLastVote(): void
    {
        [$document, $invoice] = $this->matchedInvoice();

        $workflow = $this->container->get(PurchaseApprovalWorkflow::class);
        $repo = $this->container->get(PurchaseInvoiceApprovalRepository::class);
        $started = $workflow->evaluateLocked($this->supplier, $invoice, $this->users['buyer']);
        self::assertSame('pending', $started['state']);
        self::assertSame([], $started['notifications']);
        $rows = array_column($repo->pendingForInvoice($this->supplier, $invoice), null, 'approver_user_id');
        self::assertCount(2, $rows);
        $queue = $repo->workQueue($this->supplier, ['state' => 'waiting', 'search' => 'Dodavatel nákupu'], 1, 50)['rows'][0];
        self::assertSame([true, true], array_column($queue['tasks'], 'app_only'));
        self::assertSame([false, false], array_column($queue['tasks'], 'supports_handoff'));
        $first = (int) $rows[$this->users['requester_a']]['id'];
        $last = (int) $rows[$this->users['requester_b']]['id'];
        self::assertNull($rows[$this->users['requester_a']]['token_expires_at']);
        $run = $workflow->overview($this->supplier, $invoice)['runs'][0];
        self::assertCount(2, $run['procurement_match']['evidence']);
        self::assertTrue($run['accountant_review']);
        self::assertTrue($run['hold_payment']);
        try {
            $this->container->get(PurchaseInvoiceApprovalService::class)->remind($this->supplier, $first, $this->users['buyer']);
            self::fail('Krátká cesta nevydává veřejné odkazy k potvrzení.');
        } catch (PurchaseApprovalException $exception) {
            self::assertSame('workflow_app_only', $exception->errorCode);
        }
        self::assertSame('pending', $workflow->decideLocked(
            $this->supplier, $invoice, $first, 'approve', null, 'app', $this->users['requester_a'],
        )['state']);
        $this->db->pdo()->prepare("UPDATE procurement_documents SET status = 'closed' WHERE supplier_id = ? AND id = ?")
            ->execute([$this->supplier, $document]);
        self::assertSame('changed', $workflow->decideLocked(
            $this->supplier, $invoice, $last, 'approve', null, 'app', $this->users['requester_b'],
        )['state']);
        $history = $workflow->overview($this->supplier, $invoice)['runs'];
        self::assertArrayNotHasKey('procurement_match', $history[0]);
        self::assertSame('superseded', $history[1]['status']);
        self::assertSame('procurement_confirmation_changed', $history[1]['issues'][0]['code']);
        self::assertSame([$this->users['director']], array_map('intval', array_column($repo->pendingForInvoice($this->supplier, $invoice), 'approver_user_id')));
    }

    public function testRequesterSubmittingTheInvoiceCannotBypassSelfApprovalExclusion(): void
    {
        [, $invoice] = $this->matchedInvoice();
        $settings = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        $configuration = $settings->get($this->supplier);
        $configuration['exclude_self'] = true;
        self::assertTrue($settings->save($this->supplier, $configuration));
        $workflow = $this->container->get(PurchaseApprovalWorkflow::class);
        $actor = $this->users['requester_a'];
        $matching = $this->container->get(\MyInvoice\Service\Procurement\ProcurementMatching::class);
        self::assertContains('self_approval_excluded', $matching->preview($this->supplier, $invoice, submitter: $actor)['issues']);
        self::assertArrayHasKey('procurement_match', $workflow->overview($this->supplier, $invoice, $this->users['buyer'])['preview']);
        self::assertArrayNotHasKey('procurement_match', $workflow->overview($this->supplier, $invoice, $actor)['preview']);
        $workflow->evaluateLocked($this->supplier, $invoice, $actor);
        $repo = $this->container->get(PurchaseInvoiceApprovalRepository::class);
        self::assertSame([$this->users['director']], array_map('intval', array_column($repo->pendingForInvoice($this->supplier, $invoice), 'approver_user_id')));
    }

    public function testConfirmedInvoiceMustRestartOnStandardRouteAfterShortApprovalIsTurnedOffAndOn(): void
    {
        [, $invoice] = $this->matchedInvoice();
        $workflow = $this->container->get(PurchaseApprovalWorkflow::class);
        $repo = $this->container->get(PurchaseInvoiceApprovalRepository::class);
        $workflow->evaluateLocked($this->supplier, $invoice, $this->users['buyer']);
        $last = null;
        foreach ($repo->pendingForInvoice($this->supplier, $invoice) as $row) {
            $last = $workflow->decideLocked(
                $this->supplier, $invoice, (int) $row['id'], 'approve', null, 'app', (int) $row['approver_user_id'],
            );
        }
        self::assertSame('approved', $last['state']);
        self::assertTrue($last['accountant_review']);
        $switch = $this->db->pdo()->prepare('UPDATE procurement_settings SET short_approval = ?, revision = revision + 1 WHERE supplier_id = ?');
        $switch->execute([0, $this->supplier]);
        $switch->execute([1, $this->supplier]);
        $next = $workflow->evaluateLocked($this->supplier, $invoice, $this->users['buyer']);
        self::assertSame('pending', $next['state']);
        self::assertCount(1, $next['notifications']);
        self::assertSame([$this->users['director']], array_map('intval', array_column($repo->pendingForInvoice($this->supplier, $invoice), 'approver_user_id')));
        self::assertArrayNotHasKey('procurement_match', $workflow->overview($this->supplier, $invoice)['runs'][0]);
    }

    public function testManagedFlowCannotBeDisabledUntilProcurementIsDisabled(): void
    {
        $settings = $this->container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        $admin = (int) $this->db->pdo()->query('SELECT MIN(id) FROM users')->fetchColumn();
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/purchase-approval-workflow/settings')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $admin, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withParsedBody(['revision' => $settings->get($this->supplier)['revision'], 'managed' => false]);
        $action = $this->container->get(PurchaseApprovalWorkflowSettingsAction::class);
        $lookups = json_decode((string) $action->get($request, new Response())->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('order', $lookups['document_kinds']);
        self::assertContains('contract', $lookups['document_kinds']);
        $response = $action->save($request, new Response());
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('procurement_requires_managed_flow', (string) $response->getBody());
        self::assertTrue($settings->get($this->supplier)['managed']);
        $this->db->pdo()->prepare('UPDATE procurement_settings SET enabled = 0 WHERE supplier_id = ?')->execute([$this->supplier]);
        $response = $action->save($request, new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse($settings->get($this->supplier)['managed']);
        $lookups = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(PurchaseApprovalWorkflowConfiguration::INVOICE_DOCUMENT_KINDS, $lookups['document_kinds']);
    }

    public function testApprovedPlanIsReplacedByTheInvoiceOnceAndFrameworkIsNotAnExpense(): void
    {
        $sid = $this->supplier;
        $buyer = $this->users['buyer'];
        $documents = $this->container->get(\MyInvoice\Service\Procurement\ProcurementDocuments::class);
        $report = $this->container->get(\MyInvoice\Service\Procurement\ProcurementReport::class);
        $settings = $this->container->get(\MyInvoice\Service\Procurement\ProcurementSettings::class);
        $config = $settings->save($sid, $buyer, ['revision'=>1,'budget_enabled'=>true,'forecast_enabled'=>true,'ai_enabled'=>true,'alerts_enabled'=>true]);
        $crm = $this->container->get(\MyInvoice\Service\Crm\CrmAggregationService::class);
        $baseline = $crm->cashFlowForecast($sid)['total_out'];
        $today = date('Y-m-d');
        $period = substr($today,0,7);
        $documents->saveBudget($sid,$buyer,['revision'=>0,'period'=>$period,'dimension_id'=>$this->dimensions['a'],'limit_czk'=>60000]);
        $fields = ['title'=>'Nákup služeb','vendor_id'=>$this->vendor,'requester_id'=>$this->users['requester_b'],
            'currency_id'=>$this->currency,'document_date'=>$today];
        $line = ['unit'=>'hod','quantity'=>1,'vat_rate'=>21,'mode'=>'amount','due_date'=>$today];
        $parent = $documents->save($sid,0,$buyer,$fields+['kind'=>'contract','contract_type'=>'framework',
            'lines'=>[$line+['description'=>'Rámec','unit_price'=>500000]]],$config);
        $approve = function (int $id, array $names) use ($documents,$sid,$buyer,$config): void {
            $result = $documents->transition($sid,$id,$buyer,'submit',['revision'=>1],$config);
            foreach ($names as $name) {
                $task = $this->taskList($name)[0];
                $result = $documents->transition($sid,$id,$this->users[$name],'decide',
                    ['revision'=>1,'task_id'=>$task['id'],'decision'=>'approve'],$config);
            }
            self::assertSame('approved',$result['status']);
        };
        $approve($parent,['requester_a']);
        self::assertSame(0,$report->report($sid,['document_id'=>$parent,'view'=>'forecast'])['total']);
        $lines = [];
        foreach (['a'=>60000,'b'=>40000] as $key=>$amount) {
            $lines[] = $line+['description'=>'Služba '.$key,'unit_price'=>$amount,'requester_id'=>$this->users['requester_'.$key],
                'dimension_ids'=>[$this->dimensions[$key]]];
        }
        $id = $documents->save($sid,0,$buyer,$fields+['kind'=>'order','parent_id'=>$parent,'lines'=>$lines],$config);
        $approve($id,['delegate','owner_b','director']);
        $detail = $documents->detail($sid,$id);
        self::assertSame('400000.00',$documents->detail($sid,$parent)['framework_available']);
        self::assertSame(121000.0,$crm->cashFlowForecast($sid)['total_out']-$baseline);
        self::assertSame([], $report->forecast($sid,$today,$today,'EUR'));
        self::assertSame(60000.0,(float)$report->report($sid,['document_id'=>$id,'dimension_id'=>$this->dimensions['a']])['totals']['remaining_czk']);
        [$invoice,$items] = $this->invoice();
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET issue_date=?, due_date=? WHERE supplier_id=? AND id=?')
            ->execute([$today,$today,$sid,$invoice]);
        $match = $this->container->get(ProcurementMatching::class);
        $version = $match->preview($sid,$invoice)['version'];
        $parts = [];
        foreach ($items as $index=>$item) {
            $parts[] = ['invoice_item_id'=>$item,'line_id'=>$detail['lines'][$index]['id'],'net_amount'=>$index ? 10000 : 20000,'received'=>true];
        }
        $match->assign($sid,$invoice,$buyer,$parts,$version);
        self::assertTrue($match->preview($sid,$invoice)['short_eligible']);
        $repo = $this->container->get(\MyInvoice\Repository\PurchaseInvoiceRepository::class);
        self::assertTrue($repo->setStatus($invoice,'received',$sid));
        $forecast = $crm->cashFlowForecast($sid);
        self::assertSame(121000.0,$forecast['total_out']-$baseline);
        self::assertSame(84700.0,$forecast['total_procurement_out']);
        $balance = $report->report($sid,['document_id'=>$id]);
        self::assertSame(30000.0,(float)$balance['totals']['billed_czk']);
        self::assertSame(70000.0,(float)$balance['totals']['remaining_czk']);
        self::assertCount(1,$balance['items'][0]['invoices']);
        $budget = array_values(array_filter($report->budgets($sid,(int)$today),fn($row)=>$row['dimension_id']==$this->dimensions['a']))[0];
        self::assertSame(20000.0,(float)$budget['spent_czk']);
        self::assertSame(40000.0,(float)$budget['reserved_czk']);
        self::assertSame(0.0,(float)$budget['available_czk']);
        self::assertTrue($repo->setStatus($invoice,'paid',$sid,$today));
        self::assertSame(84700.0,$crm->cashFlowForecast($sid)['total_out']-$baseline);
        $documents->transition($sid,$id,$buyer,'close-line',['revision'=>1,'line_id'=>$detail['lines'][1]['id'],'comment'=>'Služba ukončena'],$config);
        self::assertSame(48400.0,$crm->cashFlowForecast($sid)['total_out']-$baseline);
        self::assertSame('430000.00',$documents->detail($sid,$parent)['framework_available']);
        $documents->transition($sid,$id,$buyer,'close',['revision'=>1,'comment'=>'Zbytek nedodán'],$config);
        self::assertSame('470000.00',$documents->detail($sid,$parent)['framework_available']);
        self::assertSame($baseline,$crm->cashFlowForecast($sid)['total_out']);
    }

    public function testRevisionAndOwnershipAreCheckedBeforeWritingAndDisabling(): void
    {
        $sid = $this->supplier;
        $buyer = $this->users['buyer'];
        $documents = $this->container->get(\MyInvoice\Service\Procurement\ProcurementDocuments::class);
        $settings = $this->container->get(\MyInvoice\Service\Procurement\ProcurementSettings::class);
        $config = $settings->get($sid);
        $body = ['title'=>'Údržba','kind'=>'order','vendor_id'=>$this->vendor,'requester_id'=>$buyer,
            'currency_id'=>$this->currency,'document_date'=>date('Y-m-d'),
            'lines'=>[['unit'=>'hod','quantity'=>2,'unit_price'=>'1.235','description'=>'Údržba']]];
        $id = $documents->save($sid,0,$buyer,$body,$config);
        self::assertSame('2.47',$documents->detail($sid,$id)['total_net']);
        $documents->save($sid,$id,$buyer,['revision'=>1]+$body,$config);
        foreach ([
            'stale_document'=>fn()=>$documents->save($sid,$id,$buyer,['revision'=>1]+$body,$config),
            'bad_buyer'=>fn()=>$documents->save($sid,$id,$buyer,['revision'=>2,'buyer_id'=>$this->users['outsider']]+$body,$config),
            'bad_url'=>fn()=>$documents->save($sid,$id,$buyer,['revision'=>2,'attachment_url'=>'javascript:alert(1)']+$body,$config),
            'not_found'=>fn()=>$documents->detail($sid+1,$id),
            'active_purchases'=>fn()=>$settings->save($sid,$buyer,['revision'=>1,'enabled'=>false]),
        ] as $code=>$call) {
            try { $call(); self::fail($code); }
            catch (ProcurementException $e) { self::assertSame($code,$e->errorCode); }
        }
        $documents->transition($sid,$id,$buyer,'cancel',['revision'=>2,'comment'=>'Zrušeno'],$config);
        self::assertFalse($settings->save($sid,$buyer,['revision'=>1,'enabled'=>false])['enabled']);
    }

    public function testAlertsForUnconfirmedServicesAndRepeatedOrdersBelowThreshold(): void
    {
        [$doc,$invoice] = $this->matchedInvoice();
        $report = $this->container->get(\MyInvoice\Service\Procurement\ProcurementReport::class);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE procurement_allocations SET confirmed_by=NULL, confirmed_at=NULL WHERE supplier_id=? AND purchase_invoice_id=?')->execute([$this->supplier,$invoice]);
        [$other,$otherItems] = $this->invoice();
        $pdo->prepare("INSERT INTO procurement_allocations (supplier_id,document_id,line_id,document_revision,purchase_invoice_id,purchase_invoice_item_id,net_amount,gross_amount,confirmed_at,confirmed_by,item_fingerprint)
            SELECT supplier_id,document_id,line_id,document_revision,?,?,net_amount,gross_amount,NOW(),?,item_fingerprint
              FROM procurement_allocations WHERE supplier_id=? AND purchase_invoice_id=? LIMIT 1")
            ->execute([$other,$otherItems[0],$this->users['buyer'],$this->supplier,$invoice]);
        $result = $report->report($this->supplier,['view'=>'alerts','document_id'=>$doc]);
        foreach ($result['items'] as $row) self::assertSame([$invoice],array_map('intval',array_column($row['invoices'],'id')));
        self::assertSame(['invoice_before_receipt','invoice_before_receipt'],array_column($result['items'],'alert'));
        self::assertSame($invoice,(int)$result['items'][0]['invoices'][0]['id']);
        self::assertEmpty($report->report($this->supplier,['document_id'=>$doc])['items'][0]['invoices']);
        $a = $this->document();
        $b = $this->document();
        $this->lines($a,55000);
        $this->lines($b,55000);
        $pdo->prepare("UPDATE procurement_documents SET document_date=CURDATE(),status='approved',total_net=95000 WHERE supplier_id=? AND id IN (?,?)")->execute([$this->supplier,$a,$b]);
        $result = $report->report($this->supplier,['view'=>'alerts','document_id'=>$b]);
        self::assertSame(['repeated_below_limit','repeated_below_limit'],array_column($result['items'],'alert'));
        $pdo->prepare('UPDATE procurement_documents SET total_net=100000 WHERE supplier_id=? AND id=?')->execute([$this->supplier,$b]);
        $result = $report->report($this->supplier,['view'=>'alerts','document_id'=>$b]);
        self::assertSame('missing_due_date',$result['items'][0]['alert']);
    }

    public function testRecurringBudgetAndSeparateAddendumAreCheckedAtFinalApproval(): void
    {
        $sid = $this->supplier;
        $buyer = $this->users['buyer'];
        $owner = $this->users['requester_a'];
        $documents = $this->container->get(\MyInvoice\Service\Procurement\ProcurementDocuments::class);
        $report = $this->container->get(\MyInvoice\Service\Procurement\ProcurementReport::class);
        $settings = $this->container->get(\MyInvoice\Service\Procurement\ProcurementSettings::class);
        $config = $settings->save($sid,$buyer,['revision'=>1,'budget_enabled'=>true]);
        $budget = ['period'=>'2099-01','owner_id'=>$owner,'limit_czk'=>1000,'revision'=>0];
        $documents->saveBudget($sid,$buyer,$budget);
        $base = ['kind'=>'contract','vendor_id'=>$this->vendor,'requester_id'=>$this->users['requester_b'],
            'currency_id'=>$this->currency,'document_date'=>'2098-12-01','contract_type'=>'recurring'];
        $line = ['unit'=>'','mode'=>'amount','quantity'=>1,'unit_price'=>750,'description'=>'Měsíční paušál','due_date'=>'2099-01-05'];
        $id = $documents->save($sid,0,$buyer,$base+['title'=>'Hosting','lines'=>[['due_date'=>'2098-12-05']+$line,$line]],$config);
        $documents->transition($sid,$id,$buyer,'submit',['revision'=>1],$config);
        $decision = ['revision'=>1,'decision'=>'approve'];
        $documents->transition($sid,$id,$owner,'decide',$decision+['task_id'=>$this->taskList('requester_a')[0]['id']],$config);
        $row = $report->budgets($sid,2099)[0];
        self::assertSame($owner,(int)$row['owner_id']);
        self::assertSame('250.00',$row['available_czk']);
        $addendum = $documents->save($sid,0,$buyer,$base+['title'=>'Více prostoru','parent_id'=>$id,'lines'=>[$line]],$config);
        $documents->transition($sid,$addendum,$buyer,'submit',['revision'=>1],$config);
        $decision['task_id']=$this->taskList('requester_a')[0]['id'];
        $pdo = $this->db->pdo();
        $pdo->exec('SAVEPOINT before_decision');
        try {
            $documents->transition($sid,$addendum,$owner,'decide',$decision,$config);
            self::fail('Překročení rozpočtu dodatkem musí zabránit schválení.');
        } catch (ProcurementException $e) {
            self::assertSame('budget_exceeded',$e->errorCode);
            $pdo->exec('ROLLBACK TO SAVEPOINT before_decision');
        }
        self::assertSame('pending',$documents->detail($sid,$addendum)['status']);
        $documents->saveBudget($sid,$buyer,['limit_czk'=>1500,'revision'=>1]+$budget);
        $documents->transition($sid,$addendum,$owner,'decide',$decision,$config);
        self::assertSame('0.00',$report->budgets($sid,2099)[0]['available_czk']);
        self::assertSame($addendum,(int)$documents->detail($sid,$id)['children'][0]['id']);
    }

    private function matchedInvoice(): array
    {
        $document = $this->document();
        $source = $this->lines($document, 60000);
        $this->approval->submit($this->supplier, $document, $this->users['buyer']);
        foreach (['delegate', 'owner_b', 'director'] as $name) $this->vote($document, $name);

        [$invoice, $items] = $this->invoice();
        $match = $this->container->get(ProcurementMatching::class);
        $version = $match->preview($this->supplier, $invoice)['version'];
        $match->assign($this->supplier, $invoice, $this->users['buyer'], [
            ['invoice_item_id' => $items[0], 'line_id' => $source[0], 'net_amount' => 20000, 'received' => true],
            ['invoice_item_id' => $items[1], 'line_id' => $source[1], 'net_amount' => 10000, 'received' => true],
        ], $version);
        return [$document, $invoice];
    }

    private function document(string $kind = 'order'): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO procurement_documents (supplier_id, kind, number, title, vendor_id, requester_id, created_by,
                currency_id, exchange_rate, document_date, total_net, total_gross)
            VALUES (?, ?, ?, 'Nákup služeb', ?, ?, ?, ?, 1, '2098-01-10', 100000, 121000)")
            ->execute([$this->supplier, $kind, 'PROC-' . bin2hex(random_bytes(5)), $this->vendor,
                $this->users['requester_a'], $this->users['buyer'], $this->currency]);
        return (int) $pdo->lastInsertId();
    }

    private function lines(int $document, int $firstAmount): array
    {
        $pdo = $this->db->pdo();
        $create = $pdo->prepare("INSERT INTO procurement_lines
                (supplier_id, document_id, line_no, description, unit, quantity, unit_price, vat_rate, net_amount, gross_amount, requester_id, dimension_ids)
            VALUES (?, ?, ?, ?, 'hod', 1, ?, 21, ?, ?, ?, ?)");
        $ids = [];
        foreach (['a' => $firstAmount, 'b' => 40000] as $label => $amount) {
            $create->execute([$this->supplier, $document, count($ids) + 1, 'Služba ' . $label,
                $amount, $amount, $amount * 1.21, $this->users['requester_' . $label], json_encode([$this->dimensions[$label]])]);
            $ids[] = (int) $pdo->lastInsertId();
        }
        return $ids;
    }

    private function invoice(): array
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO purchase_invoices (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date, due_date,
                received_at, currency_id, vendor_snapshot, status, total_without_vat, total_vat, total_with_vat, created_by)
            VALUES (?, ?, ?, 'invoice', '2098-02-01', '2098-02-01', '2098-02-28',
                '2098-02-01', ?, '{}', 'draft', 30000, 6300, 36300, ?)")
            ->execute([$this->supplier, $this->vendor, 'INV-' . bin2hex(random_bytes(5)), $this->currency, $this->users['buyer']]);
        $invoice = (int) $pdo->lastInsertId();
        $create = $pdo->prepare("INSERT INTO purchase_invoice_items (purchase_invoice_id, description, quantity, unit,
                unit_price_without_vat, vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
            VALUES (?, ?, 1, 'hod', ?, ?, 21, ?, ?, ?, ?)");
        $ids = [];
        foreach (['a' => 20000, 'b' => 10000] as $label => $amount) {
            $create->execute([$invoice, 'Služba ' . $label, $amount, $this->vat, $amount, $amount * .21, $amount * 1.21, count($ids) + 1]);
            $ids[] = (int) $pdo->lastInsertId();
        }
        return [$invoice, $ids];
    }

    private function step(string $name, string $kind, ?int $id = null): array
    {
        return ['name' => $name, 'mode' => 'all', 'approvers' => [['kind' => $kind, 'id' => $id]]];
    }

    private function taskList(string $user): array
    {
        return $this->approval->tasks($this->supplier, $this->users[$user])['data'];
    }

    private function vote(int $document, string $user): array
    {
        $task = $this->taskList($user)[0];
        return $this->approval->decide($this->supplier, $document, (int) $task['id'], $this->users[$user], 'approve');
    }
}
