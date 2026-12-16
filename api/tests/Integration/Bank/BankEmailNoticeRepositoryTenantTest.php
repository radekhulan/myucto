<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Bootstrap;
use MyInvoice\Action\Bank\BankEmailNoticeAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\BankEmailNoticeRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Bank\EmailNotice\ParsedBankEmailNotice;
use MyInvoice\Service\Bank\StatementMatcher;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class BankEmailNoticeRepositoryTenantTest extends TestCase
{
    private const ACCOUNT = '9990562299';

    private Connection $db;
    private BankEmailNoticeRepository $repository;
    private StatementMatcher $matcher;
    private int $supplierId = 0;
    private int $otherSupplierId = 0;
    /** @var list<int> */
    private array $createdProcessedMessages = [];

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->repository = $container->get(BankEmailNoticeRepository::class);
            $this->matcher = $container->get(StatementMatcher::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $this->supplierId = (int) ($this->db->pdo()->query(
            'SELECT id FROM supplier ORDER BY id LIMIT 1'
        )->fetchColumn() ?: 0);
        if ($this->supplierId === 0) {
            $this->markTestSkipped('Chybí supplier v DB.');
        }
        $this->cleanupStatements();
        $this->otherSupplierId = $this->cloneSupplier();
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        foreach ($this->createdProcessedMessages as $messageId) {
            $this->db->pdo()->prepare('DELETE FROM bank_email_processed_messages WHERE id = ?')
                ->execute([$messageId]);
        }
        $this->cleanupStatements();
        if ($this->otherSupplierId > 0) {
            $this->db->pdo()->prepare('DELETE FROM supplier WHERE id = ?')->execute([$this->otherSupplierId]);
        }
        $this->db->close();
    }

    public function testMonthlyStatementAndNoticeDedupeAreTenantScoped(): void
    {
        $notice = new ParsedBankEmailNotice(
            variableSymbol: '2099071401',
            amount: 123.45,
            currency: 'CZK',
            postedAt: '2099-07-14',
            recipientAccount: self::ACCOUNT . '/0100',
            counterpartyAccount: '1000000005',
            counterpartyBank: '0100',
            counterpartyName: 'Syntetická protistrana',
            message: 'Tenant scope test',
        );
        $sourceRef = 'imap-1:<shared-message@example.test>';

        $first = $this->repository->createTransactionFromNotice(
            $this->supplierId,
            $notice,
            $sourceRef,
            0.05,
            $this->matcher,
            'CZK',
        );
        $second = $this->repository->createTransactionFromNotice(
            $this->otherSupplierId,
            $notice,
            $sourceRef,
            0.05,
            $this->matcher,
            'CZK',
        );

        self::assertNotSame($first['statement_id'], $second['statement_id']);
        self::assertNotSame($first['transaction_id'], $second['transaction_id']);

        $statements = $this->db->pdo()->query(
            "SELECT supplier_id, file_hash, source_ref
               FROM bank_statements
              WHERE source = 'email_notice' AND account_number = '" . self::ACCOUNT . "'
              ORDER BY supplier_id"
        )->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $statements);
        self::assertSame([$this->supplierId, $this->otherSupplierId], array_map(
            static fn (array $row): int => (int) $row['supplier_id'],
            $statements,
        ));
        self::assertNotSame($statements[0]['file_hash'], $statements[1]['file_hash']);
        self::assertStringContainsString((string) $this->supplierId, (string) $statements[0]['source_ref']);
        self::assertStringContainsString((string) $this->otherSupplierId, (string) $statements[1]['source_ref']);

        $transactions = $this->db->pdo()->query(
            "SELECT bs.supplier_id, bt.source_ref
               FROM bank_transactions bt
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bt.source = 'email_notice' AND bs.account_number = '" . self::ACCOUNT . "'
              ORDER BY bs.supplier_id"
        )->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $transactions);
        self::assertStringStartsWith('supplier-' . $this->supplierId . ':', (string) $transactions[0]['source_ref']);
        self::assertStringStartsWith('supplier-' . $this->otherSupplierId . ':', (string) $transactions[1]['source_ref']);
        self::assertNotSame($transactions[0]['source_ref'], $transactions[1]['source_ref']);

        $duplicate = $this->repository->createTransactionFromNotice(
            $this->supplierId,
            $notice,
            $sourceRef,
            0.05,
            $this->matcher,
            'CZK',
        );
        self::assertSame($first['statement_id'], $duplicate['statement_id']);
        self::assertSame($first['transaction_id'], $duplicate['transaction_id']);
    }

    public function testMatchedTransactionKeepsPostprocessErrorOnlyAsWarning(): void
    {
        $notice = new ParsedBankEmailNotice(
            variableSymbol: '2099071402',
            amount: 456.78,
            currency: 'CZK',
            postedAt: '2099-07-14',
            recipientAccount: self::ACCOUNT . '/0100',
            counterpartyAccount: '1000000005',
            counterpartyBank: '0100',
            counterpartyName: 'Syntetická protistrana',
            message: 'Postprocess status test',
        );
        $created = $this->repository->createTransactionFromNotice(
            $this->supplierId,
            $notice,
            'imap-1:<postprocess-status@example.test>',
            0.05,
            $this->matcher,
            'CZK',
        );
        $this->db->pdo()->prepare('UPDATE bank_transactions SET match_status = ? WHERE id = ?')
            ->execute(['manual', $created['transaction_id']]);

        $messageId = $this->repository->recordMessage([
            'supplier_id' => $this->supplierId,
            'imap_account_id' => null,
            'fallback_hash' => hash('sha256', 'postprocess-status-' . random_bytes(8)),
            'status' => 'postprocess_failed',
            'bank_statement_id' => $created['statement_id'],
            'bank_transaction_id' => $created['transaction_id'],
            'error_message' => 'no headers found',
        ]);
        $this->createdProcessedMessages[] = $messageId;

        $rows = $this->repository->processedMessages($this->supplierId, 500);
        $row = array_values(array_filter(
            $rows,
            static fn (array $item): bool => (int) $item['id'] === $messageId,
        ))[0] ?? null;

        self::assertNotNull($row);
        self::assertSame('postprocess_failed', $row['status']);
        self::assertSame('processed_success', $row['effective_status']);
        self::assertTrue($row['matched']);
        self::assertSame('no headers found', $row['error_message']);
    }

    public function testPreviewIsEncryptedScopedAndNeverIncludedInTheList(): void
    {
        $body = "První odstavec\n\nDruhý odstavec s <b>textem</b>.";
        $messageId = $this->repository->recordMessage([
            'supplier_id' => $this->supplierId,
            'fallback_hash' => hash('sha256', random_bytes(32)),
            'status' => 'parse_failed', 'sender' => 'test@example.invalid',
            'subject' => 'Zkušební avízo', 'preview_text' => $body,
        ]);
        $this->createdProcessedMessages[] = $messageId;
        $stored = $this->db->pdo()->prepare('SELECT preview_ciphertext FROM bank_email_processed_messages WHERE id = ?');
        $stored->execute([$messageId]);
        $ciphertext = $stored->fetchColumn();
        self::assertIsString($ciphertext);
        self::assertStringStartsWith('enc:v2:', $ciphertext);
        self::assertStringNotContainsString('odstavec', $ciphertext);
        $row = array_column($this->repository->processedMessages($this->supplierId, 500), null, 'id')[$messageId];
        self::assertArrayNotHasKey('preview_ciphertext', $row);
        self::assertArrayNotHasKey('preview_text', $row);

        $action = Bootstrap::buildContainer()->get(BankEmailNoticeAction::class);
        $request = static fn ($supplier, $method, $level) => (new ServerRequestFactory())->createServerRequest('GET', '/preview')
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Synthetic staff', 'staff', true, ['bank.import' => $level]))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $method);
        $args = ['id' => $messageId];
        self::assertSame(403, $action->messagePreview($request($this->supplierId, 'bearer', 2), new Response(), $args)->getStatusCode());
        self::assertSame(403, $action->messagePreview($request($this->supplierId, 'session', 1), new Response(), $args)->getStatusCode());
        self::assertSame(404, $action->messagePreview($request($this->otherSupplierId, 'session', 2), new Response(), $args)->getStatusCode());
        $allowed = $action->messagePreview($request($this->supplierId, 'session', 2), new Response(), $args);
        self::assertSame(200, $allowed->getStatusCode());
        self::assertSame('private, no-store', $allowed->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $allowed->getHeaderLine('X-Content-Type-Options'));
        self::assertSame($body, json_decode((string) $allowed->getBody(), true, 512, JSON_THROW_ON_ERROR)['text']);

        $legacy = $this->repository->recordMessage([
            'supplier_id' => $this->supplierId, 'fallback_hash' => hash('sha256', random_bytes(32)),
            'status' => 'parse_failed', 'subject' => 'Starší avízo',
        ]);
        $distributed = $this->repository->recordMessage([
            'supplier_id' => $this->supplierId, 'target_supplier_id' => $this->otherSupplierId,
            'fallback_hash' => hash('sha256', random_bytes(32)), 'status' => 'parse_failed', 'preview_text' => $body,
        ]);
        array_push($this->createdProcessedMessages, $legacy, $distributed);
        self::assertNull($this->repository->processedMessagePreview($this->supplierId, $legacy)['text']);
        self::assertNull($this->repository->processedMessagePreview($this->supplierId, $distributed)['text']);
    }

    /**
     * Avízo z vlastního vzoru (regex) může zachytit víc textu, než pojme sloupec. Pohyb
     * musí vzniknout: volný text se zkrátí s „…“, příliš dlouhý symbol nebo reference
     * se vynechá (zkrácený by mohl spárovat jiný doklad). Bez ošetření chyba 1406
     * zastavila sken schránky na každém dalším běhu.
     */
    public function testOverlongNoticeTextIsFittedAndOverlongIdentifiersAreSkipped(): void
    {
        $notice = new ParsedBankEmailNotice(
            variableSymbol: '2099071403',
            amount: 99.0,
            currency: 'CZK',
            postedAt: '2099-07-14',
            recipientAccount: self::ACCOUNT . '/0100',
            counterpartyAccount: '1000000005',
            counterpartyBank: '0100',
            counterpartyName: str_repeat('Syntetická protistrana ', 12),
            constantSymbol: str_repeat('0308 ', 6),
            message: str_repeat('Úhrada faktury za služby ', 15),
            bankRef: str_repeat('REF-', 15),
        );
        $created = $this->repository->createTransactionFromNotice(
            $this->supplierId, $notice, 'imap-1:<overlong-notice@example.test>', 0.05, $this->matcher, 'CZK',
        );

        $stmt = $this->db->pdo()->prepare(
            'SELECT variable_symbol, constant_symbol, counterparty_name, description, bank_ref FROM bank_transactions WHERE id = ?'
        );
        $stmt->execute([$created['transaction_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertSame('2099071403', $row['variable_symbol']);
        self::assertNull($row['constant_symbol']);
        self::assertNull($row['bank_ref']);
        self::assertSame(190, mb_strlen((string) $row['counterparty_name']));
        self::assertStringEndsWith('…', (string) $row['counterparty_name']);
        self::assertSame(255, mb_strlen((string) $row['description']));
        self::assertStringStartsWith('Úhrada faktury za služby', (string) $row['description']);
    }

    /** Hlavička e-mailu delší než sloupec záznamu zprávy se zkrátí, záznam vznikne. */
    public function testOverlongMessageHeadersAreFittedWhenRecorded(): void
    {
        $messageId = $this->repository->recordMessage([
            'supplier_id' => $this->supplierId,
            'fallback_hash' => hash('sha256', random_bytes(32)),
            'message_id' => '<' . str_repeat('m', 300) . '@example.test>',
            'status' => 'parse_failed',
            'sender' => str_repeat('s', 300) . '@example.invalid',
            'subject' => str_repeat('Předmět avíza ', 50),
            'error_message' => str_repeat('Chyba čtení avíza. ', 80),
        ]);
        $this->createdProcessedMessages[] = $messageId;

        $stmt = $this->db->pdo()->prepare(
            'SELECT message_id, sender, subject, error_message FROM bank_email_processed_messages WHERE id = ?'
        );
        $stmt->execute([$messageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertSame(255, mb_strlen((string) $row['message_id']));
        self::assertSame(255, mb_strlen((string) $row['sender']));
        self::assertSame(500, mb_strlen((string) $row['subject']));
        self::assertSame(1000, mb_strlen((string) $row['error_message']));
        self::assertStringEndsWith('…', (string) $row['subject']);
    }

    private function cloneSupplier(): int
    {
        $clone = $this->db->pdo()->prepare(
            "INSERT INTO supplier
                (company_name,display_name,street,city,zip,country_id,is_vat_payer,email,
                 default_currency_id,default_vat_rate_id,default_payment_due_days,default_hourly_rate,accounting_mode)
             SELECT '__TEST EMAIL NOTICE TENANT B','__TEST EMAIL NOTICE TENANT B',street,city,zip,country_id,0,email,
                    default_currency_id,default_vat_rate_id,default_payment_due_days,default_hourly_rate,accounting_mode
               FROM supplier WHERE id=?"
        );
        $clone->execute([$this->supplierId]);
        $id = (int) $this->db->pdo()->lastInsertId();
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function cleanupStatements(): void
    {
        $this->db->pdo()->prepare(
            "DELETE FROM bank_statements WHERE source = 'email_notice' AND account_number = ?"
        )->execute([self::ACCOUNT]);
    }
}
