<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Submission;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Submission\SubmissionInboxRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxAttemptRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Document\DocumentException;
use MyInvoice\Service\Document\DocumentIngestService;
use MyInvoice\Service\Document\ZfoExtractor;
use MyInvoice\Service\Submission\Channel\ChannelContext;
use MyInvoice\Service\Submission\Channel\ChannelCredentials;
use MyInvoice\Service\Submission\Channel\Epo\EpoAttemptStatusReader;
use MyInvoice\Service\Submission\Channel\Epo\EpoChannel;
use MyInvoice\Service\Submission\Channel\Isds\IsdsChannel;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\DeliveryReceiptMatcher;
use MyInvoice\Service\Submission\DeliveryReceiptReader;
use MyInvoice\Service\Submission\DeliveryReceiptService;
use MyInvoice\Service\Submission\InboxMessageClassifier;
use MyInvoice\Service\Submission\SubmissionArtifactResolver;
use MyInvoice\Service\Submission\SubmissionArtifactValidator;
use MyInvoice\Service\Submission\SubmissionChannelRegistry;
use MyInvoice\Service\Submission\SubmissionInboxPollFlow;
use MyInvoice\Service\Submission\SubmissionInboxService;
use MyInvoice\Service\Submission\SubmissionInboxStorageSettingsService;
use MyInvoice\Service\Submission\SubmissionOutboxService;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use MyInvoice\Tests\Support\FakeIsdsTransport;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\SyntheticZfoBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Nahraná doručenka a její spárování s podáním, které odešlo ručně.
 *
 * ⚠️ Žádný test tady nesahá na síť ani na skutečnou datovou schránku. Doručenky
 * vyrábí {@see SyntheticZfoBuilder} a všechny hodnoty v nich jsou zjevně
 * vymyšlené.
 *
 * Co se tu hlídá, seřazeno podle toho, co by bolelo nejvíc:
 *   1. doručenka NIKDY neposune osu vyřízení,
 *   2. bez přesného identifikátoru se nepáruje sama, ani kdyby byl kandidát jen jeden,
 *   3. tatáž doručenka podruhé nic nezmění,
 *   4. nespárovaná doručenka je dohledatelná, ne ztracená,
 *   5. špatný soubor selže s vysvětlením, ne prázdnem.
 */
