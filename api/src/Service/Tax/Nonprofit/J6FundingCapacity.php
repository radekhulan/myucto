<?php
declare(strict_types=1);
namespace MyInvoice\Service\Tax\Nonprofit;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CostOrigins;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6JournalCostOrigins;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourcePageContext;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\Funding\CostCorrections;
use MyInvoice\Service\Accounting\Funding\CostCoverage;
use MyInvoice\Service\Accounting\Funding\NativeCostCoverage;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Nonprofit\Capital\CapitalCapacity;
use MyInvoice\Service\Nonprofit\Capital\CapitalException;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Return\TaxReturnException;
final class J6FundingCapacity
{
    public function __construct(private readonly Connection $db,private readonly NonprofitTaxAssessmentRepository $assessments,private readonly NonprofitTaxSourceRepository $sources,private readonly J6FundingProjection $funding,private readonly J6SourcePageContext $context) {}
    public function claimedCost(int $supplier,int $line,?int $excludePeriod=null):string
    {
        $total='0';foreach($this->costClaims($supplier,$line,$excludePeriod)as$claim)$total=bcadd($total,$claim['amount_cents'],0);return $total;
    }
    /**
     * Přímé krytí nákladu potvrzenými posouzeními ostatních období (legacy i stránkovanými).
     * Čerpání se čte přes J6FundingProjection, takže stránkovaná revize se nevynechá.
     */
    public function costClaims(int $supplier,int $line,?int $excludePeriod=null):array
    {
        $guard=new DimensionPeriodGuard($this->db);
        return $guard->transaction(function()use($guard,$supplier,$line,$excludePeriod):array{
            $guard->lockPeriods($supplier);
            $claims=$memo=[];
            foreach($this->assessments->effectiveOtherPeriods($supplier,$excludePeriod??0,true)as$row){
                if($row['status']!=='confirmed')continue;
                $links=$this->funding->links($row,[],['line:'.$line]);
                if($links===[])continue;
                $this->assertCurrentRevision($supplier,$row,$memo);
                $total='0';
                foreach($links as$link){
                    if(!is_int($link['amount_cents']??null)||$link['amount_cents']<=0)self::changed();
                    $total=bcadd($total,(string)$link['amount_cents'],0);
                }
                $claims[]=['assessment_id'=>$row['id'],'period_id'=>$row['period_id'],'cost_line_id'=>$line,'amount_cents'=>$total,
                    'input_hash'=>$row['input_hash'],'request_hash'=>$row['request_hash'],'links'=>$links];
            }
            return $claims;
        });
    }

    /** Deklarovaný fond nákladu (čistý náklad po opravách) z potvrzeného posouzení ostatních období. */
    public function costEnvelope(int $supplier,int $line,?int $excludePeriod=null):?array
    {
        $guard=new DimensionPeriodGuard($this->db);
        return $guard->transaction(function()use($guard,$supplier,$line,$excludePeriod):?array{
            $guard->lockPeriods($supplier);
            $found=null;$memo=[];
            foreach($this->assessments->effectiveOtherPeriods($supplier,$excludePeriod??0,true)as$row){
                if($row['status']!=='confirmed')continue;
                $pools=$this->funding->costPools($row,['line:'.$line]);
                if($pools===[])continue;
                $this->assertCurrentRevision($supplier,$row,$memo);
                if($found!==null||count($pools)!==1)self::changed();
                $pool=reset($pools);
                $rows=$this->funding->rows($row,$pool['members']);
                $amounts=[];$net=0;
                foreach($pool['members']as$id){
                    if(!isset($rows[$id]['line_id'],$rows[$id]['amount_cents']))self::changed();
                    $amounts[(int)$rows[$id]['line_id']]=$rows[$id]['amount_cents'];
                    $net+=$rows[$id]['amount_cents'];
                }
                ksort($amounts,SORT_NUMERIC);
                $found=['assessment_id'=>$row['id'],'period_id'=>$row['period_id'],'anchor'=>(int)$rows[$pool['anchor']]['line_id'],
                    'members'=>array_keys($amounts),'line_amounts'=>$amounts,'net_cents'=>$net,
                    'proof'=>['input_hash'=>$row['input_hash'],'request_hash'=>$row['request_hash'],'declared'=>$pool['declared'],'rows'=>$rows]];
            }
            return $found;
        });
    }

