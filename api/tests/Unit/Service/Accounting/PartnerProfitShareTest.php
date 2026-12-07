<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Accounting;

use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingSteps;
use MyInvoice\Service\Accounting\Closing\PartnerProfitShare;
use MyInvoice\Service\Tax\Return\PartnershipTaxShare;
use PHPUnit\Framework\TestCase;

final class PartnerProfitShareTest extends TestCase
{
    public function testGeneralPartnershipTransfersWholeResultAfterTax(): void
    {
        $total = PartnerProfitShare::transferTotal(PartnershipTaxShare::VOS, 1200.0, 1000.0, ['general_partner_share_pct' => 30]);
        self::assertSame(1000.0, $total['amount']);
        self::assertSame('after_tax', $total['basis']);
        self::assertSame(-750.5, PartnerProfitShare::transferTotal(PartnershipTaxShare::VOS, -750.5, -750.5, [])['amount']);
    }

    public function testLimitedPartnershipUsesTaxReturnShareOfResultBeforeTax(): void
    {
        $total = PartnerProfitShare::transferTotal(PartnershipTaxShare::KS, 10000.0, 9000.0, ['general_partner_share_pct' => 40]);
        self::assertSame(4000.0, $total['amount']);
        self::assertTrue($total['share_explicit']);
        self::assertSame('before_tax', $total['basis']);

        $statutory = PartnerProfitShare::transferTotal(PartnershipTaxShare::KS, -333.33, -333.33, []);
        self::assertSame(-166.67, $statutory['amount']);
        self::assertFalse($statutory['share_explicit']);
    }

    public function testSplitKeepsCentsExactAndEqualWithoutShares(): void
    {
        $split = PartnerProfitShare::split(100.0, PartnerProfitShare::normalizePartners([['name' => 'A'], ['name' => 'B'], ['name' => 'C']]));
        self::assertTrue($split['equal_split']);
        self::assertSame([33.34, 33.33, 33.33], array_column($split['rows'], 'amount'));

        $loss = PartnerProfitShare::split(-0.05, PartnerProfitShare::normalizePartners([['name' => 'A', 'share_pct' => 50], ['name' => 'B', 'share_pct' => 50]]));
        self::assertFalse($loss['equal_split']);
        self::assertSame(-0.05, round(array_sum(array_column($loss['rows'], 'amount')), 2));
        self::assertSame([-0.03, -0.02], array_column($loss['rows'], 'amount'));

        $shares = PartnerProfitShare::split(1000.0, PartnerProfitShare::normalizePartners([['name' => 'A', 'share_pct' => '66.6667'], ['name' => 'B', 'share_pct' => 33.3333]]));
        self::assertSame(1000.0, round(array_sum(array_column($shares['rows'], 'amount')), 2));
    }

    public function testNormalizeRejectsInconsistentShares(): void
    {
        foreach ([
            'partner_share_pct_sum' => [['name' => 'A', 'share_pct' => 50], ['name' => 'B', 'share_pct' => 40]],
            'partner_share_pct_incomplete' => [['name' => 'A', 'share_pct' => 100], ['name' => 'B']],
            'partner_share_invalid_pct' => [['name' => 'A', 'share_pct' => 0]],
            'partner_share_duplicate' => [['name' => 'Novák'], ['name' => ' novák ']],
            'partner_share_name_required' => [['share_pct' => 100]],
        ] as $code => $partners) {
            try {
                PartnerProfitShare::normalizePartners($partners);
                self::fail('Očekávána chyba ' . $code);
            } catch (ClosingException $e) {
                self::assertSame($code, $e->errorCode);
            }
        }
        self::assertSame([], PartnerProfitShare::normalizePartners(null));
    }

    public function testStepIsOfferedOnlyToPartnershipsRightBeforeClosingBooks(): void
    {
        self::assertNotContains('partner_share', ClosingSteps::order(null));
        $order = ClosingSteps::order(null, true);
        self::assertSame(['stock', 'partner_share', 'close_books'], array_slice($order, array_search('stock', $order, true), 3));
        self::assertContains('partner_share', ClosingSteps::RUNNABLE);
    }
}
