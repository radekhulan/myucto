<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Bank\BankApiMonthlyStatements;
use MyInvoice\Service\Bank\BookingDateAligner;
use PHPUnit\Framework\Attributes\Group;

/**
 * Úrok, který banka zaúčtovala 31. 12., přijde z API s datem valuty 1. 1. Výpis banky
 * (GPC i PDF) pohyb opraví i se zápisem a nezaloží ho podruhé.
 */
#[Group('integration')]
final class BookingDateAlignerTest extends BankPostingTestCase
{
    private const INTEREST = 23.45;
    private const BOOKED = self::YEAR . '-12-31';
    private const VALUED = (self::YEAR + 1) . '-01-01';

    private int $nextPeriodId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->nextPeriodId = $this->periods->create($this->supplierId, self::YEAR + 1, self::VALUED, (self::YEAR + 1) . '-12-31');
    }

    public function testStatementMovesInterestWithItsEntryToTheYearOfBooking(): void
    {
        $txId = $this->apiMovement('OTHER', self::INTEREST, self::VALUED);
        $entryId = $this->post($txId, self::VALUED);
        $monthly = new BankApiMonthlyStatements($this->db->pdo());
        $monthly->projectAccount($this->supplierId, self::ACCOUNT, self::BANK_CODE, 'CZK');
        self::assertSame([self::VALUED], $this->months($txId));

        $result = $this->align([$this->incoming(self::INTEREST, self::BOOKED)], 'gpc');

        self::assertSame([0 => $txId], $result['matches']);
        self::assertSame([], $result['held']);
        self::assertSame([self::VALUED, self::BOOKED], [$result['moved'][0]['from'], $result['moved'][0]['to']]);
        $tx = $this->row("SELECT posted_at, description FROM bank_transactions WHERE id = $txId");
        self::assertSame(['posted_at' => self::BOOKED, 'description' => 'Úrok z kreditního zů'], $tx);
        $entry = $this->row("SELECT entry_date, document_date, period_id, description FROM journal_entries WHERE id = $entryId AND reversed_by IS NULL");
        self::assertSame([self::BOOKED, self::BOOKED, $this->periodId], [$entry['entry_date'], $entry['document_date'], (int) $entry['period_id']]);
        self::assertStringContainsString('Úrok z kreditního zů', $entry['description']);
        $lines = $this->linesByAccountCode($entryId);
        self::assertEqualsWithDelta(self::INTEREST, array_sum(array_column($lines, 'debit')), 0.001);
        self::assertSame(1, $this->entryCountForTx($txId));
        self::assertSame([self::YEAR . '-12-01'], $this->months($txId), 'Pohyb patří do prosincového výpisu.');
    }

    /** Další stažení posílá dál datum valuty: datum z výpisu se nevrací a pohyb se pozná podle reference. */
    public function testLaterDownloadDoesNotMoveTheDateBack(): void
    {
        $txId = $this->apiMovement('OTHER', self::INTEREST, self::VALUED);
        $this->align([$this->incoming(self::INTEREST, self::BOOKED)], 'pdf');
        $again = $this->incoming(self::INTEREST, self::VALUED, ['bank_ref' => 'REF-OTHER', 'metadata' => ['category' => 'OTHER'], 'description' => 'Úrok z kreditního zůstatku']);

        $result = $this->align([$again], 'bank_api');

        self::assertSame([0 => $txId], $result['matches']);
        self::assertSame([], $result['moved']);
        self::assertSame(['posted_at' => self::BOOKED, 'description' => 'Úrok z kreditního zůstatku'],
            $this->row("SELECT posted_at, description FROM bank_transactions WHERE id = $txId"));
    }

    /** Banka doplní den zaúčtování až v dalším stažení z API. */
    public function testLaterDownloadWithBookingDateMovesTheMovement(): void
    {
        $txId = $this->apiMovement('OTHER', self::INTEREST, self::VALUED);

        $result = $this->align([$this->incoming(self::INTEREST, self::BOOKED, ['bank_ref' => 'REF-OTHER', 'metadata' => ['category' => 'OTHER']])], 'bank_api');

        self::assertSame($txId, $result['moved'][0]['id']);
        self::assertSame(self::BOOKED, $this->row("SELECT posted_at FROM bank_transactions WHERE id = $txId")['posted_at']);
    }

    public function testLockedPeriodKeepsTheDateAndReportsReason(): void
    {
        $txId = $this->apiMovement('OTHER', self::INTEREST, self::VALUED);
        $entryId = $this->post($txId, self::VALUED);
        $this->db->pdo()->prepare('INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)')->execute([$this->supplierId, self::BOOKED]);

        $result = $this->align([$this->incoming(self::INTEREST, self::BOOKED)], 'gpc');

        self::assertSame([0 => $txId], $result['matches'], 'Pohyb se pozná, aby ho výpis nezaložil podruhé.');
        self::assertSame([], $result['moved']);
        self::assertNotSame('', $result['held'][0]['reason']);
        self::assertSame(self::VALUED, $this->row("SELECT posted_at FROM bank_transactions WHERE id = $txId")['posted_at']);
        self::assertSame(self::VALUED, $this->row("SELECT entry_date FROM journal_entries WHERE id = $entryId")['entry_date']);
    }

    /** Úrok DPH nemění, zámek z podaného DPH proto opravě data nebrání. */
    public function testDateLockedByFiledVatDoesNotStopInterest(): void
    {
        $txId = $this->apiMovement('OTHER', self::INTEREST, self::VALUED);
        $entryId = $this->post($txId, self::VALUED);
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)')->execute([$this->supplierId, self::BOOKED]);
        $pdo->prepare("INSERT INTO tax_submissions (supplier_id, form_code, period_year, period_month, form_variant, xml_content,
                xml_size_bytes, xml_sha256, validation_status, status, submitted_at, summary_json)
            VALUES (?, 'dphkh1', ?, 12, 'B', '<test/>', 7, ?, 'passed', 'submitted', NOW(), '{}')")
            ->execute([$this->supplierId, self::YEAR, hash('sha256', 'booking-date')]);

        $result = $this->align([$this->incoming(self::INTEREST, self::BOOKED)], 'gpc');

        self::assertSame([], $result['held']);
        self::assertSame(self::BOOKED, $this->row("SELECT entry_date FROM journal_entries WHERE id = $entryId")['entry_date']);
    }

    /** Stejná částka kartou den po dni jsou dva pohyby, i když jeden z nich API ještě nemá. */
    public function testOrdinaryPaymentOfSameAmountOnNextDayIsNotMoved(): void
    {
        $txId = $this->apiMovement('CARD', -373.0, self::VALUED);

        $result = $this->align([$this->incoming(-373.0, self::BOOKED)], 'gpc');

        self::assertSame(['matches' => [], 'moved' => [], 'held' => []], $result);
        self::assertSame(self::VALUED, $this->row("SELECT posted_at FROM bank_transactions WHERE id = $txId")['posted_at']);
    }

    public function testAmbiguousInterestIsNotMoved(): void
    {
        $this->apiMovement('OTHER', self::INTEREST, self::VALUED, 'REF-A');
        $this->apiMovement('OTHER', self::INTEREST, (self::YEAR + 1) . '-01-02', 'REF-B');

        $result = $this->align([$this->incoming(self::INTEREST, self::BOOKED)], 'gpc');

        self::assertSame([], $result['matches']);
    }

    private function align(array $transactions, string $source): array
    {
        return (new BookingDateAligner($this->db->pdo(), $this->container->get(BankPostingService::class)))
            ->align($transactions, $this->supplierId, self::ACCOUNT, self::BANK_CODE, 'CZK', $source, $this->userId);
    }

    private function incoming(float $amount, string $date, array $over = []): array
    {
        return $over + ['posted_at' => $date, 'amount' => $amount, 'currency' => 'CZK', 'description' => 'Úrok z kreditního zů',
            'counterparty_name' => 'Úrok z kreditního zů', 'bank_ref' => 'GPC-1'];
    }

    private function apiMovement(string $category, float $amount, string $date, ?string $reference = null): int
    {
        $reference ??= 'REF-' . $category;
        $raw = json_encode(['provider' => 'creditas', 'transactions' => [['transactionId' => $reference, 'category' => $category]]], JSON_THROW_ON_ERROR);
        $statementId = $this->statement();
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE bank_statements SET source = 'bank_api', file_content = ?, statement_date = ? WHERE id = ?")->execute([$raw, $date, $statementId]);
        $txId = $this->transaction($statementId, $amount, ['posted_at' => $date]);
        $pdo->prepare('UPDATE bank_transactions SET description = NULL, counterparty_name = NULL, bank_ref = ?, import_fingerprint = ? WHERE id = ?')
            ->execute([$reference, hash('sha256', $reference . $statementId), $txId]);

        return $txId;
    }

    private function post(int $txId, string $date): int
    {
        return $this->container->get(PostingService::class)->postDocument($this->supplierId, 'bank', $txId, [
            ['account_code' => '221', 'side' => 'debit', 'amount' => self::INTEREST],
            ['account_code' => '662', 'side' => 'credit', 'amount' => self::INTEREST],
        ], ['entry_date' => $date, 'document_date' => $date, 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
    }

    /** @return list<string> */
    private function months(int $txId): array
    {
        return $this->db->pdo()->query("SELECT m.month_start FROM bank_transaction_imports i JOIN bank_api_months m ON m.statement_id = i.statement_id
            WHERE i.bank_transaction_id = $txId ORDER BY m.month_start")->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function row(string $sql): array
    {
        return $this->db->pdo()->query($sql)->fetch(\PDO::FETCH_ASSOC);
    }
}
