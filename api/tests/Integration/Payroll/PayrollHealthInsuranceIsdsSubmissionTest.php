<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Action\Payroll\PayrollHealthInsuranceIsdsAction;
use MyInvoice\Action\Submission\IsdsGatewayAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\Payroll\PayrollModuleStateRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Codebook\HealthInsurers;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\PayrollProductionGate;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationDispatchPolicy;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceIsdsSubmissionService;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsurerChannelCatalog;
use MyInvoice\Service\Payroll\Submission\PayrollObligationService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionStateMachine;
use MyInvoice\Repository\Submission\SubmissionOutboxAttemptRepository;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionDispatchProjection;
use MyInvoice\Service\Submission\Channel\ChannelContext;
use MyInvoice\Service\Submission\Channel\ChannelCredentials;
use MyInvoice\Service\Submission\Channel\ChannelStatus;
use MyInvoice\Service\Submission\Channel\Epo\EpoChannel;
use MyInvoice\Service\Submission\Channel\Isds\IsdsChannel;
use MyInvoice\Service\Submission\SubmissionArtifactResolver;
use MyInvoice\Service\Submission\SubmissionArtifactValidator;
use MyInvoice\Service\Submission\SubmissionChannelRegistry;
use MyInvoice\Tests\Support\FakeIsdsTransport;
use Psr\Log\NullLogger;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\SubmissionOutboxService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Clock\MockClock;

