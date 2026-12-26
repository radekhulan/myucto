<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\Property\PropertyProfileRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentConfirmationService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentReadService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftAvailability;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftGate;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PreviewCache;
use MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Obnova konceptu J6 (#451): převzetí rozpracovaných dat do aktuálních podkladů a postavení,
 * návrhy přenosu pro nepřevzaté, plan_hash mezi náhledem a obnovou. Jen syntetická data.
 */
final class J6DraftRestoreTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private int $supplier;
    private int $period;
    private int $actor;
    private array $catalog;
    private int $kind;
    private array $accounts = [];
    private array $previewTokens = [];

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
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2026-01-01','cz_504')")
            ->execute([$this->supplier]);
        $this->period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2026-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'SPORT', 'Syntetický druh sport']);
        $this->kind = (int) $this->pdo->lastInsertId();
        foreach (['221' => 'asset', '518' => 'expense', '602' => 'revenue', '682' => 'revenue', '662' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previewTokens as $token) {
            $cache = $this->container->get(J6PreviewCache::class);
            try { $cache->removeOwnedDirectory($cache->previewPath($token, true)); } catch (\Throwable) {}
        }
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testStaleSourcesCarryUnchangedRowsAndKeepTheRestAsProposals(): void
    {
        $kept = $this->line('602', '100.00');
        $changed = $this->line('602', '200.00');
        $vanished = $this->line('602', '300.00');
        $draft = $this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']);
        $draft = $this->decide($draft, [$kept => $this->business(), $changed => $this->business(), $vanished => $this->business()]);
        $this->pdo->prepare("UPDATE journal_entry_lines SET amount='250.00' WHERE id=?")->execute([$changed]);
        $this->pdo->prepare("UPDATE journal_entry_lines SET amount='250.00' WHERE entry_id=(SELECT entry_id FROM (SELECT entry_id FROM journal_entry_lines WHERE id=?) x) AND id<>?")->execute([$changed, $changed]);
        $this->deleteEntryOf($vanished);
        $new = $this->line('602', '400.00');

        $preview = $this->restorePreview($draft);
        self::assertFalse($preview['posture_changed']);
        self::assertTrue($preview['source_changed']);
        self::assertSame([1, 1, 1, 1, 0, 2], [$preview['counts']['carried'], $preview['counts']['changed'], $preview['counts']['vanished'],
            $preview['counts']['new'], $preview['counts']['review'], $preview['counts']['proposals']]);
        self::assertSame($draft['revision_no'], $this->repository()->find($this->supplier, $draft['id'])['revision_no'], 'Náhled do konceptu nezapisuje.');
        self::assertSame(['line:' . $changed], array_column($this->page($draft, $preview, 'changed'), 'source_id'));
        self::assertSame(['line:' . $new], array_column($this->page($draft, $preview, 'new'), 'source_id'));

        $restored = $this->restore($draft, $preview);
        self::assertSame($draft['revision_no'] + 1, $restored['revision_no']);
        self::assertNotSame($draft['source_input_hash'], $restored['source_input_hash']);
        self::assertSame(['line:' . $kept], array_column($this->repository()->page($this->supplier, $draft['id'], 'decision'), 'source_id'));
        $proposals = $this->repository()->proposalPage($this->supplier, $draft['id']);
        self::assertSame([['decision', 'line:' . $changed, 'line:' . $changed, 'changed'], ['decision', 'line:' . $vanished, null, 'vanished']],
            array_map(static fn (array $p): array => [$p['record_kind'], $p['record_key'], $p['candidate_key'], $p['reason']], $proposals));
        self::assertEquals($this->business(), $proposals[0]['payload']);

        // Nevyřízené návrhy: náhled i potvrzení server odmítne stejným důvodem, jaký ukáže příznak.
        $actions = J6DraftAvailability::evaluate($this->gate()->state($this->supplier, $this->period, $restored, true, false));
        self::assertSame([false, 'nonprofit_tax_draft_proposals_pending'], [$actions['preview']['allowed'], $actions['preview']['code']]);
        self::assertSame([false, 'nonprofit_tax_draft_proposals_pending'], [$actions['confirm']['allowed'], $actions['confirm']['code']]);
        self::assertTrue($actions['resolve']['allowed']);
        $this->expectFailure('nonprofit_tax_draft_proposals_pending', 409, fn () => $this->previewCalculation($restored));
        $this->expectFailure('nonprofit_tax_draft_proposals_pending', 409, fn () => $this->confirm($restored, 'pending'));

        $this->expectFailure('nonprofit_tax_draft_proposal_not_applicable', 409, fn () => $this->drafts()->resolveProposals($this->supplier, $this->period,
            $draft['id'], $restored['revision_no'], [['record_kind' => 'decision', 'record_key' => 'line:' . $vanished]], [], $this->actor));
        $resolved = $this->drafts()->resolveProposals($this->supplier, $this->period, $draft['id'], $restored['revision_no'],
            [['record_kind' => 'decision', 'record_key' => 'line:' . $changed]], [['record_kind' => 'decision', 'record_key' => 'line:' . $vanished]], $this->actor);
        self::assertSame([], $this->repository()->proposalPage($this->supplier, $draft['id']));
        self::assertEqualsCanonicalizing(['line:' . $changed, 'line:' . $kept], array_column($this->repository()->page($this->supplier, $draft['id'], 'decision'), 'source_id'));
        $actions = J6DraftAvailability::evaluate($this->gate()->state($this->supplier, $this->period, $resolved, true, false));
        self::assertTrue($actions['preview']['allowed']);
    }

    public function testRenamedDimensionKeepsEveryDecision(): void
    {
        $first = $this->line('602', '100.00');
        $second = $this->line('518', '50.00', 'debit');
        $draft = $this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$first => $this->business(), $second => $this->cost(5000)]);
        $this->pdo->prepare("UPDATE dimension_values SET name='Přejmenovaný druh',code='SPORT2' WHERE id=?")->execute([$this->kind]);

        $preview = $this->restorePreview($draft);
        self::assertTrue($preview['source_changed'], 'Název dimenze je v podkladech, otisk podkladů se mění.');
        self::assertSame([2, 0, 0], [$preview['counts']['carried'], $preview['counts']['changed'], $preview['counts']['proposals']]);
        $this->restore($draft, $preview);
        self::assertCount(2, $this->repository()->page($this->supplier, $draft['id'], 'decision'));
    }

    /** Změna postavení: fakta se přenesou, volby a závěry čekají jako návrh; výsledek pravidel se ukáže. */
    public function testPostureChangeCarriesFactsAndProposesChoices(): void
    {
        $business = $this->line('602', '100.00');
        $nonbusiness = $this->line('602', '200.00');
        $gift = $this->line('682', '300.00');
        $cost = $this->line('518', '40.00', 'debit');
        $draft = $this->open(['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']);
        $giftPayload = ['title' => 'gift', 'evidence' => 'Syntetická darovací smlouva',
            'facts' => ['claim_exemption' => true, 'qualifying_purpose' => true, 'election_evidence' => 'Syntetická volba']];
        $draft = $this->decide($draft, [$business => $this->business(), $nonbusiness => ['title' => 'nonbusiness', 'evidence' => 'Syntetická hlavní činnost', 'facts' => []],
            $gift => $giftPayload, $cost => $this->cost(4000)]);
        $draft = $this->activity($draft);
        $this->legal('broad_vpp', 'public_benefit_company', 0);

        $preview = $this->restorePreview($draft);
        self::assertTrue($preview['posture_changed']);
        self::assertFalse($preview['source_changed']);
        self::assertSame(['broad_vpp', 1], [$preview['target']['profile']['kind'], $preview['target']['legal_profile']['revision_no']]);
        self::assertSame([1, 1, 2, 2], [$preview['counts']['carried'], $preview['counts']['carried_result_changed'], $preview['counts']['review'], $preview['counts']['proposals']]);
        $changed = $this->page($draft, $preview, 'carried_result_changed')[0];
        self::assertSame(['line:' . $nonbusiness, 'pending', 'subject'], [$changed['source_id'], $changed['before']['regime'], $changed['after']['regime']]);
        $review = array_column($this->page($draft, $preview, 'review'), 'review_fields', 'source_id');
        self::assertSame(['facts.claim_exemption', 'facts.election_evidence', 'facts.qualifying_purpose'], $review['line:' . $gift]);
        self::assertSame(['deductible_cents', 'legal_basis'], $review['line:' . $cost]);
        // i u voleb náhled ukáže výsledek pravidel cílového postavení pro původní rozhodnutí.
        $results = array_column($this->page($draft, $preview, 'review'), 'after', 'source_id');
        self::assertSame(['exempt', 'subject'], [$results['line:' . $gift]['regime'], $results['line:' . $cost]['regime']]);

        $restored = $this->restore($draft, $preview);
        self::assertSame(['broad_vpp', 1], [$restored['header']['profile']['kind'], $restored['header']['legal_profile']['revision_no']]);
        $decisions = array_column($this->repository()->page($this->supplier, $draft['id'], 'decision'), 'payload', 'source_id');
        self::assertEquals(['title' => 'gift', 'evidence' => 'Syntetická darovací smlouva'], $decisions['line:' . $gift], 'Bez volby, jen fakta.');
        self::assertEquals(['title' => 'cost', 'evidence' => 'Syntetický nákup'], $decisions['line:' . $cost]);
        self::assertEquals($this->business(), $decisions['line:' . $business]);
        $proposals = array_column($this->repository()->proposalPage($this->supplier, $draft['id']), null, 'record_key');
        self::assertEquals(['posture_review', $giftPayload], [$proposals['line:' . $gift]['reason'], $proposals['line:' . $gift]['payload']]);
        self::assertCount(1, $this->repository()->page($this->supplier, $draft['id'], 'activity'));

        // Uživatel návrhy výslovně použije, koncept jde do náhledu výpočtu.
        $resolved = $this->drafts()->resolveProposals($this->supplier, $this->period, $draft['id'], $restored['revision_no'],
            [['record_kind' => 'decision', 'record_key' => 'line:' . $gift], ['record_kind' => 'decision', 'record_key' => 'line:' . $cost]], [], $this->actor);
        $this->previewCalculation($resolved);
    }

    /**
     * Uložený koncept s prázdnými poli (starší uložení bez normalizace: prázdný konečný režim, neuvedená volba osvobození,
     * prázdná struktura přijetí) se při změně postavení třídí podle uvedených polí: řádek jen s fakty se přenese.
     */
    public function testPostureChangeCarriesDecisionWithBlankStoredChoices(): void
    {
        $business = $this->line('602', '100.00');
        $draft = $this->activity($this->decide($this->open(['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']), [$business => $this->business()]));
        $stored = $this->business() + ['final_regime' => '', 'facts' => ['claim_exemption' => null, 'receipt' => []]];
        $this->pdo->prepare('UPDATE nonprofit_tax_draft_decisions SET payload_json=?,record_hash=? WHERE supplier_id=? AND draft_id=? AND source_id=?')
            ->execute([NonprofitTaxRules::canonicalJson($stored), NonprofitTaxRules::hash(['domain' => 'J6DRAFT.decision', 'keys' => ['line:' . $business],
                'payload' => $stored]), $this->supplier, $draft['id'], 'line:' . $business]);
        $this->legal('broad_vpp', 'public_benefit_company', 0);

        $preview = $this->restorePreview($draft);
        self::assertTrue($preview['posture_changed']);
        self::assertSame([1, 0, 0], [$preview['counts']['carried'], $preview['counts']['review'], $preview['counts']['proposals']]);
    }

    /**
     * Zahozený návrh revize zahodí původní volby; fakta převzatá obnovou zůstanou v konceptu jako
     * předvyplněné rozhodnutí. Bez doplněných voleb náhled výpočtu řádek ohlásí jako neúplný (stejně jako nerozhodnutý
     * řádek, smazání zbytku by výpočet neodblokovalo); po doplnění projde. Úprava po obnově zůstane beze změny.
     */
    public function testDismissedPostureReviewKeepsFactsPrefilledUntilTheChoicesAreFilled(): void
    {
        $cost = $this->line('518', '40.00', 'debit');
        $edited = $this->line('518', '60.00', 'debit');
        $draft = $this->activity($this->decide($this->open(['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']),
            [$cost => $this->cost(4000), $edited => $this->cost(6000)]));
        $this->legal('broad_vpp', 'public_benefit_company', 0);
        $restored = $this->restore($draft, $this->restorePreview($draft));
        $restored = $this->decide($restored, [$edited => $this->cost(5000)]);
        $this->drafts()->resolveProposals($this->supplier, $this->period, $draft['id'], $restored['revision_no'], [],
            [['record_kind' => 'decision', 'record_key' => 'line:' . $cost], ['record_kind' => 'decision', 'record_key' => 'line:' . $edited]], $this->actor);
        $decisions = array_column($this->repository()->page($this->supplier, $draft['id'], 'decision'), 'payload', 'source_id');
        self::assertEquals(['title' => 'cost', 'evidence' => 'Syntetický nákup'], $decisions['line:' . $cost]);
        self::assertEquals($this->cost(5000), $decisions['line:' . $edited]);
        $current = $this->repository()->find($this->supplier, $draft['id']);
        $this->expectFailure('nonprofit_tax_facts_incomplete', 422, fn () => $this->previewCalculation($current));
        $this->previewCalculation($this->decide($current, [$cost => $this->cost(4000)]));
    }

    /**
     * Při změně postavení se zachová použitelné financování (#451 bod 2). Výnosový fond investičních dotací, jejichž
     * výsledek je při úzkém i širokém základu stejný (mimo předmět), se převezme celý. Nákladový fond a vazba stojí na
     * nákladu, jehož uznatelná část je volbou závislou na postavení: nabídnou se jako návrh přenosu a po jejich použití
     * se koncept spočítá. Fond s nerozhodnutým členem se při změně postavení nepřevezme (výchozí zařazení se může změnit).
     */
    public function testPostureChangeCarriesFundingWhoseMembersKeepTheirResult(): void
    {
        $grant = $this->line('662', '100.00');
        $second = $this->line('662', '50.00');
        $undecided = $this->line('662', '20.00');
        $other = $this->line('662', '30.00');
        $cost = $this->line('518', '40.00', 'debit');
        $investment = static fn (): array => ['title' => 'public_investment_grant', 'evidence' => 'Syntetické rozhodnutí o dotaci', 'facts' => ['public_budget' => true]];
        $draft = $this->activity($this->decide($this->open(['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']),
            [$grant => $investment(), $second => $investment(), $other => $investment(), $cost => $this->cost(4000)]));
        $draft = $this->drafts()->patchFundingPools($this->supplier, $this->period, $draft['id'], $draft['revision_no'], [
            ['pool_kind' => 'revenue', 'anchor' => 'line:' . $grant, 'payload' => ['evidence' => 'Syntetický fond dotací']],
            ['pool_kind' => 'revenue', 'anchor' => 'line:' . $other, 'payload' => ['evidence' => 'Syntetický fond s nerozhodnutým členem']],
            ['pool_kind' => 'expense', 'anchor' => 'line:' . $cost, 'payload' => ['evidence' => 'Syntetický fond nákladů']]], [], $this->actor);
        foreach ([['revenue', $grant, [$grant, $second]], ['revenue', $other, [$other, $undecided]], ['expense', $cost, [$cost]]] as [$kind, $anchor, $members]) {
            $draft = $this->drafts()->patchFundingMembers($this->supplier, $this->period, $draft['id'], $draft['revision_no'], $kind, 'line:' . $anchor,
                array_map(static fn (int $line): string => 'line:' . $line, $members), [], $this->actor);
        }
        $draft = $this->drafts()->patchFundingLinks($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
            [['source_id' => 'line:' . $grant, 'cost_id' => 'line:' . $cost, 'payload' => ['amount_cents' => 3000, 'evidence' => 'Syntetická vazba']]], [], $this->actor);
        $this->legal('broad_vpp', 'public_benefit_company', 0);

        $preview = $this->restorePreview($draft);
        self::assertTrue($preview['posture_changed']);
        self::assertSame([1, 2, 0, 1], [$preview['counts']['pool_carried'], $preview['counts']['pool_review'], $preview['counts']['link_carried'], $preview['counts']['link_review']]);
        $restored = $this->restore($draft, $preview);
        self::assertSame([['revenue', 'line:' . $grant]], array_map(static fn (array $pool): array => [$pool['pool_kind'], $pool['anchor']],
            $this->repository()->fundingPoolPage($this->supplier, $draft['id'])));
        $proposals = array_column($this->repository()->proposalPage($this->supplier, $draft['id']), 'reason', 'record_key');
        self::assertSame(['posture_review', 'posture_review', 'posture_review'],
            [$proposals['expense|line:' . $cost], $proposals['revenue|line:' . $other], $proposals['line:' . $grant . '|line:' . $cost]]);
        $resolved = $this->drafts()->resolveProposals($this->supplier, $this->period, $draft['id'], $restored['revision_no'],
            [['record_kind' => 'decision', 'record_key' => 'line:' . $cost], ['record_kind' => 'pool', 'record_key' => 'expense|line:' . $cost],
                ['record_kind' => 'link', 'record_key' => 'line:' . $grant . '|line:' . $cost]],
            [['record_kind' => 'pool', 'record_key' => 'revenue|line:' . $other]], $this->actor);
        $this->previewCalculation($this->decide($resolved, [$undecided => $investment()]));
    }

    public function testDecisionInvalidForTargetPostureIsNotCarried(): void
    {
        $service = $this->line('602', '100.00');
        $draft = $this->decide($this->open(['kind' => 'svj', 'evidence' => 'Syntetické prohlášení']),
            [$service => ['title' => 'svj_service_payment', 'evidence' => 'Syntetické vyúčtování', 'facts' => []]]);
        $this->legal('non_vpp', 'association', 0);
        $preview = $this->restorePreview($draft);
        self::assertSame([1, 0], [$preview['counts']['invalid'], $preview['counts']['carried']]);
        self::assertStringContainsString('SVJ', $this->page($draft, $preview, 'invalid')[0]['message']);
        $this->restore($draft, $preview);
        self::assertSame([], $this->repository()->page($this->supplier, $draft['id'], 'decision'));
        self::assertSame('invalid', $this->repository()->proposalPage($this->supplier, $draft['id'])[0]['reason']);
    }

    public function testChangedPlanBetweenPreviewAndRestoreIsRejectedWithoutWriting(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$line => $this->business()]);
        $this->line('602', '10.00');
        $preview = $this->restorePreview($draft);
        $this->line('602', '20.00');
        $this->expectFailure('nonprofit_tax_restore_plan_changed', 409, fn () => $this->restore($draft, $preview));
        $current = $this->repository()->find($this->supplier, $draft['id']);
        self::assertSame([$draft['revision_no'], $draft['source_input_hash']], [$current['revision_no'], $current['source_input_hash']]);
        self::assertSame([], $this->repository()->proposalPage($this->supplier, $draft['id']));
        $this->expectFailure('nonprofit_tax_draft_changed', 409, fn () => $this->drafts()->restorePreview($this->supplier, $this->period,
            $draft['id'], $draft['revision_no'] + 1, null, null, $this->actor));
    }

    public function testFundingPoolIsCarriedWholeOrProposed(): void
    {
        $anchor = $this->line('518', '100.00', 'debit');
        $member = $this->line('518', '20.00', 'credit');
        $other = $this->line('518', '30.00', 'debit');
        $income = $this->line('682', '500.00');
        $draft = $this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']);
        $draft = $this->decide($draft, [$anchor => $this->cost(0), $member => $this->cost(0), $other => $this->cost(0),
            $income => ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => false,
                'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetické přiřazení']]]);
        $draft = $this->drafts()->patchFundingPools($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
            [['pool_kind' => 'expense', 'anchor' => 'line:' . $anchor, 'payload' => ['evidence' => 'Syntetický fond']]], [], $this->actor);
        $draft = $this->drafts()->patchFundingMembers($this->supplier, $this->period, $draft['id'], $draft['revision_no'], 'expense', 'line:' . $anchor,
            ['line:' . $anchor, 'line:' . $member], [], $this->actor);
        $draft = $this->drafts()->patchFundingLinks($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
            [['source_id' => 'line:' . $income, 'cost_id' => 'line:' . $other, 'payload' => ['amount_cents' => 3000, 'evidence' => 'Syntetická vazba']]], [], $this->actor);
        $this->line('602', '1.00');

        $preview = $this->restorePreview($draft);
        self::assertSame([1, 0, 1, 0], [$preview['counts']['pool_carried'], $preview['counts']['pool_review'], $preview['counts']['link_carried'], $preview['counts']['link_review']]);

        $this->pdo->prepare("UPDATE journal_entry_lines SET account_id=? WHERE id=?")->execute([$this->accounts['602'], $member]);
        $preview = $this->restorePreview($draft);
        self::assertSame([0, 1, 1], [$preview['counts']['pool_carried'], $preview['counts']['pool_review'], $preview['counts']['changed']]);
        $this->restore($draft, $preview);
        self::assertSame([], $this->repository()->fundingPoolPage($this->supplier, $draft['id']));
        self::assertSame([], $this->repository()->fundingMemberPage($this->supplier, $draft['id']));
        $pool = array_column($this->repository()->proposalPage($this->supplier, $draft['id']), null, 'record_kind')['pool'];
        self::assertSame(['expense|line:' . $anchor, 'pool_member_changed', ['line:' . $anchor, 'line:' . $member]],
            [$pool['record_key'], $pool['reason'], $pool['payload']['members']]);
        self::assertCount(1, $this->repository()->fundingLinkPage($this->supplier, $draft['id']));
    }

    public function testVanishedActivityIsProposed(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->activity($this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$line => $this->business()]));
        $this->deleteEntryOf($line);
        $this->line('602', '5.00', 'credit', false);
        $preview = $this->restorePreview($draft);
        self::assertSame([0, 1], [$preview['counts']['activity_carried'], $preview['counts']['activity_vanished']]);
        $restored = $this->restore($draft, $preview);
        self::assertSame([], $this->repository()->page($this->supplier, $draft['id'], 'activity'));
        $this->drafts()->resolveProposals($this->supplier, $this->period, $draft['id'], $restored['revision_no'],
            [['record_kind' => 'activity', 'record_key' => (string) $this->kind]], [['record_kind' => 'decision', 'record_key' => 'line:' . $line]], $this->actor);
        self::assertCount(1, $this->repository()->page($this->supplier, $draft['id'], 'activity'));
    }

    /**
     * Regresní tok #451 od založení po DPPO: potvrzené J6, pak změna postavení v profilu. Kontrola před
     * uzávěrkou i připravenost DPPO rozpor ukážou (stejné pravidlo shody profilu). Oprava postavení v témže období
     * doložená profilem volbu VPP nedrží (zámek daru), takže náhled obnovy dar neblokuje; po obnově se dar posoudí
     * podle nového postavení, potvrdí a uzávěrka i krok shody profilu DPPO projdou.
     */
    public function testCorrectedPostureInSamePeriodDoesNotBlockLockedGiftElection(): void
    {
        $gift = $this->line('682', '300.00');
        $this->legal('narrow_vpp', 'association', 0);
        $draft = $this->drafts()->openCurrent($this->supplier, $this->period, null, null, $this->actor);
        $draft = $this->activity($this->decide($draft, [$gift => ['title' => 'gift', 'evidence' => 'Syntetická darovací smlouva',
            'facts' => ['claim_exemption' => true, 'qualifying_purpose' => true, 'election_evidence' => 'Syntetická volba']]]));
        $this->confirm($draft, 'gift');
        $this->legal('non_vpp', 'association', 1);
        $guard = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentGuard::class);
        self::assertSame(['assessment_legal_profile_conflict'], array_column($guard->closingCheck($this->supplier, $this->period)['findings'], 'code'));
        self::assertSame('failed', $this->dppoProfileMatch());
        $preview = $this->restorePreview($draft);
        self::assertSame(0, $preview['counts']['blocking']);
        $confirmed = $guard->closingCheck($this->supplier, $this->period)['assessment_id'];
        $restored = $this->restore($draft, $preview);
        // obnova potvrzenou revizi nemění; uzávěrka blokuje dál, dokud se koncept znovu nepotvrdí.
        $check = $guard->closingCheck($this->supplier, $this->period);
        self::assertSame([false, $confirmed, ['assessment_legal_profile_conflict']], [$check['complete'], $check['assessment_id'], array_column($check['findings'], 'code')]);
        $restored = $this->drafts()->resolveProposals($this->supplier, $this->period, $draft['id'], $restored['revision_no'],
            [['record_kind' => 'decision', 'record_key' => 'line:' . $gift]], [], $this->actor);
        // Volbu osvobození pravidla non_vpp nepřipouštějí; dar se posoudí znovu jako zdanitelný.
        $this->expectFailure('nonprofit_tax_facts_incomplete', 422, fn () => $this->confirm($restored, 'gift-after-restore'));
        $restored = $this->decide($restored, [$gift => ['title' => 'gift', 'evidence' => 'Syntetická darovací smlouva', 'facts' => ['claim_exemption' => false,
            'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetické přiřazení']]]);
        $this->confirm($restored, 'gift-corrected-posture');
        $check = $guard->closingCheck($this->supplier, $this->period);
        self::assertSame([true, []], [$check['complete'], array_column($check['findings'], 'code')]);
        self::assertSame('ok', $this->dppoProfileMatch());
    }

    /** Stav kroku shody profilu v připravenosti DPPO (stejné pravidlo jako uzávěrka a stránkované J6). */
    private function dppoProfileMatch(): string
    {
        $result = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoReadiness::class)->check($this->supplier,
            (new AccountingPeriodRepository($this->db))->findById($this->supplier, $this->period));
        return (string) array_column($result['steps'], null, 'step')['profile_match']['status'];
    }

    public function testDraftWithoutSourceSnapshotProposesEverything(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$line => $this->business()]);
        $draft = $this->drafts()->patchFundingPools($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
            [['pool_kind' => 'revenue', 'anchor' => 'line:' . $line, 'payload' => ['evidence' => 'Syntetický fond']]], [], $this->actor);
        $draft = $this->drafts()->patchFundingLinks($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
            [['source_id' => 'line:' . $line, 'cost_id' => 'line:' . $line, 'payload' => ['amount_cents' => 1, 'evidence' => 'Syntetická vazba']]], [], $this->actor);
        $this->pdo->prepare('UPDATE nonprofit_tax_drafts SET source_manifest_id=NULL WHERE id=?')->execute([$draft['id']]);
        $draft = $this->repository()->find($this->supplier, $draft['id']);
        $preview = $this->restorePreview($draft);
        self::assertSame([0, 1], [$preview['counts']['carried'], $preview['counts']['unverified']]);
        $this->restore($draft, $preview);
        $proposals = $this->repository()->proposalPage($this->supplier, $draft['id']);
        self::assertSame([['decision', 'line:' . $line, 'unverified'], ['link', 'line:' . $line . '|line:' . $line, 'unverified'], ['pool', 'revenue|line:' . $line, 'unverified']],
            array_map(static fn (array $p): array => [$p['record_kind'], $p['candidate_key'], $p['reason']], $proposals));
    }

    public function testRestoreGuardsSvjModuleLockedPeriodAndOwner(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$line => $this->business()]);
        $this->expectFailure('nonprofit_tax_draft_not_found', 404, fn () => $this->drafts()->restorePreview($this->supplier, $this->period,
            $draft['id'], $draft['revision_no'], null, null, $this->actor + 1000000));
        (new PropertyProfileRepository($this->db))->save($this->supplier, ['expected_revision' => 0, 'effective_from' => '2026-01-01T00:00:00Z',
            'effective_to' => null, 'enabled' => true, 'reason' => 'Synthetic SVJ module', 'title_ref' => 'Synthetic legal title',
            'idempotency_key' => 'svj-restore-' . $this->supplier], $this->actor);
        $this->expectFailure('nonprofit_tax_legal_profile_mismatch', 422, fn () => $this->restorePreview($draft));
        $preview = $this->drafts()->restorePreview($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
            ['kind' => 'svj', 'evidence' => 'Syntetické prohlášení'], null, $this->actor);
        self::assertSame('svj', $preview['target']['profile']['kind']);
        // Přímá obnova (zápisová cesta) s nekompatibilním postavením nic nezapíše.
        $this->expectFailure('nonprofit_tax_legal_profile_mismatch', 422, fn () => $this->drafts()->restore($this->supplier, $this->period, $draft['id'],
            $draft['revision_no'], $preview['plan_hash'], ['kind' => 'non_vpp', 'evidence' => 'Syntetické'], null, $this->actor));
        self::assertSame($draft['revision_no'], $this->repository()->find($this->supplier, $draft['id'])['revision_no']);
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE id=?")->execute([$this->period]);
        $this->expectFailure('nonprofit_tax_period_locked', 409, fn () => $this->drafts()->restore($this->supplier, $this->period, $draft['id'],
            $draft['revision_no'], $preview['plan_hash'], ['kind' => 'svj', 'evidence' => 'Syntetické prohlášení'], null, $this->actor));
    }

    /** Návrh nepřepíše záznam, který uživatel po obnově upravil. */
    public function testProposalDoesNotOverwriteARecordEditedAfterRestore(): void
    {
        $cost = $this->line('518', '40.00', 'debit');
        $draft = $this->activity($this->decide($this->open(['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']), [$cost => $this->cost(4000)]));
        $this->legal('broad_vpp', 'public_benefit_company', 0);
        $restored = $this->restore($draft, $this->restorePreview($draft));
        $edited = $this->decide($restored, [$cost => $this->cost(1000)]);
        $proposal = [['record_kind' => 'decision', 'record_key' => 'line:' . $cost]];
        $this->expectFailure('nonprofit_tax_draft_proposal_conflict', 409, fn () => $this->drafts()->resolveProposals($this->supplier, $this->period,
            $draft['id'], $edited['revision_no'], $proposal, [], $this->actor));
        self::assertEquals($this->cost(1000), $this->repository()->page($this->supplier, $draft['id'], 'decision')[0]['payload']);
        $this->drafts()->resolveProposals($this->supplier, $this->period, $draft['id'], $edited['revision_no'], [], $proposal, $this->actor);
        self::assertSame([], $this->repository()->proposalPage($this->supplier, $draft['id']));
    }

    /** Vazba se zdrojem ve výnosovém fondu k revizi jde k revizi; použitý fond i vazba se obnoví celé. */
    public function testLinkFollowsTheRevenuePoolOfItsSourceAndProposalsRestorePoolAndLink(): void
    {
        $gift = $this->line('682', '500.00');
        $refund = $this->line('682', '50.00', 'debit');
        $cost = $this->line('518', '30.00', 'debit');
        $giftPayload = ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => false,
            'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetické přiřazení']];
        $draft = $this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$gift => $giftPayload, $refund => $giftPayload, $cost => $this->cost(0)]);
        $draft = $this->drafts()->patchFundingPools($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
            [['pool_kind' => 'revenue', 'anchor' => 'line:' . $gift, 'payload' => ['evidence' => 'Syntetický fond daru']]], [], $this->actor);
        $draft = $this->drafts()->patchFundingMembers($this->supplier, $this->period, $draft['id'], $draft['revision_no'], 'revenue', 'line:' . $gift,
            ['line:' . $gift, 'line:' . $refund], [], $this->actor);
        $draft = $this->drafts()->patchFundingLinks($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
            [['source_id' => 'line:' . $gift, 'cost_id' => 'line:' . $cost, 'payload' => ['amount_cents' => 3000, 'evidence' => 'Syntetická vazba']]], [], $this->actor);
        $this->pdo->prepare("UPDATE journal_entry_lines SET amount='60.00' WHERE entry_id=(SELECT entry_id FROM (SELECT entry_id FROM journal_entry_lines WHERE id=?) x)")->execute([$refund]);

        $preview = $this->restorePreview($draft);
        self::assertSame([1, 1, 0], [$preview['counts']['pool_review'], $preview['counts']['link_review'], $preview['counts']['link_carried']]);
        $restored = $this->restore($draft, $preview);
        self::assertSame([], $this->repository()->fundingLinkPage($this->supplier, $draft['id']));
        // Návrh uložený dřív, než byla kotva členem fondu sama: použitím ji fond dostane.
        $this->pdo->prepare("UPDATE nonprofit_tax_draft_carry_proposals SET payload_json=JSON_SET(payload_json,'$.members',JSON_ARRAY(?)) WHERE supplier_id=? AND draft_id=? AND record_kind='pool'")
            ->execute(['line:' . $refund, $this->supplier, $draft['id']]);
        $restored = $this->drafts()->resolveProposals($this->supplier, $this->period, $draft['id'], $restored['revision_no'],
            [['record_kind' => 'decision', 'record_key' => 'line:' . $refund], ['record_kind' => 'pool', 'record_key' => 'revenue|line:' . $gift],
                ['record_kind' => 'link', 'record_key' => 'line:' . $gift . '|line:' . $cost]], [], $this->actor);
        self::assertSame([], $this->repository()->proposalPage($this->supplier, $draft['id']));
        self::assertSame(['line:' . $gift], array_column($this->repository()->fundingPoolPage($this->supplier, $draft['id']), 'anchor'));
        self::assertEqualsCanonicalizing(['line:' . $gift, 'line:' . $refund], array_column($this->repository()->fundingMemberPage($this->supplier, $draft['id']), 'member_id'));
        self::assertSame([['line:' . $gift, 'line:' . $cost]], array_map(static fn (array $l): array => [$l['source_id'], $l['cost_id']],
            $this->repository()->fundingLinkPage($this->supplier, $draft['id'])));
    }

    /**
     * Rozhodnutí uživatele 2. 12.: ruční koncept bez doloženého druhu organizace je s potvrzeným profilem
     * v rozporu, obnova mu ale jen doplní identitu. Ruční závěry, fondy ani vazby nejdou do návrhů.
     */
    public function testRestoringManualDraftWithoutIdentityOnlyAddsTheIdentity(): void
    {
        [$period, $draft, $method, $decision] = $this->manualDraftWithFunding();
        $this->legal('non_vpp', 'association', 0, $period);

        $preview = $this->drafts()->restorePreview($this->supplier, $period, $draft['id'], $draft['revision_no'], null, $method, $this->actor);
        self::assertFalse($preview['posture_changed']);
        self::assertSame([2, 0, 0, 1, 1], [$preview['counts']['carried'], $preview['counts']['review'], $preview['counts']['proposals'],
            $preview['counts']['pool_carried'], $preview['counts']['link_carried']]);
        $restored = $this->drafts()->restore($this->supplier, $period, $draft['id'], $draft['revision_no'], $preview['plan_hash'], null, $method, $this->actor);
        self::assertSame('non_vpp', $restored['header']['profile']['entity_kind']);
        // Porovnání bez ohledu na pořadí klíčů (payload je uložený kanonicky).
        self::assertTrue(in_array($decision, array_map(static fn (array $row): array => $row['payload'] + ['facts' => []],
            $this->repository()->page($this->supplier, $draft['id'], 'decision')), false));
        self::assertCount(1, $this->repository()->fundingPoolPage($this->supplier, $draft['id']));
        self::assertCount(1, $this->repository()->fundingLinkPage($this->supplier, $draft['id']));
        // Bez metody v těle se koncept obnovuje na pravidla, která období mimo ověřenou metodiku nepřipouští.
        $this->expectFailure('nonprofit_tax_facts_incomplete', 422, fn () => $this->drafts()->restorePreview($this->supplier, $period, $draft['id'],
            $restored['revision_no'], null, null, $this->actor));
    }

    /** Review 3/2: pod modulem SVJ bez profilu si ruční koncept bez identity doplní SVJ (z těla i bez něj) a nic neztratí. */
    public function testManualDraftWithoutIdentityUnderSvjModuleIsRestoredWithSvjIdentity(): void
    {
        [$period, $draft, $method] = $this->manualDraftWithFunding();
        (new PropertyProfileRepository($this->db))->save($this->supplier, ['expected_revision' => 0, 'effective_from' => '2023-01-01T00:00:00Z',
            'effective_to' => null, 'enabled' => true, 'reason' => 'Synthetic SVJ module', 'title_ref' => 'Synthetic legal title',
            'idempotency_key' => 'svj-manual-' . $this->supplier], $this->actor);
        foreach ([['kind' => 'documented', 'evidence' => 'Syntetické', 'entity_kind' => 'svj'], null] as $body) {
            $preview = $this->drafts()->restorePreview($this->supplier, $period, $draft['id'], $draft['revision_no'], $body, $method, $this->actor);
            self::assertSame(['svj', false, 0, 2, 1, 1], [$preview['target']['profile']['entity_kind'], $preview['posture_changed'], $preview['counts']['proposals'],
                $preview['counts']['carried'], $preview['counts']['pool_carried'], $preview['counts']['link_carried']]);
        }
        $restored = $this->drafts()->restore($this->supplier, $period, $draft['id'], $draft['revision_no'], $preview['plan_hash'], null, $method, $this->actor);
        self::assertSame('svj', $this->repository()->find($this->supplier, $draft['id'])['header']['profile']['entity_kind']);
        $match = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6LegalProfileMatch::class);
        self::assertSame('none', \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6LegalProfileMatch::state($restored['header'], $match->context($this->supplier, $period))['state']);
        self::assertSame([2, 1, 1], [count($this->repository()->page($this->supplier, $draft['id'], 'decision')),
            count($this->repository()->fundingPoolPage($this->supplier, $draft['id'])), count($this->repository()->fundingLinkPage($this->supplier, $draft['id']))]);
        // Koncept na pravidla se identitou nedoplňuje: s metodou v těle a bez profilu je to nesoulad s modulem.
        $rules = $this->open(['kind' => 'svj', 'evidence' => 'Syntetické prohlášení']);
        $this->pdo->prepare("UPDATE nonprofit_tax_drafts SET header_json=JSON_SET(header_json,'$.profile.kind','non_vpp') WHERE id=?")->execute([$rules['id']]);
        $rules = $this->repository()->find($this->supplier, $rules['id']);
        try {
            $this->drafts()->restorePreview($this->supplier, $this->period, $rules['id'], $rules['revision_no'], null,
                ['mode' => 'documented_manual', 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31', 'legal_basis' => 'x', 'evidence' => 'y'], $this->actor);
            self::fail('Expected nonprofit_tax_legal_profile_mismatch.');
        } catch (NonprofitTaxAssessmentException $error) {
            self::assertSame(['nonprofit_tax_legal_profile_mismatch', 422], [$error->errorCode, $error->httpStatus]);
            self::assertStringContainsString('doložený druh organizace „svj“ (zadáno „nezadáno“)', $error->getMessage());
        }
        $this->expectFailure('nonprofit_tax_legal_profile_mismatch', 422, fn () => $this->drafts()->restorePreview($this->supplier, $period, $draft['id'],
            $restored['revision_no'], ['kind' => 'documented', 'evidence' => 'Syntetické', 'entity_kind' => 'non_vpp'], $method, $this->actor));
    }

    /** Ruční koncept 2023 bez doložené identity s rozhodnutím o příjmu a nákladu, fondem a vazbou. */
    private function manualDraftWithFunding(): array
    {
        $period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2023, '2023-01-01', '2023-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2023-01-01','cz_504')")->execute([$this->supplier]);
        $income = $this->line('602', '100.00', 'credit', true, $period, '2023-05-01');
        $cost = $this->line('518', '30.00', 'debit', true, $period, '2023-05-02');
        $method = ['mode' => 'documented_manual', 'valid_from' => '2023-01-01', 'valid_to' => '2023-12-31', 'legal_basis' => 'Syntetický rozbor', 'evidence' => 'Syntetická metoda'];
        $draft = $this->drafts()->openCurrent($this->supplier, $period, ['kind' => 'documented', 'evidence' => 'Syntetické'], $method, $this->actor);
        $decision = ['title' => 'business', 'evidence' => 'Syntetická faktura', 'legal_basis' => 'zdp_18', 'final_regime' => 'subject', 'final_method' => 'return', 'facts' => []];
        $draft = $this->drafts()->patchDecisions($this->supplier, $period, $draft['id'], $draft['revision_no'], [['source_id' => 'line:' . $income, 'payload' => $decision],
            ['source_id' => 'line:' . $cost, 'payload' => ['title' => 'cost', 'evidence' => 'Syntetický nákup', 'legal_basis' => 'zdp_24', 'deductible_cents' => 3000, 'final_regime' => 'subject']]], [], $this->actor);
        $draft = $this->drafts()->patchFundingPools($this->supplier, $period, $draft['id'], $draft['revision_no'],
            [['pool_kind' => 'expense', 'anchor' => 'line:' . $cost, 'payload' => ['evidence' => 'Syntetický fond']]], [], $this->actor);
        $draft = $this->drafts()->patchFundingMembers($this->supplier, $period, $draft['id'], $draft['revision_no'], 'expense', 'line:' . $cost, ['line:' . $cost], [], $this->actor);
        $draft = $this->drafts()->patchFundingLinks($this->supplier, $period, $draft['id'], $draft['revision_no'],
            [['source_id' => 'line:' . $income, 'cost_id' => 'line:' . $cost, 'payload' => ['amount_cents' => 3000, 'evidence' => 'Syntetická vazba']]], [], $this->actor);
        return [$period, $draft, $method, $decision];
    }

    /** Nový profil mezi náhledem a obnovou změní plán, obnova nic nezapíše. */
    public function testProfileChangedAfterPreviewChangesThePlan(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$line => $this->business()]);
        $this->line('602', '3.00');
        $preview = $this->restorePreview($draft);
        $this->legal('non_vpp', 'association', 0);
        $this->expectFailure('nonprofit_tax_restore_plan_changed', 409, fn () => $this->restore($draft, $preview));
        self::assertSame($draft['revision_no'], $this->repository()->find($this->supplier, $draft['id'])['revision_no']);
    }

    /** Review 2/5: člen fondu bez rozhodnutí, který se věcně nezměnil, fond neodebere. */
    public function testUnchangedPoolMemberWithoutDecisionKeepsThePool(): void
    {
        $anchor = $this->line('518', '100.00', 'debit');
        $member = $this->line('518', '20.00', 'credit');
        $draft = $this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$anchor => $this->cost(0)]);
        $draft = $this->drafts()->patchFundingPools($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
            [['pool_kind' => 'expense', 'anchor' => 'line:' . $anchor, 'payload' => ['evidence' => 'Syntetický fond']]], [], $this->actor);
        $draft = $this->drafts()->patchFundingMembers($this->supplier, $this->period, $draft['id'], $draft['revision_no'], 'expense', 'line:' . $anchor,
            ['line:' . $anchor, 'line:' . $member], [], $this->actor);
        $this->line('602', '1.00');
        $preview = $this->restorePreview($draft);
        self::assertSame([1, 0], [$preview['counts']['pool_carried'], $preview['counts']['pool_review']]);
    }

    /** Změněné podklady mají stejný důvod v příznaku, v náhledu i v potvrzení. */
    public function testStaleSourcesHaveTheSameReasonInFlagPreviewAndConfirmation(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->activity($this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$line => $this->business()]));
        $this->line('602', '5.00');
        $flag = J6DraftAvailability::evaluate($this->gate()->state($this->supplier, $this->period, $draft, true, false, true))['preview'];
        self::assertSame([false, 'nonprofit_tax_draft_source_stale'], [$flag['allowed'], $flag['code']]);
        $this->expectFailure('nonprofit_tax_draft_source_stale', 409, fn () => $this->previewCalculation($draft));
        $this->expectFailure('nonprofit_tax_draft_source_stale', 409, fn () => $this->confirm($draft, 'stale'));
    }

    /** Zastaralá revize dostane výzvu k obnovení stránky dřív než věcný důvod nového konceptu. */
    public function testOutdatedRevisionIsReportedBeforeTheReasonOfTheNewDraft(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$line => $this->business()]);
        $this->deleteEntryOf($line);
        $this->restore($draft, $this->restorePreview($draft));
        $this->expectFailure('nonprofit_tax_draft_changed', 409, fn () => $this->previewCalculation($draft));
        $this->expectFailure('nonprofit_tax_draft_changed', 409, fn () => $this->confirm($draft, 'outdated'));
        $this->expectFailure('nonprofit_tax_draft_changed', 409, fn () => $this->restorePreview($draft));
        // připnutí a reset se zastaralou revizí také nejdřív vyzvou k novému načtení
        // (nový koncept má nevyřízené návrhy, které by připnutí jinak odmítly věcným důvodem).
        $this->expectFailure('nonprofit_tax_draft_changed', 409,
            fn () => $this->drafts()->pinLegalProfile($this->supplier, $this->period, $draft['id'], $draft['revision_no'], $this->actor));
        $this->expectFailure('nonprofit_tax_draft_changed', 409, fn () => $this->drafts()->resetCurrent($this->supplier, $this->period,
            $draft['id'], $draft['revision_no'], ['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy'], null, $this->actor));
    }

    /** Příznak každé akce odpovídá tomu, co brána akce pod zámkem skutečně pustí, i s důvodem. */
    public function testEveryActionFlagMatchesTheServerDecision(): void
    {
        $this->assertParity(null, 'bez konceptu');
        $line = $this->line('602', '100.00');
        $draft = $this->activity($this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$line => $this->business()]));
        $this->assertParity($draft, 'koncept');
        $this->legal('narrow_vpp', 'association', 0);
        $this->assertParity($draft, 'konflikt postavení');
        $this->legal('non_vpp', 'association', 1);
        $this->deleteEntryOf($line);
        $restored = $this->restore($draft, $this->restorePreview($draft));
        $this->assertParity($restored, 'nevyřízené návrhy');
        $this->line('602', '7.00', 'credit', false);
        $restored = $this->drafts()->resolveProposals($this->supplier, $this->period, $draft['id'], $restored['revision_no'], [],
            [['record_kind' => 'decision', 'record_key' => 'line:' . $line], ['record_kind' => 'activity', 'record_key' => (string) $this->kind]], $this->actor);
        $restored = $this->restore($restored, $this->restorePreview($restored));
        $this->assertParity($restored, 'podklady se zjištěním');
        $this->pdo->prepare('UPDATE nonprofit_tax_drafts SET source_manifest_id=NULL WHERE id=?')->execute([$draft['id']]);
        $this->assertParity($restored, 'bez snímku');
        (new PropertyProfileRepository($this->db))->save($this->supplier, ['expected_revision' => 0, 'effective_from' => '2026-01-01T00:00:00Z',
            'effective_to' => null, 'enabled' => true, 'reason' => 'Synthetic SVJ module', 'title_ref' => 'Synthetic legal title',
            'idempotency_key' => 'svj-parity-' . $this->supplier], $this->actor);
        $this->assertParity($restored, 'profil nejde doložit');
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE id=?")->execute([$this->period]);
        $this->assertParity($restored, 'uzavřené období');
    }

    private function assertParity(?array $draft, string $label): void
    {
        $current = $draft === null ? null : $this->repository()->find($this->supplier, $draft['id']);
        $flags = J6DraftAvailability::evaluate($this->gate()->state($this->supplier, $this->period, $current, true, false));
        self::assertSame(J6DraftAvailability::ACTIONS, array_keys($flags));
        foreach ($flags as $action => $flag) {
            $code = null;
            try {
                $this->gate()->enter($action, $this->supplier, $this->period, $current['id'] ?? null, $this->actor);
            } catch (NonprofitTaxAssessmentException $error) {
                $code = $error->errorCode;
            }
            self::assertSame([$flag['allowed'], $flag['code']], [$code === null, $code], $label . ' / ' . $action);
        }
    }

    /** „Začít znovu“ zahodí i nevyřízené návrhy; nová obnova je s nimi odmítnutá. */
    public function testStartingOverDiscardsProposalsAndPendingProposalsBlockAnotherRestore(): void
    {
        $line = $this->line('602', '100.00');
        $draft = $this->decide($this->open(['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy']), [$line => $this->business()]);
        $this->deleteEntryOf($line);
        $restored = $this->restore($draft, $this->restorePreview($draft));
        self::assertCount(1, $this->repository()->proposalPage($this->supplier, $draft['id']));
        $this->expectFailure('nonprofit_tax_draft_proposals_pending', 409, fn () => $this->restorePreview($restored));
        $this->drafts()->resetCurrent($this->supplier, $this->period, $draft['id'], $restored['revision_no'], ['kind' => 'non_vpp', 'evidence' => 'Syntetické stanovy'], null, $this->actor);
        self::assertSame([], $this->repository()->proposalPage($this->supplier, $draft['id']));
    }

    /** Nové pole řádku snímku se musí výslovně zařadit do věcného otisku, nebo mezi identitu řádku. */
    public function testFactProjectionCoversEveryFieldOfTheSnapshotRow(): void
    {
        $this->line('602', '100.00');
        $rows = [];
        $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentProviderFactory::class)
            ->fingerprint($this->supplier, $this->period, false, function (array $page) use (&$rows): void { array_push($rows, ...$page); });
        self::assertCount(1, $rows);
        $covered = [...\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFactProjection::FACT_FIELDS,
            ...\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFactProjection::IDENTITY_FIELDS, 'axes', 'provenance'];
        self::assertSame([], array_values(array_diff(array_keys($rows[0]), $covered)));
    }

    private function line(string $account, string $amount, string $side = 'credit', bool $dimensions = true, ?int $period = null, string $date = '2026-05-01'): int
    {
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) VALUES(?,?,?,'manual','Syntetický zápis',NOW())")
            ->execute([$this->supplier, $period ?? $this->period, $date]);
        $entry = (int) $this->pdo->lastInsertId();
        $insert = $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,?,?,?,?)');
        $insert->execute([$this->supplier, $entry, 1, $this->accounts[$account], $side, $amount]);
        $line = (int) $this->pdo->lastInsertId();
        $insert->execute([$this->supplier, $entry, 2, $this->accounts['221'], $side === 'debit' ? 'credit' : 'debit', $amount]);
        if ($dimensions) {
            $values = ['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $this->kind,
                'tax_regime' => $this->catalog['tax_regime']['values']['subject']];
            foreach ($values as $axis => $value) {
                $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")
                    ->execute([$this->supplier, $line, $this->catalog[$axis]['id'], $value]);
            }
        }
        return $line;
    }

    private function deleteEntryOf(int $line): void
    {
        $stmt = $this->pdo->prepare('SELECT entry_id FROM journal_entry_lines WHERE id=?');
        $stmt->execute([$line]);
        $entry = (int) $stmt->fetchColumn();
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE line_id IN (SELECT id FROM journal_entry_lines WHERE entry_id=?)')->execute([$entry]);
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE entry_id=?')->execute([$entry]);
        $this->pdo->prepare('DELETE FROM journal_entries WHERE id=?')->execute([$entry]);
    }

    private function business(): array
    {
        return ['title' => 'business', 'evidence' => 'Syntetická faktura'];
    }

    private function cost(int $deductible): array
    {
        return ['title' => 'cost', 'evidence' => 'Syntetický nákup', 'deductible_cents' => $deductible, 'legal_basis' => 'zdp_24'];
    }

    private function open(array $profile): array
    {
        return $this->drafts()->openCurrent($this->supplier, $this->period, $profile, null, $this->actor);
    }

    private function decide(array $draft, array $decisions): array
    {
        $upserts = [];
        foreach ($decisions as $line => $payload) $upserts[] = ['source_id' => 'line:' . $line, 'payload' => $payload];
        return $this->drafts()->patchDecisions($this->supplier, $this->period, $draft['id'], $draft['revision_no'], $upserts, [], $this->actor);
    }

    private function activity(array $draft): array
    {
        return $this->drafts()->patchActivities($this->supplier, $this->period, $draft['id'], $draft['revision_no'],
            [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetický popis činnosti']]], [], $this->actor);
    }

    private function legal(string $kind, string $entity, int $expected, ?int $period = null): array
    {
        return (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $period ?? $this->period,
            ['expected_revision' => $expected, 'idempotency_key' => 'restore-legal-' . $expected . '-' . ($period ?? $this->period) . '-' . $this->supplier,
                'reason' => 'Synthetic review', 'profile' => ['kind' => $kind, 'entity_type' => $entity,
                    'main_activity_nonbusiness' => true, 'legal_basis' => 'zdp_17a', 'evidence' => 'Synthetic statutes']], $this->actor);
    }

    private function restorePreview(array $draft): array
    {
        return $this->drafts()->restorePreview($this->supplier, $this->period, $draft['id'], $draft['revision_no'], null, null, $this->actor);
    }

    private function restore(array $draft, array $preview): array
    {
        return $this->drafts()->restore($this->supplier, $this->period, $draft['id'], $draft['revision_no'], $preview['plan_hash'], null, null, $this->actor);
    }

    private function page(array $draft, array $preview, string $kind): array
    {
        return $this->drafts()->restorePreviewPage($this->supplier, $this->period, $draft['id'], $this->actor, $preview['preview_token'], $kind, 0)['rows'];
    }

    private function previewCalculation(array $draft): void
    {
        $receipt = $this->container->get(J6AssessmentPreviewService::class)->prepare($this->context($draft));
        $this->previewTokens[] = $receipt->previewToken;
    }

    private function confirm(array $draft, string $key): void
    {
        $head = $this->container->get(J6AssessmentReadService::class)->historyHeader($this->supplier, $draft['period_id']);
        $this->container->get(J6AssessmentConfirmationService::class)->confirm($this->context($draft), 'synthetic-restore-' . $key . '-' . $this->supplier,
            'Syntetické potvrzení', ($head['status'] ?? null) === 'confirmed' ? $head['assessment_id'] : null);
    }

    private function context(array $draft): J6DraftContext
    {
        return new J6DraftContext($this->supplier, $draft['period_id'], $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
    }

    private function drafts(): J6AssessmentDraftService
    {
        return $this->container->get(J6AssessmentDraftService::class);
    }

    private function repository(): NonprofitTaxDraftRepository
    {
        return new NonprofitTaxDraftRepository($this->db);
    }

    private function gate(): J6DraftGate
    {
        return $this->container->get(J6DraftGate::class);
    }

    private function expectFailure(string $code, int $status, callable $work): void
    {
        try {
            $work();
            self::fail('Expected ' . $code . '.');
        } catch (NonprofitTaxAssessmentException $error) {
            self::assertSame([$code, $status], [$error->errorCode, $error->httpStatus], $error->getMessage());
        }
    }
}
