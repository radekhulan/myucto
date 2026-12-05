<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank\Connector;

use MyInvoice\Service\Bank\Connector\CsasTransactionParser;
use MyInvoice\Service\Bank\Connector\BankConnectorException;
use PHPUnit\Framework\TestCase;

final class CsasTransactionParserTest extends TestCase
{
    private function row(): array
    {
        return ['entryReference' => 'synthetic-stable-reference', 'status' => 'BOOK', 'amount' => ['value' => 100, 'currency' => 'CZK'],
            'creditDebitIndicator' => 'CRDT', 'bookingDate' => ['date' => '2026-01-02T00:00:00Z'],
            'entryDetails' => ['transactionDetails' => ['remittanceInformation' => ['unstructured' => 'SYNTHETIC',
                'structured' => ['creditorReferenceInformation' => ['reference' => ['VS:123', 'KS:0308']]]]]]];
    }

    private function parse(array $rows): array
    {
        return (new CsasTransactionParser())->parse($rows, 'CZ7508000000001000000005', 'CZK', '2026-01-01', '2026-01-31');
    }

    public function testBookedTransactionsAreAuthoritativeAndInfoIsExcluded(): void
    {
        $rows = $this->parse([$this->row(), ['status' => 'INFO']]);
        self::assertCount(1, $rows['transactions']);
        self::assertSame('2026-01-02', $rows['transactions'][0]['posted_at']);
        self::assertEquals(100, $rows['transactions'][0]['amount']);
        self::assertSame('123', $rows['transactions'][0]['variable_symbol']);
        self::assertNull($rows['header']['curr_balance']);
        self::assertSame($rows['transactions'][0]['bank_ref'], $this->parse([$this->row()])['transactions'][0]['bank_ref']);
    }

    public function testDebitAndEmptyAccount(): void
    {
        $row = $this->row();
        $row['creditDebitIndicator'] = 'DBIT';
        self::assertEquals(-100, $this->parse([$row])['transactions'][0]['amount']);
        self::assertSame([], $this->parse([])['transactions']);
    }

    public function testBookedZeroRowDoesNotBlockImportOfRealMovements(): void
    {
        $zero = $this->row();
        $zero['amount']['value'] = '0.00';
        self::assertSame([], $this->parse([$zero])['transactions']);

        $positive = $this->row();
        $negative = $this->row();
        $negative['entryReference'] = 'synthetic-debit';
        $negative['creditDebitIndicator'] = 'DBIT';
        $result = $this->parse([$zero, $positive, $negative]);
        self::assertEquals([100, -100], array_column($result['transactions'], 'amount'));
    }

    public function testRejectsWrongCurrency(): void
    {
        $row = $this->row();
        $row['amount']['currency'] = 'EUR';
        $this->expectException(BankConnectorException::class);
        $this->parse([$row]);
    }

    public function testRejectsDuplicateStableReferences(): void
    {
        $this->expectException(BankConnectorException::class);
        $this->parse([$this->row(), $this->row()]);
    }

    public function testInstructedForeignAmountOfCardPaymentIsKeptAsOriginal(): void
    {
        $row = $this->row();
        $row['creditDebitIndicator'] = 'DBIT';
        $row['amount'] = ['value' => 133.03, 'currency' => 'CZK'];
        $row['entryDetails']['transactionDetails']['amountDetails'] = [
            'instructedAmount' => ['amount' => ['value' => 5.81, 'currency' => 'USD']],
            'counterValueAmount' => ['amount' => ['value' => 133.03, 'currency' => 'CZK'],
                'currencyExchange' => ['sourceCurrency' => 'USD', 'targetCurrency' => 'CZK', 'exchangeRate' => 22.8967]],
        ];
        $tx = $this->parse([$row])['transactions'][0];
        self::assertEqualsWithDelta(-133.03, $tx['amount'], 0.001);
        self::assertEqualsWithDelta(-5.81, $tx['original_amount'], 0.001);
        self::assertSame('USD', $tx['original_currency']);
    }

    public function testInstructedAmountInAccountCurrencyOrUnreadableIsIgnored(): void
    {
        $row = $this->row();
        $row['entryDetails']['transactionDetails']['amountDetails'] = ['instructedAmount' => ['amount' => ['value' => 100, 'currency' => 'CZK']]];
        self::assertArrayNotHasKey('original_amount', $this->parse([$row])['transactions'][0]);

        $row['entryDetails']['transactionDetails']['amountDetails'] = ['instructedAmount' => ['amount' => ['value' => 'n/a', 'currency' => 'EUR']]];
        $tx = $this->parse([$row])['transactions'][0];
        self::assertArrayNotHasKey('original_amount', $tx);
        self::assertEquals(100, $tx['amount']);

        $row['entryDetails']['transactionDetails']['amountDetails'] = ['instructedAmount' => ['amount' => ['value' => '4.10', 'currency' => 'EUR']]];
        $tx = $this->parse([$row])['transactions'][0];
        self::assertEqualsWithDelta(4.10, $tx['original_amount'], 0.001);
        self::assertSame('EUR', $tx['original_currency']);
    }
}
