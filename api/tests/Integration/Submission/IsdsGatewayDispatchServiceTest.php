<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Submission;

use MyInvoice\Action\Submission\IsdsGatewayAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\Submission\IsdsGatewayRegistrationRepository;
use MyInvoice\Repository\Submission\IsdsGatewaySessionRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxAttemptRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Submission\Channel\Epo\EpoAttemptStatusReader;
use MyInvoice\Service\Submission\Channel\Epo\EpoChannel;
use MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsConceptMessage;
use MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsGatewayCredential;
use MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsGatewayDispatchService;
use MyInvoice\Service\Submission\Channel\Isds\Gateway\IsdsGatewayRegistrationService;
use MyInvoice\Service\Submission\Channel\Isds\Gateway\SoapIsdsGatewayClient;
use MyInvoice\Service\Submission\Channel\Isds\IsdsChannel;
use MyInvoice\Service\Submission\Channel\Isds\UnavailableIsdsTransport;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\SubmissionArtifactResolver;
use MyInvoice\Service\Submission\SubmissionArtifactValidator;
use MyInvoice\Service\Submission\SubmissionChannelRegistry;
use MyInvoice\Service\Submission\SubmissionOutboxService;
use MyInvoice\Service\Validation\XmlSchemaValidator;
use MyInvoice\Tests\Support\JmhzFrozenSubmissionFixture;
use MyInvoice\Tests\Support\FakeIsdsGatewayClient;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Odeslání přes odesílací bránu ISDS — izolace tenantů, idempotence a to,
 * co se stane, když se uživatel nevrátí nebo koncept zamítne.
 *
 * Nic tu nesahá na síť ({@see FakeIsdsGatewayClient}) a už vůbec ne na ostrou
 * datovou schránku.
 */
