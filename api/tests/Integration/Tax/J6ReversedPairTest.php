<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountDefinitionRepository;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\Pair\JournalPairCorrectionService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFactProjection;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6ReversedPairs;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotMaterializer;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Zápis a jeho úplné storno ve stejném účetním období jsou v podkladech J6 neutrální (komentář maintainera k #402
 * z 23. 11.: „stejně jako řádky společné alokace“). Pár určuje stejné pravidlo jako hlavní kniha bez stornovaných
 * zápisů; v J6 se navíc musí každý řádek vyrovnat se zrcadlem ve stejné buňce (činnost, druh, režim, rozpad).
 * Stránkovaná čtečka musí dát stejné řádky a zjištění jako starší čtečka i po jednom řádku na stránku (pár přes
 * hranici stránky). Syntetická data, rok 2026, rámec 504.
 */
final class J6ReversedPairTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private int $supplier;
    private int $period;
    private int $next;
    private int $actor;
    private array $catalog;
    private int $kind;
    private array $accounts = [];

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry',taxpayer_type='po' WHERE id=?")->execute([$this->supplier]);
        $periods = new AccountingPeriodRepository($this->db);
        $this->period = $periods->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->next = $periods->create($this->supplier, 2027, '2027-01-01', '2027-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'1900-01-01','cz_504')")->execute([$this->supplier]);
        (new ChartOfAccountsSeeder($this->db))->seedForSupplier($this->supplier, '2026-01-01');
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2026-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'SYN', 'Syntetický druh činnosti']);
        $this->kind = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare("SELECT account_code,id FROM chart_of_accounts WHERE supplier_id=? AND account_code IN ('211','221','518','602','648','911')");
        $stmt->execute([$this->supplier]);
        $this->accounts = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        self::assertCount(6, $this->accounts, 'Osnova 504 musí mít účty 211, 221, 518, 602, 648 a 911.');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /** Ruční storno celého zápisu ve stejném období: pár do podkladu nevstupuje a nemá zjištění, kontrolní řádek zůstává. */
    public function testManualReversalInSamePeriodIsNeutral(): void
    {
        $this->reverse($this->post('2026-02-01', '518', '100.00', false), '2026-02-15');
        $control = $this->post('2026-03-01', '518', '40.00', false);

        $this->assertSameAsLegacy(['line:' . $this->line($control, '518')]);
        [, $findings] = $this->legacy();
        self::assertSame([$this->line($control, '518')], array_values(array_unique(array_column($findings, 'line_id'))));
    }

    /** Zjištění zdrojů (endpoint plochy J6) stornovaný pár nevidí, nestornovaný řádek bez dimenzí ano. */
    public function testSourceFindingsSkipReversedPair(): void
    {
        $this->reverse($this->post('2026-02-01', '602', '100.00', false), '2026-02-15');
        $this->post('2026-03-01', '518', '40.00', false);

        [$status, $summary] = $this->http('GET', '/source-findings');
        self::assertSame(200, $status, json_encode($summary));
        $groups = [];
        foreach ($summary['groups'] as $group) $groups[$group['account_code'] . ':' . $group['code']] = $group['line_count'];
        self::assertArrayHasKey('518:missing_activity', $groups, 'Kontrola: nestornovaný řádek bez dimenzí zjištění má.');
        self::assertSame([], array_filter($groups, static fn (string $key): bool => str_starts_with($key, '602:'), ARRAY_FILTER_USE_KEY));
    }

    /** Červené storno (stejná strana, záporná částka) se vyruší stejně jako zrcadlové. */
    public function testRedReversalIsNeutral(): void
    {
        $original = $this->post('2026-02-01', '518', '100.00', true);
        $this->post('2026-02-20', '518', '100.00', true, reverses: $original, red: true);
        $control = $this->post('2026-03-01', '518', '40.00', true);

        $this->assertSameAsLegacy(['line:' . $this->line($control, '518')]);
    }

    /** Pár s dimenzemi: vyruší se v buňce, kterou zrcadlo převzalo; storno faktury přes deník čte stejně jako ruční. */
    public function testDimensionedPairIsNeutral(): void
    {
        $this->reverse($this->post('2026-02-01', '602', '250.00', true), '2026-02-15');
        $control = $this->post('2026-03-01', '602', '40.00', true);

        $this->assertSameAsLegacy(['line:' . $this->line($control, '602')]);
    }

    /** Řetězec A → B → C (storno storna) zůstává celý jako v hlavní knize. */
    public function testReversalChainStaysWhole(): void
    {
        $a = $this->post('2026-02-01', '518', '100.00', true);
        $b = $this->reverse($a, '2026-02-10');
        $c = $this->reverse($b, '2026-02-20');

        $this->assertSameAsLegacy(array_map(fn (int $entry): string => 'line:' . $this->line($entry, '518'), [$a, $b, $c]));
    }

    /** Storno s ručně změněnou částkou se nevyruší: oba zápisy zůstávají. */
    public function testReversalWithChangedAmountIsNotNeutral(): void
    {
        $original = $this->post('2026-02-01', '518', '100.00', true);
        $reversal = $this->reverse($original, '2026-02-15');
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=90.00 WHERE supplier_id=? AND entry_id=?')->execute([$this->supplier, $reversal]);

        $this->assertSameAsLegacy(['line:' . $this->line($original, '518'), 'line:' . $this->line($reversal, '518')]);
    }

    /**
     * Storno s jinou protistranou (náklad vrácen do pokladny místo na účet): náklad se vyruší, účty 221 a 211 ne. Pár
     * se stejně jako v hlavní knize nevyřadí (zůstatky by se změnily), oba řádky nákladu zůstávají.
     */
    public function testReversalWithChangedCounterAccountIsNotNeutral(): void
    {
        $original = $this->post('2026-02-01', '518', '100.00', true);
        $reversal = $this->reverse($original, '2026-02-15');
        $this->pdo->prepare('UPDATE journal_entry_lines SET account_id=? WHERE supplier_id=? AND entry_id=? AND account_id=?')
            ->execute([$this->accounts['211'], $this->supplier, $reversal, $this->accounts['221']]);

        $this->assertSameAsLegacy(['line:' . $this->line($original, '518'), 'line:' . $this->line($reversal, '518')]);
    }

    /** Zrcadlo v jiné buňce (činnost přepsaná po stornu) přeúčtovává mezi buňkami: oba řádky zůstávají. */
    public function testMirrorInOtherCellIsNotNeutral(): void
    {
        $original = $this->post('2026-02-01', '518', '100.00', true);
        $reversal = $this->reverse($original, '2026-02-15');
        $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE supplier_id=? AND line_id=? AND dimension_type_id=?')
            ->execute([$this->catalog['activity']['values']['economic'], $this->supplier, $this->line($reversal, '518'), $this->catalog['activity']['id']]);

        $this->assertSameAsLegacy(['line:' . $this->line($original, '518'), 'line:' . $this->line($reversal, '518')]);
    }

    /** Storno v dalším období: v roce zápisu i v roce storna se čte jako dřív (shodně se zrušenou alokací a hlavní knihou). */
    public function testReversalInNextPeriodIsNotNeutral(): void
    {
        $original = $this->post('2026-11-01', '518', '100.00', true);
        $reversal = $this->reverse($original, '2027-01-10');

        $this->assertSameAsLegacy(['line:' . $this->line($original, '518')]);
        $this->assertSameAsLegacy(['line:' . $this->line($reversal, '518')], $this->next);
    }

    /**
     * Pár s řádkem fondu (zúčtování fondu 911/648 a jeho storno) z neutrality vyloučen: storno fondu zpracovává vazba
     * zúčtování fondu a přijetí, podklady jsou stejné jako podle předchozí verze pravidel.
     */
    public function testPairWithFundLineReadsAsEarlierRules(): void
    {
        $release = $this->post('2026-02-01', '648', '100.00', true, debit: '911');
        $this->reverse($release, '2026-02-15');
        $this->post('2026-03-01', '518', '40.00', true);

        self::assertSame($this->strip($this->paged(1, null, J6SourceRules::CANCELLED_ALLOCATIONS)), $this->strip($this->paged(1)));
        self::assertSame($this->legacy(null, J6SourceRules::CANCELLED_ALLOCATIONS), $this->legacy());
    }

    /**
     * Pár s řádkem fondu bez 648 (úbytek fondu do jiného výnosu) také: řádek fondu čte stránkovaná čtečka jako úbytek
     * nebo přijetí fondu se vztahem ke stornu, výnos páru by bez něj vypadl jen napůl.
     */
    public function testPairWithFundLineWithoutReleaseReadsAsEarlierRules(): void
    {
        $this->reverse($this->post('2026-02-01', '602', '100.00', true, debit: '911'), '2026-02-15');
        $this->post('2026-03-01', '518', '40.00', true);

        self::assertSame($this->strip($this->paged(1, null, J6SourceRules::CANCELLED_ALLOCATIONS)), $this->strip($this->paged(1)));
        self::assertSame($this->legacy(null, J6SourceRules::CANCELLED_ALLOCATIONS), $this->legacy());
    }

    /** Pár se zúčtováním fondu (648) bez řádku fondu také: zúčtování a jeho storno páruje vazba zúčtování fondu. */
    public function testPairWithReleaseLineReadsAsEarlierRules(): void
    {
        $this->reverse($this->post('2026-02-01', '648', '100.00', true), '2026-02-15');
        $this->post('2026-03-01', '518', '40.00', true);

        self::assertSame($this->strip($this->paged(1, null, J6SourceRules::CANCELLED_ALLOCATIONS)), $this->strip($this->paged(1)));
        self::assertSame($this->legacy(null, J6SourceRules::CANCELLED_ALLOCATIONS), $this->legacy());
    }

    /**
     * Účet s definicí platnou až mezi originálem a stornem: čtečky originál vynechají a čtou jen storno, pár proto
     * neutrální není (vyřazení by změnilo součet buňky). Podklady jsou stejné jako podle předchozí verze pravidel.
     */
    public function testPairOnAccountDefinedBetweenEntriesReadsAsEarlierRules(): void
    {
        $original = $this->post('2026-02-01', '518', '100.00', true);
        $reversal = $this->reverse($original, '2026-02-15');
        $this->defineAccount('518', '2026-02-10');

        $this->assertSameAsLegacy(['line:' . $this->line($reversal, '518')]);
        self::assertSame($this->legacy(null, J6SourceRules::CANCELLED_ALLOCATIONS), $this->legacy());
    }

    /**
     * Řádek na účtu, jehož historie definic začíná až po jeho datu, nevstupuje do podkladů na žádné stránce (jako ve
     * starší čtečce), i když stránka končí dřív než první definice.
     */
    public function testLineBeforeFirstAccountDefinitionIsSkippedOnEveryPage(): void
    {
        $this->post('2026-02-01', '518', '100.00', true);
        $later = $this->post('2026-02-20', '518', '40.00', true);
        $this->defineAccount('518', '2026-02-10');

        $this->assertSameAsLegacy(['line:' . $this->line($later, '518')]);
        // Dřívější verze čte stránku jako dřív (řádek před definicí vstoupí, když stránka končí před ní).
        self::assertCount(2, $this->paged(1, null, J6SourceRules::CANCELLED_ALLOCATIONS)[0]);
        self::assertCount(1, $this->paged(500, null, J6SourceRules::CANCELLED_ALLOCATIONS)[0]);
        $draft = $this->draftUnder(J6SourceRules::CANCELLED_ALLOCATIONS);
        self::assertFalse($this->container->get(J6RevisionRules::class)->draftRulesChanged($draft),
            'Při načtení obou řádků na jedné stránce už starý koncept první řádek vynechal.');
    }

    #[\PHPUnit\Framework\Attributes\TestWith([J6SourceRules::BASE])]
    #[\PHPUnit\Framework\Attributes\TestWith([J6SourceRules::FUND_GIFTS])]
    #[\PHPUnit\Framework\Attributes\TestWith([J6SourceRules::CANCELLED_ALLOCATIONS])]
    public function testDraftWithLineBeforeFirstDefinitionNeedsRenewalWithoutReversal(string $earlier): void
    {
        $this->post('2026-02-01', '518', '100.00', true);
        $this->defineAccount('518', '2026-02-10');
        $rules = $this->container->get(J6RevisionRules::class);
        self::assertFalse($rules->hasReversedPairs($this->supplier, $this->period));
        foreach ([1, 500] as $limit) {
            self::assertCount(1, $this->paged($limit, null, $earlier)[0]);
            self::assertSame([], $this->paged($limit)[0]);
        }

        $draft = $this->draftUnder($earlier);
        self::assertTrue($rules->draftRulesChanged($draft));
        self::assertTrue($rules->draftRulesChanged($draft, true));
        self::assertFalse($rules->draftRulesChanged($this->draftUnder(J6SourceRules::LATEST)));
        $confirmed = $draft + ['status' => 'confirmed', 'storage_version' => 'paged_v2'];
        self::assertSame($earlier, $rules->forRevision($confirmed, true));
        try {
            $rules->forDraft($draft, true);
            self::fail('Před potvrzením je nutná obnova konceptu.');
        } catch (NonprofitTaxAssessmentException $failure) {
            self::assertSame('nonprofit_tax_draft_rules_changed', $failure->errorCode);
        }
    }

    public function testEarlierDraftWithValidDefinitionKeepsItsRules(): void
    {
        $this->post('2026-02-01', '518', '100.00', true);
        $this->defineAccount('518', '2026-02-01');
        $this->defineAccount('518', '2026-02-10');
        $this->post('2027-01-03', '602', '30.00', true);
        $this->defineAccount('602', '2027-01-10');
        $draft = $this->draftUnder(J6SourceRules::CANCELLED_ALLOCATIONS);
        self::assertSame(J6SourceRules::CANCELLED_ALLOCATIONS, $this->container->get(J6RevisionRules::class)->forDraft($draft, true));
    }

    /**
     * Koncept podle předchozí verze pravidel v období s neutrálním párem potvrdit nejde (podklady se obnoví), v období
     * bez páru ano. Sonda páru čte jen páry období.
     */
    public function testDraftUnderEarlierRulesIsRenewedOnlyWithReversedPair(): void
    {
        $rules = $this->container->get(J6RevisionRules::class);
        $this->post('2026-03-01', '518', '40.00', true);
        self::assertFalse($rules->hasReversedPairs($this->supplier, $this->period));
        self::assertFalse($rules->draftRulesChanged($this->draftUnder(J6SourceRules::CANCELLED_ALLOCATIONS)));

        $original = $this->post('2026-02-01', '518', '100.00', true);
        $this->reverse($original, '2026-02-15');
        self::assertTrue($rules->hasReversedPairs($this->supplier, $this->period));
        $draft = $this->draftUnder(J6SourceRules::CANCELLED_ALLOCATIONS);
        self::assertTrue($rules->draftRulesChanged($draft));
        self::assertFalse($rules->draftRulesChanged($this->draftUnder(J6SourceRules::LATEST)), 'Koncept podle nejnovějších pravidel platí.');
        // Potvrzení konceptu ověřuje pravidla se zámkem.
        self::assertTrue($rules->draftRulesChanged($draft, true));
        try {
            $rules->forDraft($draft, true);
            self::fail('Koncept podle předchozí verze v období s párem musí vrátit změnu pravidel.');
        } catch (NonprofitTaxAssessmentException $failure) {
            self::assertSame('nonprofit_tax_draft_rules_changed', $failure->errorCode);
        }
        // Storno v dalším období pár netvoří.
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=NULL WHERE supplier_id=? AND id=?')->execute([$this->supplier, $original]);
        $this->reverse($this->post('2026-12-20', '518', '70.00', true), '2027-01-10');
        self::assertFalse($rules->hasReversedPairs($this->supplier, $this->period));
    }

    /**
     * Potvrzená revize podle předchozí verze pravidel platí v otevřeném období dál, i když má období neutrální pár:
     * ověřuje se ve své verzi, kde se pár čte jako dřív. Zastará jen koncept.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([J6SourceRules::BASE])]
    #[\PHPUnit\Framework\Attributes\TestWith([J6SourceRules::FUND_GIFTS])]
    #[\PHPUnit\Framework\Attributes\TestWith([J6SourceRules::CANCELLED_ALLOCATIONS])]
    public function testRevisionUnderEarlierRulesStaysCurrentWithReversedPair(string $earlier): void
    {
        $this->reverse($this->post('2026-02-01', '518', '100.00', true), '2026-02-15');
        $rules = $this->container->get(J6RevisionRules::class);
        self::assertTrue($rules->hasReversedPairs($this->supplier, $this->period));
        self::assertSame('open', $this->pdo->query('SELECT status FROM accounting_periods WHERE id=' . $this->period)->fetchColumn());
        $snapshot = $this->legacySnapshot(null, $earlier);
        $revision = ['id' => 1, 'supplier_id' => $this->supplier, 'period_id' => $this->period, 'status' => 'confirmed',
            'snapshot' => $snapshot, 'input_hash' => $snapshot['input_hash']];

        self::assertSame($earlier, $rules->forRevision($revision));
        self::assertSame($snapshot['input_hash'], $this->legacySnapshot(null, $rules->forRevision($revision))['input_hash']);
        self::assertFalse($rules->outdated($revision));
    }

    /**
     * Uznatelnost účtu změněná mezi originálem a stornem: částka buňky se nemění, ale podle dřívějších pravidel byl
     * originál uznatelný a storno ne, takže zrušený náklad ovlivnil daňový základ. Neutrální pár ho neovlivní.
     */
    public function testPairWithDeductibilityChangedBetweenEntriesIsNeutral(): void
    {
        $original = $this->post('2026-02-01', '518', '100.00', true);
        $reversal = $this->reverse($original, '2026-02-15');
        $control = $this->post('2026-03-01', '518', '40.00', true);
        $this->defineAccount('518', '2026-01-01', 'deductible');
        $this->defineAccount('518', '2026-02-10', 'non_deductible');

        [$before] = $this->legacy(null, J6SourceRules::CANCELLED_ALLOCATIONS);
        self::assertFalse($before['line:' . $this->line($original, '518')]['mandatory_non_deductible']);
        self::assertTrue($before['line:' . $this->line($reversal, '518')]['mandatory_non_deductible']);
        self::assertSame(0, $before['line:' . $this->line($original, '518')]['amount_cents'] + $before['line:' . $this->line($reversal, '518')]['amount_cents']);
        $this->assertSameAsLegacy(['line:' . $this->line($control, '518')]);
    }

    /**
     * Storno jedné dvojice opravným zápisem v témže období: dvojice a její zrcadlo jsou neutrální, druhá dvojice zápisu
     * zůstává. Hlavní kniha dvojice nevyřazuje, J6 ano.
     */
    public function testReversedLinePairIsNeutral(): void
    {
        $entry = $this->postPairs('2026-02-01', [['518', '100.00'], ['518', '40.00']]);
        $this->container->get(JournalPairCorrectionService::class)->reversePairs($this->supplier, $entry, [1], ['entry_date' => '2026-02-15', 'user_id' => $this->actor]);

        $this->assertSameAsLegacy(['line:' . $this->pairLine($entry, 2)]);
        self::assertTrue($this->container->get(J6RevisionRules::class)->hasReversedPairs($this->supplier, $this->period));
    }

    /** Přeúčtování dvojice opravným zápisem: stará dvojice se zrcadlem je neutrální, nová dvojice v témže zápisu zůstává. */
    public function testRepostedLinePairKeepsReplacement(): void
    {
        $entry = $this->postPairs('2026-02-01', [['518', '100.00'], ['518', '40.00']]);
        $correction = $this->container->get(PostingService::class)->reversePairs($this->supplier, $entry, [1],
            ['entry_date' => '2026-02-15', 'user_id' => $this->actor], ['debit_account_code' => '518', 'credit_account_code' => '211']);
        $replacement = (int) $this->pdo->query("SELECT replacement_pair_no FROM journal_pair_reversals WHERE entry_id={$entry}")->fetchColumn();
        self::assertGreaterThan(0, $replacement);

        $this->assertSameAsLegacy(['line:' . $this->pairLine($entry, 2), 'line:' . $this->pairLine($correction, $replacement)]);
    }

    /** Storno celého zápisu po opravě jedné dvojice zrcadlí jen zbylé dvojice: neutrální je dvojice se zrcadlem i zbytek se stornem. */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testEntryReversedAfterLinePairCorrectionIsNeutral(bool $repost): void
    {
        $entry = $this->postPairs('2026-02-01', [['518', '100.00'], ['518', '40.00'], ['518', '7.00']]);
        $correction = $this->container->get(PostingService::class)->reversePairs($this->supplier, $entry, [1], ['entry_date' => '2026-02-10', 'user_id' => $this->actor],
            $repost ? ['debit_account_code' => '518', 'credit_account_code' => '211'] : null);
        $this->reverse($entry, '2026-02-20');
        // Náhradní dvojici přeúčtování stornuje aplikace zároveň se zápisem, takže nezůstává ani ona.
        self::assertSame($repost ? 1 : 0, (int) $this->pdo->query("SELECT COUNT(*) FROM journal_pair_reversals WHERE entry_id={$correction}")->fetchColumn());

        $this->assertSameAsLegacy([]);
    }

    /**
     * Zápis z dalšího roku podklady posouzeného roku nemění: neutrální dvojice i celý zápis zůstávají neutrální, když se jejich
     * opravný zápis, zrcadlo nebo dvojice storna stornuje až po konci období. Potvrzená revize by jinak zastarala.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['correction'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mirror'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['reversal_pair'])]
    public function testReversalInNextPeriodDoesNotChangeNeutralPair(string $case): void
    {
        $service = $this->container->get(JournalPairCorrectionService::class);
        $entry = $this->postPairs('2026-02-01', [['518', '100.00'], ['518', '40.00'], ['518', '7.00']]);
        $second = $case === 'reversal_pair' ? $this->reverse($entry, '2026-02-15')
            : $service->reversePairs($this->supplier, $entry, [1, 2], ['entry_date' => '2026-02-15', 'user_id' => $this->actor]);
        $expected = $case === 'reversal_pair' ? [] : ['line:' . $this->pairLine($entry, 3)];
        $this->assertSameAsLegacy($expected);
        $before = $this->paged(500);

        if ($case === 'correction') $this->reverse($second, '2027-01-10');
        else $service->reversePairs($this->supplier, $second, [1], ['entry_date' => '2027-01-10', 'user_id' => $this->actor]);
        $this->assertSameAsLegacy($expected);
        self::assertSame($before, $this->paged(500));
    }

    /**
     * Oprava dvojice z minulého roku a její storno v témže dalším roce: v dalším roce se vyruší (první článek řetězce leží
     * před obdobím jako u A → B → C), minulý rok se nemění. Platí pro storno zrcadlové dvojice, storno celého opravného
     * zápisu i opravu dvojice storna z minulého roku.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['mirror'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['correction'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['reversal_pair'])]
    public function testCorrectionOfLastYearPairReversedThisYearIsNeutral(string $case): void
    {
        $service = $this->container->get(JournalPairCorrectionService::class);
        $entry = $this->postPairs('2026-02-01', [['518', '100.00'], ['518', '40.00'], ['518', '7.00']]);
        if ($case === 'reversal_pair') $entry = $this->reverse($entry, '2026-02-15');
        $before = $this->paged(500);
        $pairs = $case === 'correction' ? [1] : [1, 2];
        $correction = $service->reversePairs($this->supplier, $entry, $pairs, ['entry_date' => '2027-01-10', 'user_id' => $this->actor]);
        $this->assertSameAsLegacy(array_map(fn (int $pair): string => 'line:' . $this->pairLine($correction, $pair), $pairs), $this->next);

        if ($case === 'correction') $this->reverse($correction, '2027-01-20');
        else $service->reversePairs($this->supplier, $correction, [1], ['entry_date' => '2027-01-20', 'user_id' => $this->actor]);
        $this->assertSameAsLegacy($case === 'correction' ? [] : ['line:' . $this->pairLine($correction, 2)], $this->next);
        self::assertSame($before, $this->paged(500));
    }

    /**
     * Loňský zápis stornovaný letos a letos opravená dvojice toho storna: dvojice storna a její zrcadlo se letos vyruší,
     * zbytek storna zůstává a loňský rok se nemění.
     */
    public function testCorrectedPairOfReversalOfLastYearEntryIsNeutral(): void
    {
        $entry = $this->postPairs('2026-02-01', [['518', '100.00'], ['518', '40.00']]);
        $before = $this->paged(500);
        $reversal = $this->reverse($entry, '2027-01-10');
        $this->container->get(JournalPairCorrectionService::class)->reversePairs($this->supplier, $reversal, [1],
            ['entry_date' => '2027-01-20', 'user_id' => $this->actor]);

        $this->assertSameAsLegacy(['line:' . $this->pairLine($reversal, 2)], $this->next);
        self::assertSame($before[0], $this->paged(500)[0]);
    }

    /** Fond v jiné dvojici téhož zápisu stornované dvojici nebrání, ať je řádek fondu na stránce, nebo ne. */
    public function testReversedLinePairIsNeutralNextToFundPair(): void
    {
        $entry = $this->postPairs('2026-02-01', [['518', '100.00'], ['518', '40.00']]);
        $this->pdo->prepare('UPDATE journal_entry_lines SET account_id=? WHERE supplier_id=? AND entry_id=? AND pair_no=2 AND account_id=?')
            ->execute([$this->accounts['911'], $this->supplier, $entry, $this->accounts['221']]);
        $this->container->get(JournalPairCorrectionService::class)->reversePairs($this->supplier, $entry, [1], ['entry_date' => '2026-02-15', 'user_id' => $this->actor]);

        // Limity 2 a 3: na stránce je původní zápis s fondem, opravný zápis ani storno ne.
        foreach ([500, 3, 2, 1] as $limit) {
            $lines = array_values(array_filter(array_keys($this->paged($limit)[0]), fn (string $id): bool => $id !== 'line:' . $this->fundLine($entry)));
            self::assertSame(['line:' . $this->pairLine($entry, 2)], $lines, 'Limit stránky ' . $limit);
        }
        self::assertSame(['line:' . $this->pairLine($entry, 2)], array_keys($this->legacy()[0]));
    }

    /** Fond v dvojici opravené před stornem zbytku zápisu také ne: výsledek nezávisí na tom, které řádky jsou na stránce. */
    public function testRemainingPairsAreNeutralNextToCorrectedFundPair(): void
    {
        $entry = $this->postPairs('2026-02-01', [['518', '100.00'], ['518', '40.00']]);
        $this->pdo->prepare('UPDATE journal_entry_lines SET account_id=? WHERE supplier_id=? AND entry_id=? AND pair_no=1 AND account_id=?')
            ->execute([$this->accounts['911'], $this->supplier, $entry, $this->accounts['221']]);
        $correction = $this->container->get(JournalPairCorrectionService::class)->reversePairs($this->supplier, $entry, [1], ['entry_date' => '2026-02-10', 'user_id' => $this->actor]);
        $this->reverse($entry, '2026-02-20');

        $expected = ['line:' . $this->pairLine($entry, 1), 'line:' . $this->pairLine($correction, 1)];
        self::assertSame($expected, array_keys($this->legacy()[0]));
        foreach ([500, 3, 2, 1] as $limit) {
            self::assertSame($expected, array_keys(array_filter($this->paged($limit)[0], static fn (array $row): bool => $row['account_code'] === '518')), 'Limit stránky ' . $limit);
        }
    }

    /** Storno zrcadla jedné ze dvou stornovaných dvojic: její řetězec zůstává celý, druhá dvojice je dál neutrální. */
    public function testChainOfOneLinePairKeepsTheOtherNeutral(): void
    {
        $entry = $this->postPairs('2026-02-01', [['518', '100.00'], ['518', '40.00'], ['518', '7.00']]);
        $service = $this->container->get(JournalPairCorrectionService::class);
        $correction = $service->reversePairs($this->supplier, $entry, [1, 2], ['entry_date' => '2026-02-15', 'user_id' => $this->actor]);
        $mirror = (int) $this->pdo->query("SELECT reversal_pair_no FROM journal_pair_reversals WHERE entry_id={$entry} AND pair_no=1")->fetchColumn();
        $restored = $service->reversePairs($this->supplier, $correction, [$mirror], ['entry_date' => '2026-02-20', 'user_id' => $this->actor]);
        $restoredPair = (int) $this->pdo->query("SELECT reversal_pair_no FROM journal_pair_reversals WHERE entry_id={$correction}")->fetchColumn();

        $this->assertSameAsLegacy(['line:' . $this->pairLine($entry, 1), 'line:' . $this->pairLine($entry, 3),
            'line:' . $this->pairLine($correction, $mirror), 'line:' . $this->pairLine($restored, $restoredPair)]);
    }

    /** Dvojice, která se nevyruší nebo ji ruší až další období, a řetězec storen dvojice se čtou podle předchozí verze pravidel. */
    #[\PHPUnit\Framework\Attributes\TestWith(['amount'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['next_period'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['chain'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['cell'])]
    public function testLinePairThatDoesNotCancelReadsAsEarlierRules(string $case): void
    {
        $entry = $this->postPairs('2026-02-01', [['518', '100.00'], ['518', '40.00']]);
        $service = $this->container->get(JournalPairCorrectionService::class);
        $correction = $service->reversePairs($this->supplier, $entry, [1],
            ['entry_date' => $case === 'next_period' ? '2027-01-10' : '2026-02-15', 'user_id' => $this->actor]);
        $mirrorPair = (int) $this->pdo->query("SELECT reversal_pair_no FROM journal_pair_reversals WHERE entry_id={$entry}")->fetchColumn();
        if ($case === 'amount') $this->pdo->exec("UPDATE journal_entry_lines SET amount=90.00 WHERE entry_id={$correction}");
        if ($case === 'chain') $this->reverse($correction, '2026-02-20');
        if ($case === 'cell') {
            $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE supplier_id=? AND line_id=? AND dimension_type_id=?')
                ->execute([$this->catalog['activity']['values']['economic'], $this->supplier, $this->pairLine($correction, $mirrorPair), $this->catalog['activity']['id']]);
        }

        self::assertSame($this->legacy(null, J6SourceRules::CANCELLED_ALLOCATIONS), $this->legacy());
        $this->assertSameAsLegacy(array_keys($this->legacy(null, J6SourceRules::CANCELLED_ALLOCATIONS)[0]));
        self::assertFalse($this->container->get(J6RevisionRules::class)->hasReversedPairs($this->supplier, $this->period));
    }

    /** Pár, který čtečky nečtou (zápisy vedené v jiném období), není důvodem k obnově konceptu. */
    public function testPairOfOtherPeriodDoesNotRenewDraft(): void
    {
        $original = $this->post('2026-02-01', '518', '100.00', true);
        $reversal = $this->reverse($original, '2026-02-15');
        $rules = $this->container->get(J6RevisionRules::class);
        self::assertTrue($rules->hasReversedPairs($this->supplier, $this->period));
        $this->pdo->prepare('UPDATE journal_entries SET period_id=? WHERE supplier_id=? AND id IN (?,?)')->execute([$this->next, $this->supplier, $original, $reversal]);

        self::assertSame([[], []], $this->strip($this->paged(500)));
        self::assertFalse($rules->hasReversedPairs($this->supplier, $this->period));
        self::assertFalse($rules->hasReversedPairs($this->supplier, $this->next));
    }

    /**
     * Storno uzávěrkového zápisu minulého roku a jeho storno: původ řetězce je uzávěrka, čtečky žádný z obou zápisů
     * nečtou a koncept se kvůli nim neobnovuje. Stejný řetězec z běžného zápisu ano.
     */
    public function testPairOriginatingInClosingDoesNotRenewDraft(): void
    {
        $prior = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2025, '2025-01-01', '2025-12-31');
        $closing = $this->post('2025-12-31', '518', '100.00', true);
        $this->pdo->prepare('UPDATE journal_entries SET period_id=? WHERE supplier_id=? AND id=?')->execute([$prior, $this->supplier, $closing]);
        $first = $this->post('2026-01-05', '518', '100.00', true, reverses: $closing, red: true);
        $this->post('2026-01-10', '518', '100.00', true, reverses: $first);
        $rules = $this->container->get(J6RevisionRules::class);
        self::assertTrue($rules->hasReversedPairs($this->supplier, $this->period), 'Kontrola: řetězec z běžného zápisu pár v období má.');
        $this->pdo->prepare("UPDATE journal_entries SET source_type='closing',source_id=1 WHERE supplier_id=? AND id=?")->execute([$this->supplier, $closing]);

        $this->assertSameAsLegacy([]);
        self::assertSame([], $this->legacySnapshot()['neutral_line_ids']);
        self::assertFalse($rules->hasReversedPairs($this->supplier, $this->period));
    }

    /**
     * Tisíce párů za rok (hromadné storno importu) se čtou po dávkách: dotaz se všemi zápisy a řádky by překročil limit
     * 65 535 parametrů a načtení konceptu by skončilo chybou 500. Sonda konceptu končí první dávkou s neutrálním párem.
     */
    public function testThousandsOfPairsAreReadInBatches(): void
    {
        $this->manyPairs(7000);
        $period = $this->pdo->query('SELECT id,starts_on,ends_on FROM accounting_periods WHERE id=' . $this->period)->fetch(PDO::FETCH_ASSOC);
        $before = $this->statements();
        $neutral = (new J6ReversedPairs($this->db))->neutralLineIds($this->supplier, $period, null, null, false);
        $all = $this->statements() - $before;
        self::assertCount(14000, $neutral, 'Řádek nákladu originálu i storna každého páru.');

        $before = $this->statements();
        self::assertTrue($this->container->get(J6RevisionRules::class)->hasReversedPairs($this->supplier, $this->period));
        self::assertLessThan($all / 4, $this->statements() - $before, 'Sonda nečte řádky všech párů období.');
    }

    /** Předchozí verze pravidel (potvrzená revize) čte pár jako dřív: oba řádky i jejich zjištění. */
    public function testEarlierRulesReadReversedPairAsBefore(): void
    {
        $original = $this->post('2026-02-01', '518', '100.00', false);
        $reversal = $this->reverse($original, '2026-02-15');

        $this->assertSameAsLegacy(['line:' . $this->line($original, '518'), 'line:' . $this->line($reversal, '518')], null, J6SourceRules::CANCELLED_ALLOCATIONS);
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        self::assertSame(J6SourceRules::LATEST, $reader->header($this->supplier, $this->period, false)->data[J6SourceRules::KEY]);
        self::assertNotSame(J6SourceRules::CANCELLED_ALLOCATIONS, J6SourceRules::LATEST, 'Neutralita páru je nová verze pravidel.');
    }

    /** Období bez stornovaného páru čte nejnovější pravidla stejně jako předchozí verze, liší se jen verze v hlavičce. */
    public function testPeriodWithoutReversedPairReadsTheSame(): void
    {
        $this->post('2026-02-01', '518', '100.00', true);
        $this->post('2026-03-01', '602', '40.00', false);

        self::assertSame($this->strip($this->paged(1, null, J6SourceRules::CANCELLED_ALLOCATIONS)), $this->strip($this->paged(1)));
        $old = $this->legacySnapshot(null, J6SourceRules::CANCELLED_ALLOCATIONS);
        $new = $this->legacySnapshot();
        unset($old[J6SourceRules::KEY], $old['input_hash'], $new[J6SourceRules::KEY], $new['input_hash']);
        self::assertSame($old, $new);
    }

    /** @param list<string> $expectedIds */
    private function assertSameAsLegacy(array $expectedIds, ?int $period = null, string $rules = J6SourceRules::LATEST): void
    {
        [$legacyRows, $legacyFindings] = $this->legacy($period, $rules);
        sort($expectedIds, SORT_NATURAL);
        self::assertSame($expectedIds, array_keys($legacyRows), 'Řádky starší čtečky');
        $hashes = [];
        foreach ([500, 1] as $limit) {
            [$rows, $findings] = $this->paged($limit, $period, $rules);
            self::assertSame($legacyRows, array_map(self::facts(...), $rows), 'Řádky, limit stránky ' . $limit);
            self::assertSame($legacyFindings, $findings, 'Zjištění, limit stránky ' . $limit);
            $hashes[$limit] = array_map(J6SourceFactProjection::hash(...), $rows);
        }
        self::assertSame($hashes[500], $hashes[1], 'Otisk faktů řádku nezávisí na stránce.');
    }

    private static function facts(array $row): array
    {
        $facts = array_intersect_key($row, array_flip(['id', 'amount_cents', 'activity', 'activity_kind_id', 'tax_regime', 'mandatory_non_deductible']));
        $facts['origin'] = (int) $row['origin']['line_id'];
        ksort($facts);
        return $facts;
    }

    /** Stránky bez verze pravidel (jen řádky a zjištění). */
    private function strip(array $paged): array
    {
        return [$paged[0], $paged[1]];
    }

    /** @return array{0: array<string,array>, 1: list<array{line_id:int,code:string}>} */
    private function paged(int $limit, ?int $period = null, string $rules = J6SourceRules::LATEST): array
    {
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $rows = $findings = [];
        $cursor = null;
        do {
            $page = $reader->page($this->supplier, $period ?? $this->period, $cursor, $limit, $limit === 1, $rules);
            foreach ($page->rows as $row) $rows[$row['id']] = $row;
            foreach ($page->findings as $finding) $findings[] = ['line_id' => (int) $finding['line_id'], 'code' => $finding['code']];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        ksort($rows, SORT_NATURAL);
        return [$rows, self::sorted($findings)];
    }

    private function legacy(?int $period = null, string $rules = J6SourceRules::LATEST): array
    {
        $snapshot = $this->legacySnapshot($period, $rules);
        $rows = [];
        foreach ($snapshot['sources'] as $row) $rows[$row['id']] = self::facts($row);
        ksort($rows, SORT_NATURAL);
        return [$rows, self::sorted(array_map(static fn (array $f): array => ['line_id' => (int) $f['line_id'], 'code' => $f['code']], $snapshot['findings']))];
    }

    private function legacySnapshot(?int $period = null, string $rules = J6SourceRules::LATEST): array
    {
        return $this->container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $period ?? $this->period, false, $rules);
    }

    /** Historie definice účtu od daného dne (dosavadní definice účtu s datem účinnosti, případně s jinou uznatelností). */
    private function defineAccount(string $account, string $from, ?string $deductibility = null): void
    {
        $row = $this->pdo->query("SELECT * FROM chart_of_accounts WHERE id = {$this->accounts[$account]}")->fetch(PDO::FETCH_ASSOC);
        if ($deductibility !== null) $row['tax_deductibility'] = $deductibility;
        $definition = AccountDefinitionRepository::definition($row);
        $this->pdo->prepare('INSERT INTO accounting_account_definition_history (supplier_id, account_id, effective_from, name, normal_side, tax_deductibility, is_active, definition_json, definition_hash, evidence, recorded_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))')->execute([$this->supplier, $this->accounts[$account], $from, ...array_values($definition),
            AccountDefinitionRepository::encode($definition), AccountDefinitionRepository::definitionHash($this->supplier, $this->accounts[$account], $from, $definition),
            'Syntetický test']);
    }

    /** Koncept se zmrazeným zdrojem podle dané verze pravidel (jen pole, která čte J6RevisionRules). */
    private function draftUnder(string $rules): array
    {
        $source = $this->container->get(NonprofitTaxSnapshotMaterializer::class)->materializeCurrent($this->supplier, $this->period, $rules);
        return ['supplier_id' => $this->supplier, 'period_id' => $this->period, 'source_manifest_id' => $source->id, 'source_input_hash' => $source->inputHash];
    }

    private static function sorted(array $findings): array
    {
        usort($findings, static fn (array $a, array $b): int => [$a['line_id'], $a['code']] <=> [$b['line_id'], $b['code']]);
        return $findings;
    }

    /**
     * Zaúčtovaný zápis: výnos 6xx na straně Dal proti 221, náklad 5xx na straně Má dáti proti 221 (s `$debit` jiná
     * protistrana). Řádek 5/6 s dimenzemi (hlavní činnost, druh, předmět daně) nebo bez nich. S `$reverses` je zápis
     * stornem daného zápisu (červené storno: stejné strany, záporné částky).
     */
    private function post(string $date, string $account, string $amount, bool $dimensions, ?string $debit = null, ?int $reverses = null, bool $red = false): int
    {
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description) VALUES(?,?,?,'manual','Syntetický zápis')")
            ->execute([$this->supplier, $date < '2027-01-01' ? $this->period : $this->next, $date]);
        $entry = (int) $this->pdo->lastInsertId();
        $revenue = str_starts_with($account, '6');
        $lines = $revenue ? [[$debit ?? '221', 'debit'], [$account, 'credit']] : [[$account, 'debit'], [$debit ?? '221', 'credit']];
        foreach ($lines as $no => [$code, $side]) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount,is_red_storno) VALUES(?,?,?,?,?,?,?)')
                ->execute([$this->supplier, $entry, $no + 1, $this->accounts[$code], $side, $amount, $red ? 1 : 0]);
            $line = (int) $this->pdo->lastInsertId();
            if ($dimensions && $code === $account) {
                foreach (['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $this->kind,
                    'tax_regime' => $this->catalog['tax_regime']['values']['subject']] as $axis => $value) {
                    $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")
                        ->execute([$this->supplier, $line, $this->catalog[$axis]['id'], $value]);
                }
            }
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NOW() WHERE id=?')->execute([$entry]);
        if ($reverses !== null) $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')->execute([$entry, $this->supplier, $reverses]);
        return $entry;
    }

    /** Ruční jednoduchý zápis: každá dvojice náklad (s dimenzemi) proti 221. @param list<array{string,string}> $pairs účet, částka */
    private function postPairs(string $date, array $pairs): int
    {
        $entry = $this->post($date, $pairs[0][0], $pairs[0][1], true);
        $this->pdo->exec("UPDATE journal_entry_lines SET pair_no=1 WHERE entry_id={$entry}");
        foreach (array_slice($pairs, 1) as $k => [$account, $amount]) {
            $source = $this->post($date, $account, $amount, true);
            $offset = 2 * ($k + 1);
            $this->pdo->exec("UPDATE journal_entry_lines SET entry_id={$entry}, line_no=line_no+{$offset}, pair_no=" . ($k + 2) . " WHERE entry_id={$source}");
            $this->pdo->exec("DELETE FROM journal_entries WHERE id={$source}");
        }
        return $entry;
    }

    private function fundLine(int $entry): int
    {
        return (int) $this->pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id={$entry} AND account_id={$this->accounts['911']}")->fetchColumn();
    }

    /** Řádek 5/6 dvojice zápisu. */
    private function pairLine(int $entry, int $pair): int
    {
        $id = $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id
            WHERE l.entry_id={$entry} AND l.pair_no={$pair} AND a.account_code='518'")->fetchColumn();
        self::assertNotFalse($id);
        return (int) $id;
    }

    /** Hromadně: zápisy 518/221 z 1. 2. se stornem celého zápisu ze 2. 2. (bez dimenzí). */
    private function manyPairs(int $count): void
    {
        foreach (array_chunk(range(1, $count), 1000) as $chunk) {
            $size = count($chunk);
            $ids = [];
            foreach (['2026-02-02' => ['credit', 'debit'], '2026-02-01' => ['debit', 'credit']] as $date => $sides) {
                $this->pdo->prepare('INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) VALUES '
                    . implode(',', array_fill(0, $size, "(?,?,?,'manual','Syntetický zápis',NOW())")))
                    ->execute(array_merge(...array_fill(0, $size, [$this->supplier, $this->period, $date])));
                $first = (int) $this->pdo->lastInsertId();
                $rows = [];
                for ($i = 0; $i < $size; ++$i) {
                    array_push($rows, $this->supplier, $first + $i, 1, $this->accounts['518'], $sides[0], '10.00',
                        $this->supplier, $first + $i, 2, $this->accounts['221'], $sides[1], '10.00');
                }
                $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES '
                    . implode(',', array_fill(0, 2 * $size, '(?,?,?,?,?,?)')))->execute($rows);
                $ids[] = $first;
            }
            [$reversal, $original] = $ids;
            $this->pdo->prepare('UPDATE journal_entries SET reversed_by=id-?+? WHERE supplier_id=? AND id BETWEEN ? AND ?')
                ->execute([$original, $reversal, $this->supplier, $original, $original + $size - 1]);
        }
    }

    /** Počet provedených dotazů spojení. */
    private function statements(): int
    {
        return (int) $this->pdo->query("SHOW SESSION STATUS LIKE 'Com_stmt_execute'")->fetch(PDO::FETCH_NUM)[1];
    }

    /** Ruční storno celého zápisu službou (zrcadlo převezme dimenze originálu). */
    private function reverse(int $entry, string $date): int
    {
        return $this->container->get(PostingService::class)->reverseManual($this->supplier, $entry,
            ['entry_date' => $date, 'posted_by' => $this->actor, 'user_id' => $this->actor]);
    }

    private function line(int $entry, string $account): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM journal_entry_lines WHERE supplier_id=? AND entry_id=? AND account_id=?');
        $stmt->execute([$this->supplier, $entry, $this->accounts[$account]]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(1, $ids);
        return (int) $ids[0];
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function http(string $method, string $path): array
    {
        $app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $this->container);
        \MyInvoice\Routes::register($app);
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, '/api/accounting/periods/' . $this->period . '/nonprofit-tax' . $path)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new EffectiveRole(125, 'Synthetic findings', 'staff', true,
                ['accounting' => 2, 'accounting.periods.close' => 2]))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier);
        $response = $app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
