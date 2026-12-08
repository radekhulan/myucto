<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Action\Bank\BankEmailNoticeAction;
use MyInvoice\Action\Bank\DismissOversizedEmailMessageAction;
use MyInvoice\Action\PurchaseInvoice\PurchaseInvoiceEmailStatusAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\BankEmailNoticeRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Bank\EmailNotice\BankEmailNoticeMessage;
use MyInvoice\Service\Bank\EmailNotice\BankEmailNoticeScanner;
use MyInvoice\Service\Bank\EmailNotice\ImapMailboxClientInterface;
use MyInvoice\Service\Bank\EmailNotice\ImapMessageReadFailure;
use MyInvoice\Service\Bank\EmailNotice\Parser\BankEmailNoticeParserRepository;
use MyInvoice\Service\Bank\StatementMatcher;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Zpráva nad limit velikosti se nestahuje. Skener si ji má zapamatovat, aby ji
 * každý další běh cronu nehlásil znovu jako chybu skenu, a uživatel ji má vidět
 * u stavu schránky, dokud ji neoznačí jako vyřízenou.
 */
#[Group('integration')]
final class BankEmailOversizedMessagesTest extends TestCase
{
    private const MIB = 1024 * 1024;

    private \Psr\Container\ContainerInterface $container;
    private Connection $db;
    private BankEmailNoticeRepository $repo;
    private BankEmailNoticeScanner $scanner;
    private FakeOversizedMailbox $mailbox;
    private int $supplierId = 0;
    private int $otherSupplierId = 0;
    private int $accountId = 0;
    private int $userId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $this->container = $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->repo = $container->get(BankEmailNoticeRepository::class);
            $this->mailbox = new FakeOversizedMailbox();
            $this->scanner = new BankEmailNoticeScanner(
                $this->repo,
                $container->get(BankEmailNoticeParserRepository::class),
                $this->mailbox,
                $container->get(StatementMatcher::class),
            );
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $base = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($base === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí základní data v DB.');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
        $clone = $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
             SELECT ?, "Testovací", "Praha", "11000", country_id, "velke@example.test", default_currency_id, default_vat_rate_id
               FROM supplier WHERE id = ?'
        );
        $clone->execute(['__TEST Velké zprávy A', $base]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $clone->execute(['__TEST Velké zprávy B', $base]);
        $this->otherSupplierId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO bank_email_imap_settings (supplier_id, name, enabled, host, username, password_enc, ingest_pdf_invoices)
             VALUES (?, 'Faktury', 1, 'imap.example.test', 'faktury@example.test', 'synteticke-heslo', 1)"
        )->execute([$this->supplierId]);
        $this->accountId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testOversizedMessageIsRememberedWithoutScanErrorAndReportedAsNewOnce(): void
    {
        $this->mailbox->messages = [
            $this->oversized(7, 1001, '<velka@example.test>'),
            new BankEmailNoticeMessage(8, '<mala@example.test>', new \DateTimeImmutable('2000-01-01'), 'a@example.test', 'Malá', '', ''),
        ];
        $this->setProcessFrom('2001-01-01');

        $first = $this->scanner->scanSupplier($this->supplierId);
        self::assertSame(0, $first['errors'], 'Zapamatovaná zpráva není chyba skenu ani poprvé.');
        self::assertSame(1, $first['oversized_new'], 'První výskyt se ohlásí jako upozornění.');
        self::assertSame(0, $first['oversized_skipped']);
        self::assertSame('ok', $this->scanStatus()['last_scan_status']);
        self::assertNull($this->scanStatus()['last_scan_message']);

        $second = $this->scanner->scanSupplier($this->supplierId);
        self::assertSame(0, $second['errors']);
        self::assertSame(0, $second['oversized_new']);
        self::assertSame(1, $second['oversized_skipped']);
        self::assertSame(1, $second['old_skipped']);
        self::assertSame('ok', $this->scanStatus()['last_scan_status']);
        self::assertNull($this->scanStatus()['last_scan_message']);

        $this->scanner->scanSupplier($this->supplierId);
        $rows = $this->oversizedRows();
        self::assertCount(1, $rows, 'Záznam vznikne jen jednou.');
        self::assertSame(7, (int) $rows[0]['imap_uid']);
        self::assertSame(1001, (int) $rows[0]['imap_uidvalidity']);
        self::assertSame(40 * self::MIB, (int) $rows[0]['message_size']);
        self::assertSame('Faktura se skeny', $rows[0]['subject']);
        self::assertSame('dodavatel@example.test', $rows[0]['sender']);
        self::assertSame('2001-02-03 10:00:00', $rows[0]['message_date']);
        self::assertNull($rows[0]['parsed_payload']);
        self::assertNull($rows[0]['preview_ciphertext']);
    }

