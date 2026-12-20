<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Report;

use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Příznak opravy `zdph_44` (ONP) z klasifikace v podobě platné pro rok a oddíl KH.
 * XSD DPHKH1: od období 2027 A.4 zná N/P/A/L/F/S a B.2 N/P/A/L/S; KH za dřívější období
 * smí nést jen N/P/A.
 */
final class KontrolniHlaseniBadDebtCodeTest extends TestCase
{
    /** @return iterable<string, array{?string, int, bool, string}> */
    public static function cases(): iterable
    {
        foreach (['N', 'P', 'L', 'F', 'S'] as $code) {
            yield "A.4 2027 {$code}" => [$code, 2027, true, $code];
        }
        yield 'B.2 2027 L' => ['L', 2027, false, 'L'];
        yield 'B.2 2027 S' => ['S', 2027, false, 'S'];
        yield 'B.2 2027 F neexistuje → P' => ['F', 2027, false, 'P'];
        yield 'A.4 2026 S → P' => ['S', 2026, true, 'P'];
        yield 'A.4 2026 F → P' => ['F', 2026, true, 'P'];
        yield 'A.4 2026 L → N' => ['L', 2026, true, 'N'];
        yield 'A.4 2026 P' => ['P', 2026, true, 'P'];
        yield 'B.2 2026 S → P' => ['S', 2026, false, 'P'];
        yield 'B.2 2026 L → N' => ['L', 2026, false, 'N'];
        yield 'B.2 2026 F → P' => ['F', 2026, false, 'P'];
        yield 'legacy A beze změny' => ['A', 2026, true, 'A'];
        yield 'prázdné → N' => [null, 2027, true, 'N'];
    }

    #[DataProvider('cases')]
    public function testCodeIsValidForKhYearAndSection(?string $code, int $year, bool $sale, string $expected): void
    {
        self::assertSame($expected, KontrolniHlaseniBuilder::khBadDebtCode($code, $year, $sale));
    }

    /** Automatické opravy § 46 a § 74b převádějí stejným pravidlem. */
    public function testAutomaticCorrectionCodesFollowSameRule(): void
    {
        self::assertSame('S', KontrolniHlaseniBuilder::section46CorrectionCode(2027, 'small_receivable'));
        self::assertSame('P', KontrolniHlaseniBuilder::section46CorrectionCode(2026, 'small_receivable'));
        self::assertSame('P', KontrolniHlaseniBuilder::section46CorrectionCode(2027, 'insolvency'));
        self::assertSame('S', KontrolniHlaseniBuilder::section74bCorrectionCode(2027));
        self::assertSame('P', KontrolniHlaseniBuilder::section74bCorrectionCode(2026));
    }
}
