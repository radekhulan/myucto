<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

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
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6FundingTakeover;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PreviewCache;
use MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService;
use MyInvoice\Service\Tenant\TenantDomainContext;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Plán převzetí průběžného čerpání do J6 (#403): částky podle příkladů návrhu a potvrzení J6 s týmiž fondy a vazbami zadanými ručně.
 * Ostatní zdanitelné výnosy jsou 200 000, náklady plně uznatelné.
 */
final class J6FundingTakeoverTest extends TestCase
{
    private const array CODES = ['501' => 'expense', '549' => 'expense'];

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
        self::assertSame([['key' => 'revenue|line:' . $income, 'members' => $this->ids([$income, $refund]), 'added' => $this->ids([$income, $refund])]], $plan['pools']);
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
    public function testUnlinkedCreditNoteLowersAllCosts(): void
    {
        [$first] = $this->post([['518', 10000, 'A']], $this->purchase());
        [$second] = $this->post([['518', 20000, 'A']], $this->purchase());
        $this->post([['518', -4000, 'A']]);
        $source = $this->source();
        $this->grant($source, 50000);
        $this->assertLinks([$first => 866667, $second => 1733333], $this->plan([$source]));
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
        $entry = (int) $this->pdo->query("SELECT entry_id FROM journal_entry_lines WHERE id={$old}")->fetchColumn();
        $this->property('container')->get(PostingService::class)->reverse($this->supplier, $entry, ['entry_date' => '2025-09-01', 'posted_by' => $this->actor, 'user_id' => $this->actor]);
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
        self::assertSame([['key' => 'line:' . $income . '|line:' . $cost, 'cents' => 1000000, 'draft_cents' => 1000000]], $plan['sources'][0]['links']);
        self::assertSame(['revenue|line:' . $income], array_column($plan['pools'], 'key'));
    }

    // ---------------------------------------------------------------- pomocné

    /** Příklad ze 6. 12.: 501 s limitem 18 000, 518 mimo položky, podíl 60 %. @return array{0:int,1:list<int>} */
    private function example(int $other): array
    {
        $lines = [];
        foreach ([['501', 12000], ['501', 9000], ['518', 20000], ['518', 9000]] as [$code, $amount]) $lines[] = $this->post([[$code, $amount, 'A']], $this->purchase())[0];
        $this->post([['549', $other, 'A']], $this->purchase());
        return [$this->source(['account_prefixes' => ['501', '518'], 'max_share_percent' => '60',
            'budget_items' => [['title' => 'Synthetic material', 'account_prefixes' => ['501'], 'limit_cents' => 1800000, 'limit_percent' => null]]]), $lines];
    }

    private function source(array $override = [], bool $dimensions = true): int
    {
        return $this->work()->create($this->supplier, $this->period, $override + ['provider_id' => $this->vendor, 'kind' => 'operating_grant', 'title' => 'Synthetic grant', 'contract_ref' => 'SYN-1', 'budget_cents' => 10000000,
            'valid_from' => '2025-07-01', 'valid_to' => '2026-06-30', 'activity_kind_ids' => [], 'account_prefixes' => [], 'legacy_source_key' => null]
            + ($dimensions ? ['conditions' => ['action' => [['type_id' => $this->action['type'], 'value_id' => $this->action['A']]], 'funded' => []]] : []), $this->actor)['source']['id'];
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

    private function purchase(?int $parent = null): int
    {
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,vendor_invoice_number,document_kind,parent_purchase_invoice_id,issue_date,due_date,received_at,currency_id,vendor_snapshot,created_by)
            VALUES(?,?,?,?,?,'2025-08-01','2025-08-15','2025-08-01',?,'{}',?)")->execute([$this->supplier, $this->vendor, 'SYNTHETIC-' . bin2hex(random_bytes(4)), $parent === null ? 'invoice' : 'credit_note', $parent, $this->currency, $this->actor]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Zápis proti 221, záporná částka je červené storno. @param list<array{0:string,1:int,2?:string}> $rows účet, Kč, akce @return list<int> */
    private function post(array $rows, ?int $document = null, string $date = '2025-08-01'): array
    {
        $catalog = $this->property('catalog');
        $lines = [];
        foreach ($rows as [0 => $account, 1 => $amount]) {
            $shared = ['amount' => abs($amount) . '.00', 'is_red_storno' => $amount < 0];
            $dimensions = [$catalog['activity']['id'] => $catalog['activity']['values']['main'], $catalog['activity_kind']['id'] => $this->property('kind'), $catalog['tax_regime']['id'] => $catalog['tax_regime']['values']['subject']];
            $shared += ['dimensions' => $dimensions, 'dimension_origins' => array_fill_keys(array_keys($dimensions), ['origin' => 'explicit', 'ref' => null])];
            $side = str_starts_with($account, '5') ? 'debit' : 'credit';
            array_push($lines, ['account_code' => $account, 'side' => $side] + $shared, ['account_code' => '221', 'side' => $side === 'debit' ? 'credit' : 'debit'] + $shared);
        }
        $entry = (int) $this->property('container')->get(PostingService::class)->postDocument($this->supplier, $document === null ? 'manual' : 'purchase_invoice', $document, $lines,
            ['entry_date' => $date, 'posted_by' => $this->actor, 'description' => 'Synthetic entry']);
        $ids = array_map('intval', $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE l.entry_id={$entry} AND a.account_code<>'221' ORDER BY l.line_no")->fetchAll(PDO::FETCH_COLUMN));
        self::assertCount(count($rows), $ids);
        foreach ($rows as $i => $row) if (isset($row[2])) $this->tag($ids[$i], $row[2]);
        return $ids;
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

    /** Založí koncept se všemi rozhodnutími a spočítá plán. @param list<int> $sources */
    private function plan(array $sources): array
    {
        $profile = ['kind' => 'narrow_vpp', 'evidence' => 'Synthetic statutes'];
        $this->draft = $this->ok($this->http('POST', $this->base() . '/draft', ['profile' => $profile]))['draft'];
        $source = $this->ok($this->http('GET', $this->path() . '/source'));
        $this->patch('activities', [['activity_kind_id' => (string) $this->property('kind'), 'payload' => ['evidence' => 'Synthetic activity']]]);
        $grants = $this->ids($this->grants);
        $this->patch('decisions', array_map(static fn (array $row): array => ['source_id' => $row['id'], 'payload' => match (true) {
            $row['kind'] === 'expense' => ['title' => 'cost', 'evidence' => 'Synthetic cost', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => $row['amount_cents']],
            in_array($row['id'], $grants, true) => ['title' => 'public_operating_grant', 'evidence' => 'Synthetic grant', 'facts' => ['public_budget' => true]],
            default => ['title' => 'rent', 'evidence' => 'Synthetic lease'],
        }], $source['rows']));
        return $this->compute($sources);
    }

    private function compute(array $sources): array
    {
        return $this->property('container')->get(J6FundingTakeover::class)->plan(new J6DraftContext($this->supplier, $this->period, $this->draft['id'], $this->draft['revision_no'], $this->actor, $this->draft['source_input_hash']), $sources);
    }

    /** Zadá fondy a vazby plánu stávajícím formulářem. */
    private function enter(array $plan): void
    {
        foreach ($plan['pools'] as $pool) {
            [$kind, $anchor] = explode('|', $pool['key']);
            $this->patch('funding-pools', [['pool_kind' => $kind, 'anchor' => $anchor, 'payload' => ['evidence' => 'Synthetic pool']]]);
            $this->patch('funding-pools/' . $kind . '/' . rawurlencode($anchor) . '/members', $pool['members']);
        }
        $links = [];
        foreach ($plan['sources'] as $source) foreach ($source['links'] as $link) {
            [$from, $cost] = explode('|', $link['key']);
            $links[] = ['source_id' => $from, 'cost_id' => $cost, 'payload' => ['amount_cents' => $link['cents'], 'evidence' => 'Synthetic grant use']];
        }
        $this->patch('funding-links', $links);
    }

    /** Potvrdí J6 s plánem a vrátí základ daně (ř. 200). */
    private function confirmed(array $plan): int
    {
        self::assertSame([], $this->blocks($plan));
        $this->enter($plan);
        $preview = $this->ok($this->http('POST', $this->path() . '/preview', ['expected_revision' => $this->draft['revision_no']]));
        $this->previewTokens[] = $preview['preview_token'];
        $this->ok($this->http('POST', $this->path() . '/confirm', ['expected_revision' => $this->draft['revision_no'], 'expected_assessment_id' => null,
            'expected_preview_hash' => $preview['preview_hash'], 'reason' => 'Synthetic review', 'idempotency_key' => 'confirm']));
        return (int) array_column($this->ok($this->http('GET', '/api/tax-return/po/2026'))['computed']['lines'], 'value', 'line')[200];
    }

    private function patch(string $collection, array $upserts): void
    {
        $this->draft = $this->ok($this->http('PATCH', $this->path() . '/' . $collection, ['expected_revision' => $this->draft['revision_no'], 'upserts' => $upserts, 'deletes' => []]))['draft'];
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
    private function http(string $method, string $path, array $body = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(126, 'Synthetic J6 takeover', 'staff', true, ['accounting' => 2, 'accounting.periods.close' => 2, 'reports' => 2], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')->withHeader('X-CSRF-Token', 'synthetic-csrf');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
