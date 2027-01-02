<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\ApiScopeMiddleware;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Security\RoutePermissionMap;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Nonprofit\Capital\CapitalService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\DraftJ6DecisionProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentProviderFactory;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6HttpCursor;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PeriodRecordService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PreviewCache;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PreviewIdentity;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\J6PlainPreviewSink;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Fondy a vazby financování uložené k období (#402 bod 8) přes HTTP. Syntetický spolek, rok 2026: dotace 100 000 Kč, vratka
 * 20 000 Kč, náklad 70 000 Kč, dobropis 5 000 Kč a 60 000 Kč nákladu hrazených z dotace.
 */
final class J6PeriodFundingHttpTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private \Slim\App $app;
    private int $supplier;
    private int $period;
    private int $alena;
    private int $borek;
    private int $actor;
    private array $catalog;
    private int $kind;
    private int $camp;
    /** @var array<string,int> */
    private array $accounts = [];

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        [$this->supplier, $this->period, $this->catalog] = $this->company();
        $this->kind = $this->dimension('SPORT');
        $this->camp = $this->dimension('TABOR');
        foreach (['221' => 'asset', '501' => 'expense', '518' => 'expense', '602' => 'revenue', '648' => 'revenue', '911' => 'equity'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
        $this->alena = $this->user('alena');
        $this->borek = $this->user('borek');
        $this->actor = $this->alena;
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $this->container);
        \MyInvoice\Routes::register($this->app);
        $this->app->add($this->container->get(CsrfMiddleware::class));
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /** Druhý autor dostane fondy i vazbu celé, výsledek je stejný a posouzení jde potvrdit bez souhlasu. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testFundingReachesAnotherAuthorAndConfirms(bool $gift): void
    {
        $this->gift = $gift;
        $draft = $this->example();
        $before = $this->preview($draft);
        $this->saveAll($draft);
        self::assertSame($draft['revision_no'], $this->draftOf($draft)['revision_no'], 'Uložení k období obsah konceptu nemění.');
        self::assertSame([2, 1], [count(array_filter($this->originsOf($draft, 'pools'))), count(array_filter($this->originsOf($draft, 'links')))]);

        $this->actor = $this->borek;
        $other = $this->applyAll($this->open());
        self::assertSame($this->contents($draft), $this->contents($other));
        $after = $this->preview($other);
        self::assertSame($before['summary'], $after['summary']);
        self::assertSame(['count' => 0, 'hash' => null, 'rows' => [], 'entries' => [], 'next' => null, 'head' => $this->head()], $after['missing_funding']);
        // Vlastní koncept po resetu: použití vrátí totéž.
        [$status, $reset] = $this->http('POST', $this->path($other) . '/reset', ['expected_revision' => $other['revision_no'], 'profile' => $this->profile()]);
        self::assertSame(200, $status, json_encode($reset));
        self::assertSame([], $this->contents($reset['draft'])['pools']);
        $other = $this->applyAll($reset['draft']);
        self::assertSame($this->contents($draft), $this->contents($other));
        $after = $this->preview($other);
        self::assertSame($before['summary'], $after['summary']);
        self::assertSame(200, $this->confirm($other, $after)[0]);
    }

    /** Alena sníží vazbu 60 000 na 40 000 nebo ji zruší, Bořek ji nepoužije: potvrzení projde až po použití, nebo výslovném souhlasu. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testChangedLinkStopsConfirmationUntilApplied(bool $cancel): void
    {
        $draft = $this->example();
        $this->saveAll($draft);
        $this->actor = $this->borek;
        $other = $this->applyAll($this->open());
        $this->actor = $this->alena;
        if ($cancel) $this->cancel('link');
        else {
            $draft = $this->patch($draft, 'funding-links', [$this->link(4000000)]);
            self::assertSame(['overwrite' => 1], $this->funding('link', 'save', $draft, true)['counts']);
        }
        $this->actor = $this->borek;
        $preview = $this->preview($other);
        self::assertSame([['link', 'outdated']], $this->reasons($preview));
        self::assertSame([409, 'nonprofit_tax_period_funding_unused'], $this->codes($this->confirm($other, $preview, consent: false)));
        $applied = $this->funding('link', 'apply', $other);
        self::assertSame([$cancel ? 'removed' : 'update' => 1], $applied['counts']);
        $other['revision_no'] = $applied['revision'];
        $preview = $this->preview($other);
        self::assertSame(0, $preview['missing_funding']['count']);
        self::assertSame(200, $this->confirm($other, $preview, consent: false)[0]);
    }

    /** Souhlas platí jen pro seznam, který uživatel viděl; opakování hotového potvrzení projde i po další změně. */
    public function testConsentIsBoundToTheListAndRepeatedConfirmationReturns(): void
    {
        $draft = $this->example();
        $this->saveAll($draft);
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $other['revision_no'] = $this->funding('pool', 'apply', $other)['revision'];
        $preview = $this->preview($other);
        self::assertSame([['link', 'missing']], $this->reasons($preview), 'Výpočet chybějící vazbu neohlásí.');
        $this->actor = $this->alena;
        $this->funding('link', 'save', $this->patch($draft, 'funding-links', [$this->link(4000000)]), true);
        $this->actor = $this->borek;
        self::assertSame([409, 'nonprofit_tax_period_funding_unused'], $this->codes($this->confirm($other, $preview)));
        $preview = $this->preview($other);
        [$status, $body] = $this->confirm($other, $preview);
        self::assertSame(200, $status, json_encode($body));
        $this->cancel('link');
        self::assertSame([200, $body], $this->confirm($other, $preview), 'Opakované potvrzení se vrátí dřív, než se seznam počítá.');
        self::assertSame([409, 'nonprofit_tax_idempotency_conflict'], $this->codes($this->confirm($other, $preview, consent: false)));
    }

    /** Období bez uložených fondů a vazeb se potvrzuje jako dřív, i s ručními fondy v konceptu. */
    public function testPeriodWithoutSavedFundingNeedsNoConsent(): void
    {
        $draft = $this->example();
        $this->walk('save', $draft);
        $preview = $this->preview($draft);
        self::assertSame(0, $preview['missing_funding']['count']);
        self::assertSame(200, $this->confirm($draft, $preview, consent: false)[0]);
        self::assertSame([400, 'invalid_input'], $this->codes($this->http('POST', $this->path($draft) . '/confirm', $this->confirmBody($draft, $preview, 'x') + ['missing_funding_hash' => 'x'])));
    }

    /** Jiná částka vratky: výnosový fond a vazba čekají na potvrzení, nákladový fond se použije; převzetí je vrátí k úpravě. */
    public function testChangedRefundSendsFundAndLinkForReviewAndTakeBringsThemBack(): void
    {
        $this->saveAll($this->example());
        $this->amount($this->refund, '45000.00');
        $this->actor = $this->borek;
        $other = $this->open();
        $applied = $this->walk('apply', $other);
        $other['revision_no'] = $applied['revision'];
        $other = $this->patch($other, 'decisions', [['source_id' => 'line:' . $this->refund, 'payload' => $this->grantPayload()]]);
        $pools = $this->funding('pool', 'apply', $other);
        self::assertEquals(['confirm' => 1, 'write' => 1], $pools['counts']);
        self::assertSame([['source_id' => 'line:' . $this->refund, 'reason' => 'changed']], $pools['plan']['items'][0]['reasons']);
        $other['revision_no'] = $pools['revision'];
        self::assertSame(['confirm' => 1], $this->funding('link', 'apply', $other)['counts']);

        $pool = $this->record('pool', 'revenue|line:' . $this->grant);
        [$status, $plan] = $this->http('POST', $this->path($other) . '/period-funding/take-plan', ['revision' => $other['revision_no'], 'record_id' => $pool['id']]);
        self::assertSame(200, $status, json_encode($plan));
        self::assertSame([['source_id' => 'line:' . $this->refund, 'reason' => 'changed', 'saved_cents' => -2000000, 'current_cents' => -4500000]], $plan['changes']);
        self::assertSame(['changed'], $this->changes($other, 'link'), 'Změněný člen fondu zastavil i vazbu, výpis ho proto uvede.');
        $other = $this->take($other, $pool);
        $other = $this->take($other, $this->record('link'));
        self::assertSame([[null], [null]], [array_values(array_filter($this->originsOf($other, 'pools'), 'is_null')), array_values($this->originsOf($other, 'links'))]);
        $refused = $this->http('POST', $this->path($other) . '/preview', ['expected_revision' => $other['revision_no']]);
        self::assertGreaterThanOrEqual(400, $refused[0], 'Vazbu 60 000 nad čistých 55 000 Kč výpočet odmítne.');
        $other = $this->patch($other, 'funding-links', [$this->link(5500000)]);
        $preview = $this->preview($other);
        self::assertSame([['pool', 'support']], $this->reasons($preview), 'Shodný fond stojí na staré částce vratky; vazba je ručně jiná.');
        $this->walk('save', $other, replace: true);
        self::assertSame(['overwrite' => 1, 'same' => 1], $this->sorted($this->funding('pool', 'save', $other, true)['counts']));
        self::assertSame(0, $this->preview($other)['missing_funding']['count']);
    }

    public function testSavingAChangedPoolAloneDoesNotRevalidateItsOldLink(): void
    {
        $this->saveAll($this->example());
        $this->amount($this->refund, '30000.00');
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $other = $this->patch($other, 'decisions', [['source_id' => 'line:' . $this->refund, 'payload' => $this->grantPayload()]]);
        $this->walk('save', $other, replace: true);
        $other['revision_no'] = $this->funding('pool', 'apply', $other)['revision'];
        $other = $this->take($other, $this->record('pool', 'revenue|line:' . $this->grant));
        self::assertSame(['overwrite' => 1, 'same' => 1], $this->sorted($this->funding('pool', 'save', $other, true)['counts']));
        self::assertSame(['confirm' => 1], $this->funding('link', 'apply', $other)['counts']);
        self::assertSame([], $this->contents($other)['links']);
        self::assertSame(['supports_changed'], $this->changes($other, 'link'));
        $other = $this->take($other, $this->record('link'));
        self::assertSame([['link', 'support']], $this->reasons($this->preview($other)));
        self::assertSame(['overwrite' => 1], $this->funding('link', 'save', $other, true)['counts']);
        self::assertSame(0, $this->preview($other)['missing_funding']['count']);
    }

    /** Přijde o člena: fond i vazba k potvrzení, převzetí funguje, ale výpočet zaniklý řádek nepustí. */
    public function testTakenRecordWithAVanishedMemberDoesNotCalculate(): void
    {
        $this->saveAll($this->example());
        $this->deleteEntryOf($this->refund);
        $this->actor = $this->borek;
        $other = $this->open();
        $other['revision_no'] = $this->walk('apply', $other)['revision'];
        $pools = $this->funding('pool', 'apply', $other);
        self::assertSame([['source_id' => 'line:' . $this->refund, 'reason' => 'vanished']], $pools['plan']['items'][0]['reasons']);
        $other['revision_no'] = $pools['revision'];
        $record = $this->record('pool', 'revenue|line:' . $this->grant);
        [, $plan] = $this->http('POST', $this->path($other) . '/period-funding/take-plan', ['revision' => $other['revision_no'], 'record_id' => $record['id']]);
        self::assertSame([['source_id' => 'line:' . $this->refund, 'reason' => 'vanished', 'saved_cents' => -2000000, 'current_cents' => null]], $plan['changes']);
        $other = $this->take($other, $record);
        self::assertGreaterThanOrEqual(400, $this->http('POST', $this->path($other) . '/preview', ['expected_revision' => $other['revision_no']])[0]);
        $anchor = 'line:' . $this->grant;
        [$status, $body] = $this->http('PATCH', $this->path($other) . '/funding-pools/revenue/' . rawurlencode($anchor) . '/members',
            ['expected_revision' => $other['revision_no'], 'upserts' => [], 'deletes' => ['line:' . $this->refund]]);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame(200, $this->http('POST', $this->path($other) . '/preview', ['expected_revision' => $body['draft']['revision_no']])[0]);
    }

    /** Fond i vazba mají za vyřízené jen řádky uložené k období; bez nich se neuloží a řeknou proč. */
    public function testUnsavedDecisionsAndPoolsHoldBackFunding(): void
    {
        $draft = $this->example();
        [$status, $body] = $this->http('POST', $this->path($draft) . '/period-funding/pool/save-plan', ['revision' => $draft['revision_no'], 'key' => 'revenue|line:' . $this->grant]);
        self::assertSame([200, ['refused' => 1], ['unsaved', 'unsaved']], [$status, $body['counts'], array_column($body['items'][0]['reasons'], 'reason')]);
        [, $all] = $this->http('POST', $this->path($draft) . '/period-funding/pool/save-plan', ['revision' => $draft['revision_no']]);
        self::assertSame(['new' => 2], $all['counts'], 'Celý koncept počítá s uložením rozhodnutí, které předchází.');
        [, $links] = $this->http('POST', $this->path($draft) . '/period-funding/link/save-plan', ['revision' => $draft['revision_no']]);
        self::assertSame(['new' => 1], $links['counts']);
        $this->walk('save', $draft);
        $link = $this->funding('link', 'save', $draft);
        self::assertSame(['refused' => 1], $link['last']['counts']);
        self::assertSame(['pool_unsaved', 'pool_unsaved'], array_column($link['last']['items'][0]['reasons'], 'reason'));
    }

    /** Zrušený fond odebere u kolegy jen převzaté; zrušení předem řekne, kolik vazeb na něm stojí. */
    public function testCancelledPoolTakesItsLinksAlong(): void
    {
        $this->saveAll($this->example());
        $this->actor = $this->borek;
        $other = $this->applyAll($this->open());
        $pool = $this->record('pool', 'revenue|line:' . $this->grant);
        self::assertSame([1, 2, 8000000], [$pool['dependents'], $pool['row']['member_count'], $pool['row']['net_cents']]);
        $this->cancel('pool', $pool['id']);
        self::assertEqualsCanonicalizing([['pool', 'outdated'], ['link', 'support']], $this->reasons($this->preview($other)));
        $pools = $this->funding('pool', 'apply', $other);
        self::assertSame(['removed' => 1, 'same' => 1], $this->sorted($pools['counts']));
        $other['revision_no'] = $pools['revision'];
        $links = $this->funding('link', 'apply', $other);
        self::assertSame(['confirm_removed' => 1], $links['counts']);
        self::assertSame(['pool_cancelled'], $this->changes(['revision_no' => $links['revision']] + $other, 'link'));
        // Poslední obsah zrušeného fondu jde převzít a znovu uložit.
        $other['revision_no'] = $links['revision'];
        $other = $this->take($other, $this->record('pool', 'revenue|line:' . $this->grant, 'cancelled'));
        self::assertSame(['new' => 1, 'same' => 1], $this->sorted($this->funding('pool', 'save', $other)['counts']));
    }

    /** Seznam nepoužitých radí použít uložená jen tomu, komu to pomůže: ručně změněnému fondu by použití vazbu odebralo. */
    public function testListSaysWhatTheWholeDraftWouldSettle(): void
    {
        $this->saveAll($this->example());
        $this->actor = $this->borek;
        $other = $this->open();
        self::assertSame(['pool' => ['undecided', true], 'link' => ['undecided', true]], $this->settles($other));
        $other = $this->applyAll($other);
        self::assertSame([], $this->settles($other));
        $other = $this->patch($other, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => 'line:' . $this->grant, 'payload' => ['evidence' => 'Bořkův popis']]]);
        self::assertSame(['link' => ['pool_missing', false]], $this->settles($other));
        self::assertSame(['overwrite' => 1, 'same' => 1], $this->sorted($this->funding('pool', 'save', $other, true)['counts']));
        self::assertSame([], $this->settles($other), 'Po uložení fondu platí i vazba.');
    }

    /** Při změně postavení uložený fond v konceptu nedrží nic, proto z něj vznikne návrh přenosu. */
    public function testPostureChangeKeepsFundingAsProposals(): void
    {
        $draft = $this->example();
        $this->saveAll($draft);
        $this->amount($this->refund, '30000.00');
        $body = ['expected_revision' => $draft['revision_no'], 'profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']];
        [$status, $preview] = $this->http('POST', $this->path($draft) . '/restore-preview', $body);
        self::assertSame(200, $status, json_encode($preview));
        self::assertSame(0, $preview['counts']['period_kept']);
        self::assertSame(200, $this->http('POST', $this->path($draft) . '/restore', $body + ['plan_hash' => $preview['plan_hash']])[0]);
        $kinds = array_count_values(array_column($this->container->get(NonprofitTaxDraftRepository::class)->proposalPage($this->supplier, $draft['id']), 'record_kind'));
        self::assertSame([$preview['counts']['pool_review'], $preview['counts']['link_review']], [$kinds['pool'] ?? 0, $kinds['link'] ?? 0], json_encode($preview['counts']));
        self::assertGreaterThan(0, $kinds['pool'] ?? 0);
    }

    /** Fondy uložené pod jiným postavením se ukážou a jdou převzít i zrušit; ruční koncept bez identity je převezme také. */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testOtherPostureIsListedAndTakeable(bool $identity): void
    {
        $this->saveAll($this->example());
        $this->actor = $this->borek;
        $draft = $this->open($identity ? ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'] : null);
        if (!$identity) {
            $header = json_encode(['method' => ['mode' => 'documented_manual', 'evidence' => 'Syntetický výpočet', 'valid_from' => '2026-01-01'], 'profile' => ['kind' => 'documented', 'evidence' => 'Syntetický podklad']]);
            $this->pdo->prepare('UPDATE nonprofit_tax_drafts SET header_json=? WHERE supplier_id=? AND id=?')->execute([$header, $this->supplier, $draft['id']]);
        }
        [$status, $missing] = $this->http('GET', $this->path($draft) . '/period-funding/missing');
        self::assertSame([200, 3, ['other_posture']], [$status, $missing['count'], array_values(array_unique(array_column($missing['rows'], 'reason')))]);
        $draft = $this->take($draft, $this->record('link'));
        self::assertSame(2, $this->http('GET', $this->path($draft) . '/period-funding/missing')[1]['count']);
        $this->cancel('pool');
        self::assertSame(0, $this->http('GET', $this->path($draft) . '/period-funding/missing')[1]['count']);
    }

    /** Přerušené použití nechá fond chybějící, nikdy neúplný, a další dávky ho dokončí. */
    public function testInterruptedReplacementNeverLeavesAPartialPool(): void
    {
        $draft = $this->example();
        $this->saveAll($draft);
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $anchor = 'line:' . $this->grant;
        $other = $this->patch($other, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => $anchor, 'payload' => ['evidence' => 'Bořkův fond']]]);
        $other = $this->patch($other, 'funding-pools/revenue/' . rawurlencode($anchor) . '/members', [$anchor]);
        self::assertEquals(['manual' => 1, 'write' => 1], $this->http('POST', $this->path($other) . '/period-funding/pool/apply-plan', ['revision' => $other['revision_no'], 'replace' => false])[1]['counts']);
        [, $plan] = $this->http('POST', $this->path($other) . '/period-funding/pool/apply-plan', ['revision' => $other['revision_no'], 'replace' => true]);
        $body = ['replace' => true, 'expected_head' => $plan['head'], 'check' => $plan['check']];
        [$status, $first] = $this->http('POST', $this->path($other) . '/period-funding/pool/apply', ['revision' => $other['revision_no']] + $body);
        self::assertSame([200, 2], [$status, $first['remaining']]);
        self::assertSame([], $this->contents($other)['members'], 'Nejdřív odejde starý fond celý.');
        $other['revision_no'] = $first['revision'];
        self::assertSame(3, $this->http('GET', $this->path($other) . '/period-funding/missing')[1]['count']);
        [, $second] = $this->http('POST', $this->path($other) . '/period-funding/pool/apply', ['revision' => $other['revision_no']] + $body);
        self::assertSame(0, $second['remaining']);
        self::assertSame($this->contents($draft)['members'], $this->contents($other)['members']);
    }

    /** Jiná uznatelná část nákladu pošle vazbu k potvrzení a zastaví potvrzení se starým překryvem. */
    public function testChangedDeductiblePartSendsTheLinkForReview(): void
    {
        $this->saveAll($this->example());
        $this->actor = $this->borek;
        $other = $this->applyAll($this->open());
        $other = $this->patch($other, 'decisions', [['source_id' => 'line:' . $this->cost, 'payload' => $this->cost(3000000)]]);
        self::assertContains(['link', 'support'], $this->reasons($this->http('GET', $this->path($other) . '/period-funding/missing')[1]));
        [, $plan] = $this->http('POST', $this->path($other) . '/period-funding/take-plan', ['revision' => $other['revision_no'], 'record_id' => $this->record('link')['id']]);
        self::assertSame([['source_id' => 'line:' . $this->cost, 'reason' => 'differs', 'saved_cents' => 7000000, 'current_cents' => 7000000]], $plan['changes']);
        self::assertSame([7000000, 3000000], [$plan['cost']['saved']['deductible_cents'], $plan['cost']['current']['deductible_cents']]);
    }

    private const string OVERLAP_REFUSED = 'U částečně uznatelného nákladu musí být doložen překryv financované a uznatelné části.';

    /** Prázdné pole formuláře (null) údaj neodešle: u částečně uznatelného nákladu ho výpočet vyžádá, zadaná nula je tvrzení. */
    #[\PHPUnit\Framework\Attributes\TestWith([600000, null, null])]
    #[\PHPUnit\Framework\Attributes\TestWith([600000, 0, 600000])]
    #[\PHPUnit\Framework\Attributes\TestWith([600000, 100000, 500000])]
    #[\PHPUnit\Framework\Attributes\TestWith([600000, 300000, 300000])]
    #[\PHPUnit\Framework\Attributes\TestWith([1000000, null, 700000])]
    #[\PHPUnit\Framework\Attributes\TestWith([0, null, 0])]
    public function testDeductiblePartOfTheDrawdown(int $deductible, ?int $overlap, ?int $expected): void
    {
        $draft = $this->partial($deductible, $overlap);
        if ($expected === null) $this->assertOverlapRefused($draft);
        else self::assertSame($expected, $this->deductibleCost($this->preview($draft)));
    }

    /** Náklad rozhodnutý později jako uznatelný jen zčásti si chybějící údaj vyžádá; po úpravě vazby projde a vymazání údaj odebere. */
    public function testLaterPartialDecisionAsksForTheDeductiblePart(): void
    {
        $draft = $this->partial(1000000, null);
        self::assertSame(700000, $this->deductibleCost($this->preview($draft)));
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $this->cost, 'payload' => $this->cost(600000)]]);
        $this->assertOverlapRefused($draft);
        $draft = $this->patch($draft, 'funding-links', [$this->drawdown(300000)]);
        self::assertSame(300000, $this->deductibleCost($this->preview($draft)));
        $this->assertOverlapRefused($this->patch($draft, 'funding-links', [$this->drawdown(null)]));
    }

    /** Chybí-li údaj u dvou vazeb, chyba uvede vždy první v pořadí zdroj, náklad bez ohledu na pořadí zápisu. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testMissingDeductiblePartNamesTheFirstCost(bool $reversed): void
    {
        $draft = $this->partial(600000, 0);
        $first = $this->cost;
        $second = $this->line('518', '10000.00', 'debit');
        $draft = $this->restore($draft);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $second, 'payload' => $this->cost(600000)]]);
        $links = [$this->drawdown(null, 100000), ['cost_id' => 'line:' . $second] + $this->drawdown(null, 100000)];
        foreach ($reversed ? array_reverse($links) : $links as $link) $draft = $this->patch($draft, 'funding-links', [$link]);
        // Vazby se řadí textově podle id řádku.
        $this->cost = strcmp('line:' . $first, 'line:' . $second) < 0 ? $first : $second;
        $this->assertOverlapRefused($draft);
    }

    /** Záznam období přenese vazbu bez údaje i se zadanou nulou beze změny; oprava vazby z období je ruční. */
    #[\PHPUnit\Framework\Attributes\TestWith([null])]
    #[\PHPUnit\Framework\Attributes\TestWith([0])]
    public function testPeriodRecordKeepsTheDeductiblePartAsStated(?int $overlap): void
    {
        $draft = $this->partial(600000, $overlap);
        $this->walk('save', $draft);
        self::assertSame(['new' => 1], $this->funding('link', 'save', $draft)['counts']);
        self::assertSame($overlap === null ? [] : ['deductible_funded_cents' => 0], array_intersect_key($this->record('link')['payload'], ['deductible_funded_cents' => 1]));
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open(self::NARROW));
        $other['revision_no'] = $this->funding('link', 'apply', $other)['revision'];
        self::assertSame($this->contents($draft)['links'], $this->contents($other)['links']);
        self::assertNotSame([null], $this->originsOf($other, 'links'));
        if ($overlap === null) $this->assertOverlapRefused($other);
        else self::assertSame([600000, 1], [$this->deductibleCost($preview = $this->preview($other)), count($preview['warnings'])]);
        $other = $this->patch($other, 'funding-links', [$this->drawdown(100000)]);
        self::assertSame([null], $this->originsOf($other, 'links'));
        self::assertSame(500000, $this->deductibleCost($this->preview($other)));
    }

    /** Náhled upozorní na nulu jen tam, kde zdroj náklad krátí, náklad je uznatelný zčásti a překryv mohl být i vyšší. */
    #[\PHPUnit\Framework\Attributes\TestWith([600000, 0, true, 'narrow_vpp'])]
    #[\PHPUnit\Framework\Attributes\TestWith([600000, 100000, false, 'narrow_vpp'])]
    #[\PHPUnit\Framework\Attributes\TestWith([1000000, 0, false, 'narrow_vpp'])]
    #[\PHPUnit\Framework\Attributes\TestWith([0, 0, false, 'narrow_vpp'])]
    #[\PHPUnit\Framework\Attributes\TestWith([600000, 0, false, 'non_vpp'])]
    public function testPreviewWarnsAboutAZeroDeductiblePart(int $deductible, int $overlap, bool $warned, string $posture): void
    {
        $preview = $this->preview($this->partial($deductible, $overlap, $posture));
        self::assertSame($warned ? [['code' => 'funding_zero_overlap', 'account_code' => '518', 'count' => 1, 'amount_cents' => 300000,
            'rows' => [['source_id' => 'line:' . $this->cost, 'funding_source_id' => 'line:' . $this->grant, 'amount_cents' => 300000, 'max_cents' => 300000]]]] : [], $preview['warnings']);
        if ($warned) self::assertEqualsCanonicalizing(['line:' . $this->cost, 'line:' . $this->grant], array_keys($preview['lines']));
    }

    /** Hodnota mimo meze nese touž chybu jako chybějící, navíc s přípustným rozsahem; čerpání nad náklad ukáže na částku. */
    #[\PHPUnit\Framework\Attributes\TestWith([500000, 0, 'deductible_funded_cents', 100000, 500000])]
    #[\PHPUnit\Framework\Attributes\TestWith([300000, 400000, 'deductible_funded_cents', 0, 300000])]
    #[\PHPUnit\Framework\Attributes\TestWith([1100000, 600000, 'amount_cents', null, null])]
    public function testDeductiblePartOutOfRangeNamesTheRange(int $amount, int $overlap, string $field, ?int $min, ?int $max): void
    {
        $draft = $this->partial(600000, 0);
        $draft = $this->patch($draft, 'funding-links', [$this->drawdown($overlap, $amount)]);
        [$status, $body] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame([422, self::OVERLAP_REFUSED, $field, $min, $max], [$status, $body['error']['message'], $body['error']['field'],
            $body['error']['deductible_min_cents'] ?? null, $body['error']['deductible_max_cents'] ?? null]);
    }

    /** Rozsah z chyby platí pro samotnou vazbu: dvě čerpání po 3 000 potřebují dohromady aspoň 2 000. */
    public function testRangeOfOneDrawdownDoesNotReplaceTheTotal(): void
    {
        $draft = $this->partial(600000, 0);
        $this->grant = $this->line('648', '3000.00');
        $draft = $this->restore($draft);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $this->grant, 'payload' => $this->grantPayload()]]);
        $draft = $this->patch($draft, 'funding-links', [$this->drawdown(null)]);
        $this->assertOverlapRefused($draft);
        $draft = $this->patch($draft, 'funding-links', [$this->drawdown(199999)]);
        [$status, $body] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame([422, 'Financovaná neuznatelná část nákladu je mezi zdroji nebo opravami použita opakovaně.'], [$status, $body['error']['message']]);
        self::assertSame(400000, $this->deductibleCost($this->preview($this->patch($draft, 'funding-links', [$this->drawdown(200000)]))));
    }

    /** Dvě nuly na jednom nákladu: rozsah má každá vazba svůj a obě horní meze lze zadat zároveň. */
    public function testZeroWarningGivesEachDrawdownItsOwnRange(): void
    {
        $draft = $this->patch($this->partial(600000, 0), 'funding-links', [$this->drawdown(0, 200000)]);
        $first = $this->grant;
        $this->grant = $this->line('648', '1000.00');
        $draft = $this->restore($draft);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $this->grant, 'payload' => $this->grantPayload()]]);
        $draft = $this->patch($draft, 'funding-links', [$this->drawdown(0, 100000)]);
        self::assertEqualsCanonicalizing([200000, 100000], array_column($this->preview($draft)['warnings'][0]['rows'], 'max_cents'));
        $draft = $this->patch($draft, 'funding-links', [$this->drawdown(100000, 100000)]);
        $this->grant = $first;
        $preview = $this->preview($this->patch($draft, 'funding-links', [$this->drawdown(200000, 200000)]));
        self::assertSame([300000, []], [$this->deductibleCost($preview), $preview['warnings']]);
    }

    /** Zdroj krátí náklad i jako osvobozený dar a jako dar, o kterém rozhodl až roční test: 3 000 proti nákladu 8 000. */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testZeroWarningCoversExemptAndTestedGifts(bool $exempt): void
    {
        $draft = $this->partial(600000, 0);
        $loss = 'line:' . $this->line('518', '8000.00', 'debit');
        $draft = $this->restore($draft);
        $facts = $exempt ? ['claim_exemption' => true, 'qualifying_purpose' => true, 'election_evidence' => 'Syntetická volba']
            : ['claim_exemption' => false, 'asset_purpose' => false, 'income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => 'Syntetické přiřazení'];
        $draft = $this->patch($draft, 'decisions', [
            ['source_id' => 'line:' . $this->grant, 'payload' => ['title' => 'gift', 'evidence' => 'Syntetická darovací smlouva', 'facts' => $facts]],
            ['source_id' => $loss, 'payload' => ['title' => 'nonbusiness_cost'] + $this->cost(800000)]]);
        self::assertSame([[300000]], array_map(static fn (array $warning): array => array_column($warning['rows'], 'max_cents'), $this->preview($draft)['warnings']));
    }

    /** Oprava nákladu zužuje rozsah celého fondu: čistý náklad 5 000 je po dobropisu celý uznatelný, nula už tedy neprojde. */
    public function testCreditNoteInTheCostPoolNarrowsTheAcceptedPart(): void
    {
        $draft = $this->partial(600000, 0);
        $credit = 'line:' . $this->line('518', '5000.00');
        $anchor = 'line:' . $this->cost;
        $draft = $this->restore($draft);
        $draft = $this->patch($draft, 'decisions', [['source_id' => $credit, 'payload' => $this->cost(-100000)]]);
        $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'expense', 'anchor' => $anchor, 'payload' => ['evidence' => 'Syntetický dobropis']]]);
        $draft = $this->patch($draft, 'funding-pools/expense/' . rawurlencode($anchor) . '/members', [$anchor, $credit]);
        [$status, $body] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame([422, $anchor, 300000], [$status, $body['error']['source_id'], $body['error']['correction_excess_cents'] ?? null]);
        self::assertSame(300000, $this->preview($this->patch($draft, 'funding-links', [$this->drawdown(300000)]))['summary']['cost_addbacks_cents']);
    }

    /** Údaj null zapsaný jiným klientem znamená nezadáno, stejně jako chybějící klíč. */
    public function testNullDeductiblePartIsMissing(): void
    {
        $draft = $this->partial(600000, 0);
        $link = $this->drawdown(null);
        $link['payload']['deductible_funded_cents'] = null;
        $this->assertOverlapRefused($this->patch($draft, 'funding-links', [$link]));
    }

    /** Rozsah je jen za samotnou vazbu: upozornění zůstane i u nuly, kterou vynutila jiná vazba s celou uznatelnou částí. */
    public function testZeroWarningIgnoresTheOtherDrawdowns(): void
    {
        $draft = $this->partial(200000, 0);
        $first = 'line:' . $this->grant;
        $this->grant = $this->line('648', '2000.00');
        $draft = $this->restore($draft);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $this->grant, 'payload' => $this->grantPayload()]]);
        $preview = $this->preview($this->patch($draft, 'funding-links', [$this->drawdown(200000, 200000)]));
        self::assertSame(0, $this->deductibleCost($preview));
        self::assertSame([[$first, 200000]], array_map(static fn (array $row): array => [$row['funding_source_id'], $row['max_cents']], $preview['warnings'][0]['rows']));
    }

    /** Náklad, který roční test vyřadil z předmětu daně, zůstává v upozornění: vyšší překryv výsledek testu mění. */
    public function testZeroWarningKeepsTheCostThatTheAnnualTestLeftOut(): void
    {
        $draft = $this->partial(600000, 0);
        $income = 'line:' . $this->line('602', '4000.00');
        $draft = $this->restore($draft);
        $draft = $this->patch($draft, 'decisions', [
            ['source_id' => 'line:' . $this->cost, 'payload' => ['title' => 'nonbusiness_cost'] + $this->cost(600000)],
            ['source_id' => $income, 'payload' => ['title' => 'nonbusiness', 'evidence' => 'Syntetické vstupné']]]);
        $preview = $this->preview($draft);
        self::assertSame(1000000, $preview['summary']['cost_addbacks_cents']);
        self::assertSame([300000], array_column($preview['warnings'][0]['rows'], 'max_cents'));
        // Výnos 4 000 proti nákladu 6 000 je mimo předmět daně, po překryvu 3 000 proti 3 000 už ne.
        $preview = $this->preview($this->patch($draft, 'funding-links', [$this->drawdown(300000)]));
        self::assertSame([700000, []], [$preview['summary']['cost_addbacks_cents'], $preview['warnings']]);
    }

    /** Každý účet nákladu má vlastní upozornění. */
    public function testZeroWarningIsSplitByAccount(): void
    {
        $draft = $this->partial(600000, 0);
        $other = $this->line('501', '100.00', 'debit');
        $draft = $this->restore($draft);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $other, 'payload' => $this->cost(5000)]]);
        $draft = $this->patch($draft, 'funding-links', [$this->drawdown(0, 100000), ['cost_id' => 'line:' . $other] + $this->drawdown(0, 1000)]);
        self::assertSame([['501', 1, 1000], ['518', 1, 100000]],
            array_map(static fn (array $row): array => [$row['account_code'], $row['count'], $row['amount_cents']], $this->preview($draft)['warnings']));
    }

    /** Upozornění vypíše nejvýš 20 vazeb, počet a součet jsou za všechny. */
    public function testZeroWarningSumsAllLinksAndListsTwenty(): void
    {
        $draft = $this->partial(600000, 0);
        $costs = [];
        for ($i = 0; $i < 21; $i++) $costs[] = $this->line('518', '100.00', 'debit');
        $draft = $this->restore($draft);
        $draft = $this->patch($draft, 'decisions', array_map(fn (int $cost): array => ['source_id' => 'line:' . $cost, 'payload' => $this->cost(5000)], $costs));
        $draft = $this->patch($draft, 'funding-links', [$this->drawdown(0, 100000), ...array_map(fn (int $cost): array => ['cost_id' => 'line:' . $cost] + $this->drawdown(0, 1000), $costs)]);
        [$warning] = $this->preview($draft)['warnings'];
        self::assertSame([22, 121000, 20], [$warning['count'], $warning['amount_cents'], count($warning['rows'])]);
    }

    /** Upozornění nemění otisky ani souhrn náhledu a potvrzení neblokuje; tentýž výpočet bez něj dá totéž. */
    public function testZeroWarningLeavesHashesAndConfirmationUnchanged(): void
    {
        $draft = $this->partial(600000, 0);
        $preview = $this->preview($draft);
        self::assertCount(1, $preview['warnings']);

        $drafts = $this->container->get(NonprofitTaxDraftRepository::class);
        $sources = $this->container->get(J6CurrentProviderFactory::class);
        $plain = new J6PlainPreviewSink($this->container->get(J6PreviewCache::class)->createSink(new J6PreviewIdentity($this->actor, $this->supplier,
            $this->period, $draft['id'], $draft['revision_no'], $draft['source_input_hash'])));
        $receipt = $this->container->get(J6AuthoritativeCalculator::class)->calculate($sources->create($this->supplier, $this->period, true, $sources->draftRules($draft, true)),
            new DraftJ6DecisionProvider($drafts, new J6DraftContext($this->supplier, $this->period, $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash'])), $plain);
        self::assertSame([], $receipt->warnings);
        self::assertSame([$receipt->rootHashes, $receipt->counts, $receipt->summary, $receipt->header->previewHash()],
            [$preview['root_hashes'], $preview['counts'], $preview['summary'], $preview['preview_hash']]);

        [$status, $confirmed] = $this->confirm($draft, $preview, consent: false);
        self::assertSame(200, $status, json_encode($confirmed));
        self::assertStringNotContainsString('funding_zero_overlap', json_encode($confirmed));
    }

    /** Panel Financování u každého fondu a vazby ukáže stav proti období. */
    public function testDraftPagesSayHowTheyRelateToThePeriod(): void
    {
        $draft = $this->example();
        $pool = 'revenue|line:' . $this->grant;
        self::assertSame('none', $this->states($draft, 'funding-pools')[$pool]);
        $this->saveAll($draft);
        self::assertSame('same', $this->states($draft, 'funding-pools')[$pool]);
        self::assertSame(['same'], array_values($this->states($draft, 'funding-links')));
        $draft = $this->patch($draft, 'funding-links', [$this->link(1000000)]);
        self::assertSame(['differs'], array_values($this->states($draft, 'funding-links')));
        $draft = $this->take($draft, $this->record('link'), true);
        self::assertSame(['equal'], array_values($this->states($draft, 'funding-links')));
        $draft = $this->take($draft, $this->record('pool', $pool));
        self::assertSame('equal', $this->states($draft, 'funding-pools')[$pool]);
        foreach (['pool', 'link'] as $kind) $this->cancel($kind);
        self::assertSame(['cancelled'], array_values($this->states($draft, 'funding-links')));
        $states = $this->states($draft, 'funding-pools');
        self::assertSame('cancelled', $states[$pool]);
        unset($states[$pool]);
        self::assertSame(['outdated'], array_values(array_unique($states)));
    }

    /** Uložení jen části řádků předem řekne, které uložené fondy a vazby tím přestanou platit. */
    public function testScopedSaveNamesTheFundingItInvalidates(): void
    {
        $draft = $this->example();
        $this->saveAll($draft);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $this->refund, 'payload' => ['evidence' => 'Jiná smlouva'] + $this->grantPayload()]]);
        $scope = ['source_ids' => ['line:' . $this->refund]];
        self::assertSame(['pool' => ['revenue|line:' . $this->grant], 'link' => [$this->link(0)['source_id'] . '|' . $this->link(0)['cost_id']]], $this->plan('save', $draft, $scope + ['replace' => true])['affected_funding']);
        self::assertSame(['pool' => [], 'link' => []], $this->plan('save', $draft, ['source_ids' => ['line:' . $this->cost], 'replace' => true])['affected_funding']);
    }

    /** Zrušené v jednom seznamu: rozhodnutí s dokladem, fond i vazba. */
    public function testCancelledListMixesDecisionsAndFunding(): void
    {
        $this->saveAll($this->example());
        foreach (['decision', 'pool', 'link'] as $kind) $this->cancel($kind);
        $rows = $this->records('all', 'cancelled');
        self::assertSame(['decision' => 4, 'link' => 1, 'pool' => 2], $this->sorted(array_count_values(array_column($rows, 'record_kind'))));
        foreach ($rows as $row) self::assertArrayHasKey($row['record_kind'] === 'decision' ? 'entry' : 'entries', $row);
    }

    /** Převzetí nepřepíše vlastní ruční záznam bez potvrzení a řádek nedá do dvou fondů. */
    public function testTakeRespectsManualRecordsAndMembersElsewhere(): void
    {
        $this->saveAll($this->example());
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $other = $this->patch($other, 'funding-links', [$this->link(1000000)]);
        $link = $this->record('link');
        $take = fn (array $draft, array $record, bool $replace): array => $this->http('POST', $this->path($draft) . '/period-funding/take',
            ['revision' => $draft['revision_no'], 'record_id' => $record['id'], 'replace' => $replace, 'expected_head' => $this->head()]);
        self::assertSame([409, 'nonprofit_tax_period_funding_manual'], $this->codes($take($other, $link, false)));
        self::assertTrue($this->http('POST', $this->path($other) . '/period-funding/take-plan', ['revision' => $other['revision_no'], 'record_id' => $link['id']])[1]['replaces']);
        $other = $this->take($other, $link, true);
        $anchor = 'line:' . $this->refund;
        $other = $this->patch($other, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => $anchor, 'payload' => ['evidence' => 'Bořkův fond']]]);
        $other = $this->patch($other, 'funding-pools/revenue/' . rawurlencode($anchor) . '/members', [$anchor]);
        $pool = $this->record('pool', 'revenue|line:' . $this->grant);
        self::assertSame([409, 'nonprofit_tax_period_funding_conflict'], $this->codes($take($other, $pool, true)));
        $plan = $this->http('POST', $this->path($other) . '/period-funding/take-plan', ['revision' => $other['revision_no'], 'record_id' => $pool['id']])[1];
        self::assertSame(['revenue|' . $anchor], $plan['conflicts']);
        self::assertArrayHasKey($anchor, $plan['entries'], 'Střet pojmenuje doklad, ne číslo řádku.');
        // Starší verze záznamu převzít nejde.
        $this->cancel('link');
        self::assertSame([409, 'nonprofit_tax_period_records_changed'], $this->codes($take($other, $link, true)));
    }

    /** Obnova: fond a vazba držené u období návrh nedostanou, ruční ano a zrušené se stavem uložené verze. */
    public function testRestoreLeavesFundingToThePeriod(): void
    {
        $draft = $this->example();
        $this->saveAll($draft);
        $this->amount($this->refund, '30000.00');
        $preview = function (array $draft): array {
            [$status, $body] = $this->http('POST', $this->path($draft) . '/restore-preview', ['expected_revision' => $draft['revision_no']]);
            self::assertSame(200, $status, json_encode($body));
            return array_intersect_key($body['counts'], array_flip(['pool_review', 'link_review', 'proposals', 'period_kept']));
        };
        self::assertEquals(['pool_review' => 1, 'link_review' => 1, 'proposals' => 0, 'period_kept' => 3], $preview($draft), 'Vratka, fond a vazba zůstávají u období.');
        $this->cancel('link');
        $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => 'line:' . $this->grant, 'payload' => ['evidence' => 'Jiný popis']]]);
        self::assertEquals(['pool_review' => 1, 'link_review' => 1, 'proposals' => 2, 'period_kept' => 1], $preview($draft));
        $draft = $this->restore($draft);
        $proposals = $this->container->get(NonprofitTaxDraftRepository::class)->proposalPage($this->supplier, $draft['id']);
        self::assertSame(['link' => 'superseded', 'pool' => null], $this->sorted(array_map(static fn (array $detail): ?string => $detail['period_record'] ?? null, array_column($proposals, 'detail', 'record_kind'))));
    }

    /** Fond se zdrojem z dřívějška se přenese i při změně postavení, jeho původ v rozhodnutích období ale ne. */
    public function testPostureChangeClearsFundingOrigins(): void
    {
        [$draft] = $this->priorYear();
        self::assertCount(1, array_filter($this->originsOf($draft, 'pools')));
        $body = ['expected_revision' => $draft['revision_no'], 'profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']];
        [$status, $preview] = $this->http('POST', $this->path($draft) . '/restore-preview', $body);
        self::assertSame([200, 1], [$status, $preview['counts']['pool_carried'] ?? null], json_encode($preview));
        [$status, $restored] = $this->http('POST', $this->path($draft) . '/restore', $body + ['plan_hash' => $preview['plan_hash']]);
        self::assertSame(200, $status, json_encode($restored));
        self::assertSame([null], $this->originsOf($draft, 'pools'));
    }

    /** Čerpání modulu fondů na týž náklad mění jeho uznatelnou část: vazba uložená předtím jde k potvrzení, fondy ne. */
    public function testCapitalReleaseOnTheCostSendsTheLinkForReview(): void
    {
        $this->saveAll($this->example());
        [$receipt, $release] = $this->releaseThroughCapital(1000000);
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $pools = $this->funding('pool', 'apply', $other);
        self::assertSame(['write' => 2], $pools['counts']);
        $other['revision_no'] = $pools['revision'];
        $links = $this->funding('link', 'apply', $other);
        self::assertSame(['confirm' => 1], $links['counts']);
        self::assertSame([['source_id' => 'line:' . $release, 'reason' => 'undecided']], $links['plan']['items'][0]['reasons']);
        self::assertSame(['link' => ['undecided', false]], $this->settles($other), 'Nové čerpání u období rozhodnutí nemá, použití celého konceptu nepomůže.');
        [$status, $plan] = $this->http('POST', $this->path($other) . '/period-funding/take-plan', ['revision' => $other['revision_no'], 'record_id' => $this->record('link')['id']]);
        self::assertSame(200, $status, json_encode($plan));
        self::assertSame([['source_id' => 'line:' . $release, 'reason' => 'added', 'saved_cents' => null, 'current_cents' => 1000000]], $plan['changes']);
        self::assertSame([0, 1000000], [$plan['cost']['saved']['released_cents'], $plan['cost']['current']['released_cents']]);
        $gift = ['title' => 'gift', 'evidence' => 'Syntetický dar'];
        $other = $this->patch($other, 'decisions', [
            ['source_id' => 'line:' . $receipt, 'payload' => $gift + ['facts' => ['claim_exemption' => true, 'qualifying_purpose' => true, 'election_evidence' => 'Syntetická volba']]],
            ['source_id' => 'line:' . $release, 'payload' => $gift + ['facts' => ['claim_exemption' => true, 'receipt' => ['line_id' => $receipt]]]]]);
        $other = $this->take($other, $this->record('link'));
        $this->walk('save', $other);
        self::assertSame(['overwrite' => 1], $this->funding('link', 'save', $other, true)['counts']);
        self::assertSame(1000000, $this->record('link')['row']['released_cents']);
    }

    /**
     * Na fakturu převzatou z dřívějšího programu čerpá modul fondů a její dobropis je ve fondu jen z oprav, který tvrdí, že se na
     * ni nečerpá. Vazba to vyvrací, potvrzení proto fond odmítne; ve společném fondu s fakturou projde.
     */
    public function testCorrectionPoolRefusesCreditNoteOfCostPaidByCapitalFund(): void
    {
        $draft = $this->example();
        [$paid, $foreign] = [$this->line('518', '60000.00', 'debit'), $this->line('518', '50000.00', 'debit')];
        $this->invoiced($this->cost, $this->credit);
        [$receipt, $release] = $this->releaseThroughCapital(1000000);
        $draft = $this->restore($draft);
        $gift = ['title' => 'gift', 'evidence' => 'Syntetický dar'];
        $draft = $this->patch($draft, 'activities', [$this->activity($this->kind)]);
        $draft = $this->patch($draft, 'decisions', [
            ['source_id' => 'line:' . $paid, 'payload' => $this->cost(6000000)], ['source_id' => 'line:' . $foreign, 'payload' => $this->cost(5000000)],
            ['source_id' => 'line:' . $receipt, 'payload' => $gift + ['facts' => ['claim_exemption' => false, 'asset_purpose' => false, 'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetické přiřazení']]],
            ['source_id' => 'line:' . $release, 'payload' => $gift + ['facts' => ['claim_exemption' => false, 'asset_purpose' => false, 'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetické přiřazení', 'receipt' => ['line_id' => $receipt]]]]]);
        $draft = $this->patch($draft, 'funding-links', $links = [['source_id' => 'line:' . $this->grant, 'cost_id' => 'line:' . $paid, 'payload' => ['amount_cents' => 6000000, 'evidence' => 'Syntetické použití']]],
            [['source_id' => 'line:' . $this->grant, 'cost_id' => 'line:' . $this->cost]]);
        $draft = $this->patch($draft, 'funding-pools', [], [['pool_kind' => 'expense', 'anchor' => 'line:' . $this->cost]]);
        $pooled = function (int $anchor, array $members) use (&$draft): array {
            $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'expense', 'anchor' => 'line:' . $anchor, 'payload' => ['evidence' => 'Syntetický fond']]]);
            $draft = $this->patch($draft, 'funding-pools/expense/' . rawurlencode('line:' . $anchor) . '/members', array_map(static fn (int $id): string => 'line:' . $id, $members));
            $preview = $this->preview($draft);
            return $this->http('POST', $this->path($draft) . '/confirm', $this->confirmBody($draft, $preview, 'synthetic-' . $anchor));
        };
        // Chybu evidence modulu fondů potvrzení vrátí s jejím kódem i bez financování, ne jako chybu serveru.
        $rate = fn (string $value) => $this->pdo->exec("UPDATE journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id JOIN nonprofit_capital_events ev ON ev.entry_id=l.entry_id
            SET l.amount_foreign={$value} WHERE ev.id={$this->event} AND a.account_code LIKE '9%'");
        $draft = $this->patch($draft, 'funding-links', [], [['source_id' => 'line:' . $this->grant, 'cost_id' => 'line:' . $paid]]);
        self::assertSame(1, $rate('1'));
        [$status, $broken] = $pooled($this->credit, [$this->credit]);
        self::assertSame([409, 'nonprofit_capital_changed'], [$status, $broken['error']['code'] ?? null]);
        $rate('NULL');
        $draft = $this->patch($draft, 'funding-links', $links);
        $draft = $this->patch($draft, 'funding-pools', [], [['pool_kind' => 'expense', 'anchor' => 'line:' . $this->credit]]);
        // Fond s cizím nehrazeným nákladem tvrdí totéž jako fond jen z oprav.
        foreach ([[$this->credit], [$foreign, $this->credit]] as $members) {
            [$status, $refused] = $pooled($members[0], $members);
            self::assertSame([409, 'nonprofit_tax_funding_native_credit_note', 'line:' . $this->cost, ['line:' . $this->credit]],
                [$status, $refused['error']['code'], $refused['error']['source_id'], $refused['error']['missing_source_ids']]);
            $draft = $this->patch($draft, 'funding-pools', [], [['pool_kind' => 'expense', 'anchor' => 'line:' . $members[0]]]);
        }
        [$status, $body] = $pooled($this->cost, [$this->cost, $this->credit]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Posouzení bez financování, náklad 70 000 krátí osvobozené čerpání modulu fondů 10 000 a mimo fondy je nenavázaná oprava −5 000.
     * U plně uznatelného nákladu na ni náhled upozorní, u částečně uznatelného ji odmítne. Ve fondu jen z oprav projde.
     */
    public function testCorrectionBesideCapitalReleaseWarnsOrNeedsPool(): void
    {
        [$this->cost, $this->credit] = [$this->line('518', '70000.00', 'debit'), $this->line('518', '5000.00')];
        [$receipt, $release] = $this->releaseThroughCapital(1000000);
        $exempt = ['claim_exemption' => true, 'qualifying_purpose' => true, 'election_evidence' => 'Syntetická volba'];
        $gift = ['title' => 'gift', 'evidence' => 'Syntetický dar'];
        $decisions = fn (int $deductible): array => [['source_id' => 'line:' . $this->cost, 'payload' => $this->cost($deductible)], ['source_id' => 'line:' . $this->credit, 'payload' => $this->cost(-500000)],
            ['source_id' => 'line:' . $receipt, 'payload' => $gift + ['facts' => $exempt]], ['source_id' => 'line:' . $release, 'payload' => $gift + ['facts' => $exempt + ['receipt' => ['line_id' => $receipt]]]]];
        $draft = $this->patch($this->open(['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']), 'activities', [$this->activity($this->kind)]);
        $preview = $this->preview($draft = $this->patch($draft, 'decisions', $decisions(7000000)));
        $listed = ['account_code' => '518', 'count' => 1, 'amount_cents' => -500000, 'rows' => [['source_id' => 'line:' . $this->credit, 'amount_cents' => -500000]]];
        self::assertSame([['code' => 'funding_correction_beside_capital'] + $listed], $preview['warnings']);
        self::assertArrayHasKey('line:' . $this->credit, $preview['lines']);
        $draft = $this->patch($draft, 'decisions', $decisions(4000000));
        [$status, $refused] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame([422, 'nonprofit_tax_review_required', 'line:' . $this->credit], [$status, $refused['error']['code'], $refused['error']['source_id']]);
        self::assertStringContainsString('není v žádném fondu nákladů', $refused['error']['message']);
        $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'expense', 'anchor' => 'line:' . $this->credit, 'payload' => ['evidence' => 'Syntetický fond oprav']]]);
        $draft = $this->patch($draft, 'funding-pools/expense/' . rawurlencode('line:' . $this->credit) . '/members', ['line:' . $this->credit]);
        $preview = $this->preview($draft);
        self::assertSame([['code' => 'funding_unfunded_correction'] + $listed], $preview['warnings']);
        [$status, $body] = $this->http('POST', $this->path($draft) . '/confirm', $this->confirmBody($draft, $preview, 'synthetic-capital'));
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Posouzení bez financování, zčásti uznatelný náklad krátí modul fondů a navázaný dobropis má jinou činnost. Patří k nákladu faktury v té
     * činnosti; stornovaný řádek faktury jím není, i když se v podkladech se stornem nevyruší.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['none', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['reversed', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['own', true])]
    public function testCreditNoteOfCapitalPaidInvoiceInOtherActivity(string $sibling, bool $passes): void
    {
        $second = $this->dimension('ACT2');
        [$this->cost, $this->credit] = [$this->line('518', '70000.00', 'debit'), $this->line('518', '5000.00', kind: $second)];
        $this->invoiced($this->cost, $this->credit);
        $costs = [$this->cost => 4000000, $this->credit => -500000];
        if ($sibling !== 'none') {
            $costs[$other = $this->line('518', '6000.00', 'debit', $second)] = 600000;
            $invoice = (int) $this->pdo->query("SELECT doc_id FROM journal_document_postings WHERE entry_id={$this->entryOf($this->cost)}")->fetchColumn();
            $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id,doc_type,doc_id,entry_id) VALUES(?,'purchase_invoice',?,?)")->execute([$this->supplier, $invoice, $this->entryOf($other)]);
        }
        if ($sibling === 'reversed') {
            // Jiný daňový režim storna: dvojice se v podkladech J6 nevyruší.
            $costs[$storno = $this->line('518', '6000.00', 'credit', $second)] = -600000;
            $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE line_id=? AND dimension_type_id=?')
                ->execute([$this->catalog['tax_regime']['values']['exempt'], $storno, $this->catalog['tax_regime']['id']]);
            $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE id=?')->execute([$this->entryOf($storno), $this->entryOf($other)]);
        }
        [$receipt, $release] = $this->releaseThroughCapital(1000000);
        $gift = ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => true, 'qualifying_purpose' => true, 'election_evidence' => 'Syntetická volba']];
        $draft = $this->patch($this->open(['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']), 'activities', [$this->activity($this->kind), $this->activity($second)]);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $receipt, 'payload' => $gift], ['source_id' => 'line:' . $release, 'payload' => array_replace_recursive($gift, ['facts' => ['receipt' => ['line_id' => $receipt]]])],
            ...array_map(fn (int $line, int $deductible): array => ['source_id' => 'line:' . $line, 'payload' => $this->cost($deductible)], array_keys($costs), $costs)]);
        [$status, $body] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame($passes ? [200, null] : [422, 'line:' . $this->credit], [$status, $body['error']['source_id'] ?? null], json_encode($body, JSON_UNESCAPED_UNICODE));
        if (!$passes) self::assertStringContainsString('má ale jiný druh činnosti', $body['error']['message']);
    }

    /**
     * Fond hrazeného nákladu s opravou bez vazby: čerpání nad náklad po opravě a doklad s hrazeným i nehrazeným řádkem náhled vypíše s částkou a
     * potvrzení nechá projít; vyšší uznatelný zbytek odmítne a řekne o kolik.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([1000000, -800000, -800000, 300000, 300000, false, 'funding_corrected_overdrawn', 100000])]
    #[\PHPUnit\Framework\Attributes\TestWith([600000, -500000, -300000, 400000, 0, true, 'funding_corrected_rows', 200000])]
    #[\PHPUnit\Framework\Attributes\TestWith([600000, -500000, -300000, 400000, 0, false, null, 200000])]
    public function testCorrectedCostPoolIsCheckedByDocument(int $deductible, int $correction, int $corrected, int $drawn, int $overlap, bool $sibling, ?string $warning, int $cents): void
    {
        $this->grant = $this->line('648', bcdiv((string) $drawn, '100', 2));
        $this->cost = $this->line('518', '10000.00', 'debit');
        $this->credit = $this->line('518', bcdiv((string) -$correction, '100', 2));
        $foreign = $this->line('518', '5000.00', 'debit');
        if ($sibling) $this->pdo->prepare('UPDATE journal_entry_lines l JOIN journal_entry_lines c ON c.id=? SET l.entry_id=c.entry_id, l.line_no=l.line_no+2 WHERE l.entry_id=(SELECT entry_id FROM (SELECT entry_id FROM journal_entry_lines WHERE id=?) x)')->execute([$this->cost, $foreign]);
        $draft = $this->patch($this->open(self::NARROW), 'activities', [$this->activity($this->kind)]);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $this->grant, 'payload' => $this->grantPayload()], ['source_id' => 'line:' . $this->cost, 'payload' => $this->cost($deductible)],
            ['source_id' => 'line:' . $this->credit, 'payload' => $this->cost($corrected)], ['source_id' => 'line:' . $foreign, 'payload' => $this->cost(0)]]);
        $anchor = 'line:' . $this->cost;
        $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'expense', 'anchor' => $anchor, 'payload' => ['evidence' => 'Syntetický fond']]]);
        $draft = $this->patch($draft, 'funding-pools/expense/' . rawurlencode($anchor) . '/members', [$anchor, 'line:' . $this->credit, 'line:' . $foreign]);
        $draft = $this->patch($draft, 'funding-links', [$this->drawdown($overlap, $drawn)]);
        if ($warning === null) {
            [$status, $body] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
            self::assertSame([422, 'nonprofit_tax_review_required', $anchor, $cents], [$status, $body['error']['code'], $body['error']['source_id'], $body['error']['correction_excess_cents']]);
            return;
        }
        $preview = $this->preview($draft);
        $listed = array_values(array_filter($preview['warnings'], static fn (array $row): bool => $row['code'] !== 'funding_zero_overlap'));
        self::assertSame([['code' => $warning, 'account_code' => '518', 'count' => 1, 'amount_cents' => $cents, 'rows' => [['source_id' => $anchor, 'amount_cents' => $cents]]]], $listed);
        [$status, $body] = $this->http('POST', $this->path($draft) . '/confirm', $this->confirmBody($draft, $preview, 'synthetic-corrected'));
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /** Storno čerpání nese náklad jen přes původní událost; oporou vazby je i ono. */
    public function testReversedCapitalReleaseIsASupportToo(): void
    {
        $this->saveAll($this->example());
        $this->releaseThroughCapital(1000000);
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $capital->confirmReverse($this->supplier, $this->event, '2026-07-01', $capital->previewReverse($this->supplier, $this->event, '2026-07-01')['input_hash'], 'Syntetické storno', 'storno', $this->alena);
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $other['revision_no'] = $this->funding('pool', 'apply', $other)['revision'];
        self::assertSame(['undecided', 'undecided'], array_column($this->funding('link', 'apply', $other)['plan']['items'][0]['reasons'], 'reason'));
    }

    /** Zdroj z dřívějšího roku stojí na jeho potvrzeném posouzení: odvolání i nové posouzení mezi náhledem a zápisem se pozná. */
    public function testPriorYearSourceStandsOnItsConfirmedAssessment(): void
    {
        [$draft, $year, $assessment] = $this->priorYear();
        $this->preview($draft);

        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        [, $plan] = $this->http('POST', $this->path($other) . '/period-funding/pool/apply-plan', ['revision' => $other['revision_no']]);
        self::assertSame(['write' => 1], $plan['counts']);
        [$status, $body] = $this->http('POST', '/periods/' . $year . '/nonprofit-tax/assessments/' . $assessment['assessment_id'] . '/withdraw', ['reason' => 'Syntetické odvolání', 'idempotency_key' => 'odvolani']);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame([409, 'nonprofit_tax_period_records_check_expired'], $this->codes($this->http('POST', $this->path($other) . '/period-funding/pool/apply',
            ['revision' => $other['revision_no'], 'expected_head' => $plan['head'], 'check' => $plan['check']])));
        $pools = $this->funding('pool', 'apply', $other);
        self::assertSame([['confirm' => 1], ['prior_unconfirmed']], [$pools['counts'], array_column($pools['plan']['items'][0]['reasons'], 'reason')]);
        self::assertSame(['confirm' => 1], $this->funding('link', 'apply', $other)['counts']);
        $this->actor = $this->alena;
        self::assertSame([['pool', 'support'], ['link', 'support']], $this->reasons($this->http('GET', $this->path($draft) . '/period-funding/missing')[1]));
    }

    /** Změna řádku dřívějšího roku: nejdřív neplatí jeho posouzení, po novém posouzení čeká fond na potvrzení kvůli změněnému řádku. Výpis před převzetím říká totéž. */
    public function testChangedPriorRowIsNamedInEveryState(): void
    {
        [, $year, $assessment] = $this->priorYear();
        $record = $this->record('pool');
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $states = function () use ($other, $record): array {
            $pool = $this->http('POST', $this->path($other) . '/period-funding/pool/apply-plan', ['revision' => $other['revision_no']])[1];
            [$status, $take] = $this->http('POST', $this->path($other) . '/period-funding/take-plan', ['revision' => $other['revision_no'], 'record_id' => $record['id']]);
            self::assertSame([200, ['confirm' => 1]], [$status, $pool['counts']]);
            return [$pool['items'][0]['reasons'][0]['reason'], $take['changes'][0]['reason'], $take['changes'][0]['current_cents']];
        };
        $this->amount($this->grant, '90000.00');
        self::assertSame(['prior_unproven', 'prior_unproven', null], $states());
        self::assertSame(200, $this->http('POST', '/periods/' . $year . '/nonprofit-tax/assessments/' . $assessment['assessment_id'] . '/withdraw', ['reason' => 'Syntetické odvolání', 'idempotency_key' => 'odvolani'])[0]);
        self::assertSame(['prior_unconfirmed', 'prior_unconfirmed', null], $states());
        [$this->period, $later] = [$year, $this->period];
        $first = $this->patch($this->patch($this->restore($this->open()), 'activities', [$this->activity($this->kind)]), 'decisions', [['source_id' => 'line:' . $this->grant, 'payload' => $this->grantPayload()]]);
        [$status, $body] = $this->confirm($first, $this->preview($first), key: 'opraveny-rok');
        self::assertSame(200, $status, json_encode($body));
        $this->period = $later;
        self::assertSame(['changed', 'changed', 9000000], $states());
    }

    /**
     * Doložená úprava schodku dřívějších let stojí i na dřívějším čerpání zdroje, které výpočet proti její částce neověřuje.
     * Fond bez úpravy na něm nestojí, přečerpání u něj odmítne výpočet.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true, 'confirm'])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, 'write'])]
    public function testReviewedPoolStandsOnEarlierDrawdowns(bool $reviewed, string $class): void
    {
        [$draft, $year, $assessment] = $this->priorYear();
        if ($reviewed) {
            $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => 'line:' . $this->grant, 'payload' => ['evidence' => 'Syntetický zůstatek dotace',
                'prior_period_review' => ['evidence' => 'Syntetické vyúčtování', 'legal_basis' => 'zdp_24', 'adjustment_cents' => 0]]]]);
            self::assertSame(['overwrite' => 1], $this->funding('pool', 'save', $draft, true)['counts']);
        }
        [$cost, $later] = [$this->cost, $this->period];
        [$status, $body] = $this->http('POST', '/periods/' . $year . '/nonprofit-tax/assessments/' . $assessment['assessment_id'] . '/withdraw', ['reason' => 'Syntetické odvolání', 'idempotency_key' => 'odvolani']);
        self::assertSame(200, $status, json_encode($body));
        [$this->period, $this->date] = [$year, '2025-06-01'];
        $this->cost = $this->line('518', '10000.00', 'debit');
        $first = $this->patch($this->patch($this->restore($this->open()), 'activities', [$this->activity($this->kind)]), 'decisions',
            [['source_id' => 'line:' . $this->grant, 'payload' => $this->grantPayload()], ['source_id' => 'line:' . $this->cost, 'payload' => $this->cost(1000000)]]);
        $first = $this->patch($first, 'funding-links', [$this->link(1000000)]);
        [$status, $body] = $this->confirm($first, $this->preview($first), key: 'doplneny-rok');
        self::assertSame(200, $status, json_encode($body));
        [$this->cost, $this->period, $this->date] = [$cost, $later, '2026-05-01'];

        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $plan = $this->funding('pool', 'apply', $other);
        self::assertSame([$class => 1], $plan['counts'], json_encode($plan['plan']['items']));
        self::assertSame($reviewed ? ['drawdowns_changed'] : [], $this->changes(['revision_no' => $plan['revision']] + $other, 'pool'));
    }

    /** Uložení rozhodnutí, fondů i vazby k období připravený náhled nezneplatní. */
    public function testSavingFundingToThePeriodKeepsThePreviewValid(): void
    {
        $draft = $this->example();
        $preview = $this->preview($draft);
        $this->saveAll($draft);
        self::assertSame($preview['preview_hash'], $this->preview($draft)['preview_hash']);
        [$status, $body] = $this->confirm($draft, $preview);
        self::assertSame(200, $status, json_encode($body));
    }

    /** Fond konceptu, kterému kotvu doplnila až migrace, se od fondu uloženého k období neliší. */
    public function testMigratedPoolMatchesTheSavedOne(): void
    {
        $draft = $this->example();
        $this->saveAll($draft);
        // Bez vazby na uložený záznam se fondy porovnávají obsahem.
        $this->pdo->prepare('UPDATE nonprofit_tax_draft_funding_pools SET period_record_id=NULL WHERE supplier_id=? AND draft_id=?')->execute([$this->supplier, $draft['id']]);
        $plan = function () use ($draft): array {
            [$status, $body] = $this->http('POST', $this->path($draft) . '/period-funding/pool/apply-plan', ['revision' => $draft['revision_no'], 'replace' => false]);
            self::assertSame(200, $status, json_encode($body));
            return array_column($body['items'], 'class', 'key');
        };
        $before = $plan();
        $this->pdo->prepare('DELETE FROM nonprofit_tax_draft_funding_members WHERE supplier_id=? AND draft_id=? AND member_id=anchor')->execute([$this->supplier, $draft['id']]);
        self::assertNotSame($before, $plan(), 'Bez kotvy se fond liší.');
        $this->pdo->exec((string) file_get_contents(dirname(__DIR__, 4) . '/db/migrations/2541_nonprofit_tax_draft_pool_anchor_members.sql'));
        self::assertSame($before, $plan());
    }

    /** Složení, které výpočet nepřijme, se k období neuloží: kotvou fondu musí být kladný zdroj. */
    public function testPoolTheCalculationRefusesIsNotSaved(): void
    {
        $draft = $this->example();
        $anchor = 'line:' . $this->refund;
        $draft = $this->patch($draft, 'funding-pools/revenue/' . rawurlencode('line:' . $this->grant) . '/members', [], ['line:' . $this->grant, $anchor]);
        $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => $anchor, 'payload' => ['evidence' => 'Obrácený fond']]], [['pool_kind' => 'revenue', 'anchor' => 'line:' . $this->grant]]);
        $draft = $this->patch($draft, 'funding-pools/revenue/' . rawurlencode($anchor) . '/members', [$anchor, 'line:' . $this->grant]);
        $this->walk('save', $draft);
        $saved = $this->funding('pool', 'save', $draft);
        self::assertSame(['new' => 1, 'refused' => 1], $this->sorted($saved['counts']));
        self::assertSame(['expense|line:' . $this->cost], array_column($this->records('pool'), 'record_key'));
        [$status, $preview] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame([422, $preview['error']['code']], [$status, $saved['plan']['items'][0]['error']['code']], 'Uložení odmítne fond se stejným kódem jako výpočet.');
    }

    /** Fond jen z oprav se k období uloží a v dalším konceptu použije stejně jako jiný; smíšený se zápornou kotvou ne. */
    public function testPoolOfCorrectionsIsSavedToThePeriod(): void
    {
        $draft = $this->example();
        $anchor = 'line:' . $this->credit;
        $draft = $this->patch($draft, 'funding-pools/expense/' . rawurlencode('line:' . $this->cost) . '/members', [], [$anchor]);
        $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'expense', 'anchor' => $anchor, 'payload' => ['evidence' => 'Opravy bez čerpání']]]);
        $this->walk('save', $draft);
        self::assertSame(['new' => 3], $this->funding('pool', 'save', $draft)['counts']);
        self::assertContains('expense|' . $anchor, array_column($this->records('pool'), 'record_key'));
        $author = $this->actor;
        $link = $this->funding('link', 'save', $draft, true);
        self::assertSame(['new' => 1], $link['counts']);
        $summary = $this->preview($draft)['summary'];
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $other['revision_no'] = $this->funding('pool', 'apply', $other)['revision'];
        $other['revision_no'] = $this->funding('link', 'apply', $other, true)['revision'];
        self::assertSame($this->contents($draft), $this->contents($other));
        self::assertSame($summary, $this->preview($other)['summary']);
        $this->actor = $author;

        $draft = $this->patch($draft, 'funding-pools', [], [['pool_kind' => 'expense', 'anchor' => 'line:' . $this->cost]]);
        $draft = $this->patch($draft, 'funding-pools/expense/' . rawurlencode($anchor) . '/members', ['line:' . $this->cost]);
        $saved = $this->funding('pool', 'save', $draft, true);
        self::assertSame(1, $saved['counts']['refused']);
    }

    /** Fond nad velikost dávky se uloží i použije celý; menší fondy jdou do další dávky. */
    public function testPoolLargerThanABatchIsWrittenWhole(): void
    {
        $draft = $this->example();
        $members = [];
        for ($i = 0; $i < 510; $i++) $members[] = 'line:' . $this->line('648', '1.00', 'debit');
        $draft = $this->restore($draft);
        foreach (array_chunk($members, 500) as $part) {
            $draft = $this->patch($draft, 'decisions', array_map(fn (string $id): array => ['source_id' => $id, 'payload' => $this->grantPayload()], $part));
            $draft = $this->patch($draft, 'funding-pools/revenue/' . rawurlencode('line:' . $this->grant) . '/members', $part);
        }
        $this->walk('save', $draft);
        self::assertSame(['new' => 2], $this->funding('pool', 'save', $draft)['counts']);
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        [, $plan] = $this->http('POST', $this->path($other) . '/period-funding/pool/apply-plan', ['revision' => $other['revision_no']]);
        $steps = [];
        $body = $plan;
        do {
            [$status, $body] = $this->http('POST', $this->path($other) . '/period-funding/pool/apply', ['revision' => $body['revision'], 'expected_head' => $body['head'], 'check' => $plan['check']]);
            self::assertSame(200, $status, json_encode($body));
            $steps[] = [$body['done'], $body['remaining']];
        } while ($body['remaining'] > 0);
        self::assertSame([[1, 1], [1, 0]], $steps);
        self::assertSame([$this->contents($draft)['pools'], $this->contents($draft)['members']], [$this->contents($other)['pools'], $this->contents($other)['members']]);
        self::assertSame(512, $this->record('pool', 'revenue|line:' . $this->grant)['row']['member_count']);
    }

    /** Náhled uložení počítá s přepsáním jen tehdy, když o něj účetní požádala; jinak by sliboval, co zápis neprovede. */
    public function testSavePlanCountsOnOverwritingOnlyWhenChosen(): void
    {
        $draft = $this->example();
        $this->walk('save', $draft);
        $anchor = 'line:' . $this->grant;
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $this->refund, 'payload' => ['evidence' => 'Nový výklad'] + $this->grantPayload()]]);
        $plan = function (string $kind, bool $replace) use (&$draft): array {
            [$status, $body] = $this->http('POST', $this->path($draft) . '/period-funding/' . $kind . '/save-plan', ['revision' => $draft['revision_no'], 'replace' => $replace]);
            self::assertSame(200, $status, json_encode($body));
            return $body;
        };
        $kept = $plan('pool', false);
        self::assertSame(['new' => 1, 'refused' => 1], $this->sorted($kept['counts']));
        self::assertSame([['source_id' => 'line:' . $this->refund, 'reason' => 'differs']], $kept['items'][0]['reasons']);
        self::assertSame([['refused' => 1], [['pool' => 'revenue|' . $anchor, 'reason' => 'pool_unsaved']]], [$plan('link', false)['counts'], $plan('link', false)['items'][0]['reasons']]);
        self::assertSame([['new' => 2], ['new' => 1]], [$plan('pool', true)['counts'], $plan('link', true)['counts']]);

        // Vazba na fondu, který se od uloženého liší, na tom závisí stejně.
        $this->walk('save', $draft, replace: true);
        $this->funding('pool', 'save', $draft);
        $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => $anchor, 'payload' => ['evidence' => 'Jiné doložení fondu']]]);
        self::assertSame([['refused' => 1], ['new' => 1]], [$plan('link', false)['counts'], $plan('link', true)['counts']]);
    }

    /** Rozhodnutí v poslední verzi, které krok použití kvůli jinému doložení činnosti odebere, fondu oporou není už v náhledu. */
    public function testDecisionTheApplyStepWillRemoveIsNoSupport(): void
    {
        $draft = $this->patch($this->example(), 'activities', [$this->activity($this->kind, ['member' => 'Syntetický ceník'])]);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $this->grant, 'payload' => $this->grantPayload() + ['cohort' => 'member']], ['source_id' => 'line:' . $this->refund, 'payload' => $this->grantPayload() + ['cohort' => 'member']],
            ['source_id' => 'line:' . $this->cost, 'payload' => $this->cost(7000000) + ['cohort' => 'member']], ['source_id' => 'line:' . $this->credit, 'payload' => $this->cost(-500000) + ['cohort' => 'member']]]);
        $this->saveAll($draft);
        $this->actor = $this->borek;
        $other = $this->applyAll($this->open());
        $other = $this->patch($other, 'activities', [$this->activity($this->kind)]);
        $plan = $this->http('POST', $this->path($other) . '/period-funding/pool/apply-plan', ['revision' => $other['revision_no']])[1];
        self::assertSame([['confirm_removed' => 2], 'changed'], [$plan['counts'], $plan['items'][0]['reasons'][0]['reason']]);
        $applied = $this->walk('apply', $other);
        self::assertSame(['refused_removed' => 4], $applied['counts']);
        self::assertSame(['confirm_removed' => 2], $this->funding('pool', 'apply', ['revision_no' => $applied['revision']] + $other)['counts'], 'Zápis provede, co náhled slíbil.');
    }

    /** Rozhodnutí, které přišlo jen o původ, spraví použití rozhodnutí. Použití samotného fondu ho z konceptu neodebere. */
    public function testSingleApplyNeverRemovesAValidRecord(): void
    {
        $this->saveAll($this->example());
        $this->actor = $this->borek;
        $other = $this->applyAll($this->open());
        $before = $this->contents($other);
        $other = $this->patch($other, 'decisions', [['source_id' => 'line:' . $this->refund, 'payload' => $this->grantPayload()]]);
        $keys = ['pool' => 'revenue|line:' . $this->grant, 'link' => 'line:' . $this->grant . '|line:' . $this->cost];
        self::assertSame([['pool', 'support'], ['link', 'support']], $this->reasons($this->preview($other)));
        foreach ($keys as $kind => $key) {
            $path = $this->path($other) . '/period-funding/' . $kind . '/apply';
            $plan = $this->http('POST', $path . '-plan', ['revision' => $other['revision_no'], 'key' => $key])[1];
            self::assertSame([['confirm' => 1], 0], [$plan['counts'], $plan['changes']], $kind);
            [$status, $write] = $this->http('POST', $path, ['revision' => $other['revision_no'], 'key' => $key, 'expected_head' => $plan['head'], 'check' => $plan['check']]);
            self::assertSame([200, 0, $other['revision_no']], [$status, $write['done'], $write['revision']]);
        }
        self::assertSame($before, $this->contents($other));
        $other = $this->decisionsOnly($other);
        self::assertSame(0, $this->preview($other)['missing_funding']['count'], 'Použití rozhodnutí vrátí platnost fondu i vazbě.');
    }

    /** Vratka zaúčtovaná až po uložení vazby: výpočet ji ohlásí, po zařazení do fondu vazbu nezkrátí a potvrdit nejde. */
    public function testRefundPostedAfterTheLinkWasSaved(): void
    {
        $draft = $this->example();
        $this->saveAll($draft);
        $this->actor = $this->borek;
        $other = $this->applyAll($this->open());
        $late = 'line:' . $this->line('648', '30000.00', 'debit');
        $other = $this->restore($other);
        $preview = fn (array $draft): array => $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertNotSame(200, $preview($other)[0], 'Vratka bez rozhodnutí.');
        $other = $this->patch($other, 'decisions', [['source_id' => $late, 'payload' => $this->grantPayload()]]);
        $other = $this->patch($other, 'funding-pools/revenue/' . rawurlencode('line:' . $this->grant) . '/members', [$late]);
        $link = $this->contents($other)['links'];
        self::assertSame(6000000, $this->http('GET', $this->path($other) . '/funding-links')[1]['rows'][0]['payload']['amount_cents']);
        [$status, $refused] = $preview($other);
        self::assertSame(422, $status, 'Vazba 60 000 nad čistých 50 000 Kč.');
        $this->walk('save', $other);
        self::assertSame(['overwrite' => 1, 'same' => 1], $this->sorted($this->funding('pool', 'save', $other, true)['counts']));
        self::assertSame($link, $this->contents($other)['links']);
        self::assertSame([422, $refused['error']['code']], [$preview($other)[0], $preview($other)[1]['error']['code']], 'Uložení vazbu nezkrátilo.');
    }

    /** Uzavřené období, cizí firma a změna jiného autora mezi náhledem a zápisem. */
    public function testFundingWritesAreGuarded(): void
    {
        $draft = $this->example();
        $this->saveAll($draft);
        $pool = $this->record('pool', 'revenue|line:' . $this->grant);
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $path = $this->path($other) . '/period-funding/';
        $plans = [];
        foreach (['pool/save', 'pool/apply', 'link/save', 'link/apply'] as $step) $plans[$step] = $this->http('POST', $path . $step . '-plan', ['revision' => $other['revision_no']])[1];
        $write = fn (string $step): array => $this->http('POST', $path . $step, ['revision' => $other['revision_no'], 'expected_head' => $plans[$step]['head'], 'check' => $plans[$step]['check']]);
        $take = ['revision' => $other['revision_no'], 'record_id' => $pool['id'], 'expected_head' => $plans['pool/save']['head']];

        $this->cancel('link');
        foreach (array_keys($plans) as $step) self::assertSame([409, 'nonprofit_tax_period_records_changed'], $this->codes($write($step)), $step);
        self::assertSame([409, 'nonprofit_tax_period_records_changed'], $this->codes($this->http('POST', $path . 'take', $take)));

        [$own, $period] = [$this->supplier, $this->period];
        [$this->supplier, $this->period] = $this->company();
        self::assertSame(404, $this->http('POST', $this->path($other) . '/period-funding/pool/apply-plan', ['revision' => $other['revision_no']])[0]);
        $foreign = $this->open();
        self::assertSame([404, 'nonprofit_tax_period_record_not_found'], $this->codes($this->http('POST', $this->path($foreign) . '/period-funding/take-plan', ['revision' => $foreign['revision_no'], 'record_id' => $pool['id']])));
        self::assertSame([404, 'nonprofit_tax_period_record_not_found'], $this->codes($this->http('POST', $this->path($foreign) . '/period-funding/take', ['revision' => $foreign['revision_no'], 'record_id' => $pool['id'], 'expected_head' => 0])));
        [$this->supplier, $this->period] = [$own, $period];

        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE id=?")->execute([$this->period]);
        foreach (array_keys($plans) as $step) {
            self::assertSame([409, 'nonprofit_tax_period_locked'], $this->codes($write($step)), $step);
            self::assertSame([409, 'nonprofit_tax_period_locked'], $this->codes($this->http('POST', $path . $step . '-plan', ['revision' => $other['revision_no']])), $step);
        }
        self::assertSame([409, 'nonprofit_tax_period_locked'], $this->codes($this->http('POST', $path . 'take', $take)));
        self::assertSame([], $this->contents($other)['pools']);
    }

    /** Zrušení rozhodnutí nebo fondu předem řekne, které fondy a vazby tím přestanou platit. */
    public function testCancellingNamesTheFundingThatStandsOnTheRecord(): void
    {
        $this->saveAll($this->example());
        $rows = array_column($this->http('GET', $this->base() . '/period-records')[1]['rows'], null, 'record_key');
        $pool = 'revenue|line:' . $this->grant;
        $link = 'line:' . $this->grant . '|line:' . $this->cost;
        self::assertSame(['pool' => [$pool], 'link' => [$link]], $rows['line:' . $this->refund]['funding'], 'Vazba přes fond.');
        $this->actor = $this->borek;
        $missing = $this->http('GET', $this->path($this->open()) . '/period-funding/missing')[1]['rows'];
        self::assertSame(1, array_column($missing, null, 'record_key')[$pool]['saved']['dependents']);
    }

    /** Dřívější rok ve starším formátu posouzení: fond k uložení není, rozhodnutí a ostatní ano. */
    public function testLegacyEarlierYearRefusesOnlyTheFunding(): void
    {
        [$draft, $year] = $this->priorYear();
        $this->pdo->prepare("INSERT INTO nonprofit_tax_assessments(supplier_id,period_id,revision_no,status,reason,ruleset,storage_version,input_hash,request_hash,idempotency_key,snapshot_json,assessment_json,result_json,created_by)
            VALUES(?,?,2,'confirmed','Syntetické starší posouzení',?,'legacy_json_v1',?,?,'starsi','{}','{}','{}',?)")
            ->execute([$this->supplier, $year, NonprofitTaxRules::VERSION, str_repeat('a', 64), str_repeat('b', 64), $this->alena]);
        $plan = $this->http('POST', $this->path($draft) . '/period-funding/pool/save-plan', ['revision' => $draft['revision_no']]);
        self::assertSame([200, ['refused' => 1], 'prior_unproven'], [$plan[0], $plan[1]['counts'] ?? $plan[1], $plan[1]['items'][0]['reasons'][0]['reason'] ?? null]);
        [$status, $missing] = $this->http('GET', $this->path($draft) . '/period-funding/missing');
        self::assertSame(200, $status, json_encode($missing));
        self::assertSame(2, $missing['count']);
    }

    /** Token z náhledu, který dřívější rok neověřoval, zápis s tímto rokem nepustí. */
    public function testCheckCoversOnlyTheYearsItProved(): void
    {
        [$draft] = $this->priorYear();
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $path = $this->path($other) . '/period-funding/pool/';
        $empty = $this->http('POST', $path . 'save-plan', ['revision' => $other['revision_no']])[1];
        $proved = $this->http('POST', $path . 'apply-plan', ['revision' => $other['revision_no']])[1];
        $write = fn (string $check): array => $this->http('POST', $path . 'apply', ['revision' => $other['revision_no'], 'expected_head' => $proved['head'], 'check' => $check]);
        self::assertSame([409, 'nonprofit_tax_period_records_check_expired'], $this->codes($write($empty['check'])));
        self::assertSame([200, 1], [$write($proved['check'])[0], count($this->contents($other)['pools'])]);
    }

    /** Uložení a použití jednoho fondu z panelu ostatních se netýká; člen v jiném uloženém fondu ho zastaví. */
    public function testSinglePoolFromThePanel(): void
    {
        $draft = $this->example();
        $extra = $this->line('518', '100.00', 'debit');
        $draft = $this->patch($this->restore($draft), 'decisions', [['source_id' => 'line:' . $extra, 'payload' => $this->cost(10000)]]);
        $this->walk('save', $draft);
        $key = 'expense|line:' . $this->cost;
        $one = function (string $mode, array $draft, string $key): array {
            $path = $this->path($draft) . '/period-funding/pool/' . $mode;
            [, $plan] = $this->http('POST', $path . '-plan', ['revision' => $draft['revision_no'], 'key' => $key]);
            [$status, $body] = $this->http('POST', $path, ['revision' => $draft['revision_no'], 'key' => $key, 'expected_head' => $plan['head'], 'check' => $plan['check']]);
            self::assertSame(200, $status, json_encode($body));
            return $body;
        };
        self::assertSame([['new' => 1], 1, 0], array_values(array_intersect_key($one('save', $draft, $key), ['counts' => 1, 'done' => 1, 'remaining' => 1])));
        self::assertSame([$key], array_column($this->records('pool'), 'record_key'));
        $anchor = 'line:' . $extra;
        $this->actor = $this->borek;
        $other = $this->decisionsOnly($this->open());
        $applied = $one('apply', $other, $key);
        self::assertSame(['write' => 1], $applied['counts']);
        // Týž řádek v jiném fondu téhož druhu.
        $other = $this->patch(['revision_no' => $applied['revision']] + $other, 'funding-pools', [['pool_kind' => 'expense', 'anchor' => $anchor, 'payload' => ['evidence' => 'Druhý fond']]]);
        $other = $this->patch($other, 'funding-pools/expense/' . rawurlencode($anchor) . '/members', [$anchor, 'line:' . $this->credit]);
        $refused = $one('save', $other, 'expense|' . $anchor);
        self::assertSame([['conflict' => 1], [$key]], [$refused['counts'], $refused['items'][0]['conflicts']]);
    }

    public function testNullRevisionCannotBypassTheDraftCheck(): void
    {
        $draft = $this->example();
        $this->walk('save', $draft);
        $path = $this->path($draft) . '/period-funding/pool/save';
        $plan = $this->http('POST', $path . '-plan', ['revision' => $draft['revision_no']])[1];
        self::assertSame(400, $this->http('POST', $path, ['revision' => null, 'expected_head' => $plan['head'], 'check' => $plan['check']])[0]);
        self::assertSame(400, $this->http('POST', $path . '-plan', ['revision' => null])[0]);
        self::assertSame($plan['head'], $this->head());
    }

    public function testFundingRoutesRequireSessionCloseRightAndValidBody(): void
    {
        $draft = $this->example();
        $path = $this->path($draft) . '/period-funding';
        $body = ['revision' => $draft['revision_no']];
        self::assertSame(403, $this->http('POST', $path . '/pool/save-plan', $body, 'api_token')[0]);
        self::assertSame(403, $this->http('POST', $path . '/pool/save-plan', $body, permissions: ['accounting' => 1])[0]);
        self::assertSame(403, $this->http('POST', $path . '/take', $body, permissions: ['accounting' => 1])[0]);
        self::assertSame(400, $this->http('POST', $path . '/pool/save-plan', $body + ['key' => 'line:1|line:2'])[0]);
        self::assertSame(400, $this->http('POST', $path . '/pool/save', $body)[0]);
        self::assertSame(409, $this->http('POST', $path . '/pool/save-plan', ['revision' => $draft['revision_no'] + 1])[0]);
        self::assertSame(404, $this->http('POST', $path . '/take-plan', $body + ['record_id' => 999999999])[0]);
        self::assertSame([], $this->http('GET', $this->base() . '/period-records')[1]['rows']);
        $this->saveAll($draft);
        self::assertSame(['decision'], array_values(array_unique(array_diff(array_column($this->http('GET', $this->base() . '/period-records')[1]['rows'], 'record_kind'), ['activity']))), 'Seznam bez druhu fondy nevrací.');
    }

    /** Zdroj příkladu je dar místo dotace. */
    private bool $gift = false;
    private int $grant;
    private int $refund;
    private int $cost;
    private int $credit;
    private int $event;
    private string $date = '2026-05-01';

    private function example(): array
    {
        $this->grant = $this->line('648', '100000.00');
        $this->refund = $this->line('648', '20000.00', 'debit');
        $this->cost = $this->line('518', '70000.00', 'debit');
        $this->credit = $this->line('518', '5000.00');
        $draft = $this->patch($this->open(), 'activities', [$this->activity($this->kind)]);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $this->grant, 'payload' => $this->grantPayload()], ['source_id' => 'line:' . $this->refund, 'payload' => $this->grantPayload()],
            ['source_id' => 'line:' . $this->cost, 'payload' => $this->cost(7000000)], ['source_id' => 'line:' . $this->credit, 'payload' => $this->cost(-500000)]]);
        foreach (['revenue' => [$this->grant, $this->refund], 'expense' => [$this->cost, $this->credit]] as $kind => [$anchor, $member]) {
            $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => $kind, 'anchor' => 'line:' . $anchor, 'payload' => ['evidence' => 'Syntetický fond']]]);
            $draft = $this->patch($draft, 'funding-pools/' . $kind . '/' . rawurlencode('line:' . $anchor) . '/members', ['line:' . $anchor, 'line:' . $member]);
        }
        return $this->patch($draft, 'funding-links', [$this->link(6000000)]);
    }

    /** Dar na fond a jeho čerpání modulem fondů na náklad příkladu. @return array{0:int, 1:int} řádek přijetí a řádek výnosu */
    private function releaseThroughCapital(int $cents): array
    {
        $receipt = $this->line('911', '50000.00');
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE line_id=?')->execute([$receipt]);
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $policy = ['kind' => 'fund', 'source_line_id' => $receipt, 'asset_id' => null, 'provider_id' => null, 'revenue_tax_regime_id' => $this->catalog['tax_regime']['values']['subject'],
            'title' => 'Syntetický dar', 'purpose' => 'Syntetický účel', 'evidence' => 'Syntetický podklad', 'decision_authority' => 'Syntetický orgán',
            'valid_from' => '2026-01-01', 'valid_to' => '2030-12-31', 'activity_kind_ids' => [$this->kind], 'account_prefixes' => ['518']];
        $source = $capital->confirmSource($this->supplier, $policy, $capital->previewSource($this->supplier, $policy)['input_hash'], 'Syntetický podklad', 'fond', $this->alena);
        $event = $capital->confirmFund($this->supplier, $source['id'], $this->cost, $cents, '2026-06-01', $capital->previewFund($this->supplier, $source['id'], $this->cost, $cents, '2026-06-01')['input_hash'],
            'Syntetický podklad', 'cerpani', $this->alena);
        $this->event = (int) $event['id'];
        $stmt = $this->pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            JOIN nonprofit_capital_events ev ON ev.supplier_id=l.supplier_id AND ev.entry_id=l.entry_id WHERE l.supplier_id=? AND a.account_code='648'");
        $stmt->execute([$this->supplier]);
        return [$receipt, (int) $stmt->fetchColumn()];
    }

    /** Dotace přijatá a potvrzená v roce 2025, čerpaná v roce 2026; fond i vazba uložené. @return array{0:array, 1:int, 2:array} koncept, období a posouzení roku přijetí */
    private function priorYear(): array
    {
        $later = $this->period;
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET effective_from='2025-01-01' WHERE supplier_id=?")->execute([$this->supplier]);
        $year = $this->period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2025, '2025-01-01', '2025-12-31');
        $this->date = '2025-05-01';
        $this->grant = $this->line('648', '100000.00');
        $first = $this->patch($this->patch($this->open(), 'activities', [$this->activity($this->kind)]), 'decisions', [['source_id' => 'line:' . $this->grant, 'payload' => $this->grantPayload()]]);
        [$status, $assessment] = $this->confirm($first, $this->preview($first), key: 'predchozi-rok');
        self::assertSame(200, $status, json_encode($assessment));
        $this->period = $later;
        $this->date = '2026-05-01';
        $this->cost = $this->line('518', '70000.00', 'debit');
        $anchor = 'line:' . $this->grant;
        $draft = $this->patch($this->patch($this->open(), 'activities', [$this->activity($this->kind)]), 'decisions', [['source_id' => 'line:' . $this->cost, 'payload' => $this->cost(7000000)]]);
        $draft = $this->patch($draft, 'funding-links', [$this->link(6000000)]);
        self::assertSame(['new' => 1], $this->walk('save', $draft)['counts']);
        $refused = $this->http('POST', $this->path($draft) . '/period-funding/link/save-plan', ['revision' => $draft['revision_no']])[1];
        self::assertSame([['refused' => 1], ['prior_without_pool']], [$refused['counts'], array_column($refused['items'][0]['reasons'], 'reason')]);
        $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => $anchor, 'payload' => ['evidence' => 'Syntetický zůstatek dotace']]]);
        $draft = $this->patch($draft, 'funding-pools/revenue/' . rawurlencode($anchor) . '/members', [$anchor]);
        self::assertSame(['new' => 1], $this->funding('pool', 'save', $draft)['counts']);
        self::assertSame(['new' => 1], $this->funding('link', 'save', $draft)['counts']);
        return [$draft, $year, $assessment];
    }

    private function link(int $cents): array
    {
        return ['source_id' => 'line:' . $this->grant, 'cost_id' => 'line:' . $this->cost, 'payload' => ['amount_cents' => $cents, 'evidence' => 'Syntetické použití dotace']];
    }

    private const array NARROW = ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'];

    /** Dotace 3 000 Kč hradí 3 000 Kč z nákladu 10 000 Kč s danou uznatelnou částí; u úzkého základu daně dotace náklad krátí. */
    private function partial(int $deductible, ?int $overlap, string $posture = 'narrow_vpp'): array
    {
        $this->grant = $this->line('648', '3000.00');
        $this->cost = $this->line('518', '10000.00', 'debit');
        $draft = $this->patch($this->open(['kind' => $posture] + self::NARROW), 'activities', [$this->activity($this->kind)]);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $this->grant, 'payload' => $this->grantPayload()],
            ['source_id' => 'line:' . $this->cost, 'payload' => $this->cost($deductible)]]);
        return $this->patch($draft, 'funding-links', [$this->drawdown($overlap)]);
    }

    /** Vazba, jak ji odesílá formulář: nezadaná uznatelná část čerpání (null) v ní chybí. */
    private function drawdown(?int $overlap, int $cents = 300000): array
    {
        $link = $this->link($cents);
        if ($overlap !== null) $link['payload']['deductible_funded_cents'] = $overlap;
        return $link;
    }

    /** Uznatelný náklad 10 000 Kč po financování. */
    private function deductibleCost(array $preview): int
    {
        return 1000000 - $preview['summary']['cost_addbacks_cents'];
    }

    private function assertOverlapRefused(array $draft): void
    {
        [$status, $body] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertGreaterThanOrEqual(400, $status);
        self::assertSame(['nonprofit_tax_facts_incomplete', self::OVERLAP_REFUSED, 'line:' . $this->cost, 'deductible_funded_cents', 'line:' . $this->grant],
            [$body['error']['code'], $body['error']['message'], $body['error']['source_id'] ?? null, $body['error']['field'] ?? null, $body['error']['funding_source_id'] ?? null]);
        self::assertEqualsCanonicalizing(['line:' . $this->cost, 'line:' . $this->grant], array_keys($body['error']['lines']));
    }

    private function grantPayload(): array
    {
        if ($this->gift) return ['title' => 'gift', 'evidence' => 'Syntetická darovací smlouva', 'facts' => ['claim_exemption' => false, 'asset_purpose' => false,
            'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetické doložení příslušnosti']];
        return ['title' => 'public_operating_grant', 'evidence' => 'Syntetická smlouva', 'facts' => ['public_budget' => true]];
    }

    private function cost(int $deductible): array
    {
        return ['title' => 'cost', 'evidence' => 'Syntetický nákup', 'deductible_cents' => $deductible, 'legal_basis' => 'zdp_24'];
    }

    private function saveAll(array $draft): void
    {
        self::assertSame(['new' => 4], $this->walk('save', $draft)['counts']);
        self::assertSame(['new' => 2], $this->funding('pool', 'save', $draft)['counts']);
        self::assertSame(['new' => 1], $this->funding('link', 'save', $draft)['counts']);
    }

    private function applyAll(array $draft): array
    {
        $draft = $this->decisionsOnly($draft);
        foreach (['pool' => 2, 'link' => 1] as $kind => $count) {
            $applied = $this->funding($kind, 'apply', $draft);
            self::assertSame(['write' => $count], $applied['counts']);
            $draft['revision_no'] = $applied['revision'];
        }
        return $draft;
    }

    private function decisionsOnly(array $draft): array
    {
        return ['revision_no' => $this->walk('apply', $draft)['revision']] + $draft;
    }

    /** Náhled a všechny dávky zápisu; `counts` podle náhledu. */
    private function funding(string $kind, string $mode, array $draft, bool $replace = false): array
    {
        $path = $this->path($draft) . '/period-funding/' . $kind . '/' . $mode;
        [$status, $plan] = $this->http('POST', $path . '-plan', ['revision' => $draft['revision_no'], 'replace' => $replace]);
        self::assertSame(200, $status, json_encode($plan, JSON_UNESCAPED_UNICODE));
        $body = $plan;
        do {
            [$status, $body] = $this->http('POST', $path, ['revision' => $body['revision'], 'replace' => $replace, 'expected_head' => $body['head'], 'check' => $plan['check']]);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        } while ($body['remaining'] > 0);
        return ['counts' => $mode === 'save' && $plan['changes'] === 0 ? $body['counts'] : $plan['counts'], 'plan' => $plan, 'last' => $body, 'revision' => $body['revision']];
    }

    private function take(array $draft, array $record, bool $replace = false): array
    {
        [$status, $body] = $this->http('POST', $this->path($draft) . '/period-funding/take', ['revision' => $draft['revision_no'], 'record_id' => $record['id'], 'replace' => $replace, 'expected_head' => $this->head()]);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        return ['revision_no' => $body['revision']] + $draft;
    }

    /** @return list<string> důvody výpisu před převzetím */
    private function changes(array $draft, string $kind): array
    {
        [$status, $plan] = $this->http('POST', $this->path($draft) . '/period-funding/take-plan', ['revision' => $draft['revision_no'], 'record_id' => $this->record($kind)['id']]);
        self::assertSame(200, $status, json_encode($plan));
        return array_column($plan['changes'], 'reason');
    }

    /** @return array<string,array{0:string, 1:bool}> první důvod seznamu nepoužitých a zda ho vyřeší použití celého konceptu */
    private function settles(array $draft): array
    {
        [$status, $body] = $this->http('GET', $this->path($draft) . '/period-funding/missing');
        self::assertSame(200, $status, json_encode($body));
        $out = [];
        foreach ($body['rows'] as $row) $out[$row['record_kind']] = [$row['reasons'][0]['reason'], $row['settles']];
        return $out;
    }

    private function states(array $draft, string $collection): array
    {
        [$status, $page] = $this->http('GET', $this->path($draft) . '/' . $collection);
        self::assertSame(200, $status, json_encode($page));
        return $page['period_states'];
    }

    private function records(string $kind, string $state = 'active'): array
    {
        [$status, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => $kind, 'state' => $state]);
        self::assertSame(200, $status, json_encode($list));
        return $list['rows'];
    }

    private function record(string $kind, ?string $key = null, string $state = 'active'): array
    {
        $rows = array_column($this->records($kind, $state), null, 'record_key');
        return $key === null ? reset($rows) : $rows[$key];
    }

    private function cancel(string $kind, ?int $id = null): void
    {
        [$status, $body] = $this->http('POST', $this->base() . '/period-records/cancel', ['ids' => $id === null ? array_column($this->records($kind), 'id') : [$id], 'note' => 'Syntetický důvod', 'expected_head' => $this->head()]);
        self::assertSame(200, $status, json_encode($body));
    }

    /** @return list<array{0:string, 1:string}> */
    private function reasons(array $body): array
    {
        return array_map(static fn (array $row): array => [$row['record_kind'], $row['reason']], ($body['missing_funding'] ?? $body)['rows']);
    }

    private function confirm(array $draft, array $preview, bool $consent = true, string $key = 'fondy'): array
    {
        $hash = $preview['missing_funding']['hash'];
        return $this->http('POST', $this->path($draft) . '/confirm', $this->confirmBody($draft, $preview, $key) + ($consent && $hash !== null ? ['missing_funding_hash' => $hash] : []));
    }

    private function confirmBody(array $draft, array $preview, string $key): array
    {
        return ['expected_revision' => $draft['revision_no'], 'expected_assessment_id' => null, 'reason' => 'Syntetické potvrzení', 'idempotency_key' => $key, 'expected_preview_hash' => $preview['preview_hash']];
    }

    private function draftOf(array $draft): array
    {
        return $this->container->get(NonprofitTaxDraftRepository::class)->find($this->supplier, $draft['id']);
    }

    private function originsOf(array $draft, string $table): array
    {
        $stmt = $this->pdo->prepare("SELECT period_record_id FROM nonprofit_tax_draft_funding_{$table} WHERE supplier_id=? AND draft_id=?");
        $stmt->execute([$this->supplier, $draft['id']]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function contents(array $draft): array
    {
        $out = [];
        foreach (['pools' => 'pool_kind,anchor,payload_json', 'members' => 'pool_kind,anchor,member_id', 'links' => 'source_id,cost_id,payload_json,record_hash'] as $table => $columns) {
            $stmt = $this->pdo->prepare("SELECT {$columns} FROM nonprofit_tax_draft_funding_{$table} WHERE supplier_id=? AND draft_id=? ORDER BY 1,2,3");
            $stmt->execute([$this->supplier, $draft['id']]);
            $out[$table] = $stmt->fetchAll(PDO::FETCH_NUM);
        }
        return $out;
    }

    private function sorted(array $values): array
    {
        ksort($values);
        return $values;
    }

    private function walk(string $mode, array $draft, array $scope = [], bool $replace = false): array
    {
        $check = $this->check($draft);
        $head = $this->head();
        $sum = ['counts' => [], 'items' => [], 'activities' => []];
        $after = null;
        do {
            [$status, $body] = $this->step($mode, $draft, $after, $replace, $head, $check, $scope);
            self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
            foreach ($body['counts'] as $class => $count) $sum['counts'][$class] = ($sum['counts'][$class] ?? 0) + $count;
            array_push($sum['items'], ...$body['items']);
            array_push($sum['activities'], ...$body['activities']);
            $after = $body['next'];
            $head = $body['head'];
            $draft['revision_no'] = $body['revision'];
        } while ($after !== null);
        return $sum + ['head' => $head, 'revision' => $draft['revision_no']];
    }

    private function plan(string $mode, array $draft, array $scope = []): array
    {
        [$status, $plan] = $this->http('POST', $this->path($draft) . '/period-records/' . $mode . '-plan', ['revision' => $draft['revision_no']] + $scope);
        self::assertSame(200, $status, json_encode($plan, JSON_UNESCAPED_UNICODE));
        return $plan;
    }

    private function step(string $mode, array $draft, ?int $after, bool $replace, int $head, string $check, array $scope = []): array
    {
        return $this->http('POST', $this->path($draft) . '/period-records/' . $mode, ['revision' => $draft['revision_no'], 'after' => $after,
            'replace' => $replace, 'expected_head' => $head, 'check' => $check] + $scope);
    }

    private function check(array $draft): string
    {
        return $this->plan('apply', $draft)['check'];
    }

    private function head(): int
    {
        return $this->http('GET', $this->base() . '/period-records')[1]['head'];
    }

    private function open(?array $profile = null): array
    {
        [$status, $body] = $this->http('POST', $this->base() . '/draft', ['profile' => $profile ?? $this->profile()]);
        self::assertSame(200, $status, json_encode($body));
        return $body['draft'];
    }

    private function preview(array $draft): array
    {
        [$status, $preview] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame(200, $status, json_encode($preview));
        return $preview;
    }

    private function restore(array $draft): array
    {
        [$status, $preview] = $this->http('POST', $this->path($draft) . '/restore-preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame(200, $status, json_encode($preview));
        [$status, $body] = $this->http('POST', $this->path($draft) . '/restore', ['expected_revision' => $draft['revision_no'], 'plan_hash' => $preview['plan_hash']]);
        self::assertSame(200, $status, json_encode($body));
        return $body['draft'];
    }

    private function patch(array $draft, string $collection, array $upserts, array $deletes = []): array
    {
        [$status, $body] = $this->http('PATCH', $this->path($draft) . '/' . $collection, ['expected_revision' => $draft['revision_no'], 'upserts' => $upserts, 'deletes' => $deletes]);
        self::assertSame(200, $status, json_encode($body));
        return $body['draft'];
    }

    private function activity(int $kind, array $cohorts = []): array
    {
        return ['activity_kind_id' => (string) $kind, 'payload' => ['evidence' => 'Syntetický popis činnosti'] + ($cohorts === [] ? [] : ['cohorts' => $cohorts])];
    }

    private function profile(): array { return ['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']; }

    private function line(string $account, string $amount, string $side = 'credit', ?int $kind = null, string $counter = '221'): int
    {
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) VALUES(?,?,?,'manual','Syntetický zápis',NOW())")
            ->execute([$this->supplier, $this->period, $this->date]);
        $entry = (int) $this->pdo->lastInsertId();
        $insert = $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,?,?,?,?)');
        $insert->execute([$this->supplier, $entry, 1, $this->accounts[$account], $side, $amount]);
        $line = (int) $this->pdo->lastInsertId();
        $insert->execute([$this->supplier, $entry, 2, $this->accounts[$counter], $side === 'debit' ? 'credit' : 'debit', $amount]);
        foreach (['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $kind ?? $this->kind,
            'tax_regime' => $this->catalog['tax_regime']['values']['subject']] as $axis => $value) {
            $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")
                ->execute([$this->supplier, $line, $this->catalog[$axis]['id'], $value]);
        }
        return $line;
    }

    private function entryOf(int $line): int
    {
        $stmt = $this->pdo->prepare('SELECT entry_id FROM journal_entry_lines WHERE id=?');
        $stmt->execute([$line]);
        return (int) $stmt->fetchColumn();
    }

    private function amount(int $line, string $amount): void
    {
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=? WHERE entry_id=?')->execute([$amount, $this->entryOf($line)]);
    }

    private function deleteEntryOf(int $line): void
    {
        $entry = $this->entryOf($line);
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE line_id=?')->execute([$line]);
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE entry_id=?')->execute([$entry]);
        $this->pdo->prepare('DELETE FROM journal_entries WHERE id=?')->execute([$entry]);
    }

    /** Faktura s nákladem prvního řádku a její dobropisy. */
    private function invoiced(int ...$lines): void
    {
        $currency = (int) $this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,language,currency_default_id,is_customer,is_vendor)
            VALUES(?,'Synthetic vendor','Synthetic street','Synthetic city','10000',203,'vendor@example.test','cs',?,0,1)")->execute([$this->supplier, $currency]);
        $vendor = (int) $this->pdo->lastInsertId();
        $invoice = null;
        foreach ($lines as $line) {
            $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,vendor_invoice_number,document_kind,parent_purchase_invoice_id,issue_date,due_date,received_at,currency_id,vendor_snapshot,created_by)
                VALUES(?,?,?,?,?,'2026-05-01','2026-05-15','2026-05-01',?,'{}',?)")->execute([$this->supplier, $vendor, 'SYNTHETIC-' . $line, $invoice === null ? 'invoice' : 'credit_note', $invoice, $currency, $this->alena]);
            $document = (int) $this->pdo->lastInsertId();
            $invoice ??= $document;
            $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id,doc_type,doc_id,entry_id) SELECT supplier_id,'purchase_invoice',?,entry_id FROM journal_entry_lines WHERE id=?")->execute([$document, $line]);
        }
    }

    private function dimension(string $code): int
    {
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, $code, 'Syntetický druh ' . $code]);
        return (int) $this->pdo->lastInsertId();
    }

    private function user(string $name): int
    {
        $this->pdo->prepare("INSERT INTO users(email,password_hash,name,role) VALUES(?,'x',?,'accountant')")
            ->execute([$name . '-' . $this->supplier . '@example.invalid', 'Uživatel ' . $name]);
        return (int) $this->pdo->lastInsertId();
    }

    private function company(): array
    {
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$supplier]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2026-01-01','cz_504')")->execute([$supplier]);
        $period = (new AccountingPeriodRepository($this->db))->create($supplier, 2026, '2026-01-01', '2026-12-31');
        return [$supplier, $period, (new SystemDimensionCatalog($this->db))->ensureForFramework($supplier, '2026-01-01')];
    }

    private function codes(array $response): array { return [$response[0], $response[1]['error']['code'] ?? null]; }

    private function base(): string { return '/periods/' . $this->period . '/nonprofit-tax'; }

    private function path(array $draft): string { return $this->base() . '/drafts/' . $draft['id']; }

    private function http(string $method, string $path, array $body = [], string $auth = 'session', ?array $permissions = null, array $query = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/accounting' . $path)
            ->withParsedBody($body)->withQueryParams($query)->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)
            ->withAttribute(AuthMiddleware::ATTR_API_TOKEN, null)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-j6-records-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(126, 'Synthetic J6 records', 'staff', true,
                $permissions ?? ['accounting' => 1, 'accounting.periods.close' => 2]))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')->withHeader('X-CSRF-Token', 'synthetic-j6-records-csrf');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
