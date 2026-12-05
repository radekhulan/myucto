<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank\Connector;

use MyInvoice\Service\Bank\Connector\InstructedAmount;
use PHPUnit\Framework\TestCase;

final class InstructedAmountTest extends TestCase
{
    public function testCbaAmountDetailsOfCsasMonetaAndAirBank(): void
    {
        $details = ['amountDetails' => [
            'instructedAmount' => ['amount' => ['value' => 4.05, 'currency' => 'EUR']],
            'counterValueAmount' => ['amount' => ['value' => 100.64, 'currency' => 'CZK']],
        ]];
        self::assertSame(['original_amount' => -4.05, 'original_currency' => 'EUR'], InstructedAmount::from('CZK', true, $details));
    }

    public function testFlatInstructedAmountOfRaiffeisenbank(): void
    {
        $details = ['instructedAmount' => ['value' => '120.6200', 'currency' => 'USD']];
        self::assertSame(['original_amount' => 120.62, 'original_currency' => 'USD'], InstructedAmount::from('CZK', false, [], $details));
    }

    public function testKbPlusInstructedOnTransaction(): void
    {
        $transaction = ['amount' => ['value' => 133.03, 'currency' => 'CZK'], 'instructed' => ['value' => 5.81, 'currency' => 'USD']];
        self::assertSame(['original_amount' => -5.81, 'original_currency' => 'USD'], InstructedAmount::from('CZK', true, $transaction));
    }

    public function testAccountCurrencyAndUnreadableValuesAreIgnored(): void
    {
        self::assertSame([], InstructedAmount::from('CZK', true, ['instructed' => ['value' => 100, 'currency' => 'CZK']]));
        self::assertSame([], InstructedAmount::from('CZK', true, ['instructed' => ['value' => 'n/a', 'currency' => 'EUR']]));
        self::assertSame([], InstructedAmount::from('CZK', true, ['instructed' => ['value' => 0, 'currency' => 'EUR']]));
        self::assertSame([], InstructedAmount::from('CZK', true, ['instructed' => 'EUR 5']));
        self::assertSame([], InstructedAmount::from('CZK', true));
    }
}
