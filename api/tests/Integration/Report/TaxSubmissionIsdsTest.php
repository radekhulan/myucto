<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Report;

use MyInvoice\Action\Report\TaxSubmissionIsdsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Epo\EpoStepUpService;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxAttemptRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Repository\TaxSubmissionEpoRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Epo\EpoSubmissionException;
use MyInvoice\Service\Epo\EpoSubmissionService;
use MyInvoice\Service\Epo\Isds\TaxIsdsRouting;
use MyInvoice\Service\Epo\Isds\TaxSubmissionDispatchProjection;
use MyInvoice\Service\Epo\Isds\TaxSubmissionIsdsService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionDispatchProjection;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\TaxSubmissionArchiver;
use MyInvoice\Service\Submission\Channel\ChannelContext;
use MyInvoice\Service\Submission\Channel\ChannelCredentials;
use MyInvoice\Service\Submission\Channel\Epo\EpoChannel;
use MyInvoice\Service\Submission\Channel\Isds\IsdsChannel;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\SubmissionArtifactResolver;
use MyInvoice\Service\Submission\SubmissionArtifactValidator;
use MyInvoice\Service\Submission\SubmissionChannelRegistry;
use MyInvoice\Service\Submission\SubmissionOutboxService;
use MyInvoice\Tests\Support\FakeIsdsTransport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Daňové podání datovou schránkou: směrování na schránku FÚ, zařazení do fronty,
 * odeslání, promítnutí do `tax_submissions` a jeden kanál na jeden snapshot.
 */
