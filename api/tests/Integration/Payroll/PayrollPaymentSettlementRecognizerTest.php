<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use DomainException;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollDeadlineOverviewRepository;
use MyInvoice\Repository\Payroll\PayrollPaymentSettlementSignalRepository;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentBatchDiscardService;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentBatchSettledException;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentEvidenceReference;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentReconciliationCommand;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentReconciliationService;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentSettlementDeclarationService;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentSettlementRecognizer;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Rozpoznání zaplaceného odvodu v bankovních pohybech (migrace 1750).
 *
 * Hlídá tři věci, na kterých celý mechanismus stojí:
 *   1. z AVÍZA smí vzniknout jen provizorní signál — nikdy platba,
 *   2. z VÝPISU vzniká skutečná úhrada a signál se uzavře,
 *   3. při nejednoznačnosti se neděje nic.
 */
#[Group('integration')]
final class PayrollPaymentSettlementRecognizerTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const PERIOD_START = '2026-01-01';
    private const DUE_ON = '2026-02-21';
    private const AMOUNT_MINOR = 302_400;
    private const VARIABLE_SYMBOL = '9900112233';

    private ContainerInterface $container;
    private Connection $connection;
    private PDO $pdo;
    private PayrollPaymentSettlementRecognizer $recognizer;
    private PayrollPaymentSettlementSignalRepository $signals;
    private PayrollPaymentReconciliationService $reconciliation;
    private PayrollDeadlineOverviewRepository $deadlines;
    private int $supplierId;
    private int $liabilityId;
    private int $allocationId;
    private int $statementId;
    private int $actorId;

    protected function setUp(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $connection = $container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $recognizer = $container->get(PayrollPaymentSettlementRecognizer::class);
        self::assertInstanceOf(PayrollPaymentSettlementRecognizer::class, $recognizer);
        $signals = $container->get(PayrollPaymentSettlementSignalRepository::class);
        self::assertInstanceOf(PayrollPaymentSettlementSignalRepository::class, $signals);
        $reconciliation = $container->get(PayrollPaymentReconciliationService::class);
        self::assertInstanceOf(PayrollPaymentReconciliationService::class, $reconciliation);
        $deadlines = $container->get(PayrollDeadlineOverviewRepository::class);
        self::assertInstanceOf(PayrollDeadlineOverviewRepository::class, $deadlines);

        $this->container = $container;
        $this->connection = $connection;
        $this->pdo = $connection->pdo();
        $this->recognizer = $recognizer;
        $this->signals = $signals;
        $this->reconciliation = $reconciliation;
        $this->deadlines = $deadlines;
        $this->pdo->beginTransaction();

        $sourceSupplierId = (int) $this->pdo
            ->query('SELECT MIN(id) FROM supplier')
            ->fetchColumn();
        self::assertGreaterThan(0, $sourceSupplierId);
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $sourceSupplierId);
        $this->actorId = $this->createActor();

        $revisionId = $this->createApprovedRevision();
        $accountId = $this->createInstitutionAccount();
        $this->liabilityId = $this->insertLevyLiability($revisionId, $accountId);
        $this->allocationId = $this->insertAllocation($this->liabilityId);
        $this->statementId = $this->insertBankStatement();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    /**
     * Avízo je provizorní: závazek se jím NEUZAVÍRÁ, jen zhasne termín. Bez
     * téhle hranice by v knihách seděl uzavřený odvod, jehož platbu nikdo
     * nezaúčtoval — avízo se totiž nikdy neúčtuje.
     */
    public function testEmailNoticeCreatesSignalWithoutSettlingTheLiability(): void
    {
        $this->insertBankTransaction('2026-02-10', '-3024.00', 'notice', 'email_notice');

        self::assertSame(
            ['matched' => 0, 'signalled' => 1, 'ambiguous' => 0],
            $this->recognizer->recognizeForSupplier($this->supplierId),
        );
        self::assertSame(0, $this->matchCount(), 'Avízo nesmí založit platbu.');

        $signal = $this->signals->openForLiabilities(
            $this->supplierId,
            [$this->liabilityId],
        )[$this->liabilityId] ?? null;
        self::assertIsArray($signal);
        self::assertSame('bank_notice', $signal['origin']);
        self::assertSame(self::AMOUNT_MINOR, $signal['amount_minor']);

        self::assertSame(
            [],
            $this->openLevyDeadlines(),
            'Zaplacený odvod nemá po avízu strašit v hlídači termínů.',
        );
    }

    /** Převzaté avízo není znovu použitelný signál ani po odstranění původního výpisu. */
    public function testSupersededUnmatchedNoticeCannotHideAnUnpaidLevyDeadline(): void
    {
        $transactionId = $this->insertBankTransaction('2026-02-10', '-3024.00', 'retired-notice', 'email_notice');
        $this->pdo->prepare("UPDATE bank_transactions SET ignore_origin = 'superseded' WHERE id = ?")
            ->execute([$transactionId]);

        self::assertSame(
            ['matched' => 0, 'signalled' => 0, 'ambiguous' => 0],
            $this->recognizer->recognizeForSupplier($this->supplierId),
        );
        self::assertSame(0, $this->signalCount());
        self::assertCount(1, $this->openLevyDeadlines(), 'Nahrazené avízo nesmí zhasnout nezaplacený odvod 3 024 Kč.');
    }

    /** Opakovaný běh nesmí založit druhý signál na tentýž pohyb. */
    public function testRecognitionIsIdempotent(): void
    {
        $this->insertBankTransaction('2026-02-10', '-3024.00', 'notice', 'email_notice');
        $this->recognizer->recognizeForSupplier($this->supplierId);

        self::assertSame(
            ['matched' => 0, 'signalled' => 0, 'ambiguous' => 0],
            $this->recognizer->recognizeForSupplier($this->supplierId),
        );
        self::assertSame(1, $this->signalCount());
    }

    public function testAutomaticMatchClearsBothHealthInsuranceAccounts(): void
    {
        $this->pdo->prepare(
            'INSERT INTO supplier_accounting_modes (supplier_id, effective_from, accounting_mode)
             VALUES (?, "2000-01-01", "double_entry") ON DUPLICATE KEY UPDATE accounting_mode = "double_entry"',
        )->execute([$this->supplierId]);
        $this->pdo->prepare(
            'INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
             VALUES (?, 2026, "2026-01-01", "2026-12-31", "open")',
        )->execute([$this->supplierId]);
        foreach (['221' => 'asset', '336.211' => 'liability', '336.212' => 'liability'] as $account => $type) {
            $this->pdo->prepare(
                'INSERT IGNORE INTO chart_of_accounts (supplier_id, account_code, name, account_type, is_active)
                 VALUES (?, ?, ?, ?, 1)',
            )->execute([$this->supplierId, $account, $account, $type]);
        }
        $this->pdo->prepare(
            'INSERT INTO payroll_posting_batches
                (supplier_id, run_id, revision_id, entry_date, status, target_hash, delta_hash)
             SELECT supplier_id, run_id, id, "2026-01-31", "prepared", REPEAT("a", 64), REPEAT("b", 64)
               FROM payroll_run_revisions WHERE supplier_id = ?',
        )->execute([$this->supplierId]);
        $batch = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO payroll_posting_allocations (supplier_id, batch_id, allocation_key, account_code, signed_minor, description)
             VALUES (?, ?, "employee:1:health-insurance:liability", "336.211", -100800, "Zdravotní pojištění"),
                    (?, ?, "employer-insurance:health:credit", "336.212", -201600, "Zdravotní pojištění")',
        )->execute([$this->supplierId, $batch, $this->supplierId, $batch]);
        $this->pdo->prepare(
            'UPDATE payroll_posting_batches SET status = "no_change", posted_at = NOW() WHERE supplier_id = ? AND id = ?',
        )->execute([$this->supplierId, $batch]);

        $this->insertBankTransaction('2026-02-10', '-3024.00', 'split', 'statement');
        self::assertSame(1, $this->recognizer->recognizeForSupplier($this->supplierId)['matched']);
        $statement = $this->pdo->prepare(
            'SELECT journal_entry_id FROM payroll_payment_match_postings WHERE supplier_id = ? AND posting_status = "posted"',
        );
        $statement->execute([$this->supplierId]);
        $entry = (int) $statement->fetchColumn();
        self::assertGreaterThan(0, $entry);
        $repository = new \MyInvoice\Repository\Payroll\PayrollPaymentPostingRepository($this->connection);
        self::assertSame([221 => -302_400, '336.211' => 100_800, '336.212' => 201_600], $repository->postedEntryBalances($this->supplierId, $entry));
        self::assertSame(0, $this->recognizer->recognizeForSupplier($this->supplierId)['matched']);
    }

    /** Z výpisu vzniká skutečná úhrada a provizorní signál se uzavře. */
    public function testStatementCreatesRealPaymentAndResolvesTheSignal(): void
    {
        $this->insertBankTransaction('2026-02-10', '-3024.00', 'notice', 'email_notice');
        $this->recognizer->recognizeForSupplier($this->supplierId);
        self::assertSame(1, $this->signalCount());

        $this->insertBankTransaction('2026-02-10', '-3024.00', 'statement', 'statement');
        self::assertSame(
            ['matched' => 1, 'signalled' => 0, 'ambiguous' => 0],
            $this->recognizer->recognizeForSupplier($this->supplierId),
        );

        self::assertSame(1, $this->matchCount());
        self::assertSame(
            [],
            $this->signals->openForLiabilities($this->supplierId, [$this->liabilityId]),
            'Skutečná úhrada musí provizorní signál uzavřít.',
        );
    }

    /**
     * Dvě stejně vzdálené platby = remíza. Automat couvne, ať platbu nepřiřadí
     * k jinému měsíci, než do kterého patří.
     */
    public function testTiedCandidatesAreLeftToTheAccountant(): void
    {
        $this->insertBankTransaction('2026-02-19', '-3024.00', 'first', 'statement');
        $this->insertBankTransaction('2026-02-23', '-3024.00', 'second', 'statement');

        self::assertSame(
            ['matched' => 0, 'signalled' => 0, 'ambiguous' => 1],
            $this->recognizer->recognizeForSupplier($this->supplierId),
        );
        self::assertSame(0, $this->matchCount());
        self::assertSame(0, $this->signalCount());
    }

    /** Pohyb s jiným variabilním symbolem není úhrada tohohle odvodu. */
    public function testForeignVariableSymbolIsIgnored(): void
    {
        $this->insertBankTransaction(
            '2026-02-10',
            '-3024.00',
            'foreign',
            'statement',
            '9999999999',
        );

        self::assertSame(
            ['matched' => 0, 'signalled' => 0, 'ambiguous' => 0],
            $this->recognizer->recognizeForSupplier($this->supplierId),
        );
        self::assertSame(0, $this->signalCount());
    }

    /**
     * Sociální pojištění odchází s variabilním symbolem mzdové účtárny, ne s tím
     * u účtu ČSSZ. Na účtu smí chybět nebo být jiný a platba se přesto pozná.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([null])]
    #[\PHPUnit\Framework\Attributes\TestWith(['1234567890'])]
    public function testSocialInsuranceIsMatchedByThePayrollOfficeSymbol(?string $accountSymbol): void
    {
        $this->pdo->prepare(
            'UPDATE payroll_institution_accounts SET variable_symbol = ? WHERE supplier_id = ?',
        )->execute([$accountSymbol, $this->supplierId]);
        $snapshot = json_encode([
            'schema_reference' => 'payroll-payment-social-insurance-source.v1',
            'variable_symbol' => self::VARIABLE_SYMBOL,
        ], JSON_THROW_ON_ERROR);
        $this->pdo->prepare(
            'INSERT INTO payroll_payment_liabilities
                (supplier_id, revision_id, liability_reference,
                 liability_kind, direction, recipient_reference, due_on,
                 currency_code, amount_minor, source_snapshot_json,
                 source_snapshot_hash, idempotency_key_hash)
             SELECT supplier_id, revision_id, "social-insurance.synthetic",
                    "social_insurance", "outgoing",
                    CONCAT("institution:social_security:110:account:", ?),
                    due_on, "CZK", 1425000, ?, ?, ?
               FROM payroll_payment_liabilities WHERE id = ?',
        )->execute([
            $this->institutionAccountId(),
            $snapshot,
            hash('sha256', $snapshot),
            hash('sha256', "settlement-social-{$this->supplierId}", true),
            $this->liabilityId,
        ]);
        $this->insertBankTransaction('2026-02-10', '-14250.00', 'social', 'email_notice');

        self::assertSame(
            ['matched' => 0, 'signalled' => 1, 'ambiguous' => 0],
            $this->recognizer->recognizeForSupplier($this->supplierId),
        );
    }

    /** Ruční párování na avízo musí platební kniha odmítnout. */
    public function testManualMatchingRejectsEmailNoticeEvidence(): void
    {
        $transactionId = $this->insertBankTransaction(
            '2026-02-10',
            '-3024.00',
            'manual-notice',
            'email_notice',
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('avízo');
        $this->reconciliation->match(
            new PayrollPaymentReconciliationCommand(
                $this->supplierId,
                $this->allocationId,
                self::AMOUNT_MINOR,
                PayrollPaymentEvidenceReference::bank(
                    $this->statementId,
                    $transactionId,
                ),
                'test-notice-evidence',
                null,
            ),
        );
    }

    /** „Zaplatil jsem" zhasne termín, ale závazek v saldu nechá otevřený. */
    public function testManualDeclarationSilencesDeadlineWithoutSettling(): void
    {
        $declarations = new PayrollPaymentSettlementDeclarationService($this->signals);
        $result = $declarations->declare(
            $this->supplierId,
            $this->liabilityId,
            '2026-02-18',
            'Zaplaceno z internetového bankovnictví.',
            null,
        );

        self::assertTrue($result['created']);
        self::assertSame(self::AMOUNT_MINOR, $result['amount_minor']);
        self::assertSame(0, $this->matchCount(), 'Prohlášení není platba.');
        self::assertSame([], $this->openLevyDeadlines());

        self::assertTrue($declarations->revoke($this->supplierId, $this->liabilityId));
        self::assertCount(
            1,
            $this->openLevyDeadlines(),
            'Po zrušení označení se termín musí vrátit.',
        );
    }

    public function testDeclarationRefusesFutureDate(): void
    {
        $declarations = new PayrollPaymentSettlementDeclarationService($this->signals);

        $this->expectException(\InvalidArgumentException::class);
        $declarations->declare(
            $this->supplierId,
            $this->liabilityId,
            (new \DateTimeImmutable('+1 day'))->format('Y-m-d'),
            null,
            null,
        );
    }

    /**
     * Platba zadaná DŘÍV než ke splatnosti se musí doložit ke svému měsíci.
     *
     * Účetní zaplatí lednový odvod hned po uzávěrce (26. 1.), ne až 21. 2.
     * Vedle visí ještě nezaplacený prosincový odvod se stejnou částkou i VS.
     * Kdyby se vzdálenost měřila ke splatnosti a okno začínalo až měsíc po
     * období, platba by spadla k prosinci. Datum příkazu v živé dávce ji
     * přiřadí správně - a zahozená dávka (s původním datem) se nepočítá.
     */
    public function testEarlyPaymentIsSettledAgainstItsOwnMonth(): void
    {
        $this->activatePayroll();
        $discard = $this->discardService()->discard(
            $this->supplierId,
            $this->batchIdForAllocation($this->allocationId),
            false,
            $this->actorId,
        );
        self::assertTrue($discard['discarded']);
        $earlyAllocationId = $this->insertAllocation(
            $this->liabilityId,
            '2026-01-26',
            'early',
        );
        $decemberRevisionId = $this->insertRevision('2025-12-01', 'december');
        $this->insertLevyLiabilityFor(
            $decemberRevisionId,
            $this->institutionAccountId(),
            '2026-01-20',
            'december',
        );
        $this->insertBankTransaction('2026-01-26', '-3024.00', 'early', 'statement');

        $result = $this->recognizer->recognizeForSupplier($this->supplierId);

        self::assertSame(1, $result['matched']);
        self::assertSame(0, $result['signalled'], 'Platba nesmí spadnout k prosinci.');
        $statement = $this->pdo->prepare(
            'SELECT allocation_id, liability_id FROM payroll_payment_matches
              WHERE supplier_id = ?',
        );
        $statement->execute([$this->supplierId]);
        $match = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($match);
        self::assertSame($earlyAllocationId, (int) $match['allocation_id']);
        self::assertSame($this->liabilityId, (int) $match['liability_id']);
    }

    /** Dávku s doloženou úhradou zahodit nejde - ani službou, ani přímo v DB. */
    public function testSettledBatchCannotBeDiscarded(): void
    {
        $this->activatePayroll();
        $this->insertBankTransaction('2026-02-20', '-3024.00', 'settled', 'statement');
        self::assertSame(1, $this->recognizer->recognizeForSupplier($this->supplierId)['matched']);
        $batchId = $this->batchIdForAllocation($this->allocationId);

        try {
            $this->discardService()->discard($this->supplierId, $batchId, true, $this->actorId);
            self::fail('Zaplacenou dávku nesmí jít zahodit.');
        } catch (PayrollPaymentBatchSettledException) {
        }

        $this->pdo->exec('SAVEPOINT direct_discard');
        try {
            $this->pdo->prepare(
                'INSERT INTO payroll_payment_batch_discards
                    (supplier_id, batch_id, handover_state, bank_cancellation_confirmed)
                 VALUES (?, ?, "none", 0)',
            )->execute([$this->supplierId, $batchId]);
            self::fail('Trigger musí zahození zaplacené dávky odmítnout.');
        } catch (\PDOException $exception) {
            self::assertStringContainsString('recorded settlement', $exception->getMessage());
        } finally {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT direct_discard');
        }
    }

    /** K alokaci zahozené dávky už úhradu spárovat nejde. */
    public function testDiscardedBatchAllocationCannotBeMatched(): void
    {
        $this->activatePayroll();
        $this->discardService()->discard(
            $this->supplierId,
            $this->batchIdForAllocation($this->allocationId),
            false,
            $this->actorId,
        );
        $transactionId = $this->insertBankTransaction('2026-02-20', '-3024.00', 'late', 'statement');

        self::assertSame(
            0,
            $this->recognizer->recognizeForSupplier($this->supplierId)['matched'],
        );
        $this->expectException(DomainException::class);
        $this->reconciliation->match(
            new PayrollPaymentReconciliationCommand(
                $this->supplierId,
                $this->allocationId,
                self::AMOUNT_MINOR,
                PayrollPaymentEvidenceReference::bank($this->statementId, $transactionId),
                'test-discarded-allocation',
                null,
            ),
        );
    }

    private function discardService(): PayrollPaymentBatchDiscardService
    {
        $service = $this->container->get(PayrollPaymentBatchDiscardService::class);
        self::assertInstanceOf(PayrollPaymentBatchDiscardService::class, $service);

        return $service;
    }

    private function activatePayroll(): void
    {
        $this->pdo->prepare(
            'INSERT INTO payroll_module_state
                (supplier_id, status, start_period, activated_by, activated_at)
             VALUES (?, "active", "2025-01-01", NULL, NOW())',
        )->execute([$this->supplierId]);
    }

    private function batchIdForAllocation(int $allocationId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT item.batch_id
               FROM payroll_payment_allocations allocation
               JOIN payroll_payment_items item
                 ON item.supplier_id = allocation.supplier_id
                AND item.id = allocation.item_id
              WHERE allocation.supplier_id = ? AND allocation.id = ?',
        );
        $statement->execute([$this->supplierId, $allocationId]);

        return (int) $statement->fetchColumn();
    }

    private function institutionAccountId(): int
    {
        $statement = $this->pdo->prepare(
            'SELECT id FROM payroll_institution_accounts WHERE supplier_id = ?',
        );
        $statement->execute([$this->supplierId]);

        return (int) $statement->fetchColumn();
    }

    private function insertRevision(string $periodStart, string $key): int
    {
        $this->pdo->prepare(
            'INSERT INTO payroll_runs
                (supplier_id, period_start, payment_date, status,
                 current_revision_no)
             VALUES (?, ?, ?, "approved", 1)',
        )->execute([$this->supplierId, $periodStart, $periodStart]);
        $runId = (int) $this->pdo->lastInsertId();
        $snapshot = '{"schema":"synthetic-payroll-result.v1"}';
        $snapshotHash = hash('sha256', $snapshot);
        $this->pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, status, schema_version,
                 ruleset_manifest_hash, input_snapshot_json,
                 input_snapshot_hash, result_snapshot_json,
                 result_snapshot_hash, idempotency_key_hash, approved_at)
             VALUES (?, ?, 1, "approved", "synthetic-settlement.v1",
                     ?, ?, ?, ?, ?, ?, NOW())',
        )->execute([
            $this->supplierId,
            $runId,
            str_repeat('b', 64),
            $snapshot,
            $snapshotHash,
            $snapshot,
            $snapshotHash,
            hash('sha256', "synthetic-settlement-revision-{$this->supplierId}-{$key}", true),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertLevyLiabilityFor(
        int $revisionId,
        int $accountId,
        string $dueOn,
        string $key,
    ): int {
        $snapshot = '{"schema":"synthetic-liability.v1"}';
        $this->pdo->prepare(
            'INSERT INTO payroll_payment_liabilities
                (supplier_id, revision_id, liability_reference,
                 liability_kind, direction, recipient_reference, due_on,
                 currency_code, amount_minor, source_snapshot_json,
                 source_snapshot_hash, idempotency_key_hash)
             VALUES (?, ?, ?, "health_insurance",
                     "outgoing", ?, ?, "CZK", ?, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $revisionId,
            "health-insurance.synthetic-{$key}",
            'institution:health_insurer:111:account:' . $accountId,
            $dueOn,
            self::AMOUNT_MINOR,
            $snapshot,
            hash('sha256', $snapshot),
            hash('sha256', "settlement-liability-{$this->supplierId}-{$key}", true),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    private function openLevyDeadlines(): array
    {
        return $this->deadlines->levyDeadlines(
            $this->supplierId,
            '2026-01-01',
            '2026-12-31',
        );
    }

    private function matchCount(): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM payroll_payment_matches WHERE supplier_id = ?',
        );
        $statement->execute([$this->supplierId]);

        return (int) $statement->fetchColumn();
    }

    private function signalCount(): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM payroll_payment_settlement_signals
              WHERE supplier_id = ? AND resolved_at IS NULL',
        );
        $statement->execute([$this->supplierId]);

        return (int) $statement->fetchColumn();
    }

    private function createApprovedRevision(): int
    {
        $this->pdo->prepare(
            'INSERT INTO payroll_runs
                (supplier_id, period_start, payment_date, status,
                 current_revision_no)
             VALUES (?, ?, "2026-02-10", "approved", 1)',
        )->execute([$this->supplierId, self::PERIOD_START]);
        $runId = (int) $this->pdo->lastInsertId();

        $snapshot = '{"schema":"synthetic-payroll-result.v1"}';
        $snapshotHash = hash('sha256', $snapshot);
        $this->pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, status, schema_version,
                 ruleset_manifest_hash, input_snapshot_json,
                 input_snapshot_hash, result_snapshot_json,
                 result_snapshot_hash, idempotency_key_hash, approved_at)
             VALUES (?, ?, 1, "approved", "synthetic-settlement.v1",
                     ?, ?, ?, ?, ?, ?, NOW())',
        )->execute([
            $this->supplierId,
            $runId,
            str_repeat('b', 64),
            $snapshot,
            $snapshotHash,
            $snapshot,
            $snapshotHash,
            hash('sha256', "synthetic-settlement-revision-{$this->supplierId}", true),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createInstitutionAccount(): int
    {
        $this->pdo->prepare(
            'INSERT INTO payroll_institutions
                (supplier_id, institution_type, institution_code)
             VALUES (?, "health_insurer", "111")',
        )->execute([$this->supplierId]);
        $institutionId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            'INSERT INTO payroll_institution_accounts
                (supplier_id, institution_id, institution_name,
                 bank_account_ciphertext, bank_account_hash,
                 bank_account_masked, currency_code, variable_symbol,
                 valid_from, source_kind, source_reference, verified_on,
                 verified_by, created_by, updated_by, row_version)
             VALUES (?, ?, "Syntetická pojišťovna", "pending:v1", ?,
                     "••••0005", "CZK", ?, "2026-01-01",
                     "official_document", "synthetic:settlement",
                     "2026-01-01", ?, ?, ?, 1)',
        )->execute([
            $this->supplierId,
            $institutionId,
            random_bytes(32),
            self::VARIABLE_SYMBOL,
            $this->actorId,
            $this->actorId,
            $this->actorId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertLevyLiability(int $revisionId, int $accountId): int
    {
        $snapshot = '{"schema":"synthetic-liability.v1"}';
        $this->pdo->prepare(
            'INSERT INTO payroll_payment_liabilities
                (supplier_id, revision_id, liability_reference,
                 liability_kind, direction, recipient_reference, due_on,
                 currency_code, amount_minor, source_snapshot_json,
                 source_snapshot_hash, idempotency_key_hash)
             VALUES (?, ?, "health-insurance.synthetic", "health_insurance",
                     "outgoing", ?, ?, "CZK", ?, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $revisionId,
            'institution:health_insurer:111:account:' . $accountId,
            self::DUE_ON,
            self::AMOUNT_MINOR,
            $snapshot,
            hash('sha256', $snapshot),
            hash('sha256', "settlement-liability-{$this->supplierId}", true),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertAllocation(
        int $liabilityId,
        string $plannedPaymentDate = self::DUE_ON,
        string $key = '',
    ): int {
        $reference = "settlement-{$liabilityId}{$key}";
        $this->pdo->prepare(
            'INSERT INTO payroll_payment_batches
                (supplier_id, batch_reference, channel, export_format,
                 direction, planned_payment_date, currency_code,
                 payer_reference, declared_total_minor, declared_item_count,
                 snapshot_ciphertext, snapshot_hash, idempotency_key_hash)
             VALUES (?, ?, "bank", "manual", "outgoing", ?, "CZK",
                     "payer:synthetic", ?, 1, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            "batch-{$reference}",
            $plannedPaymentDate,
            self::AMOUNT_MINOR,
            'enc:v2:synthetic-batch',
            hash('sha256', "batch-{$reference}"),
            hash('sha256', "batch-{$reference}", true),
        ]);
        $batchId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            'INSERT INTO payroll_payment_items
                (supplier_id, batch_id, item_reference, recipient_reference,
                 amount_minor, instruction_ciphertext, instruction_hash,
                 idempotency_key_hash)
             VALUES (?, ?, ?, "recipient:synthetic", ?, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $batchId,
            "item-{$reference}",
            self::AMOUNT_MINOR,
            'enc:v2:synthetic-instruction',
            hash('sha256', "item-{$reference}"),
            hash('sha256', "item-{$reference}", true),
        ]);
        $itemId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            'INSERT INTO payroll_payment_allocations
                (supplier_id, item_id, liability_id, amount_minor,
                 idempotency_key_hash)
             VALUES (?, ?, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $itemId,
            $liabilityId,
            self::AMOUNT_MINOR,
            hash('sha256', "allocation-{$reference}", true),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createActor(): int
    {
        $this->pdo->prepare(
            'INSERT INTO users
                (email, password_hash, name, role, locale, is_active)
             VALUES (?, ?, "Syntetický mzdový uživatel",
                     "accountant", "cs", 1)',
        )->execute([
            'payroll-settlement-' . bin2hex(random_bytes(6)) . '@example.invalid',
            '$2y$10$uses.only.synthetic.placeholder.hash00000000000000000',
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertBankStatement(): int
    {
        $this->pdo->prepare(
            'INSERT INTO bank_statements
                (supplier_id, file_name, file_hash, account_number,
                 bank_code, currency, statement_date)
             VALUES (?, "synthetic-settlement.gpc", ?, "1000000005",
                     "0100", "CZK", "2026-02-28")',
        )->execute([
            $this->supplierId,
            hash('sha256', "synthetic-settlement-statement-{$this->supplierId}"),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertBankTransaction(
        string $postedAt,
        string $amount,
        string $reference,
        string $source,
        ?string $variableSymbol = null,
    ): int {
        $this->pdo->prepare(
            'INSERT INTO bank_transactions
                (statement_id, source, posted_at, amount, currency,
                 variable_symbol, description, import_fingerprint)
             VALUES (?, ?, ?, ?, "CZK", ?, ?, ?)',
        )->execute([
            $this->statementId,
            $source,
            $postedAt,
            $amount,
            $variableSymbol ?? self::VARIABLE_SYMBOL,
            "Syntetický odvod {$reference}",
            hash('sha256', "synthetic-settlement-{$this->supplierId}-{$reference}"),
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
