<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting\Closing;

use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\SecuritiesDebt504Policy;
use MyInvoice\Service\Accounting\Closing\SecuritiesDebt504Terms;
use PHPUnit\Framework\TestCase;

final class SecuritiesDebt504CouponDayCountTest extends TestCase
{
    private function period(string $from,string $to,string $dayCount,?int $frequency): array
    {
        $period=['from'=>$from,'to_exclusive'=>$to,'annual_rate_fraction'=>'0.04','day_count'=>$dayCount,'rounding'=>'half_away_from_zero_2_cumulative','terms_reference'=>'Synthetic prospectus'];
        if($frequency!==null)$period['frequency']=$frequency;
        return $period;
    }

    public function testLeapYearCouponPeriodPaysExactlyTheContractCouponUnderActAct(): void
    {
        $leap=$this->period('2027-07-01','2028-07-01','ACT/ACT-ICMA',1);
        self::assertSame('40000.00',SecuritiesDebt504Policy::coupon($leap,'1000000.00','2027-07-01','2028-07-01'));
        self::assertSame('20109.29',SecuritiesDebt504Policy::coupon($leap,'1000000.00','2027-07-01','2028-01-01'));
        self::assertSame('19890.71',SecuritiesDebt504Policy::coupon($leap,'1000000.00','2028-01-01','2028-07-01'));
        self::assertSame('40109.59',SecuritiesDebt504Policy::coupon($this->period('2027-07-01','2028-07-01','ACT/365F',null),'1000000.00','2027-07-01','2028-07-01'));
    }

    public function testSemiAnnualCouponIsHalfTheAnnualRate(): void
    {
        self::assertSame('20000.00',SecuritiesDebt504Policy::coupon($this->period('2026-01-01','2026-07-01','ACT/ACT-ICMA',2),'1000000.00','2026-01-01','2026-07-01'));
    }

    /** Kupón splatný koncem měsíce je pravidelný i mezi měsíci různé délky. */
    public function testMonthEndCouponPeriodsAreRegular(): void
    {
        foreach([['2026-12-31','2027-06-30',2,'20000.00'],['2026-03-31','2026-06-30',4,'10000.00'],['2026-08-31','2027-02-28',2,'20000.00'],
            ['2027-02-28','2027-08-31',2,'20000.00'],['2026-06-30','2026-12-31',2,'20000.00'],['2028-02-29','2029-02-28',1,'40000.00'],['2027-02-28','2027-08-30',2,'20000.00']] as [$from,$to,$frequency,$expected]){
            self::assertSame($expected,SecuritiesDebt504Policy::coupon($this->period($from,$to,'ACT/ACT-ICMA',$frequency),'1000000.00',$from,$to),$from.' '.$to);
        }
        foreach([['2026-12-31','2027-07-01'],['2026-12-30','2027-06-29'],['2026-06-15','2026-12-31'],['2026-12-31','2026-06-30']] as [$from,$to]){
            try{SecuritiesDebt504Policy::coupon($this->period($from,$to,'ACT/ACT-ICMA',2),'1000000.00',$from,$to);self::fail($from.' '.$to);}
            catch(\DomainException $e){self::assertContains($e->getMessage(),['debt_coupon_period_irregular','debt_coupon_period_invalid']);}
        }
    }

    public function testIrregularOrUndeclaredFrequencyNeedsReview(): void
    {
        foreach([[$this->period('2026-01-01','2026-08-01','ACT/ACT-ICMA',2),'debt_coupon_period_irregular'],[$this->period('2026-01-01','2027-01-01','ACT/ACT-ICMA',null),'debt_coupon_frequency_required'],[$this->period('2026-01-01','2027-01-01','ACT/365F',1),'debt_coupon_period_invalid']] as [$period,$code]){
            try{SecuritiesDebt504Policy::coupon($period,'1000000.00',$period['from'],$period['to_exclusive']);self::fail($code);}
            catch(\DomainException $e){self::assertSame($code,$e->getMessage());}
        }
    }

    /** Hranice kupónu, která není text, je chyba zadání, ne pád serveru. */
    public function testCouponBoundaryThatIsNotTextIsRefused(): void
    {
        $terms=['lot_reference'=>'SYN','instrument_identity'=>'SYN-ISSUER','contract_reference'=>'Synthetic contract','classification_reference'=>'Synthetic policy','debt_type'=>'coupon','classification'=>'trading',
            'acquired_on'=>'2026-01-01','maturity_on'=>'2027-01-01','nominal'=>'1000.00','clean_cost'=>'1000.00','acquired_interest'=>'0.00','clean_cost_czk'=>'1000.00','acquired_interest_czk'=>'0.00',
            'coupon_periods'=>[$this->period('2026-01-01','2027-01-01','ACT/365F',null)]];
        self::assertSame('0.00',SecuritiesDebt504Terms::normalize($terms)['acquired_interest']);
        foreach([['from'=>['2026-01-01']],['to_exclusive'=>20270101],['from'=>null]] as $bad){
            $broken=$terms;
            $broken['coupon_periods'][0]=$bad+$broken['coupon_periods'][0];
            try{SecuritiesDebt504Terms::normalize($broken);self::fail(json_encode($bad));}
            catch(ClosingException $e){self::assertSame('debt_coupon_period_invalid',$e->errorCode);}
        }
    }
}
