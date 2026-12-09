<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Bank\NonInvoiceBankTransactionScope;
use PHPUnit\Framework\Attributes\Group;

/**
 * Převod z korunového na eurový účet téže firmy. Banka u odchozí korunové nohy neuvede
 * protiúčet, jen název firmy; příchozí eurová noha má protiúčet jako IBAN korunového účtu.
 * Obě nohy se musí poznat jako vlastní převod, spárovat kurzem ČNB s tolerancí a zůstat
 * k ručnímu zaúčtování. V seznamu pohybů nesmí svítit jako nespárované platby.
 */
#[Group('integration')]
final class CrossCurrencyOwnTransferTest extends BankPostingTestCase
{
    private const EUR_ACCOUNT = '1000000005';
    private const EUR_BANK = '0100';
    private const CZK_IBAN = 'CZ9322500000001700000006';
    private const COMPANY = 'Testovací Převody s.r.o.';

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "INSERT INTO auto_posting_policy (supplier_id, operation_type, level, updated_by)
             VALUES (?, ?, 'suggest', ?)
             ON DUPLICATE KEY UPDATE level='suggest', updated_by=VALUES(updated_by)"
        );
        foreach (['bank.transfer.own', 'detector.own_transfer'] as $operationType) {
            $stmt->execute([$this->supplierId, $operationType, $this->userId]);
        }
        $pdo->prepare('UPDATE supplier SET company_name = ?, display_name = NULL WHERE id = ?')
            ->execute([self::COMPANY, $this->supplierId]);
        $this->registerAccount(self::ACCOUNT, self::BANK_CODE, 'CZK');
        $this->registerAccount(self::EUR_ACCOUNT, self::EUR_BANK, 'EUR');
        $pdo->prepare(
            'INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES (?, "EUR", 24.50), (?, "EUR", 24.50)
             ON DUPLICATE KEY UPDATE rate = VALUES(rate)'
        )->execute([self::YEAR . '-06-15', self::YEAR . '-06-16']);
    }

    public function testCzkLegWithoutCounterAccountIsPairedWithEurLegAndBothWaitForManualPosting(): void
    {
        $czkTx = $this->czkLeg(-123229.55);
        $eurTx = $this->eurLeg(5000.00);

        $czk = $this->service->handleTransaction($czkTx, $this->userId);
        $eur = $this->service->handleTransaction($eurTx, $this->userId);

        self::assertSame(['suggested', 'cross_currency'], [$czk['action'], $czk['reason']]);
        self::assertSame(['suggested', 'cross_currency'], [$eur['action'], $eur['reason']]);
        foreach ([$czk, $eur] as $result) {
            $row = $this->suggestionRow((int) $result['suggestion_id']);
            self::assertSame(['transfer', 'blocked', 'cross_currency'], [$row['source'], $row['status'], $row['note']]);
        }
        self::assertSame([$czkTx, $eurTx], $this->pairOf($czkTx));

        $info = $this->service->transactionPostingInfo($this->supplierId, [$czkTx, $eurTx]);
        foreach ([$czkTx => 'out', $eurTx => 'in'] as $txId => $direction) {
            self::assertSame($direction, $info[$txId]['transfer']['direction'] ?? null);
            self::assertTrue($info[$txId]['transfer']['cross_currency']);
        }
        self::assertSame($eurTx, $info[$czkTx]['transfer']['pair']['tx_id']);
        self::assertSame($czkTx, $info[$eurTx]['transfer']['pair']['tx_id']);
        self::assertSame('Eurový účet', $info[$czkTx]['transfer']['own_account_label']);

        self::assertSame([], $this->awaitingInvoice([$czkTx, $eurTx]));

        try {
            $this->service->approveSuggestion($this->supplierId, (int) $czk['suggestion_id'], $this->meta());
            self::fail('Převod mezi měnami se nesmí zaúčtovat bez kurzového rozdílu.');
        } catch (PostingException $e) {
            self::assertContains($e->errorCode, ['cross_currency_manual_only', 'suggestion_not_pending']);
        }
        self::assertSame(0, $this->entryCountForTx($czkTx));
        self::assertSame(0, $this->entryCountForTx($eurTx));
    }

    /**
     * Eurová noha s IBANem korunového účtu se jako převod poznala vždy, zablokovaný návrh
     * (převod mezi měnami) ale seznam pohybů nebral jako převod: řádek svítil
     * „Nespárováno" s odznakem cizí měny a pohyb čekal na spárování s fakturou.
     */
    public function testBlockedCrossCurrencyLegIsShownAsTransferNotAsUnmatchedPayment(): void
    {
        $eurTx = $this->eurLeg(5000.00);

        $eur = $this->service->handleTransaction($eurTx, $this->userId);

        self::assertSame('cross_currency', $eur['reason']);
        $info = $this->service->transactionPostingInfo($this->supplierId, [$eurTx]);
        self::assertNull($info[$eurTx]['status']);
        self::assertSame(
            ['direction' => 'in', 'own_account_label' => 'Korunový účet', 'pair' => null, 'cross_currency' => true],
            $info[$eurTx]['transfer'],
        );
        self::assertSame([], $this->awaitingInvoice([$eurTx]));
    }

    public function testLegImportedBeforeItsCounterLegIsMarkedWhenTheCounterLegArrives(): void
    {
        $czkTx = $this->czkLeg(-123229.55);
        $before = $this->service->handleTransaction($czkTx, $this->userId);
        self::assertNotSame('cross_currency', $before['reason'] ?? null);
        self::assertSame([], $this->transferSuggestions($czkTx));

        $eurTx = $this->eurLeg(5000.00);
        $eur = $this->service->handleTransaction($eurTx, $this->userId);

        self::assertSame('cross_currency', $eur['reason']);
        self::assertSame([$czkTx, $eurTx], $this->pairOf($czkTx));
        self::assertSame([['blocked', 'cross_currency']], $this->transferSuggestions($czkTx));
        self::assertSame([], $this->awaitingInvoice([$czkTx, $eurTx]));
    }

    public function testCzkLegIsNotTransferWithoutMatchingCounterLeg(): void
    {
        $czkTx = $this->czkLeg(-123229.55);
        $farTx = $this->eurLeg(6000.00);

        $result = $this->service->handleTransaction($czkTx, $this->userId);

        self::assertNotSame('cross_currency', $result['reason'] ?? null);
        self::assertSame([], $this->transferSuggestions($czkTx));
        self::assertNull($this->pairOf($farTx));
    }

    public function testForeignCounterpartyNameWithoutCounterAccountIsNotTransfer(): void
    {
        $czkTx = $this->czkLeg(-123229.55, 'Jiný Dodavatel s.r.o.');
        $this->eurLeg(5000.00);

        $result = $this->service->handleTransaction($czkTx, $this->userId);

        self::assertNotSame('cross_currency', $result['reason'] ?? null);
        self::assertSame([], $this->transferSuggestions($czkTx));
    }

    public function testTwoPossibleCounterLegsLeaveTheLegUndecided(): void
    {
        $czkTx = $this->czkLeg(-123229.55);
        $this->eurLeg(5000.00);
        $this->eurLeg(5010.00);

        $this->service->handleTransaction($czkTx, $this->userId);

        self::assertSame([], $this->transferSuggestions($czkTx));
        self::assertNull($this->pairOf($czkTx));
    }

    public function testTruncatedBankNameStillMatchesTheCompany(): void
    {
        $czkTx = $this->czkLeg(-123229.55, 'TESTOVACI PREVODY S');
        $this->eurLeg(5000.00);

        $result = $this->service->handleTransaction($czkTx, $this->userId);

        self::assertSame('cross_currency', $result['reason']);
    }

    public function testSameCurrencyLegWithoutCounterAccountIsSuggestedNotAutoPosted(): void
    {
        $this->db->pdo()->prepare(
            "UPDATE auto_posting_policy SET level = 'auto' WHERE supplier_id = ? AND operation_type IN ('bank.transfer.own', 'detector.own_transfer')"
        )->execute([$this->supplierId]);
        $this->registerAccount(self::EUR_ACCOUNT, self::EUR_BANK, 'CZK');
        $outTx = $this->czkLeg(-4321.00);
        $inTx = $this->transaction($this->statement(self::EUR_ACCOUNT, self::EUR_BANK), 4321.00, [
            'posted_at' => self::YEAR . '-06-16',
            'counterparty_account' => self::ACCOUNT,
            'counterparty_bank' => self::BANK_CODE,
            'counterparty_name' => self::COMPANY,
        ]);

        $out = $this->service->handleTransaction($outTx, $this->userId);

        self::assertSame(['suggested', 'own_transfer'], [$out['action'], $out['reason']]);
        self::assertSame(0, $this->entryCountForTx($outTx));
        self::assertSame([$outTx, $inTx], $this->pairOf($outTx));
    }

    private function czkLeg(float $amount, string $name = 'TESTOVACI PREVODY SRO'): int
    {
        return $this->transaction($this->statement(), $amount, [
            'counterparty_account' => null,
            'counterparty_bank' => null,
            'counterparty_name' => $name,
            'description' => 'Tuzemská odchozí úhrada',
        ]);
    }

    private function eurLeg(float $amount): int
    {
        $statement = $this->statement(self::EUR_ACCOUNT, self::EUR_BANK);
        $this->db->pdo()->prepare('UPDATE bank_statements SET currency = "EUR" WHERE id = ?')->execute([$statement]);
        return $this->transaction($statement, $amount, [
            'currency' => 'EUR',
            'posted_at' => self::YEAR . '-06-16',
            'counterparty_account' => self::CZK_IBAN,
            'counterparty_bank' => self::BANK_CODE,
            'counterparty_name' => self::COMPANY,
            'description' => 'Příchozí úhrada',
        ]);
    }

    private function registerAccount(string $number, string $bank, string $currency): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO supplier_bank_accounts
                (supplier_id, label, account_number, bank_code, bank_code_norm, currency,
                 account_canonical, kind, source, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, "current", "manual", 1)
             ON DUPLICATE KEY UPDATE label = VALUES(label), currency = VALUES(currency), is_active = 1'
        )->execute([
            $this->supplierId, $currency === 'EUR' ? 'Eurový účet' : 'Korunový účet',
            $number, $bank, $bank, $currency, $number,
        ]);
    }

    /** @return list<int>|null [odchozí, příchozí] */
    private function pairOf(int $txId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT out_transaction_id, in_transaction_id FROM bank_transfer_matches
              WHERE supplier_id = ? AND (out_transaction_id = ? OR in_transaction_id = ?)'
        );
        $stmt->execute([$this->supplierId, $txId, $txId]);
        $row = $stmt->fetch(\PDO::FETCH_NUM);
        return $row === false ? null : array_map('intval', $row);
    }

    /** @return list<array{0:string,1:?string}> */
    private function transferSuggestions(int $txId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT status, note FROM bank_posting_suggestions
              WHERE supplier_id = ? AND bank_transaction_id = ? AND source = 'transfer'
                AND status NOT IN ('superseded', 'rejected')"
        );
        $stmt->execute([$this->supplierId, $txId]);
        return $stmt->fetchAll(\PDO::FETCH_NUM);
    }

    /**
     * Pohyby, které by se v seznamu ukazovaly jako „čeká na spárování s dokladem".
     *
     * @param list<int> $txIds
     * @return list<int>
     */
    private function awaitingInvoice(array $txIds): array
    {
        $ph = implode(',', array_fill(0, count($txIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT bt.id FROM bank_transactions bt WHERE bt.id IN ($ph)
                AND NOT " . NonInvoiceBankTransactionScope::sql($this->supplierId, 'bt.id') . ' ORDER BY bt.id'
        );
        $stmt->execute($txIds);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }
}