    /** Potvrzená revize jiného období musí odpovídat dnešním podkladům, jinak se z ní krytí nečte. */
    private function assertCurrentRevision(int $supplier,array $row,array &$memo=[]):void
    {
        if(J6FundingProjection::isPaged($row)){
            if(!$this->funding->pagedCurrent($row,true,$memo))self::changed();
            return;
        }
        $this->assertCurrentReceipt($supplier,$row);
    }
    /** Legacy potvrzení: podklady se nezměnily a krytí nákladů napříč zdroji nepřekročí skutečný náklad. */
    public function assertAssessment(int $supplier,array $snapshot,array $assessment,array $result):void
    {
        $guard=new DimensionPeriodGuard($this->db);
        $guard->transaction(function()use($guard,$supplier,$snapshot,$assessment,$result):void{
            $guard->lockPeriods($supplier);
            $period=(int)$snapshot['period']['id'];
            $current=$this->sources->snapshot($supplier,$period,true,J6SourceRules::of($snapshot));
            if(!hash_equals($snapshot['input_hash'],$current['input_hash']))self::changed();
            $this->assertCoverage($supplier,$period,['snapshot'=>$snapshot,'assessment'=>$assessment,'result'=>$result]);
        });
    }

    /**
     * Krytí nákladů uložené revize (i stránkované) napříč zdroji: přímé krytí, nároky ostatních
     * modulů a ostatních období J6 a nativní doklad členů fondu příjmů. Volá stránkové potvrzení
     * nad právě uloženým grafem ve stejné transakci.
     */
    public function assertRevisionCoverage(int $supplier,array $revision):void
    {
        $guard=new DimensionPeriodGuard($this->db);
        $guard->transaction(function()use($guard,$supplier,$revision):void{
            $guard->lockPeriods($supplier);
            $this->assertCoverage($supplier,(int)$revision['period_id'],$revision);
        });
    }

