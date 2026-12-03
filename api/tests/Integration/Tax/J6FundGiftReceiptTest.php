<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAssessmentSource;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Nonprofit\Capital\CapitalService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentConfirmationService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftQueryService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\J6FundingProjection;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Dar přijatý na fond 911 a zúčtovaný 911/648 v pozdějším roce (S8): rozhodnutí o daru patří
 * do období přijetí (§ 19b odst. 3, § 23 odst. 3 písm. a) bod 14 ZDP) a čerpání ho převezme
 * bez ohledu na postavení poplatníka v roce čerpání.
 */
final class J6FundGiftReceiptTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const EVIDENCE = 'Syntetický doklad';

    private ContainerInterface $container;
    private Connection $db;
    private PDO $pdo;
    private int $supplier;
    private int $actor;
    /** @var array<int,int> rok => období */
    private array $periods = [];
    private array $axes;
    private int $kind;
    private array $dimensions;
    private int $lastEvent = 0;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertSame((string) getenv('MYINVOICE_DB_NAME'), (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$this->supplier]);
        foreach ([2025, 2026, 2027] as $year) {
            $this->periods[$year] = $this->container->get(AccountingPeriodRepository::class)
                ->create($this->supplier, $year, $year . '-01-01', $year . '-12-31');
        }
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework)
            VALUES(?,'2025-01-01','cz_504')")->execute([$this->supplier]);
        $this->axes = $this->container->get(SystemDimensionCatalog::class)->ensureForFramework($this->supplier, '2025-01-01');
        $this->pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,'SPORT','Syntetická činnost')")
            ->execute([$this->axes['activity_kind']['id'], $this->supplier]);
        $this->kind = (int) $this->pdo->lastInsertId();
        $this->dimensions = [$this->axes['activity']['id'] => $this->axes['activity']['values']['main'],
            $this->axes['activity_kind']['id'] => $this->kind,
            $this->axes['tax_regime']['id'] => $this->axes['tax_regime']['values']['subject']];
        foreach (['221' => 'asset', '518' => 'expense', '911' => 'equity', '648' => 'revenue', '649' => 'revenue', '931' => 'equity', '901' => 'equity'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, $code, 'Syntetický účet ' . $code, $type]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testNonExemptGiftReceivedOnFundIsAddedInReceiptYearAndNotTaxedAgainWhenReleased(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $first = $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $rows = $this->rows($first);
        self::assertSame('receipt', $rows['line:' . $receipt]['kind']);
        self::assertSame('zdp_23_3a_14', $rows['line:' . $receipt]['classification']['legal_basis']);
        $bridge = $this->bridge($first);
        self::assertSame(5000000, $bridge['line_cents'][30]);
        self::assertSame(0, $bridge['line_cents'][10], 'Přijetí na fond nesmí změnit výsledek hospodaření.');

        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $second = $this->confirm(2026, 'non_vpp', [
            $this->costDecision($cost, 80000),
            $this->releaseDecision($release, $receipt, false),
        ]);
        $rows = $this->rows($second);
        self::assertSame('zdp_23_4d', $rows['line:' . $release]['classification']['legal_basis']);
        self::assertSame(-60000, $rows['line:' . $release]['adjustment_cents']);
        self::assertSame(80000, $rows['line:' . $cost]['deductible_cents'], 'Náklad hrazený ze zdaněného daru zůstává uznatelný.');
        $bridge = $this->bridge($second);
        self::assertSame(60000, $bridge['line_cents'][140]);
        self::assertArrayNotHasKey(30, $bridge['line_cents']);
    }

    public function testExemptGiftKeepsReceiptYearElectionInNonPublicBenefitYearAndMakesFundedCostNonDeductible(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $second = $this->confirm(2026, 'non_vpp', [
            $this->costDecision($cost, 80000),
            $this->releaseDecision($release, $receipt, true),
        ]);
        $rows = $this->rows($second);
        self::assertSame('exempt', $rows['line:' . $release]['classification']['regime']);
        self::assertSame('zdp_19b_2b_1_3', $rows['line:' . $release]['classification']['legal_basis']);
        self::assertSame(20000, $rows['line:' . $cost]['deductible_cents'], '§ 25 odst. 1 písm. i): čerpaná část nákladu je nedaňová.');
        self::assertSame(60000, $rows['line:' . $cost]['fund_exempt_cents']);
        $bridge = $this->bridge($second);
        self::assertSame(60000, $bridge['line_cents'][109]);
        self::assertSame(60000, $bridge['line_cents'][40]);
    }

    public function testReleaseCannotChangeTheReceiptYearElection(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2026, 'broad_vpp', [
            $this->costDecision($cost, 80000),
            $this->releaseDecision($release, $receipt, true, ['qualifying_purpose' => true, 'election_evidence' => self::EVIDENCE]),
        ]));
    }

    public function testReleaseWithoutReceiptYearAssessmentRequiresDocumentedTreatment(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp', [
            $this->costDecision($cost, 80000),
            $this->releaseDecision($release, $receipt, false),
        ]));
        $assessment = $this->confirm(2026, 'non_vpp', [
            $this->costDecision($cost, 80000),
            $this->releaseDecision($release, $receipt, false, [], self::EVIDENCE),
        ], 'documented');
        self::assertSame('zdp_23_4d', $this->rows($assessment)['line:' . $release]['classification']['legal_basis']);
    }

    public function testCapitalReleaseMustReferenceItsOwnReceiptAndGiftReleaseMustReferenceAReceipt(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $other = $this->receive('2025-04-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->receiptDecision($other, false)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp', [
            $this->costDecision($cost, 80000),
            $this->releaseDecision($release, $other, false),
        ]));
        $plain = $this->releaseDecision($release, $receipt, false);
        unset($plain['payload']['facts']['receipt']);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp', [
            $this->costDecision($cost, 80000), $plain,
        ]));
    }

    public function testExemptReceiptRequiresPublicBenefitStatusOfReceiptYear(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->expectFailure('nonprofit_tax_facts_incomplete',
            fn () => $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, true)]));
        $assessment = $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false, true)]);
        $row = $this->rows($assessment)['line:' . $receipt];
        self::assertSame('zdp_23_3a_14_asset', $row['classification']['legal_basis']);
        self::assertArrayNotHasKey(30, $this->bridge($assessment)['line_cents'], 'Účelový dar na hmotný majetek se v roce přijetí nepřičítá.');
    }

    public function testAssetPurposeGiftNotAddedOnReceiptIsTaxedWhenReleasedAndCannotBeReleasedAsAlreadyTaxed(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false, true)]);
        $fundLine = $this->post('2026-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');

        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false)], 'already-taxed'));
        $assessment = $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false, ['asset_purpose' => true])], 'asset');
        $row = $this->rows($assessment)['line:' . $release];
        self::assertSame(['subject', 'return', 'zdp_23_3a_14_asset'], [$row['classification']['regime'],
            $row['classification']['method'], $row['classification']['legal_basis']]);
        self::assertSame(0, $row['adjustment_cents'], 'Zúčtování daru na majetek je zdanitelný výnos.');
        self::assertArrayNotHasKey(140, $this->bridge($assessment)['line_cents']);

        // Potvrzené čerpání drží účelové určení: rok přijetí ho už změnit nesmí (dar by unikl zdanění).
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false, false)], 'asset-change'));
    }

    public function testProfitAllocationToFundIsNotAReceiptAndReceiptReversalNetsOut(): void
    {
        $profit = $this->post('2025-02-01', [['931', 'debit', '700.00'], ['911', 'credit', '700.00']], 'profit_distribution');
        $profitReversal = $this->post('2025-02-05', [['931', 'credit', '700.00'], ['911', 'debit', '700.00']]);
        $this->reverse($profit, $profitReversal);
        $receipt = $this->receive('2025-03-01', '1000.00');
        $reversal = $this->post('2025-03-05', [['221', 'credit', '1000.00'], ['911', 'debit', '1000.00']]);
        $this->reverse($receipt, $reversal);
        $draft = $this->draft(2025, 'broad_vpp');
        $rows = $this->container->get(J6AssessmentDraftQueryService::class)->sourcePage($draft)['rows'];
        $amounts = [];
        foreach ($rows as $row) $amounts[$row['id']] = [$row['kind'], $row['amount_cents']];
        self::assertSame(['line:' . $receipt => ['receipt', 100000], 'line:' . $reversal => ['receipt', -100000]], $amounts);
        // Storno je týž dar: jiná volba než u stornovaného přijetí by základ jen přesunula.
        self::assertSame($receipt, array_column($rows, null, 'id')['line:' . $reversal]['origin']['line_id']);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'broad_vpp',
            [$this->receiptDecision($receipt, false), $this->receiptDecision($reversal, true)], 'split'));
    }

    public function testManualReleaseOnFundReleaseAccountTakesOverReceiptDecisionAcrossPageBoundary(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $fundLine = $this->post('2026-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');

        // Stránka po jednom řádku: debet fondu je na předchozí stránce než výnos 648.
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $first = $reader->page($this->supplier, $this->periods[2026], null, 1);
        self::assertSame([], $first->rows);
        $second = $reader->page($this->supplier, $this->periods[2026], $first->nextCursor, 1);
        self::assertSame(['mode' => 'manual', 'fund_line_id' => $fundLine], $second->rows[0]['fund_release']);
        $whole = $reader->page($this->supplier, $this->periods[2026], null, 500);
        self::assertSame($second->rows[0]['fund_release'], $whole->rows[0]['fund_release']);

        // Bez řádku přijetí by čerpání nešlo spárovat s volbou ani částkou přijetí, samotné doložení nestačí.
        $unpaired = $this->releaseDecision($release, $receipt, false, [], self::EVIDENCE);
        unset($unpaired['payload']['facts']['receipt']['line_id']);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp', [$unpaired], 'unpaired'));

        $assessment = $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false)]);
        $rows = $this->rows($assessment);
        self::assertSame('zdp_23_4d', $rows['line:' . $release]['classification']['legal_basis']);
        self::assertSame(30000, $this->bridge($assessment)['line_cents'][140]);
    }

    public function testManualReleaseWithRevenueLineBeforeFundLineAcrossPageBoundary(): void
    {
        $fundLine = $this->post('2026-04-01', [['648', 'credit', '300.00'], ['911', 'debit', '300.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');
        self::assertLessThan($fundLine, $release);
        $first = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2026], null, 1);
        self::assertSame('line:' . $release, $first->rows[0]['id']);
        self::assertSame(['mode' => 'manual', 'fund_line_id' => $fundLine], $first->rows[0]['fund_release']);
    }

    public function testRevenueOutsideFundReleaseAccountCannotReferenceFundReceipt(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $fundLine = $this->post('2026-04-01', [['911', 'debit', '300.00'], ['649', 'credit', '300.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '649');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false)]));
    }

    public function testDocumentedManualMethodAssessesReceiptAndTakesItOverOnRelease(): void
    {
        $method = ['mode' => 'documented_manual', 'valid_from' => '2027-01-01', 'valid_to' => '2027-12-31',
            'evidence' => self::EVIDENCE, 'legal_basis' => 'Syntetický doložený postup'];
        $receipt = $this->receive('2027-02-01', '1000.00');
        $fundLine = $this->post('2027-05-01', [['911', 'debit', '400.00'], ['648', 'credit', '400.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');
        $assessment = $this->confirm(2027, 'narrow_vpp', [
            ['source_id' => 'line:' . $receipt, 'payload' => ['title' => 'gift', 'evidence' => self::EVIDENCE,
                'legal_basis' => 'Syntetické přičtení daru', 'final_regime' => 'subject', 'final_method' => 'unbooked_addition',
                'facts' => ['claim_exemption' => false]]],
            $this->releaseDecision($release, $receipt, false),
        ], 'manual', $method);
        $rows = $this->rows($assessment);
        self::assertSame(['subject', 'unbooked_addition'], [$rows['line:' . $receipt]['classification']['regime'], $rows['line:' . $receipt]['classification']['method']]);
        self::assertSame('zdp_23_4d', $rows['line:' . $release]['classification']['legal_basis']);
        self::assertSame(-40000, $rows['line:' . $release]['adjustment_cents']);

        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2027, 'narrow_vpp', [
            ['source_id' => 'line:' . $receipt, 'payload' => ['title' => 'gift', 'evidence' => self::EVIDENCE,
                'legal_basis' => 'Syntetický rozpor', 'final_regime' => 'subject', 'final_method' => 'return',
                'facts' => ['claim_exemption' => false]]],
            $this->releaseDecision($release, $receipt, false),
        ], 'manual-invalid', $method));
    }

    public function testControlledReversalOfExemptCapitalReleaseRestoresCostDeductibility(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $preview = $capital->previewReverse($this->supplier, $this->lastEvent, '2026-06-10');
        $reverse = $capital->confirmReverse($this->supplier, $this->lastEvent, '2026-06-10', $preview['input_hash'],
            self::EVIDENCE, 'fund-reverse-' . $receipt, $this->actor);
        $reverseLine = $this->lineOf((int) $reverse['entry_id'], '648');
        self::assertNotSame(0, $reverseLine);

        $assessment = $this->confirm(2026, 'non_vpp', [
            $this->costDecision($cost, 80000),
            $this->releaseDecision($release, $receipt, true),
            $this->releaseDecision($reverseLine, $receipt, true),
        ]);
        $rows = $this->rows($assessment);
        self::assertSame(-60000, $rows['line:' . $reverseLine]['amount_cents']);
        self::assertSame('reverse', $rows['line:' . $reverseLine]['fund_release']['operation']);
        self::assertSame(80000, $rows['line:' . $cost]['deductible_cents'], 'Stornované čerpání náklad nekryje.');
        self::assertArrayNotHasKey('fund_exempt_cents', $rows['line:' . $cost]);
        self::assertSame(0, $this->bridge($assessment)['line_cents'][109] ?? 0);
    }

    public function testReversedManualReleaseTakesOverReceiptDecisionAndIsNotAReceipt(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        $fundLine = $this->post('2026-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');
        $returned = $this->post('2026-04-05', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']]);
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')
            ->execute([$this->entryOf($returned), $this->supplier, $this->entryOf($fundLine)]);
        $reverseLine = $this->lineOf($this->entryOf($returned), '648');

        $rows = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2026], null, 500)->rows;
        $byId = array_column($rows, null, 'id');
        self::assertArrayNotHasKey('line:' . $returned, $byId, 'Vrácení zúčtování do fondu není přijetí daru.');
        self::assertSame(['mode' => 'manual', 'fund_line_id' => $returned], $byId['line:' . $reverseLine]['fund_release']);

        $assessment = $this->confirm(2026, 'non_vpp', [
            $this->releaseDecision($release, $receipt, true),
            $this->releaseDecision($reverseLine, $receipt, true),
        ]);
        self::assertSame(0, array_sum(array_column($this->rows($assessment), 'adjustment_cents')));
        self::assertSame(0, $this->bridge($assessment)['line_cents'][109] ?? 0);
    }

    public function testCapitalReleaseOfGiftCannotBeAssessedUnderAnotherTitle(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2026, 'non_vpp', [
            $this->costDecision($cost, 80000),
            ['source_id' => 'line:' . $release, 'payload' => ['title' => 'other_taxable', 'evidence' => self::EVIDENCE, 'facts' => []]],
        ]));
    }

    public function testReleasesOfAllYearsCannotExceedReceiptAndReversedReceiptCannotBeReleased(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $other = $this->receive('2025-05-01', '700.00');
        $reversal = $this->post('2025-05-05', [['221', 'credit', '700.00'], ['911', 'debit', '700.00']]);
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')
            ->execute([$this->entryOf($reversal), $this->supplier, $this->entryOf($other)]);
        $first = $this->lineOf($this->entryOf($this->post('2025-06-01', [['911', 'debit', '600.00'], ['648', 'credit', '600.00']])), '648');
        $decisions = [$this->receiptDecision($receipt, false), $this->receiptDecision($other, false),
            $this->receiptDecision($reversal, false), $this->releaseDecision($first, $receipt, false)];
        $this->confirm(2025, 'broad_vpp', $decisions);
        // Nová revize téhož období své čerpání nahrazuje, nesčítá.
        $this->confirm(2025, 'broad_vpp', $decisions, 'again');
        $second = $this->lineOf($this->entryOf($this->post('2026-04-01', [['911', 'debit', '600.00'], ['648', 'credit', '600.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete',
            fn () => $this->confirm(2026, 'non_vpp', [$this->releaseDecision($second, $receipt, false)], 'over'));
        $this->expectFailure('nonprofit_tax_facts_incomplete',
            fn () => $this->confirm(2026, 'non_vpp', [$this->releaseDecision($second, $other, false)], 'reversed'));    }

    public function testPairReversalOfReceiptIsDeductedAndCannotBeReleased(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $correction = $this->post('2025-03-05', [['911', 'debit', '1000.00'], ['221', 'credit', '1000.00']]);
        $this->pdo->prepare('UPDATE journal_entry_lines SET pair_no=1 WHERE supplier_id=? AND entry_id IN (?,?)')
            ->execute([$this->supplier, $this->entryOf($receipt), $this->entryOf($correction)]);
        $this->pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?,?,1,?,1)')
            ->execute([$this->supplier, $this->entryOf($receipt), $this->entryOf($correction)]);
        $rows = array_column($this->container->get(NonprofitTaxSnapshotBatchReader::class)
            ->page($this->supplier, $this->periods[2025], null, 500)->rows, null, 'id');
        self::assertSame(['receipt', -100000, $receipt], [$rows['line:' . $correction]['kind'],
            $rows['line:' . $correction]['amount_cents'], $rows['line:' . $correction]['origin']['line_id']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->receiptDecision($correction, false)]);

        $release = $this->lineOf($this->entryOf($this->post('2026-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete',
            fn () => $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false)]));
    }

    public function testReceiptReversedInLaterYearIsNotBridgedAsNegativeAddition(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $reversal = $this->post('2026-02-01', [['221', 'credit', '1000.00'], ['911', 'debit', '1000.00']]);
        $this->reverse($receipt, $reversal);
        $assessment = $this->confirm(2026, 'non_vpp', [$this->receiptDecision($reversal, false)]);
        try {
            $this->bridge($assessment);
            self::fail('Záporný ř. 30 nesmí projít do přiznání.');
        } catch (TaxReturnException $failure) {
            self::assertSame('nonprofit_dppo_bridge_invalid', $failure->errorCode);
            self::assertStringContainsString('řádku 30', $failure->getMessage());
        }
    }

    public function testLegacyAssessmentRefusesFundReceiptsAndCapitalReleases(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $manual = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $returned = $this->post('2025-04-05', [['648', 'debit', '100.00'], ['911', 'credit', '100.00']]);
        $investment = $this->post('2025-05-01', [['901', 'debit', '200.00'], ['649', 'credit', '200.00']]);
        $findings = $this->container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->periods[2025])['findings'];
        $fund = array_values(array_filter($findings, static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_')));
        self::assertSame([
            ['line_id' => $receipt, 'code' => 'fund_receipt_requires_paged'],
            ['line_id' => $this->lineOf($this->entryOf($manual), '648'), 'code' => 'fund_release_requires_paged'],
            ['line_id' => $this->lineOf($this->entryOf($returned), '648'), 'code' => 'fund_release_requires_paged'],
        ], $fund, 'Investiční zdroj 901/649 ani vrácení zúčtování do fondu nejsou přijetím na fond.');
        self::assertNotSame(0, $investment);
    }

    private function receive(string $date, string $amount): int
    {
        return $this->post($date, [['221', 'debit', $amount], ['911', 'credit', $amount]]);
    }

    /** @param list<array{0:string,1:string,2:string}> $lines @return int id posledního řádku 911 (jinak posledního řádku) */
    private function post(string $date, array $lines, string $sourceType = 'manual'): int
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
        $stmt = $this->pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.entry_id=? ORDER BY a.account_code='911' DESC, l.id DESC LIMIT 1");
        $stmt->execute([$this->supplier, $entry]);
        return (int) $stmt->fetchColumn();
    }

    private function reverse(int $originalLine, int $reversalLine): void
    {
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')
            ->execute([$this->entryOf($reversalLine), $this->supplier, $this->entryOf($originalLine)]);
    }

    private function lineOf(int $entry, string $account): int
    {
        $stmt = $this->pdo->prepare('SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code=?');
        $stmt->execute([$this->supplier, $entry, $account]);
        return (int) $stmt->fetchColumn();
    }

    private function entryOf(int $line): int
    {
        return (int) $this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id=' . $line)->fetchColumn();
    }

    /** @return array{0:int,1:int} řádek nákladu, řádek výnosu 648 z čerpání */
    private function releaseThroughCapital(int $receipt, string $costDate, string $costAmount, int $releaseCents): array
    {
        $cost = $this->post($costDate, [['518', 'debit', $costAmount], ['221', 'credit', $costAmount]]);
        $stmt = $this->pdo->prepare('SELECT l.id FROM journal_entry_lines l WHERE l.supplier_id=? AND l.entry_id=? AND l.side=? LIMIT 1');
        $stmt->execute([$this->supplier, $this->entryOf($cost), 'debit']);
        $cost = (int) $stmt->fetchColumn();
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $policy = ['kind' => 'fund', 'source_line_id' => $receipt, 'asset_id' => null, 'provider_id' => null,
            'revenue_tax_regime_id' => $this->axes['tax_regime']['values']['subject'], 'title' => 'Syntetický dar',
            'purpose' => 'Syntetický účel', 'evidence' => self::EVIDENCE, 'decision_authority' => 'Syntetický orgán',
            'valid_from' => '2025-01-01', 'valid_to' => '2030-12-31', 'activity_kind_ids' => [$this->kind], 'account_prefixes' => ['518']];
        $preview = $capital->previewSource($this->supplier, $policy);
        $source = $capital->confirmSource($this->supplier, $policy, $preview['input_hash'], self::EVIDENCE, 'fund-source-' . $receipt, $this->actor);
        $preview = $capital->previewFund($this->supplier, $source['id'], $cost, $releaseCents, $costDate);
        $event = $capital->confirmFund($this->supplier, $source['id'], $cost, $releaseCents, $costDate, $preview['input_hash'],
            self::EVIDENCE, 'fund-use-' . $receipt, $this->actor);
        $this->lastEvent = (int) $event['id'];
        $stmt = $this->pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            JOIN nonprofit_capital_events ev ON ev.supplier_id=l.supplier_id AND ev.entry_id=l.entry_id
            WHERE l.supplier_id=? AND ev.source_id=? AND a.account_code='648'");
        $stmt->execute([$this->supplier, $source['id']]);
        self::assertNotEmpty($event);
        return [$cost, (int) $stmt->fetchColumn()];
    }

    private function receiptDecision(int $line, bool $exempt, bool $asset = false): array
    {
        $facts = ['claim_exemption' => $exempt];
        $facts += $exempt ? ['qualifying_purpose' => true, 'election_evidence' => self::EVIDENCE]
            : ['asset_purpose' => $asset, 'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => self::EVIDENCE];
        return ['source_id' => 'line:' . $line, 'payload' => ['title' => 'gift', 'evidence' => self::EVIDENCE, 'facts' => $facts]];
    }

    private function releaseDecision(int $line, int $receipt, bool $exempt, array $extra = [], ?string $documented = null): array
    {
        $reference = ['line_id' => $receipt] + ($documented === null ? [] : ['treatment_evidence' => $documented]);
        return ['source_id' => 'line:' . $line, 'payload' => ['title' => 'gift', 'evidence' => self::EVIDENCE,
            'facts' => ['claim_exemption' => $exempt, 'receipt' => $reference] + $extra + ($exempt ? [] : ['asset_purpose' => false])]];
    }

    private function costDecision(int $line, int $deductible): array
    {
        return ['source_id' => 'line:' . $line, 'payload' => ['title' => 'cost', 'evidence' => self::EVIDENCE,
            'legal_basis' => 'zdp_24_1', 'deductible_cents' => $deductible]];
    }

    private function draft(int $year, string $profile): J6DraftContext
    {
        $draft = $this->container->get(J6AssessmentDraftService::class)->openCurrent($this->supplier, $this->periods[$year],
            ['kind' => $profile, 'evidence' => self::EVIDENCE], null, $this->actor);
        return new J6DraftContext($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
    }

    /** @param list<array{source_id:string,payload:array}> $decisions @return array{supplier_id:int,id:int,period_id:int} */
    private function confirm(int $year, string $profile, array $decisions, string $key = 'confirm', ?array $method = null): array
    {
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $header = $method === null ? ['kind' => $profile, 'evidence' => self::EVIDENCE]
            : ['kind' => 'documented', 'entity_kind' => $profile, 'evidence' => self::EVIDENCE];
        $draft = $drafts->openCurrent($this->supplier, $this->periods[$year], $header, $method, $this->actor);
        $draft = $drafts->patchDecisions($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $decisions, [], $this->actor);
        $draft = $drafts->patchActivities($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'],
            [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
        $context = new J6DraftContext($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
        $head = $this->pdo->prepare("SELECT MAX(id) FROM nonprofit_tax_assessments WHERE supplier_id=? AND period_id=? AND status='confirmed'");
        $head->execute([$this->supplier, $this->periods[$year]]);
        $previous = $head->fetchColumn();
        $completion = $this->container->get(J6AssessmentConfirmationService::class)->confirm($context,
            'fund-gift-' . $year . '-' . $key . '-' . $this->supplier, self::EVIDENCE, $previous === null || $previous === false ? null : (int) $previous);
        return ['supplier_id' => $this->supplier, 'id' => $completion->assessmentId, 'period_id' => $this->periods[$year]];
    }

    /** @return array<string,array<string,mixed>> */
    private function rows(array $assessment): array
    {
        $revision = null;
        foreach ($this->container->get(NonprofitTaxAssessmentRepository::class)->confirmedHistory($this->supplier) as $candidate) {
            if ((int) $candidate['id'] === $assessment['id']) $revision = $candidate;
        }
        self::assertNotNull($revision);
        $rows = [];
        foreach ($this->container->get(J6FundingProjection::class)->resultPages($revision) as $page) {
            foreach ($page as $row) $rows[$row['id']] = $row;
        }
        return $rows;
    }

    private function bridge(array $assessment): array
    {
        $view = $this->container->get(NonprofitDppoAssessmentSource::class)->currentView($this->supplier, $assessment['period_id']);
        self::assertSame($assessment['id'], (int) $view['id']);
        return (new NonprofitDppoClassificationBridge())->build($view['result']);
    }

    private function expectFailure(string $code, callable $action): void
    {
        try {
            $action();
            self::fail('Očekávaná chyba ' . $code . ' nenastala.');
        } catch (NonprofitTaxAssessmentException $failure) {
            self::assertSame($code, $failure->errorCode, $failure->getMessage());
        }
    }
}
