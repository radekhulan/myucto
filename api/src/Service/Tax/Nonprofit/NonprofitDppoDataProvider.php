<?php

declare(strict_types=1);
namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Return\TaxReturnException;

final class NonprofitDppoDataProvider
{
    /** Uzamčené období potvrzené podle pravidel bez fondu, podklady dnes řádky fondu obsahují (J6RevisionRules::outdated). */
    private const string FUND_RULES_OUTDATED='Posouzení J6 tohoto uzamčeného období bylo potvrzeno podle pravidel, která neznala dary přes fond (účet 911). Účetní podklady roku takové řádky obsahují (přijetí na fond, jeho zúčtování nebo úbytek fondu), přiznání proto může přijetí daru (ř. 30) nebo vyloučení zúčtování (ř. 140) chybět. Posouzení uzamčeného období znovu potvrdit nelze; je-li to potřeba, opravu řešte dodatečným přiznáním.';

    /** Rozvaha 504 je přílohou přiznání a s výsledkem na 931 ji nelze sestavit (Statement504Builder). */
    private const string PENDING_RESULT='Výsledek hospodaření minulého roku je stále ve schvalovacím řízení (účet 931), proto nejde sestavit rozvahu, která je přílohou přiznání. Zapište Rozhodnutí o výsledku hospodaření v uzávěrce období, po převodu z vyhlášky 500 v detailu převodu.';

    public function __construct(private readonly Connection $db,private readonly NonprofitTaxSourceRepository $sources,
        private readonly NonprofitTaxAssessmentRepository $assessments,private readonly J6FundingCapacity $fundingCapacity,private readonly \MyInvoice\Service\Accounting\Reports\FinancialStatementService $statements,private readonly \MyInvoice\Service\Accounting\Reports\Statement504Service $statements504,
        private readonly NonprofitDppoAssessmentSource $assessmentSource) {}