    public function testChangedUidValidityDoesNotSilenceADifferentMessage(): void
    {
        $this->mailbox->messages = [$this->oversized(7, 1001, null)];
        self::assertSame(1, $this->scanner->scanSupplier($this->supplierId)['oversized_new']);

        // Schránka byla přestavěna: UID 7 teď patří jiné zprávě.
        $this->mailbox->messages = [$this->oversized(7, 2002, null, 'Jiná velká zpráva')];
        $summary = $this->scanner->scanSupplier($this->supplierId);
        self::assertSame(1, $summary['oversized_new'], 'Pravidlo pro UID 7 ze staré UIDVALIDITY se na novou zprávu neuplatní.');
        self::assertSame(0, $summary['oversized_skipped']);
        self::assertSame(0, $summary['errors']);
        self::assertCount(2, $this->oversizedRows());

        $again = $this->scanner->scanSupplier($this->supplierId);
        self::assertSame(0, $again['oversized_new']);
        self::assertSame(1, $again['oversized_skipped']);
        self::assertCount(2, $this->oversizedRows());
    }

    public function testOversizedMessageWithoutUidValidityAndMessageIdStaysAScanError(): void
    {
        $this->mailbox->messages = [new ImapMessageReadFailure(7, 'Zpráva UID 7 překračuje limit.', true, null, 40 * self::MIB)];

        foreach ([1, 2] as $run) {
            $summary = $this->scanner->scanSupplier($this->supplierId);
            self::assertSame(1, $summary['errors'], "Běh {$run}: zprávu nejde bezpečně zapamatovat.");
            self::assertSame(0, $summary['oversized_new']);
            self::assertSame('error', $this->scanStatus()['last_scan_status']);
        }
        self::assertSame([], $this->oversizedRows());
    }

    public function testSameMessageIdUnderNewUidValidityStaysSilentAndFollowsTheMessage(): void
    {
        $this->mailbox->messages = [$this->oversized(7, 1001, '<velka@example.test>')];
        $this->scanner->scanSupplier($this->supplierId);

        $this->mailbox->messages = [$this->oversized(3, 2002, '<velka@example.test>')];
        $summary = $this->scanner->scanSupplier($this->supplierId);
        self::assertSame(0, $summary['oversized_new']);
        self::assertSame(1, $summary['oversized_skipped']);
        $rows = $this->oversizedRows();
        self::assertCount(1, $rows);
        self::assertSame(3, (int) $rows[0]['imap_uid']);
        self::assertSame(2002, (int) $rows[0]['imap_uidvalidity']);
    }

