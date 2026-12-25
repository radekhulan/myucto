<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\EpoDirectSubmissionRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Repository\TaxSubmissionEpoRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Epo\EpoClient;
use MyInvoice\Service\Epo\EpoDirectClient;
use MyInvoice\Service\Epo\EpoDirectSubmissionService;
use MyInvoice\Service\Epo\EpoSigningCredentialService;
use MyInvoice\Service\Epo\EpoSubmissionException;
use MyInvoice\Service\Epo\EpoSubmissionService;
use MyInvoice\Service\Epo\TaxSubmissionDocumentService;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Přiznání se změní druhým spojením mezi kontrolou a zabráním pokusu. Data jsou potvrzená, aby je
 * druhé spojení vidělo, a uklízí se adresně. Finální přiznání je bez snímku, jako po převodu.
 */
final class IncomeTaxSubmissionRaceTest extends TestCase
{
    private const YEAR = 2019;

    private Connection $db;
    private PDO $other;
    private int $supplierId;
    private int $userId;
    /** @var list<int> */
    private array $ids = [];

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        self::assertFalse($pdo->inTransaction());
        $config = $container->get(Config::class);
        $this->other = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config->get('db.host', '127.0.0.1'), (int) $config->get('db.port', 3306), $config->get('db.name')),
            $config->get('db.user'), $config->get('db.pass', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->supplierId = (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->cleanReturn();
        $returns = new TaxReturnRepository($this->db);
        $returns->create($this->supplierId, self::YEAR, 'fo', [], $this->userId);
        self::assertNotNull($returns->finalize($this->supplierId, self::YEAR, 'fo', [], 1));
        $returns->setLastSubmission($this->supplierId, self::YEAR, 'fo', $this->archive());
    }

    protected function tearDown(): void
    {
        if (!isset($this->other)) {
            return;
        }
        if ($this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
        $this->cleanReturn();
        foreach ($this->ids as $id) {
            $this->db->pdo()->prepare("DELETE FROM submission_outbox WHERE artifact_kind = 'tax_submission' AND artifact_id = ? AND supplier_id = ?")->execute([$id, $this->supplierId]);
            $this->db->pdo()->prepare('DELETE FROM tax_submission_attempts WHERE tax_submission_id = ?')->execute([$id]);
            $this->db->pdo()->prepare('DELETE FROM tax_submissions WHERE id = ?')->execute([$id]);
        }
    }

    public static function changes(): array
    {
        return [
            'předání, znovuotevření' => ['handoff', 'reopen', 'income_tax_filing_not_current'],
            'předání, totéž XML z jiného řádku' => ['handoff', 'twin', 'submission_outcome_unresolved'],
            'předání, souběh zámků' => ['handoff', 'lock', 'tax_return_busy'],
            'přímé podání, znovuotevření' => ['direct', 'reopen', 'income_tax_filing_not_current'],
            'přímé podání, totéž XML z jiného řádku' => ['direct', 'twin', 'submission_outcome_unresolved'],
            'přímé podání, souběh zámků' => ['direct', 'lock', 'tax_return_busy'],
            'předání, týž řádek odesílá datovka' => ['handoff', 'sending', 'isds_dispatch_active'],
            'přímé podání, týž řádek odesílá datovka' => ['direct', 'sending', 'isds_dispatch_active'],
            'přímé podání, týž řádek zařazený do fronty' => ['direct', 'ready', 'isds_dispatch_active'],
        ];
    }

    #[DataProvider('changes')]
    public function testChangeAfterTheFirstCheckStopsTheDispatch(string $channel, string $change, string $code): void
    {
        $id = $this->ids[0];
        $twin = $this->archive();
        $real = new TaxSubmissionEpoRepository($this->db);
        $repo = $this->createStub(TaxSubmissionEpoRepository::class);
        $locked = false;
        $repo->method('activeIsdsDispatch')->willReturnCallback(function (int $submissionId, int $supplierId) use ($real, &$locked): ?array {
            return $locked ? $real->activeIsdsDispatch($submissionId, $supplierId) : null;
        });
        $repo->method('lockSubmission')->willReturnCallback(function (int $submissionId, int $supplierId) use ($real, $change, $twin, &$locked): ?array {
            $locked = true;
            match ($change) {
                'reopen' => $this->other->prepare("UPDATE income_tax_returns SET status = 'draft' WHERE supplier_id = ? AND year = ? AND taxpayer_type = 'fo'")
                    ->execute([$this->supplierId, self::YEAR]),
                'twin' => $this->other->prepare("INSERT INTO tax_submission_attempts (supplier_id, tax_submission_id, idempotency_key, request_sha256, channel, status, epo_environment)
                    SELECT supplier_id, id, 'f15-race', xml_sha256, 'epo_direct', 'submitting', 'production' FROM tax_submissions WHERE id = ?")->execute([$twin]),
                'lock' => $this->holdReturn(),
                'sending', 'ready' => $this->dataBoxMessage($submissionId, $change),
            };
            return $real->lockSubmission($submissionId, $supplierId);
        });

        try {
            $channel === 'handoff' ? $this->handoff($repo, $id) : $this->direct($repo, $id);
            self::fail('Zastaralé nebo dvojí podání nesmí odejít.');
        } catch (EpoSubmissionException $e) {
            self::assertSame($code, $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        } finally {
            if ($this->other->inTransaction()) {
                $this->other->rollBack();
            }
        }
        self::assertFalse($this->db->pdo()->inTransaction());
        self::assertSame([], $real->attempts($id, $this->supplierId));
    }

    /**
     * Druhý proces drží přiznání a zabírá pokus nad jiným řádkem s týmž XML. Předání čeká na zámek a po jeho
     * uvolnění musí potvrzený pokus vidět, i když server nemá izolaci snímku, která by starý pohled odmítla.
     */
    public function testWaitingHandoffSeesTheAttemptCommittedWhileItWaited(): void
    {
        $twin = $this->archive();
        $pdo = $this->db->pdo();
        $pdo->exec('SET SESSION innodb_snapshot_isolation = 0');
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $config = Bootstrap::buildContainer()->get(Config::class);
        $ready = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'income-tax-' . bin2hex(random_bytes(4));
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/IncomeTaxSubmissionLockWorker.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv() + [
                'TAX_WORKER_HOST' => (string) $config->get('db.host', '127.0.0.1'),
                'TAX_WORKER_PORT' => (string) $config->get('db.port', 3306),
                'TAX_WORKER_DB' => (string) $config->get('db.name'),
                'TAX_WORKER_USER' => (string) $config->get('db.user'),
                'TAX_WORKER_PASS' => (string) $config->get('db.pass', ''),
                'TAX_WORKER_SUPPLIER' => (string) $this->supplierId,
                'TAX_WORKER_YEAR' => (string) self::YEAR,
                'TAX_WORKER_SUBMISSION' => (string) $twin,
                'TAX_WORKER_READY' => $ready,
            ]);
        self::assertIsResource($process);
        try {
            $deadline = microtime(true) + 20;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(50000);
                clearstatcache(true, $ready);
            }
            if (!is_file($ready)) {
                self::fail('Souběžné odeslání nezamklo přiznání: ' . stream_get_contents($pipes[2]));
            }
            $started = microtime(true);
            try {
                $this->handoff(new TaxSubmissionEpoRepository($this->db), $this->ids[0]);
                self::fail('Totéž přiznání se už odesílá z jiného záznamu.');
            } catch (EpoSubmissionException $e) {
                self::assertSame('submission_outcome_unresolved', $e->errorCode);
            }
            self::assertGreaterThan(1.0, microtime(true) - $started, 'Předání na zámek nečekalo, test nic nedokazuje.');
        } finally {
            $stderr = stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $exit = proc_close($process);
            @unlink($ready);
            $pdo->exec('SET SESSION innodb_snapshot_isolation = DEFAULT');
        }
        self::assertSame(0, $exit, $stderr);
        self::assertSame([], (new TaxSubmissionEpoRepository($this->db))->attempts($this->ids[0], $this->supplierId));
    }

    /** Zamčené podání DPH skončí původní chybou databáze, hláška o přiznání k dani z příjmů k němu nepatří. */
    public function testLockConflictOfAnotherFormIsNotReportedAsIncomeTax(): void
    {
        $vat = $this->ids[] = (new TaxSubmissionRepository($this->db))->archive($this->supplierId, 'dphdp3', self::YEAR, 1, null, '<Pisemnost/>', [], 'passed', [], $this->userId);
        $this->holdReturn();
        $this->other->prepare('SELECT id FROM tax_submissions WHERE id = ? FOR UPDATE')->execute([$vat]);
        try {
            $this->handoff(new TaxSubmissionEpoRepository($this->db), $vat);
            self::fail('Zamčené podání nejde předat.');
        } catch (\PDOException $e) {
            self::assertSame(1205, (int) ($e->errorInfo[1] ?? 0));
        } finally {
            $this->other->rollBack();
        }
    }

    /** Skutečné čekání na zámek ve frontě datové schránky skončí opakovatelnou chybou, DPH přiznání k dani z příjmů nečeká. */
    public function testLockConflictInTheDataBoxChannelIsRetryableAndOnlyForIncomeTax(): void
    {
        $resolver = Bootstrap::buildContainer()->get(\MyInvoice\Service\Submission\DefaultSubmissionArtifactResolver::class);
        $own = new \ReflectionProperty($resolver, 'db');
        $pdo = $own->getValue($resolver)->pdo();
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $vat = $this->ids[] = (new TaxSubmissionRepository($this->db))->archive($this->supplierId, 'dphdp3', self::YEAR, 1, null, '<Pisemnost/>', [], 'passed', [], $this->userId);
        $this->holdReturn();
        $this->other->prepare('SELECT id FROM tax_submissions WHERE id = ? FOR UPDATE')->execute([$vat]);
        $resolver->assertStillDispatchable($this->supplierId, 'tax_submission', $vat);
        try {
            $resolver->assertStillDispatchable($this->supplierId, 'tax_submission', $this->ids[0]);
            self::fail('Souběh zámku musí odeslání zastavit.');
        } catch (\MyInvoice\Service\Submission\Channel\SubmissionChannelException $e) {
            self::assertSame('tax_return_busy', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        } finally {
            $this->other->rollBack();
        }
        self::assertFalse($pdo->inTransaction());
        $resolver->assertStillDispatchable($this->supplierId, 'tax_submission', $this->ids[0]);
    }

    /** Opačné pořadí: přímé podání téhož řádku zabere pokus mezi kontrolou fronty a síťovým voláním datovky. */
    public function testDirectSubmissionStartedAfterTheCheckStopsTheDataBox(): void
    {
        $resolver = Bootstrap::buildContainer()->get(\MyInvoice\Service\Submission\DefaultSubmissionArtifactResolver::class);
        $id = $this->ids[0];
        $this->dataBoxMessage($id, 'sending');
        $message = (int) $this->other->query("SELECT id FROM submission_outbox WHERE artifact_kind = 'tax_submission' AND artifact_id = $id")->fetchColumn();
        self::assertNotNull($resolver->resolve($this->supplierId, 'tax_submission', $id));
        $resolver->assertStillDispatchable($this->supplierId, 'tax_submission', $id, ownMessageId: $message);
        $this->other->prepare("INSERT INTO tax_submission_attempts (supplier_id, tax_submission_id, idempotency_key, request_sha256, channel, status, epo_environment)
            SELECT supplier_id, id, 'f15-race-own', xml_sha256, 'epo_direct', 'submitting', 'production' FROM tax_submissions WHERE id = ?")->execute([$id]);
        try {
            $resolver->assertStillDispatchable($this->supplierId, 'tax_submission', $id, ownMessageId: $message);
            self::fail('Podání už odchází přes EPO, datovou schránkou nesmí.');
        } catch (\MyInvoice\Service\Submission\Channel\SubmissionChannelException $e) {
            self::assertSame('submission_outcome_unresolved', $e->errorCode);
        }
    }

    /** Chyba po založení pokusu ho uzavře: souběh jde zopakovat, ostatní se hlásí obecně a nic nezůstane rozjeté. */
    public function testFailureAfterTheAttemptWasClaimedClosesIt(): void
    {
        $id = $this->ids[0];
        $conflict = new \PDOException('synthetic');
        $conflict->errorInfo = ['HY000', 1205, 'synthetic'];
        $repo = new TaxSubmissionEpoRepository($this->db);
        foreach ([[$conflict, 'tax_return_busy', 409], [new \RuntimeException('synthetic'), 'handoff_failed', 500]] as [$failure, $code, $status]) {
            try {
                $this->handoff($repo, $id, $failure);
                self::fail('Předání nesmí vzniknout.');
            } catch (EpoSubmissionException $e) {
                self::assertSame([$code, $status], [$e->errorCode, $e->httpStatus]);
            }
            self::assertNull($repo->activeAttempt($id, $this->supplierId, 'test'));
        }
    }

    public function testCachedHandoffChecksAttemptAndOtherCopiesBeforeReopening(): void
    {
        $id = $this->ids[0];
        $repo = new TaxSubmissionEpoRepository($this->db);
        $submissions = new TaxSubmissionRepository($this->db);
        $sha = $submissions->find($id, $this->supplierId)['xml_sha256'];
        $attempt = $repo->insertAttempt($this->supplierId, $id, bin2hex(random_bytes(16)), $sha, $this->userId, 'production');
        self::assertTrue($repo->markHandoffCreated($attempt, 200, date('Y-m-d H:i:s', time() + 600)));
        $service = new EpoSubmissionService($this->db, $repo, $this->createStub(TaxSubmissionDocumentService::class),
            new EpoClient(new Client(['handler' => HandlerStack::create(new MockHandler([]))])));
        $service->checkHandoff($id, $this->supplierId, $attempt);
        try {
            $service->checkHandoff($id, $this->supplierId, $attempt + 1);
            self::fail('Odkaz jiného pokusu nesmí projít.');
        } catch (EpoSubmissionException $e) {
            self::assertSame('handoff_replaced', $e->errorCode);
        }
        $submissions->markSubmitted($this->archive(), $this->supplierId, date('Y-m-d H:i:s'), 'ISDS 9900007', $this->userId);
        try {
            $service->checkHandoff($id, $this->supplierId, $attempt);
            self::fail('XML je již podané z jiného záznamu.');
        } catch (EpoSubmissionException $e) {
            self::assertSame('already_submitted', $e->errorCode);
        }
        self::assertSame($attempt, $repo->activeAttempt($id, $this->supplierId)['id']);
    }

    private function dataBoxMessage(int $submissionId, string $state): void
    {
        $this->other->prepare("INSERT INTO submission_outbox (supplier_id, environment, channel, agenda_code, recipient_box_id, subject, artifact_kind, artifact_id,
                artifact_filename, artifact_sha256, idempotency_key_hash, correlation_reference, created_by, dispatch_state, confirmed_by, confirmed_at)
            SELECT supplier_id, 'production', 'isds', 'DPFDP7', 'abcdefg', 'Syntetické DPFO', 'tax_submission', id,
                'synthetic.xml', xml_sha256, UNHEX(SHA2(CONCAT('f15-race-', id), 256)), CONCAT('TEST-F15-RACE-', id), ?, ?, ?, NOW()
              FROM tax_submissions WHERE id = ?")->execute([$this->userId, $state, $this->userId, $submissionId]);
    }

    private function holdReturn(): void
    {
        $this->db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $this->other->beginTransaction();
        $this->other->prepare("SELECT id FROM income_tax_returns WHERE supplier_id = ? AND year = ? AND taxpayer_type = 'fo' FOR UPDATE")
            ->execute([$this->supplierId, self::YEAR]);
    }

    private function handoff(TaxSubmissionEpoRepository $repo, int $id, ?\Throwable $failure = null): void
    {
        $documents = $this->createStub(TaxSubmissionDocumentService::class);
        if ($failure !== null) {
            $documents->method('ensureSourceXml')->willThrowException($failure);
        }
        // Prázdná fronta odpovědí: jakýkoli pokus o síť test shodí.
        (new EpoSubmissionService($this->db, $repo, $documents,
            new EpoClient(new Client(['handler' => HandlerStack::create(new MockHandler([]))]))))->createHandoff($id, $this->supplierId, $this->userId);
    }

    private function direct(TaxSubmissionEpoRepository $repo, int $id): void
    {
        $submission = (new TaxSubmissionRepository($this->db))->find($id, $this->supplierId);
        $attempts = $this->createMock(EpoDirectSubmissionRepository::class);
        $attempts->method('findAttempt')->willReturn(['status' => 'test_passed', 'requested_by' => $this->userId,
            'epo_environment' => 'production', 'request_sha256' => $submission['xml_sha256'], 'signing_credential_id' => 1]);
        $attempts->expects(self::never())->method('claimTestPassedAttempt');
        $client = new EpoDirectClient(new Client(['handler' => HandlerStack::create(new MockHandler([]))]), 'production');
        $service = (new \ReflectionClass(EpoDirectSubmissionService::class))->newInstanceWithoutConstructor();
        foreach (['db' => $this->db, 'submissions' => new TaxSubmissionRepository($this->db), 'epo' => $repo, 'direct' => $attempts,
            'credentials' => $this->createStub(EpoSigningCredentialService::class), 'client' => $client] as $name => $value) {
            (new \ReflectionProperty($service, $name))->setValue($service, $value);
        }
        $service->submit($id, $this->supplierId, $this->userId, 1);
    }

    private function archive(): int
    {
        return $this->ids[] = (new TaxSubmissionRepository($this->db))->archive($this->supplierId, 'dpfdp7', self::YEAR, null, null,
            '<Pisemnost><DPFDP7><VetaD dap_typ="B" rok="2019"/></DPFDP7></Pisemnost>', [], 'passed', [], $this->userId);
    }

    private function cleanReturn(): void
    {
        $this->db->pdo()->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        $this->db->pdo()->prepare("DELETE FROM income_tax_returns WHERE supplier_id = ? AND year = ? AND taxpayer_type = 'fo'")
            ->execute([$this->supplierId, self::YEAR]);
    }
}