    /**
     * @param (callable(string $step): void)|null $passed hlásí splněné kroky připravenosti
     *        (NonprofitDppoReadiness::STEPS); výpočet zůstává fail-fast a jinak se nemění
     * @param bool $keepNegativeLines podoba starších záznamů, viz NonprofitDppoClassificationBridge::keepsNegativeLines()
     */
    public function gather(int $supplier,int $fiscalYear,array $inputs=[],?callable $passed=null,?NonprofitDppoInputProblems $problems=null,bool $keepNegativeLines=false):array
    {
        return(new DimensionPeriodGuard($this->db))->transaction(function()use($supplier,$fiscalYear,$inputs,$passed,$problems,$keepNegativeLines):array{
            (new DimensionPeriodGuard($this->db))->lockPeriods($supplier);
            $period=(new AccountingPeriodRepository($this->db))->findByYear($supplier,$fiscalYear)??throw new TaxReturnException('nonprofit_dppo_period_required','DPPO 504 vyžaduje skutečné účetní období.',422);
            if($this->assessmentSource->currentIsPagedOnly($supplier,(int)$period['id'])){
                // Stránkované posouzení se ověří proti otisku podkladů (úplnost členění včetně);
                // legacy snímek, jehož historie financování stránkované revize neumí, se nestaví.
                $assessment=$this->assessmentSource->currentView($supplier,(int)$period['id']);
                $j6Receipt=NonprofitDppoJ6Receipt::capturePaged($period,$assessment,$assessment['graph_receipt_hash']);
                $legal=$assessment['snapshot']['legal_profile']??null;
                $accountingResult=(int)$assessment['result']['accounting_result_cents'];$ledgerHash=$assessment['input_hash'];
                if($passed!==null)$passed('sources');
            }else{
                // Za stránkovaně posouzeným obdobím legacy snímek sestavit nejde: důvod (podklady k opravě, chybějící
                // nebo starší posouzení) určí společná čtecí cesta výjimkou.
                if(NonprofitDppoAssessmentSource::pagedHistory($this->db,$supplier,(int)$period['id'],true))$this->assessmentSource->currentView($supplier,(int)$period['id']);
                $rules=$this->assessmentSource->currentRules($supplier,(int)$period['id']);
                $snapshot=$this->sources->snapshot($supplier,(int)$period['id'],true,$rules);
                // Zjištění jen podle dřívějších pravidel revize (alokace zrušená nebo zápis stornovaný v témže období) Zjištění podkladů neukáže:
                // podle platných pravidel jsou podklady úplné, zastaralo posouzení.
                $findings=J6SourceRules::withoutUnsupportedFund($snapshot['findings']);
                $today=$findings!==[]&&$rules!==J6SourceRules::LATEST?$this->sources->snapshot($supplier,(int)$period['id'],true)['findings']:null;
                $earlierOnly=$today!==null&&J6SourceRules::withoutUnsupportedFund($today)===[];
                // Podklady k opravě mají přednost: bez ní by nové potvrzení neprošlo.
                if(($findings!==[]&&!$earlierOnly)||$this->assessmentSource->fundSourcesIncomplete($supplier,(int)$period['id'],$today??$snapshot['findings']))throw NonprofitDppoAssessmentSource::sourcesIncomplete();
                // Řádky fondu (911) legacy posouzení neumí: potvrzení podle dřívějších pravidel v otevřeném období zastaralo.
                if(count($snapshot['findings'])!==count($findings)){
                    if(!$this->assessmentSource->hasConfirmed($supplier,(int)$period['id']))throw NonprofitDppoAssessmentSource::assessmentRequired();
                    throw new TaxReturnException('nonprofit_dppo_assessment_required','Účetní podklady obsahují řádky fondu (účet 911), které posouzení J6 tohoto období nezná. Potvrďte posouzení J6 období znovu. V uzavřeném období to jde až po jeho otevření; když už otevřít nejde, opravu řeší dodatečné přiznání připravené mimo tento výpočet.',422);
                }
                if($earlierOnly)throw new TaxReturnException('nonprofit_dppo_assessment_required','Posouzení J6 tohoto období bylo potvrzeno podle dřívějších pravidel a současným podkladům neodpovídá. Potvrďte posouzení J6 období znovu. V uzavřeném období to jde až po jeho otevření; když už otevřít nejde, opravu řeší dodatečné přiznání připravené mimo tento výpočet.',422);
                $legal=$snapshot['legal_profile']??null;
                $accountingResult=$snapshot['accounting_result_cents'];$ledgerHash=NonprofitTaxRules::hash($snapshot['ledger']);
            }
            if($legal===null)throw self::legalProfileRequired();
            if($passed!==null)$passed('legal_profile');
            if(isset($snapshot)){[$assessment,$j6Receipt]=$this->assessmentSource->current($supplier,$period,$snapshot);if($passed!==null)$passed('sources');}
            // Shoda podle postavení ve výsledku J6, ne podle J6LegalProfileMatch::confirmedConflict (pojistka uzávěrky):
            // je přísně silnější. Každý konflikt confirmedConflict znamená jiné postavení výsledku (modul SVJ bez
            // doloženého profilu svj sem nedojde, chybí profil), a navíc ruční posouzení (documented, i s převzatým
            // entity_kind) metodika DPPO 504 nepřijímá a skončí konfliktem, i když postavení dokládá.
            // Ruční posouzení má vlastní vysvětlení: postavení může profilu odpovídat, DPPO 504 ale ruční metodiku nepřevezme.
            if($assessment['result']['profile']==='documented')throw new TaxReturnException('nonprofit_dppo_profile_conflict','Posouzení J6 je ruční (doložená metoda mimo ověřenou metodiku); DPPO 504 ho nepřevezme, ani když postavení odpovídá právnímu profilu.',409);
            if($assessment['result']['profile']!==$legal['profile']['kind'])throw new TaxReturnException('nonprofit_dppo_profile_conflict','Posouzení J6 nesouhlasí s právním profilem období.',409);
            if($passed!==null)$passed('profile_match');
            // Tolerantní výpočet konceptu vynechá uložené volby, které posouzení nebo profil mezitím zneplatnily.
            if($problems!==null)$inputs=$problems->usable($assessment,$legal['profile'],fn(array $items):array=>$this->adjustments($supplier,$period,$assessment,$items));
            $elections=$inputs['nonprofit']??[];if(!is_array($elections))$this->invalid();
            $bridge=(new NonprofitDppoClassificationBridge())->build($assessment['result'],$elections['documented_lines']??[],$keepNegativeLines);
            $adjustments=$this->adjustments($supplier,$period,$assessment,$elections['adjustments']??[]);
            $savingDue=(new NonprofitTaxSavingsLedger($this->db))->due($supplier,(int)$period['id']);
            $context=NonprofitDppoComputation::seal(['schema'=>NonprofitDppoLegalRules::VERSION,'legal_profile'=>$legal,
                'assessment'=>['id'=>$assessment['id'],'period_id'=>$assessment['period_id'],'input_hash'=>$assessment['input_hash'],'request_hash'=>$assessment['request_hash'],'result'=>$assessment['result']],
                'j6_receipt'=>$j6Receipt,
                'bridge'=>$bridge,'adjustments'=>$adjustments,'unused_reduction_addback_kc'=>$savingDue['addback_kc'],'saving_due'=>$savingDue,
                'elections_hash'=>NonprofitTaxRules::hash($elections)]);
            $result=['accounting_decree'=>'504','period'=>['id'=>(int)$period['id'],'fiscal_year'=>$fiscalYear,'starts_on'=>$period['starts_on'],'ends_on'=>$period['ends_on']],
                'vh'=>$accountingResult/100,'non_deductible_costs'=>0.0,'depreciation'=>['tax'=>0.0,'accounting'=>0.0],
                'depreciation_by_group'=>['tangible'=>[],'intangible'=>0.0,'unclassified'=>0.0],
                'disposal_nondeductible_residual'=>0.0,'disposal_tax_increase'=>0.0,'disposal_tax_decrease'=>0.0,'disposal_decrease_groups'=>[],'disposals'=>[],
                'securities_cost_excess'=>0.0,'securities_sale'=>[],'closing_projection'=>null,'suggestions'=>['addbacks'=>[],'deductions'=>[]],
                'warnings'=>[...NonprofitDppoClassificationBridge::priorPeriodWarnings($assessment['result']),...($this->assessmentSource->rulesOutdated($supplier,(int)$period['id'])?[self::FUND_RULES_OUTDATED]:[])],'nonprofit'=>$context,'j6_receipt'=>$j6Receipt,
                'source_manifest'=>['accounting_decree'=>'504','period'=>['id'=>(int)$period['id'],'starts_on'=>$period['starts_on'],'ends_on'=>$period['ends_on']],
                    'legal_profile'=>$legal,'assessment_id'=>$assessment['id'],'input_hash'=>$assessment['input_hash'],'request_hash'=>$assessment['request_hash'],'j6_receipt_hash'=>$j6Receipt['receipt_hash'],'nonprofit_proof_hash'=>$context['proof_hash'],'saving_due'=>$savingDue,'adjustments'=>$adjustments]];
            $balance=self::statement(fn():array=>$this->statements->balanceSheet($supplier,(int)$period['id'],$period['ends_on'],'full'));
            $income=self::statement(fn():array=>$this->statements->incomeStatement($supplier,(int)$period['id'],$period['ends_on'],'full'));
            self::assertStatementResult($income,$accountingResult);
            $result['statements']=['balance_sheet'=>$balance,'income_statement'=>$income,'epo_rows'=>(new NonprofitDppoStatementRows())->build($balance,$income)];
            $result['source_manifest']['statements_hash']=NonprofitTaxRules::hash($result['statements']);
            $criteria=self::statement(fn():array=>$this->statements504->criteria($supplier,$period,$period['ends_on']));
            $result['net_turnover_annual_kc']=(int)\MyInvoice\Service\Tax\Return\TaxFormAmount::kc($criteria['net_turnover']);
            $result['source_manifest']['net_turnover']=['legal_basis'=>'zou_1d_5_2','annual_kc'=>$result['net_turnover_annual_kc'],'ledger_hash'=>$ledgerHash];
            NonprofitDppoComputation::validate($result,$inputs);if($passed!==null)$passed('return_data');return$result;
        });
    }