    public function testStatusListsOversizedMessageAndDismissHidesItWithoutReportingAgain(): void
    {
        $this->mailbox->messages = [$this->oversized(7, 1001, '<velka@example.test>')];
        $this->scanner->scanSupplier($this->supplierId);

        $status = $this->json(($this->container()->get(PurchaseInvoiceEmailStatusAction::class))(
            $this->request($this->supplierId, ['documents.inbox' => AccessLevel::READ->value]),
            (new ResponseFactory())->createResponse(),
        ));
        self::assertSame(32, $status['oversized_limit_mb']);
        self::assertCount(1, $status['oversized_messages']);
        $item = $status['oversized_messages'][0];
        self::assertSame('Faktura se skeny', $item['subject']);
        self::assertSame('Faktury', $item['imap_account_name']);
        self::assertSame(40 * self::MIB, $item['message_size']);
        self::assertArrayNotHasKey('error_message', $item);

        $bank = $this->container()->get(BankEmailNoticeAction::class)->overview(
            $this->request($this->supplierId, ['bank.import' => AccessLevel::WRITE->value]),
            (new ResponseFactory())->createResponse(),
        );
        self::assertSame([$item['id']], array_column($this->json($bank)['oversized_messages'], 'id'));

        $dismiss = $this->container()->get(DismissOversizedEmailMessageAction::class);
        $args = ['id' => $item['id']];
        $reader = $this->request($this->supplierId, ['documents.inbox' => AccessLevel::READ->value]);
        self::assertSame(403, $dismiss($reader, (new ResponseFactory())->createResponse(), $args)->getStatusCode());
        $writer = $this->request($this->otherSupplierId, ['documents.inbox' => AccessLevel::WRITE->value]);
        self::assertSame(404, $dismiss($writer, (new ResponseFactory())->createResponse(), $args)->getStatusCode());
        $writer = $this->request($this->supplierId, ['documents.inbox' => AccessLevel::WRITE->value]);
        self::assertSame(200, $dismiss($writer, (new ResponseFactory())->createResponse(), $args)->getStatusCode());
        self::assertSame(404, $dismiss($writer, (new ResponseFactory())->createResponse(), $args)->getStatusCode());

        self::assertSame([], $this->repo->oversizedMessages($this->supplierId));
        $after = $this->scanner->scanSupplier($this->supplierId);
        self::assertSame([0, 0, 1], [$after['errors'], $after['oversized_new'], $after['oversized_skipped']], 'Skrytá zpráva se dál přeskakuje tiše.');
        self::assertSame([], $this->repo->oversizedMessages($this->supplierId));
    }

    private function oversized(int $uid, int $uidValidity, ?string $messageId, string $subject = 'Faktura se skeny'): ImapMessageReadFailure
    {
        return new ImapMessageReadFailure(
            $uid,
            "Zpráva UID {$uid} překračuje limit.",
            true,
            $uidValidity,
            40 * self::MIB,
            $messageId,
            new \DateTimeImmutable('2001-02-03 10:00:00', new \DateTimeZone(date_default_timezone_get())),
            'dodavatel@example.test',
            $subject,
        );
    }

    private function setProcessFrom(string $date): void
    {
        $this->db->pdo()->prepare('UPDATE bank_email_imap_settings SET process_from_date = ? WHERE id = ?')
            ->execute([$date, $this->accountId]);
    }

    /** @return array<string,mixed> */
    private function scanStatus(): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT last_scan_status, last_scan_message FROM bank_email_imap_settings WHERE id = ?');
        $stmt->execute([$this->accountId]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    private function oversizedRows(): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM bank_email_processed_messages WHERE supplier_id = ? AND status = 'too_large' ORDER BY id"
        );
        $stmt->execute([$this->supplierId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function container(): \Psr\Container\ContainerInterface
    {
        return $this->container;
    }

    /** @param array<string,int> $permissions */
    private function request(int $supplierId, array $permissions): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/test')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'staff', 'staff', true, $permissions, 'accountant'));
    }

    /** @return array<string,mixed> */
    private function json(\Psr\Http\Message\ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}

final class FakeOversizedMailbox implements ImapMailboxClientInterface
{
    /** @var list<BankEmailNoticeMessage|ImapMessageReadFailure> */
    public array $messages = [];

    public function latest(array $settings, int $limit): iterable
    {
        yield from $this->messages;
    }

    public function test(array $settings): array
    {
        return ['ok' => true, 'message' => ''];
    }

    public function postProcess(array $settings, BankEmailNoticeMessage $message, string $kind, bool $noticeImported = false): ?string
    {
        return null;
    }
}