#[Group('integration')]
final class PayrollHealthInsuranceIsdsSubmissionTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const INSURER = '205';
    private const XML = '<?xml version="1.0" encoding="UTF-8"?><Pehled><KodPojistovny>205</KodPojistovny></Pehled>';
    private const PDF = "%PDF-1.4\n% synthetic extractable payroll overview\n%%EOF";

    private Connection $db;
    private PayrollObligationService $obligations;
    private PayrollSubmissionService $submissions;
    private SubmissionOutboxService $outbox;
    private HealthInsuranceIsdsSubmissionService $isds;
    private IsdsGatewayAction $gatewayAction;
    private MockClock $clock;
    private \Psr\Container\ContainerInterface $container;
    private int $supplierId;
    private int $userId;

    protected function setUp(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $this->clock = new MockClock('2026-08-25 12:00:00 Europe/Prague');
        $container->set(ClockInterface::class, $this->clock);
        $this->container = $container;
        $connection = $container->get(Connection::class);
        $encryption = $container->get(SecretEncryption::class);
        $outbox = $container->get(SubmissionOutboxService::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(SecretEncryption::class, $encryption);
        self::assertInstanceOf(SubmissionOutboxService::class, $outbox);
        $this->outbox = $outbox;

        $this->db = $connection;
        $pdo = $connection->pdo();
        $source = (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $this->userId = (int) $pdo->query('SELECT MIN(id) FROM users')
            ->fetchColumn();
        self::assertGreaterThan(0, $this->userId);

        $repository = new PayrollSubmissionRepository($connection);
        $this->obligations = new PayrollObligationService($repository, $this->clock);
        $this->submissions = new PayrollSubmissionService(
            $repository,
            new PayrollSubmissionStateMachine(),
            $encryption,
            $this->clock,
        );
        $this->isds = new HealthInsuranceIsdsSubmissionService(
            $repository,
            new SubmissionRecipientRepository($connection),
            $outbox,
            new HealthInsurerChannelCatalog(),
            new \MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationHistory($repository, $this->submissions),
            new HealthBulkNotificationDispatchPolicy($this->clock),
            new SubmissionOutboxRepository($connection),
        );
        $this->gatewayAction = $container->get(IsdsGatewayAction::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testValidatedXmlIsPreparedForTheDocumentedInsurerBox(): void
    {
        $submissionId = $this->readySubmission('a');

        $result = $this->isds->enqueue(
            $this->supplierId,
            $submissionId,
            self::INSURER,
            null,
        );

        self::assertTrue($result['created']);
        self::assertSame('mk5ab8i', $result['recipient']['box_id']);
        self::assertSame('isds', $result['row']['channel']);
        self::assertSame(
            'PPPZ 2026-07 — zdravotní pojišťovna 205',
            $result['subject'],
        );
        self::assertSame(
            HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
            $result['row']['agenda_code'],
        );
        self::assertSame('ready', $result['row']['dispatch_state']);
        self::assertNull($result['row']['confirmed_by']);
        self::assertSame(hash('sha256', self::XML), $result['attachment']['sha256']);
        self::assertSame('xml', $result['attachment']['format']);
    }

    public function testRepeatedPreparationDoesNotCreateAnotherMessage(): void
    {
        $submissionId = $this->readySubmission('b');

        $first = $this->isds->enqueue(
            $this->supplierId,
            $submissionId,
            self::INSURER,
            null,
        );
        $second = $this->isds->enqueue(
            $this->supplierId,
            $submissionId,
            self::INSURER,
            null,
        );

        self::assertTrue($first['created']);
        self::assertFalse($second['created']);
        self::assertSame($first['outbox_id'], $second['outbox_id']);
    }

    public function testManualIsdsSendMarksPayrollSubmissionSubmitted(): void
    {
        $submissionId = $this->readySubmission('manual-sent');
        $queued = $this->isds->enqueue(
            $this->supplierId,
            $submissionId,
            self::INSURER,
            null,
        );

        $result = $this->outbox->markSentManually(
            $this->supplierId,
            (int) $queued['outbox_id'],
            $this->userId,
            '123456789',
        );

        self::assertTrue($result['recorded']);
        self::assertSame('sent', $result['row']['dispatch_state']);
        $submission = $this->submissions->get(
            $this->supplierId,
            $submissionId,
        );
        self::assertSame('submitted', $submission['status']);
        self::assertSame(
            '123456789',
            $submission['correlation_reference'],
        );
    }

    /**
     * Přehled o platbě je podaný dodáním do schránky pojišťovny; pojišťovna
     * výsledek neposílá. Doručení proto samo splní povinnost — dřív zůstala
     * „odeslaná" navždy a měsíc šlo uzavřít jen ručně.
     */
    public function testDeliveryOfPaymentOverviewFulfilsTheObligation(): void
    {
        $submissionId = $this->sentSubmission('delivered');
        self::assertSame('submitted', $this->obligationStatus($submissionId));

        $outboxId = $this->outboxIdOf($submissionId);
        $row = $this->outbox->applyStatus(
            $this->supplierId,
            $outboxId,
            ChannelStatus::deliveredOnly(new \DateTimeImmutable('+1 second')),
        );

        self::assertSame('delivered', $row['dispatch_state']);
        self::assertSame('fulfilled', $this->obligationStatus($submissionId));
        // Výrok úřadu se nevymýšlí: osa vyřízení i stav podání zůstávají.
        self::assertSame('unknown', $row['acceptance_state']);
        self::assertSame(
            'submitted',
            $this->submissions->get($this->supplierId, $submissionId)['status'],
        );
    }

    public function testHozDeliveryFulfilsTheObligationToo(): void
    {
        $submissionId = $this->readyBulkNotificationSubmission('hoz-delivered');
        $queued = $this->isds->enqueue($this->supplierId, $submissionId, self::INSURER, null);
        $this->outbox->markSentManually(
            $this->supplierId,
            (int) $queued['outbox_id'],
            $this->userId,
            '123456790',
        );

        $this->outbox->applyStatus(
            $this->supplierId,
            (int) $queued['outbox_id'],
            ChannelStatus::deliveredOnly(new \DateTimeImmutable('+1 second')),
        );

        self::assertSame('fulfilled', $this->obligationStatus($submissionId));
    }

    /**
     * Firma s více pojišťovnami: JEDNA autorizace (jedna relace Mobilního
     * klíče) pošle přehledy všem třem pojišťovnám, každou zprávu jiné
     * schránce. Po doručení jsou splněné všechny tři povinnosti.
     */
    public function testOneAuthorisationSendsOverviewsToThreeInsurersAndDeliveryFulfilsAll(): void
    {
        $transport = new FakeIsdsTransport();
        $transport->incrementMessageIds = true;
        $container = $this->container;
        $sender = new SubmissionOutboxService(
            new SubmissionOutboxRepository($this->db),
            new SubmissionOutboxAttemptRepository($this->db),
            new SubmissionRecipientRepository($this->db),
            new SubmissionChannelRegistry(
                $container->get(EpoChannel::class),
                new IsdsChannel($transport),
            ),
            $container->get(SubmissionArtifactResolver::class),
            $container->get(SubmissionArtifactValidator::class),
            new NullLogger(),
            $container->get(PayrollSubmissionDispatchProjection::class),
        );

        $outboxIds = [];
        $submissionIds = [];
        foreach (['205', '207', '213'] as $insurer) {
            $submissionId = $this->readySubmission('batch-' . $insurer, $insurer);
            $queued = $this->isds->enqueue($this->supplierId, $submissionId, $insurer, $this->userId);
            $submissionIds[] = $submissionId;
            $outboxIds[] = (int) $queued['outbox_id'];
        }

        $results = $sender->confirmAndSendBatch(
            $this->supplierId,
            $outboxIds,
            $this->userId,
            new ChannelContext($this->supplierId, 'production', new ChannelCredentials('zzzzzzz', 'certificate')),
        );

        self::assertCount(3, $results);
        foreach ($results as $result) {
            self::assertTrue($result['dispatched'], (string) $result['error_message']);
        }
        self::assertCount(3, $transport->sentMessages, 'Každá pojišťovna dostane svou zprávu.');
        self::assertCount(
            3,
            array_unique(array_map(
                static fn (array $row): string => (string) $row['recipient_box_id'],
                array_column($results, 'row'),
            )),
        );

        foreach ($outboxIds as $outboxId) {
            $sender->applyStatus(
                $this->supplierId,
                $outboxId,
                ChannelStatus::deliveredOnly(new \DateTimeImmutable('+1 second')),
            );
        }
        foreach ($submissionIds as $submissionId) {
            self::assertSame('fulfilled', $this->obligationStatus($submissionId));
        }
    }

    /** Odeslání bez doloženého dodání povinnost neuzavře. */
    public function testSentWithoutDeliveryKeepsTheObligationOpen(): void
    {
        $submissionId = $this->sentSubmission('sent-only');

        $this->outbox->applyStatus(
            $this->supplierId,
            $this->outboxIdOf($submissionId),
            ChannelStatus::sentOnly(),
        );

        self::assertSame('submitted', $this->obligationStatus($submissionId));
    }

    /**
     * Podání doručená před zavedením automatického uzavření dorovná migrace
     * 1955 — jinak by u nich povinnost visela „odeslaná" navždy.
     */
    public function testBackfillMigrationFulfilsAlreadyDeliveredOverview(): void
    {
        $delivered = $this->sentSubmission('backfill-delivered');
        $sentOnly = $this->sentSubmission('backfill-sent', '207');
        $outboxId = $this->outboxIdOf($delivered);
        $row = (new SubmissionOutboxRepository($this->db))->find($this->supplierId, $outboxId);
        self::assertNotNull($row);
        // Doručení zapsané přímo, bez služby — tak, jak ho zapsala starší verze.
        (new SubmissionOutboxRepository($this->db))->markDelivered(
            $this->supplierId,
            $outboxId,
            new \DateTimeImmutable('+1 second'),
            (int) $row['row_version'],
        );
        self::assertSame('submitted', $this->obligationStatus($delivered));

        $sql = (string) file_get_contents(
            \dirname(__DIR__, 4) . '/db/migrations/1955_payroll_health_delivery_fulfils_obligation.sql',
        );
        $sql = (string) preg_replace('/^--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->db->pdo()->exec($statement);
        }
        // Druhý běh nic nezmění (idempotence).
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->db->pdo()->exec($statement);
        }

        self::assertSame('fulfilled', $this->obligationStatus($delivered));
        self::assertSame('submitted', $this->obligationStatus($sentOnly));
    }

    public function testOfficialCodebookContainsAllSevenInsurers(): void
    {
        $rows = $this->db->pdo()->query(
            "SELECT code, business_id, address, isds_box_id
               FROM submission_recipients
              WHERE supplier_id IS NULL AND kind = 'health_insurer' AND code <> 'zp_vozp_hoz_201'
              ORDER BY RIGHT(code, 3)",
        )->fetchAll(\PDO::FETCH_ASSOC);

        self::assertCount(7, $rows);
        self::assertSame(
            HealthInsurers::codes(),
            array_map(
                static fn (array $row): string => substr(
                    (string) $row['code'],
                    -3,
                ),
                $rows,
            ),
        );
        self::assertSame(
            [
                'i48ae3q', 'uhff5yj', 'mk5ab8i', 'q9iadw9',
                '5kpadkp', '9swaix3', 'edyadmh',
            ],
            array_values(array_column($rows, 'isds_box_id')),
        );
        foreach ($rows as $row) {
            self::assertMatchesRegularExpression('/^[0-9]{8}$/D', (string) $row['business_id']);
            self::assertNotSame('', trim((string) $row['address']));
        }
    }

    public function testCompanyCanOverrideTheSystemRecipient(): void
    {
        $recipients = new SubmissionRecipientRepository($this->db);
        $recipients->upsertForSupplier(
            $this->supplierId,
            [
                'code' => 'zp_cpzp_205',
                'name' => 'ČPZP — firemně ověřený adresát',
                'business_id' => '47672234',
                'address' => 'Syntetická firemní evidence',
                'kind' => 'health_insurer',
                'isds_box_id' => 'zzzzzzz',
                'source_url' => null,
                'source_note' => null,
                'is_active' => true,
            ],
            null,
        );

        $visible = $recipients->listVisible($this->supplierId, 'health_insurer');
        self::assertCount(8, $visible);
        $overrides = array_values(array_filter(
            $visible,
            static fn (array $row): bool => $row['code'] === 'zp_cpzp_205',
        ));
        self::assertCount(1, $overrides);
        self::assertSame($this->supplierId, (int) $overrides[0]['supplier_id']);
        self::assertSame('zzzzzzz', $overrides[0]['isds_box_id']);

        $result = $this->isds->enqueue(
            $this->supplierId,
            $this->readySubmission('override'),
            self::INSURER,
            null,
        );

        self::assertSame('zzzzzzz', $result['recipient']['box_id']);
        self::assertSame(
            'ČPZP — firemně ověřený adresát',
            $result['recipient']['name'],
        );
    }

    public function testPayrollGatewayPermissionAcceptsPpzOutbox(): void
    {
        $queued = $this->isds->enqueue(
            $this->supplierId,
            $this->readySubmission('gateway'),
            self::INSURER,
            null,
        );
        $outboxId = (int) $queued['outbox_id'];
        $role = new EffectiveRole(2, 'Mzdová účetní', 'staff', true, [
            'payroll.submissions' => 2,
        ]);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/payroll/submissions/isds-gateway/outbox/' . $outboxId)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 777, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute('auth.effective_role', $role);

        $response = $this->gatewayAction->payrollStart(
            $request,
            (new ResponseFactory())->createResponse(),
            ['id' => (string) $outboxId],
        );
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(
            'payroll_setup_incomplete',
            $body['error']['code'] ?? null,
        );

        $this->db->pdo()->prepare(
            'INSERT INTO payroll_module_state
                (supplier_id, status, start_period, activated_by, activated_at)
             VALUES (?, "active", "2026-01-01", ?, NOW())',
        )->execute([$this->supplierId, $this->userId]);
        $response = $this->gatewayAction->payrollStart(
            $request,
            (new ResponseFactory())->createResponse(),
            ['id' => (string) $outboxId],
        );
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertNotSame(403, $response->getStatusCode());
        self::assertNotSame(
            'payroll_gateway_outbox_forbidden',
            $body['error']['code'] ?? null,
        );
    }

    public function testDifferentInsurerCannotAdoptTheSubmission(): void
    {
        $submissionId = $this->readySubmission('c');

        $this->expectException(SubmissionChannelException::class);
        $this->expectExceptionMessage('nepatří zvolené zdravotní pojišťovně');
        $this->isds->enqueue($this->supplierId, $submissionId, '207', null);
    }

    public function testVzpUsesTheExtractablePdf(): void
    {
        $submissionId = $this->readySubmission('d', '111');

        $result = $this->isds->enqueue(
            $this->supplierId,
            $submissionId,
            '111',
            null,
        );

        self::assertSame('i48ae3q', $result['recipient']['box_id']);
        self::assertSame('application/pdf', $result['attachment']['mime']);
        self::assertSame('text_pdf', $result['attachment']['format']);
    }

    public function testVozpEmployerPaymentOverviewUsesTheDocumentedOlomoucBox(): void
    {
        $result = $this->isds->enqueue(
            $this->supplierId,
            $this->readySubmission('vozp-pdf', '201'),
            '201',
            null,
        );

        self::assertSame('uhff5yj', $result['recipient']['box_id']);
        self::assertSame('application/pdf', $result['attachment']['mime']);
        self::assertSame('text_pdf', $result['attachment']['format']);
    }

    public function testZpSkodaUsesTheExtractablePdf(): void
    {
        $submissionId = $this->readySubmission('pdf', '209');

        $result = $this->isds->enqueue(
            $this->supplierId,
            $submissionId,
            '209',
            null,
        );

        self::assertSame('5kpadkp', $result['recipient']['box_id']);
        self::assertSame('application/pdf', $result['attachment']['mime']);
        self::assertSame('text_pdf', $result['attachment']['format']);
        self::assertSame(hash('sha256', self::PDF), $result['attachment']['sha256']);
    }

    public function testVozpBulkNotificationUsesTheCentralBox(): void
    {
        $submissionId = $this->readyBulkNotificationSubmission('vozp-hoz', '201', pdf: true);

        $result = $this->isds->enqueue($this->supplierId, $submissionId, '201', null);

        self::assertTrue($result['created']);
        self::assertSame('p3aaext', $result['recipient']['box_id']);
        self::assertSame('p3aaext', $result['row']['recipient_box_id']);
    }

    public function testVozpBulkNotificationPreservesCompanyRecipientOverrides(): void
    {
        $recipients = new SubmissionRecipientRepository($this->db);
        $override = [
            'code' => 'zp_vozp_201',
            'name' => 'Firemní příjemce VoZP',
            'kind' => 'health_insurer',
            'isds_box_id' => 'abc1234',
            'source_url' => null,
            'source_note' => null,
            'is_active' => true,
        ];
        $recipients->upsertForSupplier($this->supplierId, $override, null);
        $firstId = $this->readyBulkNotificationSubmission('vozp-hoz-fallback', '201', pdf: true);
        $first = $this->isds->enqueue($this->supplierId, $firstId, '201', null);
        self::assertSame('abc1234', $first['recipient']['box_id']);

        $override['code'] = 'zp_vozp_hoz_201';
        $override['isds_box_id'] = 'def5678';
        $recipients->upsertForSupplier($this->supplierId, $override, null);
        $secondId = $this->readyBulkNotificationSubmission('vozp-hoz-explicit', '201', pdf: true);
        $second = $this->isds->enqueue($this->supplierId, $secondId, '201', null);
        self::assertSame('def5678', $second['recipient']['box_id']);

        $ppzId = $this->readySubmission('vozp-ppz-override', '201');
        $ppz = $this->isds->enqueue($this->supplierId, $ppzId, '201', null);
        self::assertSame('abc1234', $ppz['recipient']['box_id']);
    }

    public function testVozpBulkNotificationRequiresReviewOfAnExistingUnsentMessage(): void
    {
        $submissionId = $this->readyBulkNotificationSubmission('vozp-hoz-old-route', '201', pdf: true);
        $repository = new PayrollSubmissionRepository($this->db);
        $artifactId = $repository->findOutboundPdfArtifactId($this->supplierId, 'production', $submissionId);
        self::assertNotNull($artifactId);
        $recipient = (new SubmissionRecipientRepository($this->db))->findVisibleByCode($this->supplierId, 'zp_vozp_201');
        self::assertNotNull($recipient);
        $subject = 'Historické HOZ VoZP';
        $old = $this->outbox->enqueue(
            $this->supplierId,
            'production',
            'isds',
            HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
            'payroll_submission',
            $artifactId,
            (int) $recipient['id'],
            $subject,
            null,
        );

        foreach ([
            fn () => $this->isds->enqueue($this->supplierId, $submissionId, '201', null),
            fn () => $this->outbox->artifactFor($this->supplierId, (int) $old['row']['id']),
            fn () => $this->container->get(SubmissionArtifactResolver::class)->assertStillDispatchable(
                $this->supplierId, 'payroll_submission', $artifactId, ownMessageId: (int) $old['row']['id'],
            ),
        ] as $tryDispatch) {
            try {
                $tryDispatch();
                self::fail('Před použitím původní zprávy je třeba prověřit příjemce.');
            } catch (SubmissionChannelException $e) {
                self::assertSame('health_submission_recipient_changed', $e->errorCode);
            }
        }
        $history = $this->outbox->cancel($this->supplierId, (int) $old['row']['id']);
        self::assertSame('uhff5yj', $history['recipient_box_id']);
        self::assertSame($subject, $history['subject']);
        $result = $this->isds->enqueue($this->supplierId, $submissionId, '201', null);
        self::assertTrue($result['created']);
        self::assertNotSame((int) $old['row']['id'], $result['outbox_id']);
        self::assertSame('p3aaext', $result['recipient']['box_id']);
        $replay = $this->isds->enqueue($this->supplierId, $submissionId, '201', null);
        self::assertFalse($replay['created']);
        self::assertSame($result['outbox_id'], $replay['outbox_id']);
        $historical = $this->outbox->artifactFor($this->supplierId, (int) $old['row']['id']);
        self::assertSame(self::PDF, $historical['bytes']);
    }

    public function testVozpLegacyGeneralBoxDoesNotOverrideExplicitHozSelection(): void
    {
        $recipients = new SubmissionRecipientRepository($this->db);
        $override = [
            'code' => 'zp_vozp_201',
            'name' => 'Firemní příjemce VoZP',
            'kind' => 'health_insurer',
            'isds_box_id' => 'uhff5yj',
            'source_url' => null,
            'source_note' => null,
            'is_active' => true,
        ];
        $recipients->upsertForSupplier($this->supplierId, $override, null);
        $submissionId = $this->readyBulkNotificationSubmission('vozp-hoz-legacy-fallback', '201', pdf: true);
        $first = $this->isds->enqueue($this->supplierId, $submissionId, '201', null);
        self::assertSame('p3aaext', $first['recipient']['box_id']);
        $override['code'] = 'zp_vozp_hoz_201';
        $recipients->upsertForSupplier($this->supplierId, $override, null);
        $secondId = $this->readyBulkNotificationSubmission('vozp-hoz-deliberate-old-box', '201', pdf: true);
        $second = $this->isds->enqueue($this->supplierId, $secondId, '201', null);
        self::assertSame('uhff5yj', $second['recipient']['box_id']);
    }

    public function testRbpUsesTheFrozenXmlAttachment(): void
    {
        $result = $this->isds->enqueue(
            $this->supplierId,
            $this->readySubmission('rbp-xml', '213'),
            '213',
            null,
        );

        self::assertSame('edyadmh', $result['recipient']['box_id']);
        self::assertSame('application/xml', $result['attachment']['mime']);
        self::assertSame('xml', $result['attachment']['format']);
    }

    public function testEnqueueKeepsTheFormatFrozenWhenTheCalendarMoves(): void
    {
        $submissionId = $this->readySubmission('frozen-vzp-pdf', '111');
        $this->clock->modify('+130 days');

        $result = $this->isds->enqueue(
            $this->supplierId,
            $submissionId,
            '111',
            null,
        );

        self::assertSame('application/pdf', $result['attachment']['mime']);
        self::assertSame('text_pdf', $result['attachment']['format']);
    }

    public function testLegacyUnfrozenAttachmentFailsClosed(): void
    {
        $submissionId = $this->readySubmission('legacy-unfrozen', '205', false);

        try {
            $this->isds->enqueue($this->supplierId, $submissionId, '205', null);
            self::fail('Staré podání bez zmrazeného formátu se nesmí odhadovat.');
        } catch (SubmissionChannelException $exception) {
            self::assertSame(
                'health_submission_attachment_unfrozen',
                $exception->errorCode,
            );
        }
    }

    public function testRecipientDatabaseIsTheSingleRuntimeSourceOfTruth(): void
    {
        $submissionId = $this->readySubmission('e');
        $this->db->pdo()->prepare(
            "UPDATE submission_recipients SET isds_box_id = 'aaaaaaa'
              WHERE supplier_id IS NULL AND code = 'zp_cpzp_205'",
        )->execute();

        $result = $this->isds->enqueue(
            $this->supplierId,
            $submissionId,
            self::INSURER,
            null,
        );

        self::assertSame('aaaaaaa', $result['recipient']['box_id']);
    }

    public function testAnotherSupplierCannotEnqueueForeignSubmission(): void
    {
        $foreignSupplierId = $this->createIsolatedSupplier(
            $this->db->pdo(),
            $this->supplierId,
        );
        $submissionId = $this->readySubmission('foreign-tenant');

        try {
            $this->isds->enqueue(
                $foreignSupplierId,
                $submissionId,
                self::INSURER,
                null,
            );
            self::fail('Cizí tenant nesmí zařadit podání do ISDS.');
        } catch (SubmissionChannelException $exception) {
            self::assertSame(
                'health_submission_not_found',
                $exception->errorCode,
            );
        }
    }

    /**
     * Jádro rozšíření zadání: HOZ šlo dřív jen stáhnout, teď se zařazuje do
     * ISDS fronty stejnou cestou jako PPZ — jen s jiným předmětem zprávy
     * (`HOZ`, ne `PPPZ`, protože ta zkratka je doložená jen pro přehled).
     */
    public function testBulkNotificationCanBeEnqueuedIntoIsdsQueueTooWithDistinctSubject(): void
    {
        $submissionId = $this->readyBulkNotificationSubmission('hoz-a');

        $result = $this->isds->enqueue(
            $this->supplierId,
            $submissionId,
            self::INSURER,
            null,
        );

        self::assertSame('mk5ab8i', $result['recipient']['box_id']);
        self::assertStringStartsWith('HOZ ', $result['subject']);
        self::assertStringNotContainsString('PPPZ', $result['subject']);
        self::assertSame(
            HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
            $result['row']['agenda_code'],
        );
    }

    public function testBulkNotificationForAnotherInsurerCannotBeAdopted(): void
    {
        $submissionId = $this->readyBulkNotificationSubmission('hoz-b');

        $this->expectException(SubmissionChannelException::class);
        $this->expectExceptionMessage('nepatří zvolené zdravotní pojišťovně');
        $this->isds->enqueue($this->supplierId, $submissionId, '207', null);
    }

    public function testEnqueueApiChecksTheIntendedTargetBeforeCreatingAnOutboxMessage(): void
    {
        $submission = $this->readySubmission('intended-scope', revisionId: 42);
        $states = $this->createStub(PayrollModuleStateRepository::class);
        $states->method('get')->willReturn(['status' => 'active']);
        $access = $this->createStub(PayrollModuleAccess::class);
        $access->method('isEnabled')->willReturn(true);
        $action = new PayrollHealthInsuranceIsdsAction($this->isds, $access, new PayrollProductionGate($states));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/payroll/submissions/' . $submission . '/health-isds/205')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        $response = static fn () => (new ResponseFactory())->createResponse();
        $args = ['submissionId' => (string) $submission, 'insurerCode' => '205'];
        self::assertSame(422, $action->enqueue($request, $response(), $args)->getStatusCode());

        $target = [
            'supplier_id' => $this->supplierId,
            'environment' => 'production',
            'agenda_code' => 'PPZ_2026',
            'period' => '2026-07',
            'revision_id' => 42,
        ];
        foreach ([
            ['supplier_id' => $this->supplierId + 1],
            ['environment' => 'test'],
            ['period' => '2026-08'],
            ['revision_id' => 43],
            ['agenda_code' => 'HOZ_2026', 'revision_id' => null],
        ] as $change) {
            $rejected = $action->enqueue($request->withParsedBody(array_replace($target, $change)), $response(), $args);
            self::assertSame(409, $rejected->getStatusCode());
            self::assertSame('health_submission_scope_mismatch', json_decode((string) $rejected->getBody(), true)['error']['code']);
        }
        $repository = new PayrollSubmissionRepository($this->db);
        self::assertNull($repository->findDispatchOutboxForSubmission($this->supplierId, 'production', $submission));
        self::assertSame(200, $action->enqueue($request->withParsedBody($target), $response(), $args)->getStatusCode());
        self::assertNotNull($repository->findDispatchOutboxForSubmission($this->supplierId, 'production', $submission));
    }

    public function testInvalidPpzUnderItsStoredSchemaCannotEnterIsdsOutbox(): void
    {
        $submission = $this->readySubmission('invalid-archived-ppz', storedSchemaVersion: '2025-v8');
        try {
            $this->isds->enqueue($this->supplierId, $submission, self::INSURER, null);
            self::fail('Uložené PPZ musí projít ověřením ve své původní verzi XSD.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('health_submission_reprepare_required', $e->errorCode);
        }
        $repository = new PayrollSubmissionRepository($this->db);
        self::assertNull($repository->findDispatchOutboxForSubmission($this->supplierId, 'production', $submission));
    }

    public function testVzpPpzPreparedInDecemberStaysTheSamePdfInJanuary(): void
    {
        $this->clock->modify('2026-12-31 23:59:59');
        $legacy = $this->readySubmission('vzp-ppz-decem-pdf', '111');
        $queued = $this->isds->enqueue($this->supplierId, $legacy, '111', null);
        $id = $queued['outbox_id'];
        self::assertFalse($queued['attachment']['review_required']);
        $frozen = $this->outbox->artifactFor($this->supplierId, $id);
        $this->clock->sleep(1);
        $review = $this->isds->enqueue($this->supplierId, $legacy, '111', null);
        self::assertFalse($review['attachment']['review_required']);
        self::assertFalse($review['created']);
        self::assertSame($id, $review['outbox_id']);
        self::assertSame($frozen, $this->outbox->artifactFor($this->supplierId, $id));
        $zpmv = $this->readySubmission('zpmv-ppz-unchanged', '211');
        $queued = $this->isds->enqueue($this->supplierId, $zpmv, '211', null);
        self::assertSame('text_pdf', $queued['attachment']['format']);
        self::assertFalse($queued['attachment']['review_required']);
    }

    public function testVzpHozTakesPdfInJanuaryButNotXmlAlone(): void
    {
        $pdf = $this->readyBulkNotificationSubmission('december-pdf', '111', pdf: true);
        $this->clock->modify('2027-01-01');
        self::assertSame('text_pdf', $this->isds->enqueue($this->supplierId, $pdf, '111', null)['attachment']['format']);

        $xmlOnly = $this->readyBulkNotificationSubmission('xml-alone', '111', vzp4: true);
        $this->expectExceptionObject(new SubmissionChannelException(
            'health_submission_reprepare_required',
            'Pojišťovna teď přijímá HOZ v jiném formátu přílohy, než v jakém je tato příprava.'
                . ' Na záložce Zdravotní pojišťovny vyberte události a sestavte nové hromadné oznámení (HOZ).'
                . ' Původní přípravu můžete zrušit ve frontě podání.',
            409,
        ));
        $this->isds->enqueue($this->supplierId, $xmlOnly, '111', null);
    }

    public function testPdfWithXmlInTheOldSchemaIsNotDispatched(): void
    {
        $this->clock->modify('2027-01-04');
        $stale = $this->readyBulkNotificationSubmission('stale-xml', '111', pdf: true, both: true);

        try {
            $this->isds->enqueue($this->supplierId, $stale, '111', null);
            self::fail('Ani druhá příloha nesmí odejít ve staré struktuře.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('health_submission_reprepare_required', $e->errorCode);
            self::assertStringContainsString('4.0', $e->getMessage());
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['111'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['201'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['209'])]
    public function testPdfAndXmlLeaveInOneMessage(string $insurer): void
    {
        $this->clock->modify('2027-01-04');
        $submission = $this->readyBulkNotificationSubmission('both', $insurer, pdf: true, vzp4: $insurer === '111', both: true);
        $queued = $this->isds->enqueue($this->supplierId, $submission, $insurer, $this->userId);
        $id = (int) $queued['outbox_id'];
        self::assertSame('text_pdf_and_xml', $queued['attachment']['format']);
        self::assertFalse($queued['attachment']['review_required']);

        $listed = array_column($this->outbox->listPageForSupplier($this->supplierId, 'production', 50, 0)['items'], null, 'id')[$id];
        $pdf = $this->outbox->artifactFor($this->supplierId, $id);
        $xml = $this->outbox->artifactFor($this->supplierId, $id, true);
        self::assertSame($queued['attachment']['companion_filename'], $listed['companion_filename']);
        self::assertSame($listed['companion_filename'], $xml['filename']);

        $transport = new FakeIsdsTransport();
        $result = $this->dispatchByIsds($transport, $id);

        self::assertTrue($result['dispatched'], (string) ($result['row']['last_error_message'] ?? ''));
        self::assertCount(1, $transport->sentMessages);
        self::assertSame([
            ['filename' => $pdf['filename'], 'mime' => 'application/pdf', 'bytes' => self::PDF],
            ['filename' => $xml['filename'], 'mime' => 'application/xml', 'bytes' => self::XML],
        ], $transport->sentMessages[0]['files']);
        self::assertStringEndsWith('.pdf', $pdf['filename']);
        self::assertStringEndsWith('.xml', $xml['filename']);
    }

    public function testSingleAttachmentHasNoCompanion(): void
    {
        $id = (int) $this->isds->enqueue($this->supplierId, $this->readySubmission('single', '211'), '211', $this->userId)['outbox_id'];
        $transport = new FakeIsdsTransport();
        self::assertTrue($this->dispatchByIsds($transport, $id)['dispatched']);
        self::assertCount(1, $transport->sentMessages[0]['files']);

        $this->expectException(SubmissionChannelException::class);
        $this->outbox->artifactFor($this->supplierId, $id, true);
    }

    public function testHozFormatThatDoesNotChangeStaysSendableInJanuary(): void
    {
        $pdf = $this->readyBulkNotificationSubmission('unchanged', '211', xml: self::XML, pdf: true);
        $xml = $this->readyBulkNotificationSubmission('unchanged', '205');
        $this->clock->modify('2027-01-04');

        self::assertSame('text_pdf', $this->isds->enqueue($this->supplierId, $pdf, '211', null)['attachment']['format']);
        self::assertSame('xml', $this->isds->enqueue($this->supplierId, $xml, '205', null)['attachment']['format']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['111'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['201'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['209'])]
    public function testHozQueuedInDecemberAsPdfStillLeavesInJanuary(string $insurer): void
    {
        $this->clock->modify('2026-12-31 23:59:59');
        $submission = $this->readyBulkNotificationSubmission('queued-december-pdf', $insurer, pdf: true);
        $id = (int) $this->isds->enqueue($this->supplierId, $submission, $insurer, $this->userId)['outbox_id'];

        $this->clock->sleep(1);
        $transport = new FakeIsdsTransport();
        self::assertTrue($this->dispatchByIsds($transport, $id)['dispatched']);
        self::assertSame(['application/pdf'], array_column($transport->sentMessages[0]['files'], 'mime'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['201'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['209'])]
    public function testHozPreparedInJanuaryIsDispatchedAsXml(string $insurer): void
    {
        $this->clock->modify('2027-01-04');
        $submission = $this->readyBulkNotificationSubmission('january-xml', $insurer, vzp4: $insurer === '111');
        $id = (int) $this->isds->enqueue($this->supplierId, $submission, $insurer, $this->userId)['outbox_id'];

        $transport = new FakeIsdsTransport();
        $result = $this->dispatchByIsds($transport, $id);

        self::assertTrue($result['dispatched'], (string) ($result['row']['last_error_message'] ?? ''));
        self::assertCount(1, $transport->sentMessages);
        self::assertSame('application/xml', $this->outbox->artifactFor($this->supplierId, $id)['mime']);
        self::assertSame(
            'submitted',
            (new PayrollSubmissionRepository($this->db))->findSubmission($this->supplierId, $submission)['status'],
        );
    }

    public function testCancelledMessageLeavesRoomForANewOneButASentOneDoesNot(): void
    {
        $submission = $this->readyBulkNotificationSubmission('cancelled-message', '205');
        $first = (int) $this->isds->enqueue($this->supplierId, $submission, '205', $this->userId)['outbox_id'];
        self::assertFalse($this->isds->enqueue($this->supplierId, $submission, '205', $this->userId)['created']);
        $this->outbox->cancel($this->supplierId, $first);

        $second = $this->isds->enqueue($this->supplierId, $submission, '205', $this->userId);
        self::assertTrue($second['created']);
        self::assertNotSame($first, $second['outbox_id']);
        self::assertTrue($this->dispatchByIsds(new FakeIsdsTransport(), (int) $second['outbox_id'])['dispatched']);

        $evidence = $this->readyBulkNotificationSubmission('cancelled-with-evidence', '213');
        $cancelled = (int) $this->isds->enqueue($this->supplierId, $evidence, '213', $this->userId)['outbox_id'];
        $this->outbox->cancel($this->supplierId, $cancelled);
        $this->db->pdo()->prepare(
            'UPDATE submission_outbox SET external_message_id = "700100300", row_version = row_version + 1 WHERE id = ?',
        )->execute([$cancelled]);
        try {
            $this->isds->enqueue($this->supplierId, $evidence, '213', $this->userId);
            self::fail('Zrušená zpráva se stopou odeslání nesmí uvolnit druhé odeslání.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('health_submission_already_dispatched', $e->errorCode);
        }
    }

    /** @return array<string,mixed> */
    private function dispatchByIsds(FakeIsdsTransport $transport, int $outboxId): array
    {
        $sender = new SubmissionOutboxService(
            new SubmissionOutboxRepository($this->db),
            new SubmissionOutboxAttemptRepository($this->db),
            new SubmissionRecipientRepository($this->db),
            new SubmissionChannelRegistry($this->container->get(EpoChannel::class), new IsdsChannel($transport)),
            $this->container->get(SubmissionArtifactResolver::class),
            $this->container->get(SubmissionArtifactValidator::class),
            new NullLogger(),
            $this->container->get(PayrollSubmissionDispatchProjection::class),
        );

        return $sender->confirmAndSend(
            $this->supplierId,
            $outboxId,
            $this->userId,
            new ChannelContext($this->supplierId, 'production', new ChannelCredentials('zzzzzzz', 'certificate')),
        );
    }

    public function testOzpHozRequiresTheNewXmlForJanuaryIsdsQueue(): void
    {
        $legacy = $this->readyBulkNotificationSubmission('ozp-december-xml', '207');
        $this->clock->modify('2027-01-01');

        try {
            $this->isds->enqueue($this->supplierId, $legacy, '207', null);
            self::fail('Příloha HOZ musí odpovídat formátu účinnému v den zařazení.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('health_submission_reprepare_required', $e->errorCode);
        }

        $fresh = $this->readyBulkNotificationSubmission('ozp-january-xml', '207', vzp4: true);
        $ready = $this->isds->enqueue($this->supplierId, $fresh, '207', null);
        self::assertSame('q9iadw9', $ready['recipient']['box_id']);
        self::assertSame('xml', $ready['attachment']['format']);
    }

    public function testHozQueueGuardsAgainstOverlappingDutiesButAllowsDisjointBatches(): void
    {
        $line = static fn (string $code, string $date): string =>
            '<HOZ><zmenaZamestance><kodzmeny>' . $code . '</kodzmeny><datumZmeny>' . $date
            . '</datumZmeny><cisloPojistence>9001011234</cisloPojistence><jmeno>Jana</jmeno>'
            . '<prijmeni>Testovací</prijmeni></zmenaZamestance></HOZ>';
        $first = $this->readyBulkNotificationSubmission('first-p', xml: $line('P', '2026-07-05'));
        $overlap = $this->readyBulkNotificationSubmission('another-p', xml: $line('P', '2026-07-05'));
        $disjoint = $this->readyBulkNotificationSubmission('later-o', xml: $line('O', '2026-07-31'));
        self::assertTrue($this->isds->enqueue($this->supplierId, $first, '205', null)['created']);
        self::assertFalse($this->isds->enqueue($this->supplierId, $first, '205', null)['created']);
        self::assertTrue($this->isds->enqueue($this->supplierId, $disjoint, '205', null)['created']);
        try {
            $this->isds->enqueue($this->supplierId, $overlap, '205', null);
            self::fail('Totéž P nesmí vzniknout ve dvou odchozích zprávách.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('health_submission_duplicate_duty', $e->errorCode);
        }
    }

    private function sentSubmission(string $key, string $insurer = self::INSURER): int
    {
        $submissionId = $this->readySubmission($key, $insurer);
        $queued = $this->isds->enqueue($this->supplierId, $submissionId, $insurer, null);
        $this->outbox->markSentManually(
            $this->supplierId,
            (int) $queued['outbox_id'],
            $this->userId,
            (string) random_int(100000000, 999999999),
        );

        return $submissionId;
    }

    private function outboxIdOf(int $submissionId): int
    {
        $row = (new PayrollSubmissionRepository($this->db))->findDispatchOutboxForSubmission(
            $this->supplierId,
            'production',
            $submissionId,
        );
        self::assertNotNull($row);

        return (int) $row['id'];
    }

    private function obligationStatus(int $submissionId): string
    {
        $obligation = (new PayrollSubmissionRepository($this->db))->findObligationOfSubmission(
            $this->supplierId,
            'production',
            $submissionId,
        );
        self::assertNotNull($obligation);

        return $obligation['status'];
    }

    private function readyBulkNotificationSubmission(
        string $key,
        string $insurer = self::INSURER,
        string $xml = self::XML,
        bool $pdf = false,
        bool $vzp4 = false,
        bool $both = false,
    ): int {
        $obligation = $this->obligations->register(
            $this->supplierId,
            HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
            'employer',
            'health_bulk_notification:2026-07:' . $insurer,
            '2026-07-01',
            '2026-07-31',
            'regular',
            'health_portal',
            HealthInsuranceSubmissionService::SOURCE_EVENT_BULK_NOTIFICATION,
            'synthetic-hoz:' . $key . ':' . $insurer,
            str_repeat('a', 64),
            '2026-07-05',
            '2026-07-13',
            'calendar_days',
            'health-bulk-notification-test',
            str_repeat('b', 64),
            'health-hoz-isds-obligation:' . $key . ':' . $insurer,
            environment: 'production',
        );
        $submission = $this->submissions->prepare(
            $this->supplierId,
            $obligation['id'],
            'regular',
            'health_portal',
            str_repeat('c', 64),
            'health-hoz-isds-submission:' . $key . ':' . $insurer,
            environment: 'production',
        );
        $artifact = $this->submissions->storeArtifact(
            $this->supplierId,
            (int) $submission['id'],
            (int) $submission['row_version'],
            null,
            'outbound_xml',
            'outbound',
            'application/xml',
            $xml,
            $vzp4 ? 'vzp-hoz-4.0' : '2026.1',
            $both || $vzp4 || in_array($insurer, ['205', '207', '213'], true) || (!$pdf && in_array($insurer, ['201', '209'], true))
                ? 'health-isds-attachment.v1:xml'
                : null,
            'health_portal',
            'health-hoz-isds-artifact:' . $key . ':' . $insurer,
        );
        if ($pdf) {
            $artifact = $this->submissions->storeArtifact(
                $this->supplierId, (int) $submission['id'], (int) $artifact['submission_row_version'], null,
                'outbound_pdf', 'outbound', 'application/pdf', self::PDF, null,
                'health-isds-attachment.v1:text_pdf', 'health_portal',
                'health-hoz-isds-pdf-artifact:' . $key . ':' . $insurer,
            );
        }
        $validated = $this->submissions->transition(
            $this->supplierId,
            (int) $submission['id'],
            (int) $artifact['submission_row_version'],
            'validated',
        );
        $this->submissions->transition(
            $this->supplierId,
            (int) $submission['id'],
            (int) $validated['row_version'],
            'ready',
        );

        return (int) $submission['id'];
    }

    private function readySubmission(
        string $key,
        string $insurer = self::INSURER,
        bool $freezeAttachment = true,
        ?int $revisionId = null,
        string $storedSchemaVersion = '2026.1',
    ): int
    {
        $obligation = $this->obligations->register(
            $this->supplierId,
            HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
            'payroll_run',
            'payroll_run:synthetic:' . $insurer,
            '2026-07-01',
            '2026-07-31',
            'regular',
            'health_portal',
            HealthInsuranceSubmissionService::SOURCE_EVENT_OVERVIEW,
            $revisionId === null ? 'synthetic-health-overview:' . $key . ':' . $insurer
                : "payroll_health_payment_overview:{$revisionId}:{$insurer}",
            str_repeat('a', 64),
            '2026-08-01',
            '2026-08-20',
            'calendar_days',
            'health-overview-test',
            str_repeat('b', 64),
            'health-isds-obligation:' . $key . ':' . $insurer,
            environment: 'production',
        );
        $submission = $this->submissions->prepare(
            $this->supplierId,
            $obligation['id'],
            'regular',
            'health_portal',
            str_repeat('c', 64),
            'health-isds-submission:' . $key . ':' . $insurer,
            environment: 'production',
        );
        $artifact = $this->submissions->storeArtifact(
            $this->supplierId,
            (int) $submission['id'],
            (int) $submission['row_version'],
            null,
            'outbound_xml',
            'outbound',
            'application/xml',
            self::XML,
            $storedSchemaVersion,
            $freezeAttachment
                && ($insurer === '205' || $insurer === '207' || $insurer === '213')
                ? 'health-isds-attachment.v1:xml'
                : null,
            'health_portal',
            'health-isds-artifact:' . $key . ':' . $insurer,
        );
        $pdfArtifact = $this->submissions->storeArtifact(
            $this->supplierId,
            (int) $submission['id'],
            (int) $artifact['submission_row_version'],
            null,
            'outbound_pdf',
            'outbound',
            'application/pdf',
            self::PDF,
            null,
            $freezeAttachment
                && in_array($insurer, ['111', '201', '209', '211'], true)
                ? 'health-isds-attachment.v1:text_pdf'
                : null,
            'health_portal',
            'health-isds-pdf-artifact:' . $key . ':' . $insurer,
        );
        $validated = $this->submissions->transition(
            $this->supplierId,
            (int) $submission['id'],
            (int) $pdfArtifact['submission_row_version'],
            'validated',
        );
        $this->submissions->transition(
            $this->supplierId,
            (int) $submission['id'],
            (int) $validated['row_version'],
            'ready',
        );

        return (int) $submission['id'];
    }
}
