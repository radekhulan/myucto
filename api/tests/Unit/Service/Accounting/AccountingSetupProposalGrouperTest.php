<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Accounting;

use MyInvoice\Service\Accounting\Setup\AccountingSetupProposalGrouper;
use PHPUnit\Framework\TestCase;

final class AccountingSetupProposalGrouperTest extends TestCase
{
    public function testExpenseRulesAreGroupedByTargetAccountWithSafeSelection(): void
    {
        $groups = AccountingSetupProposalGrouper::group([
            self::proposal(1, 'expense_rule', ['target_account_code' => '518.100'], 5, true),
            self::proposal(2, 'expense_rule', ['target_account_code' => '518.100'], 3, true),
            self::proposal(3, 'expense_rule', ['target_account_code' => '501.900'], 2, false),
            self::proposal(4, 'expense_rule', ['target_account_code' => '501.900'], 9, true, 'rejected'),
        ], ['518.100' => 'Služby', '501.900' => 'Materiál']);

        self::assertSame(['expense_rule:501.900', 'expense_rule:518.100'], array_column($groups, 'key'));
        $services = $groups[1];
        self::assertSame([1, 2], $services['proposal_ids']);
        self::assertSame('Služby', $services['account_name']);
        self::assertTrue($services['all_safe']);
        self::assertSame('pending', $services['decision']);
        self::assertSame(8, $services['occurrence_count']);
        $material = $groups[0];
        self::assertFalse($material['all_safe']);
        self::assertSame([3], $material['pending_ids']);
        self::assertSame('mixed', $material['decision']);
    }

    public function testBankRuleGroupsByCounterAccountAndDataQualityStaysSeparate(): void
    {
        $groups = AccountingSetupProposalGrouper::group([
            self::proposal(1, 'bank_rule', ['direction' => 'outgoing', 'debit_account_code' => '518.990', 'credit_account_code' => '221']),
            self::proposal(2, 'bank_rule', ['direction' => 'incoming', 'debit_account_code' => '221', 'credit_account_code' => '602']),
            self::proposal(3, 'data_quality', []),
            self::proposal(4, 'data_quality', []),
            self::proposal(5, 'chart_account', ['account_code' => '518.100', 'parent_account_code' => '518']),
        ]);

        self::assertSame(
            ['chart_account:518', 'bank_rule:518.990', 'bank_rule:602', 'data_quality:3', 'data_quality:4'],
            array_column($groups, 'key'),
        );
    }

    /** @param array<string,mixed> $json */
    private static function proposal(int $id, string $type, array $json, int $occurrences = 1, bool $safe = false, string $decision = 'pending'): array
    {
        return [
            'id' => $id, 'proposal_type' => $type, 'proposal_json' => $json, 'evidence_json' => [],
            'occurrence_count' => $occurrences, 'affected_amount' => 100.0, 'confidence' => 0.9,
            'is_safe' => $safe, 'decision' => $decision,
        ];
    }
}
