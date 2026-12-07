<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Run;

use MyInvoice\Service\Payroll\Run\PayrollRunOverrideReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PayrollRunOverrideReasonTest extends TestCase
{
    public function testRealSentencePasses(): void
    {
        self::assertSame(
            'Zaměstnanec byl celý měsíc na neplaceném volnu.',
            PayrollRunOverrideReason::normalize(
                '  Zaměstnanec byl celý měsíc na neplaceném volnu.  ',
            ),
        );
    }

    public function testWhitespaceIsNormalized(): void
    {
        self::assertSame(
            'Nález je doložen písemným souhlasem zaměstnance.',
            PayrollRunOverrideReason::normalize(
                "Nález\tje  doložen\n\npísemným   souhlasem\r\nzaměstnance.",
            ),
        );
    }

    /** @return list<array{mixed,string}> */
    public static function hollowReasons(): array
    {
        return [
            'prázdné' => [' ', 'povinný'],
            'null' => [null, 'povinný'],
            'číslo místo textu' => [42, 'povinný'],
            'Unicode mezera' => ["\u{00a0}", 'povinný'],
        ];
    }

    #[DataProvider('hollowReasons')]
    public function testHollowReasonIsRefused(mixed $reason, string $expected): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($expected, '/') . '/u');
        PayrollRunOverrideReason::normalize($reason);
    }

    public function testSingleCharacterAndLongReasonPass(): void
    {
        foreach (['x', 'Ž', '0', str_repeat('ž', 520)] as $reason) {
            self::assertSame($reason, PayrollRunOverrideReason::normalize($reason));
        }
    }

    public function testOptionalReasonAcceptsBlankOrShortText(): void
    {
        self::assertNull(PayrollRunOverrideReason::normalizeOptional(null));
        self::assertNull(PayrollRunOverrideReason::normalizeOptional('   '));
        self::assertSame(
            'Doklad byl nakonec doložen, výjimka není potřeba.',
            PayrollRunOverrideReason::normalizeOptional(
                'Doklad byl nakonec doložen, výjimka není potřeba.',
            ),
        );

        self::assertSame('x', PayrollRunOverrideReason::normalizeOptional('x'));
    }
}
