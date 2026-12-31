<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollDocumentAccessLinkRepository;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Payroll\Document\Delivery\PayrollDocumentAccessService;
use MyInvoice\Service\Payroll\Document\Delivery\PayrollSecureDeliveryPolicy;
use MyInvoice\Service\Payroll\Document\Delivery\PayrollSecureDeliveryService;
use MyInvoice\Service\Payroll\Document\PayrollDocumentDeliveryLedgerService;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveField;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\PayrollTestContainer;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class PayrollDocumentDeliveryLedgerTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const RESULT_HASH = '1111111111111111111111111111111111111111111111111111111111111111';

    private Connection $db;
    private PayrollDocumentDeliveryLedgerService $ledger;
    private int $supplierId;
    private int $otherSupplierId;
    private int $userId;
    private int $employeeId;
    private int $documentId;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $this->db = $container->get(Connection::class);
        if (!$this->db->hasTable('payroll_document_delivery_events')) {
            self::fail('Migrace delivery ledgeru mzdových dokumentů neproběhla.');
        }
        $this->ledger = $container->get(PayrollDocumentDeliveryLedgerService::class);

        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        if ($sourceSupplierId <= 0 || $this->userId <= 0) {
            $this->markTestSkipped('Chybí výchozí firma nebo uživatel.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $this->otherSupplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $this->employeeId = $this->seedEmployee($this->supplierId, 'Doručovaná osoba');
        $this->documentId = $this->seedDocument($this->supplierId, $this->employeeId);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
        isset($this->db) && $this->db->close();
    }

    public function testLedgerIsAppendOnlyAndNeverStoresDocumentContentsOrDownloadTokens(): void
    {
        $handover = $this->ledger->record(
            $this->supplierId,
            $this->documentId,
            $this->userId,
            'handover',
        );
        $viewed = $this->ledger->record(
            $this->supplierId,
            $this->documentId,
            $this->userId,
            'downloaded',
        );
        $notified = $this->ledger->record(
            $this->supplierId,
            $this->documentId,
            $this->userId,
            'external_notification',
        );

        self::assertSame($this->documentId, $handover['payroll_document_id']);
        self::assertSame($this->employeeId, $handover['employee_id']);
        self::assertSame('downloaded', $viewed['event_type']);
        self::assertSame('external_notification', $notified['event_type']);
        self::assertSame(
            ['handover', 'downloaded', 'external_notification'],
            array_column($this->ledger->forDocument($this->supplierId, $this->documentId), 'event_type'),
        );

        $columns = $this->db->pdo()->query('SHOW COLUMNS FROM payroll_document_delivery_events')
            ->fetchAll(PDO::FETCH_COLUMN);
        self::assertNotContains('content', $columns);
        self::assertNotContains('token', $columns);
        self::assertNotContains('recipient_email', $columns);

        $this->expectException(\PDOException::class);
        $this->db->pdo()->prepare(
            'UPDATE payroll_document_delivery_events SET event_type = "downloaded" WHERE id = ?',
        )->execute([$handover['id']]);
    }

    #[DataProvider('linkStates')]
    public function testSummaryTellsWhatHappenedToTheLatestLink(string $set, string $state, bool $retrying): void
    {
        $this->seedLink('vyřízený', 'revoked_at = UTC_TIMESTAMP(), dispatch_state = "cancelled"');
        $this->seedLink('poslední', $set);

        $summary = $this->ledger->summaries($this->supplierId, [$this->documentId])[$this->documentId];

        self::assertSame($state, $summary['secure_link_state']);
        self::assertSame($retrying, $summary['secure_link_retrying']);
        self::assertNull($summary['secure_link_sent_at']);
        self::assertSame([], $this->ledger->summaries($this->otherSupplierId, [$this->documentId]));
    }

    /** @return iterable<string,array{string,string,bool}> */
    public static function linkStates(): iterable
    {
        yield 'čeká' => ['dispatch_state = "pending"', 'queued', false];
        yield 'čeká na další pokus' => ['dispatch_state = "pending", last_error_code = "dispatch_x"', 'queued', true];
        yield 'selhal' => ['dispatch_state = "failed", last_error_code = "dispatch_x"', 'failed', false];
        yield 'vypršel' => ['expires_at = UTC_TIMESTAMP() - INTERVAL 1 DAY', 'expired', false];
    }

    public function testExpiredLinkDoesNotBlockSendingANewOne(): void
    {
        $this->seedLink('platný', 'dispatch_state = "pending"');
        $repository = new PayrollDocumentAccessLinkRepository($this->db);
        self::assertSame(0, $repository->deadLinkGeneration($this->supplierId, $this->documentId));

        $this->seedLink('vypršelý', 'expires_at = UTC_TIMESTAMP() - INTERVAL 1 DAY');
        self::assertSame(1, $repository->deadLinkGeneration($this->supplierId, $this->documentId));
    }

    public function testQueuedLinkAndCodeReachTheEmployeeUnderTheEmployersName(): void
    {
        $this->seedEmailContact('osoba@example.invalid');
        $this->db->pdo()->prepare('UPDATE supplier SET company_name = ?, display_name = NULL WHERE id = ?')
            ->execute(['Zaměstnavatel s.r.o.', $this->supplierId]);
        $policy = $this->createStub(PayrollSecureDeliveryPolicy::class);
        $policy->method('isChannelEnabled')->willReturn(true);
        $policy->method('maxDispatchAttempts')->willReturn(5);
        $policy->method('linkTtlDays')->willReturn(30);
        $policy->method('codeTtlSeconds')->willReturn(600);
        $sent = [];
        $mailer = $this->createStub(Mailer::class);
        $mailer->method('sendTemplate')->willReturnCallback(
            static function (string $code, string $locale, array $to, array $vars) use (&$sent): string {
                $sent[] = ['code' => $code, 'to' => $to, 'vars' => $vars];
                return '250 ok';
            },
        );
        $container = PayrollTestContainer::build();
        $container->set(Connection::class, $this->db);
        $container->set(PayrollSecureDeliveryPolicy::class, $policy);
        $container->set(Mailer::class, $mailer);

        $delivery = $container->get(PayrollSecureDeliveryService::class);
        $queued = $delivery->enqueue($this->supplierId, $this->documentId, $this->userId);
        self::assertTrue($queued['created']);
        $links = new PayrollDocumentAccessLinkRepository($this->db);
        self::assertSame(
            ['processed' => true, 'succeeded' => true, 'link_id' => $queued['link_id']],
            $delivery->dispatchOne(),
            (string) ($links->find($this->supplierId, $queued['link_id'])['last_error_code'] ?? ''),
        );
        $link = $links->find($this->supplierId, $queued['link_id']);
        self::assertNotNull($link);
        $container->get(PayrollDocumentAccessService::class)->issueCode($link, null);

        self::assertSame(
            ['payroll_document_secure_link', 'payroll_document_access_code'],
            array_column($sent, 'code'),
        );
        foreach ($sent as $mail) {
            self::assertSame(['osoba@example.invalid'], $mail['to']);
            self::assertSame($this->supplierId, (int) $mail['vars']['supplier']['id']);
            self::assertSame('Zaměstnavatel s.r.o.', $mail['vars']['supplier']['company_name']);
        }
        self::assertMatchesRegularExpression('/^\d{1,2}\. \d{1,2}\. \d{4} \d{2}:\d{2}$/', $sent[0]['vars']['validUntil']);
        self::assertSame(
            'sent',
            $this->ledger->summaries($this->supplierId, [$this->documentId])[$this->documentId]['secure_link_state'],
        );
    }

    private function seedEmailContact(string $email): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "INSERT INTO payroll_person_contacts
                (supplier_id, employee_id, contact_type, contact_value_ciphertext,
                 contact_value_hash, contact_value_masked, is_primary, is_active)
             VALUES (?, ?, 'email', '', ?, '', 1, 1)",
        )->execute([$this->supplierId, $this->employeeId, random_bytes(32)]);
        $id = (int) $pdo->lastInsertId();
        self::assertNotSame($this->employeeId, $id);
        $sealed = PayrollTestContainer::build()->get(PayrollSensitiveData::class)
            ->seal($email, PayrollSensitiveField::CONTACT_EMAIL, $this->supplierId, $id);
        $pdo->prepare(
            'UPDATE payroll_person_contacts
                SET contact_value_ciphertext = ?, contact_value_hash = ?, contact_value_masked = ? WHERE id = ?',
        )->execute([$sealed->ciphertext, $sealed->lookupHash, $sealed->masked, $id]);
    }

    private function seedLink(string $key, string $set): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_document_access_links
                (supplier_id, payroll_document_id, employee_id, recipient_email_hash, recipient_masked,
                 idempotency_key, expires_at)
             VALUES (?, ?, ?, ?, "t***@example.com", ?, UTC_TIMESTAMP() + INTERVAL 7 DAY)',
        )->execute([
            $this->supplierId, $this->documentId, $this->employeeId, hash('sha256', $key, true), $key,
        ]);
        $pdo->exec('UPDATE payroll_document_access_links SET ' . $set . ' WHERE id = ' . (int) $pdo->lastInsertId());
    }

    public function testTenantPersonAndDocumentMustMatch(): void
    {
        $this->expectException(\DomainException::class);
        $this->ledger->record(
            $this->otherSupplierId,
            $this->documentId,
            $this->userId,
            'handover',
        );
    }

    public function testLedgerEventsCannotBeDeleted(): void
    {
        $event = $this->ledger->record(
            $this->supplierId,
            $this->documentId,
            $this->userId,
            'handover',
        );

        $this->expectException(\PDOException::class);
        $this->db->pdo()->prepare(
            'DELETE FROM payroll_document_delivery_events WHERE id = ?',
        )->execute([$event['id']]);
    }

    public function testDatabaseRejectsForeignPerson(): void
    {
        $foreignEmployeeId = $this->seedEmployee($this->supplierId, 'Jiná osoba');
        $this->expectException(\PDOException::class);
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_document_delivery_events
                (supplier_id, payroll_document_id, employee_id, event_type, recorded_by)
             VALUES (?, ?, ?, "handover", ?)',
        )->execute([$this->supplierId, $this->documentId, $foreignEmployeeId, $this->userId]);
    }

    private function seedEmployee(int $supplierId, string $name): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_employees (supplier_id, full_name, taxpayer_type, is_active)
             VALUES (?, ?, "employee", 1)',
        )->execute([$supplierId, $name]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function seedDocument(int $supplierId, int $employeeId): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_runs (supplier_id, period_start, payment_date, status, current_revision_no)
             VALUES (?, "2026-08-01", "2026-08-20", "approved", 1)',
        )->execute([$supplierId]);
        $runId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, revision_kind, status, schema_version,
                 ruleset_manifest_hash, input_snapshot_json, input_snapshot_hash,
                 result_snapshot_json, result_snapshot_hash, idempotency_key_hash)
             VALUES (?, ?, 1, "regular", "approved", "v1", ?, "{}", ?, "{}", ?, UNHEX(?))',
        )->execute([
            $supplierId,
            $runId,
            str_repeat('a', 64),
            str_repeat('b', 64),
            self::RESULT_HASH,
            str_repeat('c', 64),
        ]);
        $revisionId = (int) $pdo->lastInsertId();
        $fileHash = hash('sha256', 'delivery-ledger-document-' . $supplierId . '-' . $employeeId);
        $pdo->prepare(
            'INSERT INTO payroll_generated_documents
                (supplier_id, run_id, revision_id, employee_id, document_kind,
                 document_revision_no, revision_snapshot_hash, source_snapshot_hash,
                 template_version, renderer_version, file_sha256, size_bytes, mime_type,
                 storage_key, suggested_filename, idempotency_key_hash)
             VALUES (?, ?, ?, ?, "payslip", 1, ?, ?, "test", "test", ?, 1,
                     "application/pdf", ?, "synthetic-payroll-document.pdf", UNHEX(?))',
        )->execute([
            $supplierId,
            $runId,
            $revisionId,
            $employeeId,
            self::RESULT_HASH,
            str_repeat('d', 64),
            $fileHash,
            $fileHash,
            hash('sha256', 'delivery-ledger-idempotency-' . $supplierId . '-' . $employeeId),
        ]);
        return (int) $pdo->lastInsertId();
    }
}