#[Group('integration')]
final class TaxSubmissionIsdsTest extends TestCase
{
    private ContainerInterface $container;
    private Connection $db;
    private TaxSubmissionRepository $submissions;
    private TaxSubmissionEpoRepository $epo;
    private TaxSubmissionIsdsService $isds;
    private TaxIsdsRouting $routing;
    private FakeIsdsTransport $transport;
    private SubmissionOutboxService $sender;
    private int $supplierId;
    private int $userId;
    private int $year;
    private int $month;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }

        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->submissions = $this->container->get(TaxSubmissionRepository::class);
        $this->epo = $this->container->get(TaxSubmissionEpoRepository::class);
        $this->isds = $this->container->get(TaxSubmissionIsdsService::class);
        $this->routing = $this->container->get(TaxIsdsRouting::class);

        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->userId === 0) {
            $this->markTestSkipped('V DB chybí uživatel.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createSupplier('461');

        $previous = new \DateTimeImmutable('first day of last month');
        $this->year = (int) $previous->format('Y');
        $this->month = (int) $previous->format('n');

        $this->transport = new FakeIsdsTransport();
        $this->sender = new SubmissionOutboxService(
            new SubmissionOutboxRepository($this->db),
            new SubmissionOutboxAttemptRepository($this->db),
            new SubmissionRecipientRepository($this->db),
            new SubmissionChannelRegistry(
                $this->container->get(EpoChannel::class),
                new IsdsChannel($this->transport),
            ),
            $this->container->get(SubmissionArtifactResolver::class),
            $this->container->get(SubmissionArtifactValidator::class),
            new NullLogger(),
            $this->container->get(PayrollSubmissionDispatchProjection::class),
            $this->container->get(TaxSubmissionDispatchProjection::class),
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testVatReturnGoesToTaxOfficeOfXmlAndSendingMarksItSubmitted(): void
    {
        $submissionId = $this->vatReturn();

        $queued = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);

        self::assertSame('fu_461', $queued['recipient']['code']);
        self::assertSame('qdhny4c', $queued['recipient']['box_id']);
        self::assertSame('office_code', $queued['recipient']['source']);
        self::assertSame('461', $queued['xml_office_code']);
        self::assertFalse($queued['office_mismatch']);
        self::assertSame(
            sprintf('Přiznání k DPH za %02d/%d, řádné, DIČ CZ12345678', $this->month, $this->year),
            $queued['subject'],
        );
        self::assertSame('DPHDP3', $queued['row']['agenda_code']);
        self::assertSame(
            TaxSubmissionEpoRepository::BLOCK_ISDS_PENDING,
            $this->epo->deletionBlocker($submissionId, $this->supplierId),
        );

        $again = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
        self::assertFalse($again['created'], 'Opakované zařazení vrací tutéž zprávu.');
        self::assertSame($queued['outbox_id'], $again['outbox_id']);

        $sent = $this->sender->confirmAndSend(
            $this->supplierId,
            $queued['outbox_id'],
            $this->userId,
            $this->context(),
        );

        self::assertTrue($sent['dispatched'], (string) ($sent['row']['last_error_message'] ?? ''));
        self::assertCount(1, $this->transport->sentMessages);
        self::assertSame('qdhny4c', $this->transport->sentMessages[0]['recipient']);
        $submission = $this->submissions->find($submissionId, $this->supplierId);
        self::assertNotNull($submission);
        self::assertSame('submitted', $submission['status']);
        self::assertSame('ISDS DM-1000', $submission['submission_ref']);
        self::assertNotNull($submission['submitted_at']);
        self::assertSame(
            TaxSubmissionEpoRepository::BLOCK_SUBMITTED,
            $this->epo->deletionBlocker($submissionId, $this->supplierId),
        );
        $enriched = $this->epo->enrich([$submission], $this->supplierId)[0];
        self::assertSame('sent', $enriched['isds_dispatch']['dispatch_state']);
        self::assertSame('DM-1000', $enriched['isds_dispatch']['external_message_id']);
    }

    public function testQueuedSnapshotBlocksEpoHandoff(): void
    {
        $submissionId = $this->vatReturn();
        self::assertNull($this->epo->activeIsdsDispatch($submissionId, $this->supplierId));
        $queued = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);

        // Na tuhle podmínku se ptá předání do EPO i přímé EPO podání; samotné
        // createHandoff() si otevírá vlastní transakci, kterou test v transakci nespustí.
        $active = $this->epo->activeIsdsDispatch($submissionId, $this->supplierId);
        self::assertNotNull($active);
        self::assertSame($queued['outbox_id'], (int) $active['id']);

        $this->sender->cancel($this->supplierId, $queued['outbox_id']);
        self::assertNull(
            $this->epo->activeIsdsDispatch($submissionId, $this->supplierId),
            'Zrušená zpráva snapshot pro EPO uvolní.',
        );
        self::assertNull($this->epo->deletionBlocker($submissionId, $this->supplierId));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, 'handoff_created'])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, 'awaiting_confirmation'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, 'awaiting_confirmation'])]
    public function testEpoPreviewAllowsSendingTheSameArchivedXmlByDataBox(bool $incomeTax, string $status): void
    {
        $id = $incomeTax ? $this->incomeTaxReturn()[0] : $this->vatReturn();
        $xml = $this->submissions->find($id, $this->supplierId)['xml_content'];
        $this->db->pdo()->prepare(
            "INSERT INTO tax_submission_attempts
                (supplier_id, tax_submission_id, channel, epo_environment, status,
                 idempotency_key, request_sha256, requested_by, handoff_expires_at)
             VALUES (?, ?, 'epo_assisted', 'production', ?, ?, ?, ?, NOW() + INTERVAL 1 HOUR)"
        )->execute([$this->supplierId, $id, $status, bin2hex(random_bytes(16)), hash('sha256', $xml), $this->userId]);

        $queued = $this->isds->enqueue($this->supplierId, $id, $this->userId);
        self::assertSame(hash('sha256', $xml), $queued['attachment']['sha256']);
        $sent = $this->sender->confirmAndSend($this->supplierId, $queued['outbox_id'], $this->userId, $this->context());
        self::assertTrue($sent['dispatched'], $sent['row']['last_error_message'] ?? '');
        self::assertCount(1, $this->transport->sentMessages);
        self::assertSame('submitted', $this->submissions->find($id, $this->supplierId)['status']);
        $this->assertCode('already_submitted', fn () => $this->isds->enqueue($this->supplierId, $id, $this->userId));
    }

    public function testPreviewDoesNotHideAnUncertainDirectSubmission(): void
    {
        $id = $this->vatReturn();
        foreach ([['epo_direct', 'uncertain'], ['epo_assisted', 'awaiting_confirmation']] as [$channel, $status]) {
            $this->db->pdo()->prepare("INSERT INTO tax_submission_attempts
                (supplier_id, tax_submission_id, channel, epo_environment, status, idempotency_key, request_sha256, requested_by)
                SELECT supplier_id, id, ?, 'production', ?, ?, xml_sha256, ? FROM tax_submissions WHERE id = ?")
                ->execute([$channel, $status, bin2hex(random_bytes(16)), $this->userId, $id]);
        }
        $this->assertCode('epo_attempt_active', fn () => $this->isds->enqueue($this->supplierId, $id, $this->userId));
        self::assertCount(0, $this->transport->sentMessages);
    }

    /** Mezi zařazením a odesláním někdo snapshot podal jinou cestou — fronta ho nepustí. */
    public function testSnapshotFiledMeanwhileIsNotSentAgain(): void
    {
        $submissionId = $this->vatReturn();
        $queued = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
        $this->container->get(TaxSubmissionArchiver::class)->markSubmitted(
            $submissionId,
            $this->supplierId,
            date('Y-m-d H:i:s'),
            'EPO 123',
            $this->userId,
        );

        $sent = $this->sender->confirmAndSend(
            $this->supplierId,
            $queued['outbox_id'],
            $this->userId,
            $this->context(),
        );

        self::assertFalse($sent['dispatched']);
        self::assertSame('failed', $sent['row']['dispatch_state']);
        self::assertSame('tax_submission_already_filed', $sent['row']['last_error_code']);
        self::assertSame([], $this->transport->sentMessages);
    }

    public function testRouteOverrideIsUsedReportedAndRequeueCancelsOldTarget(): void
    {
        $submissionId = $this->vatReturn();
        $sfu = (new SubmissionRecipientRepository($this->db))->findVisibleByCode($this->supplierId, 'fu_13');
        self::assertNotNull($sfu);

        $first = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
        $this->routing->saveRoutes($this->supplierId, ['vat' => (int) $sfu['id']], $this->userId);
        $routes = $this->routing->routes($this->supplierId);
        self::assertSame('fu_461', $routes['groups']['vat']['default']['code']);
        self::assertSame('fu_13', $routes['groups']['vat']['effective']['code']);
        self::assertSame('fu_461', $routes['groups']['kh']['effective']['code']);

        $second = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);

        self::assertSame('7cs8cge', $second['recipient']['box_id']);
        self::assertSame('override', $second['recipient']['source']);
        self::assertTrue($second['office_mismatch'], 'XML míří na FÚ 461, schránka na SFÚ.');
        $old = (new SubmissionOutboxRepository($this->db))->find($this->supplierId, $first['outbox_id']);
        self::assertSame('cancelled', $old['dispatch_state']);

        $this->routing->saveRoutes($this->supplierId, ['vat' => null], $this->userId);
        self::assertNull($this->routing->routes($this->supplierId)['groups']['vat']['override']);
    }

    /** Zrušení ze stránky podání uvolní snapshot; odeslanou zprávu zrušit nejde. */
    public function testCancelEndpointReleasesOnlyQueuedMessage(): void
    {
        $action = $this->container->get(TaxSubmissionIsdsAction::class);
        $submissionId = $this->vatReturn();
        $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);

        $response = $action->cancel($this->request($submissionId), new Psr7Response(), ['id' => (string) $submissionId]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertNull($this->epo->activeIsdsDispatch($submissionId, $this->supplierId));

        $queued = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
        self::assertTrue($queued['created'], 'Po zrušení jde snapshot zařadit znovu.');
        $this->sender->confirmAndSend($this->supplierId, $queued['outbox_id'], $this->userId, $this->context());

        $refused = $action->cancel($this->request($submissionId), new Psr7Response(), ['id' => (string) $submissionId]);
        self::assertSame(409, $refused->getStatusCode());
    }

    public function testUnsupportedFormIsRefused(): void
    {
        $submissionId = $this->submissions->archive(
            $this->supplierId,
            'ossei1',
            $this->year,
            null,
            1,
            '<?xml version="1.0"?><Pisemnost/>',
            [],
            'passed',
            [],
            $this->userId,
            'B',
            'downloaded',
        );

        $this->expectException(SubmissionChannelException::class);
        $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
    }

    /** Doručenka i zpráva FÚ se přiloží k podání jako důkazní artefakty. */
    public function testDeliveryReceiptIsArchivedWithTheSubmission(): void
    {
        $submissionId = $this->vatReturn();
        $queued = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
        $this->sender->confirmAndSend($this->supplierId, $queued['outbox_id'], $this->userId, $this->context());
        $documentId = $this->document('dorucenka');

        $this->sender->attachReceipt($this->supplierId, $queued['outbox_id'], $documentId, null, 'manual');

        $kinds = array_column($this->epo->artifacts($submissionId, $this->supplierId), 'artifact_kind');
        self::assertContains('isds_delivery_zfo', $kinds);
    }

    public function testOfficeCodeIsReadFromXml(): void
    {
        self::assertSame('13', TaxIsdsRouting::officeCodeFromXml(
            '<Pisemnost><DPPDP9><VetaD c_ufo_cil="13"/><VetaP c_ufo="451"/></DPPDP9></Pisemnost>',
        ));
        self::assertSame('452', TaxIsdsRouting::officeCodeFromXml('<Pisemnost><X><VetaP c_ufo="452"/></X></Pisemnost>'));
        self::assertNull(TaxIsdsRouting::officeCodeFromXml('<!DOCTYPE x><x/>'));
        self::assertSame('fu_13', TaxIsdsRouting::recipientCodeFor('13'));
        self::assertNull(TaxIsdsRouting::recipientCodeFor('2001'));
    }

    /** Neúspěšná zpráva jde poslat znovu, ale ne když novější zpráva téhož přiznání má nejistý výsledek. */
    public function testFailedMessageIsNotSentWhileItsSuccessorIsUncertain(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $first = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $claimed = $repo->claimForSending($this->supplierId, $first, $this->userId, null);
        $repo->markFailed($this->supplierId, $first, 'synthetic', 'Syntetická chyba.', (int) $claimed['row_version']);
        $second = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        self::assertNotSame($first, $second);
        $this->uncertain($second);

        $result = $this->sender->confirmAndSend($this->supplierId, $first, $this->userId, $this->context());
        self::assertFalse($result['dispatched']);
        self::assertSame('isds_dispatch_active', $result['row']['last_error_code']);
        self::assertSame([], $this->transport->sentMessages);
        self::assertSame($second, $this->epo->enrich([$this->submissions->find($submissionId, $this->supplierId)], $this->supplierId)[0]['isds_dispatch']['id']);
    }

    /** Zrušení převzetí změní vstupy přiznání, zpráva s jeho dřívějším XML proto už odejít nesmí, ani po nové finalizaci. */
    public function testMessageOfACancelledTakeoverIsNotSent(): void
    {
        [$submissionId, $xml] = $this->incomeTaxReturn();
        $returns = new \MyInvoice\Repository\TaxReturnRepository($this->db);
        $version = fn (): int => (int) $returns->find($this->supplierId, 2026, 'po')['row_version'];
        $this->db->pdo()->prepare("UPDATE income_tax_returns SET inputs = ? WHERE supplier_id = ? AND year = 2026")->execute([
            json_encode(['loss_carryforward' => 1000, 'filed_source' => ['period_to' => '2026-12-31']], JSON_THROW_ON_ERROR), $this->supplierId,
        ]);
        $waiting = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $refused = function () use ($waiting): void {
            $result = $this->sender->confirmAndSend($this->supplierId, $waiting, $this->userId, $this->context());
            self::assertFalse($result['dispatched']);
            self::assertSame(['failed', 'income_tax_filing_not_current'], [$result['row']['dispatch_state'], $result['row']['last_error_code']]);
            self::assertSame([], $this->transport->sentMessages);
        };

        self::assertNotNull($returns->reopen($this->supplierId, 2026, 'po', $version()));
        $this->container->get(\MyInvoice\Service\Migration\Shared\FiledDppoImporter::class)->cancel($this->supplierId, 2026, 'radne', 1, $version());
        self::assertSame([], $returns->find($this->supplierId, 2026, 'po')['inputs']);
        $refused();

        $row = $returns->find($this->supplierId, 2026, 'po');
        $snapshotId = $returns->createSnapshot((int) $row['id'], $this->supplierId, [], [], str_replace('790000', '791000', $xml), 'passed', [], $this->userId);
        self::assertNotNull($returns->finalize($this->supplierId, 2026, 'po', [], $version(), snapshotId: $snapshotId));
        $refused();
    }

    /** Dokud v datové schránce čeká koncept, tatáž zpráva neodejde jinou cestou, nejde zrušit ani smazat a dohledání ji neuzavře. */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testClaimedConceptStopsEveryOtherWay(bool $claim): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $this->pendingConcept($outboxId, $claim);
        self::assertSame('sending', $this->dispatch($submissionId)['dispatch_state']);
        self::assertNotNull($this->dispatch($submissionId)['confirmed_at']);
        self::assertFalse($this->sender->confirmAndSend($this->supplierId, $outboxId, $this->userId, $this->context())['dispatched']);
        self::assertSame([], $this->transport->sentMessages);
        $this->assertCode('submission_not_cancellable', fn () => $this->sender->cancel($this->supplierId, $outboxId));
        $this->assertCode('isds_dispatch_active', fn () => $this->isds->enqueue($this->supplierId, $submissionId, $this->userId));
        self::assertSame('sending', $this->sender->resolveUncertain($this->supplierId, $outboxId, $this->context())['dispatch_state']);
        self::assertNotNull($this->epo->deletionBlockers([$submissionId], $this->supplierId)[$submissionId]);
        $dispatch = $this->dispatch($submissionId);
        self::assertSame(['sending', false, true, $this->userId], [$dispatch['dispatch_state'], $dispatch['not_sent_resolvable'], $dispatch['gateway_resumable'], $dispatch['gateway_user_id']]);

        // Vypršelá relace je nejistá hned, i když ji úklid ještě neuzavřel.
        $this->session($outboxId, 'expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE');
        $dispatch = $this->dispatch($submissionId);
        self::assertSame(['send_uncertain', true, false], [$dispatch['dispatch_state'], $dispatch['not_sent_resolvable'], $dispatch['gateway_resumable']]);
        // Ze které schránky uživatel v bráně odesílal, aplikace neví. Nenalezení proto nic nedokazuje.
        $row = $this->sender->resolveUncertain($this->supplierId, $outboxId, $this->context());
        self::assertSame(['sending', 'not_found'], [$row['dispatch_state'], $row['lookup']]);
        self::assertNotNull($this->sender->resolveAsNotSent($this->supplierId, $submissionId, $outboxId, 'V odeslaných zprávách není.', (int) $row['row_version']));

        $this->assertCode('isds_gateway_message_closed', fn () => $this->sender->confirmAndSend($this->supplierId, $outboxId, $this->userId, $this->context()));
        self::assertTrue(array_column($this->sender->listForSupplier($this->supplierId, 'production'), 'resend_blocked', 'id')[$outboxId]);
        $again = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        self::assertNotSame($outboxId, $again);
        self::assertTrue($this->sender->confirmAndSend($this->supplierId, $again, $this->userId, $this->context())['dispatched']);
        self::assertCount(1, $this->transport->sentMessages);
    }

    /** Podání nejde smazat, dokud je jeho zpráva nejistá, ani když schválení zná jen relace brány. */
    public function testDeletionIsBlockedByUncertainMessageAndApprovedSession(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $blocker = fn () => $this->epo->deletionBlockers([$submissionId], $this->supplierId)[$submissionId];
        $this->pendingConcept($outboxId);
        $row = $repo->markUncertain($this->supplierId, $outboxId, 'synthetic', 'Syntetická nejistota.', (int) $repo->find($this->supplierId, $outboxId)['row_version']);
        self::assertSame(TaxSubmissionEpoRepository::BLOCK_ISDS_PENDING, $blocker());
        $repo->markFailed($this->supplierId, $outboxId, 'synthetic', 'Syntetická chyba.', (int) $row['row_version']);
        $this->session($outboxId, "state = 'uncertain', error_code = 'synthetic', finished_at = UTC_TIMESTAMP()");
        self::assertNull($blocker());
        $this->session($outboxId, "state = 'approved', concept_dm_id = 'DM-1'");
        self::assertSame(TaxSubmissionEpoRepository::BLOCK_DELIVERED, $blocker());
    }

    /** Dohledání během odesílání zprávu neuzavře a číslo, které zná jen pokus, brání druhému podání i smazání. */
    public function testLookupDuringSendingCannotReopenTheReturn(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $this->transport->duringSend = fn () => self::assertSame('sending', $this->sender->resolveUncertain($this->supplierId, $outboxId, $this->context())['dispatch_state']);
        $this->db->pdo()->exec('SAVEPOINT lookup');
        self::assertTrue($this->sender->confirmAndSend($this->supplierId, $outboxId, $this->userId, $this->context())['dispatched']);
        $this->db->pdo()->exec('ROLLBACK TO SAVEPOINT lookup');

        $repo = new SubmissionOutboxRepository($this->db);
        $claimed = $repo->claimForSending($this->supplierId, $outboxId, $this->userId, null);
        $attempts = $this->container->get(\MyInvoice\Repository\Submission\SubmissionOutboxAttemptRepository::class);
        $attempt = $attempts->open($this->supplierId, $outboxId, 'isds', 1, (string) $claimed['artifact_sha256'], (string) $claimed['correlation_reference'], $this->userId);
        $attempts->markSent($this->supplierId, (int) $attempt['id'], 'DM-77', (int) $attempt['row_version']);
        $repo->markFailed($this->supplierId, $outboxId, 'not_sent', 'Syntetická chyba.', (int) $claimed['row_version']);
        $this->assertCode('already_submitted', fn () => $this->isds->enqueue($this->supplierId, $submissionId, $this->userId));
        self::assertSame(TaxSubmissionEpoRepository::BLOCK_DELIVERED, $this->epo->deletionBlockers([$submissionId], $this->supplierId)[$submissionId]);
    }

    /** Přiznání vedené jako neodeslané: zapsané číslo zprávy ho označí za podané a druhé podání nepustí. */
    #[\PHPUnit\Framework\Attributes\TestWith(['resolved'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['failed'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['cancelled'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['stuck'])]
    public function testMessageIdProvesAReturnClosedAsNotSent(string $case): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        if ($case === 'cancelled') {
            $this->sender->cancel($this->supplierId, $outboxId);
        } elseif ($case === 'resolved') {
            $this->sender->resolveAsNotSent($this->supplierId, $submissionId, $outboxId, 'V odeslaných zprávách není.', (int) $this->uncertain($outboxId)['row_version']);
        } else {
            $claimed = $repo->claimForSending($this->supplierId, $outboxId, $this->userId, null);
            if ($case === 'failed') {
                $repo->markFailed($this->supplierId, $outboxId, 'synthetic', 'Syntetická chyba.', (int) $claimed['row_version']);
            }
        }
        $message = $this->epo->activeIsdsDispatch($submissionId, $this->supplierId) ?? $this->epo->closedIncomeTaxDispatch($submissionId, $this->supplierId);
        self::assertSame($outboxId, (int) $message['id']);
        self::assertTrue($this->sender->markSentManually($this->supplierId, $outboxId, $this->userId, 'DM-88')['recorded']);
        self::assertSame('submitted', $this->submissions->find($submissionId, $this->supplierId)['status']);
        $listed = array_column($this->sender->listForSupplier($this->supplierId, 'production'), null, 'id')[$outboxId];
        self::assertSame(['DM-88', true], [$listed['external_message_id'], $listed['resend_blocked'] ?? false]);
        $archived = $this->dispatch($submissionId);
        self::assertSame(['DM-88', null], [$archived['external_message_id'], $archived['last_error_message']], 'Archiv ukazuje doložené číslo, ne starý neúspěch.');
        $this->assertCode('already_submitted', fn () => $this->isds->enqueue($this->supplierId, $submissionId, $this->userId));
        $calls = count($this->transport->sentMessages);
        try {
            $this->sender->confirmAndSend($this->supplierId, $outboxId, $this->userId, $this->context());
        } catch (SubmissionChannelException) {
        }
        self::assertCount($calls, $this->transport->sentMessages, 'Doložené přiznání nesmí odejít ani z téhož řádku.');
    }

    /** Smazaná zrušená zpráva nesmí při novém zařazení vrátit tu, která bránou neprošla. */
    public function testRequeueAfterDeletingACancelledMessageCreatesANewOne(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $first = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $this->sender->cancel($this->supplierId, $first);
        $second = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $claimed = $repo->claimForGatewaySending($this->supplierId, $second, $this->userId);
        $repo->markFailed($this->supplierId, $second, 'synthetic', 'Syntetická chyba.', (int) $claimed['row_version']);
        $this->db->pdo()->prepare('DELETE FROM submission_outbox WHERE id = ?')->execute([$first]);
        $third = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
        self::assertTrue($third['created']);
        self::assertNotSame($second, $third['outbox_id']);
        self::assertSame('ready', $third['row']['dispatch_state']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['now', 'timeout'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['-91 days', 'channel'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['-90 days -1 hour', 'timeout'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['-16 minutes', 'manual'])]
    public function testNegativeLookupDoesNotReleaseUncoveredAttempt(string $when, string $attempt): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $id = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $repo = new SubmissionOutboxRepository($this->db);
        $before = match ($attempt) {
            'timeout' => $this->uncertain($id),
            'manual' => $repo->claimForManualSending($this->supplierId, $id, $this->userId),
            'channel' => $repo->claimForSending($this->supplierId, $id, $this->userId),
        };
        $at = (new \DateTimeImmutable($when))->format('Y-m-d H:i:s');
        $this->db->pdo()->prepare('UPDATE submission_outbox SET confirmed_at = ?, row_version = row_version + 1 WHERE id = ?')->execute([$at, $id]);
        $row = $this->sender->resolveUncertain($this->supplierId, $id, $this->context());
        self::assertSame('not_found', $row['lookup'] ?? null);
        self::assertSame($before['dispatch_state'], $row['dispatch_state']);
        self::assertFalse($this->sender->confirmAndSend($this->supplierId, $id, $this->userId, $this->context())['dispatched']);
        self::assertSame([], $this->transport->sentMessages);
        $dispatch = $this->dispatch($submissionId);
        self::assertSame($at, $dispatch['confirmed_at']);
        self::assertTrue($dispatch['not_sent_resolvable']);
        $resolved = $this->sender->resolveAsNotSent($this->supplierId, $submissionId, $id, 'Ověřeno v archivu zpráv.', $dispatch['row_version']);
        self::assertSame('failed', $resolved['dispatch_state']);
    }

    /** Zpráva z fronty, která po 15 minutách není mezi odeslanými, neodešla a jde poslat znovu. */
    #[\PHPUnit\Framework\Attributes\TestWith(['-16 minutes'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['-90 days +1 hour'])]
    public function testLookupSettlesAnOldQueueMessage(string $when): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $repo->claimForSending($this->supplierId, $outboxId, $this->userId, null);
        $this->db->pdo()->prepare('UPDATE submission_outbox SET confirmed_at = ?, row_version = row_version + 1 WHERE id = ?')->execute([(new \DateTimeImmutable($when))->format('Y-m-d H:i:s'), $outboxId]);
        self::assertSame('failed', $this->sender->resolveUncertain($this->supplierId, $outboxId, $this->context())['dispatch_state']);
        self::assertTrue($this->sender->confirmAndSend($this->supplierId, $outboxId, $this->userId, $this->context())['dispatched']);
    }

    /** Doručenka, která patří jinému podání, se k přiznání nepřipojí a archiv nesmí hlásit úspěch. */
    public function testReceiptOfAnotherFilingIsNotReportedAsAttached(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $vatId = $this->vatReturn();
        $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
        $this->isds->enqueue($this->supplierId, $vatId, $this->userId);
        $bytes = \MyInvoice\Tests\Support\SyntheticZfoBuilder::receipt(['message_id' => '9900077', 'delivery_time' => date(DATE_ATOM), 'acceptance_time' => date(DATE_ATOM, time() + 60)]);
        $action = $this->container->get(TaxSubmissionIsdsAction::class);
        $upload = function (int $id) use ($action, $bytes): array {
            $file = new \Slim\Psr7\UploadedFile((new \Slim\Psr7\Factory\StreamFactory())->createStream($bytes), 'dorucenka.zfo', 'application/octet-stream', strlen($bytes), UPLOAD_ERR_OK);
            $response = $action->uploadReceipt($this->request($id)->withUploadedFiles(['file' => $file]), new Psr7Response(), ['id' => (string) $id]);
            return [$response->getStatusCode(), (string) $response->getBody()];
        };
        [$status, $json] = $upload($vatId);
        self::assertSame(200, $status, $json);
        [$status, $json] = $upload($submissionId);
        self::assertSame(409, $status, $json);
        self::assertStringContainsString('receipt_not_attached', $json);
        self::assertNotSame('submitted', $this->submissions->find($submissionId, $this->supplierId)['status']);
    }

    /** Odpověď úřadu spárovaná se zprávou, jejíž odeslání se doložilo až po uzavření, patří k tomuto přiznání. */
    public function testOfficeReplyBelongsToAReturnProvenAfterwards(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $this->sender->cancel($this->supplierId, $outboxId);
        $this->sender->markSentManually($this->supplierId, $outboxId, $this->userId, 'DM-90');
        $message = $this->container->get(\MyInvoice\Repository\Submission\SubmissionInboxRepository::class)->record([
            'supplier_id' => $this->supplierId, 'environment' => 'production', 'channel' => 'isds', 'external_message_id' => '9900088',
            'sender_box_id' => 'abcdefg', 'sender_name' => 'Syntetický úřad', 'subject' => 'Syntetická odpověď', 'sender_ident' => null,
            'classification' => 'tax_office_response', 'matched_outbox_id' => $outboxId, 'document_id' => $this->document('odpoved'),
            'delivered_at' => null, 'accepted_at' => null, 'raw_sha256' => null,
        ]);
        $action = $this->container->get(TaxSubmissionIsdsAction::class);
        $listed = $action->inboxCandidates($this->request($submissionId), new Psr7Response(), ['id' => (string) $submissionId]);
        self::assertStringContainsString('9900088', (string) $listed->getBody());
        $linked = $action->linkInbox($this->request($submissionId), new Psr7Response(), ['id' => (string) $submissionId, 'messageId' => (string) $message['id']]);
        self::assertSame(200, $linked->getStatusCode(), (string) $linked->getBody());
    }

    /** Schválení zapsané v relaci brány se do fronty dostane až později: platí čas schválení, ne čas dopsání. */
    public function testAdoptedMessageKeepsTheApprovalTime(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $this->pendingConcept($outboxId);
        $this->session($outboxId, "state = 'approved', concept_dm_id = 'DM-9', finished_at = UTC_TIMESTAMP() - INTERVAL 3 DAY");
        $listed = array_column($this->sender->listForSupplier($this->supplierId, 'production'), null, 'id')[$outboxId];
        self::assertSame('DM-9', $listed['external_message_id'], 'Známé číslo ukáže fronta i před dopsáním.');
        $row = $this->sender->adoptKnownMessage($this->supplierId, $outboxId);
        self::assertSame('sent', $row['dispatch_state']);
        self::assertEqualsWithDelta(time() - 3 * 86400, strtotime((string) $row['sent_at']), 3700);
    }

    /** Dohledání zapsalo číslo dřív než samotné odeslání: zpráva odešla, odpověď nesmí být chyba. */
    public function testLookupFasterThanTheSenderIsNotAnError(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $this->transport->duringSend = fn () => $repo->markSent($this->supplierId, $outboxId, $this->transport->nextMessageId, (int) $repo->find($this->supplierId, $outboxId)['row_version']);
        $result = $this->sender->confirmAndSend($this->supplierId, $outboxId, $this->userId, $this->context());
        self::assertTrue($result['dispatched']);
        self::assertSame(['sent', 'DM-1000'], [$result['row']['dispatch_state'], $result['row']['external_message_id']]);
    }

    /** Opakovatelnou hlášku o souběhu dostane při dohledání jen daň z příjmů. */
    public function testLookupLockConflictIsReportedOnlyForIncomeTax(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $e = new \PDOException('Lock wait timeout exceeded');
        $e->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
        $return = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $vat = $this->isds->enqueue($this->supplierId, $this->vatReturn(), $this->userId)['outbox_id'];
        self::assertSame('tax_return_busy', $this->sender->busyFor($this->supplierId, $return, $e)?->errorCode);
        self::assertNull($this->sender->busyFor($this->supplierId, $vat, $e));
        self::assertNull($this->sender->busyFor($this->supplierId, $return, new \PDOException('Jiná chyba.')));
    }

    /** Odesílání spadlo ještě před ověřením schránky příjemce, zpráva ale mezi odeslanými je. */
    public function testLookupProvesAMessageStuckBeforeRecipientCheck(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $row = $repo->claimForSending($this->supplierId, $outboxId, $this->userId, null);
        $this->transport->sentMessages[] = ['sender_ident' => (string) $row['correlation_reference'], 'message_id' => 'DM-66', 'recipient' => 'abcdefg'];
        $result = $this->sender->resolveUncertain($this->supplierId, $outboxId, $this->context());
        self::assertSame(['found', 'DM-66'], [$result['lookup'] ?? null, $result['external_message_id']]);
        self::assertSame('submitted', $this->submissions->find($submissionId, $this->supplierId)['status']);
        $this->assertCode('already_submitted', fn () => $this->isds->enqueue($this->supplierId, $submissionId, $this->userId));
    }

    /** Dohledaná zpráva z brány je odeslaná, i když se z ní uživatel do aplikace nevrátil. */
    public function testLookupRecordsAFoundGatewayMessage(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $gateway = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $this->pendingConcept($gateway);
        $this->transport->sentMessages[] = ['sender_ident' => (string) $repo->find($this->supplierId, $gateway)['correlation_reference'], 'message_id' => 'DM-55', 'recipient' => 'abcdefg'];
        $row = $this->sender->resolveUncertain($this->supplierId, $gateway, $this->context());
        self::assertSame(['sent', 'DM-55'], [$row['dispatch_state'], $row['external_message_id']]);
    }

    /** Nedořešená zpráva má v archivu přednost před novější, jinak by nebylo vidět, co odeslání blokuje. */
    public function testUnresolvedMessageIsShownBeforeANewerOne(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $first = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $claimed = $repo->claimForSending($this->supplierId, $first, $this->userId, null);
        $repo->markFailed($this->supplierId, $first, 'synthetic', 'Syntetická chyba.', (int) $claimed['row_version']);
        $second = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        self::assertSame($second, $this->dispatch($submissionId)['id']);
        $this->uncertain($first);
        self::assertSame($first, $this->dispatch($submissionId)['id']);
    }

    /** Zprávu z brány nejde dohledat uloženým přístupem, hláška proto vede jinam. */
    public function testGatewayMessageLookupExplainsTheWayOut(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $this->pendingConcept($outboxId);
        $stored = new ChannelContext($this->supplierId, 'production', new ChannelCredentials('zzzzzzz', 'certificate'), verifiedBoxId: 'zzzzzzz');
        try {
            $this->sender->resolveUncertain($this->supplierId, $outboxId, $stored);
            self::fail('Uložený přístup nejde ověřit.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('isds_access_box_mismatch', $e->errorCode);
            self::assertStringContainsString('systémovým certifikátem', $e->getMessage());
        }
    }

    /** Zpráva uvázlá po pádu procesu jde uzavřít až po 15 minutách, stejně jako pokus EPO. */
    public function testMessageStuckInSendingIsResolvableAfterFifteenMinutes(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $repo->claimForSending($this->supplierId, $outboxId, $this->userId, null);
        self::assertFalse($this->dispatch($submissionId)['not_sent_resolvable']);
        $resolve = fn () => $this->sender->resolveAsNotSent($this->supplierId, $submissionId, $outboxId, 'V odeslaných zprávách není.', (int) $repo->find($this->supplierId, $outboxId)['row_version']);
        $this->assertCode('isds_dispatch_not_resolvable', $resolve);
        $this->db->pdo()->prepare('UPDATE submission_outbox SET confirmed_at = NOW() - INTERVAL 16 MINUTE, row_version = row_version + 1 WHERE id = ?')->execute([$outboxId]);
        self::assertTrue($this->dispatch($submissionId)['not_sent_resolvable']);
        self::assertSame('failed', $resolve()['dispatch_state']);
    }

    /** DPH se novými pravidly neřídí: archiv ukazuje poslední zprávu a neúspěšnou zprávu brány jde poslat znovu. */
    public function testVatKeepsItsQueueBehaviour(): void
    {
        $vatId = $this->vatReturn();
        $repo = new SubmissionOutboxRepository($this->db);
        $first = $this->isds->enqueue($this->supplierId, $vatId, $this->userId)['outbox_id'];
        $claimed = $repo->claimForGatewaySending($this->supplierId, $first, $this->userId);
        $dispatch = $this->dispatch($vatId);
        self::assertSame(['sending', false, false], [$dispatch['dispatch_state'], $dispatch['not_sent_resolvable'], $dispatch['gateway_resumable']]);
        $repo->markFailed($this->supplierId, $first, 'synthetic', 'Syntetická chyba.', (int) $claimed['row_version']);
        self::assertArrayNotHasKey('resend_blocked', array_column($this->sender->listForSupplier($this->supplierId, 'production'), null, 'id')[$first]);
        self::assertTrue($this->sender->confirmAndSend($this->supplierId, $first, $this->userId, $this->context())['dispatched']);
    }

    /** Nejistou zprávu bez přístupu ke schránce uzavře uživatel sám, s poznámkou a jen dokud odeslání nic nedokládá. */
    public function testUncertainMessageCanBeResolvedAsNotSent(): void
    {
        [$submissionId] = $this->incomeTaxReturn();
        $outboxId = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId)['outbox_id'];
        $ready = (int) (new SubmissionOutboxRepository($this->db))->find($this->supplierId, $outboxId)['row_version'];
        $refused = function (string $code, string $note, int $version, ?int $submission = null) use ($submissionId, $outboxId): void {
            try {
                $this->sender->resolveAsNotSent($this->supplierId, $submission ?? $submissionId, $outboxId, $note, $version);
                self::fail("Mělo skončit chybou $code.");
            } catch (SubmissionChannelException $e) {
                self::assertSame($code, $e->errorCode);
            }
        };
        $refused('isds_dispatch_not_resolvable', 'Ověřeno.', $ready);
        $version = (int) $this->uncertain($outboxId)['row_version'];
        $refused('resolution_note_required', '  ', $version);
        $refused('isds_dispatch_not_resolvable', 'Ověřeno.', $version - 1);
        $refused('submission_not_found', 'Ověřeno.', $version, $submissionId + 1);
        // Schválená relace zná číslo odeslané zprávy, i když se do fronty nezapsalo. Samotný koncept nevadí.
        $this->pendingConcept($outboxId, claim: false);
        $refused('isds_dispatch_not_resolvable', 'Ověřeno.', $version);
        $session = fn (string $set) => $this->session($outboxId, "$set, finished_at = UTC_TIMESTAMP()");
        $this->db->pdo()->exec('SAVEPOINT approved');
        $session("state = 'approved', concept_dm_id = 'DM-1'");
        $refused('isds_dispatch_not_resolvable', 'Ověřeno.', $version);
        $this->db->pdo()->exec('ROLLBACK TO SAVEPOINT approved');
        $session("state = 'uncertain', error_code = 'synthetic', expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE");

        $row = $this->sender->resolveAsNotSent($this->supplierId, $submissionId, $outboxId, 'V odeslaných zprávách není.', $version);
        self::assertSame('failed', $row['dispatch_state']);
        self::assertSame('verified_not_sent', $row['last_error_code']);
        self::assertStringContainsString('V odeslaných zprávách není.', (string) $row['last_error_message']);
        $again = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
        self::assertTrue($this->sender->confirmAndSend($this->supplierId, $again['outbox_id'], $this->userId, $this->context())['dispatched']);
    }

    /** Oprávnění a hranice jsou stejné jako u nejistého pokusu EPO; DPH se ručně neuzavírá. */
    public function testResolutionEndpointFollowsTheEpoRules(): void
    {
        $refuse = true;
        $purposes = [];
        $stepUp = $this->createStub(EpoStepUpService::class);
        $stepUp->method('verify')->willReturnCallback(static function (mixed $request, int $userId, array $body, string $purpose) use (&$refuse, &$purposes): void {
            $purposes[$purpose] = true;
            if ($refuse) {
                throw new \MyInvoice\Service\Epo\EpoSubmissionException('step_up_required', 'Ověřte svou identitu.', 403);
            }
        });
        $this->container->set(EpoStepUpService::class, $stepUp);
        $action = $this->container->get(TaxSubmissionIsdsAction::class);
        [$submissionId] = $this->incomeTaxReturn();
        $vatId = $this->vatReturn();
        $body = [];
        foreach ([$submissionId, $vatId] as $id) {
            $row = $this->uncertain($this->isds->enqueue($this->supplierId, $id, $this->userId)['outbox_id']);
            $body[$id] = ['outbox_id' => $row['id'], 'row_version' => $row['row_version'], 'verified_not_sent' => true, 'note' => 'V odeslaných zprávách není.'];
        }
        $call = function (int $id, array $body, string $method = 'session') use ($action): array {
            $response = $action->resolveAsNotSent($this->request($id)->withAttribute(AuthMiddleware::ATTR_METHOD, $method)->withParsedBody($body), new Psr7Response(), ['id' => (string) $id]);
            return [$response->getStatusCode(), (string) $response->getBody()];
        };
        self::assertSame(403, $call($submissionId, $body[$submissionId])[0]);
        self::assertSame(['isds_dispatch_resolution' => true], $purposes);
        self::assertSame('send_uncertain', (new SubmissionOutboxRepository($this->db))->find($this->supplierId, (int) $body[$submissionId]['outbox_id'])['dispatch_state'], 'Bez ověření identity se zpráva nesmí uzavřít.');
        $refuse = false;
        self::assertSame(403, $call($submissionId, $body[$submissionId], 'bearer')[0]);
        self::assertSame(400, $call($submissionId, ['verified_not_sent' => false] + $body[$submissionId])[0]);
        self::assertSame(404, $call($submissionId, $body[$vatId])[0]);
        self::assertSame(409, $call($vatId, $body[$vatId])[0]);
        [$status, $json] = $call($submissionId, $body[$submissionId]);
        self::assertSame(200, $status, $json);
        self::assertStringContainsString('verified_not_sent', $json);
        $log = $this->db->pdo()->prepare("SELECT payload FROM activity_log WHERE action = 'report.submission_isds_resolved_not_sent' AND entity_id = ? ORDER BY id DESC LIMIT 1");
        $log->execute([$submissionId]);
        self::assertStringContainsString('není', (string) json_encode(json_decode((string) $log->fetchColumn(), true), JSON_UNESCAPED_UNICODE));
    }

    /** Zámek nad příjemcem drží jiné spojení. Opakovatelnou hlášku o přiznání dostane jen daň z příjmů. */
    public function testLockConflictWhenEnqueuingIsReportedOnlyForIncomeTax(): void
    {
        $pdo = $this->db->pdo();
        [$submissionId] = $this->incomeTaxReturn();
        $vatId = $this->vatReturn();
        $config = $this->container->get(Config::class);
        $other = new \PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config->get('db.host', '127.0.0.1'), (int) $config->get('db.port', 3306), $config->get('db.name')),
            $config->get('db.user'), $config->get('db.pass', ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $other->beginTransaction();
        $other->query("SELECT id FROM submission_recipients WHERE code = 'fu_461' FOR UPDATE")->fetchAll();
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $action = $this->container->get(TaxSubmissionIsdsAction::class);
        try {
            $response = $action->enqueue($this->request($submissionId), new Psr7Response(), ['id' => (string) $submissionId]);
            self::assertSame(409, $response->getStatusCode());
            self::assertStringContainsString('tax_return_busy', (string) $response->getBody());
            try {
                $action->enqueue($this->request($vatId), new Psr7Response(), ['id' => (string) $vatId]);
                self::fail('Chyba databáze u DPH se nesmí vydávat za souběh nad přiznáním k dani z příjmů.');
            } catch (\PDOException $e) {
                self::assertSame(1205, (int) ($e->errorInfo[1] ?? 0));
            }
        } finally {
            $other->rollBack();
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
    }

    public function testDppd10QueuesTheExactArchivedXmlUnderDppdp9Agenda(): void
    {
        [$submissionId, $xml] = $this->incomeTaxReturn();

        $queued = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
        $artifact = $this->container->get(SubmissionArtifactResolver::class)
            ->resolve($this->supplierId, 'tax_submission', $submissionId);

        self::assertSame('DPPDP9', $queued['row']['agenda_code']);
        self::assertSame('fu_461', $queued['recipient']['code']);
        self::assertSame('461', $queued['xml_office_code']);
        self::assertSame(hash('sha256', $xml), $queued['attachment']['sha256']);
        self::assertSame($xml, $artifact['bytes']);
        $this->container->get(SubmissionArtifactValidator::class)
            ->assertTransportAuthority('tax_submission', $artifact, 'production', 'DPPDP9');

        // Druhá zpráva se stejným přiznáním se právě odesílá: tahle skončí s důvodem a jde zařadit znovu.
        $repo = new SubmissionOutboxRepository($this->db);
        $twin = $this->submissions->archive($this->supplierId, 'dppdp9', 2026, null, null, $xml, [], 'passed', [], $this->userId);
        $other = $this->isds->enqueue($this->supplierId, $twin, $this->userId);
        $claimed = $repo->claimForSending($this->supplierId, $other['outbox_id'], $this->userId, null);
        $stopped = $this->sender->confirmAndSend($this->supplierId, $queued['outbox_id'], $this->userId, $this->context());
        self::assertFalse($stopped['dispatched']);
        self::assertSame('failed', $stopped['row']['dispatch_state']);
        self::assertSame('isds_dispatch_active', $stopped['row']['last_error_code']);
        self::assertStringContainsString('Totéž přiznání se právě odesílá', (string) $stopped['row']['last_error_message']);
        self::assertCount(0, $this->transport->sentMessages);
        $repo->markFailed($this->supplierId, $other['outbox_id'], 'isds_dispatch_active', 'Syntetické vzájemné odmítnutí.', (int) $claimed['row_version']);
        $again = $this->isds->enqueue($this->supplierId, $submissionId, $this->userId);
        self::assertTrue($again['created']);
        self::assertNotSame($queued['outbox_id'], $again['outbox_id']);
        $queued = $again;

        // Zabraná zpráva nesmí zablokovat sama sebe jako „právě odesílanou".
        $sent = $this->sender->confirmAndSend($this->supplierId, $queued['outbox_id'], $this->userId, $this->context());
        self::assertTrue($sent['dispatched'], (string) ($sent['row']['last_error_message'] ?? ''));
        self::assertCount(1, $this->transport->sentMessages);
    }

    /** @return array{int, string} */
    private function incomeTaxReturn(): array
    {
        $xml = '<Pisemnost><DPPD10 verzePis="01.01.01">'
            . '<VetaD dokument="D10" typ_dapdpp="A" typ_zo="A" typ_popldpp="1" dapdpp_forma="B" k_uladis="DPP"'
            . ' c_ufo_cil="461" zdobd_od="01.01.2026" zdobd_do="31.12.2026"/>'
            . '<VetaP rod_c="00000019" dic="12345678"/><VetaO kc_ii200_200="790000"/>'
            . '</DPPD10></Pisemnost>';
        $archived = $this->container->get(TaxSubmissionArchiver::class)->archive(
            $this->supplierId, 'dppdp9', 2026, null, null, $xml, [], $this->userId, false,
        );
        self::assertSame('passed', $archived['validation_status'], implode("\n", $archived['validation_errors']));
        $submissionId = (int) $archived['submission_id'];
        $returns = new \MyInvoice\Repository\TaxReturnRepository($this->db);
        $row = $returns->create($this->supplierId, 2026, 'po', [], null);
        $snapshotId = $returns->createSnapshot((int) $row['id'], $this->supplierId, [], [], $xml, 'passed', [], $this->userId);
        $returns->finalize($this->supplierId, 2026, 'po', [], 1, snapshotId: $snapshotId);

        return [$submissionId, $xml];
    }

    /** Vložený koncept, který v datové schránce čeká na schválení. */
    private function pendingConcept(int $outboxId, bool $claim = true): void
    {
        if ($claim) {
            self::assertNotNull((new SubmissionOutboxRepository($this->db))->claimForGatewaySending($this->supplierId, $outboxId, $this->userId));
        }
        $this->db->pdo()->prepare("INSERT INTO isds_gateway_sessions (supplier_id, environment, outbox_id, user_id, app_token, state, concept_id, concept_pushed_at, payload_sha256, correlation_reference, expires_at, started_at)
            SELECT supplier_id, environment, id, created_by, '1234567890123', 'awaiting_approval', 'K-1', UTC_TIMESTAMP(), artifact_sha256, correlation_reference, UTC_TIMESTAMP() + INTERVAL 1 HOUR, UTC_TIMESTAMP()
              FROM submission_outbox WHERE id = ?")->execute([$outboxId]);
    }

    private function session(int $outboxId, string $set): void
    {
        $this->db->pdo()->prepare("UPDATE isds_gateway_sessions SET $set, row_version = row_version + 1 WHERE outbox_id = ?")->execute([$outboxId]);
    }

    /** @return array<string,mixed> */
    private function dispatch(int $submissionId): array
    {
        return $this->epo->enrich([$this->submissions->find($submissionId, $this->supplierId)], $this->supplierId)[0]['isds_dispatch'];
    }

    private function assertCode(string $code, callable $step): void
    {
        try {
            $step();
        } catch (SubmissionChannelException $e) {
            self::assertSame($code, $e->errorCode);
            return;
        }
        self::fail("Mělo skončit chybou $code.");
    }

    private function uncertain(int $outboxId): array
    {
        $repo = new SubmissionOutboxRepository($this->db);
        $claimed = $repo->claimForSending($this->supplierId, $outboxId, $this->userId, null);
        $verified = $repo->recordRecipientVerified($this->supplierId, $outboxId, (int) $claimed['row_version']);

        return $repo->markUncertain($this->supplierId, $outboxId, 'isds_unavailable', 'Syntetické přerušení.', (int) $verified['row_version']);
    }

    private function vatReturn(): int
    {
        $built = $this->container->get(DphPriznaniBuilder::class)
            ->build($this->supplierId, $this->year, $this->month, 'monthly');
        $archived = $this->container->get(TaxSubmissionArchiver::class)->archive(
            $this->supplierId,
            'dphdp3',
            $this->year,
            $this->month,
            null,
            (string) $built['xml'],
            [],
            $this->userId,
            false,
        );
        self::assertSame('passed', $archived['validation_status'], implode("\n", $archived['validation_errors']));

        return (int) $archived['submission_id'];
    }

    public function testArchivedXmlRemainsDownloadableWhileSendingAndAfterFiling(): void
    {
        [$id, $xml] = $this->incomeTaxReturn();
        $outbox = $this->isds->enqueue($this->supplierId, $id, $this->userId)['outbox_id'];
        $action = $this->container->get(\MyInvoice\Action\Report\TaxSubmissionAction::class);
        $repo = new SubmissionOutboxRepository($this->db);
        $row = $repo->claimForSending($this->supplierId, $outbox, $this->userId, null);
        $download = function () use ($action, $id, $xml): void {
            $response = $action->downloadXml($this->request($id)->withMethod('GET'), new Psr7Response(), ['id' => (string) $id]);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame($xml, (string) $response->getBody());
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        };
        $download();
        $row = $repo->recordRecipientVerified($this->supplierId, $outbox, (int) $row['row_version']);
        $repo->markUncertain($this->supplierId, $outbox, 'timeout', 'Timeout', (int) $row['row_version']);
        $download();
        $this->submissions->markSubmitted($id, $this->supplierId, date('Y-m-d H:i:s'), 'ISDS 9900077', $this->userId);
        $download();
        self::assertCount(0, $this->transport->sentMessages);
    }

    public function testReceiptOfCancelledMessageCannotMarkReplacementXmlSubmitted(): void
    {
        [$id, $xml] = $this->incomeTaxReturn();
        $first = $this->isds->enqueue($this->supplierId, $id, $this->userId)['outbox_id'];
        $this->sender->cancel($this->supplierId, $first);
        $returns = new \MyInvoice\Repository\TaxReturnRepository($this->db);
        $version = fn (): int => (int) $returns->find($this->supplierId, 2026, 'po')['row_version'];
        self::assertNotNull($returns->reopen($this->supplierId, 2026, 'po', $version()));
        $newXml = str_replace('790000', '791000', $xml);
        $row = $returns->find($this->supplierId, 2026, 'po');
        $snapshotId = $returns->createSnapshot((int) $row['id'], $this->supplierId, [], [], $newXml, 'passed', [], $this->userId);
        self::assertNotNull($returns->finalize($this->supplierId, 2026, 'po', [], $version(), snapshotId: $snapshotId));
        $second = (int) $this->container->get(TaxSubmissionArchiver::class)->archive(
            $this->supplierId, 'dppdp9', 2026, null, null, $newXml, [], $this->userId, false,
        )['submission_id'];
        $this->isds->enqueue($this->supplierId, $second, $this->userId);
        $this->sender->markSentManually($this->supplierId, $first, $this->userId, '9900077');
        $bytes = \MyInvoice\Tests\Support\SyntheticZfoBuilder::receipt(['message_id' => '9900077', 'delivery_time' => date(DATE_ATOM), 'acceptance_time' => date(DATE_ATOM, time() + 60)]);
        $file = new \Slim\Psr7\UploadedFile((new \Slim\Psr7\Factory\StreamFactory())->createStream($bytes), 'dorucenka.zfo', 'application/octet-stream', strlen($bytes), UPLOAD_ERR_OK);
        $response = $this->container->get(TaxSubmissionIsdsAction::class)->uploadReceipt(
            $this->request($second)->withUploadedFiles(['file' => $file]), new Psr7Response(), ['id' => (string) $second],
        );
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('submitted', $this->submissions->find($id, $this->supplierId)['status']);
        self::assertNotSame('submitted', $this->submissions->find($second, $this->supplierId)['status']);
        $download = $this->container->get(\MyInvoice\Action\Report\TaxSubmissionAction::class)->downloadXml(
            $this->request($id)->withMethod('GET'), new Psr7Response(), ['id' => (string) $id],
        );
        self::assertSame($xml, (string) $download->getBody());
    }

    public function testReceiptWithoutTimeRecordsOnlyTheNumberUntilTheUserSuppliesTheTime(): void
    {
        [$id] = $this->incomeTaxReturn();
        $outbox = $this->isds->enqueue($this->supplierId, $id, $this->userId)['outbox_id'];
        $bytes = \MyInvoice\Tests\Support\SyntheticZfoBuilder::receipt(['message_id' => '9900077', 'delivery_time' => null, 'acceptance_time' => null]);
        $file = new \Slim\Psr7\UploadedFile((new \Slim\Psr7\Factory\StreamFactory())->createStream($bytes), 'dorucenka.zfo', 'application/octet-stream', strlen($bytes), UPLOAD_ERR_OK);
        $response = $this->container->get(TaxSubmissionIsdsAction::class)->uploadReceipt(
            $this->request($id)->withUploadedFiles(['file' => $file]), new Psr7Response(), ['id' => (string) $id],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertNull($this->submissions->find($id, $this->supplierId)['submitted_at']);
        $list = fn () => array_column($this->sender->listForSupplier($this->supplierId, 'production'), null, 'id')[$outbox];
        self::assertTrue($list()['sent_at_required']);
        self::assertTrue($this->dispatch($id)['sent_at_required']);
        self::assertSame('9900077', $list()['external_message_id']);
        self::assertTrue($list()['resend_blocked']);
        $this->sender->markSentManually($this->supplierId, $outbox, $this->userId, '9900077', new \DateTimeImmutable('2026-03-01 10:10:00'));
        self::assertSame('2026-03-01 10:10:00', $this->submissions->find($id, $this->supplierId)['submitted_at']);
        self::assertFalse($list()['sent_at_required'] ?? false);
        self::assertFalse($this->dispatch($id)['sent_at_required']);
    }

    private function request(int $submissionId): ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/reports/submissions/' . $submissionId . '/isds-cancel')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
    }

    private function context(): ChannelContext
    {
        return new ChannelContext($this->supplierId, 'production', new ChannelCredentials('zzzzzzz', 'certificate'));
    }

    private function document(string $seed): int
    {
        $sha = hash('sha256', $seed . '-' . $this->supplierId . '-' . random_int(1, PHP_INT_MAX));
        return $this->container->get(DocumentRepository::class)->insert([
            'supplier_id' => $this->supplierId,
            'folder_id' => null,
            'title' => $seed . '.zfo',
            'description' => null,
            'original_name' => $seed . '.zfo',
            'filename' => substr($sha, 0, 8) . '-' . $seed . '.zfo',
            'sha256' => $sha,
            'mime_type' => 'application/octet-stream',
            'size_bytes' => 20,
            'doc_type' => 'other',
            'uploaded_by' => $this->userId,
            'scope' => 'company',
            'owner_user_id' => null,
        ]);
    }

    private function createSupplier(string $officeCode): int
    {
        $pdo = $this->db->pdo();
        $countryId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId = (int) ($pdo->query("SELECT id FROM vat_rates WHERE country = 'CZ' ORDER BY is_default DESC, id LIMIT 1")->fetchColumn() ?: 0);
        if ($countryId === 0 || $currencyId === 0 || $vatRateId === 0) {
            $this->markTestSkipped('Chybí základní CZ číselníky.');
        }
        $pdo->prepare(
            'INSERT INTO supplier
                (company_name, street, city, zip, country_id, ic, dic, is_vat_payer, email, phone,
                 default_currency_id, default_vat_rate_id, taxpayer_type, financial_office_code,
                 workplace_code, street_number_pop, street_number_orient)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            'TEST ISDS s.r.o.', 'Testovací', 'Brno', '60200', $countryId,
            '00000019', 'CZ12345678', 'isds-test@example.invalid', '123456789',
            $currencyId, $vatRateId, 'po', $officeCode, '3001', '42', '7',
        ]);
        return (int) $pdo->lastInsertId();
    }
}
