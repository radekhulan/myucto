<?php

declare(strict_types=1);
namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Service\Tax\Return\TaxReturnException;

final class NonprofitDppoClassificationBridge
{
    /**
     * Text zvláštní přílohy k ř. 62 podle řádku stornovaného zúčtování. XSD t_prilohy připouští 72 znaků a sestavení věty
     * připojí „ (částka Kč)“ (až 21 znaků): texty mají nejvýš 50 znaků.
     */
    public const REVERSAL_TEXTS = [
        101 => 'Storno zúčtování daru z fondu mimo předmět',
        109 => 'Storno zúčtování osvobozeného daru z fondu',
        140 => 'Storno zúčtování zdaněného daru z fondu',
    ];

    /** Text zvláštní přílohy k řádkům darů přes fond (nejvýš 50 znaků, viz výše). */
    public const APPENDIX_TEXTS = [
        30 => 'Neosvobozený dar přijatý na fond (§ 23/3/a/14)',
        140 => 'Zúčtování zdaněného daru z fondu (§ 23/4/d)',
    ];

    /**
     * Upozornění na storna daru přes fond z dřívějšího roku. Storno přijetí se do ř. 30 posuzovaného roku nepromítá:
     * přičtený dar (ř. 30) opravuje rok přijetí; osvobozený dar, dar mimo předmět daně nebo dar, z něhož se už čerpalo,
     * opravuje rok zúčtování (ř. 109, 101 a 140 tam pozbyly základ). Storno částky, která není příjmem, nic nemění.
     * Storno zúčtování se vyrovná záporně na řádku zúčtování (ř. 109, 101, 140) a zdaněný výnos z ročního testu činnosti
     * roku zúčtování zůstává ve výsledku hospodaření správně (shodu se zúčtováním hlídá strážce volby daru): upozornění nemá.
     *
     * @return list<string>
     */
    public static function priorPeriodWarnings(array $result):array
    {
        $added=$other=[];
        foreach($result['rows']??[] as $row){
            if(!is_array($row))continue;
            $line=(string)($row['line_id']??$row['id']??'');
            if(($row['kind']??null)==='receipt'&&($row['prior_period_reversal']??false)===true&&($row['decision']['title']??null)==='gift'){
                if(($row['classification']['method']??null)==='unbooked_addition')$added[]=$line;else $other[]=$line;
            }
        }
        $out=[];
        if($added!==[])$out[]='Storno přijetí daru na fond z dřívějšího roku (řádky deníku '.implode(', ',$added).') se do řádku 30 nepromítá. Opravte posouzení J6 a přiznání roku přijetí (dodatečné přiznání), případně i let, ve kterých se z daru čerpalo.';
        if($other!==[])$out[]='Storno přijetí osvobozeného daru nebo daru mimo předmět daně z dřívějšího roku (řádky deníku '.implode(', ',$other).') se do přiznání nepromítá. Čerpalo-li se z daru, opravte posouzení J6 a přiznání roku zúčtování (dodatečné přiznání).';
        return $out;
    }

