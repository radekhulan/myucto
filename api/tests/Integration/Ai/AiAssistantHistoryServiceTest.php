<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Ai;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\DocumentViewerContext;
use MyInvoice\Service\Ai\AccountingAssistantException;
use MyInvoice\Service\Ai\AiAssistantHistoryAccess;
use MyInvoice\Service\Ai\AiAssistantHistoryScope;
use MyInvoice\Service\Ai\AiAssistantHistoryService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

#[Group('integration')]
final class AiAssistantHistoryServiceTest extends TestCase
{
    private PDO $pdo;
    private AiAssistantHistoryService $history;
    private DocumentRepository $documents;
    private int $supplierId;
    private int $userId;
    private int $otherUserId;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php missing');
        }
        $c = Bootstrap::buildContainer();
        $this->pdo = $c->get(Connection::class)->pdo();
        $this->history = $c->get(AiAssistantHistoryService::class);
        $this->documents = $c->get(DocumentRepository::class);
        $this->pdo->beginTransaction();
        $this->supplierId = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        if ($this->supplierId <= 0) {
            $this->markTestSkipped('Chybí firma.');
        }
        $insert = $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role_id, locale, is_active)
            VALUES (?, 'disabled-test-password', 'Synthetic AI history user', NULL, 'cs', 1)");
        $ids = [];
        foreach (['a', 'b'] as $suffix) {
            $insert->execute(['ai-history-' . $suffix . '-' . bin2hex(random_bytes(4)) . '@example.invalid']);
            $ids[] = (int) $this->pdo->lastInsertId();
        }
        [$this->userId, $this->otherUserId] = $ids;
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /** @return array<string,mixed> */
    private static function aiResult(string $answer): array
    {
        return [
            'answer' => $answer, 'other_items' => [], 'journal_entries' => [['entry_date' => '2026-03-01', 'lines' => []]],
            'document_suggestions' => [], 'warnings' => [], 'provider' => 'anthropic', 'model' => 'claude-test',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ];
    }

    public function testConversationIsRecordedListedAndUsedAsContext(): void
    {
        $first = $this->history->record($this->supplierId, $this->userId, null, 'Jak zaúčtovat upsaný kapitál?',
            [['kind' => 'file', 'name' => 'zapis.pdf']], self::aiResult('353/411'));
        $second = $this->history->record($this->supplierId, $this->userId, $first['conversation_id'], 'A splacení?', [], self::aiResult('211/353'));

        self::assertSame($first['conversation_id'], $second['conversation_id']);
        $list = $this->history->list($this->supplierId, $this->userId);
        self::assertSame('Jak zaúčtovat upsaný kapitál?', $list[0]['title']);
        self::assertSame(2, $list[0]['question_count']);

        $conv = $this->history->get($this->supplierId, $this->userId, $first['conversation_id']);
        self::assertCount(4, $conv['messages']);
        self::assertSame([['kind' => 'file', 'name' => 'zapis.pdf']], $conv['messages'][0]['attachments']);
        self::assertSame('353/411', $conv['messages'][1]['content']);
        self::assertArrayNotHasKey('usage', $conv['messages'][1]['response']);
        self::assertSame('2026-03-01', $conv['messages'][1]['response']['journal_entries'][0]['entry_date']);

        $context = $this->history->contextHistory($this->supplierId, $this->userId, $first['conversation_id']);
        self::assertSame(['user', 'assistant', 'user', 'assistant'], array_column($context, 'role'));
    }

    /** Cizí konverzace „neexistuje": ani čtení, ani pokračování, ani mazání či značky. */
    public function testConversationIsPrivateToItsAuthor(): void
    {
        $own = $this->history->record($this->supplierId, $this->userId, null, 'Soukromý dotaz', [], self::aiResult('x'));
        self::assertSame([], array_filter($this->history->list($this->supplierId, $this->otherUserId),
            fn (array $c): bool => $c['id'] === $own['conversation_id']));
        foreach ([
            fn () => $this->history->get($this->supplierId, $this->otherUserId, $own['conversation_id']),
            fn () => $this->history->record($this->supplierId, $this->otherUserId, $own['conversation_id'], 'cizí', [], self::aiResult('y')),
            fn () => $this->history->delete($this->supplierId, $this->otherUserId, $own['conversation_id']),
            fn () => $this->history->markApplied($this->supplierId, $this->otherUserId, $own['message_id'], 'journal_entry', 0, 5),
            fn () => $this->history->get($this->supplierId + 100000, $this->userId, $own['conversation_id']),
        ] as $call) {
            try {
                $call();
                self::fail('Cizí konverzace musí být nedostupná.');
            } catch (AccountingAssistantException $e) {
                self::assertSame(404, $e->httpStatus);
            }
        }
    }

    public function testAppliedProposalsAreRememberedAndDeleteRemovesConversation(): void
    {
        $rec = $this->history->record($this->supplierId, $this->userId, null, 'Dotaz', [], self::aiResult('a'));
        $this->history->markApplied($this->supplierId, $this->userId, $rec['message_id'], 'journal_entry', 0, 77);
        $applied = $this->history->markApplied($this->supplierId, $this->userId, $rec['message_id'], 'other_item', 1, 88);
        self::assertSame(['journal_entry' => ['0' => 77], 'other_item' => ['1' => 88]], $applied);
        self::assertSame($applied, $this->history->get($this->supplierId, $this->userId, $rec['conversation_id'])['messages'][1]['applied']);

        $this->history->delete($this->supplierId, $this->userId, $rec['conversation_id']);
        $left = $this->pdo->prepare('SELECT COUNT(*) FROM ai_assistant_messages WHERE conversation_id = ?');
        $left->execute([$rec['conversation_id']]);
        self::assertSame(0, (int) $left->fetchColumn());
    }

    public function testRevokedToolPermissionRedactsHistoryAndBlocksStoredProposal(): void
    {
        $allowed = $this->scope('allowed', ['get_invoice']);
        $restricted = $this->scope('restricted', []);
        $manual = $this->history->record($this->supplierId, $this->userId, null, 'Kde je deník?', [],
            self::aiResult('Postup z manuálu'), $allowed);
        $invoice = $this->history->record($this->supplierId, $this->userId, $manual['conversation_id'], 'Jaká je částka?', [], [
            'context' => ['kind' => 'invoice', 'id' => 999],
            'verified' => [['label' => 'Celkem', 'value' => '199 Kč']],
            'tool_calls' => [['kind' => 'data', 'tool' => 'get_invoice', 'status' => 'ok']],
        ] + self::aiResult('Faktura je na 199 Kč.'), $allowed);

        $before = $this->history->get($this->supplierId, $this->userId, $invoice['conversation_id'], $allowed);
        self::assertSame('Faktura je na 199 Kč.', $before['messages'][3]['content']);
        self::assertArrayNotHasKey('_access', $before['messages'][3]['response']);
        $input = $this->history->contextHistory($this->supplierId, $this->userId, $invoice['conversation_id'], $allowed);
        self::assertSame(['Kde je deník?', 'Postup z manuálu', 'Jaká je částka?'], array_column($input, 'content'));
        $after = $this->history->get($this->supplierId, $this->userId, $invoice['conversation_id'], $restricted);
        self::assertSame('Postup z manuálu', $after['messages'][1]['content']);
        self::assertStringNotContainsString('199 Kč', $after['messages'][3]['content']);
        self::assertNull($after['messages'][3]['response']);
        self::assertNull($this->history->lastContext($this->supplierId, $this->userId, $invoice['conversation_id'], $restricted));
        self::assertSame(['Kde je deník?', 'Postup z manuálu'], array_column(
            $this->history->contextHistory($this->supplierId, $this->userId, $invoice['conversation_id'], $restricted), 'content'));

        $this->expectException(AccountingAssistantException::class);
        $this->history->proposal($this->supplierId, $this->userId, $invoice['message_id'], 'journal_entry', 0, false, $restricted);
    }

    public function testDmsVisibilityChangesRemoveAttachmentAndItsDerivedText(): void
    {
        $documentId = $this->documents->insert([
            'supplier_id' => $this->supplierId, 'title' => 'Syntetická příloha', 'original_name' => 'scope.pdf',
            'filename' => 'scope.pdf', 'sha256' => str_repeat('a', 64), 'mime_type' => 'application/pdf', 'size_bytes' => 10,
            'doc_type' => 'other', 'scope' => 'user', 'owner_user_id' => $this->userId,
        ]);
        $scope = $this->scope('allowed', []);
        $record = $this->history->record($this->supplierId, $this->userId, null, 'Co znamená příloha?',
            [['kind' => 'document', 'id' => $documentId]], self::aiResult('Citlivý obsah přílohy.'), $scope);
        self::assertSame('Citlivý obsah přílohy.', $this->history->get($this->supplierId, $this->userId, $record['conversation_id'], $scope)['messages'][1]['content']);
        $this->pdo->prepare('UPDATE documents SET owner_user_id = ? WHERE id = ? AND supplier_id = ?')
            ->execute([$this->otherUserId, $documentId, $this->supplierId]);
        $result = $this->history->get($this->supplierId, $this->userId, $record['conversation_id'], $scope);
        self::assertSame([], $result['messages'][0]['attachments']);
        self::assertNull($result['messages'][1]['response']);
        self::assertSame([], $this->history->contextHistory($this->supplierId, $this->userId, $record['conversation_id'], $scope));
    }

    public function testNativePreviewUsesItsPublishedToolPermissionAndIgnoresFailedOptionalTool(): void
    {
        $allowed = $this->scope('allowed', ['income_tax_analysis']);
        $data = self::aiResult('Náhled daně') + ['tool_calls' => [
            ['kind' => 'data', 'tool' => 'income_tax_preview_read_only', 'status' => 'ok'],
            ['kind' => 'data', 'tool' => 'get_invoice', 'status' => 'error'],
        ]];
        $record = $this->history->record($this->supplierId, $this->userId, null, 'Jak vychází náhled?', [], $data, $allowed);
        $saved = $this->history->get($this->supplierId, $this->userId, $record['conversation_id'], $allowed);
        self::assertSame('Náhled daně', $saved['messages'][1]['content']);
        $denied = $this->scope('allowed', []);
        $saved = $this->history->get($this->supplierId, $this->userId, $record['conversation_id'], $denied);
        self::assertNull($saved['messages'][1]['response']);
    }

    public function testSuperadminSessionRetainsPermittedAccountingData(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/accounting/ai-assistant/conversations/1')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'is_superadmin' => true])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId);
        $factory = Bootstrap::buildContainer()->get(AiAssistantHistoryAccess::class);
        $scope = $factory->forRequest($request);
        $data = ['_access' => $scope->stamp, 'tool_calls' => [['kind' => 'data', 'tool' => 'get_invoice', 'status' => 'ok']]];
        self::assertTrue($scope->permits($data, [], []));
        self::assertFalse($factory->forRequest($request->withAttribute(AuthMiddleware::ATTR_METHOD, 'api_token'))->permits($data, [], []));
    }

    public function testSourceVersionFromQuestionRejectsChangedDocumentEvenBeforeFirstPreview(): void
    {
        $sha = str_repeat('a', 64);
        $documentId = $this->documents->insert([
            'supplier_id' => $this->supplierId, 'title' => 'Syntetický podklad', 'original_name' => 'version.pdf',
            'filename' => 'version.pdf', 'sha256' => $sha, 'mime_type' => 'application/pdf', 'size_bytes' => 10, 'doc_type' => 'other',
        ]);
        $scope = $this->scope('allowed', []);
        $record = $this->history->record($this->supplierId, $this->userId, null, 'Navrhni ruční zápis.',
            [['kind' => 'document', 'id' => $documentId]], self::aiResult('Návrh'), $scope, [$documentId => $sha]);
        $before = $this->history->proposal($this->supplierId, $this->userId, $record['message_id'], 'journal_entry', 0, false, $scope);
        self::assertSame([$documentId], $before['document_ids']);
        $history = $this->history->get($this->supplierId, $this->userId, $record['conversation_id'], $scope);
        self::assertArrayNotHasKey('_source_document_versions', $history['messages'][1]['response']);
        $this->pdo->prepare('UPDATE documents SET sha256 = ? WHERE id = ? AND supplier_id = ?')
            ->execute([str_repeat('b', 64), $documentId, $this->supplierId]);
        try {
            $this->history->proposal($this->supplierId, $this->userId, $record['message_id'], 'journal_entry', 0, false, $scope);
            self::fail('Změněná verze podkladu musí návrh zneplatnit.');
        } catch (AccountingAssistantException $error) {
            self::assertSame(409, $error->httpStatus);
            self::assertSame('ai_assistant.proposal_stale', $error->errorCode);
        }
    }

    private function scope(string $stamp, array $tools): AiAssistantHistoryScope
    {
        return new AiAssistantHistoryScope($this->documents, DocumentViewerContext::forUser($this->userId), true, $stamp, true, $tools);
    }
}
