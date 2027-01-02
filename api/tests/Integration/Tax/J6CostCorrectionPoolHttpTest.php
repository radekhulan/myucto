<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\JointAllocationKeyRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter;
use MyInvoice\Service\Accounting\Allocation\JointAllocationPreviewService;
use MyInvoice\Service\Accounting\Allocation\JointAllocationService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PreviewCache;
use MyInvoice\Service\Tax\Nonprofit\J6FundingCapacity;
use MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tenant\TenantDomainContext;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Navázaný dobropis a storno ve fondu nákladů J6 přes HTTP až do potvrzení a přiznání (#402). */
final class J6CostCorrectionPoolHttpTest extends TestCase
{
    private const NOT_POOLED = 'nonprofit_tax_funding_native_credit_note';
    private const OVERCOVERED = 'nonprofit_funding_cost_overcovered';
    private const CEILING = 'Na fakturu nebo zápis tohoto nákladu je čerpáno víc';

    private NonprofitDppoDataProviderTest $fixture;
    private \Slim\App $app;
    private PDO $pdo;
    private int $supplier;
    private int $period;
    private int $next;
    private int $actor;
    private int $vendor;
    private int $currency;
    /** Zdroj dotace (řádek 602), ostatní výnosy jsou nájem. */
    private int $grant;
    private array $previewTokens = [];
    private ?int $allocationKey = null;
    /** @var array<int,int> uznatelná část nákladu, jinak je uznaný celý */
    private array $deductible = [];
    /** @var array<int,int> uznatelná část čerpání na částečně uznaný náklad */
    private array $overlap = [];
    /** @var list<int> fond výnosů se stornem výnosu, první člen je kotva */
    private array $revenuePool = [];

    protected function setUp(): void
    {
        $this->fixture = new NonprofitDppoDataProviderTest('testCanonicalJ6AndNativeStatementsUseTrueFiscalInterval');
        $this->invoke('setUp');
        $this->supplier = $this->property('supplier');
        $this->period = $this->property('period');
        $this->actor = $this->property('actor');
        $this->pdo = $this->property('pdo');
        $container = $this->property('container');
        $this->next = $container->get(AccountingPeriodRepository::class)->create($this->supplier, 2027, '2026-07-01', '2027-06-30');
        (new NonprofitLegalProfileService($this->property('db')))->confirm($this->supplier, $this->period, ['expected_revision' => 0,
            'idempotency_key' => 'legal', 'reason' => 'Synthetic review', 'profile' => ['kind' => 'narrow_vpp',
                'entity_type' => 'association', 'main_activity_nonbusiness' => true, 'legal_basis' => 'zdp_17a',
                'evidence' => 'Synthetic statutes']], $this->actor);
        $this->currency = (int) $this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare("INSERT INTO clients(supplier_id,company_name,street,city,zip,country_id,main_email,language,currency_default_id,is_customer,is_vendor)
            VALUES(?,'Synthetic vendor','Synthetic street','Synthetic city','10000',203,'vendor@example.test','cs',?,0,1)")->execute([$this->supplier, $this->currency]);
        $this->vendor = (int) $this->pdo->lastInsertId();
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $container);
        \MyInvoice\Routes::register($this->app);
        $this->app->add($container->get(CsrfMiddleware::class));
        $this->post('602', '1000.00');
        $this->grant = $this->post('602', '100.00');
    }

    protected function tearDown(): void
    {
        $cache = $this->property('container')->get(J6PreviewCache::class);
        // Starší náhledy uživatele cache odklidí sama (MAX_PER_SCOPE).
        foreach ($this->previewTokens as $token) if (is_dir($path = $cache->previewPath($token, false))) $cache->removeOwnedDirectory($path);
        $this->invoke('tearDown');
    }

    /** Příklady 3 a 4 návrhu: dotace 100, náklad 100, dobropis 30, ostatní zdanitelný výsledek 1 000. */
    #[DataProvider('examples')]
    public function testPooledCreditNoteReachesReturn(bool $linked, int $funded, int $base): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $linked ? $this->purchase($invoice) : null);

        [$status, $body] = $this->confirm([$cost => $funded], [[$cost, $credit]]);
        self::assertSame(200, $status, json_encode($body));
        [$status, $return] = $this->http('GET', '/api/tax-return/po/2026');
        self::assertSame(200, $status, json_encode($return));
        $lines = array_column($return['computed']['lines'], 'value', 'line');
        self::assertEquals([1030, $base], [$lines[10], $lines[200]]);
    }

    public static function examples(): array
    {
        return ['příklad 3, navázaný' => [true, 7000, 1000], 'příklad 4, navázaný' => [true, 6000, 990],
            'příklad 3, nenavázaný' => [false, 7000, 1000], 'příklad 4, nenavázaný' => [false, 6000, 990]];
    }

    /**
     * Dotace hradí letošní náklad 100 celý a vedle něj je oprava jiného nákladu (ostatní zdanitelný výsledek 1 000). Bez fondu
     * ji program odmítne, ve fondu jen z oprav vstoupí do základu svou uznatelnou částí.
     */
    #[DataProvider('correctionPools')]
    public function testCorrectionPoolReachesReturn(string $origin, int $amount, int $deductible, int $base, bool $linked): void
    {
        $cost = $this->post('518', '100.00');
        if ($origin === 'prior') $this->previousPeriod();
        $invoice = $this->purchase();
        if ($origin !== 'manual') $original = $this->post('518', '100.00', $origin === 'prior' ? '2025-06-01' : '2025-08-01', $invoice);
        $credit = $this->post('518', '-' . number_format($amount / 100, 2, '.', ''), source: $origin === 'manual' ? null : $this->purchase($invoice));
        $this->deductible = [$credit => -$deductible];

        [$status, $refused] = $this->confirm([$cost => 10000], refused: true);
        self::assertSame([422, 'nonprofit_tax_review_required', 'line:' . $credit], [$status, $refused['error']['code'], $refused['error']['source_id']]);
        self::assertStringContainsString('fond nákladů jen ze záporných řádků', $refused['error']['message']);

        $outcome = $this->confirm([$cost => 10000], [[$credit]]);
        $this->assertOutcome(null, $outcome);
        self::assertEquals($base, $this->base200());
        $listed = [['funding_unfunded_correction', 1, -$amount, [['source_id' => 'line:' . $credit, 'amount_cents' => -$amount]]]];
        self::assertSame($listed, $this->warnings($outcome));
        self::assertSame([[$this->documentLabel($credit), 'Synthetic corrected cost', '518', '2025-08-01', bcdiv((string) -$amount, '100', 2), bcdiv((string) -$deductible, '100', 2), 'Jen z oprav']], $this->documentRows($outcome[1]['assessment_id']));

        // Ve fondu hrazeného nákladu smí být jen oprava, která podle vazby nepatří jinému období. Kontroluje to už náhled.
        if ($origin === 'prior') {
            [$status, $refused] = $this->confirm([$cost => 1], [[$cost, $credit]], refused: true);
            self::assertSame([422, 'nonprofit_tax_review_required', 'line:' . $credit], [$status, $refused['error']['code'], $refused['error']['source_id']]);
            self::assertStringContainsString('k nákladu z jiného období', $refused['error']['message']);
        }

        // Fond s nehrazeným nákladem dá týž základ a vypíše opravu, jen když ji k původnímu nákladu nic neváže.
        $other = $origin === 'current' ? $original : $this->post('518', '50.00');
        $outcome = $this->confirm([$cost => 10000], [[$other, $credit]]);
        $this->assertOutcome(null, $outcome);
        self::assertEquals($base - ($origin === 'current' ? 0 : 50), $this->base200());
        self::assertSame($linked ? [] : $listed, $this->warnings($outcome));
        self::assertSame($linked ? [] : ['S nákladem bez čerpání'], array_column($this->documentRows($outcome[1]['assessment_id']), 6));
    }

    public static function correctionPools(): array
    {
        return ['1: loni uznaný' => ['prior', 3000, 3000, 1030, true], '2 a 5: loni neuznaný nebo z dotace' => ['prior', 3000, 0, 1000, true],
            '6: loni zčásti z dotace' => ['prior', 2000, 800, 1008, true], '4b: letošní nehrazený' => ['current', 3000, 3000, 930, true],
            '8 a 9: bez vazby' => ['manual', 3000, 3000, 1030, false]];
    }

    /** Příklad 10: fond oprav nechá čerpat na částečně uznaný náklad celých 70 a oprava loňského nákladu zvýší základ. */
    public function testCorrectionPoolKeepsDrawdownOfPartlyDeductibleCost(): void
    {
        $cost = $this->post('518', '100.00');
        $credit = $this->post('518', '-30.00');
        $this->deductible = [$cost => 6000];
        $this->overlap = [$cost => 5000];
        $this->assertOutcome(null, $this->confirm([$cost => 7000], [[$credit]]));
        self::assertEquals(1020, $this->base200());
    }

    /** Příklad 12d: oprava bez vazby patřící k hrazenému nákladu. Program to nepozná, náhled i doklad ji proto musí vypsat. */
    public function testUnlinkedCorrectionOfFundedCostIsListed(): void
    {
        $this->grant = $this->post('602', '500.00');
        $this->post('602', '-100.00');
        $cost = $this->post('518', '1000.00');
        $credit = $this->post('518', '-500.00');
        $this->deductible = [$cost => 60000, $credit => -30000];
        $this->overlap = [$cost => 0];
        $outcome = $this->confirm([$cost => 40000], [[$credit]]);
        $this->assertOutcome(null, $outcome);
        // Zdanitelné výnosy 1 000 + 100 − 100.
        self::assertEquals(700, $this->base200());
        self::assertSame([['funding_unfunded_correction', 1, -50000, [['source_id' => 'line:' . $credit, 'amount_cents' => -50000]]]], array_slice($this->warnings($outcome), 1));
        self::assertCount(1, $this->documentRows($outcome[1]['assessment_id']));
    }

    /** Příklad 4c: oprava, kterou vazba prokazuje u hrazeného nákladu, do fondu oprav nepatří. */
    public function testLinkedCorrectionOfFundedCostIsRefusedInCorrectionPool(): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $outcome = $this->confirm([$cost => 7000], [[$credit]]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        self::assertSame(['line:' . $cost, ['line:' . $credit]], [$outcome[1]['error']['source_id'], $outcome[1]['error']['missing_source_ids']]);
        $this->assertOutcome(null, $this->confirm([$cost => 7000], [[$cost, $credit]]));
    }

    /**
     * Původní náklad je z 20 krytý přímo ve svém zápisu (648). Dobropis s více řádky proto nepatří do fondu jen z oprav ani do fondu
     * s cizím nehrazeným nákladem; hláška vyjmenuje všechny jeho řádky.
     */
    public function testLinkedCorrectionOfDirectlyCoveredCostIsRefusedOutsideItsPool(): void
    {
        $this->account('648', 'revenue');
        $invoice = $this->purchase();
        $credits = $this->postLines([['518', '-20.00'], ['518', '-10.00']], source: $this->purchase($invoice));
        [$covered] = $this->postLines([['518', '100.00'], ['648', '20.00']], source: $invoice);
        [$cost, $foreign] = [$this->post('518', '100.00'), $this->post('518', '60.00')];
        foreach ([$credits, [$foreign, ...$credits]] as $pool) {
            $outcome = $this->confirm([$cost => 10000], [$pool]);
            $this->assertOutcome(self::NOT_POOLED, $outcome);
            self::assertSame(['line:' . $covered, array_map(static fn (int $id): string => 'line:' . $id, $credits)],
                [$outcome[1]['error']['source_id'], $outcome[1]['error']['missing_source_ids']]);
        }
        $this->assertOutcome(null, $this->confirm([$cost => 10000], [[$covered, ...$credits]]));
    }

    /**
     * Dobropis přímo krytého nákladu v jiné činnosti do fondu k němu nejde a zrušit krytí v posouzení také ne: hláška poradí sjednotit činnost. Má-li
     * faktura v činnosti dobropisu vlastní náklad, patří dobropis k němu a fond jen z oprav projde.
     */
    public function testCorrectionOfDirectlyCoveredCostInOtherActivity(): void
    {
        $this->account('648', 'revenue');
        $second = $this->activityKind('ACT2');
        $settled = [];
        foreach ([false, true] as $own) {
            $invoice = $this->purchase();
            [$credit] = $this->postLines([['518', '-30.00', ['kind' => $second]]], source: $this->purchase($invoice));
            [$covered] = $this->postLines([['518', '100.00'], ['648', '20.00']], source: $invoice);
            // Přímé krytí platí pro celý zápis, vlastní náklad je proto v jiném zápisu téže faktury.
            if ($own) $this->adopt($invoice, ...$this->postLines([['518', '40.00', ['kind' => $second]]]));
            $cost = $this->post('518', '100.00');
            $outcome = $this->confirm([$cost => 10000], [...$settled, [$credit]], [$second]);
            $this->assertOutcome($own ? null : self::NOT_POOLED, $outcome);
            if ($own) continue;
            self::assertSame('line:' . $covered, $outcome[1]['error']['source_id']);
            self::assertStringContainsString('Sjednoťte v účetnictví jejich druh činnosti', $outcome[1]['error']['message']);
            // Po sjednocení činnosti projde společný fond.
            $this->pdo->prepare("UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE line_id=? AND dimension_value_id=?")->execute([$this->property('kind'), $credit, $second]);
            $this->assertOutcome(null, $this->confirm([$cost => 10000], $settled = [[$covered, $credit]], [$second]));
        }
    }

    /**
     * Faktura přeúčtovaná nebo společnou alokací rozdělená do jiných činností už v činnosti dobropisu platný náklad nemá: dobropis patří k hrazenému
     * nákladu a fond jen z oprav ho odmítne. Storno zápisu patří k řádku, který ruší, i když se s ním v podkladech nevyruší.
     */
    #[DataProvider('movedDocuments')]
    public function testCreditNoteStaysInActivityThatDocumentLeft(string $case, ?string $error): void
    {
        $this->account('648', 'revenue');
        [$second, $third] = [$this->activityKind('ACT2'), $this->activityKind('ACT3')];
        $invoice = $this->purchase();
        $last = in_array($case, ['rest30earlier', 'earlierNote', 'earlierNoteElsewhere', 'earlierDiscount', 'earlierRestored', 'earlierPart'], true);
        if ($last) $this->property('container')->get(AccountingPeriodRepository::class)->create($this->supplier, 2025, '2024-07-01', '2025-06-30');
        $old = $this->post('518', $case === 'earlierDiscount' ? '-30.00' : '100.00', $last ? '2025-06-01' : '2025-08-01');
        $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE line_id=? AND dimension_value_id=?')->execute([$case === 'earlierNoteElsewhere' ? $this->property('kind') : $second, $old, $this->property('kind')]);
        $this->adopt($invoice, $old);
        $own = [];
        if (str_starts_with($case, 'rest')) $this->adopt($invoice, $this->postLines([['518', $case === 'rest29' ? '29.99' : '30.00', ['kind' => $second]]])[0]);
        if ($case === 'allocated') $this->allocate($old, '2025-09-01', $third);
        elseif ($case === 'earlierRestored') $this->reverse($this->reverse($old, '2025-06-10'), '2025-08-01');
        elseif (!in_array($case, ['untouched', 'earlierPart'], true)) $own[] = $this->reverse($old, '2025-08-01', $case === 'storno' ? 'exempt' : null);
        if (str_starts_with($case, 'earlierNote')) {
            [$oldNote] = $this->postLines([['518', '-30.00', ['kind' => $second]]], '2025-06-10');
            $this->adopt($this->purchase($invoice), $oldNote);
            $this->reverse($oldNote, '2025-08-01');
        }
        if ($case !== 'storno') $own = [...$last && $case !== 'earlierDiscount' ? $own : [], $this->postLines([['518', '-30.00', ['kind' => $second]]], source: $this->purchase($invoice))[0]];
        [$covered] = $this->postLines([['518', '100.00'], ['648', '20.00']]);
        $this->adopt($invoice, $covered);
        $cost = $this->post('518', '100.00');
        $outcome = $this->confirm([$cost => 10000], $case === 'earlierNoteElsewhere' ? array_chunk($own, 1) : [$own], [$second, $third]);
        $this->assertOutcome($error, $outcome);
        if ($error !== null) self::assertSame(['line:' . $covered, ['line:' . array_last($own)]], [$outcome[1]['error']['source_id'], $outcome[1]['error']['missing_source_ids']]);
    }

    public static function movedDocuments(): iterable
    {
        yield 'řádek v činnosti dobropisu platí' => ['untouched', null];
        yield 'řádek stornovaný a zaúčtovaný jinde' => ['reversed', self::NOT_POOLED];
        yield 'řádek převzatý společnou alokací' => ['allocated', self::NOT_POOLED];
        yield 'zbylý náklad na dobropis stačí' => ['rest30', null];
        yield 'loňský zápis stornovaný letos zbylý náklad nesnižuje' => ['rest30earlier', null];
        yield 'loňský dobropis stornovaný letos náklad nezvyšuje' => ['earlierNote', self::NOT_POOLED];
        yield 'loňský dobropis v jiné činnosti než loňská faktura' => ['earlierNoteElsewhere', self::NOT_POOLED];
        yield 'loňská sleva stornovaná letos náklad nezvyšuje' => ['earlierDiscount', self::NOT_POOLED];
        yield 'loňský náklad letos obnovený není letošní' => ['earlierRestored', self::NOT_POOLED];
        yield 'loňský řádek dobropis neprokazuje, vazba vede na celou fakturu' => ['earlierPart', self::NOT_POOLED];
        yield 'zbylý náklad je menší než dobropis' => ['rest29', self::NOT_POOLED];
        yield 'storno patří k řádku, který ruší' => ['storno', null];
    }

    /** Náklad krytý už v zápisu nad částku po dobropisu: fond odmítne i s cizím nákladem a pošle tam, kde krytí vzniklo. */
    public function testDirectCoverageAboveCorrectedCostPointsToItsOrigin(): void
    {
        $this->account('648', 'revenue');
        $invoice = $this->purchase();
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        [$covered] = $this->postLines([['518', '100.00'], ['648', '100.00']], source: $invoice);
        $cost = $this->post('518', '100.00');
        $foreign = $this->post('518', '100.00');
        foreach ([[$covered, $credit], [$covered, $credit, $foreign]] as $pool) {
            $outcome = $this->confirm([$cost => 10000], [$pool]);
            $this->assertOutcome('nonprofit_funding_cost_overcovered', $outcome);
            self::assertStringContainsString('nebo krytí tam, kde vzniklo', $outcome[1]['error']['message']);
            self::assertSame('line:' . $covered, $outcome[1]['error']['source_id']);
        }
    }

    /** Seznam se prochází před potvrzením, proto ho náhled nezkracuje. Řádky téhož zápisu doklad rozliší číslem řádku. */
    public function testPreviewListsEveryCorrectionOfThePool(): void
    {
        $cost = $this->post('518', '100.00');
        $credits = $this->postLines(array_fill(0, 25, ['518', '-1.00']));
        $outcome = $this->confirm([$cost => 10000], [$credits]);
        $this->assertOutcome(null, $outcome);
        self::assertSame([25, 25], [$outcome[2]['warnings'][0]['count'], count($outcome[2]['warnings'][0]['rows'])]);
        $labels = array_column($this->documentRows($outcome[1]['assessment_id']), 0);
        self::assertCount(25, array_unique($labels));
        self::assertStringContainsString(' · řádek ', $labels[0]);
    }

    /** Fond oprav jedné činnosti pojme libovolně řádků z více účtů; každá činnost má svůj. */
    public function testCorrectionPoolHoldsOneActivity(): void
    {
        $second = $this->activityKind('ACT2');
        $this->account('501', 'expense');
        $cost = $this->post('518', '100.00');
        [$first, $material] = [$this->post('518', '-30.00'), $this->post('501', '-20.00')];
        [$other] = $this->postLines([['518', '-10.00', ['kind' => $second]]]);

        [$status, $refused] = $this->confirm([$cost => 10000], [[$first, $material, $other]], [$second], refused: true);
        self::assertSame([422, 'nonprofit_tax_review_required'], [$status, $refused['error']['code']]);
        $outcome = $this->confirm([$cost => 10000], [[$first, $material], [$other]], [$second]);
        $this->assertOutcome(null, $outcome);
        self::assertEquals(1060, $this->base200());
        self::assertSame([['501', 1, -2000], ['518', 2, -4000]], array_map(static fn (array $w): array => [$w['account_code'], $w['count'], $w['amount_cents']], $outcome[2]['warnings']));
    }

    /** Záporná kotva je přípustná jen ve fondu samých oprav nákladů a čerpat na něj nejde. */
    public function testNegativeAnchorNeedsPoolOfCorrectionsOnly(): void
    {
        $cost = $this->post('518', '100.00');
        $credit = $this->post('518', '-30.00');
        $other = $this->post('518', '50.00');
        [$status, $refused] = $this->confirm([$cost => 7000], [[$credit, $other]], refused: true);
        self::assertSame([422, 'nonprofit_tax_review_required'], [$status, $refused['error']['code']]);
        self::assertStringContainsString('jednoznačný původní kladný řádek', $refused['error']['message']);

        [$status, $refused] = $this->confirm([$cost => 7000, $credit => 1000], [[$credit]], refused: true);
        self::assertSame(422, $status);
        self::assertStringContainsString('kladný doložený příjem a náklad', $refused['error']['message']);

        $refund = $this->post('602', '-10.00');
        $this->revenuePool = [$refund];
        [$status, $refused] = $this->confirm([$cost => 7000], [[$credit]], refused: true);
        self::assertSame([422, 'nonprofit_tax_review_required'], [$status, $refused['error']['code']]);
        self::assertStringContainsString('jednoznačný původní kladný řádek', $refused['error']['message']);
        // Vrácený výnos mimo fond dál odkazuje na fond s původním řádkem, fond oprav se ho netýká.
        $this->revenuePool = [];
        $this->grant = $refund;
        [$status, $refused] = $this->confirm([], [[$credit]], refused: true);
        self::assertSame([422, 'line:' . $refund], [$status, $refused['error']['source_id']]);
        self::assertStringContainsString('Přidejte vratku do fondu s původním řádkem', $refused['error']['message']);
    }

    /** Bez čerpání posouzení o opravách nic netvrdí, náhled ani doklad je nevypisují. */
    public function testCorrectionPoolWithoutDrawdownIsNotListed(): void
    {
        $credit = $this->post('518', '-30.00');
        $outcome = $this->confirm([], [[$credit]]);
        $this->assertOutcome(null, $outcome);
        self::assertSame([[], []], [$this->warnings($outcome), $this->documentRows($outcome[1]['assessment_id'])]);
    }

    private function base200(): float
    {
        [$status, $return] = $this->http('GET', '/api/tax-return/po/2026');
        self::assertSame(200, $status, json_encode($return, JSON_UNESCAPED_UNICODE));
        return (float) array_column($return['computed']['lines'], 'value', 'line')[200];
    }

    private function warnings(array $outcome): array
    {
        return array_map(static fn (array $w): array => [$w['code'], $w['count'], $w['amount_cents'], $w['rows']], $outcome[2]['warnings']);
    }

    /** Doklad řádku tak, jak ho uvidí uživatel: číslo dokladu, partner a popis zápisu, nikdy interní klíč řádku. */
    private function documentLabel(int $line): string
    {
        $row = $this->property('container')->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourcePageContext::class)->forLines($this->supplier, ['line:' . $line])['line:' . $line];
        self::assertSame('Synthetic entry', $row['description']);
        $number = $this->pdo->query('SELECT line_no FROM journal_entry_lines WHERE id=' . $line)->fetchColumn();
        return implode(' · ', array_filter([$row['document_no'], $row['partner'], $row['description'], 'řádek ' . $number]));
    }

    /** Výpis oprav v dokladu posouzení (bez poznámky), jak ho dostane PDF i XLSX. */
    private function documentRows(int $assessment): array
    {
        $container = $this->property('container');
        $payload = $container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentReadService::class)->documentSummary($this->supplier, $this->period, $assessment);
        $tables = $container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDocumentRenderer::class)->tables($payload);
        return array_map(static fn (array $row): array => array_slice($row, 0, 7), $tables['Opravy bez čerpání'][1] ?? []);
    }

    /** Čistý fond 170 s cizím nákladem 100 nesmí na fakturu pustit víc než 70. */
    #[DataProvider('ceilings')]
    public function testForeignCostInPoolDoesNotRaiseInvoiceCeiling(int $invoiceFunded, int $foreignFunded, ?string $error): void
    {
        $this->grant = $this->post('602', '500.00');
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $foreign = $this->post('518', '100.00');

        $outcome = $this->confirm(array_filter([$cost => $invoiceFunded, $foreign => $foreignFunded]), [[$cost, $credit, $foreign]]);
        $this->assertOutcome($error, $outcome);
        if ($error === null) return;
        self::assertSame('line:' . $cost, $outcome[1]['error']['source_id']);
        self::assertStringContainsString('Na fakturu nebo zápis tohoto nákladu', $outcome[1]['error']['message']);
    }

    public static function ceilings(): array
    {
        return ['právě strop' => [7000, 0, null], 'strop a celý cizí náklad' => [7000, 10000, null],
            'nad strop' => [7001, 0, self::OVERCOVERED], 'celá faktura' => [10000, 0, self::OVERCOVERED]];
    }

    /** Řádky jedné faktury ve dvou fondech: strop platí na fakturu dohromady, dobropis musí být ve fondu každého z nich. */
    public function testInvoiceSplitBetweenPoolsNeedsWholeCreditNoteInEach(): void
    {
        $invoice = $this->purchase();
        [$first, $second] = $this->postLines([['518', '60.00'], ['518', '40.00']], source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));

        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$second => 4000], [[$first, $credit]]));
        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$first => 6000, $second => 1001], [[$first, $second, $credit, $this->post('518', '50.00')]]));
        $this->assertOutcome(null, $this->confirm([$first => 6000, $second => 1000], [[$first, $second, $credit]]));
    }

    /** Dobropis mimo fond původního nákladu dál potvrdit nejde. */
    public function testCreditNoteOutsidePoolStaysBlocked(): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $other = $this->post('518', '50.00');

        $outcome = $this->confirm([$cost => 7000], [[$other, $credit]]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        // Hláška jmenuje náklad, chybějící řádek opravy s jejich doklady a nápravu.
        $error = $outcome[1]['error'];
        self::assertSame(['line:' . $cost, ['line:' . $credit]], [$error['source_id'], $error['missing_source_ids']]);
        self::assertSame([$this->entryOf($cost), $this->entryOf($credit)], [$error['lines']['line:' . $cost]['entry_id'], $error['lines']['line:' . $credit]['entry_id']]);
        self::assertStringContainsString('přidejte do něj všechny nákladové řádky dobropisu', $error['message']);
        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$other => 1000], [[$cost], [$other, $credit]]));
    }

    /** Druhý dobropis téže faktury ve fondu chybí. */
    public function testEveryCreditNoteOfInvoiceMustBePooled(): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $first = $this->post('518', '-10.00', source: $this->purchase($invoice));
        $second = $this->post('518', '-20.00', source: $this->purchase($invoice));
        $other = $this->post('518', '50.00');

        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$cost => 7000], [[$cost, $first], [$other, $second]]));
        $this->assertOutcome(null, $this->confirm([$cost => 7000], [[$cost, $first, $second]]));
    }

    /** Faktura s více činnostmi: dobropis se do jednoho fondu celý nevejde, zůstává do F22b zablokovaná. */
    public function testInvoiceAcrossActivitiesStaysBlocked(): void
    {
        $second = $this->activityKind('ACT2');
        $invoice = $this->purchase();
        [$cost, $otherCost] = $this->postLines([['518', '100.00'], ['518', '50.00', ['kind' => $second]]], source: $invoice);
        [$credit, $otherCredit] = $this->postLines([['518', '-30.00'], ['518', '-10.00', ['kind' => $second]]], source: $this->purchase($invoice));

        $outcome = $this->confirm([$cost => 7000], [[$cost, $credit], [$otherCost, $otherCredit]], [$second]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        self::assertStringContainsString('ve více činnostech', $outcome[1]['error']['message']);
    }

    /** Na fakturu s více činnostmi se nečerpá: její dobropis nesmí zablokovat financování jiného nákladu. */
    public function testUnfundedInvoiceAcrossActivitiesDoesNotBlockForeignCost(): void
    {
        $second = $this->activityKind('ACT2');
        $invoice = $this->purchase();
        [$cost, $otherCost] = $this->postLines([['518', '100.00'], ['518', '50.00', ['kind' => $second]]], source: $invoice);
        [$credit, $otherCredit] = $this->postLines([['518', '-30.00'], ['518', '-10.00', ['kind' => $second]]], source: $this->purchase($invoice));
        $foreign = $this->post('518', '100.00');
        $pools = [[$cost, $credit], [$otherCost, $otherCredit]];

        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$foreign => 5000, $otherCost => 1000], $pools, [$second]));
        $this->assertOutcome(null, $this->confirm([$foreign => 5000], $pools, [$second]));
    }

    /** Storno s jiným členěním se v J6 s originálem nevyruší: projde s originálem ve fondu a na originál nejde čerpat. */
    public function testReversalInPoolWithOriginal(): void
    {
        $cost = $this->post('518', '100.00');
        $storno = $this->reverse($cost, '2025-09-01', 'exempt');
        $replacement = $this->post('518', '100.00');
        $other = $this->post('518', '50.00');

        $this->assertReversed($cost, $this->confirm([$cost => 5000], [[$cost, $storno, $replacement]]));
        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$other => 1000], [[$cost], [$replacement, $other, $storno]]));
        $this->assertOutcome(null, $this->confirm([$replacement => 10000], [[$replacement, $cost, $storno]]));
    }

    /** Storno zápisu faktury a její nové zaúčtování: financovat jde jen nový zápis. */
    public function testRepostedInvoiceFundsOnlyNewEntry(): void
    {
        $this->grant = $this->post('602', '500.00');
        $invoice = $this->purchase();
        $first = $this->post('518', '100.00', source: $invoice);
        $storno = $this->reverse($first, '2025-09-01', 'exempt');
        $second = $this->post('518', '80.00', source: $invoice);
        $foreign = $this->post('518', '100.00');

        // Čerpání na stornovaný zápis by ostatní moduly u nového zápisu neviděly a faktura by šla krýt dvakrát.
        $this->assertReversed($first, $this->confirm([$first => 8000], [[$first, $storno, $foreign]]));
        $this->assertOutcome(null, $this->confirm([$second => 8000, $foreign => 10000], [[$second, $first, $storno, $foreign]]));
    }

    /** Oprava zaúčtovaná až v dalším roce: původní rok jde odvolat a potvrdit znovu, náhled na ni upozorní. */
    #[DataProvider('corrections')]
    public function testLaterCorrectionAllowsReconfirmation(string $case): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $first = $this->confirm([$cost => 10000]);
        $this->assertOutcome(null, $first);
        self::assertSame([], $first[2]['warnings']);
        [$status, $body] = $this->http('POST', $this->base() . '/assessments/' . $first[1]['assessment_id'] . '/withdraw',
            ['reason' => 'Synthetic withdrawal', 'idempotency_key' => 'withdraw-' . $case]);
        self::assertSame(200, $status, json_encode($body));

        $later = match ($case) {
            'credit' => [$this->post('518', '-30.00', '2026-08-01', $this->purchase($invoice)), -3000],
            'storno' => [$this->reverse($cost, '2026-08-01'), -10000],
            'detached' => [$this->reverse($cost, '2026-08-01'), -10000],
        };
        if ($case === 'detached') $this->property('container')->get(JournalEntryRepository::class)->detachSource($this->entryOf($cost), $this->supplier);

        $second = $this->confirm([$cost => 10000]);
        $this->assertOutcome(null, $second);
        self::assertSame([['code' => 'funding_later_correction', 'account_code' => '518', 'count' => 1, 'amount_cents' => $later[1],
            'rows' => [['source_id' => 'line:' . $later[0], 'amount_cents' => $later[1]]]]], $second[2]['warnings']);
        self::assertArrayHasKey('line:' . $later[0], $second[2]['lines']);
    }

    public static function corrections(): array
    {
        return ['dobropis' => ['credit'], 'storno' => ['storno'], 'storno a odpojení dokladu' => ['detached']];
    }

    /** O období rozhoduje datum opravy: dobropis stornovaný až v dalším roce strop původního roku snižuje. */
    public function testCreditNoteReversedLaterStillLowersCeiling(): void
    {
        $this->grant = $this->post('602', '500.00');
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $this->reverse($credit, '2026-08-01');
        $this->property('container')->get(JournalEntryRepository::class)->detachSource($this->entryOf($credit), $this->supplier);
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$cost => 10000], [[$cost, $credit, $foreign]]));
        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$cost => 7000], [[$foreign, $credit]]));
        $this->assertOutcome(null, $this->confirm([$cost => 7000], [[$cost, $credit, $foreign]]));
    }

    /** Přímé krytí nákladu ve vlastním zápisu se do stropu faktury počítá. */
    public function testDirectCoverageCountsTowardInvoiceCeiling(): void
    {
        $this->account('648', 'revenue');
        $invoice = $this->purchase();
        // Dobropis k už přímo krytému nákladu zaúčtovat nejde, opačné pořadí ano.
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        [$cost] = $this->postLines([['518', '100.00'], ['648', '20.00']], source: $invoice);
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$cost => 5001], [[$cost, $credit, $foreign]]));
        $this->assertOutcome(null, $this->confirm([$cost => 5000], [[$cost, $credit, $foreign]]));
    }

    /** Oprava faktury z uzavřeného roku: storno loňského zápisu nesnižuje, kolik jde čerpat na letošní nový zápis. */
    public function testReversalOfEarlierYearDoesNotLowerCeilingOfNewPosting(): void
    {
        $this->property('container')->get(AccountingPeriodRepository::class)->create($this->supplier, 2025, '2024-07-01', '2025-06-30');
        $invoice = $this->purchase();
        $first = $this->post('518', '100.00', '2025-06-01', $invoice);
        $storno = $this->reverse($first, '2025-09-01');
        $this->property('container')->get(JournalEntryRepository::class)->detachSource($this->entryOf($first), $this->supplier);
        // Loňský dobropis do letošního fondu dát nejde, fakturu ale dál snižuje: 100 − 30 − 100 + 80 = 50.
        $this->post('518', '-30.00', '2025-06-10', $this->purchase($invoice));
        $second = $this->post('518', '80.00', source: $invoice);
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$second => 5001], [[$second, $foreign], [$storno]]));
        $this->assertOutcome(null, $this->confirm([$second => 5000], [[$second, $foreign], [$storno]]));
    }

    /** Storno jedné dvojice jednoduchého zápisu: totéž pravidlo pro dvojici, ostatní dvojice zápisu jde financovat samostatně. */
    public function testReversedPairFollowsSameRule(): void
    {
        [$first, $second] = $this->postLines([['518', '100.00'], ['518', '40.00']]);
        $entry = $this->entryOf($first);
        $this->pdo->exec("UPDATE journal_entry_lines SET pair_no=(line_no-(SELECT MIN(f.line_no) FROM journal_entry_lines f WHERE f.entry_id={$entry})) DIV 2+1 WHERE entry_id={$entry}");
        $correction = $this->property('container')->get(PostingService::class)->reversePairs($this->supplier, $entry, [1],
            ['entry_date' => '2025-09-01', 'posted_by' => $this->actor, 'user_id' => $this->actor]);
        $storno = $this->stornoLine($correction, 'exempt');
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$first => 1000], [[$foreign, $storno]]));
        $this->assertReversed($first, $this->confirm([$first => 4000], [[$first, $storno, $foreign]]));
        $this->assertOutcome(null, $this->confirm([$second => 4000], [[$first, $storno]]));
    }

    /** Přeúčtovaná dvojice: financovat jde nová dvojice opravného zápisu, zrušená ne. */
    public function testReplacementPairFundsOnlyNewPair(): void
    {
        [$first, $second] = $this->postLines([['518', '100.00'], ['518', '40.00']]);
        $entry = $this->entryOf($first);
        $this->pdo->exec("UPDATE journal_entry_lines SET pair_no=(line_no-(SELECT MIN(f.line_no) FROM journal_entry_lines f WHERE f.entry_id={$entry})) DIV 2+1 WHERE entry_id={$entry}");
        $correction = $this->property('container')->get(PostingService::class)->reversePairs($this->supplier, $entry, [1],
            ['entry_date' => '2025-09-01', 'posted_by' => $this->actor, 'user_id' => $this->actor], ['debit_account_code' => '518', 'credit_account_code' => '221']);
        $this->copyDimensions($first, $correction);
        $lines = $this->pdo->query("SELECT l.id, l.side FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id
            WHERE l.entry_id={$correction} AND a.account_code='518' ORDER BY l.side='credit' DESC, l.id")->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(['credit', 'debit'], array_column($lines, 'side'));
        [$mirror, $replacement] = array_map('intval', array_column($lines, 'id'));
        $axis = $this->property('catalog')['tax_regime'];
        $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE line_id=? AND dimension_type_id=?')->execute([$axis['values']['exempt'], $mirror, $axis['id']]);
        $foreign = $this->post('518', '100.00');
        $this->grant = $this->post('602', '500.00');

        $this->assertReversed($first, $this->confirm([$first => 1, $replacement => 9999, $second => 4000], [[$first, $mirror, $replacement, $second, $foreign]]));
        $this->assertOutcome(null, $this->confirm([$replacement => 10000, $second => 4000], [[$first, $mirror, $replacement, $second, $foreign]]));
    }

    /** Upozornění patří financovanému nákladu: storno jiné dvojice téhož zápisu z dalšího roku náhled nehlásí. */
    public function testLaterReversalOfOtherPairIsNotReported(): void
    {
        [$first, $second] = $this->postLines([['518', '100.00'], ['518', '40.00']]);
        $entry = $this->entryOf($first);
        $this->pdo->exec("UPDATE journal_entry_lines SET pair_no=(line_no-(SELECT MIN(f.line_no) FROM journal_entry_lines f WHERE f.entry_id={$entry})) DIV 2+1 WHERE entry_id={$entry}");
        $this->property('container')->get(PostingService::class)->reversePairs($this->supplier, $entry, [1],
            ['entry_date' => '2026-08-01', 'posted_by' => $this->actor, 'user_id' => $this->actor]);

        self::assertSame([], $this->confirm([$second => 4000])[2]['warnings']);
        $warnings = $this->confirm([$first => 1000])[2]['warnings'];
        self::assertSame([['funding_later_correction', 1, -10000]], array_map(static fn (array $w): array => [$w['code'], $w['count'], $w['amount_cents']], $warnings));
    }

    /** Dobropis bez nákladového řádku do fondu dát nejde, faktura proto zůstává zablokovaná. */
    public function testCreditNoteWithoutCostRowStaysBlocked(): void
    {
        $this->account('648', 'revenue');
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $this->post('648', '30.00', source: $this->purchase($invoice));

        $outcome = $this->confirm([$cost => 7000]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        self::assertStringContainsString('není zaúčtovaný na nákladový účet', $outcome[1]['error']['message']);
    }

    public function testCreditNoteRepostedAwayFromCostStaysBlocked(): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $note = $this->purchase($invoice);
        $old = $this->post('518', '-30.00', source: $note);
        $this->reverse($old, '2025-09-01');
        $this->property('container')->get(JournalEntryRepository::class)->detachSource($this->entryOf($old), $this->supplier);
        $this->post('602', '30.00', '2025-09-02', $note);

        $outcome = $this->confirm([$cost => 10000]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        self::assertStringContainsString('není zaúčtovaný na nákladový účet', $outcome[1]['error']['message']);
    }

    #[DataProvider('invalidAdoptedDocuments')]
    public function testAdoptedDocumentUsesSameEligibilityAsDirectPosting(string $kind, string $reason): void
    {
        $document = $this->purchase();
        $this->pdo->prepare('UPDATE purchase_invoices SET document_kind=? WHERE id=?')->execute([$kind, $document]);
        $line = $this->post('518', '10.00');
        $this->adopt($document, $line);
        $outcome = $this->confirm([$line => 1000]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        self::assertStringContainsString($reason, $outcome[1]['error']['message']);
    }

    public static function invalidAdoptedDocuments(): array
    {
        return [['advance', 'jiného druhu dokladu'], ['credit_note', 'bez vazby na fakturu']];
    }

    /** Kladný řádek dobropisu bez vazby a dokladu jiného druhu: hláška řekne pravý důvod. */
    public function testCostOfOtherDocumentStaysBlockedWithItsReason(): void
    {
        $unlinked = $this->post('518', '10.00', source: $this->purchase($this->purchase()));
        $this->pdo->exec('UPDATE purchase_invoices p JOIN journal_entries e ON e.source_type=\'purchase_invoice\' AND e.source_id=p.id
            SET p.parent_purchase_invoice_id=NULL WHERE e.id=' . $this->entryOf($unlinked));
        $advance = $this->purchase();
        $this->pdo->exec("UPDATE purchase_invoices SET document_kind='advance' WHERE id={$advance}");
        $other = $this->post('518', '10.00', source: $advance);

        foreach ([[$unlinked, 'bez vazby na fakturu'], [$other, 'jiného druhu dokladu']] as [$cost, $reason]) {
            $outcome = $this->confirm([$cost => 1000]);
            $this->assertOutcome(self::NOT_POOLED, $outcome);
            self::assertStringContainsString($reason, $outcome[1]['error']['message']);
            self::assertSame('line:' . $cost, $outcome[1]['error']['source_id']);
        }
    }

    /** Dobropis zrušený ještě v témže období strop nesnižuje, i když se storno liší členěním a v J6 zůstává. */
    public function testCreditNoteReversedInSamePeriodDoesNotCount(): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $storno = $this->reverse($credit, '2025-09-01', 'exempt');
        $foreign = $this->post('518', '50.00');

        $this->assertOutcome(null, $this->confirm([$cost => 10000], [[$foreign, $credit, $storno]]));
    }

    /** Kladný řádek navázaného dobropisu jde financovat jen ve fondu s fakturou a do jejího stropu. */
    public function testPositiveRowOfCreditNoteNeedsItsInvoice(): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        [$credit, $fee] = $this->postLines([['518', '-30.00'], ['518', '1.00']], source: $this->purchase($invoice));
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$fee => 100], [[$foreign, $credit, $fee]]));
        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$cost => 7001, $fee => 100], [[$cost, $credit, $fee, $foreign]]));
        $this->assertOutcome(null, $this->confirm([$cost => 7000, $fee => 100], [[$cost, $credit, $fee, $foreign]]));
    }

    /** Kladný řádek letošního dobropisu k loňské faktuře: do fondu není co přidat a hláška to řekne. */
    public function testPositiveRowOfCreditNoteToEarlierInvoiceExplainsItself(): void
    {
        $this->property('container')->get(AccountingPeriodRepository::class)->create($this->supplier, 2025, '2024-07-01', '2025-06-30');
        $invoice = $this->purchase();
        $this->post('518', '100.00', '2025-06-01', $invoice);
        [$credit, $fee] = $this->postLines([['518', '-30.00'], ['518', '1.00']], source: $this->purchase($invoice));
        $foreign = $this->post('518', '100.00');

        $outcome = $this->confirm([$fee => 100], [[$foreign, $fee], [$credit]]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        self::assertStringContainsString('v tomto období nemá nákladový řádek', $outcome[1]['error']['message']);
    }

    /** Převzatá faktura s více zápisy zná své zápisy jen ze skupiny zaúčtování. */
    public function testImportedInvoiceWithMoreEntriesSharesCeiling(): void
    {
        $invoice = $this->purchase();
        $lines = [$this->post('518', '60.00'), $this->post('518', '40.00')];
        $this->adopt($invoice, ...$lines);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$lines[0] => 1000], [[$foreign, $credit]]));
        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$lines[0] => 6000, $lines[1] => 1001], [[...$lines, $credit, $foreign]]));
        $this->assertOutcome(null, $this->confirm([$lines[0] => 6000, $lines[1] => 1000], [[...$lines, $credit, $foreign]]));
        $coverage = new \MyInvoice\Service\Accounting\Funding\CostCoverage($this->property('db'));
        self::assertSame(0, $coverage->capacity($this->supplier, $lines[1])['available_cents']);
        self::assertSame(10000, $coverage->capacity($this->supplier, $foreign)['available_cents']);
        $this->assertOutcome(null, $this->confirm([$lines[0] => 6000, $lines[1] => 999], [[...$lines, $credit, $foreign]]));
        self::assertSame(1, $coverage->capacity($this->supplier, $lines[1])['available_cents']);
    }

    public function testOtherModulesRespectCeilingOfCostOutsideConfirmedPool(): void
    {
        $invoice = $this->purchase();
        $first = $this->post('518', '60.00');
        $second = $this->post('518', '40.00');
        $this->adopt($invoice, $first, $second);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $foreign = $this->post('518', '100.00');
        $this->assertOutcome(null, $this->confirm([$first => 6000], [[$first, $credit, $foreign]]));
        $coverage = new \MyInvoice\Service\Accounting\Funding\CostCoverage($this->property('db'));
        self::assertSame(1000, $coverage->capacity($this->supplier, $second)['available_cents']);
    }

    /** Volná částka druhého řádku faktury stojí na posouzení, které platí, jen dokud se nezmění rok přijetí jeho dotace. */
    public function testChangedGrantYearStopsCapacityOfOtherInvoiceRow(): void
    {
        [$current, $previous] = [$this->period, $this->previousPeriod()];
        [$this->period, $this->grant] = [$previous, $this->post('602', '500.00', '2025-06-01')];
        $this->assertOutcome(null, $this->confirm([$this->post('518', '100.00', '2025-06-01') => 1000]));
        [$this->period, $this->revenuePool] = [$current, [$this->grant]];
        $invoice = $this->purchase();
        $first = $this->post('518', '60.00');
        $second = $this->post('518', '40.00');
        $this->adopt($invoice, $first, $second);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $foreign = $this->post('518', '100.00');
        $this->assertOutcome(null, $this->confirm([$first => 6000], [[$first, $credit, $foreign]]));
        $coverage = new \MyInvoice\Service\Accounting\Funding\CostCoverage($this->property('db'));
        self::assertSame(1000, $coverage->capacity($this->supplier, $second)['available_cents']);

        $this->post('518', '1.00', '2025-06-02');
        try {
            $coverage->capacity($this->supplier, $second);
            self::fail('Volná částka se spočítala z neaktuálního posouzení.');
        } catch (\MyInvoice\Service\Accounting\PostingException $error) {
            self::assertSame('nonprofit_tax_funding_changed', $error->errorCode);
        }
    }

    /** Storno storna náklad obnoví: financovat jde jednou, ne na originálu i na druhém stornu. */
    public function testReversedReversalRestoresCostOnce(): void
    {
        $this->grant = $this->post('602', '500.00');
        $cost = $this->post('518', '100.00');
        $storno = $this->reverse($cost, '2025-09-01', 'exempt');
        $restored = $this->reverse($storno, '2025-09-02', 'subject');
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$cost => 10000], [[$foreign, $storno]]));
        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$cost => 10000, $restored => 1], [[$cost, $storno, $restored, $foreign]]));
        $this->assertOutcome(null, $this->confirm([$cost => 10000, $foreign => 10000], [[$cost, $storno, $restored, $foreign]]));
    }

    /** Přímé krytí obnoveného nákladu se počítá jednou, ne na originálu i na druhém stornu. */
    public function testReversedReversalCountsDirectCoverageOnce(): void
    {
        $this->account('648', 'revenue');
        [$cost, $release] = $this->postLines([['518', '100.00'], ['648', '20.00']]);
        $storno = $this->reverse($cost, '2025-09-01', 'exempt');
        $restored = $this->reverse($storno, '2025-09-02', 'subject');

        $this->revenuePool = [$release, $this->revenueLine($storno), $this->revenueLine($restored)];
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$cost => 8001], [[$cost, $storno, $restored, $foreign]]));
        $this->assertOutcome(null, $this->confirm([$cost => 8000], [[$cost, $storno, $restored, $foreign]]));
    }

    /** Dřívější čerpání na loňský zápis, který dál platí, snižuje, kolik z faktury po loňském dobropisu zbývá letos. */
    public function testEarlierFundingOfInvoiceLowersCeiling(): void
    {
        $previous = $this->previousPeriod();
        $invoice = $this->purchase();
        [$current, $grant] = [$this->period, $this->grant];
        [$this->period, $this->grant] = [$previous, $this->post('602', '500.00', '2025-06-01')];
        $kept = $this->post('518', '100.00', '2025-06-01');
        $first = $this->post('518', '40.00', '2025-06-01');
        $this->adopt($invoice, $kept, $first);
        $credit = $this->post('518', '-30.00', '2025-06-10', $this->purchase($invoice));
        $earlier = $this->confirm([$kept => 9000], [[$kept, $first, $credit]]);
        $this->assertOutcome(null, $earlier);
        $earlierGrant = $this->grant;
        [$this->period, $this->grant] = [$current, $grant];
        $storno = $this->reverse($first, '2025-09-01');
        $second = $this->post('518', '40.00');
        $this->adopt($invoice, $second);
        $foreign = $this->post('518', '100.00');

        // Faktura po opravách stojí 110 (140 − 30 − 40 + 40), loni z ní bylo 90 kryto.
        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$second => 2001], [[$second, $foreign], [$storno]]));
        $this->assertOutcome(null, $this->confirm([$second => 2000], [[$second, $foreign], [$storno]]));

        // Opačné pořadí: nové potvrzení dřívějšího roku nesmí s letošním čerpáním překročit totéž.
        [$this->period, $this->grant] = [$previous, $earlierGrant];
        [$status, $body] = $this->http('POST', $this->base() . '/assessments/' . $earlier[1]['assessment_id'] . '/withdraw',
            ['reason' => 'Synthetic withdrawal', 'idempotency_key' => 'withdraw-earlier']);
        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $outcome = $this->confirm([$kept => 9001], [[$kept, $first, $credit]]);
        $this->assertOutcome(self::OVERCOVERED, $outcome);
        self::assertStringContainsString('pozdějšího období', $outcome[1]['error']['message']);
        $this->assertOutcome(null, $this->confirm([$kept => 9000], [[$kept, $first, $credit]]));
    }

    /** Letošní storno loňského zápisu nesnižuje strop ani tehdy, když je letos stornovaný i loňský dobropis. */
    public function testReversalOfEarlierEntryDoesNotOffsetReversedCreditNote(): void
    {
        $this->property('container')->get(AccountingPeriodRepository::class)->create($this->supplier, 2025, '2024-07-01', '2025-06-30');
        $invoice = $this->purchase();
        $kept = $this->post('518', '100.00', '2025-06-01');
        $first = $this->post('518', '40.00', '2025-06-01');
        $this->adopt($invoice, $kept, $first);
        $credit = $this->post('518', '-30.00', '2025-06-10', $this->purchase($invoice));
        $storno = $this->reverse($first, '2025-09-01');
        $restored = $this->reverse($credit, '2025-09-02');
        $second = $this->post('518', '40.00');
        $this->adopt($invoice, $second);
        $foreign = $this->post('518', '100.00');
        $pool = [[$second, $restored, $foreign], [$storno]];

        $this->assertOutcome(null, $this->confirm([$restored => 3000, $second => 4000], $pool));
    }

    /** Strop faktury platí i pro cíle společné alokace jejího řádku: 100 rozděleno 60/40, dobropis 30, cizí náklad 100. */
    public function testCeilingCoversAllocatedInvoice(): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        [$main, $economic] = $this->allocate($cost, '2025-09-01');
        $foreign = $this->post('518', '100.00');
        $pool = [[$main, $economic, $credit, $foreign]];

        $over = $this->confirm([$main => 6000, $economic => 4000], $pool);
        $this->assertOutcome(self::OVERCOVERED, $over);
        self::assertStringContainsString('Na fakturu nebo zápis tohoto nákladu', $over[1]['error']['message']);
        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$main => 6000, $economic => 1001], $pool));
        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$main => 1000], [[$foreign, $credit]]));
        $this->assertOutcome(null, $this->confirm([$main => 6000, $economic => 1000], $pool));
    }

    /** Rozdělená faktura i dobropis v různých fondech: ke každému cíli patří dobropis téže buňky, strop platí na celou fakturu. */
    public function testAllocatedInvoiceAndCreditNoteInSeparatePools(): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        [$main, $economic] = $this->allocate($cost, '2025-09-01');
        [$mainCredit, $economicCredit] = $this->allocate($credit, '2025-09-01');
        $foreign = $this->post('518', '100.00');
        $other = $this->post('518', '100.00');

        $this->assertOutcome(null, $this->confirm([$main => 4200, $economic => 2800], [[$main, $mainCredit], [$economic, $economicCredit]]));
        $this->assertCeiling($this->confirm([$main => 6000, $economic => 1001],
            [[$main, $mainCredit, $foreign], [$economic, $economicCredit, $other]]));
        $swapped = $this->confirm([$main => 1000], [[$main, $economicCredit], [$economic, $mainCredit]]);
        $this->assertOutcome(self::NOT_POOLED, $swapped);
        self::assertSame(['line:' . $mainCredit], $swapped[1]['error']['missing_source_ids']);
    }

    /** Dobropis rozdělený společnou alokací snižuje i nerozdělenou fakturu, do fondu patří všechny jeho cíle. */
    public function testAllocatedCreditNoteOfUnsplitInvoice(): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        [$first, $second] = $this->allocate($this->post('518', '-30.00', source: $this->purchase($invoice)), '2025-09-01');
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$cost => 7000], [[$cost, $first], [$foreign, $second]]));
        $this->assertCeiling($this->confirm([$cost => 7001], [[$cost, $first, $second, $foreign]]));
        $this->assertOutcome(null, $this->confirm([$cost => 7000], [[$cost, $first, $second, $foreign]]));
    }

    /** Faktura s rozděleným i nerozděleným řádkem má jeden strop: 100 + 50 − 30 = 120. */
    public function testPartlyAllocatedInvoiceSharesCeiling(): void
    {
        $this->grant = $this->post('602', '500.00');
        $invoice = $this->purchase();
        [$cost, $shared] = $this->postLines([['518', '100.00'], ['518', '50.00']], source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $foreign = $this->post('518', '100.00');
        [$main, $economic] = $this->allocate($shared, '2025-09-01');
        $pool = [[$cost, $credit, $main, $economic, $foreign]];

        $this->assertCeiling($this->confirm([$cost => 10000, $main => 2001], $pool));
        $this->assertOutcome(null, $this->confirm([$cost => 10000, $main => 2000], $pool));
    }

    /** Faktura rozdělená do dvou druhů činnosti: nerozdělený dobropis odmítne s radou, po rozdělení stejným klíčem projde. */
    public function testInvoiceAllocatedAcrossActivitiesNeedsAllocatedCreditNote(): void
    {
        $second = $this->activityKind('ACT2');
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        [$main, $economic] = $this->allocate($cost, '2025-09-01', $second);

        $outcome = $this->confirm([$main => 3000, $economic => 4000], [[$main, $credit]], [$second]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        self::assertStringContainsString('Rozdělte dobropis společnou alokací podle stejného klíče', $outcome[1]['error']['message']);
        self::assertSame(['line:' . $credit], $outcome[1]['error']['missing_source_ids']);

        [$mainCredit, $economicCredit] = $this->allocate($credit, '2025-09-01', $second);
        $this->assertOutcome(null, $this->confirm([$main => 4200, $economic => 2800], [[$main, $mainCredit], [$economic, $economicCredit]], [$second]));
    }

    /** Alokace zrušená až v dalším roce (starší data) v posuzovaném roce platí: strop faktury i cíle dobropisu zůstávají. */
    #[DataProvider('allocatedDocuments')]
    public function testAllocationCancelledNextYearStillCounts(bool $allocateNote): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        [$first, $second] = $this->allocate($allocateNote ? $credit : $cost, '2025-09-01');
        $this->cancelLater($first, '2025-10-01', '2026-08-01', $this->next);
        $foreign = $this->post('518', '100.00');
        $pool = [$allocateNote ? [$cost, $first, $second, $foreign] : [$first, $second, $credit, $foreign]];
        $funding = static fn (int $cents): array => $allocateNote ? [$cost => $cents] : [$first => 6000, $second => $cents - 6000];

        $this->assertCeiling($this->confirm($funding(7001), $pool));
        $this->assertOutcome(null, $this->confirm($funding(7000), $pool));
    }

    public static function allocatedDocuments(): array
    {
        return ['rozdělená faktura' => [false], 'rozdělený dobropis' => [true]];
    }

    /** Alokace loňského nákladu letos jen přeřazuje: s letošním dobropisem z faktury letos čerpat nejde. */
    public function testAllocationOfEarlierInvoiceAddsNothingToCurrentCeiling(): void
    {
        $invoice = $this->purchase();
        $this->previousPeriod();
        $cost = $this->post('518', '100.00', '2025-06-01');
        $this->adopt($invoice, $cost);
        [$main, $economic] = $this->allocate($cost, '2025-09-01');
        $compensation = $this->compensation($main);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $foreign = $this->post('518', '200.00');

        $pool = [[$main, $economic, $compensation, $credit, $foreign]];

        $this->assertMoved($this->confirm([$main => 1], $pool));
        $this->assertOutcome(null, $this->confirm([$foreign => 5000], $pool));
    }

    /** Rok zrušení alokace: loňské čerpání na její cíle se do stropu faktury počítá dál (140 − 30 = 110, loni 90, letos 20). */
    public function testEarlierFundingOfCancelledAllocationLowersCeiling(): void
    {
        $invoice = $this->purchase();
        $note = $this->purchase($invoice);
        [$current, $grant] = [$this->period, $this->grant];
        [$this->period, $this->grant] = [$this->previousPeriod(), $this->post('602', '500.00', '2025-05-01')];
        $cost = $this->post('518', '100.00', '2025-05-01');
        $small = $this->post('518', '40.00', '2025-05-01');
        $credit = $this->post('518', '-30.00', '2025-05-01');
        $this->adopt($invoice, $cost, $small);
        $this->adopt($note, $credit);
        $loose = $this->post('518', '100.00', '2025-05-01');
        [$main, $economic] = $this->allocate($cost, '2025-05-01');
        $this->cancelLater($main, '2025-05-02', '2025-08-01', $current);
        $this->assertOutcome(null, $this->confirm([$main => 6000, $economic => 3000], [[$main, $economic, $small, $credit, $loose]]));
        [$this->period, $this->grant] = [$current, $grant];
        $storno = $this->reverse($small, '2025-09-01');
        $replacement = $this->post('518', '40.00');
        $this->adopt($invoice, $replacement);
        $foreign = $this->post('518', '100.00');
        $pool = [[$replacement, ...$this->cancellationLines($main), $foreign], [$storno]];

        $this->assertCeiling($this->confirm([$replacement => 2001], $pool));
        $this->assertOutcome(null, $this->confirm([$replacement => 2000], $pool));
    }

    /** Přeřazení nákladu do jiného roku (alokace nebo její zrušení) nezvýší, kolik jde z faktury čerpat, v žádném pořadí let. */
    #[DataProvider('movedCosts')]
    public function testCostMovedToNextYearIsNotFundedTwice(bool $cancelled, bool $laterFirst): void
    {
        $invoice = $this->purchase();
        [$current, $grant] = [$this->period, $this->grant];
        $previous = $this->previousPeriod();
        $previousGrant = $this->post('602', '500.00', '2025-05-01');
        $cost = $this->post('518', '100.00', '2025-05-01');
        $this->adopt($invoice, $cost);
        [$main, $economic] = $this->allocate($cost, $cancelled ? '2025-05-01' : '2025-08-01');
        if ($cancelled) $this->cancelLater($main, '2025-05-02', '2025-08-01', $current);
        $foreign = $this->post('518', '100.00');
        $moved = $cancelled ? $this->cancellationLines($main) : [$main, $economic, $this->compensation($main)];
        $earlier = function () use ($previous, $previousGrant, $cancelled, $main, $economic, $cost): array {
            [$this->period, $this->grant] = [$previous, $previousGrant];
            return $this->confirm($cancelled ? [$main => 6000, $economic => 4000] : [$cost => 10000]);
        };
        $later = function (array $funding) use ($current, $grant, $moved, $foreign): array {
            [$this->period, $this->grant] = [$current, $grant];
            return $this->confirm($funding, [[...$moved, $foreign]]);
        };

        if (!$laterFirst) $this->assertOutcome(null, $earlier());
        $this->assertMoved($later([$moved[0] => 1]));
        $this->assertOutcome(null, $later([$foreign => 10000]));
        if ($laterFirst) $this->assertOutcome(null, $earlier());
    }

    public static function movedCosts(): array
    {
        return ['alokace až v dalším roce' => [false, false], 'alokace až v dalším roce, opačné pořadí' => [false, true],
            'zrušení v dalším roce' => [true, false], 'zrušení v dalším roce, opačné pořadí' => [true, true]];
    }

    /** Přesunuté řádky dobropisu a faktury s dobropisem mimo náklady nebrání financovat cizí náklad ve stejném fondu. */
    #[DataProvider('movedCorrections')]
    public function testMovedRowsDoNotBlockForeignCost(string $case): void
    {
        $this->account('648', 'revenue');
        $invoice = $this->purchase();
        $note = $this->purchase($invoice);
        $current = $this->period;
        $this->previousPeriod();
        $cost = $this->post('518', '100.00', '2025-05-01');
        $credit = $this->post($case === 'income' ? '648' : '518', $case === 'income' ? '30.00' : '-30.00', '2025-05-01');
        $this->adopt($invoice, $cost);
        $this->adopt($note, $credit);
        [$main, $economic] = $this->allocate($case === 'income' ? $cost : $credit, $case === 'later' ? '2025-08-01' : '2025-05-01');
        if ($case !== 'later') $this->cancelLater($main, '2025-05-02', '2025-08-01', $current);
        $moved = $case === 'later' ? [$this->compensation($main), $main, $economic] : $this->cancellationLines($main);
        $positive = array_values(array_filter($moved, fn (int $id): bool => $this->costCents($id) > 0));
        $foreign = $this->post('518', '100.00');
        $pool = [[$foreign, ...$moved]];

        $this->assertMoved($this->confirm([$positive[0] => 1], $pool));
        $this->assertOutcome(null, $this->confirm([$foreign => 10000], $pool));
    }

    public static function movedCorrections(): array
    {
        return ['zrušení alokace dobropisu' => ['note'], 'zrušení alokace faktury s dobropisem na 648' => ['income'], 'dobropis alokovaný až v dalším roce' => ['later']];
    }

    /** Loňské čerpání na cíle alokace se do stropu nepočítá, když je zdroj po jejím zrušení stornovaný; loňský náhled storno ohlásí. */
    #[DataProvider('orders')]
    public function testFundingOfTargetsEndsWithReversedSource(bool $laterFirst): void
    {
        $invoice = $this->purchase();
        [$current, $grant] = [$this->period, $this->grant];
        $previous = $this->previousPeriod();
        $previousGrant = $this->post('602', '500.00', '2025-05-01');
        $cost = $this->post('518', '100.00', '2025-05-01');
        [$main, $economic] = $this->allocate($cost, '2025-05-01');
        $this->cancelLater($main, '2025-05-02', '2025-08-01', $current);
        $storno = $this->reverse($cost, '2025-08-02');
        $second = $this->post('518', '100.00');
        $this->adopt($invoice, $cost, $second);
        $foreign = $this->post('518', '100.00');
        $steps = ['earlier' => function () use ($previous, $previousGrant, $main, $economic, $storno): void {
            [$this->period, $this->grant] = [$previous, $previousGrant];
            $outcome = $this->confirm([$main => 6000, $economic => 4000]);
            $this->assertOutcome(null, $outcome);
            self::assertSame(['line:' . $storno], array_column($outcome[2]['warnings'][0]['rows'] ?? [], 'source_id'));
        }, 'later' => function () use ($current, $grant, $second, $storno, $main, $foreign): void {
            [$this->period, $this->grant] = [$current, $grant];
            $this->assertOutcome(null, $this->confirm([$second => 10000], [[$second, ...$this->cancellationLines($main), $foreign], [$storno]]));
        }];

        foreach ($laterFirst ? ['later', 'earlier'] : ['earlier', 'later'] as $step) $steps[$step]();
    }

    public static function orders(): array
    {
        return ['po sobě' => [false], 'opačné pořadí' => [true]];
    }

    /** Nerozdělený řádek faktury z loňska radu rozdělit letošní dobropis nepotlačí, letos je faktura rozdělená celá. */
    public function testEarlierUnsplitRowKeepsAdviceToSplitCreditNote(): void
    {
        $second = $this->activityKind('ACT2');
        $invoice = $this->purchase();
        $this->previousPeriod();
        $earlier = $this->post('518', '40.00', '2025-06-01');
        $cost = $this->post('518', '100.00');
        $this->adopt($invoice, $earlier, $cost);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        [$main, $economic] = $this->allocate($cost, '2025-09-01', $second);

        $outcome = $this->confirm([$economic => 1000], [[$main, $credit]], [$second]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        self::assertStringContainsString('Rozdělte dobropis společnou alokací podle stejného klíče', $outcome[1]['error']['message']);
    }

    /** Faktura rozdělená jen zčásti: rozdělením dobropisu by nešel financovat její nerozdělený řádek, hláška ho proto neradí. */
    public function testPartlyAllocatedInvoiceIsNotAdvisedToSplitCreditNote(): void
    {
        $second = $this->activityKind('ACT2');
        $invoice = $this->purchase();
        [$cost, $shared] = $this->postLines([['518', '100.00'], ['518', '50.00']], source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        [$main, $economic] = $this->allocate($shared, '2025-09-01', $second);

        $outcome = $this->confirm([$economic => 1000], [[$cost, $main, $credit]], [$second]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        self::assertStringContainsString('Takový náklad financovat nejde', $outcome[1]['error']['message']);
        $this->assertOutcome(null, $this->confirm([$cost => 7000], [[$cost, $main, $credit]], [$second]));

        [$mainCredit, $economicCredit] = $this->allocate($credit, '2025-09-01', $second);
        $this->assertOutcome(self::NOT_POOLED, $this->confirm([$cost => 1000], [[$cost, $main, $mainCredit], [$economic, $economicCredit]], [$second]));
    }

    /** Jedna alokace dvou faktur: dobropis patří jen k cílům své faktury a snižuje jen její strop. */
    public function testAllocationOfTwoInvoicesKeepsTheirCeilingsApart(): void
    {
        $this->grant = $this->post('602', '500.00');
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $credit = $this->post('518', '-30.00', source: $this->purchase($invoice));
        $other = $this->post('518', '50.00', source: $this->purchase());
        $foreign = $this->post('518', '100.00');
        [$cost => [$main, $economic], $other => [$otherMain, $otherEconomic]] = $this->allocateAll([$cost, $other], '2025-09-01');
        $pools = [[$main, $economic, $credit, $foreign], [$otherMain, $otherEconomic]];

        $this->assertCeiling($this->confirm([$main => 6000, $economic => 1001, $otherMain => 3000, $otherEconomic => 2000], $pools));
        $this->assertOutcome(null, $this->confirm([$main => 6000, $economic => 1000, $otherMain => 3000, $otherEconomic => 2000], $pools));
    }

    /** Dobropis mimo nákladové účty blokuje i rozdělenou fakturu. */
    public function testAllocatedInvoiceWithCreditNoteWithoutCostRowStaysBlocked(): void
    {
        $this->account('648', 'revenue');
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $this->post('648', '30.00', source: $this->purchase($invoice));
        [$main] = $this->allocate($cost, '2025-09-01');

        $outcome = $this->confirm([$main => 6000]);
        $this->assertOutcome(self::NOT_POOLED, $outcome);
        self::assertStringContainsString('není zaúčtovaný na nákladový účet', $outcome[1]['error']['message']);
    }

    /** Dřívější čerpání nad zbytek faktury nebrání letos financovat cizí náklad ve stejném fondu, letos na fakturu nic nečerpá. */
    public function testEarlierOverfundingDoesNotBlockForeignCost(): void
    {
        $invoice = $this->purchase();
        [$current, $grant] = [$this->period, $this->grant];
        [$this->period, $this->grant] = [$this->previousPeriod(), $this->post('602', '500.00', '2025-06-01')];
        $first = $this->post('518', '100.00', '2025-06-01');
        $small = $this->post('518', '40.00', '2025-06-01');
        $this->adopt($invoice, $first, $small);
        $this->assertOutcome(null, $this->confirm([$first => 10000]));
        [$this->period, $this->grant] = [$current, $grant];
        $storno = $this->reverse($small, '2025-09-01');
        $replacement = $this->post('518', '40.00');
        $this->adopt($invoice, $replacement);
        $credit = $this->post('518', '-50.00', source: $this->purchase($invoice));
        $foreign = $this->post('518', '100.00');
        $pool = [[$replacement, $credit, $foreign], [$storno]];

        $this->assertCeiling($this->confirm([$replacement => 1], $pool));
        $this->assertOutcome(null, $this->confirm([$foreign => 5000], $pool));
    }

    /** Poškozený alokační zápis vrátí stejný kód jako čtení podkladů J6 a nese původní chybu. */
    public function testChangedAllocationKeepsJ6Error(): void
    {
        [$main, $economic] = $this->allocate($this->post('518', '100.00'), '2025-09-01');
        $this->pdo->exec('DELETE FROM journal_entry_lines WHERE id=' . $economic);

        try {
            $this->property('container')->get(J6FundingCapacity::class)->laterCorrections($this->supplier, $this->period, ['line:' . $main]);
            self::fail('Změněná alokace měla být odmítnutá.');
        } catch (NonprofitTaxAssessmentException $e) {
            self::assertSame(['nonprofit_tax_joint_changed', 409], [$e->errorCode, $e->httpStatus]);
            self::assertInstanceOf(\MyInvoice\Service\Accounting\Allocation\JointAllocationException::class, $e->getPrevious());
        }
    }

    /** Čerpání na loňský zápis stornovaný letos strop nového zápisu nesnižuje, vypořádá ho přiznání roku storna. */
    public function testFundingOfReversedEarlierEntryDoesNotLowerCeiling(): void
    {
        $invoice = $this->purchase();
        [$current, $grant] = [$this->period, $this->grant];
        [$this->period, $this->grant] = [$this->previousPeriod(), $this->post('602', '500.00', '2025-06-01')];
        $first = $this->post('518', '100.00', '2025-06-01');
        $this->adopt($invoice, $first);
        $this->assertOutcome(null, $this->confirm([$first => 10000]));
        [$this->period, $this->grant] = [$current, $grant];
        $storno = $this->reverse($first, '2025-09-01');
        $second = $this->post('518', '80.00');
        $this->adopt($invoice, $second);
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(null, $this->confirm([$second => 8000], [[$second, $foreign], [$storno]]));
    }

    /** Dobropis přeúčtovaný dvojicí z výnosu na náklad se pozná podle nové dvojice a do fondu ho dát jde. */
    public function testCreditNoteRepostedToCostCanBePooled(): void
    {
        $this->account('648', 'revenue');
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $income = $this->post('648', '30.00', source: $this->purchase($invoice));
        $entry = $this->entryOf($income);
        $this->pdo->exec("UPDATE journal_entry_lines SET pair_no=1 WHERE entry_id={$entry}");
        $correction = $this->property('container')->get(PostingService::class)->reversePairs($this->supplier, $entry, [1],
            ['entry_date' => '2025-09-01', 'posted_by' => $this->actor, 'user_id' => $this->actor], ['debit_account_code' => '221', 'credit_account_code' => '518']);
        $this->copyDimensions($cost, $correction);
        $credit = $this->stornoLine($correction, null);
        $this->revenuePool = [$income, $this->revenueLine($credit)];
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$cost => 7001], [[$cost, $credit, $foreign]]));
        $this->assertOutcome(null, $this->confirm([$cost => 7000], [[$cost, $credit, $foreign]]));
    }

    /** Letošní storno a storno storna loňského zápisu se vyruší, letos není co financovat. */
    public function testReversedReversalOfEarlierYearHasNothingToFund(): void
    {
        $this->property('container')->get(AccountingPeriodRepository::class)->create($this->supplier, 2025, '2024-07-01', '2025-06-30');
        $storno = $this->reverse($this->post('518', '100.00', '2025-06-01'), '2025-09-01');
        $restored = $this->reverse($storno, '2025-09-02', 'exempt');
        $foreign = $this->post('518', '100.00');

        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$restored => 10000], [[$foreign, $storno]]));
    }

    /** Po potvrzení fondu se stornovaným nákladem jde zbytek jeho čisté částky krýt i z jiného modulu. */
    public function testOtherModulesReadPoolWithReversedCost(): void
    {
        $cost = $this->post('518', '100.00');
        $storno = $this->reverse($cost, '2025-09-01', 'exempt');
        $replacement = $this->post('518', '100.00');
        $this->assertOutcome(null, $this->confirm([$replacement => 5000], [[$replacement, $cost, $storno]]));

        self::assertSame(5000, (int) (new \MyInvoice\Service\Accounting\Funding\CostCoverage($this->property('db')))->capacity($this->supplier, $replacement)['available_cents']);
    }

    /** Zacyklená vazba storen skončí hláškou, ne nekonečným cyklem. */
    public function testLoopedReversalsAreRejected(): void
    {
        $cost = $this->post('518', '100.00');
        $storno = $this->reverse($cost, '2025-09-01');
        $this->pdo->exec('UPDATE journal_entries SET reversed_by=' . $this->entryOf($cost) . ' WHERE id=' . $this->entryOf($storno));

        $this->expectException(\MyInvoice\Service\Accounting\PostingException::class);
        $this->expectExceptionMessage('zacyklený');
        \MyInvoice\Service\Accounting\Funding\CostCorrections::forLines($this->property('db'), $this->supplier, [$cost],
            ['id' => $this->period, 'ends_on' => '2026-06-30'], false)->of($cost);
    }

    /** Pojistky platí pro nové potvrzení: dřív potvrzené posouzení, které by dnes neprošlo, zůstává platné, čitelné a přiznání stejné. */
    public function testConfirmedAssessmentIsNotJudgedByNewRule(): void
    {
        $invoice = $this->purchase();
        $cost = $this->post('518', '100.00', source: $invoice);
        $note = $this->purchase($this->purchase());
        $credit = $this->post('518', '-30.00', source: $note);
        $foreign = $this->post('518', '100.00');
        $confirmed = $this->confirm([$cost => 10000], [[$cost, $credit, $foreign]]);
        $this->assertOutcome(null, $confirmed);
        $id = $confirmed[1]['assessment_id'];
        $read = fn (): array => [$this->pdo->query("SELECT * FROM nonprofit_tax_assessments WHERE id={$id}")->fetch(PDO::FETCH_ASSOC),
            $this->http('GET', '/api/accounting/nonprofit-tax-assessments/' . $id), $this->http('GET', '/api/tax-return/po/2026')[1]['computed']['lines']];
        $before = $read();
        self::assertSame(200, $before[1][0], json_encode($before[1][1]));

        // Tvar dat, který dřívější pojistka pustila: dobropis patří k financované faktuře.
        $this->pdo->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id=? WHERE id=?')->execute([$invoice, $note]);
        self::assertSame($before, $read());
        [$status, $body] = $this->http('POST', $this->base() . '/assessments/' . $id . '/withdraw', ['reason' => 'Synthetic withdrawal', 'idempotency_key' => 'withdraw-old']);
        self::assertSame(200, $status, json_encode($body));
        $this->assertOutcome(self::OVERCOVERED, $this->confirm([$cost => 10000], [[$cost, $credit, $foreign]]));
    }

    /** @param array{0:int,1:array<string,mixed>} $outcome */
    private function assertOutcome(?string $error, array $outcome): void
    {
        self::assertSame($error === null ? 200 : ($error === self::NOT_POOLED ? 409 : 422), $outcome[0], json_encode($outcome[1], JSON_UNESCAPED_UNICODE));
        if ($error !== null) self::assertSame($error, $outcome[1]['error']['code'], json_encode($outcome[1], JSON_UNESCAPED_UNICODE));
    }

    /** Odmítl řádek, který alokace jen přesunula z jiného období. */
    private function assertMoved(array $outcome): void
    {
        $this->assertOutcome(self::OVERCOVERED, $outcome);
        self::assertStringContainsString('jen přeřazuje společnou alokací náklad z jiného období', $outcome[1]['error']['message']);
        self::assertStringContainsString('Financování na něj zrušte', $outcome[1]['error']['message']);
    }

    /** Odmítl strop faktury, ne kontrola řádku nebo fondu. */
    private function assertCeiling(array $outcome): void
    {
        $this->assertOutcome(self::OVERCOVERED, $outcome);
        self::assertStringContainsString(self::CEILING, $outcome[1]['error']['message']);
    }

    /** Čerpání na náklad stornovaný ke konci období odmítne vlastní hláška, ne strop skupiny. */
    private function assertReversed(int $line, array $outcome): void
    {
        $this->assertOutcome(self::OVERCOVERED, $outcome);
        self::assertSame('line:' . $line, $outcome[1]['error']['source_id']);
        self::assertStringContainsString('ke konci období stornovaný', $outcome[1]['error']['message']);
    }

    /**
     * Celý průchod plochou J6: nový koncept, rozhodnutí, fondy nákladů, vazby dotace, náhled a potvrzení.
     *
     * @param array<int,int> $funding řádek nákladu => čerpání dotace v haléřích
     * @param list<list<int>> $pools fondy nákladů, první člen je kotva
     * @param list<int> $kinds další druhy činnosti
     * @return array{0:int, 1:array<string,mixed>, 2:array<string,mixed>} stav a tělo potvrzení, náhled
     */
    private function confirm(array $funding, array $pools = [], array $kinds = [], bool $refused = false): array
    {
        $profile = ['kind' => 'narrow_vpp', 'evidence' => 'Synthetic statutes'];
        [$status, $body] = $this->http('POST', $this->base() . '/draft', ['profile' => $profile]);
        self::assertSame(200, $status, json_encode($body));
        $path = $this->base() . '/drafts/' . $body['draft']['id'];
        [$status, $body] = $this->http('POST', $path . '/reset', ['expected_revision' => $body['draft']['revision_no'], 'profile' => $profile]);
        self::assertSame(200, $status, json_encode($body));
        $revision = $body['draft']['revision_no'];
        $patch = function (string $collection, array $upserts) use ($path, &$revision): void {
            [$status, $body] = $this->http('PATCH', $path . '/' . $collection, ['expected_revision' => $revision, 'upserts' => $upserts, 'deletes' => []]);
            self::assertSame(200, $status, $collection . ': ' . json_encode($body, JSON_UNESCAPED_UNICODE));
            $revision = $body['draft']['revision_no'];
        };
        [$status, $source] = $this->http('GET', $path . '/source');
        self::assertSame(200, $status, json_encode($source));
        $patch('activities', array_map(static fn (int $kind): array => ['activity_kind_id' => (string) $kind, 'payload' => ['evidence' => 'Synthetic activity']],
            [$this->property('kind'), ...$kinds]));
        $patch('decisions', array_map(fn (array $row): array => ['source_id' => $row['id'], 'payload' => match (true) {
            $row['kind'] === 'expense' => ['title' => 'cost', 'evidence' => 'Synthetic cost', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => $this->deductible[(int) substr($row['id'], 5)] ?? $row['amount_cents']],
            in_array($row['id'], array_map(static fn (int $id): string => 'line:' . $id, [$this->grant, ...$this->revenuePool]), true) => ['title' => 'public_operating_grant', 'evidence' => 'Synthetic grant', 'facts' => ['public_budget' => true]],
            default => ['title' => 'rent', 'evidence' => 'Synthetic lease'],
        }], $source['rows']));
        foreach ($pools as $pool) {
            $patch('funding-pools', [['pool_kind' => 'expense', 'anchor' => 'line:' . $pool[0], 'payload' => ['evidence' => 'Synthetic corrected cost']]]);
            $patch('funding-pools/expense/line%3A' . $pool[0] . '/members', array_map(static fn (int $id): string => 'line:' . $id, $pool));
        }
        if ($this->revenuePool !== []) {
            $patch('funding-pools', [['pool_kind' => 'revenue', 'anchor' => 'line:' . $this->revenuePool[0], 'payload' => ['evidence' => 'Synthetic corrected revenue']]]);
            $patch('funding-pools/revenue/line%3A' . $this->revenuePool[0] . '/members', array_map(static fn (int $id): string => 'line:' . $id, $this->revenuePool));
        }
        $links = [];
        foreach ($funding as $cost => $cents) $links[] = ['source_id' => 'line:' . $this->grant, 'cost_id' => 'line:' . $cost,
            'payload' => ['amount_cents' => $cents, 'evidence' => 'Synthetic grant use'] + (isset($this->overlap[$cost]) ? ['deductible_funded_cents' => $this->overlap[$cost]] : [])];
        $patch('funding-links', $links);
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $revision]);
        if ($refused) return [$status, $preview];
        self::assertSame(200, $status, json_encode($preview, JSON_UNESCAPED_UNICODE));
        $this->previewTokens[] = $preview['preview_token'];
        return [...$this->http('POST', $path . '/confirm', ['expected_revision' => $revision, 'expected_assessment_id' => $this->current(),
            'expected_preview_hash' => $preview['preview_hash'], 'reason' => 'Synthetic review', 'idempotency_key' => 'confirm-' . bin2hex(random_bytes(8))]), $preview];
    }

    /** Platné potvrzené posouzení období, které nové potvrzení nahradí. */
    private function current(): ?int
    {
        $latest = $this->pdo->query("SELECT id, status FROM nonprofit_tax_assessments WHERE supplier_id={$this->supplier} AND period_id={$this->period}
            ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        return $latest && $latest['status'] === 'confirmed' ? (int) $latest['id'] : null;
    }

    private function base(): string
    {
        return '/api/accounting/periods/' . $this->period . '/nonprofit-tax';
    }

    private function purchase(?int $parent = null): int
    {
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id,vendor_id,vendor_invoice_number,document_kind,parent_purchase_invoice_id,issue_date,due_date,received_at,currency_id,vendor_snapshot,created_by)
            VALUES(?,?,?,?,?,'2025-08-01','2025-08-15','2025-08-01',?,'{}',?)")->execute([$this->supplier, $this->vendor, 'SYNTHETIC-' . bin2hex(random_bytes(4)),
                $parent === null ? 'invoice' : 'credit_note', $parent, $this->currency, $this->actor]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Řádek zápisu proti 221; záporná částka je červené storno. */
    private function post(string $account, string $amount, string $date = '2025-08-01', ?int $source = null): int
    {
        return $this->postLines([[$account, $amount]], $date, $source)[0];
    }

    /** @param list<array{0:string,1:string,2?:array{kind?:int}}> $rows @return list<int> řádky v pořadí zadání */
    private function postLines(array $rows, string $date = '2025-08-01', ?int $source = null): array
    {
        $catalog = $this->property('catalog');
        $lines = [];
        foreach ($rows as $row) {
            [$account, $amount] = $row;
            $dimensions = [$catalog['activity']['id'] => $catalog['activity']['values']['main'],
                $catalog['activity_kind']['id'] => $row[2]['kind'] ?? $this->property('kind'),
                $catalog['tax_regime']['id'] => $catalog['tax_regime']['values']['subject']];
            $side = str_starts_with($account, '5') ? 'debit' : 'credit';
            $shared = ['amount' => ltrim($amount, '-'), 'is_red_storno' => str_starts_with($amount, '-'), 'dimensions' => $dimensions,
                'dimension_origins' => array_fill_keys(array_keys($dimensions), ['origin' => 'explicit', 'ref' => null])];
            array_push($lines, ['account_code' => $account, 'side' => $side] + $shared,
                ['account_code' => '221', 'side' => $side === 'debit' ? 'credit' : 'debit'] + $shared);
        }
        $entry = (int) $this->property('container')->get(PostingService::class)->postDocument($this->supplier, $source === null ? 'manual' : 'purchase_invoice', $source, $lines,
            ['entry_date' => $date, 'posted_by' => $this->actor, 'description' => 'Synthetic entry']);
        $stmt = $this->pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id
            WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code<>'221' ORDER BY l.line_no");
        $stmt->execute([$this->supplier, $entry]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        self::assertCount(count($rows), $ids);
        return $ids;
    }

    /** Storno zápisu řádku; s `$regime` dostane řádek storna jiný daňový režim, takže se v J6 s originálem nevyruší. */
    private function reverse(int $line, string $date, ?string $regime = null): int
    {
        $storno = $this->property('container')->get(PostingService::class)->reverse($this->supplier, $this->entryOf($line),
            ['entry_date' => $date, 'posted_by' => $this->actor, 'user_id' => $this->actor]);
        return $this->stornoLine($storno, $regime);
    }

    /** Předchozí (zkrácené) období s potvrzeným právním profilem, aby v něm šlo posouzení potvrdit. */
    private function previousPeriod(): int
    {
        $previous = $this->property('container')->get(AccountingPeriodRepository::class)->create($this->supplier, 2025, '2025-01-01', '2025-06-30');
        (new NonprofitLegalProfileService($this->property('db')))->confirm($this->supplier, $previous, ['expected_revision' => 0,
            'idempotency_key' => 'legal-previous', 'reason' => 'Synthetic review', 'profile' => ['kind' => 'narrow_vpp',
                'entity_type' => 'association', 'main_activity_nonbusiness' => true, 'legal_basis' => 'zdp_17a', 'evidence' => 'Synthetic statutes']], $this->actor);
        return $previous;
    }

    /** Členění nové dvojici opravného zápisu, jako ho při přeúčtování přenese aplikace (JournalPairCorrectionService). */
    private function copyDimensions(int $from, int $entry): void
    {
        $columns = $this->pdo->query("SELECT GROUP_CONCAT(CONCAT('`', COLUMN_NAME, '`') ORDER BY ORDINAL_POSITION) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='journal_entry_line_dimensions' AND COLUMN_NAME<>'line_id'")->fetchColumn();
        $this->pdo->exec("INSERT IGNORE INTO journal_entry_line_dimensions(line_id,{$columns})
            SELECT l.id," . preg_replace('/`(\w+)`/', 'd.`$1`', (string) $columns) . " FROM journal_entry_lines l JOIN journal_entry_line_dimensions d ON d.line_id={$from} WHERE l.entry_id={$entry}");
    }

    /** Vazba zápisů na převzatou fakturu s více zápisy (skupina zaúčtování). */
    private function adopt(int $invoice, int ...$lines): void
    {
        foreach ($lines as $line) $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id,doc_type,doc_id,entry_id) VALUES(?,'purchase_invoice',?,?)")
            ->execute([$this->supplier, $invoice, $this->entryOf($line)]);
    }

    /** Rozdělení řádku společnou alokací na hlavní (3/5) a hospodářskou (2/5) činnost. @return array{0:int,1:int} cílové řádky */
    private function allocate(int $line, string $date, ?int $economicKind = null): array
    {
        return $this->allocateAll([$line], $date, $economicKind)[$line];
    }

    /** @param list<int> $lines @return array<int,array{0:int,1:int}> zdrojový řádek => cílové řádky */
    private function allocateAll(array $lines, string $date, ?int $economicKind = null): array
    {
        $db = $this->property('db');
        $catalog = $this->property('catalog');
        $kind = $this->property('kind');
        $cell = static fn (string $activity, int $kind, string $weight): array => ['activity' => $catalog['activity']['values'][$activity],
            'activity_kind' => $kind, 'tax_regime' => $catalog['tax_regime']['values']['subject'], 'weight' => $weight];
        $this->allocationKey ??= (new JointAllocationKeyRepository($db))->create($this->supplier, 'SYN', 'Synthetic key', ['valid_from' => '2025-01-01', 'valid_to' => '2028-01-01',
            'basis' => 'fixed', 'explanation' => 'Synthetic key', 'cells' => [$cell('main', $kind, '3'), $cell('economic', $economicKind ?? $kind, '2')]])['id'];
        $preview = (new JointAllocationPreviewService($db))->preview($this->supplier, $this->allocationKey, $date, $lines);
        $batch = $this->allocations()->apply($this->supplier, ['key_version_id' => $this->allocationKey, 'target_date' => $date, 'source_line_ids' => $lines,
            'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'allocate-' . implode('-', $lines), 'reason' => 'Synthetic allocation']);
        $out = [];
        foreach ((new \MyInvoice\Repository\JointAllocationReadRepository($db))->ledgerProjection($this->supplier, (int) $batch['id']) as $row) {
            if ($row['role'] === 'target') $out[(int) $row['source_line_id']][] = $row;
        }
        return array_map(static function (array $targets): array {
            self::assertCount(2, $targets);
            usort($targets, static fn (array $a, array $b): int => abs((int) $b['amount_cents']) <=> abs((int) $a['amount_cents']));
            return array_column($targets, 'line_id');
        }, $out);
    }

    private function allocations(): JointAllocationService
    {
        return new JointAllocationService($this->property('db'), new JointAllocationJournalAdapter($this->property('container')->get(JournalEntryRepository::class)));
    }

    /** Starší data: alokace cílového řádku zrušená až v dalším roce. Nové takové zrušení modul odmítne, přesune se proto hotové. */
    private function cancelLater(int $target, string $within, string $date, int $period): void
    {
        $batch = (int) $this->pdo->query("SELECT id FROM joint_allocation_batches WHERE journal_entry_id={$this->entryOf($target)}")->fetchColumn();
        $this->allocations()->cancel($this->supplier, ['batch_id' => $batch, 'target_date' => $within, 'reason' => 'Synthetic cancellation', 'idempotency_key' => 'cancel-' . $batch]);
        $this->pdo->exec("UPDATE journal_entries e JOIN joint_allocation_cancellations c ON c.reversal_entry_id=e.id SET e.entry_date='{$date}', e.period_id={$period} WHERE c.batch_id={$batch}");
        $this->pdo->exec("UPDATE joint_allocation_cancellations SET target_date='{$date}' WHERE batch_id={$batch}");
    }

    /** Řádky zrušení alokace, první je kladné zrušení kompenzace. @return list<int> */
    private function cancellationLines(int $target): array
    {
        return array_map(intval(...), $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN joint_allocation_cancellations c ON c.reversal_entry_id=l.entry_id
            JOIN joint_allocation_batches b ON b.id=c.batch_id WHERE b.journal_entry_id={$this->entryOf($target)} ORDER BY l.line_no")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Částka řádku na straně MD, červený řádek záporně. */
    private function costCents(int $line): int
    {
        $row = $this->pdo->query("SELECT side, amount, is_red_storno FROM journal_entry_lines WHERE id={$line}")->fetch(PDO::FETCH_ASSOC);
        return \MyInvoice\Service\Accounting\JournalLineAmount::signedCents($row) * ($row['side'] === 'debit' ? 1 : -1);
    }

    /** Řádek, kterým alokace odebrala částku zdroji. */
    private function compensation(int $target): int
    {
        return (int) $this->pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id={$this->entryOf($target)} ORDER BY line_no LIMIT 1")->fetchColumn();
    }

    /** Nákladový řádek opravného zápisu, s `$regime` přeřazený do jiného daňového režimu. */
    private function stornoLine(int $entry, ?string $regime): int
    {
        $id = (int) $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id
            WHERE l.entry_id={$entry} AND a.account_code='518'")->fetchColumn();
        self::assertGreaterThan(0, $id);
        if ($regime !== null) {
            $axis = $this->property('catalog')['tax_regime'];
            $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE line_id=? AND dimension_type_id=?')
                ->execute([$axis['values'][$regime], $id, $axis['id']]);
        }
        return $id;
    }

    /** Řádek 648 v zápisu řádku. */
    private function revenueLine(int $line): int
    {
        return (int) $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id
            WHERE l.entry_id={$this->entryOf($line)} AND a.account_code='648'")->fetchColumn();
    }

    private function entryOf(int $line): int
    {
        return (int) $this->pdo->query("SELECT entry_id FROM journal_entry_lines WHERE id={$line}")->fetchColumn();
    }

    private function activityKind(string $code): int
    {
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->property('catalog')['activity_kind']['id'], $this->supplier, $code, 'Synthetic activity ' . $code]);
        return (int) $this->pdo->lastInsertId();
    }

    private function account(string $code, string $type): void
    {
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
            ->execute([$this->supplier, $code, 'Synthetic ' . $code, $type]);
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($this->fixture, $method))->invoke($this->fixture, ...$arguments);
    }

    private function property(string $name): mixed
    {
        return (new \ReflectionProperty($this->fixture, $name))->getValue($this->fixture);
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function http(string $method, string $path, array $body = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(126, 'Synthetic J6 corrections', 'staff', true,
                ['accounting' => 2, 'accounting.periods.close' => 2, 'reports' => 2], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')->withHeader('X-CSRF-Token', 'synthetic-csrf');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
