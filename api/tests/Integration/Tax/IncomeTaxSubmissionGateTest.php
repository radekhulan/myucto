<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\DefaultSubmissionArtifactResolver;
use MyInvoice\Service\Submission\SubmissionOutboxService;
use MyInvoice\Service\Tax\Return\IncomeTaxSubmissionGate;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Které archivované XML DPPO 500 a DPFO smí odejít a že zápis už odeslaného nic nezastaví. */
final class IncomeTaxSubmissionGateTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const YEAR = 2024;

    private ContainerInterface $container;
    private Connection $db;
    private TaxReturnRepository $returns;
    private TaxSubmissionRepository $submissions;
    private int $supplierId;
    private int $userId;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $source = (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $this->userId);
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare("UPDATE supplier SET taxpayer_type = 'po', accounting_mode = 'double_entry', tax_accounting_decree = '500' WHERE id = ?")
            ->execute([$this->supplierId]);
        foreach (['supplier_accounting_modes', 'supplier_accounting_frameworks', 'accounting_periods'] as $table) {
            $pdo->prepare("DELETE FROM $table WHERE supplier_id = ?")->execute([$this->supplierId]);
        }
        $pdo->prepare("INSERT INTO supplier_accounting_modes (supplier_id, effective_from, accounting_mode) VALUES (?, '1900-01-01', 'double_entry')")
            ->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, '1900-01-01', 'cz_500')")
            ->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, 2024, '2024-01-01', '2024-12-31', 'open')")
            ->execute([$this->supplierId]);
        $this->returns = new TaxReturnRepository($this->db);
        $this->submissions = new TaxSubmissionRepository($this->db);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public static function types(): array
    {
        return ['DPPO 500' => ['po'], 'DPFO' => ['fo']];
    }

    #[DataProvider('types')]
    public function testOnlyCurrentFinalXmlMayLeave(string $type): void
    {
        $old = $this->finalized($type, 'radne', 'A');
        $this->assertAllowed($old);

        $this->returns->reopen($this->supplierId, self::YEAR, $type, $this->version($type, 'radne'), 'radne');
        $this->assertRejected($old, 'income_tax_filing_not_current');

        $new = $this->finalized($type, 'radne', 'B');
        $this->assertRejected($old, 'income_tax_filing_not_current');
        $this->assertAllowed($new);
    }

    #[DataProvider('types')]
    public function testXmlWithoutReturnIsRejected(string $type): void
    {
        $this->assertRejected($this->archive($type, $this->xml($type, 'radne', 'A')), 'income_tax_filing_not_current');
    }

    public function testSameXmlPassesAfterNewFinalization(): void
    {
        $id = $this->finalized('po', 'radne', 'A');
        $this->returns->reopen($this->supplierId, self::YEAR, 'po', $this->version('po', 'radne'), 'radne');
        $this->finalized('po', 'radne', 'A');
        $this->assertAllowed($id);
    }

    #[DataProvider('types')]
    public function testUnfiledRegularSurvivesFinalizedCorrectiveUntilItIsProvablyFiled(string $type): void
    {
        $regular = $this->finalized($type, 'radne', 'A');
        $corrective = $this->finalized($type, 'opravne', 'B');
        $this->assertAllowed($regular);

        // Migrace 1110 označila `submitted` i jen vygenerovaná XML, bez identifikátoru a autora.
        $this->db->pdo()->prepare("UPDATE tax_submissions SET status = 'submitted', submitted_at = NOW() WHERE id = ?")->execute([$corrective]);
        $this->assertAllowed($regular);

        $this->submissions->markSubmitted($corrective, $this->supplierId, '2025-03-01 10:00:00', null, $this->userId);
        $this->assertRejected($regular, 'income_tax_filing_superseded');
    }

    public static function evidence(): array
    {
        return [
            'přijato' => ["UPDATE tax_submissions SET status = 'accepted' WHERE id = ?"],
            'identifikátor podání' => ["UPDATE tax_submissions SET status = 'submitted', submission_ref = 'TEST-1' WHERE id = ?"],
            'potvrzený pokus EPO' => ["INSERT INTO tax_submission_attempts (supplier_id, tax_submission_id, idempotency_key, request_sha256, status, epo_environment)
                SELECT supplier_id, id, 'f15-evidence', xml_sha256, 'confirmed', 'production' FROM tax_submissions WHERE id = ?"],
            'zkušební pokus EPO nestačí' => ["INSERT INTO tax_submission_attempts (supplier_id, tax_submission_id, idempotency_key, request_sha256, status, epo_environment)
                SELECT supplier_id, id, 'f15-evidence', xml_sha256, 'confirmed', 'test' FROM tax_submissions WHERE id = ?", false],
        ];
    }

    #[DataProvider('evidence')]
    public function testEvidenceOfFiling(string $sql, bool $filed = true): void
    {
        $regular = $this->finalized('po', 'radne', 'A');
        $corrective = $this->finalized('po', 'opravne', 'B');
        $this->db->pdo()->prepare("UPDATE tax_submissions SET status = 'submitted' WHERE id = ?")->execute([$corrective]);
        $this->db->pdo()->prepare($sql)->execute([$corrective]);
        $filed ? $this->assertRejected($regular, 'income_tax_filing_superseded') : $this->assertAllowed($regular);
    }

    /** Zápis do archivu se po odeslání nemusí povést, ID ostré zprávy přesto podání dokládá. */
    public function testDataMessageIdIsEvidenceOfFilingUnlessRejected(): void
    {
        $regular = $this->finalized('po', 'radne', 'A');
        $corrective = $this->finalized('po', 'opravne', 'B');
        $outbox = $this->queue($corrective, 'production');
        $this->assertAllowed($regular);
        $this->container->get(SubmissionOutboxService::class)
            ->markSentManually($this->supplierId, $outbox, $this->userId, '123456789', new \DateTimeImmutable('-1 hour'));
        $status = $this->db->pdo()->prepare('UPDATE tax_submissions SET status = ?, submission_ref = NULL, submitted_by = NULL WHERE id = ?');
        $status->execute(['generated', $corrective]);
        $this->assertRejected($regular, 'income_tax_filing_superseded');
        $this->assertRejected($corrective, 'already_submitted');
        $status->execute(['rejected', $corrective]);
        $this->assertAllowed($regular);
    }

    #[DataProvider('types')]
    public function testSameXmlFromAnotherArchiveRowCannotBeFiledTwice(string $type): void
    {
        $first = $this->finalized($type, 'radne', 'A');
        $second = $this->archive($type, (string) $this->submissions->find($first, $this->supplierId)['xml_content']);
        $this->assertAllowed($second);
        $this->submissions->markSubmitted($first, $this->supplierId, '2025-03-01 10:00:00', null, $this->userId);
        $this->assertRejected($second, 'already_submitted');
        $this->db->pdo()->prepare("UPDATE tax_submissions SET status = 'rejected' WHERE id = ?")->execute([$first]);
        $this->assertAllowed($second);
    }

    public static function attempts(): array
    {
        return [
            'odesílá se' => ['submitting', 'production', false], 'nejisté' => ['uncertain', 'production', false],
            'zpracovává se' => ['processing', 'production', false], 'odmítnuté' => ['rejected', 'production', true],
            'neúspěšné' => ['failed', 'production', true], 'zrušené' => ['cancelled', 'production', true],
            'zkušební' => ['uncertain', 'test', true],
        ];
    }

    #[DataProvider('attempts')]
    public function testUnresolvedAttemptOfAnotherRowBlocksTheSameVariantOnly(string $status, string $environment, bool $allowed): void
    {
        $old = $this->finalized('po', 'radne', 'A');
        $same = $this->archive('po', (string) $this->submissions->find($old, $this->supplierId)['xml_content']);
        $this->db->pdo()->prepare("INSERT INTO tax_submission_attempts (supplier_id, tax_submission_id, idempotency_key, request_sha256, channel, status, epo_environment)
            SELECT supplier_id, id, 'f15-pending', xml_sha256, 'epo_direct', ?, ? FROM tax_submissions WHERE id = ?")->execute([$status, $environment, $old]);
        $check = fn (int $id) => $allowed ? $this->assertAllowed($id) : $this->assertRejected($id, 'submission_outcome_unresolved');
        $check($same);
        $this->returns->reopen($this->supplierId, self::YEAR, 'po', $this->version('po', 'radne'), 'radne');
        $check($this->finalized('po', 'radne', 'B'));
        $this->assertAllowed($this->finalized('po', 'opravne', 'C'));
    }

    public function testMessageBeingSentBlocksTheSameXmlButWaitingInQueueDoesNot(): void
    {
        $first = $this->finalized('po', 'radne', 'A');
        $second = $this->archive('po', (string) $this->submissions->find($first, $this->supplierId)['xml_content']);
        $outbox = $this->queue($first, 'production');
        $this->assertAllowed($second);
        self::assertNotNull((new SubmissionOutboxRepository($this->db))->claimForSending($this->supplierId, $outbox, $this->userId, null));
        (new IncomeTaxSubmissionGate($this->db))->assertStillCurrent($this->supplierId, $this->submissions->find($first, $this->supplierId), 'isds', ownMessageId: $outbox);
        $this->assertRejected($second, 'isds_dispatch_active');
    }

    /** Schválení brány zná ID zprávy i tehdy, když se zápis do fronty nepovedl. */
    public function testGatewaySessionProvesOrBlocksTheDispatch(): void
    {
        $first = $this->finalized('po', 'radne', 'A');
        $second = $this->archive('po', (string) $this->submissions->find($first, $this->supplierId)['xml_content']);
        $outbox = $this->queue($first, 'production');
        $this->gatewayAwaitingApproval($outbox);
        $session = fn (string $set) => $this->db->pdo()->prepare("UPDATE isds_gateway_sessions SET $set, row_version = row_version + 1 WHERE outbox_id = ?")->execute([$outbox]);
        $this->assertRejected($second, 'isds_dispatch_active');
        $session("state = 'approved', concept_dm_id = 'DM-1', finished_at = UTC_TIMESTAMP()");
        $this->assertRejected($second, 'already_submitted');
        $rows = new SubmissionOutboxRepository($this->db);
        $rows->markFailed($this->supplierId, $outbox, 'synthetic', 'Syntetická chyba.', (int) $rows->find($this->supplierId, $outbox)['row_version']);
        $this->assertRejected($second, 'already_submitted');
        $this->assertRejected($first, 'already_submitted');
    }

    /** Vypršení bez návratu je neznámý výsledek. Blokuje i před úklidem relací a uvolní ho až ruční uzavření. */
    public function testExpiredGatewaySessionBlocksUntilResolved(): void
    {
        $first = $this->finalized('po', 'radne', 'A');
        $second = $this->archive('po', (string) $this->submissions->find($first, $this->supplierId)['xml_content']);
        $outbox = $this->queue($first, 'production');
        $this->gatewayAwaitingApproval($outbox);
        $this->db->pdo()->prepare('UPDATE isds_gateway_sessions SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, row_version = row_version + 1 WHERE outbox_id = ?')->execute([$outbox]);
        $this->assertRejected($second, 'isds_dispatch_active');
        $rows = new SubmissionOutboxRepository($this->db);
        self::assertNotNull($rows->resolveAsNotSent($this->supplierId, $outbox, 'Syntetická poznámka.', (int) $rows->find($this->supplierId, $outbox)['row_version']));
        $this->assertAllowed($second);
    }

    public function testLegacyGatewayConceptBlocksUntilExplicitResolution(): void
    {
        $first = $this->finalized('po', 'radne', 'A');
        $second = $this->archive('po', (string) $this->submissions->find($first, $this->supplierId)['xml_content']);
        $outbox = $this->queue($first, 'production');
        $this->gatewayAwaitingApproval($outbox, claim: false);
        $rows = new SubmissionOutboxRepository($this->db);
        $version = $rows->find($this->supplierId, $outbox)['row_version'];
        $this->assertRejected($second, 'isds_dispatch_active');
        self::assertNull($rows->resolveAsNotSent($this->supplierId, $outbox, 'Relace stále žije.', $version));
        $this->db->pdo()->prepare("UPDATE isds_gateway_sessions SET state = 'expired', expires_at = UTC_TIMESTAMP() - INTERVAL 1 DAY,
            finished_at = UTC_TIMESTAMP(), row_version = row_version + 1 WHERE outbox_id = ?")->execute([$outbox]);
        $this->assertRejected($second, 'isds_dispatch_active');
        $resolved = $rows->resolveAsNotSent($this->supplierId, $outbox, 'Ověřeno v odeslaných zprávách.', $version);
        self::assertSame('failed', $resolved['dispatch_state']);
        self::assertSame('gateway', $resolved['dispatch_mode']);
        $this->assertAllowed($second);
    }

    public static function laterVariants(): array
    {
        return [
            'opravné zastaví řádné' => ['radne', 1, 'opravne', 1], 'dodatečné zastaví opravné' => ['opravne', 1, 'dodatecne', 1],
            'dodatečné č. 2 zastaví č. 1' => ['dodatecne', 1, 'dodatecne', 2],
        ];
    }

    /** Dřívější přiznání nesmí úřadu dojít až po tom, které ho nahrazuje; opačné pořadí nevadí. */
    #[DataProvider('laterVariants')]
    public function testUnresolvedLaterVariantStopsTheEarlierOne(string $earlier, int $earlierSeq, string $later, int $laterSeq): void
    {
        $first = $this->finalized('po', $earlier, 'A', $earlierSeq);
        $second = $this->finalized('po', $later, 'B', $laterSeq);
        $this->epoAttempt($second, 'uncertain');
        $this->assertRejected($first, 'submission_outcome_unresolved');
        // Znovu otevřené pozdější přiznání na nejistém výsledku nic nemění.
        $this->db->pdo()->prepare("UPDATE income_tax_returns SET status = 'draft' WHERE supplier_id = ? AND variant = ? AND variant_seq = ?")->execute([$this->supplierId, $later, $laterSeq]);
        $this->assertRejected($first, 'submission_outcome_unresolved');
        $this->db->pdo()->prepare("UPDATE income_tax_returns SET status = 'final' WHERE supplier_id = ? AND variant = ? AND variant_seq = ?")->execute([$this->supplierId, $later, $laterSeq]);
        $this->db->pdo()->prepare("UPDATE tax_submission_attempts SET status = 'cancelled' WHERE tax_submission_id = ?")->execute([$second]);
        $this->assertAllowed($first);

        $this->epoAttempt($first, 'uncertain');
        $this->assertAllowed($second);
    }

    public function testLaterVariantBeingSentByDataBoxStopsTheEarlierOne(): void
    {
        $regular = $this->finalized('fo', 'radne', 'A');
        $outbox = $this->queue($this->finalized('fo', 'opravne', 'B'), 'production');
        $this->assertAllowed($regular);
        self::assertNotNull((new SubmissionOutboxRepository($this->db))->claimForSending($this->supplierId, $outbox, $this->userId, null));
        $this->assertRejected($regular, 'isds_dispatch_active');
    }

    /** Pořadí nedoloženého dodatečného neznáme: č. 1 zastaví, vyšší na dohad ne. */
    public function testUnresolvedAdditionalReturnOfUnknownOrder(): void
    {
        $this->epoAttempt($this->archive('po', $this->xml('po', 'dodatecne', 'X')), 'uncertain');
        $this->assertRejected($this->finalized('po', 'dodatecne', 'A', 1), 'submission_outcome_unresolved');
        $this->assertAllowed($this->finalized('po', 'dodatecne', 'B', 2));
    }

    /** Odesílající vynechá jen svoji zprávu. Druhá zpráva téhož řádku i druhý kanál ho zastaví. */
    public function testSenderSkipsOnlyItself(): void
    {
        $id = $this->finalized('po', 'radne', 'A');
        $row = $this->submissions->find($id, $this->supplierId);
        $gate = new IncomeTaxSubmissionGate($this->db);
        $code = function (string $channel, ?int $message = null) use ($gate, $row): ?string {
            try {
                $gate->assertStillCurrent($this->supplierId, $row, $channel, $message);
                return null;
            } catch (TaxReturnException $e) {
                return $e->errorCode;
            }
        };
        $this->epoAttempt($id, 'submitting');
        self::assertNull($code('epo'));
        self::assertSame('submission_outcome_unresolved', $code('isds'));
        $this->db->pdo()->prepare("UPDATE tax_submission_attempts SET status = 'failed' WHERE tax_submission_id = ?")->execute([$id]);

        $rows = new SubmissionOutboxRepository($this->db);
        $first = $this->queue($id, 'production');
        $failed = $rows->claimForSending($this->supplierId, $first, $this->userId, null);
        $rows->markFailed($this->supplierId, $first, 'synthetic', 'Syntetická chyba.', (int) $failed['row_version']);
        $second = $this->queue($id, 'production', 'druha');
        self::assertNotNull($rows->claimForSending($this->supplierId, $second, $this->userId, null));
        self::assertNull($code('isds', $second));
        self::assertSame('isds_dispatch_active', $code('isds', $first), 'Neúspěšná zpráva jde poslat znovu, druhá zpráva téhož řádku se ale právě odesílá.');
        self::assertSame('isds_dispatch_active', $code('epo'));
    }

    /** Zpráva zabraná branou zastaví EPO i jinou zprávu, vlastní kontrola brány projde. */
    public function testMessageClaimedByGatewayBlocksEveryoneButItself(): void
    {
        $id = $this->finalized('po', 'radne', 'A');
        $row = $this->submissions->find($id, $this->supplierId);
        $gate = new IncomeTaxSubmissionGate($this->db);
        $outbox = $this->queue($id, 'production');
        $this->gatewayAwaitingApproval($outbox);
        $gate->assertStillCurrent($this->supplierId, $row, 'isds', ownMessageId: $outbox);
        foreach (['isds', 'epo'] as $channel) {
            try {
                $gate->assertStillCurrent($this->supplierId, $row, $channel);
                self::fail('Čekající koncept musí odeslání zastavit.');
            } catch (TaxReturnException $e) {
                self::assertSame('isds_dispatch_active', $e->errorCode);
            }
        }
    }

    /** Odmítnutí zprávy se do stavu archivu nepropisuje, její číslo proto samo podání nedokládá. */
    public function testNumberOfRejectedDataMessageIsNotEvidence(): void
    {
        $first = $this->finalized('po', 'radne', 'A');
        $second = $this->archive('po', (string) $this->submissions->find($first, $this->supplierId)['xml_content']);
        $outbox = $this->queue($first, 'production');
        $row = $this->container->get(SubmissionOutboxService::class)
            ->markSentManually($this->supplierId, $outbox, $this->userId, '123456789', new \DateTimeImmutable('-1 hour'))['row'];
        $this->submissions->markSubmitted($first, $this->supplierId, '2025-03-01 10:00:00', 'ISDS 123456789', $this->userId);
        $this->assertRejected($second, 'already_submitted');
        (new SubmissionOutboxRepository($this->db))->recordAcceptance($this->supplierId, $outbox, 'rejected', 'agency_protocol_message', null, (int) $row['row_version']);
        $this->assertAllowed($second);
        $this->submissions->markSubmitted($first, $this->supplierId, '2025-03-02 10:00:00', 'EPO-1', $this->userId);
        $this->assertRejected($second, 'already_submitted');
    }

    /** Ručně doložené podání uzavírá i nejistý pokus, který by jinak nešel vyřešit a blokoval nové opravné. */
    public function testUncertainAttemptOfFiledCorrectiveDoesNotBlockTheNextOne(): void
    {
        $filed = $this->finalized('po', 'opravne', 'A');
        $this->db->pdo()->prepare("INSERT INTO tax_submission_attempts (supplier_id, tax_submission_id, idempotency_key, request_sha256, channel, status, epo_environment)
            SELECT supplier_id, id, 'f15-known', xml_sha256, 'epo_direct', 'uncertain', 'production' FROM tax_submissions WHERE id = ?")->execute([$filed]);
        $this->returns->reopen($this->supplierId, self::YEAR, 'po', $this->version('po', 'opravne'), 'opravne');
        $next = $this->finalized('po', 'opravne', 'B');
        $this->assertRejected($next, 'submission_outcome_unresolved');
        $this->submissions->markSubmitted($filed, $this->supplierId, '2025-03-01 10:00:00', 'TEST-1', $this->userId);
        $this->assertAllowed($next);
    }

    /** Podání z otevřeného odkazu dokončuje uživatel na portálu, aplikace neví, že něco odešlo. */
    public function testOpenAssistedLinkOfAnotherRowDoesNotBlock(): void
    {
        $first = $this->finalized('po', 'radne', 'A');
        $second = $this->archive('po', (string) $this->submissions->find($first, $this->supplierId)['xml_content']);
        $this->db->pdo()->prepare("INSERT INTO tax_submission_attempts (supplier_id, tax_submission_id, idempotency_key, request_sha256, channel, status, epo_environment, handoff_expires_at)
            SELECT supplier_id, id, 'f15-link', xml_sha256, 'epo_assisted', 'awaiting_confirmation', 'production', NOW() + INTERVAL 1 HOUR FROM tax_submissions WHERE id = ?")->execute([$first]);
        $this->assertAllowed($second);
    }

    /** Řádek označený migrací 1110 se znovu neodešle, nové stažení téhož XML ano. */
    public function testRowMarkedFiledWithoutProofCanBeSentFromANewDownload(): void
    {
        $marked = $this->finalized('po', 'radne', 'A');
        $this->db->pdo()->prepare("UPDATE tax_submissions SET status = 'submitted', submitted_at = NOW() WHERE id = ?")->execute([$marked]);
        try {
            $this->container->get(\MyInvoice\Service\Epo\Isds\TaxSubmissionIsdsService::class)->enqueue($this->supplierId, $marked, $this->userId);
            self::fail('Řádek označený jako podaný se do fronty nezařadí.');
        } catch (SubmissionChannelException $e) {
            self::assertSame('already_submitted', $e->errorCode);
            self::assertStringContainsString('podejte XML na daňovém portálu', $e->getMessage());
        }
        $this->assertAllowed($this->archive('po', (string) $this->submissions->find($marked, $this->supplierId)['xml_content']));
    }

    public function testConfirmedEpoAttemptIsEvidenceWithoutArchiveStatus(): void
    {
        $first = $this->finalized('po', 'radne', 'A');
        $second = $this->archive('po', (string) $this->submissions->find($first, $this->supplierId)['xml_content']);
        $this->db->pdo()->prepare(self::evidence()['potvrzený pokus EPO'][0])->execute([$first]);
        self::assertNotSame('submitted', $this->submissions->find($first, $this->supplierId)['status']);
        $this->assertRejected($second, 'already_submitted');
    }

    public function testOlderPersonalFormIsGatedToo(): void
    {
        $id = $this->finalized('fo', 'radne', 'A');
        $this->db->pdo()->prepare("UPDATE tax_submissions SET form_code = 'dpfdp5' WHERE id = ?")->execute([$id]);
        $this->assertAllowed($id);
        $this->returns->reopen($this->supplierId, self::YEAR, 'fo', $this->version('fo', 'radne'), 'radne');
        $this->assertRejected($id, 'income_tax_filing_not_current');
    }

    /** Převod nepřenesl snímek podaného č. 1 a nové stažení přepsalo jeho vazbu: pořadí v XML není, přesto je jisté. */
    public function testFirstAdditionalReturnCannotBeRefiledEvenWithoutProofOfOrder(): void
    {
        $orphan = $this->archive('po', $this->xml('po', 'dodatecne', 'A'));
        $this->submissions->markSubmitted($orphan, $this->supplierId, '2025-08-01 10:00:00', 'TEST-1', $this->userId);
        $this->assertRejected($this->finalized('po', 'dodatecne', 'B', 1), 'income_tax_filing_variant_filed');
        $this->assertAllowed($this->finalized('po', 'dodatecne', 'C', 2));
    }

    public function testFilingOfAnotherCompanyIsIgnored(): void
    {
        $id = $this->finalized('po', 'radne', 'A');
        $row = $this->submissions->find($id, $this->supplierId);
        $other = $this->createIsolatedSupplier($this->db->pdo(), $this->supplierId);
        $foreign = $this->submissions->archive($other, 'dppdp9', self::YEAR, null, null, (string) $row['xml_content'], [], 'passed', [], $this->userId);
        $this->submissions->markSubmitted($foreign, $other, '2025-03-01 10:00:00', 'TEST-1', $this->userId);
        $this->assertAllowed($id);
    }

    public static function refiled(): array
    {
        return ['řádné' => ['radne', false], 'opravné' => ['opravne', true], 'dodatečné' => ['dodatecne', false]];
    }

    #[DataProvider('refiled')]
    public function testRefinalizedVariantAfterFiling(string $variant, bool $allowed): void
    {
        $filed = $this->finalized('po', $variant, 'A');
        $this->submissions->markSubmitted($filed, $this->supplierId, '2025-03-01 10:00:00', 'TEST-1', $this->userId);
        $this->returns->reopen($this->supplierId, self::YEAR, 'po', $this->version('po', $variant), $variant);
        $new = $this->finalized('po', $variant, 'B');
        $allowed ? $this->assertAllowed($new) : $this->assertRejected($new, 'income_tax_filing_variant_filed');
    }

    public function testAdditionalReturnsFollowTheirOrder(): void
    {
        $first = $this->finalized('po', 'dodatecne', 'A', 1);
        $second = $this->finalized('po', 'dodatecne', 'B', 2);
        $this->submissions->markSubmitted($first, $this->supplierId, '2025-08-01 10:00:00', 'TEST-1', $this->userId);
        $this->assertAllowed($second);
        $third = $this->finalized('po', 'dodatecne', 'C', 3);
        $this->submissions->markSubmitted($third, $this->supplierId, '2025-09-01 10:00:00', 'TEST-3', $this->userId);
        $this->assertRejected($second, 'income_tax_filing_superseded');
    }

    /** Pořadí zapsané u XML v archivu platí i bez snímku a bez vazby na přiznání. */
    public function testOrderStoredWithTheXmlIsRespected(): void
    {
        $orphan = $this->archive('po', $this->xml('po', 'dodatecne', 'A'));
        $this->submissions->markSubmitted($orphan, $this->supplierId, '2025-08-01 10:00:00', 'TEST-1', $this->userId);
        $second = $this->finalized('po', 'dodatecne', 'B', 2);
        $third = $this->finalized('po', 'dodatecne', 'C', 3);
        $this->assertAllowed($second);
        $this->db->pdo()->prepare("UPDATE tax_submissions SET summary_json = '{\"variant\":\"dodatecne\",\"variant_seq\":2}' WHERE id = ?")->execute([$orphan]);
        $this->assertRejected($second, 'income_tax_filing_variant_filed');
        $this->assertAllowed($third);
    }

    /** Převod MyÚčto → MyÚčto snímek nepřenese, poslední stažené XML ano. */
    public function testFinalWithoutSnapshotNeedsItsLastDownloadedXml(): void
    {
        $id = $this->finalized('po', 'radne', 'A');
        $drop = $this->db->pdo()->prepare('UPDATE income_tax_returns SET final_snapshot_id = NULL, last_submission_id = ? WHERE supplier_id = ?');
        $drop->execute([$id, $this->supplierId]);
        $this->assertAllowed($id);
        $this->assertRejected($this->archive('po', $this->xml('po', 'radne', 'B')), 'income_tax_filing_not_current');

        $wrongVariant = $this->archive('po', $this->xml('po', 'opravne', 'A'));
        $drop->execute([$wrongVariant, $this->supplierId]);
        $this->assertRejected($wrongVariant, 'income_tax_filing_not_current');
        $drop->execute([null, $this->supplierId]);
        $this->assertRejected($id, 'income_tax_filing_not_current');
    }

    public function testManualDispatchIsRecordedEvenWhenReturnWasReopened(): void
    {
        $id = $this->finalized('po', 'radne', 'A');
        $outboxId = $this->queue($id, 'test');
        $this->returns->reopen($this->supplierId, self::YEAR, 'po', $this->version('po', 'radne'), 'radne');

        $service = $this->container->get(SubmissionOutboxService::class);
        self::assertSame(
            (string) $this->submissions->find($id, $this->supplierId)['xml_content'],
            $service->artifactFor($this->supplierId, $outboxId)['bytes'],
        );
        $row = $service->markSentManually($this->supplierId, $outboxId, $this->userId, '987654321', new \DateTimeImmutable('-1 hour'))['row'];
        self::assertSame('sent', $row['dispatch_state']);
        self::assertSame('987654321', (string) $row['external_message_id']);
    }

    /** Stav po vložení konceptu: brána zprávu zabrala a relace čeká na schválení. */
    private function gatewayAwaitingApproval(int $outbox, bool $claim = true): void
    {
        if ($claim) {
            self::assertNotNull((new SubmissionOutboxRepository($this->db))->claimForGatewaySending($this->supplierId, $outbox, $this->userId));
        }
        $this->db->pdo()->prepare("INSERT INTO isds_gateway_sessions (supplier_id, environment, outbox_id, user_id, app_token, state, concept_id, concept_pushed_at, payload_sha256, correlation_reference, expires_at, started_at)
            SELECT supplier_id, environment, id, created_by, '1234567890123', 'awaiting_approval', 'K-1', UTC_TIMESTAMP(), artifact_sha256, correlation_reference, UTC_TIMESTAMP() + INTERVAL 1 HOUR, UTC_TIMESTAMP()
              FROM submission_outbox WHERE id = ?")->execute([$outbox]);
    }

    private function epoAttempt(int $submissionId, string $status): void
    {
        $this->db->pdo()->prepare("INSERT INTO tax_submission_attempts (supplier_id, tax_submission_id, idempotency_key, request_sha256, channel, status, epo_environment)
            SELECT supplier_id, id, CONCAT('f15-attempt-', id), xml_sha256, 'epo_direct', ?, 'production' FROM tax_submissions WHERE id = ?")->execute([$status, $submissionId]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['po'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['fo'])]
    public function testOnlyANewCorrectionCanReinstateAnEarlierVersion(string $type): void
    {
        foreach (['A', 'B'] as $i => $mark) {
            $id = $this->finalized($type, 'opravne', $mark);
            $this->assertAllowed($id);
            $ids[] = $id;
            $this->submissions->markSubmitted($id, $this->supplierId, "2025-03-01 10:0$i:00", "TEST-$i", $this->userId);
            self::assertNotNull($this->returns->reopen($this->supplierId, self::YEAR, $type, $this->version($type, 'opravne'), 'opravne'));
        }
        $new = $this->finalized($type, 'opravne', 'A');
        $this->assertAllowed($new);
        $this->assertRejected($ids[0], 'already_submitted');
        $this->submissions->markSubmitted($new, $this->supplierId, '2025-03-01 10:02:00', 'TEST-2', $this->userId);
        $this->assertRejected($this->archive($type, $this->xml($type, 'opravne', 'A1')), 'already_submitted');
    }

    private function finalized(string $type, string $variant, string $mark, int $seq = 1): int
    {
        $xml = $this->xml($type, $variant, $mark . $seq);
        $row = $this->returns->find($this->supplierId, self::YEAR, $type, $variant, $seq)
            ?? $this->returns->create($this->supplierId, self::YEAR, $type, [], $this->userId, $variant, $seq);
        $snapshot = $this->returns->createSnapshot((int) $row['id'], $this->supplierId, [], [], $xml, 'passed', [], $this->userId);
        self::assertNotNull($this->returns->finalize($this->supplierId, self::YEAR, $type, [], (int) $row['row_version'], $variant, $seq, $snapshot, $this->userId));
        return $this->archive($type, $xml);
    }

    private function version(string $type, string $variant): int
    {
        return (int) $this->returns->find($this->supplierId, self::YEAR, $type, $variant)['row_version'];
    }

    /** `form_variant` zůstává výchozí B jako u starších řádků, rozhodnout musí XML a snímek. */
    private function archive(string $type, string $xml): int
    {
        return $this->submissions->archive($this->supplierId, $type === 'po' ? 'dppdp9' : 'dpfdp7', self::YEAR, null, null, $xml, [], 'passed', [], $this->userId);
    }

    private function xml(string $type, string $variant, string $mark): string
    {
        $forma = ['radne' => 'B', 'opravne' => 'O', 'dodatecne' => 'D'][$variant];
        return $type === 'po'
            ? '<Pisemnost><DPPDP9><VetaD dapdpp_forma="' . $forma . '" typ_dapdpp="A" zdobd_od="01.01.2024" zdobd_do="31.12.2024" uv_vyhl="500"/><VetaP naz_obce="' . $mark . '"/></DPPDP9></Pisemnost>'
            : '<Pisemnost><DPFDP7><VetaD dap_typ="' . $forma . '" rok="2024"/><VetaP naz_obce="' . $mark . '"/></DPFDP7></Pisemnost>';
    }

    private function queue(int $submissionId, string $environment, string $suffix = ''): int
    {
        $xml = (string) $this->submissions->find($submissionId, $this->supplierId)['xml_content'];
        return (int) (new SubmissionOutboxRepository($this->db))->enqueue([
            'supplier_id' => $this->supplierId, 'environment' => $environment, 'channel' => 'isds',
            'agenda_code' => 'DPPDP9', 'recipient_id' => null, 'recipient_box_id' => 'abcdefg',
            'subject' => 'Syntetické DPPO', 'artifact_kind' => 'tax_submission', 'artifact_id' => $submissionId,
            'artifact_filename' => 'synthetic-dppo.xml', 'artifact_sha256' => hash('sha256', $xml),
            'correlation_reference' => 'TEST-F15-' . $submissionId . $suffix, 'created_by' => $this->userId,
        ], 'f15-gate-' . $submissionId . $suffix)['row']['id'];
    }

    private function assertAllowed(int $id): void
    {
        $row = $this->submissions->find($id, $this->supplierId);
        $gate = new IncomeTaxSubmissionGate($this->db);
        $gate->assertReady($this->supplierId, $row);
        $gate->assertStillCurrent($this->supplierId, $row, 'isds');
        self::assertSame($row['xml_content'], $this->container->get(DefaultSubmissionArtifactResolver::class)
            ->resolve($this->supplierId, 'tax_submission', $id)['bytes']);
    }

    private function assertRejected(int $id, string $code): void
    {
        $row = $this->submissions->find($id, $this->supplierId);
        $gate = new IncomeTaxSubmissionGate($this->db);
        $resolver = $this->container->get(DefaultSubmissionArtifactResolver::class);
        foreach ([
            fn () => $gate->assertReady($this->supplierId, $row),
            fn () => $gate->assertStillCurrent($this->supplierId, $row, 'isds'),
            fn () => $gate->assertStillCurrent($this->supplierId, $row, 'epo'),
            fn () => $resolver->resolve($this->supplierId, 'tax_submission', $id),
            fn () => $resolver->assertStillDispatchable($this->supplierId, 'tax_submission', $id),
        ] as $i => $check) {
            try {
                $check();
                self::fail("Kontrola $i zastaralé XML propustila.");
            } catch (TaxReturnException|SubmissionChannelException $e) {
                self::assertSame($code, $e->errorCode);
                self::assertSame(409, $e->httpStatus);
            }
        }
    }
}
