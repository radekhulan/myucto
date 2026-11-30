<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Payment;

use MyInvoice\Service\Payroll\Payment\PayrollEmployeePaymentSymbol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PayrollEmployeePaymentSymbolTest extends TestCase
{
    /** @return iterable<string,array{?string,?string,?string}> */
    public static function validSymbols(): iterable
    {
        yield 'bez symbolu' => [null, null, null];
        yield 'pevný údaj s nulami' => ['000042', null, '000042'];
        yield 'samotné období' => ['{YYYY}{MM}', null, '202611'];
        yield 'doplnění osobního čísla' => ['{YY}{MM}{0,6:OSC}', '123', '2611000123'];
        yield 'zachování úvodních nul' => ['{OSC}', '00123', '00123'];
        yield 'delší číslo se nekrátí' => ['{0,2:OSC}', '00123', '00123'];
    }

    #[DataProvider('validSymbols')]
    public function testRendersSymbol(?string $template, ?string $number, ?string $expected): void
    {
        self::assertSame($expected, PayrollEmployeePaymentSymbol::render($template, '2026-11-01', $number));
    }

    /** @return iterable<string,array{string,?string}> */
    public static function invalidSymbols(): iterable
    {
        yield 'nepodporovaný token' => ['{COUNTER}', null];
        yield 'písmeno v šabloně' => ['123a', null];
        yield 'chybí osobní číslo' => ['{OSC}', null];
        yield 'nečíselné osobní číslo' => ['{OSC}', 'SYN-123'];
        yield 'překročení po dosazení čísla' => ['{YY}{MM}{0,6:OSC}', '1234567'];
        yield 'nepovolená šířka' => ['{0,11:OSC}', '1'];
    }

    #[DataProvider('invalidSymbols')]
    public function testRejectsInvalidSymbol(string $template, ?string $number): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PayrollEmployeePaymentSymbol::render($template, '2026-11-01', $number);
    }
}
