<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\JointAllocationKeyRepository;
use MyInvoice\Repository\JointAllocationReadRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter;
use MyInvoice\Service\Accounting\Allocation\JointAllocationPreviewService;
use MyInvoice\Service\Accounting\Allocation\JointAllocationService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Anonymization\DatabaseCloner;
use MyInvoice\Service\Nonprofit\Capital\CapitalService;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PreviewCache;
use MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService;
use MyInvoice\Service\Tenant\TenantDomainContext;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Převzetí průběžného čerpání do J6 (#403): částky podle příkladů návrhu. Převzetí musí dát tytéž fondy a vazby jako ruční zadání a J6 se
 * s ním musí dát potvrdit ({@see confirmed()}).
 * Ostatní zdanitelné výnosy jsou 200 000, náklady plně uznatelné.
 */
final class J6FundingTakeoverTest extends TestCase
{
    private const array CODES = ['501' => 'expense', '549' => 'expense', '648' => 'revenue', '911' => 'equity'];

    private NonprofitDppoDataProviderTest $fixture;
    private \Slim\App $app;
    private PDO $pdo;
    private int $supplier;
    private int $period;
    private int $actor;
    private int $vendor;
    private int $currency;
    /** @var array{type:int,A:int,B:int} dimenze Akce */
    private array $action;
    /** @var list<int> řádky dotací */
    private array $grants = [];
    private array $previewTokens = [];
    /** @var array<string,mixed> */
    private array $draft;

    protected function setUp(): void
    {
        $this->fixture = new NonprofitDppoDataProviderTest('testCanonicalJ6AndNativeStatementsUseTrueFiscalInterval');
        (new \ReflectionMethod($this->fixture, 'setUp'))->invoke($this->fixture);
        [$this->supplier, $this->period, $this->actor, $this->pdo] = [$this->property('supplier'), $this->property('period'), $this->property('actor'), $this->property('pdo')];
        (new NonprofitLegalProfileService($this->property('db')))->confirm($this->supplier, $this->period, ['expected_revision' => 0, 'idempotency_key' => 'legal', 'reason' => 'Synthetic review',
            'profile' => ['kind' => 'narrow_vpp', 'entity_type' => 'association', 'main_activity_nonbusiness' => true, 'legal_basis' => 'zdp_17a', 'evidence' => 'Synthetic statutes']], $this->actor);
        $this->currency = (int) $this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,language,currency_default_id,is_customer,is_vendor)
            VALUES(?,'Synthetic vendor','Synthetic street','Synthetic city','10000',203,'vendor@example.test','cs',?,0,1)")->execute([$this->supplier, $this->currency]);
        $this->vendor = (int) $this->pdo->lastInsertId();
        foreach (self::CODES as $code => $type) $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')->execute([$this->supplier, (string) $code, 'Synthetic ' . $code, $type]);
        $this->pdo->prepare("INSERT INTO dimension_types(supplier_id,code,name) VALUES(?,'syn_akce','Synthetic action')")->execute([$this->supplier]);
        $this->action = ['type' => (int) $this->pdo->lastInsertId()];
        foreach (['A', 'B'] as $code) {
            $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')->execute([$this->action['type'], $this->supplier, $code, 'Synthetic ' . $code]);
            $this->action[$code] = (int) $this->pdo->lastInsertId();
        }
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $this->property('container'));
        \MyInvoice\Routes::register($this->app);
        $this->app->add($this->property('container')->get(CsrfMiddleware::class));
        $this->post([['602', 200000]]);
    }

    protected function tearDown(): void
    {
        $cache = $this->property('container')->get(J6PreviewCache::class);
        foreach ($this->previewTokens as $token) if (is_dir($path = $cache->previewPath($token, false))) $cache->removeOwnedDirectory($path);
        (new \ReflectionMethod($this->fixture, 'tearDown'))->invoke($this->fixture);
    }

    /** Příklad 1: u zdroje jen s vazbami se vazba ke kontrole vynechá a její náklad zůstane uznatelný. */
    public function testLinkUnderReviewIsSkipped(): void
    {
        [$first] = $this->post([['518', 60000]], $this->purchase());
        [$second] = $this->post([['501', 50000]], $this->purchase());
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $first, 'amount_cents' => 6000000], ['line_id' => $second, 'amount_cents' => 3000000]], $this->actor);
        $this->work()->update($this->supplier, $this->period, $source, $this->input(['account_prefixes' => ['518']], false), $this->work()->detail($this->supplier, $this->period, $source, costs: false)['source']['row_version'], 'Synthetic change', $this->actor);
        $this->grant($source, 100000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$first => 6000000], $plan);
        self::assertSame([['work', 'account', 3000000]], array_map(static fn (array $skip): array => [$skip['reason'], $skip['code'], $skip['cents']], $plan['sources'][0]['skipped']));
        self::assertSame(4000000, $plan['sources'][0]['unused_cents']);
        self::assertSame(150000, $this->confirmed($plan));
    }

    /** Detail zdroje v Grantech: převzato, jiná částka po změně podmínek a neaktuální posouzení po změně deníku. */
    public function testConfirmedTakeoverReachesFinalDppoAndArchivedXmlOnlyOnce(): void
    {
        [$source] = $this->example(30000);
        $this->grant($source, 60000);
        self::assertSame(167000, $this->confirmed($this->plan([$source])));

        $container = $this->property('container');
        \MyInvoice\Tests\Support\NonprofitDppoAcceptanceFixture::accept($this->property('db'), $this->supplier, $this->actor, 'dppdp9');
        $notes = $container->get(\MyInvoice\Service\Accounting\Reports\StatementNotesService::class);
        foreach ($notes->build($this->supplier, $this->period)['sections'] as $section) {
            $notes->saveSection($this->supplier, 2026, $section['key'], 'Synthetic reviewed disclosure', $this->actor);
        }
        $service = $container->get(\MyInvoice\Service\Tax\Return\TaxReturnService::class);
        $read = $service->getReturn($this->supplier, 2026, 'po', $this->actor);
        $draft = $service->saveInputs($this->supplier, 2026, 'po', [
            'nonprofit' => ['reduction_kc' => 0, 'reduction_evidence' => 'Synthetic election'],
        ], $read['return']['row_version'], $this->actor, partial: true);
        $final = $service->finalize($this->supplier, 2026, 'po', $draft['return']['row_version'], $this->actor,
            expectedNonprofitFilingProofHash: $draft['nonprofit_filing_proof_hash']);
        self::assertSame(35070, (int) $final['computed']['tax']);

        $built = $service->generateXml($this->supplier, 2026, 'po', $this->actor);
        self::assertSame([], $built['business_errors']);
        self::assertSame('passed', $built['validation_status']);
        self::assertGreaterThan(0, $built['submission_id']);
        $xml = new \DOMDocument();
        self::assertTrue($xml->loadXML($built['xml']));
        $rows = $xml->getElementsByTagName('VetaO')->item(0);
        self::assertInstanceOf(\DOMElement::class, $rows);
        self::assertSame('180000', $rows->getAttribute('kc_ii10_10'));
        self::assertSame('47000', $rows->getAttribute('kc_ii50_40'));
        self::assertSame('60000', $rows->getAttribute('kc_ii111_101'));
        self::assertSame('167000', $rows->getAttribute('kc_ii200_200'));
        self::assertSame('35070', $rows->getAttribute('kc_ii_340'));
    }

    public function testSourceDetailShowsConfirmedTakeover(): void
    {
        [$source] = $this->example(30000);
        $this->grant($source, 60000);
        $assessed = fn (): ?array => $this->work()->detail($this->supplier, $this->period, $source)['assessed'];
        $plan = $this->plan([$source]);
        self::assertNull($assessed());
        $this->confirmed($plan);
        self::assertSame(['state' => 'same', 'cents' => 4700000, 'expected_cents' => 4700000, 'exact' => false], $assessed());
        $this->share($source, '50');
        $extra = ['count' => 0, 'cents' => 0, 'rows' => []];
        self::assertSame(['state' => 'different', 'cents' => 4700000, 'expected_cents' => 4000000, 'extra' => $extra], $assessed());
        $this->post([['602', 100]]);
        self::assertSame('outdated', $assessed()['state']);
    }

    /** Liší-li se součet, detail ukáže částku posouzení u každého nákladu a náklad, který zdroj v Grantech už nenese. */
    public function testSourceDetailShowsWhichCostsDiffer(): void
    {
        $lines = [];
        foreach ([10000, 6000, 4000] as $amount) $lines[] = $this->post([['518', $amount]], $this->purchase())[0];
        $source = $this->source([], false);
        $detail = fn (): array => $this->work()->detail($this->supplier, $this->period, $source);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $lines[0], 'amount_cents' => 1000000], ['line_id' => $lines[1], 'amount_cents' => 600000]], $this->actor);
        $this->grant($source, 50000);
        $this->confirmed($this->plan([$source]));
        self::assertSame('same', $detail()['assessed']['state']);
        self::assertArrayNotHasKey('assessed_cents', $detail()['allocations'][0]);

        $gone = array_column($detail()['allocations'], null, 'linked_line_id')[$lines[1]];
        $this->work()->removeAllocation($this->supplier, $this->period, $gone['id'], $gone['row_version'], 'Synthetic change', $this->actor);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $lines[2], 'amount_cents' => 300000]], $this->actor);
        $after = $detail();
        self::assertSame([$lines[0] => 1000000, $lines[2] => 0], array_column($after['allocations'], 'assessed_cents', 'linked_line_id'));
        self::assertSame(['different', 1, 600000, [[$lines[1], '518', 600000]]], [$after['assessed']['state'], $after['assessed']['extra']['count'], $after['assessed']['extra']['cents'],
            array_map(static fn (array $row): array => [$row['line_id'], $row['account_code'], $row['cents']], $after['assessed']['extra']['rows'])]);
    }

    /** Rychlé otevření srovnání nepočítá, jen řekne, že si o něj má obrazovka říct. Bez posouzení nebo výnosu se neptá. */
    public function testQuickDetailAnnouncesComparison(): void
    {
        [$cost] = $this->post([['518', 6000]], $this->purchase());
        [$dimensioned] = $this->simple(50000);
        $manual = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $manual, [['line_id' => $cost, 'amount_cents' => 600000]], $this->actor);
        $this->grant($manual, 50000);
        $empty = $this->source([], false);
        self::assertFalse($this->work()->detail($this->supplier, $this->period, $manual, costs: false)['assessed_pending']);
        $this->confirmed($this->plan([$dimensioned, $manual]));
        $full = fn (int $source): array => $this->work()->detail($this->supplier, $this->period, $source);
        $quick = fn (int $source): array => $this->work()->detail($this->supplier, $this->period, $source, costs: false);
        self::assertSame([false, true, null], [$quick($manual)['costs_pending'], $quick($manual)['assessed_pending'], $quick($manual)['assessed']]);
        self::assertSame([false, ['state' => 'same', 'cents' => 600000, 'expected_cents' => 600000, 'exact' => true]], [$full($manual)['assessed_pending'], $full($manual)['assessed']]);
        self::assertFalse($quick($empty)['assessed_pending']);
        self::assertSame([true, false, null], [$quick($dimensioned)['costs_pending'], $quick($dimensioned)['assessed_pending'], $quick($dimensioned)['assessed']]);
        $row = $quick($manual)['allocations'][0];
        $this->work()->updateAllocation($this->supplier, $this->period, $row['id'], 500000, null, $row['row_version'], $this->actor);
        self::assertSame(['different', 600000], [$full($manual)['assessed']['state'], $full($manual)['allocations'][0]['assessed_cents']]);
    }

    /** Stejný součet nestačí: náklad nahrazený jiným ve stejné výši je rozdíl, stejně jako přesunutá částka. */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testSameTotalWithOtherCostsIsDifferent(bool $dimensions): void
    {
        [$first] = $this->post([['518', 6000, 'A']], $this->purchase());
        [$second] = $this->post([['518', 6000]], $this->purchase());
        $source = $this->source([], $dimensions);
        if (!$dimensions) $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $first, 'amount_cents' => 600000]], $this->actor);
        $this->grant($source, 50000);
        $this->confirmed($this->plan([$source]));
        $detail = fn (): array => $this->work()->detail($this->supplier, $this->period, $source);
        self::assertSame('same', $detail()['assessed']['state']);
        if ($dimensions) {
            $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE line_id = ? AND dimension_type_id = ?')->execute([$first, $this->action['type']]);
            $this->tag($second, 'A');
        } else {
            $row = $detail()['allocations'][0];
            $this->work()->removeAllocation($this->supplier, $this->period, $row['id'], $row['row_version'], 'Synthetic change', $this->actor);
            $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $second, 'amount_cents' => 600000]], $this->actor);
        }
        $after = $detail();
        self::assertSame(['different', 600000, 600000, 1, [$first]], [$after['assessed']['state'], $after['assessed']['cents'], $after['assessed']['expected_cents'], $after['assessed']['extra']['count'], array_column($after['assessed']['extra']['rows'], 'line_id')]);
        self::assertSame([0], array_column($after[$dimensions ? 'groups' : 'allocations'], 'assessed_cents'));
    }

    /** Náklad rozdělený společnou alokací se v posouzení pozná podle svých cílů, krácená dotace ani snížení bez vazby rozdíl nejsou. */
    public function testAllocatedAndLoweredCostsMatchAssessment(): void
    {
        [$allocated] = $this->post([['518', 10000]], $this->purchase());
        $this->allocate($allocated, false);
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $allocated, 'amount_cents' => 1000000]], $this->actor);
        $this->grant($source, 50000);
        $this->post([['518', 9000, 'A']], $this->purchase());
        $this->post([['518', 3000, 'A']], $this->purchase());
        $this->post([['518', -2000, 'A']]);
        $lowered = $this->source(['budget_cents' => 600000]);
        $this->grant($lowered, 20000);
        $this->plan([$source, $lowered]);
        $this->confirmed($this->compute([$source, $lowered], ['pools' => [$lowered]]), ['pools' => [$lowered]]);
        foreach ([[$source, true], [$lowered, false]] as [$id, $exact]) self::assertSame(['same', $exact], array_values(array_intersect_key($this->work()->detail($this->supplier, $this->period, $id)['assessed'], ['state' => 1, 'exact' => 1])));
    }

    public function testMatchingTotalDoesNotHideAnAllocationBelowConfirmedUse(): void
    {
        [$first] = $this->post([['518', 10000]], $this->purchase());
        [$second] = $this->post([['518', 10000]], $this->purchase());
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $first, 'amount_cents' => 1000000], ['line_id' => $second, 'amount_cents' => 1000000]], $this->actor);
        $this->grant($source, 5000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$first => 250000, $second => 250000], $plan);
        $this->confirmed($plan);
        $detail = fn (): array => $this->work()->detail($this->supplier, $this->period, $source);
        $before = $detail();
        self::assertSame('same', $before['assessed']['state']);
        $allocation = array_column($before['allocations'], null, 'linked_line_id')[$first];
        $this->work()->updateAllocation($this->supplier, $this->period, $allocation['id'], 10000, null, $allocation['row_version'], $this->actor);
        $after = $detail();
        self::assertSame(500000, $after['assessed']['expected_cents']);
        self::assertSame('different', $after['assessed']['state']);
        self::assertSame(250000, array_column($after['allocations'], 'assessed_cents', 'linked_line_id')[$first]);
    }

    /** Náklad, kterému dělení dalo nulu, rozdíl není; nově přidaný náklad se pozná i u krácené dotace. */
    public function testZeroShareIsNotDifferenceButNewCostIs(): void
    {
        [$first] = $this->post([['518', 10000]], $this->purchase());
        [$tiny] = $this->post([['518', 9000]], $this->purchase());
        [$new] = $this->post([['518', 8000]], $this->purchase());
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $first, 'amount_cents' => 1000000], ['line_id' => $tiny, 'amount_cents' => 1]], $this->actor);
        $this->grant($source, 5000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$first => 500000], $plan);
        $this->confirmed($plan);
        $assessed = fn (): array => $this->work()->detail($this->supplier, $this->period, $source)['assessed'];
        self::assertSame(['state' => 'same', 'cents' => 500000, 'expected_cents' => 500000, 'exact' => false], $assessed());
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $new, 'amount_cents' => 800000]], $this->actor);
        self::assertSame('different', $assessed()['state']);
    }

    /** U zdroje z dimenzí je částka posouzení u dokladu a účtu. */
    public function testDimensionDetailShowsWhichCostsDiffer(): void
    {
        [$source] = $this->example(30000);
        $this->grant($source, 60000);
        $this->confirmed($this->plan([$source]));
        $this->share($source, '50');
        $groups = $this->work()->detail($this->supplier, $this->period, $source)['groups'];
        self::assertSame([[1200000, 1028571], [900000, 771429], [2000000, 2000000], [900000, 900000], [0, 0]], array_map(static fn (array $group): array => [$group['claimed_cents'], $group['assessed_cents']], $groups));
    }

    /** Ruční zdroj, jehož náklad byl přeúčtován: převzetí vazbu na stornovaný řádek vynechá a po navázání na nový řádek převezme nový. */
    public function testRepostedCostOfManualSourceIsTakenAfterRelink(): void
    {
        $invoice = $this->purchase();
        [$old] = $this->post([['518', 10000]], $invoice);
        [$other] = $this->post([['501', 5000]], $this->purchase());
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $old, 'amount_cents' => 1000000], ['line_id' => $other, 'amount_cents' => 200000]], $this->actor);
        $this->reverse($old);
        [$new] = $this->post([['518', 8000]], $invoice);
        $this->grant($source, 20000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$other => 200000], $plan);
        self::assertSame([['work', 'reversed', 1000000]], array_map(static fn (array $skip): array => [$skip['reason'], $skip['code'], $skip['cents']], $plan['sources'][0]['skipped']));

        $row = array_column($this->work()->detail($this->supplier, $this->period, $source)['allocations'], null, 'linked_line_id')[$old];
        self::assertSame([$new], array_column($row['relink_candidates'], 'id'));
        $this->work()->relinkAllocation($this->supplier, $this->period, $row['id'], $new, 800000, $row['row_version'], $this->actor);
        $plan = $this->compute([$source]);
        $this->assertLinks([$other => 200000, $new => 800000], $plan);
        self::assertSame([], $plan['sources'][0]['skipped']);
        $this->confirmed($plan);
    }

    /** Podklad pro potvrzený zdroj: údaje zdroje, jeho výnosy a činnosti i účty přiřazených nákladů; bez nákladů platí podmínky zdroje. */
    public function testPrefillsConfirmedSourceFromDrawdown(): void
    {
        $source = $this->source(['account_prefixes' => ['50', '51']], false);
        $income = $this->grant($source, 20000);
        $prefill = fn (): array => $this->ok($this->http('GET', '/api/accounting/periods/' . $this->period . '/funding-work/sources/' . $source . '/confirmed-prefill'));
        $empty = $prefill();
        self::assertSame([[], ['50', '51'], [], [$income]], [$empty['account_codes'], $empty['account_prefixes'], $empty['activity_kind_ids'], $empty['income_line_ids']]);

        [$first] = $this->post([['518', 1000]], $this->purchase());
        [$second] = $this->post([['501', 1000]], $this->purchase());
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $first, 'amount_cents' => 50000], ['line_id' => $second, 'amount_cents' => 50000]], $this->actor);
        $filled = $prefill();
        self::assertSame(['operating_grant', $this->vendor, 10000000, '2025-07-01', '2026-06-30'], [$filled['kind'], $filled['provider_id'], $filled['budget_cents'], $filled['valid_from'], $filled['valid_to']]);
        self::assertSame([['501', '518'], [$this->property('kind')], [$income]], [$filled['account_codes'], $filled['activity_kind_ids'], $filled['income_line_ids']]);

        $other = $this->source([], false);
        $this->work()->cancel($this->supplier, $this->period, $other, $this->work()->detail($this->supplier, $this->period, $other, costs: false)['source']['row_version'], 'Synthetic change', $this->actor);
        $this->assertRefused([404, 'funding_work_not_found'], $this->http('GET', '/api/accounting/periods/' . $this->period . '/funding-work/sources/' . $other . '/confirmed-prefill'));
    }

    /** Předvyplní se jen řádky, na které zdroj na dokladu dosáhne. */
    public function testPrefillSkipsLinesOfDocumentWithoutSource(): void
    {
        [, $other] = $this->post([['518', 10000, 'A'], ['518', 5000]], $this->purchase());
        $this->moveToSecondActivity($other);
        $source = $this->source();
        self::assertSame([['518'], [$this->property('kind')]], array_map(fn (string $field): array => $this->work()->prefill($this->supplier, $this->period, $source)[$field], ['account_codes', 'activity_kind_ids']));
    }

    /** Účet stornovaného řádku do podmínek potvrzeného zdroje nepatří. */
    public function testPrefillSkipsReversedCost(): void
    {
        $invoice = $this->purchase();
        [$old] = $this->post([['501', 1000]], $invoice);
        [$valid] = $this->post([['518', 1000]], $this->purchase());
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $old, 'amount_cents' => 50000], ['line_id' => $valid, 'amount_cents' => 50000]], $this->actor);
        $this->reverse($old);
        $this->post([['518', 1000]], $invoice);
        self::assertSame(['518'], $this->work()->prefill($this->supplier, $this->period, $source)['account_codes']);
    }

    /** Dobropis, který do téhož fondu přidá v témže převzetí jiný zdroj, se do dostatku fondu počítá také: sám, drží-li fond už jeho dobropis, jinak po zaškrtnutí. */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testPoolIsMeasuredWithCreditNoteOfOtherSource(bool $held): void
    {
        [$first] = $this->post([['518', 10000, 'A']], $this->purchase());
        [$credit] = $this->post([['518', -1000, 'A']]);
        [$shared] = $this->post([['518', 5000, 'B']], $this->purchase());
        [$large] = $this->post([['518', 20000, 'A']], $this->purchase());
        $earlier = $held ? $this->post([['518', -100, 'B']]) : [];
        [$next] = $this->post([['518', -4000, 'B']]);
        $one = $this->source();
        $two = $this->source(['conditions' => ['action' => [['type_id' => $this->action['type'], 'value_id' => $this->action['B']]], 'funded' => []]]);
        $this->grant($one, 50000);
        $this->grant($two, 50000);
        $this->plan([$one, $two]);
        $this->enterPool('expense|line:' . $first, $this->ids([$first, $credit, $shared, ...$earlier]));
        $choices = $held ? [] : ['pools' => [$two]];
        $plan = $this->compute([$one, $two], $choices);
        self::assertSame([[], [$this->ids([$large, $next])]], [$this->blocks($plan), array_column($plan['pools'], 'added')]);
        self::assertSame([3, 0, 1], array_values(array_diff_key($this->ok($this->takeover($plan, $choices)), ['revision' => true])));
        $this->confirmDraft();
    }

    /** Náklad, na který po rozdělení nic nepřipadlo, náhled nevydává za chybějící v čerpání. */
    public function testUnfundedCostOfDraftShowsAmountInGrants(): void
    {
        [$goods] = $this->post([['501', 20000, 'A']], $this->purchase());
        [$service] = $this->post([['518', 29000, 'A']], $this->purchase());
        $this->post([['501', -20000, 'A']]);
        $source = $this->source(['budget_items' => [['title' => 'Synthetic material', 'account_prefixes' => ['501'], 'limit_cents' => 3000000, 'limit_percent' => null]]]);
        $income = $this->grant($source, 20000);
        $this->plan([$source]);
        $this->enterLinks($income, [$goods => 100000]);
        $links = array_column($this->compute([$source], ['pools' => [$source]])['sources'][0]['links'], null, 'key');
        self::assertSame(['gone', 2000000], [$links['line:' . $income . '|line:' . $goods]['state'], $links['line:' . $income . '|line:' . $goods]['claimed_cents']]);
        self::assertSame(2000000, $links['line:' . $income . '|line:' . $service]['cents']);
    }

    /** Zdroj bez kladného čistého výnosu převzít nejde. */
    public function testSourceWithoutIncomeIsStopped(): void
    {
        $this->post([['518', 10000, 'A']], $this->purchase());
        self::assertSame([['no_income', null]], $this->blocks($this->plan([$this->source()])));
    }

    /** Výnosy jednoho zdroje musí mít stejný titul a vazby v konceptu stát na jednom z nich. */
    public function testIncomesOfSourceMustAgree(): void
    {
        [$cost] = $this->post([['518', 10000, 'A']], $this->purchase());
        $source = $this->source();
        [$first, $second] = [$this->grant($source, 6000), $this->grant($source, 4000)];
        self::assertSame([], $this->blocks($this->plan([$source])));
        $this->enterLinks($first, [$cost => 100000]);
        self::assertSame([], $this->blocks($this->compute([$source])));
        $this->enterLinks($second, [$cost => 100000]);
        self::assertSame([['incomes_linked', null]], $this->blocks($this->compute([$source])));
        $this->patch('funding-links', [], array_map(static fn (int $line): array => ['source_id' => 'line:' . $line, 'cost_id' => 'line:' . $cost], [$first, $second]));
        foreach ([$first, $second] as $line) $this->enterPool('revenue|line:' . $line, ['line:' . $line]);
        self::assertSame([['incomes_in_pools', null]], $this->blocks($this->compute([$source])));
        $this->patch('decisions', [['source_id' => 'line:' . $second, 'payload' => ['title' => 'gift', 'evidence' => 'Synthetic gift']]]);
        self::assertSame([['incomes_differ', null]], $this->blocks($this->compute([$source])));
    }

    /** Řádky jedné opravené faktury ve dvou fondech konceptu převzetí samo nesloučí. */
    public function testCostsInTwoPoolsAreStopped(): void
    {
        $invoice = $this->purchase();
        [$first, $second] = $this->post([['518', 6000, 'A'], ['518', 4000, 'A']], $invoice);
        $this->post([['518', -3000, 'A']], $this->purchase($invoice));
        $source = $this->source();
        $this->grant($source, 10000);
        self::assertSame([], $this->blocks($this->plan([$source])));
        foreach ([$first, $second] as $line) $this->enterPool('expense|line:' . $line, ['line:' . $line]);
        $plan = $this->compute([$source]);
        self::assertSame([['costs_in_pools', null]], $this->blocks($plan));
        self::assertSame([[], []], [$plan['sources'][0]['links'], $plan['pools']]);
    }

    /** Dobropis na účtu jiné položky rozpočtu sníží svou fakturu, částka položek se pak na řádky nevejde. */
    public function testCreditNoteInOtherBudgetItemIsStopped(): void
    {
        $invoice = $this->purchase();
        $this->post([['518', 10000, 'A']], $invoice);
        $this->post([['501', -4000, 'A']], $this->purchase($invoice));
        $this->post([['501', 5000, 'A']], $this->purchase());
        $source = $this->source(['budget_items' => [['title' => 'Synthetic material', 'account_prefixes' => ['501'], 'limit_cents' => 100000, 'limit_percent' => null]]]);
        $this->grant($source, 50000);
        self::assertSame([['not_fitting', null]], $this->blocks($this->plan([$source])));
    }

    /** Dobropis v jiné činnosti než faktura: J6 náklad nefinancuje. */
    public function testCreditNoteInOtherActivityIsStopped(): void
    {
        $invoice = $this->purchase();
        $this->post([['518', 10000, 'A']], $invoice);
        $type = $this->property('catalog')['activity_kind']['id'];
        $this->pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,'SYN2','Synthetic second activity')")->execute([$type, $this->supplier]);
        $kind = (int) $this->pdo->lastInsertId();
        [$credit] = $this->post([['518', -4000, 'A']], $this->purchase($invoice));
        $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE line_id=? AND dimension_type_id=?')->execute([$kind, $credit, $type]);
        $source = $this->source();
        $this->grant($source, 50000);
        self::assertSame([['correction_activity', null]], $this->blocks($this->plan([$source])));
    }

    /** Příklady 2 a 3: uznatelné 47 000, při nákladech akce 75 000 jen 45 000. */
    #[\PHPUnit\Framework\Attributes\TestWith([30000, [1028571, 771429, 2000000, 900000], 167000])]
    #[\PHPUnit\Framework\Attributes\TestWith([25000, [984802, 738602, 1914894, 861702], 170000])]
    public function testEligibleAmountIsSharedProportionally(int $other, array $cents, int $base): void
    {
        [$source, $lines] = $this->example($other);
        $this->grant($source, 60000);
        $plan = $this->plan([$source]);
        $this->assertLinks(array_combine($lines, $cents), $plan);
        self::assertSame($base, $this->confirmed($plan));
    }

    /** Příklad 4: přijato méně, než je uznatelné. */
    public function testReceivedAmountLimitsTheShare(): void
    {
        [$source, $lines] = $this->example(30000);
        $this->grant($source, 40000);
        $plan = $this->plan([$source]);
        $links = $this->links($plan);
        self::assertSame([1531915, 2468085], [$links[$lines[0]] + $links[$lines[1]], $links[$lines[2]] + $links[$lines[3]]]);
        self::assertSame(160000, $this->confirmed($plan));
    }

    /** Příklad 5: vratka dotace přiřazená ke zdroji jde s výnosem do jednoho fondu. */
    public function testRefundSharesPoolWithIncome(): void
    {
        [$source] = $this->example(30000);
        $income = $this->grant($source, 60000);
        $refund = $this->grant($source, -13000);
        $plan = $this->plan([$source]);
        self::assertSame(4700000, $plan['sources'][0]['cents']);
        self::assertSame([['members' => $this->ids([$income, $refund]), 'added' => $this->ids([$income, $refund]), 'key' => 'revenue|line:' . $income, 'source_id' => $source]], $plan['pools']);
        self::assertSame(167000, $this->confirmed($plan));
    }

    /** Příklad 6: do fondu patří i nečerpaný řádek faktury, jinak by mu k dobropisu chyběla částka. */
    public function testCostPoolTakesUnfundedRowsOfInvoice(): void
    {
        $invoice = $this->purchase();
        [$own, $rest] = $this->post([['518', 6000, 'A'], ['518', 4000, 'B']], $invoice);
        [$credit] = $this->post([['518', -3000, 'B']], $this->purchase($invoice));
        $source = $this->source();
        $this->grant($source, 10000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$own => 600000], $plan);
        self::assertSame([$this->ids([$own, $rest, $credit])], array_column($plan['pools'], 'members'));
        self::assertSame(199000, $this->confirmed($plan));
    }

    /**
     * Dobropis k části akce, kterou zdroj nehradí, sníží náklady akce, ne hrazenou část. J6 ho přesto potřebuje ve fondu s fakturou
     * a po potvrzení detail zdroje nesmí hlásit rozdíl. Dobropis z dalšího roku náklad roku faktury jen ohlásí.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['2025-09-01', 350000, 196500])]
    #[\PHPUnit\Framework\Attributes\TestWith(['2026-08-01', 500000, 195000])]
    public function testCreditNoteOutsideFundedPartOfAction(string $date, int $cents, int $base): void
    {
        $later = $date > '2026-06-30';
        if ($later) $this->pdo->prepare("INSERT INTO accounting_periods(supplier_id,fiscal_year,starts_on,ends_on) VALUES(?,2027,'2026-07-01','2027-06-30')")->execute([$this->supplier]);
        $invoice = $this->purchase();
        [$funded, $rest] = $this->post([['518', 5000, 'A'], ['518', 5000, 'A']], $invoice);
        [$note] = $this->post([['518', -3000, 'A']], $this->purchase($invoice), $date);
        $source = $this->partly([$funded], [$rest, $note], '50');
        $this->grant($source, 10000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$funded => $cents], $plan);
        self::assertSame($later ? [] : [$this->ids([$funded, $rest, $note])], array_column($plan['pools'], 'members'));
        self::assertSame($later ? [['later_correction', -300000]] : [], array_map(static fn (array $notice): array => [$notice['code'], $notice['cents']],
            array_values(array_filter($plan['sources'][0]['notices'], static fn (array $notice): bool => $notice['code'] === 'later_correction'))));
        self::assertSame($base, $this->confirmed($plan));
        $this->assertTaken($source, $cents);
    }

    /** Tentýž dobropis bez vazby: náhled na něj upozorní, fond s nehrazeným nákladem založí účetní a J6 pak převzetí přijme. */
    public function testUnlinkedCreditNoteOutsideFundedPartOfAction(): void
    {
        [$funded] = $this->post([['518', 5000, 'A']], $this->purchase());
        [$rest] = $this->post([['518', 5000, 'A']], $this->purchase());
        [$note] = $this->post([['518', -3000, 'A']], $this->purchase(null, true));
        $source = $this->partly([$funded], [$rest, $note], '50');
        $this->grant($source, 10000);
        $this->plan([$source]);
        foreach ([[], ['pools' => [$source]]] as $choices) {
            $plan = $this->compute([$source], $choices);
            $this->assertLinks([$funded => 350000], $plan);
            self::assertSame([1, [], [], [$note]], [$plan['corrections']['count'], $plan['pools'], $plan['sources'][0]['unlinked'], $plan['sources'][0]['outside']]);
        }
        $this->enterPool('expense|line:' . $rest, $this->ids([$rest, $note]));
        $plan = $this->compute([$source]);
        self::assertSame([0, [], []], [$plan['corrections']['count'], $plan['pools'], $plan['sources'][0]['outside']]);
        $this->ok($this->takeover($plan));
        self::assertSame(196500, $this->confirmDraft());
        $this->assertTaken($source, 350000);
    }

    /** Fond, který účetní takovému dobropisu založil, převzetí hrazené části nemění, ani když na něj čerpá moc jiný zdroj. */
    #[\PHPUnit\Framework\Attributes\TestWith([2000])]
    #[\PHPUnit\Framework\Attributes\TestWith([5000])]
    public function testPoolOfCreditNoteOutsideFundedPartStays(int $received): void
    {
        [$funded] = $this->post([['518', 5000, 'A']], $this->purchase());
        [$rest] = $this->post([['518', 5000, 'A']], $this->purchase());
        [$note] = $this->post([['518', -3000, 'A']], $this->purchase(null, true));
        $source = $this->partly([$funded], [$rest, $note], null);
        $this->grant($source, $received);
        $other = $this->grant($source, 4000, assign: false);
        $this->plan([$source]);
        $this->enterPool('expense|line:' . $rest, $this->ids([$rest, $note]));
        $this->patch('funding-links', [['source_id' => 'line:' . $other, 'cost_id' => 'line:' . $rest, 'payload' => ['amount_cents' => 400000, 'evidence' => 'Synthetic grant use']]]);
        foreach ([[], ['pools' => [$source]]] as $choices) {
            $plan = $this->compute([$source], $choices);
            $this->assertLinks([$funded => $received * 100], $plan);
            self::assertSame([[], []], [$plan['pools'], $plan['sources'][0]['outside']]);
        }
    }

    /** Dobropis k hrazené a k nehrazené části, i v jiné činnosti: fond hrazené části se doplňuje dál, druhý dobropis ho nezastaví. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testCreditNotesOfBothPartsKeepTheirPools(bool $activity): void
    {
        [$first] = $this->post([['518', 5000, 'A']], $this->purchase());
        [$second] = $this->post([['518', 5000, 'A']], $this->purchase());
        [$own] = $this->post([['518', -1000, 'A']], $this->purchase(null, true));
        [$rest] = $this->post([['518', 5000, 'A']], $this->purchase());
        [$note] = $this->post([['518', -3000, 'A']], $this->purchase(null, true));
        if ($activity) {
            $this->moveToSecondActivity($rest);
            $this->pdo->prepare('UPDATE journal_entry_line_dimensions d JOIN journal_entry_line_dimensions r ON r.dimension_type_id=d.dimension_type_id AND r.line_id=? SET d.dimension_value_id=r.dimension_value_id WHERE d.line_id=? AND d.dimension_type_id=?')
                ->execute([$rest, $note, $this->property('catalog')['activity_kind']['id']]);
        }
        $source = $this->partly([$first, $second, $own], [$rest, $note], null);
        $this->grant($source, 20000);
        $this->plan([$source]);
        $joined = ['pools' => [$source]];
        $pool = [$this->ids([$first, $second, $own])];
        $plan = $this->compute([$source], $joined);
        $this->assertLinks([$first => 450000, $second => 450000], $plan);
        self::assertSame([$pool, false, [$note]], [array_column($plan['pools'], 'members'), $plan['sources'][0]['unpooled'], $plan['sources'][0]['outside']]);
        $this->enterPool('expense|line:' . $first, $this->ids([$first, $own]));
        $this->enterPool('expense|line:' . $rest, $this->ids([$rest, $note]));
        foreach ([[], $joined] as $choices) {
            $plan = $this->compute([$source], $choices);
            $this->assertLinks([$first => 450000, $second => 450000], $plan);
            self::assertSame([$pool, []], [array_column($plan['pools'], 'members'), $plan['sources'][0]['outside']]);
        }
    }

    /** Dobropis rozdělený mezi hrazenou a nehrazenou část: fond jen s hrazeným nákladem nestačí a zdroj se zastaví, fond účetní i s nehrazeným projde. */
    public function testSplitCreditNoteNeedsPoolOfAccountant(): void
    {
        [$funded] = $this->post([['518', 5000, 'A']], $this->purchase());
        [$rest] = $this->post([['518', 5000, 'A']], $this->purchase());
        [$note] = $this->post([['518', -4000, 'A']], $this->purchase(null, true));
        $source = $this->partly([$funded], [$rest], null, [$note]);
        $this->grant($source, 10000);
        $this->plan([$source]);
        self::assertSame([['pool_overcovered', null]], $this->blocks($this->compute([$source], ['pools' => [$source]])));
        $this->enterPool('expense|line:' . $funded, $this->ids([$funded, $rest, $note]));
        $plan = $this->compute([$source]);
        $this->assertLinks([$funded => 300000], $plan);
        self::assertSame([], $plan['pools']);
        $this->ok($this->takeover($plan));
        $this->confirmDraft();
        $this->assertTaken($source, 300000);
    }

    /** Dobropis vyšší než nehrazená část: Granty hrazenou část nesnižují, doklad ale tolik nákladů nemá a J6 čerpání nepřijme. */
    public function testCreditNoteAboveUnfundedPartStopsSource(): void
    {
        $invoice = $this->purchase();
        [$funded, $rest] = $this->post([['518', 5000, 'A'], ['518', 1000, 'A']], $invoice);
        [$note] = $this->post([['518', -3000, 'A']], $this->purchase($invoice));
        $source = $this->partly([$funded], [$rest, $note], null);
        $this->grant($source, 10000);
        $plan = $this->plan([$source]);
        self::assertSame('blocked', $plan['sources'][0]['state']);
        self::assertContains('document_overcovered', array_column($plan['sources'][0]['blocks'], 'reason'));
        self::assertSame([[], []], [$plan['sources'][0]['links'], $plan['pools']]);
    }

    /** Analytika s písmenem: účty zdroje i položky rozpočtu ji poznají bez ohledu na velikost písmen a převzetí s nimi souhlasí. */
    public function testAnalyticAccountIgnoresCase(): void
    {
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,'518.A1','Synthetic analytic','expense')")->execute([$this->supplier]);
        [$first] = $this->post([['518.A1', 10000, 'A']], $this->purchase());
        $this->post([['518', 9000, 'A']], $this->purchase());
        $source = $this->source(['account_prefixes' => ['518.a'], 'budget_items' => [['title' => 'Synthetic material', 'account_prefixes' => ['518.a'], 'limit_cents' => 600000, 'limit_percent' => null]]]);
        $this->grant($source, 30000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$first => 600000], $plan);
        $this->confirmed($plan);
        $this->assertTaken($source, 600000);
        self::assertSame(['518.A1'], $this->work()->prefill($this->supplier, $this->period, $source)['account_codes']);
    }

    /** Po potvrzení detail zdroje ukáže převzatou částku bez rozdílu. */
    private function assertTaken(int $source, int $cents): void
    {
        $assessed = $this->work()->detail($this->supplier, $this->period, $source)['assessed'];
        self::assertSame(['same', $cents, $cents], [$assessed['state'], $assessed['cents'], $assessed['expected_cents']]);
    }

    /** Zdroj hradí jen část akce A. @param list<int> $funded řádky hrazené části @param list<int> $rest ostatní řádky akce @param list<int> $split řádky půl na půl */
    private function partly(array $funded, array $rest, ?string $percent, array $split = []): int
    {
        $this->pdo->prepare("INSERT INTO dimension_types(supplier_id,code,name) VALUES(?,'syn_cast','Synthetic part')")->execute([$this->supplier]);
        $type = (int) $this->pdo->lastInsertId();
        foreach (['S' => $funded, 'T' => $rest] as $code => $lines) {
            $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')->execute([$type, $this->supplier, $code, 'Synthetic ' . $code]);
            $parts[$code] = (int) $this->pdo->lastInsertId();
            foreach ($lines as $line) $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")
                ->execute([$this->supplier, $line, $type, $parts[$code]]);
        }
        foreach ($split as $line) foreach ($parts as $part) $this->pdo->prepare("INSERT INTO journal_entry_line_dimension_splits(supplier_id,line_id,dimension_type_id,dimension_value_id,share,assignment_origin) VALUES(?,?,?,?,'0.5','explicit')")
            ->execute([$this->supplier, $line, $type, $part]);
        return $this->source(['conditions' => ['action' => [['type_id' => $this->action['type'], 'value_id' => $this->action['A']]], 'funded' => [['type_id' => $type, 'value_id' => $parts['S']]]], 'max_share_percent' => $percent]);
    }

    /** Příklad 7: dobropis bez dimenze čeká v Grantech k dořešení, převzít se nedá nic. */
    public function testUnresolvedCreditNoteStopsSource(): void
    {
        $invoice = $this->purchase();
        $this->post([['518', 10000, 'A']], $invoice);
        $this->post([['518', -4000]], $this->purchase($invoice));
        $source = $this->source();
        $this->grant($source, 20000);
        $plan = $this->plan([$source]);
        self::assertSame([['work', 'unresolved_correction']], $this->blocks($plan));
        self::assertSame([[], []], [$plan['sources'][0]['links'], $plan['pools']]);
    }

    /** Příklad 8: dobropis bez vazby na fakturu sníží všechny náklady zdroje. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testUnlinkedCreditNoteLowersAllCosts(bool $document): void
    {
        [$first] = $this->post([['518', 10000, 'A']], $this->purchase());
        [$second] = $this->post([['518', 20000, 'A']], $this->purchase());
        $this->post([['518', -4000, 'A']], $document ? $this->purchase(null, true) : null);
        $source = $this->source();
        $this->grant($source, 50000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$first => 866667, $second => 1733333], $plan);
        self::assertSame([1, [], true], [$plan['corrections']['count'], $plan['pools'], $plan['sources'][0]['unpooled']]);
        $plan = $this->compute([$source], ['pools' => [$source]]);
        self::assertSame([0, 1, false], [$plan['corrections']['count'], count($plan['pools']), $plan['sources'][0]['unpooled']]);
        self::assertSame(200000, $this->confirmed($plan, ['pools' => [$source]]));
    }

    /** Dobropis bez vazby sníží jen svou položku rozpočtu, stejně jako v Grantech; záporná položka nedostane nic. */
    #[\PHPUnit\Framework\Attributes\TestWith([4000, 46000, [971429, 728571, 2900000]])]
    #[\PHPUnit\Framework\Attributes\TestWith([24000, 26000, [0, 0, 2600000]])]
    public function testUnlinkedCreditNoteLowersItsBudgetItem(int $credit, int $eligible, array $cents): void
    {
        $costs = [];
        foreach ([['501', 12000], ['501', 9000], ['518', 29000]] as [$code, $amount]) $costs[] = $this->post([[$code, $amount, 'A']], $this->purchase())[0];
        $this->post([['501', -$credit, 'A']], $this->purchase(null, true));
        $source = $this->source(['budget_items' => [['title' => 'Synthetic material', 'account_prefixes' => ['501'], 'limit_cents' => 1800000, 'limit_percent' => null]]]);
        $this->grant($source, 60000);
        $this->plan([$source]);
        $plan = $this->compute([$source], $joined = ['pools' => [$source]]);
        self::assertSame([], $this->blocks($plan));
        $this->assertLinks(array_filter(array_combine($costs, $cents)), $plan);
        self::assertSame($eligible * 100, array_sum($cents));
        // Fond drží i náklady, na které po dobropisu nic nepřipadlo, jinak by jeho čistá částka na čerpání nestačila.
        self::assertSame([4, 0], [count($plan['pools'][0]['members']), $plan['corrections']['count']]);
        self::assertSame(200000, $this->confirmed($plan, $joined));
    }

    /** Dobropis s vazbou zaúčtovaný v jiné položce sníží svou fakturu, a podruhé už ne. */
    #[\PHPUnit\Framework\Attributes\TestWith([50000, 600000, 2000000, 200000])]
    #[\PHPUnit\Framework\Attributes\TestWith([15000, 346154, 1153846, 189000])]
    public function testLinkedCreditNoteInOtherBudgetItemCountsOnce(int $received, int $first, int $second, int $base): void
    {
        $invoice = $this->purchase();
        [$food] = $this->post([['501', 10000, 'A']], $invoice);
        $this->post([['518', -4000, 'A']], $this->purchase($invoice));
        [$service] = $this->post([['518', 20000, 'A']], $this->purchase());
        $source = $this->source(['budget_items' => [['title' => 'Synthetic material', 'account_prefixes' => ['501'], 'limit_cents' => 1800000, 'limit_percent' => null]]]);
        $this->grant($source, $received);
        $plan = $this->plan([$source]);
        self::assertSame([], $this->blocks($plan));
        $this->assertLinks([$food => $first, $service => $second], $plan);
        self::assertSame($base, $this->confirmed($plan));
    }

    /** Příklad 9: dobropis zaúčtovaný na jiném účtu sníží svou fakturu, ne ostatní náklady zdroje. */
    public function testCreditNoteOnOtherAccountLowersItsInvoice(): void
    {
        $invoice = $this->purchase();
        [$first] = $this->post([['518', 10000, 'A']], $invoice);
        [$credit] = $this->post([['501', -4000, 'A']], $this->purchase($invoice));
        [$second] = $this->post([['518', 20000, 'A']], $this->purchase());
        $source = $this->source();
        $this->grant($source, 50000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$first => 600000, $second => 2000000], $plan);
        self::assertSame([$this->ids([$first, $credit])], array_column($plan['pools'], 'members'));
        self::assertSame(200000, $this->confirmed($plan));
    }

    /** Příklad 10: náklad převzatý společnou alokací J6 v podkladech nemá, čerpání patří jeho cílům. */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testAllocatedCostIsFundedThroughTargets(bool $targetsDimensioned): void
    {
        [$cost] = $this->post([['518', 10000, 'A']], $this->purchase());
        $targets = $this->allocate($cost, $targetsDimensioned);
        $source = $this->source();
        $this->grant($source, 20000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$targets[0] => 600000, $targets[1] => 400000], $plan);
        self::assertSame(200000, $this->confirmed($plan));
    }

    /** Příklad 13: dva zdroje na jednom řádku. */
    public function testTwoSourcesShareOneRow(): void
    {
        [$cost] = $this->post([['518', 10000]], $this->purchase());
        $sources = [];
        foreach ([6000, 4000] as $amount) {
            $sources[] = $source = $this->source([], false);
            $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $cost, 'amount_cents' => $amount * 100]], $this->actor);
            $this->grant($source, $amount);
        }
        $plan = $this->plan($sources);
        self::assertSame([[600000], [400000]], array_map(static fn (array $source): array => array_column($source['links'], 'cents'), $plan['sources']));
        self::assertSame(200000, $this->confirmed($plan));
    }

    /** Příklad 15: po stornu a novém zaúčtování se čerpá na nový řádek. */
    public function testRepostedInvoiceFundsNewRow(): void
    {
        $invoice = $this->purchase();
        [$old] = $this->post([['518', 1000, 'A']], $invoice);
        $this->reverse($old);
        [$new] = $this->post([['518', 800, 'A']], $invoice);
        $source = $this->source();
        $this->grant($source, 2000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$new => 80000], $plan);
        self::assertSame(200000, $this->confirmed($plan));
    }

    /** Příklad 18: starší výnos přiřazený později nezmění kotvu, na které v konceptu stojí vazby. */
    public function testOlderIncomeKeepsAnchorOfDraft(): void
    {
        [$cost] = $this->post([['518', 10000, 'A']], $this->purchase());
        $source = $this->source();
        $income = $this->grant($source, 20000, '2025-10-01');
        $older = $this->grant($source, 5000, '2025-07-02', false);
        $first = $this->plan([$source]);
        $this->enter($first);
        $this->assign($source, $older);
        $plan = $this->compute([$source]);
        self::assertSame($income, $plan['sources'][0]['anchor']);
        self::assertSame([['line:' . $income . '|line:' . $cost, 'same', 1000000]], $this->states($plan));
        self::assertSame(['revenue|line:' . $income], array_column($plan['pools'], 'key'));
    }

    /** Příklad 11: uznatelnou část čerpání u částečně uznatelného nákladu převzetí nedoplní, jen řekne rozsah, který J6 přijme. */
    #[\PHPUnit\Framework\Attributes\TestWith([100000, 195000])]
    #[\PHPUnit\Framework\Attributes\TestWith([500000, 199000])]
    public function testPartiallyDeductibleCostWaitsForAccountant(int $deductible, int $base): void
    {
        [$source, $income, $cost] = $this->simple(5000);
        $plan = $this->plan([$source], [$cost => 600000]);
        self::assertSame(['decided' => true, 'min_cents' => 100000, 'max_cents' => 500000], $plan['sources'][0]['links'][0]['deductible']);
        $this->ok($this->takeover($plan));
        $link = ['source_id' => 'line:' . $income, 'cost_id' => 'line:' . $cost];
        $payload = $this->payload($income, $cost);
        self::assertSame(500000, $payload['amount_cents']);
        self::assertArrayNotHasKey('deductible_funded_cents', $payload);
        self::assertSame(422, $this->http('POST', $this->path() . '/preview', ['expected_revision' => $this->draft['revision_no']])[0]);
        $this->patch('funding-links', [$link + ['payload' => $payload + ['deductible_funded_cents' => $deductible]]]);
        self::assertSame($base, $this->confirmDraft());
    }

    /** Příklad 12: co na nákladu čerpal modul fondů, podruhé převzít nejde. */
    #[\PHPUnit\Framework\Attributes\TestWith([5000, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([3000, true])]
    public function testCapitalReleaseLimitsFreeCost(int $amount, bool $fits): void
    {
        [$source, , $cost] = $this->simple($amount);
        $this->release($cost, 7000);
        $plan = $this->plan([$source]);
        if ($fits) {
            $this->assertLinks([$cost => 300000], $plan);
            return;
        }
        self::assertSame([['line_id' => $cost, 'reason' => 'line_overcovered', 'cents' => 500000, 'free_cents' => 300000]], $plan['sources'][0]['blocks']);
        self::assertSame(['revision' => $this->draft['revision_no'], 'written' => 0, 'removed' => 0, 'pools' => 0], $this->ok($this->takeover($plan)));
    }

    /** Příklad 14: ruční částka se klade na řádky, které nečerpá jiný zdroj, i když ten nečerpá celý svůj řádek. */
    public function testManualAmountUsesFreeRow(): void
    {
        [$first, $second] = $this->post([['518', 500, 'A'], ['518', 500]], $this->purchase());
        $source = $this->source();
        $this->grant($source, 400);
        $manual = $this->source(['conditions' => ['action' => [['type_id' => $this->action['type'], 'value_id' => $this->action['B']]], 'funded' => []]]);
        $this->work()->saveException($this->supplier, $this->period, $manual, ['line_id' => $first, 'unresolved_cents' => 0, 'seen_net_cents' => 100000, 'seen_claimed_cents' => 0, 'seen_action_cents' => 0,
            'amount_cents' => 50000, 'action_cents' => null, 'reason' => 'Synthetic reason', 'expected_version' => null], $this->actor);
        $this->grant($manual, 500);
        $this->assertLinks([$second => 50000], $this->plan([$manual]));
        $this->assertLinks([$first => 40000, $second => 50000], $this->compute([$source, $manual]));
    }

    /** Příklad 16: nižší částka v konceptu zůstane, dokud si účetní čerpání nevyžádá. */
    public function testLowerDraftAmountStaysUntilRequested(): void
    {
        [$source, $lines] = $this->example(30000, '56.25');
        $this->grant($source, 60000);
        $plan = $this->plan([$source]);
        self::assertSame(4500000, array_sum($this->links($plan)));
        $this->ok($this->takeover($plan));
        $this->share($source, '60');
        $plan = $this->compute([$source]);
        self::assertSame(array_fill(0, 4, 'lower'), array_column($this->states($plan), 1));
        $revision = $this->draft['revision_no'];
        self::assertSame(['revision' => $revision, 'written' => 0, 'removed' => 0, 'pools' => 0], $this->ok($this->takeover($plan)));
        $choices = ['sources' => [$source => 'use']];
        self::assertSame(['revision' => $revision + 1, 'written' => 4, 'removed' => 0, 'pools' => 0], $this->ok($this->takeover($this->compute([$source], $choices), $choices)));
        $plan = $this->compute([$source]);
        $this->assertLinks(array_combine($lines, [1028571, 771429, 2000000, 900000]), $plan);
        // Původní částka v Grantech před rozdělením uznatelné dotace.
        self::assertSame([1200000, 900000, 2000000, 900000], array_column($plan['sources'][0]['links'], 'claimed_cents'));
        self::assertSame(array_fill(0, 4, 'same'), array_column($this->states($plan), 1));
    }

    /** Příklad 17: o vyšší částce v konceptu rozhodne účetní, bez volby se nezapíše nic. */
    #[\PHPUnit\Framework\Attributes\TestWith(['use', 1028571])]
    #[\PHPUnit\Framework\Attributes\TestWith(['keep', 1100000])]
    public function testHigherDraftAmountNeedsChoice(string $choice, int $expected): void
    {
        [$source, $lines] = $this->example(30000);
        $income = $this->grant($source, 60000);
        $this->plan([$source]);
        $this->enterLinks($income, [$lines[0] => 1100000, $lines[1] => 700000]);
        $before = $this->stored();
        $plan = $this->compute([$source]);
        self::assertSame(['higher', 'lower', 'new', 'new'], array_column($this->states($plan), 1));
        $this->assertRefused([422, 'nonprofit_tax_funding_takeover_choice'], $this->takeover($plan));
        self::assertSame($before, $this->stored());
        $choices = ['links' => ['line:' . $income . '|line:' . $lines[0] => $choice]];
        $plan = $this->compute([$source], $choices);
        $total = $expected + 700000 + 2000000 + 900000;
        self::assertSame([4700000, $total, 6000000 - $total], [$plan['sources'][0]['eligible_cents'], $plan['sources'][0]['final_cents'], $plan['sources'][0]['unused_cents']]);
        $this->ok($this->takeover($plan, $choices));
        self::assertSame([$expected, 700000, 2000000, 900000], array_map(fn (int $line): int => $this->payload($income, $line)['amount_cents'], $lines));
    }

    /** Vazba, kterou čerpání už nezná: bez volby zápis odmítne, Použít ji odebere. Ponechaná se počítá do částky zdroje. */
    public function testLinkMissingInDrawdownNeedsChoice(): void
    {
        [$other] = $this->post([['518', 9000]], $this->purchase());
        [$source, $income, $cost] = $this->simple(10000);
        $this->plan([$source]);
        $this->enterLinks($income, [$other => 300000]);
        $plan = $this->compute([$source]);
        self::assertSame([['line:' . $income . '|line:' . $other, 'gone', 300000], ['line:' . $income . '|line:' . $cost, 'new', null]], $this->states($plan));
        $this->assertRefused([422, 'nonprofit_tax_funding_takeover_choice'], $this->takeover($plan));
        $kept = $this->compute([$source], ['sources' => [$source => 'keep']]);
        self::assertSame([['reason' => 'source_exceeded', 'cents' => 1300000, 'free_cents' => 1000000]], $kept['sources'][0]['blocks']);
        $choices = ['sources' => [$source => 'use']];
        $result = $this->ok($this->takeover($this->compute([$source], $choices), $choices));
        self::assertSame([1, 1], [$result['written'], $result['removed']]);
        self::assertSame(['line:' . $income . '|line:' . $cost => 1000000], $this->stored()['links']);
    }

    /** Uznatelná část platila pro původní částku vazby; s novou částkou zmizí, u shodné zůstane. */
    #[\PHPUnit\Framework\Attributes\TestWith([400000, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([500000, true])]
    public function testChangedAmountClearsDeductiblePart(int $drafted, bool $kept): void
    {
        [$source, $income, $cost] = $this->simple(5000);
        $this->plan([$source], [$cost => 600000]);
        $this->patch('funding-links', [['source_id' => 'line:' . $income, 'cost_id' => 'line:' . $cost, 'payload' => ['amount_cents' => $drafted, 'deductible_funded_cents' => 200000, 'evidence' => 'Synthetic grant use']]]);
        $choices = ['sources' => [$source => 'use']];
        $plan = $this->compute([$source], $choices);
        self::assertSame($kept, $plan['sources'][0]['links'][0]['deductible'] === null, 'Vyplněnou uznatelnou část náhled doplnit nežádá.');
        $this->ok($this->takeover($plan, $choices));
        $payload = $this->payload($income, $cost);
        self::assertSame([500000, $kept ? 200000 : null], [$payload['amount_cents'], $payload['deductible_funded_cents'] ?? null]);
    }

    /** Příklad 19: oprava nákladu mimo zdroj zastaví v J6 každé financování, proto ji náhled vypíše; její úplné storno ne. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testUnpooledCorrectionIsListed(bool $reversed): void
    {
        [$correction] = $this->post([['518', -500]]);
        if ($reversed) $this->reverse($correction);
        [$source, , $cost] = $this->simple(10000);
        $plan = $this->plan([$source]);
        $this->assertLinks([$cost => 1000000], $plan);
        self::assertSame($reversed ? ['count' => 0, 'rows' => []] : ['count' => 1, 'rows' => [['source_id' => 'line:' . $correction, 'kind' => 'expense', 'account_code' => '518', 'cents' => -50000]]], $plan['corrections']);
        if ($reversed) self::assertSame(200000, $this->confirmed($plan));
    }

    /** Příklad 20: změna po náhledu zápis odmítne a koncept nechá beze změny. */
    #[\PHPUnit\Framework\Attributes\TestWith(['journal', 'nonprofit_tax_draft_source_stale'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['module', 'nonprofit_tax_draft_source_stale'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['source', 'nonprofit_tax_funding_takeover_changed'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['same_amount', 'nonprofit_tax_funding_takeover_changed'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['choice', 'nonprofit_tax_funding_takeover_changed'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['draft', 'nonprofit_tax_draft_changed'])]
    public function testChangeAfterPlanIsRefused(string $change, string $code): void
    {
        [$source, $lines] = $this->example(30000);
        $this->grant($source, 60000);
        $plan = $this->plan([$source]);
        $revision = $this->draft['revision_no'];
        match ($change) {
            'journal' => $this->post([['518', 100, 'A']]),
            'module' => $this->release($lines[2], 1000),
            'source' => $this->share($source, '50'),
            'same_amount' => $this->share($source, '70'),
            'draft' => $this->patch('activities', [['activity_kind_id' => (string) $this->property('kind'), 'payload' => ['evidence' => 'Synthetic change']]]),
            'choice' => null,
        };
        $before = [$this->stored(), $this->revision()];
        $this->assertRefused([409, $code], $this->takeover($plan, $change === 'choice' ? ['sources' => [$source => 'use']] : [], $revision));
        self::assertSame($before, [$this->stored(), $this->revision()]);
    }

    /** Ve společném fondu dvou zdrojů nejde poznat, čí vazba je: zdroj mimo výběr by se smazal a vazby na tentýž náklad přepsaly. */
    public function testPoolSharedByTwoSourcesIsStopped(): void
    {
        [$cost] = $this->post([['518', 10000]], $this->purchase());
        $sources = $incomes = [];
        foreach ([6000, 4000] as $amount) {
            $sources[] = $source = $this->source([], false);
            $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $cost, 'amount_cents' => $amount * 100]], $this->actor);
            $incomes[] = $this->grant($source, $amount);
        }
        self::assertSame([], $this->blocks($this->plan($sources)));
        $this->enterPool('revenue|line:' . $incomes[0], $this->ids($incomes));
        $this->enterLinks($incomes[0], [$cost => 600000]);
        $before = $this->stored();
        $choices = ['sources' => [$sources[1] => 'use']];
        $plan = $this->compute([$sources[1]], $choices);
        self::assertSame([['incomes_shared', null]], $this->blocks($plan));
        $this->ok($this->takeover($plan, $choices));
        self::assertSame($before, $this->stored());
        self::assertSame([['incomes_shared', null], ['incomes_shared', null]], $this->blocks($this->compute($sources)));
    }

    /** Zastavený zdroj nechá v konceptu původní částku; ostatním zdrojům ubírá ona, ne nižší čerpání. */
    public function testStoppedSourceKeepsItsDraftAmountInCoverage(): void
    {
        [$shared] = $this->post([['518', 10000, 'A']], $this->purchase());
        [$covered] = $this->post([['518', 10000, 'A']], $this->purchase());
        $this->release($covered, 7000);
        $first = $this->source();
        $this->work()->saveException($this->supplier, $this->period, $first, ['line_id' => $shared, 'unresolved_cents' => 0, 'seen_net_cents' => 1000000, 'seen_claimed_cents' => 1000000, 'seen_action_cents' => 1000000,
            'amount_cents' => 500000, 'action_cents' => null, 'reason' => 'Synthetic reason', 'expected_version' => null], $this->actor);
        $income = $this->grant($first, 15000);
        $second = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $second, [['line_id' => $shared, 'amount_cents' => 400000]], $this->actor);
        $this->grant($second, 4000);
        $this->plan([$first, $second]);
        $this->enterLinks($income, [$shared => 900000]);
        $plan = $this->compute([$first, $second], ['sources' => [$first => 'use']]);
        self::assertSame([['line_overcovered', null]], $this->blocks($plan));
        self::assertSame([['key' => 'line:' . $shared, 'cents' => 400000, 'free_cents' => 100000, 'reason' => 'line_overcovered']], $plan['sources'][1]['skipped']);
        self::assertSame([], $plan['sources'][1]['links']);
    }

    /** Vynechaná vazba uvolní přijatou částku ostatním; zůstává-li v konceptu, z přijaté částky naopak ubírá. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testSkippedLinkChangesShareOfOthers(bool $drafted): void
    {
        [$free] = $this->post([['518', 30000]], $this->purchase());
        [$covered] = $this->post([['518', 30000]], $this->purchase());
        $this->release($covered, 30000);
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $free, 'amount_cents' => 3000000], ['line_id' => $covered, 'amount_cents' => 3000000]], $this->actor);
        $income = $this->grant($source, 30000);
        $plan = $this->plan([$source]);
        if (!$drafted) {
            $this->assertLinks([$free => 3000000], $plan);
            return;
        }
        $this->enterLinks($income, [$covered => 2000000]);
        self::assertSame([['reason' => 'skipped_exceeded', 'cents' => 5000000, 'free_cents' => 3000000, 'costs' => ['line:' . $covered]]], $this->compute([$source])['sources'][0]['blocks']);
    }

    /** Vazba ke kontrole čerpání nezmizela: v konceptu zůstane i s volbou Použít čerpání pro celý zdroj. */
    public function testReviewedLinkStaysInDraft(): void
    {
        [$first] = $this->post([['518', 20000]], $this->purchase());
        [$second] = $this->post([['501', 20000]], $this->purchase());
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $first, 'amount_cents' => 2000000], ['line_id' => $second, 'amount_cents' => 1000000]], $this->actor);
        $this->work()->update($this->supplier, $this->period, $source, $this->input(['account_prefixes' => ['518']], false), $this->work()->detail($this->supplier, $this->period, $source, costs: false)['source']['row_version'], 'Synthetic change', $this->actor);
        $income = $this->grant($source, 50000);
        $this->plan([$source]);
        $this->enterLinks($income, [$second => 1000000]);
        $choices = ['sources' => [$source => 'use']];
        $plan = $this->compute([$source], $choices);
        self::assertSame([3000000, 2000000], [$plan['sources'][0]['final_cents'], $plan['sources'][0]['unused_cents']], 'Ponechaná vazba z výnosu ubírá také.');
        $this->ok($this->takeover($plan, $choices));
        self::assertEqualsCanonicalizing(['line:' . $income . '|line:' . $first => 2000000, 'line:' . $income . '|line:' . $second => 1000000], $this->stored()['links']);
    }

    /** Zdroj jen s výnosem a vratkou dostane fond i s dokladem, jinak by vratka zastavila financování celého konceptu. */
    public function testPoolWithoutCostsHasEvidence(): void
    {
        $source = $this->source();
        $income = $this->grant($source, 60000);
        $this->grant($source, -13000);
        $this->ok($this->takeover($this->plan([$source])));
        $payload = json_decode((string) $this->pdo->query("SELECT payload_json FROM nonprofit_tax_draft_funding_pools WHERE draft_id={$this->draft['id']} AND anchor='line:{$income}'")->fetchColumn(), true);
        self::assertStringStartsWith('Průběžné čerpání: Synthetic grant, smlouva SYN-1, stav k ', $payload['evidence']);
    }

    /** Rozdělení opravy na řádky faktury je návrh programu: mění-li základ daně, náhled to řekne, i když dotace stačí na všechno. */
    #[\PHPUnit\Framework\Attributes\TestWith([500000, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([1000000, false])]
    public function testSplitOfCorrectionTellsItAffectsTaxBase(int $deductible, bool $affects): void
    {
        $invoice = $this->purchase();
        [, $second] = $this->post([['518', 10000, 'A'], ['518', 10000, 'A']], $invoice);
        $this->post([['518', -4000, 'A']], $this->purchase($invoice));
        $source = $this->source();
        $this->grant($source, 50000);
        $plan = $this->plan([$source], [$second => $deductible]);
        self::assertSame([[], 1600000, $affects], [$this->blocks($plan), $plan['sources'][0]['cents'], $plan['sources'][0]['affects_base']]);
    }

    /** Kotvou je výnos, na kterém stojí potvrzené posouzení, i když je v novém konceptu starší. */
    public function testConfirmedIncomeIsAnchor(): void
    {
        [$cost] = $this->post([['518', 10000, 'A']], $this->purchase());
        $source = $this->source();
        $later = $this->grant($source, 20000, '2025-10-01');
        $older = $this->grant($source, 5000, '2025-07-02', false);
        $this->confirmed($this->plan([$source]));
        $this->assign($source, $older);
        $this->plan([$source]);
        // Nový koncept přebírá vazby potvrzeného posouzení, samy by kotvu držely.
        $this->patch('funding-links', [], [['source_id' => 'line:' . $later, 'cost_id' => 'line:' . $cost]]);
        self::assertSame(['pools' => [], 'links' => []], $this->stored());
        $plan = $this->compute([$source]);
        self::assertSame($later, $plan['sources'][0]['anchor']);
        $this->assertLinks([$cost => 1000000], $plan);
    }

    /** Náhodné faktury s dobropisy: součet vazeb je na haléř částka zdroje a J6 převzetí přijme. */
    public function testRandomCorrectedInvoicesAreAccepted(): void
    {
        mt_srand(403);
        $net = 0;
        for ($i = 0; $i < 8; $i++) {
            $invoice = $this->purchase();
            $rows = [];
            for ($n = mt_rand(1, 3); $n > 0; $n--) $rows[] = [mt_rand(0, 1) ? '518' : '501', mt_rand(1000, 9000), 'A'];
            $this->post($rows, $invoice);
            $net += $total = array_sum(array_column($rows, 1));
            if (mt_rand(0, 2) === 0) continue;
            $credit = mt_rand(1, intdiv($total, 2));
            $this->post([[$rows[0][0], -$credit, 'A']], $this->purchase($invoice));
            $net -= $credit;
        }
        $source = $this->source();
        $received = intdiv($net * 2, 3);
        $this->grant($source, $received);
        $plan = $this->plan([$source]);
        self::assertSame($received * 100, array_sum($this->links($plan)));
        self::assertSame(200000 - $net + $received, $this->confirmed($plan));
    }

    /** Faktura s dobropisem jen na výnosovém účtu nemá v J6 fond, do kterého by šla; oprávněný protějšek je dobropis na 518. */
    public function testCreditNoteOnRevenueAccountStopsSource(): void
    {
        $invoice = $this->purchase();
        [$cost] = $this->post([['518', 10000, 'A']], $invoice);
        $this->post([['648', 1000]], $this->purchase($invoice));
        $source = $this->source();
        $this->grant($source, 20000);
        $plan = $this->plan([$source]);
        self::assertSame([['line_id' => $cost, 'reason' => 'cost_blocked', 'code' => 'without_cost']], $plan['sources'][0]['blocks']);
        self::assertSame([[], []], [$plan['sources'][0]['links'], $plan['pools']]);
    }

    /** Ruční částka pokladního dokladu po stornu a novém zaúčtování patří novému zápisu. */
    public function testManualAmountFollowsRepostedDocument(): void
    {
        [$old] = $this->post([['518', 1000, 'A']], 5000001, type: 'cash');
        $this->reverse($old);
        [$new] = $this->post([['518', 800, 'A']], 5000001, '2025-09-02', 'cash');
        $source = $this->source();
        $this->work()->saveException($this->supplier, $this->period, $source, ['line_id' => $new, 'unresolved_cents' => 0, 'seen_net_cents' => 80000, 'seen_claimed_cents' => 80000, 'seen_action_cents' => 80000,
            'amount_cents' => 50000, 'action_cents' => null, 'reason' => 'Synthetic reason', 'expected_version' => null], $this->actor);
        $this->grant($source, 2000);
        $this->assertLinks([$new => 50000], $this->plan([$source]));
    }

    /**
     * Zápis čeká na rozpracovanou změnu v Grantech z druhého spojení a po jejím potvrzení starý náhled odmítne. Běží ve vlastní kopii
     * databáze: potvrzená data J6 už smazat nejdou.
     */
    public function testWriteWaitsForChangeInGrants(): void
    {
        $this->pdo->rollBack();
        $source = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $schema = 'myucto_j6_takeover_' . bin2hex(random_bytes(5)) . '_test';
        $environment = [getenv('MYINVOICE_DB_NAME'), $_ENV['MYINVOICE_DB_NAME'] ?? null, $_SERVER['MYINVOICE_DB_NAME'] ?? null];
        // Kopírování přepíná spojení na novou databázi, sdílené spojení testů proto použít nesmí.
        $config = $this->property('container')->get(Config::class);
        $server = new PDO('mysql:host=' . $config->get('db.host') . ';port=' . $config->get('db.port', 3306) . ';charset=utf8mb4', $config->get('db.user'), $config->get('db.pass', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $cloner = new DatabaseCloner($server);
        $original = [$this->fixture, $this->pdo];
        $writer = null;
        try {
            $plan = $cloner->plan($source);
            $cloner->copyTables($plan, $schema, static function (): void {});
            $cloner->finalize($plan, $schema);
            putenv('MYINVOICE_DB_NAME=' . $schema);
            $_ENV['MYINVOICE_DB_NAME'] = $_SERVER['MYINVOICE_DB_NAME'] = $schema;
            [$other, $writer] = Connection::withoutSharedTestConnection(function (): array {
                $this->setUp();
                $other = \MyInvoice\Bootstrap::buildContainer();
                return [$other, $other->get(Connection::class)->pdo()];
            });
            self::assertSame([$schema, $schema], [$this->pdo->query('SELECT DATABASE()')->fetchColumn(), $writer->query('SELECT DATABASE()')->fetchColumn()]);
            self::assertNotSame($this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn(), $writer->query('SELECT CONNECTION_ID()')->fetchColumn());

            [$source] = $this->example(30000);
            $this->grant($source, 60000);
            $plan = $this->plan([$source]);
            $before = [$this->stored(), $this->revision()];
            $this->pdo->commit();
            $writer->beginTransaction();
            $this->share($source, '50', $other->get(FundingWorkService::class));
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
            try {
                $this->takeover($plan);
                self::fail('Zápis musí čekat na zámek období.');
            } catch (\PDOException $e) {
                self::assertTrue(TransactionFailure::lockConflict($e), $e->getMessage());
            }
            self::assertSame($before, [$this->stored(), $this->revision()]);
            $writer->commit();
            $this->assertRefused([409, 'nonprofit_tax_funding_takeover_changed'], $this->takeover($plan));
            self::assertSame($before, [$this->stored(), $this->revision()]);
        } finally {
            if ($writer?->inTransaction()) $writer->rollBack();
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            [$this->fixture, $this->pdo] = $original;
            putenv($environment[0] === false ? 'MYINVOICE_DB_NAME' : 'MYINVOICE_DB_NAME=' . $environment[0]);
            foreach ([1 => &$_ENV, 2 => &$_SERVER] as $index => &$values) {
                if ($environment[$index] === null) unset($values['MYINVOICE_DB_NAME']);
                else $values['MYINVOICE_DB_NAME'] = $environment[$index];
            }
            unset($values);
            DatabaseCloner::dropDatabase($server, $schema);
        }
    }

    /** Zdroje s ruční částkou nesmí přidávat dotaz za každý z nich. */
    public function testQueriesDoNotGrowWithSources(): void
    {
        $sources = [];
        while (count($sources) < 20) {
            [$cost] = $this->post([['518', 1000]], $this->purchase());
            $sources[] = $source = $this->source(['conditions' => ['action' => [['type_id' => $this->action['type'], 'value_id' => $this->action['B']]], 'funded' => []]]);
            $this->work()->saveException($this->supplier, $this->period, $source, ['line_id' => $cost, 'unresolved_cents' => 0, 'seen_net_cents' => 100000, 'seen_claimed_cents' => 0, 'seen_action_cents' => 0,
                'amount_cents' => 50000, 'action_cents' => null, 'reason' => 'Synthetic reason', 'expected_version' => null], $this->actor);
            $this->grant($source, 500);
        }
        $this->plan($sources);
        $counts = [];
        foreach ([2, 20] as $size) {
            $before = $this->questions();
            self::assertSame(array_fill(0, $size, 'ready'), array_column($this->compute(array_slice($sources, 0, $size))['sources'], 'state'));
            $counts[] = $this->questions() - $before;
        }
        self::assertLessThanOrEqual($counts[0] + 10, $counts[1]);
    }

    /** Vazba ke kontrole na náklad ze společné alokace stojí v konceptu na cílech alokace; ani tam nezmizela. */
    public function testReviewedLinkOfAllocatedCostStaysInDraft(): void
    {
        [$first] = $this->post([['501', 20000]], $this->purchase());
        [$allocated] = $this->post([['518', 10000]], $this->purchase());
        $targets = $this->allocate($allocated, false);
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $first, 'amount_cents' => 2000000], ['line_id' => $allocated, 'amount_cents' => 1000000]], $this->actor);
        $income = $this->grant($source, 50000);
        $links = [$first => 2000000, $targets[0] => 600000, $targets[1] => 400000];
        $plan = $this->plan([$source]);
        $this->assertLinks($links, $plan);
        $this->ok($this->takeover($plan));
        $before = $this->stored();
        $this->work()->update($this->supplier, $this->period, $source, $this->input(['account_prefixes' => ['501']], false), $this->work()->detail($this->supplier, $this->period, $source, costs: false)['source']['row_version'], 'Synthetic change', $this->actor);
        $choices = ['sources' => [$source => 'use']];
        $plan = $this->compute([$source], $choices);
        self::assertSame([['line:' . $income . '|line:' . $first, 'same', 2000000]], $this->states($plan));
        $this->ok($this->takeover($plan, $choices));
        self::assertSame($before, $this->stored());
    }

    /** Část nákladu přiřazenou v Grantech dělí mezi cíle společné alokace program; celý náklad dělit nemusí. */
    #[\PHPUnit\Framework\Attributes\TestWith([500000, 0, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([500000, 400000, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([1000000, 0, false])]
    public function testSplitOfAllocatedLinkTellsItAffectsTaxBase(int $assigned, int $deductible, bool $affects): void
    {
        [$allocated] = $this->post([['518', 10000]], $this->purchase());
        $targets = $this->allocate($allocated, false);
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $allocated, 'amount_cents' => $assigned]], $this->actor);
        $this->grant($source, 50000);
        $plan = $this->plan([$source], [$targets[1] => $deductible]);
        self::assertSame([[], $affects], [$this->blocks($plan), $plan['sources'][0]['affects_base']]);
    }

    /** Společný fond s dobropisem bez vazby se při dalším převzetí doplní o nový náklad, jinak by čerpání převýšilo čistou částku fondu. */
    public function testJoinedPoolGrowsWithNewCost(): void
    {
        $this->post([['518', 10000, 'A']], $this->purchase());
        $this->post([['518', 20000, 'A']], $this->purchase());
        $this->post([['518', -4000, 'A']]);
        [$third] = $this->post([['518', 10000]], $this->purchase());
        $source = $this->source();
        $this->grant($source, 50000);
        $this->plan([$source]);
        $choices = ['pools' => [$source]];
        $this->ok($this->takeover($this->compute([$source], $choices), $choices));
        $this->tag($third, 'A');
        $choices = ['sources' => [$source => 'use']];
        $plan = $this->compute([$source], $choices);
        self::assertSame([[], true, ['line:' . $third]], [$this->blocks($plan), $plan['sources'][0]['joined'], $plan['pools'][0]['added']]);
        $this->ok($this->takeover($plan, $choices));
        self::assertSame(3600000, array_sum($this->stored()['links']));
        self::assertSame(200000, $this->confirmDraft());
    }

    /** Fond, ve kterém účetní spároval dobropis s jednou fakturou, převzetí nerozšíří, dokud na čerpání stačí. */
    public function testSufficientPoolOfDraftIsNotExtended(): void
    {
        [$first] = $this->post([['518', 10000, 'A']], $this->purchase());
        [$second] = $this->post([['518', 20000, 'A']], $this->purchase());
        [$credit] = $this->post([['518', -4000, 'A']]);
        $source = $this->source();
        $this->grant($source, 12000);
        $this->plan([$source]);
        $this->enterPool('expense|line:' . $first, $this->ids([$first, $credit]));
        $plan = $this->compute([$source]);
        $this->assertLinks([$first => 400000, $second => 800000], $plan);
        self::assertSame([[], false], [$plan['pools'], $plan['sources'][0]['joined']]);
        $this->ok($this->takeover($plan));
        self::assertSame(186000, $this->confirmDraft());
    }

    /** Dostatek fondu se posuzuje podle členů po převzetí: nový dobropis s vazbou ho sníží, rozšíření o druhou fakturu stačí. */
    public function testPoolOfDraftIsMeasuredWithNewCorrections(): void
    {
        $invoice = $this->purchase();
        [$first] = $this->post([['518', 10000, 'A']], $invoice);
        [$second] = $this->post([['518', 20000, 'A']], $this->purchase());
        [$credit] = $this->post([['518', -4000, 'A']]);
        [$linked] = $this->post([['518', -3000, 'A']], $this->purchase($invoice));
        $source = $this->source();
        $this->grant($source, 12000);
        $this->plan([$source]);
        $this->enterPool('expense|line:' . $first, $this->ids([$first, $credit]));
        $plan = $this->compute([$source]);
        self::assertSame([], $this->blocks($plan));
        $this->assertLinks([$first => 311111, $second => 888889], $plan);
        self::assertSame([true, [$this->ids([$second, $linked])]], [$plan['sources'][0]['joined'], array_column($plan['pools'], 'added')]);
        $this->ok($this->takeover($plan));
        self::assertSame(189000, $this->confirmDraft());
    }

    /**
     * Dobropis bez vazby ve fondu jen z oprav převzetí přeskočí, první i opakované: fond nerozšíří, společný fond nenabídne ani na vyžádání a další
     * dobropis bez vazby dá jen k nákladům zdroje.
     */
    public function testPoolOfCorrectionsOnlyIsLeftAlone(): void
    {
        [$first] = $this->post([['518', 10000, 'A']], $this->purchase());
        [$second] = $this->post([['518', 20000, 'A']], $this->purchase());
        [$credit] = $this->post([['518', -4000, 'A']]);
        [$third] = $this->post([['518', 10000]], $this->purchase());
        [$next] = $this->post([['518', -1000]]);
        $source = $this->source();
        $this->grant($source, 50000);
        $this->plan([$source]);
        $this->enterPool($apart = 'expense|line:' . $credit, $this->ids([$credit]));
        foreach ([[], ['pools' => [$source]]] as $choices) {
            $plan = $this->compute([$source], $choices);
            self::assertSame([[], [], [], false, false, 1], [$this->blocks($plan), $plan['pools'], $plan['sources'][0]['unlinked'], $plan['sources'][0]['joined'], $plan['sources'][0]['unpooled'], $plan['corrections']['count']]);
            $this->assertLinks([$first => 866667, $second => 1733333], $plan);
        }
        $this->ok($this->takeover($this->compute([$source])));
        $this->tag($third, 'A');
        $plan = $this->compute([$source], $choices = ['sources' => [$source => 'use']]);
        self::assertSame([[], [], false], [$this->blocks($plan), $plan['pools'], $plan['sources'][0]['joined']]);
        $this->ok($this->takeover($plan, $choices));
        self::assertSame(3600000, array_sum($this->stored()['links']));
        $this->tag($next, 'A');
        $plan = $this->compute([$source], $choices);
        self::assertSame([[], [$next], true], [$plan['pools'], $plan['sources'][0]['unlinked'], $plan['sources'][0]['unpooled']]);
        $plan = $this->compute([$source], $choices += ['pools' => [$source]]);
        self::assertSame([[], [$this->ids([$first, $second, $third, $next])], 0], [$this->blocks($plan), array_column($plan['pools'], 'members'), $plan['corrections']['count']]);
        $this->ok($this->takeover($plan, $choices));
        self::assertSame('line:' . $credit, $this->stored()['pools'][$apart]);
        self::assertSame(200000, $this->confirmDraft());
    }

    /** Dobropis s vazbou na hrazený náklad do fondu jen z oprav nepatří: převzetí zastaví a po odebrání z fondu ho přidá k nákladu. */
    public function testLinkedCreditNoteInPoolOfCorrectionsStopsTakeover(): void
    {
        $invoice = $this->purchase();
        [$cost] = $this->post([['518', 10000, 'A']], $invoice);
        [$credit] = $this->post([['518', -4000, 'A']], $this->purchase($invoice));
        [$foreign] = $this->post([['518', -1000]]);
        $source = $this->source();
        $this->grant($source, 50000);
        $this->plan([$source]);
        $this->enterPool($apart = 'expense|line:' . $foreign, $this->ids([$foreign, $credit]));
        $plan = $this->compute([$source]);
        self::assertSame([['correction_apart', null]], $this->blocks($plan));
        self::assertSame([$apart], $plan['sources'][0]['blocks'][0]['pools']);
        $this->patch('funding-pools/expense/' . rawurlencode('line:' . $foreign) . '/members', [], ['line:' . $credit]);
        $plan = $this->compute([$source]);
        self::assertSame([[], [$this->ids([$cost, $credit])]], [$this->blocks($plan), array_column($plan['pools'], 'members')]);
        $this->ok($this->takeover($plan));
        self::assertSame(201000, $this->confirmDraft());
    }

    /** Je-li takový dobropis kotvou, z fondu ho odebrat nejde: pomůže zrušit celý fond, jak radí hláška. */
    public function testLinkedCreditNoteAsAnchorNeedsPoolRemoved(): void
    {
        $invoice = $this->purchase();
        [$cost] = $this->post([['518', 10000, 'A']], $invoice);
        [$credit] = $this->post([['518', -4000, 'A']], $this->purchase($invoice));
        $source = $this->source();
        $this->grant($source, 50000);
        $this->plan([$source]);
        $this->enterPool($apart = 'expense|line:' . $credit, $this->ids([$credit]));
        self::assertSame([['correction_apart', null]], $this->blocks($this->compute([$source])));
        $this->patch('funding-pools/expense/' . rawurlencode('line:' . $credit) . '/members', [], ['line:' . $credit]);
        self::assertSame([$apart], $this->compute([$source])['sources'][0]['blocks'][0]['pools']);
        $this->patch('funding-pools', [], [['pool_kind' => 'expense', 'anchor' => 'line:' . $credit]]);
        $plan = $this->compute([$source]);
        self::assertSame([[], [$this->ids([$cost, $credit])]], [$this->blocks($plan), array_column($plan['pools'], 'members')]);
        $this->ok($this->takeover($plan));
    }

    /** Fond se všemi náklady zdroje přijme i další dobropis bez vazby, jinak by J6 financování odmítlo. */
    public function testPoolOfWholeSourceTakesNextCreditNote(): void
    {
        $this->post([['518', 10000, 'A']], $this->purchase());
        $this->post([['518', 20000, 'A']], $this->purchase());
        $this->post([['518', -4000, 'A']]);
        [$next] = $this->post([['518', -1000]]);
        $source = $this->source();
        $this->grant($source, 50000);
        $this->plan([$source]);
        $choices = ['pools' => [$source]];
        $this->ok($this->takeover($this->compute([$source], $choices), $choices));
        $this->tag($next, 'A');
        $plan = $this->compute([$source], $choices = ['sources' => [$source => 'use']]);
        self::assertSame([[], true, [['line:' . $next]], 0], [$this->blocks($plan), $plan['sources'][0]['joined'], array_column($plan['pools'], 'added'), $plan['corrections']['count']]);
        $this->ok($this->takeover($plan, $choices));
        self::assertSame(200000, $this->confirmDraft());
    }

    /** Dva dobropisy ve dvou fondech převzetí samo neslučuje; zaškrtnutý společný fond zastaví. */
    #[\PHPUnit\Framework\Attributes\TestWith([1000, []])]
    #[\PHPUnit\Framework\Attributes\TestWith([7000, [['pool_overcovered', null]]])]
    public function testCreditNotesInTwoPoolsAreNotJoined(int $amount, array $blocks): void
    {
        [$first] = $this->post([['518', 10000, 'A']], $this->purchase());
        [$second] = $this->post([['518', 20000, 'A']], $this->purchase());
        [$credit] = $this->post([['518', -$amount, 'A']]);
        [$other] = $this->post([['518', -2000, 'A']]);
        $source = $this->source();
        $this->grant($source, 12000);
        $this->plan([$source]);
        $this->enterPool('expense|line:' . $first, $this->ids([$first, $credit]));
        $this->enterPool('expense|line:' . $second, $this->ids([$second, $other]));
        $plan = $this->compute([$source]);
        self::assertSame([$blocks, false, []], [$this->blocks($plan), $plan['sources'][0]['joined'], $plan['pools']]);
        self::assertSame([['costs_in_pools', null]], $this->blocks($this->compute([$source], ['pools' => [$source]])));
    }

    /** Náklad, na který po dobropisu nic nepřipadlo, do společného fondu nepatří, je-li v jiné činnosti nebo ho drží jiný fond. */
    #[\PHPUnit\Framework\Attributes\TestWith(['activity'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['pool'])]
    public function testUnfundedCostStaysOutOfJoinedPool(string $reason): void
    {
        [$goods] = $this->post([['501', 20000, 'A']], $this->purchase());
        [$aside] = $this->post([['501', 1000, 'A']], $this->purchase());
        [$service] = $this->post([['518', 29000, 'A']], $this->purchase());
        [$credit] = $this->post([['501', -21000, 'A']]);
        if ($reason === 'activity') $this->moveToSecondActivity($aside);
        $source = $this->source(['budget_items' => [['title' => 'Synthetic material', 'account_prefixes' => ['501'], 'limit_cents' => 3000000, 'limit_percent' => null]]]);
        $this->grant($source, 20000);
        $this->plan([$source]);
        if ($reason === 'pool') $this->enterPool('expense|line:' . $aside, $this->ids([$aside]));
        $plan = $this->compute([$source], ['pools' => [$source]]);
        self::assertSame([], $this->blocks($plan));
        $this->assertLinks([$service => 2000000], $plan);
        self::assertSame([$this->ids([$goods, $service, $credit])], array_column($plan['pools'], 'members'));
    }

    /** Fond sestavený ručně jen z části nákladů: čerpání nad jeho čistou částku náhled zastaví dřív než J6. */
    public function testCostPoolOfDraftLimitsTakeover(): void
    {
        [$first] = $this->post([['518', 10000, 'A']], $this->purchase());
        [$second] = $this->post([['518', -4000]]);
        $source = $this->source();
        $this->grant($source, 50000);
        $this->plan([$source]);
        $this->enterPool($key = 'expense|line:' . $first, $this->ids([$first, $second]));
        self::assertSame([['reason' => 'pool_overcovered', 'pools' => [$key], 'cents' => 1000000, 'free_cents' => 600000]], $this->compute([$source])['sources'][0]['blocks']);
    }

    /** Potvrzené posouzení na více výnosech zdroje: pomůže jen fond výnosů, samotný přesun vazeb ne. */
    public function testConfirmedLinksOfMoreIncomesNeedPool(): void
    {
        [$cost] = $this->post([['518', 10000, 'A']], $this->purchase());
        $source = $this->source();
        [$first, $second] = [$this->grant($source, 6000), $this->grant($source, 4000)];
        $this->plan([$source]);
        $this->enterLinks($first, [$cost => 100000]);
        $this->enterLinks($second, [$cost => 100000]);
        $this->confirmDraft();
        self::assertSame([['reason' => 'incomes_confirmed', 'incomes' => $this->ids([$first, $second])]], $this->plan([$source])['sources'][0]['blocks']);
        $this->patch('funding-links', [], [['source_id' => 'line:' . $second, 'cost_id' => 'line:' . $cost]]);
        self::assertSame([['incomes_confirmed', null]], $this->blocks($this->compute([$source])));
        $this->enterPool('revenue|line:' . $first, $this->ids([$first, $second]));
        self::assertSame([], $this->blocks($this->compute([$source])));
    }

    /** U zdroje jen s vazbami se kvůli nákladu ve dvou fondech vynechá jen on. */
    public function testCostInTwoPoolsIsSkippedForLinks(): void
    {
        $invoice = $this->purchase();
        [$first, $second] = $this->post([['518', 6000], ['518', 4000]], $invoice);
        $this->post([['518', -3000]], $this->purchase($invoice));
        [$healthy] = $this->post([['518', 5000]], $this->purchase());
        $source = $this->source([], false);
        $this->work()->allocate($this->supplier, $this->period, $source, [['line_id' => $first, 'amount_cents' => 100000], ['line_id' => $healthy, 'amount_cents' => 500000]], $this->actor);
        $this->relink($source, $first);
        $this->grant($source, 10000);
        $this->plan([$source]);
        foreach ([$first, $second] as $line) $this->enterPool('expense|line:' . $line, ['line:' . $line]);
        $plan = $this->compute([$source]);
        $this->assertLinks([$healthy => 500000], $plan);
        self::assertSame([['line:' . $first, 'costs_in_pools']], array_map(static fn (array $skip): array => [$skip['key'], $skip['reason']], $plan['sources'][0]['skipped']));
    }

    /** Kotvou fondu výnosů v konceptu je výnos bez zdroje v Grantech; detail zdroje převzatou částku přesto najde. */
    public function testAssessedAmountFollowsForeignAnchor(): void
    {
        $this->post([['518', 10000, 'A']], $this->purchase());
        $source = $this->source();
        $foreign = $this->grant($source, 1000, '2025-07-02', false);
        $income = $this->grant($source, 20000);
        $this->plan([$source]);
        $this->enterPool('revenue|line:' . $foreign, $this->ids([$foreign, $income]));
        $plan = $this->compute([$source]);
        self::assertSame([[], $foreign], [$this->blocks($plan), $plan['sources'][0]['anchor']]);
        $this->ok($this->takeover($plan));
        $this->confirmDraft();
        self::assertSame(['state' => 'same', 'cents' => 1000000, 'expected_cents' => 1000000, 'exact' => true], $this->work()->detail($this->supplier, $this->period, $source)['assessed']);
    }

    /** Čerpání společného fondu dvou zdrojů nejde rozdělit, u žádného se proto nevydává za jeho. Jakmile druhý výnos žádnému zdroji nepatří, srovnání platí. */
    public function testPoolSharedByTwoSourcesIsNotCompared(): void
    {
        [$cost] = $this->post([['518', 10000, 'A']], $this->purchase());
        $first = $this->source();
        $second = $this->source(['conditions' => ['action' => [['type_id' => $this->action['type'], 'value_id' => $this->action['B']]], 'funded' => []]]);
        $income = $this->grant($first, 10000);
        $other = $this->grant($second, 4000, '2025-08-02');
        $this->plan([$first]);
        $this->enterPool('revenue|line:' . $income, $this->ids([$income, $other]));
        $this->enterLinks($income, [$cost => 1000000]);
        $this->confirmDraft();
        $assessed = fn (int $source): ?array => $this->work()->detail($this->supplier, $this->period, $source)['assessed'];
        self::assertSame(['state' => 'shared', 'cents' => 1000000, 'expected_cents' => 1000000], $assessed($first));
        self::assertSame(['state' => 'shared', 'cents' => 1000000, 'expected_cents' => 0], $assessed($second));
        $detail = $this->work()->detail($this->supplier, $this->period, $second);
        $this->work()->removeIncome($this->supplier, $this->period, $detail['incomes'][0]['id'], $detail['incomes'][0]['row_version'], 'Synthetic', $this->actor);
        self::assertSame(['same', 1000000], [$assessed($first)['state'], $assessed($first)['cents']]);
        $this->post([['518', 1, 'B']], $this->purchase());
        $this->assign($second, $other);
        foreach ([$first, $second] as $source) self::assertSame(['outdated', true], [$assessed($source)['state'], $assessed($source)['shared'] ?? false]);
    }

    /** Řádek by se vešel, doklad po dobropisu už ne. */
    #[\PHPUnit\Framework\Attributes\TestWith([3000, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([2000, true])]
    public function testDocumentLimitAfterCreditNote(int $other, bool $fits): void
    {
        $invoice = $this->purchase();
        [$cost] = $this->post([['518', 10000, 'A']], $invoice);
        $this->post([['518', -2000, 'A']], $this->purchase($invoice));
        $source = $this->source(['max_share_percent' => '75']);
        $this->grant($source, 50000);
        $outside = $this->grant($source, 5000, '2025-08-01', false);
        $this->plan([$source]);
        $this->enterLinks($outside, [$cost => $other * 100]);
        $plan = $this->compute([$source]);
        self::assertSame($fits ? [] : [['line_id' => $cost, 'reason' => 'document_overcovered', 'cents' => 900000, 'free_cents' => 800000]], $plan['sources'][0]['blocks']);
    }

    /** Společný fond přes dvě činnosti nejde; bez něj zdroj převzít jde. */
    public function testJoinedPoolNeedsOneActivity(): void
    {
        $this->post([['518', 10000, 'A']], $this->purchase());
        [$credit] = $this->post([['518', -4000, 'A']]);
        $this->moveToSecondActivity($credit);
        $source = $this->source();
        $this->grant($source, 50000);
        self::assertSame([], $this->blocks($this->plan([$source])));
        self::assertSame([['joined_activities', null]], $this->blocks($this->compute([$source], ['pools' => [$source]])));
    }

    /** Převzetí smí jen ten, kdo smí koncept upravovat: přihlášená relace s právem uzavírat období, ve vlastní firmě a otevřeném období. */
    public function testRights(): void
    {
        [$source] = $this->simple(10000);
        $plan = $this->plan([$source]);
        $before = [$this->stored(), $this->revision()];
        foreach (['-plan' => [], '' => ['hash' => $plan['hash']]] as $suffix => $hash) {
            $url = $this->path() . '/funding-takeover' . $suffix;
            $body = ['revision' => $this->draft['revision_no'], 'sources' => [$source]] + $hash;
            $this->assertRefused([403, 'nonprofit_tax_session_only'], $this->http('POST', $url, $body, 'api_token'));
            self::assertSame(403, $this->http('POST', $url, $body, permissions: ['accounting' => 2])[0]);
            self::assertSame(403, $this->http('POST', $url, $body, permissions: ['accounting' => 2, 'accounting.periods.close' => 1])[0]);
            self::assertSame(404, $this->http('POST', $url, $body, supplier: $this->foreign())[0]);
            foreach ([[], range(1, 51), [$source, $source], [(string) $source], [0]] as $invalid) $this->assertRefused([400, 'invalid_input'], $this->http('POST', $url, ['sources' => $invalid] + $body));
            foreach ([['links' => ['line:1' => 'use']], ['sources' => [$source => 'maybe']], ['other' => []]] as $invalid) $this->assertRefused([400, 'invalid_input'], $this->http('POST', $url, $body + ['choices' => $invalid]));
            $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE id=?")->execute([$this->period]);
            $this->assertRefused([409, 'nonprofit_tax_period_locked'], $this->http('POST', $url, $body));
            $this->pdo->prepare("UPDATE accounting_periods SET status='open' WHERE id=?")->execute([$this->period]);
        }
        self::assertSame($before, [$this->stored(), $this->revision()]);
        $this->ok($this->takeover($plan));
    }

    // ---------------------------------------------------------------- pomocné

    /** Jeden náklad akce 10 000 a zdroj s přijatou částkou. @return array{0:int,1:int,2:int} zdroj, výnos, náklad */
    private function simple(int $received): array
    {
        [$cost] = $this->post([['518', 10000, 'A']], $this->purchase());
        $source = $this->source();
        return [$source, $this->grant($source, $received), $cost];
    }

    /** Změní podíl dotace na nákladech akce u zdroje z příkladu. */
    private function share(int $source, string $percent, ?FundingWorkService $work = null): void
    {
        $work ??= $this->work();
        $version = $work->detail($this->supplier, $this->period, $source, costs: false)['source']['row_version'];
        $work->update($this->supplier, $this->period, $source, $this->input($this->terms($percent)), $version, 'Synthetic change', $this->actor);
    }

    /** Potvrdí vazbu na fakturu s dobropisem tlačítkem Navázat znovu. */
    private function relink(int $source, int $line): void
    {
        $row = $this->pdo->query("SELECT id,amount_cents,row_version FROM nonprofit_funding_work_allocations WHERE source_id={$source} AND linked_line_id={$line} AND status='active'")->fetch(PDO::FETCH_ASSOC);
        $this->work()->relinkAllocation($this->supplier, $this->period, (int) $row['id'], $line, (int) $row['amount_cents'], (int) $row['row_version'], $this->actor);
    }

    private function reverse(int $line): void
    {
        $entry = (int) $this->pdo->query("SELECT entry_id FROM journal_entry_lines WHERE id={$line}")->fetchColumn();
        $this->property('container')->get(PostingService::class)->reverse($this->supplier, $entry, ['entry_date' => '2025-09-01', 'posted_by' => $this->actor, 'user_id' => $this->actor]);
    }

    /** Dar na fond a jeho čerpání modulem fondů na náklad. */
    private function release(int $cost, int $amount): void
    {
        [$receipt] = $this->post([['911', 50000]]);
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE line_id=?')->execute([$receipt]);
        $capital = new CapitalService($this->property('db'), $this->property('container')->get(PostingService::class));
        $policy = ['kind' => 'fund', 'source_line_id' => $receipt, 'asset_id' => null, 'provider_id' => null, 'revenue_tax_regime_id' => $this->property('catalog')['tax_regime']['values']['subject'],
            'title' => 'Synthetic gift', 'purpose' => 'Synthetic purpose', 'evidence' => 'Synthetic evidence', 'decision_authority' => 'Synthetic board',
            'valid_from' => '2025-07-01', 'valid_to' => '2030-12-31', 'activity_kind_ids' => [$this->property('kind')], 'account_prefixes' => ['518']];
        $fund = $capital->confirmSource($this->supplier, $policy, $capital->previewSource($this->supplier, $policy)['input_hash'], 'Synthetic evidence', 'fund', $this->actor);
        $capital->confirmFund($this->supplier, $fund['id'], $cost, $amount * 100, '2025-10-01', $capital->previewFund($this->supplier, $fund['id'], $cost, $amount * 100, '2025-10-01')['input_hash'],
            'Synthetic evidence', 'release', $this->actor);
    }

    /** Jiná firma bez přístupu ke konceptu. */
    private function foreign(): int
    {
        return (int) $this->pdo->query("SELECT MIN(id) FROM supplier WHERE id<>{$this->supplier}")->fetchColumn();
    }

    /** Zápis převzetí podle náhledu. */
    private function takeover(array $plan, array $choices = [], ?int $revision = null): array
    {
        $response = $this->http('POST', $this->path() . '/funding-takeover', ['revision' => $revision ?? $this->draft['revision_no'], 'sources' => array_column($plan['sources'], 'id'), 'choices' => $choices, 'hash' => $plan['hash']]);
        if ($response[0] === 200) $this->draft['revision_no'] = $response[1]['revision'];
        return $response;
    }

    private function questions(): int
    {
        return (int) $this->pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
    }

    private function revision(): int
    {
        return (int) $this->pdo->query("SELECT revision_no FROM nonprofit_tax_drafts WHERE id={$this->draft['id']}")->fetchColumn();
    }

    /** Fondy a vazby uložené v konceptu. @return array{pools:array<string,string>,links:array<string,int>} */
    private function stored(): array
    {
        $links = [];
        foreach ($this->pdo->query("SELECT source_id,cost_id,payload_json FROM nonprofit_tax_draft_funding_links WHERE draft_id={$this->draft['id']} ORDER BY source_id,cost_id") as $row) {
            $links[$row['source_id'] . '|' . $row['cost_id']] = json_decode($row['payload_json'], true)['amount_cents'];
        }
        $pools = $this->pdo->query("SELECT CONCAT(pool_kind,'|',anchor),GROUP_CONCAT(member_id ORDER BY member_id) FROM nonprofit_tax_draft_funding_members WHERE draft_id={$this->draft['id']} GROUP BY pool_kind,anchor ORDER BY pool_kind,anchor")->fetchAll(PDO::FETCH_KEY_PAIR);
        return ['pools' => $pools, 'links' => $links];
    }

    private function payload(int $income, int $cost): array
    {
        return json_decode((string) $this->pdo->query("SELECT payload_json FROM nonprofit_tax_draft_funding_links WHERE draft_id={$this->draft['id']} AND source_id='line:{$income}' AND cost_id='line:{$cost}'")->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<int,int> $amounts řádek nákladu => haléře */
    private function enterLinks(int $income, array $amounts): void
    {
        $this->patch('funding-links', array_map(static fn (int $cost, int $cents): array => ['source_id' => 'line:' . $income, 'cost_id' => 'line:' . $cost,
            'payload' => ['amount_cents' => $cents, 'evidence' => 'Synthetic grant use']], array_keys($amounts), $amounts));
    }

    /** @return list<array{0:string,1:string,2:?int}> klíč, stav a částka v konceptu */
    private function states(array $plan): array
    {
        $out = [];
        foreach ($plan['sources'] as $source) foreach ($source['links'] as $link) $out[] = [$link['key'], $link['state'], $link['draft_cents']];
        return $out;
    }

    private function assertRefused(array $expected, array $response): void
    {
        self::assertSame($expected, [$response[0], $response[1]['error']['code'] ?? null], json_encode($response[1], JSON_UNESCAPED_UNICODE));
    }

    /** Příklad ze 6. 12.: 501 s limitem 18 000, 518 mimo položky, podíl 60 %. @return array{0:int,1:list<int>} */
    private function example(int $other, string $share = '60'): array
    {
        $lines = [];
        foreach ([['501', 12000], ['501', 9000], ['518', 20000], ['518', 9000]] as [$code, $amount]) $lines[] = $this->post([[$code, $amount, 'A']], $this->purchase())[0];
        $this->post([['549', $other, 'A']], $this->purchase());
        return [$this->source($this->terms($share)), $lines];
    }

    private function terms(string $share): array
    {
        return ['account_prefixes' => ['501', '518'], 'max_share_percent' => $share,
            'budget_items' => [['title' => 'Synthetic material', 'account_prefixes' => ['501'], 'limit_cents' => 1800000, 'limit_percent' => null]]];
    }

    private function source(array $override = [], bool $dimensions = true): int
    {
        return $this->work()->create($this->supplier, $this->period, $this->input($override, $dimensions), $this->actor)['source']['id'];
    }

    private function input(array $override, bool $dimensions = true): array
    {
        return $override + ['provider_id' => $this->vendor, 'kind' => 'operating_grant', 'title' => 'Synthetic grant', 'contract_ref' => 'SYN-1', 'budget_cents' => 10000000,
            'valid_from' => '2025-07-01', 'valid_to' => '2026-06-30', 'activity_kind_ids' => [], 'account_prefixes' => [], 'legacy_source_key' => null]
            + ($dimensions ? ['conditions' => ['action' => [['type_id' => $this->action['type'], 'value_id' => $this->action['A']]], 'funded' => []]] : []);
    }

    private function grant(int $source, int $amount, string $date = '2025-08-01', bool $assign = true): int
    {
        $this->grants[] = $line = $this->post([['602', $amount]], null, $date)[0];
        if ($assign) $this->assign($source, $line);
        return $line;
    }

    private function assign(int $source, int $line): void
    {
        $this->work()->addIncomes($this->supplier, $this->period, $source, [$line], $this->actor);
    }

    private function purchase(?int $parent = null, bool $credit = false): int
    {
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,vendor_invoice_number,document_kind,parent_purchase_invoice_id,issue_date,due_date,received_at,currency_id,vendor_snapshot,created_by)
            VALUES(?,?,?,?,?,'2025-08-01','2025-08-15','2025-08-01',?,'{}',?)")->execute([$this->supplier, $this->vendor, 'SYNTHETIC-' . bin2hex(random_bytes(4)), $parent === null && !$credit ? 'invoice' : 'credit_note', $parent, $this->currency, $this->actor]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Zápis proti 221, záporný náklad je červené storno, záporný výnos vratka na straně Má dáti. @param list<array{0:string,1:int,2?:string}> $rows účet, Kč, akce @return list<int> */
    private function post(array $rows, ?int $document = null, string $date = '2025-08-01', string $type = 'purchase_invoice'): array
    {
        $catalog = $this->property('catalog');
        $lines = [];
        foreach ($rows as [0 => $account, 1 => $amount]) {
            $expense = str_starts_with($account, '5');
            $shared = ['amount' => abs($amount) . '.00', 'is_red_storno' => $amount < 0 && $expense];
            $dimensions = [$catalog['activity']['id'] => $catalog['activity']['values']['main'], $catalog['activity_kind']['id'] => $this->property('kind'), $catalog['tax_regime']['id'] => $catalog['tax_regime']['values']['subject']];
            $shared += ['dimensions' => $dimensions, 'dimension_origins' => array_fill_keys(array_keys($dimensions), ['origin' => 'explicit', 'ref' => null])];
            $side = $expense || $amount < 0 ? 'debit' : 'credit';
            array_push($lines, ['account_code' => $account, 'side' => $side] + $shared, ['account_code' => '221', 'side' => $side === 'debit' ? 'credit' : 'debit'] + $shared);
        }
        $entry = (int) $this->property('container')->get(PostingService::class)->postDocument($this->supplier, $document === null ? 'manual' : $type, $document, $lines,
            ['entry_date' => $date, 'posted_by' => $this->actor, 'description' => 'Synthetic entry']);
        $ids = array_map('intval', $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.entry_id={$entry} AND a.account_code<>'221' ORDER BY l.line_no")->fetchAll(PDO::FETCH_COLUMN));
        self::assertCount(count($rows), $ids);
        foreach ($rows as $i => $row) if (isset($row[2])) $this->tag($ids[$i], $row[2]);
        return $ids;
    }

    private function moveToSecondActivity(int $line): void
    {
        $type = $this->property('catalog')['activity_kind']['id'];
        $this->pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,'SYN2','Synthetic second activity')")->execute([$type, $this->supplier]);
        $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE line_id=? AND dimension_type_id=?')->execute([(int) $this->pdo->lastInsertId(), $line, $type]);
    }

    private function tag(int $line, string $code): void
    {
        $this->pdo->prepare("INSERT IGNORE INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")
            ->execute([$this->supplier, $line, $this->action['type'], $this->action[$code]]);
    }

    /** Společná alokace 3 : 2 v jedné činnosti. @return list<int> cíle */
    private function allocate(int $line, bool $dimensioned): array
    {
        $db = $this->property('db');
        $catalog = $this->property('catalog');
        $cell = fn (string $activity, string $weight): array => ['activity' => $catalog['activity']['values'][$activity], 'activity_kind' => $this->property('kind'), 'tax_regime' => $catalog['tax_regime']['values']['subject'], 'weight' => $weight];
        $key = (new JointAllocationKeyRepository($db))->create($this->supplier, 'SYN', 'Synthetic key', ['valid_from' => '2025-01-01', 'valid_to' => '2028-01-01', 'basis' => 'fixed', 'explanation' => 'Synthetic key', 'cells' => [$cell('main', '3'), $cell('economic', '2')]])['id'];
        $preview = (new JointAllocationPreviewService($db))->preview($this->supplier, $key, '2025-09-01', [$line]);
        $batch = (new JointAllocationService($db, new JointAllocationJournalAdapter($this->property('container')->get(JournalEntryRepository::class))))->apply($this->supplier, ['key_version_id' => $key, 'target_date' => '2025-09-01',
            'source_line_ids' => [$line], 'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'allocate', 'reason' => 'Synthetic allocation']);
        $targets = [];
        foreach ((new JointAllocationReadRepository($db))->ledgerProjection($this->supplier, (int) $batch['id']) as $id => $row) {
            if ($row['role'] === 'target') $targets[(int) $row['line_id']] = abs((int) $row['amount_cents']);
            if ($row['role'] !== 'source') {
                $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE line_id=? AND dimension_type_id=?')->execute([$row['line_id'], $this->action['type']]);
                if ($dimensioned) $this->tag((int) $row['line_id'], 'A');
            }
        }
        arsort($targets);
        return array_keys($targets);
    }

    private function work(): FundingWorkService
    {
        return $this->property('container')->get(FundingWorkService::class);
    }

    /** Založí koncept se všemi rozhodnutími a spočítá plán. @param list<int> $sources @param array<int,int> $deductible uznatelná část nákladu, jinak celý */
    private function plan(array $sources, array $deductible = []): array
    {
        $profile = ['kind' => 'narrow_vpp', 'evidence' => 'Synthetic statutes'];
        $this->draft = $this->ok($this->http('POST', $this->base() . '/draft', ['profile' => $profile]))['draft'];
        $source = $this->ok($this->http('GET', $this->path() . '/source'));
        $this->patch('activities', [['activity_kind_id' => (string) $this->property('kind'), 'payload' => ['evidence' => 'Synthetic activity']]]);
        $grants = $this->ids($this->grants);
        $this->patch('decisions', array_map(static fn (array $row): array => ['source_id' => $row['id'], 'payload' => match (true) {
            $row['kind'] === 'expense' => ['title' => 'cost', 'evidence' => 'Synthetic cost', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => $deductible[(int) substr($row['id'], 5)] ?? $row['amount_cents']],
            in_array($row['id'], $grants, true) => ['title' => 'public_operating_grant', 'evidence' => 'Synthetic grant', 'facts' => ['public_budget' => true]],
            default => ['title' => 'rent', 'evidence' => 'Synthetic lease'],
        }], array_values(array_filter($source['rows'], static fn (array $row): bool => $row['kind'] === 'expense' || $row['kind'] === 'revenue' && !isset($row['fund_release'])))));
        return $this->compute($sources);
    }

    private function compute(array $sources, array $choices = []): array
    {
        return $this->ok($this->http('POST', $this->path() . '/funding-takeover-plan', ['revision' => $this->draft['revision_no'], 'sources' => $sources, 'choices' => $choices]));
    }

    /** @param list<string> $members */
    private function enterPool(string $key, array $members): void
    {
        [$kind, $anchor] = explode('|', $key);
        $this->patch('funding-pools', [['pool_kind' => $kind, 'anchor' => $anchor, 'payload' => ['evidence' => 'Synthetic pool']]]);
        $this->patch('funding-pools/' . $kind . '/' . rawurlencode($anchor) . '/members', $members);
    }

    /** Zadá fondy a vazby plánu stávajícím formulářem. */
    private function enter(array $plan): void
    {
        foreach ($plan['pools'] as $pool) {
            $this->enterPool($pool['key'], $pool['members']);
        }
        $links = [];
        foreach ($plan['sources'] as $source) foreach ($source['links'] as $link) {
            [$from, $cost] = explode('|', $link['key']);
            $links[] = ['source_id' => $from, 'cost_id' => $cost, 'payload' => ['amount_cents' => $link['cents'], 'evidence' => 'Synthetic grant use']];
        }
        $this->patch('funding-links', $links);
    }

    /**
     * Zadá plán ručně, smaže ho, převezme ho zápisem a potvrdí J6. Oba způsoby musí dát totéž a převzetí nad ručním zadáním nesmí nic měnit.
     *
     * @return int základ daně (ř. 200)
     */
    private function confirmed(array $plan, array $choices = []): int
    {
        self::assertSame([], $this->blocks($plan));
        $sources = array_column($plan['sources'], 'id');
        $this->enter($plan);
        $manual = $this->stored();
        $again = $this->compute($sources, $choices);
        self::assertSame([['same'], []], [array_values(array_unique(array_column($this->states($again), 1))), $again['pools']]);
        $revision = $this->draft['revision_no'];
        self::assertSame(['revision' => $revision, 'written' => 0, 'removed' => 0, 'pools' => 0], $this->ok($this->takeover($again, $choices)));
        self::assertSame($revision, $this->revision());

        $keys = static fn (array $names, array $records): array => array_map(static fn (string $key): array => array_combine($names, explode('|', $key)), array_keys($records));
        $this->patch('funding-links', [], $keys(['source_id', 'cost_id'], $manual['links']));
        if ($manual['pools'] !== []) $this->patch('funding-pools', [], $keys(['pool_kind', 'anchor'], $manual['pools']));
        self::assertSame(['pools' => [], 'links' => []], $this->stored());
        $revision = $this->draft['revision_no'];
        $result = $this->ok($this->takeover($this->compute($sources, $choices), $choices));
        self::assertSame(['revision' => $revision + 1, 'written' => count($manual['links']), 'removed' => 0, 'pools' => count($manual['pools'])], $result);
        self::assertSame($manual, $this->stored());
        return $this->confirmDraft();
    }

    private function confirmDraft(): int
    {
        $preview = $this->ok($this->http('POST', $this->path() . '/preview', ['expected_revision' => $this->draft['revision_no']]));
        $this->previewTokens[] = $preview['preview_token'];
        $this->ok($this->http('POST', $this->path() . '/confirm', ['expected_revision' => $this->draft['revision_no'], 'expected_assessment_id' => null,
            'expected_preview_hash' => $preview['preview_hash'], 'reason' => 'Synthetic review', 'idempotency_key' => 'confirm']));
        return (int) array_column($this->ok($this->http('GET', '/api/tax-return/po/2026'))['computed']['lines'], 'value', 'line')[200];
    }

    private function patch(string $collection, array $upserts, array $deletes = []): void
    {
        $this->draft = $this->ok($this->http('PATCH', $this->path() . '/' . $collection, ['expected_revision' => $this->draft['revision_no'], 'upserts' => $upserts, 'deletes' => $deletes]))['draft'];
    }

    /** @return array<int,int> řádek nákladu => haléře */
    private function links(array $plan): array
    {
        $out = [];
        foreach ($plan['sources'] as $source) foreach ($source['links'] as $link) $out[(int) substr((string) strrchr($link['key'], ':'), 1)] = $link['cents'];
        return $out;
    }

    private function assertLinks(array $expected, array $plan): void
    {
        self::assertSame([], $this->blocks($plan));
        ksort($expected);
        $links = $this->links($plan);
        ksort($links);
        self::assertSame($expected, $links);
    }

    /** @return list<array{0:string,1:?string}> */
    private function blocks(array $plan): array
    {
        $out = [];
        foreach ($plan['sources'] as $source) foreach ($source['blocks'] as $block) $out[] = [$block['reason'], $block['code'] ?? null];
        return $out;
    }

    /** @param list<int> $lines @return list<string> */
    private function ids(array $lines): array
    {
        $out = array_map(static fn (int $line): string => 'line:' . $line, $lines);
        sort($out, SORT_STRING);
        return $out;
    }

    private function ok(array $response): array
    {
        self::assertSame(200, $response[0], json_encode($response[1], JSON_UNESCAPED_UNICODE));
        return $response[1];
    }

    private function base(): string { return '/api/accounting/periods/' . $this->period . '/nonprofit-tax'; }

    private function path(): string { return $this->base() . '/drafts/' . $this->draft['id']; }

    private function property(string $name): mixed
    {
        return (new \ReflectionProperty($this->fixture, $name))->getValue($this->fixture);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function http(string $method, string $path, array $body = [], string $auth = 'session', ?array $permissions = null, ?int $supplier = null): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)->withAttribute(AuthMiddleware::ATTR_API_TOKEN, null)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(126, 'Synthetic J6 takeover', 'staff', true, $permissions ?? ['accounting' => 2, 'accounting.periods.close' => 2, 'reports' => 2], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier ?? $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')->withHeader('X-CSRF-Token', 'synthetic-csrf');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
