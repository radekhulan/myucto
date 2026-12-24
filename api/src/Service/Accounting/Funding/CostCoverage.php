<?php
declare(strict_types=1);
namespace MyInvoice\Service\Accounting\Funding;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Property\Funds\FundingRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Property\Funds\FundingException;
use MyInvoice\Service\Tax\Nonprofit\J6FundingCapacity;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
final class CostCoverage
{
    public function __construct(private readonly Connection $db) {}
    public function capacity(int $supplier,int $line,array $context=[]):array
    {
        $guard=new DimensionPeriodGuard($this->db);
        return $guard->transaction(function()use($guard,$supplier,$line,$context):array{
            $guard->lockPeriods($supplier);$native=(new NativeCostCoverage($this->db))->financingCost($supplier,$line);$cost=null;
            foreach($native['ledger']['lines']as$row)if($row['id']===$line)$cost=\MyInvoice\Service\Accounting\JournalLineAmount::signedCents($row);
            if($cost===null)throw new \LogicException('Cost line is missing.');$state=$this->claims($supplier,$line,$context);$claimed=$state['claimed_cents'];$direct=$native['covered_cents'];$available=max(0,$cost-$direct-(int)$claimed);$c=Bootstrap::buildContainer();$c->set(Connection::class,$this->db);$envelope=$this->readJ6(fn()=>$c->get(J6FundingCapacity::class)->costEnvelope($supplier,$line,$context['j6_period_id']??null));$pool=null;
            if($envelope!==null){$poolClaimed='0';$poolDirect='0';$members=[];foreach($envelope['line_amounts']as$id=>$amount){if($amount<=0)continue;$members[$id]=$this->claims($supplier,(int)$id,$context);$poolClaimed=bcadd($poolClaimed,$members[$id]['claimed_cents'],0);$poolDirect=bcadd($poolDirect,(string)(new NativeCostCoverage($this->db))->pooledDirect($supplier,(int)$id,array_keys($envelope['line_amounts'])),0);}$pool=$envelope+['claimed_cents'=>$poolClaimed,'direct_cents'=>$poolDirect,'claims'=>$members];$available=min($available,max(0,$envelope['net_cents']-(int)$poolClaimed-(int)$poolDirect));}
            if($native['eligible']&&$available>0)$available=$this->readJ6(fn()=>$c->get(J6FundingCapacity::class)->availableForCost($supplier,$native['ledger']['entry']['period_id'],$line,$available,$context['j6_period_id']??null));
            return ['cost_cents'=>$cost,'direct_cents'=>$direct,'claimed_cents'=>$claimed,'available_cents'=>$native['eligible']?$available:0,'claims'=>$state['providers'],'pool'=>$pool];
        });
    }
    public function claimed(int $supplier,int $line,array $context=[]):string
    {
        return $this->claims($supplier,$line,$context)['claimed_cents'];
    }
    public function claims(int $supplier,int $line,array $context=[]):array
    {
        if(array_diff(array_keys($context),['j6_period_id'])!==[]||array_key_exists('j6_period_id',$context)&&(!is_int($context['j6_period_id'])||$context['j6_period_id']<=0))throw new \InvalidArgumentException('Invalid coverage replacement context.');
        $guard=new DimensionPeriodGuard($this->db);
        return $guard->transaction(function()use($guard,$supplier,$line,$context):array{
            $guard->lockPeriods($supplier);
            if(isset($context['j6_period_id'])){$q=$this->db->pdo()->prepare('SELECT e.period_id FROM journal_entry_lines l JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id WHERE l.supplier_id=? AND l.id=? FOR UPDATE');$q->execute([$supplier,$line]);if((int)$q->fetchColumn()!==$context['j6_period_id'])throw new \InvalidArgumentException('Coverage context does not own this cost.');}
            $c=Bootstrap::buildContainer();$c->set(Connection::class,$this->db);
            $providers=$this->moduleClaims($supplier,$line)+['j6'=>$this->readJ6(fn()=>$c->get(J6FundingCapacity::class)->costClaims($supplier,$line,$context['j6_period_id']??null))];$total='0';foreach($providers as$claims)foreach($claims as$claim)$total=bcadd($total,$claim['amount_cents'],0);
            return ['claimed_cents'=>$total,'providers'=>$providers];
        });
    }
    /**
     * Nároky modulů mimo J6 (daňová úspora, kapitál, SVJ). Volá se pod zámkem období firmy.
     * @return array<string,list<array<string,mixed>>>
     */
    public function moduleClaims(int $supplier,int $line):array
    {
        try{$svj=(new FundingRepository($this->db))->costClaims($supplier,$line);}catch(FundingException $e){throw new PostingException($e->errorCode,$e->getMessage(),$e->httpStatus);}
        try{$capital=(new \MyInvoice\Service\Nonprofit\Capital\CapitalCapacity($this->db))->costClaims($supplier,$line);}catch(\MyInvoice\Service\Nonprofit\Capital\CapitalException $e){throw new PostingException($e->errorCode,$e->getMessage(),$e->httpStatus);}
        return ['tax_saving'=>(new \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingsLedger($this->db))->costClaims($supplier,$line),'capital'=>$capital,'svj'=>$svj];
    }
    /**
     * Krytí nákladů, které výsledek J6 neukazuje (daňová úspora, fond SVJ, přímé krytí v témže zápisu), jen pro čtení: bez
     * zámků a bez ověření dokladů, jedním dotazem na modul. O nároku na čerpání rozhodují {@see claims()} a
     * {@see NativeCostCoverage::periodCovered()}.
     *
     * @param list<int> $lines
     * @param string $until konec období: přímé krytí ruší jen storno zaúčtované do tohoto dne
     * @return array<int,int> řádek nákladu => haléře
     */
    public function outsideAssessment(int $supplier,array $lines,string $until):array
    {
        $out=[];
        $prefixes=implode(' OR ',array_fill(0,count(NativeCostCoverage::REVENUE_PREFIXES),'a.account_code LIKE ?'));
        foreach(array_chunk($lines,500) as $chunk){
            $marks=implode(',',array_fill(0,count($chunk),'?'));
            foreach([
                ["SELECT cost_line_id,SUM(IF(operation='use',1,-1)*CAST(amount_cents AS SIGNED)) FROM nonprofit_tax_saving_events
                    WHERE supplier_id=? AND cost_line_id IN ($marks) AND operation IN ('use','reverse_use') GROUP BY cost_line_id",[]],
                ["SELECT c.source_id,SUM(c.amount_cents) FROM property_funding_claims c JOIN property_funding_operations o ON o.supplier_id=c.supplier_id AND o.id=c.operation_id
                    WHERE c.supplier_id=? AND c.source_kind='cost' AND c.source_id IN ($marks) AND c.claim_role='cost' AND o.receipt_json IS NOT NULL
                        AND NOT EXISTS(SELECT 1 FROM property_funding_operations r WHERE r.supplier_id=o.supplier_id AND r.reversal_of=o.id AND r.receipt_json IS NOT NULL)
                    GROUP BY c.source_id",[]],
                ["SELECT l.id,GREATEST(0,SUM(IF(r.side='credit',r.signed_amount,-r.signed_amount)))*100 FROM journal_entry_lines l
                    JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
                    LEFT JOIN journal_entries s ON s.supplier_id=e.supplier_id AND s.id=e.reversed_by AND s.entry_date<=?
                    JOIN journal_entry_lines r ON r.supplier_id=l.supplier_id AND r.entry_id=l.entry_id
                    JOIN chart_of_accounts a ON a.supplier_id=r.supplier_id AND a.id=r.account_id AND ($prefixes)
                    WHERE l.supplier_id=? AND l.id IN ($marks) AND s.id IS NULL GROUP BY l.id",[$until,...array_map(static fn(string $prefix):string=>$prefix.'%',NativeCostCoverage::REVENUE_PREFIXES)]],
            ] as [$sql,$params]){
                $q=$this->db->pdo()->prepare($sql);
                $q->execute([...$params,$supplier,...$chunk]);
                foreach($q->fetchAll(\PDO::FETCH_KEY_PAIR) as $line=>$cents)$out[(int)$line]=($out[(int)$line]??0)+(int)$cents;
            }
        }
        return $out;
    }
    private function readJ6(callable $read):mixed
    {
        try{return $read();}catch(NonprofitTaxAssessmentException $e){throw new PostingException($e->errorCode,$e->getMessage(),$e->httpStatus);}
    }
}
