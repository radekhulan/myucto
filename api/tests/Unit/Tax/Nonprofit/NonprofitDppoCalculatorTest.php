<?php

declare(strict_types=1);
namespace MyInvoice\Tests\Unit\Tax\Nonprofit;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoComputation;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoLegalRules;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoJ6Receipt;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoLossAppendix;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\TestCase;

final class NonprofitDppoCalculatorTest extends TestCase
{
    /** @param list<array{id:string,amount_cents:int,legal_basis:string}> $exempt osvobozené výnosy (ř. 109/110) */
    private function data(array $inputs=[],string $kind='narrow_vpp',int $income=80000000,int $expense=0,int $deductible=0,int $addback=0,array $exempt=[]):array
    {
        $profile=NonprofitDppoLegalRules::profile(['kind'=>$kind,'entity_type'=>$kind==='svj'?'svj':'association','main_activity_nonbusiness'=>true,'evidence'=>'Synthetic legal deed','legal_basis'=>'zdp_17a']);
        $rows=[['id'=>'income','kind'=>'revenue','amount_cents'=>$income,'adjustment_cents'=>0,'classification'=>['regime'=>'subject','method'=>'return','legal_basis'=>'zdp_18']]];
        $excluded=0;
        foreach($exempt as $row){$rows[]=['id'=>$row['id'],'kind'=>'revenue','amount_cents'=>$row['amount_cents'],'adjustment_cents'=>-$row['amount_cents'],'classification'=>['regime'=>'exempt','method'=>'none','legal_basis'=>$row['legal_basis']]];$excluded+=$row['amount_cents'];}
        if($expense!==0)$rows[]=['id'=>'expense','kind'=>'expense','amount_cents'=>$expense,'deductible_cents'=>$deductible,'adjustment_cents'=>$expense-$deductible,'classification'=>['regime'=>'subject','method'=>'cost','legal_basis'=>'zdp_24']];
        $result=['profile'=>$kind,'rows'=>$rows,'ruleset'=>NonprofitTaxRules::VERSION,'scope'=>'classification_bridge_before_general_adjustments','accounting_result_cents'=>$income+$excluded-$expense,'cost_addbacks_cents'=>$expense-$deductible,'excluded_revenue_cents'=>$excluded,'assessed_result_cents'=>$income-$deductible];
        $period=['id'=>1,'fiscal_year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31'];$inputHash=str_repeat('b',64);$assessment=['id'=>1,'status'=>'confirmed','ruleset'=>NonprofitTaxRules::VERSION,'period_id'=>1,'input_hash'=>$inputHash,'request_hash'=>str_repeat('c',64),'snapshot'=>['input_hash'=>$inputHash],'assessment'=>['profile'=>$kind],'result'=>$result];$receipt=NonprofitDppoJ6Receipt::capture($period,['input_hash'=>$inputHash],$assessment);$bridge=(new NonprofitDppoClassificationBridge())->build($result,$inputs['nonprofit']['documented_lines']??[]);
        $lossAppendix=DppoLossAppendix::build(1,'po',2026,$period,[],0,0,5);return ['accounting_decree'=>'504','vh'=>($income+$excluded-$expense)/100,'non_deductible_costs'=>999999,'depreciation'=>['tax'=>9999999,'accounting'=>1],'period'=>$period,'j6_receipt'=>$receipt,'loss_appendix'=>$lossAppendix,'source_manifest'=>['j6_receipt_hash'=>$receipt['receipt_hash'],'loss_appendix_hash'=>$lossAppendix['proof_hash']],'nonprofit'=>NonprofitDppoComputation::seal(['schema'=>NonprofitDppoLegalRules::VERSION,'legal_profile'=>['id'=>1,'record_hash'=>str_repeat('a',64),'profile'=>$profile],'assessment'=>['id'=>1,'result'=>$result,'input_hash'=>$inputHash],'j6_receipt'=>$receipt,'bridge'=>$bridge,'elections_hash'=>NonprofitTaxRules::hash($inputs['nonprofit']??[]),'adjustments'=>[],'unused_reduction_addback_kc'=>$addback])];
    }
    private function compute(array $inputs=[],string $kind='narrow_vpp',int $income=80000000,int $expense=0,int $deductible=0,int $addback=0,array $exempt=[]):array
    {return(new DppoReturnCalculator())->compute($this->data($inputs,$kind,$income,$expense,$deductible,$addback,$exempt),$inputs,TaxConstants::forYear(2026));}
    private function lines(array $r):array{return array_column($r['lines'],'value','line');}
    /** Položky přílohy se zaokrouhlí z průběžného součtu: dají stejnou částku jako řádek (zaokrouhlený ze součtu haléřů). */
    public function testAppendixItemsRoundToLineTotal():void
    {
        $method=new \ReflectionMethod(DppoReturnCalculator::class,'nonprofitItems');
        $items=$method->invoke(null,[['line'=>109,'text'=>'a','amount_cents'=>1050],['line'=>101,'text'=>'b','amount_cents'=>1050]],62);
        self::assertSame(\MyInvoice\Service\Tax\Return\TaxFormAmount::kc(21.00),array_sum(array_column($items,'amount')),'Ř. 62 ze storen dvou řádků.');
        $kc=\MyInvoice\Service\Tax\Return\TaxFormAmount::kc(10.50);
        $items=$method->invoke(null,[['line'=>30,'text'=>'a','amount_cents'=>1050],['line'=>140,'text'=>'b','amount_cents'=>1050]]);
        self::assertSame([$kc,$kc],array_column($items,'amount'),'Příloha k ř. 30 a 140: každý řádek zaokrouhlen zvlášť.');
    }
    /** Texty zvláštní přílohy se i s nejdelší částkou vejdou do 72 znaků atributu t_prilohy. */
    public function testAppendixTextsLeaveRoomForAmount():void
    {
        foreach([...NonprofitDppoClassificationBridge::REVERSAL_TEXTS,...NonprofitDppoClassificationBridge::NEGATIVE_TEXTS,NonprofitDppoClassificationBridge::NEGATIVE_REST_TEXT.'109',...NonprofitDppoClassificationBridge::APPENDIX_TEXTS,DppoReturnCalculator::UNUSED_REDUCTION_TEXT,
            ...array_values(DppoReturnCalculator::EXEMPT_APPENDIX_TEXTS),...DppoReturnCalculator::EXEMPT_DOCUMENTED_TEXTS] as $text){
            self::assertLessThanOrEqual(72,mb_strlen($text.' (999 999 999 999 Kč)'),$text);
        }
        foreach([...NonprofitDppoClassificationBridge::REVERSAL_TEXTS,...NonprofitDppoClassificationBridge::NEGATIVE_TEXTS,NonprofitDppoClassificationBridge::NEGATIVE_REST_TEXT.'109'] as $text)self::assertLessThanOrEqual(72,mb_strlen($text.' (999 999 999 999,99 Kč)'),$text);
    }
    /**
     * Pokyny k DPPO: věcnou náplň částek na ř. 109 a 110 je třeba rozvést na zvláštní příloze (zkušební EPO jinak hlásí
     * „Zvláštní příloha ř. 109/110 II. odd. není vyplněna"). Rozpis jde podle právního základu osvobození z posouzení J6,
     * ručně doložený základ dostane obecný text řádku; součet položek každého řádku se rovná řádku.
     */
    public function testExemptRevenueAppendixItemizesLines109And110():void
    {
        $exempt=[['id'=>'gift-a','amount_cents'=>1234550,'legal_basis'=>'zdp_19b_2b_1_3'],['id'=>'gift-b','amount_cents'=>500000,'legal_basis'=>'zdp_19b_2b_1_3'],
            ['id'=>'fee','amount_cents'=>300000,'legal_basis'=>'zdp_19_1a_2'],['id'=>'documented','amount_cents'=>200000,'legal_basis'=>'Synthetic documented exemption basis']];
        $inputs=['nonprofit'=>['documented_lines'=>['documented'=>['line'=>110,'evidence'=>'Synthetic documented exemption']]]];
        $r=$this->compute($inputs,exempt:$exempt);$l=$this->lines($r);
        self::assertSame(17346.0,$l[109]);self::assertSame(5000.0,$l[110]);
        self::assertSame([
            ['line'=>109,'text'=>DppoReturnCalculator::EXEMPT_APPENDIX_TEXTS['zdp_19b_2b_1_3'],'amount'=>17346.0],
            ['line'=>110,'text'=>DppoReturnCalculator::EXEMPT_APPENDIX_TEXTS['zdp_19_1a_2'],'amount'=>3000.0],
            ['line'=>110,'text'=>DppoReturnCalculator::EXEMPT_DOCUMENTED_TEXTS[110],'amount'=>2000.0],
        ],$r['manual_items_line_appendix']);
        self::assertSame([],$this->compute()['manual_items_line_appendix'],'Bez osvobozených příjmů příloha k ř. 109/110 nevzniká.');
    }
    /** Nesedí-li součet skupin na řádek (storno zúčtování přesunuté na ř. 62), příloha nese jednu položku s částkou řádku. */
    public function testExemptRevenueAppendixFallsBackToLineTotal():void
    {
        $method=new \ReflectionMethod(DppoReturnCalculator::class,'nonprofitExemptAppendix');
        $nonprofit=['line_cents'=>[109=>100000,110=>0],'assessment'=>['result'=>['rows'=>[['id'=>'a','classification'=>['legal_basis'=>'zdp_19b_2b_1_3']],['id'=>'b','classification'=>['legal_basis'=>'zdp_19b_2b_1_3']]]]],
            'bridge'=>['source_lines'=>[['source_id'=>'a','line'=>109,'amount_cents'=>300000],['source_id'=>'b','line'=>109,'amount_cents'=>-250000]]]];
        self::assertSame([['line'=>109,'text'=>'Příjmy osvobozené od daně (§19b)','amount_cents'=>100000]],$method->invoke(null,$nonprofit));
        $nonprofit['line_cents'][109]=50000;
        self::assertSame([['line'=>109,'text'=>DppoReturnCalculator::EXEMPT_APPENDIX_TEXTS['zdp_19b_2b_1_3'],'amount_cents'=>50000]],$method->invoke(null,$nonprofit),'Storno téhož základu se odečte ve skupině.');
    }
    /** Přičtené nevyužité snížení z dřívějších let (§ 20 odst. 7) jde na ř. 30 a pokyny k DPPO ho chtějí rozvést na zvláštní příloze. */
    public function testUnusedReductionAddbackHasLine30AppendixItem():void
    {
        $r=$this->compute(addback:5000);
        self::assertSame(5000.0,$this->lines($r)[30]);
        self::assertSame([['line'=>30,'text'=>DppoReturnCalculator::UNUSED_REDUCTION_TEXT,'amount'=>5000.0]],$r['manual_items_line_appendix']);
        self::assertSame([],$this->compute()['manual_items_line_appendix'],'Bez přičtení příloha k ř. 30 nevzniká.');
    }
    /** Položky téhož řádku jdou v příloze za sebou: přičtení k ř. 30 se zařadí za dar přes fond k ř. 30, před ř. 140. */
    public function testUnusedReductionAddbackFollowsOtherLine30Items():void
    {
        $method=new \ReflectionMethod(DppoReturnCalculator::class,'nonprofitAppendix');
        $items=$method->invoke(null,['bridge'=>['appendix_items'=>[['line'=>30,'text'=>'a','amount_cents'=>1050],['line'=>140,'text'=>'b','amount_cents'=>1050]]],'unused_reduction_addback_kc'=>5000]);
        self::assertSame([[30,'a'],[30,DppoReturnCalculator::UNUSED_REDUCTION_TEXT],[140,'b']],array_map(static fn(array $item):array=>[$item['line'],$item['text']],$items));
    }
    /**
     * Upozornění na chybějící přílohu jen u přiznání s přičtením, jehož XML nemá položku přičtení právě k ř. 30;
     * nečitelné XML se neoznačuje (o obsahu přílohy nic neříká).
     */
    public function testMissingUnusedReductionAppendixDetection():void
    {
        $with=['nonprofit'=>['unused_reduction_addback_kc'=>50000]];
        $row=static fn(int $line):string=>'<VetaR c_radku="'.$line.'" t_prilohy="'.DppoReturnCalculator::UNUSED_REDUCTION_TEXT.' (50 000 Kč)"/>';
        $xml=static fn(string $rows):string=>'<?xml version="1.0" encoding="UTF-8"?><Pisemnost><DPPDP9>'.$rows.'</DPPDP9></Pisemnost>';
        self::assertFalse(DppoReturnCalculator::missesUnusedReductionAppendix($with,$xml($row(30))));
        self::assertTrue(DppoReturnCalculator::missesUnusedReductionAppendix($with,$xml('')));
        self::assertTrue(DppoReturnCalculator::missesUnusedReductionAppendix($with,$xml($row(140))),'Položka přičtení k jinému řádku přílohu k ř. 30 nenahradí.');
        self::assertTrue(DppoReturnCalculator::missesUnusedReductionAppendix($with,$xml('<VetaR c_radku="30" t_prilohy="Jiná položka (10 Kč)"/>')),'Jiná položka k ř. 30 přičtení nenahradí.');
        self::assertFalse(DppoReturnCalculator::missesUnusedReductionAppendix(['nonprofit'=>['unused_reduction_addback_kc'=>0]],$xml('')),'Bez přičtení se příloha k ř. 30 nečeká.');
        self::assertFalse(DppoReturnCalculator::missesUnusedReductionAppendix([],$xml('')),'Ziskové přiznání přičtení nemá.');
        self::assertFalse(DppoReturnCalculator::missesUnusedReductionAppendix($with,'<nečitelné'),'Nečitelné XML se neoznačuje.');
        self::assertFalse(DppoReturnCalculator::missesUnusedReductionAppendix($with,''),'Prázdné XML se neoznačuje.');
    }
    public function test504UsesJ6ClassificationWithoutGeneric543OrDepreciationDoubleAddback():void
    {
        $r=$this->compute([],expense:30000000,deductible:10000000);$l=$this->lines($r);self::assertSame(500000.0,$l[10]);self::assertSame(200000.0,$l[40]);self::assertSame(0.0,$l[50]);self::assertSame(0.0,$l[150]);self::assertSame(700000.0,$l[200]);
    }
    public function testReductionFollowsAllSection34Deductions():void
    {
        $r=$this->compute(['loss_carryforward'=>200000,'rnd_deduction'=>100000,'education_deduction'=>100000,'nonprofit'=>['reduction_kc'=>300000,'reduction_evidence'=>'Synthetic election']]);$l=$this->lines($r);
        self::assertSame(400000.0,$l[250]);self::assertSame(300000.0,$l[251]);self::assertSame(100000.0,$l[270]);self::assertSame(21000.0,$r['tax']);self::assertSame(63000,$r['nonprofit']['saving']['saving_kc']);
    }
    public function testActualSavingHonoursCreditCappedAgainstBothTaxCalculations():void
    {
        $r=$this->compute(['disabled_employees_avg'=>1,'disabled_employees_severe_avg'=>0.5,'nonprofit'=>['reduction_kc'=>300000,'reduction_evidence'=>'Synthetic election']],income:30000000);self::assertSame(0.0,$r['tax']);self::assertSame(15000,$r['nonprofit']['saving']['saving_kc']);self::assertTrue($r['nonprofit']['filing_obligation']['required']);
    }
    public function testVppCannotClaimDonationDeduction():void
    {$this->expectException(TaxReturnException::class);$this->compute(['donations'=>10000]);}
    public function testSvjCannotClaimSection20Reduction():void
    {$this->expectException(TaxReturnException::class);$this->compute(['nonprofit'=>['reduction_kc'=>10000,'reduction_evidence'=>'Invalid election']],'svj');}
    public function testReductionAboveLimitRejectedInsteadOfClipped():void
    {$this->expectException(TaxReturnException::class);$this->compute(['nonprofit'=>['reduction_kc'=>300001,'reduction_evidence'=>'Overclaim']]);}
    public function testRawGenericManualAdjustmentCannotBypassNativeSourceProof():void
    {$this->expectException(TaxReturnException::class);$this->compute(['manual_increase_items'=>[['text'=>'Unproved tax adjustment','amount'=>50000]]]);}
    public function testChangedElectionRequiresNewProviderProof():void
    {$d=$this->data();$this->expectException(TaxReturnException::class);(new DppoReturnCalculator())->compute($d,['nonprofit'=>['reduction_kc'=>300000]],TaxConstants::forYear(2026));}
}
