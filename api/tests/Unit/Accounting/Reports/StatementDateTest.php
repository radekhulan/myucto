<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting\Reports;

use MyInvoice\Service\Accounting\Reports\StatementDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Výchozí den výkazu: uzavřené období vždy ke konci (i když se uzavřelo před koncem
 * roku), otevřené k dnešku, nejvýš ke konci období.
 */
final class StatementDateTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function cases(): array
    {
        return [
            'uzavřené před koncem roku' => ['closed', '2026-12-07', '2026-12-31'],
            'schválené před koncem roku' => ['approved', '2026-12-07', '2026-12-31'],
            'otevřené během roku' => ['open', '2026-12-07', '2026-12-07'],
            'otevřené po skončení roku' => ['open', '2027-02-15', '2026-12-31'],
            'uzavřené po skončení roku' => ['closed', '2027-02-15', '2026-12-31'],
        ];
    }

    #[DataProvider('cases')]
    public function testDefaultDate(string $status, string $today, string $expected): void
    {
        $period = ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => $status];

        self::assertSame($expected, StatementDate::defaultFor($period, $today));
    }
}
