<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Unit\Nonprofit;

use MyInvoice\Service\Nonprofit\Capital\CapitalException;
use MyInvoice\Service\Nonprofit\Capital\CapitalPolicy;
use MyInvoice\Service\Nonprofit\Funding\FundingPolicy;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Kód účtu je v osnově jedinečný bez ohledu na velikost písmen, podmínka zdroje ji proto také nerozlišuje. */
final class FundingAccountCaseTest extends TestCase
{
    #[TestWith(['518.A', '518.a1', true])]
    #[TestWith(['518.a', '518.A1', true])]
    #[TestWith(['518.B', '518.a1', false])]
    #[TestWith(['518.A1', '518.a', false])]
    public function testAnalyticAccountMatchesWithoutLetterCase(string $prefix, string $code, bool $eligible): void
    {
        $policy = ['account_prefixes' => [$prefix], 'activity_kind_ids' => [1], 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31'];
        $cost = ['kind' => 'expense', 'side' => 'debit', 'amount_cents' => 100, 'account_code' => $code, 'activity_kind_id' => 1, 'date' => '2026-06-01'];
        foreach ([FundingPolicy::assertCost(...), CapitalPolicy::assertCost(...)] as $assert) {
            try {
                $assert($policy, $cost);
                $passed = true;
            } catch (CapitalException|NonprofitTaxAssessmentException) {
                $passed = false;
            }
            self::assertSame($eligible, $passed);
        }
    }
}
