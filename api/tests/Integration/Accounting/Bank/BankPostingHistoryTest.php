<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Service\Accounting\Bank\Detect\TaxRemittanceDetector;
use MyInvoice\Service\Accounting\Bank\StaleSuggestionSweep;
use MyInvoice\Service\Ai\BankSettlementCaseDetector;
use PHPUnit\Framework\Attributes\Group;

/** Návrh kontace podle toho, jak firma stejné pohyby účtovala dřív. */
#[Group('integration')]
final class BankPostingHistoryTest extends BankPostingTestCase
{
    private int $statementId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->statementId = $this->statement();
    }

    public function testHistoryIsFoundBehindManyOtherPostedMovements(): void
    {
        $this->posted(-900.0, '518', ['counterparty_account' => '77631', 'posted_at' => self::YEAR . '-05-10']);
        for ($i = 0; $i < 8; $i++) {
            $this->posted(-100.0 - $i, '548', ['counterparty_account' => '88' . (100 + $i), 'posted_at' => self::YEAR . '-06-10']);
        }

        self::assertSame(['518', '221', 0.50], $this->suggested(-900.0, ['counterparty_account' => '77631']));
    }

    public function testFeeWithoutCounterpartyAccountIsRecognizedByItsTextWithoutNumbers(): void
    {
        foreach (['03', '04', '05'] as $month) {
            $this->posted(-49.0, '568', ['description' => "Poplatek za vedení účtu {$month}/2099", 'counterparty_name' => '', 'posted_at' => self::YEAR . "-{$month}-28"]);
        }

        self::assertSame(['568', '221', 0.70], $this->suggested(-59.0, ['description' => 'POPLATEK ZA VEDENI UCTU 06/2099', 'counterparty_name' => '']));
        self::assertNull($this->suggested(-59.0, ['description' => 'Synthetic jiny ucel 06/2099', 'counterparty_name' => '']));
    }

    public function testAccountAloneNeedsRepeatedSamePosting(): void
    {
        $this->posted(-700.0, '518', ['counterparty_account' => '77632', 'variable_symbol' => '1001', 'description' => 'První', 'posted_at' => self::YEAR . '-04-10']);
        $next = ['counterparty_account' => '77632', 'variable_symbol' => '1003', 'description' => 'Jiná'];
        self::assertNull($this->suggested(-700.0, $next));

        $this->posted(-700.0, '518', ['counterparty_account' => '77632', 'variable_symbol' => '1002', 'description' => 'Druhá', 'posted_at' => self::YEAR . '-05-10']);
        self::assertSame(['518', '221', 0.50], $this->suggested(-700.0, $next));
    }

    public function testChangedPracticeWinsOnlyAfterRepetition(): void
    {
        $account = ['counterparty_account' => '77633', 'variable_symbol' => '55'];
        $this->posted(-300.0, '518', $account + ['posted_at' => self::YEAR . '-01-10']);
        foreach (['02', '03', '04'] as $month) {
            $this->posted(-300.0, '548', $account + ['posted_at' => self::YEAR . "-{$month}-10"]);
        }
        self::assertNull($this->suggested(-300.0, $account), 'Tři shodná zaúčtování proti jinému nestačí.');

        $this->posted(-300.0, '548', $account + ['posted_at' => self::YEAR . '-05-10']);
        self::assertSame(['548', '221', 0.70], $this->suggested(-300.0, $account));
    }

    public function testCounterpartyPaidThroughDocumentsGetsNoPostingSuggestion(): void
    {
        foreach (['04', '05'] as $month) {
            $this->posted(-300.0, '321', ['counterparty_account' => '77634', 'posted_at' => self::YEAR . "-{$month}-10"]);
        }
        self::assertNull($this->suggested(-300.0, ['counterparty_account' => '77634']));
    }

    public function testRemittanceUsesAnalyticAccountOfPreviousPostings(): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET taxpayer_type='po', payroll_enabled=0, cssz_vsdp='87654321' WHERE id=?")->execute([$this->supplierId]);
        $this->analyticAccount($this->supplierId, '336.055', 'Synthetic social');
        $payment = ['counterparty_account' => '21012-7928311', 'counterparty_bank' => '0710', 'variable_symbol' => '87654321'];
        $this->posted(-5000.0, '336.055', $payment + ['posted_at' => self::YEAR . '-05-15']);
        $tx = $this->transaction($this->statementId, -5100.0, $payment);
        $row = (array) $this->db->pdo()->query("SELECT * FROM bank_transactions WHERE id = {$tx}")->fetch(\PDO::FETCH_ASSOC);

        $detected = $this->container->get(TaxRemittanceDetector::class)->detect($this->supplierId, $row);

        self::assertSame('336.055', $detected?->debitAccountCode);
    }

    public function testPendingAiGuessGivesWayToLaterPostingOfTheSamePayment(): void
    {
        $tx = $this->transaction($this->statementId, -900.0, ['counterparty_account' => '77635']);
        $guess = (int) $this->suggestionRepo->createIfNoPending([
            'supplier_id' => $this->supplierId, 'bank_transaction_id' => $tx, 'rule_id' => null, 'source' => 'llm',
            'debit_account_code' => '501', 'credit_account_code' => '221', 'amount' => 900.0, 'confidence' => 0.30,
        ])['id'];
        $sweep = $this->container->get(StaleSuggestionSweep::class);
        self::assertSame(0, $sweep->run(false, $this->supplierId)['withdrawn']);

        $this->posted(-900.0, '518', ['counterparty_account' => '77635', 'posted_at' => self::YEAR . '-05-10']);
        self::assertSame(1, $sweep->run(false, $this->supplierId)['withdrawn']);

        self::assertSame('superseded', $this->suggestionRow($guess)['status']);
        $pending = $this->suggestionRepo->pendingForTx($this->supplierId, $tx);
        self::assertSame(['learned', '518'], [$pending['source'] ?? null, $pending['debit_account_code'] ?? null]);
        self::assertSame(0, $this->entryCountForTx($tx), 'Přehodnocení nic nezaúčtuje.');
    }

    public function testCardPurchaseWaitsForReceiptButWithdrawalDoesNot(): void
    {
        $detector = $this->container->get(BankSettlementCaseDetector::class);
        $card = ['id' => 0, 'amount' => -250.0, 'card_last4' => '1234', 'posted_at' => self::YEAR . '-06-15', 'counterparty_account' => null];

        self::assertSame('card', $detector->reason($this->supplierId, $card + ['description' => 'Nákup kartou SYNTH OBCHOD']));
        self::assertNull($detector->reason($this->supplierId, $card + ['description' => 'Výběr z bankomatu']));
        self::assertNull($detector->reason($this->supplierId, ['card_last4' => null] + $card + ['description' => 'Poplatek']));
    }

    /** @param array<string,mixed> $over */
    private function posted(float $amount, string $account, array $over): void
    {
        $tx = $this->transaction($this->statementId, $amount, $over);
        $this->postPredpis('bank', $tx, $account, '221', abs($amount));
    }

    /**
     * @param array<string,mixed> $over
     * @return array{0:string,1:string,2:float}|null
     */
    private function suggested(float $amount, array $over): ?array
    {
        $tx = $this->transaction($this->statementId, $amount, $over);
        $this->service->handleTransaction($tx, $this->userId, true);
        $row = $this->suggestionRepo->pendingForTx($this->supplierId, $tx);
        return $row === null ? null : [(string) $row['debit_account_code'], (string) $row['credit_account_code'], (float) $row['confidence']];
    }
}