#[Group('integration')]
final class DeliveryReceiptServiceTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const RECIPIENT_BOX = 'abcdefg';

    private Connection $db;
    private DeliveryReceiptService $service;
    private SubmissionInboxService $inboxService;
    private SubmissionOutboxService $outboxService;
    private SubmissionOutboxRepository $outbox;
    private SubmissionInboxRepository $inbox;
    private FakeIsdsTransport $transport;
    private int $supplierId;
    private int $userId;
    private int $recipientId;
    private string $artifactBytes = '<neco/>';

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $db = $container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $inboxService = $container->get(SubmissionInboxService::class);
        self::assertInstanceOf(SubmissionInboxService::class, $inboxService);
        $this->inboxService = $inboxService;

        $this->outbox = new SubmissionOutboxRepository($db);
        if (!$this->outbox->isAvailable()) {
            $this->markTestSkipped('Migrace 1381 neproběhla.');
        }
        if (!$this->hasManualDispatchColumns()) {
            $this->markTestSkipped('Migrace 1384 neproběhla.');
        }

        $pdo = $db->pdo();
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn());
        $this->userId = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();

        $recipients = new SubmissionRecipientRepository($db);
        $this->recipientId = $recipients->upsertForSupplier($this->supplierId, [
            'code' => 'fu_testovaci',
            'name' => 'Testovací finanční úřad',
            'kind' => 'tax_office',
            'isds_box_id' => self::RECIPIENT_BOX,
            'source_url' => 'https://example.test/synteticky-zdroj',
            'source_note' => 'Syntetický záznam pro test',
            'is_active' => true,
        ], $this->userId);

        $this->transport = new FakeIsdsTransport();
        $registry = new SubmissionChannelRegistry(
            new EpoChannel($this->stubEpoReader()),
            new IsdsChannel($this->transport),
        );
        $this->outboxService = new SubmissionOutboxService(
            $this->outbox,
            new SubmissionOutboxAttemptRepository($db),
            $recipients,
            $registry,
            $this->stubArtifacts(),
            new SubmissionArtifactValidator(new XmlSchemaValidator()),
            new NullLogger(),
            null,
        );

        $this->inbox = new SubmissionInboxRepository($db);
        $documents = $container->get(DocumentIngestService::class);
        self::assertInstanceOf(DocumentIngestService::class, $documents);
        $activity = $container->get(ActivityLogger::class);
        self::assertInstanceOf(ActivityLogger::class, $activity);
        $storageSettings = $container->get(SubmissionInboxStorageSettingsService::class);
        self::assertInstanceOf(SubmissionInboxStorageSettingsService::class, $storageSettings);

        $this->service = new DeliveryReceiptService(
            new DeliveryReceiptReader(new ZfoExtractor()),
            new DeliveryReceiptMatcher($this->outbox),
            $this->inbox,
            $this->outbox,
            $this->outboxService,
            $documents,
            $storageSettings,
            $activity,
            new NullLogger(),
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    // ───────────────────────── párování ─────────────────────────

    /**
     * Nejsilnější vazba: naše vlastní spisová značka, kterou jsme si do odchozí
     * zprávy sami razítkovali. Tohle je jediný případ, kdy se páruje automaticky.
     */
    public function testReceiptCarryingOurReferenceMatchesAutomatically(): void
    {
        $row = $this->enqueue()['row'];

        $result = $this->upload($this->receiptFor($row));

        self::assertSame(DeliveryReceiptService::STATUS_MATCHED, $result['status']);
        self::assertSame((int) $row['id'], $result['outbox_id']);
        self::assertSame(DeliveryReceiptMatcher::BY_CORRELATION, $result['matched_by']);

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertSame('delivered', $submission['dispatch_state']);
        self::assertSame('manual', $submission['dispatch_mode'], 'Odeslal to člověk, ne aplikace.');
        self::assertSame('9900001', $submission['external_message_id']);
        self::assertNotNull($submission['receipt_document_id']);
        self::assertSame(DeliveryReceiptMatcher::BY_CORRELATION, $submission['receipt_matched_by']);
    }

    /** Doručenka vyvrací, že přiznání neodešlo: číslo zprávy se zapíše jako důkaz, i když schránka příjemce ověřená nebyla. */
    #[\PHPUnit\Framework\Attributes\TestWith(['gateway'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['channel'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['cancelled'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['stuck'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['without times'])]
    public function testReceiptProvesATaxReturnClosedAsNotSent(string $case): void
    {
        $id = $this->enqueueReturn();
        if ($case === 'cancelled') {
            $row = $this->outboxService->cancel($this->supplierId, $id);
        } else {
            $row = $case === 'gateway' ? $this->outbox->claimForGatewaySending($this->supplierId, $id, $this->userId) : $this->outbox->claimForSending($this->supplierId, $id, $this->userId, null);
            if ($case !== 'stuck') {
                $row = $this->outbox->markFailed($this->supplierId, $id, 'verified_not_sent', 'Ručně ověřeno.', (int) $row['row_version']);
            }
        }
        $this->upload($this->receiptFor($row, $case === 'without times' ? ['delivery_time' => null, 'acceptance_time' => null] : []));
        self::assertSame('9900001', $this->outbox->knownMessageId($this->supplierId, $id));
        self::assertNotNull($this->outbox->find($this->supplierId, $id)['receipt_document_id']);
        self::assertFalse($this->outboxService->markSentManually($this->supplierId, $id, $this->userId, '9900001')['recorded']);
        try {
            $this->outboxService->markSentManually($this->supplierId, $id, $this->userId, '9900002');
            self::fail('Jiné číslo nesmí důkaz přepsat.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('submission_already_sent', $e->errorCode);
        }
    }

    /** Přiznání poslané ručně bez naší značky: doručenka z nezařazených se dá doložit i nahráním u zrušené zprávy. */
    public function testReceiptWaitingAmongUnmatchedProvesACancelledReturn(): void
    {
        $id = $this->enqueueReturn();
        $row = $this->outboxService->cancel($this->supplierId, $id);
        $payroll = $this->enqueue()['row'];
        $this->outboxService->cancel($this->supplierId, (int) $payroll['id']);
        $bytes = $this->receiptFor($row, ['sender_ident' => null]);
        $first = $this->upload($bytes);
        self::assertNull($first['outbox_id']);
        self::assertSame([$id], array_column($first['candidates'], 'id'), 'Zrušená mzdová zpráva se nenabízí, zrušené přiznání ano.');
        $vat = $this->upload($this->receiptFor($row, ['message_id' => '9900008', 'sender_ident' => null, 'annotation' => 'Přiznání k DPH']));
        self::assertSame(['unmatched', []], [$vat['status'], $vat['candidates']], 'Doručenka jiné agendy zrušené přiznání nenabídne.');
        $open = (int) $this->enqueue(artifactId: 43)['row']['id'];
        $other = $this->upload($this->receiptFor($row, ['message_id' => '9900009', 'sender_ident' => null, 'annotation' => 'Jiná věc']));
        self::assertSame([$open], array_column($other['candidates'], 'id'), 'Vedle čekajícího podání se uzavřené přiznání nabídne jen při shodné věci.');
        $second = $this->upload($bytes, outboxId: $id);
        self::assertSame([$id, 'duplicate_upload_completed'], [$second['outbox_id'], $second['reason']]);
        self::assertSame('9900001', $this->outbox->knownMessageId($this->supplierId, $id));
    }

    /** Přiznání poslané znovu: doručenka první zprávy nesmí obsadit druhou, ať ji určí značka, nebo číslo. */
    #[\PHPUnit\Framework\Attributes\TestWith([true, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false])]
    public function testReceiptOfTheFirstMessageDoesNotOccupyTheSecondOne(bool $withReference, bool $knownNumber): void
    {
        $first = $this->enqueueReturn();
        $firstRow = $this->outboxService->cancel($this->supplierId, $first);
        if ($knownNumber) {
            $this->outboxService->markSentManually($this->supplierId, $first, $this->userId, '9900001');
        }
        $second = $this->enqueueReturn('-2');
        $row = $this->outbox->claimForGatewaySending($this->supplierId, $second, $this->userId);
        $row = $this->outbox->markSent($this->supplierId, $second, '9900002', (int) $row['row_version']);

        $result = $this->upload($this->receiptFor($firstRow, $withReference ? [] : ['sender_ident' => null]), outboxId: $second);
        $matched = $withReference || $knownNumber;
        if (!$matched) {
            self::assertSame('receipt_not_attached', $result['reason']);
            self::assertStringContainsString('9900002', $result['message']);
        }
        self::assertSame($matched ? $first : null, $result['outbox_id']);
        self::assertSame($matched ? '9900001' : null, $this->outbox->knownMessageId($this->supplierId, $first));
        $row = $this->outbox->find($this->supplierId, $second);
        self::assertSame(['sent', null, null], [$row['dispatch_state'], $row['receipt_document_id'], $row['delivered_at']]);

        $own = $this->upload($this->receiptFor($row, ['message_id' => '9900002']), outboxId: $second);
        self::assertSame($second, $own['outbox_id']);
        self::assertNotNull($this->outbox->find($this->supplierId, $second)['receipt_document_id'], 'Pravá doručenka druhé zprávy se připojí.');
    }

    /** Číslo opsané s překlepem opravit nejde. Doručenka s naší značkou se přesto připojí a zpráva zůstane doložená. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testOurReferenceOutweighsAMistypedNumber(bool $closed): void
    {
        $id = $this->enqueueReturn();
        $row = $closed ? $this->outboxService->cancel($this->supplierId, $id) : $this->outbox->find($this->supplierId, $id);
        $this->outboxService->markSentManually($this->supplierId, $id, $this->userId, '9900010');
        $result = $this->upload($this->receiptFor($row), outboxId: $id);
        self::assertSame($id, $result['outbox_id'], (string) $result['message']);
        self::assertNotNull($this->outbox->find($this->supplierId, $id)['receipt_document_id']);
    }

    /** Doručenka cizího podání se u přiznání odmítne při nahrání i při přiřazení z nezařazených. */
    public function testForeignReceiptIsRefusedAtTheReturn(): void
    {
        $id = $this->enqueueReturn();
        $other = $this->receiptFor($this->enqueue()['row'], ['message_id' => '9900005']);
        self::assertSame('matched', $this->upload($other)['status']);
        $refused = function (callable $step): void {
            try {
                $step();
                self::fail('Cizí doručenka se k přiznání nesmí připojit.');
            } catch (SubmissionChannelException $e) {
                self::assertSame('receipt_not_attached', $e->errorCode);
            }
        };
        $refused(fn () => $this->upload($other, outboxId: $id));

        $row = $this->outbox->claimForGatewaySending($this->supplierId, $id, $this->userId);
        $row = $this->outbox->markSent($this->supplierId, $id, '9900002', (int) $row['row_version']);
        $waiting = $this->upload($this->receiptFor($row, ['sender_ident' => null]));
        self::assertNull($waiting['outbox_id']);
        $refused(fn () => $this->service->confirmMatch($this->supplierId, (int) $waiting['inbox_message_id'], $id, $this->userId));
        $row = $this->outbox->find($this->supplierId, $id);
        self::assertSame(['sent', null], [$row['dispatch_state'], $row['receipt_document_id']]);
        self::assertContains((int) $waiting['inbox_message_id'], array_map('intval', array_column($this->service->listUnmatched($this->supplierId, 'test'), 'id')));
    }

    /** Nabídka je omezená počtem: novější uzavřená přiznání nesmí vytlačit podání, které na doručenku čeká. */
    public function testClosedReturnsDoNotPushOutAnOpenFiling(): void
    {
        $open = (int) $this->enqueue()['row']['id'];
        for ($i = 1; $i <= 20; $i++) {
            $row = $this->outboxService->cancel($this->supplierId, $this->enqueueReturn('-' . $i));
        }
        $result = $this->upload($this->receiptFor($row, ['sender_ident' => null]));
        self::assertContains($open, array_column($result['candidates'], 'id'));
    }

    /** Odeslání dohledané den po doručení nese pozdější čas. Doručenka se přesto připojí. */
    public function testReceiptOlderThanTheRecordedDispatchIsAttached(): void
    {
        $id = $this->enqueueReturn();
        $row = $this->outbox->claimForGatewaySending($this->supplierId, $id, $this->userId);
        $row = $this->outbox->markSent($this->supplierId, $id, '9900001', (int) $row['row_version']);
        $yesterday = new \DateTimeImmutable('-1 day');
        $this->upload($this->receiptFor($row, [
            'delivery_time' => $yesterday->format(\DateTimeInterface::ATOM),
            'acceptance_time' => $yesterday->modify('+1 hour')->format(\DateTimeInterface::ATOM),
        ]));
        $row = $this->outbox->find($this->supplierId, $id);
        self::assertNotNull($row['receipt_document_id']);
        self::assertSame(['sent', null], [$row['dispatch_state'], $row['delivered_at']]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testAnotherFilingCannotClaimTheNumberOfACancelledMessage(bool $conflictingReference): void
    {
        $first = $this->enqueueReturn();
        $row = $this->outboxService->cancel($this->supplierId, $first);
        $this->outboxService->markSentManually($this->supplierId, $first, $this->userId, '9900001');
        $second = $this->enqueueReturn('-2', 43);
        try {
            $reference = $conflictingReference ? 'TEST-F15-RECEIPT-2' : null;
            $this->upload($this->receiptFor($row, ['sender_ident' => $reference]), outboxId: $second);
            self::fail('Doručenka patří jinému podání.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('receipt_not_attached', $e->errorCode);
        }
        self::assertSame('ready', $this->outbox->find($this->supplierId, $second)['dispatch_state']);
    }

    private function enqueueReturn(string $suffix = '', int $artifactId = 42): int
    {
        return (int) $this->outbox->enqueue([
            'supplier_id' => $this->supplierId, 'environment' => 'test', 'channel' => 'isds', 'agenda_code' => 'DPPD10',
            'recipient_id' => $this->recipientId, 'recipient_box_id' => self::RECIPIENT_BOX, 'subject' => 'Syntetické přiznání',
            'artifact_kind' => 'tax_submission', 'artifact_id' => $artifactId, 'artifact_filename' => 'podani.xml',
            'artifact_sha256' => hash('sha256', $this->currentArtifactBytes()), 'correlation_reference' => 'TEST-F15-RECEIPT' . $suffix, 'created_by' => $this->userId,
        ], 'f15-receipt' . $suffix)['row']['id'];
    }

    /**
     * ⚠️ Doručenka nesmí skončit v KOŘENI Dokumentů.
     *
     * Předává se dovnitř bez složky, a dokud se cíl nedopočítal, spadla vedle
     * zákazníkových vlastních složek. Po pár podáních z toho byla v kořeni
     * hromada `ODZ-*.zfo`, kterou tam nikdo nehledá. Patří do téhož stromu
     * archivu jako zpráva, ke které se váže.
     */
    public function testReceiptIsFiledIntoTheArchiveFolderNotTheDocumentsRoot(): void
    {
        $row = $this->enqueue()['row'];

        $result = $this->upload($this->receiptFor($row));

        $documentId = (int) $result['document_id'];
        self::assertGreaterThan(0, $documentId);

        $document = $this->db->pdo()->prepare('SELECT folder_id FROM documents WHERE id = ? AND supplier_id = ?');
        $document->execute([$documentId, $this->supplierId]);
        $folderId = $document->fetchColumn();

        self::assertNotFalse($folderId, 'Dokument doručenky musí existovat.');
        self::assertNotNull($folderId, 'Doručenka nesmí zůstat v kořeni Dokumentů.');
        self::assertGreaterThan(0, (int) $folderId);
    }

    /**
     * Doručenka bez naší značky se NEPÁRUJE — ani když je kandidát jediný.
     * Jeden kandidát není důkaz; dvě podání téže agendy do téže schránky
     * vypadají zvenčí stejně.
     */
    public function testReceiptWithoutOurReferenceOnlyOffersCandidates(): void
    {
        $row = $this->enqueue()['row'];

        $result = $this->upload($this->receiptFor($row, ['sender_ident' => null]));

        self::assertSame(DeliveryReceiptService::STATUS_CANDIDATES, $result['status']);
        self::assertNull($result['outbox_id']);
        self::assertCount(1, $result['candidates']);
        self::assertSame((int) $row['id'], $result['candidates'][0]['id']);
        self::assertContains('recipient_box', $result['candidates'][0]['reasons']);

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertSame('ready', $submission['dispatch_state'], 'Bez potvrzení se nesmí změnit NIC.');
        self::assertNull($submission['receipt_document_id']);
        self::assertSame((int) $row['row_version'], (int) $submission['row_version']);
    }

    /** Dvě podání do téže schránky = nejednoznačná shoda. Nepáruje se sama. */
    public function testAmbiguousReceiptIsNeverMatchedAutomatically(): void
    {
        $first = $this->enqueue('HOZ', 43)['row'];
        $second = $this->enqueue('HOZ', 44)['row'];

        $result = $this->upload($this->receiptFor($first, ['sender_ident' => null]));

        self::assertSame(DeliveryReceiptService::STATUS_CANDIDATES, $result['status']);
        self::assertSame('ambiguous', $result['reason']);
        self::assertCount(2, $result['candidates']);

        foreach ([$first, $second] as $row) {
            $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
            self::assertNotNull($submission);
            self::assertSame('ready', $submission['dispatch_state']);
            self::assertNull($submission['receipt_document_id']);
        }
    }

    /** Rozpor mezi značkou a schránkou příjemce se nepřeklápí na jednu stranu. */
    public function testReferenceMatchWithDifferentRecipientBoxNeedsHumanConfirmation(): void
    {
        $row = $this->enqueue()['row'];

        $result = $this->upload($this->receiptFor($row, ['recipient_box_id' => 'zzzzzzz']));

        self::assertSame(DeliveryReceiptService::STATUS_CANDIDATES, $result['status']);
        self::assertSame('recipient_box_mismatch', $result['reason']);

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertSame('ready', $submission['dispatch_state']);
    }

    /** Člověk kandidáta potvrdí — teprve tím vazba vznikne. */
    public function testHumanConfirmationCreatesTheLink(): void
    {
        $row = $this->enqueue()['row'];
        $uploaded = $this->upload($this->receiptFor($row, ['sender_ident' => null]));
        self::assertSame(DeliveryReceiptService::STATUS_CANDIDATES, $uploaded['status']);

        $confirmed = $this->service->confirmMatch(
            $this->supplierId,
            (int) $uploaded['inbox_message_id'],
            (int) $row['id'],
            $this->userId,
        );

        self::assertSame(DeliveryReceiptService::STATUS_MATCHED, $confirmed['status']);
        self::assertSame(DeliveryReceiptMatcher::BY_MANUAL, $confirmed['matched_by']);

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertSame('delivered', $submission['dispatch_state']);
        self::assertSame(DeliveryReceiptMatcher::BY_MANUAL, $submission['receipt_matched_by']);
    }

    // ───────────────────────── osa vyřízení ─────────────────────────

    /**
     * ⚠️ Jádro zadání. Doručenka dokládá doručení do schránky úřadu — o tom,
     * jestli úřad podání přijal, nevypovídá nic.
     */
    public function testDeliveryReceiptNeverMovesTheAcceptanceAxis(): void
    {
        $row = $this->enqueue()['row'];

        $this->upload($this->receiptFor($row));

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertSame('delivered', $submission['dispatch_state']);
        self::assertSame('unknown', $submission['acceptance_state'], 'Doručeno ≠ vyřízeno.');
        self::assertNull($submission['acceptance_evidence_kind']);
        self::assertNull($submission['accepted_at']);
        self::assertNull($submission['rejected_at']);
    }

    /** Doručenka je nahlášený, ne ověřený důkaz — podpis nikdo nečetl. */
    public function testReceiptSignatureStaysUnverified(): void
    {
        $row = $this->enqueue()['row'];

        $result = $this->upload($this->receiptFor($row));

        self::assertSame('unverified', $result['receipt']['signature_status']);

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertSame('unverified', $submission['receipt_signature_status']);
    }

    // ───────────────────────── idempotence ─────────────────────────

    /** Tatáž doručenka podruhé: žádný druhý dokument, žádný druhý důkaz, žádná změna. */
    public function testSameReceiptUploadedTwiceIsANoOp(): void
    {
        $row = $this->enqueue()['row'];
        $bytes = $this->receiptFor($row);

        $first = $this->upload($bytes);
        $afterFirst = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($afterFirst);

        $second = $this->upload($bytes);

        self::assertSame(DeliveryReceiptService::STATUS_ALREADY_PROCESSED, $second['status']);
        self::assertSame($first['inbox_message_id'], $second['inbox_message_id']);
        self::assertSame($first['document_id'], $second['document_id']);

        $afterSecond = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($afterSecond);
        self::assertSame(
            (int) $afterFirst['row_version'],
            (int) $afterSecond['row_version'],
            'Druhé nahrání nesmí do podání zapsat vůbec nic.',
        );
        self::assertSame(1, $this->countInboxMessages(), 'Druhá zpráva se založit nesmí.');
    }

    /**
     * Nedokončené přiřazení se druhým průchodem DOTÁHNE, ne zamluví.
     *
     * Zámek idempotence hlídá příchozí zprávu, ne podání. Když je zpráva
     * v evidenci navázaná na podání, ale doručenka se k němu nepřipojila,
     * tvrdila aplikace „už tu máte, je připojená k podání a nic se nezměnilo"
     * — a bylo to NEOPRAVITELNÉ: další stažení z ISDS i ruční nahrání téhož
     * souboru spadly do stejné zkratky. Účetní přitom u podání dál viděla
     * „Nahrát doručenku". Ven vedla jen ruční oprava databáze.
     */
    public function testUnfinishedMatchIsCompletedOnTheSecondPass(): void
    {
        $row = $this->enqueue()['row'];
        $bytes = $this->receiptFor($row, ['sender_ident' => null]);

        // Zpráva se uloží i s dokumentem, ale sama se nespáruje.
        $first = $this->upload($bytes);
        self::assertSame(DeliveryReceiptService::STATUS_CANDIDATES, $first['status']);

        // Vazba na podání vznikne, připojení souboru ale neproběhne — přesně
        // ten stav, ze kterého dřív nevedla cesta ven.
        $this->inbox->linkToOutbox(
            $this->supplierId,
            (int) $first['inbox_message_id'],
            (int) $row['id'],
        );
        $before = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($before);
        self::assertNull($before['receipt_document_id']);

        $second = $this->upload($bytes);

        self::assertSame(DeliveryReceiptService::STATUS_ALREADY_PROCESSED, $second['status']);
        self::assertSame('duplicate_upload_completed', $second['reason']);
        self::assertSame((int) $row['id'], $second['outbox_id']);
        // Žádný druhý dokument ani druhá zpráva: použije se ten uložený.
        self::assertSame($first['document_id'], $second['document_id']);
        self::assertSame(1, $this->countInboxMessages());

        $after = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($after);
        self::assertSame(
            $first['document_id'],
            (int) $after['receipt_document_id'],
            'Druhý průchod musel doručenku k podání připojit.',
        );
        self::assertStringNotContainsString('nic se nezměnilo', (string) $second['message']);
    }

    /** Potvrzení vazby podruhé taky nic nezmění. */
    public function testConfirmingTheSameMatchTwiceIsANoOp(): void
    {
        $row = $this->enqueue()['row'];
        $uploaded = $this->upload($this->receiptFor($row, ['sender_ident' => null]));

        $this->service->confirmMatch($this->supplierId, (int) $uploaded['inbox_message_id'], (int) $row['id'], $this->userId);
        $afterFirst = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($afterFirst);

        $this->service->confirmMatch($this->supplierId, (int) $uploaded['inbox_message_id'], (int) $row['id'], $this->userId);
        $afterSecond = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($afterSecond);

        self::assertSame((int) $afterFirst['row_version'], (int) $afterSecond['row_version']);
    }

    // ───────────────────────── nezařazeno ─────────────────────────

    /** Nespárovaná doručenka nesmí zmizet. Musí být vidět a dohledatelná. */
    public function testUnmatchedReceiptRemainsFindable(): void
    {
        $result = $this->upload(SyntheticZfoBuilder::receipt([
            'message_id' => '9900777',
            'recipient_box_id' => 'zzzzzzz',
            'sender_ident' => null,
        ]));

        self::assertSame(DeliveryReceiptService::STATUS_UNMATCHED, $result['status']);
        self::assertSame('no_candidate', $result['reason']);

        $unmatched = $this->service->listUnmatched($this->supplierId, 'test');
        $ids = array_map(static fn (array $m): string => (string) $m['external_message_id'], $unmatched);
        self::assertContains('9900777', $ids, 'Nespárovaná doručenka musí zůstat dohledatelná.');
        self::assertNotNull($unmatched[0]['document_id'], 'Soubor musí zůstat uložený v Dokumentech.');
    }

    /**
     * Druhá, JINÁ doručenka k témuž podání první nepřepíše — a nezmizí:
     * skončí v nezařazených, kde ji člověk uvidí a rozhodne, kam patří.
     */
    public function testSecondDifferentReceiptDoesNotOverwriteTheFirstAndStaysVisible(): void
    {
        $row = $this->enqueue()['row'];
        $this->upload($this->receiptFor($row));
        $afterFirst = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($afterFirst);

        $second = $this->upload($this->receiptFor($row, ['message_id' => '9900002']));

        self::assertSame(DeliveryReceiptService::STATUS_UNMATCHED, $second['status']);
        self::assertSame('receipt_already_attached', $second['reason']);

        $afterSecond = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($afterSecond);
        self::assertSame((int) $afterFirst['receipt_document_id'], (int) $afterSecond['receipt_document_id']);

        $unmatched = $this->service->listUnmatched($this->supplierId, 'test');
        $ids = array_map(static fn (array $m): string => (string) $m['external_message_id'], $unmatched);
        self::assertContains('9900002', $ids);
    }

    /** Kandidáty jde k už uložené doručence dohledat i později. */
    public function testCandidatesCanBeListedForAStoredReceipt(): void
    {
        $row = $this->enqueue()['row'];
        $uploaded = $this->upload($this->receiptFor($row, ['sender_ident' => null]));

        $candidates = $this->service->candidatesFor($this->supplierId, (int) $uploaded['inbox_message_id']);

        self::assertNotSame([], $candidates);
        self::assertSame((int) $row['id'], $candidates[0]['id']);
    }

    // ───────────────────────── vadné soubory ─────────────────────────

    public function testNonZfoFileFailsWithAnExplanation(): void
    {
        try {
            $this->upload(SyntheticZfoBuilder::notAZfo(), 'vypis.pdf');
            self::fail('PDF místo doručenky musí selhat.');
        } catch (DocumentException $e) {
            self::assertSame('receipt_not_zfo', $e->errorCode);
            self::assertStringContainsString('.zfo', $e->getMessage());
        }
    }

    public function testCorruptedZfoFailsWithAnExplanation(): void
    {
        try {
            $this->upload(SyntheticZfoBuilder::corruptedInsideValidEnvelope());
            self::fail('Poškozený obsah musí selhat.');
        } catch (DocumentException $e) {
            self::assertSame('zfo_parse_failed', $e->errorCode);
            self::assertNotSame('', $e->getMessage());
        }
    }

    public function testReceiptWithoutMessageIdFailsWithAnExplanation(): void
    {
        try {
            $this->upload(SyntheticZfoBuilder::receiptWithoutMessageId());
            self::fail('Bez ID zprávy není co párovat.');
        } catch (DocumentException $e) {
            self::assertSame('receipt_missing_message_id', $e->errorCode);
        }
    }

    public function testEmptyUploadFailsWithAnExplanation(): void
    {
        try {
            $this->upload('');
            self::fail('Prázdný soubor musí selhat.');
        } catch (DocumentException $e) {
            self::assertSame('receipt_empty', $e->errorCode);
        }
    }

    /** Nic se nesmí uložit, když se soubor nedal přečíst. */
    public function testFailedUploadStoresNothing(): void
    {
        try {
            $this->upload(SyntheticZfoBuilder::notAZfo(), 'vypis.pdf');
        } catch (DocumentException) {
            // očekávané
        }

        self::assertSame(0, $this->countInboxMessages());
    }

    // ───────────────────────── ruční odeslání ─────────────────────────

    /**
     * Bez transportu se podání odesílá ručně. Kdyby si to aplikace nemohla
     * zapsat, zůstalo by odeslané podání navždy v „připraveno" — a uživatel by
     * ho podal podruhé.
     */
    public function testManualDispatchIsRecordedWithoutAnyTransport(): void
    {
        $row = $this->enqueue()['row'];

        $result = $this->outboxService->markSentManually(
            $this->supplierId,
            (int) $row['id'],
            $this->userId,
            '9900123',
            new \DateTimeImmutable('2026-08-01 09:15:00'),
        );

        self::assertTrue($result['recorded']);
        self::assertSame('sent', $result['row']['dispatch_state']);
        self::assertSame('manual', $result['row']['dispatch_mode']);
        self::assertSame('9900123', $result['row']['external_message_id']);
        self::assertSame($this->userId, (int) $result['row']['confirmed_by']);
        self::assertSame('unknown', $result['row']['acceptance_state']);
        // Schránku příjemce jsme neověřovali — u ručního odeslání to ani nejde.
        self::assertNull($result['row']['recipient_box_verified_at']);
    }

    /** Druhé „odeslal jsem to" s týmž ID nic nezmění. */
    public function testManualDispatchIsIdempotent(): void
    {
        $row = $this->enqueue()['row'];

        $first = $this->outboxService->markSentManually($this->supplierId, (int) $row['id'], $this->userId, '9900123');
        $second = $this->outboxService->markSentManually($this->supplierId, (int) $row['id'], $this->userId, '9900123');

        self::assertTrue($first['recorded']);
        self::assertFalse($second['recorded']);
        self::assertSame((int) $first['row']['row_version'], (int) $second['row']['row_version']);
    }

    /** Jiné ID zprávy by přepsalo jediný důkaz, že zpráva u příjemce je. */
    public function testManualDispatchRefusesADifferentMessageId(): void
    {
        $row = $this->enqueue()['row'];
        $this->outboxService->markSentManually($this->supplierId, (int) $row['id'], $this->userId, '9900123');

        $this->expectException(SubmissionChannelException::class);
        $this->outboxService->markSentManually($this->supplierId, (int) $row['id'], $this->userId, '9900999');
    }

    /**
     * Ručně odeslané podání se pozná podle dmID, i když doručenka naši značku
     * nenese. Je to druhý přesný identifikátor, ne domněnka.
     */
    public function testReceiptMatchesManuallyDispatchedSubmissionByMessageId(): void
    {
        $row = $this->enqueue()['row'];
        $this->outboxService->markSentManually(
            $this->supplierId,
            (int) $row['id'],
            $this->userId,
            '9900001',
            new \DateTimeImmutable('2026-08-01 09:15:00'),
        );

        $result = $this->upload($this->receiptFor($row, ['sender_ident' => null]));

        self::assertSame(DeliveryReceiptService::STATUS_MATCHED, $result['status']);
        self::assertSame(DeliveryReceiptMatcher::BY_MESSAGE_ID, $result['matched_by']);

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertSame('delivered', $submission['dispatch_state']);
        self::assertSame('unknown', $submission['acceptance_state']);
    }

    /**
     * Vadné XML u ručně odeslaného podání se zapíše a řekne — ale nezastaví
     * evidenci. Zpráva je pryč; předstírat, že se nic nestalo, by bylo horší.
     */
    public function testInvalidArtifactIsRecordedButDoesNotBlockManualDispatch(): void
    {
        $this->artifactBytes = '<neplatne-xml-podle-schematu/>';
        $row = $this->enqueue('DPHDP3')['row'];

        $result = $this->outboxService->markSentManually($this->supplierId, (int) $row['id'], $this->userId, '9900123');

        self::assertTrue($result['recorded']);
        self::assertSame('sent', $result['row']['dispatch_state']);
        self::assertSame('failed', $result['row']['artifact_validation_status']);
        self::assertSame('failed', $result['validation']['status']);
    }

    // ────────────────── dodejka stažená z ISDS ──────────────────

    /**
     * Hlášení zdravotní pojišťovně žádnou odpověď nedostane — dodejka je
     * jediný důkaz, který kdy vznikne. Aplikace si o ni umí říct sama podle
     * `dmID`, které si při odeslání zapsala, takže účetní nemusí exportovat
     * ZFO z portálu datovky a nahrávat ho zpátky.
     */
    public function testDownloadedReceiptAttachesItselfWithoutManualUpload(): void
    {
        $row = $this->sentSubmission();
        $this->transport->deliveryReceipt = $this->receiptFor($row, ['sender_ident' => null]);

        $result = $this->download((int) $row['id']);

        self::assertSame(DeliveryReceiptService::STATUS_MATCHED, $result['status']);
        self::assertSame((int) $row['id'], $result['outbox_id']);
        // Ne `manual`: soubor nikdo nevybíral, za vazbu ručí ISDS.
        self::assertSame(DeliveryReceiptMatcher::BY_ISDS_DOWNLOAD, $result['matched_by']);
        self::assertContains('downloadDeliveryReceipt', $this->transport->callLog);

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertNotNull($submission['receipt_document_id']);
        self::assertSame(DeliveryReceiptMatcher::BY_ISDS_DOWNLOAD, $submission['receipt_matched_by']);
        self::assertSame('delivered', $submission['dispatch_state']);
        // Doručení ≠ vyřízení. Ani u stažené dodejky se osa vyřízení nehne.
        self::assertSame('unknown', $submission['acceptance_state']);
        self::assertSame('unverified', $submission['receipt_signature_status']);
    }

    /** Čas odeslání se píše až po odpovědi ISDS, dodání proto bývá o vteřiny dřív. */
    public function testReceiptDeliveredMomentsBeforeTheRecordedDispatchIsAttached(): void
    {
        $row = $this->sentSubmission();
        $earlier = new \DateTimeImmutable('-5 seconds');
        $this->transport->deliveryReceipt = $this->receiptFor($row, [
            'delivery_time' => $earlier->format(\DateTimeInterface::ATOM),
            'acceptance_time' => $earlier->modify('+1 second')->format(\DateTimeInterface::ATOM),
        ]);

        $result = $this->download((int) $row['id']);

        self::assertSame(DeliveryReceiptService::STATUS_MATCHED, $result['status']);
        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission['receipt_document_id'] ?? null);
        self::assertSame(['delivered', $row['sent_at']], [$submission['dispatch_state'], $submission['delivered_at']]);
    }

    /**
     * Nedoručená zpráva dodejku ještě nemá. Je to STAV, u kterého se čeká —
     * ne chyba, kterou má kdo opravovat, a hlavně se u něj nesmí nic zapsat.
     */
    public function testMissingDeliveryInfoIsAStateNotAFailure(): void
    {
        $row = $this->sentSubmission();
        $this->transport->deliveryReceipt = null;

        $result = $this->download((int) $row['id']);

        self::assertSame(DeliveryReceiptService::STATUS_NOT_AVAILABLE, $result['status']);
        self::assertSame('not_delivered_yet', $result['reason']);
        self::assertNull($result['document_id']);

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertNull($submission['receipt_document_id']);
        self::assertSame('sent', $submission['dispatch_state'], 'Bez dodejky se nesmí změnit NIC.');
        self::assertSame(0, $this->countInboxMessages());
    }

    /**
     * Fail-closed: nedostupné ISDS se NIKDY nesmí přeložit na „dodejka není".
     * Rozdíl mezi „ještě nedorazila" a „nepodařilo se zeptat" je rozdíl mezi
     * čekáním a opravou.
     */
    public function testUnreachableIsdsNeverLooksLikeMissingReceipt(): void
    {
        $row = $this->sentSubmission();
        $this->transport->deliveryReceiptFailure = new SubmissionChannelException(
            'isds_unreachable',
            'Na ISDS se nedovoláme.',
        );

        try {
            $this->download((int) $row['id']);
            self::fail('Selhání dotazu muselo vyletět ven, ne se tvářit jako prázdno.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('isds_unreachable', $e->errorCode);
        }

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertNull($submission['receipt_document_id']);
        self::assertSame('sent', $submission['dispatch_state']);
    }

    /** Bez `dmID` není na co se ptát — a nesmí se to zamluvit prázdnou odpovědí. */
    public function testDownloadWithoutMessageIdIsRefused(): void
    {
        $row = $this->enqueue()['row'];

        $this->expectException(SubmissionChannelException::class);
        $this->expectExceptionMessageMatches('/ID odeslané datové zprávy/');
        $this->download((int) $row['id']);
    }

    /** Podání, které už dodejku má, se podruhé nestahuje. */
    public function testDownloadIsRefusedWhenReceiptAlreadyAttached(): void
    {
        $row = $this->sentSubmission();
        $this->transport->deliveryReceipt = $this->receiptFor($row, ['sender_ident' => null]);
        $this->download((int) $row['id']);

        $this->expectException(SubmissionChannelException::class);
        $this->expectExceptionMessageMatches('/už doručenku má/');
        $this->download((int) $row['id']);
    }

    // ───────────────────────── hromadné stažení ─────────────────────────

    /**
     * Dávka: jedna relace vyřídí všechno, co čeká, a každá zpráva má vlastní
     * výsledek. „Zatím bez dodejky" není selhání, ale stav.
     */
    public function testBatchDownloadsEveryWaitingReceiptSeparately(): void
    {
        $delivered = $this->sentSubmission('9900001', 42);
        $waiting = $this->sentSubmission('9900002', 43);
        $this->transport->deliveryReceipts = [
            '9900001' => $this->receiptFor($delivered, ['sender_ident' => null]),
            '9900002' => null,
        ];

        $result = $this->downloadBatch();

        self::assertSame(1, $result['attached']);
        self::assertSame(1, $result['pending']);
        self::assertSame(0, $result['failed']);

        $first = $this->outbox->find($this->supplierId, (int) $delivered['id']);
        self::assertNotNull($first);
        self::assertNotNull($first['receipt_document_id']);

        $second = $this->outbox->find($this->supplierId, (int) $waiting['id']);
        self::assertNotNull($second);
        self::assertNull($second['receipt_document_id'], 'Bez dodejky se nesmí zapsat nic.');
    }

    /**
     * Souhrn dávky se počítá podle PODÁNÍ, ne podle stavu průchodu.
     *
     * Dokud se „připojeno" počítalo z návratového stavu, hlásila dávka
     * „Připojeno: 1" i tam, kde jen narazila na zámek idempotence a k podání
     * se nepřipojilo nic. Účetní tedy dostala potvrzení o zprávě, které pořád
     * chyběl důkaz — a u řádku dál svítilo „Nahrát doručenku".
     */
    public function testBatchNeverCountsAnUnattachedReceiptAsAttached(): void
    {
        $row = $this->sentSubmission();
        $bytes = $this->receiptFor($row, ['sender_ident' => null]);
        $this->transport->deliveryReceipt = $bytes;

        // Zpráva je v evidenci navázaná na podání, ale bez uloženého souboru,
        // takže dotáhnout se nedá. Musí to být vidět jako problém, ne jako
        // hotovo.
        $this->inbox->record([
            'supplier_id' => $this->supplierId,
            'environment' => 'test',
            'channel' => 'isds',
            'external_message_id' => '9900001',
            'sender_box_id' => null,
            'sender_name' => null,
            'subject' => null,
            'sender_ident' => null,
            'classification' => InboxMessageClassifier::DELIVERY_RECEIPT,
            'matched_outbox_id' => (int) $row['id'],
            'document_id' => null,
            'delivered_at' => null,
            'accepted_at' => null,
            'raw_sha256' => str_repeat('a', 64),
        ]);

        $result = $this->downloadBatch();

        self::assertSame(0, $result['attached']);
        self::assertSame(0, $result['pending']);
        self::assertSame(1, $result['failed']);

        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertNull($submission['receipt_document_id']);
    }

    // ───────────────────────── načtení schránky ─────────────────────────

    /**
     * Načtení schránky stáhne v téže relaci i doručenky. Bez toho účetní načetla
     * schránku, podání dál „čekalo na doručenku" a povinnost se neuzavřela.
     */
    public function testInboxPollAttachesWaitingReceiptsInTheSameSession(): void
    {
        $row = $this->sentSubmission();
        $this->transport->deliveryReceipt = $this->receiptFor($row, ['sender_ident' => null]);

        $result = $this->pollFlow()->poll($this->channelContext(), $this->transport, $this->userId);

        self::assertSame(['attached' => 1, 'pending' => 0, 'failed' => 0], $result['receipts']);
        self::assertSame(0, $result['failed']);
        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertNotNull($submission['receipt_document_id']);
        self::assertSame('delivered', $submission['dispatch_state']);
    }

    /** Nedostupná schránka: na doručenky se neptáme a chyba zůstává vidět. */
    public function testInboxPollSkipsReceiptsWhenTheBoxIsUnreachable(): void
    {
        $row = $this->sentSubmission();
        $this->transport->deliveryReceipt = $this->receiptFor($row, ['sender_ident' => null]);
        $this->transport->inboxBehaviour = 'fail';

        $result = $this->pollFlow()->poll($this->channelContext(), $this->transport, $this->userId);

        self::assertNotNull($result['error']);
        self::assertNull($result['receipts']);
        $submission = $this->outbox->find($this->supplierId, (int) $row['id']);
        self::assertNotNull($submission);
        self::assertNull($submission['receipt_document_id']);
    }

    private function pollFlow(): SubmissionInboxPollFlow
    {
        return new SubmissionInboxPollFlow($this->inboxService, $this->service, new NullLogger());
    }

    // ───────────────────────── pomocné ─────────────────────────

    /**
     * @return array{attached:int,pending:int,failed:int,items:list<array<string,mixed>>}
     */
    private function downloadBatch(): array
    {
        return $this->service->downloadManyFromIsds(
            $this->supplierId,
            'test',
            $this->userId,
            $this->channelContext(),
            $this->transport,
        );
    }

    /** @return array<string,mixed> */
    private function upload(string $bytes, string $filename = 'dorucenka.zfo', ?int $outboxId = null): array
    {
        return $this->service->upload(
            $this->supplierId,
            'test',
            $bytes,
            $filename,
            $this->userId,
            $outboxId,
        );
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $overrides
     */
    private function receiptFor(array $row, array $overrides = []): string
    {
        // Časy jsou vázané na „teď", protože podání se do fronty zařadí těsně
        // před odesláním. Pevné datum z minulosti by test posunul mimo okno,
        // ve kterém se kandidáti hledají, a měřil by něco jiného, než chce.
        $now = new \DateTimeImmutable('now');

        return SyntheticZfoBuilder::receipt($overrides + [
            'message_id' => '9900001',
            'recipient_box_id' => self::RECIPIENT_BOX,
            'sender_ident' => (string) $row['correlation_reference'],
            'annotation' => (string) $row['subject'],
            'delivery_time' => $now->format(\DateTimeInterface::ATOM),
            'acceptance_time' => $now->modify('+1 hour')->format(\DateTimeInterface::ATOM),
        ]);
    }

    /**
     * Podání, které už odešlo a nese `dmID` — teprve o takovém se dá ISDS
     * na dodejku zeptat.
     *
     * @return array<string,mixed>
     */
    private function sentSubmission(string $messageId = '9900001', int $artifactId = 42): array
    {
        $row = $this->enqueue('HOZ', $artifactId)['row'];

        return $this->outboxService->markSentManually(
            $this->supplierId,
            (int) $row['id'],
            $this->userId,
            $messageId,
            new \DateTimeImmutable('now'),
        )['row'];
    }

    /** @return array<string,mixed> */
    private function download(int $outboxId): array
    {
        return $this->service->downloadFromIsds(
            $this->supplierId,
            'test',
            $outboxId,
            $this->userId,
            $this->channelContext(),
            $this->transport,
        );
    }

    private function channelContext(): ChannelContext
    {
        return new ChannelContext(
            $this->supplierId,
            'test',
            new ChannelCredentials(boxId: 'abcdefg', authMode: 'certificate'),
        );
    }

    /** @return array{row:array<string,mixed>,created:bool} */
    private function enqueue(string $agenda = 'HOZ', int $artifactId = 42): array
    {
        return $this->outboxService->enqueue(
            $this->supplierId,
            'test',
            'isds',
            $agenda,
            'document',
            $artifactId,
            $this->recipientId,
            'Testovací podání',
            $this->userId,
        );
    }

    private function countInboxMessages(): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM submission_inbox_messages WHERE supplier_id = ?'
        );
        $stmt->execute([$this->supplierId]);

        return (int) $stmt->fetchColumn();
    }

    private function hasManualDispatchColumns(): bool
    {
        $stmt = $this->db->pdo()->query(
            "SHOW COLUMNS FROM submission_outbox LIKE 'dispatch_mode'"
        );

        return $stmt !== false && $stmt->fetch() !== false;
    }

    private function stubArtifacts(): SubmissionArtifactResolver
    {
        return new class ($this) implements SubmissionArtifactResolver {
            public function __construct(private readonly DeliveryReceiptServiceTest $test) {}

            public function resolve(int $supplierId, string $artifactKind, int $artifactId): ?array
            {
                return [
                    'filename' => 'podani.xml',
                    'mime' => 'application/xml',
                    'bytes' => $this->test->currentArtifactBytes(),
                ];
            }

            public function resolveForRecord(int $supplierId, string $artifactKind, int $artifactId): ?array
            {
                return $this->resolve($supplierId, $artifactKind, $artifactId);
            }

            public function assertStillDispatchable(int $supplierId, string $artifactKind, int $artifactId, ?int $ownMessageId = null): void {}
        };
    }

    public function currentArtifactBytes(): string
    {
        return $this->artifactBytes;
    }

    private function stubEpoReader(): EpoAttemptStatusReader
    {
        return new class implements EpoAttemptStatusReader {
            public function findAttempt(int $supplierId, string $attemptReference): ?array
            {
                return null;
            }

            public function confirmation(int $supplierId, string $attemptReference): ?array
            {
                return null;
            }
        };
    }
}
