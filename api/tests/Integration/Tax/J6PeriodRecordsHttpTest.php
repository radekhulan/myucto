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
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6HttpCursor;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PeriodRecordService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Rozhodnutí daňového posouzení uložená k období (#402 bod 8) přes HTTP: uložení z konceptu, použití v jiném konceptu
 * a po resetu, souběh, změna řádku, obnova a práva. Syntetický spolek, rok 2026.
 */
final class J6PeriodRecordsHttpTest extends TestCase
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

    /** T1, T3: druhý autor i reset dostanou stejná rozhodnutí se stejným otiskem; uložení revizi konceptu nemění. */
    public function testSavedDecisionsReachAnotherAuthorAndSurviveReset(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00'), $this->line('518', '80.00', 'debit')];
        $draft = $this->alenaDraft([$lines[0] => $this->business(), $lines[1] => $this->business(), $lines[2] => $this->cost(5000)]);
        $hashes = $this->decisions($draft['id']);
        $saved = $this->walk('save', $draft);
        self::assertSame(['new' => 3], $saved['counts']);
        self::assertSame($draft['revision_no'], $saved['revision'], 'Uložení k období obsah konceptu nemění.');
        self::assertSame(1, count($saved['activities']), 'Doložení činnosti jde s řádky.');
        self::assertNotContains(null, $this->origins($draft['id']));

        $this->actor = $this->borek;
        $other = $this->open();
        $applied = $this->walk('apply', $other);
        self::assertSame(['write' => 3], $applied['counts']);
        self::assertSame($other['revision_no'] + 1, $applied['revision']);
        self::assertSame($hashes, $this->decisions($other['id']));
        $again = $this->walk('apply', ['revision_no' => $applied['revision']] + $other);
        self::assertSame([['same' => 3], $applied['revision']], [$again['counts'], $again['revision']], 'Krok beze změny revizi nezvýší.');
        [$status, $preview] = $this->http('POST', $this->path($other) . '/preview', ['expected_revision' => $again['revision']]);
        self::assertSame(200, $status, json_encode($preview));

        $this->actor = $this->alena;
        [$status, $body] = $this->http('POST', $this->path($draft) . '/reset', ['expected_revision' => $draft['revision_no'], 'profile' => $this->profile()]);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame([], $this->decisions($draft['id']));
        $this->walk('apply', $body['draft']);
        self::assertSame($hashes, $this->decisions($draft['id']));
    }

    /** Použití uložených rozhodnutí zneplatní dřívější náhled: posouzení se s jeho otiskem nepotvrdí, s novým ano. */
    public function testAppliedDecisionsInvalidateTheEarlierPreview(): void
    {
        $line = $this->line('602', '100.00');
        $this->walk('save', $this->alenaDraft([$line => $this->business()]));
        $this->actor = $this->borek;
        $other = $this->patch($this->open(), 'activities', [$this->activity($this->kind)]);
        $other = $this->patch($other, 'decisions', [['source_id' => 'line:' . $line, 'payload' => $this->business('Bořkův doklad')]]);
        $old = $this->preview($other);
        $applied = $this->walk('apply', $other, replace: true);
        self::assertSame(['replace' => 1], $applied['counts']);
        $other['revision_no'] = $applied['revision'];
        $body = ['expected_revision' => $other['revision_no'], 'expected_assessment_id' => null, 'reason' => 'Syntetické potvrzení', 'idempotency_key' => 'k8-stary-nahled'];
        self::assertSame([409, 'nonprofit_tax_preview_changed'], $this->codes($this->http('POST', $this->path($other) . '/confirm', $body + ['expected_preview_hash' => $old['preview_hash']])));
        $new = $this->preview($other);
        self::assertNotSame($old['preview_hash'], $new['preview_hash']);
        [$status, $confirmed] = $this->http('POST', $this->path($other) . '/confirm', $body + ['expected_preview_hash' => $new['preview_hash']]);
        self::assertSame(200, $status, json_encode($confirmed));
    }

    /** Vratka dotace nebo daru převezme uložené rozhodnutí; bez fondu s původním řádkem ji náhled odmítne a řádek uvede. */
    #[\PHPUnit\Framework\Attributes\TestWith(['public_operating_grant', ['public_budget' => true]])]
    #[\PHPUnit\Framework\Attributes\TestWith(['gift', ['claim_exemption' => false, 'income_attribution_evidence' => 'Syntetické přiřazení', 'income_treatment' => 'separate_taxable_income']])]
    public function testRefundFromThePeriodStillNeedsItsFund(string $title, array $facts): void
    {
        $source = $this->line('648', '100.00');
        $refund = $this->line('648', '40.00', 'debit');
        $payload = ['title' => $title, 'evidence' => 'Syntetická smlouva', 'facts' => $facts];
        self::assertSame(['new' => 2], $this->walk('save', $this->alenaDraft([$source => $payload, $refund => $payload]))['counts']);
        $this->actor = $this->borek;
        $other = $this->open();
        $applied = $this->walk('apply', $other);
        self::assertSame(['write' => 2], $applied['counts']);
        $other['revision_no'] = $applied['revision'];
        [$status, $error] = $this->http('POST', $this->path($other) . '/preview', ['expected_revision' => $other['revision_no']]);
        self::assertSame([422, 'nonprofit_tax_review_required', 'line:' . $refund],
            [$status, $error['error']['code'] ?? null, $error['error']['source_id'] ?? null], json_encode($error));
        self::assertSame($this->entryOf($refund), $error['error']['lines']['line:' . $refund]['entry_id'] ?? null, 'Hláška řádek pojmenuje dokladem.');
        self::assertSame('debit', $error['error']['lines']['line:' . $refund]['side'], 'Vratku odliší strana.');
        $anchor = 'line:' . $source;
        $other = $this->patch($other, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => $anchor, 'payload' => ['evidence' => 'Syntetická vratka']]]);
        // Postup z manuálu: kotva, uložit fond, přidat jen vratku. Fond s kotvou přidanou i ručně dá týž výsledek.
        $other = $this->patch($other, 'funding-pools/revenue/' . rawurlencode($anchor) . '/members', ['line:' . $refund]);
        $byManual = $this->preview($other);
        $other = $this->patch($other, 'funding-pools/revenue/' . rawurlencode($anchor) . '/members', [$anchor, 'line:' . $refund]);
        $twice = $this->preview($other);
        self::assertSame([$byManual['summary'], $byManual['counts']], [$twice['summary'], $twice['counts']]);
    }

    /** Uložení k období obsah konceptu nemění: hotový náhled platí dál a posouzení se s ním potvrdí; změna rozhodnutí ho zneplatní. */
    public function testSavingToThePeriodKeepsThePreviewValid(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('518', '80.00', 'debit')];
        $draft = $this->alenaDraft([$lines[0] => $this->business(), $lines[1] => $this->cost(5000)]);
        $preview = $this->preview($draft);
        self::assertSame(['new' => 2], $this->walk('save', $draft)['counts']);
        self::assertNotContains(null, $this->origins($draft['id']), 'Rozhodnutí odkazují na uložené záznamy.');
        self::assertNotContains(null, $this->origins($draft['id'], 'activity'), 'Činnosti také.');
        self::assertSame($preview['preview_hash'], $this->preview($draft)['preview_hash']);
        $confirm = fn (array $draft, string $key): array => $this->http('POST', $this->path($draft) . '/confirm', ['expected_revision' => $draft['revision_no'],
            'expected_assessment_id' => null, 'reason' => 'Syntetické potvrzení', 'idempotency_key' => $key, 'expected_preview_hash' => $preview['preview_hash']]);
        // Obsah rozhodnutí otisk mění i při stejné revizi konceptu.
        $write = function (array $payload) use ($draft, $lines): void {
            $hash = NonprofitTaxRules::hash(['domain' => 'J6DRAFT.decision', 'keys' => ['line:' . $lines[1]], 'payload' => $payload]);
            $this->pdo->prepare('UPDATE nonprofit_tax_draft_decisions SET payload_json=?,record_hash=? WHERE supplier_id=? AND draft_id=? AND source_id=?')
                ->execute([NonprofitTaxRules::canonicalJson($payload), $hash, $this->supplier, $draft['id'], 'line:' . $lines[1]]);
        };
        $write($this->cost(4000));
        self::assertSame([409, 'nonprofit_tax_preview_changed'], $this->codes($confirm($draft, 'synthetic-changed-decision')));
        $write($this->cost(5000));
        [$status, $confirmed] = $confirm($draft, 'synthetic-saved-decision');
        self::assertSame(200, $status, json_encode($confirmed));
        // Nezměnitelná revize se přepočte ze svých podkladů na týž otisk.
        $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentReadService::class)
            ->verify($this->supplier, $this->period, (int) $confirmed['assessment_id']);
    }

    /** Kotva, kterou drží i jiný fond: výpočet řádek pojmenuje dokladem a po odebrání z druhého fondu náhled projde. */
    public function testAnchorHeldByAnotherFundIsNamedAndCanBeResolved(): void
    {
        [$first, $refund, $second] = [$this->line('648', '100.00'), $this->line('648', '40.00', 'debit'), $this->line('648', '70.00')];
        $payload = ['title' => 'public_operating_grant', 'evidence' => 'Syntetická smlouva', 'facts' => ['public_budget' => true]];
        $draft = $this->alenaDraft([$first => $payload, $refund => $payload, $second => $payload]);
        foreach ([$first, $second] as $anchor) {
            $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => 'line:' . $anchor, 'payload' => ['evidence' => 'Syntetický fond']]]);
        }
        $draft = $this->patch($draft, 'funding-pools/revenue/' . rawurlencode('line:' . $first) . '/members', ['line:' . $refund]);
        $members = 'funding-pools/revenue/' . rawurlencode('line:' . $second) . '/members';
        $draft = $this->patch($draft, $members, ['line:' . $first]);
        // Starší koncept: první fond kotvu nemá, drží ji druhý.
        $this->pdo->prepare('DELETE FROM nonprofit_tax_draft_funding_members WHERE supplier_id=? AND draft_id=? AND anchor=? AND member_id=anchor')
            ->execute([$this->supplier, $draft['id'], 'line:' . $first]);
        $this->pdo->exec((string) file_get_contents(dirname(__DIR__, 4) . '/db/migrations/2541_nonprofit_tax_draft_pool_anchor_members.sql'));
        $this->pdo->prepare('UPDATE journal_entry_lines SET line_text=? WHERE id=?')->execute(['Syntetický řádek dotace', $first]);
        [$status, $body] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame([422, 'line:' . $first, ['line:' . $first, 'line:' . $second]], [$status, $body['error']['source_id'] ?? null, $body['error']['pool_anchors'] ?? null]);
        $other = $body['error']['lines']['line:' . $second];
        self::assertSame([$this->entryOf($second), '648', 'credit', 7000], [$other['entry_id'], $other['account_code'], $other['side'], $other['amount_cents']], 'Druhý fond pojmenuje doklad jeho kotvy.');
        $line = $body['error']['lines']['line:' . $first];
        self::assertSame([$this->entryOf($first), 'Syntetický řádek dotace', '648', 10000], [$line['entry_id'], $line['line_text'], $line['account_code'], $line['amount_cents']]);
        // Popis deníku jde jen do rozhraní, API token dostane chybu bez něj.
        [$status, $token] = $this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']], auth: 'bearer', systemWrite: true);
        self::assertSame([422, 'line:' . $first, false], [$status, $token['error']['source_id'] ?? null, isset($token['error']['lines'])], json_encode($token));
        self::assertStringContainsString('two funding pools', \MyInvoice\I18n\ErrorCatalog::lookup($body['error']['message'], 'en'));
        [$status, $body] = $this->http('PATCH', $this->path($draft) . '/' . $members, ['expected_revision' => $draft['revision_no'], 'upserts' => [], 'deletes' => ['line:' . $first]]);
        self::assertSame(200, $status, json_encode($body));
        $this->preview($body['draft']);
        // Červené storno má v deníku částku kladnou, hláška ji ukáže se záporným znaménkem.
        $this->pdo->prepare('UPDATE journal_entry_lines SET is_red_storno=1 WHERE id=?')->execute([$second]);
        $line = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourcePageContext::class)
            ->withErrorLines($this->supplier, 'nonprofit_tax_review_required', ['source_id' => 'line:' . $second])['lines']['line:' . $second];
        self::assertSame(['credit', -7000], [$line['side'], $line['amount_cents']]);
    }

    /** Koncept z doby, kdy fond kotvu mezi členy nedostal: migrace ji doplní, náhled projde a nic dalšího se nezmění. */
    public function testMigrationAddsTheAnchorToAnOlderFund(): void
    {
        [$source, $refund, $grant] = [$this->line('648', '100.00'), $this->line('648', '40.00', 'debit'), $this->line('648', '70.00')];
        $payload = ['title' => 'public_operating_grant', 'evidence' => 'Syntetická smlouva', 'facts' => ['public_budget' => true]];
        $draft = $this->alenaDraft([$source => $payload, $refund => $payload, $grant => $payload]);
        foreach ([$source, $grant] as $anchor) {
            $draft = $this->patch($draft, 'funding-pools', [['pool_kind' => 'revenue', 'anchor' => 'line:' . $anchor, 'payload' => ['evidence' => 'Syntetický fond']]]);
        }
        $draft = $this->patch($draft, 'funding-pools/revenue/' . rawurlencode('line:' . $source) . '/members', ['line:' . $refund]);
        $state = function () use ($draft): array {
            $out = [];
            foreach (['nonprofit_tax_drafts' => 'id', 'nonprofit_tax_draft_funding_pools' => 'draft_id', 'nonprofit_tax_draft_decisions' => 'draft_id', 'nonprofit_tax_draft_funding_members' => 'draft_id'] as $table => $key) {
                $stmt = $this->pdo->prepare("SELECT * FROM {$table} WHERE supplier_id=? AND {$key}=? ORDER BY 1,2,3,4,5");
                $stmt->execute([$this->supplier, $draft['id']]);
                $out[$table] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
            return $out;
        };
        $expected = $state();
        $this->pdo->prepare('DELETE FROM nonprofit_tax_draft_funding_members WHERE supplier_id=? AND draft_id=? AND member_id=?')->execute([$this->supplier, $draft['id'], 'line:' . $source]);
        self::assertSame([422, 'nonprofit_tax_review_required'], $this->codes($this->http('POST', $this->path($draft) . '/preview', ['expected_revision' => $draft['revision_no']])));
        $sql = (string) file_get_contents(dirname(__DIR__, 4) . '/db/migrations/2541_nonprofit_tax_draft_pool_anchor_members.sql');
        foreach (['první spuštění', 'opakované spuštění'] as $run) {
            $this->pdo->exec($sql);
            self::assertSame($expected, $state(), $run);
        }
        $this->preview($draft);
    }

    /** T2: zastaralý stav období je 409, starší původ se neuloží ani s aktuálním stavem, přepsání chce příznak. */
    public function testConcurrentAuthorsDoNotOverwriteEachOther(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $first = $this->walk('save', $draft);
        $this->actor = $this->borek;
        $other = $this->open();
        $other['revision_no'] = $this->walk('apply', $other)['revision'];
        $other = $this->patch($other, 'decisions', [['source_id' => 'line:' . $line, 'payload' => $this->business('Bořkův doklad')]]);
        self::assertSame([null], array_values($this->origins($other['id'])), 'Ruční úprava původ smaže.');
        $refused = $this->walk('save', $other);
        self::assertSame([['overwrite' => 1], $first['head']], [$refused['counts'], $refused['head']], 'Bez příznaku se cizí rozhodnutí nepřepíše.');
        $second = $this->walk('save', $other, replace: true);
        self::assertGreaterThan($first['head'], $second['head']);

        $this->actor = $this->alena;
        [$status, $body] = $this->step('save', $draft, null, false, $first['head'], $this->check($draft));
        self::assertSame([409, 'nonprofit_tax_period_records_changed'], [$status, $body['error']['code']]);
        $stale = $this->walk('save', $draft, replace: true);
        self::assertSame([['stale' => 1], $second['head']], [$stale['counts'], $stale['head']], 'Starý koncept cizí změnu nevrátí.');
        $applied = $this->walk('apply', $draft);
        self::assertSame(['update' => 1], $applied['counts']);
        self::assertSame('Bořkův doklad', $this->payload($draft['id'], $line)['evidence']);

        [, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'decision']);
        self::assertSame([2], array_column($list['rows'], 'version_no'));
        [, $history] = $this->http('GET', $this->base() . '/period-records/' . $list['rows'][0]['id'] . '/history');
        self::assertSame([[2, 'Uživatel borek'], [1, 'Uživatel alena']], array_map(static fn (array $v): array => [$v['version_no'], $v['author']], $history['versions']));
    }

    /**
     * Rozhodnutí uložené k období se i v konceptu jeho autora řídí uloženou verzí: cizí změnu použití převezme a cizí zrušení ho odebere,
     * obojí bez volby „nahradit ruční“. Náhled to předem vypíše i s obsahem a autorem a sám nic nezmění.
     */
    public function testOwnSavedDecisionFollowsTheSavedVersionAfterAPreview(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $this->actor = $this->borek;
        $this->walk('save', $this->alenaDraft([$line => $this->business('Bořkův doklad')]), replace: true);
        $this->actor = $this->alena;
        $plan = $this->plan('apply', $draft);
        self::assertSame([['update' => 1], 'update', 'Uživatel borek', 'Bořkův doklad'],
            [$plan['counts'], $plan['items'][0]['class'], $plan['items'][0]['saved']['author'], $plan['items'][0]['saved']['payload']['evidence']]);
        self::assertSame('Syntetická faktura', $this->payload($draft['id'], $line)['evidence'], 'Náhled koncept nemění.');
        $draft['revision_no'] = $this->walk('apply', $draft)['revision'];
        self::assertSame('Bořkův doklad', $this->payload($draft['id'], $line)['evidence']);
        $this->actor = $this->borek;
        $this->cancelLine($line);
        $this->actor = $this->alena;
        $plan = $this->plan('apply', $draft);
        self::assertSame([['removed' => 1], 'cancelled', 'Uživatel borek'], [$plan['counts'], $plan['items'][0]['saved']['state'], $plan['items'][0]['saved']['author']]);
        self::assertNotNull($this->payload($draft['id'], $line), 'Náhled koncept nemění.');
        $this->walk('apply', $draft);
        self::assertSame([], $this->decisions($draft['id']));
    }

    /**
     * T4: změněná částka řádek pošle k potvrzení. Stejné rozhodnutí výnosu má po opravě částky týž otisk obsahu, přesto se
     * uloží jako nová verze a druhý autor ho pak převezme.
     */
    public function testChangedRowWaitsForConfirmation(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $this->amount($line, '1000.00');
        $this->actor = $this->borek;
        $other = $this->open();
        $applied = $this->walk('apply', $other);
        self::assertSame(['confirm' => 1], $applied['counts']);
        self::assertSame([100000, 10000], [$applied['items'][0]['row']['amount_cents'], $applied['items'][0]['saved']['row']['amount_cents']]);
        self::assertSame([], $this->decisions($other['id']));

        $other = $this->patch(['revision_no' => $applied['revision']] + $other, 'decisions', [['source_id' => 'line:' . $line, 'payload' => $this->business()]]);
        self::assertSame(['resave' => 1], $this->walk('apply', $other)['counts'], 'Shodný obsah s jiným řádkem původ nedostane.');
        self::assertSame([null], array_values($this->origins($other['id'])));
        self::assertSame(['overwrite' => 1], $this->walk('save', $other, replace: true)['counts']);

        $this->actor = $this->alena;
        // Alenin koncept stál na starší verzi: obnova mu nechá návrh a teprve po jeho vyřízení jde uložené rozhodnutí použít.
        $draft = $this->restore($draft);
        [$status, $body] = $this->http('POST', $this->path($draft) . '/period-records/apply-plan', ['revision' => $draft['revision_no']]);
        self::assertSame([409, 'nonprofit_tax_draft_proposals_pending'], [$status, $body['error']['code']]);
        [$status, $body] = $this->http('POST', $this->path($draft) . '/proposals/resolve', ['expected_revision' => $draft['revision_no'], 'apply' => [],
            'dismiss' => [['record_kind' => 'decision', 'record_key' => 'line:' . $line]]]);
        self::assertSame(200, $status, json_encode($body));
        $draft = $body['draft'];
        self::assertSame(['write' => 1], $this->walk('apply', $draft)['counts']);
    }

    /** T5, T10: přeúčtovaný i nový řádek zůstane nerozhodnutý na kterémkoli účtu; zaniklý se vypíše a jde zrušit. */
    public function testRepostedRowIsNeverDecidedSilently(): void
    {
        $camp = $this->line('518', '80.00', 'debit', kind: $this->camp);
        $sport = $this->line('501', '50.00', 'debit');
        $draft = $this->alenaDraft([$camp => $this->cost(5000), $sport => $this->cost(5000)], [$this->kind, $this->camp]);
        $this->walk('save', $draft);
        $this->deleteEntryOf($camp);
        $reposted = $this->line('501', '80.00', 'debit');
        $draft = $this->restore($draft);
        $applied = $this->walk('apply', $draft);
        self::assertSame(['same' => 1, 'undecided' => 1], $this->sorted($applied['counts']));
        self::assertNull($this->payload($draft['id'], $reposted));

        [$status, $gone] = $this->http('GET', $this->path($draft) . '/period-records/vanished');
        self::assertSame(200, $status, json_encode($gone));
        self::assertSame([['activity', (string) $this->camp], ['decision', 'line:' . $camp]], $this->sorted(array_map(
            static fn (array $row): array => [$row['record_kind'], $row['record_key']], $gone['rows'])));
        $cancel = fn (string $note, int $head): array => $this->http('POST', $this->base() . '/period-records/cancel',
            ['ids' => array_column($gone['rows'], 'id'), 'note' => $note, 'expected_head' => $head]);
        self::assertSame([422, 409, 200], [$cancel(' ', $gone['head'])[0], $cancel('Přeúčtováno', $gone['head'] - 1)[0], $cancel('Přeúčtováno', $gone['head'])[0]]);
        self::assertSame([], $this->http('GET', $this->path($draft) . '/period-records/vanished')[1]['rows']);
    }

    /** Nový řádek na odlišně doložené činnosti: náhled ho bez přepsání nevydává za nově uložený, zápis ho neuloží. */
    public function testPlanSeparatesRowsThatNeedTheActivityOverwritten(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00')];
        $draft = $this->alenaDraft([$lines[0] => $this->business()]);
        $this->walk('save', $draft);
        $draft = $this->patch($draft, 'activities', [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Jiný syntetický popis']]]);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $lines[1], 'payload' => $this->business()]]);
        $scope = ['source_ids' => ['line:' . $lines[1]]];
        $plan = $this->plan('save', $draft, $scope);
        self::assertSame([['new_with_activity' => 1], ['overwrite']], [$plan['counts'], array_column($plan['activities'], 'class')]);
        self::assertSame(['activity_conflict' => 1], $this->walk('save', $draft, $scope)['counts']);
        self::assertSame(['new_with_activity' => 1], $this->walk('save', $draft, $scope, true)['counts']);
    }

    /** Uložené rozhodnutí, které kvůli změně činnosti neprojde pravidly, uložené pořád je; použití hlásí, zda něco změní. */
    public function testPlanTellsSavedButRefusedAndWhetherItChangesAnything(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00')];
        $draft = $this->alenaDraft([$lines[0] => $this->business()]);
        $this->walk('save', $draft);
        self::assertSame(0, $this->plan('apply', $draft)['changes']);
        $draft = $this->patch($draft, 'activities', [$this->activity($this->kind, ['member' => 'Syntetický ceník'])]);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $lines[1], 'payload' => $this->business()]]);
        $plan = $this->plan('save', $draft);
        self::assertSame([['refused' => 2], [['line:' . $lines[0], true], ['line:' . $lines[1], false]]],
            [$plan['counts'], array_map(static fn (array $item): array => [$item['source_id'], $item['same'] ?? false], $plan['items'])]);
    }

    /** Další stránka zaniklých nese ověření první: podklady celého období se znovu nečtou. */
    public function testVanishedPagesCarryTheSourceCheck(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00'), $this->line('602', '300.00')];
        $this->walk('save', $this->alenaDraft(array_fill_keys($lines, $this->business())));
        $this->deleteEntryOf($lines[0]);
        $this->deleteEntryOf($lines[1]);
        $this->actor = $this->borek;
        $draft = $this->open();
        $page = fn (array $query): array => $this->http('GET', $this->path($draft) . '/period-records/vanished', query: $query);
        [$status, $first] = $page(['limit' => '1']);
        self::assertSame([200, ['line:' . $lines[0]]], [$status, array_column($first['rows'], 'record_key')], json_encode($first));
        $this->line('602', '400.00');
        $next = ['limit' => '1', 'after' => (string) $first['next']];
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], $this->codes($page($next)));
        [$status, $second] = $page($next + ['check' => $first['check']]);
        self::assertSame([200, ['line:' . $lines[1]]], [$status, array_column($second['rows'], 'record_key')], json_encode($second));
        self::assertSame(400, $page(['check' => 'neplatny!'])[0]);
    }

    /** Zaniklé činnosti nese celé první stránka, i uložené později než její rozhodnutí: další stránky už snímek kvůli druhům neprocházejí. */
    public function testVanishedActivitiesComeWithTheFirstPage(): void
    {
        $kinds = [$this->kind, $this->dimension('K8-DRUHA')];
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00', kind: $kinds[1])];
        $draft = $this->alenaDraft(array_fill_keys($lines, $this->business()), $kinds);
        foreach ($lines as $line) self::assertSame(['new' => 1], $this->walk('save', $draft, ['source_ids' => ['line:' . $line]])['counts']);
        foreach ($lines as $line) $this->deleteEntryOf($line);
        $draft = $this->restore($draft);
        $page = fn (array $query): array => $this->http('GET', $this->path($draft) . '/period-records/vanished', query: ['limit' => '1'] + $query)[1];
        $first = $page([]);
        self::assertSame([(string) $kinds[0], (string) $kinds[1], 'line:' . $lines[0]], array_column($first['rows'], 'record_key'), json_encode($first));
        self::assertSame(['line:' . $lines[1]], array_column($page(['after' => (string) $first['next'], 'check' => $first['check']])['rows'], 'record_key'));
    }

    /** Uložení shodného ručního ho spojí s uloženou verzí: náhled to řekne u rozhodnutí i u doložení, při dalším uložení už jen „uloženo“. */
    public function testSaveNamesTheDecisionsItLinks(): void
    {
        [$first, $second] = [$this->line('602', '100.00'), $this->line('602', '200.00')];
        $this->walk('save', $this->alenaDraft([$first => $this->business()]));
        $this->actor = $this->borek;
        $draft = $this->alenaDraft([$first => $this->business(), $second => $this->business()]);
        $plan = $this->plan('save', $draft);
        self::assertSame([['link' => 1, 'new' => 1], 'link', 'Uživatel alena'],
            [$this->sorted($plan['counts']), $plan['activities'][0]['class'] ?? null, $plan['activities'][0]['saved']['author'] ?? null]);
        $this->walk('save', $draft);
        $again = $this->plan('save', $draft);
        self::assertSame([['same' => 2], [], 0], [$again['counts'], $again['activities'], $again['changes']]);
    }

    /**
     * Návrh titulu podle účtu ustoupí platnému rozhodnutí období: nepoužitému, „k potvrzení“ i použitému, u řádku i u skupiny.
     * Zrušené rozhodnutí a rozhodnutí jiného postavení ho neblokují; ruční koncept bez doložené identity uložená rozhodnutí nemá.
     */
    public function testDecisionOfThePeriodStopsTheTitleSuggestion(): void
    {
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')->execute([$this->supplier, '682', 'Syntetický účet 682', 'revenue']);
        $this->accounts['682'] = (int) $this->pdo->lastInsertId();
        $grant = ['title' => 'public_operating_grant', 'evidence' => 'Syntetická dotace', 'facts' => ['public_budget' => true]];
        $unused = $this->line('682', '100.00');
        $changed = $this->line('682', '200.00');
        $free = $this->line('682', '300.00', kind: $this->camp);
        $this->walk('save', $this->alenaDraft([$unused => $grant, $changed => $grant]));
        $this->amount($changed, '250.00');
        $stored = $this->pdo->query("SELECT * FROM nonprofit_tax_period_records WHERE supplier_id={$this->supplier} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        // Řádky s návrhem a návrh skupiny podle druhu činnosti.
        $offered = function (array $draft): array {
            [$status, $page] = $this->http('GET', $this->path($draft) . '/source');
            self::assertSame(200, $status, json_encode($page));
            [$status, $summary] = $this->http('GET', $this->path($draft) . '/source-groups');
            self::assertSame(200, $status, json_encode($summary));
            $groups = array_column(array_filter($summary['groups'], static fn (array $group): bool => $group['branch'] === 'revenue'), 'title_suggested', 'activity_kind_id');
            return [$this->sorted(array_map(static fn (string $id): int => (int) substr($id, 5), array_keys($page['title_suggestions']))), $groups[$this->kind], $groups[$this->camp]];
        };
        $this->actor = $this->borek;
        $other = $this->open();
        self::assertSame(['confirm' => 1, 'undecided' => 1, 'write' => 1], $this->sorted($this->plan('apply', $other)['counts']));
        self::assertSame([[$free], null, 'gift'], $offered($other));
        $other['revision_no'] = $this->walk('apply', $other)['revision'];
        self::assertSame([[$free], null, 'gift'], $offered($other));
        self::assertSame($grant['title'], $this->payload($other['id'], $unused)['title']);
        self::assertSame($stored, $this->pdo->query("SELECT * FROM nonprofit_tax_period_records WHERE supplier_id={$this->supplier} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));

        // Zrušení jednoho řádku uvolní jen jeho; skupina má pořád druhý.
        $this->cancelLine($changed);
        self::assertSame([[$changed, $free], null, 'gift'], $offered($other));

        // Jiné postavení: uložená rozhodnutí pro něj neplatí.
        [$status, $body] = $this->http('POST', $this->path($other) . '/reset', ['expected_revision' => $other['revision_no'],
            'profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']]);
        self::assertSame(200, $status, json_encode($body));
        $other = $body['draft'];
        self::assertSame([[$unused, $changed, $free], 'gift', 'gift'], $offered($other));
        // Ruční koncept bez doložené identity uložená rozhodnutí použít nemůže, čtení ho proto neodmítne a nic nenajde.
        $saved = new \ReflectionMethod(\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, 'savedForPeriod');
        $action = $this->container->get(\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class);
        foreach ([[['profile' => $this->profile()], ['line:' . $unused => true]],
            [['profile' => ['kind' => 'documented'], 'method' => ['mode' => 'documented_manual']], []]] as [$header, $expected]) {
            self::assertSame($expected, $saved->invoke($action, ['header' => $header, 'supplier_id' => $this->supplier, 'period_id' => $this->period], ['line:' . $unused]));
        }
        $this->cancelLine($unused);
        [$status, $body] = $this->http('POST', $this->path($other) . '/reset', ['expected_revision' => $other['revision_no'], 'profile' => $this->profile()]);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame([[$unused, $changed, $free], 'gift', 'gift'], $offered($body['draft']));
    }

    /** Ruční rozhodnutí řádku změněného od uložení nahradit nejde a náhled to řekne. */
    public function testManualDecisionOfAChangedRowIsMarked(): void
    {
        $line = $this->line('602', '100.00');
        $this->walk('save', $this->alenaDraft([$line => $this->business()]));
        $this->amount($line, '900.00');
        $this->actor = $this->borek;
        $plan = $this->plan('apply', $this->alenaDraft([$line => $this->business('Vlastní faktura')]));
        self::assertSame(['manual', true], [$plan['items'][0]['class'], $plan['items'][0]['row_changed'] ?? false]);
    }

    /** Hledání druhů skončí, jakmile jsou všechny nalezené; chybějící druh projde celý snímek právě jednou. */
    public function testActivityKindSearchStopsWhenAllAreFound(): void
    {
        $read = 0;
        $chunks = static function (int $after) use (&$read): array {
            $read++;
            return ['rows' => [['activity_kind_id' => $after + 2]], 'next_cursor' => $after < 3 ? $after + 1 : null];
        };
        $search = new \ReflectionMethod(J6PeriodRecordService::class, 'activityKinds');
        foreach ([[['1'], ['1'], 1], [['1', '2'], ['1', '2'], 2], [['1', '99'], ['1'], 5]] as [$wanted, $found, $chunksRead]) {
            $read = 0;
            self::assertSame([$found, $chunksRead], [array_map('strval', array_keys($search->invoke(null, $chunks, $wanted))), $read]);
        }
    }

    /** Uložení, přepsání, zrušení a nové uložení jsou čtyři verze téhož klíče; starší se nemění. */
    public function testHistoryKeepsEveryVersion(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business('První doklad')]);
        $this->walk('save', $draft);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $line, 'payload' => $this->business('Druhý doklad')]]);
        $this->walk('save', $draft, replace: true);
        $this->cancelLine($line);
        $this->actor = $this->borek;
        $this->walk('save', $this->alenaDraft([$line => $this->business('Třetí doklad')]));
        [, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'decision']);
        [, $history] = $this->http('GET', $this->base() . '/period-records/' . $list['rows'][0]['id'] . '/history');
        self::assertSame([[4, 'active', 'Třetí doklad', null, 'Uživatel borek'], [3, 'cancelled', 'Druhý doklad', 'Syntetický důvod', 'Uživatel alena'],
            [2, 'active', 'Druhý doklad', null, 'Uživatel alena'], [1, 'active', 'První doklad', null, 'Uživatel alena']],
            array_map(static fn (array $v): array => [$v['version_no'], $v['state'], $v['payload']['evidence'], $v['note'], $v['author']], $history['versions']));
    }

    /** Nejen částka: i jiné datum nebo účet téhož řádku pošle uložené rozhodnutí k potvrzení. */
    #[\PHPUnit\Framework\Attributes\TestWith(['date'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['account'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['activity'])]
    public function testAnyChangeOfTheRowWaitsForConfirmation(string $change): void
    {
        $line = $this->line('602', '100.00');
        $this->walk('save', $this->alenaDraft([$line => $this->business()]));
        match ($change) {
            'date' => $this->pdo->prepare("UPDATE journal_entries SET entry_date='2026-06-01' WHERE id=?")->execute([$this->entryOf($line)]),
            'account' => $this->pdo->prepare('UPDATE journal_entry_lines SET account_id=? WHERE id=?')->execute([$this->accounts['648'], $line]),
            'activity' => $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE line_id=? AND dimension_value_id=?')
                ->execute([$this->dimension('K8-JINY'), $line, $this->kind]),
        };
        $this->actor = $this->borek;
        $other = $this->open();
        self::assertSame(['confirm' => 1], $this->walk('apply', $other)['counts']);
        self::assertSame([], $this->decisions($other['id']));
    }

    /** Vlastní rozhodnutí a doložení po zrušení uložených zůstávají, náhled ale řekne, kdo je u období zrušil a proč. */
    public function testOwnDecisionsAreKeptAndTellWhoCancelledTheSaved(): void
    {
        $line = $this->line('602', '100.00');
        $this->walk('save', $this->alenaDraft([$line => $this->business()]));
        [, $list] = $this->http('GET', $this->base() . '/period-records');
        self::assertSame(200, $this->http('POST', $this->base() . '/period-records/cancel',
            ['ids' => array_column($list['rows'], 'id'), 'note' => 'Syntetický důvod', 'expected_head' => $list['head']])[0]);
        $this->actor = $this->borek;
        $plan = $this->plan('apply', $this->alenaDraft([$line => $this->business('Vlastní faktura')]));
        self::assertSame([['kept' => 1], 0], [$plan['counts'], $plan['changes']]);
        foreach ([$plan['items'][0] ?? null, $plan['activities'][0] ?? null] as $item) {
            self::assertSame(['kept', 'cancelled', 'Uživatel alena', 'Syntetický důvod'],
                [$item['class'] ?? null, $item['saved']['state'] ?? null, $item['saved']['author'] ?? null, $item['saved']['note'] ?? null]);
        }
    }

    /** Zrušený záznam řádku, který v podkladech už není, zůstává dohledatelný i pro čtenáře; po novém uložení ze zrušených zmizí. */
    public function testCancelledRecordsStayListed(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00')];
        $draft = $this->alenaDraft(array_fill_keys($lines, $this->business()));
        $this->walk('save', $draft);
        foreach ($lines as $line) $this->cancelLine($line);
        $this->deleteEntryOf($lines[0]);
        $cancelled = fn (array $query = []): array => $this->http('GET', $this->base() . '/period-records', permissions: ['accounting' => 1], query: ['state' => 'cancelled'] + $query)[1];
        $first = $cancelled(['limit' => '1']);
        self::assertSame(['line:' . $lines[0], 'cancelled', 'Uživatel alena', 'Syntetický důvod', 'Syntetická faktura'], [$first['rows'][0]['record_key'], $first['rows'][0]['state'],
            $first['rows'][0]['author'], $first['rows'][0]['note'], $first['rows'][0]['payload']['evidence']]);
        self::assertSame(['line:' . $lines[1]], array_column($cancelled(['after' => (string) $first['next']])['rows'], 'record_key'));
        $this->actor = $this->borek;
        self::assertSame(['new' => 1], $this->walk('save', $this->alenaDraft([$lines[1] => $this->business()]))['counts']);
        self::assertSame(['line:' . $lines[0]], array_column($cancelled()['rows'], 'record_key'));
        self::assertSame(400, $this->http('GET', $this->base() . '/period-records', query: ['state' => 'neplatny'])[0]);
    }

    /** Návrh přenosu z verze, kterou u období mezitím nahradila novější, to řekne u rozhodnutí i u činnosti. */
    public function testRestoreProposalTellsThePeriodMovedOn(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $this->actor = $this->borek;
        $other = $this->open();
        $applied = $this->walk('apply', $other);
        $other = $this->patch(['revision_no' => $applied['revision']] + $other, 'activities',
            [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Jiný syntetický popis']]]);
        $other = $this->patch($other, 'decisions', [['source_id' => 'line:' . $line, 'payload' => $this->business('Jiná syntetická faktura')]]);
        $this->walk('save', $other, replace: true);
        $this->actor = $this->alena;
        $this->deleteEntryOf($line);
        $draft = $this->restore($draft);
        $proposals = $this->container->get(NonprofitTaxDraftRepository::class)->proposalPage($this->supplier, $draft['id']);
        self::assertSame(['activity' => 'superseded', 'decision' => 'superseded'],
            $this->sorted(array_map(static fn (array $detail): ?string => $detail['period_record'] ?? null, array_column($proposals, 'detail', 'record_kind'))));
    }

    /** Stav u návrhu je dnešní, ne z doby obnovy; pro jiné postavení uložené neplatí, proto se u návrhu neuvede. */
    public function testProposalStateIsReadTodayAndOnlyForTheSamePosture(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $states = fn (int $id): array => array_map(static fn (array $row): ?string => $row['detail']['period_record'] ?? null,
            $this->container->get(NonprofitTaxDraftRepository::class)->proposalPage($this->supplier, $id));
        // Koncept bez neměnného snímku k porovnání: návrh vznikne i z platné uložené verze.
        $this->pdo->prepare('UPDATE nonprofit_tax_drafts SET source_manifest_id=NULL WHERE id=?')->execute([$draft['id']]);
        $draft = $this->restore($draft);
        self::assertSame(['current'], $states($draft['id']));
        $this->cancelLine($line);
        self::assertSame(['superseded'], $states($draft['id']));
        // Id záznamu, který firmě nepatří nebo patří jinému řádku (klon databáze): stav se neuvede.
        $this->pdo->prepare("UPDATE nonprofit_tax_draft_carry_proposals SET record_key='line:999999999' WHERE draft_id=?")->execute([$draft['id']]);
        self::assertSame([null], $states($draft['id']));

        $second = $this->line('602', '200.00');
        $this->actor = $this->borek;
        $draft = $this->alenaDraft([$second => $this->business()]);
        $this->walk('save', $draft);
        $this->amount($second, '900.00');
        $body = ['expected_revision' => $draft['revision_no'], 'profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']];
        [, $preview] = $this->http('POST', $this->path($draft) . '/restore-preview', $body);
        self::assertSame([200, 0], [$this->http('POST', $this->path($draft) . '/restore', $body + ['plan_hash' => $preview['plan_hash']])[0], $preview['counts']['period_kept']]);
        self::assertSame([null], $states($draft['id']));
    }

    /** T6: obnova bez návrhu přenosu jen u platné verze; starší verze návrh dostane, změna postavení původ smaže. */
    public function testRestoreKeepsProposalUnlessThePeriodHoldsTheDecision(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00'), $this->line('602', '300.00')];
        $draft = $this->alenaDraft(array_fill_keys($lines, $this->business()));
        $this->walk('save', $draft);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $lines[1], 'payload' => $this->business()]]);
        $this->cancelLine($lines[2]);
        foreach ($lines as $line) $this->amount($line, '900.00');
        [, $preview] = $this->http('POST', $this->path($draft) . '/restore-preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame([3, 2, 1], [$preview['counts']['changed'], $preview['counts']['proposals'], $preview['counts']['period_kept']],
            'Náhled řekne, kolik nepřevzatých záznamů návrh nemá a zůstává u období.');
        $draft = $this->restore($draft);
        $proposals = array_column($this->container->get(NonprofitTaxDraftRepository::class)->proposalPage($this->supplier, $draft['id']), 'record_key');
        self::assertSame($this->sorted(['line:' . $lines[1], 'line:' . $lines[2]]), $this->sorted($proposals),
            'Ruční a zrušené rozhodnutí dostane návrh, platné uložené čeká u období.');
    }

    public function testPostureChangeClearsTheOrigin(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $body = ['expected_revision' => $draft['revision_no'], 'profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']];
        [$status, $preview] = $this->http('POST', $this->path($draft) . '/restore-preview', $body);
        self::assertSame(200, $status, json_encode($preview));
        [$status, $restored] = $this->http('POST', $this->path($draft) . '/restore', $body + ['plan_hash' => $preview['plan_hash']]);
        self::assertSame(200, $status, json_encode($restored));
        self::assertSame([], array_filter($this->origins($draft['id'])));
        self::assertSame([], array_filter($this->origins($draft['id'], 'activity')));
    }

    /** T7: zrušené rozhodnutí použití z konceptu odebere; nové uložení založí další verzi. */
    public function testCancelledDecisionIsRemovedAndCanBeSavedAgain(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $this->cancelLine($line);
        $applied = $this->walk('apply', $draft);
        self::assertSame(['removed' => 1], $applied['counts']);
        $draft = $this->patch(['revision_no' => $applied['revision']] + $draft, 'decisions', [['source_id' => 'line:' . $line, 'payload' => $this->business()]]);
        $fresh = $this->line('602', '200.00');
        $draft = $this->restore($draft);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $fresh, 'payload' => $this->business()]]);
        $saved = $this->walk('save', $draft);
        self::assertSame(['new' => 2], $saved['counts']);
        // Náhled i zápis jmenují jen řádek, jehož rozhodnutí u období někdo zrušil; nikdy neuložený řádek jen počítají.
        self::assertSame(['line:' . $line], array_column($saved['items'], 'source_id'));
        self::assertSame(['cancelled', 'Uživatel alena', 'Syntetický důvod'],
            [$saved['items'][0]['saved']['state'], $saved['items'][0]['saved']['author'], $saved['items'][0]['saved']['note']]);
        self::assertArrayNotHasKey('row_changed', $saved['items'][0]);
        [, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'decision']);
        self::assertSame([1, 3], $this->sorted(array_column($list['rows'], 'version_no')));
    }

    /** T8: ruční rozhodnutí se nepřepíše; návrat k uloženému nahradí jen řádky, které uložené rozhodnutí mají. */
    public function testManualDecisionsStayUnlessReturnedToTheSavedOne(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00'), $this->line('602', '300.00')];
        $draft = $this->alenaDraft(array_fill_keys([$lines[0], $lines[1]], $this->business()));
        $this->walk('save', $draft);
        $draft = $this->patch($draft, 'decisions', array_map(fn (int $line): array => ['source_id' => 'line:' . $line,
            'payload' => $this->business('Ruční')], $lines));
        $this->amount($lines[1], '900.00');
        $draft = $this->restore($draft);
        $this->http('POST', $this->path($draft) . '/proposals/resolve', ['expected_revision' => $draft['revision_no'], 'dismiss' => [],
            'apply' => [['record_kind' => 'decision', 'record_key' => 'line:' . $lines[1]]]]);
        ++$draft['revision_no'];
        $kept = $this->walk('apply', $draft);
        self::assertSame([['manual' => 3], $draft['revision_no']], [$kept['counts'], $kept['revision']]);
        $group = 'revenue|' . $this->accounts['602'] . '|main|' . $this->kind . '|subject';
        $returned = $this->walk('apply', $draft, ['group' => $group], true);
        self::assertSame(['manual' => 2, 'replace' => 1], $this->sorted($returned['counts']));
        self::assertSame(['Syntetická faktura', 'Ruční', 'Ruční'], array_map(fn (int $line): string => $this->payload($draft['id'], $line)['evidence'], $lines));
    }

    /** Nedoložená kohorta: nová verze, kterou pravidla s vlastním doložením činnosti odmítnou, starou v konceptu nenechá. */
    public function testRefusedNewVersionLeavesNoOldDecision(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $this->actor = $this->borek;
        $other = $this->open();
        $other['revision_no'] = $this->walk('apply', $other)['revision'];
        $other = $this->patch($other, 'activities', [$this->activity($this->kind, ['member' => 'Syntetický ceník'])]);
        $other = $this->patch($other, 'decisions', [['source_id' => 'line:' . $line, 'payload' => $this->business() + ['cohort' => 'member']]]);
        $conflict = $this->walk('save', $other);
        self::assertSame(['activity_conflict' => 1], $conflict['counts'], 'Řádek s nepotvrzenou změnou činnosti se neuloží.');
        self::assertSame(['overwrite' => 1], $this->walk('save', $other, replace: true)['counts']);

        $this->actor = $this->alena;
        $draft = $this->patch($draft, 'activities', [$this->activity($this->kind)]);
        $applied = $this->walk('apply', $draft);
        self::assertSame(['refused_removed' => 1], $applied['counts']);
        self::assertSame('cohort', $applied['items'][0]['error']['field']);
        self::assertSame('manual', $applied['activities'][0]['class']);
        self::assertSame([], $this->decisions($draft['id']));
    }

    /** Nahrazení ručních bere jen rozhodnutí řádků: vlastní doložení činnosti zůstává a uložené, které s ním neprojde, to řekne. */
    public function testReplacingManualKeepsOwnActivityEvidence(): void
    {
        $line = $this->line('602', '100.00');
        $saved = $this->patch($this->open(), 'activities', [$this->activity($this->kind, ['member' => 'Syntetický ceník'])]);
        $saved = $this->patch($saved, 'decisions', [['source_id' => 'line:' . $line, 'payload' => $this->business() + ['cohort' => 'member']]]);
        $this->walk('save', $saved);
        $this->actor = $this->borek;
        $own = $this->alenaDraft([$line => $this->business('Ruční')]);
        $kept = $this->walk('apply', $own, replace: true);
        self::assertSame([['saved_refused' => 1], 'cohort', 'manual', $own['revision_no']],
            [$kept['counts'], $kept['items'][0]['error']['field'], $kept['activities'][0]['class'], $kept['revision']]);
        self::assertSame('Ruční', $this->payload($own['id'], $line)['evidence']);

        self::assertArrayNotHasKey('own_refused', $kept['items'][0]);

        $own = $this->patch($own, 'activities', [['activity_kind_id' => (string) $this->kind,
            'payload' => ['evidence' => 'Vlastní syntetický popis', 'cohorts' => ['member' => 'Vlastní syntetický ceník']]]]);
        self::assertSame(['replace' => 1], $this->walk('apply', $own, replace: true)['counts']);
        self::assertSame('member', $this->payload($own['id'], $line)['cohort']);
        self::assertSame([null], array_values($this->origins($own['id'], 'activity')), 'Doložení činnosti zůstalo vlastní.');
    }

    /** Neprojde-li s vlastní činností ani uložené, ani ruční rozhodnutí, položka řekne obojí. */
    public function testReplacingReportsThatTheManualDecisionFailsToo(): void
    {
        $line = $this->line('602', '100.00');
        $this->walk('save', $this->alenaDraft([$line => $this->business()]));
        $this->actor = $this->borek;
        $own = $this->patch($this->open(), 'activities', [$this->activity($this->kind, ['member' => 'Syntetický ceník'])]);
        $own = $this->patch($own, 'decisions', [['source_id' => 'line:' . $line, 'payload' => $this->business('Ruční')]]);
        $kept = $this->walk('apply', $own, replace: true);
        self::assertSame([['saved_refused' => 1], true], [$kept['counts'], $kept['items'][0]['own_refused'] ?? false]);
    }

    /** Zaniklý řádek i jeho činnost s platnou verzí u období: náhled obnovy je počítá mezi ponechané, ne mezi převzaté. */
    public function testRestoreCountsTheVanishedActivityKeptForThePeriod(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $this->deleteEntryOf($line);
        [, $preview] = $this->http('POST', $this->path($draft) . '/restore-preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame([1, 1, 0, 2], [$preview['counts']['vanished'], $preview['counts']['activity_vanished'], $preview['counts']['proposals'], $preview['counts']['period_kept']]);
    }

    /** Součty náhledu platí i pro zápis přes víc chunků, když se přepisuje činnost. */
    public function testPlanMatchesTheWriteAcrossChunks(): void
    {
        $lines = [];
        for ($i = 0; $i < 510; $i++) $lines[] = $this->line('602', '10.00');
        $draft = $this->alenaDraft(array_fill_keys(array_slice($lines, 0, 5), $this->business()));
        $this->walk('save', $draft);
        $draft = $this->patch($draft, 'activities', [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Jiný syntetický popis']]]);
        foreach (array_chunk(array_slice($lines, 5), 400) as $part) {
            $draft = $this->patch($draft, 'decisions', array_map(fn (int $line): array => ['source_id' => 'line:' . $line, 'payload' => $this->business()], $part));
        }
        $planned = [];
        $after = null;
        $head = null;
        do {
            [$status, $step] = $this->http('POST', $this->path($draft) . '/period-records/save-plan', ['revision' => $draft['revision_no'], 'replace' => true]
                + ($after === null ? [] : ['after' => $after, 'expected_head' => $head]));
            self::assertSame(200, $status, json_encode($step));
            foreach ($step['counts'] as $class => $count) $planned[$class] = ($planned[$class] ?? 0) + $count;
            $head = $step['head'];
            $after = $step['next'];
        } while ($after !== null);
        $written = $this->walk('save', $draft, replace: true)['counts'];
        // Druhý chunk zápisu už vidí činnost přepsanou, proto mu řádky vyjdou jako prostě nové; počet uložených je stejný.
        $stored = static fn (array $counts): int => ($counts['new'] ?? 0) + ($counts['new_with_activity'] ?? 0) + ($counts['overwrite'] ?? 0);
        self::assertSame([['new_with_activity' => 505, 'same' => 5], 505, 5], [$this->sorted($planned), $stored($written), $written['same']]);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM nonprofit_tax_period_records WHERE supplier_id=? AND record_kind='decision'");
        $count->execute([$this->supplier]);
        self::assertSame(510, (int) $count->fetchColumn());
    }

    /** T11: přerušené uložení i použití pokračuje; hotové kroky přeskočí. Dva chunky podkladu. */
    public function testInterruptedApplyContinues(): void
    {
        $lines = [];
        for ($i = 0; $i < 510; $i++) $lines[] = $this->line('602', '10.00');
        $draft = $this->alenaDraft(array_fill_keys(array_slice($lines, 0, 400), $this->business()));
        $draft = $this->patch($draft, 'decisions', array_map(fn (int $line): array => ['source_id' => 'line:' . $line, 'payload' => $this->business()], array_slice($lines, 400)));
        [$status, $first] = $this->step('save', $draft, null, false, 0, $this->check($draft));
        self::assertSame(200, $status, json_encode($first));
        $written = $first['counts']['new'];
        self::assertSame(['new' => 510 - $written, 'same' => $written], $this->sorted($this->walk('save', $draft)['counts']));
        $this->actor = $this->borek;
        $other = $this->open();
        $head = $this->head();
        [$status, $first] = $this->step('apply', $other, null, false, $head, $this->check($other));
        self::assertSame(200, $status, json_encode($first));
        self::assertNotNull($first['next']);
        $written = $first['counts']['write'];
        $rest = $this->walk('apply', ['revision_no' => $first['revision']] + $other);
        self::assertSame(['same' => $written, 'write' => 510 - $written], $this->sorted($rest['counts']));
        self::assertCount(510, $this->decisions($other['id']));

        // Změna činnosti: dotčená rozhodnutí se spočítají jednou, v prvním kroku a za celé období, ne znovu v každém kroku.
        $other['revision_no'] = $rest['revision'];
        $other = $this->patch($other, 'activities', [$this->activity($this->kind, ['member' => 'Syntetický ceník'])]);
        $other = $this->patch($other, 'decisions', [['source_id' => 'line:' . $lines[0], 'payload' => $this->business() + ['cohort' => 'member']]]);
        $plan = $this->plan('save', $other);
        self::assertSame($this->invalidated(510), $plan['invalidated']);
        [$status, $next] = $this->http('POST', $this->path($other) . '/period-records/save-plan',
            ['revision' => $other['revision_no'], 'after' => $plan['next'], 'expected_head' => $plan['head']]);
        self::assertSame([200, null], [$status, $next['invalidated']]);

        // Přerušené použití změněné činnosti: první krok ji zapíše, další odeberou zbytek neplatných rozhodnutí.
        $this->walk('save', $other, ['source_ids' => ['line:' . $lines[0]]], true);
        $this->actor = $this->alena;
        self::assertSame($this->invalidated(510), $this->plan('apply', $draft)['invalidated']);
        [$status, $first] = $this->step('apply', $draft, null, false, $this->head(), $this->check($draft));
        self::assertSame(200, $status, json_encode($first));
        $draft['revision_no'] = $first['revision'];
        $left = count($this->decisions($draft['id'])) - 1;
        self::assertGreaterThan(0, $left);
        self::assertSame($this->invalidated($left, false), $this->plan('apply', $draft, ['source_ids' => ['line:' . $lines[0]]])['invalidated']);
        $this->walk('apply', $draft);
        self::assertSame(['line:' . $lines[0]], array_keys($this->decisions($draft['id'])));
    }

    /** Zápis bez platného ověření podkladů neprojde a zastaralý koncept ověření nedostane. */
    public function testWriteNeedsAFreshSourceCheck(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        self::assertSame(400, $this->step('save', $draft, null, false, 0, 'neplatny')[0]);
        $cursors = $this->container->get(J6HttpCursor::class);
        $binding = ['actor_id' => $this->actor, 'supplier_id' => $this->supplier, 'period_id' => $this->period, 'object_kind' => 'draft',
            'object_id' => $draft['id'], 'kind' => 'period_records', 'source_input_hash' => $draft['source_input_hash']];
        [$status, $body] = $this->step('save', $draft, null, false, 0, $cursors->encode($binding, time() - J6PeriodRecordService::CHECK_TTL_SECONDS - 5));
        self::assertSame([409, 'nonprofit_tax_period_records_check_expired'], [$status, $body['error']['code']]);
        $this->amount($line, '900.00');
        foreach (['save-plan', 'apply-plan'] as $plan) {
            [$status, $body] = $this->http('POST', $this->path($draft) . '/period-records/' . $plan, ['revision' => $draft['revision_no']]);
            self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code']]);
        }
    }

    /** Řádku se změnilo datum: rozsah chunku ho nad starým snímkem nenajde, zaniklý ale není. */
    public function testStaleDraftDoesNotReportMovedRowAsVanished(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $head = $this->walk('save', $draft)['head'];
        $check = $this->check($draft);
        $this->pdo->prepare("UPDATE journal_entries SET entry_date='2026-07-01' WHERE id=?")->execute([$this->entryOf($line)]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], $this->codes($this->http('GET', $this->path($draft) . '/period-records/vanished')));
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'],
            $this->codes($this->step('save', $draft, null, false, $head, $check, ['source_ids' => ['line:' . $line]])));
    }

    /** Řádek přeřazený na jiný druh činnosti: zastaralý koncept platnou činnost nenabídne jako zaniklou. */
    public function testStaleDraftDoesNotReportUnknownActivityAsVanished(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE line_id=? AND dimension_value_id=?')
            ->execute([$this->camp, $line, $this->kind]);
        $this->actor = $this->borek;
        $this->walk('save', $this->alenaDraft([$line => $this->business()], [$this->camp]), replace: true);
        $this->actor = $this->alena;
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], $this->codes($this->http('GET', $this->path($draft) . '/period-records/vanished')));
    }

    /** Neprůkazná činnost ani činnost, jejíž řádky pravidla odmítla, se k období neuloží ani s přepsáním. */
    public function testRefusedActivityIsNotSaved(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00')];
        $draft = $this->alenaDraft([$lines[0] => $this->business()]);
        $head = $this->walk('save', $draft)['head'];
        $empty = $this->patch($draft, 'activities', [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => '']]]);
        $refused = $this->walk('save', $empty, replace: true);
        self::assertSame([['refused' => 1, 'undecided' => 1], [], $head], [$this->sorted($refused['counts']), $refused['activities'], $refused['head']]);

        $partial = $this->patch($empty, 'activities', [$this->activity($this->kind, ['member' => 'Syntetický ceník', 'public' => ''])]);
        $partial = $this->patch($partial, 'decisions', [['source_id' => 'line:' . $lines[1], 'payload' => $this->business() + ['cohort' => 'member']]]);
        $refused = $this->walk('save', $partial, replace: true);
        self::assertSame([['activity_conflict' => 1, 'refused' => 1], ['refused'], $head],
            [$this->sorted($refused['counts']), array_column($refused['activities'], 'class'), $refused['head']], 'Kohorta bez podkladu činnost zastaví.');
    }

    /** Změna činnosti: převzatý řádek, který s ní pravidla odmítnou, v konceptu nezůstane a ruční se vypíše. */
    public function testChangedActivityRemovesDecisionsItInvalidates(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00')];
        $draft = $this->patch($this->open(), 'activities', [$this->activity($this->kind, ['member' => 'Syntetický ceník', 'public' => 'Syntetický ceník'])]);
        $draft = $this->patch($draft, 'decisions', array_map(fn (int $line): array => ['source_id' => 'line:' . $line,
            'payload' => $this->business() + ['cohort' => 'member']], $lines));
        $this->walk('save', $draft, ['source_ids' => ['line:' . $lines[0]]]);

        $this->actor = $this->borek;
        $other = $this->open();
        $other['revision_no'] = $this->walk('apply', $other)['revision'];
        $other = $this->patch($other, 'activities', [$this->activity($this->kind, ['public' => 'Syntetický ceník'])]);
        $other = $this->patch($other, 'decisions', [['source_id' => 'line:' . $lines[1], 'payload' => $this->business() + ['cohort' => 'public']]]);
        self::assertSame($this->invalidated(1), $this->plan('save', $other, ['source_ids' => ['line:' . $lines[1]]])['invalidated']);
        $changed = $this->walk('save', $other, ['source_ids' => ['line:' . $lines[1]]], true);
        self::assertSame([['overwrite'], [['member']]], [array_column($changed['activities'], 'class'), array_column($changed['activities'], 'removed_cohorts')]);

        $this->actor = $this->alena;
        $narrow = $this->plan('apply', $draft, ['source_ids' => ['line:' . $lines[1]]]);
        self::assertSame([['update'], $this->invalidated(1)], [array_column($narrow['activities'], 'class'), $narrow['invalidated']],
            'Užší rozsah ohlásí převzaté řádky, které sám neopraví.');
        self::assertSame(['manual_refused' => 1], $narrow['counts']);
        $draft['revision_no'] = $this->walk('apply', $draft, ['source_ids' => ['line:' . $lines[1]]])['revision'];
        self::assertSame($this->invalidated(1, false), $this->plan('apply', $draft, ['source_ids' => ['line:' . $lines[1]]])['invalidated'],
            'Ohlášení trvá, i když už je činnost v konceptu aktuální.');
        $applied = $this->walk('apply', $draft);
        self::assertSame(['manual_refused' => 1, 'refused_removed' => 1], $this->sorted($applied['counts']));
        self::assertSame(['cohort', 'cohort'], array_column(array_column($applied['items'], 'error'), 'field'));
        self::assertSame(['line:' . $lines[1]], array_keys($this->decisions($draft['id'])), 'Ruční rozhodnutí zůstává.');
    }

    /** Zrušená činnost: seznam řekne, kolik rozhodnutí na ní stojí; použití odebere činnost i převzaté řádky. */
    public function testCancelledActivityRemovesItsDecisions(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('518', '80.00', 'debit')];
        $draft = $this->alenaDraft([$lines[0] => $this->business(), $lines[1] => $this->cost(5000)]);
        $this->walk('save', $draft);
        [, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'activity']);
        self::assertSame([2], array_column($list['rows'], 'dependents'));
        self::assertSame(200, $this->http('POST', $this->base() . '/period-records/cancel',
            ['ids' => [$list['rows'][0]['id']], 'note' => 'Syntetický důvod', 'expected_head' => $list['head']])[0]);
        $applied = $this->walk('apply', $draft);
        self::assertSame([['refused_removed' => 2], ['removed']], [$applied['counts'], array_column($applied['activities'], 'class')]);
        self::assertSame([[], []], [$this->decisions($draft['id']), $this->origins($draft['id'], 'activity')]);
    }

    /** Nové uložení zrušené činnosti ohlásí rozhodnutí období, která s novým doložením neplatí. */
    public function testResavedCancelledActivityReportsInvalidatedDecisions(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00')];
        $draft = $this->patch($this->open(), 'activities', [$this->activity($this->kind, ['member' => 'Syntetický ceník', 'public' => 'Syntetický ceník'])]);
        $draft = $this->patch($draft, 'decisions', array_map(fn (int $line): array => ['source_id' => 'line:' . $line,
            'payload' => $this->business() + ['cohort' => 'member']], $lines));
        $this->walk('save', $draft);
        [, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'activity']);
        $this->http('POST', $this->base() . '/period-records/cancel',
            ['ids' => [$list['rows'][0]['id']], 'note' => 'Syntetický důvod', 'expected_head' => $list['head']]);
        $draft['revision_no'] = $this->walk('apply', $draft)['revision'];
        $draft = $this->patch($draft, 'activities', [$this->activity($this->kind, ['public' => 'Syntetický ceník'])]);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $lines[0], 'payload' => $this->business() + ['cohort' => 'public']]]);
        $plan = $this->plan('save', $draft);
        self::assertSame([['new'], $this->invalidated(2)], [array_column($plan['activities'], 'class'), $plan['invalidated']]);
        $saved = $plan['activities'][0]['saved'];
        self::assertSame(['cancelled', 'Uživatel alena', 'Syntetický důvod'], [$saved['state'], $saved['author'], $saved['note']]);
    }

    /** Zrušené doložení činnosti použití ohlásí; doložení, které u období nikdy nebylo, náhled uložení jen uvede jako nové. */
    public function testApplyTellsWhoCancelledTheActivityEvidence(): void
    {
        $draft = $this->alenaDraft([$this->line('602', '100.00') => $this->business()]);
        self::assertSame([['new', null]], array_map(static fn (array $item): array => [$item['class'], $item['saved']], $this->plan('save', $draft)['activities']));
        $this->walk('save', $draft);
        [, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'activity']);
        self::assertSame(200, $this->http('POST', $this->base() . '/period-records/cancel',
            ['ids' => [$list['rows'][0]['id']], 'note' => 'Syntetický důvod', 'expected_head' => $list['head']])[0]);
        $this->actor = $this->borek;
        $plan = $this->plan('apply', $this->open());
        self::assertSame(['refused' => 1], $plan['counts']);
        $item = $plan['activities'][0];
        self::assertSame(['cancelled', 'cancelled', 'Uživatel alena', 'Syntetický důvod'], [$item['class'], $item['saved']['state'], $item['saved']['author'], $item['saved']['note']]);
        self::assertSame(0, $plan['changes'], 'Upozornění nic nezapisuje.');
    }

    /** Celý tok: změněný řádek zůstane po obnově u období, jeho zrušení obsah neztratí a znovu rozhodnutý řádek projde až k potvrzení. */
    public function testCancelledRecordKeptByTheRestoreStaysReachable(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $this->amount($line, '150.00');
        $draft = $this->restore($draft);
        self::assertSame([], $this->decisions($draft['id']));
        $this->actor = $this->borek;
        $this->cancelLine($line);
        $this->actor = $this->alena;
        $applied = $this->walk('apply', $draft);
        self::assertSame([['cancelled' => 1], $draft['revision_no']], [$applied['counts'], $applied['revision']]);
        $item = $applied['items'][0];
        self::assertTrue($item['row_changed'] ?? false, 'Zrušené rozhodnutí vzniklo pro částku 100 Kč.');
        self::assertSame(['line:' . $line, null, 'cancelled', 'Uživatel borek', 'Syntetický důvod', 'Syntetická faktura'],
            [$item['source_id'], $item['title'], $item['saved']['state'], $item['saved']['author'], $item['saved']['note'], $item['saved']['payload']['evidence']]);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $line, 'payload' => $item['saved']['payload']]]);
        self::assertSame(['new' => 1], $this->walk('save', $draft)['counts']);
        [$status, $confirmed] = $this->http('POST', $this->path($draft) . '/confirm', ['expected_revision' => $draft['revision_no'], 'expected_assessment_id' => null,
            'expected_preview_hash' => $this->preview($draft)['preview_hash'], 'reason' => 'Syntetické potvrzení', 'idempotency_key' => 'k8-cely-tok']);
        self::assertSame(200, $status, json_encode($confirmed));
    }

    /** Úbytek fondu na doložení činnosti nestojí: odlišná ani neprůkazná činnost ho nezastaví a sama se neuloží. */
    public function testFundDecreaseDoesNotDependOnActivity(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('911', '50.00', 'debit')];
        $draft = $this->alenaDraft([$lines[0] => $this->business()]);
        $this->walk('save', $draft);
        $decrease = ['title' => 'other_use', 'evidence' => 'Syntetické použití fondu'];
        foreach (['Jiný syntetický popis', ''] as $evidence) {
            $draft = $this->patch($draft, 'activities', [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => $evidence]]]);
            $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $lines[1], 'payload' => $decrease]]);
            $plan = $this->plan('save', $draft, ['source_ids' => ['line:' . $lines[1]]]);
            self::assertSame([['new' => 1], []], [$plan['counts'], $plan['activities']]);
        }
        self::assertSame(['new' => 1], $this->walk('save', $draft, ['source_ids' => ['line:' . $lines[1]]])['counts']);
        [, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'activity']);
        self::assertSame([['Syntetický popis činnosti'], [1]], [array_column(array_column($list['rows'], 'payload'), 'evidence'), array_column($list['rows'], 'dependents')]);
    }

    /** Použití úbytku fondu zrušenou činnost z konceptu neodebere, jiný řádek na ní stát může. */
    public function testAppliedFundDecreaseLeavesTheActivity(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('911', '50.00', 'debit')];
        $draft = $this->alenaDraft([$lines[0] => $this->business(), $lines[1] => ['title' => 'other_use', 'evidence' => 'Syntetické použití fondu']]);
        $this->walk('save', $draft);
        [, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'activity']);
        $this->http('POST', $this->base() . '/period-records/cancel',
            ['ids' => [$list['rows'][0]['id']], 'note' => 'Syntetický důvod', 'expected_head' => $list['head']]);
        $applied = $this->walk('apply', $draft, ['source_ids' => ['line:' . $lines[1]]]);
        self::assertSame([['same' => 1], [], $draft['revision_no']], [$applied['counts'], $applied['activities'], $applied['revision']]);
        self::assertCount(1, $this->origins($draft['id'], 'activity'));
    }

    /** Přijetí na fond stojí na činnosti jen jako dar v ročním testu (úzké postavení, nepodnikatelská činnost). */
    public function testFundReceiptDependsOnActivityOnlyInTheAnnualTest(): void
    {
        $receipt = $this->line('911', '100.00');
        $facts = ['claim_exemption' => false, 'asset_purpose' => false, 'income_attribution_evidence' => 'Syntetický dar'];
        foreach (['narrow_vpp' => ['nonbusiness_activity', 1], 'non_vpp' => ['separate_taxable_income', 0]] as $profile => [$treatment, $dependents]) {
            $this->actor = $profile === 'narrow_vpp' ? $this->alena : $this->borek;
            $draft = $this->patch($this->open(['kind' => $profile, 'evidence' => 'Syntetické stanovy']), 'activities', [$this->activity($this->kind)]);
            $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $receipt,
                'payload' => ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => $facts + ['income_treatment' => $treatment]]]]);
            $posture = $this->plan('save', $draft)['posture'];
            self::assertSame(['new' => 1], $this->walk('save', $draft)['counts'], $profile);
            [, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'activity', 'posture' => $posture]);
            self::assertSame($dependents === 0 ? [] : [$dependents], array_column($list['rows'], 'dependents'), $profile);
        }
    }

    /** Oddíl 9: zúčtování fondu, jehož přijetí zaniklo, použití převezme; přijetí vypíše jako zaniklé a posouzení nejde potvrdit. */
    public function testReleaseWithoutItsReceiptCannotBeConfirmed(): void
    {
        $receipt = $this->line('911', '100.00');
        $release = $this->line('648', '40.00', 'credit', null, '911');
        $facts = ['claim_exemption' => false, 'asset_purpose' => false];
        $draft = $this->alenaDraft([$receipt => ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => $facts
                + ['income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetický dar']],
            $release => ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => $facts + ['receipt' => ['line_id' => $receipt]]]]);
        self::assertSame(['new' => 2], $this->walk('save', $draft)['counts']);
        $confirm = fn (array $of, int $revision): array => $this->http('POST', $this->path($of) . '/confirm', ['expected_revision' => $revision,
            'expected_assessment_id' => null, 'reason' => 'Syntetické potvrzení', 'idempotency_key' => 'synthetic-lost-receipt-' . $this->supplier]);
        $this->pdo->exec('SAVEPOINT k8_receipt');
        self::assertSame(200, $confirm($draft, $draft['revision_no'])[0], 'S přijetím potvrdit jde.');
        $this->pdo->exec('ROLLBACK TO SAVEPOINT k8_receipt');
        $this->deleteEntryOf($receipt);
        $this->actor = $this->borek;
        $other = $this->open();
        $applied = $this->walk('apply', $other);
        self::assertSame(['write' => 1], $applied['counts']);
        self::assertSame(['line:' . $receipt], array_column($this->http('GET', $this->path($other) . '/period-records/vanished')[1]['rows'], 'record_key'));
        [$status, $body] = $confirm($other, $applied['revision']);
        self::assertSame([422, 'nonprofit_tax_facts_incomplete', 'Odkaz na přijetí daru musí být kreditní řádek fondu.'],
            [$status, $body['error']['code'] ?? null, $body['error']['message'] ?? null], json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /** Seznam jde omezit na skupinu řádků a postavení, aby šla zrušit celá skupina. */
    public function testListFiltersByGroupAndPosture(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('518', '80.00', 'debit')];
        $draft = $this->alenaDraft([$lines[0] => $this->business(), $lines[1] => $this->cost(5000)]);
        $posture = $this->plan('save', $draft)['posture'];
        $this->walk('save', $draft);
        [, $all] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'decision', 'posture' => $posture]);
        self::assertCount(2, $all['rows']);
        $group = array_column(array_column($all['rows'], 'row'), 'group', 'line_id')[$lines[1]];
        [, $one] = $this->http('GET', $this->base() . '/period-records', query: ['group' => $group, 'posture' => $posture]);
        self::assertSame(['line:' . $lines[1]], array_column($one['rows'], 'record_key'));
        self::assertSame([], $this->http('GET', $this->base() . '/period-records', query: ['posture' => 'jine'])[1]['rows']);
        foreach ([['group' => 'neplatna'], ['group' => [$group]], ['group' => $group, 'kind' => 'activity'], ['posture' => ''], ['posture' => [$posture]], ['posture' => 'č']] as $query) {
            self::assertSame(400, $this->http('GET', $this->base() . '/period-records', query: $query)[0], json_encode($query));
        }
    }

    /** První kohorta zneplatní rozhodnutí bez kohorty, i když se žádná neodebírá. */
    public function testFirstCohortCountsDecisionsWithoutOne(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '200.00')];
        $draft = $this->alenaDraft(array_fill_keys($lines, $this->business()));
        $this->walk('save', $draft);
        $draft = $this->patch($draft, 'activities', [$this->activity($this->kind, ['member' => 'Syntetický ceník'])]);
        $draft = $this->patch($draft, 'decisions', [['source_id' => 'line:' . $lines[0], 'payload' => $this->business() + ['cohort' => 'member']]]);
        $plan = $this->plan('save', $draft);
        self::assertSame([[[]], $this->invalidated(2)], [array_column($plan['activities'], 'removed_cohorts'), $plan['invalidated']]);
        self::assertSame(['overwrite' => 1, 'refused' => 1], $this->sorted($plan['counts']));
    }

    /** Oddíl 4: shodné ruční rozhodnutí dostane původ; převzaté se starší verzí a jiným otiskem čeká na potvrzení. */
    public function testIdenticalManualDecisionIsLinkedAndOutdatedOneWaits(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        $this->actor = $this->borek;
        $other = $this->alenaDraft([$line => $this->business()]);
        $item = $this->plan('apply', $other)['activities'][0] ?? null;
        self::assertSame(['link', 'Uživatel alena'], [$item['class'] ?? null, $item['saved']['author'] ?? null], 'Náhled předem řekne, že se doložení bude řídit uloženou verzí.');
        $linked = $this->walk('apply', $other);
        self::assertSame([['link' => 1], $other['revision_no']], [$linked['counts'], $linked['revision']], 'Připsání původu není změna konceptu.');
        self::assertNotContains(null, $this->origins($other['id']));
        self::assertNotContains(null, $this->origins($other['id'], 'activity'));

        $this->amount($line, '1000.00');
        $this->actor = $this->alena;
        $draft = $this->patch($this->restore($draft), 'decisions', [['source_id' => 'line:' . $line, 'payload' => $this->business()]]);
        self::assertSame(['overwrite' => 1], $this->walk('save', $draft, replace: true)['counts']);
        $this->amount($line, '100.00');
        $this->actor = $this->borek;
        self::assertSame(['confirm_removed' => 1], $this->walk('apply', $other)['counts']);
        self::assertSame([], $this->decisions($other['id']));
    }

    /** Náhled řekne, v čem se rozhodnutí liší, a řádky se stejným datem, účtem a částkou rozliší doklad a popis. */
    public function testPreviewAndListNameTheDocumentAndTheDifference(): void
    {
        $lines = [$this->line('602', '100.00'), $this->line('602', '100.00')];
        foreach ($lines as $index => $line) {
            $this->pdo->prepare('UPDATE journal_entries SET document_no=?,description=? WHERE id=?')->execute(['T-' . $index, 'Syntetická operace ' . $index, $this->entryOf($line)]);
        }
        $entries = [['document_no' => 'T-0', 'description' => 'Syntetická operace 0'], ['document_no' => 'T-1', 'description' => 'Syntetická operace 1']];
        $draft = $this->alenaDraft(array_fill_keys($lines, $this->business()));
        $this->walk('save', $draft);
        $draft = $this->patch($draft, 'decisions', array_map(fn (int $line): array => ['source_id' => 'line:' . $line, 'payload' => $this->business('Ruční doklad')], $lines));
        $difference = [['field' => 'evidence', 'draft' => 'Ruční doklad', 'saved' => 'Syntetická faktura']];
        foreach (['apply' => 'manual', 'save' => 'overwrite'] as $mode => $class) {
            $items = $this->plan($mode, $draft)['items'];
            self::assertSame([$class, $class], array_column($items, 'class'));
            self::assertSame($entries, array_column($items, 'entry'), $mode);
            self::assertSame([$difference, $difference], array_column($items, 'differences'), $mode);
        }
        self::assertSame([$difference], array_column($this->plan('apply', $draft, ['source_ids' => ['line:' . $lines[0]], 'replace' => true])['items'], 'differences'), 'Potvrzení po Vrátit uložené.');

        // Odkaz na řádek přijetí se ukáže s dokladem; smazaný a řádek cizí firmy (číslo jde z těla požadavku) bez něj.
        $service = $this->container->get(J6PeriodRecordService::class);
        $shown = function (int $supplier, int $saved) use ($service, $lines): array {
            $items = [['source_id' => 'line:' . $lines[0], 'differences' => [['field' => 'facts.receipt.line_id', 'draft' => $lines[1], 'saved' => $saved]]]];
            $item = new \ReflectionMethod($service, 'withEntries')->invoke($service, $supplier, $items)[0];
            return [$item['entry'], $item['differences'][0]['draft_entry'], $item['differences'][0]['saved_entry']];
        };
        self::assertSame([$entries[0], $entries[1], null], $shown($this->supplier, PHP_INT_MAX));
        self::assertSame([null, null, null], $shown($this->company()[0], $lines[0]));

        $this->cancelLine($lines[1]);
        $listed = fn (array $query): array => array_column($this->http('GET', $this->base() . '/period-records', query: $query)[1]['rows'], 'entry', 'record_key');
        self::assertSame(['line:' . $lines[0] => $entries[0]], $listed(['kind' => 'decision']));
        self::assertSame(['line:' . $lines[1] => $entries[1]], $listed(['state' => 'cancelled']));

        $this->deleteEntryOf($lines[0]);
        self::assertSame(['line:' . $lines[0] => null], $listed(['kind' => 'decision']), 'Smazaný řádek doklad nemá.');
        $gone = $this->http('GET', $this->path($this->restore($draft)) . '/period-records/vanished')[1]['rows'];
        self::assertSame([null], array_column(array_filter($gone, static fn (array $row): bool => $row['record_kind'] === 'decision'), 'entry'));
    }

    /** Doklady se čtou po nejvýš 400 řádcích, krok náhledu jich vypíše až 500. */
    public function testPreviewNamesTheDocumentsOfAFullStep(): void
    {
        $lines = [];
        for ($i = 0; $i < 401; $i++) $lines[] = $this->line('602', '100.00');
        $draft = $this->alenaDraft(array_fill_keys($lines, $this->business()));
        $this->walk('save', $draft);
        $draft = $this->patch($draft, 'decisions', array_map(fn (int $line): array => ['source_id' => 'line:' . $line, 'payload' => $this->business('Ruční')], $lines));
        $items = $this->plan('apply', $draft, ['source_ids' => array_map(static fn (int $line): string => 'line:' . $line, $lines)])['items'];
        self::assertCount(401, $items);
        self::assertSame(array_fill(0, 401, ['document_no' => null, 'description' => 'Syntetický zápis']), array_column($items, 'entry'));
    }

    /** Rozhodnutí platí jen pro postavení, pod kterým vzniklo. */
    public function testOtherPostureDoesNotSeeTheDecisions(): void
    {
        $line = $this->line('602', '100.00');
        $this->walk('save', $this->alenaDraft([$line => $this->business()]));
        $this->actor = $this->borek;
        $other = $this->open(['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']);
        self::assertSame(['undecided' => 1], $this->walk('apply', $other)['counts']);
    }

    /** Náhled po krocích stojí na jednom stavu období. */
    public function testPlanContinuesOnlyOnTheSameHead(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $path = $this->path($draft) . '/period-records/save-plan';
        $head = $this->plan('save', $draft)['head'];
        self::assertSame(400, $this->http('POST', $path, ['revision' => $draft['revision_no'], 'after' => 0])[0]);
        self::assertSame(200, $this->http('POST', $path, ['revision' => $draft['revision_no'], 'after' => 0, 'expected_head' => $head])[0]);
        $this->walk('save', $draft);
        self::assertSame([409, 'nonprofit_tax_period_records_changed'],
            $this->codes($this->http('POST', $path, ['revision' => $draft['revision_no'], 'after' => 0, 'expected_head' => $head])));
    }

    public function testNullRevisionCannotBypassTheDraftCheck(): void
    {
        $draft = $this->alenaDraft([$this->line('602', '100.00') => $this->business()]);
        $path = $this->path($draft) . '/period-records/save';
        $plan = $this->plan('save', $draft);
        self::assertSame(400, $this->http('POST', $path, ['revision' => null, 'expected_head' => $plan['head'], 'check' => $plan['check']])[0]);
        self::assertSame(400, $this->http('POST', $path . '-plan', ['revision' => null])[0]);
        self::assertSame($plan['head'], $this->head());
    }

    public function testInvalidInputIsRejectedBeforeTheDatabase(): void
    {
        $draft = $this->alenaDraft([$this->line('602', '100.00') => $this->business()]);
        $list = $this->base() . '/period-records';
        foreach ([['kind' => 'other'], ['kind' => ['decision']], ['after' => '-1'], ['after' => '99999999999999999999'], ['limit' => '501']] as $query) {
            self::assertSame(400, $this->http('GET', $list, query: $query)[0], json_encode($query));
        }
        $many = array_map(static fn (int $i): string => 'line:' . $i, range(1, 501));
        foreach ([['after' => -1], ['after' => '1'], ['source_ids' => []], ['source_ids' => ['line:0']], ['source_ids' => ['line:1', 'line:1']], ['source_ids' => $many],
            ['group' => 'x'], ['group' => 'a', 'source_ids' => ['line:1']], ['replace' => 1], ['unknown' => 1]] as $body) {
            self::assertSame(400, $this->http('POST', $this->path($draft) . '/period-records/save-plan', ['revision' => $draft['revision_no']] + $body)[0], json_encode(array_keys($body)));
        }
        foreach ([[], ['1'], [0], [1, 1], range(1, 501)] as $ids) {
            self::assertSame(400, $this->http('POST', $list . '/cancel', ['ids' => $ids, 'note' => 'Syntetický důvod', 'expected_head' => 0])[0]);
        }
    }

    /** Záznam jiné firmy ani jiného období se nenajde. */
    public function testRecordsOfAnotherCompanyAreNotFound(): void
    {
        $head = $this->walk('save', $this->alenaDraft([$this->line('602', '100.00') => $this->business()]))['head'];
        $next = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2027, '2027-01-01', '2027-12-31');
        [$own, $period] = [$this->supplier, $this->period];
        [$foreign, $foreignPeriod] = $this->company();
        foreach ([[$own, $next], [$foreign, $foreignPeriod]] as [$this->supplier, $this->period]) {
            self::assertSame([404, 'nonprofit_tax_period_record_not_found'], $this->codes($this->http('GET', $this->base() . '/period-records/' . $head . '/history')));
            self::assertSame([404, 'nonprofit_tax_period_record_not_found'], $this->codes($this->http('POST', $this->base() . '/period-records/cancel',
                ['ids' => [$head], 'note' => 'Syntetický důvod', 'expected_head' => 0])));
            self::assertSame([], $this->http('GET', $this->base() . '/period-records')[1]['rows']);
        }
        [$this->supplier, $this->period] = [$foreign, $period];
        self::assertSame(404, $this->http('GET', $this->base() . '/period-records')[0]);
        $this->supplier = $own;
    }

    /**
     * Dvě spojení nad potvrzenými daty: zamykací čtení uložených záznamů nezamkne řádky autorů, zápis odvolaný souběhem (1020) se
     * zopakuje a firma s převzatými rozhodnutími jde celá smazat.
     */
    public function testConcurrentConnectionsAndCompanyPurge(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        self::assertNotContains(null, $this->origins($draft['id']));
        $other = Connection::withoutSharedTestConnection(fn (): Connection => new Connection($this->container->get(\MyInvoice\Infrastructure\Config\Config::class)));
        $suppliers = (int) $other->pdo()->query('SELECT COUNT(*) FROM supplier')->fetchColumn();
        $this->pdo->commit();
        try {
            $other->pdo()->exec('SET SESSION innodb_lock_wait_timeout=1');
            $touch = $other->pdo()->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?');
            $this->pdo->beginTransaction();
            $records = $this->container->get(\MyInvoice\Repository\NonprofitTaxPeriodRecordRepository::class);
            $locked = $records->latest($this->supplier, $this->period, 'rules:non_vpp', 'decision', ['line:' . $line], true);
            self::assertSame('Uživatel alena', $locked['line:' . $line]['author']);
            $touch->execute([$this->alena]);
            $this->pdo->rollBack();

            $service = $this->container->get(J6PeriodRecordService::class);
            $attempts = 0;
            $head = (new \ReflectionMethod($service, 'transaction'))->invoke($service, function () use (&$attempts, $other, $records): int {
                $this->pdo->query('SELECT COUNT(*) FROM nonprofit_tax_period_records')->fetchColumn();
                if (++$attempts === 1) $other->pdo()->prepare("UPDATE nonprofit_tax_period_records SET note='Souběh' WHERE supplier_id=?")->execute([$this->supplier]);
                return $records->head($this->supplier, $this->period, true);
            });
            self::assertSame(2, $attempts, 'Odvolaná transakce se zopakuje.');
            self::assertGreaterThan(0, $head);
            self::assertSame(1, substr_count((string) file_get_contents((string) (new \ReflectionClass($service))->getFileName()), 'periods->transaction('));
        } finally {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            (new \MyInvoice\Service\System\CompanyPurgeService($this->db))->purge($this->supplier, true, false);
            $this->pdo->prepare('DELETE FROM users WHERE id IN (?,?)')->execute([$this->alena, $this->borek]);
            self::assertSame($suppliers, (int) $other->pdo()->query('SELECT COUNT(*) FROM supplier')->fetchColumn());
            $other->close();
        }
    }

    /** T9: potvrzená revize uložená rozhodnutí nečte; pozdější uložení, zrušení ani použití ji nezmění. */
    public function testConfirmedRevisionIsIndependentOfTheRecords(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $this->walk('save', $draft);
        [$status, $confirmed] = $this->http('POST', $this->path($draft) . '/confirm', ['expected_revision' => $draft['revision_no'],
            'expected_assessment_id' => null, 'reason' => 'Syntetické potvrzení', 'idempotency_key' => 'synthetic-period-records-' . $this->supplier]);
        self::assertSame(200, $status, json_encode($confirmed));
        $read = fn (): array => $this->http('GET', '/nonprofit-tax-assessments/' . $confirmed['assessment_id']);
        $before = $read();
        self::assertSame(200, $before[0]);
        $this->cancelLine($line);
        $this->actor = $this->borek;
        $this->walk('save', $this->alenaDraft([$line => $this->business('Bořkův doklad')]), replace: true);
        $this->actor = $this->alena;
        self::assertSame($before, $read());
    }

    /** T9, práva: čtení nestačí, token API nesmí, cizí koncept 404, uzavřené období nic nepustí. */
    public function testPermissionsAndClosedPeriod(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->alenaDraft([$line => $this->business()]);
        $check = $this->check($draft);
        $head = $this->walk('save', $draft)['head'];
        $read = ['accounting' => 1];
        self::assertSame(200, $this->http('GET', $this->base() . '/period-records', permissions: $read)[0]);
        self::assertSame(403, $this->http('POST', $this->path($draft) . '/period-records/save-plan', ['revision' => $draft['revision_no']], permissions: $read)[0]);
        $cancel = ['ids' => [$head], 'note' => 'Syntetický důvod', 'expected_head' => $head];
        self::assertSame(403, $this->http('POST', $this->base() . '/period-records/cancel', $cancel, permissions: $read)[0]);
        self::assertSame(403, $this->http('GET', $this->base() . '/period-records', auth: 'bearer')[0]);
        $sessionOnly = (new \ReflectionClassConstant(ApiScopeMiddleware::class, 'BEARER_SESSION_ONLY'))->getValue();
        foreach ([$this->base() . '/period-records', $this->path($draft) . '/period-records/save'] as $path) {
            self::assertNotSame([], array_filter($sessionOnly, static fn (string $pattern): bool => preg_match($pattern, '/api/accounting' . $path) === 1), $path);
            $permission = (new RoutePermissionMap())->match('POST', '/api/accounting' . $path . ($path === $this->base() . '/period-records' ? '/cancel' : ''));
            self::assertSame(['accounting.periods.close', AccessLevel::WRITE], [$permission->key, $permission->minimum]);
        }
        $this->actor = $this->borek;
        self::assertSame(404, $this->http('GET', $this->path($draft) . '/period-records/vanished')[0]);
        $this->actor = $this->alena;
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE id=?")->execute([$this->period]);
        foreach (['save', 'apply'] as $mode) {
            self::assertSame([409, 'nonprofit_tax_period_locked'], $this->codes($this->step($mode, $draft, null, false, $head, $check)));
            self::assertSame([409, 'nonprofit_tax_period_locked'],
                $this->codes($this->http('POST', $this->path($draft) . '/period-records/' . $mode . '-plan', ['revision' => $draft['revision_no']])));
        }
        self::assertSame([409, 'nonprofit_tax_period_locked'], $this->codes($this->http('POST', $this->base() . '/period-records/cancel', $cancel)));
    }

    /** T12: ruční metoda s doloženým postavením má vlastní záznamy; bez doložené identity akce řekne proč. */
    public function testManualMethodWithoutIdentityIsRefused(): void
    {
        foreach ([['kind' => 'documented', 'evidence' => 'Syntetické stanovy']] as $profile) {
            try {
                J6PeriodRecordService::posture(['profile' => $profile, 'method' => ['mode' => 'documented_manual']]);
                self::fail('Koncept bez identity musí být odmítnut.');
            } catch (\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException $error) {
                self::assertSame('nonprofit_tax_period_records_posture', $error->errorCode);
            }
        }
        self::assertSame('rules:non_vpp', J6PeriodRecordService::posture(['profile' => ['kind' => 'non_vpp']]));
        self::assertSame('manual:svj', J6PeriodRecordService::posture(['profile' => ['kind' => 'documented', 'entity_kind' => 'svj'], 'method' => ['mode' => 'documented_manual']]));
    }

    /** Všechny kroky náhledu a zápisu za sebou jako klient; počty a výpisy sečtené, `head` a `revision` z posledního kroku. */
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

    /** První krok náhledu. */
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

    /** Dotčená rozhodnutí zkušebního druhu činnosti v náhledu. */
    private function invalidated(int $decisions, bool $pending = true): array
    {
        return [['activity_kind_id' => (string) $this->kind, 'decisions' => $decisions, 'pending' => $pending]];
    }

    private function check(array $draft): string
    {
        return $this->plan('apply', $draft)['check'];
    }

    private function head(): int
    {
        return $this->http('GET', $this->base() . '/period-records')[1]['head'];
    }

    private function cancelLine(int $line): void
    {
        [, $list] = $this->http('GET', $this->base() . '/period-records', query: ['kind' => 'decision']);
        $id = array_column($list['rows'], 'id', 'record_key')['line:' . $line];
        [$status, $body] = $this->http('POST', $this->base() . '/period-records/cancel', ['ids' => [$id], 'note' => 'Syntetický důvod', 'expected_head' => $list['head']]);
        self::assertSame(200, $status, json_encode($body));
    }

    /** @param array<int,array<string,mixed>> $decisions @param ?list<int> $kinds */
    private function alenaDraft(array $decisions, ?array $kinds = null): array
    {
        $draft = $this->patch($this->open(), 'activities', array_map(fn (int $kind): array => $this->activity($kind), $kinds ?? [$this->kind]));
        $upserts = [];
        foreach ($decisions as $line => $payload) $upserts[] = ['source_id' => 'line:' . $line, 'payload' => $payload];
        return $this->patch($draft, 'decisions', $upserts);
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

    private function patch(array $draft, string $collection, array $upserts): array
    {
        [$status, $body] = $this->http('PATCH', $this->path($draft) . '/' . $collection, ['expected_revision' => $draft['revision_no'], 'upserts' => $upserts, 'deletes' => []]);
        self::assertSame(200, $status, json_encode($body));
        return $body['draft'];
    }

    private function activity(int $kind, array $cohorts = []): array
    {
        return ['activity_kind_id' => (string) $kind, 'payload' => ['evidence' => 'Syntetický popis činnosti'] + ($cohorts === [] ? [] : ['cohorts' => $cohorts])];
    }

    private function profile(): array { return ['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']; }

    private function business(string $evidence = 'Syntetická faktura'): array { return ['title' => 'business', 'evidence' => $evidence]; }

    private function cost(int $deductible): array
    {
        return ['title' => 'cost', 'evidence' => 'Syntetický nákup', 'deductible_cents' => $deductible, 'legal_basis' => 'zdp_24'];
    }

    /** @return array<string,string> */
    private function decisions(int $draft): array
    {
        $stmt = $this->pdo->prepare('SELECT source_id,record_hash FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? ORDER BY source_id');
        $stmt->execute([$this->supplier, $draft]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function payload(int $draft, int $line): ?array
    {
        $stmt = $this->pdo->prepare('SELECT payload_json FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? AND source_id=?');
        $stmt->execute([$this->supplier, $draft, 'line:' . $line]);
        $json = $stmt->fetchColumn();
        return $json === false ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string,?int> */
    private function origins(int $draft, string $kind = 'decision'): array
    {
        [$table, $key] = $kind === 'decision' ? ['nonprofit_tax_draft_decisions', 'source_id'] : ['nonprofit_tax_draft_activities', 'activity_kind_id'];
        $stmt = $this->pdo->prepare("SELECT {$key},period_record_id FROM {$table} WHERE supplier_id=? AND draft_id=? ORDER BY {$key}");
        $stmt->execute([$this->supplier, $draft]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function line(string $account, string $amount, string $side = 'credit', ?int $kind = null, string $counter = '221'): int
    {
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) VALUES(?,?,'2026-05-01','manual','Syntetický zápis',NOW())")
            ->execute([$this->supplier, $this->period]);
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

    /** @return array{0:int,1:int,2:array<string,mixed>} */
    private function company(): array
    {
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$supplier]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2026-01-01','cz_504')")->execute([$supplier]);
        $period = (new AccountingPeriodRepository($this->db))->create($supplier, 2026, '2026-01-01', '2026-12-31');
        return [$supplier, $period, (new SystemDimensionCatalog($this->db))->ensureForFramework($supplier, '2026-01-01')];
    }

    private function sorted(array $values): array
    {
        array_is_list($values) ? sort($values) : ksort($values);
        return $values;
    }

    private function codes(array $response): array { return [$response[0], $response[1]['error']['code'] ?? null]; }

    private function base(): string { return '/periods/' . $this->period . '/nonprofit-tax'; }

    private function path(array $draft): string { return $this->base() . '/drafts/' . $draft['id']; }

    private function http(string $method, string $path, array $body = [], string $auth = 'session', ?array $permissions = null, array $query = [], bool $systemWrite = false): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/accounting' . $path)
            ->withParsedBody($body)->withQueryParams($query)->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)
            ->withAttribute(AuthMiddleware::ATTR_API_TOKEN, $systemWrite ? ['scope' => 'read_write', 'system_write' => true] : null)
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