    public function build(array $result,array $documentedLines=[]):array
    {
        if(($result['ruleset']??null)!==NonprofitTaxRules::VERSION||($result['scope']??null)!=='classification_bridge_before_general_adjustments'||!is_array($result['rows']??null))self::invalid();
        foreach($documentedLines as $documented)if(!is_array($documented))self::invalid();
        $lines=array_fill_keys([10,40,100,101,109,110,120],'0');$seen=[];$excluded='0';$costs='0';$details=[];$reversed=[];
        foreach($result['rows'] as $row){
            if(!is_array($row))self::invalid();$id=$row['id']??null;if(!is_string($id)||$id===''||isset($seen[$id]))self::invalid();$seen[$id]=true;
            $amount=self::cents($row['amount_cents']??null);$adjustment=self::cents($row['adjustment_cents']??null);
            // Přijetí na fond je mimo VH: neosvobozený dar se přičte na ř. 30 (§ 23 odst. 3 písm. a) bod 14).
            // Řádky 30 a 140 vznikají jen u darů přes fond, aby se otisk mostu ostatních přiznání neměnil.
            // Úbytek fondu je mimo VH a do přiznání se nepromítá.
            if(($row['kind']??null)==='fund_decrease'){
                if($adjustment!=='0'||($row['classification']['regime']??null)!=='out_of_scope'||($row['classification']['method']??null)!=='none')self::invalid();
                $details[]=['source_id'=>$id,'line'=>null,'amount_cents'=>(int)$amount];continue;
            }
            if(($row['kind']??null)==='receipt'){
                if($adjustment!=='0')self::invalid();
                $line=($row['classification']['regime']??null)==='subject'&&($row['classification']['method']??null)==='unbooked_addition'&&($row['prior_period_reversal']??false)!==true?30:null;if($line===30)$lines[30]=bcadd($lines[30]??'0',$amount,0);
                $details[]=['source_id'=>$id,'line'=>$line,'amount_cents'=>(int)$amount];continue;
            }
            if(($row['kind']??null)==='expense'){
                $deductible=self::cents($row['deductible_cents']??null);if(bcsub($amount,$deductible,0)!==$adjustment)self::invalid();
                $lines[10]=bcsub($lines[10],$amount,0);$lines[40]=bcadd($lines[40],$adjustment,0);$costs=bcadd($costs,$adjustment,0);$line=40;
            }elseif(($row['kind']??null)==='revenue'){
                $lines[10]=bcadd($lines[10],$amount,0);$line=$this->revenueLine($row,$documentedLines[$id]??null);
                $expected=$line===null?'0':bcsub('0',$amount,0);if($adjustment!==$expected)self::invalid();
                if($line!==null){$lines[$line]=bcadd($lines[$line]??'0',$amount,0);$excluded=bcadd($excluded,$amount,0);}
                if($line!==null&&($row['fund_release']['prior_period_reversal']??false)===true)$reversed[$line]=bcadd($reversed[$line]??'0',$amount,0);
            }else self::invalid();
            $details[]=['source_id'=>$id,'line'=>$line,'amount_cents'=>(int)($line===40?$adjustment:$amount)];
        }
        if(array_diff_key($documentedLines,$seen)!==[])self::invalid();
        // Storno zúčtování z dřívějšího roku vyrovnává řádek zúčtování záporně. Převýší-li zúčtování tohoto roku, záporný
        // řádek podat nelze (pokyny k DPPO: ř. 20 až 170 nemohou být záporné): přebytek zvýší výsledek hospodaření
        // na ř. 62 (ostatní případy zvýšení) se zvláštní přílohou. Základ daně se tím nemění.
        $line62=[];
        // Přesouvá se jen část vzniklá stornem; jiný záporný výnos na řádku zůstává (jeho text by příloha neuvedla). Na ř. 140
        // je jiný záporný výnos jen ruční protizápis bez storna: ten dál odmítne pojistka níže (opravuje se stornem).
        foreach($reversed as $fundLine=>$reversal)if(bccomp($lines[$fundLine],'0',0)<0){
            $excess=bcsub('0',$lines[$fundLine],0);$storno=bcsub('0',$reversal,0);if(bccomp($excess,$storno,0)>0)$excess=$storno;
            if(bccomp($excess,'0',0)<=0)continue;
            $lines[$fundLine]=bcadd($lines[$fundLine],$excess,0);$lines[62]=bcadd($lines[62]??'0',$excess,0);
            $line62[]=['line'=>$fundLine,'amount_cents'=>(int)$excess,'text'=>self::REVERSAL_TEXTS[$fundLine]];
        }
        // Storno přijetí z dřívějšího roku se na ř. 30 nepromítá; záporný součet zbývá jen u ruční opravy bez vazby
        // na stornovaný zápis, kterou most zařadit neumí.
        foreach([30,140] as $fundLine)if(bccomp($lines[$fundLine]??'0','0',0)<0)throw new TaxReturnException('nonprofit_dppo_bridge_invalid','Oprava daru přes fond vede k záporné částce na řádku '.$fundLine.'. Opravte ji stornem původního zápisu, nebo posuďte a přiznání sestavte mimo aplikaci.',422);
        foreach(['accounting_result_cents'=>$lines[10],'excluded_revenue_cents'=>$excluded,'cost_addbacks_cents'=>$costs,'assessed_result_cents'=>bcadd(bcsub($lines[10],$excluded,0),$costs,0)] as $key=>$value)if(self::cents($result[$key]??null)!==$value)self::invalid();
        foreach($lines as &$amount)$amount=(int)self::cents($this->integer($amount));unset($amount);
        // Zvláštní příloha k ř. 30 a 140 (pokyny k DPPO je chtějí rozvést) z darů přes fond; klíče jen při výskytu,
        // aby se otisk mostu ostatních přiznání neměnil.
        $appendix=[];
        foreach([30,140] as $fundLine)if(($lines[$fundLine]??0)>0)$appendix[]=['line'=>$fundLine,'amount_cents'=>$lines[$fundLine],'text'=>self::APPENDIX_TEXTS[$fundLine]];
        return ['line_cents'=>$lines,'source_lines'=>$details,'external_adjustments'=>$result['external_adjustments']??[],'scope'=>'classification_only','general_adjustments_included'=>false]
            +($line62===[]?[]:['line62_items'=>$line62])+($appendix===[]?[]:['appendix_items'=>$appendix]);
    }

