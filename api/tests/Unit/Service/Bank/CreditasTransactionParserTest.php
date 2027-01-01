<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank;

use MyInvoice\Service\Bank\CreditasTransactionParser;
use PHPUnit\Framework\TestCase;

final class CreditasTransactionParserTest extends TestCase
{
    public function testStatementNumberFitsBankStatementStorage(): void
    {
        $parsed = (new CreditasTransactionParser())->parse([], '1000000005', '2026-09-07');
        self::assertLessThanOrEqual(20, strlen($parsed['header']['statement_number']));
    }

    public function testMapsTransactionsToStatementImporterShapeAndPreservesRawMetadata(): void
    {
        $longId = str_repeat('x', 41);
        $raw = [
            'transactionId' => $longId,
            'category' => 'DOMESTIC',
            'type' => 'DEBIT',
            'code' => '76',
            'amount' => ['value' => '123.45', 'currency' => 'CZK'],
            'effectiveDate' => '2026-09-06',
            'variableSymbol' => '202600001',
            'constantSymbol' => '308',
            'specificSymbol' => '7',
            'remittanceInfo' => 'Synthetic invoice',
            'partnerAccount' => ['number' => '2000000018', 'bankCode' => '0100', 'partnerName' => 'Synthetic Partner'],
            'rawExtension' => ['preserved' => true],
        ];

        $parsed = (new CreditasTransactionParser())->parse([$raw], '1000000005', '2026-09-07');

        self::assertSame('1000000005', $parsed['header']['account_number']);
        self::assertNull($parsed['header']['prev_balance']);
        self::assertNull($parsed['header']['curr_balance']);
        self::assertSame(123.45, $parsed['header']['debit_total']);
        self::assertSame(-123.45, $parsed['transactions'][0]['amount']);
        self::assertSame('creditas:' . substr(hash('sha256', $longId), 0, 32), $parsed['transactions'][0]['bank_ref']);
        self::assertSame($raw, $parsed['transactions'][0]['metadata']);
        self::assertSame('Synthetic invoice', $parsed['transactions'][0]['description']);
    }

    /** Úrok nese v effectiveDate datum valuty, den zaúčtování je v druhém datu (i s příponou Z). */
    public function testInterestUsesBookingDateAndHasDescription(): void
    {
        $raw = [
            'transactionId' => 'TX-INTEREST', 'category' => 'OTHER', 'type' => 'CREDIT', 'code' => 'UC2',
            'amount' => ['value' => '12.34', 'currency' => 'CZK'],
            'effectiveDate' => '2027-01-01', 'cardAuthorizationDate' => '2026-12-31Z',
        ];
        $parse = static fn (array $over): array => (new CreditasTransactionParser())->parse([$over + $raw], '1000000005', '2027-01-01')['transactions'][0];

        self::assertSame(['2026-12-31', 'Úrok'], [$parse([])['posted_at'], $parse([])['description']]);
        self::assertSame('2027-01-01', $parse(['cardAuthorizationDate' => '2027-01-01'])['posted_at']);
        self::assertSame('2027-01-01', $parse(['cardAuthorizationDate' => '2026-11-30'])['posted_at'], 'Vzdálené datum není den zaúčtování.');
        self::assertSame('Úrok z kreditního zůstatku', $parse(['remittanceInfo' => 'Úrok z kreditního zůstatku'])['description']);
        $card = $parse(['category' => 'CARD', 'code' => '205']);
        self::assertSame(['2027-01-01', null], [$card['posted_at'], $card['description']], 'Platba kartou si datum zaúčtování nechává.');
    }

    public function testKeepsShortBankReferenceAndAppliesCreditSign(): void
    {
        $raw = [
            'transactionId' => 'TX-1', 'type' => 'CREDIT',
            'amount' => ['value' => '-10.00', 'currency' => 'EUR'], 'effectiveDate' => '2026-09-06',
        ];
        $transaction = (new CreditasTransactionParser())->parse([$raw], 'CZ3022500000001000000005', '2026-09-07')['transactions'][0];
        self::assertSame('TX-1', $transaction['bank_ref']);
        self::assertSame(10.0, $transaction['amount']);
        self::assertSame('EUR', $transaction['currency']);
    }

    public function testKeepsOriginalCardAmountOnlyInOtherCurrency(): void
    {
        $base = [
            'transactionId' => 'TX-CARD', 'category' => 'CARD', 'type' => 'DEBIT',
            'amount' => ['value' => '22.41', 'currency' => 'EUR'], 'effectiveDate' => '2026-09-06',
        ];
        $foreign = (new CreditasTransactionParser())->parse(
            [$base + ['originalAmount' => ['value' => '25', 'currency' => 'USD']]], '1000000005', '2026-09-07',
        )['transactions'][0];
        self::assertSame(-25.0, $foreign['original_amount']);
        self::assertSame('USD', $foreign['original_currency']);

        $same = (new CreditasTransactionParser())->parse(
            [$base + ['originalAmount' => ['value' => '22.41', 'currency' => 'EUR']]], '1000000005', '2026-09-07',
        )['transactions'][0];
        self::assertArrayNotHasKey('original_amount', $same);
        self::assertArrayNotHasKey('original_currency', $same);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidAmountProvider(): iterable
    {
        yield 'non-zero third decimal' => ['1.001'];
        yield 'DB decimal overflow' => ['1000000000000.00'];
        yield 'zero integer' => ['0'];
        yield 'zero decimal' => ['0.00000000'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidAmountProvider')]
    public function testRejectsAmountsThatCannotBePersistedExactly(string $amount): void
    {
        $raw = [
            'transactionId' => 'TX-invalid', 'type' => 'CREDIT',
            'amount' => ['value' => $amount, 'currency' => 'CZK'], 'effectiveDate' => '2026-09-06',
        ];
        $this->expectException(\InvalidArgumentException::class);
        (new CreditasTransactionParser())->parse([$raw], '1000000005', '2026-09-07');
    }

    public function testAcceptsTrailingZeroPrecisionWithoutRounding(): void
    {
        $raw = [
            'transactionId' => 'TX-trailing', 'type' => 'DEBIT',
            'amount' => ['value' => '123.45000000', 'currency' => 'CZK'], 'effectiveDate' => '2026-09-06',
        ];
        $transaction = (new CreditasTransactionParser())->parse([$raw], '1000000005', '2026-09-07')['transactions'][0];
        self::assertSame(-123.45, $transaction['amount']);
    }
}
