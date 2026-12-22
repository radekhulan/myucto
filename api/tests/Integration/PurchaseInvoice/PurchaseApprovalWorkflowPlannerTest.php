<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\PurchaseInvoice;

use MyInvoice\Bootstrap;
use MyInvoice\Action\PurchaseInvoice\Approval\PurchaseApprovalWorkflowSettingsAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowConfiguration;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowPlanner;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class PurchaseApprovalWorkflowPlannerTest extends TestCase
{
    private Connection $db;
    private PurchaseApprovalWorkflowPlanner $planner;
    private PurchaseApprovalWorkflowSettingsRepository $settings;
    private PurchaseApprovalWorkflowSettingsAction $settingsAction;
    private int $admin;
    private int $supplier;
    private int $invoice;
    private int $vendor;
    private int $type;
    private int $dimensionA;
    private int $dimensionB;
    private int $ownerA;
    private int $ownerB;
    private int $delegate;
    private int $outsider;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje.');
        }
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->planner = $container->get(PurchaseApprovalWorkflowPlanner::class);
        $this->settings = $container->get(PurchaseApprovalWorkflowSettingsRepository::class);
        $this->settingsAction = $container->get(PurchaseApprovalWorkflowSettingsAction::class);
        $pdo = $this->db->pdo();
        $this->supplier = (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $vat = (int) $pdo->query('SELECT MIN(id) FROM vat_rates')->fetchColumn();
        $admin = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $this->admin = $admin;
        $country = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $role = (int) $pdo->query("SELECT id FROM roles WHERE system_key = 'readonly' LIMIT 1")->fetchColumn();
        self::assertGreaterThan(0, min($this->supplier, $vat, $admin, $country, $role));
        $currencyQuery = $pdo->prepare("SELECT MIN(id) FROM currencies WHERE supplier_id = ? AND code = 'CZK'");
        $currencyQuery->execute([$this->supplier]);
        $currency = (int) $currencyQuery->fetchColumn();
        self::assertGreaterThan(0, $currency);
        $pdo->beginTransaction();

        $user = $pdo->prepare(
            "INSERT INTO users (email, password_hash, name, role_id, locale, is_active)
             VALUES (?, 'disabled-test-password', ?, ?, 'cs', 1)"
        );
        $member = $pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)');
        foreach (['ownerA', 'ownerB', 'delegate', 'outsider'] as $name) {
            $user->execute(['approval-' . bin2hex(random_bytes(6)) . '@example.invalid', $name, $role]);
            $this->{$name} = (int) $pdo->lastInsertId();
            if ($name !== 'outsider') $member->execute([$this->{$name}, $this->supplier]);
        }
        $pdo->prepare('UPDATE supplier SET dimensions_enabled = 1 WHERE id = ?')->execute([$this->supplier]);
        $pdo->prepare(
            "INSERT INTO dimension_types (supplier_id, code, name, kind, requires_approval)
             VALUES (?, ?, 'Schvalování fixture', 'cost_center', 1)"
        )->execute([$this->supplier, 'wf' . bin2hex(random_bytes(4))]);
        $type = (int) $pdo->lastInsertId();
        $this->type = $type;
        $dimension = $pdo->prepare(
            'INSERT INTO dimension_values (supplier_id, type_id, code, name, responsible_user_id)
             VALUES (?, ?, ?, ?, ?)'
        );
        $dimension->execute([$this->supplier, $type, 'IT', 'IT', $this->ownerA]);
        $this->dimensionA = (int) $pdo->lastInsertId();
        $dimension->execute([$this->supplier, $type, 'PROVOZ', 'Provoz', $this->ownerB]);
        $this->dimensionB = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id,
                                  main_email, language, currency_default_id, is_customer, is_vendor)
             VALUES (?, 'Dodavatel test', 'Testovací 1', 'Praha', '11000', ?, 'approval-vendor@example.invalid', 'cs', ?, 0, 1)"
        )->execute([$this->supplier, $country, $currency]);
        $vendor = (int) $pdo->lastInsertId();
        $this->vendor = $vendor;
        $pdo->prepare(
            "INSERT INTO purchase_invoices (supplier_id, vendor_id, vendor_invoice_number, issue_date, due_date, received_at,
                    currency_id, vendor_snapshot, total_without_vat, total_vat, total_with_vat, created_by)
             VALUES (?, ?, ?, '2098-04-01', '2098-04-30', '2098-04-05', ?, '{}', 1000, 210, 1210, ?)"
        )->execute([$this->supplier, $vendor, 'WF-' . bin2hex(random_bytes(5)), $currency, $admin]);
        $this->invoice = (int) $pdo->lastInsertId();
        $line = $pdo->prepare(
            "INSERT INTO purchase_invoice_items (purchase_invoice_id, description, unit_price_without_vat,
                    vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, 'Test položka', ?, ?, 21, ?, ?, ?, ?)"
        );
        $line->execute([$this->invoice, 800, $vat, 800, 168, 968, 1]);
        $line->execute([$this->invoice, 200, $vat, 200, 42, 242, 2]);
        $container->get(DimensionAssignmentRepository::class)->replaceDocumentDimensions(
            $this->supplier, 'purchase_invoice', $this->invoice, [],
            [1 => [$type => $this->dimensionA], 2 => [$type => $this->dimensionB]],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testOrderedAmountRulesLegacyParallelCenterAndDatedDelegate(): void
    {
        self::assertNull($this->planner->plan($this->supplier, $this->invoice));
        $settings = $this->configuration();
        self::assertTrue($this->settings->save($this->supplier, $settings));
        self::assertFalse($this->settings->save($this->supplier, $settings), 'Zastaralý formulář nesmí přepsat revizi.');
        $plan = $this->planner->plan($this->supplier, $this->invoice);
        self::assertSame(1, $plan['revision']);
        self::assertSame([], $plan['errors']);
        $groups = array_column($plan['groups'], null, 'key');
        $it = $groups['dimension:' . $this->dimensionA . ':0'];
        $provoz = $groups['dimension:' . $this->dimensionB . ':0'];
        self::assertSame(2, $it['rule_id']);
        self::assertSame(800.0, $it['amount_czk']);
        self::assertSame(0, $it['stage']);
        self::assertSame($this->delegate, $it['participants'][0]['user_id']);
        self::assertSame([$this->ownerA], $it['participants'][0]['principal_user_ids']);
        self::assertSame(date('Y-m-d'), $it['participants'][0]['valid_until']);
        self::assertNull($provoz['rule_id']);
        self::assertSame($this->ownerB, $provoz['participants'][0]['user_id']);
        self::assertNull($provoz['participants'][0]['valid_until']);
        self::assertSame(0, $provoz['stage']);
        self::assertSame(1, $groups['document:0']['stage']);
        self::assertSame(1000.0, $groups['document:0']['amount_czk']);
    }

    public function testMaterialChangesInvalidateOnlyAffectedAllocationAndFullDocument(): void
    {
        $before = $this->planner->snapshotFacts($this->supplier, $this->invoice);
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE purchase_invoice_items SET total_without_vat = 900 WHERE purchase_invoice_id = ? AND order_index = 1'
        )->execute([$this->invoice]);
        $pdo->prepare('UPDATE purchase_invoices SET total_without_vat = 1100 WHERE id = ? AND supplier_id = ?')
            ->execute([$this->invoice, $this->supplier]);
        $edited = $this->planner->snapshotFacts($this->supplier, $this->invoice);
        self::assertNotSame($before['fingerprint'], $edited['fingerprint']);
        self::assertNotSame($before['dimension_fingerprints'][$this->dimensionA], $edited['dimension_fingerprints'][$this->dimensionA]);
        self::assertSame($before['dimension_fingerprints'][$this->dimensionB], $edited['dimension_fingerprints'][$this->dimensionB]);
        $pdo->prepare("UPDATE purchase_invoices SET payment_iban = 'SYNTHETIC-PAYMENT-DESTINATION' WHERE id = ? AND supplier_id = ?")
            ->execute([$this->invoice, $this->supplier]);
        $changedAccount = $this->planner->snapshotFacts($this->supplier, $this->invoice);
        self::assertNotSame($edited['dimension_fingerprints'][$this->dimensionB], $changedAccount['dimension_fingerprints'][$this->dimensionB]);
    }

    public function testNonMemberCannotBeConfiguredAndRevokedDelegateBlocksStep(): void
    {
        $configuration = $this->configuration();
        self::assertFalse($this->planner->canApprove($this->supplier, $this->outsider));
        $invalid = $configuration;
        $invalid['delegations'][0]['delegate_user_id'] = $this->outsider;
        try {
            $this->validate($invalid);
            self::fail('Uživatel bez přístupu k firmě nesmí být zástupce.');
        } catch (PurchaseApprovalException $exception) {
            self::assertSame('delegations.0.delegate_user_id', $exception->details['field']);
        }

        self::assertTrue($this->settings->save($this->supplier, $configuration));
        $this->db->pdo()->prepare('DELETE FROM user_suppliers WHERE supplier_id = ? AND user_id = ?')
            ->execute([$this->supplier, $this->delegate]);
        self::assertFalse($this->planner->canApprove($this->supplier, $this->delegate));
        self::assertContains(
            ['key' => 'dimension:' . $this->dimensionA . ':0', 'code' => 'missing_approver'],
            $this->planner->plan($this->supplier, $this->invoice)['errors'],
        );
    }

    public function testUnknownExchangeRateBlocksAnApplicableAmountRule(): void
    {
        $pdo = $this->db->pdo();
        $eur = $pdo->prepare("SELECT MIN(id) FROM currencies WHERE supplier_id = ? AND code = 'EUR'");
        $eur->execute([$this->supplier]);
        $currencyId = (int) $eur->fetchColumn();
        self::assertGreaterThan(0, $currencyId);
        $pdo->prepare('UPDATE purchase_invoices SET currency_id = ?, exchange_rate = NULL WHERE id = ? AND supplier_id = ?')
            ->execute([$currencyId, $this->invoice, $this->supplier]);
        self::assertTrue($this->settings->save($this->supplier, $this->configuration()));

        $plan = $this->planner->plan($this->supplier, $this->invoice);
        $groups = array_column($plan['groups'], null, 'key');
        self::assertNull($groups['document:0']['amount_czk']);
        self::assertContains(['key' => 'document:0', 'code' => 'missing_exchange_rate'], $plan['errors']);
    }

    public function testAnyStepRemainsAvailableToDelegateWhoIsAlsoTheirOwnApprover(): void
    {
        $configuration = $this->configuration();
        $configuration['rules'][1]['steps'][0]['mode'] = 'any';
        $configuration['rules'][1]['steps'][0]['approvers'][] = ['kind' => 'user', 'id' => $this->delegate];
        self::assertTrue($this->settings->save($this->supplier, $configuration));
        $plan = $this->planner->plan($this->supplier, $this->invoice);
        $groups = array_column($plan['groups'], null, 'key');
        $actors = $groups['dimension:' . $this->dimensionA . ':0']['participants'];
        self::assertCount(1, $actors);
        self::assertSame([$this->ownerA, $this->delegate], $actors[0]['principal_user_ids']);
        self::assertNull($actors[0]['valid_until']);
    }

    public function testManagedFallbackBlocksSelfApprovalAndDisablingRestoresExistingWorkflow(): void
    {
        $legacy = $this->configuration();
        self::assertTrue($this->settings->save($this->supplier, $legacy));
        $legacyPlan = $this->planner->plan($this->supplier, $this->invoice);
        $managed = $legacy;
        $managed['managed'] = true;
        $managed['revision'] = 1;
        $managed['enabled'] = false;
        $managed['rules'] = [];
        $managed['fallback_steps'] = $this->rule(1, null, 0, ['kind' => 'user', 'id' => $this->ownerA])['steps'];
        $managed['hold_payment'] = true;
        $managed['accountant_review'] = true;
        self::assertTrue($this->settings->save($this->supplier, $this->validate($managed)));

        $plan = $this->planner->plan($this->supplier, $this->invoice, $this->delegate);
        self::assertSame($this->delegate, $plan['submitted_by']);
        self::assertTrue($plan['fallback_used']);
        self::assertTrue($plan['hold_payment']);
        self::assertTrue($this->planner->options($this->supplier)['accountant_review']);
        self::assertContains(['key' => 'fallback:0', 'code' => 'self_approval_excluded'], $plan['errors']);

        $deactivate = $this->settings->get($this->supplier);
        $deactivate['managed'] = false;
        self::assertTrue($this->settings->save($this->supplier, $deactivate));
        self::assertFalse($this->planner->options($this->supplier)['hold_payment']);
        $plan = $this->planner->plan($this->supplier, $this->invoice, $this->delegate);
        $legacyPlan['revision'] = $plan['revision'];
        $legacyPlan['submitted_by'] = $plan['submitted_by'];
        self::assertSame($legacyPlan, $plan);
    }

    public function testManagedPolicyRequiresFallbackAndAppliesEveryDimensionAndAdditionalVendorRule(): void
    {
        $body = $this->configuration();
        $body['managed'] = true;
        $body['rules'] = [];
        try {
            $this->validate($body);
            self::fail('Zapnutý režim vyžaduje výchozí cestu.');
        } catch (PurchaseApprovalException $exception) {
            self::assertSame('fallback_steps', $exception->details['field']);
        }

        $typeRule = $this->rule(91, null, 0, ['kind' => 'dimension_owner']);
        $typeRule['dimension_type_id'] = $this->type;
        $extra = $this->rule(92, null, 1000, ['kind' => 'user', 'id' => $this->ownerA]);
        $extra['additional'] = true;
        $extra['vendor_id'] = $this->vendor;
        $body['rules'] = [$typeRule, $extra];
        $body['fallback_steps'] = $extra['steps'];
        self::assertTrue($this->settings->save($this->supplier, $this->validate($body)));
        $plan = $this->planner->plan($this->supplier, $this->invoice);
        self::assertSame([], $plan['errors']);
        self::assertFalse($plan['fallback_used']);
        self::assertSame([91, 91, 92], array_column($plan['groups'], 'rule_id'));
        self::assertSame([0, 0, 1], array_column($plan['groups'], 'stage'));
    }

    public function testSimulatingAbsoluteCreditNoteUsesSameThresholdWithoutWritingAnything(): void
    {
        $current = $this->settings->get($this->supplier);
        $body = $this->configuration();
        $body['managed'] = true;
        $body['credit_note_amount'] = 'absolute';
        $extra = $this->rule(95, null, 1000, ['kind' => 'user', 'id' => $this->ownerB]);
        $extra['document_kind'] = 'credit_note';
        $extra['additional'] = true;
        $body['rules'] = [$extra];
        $body['fallback_steps'] = $extra['steps'];
        $configuration = $this->validate($body);
        $model = PurchaseApprovalWorkflowConfiguration::simulationModel([
            'document_kind' => 'credit_note', 'currency' => 'EUR', 'total_without_vat' => -40,
            'exchange_rate' => 25,
        ], [], []);
        $result = $this->planner->compare($this->supplier, $current, $configuration, null, $model);
        self::assertNull($result['current']);
        self::assertSame(-1000.0, $result['proposed']['amount_czk']);
        self::assertSame([null, 95], array_column($result['proposed']['groups'], 'rule_id'));
        $configuration['credit_note_amount'] = 'signed';
        $signed = $this->planner->compare($this->supplier, $current, $configuration, null, $model);
        self::assertSame([null], array_column($signed['proposed']['groups'], 'rule_id'));
        self::assertSame($current, $this->settings->get($this->supplier));
    }

    public function testSettingsAuditKeepsVersionsWhileHistoricalSimulationDoesNotWrite(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/purchase-approval-workflow/settings')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->admin, 'role' => 'admin'])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier);
        $settings = $this->configuration();
        $saved = $this->settingsAction->save($request->withParsedBody($settings), new Response());
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());

        $settings['managed'] = true;
        $settings['revision'] = 1;
        $settings['fallback_steps'] = $settings['rules'][2]['steps'];
        $sample = $this->settingsAction->simulate($request->withParsedBody([
            'configuration' => $settings, 'sample_size' => 1,
        ]), new Response());
        self::assertSame(200, $sample->getStatusCode(), (string) $sample->getBody());
        $report = json_decode((string) $sample->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->invoice, $report['results'][0]['invoice_id']);
        self::assertTrue($report['results'][0]['proposed']['managed']);
        self::assertFalse($report['results'][0]['current']['managed']);
        self::assertFalse($this->settings->get($this->supplier)['managed']);

        $other = (int) $this->db->pdo()->query('SELECT MAX(id) FROM supplier')->fetchColumn();
        if ($other !== $this->supplier) {
            $unauthorized = $this->settingsAction->simulate($request->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $other)
                ->withParsedBody(['configuration' => $this->settings->get($other), 'invoice_id' => $this->invoice]), new Response());
            self::assertSame(404, $unauthorized->getStatusCode());
        }

        $historyResponse = $this->settingsAction->history($request, new Response());
        $history = json_decode((string) $historyResponse->getBody(), true, flags: JSON_THROW_ON_ERROR)['history'];
        self::assertCount(1, $history);
        self::assertSame($this->admin, $history[0]['user_id']);
        self::assertSame(0, $history[0]['previous_configuration']['revision']);
        self::assertSame(1, $history[0]['configuration']['revision']);
    }

    private function configuration(): array
    {
        return $this->validate([
            'enabled' => true, 'revision' => 0,
            'groups' => [['id' => 1, 'name' => 'Finance', 'user_ids' => [$this->ownerB, $this->delegate]]],
            'delegations' => [[
                'user_id' => $this->ownerA, 'delegate_user_id' => $this->delegate,
                'from' => date('Y-m-d'), 'to' => date('Y-m-d'),
            ]],
            'rules' => [
                $this->rule(1, $this->dimensionA, 900, ['kind' => 'user', 'id' => $this->ownerB]),
                $this->rule(2, $this->dimensionA, 500, ['kind' => 'dimension_owner']),
                $this->rule(3, null, 1000, ['kind' => 'group', 'id' => 1]),
            ],
        ]);
    }

    private function validate(array $body): array
    {
        return PurchaseApprovalWorkflowConfiguration::validate(
            $body, $this->settings->approvers($this->supplier), $this->settings->dimensionValues($this->supplier),
            $this->settings->dimensionTypes($this->supplier), $this->settings->vendorIds($this->supplier, [$this->vendor]),
        );
    }

    private function rule(int $id, ?int $dimension, float $threshold, array $approver): array
    {
        return [
            'id' => $id, 'name' => "Pravidlo $id", 'dimension_value_id' => $dimension,
            'document_kind' => 'invoice', 'min_amount_czk' => $threshold,
            'steps' => [['name' => 'Schválení', 'mode' => 'all', 'approvers' => [$approver]]],
        ];
    }
}
