<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Historie dotazů AI asistenta. Konverzace vidí jen její autor v rámci firmy (stejně
 * jako cizí rozpracovaný dotaz by nikomu jinému nepatřil). U odpovědi se drží značky,
 * které návrhy už uživatel použil, aby po znovuotevření konverzace nešly zaúčtovat
 * nebo založit podruhé.
 */
final class AiAssistantHistoryService
{
    public const MAX_LIST = 100;
    public const CONTEXT_MESSAGES = 10;
    private const APPLIED_KINDS = ['journal_entry', 'other_item', 'internal_document', 'document'];
    private const PROPOSALS = [
        'journal_entry' => 'journal_entries',
        'other_item' => 'other_items',
        'internal_document' => 'internal_documents',
    ];

    public function __construct(private readonly Connection $db) {}

    /** Ověří, že konverzace patří uživateli; jinak 404 (cizí konverzace „neexistuje"). */
    public function assertOwned(int $supplierId, int $userId, int $conversationId): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM ai_assistant_conversations WHERE id = ? AND supplier_id = ? AND user_id = ?');
        $stmt->execute([$conversationId, $supplierId, $userId]);
        if (!$stmt->fetchColumn()) {
            throw new AccountingAssistantException('ai_assistant.conversation_not_found', 'Konverzace nebyla nalezena.', 404);
        }
    }

    public function lastContext(int $supplierId, int $userId, int $conversationId, ?AiAssistantHistoryScope $scope = null): ?array
    {
        $this->assertOwned($supplierId, $userId, $conversationId);
        $rows = $this->messages($supplierId, $conversationId, 2, $scope);
        $response = $rows[array_key_last($rows)]['response'] ?? null;
        return is_array($response['context'] ?? null) ? $response['context'] : null;
    }

    /**
     * Posledních několik zpráv konverzace jako kontext pro další dotaz.
     *
     * @return list<array{role:string, content:string}>
     */
    public function contextHistory(int $supplierId, int $userId, int $conversationId, ?AiAssistantHistoryScope $scope = null): array
    {
        $this->assertOwned($supplierId, $userId, $conversationId);
        $rows = $this->messages($supplierId, $conversationId, self::CONTEXT_MESSAGES, $scope, true);
        return array_map(static fn (array $r): array => [
            'role' => (string) $r['role'],
            'content' => mb_substr((string) $r['content'], 0, AccountingAssistantService::MAX_QUESTION_CHARS),
        ], $rows);
    }

    /**
     * Uloží dotaz a odpověď; bez konverzace založí novou s názvem podle dotazu.
     *
     * @param list<array<string,mixed>> $attachments  [{kind:'file', name} | {kind:'document', id}]
     * @param array<string,mixed>       $result       odpověď AccountingAssistantService::ask()
     * @return array{conversation_id:int, message_id:int}
     */
    public function record(
        int $supplierId,
        int $userId,
        ?int $conversationId,
        string $question,
        array $attachments,
        array $result,
        ?AiAssistantHistoryScope $scope = null,
        ?array $sourceDocumentVersions = null,
    ): array
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();
        try {
            if ($conversationId === null) {
                $title = trim((string) preg_replace('/\s+/u', ' ', $question));
                $title = mb_strlen($title) > 120 ? mb_substr($title, 0, 117) . '…' : $title;
                $pdo->prepare('INSERT INTO ai_assistant_conversations (supplier_id, user_id, title) VALUES (?,?,?)')
                    ->execute([$supplierId, $userId, $title !== '' ? $title : 'Dotaz']);
                $conversationId = (int) $pdo->lastInsertId();
            } else {
                $this->assertOwned($supplierId, $userId, $conversationId);
                $pdo->prepare('UPDATE ai_assistant_conversations SET updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                    ->execute([$conversationId]);
            }
            $insert = $pdo->prepare('INSERT INTO ai_assistant_messages
                (conversation_id, supplier_id, role, content, attachments_json, response_json, model, input_tokens, output_tokens)
                VALUES (?,?,?,?,?,?,?,?,?)');
            $insert->execute([$conversationId, $supplierId, 'user', $question,
                $attachments !== [] ? json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
                null, null, 0, 0]);
            $response = $result;
            unset($response['answer'], $response['usage'], $response['provider'], $response['model']);
            if ($scope !== null) {
                $response['_access'] = $scope->stamp;
            }
            if ($sourceDocumentVersions !== null) {
                $response['_source_document_versions'] = $sourceDocumentVersions;
            }
            $insert->execute([$conversationId, $supplierId, 'assistant', (string) ($result['answer'] ?? ''), null,
                json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                mb_substr((string) ($result['model'] ?? ''), 0, 100) ?: null,
                (int) ($result['usage']['input_tokens'] ?? 0), (int) ($result['usage']['output_tokens'] ?? 0)]);
            $messageId = (int) $pdo->lastInsertId();
            if ($ownTx) $pdo->commit();
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return ['conversation_id' => $conversationId, 'message_id' => $messageId];
    }

    /** @return list<array<string,mixed>> */
    public function list(int $supplierId, int $userId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT c.id, c.title, c.created_at, c.updated_at,
                (SELECT COUNT(*) FROM ai_assistant_messages m WHERE m.conversation_id = c.id AND m.role = \'user\') AS question_count
            FROM ai_assistant_conversations c
            WHERE c.supplier_id = ? AND c.user_id = ?
            ORDER BY c.updated_at DESC, c.id DESC LIMIT ' . self::MAX_LIST);
        $stmt->execute([$supplierId, $userId]);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'title' => (string) $r['title'],
            'created_at' => (string) $r['created_at'], 'updated_at' => (string) $r['updated_at'],
            'question_count' => (int) $r['question_count'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string,mixed> */
    public function get(int $supplierId, int $userId, int $conversationId, ?AiAssistantHistoryScope $scope = null): array
    {
        $this->assertOwned($supplierId, $userId, $conversationId);
        $conv = $this->db->pdo()->prepare('SELECT id, title, created_at, updated_at FROM ai_assistant_conversations WHERE id = ?');
        $conv->execute([$conversationId]);
        $row = $conv->fetch(PDO::FETCH_ASSOC);
        return [
            'id' => (int) $row['id'], 'title' => (string) $row['title'],
            'created_at' => (string) $row['created_at'], 'updated_at' => (string) $row['updated_at'],
            'messages' => $this->messages($supplierId, $conversationId, null, $scope),
        ];
    }

    private function messages(
        int $supplierId,
        int $conversationId,
        ?int $limit,
        ?AiAssistantHistoryScope $scope,
        bool $forModel = false,
    ): array {
        $stmt = $this->db->pdo()->prepare('SELECT id, role, content, attachments_json, response_json, applied_json, model, created_at
            FROM ai_assistant_messages WHERE conversation_id = ? AND supplier_id = ? ORDER BY id'
            . ($limit === null ? '' : ' DESC LIMIT ' . $limit));
        $stmt->execute([$conversationId, $supplierId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($limit !== null) {
            $rows = array_reverse($rows);
        }
        $messages = array_map(static fn (array $m): array => [
            'id' => (int) $m['id'],
            'role' => (string) $m['role'],
            'content' => (string) $m['content'],
            'attachments' => $m['attachments_json'] !== null ? json_decode((string) $m['attachments_json'], true) : [],
            'response' => $m['response_json'] !== null ? json_decode((string) $m['response_json'], true) : null,
            'applied' => array_intersect_key((array) json_decode((string) $m['applied_json'], true), array_flip(self::APPLIED_KINDS)),
            'model' => $m['model'],
            'created_at' => (string) $m['created_at'],
        ], $rows);
        if ($scope === null) {
            foreach ($messages as &$message) unset($message['response']['_access'], $message['response']['_source_document_versions']);
            return $messages;
        }
        $allDocuments = [];
        foreach ($messages as $message) {
            foreach (self::documentIds($message['attachments']) as $id) $allDocuments[$id] = $id;
            foreach ($message['applied']['document'] ?? [] as $id) $allDocuments[(int) $id] = (int) $id;
        }
        $visible = $scope->activeDocuments($supplierId, array_values($allDocuments));
        $out = [];
        $lastUser = null;
        $sourceDocumentIds = [];
        $legacySourceRestricted = false;
        foreach ($messages as $message) {
            if ($message['role'] === 'user') {
                $sourceDocumentIds = self::documentIds($message['attachments']);
                $message['attachments'] = array_values(array_filter($message['attachments'], static fn (array $attachment): bool =>
                    ($attachment['kind'] ?? '') !== 'document' || isset($visible[$attachment['id'] ?? 0])));
                if (!$forModel) $out[] = $message;
                $lastUser = $message;
                continue;
            }
            $response = (array) $message['response'];
            $legacy = !isset($response['_access']);
            $allowed = $scope->permits($response, $sourceDocumentIds, $visible);
            if ($legacy && !$allowed) $legacySourceRestricted = true;
            $restricted = !$allowed || ($legacy && $legacySourceRestricted);
            if ($forModel && ($legacy || $restricted || $sourceDocumentIds !== [] || AiAssistantHistoryScope::isDataBacked($response))) {
                if (!$restricted && $lastUser !== null) $out[] = $lastUser;
                continue;
            }
            if ($forModel && $lastUser !== null) $out[] = $lastUser;
            if ($restricted) {
                $message['content'] = 'Tato odpověď obsahuje podklady, ke kterým již nemáte přístup.';
                $message['response'] = null;
                $message['applied'] = [];
            } else {
                unset($message['response']['_access'], $message['response']['_source_document_versions']);
                if (isset($message['applied']['document'])) {
                    $message['applied']['document'] = array_filter($message['applied']['document'], static fn ($id): bool => isset($visible[$id]));
                }
            }
            $out[] = $message;
        }
        return $out;
    }

    private static function documentIds(array $attachments): array
    {
        $ids = [];
        foreach ($attachments as $attachment) {
            if (($attachment['kind'] ?? '') === 'document' && (int) ($attachment['id'] ?? 0) > 0) {
                $ids[] = (int) $attachment['id'];
            }
        }
        return $ids;
    }

    public function delete(int $supplierId, int $userId, int $conversationId): void
    {
        $this->assertOwned($supplierId, $userId, $conversationId);
        $this->db->pdo()->prepare('DELETE FROM ai_assistant_conversations WHERE id = ? AND supplier_id = ? AND user_id = ?')
            ->execute([$conversationId, $supplierId, $userId]);
    }

    public function proposal(
        int $supplierId,
        int $userId,
        int $messageId,
        string $kind,
        int $index,
        bool $lock = false,
        ?AiAssistantHistoryScope $scope = null,
    ): array {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare("SELECT m.conversation_id, m.response_json, m.applied_json FROM ai_assistant_messages m
            JOIN ai_assistant_conversations c ON c.id = m.conversation_id AND c.supplier_id = m.supplier_id
            WHERE m.id = ? AND m.supplier_id = ? AND c.user_id = ? AND m.role = 'assistant'"
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$messageId, $supplierId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $response = $row ? json_decode((string) $row['response_json'], true) : null;
        $proposal = $response[self::PROPOSALS[$kind] ?? ''][$index] ?? null;
        if (!is_array($proposal)) {
            throw new AccountingAssistantException('ai_assistant.proposal_not_found', 'Návrh nebyl nalezen.', 404);
        }

        $applied = (array) json_decode((string) $row['applied_json'], true);
        $stmt = $pdo->prepare("SELECT attachments_json FROM ai_assistant_messages
            WHERE conversation_id = ? AND supplier_id = ? AND id < ? AND role = 'user' ORDER BY id DESC LIMIT 1");
        $stmt->execute([(int) $row['conversation_id'], $supplierId, $messageId]);
        $original = self::documentIds((array) json_decode((string) $stmt->fetchColumn(), true));
        if ($scope !== null) {
            $visible = $scope->activeDocuments($supplierId, $original, $lock);
            if (!$scope->permits($response, $original, $visible)) {
                throw new AccountingAssistantException('forbidden', 'K podkladům návrhu již nemáte přístup.', 403);
            }
            $targetId = $applied[$kind][$index] ?? null;
            if ($targetId === null && isset($response['_source_document_versions'])) {
                $versions = (array) $response['_source_document_versions'];
                foreach ($original as $id) {
                    if (($versions[$id] ?? null) !== $visible[$id]) {
                        throw new AccountingAssistantException('ai_assistant.proposal_stale',
                            'Podkladový dokument se od vytvoření návrhu změnil. Požádejte o nový návrh.', 409);
                    }
                }
            }
        }
        $documentIds = [...$original, ...array_values((array) ($applied['document'] ?? []))];
        $documentIds = array_values(array_unique(array_filter(array_map('intval', $documentIds), static fn (int $id): bool => $id > 0)));
        sort($documentIds, SORT_NUMERIC);
        return [
            'proposal' => $proposal,
            'context' => $response['context'] ?? null,
            'target_id' => isset($applied[$kind][$index]) ? (int) $applied[$kind][$index] : null,
            'document_ids' => $documentIds,
            'application' => $applied['_applications'][$kind][$index] ?? null,
            'applied' => $applied,
        ];
    }

    public function saveProposalApplication(
        int $messageId,
        string $kind,
        int $index,
        int $targetId,
        array $applied,
        array $application,
    ): void {
        $applied[$kind][$index] = $targetId;
        $applied['_applications'][$kind][$index] = $application;
        $this->db->pdo()->prepare('UPDATE ai_assistant_messages SET applied_json = ? WHERE id = ?')
            ->execute([json_encode($applied, JSON_THROW_ON_ERROR), $messageId]);
    }

    /**
     * Poznamená u odpovědi použitý návrh (zaúčtovaný zápis, založená položka, nahraný soubor).
     *
     * @return array<string,array<string,int>> aktualizované značky {kind: {index: id}}
     */
    public function markApplied(int $supplierId, int $userId, int $messageId, string $kind, int $index, int $targetId): array
    {
        if (!in_array($kind, self::APPLIED_KINDS, true) || $index < 0 || $index > 200 || $targetId <= 0) {
            throw AccountingAssistantException::invalid('Neplatná značka použitého návrhu.');
        }
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT m.applied_json FROM ai_assistant_messages m
                JOIN ai_assistant_conversations c ON c.id = m.conversation_id
                WHERE m.id = ? AND m.supplier_id = ? AND c.user_id = ? AND m.role = 'assistant' FOR UPDATE");
            $stmt->execute([$messageId, $supplierId, $userId]);
            $raw = $stmt->fetchColumn();
            if ($raw === false) {
                throw new AccountingAssistantException('ai_assistant.conversation_not_found', 'Zpráva nebyla nalezena.', 404);
            }
            $applied = is_string($raw) ? (array) json_decode($raw, true) : [];
            $applied[$kind][(string) $index] ??= $targetId;
            $pdo->prepare('UPDATE ai_assistant_messages SET applied_json = ? WHERE id = ?')
                ->execute([json_encode($applied, JSON_THROW_ON_ERROR), $messageId]);
            if ($ownTx) $pdo->commit();
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return array_intersect_key($applied, array_flip(self::APPLIED_KINDS));
    }
}