    private function assertCoverage(int $supplier,int $period,array $revision):void
    {
        $facts=$this->funding->coverageFacts($revision);
        $rows=$facts['rows'];
        $byCost=[];
        foreach($facts['links'] as $link)$byCost[$link['cost_id']]=bcadd($byCost[$link['cost_id']]??'0',(string)$link['amount_cents'],0);
        $native=new NativeCostCoverage($this->db);
        $coverage=new CostCoverage($this->db);
        try{
            $checked=[];
            foreach($facts['income_pools'] as $members){
                foreach($members as $id){
                    if(isset($checked[$id]))continue;
                    $checked[$id]=true;
                    $source=$rows[$id]??null;
                    if(!$source)self::changed();
                    if($source['amount_cents']<0)$native->incomePoolMember($supplier,(int)$source['line_id'],['6']);
                    else $native->income($supplier,(int)$source['line_id'],['6']);
                }
            }
            $corrections=$this->corrections($supplier,$period,$facts);
            $use=$groups=$corrected=$funded=[];
            foreach($facts['cost_pools'] as $pool){
                $total='0';
                $net=0;
                $pooled=[];
                foreach($pool['members'] as $id)if(isset($rows[$id]['line_id']))$pooled[(int)$rows[$id]['line_id']]=true;
                foreach($pool['members'] as $id){
                    $cost=$rows[$id]??null;
                    if($cost===null)self::changed();
                    $net+=$cost['amount_cents'];
                    if($cost['amount_cents']<=0)continue;
                    $line=(int)$cost['line_id'];
                    // Řádek přesunutý alokací z jiného období jen vyrovnává svou kompenzaci: opravu nepotřebuje a čerpat na něj nejde.
                    if($corrections->moved($line)){
                        if(isset($byCost[$id]))throw new NonprofitTaxAssessmentException('nonprofit_funding_cost_overcovered','Řádek jen přeřazuje společnou alokací náklad z jiného období, takže na něj v tomto období čerpat nejde. Financování na něj zrušte, náklad se financuje v období původního zápisu.',422,null,$id);
                        $total=bcadd($total,$use[$line]=$coverage->claimed($supplier,$line,['j6_period_id'=>$period]),0);
                        continue;
                    }
                    $state=$corrections->of($line);
                    // Náklad jde financovat jen s celou opravou ve stejném fondu: čistá částka fondu pak opravu obsahuje.
                    if($state['blocked']!==null)throw new NonprofitTaxAssessmentException('nonprofit_tax_funding_native_credit_note',match($state['blocked']){
                        CostCorrections::BLOCKED_UNLINKED=>'Náklad je na dobropisu bez vazby na fakturu. Stornujte jeho zaúčtování, doplňte původní fakturu a zaúčtujte ho znovu.',
                        CostCorrections::BLOCKED_WITHOUT_COST=>'Faktura nákladu má dobropis, který není zaúčtovaný na nákladový účet, takže ho nejde dát do fondu nákladů. Financovat ji nejde, dokud dobropis nebude zaúčtovaný do nákladů.',
                        default=>'Financovat jde jen náklad z přijaté faktury nebo účtenky. Tento náklad je zaúčtovaný z jiného druhu dokladu, nebo jeho doklad už neexistuje.',
                    },409,null,$id);
                    $missing=array_values(array_diff($state['required'],array_keys($pooled)));
                    if($state['original']!==null&&array_intersect($state['original'],array_keys($pooled))===[]){
                        $originals=array_values(array_filter($state['original'],$corrections->current(...)));
                        if($missing===[])$missing=$originals;
                        // Přidat zbytek dobropisu by nepomohlo: fond s opravou nákladu jiného období, na který se čerpá, odmítne výpočet.
                        if($originals===[])throw new NonprofitTaxAssessmentException('nonprofit_tax_funding_native_credit_note','Náklad je na dobropisu k faktuře, která v tomto období nemá nákladový řádek, takže k němu do fondu nákladů není co přidat. Financování na něj zrušte.',409,null,$id);
                    }
                    if($missing!==[])$this->missingCorrection($supplier,$id,$missing,$corrections->fullyAllocated($line),
                        fn():bool=>array_any(array_keys($byCost),static fn(string $costId):bool=>isset($rows[$costId]['line_id'])&&$corrections->of((int)$rows[$costId]['line_id'])['group']===$state['group']));
                    if($state['reversed']&&isset($byCost[$id]))throw new NonprofitTaxAssessmentException('nonprofit_funding_cost_overcovered','Náklad je ke konci období stornovaný, takže na něj čerpat nejde. Financování přesuňte na nový zápis nákladu, nebo ho zrušte.',422,null,$id);
                    $use[$line]=bcadd($byCost[$id]??'0',$coverage->claimed($supplier,$line,['j6_period_id'=>$period]),0);
                    // Chybu stropu nese financovaný řádek faktury.
                    if(!isset($groups[$state['group']])||isset($byCost[$id]))$groups[$state['group']]=$id;
                    if($state['corrected'])$corrected[$state['group']]=true;
                    if(isset($byCost[$id]))$funded[$state['group']]=true;
                    $rowUse=bcadd($use[$line],(string)$native->periodCovered($supplier,$line,$state['reversed']||$state['restored']),0);
                    if(bccomp($rowUse,(string)$cost['amount_cents'],0)>0)$this->overcovered();
                    $total=bcadd($total,$rowUse,0);
                }
                if(bccomp($total,(string)max(0,$net),0)>0){
                    // Bez čerpání v posouzení ho nemá co snížit: převyšuje krytí, které vzniklo jinde.
                    if(array_intersect_key($byCost,array_flip($pool['members']))===[])throw new NonprofitTaxAssessmentException('nonprofit_funding_cost_overcovered','Krytí nákladu v zápisu, v modulu fondů nebo v jiné evidenci převyšuje to, co z něj po dobropisech a stornech zbývá. Posouzení na něj nečerpá, snižte proto krytí tam, kde vzniklo.',422,null,$pool['members'][0]);
                    $this->overcovered();
                }
            }
            $this->assertSeparateCorrections($supplier,$period,$facts);
            // Cizí náklad ve fondu nezvyšuje, kolik jde čerpat na opravenou fakturu: strop platí na všechny její řádky ze všech fondů a modulů.
            $claim=function(int $line)use(&$use,$corrections,$coverage,$supplier,$period):string{
                return $use[$line]??=$corrections->current($line)?$coverage->claimed($supplier,$line,['j6_period_id'=>$period]):$this->otherPeriodClaims($supplier,$period,$line,$coverage);
            };
            foreach($groups as $group=>$id){
                if(isset($corrected[$group]))foreach($corrections->limits($group) as $limit){
                    $total=self::covered($limit,$claim);
                    // Bez letošního krytí (první strop) není co snížit, dřívější čerpání vypořádá přiznání roku opravy.
                    if(bccomp($total,'0',0)===0)break;
                    if(bccomp($total,(string)$limit['net_cents'],0)>0)throw new NonprofitTaxAssessmentException('nonprofit_funding_cost_overcovered','Na fakturu nebo zápis tohoto nákladu je čerpáno víc, než z nich po dobropisech a stornech zbývá. Do čerpání se počítají všechny jejich nákladové řádky, všechny fondy nákladů i krytí z jiných modulů. Snižte čerpání.',422,null,$id);
                }
                if(isset($funded[$group]))foreach($corrections->laterLimits($group) as $limit){
                    if(bccomp(self::covered($limit,$claim),(string)$limit['net_cents'],0)<=0)continue;
                    foreach($limit['later'] as $line)if(bccomp($use[$line],'0',0)>0)throw new NonprofitTaxAssessmentException('nonprofit_funding_cost_overcovered','Na tutéž fakturu nebo zápis čerpá i potvrzené posouzení pozdějšího období a dohromady je to víc, než z nich po opravách zbývá. Snižte čerpání, nebo nejdřív odvolejte pozdější posouzení.',422,null,$id);
                }
            }
        }catch(JointAllocationException $e){throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed',$e->getMessage(),409,previous:$e);}
        catch(PostingException|TaxReturnException $e){throw new NonprofitTaxAssessmentException($e->errorCode,$e->getMessage(),$e->httpStatus,previous:$e);}
    }
    private static function covered(array $limit,callable $claim):string
    {
        $total=(string)$limit['direct_cents'];
        foreach($limit['costs'] as $line)$total=bcadd($total,$claim($line),0);
        return $total;
    }

    public function availableForCost(int $supplier,int $period,int $line,int $available,?int $excludePeriod=null):int
    {
        $revisions=array_filter($this->assessments->effectiveOtherPeriods($supplier,$excludePeriod??0,true),static fn(array $row):bool=>$row['status']==='confirmed');
        if($revisions===[])return $available;
        try{
            $corrections=CostCorrections::forLines($this->db,$supplier,[$line],$this->sources->period($supplier,$period),true);
            $state=$corrections->of($line);
            if($state['group']===null)self::changed();
            $limits=$state['corrected']?$corrections->limits($state['group']):[];
            foreach($corrections->laterLimits($state['group']) as $limit)if(in_array($line,$limit['costs'],true))$limits[]=$limit;
            if($limits===[])return $available;
            $ids=[];
            foreach($limits as $limit)foreach($limit['costs'] as $id)$ids[$id]='line:'.$id;
            $j6=[];
            foreach($revisions as $revision){
                $links=$this->funding->links($revision,[],array_values($ids));
                if($links!==[]&&(int)$revision['period_id']===$period)$this->assertCurrentRevision($supplier,$revision);
                foreach($links as $link){
                    $id=(int)substr($link['cost_id'],5);
                    $j6[$id]=bcadd($j6[$id]??'0',(string)$link['amount_cents'],0);
                }
            }
            if($j6===[])return $available;
            if($state['blocked']!==null||$state['reversed']||$corrections->moved($line))return 0;
            $coverage=new CostCoverage($this->db);
            $use=[];
            $claim=static function(int $id)use(&$use,$j6,$supplier,$coverage):string{
                if(isset($use[$id]))return $use[$id];
                $total=$j6[$id]??'0';
                foreach($coverage->moduleClaims($supplier,$id) as $claims)foreach($claims as $item)$total=bcadd($total,(string)$item['amount_cents'],0);
                return $use[$id]=$total;
            };
            foreach($limits as $limit){
                $covered=self::covered($limit,$claim);
                if(isset($limit['later'])&&!array_any($limit['later'],static fn(int $id):bool=>bccomp($use[$id],'0',0)>0))continue;
                $available=min($available,max(0,(int)bcsub((string)$limit['net_cents'],$covered,0)));
            }
            return $available;
        }catch(JointAllocationException $e){throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed',$e->getMessage(),409,previous:$e);}
        catch(TaxReturnException $e){throw new NonprofitTaxAssessmentException($e->errorCode,$e->getMessage(),$e->httpStatus,previous:$e);}
    }

    /**
     * Oprava ve fondu bez svého původního nákladu (fond jen z oprav i fond s jiným nákladem) tvrdí, že na původní náklad se letos
     * nečerpá. U navázané opravy to jde ověřit: vazby na náklad hlídá {@see assertCoverage()} přes jeho vlastní fond, čerpání
     * ostatních modulů a přímé krytí v zápisu nákladu tady. Takový náklad patří do fondu s opravou. Krytí se čte najednou.
     * Storno zápisu z jiného období se vynechá: opravuje náklad onoho roku, ne nové letošní zaúčtování téže faktury.
     */
    private function assertSeparateCorrections(int $supplier,int $period,array $facts):void
    {
        $pools=$lines=[];
        foreach($facts['cost_pools'] as $pool){
            $negative=[];
            $members=[];
            foreach($pool['members'] as $id){
                $line=(int)$facts['rows'][$id]['line_id'];
                $members[$line]=true;
                if($facts['rows'][$id]['amount_cents']<0)$negative[]=$line;
            }
            if($negative===[])continue;
            $pools[]=[$members,$negative];
            array_push($lines,...$negative);
        }
        if($lines===[])return;
        $corrections=CostCorrections::forLines($this->db,$supplier,$lines,$this->sources->period($supplier,$period),true);
        $separate=$costs=[];
        foreach($pools as [$members,$negative]){
            $groups=[];
            foreach($negative as $line)if($corrections->linked($line)&&!$corrections->earlier($line))$groups[$corrections->of($line)['group']][]=$line;
            foreach($groups as $group=>$own){
                $originals=$corrections->limits($group)[0]['costs'];
                // S původním nákladem ve fondu rozhoduje o úplnosti opravy a stropech assertCoverage().
                if($originals===[]||array_any($originals,static fn(int $cost):bool=>isset($members[$cost])))continue;
                $separate[]=[$originals,$own];
                foreach($originals as $cost)$costs[$cost]=$cost;
            }
        }
        if($costs===[])return;
        $direct=array_values(array_filter($costs,static function(int $cost)use($corrections):bool{
            $state=$corrections->of($cost);
            return !$state['reversed']&&!$state['restored'];
        }));
        $covered=(new CostCoverage($this->db))->outsideAssessment($supplier,array_values($costs),$direct);
        try{$capital=(new CapitalCapacity($this->db))->costAmounts($supplier);}catch(CapitalException $e){throw new NonprofitTaxAssessmentException($e->errorCode,$e->getMessage(),$e->httpStatus,previous:$e);}
        foreach($capital as $cost=>$cents)if(isset($costs[$cost]))$covered[$cost]=($covered[$cost]??0)+$cents;
        // Náklady, ke kterým oprava může patřit: stornovaný ani společnou alokací převzatý řádek dokladu mezi nimi není.
        $belongs=[];
        foreach($separate as [,$own])foreach($own as $line)$belongs[$line]=$corrections->documentCosts($line);
        $activities=$this->activityKinds($supplier,[...array_values($costs),...$lines,...array_merge(...array_values($belongs))]);
        $kinds=array_map(static fn(array $lines):array=>array_fill_keys(array_map(static fn(int $line):int=>$activities[$line]??0,$lines),true),$belongs);
        foreach($separate as [$originals,$own]){
            foreach($originals as $cost){
                if(($covered[$cost]??0)<=0)continue;
                // Oprava v jiné činnosti, ve které má doklad vlastní náklad, patří k němu.
                $missing=array_values(array_filter($own,static fn(int $line):bool=>($activities[$line]??0)===($activities[$cost]??0)||!isset($kinds[$line][$activities[$line]??0])));
                if($missing!==[])$this->missingCorrection($supplier,'line:'.$cost,$missing,$corrections->fullyAllocated($cost),null);
            }
        }
    }

    /** Druh činnosti řádků deníku. @param list<int> $lines @return array<int,int> */
    private function activityKinds(int $supplier,array $lines):array
    {
        $out=[];
        foreach(array_chunk(array_values(array_unique($lines)),500) as $ids){
            $q=$this->db->pdo()->prepare("SELECT d.line_id,d.dimension_value_id FROM journal_entry_line_dimensions d JOIN dimension_types t ON t.id=d.dimension_type_id AND t.system_key='activity_kind' WHERE t.supplier_id=? AND d.line_id IN (".implode(',',array_fill(0,count($ids),'?')).")");
            $q->execute([$supplier,...$ids]);
            foreach($q->fetchAll(\PDO::FETCH_KEY_PAIR) as $line=>$kind)$out[(int)$line]=(int)$kind;
        }
        return $out;
    }
    /**
     * Řádky opravy, které ve fondu nákladu chybí. Hláška poradí jen to, co jde udělat: řádek jiné činnosti
     * do téhož fondu nepatří, u rozdělené faktury ho ale do činností rozdělí stejná alokace dobropisu.
     *
     * Oprava ve více činnostech se do jednoho fondu nákladů nevejde. Nečerpá-li se na nákladový doklad nic, nemá ji co omezit
     * a posouzení neblokuje; stropy čerpání platí dál.
     *
     * @param list<int> $missing
     * @param ?callable():bool $funded čerpá se na některý řádek téhož nákladového dokladu; null = náklad je krytý mimo posouzení, zrušit financování by nepomohlo
     */
    private function missingCorrection(int $supplier,string $cost,array $missing,bool $allocated,?callable $funded):void
    {
        $lines=[(int)substr($cost,strlen('line:')),...$missing];
        $split=count(array_unique($this->activityKinds($supplier,$lines)))>1;
        if($split&&!$allocated&&$funded!==null&&!$funded())return;
        throw new NonprofitTaxAssessmentException('nonprofit_tax_funding_native_credit_note',match(true){
            $split&&$allocated=>'Faktura nákladu je rozdělená společnou alokací do více činností, její dobropis ale ne stejně. Rozdělte dobropis společnou alokací podle stejného klíče jako fakturu a jeho cílové řádky přidejte do fondů nákladů ke stejným činnostem.',
            $split&&$funded===null=>NonprofitTaxAssessmentException::MSG_CORRECTION_OTHER_ACTIVITY,
            $split=>'Dobropis nebo storno nákladu má řádky ve více činnostech a jeden fond nákladů smí mít jen jednu. Takový náklad financovat nejde, financování na něj zrušte.',
            default=>'Náklad má dobropis nebo storno, které s ním není ve stejném fondu nákladů. Založte pro náklad fond nákladů a přidejte do něj všechny nákladové řádky dobropisu, storna i původní faktury.',
        },409,null,$cost,context:['missing_source_ids'=>array_map(static fn(int $line):string=>'line:'.$line,array_slice($missing,0,J6InterestMismatch::MAX_ROWS)),'missing_count'=>count($missing)]);
    }
    /**
     * Krytí řádku z jiného období. Potvrzené posouzení J6 toho období se tu jen čte: jeho podklady neposuzuje nové potvrzení,
     * takže na rozdíl od {@see costClaims()} nevyžaduje jejich shodu se současným deníkem. Nároky ostatních modulů si platnost
     * ověřují samy.
     */
    private function otherPeriodClaims(int $supplier,int $period,int $line,CostCoverage $coverage):string
    {
        $total='0';
        foreach($coverage->moduleClaims($supplier,$line) as $claims)foreach($claims as $claim)$total=bcadd($total,(string)$claim['amount_cents'],0);
        foreach($this->assessments->effectiveOtherPeriods($supplier,$period,true) as $row){
            if($row['status']!=='confirmed')continue;
            foreach($this->funding->links($row,[],['line:'.$line]) as $link)$total=bcadd($total,(string)$link['amount_cents'],0);
        }
        return $total;
    }
    /** Původ oprav pro kontrolu nového posouzení; potvrzení čte vazby zamykajícím čtením. */
    public function origins(int $supplier,int $period,bool $lock):J6CostOrigins
    {
        return new J6JournalCostOrigins($this->db,$supplier,$this->sources->period($supplier,$period),$lock);
    }
    /** Opravy všech kladných nákladů ve fondech revize, zamykajícím čtením. */
    private function corrections(int $supplier,int $period,array $facts):CostCorrections
    {
        $lines=[];
        foreach($facts['cost_pools'] as $pool)foreach($pool['members'] as $id)if(($facts['rows'][$id]['amount_cents']??0)>0)$lines[]=(int)$facts['rows'][$id]['line_id'];
        return CostCorrections::forLines($this->db,$supplier,$lines,$this->sources->period($supplier,$period),true);
    }

    /**
     * Upozornění náhledu na dobropis nebo storno financovaného nákladu zaúčtované až po konci období. Posouzení původního roku
     * nemění, patří do přiznání roku, ve kterém je zaúčtované. Do výsledku, otisků ani potvrzení nevstupuje.
     *
     * @param list<string> $costIds náklady vazeb financování (`line:<id>`)
     * @return list<array{code:string,account_code:string,count:int,amount_cents:int,rows:list<array{source_id:string,amount_cents:int}>}>
     */
    public function laterCorrections(int $supplier,int $period,array $costIds):array
    {
        if($costIds===[])return [];
        $lines=array_map(static fn(string $id):int=>(int)substr($id,strlen('line:')),array_values(array_unique($costIds)));
        $out=[];
        try{
            $later=CostCorrections::forLines($this->db,$supplier,$lines,$this->sources->period($supplier,$period),false)->later();
        }catch(JointAllocationException $e){throw new NonprofitTaxAssessmentException('nonprofit_tax_joint_changed',$e->getMessage(),409,previous:$e);}
        catch(PostingException $e){throw new NonprofitTaxAssessmentException($e->errorCode,$e->getMessage(),$e->httpStatus,previous:$e);}
        foreach($later as $row)self::warn($out,'funding_later_correction',(string)$row['account_code'],'line:'.$row['line_id'],$row['amount_cents']);
        ksort($out,SORT_STRING);
        return array_values($out);
    }

    /**
     * Záporné řádky nákladů, u kterých posouzení s čerpáním tvrdí, že na původní náklad se letos nečerpá: všechny ve fondech jen
     * z oprav a řádky bez vazby na původní náklad v ostatních fondech, na které se nečerpá. U navázané opravy to ověří potvrzení
     * ({@see assertSeparateCorrections()}). Nejdou-li vazby přečíst, vypíšou se i řádky, které by vazba jinak vynechala: upozornění
     * nesmí zastavit náhled ani doklad.
     *
     * @return list<array<string,mixed>> {@see J6UnfundedCorrections::rows()}
     */
    public function unfundedCorrections(int $supplier,int $period,J6UnfundedCorrections $pools):array
    {
        $rows=$pools->rows();
        $mixed=array_values(array_map(static fn(array $row):int=>$row['line_id'],array_filter($rows,static fn(array $row):bool=>!$row['corrections_only'])));
        if($mixed===[])return $rows;
        try{
            $corrections=CostCorrections::forLines($this->db,$supplier,$mixed,$this->sources->period($supplier,$period),false);
            return array_values(array_filter($rows,static fn(array $row):bool=>$row['corrections_only']||!$corrections->linked($row['line_id'])));
        }catch(JointAllocationException|PostingException|TaxReturnException){return $rows;}
    }

    /** Totéž pro posouzení v celku (stará cesta náhledu). */
    public function unfundedPools(array $revision):J6UnfundedCorrections{return $this->funding->unfundedCorrections($revision);}

    /**
     * Totéž pro doklad uložené revize. Vazby oprav a pojmenování řádku (`label`: doklad, protistrana, popis a číslo řádku zápisu) se
     * čtou ze současného deníku. Doklad je dostupný i API tokenu: tytéž údaje mu se stejným právem vydává deník.
     */
    public function documentCorrections(int $supplier,array $revision):array
    {
        $rows=$this->unfundedCorrections($supplier,(int)$revision['period_id'],$this->funding->unfundedCorrections($revision));
        $lines=$numbers=[];
        foreach(array_chunk($rows,4*J6SourcePageContext::MAX_ROWS)as$chunk){
            $lines+=$this->context->forLines($supplier,array_column($chunk,'source_id'));
            $q=$this->db->pdo()->prepare('SELECT id,line_no FROM journal_entry_lines WHERE supplier_id=? AND id IN ('.implode(',',array_fill(0,count($chunk),'?')).')');
            $q->execute([$supplier,...array_column($chunk,'line_id')]);
            $numbers+=$q->fetchAll(\PDO::FETCH_KEY_PAIR);
        }
        foreach($rows as &$row){
            $line=$lines[$row['source_id']]??[];
            $number=$numbers[$row['line_id']]??null;
            $row['label']=implode(' · ',array_filter([$line['document_no']??null,$line['partner']??null,$line['description']??null,$number===null?null:'řádek '.$number],static fn(?string $part):bool=>trim((string)$part)!==''));
        }
        return $rows;
    }

    /**
     * Upozornění náhledu `funding_unfunded_correction` podle účtu, se všemi řádky: seznam se prochází před potvrzením. Do výsledku, otisků ani potvrzení nevstupuje.
     *
     * @param list<array<string,mixed>> $rows {@see unfundedCorrections()}
     * @return list<array{code:string,account_code:string,count:int,amount_cents:int,rows:list<array{source_id:string,amount_cents:int}>}>
     */
    public static function unfundedWarnings(array $rows):array
    {
        $out=[];
        foreach($rows as $row)self::warn($out,'funding_unfunded_correction',$row['account_code'],$row['source_id'],$row['amount_cents'],PHP_INT_MAX);
        ksort($out,SORT_STRING);
        return array_values($out);
    }

    private static function warn(array &$out,string $code,string $account,string $source,int $amount,int $limit=J6InterestMismatch::MAX_ROWS):void
    {
        $warning=&$out['a'.$account];
        $warning??=['code'=>$code,'account_code'=>$account,'count'=>0,'amount_cents'=>0,'rows'=>[]];
        ++$warning['count'];
        $warning['amount_cents']+=$amount;
        if(count($warning['rows'])<$limit)$warning['rows'][]=['source_id'=>$source,'amount_cents'=>$amount];
    }
    public function assertCurrentReceipt(int $supplier,array $row):void
    {
        $guard=new DimensionPeriodGuard($this->db);
        $guard->transaction(function()use($guard,$supplier,$row):void{
            $guard->lockPeriods($supplier);
            $this->assertHistoricalReceipt($supplier,$row);
            $current=$this->sources->snapshot($supplier,$row['period_id'],true,$this->sources->revisionRules($row,true));if($current['findings']!==[]||!hash_equals($row['input_hash'],$current['input_hash']))self::changed();
        });
    }
    public function assertHistoricalReceipt(int $supplier,array $row):void
    {
        $guard=new DimensionPeriodGuard($this->db);
        $guard->transaction(function()use($guard,$supplier,$row):void{
            $guard->lockPeriods($supplier);
            if($row['supplier_id']!==$supplier || $row['status']!=='confirmed' || ($row['snapshot']['supplier_id']??null)!==$supplier || (int)($row['snapshot']['period']['id']??0)!==$row['period_id'])self::changed();
            $input=$row['snapshot'];unset($input['input_hash']);$request=['action'=>'confirm','period_id'=>$row['period_id'],'assessment'=>$row['assessment'],'input_hash'=>$row['input_hash'],'reason'=>$row['reason'],'actor'=>$row['created_by'],'expected_assessment_id'=>$row['previous_id']];
            if($row['ruleset']!==NonprofitTaxRules::VERSION||NonprofitTaxRules::hash($input)!==$row['input_hash']||($row['snapshot']['input_hash']??null)!==$row['input_hash']||NonprofitTaxRules::hash($request)!==$row['request_hash']||NonprofitTaxRules::hash(NonprofitTaxCalculator::forConnection($this->db)->calculate($row['snapshot'],$row['assessment']))!==NonprofitTaxRules::hash($row['result']))self::changed();
        });
    }
    private function overcovered():never{throw new NonprofitTaxAssessmentException('nonprofit_funding_cost_overcovered','Součet potvrzeného financování převyšuje skutečný náklad po opravách a přímém krytí.',422);}
    private static function changed():never{throw new NonprofitTaxAssessmentException('nonprofit_tax_funding_changed','Dříve potvrzené financování nákladu vyžaduje nové posouzení účetních podkladů.',409);}
}
