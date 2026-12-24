<?php

declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Property;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\Property\Charges\Issuance\{IssuanceReadRepository,IssuanceRepository};
use MyInvoice\Service\Property\Charges\Issuance\{IssuanceException,IssuanceJournalProof,IssuancePreviewService};
use MyInvoice\Service\Property\Payments\PaymentJournalProof;
use MyInvoice\Tests\Support\ChargeIssuanceFixture;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
final class IssuanceBatchLedgerProofTest extends TestCase
{
    use ChargeIssuanceFixture;
    private Connection $db;
    private array $f;
    private array $batch;
    private IssuanceRepository $owner;
    protected function setUp():void
    {
        $container=Bootstrap::buildContainer();$this->db=Connection::withoutSharedTestConnection(static fn()=>$container->get(Connection::class));self::assertStringEndsWith('_test',$this->db->pdo()->query('SELECT DATABASE()')->fetchColumn());$this->db->pdo()->beginTransaction();$this->f=$this->issuanceFixture($this->db);$this->owner=$container->get(IssuanceRepository::class);$preview=(new IssuancePreviewService($this->db))->preview($this->f['supplier'],$this->f['issue_request']);$this->batch=$this->owner->issue($this->f['supplier'],['request'=>$this->f['issue_request'],'preview_hash'=>$preview['preview_hash'],'idempotency_key'=>'batch-ledger-proof'],$this->f['actor']);
    }
    protected function tearDown():void
    {
        if(isset($this->db)){$this->db->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]);if($this->db->pdo()->inTransaction())$this->db->pdo()->rollBack();$this->db->close();}
    }
    private function post():array{return $this->owner->post($this->f['supplier'],$this->batch['id'],array_map(static fn($charge)=>['id'=>$charge['id'],'row_version'=>$charge['row_version']],$this->batch['charges']),$this->f['actor']);}
    public function testLateNativeWriteCannotInvalidateAnEarlierLedgerAfterItsIndividualCheck():void
    {
        $p=$this->db->pdo();$first=$this->batch['charges'][0]['id'];$last=$this->batch['charges'][array_key_last($this->batch['charges'])]['id'];$fired=false;$supplier=$this->f['supplier'];
        $hook=function(string $sql,?array $params)use($p,$first,$last,$supplier,&$fired):void{
            if($fired||!str_contains($sql,'INSERT INTO unit_charge_issue_audit')||($params[2]??null)!==$last||($params[3]??null)!=='posted')return;
            $fired=true;$q=$p->prepare("UPDATE journal_entries SET entry_date='2026-01-02' WHERE supplier_id=? AND source_type='unit_charge' AND source_id=?");$q->execute([$supplier,$first]);self::assertSame(1,$q->rowCount());
        };
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[IssuanceLateWriteStatement::class,[$hook]]);
        try{$this->post();self::fail('The complete final native ledger graph must be proved before committing the batch');}catch(IssuanceException $e){self::assertSame('property_charge_issue_ledger_mismatch',$e->errorCode);}finally{$p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]);}
        self::assertTrue($fired);$q=$p->prepare("SELECT COUNT(*) FROM journal_entries WHERE supplier_id=? AND source_type='unit_charge'");$q->execute([$supplier]);self::assertSame(0,(int)$q->fetchColumn());$q=$p->prepare('SELECT DISTINCT status FROM unit_charges WHERE supplier_id=? AND batch_id=?');$q->execute([$supplier,$this->batch['id']]);self::assertSame(['draft'],$q->fetchAll(PDO::FETCH_COLUMN));
    }
    public function testNativeReceiptRetryIsIdenticalAndRevalidatesEveryPhysicalEntry():void
    {
        $posted=$this->post();self::assertSame($posted,$this->post());self::assertCount(12,$posted['charges']);$p=$this->db->pdo();$q=$p->prepare("UPDATE journal_entries SET entry_date='2026-01-02' WHERE supplier_id=? AND id=?");$q->execute([$this->f['supplier'],$posted['charges'][0]['journal_entry_id']]);
        try{$this->post();self::fail('Idempotent receipt must not authorize a changed physical ledger');}catch(IssuanceException $e){self::assertSame('property_charge_issue_ledger_mismatch',$e->errorCode);}
    }
    /** Opakovaný doklad nesmí řádky zdvojit a prázdný seznam nic nečte. */
    public function testRepeatedAndMissingEntriesDoNotChangeTheProof():void
    {
        $ids=array_column($this->post()['charges'],'id');$supplier=$this->f['supplier'];$proof=new IssuanceJournalProof($this->db);$payments=new PaymentJournalProof($this->db);
        $proofs=array_map(static fn(array $charge)=>['entry_id'=>$charge['journal_entry_id'],'charge'=>$charge,'reversal'=>false],array_values((new IssuanceReadRepository($this->db))->findMany($supplier,$ids,true)));
        self::assertCount(12,$proofs);$proof->assertEntries($supplier,[...$proofs,...$proofs]);$proof->assertEntries($supplier,[]);self::assertSame([],$payments->currentMany($supplier,[]));
        // 501 zápisů: hranice dávky, opakované id na začátku i na konci.
        [$other,$period,$account]=$this->otherCompany();$p=$this->db->pdo();
        $p->exec("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) SELECT $other,$period,'2026-01-01','manual','Synthetic other entry',NOW() FROM seq_1_to_501");
        $p->exec("INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) SELECT $other,e.id,n.seq,$account,IF(n.seq=1,'debit','credit'),100 FROM journal_entries e JOIN seq_1_to_2 n WHERE e.supplier_id=$other");
        $entries=array_map('intval',$p->query("SELECT id FROM journal_entries WHERE supplier_id=$other ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));self::assertCount(501,$entries);
        $ledgers=$payments->currentMany($other,[...$entries,$entries[0],$entries[500]]);
        self::assertSame($entries,array_keys($ledgers));self::assertSame([2],array_values(array_unique(array_map(static fn(array $ledger)=>count($ledger['lines']),$ledgers))));
    }
    public function testFullDimensionLockBatchesLookUpEachLineByPrimaryKey():void
    {
        $p=$this->db->pdo();$supplier=$this->f['supplier'];$repo=new DimensionAssignmentRepository($this->db);
        $queries=[];
        $hook=static function(string $sql,?array $params)use(&$queries):void{
            if(str_contains($sql,'journal_entry_line_dimension'))$queries[]=[$sql,$params];
        };
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[IssuanceLateWriteStatement::class,[$hook]]);
        try{
            $ids=[...range(1,1000),1,1000];
            foreach(['lineDimensions','lineSplits','lineOrigins','lineSplitOrigins'] as $method){
                self::assertSame([],$repo->$method($supplier,[],true));
                self::assertSame([],$repo->$method($supplier,$ids,true));
            }
        }finally{
            $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]);
        }
        self::assertCount(4,$queries);
        foreach($queries as [$sql,$params]){
            self::assertStringEndsWith(' FOR UPDATE',$sql);
            self::assertCount(1001,$params);
            $q=$p->prepare('EXPLAIN '.$sql);$q->execute($params);
            $plan=array_column(array_filter($q->fetchAll(PDO::FETCH_ASSOC),static fn(array $row)=>$row['table']!==null),null,'table');
            self::assertSame(['ref','PRIMARY'],[$plan['d']['type'],$plan['d']['key']]);
        }
    }
    /** @return array{int,int,int} firma, období a účet */
    private function otherCompany():array
    {
        $p=$this->db->pdo();$supplier=$this->f['supplier'];
        $p->exec("INSERT INTO supplier(company_name,street,city,zip,country_id,email,default_currency_id,default_vat_rate_id) SELECT 'Synthetic other company','Synthetic 1','Synthetic','11000',country_id,'other@example.test',default_currency_id,default_vat_rate_id FROM supplier WHERE id=".$supplier);$other=(int)$p->lastInsertId();
        $p->exec("INSERT INTO accounting_periods(supplier_id,fiscal_year,starts_on,ends_on) VALUES($other,2026,'2026-01-01','2026-12-31')");$period=(int)$p->lastInsertId();
        $p->exec("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES($other,'315999','Synthetic account','asset')");$account=(int)$p->lastInsertId();
        return [$other,$period,$account];
    }
    /** Dotaz po jednotlivých zápisech vrací totéž a ve stejném pořadí jako prostý `IN`, cizí firmě a neexistujícímu zápisu nic. */
    public function testLedgerLinesQueryReturnsTheSameRowsAsPlainList():void
    {
        $ids=array_column($this->post()['charges'],'journal_entry_id');$p=$this->db->pdo();$supplier=$this->f['supplier'];
        $plain=$p->prepare('SELECT l.*,a.account_code FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id AND a.supplier_id=l.supplier_id WHERE l.supplier_id=? AND l.entry_id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY l.entry_id,l.line_no,l.id');
        $plain->execute([$supplier,...$ids]);$expected=$plain->fetchAll(PDO::FETCH_ASSOC);self::assertCount(12,array_unique(array_column($expected,'entry_id')));
        [$other,$period,$account]=$this->otherCompany();
        $p->exec("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) VALUES($other,$period,'2026-01-01','manual','Synthetic other entry',NOW())");$foreign=(int)$p->lastInsertId();
        $p->exec("INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES($other,$foreign,1,$account,'debit',100),($other,$foreign,2,$account,'credit',100)");
        $asked=[...array_reverse($ids),$foreign,max($foreign,...$ids)+1000000];
        foreach(['',' FOR UPDATE'] as $lock){
            $q=$p->prepare(IssuanceJournalProof::ledgerLinesSql(count($asked)).$lock);$q->execute([...$asked,$supplier]);self::assertSame($expected,$q->fetchAll(PDO::FETCH_ASSOC));
            $q->execute([...$asked,$other]);self::assertSame([[$foreign,1],[$foreign,2]],array_map(static fn(array $row)=>[(int)$row['entry_id'],(int)$row['line_no']],$q->fetchAll(PDO::FETCH_ASSOC)));
        }
        // Od 200 zápisů by se databáze rozhodovala podle statistik; pevný index platí pro každou délku seznamu.
        $q=$p->prepare('EXPLAIN '.IssuanceJournalProof::ledgerLinesSql(250));$q->execute([...range(1,250),$supplier]);$plan=array_column(array_filter($q->fetchAll(PDO::FETCH_ASSOC),static fn(array $row)=>$row['table']!==null),null,'table');
        self::assertSame(['ref','idx_jel_supplier_entry'],[$plan['l']['type'],$plan['l']['key']]);self::assertSame('uq_coa_supplier_id',$plan['a']['key']);
    }
}
final class IssuanceLateWriteStatement extends PDOStatement
{
    protected function __construct(private readonly \Closure $hook){}
    public function execute(?array $params=null):bool{$result=parent::execute($params);($this->hook)($this->queryString,$params);return $result;}
}
