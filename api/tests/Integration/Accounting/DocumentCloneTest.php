<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\Cash\CashDocumentAction;
use MyInvoice\Action\Accounting\InternalDocumentAction;
use MyInvoice\Action\PurchaseInvoice\ClonePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\CreatePurchaseInvoiceAction;
use MyInvoice\Action\PurchaseInvoice\TransitionPurchaseInvoiceStatusAction;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\InternalDocumentService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class DocumentCloneTest extends BankPostingTestCase
{
    private const DATE = '2099-06-15';

    public function testInternalCloneOpensWithoutWritesAndCanBePostedAfterSaving(): void
    {
        $service = $this->container->get(InternalDocumentService::class);
        $source = $service->create($this->supplierId, [
            'kind' => 'other', 'title' => 'Syntetický interní doklad', 'document_date' => self::DATE,
            'lines' => [
                ['account_code' => '501', 'side' => 'debit', 'amount' => 100],
                ['account_code' => '395', 'side' => 'credit', 'amount' => 100],
            ],
            'document_links' => [['doc_type' => 'invoice', 'doc_id' => $this->saleInvoice('CL-TEST-1', $this->client('Syntetický kontakt'), 100)]],
        ], $this->userId);
        $posted = $service->post($this->supplierId, $source['id'], ['user_id' => $this->userId]);
        $action = $this->container->get(InternalDocumentAction::class);
        $count = $this->countForTenant('internal_documents');
        $clone = $this->callAction($action, 'clone', 'GET', 'admin', [], ['id' => (string) $source['id']]);
        self::assertSame(200, $clone['status'], json_encode($clone['body'], JSON_THROW_ON_ERROR));
        self::assertSame($count, $this->countForTenant('internal_documents'));
        self::assertSame(date('Y-m-d'), $clone['body']['document_date']);
        self::assertSame([], $clone['body']['document_links']);
        self::assertArrayNotHasKey('journal_entry_id', $clone['body']);

        $created = $this->callAction($action, 'create', 'POST', 'admin', [
            'document_date' => self::DATE, 'entry_date' => self::DATE, 'cloned_from_id' => $source['id'],
        ] + $clone['body']);
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_THROW_ON_ERROR));
        $draft = $created['body'];
        self::assertSame('draft', $draft['status']);
        self::assertNull($draft['document_no']);
        self::assertNull($draft['journal_entry_id']);
        $this->assertCloneAudit('internal_document.cloned', $draft['id'], $source['id']);
        $newPosting = $service->post($this->supplierId, $draft['id'], ['user_id' => $this->userId]);
        self::assertSame('posted', $newPosting['status']);
        self::assertNotSame($posted['document_no'], $newPosting['document_no']);
    }

    public function testCashCloneDropsInvoicePaymentAndDoesNotBookOrSendEetBeforePosting(): void
    {
        $register = $this->container->get(CashRegisterService::class)->create($this->supplierId, [
            'name' => 'Syntetická pokladna', 'currency_code' => 'CZK', 'account_code' => '211',
        ]);
        $sourceInvoice = $this->saleInvoice('CL-TEST-2', $this->client('Syntetický plátce'), 50);
        $cash = $this->container->get(CashDocumentService::class);
        $source = $cash->create($this->supplierId, [
            'register_id' => $register, 'doc_type' => 'in', 'purpose' => 'invoice_payment',
            'issue_date' => self::DATE, 'description' => 'Testovací úhrada', 'total_amount' => 50.0,
            'invoice_id' => $sourceInvoice, 'post' => false,
        ], $this->userId);
        $action = $this->container->get(CashDocumentAction::class);
        $count = $this->countForTenant('cash_documents');
        $clone = $this->callAction($action, 'clone', 'GET', 'admin', [], ['id' => (string) $source['id']]);
        self::assertSame(200, $clone['status'], json_encode($clone['body'], JSON_THROW_ON_ERROR));
        self::assertSame($count, $this->countForTenant('cash_documents'));
        self::assertSame(date('Y-m-d'), $clone['body']['issue_date']);
        self::assertSame('other', $clone['body']['purpose']);
        foreach (['doc_number', 'invoice_id', 'invoice_payment_id', 'journal_entry_id', 'fik', 'bkp', 'eet_device_id'] as $field) {
            self::assertArrayNotHasKey($field, $clone['body']);
        }
        $created = $this->callAction($action, 'create', 'POST', 'admin', [
            'issue_date' => self::DATE, 'tax_date' => self::DATE, 'counter_account_code' => '395',
            'post' => true, 'cloned_from_id' => $source['id'],
        ] + $clone['body']);
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_THROW_ON_ERROR));
        $draft = $created['body'];
        self::assertSame('draft', $draft['status']);
        self::assertNull($draft['journal_entry_id']);
        self::assertNull($draft['doc_number']);
        self::assertNull($cash->get($this->supplierId, $draft['id'])['invoice_id']);
        $alloc = $this->db->pdo()->prepare('SELECT COUNT(*) FROM payment_event_allocations WHERE supplier_id = ? AND cash_document_id = ?');
        $alloc->execute([$this->supplierId, $draft['id']]);
        self::assertSame(0, (int) $alloc->fetchColumn());
        $this->assertCloneAudit('cash_document.cloned', $draft['id'], $source['id']);
        self::assertGreaterThan(0, $cash->post($this->supplierId, $draft['id'], $this->userId)['journal_entry_id']);
    }

    public function testPurchaseClonePreservesGrossPricingAndDropsOriginalNumberAndPayments(): void
    {
        $repo = $this->container->get(PurchaseInvoiceRepository::class);
        $vendor = $this->client('Syntetický dodavatel');
        $source = $this->purchaseInvoice('CL-PF-ORIG', $vendor, 121.0);
        $pdo = $this->db->pdo();
        $rateId = (int) $pdo->query("SELECT id FROM vat_rates WHERE country = 'CZ' AND rate_percent = 21 ORDER BY id LIMIT 1")->fetchColumn();
        $pdo->prepare(
            "UPDATE purchase_invoices SET prices_include_vat = 1, payment_variable_symbol = '0000999999',
                payment_account_number = '1000000005', payment_bank_code = '0100',
                settled_outside_amount = 21, paid_amount_invoice_ccy = 100, status = 'paid'
              WHERE supplier_id = ? AND id = ?"
        )->execute([$this->supplierId, $source]);
        $repo->replaceItems($source, [[
            'description' => 'Syntetická položka', 'quantity' => 1.0, 'unit' => 'ks', 'unit_price_without_vat' => 121.0,
            'vat_rate_id' => $rateId, 'total_without_vat' => 100.0, 'total_vat' => 21.0, 'total_with_vat' => 121.0,
        ], [
            'item_kind' => 'text', 'description' => 'Dodatečný text', 'order_index' => 1,
        ]]);
        $action = $this->container->get(ClonePurchaseInvoiceAction::class);
        $count = $this->countForTenant('purchase_invoices');
        $clone = $this->callAction($action, '__invoke', 'GET', 'admin', [], ['id' => (string) $source]);
        self::assertSame(200, $clone['status'], json_encode($clone['body'], JSON_THROW_ON_ERROR));
        self::assertSame($count, $this->countForTenant('purchase_invoices'));
        self::assertSame('', $clone['body']['vendor_invoice_number']);
        self::assertSame('', $clone['body']['payment_variable_symbol']);
        self::assertNull($clone['body']['tax_date']);
        self::assertNull($clone['body']['received_at']);
        self::assertTrue($clone['body']['prices_include_vat']);
        self::assertSame('standard', $clone['body']['items'][0]['item_kind']);
        self::assertSame(['item_kind' => 'text', 'description' => 'Dodatečný text'], $clone['body']['items'][1]);
        foreach (['id', 'pdf_path', 'payment_account_number', 'left_to_pay', 'settled_outside_amount', 'paid_amount_invoice_ccy', 'bank_transaction_id'] as $field) {
            self::assertArrayNotHasKey($field, $clone['body']);
        }
        $created = $this->callAction($this->container->get(CreatePurchaseInvoiceAction::class), '__invoke', 'POST', 'admin', [
            'issue_date' => self::DATE, 'tax_date' => self::DATE, 'received_at' => self::DATE,
            'vendor_invoice_number' => 'CL-PF-NOVY', 'status' => 'received', 'cloned_from_id' => $source,
        ] + $clone['body']);
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_THROW_ON_ERROR));
        $id = (int) $created['body']['id'];
        $draft = $repo->find($id, $this->supplierId);
        self::assertSame('draft', $draft['status']);
        self::assertEqualsWithDelta(121, (float) $draft['total_with_vat'], 0.001);
        self::assertNull($draft['payment_variable_symbol']);
        self::assertEqualsWithDelta(0, (float) $draft['paid_amount'], 0.001);
        self::assertNull($draft['pdf_path']);
        $this->assertCloneAudit('purchase_invoice.cloned', $id, $source);
        $received = $this->callAction($this->container->get(TransitionPurchaseInvoiceStatusAction::class), '__invoke', 'POST', 'admin',
            ['target' => 'received'], ['id' => (string) $id]);
        self::assertSame(200, $received['status'], json_encode($received['body'], JSON_THROW_ON_ERROR));
        $stored = $repo->find($id, $this->supplierId);
        self::assertNotEmpty($stored['varsymbol']);
        $lines = $this->posting->buildFromPurchaseInvoice($this->supplierId, $id);
        $entry = $this->posting->postDocument($this->supplierId, 'purchase_invoice', $id, $lines, [
            'entry_date' => self::DATE, 'posted' => true, 'posted_by' => $this->userId,
        ]);
        self::assertGreaterThan(0, $entry);
        self::assertEqualsWithDelta(121, $this->linesByAccountCode($entry)['321']['credit'], 0.001);
    }

    public function testMissingSourcesAreRejectedByEveryCopyEndpoint(): void
    {
        foreach ([
            [InternalDocumentAction::class, 'clone'],
            [CashDocumentAction::class, 'clone'],
            [ClonePurchaseInvoiceAction::class, '__invoke'],
        ] as [$class, $method]) {
            $result = $this->callAction($this->container->get($class), $method, 'GET', 'admin', [], ['id' => '2147483647']);
            self::assertSame(404, $result['status']);
        }
    }

    private function countForTenant(string $table): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM {$table} WHERE supplier_id = ?");
        $stmt->execute([$this->supplierId]);
        return (int) $stmt->fetchColumn();
    }

    private function assertCloneAudit(string $action, int $id, int $source): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT payload FROM activity_log WHERE supplier_id = ? AND entity_id = ? AND action = ?');
        $stmt->execute([$this->supplierId, $id, $action]);
        $payload = $stmt->fetchColumn();
        self::assertIsString($payload);
        self::assertSame($source, json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['source_id']);
    }
}
