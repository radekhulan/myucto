<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentConfirmationService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentWithdrawalService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentFundingEvidenceProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentProviderFactory;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReadContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReadMode;
use MyInvoice\Service\Tax\Nonprofit\J6FundingProjection;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Čerpání dotace přijaté v dřívějším roce: zdroj z potvrzeného posouzení jde čerpat, dokud se jeho podklady nezmění
 * (otisk obsahu, stejný jako u kontroly aktuálnosti revize), a dřívější čerpání se započte.
 */
final class J6PriorYearFundingTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const EVIDENCE = 'Syntetický doklad';
    private const REVIEW = 'nonprofit_tax_review_required';
    private const STALE_SOURCE = 'Historický zdroj financování nemá aktuálně ověřený účetní podklad.';
    private const STALE_DRAWDOWN = 'Předchozí čerpání nebo odvolané posouzení nemá průkaznou návaznost na současný zdroj financování.';
    private const LATER_USAGE = 'Na zdroj navazuje potvrzené čerpání v pozdějším období. Nejprve je nutné doloženě přehodnotit navazující posouzení.';

    private ContainerInterface $container;
    private PDO $pdo;
    private int $supplier;
    private int $actor;
    /** @var array<int,int> rok => období */
    private array $periods = [];
    private int $kind;
    private array $dimensions;
    private int $confirmations = 0;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $db = $this->container->get(Connection::class);
        $this->pdo = $db->pdo();
        self::assertSame((string) getenv('MYINVOICE_DB_NAME'), (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$this->supplier]);
        foreach ([2024, 2025, 2026] as $year) {
            $this->periods[$year] = $this->container->get(AccountingPeriodRepository::class)
                ->create($this->supplier, $year, $year . '-01-01', $year . '-12-31');
        }
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework)
            VALUES(?,'2024-01-01','cz_504')")->execute([$this->supplier]);
        $axes = $this->container->get(SystemDimensionCatalog::class)->ensureForFramework($this->supplier, '2024-01-01');
        $this->pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,'SPORT','Syntetická činnost')")
            ->execute([$axes['activity_kind']['id'], $this->supplier]);
        $this->kind = (int) $this->pdo->lastInsertId();
        $this->dimensions = [$axes['activity']['id'] => $axes['activity']['values']['main'], $axes['activity_kind']['id'] => $this->kind,
            $axes['tax_regime']['id'] => $axes['tax_regime']['values']['subject']];
        foreach (['221' => 'asset', '321' => 'liability', '341' => 'liability', '518' => 'expense', '591' => 'expense',
            '691' => 'revenue', '963' => 'equity'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, $code, 'Syntetický účet ' . $code, $type]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testGrantOfPriorYearIsDrawnOnlyUpToItsRemainder(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);

        $cost2025 = $this->cost('2025-06-01', '100.00');
        $second = $this->confirm(2025, [$cost2025], [[$grant, $cost2025, 7000]]);
        $row = $this->rows($second)[$cost2025[0]];
        self::assertSame([7000, 3000], [$row['funded_excluded_cents'] ?? null, $row['deductible_cents']]);
        self::assertSame([[10000, 0, 7000, 3000]], $this->usage($second));

        $cost2026 = $this->cost('2026-06-01', '100.00');
        $this->refused('nonprofit_tax_facts_incomplete', 'Čerpání překračuje čistý zdroj',
            fn () => $this->confirm(2026, [$cost2026], [[$grant, $cost2026, 3001]]));
        $third = $this->confirm(2026, [$cost2026], [[$grant, $cost2026, 3000]]);
        self::assertSame(7000, $this->rows($third)[$cost2026[0]]['deductible_cents']);
        self::assertSame([[10000, 7000, 3000, 0]], $this->usage($third));
    }

    /** @return array<string,array{string}> */
    public static function sourceChanges(): array
    {
        return ['nový náklad' => ['cost'], 'jiná částka dotace' => ['amount']];
    }

    #[DataProvider('sourceChanges')]
    public function testGrantCannotBeDrawnAfterItsYearChanged(string $change): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $cost = $this->cost('2025-06-01', '100.00');
        $added = null;
        if ($change === 'cost') $added = $this->cost('2024-07-01', '1.00');
        else $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount-10 WHERE supplier_id=? AND entry_id=(SELECT entry_id FROM (
            SELECT entry_id FROM journal_entry_lines WHERE id=?) line)')->execute([$this->supplier, (int) substr($grant[0], 5)]);
        $this->refused(self::REVIEW, self::STALE_SOURCE, fn () => $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]));

        // Nové potvrzení roku přijetí čerpání znovu umožní.
        $this->confirm(2024, array_values(array_filter([$grant, $added])));
        self::assertSame([[$change === 'cost' ? 10000 : 9000, 0, 7000, $change === 'cost' ? 3000 : 2000]],
            $this->usage($this->confirm(2025, [$cost], [[$grant, $cost, 7000]])));
    }

    /** Zápisy mimo posouzení posunou stránky i kurzory čtení, obsah podkladů ne. */
    public function testEntriesOutsideAssessmentOfLongYearDoNotBlockDrawing(): void
    {
        for ($i = 0; $i < 260; ++$i) $this->post('2024-05-01', [['321', 'debit', '1.00'], ['221', 'credit', '1.00']]);
        $grant = $this->grant('2024-06-01', '100.00');
        $first = $this->confirm(2024, [$grant]);
        $scanned = $this->pdo->prepare('SELECT COUNT(*) FROM journal_entry_lines l JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            WHERE l.supplier_id=? AND e.period_id=?');
        $scanned->execute([$this->supplier, $this->periods[2024]]);
        self::assertGreaterThan(500, (int) $scanned->fetchColumn(), 'Rok přes jednu stránku deníku.');

        $before = $this->fingerprint(2024);
        $this->post('2024-01-15', [['321', 'debit', '50.00'], ['221', 'credit', '50.00']]);
        $this->post('2024-12-31', [['591', 'debit', '21.00'], ['341', 'credit', '21.00']]);
        $this->post('2024-12-31', [['691', 'debit', '100.00'], ['963', 'credit', '100.00']], 'closing');
        $after = $this->fingerprint(2024);
        self::assertSame($before->inputHash, $after->inputHash);
        self::assertNotSame($before->rootHash, $after->rootHash, 'Zápisy musí posunout stránky, jinak test nic neověřuje.');
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2024]]);

        $cost = $this->cost('2025-06-01', '100.00');
        $second = $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]);
        self::assertSame([[10000, 0, 7000, 3000]], $this->usage($second));
        self::assertSame([[$first, true]], $this->referenceState(2025));
    }

    public function testChangedDrawingYearBlocksFurtherDrawingUntilReassessed(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $cost2025 = $this->cost('2025-06-01', '100.00');
        $this->confirm(2025, [$cost2025], [[$grant, $cost2025, 7000]]);
        $added = $this->cost('2025-07-01', '1.00');
        $cost2026 = $this->cost('2026-06-01', '100.00');
        $this->refused(self::REVIEW, self::STALE_DRAWDOWN, fn () => $this->confirm(2026, [$cost2026], [[$grant, $cost2026, 3000]]));
        $this->confirm(2025, [$cost2025, $added], [[$grant, $cost2025, 8000]]);
        $this->refused('nonprofit_tax_facts_incomplete', 'Čerpání překračuje čistý zdroj',
            fn () => $this->confirm(2026, [$cost2026], [[$grant, $cost2026, 2001]]));
        self::assertSame([[10000, 8000, 2000, 0]], $this->usage($this->confirm(2026, [$cost2026], [[$grant, $cost2026, 2000]])));
    }

    public function testDrawnGrantLocksItsYearAndEarlierDrawing(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $first = $this->confirm(2024, [$grant]);
        $cost2025 = $this->cost('2025-06-01', '100.00');
        $cost2026 = $this->cost('2026-06-01', '100.00');
        $later = $this->confirm(2026, [$cost2026], [[$grant, $cost2026, 7000]]);
        // Rok 2025 potvrzený až po čerpání v roce 2026 o něm neví: dotace 100 by se vyčerpala dvakrát.
        $this->refused(self::REVIEW, self::LATER_USAGE, fn () => $this->confirm(2025, [$cost2025], [[$grant, $cost2025, 7000]]));
        $this->refused(self::REVIEW, self::LATER_USAGE, fn () => $this->confirm(2024, [$grant]));
        $this->refused(self::REVIEW, self::LATER_USAGE, fn () => $this->withdraw(2024, $first));

        $this->withdraw(2026, $later);
        self::assertSame([[10000, 0, 7000, 3000]], $this->usage($this->confirm(2025, [$cost2025], [[$grant, $cost2025, 7000]])));
        self::assertSame([[10000, 7000, 3000, 0]], $this->usage($this->confirm(2026, [$cost2026], [[$grant, $cost2026, 3000]])),
            'Odvolané čerpání roku 2026 se nezapočítá.');
    }

    /** @return array{0:string,1:array} řádek a jeho rozhodnutí */
    private function grant(string $date, string $amount): array
    {
        $id = $this->post($date, [['221', 'debit', $amount], ['691', 'credit', $amount]]);
        return [$id, ['title' => 'public_operating_grant', 'evidence' => self::EVIDENCE, 'facts' => ['public_budget' => true]]];
    }

    /** @return array{0:string,1:array} řádek a jeho rozhodnutí */
    private function cost(string $date, string $amount): array
    {
        $id = $this->post($date, [['221', 'credit', $amount], ['518', 'debit', $amount]]);
        return [$id, ['title' => 'cost', 'evidence' => self::EVIDENCE, 'legal_basis' => 'zdp_24_1',
            'deductible_cents' => (int) str_replace('.', '', $amount)]];
    }

    /** @param list<array{0:string,1:string,2:string}> $lines @return string zdroj posledního řádku */
    private function post(string $date, array $lines, string $sourceType = 'manual'): string
    {
        $prepared = [];
        foreach ($lines as [$account, $side, $amount]) {
            $line = ['account_code' => $account, 'side' => $side, 'amount' => $amount];
            if ($account[0] === '5' || $account[0] === '6') {
                $line += ['dimensions' => $this->dimensions,
                    'dimension_origins' => array_fill_keys(array_keys($this->dimensions), ['origin' => 'explicit', 'ref' => null])];
            }
            $prepared[] = $line;
        }
        $entry = $this->container->get(PostingService::class)->postDocument($this->supplier, 'manual', null, $prepared,
            ['entry_date' => $date, 'description' => 'Syntetický zápis', 'posted' => true, 'posted_by' => $this->actor]);
        if ($sourceType !== 'manual') {
            $this->pdo->prepare('UPDATE journal_entries SET source_type=? WHERE supplier_id=? AND id=?')->execute([$sourceType, $this->supplier, $entry]);
        }
        $stmt = $this->pdo->prepare('SELECT MAX(id) FROM journal_entry_lines WHERE supplier_id=? AND entry_id=?');
        $stmt->execute([$this->supplier, $entry]);
        return 'line:' . $stmt->fetchColumn();
    }

    /**
     * Náhled a potvrzení posouzení roku; náhled musí skončit stejně jako potvrzení.
     *
     * @param list<array{0:string,1:array}> $rows řádky roku s rozhodnutím
     * @param list<array{0:array,1:array,2:int}> $links zdroj, náklad a čerpaná částka
     */
    private function confirm(int $year, array $rows, array $links = []): int
    {
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $period = $this->periods[$year];
        $header = ['kind' => 'narrow_vpp', 'evidence' => self::EVIDENCE];
        $draft = $drafts->openCurrent($this->supplier, $period, $header, null, $this->actor);
        $draft = $drafts->resetCurrent($this->supplier, $period, $draft['id'], $draft['revision_no'], $header, null, $this->actor);
        $draft = $drafts->patchDecisions($this->supplier, $period, $draft['id'], $draft['revision_no'],
            array_map(static fn (array $row): array => ['source_id' => $row[0], 'payload' => $row[1]], $rows), [], $this->actor);
        $draft = $drafts->patchActivities($this->supplier, $period, $draft['id'], $draft['revision_no'],
            [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
        foreach (array_unique(array_map(static fn (array $link): string => $link[0][0], $links)) as $source) {
            $draft = $drafts->patchFundingPools($this->supplier, $period, $draft['id'], $draft['revision_no'],
                [['pool_kind' => 'revenue', 'anchor' => $source, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
            $draft = $drafts->patchFundingMembers($this->supplier, $period, $draft['id'], $draft['revision_no'], 'revenue', $source, [$source], [], $this->actor);
        }
        if ($links !== []) $draft = $drafts->patchFundingLinks($this->supplier, $period, $draft['id'], $draft['revision_no'],
            array_map(static fn (array $link): array => ['source_id' => $link[0][0], 'cost_id' => $link[1][0],
                'payload' => ['amount_cents' => $link[2], 'evidence' => self::EVIDENCE]], $links), [], $this->actor);
        $context = new J6DraftContext($this->supplier, $period, $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
        $this->container->get(J6AssessmentPreviewService::class)->prepare($context);
        $head = $this->pdo->prepare('SELECT id,status FROM nonprofit_tax_assessments WHERE supplier_id=? AND period_id=? ORDER BY revision_no DESC LIMIT 1');
        $head->execute([$this->supplier, $period]);
        $previous = $head->fetch(PDO::FETCH_ASSOC);
        return $this->container->get(J6AssessmentConfirmationService::class)->confirm($context,
            'prior-funding-' . ++$this->confirmations . '-' . $this->supplier, self::EVIDENCE,
            ($previous['status'] ?? null) === 'confirmed' ? (int) $previous['id'] : null)->assessmentId;
    }

    private function withdraw(int $year, int $assessment): void
    {
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[$year], $assessment,
            'Syntetické odvolání', 'prior-withdraw-' . $assessment, $this->actor);
    }

    private function revision(int $assessment): array
    {
        foreach ($this->container->get(NonprofitTaxAssessmentRepository::class)->confirmedHistory($this->supplier) as $candidate) {
            if ((int) $candidate['id'] === $assessment) return $candidate;
        }
        self::fail('Potvrzená revize chybí.');
    }

    /** @return array<string,array<string,mixed>> */
    private function rows(int $assessment): array
    {
        $rows = [];
        foreach ($this->container->get(J6FundingProjection::class)->resultPages($this->revision($assessment)) as $page) {
            foreach ($page as $row) $rows[$row['id']] = $row;
        }
        return $rows;
    }

    /** @return list<array{int,int,int,int}> čistý zdroj, dřívější čerpání, čerpání a zbytek */
    private function usage(int $assessment): array
    {
        $usage = [];
        foreach ($this->container->get(J6FundingProjection::class)->usagePages($this->revision($assessment)) as $page) {
            foreach ($page as $row) $usage[] = [$row['net_source_cents'], $row['prior_drawdown_cents'], $row['drawdown_cents'], $row['remaining_cents']];
        }
        return $usage;
    }

    /** @return list<array{int,bool}> revize a aktuálnost zdrojů nabízených posouzení roku */
    private function referenceState(int $year): array
    {
        $pages = $this->container->get(J6CurrentFundingEvidenceProvider::class)->fundingReferencePages(
            new J6ReadContext($this->supplier, $this->periods[$year], J6ReadMode::CURRENT, currentRead: true));
        $state = [];
        foreach ($pages as $page) foreach ($page as $row) $state[] = [$row['reference_assessment_id'], $row['reference_current']];
        return $state;
    }

    private function fingerprint(int $year): \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentSourceFingerprint
    {
        return $this->container->get(J6CurrentProviderFactory::class)->fingerprint($this->supplier, $this->periods[$year]);
    }

    private function refused(string $code, string $message, callable $action): void
    {
        try {
            $action();
        } catch (NonprofitTaxAssessmentException $error) {
            self::assertSame($code, $error->errorCode, $error->getMessage());
            self::assertStringContainsString($message, $error->getMessage());
            return;
        }
        self::fail('Očekávané odmítnutí nenastalo: ' . $message);
    }
}
