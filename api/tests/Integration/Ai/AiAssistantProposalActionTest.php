<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Ai;

use MyInvoice\Action\Accounting\AiAssistantProposalAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Ai\AiAssistantHistoryService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class AiAssistantProposalActionTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const PERMISSIONS = [
        'accounting' => 2, 'accounting.journal.write' => 2, 'accounting.journal.post' => 2, 'other_items' => 2, 'documents' => 1,
    ];
    private const DATE = '2099-03-01';
    private ContainerInterface $container;
    private PDO $pdo;
    private int $supplierId;
    private int $userId;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        $this->pdo->beginTransaction();
        $this->userId = (int) $this->pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        self::assertGreaterThan(0, $this->userId);
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $source);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $this->container->get(AccountingPeriodRepository::class)->create($this->supplierId, 2099, '2099-01-01', '2099-12-31');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if (isset($this->container)) {
            $this->container->get(Connection::class)->close();
        }
    }

    public function testCompoundJournalRetryFromAnotherTabCreatesOnlyOneEntry(): void
    {
        $dimensions = $this->container->get(DimensionService::class);
        $dimensions->setEnabled($this->supplierId, true);
        $type = $dimensions->createType($this->supplierId, ['code' => 'aiunit', 'name' => 'Středisko AI']);
        $value = $dimensions->createValue($this->supplierId, (int) $type['id'], ['code' => 'A', 'name' => 'Syntetické středisko']);
        $proposal = self::journal();
        $proposal['lines'][0]['dimensions'] = [(int) $type['id'] => (int) $value['id']];
        $args = $this->proposal('journal_entry', $proposal);
        $firstTab = $this->preview($args);
        $secondTab = $this->preview($args);
        self::assertSame($firstTab['revision'], $secondTab['revision']);
        $first = $this->send($args, $firstTab['revision'], 'post');
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $id = $this->body($first)['target_id'];
        $second = $this->send($args, $secondTab['revision'], 'post', extra: ['journal' => self::journal()]);
        self::assertSame(200, $second->getStatusCode(), (string) $second->getBody());
        self::assertTrue($this->body($second)['replayed']);
        self::assertSame($id, $this->body($second)['target_id']);
        self::assertSame(1, $this->countRows('journal_entries'));
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM journal_entry_line_dimensions d JOIN journal_entry_lines l ON l.id = d.line_id
            WHERE l.supplier_id = ? AND l.entry_id = ? AND d.dimension_value_id = ?');
        $stmt->execute([$this->supplierId, $id, (int) $value['id']]);
        self::assertSame(1, (int) $stmt->fetchColumn());
    }

    public function testSingleJournalUsesNativePairing(): void
    {
        $this->pdo->prepare("INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, ?, 'single')")
            ->execute([$this->supplierId, '2099-01-01']);
        $args = $this->proposal('journal_entry', self::journal());
        $result = $this->send($args, $this->preview($args)['revision'], 'post');
        self::assertSame(200, $result->getStatusCode(), (string) $result->getBody());
        $stmt = $this->pdo->prepare('SELECT DISTINCT pair_no FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ?');
        $stmt->execute([$this->supplierId, $this->body($result)['target_id']]);
        self::assertSame([1], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testRightsAndNewPeriodLockAreRecheckedWhenConfirmed(): void
    {
        $args = $this->proposal('journal_entry', self::journal());
        $revision = $this->preview($args)['revision'];
        $permissions = ['accounting' => 1];
        self::assertSame(403, $this->send($args, $revision, 'post', permissions: $permissions)->getStatusCode());
        self::assertSame(404, $this->action()->preview($this->request()->withAttribute(
            SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId + 100000,
        ), new Response(), $args)->getStatusCode());
        $this->pdo->prepare("UPDATE accounting_periods SET status = 'closed', row_version = row_version + 1 WHERE supplier_id = ?")
            ->execute([$this->supplierId]);
        $stale = $this->send($args, $revision, 'post');
        self::assertSame(409, $stale->getStatusCode(), (string) $stale->getBody());
        self::assertSame('ai_assistant.proposal_stale', $this->body($stale)['error']['code']);
        $closed = $this->preview($args);
        self::assertNotNull($closed['posting_problem']);
        self::assertGreaterThanOrEqual(400, $this->send($args, $closed['revision'], 'post')->getStatusCode());
        self::assertSame(0, $this->countRows('journal_entries'));
    }

    public function testNativeSourceContextBlocksFallbackManualPosting(): void
    {
        $args = $this->proposal('journal_entry', self::journal(), ['kind' => 'purchase_invoice', 'id' => 20]);
        $preview = $this->preview($args);
        self::assertTrue($preview['source_blocked']);
        $result = $this->send($args, $preview['revision'], 'post');
        self::assertSame(409, $result->getStatusCode());
        self::assertSame(0, $this->countRows('journal_entries'));
    }

    public function testDocumentReplacementRequiresNewConfirmationAndRetryKeepsOriginalJournal(): void
    {
        $repository = $this->container->get(DocumentRepository::class);
        $docId = $repository->insert([
            'supplier_id' => $this->supplierId, 'title' => 'Syntetická příloha', 'original_name' => 'synthetic.pdf',
            'filename' => 'synthetic.pdf', 'sha256' => str_repeat('a', 64), 'mime_type' => 'application/pdf',
            'size_bytes' => 10, 'doc_type' => 'other',
        ]);
        $args = $this->proposal('journal_entry', self::journal(), attachments: [['kind' => 'document', 'id' => $docId]]);
        $preview = $this->preview($args);
        self::assertSame(1, $preview['attachment_count']);
        $this->pdo->prepare('UPDATE documents SET sha256 = ? WHERE supplier_id = ? AND id = ?')
            ->execute([str_repeat('b', 64), $this->supplierId, $docId]);
        $stale = $this->send($args, $preview['revision'], 'post');
        self::assertSame(409, $stale->getStatusCode(), (string) $stale->getBody());
        self::assertSame('ai_assistant.proposal_stale', $this->body($stale)['error']['code']);
        $revised = $this->preview($args);
        $applied = $this->send($args, $revised['revision'], 'post');
        self::assertSame(200, $applied->getStatusCode(), (string) $applied->getBody());
        self::assertSame([$docId], $this->body($applied)['pending_attachment_ids']);
        $second = $this->send($args, $revised['revision'], 'post');
        self::assertSame($this->body($applied)['target_id'], $this->body($second)['target_id']);
        self::assertSame(1, $this->countRows('journal_entries'));
    }

    public function testInternalDocumentCanBePostedAndModeCannotCreateASecondTarget(): void
    {
        $args = $this->proposal('internal_document', self::journal() + [
            'title' => 'Interní přeúčtování', 'kind' => 'reclassification', 'document_date' => self::DATE, 'postable' => true,
        ]);
        $preview = $this->preview($args);
        $draftPermissions = ['accounting' => 1, 'accounting.journal.write' => 2];
        self::assertSame(403, $this->send($args, $preview['revision'], 'post', permissions: $draftPermissions)->getStatusCode());
        $post = $this->send($args, $preview['revision'], 'post');
        self::assertSame(200, $post->getStatusCode(), (string) $post->getBody());
        $again = $this->send($args, $preview['revision'], 'draft');
        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame($this->body($post)['target_id'], $this->body($again)['target_id']);
        self::assertSame('post', $this->body($again)['mode']);
        self::assertSame(1, $this->countRows('internal_documents'));
        self::assertSame(1, $this->countRows('journal_entries'));
    }

    public function testInstallmentFailureDoesNotLeaveOtherItemDraftOrMark(): void
    {
        $proposal = ['side' => 'payable', 'kind' => 'loan', 'title' => 'Syntetický úvěr', 'issued_on' => self::DATE,
            'due_on' => '2099-05-01', 'amount' => 100, 'currency' => 'EUR', 'exchange_rate' => 25,
            'installments_valid' => true, 'installments' => [
                ['due_on' => '2099-04-01', 'amount' => 40], ['due_on' => '2099-05-01', 'amount' => 50],
            ]];
        $args = $this->proposal('other_item', $proposal);
        $response = $this->send($args, $this->preview($args)['revision'], 'draft');
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('other_items.error.installment_total', $this->body($response)['error']['code']);
        self::assertSame(0, $this->countRows('other_items'));
        self::assertNull($this->preview($args)['target_id']);
    }

    private static function journal(): array
    {
        return ['entry_date' => self::DATE, 'description' => 'Přeúčtování', 'lines' => [
            ['account_code' => '501', 'side' => 'debit', 'amount' => 100],
            ['account_code' => '518', 'side' => 'credit', 'amount' => 100],
        ]];
    }

    private function proposal(string $kind, array $proposal, ?array $context = null, array $attachments = []): array
    {
        $key = ['journal_entry' => 'journal_entries', 'internal_document' => 'internal_documents', 'other_item' => 'other_items'][$kind];
        $record = $this->container->get(AiAssistantHistoryService::class)->record($this->supplierId, $this->userId, null,
            'Testovací návrh', $attachments, ['answer' => 'Návrh', $key => [$proposal], 'context' => $context]);
        return ['id' => $record['message_id'], 'kind' => $kind, 'index' => 0];
    }

    private function countRows(string $table): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM $table WHERE supplier_id = ?");
        $stmt->execute([$this->supplierId]);
        return (int) $stmt->fetchColumn();
    }

    private function preview(array $args): array
    {
        $response = $this->action()->preview($this->request(), new Response(), $args);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return $this->body($response);
    }

    private function send(array $args, string $revision, string $mode, array $permissions = self::PERMISSIONS, array $extra = []): ResponseInterface
    {
        return $this->action()->apply($this->request($permissions)->withParsedBody(['revision' => $revision, 'mode' => $mode] + $extra), new Response(), $args);
    }

    private function action(): AiAssistantProposalAction
    {
        return $this->container->get(AiAssistantProposalAction::class);
    }

    private function body(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function request(array $permissions = self::PERMISSIONS): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/accounting/ai-assistant/proposal')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new EffectiveRole(0, 'Test', 'staff', true, $permissions, 'custom'));
    }
}