    /**
     * Výkaz, který nejde sestavit, je chyba podkladů přiznání, ne chyba serveru. Volající DPPO (připravenost,
     * přiznání, úspory, uzávěrka) znají jen TaxReturnException, proto se ReportException překládá na jednom místě.
     *
     * @param callable():array $build
     */
    private static function statement(callable $build):array
    {
        try{return$build();}
        catch(ReportException $e){
            $message=$e->errorCode==='statement_result_pending_approval_unresolved'?self::PENDING_RESULT:$e->getMessage();
            // Číslo účtu nese jen kontext výjimky; bez něj uživatel neví, který účet opravit.
            if(isset($e->context['account_code']))$message=rtrim($message,'.').': '.$e->context['account_code'];
            throw new TaxReturnException($e->errorCode,$message,$e->httpStatus,$e);
        }
    }

    /** Chybějící potvrzený právní profil období; sdílí ho výpočet i připravenost DPPO. */
    public static function legalProfileRequired():TaxReturnException
    {return new TaxReturnException('nonprofit_dppo_legal_profile_required','Pro období potvrďte doložený právní profil poplatníka.',422);}

    /**
     * Výsledek J6 musí souhlasit s řádkem 62 (výsledek před zdaněním) nativní výsledovky 504.
     * Chybějící nebo nečíselný řádek je chyba výkazu, nikoli nula.
     */
    public static function assertStatementResult(array $income,int $accountingResultCents):void
    {
        $rows=array_column(is_array($income['rows']??null)?$income['rows']:[],null,'adis_row');
        $total=$rows[62]['total']??null;
        if(!is_int($total)&&!is_float($total)&&!(is_string($total)&&is_numeric($total))){
            throw new TaxReturnException('nonprofit_dppo_statement_reconciliation_failed','Nativní výsledovka 504 neobsahuje řádek 62 výsledku hospodaření před zdaněním.',422);
        }
        if((int)round((float)$total*100)!==$accountingResultCents){
            throw new TaxReturnException('nonprofit_dppo_statement_reconciliation_failed','Výsledek J6 nesouhlasí s nativní výsledovkou 504 před zdaněním.',422);
        }
    }