#[Group('integration')]
final class IsdsGatewayDispatchServiceTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const ENVIRONMENT = 'test';

    private Connection $db;
    private SubmissionOutboxRepository $outbox;
    private IsdsGatewaySessionRepository $sessions;
    private SubmissionOutboxService $queue;
    private IsdsGatewayDispatchService $service;
    private FakeIsdsGatewayClient $client;

    private int $supplierId;
    private int $otherSupplierId;
    private int $userId;
    private int $otherUserId;
    private int $recipientId;
    private int $otherRecipientId;

    private string $artifactBytes = '<podani/>';
    private ?string $rejectArtifactAt = null;
    private string $rejectArtifactWith = 'income_tax_filing_not_current';
    private ?\PDOException $artifactFailure = null;

    private IsdsGatewayRegistrationService $registrations;

    /** @var list<?int> vlastní zpráva předaná kontrole souběhu */
    public array $ownMessageIds = [];

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $db = $container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;

        $this->outbox = new SubmissionOutboxRepository($db);
        $this->sessions = new IsdsGatewaySessionRepository($db);
        $registrations = new IsdsGatewayRegistrationRepository($db);
        if (!$this->outbox->isAvailable() || !$this->sessions->isAvailable() || !$registrations->isAvailable()) {
            $this->markTestSkipped('Migrace 1411–1413 neproběhly.');
        }

        $crypto = $container->get(SecretEncryption::class);
        self::assertInstanceOf(SecretEncryption::class, $crypto);
        if ($crypto->validateKey() !== null) {
            $this->markTestSkipped('Bez cfg.app.secret_encryption_key nelze trezor brány testovat.');
        }

        $pdo = $db->pdo();
        $pdo->beginTransaction();

        $template = (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $template);
        $this->otherSupplierId = $this->createIsolatedSupplier($pdo, $template);

        $this->userId = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $this->otherUserId = $this->cloneUser($pdo, $this->userId);

        $recipients = new SubmissionRecipientRepository($db);
        $this->recipientId = $this->recipient($recipients, $this->supplierId);
        $this->otherRecipientId = $this->recipient($recipients, $this->otherSupplierId);

        // Registrace provozovatele. Certifikát se sem zapisuje už zašifrovaný —
        // tabulka nic jiného nepřijme (CHECK `LIKE 'enc:v%'`).
        $registration = [
            'ats_id' => 'TESTGW1',
            'label' => 'Testovací brána',
            'return_url' => 'https://dev.myucto.cz/api/submissions/gateway/callback',
            'error_url' => null,
            'concept_ttl_seconds' => 900,
            'portal_host' => 'datovka-test.gov.cz',
            'service_host' => 'cert.datovka-test.gov.cz',
            'user_login_policy' => 'unknown',
            'certificate_ciphertext' => $crypto->encryptFor(base64_encode('synteticky-pkcs12'), 'isds:gateway-certificate'),
            'certificate_passphrase_ciphertext' => null,
            'certificate_fingerprint' => str_repeat('a', 64),
            'certificate_valid_to' => null,
            'is_active' => true,
        ];
        $registrations->save(self::ENVIRONMENT, $registration, $this->userId);
        // Daňové podání jde datovou schránkou jen v ostrém prostředí. Klient je zástupný, do sítě nic neodejde.
        $registrations->save('production', ['ats_id' => 'SYNTGW1', 'portal_host' => 'datovka.gov.cz', 'service_host' => 'cert.datovka.gov.cz'] + $registration, $this->userId);

        $this->client = new FakeIsdsGatewayClient();

        $attempts = new SubmissionOutboxAttemptRepository($db);
        $this->queue = new SubmissionOutboxService(
            $this->outbox,
            $attempts,
            $recipients,
            new SubmissionChannelRegistry(
                new EpoChannel($this->stubEpoReader()),
                new IsdsChannel(new UnavailableIsdsTransport()),
            ),
            $this->stubArtifacts(),
            new SubmissionArtifactValidator(new XmlSchemaValidator()),
            new NullLogger(),
            null,
        );

        $this->registrations = new IsdsGatewayRegistrationService($registrations, $crypto);
        $this->service = $this->gateway($this->sessions);
    }

    private function gateway(IsdsGatewaySessionRepository $sessions): IsdsGatewayDispatchService
    {
        return new IsdsGatewayDispatchService(
            $this->db,
            $this->outbox,
            new SubmissionOutboxAttemptRepository($this->db),
            $sessions,
            $this->registrations,
            $this->client,
            $this->stubArtifacts(),
            new SubmissionArtifactValidator(new XmlSchemaValidator()),
            new NullLogger(),
            null,
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    // ═══════════════════════ izolace tenantů ═══════════════════════

    /**
     * Jádro celého modulu: zpráva jedné firmy se nesmí odeslat pod identitou
     * druhé.
     *
     * Test se o to SKUTEČNĚ POKOUŠÍ — vezme `appToken` firmy A a přijde s ním
     * jako firma B. Neověřuje se jen, že se metoda zavolala se správným
     * argumentem, ale že se do ISDS NEODEŠLO NIC: `exchangedSessions`
     * i `pushedConcepts` musí zůstat prázdné, takže se ani nespotřebovalo
     * `sessionId`.
     */
    public function testForeignTenantCannotCompleteAnotherCompanysSession(): void
    {
        $started = $this->service->start($this->supplierId, $this->enqueue($this->supplierId, $this->recipientId), $this->userId);

        try {
            $this->service->complete(
                $this->otherSupplierId,
                $this->userId,
                $started['app_token'],
                '01-cizi-session-id',
            );
            self::fail('Cizí firma nesmí dokončit odeslání.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('isds_gateway_session_foreign', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }

        self::assertSame([], $this->client->exchangedSessions, 'Cizí pokus nesmí spotřebovat sessionId.');
        self::assertSame([], $this->client->pushedConcepts, 'Cizí pokus nesmí vložit koncept do ISDS.');
    }

    /** Schválení odeslání je právní úkon — nedokončí ho za kolegu někdo jiný. */
    public function testAnotherUserOfTheSameCompanyCannotCompleteTheSession(): void
    {
        $started = $this->service->start($this->supplierId, $this->enqueue($this->supplierId, $this->recipientId), $this->userId);

        $this->expectException(SubmissionChannelException::class);
        $this->expectExceptionMessage('Dokončit ho musí tentýž člověk');
        $this->service->complete($this->supplierId, $this->otherUserId, $started['app_token'], '01-session');
    }

    /**
     * Souběžné relace dvou firem se nesmí zaměnit: každá vloží do ISDS SVŮJ
     * artefakt se SVOU spisovou značkou.
     */
    public function testConcurrentSessionsOfTwoCompaniesStayApart(): void
    {
        $firstOutbox = $this->enqueue($this->supplierId, $this->recipientId);
        $secondOutbox = $this->enqueue($this->otherSupplierId, $this->otherRecipientId);

        $first = $this->service->start($this->supplierId, $firstOutbox, $this->userId);
        $second = $this->service->start($this->otherSupplierId, $secondOutbox, $this->userId);

        $this->service->complete($this->supplierId, $this->userId, $first['app_token'], '01-session-a');
        $this->service->complete($this->otherSupplierId, $this->userId, $second['app_token'], '01-session-b');

        self::assertCount(2, $this->client->pushedConcepts);
        $firstRow = $this->outbox->find($this->supplierId, $firstOutbox);
        $secondRow = $this->outbox->find($this->otherSupplierId, $secondOutbox);
        self::assertNotNull($firstRow);
        self::assertNotNull($secondRow);

        self::assertSame($firstRow['correlation_reference'], $this->client->pushedConcepts[0]['sender_ident']);
        self::assertSame($secondRow['correlation_reference'], $this->client->pushedConcepts[1]['sender_ident']);
        self::assertNotSame(
            $this->client->pushedConcepts[0]['sender_ident'],
            $this->client->pushedConcepts[1]['sender_ident'],
        );
    }

    // ═══════════════════════ idempotence ═══════════════════════

    /** Dvojí kliknutí na „odeslat" nesmí vyrobit dva koncepty. */
    public function testStartingTwiceResumesTheSameSession(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);

        $first = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $second = $this->service->start($this->supplierId, $outboxId, $this->userId);

        self::assertFalse($first['resumed']);
        self::assertTrue($second['resumed']);
        self::assertSame($first['session_id'], $second['session_id']);
        self::assertCount(1, $this->sessions->listForOutbox($this->supplierId, $outboxId));
    }

    /**
     * Obnovení stránky nad návratovým URL nesmí vložit druhý koncept.
     *
     * Chrání to dvojitě: relace už není `awaiting_login` (takže se do vkládání
     * konceptu vůbec nedojde) a `sessionId` je v ISDS jednorázové (takže by
     * druhý pokus stejně skončil odmítnutím). Podání zůstává `ready`.
     */
    public function testRepeatedLoginCallbackPushesOnlyOneConcept(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);

        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');

        try {
            $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
            self::fail('Znovupoužité sessionId musí datová schránka odmítnout.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('isds_gateway_session_rejected', $e->errorCode);
        }

        self::assertCount(1, $this->client->pushedConcepts, 'Koncept se smí vložit právě jednou.');
        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertNotNull($row);
        self::assertSame('ready', $row['dispatch_state']);
    }

    /**
     * Celý průchod: přihlášení → koncept → schválení. Podání skončí `sent`
     * s dmID od ISDS a v ledgeru je právě jeden pokus. Opakovaný návrat
     * po schválení už nic nemění.
     */
    public function testApprovalRecordsDispatchExactlyOnce(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);

        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');

        // Fronta je pořád `ready`: vložený koncept není odeslaná zpráva.
        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertNotNull($row);
        self::assertSame('ready', $row['dispatch_state']);

        $this->client->conceptResolved = true;
        $result = $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2');

        self::assertSame('approved', $result['state']);
        self::assertSame('DM-9000', $result['external_message_id']);

        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertNotNull($row);
        self::assertSame('sent', $row['dispatch_state']);
        self::assertSame('gateway', $row['dispatch_mode']);
        self::assertSame('DM-9000', $row['external_message_id']);
        self::assertSame($this->userId, $row['confirmed_by']);
        // Doručenka není protokol o přijetí — osa vyřízení zůstává nedotčená.
        self::assertSame('unknown', $row['acceptance_state']);

        self::assertCount(1, $this->queue->attemptsFor($this->supplierId, $outboxId));

        // Uživatel obnovil stránku: druhé odeslání se nekoná.
        $again = $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-3');
        self::assertSame('approved', $again['state']);
        self::assertCount(1, $this->queue->attemptsFor($this->supplierId, $outboxId));
    }

    /**
     * Pád staršího procesu mohl nastat po uzavření gateway relace, ale před
     * projekcí dmID do outboxu. Opakovaný callback musí chybějící lokální zápis
     * dokončit, ne pouze podle relace tvrdit, že už je podání evidované.
     */
    public function testApprovedSessionRepairsMissingOutboxProjection(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');

        $sessions = $this->sessions->listForOutbox($this->supplierId, $outboxId);
        self::assertCount(1, $sessions);
        self::assertNotNull($this->sessions->markApproved(
            $this->supplierId,
            (int) $sessions[0]['id'],
            'DM-RECOVERED',
            '0000',
            'Zpráva byla odeslána.',
        ));

        $before = $this->outbox->find($this->supplierId, $outboxId);
        self::assertNotNull($before);
        self::assertSame('ready', $before['dispatch_state']);

        $result = $this->service->complete(
            $this->supplierId,
            $this->userId,
            $started['app_token'],
            '01-session-unused',
        );

        self::assertSame('approved', $result['state']);
        self::assertSame('DM-RECOVERED', $result['external_message_id']);

        $after = $this->outbox->find($this->supplierId, $outboxId);
        self::assertNotNull($after);
        self::assertSame('sent', $after['dispatch_state']);
        self::assertSame('gateway', $after['dispatch_mode']);
        self::assertSame('DM-RECOVERED', $after['external_message_id']);

        $attempts = $this->queue->attemptsFor($this->supplierId, $outboxId);
        self::assertCount(1, $attempts);
        self::assertSame('sent', $attempts[0]['outcome']);
        self::assertSame('DM-RECOVERED', $attempts[0]['external_message_id']);
    }

    /** Externí dmID se nesmí ztratit ani tehdy, když lokální outbox mezitím někdo změnil. */
    public function testApprovedMessageIdSurvivesOutboxProjectionConflict(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');

        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertNotNull($row);
        $this->outbox->cancel($this->supplierId, $outboxId, (int) $row['row_version']);

        $this->client->conceptResolved = true;
        try {
            $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2');
            self::fail('Kolize lokální projekce nesmí být hlášena jako úspěšně dokončené odeslání.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('isds_gateway_projection_failed', $e->errorCode);
            self::assertStringContainsString('znovu neodesílejte', mb_strtolower($e->getMessage()));
        }

        $sessions = $this->sessions->listForOutbox($this->supplierId, $outboxId);
        self::assertCount(1, $sessions);
        self::assertSame('approved', $sessions[0]['state']);
        self::assertSame('DM-9000', $sessions[0]['concept_dm_id']);

        $after = $this->outbox->find($this->supplierId, $outboxId);
        self::assertNotNull($after);
        self::assertSame('cancelled', $after['dispatch_state']);
        self::assertSame([], $this->queue->attemptsFor($this->supplierId, $outboxId));
    }

    /**
     * Relace, ze které se uživatel nevrátil, nesmí podání zablokovat natrvalo.
     * UNIQUE nad živými relacemi je jinak past: bez úklidu by šlo podání
     * odeslat jen tak, že se založí znovu.
     */
    public function testAbandonedSessionExpiresAndUnblocksTheSubmission(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);

        $this->db->pdo()
            ->prepare('UPDATE isds_gateway_sessions SET expires_at = ?, row_version = row_version + 1 WHERE id = ?')
            ->execute([gmdate('Y-m-d H:i:s', time() - 3600), $started['session_id']]);

        $retry = $this->service->start($this->supplierId, $outboxId, $this->userId);

        self::assertFalse($retry['resumed'], 'Vypršelá relace se neobnovuje, zakládá se nová.');
        self::assertNotSame($started['session_id'], $retry['session_id']);

        $expired = $this->sessions->find($this->supplierId, $started['session_id']);
        self::assertNotNull($expired);
        self::assertSame('expired', $expired['state']);
    }

    // ═══════════════════════ nešťastné cesty ═══════════════════════

    /**
     * Zamítnutí uživatelem (kód 2305) prokazatelně nic neodeslalo, takže
     * podání zůstává připravené a jde spustit znovu. Kdyby se řádek zabral
     * dřív, skončil by nevratně v `sending`.
     */
    public function testUserRejectionLeavesTheSubmissionReadyForAnotherTry(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');

        $this->client->conceptResolved = true;
        $this->client->outcomeStatusCode = IsdsGatewayCredential::STATUS_REJECTED_BY_USER;
        $this->client->outcomeStatusMessage = 'Uživatel zamítl odeslání.';

        $result = $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2');

        self::assertSame('rejected', $result['state']);
        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertNotNull($row);
        self::assertSame('ready', $row['dispatch_state']);
        self::assertNull($row['external_message_id']);

        // A dá se to zkusit znovu — relace už není živá, takže vznikne nová.
        $retry = $this->service->start($this->supplierId, $outboxId, $this->userId);
        self::assertFalse($retry['resumed']);
        self::assertNotSame($started['session_id'], $retry['session_id']);
    }

    /**
     * Když po schválení nedostaneme odpověď, NEVÍME, jestli zpráva odešla.
     * Fronta proto skončí v `send_uncertain`, ne zpátky v `ready` — jinak by
     * ji uživatel odeslal podruhé a úřad by dostal duplicitu.
     */
    public function testUnknownOutcomeParksTheSubmissionAsUncertain(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');

        $this->client->exchangeBehaviour = 'timeout';

        try {
            $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2');
            self::fail('Neznámý výsledek musí skončit chybou, ne tichým průchodem.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('isds_gateway_outcome_uncertain', $e->errorCode);
        }

        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertNotNull($row);
        self::assertSame('send_uncertain', $row['dispatch_state']);
        self::assertNull($row['external_message_id']);
    }

    /**
     * Přerušení PŘI VKLÁDÁNÍ konceptu je jiná situace: bez schválení
     * uživatelem zpráva odejít nemohla, takže je bezpečné nechat podání
     * připravené.
     */
    public function testInterruptedConceptPushKeepsTheSubmissionReady(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->client->conceptBehaviour = 'timeout';

        try {
            $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
            self::fail('Přerušené vložení konceptu musí skončit chybou.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('isds_gateway_concept_uncertain', $e->errorCode);
        }

        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertNotNull($row);
        self::assertSame('ready', $row['dispatch_state']);
        self::assertSame([], $this->client->pushedConcepts);
    }

    /** Chybějící `appToken` nesmí vést na nic — ani na síťové volání. */
    public function testUnknownTokenIsRefusedWithoutTouchingTheNetwork(): void
    {
        try {
            $this->service->complete($this->supplierId, $this->userId, '999999999999999999', '01-session');
            self::fail('Neznámý token nesmí projít.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('isds_gateway_session_unknown', $e->errorCode);
        }
        self::assertSame([], $this->client->exchangedSessions);
    }

    /** Vypnutá registrace = fail-closed s pojmenovaným důvodem, ne tichý pád. */
    public function testDisabledRegistrationIsFailClosed(): void
    {
        (new IsdsGatewayRegistrationRepository($this->db))->setActive(self::ENVIRONMENT, false);
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);

        try {
            $this->service->start($this->supplierId, $outboxId, $this->userId);
            self::fail('Vypnutá brána nesmí nic odeslat.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('isds_gateway_disabled', $e->errorCode);
            self::assertSame(503, $e->httpStatus);
        }
        self::assertSame([], $this->client->pushedConcepts);
    }

    /** Chybějící registrace taky — a uživateli se řekne, co má dělat místo toho. */
    public function testMissingRegistrationIsFailClosed(): void
    {
        (new IsdsGatewayRegistrationRepository($this->db))->delete(self::ENVIRONMENT);
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);

        try {
            $this->service->start($this->supplierId, $outboxId, $this->userId);
            self::fail('Bez registrace nesmí brána nic odeslat.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('isds_gateway_not_configured', $e->errorCode);
            self::assertStringContainsString('ručně', $e->getMessage());
        }
    }

    /** Podklad, který se mezi zahájením a návratem změnil, se do ISDS nedostane. */
    public function testChangedArtifactStopsTheConceptPush(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->artifactBytes = '<zmenene/>';

        $this->expectException(SubmissionChannelException::class);
        try {
            $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        } finally {
            self::assertSame([], $this->client->pushedConcepts);
        }
    }

    /** Přiznání znovu otevřené po zahájení: návrat do relace se odmítne a relace nezablokuje další pokus. */
    public function testResumingWithStaleReturnClosesTheWaitingSession(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $first = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->rejectArtifactAt = 'resolve';
        $this->assertStale(fn () => $this->service->start($this->supplierId, $outboxId, $this->userId));
        self::assertNull($this->sessions->findActiveForOutbox($this->supplierId, $outboxId));

        $this->rejectArtifactAt = null;
        $second = $this->service->start($this->supplierId, $outboxId, $this->userId);
        self::assertFalse($second['resumed']);
        self::assertNotSame($first['session_id'], $second['session_id']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['resolve'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['dispatch'])]
    public function testStaleReturnAfterLoginPushesNothingAndClosesTheSession(string $step): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->rejectArtifactAt = $step;
        $this->assertStale(fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
        self::assertSame([], $this->client->pushedConcepts);
        self::assertNull($this->sessions->findActiveForOutbox($this->supplierId, $outboxId));
        // Kontrola po zabrání zprávu uzavře s důvodem, do fronty ji vrátit nejde. Dřívější ji nechá připravenou.
        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertSame($step === 'dispatch' ? ['failed', 'income_tax_filing_not_current'] : ['ready', null], [$row['dispatch_state'], $row['last_error_code']]);
    }

    /** Krátký souběh zámků není důvod relaci zavřít, uživatel krok zopakuje. */
    public function testLockConflictKeepsTheWaitingSession(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->rejectArtifactAt = 'resolve';
        $this->rejectArtifactWith = 'tax_return_busy';
        foreach ([fn () => $this->service->start($this->supplierId, $outboxId, $this->userId),
            fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1')] as $step) {
            try {
                $step();
                self::fail('Souběh zámků musí krok zastavit.');
            } catch (SubmissionChannelException $e) {
                self::assertSame('tax_return_busy', $e->errorCode);
            }
            self::assertSame('awaiting_login', $this->sessions->findActiveForOutbox($this->supplierId, $outboxId)['state']);
        }
        self::assertSame([], $this->client->pushedConcepts);
    }

    /** Po zabrání zpráva zpět do fronty nejde: hláška při souběhu neradí opakovat, ale zařadit znovu. */
    public function testLockConflictAfterTheClaimAsksForANewMessage(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->rejectArtifactAt = 'dispatch';
        $this->rejectArtifactWith = 'tax_return_busy';
        $this->assertCode('isds_gateway_message_closed', fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
        self::assertSame('failed', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
        self::assertSame([], $this->client->pushedConcepts);
    }

    /** Vložený koncept už mohl uživatel schválit: odkaz se nevydá, ale výsledek se dál zapíše. */
    public function testStaleReturnDoesNotOfferPushedConceptButItsApprovalIsRecorded(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        $this->rejectArtifactAt = 'resolve';
        $this->assertStale(fn () => $this->service->start($this->supplierId, $outboxId, $this->userId));
        self::assertSame('awaiting_approval', $this->sessions->findActiveForOutbox($this->supplierId, $outboxId)['state']);

        $this->client->conceptResolved = true;
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2');
        self::assertSame('sent', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
    }

    /** Změna přiznání během vkládání konceptu: odkaz se nevydá a relace dál umí zapsat výsledek. */
    public function testChangeDuringConceptInsertionWithholdsTheLink(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->client->duringConcept = function (): void {
            $this->rejectArtifactAt = 'dispatch';
        };
        try {
            $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
            self::fail('Odkaz na koncept se nesmí vydat.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('income_tax_filing_not_current', $e->errorCode);
            self::assertStringContainsString('neschvalujte', $e->getMessage());
        }
        self::assertCount(1, $this->client->pushedConcepts);
        self::assertSame('awaiting_approval', $this->sessions->findActiveForOutbox($this->supplierId, $outboxId)['state']);
    }

    /** Zprávu zabere brána dřív, než koncept vznikne: od té chvíle ji nevezme fronta, nejde zrušit ani vložit podruhé. */
    public function testIncomeTaxIsClaimedBeforeTheConceptIsInserted(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        self::assertSame('ready', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
        $this->client->duringConcept = function () use ($outboxId, $started): void {
            $row = $this->outbox->find($this->supplierId, $outboxId);
            self::assertSame(['sending', 'gateway'], [$row['dispatch_state'], $row['dispatch_mode']]);
            self::assertNull($this->outbox->claimForSending($this->supplierId, $outboxId, $this->userId));
            $this->assertCode('submission_not_cancellable', fn () => $this->queue->cancel($this->supplierId, $outboxId));
            foreach ([fn () => $this->service->start($this->supplierId, $outboxId, $this->userId),
                fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2')] as $second) {
                $this->assertCode('isds_gateway_session_conflict', $second);
            }
        };
        $first = $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        self::assertCount(1, $this->client->pushedConcepts);
        // Druhý návrat přihlášení vyměnil, výsledek v něm nebyl, takže rozjeté vkládání nechal být.
        self::assertSame(['01-session-1', '01-session-2'], $this->client->exchangedSessions);

        $resumed = $this->service->start($this->supplierId, $outboxId, $this->userId);
        self::assertTrue($resumed['resumed']);
        self::assertSame($first['redirect_url'], $resumed['redirect_url']);

        $this->client->conceptResolved = true;
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-3');
        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertSame(['sent', 'gateway', 'DM-9000'], [$row['dispatch_state'], $row['dispatch_mode'], $row['external_message_id']]);
    }

    public function testPayrollConceptIsReservedBeforeInsertionAndCanBeResolvedAfterItExpires(): void
    {
        $pdo = $this->db->pdo();
        $submissionId = JmhzFrozenSubmissionFixture::freeze(
            $pdo, $this->supplierId, '2026-07-01', str_repeat('e', 64), $this->userId, self::ENVIRONMENT,
        );
        $artifactId = JmhzFrozenSubmissionFixture::archiveXml(
            $pdo, $this->supplierId, self::ENVIRONMENT, $submissionId, $this->artifactBytes,
        );
        $data = [
            'supplier_id' => $this->supplierId, 'environment' => self::ENVIRONMENT, 'channel' => 'isds', 'agenda_code' => 'JMHZ25',
            'recipient_id' => $this->recipientId, 'recipient_box_id' => 'abcdefg', 'subject' => 'Syntetické JMHZ',
            'artifact_kind' => 'payroll_submission', 'artifact_id' => $artifactId, 'artifact_filename' => 'podani.xml',
            'artifact_sha256' => hash('sha256', $this->artifactBytes), 'correlation_reference' => 'TEST-PAYROLL-GATEWAY',
            'created_by' => $this->userId,
        ];
        $outboxId = (int) $this->outbox->enqueue($data, 'jmhz-gateway-reservation')['row']['id'];
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->client->duringConcept = function () use ($outboxId): void {
            $row = $this->outbox->find($this->supplierId, $outboxId);
            self::assertSame(['sending', 'gateway'], [$row['dispatch_state'], $row['dispatch_mode']]);
            $this->assertCode('submission_not_cancellable', fn () => $this->queue->cancel($this->supplierId, $outboxId));
            $this->assertCode('isds_dispatch_not_resolvable', fn () => $this->queue->resolvePayrollAsNotSent(
                $this->supplierId, self::ENVIRONMENT, $outboxId, 'Koncept ještě není ověřený.', $row['row_version'],
            ));
        };
        $concept = $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-payroll');
        self::assertSame('awaiting_approval', $concept['state']);
        self::assertCount(1, $this->client->pushedConcepts);
        $this->expireSession($started['session_id']);
        $this->service->expireStaleSessions();
        $session = $this->sessions->find($this->supplierId, $started['session_id']);
        self::assertNotNull($session['concept_id']);
        self::assertNull($session['concept_dm_id']);
        $waiting = $this->outbox->find($this->supplierId, $outboxId);
        $resolved = $this->queue->resolvePayrollAsNotSent(
            $this->supplierId, self::ENVIRONMENT, $outboxId, 'Zpráva není mezi odeslanými a koncept vypršel.', $waiting['row_version'],
        );
        self::assertSame('failed', $resolved['dispatch_state']);
        self::assertSame('verified_not_sent', $resolved['last_error_code']);
        self::assertStringContainsString('koncept vypršel', $resolved['last_error_message']);
        self::assertSame('expired', $session['state']);
        $next = $this->outbox->enqueue(
            array_replace($data, ['correlation_reference' => 'TEST-PAYROLL-GATEWAY-RETRY']),
            'jmhz-gateway-reservation',
        );
        self::assertTrue($next['created']);
        self::assertNotSame($outboxId, $next['row']['id']);
        $this->client->conceptResolved = true;
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-payroll-late');
        self::assertSame('DM-9000', $this->outbox->knownMessageId($this->supplierId, $outboxId));
        $this->assertCode('payroll_isds_already_queued', fn () => $this->outbox->claimForSending(
            $this->supplierId, (int) $next['row']['id'], $this->userId,
        ));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['awaiting_approval'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['expired'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['approved'])]
    public function testLegacyConceptCanFinishWithoutAnotherInsertion(string $state): void
    {
        $id = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $id, $this->userId);
        $session = $started['session_id'];
        self::assertNotNull($this->sessions->markConceptPushed($this->supplierId, $session, 'K-1'));
        if ($state === 'expired') {
            $this->expireSession($session);
            $this->service->expireStaleSessions();
        } elseif ($state === 'approved') {
            self::assertNotNull($this->sessions->markApproved($this->supplierId, $session, 'DM-9000', IsdsGatewayCredential::STATUS_OK, null));
        } else {
            $resumed = $this->service->start($this->supplierId, $id, $this->userId);
            self::assertTrue($resumed['resumed']);
            self::assertSame($session, $resumed['session_id']);
        }

        $this->client->conceptResolved = true;
        $result = $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2');
        self::assertSame('approved', $result['state']);
        self::assertSame([], $this->client->pushedConcepts);
        $row = $this->outbox->find($this->supplierId, $id);
        self::assertSame(['sent', 'gateway', 'DM-9000'], [$row['dispatch_state'], $row['dispatch_mode'], $row['external_message_id']]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testAbandonedLoginOrRejectedLegacyConceptDoesNotBlockAnotherAttempt(bool $rejected): void
    {
        $id = $this->enqueueIncomeTax();
        $first = $this->service->start($this->supplierId, $id, $this->userId)['session_id'];
        if ($rejected) {
            self::assertNotNull($this->sessions->markConceptPushed($this->supplierId, $first, 'K-1'));
            self::assertNotNull($this->sessions->close($this->supplierId, $first, 'awaiting_approval', 'rejected', 'rejected', 'Zamítnuto.'));
        } else {
            $this->expireSession($first);
            $this->service->expireStaleSessions();
        }
        self::assertSame('ready', $this->outbox->find($this->supplierId, $id)['dispatch_state']);
        $next = $this->service->start($this->supplierId, $id, $this->userId);
        self::assertNotSame($first, $next['session_id']);
        $this->service->complete($this->supplierId, $this->userId, $next['app_token'], '01-session-1');
        self::assertCount(1, $this->client->pushedConcepts);
    }

    /** Fronta zprávu vzala dřív než návrat z přihlášení: do schránky se nic nevloží. */
    public function testQueueClaimDuringLoginStopsTheConcept(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        self::assertNotNull($this->outbox->claimForSending($this->supplierId, $outboxId, $this->userId));
        $this->assertCode('isds_gateway_submission_moved', fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
        self::assertSame([], $this->client->pushedConcepts);
        self::assertSame(['sending', 'channel'], [$this->outbox->find($this->supplierId, $outboxId)['dispatch_state'], $this->outbox->find($this->supplierId, $outboxId)['dispatch_mode']]);
    }

    /** Zamítnutí a odmítnutí zprávu uzavře s důvodem, přerušené spojení ji nechá nejistou. */
    #[\PHPUnit\Framework\Attributes\TestWith(['zamítnutí', 'failed', 'rejected', 'isds_gateway_rejected_by_user'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['odmítnutí', 'failed', 'failed', 'isds_gateway_concept_rejected'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['přerušení', 'send_uncertain', 'uncertain', 'isds_gateway_concept_unavailable'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['nečitelná odpověď', 'send_uncertain', 'uncertain', 'isds_gateway_concept_malformed'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['velká odpověď', 'send_uncertain', 'uncertain', 'isds_gateway_concept_response_too_large'])]
    public function testUnsuccessfulGatewayDispatchSettlesTheMessage(string $case, string $state, string $session, string $code): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $step = fn (string $id) => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], $id);
        if ($case === 'zamítnutí') {
            $step('01-session-1');
            $this->client->conceptResolved = true;
            $this->client->outcomeStatusCode = IsdsGatewayCredential::STATUS_REJECTED_BY_USER;
            self::assertStringContainsString('zařadit', $step('01-session-2')['message']);
        } else {
            $this->client->conceptBehaviour = ['odmítnutí' => 'refuse', 'přerušení' => 'timeout', 'nečitelná odpověď' => 'unreadable', 'velká odpověď' => 'too_large'][$case];
            $this->assertCode($case === 'odmítnutí' ? $code : 'isds_gateway_concept_uncertain', fn () => $step('01-session-1'));
        }
        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertSame([$state, 'gateway', $code], [$row['dispatch_state'], $row['dispatch_mode'], $row['last_error_code']]);
        self::assertSame($session, $this->sessions->find($this->supplierId, $started['session_id'])['state']);
        self::assertNull($this->outbox->claimForSending($this->supplierId, $outboxId, $this->userId, null, refuseAfterGateway: true));
    }

    /** Odmítnutí dokládá jen stavový kód. Bez něj ani z nečitelné odpovědi není jisté, že koncept nevznikl. */
    #[\PHPUnit\Framework\Attributes\TestWith(['<r><dmStatus><dmStatusCode>1214</dmStatusCode></dmStatus></r>', 'isds_gateway_concept_rejected'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['<r/>', 'isds_gateway_concept_status_missing'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['neni XML', 'isds_gateway_concept_malformed'])]
    public function testConceptResponseIsRejectionOnlyWithAStatusCode(string $body, string $code): void
    {
        $container = Bootstrap::buildContainer();
        $registration = (new IsdsGatewayRegistrationService(new IsdsGatewayRegistrationRepository($this->db), $container->get(SecretEncryption::class)))->load('production');
        // Do sítě nic neodejde, odpověď dodává dvojník.
        $client = new SoapIsdsGatewayClient(httpDouble: static fn (): array => ['status' => 200, 'body' => $body]);
        $message = new IsdsConceptMessage('abcdefg', 'Syntetická zpráva', 'TEST-F15', [['filename' => 'podani.xml', 'mime' => 'application/xml', 'bytes' => '<a/>']]);
        $credential = $this->client->exchangeSession($registration, '01-session-soap');
        $this->assertCode($code, static fn () => $client->setConcept($registration, $credential, $message));
    }

    /** Vypršelé přihlášení koncept nevloží a zpráva zůstane připravená. */
    public function testExpiredLoginInsertsNothing(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->expireSession($started['session_id']);
        $this->assertCode('isds_gateway_expired', fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
        self::assertSame([], $this->client->pushedConcepts);
        self::assertSame('ready', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
        self::assertSame('expired', $this->sessions->find($this->supplierId, $started['session_id'])['state']);
    }

    /** Platnost běží od vložení konceptu: přihlášení na poslední chvíli ji nezkrátí. */
    public function testConceptValidityStartsWithItsInsertion(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->expireSession($started['session_id'], 30);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        self::assertGreaterThan(gmdate('Y-m-d H:i:s', time() + 900), (string) $this->sessions->find($this->supplierId, $started['session_id'])['expires_at']);
    }

    /** Vypršení bez návratu je neznámý výsledek. Pozdní schválení ho ještě doplní, i když ho uživatel uzavřel jako neodeslaný. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testExpiredConceptIsUncertainAndLateApprovalIsRecorded(bool $resolvedByUser): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        $version = (int) $this->outbox->find($this->supplierId, $outboxId)['row_version'];
        self::assertNull($this->outbox->resolveAsNotSent($this->supplierId, $outboxId, 'Syntetická poznámka.', $version), 'Živý koncept ještě může odejít.');
        $this->expireSession($started['session_id']);
        $this->assertCode('submission_not_ready', fn () => $this->service->start($this->supplierId, $outboxId, $this->userId));
        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertSame('send_uncertain', array_column($this->queue->listForSupplier($this->supplierId, 'production'), 'dispatch_state', 'id')[$outboxId]);
        self::assertSame('expired', $this->sessions->find($this->supplierId, $started['session_id'])['state']);
        $this->assertCode('submission_not_ready', fn () => $this->service->start($this->supplierId, $outboxId, $this->userId));
        if ($resolvedByUser) {
            self::assertSame('failed', $this->outbox->resolveAsNotSent($this->supplierId, $outboxId, 'Syntetická poznámka.', (int) $row['row_version'])['dispatch_state']);
        }

        $this->client->conceptResolved = true;
        self::assertSame('approved', $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2')['state']);
        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertSame(['sent', 'DM-9000', null], [$row['dispatch_state'], $row['external_message_id'], $row['last_error_code']]);
    }

    /** Koncept, jehož vložení datová schránka nepotvrdila, jde schválit až do vypršení. Do té doby zprávu uzavřít nejde. */
    public function testOrphanedConceptHoldsTheMessageUntilItExpires(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->client->conceptBehaviour = 'timeout';
        $this->assertCode('isds_gateway_concept_uncertain', fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
        $version = (int) $this->outbox->find($this->supplierId, $outboxId)['row_version'];
        self::assertNull($this->outbox->resolveAsNotSent($this->supplierId, $outboxId, 'Syntetická poznámka.', $version));
        self::assertTrue($this->outbox->mayStillBeSent($this->supplierId, $outboxId));

        $this->db->pdo()->exec('SAVEPOINT orphaned');
        $this->client->conceptResolved = true;
        self::assertSame('approved', $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2')['state']);
        self::assertSame('DM-9000', $this->outbox->find($this->supplierId, $outboxId)['external_message_id']);
        $this->db->pdo()->exec('ROLLBACK TO SAVEPOINT orphaned');

        $this->expireSession($started['session_id']);
        self::assertSame('failed', $this->outbox->resolveAsNotSent($this->supplierId, $outboxId, 'Syntetická poznámka.', $version)['dispatch_state']);
    }

    /** Zabraná zpráva nesmí při kontrole souběhu zablokovat sama sebe, ostatní agendy se neliší od základu. */
    public function testGatewayExcludesItsOwnMessageFromTheCheck(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        self::assertSame([$outboxId], array_values(array_unique($this->ownMessageIds)));
        self::assertGreaterThanOrEqual(2, count($this->ownMessageIds), 'Před vložením i před vydáním odkazu.');
    }

    /** Souběh zámků při zápisu výsledku: zamítnutí se zapíše napodruhé, nezapsaná nejistota nesmí tvrdit, že se nic nestalo. */
    #[\PHPUnit\Framework\Attributes\TestWith(['rejected', 1])]
    #[\PHPUnit\Framework\Attributes\TestWith(['uncertain', 2])]
    public function testLockConflictDoesNotLoseTheOutcome(string $case, int $failures): void
    {
        $sessions = $this->getMockBuilder(IsdsGatewaySessionRepository::class)->setConstructorArgs([$this->db])->onlyMethods(['close'])->getMock();
        $sessions->expects(self::exactly(2))->method('close')->willReturnCallback(function (mixed ...$args) use (&$failures): ?array {
            if ($failures-- > 0) {
                $e = new \PDOException('Lock wait timeout exceeded');
                $e->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
                throw $e;
            }
            return $this->sessions->close(...$args);
        });
        $service = $this->gateway($sessions);
        $outboxId = $this->enqueueIncomeTax();
        $started = $service->start($this->supplierId, $outboxId, $this->userId);
        if ($case === 'uncertain') {
            $this->client->conceptBehaviour = 'timeout';
            $this->assertCode('isds_gateway_concept_uncertain', fn () => $service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
            self::assertSame('sending', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state'], 'Zpráva zůstává zabraná.');
            return;
        }
        $service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        $this->client->conceptResolved = true;
        $this->client->outcomeStatusCode = IsdsGatewayCredential::STATUS_REJECTED_BY_USER;
        self::assertSame('rejected', $service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2')['state']);
        self::assertSame('failed', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
    }

    /** Mzdy a DPH vracejí při odpovědi bez stavového kódu stejný kód chyby jako dřív. */
    public function testOtherAgendasKeepTheRejectionCode(): void
    {
        $started = $this->service->start($this->supplierId, $this->enqueue($this->supplierId, $this->recipientId), $this->userId);
        $this->client->conceptBehaviour = 'status_missing';
        $this->assertCode('isds_gateway_concept_rejected', fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
        self::assertSame('isds_gateway_concept_rejected', $this->sessions->find($this->supplierId, $started['session_id'])['error_code']);
    }

    /** Potvrzené odeslání bez čísla zprávy ani číslo u chybového stavu nedokládají, že zpráva neodešla. */
    #[\PHPUnit\Framework\Attributes\TestWith([IsdsGatewayCredential::STATUS_OK, null])]
    #[\PHPUnit\Framework\Attributes\TestWith(['9999', 'DM-9000'])]
    #[\PHPUnit\Framework\Attributes\TestWith([IsdsGatewayCredential::STATUS_REJECTED_BY_USER, 'DM-9000'])]
    public function testUnclearOutcomeKeepsTheMessageUncertain(string $status, ?string $messageId): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        $this->client->conceptResolved = true;
        $this->client->outcomeStatusCode = $status;
        $this->client->outcomeMessageId = [$messageId];
        $this->assertCode('isds_gateway_outcome_missing', fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2'));
        self::assertSame('send_uncertain', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
        self::assertSame('uncertain', $this->sessions->find($this->supplierId, $started['session_id'])['state']);
    }

    /** Zamítnutí, které přišlo až po vypršení, zprávu uzavře, i když relaci už změnit nejde. */
    public function testLateRejectionClosesTheExpiredMessage(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        $this->expireSession($started['session_id']);
        $this->service->expireStaleSessions();
        $this->client->conceptResolved = true;
        $this->client->outcomeStatusCode = IsdsGatewayCredential::STATUS_REJECTED_BY_USER;
        self::assertSame('rejected', $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2')['state']);
        self::assertSame('failed', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
    }

    /** Doručenka dorazila dřív než návrat z brány: stejné číslo zprávy je hotová věc, ne chyba. */
    public function testReturnAfterTheReceiptIsNotAnError(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        $row = $this->outbox->markSent($this->supplierId, $outboxId, 'DM-9000', (int) $this->outbox->find($this->supplierId, $outboxId)['row_version']);
        $this->outbox->markDelivered($this->supplierId, $outboxId, new \DateTimeImmutable('+1 minute'), (int) $row['row_version']);
        $this->client->conceptResolved = true;
        self::assertSame('approved', $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2')['state']);
        self::assertSame('delivered', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
    }

    /** Zpráva zrušená během přihlášení se do datové schránky nevloží. */
    public function testMessageCancelledDuringLoginIsNotInserted(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->queue->cancel($this->supplierId, $outboxId);
        $this->assertCode('isds_gateway_submission_moved', fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
        self::assertSame([], $this->client->pushedConcepts);
    }

    /** Dva návraty po schválení: výsledek od datové schránky platí, i když druhý návrat mezitím skončil nejistotou. */
    #[\PHPUnit\Framework\Attributes\TestWith([IsdsGatewayCredential::STATUS_OK, 'approved', 'sent'])]
    #[\PHPUnit\Framework\Attributes\TestWith([IsdsGatewayCredential::STATUS_REJECTED_BY_USER, 'rejected', 'failed'])]
    public function testKnownOutcomeSurvivesAConcurrentUncertainReturn(string $status, string $session, string $state): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        $this->client->conceptResolved = true;
        $this->client->outcomeStatusCode = $status;
        $this->client->duringExchange = function () use ($started): void {
            $this->client->exchangeBehaviour = 'timeout';
            $this->assertCode('isds_gateway_outcome_uncertain', fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2'));
            $this->client->exchangeBehaviour = 'ok';
        };
        self::assertSame($session, $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-3')['state']);
        $row = $this->outbox->find($this->supplierId, $outboxId);
        self::assertSame([$state, $state === 'sent' ? 'DM-9000' : null], [$row['dispatch_state'], $row['external_message_id']]);
    }

    /** Uzavřenou relaci pozdější zamítnutí nezmění a odpověď řekne, jak opravdu skončila. */
    public function testRejectionAfterTheApprovalChangesNothing(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        $this->client->conceptResolved = true;
        $this->client->duringExchange = function () use ($started): void {
            // Schválení se do relace zapsalo, do fronty ještě ne.
            self::assertNotNull($this->sessions->markApproved($this->supplierId, $started['session_id'], 'DM-9000', '0000', null));
            $this->client->outcomeStatusCode = IsdsGatewayCredential::STATUS_REJECTED_BY_USER;
        };
        self::assertSame('approved', $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2')['state']);
        self::assertSame('sending', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
        // Číslo zprávy aplikace zná, takže zápis do fronty dokončí bez přístupu do datové schránky.
        self::assertSame('DM-9000', $this->queue->adoptKnownMessage($this->supplierId, $outboxId)['external_message_id']);
        self::assertSame('sent', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
    }

    /** Proces spadl po vložení konceptu: schválení se zapíše před vypršením, po něm i po ručním uzavření. */
    #[\PHPUnit\Framework\Attributes\TestWith(['živá'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['vypršelá'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['uzavřená'])]
    public function testApprovalAfterACrashDuringInsertionIsRecorded(string $case): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $claimed = $this->outbox->claimForGatewaySending($this->supplierId, $outboxId, $this->userId);
        if ($case !== 'živá') {
            $this->expireSession($started['session_id']);
        }
        if ($case === 'uzavřená') {
            self::assertNotNull($this->outbox->resolveAsNotSent($this->supplierId, $outboxId, 'Syntetická poznámka.', (int) $claimed['row_version']));
        }
        // Návrat bez výsledku nic nemění a koncept podruhé nevloží.
        $this->assertCode($case === 'živá' ? 'isds_gateway_session_conflict' : 'submission_not_ready',
            fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
        self::assertSame([], $this->client->pushedConcepts);
        self::assertSame('awaiting_login', $this->sessions->find($this->supplierId, $started['session_id'])['state']);

        $this->client->conceptResolved = true;
        self::assertSame('approved', $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2')['state']);
        self::assertSame('DM-9000', $this->outbox->find($this->supplierId, $outboxId)['external_message_id']);
    }

    /** Dva návraty téže relace: druhý nesmí nejistý výsledek prvního přepsat na „neodešlo“. */
    public function testSecondReturnCannotOverwriteAnUncertainResult(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->client->conceptBehaviour = 'timeout';
        $this->client->duringExchange = fn () => $this->assertCode('isds_gateway_concept_uncertain',
            fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
        $this->assertCode('isds_gateway_submission_moved', fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2'));
        self::assertSame('send_uncertain', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
        self::assertSame('uncertain', $this->sessions->find($this->supplierId, $started['session_id'])['state']);
    }

    /** Dokud koncept vkládá jiný návrat, relaci nikdo nezavře jako neúspěšnou. */
    public function testClaimedSessionCannotBeClosedAsUnclaimed(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $id = $this->service->start($this->supplierId, $outboxId, $this->userId)['session_id'];
        $this->db->pdo()->exec('SAVEPOINT unclaimed');
        $this->sessions->closeUnclaimed($this->supplierId, $id, 'failed', 'synthetic', 'Syntetická chyba.');
        self::assertSame('failed', $this->sessions->find($this->supplierId, $id)['state']);
        $this->db->pdo()->exec('ROLLBACK TO SAVEPOINT unclaimed');
        self::assertNotNull($this->outbox->claimForGatewaySending($this->supplierId, $outboxId, $this->userId));
        $this->sessions->closeUnclaimed($this->supplierId, $id, 'failed', 'synthetic', 'Syntetická chyba.');
        self::assertSame('awaiting_login', $this->sessions->find($this->supplierId, $id)['state']);
    }

    /** Zahájení jiného podání se vypršelé zprávy s přiznáním nedotkne, za nejistou se bere už při čtení. */
    public function testStartingAnotherMessageLeavesTheExpiredOneAlone(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        $this->expireSession($started['session_id']);
        $before = $this->outbox->find($this->supplierId, $outboxId);
        $this->service->expireStaleSessions();
        self::assertSame($before, $this->outbox->find($this->supplierId, $outboxId));
        $listed = array_column($this->queue->listForSupplier($this->supplierId, 'production'), 'dispatch_state', 'id');
        self::assertSame('send_uncertain', $listed[$outboxId]);
    }

    /** Neznámý výsledek schválení: zpráva je nejistá a návrat se stejným přihlášením na tom nic nezmění. */
    public function testUnknownApprovalKeepsTheMessageUncertain(): void
    {
        $outboxId = $this->enqueueIncomeTax();
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1');
        $this->client->exchangeBehaviour = 'timeout';
        $this->assertCode('isds_gateway_outcome_uncertain', fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2'));
        self::assertSame('send_uncertain', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
        $this->client->exchangeBehaviour = 'refuse';
        self::assertSame('uncertain', $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2')['state']);
        self::assertSame('send_uncertain', $this->outbox->find($this->supplierId, $outboxId)['dispatch_state']);
    }

    /** Mzdy a ostatní podklady kontrola přiznání nemění: návrat do živé relace nic neověřuje a neúspěch ji nezavírá. */
    public function testOtherAgendasKeepTheirSessionBehaviour(): void
    {
        $outboxId = $this->enqueue($this->supplierId, $this->recipientId);
        $started = $this->service->start($this->supplierId, $outboxId, $this->userId);
        $this->rejectArtifactAt = 'resolve';
        self::assertTrue($this->service->start($this->supplierId, $outboxId, $this->userId)['resumed']);
        $this->assertStale(fn () => $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-1'));
        self::assertSame('awaiting_login', $this->sessions->findActiveForOutbox($this->supplierId, $outboxId)['state']);

        $this->rejectArtifactAt = null;
        $this->service->complete($this->supplierId, $this->userId, $started['app_token'], '01-session-2');
        $this->rejectArtifactAt = 'resolve';
        $resumed = $this->service->start($this->supplierId, $outboxId, $this->userId);
        self::assertTrue($resumed['resumed']);
        self::assertSame('awaiting_approval', $this->sessions->findActiveForOutbox($this->supplierId, $outboxId)['state']);
    }

    /** Souběh zámků má vlastní odpověď jen u daně z příjmů. Mzdám a DPH by hláška o přiznání lhala. */
    public function testLockConflictResponseIsOnlyForIncomeTax(): void
    {
        $action = (new \ReflectionClass(IsdsGatewayAction::class))->newInstanceWithoutConstructor();
        foreach (['dispatch' => $this->service, 'outbox' => $this->outbox] as $name => $value) {
            (new \ReflectionProperty($action, $name))->setValue($action, $value);
        }
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/submissions/gateway/start')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
        $tax = $this->enqueueIncomeTax();
        $payroll = $this->enqueue($this->supplierId, $this->recipientId);
        $this->artifactFailure = new \PDOException('Lock wait timeout exceeded');
        $this->artifactFailure->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];

        $response = $action->start($request, new Response(), ['id' => (string) $tax]);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('tax_return_busy', (string) $response->getBody());
        try {
            $action->start($request, new Response(), ['id' => (string) $payroll]);
            self::fail('Chyba databáze u jiné agendy se nesmí vydávat za souběh nad přiznáním.');
        } catch (\PDOException $e) {
            self::assertSame($this->artifactFailure, $e);
        }
    }

    private function assertCode(string $code, callable $operation): void
    {
        try {
            $operation();
        } catch (SubmissionChannelException $e) {
            self::assertSame($code, $e->errorCode);
            return;
        }
        self::fail("Mělo skončit chybou $code.");
    }

    private function expireSession(int $id, int $seconds = -60): void
    {
        $this->db->pdo()->prepare('UPDATE isds_gateway_sessions SET expires_at = ?, row_version = row_version + 1 WHERE id = ?')
            ->execute([gmdate('Y-m-d H:i:s', time() + $seconds), $id]);
    }

    private function assertStale(callable $operation): void
    {
        try {
            $operation();
            self::fail('Zastaralé přiznání nesmí branou projít.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('income_tax_filing_not_current', $e->errorCode);
        }
    }

    // ───────────────────────── pomocné ─────────────────────────

    private function enqueue(int $supplierId, int $recipientId): int
    {
        $result = $this->queue->enqueue(
            $supplierId,
            self::ENVIRONMENT,
            'isds',
            'HOZ',
            'document',
            42,
            $recipientId,
            'Testovací podání odesílací branou',
            $this->userId,
        );

        return (int) $result['row']['id'];
    }

    /** DPPD10 je pod kontrolou přiznání a nemá vlastní schéma fronty, stačí mu proto zástupný podklad. */
    private function enqueueIncomeTax(): int
    {
        return (int) $this->outbox->enqueue([
            'supplier_id' => $this->supplierId, 'environment' => 'production', 'channel' => 'isds', 'agenda_code' => 'DPPD10',
            'recipient_id' => $this->recipientId, 'recipient_box_id' => 'abcdefg', 'subject' => 'Syntetické přiznání',
            'artifact_kind' => 'tax_submission', 'artifact_id' => 42, 'artifact_filename' => 'podani.xml',
            'artifact_sha256' => hash('sha256', $this->artifactBytes), 'correlation_reference' => 'TEST-F15-GATEWAY', 'created_by' => $this->userId,
        ], 'f15-gateway')['row']['id'];
    }

    /**
     * Druhý uživatel klonováním prvního.
     *
     * Testovací databáze má jen jeden účet, ale vazba „dokončit smí jen ten,
     * kdo začal" se bez druhého uživatele ověřit nedá — a přeskočený test by
     * ji nehlídal vůbec.
     */
    private function cloneUser(\PDO $pdo, int $templateId): int
    {
        $columns = $pdo->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
                AND COLUMN_NAME NOT IN ('id')
                AND (EXTRA IS NULL OR EXTRA NOT LIKE '%GENERATED%')"
        )->fetchAll(\PDO::FETCH_COLUMN);

        $quoted = array_map(static fn (string $c): string => '`' . $c . '`', $columns);
        // E-mail je unikátní, takže se musí odlišit už v INSERTu — dodatečný
        // UPDATE by nepomohl, kolize nastane hned při zápisu.
        $selected = array_map(
            static fn (string $c): string => $c === 'email' ? '?' : '`' . $c . '`',
            $columns,
        );

        $pdo->prepare(
            'INSERT INTO users (' . implode(',', $quoted) . ')
             SELECT ' . implode(',', $selected) . ' FROM users WHERE id = ?'
        )->execute(['gateway-clone-' . bin2hex(random_bytes(6)) . '@example.invalid', $templateId]);

        return (int) $pdo->lastInsertId();
    }

    private function recipient(SubmissionRecipientRepository $recipients, int $supplierId): int
    {
        return $recipients->upsertForSupplier($supplierId, [
            'code' => 'fu_testovaci',
            'name' => 'Testovací finanční úřad',
            'kind' => 'tax_office',
            'isds_box_id' => 'abcdefg',
            'source_url' => 'https://example.test/synteticky-zdroj',
            'source_note' => 'Syntetický záznam pro test',
            'is_active' => true,
        ], $this->userId);
    }

    private function stubArtifacts(): SubmissionArtifactResolver
    {
        return new class ($this) implements SubmissionArtifactResolver {
            public function __construct(private readonly IsdsGatewayDispatchServiceTest $test) {}

            public function resolve(int $supplierId, string $artifactKind, int $artifactId): ?array
            {
                $this->test->assertArtifactAllowed('resolve');

                if ($artifactKind === 'payroll_submission') {
                    return [
                        'filename' => 'podani.xml',
                        'mime' => 'application/xml',
                        'bytes' => $this->test->currentArtifactBytes(),
                        'authority' => [
                            'kind' => 'payroll_submission', 'agenda_code' => 'JMHZ25', 'status' => 'ready',
                            'environment' => $this->test->gatewayEnvironment(), 'direction' => 'outbound',
                            'artifact_kind' => 'outbound_xml', 'xsd_version' => 'synthetic',
                        ],
                    ];
                }

                return [
                    'filename' => 'podani.xml',
                    'mime' => 'application/xml',
                    'bytes' => $this->test->currentArtifactBytes(),
                ] + ($artifactKind !== 'tax_submission' ? [] : ['authority' => [
                    'kind' => 'tax_submission', 'form_code' => 'dppd10', 'status' => 'generated', 'validation_status' => 'passed',
                    'sha256_match' => true, 'epo_attempt_active' => false, 'vat_annual_filing_current' => true,
                ]]);
            }

            public function resolveForRecord(int $supplierId, string $artifactKind, int $artifactId): ?array
            {
                return $this->resolve($supplierId, $artifactKind, $artifactId);
            }

            public function assertStillDispatchable(int $supplierId, string $artifactKind, int $artifactId, ?int $ownMessageId = null): void
            {
                $this->test->ownMessageIds[] = $ownMessageId;
                $this->test->assertArtifactAllowed('dispatch');
            }
        };
    }

    public function assertArtifactAllowed(string $step): void
    {
        if ($this->artifactFailure !== null) {
            throw $this->artifactFailure;
        }
        if ($this->rejectArtifactAt === $step) {
            throw new SubmissionChannelException($this->rejectArtifactWith, 'XML neodpovídá aktuálnímu finálnímu přiznání.', 409);
        }
    }

    public function gatewayEnvironment(): string
    {
        return self::ENVIRONMENT;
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
