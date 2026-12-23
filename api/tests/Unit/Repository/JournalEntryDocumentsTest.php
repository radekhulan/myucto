<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\JournalEntryDocuments;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class JournalEntryDocumentsTest extends TestCase
{
    /** Dotaz do historie neverzované tabulky skončí na MariaDB chybou 4124. */
    #[TestWith(['BASE TABLE', 0])]
    #[TestWith(['SYSTEM VERSIONED', 1])]
    public function testHistoryIsReadOnlyFromVersionedJournal(string $tableType, int $expected): void
    {
        $type = $this->createStub(PDOStatement::class);
        $type->method('fetchColumn')->willReturn($tableType);
        $empty = $this->createStub(PDOStatement::class);
        $empty->method('fetchAll')->willReturn([]);
        $history = 0;
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($type);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use ($empty, &$history): PDOStatement {
            $history += (int) str_contains($sql, 'FOR SYSTEM_TIME');
            return $empty;
        });
        $db = $this->createStub(Connection::class);
        $db->method('pdo')->willReturn($pdo);

        self::assertSame([], (new JournalEntryDocuments($db))->owners(1, [5 => ['source_type' => 'invoice', 'source_id' => null]]));
        self::assertSame($expected, $history);
    }
}
