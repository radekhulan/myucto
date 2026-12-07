<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting\Reports;

use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Accounting\Reports\StatementNotesService;
use PHPUnit\Framework\TestCase;

/**
 * Schválení závěrky selhalo na nesouladu čistého obratu mezi druhovým a účelovým členěním
 * s hláškou „ověřte nastavení" bez účtů, přestože je výjimka nese v kontextu.
 */
final class StatementNotesCategoryHintTest extends TestCase
{
    private function hint(\Throwable $e): string
    {
        return (new \ReflectionMethod(StatementNotesService::class, 'conflictingAccountsHint'))->invoke(null, $e);
    }

    public function testConflictingAccountsAreNamed(): void
    {
        $inner = new ReportException('net_turnover_membership_conflict', 'Čistý obrat nelze určit.', context: ['accounts' => [
            ['account_code' => '641', 'account_id' => 1, 'name' => 'Tržby z prodeje majetku', 'issues' => ['turnover_only_nature']],
            ['account_code' => '662', 'account_id' => 2, 'name' => 'Úroky', 'issues' => ['turnover_only_nature']],
        ]]);

        self::assertSame(' Účty s rozdílem: 641, 662.', $this->hint(new \RuntimeException('obal', 0, $inner)));
    }

    public function testOtherErrorsGetNoHint(): void
    {
        self::assertSame('', $this->hint(new ReportException('statement_version_missing', 'Chybí verze.')));
        self::assertSame('', $this->hint(new \RuntimeException('jiná chyba')));
    }
}