    private function adjustments(int $supplier,array $period,array $assessment,mixed $elections):array
    {
        if(!is_array($elections)||!array_is_list($elections))$this->invalid();$rows=array_column($assessment['result']['rows'],null,'id');$used=[];$out=[];
        foreach($elections as$election){
            if(is_array($election)&&($election['kind']??null)==='depreciation'){
                $adjustment=(new NonprofitDppoDepreciationAdjustment($this->db))->build($supplier,$period,$assessment,$election);
                foreach($adjustment['source_ids']as$id){if(isset($used[$id]))$this->invalid();$used[$id]=$rows[$id]['deductible_cents'];}
                $out[]=$adjustment;continue;
            }
            if(!is_array($election)||array_diff(array_keys($election),['kind','source_id','amount_cents','legal_basis','evidence'])!==[]||($election['kind']??null)!=='expense_addback'
                ||!is_string($election['source_id']??null)||!is_int($election['amount_cents']??null)||$election['amount_cents']<=0)$this->invalid();
            $basis=NonprofitTaxRules::evidence($election['legal_basis']??null);$evidence=NonprofitTaxRules::evidence($election['evidence']??null);$row=$rows[$election['source_id']]??null;
            if($row===null||$row['kind']!=='expense'||$row['deductible_cents']<=0)$this->invalid();
            $used[$row['id']]=($used[$row['id']]??0)+$election['amount_cents'];if($used[$row['id']]>$row['deductible_cents'])$this->invalid();
            $out[]=['kind'=>'expense_addback','source_id'=>$row['id'],'line'=>40,'amount_cents'=>$election['amount_cents'],'legal_basis'=>$basis,'evidence'=>$evidence,
                'proof'=>['assessment_id'=>$assessment['id'],'input_hash'=>$assessment['input_hash'],'request_hash'=>$assessment['request_hash'],'row'=>$row]];
        }
        return$out;
    }

    private function invalid():never
    {throw new TaxReturnException('nonprofit_dppo_adjustment_invalid','Úprava musí vycházet z konkrétního původního řádku a nesmí opakovat již vyloučenou část nákladu.',422);}
}
