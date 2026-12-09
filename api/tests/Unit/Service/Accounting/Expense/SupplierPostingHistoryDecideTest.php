<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Accounting\Expense;

use MyInvoice\Service\Accounting\Expense\SupplierPostingHistory;
use PHPUnit\Framework\TestCase;

final class SupplierPostingHistoryDecideTest extends TestCase
{
    public function testPredominantAccountOfRecentDocumentsWins(): void
    {
        $decision = SupplierPostingHistory::decide($this->docs('2026-11-01', ['518.003', '518.003', '518.003', '518.003', '501.100']), '2026-12-01');

        self::assertNotNull($decision);
        self::assertSame('518.003', $decision['account_code']);
        self::assertSame(4, $decision['hits']);
        self::assertSame(5, $decision['total']);
        self::assertTrue($decision['recent']);
    }

    public function testNoSuggestionBelowShareOrMinimumDocuments(): void
    {
        self::assertNull(SupplierPostingHistory::decide($this->docs('2026-11-01', ['518', '518', '518', '501', '501']), '2026-12-01'));
        self::assertNull(SupplierPostingHistory::decide($this->docs('2026-11-01', ['518', '518']), '2026-12-01'));
    }

    public function testOnlyLastTenDocumentsDecide(): void
    {
        $accounts = array_merge(array_fill(0, 10, '518.010'), array_fill(0, 20, '501.100'));
        $decision = SupplierPostingHistory::decide($this->docs('2026-11-01', $accounts), '2026-12-01');

        self::assertSame('518.010', $decision['account_code'] ?? null);
        self::assertSame(10, $decision['total'] ?? null);
    }

    public function testOldHistoryIsUsedOnlyWhenRecentHistoryIsTooShort(): void
    {
        $documents = array_merge(
            $this->docs('2026-10-01', ['501.100', '501.100', '501.100']),
            $this->docs('2020-01-01', ['518.200', '518.200', '518.200', '518.200']),
        );
        self::assertSame('501.100', SupplierPostingHistory::decide($documents, '2026-12-01')['account_code'] ?? null);

        $old = $this->docs('2020-01-01', ['518.200', '518.200', '518.200']);
        $decision = SupplierPostingHistory::decide($old, '2026-12-01');
        self::assertSame('518.200', $decision['account_code'] ?? null);
        self::assertFalse($decision['recent'] ?? true);
    }

    /** @param list<string> $accounts @return list<array{date:string,account_code:string}> */
    private function docs(string $from, array $accounts): array
    {
        $out = [];
        foreach ($accounts as $i => $account) {
            $out[] = ['date' => date('Y-m-d', strtotime($from . ' -' . $i . ' days')), 'account_code' => $account];
        }
        return $out;
    }
}
