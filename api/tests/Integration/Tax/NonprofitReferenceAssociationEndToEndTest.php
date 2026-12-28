<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAcceptanceService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoFilingGate;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStoredProof;
use MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingsLedger;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingsService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxSavingUseGuard;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Referenční spolek TJ Příklad (syntetický etalon E0) od zdrojových operací přes
 * daňové posouzení po druzích činností až po DPPO 504: základ 100 000 Kč, snížení
 * podle § 20 odst. 7 o 100 000 Kč, daň 0 Kč, úspora 21 000 Kč a její použití
 * v následujícím zdaňovacím období.
 *
 * Etalon popisuje kalendářní rok 2026. Připnutý formulář DPPDP9 05.01.01 ale začátek
 * roku 2026 nepřijímá (finalizace, XML i podání jsou pro něj zavřené), proto test
 * používá stejné částky v kalendářním roce 2025, který spadá do týchž pravidel 2024-2026.
 * Společná režie O-13/O-14 se zaúčtuje rovnou do materializovaných kombinací; samotná
 * alokace je pokrytá testy společných alokací.
 */
final class NonprofitReferenceAssociationEndToEndTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const SOURCES_INCOMPLETE = 'Některé účetní řádky nejdou použít pro daňové posouzení: jejich členění je neúplné, chybné nebo nedoložené, nebo je zápis nejednoznačný. Které to jsou a jak je opravit, ukáže Zjištění podkladů v daňovém posouzení období.';

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private int $supplier;
    private int $actor;
    private int $period;
    private int $year = 2025;
    private array $catalog;
    private array $kinds = [];
    private array $accounts = [];
    private array $lines = [];

    /** Začátek účetního období: dřívější zápisy etalonu se posunou na něj. */
    private string $firstDay = '';

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry',taxpayer_type='po' WHERE id=?")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2025-01-01','cz_504')")
            ->execute([$this->supplier]);
        $this->period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2025, '2025-01-01', '2025-12-31');
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2025-01-01');
        foreach (['sport', 'education', 'rental', 'membership', 'general_support', 'culture_free_events'] as $code) {
            $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
                ->execute([$this->catalog['activity_kind']['id'], $this->supplier, strtoupper($code), 'Syntetický druh ' . $code]);
            $this->kinds[$code] = (int) $this->pdo->lastInsertId();
        }
        $types = ['221' => 'asset', '022' => 'asset', '082' => 'asset', '348' => 'asset', '321' => 'liability', '901' => 'equity', '931' => 'equity', '932' => 'equity',
            '501' => 'expense', '518' => 'expense', '551' => 'expense',
            '602' => 'revenue', '649' => 'revenue', '682' => 'revenue', '684' => 'revenue', '691' => 'revenue'];
        foreach ($types as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testReferenceAssociationReachesZeroTaxSavingAndNextPeriodUse(): void
    {
        $this->postReferenceYear();
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-2025'), $this->actor);

        $j6 = $this->container->get(NonprofitTaxAssessmentService::class);
        $snapshot = $j6->read($this->supplier, $this->period)['snapshot'];
        self::assertSame([], $snapshot['findings']);
        self::assertSame(13040000, $snapshot['accounting_result_cents']);
        $confirmed = $j6->confirm($this->supplier, $this->period, $this->referenceAssessment(), $snapshot['input_hash'],
            'Syntetické posouzení TJ Příklad', 'tj-j6-2025', $this->actor);
        $result = $confirmed['result'];
        self::assertSame(13040000, $result['accounting_result_cents']);
        self::assertSame(10000000, $result['assessed_result_cents']);
        $rows = array_column($result['rows'], null, 'id');
        self::assertSame(2500000, $rows[$this->lines['O-08']]['deductible_cents']);
        self::assertSame(5500000, $rows[$this->lines['O-08']]['funded_excluded_cents']);
        self::assertSame('subject', $rows[$this->lines['O-01']]['classification']['regime']);
        self::assertSame('exempt', $rows[$this->lines['O-04']]['classification']['regime']);
        self::assertSame('exempt', $rows[$this->lines['O-05']]['classification']['regime']);
        self::assertSame('out_of_scope', $rows[$this->lines['O-06']]['classification']['regime']);
        self::assertSame('out_of_scope', $rows[$this->lines['O-21']]['classification']['regime']);

        self::assertSame('return', $rows[$this->lines['O-01']]['classification']['method']);
        $this->saveStatementNotes(2025, $this->period);
        $service = $this->container->get(TaxReturnService::class);
        $read = $service->getReturn($this->supplier, 2025, 'po', $this->actor);
        $draft = $service->saveInputs($this->supplier, 2025, 'po', ['nonprofit' => ['reduction_kc' => 100000,
            'reduction_evidence' => 'Syntetický předem schválený plán použití úspory']], $read['return']['row_version'], $this->actor, partial: true);
        $saving = $draft['computed']['nonprofit']['saving'];
        self::assertSame(100000, $saving['base_before_reduction_kc']);
        self::assertSame(100000, $saving['reduction_kc']);
        self::assertSame(21000, $saving['tax_without_reduction_kc']);
        self::assertSame(0, $saving['tax_with_reduction_kc']);
        self::assertSame(21000, $saving['saving_kc']);
        self::assertSame(0, (int) $draft['computed']['tax']);

        try {
            $service->finalize($this->supplier, 2025, 'po', $draft['return']['row_version'], $this->actor,
                expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
            self::fail('DPPO 504 finalization passed without accepted calculation.');
        } catch (TaxReturnException $e) {
            self::assertSame('nonprofit_dppo_calculation_not_accepted', $e->errorCode);
        }
        (new NonprofitDppoAcceptanceService($this->db))->change($this->supplier, NonprofitDppoAcceptanceService::ACCEPT, true,
            'Syntetický protokol porovnání s etalonem TJ Příklad', 'Syntetická akceptace výpočtu', 'tj-accept', null, $this->actor);
        $draft = $service->getReturn($this->supplier, 2025, 'po', $this->actor);
        $final = $service->finalize($this->supplier, 2025, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        self::assertSame('final', $final['return']['status']);
        self::assertSame(0, (int) $final['computed']['tax']);
        $built = $service->buildXml($this->supplier, 2025, 'po');
        self::assertStringContainsString('uv_vyhl="504"', $built['xml']);
        // Kategorie ÚJ: bez ní zkušební EPO nativní 504 odmítlo („Kategorie účetní jednotky musí být vyplněna").
        self::assertMatchesRegularExpression('/<VetaD [^>]*kat_uj="[MLSV]"/', $built['xml']);
        $this->assertExemptAppendixMatchesLines($built['xml']);
        $this->assertExemptAppendixOutsideStoredProof($service, $built['xml']);

        $savings = new NonprofitTaxSavingsService($this->db);
        $source = $savings->context($this->supplier)['sources'][0];
        self::assertSame('2100000', $source['source']['saving_cents']);
        self::assertSame(100000, $source['source']['reduction_kc']);

        $next = $this->nextPeriodWithCost();
        $due = $this->due($next['period']);
        self::assertSame(100000, $due['addback_kc']);
        $source = $savings->context($this->supplier)['sources'][0];
        $input = ['cost_line_id' => $next['line'], 'amount_cents' => '2100000', 'purpose' => 'nonbusiness',
            'evidence' => 'Syntetické použití úspory na nepodnikatelský náklad'];
        $preview = $savings->previewUse($this->supplier, $source['source']['id'], $input);
        $use = $savings->confirmUse($this->supplier, $source['source']['id'], $input, $preview['preview_hash'],
            $preview['head_hash'], 'tj-saving-use', $this->actor);
        self::assertSame('use', $use['operation']);
        self::assertSame(0, $this->due($next['period'])['addback_kc']);
        self::assertSame('0', $savings->context($this->supplier)['sources'][0]['remaining_cents']);

        $guard = new NonprofitTaxSavingUseGuard($this->db);
        self::assertFalse($guard->assertEntryChange($this->supplier, $this->lineEntry($this->lines['O-03']), [], '2025-03-01'));
        try {
            $guard->assertEntryChange($this->supplier, $next['entry'], null, null);
            self::fail('Expense proving the tax saving use was released for change.');
        } catch (PostingException $e) {
            self::assertSame('nonprofit_tax_saving_cost_in_use', $e->errorCode);
        }
    }

    /**
     * Kontrolní příklad DPPO 504 s hospodářskou činností nad pásmem 300 000 Kč (§ 20 odst. 7 ZDP):
     * snížení až o 30 %, nejvýše o 1 000 000 Kč; je-li 30 % méně než 300 000 Kč, lze snížit
     * až o 300 000 Kč, nejvýše do výše základu.
     *
     * Etalon TJ Příklad (základ 100 000 Kč) + další nájem v hospodářské činnosti:
     *   a) + 1 350 000 → základ 1 450 000, limit 30 % = 435 000
     *      ř. 270 = 1 015 000, daň 213 150; bez snížení 304 500; úspora 91 350
     *   b) + 4 900 000 → základ 5 000 000, 30 % = 1 500 000, limit 1 000 000
     *      ř. 270 = 4 000 000, daň 840 000; bez snížení 1 050 000; úspora 210 000
     * Snížení o korunu nad limit výpočet odmítne.
     *
     * @return iterable<string,array{0:string,1:int,2:int,3:int,4:int}>
     */
    public static function reductionBandCases(): iterable
    {
        yield '30 % základu' => ['1350000.00', 1450000, 435000, 213150, 91350];
        yield 'strop 1 000 000 Kč' => ['4900000.00', 5000000, 1000000, 840000, 210000];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reductionBandCases')]
    public function testGoldenReductionBandsForLargerBusinessBase(string $rent, int $base, int $limit, int $tax, int $saving): void
    {
        $this->postReferenceYear();
        $regime = $this->catalog['tax_regime']['values'];
        $this->entry('O-03b', $this->year . '-06-01', [['602', 'credit', $rent,
            [$this->catalog['activity']['values']['economic'], $this->kinds['rental'], $regime['subject']]], ['221', 'debit', $rent]]);
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-band'), $this->actor);
        $j6 = $this->container->get(NonprofitTaxAssessmentService::class);
        $snapshot = $j6->read($this->supplier, $this->period)['snapshot'];
        $assessment = $this->referenceAssessment();
        $assessment['decisions'][$this->lines['O-03b']] = $assessment['decisions'][$this->lines['O-03']];
        $confirmed = $j6->confirm($this->supplier, $this->period, $assessment, $snapshot['input_hash'],
            'Syntetické posouzení pásma snížení', 'tj-j6-band', $this->actor);
        self::assertSame($base * 100, $confirmed['result']['assessed_result_cents']);
        $this->saveStatementNotes(2025, $this->period);

        $service = $this->container->get(TaxReturnService::class);
        $read = $service->getReturn($this->supplier, 2025, 'po', $this->actor);
        $evidence = 'Syntetický předem schválený plán použití úspory';
        try {
            $service->saveInputs($this->supplier, 2025, 'po', ['nonprofit' => ['reduction_kc' => $limit + 1, 'reduction_evidence' => $evidence]],
                $read['return']['row_version'], $this->actor, partial: true);
            self::fail('Snížení nad limit § 20 odst. 7 prošlo.');
        } catch (TaxReturnException $e) {
            self::assertSame('nonprofit_dppo_reduction_exceeded', $e->errorCode);
        }
        $read = $service->getReturn($this->supplier, 2025, 'po', $this->actor);
        $draft = $service->saveInputs($this->supplier, 2025, 'po', ['nonprofit' => ['reduction_kc' => $limit, 'reduction_evidence' => $evidence]],
            $read['return']['row_version'], $this->actor, partial: true);
        $result = $draft['computed']['nonprofit']['saving'];
        self::assertSame($base, $result['base_before_reduction_kc']);
        self::assertSame($limit, $result['reduction_kc']);
        self::assertSame($tax, $result['tax_with_reduction_kc']);
        self::assertSame($tax + $saving, $result['tax_without_reduction_kc']);
        self::assertSame($saving, $result['saving_kc']);
        $lines = array_column($draft['computed']['lines'], 'value', 'line');
        self::assertSame((float) $limit, $lines[251]);
        self::assertSame((float) ($base - $limit), $lines[270]);
        self::assertSame((float) $tax, $lines[290]);
    }

    public function testSavedReductionAboveLoweredLimitStaysReadableAndCorrectableOverHttp(): void
    {
        // D21: základ po uložení snížení klesne (nový náklad a nové posouzení). Přiznání musí jít dál načíst
        // a snížení opravit; částka se sama neořízne.
        $this->postReferenceYear();
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-lowered'), $this->actor);
        $first = $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-lowered-1-' . $this->supplier);
        $this->saveStatementNotes($this->year, $this->period);
        $path = '/po/' . $this->year;
        [$status, $read] = $this->http('GET', $path, prefix: '/api/tax-return');
        self::assertSame(200, $status, json_encode($read));
        [$status, $saved] = $this->http('PUT', $path . '/inputs', ['inputs' => ['nonprofit' => ['reduction_kc' => 100000,
            'reduction_evidence' => 'Syntetický předem schválený plán použití úspory']], 'row_version' => $read['return']['row_version']], '/api/tax-return');
        self::assertSame(200, $status, json_encode($saved));
        self::assertSame(100000, $saved['computed']['nonprofit']['saving']['reduction_kc']);

        $this->lowerReferenceBase('2000000', (int) $first['assessment_id']);

        [$status, $read] = $this->http('GET', $path, prefix: '/api/tax-return');
        self::assertSame(200, $status, json_encode($read, JSON_UNESCAPED_UNICODE));
        self::assertSame(100000, $read['return']['inputs']['nonprofit']['reduction_kc']);
        $this->assertPreliminary($read, 'reduction');
        self::assertEquals([100000, 80000], [$read['invalid_inputs'][0]['amount'], $read['invalid_inputs'][0]['limit']]);
        self::assertStringContainsString('100 000 / 80 000', array_column($read['prefinalize_check']['checks'], null, 'key')['invalid_inputs']['value']['issues'][0]);
        // Daň je spočítaná bez snížení: 21 % z 80 000 Kč.
        self::assertSame([16800, 0], [(int) $read['computed']['tax'], $read['computed']['nonprofit']['saving']['reduction_kc']]);
        $this->assertStrictPathsRefuse($read, 'nonprofit_dppo_reduction_exceeded');
        // Jiná, stále nadlimitní částka se neuloží; na limitu projde a předběžnost skončí.
        $refused = $this->putInputs($read, ['nonprofit' => ['reduction_kc' => 90000]], 422);
        self::assertSame('nonprofit_dppo_reduction_exceeded', $refused['error']['code']);
        self::assertStringContainsString('90 000 / 80 000', $refused['error']['message']);
        $fixed = $this->putInputs($read, ['nonprofit' => ['reduction_kc' => 80000]]);
        self::assertSame([false, 0], [$fixed['preliminary'], (int) $fixed['computed']['tax']]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('loweredBaseCases')]
    public function testFinalReturnReopensWhenBaseFellBelowSavedReduction(string $lowerCents): void
    {
        // Snížení je přesně na limitu (celý základ); po finalizaci základ klesne, i jen o korunu. Vrácení do konceptu
        // přiznání znovu načítá, takže nesmí skončit chybou limitu a uložená částka zůstane.
        $this->pagedReferenceYearFinal();
        $q = $this->pdo->prepare('SELECT MAX(id) FROM nonprofit_tax_assessments WHERE supplier_id=? AND period_id=?');
        $q->execute([$this->supplier, $this->period]);
        $this->lowerReferenceBase($lowerCents, (int) $q->fetchColumn());
        $path = '/po/' . $this->year;
        [$status, $final] = $this->http('GET', $path, prefix: '/api/tax-return');
        self::assertSame([200, 'final'], [$status, $final['return']['status'] ?? null], json_encode($final, JSON_UNESCAPED_UNICODE));
        [$status, $reopened] = $this->http('POST', $path . '/reopen', ['row_version' => $final['return']['row_version']], '/api/tax-return');
        self::assertSame(200, $status, json_encode($reopened, JSON_UNESCAPED_UNICODE));
        self::assertSame(['draft', 100000], [$reopened['return']['status'], $reopened['return']['inputs']['nonprofit']['reduction_kc']]);
        $this->assertPreliminary($reopened, 'reduction');

        // Oprava na nový limit a opětovná finalizace dokončí celý životní cyklus.
        $limit = 100000 - intdiv((int) $lowerCents, 100);
        self::assertEquals($limit, $reopened['invalid_inputs'][0]['limit']);
        $fixed = $this->putInputs($reopened, ['nonprofit' => ['reduction_kc' => $limit]]);
        self::assertFalse($fixed['preliminary']);
        [$status, $again] = $this->http('POST', $path . '/finalize', ['row_version' => $fixed['return']['row_version'],
            'nonprofit_filing_proof_hash' => $fixed['nonprofit_filing_proof_hash']], '/api/tax-return');
        self::assertSame([200, 'final'], [$status, $again['return']['status'] ?? null], json_encode($again, JSON_UNESCAPED_UNICODE));
        self::assertSame([$limit, 0], [$again['computed']['nonprofit']['saving']['reduction_kc'], (int) $again['computed']['tax']]);
        self::assertStringContainsString('uv_vyhl="504"', $this->container->get(TaxReturnService::class)->buildXml($this->supplier, $this->year, 'po')['xml']);
    }

    /** @return iterable<string,array{string}> */
    public static function loweredBaseCases(): iterable
    {
        yield 'o 20 000 Kč' => ['2000000'];
        yield 'o korunu pod hranici limitu' => ['100'];
    }

    /** Nový náklad v hospodářské činnosti a nové posouzení sníží základ 100 000 Kč o zadané haléře. */
    private function lowerReferenceBase(string $cents, int $assessmentId): void
    {
        $amount = bcdiv($cents, '100', 2);
        $this->entry('O-98', $this->year . '-06-01', [['518', 'debit', $amount, [$this->catalog['activity']['values']['economic'],
            $this->kinds['rental'], $this->catalog['tax_regime']['values']['subject']]], ['221', 'credit', $amount]]);
        $lowered = $this->referenceAssessment();
        $lowered['decisions'][$this->lines['O-98']] = ['title' => 'cost', 'evidence' => 'Syntetický doklad etalonu TJ Příklad',
            'legal_basis' => 'zdp_24_25', 'deductible_cents' => (int) $cents];
        $second = $this->confirmPaged($this->period, $lowered, 'tj-lowered-' . $this->supplier, $assessmentId, true);
        self::assertSame(10000000 - (int) $cents, $second['receipt']['summary']['assessed_result_cents']);
    }

    /**
     * Ostatní uložené vstupy, které zneplatní pozdější změna jinde: koncept se musí dál načíst a hodnota zůstat uložená.
     *
     * @return iterable<string,array{string}>
     */
    public static function staleInputCases(): iterable
    {
        foreach (['ineligible', 'donations', 'loss', 'adjustment', 'documented_line', 'manual'] as $case) yield $case => [$case];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('staleInputCases')]
    public function testDraftWithInputInvalidatedElsewhereStaysReadable(string $case): void
    {
        [$expected, $stored] = $this->invalidateSavedInput($case);
        [$status, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertSame(200, $status, $case . ' (' . $expected . '): ' . json_encode($read, JSON_UNESCAPED_UNICODE));
        self::assertEquals($stored, $read['return']['inputs']);
        $kind = ['ineligible' => 'reduction', 'donations' => 'donations', 'loss' => 'loss_carryforward', 'adjustment' => 'adjustment',
            'documented_line' => 'documented_line', 'manual' => 'manual_items'][$case];
        $this->assertPreliminary($read, $kind);
        $this->assertStrictPathsRefuse($read, $expected);

        // Změna jiného pole projde a neplatná hodnota zůstane; odstraní ji až výslovná akce.
        $read = $this->putInputs($read, ['notes' => 'Syntetická poznámka']);
        self::assertSame('Syntetická poznámka', $read['return']['inputs']['notes']);
        self::assertEquals(['notes' => 'Syntetická poznámka'] + $stored, $read['return']['inputs']);
        $this->assertPreliminary($read, $kind);
        $read = $this->putInputs($read, $read['invalid_inputs'][0]['removal']);
        self::assertSame([false, []], [$read['preliminary'], $read['invalid_inputs']]);
        self::assertNotContains('invalid_inputs', array_column($read['prefinalize_check']['checks'], 'key'));
        self::assertSame('Syntetická poznámka', $read['return']['inputs']['notes']);
    }

    /** Limit snížení se neměří ze základu po odečtu ztráty, která už neplatí: snížení zůstane platné a použité. */
    public function testVanishedLossDoesNotInvalidateReductionWithinLimit(): void
    {
        [, , $assessment] = $this->invalidateSavedInput('loss', reduction: 50000);
        $this->lowerReferenceBase('2000000', $assessment);
        [$status, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertSame(200, $status, json_encode($read, JSON_UNESCAPED_UNICODE));
        $this->assertPreliminary($read, 'loss_carryforward');
        self::assertSame(50000, $read['computed']['nonprofit']['saving']['reduction_kc']);
        self::assertSame(6300, (int) $read['computed']['tax']);
    }

    /** K uloženému neplatnému snížení nejde přidat další neplatný vstup; uložený řádek zůstane beze změny. */
    public function testNewInvalidInputIsRefusedNextToStoredOne(): void
    {
        [, $stored] = $this->invalidateSavedInput('ineligible');
        [, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        $refused = $this->putInputs($read, ['nonprofit' => ['adjustments' => [['amount_cents' => 900000000] + $this->addback()]]], 422);
        self::assertSame('nonprofit_dppo_adjustment_invalid', $refused['error']['code']);
        [, $after] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertEquals([$stored, $read['return']['row_version']], [$after['return']['inputs'], $after['return']['row_version']]);
    }

    /** Tolerantní výpočet jde zavolat i přímo nad zdrojem podkladů a kalkulátorem, bez TaxReturnService. */
    public function testTolerantComputationWorksDirectlyOverProviderAndCalculator(): void
    {
        [, $stored] = $this->invalidateSavedInput('ineligible');
        [, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        $provider = $this->container->get(\MyInvoice\Service\Tax\Return\DppoReturnDataProvider::class);
        $calculator = $this->container->get(\MyInvoice\Service\Tax\Return\DppoReturnCalculator::class);
        $constants = $this->container->get(\MyInvoice\Repository\TaxConstantsRepository::class)->forExactYear($this->year);
        $gathers = 0;
        [$result, $invalid] = \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoInputProblems::run($stored, function ($problems) use ($provider, $calculator, $constants, &$gathers): array {
            $data = $problems->gathered(function () use ($provider, $problems, &$gathers): array {
                $gathers++;
                return $provider->gather($this->supplier, $this->year, $problems->inputs(), $problems);
            });
            return $calculator->compute($data, $problems->inputs(), $constants);
        });
        self::assertSame([['reduction'], 1], [array_column($invalid, 'kind'), $gathers]);
        self::assertSame((int) $read['computed']['tax'], (int) $result['tax']);
    }

    /** Další průchody nad jednou načtenými podklady dají přesně totéž, jako by se podklady načetly s těmito volbami znovu. */
    public function testRepeatedPassesEqualFreshStrictComputation(): void
    {
        [, $stored, $assessment] = $this->invalidateSavedInput('loss', reduction: 50000);
        $this->lowerReferenceBase('2000000', $assessment);
        $provider = $this->container->get(\MyInvoice\Service\Tax\Return\DppoReturnDataProvider::class);
        $calculator = $this->container->get(\MyInvoice\Service\Tax\Return\DppoReturnCalculator::class);
        $constants = $this->container->get(\MyInvoice\Repository\TaxConstantsRepository::class)->forExactYear($this->year);
        // Podklady nesou čas sestavení na minuty: porovnávají se jen načtení ze stejné minuty.
        do {
            $minute = intdiv(time(), 60);
            $gathers = $passes = 0;
            [[$data, $result], $invalid] = \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoInputProblems::run($stored, function ($problems) use ($provider, $calculator, $constants, &$gathers, &$passes): array {
                $passes++;
                $data = $problems->gathered(function () use ($provider, $problems, &$gathers): array {
                    $gathers++;
                    return $provider->gather($this->supplier, $this->year, $problems->inputs(), $problems);
                });
                $inputs = $problems->inputs();
                $result = $calculator->compute($data, $inputs, $constants);
                if ($inputs['loss_carryforward'] > 0) throw new \MyInvoice\Service\Tax\Return\TaxReturnException('loss_allocation_insufficient', 'Syntetická chyba evidence', 409);
                return [$data, $result];
            });
            $fresh = ['loss_carryforward' => 0] + $stored;
            $freshData = $provider->gather($this->supplier, $this->year, $fresh);
            $other = ['nonprofit' => ['reduction_kc' => 0] + $fresh['nonprofit']] + $fresh;
            $otherData = $provider->gather($this->supplier, $this->year, $other);
        } while ($minute !== intdiv(time(), 60));
        self::assertSame([['loss_carryforward'], 1, 3], [array_column($invalid, 'kind'), $gathers, $passes]);
        self::assertSame(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::hash($freshData), \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::hash($data));
        self::assertEquals($calculator->compute($freshData, $fresh, $constants), $result);
        self::assertEquals($otherData, \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoComputation::withElections($freshData, $other['nonprofit']));
    }

    /** Ručně zaevidovaná ztráta nemá doklad období: koncept zůstane čitelný a po jejím smazání se srovná. */
    public function testManuallyRecordedLossKeepsDraftReadable(): void
    {
        [, $stored] = $this->invalidateSavedInput('loss');
        $service = $this->container->get(TaxReturnService::class);
        $service->registerOpeningLoss($this->supplier, $this->year, 'po', $this->year - 1, ['amount' => 50000]);
        [$status, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertSame(200, $status, json_encode($read, JSON_UNESCAPED_UNICODE));
        self::assertEquals($stored, $read['return']['inputs']);
        $this->assertPreliminary($read, 'loss_register');
        self::assertNull($read['invalid_inputs'][0]['removal']);
        $this->assertStrictPathsRefuse($read, 'loss_appendix_period_proof_required');
        // Úprava doklad období nedoplní, pomůže jen smazání.
        $service->registerOpeningLoss($this->supplier, $this->year, 'po', $this->year - 1, ['amount' => 60000]);
        [, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        $this->assertPreliminary($read, 'loss_register');
        $service->deleteOpeningLoss($this->supplier, $this->year, 'po', $this->year - 1);
        // Bez ztráty v evidenci je neplatný už samotný odečet a jde odstranit.
        [, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        $this->assertPreliminary($read, 'loss_carryforward');
        self::assertFalse($this->putInputs($read, $read['invalid_inputs'][0]['removal'])['preliminary']);
    }

    /** Vadná starší ztráta v evidenci nezpochybní odečet krytý loňským přiznáním: daň se nezvýší a odečet se nenabídne ke smazání. */
    public function testUnprovenOlderLossDoesNotInvalidateCoveredDeduction(): void
    {
        $this->invalidateSavedInput('loss', removeLoss: false);
        [, $valid] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertSame([false, 50000.0], [$valid['preliminary'], (float) $valid['computed']['summary']['loss_applied']]);
        $service = $this->container->get(TaxReturnService::class);
        $service->registerOpeningLoss($this->supplier, $this->year, 'po', $this->year - 2, ['amount' => 30000]);
        [$status, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertSame(200, $status, json_encode($read, JSON_UNESCAPED_UNICODE));
        $this->assertPreliminary($read, 'loss_register');
        self::assertNull($read['invalid_inputs'][0]['removal']);
        self::assertEquals($valid['computed'], $read['computed']);
        self::assertEquals($valid['return']['inputs'], $read['return']['inputs']);
        self::assertStringContainsString('Uložené údaje se ve výpočtu použily', $read['warnings'][0]);
        $this->assertStrictPathsRefuse($read, 'loss_appendix_period_proof_required');
        // Odečet nad evidenci je neplatný i vedle vadné evidence.
        self::assertSame('loss_allocation_insufficient', $this->putInputs($read, ['loss_carryforward' => 90000], 409)['error']['code']);
        $service->deleteOpeningLoss($this->supplier, $this->year, 'po', $this->year - 2);
        [, $fixed] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertFalse($fixed['preliminary']);
        self::assertEquals($valid['computed'], $fixed['computed']);
    }

    /** Období, které nemůže být zdaňovacím, přílohu ztrát sestavit nedovolí: koncept se načte, ale nový ani nekrytý odečet neprojde. */
    public function testImpossiblePeriodKeepsDraftReadableWithoutAcceptingNewDeduction(): void
    {
        $this->pdo->prepare('UPDATE accounting_periods SET ends_on=? WHERE id=?')->execute([($this->year + 1) . '-01-15', $this->period]);
        $this->invalidateSavedInput('manual');
        $this->recordProvenLoss();
        $this->storeInputs(['notes' => '']);
        [$status, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertSame(200, $status, json_encode($read, JSON_UNESCAPED_UNICODE));
        $this->assertPreliminary($read, 'loss_period');
        $this->assertStrictPathsRefuse($read, 'loss_allocation_period_unsupported');
        $read = $this->putInputs($read, ['notes' => 'Syntetická poznámka']);
        self::assertSame('loss_allocation_insufficient', $this->putInputs($read, ['loss_carryforward' => 900000], 409)['error']['code']);
        self::assertSame('loss_allocation_period_unsupported', $this->putInputs($read, ['loss_carryforward' => 50000], 422)['error']['code']);

        // Dříve uložený krytý odečet se počítá dál a jde snížit; nekrytý je neplatný.
        $this->storeInputs(['loss_carryforward' => 50000]);
        [, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        $this->assertPreliminary($read, 'loss_period');
        self::assertSame(50000.0, (float) $read['computed']['summary']['loss_applied']);
        $read = $this->putInputs($read, ['loss_carryforward' => 20000]);
        $this->pdo->prepare('DELETE FROM tax_losses WHERE supplier_id=?')->execute([$this->supplier]);
        [, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        $this->assertPreliminary($read, 'loss_carryforward');
        self::assertSame(0.0, (float) $read['computed']['summary']['loss_applied']);
    }

    /**
     * Hospodářský rok 4/2025 až 3/2026: přílohu ztrát jde sestavit i mimo kalendářní rok, přiznání uzamknout a vydat XML.
     * Základ 100 000 Kč − ztráta 50 000 Kč = 50 000 Kč × 21 % = 10 500 Kč.
     */
    public function testBusinessYearFinalizesWithLossAppendix(): void
    {
        $this->firstDay = $this->year . '-04-01';
        $this->pdo->prepare('UPDATE accounting_periods SET starts_on=?, ends_on=? WHERE id=?')
            ->execute([$this->firstDay, ($this->year + 1) . '-03-31', $this->period]);
        $this->invalidateSavedInput('manual');
        $this->storeInputs(['notes' => '']);
        $origin = $this->year - 1;
        $dates = ['starts_on' => $origin . '-04-01', 'ends_on' => $this->year . '-03-31'];
        $source = $this->recordProvenLoss($dates);
        $this->pdo->prepare("UPDATE income_tax_returns SET status='final', computed=? WHERE id=?")
            ->execute([json_encode(['podklady' => ['period' => $dates]], JSON_THROW_ON_ERROR), $source]);

        [, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        $read = $this->putInputs($read, ['loss_carryforward' => 50000]);
        self::assertEquals(10500, $read['computed']['tax']);
        (new NonprofitDppoAcceptanceService($this->db))->change($this->supplier, NonprofitDppoAcceptanceService::ACCEPT, true,
            'Syntetický protokol', 'Syntetická akceptace výpočtu', 'tj-accept-business-year', null, $this->actor);
        $service = $this->container->get(TaxReturnService::class);
        $draft = $service->getReturn($this->supplier, $this->year, 'po', $this->actor);
        $final = $service->finalize($this->supplier, $this->year, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        self::assertSame('final', $final['return']['status']);
        self::assertEquals(10500, $final['computed']['tax']);
        self::assertSame(0.0, $this->container->get(\MyInvoice\Service\Tax\Return\TaxLossService::class)->card($this->supplier, $this->year + 1, 'po')['available_total']);

        $xml = $service->buildXml($this->supplier, $this->year, 'po')['xml'];
        self::assertStringContainsString('uv_vyhl="504"', $xml);
        self::assertSame('passed', (new \MyInvoice\Service\Validation\XmlSchemaValidator())->validate($xml, 'dppdp9')['status']);
        self::assertStringContainsString('01.04.' . $origin, $xml);
        self::assertStringContainsString('31.03.' . $this->year, $xml);
    }

    /** Odečet nejde zvýšit na úkor ztráty, kterou příloha nepřijme. */
    public function testDeductionCannotGrowOnUnprovenLoss(): void
    {
        $this->invalidateSavedInput('manual');
        $this->storeInputs(['notes' => '']);
        $this->container->get(TaxReturnService::class)->registerOpeningLoss($this->supplier, $this->year, 'po', $this->year - 1, ['amount' => 50000]);
        [, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        $this->assertPreliminary($read, 'loss_register');
        self::assertSame('loss_appendix_period_proof_required', $this->putInputs($read, ['loss_carryforward' => 50000], 422)['error']['code']);
        $this->putInputs($read, ['notes' => 'Syntetická poznámka']);
    }

    /** Zápis, který už neexistuje, kontrola odliší řádkem přiznání a doložením. */
    public function testVanishedSourceIsNamedByReturnLineAndEvidence(): void
    {
        $this->invalidateSavedInput('manual');
        $this->storeInputs(['nonprofit' => ['documented_lines' => [
            'line:900000000000000001' => ['line' => 110, 'evidence' => 'Syntetické doložení A'],
            'line:900000000000000002' => ['line' => 111, 'evidence' => 'Syntetické doložení B'],
        ]]]);
        [$status, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertSame(200, $status, json_encode($read, JSON_UNESCAPED_UNICODE));
        self::assertSame([null, null], array_column($read['invalid_inputs'], 'source'));
        $issues = array_column($read['prefinalize_check']['checks'], null, 'key')['invalid_inputs']['value']['issues'];
        self::assertStringStartsWith('Řádek přiznání: 110 · Syntetické doložení A: ', $issues[0]);
        self::assertStringStartsWith('Řádek přiznání: 111 · Syntetické doložení B: ', $issues[1]);
    }

    /** Uložená odpisová úprava bez daňového odpisu se pojmenuje majetkem a jde odstranit. */
    public function testInvalidDepreciationAdjustmentIsNamedByAsset(): void
    {
        [, $stored] = $this->invalidateSavedInput('manual');
        $this->pdo->prepare("INSERT INTO assets(supplier_id,name,inventory_number,acquisition_date,input_price) VALUES(?,'Syntetický stroj','SYN-1',?,100000)")
            ->execute([$this->supplier, $this->year . '-01-15']);
        $election = ['kind' => 'depreciation', 'asset_id' => (int) $this->pdo->lastInsertId(), 'tax_entry_id' => 1, 'book_source_ids' => [$this->lines['O-12']],
            'tax_deductible_cents' => 100000, 'legal_basis' => '§ 26 ZDP', 'evidence' => 'Syntetický daňový odpis'];
        unset($stored['manual_increase_items']);
        $stored['nonprofit']['adjustments'] = [$election];
        $this->storeInputs($stored);
        [$status, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertSame(200, $status, json_encode($read, JSON_UNESCAPED_UNICODE));
        $this->assertPreliminary($read, 'adjustment');
        self::assertSame('SYN-1 Syntetický stroj', $read['invalid_inputs'][0]['source']['asset']);
        self::assertStringStartsWith('SYN-1 Syntetický stroj: ', array_column($read['prefinalize_check']['checks'], null, 'key')['invalid_inputs']['value']['issues'][0]);
        $this->assertStrictPathsRefuse($read, 'nonprofit_dppo_depreciation_invalid');
        self::assertFalse($this->putInputs($read, $read['invalid_inputs'][0]['removal'])['preliminary']);
    }

    /** Neplatné snížení nesmí skrýt smazané doložení: po opravě profilu by přiznání nešlo načíst. */
    public function testEvidenceOfInvalidReductionCannotBeEmptied(): void
    {
        $this->invalidateSavedInput('ineligible');
        [, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        $refused = $this->putInputs($read, ['nonprofit' => ['reduction_evidence' => '']], 422);
        self::assertSame('nonprofit_dppo_reduction_ineligible', $refused['error']['code']);
        [, $after] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertEquals($read['return'], $after['return']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([['adjustment', 'reduction']])]
    #[\PHPUnit\Framework\Attributes\TestWith([['reduction', 'adjustment']])]
    public function testTwoInvalidInputsCanBeFixedOneByOne(array $order): void
    {
        $this->invalidateSavedInput('ineligible', true);
        [$status, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertSame(200, $status, json_encode($read, JSON_UNESCAPED_UNICODE));
        self::assertEqualsCanonicalizing(['reduction', 'adjustment'], array_column($read['invalid_inputs'], 'kind'));
        // Zápis úpravy se pojmenuje dokladem a účtem, ne interním klíčem řádku.
        $source = array_column($read['invalid_inputs'], null, 'kind')['adjustment']['source'];
        self::assertSame('Syntetická operace O-12', $source['document']);
        self::assertNotEmpty($source['account']);
        foreach ($order as $kind) {
            $problem = array_column($read['invalid_inputs'], null, 'kind')[$kind];
            $read = $this->putInputs($read, $problem['removal']);
            self::assertNotContains($kind, array_column($read['invalid_inputs'], 'kind'));
        }
        self::assertFalse($read['preliminary']);
    }

    /** @param array<string,mixed> $read */
    private function assertPreliminary(array $read, string $kind): void
    {
        self::assertTrue($read['preliminary']);
        self::assertSame([$kind], array_column($read['invalid_inputs'], 'kind'));
        self::assertStringStartsWith('Předběžný výpočet', $read['warnings'][0]);
        $check = array_column($read['prefinalize_check']['checks'], null, 'key')['invalid_inputs'];
        self::assertSame(['blocker', false], [$check['severity'], $check['ok']]);
        self::assertStringContainsString($read['invalid_inputs'][0]['message'], $check['value']['issues'][0]);
        $source = $read['invalid_inputs'][0]['source'] ?? null;
        if (($source['document'] ?? null) !== null) {
            self::assertStringContainsString($source['document'] . ' · ' . (new \DateTimeImmutable($source['date']))->format('j. n. Y') . ' · ' . $source['account'] . ': ', $check['value']['issues'][0]);
        }
        self::assertFalse($read['prefinalize_check']['can_finalize']);
        [$status, $alone] = $this->http('GET', '/po/' . $this->year . '/prefinalize-check', prefix: '/api/tax-return');
        self::assertSame([200, false], [$status, $alone['can_finalize'] ?? null], json_encode($alone, JSON_UNESCAPED_UNICODE));
    }

    /** Finalizace, XML, sestava ani předpisy záloh předběžný výpočet nepřevezmou. @param array<string,mixed> $read */
    private function assertStrictPathsRefuse(array $read, string $code): void
    {
        $before = $this->frozenRecords();
        // Akceptovaný výpočet: finalizaci smí zastavit jen neplatný vstup.
        (new NonprofitDppoAcceptanceService($this->db))->change($this->supplier, NonprofitDppoAcceptanceService::ACCEPT, true,
            'Syntetický protokol porovnání s etalonem TJ Příklad', 'Syntetická akceptace výpočtu', 'tj-strict-accept', null, $this->actor);
        $path = '/po/' . $this->year;
        foreach ([['POST', '/finalize', ['row_version' => $read['return']['row_version'], 'nonprofit_filing_proof_hash' => $read['nonprofit_filing_proof_hash'] ?? '']],
            ['GET', '/xml/preview', []], ['GET', '/pdf', []], ['POST', '/advances/generate', []]] as [$method, $action, $body]) {
            [$status, $refused] = $this->http($method, $path . $action, $body, '/api/tax-return');
            self::assertGreaterThanOrEqual(400, $status, $action);
            self::assertLessThan(500, $status, $action);
            self::assertSame($code, $refused['error']['code'] ?? null, $action . ': ' . json_encode($refused, JSON_UNESCAPED_UNICODE));
        }
        // Uzávěrka předběžnou daň nenabídne k zaúčtování a z konceptu nevznikne archiv, podání ani daňová úspora.
        $closing = $this->container->get(\MyInvoice\Service\Accounting\Closing\ClosingService::class)->incomeTaxPreview($this->supplier, $this->period);
        if (!str_starts_with($code, 'loss_')) {
            self::assertSame([null, $code], [$closing['suggested_amount'], $closing['suggested_unavailable']['code'] ?? null]);
        } elseif ($code === 'loss_allocation_insufficient') {
            // Nekrytý odečet uzávěrka jako dosud nabídne s výhradou.
            self::assertNotNull($closing['suggested_inputs']['problem'] ?? null);
        } else {
            // Přílohu ztrát uzávěrka nesestavuje: daň s platným odečtem nabídne jako dosud, i když přiznání dokončit nejde.
            self::assertNotNull($closing['suggested_amount'], $code);
        }
        self::assertSame($before, $this->frozenRecords());
    }

    /** Vstupy uložené dřív, než je zneplatnila změna jinde. @param array<string,mixed> $inputs */
    private function storeInputs(array $inputs): void
    {
        $this->pdo->prepare("UPDATE income_tax_returns SET inputs=? WHERE supplier_id=? AND year=? AND taxpayer_type='po'")
            ->execute([json_encode($inputs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $this->supplier, $this->year]);
    }

    /** Ztráta 50 000 Kč stanovená loňským finálním přiznáním; ručně evidovanou ztrátu příloha 504 nepřijímá. */
    private function recordProvenLoss(?array $dates = null): int
    {
        $origin = $this->year - 1;
        $source = (int) (new \MyInvoice\Repository\TaxReturnRepository($this->db))->create($this->supplier, $origin, 'po', [], $this->actor)['id'];
        $dates ??= ['starts_on' => $origin . '-01-01', 'ends_on' => $origin . '-12-31'];
        $proof = \MyInvoice\Service\Tax\Return\TaxLossPeriodProof::native($this->supplier, 'po', $origin, $dates, 50000.0, $source);
        $this->pdo->prepare('INSERT INTO tax_losses(supplier_id,taxpayer_type,origin_year,origin_starts_on,origin_ends_on,period_proof_kind,period_proof_hash,amount,source_return_id)
            VALUES(?,?,?,?,?,?,?,?,?)')->execute([$this->supplier, 'po', $origin, $dates['starts_on'], $dates['ends_on'], $proof['kind'], $proof['proof_hash'], 50000, $source]);

        return $source;
    }

    /** @return array<string,int> */
    private function frozenRecords(): array
    {
        $counts = [];
        foreach (['income_tax_return_snapshots', 'tax_submissions', 'nonprofit_tax_saving_sources'] as $table) {
            $rows = $this->pdo->prepare("SELECT COUNT(*) FROM $table WHERE supplier_id=?");
            $rows->execute([$this->supplier]);
            $counts[$table] = (int) $rows->fetchColumn();
        }
        return $counts;
    }

    /** @param array<string,mixed> $read @param array<string,mixed> $inputs @return array<string,mixed> */
    private function putInputs(array $read, array $inputs, int $expected = 200): array
    {
        [$status, $body] = $this->http('PUT', '/po/' . $this->year . '/inputs',
            ['inputs' => json_decode(json_encode($inputs, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR), 'row_version' => $read['return']['row_version']], '/api/tax-return');
        self::assertSame($expected, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        return $body;
    }

    /** @return array<string,mixed> */
    private function addback(): array
    {
        return ['kind' => 'expense_addback', 'source_id' => $this->lines['O-12'], 'amount_cents' => 100000,
            'legal_basis' => '§ 25 odst. 1 ZDP', 'evidence' => 'Syntetický doklad etalonu TJ Příklad'];
    }

    /**
     * Uloží platný vstup přes HTTP a změnou jinde ho zneplatní. Vrací kód chyby přísného výpočtu a uložené vstupy;
     * s `$withAddback` uloží navíc přičtení nákladu, které zneplatní totéž nové posouzení, a `$reduction`
     * platné snížení základu. Třetí hodnota je potvrzené posouzení, na které jde navázat.
     *
     * @return array{0:string,1:array<string,mixed>,2?:int}
     */
    private function invalidateSavedInput(string $case, bool $withAddback = false, int $reduction = 0, bool $removeLoss = true): array
    {
        $kind = $case === 'donations' ? 'non_vpp' : 'narrow_vpp';
        $this->postReferenceYear();
        $legal = new NonprofitLegalProfileService($this->db);
        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-stale-legal', 0, $kind), $this->actor);
        $assessment = $case === 'donations' ? $this->giftAssessment('non_vpp', false) : $this->referenceAssessment();
        $first = (int) $this->confirmPaged($this->period, $assessment, 'tj-stale-a-' . $this->supplier)['assessment_id'];
        $this->saveStatementNotes($this->year, $this->period);
        if ($case === 'loss') {
            $this->recordProvenLoss();
        }
        $evidence = 'Syntetický doklad etalonu TJ Příklad';
        $inputs = match ($case) {
            'ineligible' => ['nonprofit' => ['reduction_kc' => 100000, 'reduction_evidence' => $evidence]],
            'donations' => ['donations' => 5000],
            'loss' => ['loss_carryforward' => 50000],
            'manual' => ['notes' => ''],
            'adjustment' => ['nonprofit' => ['adjustments' => [$this->addback()]]],
            'documented_line' => ['nonprofit' => ['documented_lines' => [$this->lines['O-04'] => ['line' => 110, 'evidence' => $evidence]]]],
        };
        if ($withAddback) $inputs['nonprofit']['adjustments'] = [$this->addback()];
        if ($reduction > 0) $inputs['nonprofit'] = ['reduction_kc' => $reduction, 'reduction_evidence' => $evidence];
        [$status, $read] = $this->http('GET', '/po/' . $this->year, prefix: '/api/tax-return');
        self::assertSame(200, $status, json_encode($read, JSON_UNESCAPED_UNICODE));
        [$status, $saved] = $this->http('PUT', '/po/' . $this->year . '/inputs',
            ['inputs' => $inputs, 'row_version' => $read['return']['row_version']], '/api/tax-return');
        self::assertSame(200, $status, $case . ': ' . json_encode($saved, JSON_UNESCAPED_UNICODE));

        if ($case === 'loss') {
            // Loňské přiznání po opravě ztrátu nestanovilo, evidence ji už nemá.
            if ($removeLoss) $this->pdo->prepare('DELETE FROM tax_losses WHERE supplier_id=?')->execute([$this->supplier]);
            return ['loss_allocation_insufficient', $saved['return']['inputs'], $first];
        }
        if ($case === 'manual') {
            // Úpravy zadané ještě v přiznání podle vyhlášky 500, než firma rok převedla na 504.
            $stored = ['manual_increase_items' => [['text' => 'Syntetická úprava', 'amount' => 1000]]] + $saved['return']['inputs'];
            $this->pdo->prepare("UPDATE income_tax_returns SET inputs=? WHERE supplier_id=? AND year=? AND taxpayer_type='po'")
                ->execute([json_encode($stored, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $this->supplier, $this->year]);
            return ['nonprofit_dppo_manual_items_unsupported', $stored];
        }
        if ($case === 'ineligible') {
            $request = $this->legalRequest('tj-stale-legal-2', 1);
            $request['profile']['entity_type'] = 'business_interest_body';
            $legal->confirm($this->supplier, $this->period, $request, $this->actor);
        } elseif ($case === 'donations') {
            $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-stale-legal-2', 1), $this->actor);
            $assessment = $this->giftAssessment('narrow_vpp', false);
        } elseif ($case === 'adjustment') {
            $assessment['decisions'][$this->lines['O-12']]['deductible_cents'] = 50000;
        } else {
            $assessment['decisions'][$this->lines['O-04']] = $assessment['decisions'][$this->lines['O-01']];
        }
        if ($withAddback) $assessment['decisions'][$this->lines['O-12']]['deductible_cents'] = 50000;
        $this->confirmPaged($this->period, $assessment, 'tj-stale-b-' . $this->supplier, $first, true);
        return [['ineligible' => 'nonprofit_dppo_reduction_ineligible', 'donations' => 'nonprofit_dppo_donation_ineligible',
            'adjustment' => 'nonprofit_dppo_adjustment_invalid', 'documented_line' => 'nonprofit_dppo_bridge_invalid'][$case], $saved['return']['inputs']];
    }

    public function testPagedAssessmentConfirmedOverHttpDrivesDppoToZeroTax(): void
    {
        $this->pagedReferenceYearFinal();

        // Změna účetních podkladů po potvrzení: DPPO odmítne zastaralé stránkované posouzení.
        $main = $this->catalog['activity']['values']['main'];
        $this->entry('O-99', '2025-06-01', [['602', 'credit', '1.00', [$main, $this->kinds['education'], $this->catalog['tax_regime']['values']['subject']]],
            ['221', 'debit', '1.00']]);
        try {
            $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoDataProvider::class)->gather($this->supplier, 2025);
            self::fail('Stale paged J6 assessment was accepted by DPPO.');
        } catch (TaxReturnException $e) {
            self::assertSame('nonprofit_dppo_j6_receipt_invalid', $e->errorCode);
        }
    }

    public function testPagedConfirmationKeepsConfirmedGiftElection(): void
    {
        // #399: stránkované potvrzení musí držet potvrzenou volbu osvobození daru stejně
        // jako původní cesta (nonprofit_tax_gift_election_locked).
        $this->postReferenceYear();
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-gift'), $this->actor);
        $first = $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-gift-1-' . $this->supplier);

        $changed = $this->referenceAssessment();
        $changed['decisions'][$this->lines['O-05']] = ['title' => 'gift', 'evidence' => 'Syntetický doklad etalonu TJ Příklad',
            'legal_basis' => 'zdp_18a', 'deductible_cents' => 0, 'facts' => ['claim_exemption' => false,
                'income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => 'Syntetické zařazení daru do nepodnikatelské činnosti']];
        [$status, $body] = $this->confirmPagedRaw($this->period, $changed, 'tj-gift-2-' . $this->supplier, (int) $first['assessment_id']);
        self::assertSame(409, $status, json_encode($body));
        self::assertSame('nonprofit_tax_gift_election_locked', $body['error']['code'] ?? null, json_encode($body));

        // Stejná volba jako v potvrzené revizi projde.
        [$status, $body] = $this->confirmPagedRaw($this->period, $this->referenceAssessment(), 'tj-gift-3-' . $this->supplier, (int) $first['assessment_id']);
        self::assertSame(200, $status, json_encode($body));
    }

    public function testPagedGiftElectionBindsOnlyPublicBenefitStatus(): void
    {
        // § 19b odst. 3 ZDP: nezměnitelné je rozhodnutí veřejně prospěšného poplatníka. Po opravě
        // postavení na non_vpp jde stránkované posouzení potvrdit s neosvobozeným darem a při návratu
        // k VPP platí původní rozhodnutí VPP.
        $this->postReferenceYear();
        $legal = new NonprofitLegalProfileService($this->db);
        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-status-vpp'), $this->actor);
        $vpp = $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-status-1-' . $this->supplier);

        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-status-non-vpp', 1, 'non_vpp'), $this->actor);
        $nonVpp = $this->confirmPaged($this->period, $this->giftAssessment('non_vpp', false), 'tj-status-2-' . $this->supplier, (int) $vpp['assessment_id'], true);

        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-status-vpp-again', 2), $this->actor);
        [$status, $body] = $this->confirmPagedRaw($this->period, $this->giftAssessment('narrow_vpp', false), 'tj-status-3-' . $this->supplier, (int) $nonVpp['assessment_id'], true);
        self::assertSame(409, $status, json_encode($body));
        self::assertSame('nonprofit_tax_gift_election_locked', $body['error']['code'] ?? null, json_encode($body));
        $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-status-4-' . $this->supplier, (int) $nonVpp['assessment_id'], true);
    }

    public function testPagedNonPublicBenefitStatusMustMatchTheCurrentLegalProfile(): void
    {
        // Postavení potvrzovaného stránkovaného posouzení dokládá jen platný právní profil;
        // dřívější, už opravená revize profilu non_vpp volbu VPP neuvolní.
        $this->postReferenceYear();
        $legal = new NonprofitLegalProfileService($this->db);
        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-stale-vpp'), $this->actor);
        $vpp = $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-stale-1-' . $this->supplier);
        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-stale-non-vpp', 1, 'non_vpp'), $this->actor);
        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-stale-vpp-again', 2), $this->actor);
        // Postavení non_vpp proti platnému profilu VPP koncept nepřevezme (#451), k zámku daru se nedostane.
        [$status, $body] = $this->confirmPagedRaw($this->period, $this->giftAssessment('non_vpp', false), 'tj-stale-2-' . $this->supplier, (int) $vpp['assessment_id'], true);
        self::assertSame([422, 'nonprofit_tax_legal_profile_mismatch'], [$status, $body['error']['code'] ?? null], json_encode($body));
    }

    public function testStoredPagedNonPublicBenefitRevisionKeepsItsElectionWithoutPinnedProfile(): void
    {
        // Uložená stránkovaná revize nenese profil, pod kterým vznikla: i doložená revize non_vpp
        // nese volbu konzervativně jako VPP, takže pozdější VPP dar osvobodit nemůže.
        $this->postReferenceYear();
        $legal = new NonprofitLegalProfileService($this->db);
        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-free-non-vpp', 0, 'non_vpp'), $this->actor);
        $nonVpp = $this->confirmPaged($this->period, $this->giftAssessment('non_vpp', false), 'tj-free-1-' . $this->supplier);

        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-free-vpp', 1), $this->actor);
        [$status, $body] = $this->confirmPagedRaw($this->period, $this->referenceAssessment(), 'tj-free-2-' . $this->supplier, (int) $nonVpp['assessment_id'], true);
        self::assertSame(409, $status, json_encode($body));
        self::assertSame('nonprofit_tax_gift_election_locked', $body['error']['code'] ?? null, json_encode($body));
        // Stejná volba projde.
        $this->confirmPaged($this->period, $this->giftAssessment('narrow_vpp', false), 'tj-free-3-' . $this->supplier, (int) $nonVpp['assessment_id'], true);
    }

    public function testPagedRevisionConfirmedAgainstPublicBenefitProfileKeepsElection(): void
    {
        // Revize non_vpp potvrzená při platném profilu VPP nic nedokládá, i když období dřív mělo
        // profil non_vpp; pozdější VPP proto její volbu změnit nesmí. Dnes zamyká už konzervativní
        // volba uložené stránkované revize; test je pojistkou pro doložení připnutým profilem.
        $this->postReferenceYear();
        $legal = new NonprofitLegalProfileService($this->db);
        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-old-non-vpp', 0, 'non_vpp'), $this->actor);
        $legal->confirm($this->supplier, $this->period, $this->legalRequest('tj-old-vpp', 1), $this->actor);
        // Revizi non_vpp proti platnému profilu VPP koncept od #451 vůbec nepřevezme (rozpor postavení s profilem),
        // takže nedoložená volba non_vpp nemůže vzniknout.
        [$status, $body] = $this->confirmPagedRaw($this->period, $this->giftAssessment('non_vpp', false), 'tj-old-1-' . $this->supplier, null, true);
        self::assertSame([422, 'nonprofit_tax_legal_profile_mismatch'], [$status, $body['error']['code'] ?? null], json_encode($body));
    }

    /** Etalon s daným postavením a volbou daru O-05 (neosvobozený dar = samostatný zdanitelný příjem). */
    private function giftAssessment(string $profile, bool $claim): array
    {
        $assessment = $this->referenceAssessment();
        $assessment['profile']['kind'] = $profile;
        if (!$claim) {
            $assessment['decisions'][$this->lines['O-05']]['facts'] = ['claim_exemption' => false,
                'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetický zdanitelný dar'];
        }
        return $assessment;
    }

    public function testStockSlotsTakeRuleDefaultsAndDoNotFreezeDimensions(): void
    {
        // #398: zápis zásob (slot `closing`) dostane výchozí dimenze pravidel na 5xx a dimenze
        // období zmrazí až uzavření knih, ne skladový slot.
        $this->postReferenceYear();
        $this->pdo->prepare('UPDATE supplier SET dimensions_enabled = 1 WHERE id = ?')->execute([$this->supplier]);
        $regime = $this->catalog['tax_regime']['values'];
        $rules = $this->container->get(\MyInvoice\Service\Accounting\Dimension\DimensionRuleService::class);
        foreach (['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $this->kinds['sport'], 'tax_regime' => $regime['subject']] as $type => $value) {
            $rules->create($this->supplier, ['dimension_type_id' => $this->catalog[$type]['id'], 'account_mask' => '501',
                'default_value_id' => $value, 'enforcement' => 'warning']);
        }
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
            ->execute([$this->supplier, '112', 'Syntetický materiál na skladě', 'asset']);
        $stock = $this->container->get(\MyInvoice\Service\Accounting\PostingService::class)->postDocument($this->supplier, 'closing',
            \MyInvoice\Service\Accounting\Closing\ClosingSourceId::stockClosing($this->period),
            [['account_code' => '112', 'side' => 'debit', 'amount' => 5000.0], ['account_code' => '501', 'side' => 'credit', 'amount' => 5000.0]],
            ['entry_date' => '2025-12-31', 'posted' => true, 'user_id' => $this->actor, 'description' => 'Syntetický konečný stav zásob']);
        $dims = $this->pdo->prepare('SELECT COUNT(*) FROM journal_entry_line_dimensions d JOIN journal_entry_lines l ON l.id = d.line_id
            WHERE l.entry_id = ? AND l.account_id = ?');
        $dims->execute([$stock, $this->accounts['501']]);
        self::assertSame(3, (int) $dims->fetchColumn(), 'Řádek 501 zápisu zásob nemá výchozí dimenze pravidel.');

        $guard = new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db);
        $regular = $this->lineEntry($this->lines['O-09']);
        $frozen = fn (): bool => (bool) $guard->transaction(fn (): array => $guard->lockEntries($this->supplier, [$regular]))[$regular]['dimensions_frozen'];
        self::assertFalse($frozen(), 'Skladový slot zmrazil dimenze období.');

        // Uzávěrka převzatá z jiného programu nemá source_id, období ale uzavírá stejně.
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,source_id,description,posted_at)
            VALUES(?,?,'2025-12-31','closing',NULL,'Syntetické převzaté uzavření knih',NOW())")->execute([$this->supplier, $this->period]);
        self::assertTrue($frozen(), 'Uzavření knih dimenze období nezmrazilo.');
    }

    public function testIncomeTaxStepSuggestsTaxFromConfirmedAssessmentAfterStock(): void
    {
        // #400: krok Daň z příjmů u 504 navrhne daň z výpočtu nad potvrzeným posouzením,
        // bez posouzení řekne proč. #401: u 504 jde krok Zásoby před daní.
        $this->postReferenceYear();
        $closing = $this->container->get(\MyInvoice\Service\Accounting\Closing\ClosingService::class);
        $before = $closing->incomeTaxPreview($this->supplier, $this->period);
        self::assertNull($before['suggested_amount']);
        self::assertNotEmpty($before['suggested_unavailable']['code'] ?? null, json_encode($before));

        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-tax'), $this->actor);
        $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-tax-confirm-' . $this->supplier);
        $preview = $closing->incomeTaxPreview($this->supplier, $this->period);
        self::assertSame(21000.0, $preview['suggested_amount'], json_encode($preview));
        self::assertSame('computed_from_assessment', $preview['suggested_source']);
        self::assertNull($preview['suggested_unavailable']);

        $order = \MyInvoice\Service\Accounting\Closing\ClosingService::stepOrder('cz_504');
        self::assertLessThan(array_search('income_tax', $order, true), array_search('stock', $order, true));
        self::assertSame(['precheck', 'depreciation', 'fx_revaluation', 'estimates', 'deferrals', 'provisions', 'income_tax', 'deferred_tax', 'stock', 'close_books', 'open_next'],
            \MyInvoice\Service\Accounting\Closing\ClosingService::stepOrder('cz_500'), 'Mimo 504 jde volitelná odložená daň hned po splatné dani, zásoby zůstávají za daní.');

        $this->pdo->prepare("UPDATE supplier SET stock_enabled = 1 WHERE id = ?")->execute([$this->supplier]);
        $this->pdo->prepare("UPDATE accounting_periods SET status = 'closing' WHERE id = ?")->execute([$this->period]);
        $version = (int) $this->pdo->query('SELECT row_version FROM accounting_periods WHERE id = ' . $this->period)->fetchColumn();
        try {
            $closing->runIncomeTax($this->supplier, $this->period, 21000.0, $version, ['user_id' => $this->actor]);
            self::fail('Daň 504 šla zaúčtovat před krokem Zásoby.');
        } catch (\MyInvoice\Service\Accounting\Closing\ClosingException $e) {
            self::assertSame('stock_step_first', $e->errorCode);
        }
        // Ani ruční potvrzení kroku (cesta převodů z jiných systémů) pořadí neobejde.
        try {
            $closing->confirmStep($this->supplier, $this->period, 'income_tax', 'done', null, $version, ['user_id' => $this->actor]);
            self::fail('Krok daně 504 šel potvrdit před krokem Zásoby.');
        } catch (\MyInvoice\Service\Accounting\Closing\ClosingException $e) {
            self::assertSame('stock_step_first', $e->errorCode);
        }
    }

    public function testIncomeTaxSuggestionUsesSavedReductionOfTheWorkingReturn(): void
    {
        // Základ po § 34 je 500 000 Kč, zvolené snížení § 20 odst. 7 je 300 000 Kč: daň 42 000 Kč, ne 105 000 Kč.
        $this->postReferenceYear();
        $regime = $this->catalog['tax_regime']['values'];
        $this->entry('O-03b', $this->year . '-06-01', [['602', 'credit', '400000.00',
            [$this->catalog['activity']['values']['economic'], $this->kinds['rental'], $regime['subject']]], ['221', 'debit', '400000.00']]);
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-draft-tax'), $this->actor);
        $assessment = $this->referenceAssessment();
        $assessment['decisions'][$this->lines['O-03b']] = $assessment['decisions'][$this->lines['O-03']];
        $this->confirmPaged($this->period, $assessment, 'tj-draft-tax-' . $this->supplier);
        $closing = $this->container->get(\MyInvoice\Service\Accounting\Closing\ClosingService::class);
        $preview = $closing->incomeTaxPreview($this->supplier, $this->period);
        self::assertSame(105000.0, $preview['suggested_amount']);
        self::assertNull($preview['suggested_inputs']);

        $service = $this->container->get(TaxReturnService::class);
        $read = $service->getReturn($this->supplier, $this->year, 'po', $this->actor);
        $draft = $service->saveInputs($this->supplier, $this->year, 'po', ['nonprofit' => ['reduction_kc' => 300000,
            'reduction_evidence' => 'Syntetický plán použití úspory']], $read['return']['row_version'], $this->actor, partial: true);
        self::assertSame(42000, (int) $draft['computed']['tax']);
        $preview = $closing->incomeTaxPreview($this->supplier, $this->period);
        self::assertSame([42000.0, 'computed_from_assessment'], [$preview['suggested_amount'], $preview['suggested_source']]);
        self::assertSame('draft', $preview['suggested_inputs']['status'] ?? null);

        // Kontrola 591 porovnává se stejným návrhem a zaúčtování daně návrh nemění.
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?),(?,?,?,?)')
            ->execute([$this->supplier, '591', 'Syntetická daň', 'expense', $this->supplier, '341', 'Syntetický závazek daně', 'liability']);
        $this->pdo->prepare('UPDATE supplier SET stock_enabled = 0 WHERE id = ?')->execute([$this->supplier]);
        $this->pdo->prepare("UPDATE accounting_periods SET status = 'closing' WHERE id = ?")->execute([$this->period]);
        $version = (int) $this->pdo->query('SELECT row_version FROM accounting_periods WHERE id = ' . $this->period)->fetchColumn();
        $closing->runIncomeTax($this->supplier, $this->period, 42000.0, $version, ['user_id' => $this->actor], null, 'economic');
        $check = function () use ($closing): array {
            $period = (new AccountingPeriodRepository($this->db))->findById($this->supplier, $this->period);
            return array_column($closing->buildChecks($this->supplier, $period), null, 'key')['income_tax_591_mismatch'];
        };
        self::assertSame([true, 42000.0], [$check()['ok'], $check()['value']['computed']]);

        // Volba, která už do limitu nevejde (knihy nebo posouzení se změnily), uzávěrku neshodí: návrh chybí,
        // důvod ukazuje na přiznání a kontrola 591 varuje.
        $this->pdo->prepare("UPDATE income_tax_returns SET inputs = JSON_SET(inputs, '$.nonprofit.reduction_kc', 400000) WHERE supplier_id = ?")
            ->execute([$this->supplier]);
        $preview = $closing->incomeTaxPreview($this->supplier, $this->period);
        self::assertNull($preview['suggested_amount']);
        self::assertSame(['nonprofit_dppo_reduction_exceeded', 'return_inputs'],
            [$preview['suggested_unavailable']['code'], $preview['suggested_unavailable']['origin'] ?? null]);
        self::assertSame(['warning', false, 'return_inputs_invalid'], [$check()['severity'], $check()['ok'], $check()['value']['reason']]);
        $this->pdo->prepare("UPDATE income_tax_returns SET inputs = JSON_REMOVE(JSON_SET(inputs, '$.nonprofit.reduction_kc', 300000), '$.nonprofit.reduction_evidence')
            WHERE supplier_id = ?")->execute([$this->supplier]);
        self::assertSame('return_inputs', $closing->incomeTaxPreview($this->supplier, $this->period)['suggested_unavailable']['origin'] ?? null);
    }

    public function testReadinessReportsMissingAssessmentAndLegalProfileTogether(): void
    {
        // #402: připravenost ukáže podklady a právní profil samostatně, ne jen první chybu výpočtu.
        $this->postReferenceYear();
        $caps = $this->readiness();
        self::assertSame(['sources' => 'failed', 'legal_profile' => 'failed', 'profile_match' => 'not_evaluated', 'return_data' => 'not_evaluated'],
            array_column($caps['readiness_steps'], 'status', 'step'));
        self::assertSame(['nonprofit_dppo_legal_profile_required', 'nonprofit_dppo_assessment_required'],
            array_column($caps['preparation_findings'], 'code'));
        self::assertFalse($caps['calculation_ready']);

        // Po potvrzení profilu zůstane jen chybějící posouzení.
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-ready'), $this->actor);
        $caps = $this->readiness();
        self::assertSame(['sources' => 'failed', 'legal_profile' => 'ok', 'profile_match' => 'not_evaluated', 'return_data' => 'not_evaluated'],
            array_column($caps['readiness_steps'], 'status', 'step'));
        self::assertSame(['nonprofit_dppo_assessment_required'], array_column($caps['preparation_findings'], 'code'));
    }

    public function testReadinessKeepsLegalProfileVisibleWhenPagedAssessmentIsStale(): void
    {
        $this->postReferenceYear();
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-stale-ready'), $this->actor);
        $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-stale-ready-' . $this->supplier);
        $main = $this->catalog['activity']['values']['main'];
        $this->entry('O-98', '2025-06-01', [['602', 'credit', '1.00', [$main, $this->kinds['education'], $this->catalog['tax_regime']['values']['subject']]],
            ['221', 'debit', '1.00']]);
        $caps = $this->readiness();
        self::assertSame(['sources' => 'failed', 'legal_profile' => 'ok', 'profile_match' => 'not_evaluated', 'return_data' => 'not_evaluated'],
            array_column($caps['readiness_steps'], 'status', 'step'));
        self::assertSame('nonprofit_dppo_j6_receipt_invalid', $caps['readiness_steps'][0]['code']);
    }

    public function testReadinessReportsProfileConflictWithSourcesInOrder(): void
    {
        $this->postReferenceYear();
        // Koncept s jiným postavením po potvrzení profilu už J6 nepustí (#402 krok 2); konflikt vznikne
        // změnou postavení v profilu po potvrzení posouzení.
        $profiles = new NonprofitLegalProfileService($this->db);
        $profiles->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-conflict'), $this->actor);
        $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-conflict-' . $this->supplier);
        $request = $this->legalRequest('tj-legal-conflict-2');
        $request['expected_revision'] = 1;
        $request['profile'] = ['kind' => 'non_vpp', 'entity_type' => 'other_non_vpp', 'main_activity_nonbusiness' => true,
            'legal_basis' => 'zdp_17a', 'evidence' => 'Syntetické stanovy spolku bez statusu veřejně prospěšného poplatníka'];
        $profiles->confirm($this->supplier, $this->period, $request, $this->actor);
        $caps = $this->readiness();
        self::assertSame(['sources' => 'ok', 'legal_profile' => 'ok', 'profile_match' => 'failed', 'return_data' => 'not_evaluated'],
            array_column($caps['readiness_steps'], 'status', 'step'));
        self::assertSame(['nonprofit_dppo_profile_conflict'], array_column($caps['preparation_findings'], 'code'));
        $match = array_column($caps['readiness_steps'], null, 'step')['profile_match'];
        self::assertSame([1, 2], [$match['pinned_profile_revision'], $match['current_profile_revision']]);
    }

    public function testReadinessOfCompleteYearKeepsCalculationFlowAndConfirmedChoices(): void
    {
        $this->postReferenceYear();
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-ok'), $this->actor);
        $confirmed = $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-ready-ok-' . $this->supplier);
        // Volba osvobození daru je součástí neměnných stránek výsledku revize (NonprofitGiftElectionGuard),
        // nezměněný request_hash potvrzené revize ji tedy dokládá.
        $history = fn (): array => [
            $this->pdo->query('SELECT id,status,request_hash FROM nonprofit_tax_assessments WHERE supplier_id=' . $this->supplier . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            $this->pdo->query('SELECT id,revision_no,record_hash FROM nonprofit_legal_profiles WHERE supplier_id=' . $this->supplier . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        ];
        $before = $history();

        $caps = $this->readiness();
        self::assertSame(array_fill_keys(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoReadiness::STEPS, 'ok'),
            array_column($caps['readiness_steps'], 'status', 'step'));
        self::assertTrue($caps['calculation_ready']);
        self::assertFalse($caps['filing_ready']);
        self::assertSame(['nonprofit_dppo_calculation_not_accepted'], array_column($caps['preparation_findings'], 'code'));
        self::assertSame($before, $history(), 'Kontrola připravenosti nic nezapsala.');

        // Profil bez kontroly připravenosti kroky nevyhodnocuje.
        [$status, $profile] = $this->http('GET', '/periods/' . $this->period . '/nonprofit-legal-profile');
        self::assertSame(200, $status, json_encode($profile));
        self::assertSame(array_fill_keys(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoReadiness::STEPS, 'not_evaluated'),
            array_column($profile['capabilities']['readiness_steps'], 'status', 'step'));

        // Běžný průchod pokračuje výpočtem DPPO nad stejnou potvrzenou revizí (i s volbou daru).
        $data = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoDataProvider::class)->gather($this->supplier, $this->year);
        self::assertSame((int) $confirmed['assessment_id'], $data['nonprofit']['assessment']['id']);
        self::assertSame(130400.0, (float) $data['vh']);
        self::assertSame($before, $history());

        // Po akceptaci výpočtu nabídne připravenost dokončení přiznání (filing_ready) jako dosud.
        (new NonprofitDppoAcceptanceService($this->db))->change($this->supplier, NonprofitDppoAcceptanceService::ACCEPT, true,
            'Syntetický protokol porovnání s etalonem TJ Příklad', 'Syntetická akceptace výpočtu', 'tj-ready-accept', null, $this->actor);
        $caps = $this->readiness();
        self::assertTrue($caps['calculation_ready']);
        self::assertTrue($caps['filing_ready']);
        self::assertSame([], $caps['preparation_findings']);
    }

    public function testReadinessFollowsLegacyAssessmentPath(): void
    {
        // Legacy cesta ověřuje právní profil dřív než posouzení; kroky se musí přiřadit stejně jako ve stránkované.
        $this->postReferenceYear();
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-legacy'), $this->actor);
        $j6 = $this->container->get(NonprofitTaxAssessmentService::class);
        $snapshot = $j6->read($this->supplier, $this->period)['snapshot'];
        $j6->confirm($this->supplier, $this->period, $this->referenceAssessment(), $snapshot['input_hash'], 'Syntetické legacy posouzení', 'tj-legacy-ready', $this->actor);
        self::assertSame(array_fill_keys(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoReadiness::STEPS, 'ok'),
            array_column($this->readiness()['readiness_steps'], 'status', 'step'));

        // Legacy snímek podkladů nese právní profil: jeho změna posouzení zneplatní, chyba patří podkladům.
        // Ke kontrole shody legacy cesta nedojde (nesoulad odmítne už potvrzení posouzení).
        $request = $this->legalRequest('tj-legal-legacy-2', 1);
        $request['profile'] = ['kind' => 'non_vpp', 'entity_type' => 'other_non_vpp', 'main_activity_nonbusiness' => true,
            'legal_basis' => 'zdp_17a', 'evidence' => 'Syntetické stanovy spolku bez statusu veřejně prospěšného poplatníka'];
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $request, $this->actor);
        self::assertSame(['sources' => 'failed', 'legal_profile' => 'ok', 'profile_match' => 'not_evaluated', 'return_data' => 'not_evaluated'],
            array_column($this->readiness()['readiness_steps'], 'status', 'step'));

        // Zastaralé legacy posouzení i po změně účetnictví: chyba patří podkladům, profil je potvrzený.
        $main = $this->catalog['activity']['values']['main'];
        $this->entry('O-97', '2025-06-01', [['602', 'credit', '1.00', [$main, $this->kinds['education'], $this->catalog['tax_regime']['values']['subject']]],
            ['221', 'debit', '1.00']]);
        $caps = $this->readiness();
        self::assertSame(['sources' => 'failed', 'legal_profile' => 'ok', 'profile_match' => 'not_evaluated', 'return_data' => 'not_evaluated'],
            array_column($caps['readiness_steps'], 'status', 'step'));
    }

    public function testReadinessOfDocumentedManualPeriodReportsUnsupportedRuleset(): void
    {
        // R10: doložené ruční posouzení (documented_manual) a připravenost DPPO 504.
        // Ruční metodika je jen pro období mimo automatickou (2024 až 2026), proto prodloužené období do poloviny 2027.
        $period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2026, '2026-01-01', '2027-06-30');
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $period, $this->legalRequest('tj-legal-manual'), $this->actor);
        $main = $this->catalog['activity']['values']['main'];
        $this->entry('M-01', '2026-02-01', [['518', 'debit', '25000.00', [$main, $this->kinds['sport'], $this->catalog['tax_regime']['values']['subject']]],
            ['221', 'credit', '25000.00']], $period);
        $j6 = $this->container->get(NonprofitTaxAssessmentService::class);
        $snapshot = $j6->read($this->supplier, $period)['snapshot'];
        $assessment = ['profile' => ['kind' => 'documented', 'entity_kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy spolku TJ Příklad'],
            'method' => ['mode' => 'documented_manual', 'valid_from' => '2026-01-01', 'valid_to' => '2027-06-30',
                'evidence' => 'Syntetické doložené ruční posouzení', 'legal_basis' => 'zdp_18a_24_25'],
            'activities' => [(string) $this->kinds['sport'] => ['evidence' => 'Syntetická sportovní činnost']], 'decisions' => [], 'funding' => []];
        foreach ($snapshot['sources'] as $row) {
            $assessment['decisions'][$row['id']] = ['title' => 'nonbusiness_cost', 'deductible_cents' => 0, 'final_regime' => 'subject',
                'evidence' => 'Syntetický doložený náklad', 'legal_basis' => 'zdp_25'];
        }
        $j6->confirm($this->supplier, $period, $assessment, $snapshot['input_hash'], 'Syntetické ruční posouzení', 'tj-manual', $this->actor);
        // Nativní DPPO 504 pravidla mimo roky 2024 až 2026 nepodporuje: připravenost skončí obecným
        // důvodem a žádný krok nevyhodnotí (UI kroky skryje a ukáže jen důvod).
        [$status, $body] = $this->http('POST', '/periods/' . $period . '/nonprofit-legal-profile/readiness');
        self::assertSame(200, $status, json_encode($body));
        self::assertSame(array_fill_keys(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoReadiness::STEPS, 'not_evaluated'),
            array_column($body['capabilities']['readiness_steps'], 'status', 'step'));
        self::assertSame(['nonprofit_dppo_ruleset_not_supported'], array_column($body['capabilities']['preparation_findings'], 'code'));
        self::assertFalse($body['capabilities']['calculation_ready']);
    }

    public function testReadinessLeavesSavedReturnInputsToTheReturnCalculation(): void
    {
        // Rozhodnutí: připravenost ověřuje podklady výpočtu bez vstupů přiznání. Úpravy, dary a snížení
        // uložené v přiznání (i v opravné či dodatečné variantě) ověří a ukáže výpočet přiznání, kde se opravují.
        $this->postReferenceYear();
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-inputs'), $this->actor);
        $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-inputs-' . $this->supplier);
        $service = $this->container->get(TaxReturnService::class);
        $service->getReturn($this->supplier, $this->year, 'po', $this->actor);
        $inputs = ['nonprofit' => ['adjustments' => [['kind' => 'expense_addback', 'source_id' => 'line:999999999', 'amount_cents' => 100,
            'legal_basis' => 'zdp_25', 'evidence' => 'Syntetická úprava navázaná na zaniklý řádek']]]];
        $this->pdo->prepare("UPDATE income_tax_returns SET inputs=? WHERE supplier_id=? AND year=? AND taxpayer_type='po'")
            ->execute([json_encode($inputs), $this->supplier, $this->year]);
        $caps = $this->readiness();
        self::assertSame(array_fill_keys(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoReadiness::STEPS, 'ok'),
            array_column($caps['readiness_steps'], 'status', 'step'));
        self::assertTrue($caps['calculation_ready']);
        try {
            $service->getReturn($this->supplier, $this->year, 'po', $this->actor);
            self::fail('Return calculation accepted an invalid saved adjustment.');
        } catch (TaxReturnException $e) {
            self::assertSame('nonprofit_dppo_adjustment_invalid', $e->errorCode);
        }
    }

    public function testIncompleteSourcesStillStopCalculationWithTheSameCode(): void
    {
        // R8: výpočet bez kontroly připravenosti končí stejnou chybou jako dřív; připravenost ji přiřadí podkladům.
        $this->postReferenceYear();
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-incomplete'), $this->actor);
        $this->entry('O-96', '2025-06-01', [['602', 'credit', '1.00'], ['221', 'debit', '1.00']]);
        try {
            $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoDataProvider::class)->gather($this->supplier, $this->year);
            self::fail('DPPO 504 accepted incomplete sources.');
        } catch (TaxReturnException $e) {
            self::assertSame(['nonprofit_dppo_sources_incomplete', 422, self::SOURCES_INCOMPLETE], [$e->errorCode, $e->httpStatus, $e->getMessage()]);
        }
        $caps = $this->readiness();
        self::assertSame('failed', $caps['readiness_steps'][0]['status']);
        self::assertSame(['nonprofit_dppo_sources_incomplete', self::SOURCES_INCOMPLETE],
            [$caps['readiness_steps'][0]['code'], $caps['readiness_steps'][0]['message']]);
        self::assertSame('ok', $caps['readiness_steps'][1]['status']);
        // Hlášky v odpovědi 200 (připravenost, náhled daně v uzávěrce) jsou v jazyce uživatele jako chybové odpovědi.
        $english = \MyInvoice\I18n\ErrorCatalog::lookup(self::SOURCES_INCOMPLETE, 'en');
        \MyInvoice\I18n\Locale::set('en');
        try {
            $caps = $this->readiness();
            [$status, $preview] = $this->http('GET', '/periods/' . $this->period . '/closing/income-tax-preview');
        } finally {
            \MyInvoice\I18n\Locale::set('cs');
        }
        self::assertSame($english, $caps['readiness_steps'][0]['message']);
        self::assertStringStartsWith('The company administrator must accept', (string) $caps['operations']['finalize']['message']);
        self::assertSame([200, $english], [$status, $preview['suggested_unavailable']['message'] ?? null], json_encode($preview));
    }

    private function readiness(): array
    {
        [$status, $body] = $this->http('POST', '/periods/' . $this->period . '/nonprofit-legal-profile/readiness');
        self::assertSame(200, $status, json_encode($body));
        return $body['capabilities'];
    }

    /**
     * Řádek bez členění zaúčtovaný po potvrzení stránkovaného posouzení: nové potvrzení by neprošlo, DPPO, uzávěrka
     * i úspora proto shodně žádají opravu podkladů. Po doplnění členění zbývá jen nové potvrzení.
     */
    public function testUnclassifiedCostAfterPagedConfirmationIsReportedAsIncompleteSources(): void
    {
        $this->pagedReferenceYearFinal();
        $next = $this->nextPeriodPaged();
        $entry = $this->entry('N-02', ($this->year + 1) . '-03-01', [['518', 'debit', '10.00'], ['221', 'credit', '10.00']], $next['period']);
        $gather = function (): array {
            try {
                $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoDataProvider::class)->gather($this->supplier, $this->year + 1);
            } catch (TaxReturnException $e) {
                return [$e->errorCode, $e->httpStatus, $e->getMessage()];
            }
            return [];
        };
        self::assertSame(['nonprofit_dppo_sources_incomplete', 422, self::SOURCES_INCOMPLETE], $gather());
        $preview = $this->container->get(\MyInvoice\Service\Accounting\Closing\ClosingService::class)->incomeTaxPreview($this->supplier, $next['period']);
        self::assertSame('nonprofit_dppo_sources_incomplete', $preview['suggested_unavailable']['code'] ?? null, json_encode($preview));
        $check = fn (): array => array_column($this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentGuard::class)
            ->closingCheck($this->supplier, $next['period'], true)['findings'], 'code');
        self::assertSame(['sources_incomplete', 'assessment_stale'], $check());
        $savings = new NonprofitTaxSavingsService($this->db);
        $source = $savings->context($this->supplier)['sources'][0];
        self::assertSame(['ready' => false, 'code' => 'nonprofit_dppo_sources_incomplete', 'message' => self::SOURCES_INCOMPLETE,
            'sources_period' => ['id' => $next['period'], 'starts_on' => ($this->year + 1) . '-01-01', 'ends_on' => ($this->year + 1) . '-12-31']], $source['eligibility']);
        try {
            $this->useSaving($savings, $source, $next['line'], '100', 'tj-incomplete-use');
            self::fail('Tax saving use accepted incomplete sources.');
        } catch (TaxReturnException $e) {
            self::assertSame(['nonprofit_dppo_sources_incomplete', 422], [$e->errorCode, $e->httpStatus]);
        }

        foreach (['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $this->kinds['sport'],
            'tax_regime' => $this->catalog['tax_regime']['values']['subject']] as $type => $value) {
            $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin)
                SELECT supplier_id,id,?,?,'explicit' FROM journal_entry_lines WHERE supplier_id=? AND entry_id=? AND side='debit'")
                ->execute([$this->catalog[$type]['id'], $value, $this->supplier, $entry]);
        }
        self::assertSame(['nonprofit_dppo_j6_receipt_invalid', 409], array_slice($gather(), 0, 2));
        self::assertSame(['assessment_stale'], $check());
        $eligibility = $savings->context($this->supplier)['sources'][0]['eligibility'];
        self::assertSame('nonprofit_dppo_j6_receipt_invalid', $eligibility['code']);
        self::assertArrayNotHasKey('sources_period', $eligibility);

        // Řádek k opravě v období vzniku úspory: karta ukáže na něj, ne na následující období.
        $this->entry('O-97', $this->year . '-06-01', [['518', 'debit', '10.00'], ['221', 'credit', '10.00']]);
        $eligibility = $savings->context($this->supplier)['sources'][0]['eligibility'];
        self::assertSame(['nonprofit_dppo_sources_incomplete', $this->period], [$eligibility['code'], $eligibility['sources_period']['id'] ?? null]);
    }

    public function testBalanceSheetEntriesDoNotStaleConfirmedAssessment(): void
    {
        // #397: otisk podkladů závisí jen na řádcích, které do posouzení vstupují, ne na
        // stránkování deníku. Rozvahový zápis potvrzené posouzení nezneplatní, výnos ano.
        $this->postReferenceYear();
        $main = $this->catalog['activity']['values']['main'];
        $subject = $this->catalog['tax_regime']['values']['subject'];
        // Víc než jedna stránka deníku (500 řádků): 300 nákladových zápisů po dvou řádcích.
        $expense = [];
        for ($i = 0; $i < 300; ++$i) {
            $expense[] = $this->entry('X-' . $i, '2025-06-01', [['518', 'debit', '10.00', [$main, $this->kinds['sport'], $subject]], ['221', 'credit', '10.00']]);
        }
        $assessment = $this->referenceAssessment();
        foreach (range(0, 299) as $i) {
            $assessment['decisions'][$this->lines['X-' . $i]] = ['title' => 'nonbusiness_cost', 'evidence' => 'Syntetický doklad etalonu TJ Příklad',
                'legal_basis' => 'zdp_24_25', 'deductible_cents' => 1000];
        }
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-stale'), $this->actor);
        $this->confirmPaged($this->period, $assessment, 'tj-stale-' . $this->supplier);
        $guard = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentGuard::class);
        $fingerprint = fn (): string => $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentProviderFactory::class)
            ->fingerprint($this->supplier, $this->period)->inputHash;
        self::assertTrue($guard->closingCheck($this->supplier, $this->period)['complete']);
        $hash = $fingerprint();

        // Úhrada závazku v lednu posune hranice všech stránek.
        $this->entry('B-01', '2025-01-15', [['321', 'debit', '50.00'], ['221', 'credit', '50.00']]);
        self::assertSame($hash, $fingerprint(), 'Rozvahový zápis změnil otisk podkladů.');
        // Zápis daně 591/341 k poslednímu dni období (řádky 59x se z podkladů vyřazují).
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?),(?,?,?,?)')
            ->execute([$this->supplier, '591', 'Syntetická daň', 'expense', $this->supplier, '341', 'Syntetický závazek daně', 'liability']);
        $this->accounts['591'] = (int) $this->pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id={$this->supplier} AND account_code='591'")->fetchColumn();
        $this->accounts['341'] = (int) $this->pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id={$this->supplier} AND account_code='341'")->fetchColumn();
        $this->entry('T-01', '2025-12-31', [['591', 'debit', '21000.00'], ['341', 'credit', '21000.00']]);
        self::assertSame($hash, $fingerprint(), 'Zápis daně změnil otisk podkladů.');
        self::assertTrue($guard->closingCheck($this->supplier, $this->period)['complete'], 'Rozvahové zápisy zneplatnily posouzení.');

        // Nový výnos do posouzení vstupuje: posouzení zastará.
        $this->entry('R-01', '2025-07-01', [['602', 'credit', '1.00', [$main, $this->kinds['education'], $subject]], ['221', 'debit', '1.00']]);
        self::assertNotSame($hash, $fingerprint());
        self::assertSame('assessment_stale', $guard->closingCheck($this->supplier, $this->period)['findings'][0]['code'] ?? null);
    }

    public function testIncomeTaxStepPostsTaxWithChosenActivity(): void
    {
        // Krok Daň z příjmů u 504: zápis 591/341 nese zvolenou činnost (systémové pravidlo
        // činnosti i výkaz zisku a ztráty 504 ji vyžadují); bez volby se odmítne s důvodem.
        $this->postReferenceYear();
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-post'), $this->actor);
        $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-post-' . $this->supplier);
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?),(?,?,?,?)')
            ->execute([$this->supplier, '591', 'Syntetická daň', 'expense', $this->supplier, '341', 'Syntetický závazek daně', 'liability']);
        $this->pdo->prepare('UPDATE supplier SET stock_enabled = 0 WHERE id = ?')->execute([$this->supplier]);
        $this->pdo->prepare("UPDATE accounting_periods SET status = 'closing' WHERE id = ?")->execute([$this->period]);
        $version = fn (): int => (int) $this->pdo->query('SELECT row_version FROM accounting_periods WHERE id = ' . $this->period)->fetchColumn();
        $closing = $this->container->get(\MyInvoice\Service\Accounting\Closing\ClosingService::class);
        self::assertTrue($closing->incomeTaxPreview($this->supplier, $this->period)['activity_required']);
        try {
            $closing->runIncomeTax($this->supplier, $this->period, 21000.0, $version(), ['user_id' => $this->actor]);
            self::fail('Daň 504 se zaúčtovala bez činnosti.');
        } catch (\MyInvoice\Service\Accounting\Closing\ClosingException $e) {
            self::assertSame('income_tax_activity_required', $e->errorCode);
        }

        $result = $closing->runIncomeTax($this->supplier, $this->period, 21000.0, $version(), ['user_id' => $this->actor], null, 'economic');
        $line = $this->pdo->prepare('SELECT v.semantic_key FROM journal_entry_lines l
            JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code = \'591\'
            JOIN journal_entry_line_dimensions d ON d.line_id = l.id AND d.dimension_type_id = ?
            JOIN dimension_values v ON v.id = d.dimension_value_id WHERE l.entry_id = ?');
        $line->execute([$this->catalog['activity']['id'], $result['entry_id']]);
        self::assertSame('economic', $line->fetchColumn());
        self::assertSame('economic', $closing->incomeTaxPreview($this->supplier, $this->period)['existing_activity']);
        // Daň 591 do podkladů posouzení nevstupuje: posouzení zůstává aktuální.
        self::assertTrue($this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentGuard::class)
            ->closingCheck($this->supplier, $this->period)['complete']);
    }

    public function testPagedNextPeriodUsesWholeSavingWithoutAddback(): void
    {
        $this->pagedReferenceYearFinal();
        $next = $this->nextPeriodPaged();
        self::assertSame(100000, $this->due($next['period'])['addback_kc']);
        $savings = new NonprofitTaxSavingsService($this->db);
        $source = $savings->context($this->supplier)['sources'][0];
        self::assertTrue($source['eligibility']['ready'], json_encode($source['eligibility']));
        self::assertSame([$next['line']], array_column($source['eligible_costs'], 'cost_line_id'));
        $use = $this->useSaving($savings, $source, $next['line'], '2100000', 'tj-paged-use-full');
        self::assertSame('use', $use['operation']);
        self::assertSame(0, $this->due($next['period'])['addback_kc']);
        self::assertSame('0', $savings->context($this->supplier)['sources'][0]['remaining_cents']);
        try {
            (new NonprofitTaxSavingUseGuard($this->db))->assertEntryChange($this->supplier, $next['entry'], null, null);
            self::fail('Expense proving the tax saving use was released for change.');
        } catch (PostingException $e) {
            self::assertSame('nonprofit_tax_saving_cost_in_use', $e->errorCode);
        }
    }

    public function testPagedNextPeriodPartialUseAddsBackUnusedShare(): void
    {
        $this->pagedReferenceYearFinal();
        $next = $this->nextPeriodPaged();
        $savings = new NonprofitTaxSavingsService($this->db);
        $source = $savings->context($this->supplier)['sources'][0];
        $this->useSaving($savings, $source, $next['line'], '1050000', 'tj-paged-use-half');
        $due = $this->due($next['period']);
        self::assertSame(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoReduction::unusedAddback(100000, 2100000, 1050000), $due['addback_kc']);
        self::assertSame(50000, $due['addback_kc']);
        self::assertSame('1050000', $savings->context($this->supplier)['sources'][0]['remaining_cents']);
    }

    /**
     * § 20 odst. 7 ZDP váže úsporu na nepodnikatelskou činnost, ne na hlavní: náklad vedený v hospodářské činnosti ji
     * smí použít s výslovným potvrzením a zdůvodněním, bez nich ne. U hlavní činnosti se nic nepotvrzuje.
     */
    public function testEconomicActivityCostUsesSavingOnlyWithReasonedConfirmation(): void
    {
        $this->pagedReferenceYearFinal();
        $next = $this->nextPeriodPaged(activity: 'economic');
        $savings = new NonprofitTaxSavingsService($this->db);
        $source = $savings->context($this->supplier)['sources'][0];
        self::assertTrue($source['eligibility']['ready'], json_encode($source['eligibility']));
        self::assertSame([[$next['line'], true]], array_map(static fn (array $c): array => [$c['cost_line_id'], $c['requires_nonbusiness_confirmation']], $source['eligible_costs']));
        $reason = 'Syntetický sportovní kroužek bez podnikatelského záměru';
        foreach ([[], ['nonbusiness_confirmed' => true], ['nonbusiness_confirmed' => false, 'nonbusiness_reason' => $reason],
            ['nonbusiness_confirmed' => true, 'nonbusiness_reason' => ' ']] as $i => $confirmation) {
            try {
                $this->useSaving($savings, $source, $next['line'], '2100000', 'tj-economic-refused-' . $i, $confirmation);
                self::fail('Náklad hospodářské činnosti použil úsporu bez potvrzení a zdůvodnění.');
            } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $e) {
                self::assertSame('nonprofit_tax_saving_activity_confirmation_required', $e->errorCode);
            }
        }
        self::assertSame(100000, $this->due($next['period'])['addback_kc']);

        $use = $this->useSaving($savings, $source, $next['line'], '2100000', 'tj-economic-use',
            ['nonbusiness_confirmed' => true, 'nonbusiness_reason' => $reason]);
        self::assertSame(['activity' => 'economic', 'confirmed' => true, 'reason' => $reason], $use['proof']['nonbusiness_activity']);
        self::assertSame(0, $this->due($next['period'])['addback_kc']);
    }

    public function testMainActivityCostKeepsProofWithoutActivityConfirmation(): void
    {
        $this->pagedReferenceYearFinal();
        $next = $this->nextPeriodPaged();
        $savings = new NonprofitTaxSavingsService($this->db);
        $source = $savings->context($this->supplier)['sources'][0];
        self::assertFalse($source['eligible_costs'][0]['requires_nonbusiness_confirmation']);
        try {
            $this->useSaving($savings, $source, $next['line'], '100', 'tj-main-confirmed', ['nonbusiness_confirmed' => true, 'nonbusiness_reason' => 'x']);
            self::fail('Potvrzení u hlavní činnosti nemá význam a nesmí měnit důkaz.');
        } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $e) {
            self::assertSame('nonprofit_tax_saving_use_invalid', $e->errorCode);
        }
        self::assertArrayNotHasKey('nonbusiness_activity', $this->useSaving($savings, $source, $next['line'], '100', 'tj-main-use')['proof']);
    }

    /**
     * Dodanění nevyužité úspory patří do bezprostředně následujícího období, i zkráceného. Dokud období neexistuje,
     * evidence úspory na to upozorní; mezera v obdobích výpočet pozdějšího roku zastaví s postupem.
     */
    public function testMissingNextPeriodIsReportedAndShortPeriodAddsBackUnusedSaving(): void
    {
        $this->pagedReferenceYearFinal();
        $periods = new AccountingPeriodRepository($this->db);
        $savings = new NonprofitTaxSavingsService($this->db);
        $next = $this->year + 1;
        self::assertSame($next . '-01-01', $savings->context($this->supplier)['sources'][0]['next_period_missing_from']);

        $later = $periods->create($this->supplier, $next + 1, ($next + 1) . '-01-01', ($next + 1) . '-12-31');
        try {
            $this->due($later);
            self::fail('Mezera v obdobích nesmí nevyužitou úsporu tiše vynechat.');
        } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $e) {
            self::assertSame('nonprofit_tax_saving_next_period_required', $e->errorCode);
            self::assertStringContainsString('Založte chybějící období', $e->getMessage());
        }

        $short = $periods->create($this->supplier, $next, $next . '-01-01', $next . '-03-31');
        self::assertSame(100000, $this->due($short)['addback_kc']);
        self::assertSame(0, $this->due($later)['addback_kc']);
        $context = $savings->context($this->supplier)['sources'][0];
        self::assertNull($context['next_period_missing_from']);
        self::assertSame($short, $context['next_period']['id']);
        $locale = \MyInvoice\I18n\Locale::current();
        \MyInvoice\I18n\Locale::set('en');
        try {
            [$status, $body] = $this->http('GET', '/nonprofit-tax-savings');
        } finally {
            \MyInvoice\I18n\Locale::set($locale);
        }
        self::assertSame(200, $status, json_encode($body));
        self::assertSame($context['eligibility']['code'], $body['sources'][0]['eligibility']['code']);
        self::assertNotSame('', (string) $context['eligibility']['message']);
        self::assertSame(\MyInvoice\I18n\ErrorCatalog::lookup($context['eligibility']['message'], 'en'), $body['sources'][0]['eligibility']['message']);
        self::assertNotSame($context['eligibility']['message'], $body['sources'][0]['eligibility']['message']);
    }

    /** @return array<string,array{0:bool,1:list<string>,2:string}> */
    public static function addbackAppendixCases(): array
    {
        $addback = \MyInvoice\Service\Tax\Return\DppoReturnCalculator::UNUSED_REDUCTION_TEXT . ' (50 000 Kč)';
        return [
            'jen přičtení' => [false, [$addback], '50000'],
            'dar přes fond s haléři a přičtení' => [true, ['Neosvobozený dar přijatý na fond (§ 23/3/a/14) (10 001 Kč)', $addback], '60001'],
        ];
    }

    /**
     * Přičtené nevyužité snížení (§ 20 odst. 7) jde na ř. 30 a zvláštní příloha XML ho rozvede položkou s celým textem;
     * s neosvobozeným darem přijatým na fond (s haléři) jsou k ř. 30 dvě položky a jejich součet se rovná ř. 30.
     * Finální přiznání, jehož uložené XML položku nemá (finalizované před sestavováním přílohy), aplikace označí.
     *
     * @param list<string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('addbackAppendixCases')]
    public function testPagedSecondPeriodXmlAppendixItemizesUnusedReductionAddbackOnLine30(bool $fundGift, array $expected, string $line30): void
    {
        $service = $this->finalSecondPeriodWithAddback($fundGift);
        $dom = new \DOMDocument();
        $dom->loadXML($service->buildXml($this->supplier, 2025, 'po')['xml']);
        $items = [];
        foreach ($dom->getElementsByTagName('VetaR') as $row) {
            if ($row->getAttribute('c_radku') === '30') $items[] = $row->getAttribute('t_prilohy');
        }
        self::assertSame($expected, $items);
        self::assertSame($line30, $dom->getElementsByTagName('VetaO')->item(0)?->getAttribute('kc_ii40_30'), 'Součet položek přílohy k ř. 30 se rovná ř. 30.');
        $missing = \MyInvoice\Service\Tax\Return\DppoReturnCalculator::UNUSED_REDUCTION_APPENDIX_MISSING;
        self::assertNotContains($missing, $service->getReturn($this->supplier, 2025, 'po', $this->actor)['warnings']);

        // Přiznání finalizované dřív, než aplikace přílohu sestavovala: uložené XML položku přičtení nemá. Ověření
        // důkazu ji nehlídá a XML se nepřepočítává, proto aplikace upozorní a vede k nové finalizaci.
        $this->dropStoredAddbackAppendix();
        self::assertContains($missing, $service->getReturn($this->supplier, 2025, 'po', $this->actor)['warnings']);
        self::assertContains($missing, $service->buildXml($this->supplier, 2025, 'po')['warnings']);

        // Návod upozornění jde provést: vrácení do rozpracovaného stavu a nová finalizace sestaví XML s přílohou.
        $read = $service->getReturn($this->supplier, 2025, 'po', $this->actor);
        $service->reopen($this->supplier, 2025, 'po', $read['return']['row_version'], $this->actor);
        $draft = $service->getReturn($this->supplier, 2025, 'po', $this->actor);
        $service->finalize($this->supplier, 2025, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        self::assertNotContains($missing, $service->getReturn($this->supplier, 2025, 'po', $this->actor)['warnings']);
        $refinalized = $service->buildXml($this->supplier, 2025, 'po');
        self::assertNotContains($missing, $refinalized['warnings']);
        self::assertStringContainsString(\MyInvoice\Service\Tax\Return\DppoReturnCalculator::UNUSED_REDUCTION_TEXT, $refinalized['xml']);
    }

    /**
     * Finální DPPO 2025 etalonu s polovičním použitím úspory 2024 (přičtení 50 000 Kč na ř. 30), volitelně
     * s neosvobozeným darem 10 000,50 Kč přijatým na fond. Používá i test kopie archivu (anonymizace).
     */
    private function finalSecondPeriodWithAddback(bool $fundGift, bool $legacy = false): TaxReturnService
    {
        $next = $this->period;
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2024-01-01','cz_504')")
            ->execute([$this->supplier]);
        $this->year = 2024;
        $this->period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2024, '2024-01-01', '2024-12-31');
        $this->pagedReferenceYearFinal($legacy);
        $opening = $this->entry('OPEN-2025', '2025-01-01', [['022', 'debit', '120000.00'], ['221', 'debit', '392000.00'],
            ['082', 'credit', '24000.00'], ['901', 'credit', '357600.00'], ['931', 'credit', '130400.00']], $next);
        $this->pdo->prepare("UPDATE journal_entries SET source_type='opening' WHERE id=?")->execute([$opening]);
        $this->entry('SETTLE-2024', '2025-06-30', [['931', 'debit', '130400.00'], ['932', 'credit', '130400.00']], $next);
        $decisions = [];
        if ($fundGift) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, '911', 'Syntetický fond 911', 'equity']);
            $this->accounts['911'] = (int) $this->pdo->lastInsertId();
            $this->entry('FUND-1', '2025-03-01', [['221', 'debit', '10000.50'], ['911', 'credit', '10000.50',
                [$this->catalog['activity']['values']['main'], $this->kinds['sport'], $this->catalog['tax_regime']['values']['subject']]]], $next);
            $evidence = 'Syntetická darovací smlouva';
            $decisions[$this->lines['FUND-1']] = ['title' => 'gift', 'evidence' => $evidence, 'facts' => ['claim_exemption' => false,
                'asset_purpose' => false, 'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => $evidence]];
        }
        $second = $legacy ? $this->nextPeriodWithCost($next, 2025) : $this->nextPeriodPaged($next, $decisions);
        $savings = new NonprofitTaxSavingsService($this->db);
        $this->useSaving($savings, $savings->context($this->supplier)['sources'][0], $second['line'], '1050000', 'tj-paged-use-half-second');

        $this->saveStatementNotes(2025, $next);
        $service = $this->container->get(TaxReturnService::class);
        $read = $service->getReturn($this->supplier, 2025, 'po', $this->actor);
        $draft = $service->saveInputs($this->supplier, 2025, 'po', ['nonprofit' => []], $read['return']['row_version'], $this->actor, partial: true);
        self::assertSame(50000, $draft['podklady']['nonprofit']['unused_reduction_addback_kc']);
        $draft = $service->getReturn($this->supplier, 2025, 'po', $this->actor);
        $service->finalize($this->supplier, 2025, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        return $service;
    }

    /**
     * Zvláštní příloha k ř. 109 a 110: zkušební EPO bez ní hlásilo „Zvláštní příloha ř. 109/110 II. odd. není
     * vyplněna". Osvobozené příjmy spolku jsou na obou řádcích, rozpis podle právního základu dá součet řádku
     * a XML projde schématem včetně počtu zvláštních příloh (zvl_pr).
     */
    private function assertExemptAppendixMatchesLines(string $xml): void
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $form = $dom->getElementsByTagName('VetaO')->item(0);
        $items = [];
        foreach ($dom->getElementsByTagName('VetaR') as $row) {
            $items[(int) $row->getAttribute('c_radku')][] = $row->getAttribute('t_prilohy');
        }
        foreach ([109 => 'kc_ii_109', 110 => 'kc_ii120_110'] as $line => $attribute) {
            $value = (int) $form?->getAttribute($attribute);
            self::assertGreaterThan(0, $value, "Etalon spolku má osvobozené příjmy na ř. {$line}.");
            self::assertNotEmpty($items[$line] ?? [], "Zvláštní příloha k ř. {$line} chybí.");
            $sum = 0;
            foreach ($items[$line] as $text) {
                self::assertMatchesRegularExpression('/^.+ \(([\d ]+) Kč\)$/u', $text);
                preg_match('/\(([\d ]+) Kč\)$/u', $text, $m);
                $sum += (int) str_replace(' ', '', $m[1]);
            }
            self::assertSame($value, $sum, "Součet přílohy k ř. {$line} se rovná řádku.");
        }
        self::assertSame((string) $dom->getElementsByTagName('VetaR')->length, $dom->getElementsByTagName('VetaD')->item(0)?->getAttribute('zvl_pr'));
        self::assertSame('passed', (new \MyInvoice\Service\Validation\XmlSchemaValidator())->validate($xml, 'dppdp9')['status']);
    }

    /**
     * Rozpis k ř. 109 a 110 nevstupuje do otisku podkladů ani důkazu výpočtu (stejně jako kategorie ÚJ): přiznání
     * finalizované dřív, jehož uložené XML rozpis nemá, se po nasazení neukáže jako změněné. Uložený záznam výpočtu
     * rozpis nenese, jeho otisk porovnání se shoduje s dnešními podklady a podání starého XML projde bránou
     * s kontrolou aktuálnosti podkladů.
     */
    private function assertExemptAppendixOutsideStoredProof(TaxReturnService $service, string $xml): void
    {
        $stored = $this->pdo->prepare('SELECT id, snapshot_json, source_manifest FROM income_tax_return_snapshots WHERE supplier_id=? ORDER BY id DESC LIMIT 1');
        $stored->execute([$this->supplier]);
        $row = $stored->fetch(\PDO::FETCH_ASSOC);
        $snapshot = json_decode((string) $row['snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $manifest = json_decode((string) $row['source_manifest'], true, flags: JSON_THROW_ON_ERROR);
        $record = $snapshot['podklady']['nonprofit_calculation'];
        $encoded = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach ([...\MyInvoice\Service\Tax\Return\DppoReturnCalculator::EXEMPT_APPENDIX_TEXTS, ...\MyInvoice\Service\Tax\Return\DppoReturnCalculator::EXEMPT_DOCUMENTED_TEXTS] as $text) {
            self::assertStringNotContainsString($text, $encoded, 'Rozpis k ř. 109/110 nesmí být součástí uloženého důkazu výpočtu.');
        }
        $current = $service->currentNonprofitProof($this->supplier, 2025, (array) $service->getReturn($this->supplier, 2025, 'po', $this->actor)['return']['inputs']);
        self::assertSame(NonprofitDppoStoredProof::comparisonHash($record), NonprofitDppoStoredProof::comparisonHash($current));

        // Stav přiznání finalizovaného před doplněním rozpisu: uložené XML bez vět k ř. 109/110.
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        foreach (iterator_to_array($dom->getElementsByTagName('VetaR')) as $veta) {
            if (in_array($veta->getAttribute('c_radku'), ['109', '110'], true)) $veta->parentNode->removeChild($veta);
        }
        $dom->getElementsByTagName('VetaD')->item(0)?->setAttribute('zvl_pr', (string) $dom->getElementsByTagName('VetaR')->length);
        $legacy = (string) $dom->saveXML();
        self::assertNotSame($xml, $legacy);
        $legacyProof = NonprofitDppoStoredProof::verify($snapshot, $manifest, $legacy);
        self::assertSame(NonprofitDppoStoredProof::comparisonHash($record), $legacyProof['comparison_hash']);
        $proof = (new NonprofitDppoFilingGate($this->db))->submission($this->supplier, ['form_code' => 'dppdp9', 'period_year' => 2025, 'xml_content' => $xml], true);
        self::assertSame($legacyProof['comparison_hash'], $proof['comparison_hash']);
        self::assertSame($legacyProof['filing_proof_hash'], $proof['filing_proof_hash']);
    }

    /** Z uloženého XML posledního finálního přiznání odebere položku přílohy za přičtení (stav před sestavováním přílohy). */
    private function dropStoredAddbackAppendix(): void
    {
        $snapshot = $this->pdo->prepare('SELECT id, xml_content FROM income_tax_return_snapshots WHERE supplier_id=? ORDER BY id DESC LIMIT 1');
        $snapshot->execute([$this->supplier]);
        $stored = $snapshot->fetch(\PDO::FETCH_ASSOC);
        $dom = new \DOMDocument();
        $dom->loadXML((string) $stored['xml_content']);
        foreach (iterator_to_array($dom->getElementsByTagName('VetaR')) as $row) {
            if (str_starts_with($row->getAttribute('t_prilohy'), \MyInvoice\Service\Tax\Return\DppoReturnCalculator::UNUSED_REDUCTION_TEXT)) $row->parentNode->removeChild($row);
        }
        $old = (string) $dom->saveXML();
        self::assertNotSame($stored['xml_content'], $old);
        $this->pdo->prepare('UPDATE income_tax_return_snapshots SET xml_content=?, xml_sha256=? WHERE id=?')->execute([$old, hash('sha256', $old), $stored['id']]);
    }

    /**
     * Obě období potvrzená stránkovanou cestou: DPPO druhého období spočítá, finalizuje
     * a vygeneruje XML včetně použití úspory z prvního období. Formulář DPPDP9 05.01.01
     * nepřijímá začátek roku 2026, proto etalon běží v letech 2024 a 2025.
     */
    public function testPagedSecondPeriodDppoFinalizesWithSavingUse(): void
    {
        $next = $this->period;
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2024-01-01','cz_504')")
            ->execute([$this->supplier]);
        $this->year = 2024;
        $this->period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2024, '2024-01-01', '2024-12-31');
        $this->pagedReferenceYearFinal();
        // Zahajovací zápis 2025 přebírá konečné zůstatky 2024 včetně výsledku ve schvalovacím řízení (931).
        $opening = $this->entry('OPEN-2025', '2025-01-01', [['022', 'debit', '120000.00'], ['221', 'debit', '392000.00'],
            ['082', 'credit', '24000.00'], ['901', 'credit', '357600.00'], ['931', 'credit', '130400.00']], $next);
        $this->pdo->prepare("UPDATE journal_entries SET source_type='opening' WHERE id=?")->execute([$opening]);
        $this->entry('SETTLE-2024', '2025-06-30', [['931', 'debit', '130400.00'], ['932', 'credit', '130400.00']], $next);
        $second = $this->nextPeriodPaged($next);
        $savings = new NonprofitTaxSavingsService($this->db);
        $this->useSaving($savings, $savings->context($this->supplier)['sources'][0], $second['line'], '2100000', 'tj-paged-use-second');

        $this->saveStatementNotes(2025, $next);
        $service = $this->container->get(TaxReturnService::class);
        $read = $service->getReturn($this->supplier, 2025, 'po', $this->actor);
        $draft = $service->saveInputs($this->supplier, 2025, 'po', ['nonprofit' => []], $read['return']['row_version'], $this->actor, partial: true);
        $context = $draft['podklady']['nonprofit_calculation']['data'];
        self::assertSame(2, $context['j6_receipt']['version']);
        self::assertSame('2100000', $draft['podklady']['nonprofit']['saving_due']['sources'][0]['used_cents']);
        self::assertSame(0, $draft['podklady']['nonprofit']['unused_reduction_addback_kc']);
        self::assertSame(0, (int) $draft['computed']['tax']);
        $draft = $service->getReturn($this->supplier, 2025, 'po', $this->actor);
        $final = $service->finalize($this->supplier, 2025, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        self::assertSame('final', $final['return']['status']);
        self::assertSame(0, (int) $final['computed']['tax']);
        self::assertStringContainsString('uv_vyhl="504"', $service->buildXml($this->supplier, 2025, 'po')['xml']);
        // Kontrola uzávěrky obou období čte stránkovaná posouzení bez legacy snímku.
        $closing = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentGuard::class);
        foreach ([$this->period, $next] as $period) {
            $check = $closing->closingCheck($this->supplier, $period);
            self::assertTrue($check['complete'], json_encode($check['findings']));
        }
        // Krok odložené daně 504 v uzávěrce: náhled i zápis (aktuální čtení) dokládají
        // podklady období stejným otiskem bez legacy snímku zdrojů.
        $deferred = $this->container->get(\MyInvoice\Service\Accounting\Closing\DeferredTax504Service::class);
        foreach ([$this->period, $next] as $period) {
            $preview = $deferred->preview($this->supplier, $period);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $preview['source_hash']);
            self::assertSame($preview['source_hash'], \MyInvoice\Service\Accounting\Closing\DeferredTax504Repository::sourceHash($this->db, $this->supplier, $period, true));
        }
    }

    private function useSaving(NonprofitTaxSavingsService $savings, array $source, int $line, string $cents, string $key, array $confirmation = []): array
    {
        $input = $confirmation + ['cost_line_id' => $line, 'amount_cents' => $cents, 'purpose' => 'nonbusiness',
            'evidence' => 'Syntetické použití úspory na nepodnikatelský náklad'];
        $preview = $savings->previewUse($this->supplier, $source['source']['id'], $input);
        return $savings->confirmUse($this->supplier, $source['source']['id'], $input, $preview['preview_hash'], $preview['head_hash'], $key, $this->actor);
    }

    /**
     * Následující období potvrzené stránkovanou cestou přes HTTP.
     *
     * @param array<string,array<string,mixed>> $decisions další rozhodnutí posouzení podle zdroje (např. přijetí na fond)
     */
    private function nextPeriodPaged(?int $period = null, array $decisions = [], string $activity = 'main'): array
    {
        $year = $this->year + 1;
        $period ??= (new AccountingPeriodRepository($this->db))->create($this->supplier, $year, $year . '-01-01', $year . '-12-31');
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $period, $this->legalRequest('tj-legal-' . $year . '-paged'), $this->actor);
        $main = $this->catalog['activity']['values'][$activity];
        $subject = $this->catalog['tax_regime']['values']['subject'];
        $entry = $this->entry('N-01', $year . '-02-01', [['518', 'debit', '25000.00', [$main, $this->kinds['sport'], $subject]],
            ['221', 'credit', '25000.00']], $period);
        $assessment = ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy spolku TJ Příklad'],
            'activities' => [(string) $this->kinds['sport'] => ['evidence' => 'Syntetická sportovní činnost']],
            'decisions' => [$this->lines['N-01'] => ['title' => 'nonbusiness_cost', 'deductible_cents' => 0,
                'evidence' => 'Syntetický nepodnikatelský náklad hrazený z úspory', 'legal_basis' => 'zdp_20_7']] + $decisions, 'funding' => []];
        $confirmed = $this->confirmPaged($period, $assessment, 'tj-paged-' . $year . '-' . $this->supplier);
        self::assertSame(0, $confirmed['receipt']['summary']['assessed_result_cents']);
        return ['period' => $period, 'entry' => $entry, 'line' => (int) substr($this->lines['N-01'], 5)];
    }
    /** @param bool $legacy posouzení J6 původní (nestránkovanou) cestou */
    private function pagedReferenceYearFinal(bool $legacy = false): void
    {
        $this->postReferenceYear();
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period, $this->legalRequest('tj-legal-paged'), $this->actor);
        if ($legacy) {
            $j6 = $this->container->get(NonprofitTaxAssessmentService::class);
            $confirmed = $j6->confirm($this->supplier, $this->period, $this->referenceAssessment(), $j6->read($this->supplier, $this->period)['snapshot']['input_hash'],
                'Syntetické posouzení TJ Příklad', 'tj-j6-legacy-' . $this->supplier, $this->actor);
            self::assertSame(10000000, $confirmed['result']['assessed_result_cents']);
        } else {
            $confirmed = $this->confirmPaged($this->period, $this->referenceAssessment(), 'tj-paged-confirm-' . $this->supplier);
            self::assertSame(10000000, $confirmed['receipt']['summary']['assessed_result_cents']);
            $stored = $this->pdo->prepare('SELECT storage_version,legacy_input_hash FROM nonprofit_tax_assessments WHERE supplier_id=? AND id=?');
            $stored->execute([$this->supplier, $confirmed['assessment_id']]);
            self::assertSame(['storage_version' => 'paged_v2', 'legacy_input_hash' => null], $stored->fetch(PDO::FETCH_ASSOC));
        }

        $this->saveStatementNotes($this->year, $this->period);
        $service = $this->container->get(TaxReturnService::class);
        $read = $service->getReturn($this->supplier, $this->year, 'po', $this->actor);
        $draftReturn = $service->saveInputs($this->supplier, $this->year, 'po', ['nonprofit' => ['reduction_kc' => 100000,
            'reduction_evidence' => 'Syntetický předem schválený plán použití úspory']], $read['return']['row_version'], $this->actor, partial: true);
        $saving = $draftReturn['computed']['nonprofit']['saving'];
        self::assertSame(100000, $saving['base_before_reduction_kc']);
        self::assertSame(100000, $saving['reduction_kc']);
        self::assertSame(0, $saving['tax_with_reduction_kc']);
        self::assertSame(21000, $saving['saving_kc']);
        self::assertSame(0, (int) $draftReturn['computed']['tax']);
        if (!$legacy) self::assertSame(2, $draftReturn['podklady']['nonprofit_calculation']['data']['j6_receipt']['version']);

        (new NonprofitDppoAcceptanceService($this->db))->change($this->supplier, NonprofitDppoAcceptanceService::ACCEPT, true,
            'Syntetický protokol porovnání s etalonem TJ Příklad', 'Syntetická akceptace výpočtu', 'tj-paged-accept', null, $this->actor);
        $draftReturn = $service->getReturn($this->supplier, $this->year, 'po', $this->actor);
        $final = $service->finalize($this->supplier, $this->year, 'po', $draftReturn['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draftReturn['nonprofit_filing_proof_hash']);
        self::assertSame('final', $final['return']['status']);
        $built = $service->buildXml($this->supplier, $this->year, 'po');
        self::assertStringContainsString('uv_vyhl="504"', $built['xml']);
        $source = (new NonprofitTaxSavingsService($this->db))->context($this->supplier)['sources'][0];
        self::assertSame('2100000', $source['source']['saving_cents']);
    }

    private function confirmPaged(int $period, array $assessment, string $key, ?int $expectedAssessmentId = null, bool $resetProfile = false): array
    {
        [$status, $confirmed] = $this->confirmPagedRaw($period, $assessment, $key, $expectedAssessmentId, $resetProfile);
        self::assertSame(200, $status, json_encode($confirmed));
        return $confirmed;
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function confirmPagedRaw(int $period, array $assessment, string $key, ?int $expectedAssessmentId, bool $resetProfile = false): array
    {
        $base = '/periods/' . $period . '/nonprofit-tax';
        [$status, $opened] = $this->http('POST', $base . '/draft', ['profile' => $assessment['profile']]);
        // Postavení v rozporu s potvrzeným právním profilem koncept nepřevezme (#451): vrátí se odmítnutí založení.
        if ($status !== 200) return [$status, $opened];
        $draft = $opened['draft'];
        self::assertTrue($opened['capabilities']['source_complete']);
        $path = $base . '/drafts/' . $draft['id'];
        $revision = $draft['revision_no'];
        if ($resetProfile) {
            // Otevřený koncept drží postavení, se kterým vznikl; změnu postavení nese reset konceptu.
            [$status, $reset] = $this->http('POST', $path . '/reset', ['expected_revision' => $revision, 'profile' => $assessment['profile']]);
            if ($status !== 200) return [$status, $reset];
            $revision = $reset['draft']['revision_no'];
        }
        $patches = [
            'activities' => array_map(static fn (string $id, array $payload): array => ['activity_kind_id' => $id, 'payload' => $payload],
                array_map('strval', array_keys($assessment['activities'])), array_values($assessment['activities'])),
            'decisions' => array_map(static fn (string $id, array $payload): array => ['source_id' => $id, 'payload' => $payload],
                array_keys($assessment['decisions']), array_values($assessment['decisions'])),
            'funding-links' => array_map(static fn (array $link): array => ['source_id' => $link['source_id'], 'cost_id' => $link['cost_id'],
                'payload' => ['amount_cents' => $link['amount_cents'], 'evidence' => $link['evidence']]], $assessment['funding']),
        ];
        foreach ($patches as $collection => $upserts) {
            [$status, $changed] = $this->http('PATCH', $path . '/' . $collection, ['expected_revision' => $revision, 'upserts' => $upserts, 'deletes' => []]);
            self::assertSame(200, $status, $collection . ': ' . json_encode($changed));
            $revision = $changed['draft']['revision_no'];
        }
        return $this->http('POST', $path . '/confirm', ['expected_revision' => $revision, 'expected_assessment_id' => $expectedAssessmentId,
            'reason' => 'Syntetické stránkované posouzení', 'idempotency_key' => $key]);
    }

    private function http(string $method, string $path, array $body = [], string $prefix = '/api/accounting'): array
    {
        $app = \Slim\Factory\AppFactory::create(new \Slim\Psr7\Factory\ResponseFactory(), $this->container);
        \MyInvoice\Routes::register($app);
        $app->add($this->container->get(\MyInvoice\Middleware\CsrfMiddleware::class));
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($method, $prefix . $path)
            ->withParsedBody($body)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-tj-csrf'])
            ->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(125, 'Synthetic TJ', 'staff', true,
                ['accounting' => 2, 'accounting.periods.close' => 2, 'reports' => 2, 'reports.reopen' => 2, 'reports.finalize' => 2, 'reports.export' => 2]))
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(\MyInvoice\Middleware\TenantDomainMiddleware::ATTR_CONTEXT,
                new \MyInvoice\Service\Tenant\TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')
            ->withHeader('X-CSRF-Token', 'synthetic-tj-csrf');
        $response = $app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }

    private function postReferenceYear(): void
    {
        $main = $this->catalog['activity']['values']['main'];
        $economic = $this->catalog['activity']['values']['economic'];
        $regime = $this->catalog['tax_regime']['values'];
        $y = (string) $this->year;
        $this->entry('O-00', $y . '-01-01', [['221', 'debit', '300000.00'], ['901', 'credit', '300000.00']]);
        $operations = [
            ['O-01', '602', 'credit', '100000.00', $main, 'sport', 'subject'],
            ['O-02', '602', 'credit', '100000.00', $main, 'education', 'subject'],
            ['O-03', '602', 'credit', '60000.00', $economic, 'rental', 'subject'],
            ['O-04', '684', 'credit', '40000.00', $main, 'membership', 'exempt'],
            ['O-05', '682', 'credit', '25000.00', $main, 'general_support', 'exempt'],
            ['O-09', '518', 'debit', '57925.93', $main, 'sport', 'subject'],
            ['O-10', '501', 'debit', '20000.00', $main, 'education', 'subject'],
            ['O-11', '518', 'debit', '24969.14', $main, 'education', 'subject'],
            ['O-12', '518', 'debit', '11981.48', $economic, 'rental', 'subject'],
            ['O-14a', '518', 'debit', '12074.07', $main, 'sport', 'subject'],
            ['O-14b', '518', 'debit', '5030.86', $main, 'education', 'subject'],
            ['O-14c', '518', 'debit', '3018.52', $economic, 'rental', 'subject'],
        ];
        foreach ($operations as [$id, $account, $side, $amount, $activity, $kind, $taxRegime]) {
            $this->entry($id, $y . '-03-01', [[$account, $side, $amount, [$activity, $this->kinds[$kind], $regime[$taxRegime]]],
                ['221', $side === 'debit' ? 'credit' : 'debit', $amount]]);
        }
        $this->entry('O-06', $y . '-02-01', [['348', 'debit', '30000.00'],
            ['691', 'credit', '30000.00', [$main, $this->kinds['general_support'], $regime['out_of_scope']]]]);
        $this->entry('O-07', $y . '-02-15', [['221', 'debit', '30000.00'], ['348', 'credit', '30000.00']]);
        $this->entry('O-08', $y . '-03-10', [['501', 'debit', '80000.00', [$main, $this->kinds['sport'], $regime['subject']]],
            ['321', 'credit', '80000.00']]);
        $this->entry('O-15', $y . '-03-20', [['321', 'debit', '80000.00'], ['221', 'credit', '80000.00']]);
        $this->entry('O-16', $y . '-04-01', [['348', 'debit', '72000.00'], ['901', 'credit', '72000.00']]);
        $this->entry('O-17', $y . '-04-15', [['221', 'debit', '72000.00'], ['348', 'credit', '72000.00']]);
        $this->entry('O-18', $y . '-05-01', [['022', 'debit', '120000.00'], ['321', 'credit', '120000.00']]);
        $this->entry('O-19', $y . '-05-10', [['321', 'debit', '120000.00'], ['221', 'credit', '120000.00']]);
        $this->entry('O-20', $y . '-12-31', [['551', 'debit', '24000.00', [$main, $this->kinds['culture_free_events'], $regime['out_of_scope']]],
            ['082', 'credit', '24000.00']]);
        $this->entry('O-21', $y . '-12-31', [['901', 'debit', '14400.00'],
            ['649', 'credit', '14400.00', [$main, $this->kinds['culture_free_events'], $regime['out_of_scope']]]]);
    }

    /** @param list<array{0:string,1:string,2:string,3?:array{0:int,1:int,2:int}}> $lines */
    private function entry(string $id, string $date, array $lines, ?int $period = null): int
    {
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description) VALUES(?,?,?,'manual',?)")
            ->execute([$this->supplier, $period ?? $this->period, max($date, $this->firstDay), 'Syntetická operace ' . $id]);
        $entry = (int) $this->pdo->lastInsertId();
        foreach ($lines as $number => $line) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,?,?,?,?)')
                ->execute([$this->supplier, $entry, $number + 1, $this->accounts[$line[0]], $line[1], $line[2]]);
            $lineId = (int) $this->pdo->lastInsertId();
            if (!isset($line[3])) continue;
            $this->lines[$id] = 'line:' . $lineId;
            foreach (['activity', 'activity_kind', 'tax_regime'] as $axis => $type) {
                $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin)
                    VALUES(?,?,?,?,'explicit')")->execute([$this->supplier, $lineId, $this->catalog[$type]['id'], $line[3][$axis]]);
            }
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NOW() WHERE id=?')->execute([$entry]);
        return $entry;
    }

    private function referenceAssessment(): array
    {
        $evidence = 'Syntetický doklad etalonu TJ Příklad';
        $activities = [];
        foreach ($this->kinds as $code => $kind) $activities[(string) $kind] = ['evidence' => 'Syntetické stanovy: ' . $code];
        $revenue = static fn (string $title, array $facts = []) => ['title' => $title, 'evidence' => $evidence,
            'legal_basis' => 'zdp_18a', 'deductible_cents' => 0] + ($facts === [] ? [] : ['facts' => $facts]);
        $cost = static fn (string $title, int $deductible) => ['title' => $title, 'evidence' => $evidence,
            'legal_basis' => 'zdp_24_25', 'deductible_cents' => $deductible];
        $decisions = [
            $this->lines['O-01'] => $revenue('nonbusiness'),
            $this->lines['O-02'] => $revenue('nonbusiness'),
            $this->lines['O-03'] => $revenue('rent'),
            $this->lines['O-04'] => $revenue('membership', ['qualifying_membership' => true]),
            $this->lines['O-05'] => $revenue('gift', ['claim_exemption' => true, 'qualifying_purpose' => true,
                'election_evidence' => 'Syntetické uplatnění osvobození daru']),
            $this->lines['O-06'] => $revenue('public_operating_grant', ['public_budget' => true]),
            $this->lines['O-21'] => $revenue('public_investment_grant', ['public_budget' => true]),
            $this->lines['O-08'] => $cost('nonbusiness_cost', 8000000),
            $this->lines['O-09'] => $cost('nonbusiness_cost', 5792593),
            $this->lines['O-14a'] => $cost('nonbusiness_cost', 1207407),
            $this->lines['O-10'] => $cost('nonbusiness_cost', 2000000),
            $this->lines['O-11'] => $cost('nonbusiness_cost', 2496914),
            $this->lines['O-14b'] => $cost('nonbusiness_cost', 503086),
            $this->lines['O-12'] => $cost('cost', 1198148),
            $this->lines['O-14c'] => $cost('cost', 301852),
            $this->lines['O-20'] => $cost('excluded_cost', 0),
        ];
        return ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy spolku TJ Příklad'],
            'activities' => $activities, 'decisions' => $decisions, 'funding_sources' => [], 'funding_costs' => [],
            'funding' => [
                ['source_id' => $this->lines['O-06'], 'cost_id' => $this->lines['O-08'], 'amount_cents' => 3000000,
                    'evidence' => 'F-01 Syntetické rozhodnutí obce o účelu provozní dotace'],
                ['source_id' => $this->lines['O-05'], 'cost_id' => $this->lines['O-08'], 'amount_cents' => 2500000,
                    'evidence' => 'F-02 Syntetické rozhodnutí spolku o použití daru'],
            ]];
    }

    private function legalRequest(string $key, int $revision = 0, string $kind = 'narrow_vpp'): array
    {
        return ['expected_revision' => $revision, 'idempotency_key' => $key, 'reason' => 'Syntetické právní posouzení spolku',
            'profile' => ['kind' => $kind, 'entity_type' => $kind === 'non_vpp' ? 'other_non_vpp' : 'association', 'main_activity_nonbusiness' => true,
                'legal_basis' => 'zdp_17a', 'evidence' => 'Syntetické stanovy spolku TJ Příklad']];
    }

    private function nextPeriodWithCost(?int $period = null, int $year = 2026): array
    {
        $period ??= (new AccountingPeriodRepository($this->db))->create($this->supplier, $year, $year . '-01-01', $year . '-12-31');
        (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $period, $this->legalRequest('tj-legal-' . $year), $this->actor);
        $main = $this->catalog['activity']['values']['main'];
        $subject = $this->catalog['tax_regime']['values']['subject'];
        $entry = $this->entry('N-01', $year . '-02-01', [['518', 'debit', '25000.00', [$main, $this->kinds['sport'], $subject]],
            ['221', 'credit', '25000.00']], $period);
        $j6 = $this->container->get(NonprofitTaxAssessmentService::class);
        $snapshot = $j6->read($this->supplier, $period)['snapshot'];
        $assessment = ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy spolku TJ Příklad'],
            'activities' => [(string) $this->kinds['sport'] => ['evidence' => 'Syntetická sportovní činnost']],
            'decisions' => [], 'funding' => []];
        foreach ($snapshot['sources'] as $row) {
            $assessment['decisions'][$row['id']] = ['title' => 'nonbusiness_cost', 'deductible_cents' => 0,
                'evidence' => 'Syntetický nepodnikatelský náklad hrazený z úspory', 'legal_basis' => 'zdp_20_7'];
        }
        $j6->confirm($this->supplier, $period, $assessment, $snapshot['input_hash'], 'Syntetické posouzení dalšího období', 'tj-j6-' . $year, $this->actor);
        return ['period' => $period, 'entry' => $entry, 'line' => (int) substr($this->lines['N-01'], 5)];
    }

    private function due(int $period): array
    {
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($period): array {
            (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->lockPeriods($this->supplier);
            return (new NonprofitTaxSavingsLedger($this->db))->due($this->supplier, $period);
        });
    }

    private function lineEntry(string $sourceId): int
    {
        $stmt = $this->pdo->prepare('SELECT entry_id FROM journal_entry_lines WHERE supplier_id=? AND id=?');
        $stmt->execute([$this->supplier, (int) substr($sourceId, 5)]);
        return (int) $stmt->fetchColumn();
    }

    private function saveStatementNotes(int $year, int $period): void
    {
        $notes = $this->container->get(\MyInvoice\Service\Accounting\Reports\StatementNotesService::class);
        foreach ($notes->build($this->supplier, $period)['sections'] as $section) {
            $notes->saveSection($this->supplier, $year, $section['key'], 'Syntetická zkontrolovaná příloha', $this->actor);
        }
    }
}
