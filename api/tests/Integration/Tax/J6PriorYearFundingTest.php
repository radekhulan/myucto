<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\NonprofitTaxPagedAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Repository\Property\PropertyProfileRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Nonprofit\Funding\FundingAssessmentEvidence;
use MyInvoice\Service\Nonprofit\Funding\FundingService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\DraftJ6DecisionProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\HistoricJ6SourceProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentConfirmationService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentGraphReceipt;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentWithdrawalService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationHeader;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationReceipt;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationSink;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentFundingEvidenceProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentProviderFactory;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentSourceFingerprint;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ImmutableManifestSink;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6LegacyAssessmentConversionService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReadContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReadMode;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\J6FundingCapacity;
use MyInvoice\Service\Tax\Nonprofit\J6FundingProjection;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAssessmentSource;
use MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotHasher;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotMaterializer;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\LegacyBaseRevisionTrait;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Čerpání dotace přijaté v dřívějším roce: zdroj z potvrzeného posouzení jde čerpat, dokud se jeho podklady nezmění
 * (otisk obsahu, stejný jako u kontroly aktuálnosti revize), a dřívější čerpání se započte.
 */
final class J6PriorYearFundingTest extends TestCase
{
    use IsolatedSupplierTrait;
    use LegacyBaseRevisionTrait;

