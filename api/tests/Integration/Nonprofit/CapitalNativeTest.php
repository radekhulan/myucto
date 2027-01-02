<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Nonprofit;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AssetRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\Assets\DepreciationPostingService;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Nonprofit\Capital\CapitalCapacity;
use MyInvoice\Service\Nonprofit\Capital\CapitalException;
use MyInvoice\Service\Nonprofit\Capital\CapitalService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;
final class CapitalNativeTest extends TestCase
{
    use IsolatedSupplierTrait;
    use \MyInvoice\Tests\Support\PagedJ6AssessmentTrait;
    use \MyInvoice\Tests\Support\LegacyBaseRevisionTrait;
    private Connection $db;
    private PDO $pdo;
    private PostingService $posting;
    private CapitalService $capital;
    private DepreciationPostingService $depreciation;
    private int $supplier;
    private int $period;
    private int $actor;
    private int $asset;
    private int $provider;
    private int $kind;
    private ?Connection $cloneConnection=null;
    private ?PDO $cloneServer=null;
    private ?string $cloneSource=null;
    private ?string $cloneTarget=null;
    private ?\MyInvoice\Infrastructure\Config\Config $cloneConfig=null;
    private array $catalog;
    private array $dimensions;
    protected function setUp():void
    {
        $c=Bootstrap::buildContainer();$this->db=$c->get(Connection::class);
        if($this->name()==='testFullCloneKeepsCapitalSourceConditionsNativeUseAndExactReversal'){
            $cfg=$c->get(\MyInvoice\Infrastructure\Config\Config::class);
            $base=(string)$this->db->pdo()->query('SELECT DATABASE()')->fetchColumn();self::assertStringEndsWith('_test',$base);
            $this->cloneSource='myucto_capital_src_'.bin2hex(random_bytes(5)).'_test';$this->cloneTarget='myucto_capital_dst_'.bin2hex(random_bytes(5)).'_test';
            $this->cloneServer=new PDO('mysql:host='.$cfg->get('db.host').';port='.$cfg->get('db.port',3306).';charset=utf8mb4',$cfg->get('db.user'),$cfg->get('db.pass',''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $cloner=new \MyInvoice\Service\Anonymization\DatabaseCloner($this->cloneServer);$plan=$cloner->plan($base);$cloner->copyTables($plan,$this->cloneSource,static function():void{});$cloner->finalize($plan,$this->cloneSource);
            $data=$cfg->all();$data['db']['name']=$this->cloneSource;$this->cloneConfig=new \MyInvoice\Infrastructure\Config\Config($data);
            $this->cloneConnection=Connection::withoutSharedTestConnection(fn()=>new Connection($this->cloneConfig));$this->db=$this->cloneConnection;$c->set(Connection::class,$this->db);
        }
        $this->pdo=$this->db->pdo();self::assertStringEndsWith('_test',(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn());$this->pdo->beginTransaction();
        $seed=(int)$this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();self::assertGreaterThan(0,$seed);$this->actor=(int)$this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier=$this->createIsolatedSupplier($this->pdo,$seed);$this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$this->supplier]);
        $this->period=$c->get(AccountingPeriodRepository::class)->create($this->supplier,2026,'2026-01-01','2026-12-31');$this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2026-01-01','cz_504')")->execute([$this->supplier]);
        $this->catalog=$c->get(SystemDimensionCatalog::class)->ensureForFramework($this->supplier,'2026-01-01');$this->pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name)VALUES(?,?,'SPORT','Synthetic sporting activity')")->execute([$this->catalog['activity_kind']['id'],$this->supplier]);$this->kind=(int)$this->pdo->lastInsertId();
        $this->dimensions=[$this->catalog['activity']['id']=>$this->catalog['activity']['values']['main'],$this->catalog['activity_kind']['id']=>$this->kind,$this->catalog['tax_regime']['id']=>$this->catalog['tax_regime']['values']['exempt']];
        foreach(['221'=>'asset','022'=>'asset','082'=>'asset','551'=>'expense','518'=>'expense','901'=>'equity','911'=>'equity','648'=>'revenue','649'=>'revenue','691'=>'revenue','682'=>'revenue']as$code=>$type)$this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type)VALUES(?,?,?,?)')->execute([$this->supplier,(string)$code,'Synthetic '.$code,$type]);
        $this->pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,language,currency_default_id,is_customer,is_vendor)VALUES(?,'Synthetic capital donor','Synthetic street','Synthetic city','10000',203,'capital@example.test','cs',?,0,1)")->execute([$this->supplier,(int)$this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn()]);$this->provider=(int)$this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO assets(supplier_id,inventory_number,name,input_price,acquisition_date,put_into_use_date,status,accumulated_account_code,tax_method,acc_method,acc_useful_life_months)VALUES(?,'CAPITAL-ASSET','Synthetic machine',500000,'2025-12-01','2025-12-01','in_use','082','none','straight_line',60)")->execute([$this->supplier]);$this->asset=(int)$this->pdo->lastInsertId();
        foreach($this->dimensions as$type=>$value)$this->pdo->prepare("INSERT INTO document_dimensions(supplier_id,doc_type,doc_id,item_no,dimension_type_id,dimension_value_id,assignment_origin)VALUES(?,'asset',?,0,?,?,'explicit')")->execute([$this->supplier,$this->asset,$type,$value]);
        $this->posting=$c->get(PostingService::class);$this->capital=new CapitalService($this->db,$this->posting);$this->depreciation=$c->get(DepreciationPostingService::class);
    }
    protected function tearDown():void
    {
        if(isset($this->pdo)&&$this->pdo->inTransaction())$this->pdo->rollBack();
        $this->cloneConnection?->close();
        if($this->cloneServer!==null)foreach([$this->cloneTarget,$this->cloneSource]as$name){
            if($name===null||!preg_match('/^myucto_capital_(?:src|dst)_[a-f0-9]{10}_test$/D',$name))throw new \LogicException('Unexpected owned clone schema.');
            \MyInvoice\Service\Anonymization\DatabaseCloner::dropDatabase($this->cloneServer, $name);
        }
    }

    private function posted(string $account,string $amount,string $side='credit',string $date='2026-01-01'):int
    {
        $entry=$this->posting->postDocument($this->supplier,'manual',null,[['account_code'=>$account,'side'=>$side,'amount'=>$amount,'dimensions'=>$this->dimensions,'dimension_origins'=>array_fill_keys(array_keys($this->dimensions),['origin'=>'explicit','ref'=>null])],['account_code'=>'221','side'=>$side==='credit'?'debit':'credit','amount'=>$amount,'dimensions'=>$this->dimensions,'dimension_origins'=>array_fill_keys(array_keys($this->dimensions),['origin'=>'explicit','ref'=>null])]],['entry_date'=>$date,'description'=>'Synthetic native capital proof','posted'=>true,'posted_by'=>$this->actor]);
        $q=$this->pdo->prepare('SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code=?');$q->execute([$this->supplier,$entry,$account]);return (int)$q->fetchColumn();
    }
    private function policy(string $kind,int $line):array
    {
        return ['kind'=>$kind,'source_line_id'=>$line,'asset_id'=>$kind==='investment'?$this->asset:null,'provider_id'=>$this->provider,'revenue_tax_regime_id'=>$this->catalog['tax_regime']['values']['exempt'],'title'=>'Synthetic '.$kind,'purpose'=>'Sporting equipment and activity','evidence'=>'Synthetic governing decision and donor contract','decision_authority'=>'Synthetic authorized board','valid_from'=>'2026-01-01','valid_to'=>'2035-12-31','activity_kind_ids'=>[$this->kind],'account_prefixes'=>[$kind==='investment'?'551':'518']];
    }
    private function enroll(string $kind,int $line,string $token='capital-source'):array
    {
        $policy=$this->policy($kind,$line);$p=$this->capital->previewSource($this->supplier,$policy);return $this->capital->confirmSource($this->supplier,$policy,$p['input_hash'],'Synthetic explicit future release approval',$token,$this->actor);
    }
    public function testActualDepreciationAtomicallyReleasesSixtyPercentThrough901649():void
    {
        $this->enroll('investment',$this->posted('901','300000.00'));
        $result=$this->depreciation->bookYear($this->supplier,2026,['posted_by'=>$this->actor,'user_id'=>$this->actor]);self::assertSame([],$result['errors']);self::assertSame(99996.0,$result['total_accounting']);
        $rows=$this->capital->read($this->supplier)['sources'];self::assertCount(1,$rows);self::assertSame(5999760,$rows[0]['used_cents']);self::assertCount(1,$rows[0]['events']);
        self::assertSame(['901','649'],array_column($rows[0]['events'][0]['receipt']['lines'],'account_code'));self::assertSame(24000240,$rows[0]['available_cents']);
        $again=$this->depreciation->bookYear($this->supplier,2026,['posted_by'=>$this->actor,'user_id'=>$this->actor]);self::assertSame([],$again['errors']);self::assertSame($rows,$this->capital->read($this->supplier)['sources']);
    }
    public function testReversedEarlierInvestmentReleaseCannotBeMovedToANewerDepreciationCost():void
    {
        $this->enroll('investment',$this->posted('901','300000.00'));$first=$this->depreciation->bookYear($this->supplier,2026,['posted_by'=>$this->actor,'user_id'=>$this->actor]);self::assertSame([],$first['errors']);
        $event=$this->capital->read($this->supplier)['sources'][0]['events'][0];$preview=$this->capital->previewReverse($this->supplier,$event['id'],'2026-12-31');$this->capital->confirmReverse($this->supplier,$event['id'],'2026-12-31',$preview['input_hash'],'Synthetic controlled reversal of earlier investment use','reverse-investment',$this->actor);
        Bootstrap::buildContainer()->get(AccountingPeriodRepository::class)->create($this->supplier,2027,'2027-01-01','2027-12-31');
        $next=$this->depreciation->bookYear($this->supplier,2027,['posted_by'=>$this->actor,'user_id'=>$this->actor]);self::assertNotSame([],$next['errors']);self::assertSame(0,$next['booked']);
        $q=$this->pdo->prepare("SELECT COUNT(*) FROM depreciation_entries WHERE supplier_id=? AND fiscal_year=2027");$q->execute([$this->supplier]);self::assertSame(0,(int)$q->fetchColumn());self::assertSame(0,$this->capital->read($this->supplier)['sources'][0]['used_cents']);
    }
    /** Řízené storno investičního čerpání (901/649) tvoří s čerpáním neutrální pár: v podkladech posouzení J6 není ani jeden řádek, fond příjmů tedy nechybí. */
    public function testReversedInvestmentReleaseIsNeutralPairInJ6():void
    {
        $this->enroll('investment',$this->posted('901','300000.00'));$first=$this->depreciation->bookYear($this->supplier,2026,['posted_by'=>$this->actor,'user_id'=>$this->actor]);self::assertSame([],$first['errors']);
        $event=$this->capital->read($this->supplier)['sources'][0]['events'][0];
        $reader=Bootstrap::buildContainer()->get(\MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader::class);
        $revenues=fn():array=>array_column(array_filter($reader->page($this->supplier,$this->period,null,500)->rows,static fn(array $row):bool=>$row['kind']==='revenue'),'amount_cents');
        self::assertSame([$event['amount_cents']],$revenues());
        $preview=$this->capital->previewReverse($this->supplier,$event['id'],'2026-12-31');$this->capital->confirmReverse($this->supplier,$event['id'],'2026-12-31',$preview['input_hash'],'Synthetic controlled reversal','reverse-investment-j6',$this->actor);
        self::assertSame([],$revenues());
    }
    /** Účet zdroje a účet v osnově se liší jen velikostí písmen analytiky; osnova je nerozlišuje. */
    public function testCapitalSourceIgnoresLetterCaseOfAnalyticAccount():void
    {
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES (?,'518.a1','Synthetic analytic','expense')")->execute([$this->supplier]);
        $policy=$this->policy('fund',$this->posted('911','1000.00'));
        self::assertNotEmpty($this->capital->previewSource($this->supplier,['account_prefixes'=>['518.A']]+$policy)['input_hash']);
        $this->expectException(\MyInvoice\Service\Nonprofit\Capital\CapitalException::class);
        $this->capital->previewSource($this->supplier,['account_prefixes'=>['518.B']]+$policy);
    }
    public function testSourceRegistrationIsImmutableTenantBoundAndIdempotent():void
    {
        $line=$this->posted('901','300000.00');$policy=$this->policy('investment',$line);$p=$this->capital->previewSource($this->supplier,$policy);$source=$this->capital->confirmSource($this->supplier,$policy,$p['input_hash'],'Synthetic approved registration','registered',$this->actor);
        self::assertSame($source,$this->capital->confirmSource($this->supplier,$policy,$p['input_hash'],'Synthetic approved registration','registered',$this->actor));
        try{$this->capital->previewSource(1,$policy);self::fail('Foreign source cannot be registered');}catch(CapitalException $e){self::assertSame('nonprofit_capital_changed',$e->errorCode);}
        try{$this->pdo->prepare('UPDATE nonprofit_capital_sources SET amount_cents=1 WHERE supplier_id=? AND id=?')->execute([$this->supplier,$source['id']]);self::fail('Source must be append only');}catch(\PDOException $e){self::assertStringContainsString('nonprofit_capital_immutable',$e->getMessage());}
    }
    public function testFundDoesNotConvertUnknownExpenseClassificationIntoAuthoritativeModuleOrigin():void
    {
        $source=$this->enroll('fund',$this->posted('911','1000.00'));$cost=$this->posted('518','800.00','debit');$this->pdo->prepare("UPDATE journal_entry_line_dimensions SET assignment_origin='unknown' WHERE supplier_id=? AND line_id=? AND dimension_type_id=?")->execute([$this->supplier,$cost,$this->catalog['activity_kind']['id']]);$this->expectException(CapitalException::class);$this->capital->previewFund($this->supplier,$source['id'],$cost,40000,'2026-12-31');
    }
    public function testSourcePreviewBindsDimensionProvenanceAsWellAsTheNumericValues():void
    {
        $line=$this->posted('911','1000.00');$policy=$this->policy('fund',$line);$preview=$this->capital->previewSource($this->supplier,$policy);
        $this->pdo->prepare("UPDATE journal_entry_line_dimensions SET assignment_origin_ref='Synthetic changed provenance' WHERE supplier_id=? AND line_id=?")->execute([$this->supplier,$line]);
        $this->expectException(CapitalException::class);$this->capital->confirmSource($this->supplier,$policy,$preview['input_hash'],'Synthetic prior preview must not accept changed provenance','origin-cas',$this->actor);
    }
    private function fundUse(array $source,int $cost,int $amount,string $token='fund-use',string $date='2026-12-31'):array
    {
        $preview=$this->capital->previewFund($this->supplier,$source['id'],$cost,$amount,$date);
        return $this->capital->confirmFund($this->supplier,$source['id'],$cost,$amount,$date,$preview['input_hash'],'Synthetic authorized actual fund use',$token,$this->actor);
    }
    public function testActualFundUses911648AndSharesNativeCostCapacityAndReversal():void
    {
        $source=$this->enroll('fund',$this->posted('911','1000.00'));$cost=$this->posted('518','800.00','debit');$event=$this->fundUse($source,$cost,60000);
        self::assertSame(['911','648'],array_column($event['receipt']['lines'],'account_code'));$claims=(new CapitalCapacity($this->db))->costClaims($this->supplier,$cost);self::assertCount(1,$claims);self::assertSame('60000',$claims[0]['amount_cents']);self::assertSame($event['id'],$claims[0]['event_id']);self::assertSame(64,strlen($claims[0]['request_hash']));self::assertSame('60000',(new CapitalCapacity($this->db))->coveredCost($this->supplier,$cost));
        try{$this->capital->previewFund($this->supplier,$source['id'],$cost,20001,'2026-12-31');self::fail('Another source cannot exceed this native cost');}catch(CapitalException $e){self::assertSame('nonprofit_capital_cost_overcovered',$e->errorCode);}
        $otherCost=$this->posted('518','800.00','debit');
        try{$this->capital->previewFund($this->supplier,$source['id'],$otherCost,40001,'2026-12-31');self::fail('Fund source cannot become debit');}catch(CapitalException $e){self::assertSame('nonprofit_capital_source_overdrawn',$e->errorCode);}
        $income=$event['receipt']['lines'][1]['id'];
        try{(new \MyInvoice\Service\Accounting\Funding\NativeCostCoverage($this->db))->income($this->supplier,$income);self::fail('Own648release must not become another funding source');}catch(\MyInvoice\Service\Accounting\PostingException $e){self::assertSame('accounting_cost_coverage_source_invalid',$e->errorCode);}
        $preview=$this->capital->previewReverse($this->supplier,$event['id'],'2026-12-31');$reverse=$this->capital->confirmReverse($this->supplier,$event['id'],'2026-12-31',$preview['input_hash'],'Synthetic exact reversal','reverse-fund',$this->actor);
        self::assertSame('0',(new CapitalCapacity($this->db))->coveredCost($this->supplier,$cost));self::assertSame($event['id'],$reverse['original_id']);
        $q=$this->pdo->prepare('SELECT reversed_by FROM journal_entries WHERE supplier_id=? AND id=?');$q->execute([$this->supplier,$event['entry_id']]);self::assertSame($reverse['entry_id'],(int)$q->fetchColumn());
        self::assertSame(100000,$this->capital->read($this->supplier)['sources'][0]['available_cents']);
    }
    public function testAtomicReleaseFailureRollsBackTheActualDepreciationAndPreservesCallerWork():void
    {
        $this->enroll('investment',$this->posted('901','300000.00'));
        $this->pdo->prepare("DELETE FROM chart_of_accounts WHERE supplier_id=? AND account_code='649'")->execute([$this->supplier]);
        $result=$this->depreciation->bookYear($this->supplier,2026,['posted_by'=>$this->actor,'user_id'=>$this->actor]);self::assertNotSame([],$result['errors']);self::assertSame(0,$result['booked']);self::assertTrue($this->pdo->inTransaction());
        foreach([['depreciation_entries','supplier_id'],['nonprofit_capital_events','supplier_id']]as[$table,$column]){$q=$this->pdo->prepare('SELECT COUNT(*) FROM '.$table.' WHERE '.$column.'=?');$q->execute([$this->supplier]);self::assertSame(0,(int)$q->fetchColumn());}
        $q=$this->pdo->prepare("SELECT COUNT(*) FROM journal_entries WHERE supplier_id=? AND source_type='depreciation'");$q->execute([$this->supplier]);self::assertSame(0,(int)$q->fetchColumn());
        self::assertCount(1,$this->capital->read($this->supplier)['sources']);
    }
    public function testNative648DirectCoverageCannotBeUsedAgainByFund():void
    {
        $source=$this->enroll('fund',$this->posted('911','1000.00'));$entry=$this->posting->postDocument($this->supplier,'manual',null,[['account_code'=>'518','side'=>'debit','amount'=>'800.00','dimensions'=>$this->dimensions,'dimension_origins'=>array_fill_keys(array_keys($this->dimensions),['origin'=>'explicit','ref'=>null])],['account_code'=>'648','side'=>'credit','amount'=>'200.00','dimensions'=>$this->dimensions,'dimension_origins'=>array_fill_keys(array_keys($this->dimensions),['origin'=>'explicit','ref'=>null])],['account_code'=>'221','side'=>'credit','amount'=>'600.00','dimensions'=>$this->dimensions,'dimension_origins'=>array_fill_keys(array_keys($this->dimensions),['origin'=>'explicit','ref'=>null])]],['entry_date'=>'2026-01-01','description'=>'Synthetic directly matched fund coverage','posted'=>true,'posted_by'=>$this->actor]);
        $q=$this->pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code='518'");$q->execute([$this->supplier,$entry]);$cost=(int)$q->fetchColumn();
        self::assertSame(20000,(new \MyInvoice\Service\Accounting\Funding\NativeCostCoverage($this->db))->forCost($this->supplier,$cost)['covered_cents']);
        $this->expectException(CapitalException::class);$this->expectExceptionMessage('nekrytou');$this->capital->previewFund($this->supplier,$source['id'],$cost,60001,'2026-12-31');
    }
    public function testNativeDirectCoverageHonorsRedStornoAndRejectsAmbiguousMultipleCosts():void
    {
        $meta=['entry_date'=>'2026-01-01','description'=>'Synthetic coverage contra','posted'=>true,'posted_by'=>$this->actor];$dim=['dimensions'=>$this->dimensions,'dimension_origins'=>array_fill_keys(array_keys($this->dimensions),['origin'=>'explicit','ref'=>null])];
        $entry=$this->posting->postDocument($this->supplier,'manual',null,[['account_code'=>'518','side'=>'debit','amount'=>'800.00']+$dim,['account_code'=>'649','side'=>'credit','amount'=>'200.00']+$dim,['account_code'=>'648','side'=>'credit','amount'=>'50.00','is_red_storno'=>true]+$dim,['account_code'=>'221','side'=>'credit','amount'=>'650.00']+$dim],$meta);
        $q=$this->pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code='518'");$q->execute([$this->supplier,$entry]);$cost=(int)$q->fetchColumn();$proof=new \MyInvoice\Service\Accounting\Funding\NativeCostCoverage($this->db);self::assertSame(15000,$proof->forCost($this->supplier,$cost)['covered_cents']);
        $mixed=$this->posting->postDocument($this->supplier,'manual',null,[['account_code'=>'518','side'=>'debit','amount'=>'500.00']+$dim,['account_code'=>'551','side'=>'debit','amount'=>'300.00']+$dim,['account_code'=>'691','side'=>'credit','amount'=>'200.00']+$dim,['account_code'=>'221','side'=>'credit','amount'=>'600.00']+$dim],$meta);
        $q->execute([$this->supplier,$mixed]);$cost=(int)$q->fetchColumn();$this->expectException(\MyInvoice\Service\Accounting\PostingException::class);$this->expectExceptionMessage('více nákladových');$proof->forCost($this->supplier,$cost);
    }
    public function testMultipleInvestmentSourcesCannotRoundIntoMoreThanTheActualDepreciationCost():void
    {
        $this->pdo->prepare('UPDATE assets SET input_price=1000 WHERE supplier_id=? AND id=?')->execute([$this->supplier,$this->asset]);$this->enroll('investment',$this->posted('901','500.00'),'round-source-one');$this->enroll('investment',$this->posted('901','500.00'),'round-source-two');$asset=Bootstrap::buildContainer()->get(AssetRepository::class)->find($this->supplier,$this->asset);
        try{$this->depreciation->postAccountingEntry($this->supplier,$asset,['amount'=>0.01,'fiscal_year'=>2026,'residual_end'=>999.99,'months_count'=>1],'2026-12-31',['posted_by'=>$this->actor]);self::fail('Two rounded half-cent releases cannot finance a one-cent cost twice');}catch(\MyInvoice\Service\Accounting\PostingException $e){self::assertSame('nonprofit_capital_cost_overcovered',$e->errorCode);}
        $q=$this->pdo->prepare('SELECT COUNT(*) FROM nonprofit_capital_events WHERE supplier_id=?');$q->execute([$this->supplier]);self::assertSame(0,(int)$q->fetchColumn());$q=$this->pdo->prepare('SELECT COUNT(*) FROM depreciation_entries WHERE supplier_id=?');$q->execute([$this->supplier]);self::assertSame(0,(int)$q->fetchColumn());
    }
    public function testFundCannotBeReleasedBeforeItsRealSourceWasRecognized():void
    {
        $line=$this->posted('911','1000.00');$this->pdo->prepare('UPDATE journal_entries e JOIN journal_entry_lines l ON l.supplier_id=e.supplier_id AND l.entry_id=e.id SET e.entry_date="2026-12-31" WHERE l.supplier_id=? AND l.id=?')->execute([$this->supplier,$line]);$source=$this->enroll('fund',$line);$cost=$this->posted('518','800.00','debit');
        $this->expectException(CapitalException::class);$this->capital->previewFund($this->supplier,$source['id'],$cost,40000,'2026-06-30');
    }
    public function testNativeGenericReversalCannotChangeOwnedSourceOrActiveCost():void
    {
        $line=$this->posted('911','1000.00');$source=$this->enroll('fund',$line);$cost=$this->posted('518','800.00','debit');$event=$this->fundUse($source,$cost,40000);$q=$this->pdo->prepare('SELECT entry_id FROM journal_entry_lines WHERE supplier_id=? AND id IN (?,?) ORDER BY id');$q->execute([$this->supplier,$line,$cost]);$entries=$q->fetchAll(PDO::FETCH_COLUMN);$entries[]=$event['entry_id'];
        foreach($entries as$entry){try{$this->posting->reverse($this->supplier,(int)$entry,['entry_date'=>'2026-12-31','posted_by'=>$this->actor]);self::fail('Generic native reversal cannot bypass the capital owner');}catch(\MyInvoice\Service\Accounting\PostingException $e){self::assertSame('nonprofit_capital_source_in_use',$e->errorCode);}}
        self::assertSame(40000,$this->capital->read($this->supplier)['sources'][0]['used_cents']);
    }
    public function testOwnedPostedEntryNoOpKeepsExactNativeIdentityAndMetadata():void
    {
        $line=$this->posted('911','1000.00');$this->enroll('fund',$line);
        $q=$this->pdo->prepare('SELECT entry_id FROM journal_entry_lines WHERE supplier_id=? AND id=?');$q->execute([$this->supplier,$line]);$entry=(int)$q->fetchColumn();
        $repo=Bootstrap::buildContainer()->get(\MyInvoice\Repository\JournalEntryRepository::class);$before=$repo->findForUpdate($entry,$this->supplier);
        self::assertFalse($repo->markPosted($entry,$this->supplier,null));self::assertSame($before,$repo->findForUpdate($entry,$this->supplier));
    }
    public function testOwnedCapitalReferencesRejectPhysicalMutationBeforeAnySourceChange():void
    {
        $line=$this->posted('911','1000.00');$this->enroll('fund',$line);$q=$this->pdo->prepare('SELECT entry_id FROM journal_entry_lines WHERE supplier_id=? AND id=?');$q->execute([$this->supplier,$line]);$entry=(int)$q->fetchColumn();
        $context=new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db);
        foreach([fn()=>$context->assertEntriesMutable($this->supplier,[$entry]),fn()=>$context->assertLinesMutable($this->supplier,[$line])]as$write){try{$write();self::fail('Owned capital source must reject physical mutation');}catch(\MyInvoice\Service\Accounting\PostingException $e){self::assertSame('nonprofit_capital_source_in_use',$e->errorCode);}}
        self::assertSame(100000,$this->capital->read($this->supplier)['sources'][0]['available_cents']);
    }
    public function testDescriptionEditCannotInvalidateTheFrozenCapitalSourceProof():void
    {
        $line=$this->posted('911','1000.00');$this->enroll('fund',$line);$q=$this->pdo->prepare('SELECT entry_id FROM journal_entry_lines WHERE supplier_id=? AND id=?');$q->execute([$this->supplier,$line]);$entry=(int)$q->fetchColumn();
        try{Bootstrap::buildContainer()->get(\MyInvoice\Repository\JournalEntryRepository::class)->updateDescription($entry,$this->supplier,'Synthetic changed evidence',$this->actor);self::fail('Changed description must not invalidate a capital source');}catch(\MyInvoice\Service\Accounting\PostingException $e){self::assertSame('nonprofit_capital_source_in_use',$e->errorCode);}
    }
    public function testInvestmentSourceRejectsNativeTechnicalImprovementBeforeChangingItsValuation():void
    {
        $this->enroll('investment',$this->posted('901','300000.00'));
        $assets=Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Assets\AssetService::class);
        try{$assets->addImprovement($this->supplier,$this->asset,['completed_on'=>'2026-06-01','amount'=>'1000.00','description'=>'Synthetic technical improvement']);self::fail('Frozen investment valuation must reject technical improvement before persistence');}catch(\MyInvoice\Service\Accounting\Assets\AssetException $e){self::assertSame('nonprofit_capital_asset_basis_in_use',$e->errorCode);}
        self::assertSame(30000000,$this->capital->read($this->supplier)['sources'][0]['available_cents']);
        $q=$this->pdo->prepare('SELECT COUNT(*) FROM asset_improvements WHERE supplier_id=? AND asset_id=?');$q->execute([$this->supplier,$this->asset]);self::assertSame(0,(int)$q->fetchColumn());
    }
    public function testInvestmentSourceKeepsExistingNativeImprovementAndFrozenOpeningValuation():void
    {
        $assets=Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Assets\AssetService::class);
        $improvement=$assets->addImprovement($this->supplier,$this->asset,['completed_on'=>'2026-01-01','amount'=>'1000.00']);$this->enroll('investment',$this->posted('901','300000.00'));
        foreach([fn()=>$assets->deleteImprovement($this->supplier,$this->asset,$improvement['improvement']['id'])]as$write){try{$write();self::fail('Native mutation must retain the investment source valuation');}catch(\MyInvoice\Service\Accounting\Assets\AssetException $e){self::assertSame('nonprofit_capital_asset_basis_in_use',$e->errorCode);}}
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type)VALUES(?,'042','Synthetic acquisition','asset')")->execute([$this->supplier]);
        $assets->update($this->supplier,$this->asset,['name'=>'Synthetic reviewed equipment name']);
        self::assertSame(50100000,$this->capital->read($this->supplier)['sources'][0]['source']['basis']['asset']['valuation_cents']);
    }
    public function testDirectNativeDimensionInsertCannotAddAssignmentsToAnOwnedCapitalSource():void
    {
        $line=$this->posted('911','1000.00');$this->enroll('fund',$line);$dimensions=new DimensionAssignmentRepository($this->db);
        $this->pdo->prepare("INSERT INTO dimension_types(supplier_id,code,name)VALUES(?,'CAPITAL-EXTRA','Synthetic extra classification')")->execute([$this->supplier]);$type=(int)$this->pdo->lastInsertId();$this->pdo->prepare("INSERT INTO dimension_values(supplier_id,type_id,code,name)VALUES(?,?,'EXTRA','Synthetic extra value')")->execute([$this->supplier,$type]);$value=(int)$this->pdo->lastInsertId();
        try{$dimensions->insertLineDimensions($this->supplier,$line,[$type=>$value],[$type=>['origin'=>'explicit','ref'=>null]]);self::fail('Direct native dimension insertion must retain capital source evidence');}catch(\MyInvoice\Service\Accounting\PostingException $e){self::assertSame('nonprofit_capital_source_in_use',$e->errorCode);}
        self::assertSame($this->dimensions,$dimensions->lineDimensions($this->supplier,[$line],true)[$line]);
    }
    public function testActualActionRequiresSessionAndValidatesEveryConfirmationField():void
    {
        $action=Bootstrap::buildContainer()->get(\MyInvoice\Action\Nonprofit\CapitalAction::class);$policy=$this->policy('fund',$this->posted('911','1000.00'));$valid=['operation'=>'register','policy'=>$policy,'input_hash'=>str_repeat('a',64),'reason'=>'Synthetic authorized review','idempotency_key'=>'capital-action'];$request=(new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST','/api/accounting/nonprofit-capital/confirm')->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID,$this->supplier)->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER,['id'=>$this->actor,'role'=>'admin']);
        foreach(['bearer',null]as$method)self::assertSame(403,$action->confirm($request->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD,$method)->withParsedBody($valid),new \Slim\Psr7\Response())->getStatusCode());$request=$request->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD,'session');
        foreach([['policy'=>null],['operation'=>'unknown'],['input_hash'=>null],['reason'=>[]],['extra'=>true]]as$invalid){$response=$action->confirm($request->withParsedBody(array_replace($valid,$invalid)),new \Slim\Psr7\Response());self::assertSame(422,$response->getStatusCode(),(string)$response->getBody());}
        $response=$action->preview($request->withParsedBody(['operation'=>'register','policy'=>$policy]),new \Slim\Psr7\Response());self::assertSame(200,$response->getStatusCode(),(string)$response->getBody());self::assertSame([],$this->capital->read($this->supplier)['sources']);
    }
    public function testHumanChoicesReadWithoutRowLocks():void
    {
        $this->posted('911','1000.00');
        $this->posted('518','800.00','debit');
        $lockedRows=function():int{
            // InnoDB obnovuje cache INNODB_TRX nejvýš po 100 ms, pod zátěží CI i později.
            // Počet se bere, až se dvě čtení po sobě shodnou, jinak by „před" mohlo nést
            // ještě stav bez zámků z vložení zápisů výše.
            $read=fn():int=>(int)$this->pdo->query('SELECT trx_rows_locked FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id=CONNECTION_ID()')->fetchColumn();
            usleep(150000);
            $last=$read();
            for($i=0;$i<20;$i++){
                usleep(150000);
                $now=$read();
                if($now===$last){return $now;}
                $last=$now;
            }
            return $last;
        };
        $before=$lockedRows();
        $choices=(new \MyInvoice\Service\Nonprofit\Capital\CapitalChoices($this->db))->read($this->supplier,$this->period);
        self::assertNotSame([],$choices['sources']);
        self::assertSame($before,$lockedRows(),'Čtení výběrů kapitálu nesmí zamykat řádky.');
    }
    public function testHumanChoicesAreTenantScopedSearchableAndRemoveAlreadyOwnedSources():void
    {
        $line=$this->posted('911','1000.00');$cost=$this->posted('518','800.00','debit');$choices=new \MyInvoice\Service\Nonprofit\Capital\CapitalChoices($this->db);$one=$choices->read($this->supplier,$this->period,['provider_search'=>'capital donor']);self::assertSame([$line],array_column($one['sources'],'id'));self::assertSame([$cost],array_column($one['costs'],'id'));self::assertSame([$this->provider],array_column($one['providers'],'id'));self::assertContains($this->asset,array_column($one['assets'],'id'));self::assertFalse($one['sources_more']);
        $this->enroll('fund',$line);self::assertSame([],$choices->read($this->supplier,$this->period)['sources']);self::assertSame([],$choices->read($this->supplier,$this->period,['provider_search'=>'%'])['providers']);
        $this->expectException(CapitalException::class);$choices->read(1,$this->period);
    }
    private function pendingFundProof():array
    {
        $source=$this->enroll('fund',$this->posted('911','1000.00'));$cost=$this->posted('518','800.00','debit');$preview=$this->capital->previewFund($this->supplier,$source['id'],$cost,40000,'2026-12-31');
        $request=['action'=>'release','source_id'=>$source['id'],'intent'=>$preview['intent'],'input_hash'=>$preview['input_hash'],'reason'=>'Synthetic pending native owner command','actor'=>$this->actor,'plan'=>$preview['plan']];
        $command=(new \MyInvoice\Service\Nonprofit\Capital\CapitalRepository($this->db))->appendCommand($this->supplier,'pending-proof',$request,$this->actor);
        return [$command,\MyInvoice\Service\Nonprofit\Capital\CapitalJournalProof::fromPending($this->db,$this->capital,$this->supplier,$command)];
    }
    public function testLiveProofBindsExactJournalAndRejectsSerializationAndAnotherConnection():void
    {
        [, $proof]=$this->pendingFundProof();$journal=$proof->journal($this->db);self::assertSame([],$proof->indices($this->db,$journal['header'],$journal['lines']));
        try{serialize($proof);self::fail('Live proof must not be serializable');}catch(\LogicException){self::assertTrue(true);}
        $other=Connection::withoutSharedTestConnection(fn()=>new Connection(Bootstrap::buildContainer()->get(\MyInvoice\Infrastructure\Config\Config::class)));
        try{$proof->journal($other);self::fail('Proof cannot cross PDO owners');}catch(\LogicException){self::assertTrue(true);}
        $lines=$journal['lines'];$lines[0]['amount']='400.01';
        $this->expectException(CapitalException::class);$proof->indices($this->db,$journal['header'],$lines);
    }
    public function testProofCannotSurviveRollbackOrBeConsumedTwice():void
    {
        [$command,$old]=$this->pendingFundProof();$this->pdo->exec('SAVEPOINT before_new_proof');$invalid=\MyInvoice\Service\Nonprofit\Capital\CapitalJournalProof::fromPending($this->db,$this->capital,$this->supplier,$command);$this->pdo->exec('ROLLBACK TO SAVEPOINT before_new_proof');
        try{$invalid->journal($this->db);self::fail('Rollback must invalidate proof epoch');}catch(\LogicException){self::assertTrue(true);}
        $proof=\MyInvoice\Service\Nonprofit\Capital\CapitalJournalProof::fromPending($this->db,$this->capital,$this->supplier,$command);$journal=Bootstrap::buildContainer()->get(\MyInvoice\Repository\JournalEntryRepository::class);$entry=$journal->insertNonprofitCapital($proof);self::assertGreaterThan(0,$entry);self::assertCount(1,$this->capital->canonicalEvents($this->supplier));
        $this->expectException(\LogicException::class);$journal->insertNonprofitCapital($proof);
    }
    public function testCompletionRejectsPersistedHeaderDifferentFromTheAuthorizedCommand():void
    {
        [, $proof]=$this->pendingFundProof();$journal=$proof->journal($this->db);$journal['header']['description']='Synthetic injected different authorization';$repo=Bootstrap::buildContainer()->get(\MyInvoice\Repository\JournalEntryRepository::class);$entry=(new \ReflectionMethod($repo,'persistJournal'))->invoke($repo,$journal['header'],$journal['lines']);$this->expectException(CapitalException::class);$proof->complete($this->db,$entry);
    }
    public function testActualClientDeleteRetainsHistoricalCapitalProviderInClosedPeriod():void
    {
        $this->enroll('fund',$this->posted('911','1000.00'));$this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier,$this->period]);$request=(new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('DELETE','/api/clients/'.$this->provider)->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID,$this->supplier)->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER,['id'=>$this->actor,'role'=>'admin']);$response=Bootstrap::buildContainer()->get(\MyInvoice\Action\Client\DeleteClientAction::class)->__invoke($request,new \Slim\Psr7\Response(),['id'=>(string)$this->provider]);self::assertSame(409,$response->getStatusCode(),(string)$response->getBody());$q=$this->pdo->prepare('SELECT id FROM clients WHERE supplier_id=? AND id=?');$q->execute([$this->supplier,$this->provider]);self::assertSame($this->provider,(int)$q->fetchColumn());
    }
    public function testGenericReplaceCannotConvertAnUnrelatedEntryIntoCapitalOwner():void
    {
        [, $proof]=$this->pendingFundProof();$line=$this->posted('518','400.00','debit');$q=$this->pdo->prepare('SELECT entry_id FROM journal_entry_lines WHERE supplier_id=? AND id=?');$q->execute([$this->supplier,$line]);$entry=(int)$q->fetchColumn();$journal=$proof->journal($this->db);$repo=Bootstrap::buildContainer()->get(\MyInvoice\Repository\JournalEntryRepository::class);try{$repo->replace($entry,$journal['header'],$journal['lines']);self::fail('Reserved owner source cannot be forged through generic replacement');}catch(\MyInvoice\Service\Accounting\PostingException $e){self::assertSame('nonprofit_capital_owner_required',$e->errorCode);}
    }
    public function testGenericInsertCannotForgeTheNativeCapitalOwner():void
    {
        [, $proof]=$this->pendingFundProof();$journal=$proof->journal($this->db);$this->expectException(\MyInvoice\Service\Accounting\PostingException::class);$this->expectExceptionMessage('živý účetní proof');Bootstrap::buildContainer()->get(\MyInvoice\Repository\JournalEntryRepository::class)->insert($journal['header'],$journal['lines']);
    }
    public function testFullCloneKeepsCapitalSourceConditionsNativeUseAndExactReversal():void
    {
        foreach(['accounting_securities_debt_lots','property_funding_operations']as$table)self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn());
        $policy=$this->policy('fund',$this->posted('911','1000.00'));$policy['title']='Synthetic capital donor private source';$policy['evidence']='Synthetic capital donor capital-private@example.test purpose proof';$policy['capital_endowment']=true;$p=$this->capital->previewSource($this->supplier,$policy);$fund=$this->capital->confirmSource($this->supplier,$policy,$p['input_hash'],'Synthetic capital donor capital-private@example.test decision','clone-source',$this->actor);$cost=$this->posted('518','800.00','debit');$first=$this->fundUse($fund,$cost,20000,'clone-first-use');$reverse=$this->capital->previewReverse($this->supplier,$first['id'],'2026-12-31');$this->capital->confirmReverse($this->supplier,$first['id'],'2026-12-31',$reverse['input_hash'],'Synthetic capital donor private correction','clone-reverse',$this->actor);$this->fundUse($fund,$cost,60000,'clone-second-use');
        $this->enroll('investment',$this->posted('901','300000.00'),'clone-investment');$result=$this->depreciation->bookYear($this->supplier,2026,['posted_by'=>$this->actor]);self::assertSame([],$result['errors']);$before=$this->capital->read($this->supplier);
        // A2: legacy revize J6 potvrzená podle pravidel čtečky BASE se v klonu ověří a přepíše podle svých pravidel, ne nejnovějších.
        $j6=Bootstrap::buildContainer();$j6->set(Connection::class,$this->db);
        $legacy=$this->appendLegacyBaseRevision($j6,$this->supplier,$this->period,$this->actor,$this->kind,
            static fn(array $source):array=>$source['kind']==='expense'?['title'=>'cost','deductible_cents'=>$source['amount_cents'],'legal_basis'=>'zdp_24_1','evidence'=>'Synthetic legacy expense']
                :['title'=>'other_taxable','evidence'=>'Synthetic legacy revenue'],'legacy-base-clone');
        $this->pdo->commit();
        (new \MyInvoice\Service\Anonymization\AnonymizationService($this->cloneConfig))->run(new \MyInvoice\Service\Anonymization\AnonymizationOptions(source:$this->cloneSource,target:$this->cloneTarget,seed:'synthetic-capital-clone'),static function():void{});
        $data=$this->cloneConfig->all();$data['db']['name']=$this->cloneTarget;$target=Connection::withoutSharedTestConnection(fn()=>new Connection(new \MyInvoice\Infrastructure\Config\Config($data)));
        try{$c=Bootstrap::buildContainer();$c->set(Connection::class,$target);$service=new CapitalService($target,$c->get(PostingService::class));$after=$service->read($this->supplier);self::assertSame(array_column($before['sources'],'used_cents'),array_column($after['sources'],'used_cents'));self::assertSame(array_column($before['sources'],'available_cents'),array_column($after['sources'],'available_cents'));self::assertSame('60000',(new CapitalCapacity($target))->coveredCost($this->supplier,$cost));
            $row=$target->pdo()->query('SELECT input_hash,snapshot_json FROM nonprofit_tax_assessments WHERE id='.(int)$legacy['id'])->fetch(PDO::FETCH_ASSOC);
            self::assertArrayNotHasKey(\MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules::KEY,json_decode($row['snapshot_json'],true,flags:JSON_THROW_ON_ERROR));
            self::assertSame($c->get(\MyInvoice\Repository\NonprofitTaxSourceRepository::class)->snapshot($this->supplier,$this->period,false,\MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules::BASE)['input_hash'],
                $row['input_hash'],'Klon zachová aktuálnost legacy revize BASE.');
            self::assertTrue(json_decode((string)$target->pdo()->query('SELECT policy_json FROM nonprofit_capital_sources WHERE id='.(int)$fund['id'])->fetchColumn(),true,flags:JSON_THROW_ON_ERROR)['capital_endowment']??null,'Klon zachová fond kapitálového dovybavení.');
            $dump='';foreach(['nonprofit_capital_sources','nonprofit_capital_events','nonprofit_capital_commands']as$table)$dump.=json_encode($target->pdo()->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);self::assertStringNotContainsString('capital-private@example.test',$dump);self::assertStringNotContainsString('Synthetic capital donor',$dump);
            try{$service->previewFund($this->supplier,$fund['id'],$cost,20001,'2026-12-31');self::fail('Clone retains actual cost capacity');}catch(CapitalException $e){self::assertSame('nonprofit_capital_cost_overcovered',$e->errorCode);}
        }finally{$target->close();}
    }
    /**
     * J6 období stránkovanou cestou: přijetí na fond (911) a čerpání modulu fondů původní posouzení odmítá.
     * Dar 682 je osvobozený a financuje náklad, přijetí na fond se posoudí jako částka, která není příjmem.
     *
     * @param list<array{anchor:string,members:list<string>,evidence:string}> $pools
     */
    private function taxAssessment(int $gift,int $cost,int $funded,string $key,array $pools=[]):int
    {
        return $this->confirmPagedJ6(Bootstrap::buildContainer(),$this->supplier,$this->period,$this->actor,['kind'=>'narrow_vpp','evidence'=>'Synthetic nonprofit statutes'],null,
            [$this->kind=>['evidence'=>'Synthetic documented activity']],
            static fn(array $row):array=>match(true){
                $row['kind']==='expense'=>['title'=>'cost','deductible_cents'=>$row['amount_cents'],'legal_basis'=>'zdp_24_1','evidence'=>'Synthetic expense'],
                $row['kind']==='receipt'=>['title'=>'not_income','evidence'=>'Synthetic approved fund allocation'],
                $row['line_id']===$gift=>['title'=>'gift','facts'=>['claim_exemption'=>true,'qualifying_purpose'=>true,'election_evidence'=>'Synthetic binding original gift election'],'evidence'=>'Synthetic original gift'],
                default=>['title'=>'other_taxable','evidence'=>'Synthetic separate actual fund release'],
            },$key,[['source_id'=>'line:'.$gift,'cost_id'=>'line:'.$cost,'amount_cents'=>$funded,'evidence'=>'Synthetic original donor funding allocation']],$pools);
    }
    public function testJ6Then911CannotOvercoverAndWholePeriodRefreshExcludesOnlyItsOldClaim():void
    {
        $source=$this->enroll('fund',$this->posted('911','1000.00'));$gift=$this->posted('682','1000.00');$cost=$this->posted('518','800.00','debit');
        $first=$this->taxAssessment($gift,$cost,40000,'j6-first');
        try{$this->capital->previewFund($this->supplier,$source['id'],$cost,40001,'2026-12-31');self::fail('911 must include earlier native J6 use');}catch(CapitalException $e){self::assertSame('nonprofit_capital_cost_overcovered',$e->errorCode);}
        $this->fundUse($source,$cost,40000);
        $current=$this->taxAssessment($gift,$cost,40000,'j6-refresh');self::assertGreaterThan($first,$current);
        self::assertSame('80000',(new \MyInvoice\Service\Accounting\Funding\CostCoverage($this->db))->claimed($this->supplier,$cost));
    }
    /** Strop faktury v J6 počítá i krytí z fondu 911: faktura 800, dobropis 300 platný v posuzovaném roce, z fondu kryto 300, na J6 zbývá 200. */
    public function testInvoiceCeilingInJ6IncludesActual911Use():void
    {
        $purchase=function(?int $parent):int{$this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,vendor_invoice_number,document_kind,parent_purchase_invoice_id,issue_date,due_date,received_at,currency_id,vendor_snapshot,created_by)VALUES(?,?,?,?,?,'2026-01-01','2026-01-15','2026-01-01',?,'{}',?)")->execute([$this->supplier,$this->provider,'SYNTHETIC-'.bin2hex(random_bytes(4)),$parent===null?'invoice':'credit_note',$parent,(int)$this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn(),$this->actor]);return (int)$this->pdo->lastInsertId();};
        $post=function(int $source,string $amount,bool $red):array{$lines=[];foreach(['518'=>'debit','221'=>'credit']as$code=>$side)$lines[]=['account_code'=>(string)$code,'side'=>$side,'amount'=>$amount,'is_red_storno'=>$red,'dimensions'=>$this->dimensions,'dimension_origins'=>array_fill_keys(array_keys($this->dimensions),['origin'=>'explicit','ref'=>null])];$entry=$this->posting->postDocument($this->supplier,'purchase_invoice',$source,$lines,['entry_date'=>'2026-01-01','description'=>'Synthetic purchase','posted'=>true,'posted_by'=>$this->actor]);return [$entry,(int)$this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.entry_id={$entry} AND a.account_code='518'")->fetchColumn()];};
        $source=$this->enroll('fund',$this->posted('911','1000.00'));$gift=$this->posted('682','1000.00');$invoice=$purchase(null);[,$cost]=$post($invoice,'800.00',false);[$noteEntry,$note]=$post($purchase($invoice),'300.00',true);$foreign=$this->posted('518','800.00','debit');
        Bootstrap::buildContainer()->get(AccountingPeriodRepository::class)->create($this->supplier,2027,'2027-01-01','2027-12-31');$this->posting->reverse($this->supplier,$noteEntry,['entry_date'=>'2027-02-01','posted_by'=>$this->actor,'user_id'=>$this->actor]);
        $this->fundUse($source,$cost,30000);$pool=['anchor'=>'line:'.$cost,'members'=>['line:'.$cost,'line:'.$note,'line:'.$foreign],'evidence'=>'Synthetic corrected purchase with another cost'];
        try{$this->taxAssessment($gift,$cost,20001,'j6-over-invoice',[$pool]);self::fail('Invoice ceiling must include actual 911 use');}catch(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_cost_overcovered',$e->errorCode);}
        self::assertGreaterThan(0,$this->taxAssessment($gift,$cost,20000,'j6-within-invoice',[$pool]));
        try{$this->capital->previewFund($this->supplier,$source['id'],$cost,1,'2026-12-31');self::fail('911 must respect the corrected cost after J6');}catch(CapitalException $e){self::assertSame('nonprofit_capital_cost_overcovered',$e->errorCode);}
    }
    /** Skutečné použití fondu 911 na loňský řádek faktury snižuje, kolik jde v J6 čerpat na její letošní nové zaúčtování. */
    public function testEarlierActual911UseLowersCeilingOfRepostedInvoice():void
    {
        $purchase=function(?int $parent):int{$this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,vendor_invoice_number,document_kind,parent_purchase_invoice_id,issue_date,due_date,received_at,currency_id,vendor_snapshot,created_by)VALUES(?,?,?,?,?,'2026-01-01','2026-01-15','2026-01-01',(SELECT id FROM currencies ORDER BY id LIMIT 1),'{}',?)")->execute([$this->supplier,$this->provider,'SYNTHETIC-'.bin2hex(random_bytes(4)),$parent===null?'invoice':'credit_note',$parent,$this->actor]);return (int)$this->pdo->lastInsertId();};
        $adopt=function(int $document,int $line):int{$entry=(int)$this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id='.$line)->fetchColumn();$this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id,doc_type,doc_id,entry_id)VALUES(?,'purchase_invoice',?,?)")->execute([$this->supplier,$document,$entry]);return $entry;};
        // Metodika J6 končí rokem 2026, rok se proto rozdělí na dvě období.
        $this->pdo->prepare("UPDATE accounting_periods SET ends_on='2026-06-30' WHERE id=?")->execute([$this->period]);
        $source=$this->enroll('fund',$this->posted('911','1000.00'));$invoice=$purchase(null);$kept=$this->posted('518','800.00','debit');$adopt($invoice,$kept);$first=$adopt($invoice,$this->posted('518','100.00','debit'));
        $adopt($purchase($invoice),$this->posted('518','500.00'));$this->fundUse($source,$kept,30000,date:'2026-06-30');
        $this->period=Bootstrap::buildContainer()->get(AccountingPeriodRepository::class)->create($this->supplier,2027,'2026-07-01','2026-12-31');
        $reversal=$this->posting->reverse($this->supplier,$first,['entry_date'=>'2026-08-01','posted_by'=>$this->actor,'user_id'=>$this->actor]);$storno=(int)$this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.entry_id={$reversal} AND a.account_code='518'")->fetchColumn();
        $gift=$this->posted('682','1000.00','credit','2026-09-01');$second=$this->posted('518','100.00','debit','2026-09-01');$adopt($invoice,$second);$foreign=$this->posted('518','800.00','debit','2026-09-01');
        // Faktura po opravách stojí 400 (800 + 100 − 500 − 100 + 100), 300 z ní kryl fond 911.
        $pools=[['anchor'=>'line:'.$second,'members'=>['line:'.$second,'line:'.$foreign],'evidence'=>'Synthetic reposted invoice with another cost'],['anchor'=>'line:'.$storno,'members'=>['line:'.$storno],'evidence'=>'Synthetic reversal of the earlier posting']];
        self::assertGreaterThan(0,$this->taxAssessment($gift,$second,10000,'j6-within-reposted',$pools));
        try{$this->capital->previewFund($this->supplier,$source['id'],$kept,1,'2026-06-30');self::fail('911 must respect funding in the later period');}catch(CapitalException $e){self::assertSame('nonprofit_capital_cost_overcovered',$e->errorCode);}
        $adopt($purchase($invoice),$this->posted('518','1.00','credit','2026-06-30'));
        try{$this->taxAssessment($gift,$second,10000,'j6-over-reposted',$pools);self::fail('Earlier 911 use must count toward the reposted invoice');}catch(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_cost_overcovered',$e->errorCode);}
    }
    /** Storno loňského zápisu patří do fondu jen z oprav i tehdy, když nové letošní zaúčtování téže faktury kryje fond 911. */
    public function testReversalOfEarlierPostingStaysApartFromRepostedCostCoveredByFund():void
    {
        $purchase=function(?int $parent):int{$this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,vendor_invoice_number,document_kind,parent_purchase_invoice_id,issue_date,due_date,received_at,currency_id,vendor_snapshot,created_by)VALUES(?,?,?,?,?,'2026-01-01','2026-01-15','2026-01-01',(SELECT id FROM currencies ORDER BY id LIMIT 1),'{}',?)")->execute([$this->supplier,$this->provider,'SYNTHETIC-'.bin2hex(random_bytes(4)),$parent===null?'invoice':'credit_note',$parent,$this->actor]);return (int)$this->pdo->lastInsertId();};
        $adopt=function(int $document,int $line):int{$entry=(int)$this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id='.$line)->fetchColumn();$this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id,doc_type,doc_id,entry_id)VALUES(?,'purchase_invoice',?,?)")->execute([$this->supplier,$document,$entry]);return $entry;};
        // Metodika J6 končí rokem 2026, rok se proto rozdělí na dvě období.
        $this->pdo->prepare("UPDATE accounting_periods SET ends_on='2026-06-30' WHERE id=?")->execute([$this->period]);
        $invoice=$purchase(null);$first=$adopt($invoice,$this->posted('518','100.00','debit'));
        $this->period=Bootstrap::buildContainer()->get(AccountingPeriodRepository::class)->create($this->supplier,2027,'2026-07-01','2026-12-31');
        $reversal=$this->posting->reverse($this->supplier,$first,['entry_date'=>'2026-08-01','posted_by'=>$this->actor,'user_id'=>$this->actor]);$storno=(int)$this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.entry_id={$reversal} AND a.account_code='518'")->fetchColumn();
        $gift=$this->posted('682','1000.00','credit','2026-09-01');$second=$this->posted('518','100.00','debit','2026-09-01');$adopt($invoice,$second);$foreign=$this->posted('518','800.00','debit','2026-09-01');
        $this->fundUse($this->enroll('fund',$this->posted('911','1000.00','credit','2026-09-01')),$second,10000,date:'2026-12-31');
        $drawn=['anchor'=>'line:'.$foreign,'members'=>['line:'.$foreign],'evidence'=>'Synthetic funded cost'];
        self::assertGreaterThan(0,$this->taxAssessment($gift,$foreign,10000,'j6-reversal-apart',[$drawn,['anchor'=>'line:'.$storno,'members'=>['line:'.$storno],'evidence'=>'Synthetic reversal of the earlier posting']]));
        try{$this->taxAssessment($gift,$foreign,10000,'j6-reversal-pooled',[['members'=>['line:'.$foreign,'line:'.$storno]]+$drawn]);self::fail('Reversal of an earlier cost must not lower the funded cost');}catch(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_tax_review_required',$e->errorCode);}
    }
    public function testFundPreviewBindsExactOtherCapitalClaimsEvenWhenTheirAmountStaysTheSame():void
    {
        $one=$this->enroll('fund',$this->posted('911','1000.00'),'capital-source-one');$two=$this->enroll('fund',$this->posted('911','1000.00'),'capital-source-two');$cost=$this->posted('518','800.00','debit');$event=$this->fundUse($one,$cost,40000,'capital-first-claim');$preview=$this->capital->previewFund($this->supplier,$two['id'],$cost,20000,'2026-12-31');$reverse=$this->capital->previewReverse($this->supplier,$event['id'],'2026-12-31');$this->capital->confirmReverse($this->supplier,$event['id'],'2026-12-31',$reverse['input_hash'],'Synthetic reviewed replacement of original capital claim','replace-old-claim',$this->actor);$this->fundUse($one,$cost,40000,'capital-replacement-claim');self::assertSame('40000',(new CapitalCapacity($this->db))->coveredCost($this->supplier,$cost));
        $this->expectException(CapitalException::class);$this->capital->confirmFund($this->supplier,$two['id'],$cost,20000,'2026-12-31',$preview['input_hash'],'Synthetic stale source-two preview must be rejected','stale-capital-preview',$this->actor);
    }
    public function testFundConfirmationBindsTheExactSharedCostPoolEvidence():void
    {
        $source=$this->enroll('fund',$this->posted('911','1000.00'));$gift=$this->posted('682','1000.00');$cost=$this->posted('518','800.00','debit');$other=$this->posted('518','200.00','debit');
        $pool=['anchor'=>'line:'.$cost,'members'=>['line:'.$cost,'line:'.$other],'evidence'=>'Synthetic original combined eligible costpool'];
        $this->taxAssessment($gift,$cost,40000,'original-pool',[$pool]);
        $preview=$this->capital->previewFund($this->supplier,$source['id'],$cost,20000,'2026-12-31');$pool['evidence']='Synthetic newly reviewed legal pool evidence';$this->taxAssessment($gift,$cost,40000,'updated-pool',[$pool]);
        $this->expectException(CapitalException::class);$this->capital->confirmFund($this->supplier,$source['id'],$cost,20000,'2026-12-31',$preview['input_hash'],'Synthetic outdated earlier preview must be rejected','old-pool-preview',$this->actor);
    }
    public function test911ThenJ6CannotOvercoverTheSameActualCost():void
    {
        $source=$this->enroll('fund',$this->posted('911','1000.00'));$gift=$this->posted('682','1000.00');$cost=$this->posted('518','800.00','debit');$this->fundUse($source,$cost,40000);
        try{$this->taxAssessment($gift,$cost,40001,'j6-overcover');self::fail('J6 must include earlier actual911648 use');}catch(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_cost_overcovered',$e->errorCode);}
        $this->taxAssessment($gift,$cost,40000,'j6-after-911');
        self::assertSame('80000',(new \MyInvoice\Service\Accounting\Funding\CostCoverage($this->db))->claimed($this->supplier,$cost));
    }
}
