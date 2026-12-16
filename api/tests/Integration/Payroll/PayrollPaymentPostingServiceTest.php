<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Payroll\Payment\PayrollAccidentInsurancePosting;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentEvidenceReference;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentReconciliationCommand;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentReconciliationService;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentReversalCommand;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\PayrollPaymentEvidenceTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Ú-16 — spárování platby zakládá účetní protizápis.
 *
 * Testuje se přes {@see PayrollPaymentReconciliationService}, ne přímo nad
 * {@see \MyInvoice\Service\Payroll\Payment\PayrollPaymentPostingService}: zápis
 * musí vzniknout UVNITŘ transakce párování, takže na tom, že se ta dvě volání
 * potkají, záleží stejně jako na samotném zápisu.
 */
#[Group('integration')]
final class PayrollPaymentPostingServiceTest extends TestCase
{
    use IsolatedSupplierTrait;
    use PayrollPaymentEvidenceTrait;

    private Connection $connection;
    private PDO $pdo;
    private PayrollPaymentReconciliationService $service;
    private BankPostingService $bankPosting;
    private PostingService $journalPosting;
    private int $supplierId;
    private int $allocationId;
    private int $statementId;
    private int $liabilityId;
    private int $employeeId;
    private int $revisionId;

    protected function setUp(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $connection = $container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $service = $container->get(PayrollPaymentReconciliationService::class);
        self::assertInstanceOf(PayrollPaymentReconciliationService::class, $service);

        $this->connection = $connection;
        $this->pdo = $connection->pdo();
        $this->service = $service;
        $this->bankPosting = $container->get(BankPostingService::class);
        $this->journalPosting = $container->get(PostingService::class);
        $this->pdo->beginTransaction();

        $sourceSupplierId = (int) $this->pdo
            ->query('SELECT MIN(id) FROM supplier')
            ->fetchColumn();
        $this->supplierId = $this->createIsolatedSupplier(
            $this->pdo,
            $sourceSupplierId,
        );
        $this->makeDoubleEntry();
        $this->pdo->prepare(
            'INSERT INTO payroll_employees (supplier_id, full_name, taxpayer_type, is_active)
             VALUES (?, "Syntetická účetní osoba", "employee", 1)',
        )->execute([$this->supplierId]);
        $this->employeeId = (int) $this->pdo->lastInsertId();
        $this->revisionId = $this->createRevisionWithFrozenAccounts();
        $this->liabilityId = $this->insertLiability($this->revisionId, 'social_insurance');
        $this->allocationId = $this->insertAllocation($this->liabilityId, 100_000);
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
     * Nespárovaný bankovní pohyb, na který nesedlo žádné pravidlo, je jediná
     * díra, kterou mzdy doplňují — a musí ji doplnit správně: závazek MD proti
     * peněžnímu účtu D, na TÉŽE analytice, jakou nese zmrazená kontace revize.
     */
    public function testMatchedBankPaymentPostsLiabilityAgainstMoneyAccount(): void
    {
        $transactionId = $this->insertBankTransaction('-1000.00', 'odvod');
        $result = $this->service->match(
            new PayrollPaymentReconciliationCommand(
                $this->supplierId,
                $this->allocationId,
                100_000,
                PayrollPaymentEvidenceReference::bank(
                    $this->statementId,
                    $transactionId,
                ),
                'posting-match',
                null,
            ),
        );

        $posting = $this->posting($result->id);
        self::assertSame('posted', $posting['posting_status']);
        self::assertNotNull($posting['journal_entry_id']);

        $entry = $this->entry((int) $posting['journal_entry_id']);
        self::assertSame('payroll_payment', $entry['source_type']);
        self::assertSame($result->id, (int) $entry['source_id']);

        self::assertSame(
            ['336.100|debit' => '1000.00', '221|credit' => '1000.00'],
            $this->lines((int) $posting['journal_entry_id']),
        );
    }

    public function testNetWagePaymentClearsTheActualAnalyticAccountsAndReversesItsOwnSplit(): void
    {
        foreach ([['521', 'expense'], ['331.001', 'liability'], ['331.002', 'liability']] as [$code, $type]) {
            $this->pdo->prepare(
                'INSERT INTO chart_of_accounts
                    (supplier_id, account_code, name, account_type, is_active)
                 VALUES (?, ?, ?, ?, 1)',
            )->execute([$this->supplierId, $code, $code, $type]);
        }
        $this->pdo->prepare(
            'INSERT INTO payroll_posting_batches
                (supplier_id, run_id, revision_id, entry_date, status, target_hash, delta_hash)
             SELECT supplier_id, run_id, id, "2099-01-10", "prepared", REPEAT("a", 64), REPEAT("b", 64)
               FROM payroll_run_revisions WHERE supplier_id = ? AND id = ?',
        )->execute([$this->supplierId, $this->revisionId]);
        $batchId = (int) $this->pdo->lastInsertId();
        $allocation = $this->pdo->prepare(
            'INSERT INTO payroll_posting_allocations
                (supplier_id, batch_id, allocation_key, account_code, signed_minor, description)
             VALUES (?, ?, ?, ?, ?, "Mzdový předpis")',
        );
        foreach ([
            ['gross:employment:101:input:901:debit', '521', 70_000],
            ['gross:employment:101:input:901:credit', '331.001', -70_000],
            ['gross:employment:101:input:902:debit', '521', 30_000],
            ['gross:employment:101:input:902:credit', '331.002', -30_000],
        ] as $row) {
            $allocation->execute([$this->supplierId, $batchId, ...$row]);
        }
        $entryId = $this->journalPosting->postDocument($this->supplierId, 'payroll', $this->revisionId, [
            ['account_code' => '521', 'side' => 'debit', 'amount' => '1000.00'],
            ['account_code' => '331.001', 'side' => 'credit', 'amount' => '700.00'],
            ['account_code' => '331.002', 'side' => 'credit', 'amount' => '300.00'],
        ], ['entry_date' => '2099-01-10', 'posted' => true]);
        $this->pdo->prepare(
            'UPDATE payroll_posting_batches SET status = "posted", journal_entry_id = ?, posted_at = NOW()
              WHERE supplier_id = ? AND id = ?',
        )->execute([$entryId, $this->supplierId, $batchId]);

        $liabilityId = $this->insertLiability($this->revisionId, 'net_wage', '', $this->employeeId);
        $this->allocationId = $this->insertAllocation($liabilityId, 100_000);
        $transactionId = $this->insertBankTransaction('-401.01', 'částečná čistá mzda');
        $matched = $this->matchTransaction($transactionId, 40_101, 'wage-partial-match');
        $posting = $this->posting($matched);
        self::assertSame('posted', $posting['posting_status']);
        self::assertSame(
            ['221|credit' => '401.01', '331.001|debit' => '280.71', '331.002|debit' => '120.30'],
            $this->lines((int) $posting['journal_entry_id']),
        );

        $left = $this->matchTransaction(
            $this->insertBankTransaction('-598.99', 'doplatek čisté mzdy'),
            59_899,
            'wage-final-match',
        );
        self::assertSame(
            ['221|credit' => '598.99', '331.001|debit' => '419.29', '331.002|debit' => '179.70'],
            $this->lines((int) $this->posting($left)['journal_entry_id']),
        );

        $refundId = $this->insertBankTransaction('401.01', 'vratka čisté mzdy');
        $reversed = $this->service->reverse(new PayrollPaymentReversalCommand(
            $this->supplierId,
            $matched,
            40_101,
            PayrollPaymentEvidenceReference::bank($this->statementId, $refundId),
            'wage-partial-reverse',
            null,
        ));
        self::assertSame(
            ['221|debit' => '401.01', '331.001|credit' => '280.71', '331.002|credit' => '120.30'],
            $this->lines((int) $this->posting($reversed->id)['journal_entry_id']),
        );
    }

    /**
     * Zákonné pojištění odpovědnosti: úhrada se účtuje proti účtu předpisu,
     * který vznikl se závazkem. Závazek bez předpisu (starší, daňová evidence)
     * se dál neúčtuje — odúčtovat 379, na které nic není, by ji nechalo
     * debetní.
     */
    public function testAccidentInsurancePaymentClearsTheAccountOfItsPremiumPosting(): void
    {
        foreach ([['548', 'expense'], ['379', 'liability']] as [$code, $type]) {
            $this->pdo->prepare(
                'INSERT IGNORE INTO chart_of_accounts
                    (supplier_id, account_code, name, account_type, is_active)
                 VALUES (?, ?, ?, ?, 1)',
            )->execute([$this->supplierId, $code, "Účet {$code}", $type]);
        }
        $revisionId = (int) $this->pdo->query(
            "SELECT revision_id FROM payroll_payment_liabilities WHERE id = {$this->liabilityId}",
        )->fetchColumn();
        $withoutPremium = $this->insertLiability($revisionId, 'statutory_insurance');
        $unpostedMatch = $this->service->match(new PayrollPaymentReconciliationCommand(
            $this->supplierId,
            $this->insertAllocation($withoutPremium, 100_000),
            100_000,
            PayrollPaymentEvidenceReference::bank(
                $this->statementId,
                $this->insertBankTransaction('-1000.00', 'pojistne-bez-predpisu'),
            ),
            'accident-without-premium',
            null,
        ));
        self::assertSame('liability_posted_elsewhere', $this->posting($unpostedMatch->id)['posting_skipped_reason']);

        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();

        $withPremium = $this->insertLiability($revisionId, 'statutory_insurance', '-q1');
        $premium = $container->get(PayrollAccidentInsurancePosting::class)->post(
            $this->supplierId,
            $withPremium,
            'outgoing',
            100_000,
            '2099-03-01',
            null,
        );
        self::assertSame('posted', $premium['status'], (string) json_encode($premium));

        $posted = $this->service->match(new PayrollPaymentReconciliationCommand(
            $this->supplierId,
            $this->insertAllocation($withPremium, 100_000),
            100_000,
            PayrollPaymentEvidenceReference::bank(
                $this->statementId,
                $this->insertBankTransaction('-1000.00', 'pojistne-s-predpisem'),
            ),
            'accident-with-premium',
            null,
        ));
        $posting = $this->posting($posted->id);
        self::assertSame('posted', $posting['posting_status'], (string) json_encode($posting));
        self::assertSame(
            ['221|credit' => '1000.00', '379|debit' => '1000.00'],
            $this->lines((int) $posting['journal_entry_id']),
        );
    }

    /**
     * Storno platby je VLASTNÍ řádek platební knihy, takže dostane vlastní
     * zápis s obrácenými stranami. `PostingService::reverse()` se nepoužívá —
     * původní zápis zůstává v knihách nedotčený.
     */
    public function testReversalPostsTheOppositeEntry(): void
    {
        $transactionId = $this->insertBankTransaction('-1000.00', 'odvod');
        $matched = $this->service->match(
            new PayrollPaymentReconciliationCommand(
                $this->supplierId,
                $this->allocationId,
                100_000,
                PayrollPaymentEvidenceReference::bank(
                    $this->statementId,
                    $transactionId,
                ),
                'posting-match',
                null,
            ),
        );
        $refundId = $this->insertBankTransaction('1000.00', 'vratka');
        $reversed = $this->service->reverse(
            new PayrollPaymentReversalCommand(
                $this->supplierId,
                $matched->id,
                100_000,
                PayrollPaymentEvidenceReference::bank(
                    $this->statementId,
                    $refundId,
                ),
                'posting-reverse',
                null,
            ),
        );

        $posting = $this->posting($reversed->id);
        self::assertSame('posted', $posting['posting_status']);
        self::assertSame(
            ['336.100|credit' => '1000.00', '221|debit' => '1000.00'],
            $this->lines((int) $posting['journal_entry_id']),
        );
        // Původní zápis se nestornoval, jen k němu přibyl protipohyb.
        self::assertNull(
            $this->entry((int) $this->posting($matched->id)['journal_entry_id'])['reversed_by'],
        );
    }

    /**
     * Pohyb, který už zaúčtoval bankovní modul (typicky detektor odvodu na
     * předčíslí 0710), mzdy NEÚČTUJÍ podruhé — jen si vazbu poznamenají.
     */
    public function testMovementAlreadyPostedByBankIsNotPostedAgain(): void
    {
        $transactionId = $this->insertBankTransaction('-1000.00', 'odvod');
        $bankEntryId = $this->insertForeignEntry('bank', $transactionId);

        $result = $this->service->match(
            new PayrollPaymentReconciliationCommand(
                $this->supplierId,
                $this->allocationId,
                100_000,
                PayrollPaymentEvidenceReference::bank(
                    $this->statementId,
                    $transactionId,
                ),
                'posting-elsewhere',
                null,
            ),
        );

        $posting = $this->posting($result->id);
        self::assertSame('posted_elsewhere', $posting['posting_status']);
        self::assertSame($bankEntryId, (int) $posting['journal_entry_id']);
        self::assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM journal_entries
                  WHERE supplier_id = {$this->supplierId}
                    AND source_type = 'payroll_payment'",
            )->fetchColumn(),
        );
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['bank'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['cash'])]
    public function testMovementPostedAgainstAnUnrelatedAccountCannotSettlePayroll(string $channel): void
    {
        $this->pdo->prepare(
            'INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type)
             VALUES (?, "518", "Služby", "expense"), (?, "211", "Pokladna", "asset")',
        )->execute([$this->supplierId, $this->supplierId]);
        if ($channel === 'bank') {
            $transactionId = $this->insertBankTransaction('-1000.00', 'jiný výdaj');
            $this->insertForeignEntry('bank', $transactionId, '518');
            $evidence = PayrollPaymentEvidenceReference::bank($this->statementId, $transactionId);
        } else {
            $registerId = $this->seedCashRegister($this->pdo, $this->supplierId, 'posting-wrong-account');
            $cashId = $this->seedCashDocument($this->pdo, $this->supplierId, $registerId, 'bad-posting');
            $this->insertForeignEntry('cash', $cashId, '518', '211');
            $this->allocationId = $this->insertAllocation(
                $this->insertLiability($this->revisionId, 'social_insurance', '-cash'), 100_000, 'cash',
            );
            $evidence = PayrollPaymentEvidenceReference::cash($cashId);
        }

        try {
            $this->service->match(new PayrollPaymentReconciliationCommand(
                $this->supplierId, $this->allocationId, 100_000, $evidence, 'wrong-expense-account', null,
            ));
            self::fail('Pohyb na účtu služby nesmí uzavřít závazek sociálního pojištění.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('336.100', $exception->getMessage());
        }

        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM payroll_payment_matches WHERE supplier_id = ?');
        $statement->execute([$this->supplierId]);
        self::assertSame(0, (int) $statement->fetchColumn());
    }

    public function testPayrollMatchSupersedesPendingBankSuggestion(): void
    {
        $transactionId = $this->insertBankTransaction('-1000.00', 'pending');
        $suggestionId = $this->insertSuggestion($transactionId);
        $this->matchTransaction($transactionId);
        self::assertSame('superseded', $this->pdo->query(
            "SELECT status FROM bank_posting_suggestions WHERE id = {$suggestionId}",
        )->fetchColumn());
    }

    public function testStaleSuggestionCannotPostPayrollPaymentAgain(): void
    {
        $transactionId = $this->insertBankTransaction('-1000.00', 'stale');
        $this->matchTransaction($transactionId);
        $suggestionId = $this->insertSuggestion($transactionId);
        $this->expectException(PostingException::class);
        $this->expectExceptionMessage('mzd');
        $this->bankPosting->approveSuggestion($this->supplierId, $suggestionId, []);
    }

    public function testManualBankPostingCannotDuplicatePayrollPayment(): void
    {
        $transactionId = $this->insertBankTransaction('-1000.00', 'manual');
        $this->matchTransaction($transactionId);
        $this->expectException(PostingException::class);
        $this->expectExceptionMessage('mzd');
        $this->bankPosting->postManual($this->supplierId, $transactionId, [
            'debit_account_code' => '336.100',
            'credit_account_code' => '221',
        ], []);
    }

    public function testJournalPostingCannotBypassPayrollOwnership(): void
    {
        $transactionId = $this->insertBankTransaction('-1000.00', 'direct');
        $this->matchTransaction($transactionId);
        $this->expectException(PostingException::class);
        $this->expectExceptionMessage('mzd');
        $this->journalPosting->postDocument($this->supplierId, 'bank', $transactionId, [
            ['account_code' => '336.100', 'side' => 'debit', 'amount' => '1000.00'],
            ['account_code' => '221', 'side' => 'credit', 'amount' => '1000.00'],
        ], ['entry_date' => '2099-01-20']);
    }

    public function testBankShowsExistingPayrollEntryInsteadOfStaleSuggestion(): void
    {
        $transactionId = $this->insertBankTransaction('-1000.00', 'visible');
        $matchId = $this->matchTransaction($transactionId);
        $this->insertSuggestion($transactionId);
        $info = $this->bankPosting->transactionPostingInfo($this->supplierId, [$transactionId]);
        self::assertTrue($info[$transactionId]['payroll_matched'] ?? false);
        self::assertSame('posted', $info[$transactionId]['status']);
        self::assertSame((int) $this->posting($matchId)['journal_entry_id'], $info[$transactionId]['journal_entry_id']);
        self::assertArrayNotHasKey('suggestion_id', $info[$transactionId]);
        self::assertSame([], $this->bankPosting->transactionPostingInfo($this->supplierId + 1, [$transactionId]));
    }

    public function testBankRuleBackfillSkipsPayrollAndCleansStaleSuggestion(): void
    {
        $transactionId = $this->insertBankTransaction('-1000.00', 'backfill');
        $this->matchTransaction($transactionId);
        $suggestionId = $this->insertSuggestion($transactionId);
        $result = $this->bankPosting->applyRules($this->supplierId, $transactionId);
        self::assertSame('payroll_payment', $result['reason']);
        self::assertSame('superseded', $this->pdo->query(
            "SELECT status FROM bank_posting_suggestions WHERE id = {$suggestionId}",
        )->fetchColumn());
    }

    public function testPayrollPostingIsNotCountedAsUnpostedBankMovement(): void
    {
        $suggestions = new \MyInvoice\Repository\BankPostingSuggestionRepository($this->connection);
        $transactionId = $this->insertBankTransaction('-1000.00', 'unposted-count');
        self::assertSame(1, $suggestions->unpostedCount($this->supplierId));
        $this->matchTransaction($transactionId);
        self::assertSame(0, $suggestions->unpostedCount($this->supplierId));
        self::assertSame([], $suggestions->unpostedWithoutSuggestion($this->supplierId));
    }

    public function testSkippedPayrollPostingCanBeCompletedManuallyByBank(): void
    {
        $revisionId = (int) $this->pdo->query(
            "SELECT revision_id FROM payroll_payment_liabilities WHERE id = {$this->liabilityId}",
        )->fetchColumn();
        $this->liabilityId = $this->insertLiability($revisionId, 'benefit');
        $this->allocationId = $this->insertAllocation($this->liabilityId, 100_000);
        $transactionId = $this->insertBankTransaction('-1000.00', 'skipped-recovery');
        $suggestionId = $this->insertSuggestion($transactionId);
        $matchId = $this->matchTransaction($transactionId);
        self::assertSame('skipped', $this->posting($matchId)['posting_status']);
        self::assertSame('pending', $this->pdo->query(
            "SELECT status FROM bank_posting_suggestions WHERE id = {$suggestionId}",
        )->fetchColumn());
        $info = $this->bankPosting->transactionPostingInfo($this->supplierId, [$transactionId]);
        self::assertSame('suggested', $info[$transactionId]['status']);
        self::assertSame($suggestionId, $info[$transactionId]['suggestion_id']);
        self::assertFalse($info[$transactionId]['payroll_posting_blocked']);
        $entryId = $this->bankPosting->approveSuggestion($this->supplierId, $suggestionId, []);
        $info = $this->bankPosting->transactionPostingInfo($this->supplierId, [$transactionId]);
        self::assertSame('posted', $info[$transactionId]['status']);
        self::assertSame($entryId, $info[$transactionId]['journal_entry_id']);
        self::assertFalse($info[$transactionId]['payroll_posting_blocked']);
    }

    public function testPartlyPostedPayrollMovementStaysUnpostedUntilFullyCovered(): void
    {
        $suggestions = new \MyInvoice\Repository\BankPostingSuggestionRepository($this->connection);
        $transactionId = $this->insertBankTransaction('-1000.00', 'partial');
        $this->matchTransaction($transactionId, 50_000, 'partial-first');
        $info = $this->bankPosting->transactionPostingInfo($this->supplierId, [$transactionId]);
        self::assertNull($info[$transactionId]['status']);
        self::assertSame('payroll_partial_posting', $info[$transactionId]['note']);
        self::assertTrue($info[$transactionId]['payroll_posting_blocked']);
        self::assertSame(1, $suggestions->unpostedCount($this->supplierId));

        $revisionId = (int) $this->pdo->query(
            "SELECT revision_id FROM payroll_payment_liabilities WHERE id = {$this->liabilityId}",
        )->fetchColumn();
        $this->liabilityId = $this->insertLiability($revisionId, 'health_insurance');
        $this->allocationId = $this->insertAllocation($this->liabilityId, 100_000);
        $this->matchTransaction($transactionId, 50_000, 'partial-second');
        $info = $this->bankPosting->transactionPostingInfo($this->supplierId, [$transactionId]);
        self::assertSame('posted', $info[$transactionId]['status']);
        self::assertSame(0, $suggestions->unpostedCount($this->supplierId));
    }

    private function matchTransaction(int $transactionId, int $amountMinor = 100_000, string $key = 'posting-regression'): int
    {
        return $this->service->match(new PayrollPaymentReconciliationCommand(
            $this->supplierId,
            $this->allocationId,
            $amountMinor,
            PayrollPaymentEvidenceReference::bank($this->statementId, $transactionId),
            $key,
            null,
        ))->id;
    }

    private function insertSuggestion(int $transactionId): int
    {
        $this->pdo->prepare(
            'INSERT INTO bank_posting_suggestions
                (supplier_id, bank_transaction_id, source, debit_account_code, credit_account_code, amount)
             VALUES (?, ?, "learned", "336.100", "221", 1000.00)',
        )->execute([$this->supplierId, $transactionId]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Firma na daňové evidenci deník nemá, takže není co zaúčtovat. */
    public function testTaxEvidenceCompanyRecordsNotApplicable(): void
    {
        $this->pdo->prepare(
            'UPDATE supplier_accounting_modes
                SET accounting_mode = "tax_evidence"
              WHERE supplier_id = ?',
        )->execute([$this->supplierId]);

        $transactionId = $this->insertBankTransaction('-1000.00', 'odvod');
        $result = $this->service->match(
            new PayrollPaymentReconciliationCommand(
                $this->supplierId,
                $this->allocationId,
                100_000,
                PayrollPaymentEvidenceReference::bank(
                    $this->statementId,
                    $transactionId,
                ),
                'posting-tax-evidence',
                null,
            ),
        );

        $posting = $this->posting($result->id);
        self::assertSame('not_applicable', $posting['posting_status']);
        self::assertNull($posting['journal_entry_id']);
    }

    public function testUnmatchReversesOnlyThePayrollJournalAndReleasesTheBankMovement(): void
    {
        $transactionId = $this->insertBankTransaction('-1000.00', 'unmatch');
        $evidence = PayrollPaymentEvidenceReference::bank($this->statementId, $transactionId);
        $match = $this->service->match(new PayrollPaymentReconciliationCommand(
            $this->supplierId, $this->allocationId, 100_000, $evidence, 'unmatch-wrong', null,
        ));
        $entryId = (int) $this->posting($match->id)['journal_entry_id'];
        self::assertTrue($this->service->unmatch($this->supplierId, $match->id, 'Chybné přiřazení', null));
        self::assertFalse($this->service->unmatch($this->supplierId, $match->id, 'Chybné přiřazení', null));

        $reversalEntryId = (int) $this->entry($entryId)['reversed_by'];
        self::assertGreaterThan(0, $reversalEntryId);
        self::assertSame(['336.100|credit' => '1000.00', '221|debit' => '1000.00'], $this->lines($reversalEntryId));

        $newMatch = $this->service->match(new PayrollPaymentReconciliationCommand(
            $this->supplierId, $this->allocationId, 100_000, $evidence, 'unmatch-corrected', null,
        ));
        self::assertNotSame($match->id, $newMatch->id);
        self::assertSame('posted', $this->posting($newMatch->id)['posting_status']);
    }

    public function testCashPayrollReturnPostsTheOppositeOfTheOriginalCashEntry(): void
    {
        $this->pdo->prepare('UPDATE supplier SET accounting_mode = "double_entry" WHERE id = ?')->execute([$this->supplierId]);
        $this->pdo->prepare(
            'INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type)
             VALUES (?, "211", "Pokladna", "asset")'
        )->execute([$this->supplierId]);
        $this->pdo->prepare(
            'INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
             VALUES (?, 2100, "2100-01-01", "2100-12-31", "open")'
        )->execute([$this->supplierId]);
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $cashRegisters = $container->get(\MyInvoice\Service\Accounting\Cash\CashRegisterService::class);
        $cashDocuments = $container->get(\MyInvoice\Service\Accounting\Cash\CashDocumentService::class);
        $register = $cashRegisters->create($this->supplierId, ['name' => 'Syntetická pokladna', 'account_code' => '211']);
        $liability = $this->insertLiability($this->revisionId, 'social_insurance', '-cash');
        $allocation = $this->insertAllocation($liability, 100_000, 'cash');
        $original = $cashDocuments->create($this->supplierId, [
            'register_id' => $register, 'issue_date' => '2099-12-31', 'description' => 'Hotovostní platba',
            'purpose' => 'other', 'counter_account_code' => '336.100', 'doc_type' => 'out', 'total_amount' => 1000.00,
        ], null);
        $match = $this->service->match(new PayrollPaymentReconciliationCommand(
            $this->supplierId, $allocation, 100_000,
            PayrollPaymentEvidenceReference::cash($original['id']), 'cash-posting', null,
        ));
        $refund = $cashDocuments->create($this->supplierId, [
            'register_id' => $register, 'issue_date' => '2100-01-05', 'description' => 'Částečná vratka platby',
            'purpose' => 'other', 'counter_account_code' => '336.100', 'doc_type' => 'in', 'total_amount' => 150.00,
        ], null);
        $reversal = $this->service->reverse(new PayrollPaymentReversalCommand(
            $this->supplierId, $match->id, 15_000,
            PayrollPaymentEvidenceReference::cash($refund['id']), 'cash-posting-refund', null,
        ));
        self::assertSame('2100-01-05', $reversal->actualPaymentDate);
        self::assertSame('posted_elsewhere', $this->posting($reversal->id)['posting_status']);
        self::assertSame(['336.100|credit' => '150.00', '211|debit' => '150.00'], $this->lines($refund['journal_entry_id']));
        self::assertNull($this->entry($original['journal_entry_id'])['reversed_by']);
    }

    // ── fixtures ────────────────────────────────────────────────────────────

    private function makeDoubleEntry(): void
    {
        $this->pdo->prepare(
            'INSERT INTO supplier_accounting_modes
                (supplier_id, effective_from, accounting_mode)
             VALUES (?, "2000-01-01", "double_entry")
             ON DUPLICATE KEY UPDATE accounting_mode = "double_entry"',
        )->execute([$this->supplierId]);
        $this->pdo->prepare(
            'INSERT INTO accounting_periods
                (supplier_id, fiscal_year, starts_on, ends_on, status)
             VALUES (?, 2099, "2099-01-01", "2099-12-31", "open")',
        )->execute([$this->supplierId]);
        foreach ([['336.100', 'liability'], ['221', 'asset']] as [$code, $type]) {
            $this->pdo->prepare(
                'INSERT IGNORE INTO chart_of_accounts
                    (supplier_id, account_code, name, account_type, is_active)
                 VALUES (?, ?, ?, ?, 1)',
            )->execute([$this->supplierId, $code, "Účet {$code}", $type]);
        }
    }

    /** Revize se ZMRAZENOU sadou předkontací — jediný zdroj účtu protizápisu. */
    private function createRevisionWithFrozenAccounts(): int
    {
        $this->pdo->prepare(
            'INSERT INTO payroll_runs
                (supplier_id, period_start, payment_date, status, current_revision_no)
             VALUES (?, "2099-01-01", "2099-01-10", "approved", 1)',
        )->execute([$this->supplierId]);
        $runId = (int) $this->pdo->lastInsertId();

        $snapshot = json_encode([
            'schema_version' => 'payroll-run-input.v2',
            'employer' => [
                'accounting_accounts' => [
                    'social_insurance_credit' => '336.100',
                    'health_insurance_credit' => '336.100',
                    'employment_gross_credit' => '331.002',
                ] + PayrollAccountingDefaults::codes(),
            ],
            'people' => [[
                'employee' => ['id' => $this->employeeId],
                'employments' => [[
                    'employment' => ['id' => 101, 'relation_type' => 'employment'],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $snapshot);
        $this->pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, status, schema_version,
                 ruleset_manifest_hash, input_snapshot_json,
                 input_snapshot_hash, result_snapshot_json,
                 result_snapshot_hash, idempotency_key_hash, approved_at)
             VALUES (?, ?, 1, "approved", "synthetic-payment.v1",
                     ?, ?, ?, ?, ?, ?, NOW())',
        )->execute([
            $this->supplierId,
            $runId,
            str_repeat('b', 64),
            $snapshot,
            $hash,
            $snapshot,
            $hash,
            hash('sha256', "posting-revision-{$this->supplierId}", true),
        ]);

        $revisionId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO payroll_run_persons
                (supplier_id, revision_id, employee_id, result_json, result_hash, status)
             VALUES (?, ?, ?, ?, ?, "calculated")',
        )->execute([$this->supplierId, $revisionId, $this->employeeId, $snapshot, $hash]);

        return $revisionId;
    }

    private function insertLiability(int $revisionId, string $kind, string $suffix = '', ?int $employeeId = null): int
    {
        $snapshot = '{"schema":"synthetic-liability.v1"}';
        $this->pdo->prepare(
            'INSERT INTO payroll_payment_liabilities
                (supplier_id, revision_id, employee_id, liability_reference,
                 liability_kind, direction, recipient_reference, due_on,
                 currency_code, amount_minor, source_snapshot_json,
                 source_snapshot_hash, idempotency_key_hash)
             VALUES (?, ?, ?, ?, ?, "outgoing", "institution:cssz",
                     "2099-01-20", "CZK", 100000, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $revisionId,
            $employeeId,
            "liability-{$kind}{$suffix}",
            $kind,
            $snapshot,
            hash('sha256', $snapshot),
            hash('sha256', "posting-liability-{$this->supplierId}-{$kind}{$suffix}", true),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertAllocation(int $liabilityId, int $amountMinor, string $channel = 'bank'): int
    {
        $reference = "posting-{$liabilityId}";
        $this->pdo->prepare(
            'INSERT INTO payroll_payment_batches
                (supplier_id, batch_reference, channel, export_format,
                 direction, planned_payment_date, currency_code,
                 payer_reference, declared_total_minor, declared_item_count,
                 snapshot_ciphertext, snapshot_hash, idempotency_key_hash)
             VALUES (?, ?, ?, "manual", "outgoing", "2099-01-10", "CZK",
                     "payer:synthetic", ?, 1, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            "batch-{$reference}",
            $channel,
            $amountMinor,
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
             VALUES (?, ?, ?, "institution:cssz", ?, ?, ?, ?)',
        )->execute([
            $this->supplierId,
            $batchId,
            "item-{$reference}",
            $amountMinor,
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
            $amountMinor,
            hash('sha256', "allocation-{$reference}", true),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertBankStatement(): int
    {
        $this->pdo->prepare(
            'INSERT INTO bank_statements
                (supplier_id, file_name, file_hash, account_number,
                 bank_code, currency, statement_date)
             VALUES (?, "synthetic-payroll-posting.gpc", ?,
                     "1000000009", "0100", "CZK", "2099-01-31")',
        )->execute([
            $this->supplierId,
            hash('sha256', "synthetic-payroll-posting-{$this->supplierId}"),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertBankTransaction(string $amount, string $reference): int
    {
        $this->pdo->prepare(
            'INSERT INTO bank_transactions
                (statement_id, posted_at, amount, currency, description,
                 import_fingerprint)
             VALUES (?, "2099-01-20", ?, "CZK", ?, ?)',
        )->execute([
            $this->statementId,
            $amount,
            "Syntetická mzdová platba {$reference}",
            hash('sha256', "posting-bank-{$this->supplierId}-{$reference}"),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** Zápis, který si pohyb nárokoval PŘED mzdami (bankovní modul). */
    private function insertForeignEntry(string $sourceType, int $sourceId, string $debit = '336.100', string $credit = '221'): int
    {
        return $this->journalPosting->postDocument($this->supplierId, $sourceType, $sourceId, [
            ['account_code' => $debit, 'side' => 'debit', 'amount' => '1000.00'],
            ['account_code' => $credit, 'side' => 'credit', 'amount' => '1000.00'],
        ], ['entry_date' => '2099-01-20', 'posted' => true]);
    }

    // ── čtení ───────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function posting(int $matchId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT posting_status, journal_entry_id, posting_skipped_reason
               FROM payroll_payment_match_postings
              WHERE supplier_id = ? AND match_id = ?',
        );
        $statement->execute([$this->supplierId, $matchId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row, "Spárování {$matchId} nemá záznam o zaúčtování.");

        return $row;
    }

    /** @return array<string,mixed> */
    private function entry(int $entryId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT source_type, source_id, reversed_by
               FROM journal_entries
              WHERE supplier_id = ? AND id = ?',
        );
        $statement->execute([$this->supplierId, $entryId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    /** @return array<string,string> `účet|strana` → částka */
    private function lines(int $entryId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT account.account_code, line.side,
                    CAST(line.amount AS CHAR) AS amount
               FROM journal_entry_lines line
               JOIN chart_of_accounts account
                 ON account.supplier_id = line.supplier_id
                AND account.id = line.account_id
              WHERE line.supplier_id = ? AND line.entry_id = ?',
        );
        $statement->execute([$this->supplierId, $entryId]);
        $lines = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lines["{$row['account_code']}|{$row['side']}"] = (string) $row['amount'];
        }

        return $lines;
    }
}
