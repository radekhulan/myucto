<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\PurchaseInvoice;

use MyInvoice\Action\PurchaseInvoice\Approval\PurchaseRecurringContractAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseRecurringContract;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class PurchaseRecurringContractTest extends TestCase
{
    private Connection $db;
    private PurchaseRecurringContract $service;
    private PurchaseRecurringContractAction $action;
    private PurchaseInvoiceRepository $invoices;
    private int $supplier;
    private int $vendor;
    private int $actor;
    private int $currency;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) self::markTestSkipped('Vyžaduje testovací databázi.');
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->service = $container->get(PurchaseRecurringContract::class);
        $this->action = $container->get(PurchaseRecurringContractAction::class);
        $this->invoices = $container->get(PurchaseInvoiceRepository::class);
        $pdo = $this->db->pdo();
        $fixture = $pdo->query('SELECT id, country_id, default_currency_id FROM supplier ORDER BY id LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($fixture);
        $this->supplier = (int) $fixture['id'];
        $this->currency = (int) $fixture['default_currency_id'];
        $this->actor = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $pdo->beginTransaction();
        $pdo->prepare(
            "INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, 'Smluvní fixture', 'Testovací 1', 'Praha', '11000', ?, 'contract-fixture@example.invalid', 'cs', ?, 0, 1)"
        )->execute([$this->supplier, $fixture['country_id'], $this->currency]);
        $this->vendor = (int) $pdo->lastInsertId();
        $this->enable(true);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testAssignedPeriodTotalsAccountsDuplicatesAndAuditedExceptionAreReevaluated(): void
    {
        $invoice = $this->invoice('SML-1', '2098-01-05', 60, '1000000005');
        $peer = $this->invoice('SML-2', '2098-03-05', 60, '1000000006');
        $data = $this->service->savePolicy($this->supplier, $invoice, $this->actor, $this->policy('SVC-42'));
        $id = $data['saved_policy_id'];
        self::assertNull($data['selected_policy'], 'Smlouva s referencí se sama nepřiřazuje.');
        $data = $this->service->assign($this->supplier, $invoice, $this->actor, [
            'policy_id' => $id, 'period_date' => '2098-01-17', 'reason' => 'Lednové plnění',
        ]);
        self::assertSame('clear', $data['check']['status']);
        self::assertSame('2098-01-01', $data['check']['period_start']);
        self::assertSame('2098-02-01', $data['check']['period_end_exclusive']);
        $data = $this->service->assign($this->supplier, $peer, $this->actor, [
            'policy_id' => $id, 'period_date' => '2098-01-31', 'reason' => 'Pozdní lednové vyúčtování',
        ]);
        self::assertEquals(120, $data['check']['period_total']);
        self::assertContains('period_limit_exceeded', $data['check']['issues']);
        self::assertContains('account_changed', $data['check']['issues']);
        self::assertSame([$invoice], array_column($data['check']['possible_duplicates'], 'id'));
        $fingerprint = $data['check']['fingerprint'];
        $this->assertError('invalid_recurring_contract', fn () =>
            $this->service->exception($this->supplier, $peer, $this->actor, ['fingerprint' => $fingerprint, 'reason' => ' ']));
        $decision = $this->service->exception($this->supplier, $peer, $this->actor, [
            'fingerprint' => $fingerprint, 'reason' => 'Výjimečné lednové doplnění smlouvy.',
        ]);
        self::assertTrue($decision['check']['exception_active']);
        self::assertSame('exception_recorded', $decision['history'][0]['event']);
        self::assertSame('Výjimečné lednové doplnění smlouvy.', $decision['history'][0]['reason']);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET total_with_vat = 70 WHERE supplier_id = ? AND id = ?')
            ->execute([$this->supplier, $invoice]);
        self::assertFalse($this->service->read($this->supplier, $peer)['check']['exception_active']);
        $this->assertError('recurring_contract_stale', fn () =>
            $this->service->exception($this->supplier, $peer, $this->actor, ['fingerprint' => $fingerprint, 'reason' => 'Zastaralý výsledek']));
        self::assertSame('draft', $this->service->read($this->supplier, $peer)['invoice_status']);
    }

    public function testDefaultPolicyIsManagedStaffOnlyAndStateChangesRequireCurrentRevisionAndReason(): void
    {
        $invoice = $this->invoice('OUT-1', '2098-04-04', 51, '1000000005');
        $policy = $this->policy('') + ['valid_to' => '2098-03-31'];
        $data = $this->service->savePolicy($this->supplier, $invoice, $this->actor, $policy);
        $id = $data['selected_policy']['id'];
        self::assertContains('period_outside_contract', $data['check']['issues']);
        $this->assertError('invalid_recurring_contract', fn () =>
            $this->service->state($this->supplier, $invoice, $id, $this->actor, ['active' => false, 'revision' => 1, 'reason' => '']));
        $paused = $this->service->state($this->supplier, $invoice, $id, $this->actor, [
            'active' => false, 'revision' => 1, 'reason' => 'Ověřuje se rozsah smlouvy',
        ]);
        self::assertSame('paused', $paused['check']['status']);
        self::assertSame('policy_paused', $paused['history'][0]['event']);
        $this->assertError('recurring_contract_stale', fn () =>
            $this->service->state($this->supplier, $invoice, $id, $this->actor, ['active' => true, 'revision' => 1, 'reason' => 'Oprava']));
        $resumed = $this->service->state($this->supplier, $invoice, $id, $this->actor, [
            'active' => true, 'revision' => 2, 'reason' => 'Ukončena revize smlouvy',
        ]);
        self::assertSame('review', $resumed['check']['status']);
        $this->assertError('recurring_contract_duplicate_scope', fn () => $this->service->savePolicy($this->supplier, $invoice, $this->actor, $policy));
        $role = new EffectiveRole(1, 'Účetní bez správy smluv', 'staff', true, ['purchase_invoices' => 2]);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/purchase-invoices/' . $invoice . '/recurring-contract')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)->withAttribute('auth.effective_role', $role);
        $read = $this->action->get($request, new Response(), ['id' => $invoice]);
        self::assertSame(200, $read->getStatusCode(), (string) $read->getBody());
        self::assertFalse(json_decode((string) $read->getBody(), true, flags: JSON_THROW_ON_ERROR)['can_manage']);
        $write = $this->action->savePolicy($request->withMethod('POST')->withParsedBody($policy), new Response(), ['id' => $invoice]);
        self::assertSame(403, $write->getStatusCode());
        $this->enable(false);
        $this->assertError('recurring_contract_disabled', fn () => $this->service->read($this->supplier, $invoice));
    }

    private function enable(bool $enabled): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_approval_workflow_settings (supplier_id, enabled, revision, configuration) VALUES (?, 1, 1, ?)
             ON DUPLICATE KEY UPDATE configuration = VALUES(configuration)'
        )->execute([$this->supplier, json_encode(['managed' => $enabled], JSON_THROW_ON_ERROR)]);
    }

    private function invoice(string $number, string $date, int $amount, string $account): int
    {
        $id = $this->invoices->createDraft([
            'vendor_id' => $this->vendor, 'vendor_invoice_number' => $number, 'document_kind' => 'invoice',
            'issue_date' => $date, 'tax_date' => $date, 'due_date' => $date, 'currency_id' => $this->currency,
            'payment' => ['account_number' => $account, 'bank_code' => '0100'],
        ], $this->actor, $this->supplier);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET total_with_vat = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$amount, $this->supplier, $id]);
        return $id;
    }

    private function policy(string $reference): array
    {
        return [
            'name' => 'Pravidelný servis', 'contract_reference' => $reference, 'period_unit' => 'month',
            'valid_from' => '2098-01-01', 'amount_min' => '25.00', 'amount_max' => '100.00', 'period_limit' => '100.00',
            'prevent_duplicates' => true, 'account_mode' => 'capture',
        ];
    }

    private function assertError(string $code, callable $call): void
    {
        try {
            $call();
            self::fail("Očekávána chyba $code.");
        } catch (PurchaseApprovalException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }
}
