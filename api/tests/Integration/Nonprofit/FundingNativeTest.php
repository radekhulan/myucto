<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Nonprofit;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\Nonprofit\FundingRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Nonprofit\Funding\FundingService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;
final class FundingNativeTest extends TestCase
{
    use IsolatedSupplierTrait;
    private PDO $pdo;
    private FundingService $funding;
    private NonprofitTaxAssessmentService $tax;
    private FundingRepository $repository;
    private int $supplier;
    private int $period;
    private int $actor;
    private int $kind;
    private int $provider;
    private array $catalog;
    private array $accounts=[];
    private array $policy;
    private array $assessment;
    private array $receipt;
    private ?Connection $cloneConnection=null;
    private ?PDO $cloneServer=null;
    private ?string $cloneSource=null;
    private ?string $cloneTarget=null;
    private ?\MyInvoice\Infrastructure\Config\Config $cloneConfig=null;
    private int $income;
    private int $expense;
    protected function setUp():void
    {
        $c=Bootstrap::buildContainer();$db=$c->get(Connection::class);
        if(str_starts_with($this->name(),'testFullClone')){
            $cfg=$c->get(\MyInvoice\Infrastructure\Config\Config::class);
            $base=(string)$db->pdo()->query('SELECT DATABASE()')->fetchColumn();self::assertStringEndsWith('_test',$base);
            $this->cloneSource='myucto_funding_src_'.bin2hex(random_bytes(5)).'_test';$this->cloneTarget='myucto_funding_dst_'.bin2hex(random_bytes(5)).'_test';
            $this->cloneServer=new PDO('mysql:host='.$cfg->get('db.host').';port='.$cfg->get('db.port',3306).';charset=utf8mb4',$cfg->get('db.user'),$cfg->get('db.pass',''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $cloner=new \MyInvoice\Service\Anonymization\DatabaseCloner($this->cloneServer);$plan=$cloner->plan($base);$cloner->copyTables($plan,$this->cloneSource,static function():void{});$cloner->finalize($plan,$this->cloneSource);
            $data=$cfg->all();$data['db']['name']=$this->cloneSource;$this->cloneConfig=new \MyInvoice\Infrastructure\Config\Config($data);
            $this->cloneConnection=Connection::withoutSharedTestConnection(fn()=>new Connection($this->cloneConfig));$db=$this->cloneConnection;$c->set(Connection::class,$db);
        }
        $this->pdo=$db->pdo();
        self::assertStringEndsWith('_test',(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $seed=(int)$this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0,$seed);
        $this->actor=(int)$this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier=$this->createIsolatedSupplier($this->pdo,$seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$this->supplier]);
        $this->period=$c->get(AccountingPeriodRepository::class)->create($this->supplier,2026,'2026-01-01','2026-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES (?,'2026-01-01','cz_504')")->execute([$this->supplier]);
        $this->catalog=$c->get(SystemDimensionCatalog::class)->ensureForFramework($this->supplier,'2026-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES (?,?,?,?)')->execute([$this->catalog['activity_kind']['id'],$this->supplier,'SPORT','Synthetic sport']);$this->kind=(int)$this->pdo->lastInsertId();
        foreach(['221'=>'asset','501'=>'expense','518'=>'expense','682'=>'revenue','691'=>'revenue']as$code=>$type){
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES (?,?,?,?)')->execute([$this->supplier,(string)$code,'Synthetic '.$code,$type]);$this->accounts[$code]=(int)$this->pdo->lastInsertId();
        }
        $this->pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,language,currency_default_id,is_customer,is_vendor) VALUES (?,'Synthetic donor','Test','Test','10000',203,'donor@example.test','cs',?,0,1)")->execute([$this->supplier,(int)$this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn()]);$this->provider=(int)$this->pdo->lastInsertId();
        $this->income=$this->post('682','1000.00');$this->expense=$this->post('518','800.00');
        $this->tax=$c->get(NonprofitTaxAssessmentService::class);$this->funding=$c->get(FundingService::class);$this->repository=$c->get(FundingRepository::class);
        $snapshot=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->assessment=['profile'=>['kind'=>'narrow_vpp','evidence'=>'Synthetic statutes'],'activities'=>[$this->kind=>['evidence'=>'Synthetic sports activity']],
            'decisions'=>['line:'.$this->income=>['title'=>'gift','evidence'=>'Synthetic gift agreement','facts'=>['claim_exemption'=>true,'qualifying_purpose'=>true,'election_evidence'=>'Synthetic irrevocable gift election']],
                'line:'.$this->expense=>['title'=>'cost','evidence'=>'Synthetic expense','legal_basis'=>'zdp_24_1','deductible_cents'=>80000]],'funding'=>[]];
        $this->receipt=$this->tax->confirm($this->supplier,$this->period,$this->assessment,$snapshot['input_hash'],'Synthetic review','initial-tax',$this->actor);
        $this->policy=['kind'=>'gift','title'=>'Synthetic sporting gift','purpose'=>'Sports for children','evidence'=>'Synthetic agreement and budget','provider_id'=>$this->provider,'budget_cents'=>70000,
            'valid_from'=>'2026-01-01','valid_to'=>'2026-12-31','activity_kind_ids'=>[$this->kind],'account_prefixes'=>['518'],'source_anchor'=>'line:'.$this->income,'source_members'=>['line:'.$this->income]];
    }
    protected function tearDown():void
    {
        if(isset($this->pdo)&&$this->pdo->inTransaction())$this->pdo->rollBack();
        $this->cloneConnection?->close();
        if($this->cloneServer!==null)foreach([$this->cloneTarget,$this->cloneSource]as$name){
            if($name===null||!preg_match('/^myucto_funding_(?:src|dst)_[a-f0-9]{10}_test$/D',$name))throw new \LogicException('Unexpected owned clone schema.');
            \MyInvoice\Service\Anonymization\DatabaseCloner::dropDatabase($this->cloneServer, $name);
        }
    }
    private function post(string $code,string $amount,string $date='2026-06-01',bool $red=false):int
    {
        $expense=str_starts_with($code,'5');
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type) VALUES (?,?,?,'manual')")->execute([$this->supplier,$this->period,$date]);$entry=(int)$this->pdo->lastInsertId();$first=0;
        foreach([[$code,$expense?'debit':'credit'],['221',$expense?'credit':'debit']]as$no=>[$account,$side]){
            $center=$this->name()==='testFullClonePreservesPurposeUseAndTaxElectionWithoutOriginalPrivateEvidence'?'synthetic.center@example.invalid':null;
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount,is_red_storno,cost_center) VALUES (?,?,?,?,?,?,?,?)')->execute([$this->supplier,$entry,$no,$this->accounts[$account],$side,$amount,(int)$red,$center]);
            if($no===0){$first=(int)$this->pdo->lastInsertId();foreach(['activity'=>$this->catalog['activity']['values']['main'],'activity_kind'=>$this->kind,'tax_regime'=>$this->catalog['tax_regime']['values']['exempt']]as$axis=>$value)$this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES (?,?,?,?,'explicit')")->execute([$this->supplier,$first,$this->catalog[$axis]['id'],$value]);}
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NOW() WHERE id=?')->execute([$entry]);return $first;
    }
    private function enroll(?array $policy=null,string $token='source'):array
    {
        $policy??=$this->policy;$p=$this->funding->preview($this->supplier,$this->period,'gift-sport',$policy);
        return $this->funding->confirm($this->supplier,$this->period,'gift-sport',$policy,$p['input_hash'],$p['expected_revision'],'Synthetic authorized purpose',$token,$this->actor);
    }
    private function linked(int $amount=60000):array
    {
        $a=$this->assessment;$a['funding']=[['source_id'=>'line:'.$this->income,'cost_id'=>'line:'.$this->expense,'amount_cents'=>$amount,'evidence'=>'Synthetic actual eligible use']];return $a;
    }
    /** #403 rozhodnutí 2: náklad čerpaný v potvrzeném J6 pracovní evidence nesnižuje, jen na souběh upozorní. */
    public function testWorkingRecordsWarnAboutCostAlreadyDrawnInConfirmedJ6():void
    {
        $this->enroll();$s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->tax->confirm($this->supplier,$this->period,$this->linked(),$s['input_hash'],'Synthetic actual use','actual-use',$this->actor,$this->receipt['id']);
        $work=Bootstrap::buildContainer()->get(\MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkService::class);
        $source=$work->create($this->supplier,$this->period,['provider_id'=>$this->provider,'kind'=>'gift','title'=>'Synthetic working gift','contract_ref'=>null,'budget_cents'=>100000,
            'valid_from'=>'2026-01-01','valid_to'=>'2026-12-31','activity_kind_ids'=>[],'account_prefixes'=>[],'legacy_source_key'=>'gift-sport'],$this->actor)['source']['id'];
        $offer=$work->costCandidates($this->supplier,$this->period,$source,'',1)['rows'];
        self::assertSame([[$this->expense,'gift-sport']],array_map(static fn($r)=>[$r['id'],$r['confirmed_source_key']],$offer));
        $detail=$work->allocate($this->supplier,$this->period,$source,[['line_id'=>$this->expense,'amount_cents'=>80000]],$this->actor);
        self::assertSame('gift-sport',$detail['allocations'][0]['confirmed_source_key']);
        self::assertSame(80000,$detail['totals']['documented_cents'],'Čerpání v J6 kapacitu pracovní evidence nesnižuje (rozhodnutí 2).');
    }
    /** #356 B10: soupiska potvrzeného zdroje čte stejná použití jako přehled a neaktuální označí. */
    public function testDocumentListOfConfirmedSourceMatchesTheOverview():void
    {
        $this->enroll();$s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $list=Bootstrap::buildContainer()->get(\MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService::class);
        self::assertSame([],$list->confirmed($this->supplier,'gift-sport')['documents'],'Zdroj bez použití má prázdnou soupisku.');
        $this->tax->confirm($this->supplier,$this->period,$this->linked(),$s['input_hash'],'Synthetic actual use','actual-use',$this->actor,$this->receipt['id']);
        $data=$list->confirmed($this->supplier,'gift-sport','Synthetic accountant');
        self::assertSame(['Synthetic sporting gift','Sports for children','Synthetic donor',700.0,600.0,100.0,0.0],[$data['funding']['title'],$data['funding']['purpose'],$data['funding']['provider'],$data['funding']['budget'],$data['funding']['drawdown'],$data['funding']['remaining'],$data['funding']['not_current']]);
        self::assertSame([[600.0,'518',['Zápis bez dokladu v evidenci']]],array_map(static fn($d)=>[$d['amount'],$d['accounts'],$d['checks']],$data['documents']));

        // Nový náklad posouzení zneaktuální: částka zůstává v součtu, doklad i hlavička to řeknou.
        $this->post('518','1.00');
        $stale=$list->confirmed($this->supplier,'gift-sport');$source=$this->funding->read($this->supplier)['sources'][0];
        self::assertSame($source['drawdown_cents'],(int)round($stale['totals']['amount']*100));
        self::assertSame(600.0,$stale['funding']['not_current']);
        self::assertContains('Posouzení tohoto použití už není aktuální',$stale['documents'][0]['checks']);
        $sheet=function(array $data):string{$tmp=tempnam(sys_get_temp_dir(),'zdroj_').'.xlsx';file_put_contents($tmp,Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Reports\ReportXlsxExporter::class)->journalDocumentList($data)['bytes']);
            $sheet=\PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getSheet(0);unlink($tmp);self::assertSame(['K doložení (Kč)',null],$sheet->rangeToArray('O10:P10')[0]);return (string)$sheet->getCell('A6')->getValue();};
        self::assertStringEndsWith('Z čerpání připadá na neaktuální posouzení: 600,00 Kč',$sheet($stale));
        self::assertStringNotContainsString('neaktuální',$sheet($data));
        $this->expectException(\MyInvoice\Service\Accounting\Reports\ReportException::class);
        $list->confirmed($this->createIsolatedSupplier($this->pdo,$this->supplier),'gift-sport');
    }
    /** Účet zdroje a účet v osnově se liší jen velikostí písmen analytiky; osnova je nerozlišuje. */
    public function testConfirmedSourceIgnoresLetterCaseOfAnalyticAccount():void
    {
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES (?,'518.a1','Synthetic analytic','expense')")->execute([$this->supplier]);
        self::assertNotEmpty($this->funding->preview($this->supplier,$this->period,'gift-sport',['account_prefixes'=>['518.A']]+$this->policy)['input_hash']);
        $this->expectException(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException::class);
        $this->funding->preview($this->supplier,$this->period,'gift-sport',['account_prefixes'=>['518.B']]+$this->policy);
    }
    /** #356 B2 u potvrzeného zdroje: dva čerpané řádky jedné faktury jsou jeden doklad, i po smazání zápisu. */
    public function testConfirmedUsesOfOneInvoiceAreOneDocument():void
    {
        $entry=(int)$this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id='.$this->expense)->fetchColumn();$second=0;
        foreach([2=>['518','debit'],3=>['221','credit']]as$no=>[$account,$side]){
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES (?,?,?,?,?,500)')->execute([$this->supplier,$entry,$no,$this->accounts[$account],$side]);
            if($no===2)$second=(int)$this->pdo->lastInsertId();
        }
        $this->pdo->prepare('INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) SELECT supplier_id,?,dimension_type_id,dimension_value_id,assignment_origin FROM journal_entry_line_dimensions WHERE line_id=?')->execute([$second,$this->expense]);
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,varsymbol,vendor_invoice_number,document_kind,issue_date,tax_date,due_date,received_at,currency_id,vendor_snapshot,status,created_by,total_without_vat,total_vat,total_with_vat)
            SELECT ?,?,'PF-J62','DOD-J62','invoice','2026-06-01','2026-06-01','2026-06-15','2026-06-01',MIN(id),'{}','received',?,1300,0,1300 FROM currencies WHERE code='CZK'")->execute([$this->supplier,$this->provider,$this->actor]);
        $invoice=(int)$this->pdo->lastInsertId();
        $this->pdo->prepare("UPDATE journal_entries SET source_type='purchase_invoice',source_id=? WHERE id=?")->execute([$invoice,$entry]);
        $this->assessment['decisions']['line:'.$second]=['deductible_cents'=>50000]+$this->assessment['decisions']['line:'.$this->expense];
        $s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->receipt=$this->tax->confirm($this->supplier,$this->period,$this->assessment,$s['input_hash'],'Synthetic second line','second-line',$this->actor,$this->receipt['id']);
        $this->enroll();$s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $a=$this->linked(30000);$a['funding'][]=['cost_id'=>'line:'.$second,'amount_cents'=>40000]+$a['funding'][0];
        $this->tax->confirm($this->supplier,$this->period,$a,$s['input_hash'],'Synthetic actual use','actual-use',$this->actor,$this->receipt['id']);
        $c=Bootstrap::buildContainer();$list=$c->get(\MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService::class);
        $label=(string)$this->pdo->query("SELECT COALESCE(NULLIF(document_no,''),CONCAT('#',id)) FROM journal_entries WHERE id=$entry")->fetchColumn();
        foreach([[$label,[$entry]],['#'.$entry,[]]]as[$expected,$ids]){
            if($ids===[])$this->pdo->exec("DELETE FROM journal_entries WHERE id=$entry");
            $data=$list->confirmed($this->supplier,'gift-sport');
            self::assertSame($this->funding->read($this->supplier)['sources'][0]['drawdown_cents'],(int)round($data['totals']['amount']*100));
            self::assertSame([['purchase_invoice',$invoice,'PF-J62',1300.0,700.0,$ids,$expected]],array_map(static fn($d)=>[$d['doc_kind'],$d['doc_id'],$d['our_no'],$d['document_total'],$d['amount'],$d['entry_ids'],$d['entry_labels']],$data['documents']));
        }
    }
    /** #356 G1 u potvrzeného zdroje: čerpaný cíl společné alokace je v soupisce u původní faktury. */
    public function testConfirmedUseOfAnAllocatedCostShowsTheOriginalInvoice():void
    {
        $entry=(int)$this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id='.$this->expense)->fetchColumn();
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,varsymbol,vendor_invoice_number,document_kind,issue_date,tax_date,due_date,received_at,currency_id,vendor_snapshot,status,created_by,total_without_vat,total_vat,total_with_vat)
            SELECT ?,?,'PF-JA','DOD-JA','invoice','2026-06-01','2026-06-01','2026-06-15','2026-06-01',MIN(id),'{}','received',?,800,0,800 FROM currencies WHERE code='CZK'")->execute([$this->supplier,$this->provider,$this->actor]);
        $invoice=(int)$this->pdo->lastInsertId();
        $this->pdo->prepare("UPDATE journal_entries SET source_type='purchase_invoice',source_id=? WHERE id=?")->execute([$invoice,$entry]);
        $c=Bootstrap::buildContainer();$db=$c->get(Connection::class);
        $cell=['activity'=>$this->catalog['activity']['values']['main'],'activity_kind'=>$this->kind,'tax_regime'=>$this->catalog['tax_regime']['values']['exempt'],'weight'=>'1'];
        $key=(int)(new \MyInvoice\Repository\JointAllocationKeyRepository($db))->create($this->supplier,'SYN','Synthetic key',['valid_from'=>'2026-01-01','valid_to'=>'2028-01-01','basis'=>'fixed','explanation'=>'Synthetic key',
            'cells'=>[$cell]])['id'];
        $hash=(new \MyInvoice\Service\Accounting\Allocation\JointAllocationPreviewService($db))->preview($this->supplier,$key,'2026-06-30',[$this->expense])['preview_hash'];
        $batch=(new \MyInvoice\Service\Accounting\Allocation\JointAllocationService($db,new \MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter($c->get(\MyInvoice\Repository\JournalEntryRepository::class))))
            ->apply($this->supplier,['key_version_id'=>$key,'target_date'=>'2026-06-30','source_line_ids'=>[$this->expense],'preview_hash'=>$hash,'idempotency_key'=>'joint','reason'=>'Synthetic allocation']);
        $allocation=(int)$batch['journal_entry_id'];
        $target=(int)$this->pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id=$allocation AND side='debit'")->fetchColumn();
        $this->assessment['decisions']['line:'.$target]=$this->assessment['decisions']['line:'.$this->expense];unset($this->assessment['decisions']['line:'.$this->expense]);
        $s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->receipt=$this->tax->confirm($this->supplier,$this->period,$this->assessment,$s['input_hash'],'Synthetic allocated cost','allocated-cost',$this->actor,$this->receipt['id']);
        $this->enroll();$s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $a=$this->linked(30000);$a['funding'][0]['cost_id']='line:'.$target;
        $this->tax->confirm($this->supplier,$this->period,$a,$s['input_hash'],'Synthetic actual use','actual-use',$this->actor,$this->receipt['id']);
        $data=$c->get(\MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService::class)->confirmed($this->supplier,'gift-sport');
        self::assertSame([['purchase_invoice',$invoice,'PF-JA',800.0,300.0,[$allocation],[$entry]]],
            array_map(static fn($d)=>[$d['doc_kind'],$d['doc_id'],$d['our_no'],$d['document_total'],$d['amount'],$d['entry_ids'],$d['origin_entry_ids']],$data['documents']));
    }
    /** #356 B4 a B13 u potvrzeného zdroje: odúčtovaná faktura zůstane fakturou; akce hlídá klíč, firmu i právo. */
    public function testConfirmedDocumentListKeepsTheInvoiceOfADeletedEntry():void
    {
        $entry=(int)$this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id='.$this->expense)->fetchColumn();
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,varsymbol,vendor_invoice_number,document_kind,issue_date,tax_date,due_date,received_at,currency_id,vendor_snapshot,status,created_by,total_without_vat,total_vat,total_with_vat)
            SELECT ?,?,'PF-J6','DOD-J6','invoice','2026-06-01','2026-06-01','2026-06-15','2026-06-01',MIN(id),'{}','received',?,500,0,500 FROM currencies WHERE code='CZK'")->execute([$this->supplier,$this->provider,$this->actor]);
        $invoice=(int)$this->pdo->lastInsertId();
        $this->pdo->prepare("UPDATE journal_entries SET source_type='purchase_invoice',source_id=? WHERE id=?")->execute([$invoice,$entry]);
        $s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->receipt=$this->tax->confirm($this->supplier,$this->period,$this->assessment,$s['input_hash'],'Synthetic invoice origin','invoice-origin',$this->actor,$this->receipt['id']);
        $this->policy['purpose']=str_repeat('Synthetic long purpose ',20)."\n\n\n\nSynthetic last line";
        $this->enroll();$s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->tax->confirm($this->supplier,$this->period,$this->linked(),$s['input_hash'],'Synthetic actual use','actual-use',$this->actor,$this->receipt['id']);
        $this->pdo->prepare('DELETE FROM journal_entries WHERE id=?')->execute([$entry]);
        $c=Bootstrap::buildContainer();$data=$c->get(\MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService::class)->confirmed($this->supplier,'gift-sport');
        self::assertSame([['purchase_invoice',$invoice,'PF-J6',500.0,600.0,[],['Posouzení tohoto použití už není aktuální','Účetní zápis už v Deníku není','K doložení převyšuje celkovou částku dokladu']]],
            array_map(static fn($d)=>[$d['doc_kind'],$d['doc_id'],$d['our_no'],$d['document_total'],$d['amount'],$d['entry_ids'],$d['checks']],$data['documents']));

        // Daň z přenesené povinnosti smazaného zápisu nejde zjistit: doklad to řekne a jen kvůli ní převýšení nehlásí.
        $this->pdo->prepare('UPDATE purchase_invoices SET reverse_charge=1 WHERE id=?')->execute([$invoice]);
        $checks=$c->get(\MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService::class)->confirmed($this->supplier,'gift-sport')['documents'][0]['checks'];
        self::assertCount(3,$checks);self::assertStringStartsWith('Reverse charge: podíl DPH v částce k doložení nelze určit',$checks[2]);

        $action=$c->get(\MyInvoice\Action\Nonprofit\FundingDocumentListAction::class);
        $call=fn(array $query,int $supplier,array $permissions=['accounting'=>1])=>$action->confirmed((new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET','/api/accounting/nonprofit-funding/document-list')->withQueryParams($query)
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID,$supplier)->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD,'session')->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER,['id'=>$this->actor,'role'=>'staff'])
            ->withAttribute('auth.effective_role',new \MyInvoice\Security\EffectiveRole(91,'Synthetic role','staff',true,$permissions)),(new \Slim\Psr7\Factory\ResponseFactory())->createResponse());
        $ok=$call(['source_key'=>'gift-sport'],$this->supplier);self::assertSame(200,$ok->getStatusCode());
        self::assertSame('attachment; filename="soupiska-dokladu-gift-sport.xlsx"',$ok->getHeaderLine('Content-Disposition'));
        $tmp=tempnam(sys_get_temp_dir(),'zdroj_').'.xlsx';file_put_contents($tmp,(string)$ok->getBody());$sheet=\PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getSheet(0);unlink($tmp);
        self::assertGreaterThanOrEqual(120.0,$sheet->getRowDimension(3)->getRowHeight(),'Dlouhý účel má vyšší řádek.');
        $audit=$this->pdo->prepare("SELECT payload FROM activity_log WHERE supplier_id=? AND action='report.accounting_export' ORDER BY id DESC LIMIT 1");$audit->execute([$this->supplier]);
        self::assertSame(['report'=>'nonprofit_funding_document_list','basis'=>'confirmed','source_key'=>'gift-sport','format'=>'xlsx'],json_decode((string)$audit->fetchColumn(),true));
        self::assertSame(422,$call([],$this->supplier)->getStatusCode());self::assertSame(422,$call(['source_key'=>['x']],$this->supplier)->getStatusCode());
        self::assertSame(404,$call(['source_key'=>'gift:other'],$this->supplier)->getStatusCode());
        self::assertSame(404,$call(['source_key'=>'gift-sport'],$this->createIsolatedSupplier($this->pdo,$this->supplier))->getStatusCode());
        self::assertSame(403,$call(['source_key'=>'gift-sport'],$this->supplier,[])->getStatusCode());
        self::assertSame(['The source identifier is missing.','The source was not found.'],array_map(static fn($m)=>\MyInvoice\I18n\ErrorCatalog::lookup($m,'en'),['Chybí identifikátor zdroje.','Zdroj nebyl nalezen.']));
    }
    /** #356 E2: balíček potvrzeného zdroje má soupisku zdroje a neaktuální použití v kontrolním seznamu. */
    public function testDocumentPackageOfConfirmedSource():void
    {
        $this->enroll();$s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->tax->confirm($this->supplier,$this->period,$this->linked(),$s['input_hash'],'Synthetic actual use','actual-use',$this->actor,$this->receipt['id']);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$this->supplier]);
        $c=Bootstrap::buildContainer();$service=$c->get(\MyInvoice\Service\Accounting\Reports\JournalDocumentPackageService::class);$jobs=$c->get(\MyInvoice\Repository\ImportJobRepository::class);
        $action=new \MyInvoice\Action\Accounting\JournalDocumentPackageAction($jobs,$service,$c->get(\MyInvoice\Infrastructure\Database\Connection::class),$c->get(\MyInvoice\Service\ActivityLogger::class),$c->get(\MyInvoice\Service\IpMatcher::class),$c->get(\MyInvoice\Service\Nonprofit\Funding\FundingDocumentPackageSource::class),static function(int $id):void{});
        $start=fn(string $key)=>$action->startFundingConfirmed((new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST','/')->withParsedBody(['source_key'=>$key])
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID,$this->supplier)->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD,'session')->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER,['id'=>$this->actor,'role'=>'staff'])
            ->withAttribute('auth.effective_role',new \MyInvoice\Security\EffectiveRole(91,'Synthetic role','staff',true,['accounting'=>1])),(new \Slim\Psr7\Factory\ResponseFactory())->createResponse());
        self::assertSame(404,$start('gift-other')->getStatusCode());
        $started=$start('gift-sport');self::assertSame(201,$started->getStatusCode(),(string)$started->getBody());$id=(int)json_decode((string)$started->getBody(),true)['job_id'];
        self::assertSame(['basis'=>'confirmed','source_key'=>'gift-sport','title'=>'Synthetic sporting gift'],array_slice($jobs->find($id,$this->supplier)['params']['funding'],0,3));
        $this->post('518','1.00');$service->run($id);$job=$jobs->find($id,$this->supplier);self::assertSame('completed',$job['status'],(string)($job['last_error']??''));
        $path=(string)$service->resultFile((string)$job['result_path']);$zip=new \ZipArchive();$tmp=tempnam(sys_get_temp_dir(),'zdroj_').'.xlsx';
        try{self::assertTrue($zip->open($path)===true);file_put_contents($tmp,$zip->getFromName('soupiska.xlsx'));$zip->close();$book=\PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);}finally{@unlink($tmp);@unlink($path);}
        self::assertSame(600.0,(float)$book->getSheet(0)->getCell('O11')->getValue());$checks=[];
        foreach($book->getSheetByName('Kontrolní seznam')->toArray()as$row)$checks[(string)$row[0]]=$row[1];
        $gone=$jobs->create($this->supplier,'journal_document_package',['funding'=>['source_key'=>'gift-gone','basis'=>'confirmed','title'=>'Synthetic'],'access'=>[]],$this->actor);$service->run($gone);
        self::assertSame(['failed','Zdroj nebyl nalezen.'],[$jobs->find($gone,$this->supplier)['status'],$jobs->find($gone,$this->supplier)['last_error']]);
        self::assertSame(1,(int)$checks['Použití, jejichž posouzení už není aktuální']);self::assertSame(0,(int)$checks['Některý účetní zápis dokladu už v Deníku není (jeho přílohy přiložit nejde)']);
    }
    public function testActualTaxConfirmationRejectsGrantBudgetOveruse():void
    {
        $this->enroll();$snapshot=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->expectException(NonprofitTaxAssessmentException::class);$this->expectExceptionMessage('schválený rozpočet');
        $this->tax->confirm($this->supplier,$this->period,$this->linked(80000),$snapshot['input_hash'],'Synthetic excessive use','over-budget',$this->actor,$this->receipt['id']);
    }
    public function testActualTaxPreviewRejectsIneligibleCostDate():void
    {
        $policy=$this->policy;$policy['valid_to']='2026-05-31';$this->enroll($policy);
        $this->expectException(NonprofitTaxAssessmentException::class);$this->expectExceptionMessage('podmínky zdroje');
        $this->tax->preview($this->supplier,$this->period,$this->linked());
    }
    public function testCurrentReportUsesOneConfirmedTaxLedgerAndPreservesGiftElection():void
    {
        $this->enroll();$before=(int)$this->pdo->query('SELECT COUNT(*) FROM journal_entries')->fetchColumn();
        $s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $r=$this->tax->confirm($this->supplier,$this->period,$this->linked(),$s['input_hash'],'Synthetic actual use','actual-use',$this->actor,$this->receipt['id']);
        $report=$this->funding->read($this->supplier);
        self::assertTrue($report['complete']);self::assertFalse($report['financial_authorization']);
        self::assertSame(60000,$report['sources'][0]['drawdown_cents']);self::assertSame(10000,$report['sources'][0]['budget_remaining_cents']);
        self::assertCount(1,$report['sources'][0]['uses']);self::assertSame($r['id'],$report['sources'][0]['uses'][0]['assessment_id']);
        self::assertTrue($report['sources'][0]['revision']['basis']['source_rows']['line:'.$this->income]['decision']['facts']['claim_exemption']);
        self::assertSame($before,(int)$this->pdo->query('SELECT COUNT(*) FROM journal_entries')->fetchColumn());
    }
    public function testIdempotenceCasAndRetainedProviderAreEnforcedByActualStorage():void
    {
        $p=$this->funding->preview($this->supplier,$this->period,'gift-sport',$this->policy);
        $row=$this->funding->confirm($this->supplier,$this->period,'gift-sport',$this->policy,$p['input_hash'],0,'Synthetic review','repeat',$this->actor);
        self::assertSame($row,$this->funding->confirm($this->supplier,$this->period,'gift-sport',$this->policy,$p['input_hash'],0,'Synthetic review','repeat',$this->actor));
        self::assertCount(1,$this->repository->all($this->supplier));
        try{$this->funding->confirm($this->supplier,$this->period,'gift-sport',$this->policy,$p['input_hash'],0,'Changed review','repeat',$this->actor);self::fail('Conflicting request must fail');}
        catch(NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_idempotency_conflict',$e->errorCode);}
        try{$this->funding->confirm($this->supplier,$this->period,'gift-sport',$this->policy,$p['input_hash'],0,'Synthetic review','cas',$this->actor);self::fail('Stale revision must fail');}
        catch(NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_sources_changed',$e->errorCode);}
        try{$this->pdo->prepare('DELETE FROM clients WHERE id=?')->execute([$this->provider]);self::fail('Historical provider must remain');}
        catch(\PDOException $e){self::assertSame(1451,(int)$e->errorInfo[1]);}
    }
    public function testConfirmedUsePreventsRetroactiveEligibilityAndBudgetReduction():void
    {
        $this->enroll();$s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->tax->confirm($this->supplier,$this->period,$this->linked(),$s['input_hash'],'Synthetic use','use',$this->actor,$this->receipt['id']);
        $changed=$this->policy;$changed['budget_cents']=50000;
        try{$this->funding->preview($this->supplier,$this->period,'gift-sport',$changed);self::fail('Budget below use must fail');}
        catch(NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_budget_exceeded',$e->errorCode);}
        $changed=$this->policy;$changed['account_prefixes']=['501'];
        try{$this->funding->preview($this->supplier,$this->period,'gift-sport',$changed);self::fail('Past cost must remain eligible');}
        catch(NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_cost_ineligible',$e->errorCode);}
    }
    public function testSourceCannotBeReusedAndTenantCannotSelectAnotherProvider():void
    {
        $this->enroll();
        try{$this->funding->preview($this->supplier,$this->period,'other-gift',$this->policy);self::fail('One source cannot have two owners');}
        catch(NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_source_already_used',$e->errorCode);}
        $this->pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,language,currency_default_id,is_customer,is_vendor) SELECT 1,'Foreign synthetic donor',street,city,zip,country_id,main_email,language,currency_default_id,0,1 FROM clients WHERE id=?")->execute([$this->provider]);
        $changed=$this->policy;$changed['provider_id']=(int)$this->pdo->lastInsertId();
        try{$this->funding->preview($this->supplier,$this->period,'gift-sport',$changed);self::fail('Cross-tenant donor must fail');}
        catch(NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_provider_not_found',$e->errorCode);}
        self::assertSame([], $this->funding->read(1)['sources']);
    }
    public function testSourceRevisionIsAppendOnlyAndCannotForgetItsOrigin():void
    {
        $one=$this->enroll();$changed=$this->policy;$changed['purpose']='Sports equipment for children';$two=$this->enroll($changed,'revision-two');
        self::assertSame(2,$two['revision_no']);self::assertSame($one['record_hash'],$two['parent_hash']);self::assertCount(2,$this->repository->all($this->supplier));
        foreach(['UPDATE nonprofit_funding_revisions SET reason=reason WHERE id=?','DELETE FROM nonprofit_funding_revisions WHERE id=?']as$sql){
            try{$this->pdo->prepare($sql)->execute([$one['id']]);self::fail('Immutable funding evidence must remain');}
            catch(\PDOException $e){self::assertStringContainsString('nonprofit_funding_immutable',$e->getMessage());}
        }
    }
    public function testNewLedgerRowMakesReportIncompleteAndCannotAuthorizeNewSource():void
    {
        $this->enroll();$this->post('518','1.00');
        $report=$this->funding->read($this->supplier);self::assertFalse($report['complete']);self::assertFalse($report['financial_authorization']);
        self::assertSame('funding_source_not_current',$report['findings'][0]['code']);
        $this->expectException(NonprofitTaxAssessmentException::class);$this->expectExceptionMessage('aktuální potvrzené');
        $this->funding->preview($this->supplier,$this->period,'gift-sport',$this->policy);
    }

    public function testFullClonePreservesPurposeUseAndTaxElectionWithoutOriginalPrivateEvidence():void
    {
        $cohort=$this->assessment;$cohort['activities'][$this->kind]['cohorts']=['donor@example.test'=>'Synthetic documented donor cohort'];
        foreach($cohort['decisions']as&$decision)$decision['cohort']='donor@example.test';unset($decision);
        $cohort['decisions']['line:'.$this->income]['facts']['donor@example.test']='Synthetic private metadata';
        $s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->receipt=$this->tax->confirm($this->supplier,$this->period,$cohort,$s['input_hash'],'Synthetic cohort review','cohort-review',$this->actor,$this->receipt['id']);$this->assessment=$cohort;

        $this->policy['evidence']='Synthetic donor donor@example.test agreement';$this->policy['purpose']='Synthetic donor donor@example.test sports';
        $this->enroll();$policy=$this->policy;$policy['title']='Synthetic donor donor@example.test revised title';$this->enroll($policy,'second-source-revision');
        $s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $used=$this->tax->confirm($this->supplier,$this->period,$this->linked(),$s['input_hash'],'Synthetic donor donor@example.test actual use','actual-use',$this->actor,$this->receipt['id']);
        $extra=$this->post('518','1.00','2026-07-01');$secondIncome=$this->post('682','100.00','2026-07-02');$updated=$this->linked();
        $updated['decisions']['line:'.$secondIncome]=$updated['decisions']['line:'.$this->income];
        $extraDecision=['title'=>'cost','evidence'=>'Synthetic donor donor@example.test late expense','legal_basis'=>'zdp_24_1','deductible_cents'=>100,'cohort'=>'donor@example.test'];
        $updated['decisions']['line:'.$extra]=$extraDecision;$s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $final=$this->tax->confirm($this->supplier,$this->period,$updated,$s['input_hash'],'Synthetic new source review','new-source-review',$this->actor,$used['id']);
        $second=$this->policy;$second['source_anchor']='line:'.$secondIncome;$second['source_members']=['line:'.$secondIncome];$second['budget_cents']=10000;
        $secondPreview=$this->funding->preview($this->supplier,$this->period,'aaa-second-gift',$second);
        $this->funding->confirm($this->supplier,$this->period,'aaa-second-gift',$second,$secondPreview['input_hash'],0,'Synthetic distinct gift','second-gift',$this->actor);
        $this->pdo->prepare("INSERT INTO nonprofit_funding_work_sources(supplier_id,period_id,provider_id,kind,title,budget_cents,valid_from,valid_to,activity_kind_ids,account_prefixes,legacy_source_key,created_by) VALUES (?,?,?,'gift','Synthetic donor donor@example.test working',100,'2026-01-01','2026-12-31','[]','[]','gift-sport',?)")
            ->execute([$this->supplier,$this->period,$this->provider,$this->actor]);$workSource=(int)$this->pdo->lastInsertId();
        // #356: doklad v historii přiřazení (ID i číslo) projde klonem beze změny, i číslo ve tvaru bankovního účtu.
        $numbers=['2026000123','1000000005/0100'];
        foreach($numbers as$number)$this->pdo->prepare("INSERT INTO nonprofit_funding_work_history(supplier_id,source_id,action,after_json,created_by) VALUES (?,?,'allocation_created',?,?)")
            ->execute([$this->supplier,$workSource,json_encode(['document'=>['type'=>'purchase_invoice','id'=>123456789,'document_symbol'=>$number]]),$this->actor]);
        $this->pdo->commit();
        (new \MyInvoice\Service\Anonymization\AnonymizationService($this->cloneConfig))->run(new \MyInvoice\Service\Anonymization\AnonymizationOptions(source:$this->cloneSource,target:$this->cloneTarget,seed:'synthetic-funding-clone'),static function():void{});
        $data=$this->cloneConfig->all();$data['db']['name']=$this->cloneTarget;
        $target=Connection::withoutSharedTestConnection(fn()=>new Connection(new \MyInvoice\Infrastructure\Config\Config($data)));
        try{
            $q=$target->pdo()->prepare('SELECT COUNT(*) FROM nonprofit_tax_assessments WHERE supplier_id=?');$q->execute([$this->supplier]);self::assertSame(4,(int)$q->fetchColumn());
            // Odkaz pracovní evidence na potvrzený zdroj se v klonu přemapuje na nový klíč (#403).
            $q=$target->pdo()->prepare('SELECT w.legacy_source_key,(SELECT COUNT(*) FROM nonprofit_funding_revisions r WHERE r.supplier_id=w.supplier_id AND r.source_key=w.legacy_source_key) FROM nonprofit_funding_work_sources w WHERE w.id=?');
            $q->execute([$workSource]);[$legacy,$matches]=$q->fetch(PDO::FETCH_NUM);self::assertStringStartsWith('funding-',(string)$legacy);self::assertGreaterThan(0,(int)$matches);
            $q=$target->pdo()->prepare('SELECT after_json FROM nonprofit_funding_work_history WHERE source_id=? ORDER BY id');$q->execute([$workSource]);
            self::assertSame(array_map(static fn($number)=>['document'=>['type'=>'purchase_invoice','id'=>123456789,'document_symbol'=>$number]],$numbers),array_map(static fn($json)=>json_decode($json,true),$q->fetchAll(PDO::FETCH_COLUMN)));
            $c=Bootstrap::buildContainer();$c->set(Connection::class,$target);$report=$c->get(FundingService::class)->read($this->supplier);
            self::assertTrue($report['complete']);$original=array_values(array_filter($report['sources'],fn($r)=>$r['revision']['policy']['source_anchor']==='line:'.$this->income))[0];self::assertSame(60000,$original['drawdown_cents']);self::assertSame(10000,$original['budget_remaining_cents']);
            $all=$c->get(FundingRepository::class)->all($this->supplier);self::assertCount(3,$all);$originalRows=array_values(array_filter($all,fn($r)=>$r['policy']['source_anchor']==='line:'.$this->income));self::assertSame($originalRows[0]['record_hash'],$originalRows[1]['parent_hash']);
            $dump=json_encode($target->pdo()->query('SELECT policy_json,basis_json,request_json,reason FROM nonprofit_funding_revisions')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);
            $dump.=json_encode($target->pdo()->query('SELECT snapshot_json,assessment_json,result_json,reason FROM nonprofit_tax_assessments')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('donor@example.test',$dump);self::assertStringNotContainsString('Synthetic donor',$dump);
            self::assertStringNotContainsString('synthetic.center@example.invalid',$dump);$centers=$target->pdo()->query('SELECT DISTINCT cost_center FROM journal_entry_lines WHERE cost_center IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);self::assertNotEmpty($centers);foreach($centers as$center)self::assertMatchesRegularExpression('/^CC[0-9A-F]{48}$/D',$center);
            self::assertTrue($originalRows[1]['basis']['source_rows']['line:'.$this->income]['decision']['facts']['claim_exemption']);
            $tax=$c->get(NonprofitTaxAssessmentService::class);
            $snap=$tax->read($this->supplier,$this->period)['snapshot'];
            $q=$target->pdo()->prepare('SELECT input_hash FROM nonprofit_tax_assessments WHERE supplier_id=? AND id=?');$q->execute([$this->supplier,$used['id']]);self::assertNotSame($snap['input_hash'],$q->fetchColumn());
            $q->execute([$this->supplier,$final['id']]);self::assertSame($snap['input_hash'],$q->fetchColumn());
            $excess=$this->linked(80000);$excess['decisions']['line:'.$extra]=$extraDecision;$excess['decisions']['line:'.$secondIncome]=$updated['decisions']['line:'.$secondIncome];
            try{$tax->preview($this->supplier,$this->period,$excess);self::fail('Clone must retain the actual budget gate');}
            catch(NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_budget_exceeded',$e->errorCode);}
        }finally{$target->close();}
    }

    public function testLaterFiscalPeriodCannotExceedOriginalApprovedBudget():void
    {
        $policy=$this->policy;$policy['valid_to']='2027-12-31';$this->enroll($policy);
        $s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->tax->confirm($this->supplier,$this->period,$this->linked(),$s['input_hash'],'Synthetic first year use','first-year',$this->actor,$this->receipt['id']);
        $c=Bootstrap::buildContainer();$later=$c->get(AccountingPeriodRepository::class)->create($this->supplier,2027,'2027-01-01','2027-12-31');
        $this->period=$later;$cost=$this->post('518','200.00','2027-06-01');$s=$this->tax->read($this->supplier,$later)['snapshot'];
        $a=['profile'=>['kind'=>'documented','evidence'=>'Synthetic verified taxpayer profile'],
            'method'=>['mode'=>'documented_manual','valid_from'=>'2027-01-01','valid_to'=>'2027-12-31','evidence'=>'Synthetic reviewed applicable law','legal_basis'=>'Synthetic verified law for fiscal period'],
            'activities'=>[$this->kind=>['evidence'=>'Synthetic sport']],
            'decisions'=>['line:'.$cost=>['title'=>'cost','evidence'=>'Synthetic later expense','legal_basis'=>'zdp_24_1','deductible_cents'=>20000,'final_regime'=>'subject']],
            'funding_sources'=>[['anchor'=>'line:'.$this->income,'members'=>['line:'.$this->income],'evidence'=>'Synthetic continuing source']],
            'funding'=>[['source_id'=>'line:'.$this->income,'cost_id'=>'line:'.$cost,'amount_cents'=>20000,'evidence'=>'Synthetic later use']]];
        try{$this->tax->confirm($this->supplier,$later,$a,$s['input_hash'],'Synthetic excessive later use','later-excess',$this->actor);self::fail('Budget is shared across fiscal periods');}
        catch(NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_funding_budget_exceeded',$e->errorCode);}
        $a['funding'][0]['amount_cents']=10000;
        $this->tax->confirm($this->supplier,$later,$a,$s['input_hash'],'Synthetic remaining use','later-valid',$this->actor);
        $report=$this->funding->read($this->supplier);self::assertTrue($report['complete']);self::assertSame(70000,$report['sources'][0]['drawdown_cents']);self::assertSame(0,$report['sources'][0]['budget_remaining_cents']);self::assertCount(2,$report['sources'][0]['uses']);
    }
    public function testActionRejectsNonSessionAndMalformedRequiredFieldsWithoutWriting():void
    {
        $action=Bootstrap::buildContainer()->get(\MyInvoice\Action\Nonprofit\FundingAction::class);
        $valid=['source_key'=>'gift-sport','policy'=>$this->policy,'input_hash'=>str_repeat('a',64),'expected_revision'=>0,'reason'=>'Synthetic review','idempotency_key'=>'native-action'];
        $request=(new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST','/api/accounting/periods/'.$this->period.'/nonprofit-funding/confirm')
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID,$this->supplier)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER,['id'=>$this->actor,'role'=>'admin']);
        foreach(['bearer',null]as$method){
            $r=$action->confirm($request->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD,$method)->withParsedBody($valid),new \Slim\Psr7\Response(),['id'=>(string)$this->period]);self::assertSame(403,$r->getStatusCode());
        }
        foreach([['policy'=>null],['source_key'=>null],['input_hash'=>null],['expected_revision'=>null],['reason'=>[]],['unexpected'=>true]]as$invalid){
            $r=$action->confirm($request->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD,'session')->withParsedBody(array_replace($valid,$invalid)),new \Slim\Psr7\Response(),['id'=>(string)$this->period]);self::assertSame(422,$r->getStatusCode(),(string)$r->getBody());
        }
        self::assertSame([],$this->repository->all($this->supplier));
    }

    public function testHumanChoicesRequireCurrentConfirmedSourceAndNeverExposeForeignProvider():void
    {
        $choices=$this->funding->choices($this->supplier,$this->period,'donor');
        self::assertTrue($choices['assessment_current']);self::assertCount(1,$choices['sources']);self::assertSame('gift',$choices['sources'][0]['kind']);
        self::assertSame('line:'.$this->income,$choices['sources'][0]['anchor']);self::assertSame($this->provider,$choices['providers'][0]['id']);self::assertSame(100000,$choices['sources'][0]['amount_cents']);
        self::assertSame('Synthetic donor',$choices['providers'][0]['label']);self::assertFalse($choices['providers_more']);
        $this->post('518','1.00');$choices=$this->funding->choices($this->supplier,$this->period,'donor');
        self::assertFalse($choices['assessment_current']);self::assertSame([],$choices['sources']);
    }

    public function testConfirmedNegativeCorrectionCanRefreshTheSourceWithoutLosingPurposeCaps():void
    {
        $this->enroll();$s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $used=$this->tax->confirm($this->supplier,$this->period,$this->linked(),$s['input_hash'],'Synthetic first use','before-correction',$this->actor,$this->receipt['id']);
        $refund=$this->post('682','200.00','2026-07-01',true);$a=$this->linked();$a['decisions']['line:'.$refund]=$a['decisions']['line:'.$this->income];
        $members=['line:'.$this->income,'line:'.$refund];$a['funding_sources']=[['anchor'=>'line:'.$this->income,'members'=>$members,'evidence'=>'Synthetic documented partial gift return']];
        $s=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->tax->confirm($this->supplier,$this->period,$a,$s['input_hash'],'Synthetic reviewed gift return','tax-correction',$this->actor,$used['id']);
        $pending=$this->funding->read($this->supplier);self::assertFalse($pending['complete']);self::assertNull($pending['sources'][0]['available_cents']);
        $policy=$this->policy;$policy['source_members']=$members;$this->enroll($policy,'source-correction');
        $report=$this->funding->read($this->supplier);self::assertTrue($report['complete']);self::assertSame(80000,$report['sources'][0]['recognized_cents']);self::assertSame(60000,$report['sources'][0]['drawdown_cents']);self::assertSame(10000,$report['sources'][0]['available_cents']);
    }

    public function testAnotherPositiveGiftCannotBypassTheRegisteredSourceOwner():void
    {
        $this->enroll();$other=$this->post('682','100.00');$a=$this->linked();$a['decisions']['line:'.$other]=$a['decisions']['line:'.$this->income];
        $a['funding_sources']=[['anchor'=>'line:'.$this->income,'members'=>['line:'.$this->income,'line:'.$other],'evidence'=>'Synthetic unsupported extra positive member']];
        $this->expectException(NonprofitTaxAssessmentException::class);$this->expectExceptionMessage('Nové kladné zdroje');
        $this->tax->preview($this->supplier,$this->period,$a);
    }
    public function testActualClientDeleteKeepsTheHistoricalDonor():void
    {
        $this->enroll();$c=Bootstrap::buildContainer();
        self::assertTrue($c->get(\MyInvoice\Service\Nonprofit\Funding\FundingPartyUseGuard::class)->inUse($this->supplier,$this->provider));
        self::assertFalse($c->get(\MyInvoice\Service\Nonprofit\Funding\FundingPartyUseGuard::class)->inUse(1,$this->provider));
        $request=(new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('DELETE','/api/clients/'.$this->provider)
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID,$this->supplier)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER,['id'=>$this->actor,'role'=>'admin']);
        $response=$c->get(\MyInvoice\Action\Client\DeleteClientAction::class)($request,new \Slim\Psr7\Response(),['id'=>(string)$this->provider]);
        self::assertSame(409,$response->getStatusCode(),(string)$response->getBody());
        $q=$this->pdo->prepare('SELECT id FROM clients WHERE supplier_id=? AND id=?');$q->execute([$this->supplier,$this->provider]);self::assertSame($this->provider,(int)$q->fetchColumn());
    }

    public function testSharedCurrentReceiptProofRejectsChangedResultDespiteMatchingSourceHash():void
    {
        $capacity=Bootstrap::buildContainer()->get(\MyInvoice\Service\Tax\Nonprofit\J6FundingCapacity::class);$capacity->assertCurrentReceipt($this->supplier,$this->receipt);$receipt=$this->receipt;$receipt['result']['accounting_result_cents']++;
        $this->expectException(NonprofitTaxAssessmentException::class);$capacity->assertCurrentReceipt($this->supplier,$receipt);
    }

    public function testActualRoutesEnforceGrantMetadataSessionPermissionAndCsrf():void
    {
        $c=Bootstrap::buildContainer();$app=\Slim\Factory\AppFactory::create(new \Slim\Psr7\Factory\ResponseFactory(),$c);\MyInvoice\Routes::register($app);$app->add($c->get(\MyInvoice\Middleware\CsrfMiddleware::class));
        $request=(new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST','/api/accounting/periods/'.$this->period.'/nonprofit-funding/preview')->withParsedBody(['source_key'=>'gift-sport','policy'=>$this->policy])
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID,$this->supplier)->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD,'session')->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER,['id'=>$this->actor,'role'=>'accountant'])
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_SESSION,['csrf_token'=>'synthetic-grant-csrf'])->withAttribute('auth.effective_role',new \MyInvoice\Security\EffectiveRole(111,'Synthetic grant role','staff',true,['accounting'=>1,'accounting.periods.close'=>2]))
            ->withAttribute(\MyInvoice\Middleware\TenantDomainMiddleware::ATTR_CONTEXT,new \MyInvoice\Service\Tenant\TenantDomainContext('canonical','example.test','https://example.test'))->withHeader('Origin','https://example.test');
        self::assertSame(403,$app->handle($request)->getStatusCode());$valid=$request->withHeader('X-CSRF-Token','synthetic-grant-csrf');
        self::assertSame(403,$app->handle($valid->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD,'bearer'))->getStatusCode());
        self::assertSame(403,$app->handle($valid->withAttribute('auth.effective_role',new \MyInvoice\Security\EffectiveRole(112,'Synthetic read role','staff',true,['accounting'=>1])))->getStatusCode());
        $response=$app->handle($valid);self::assertSame(200,$response->getStatusCode(),(string)$response->getBody());$body=json_decode((string)$response->getBody(),true,flags:JSON_THROW_ON_ERROR);self::assertFalse($body['financial_authorization']);self::assertSame([],$this->repository->all($this->supplier));
    }

    public function testPublicJ6CapacityUsesOnlyCurrentLatestConfirmedTenantClaimsAndAllowsPeriodReplacement():void
    {
        $this->enroll();$a=$this->linked();$snapshot=$this->tax->read($this->supplier,$this->period)['snapshot'];
        $this->tax->confirm($this->supplier,$this->period,$a,$snapshot['input_hash'],'Synthetic use','capacity-use',$this->actor,$this->receipt['id']);
        $capacity=Bootstrap::buildContainer()->get(\MyInvoice\Service\Tax\Nonprofit\J6FundingCapacity::class);
        self::assertSame('60000',$capacity->claimedCost($this->supplier,$this->expense));
        self::assertSame('0',$capacity->claimedCost($this->supplier,$this->expense,$this->period));
        self::assertSame('0',$capacity->claimedCost(1,$this->expense));
        self::assertSame('0',$capacity->claimedCost($this->supplier,$this->income));
        $this->post('518','1.00');
        self::assertSame('0',$capacity->claimedCost($this->supplier,$this->expense,$this->period));
        try{$capacity->claimedCost($this->supplier,$this->expense);self::fail('Stale native J6 use must block capacity, never disappear');}
        catch(NonprofitTaxAssessmentException $e){self::assertSame('nonprofit_tax_funding_changed',$e->errorCode);}
    }

    /** Posouzení potvrzené dřív, než platila horní mez součtu překryvů, klonování ověří i přepíše se stejným výsledkem. */
    public function testFullCloneKeepsAssessmentOverTheOverlapBound():void
    {
        $overlapping=$this->assessmentOverOverlapBound();
        $this->pdo->commit();
        (new \MyInvoice\Service\Anonymization\AnonymizationService($this->cloneConfig))->run(new \MyInvoice\Service\Anonymization\AnonymizationOptions(source:$this->cloneSource,target:$this->cloneTarget,seed:'synthetic-overlap-clone'),static function():void{});
        $data=$this->cloneConfig->all();$data['db']['name']=$this->cloneTarget;
        $target=Connection::withoutSharedTestConnection(fn()=>new Connection(new \MyInvoice\Infrastructure\Config\Config($data)));
        try{
            $q=$target->pdo()->prepare('SELECT result_json FROM nonprofit_tax_assessments WHERE id=?');$q->execute([$overlapping]);
            self::assertSame(200000,json_decode((string)$q->fetchColumn(),true)['assessed_result_cents']);
        }finally{$target->close();}
    }

    /** Starší posouzení roku 2025: na uznatelných 2 000 z nákladu 10 000 čerpají dvě dotace po 2 000. Nové by mez překryvů odmítla. */
    private function assessmentOverOverlapBound():int
    {
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES (?,'2025-01-01','cz_504')")->execute([$this->supplier]);
        $period=(new AccountingPeriodRepository($this->cloneConnection??throw new \LogicException("Clone fixture is missing.")))->create($this->supplier,2025,'2025-01-01','2025-12-31');
        $row=static fn(int $id,string $kind,int $cents):array=>['id'=>'line:'.$id,'line_id'=>$id,'kind'=>$kind,'amount_cents'=>$cents,'activity'=>'main','activity_kind_id'=>1,
            'tax_regime'=>'subject','mandatory_non_deductible'=>false,'module_facts'=>[]];
        $snapshot=['supplier_id'=>$this->supplier,'period'=>['id'=>$period,'fiscal_year'=>2025,'starts_on'=>'2025-01-01','ends_on'=>'2025-12-31'],'frameworks'=>['cz_504'],'ruleset'=>NonprofitTaxRules::VERSION,
            'assessment_support'=>['automatic'=>true,'documented_manual'=>false,'automatic_from'=>NonprofitTaxRules::AUTOMATIC_FROM,'automatic_to'=>NonprofitTaxRules::AUTOMATIC_TO],
            'sources'=>[$row(1,'revenue',200000),$row(2,'revenue',200000),$row(3,'expense',1000000)],'findings'=>[],'accounting_result_cents'=>-600000,'ledger'=>[],'dimensions'=>[],'joint_projections'=>[],
            'source_references'=>[],'neutral_line_ids'=>[],'funding_history'=>[],'funding_reference_sources'=>[]];
        $snapshot['input_hash']=NonprofitTaxRules::hash($snapshot);
        $grant=['title'=>'public_operating_grant','evidence'=>'Synthetic grant','facts'=>['public_budget'=>true]];
        $use=static fn(int $source):array=>['source_id'=>'line:'.$source,'cost_id'=>'line:3','amount_cents'=>200000,'deductible_funded_cents'=>200000,'evidence'=>'Synthetic use'];
        $assessment=['profile'=>['kind'=>'narrow_vpp','evidence'=>'Synthetic statutes'],'activities'=>['1'=>['evidence'=>'Synthetic activity']],
            'decisions'=>['line:1'=>$grant,'line:2'=>$grant,'line:3'=>['title'=>'cost','evidence'=>'Synthetic cost','deductible_cents'=>200000,'legal_basis'=>'zdp_24_1']],
            'funding_sources'=>[],'funding_costs'=>[],'funding'=>[$use(1),$use(2)]];
        $result=\MyInvoice\Tests\Support\J6CalculatorFactory::legacy()->calculate($snapshot,$assessment);
        $request=NonprofitTaxRules::hash(['action'=>'confirm','period_id'=>$period,'assessment'=>$assessment,'input_hash'=>$snapshot['input_hash'],'reason'=>'Synthetic','actor'=>$this->actor,'expected_assessment_id'=>null]);
        $this->pdo->prepare("INSERT INTO nonprofit_tax_assessments(supplier_id,period_id,revision_no,status,reason,ruleset,storage_version,input_hash,request_hash,idempotency_key,snapshot_json,assessment_json,result_json,created_by)
            VALUES (?,?,1,'confirmed','Synthetic',?,'legacy_json_v1',?,?,'over-bound',?,?,?,?)")->execute([$this->supplier,$period,NonprofitTaxRules::VERSION,$snapshot['input_hash'],$request,
                NonprofitTaxRules::canonicalJson($snapshot),NonprofitTaxRules::canonicalJson($assessment),NonprofitTaxRules::canonicalJson($result),$this->actor]);
        return (int)$this->pdo->lastInsertId();
    }
}
