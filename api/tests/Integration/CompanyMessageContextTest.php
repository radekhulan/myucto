<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration;

use MyInvoice\Action\Document\CompanyMessageContextAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\CompanyMessageContextRepository;
use MyInvoice\Repository\DocumentRequestRepository;
use MyInvoice\Repository\PurchaseInvoiceSubmissionRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Document\CompanyMessageContext;
use MyInvoice\Service\Document\DocumentStorage;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class CompanyMessageContextTest extends TestCase
{
    private ContainerInterface $container;
    private PDO $pdo;
    private int $supplier;
    private int $otherSupplier;
    private int $userId;
    private ?string $storedPath = null;

    protected function setUp(): void
    {
        if (!is_file(Bootstrap::rootDir() . '/cfg.php') && !getenv('MYINVOICE_DB_NAME')) {
            self::markTestSkipped('Test vyžaduje izolovanou testovací databázi.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        $seedSupplier = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $this->userId = (int) $this->pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        self::assertGreaterThan(0, $seedSupplier);
        self::assertGreaterThan(0, $this->userId);
        $this->pdo->beginTransaction();
        $clone = $this->pdo->prepare(
            "INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
             SELECT ?, 'Testovací', 'Test', '11000', country_id, 'context@example.test', default_currency_id, default_vat_rate_id
             FROM supplier WHERE id = ?"
        );
        $clone->execute(['Test zpráv A', $seedSupplier]);
        $this->supplier = (int) $this->pdo->lastInsertId();
        $clone->execute(['Test zpráv B', $seedSupplier]);
        $this->otherSupplier = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if ($this->storedPath !== null && is_file($this->storedPath)) {
            unlink($this->storedPath);
        }
    }

    public function testTheTargetMustBelongToTheCompanyAndBeReadableOnBothSidesOfTheLink(): void
    {
        $requests = $this->container->get(DocumentRequestRepository::class);
        $id = $requests->create($this->supplier, ['description' => 'Podklady k platbě'], $this->userId);
        $context = $this->container->get(CompanyMessageContext::class);
        $staff = $this->request($this->supplier, ['documents.requests' => 1]);
        self::assertSame(
            ['kind' => 'document_request', 'target_id' => $id],
            $context->fromInput($staff, $this->supplier, ['context_type' => 'document_request', 'context_id' => (string) $id]),
        );

        $topicId = $this->topic();
        CompanyMessageContextRepository::link($this->pdo, $this->supplier, $topicId, 'document_request', $id);
        $action = $this->container->get(CompanyMessageContextAction::class);
        $args = ['id' => $topicId];
        $reverseArgs = ['kind' => 'document_request', 'targetId' => $id];

        $client = $this->request($this->supplier, ['documents.submit' => 1], true);
        $visible = $action->get($client, new Response(), $args);
        self::assertSame(['kind' => 'document_request', 'target_id' => $id], $this->data($visible)['context']);
        self::assertSame($topicId, $this->data($action->find($client, new Response(), $reverseArgs))['topic_id']);

        $messagesOnly = $this->request($this->supplier, [], true);
        self::assertNull($this->data($action->get($messagesOnly, new Response(), $args))['context']);
        self::assertSame(404, $action->find($messagesOnly, new Response(), $reverseArgs)->getStatusCode());

        $other = $this->request($this->otherSupplier, ['documents.requests' => 1]);
        self::assertNull($this->data($action->get($other, new Response(), $args))['context']);
        self::assertSame(404, $action->find($other, new Response(), $reverseArgs)->getStatusCode());
    }

    public function testSalesInvoiceContextKeepsTheSourcePermission(): void
    {
        $clientId = $this->contact();
        $this->pdo->prepare(
            "INSERT INTO invoices (supplier_id, client_id, issue_date, due_date, currency_id, created_by, varsymbol,
                                   payment_variable_symbol, supplier_snapshot, client_snapshot, total_with_vat)
             SELECT id, ?, '2026-11-18', '2026-12-02', default_currency_id, ?, 'FV-2026-123', '00007123',
                    JSON_OBJECT('company_name', 'Dodavatel při vystavení'), JSON_OBJECT('company_name', 'Původní odběratel'), 1200.00
             FROM supplier WHERE id = ?"
        )->execute([$clientId, $this->userId, $this->supplier]);
        $invoiceId = (int) $this->pdo->lastInsertId();
        $args = ['kind' => 'sales_invoice', 'targetId' => $invoiceId];
        $context = $this->container->get(CompanyMessageContextAction::class);
        $staff = $this->request($this->supplier, ['invoices' => 1]);
        $other = $this->request($this->otherSupplier, ['invoices' => 1]);
        $draft = $this->data($context->find($staff, new Response(), $args));
        self::assertNull($draft['topic_id']);
        self::assertSame([
            'number' => 'FV-2026-123', 'vendor_number' => null, 'payment_vs' => '00007123',
            'vendor_name' => 'Dodavatel při vystavení', 'customer_name' => 'Původní odběratel',
            'issue_date' => '2026-11-18', 'total' => '1200.00', 'currency' => 'CZK', 'has_original_pdf' => false,
        ], $draft['context']['invoice']);
        self::assertSame(404, $context->find($other, new Response(), $args)->getStatusCode());
        $reference = $this->container->get(CompanyMessageContext::class)->fromInput(
            $staff, $this->supplier, ['context_type' => 'sales_invoice', 'context_id' => (string) $invoiceId],
        );
        self::assertSame(['kind' => 'sales_invoice', 'target_id' => $invoiceId], $reference);
        $topicId = $this->topic();
        CompanyMessageContextRepository::link($this->pdo, $this->supplier, $topicId, $reference['kind'], $reference['target_id']);
        self::assertSame($topicId, $this->data($context->find($staff, new Response(), $args))['topic_id']);
        self::assertSame(
            $draft['context'],
            $this->data($context->get($this->request($this->supplier, ['invoices' => 1], true), new Response(), ['id' => $topicId]))['context'],
        );

        $client = $this->request($this->supplier, [], true);
        self::assertNull($this->data($context->get($client, new Response(), ['id' => $topicId]))['context']);
        self::assertSame(404, $context->find($client, new Response(), $args)->getStatusCode());
        self::assertNull($this->data($context->get($other, new Response(), ['id' => $topicId]))['context']);
    }

    public function testPurchaseInvoiceContextUsesThePaymentSymbolAndVendorSnapshot(): void
    {
        $vendorId = $this->contact();
        $this->pdo->prepare(
            "INSERT INTO purchase_invoices (supplier_id, vendor_id, varsymbol, vendor_invoice_number, payment_variable_symbol,
                                            issue_date, due_date, received_at, currency_id, created_by, vendor_snapshot, pdf_path,
                                            total_with_vat)
             SELECT id, ?, 'PF-123', 'Z-2026-045', '0', '2026-11-18', '2026-12-02', '2026-11-19', default_currency_id,
                    ?, JSON_OBJECT('company_name', 'Původní dodavatel'), 'test.pdf', 121.00
             FROM supplier WHERE id = ?"
        )->execute([$vendorId, $this->userId, $this->supplier]);
        $id = (int) $this->pdo->lastInsertId();
        $topicId = $this->topic();
        CompanyMessageContextRepository::link($this->pdo, $this->supplier, $topicId, 'purchase_invoice', $id);
        $action = $this->container->get(CompanyMessageContextAction::class);
        $client = $this->request($this->supplier, ['purchase_invoices' => 1], true);
        $reference = $this->data($action->get($client, new Response(), ['id' => $topicId]))['context'];
        self::assertSame('purchase_invoice', $reference['kind']);
        self::assertSame($id, $reference['target_id']);
        self::assertSame([
            'number' => 'PF-123', 'vendor_number' => 'Z-2026-045', 'payment_vs' => '0',
            'vendor_name' => 'Původní dodavatel', 'customer_name' => 'Test zpráv A',
            'issue_date' => '2026-11-18', 'total' => '121.00', 'currency' => 'CZK', 'has_original_pdf' => true,
        ], $reference['invoice']);
    }

    public function testClientAttachmentIntakeIsPermissionCheckedDeduplicatedAndCreatesOnlyStaging(): void
    {
        $requestId = $this->container->get(DocumentRequestRepository::class)->create(
            $this->supplier, ['description' => 'Podklady za období'], $this->userId,
        );
        $topicId = $this->topic();
        CompanyMessageContextRepository::link($this->pdo, $this->supplier, $topicId, 'document_request', $requestId);
        $attachment = "%PDF-1.4\n% synthetic topic " . bin2hex(random_bytes(16));
        $stmt = $this->pdo->prepare(
            "INSERT INTO company_messages (supplier_id, topic_id, author_type, body, attachment_name, attachment_content, is_internal, created_at)
             VALUES (?, ?, ?, '', 'ukazka.pdf', ?, ?, UTC_TIMESTAMP())"
        );
        $stmt->execute([$this->supplier, $topicId, 'client', $attachment, 0]);
        $messageId = (int) $this->pdo->lastInsertId();
        $stmt->execute([$this->supplier, $topicId, 'staff', $attachment, 1]);
        $internalId = (int) $this->pdo->lastInsertId();
        $action = $this->container->get(CompanyMessageContextAction::class);
        $args = ['id' => $topicId, 'messageId' => $messageId];

        $staff = $this->request($this->supplier, ['documents.inbox' => 2, 'documents.requests' => 2]);
        $other = $this->request($this->otherSupplier, ['documents.inbox' => 2, 'documents.requests' => 2]);
        self::assertSame(404, $action->intake($other, new Response(), $args)->getStatusCode());
        self::assertSame(403, $action->intake($this->request($this->supplier, []), new Response(), $args)->getStatusCode());
        self::assertSame(403, $action->intake($this->request($this->supplier, ['documents.inbox' => 2], true), new Response(), $args)->getStatusCode());
        self::assertSame(404, $action->intake($staff, new Response(), ['id' => $topicId, 'messageId' => $internalId])->getStatusCode());

        $first = $action->intake($staff, new Response(), $args);
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        $submissionId = $this->data($first)['submission_id'];
        $submission = $this->container->get(PurchaseInvoiceSubmissionRepository::class)->find($submissionId, $this->supplier);
        self::assertNotNull($submission);
        $this->storedPath = $this->container->get(DocumentStorage::class)->pathFor(
            $this->supplier, $submission['document_sha256'], $submission['document_filename'],
        );
        self::assertSame('submitted', $submission['status']);
        self::assertNull($submission['purchase_invoice_id']);

        $duplicate = $action->intake($staff, new Response(), $args);
        self::assertSame(200, $duplicate->getStatusCode());
        self::assertSame(['submission_id' => $submissionId, 'duplicate' => true], $this->data($duplicate));
        $request = $this->container->get(DocumentRequestRepository::class)->find($requestId, $this->supplier);
        self::assertSame('uploaded', $request['status']);
        self::assertSame($submissionId, (int) $request['submission_id']);
    }

    private function contact(): int
    {
        $this->pdo->prepare(
            "INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id)
             SELECT id, 'Protistrana', 'Testovací', 'Test', '11000', country_id, 'contact@example.test', default_currency_id
             FROM supplier WHERE id = ?"
        )->execute([$this->supplier]);
        return (int) $this->pdo->lastInsertId();
    }

    private function topic(): int
    {
        $this->pdo->prepare(
            "INSERT INTO company_message_topics (supplier_id, title, last_activity_at) VALUES (?, 'Téma k dokladu', UTC_TIMESTAMP())"
        )->execute([$this->supplier]);
        return (int) $this->pdo->lastInsertId();
    }

    private function request(int $supplierId, array $rights, bool $isClient = false): ServerRequestInterface
    {
        $role = new EffectiveRole(1, 'Test', $isClient ? 'client' : 'staff', true, ['documents.messages' => AccessLevel::WRITE->value] + $rights);
        return (new ServerRequestFactory())->createServerRequest('GET', '/api/document-messages')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute('auth.effective_role', $role);
    }

    private function data(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
