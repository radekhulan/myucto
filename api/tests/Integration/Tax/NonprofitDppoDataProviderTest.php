<?php

declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Tax;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\Reports\StatementNotesService;
use MyInvoice\Service\Tax\Nonprofit\{NonprofitLegalProfileService,NonprofitTaxAssessmentService,NonprofitDppoDataProvider,NonprofitDppoComputation};
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAcceptanceService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoFilingGate;
use MyInvoice\Service\Tax\Return\IncomeTaxSubmissionGate;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\NonprofitDppoAcceptanceFixture;
use PDO;
use PHPUnit\Framework\TestCase;
final class NonprofitDppoDataProviderTest extends TestCase
{
    use IsolatedSupplierTrait;
    use \MyInvoice\Tests\Support\PagedJ6AssessmentTrait;
    private Connection $db;private PDO $pdo;private int $supplier;private int $period;private int $actor;private array $catalog;private array $accounts=[];private int $kind;private \Psr\Container\ContainerInterface $container;
    protected function setUp():void
    {
        $this->container=Bootstrap::buildContainer();$this->db=$this->container->get(Connection::class);$this->pdo=$this->db->pdo();self::assertStringEndsWith('_test',(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn());$this->pdo->beginTransaction();$seed=(int)$this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();$this->actor=(int)$this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();$this->supplier=$this->createIsolatedSupplier($this->pdo,$seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry',taxpayer_type='po' WHERE id=?")->execute([$this->supplier]);$this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2025-01-01','cz_504')")->execute([$this->supplier]);$this->period=(new AccountingPeriodRepository($this->db))->create($this->supplier,2026,'2025-07-01','2026-06-30');
        $this->catalog=(new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier,'2025-07-01');$this->pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,'ACT','Synthetic activity')")->execute([$this->catalog['activity_kind']['id'],$this->supplier]);$this->kind=(int)$this->pdo->lastInsertId();
        foreach(['221'=>'asset','518'=>'expense','602'=>'revenue','644'=>'revenue']as$code=>$type){$this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')->execute([$this->supplier,(string)$code,'Synthetic '.$code,$type]);$this->accounts[$code]=(int)$this->pdo->lastInsertId();}
    }
    protected function tearDown():void{if($this->pdo->inTransaction())$this->pdo->rollBack();}
    private function profile():void
    {(new NonprofitLegalProfileService($this->db))->confirm($this->supplier,$this->period,['expected_revision'=>0,'idempotency_key'=>'legal','reason'=>'Synthetic review','profile'=>['kind'=>'narrow_vpp','entity_type'=>'association','main_activity_nonbusiness'=>true,'legal_basis'=>'zdp_17a','evidence'=>'Synthetic statutes']],$this->actor);}
    private function post(string $code,string $amount,string $entryDate='2025-08-01',bool $reverse=false):int
    {
        $expense=($code==='518') !== $reverse;$this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type) VALUES(?,?,?,'manual')")->execute([$this->supplier,$this->period,$entryDate]);$entry=(int)$this->pdo->lastInsertId();$line=0;
        foreach([[$code,$expense?'debit':'credit'],['221',$expense?'credit':'debit']]as$no=>[$account,$side]){$this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,?,?,?,?)')->execute([$this->supplier,$entry,$no+1,$this->accounts[$account],$side,$amount]);if($no===0){$line=(int)$this->pdo->lastInsertId();foreach(['activity'=>$this->catalog['activity']['values']['main'],'activity_kind'=>$this->kind,'tax_regime'=>$this->catalog['tax_regime']['values']['subject']]as$axis=>$value)$this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")->execute([$this->supplier,$line,$this->catalog[$axis]['id'],$value]);}}
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NOW() WHERE id=?')->execute([$entry]);return$line;
    }
    private function confirm(int $deductible=0):array
    {
        $j6=$this->container->get(NonprofitTaxAssessmentService::class);$snapshot=$j6->read($this->supplier,$this->period)['snapshot'];$a=['profile'=>['kind'=>'narrow_vpp','evidence'=>'Synthetic status'],'activities'=>[$this->kind=>['evidence'=>'Synthetic activity']],'decisions'=>[],'funding'=>[]];
        foreach($snapshot['sources']as$row)$a['decisions'][$row['id']]=['title'=>$row['kind']==='revenue'?'rent':'cost','evidence'=>'Synthetic title','legal_basis'=>'zdp_24_1','deductible_cents'=>$row['kind']==='expense'?$deductible:0];
        return$j6->confirm($this->supplier,$this->period,$a,$snapshot['input_hash'],'Synthetic review','j6',$this->actor);
    }
    public function testCanonicalJ6AndNativeStatementsUseTrueFiscalInterval():void
    {
        $this->profile();$this->post('602','800000.00');$this->post('518','300000.00');$a=$this->confirm(10000000);$p=$this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier,2026);
        self::assertSame('2025-07-01',$p['period']['starts_on']);self::assertSame('2026-06-30',$p['period']['ends_on']);self::assertSame(500000,$p['vh']);self::assertSame(20000000,$p['nonprofit']['bridge']['line_cents'][40]);self::assertSame($a['id'],$p['source_manifest']['assessment_id']);self::assertArrayHasKey('UR',$p['statements']['epo_rows']);self::assertSame(0,NonprofitDppoComputation::validate($p,[])['unused_reduction_addback_kc']);
    }
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testDppd10BankInterestInOneOrTwoBankMovements(bool $separate): void
    {
        $this->pdo->prepare("UPDATE accounting_periods SET starts_on='2026-01-01', ends_on='2026-12-31' WHERE id=?")->execute([$this->period]);
        $this->profile();
        $this->post('602', '800000.00', '2026-08-01');
        $this->post('644', $separate ? '10000.00' : '8100.00', '2026-09-01');
        if ($separate) {
            $this->post('644', '1900.00', '2026-09-02', reverse: true);
        }
        $this->confirmPagedJ6($this->container, $this->supplier, $this->period, $this->actor,
            ['kind' => 'narrow_vpp', 'evidence' => 'Synthetic profile'], null,
            [$this->kind => ['evidence' => 'Synthetic activity']],
            static fn(array $row): array => $row['account_code'] === '602'
                ? ['title' => 'rent', 'evidence' => 'Synthetic lease']
                : ['title' => 'bank_interest', 'evidence' => 'Synthetic bank statement', 'facts' => [
                    'domestic_bank_account' => true, 'foundation_endowment' => false,
                    'gross_interest_cents' => $row['amount_cents'] < 0 ? 0 : 1000000,
                    'withholding_cents' => $row['amount_cents'] === 1000000 ? 0 : 190000,
                ]], 'bank-interest');
        $data = $this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier, 2026);
        self::assertSame(808100, $data['vh']);
        self::assertSame(810000, $data['nonprofit']['bridge']['line_cents'][120]);
        NonprofitDppoAcceptanceFixture::accept($this->db, $this->supplier, $this->actor, 'dppd10');
        $notes = $this->container->get(StatementNotesService::class);
        foreach ($notes->build($this->supplier, $this->period)['sections'] as $section) {
            $notes->saveSection($this->supplier, 2026, $section['key'], 'Synthetic reviewed disclosure', $this->actor);
        }
        $service = $this->container->get(TaxReturnService::class);
        $draft = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        $draft = $service->saveInputs($this->supplier, 2026, 'po', ['nonprofit' => ['reduction_kc' => 300000,
            'reduction_evidence' => 'Synthetic reduction election']], $draft['return']['row_version'], $this->actor, partial: true);
        self::assertSame('passed', $service->previewXml($this->supplier, 2026, 'po')['xsd_status']);
        $final = $service->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        self::assertSame('final', $final['return']['status']);
        self::assertSame(105000, (int) $final['computed']['tax']);
        $xml = $service->buildXml($this->supplier, 2026, 'po')['xml'];
        self::assertStringContainsString('<DPPD10', $xml);
        self::assertStringContainsString('kc_ii130_120="8100"', $xml);
        (new IncomeTaxSubmissionGate($this->db))->assertReady($this->supplier, [
            'form_code' => 'dppdp9', 'period_year' => 2026, 'xml_content' => $xml,
        ]);
    }


    /** Finální přiznání se po změně roku přijetí dotace čte beze změny; podat ho jde až po novém posouzení. */
    public function testFinalReturnIsNotFiledAfterGrantYearChanges(): void
    {
        $current = $this->period;
        $this->period = $previous = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2025, '2025-01-01', '2025-06-30');
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $previous, ['expected_revision' => 0, 'idempotency_key' => 'legal-previous',
            'reason' => 'Synthetic review', 'profile' => ['kind' => 'narrow_vpp', 'entity_type' => 'association', 'main_activity_nonbusiness' => true,
                'legal_basis' => 'zdp_17a', 'evidence' => 'Synthetic statutes']], $this->actor);
        $grant = 'line:' . $this->post('602', '100.00', '2025-06-01');
        $assess = fn (int $period, string $key, array $funding = [], array $pools = []): int => $this->confirmPagedJ6($this->container, $this->supplier,
            $period, $this->actor, ['kind' => 'narrow_vpp', 'evidence' => 'Synthetic profile'], null, [$this->kind => ['evidence' => 'Synthetic activity']],
            static fn (array $row): array => match (true) {
                $row['id'] === $grant => ['title' => 'public_operating_grant', 'evidence' => 'Synthetic grant', 'facts' => ['public_budget' => true]],
                $row['kind'] === 'revenue' => ['title' => 'rent', 'evidence' => 'Synthetic lease'],
                default => ['title' => 'cost', 'evidence' => 'Synthetic cost', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => 0],
            }, $key, $funding, [], $pools);
        $assess($previous, 'grant-year');
        $this->period = $current;
        $this->profile();
        $this->post('602', '800000.00');
        $cost = 'line:' . $this->post('518', '100.00');
        $assess($current, 'drawing-year', [['source_id' => $grant, 'cost_id' => $cost, 'amount_cents' => 7000, 'evidence' => 'Synthetic grant use']],
            [['anchor' => $grant, 'members' => [$grant], 'evidence' => 'Synthetic pool']]);

        NonprofitDppoAcceptanceFixture::accept($this->db, $this->supplier, $this->actor);
        $notes = $this->container->get(StatementNotesService::class);
        foreach ($notes->build($this->supplier, $current)['sections'] as $section) {
            $notes->saveSection($this->supplier, 2026, $section['key'], 'Synthetic reviewed disclosure', $this->actor);
        }
        $service = $this->container->get(TaxReturnService::class);
        $draft = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        $final = $service->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        self::assertSame('final', $final['return']['status']);
        $xml = $service->buildXml($this->supplier, 2026, 'po')['xml'];
        $submission = ['form_code' => 'dppdp9', 'period_year' => 2026, 'xml_content' => $xml];
        $gate = new NonprofitDppoFilingGate($this->db);
        self::assertArrayHasKey('filing_proof_hash', $gate->submission($this->supplier, $submission, true));

        $this->period = $previous;
        $this->post('518', '1.00', '2025-06-02');
        $read = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        self::assertSame('final', $read['return']['status']);
        self::assertSame($final['computed']['tax'], $read['computed']['tax']);
        self::assertSame($xml, $service->buildXml($this->supplier, 2026, 'po')['xml']);
        foreach ([true, false] as $filing) {
            try {
                $gate->submission($this->supplier, $submission, true, $filing);
                self::fail('Přiznání prošlo i po změně roku přijetí dotace.');
            } catch (TaxReturnException $error) {
                self::assertSame('nonprofit_dppo_j6_receipt_invalid', $error->errorCode);
                self::assertStringContainsString('01.01.2025–30.06.2025', $error->getMessage());
            }
        }
    }

    public static function notesSources(): array
    {
        return ['generated' => [false], 'uploaded' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notesSources')]
    public function testNative2026FinalizationPinsAndUsesDppd10(bool $upload): void
    {
        $this->pdo->prepare("UPDATE accounting_periods SET starts_on='2026-01-01', ends_on='2026-12-31' WHERE id=?")
            ->execute([$this->period]);
        $this->profile();
        $this->post('602', '800000.00', '2026-08-01');
        $this->confirm();
        $notes = $this->container->get(StatementNotesService::class);
        foreach ($upload ? [] : $notes->build($this->supplier, $this->period)['sections'] as $section) {
            $notes->saveSection($this->supplier, 2026, $section['key'], 'Synthetic reviewed disclosure', $this->actor);
        }

        $old = NonprofitDppoAcceptanceFixture::accept($this->db, $this->supplier, $this->actor);
        $acceptances = new NonprofitDppoAcceptanceService($this->db);
        self::assertFalse($acceptances->isAccepted($this->supplier, 'dppd10'));
        $new = NonprofitDppoAcceptanceFixture::accept($this->db, $this->supplier, $this->actor, 'dppd10');
        self::assertGreaterThan($old['revision_no'], $new['revision_no']);
        self::assertNull($new['previous_id']);
        self::assertSame($old['id'], $acceptances->state($this->supplier, 'dppdp9')['head']['id']);

        $service = $this->container->get(TaxReturnService::class);
        $read = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        $draft = $service->saveInputs(
            $this->supplier, 2026, 'po',
            ['nonprofit' => ['reduction_kc' => 300000, 'reduction_evidence' => 'Synthetic reduction election']],
            $read['return']['row_version'], $this->actor, partial: true,
        );
        $pdf = \MyInvoice\Service\Anonymization\PlaceholderFiles::pdf();
        if ($upload) {
            $before = $draft['nonprofit_filing_proof_hash'];
            $draft = $service->changeStatementPdf($this->supplier, 2026, 'radne', 1, $draft['return']['row_version'], $this->actor, $pdf);
            self::assertNotSame($before, $draft['nonprofit_filing_proof_hash']);
        }
        self::assertSame('dppd10', $draft['podklady']['nonprofit_calculation']['form_manifest']['form_code']);
        $preview = $service->previewXml($this->supplier, 2026, 'po');
        self::assertSame('passed', $preview['xsd_status']);
        $final = $service->finalize(
            $this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash'],
        );
        self::assertSame('final', $final['return']['status']);
        self::assertSame(105000, (int) $final['computed']['tax']);
        $built = $service->buildXml($this->supplier, 2026, 'po');
        self::assertSame('dppdp9', $built['form_code']);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($built['xml']));
        $xpath = new \DOMXPath($document);
        self::assertSame('D10', $xpath->evaluate('string(/Pisemnost/DPPD10/VetaD/@dokument)'));
        self::assertSame('504', $xpath->evaluate('string(/Pisemnost/DPPD10/VetaD/@uv_vyhl)'));
        self::assertGreaterThan(0, $xpath->query('/Pisemnost/DPPD10/VetaUR')->length);
        self::assertSame(0, $xpath->query('/Pisemnost/DPPD10/VetaUZ')->length);
        $files = $xpath->query('/Pisemnost/DPPD10/Prilohy/PredepsanaPriloha[@kod="PP_OPISPUV"]');
        self::assertSame(1, $files->length);
        self::assertStringStartsWith('%PDF-', base64_decode($files->item(0)->textContent, true));
        if ($upload) {
            self::assertSame($pdf, base64_decode($files->item(0)->textContent, true));
            try {
                $service->changeStatementPdf($this->supplier, 2026, 'radne', 1, $final['return']['row_version'], $this->actor, null);
                self::fail('Final PDF replaced');
            } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $e) {
                self::assertSame('return_finalized', $e->errorCode);
            }
        }
        $gate = new IncomeTaxSubmissionGate($this->db);
        $gate->assertReady($this->supplier, ['form_code' => 'dppdp9', 'period_year' => 2026, 'xml_content' => $built['xml']]);

        $acceptances->change(
            $this->supplier, NonprofitDppoAcceptanceService::REVOKE, false, '', 'Synthetic revocation',
            'synthetic-d10-revoke', $new['id'], $this->actor, 'dppd10',
        );
        self::assertFalse($acceptances->isAccepted($this->supplier, 'dppd10'));
        self::assertTrue($acceptances->isAccepted($this->supplier, 'dppdp9'));
    }

    public function testNativeAdjustmentCannotAddBackPreviouslyExcludedExpenseTwice():void
    {
        $this->profile();$this->post('602','800000.00');$cost=$this->post('518','300000.00');$this->confirm(10000000);$input=['nonprofit'=>['adjustments'=>[['kind'=>'expense_addback','source_id'=>'line:'.$cost,'amount_cents'=>10000001,'legal_basis'=>'zdp_25','evidence'=>'Synthetic selected adjustment']]]];$this->expectException(TaxReturnException::class);$this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier,2026,$input);
    }
    public function testNativeSelectedAdjustmentBindsActualExpenseAndJ6Receipt():void
    {
        $this->profile();$this->post('602','800000.00');$cost=$this->post('518','300000.00');$a=$this->confirm(10000000);$input=['nonprofit'=>['adjustments'=>[['kind'=>'expense_addback','source_id'=>'line:'.$cost,'amount_cents'=>5000000,'legal_basis'=>'zdp_25','evidence'=>'Synthetic selected adjustment']]]];$p=$this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier,2026,$input);self::assertSame(25000000,NonprofitDppoComputation::validate($p,$input)['line_cents'][40]);self::assertSame($a['request_hash'],$p['nonprofit']['adjustments'][0]['proof']['request_hash']);
    }
    public function testLegacyJ6DoesNotCreateLegalProfileImplicitly():void
    {$this->confirm();$this->expectException(TaxReturnException::class);$this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier,2026);}
    public function testSameAmountLegalProfileRefreshInvalidatesDppoSourceProof():void
    {
        $this->profile();$this->confirm();$profile=new NonprofitLegalProfileService($this->db);$a=$profile->read($this->supplier,$this->period)['latest'];$facts=$a['profile'];unset($facts['reduction_band'],$facts['ruleset']);$profile->confirm($this->supplier,$this->period,['expected_revision'=>1,'idempotency_key'=>'legal-refresh','reason'=>'Synthetic refresh','profile'=>$facts],$this->actor);$this->expectException(TaxReturnException::class);$this->expectExceptionMessage('právnímu profilu');$this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier,2026);
    }
}