    private const EVIDENCE = 'Syntetický doklad';
    private const HEADER = ['kind' => 'narrow_vpp', 'evidence' => self::EVIDENCE];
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
            '602' => 'revenue', '691' => 'revenue', '963' => 'equity'] as $code => $type) {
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
        $this->refusedInPreviewAndConfirmation('nonprofit_tax_facts_incomplete', 'Čerpání překračuje čistý zdroj',
            2026, [$cost2026], [[$grant, $cost2026, 3001]]);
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
        $first = $this->confirm(2024, [$grant]);
        $this->assertRevisionCurrent($first, 2024, 2025, true);
        $cost = $this->cost('2025-06-01', '100.00');
        $added = $this->change($change, $grant);
        $this->assertRevisionCurrent($first, 2024, 2025, false);
        $this->refusedInPreviewAndConfirmation(self::REVIEW, self::STALE_SOURCE, 2025, [$cost], [[$grant, $cost, 7000]]);

        // Nové potvrzení roku přijetí čerpání znovu umožní.
        $this->confirm(2024, array_values(array_filter([$grant, $added])));
        self::assertSame([[$change === 'cost' ? 10000 : 9000, 0, 7000, $change === 'cost' ? 3000 : 2000]],
            $this->usage($this->confirm(2025, [$cost], [[$grant, $cost, 7000]])));
    }

    /** Podklady roku přijetí se změní až po úspěšném náhledu: potvrzení je musí zjistit samo. */
    public function testChangeBetweenPreviewAndConfirmationIsRefused(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $cost = $this->cost('2025-06-01', '100.00');
        $context = $this->draft(2025, [$cost], [[$grant, $cost, 7000]]);
        $this->container->get(J6AssessmentPreviewService::class)->prepare($context);
        $this->cost('2024-07-01', '1.00');
        $this->refused(self::REVIEW, self::STALE_SOURCE, fn () => $this->confirmDraft($context));
        self::assertNull($this->head($this->periods[2025]));
    }

    /**
     * Revize potvrzená před obsahovým otiskem (#397) zůstává beze změny podkladů zdrojem čerpání dalších let a rok, který
     * z ní čerpá, aktuální. Kontrola uzávěrky jejího vlastního období ji dál hlásí jako zastaralou.
     */
    #[TestWith([J6SourceRules::LATEST])]
    #[TestWith([J6SourceRules::BASE])]
    public function testRevisionWithOriginalPageHashStaysDrawableUntilItsYearChanges(string $rules): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $first = $this->confirmWithOriginalHash(2024, [$grant], $rules);
        self::assertSame(['assessment_stale'], $this->staleness(2024));
        self::assertSame([[$first, true]], $this->referenceState(2025));
        $cost = $this->cost('2025-06-01', '100.00');
        $second = $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]);
        self::assertSame([[10000, 0, 7000, 3000]], $this->usage($second));
        $this->assertCurrentEverywhere(2025, $second, $cost);

        $this->cost('2024-07-01', '1.00');
        $this->assertStalePriorYears(2025, $second, $cost, [[2024, [$grant], 1]]);
        $later = $this->cost('2026-06-01', '100.00');
        $this->refusedInPreviewAndConfirmation(self::REVIEW, self::STALE_SOURCE, 2026, [$later], [[$grant, $later, 1000]]);
    }

    /** Změna roku přijetí dotace po potvrzeném čerpání: rok čerpání přestane být aktuální všude, kde se na to aplikace ptá. */
    #[DataProvider('sourceChanges')]
    public function testChangedReceiptYearMakesDrawingYearStale(string $change): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $cost = $this->cost('2025-06-01', '100.00');
        $drawing = $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]);
        $this->assertCurrentEverywhere(2025, $drawing, $cost);

        $added = $this->change($change, $grant);
        self::assertSame(['assessment_stale'], $this->staleness(2024));
        $this->assertStalePriorYears(2025, $drawing, $cost, [[2024, [$grant], 1]]);

        // Postup z hlášky musí jít provést: odvolat čerpání, potvrdit rok přijetí a čerpání potvrdit znovu.
        $this->withdraw(2025, $drawing);
        $this->confirm(2024, array_values(array_filter([$grant, $added])));
        $this->assertCurrentEverywhere(2025, $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]), $cost);
    }

    /** Nerozhoduje, že dřívější rok zdroje má, ale jestli se z něj čerpá: rok 2026 čerpá z roku 2024, z roku 2025 ne. */
    public function testOnlyYearsDrawnUponDecide(): void
    {
        $grant2024 = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant2024]);
        $grant2025 = $this->grant('2025-06-01', '50.00');
        $this->confirm(2025, [$grant2025]);
        $cost = $this->cost('2026-06-01', '100.00');
        $third = $this->confirm(2026, [$cost], [[$grant2024, $cost, 7000]]);

        $this->cost('2025-07-01', '1.00');
        self::assertSame(['assessment_stale'], $this->staleness(2025));
        $this->assertCurrentEverywhere(2026, $third, $cost);

        $this->cost('2024-07-01', '1.00');
        $this->assertStalePriorYears(2026, $third, $cost, [[2024, [$grant2024], 1]]);
        self::assertSame(['assessment_stale'], $this->staleness(2025), 'Rok bez čerpání změna roku 2024 nemění.');
    }

    /** Dřívější čerpání téhož zdroje snížilo zbytek, se kterým pozdější rok počítá. */
    public function testChangedEarlierDrawingOfSameGrantMakesLaterDrawingStale(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $cost2025 = $this->cost('2025-06-01', '100.00');
        $second = $this->confirm(2025, [$cost2025], [[$grant, $cost2025, 7000]]);
        $cost2026 = $this->cost('2026-06-01', '100.00');
        $third = $this->confirm(2026, [$cost2026], [[$grant, $cost2026, 3000]]);
        $this->assertCurrentEverywhere(2026, $third, $cost2026);

        $added2025 = $this->cost('2025-07-01', '1.00');
        $this->assertStalePriorYears(2026, $third, $cost2026, [[2025, [], 0]]);

        // Změní se i rok přijetí: podle hlášky se odvolá 2026, potom vypsaný a sám čerpající 2025.
        $added2024 = $this->cost('2024-07-01', '1.00');
        $this->assertStalePriorYears(2026, $third, $cost2026, [[2024, [$grant], 1], [2025, [], 0]]);
        $this->withdraw(2026, $third);
        $this->withdraw(2025, $second);
        $this->confirm(2024, [$grant, $added2024]);
        $this->confirm(2025, [$cost2025, $added2025], [[$grant, $cost2025, 7000]]);
        $this->assertCurrentEverywhere(2026, $this->confirm(2026, [$cost2026], [[$grant, $cost2026, 3000]]), $cost2026);
    }

    /** Rok potvrzený před obsahovým otiskem se po potvrzení uzavře: zápisy závěrky posunou stránky, podklady ne. */
    public function testClosedRevisionWithOriginalPageHashStaysDrawable(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $first = $this->confirmWithOriginalHash(2024, [$grant]);
        $before = $this->fingerprint(2024);
        $this->post('2024-12-31', [['591', 'debit', '21.00'], ['341', 'credit', '21.00']]);
        $this->post('2024-12-31', [['691', 'debit', '100.00'], ['963', 'credit', '100.00']], 'closing');
        self::assertNotSame($before->rootHash, $this->fingerprint(2024)->rootHash, 'Zápisy musí posunout stránky, jinak test nic neověřuje.');
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2024]]);
        self::assertSame([[$first, true]], $this->referenceState(2025));
        $cost = $this->cost('2025-06-01', '100.00');
        $this->assertCurrentEverywhere(2025, $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]), $cost);
    }

    /** Legacy posouzení převedené na stránkované jde čerpat, dokud se jeho podklady nezmění; ověřuje se ve své verzi pravidel. */
    #[TestWith([J6SourceRules::LATEST])]
    #[TestWith([J6SourceRules::BASE])]
    public function testConvertedLegacyYearIsDrawnUntilItChanges(string $rules): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        if ($rules === J6SourceRules::BASE) {
            $this->appendLegacyBaseRevision($this->container, $this->supplier, $this->periods[2024], $this->actor, $this->kind,
                static fn (array $row): array => $grant[1], 'prior-legacy-base-' . $this->supplier);
            $this->convert(2024);
        } else {
            $this->confirmConverted(2024, [$grant]);
        }

        $cost = $this->cost('2025-06-01', '100.00');
        $drawing = $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]);
        self::assertSame([[10000, 0, 7000, 3000]], $this->usage($drawing));
        $this->assertCurrentEverywhere(2025, $drawing, $cost);
        // Doplněný profil se stejným postavením účetní podklady nemění.
        $this->legalProfile(2024, 'narrow_vpp', 0);
        $this->assertCurrentEverywhere(2025, $drawing, $cost);
        $this->cost('2024-07-01', '1.00');
        $this->assertStalePriorYears(2025, $drawing, $cost, [[2024, [$grant], 1]]);
    }

    /** Nález jmenuje nejvýš pět zápisů zdroje a uvádí, kolik jich je celkem. */
    public function testFindingNamesAtMostFiveSourceEntries(): void
    {
        $grants = array_map(fn (int $day): array => $this->grant('2024-06-0' . $day, '100.00'), range(1, 6));
        $this->confirm(2024, $grants);
        $cost = $this->cost('2025-06-01', '100.00');
        $this->confirm(2025, [$cost], array_map(static fn (array $grant): array => [$grant, $cost, 1000], $grants));
        $this->cost('2024-07-01', '1.00');
        $check = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2025], true);
        [$year] = array_column($check['findings'], 'prior_years', 'code')['assessment_prior_year_stale'];
        self::assertSame(6, $year['source_count']);
        self::assertCount(5, $year['entry_ids']);
        self::assertSame([], array_diff($year['entry_ids'], array_map($this->entryOf(...), $grants)));
    }

    /** Rok, který dotaci z fondu jen vracel, se jmenuje bez zápisů: zdroj v něm přijat nebyl. */
    public function testYearThatOnlyRefundedIsNamedWithoutSourceEntries(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $refund = [$this->post('2025-05-01', [['221', 'credit', '10.00'], ['691', 'debit', '10.00']]), $grant[1]];
        $pool = [$grant[0] => [$grant, [$grant[0], $refund[0]]]];
        $this->confirmDraftOf(2025, [$refund], $pool);
        $cost = $this->cost('2026-06-01', '100.00');
        $drawing = $this->previewAndConfirm($this->draft(2026, [$cost], [[$grant, $cost, 7000]], pools: $pool));
        $this->assertCurrentEverywhere(2026, $drawing, $cost);
        $this->cost('2024-07-01', '1.00');
        $this->assertStalePriorYears(2026, $drawing, $cost, [[2024, [$grant], 1], [2025, [], 0]]);
    }

    /** Převedený rok uprostřed řetězu: rozhodují jen roky, na které navazuje, a nález pojmenuje skutečnou příčinu. */
    public function testConvertedYearInChainNamesItsOwnCause(): void
    {
        $grant2024 = $this->grant('2024-06-01', '100.00');
        $this->confirmConverted(2024, [$grant2024]);
        $grant2025 = $this->grant('2025-05-01', '50.00');
        $cost2025 = $this->cost('2025-06-01', '100.00');
        $second = $this->confirmConverted(2025, [$grant2025, $cost2025], [[$grant2024, $cost2025, 7000]]);
        $cost2026 = $this->cost('2026-06-01', '100.00');
        $third = $this->confirm(2026, [$cost2026], [[$grant2025, $cost2026, 2000]]);
        $this->assertCurrentEverywhere(2026, $third, $cost2026);

        $added = $this->cost('2024-07-01', '1.00');
        $this->assertStalePriorYears(2026, $third, $cost2026, [[2024, [$grant2024], 1], [2025, [$grant2025], 1]]);
        $this->withdraw(2026, $third);
        $this->withdraw(2025, $second);
        $this->confirm(2024, [$grant2024, $added]);
        $this->confirm(2025, [$grant2025, $cost2025], [[$grant2024, $cost2025, 7000]]);
        $this->assertCurrentEverywhere(2026, $this->confirm(2026, [$cost2026], [[$grant2025, $cost2026, 2000]]), $cost2026);
    }

    /** Převedený rok 2025 na rok 2024 nenavazuje: jeho změna ani nové stránkované potvrzení roku 2025 zdroj nebere. */
    public function testConvertedYearIgnoresYearsItDoesNotBuildOn(): void
    {
        $grant2024 = $this->grant('2024-06-01', '100.00');
        $this->confirmConverted(2024, [$grant2024]);
        $grant2025 = $this->grant('2025-05-01', '50.00');
        $this->confirmConverted(2025, [$grant2025]);
        $added = $this->cost('2024-07-01', '1.00');
        $this->confirm(2024, [$grant2024, $added]);
        $cost = $this->cost('2026-06-01', '100.00');
        $this->assertCurrentEverywhere(2026, $this->confirm(2026, [$cost], [[$grant2025, $cost, 2000]]), $cost);
    }

    /** Vratka bez čerpání také navazuje na dřívější dotaci: pojistka navazujícího čerpání ji hlídá, pravidlo aktuálnosti s ní. */
    public function testYearWithRefundOfEarlierGrantBecomesStale(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $refund = [$this->post('2025-05-01', [['221', 'credit', '10.00'], ['691', 'debit', '10.00']]), $grant[1]];
        $second = $this->confirmDraftOf(2025, [$refund], [[$grant, [$grant[0], $refund[0]]]]);
        self::assertSame([], $this->staleness(2025));

        $added = $this->cost('2024-07-01', '1.00');
        self::assertSame(['assessment_prior_year_stale'], $this->staleness(2025));
        $this->refused(self::REVIEW, self::LATER_USAGE, fn () => $this->confirm(2024, [$grant, $added]));
        $this->withdraw(2025, $second);
        $this->confirm(2024, [$grant, $added]);
        $this->confirmDraftOf(2025, [$refund], [[$grant, [$grant[0], $refund[0]]]]);
        self::assertSame([], $this->staleness(2025));
    }

    /** Rok přijetí, jehož právní profil nejde doložit, zdrojem není; přehledy ani podklady pozdějšího roku kvůli tomu nespadnou. */
    public function testUnprovableProfileOfEarlierYearDoesNotBreakLaterYears(): void
    {
        $this->legalProfile(2024, 'non_vpp', 0);
        $grant = $this->grant('2024-06-01', '100.00');
        $first = $this->confirm(2024, [$grant], [], ['kind' => 'non_vpp', 'evidence' => self::EVIDENCE]);
        $cost = $this->cost('2025-06-01', '100.00');
        $drawing = $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]);
        $this->container->get(PropertyProfileRepository::class)->save($this->supplier, ['expected_revision' => 0,
            'effective_from' => '2024-01-01T00:00:00Z', 'effective_to' => '2025-01-01T00:00:00Z', 'enabled' => true, 'reason' => self::EVIDENCE,
            'title_ref' => self::EVIDENCE, 'idempotency_key' => 'prior-svj-' . $this->supplier], $this->actor);
        $codes = array_column($this->container->get(NonprofitTaxAssessmentGuard::class)
            ->closingCheck($this->supplier, $this->periods[2024], true)['findings'], 'code');
        self::assertContains('legal_profile_unavailable', $codes);

        self::assertTrue($this->fundingReceipt($first)['current'], 'Vlastní profil modul účelových zdrojů neposuzuje.');
        self::assertFalse($this->fundingReceipt($drawing)['current']);
        self::assertSame([[$first, false]], $this->referenceState(2025));
        $this->refused('nonprofit_tax_funding_changed', 'vyžaduje nové posouzení',
            fn () => $this->container->get(J6FundingCapacity::class)->costClaims($this->supplier, (int) substr($cost[0], 5)));
    }

    /** Režim dotace závisí na postavení roku přijetí: po opravě jeho právního profilu z něj čerpat nejde. */
    public function testChangedLegalProfileOfReceiptYearMakesDrawingYearStale(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $first = $this->confirm(2024, [$grant]);
        $cost = $this->cost('2025-06-01', '100.00');
        $drawing = $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]);
        $this->legalProfile(2024, 'narrow_vpp', 0);
        $this->assertCurrentEverywhere(2025, $drawing, $cost);

        $this->legalProfile(2024, 'broad_vpp', 1);
        $this->assertStalePriorYears(2025, $drawing, $cost, [[2024, [$grant], 1]]);
        self::assertSame([[$first, false]], $this->referenceState(2025));
    }

    /** Odvolání roku přijetí pojistka navazujícího čerpání odmítá; starší data s takovým stavem se ohlásí jako neaktuální. */
    public function testWithdrawnReceiptYearIsReportedAsStale(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $first = $this->confirm(2024, [$grant]);
        $cost = $this->cost('2025-06-01', '100.00');
        $drawing = $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]);
        $this->withdrawDirectly($first);
        $this->assertStalePriorYears(2025, $drawing, $cost, [[2024, [$grant], 1]]);
    }

    /** Rok 2026 čerpá z roku 2025, ten z roku 2024: změna roku 2024 se projeví v obou a nález pojmenuje i příčinu. */
    public function testChangePropagatesThroughChainOfYears(): void
    {
        $grant2024 = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant2024]);
        $grant2025 = $this->grant('2025-05-01', '50.00');
        $cost2025 = $this->cost('2025-06-01', '100.00');
        $second = $this->confirm(2025, [$grant2025, $cost2025], [[$grant2024, $cost2025, 7000]]);
        $cost2026 = $this->cost('2026-06-01', '100.00');
        $third = $this->confirm(2026, [$cost2026], [[$grant2025, $cost2026, 2000]]);
        $this->assertCurrentEverywhere(2026, $third, $cost2026);

        $added = $this->cost('2024-07-01', '1.00');
        $this->assertStalePriorYears(2025, $second, $cost2025, [[2024, [$grant2024], 1]]);
        $this->assertStalePriorYears(2026, $third, $cost2026, [[2024, [$grant2024], 1], [2025, [$grant2025], 1]]);

        // Nabídka zdrojů se řídí týmž pravidlem: rok 2026 by jinak šel potvrdit a hned by byl neaktuální.
        $this->withdraw(2026, $third);
        $this->refusedInPreviewAndConfirmation(self::REVIEW, self::STALE_SOURCE, 2026, [$cost2026], [[$grant2025, $cost2026, 2000]]);
        $this->withdraw(2025, $second);
        $this->confirm(2024, [$grant2024, $added]);
        $this->confirm(2025, [$grant2025, $cost2025], [[$grant2024, $cost2025, 7000]]);
        $this->assertCurrentEverywhere(2026, $this->confirm(2026, [$cost2026], [[$grant2025, $cost2026, 2000]]), $cost2026);
    }

    /** Schválený rozpočet účelového zdroje je společný pro všechny roky čerpání. */
    public function testPurposeBudgetIsSharedAcrossYears(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $this->pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,language,currency_default_id,is_customer,is_vendor)
            VALUES(?,'Syntetický poskytovatel','Syntetická ulice','Syntetické město','10000',203,'dotace@example.test','cs',?,0,1)")
            ->execute([$this->supplier, (int) $this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn()]);
        $policy = ['kind' => 'operating_grant', 'title' => 'Syntetická dotace', 'purpose' => 'Syntetická činnost', 'evidence' => self::EVIDENCE,
            'provider_id' => (int) $this->pdo->lastInsertId(), 'budget_cents' => 8000, 'valid_from' => '2024-01-01', 'valid_to' => '2026-12-31',
            'activity_kind_ids' => [$this->kind], 'account_prefixes' => ['518'], 'source_anchor' => $grant[0], 'source_members' => [$grant[0]]];
        $funding = $this->container->get(FundingService::class);
        $preview = $funding->preview($this->supplier, $this->periods[2024], 'dotace', $policy);
        $funding->confirm($this->supplier, $this->periods[2024], 'dotace', $policy, $preview['input_hash'], 0, self::EVIDENCE, 'prior-policy', $this->actor);

        $cost2025 = $this->cost('2025-06-01', '100.00');
        $this->confirm(2025, [$cost2025], [[$grant, $cost2025, 7000]]);
        $cost2026 = $this->cost('2026-06-01', '100.00');
        $this->refused('nonprofit_funding_budget_exceeded', 'Čerpání překračuje schválený rozpočet.',
            fn () => $this->confirm(2026, [$cost2026], [[$grant, $cost2026, 1001]]));
        self::assertSame([[10000, 7000, 1000, 2000]], $this->usage($this->confirm(2026, [$cost2026], [[$grant, $cost2026, 1000]])));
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
        $this->assertRevisionCurrent($first, 2024, 2025, true);
    }

    public function testChangedDrawingYearBlocksFurtherDrawingUntilReassessed(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $cost2025 = $this->cost('2025-06-01', '100.00');
        $this->confirm(2025, [$cost2025], [[$grant, $cost2025, 7000]]);
        $added = $this->cost('2025-07-01', '1.00');
        $cost2026 = $this->cost('2026-06-01', '100.00');
        $this->refusedInPreviewAndConfirmation(self::REVIEW, self::STALE_DRAWDOWN, 2026, [$cost2026], [[$grant, $cost2026, 3000]]);
        $this->confirm(2025, [$cost2025, $added], [[$grant, $cost2025, 8000]]);
        $this->refusedInPreviewAndConfirmation('nonprofit_tax_facts_incomplete', 'Čerpání překračuje čistý zdroj',
            2026, [$cost2026], [[$grant, $cost2026, 2001]]);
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

    /** Změněný rok přijetí s už potvrzeným čerpáním nejde potvrdit znovu, dokud se čerpání neodvolá. */
    public function testChangedReceiptYearWithConfirmedDrawingCannotBeReassessed(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $cost = $this->cost('2025-06-01', '100.00');
        $drawing = $this->confirm(2025, [$cost], [[$grant, $cost, 7000]]);
        $added = $this->cost('2024-07-01', '1.00');
        $this->refused(self::REVIEW, self::LATER_USAGE, fn () => $this->confirm(2024, [$grant, $added]));
        $this->withdraw(2025, $drawing);
        $this->confirm(2024, [$grant, $added]);
        self::assertSame([[10000, 0, 7000, 3000]], $this->usage($this->confirm(2025, [$cost], [[$grant, $cost, 7000]])));
    }

    public function testPriorGrantRefundDoesNotBlockAnotherGrantOrIncreaseItsOwnLimit(): void
    {
        $a = $this->grant('2024-06-01', '100.00');
        $b = $this->grant('2024-06-02', '100.00');
        $this->confirm(2024, [$a, $b]);
        $refund = [$this->post('2025-05-01', [['221', 'credit', '10.00'], ['691', 'debit', '10.00']]), $a[1]];
        $pool = [$a[0] => [$a, [$a[0], $refund[0]]]];
        $this->confirmDraftOf(2025, [$refund], $pool);
        $cost = $this->cost('2026-06-01', '100.00');
        $id = $this->confirm(2026, [$cost], [[$b, $cost, 2000]]);
        self::assertSame(2000, $this->rows($id)[$cost[0]]['funded_excluded_cents']);
        $this->refusedInPreviewAndConfirmation(self::REVIEW, self::STALE_DRAWDOWN, 2026, [$cost], [[$a, $cost, 9001]]);
        $over = $this->draft(2026, [$cost], [[$a, $cost, 9001]], pools: $pool);
        $this->refused('nonprofit_tax_facts_incomplete', 'Čerpání překračuje čistý zdroj', fn () => $this->confirmDraft($over));
        $id = $this->previewAndConfirm($this->draft(2026, [$cost], [[$a, $cost, 9000]], pools: $pool));
        self::assertSame(9000, $this->rows($id)[$cost[0]]['funded_excluded_cents']);
    }

    public function testRevenueCorrectionOutsideFundingIsNotAGrantRefund(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $correction = [$this->post('2025-05-01', [['221', 'credit', '10.00'], ['602', 'debit', '10.00']]),
            ['title' => 'other_taxable', 'evidence' => self::EVIDENCE]];
        $cost = $this->cost('2025-06-01', '100.00');
        $id = $this->confirm(2025, [$correction, $cost], [[$grant, $cost, 2000]]);
        $rows = $this->rows($id);
        self::assertSame(-1000, $rows[$correction[0]]['amount_cents']);
        self::assertSame(2000, $rows[$cost[0]]['funded_excluded_cents']);
    }

    public function testCurrentRefundStillRequiresItsOwnEvidence(): void
    {
        $a = $this->grant('2024-06-01', '100.00');
        $b = $this->grant('2024-06-02', '100.00');
        $this->confirm(2024, [$a, $b]);
        $refund = [$this->post('2025-05-01', [['221', 'credit', '10.00'], ['691', 'debit', '10.00']]), $a[1]];
        $cost = $this->cost('2025-06-01', '100.00');
        $this->refusedInPreviewAndConfirmation(self::REVIEW, 'Vrácení zdroje nebo nákladu', 2025, [$refund, $cost], []);
        $this->refusedInPreviewAndConfirmation(self::REVIEW, 'Vrácení zdroje nebo nákladu', 2025, [$refund, $cost], [[$b, $cost, 2000]]);
    }

    public function testReconfirmedGrantWithNewTaxProfileRequiresFreshPreview(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $cost = $this->cost('2025-06-01', '100.00');
        $context = $this->draft(2025, [$cost], [[$grant, $cost, 7000]]);
        $previews = $this->container->get(J6AssessmentPreviewService::class);
        $preview = $previews->prepare($context);
        self::assertSame(7000, $preview->summary['cost_addbacks_cents']);
        $this->legalProfile(2024, 'broad_vpp', 0);
        $this->confirm(2024, [$grant], [], ['kind' => 'broad_vpp', 'evidence' => self::EVIDENCE]);
        foreach ([$preview->header->previewHash(), null] as $hash) {
            try {
                $this->confirmDraft($context, $hash);
                self::fail('Bez aktuálního náhledu nesmí vzniknout revize s jiným dopadem do DPPO.');
            } catch (NonprofitTaxAssessmentException $error) {
                self::assertSame([409, 'nonprofit_tax_preview_changed'], [$error->httpStatus, $error->errorCode]);
            }
            self::assertNull($this->head($context->periodId));
        }
        $fresh = $previews->prepare($context);
        self::assertSame(0, $fresh->summary['cost_addbacks_cents']);
        $id = $this->confirmDraft($context, $fresh->header->previewHash());
        self::assertSame(0, $this->container->get(NonprofitTaxPagedAssessmentRepository::class)->find($this->supplier, $id)['graph_receipt']->summary['cost_addbacks_cents']);
    }

    public function testNewDrawdownRequiresFreshPreviewEvenWhenTaxResultIsUnchanged(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $cost = $this->cost('2026-06-01', '100.00');
        $context = $this->draft(2026, [$cost], [[$grant, $cost, 7000]]);
        $preview = $this->container->get(J6AssessmentPreviewService::class)->prepare($context);
        $earlier = $this->cost('2025-06-01', '50.00');
        $this->confirm(2025, [$earlier], [[$grant, $earlier, 1000]]);
        $this->refused('nonprofit_tax_preview_changed', 'Náhled', fn () => $this->confirmDraft($context, $preview->header->previewHash()));
        self::assertSame([[10000, 1000, 7000, 2000]], $this->usage($this->previewAndConfirm($context)));
    }

    public function testNewUnrelatedGrantDoesNotInvalidatePreview(): void
    {
        $grant = $this->grant('2024-06-01', '100.00');
        $this->confirm(2024, [$grant]);
        $cost = $this->cost('2026-06-01', '100.00');
        $context = $this->draft(2026, [$cost], [[$grant, $cost, 7000]]);
        $preview = $this->container->get(J6AssessmentPreviewService::class)->prepare($context);
        $this->confirm(2025, [$this->grant('2025-06-01', '50.00')]);
        $id = $this->confirmDraft($context, $preview->header->previewHash());
        self::assertSame(7000, $this->rows($id)[$cost[0]]['funded_excluded_cents']);
    }

    public function testDirectAndIndirectPathsReportEachPriorSourceOnce(): void
    {
        $a = $this->grant('2024-06-01', '100.00');
        $b = $this->grant('2024-06-02', '100.00');
        $this->confirm(2024, [$a, $b]);
        $c = $this->grant('2025-05-01', '50.00');
        $cost = $this->cost('2025-06-01', '100.00');
        $this->confirm(2025, [$c, $cost], [[$a, $cost, 7000]]);
        $cost = $this->cost('2026-06-01', '100.00');
        $id = $this->confirm(2026, [$cost], [[$b, $cost, 1000], [$c, $cost, 2000]]);
        $this->cost('2024-07-01', '1.00');
        $this->assertStalePriorYears(2026, $id, $cost, [[2024, [$a, $b], 2], [2025, [$c], 1]]);
    }

    public function testTwoSourcesFromOneEntryWithRepeatedDependencyNameTheEntryOnce(): void
    {
        $line = $this->post('2024-06-01', [['221', 'debit', '200.00'], ['691', 'credit', '100.00'], ['691', 'credit', '100.00']]);
        $entry = $this->entryOf([$line]);
        $stmt = $this->pdo->prepare("SELECT id FROM journal_entry_lines WHERE supplier_id=? AND entry_id=? AND side='credit' ORDER BY id");
        $stmt->execute([$this->supplier, $entry]);
        [$a, $b] = array_map(static fn ($id): array => ['line:' . $id, ['title' => 'public_operating_grant',
            'evidence' => self::EVIDENCE, 'facts' => ['public_budget' => true]]], $stmt->fetchAll(PDO::FETCH_COLUMN));
        $this->confirm(2024, [$a, $b]);
        $c = $this->grant('2025-05-01', '50.00');
        $cost = $this->cost('2025-06-01', '100.00');
        $this->confirm(2025, [$c, $cost], [[$a, $cost, 7000]]);
        $cost = $this->cost('2026-06-01', '100.00');
        $this->confirm(2026, [$cost], [[$a, $cost, 1000], [$b, $cost, 1000], [$c, $cost, 2000]]);
        $this->cost('2024-07-01', '1.00');
        $check = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2026], true);
        [$year] = array_column($check['findings'], 'prior_years', 'code')['assessment_prior_year_stale'];
        self::assertSame(2, $year['source_count']);
        self::assertSame(1, $year['entry_count']);
        self::assertSame([$entry], $year['entry_ids']);
    }

    private function legalProfile(int $year, string $kind, int $expected): void
    {
        $this->container->get(NonprofitLegalProfileService::class)->confirm($this->supplier, $this->periods[$year],
            ['expected_revision' => $expected, 'idempotency_key' => 'prior-legal-' . $year . '-' . $expected, 'reason' => self::EVIDENCE,
                'profile' => ['kind' => $kind, 'entity_type' => $kind === 'broad_vpp' ? 'ustav' : 'association', 'main_activity_nonbusiness' => true,
                    'legal_basis' => 'zdp_17a', 'evidence' => self::EVIDENCE]], $this->actor);
    }

    /** Odvolání mimo službu, tedy bez pojistky navazujícího čerpání. */
    private function withdrawDirectly(int $assessment): void
    {
        $repository = $this->container->get(NonprofitTaxPagedAssessmentRepository::class);
        $previous = $repository->find($this->supplier, $assessment);
        $repository->appendWithdrawn($this->supplier, $previous['period_id'], $previous, 'Syntetické odvolání',
            'prior-direct-' . $assessment, hash('sha256', 'prior-direct'), $this->actor);
    }

    /** Změna podkladů roku 2024; přidaný náklad vrací, aby ho šlo posoudit. @return array{0:string,1:array}|null */
    private function change(string $change, array $grant): ?array
    {
        if ($change === 'cost') return $this->cost('2024-07-01', '1.00');
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount-10 WHERE supplier_id=? AND entry_id=?')
            ->execute([$this->supplier, $this->entryOf($grant)]);
        return null;
    }

    private function entryOf(array $row): int
    {
        $stmt = $this->pdo->prepare('SELECT entry_id FROM journal_entry_lines WHERE supplier_id=? AND id=?');
        $stmt->execute([$this->supplier, (int) substr($row[0], 5)]);
        return (int) $stmt->fetchColumn();
    }

    /** @return list<string> nálezy aktuálnosti posouzení v kontrole uzávěrky */
    private function staleness(int $year): array
    {
        $codes = array_column($this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[$year], true)['findings'], 'code');
        return array_values(array_intersect($codes, ['assessment_stale', 'assessment_prior_year_stale', 'assessment_missing', 'assessment_withdrawn']));
    }

    private function assertCurrentEverywhere(int $year, int $assessment, array $cost): void
    {
        self::assertSame([], $this->staleness($year));
        self::assertSame($assessment, $this->container->get(NonprofitDppoAssessmentSource::class)->currentView($this->supplier, $this->periods[$year])['id']);
        self::assertTrue($this->fundingReceipt($assessment)['current']);
        self::assertSame([$assessment], array_column($this->container->get(J6FundingCapacity::class)
            ->costClaims($this->supplier, (int) substr($cost[0], 5)), 'assessment_id'));
    }

    /** @param list<array{0:int,1:list<array>,2:int}> $expected rok, zdroje a jejich počet */
    private function assertStalePriorYears(int $year, int $assessment, array $cost, array $expected): void
    {
        self::assertSame(['assessment_prior_year_stale'], $this->staleness($year));
        $check = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[$year], true);
        self::assertFalse($check['complete']);
        $finding = array_values(array_filter($check['findings'], static fn (array $row): bool => $row['code'] === 'assessment_prior_year_stale'))[0];
        self::assertSame(array_map(fn (array $row): array => ['period_id' => $this->periods[$row[0]], 'starts_on' => $row[0] . '-01-01',
            'ends_on' => $row[0] . '-12-31', 'entry_ids' => array_map($this->entryOf(...), $row[1]), 'source_count' => $row[2]], $expected), $finding['prior_years']);
        try {
            $this->container->get(NonprofitDppoAssessmentSource::class)->currentView($this->supplier, $this->periods[$year]);
            self::fail('DPPO nesmí převzít neaktuální posouzení.');
        } catch (TaxReturnException $error) {
            self::assertSame('nonprofit_dppo_j6_receipt_invalid', $error->errorCode);
            foreach ($expected as $row) {
                self::assertStringContainsString('01.01.' . $row[0] . '–31.12.' . $row[0], $error->getMessage());
                foreach ($row[1] as $source) self::assertStringContainsString('#' . $this->entryOf($source), $error->getMessage());
            }
            self::assertStringStartsWith('The confirmed J6 assessment builds on a source', ErrorCatalog::lookup($error->getMessage(), 'en'));
        }
        self::assertFalse($this->fundingReceipt($assessment)['current']);
        $this->refused('nonprofit_tax_funding_changed', 'vyžaduje nové posouzení',
            fn () => $this->container->get(J6FundingCapacity::class)->costClaims($this->supplier, (int) substr($cost[0], 5)));
    }

    /** Posouzení, jak ho vidí modul účelových zdrojů. */
    private function fundingReceipt(int $assessment): array
    {
        $receipts = array_column($this->container->get(FundingAssessmentEvidence::class)->receipts($this->supplier, true), null, 'id');
        return $receipts[$assessment] ?? self::fail('Posouzení v modulu účelových zdrojů chybí.');
    }

    /** Nabídka zdrojů dalšího roku posoudí aktuálnost revize stejným otiskem jako továrna (uzávěrka, DPPO). */
    private function assertRevisionCurrent(int $assessment, int $year, int $nextYear, bool $current): void
    {
        self::assertSame($current, $this->fingerprint($year)->inputHash === $this->revision($assessment)['input_hash']);
        self::assertSame([[$assessment, $current]], $this->referenceState($nextYear));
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
     * Náhled a potvrzení posouzení roku.
     *
     * @param list<array{0:string,1:array}> $rows řádky roku s rozhodnutím
     * @param list<array{0:array,1:array,2:int}> $links zdroj, náklad a čerpaná částka
     */
    private function confirm(int $year, array $rows, array $links = [], array $header = self::HEADER): int
    {
        $context = $this->draft($year, $rows, $links, $header);
        return $this->previewAndConfirm($context);
    }

    private function previewAndConfirm(J6DraftContext $context): int
    {
        $preview = $this->container->get(J6AssessmentPreviewService::class)->prepare($context);
        return $this->confirmDraft($context, $preview->header->previewHash());
    }

    /** @param list<array{0:array,1:list<string>}> $pools zdroj a členové fondu, ze kterého se nečerpá */
    private function draft(int $year, array $rows, array $links = [], array $header = self::HEADER, array $pools = []): J6DraftContext
    {
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $period = $this->periods[$year];
        $draft = $drafts->openCurrent($this->supplier, $period, $header, null, $this->actor);
        $draft = $drafts->resetCurrent($this->supplier, $period, $draft['id'], $draft['revision_no'], $header, null, $this->actor);
        $draft = $drafts->patchDecisions($this->supplier, $period, $draft['id'], $draft['revision_no'],
            array_map(static fn (array $row): array => ['source_id' => $row[0], 'payload' => $row[1]], $rows), [], $this->actor);
        $draft = $drafts->patchActivities($this->supplier, $period, $draft['id'], $draft['revision_no'],
            [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
        foreach ($links as [$source]) $pools[$source[0]] ??= [$source, [$source[0]]];
        foreach ($pools as [[$source], $members]) {
            $draft = $drafts->patchFundingPools($this->supplier, $period, $draft['id'], $draft['revision_no'],
                [['pool_kind' => 'revenue', 'anchor' => $source, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
            $draft = $drafts->patchFundingMembers($this->supplier, $period, $draft['id'], $draft['revision_no'], 'revenue', $source, $members, [], $this->actor);
        }
        if ($links !== []) $draft = $drafts->patchFundingLinks($this->supplier, $period, $draft['id'], $draft['revision_no'],
            array_map(static fn (array $link): array => ['source_id' => $link[0][0], 'cost_id' => $link[1][0],
                'payload' => ['amount_cents' => $link[2], 'evidence' => self::EVIDENCE]], $links), [], $this->actor);
        return new J6DraftContext($this->supplier, $period, $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
    }

    /** Posouzení s fondem bez čerpání. @param list<array{0:array,1:list<string>}> $pools */
    private function confirmDraftOf(int $year, array $rows, array $pools): int
    {
        return $this->previewAndConfirm($this->draft($year, $rows, pools: $pools));
    }

    /** Legacy potvrzení převedené na stránkovaný graf. */
    private function confirmConverted(int $year, array $rows, array $links = []): int
    {
        $legacy = $this->container->get(NonprofitTaxAssessmentService::class);
        $pools = [];
        foreach ($links as [$source]) $pools[$source[0]] = ['anchor' => $source[0], 'members' => [$source[0]], 'evidence' => self::EVIDENCE];
        $assessment = ['profile' => self::HEADER, 'activities' => [(string) $this->kind => ['evidence' => self::EVIDENCE]],
            'decisions' => array_column($rows, 1, 0), 'funding_sources' => array_values($pools), 'funding_costs' => [],
            'funding' => array_map(static fn (array $link): array => ['source_id' => $link[0][0], 'cost_id' => $link[1][0],
                'amount_cents' => $link[2], 'evidence' => self::EVIDENCE], $links)];
        $preview = $legacy->preview($this->supplier, $this->periods[$year], $assessment);
        $legacy->confirm($this->supplier, $this->periods[$year], $assessment, $preview['snapshot']['input_hash'],
            self::EVIDENCE, 'prior-legacy-' . $year . '-' . $this->supplier, $this->actor);
        return $this->convert($year);
    }

    private function convert(int $year): int
    {
        $stmt = $this->pdo->prepare('SELECT id,storage_version,input_hash FROM nonprofit_tax_assessments WHERE supplier_id=? AND period_id=?');
        $stmt->execute([$this->supplier, $this->periods[$year]]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->container->get(J6LegacyAssessmentConversionService::class)->convert($this->supplier, $this->periods[$year], (int) $row['id'],
            $row['storage_version'], $row['input_hash'], self::EVIDENCE, $this->actor);
        return (int) $row['id'];
    }

    private function confirmDraft(J6DraftContext $context, ?string $previewHash = null): int
    {
        $previous = $this->head($context->periodId);
        return $this->container->get(J6AssessmentConfirmationService::class)->confirm($context,
            'prior-funding-' . ++$this->confirmations . '-' . $this->supplier, self::EVIDENCE,
            ($previous['status'] ?? null) === 'confirmed' ? $previous['id'] : null, $previewHash)->assessmentId;
    }

    /** @return array{id:int,status:string}|null poslední revize období */
    private function head(int $period): ?array
    {
        $head = $this->pdo->prepare('SELECT id,status FROM nonprofit_tax_assessments WHERE supplier_id=? AND period_id=? ORDER BY revision_no DESC LIMIT 1');
        $head->execute([$this->supplier, $period]);
        $row = $head->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['id' => (int) $row['id'], 'status' => $row['status']];
    }

    /** Potvrzení se volá i přímo, bez náhledu: ochrana zápisu nesmí záviset na tom, že ho náhled odmítl. */
    private function refusedInPreviewAndConfirmation(string $code, string $message, int $year, array $rows, array $links): void
    {
        $context = $this->draft($year, $rows, $links);
        $head = $this->head($context->periodId);
        $this->refused($code, $message, fn () => $this->container->get(J6AssessmentPreviewService::class)->prepare($context));
        $this->refused($code, $message, fn () => $this->confirmDraft($context));
        self::assertSame($head, $this->head($context->periodId), 'Odmítnuté potvrzení nesmí založit revizi.');
    }

    /**
     * Potvrzená revize s původním otiskem nad kořenem stránek (stav před #397): týž výpočet a zápis jako potvrzení,
     * jen snímek a hlavička výpočtu nesou původní otisk.
     */
    private function confirmWithOriginalHash(int $year, array $rows, string $rules = J6SourceRules::LATEST): int
    {
        $context = $this->draft($year, $rows);
        $manifests = $this->container->get(NonprofitTaxSnapshotManifestRepository::class);
        $hasher = $this->container->get(NonprofitTaxSnapshotHasher::class);
        $snapshot = $this->container->get(NonprofitTaxSnapshotMaterializer::class)->materializeCurrent($this->supplier, $context->periodId, $rules);
        // Koncept nese podklady podle téže verze pravidel jako revize, která z něj vznikne.
        $this->pdo->prepare('UPDATE nonprofit_tax_drafts SET source_manifest_id=?,source_input_hash=? WHERE supplier_id=? AND id=?')
            ->execute([$snapshot->id, $snapshot->inputHash, $this->supplier, $context->draftId]);
        $context = new J6DraftContext($this->supplier, $context->periodId, $context->draftId, $context->revision, $this->actor, $snapshot->inputHash);
        $findings = $manifests->manifest($this->supplier, $snapshot->id)['finding_count'];
        $header = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->header($this->supplier, $context->periodId, true, $rules);
        $original = $hasher->input($header, $hasher->header($header), $snapshot->rootHash, $snapshot->rowCount, $findings, $snapshot->chunkCount);
        self::assertNotSame($snapshot->inputHash, $original);
        $copy = $this->copyRows('nonprofit_tax_snapshot_manifests', 'id', $snapshot->id, ['input_hash' => $original]);
        $this->copyRows('nonprofit_tax_snapshot_manifest_chunks', 'manifest_id', $snapshot->id, ['manifest_id' => $copy]);
        $snapshot = $manifests->verify($this->supplier, $copy);
        self::assertSame($original, $snapshot->inputHash);

        $sink = new class ($this->container->get(J6ImmutableManifestSink::class), $original) implements J6CalculationSink {
            public function __construct(private readonly J6CalculationSink $sink, private readonly string $hash) {}
            public function begin(J6CalculationHeader $header): void
            {
                $this->sink->begin(new J6CalculationHeader($header->supplierId, $header->periodId, $header->ruleset, $header->sourceInputHash,
                    $header->decisionInputHash, $header->calculationInputHash, $header->sourceManifestId, $header->decisionManifestId,
                    $header->decisionHeader, $this->hash));
            }
            public function appendDecisionPage(array $rows): void { $this->sink->appendDecisionPage($rows); }
            public function appendResultPage(array $rows): void { $this->sink->appendResultPage($rows); }
            public function appendCoveragePage(array $rows): void { $this->sink->appendCoveragePage($rows); }
            public function appendFundingUsagePage(array $rows): void { $this->sink->appendFundingUsagePage($rows); }
            public function appendFundingReferencePage(array $rows): void { $this->sink->appendFundingReferencePage($rows); }
            public function appendFundingHistoryPage(array $rows): void { $this->sink->appendFundingHistoryPage($rows); }
            public function complete(array $summary): J6CalculationReceipt { return $this->sink->complete($summary); }
            public function abort(): void { $this->sink->abort(); }
        };
        $source = new HistoricJ6SourceProvider($manifests, $hasher, new J6ReadContext($this->supplier, $context->periodId,
            J6ReadMode::FROZEN_CURRENT, sourceManifestId: $snapshot->id, currentRead: true), $this->container->get(J6CurrentFundingEvidenceProvider::class));
        $calculation = $this->container->get(J6AuthoritativeCalculator::class)->calculate($source,
            new DraftJ6DecisionProvider($this->container->get(NonprofitTaxDraftRepository::class), $context), $sink);
        return $this->container->get(NonprofitTaxPagedAssessmentRepository::class)->appendConfirmed($this->supplier, $context->periodId, null,
            self::EVIDENCE, 'prior-original-' . $this->supplier, hash('sha256', 'prior-original'), self::HEADER,
            J6AssessmentGraphReceipt::fromCalculation($snapshot, $findings, $calculation), $this->actor)['id'];
    }

    /** Kopie řádků firmy s přepsanými sloupci; vrací id prvního nového řádku. @param array<string,int|string> $override */
    private function copyRows(string $table, string $key, int $id, array $override): int
    {
        $stmt = $this->pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=?
            AND extra NOT LIKE '%auto_increment%' AND generation_expression IS NULL ORDER BY ordinal_position");
        $stmt->execute([$table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $values = array_map(static fn (string $column): string => isset($override[$column]) ? '?' : $column, $columns);
        $bind = array_values(array_intersect_key($override, array_flip($columns)));
        self::assertCount(count($override), $bind);
        $this->pdo->prepare('INSERT INTO ' . $table . '(' . implode(',', $columns) . ') SELECT ' . implode(',', $values)
            . ' FROM ' . $table . ' WHERE supplier_id=? AND ' . $key . '=?')->execute([...$bind, $this->supplier, $id]);
        return (int) $this->pdo->lastInsertId();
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

    private function fingerprint(int $year): J6CurrentSourceFingerprint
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