    /**
     * Doložené řádky, které k posouzení nepatří: řádek zmizel, nebo ho posouzení zařadilo jinam.
     *
     * @return array<string,TaxReturnException>
     */
    public function invalidDocumentedLines(array $rows,array $documentedLines):array
    {
        $byId=array_column($rows,null,'id');$out=[];
        foreach($documentedLines as $id=>$documented){
            try{
                $row=$byId[$id]??null;if(!is_array($documented)||!is_array($row))self::invalid();
                if(($row['kind']??null)==='revenue')$this->revenueLine($row,$documented);
            }catch(TaxReturnException $e){$out[(string)$id]=$e;}
        }
        return $out;
    }

    private function revenueLine(array $row,?array $documented):?int
    {
        $classification=$row['classification']??[];$regime=$classification['regime']??null;$method=$classification['method']??null;$basis=$classification['legal_basis']??'';if(!is_string($basis))self::invalid();
        if($regime==='subject'&&$method==='return')$line=null;
        elseif($regime==='subject'&&$method==='final_withholding')$line=120;
        elseif($regime==='subject'&&$method==='already_taxed')$line=140;
        elseif($regime==='exempt'&&$method==='none'&&str_starts_with($basis,'zdp_19b_'))$line=109;
        elseif($regime==='exempt'&&$method==='none'&&str_starts_with($basis,'zdp_19_'))$line=110;
        elseif($regime==='out_of_scope'&&$method==='none'&&str_starts_with($basis,'zdp_18a_'))$line=101;
        elseif($regime==='out_of_scope'&&$method==='none'&&str_starts_with($basis,'zdp_18_2f_'))$line=100;
        else{
            if($documented===null||!in_array($documented['line']??null,$regime==='exempt'?[109,110]:($regime==='out_of_scope'?[100,101]:[]),true)||$method!=='none')self::invalid();
            NonprofitTaxRules::evidence($documented['evidence']??null);return$documented['line'];
        }
        if($documented!==null&&($documented['line']??null)!==$line)self::invalid();
        return$line;
    }

    private function integer(string $amount):int
    {
        if(bccomp($amount,'9999999999999900',0)>0||bccomp($amount,'-9999999999999900',0)<0)self::invalid();return(int)$amount;
    }

    private static function cents(mixed $amount):string
    {
        if(!is_int($amount)||$amount>9999999999999900||$amount< -9999999999999900)self::invalid();return(string)$amount;
    }

    private static function invalid():never
    {throw new TaxReturnException('nonprofit_dppo_bridge_invalid','Daňový můstek vyžaduje úplné a vzájemně shodné posouzení zdrojových řádků a jejich řádků přiznání.',422);}
}
