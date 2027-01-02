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
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotHasher;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotMaterializer;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentGuard;
use MyInvoice\Service\Nonprofit\Funding\FundingAssessmentEvidence;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentWithdrawalService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoDataProvider;
use MyInvoice\Service\Tax\Nonprofit\NonprofitFundOpening;
use MyInvoice\Service\Tax\Nonprofit\NonprofitFundDecreases;
use MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\TaxConstants;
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
    use \MyInvoice\Tests\Support\LegacyBaseRevisionTrait;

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
    /** Dočasný adresář mezipaměti historie nabídky přijetí (J6HistoryProjectionCache), ne skutečné úložiště. */
    private string $historyDirectory;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->historyDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'j6-history-' . bin2hex(random_bytes(6));
        $this->container->set(\MyInvoice\Service\Tax\Nonprofit\J6HistoryProjectionCache::class,
            new \MyInvoice\Service\Tax\Nonprofit\J6HistoryProjectionCache($this->historyDirectory));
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
        foreach (['221' => 'asset', '518' => 'expense', '911' => 'equity', '648' => 'revenue', '649' => 'revenue', '931' => 'equity', '901' => 'equity', '602' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, $code, 'Syntetický účet ' . $code, $type]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        // Dočasný adresář mezipaměti historie nabídky přijetí.
        if (isset($this->historyDirectory)) {
            foreach (glob($this->historyDirectory . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
            foreach (glob($this->historyDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $directory) @rmdir($directory);
            @rmdir($this->historyDirectory);
        }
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

    /**
     * Čerpání osvobozeného daru na náklad, který je zdrojem společné alokace: zdroj s kompenzací tvoří neutrální pool
     * a do podkladu nevstupuje (náklad nesou cíle), takže posouzení čerpání nemá na co uplatnit a odmítne ho 422.
     * Modul fondů alokovaný náklad zatím neodmítá (opačné pořadí ano: alokace odmítne zápis s čerpáním);
     * bezpečné selhání místo dvojího započtení nákladu, vazba čerpání na cíle alokace je mimo rozsah.
     */
    public function testExemptReleaseOnJointAllocationSourceIsRefused(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        $entry = $this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']]);
        $stmt = $this->pdo->prepare("SELECT l.id FROM journal_entry_lines l WHERE l.supplier_id=? AND l.entry_id=? AND l.side='debit' LIMIT 1");
        $stmt->execute([$this->supplier, $this->entryOf($entry)]);
        $cost = (int) $stmt->fetchColumn();
        $batch = $this->allocateJointly($cost);
        [, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000, costLine: $cost);
        $rows = $this->readerRows(2026);
        self::assertArrayNotHasKey('line:' . $cost, $rows, 'Zdroj alokace (neutrální pool) do podkladu nevstupuje.');
        self::assertSame($cost, $rows['line:' . $release]['fund_release']['cost_line_id'] ?? null);
        $stmt = $this->pdo->prepare("SELECT id FROM journal_entry_lines WHERE supplier_id=? AND entry_id=? AND line_no>0 ORDER BY line_no");
        $stmt->execute([$this->supplier, $batch['journal_entry_id']]);
        $targets = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        try {
            $this->confirm(2026, 'non_vpp', [$this->costDecision($targets[0], 48000), $this->costDecision($targets[1], 32000),
                $this->releaseDecision($release, $receipt, true)]);
            self::fail('Čerpání na zdroj alokace muselo posouzení odmítnout.');
        } catch (NonprofitTaxAssessmentException $failure) {
            self::assertSame(['nonprofit_tax_facts_incomplete', 422, 'Náklad hrazený z osvobozeného daru z fondu není součástí posouzení.'],
                [$failure->errorCode, $failure->httpStatus, $failure->getMessage()]);
        }
    }

    /**
     * Starší data: alokace zúčtování fondu (D 911 / C 648) zrušená v jiném období (dnes modul alokací takové zrušení
     * odmítne). J6 zdroj v roce alokace ověřuje proti deníku i u zúčtování fondu (alokaci vynechá až potom): beze změny
     * zdroje obě verze pravidel rok alokace přečtou, po změně částky zdroje obě odmítnou 409 stejně jako u platné alokace.
     */
    public function testReleaseSourceOfAllocationCancelledInOtherPeriodIsVerified(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        $entry = $this->entryOf($this->post('2026-04-01', [['221', 'debit', '300.00'], ['648', 'credit', '300.00']]));
        $release = $this->lineOf($entry, '648');
        $batch = $this->allocateJointly($release);
        $this->pdo->prepare("UPDATE journal_entry_lines SET account_id=(SELECT id FROM chart_of_accounts WHERE supplier_id=? AND account_code='911')
            WHERE supplier_id=? AND entry_id=? AND id<>?")->execute([$this->supplier, $this->supplier, $entry, $release]);
        $this->jointAllocations()->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01', 'reason' => 'Syntetická oprava', 'idempotency_key' => 'c']);
        $this->pdo->prepare('UPDATE journal_entries e JOIN joint_allocation_cancellations c ON c.supplier_id=e.supplier_id AND c.reversal_entry_id=e.id
            SET e.entry_date=?, e.period_id=? WHERE c.supplier_id=? AND c.batch_id=?')->execute(['2027-02-01', $this->periods[2027], $this->supplier, $batch['id']]);
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        foreach ([J6SourceRules::FUND_GIFTS, J6SourceRules::LATEST] as $rules) $reader->page($this->supplier, $this->periods[2026], null, 500, rules: $rules);
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=280 WHERE supplier_id=? AND entry_id=?')->execute([$this->supplier, $entry]);
        foreach ([J6SourceRules::FUND_GIFTS, J6SourceRules::LATEST] as $rules) {
            try {
                $reader->page($this->supplier, $this->periods[2026], null, 500, rules: $rules);
                self::fail('Změněný zdroj J6 odmítne: ' . $rules);
            } catch (NonprofitTaxAssessmentException $changed) {
                self::assertSame('nonprofit_tax_joint_changed', $changed->errorCode, $rules);
            }
        }
    }

    /**
     * Dřívější alokace ručního zúčtování fondu (D 911 / C 648): modul alokací ji už nepřipustí, dřívější ale mohla vzniknout
     * (simulace jako v JointAllocationFundReleaseTest: alokovat běžný výnos 648, pak účet protistrany v datech přepnout na
     * fond). Podle pravidel s dary přes fond do posouzení nevstupuje: zdroj zůstává zúčtováním fondu a kompenzace, cíle i jejich
     * zrušení se vynechají ve všech letech, i u loňského zúčtování, zrušení v témže roce a zrušení přes rok provedeného před
     * omezením (simulace: zrušit v období alokace, pak zápis zrušení v datech přesunout). Podle pravidel bez darů přes fond
     * je 648 běžný výnos a cíle se zachytí. Pravidla fund-gifts.v1 i cancelled-allocations.v1 čtou stejně (assertFundAllocationLeftOut).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('earlierJointReleaseCancellation')]
    public function testEarlierJointAllocationOfFundReleaseIsLeftOutOfAssessment(?string $cancelOn, string $releasedOn): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        $entry = $this->entryOf($this->post($releasedOn, [['221', 'debit', '300.00'], ['648', 'credit', '300.00']]));
        $release = $this->lineOf($entry, '648');
        $batch = $this->allocateJointly($release);
        $this->pdo->prepare("UPDATE journal_entry_lines SET account_id=(SELECT id FROM chart_of_accounts WHERE supplier_id=? AND account_code='911')
            WHERE supplier_id=? AND entry_id=? AND id<>?")->execute([$this->supplier, $this->supplier, $entry, $release]);
        $fundLine = $this->lineOf($entry, '911');
        $releaseYear = (int) substr($releasedOn, 0, 4);
        $years = [2026 => true];
        if ($cancelOn === null) {
            foreach (['source', 'summary'] as $route) {
                [$status] = $this->http('/periods/' . $this->periods[2026] . '/nonprofit-tax/' . $route, []);
                self::assertSame(200, $status, $route);
            }
            // Podle pravidel bez darů přes fond je 648 běžný výnos (fundReleases neběží) a cíle se zachytí.
            $page = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2026], null, 500,
                rules: \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules::BASE);
            self::assertCount(2, array_filter($page->rows, static fn (array $row): bool => ($row['allocation']['role'] ?? null) === 'target'));
        } else {
            $allocations = new \MyInvoice\Service\Accounting\Allocation\JointAllocationService($this->db, new \MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter(
                $this->container->get(\MyInvoice\Repository\JournalEntryRepository::class)));
            if ($cancelOn >= '2027-01-01') {
                try {
                    $allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => $cancelOn, 'reason' => 'Syntetická oprava',
                        'idempotency_key' => 'joint-cancel']);
                    self::fail('Zrušení alokace zúčtování fondu v jiném období modul alokací odmítá.');
                } catch (\MyInvoice\Service\Accounting\Allocation\JointAllocationException $refused) {
                    self::assertSame('allocation_fund_release_cancel_period', $refused->errorCode);
                }
            }
            $allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
                'reason' => 'Syntetická oprava', 'idempotency_key' => 'joint-cancel-old']);
            if ($cancelOn >= '2027-01-01') {
                $this->pdo->prepare('UPDATE journal_entries e JOIN joint_allocation_cancellations c ON c.supplier_id=e.supplier_id AND c.reversal_entry_id=e.id
                    SET e.entry_date=?, e.period_id=? WHERE c.supplier_id=? AND c.batch_id=?')->execute([$cancelOn, $this->periods[2027], $this->supplier, $batch['id']]);
                $this->pdo->prepare('UPDATE joint_allocation_cancellations SET target_date=? WHERE supplier_id=? AND batch_id=?')
                    ->execute([$cancelOn, $this->supplier, $batch['id']]);
                $years[2027] = true;
            }
        }
        $years[$releaseYear] = true;
        foreach (array_keys($years) as $year) {
            $this->assertFundAllocationLeftOut($year, $year === $releaseYear ? [$release] : [], $release, $fundLine);
        }
    }

    /**
     * Revize potvrzená podle dřívějších pravidel (fund-gifts.v1, base) v roce s alokací zrušenou v témže roce se ověřuje podle své verze
     * a beze změny dat platí dál, v otevřeném i uzamčeném období (bez upozornění). Až oprava zdroje zrušené dávky, po které
     * ji podle její verze ověřit nejde (409), ji v otevřeném období převede na nejnovější pravidla
     * (J6RevisionRules::forRevision): zastará a potvrdí se znovu, místo aby kontrolu uzávěrky blokovala 409.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('earlierRules')]
    public function testRevisionUnderEarlierRulesWithCancelledAllocationIsReassessedAfterItsSourceChanges(string $earlierRules): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $batch = $this->allocateJointly($cost);
        $this->jointAllocations()->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'joint-cancel']);
        $earlier = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2026], null, 500,
            rules: $earlierRules)->rows;
        self::assertCount(7, $earlier, 'Podle dřívějších pravidel vstupuje zdroj, kompenzace, cíle i jejich zrušení.');
        $decisions = array_map(fn (array $row): array => $this->costDecision($row['line_id'], $row['amount_cents']), $earlier);
        $revision = $this->confirm(2026, 'narrow_vpp', $decisions, 'earlier', via: $this->rulesContainer($earlierRules));
        $manifest = $this->pdo->prepare('SELECT m.header_json FROM nonprofit_tax_assessments a
            JOIN nonprofit_tax_snapshot_manifests m ON m.supplier_id=a.supplier_id AND m.id=a.source_manifest_id WHERE a.supplier_id=? AND a.id=?');
        $manifest->execute([$this->supplier, $revision['id']]);
        self::assertSame($earlierRules, J6SourceRules::of(json_decode((string) $manifest->fetchColumn(), true)));
        $rules = $this->container->get(J6RevisionRules::class);
        $latest = fn (): array => $this->container->get(NonprofitTaxAssessmentRepository::class)->latest($this->supplier, $this->periods[2026], false);
        // Bez revize vrací pravidla bez čtení období i v kontejneru se starší verzí (dřív null jako revize).
        set_error_handler(static fn (int $no, string $message): never => throw new \ErrorException($message, 0, $no));
        try {
            self::assertSame(J6SourceRules::LATEST, $this->rulesContainer($earlierRules)->get(J6RevisionRules::class)->forRevision(null));
        } finally {
            restore_error_handler();
        }
        $check = fn (): array => $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2026], true);
        self::assertSame($earlierRules, $rules->forRevision($latest()));
        self::assertSame([[], []], [$check()['findings'], $check()['warnings']], 'Otevřené období: revize beze změny dat platí.');
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2026]]);
        self::assertSame($earlierRules, $rules->forRevision($latest()));
        self::assertFalse($rules->outdated($latest()));
        self::assertSame([[], []], [$check()['findings'], $check()['warnings']], 'Uzamčené období: platí, bez upozornění.');
        $this->pdo->prepare("UPDATE accounting_periods SET status='open' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2026]]);
        self::assertSame(['line:' . $cost], array_keys($this->readerRows(2026)), 'Nové zachycení zrušenou dávku vyřadí.');

        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount+1 WHERE supplier_id=? AND entry_id=?')->execute([$this->supplier, $this->entryOf($cost)]);
        self::assertSame(J6SourceRules::LATEST, $rules->forRevision($latest()));
        self::assertSame([['code' => 'assessment_stale']], $check()['findings'], 'Oprava zdroje revizi jen nechá zastaralou, bez 409.');
        // Historie financování dalšího roku ověřuje revizi stejným pravidlem (J6CurrentFundingEvidenceProvider): bez 409.
        $history = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentFundingEvidenceProvider::class)->fundingHistoryPages(
            new \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReadContext($this->supplier, $this->periods[2027], \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReadMode::CURRENT, currentRead: true));
        self::assertSame([], array_filter(array_merge([], ...iterator_to_array($history, false)), static fn (array $row): bool => $row['current'] === true),
            'Revize 2026 po opravě zdroje není aktuální, historie ji čte bez chyby.');
        $this->confirm(2026, 'narrow_vpp', [$this->costDecision($cost, 80100)], 'latest');
        self::assertSame([[], []], [$check()['findings'], $check()['warnings']], 'Nové potvrzení podle nejnovějších pravidel platí.');
    }

    /** @return array<string,array{string}> */
    public static function earlierRules(): array
    {
        return ['fund-gifts.v1' => [J6SourceRules::FUND_GIFTS], 'base' => [J6SourceRules::BASE]];
    }

    /** Revize podle fund-gifts.v1 v otevřeném období bez zrušené alokace (alokace platí) se ověřuje podle své verze a platí. */
    public function testRevisionUnderEarlierRulesWithoutCancelledAllocationStaysCurrent(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $this->allocateJointly($cost);
        $rows = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2026], null, 500,
            rules: J6SourceRules::FUND_GIFTS)->rows;
        $this->confirm(2026, 'narrow_vpp', array_map(fn (array $row): array => $this->costDecision($row['line_id'], $row['amount_cents']), $rows),
            'earlier', via: $this->rulesContainer(J6SourceRules::FUND_GIFTS));
        $latest = $this->container->get(NonprofitTaxAssessmentRepository::class)->latest($this->supplier, $this->periods[2026], false);
        self::assertSame(J6SourceRules::FUND_GIFTS, $this->container->get(J6RevisionRules::class)->forRevision($latest));
        $check = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2026], true);
        self::assertSame([[], []], [$check['findings'], $check['warnings']]);
    }

    /**
     * Koncept podle fund-gifts.v1 v roce, kde je alokace zrušená v témže roce: potvrdit ho nejde (rules_changed), obnova
     * ho převede na nejnovější pravidla. Koncept ve stejném roce s alokací zrušenou až v dalším roce zůstává beze změny.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cancellationDates')]
    public function testEarlierRulesDraftWithCancelledAllocationMustBeRestored(string $cancelledOn, bool $changed): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $batch = $this->allocateJointly($cost);
        $this->jointAllocations()->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'joint-cancel']);
        if ($cancelledOn >= '2027-01-01') {
            // Starší data: zrušení k datu v dalším roce (dnes ho modul alokací odmítne) vznikne posunem protizápisu.
            $this->pdo->prepare('UPDATE journal_entries e JOIN joint_allocation_cancellations c ON c.supplier_id=e.supplier_id AND c.reversal_entry_id=e.id
                SET e.entry_date=?, e.period_id=? WHERE c.supplier_id=? AND c.batch_id=?')->execute([$cancelledOn, $this->periods[2027], $this->supplier, $batch['id']]);
            $this->pdo->prepare('UPDATE joint_allocation_cancellations SET target_date=? WHERE supplier_id=? AND batch_id=?')
                ->execute([$cancelledOn, $this->supplier, $batch['id']]);
        }
        $draft = $this->openDraft(2026, 'narrow_vpp', [], $this->rulesContainer(J6SourceRules::FUND_GIFTS));
        $rules = $this->container->get(J6RevisionRules::class);
        self::assertSame($changed, $rules->draftRulesChanged($draft));
        self::assertFalse($this->rulesContainer(J6SourceRules::FUND_GIFTS)->get(J6RevisionRules::class)->draftRulesChanged($draft),
            'Před nasazením koncept nezastaral.');
        if (!$changed) {
            // V roce zrušení je jen protizápis: alokace z dřívějšího roku v něm zrušená v témže období není (metodika roku
            // 2027 koncept zatím nepovolí, rozhoduje sonda).
            self::assertFalse($rules->hasCancelledAllocations($this->supplier, $this->periods[2027]), 'Rok zrušení koncept nezastará.');
            return;
        }
        $this->expectFailure('nonprofit_tax_draft_rules_changed', fn () => $rules->forDraft($draft));
        $message = J6RevisionRules::rulesChangedError()->getMessage();
        self::assertNotSame($message, \MyInvoice\I18n\ErrorCatalog::lookup($message, 'en'), 'Hláška má anglický překlad.');
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $preview = $drafts->restorePreview($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], null, null, $this->actor);
        $restored = $drafts->restore($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $preview['plan_hash'], null, null, $this->actor);
        self::assertSame(J6SourceRules::LATEST, $rules->capturedRules($restored));
        self::assertFalse($rules->draftRulesChanged($restored));
    }

    public static function cancellationDates(): array
    {
        return ['zrušení v témže roce' => ['2026-07-01', true], 'zrušení v dalším roce' => ['2027-02-01', false]];
    }

    public static function earlierJointReleaseCancellation(): array
    {
        return ['platná alokace' => [null, '2026-04-01'], 'zrušení v témže roce' => ['2026-07-01', '2026-04-01'],
            'zrušení v dalším roce' => ['2027-02-01', '2026-04-01'], 'loňské zúčtování' => [null, '2025-04-01'],
            'loňské zúčtování zrušené v témže roce' => ['2026-07-01', '2025-04-01'],
            'loňské zúčtování zrušené v dalším roce' => ['2027-02-01', '2025-04-01']];
    }

    /**
     * Posouzení dřívější alokace zúčtování fondu bez jejího zrušení: rozhodnutí o daru u zdroje dává stejný výsledek jako
     * zúčtování bez alokace (testManualReleaseOnFundReleaseAccountTakesOverReceiptDecisionAcrossPageBoundary): výnos z daru
     * 300 Kč na řádku 140. Zdroj bez členění má zjištění sám; zdroj aktivní alokace měnit nejde (allocation_source_in_use),
     * členění se proto doplní na zdroji až po zrušení alokace v jejím období.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sourceDimensions')]
    public function testEarlierFundReleaseAllocationConfirmsLikeUnallocatedRelease(bool $undimensioned): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $entry = $this->entryOf($this->post('2026-04-01', [['221', 'debit', '300.00'], ['648', 'credit', '300.00']]));
        $release = $this->lineOf($entry, '648');
        // Převzatý zdroj bez členění: alokace je typicky doplňuje.
        if ($undimensioned) $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $release]);
        $batch = $this->allocateJointly($release);
        $this->pdo->prepare("UPDATE journal_entry_lines SET account_id=(SELECT id FROM chart_of_accounts WHERE supplier_id=? AND account_code='911')
            WHERE supplier_id=? AND entry_id=? AND id<>?")->execute([$this->supplier, $this->supplier, $entry, $release]);
        $decisions = [$this->releaseDecision($release, $receipt, false)];
        if ($undimensioned) {
            $findings = [];
            $cursor = null;
            do {
                $page = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2026], $cursor, 500, false);
                foreach ($page->findings as $finding) $findings[$finding['line_id']][] = $finding['code'];
                $cursor = $page->nextCursor;
            } while ($cursor !== null);
            self::assertSame([$release], array_keys($findings), 'Chybějící členění hlásí jen zdroj.');
            self::assertContains('missing_activity', $findings[$release]);
            $this->expectFailure('nonprofit_tax_sources_incomplete', fn () => $this->confirm(2026, 'non_vpp', $decisions, 'undimensioned'));
            $dimensions = $this->container->get(\MyInvoice\Repository\DimensionAssignmentRepository::class);
            $origins = array_fill_keys(array_keys($this->dimensions), ['origin' => 'explicit', 'ref' => null]);
            try {
                $dimensions->replaceLineDimensions($this->supplier, $release, $this->dimensions, $origins);
                self::fail('Zdroj aktivní alokace měnit nejde.');
            } catch (\MyInvoice\Service\Accounting\PostingException $inUse) {
                self::assertSame('allocation_source_in_use', $inUse->errorCode);
            }
            (new \MyInvoice\Service\Accounting\Allocation\JointAllocationService($this->db, new \MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter(
                $this->container->get(\MyInvoice\Repository\JournalEntryRepository::class))))->cancel($this->supplier, ['batch_id' => $batch['id'],
                'target_date' => '2026-07-01', 'reason' => 'Syntetická oprava', 'idempotency_key' => 'joint-cancel']);
            self::assertTrue($dimensions->replaceLineDimensions($this->supplier, $release, $this->dimensions, $origins));
        }
        $assessment = $this->confirm(2026, 'non_vpp', $decisions);
        $rows = $this->rows($assessment);
        self::assertSame(['line:' . $release], array_keys($rows));
        self::assertSame('zdp_23_4d', $rows['line:' . $release]['classification']['legal_basis']);
        self::assertSame(30000, $this->bridge($assessment)['line_cents'][140]);
    }

    /**
     * Hromadné doplnění členění v J6 nabídne zdroj alokace zúčtování fondu bez členění (řádek podkladu bez `allocation`),
     * provedení zápis přeskočí s důvodem allocation_source_in_use a radou zrušit nejdřív alokaci, stejně jako přeskakuje
     * zápisy modulu alokace (J6JointAllocationCaptureTest::testCancelledAllocationPoolLinesCanBeClassifiedInBulk).
     */
    public function testBulkClassificationSkipsSourceOfActiveFundReleaseAllocationWithAdvice(): void
    {
        $this->pdo->prepare('UPDATE supplier SET dimensions_enabled=1 WHERE id=?')->execute([$this->supplier]);
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $entry = $this->entryOf($this->post('2026-04-01', [['221', 'debit', '300.00'], ['648', 'credit', '300.00']]));
        $release = $this->lineOf($entry, '648');
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $release]);
        $this->allocateJointly($release);
        $this->pdo->prepare("UPDATE journal_entry_lines SET account_id=(SELECT id FROM chart_of_accounts WHERE supplier_id=? AND account_code='911')
            WHERE supplier_id=? AND entry_id=? AND id<>?")->execute([$this->supplier, $this->supplier, $entry, $release]);
        $classification = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitSourceClassificationService::class);
        $body = ['filter' => ['accounts' => ['648']], 'values' => ['activity' => $this->axes['activity']['values']['main'],
            'activity_kind' => $this->kind, 'tax_regime' => $this->axes['tax_regime']['values']['subject']]];
        $preview = $classification->preview($this->supplier, $this->periods[2026], $body);
        self::assertSame([$release], array_column($preview['sample'], 'line_id'));
        $result = $classification->apply($this->supplier, $this->periods[2026], $body, $preview['plan_hash'], 'Syntetické rozhodnutí', $this->actor);
        self::assertSame([0, 1], [$result['changed_lines'], $result['skipped_lines']]);
        self::assertSame('allocation_source_in_use', $result['skipped'][0]['code']);
        self::assertStringContainsString('nejprve zrušte alokaci', $result['skipped'][0]['message']);
    }

    public static function sourceDimensions(): array
    {
        return ['zdroj s členěním' => [false], 'zdroj bez členění' => [true]];
    }

    /** Alokace výnosu 648 bez řádku fondu (jiný výnos) zůstává běžným výnosem s alokací. */
    public function testJointAllocationOfNonFundRevenueOn648IsCaptured(): void
    {
        $revenue = $this->lineOf($this->entryOf($this->post('2026-04-01', [['221', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->allocateJointly($revenue);
        $rows = $this->readerRows(2026);
        self::assertArrayNotHasKey('line:' . $revenue, $rows, 'Zdroj (neutrální pool) do podkladu nevstupuje.');
        self::assertCount(2, array_filter($rows, static fn (array $row): bool => ($row['allocation']['role'] ?? null) === 'target'));
    }

    /**
     * Další tvary dřívějšího zúčtování fondu podle sdíleného kritéria: storno zúčtování (D 648 / C 911) a alokovaná dvojice
     * fondu ve složeném zápisu (druhá dvojice je jiný výnos na 648 a zůstává). Alokace do posouzení nevstupuje.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('earlierFundReleaseShapes')]
    public function testEarlierJointAllocationOfOtherFundReleaseShapesIsLeftOutOfAssessment(string $shape): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        $lines = $shape === 'storno' ? [['648', 'debit', '300.00'], ['221', 'credit', '300.00']]
            : [['221', 'debit', '300.00'], ['648', 'credit', '300.00'], ['221', 'debit', '200.00'], ['648', 'credit', '200.00']];
        $entry = $this->entryOf($this->post('2026-04-01', $lines));
        if ($shape !== 'storno') $this->pairs($entry, [['221', 'debit', 1], ['648', 'credit', 1], ['221', 'debit', 2], ['648', 'credit', 2]]);
        $stmt = $this->pdo->prepare("SELECT l.id, l.pair_no FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code=? ORDER BY l.id");
        $stmt->execute([$this->supplier, $entry, '648']);
        $own = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $release = $own[0];
        $this->allocateJointly($release);
        $stmt->execute([$this->supplier, $entry, '221']);
        $counter = (int) $stmt->fetchColumn();
        $this->pdo->prepare("UPDATE journal_entry_lines SET account_id=(SELECT id FROM chart_of_accounts WHERE supplier_id=? AND account_code='911')
            WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->supplier, $counter]);
        $this->assertFundAllocationLeftOut(2026, $own, $release, $counter);
    }

    public static function earlierFundReleaseShapes(): array
    {
        return ['storno zúčtování' => ['storno'], 'dvojice fondu ve složeném zápisu' => ['pair']];
    }

    /** Složený zápis: dvojice zúčtování fondu (D 911 / C 648) a dvojice jiného výnosu na 648; alokace jiného výnosu projde. */
    public function testJointAllocationOfNonFundPairInCompositeFundEntryIsCaptured(): void
    {
        $entry = $this->entryOf($this->post('2026-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00'],
            ['221', 'debit', '200.00'], ['648', 'credit', '200.00']]));
        $this->pairs($entry, [['911', 'debit', 1], ['648', 'credit', 1], ['221', 'debit', 2], ['648', 'credit', 2]]);
        $stmt = $this->pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code='648' AND l.pair_no=2");
        $stmt->execute([$this->supplier, $entry]);
        $this->allocateJointly((int) $stmt->fetchColumn());
        self::assertCount(2, array_filter($this->readerRows(2026), static fn (array $row): bool => ($row['allocation']['role'] ?? null) === 'target'));
    }

    /**
     * Alokace zúčtování fondu do podkladu nevstupuje: na 648 zůstávají jen vlastní řádky zápisu, zdroj nese vazbu na fond.
     * Stejně na stránce 500, 1 i při zamykajícím čtení.
     *
     * @param list<int> $own řádky 648 zápisu zdroje v roce (bez řádků alokace)
     */
    private function assertFundAllocationLeftOut(int $year, array $own, int $release, int $fundLine): void
    {
        // Pořadí klíčů skládá readerRows ze stránek (přijetí daru stránka vrací před řádky podkladu), porovnává se obsah.
        $read = function (int $limit, bool $currentRead, string $rules = J6SourceRules::LATEST) use ($year): array {
            $rows = $this->readerRows($year, $limit, $currentRead, $rules);
            ksort($rows);
            return $rows;
        };
        $rows = $read(500, false);
        // Alokace zúčtování fondu nevstupuje podle žádné verze s dary přes fond; zrušená dávka na tom nic nemění.
        self::assertSame($rows, $read(500, false, J6SourceRules::FUND_GIFTS), 'fund-gifts.v1 čte stejně (' . $year . ').');
        self::assertSame($rows, $read(1, false), 'Nezávisí na hranici stránky (' . $year . ').');
        self::assertSame($rows, $read(500, true), 'Ani na zamykajícím čtení (' . $year . ').');
        $on648 = array_keys(array_filter($rows, static fn (array $row): bool => str_starts_with((string) ($row['account_code'] ?? ''), '648')));
        self::assertEqualsCanonicalizing(array_map(static fn (int $id): string => 'line:' . $id, $own), $on648, 'Jen řádky zápisu zdroje (' . $year . ').');
        if (in_array($release, $own, true)) {
            self::assertNull($rows['line:' . $release]['allocation']);
            self::assertSame($fundLine, $rows['line:' . $release]['fund_release']['fund_line_id'] ?? null, 'Zdroj zůstává zúčtováním fondu.');
        }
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

    /**
     * Společná alokace rozpoznává zúčtování fondu stejně jako čtečka J6 (NonprofitManualFundRelease): pro každý řádek 648
     * stejný řádek fondu, nebo žádný.
     *
     * @param list<array{0:string,1:string,2:string,3:?int}> $lines @param list<bool> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProviderExternal(\MyInvoice\Tests\Integration\Accounting\JointAllocationFundReleaseTest::class, 'releases')]
    public function testJointAllocationRecognizesManualReleaseLikeTheReader(array $lines, array $expected): void
    {
        $entry = $this->entryOf($this->post('2026-04-01', array_map(static fn (array $l): array => [$l[0], $l[1], $l[2]], $lines)));
        $this->pairs($entry, array_values(array_map(static fn (array $l): array => [$l[0], $l[1], $l[3]],
            array_filter($lines, static fn (array $l): bool => $l[3] !== null))));
        $stmt = $this->pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code='648' ORDER BY l.id");
        $stmt->execute([$this->supplier, $entry]);
        $releaseLines = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        self::assertCount(count($expected), $releaseLines);
        foreach ($releaseLines as $i => $line) self::assertSame($expected[$i], $this->releaseParity($line), 'řádek ' . $line);
    }

    /** Parita i pro storno celého zápisu, červené storno a čtení po jednom řádku (zápis rozdělený na hranici stránek). */
    public function testJointAllocationRecognizesReversedReleaseLikeTheReader(): void
    {
        $entry = $this->entryOf($this->post('2026-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]));
        $reversal = $this->container->get(PostingService::class)->reverse($this->supplier, $entry,
            ['entry_date' => '2026-05-01', 'description' => 'Syntetické storno', 'posted_by' => $this->actor]);
        $red = $this->entryOf($this->post('2026-06-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']]));
        $this->pdo->prepare('UPDATE journal_entry_lines SET is_red_storno = 1 WHERE supplier_id = ? AND entry_id = ?')->execute([$this->supplier, $red]);
        foreach ([$this->lineOf($reversal, '648'), $this->lineOf($red, '648')] as $line) {
            self::assertTrue($this->releaseParity($line, 1), 'řádek ' . $line);
            self::assertTrue($this->releaseParity($line), 'řádek ' . $line);
        }
    }

    /** Rozpozná čtečka J6 (při dané velikosti stránky) a společná alokace řádek 648 shodně? Vrací, zda je zúčtováním fondu. */
    private function releaseParity(int $line, int $pageSize = 500): bool
    {
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $rows = [];
        $cursor = null;
        do {
            $page = $reader->page($this->supplier, $this->periods[2026], $cursor, $pageSize);
            foreach ($page->rows as $row) $rows[$row['id']] = $row;
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        $release = $rows['line:' . $line]['fund_release'] ?? null;
        $shared = \MyInvoice\Service\Tax\Nonprofit\NonprofitManualFundRelease::releaseLines($this->db, $this->supplier, [$line], false)[$line] ?? null;
        self::assertSame($release === null ? null : $release['fund_line_id'], $shared, 'fund_line_id ' . $line);
        if ($release !== null) self::assertSame('manual', $release['mode']);
        return $shared !== null;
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

    /**
     * Ruční metoda s doloženým postavením non_vpp (právní profil období ho potvrzuje): nabídka přijetí i potvrzení posuzují
     * volbu daru se stejným postavením (`documented`, NonprofitGiftElectionGuard::electionProfile; že ho obě cesty volají,
     * hlídá J6GiftElectionProfileGuardTest). Volba přijetí `false` z dřívější revize téhož období proto váže i koncept,
     * který přijetí přehodnotí na osvobozené: nabídka s osvobozením je prázdná a potvrzení skončí zámkem volby.
     */
    public function testManualMethodOfferUsesTheConfirmationProfile(): void
    {
        $method = ['mode' => 'documented_manual', 'valid_from' => '2027-01-01', 'valid_to' => '2027-12-31',
            'evidence' => self::EVIDENCE, 'legal_basis' => 'Syntetický doložený postup'];
        $this->legalProfile(2027, 'non_vpp');
        $receipt = $this->receive('2027-02-01', '1000.00');
        $first = $this->lineOf($this->entryOf($this->post('2027-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $gift = static fn (bool $exempt): array => ['source_id' => 'line:' . $receipt, 'payload' => ['title' => 'gift', 'evidence' => self::EVIDENCE,
            'legal_basis' => 'Syntetické posouzení daru', 'final_regime' => $exempt ? 'exempt' : 'subject', 'final_method' => $exempt ? 'none' : 'unbooked_addition',
            'facts' => ['claim_exemption' => $exempt] + ($exempt ? ['election_evidence' => self::EVIDENCE] : [])]];
        $this->confirm(2027, 'non_vpp', [$gift(false), $this->releaseDecision($first, $receipt, false)], 'manual-first', $method);
        $second = $this->lineOf($this->entryOf($this->post('2027-06-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $header = ['kind' => 'documented', 'entity_kind' => 'non_vpp', 'evidence' => self::EVIDENCE];
        self::assertSame([$receipt], array_column($this->receiptCandidates(2027, $second, 'gift', ['claim_exemption' => false],
            [$gift(false), $this->releaseDecision($first, $receipt, false)], $header, $method)['rows'], 'line_id'));
        // Koncept přehodnocuje přijetí i první zúčtování na osvobozené (bez rozporu uvnitř konceptu).
        $exempt = [$gift(true), $this->releaseDecision($first, $receipt, true)];
        self::assertSame([], $this->receiptCandidates(2027, $second, 'gift', ['claim_exemption' => true], $exempt, $header, $method)['rows'],
            'Osvobození proti volbě potvrzené v témže období nabídka nenabízí.');
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2027, 'non_vpp',
            [...$exempt, $this->releaseDecision($second, $receipt, true)], 'manual-locked', $method));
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

    /**
     * Čerpání modulu fondů 700, jeho řízené storno a nové čerpání 600 z jiného daru na tentýž náklad 1 000. Dotace hradí jiný náklad, se stornem
     * nesouvisí: posouzení projde náhledem i potvrzením a náklad krátí jen nové čerpání. Dřív storno chtělo fond příjmů, do kterého patřit nesmí.
     *
     * @return array<string,array{bool,int}> osvobozený dar, uznatelná část nákladu
     */
    public static function reversedReleases(): array
    {
        return ['osvobozený dar' => [true, 40000], 'zdaněný dar' => [false, 100000]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reversedReleases')]
    public function testReversedCapitalReleaseDoesNotBlockUnrelatedFunding(bool $exempt, int $deductible): void
    {
        [$cost, $reversal, $decisions] = $this->reversedRelease($exempt);
        $other = $this->lineOf($this->entryOf($this->post('2026-06-25', [['518', 'debit', '300.00'], ['221', 'credit', '300.00']])), '518');
        $confirm = $this->grantBeside(2026, $other, [...$decisions, $this->nonbusinessCost($cost, 100000)]);
        $assessment = $confirm(30000, 30000, null);
        $rows = $this->rows($assessment);
        self::assertSame([-70000, $deductible, 0], [$rows['line:' . $reversal]['amount_cents'], $rows['line:' . $cost]['deductible_cents'], $rows['line:' . $other]['deductible_cents']]);
        $draft = $this->container->get(J6AssessmentDraftQueryService::class)->current($this->supplier, $this->periods[2026], $this->actor);
        $preview = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class)->prepare($this->contextOf($draft, 2026));
        self::assertNotEmpty($preview->summary);
        self::assertNotEmpty($this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentReadService::class)
            ->verify($this->supplier, $this->periods[2026], $assessment['id'])->summary, 'Uložené posouzení se přepočte stejně.');
    }

    /**
     * Totéž bez financování. Činnost je ztrátová: čerpání 700 vyjde mimo předmět daně a storno posouzené jako samostatný zdanitelný příjem by základ snížilo
     * o 700. Odmítne ho náhled i potvrzení, shodné storno projde a uložené posouzení se přepočte stejně. Starou cestou takové období potvrdit nejde.
     */
    public function testReversedCapitalReleaseNeedsTheSameDecisionWithoutFunding(): void
    {
        [$cost, $reversal, $decisions] = $this->reversedRelease(false, true);
        $loss = $this->lineOf($this->entryOf($this->post('2026-06-25', [['518', 'debit', '9000.00'], ['221', 'credit', '9000.00']])), '518');
        $same = [...$decisions, $this->nonbusinessCost($cost, 100000), $this->nonbusinessCost($loss, 900000)];
        $changed = $same;
        self::assertSame('line:' . $reversal, $changed[1]['source_id']);
        $changed[1]['payload']['facts']['income_treatment'] = 'separate_taxable_income';
        $mismatch = ['nonprofit_tax_review_required', NonprofitTaxAssessmentException::MSG_CAPITAL_REVERSAL, ['source_id' => 'line:' . $reversal]];
        $this->expectFailure($mismatch[0], fn () => $this->confirm(2026, 'narrow_vpp', $changed, 'storno-jinak'), $mismatch[1], $mismatch[2]);
        $draft = $this->container->get(J6AssessmentDraftQueryService::class)->current($this->supplier, $this->periods[2026], $this->actor);
        $this->expectFailure($mismatch[0], fn () => $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class)
            ->prepare($this->contextOf($draft, 2026)), $mismatch[1], $mismatch[2]);
        $legacy = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService::class);
        $this->expectFailure('nonprofit_tax_paged_history_required', fn () => $legacy->confirm($this->supplier, $this->periods[2026], ['profile' => ['kind' => 'narrow_vpp', 'evidence' => self::EVIDENCE],
            'activities' => [$this->kind => ['evidence' => self::EVIDENCE]], 'decisions' => array_column($changed, 'payload', 'source_id'), 'funding' => []],
            $legacy->read($this->supplier, $this->periods[2026])['snapshot']['input_hash'], self::EVIDENCE, 'storno-stara-cesta', $this->actor));
        $assessment = $this->confirm(2026, 'narrow_vpp', $same, 'storno-stejne');
        $rows = $this->rows($assessment);
        self::assertSame([-70000, 'out_of_scope'], [$rows['line:' . $reversal]['amount_cents'], $rows['line:' . $reversal]['classification']['regime']]);
        self::assertNotEmpty($this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentReadService::class)
            ->verify($this->supplier, $this->periods[2026], $assessment['id'])->summary, 'Uložené posouzení se přepočte stejně.');
    }

    /**
     * Titul, zařazení i skupinu činnosti (cenovou kohortu) jde srovnat u storna i u čerpání. Úplná shoda se žádá i tam, kde by rozdíl základ nezměnil: jiný
     * zdanitelný a podnikatelský příjem se daní stejně.
     */
    public function testUserCanAlignEveryComparedFieldOnEitherLine(): void
    {
        $receipt = $this->post('2025-03-02', [['221', 'debit', '50000.00'], ['911', 'credit', '50000.00', true]]);
        $this->confirm(2025, 'narrow_vpp', [['source_id' => 'line:' . $receipt, 'payload' => ['title' => 'not_income', 'evidence' => self::EVIDENCE]]]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '1000.00', 70000);
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $preview = $capital->previewReverse($this->supplier, $this->lastEvent, '2026-06-10');
        $reversal = $this->lineOf((int) $capital->confirmReverse($this->supplier, $this->lastEvent, '2026-06-10', $preview['input_hash'], self::EVIDENCE, 'fund-reverse-' . $receipt, $this->actor)['entry_id'], '648');
        $activities = [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE, 'cohorts' => ['clen' => self::EVIDENCE, 'verejnost' => self::EVIDENCE]]]];
        $base = ['title' => 'other_taxable', 'evidence' => self::EVIDENCE, 'cohort' => 'clen'];
        $attempt = 0;
        $confirm = function (array $first, array $second) use ($release, $reversal, $cost, $activities, &$attempt): array {
            $decision = $this->nonbusinessCost($cost, 100000);
            $decision['payload']['cohort'] = 'clen';
            return $this->confirm(2026, 'narrow_vpp', [['source_id' => 'line:' . $release, 'payload' => $first], ['source_id' => 'line:' . $reversal, 'payload' => $second], $decision],
                'srovnani-' . ++$attempt, activities: $activities);
        };
        foreach ([['title' => 'business'], ['title' => 'nonbusiness'], ['cohort' => 'verejnost']] as $change) {
            $other = array_replace($base, $change);
            $this->expectFailure('nonprofit_tax_review_required', fn () => $confirm($base, $other), NonprofitTaxAssessmentException::MSG_CAPITAL_REVERSAL, ['source_id' => 'line:' . $reversal]);
            self::assertSame(-70000, $this->rows($confirm($other, $other))['line:' . $reversal]['amount_cents'], 'Srovnané čerpání.');
            self::assertSame(-70000, $this->rows($confirm($base, $base))['line:' . $reversal]['amount_cents'], 'Srovnané storno.');
        }
    }

    /** Dotace na tentýž náklad: obě meze uznatelné části počítají jen platné čerpání 600, ne stornovaných 700. Náklad se nezkrátí dvakrát ani málo. */
    public function testReversedCapitalReleaseCountsOnceBesideGrantOnTheSameCost(): void
    {
        [$cost, , $decisions] = $this->reversedRelease(true);
        $confirm = $this->grantBeside(2026, $cost, $decisions);
        try {
            $confirm(50000, 40000, 39999);
            self::fail('Zaplacený haléř nesmí zůstat uznatelný.');
        } catch (NonprofitTaxAssessmentException $error) {
            self::assertSame(['overlap_sum_cents' => 39999, 'overlap_min_cents' => 40000, 'overlap_capital_cents' => 60000], $error->context, $error->getMessage());
        }
        $this->expectFailure('nonprofit_funding_cost_overcovered', fn () => $confirm(50000, 40001, 40000));
        self::assertSame(0, $this->rows($confirm(50000, 40000, 40000))['line:' . $cost]['deductible_cents']);
        self::assertSame(10000, $this->rows($confirm(50000, 30000, 30000))['line:' . $cost]['deductible_cents']);
    }

    /** O novém čerpání i stornu rozhoduje roční test: činnost vyjde zdaněná, náklad se nekrátí vůbec. */
    public function testReversedCapitalReleaseInAnnualTestDoesNotReduceTheCost(): void
    {
        [$cost, , $decisions] = $this->reversedRelease(false, true);
        $rows = $this->rows($this->grantBeside(2026, $cost, $decisions)(50000, 40000, 0));
        self::assertSame(50000, $rows['line:' . $cost]['deductible_cents']);
    }

    /**
     * Přijetí je v ročním testu téhož posouzení a čerpání i storno převezmou jeho výsledek. Uvedený a neuvedený výsledek testu znamenají totéž, storno
     * se proto pozná jako shodné, ať ho uvádí kterýkoli z řádků.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([0])]
    #[\PHPUnit\Framework\Attributes\TestWith([1])]
    public function testReversedCapitalReleaseTakesOverReceiptTestWithOrWithoutStatedResult(int $stated): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        [$cost, $reversed] = $this->releaseThroughCapital($receipt, '2025-04-01', '800.00', 20000);
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $preview = $capital->previewReverse($this->supplier, $this->lastEvent, '2025-04-10');
        $reverse = $capital->confirmReverse($this->supplier, $this->lastEvent, '2025-04-10', $preview['input_hash'], self::EVIDENCE, 'fund-reverse-' . $receipt, $this->actor);
        $loss = $this->lineOf($this->entryOf($this->post('2025-05-01', [['518', 'debit', '9000.00'], ['221', 'credit', '9000.00']])), '518');
        $decisions = [$this->releaseDecision($reversed, $receipt, false), $this->releaseDecision($this->lineOf((int) $reverse['entry_id'], '648'), $receipt, false)];
        $decisions[$stated]['payload']['facts']['receipt']['regime'] = 'out_of_scope';
        $confirm = $this->grantBeside(2025, $cost, [...$decisions, $this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($loss, 900000)]);
        $rows = $this->rows($confirm(40000, 60000, 20000));
        self::assertSame(['out_of_scope', 'out_of_scope'], array_map(static fn (array $decision): string => $rows[$decision['source_id']]['classification']['regime'], $decisions));
        self::assertSame(0, $rows['line:' . $cost]['fund_exempt_cents'] ?? 0);
    }

    /** Fond příjmů z čerpání modulu a jeho storna dál založit nejde: vazba financování by náklad zkrátila podruhé. */
    public function testReversedCapitalReleaseStillCannotFormARevenuePool(): void
    {
        [$cost, $reversal, $decisions, $reversed] = $this->reversedRelease(true);
        $this->expectFailure('accounting_cost_coverage_source_invalid', fn () => $this->confirm(2026, 'non_vpp', [...$decisions, $this->costDecision($cost, 100000)], 'fond', null,
            [['pool_kind' => 'revenue', 'anchor' => 'line:' . $reversed, 'payload' => ['evidence' => self::EVIDENCE], 'members' => ['line:' . $reversed, 'line:' . $reversal]]]));
    }

    /** Ruční zúčtování 911/648 a jeho storno: bez fondu se posouzení s financováním dál zastaví, s fondem příjmů z obou řádků projde. */
    public function testReversedManualReleaseBesideFundingStillNeedsRevenuePool(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        $fundLine = $this->post('2026-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');
        $returned = $this->post('2026-04-05', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']]);
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')
            ->execute([$this->entryOf($returned), $this->supplier, $this->entryOf($fundLine)]);
        $reversal = $this->lineOf($this->entryOf($returned), '648');
        [$cost, $credit] = [$this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '1000.00'], ['221', 'credit', '1000.00']])), '518'),
            $this->lineOf($this->entryOf($this->post('2026-06-25', [['518', 'credit', '250.00'], ['221', 'debit', '250.00']])), '518')];
        $pool = static fn (string $kind, int ...$lines): array => ['pool_kind' => $kind, 'anchor' => 'line:' . $lines[0], 'payload' => ['evidence' => self::EVIDENCE],
            'members' => array_map(static fn (int $line): string => 'line:' . $line, $lines)];
        $confirm = fn (string $key, array ...$pools): array => $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, true), $this->releaseDecision($reversal, $receipt, true),
            $this->costDecision($cost, 100000), $this->costDecision($credit, -25000)], $key, null, [$pool('expense', $cost, $credit), ...$pools]);
        $this->expectFailure('nonprofit_tax_review_required', fn () => $confirm('bez-fondu'), 'musí mít doloženou vazbu');
        self::assertSame(100000, $this->rows($confirm('s-fondem', $pool('revenue', $release, $reversal)))['line:' . $cost]['deductible_cents']);
    }

    /**
     * Čerpání 700, jeho řízené storno a nové čerpání 600 z jiného daru na náklad 1 000.
     *
     * @return array{int,int,list<array<string,mixed>>,int} náklad, storno, rozhodnutí čerpání a storna, stornované čerpání
     */
    private function reversedRelease(bool $exempt, bool $tested = false): array
    {
        $receipts = [$this->receive('2025-03-02', '50000.00'), $this->receive('2025-03-03', '50000.00')];
        $this->confirm(2025, 'broad_vpp', array_map(function (int $receipt) use ($exempt, $tested): array {
            $decision = $this->receiptDecision($receipt, $exempt, $tested);
            if ($tested) unset($decision['payload']['facts']['income_treatment'], $decision['payload']['facts']['income_attribution_evidence']);
            return $decision;
        }, $receipts));
        [$cost, $reversed] = $this->releaseThroughCapital($receipts[0], '2026-06-01', '1000.00', 70000);
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $preview = $capital->previewReverse($this->supplier, $this->lastEvent, '2026-06-10');
        $reverse = $capital->confirmReverse($this->supplier, $this->lastEvent, '2026-06-10', $preview['input_hash'], self::EVIDENCE, 'fund-reverse-' . $receipts[0], $this->actor);
        $reversal = $this->lineOf((int) $reverse['entry_id'], '648');
        [, $release] = $this->releaseThroughCapital($receipts[1], '2026-06-20', '1000.00', 60000, costLine: $cost);
        $decide = function (int $line, int $receipt) use ($exempt, $tested): array {
            $decision = $this->releaseDecision($line, $receipt, $exempt, $tested ? ['income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => self::EVIDENCE] : []);
            if ($tested) $decision['payload']['facts']['asset_purpose'] = true;
            return $decision;
        };

        return [$cost, $reversal, [$decide($reversed, $receipts[0]), $decide($reversal, $receipts[0]), $decide($release, $receipts[1])], $reversed];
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

    public function testReceiptReversedInLaterYearIsNotBridgedButWarned(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $reversal = $this->post('2026-02-01', [['221', 'credit', '1000.00'], ['911', 'debit', '1000.00']]);
        $this->reverse($receipt, $reversal);
        $assessment = $this->confirm(2026, 'non_vpp', [$this->receiptDecision($reversal, false)]);
        $rows = $this->rows($assessment);
        self::assertTrue($rows['line:' . $reversal]['prior_period_reversal']);
        self::assertSame($receipt, $rows['line:' . $reversal]['origin']['line_id']);
        $bridge = $this->bridge($assessment);
        self::assertArrayNotHasKey(30, $bridge['line_cents'], 'Storno přijetí z dřívějšího roku se do ř. 30 pozdějšího roku nepromítá.');
        $warnings = NonprofitDppoClassificationBridge::priorPeriodWarnings($this->view($assessment)['result']);
        self::assertCount(1, $warnings);
        self::assertStringContainsString((string) $reversal, $warnings[0]);
        self::assertStringContainsString('řádku 30', $warnings[0]);
    }

    /**
     * Storno zúčtování už zdaněného daru z dřívějšího roku převezme ř. 140 se záporným znaménkem: základ pozdějšího roku
     * nesníží. Bez zúčtování téhož roku by ř. 140 vyšel záporný: přebytek zvýší výsledek hospodaření na ř. 62.
     */
    public function testReleaseReversedInLaterYearOffsetsLine140(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($release, $receipt, false)]);
        $back = $this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']]);
        $this->reverse($fundLine, $back);
        $backRelease = $this->lineOf($this->entryOf($back), '648');
        $assessment = $this->confirm(2026, 'non_vpp', [$this->releaseDecision($backRelease, $receipt, false)]);
        $row = $this->rows($assessment)['line:' . $backRelease];
        self::assertTrue($row['fund_release']['prior_period_reversal']);
        self::assertSame($this->lineOf($this->entryOf($fundLine), '648'), $row['fund_release']['reversed_line_id']);
        self::assertSame(['subject', 'already_taxed', 'zdp_23_4d'], [$row['classification']['regime'],
            $row['classification']['method'], $row['classification']['legal_basis']]);
        self::assertSame(30000, $row['adjustment_cents'], 'Storno vyrovná záporný výnos ve výsledku hospodaření.');
        self::assertSame([], NonprofitDppoClassificationBridge::priorPeriodWarnings($this->view($assessment)['result']));
        $bridge = $this->bridge($assessment);
        self::assertSame([-30000, 0, 30000], [$bridge['line_cents'][10], $bridge['line_cents'][140], $bridge['line_cents'][62]]);
        self::assertSame([['line' => 140, 'amount_cents' => 30000, 'text' => 'Storno zúčtování zdaněného daru z fondu']], $bridge['line62_items']);
        self::assertArrayNotHasKey('appendix_items', $bridge, 'Na ř. 30 ani 140 nic nezbývá.');
    }

    /**
     * Přiznání s darem přes fond: zvláštní příloha k ř. 30 a 140 v roce přijetí a zúčtování, v roce storna k ř. 62
     * (pokyny k DPPO; řádky nesmí být záporné). Základ roku storna se nemění.
     */
    public function testFundGiftReturnCarriesSpecialAppendixLines(): void
    {
        $this->legalProfiles('narrow_vpp');
        $receipt = $this->receive('2025-03-01', '1000.00');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false)]);
        self::assertSame(['30', '140'], $this->appendixLines(2025));
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($back, $receipt, false)]);
        $lines = $this->dppoLines(2026);
        self::assertSame([-300.0, 300.0, 0.0], [$lines[10], $lines[62], $lines[200]]);
        self::assertSame(['62'], $this->appendixLines(2026));
    }

    /**
     * Storno zúčtování už zdaněného daru z roku 2025 a nové zúčtování v roce 2026: ř. 140 nese jen čistých 700 a základ
     * daně roku 2026 se nesníží (vyloučeno 300 v roce 2025 a 700 v roce 2026 z výnosu 1000 zdaněného při přijetí).
     */
    public function testReleaseReversedInLaterYearAndReleasedAgainExcludesOnlyNetAmount(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false)]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $full = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911', 'debit', '1000.00'], ['648', 'credit', '1000.00']])), '648');
        $assessment = $this->confirm(2026, 'non_vpp', [$this->releaseDecision($back, $receipt, false), $this->releaseDecision($full, $receipt, false)]);
        $bridge = $this->bridge($assessment);
        self::assertSame([70000, 70000], [$bridge['line_cents'][10], $bridge['line_cents'][140]]);
        self::assertSame(0, $this->view($assessment)['result']['assessed_result_cents']);
    }

    /**
     * Storno zúčtování osvobozeného daru z dřívějšího roku vyrovná ř. 109 téhož roku; přebytek nad zúčtováním roku
     * zvýší výsledek hospodaření na ř. 62.
     */
    public function testExemptReleaseReversedInLaterYearOffsetsLine109(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, true)]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $alone = $this->confirm(2026, 'broad_vpp', [$this->releaseDecision($back, $receipt, true)], 'exempt-alone');
        self::assertSame([0, 30000], [$this->bridge($alone)['line_cents'][109], $this->bridge($alone)['line_cents'][62]], 'Přebytek storna na ř. 62.');
        $more = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911', 'debit', '500.00'], ['648', 'credit', '500.00']])), '648');
        $assessment = $this->confirm(2026, 'broad_vpp', [$this->releaseDecision($back, $receipt, true),
            $this->releaseDecision($more, $receipt, true)], 'exempt-more');
        self::assertSame(20000, $this->bridge($assessment)['line_cents'][109]);
    }

    /**
     * Storno musí převzít zařazení stornovaného zúčtování: zúčtování daru na majetek vyšlo v ročním testu roku 2025 mimo
     * předmět daně, storno posouzené jako samostatný zdanitelný příjem by základ roku 2026 snížilo o nezdaněnou částku.
     */
    public function testReversalWithOtherClassificationThanReversedReleaseIsRefused(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, true, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false,
                ['asset_purpose' => true, 'income_treatment' => 'nonbusiness_activity'])]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', [array_replace_recursive($this->releaseDecision($back, $receipt, false,
            ['asset_purpose' => true, 'income_treatment' => 'separate_taxable_income']), ['payload' => ['facts' => ['receipt' => ['regime' => 'subject']]]])], 'other-class'), 'převzít zařazení');
    }

    /**
     * Shoda zařazení platí i opačným směrem: rok zúčtování nelze po potvrzeném stornu znovu posoudit jinak (zúčtování
     * zdaněné v roce 2025 a storno snižující základ 2026; nové posouzení 2025 mimo předmět daně by částku nezdanilo).
     */
    public function testReleaseYearCannotBeReassessedAgainstConfirmedReversal(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, true, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000),
            $this->releaseDecision($release, $receipt, false, ['asset_purpose' => true, 'income_treatment' => 'separate_taxable_income'])]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $this->confirm(2026, 'narrow_vpp', [array_replace_recursive($this->releaseDecision($back, $receipt, false,
            ['asset_purpose' => true, 'income_treatment' => 'separate_taxable_income']), ['payload' => ['facts' => ['receipt' => ['regime' => 'subject']]]])], 'taxed-reversal');
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2025, 'narrow_vpp', [
            $this->receiptDecision($receipt, false, true, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000),
            $this->releaseDecision($release, $receipt, false, ['asset_purpose' => true, 'income_treatment' => 'nonbusiness_activity'])], 'reassessed'),
            'stornované v obdobích 2026-01-01');
    }

    /**
     * Rok zúčtování posouzený podle dřívějších pravidel (výnos 648 bez vazby na fond): storno se ověří podle zařazení
     * řádku výnosu stornovaného zúčtování.
     */
    public function testReversalIsCheckedAgainstLegacyRevisionOfReleaseYear(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->appendLegacyBaseRevision($this->container, $this->supplier, $this->periods[2025], $this->actor, $this->kind,
            fn (array $source): array => ['title' => 'business', 'evidence' => self::EVIDENCE], 'legacy-release-' . $this->supplier);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp',
            [$this->releaseDecision($back, $receipt, true, [], 'Syntetický dar osvobozený v roce přijetí')], 'legacy-reversal'), 'převzít zařazení');
        // Uzamčený rok s revizí podle dřívějších pravidel přehodnotit nejde: storno se proti ní neověřuje.
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        $row = $this->rows($this->confirm(2026, 'broad_vpp', [$this->releaseDecision($back, $receipt, true, [], 'Syntetický dar osvobozený v roce přijetí')],
            'legacy-locked'))['line:' . $back]['classification'];
        self::assertSame(['exempt', 'none'], [$row['regime'], $row['method']]);
    }

    /**
     * Uzamčený rok s revizí podle dřívějších pravidel, která výnos 648 osvobodila: storno, které základ pozdějšího roku
     * sníží (zdaněný dar na majetek), projít nesmí; vyrovnávací storno projde.
     */
    public function testLockedLegacyReleaseYearRefusesReversalLoweringBase(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->appendLegacyBaseRevision($this->container, $this->supplier, $this->periods[2025], $this->actor, $this->kind,
            fn (array $source): array => ['title' => 'gift', 'evidence' => self::EVIDENCE,
                'facts' => ['claim_exemption' => true, 'qualifying_purpose' => true, 'election_evidence' => self::EVIDENCE]], 'legacy-exempt-' . $this->supplier);
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp', [array_replace_recursive(
            $this->releaseDecision($back, $receipt, false, ['asset_purpose' => true], 'Syntetický dar zdaněný při zúčtování'),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'subject']]]])], 'legacy-lowering'), 'převzít zařazení');
        $row = $this->rows($this->confirm(2026, 'broad_vpp', [$this->releaseDecision($back, $receipt, false, [], 'Syntetický dar zdaněný v roce přijetí')],
            'legacy-neutral'))['line:' . $back]['classification'];
        self::assertSame(['subject', 'already_taxed'], [$row['regime'], $row['method']], 'Vyrovnávací storno (ř. 140) projde.');
    }

    /**
     * Stránkovaná revize potvrzená podle pravidel bez fondu (tvar revizí z doby před nimi): v uzamčeném roce projde jen
     * vyrovnávací storno, storno snižující základ proti osvobozenému výnosu ne.
     */
    public function testLockedPagedBaseRevisionAllowsOnlyOffsettingReversal(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->confirm(2025, 'broad_vpp', [['source_id' => 'line:' . $this->lineOf($this->entryOf($fundLine), '648'), 'payload' => ['title' => 'gift',
            'evidence' => self::EVIDENCE, 'facts' => ['claim_exemption' => true, 'qualifying_purpose' => true, 'election_evidence' => self::EVIDENCE]]]],
            'paged-base', via: $this->baseRulesContainer());
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp', [array_replace_recursive(
            $this->releaseDecision($back, $receipt, false, ['asset_purpose' => true], 'Syntetický dar zdaněný při zúčtování'),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'subject']]]])], 'paged-lowering'), 'převzít zařazení');
        $row = $this->rows($this->confirm(2026, 'broad_vpp', [$this->releaseDecision($back, $receipt, false, [], 'Syntetický dar zdaněný v roce přijetí')],
            'paged-neutral'))['line:' . $back]['classification'];
        self::assertSame(['subject', 'already_taxed'], [$row['regime'], $row['method']]);
    }

    /** V uzamčeném roce s revizí podle nových pravidel se shoda zařazení storna vynucuje dál. */
    public function testLockedReleaseYearWithCurrentRulesKeepsReversalCheck(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false)]);
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        // Vyrovnávací, ale jiné zařazení (mimo předmět místo už zdaněného): výjimka pro starou revizi se ho netýká.
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp', [array_replace_recursive(
            $this->releaseDecision($back, $receipt, false), ['payload' => ['facts' => ['receipt' => ['regime' => 'out_of_scope']]]])],
            'locked-current'), 'převzít zařazení');
    }

    /**
     * Dva originály se stejným odkazem `reversed_by` (aplikace jednoznačnost storna nevynucuje, např. poškozený import):
     * zachycení stránky skončí výslovnou chybou nejednoznačného původu dřív, než storno spáruje s některým originálem.
     */
    public function testReversalReferencedByTwoOriginalsIsRejectedAsAmbiguousOrigin(): void
    {
        $this->receive('2025-03-01', '1000.00');
        $first = $this->entryOf($this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]));
        $second = $this->entryOf($this->post('2025-05-02', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]));
        $back = $this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']]));
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id IN (?,?)')->execute([$back, $this->supplier, $first, $second]);
        $this->expectFailure('nonprofit_tax_origin_ambiguous', fn () => $this->readerRows(2026));
    }

    /** Párování storna celého zápisu se dvěma dvojicemi 911/648: každý řádek 648 storna odkazuje na svůj řádek originálu. */
    public function testWholeEntryReversalPairsEachReleaseLineByPosition(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $original = $this->entryOf($this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00'],
            ['911', 'debit', '200.00'], ['648', 'credit', '200.00']]));
        $this->pairs($original, [['911', 'debit', 1], ['648', 'credit', 1], ['911', 'debit', 2], ['648', 'credit', 2]]);
        $back = $this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00'],
            ['648', 'debit', '200.00'], ['911', 'credit', '200.00']]));
        $this->pairs($back, [['648', 'debit', 1], ['911', 'credit', 1], ['648', 'debit', 2], ['911', 'credit', 2]]);
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')->execute([$back, $this->supplier, $original]);
        $lines = fn (int $entry): array => array_map('intval', $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a
            ON a.supplier_id=l.supplier_id AND a.id=l.account_id WHERE l.entry_id={$entry} AND a.account_code='648' ORDER BY l.line_no, l.id")->fetchAll(PDO::FETCH_COLUMN));
        $rows = $this->readerRows(2026);
        [$first, $second] = $lines($back);
        self::assertSame($lines($original), [$rows['line:' . $first]['fund_release']['reversed_line_id'], $rows['line:' . $second]['fund_release']['reversed_line_id']]);
        self::assertNotNull($receipt);
    }

    /**
     * Dar mimo předmět daně podle ročního testu roku přijetí: storno zúčtování vyrovná ř. 101 téhož roku; přebytek
     * zvýší výsledek hospodaření na ř. 62.
     */
    public function testOutOfScopeReleaseReversedInLaterYearOffsetsLine101(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']]);
        $outside = fn (int $line): array => array_replace_recursive($this->releaseDecision($line, $receipt, false),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'out_of_scope']]]]);
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000),
            $outside($this->lineOf($this->entryOf($fundLine), '648'))]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '200.00'], ['911', 'credit', '200.00']])), '648');
        $this->reverse($fundLine, $back);
        $alone = $this->confirm(2026, 'narrow_vpp', [$outside($back)], 'outside-alone');
        self::assertSame(['out_of_scope', 'none'], [$this->rows($alone)['line:' . $back]['classification']['regime'],
            $this->rows($alone)['line:' . $back]['classification']['method']]);
        self::assertSame([0, 20000], [$this->bridge($alone)['line_cents'][101], $this->bridge($alone)['line_cents'][62]], 'Přebytek storna na ř. 62.');
        $more = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911', 'debit', '500.00'], ['648', 'credit', '500.00']])), '648');
        $assessment = $this->confirm(2026, 'narrow_vpp', [$outside($back), $outside($more)], 'outside-more');
        self::assertSame(30000, $this->bridge($assessment)['line_cents'][101]);
    }

    /**
     * Nabídka přijetí porovná odkaz s výsledkem ročního testu roku přijetí (`receipt.regime`) z editoru stejně jako potvrzení:
     * dar úzkého VPP mimo majetek, jehož přijetí vyšlo v potvrzeném roce mimo předmět daně, nabídka u zúčtování s převzatým
     * `out_of_scope` nabídne a bez něj (zdaněný výnos) ne; potvrzení se stejně rozhodne. Přes routu (query `receipt_regime`),
     * kterou editor volá: hodnota mimo výsledky testu je chybný požadavek a kurzor je vázaný i na ni.
     */
    public function testOfferComparesReceiptRegimeOfEditorWithConfirmedAnnualTest(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $outside = array_replace_recursive($this->releaseDecision($release, $receipt, false),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'out_of_scope']]]]);
        $taxed = $this->releaseDecision($release, $receipt, false);
        $draft = $this->openDraft(2026, 'narrow_vpp', []);
        $query = ['source_id' => 'line:' . $release, 'title' => 'gift', 'claim_exemption' => 'false', 'asset_purpose' => 'false'];
        $path = '/periods/' . $this->periods[2026] . '/nonprofit-tax/drafts/' . $draft['id'] . '/receipt-candidates';
        [$status, $body] = $this->http($path, $query + ['receipt_regime' => 'out_of_scope']);
        self::assertSame([200, [$receipt]], [$status, array_column($body['rows'] ?? [], 'line_id')],
            'Odkaz s výsledkem testu roku přijetí potvrzení přijme, nabídka ho musí nabídnout: ' . json_encode($body));
        [$status, $body] = $this->http($path, $query);
        self::assertSame([200, []], [$status, $body['rows'] ?? null], 'Odkaz bez výsledku testu (zdaněný) potvrzení odmítne, nabídka ho nenabízí.');
        [$status, $body] = $this->http($path, $query + ['receipt_regime' => 'exempt']);
        self::assertSame([400, 'invalid_input'], [$status, $body['error']['code'] ?? null], 'Hodnota mimo výsledky ročního testu.');
        [$status, $first] = $this->http($path, $query + ['receipt_regime' => 'out_of_scope', 'limit' => '1']);
        self::assertSame(200, $status);
        self::assertIsString($first['after']);
        foreach (['subject' => ['receipt_regime' => 'subject'], 'bez' => []] as $key => $other) {
            [$status, $body] = $this->http($path, $query + $other + ['limit' => '1', 'after' => $first['after']]);
            self::assertSame([400, 'invalid_input'], [$status, $body['error']['code'] ?? null], 'Kurzor jiného výsledku testu: ' . $key);
        }
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2026, 'narrow_vpp', [$taxed], 'taxed'));
        $assessment = $this->confirm(2026, 'narrow_vpp', [$outside], 'outside');
        self::assertSame('out_of_scope', $this->rows($assessment)['line:' . $release]['classification']['regime']);
    }

    /**
     * Zúčtování neosvobozeného daru úzkého VPP mimo majetek v nepodnikatelské činnosti, přijatého v tomtéž posouzení:
     * přijetí jde do ročního testu činnosti a výpočet převezme jeho vyřešený výsledek do zúčtování sám (uživatel ho nemusí
     * uvádět). Uvedený shodný výsledek projde, neshodný se odmítne, u výsledku mimo předmět daně i předmět daně. Nabídka
     * výsledek testu nezná a kvůli `receipt.regime` přijetí neodmítá. Ruční zúčtování (911/648) bez nákladu jde výpočtem
     * bez resolveru (externí řazení).
     */
    public function testReleaseTakesOverAnnualTestResultOfReceiptInTheSameDraft(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $release = $this->lineOf($this->entryOf($this->post('2025-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $others = [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000)];
        $declared = fn (string $regime): array => array_replace_recursive($this->releaseDecision($release, $receipt, false),
            ['payload' => ['facts' => ['receipt' => ['regime' => $regime]]]]);
        $plain = $this->releaseDecision($release, $receipt, false);
        $header = ['kind' => 'narrow_vpp', 'evidence' => self::EVIDENCE];
        foreach ([$plain, $declared('out_of_scope'), $declared('subject')] as $decision) {
            self::assertSame([$receipt], array_column($this->receiptCandidates(2025, $release, 'gift', $decision['payload']['facts'],
                [...$others, $decision], $header)['rows'], 'line_id'), 'Výsledek testu nabídka nezná: přijetí nabízí.');
        }
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'narrow_vpp', [...$others, $declared('subject')], 'same-year-subject'),
            'souhlasit s výsledkem testu jeho přijetí');
        foreach (['plain' => $plain, 'declared' => $declared('out_of_scope')] as $key => $decision) {
            $rows = $this->rows($this->confirm(2025, 'narrow_vpp', [...$others, $decision], 'same-year-' . $key));
            self::assertSame(['out_of_scope', 'out_of_scope', 'none', 'zdp_18a_1a_3_19b_3'], [$rows['line:' . $receipt]['classification']['regime'],
                $rows['line:' . $release]['classification']['regime'], $rows['line:' . $release]['classification']['method'],
                $rows['line:' . $release]['classification']['legal_basis']], $key);
            self::assertSame(-20000, $rows['line:' . $release]['adjustment_cents'], $key);
        }
        // Výnos 1 000 téže činnosti: přijetí vyjde předmětem daně (500 + 1 000 ≥ 800).
        $revenue = $this->lineOf($this->entryOf($this->post('2025-06-01', [['221', 'debit', '1000.00'], ['602', 'credit', '1000.00']])), '602');
        $others[] = ['source_id' => 'line:' . $revenue, 'payload' => ['title' => 'nonbusiness', 'evidence' => self::EVIDENCE]];
        foreach (['plain' => $plain, 'declared' => $declared('subject')] as $key => $decision) {
            $rows = $this->rows($this->confirm(2025, 'narrow_vpp', [...$others, $decision], 'same-year-subject-' . $key));
            // Přijetí se zdaní v roce přijetí (přičtení), zúčtování se podruhé nezahrnuje (§ 23 odst. 4 písm. d) ZDP).
            self::assertSame(['subject', 'unbooked_addition', 'subject', 'already_taxed', 'zdp_23_4d', -20000], [
                $rows['line:' . $receipt]['classification']['regime'], $rows['line:' . $receipt]['classification']['method'],
                $rows['line:' . $release]['classification']['regime'], $rows['line:' . $release]['classification']['method'],
                $rows['line:' . $release]['classification']['legal_basis'], $rows['line:' . $release]['adjustment_cents']], $key);
        }
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'narrow_vpp', [...$others, $declared('out_of_scope')],
            'same-year-subject-mismatch'), 'souhlasit s výsledkem testu jeho přijetí');
    }

    /**
     * Totéž u čerpání modulu fondů na náklad: výsledek testu přijetí převezme zúčtování. Náklad hrazený z daru mimo předmět
     * daně (§ 25 odst. 1 písm. i)) téže činnosti se krátí v testu přes podmíněné řešení jako u přímého daru: přijetí 500,
     * náklad 800, čerpání 200 → mimo předmět daně 500 < 600 (potvrdí se), předmět daně 500 < 800 (spor).
     */
    public function testCapitalReleaseTakesOverAnnualTestResultOfReceiptInTheSameDraft(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2025-04-01', '800.00', 20000);
        $decisions = [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000),
            $this->releaseDecision($release, $receipt, false)];
        // Bez fondů financování i s nimi; čerpání na náklad jde v obou případech výpočtem resolveru (J6FundingResolver).
        foreach (['resolver-bez-fondu' => [], 'funding' => [['pool_kind' => 'expense', 'anchor' => 'line:' . $cost, 'payload' => ['evidence' => self::EVIDENCE]]]] as $key => $pools) {
            $rows = $this->rows($this->confirm(2025, 'narrow_vpp', $decisions, 'capital-same-year-' . $key, null, $pools));
            self::assertSame(['out_of_scope', 'out_of_scope', 'none'], [$rows['line:' . $receipt]['classification']['regime'],
                $rows['line:' . $release]['classification']['regime'], $rows['line:' . $release]['classification']['method']], $key);
            self::assertSame(0, $rows['line:' . $cost]['deductible_cents'], $key . ': náklad činnosti, jejíž test vyšel mimo předmět daně, není uznatelný.');
        }
    }

    /**
     * § 18a odst. 1 písm. a) a odst. 3 ZDP: roční test porovnává příjmy činnosti s výdaji vynaloženými „podle tohoto
     * zákona“. Náklad hrazený čerpáním daru, jehož přijetí vyšlo v potvrzeném dřívějším roce mimo předmět daně, daňovým
     * výdajem v rozsahu čerpání není a výsledek roku přijetí je známý předem: test tohoto roku vidí náklad už krácený.
     * Výnos 600, náklad 800 krácený o čerpání 300 → 600 > 500, činnost je zdaněná (bez krácení předem by vyšla mimo předmět).
     */
    public function testFundedCostOfPriorYearOutOfScopeGiftIsReducedBeforeTheAnnualTest(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $spent = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($spent, 80000)]);
        $revenue = $this->lineOf($this->entryOf($this->post('2026-02-01', [['221', 'debit', '600.00'], ['602', 'credit', '600.00']])), '602');
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 30000);
        $outside = array_replace_recursive($this->releaseDecision($release, $receipt, false), ['payload' => ['facts' => ['receipt' => ['regime' => 'out_of_scope']]]]);
        $income = ['source_id' => 'line:' . $revenue, 'payload' => ['title' => 'nonbusiness', 'evidence' => self::EVIDENCE]];
        foreach (['memory' => [], 'funding' => [['pool_kind' => 'expense', 'anchor' => 'line:' . $cost, 'payload' => ['evidence' => self::EVIDENCE]]]] as $key => $pools) {
            $rows = $this->rows($this->confirm(2026, 'narrow_vpp', [$income, $this->nonbusinessCost($cost, 80000), $outside], 'prior-' . $key, null, $pools));
            self::assertSame(['out_of_scope', 'subject', 'subject'], [$rows['line:' . $release]['classification']['regime'],
                $rows['line:' . $revenue]['classification']['regime'], $rows['line:' . $cost]['classification']['regime']], $key);
            self::assertSame([50000, 30000], [$rows['line:' . $cost]['deductible_cents'], $rows['line:' . $cost]['fund_exempt_cents'] ?? null], $key);
        }
    }

    /**
     * Protějšek předchozího testu s přijetím v témže roce: výsledek přijetí je teprve výsledkem tohoto testu. Čerpání modulu
     * fondů na náklad téže činnosti se řadí jako přímý dar v testu, který náklad financuje: podmíněné řešení kruhové
     * závislosti s krácením v testu. Přijetí 500, náklad 800, čerpání 300 – mimo předmět by krácením dalo 500 ≤ 500, tedy
     * zdanění, a zdanění bez krácení 500 < 800, tedy mimo předmět: test nemá jediné řešení a vyžaduje samostatné posouzení
     * (jako přímý dar, J6FundingResolverTest::testReleaseAndDirectGiftInTestShareTheConditionalCycleWithAnotherGift), ať
     * zúčtování výsledek uvádí, nebo ne, s financováním i bez něj.
     */
    public function testFundedCostOfSameYearGiftInTheSameActivityWithoutUniqueTestResultRequiresReview(): void
    {
        $receipt = $this->post('2026-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 30000);
        $declared = array_replace_recursive($this->releaseDecision($release, $receipt, false),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'out_of_scope']]]]);
        $others = [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000)];
        foreach (['memory' => [], 'funding' => [['pool_kind' => 'expense', 'anchor' => 'line:' . $cost, 'payload' => ['evidence' => self::EVIDENCE]]]] as $mode => $pools) {
            foreach (['plain' => $this->releaseDecision($release, $receipt, false), 'declared' => $declared] as $key => $decision) {
                $this->expectFailure('nonprofit_tax_review_required', fn () => $this->confirm(2026, 'narrow_vpp', [...$others, $decision],
                    'same-' . $mode . '-' . $key, null, $pools), 'Kruhová závislost');
            }
        }
    }

    /**
     * Fond příjmů ze zúčtování, jejichž přijetí jsou v ročním testu téhož posouzení: zúčtování převezmou výsledek testu
     * svého přijetí a fond krátí náklad podle režimu kotvy, proto se shoda režimu členů ověří až s převzatým výsledkem.
     * Přijetí v činnostech s výsledky mimo předmět daně a předmět daně → samostatné posouzení.
     */
    public function testRevenuePoolOfReleasesWithDifferentTakenOverRegimesRequiresReview(): void
    {
        [$releaseA, $releaseB, , $decisions, $activities] = $this->twoActivityReleases();
        $this->expectFailure('nonprofit_tax_review_required', fn () => $this->confirmRevenuePool($decisions, $activities,
            'line:' . $releaseA, ['line:' . $releaseA, 'line:' . $releaseB], 'mixed-pool'), 'odlišnou činností nebo právním režimem');
    }

    /**
     * Fond příjmů se zúčtováním v ročním testu a darem téže činnosti: oba vyjdou mimo předmět daně (zúčtování převzetím
     * výsledku testu přijetí), fond projde. Zástupný režim zúčtování před testem se s režimem daru nesrovnává.
     */
    public function testRevenuePoolOfReleaseInReceiptTestAndGiftWithSameResultPasses(): void
    {
        [$releaseA, , $gift, $decisions, $activities] = $this->twoActivityReleases();
        $rows = $this->rows($this->confirmRevenuePool($decisions, $activities, 'line:' . $releaseA, ['line:' . $releaseA, 'line:' . $gift], 'same-pool'));
        self::assertSame(['out_of_scope', 'out_of_scope'], [$rows['line:' . $releaseA]['classification']['regime'], $rows['line:' . $gift]['classification']['regime']]);
    }

    /**
     * Dvě činnosti v roce 2026: A (přijetí 500, dar 100, náklad 800 → mimo předmět daně) a B (přijetí 500, náklad 100 →
     * předmět daně). Obě zúčtování (911/648) jsou v činnosti A, zúčtování A čerpá přijetí A, zúčtování B přijetí B.
     *
     * @return array{int, int, int, list<array>, list<array>} [zúčtování A, zúčtování B, dar, rozhodnutí, činnosti]
     */
    private function twoActivityReleases(): array
    {
        $this->pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,'KULTURA','Syntetická činnost B')")
            ->execute([$this->axes['activity_kind']['id'], $this->supplier]);
        $second = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,'682','Syntetický účet 682','revenue')")
            ->execute([$this->supplier]);
        $dimensions = $this->dimensions;
        $this->dimensions[$this->axes['activity_kind']['id']] = $second;
        $receiptB = $this->post('2026-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $costB = $this->lineOf($this->entryOf($this->post('2026-04-01', [['518', 'debit', '100.00'], ['221', 'credit', '100.00']])), '518');
        $this->dimensions = $dimensions;
        $receiptA = $this->post('2026-03-02', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $costA = $this->lineOf($this->entryOf($this->post('2026-04-02', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $gift = $this->lineOf($this->entryOf($this->post('2026-04-03', [['221', 'debit', '100.00'], ['682', 'credit', '100.00']])), '682');
        $releaseA = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $releaseB = $this->lineOf($this->entryOf($this->post('2026-05-02', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $decisions = [$this->receiptDecision($receiptA, false, false, 'nonbusiness_activity'), $this->receiptDecision($receiptB, false, false, 'nonbusiness_activity'),
            $this->nonbusinessCost($costA, 80000), $this->nonbusinessCost($costB, 10000),
            $this->releaseDecision($releaseA, $receiptA, false), $this->releaseDecision($releaseB, $receiptB, false),
            ['source_id' => 'line:' . $gift, 'payload' => ['title' => 'gift', 'evidence' => self::EVIDENCE, 'facts' => ['claim_exemption' => false,
                'income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => self::EVIDENCE]]]];
        $activities = [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE]],
            ['activity_kind_id' => (string) $second, 'payload' => ['evidence' => self::EVIDENCE]]];
        return [$releaseA, $releaseB, $gift, $decisions, $activities];
    }

    /** Potvrzení roku 2026 (úzký VPP) s jedním fondem příjmů o daných členech. */
    private function confirmRevenuePool(array $decisions, array $activities, string $anchor, array $members, string $key): array
    {
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $draft = $drafts->openCurrent($this->supplier, $this->periods[2026], ['kind' => 'narrow_vpp', 'evidence' => self::EVIDENCE], null, $this->actor);
        $draft = $drafts->patchDecisions($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $decisions, [], $this->actor);
        $draft = $drafts->patchActivities($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $activities, [], $this->actor);
        $draft = $drafts->patchFundingPools($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'],
            [['pool_kind' => 'revenue', 'anchor' => $anchor, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
        $draft = $drafts->patchFundingMembers($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], 'revenue', $anchor, $members, [], $this->actor);
        $completion = $this->container->get(J6AssessmentConfirmationService::class)->confirm($this->contextOf($draft, 2026),
            'revenue-pool-' . $key . '-' . $this->supplier, self::EVIDENCE, null);
        return ['supplier_id' => $this->supplier, 'id' => $completion->assessmentId, 'period_id' => $this->periods[2026]];
    }

    /** Plně uznatelný náklad, jehož část kryje osvobozený dar z fondu, je pro další financování uznatelný jen zčásti. */
    public function testCostPartlyCoveredByExemptFundGiftNeedsTheDeductiblePartOfTheDrawdown(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $grant = $this->post('2026-07-01', [['221', 'debit', '100.00'], ['648', 'credit', '100.00']]);
        $decisions = [$this->costDecision($cost, 80000), $this->releaseDecision($release, $receipt, true),
            ['source_id' => 'line:' . $grant, 'payload' => ['title' => 'public_operating_grant', 'evidence' => self::EVIDENCE, 'facts' => ['public_budget' => true]]]];
        $link = static fn (array $overlap): array => [['source_id' => 'line:' . $grant, 'cost_id' => 'line:' . $cost, 'payload' => ['amount_cents' => 10000, 'evidence' => self::EVIDENCE] + $overlap]];
        $rows = $this->rows($this->confirm(2026, 'narrow_vpp', $decisions, 'fund-overlap-full', null, [], null, $link(['deductible_funded_cents' => 10000])));
        self::assertSame(10000, $rows['line:' . $cost]['deductible_cents']);
        // Náklad je jinak uznatelný celý, dotace proto nemůže hradit neuznatelnou část: s nulou by zůstalo uznatelné víc, než zbývá nezaplacené.
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', $decisions, 'fund-overlap-zero', null, [], null, $link(['deductible_funded_cents' => 0])),
            NonprofitTaxAssessmentException::MSG_OVERLAP_SHORT, ['source_id' => 'line:' . $cost, 'overlap_sum_cents' => 0, 'overlap_min_cents' => 10000, 'overlap_capital_cents' => 60000]);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', $decisions, 'fund-overlap-missing', null, [], null, $link([])),
            'U částečně uznatelného nákladu musí být doložen překryv', ['source_id' => 'line:' . $cost, 'field' => 'deductible_funded_cents', 'funding_source_id' => 'line:' . $grant]);
    }

    /** Totéž u daru z fondu, který byl v roce přijetí mimo předmět daně; ten krátí náklad před vazbami stejně jako osvobozený. */
    public function testCostPartlyCoveredByOutOfScopeFundGiftNeedsTheDeductiblePartOfTheDrawdown(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $spent = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($spent, 80000)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 30000);
        $grant = $this->post('2026-07-01', [['221', 'debit', '100.00'], ['648', 'credit', '100.00']]);
        $decisions = [$this->costDecision($cost, 80000),
            array_replace_recursive($this->releaseDecision($release, $receipt, false), ['payload' => ['facts' => ['receipt' => ['regime' => 'out_of_scope']]]]),
            ['source_id' => 'line:' . $grant, 'payload' => ['title' => 'public_operating_grant', 'evidence' => self::EVIDENCE, 'facts' => ['public_budget' => true]]]];
        $link = static fn (array $overlap): array => [['source_id' => 'line:' . $grant, 'cost_id' => 'line:' . $cost, 'payload' => ['amount_cents' => 10000, 'evidence' => self::EVIDENCE] + $overlap]];
        $rows = $this->rows($this->confirm(2026, 'narrow_vpp', $decisions, 'outside-overlap-full', null, [], null, $link(['deductible_funded_cents' => 10000])));
        self::assertSame(40000, $rows['line:' . $cost]['deductible_cents']);
        // Náklad je jinak uznatelný celý, dotace proto nemůže hradit neuznatelnou část: s nulou by zůstalo uznatelné víc, než zbývá nezaplacené.
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', $decisions, 'outside-overlap-zero', null, [], null, $link(['deductible_funded_cents' => 0])),
            NonprofitTaxAssessmentException::MSG_OVERLAP_SHORT, ['source_id' => 'line:' . $cost, 'overlap_sum_cents' => 0, 'overlap_min_cents' => 10000, 'overlap_capital_cents' => 30000]);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', $decisions, 'outside-overlap-missing', null, [], null, $link([])),
            'U částečně uznatelného nákladu musí být doložen překryv', ['source_id' => 'line:' . $cost, 'field' => 'deductible_funded_cents', 'funding_source_id' => 'line:' . $grant]);
    }

    /**
     * Ruční zúčtování daru (911/648) jako zdroj financování jiného nákladu (vazba financování), s přijetím v ročním testu
     * téhož posouzení: náklad se krátí podle převzatého výsledku testu přijetí (mimo předmět daně), ať ho zúčtování
     * uvádí, nebo ne. Test přijetí krácení neovlivní: přijetí 500, náklad činnosti 800, test vyjde mimo předmět daně.
     */
    public function testReleaseFundingAnotherCostIsReducedByTakenOverTestResultWhetherOrNotDeclared(): void
    {
        $receipt = $this->post('2026-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $cost = $this->lineOf($this->entryOf($this->post('2026-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $other = $this->lineOf($this->entryOf($this->post('2026-07-01', [['518', 'debit', '1000.00'], ['221', 'credit', '1000.00']])), '518');
        $declared = fn (string $regime): array => array_replace_recursive($this->releaseDecision($release, $receipt, false),
            ['payload' => ['facts' => ['receipt' => ['regime' => $regime]]]]);
        $others = [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000), $this->costDecision($other, 100000)];
        $links = [['source_id' => 'line:' . $release, 'cost_id' => 'line:' . $other, 'payload' => ['amount_cents' => 20000, 'evidence' => self::EVIDENCE]]];
        foreach (['plain' => $this->releaseDecision($release, $receipt, false), 'declared' => $declared('out_of_scope')] as $key => $decision) {
            $rows = $this->rows($this->confirm(2026, 'narrow_vpp', [...$others, $decision], 'release-funding-' . $key, null, [], null, $links));
            self::assertSame(['out_of_scope', 'out_of_scope', 'out_of_scope'], [$rows['line:' . $receipt]['classification']['regime'],
                $rows['line:' . $release]['classification']['regime'], $rows['line:' . $cost]['classification']['regime']], $key);
            self::assertSame([80000, 20000], [$rows['line:' . $other]['deductible_cents'], $rows['line:' . $other]['funded_excluded_cents'] ?? null], $key);
        }
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', [...$others, $declared('subject')], 'release-funding-subject',
            null, [], null, $links), 'souhlasit s výsledkem testu jeho přijetí');
    }

    /**
     * Zdroj financování z činnosti A v ročním testu krátí náklad činnosti B před testem B stejně, ať jde o dar zaúčtovaný
     * přímo do výnosů (v testu A), nebo o ruční zúčtování daru, jehož přijetí je v testu A. Činnost A: přijetí 500, dar 200,
     * náklad 800 (mimo předmět daně). Činnost B: výnos 500, náklad 600; bez krácení by vyšla mimo předmět daně, s krácením
     * o 200 financovaných zdrojem mimo předmět daně je předmětem daně.
     */
    public function testReleaseWithReceiptInTestReducesCostOfOtherActivityBeforeItsTestLikeDirectGift(): void
    {
        $this->pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,'KULTURA','Syntetická činnost B')")
            ->execute([$this->axes['activity_kind']['id'], $this->supplier]);
        $second = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,'682','Syntetický účet 682','revenue')")
            ->execute([$this->supplier]);
        $receipt = $this->post('2026-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $costA = $this->lineOf($this->entryOf($this->post('2026-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $gift = $this->lineOf($this->entryOf($this->post('2026-04-02', [['221', 'debit', '200.00'], ['682', 'credit', '200.00']])), '682');
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $dimensions = $this->dimensions;
        $this->dimensions[$this->axes['activity_kind']['id']] = $second;
        $revenueB = $this->lineOf($this->entryOf($this->post('2026-06-01', [['221', 'debit', '500.00'], ['602', 'credit', '500.00']])), '602');
        $costB = $this->lineOf($this->entryOf($this->post('2026-06-02', [['518', 'debit', '600.00'], ['221', 'credit', '600.00']])), '518');
        $this->dimensions = $dimensions;
        $decisions = [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($costA, 80000),
            ['source_id' => 'line:' . $gift, 'payload' => ['title' => 'gift', 'evidence' => self::EVIDENCE, 'facts' => ['claim_exemption' => false,
                'income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => self::EVIDENCE]]],
            $this->releaseDecision($release, $receipt, false),
            ['source_id' => 'line:' . $revenueB, 'payload' => ['title' => 'nonbusiness', 'evidence' => self::EVIDENCE]], $this->nonbusinessCost($costB, 60000)];
        $activities = [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE]],
            ['activity_kind_id' => (string) $second, 'payload' => ['evidence' => self::EVIDENCE]]];
        $outcomes = [];
        foreach (['gift' => $gift, 'release' => $release] as $key => $source) {
            $links = [['source_id' => 'line:' . $source, 'cost_id' => 'line:' . $costB, 'payload' => ['amount_cents' => 20000, 'evidence' => self::EVIDENCE]]];
            $rows = $this->rows($this->confirm(2026, 'narrow_vpp', $decisions, 'activity-order-' . $key, null, [], null, $links, $activities));
            self::assertSame(['out_of_scope', 'out_of_scope'], [$rows['line:' . $receipt]['classification']['regime'],
                $rows['line:' . $source]['classification']['regime']], $key);
            $outcomes[$key] = [$rows['line:' . $revenueB]['classification']['regime'], $rows['line:' . $costB]['deductible_cents'],
                $rows['line:' . $costB]['funded_excluded_cents'] ?? null];
        }
        self::assertSame(['gift' => ['subject', 40000, 20000], 'release' => ['subject', 40000, 20000]], $outcomes);
    }

    /**
     * Storno výnosu z ročního testu (s upozorněním) patří jen k zúčtování daru na majetek: zúčtování výslovně mimo majetek,
     * které vyšlo mimo předmět daně, nelze stornovat jako výnos testu (snížilo by základ o nezdaněnou částku).
     */
    public function testAnnualTestReversalOfNonAssetReleaseIsRefused(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']]);
        $outside = array_replace_recursive($this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'out_of_scope']]]]);
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000), $outside]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '200.00'], ['911', 'credit', '200.00']])), '648');
        $this->reverse($fundLine, $back);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', [array_replace_recursive(
            $this->releaseDecision($back, $receipt, false, ['asset_purpose' => true, 'income_treatment' => 'nonbusiness_activity']),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'subject']]]])], 'annual-non-asset'), 'převzít zařazení');
    }

    /**
     * Zdanitelné zúčtování daru na majetek (mimo roční test): storno v pozdějším roce základ sníží (zúčtování bylo zdaněno),
     * bez upozornění, a samo povinnost podat přiznání nezakládá.
     */
    public function testTaxableAssetReleaseReversedInLaterYearLowersResultWithoutWarning(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false, true),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false, ['asset_purpose' => true])]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp',
            [$this->releaseDecision($back, $receipt, false, ['asset_purpose' => true])], 'no-regime'), 'řádek fondu ' . $this->lineOf($this->entryOf($back), '911'));
        $assessment = $this->confirm(2026, 'broad_vpp', [array_replace_recursive($this->releaseDecision($back, $receipt, false, ['asset_purpose' => true]),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'subject']]]])], 'taxed');
        $row = $this->rows($assessment)['line:' . $back];
        self::assertSame(['subject', 'return', 'zdp_23_3a_14_asset'], [$row['classification']['regime'],
            $row['classification']['method'], $row['classification']['legal_basis']]);
        self::assertSame(-30000, $this->bridge($assessment)['line_cents'][10]);
        $result = $this->view($assessment)['result'];
        self::assertSame([], NonprofitDppoClassificationBridge::priorPeriodWarnings($result));
        self::assertFalse(\MyInvoice\Service\Tax\Nonprofit\NonprofitDppoLegalRules::obligation('broad_vpp', $result['rows'], 0)['required'],
            'Samotné storno zdanitelný příjem nezakládá.');
    }

    /**
     * Výnos daru na majetek z ročního testu činnosti roku zúčtování, test vyšel mimo předmět daně: storno převezme
     * výsledek testu uvedený u odkazu a vyrovná ř. 101 (přebytek na ř. 62), základ pozdějšího roku nesníží. Bez
     * uvedeného výsledku by storno snížilo základ o nezdaněnou částku, proto ho strážce odmítne.
     */
    public function testAnnualTestReversalTakesOverOutOfScopeResultOfReleaseYear(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $asset = ['asset_purpose' => true, 'income_treatment' => 'nonbusiness_activity'];
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, true, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false, $asset)]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp',
            [$this->releaseDecision($back, $receipt, false, $asset)], 'taxed-reversal'), 'uveďte výsledek ročního testu');
        $outside = array_replace_recursive($this->releaseDecision($back, $receipt, false, $asset),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'out_of_scope']]]]);
        $assessment = $this->confirm(2026, 'narrow_vpp', [$outside], 'outside-reversal');
        $row = $this->rows($assessment)['line:' . $back]['classification'];
        self::assertSame(['out_of_scope', 'none'], [$row['regime'], $row['method']]);
        $bridge = $this->bridge($assessment);
        self::assertSame([-30000, 0, 30000], [$bridge['line_cents'][10], $bridge['line_cents'][101], $bridge['line_cents'][62]]);
        self::assertSame(0, $this->view($assessment)['result']['assessed_result_cents'], 'Základ se nesníží.');
        self::assertSame([], NonprofitDppoClassificationBridge::priorPeriodWarnings($this->view($assessment)['result']));
    }

    /**
     * Výnos daru na majetek, který roční test roku zúčtování zdanil: storno zůstává ve výsledku hospodaření a základ
     * sníží (bez upozornění); uvedený výsledek „mimo předmět daně“ strážce odmítne.
     */
    public function testAnnualTestReversalOfTaxedReleaseLowersResult(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '100.00'], ['221', 'credit', '100.00']])), '518');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $asset = ['asset_purpose' => true, 'income_treatment' => 'nonbusiness_activity'];
        $release = $this->rows($this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, true, 'nonbusiness_activity'),
            $this->nonbusinessCost($cost, 10000), $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false, $asset)]));
        self::assertSame(['subject', 'return'], [$release['line:' . $this->lineOf($this->entryOf($fundLine), '648')]['classification']['regime'],
            $release['line:' . $this->lineOf($this->entryOf($fundLine), '648')]['classification']['method']], 'Test činnosti výnos zdanil.');
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $outside = array_replace_recursive($this->releaseDecision($back, $receipt, false, $asset),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'out_of_scope']]]]);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', [$outside], 'outside-taxed'), 'převzít zařazení');
        $taxed = array_replace_recursive($this->releaseDecision($back, $receipt, false, $asset),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'subject']]]]);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', [array_replace_recursive($taxed,
            ['payload' => ['facts' => ['receipt' => ['regime' => 'exempt']]]])], 'invalid-regime'), 'stornovaného zúčtování musí být');
        $assessment = $this->confirm(2026, 'narrow_vpp', [$taxed], 'taxed-reversal');
        self::assertSame('fund_prior_period_reversal', $this->rows($assessment)['line:' . $back]['classification']['legal_basis']);
        self::assertSame(-30000, $this->bridge($assessment)['line_cents'][10]);
        self::assertSame([], NonprofitDppoClassificationBridge::priorPeriodWarnings($this->view($assessment)['result']));
        // Opačný směr: rok zúčtování nejde po potvrzeném stornu znovu posoudit s výsledkem testu mimo předmět daně.
        $more = $this->lineOf($this->entryOf($this->post('2025-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $decisions = [$this->receiptDecision($receipt, false, true, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 10000),
            $this->nonbusinessCost($more, 80000), $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false, $asset)];
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2025, 'narrow_vpp', $decisions, 'reassessed-outside'),
            'stornované v obdobích 2026-01-01');
    }

    /** Storno osvobozeného daru zůstává osvobozené (ř. 109) i s faktem účelového určení a uvedeným výsledkem testu. */
    public function testExemptReversalIgnoresTestResultFact(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, true)]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $decision = array_replace_recursive($this->releaseDecision($back, $receipt, true, ['asset_purpose' => true]), ['payload' => ['facts' => ['receipt' => ['regime' => 'subject']]]]);
        $row = $this->rows($this->confirm(2026, 'broad_vpp', [$decision], 'exempt-asset'))['line:' . $back]['classification'];
        self::assertSame(['exempt', 'none'], [$row['regime'], $row['method']]);
    }

    /**
     * Rozhoduje rok zúčtování: výnos daru na majetek vyšel v roce 2025 (úzký VPP) v ročním testu mimo předmět daně,
     * v roce storna je organizace širší VPP. Uvedený výsledek se převezme a storno vyrovná ř. 101.
     */
    public function testReversalTakesOverTestResultAfterProfileChange(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $fundLine = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $asset = ['asset_purpose' => true, 'income_treatment' => 'nonbusiness_activity'];
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, true, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false, $asset)]);
        $back = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $back);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp',
            [$this->releaseDecision($back, $receipt, false, $asset)], 'broad-no-regime'), 'uveďte výsledek ročního testu');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp', [array_replace_recursive(
            $this->releaseDecision($back, $receipt, false, $asset), ['payload' => ['facts' => ['receipt' => ['regime' => 'subject']]]])], 'broad-subject'), 'převzít zařazení');
        $assessment = $this->confirm(2026, 'broad_vpp', [array_replace_recursive($this->releaseDecision($back, $receipt, false, $asset),
            ['payload' => ['facts' => ['receipt' => ['regime' => 'out_of_scope']]]])], 'broad-reversal');
        self::assertSame([0, 30000], [$this->bridge($assessment)['line_cents'][101], $this->bridge($assessment)['line_cents'][62]]);
    }

    public function testFundCreditsAgainstClassNineAreNotReceiptsInBothReaders(): void
    {
        foreach (['9111', '9112'] as $code) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, $code, 'Syntetický fond ' . $code, 'equity']);
        }
        $allocation = $this->post('2025-02-01', [['931', 'debit', '400.00'], ['911', 'credit', '400.00']]);
        $this->post('2025-02-02', [['9111', 'debit', '100.00'], ['9112', 'credit', '100.00']]);
        $reversal = $this->post('2025-02-03', [['931', 'credit', '400.00'], ['911', 'debit', '400.00']]);
        $this->reverse($allocation, $reversal);
        $receipt = $this->receive('2025-03-01', '50.00');
        $rows = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2025], null, 500)->rows;
        $receipts = array_values(array_map(static fn (array $row): int => $row['line_id'],
            array_filter($rows, static fn (array $row): bool => $row['kind'] === 'receipt')));
        self::assertSame([$receipt], $receipts, 'Příděl 931→911, převod mezi fondy ani jeho storno nejsou přijetím.');
        $findings = $this->container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->periods[2025])['findings'];
        $fund = array_values(array_filter($findings, static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_')));
        self::assertSame([['line_id' => $receipt, 'code' => 'fund_receipt_requires_paged']], $fund);
    }

    public function testReversalOfEntryWithTwoFundCreditsPairsEachLine(): void
    {
        $entry = $this->entryOf($this->post('2025-03-01', [['221', 'debit', '1000.00'], ['911', 'credit', '300.00'], ['911', 'credit', '700.00']]));
        $reversal = $this->entryOf($this->post('2025-05-01', [['221', 'credit', '1000.00'], ['911', 'debit', '300.00'], ['911', 'debit', '700.00']]));
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')->execute([$reversal, $this->supplier, $entry]);
        $fundLines = fn (int $id): array => array_map('intval', $this->pdo->query("SELECT l.id FROM journal_entry_lines l
            JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.entry_id={$id} AND a.account_code='911' ORDER BY l.line_no, l.id")->fetchAll(PDO::FETCH_COLUMN));
        [$first, $second] = $fundLines($entry);
        [$firstBack, $secondBack] = $fundLines($reversal);
        $rows = array_column($this->container->get(NonprofitTaxSnapshotBatchReader::class)
            ->page($this->supplier, $this->periods[2025], null, 500)->rows, null, 'id');
        self::assertSame([-30000, $first], [$rows['line:' . $firstBack]['amount_cents'], $rows['line:' . $firstBack]['origin']['line_id']]);
        self::assertSame([-70000, $second], [$rows['line:' . $secondBack]['amount_cents'], $rows['line:' . $secondBack]['origin']['line_id']],
            'Storno se páruje po řádcích fondu, ne vše na první přijetí.');
    }

    public function testNarrowPublicBenefitNonbusinessGiftOnFundEntersAnnualActivityTest(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $cost = $this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']]);
        $cost = $this->lineOf($this->entryOf($cost), '518');
        $nonbusinessCost = ['source_id' => 'line:' . $cost, 'payload' => ['title' => 'nonbusiness_cost', 'evidence' => self::EVIDENCE,
            'legal_basis' => 'zdp_24_1', 'deductible_cents' => 80000]];
        $first = $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $nonbusinessCost]);
        $row = $this->rows($first)['line:' . $receipt];
        self::assertSame(['out_of_scope', 'none', 'zdp_18a_1a_3_19b_3'], [$row['classification']['regime'],
            $row['classification']['method'], $row['classification']['legal_basis']]);
        self::assertArrayNotHasKey(30, $this->bridge($first)['line_cents'], 'Činnost mimo předmět daně: dar se nepřičítá.');

        $fundLine = $this->post('2026-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2026, 'non_vpp',
            [$this->releaseDecision($release, $receipt, false)], 'taxed'));
        $outside = $this->releaseDecision($release, $receipt, false);
        $outside['payload']['facts']['receipt']['regime'] = 'out_of_scope';
        $second = $this->confirm(2026, 'non_vpp', [$outside], 'outside');
        self::assertSame(20000, $this->bridge($second)['line_cents'][101], 'Zúčtování daru mimo předmět daně zůstává mimo předmět.');
    }

    public function testNarrowPublicBenefitNonbusinessGiftOnFundInTaxableActivityIsAddedAlsoWithFunding(): void
    {
        $taxed = $this->post('2025-03-01', [['221', 'debit', '900.00'], ['911', 'credit', '900.00', true]]);
        $smallCost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '100.00'], ['221', 'credit', '100.00']])), '518');
        $third = $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($taxed, false, false, 'nonbusiness_activity'),
            ['source_id' => 'line:' . $smallCost, 'payload' => ['title' => 'nonbusiness_cost', 'evidence' => self::EVIDENCE,
                'legal_basis' => 'zdp_24_1', 'deductible_cents' => 10000]]], 'subject', null,
            [['pool_kind' => 'expense', 'anchor' => 'line:' . $smallCost, 'payload' => ['evidence' => self::EVIDENCE]]]);
        $row = $this->rows($third)['line:' . $taxed];
        self::assertSame(['subject', 'unbooked_addition'], [$row['classification']['regime'], $row['classification']['method']],
            'Zdanitelná činnost (i ve výpočtu s financováním): dar přijatý na fond se přičte.');
        self::assertSame(90000, $this->bridge($third)['line_cents'][30]);
    }

    public function testNarrowNonbusinessGiftOnFundWithoutActivityIsRefused(): void
    {
        $receipt = $this->receive('2025-03-01', '500.00');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'narrow_vpp',
            [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity')]));
    }

    public function testReleasesWithoutAssessedReceiptAreDocumentedEachSeparately(): void
    {
        $opening = $this->post('2025-01-01', [['221', 'debit', '1000.00'], ['911', 'credit', '1000.00']], 'opening');
        $first = $this->lineOf($this->entryOf($this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $second = $this->lineOf($this->entryOf($this->post('2025-06-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $this->confirm(2025, 'broad_vpp', [
            $this->releaseDecision($first, $opening, true, [], 'Syntetický dar osvobozený v roce přijetí'),
            $this->releaseDecision($second, $opening, false, [], 'Syntetický dar zdaněný v roce přijetí'),
        ]);
        $third = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $assessment = $this->confirm(2026, 'non_vpp', [$this->releaseDecision($third, $opening, true, [], 'Syntetický další dar')]);
        self::assertSame('exempt', $this->rows($assessment)['line:' . $third]['classification']['regime'],
            'Čerpání počátečního stavu se nesjednocuje na jednu volbu, dokládá se každé zvlášť.');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [$this->releaseDecision($third, $opening, true)], 'undocumented'));
    }

    public function testManualReleaseRequiresFundLineReferenceForEveryTitle(): void
    {
        $gift = $this->receive('2025-03-01', '1000.00');
        $allocation = $this->post('2025-02-01', [['931', 'debit', '400.00'], ['911', 'credit', '400.00']], 'profit_distribution');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($gift, false)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $other = fn (?int $line): array => ['source_id' => 'line:' . $release, 'payload' => ['title' => 'other_taxable', 'evidence' => self::EVIDENCE]
            + ($line === null ? [] : ['facts' => ['receipt' => ['line_id' => $line]]])];
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp', [$other(null)], 'none'));
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2026, 'non_vpp', [$other($gift)], 'gift'));
        $assessment = $this->confirm(2026, 'non_vpp', [$other($allocation)], 'allocation');
        self::assertSame('zdp_18', $this->rows($assessment)['line:' . $release]['classification']['legal_basis']);
    }

    public function testReceiptCannotCarryReceiptReference(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $decision = $this->receiptDecision($receipt, false);
        $decision['payload']['facts']['receipt'] = ['line_id' => $receipt];
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'broad_vpp', [$decision]));
    }

    public function testDocumentedManualReleaseRejectsFinalTreatmentOtherThanTakenOver(): void
    {
        $method = ['mode' => 'documented_manual', 'valid_from' => '2027-01-01', 'valid_to' => '2027-12-31',
            'evidence' => self::EVIDENCE, 'legal_basis' => 'Syntetický doložený postup'];
        $receipt = $this->receive('2027-02-01', '1000.00');
        $release = $this->lineOf($this->entryOf($this->post('2027-05-01', [['911', 'debit', '400.00'], ['648', 'credit', '400.00']])), '648');
        $receiptDecision = ['source_id' => 'line:' . $receipt, 'payload' => ['title' => 'gift', 'evidence' => self::EVIDENCE,
            'legal_basis' => 'Syntetické přičtení daru', 'final_regime' => 'subject', 'final_method' => 'unbooked_addition',
            'facts' => ['claim_exemption' => false]]];
        $release = $this->releaseDecision($release, $receipt, false);
        $wrong = $release;
        $wrong['payload'] += ['final_regime' => 'subject', 'final_method' => 'return'];
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2027, 'narrow_vpp', [$receiptDecision, $wrong], 'wrong', $method));
        $right = $release;
        $right['payload'] += ['final_regime' => 'subject', 'final_method' => 'already_taxed'];
        $assessment = $this->confirm(2027, 'narrow_vpp', [$receiptDecision, $right], 'right', $method);
        self::assertSame('zdp_23_4d', $this->rows($assessment)[$right['source_id']]['classification']['legal_basis']);
    }

    /**
     * B1 (kolo 6): editor posílá u polí, která nevyplnil, prázdný řetězec (`final_regime: ''`, `final_method: ''`). Prázdné
     * pole nejvyšší úrovně je neuvedené: uložení ho odstraní a pravidla ho tak čtou i u dříve uložených konceptů. Úbytek
     * fondu i ruční zúčtování daru z fondu (pravidla porovnávají uvedený konečný režim s výsledkem) proto projdou náhledem
     * i potvrzením.
     */
    public function testBlankTopFieldsFromEditorAreNotStated(): void
    {
        $method = ['mode' => 'documented_manual', 'valid_from' => '2027-01-01', 'valid_to' => '2027-12-31',
            'evidence' => self::EVIDENCE, 'legal_basis' => 'Syntetický doložený postup'];
        $header = ['kind' => 'documented', 'entity_kind' => 'narrow_vpp', 'evidence' => self::EVIDENCE];
        $receipt = $this->receive('2027-02-01', '1000.00');
        $release = $this->lineOf($this->entryOf($this->post('2027-05-01', [['911', 'debit', '400.00'], ['648', 'credit', '400.00']])), '648');
        $returned = $this->post('2027-06-01', [['911', 'debit', '100.00'], ['221', 'credit', '100.00']]);
        $blank = ['final_regime' => '', 'final_method' => '', 'cohort' => '', 'legal_basis' => '', 'deductible_cents' => ''];
        $releaseDecision = $this->releaseDecision($release, $receipt, false);
        $releaseDecision['payload'] += $blank;
        $decisions = [
            ['source_id' => 'line:' . $receipt, 'payload' => ['title' => 'gift', 'evidence' => self::EVIDENCE, 'legal_basis' => 'Syntetické přičtení daru',
                'final_regime' => 'subject', 'final_method' => 'unbooked_addition', 'cohort' => '', 'deductible_cents' => '', 'facts' => ['claim_exemption' => false]]],
            $releaseDecision,
            ['source_id' => 'line:' . $returned, 'payload' => ['title' => 'gift_returned', 'evidence' => self::EVIDENCE,
                'facts' => ['receipt' => ['line_id' => $receipt]]] + $blank],
        ];
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $draft = $drafts->openCurrent($this->supplier, $this->periods[2027], $header, $method, $this->actor);
        $draft = $drafts->resetCurrent($this->supplier, $this->periods[2027], $draft['id'], $draft['revision_no'], $header, $method, $this->actor);
        $draft = $drafts->patchActivities($this->supplier, $this->periods[2027], $draft['id'], $draft['revision_no'],
            [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
        $stored = function (array $draft): array {
            $stmt = $this->pdo->prepare('SELECT source_id, payload_json FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? ORDER BY source_id');
            $stmt->execute([$this->supplier, $draft['id']]);
            return array_map(static fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
        };
        // Koncept uložený před opravou: prázdné hodnoty v uloženém rozhodnutí (zápis mimo službu konceptu).
        $legacy = $this->container->get(\MyInvoice\Repository\NonprofitTaxDraftRepository::class)
            ->patchRecords($this->supplier, $draft['id'], $draft['revision_no'], 'decision', $decisions, []);
        self::assertSame('', $stored($legacy)['line:' . $returned]['final_regime']);
        $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class)->prepare($this->contextOf($legacy, 2027));
        // Uložení službou konceptu (cesta editoru) prázdná pole nejvyšší úrovně neuloží.
        $draft = $drafts->patchDecisions($this->supplier, $this->periods[2027], $draft['id'], $legacy['revision_no'], $decisions, [], $this->actor);
        foreach ($stored($draft) as $sourceId => $payload) {
            self::assertSame([], array_keys(array_filter(array_intersect_key($payload, $blank), static fn (mixed $value): bool => $value === '')),
                $sourceId . ': uložené prázdné pole.');
        }
        self::assertArrayNotHasKey('final_regime', $stored($draft)['line:' . $release]);
        $rows = $this->rows(['id' => $this->confirmDraft($draft, 2027, 'blank')]);
        self::assertSame(['subject', 'already_taxed'], [$rows['line:' . $release]['classification']['regime'], $rows['line:' . $release]['classification']['method']]);
        $decrease = $rows['line:' . $returned]['classification'];
        self::assertSame(['out_of_scope', 'none', 'fund_gift_returned'], [$decrease['regime'], $decrease['method'], $decrease['legal_basis']]);
    }

    /**
     * Prázdné pole uvnitř fakt (`facts.receipt.regime: ''`) je neuvedené stejně jako pole nejvyšší úrovně: zúčtování
     * zdaněného daru s prázdným výsledkem testu přijetí projde náhledem i u dříve uloženého konceptu a dá týž výsledek
     * jako bez klíče; uložení službou konceptu prázdné pole neuloží.
     */
    public function testBlankFactFieldIsNotStated(): void
    {
        $receipt = $this->receive('2025-02-01', '1000.00');
        $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '400.00'], ['648', 'credit', '400.00']])), '648');
        $decision = $this->releaseDecision($release, $receipt, false);
        $decision['payload']['facts']['receipt']['regime'] = '';
        $header = ['kind' => 'non_vpp', 'evidence' => self::EVIDENCE];
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $draft = $drafts->openCurrent($this->supplier, $this->periods[2026], $header, null, $this->actor);
        $draft = $drafts->resetCurrent($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $header, null, $this->actor);
        $draft = $drafts->patchActivities($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'],
            [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
        $stored = function (array $draft) use ($release): array {
            $stmt = $this->pdo->prepare('SELECT payload_json FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? AND source_id=?');
            $stmt->execute([$this->supplier, $draft['id'], 'line:' . $release]);
            return json_decode((string) $stmt->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
        };
        // Koncept uložený mimo službu konceptu s prázdnou hodnotou ve faktech.
        $legacy = $this->container->get(\MyInvoice\Repository\NonprofitTaxDraftRepository::class)
            ->patchRecords($this->supplier, $draft['id'], $draft['revision_no'], 'decision', [$decision], []);
        self::assertSame('', $stored($legacy)['facts']['receipt']['regime']);
        // Náhled i potvrzení (strážce volby daru) čtou uložený koncept s prázdnou hodnotou jako neuvedenou.
        $rows = $this->rows(['id' => $this->confirmDraft($legacy, 2026, 'blank-fact')]);
        $classification = $rows['line:' . $release]['classification'];
        self::assertSame(['subject', 'already_taxed', 'zdp_23_4d'], [$classification['regime'], $classification['method'], $classification['legal_basis']]);
        // Uložení službou konceptu prázdné pole ve faktech neuloží.
        $draft = $drafts->openCurrent($this->supplier, $this->periods[2026], $header, null, $this->actor);
        $draft = $drafts->patchDecisions($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], [$decision], [], $this->actor);
        self::assertSame(['line_id' => $receipt], $stored($draft)['facts']['receipt']);
    }

    public function testChangedReceiptDecisionAfterConfirmedReleaseListsReleasePeriods(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $first = $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false)]);
        $this->expectLockedListing2026(fn () => $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)], 'changed'));
        // N2: ani odvolání posouzení roku přijetí nesmí rozhodnutí převzaté čerpáním odstranit.
        $this->expectLockedListing2026(fn () => $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier,
            $this->periods[2025], $first['id'], 'Syntetické přehodnocení', 'withdraw-' . $this->supplier, $this->actor));
        $this->expectLockedListing2026(fn () => $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService::class)
            ->withdraw($this->supplier, $this->periods[2025], $first['id'], 'Syntetické přehodnocení', 'legacy-withdraw-' . $this->supplier, $this->actor));
    }

    /** Q5: přijetí, na které odkazuje potvrzené vrácení pozdějšího roku, nejde přepsat na titul, který není darem. */
    public function testReceiptReferencedByConfirmedReturnCannotBecomeNotIncome(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $returned = $this->post('2026-04-01', [['911', 'debit', '300.00'], ['221', 'credit', '300.00']]);
        $this->confirm(2026, 'broad_vpp', [['source_id' => 'line:' . $returned, 'payload' => ['title' => 'gift_returned',
            'evidence' => self::EVIDENCE, 'facts' => ['receipt' => ['line_id' => $receipt]]]]]);
        $this->expectLockedListing2026(fn () => $this->confirm(2025, 'broad_vpp',
            [['source_id' => 'line:' . $receipt, 'payload' => ['title' => 'not_income', 'evidence' => self::EVIDENCE]]], 'not-income'));
        self::assertNotSame(0, $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)], 'same')['id'], 'Beze změny titulu projde.');
    }

    /** N2: odvolané období z přijetí nečerpá, nové posouzení roku přijetí po stornu ho nevypíše. */
    public function testWithdrawnReleasePeriodDoesNotBlockReceiptYearAfterReversal(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $second = $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false)]);
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2026], $second['id'],
            'Syntetické přehodnocení', 'withdraw-2026-' . $this->supplier, $this->actor);
        $reversal = $this->post('2025-09-01', [['221', 'credit', '1000.00'], ['911', 'debit', '1000.00']]);
        $this->reverse($receipt, $reversal);
        self::assertNotSame(0, $this->confirm(2025, 'broad_vpp',
            [$this->receiptDecision($receipt, false), $this->receiptDecision($reversal, false)], 'reversed')['id']);
    }

    /** N2: storno přijetí v roce přijetí po potvrzeném čerpání pozdějšího roku nové posouzení roku přijetí odmítne. */
    public function testReceiptReversedInReceiptYearAfterConfirmedReleaseBlocksReceiptYearReassessment(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false)]);
        $reversal = $this->post('2025-09-01', [['221', 'credit', '1000.00'], ['911', 'debit', '1000.00']]);
        $this->reverse($receipt, $reversal);
        $this->expectLockedListing2026(fn () => $this->confirm(2025, 'broad_vpp',
            [$this->receiptDecision($receipt, false), $this->receiptDecision($reversal, false)], 'reversed'));
    }

    private function expectLockedListing2026(callable $action): void
    {
        try {
            $action();
            self::fail('Změna rozhodnutí přijetí po potvrzeném čerpání musí být odmítnuta.');
        } catch (NonprofitTaxAssessmentException $failure) {
            self::assertSame('nonprofit_tax_gift_election_locked', $failure->errorCode, $failure->getMessage());
            self::assertStringContainsString('2026-01-01 – 2026-12-31', $failure->getMessage());
        }
    }

    /**
     * Doložená oprava postavení roku přijetí na non_vpp: rozhodnutí VPP o přijetí ji neváže. Platné zúčtování jiného
     * období, které převzalo původní volbu, se nejdřív odvolá; pak projde rok přijetí a zúčtování převezme novou volbu.
     */
    public function testCorrectedReceiptYearStatusReleasesTheGiftElectionAfterWithdrawingItsReleases(): void
    {
        $this->legalProfile(2025, 'narrow_vpp');
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $second = $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, true)]);

        $this->legalProfile(2025, 'non_vpp');
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)], 'corrected'),
            '2026-01-01 – 2026-12-31. Nejdřív posouzení těchto období odvolejte');
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2026], $second['id'],
            'Syntetické přehodnocení', 'withdraw-2026-' . $this->supplier, $this->actor);
        $corrected = $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)], 'corrected-after-withdrawal');
        self::assertSame('zdp_23_3a_14', $this->rows($corrected)['line:' . $receipt]['classification']['legal_basis']);

        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, true)], 'old-election'));
        $reassessed = $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, false)], 'reassessed');
        self::assertSame('zdp_23_4d', $this->rows($reassessed)['line:' . $release]['classification']['legal_basis']);

        // Návrat roku přijetí k VPP obnoví původní volbu; platné zúčtování s novou volbou se pak vypíše k odvolání.
        $this->legalProfile(2025, 'narrow_vpp');
        try {
            $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false)], 'back-changed');
            self::fail('Původní volba VPP musí platit.');
        } catch (NonprofitTaxAssessmentException $failure) {
            self::assertSame('nonprofit_tax_gift_election_locked', $failure->errorCode);
            self::assertStringNotContainsString('2026', $failure->getMessage(), 'Zúčtování 2026 už nese novou volbu, jeho odvolání nepomůže.');
        }
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true)], 'back-original'),
            '2026-01-01 – 2026-12-31. Nejdřív posouzení těchto období odvolejte');
    }

    /**
     * Náhled obnovy ohlásí dar, jehož volbu osvobození převzalo potvrzené zúčtování z jiného roku
     * (cílové postavení ji nepřipouští), a potvrzení po obnově s novým posouzením daru skončí stejným zámkem, dokud se
     * zúčtování neodvolá. Zdaněný dar (volba false) obnovu neblokuje.
     */
    public function testRestorePreviewReportsGiftLockedByReleaseInAnotherYearAndConfirmationAgrees(): void
    {
        $this->legalProfile(2025, 'narrow_vpp');
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, true)]);
        $this->legalProfile(2025, 'non_vpp');

        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $draft = $this->container->get(\MyInvoice\Repository\NonprofitTaxDraftRepository::class)->ownedByActor($this->supplier, $this->periods[2025], $this->actor);
        $plan = $drafts->restorePreview($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], null, null, $this->actor);
        self::assertSame([true, 1], [$plan['posture_changed'], $plan['counts']['blocking']]);
        $restored = $drafts->restore($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], $plan['plan_hash'], null, null, $this->actor);
        $restored = $drafts->resolveProposals($this->supplier, $this->periods[2025], $draft['id'], $restored['revision_no'],
            [['record_kind' => 'decision', 'record_key' => 'line:' . $receipt]], [], $this->actor);
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)], 'locked'),
            '2026-01-01 – 2026-12-31');

        // Zdaněný dar (volba false), jehož volbu také převzalo zúčtování 2026, cílové postavení připouští: obnova ho
        // mezi blokující nezařadí.
        $this->legalProfile(2025, 'narrow_vpp');
        $taxed = $this->receive('2025-04-01', '200.00');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true), $this->receiptDecision($taxed, false)], 'with-taxed');
        $taxedRelease = $this->lineOf($this->entryOf($this->post('2026-06-01', [['911', 'debit', '50.00'], ['648', 'credit', '50.00']])), '648');
        $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, true), $this->releaseDecision($taxedRelease, $taxed, false)], 'taxed-release');
        $this->legalProfile(2025, 'non_vpp');
        $draft = $this->container->get(\MyInvoice\Repository\NonprofitTaxDraftRepository::class)->ownedByActor($this->supplier, $this->periods[2025], $this->actor);
        $plan = $drafts->restorePreview($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], null, null, $this->actor);
        self::assertSame(1, $plan['counts']['blocking'], 'Blokuje jen dar se závaznou volbou osvobození.');
    }

    /**
     * Náhled obnovy po změně postavení počítá výsledek zúčtování daru jako výpočet: přijetí v témže konceptu v ročním
     * testu (úzký VPP) zúčtování převezme výsledek testu (`pending`), mimo VPP je přijetí přičtené a zúčtování
     * zdaněné. Náhled proto výsledek zúčtování ukáže jako změněný, ne „beze změny“.
     */
    public function testRestorePreviewShowsReleaseTakingOverAnnualTestOfReceiptInTheSameDraft(): void
    {
        $this->legalProfile(2025, 'narrow_vpp');
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $release = $this->lineOf($this->entryOf($this->post('2025-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $draft = $this->openDraft(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'),
            $this->nonbusinessCost($cost, 80000), $this->releaseDecision($release, $receipt, false)]);
        $this->legalProfile(2025, 'non_vpp');
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $plan = $drafts->restorePreview($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], null, null, $this->actor);
        self::assertTrue($plan['posture_changed']);
        $rows = [];
        foreach (['carried', 'carried_result_changed', 'review'] as $kind) {
            foreach ($drafts->restorePreviewPage($this->supplier, $this->periods[2025], $draft['id'], $this->actor, $plan['preview_token'], $kind, 0)['rows'] as $row) {
                $rows[$row['source_id']] = $row;
            }
        }
        $row = $rows['line:' . $release] ?? self::fail('Zúčtování v náhledu obnovy chybí.');
        self::assertSame(['pending', 'annual_activity_test', 'subject', 'already_taxed'], [$row['before']['regime'] ?? null, $row['before']['method'] ?? null,
            $row['after']['regime'] ?? null, $row['after']['method'] ?? null], json_encode($row));
    }

    /**
     * Náhled bere přijetí jen z nového podkladu jako výpočet: přijetí odúčtované po vytvoření konceptu výpočet mezi
     * přijetími v ročním testu nenajde, zúčtování proto test nepřevezme a před i po změně postavení je zdaněné
     * (`already_taxed`), ne v testu podle přijetí ze starého snímku.
     */
    public function testRestorePreviewTakesReceiptOnlyFromTheNewSnapshot(): void
    {
        $this->legalProfile(2025, 'narrow_vpp');
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $release = $this->lineOf($this->entryOf($this->post('2025-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $draft = $this->openDraft(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'),
            $this->nonbusinessCost($cost, 80000), $this->releaseDecision($release, $receipt, false)]);
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NULL WHERE supplier_id=? AND id=?')->execute([$this->supplier, $this->entryOf($receipt)]);
        $this->legalProfile(2025, 'non_vpp');
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $plan = $drafts->restorePreview($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], null, null, $this->actor);
        self::assertTrue($plan['posture_changed']);
        $rows = [];
        foreach (['carried', 'carried_result_changed', 'review', 'vanished'] as $kind) {
            foreach ($drafts->restorePreviewPage($this->supplier, $this->periods[2025], $draft['id'], $this->actor, $plan['preview_token'], $kind, 0)['rows'] as $row) {
                $rows[$row['source_id']] = [$kind, $row];
            }
        }
        self::assertSame('vanished', ($rows['line:' . $receipt] ?? [null])[0], 'Odúčtované přijetí v novém podkladu chybí.');
        $row = ($rows['line:' . $release] ?? self::fail('Zúčtování v náhledu obnovy chybí.'))[1];
        self::assertSame(['subject', 'already_taxed', 'subject', 'already_taxed'], [$row['before']['regime'] ?? null, $row['before']['method'] ?? null,
            $row['after']['regime'] ?? null, $row['after']['method'] ?? null], json_encode($row));
    }

    /**
     * I přijetí, které historie ještě neposoudila, zamyká platné doložené zúčtování z jiného roku
     * (assertReleases ho porovná s přijetím v potvrzované revizi). Náhled obnovy dar ohlásí jako blokující a potvrzení
     * skončí stejným zámkem: náhled a potvrzení se shodují.
     */
    public function testRestorePreviewBlocksGiftWhoseUnassessedReceiptWasReleasedInAnotherYear(): void
    {
        $this->legalProfile(2025, 'narrow_vpp');
        $receipt = $this->receive('2025-03-01', '1000.00');
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, true, [], self::EVIDENCE)], 'documented');
        $draft = $this->openDraft(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true)]);
        $this->legalProfile(2025, 'non_vpp');

        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $plan = $drafts->restorePreview($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], null, null, $this->actor);
        self::assertSame([true, 1], [$plan['posture_changed'], $plan['counts']['blocking']]);
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)], 'non-vpp-receipt'),
            '2026-01-01 – 2026-12-31');
    }

    /** Zúčtování v roce přijetí nahrazuje potvrzovaná revize: oprava postavení ho nevypíše jako cizí období. */
    public function testCorrectedReceiptYearStatusCarriesItsOwnReleaseWithIt(): void
    {
        $this->legalProfile(2025, 'narrow_vpp');
        $receipt = $this->receive('2025-03-01', '1000.00');
        $release = $this->lineOf($this->entryOf($this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true), $this->releaseDecision($release, $receipt, true)]);

        $this->legalProfile(2025, 'non_vpp');
        $corrected = $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($release, $receipt, false)], 'corrected');
        self::assertSame('zdp_23_4d', $this->rows($corrected)['line:' . $release]['classification']['legal_basis']);
    }

    /** Odvolané zúčtování nevratnost volby VPP neruší: změna volby pod týmž postavením zůstává zamčená. */
    public function testWithdrawnReleaseDoesNotUnlockPublicBenefitReceiptElection(): void
    {
        $this->legalProfile(2025, 'narrow_vpp');
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $second = $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, true)]);
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2026], $second['id'],
            'Syntetické přehodnocení', 'withdraw-2026-' . $this->supplier, $this->actor);
        try {
            $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false)], 'changed');
            self::fail('Změna volby VPP musí zůstat zamčená.');
        } catch (NonprofitTaxAssessmentException $failure) {
            self::assertSame('nonprofit_tax_gift_election_locked', $failure->errorCode);
            self::assertStringNotContainsString('2026', $failure->getMessage(), 'Odvolané zúčtování už nic nečerpá.');
        }
        // Bez doloženého profilu non_vpp se oprava postavení za výjimku nepovažuje: postavení v rozporu s potvrzeným
        // profilem VPP koncept nepřevezme (#451), takže se k zámku daru vůbec nedostane.
        $this->expectFailure('nonprofit_tax_legal_profile_mismatch',
            fn () => $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)], 'undocumented'));
    }

    /** Čerpání bez posouzeného přijetí drží doloženou volbu roku přijetí na vlastním řádku bez ohledu na postavení. */
    public function testDocumentedReleaseWithoutReceiptAssessmentKeepsItsElection(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $documented = $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, true, [], self::EVIDENCE)], 'documented');
        $this->legalProfile(2026, 'non_vpp');
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false, [], self::EVIDENCE)], 'changed'));
        // Pozdější posouzení roku přijetí doloženou volbu nezmění, ani po odvolání čerpání.
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false)], 'receipt'));
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2026], $documented['id'],
            'Syntetické přehodnocení', 'withdraw-2026-' . $this->supplier, $this->actor);
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false)], 'receipt-after-withdrawal'));
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false)], 'undocumented-after-withdrawal'));
        // Ani rok přijetí s potvrzeným profilem VPP, ani s postavením non_vpp bez doloženého profilu.
        $this->legalProfile(2025, 'narrow_vpp');
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false)], 'receipt-documented-vpp'));
        // Postavení non_vpp proti potvrzenému profilu VPP koncept nepřevezme (#451).
        $this->expectFailure('nonprofit_tax_legal_profile_mismatch',
            fn () => $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)], 'receipt-undocumented-non-vpp'));
        self::assertNotSame(0, $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true)], 'receipt-same')['id']);
    }

    /**
     * Doložená čerpání téhož neposouzeného přijetí uvádějí stejnou volbu roku přijetí (v jiné revizi i v téže revizi);
     * čerpání počátečního stavu fondu se dokládají každé zvlášť (testReleasesWithoutAssessedReceiptAreDocumentedEachSeparately).
     */
    public function testDocumentedReleasesOfOneReceiptCannotDeclareDifferentElections(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $first = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($first, $receipt, true, [], self::EVIDENCE)], 'first');
        $second = $this->lineOf($this->entryOf($this->post('2026-08-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', [
            $this->releaseDecision($first, $receipt, true, [], self::EVIDENCE),
            $this->releaseDecision($second, $receipt, false, [], self::EVIDENCE),
        ], 'second-different'), 'téhož přijetí na fond musí uvést stejnou volbu');
        $this->confirm(2026, 'narrow_vpp', [
            $this->releaseDecision($first, $receipt, true, [], self::EVIDENCE),
            $this->releaseDecision($second, $receipt, true, [], self::EVIDENCE),
        ], 'second-same');

        $other = $this->receive('2025-04-01', '1000.00');
        $a = $this->lineOf($this->entryOf($this->post('2026-09-01', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $b = $this->lineOf($this->entryOf($this->post('2026-10-01', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'narrow_vpp', [
            $this->releaseDecision($first, $receipt, true, [], self::EVIDENCE),
            $this->releaseDecision($second, $receipt, true, [], self::EVIDENCE),
            $this->releaseDecision($a, $other, true, [], self::EVIDENCE),
            $this->releaseDecision($b, $other, false, [], self::EVIDENCE),
        ], 'same-revision'), 'téhož přijetí na fond musí uvést stejnou volbu');
    }

    /** Počáteční stavy dvou analytik fondu: rozporná doložená čerpání každého z nich v jedné revizi projdou. */
    public function testDocumentedReleasesOfTwoOpeningBalancesStayIndependent(): void
    {
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?),(?,?,?,?)')
            ->execute([$this->supplier, '911100', 'Syntetický fond A', 'equity', $this->supplier, '911200', 'Syntetický fond B', 'equity']);
        $openingA = $this->post('2025-01-01', [['221', 'debit', '1000.00'], ['911100', 'credit', '1000.00']], 'opening');
        $openingB = $this->post('2025-01-01', [['221', 'debit', '1000.00'], ['911200', 'credit', '1000.00']], 'opening');
        $lines = [];
        foreach (['911100', '911100', '911200', '911200'] as $index => $account) {
            $lines[] = $this->lineOf($this->entryOf($this->post('2025-0' . ($index + 5) . '-01', [[$account, 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        }
        $assessment = $this->confirm(2025, 'broad_vpp', [
            $this->releaseDecision($lines[0], $openingA, true, [], 'Syntetický dar osvobozený v roce přijetí'),
            $this->releaseDecision($lines[1], $openingA, false, [], 'Syntetický dar zdaněný v roce přijetí'),
            $this->releaseDecision($lines[2], $openingB, true, [], 'Syntetický dar osvobozený v roce přijetí'),
            $this->releaseDecision($lines[3], $openingB, false, [], 'Syntetický dar zdaněný v roce přijetí'),
        ]);
        self::assertSame('exempt', $this->rows($assessment)['line:' . $lines[2]]['classification']['regime']);
    }

    /**
     * Doložená volba čerpání je prohlášení o roce přijetí: posouzení roku přijetí s doloženým postavením non_vpp ji
     * nahradí. Čerpání se odvolá, rok přijetí projde s neosvobozeným darem a čerpání se přizpůsobí jeho rozhodnutí.
     */
    public function testReceiptYearAssessmentWithDocumentedNonPublicBenefitStatusReplacesDocumentedReleaseElection(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $documented = $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, true, [], self::EVIDENCE)], 'documented');
        $this->legalProfile(2025, 'non_vpp');
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)], 'receipt'),
            '2026-01-01 – 2026-12-31. Nejdřív posouzení těchto období odvolejte');
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2026], $documented['id'],
            'Syntetické přehodnocení', 'withdraw-2026-' . $this->supplier, $this->actor);
        $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)], 'receipt-after-withdrawal');
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, true, [], self::EVIDENCE)], 'old-election'));
        $reassessed = $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, false, [], self::EVIDENCE)], 'reassessed');
        self::assertSame('zdp_23_4d', $this->rows($reassessed)['line:' . $release]['classification']['legal_basis']);
        // Další potvrzení nevidí v historii rozpor doložených voleb téhož čerpání (pozdější prohlášení přijetí jen následuje).
        $again = $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, false, [], self::EVIDENCE)], 'again');
        self::assertNotSame(0, $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)], 'receipt-again')['id']);
        // Ani po odvolání obou období nezůstane slepá ulička: rozhodnutí přijetí platí dál.
        $withdraw = $this->container->get(J6AssessmentWithdrawalService::class);
        $withdraw->withdraw($this->supplier, $this->periods[2026], $again['id'], 'Syntetické přehodnocení', 'withdraw-2026-again-' . $this->supplier, $this->actor);
        $latest2025 = (int) $this->pdo->query('SELECT id FROM nonprofit_tax_assessments WHERE supplier_id=' . $this->supplier . ' AND period_id='
            . $this->periods[2025] . ' ORDER BY revision_no DESC LIMIT 1')->fetchColumn();
        $withdraw->withdraw($this->supplier, $this->periods[2025], $latest2025, 'Syntetické přehodnocení', 'withdraw-2025-' . $this->supplier, $this->actor);
        $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)], 'receipt-after-both');
        $afterBoth = $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, false)], 'release-after-both');
        // Po návratu roku přijetí k VPP platí znovu původní prohlášení (osvobozeno), jako u VPP → non_vpp → VPP.
        $this->legalProfile(2025, 'narrow_vpp');
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false)], 'receipt-vpp-false'));
        // Nejistou volbu uložené stránkované revize non_vpp (bez připnutého profilu) přebije dřívější prohlášení:
        // návrat k VPP s původní volbou projde po odvolání zúčtování, které převzalo rozhodnutí non_vpp.
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true)], 'receipt-vpp-true-locked'),
            '2026-01-01 – 2026-12-31. Nejdřív posouzení těchto období odvolejte');
        $withdraw->withdraw($this->supplier, $this->periods[2026], $afterBoth['id'], 'Syntetické přehodnocení', 'withdraw-2026-vpp-' . $this->supplier, $this->actor);
        self::assertNotSame(0, $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true)], 'receipt-vpp-true')['id']);
        self::assertNotSame(0, $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, true)], 'release-vpp-true')['id']);
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, false)], 'release-vpp-false'));
    }

    /** Pozdější doložené zúčtování nejistou volbu přijetí nepřebije: ani po jeho odvolání nejde rok přijetí jako VPP změnit. */
    public function testLaterDocumentedReleaseDoesNotReplaceUncertainReceiptElection(): void
    {
        $this->legalProfile(2025, 'non_vpp');
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $later = $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, false, [], self::EVIDENCE)], 'release');
        $this->legalProfile(2025, 'narrow_vpp');
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2026], $later['id'],
            'Syntetické přehodnocení', 'withdraw-2026-' . $this->supplier, $this->actor);
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, true)], 'receipt-vpp-true'));
        self::assertNotSame(0, $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false)], 'receipt-vpp-false')['id']);
    }

    /** Odvolané zúčtování nezamyká změnu účelového určení přijetí; platné ano, se seznamem období k odvolání. */
    public function testWithdrawnReleaseNoLongerLocksAssetPurposeOfReceipt(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false, true)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $second = $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, false, ['asset_purpose' => true])], 'asset');
        $this->expectFailure('nonprofit_tax_gift_election_locked',
            fn () => $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false, false)], 'asset-change'), '2026-01-01 – 2026-12-31');
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2026], $second['id'],
            'Syntetické přehodnocení', 'withdraw-2026-' . $this->supplier, $this->actor);
        self::assertNotSame(0, $this->confirm(2025, 'non_vpp', [$this->receiptDecision($receipt, false, false)], 'asset-change-after-withdrawal')['id']);
    }

    public function testCapitalEndowmentKeepsFundedCostDeductibleForPublicBenefitTaxpayer(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000, true);
        $vpp = $this->rows($this->confirm(2026, 'broad_vpp', [$this->costDecision($cost, 80000), $this->releaseDecision($release, $receipt, true)]));
        self::assertTrue($vpp['line:' . $release]['fund_release']['capital_endowment']);
        self::assertSame(80000, $vpp['line:' . $cost]['deductible_cents'], '§ 25 odst. 1 písm. i) se u VPP na kapitálové dovybavení nepoužije.');
    }

    public function testCapitalEndowmentDoesNotLiftCostRestrictionOutsidePublicBenefitStatus(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000, true);
        $otherAssessment = $this->confirm(2026, 'non_vpp', [$this->costDecision($cost, 80000), $this->releaseDecision($release, $receipt, true)], 'non-vpp');
        self::assertSame('non_vpp', $this->view($otherAssessment)['result']['profile']);
        $other = $this->rows($otherAssessment);
        self::assertSame(20000, $other['line:' . $cost]['deductible_cents'], 'Mimo postavení VPP se omezení použije.');
    }

    public function testExemptCapitalReleaseWithDeclaredFundingKeepsCostRestriction(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $rows = $this->rows($this->confirm(2026, 'non_vpp', [$this->costDecision($cost, 80000), $this->releaseDecision($release, $receipt, true)],
            'funding', null, [['pool_kind' => 'expense', 'anchor' => 'line:' . $cost, 'payload' => ['evidence' => self::EVIDENCE]]]));
        self::assertSame(20000, $rows['line:' . $cost]['deductible_cents'], 'R6 i ve výpočtu s evidencí financování.');
    }

    /**
     * Zúčtování modulu fondů (zápis `nonprofit_capital`) není ve výpočtu J6 zdrojem financování nákladů: náhled výpočtu
     * s vazbou nebo fondem příjmů skončí touž chybou jako potvrzení krytí. Náklad, na který modul čerpá, krátí výpočet podle
     * čerpání. Modul účelových zdrojů (nabídka a politika zdroje) se tímto pravidlem neřídí.
     */
    public function testCapitalReleaseIsNotAFundingSourceInPreviewOrConfirmation(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $manual = $this->lineOf($this->entryOf($this->post('2026-07-01', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $other = $this->lineOf($this->entryOf($this->post('2026-08-01', [['518', 'debit', '1000.00'], ['221', 'credit', '1000.00']])), '518');
        $decisions = [$this->costDecision($cost, 80000), $this->releaseDecision($release, $receipt, true),
            $this->releaseDecision($manual, $receipt, true), $this->costDecision($other, 100000)];
        $this->confirm(2026, 'non_vpp', $decisions, 'capital-offer');
        $owner = ['accounting_cost_coverage_source_invalid', 'Tento výnos vyžaduje vlastníka původního účetního toku.'];

        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $preview = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class);
        $link = [['source_id' => 'line:' . $release, 'cost_id' => 'line:' . $other, 'payload' => ['amount_cents' => 10000, 'evidence' => self::EVIDENCE]]];
        $pool = [['pool_kind' => 'revenue', 'anchor' => 'line:' . $release, 'payload' => ['evidence' => self::EVIDENCE]]];
        foreach (['link' => [$link, []], 'pool' => [[], $pool]] as $key => [$links, $pools]) {
            $draft = $this->openDraft(2026, 'non_vpp', $decisions);
            if ($pools !== []) {
                $draft = $drafts->patchFundingPools($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $pools, [], $this->actor);
                $draft = $drafts->patchFundingMembers($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], 'revenue', 'line:' . $release,
                    ['line:' . $release], [], $this->actor);
            }
            if ($links !== []) $draft = $drafts->patchFundingLinks($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $links, [], $this->actor);
            $this->expectFailure($owner[0], fn () => $preview->prepare($this->contextOf($draft, 2026)), $owner[1]);
        }
        $this->expectFailure($owner[0], fn () => $this->confirm(2026, 'non_vpp', $decisions, 'capital-link', null, [], null, $link), $owner[1]);
    }

    /**
     * Pravidlo zdroje financování podle původu zápisu (NonprofitTaxRules::fundingSourceOwned) je totéž, které při potvrzení J6
     * uplatní potvrzení krytí (J6FundingCapacity → NativeCostCoverage::income): pro každý původ zápisu výnosu ho potvrzení
     * krytí odmítne chybou vlastníka účetního toku právě tehdy, když ho pravidlo nepřijme.
     */
    public function testFundingSourceRuleMatchesCostCoverageConfirmationForEveryEntryOrigin(): void
    {
        $column = (string) $this->pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='journal_entries' AND COLUMN_NAME='source_type'")->fetchColumn();
        preg_match_all("/'([a-z0-9_]+)'/", $column, $types);
        self::assertContains('accrual_release', $types[1]);
        $coverage = new \MyInvoice\Service\Accounting\Funding\NativeCostCoverage($this->db);
        $differs = [];
        foreach ($types[1] as $type) {
            $line = $this->lineOf($this->entryOf($this->post('2026-03-01', [['221', 'debit', '100.00'], ['648', 'credit', '100.00']], $type)), '648');
            try {
                $coverage->income($this->supplier, $line, ['6']);
                $rejected = false;
            } catch (\MyInvoice\Service\Accounting\PostingException $failure) {
                $rejected = $failure->errorCode === NonprofitTaxRules::FUNDING_SOURCE_INVALID_CODE
                    && $failure->getMessage() === NonprofitTaxRules::FUNDING_SOURCE_INVALID_MESSAGE;
            }
            if ($rejected === NonprofitTaxRules::fundingSourceOwned(['source_type' => $type])) $differs[] = $type;
        }
        self::assertSame([], $differs);
    }

    /**
     * Výnos bez vlastníka účetního toku (dotace rozpouštěná z časového rozlišení, `accrual_release`) zdrojem financování
     * ve výpočtu J6 není: vazbu na něj odmítne náhled stejně jako potvrzení (potvrzení krytí), touž chybou. Posouzení
     * bez vazby na něj projde.
     */
    public function testAccrualReleaseGrantIsRejectedAlikeInPreviewAndConfirmation(): void
    {
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,'691','Syntetický účet 691','revenue')")
            ->execute([$this->supplier]);
        $cost = $this->lineOf($this->entryOf($this->post('2026-02-01', [['518', 'debit', '1000.00'], ['221', 'credit', '1000.00']])), '518');
        $grant = $this->lineOf($this->entryOf($this->post('2026-03-01', [['221', 'debit', '300.00'], ['691', 'credit', '300.00']], 'accrual_release')), '691');
        $decisions = [$this->costDecision($cost, 100000),
            ['source_id' => 'line:' . $grant, 'payload' => ['title' => 'public_operating_grant', 'evidence' => self::EVIDENCE, 'facts' => ['public_budget' => true]]]];
        $link = [['source_id' => 'line:' . $grant, 'cost_id' => 'line:' . $cost, 'payload' => ['amount_cents' => 30000, 'evidence' => self::EVIDENCE]]];
        $owner = [NonprofitTaxRules::FUNDING_SOURCE_INVALID_CODE, NonprofitTaxRules::FUNDING_SOURCE_INVALID_MESSAGE];
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $draft = $this->openDraft(2026, 'narrow_vpp', $decisions);
        $draft = $drafts->patchFundingLinks($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $link, [], $this->actor);
        $this->expectFailure($owner[0], fn () => $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class)
            ->prepare($this->contextOf($draft, 2026)), $owner[1]);
        $this->expectFailure($owner[0], fn () => $this->confirm(2026, 'narrow_vpp', $decisions, 'accrual-link', null, [], null, $link), $owner[1]);
        $rows = $this->rows($this->confirm(2026, 'narrow_vpp', $decisions, 'accrual-plain'));
        self::assertSame(100000, $rows['line:' . $cost]['deductible_cents']);
    }

    /**
     * Sonda zastarání revize uzamčeného období (čte i celý rok) si výsledek pamatuje, dokud se období znovu neotevře:
     * změna deníku bez změny období výsledek nemění, nová verze řádku období ho přepočítá.
     */
    public function testLockedPeriodProbeIsRememberedUntilPeriodChanges(): void
    {
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $receipt = $this->receive('2025-03-01', '500.00');
        $base = $this->confirm(2025, 'narrow_vpp', [$this->nonbusinessCost($cost, 40000)], 'base', via: $this->baseRulesContainer());
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        $revision = null;
        foreach ($this->container->get(NonprofitTaxAssessmentRepository::class)->confirmedHistory($this->supplier) as $candidate) {
            if ((int) $candidate['id'] === $base['id']) $revision = $candidate;
        }
        $rules = \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules::create($this->db);
        self::assertTrue($rules->outdated($revision));
        $this->pdo->prepare("UPDATE journal_entry_lines SET account_id=(SELECT id FROM chart_of_accounts WHERE supplier_id=? AND account_code='602')
            WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->supplier, $receipt]);
        self::assertFalse(\MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules::create($this->db)->outdated($revision), 'Bez řádku fondu nová sonda nic nenajde.');
        self::assertTrue($rules->outdated($revision), 'Uzamčené období: výsledek z paměti.');
        self::assertFalse($rules->outdated($revision, true), 'Čtení se zámkem výsledek čtení bez zámku nepřebírá.');
        $this->pdo->prepare('UPDATE accounting_periods SET row_version=row_version+1 WHERE supplier_id=? AND id=?')->execute([$this->supplier, $this->periods[2025]]);
        self::assertFalse($rules->outdated($revision), 'Nová verze období: sonda znovu.');
    }

    public function testFundGiftReachesDppoReturnLines(): void
    {
        $this->legalProfiles('narrow_vpp');
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false)]);
        $lines = $this->dppoLines(2025);
        self::assertSame([0.0, 50000.0, 50000.0], [$lines[10], $lines[70], $lines[200]], 'R2: a) 14 se přičte na ř. 30 a zvýší základ.');

        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '600.00'], ['648', 'credit', '600.00']])), '648');
        $this->confirm(2026, 'narrow_vpp', [$this->releaseDecision($release, $receipt, false)]);
        $lines = $this->dppoLines(2026);
        self::assertSame([600.0, 600.0, 0.0], [$lines[10], $lines[170], $lines[200]], 'R4: § 23 odst. 4 písm. d) – podruhé se nezdaní.');
    }

    public function testRepostedPairOfGiftOnFundStaysReceiptAndMirrorIsNoRelease(): void
    {
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
            ->execute([$this->supplier, '211', 'Syntetická pokladna', 'asset']);
        $gift = $this->entryOf($this->receive('2025-03-01', '1000.00'));
        $this->pairs($gift, [['221', 'debit', 1], ['911', 'credit', 1]]);
        $correction = $this->entryOf($this->post('2025-03-05', [['911', 'debit', '1000.00'], ['221', 'credit', '1000.00'],
            ['211', 'debit', '1000.00'], ['911', 'credit', '1000.00']]));
        $this->pairs($correction, [['911', 'debit', 1], ['221', 'credit', 1], ['211', 'debit', 2], ['911', 'credit', 2]]);
        $this->pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?,?,1,?,1)')
            ->execute([$this->supplier, $gift, $correction]);

        $mistake = $this->entryOf($this->post('2025-04-01', [['221', 'debit', '500.00'], ['648', 'credit', '500.00']]));
        $this->pairs($mistake, [['221', 'debit', 1], ['648', 'credit', 1]]);
        $fix = $this->entryOf($this->post('2025-04-05', [['648', 'debit', '500.00'], ['221', 'credit', '500.00'],
            ['221', 'debit', '500.00'], ['911', 'credit', '500.00']]));
        $this->pairs($fix, [['648', 'debit', 1], ['221', 'credit', 1], ['221', 'debit', 2], ['911', 'credit', 2]]);
        $this->pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?,?,1,?,1)')
            ->execute([$this->supplier, $mistake, $fix]);

        $rows = $this->readerRows(2025);
        $receipts = array_filter($rows, static fn (array $row): bool => $row['kind'] === 'receipt');
        self::assertSame(150000, array_sum(array_column($receipts, 'amount_cents')),
            'Přeúčtovaná dvojice daru zůstává přijetím (1000) a dar přeúčtovaný z 648 na fond je přijetím (500).');
        $mirror = $this->lineOf($fix, '648');
        self::assertArrayNotHasKey('fund_release', $rows['line:' . $mirror], 'Zrcadlo D648 opravuje výnos, není vrácením zúčtování.');
        $findings = $this->container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->periods[2025])['findings'];
        self::assertContains(['line_id' => $this->fundLineOf($fix, 'credit'), 'code' => 'fund_receipt_requires_paged'], $findings);
        self::assertContains(['line_id' => $this->fundLineOf($correction, 'credit'), 'code' => 'fund_receipt_requires_paged'], $findings);
    }

    public function testPairReversalOfManualReleaseFromEarlierYearIsFlagged(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $release = $this->entryOf($this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]));
        $this->pairs($release, [['911', 'debit', 1], ['648', 'credit', 1]]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($this->lineOf($release, '648'), $receipt, false)]);
        $back = $this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']]));
        $this->pairs($back, [['648', 'debit', 1], ['911', 'credit', 1]]);
        $this->pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?,?,1,?,1)')
            ->execute([$this->supplier, $release, $back]);
        $row = $this->readerRows(2026)['line:' . $this->lineOf($back, '648')];
        self::assertTrue($row['fund_release']['prior_period_reversal']);
        self::assertSame($this->lineOf($release, '648'), $row['fund_release']['reversed_line_id']);
        $assessment = $this->confirm(2026, 'non_vpp', [$this->releaseDecision($this->lineOf($back, '648'), $receipt, false)]);
        self::assertSame('zdp_23_4d', $this->rows($assessment)['line:' . $this->lineOf($back, '648')]['classification']['legal_basis'],
            'Storno dvojice se zařadí jako storno celého zápisu.');
    }

    public function testAllocationSplitAcrossPageBoundaryIsNotAReceipt(): void
    {
        $this->post('2025-02-01', [['911', 'credit', '400.00'], ['931', 'debit', '400.00']]);
        $receipt = $this->receive('2025-03-01', '50.00');
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $receipts = [];
        $after = null;
        do {
            $page = $reader->page($this->supplier, $this->periods[2025], $after, 1);
            foreach ($page->rows as $row) if ($row['kind'] === 'receipt') $receipts[] = $row['line_id'];
            $after = $page->nextCursor;
        } while ($after !== null);
        self::assertSame([$receipt], $receipts, 'Kredit 911 na stránce před debetem 931 není přijetím.');
    }

    public function testPriorPeriodReceiptReversalStaysOutOfAnnualActivityTestAndDoesNotLock(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $release = $this->lineOf($this->entryOf($this->post('2025-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $outside = $this->releaseDecision($release, $receipt, false);
        $outside['payload']['facts']['receipt']['regime'] = 'out_of_scope';
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($cost, 80000),
            $outside]);
        $reversal = $this->post('2026-02-01', [['221', 'credit', '300.00'], ['911', 'debit', '300.00', true]]);
        $this->reverse($receipt, $reversal);
        $revenue = $this->lineOf($this->entryOf($this->post('2026-03-01', [['221', 'debit', '1000.00'], ['602', 'credit', '1000.00']])), '602');
        $spent = $this->lineOf($this->entryOf($this->post('2026-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $decisions = [$this->receiptDecision($reversal, false, false, 'nonbusiness_activity'),
            ['source_id' => 'line:' . $revenue, 'payload' => ['title' => 'nonbusiness', 'evidence' => self::EVIDENCE]], $this->nonbusinessCost($spent, 80000)];
        foreach (['memory' => [], 'funding' => [['pool_kind' => 'expense', 'anchor' => 'line:' . $spent, 'payload' => ['evidence' => self::EVIDENCE]]]] as $key => $pools) {
            $rows = $this->rows($this->confirm(2026, 'narrow_vpp', $decisions, $key, null, $pools));
            self::assertSame('subject', $rows['line:' . $revenue]['classification']['regime'], $key . ': storno z dřívějšího roku nesmí zkreslit test.');
            self::assertSame('fund_prior_period_reversal', $rows['line:' . $reversal]['classification']['legal_basis']);
        }
    }

    public function testGiftReleaseFromProfitAllocationIsRefused(): void
    {
        $allocation = $this->post('2025-02-01', [['931', 'debit', '400.00'], ['911', 'credit', '400.00']]);
        $release = $this->lineOf($this->entryOf($this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'broad_vpp',
            [$this->releaseDecision($release, $allocation, true, [], 'Syntetické tvrzení o daru')]));
    }

    /**
     * Výběr řádku přijetí v editoru rozhodnutí (J6ReceiptCandidates) nabídne přesně řádky, které potvrzení přijme:
     * přijetí téže analytiky fondu nejpozději v den zúčtování, ze kterého zbývá aspoň částka zúčtování, ne jinou analytiku,
     * pozdější období, stornované přijetí, cizí firmu ani (u daru) příděl ze zisku. Zbývající částka odečte čerpání potvrzených ostatních období.
     */
    public function testReceiptCandidatesReadHistoryInTheirOwnTransaction(): void
    {
        // Požadavek HTTP nemá otevřenou transakci; nabídka si otevře vlastní (dřív 500 „Current assessment reads require a transaction“).
        $receipt = $this->fundLineOf($this->entryOf($this->receive('2026-02-01', '1000.00')), 'credit');
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->committed(function () use ($receipt, $release): void {
            self::assertSame([$receipt], array_column($this->receiptCandidates(2026, $release, 'gift')['rows'], 'line_id'));
            self::assertFalse($this->pdo->inTransaction(), 'Výběr transakci po sobě uzavře.');
        });
    }

    /**
     * Nabídka čte potvrzenou historii bez zámku: zámek potvrzování nebo odvolávání (FOR UPDATE nad posouzeními firmy)
     * na jiném spojení ji nezdrží a nabídka sama potvrzování neblokuje.
     */
    public function testReceiptCandidatesDoNotWaitForAssessmentLocks(): void
    {
        $receipt = $this->receive('2025-02-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->committed(function () use ($receipt, $release): void {
            $holder = $this->separateConnection();
            try {
                $holder->pdo()->beginTransaction();
                $lock = $holder->pdo()->prepare('SELECT id FROM nonprofit_tax_assessments WHERE supplier_id=? FOR UPDATE');
                $lock->execute([$this->supplier]);
                self::assertNotSame([], $lock->fetchAll(), 'Zámek drží potvrzená posouzení firmy.');
                $this->pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
                $started = microtime(true);
                $rows = $this->receiptCandidates(2026, $release, 'gift')['rows'];
                self::assertLessThan(1.0, microtime(true) - $started, 'Nabídka nečeká na zámek posouzení.');
                self::assertSame([$receipt], array_column($rows, 'line_id'));
            } finally {
                if ($holder->pdo()->inTransaction()) $holder->pdo()->rollBack();
                $holder->close();
                $this->pdo->exec('SET SESSION innodb_lock_wait_timeout=DEFAULT');
            }
        });
    }

    /**
     * Řádky konceptu pro nabídku přijetí chce strážce po dávkách kandidátů (až 10 na požadavek). V rámci požadavku
     * (GiftElectionReadMemo::run) se každý chunk snímku přečte a ověří nejvýš jednou, i když se další dávka nebo
     * hledání řádku editoru ptá na jiné řádky téhož chunku.
     */
    public function testDraftElectionRowsReadEachChunkOncePerRequest(): void
    {
        $receipt = $this->receive('2025-02-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $first = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $second = $this->lineOf($this->entryOf($this->post('2026-06-01', [['911', 'debit', '50.00'], ['648', 'credit', '50.00']])), '648');
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $header = ['kind' => 'broad_vpp', 'evidence' => self::EVIDENCE];
        $draft = $drafts->openCurrent($this->supplier, $this->periods[2026], $header, null, $this->actor);
        $draft = $drafts->resetCurrent($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $header, null, $this->actor);
        $draft = $drafts->patchDecisions($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'],
            [$this->releaseDecision($first, $receipt, false), $this->releaseDecision($second, $receipt, false)], [], $this->actor);
        $context = new J6DraftContext($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
        $queries = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftQueryService::class);
        $reads = [];
        $memo = new \MyInvoice\Service\Tax\Nonprofit\GiftElectionReadMemo();
        $found = $memo->run(function () use ($memo, $context, $draft, $header, $queries, &$reads, $receipt, $first, $second): array {
            $rows = new \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftElectionRows($this->db,
                $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilterScan::class), $memo, $context,
                (int) $draft['source_manifest_id'], function (int $after) use ($queries, $context, &$reads): array {
                    $reads[] = $after;
                    return $queries->sourcePage($context, $after);
                }, \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftRestorePlanner::posture($header), $second, static fn (): null => null);
            // Řádek editoru, pak dvě dávky strážce a znovu jiný řádek téhož chunku.
            $source = $rows->rowsByLine([$second]);
            $batches = [$rows->forOrigins([$receipt]), $rows->forOrigins([$receipt])];
            return [$source, $batches, $rows->rowsByLine([$first])];
        });
        [$source, [$batch, $again], $other] = $found;
        self::assertSame([$second], array_keys($source));
        self::assertSame([$first], array_keys($other));
        self::assertSame([$receipt], array_keys($batch), 'Čerpání druhého řádku konceptu (řádek editoru se vynechá).');
        self::assertSame($batch, $again);
        self::assertNotSame([], $reads);
        self::assertSame(array_values(array_unique($reads)), $reads, 'Každý chunk snímku se v požadavku čte nejvýš jednou.');
    }

    /**
     * Čtení strážce volby daru a úbytků fondu po id řádků nebo období jdou po dávkách nejvýše 1000 id: 2500 id jsou
     * u každého tři připravené dotazy (zdroje na otevření fondu navíc tři na rozpoznání převodu zůstatku).
     */
    public function testGiftElectionAndFundDecreaseQueriesAreBatchedByThousand(): void
    {
        $prepared = fn (): int => (int) $this->db->pdo()->query("SELECT VARIABLE_VALUE FROM information_schema.SESSION_STATUS WHERE VARIABLE_NAME='COM_STMT_PREPARE'")->fetchColumn();
        $measure = function (callable $call) use ($prepared): int {
            $before = $prepared();
            try {
                $call();
            } catch (NonprofitTaxAssessmentException) {
            }
            $count = $prepared() - $before;
            $before = $prepared();
            return $count - ($prepared() - $before);
        };
        $ids = range(2147480000, 2147482499);
        $guard = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard::class);
        $private = static fn (string $method): \Closure => (new \ReflectionMethod($guard, $method))->getClosure($guard);
        $decreases = $this->container->get(NonprofitFundDecreases::class);
        self::assertSame([3, 3, 3, 3, 3], [
            $measure(fn () => $private('loadOpeningLines')($this->supplier, $ids)),
            $measure(fn () => $private('loadFundLines')($this->supplier, $ids)),
            $measure(fn () => $private('loadFundAccountCodes')($this->supplier, $ids)),
            $measure(fn () => $private('lockedPeriods')($this->supplier, $ids)),
            $measure(fn () => $private('lockedByReleases')($this->supplier, $ids, 'withdraw')),
        ], 'strážce volby daru');
        self::assertSame([3, 6, 3, 3, 3, 3], [
            $measure(fn () => $decreases->returned($this->supplier, $ids)),
            $measure(fn () => $decreases->returnedForSources($this->supplier, $ids)),
            $measure(fn () => $decreases->pendingForSources($this->supplier, $ids)),
            $measure(fn () => $decreases->reversedLines($this->supplier, $ids)),
            $measure(fn () => $decreases->voidedFundLines($this->supplier, $ids)),
            $measure(fn () => NonprofitFundOpening::carriedLines($this->db, $this->supplier, $ids)),
        ], 'úbytky fondu');
    }

    /**
     * Dotazy nabídky přijetí po id (účty přijetí, debety účtů fondu v období, řádky událostí modulu fondů) jdou po dávkách
     * nejvýše 1000 id: 2500 id jsou u každého tři připravené dotazy (u debetů navíc jedno čtení hranic období).
     */
    public function testDraftElectionRowsQueriesAreBatchedByThousand(): void
    {
        $this->receive('2026-02-01', '100.00');
        $rows = new \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftElectionRows($this->db,
            $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilterScan::class),
            new \MyInvoice\Service\Tax\Nonprofit\GiftElectionReadMemo(), new J6DraftContext($this->supplier, $this->periods[2026], 1, 1, $this->actor, str_repeat('0', 64)),
            0, static fn (int $after): array => ['rows' => [], 'findings' => [], 'next_cursor' => null],
            \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftRestorePlanner::posture(['kind' => 'broad_vpp', 'evidence' => self::EVIDENCE]), 0, static fn (): null => null);
        $prepared = fn (): int => (int) $this->db->pdo()->query("SELECT VARIABLE_VALUE FROM information_schema.SESSION_STATUS WHERE VARIABLE_NAME='COM_STMT_PREPARE'")->fetchColumn();
        $measure = function (string $method, array $ids) use ($rows, $prepared): int {
            $call = new \ReflectionMethod($rows, $method);
            $before = $prepared();
            $call->invoke($rows, $ids);
            $count = $prepared() - $before;
            $before = $prepared();
            return $count - ($prepared() - $before);
        };
        $ids = range(2147480000, 2147482499);
        self::assertSame([3, 4, 3], [$measure('originAccounts', $ids), $measure('fundDebitLines', $ids), $measure('capitalLines', $ids)]);
    }

    /**
     * Nabídka čte potvrzené revize přes mezipaměť ověřeného čtení (klíč id revize a kořenový otisk výsledku): nová
     * revize téhož období ani odvolání nikdy nevrátí stará čerpání.
     */
    public function testReceiptCandidatesHistoryCacheFollowsRevisions(): void
    {
        $receipt = $this->receive('2025-02-01', '1000.00');
        $first = $this->lineOf($this->entryOf($this->post('2025-06-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $revision = $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($first, $receipt, false)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '50.00'], ['648', 'credit', '50.00']])), '648');
        $remaining = fn (): array => array_column($this->receiptCandidates(2026, $release, 'gift')['rows'], 'remaining_cents', 'line_id');
        self::assertSame([$receipt => 70000], $remaining());
        $cache = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\J6HistoryProjectionCache::class);
        self::assertStringStartsWith($this->historyDirectory, $cache->supplierDirectory($this->supplier), 'Test nepíše do skutečného úložiště.');
        $cached = glob($cache->supplierDirectory($this->supplier) . DIRECTORY_SEPARATOR . 'rev-' . $revision['id'] . '-*.json') ?: [];
        self::assertCount(1, $cached, 'Revize je v mezipaměti nabídky.');
        $history = array_values(array_filter($this->container->get(\MyInvoice\Repository\NonprofitTaxAssessmentRepository::class)->confirmedHistory($this->supplier, false),
            static fn (array $row): bool => (int) $row['id'] === (int) $revision['id']));
        self::assertSame(iterator_to_array($this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard::class)->rowsOf($history[0]), false),
            json_decode((string) file_get_contents($cached[0]), true, flags: JSON_THROW_ON_ERROR), 'Položka je beze ztráty tvar ověřeného čtení.');
        self::assertSame([$receipt => 70000], $remaining(), 'Druhé čtení z mezipaměti.');

        // Nová revize roku 2025 s dalším čerpáním: nový klíč, čerpání 300 + 100.
        $second = $this->lineOf($this->entryOf($this->post('2025-07-01', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $next = $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($first, $receipt, false),
            $this->releaseDecision($second, $receipt, false)], 'second');
        self::assertSame([$receipt => 60000], $remaining());
        // Odvolání: období 2025 nemá platnou revizi, nic nečerpá.
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2025], $next['id'],
            'Syntetické přehodnocení', 'withdraw-cache-' . $this->supplier, $this->actor);
        self::assertSame([$receipt => 100000], $remaining());
    }

    /**
     * Nabídka = potvrzení i v titulu: přijetí potvrzené jako „není příjmem“ se zúčtování daru nenabídne (potvrzení
     * by skončilo 409 gift_election_locked) a naopak dar se nenabídne zúčtování s titulem, který darem není.
     */
    public function testReceiptCandidatesRespectTheConfirmedReceiptTitle(): void
    {
        $notIncome = $this->receive('2025-02-01', '1000.00');
        $gift = $this->receive('2025-02-02', '800.00');
        $this->confirm(2025, 'broad_vpp', [['source_id' => 'line:' . $notIncome, 'payload' => ['title' => 'not_income', 'evidence' => self::EVIDENCE]],
            $this->receiptDecision($gift, false)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $ids = fn (?string $title): array => array_column($this->receiptCandidates(2026, $release, $title)['rows'], 'line_id');
        self::assertSame([$gift], $ids('gift'));
        self::assertSame([$notIncome], $ids('other_taxable'));
        self::assertSame([$notIncome, $gift], $ids(null), 'Bez titulu se nabídne přijetí s titulem, se kterým ho potvrzení přijme.');
        $taxable = fn (int $receipt): array => ['source_id' => 'line:' . $release, 'payload' => ['title' => 'other_taxable',
            'evidence' => self::EVIDENCE, 'facts' => ['receipt' => ['line_id' => $receipt]]]];
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2026, 'broad_vpp',
            [$this->releaseDecision($release, $notIncome, false)], 'gift-from-not-income'));
        $this->expectFailure('nonprofit_tax_gift_election_locked', fn () => $this->confirm(2026, 'broad_vpp', [$taxable($gift)], 'taxable-from-gift'));
        $this->confirm(2026, 'broad_vpp', [$this->releaseDecision($release, $gift, false)], 'gift-from-gift');
        $this->confirm(2026, 'broad_vpp', [$taxable($notIncome)], 'taxable-from-not-income');
    }

    /**
     * Nabídka hodnotí přijetí rozhodnuté v témž konceptu stejně jako potvrzení: přijetí „není příjmem“ se daru
     * nenabídne, dar z konceptu je přijatelný bez dokladu o zdanění a čerpání ostatních řádků konceptu snižuje zbytek.
     */
    public function testReceiptCandidatesIncludeDecisionsOfTheSameDraft(): void
    {
        $receipt = $this->fundLineOf($this->entryOf($this->receive('2026-02-01', '1000.00')), 'credit');
        $first = $this->lineOf($this->entryOf($this->post('2026-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $notIncome = ['source_id' => 'line:' . $receipt, 'payload' => ['title' => 'not_income', 'evidence' => self::EVIDENCE]];

        self::assertSame([], $this->receiptCandidates(2026, $release, 'gift', [], [$notIncome])['rows'], 'Přijetí „není příjmem“ z konceptu dar nečerpá.');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp',
            [$notIncome, $this->releaseDecision($release, $receipt, false)], 'draft-not-income'));

        $rows = $this->receiptCandidates(2026, $release, 'gift', [], [$this->receiptDecision($receipt, false)])['rows'];
        self::assertSame([$receipt], array_column($rows, 'line_id'));
        self::assertSame(['confirmed' => false, 'decided_in_draft' => true, 'needs_treatment_evidence' => false, 'receipt_title' => 'gift',
            'receipt_claim_exemption' => false, 'remaining_cents' => 100000],
            array_intersect_key($rows[0], array_flip(['confirmed', 'decided_in_draft', 'needs_treatment_evidence', 'receipt_title', 'receipt_claim_exemption', 'remaining_cents'])));

        // Čerpání jiného řádku téhož konceptu se odečte; vlastní rozhodnutí posuzovaného řádku nahrazuje editor.
        $decisions = [$this->receiptDecision($receipt, false), $this->releaseDecision($first, $receipt, false), $this->releaseDecision($release, $receipt, false)];
        self::assertSame([70000], array_column($this->receiptCandidates(2026, $release, 'gift', [], $decisions)['rows'], 'remaining_cents'));
        $this->confirm(2026, 'broad_vpp', $decisions, 'draft-draws');
    }

    /**
     * B5 (kolo 6): úbytek fondu v konceptu, který pravidla odmítnou (tady bez doložení), potvrzení konceptu nepustí.
     * Nabídka přijetí ho proto nesmí vynechat: nezapočtený by ukázal vyšší zbývající částku, než potvrzení dovolí.
     * Počítá se do stropu přijetí jako čerpání (konzervativně), takže vyčerpané přijetí se s kladným zůstatkem nenabídne.
     */
    public function testReceiptCandidatesCountRejectedDraftDecreaseTowardsTheReceiptCap(): void
    {
        $receipt = $this->fundLineOf($this->entryOf($this->receive('2026-02-01', '1000.00')), 'credit');
        $returned = $this->post('2026-03-01', [['911', 'debit', '1000.00'], ['221', 'credit', '1000.00']]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $valid = ['source_id' => 'line:' . $returned, 'payload' => ['title' => 'gift_returned', 'evidence' => self::EVIDENCE,
            'facts' => ['receipt' => ['line_id' => $receipt]]]];
        $rejected = $valid;
        unset($rejected['payload']['evidence']);
        $offered = fn (array $decrease): array => array_column($this->receiptCandidates(2026, $release, 'gift', [],
            [$this->receiptDecision($receipt, false), $decrease])['rows'], 'remaining_cents', 'line_id');
        self::assertSame([], $offered($valid), 'Vrácení celého daru přijetí vyčerpá.');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp',
            [$this->receiptDecision($receipt, false), $rejected, $this->releaseDecision($release, $receipt, false)], 'rejected-decrease'));
        $remaining = $offered($rejected);
        self::assertTrue(!isset($remaining[$receipt]) || $remaining[$receipt] <= 0,
            'Úbytek, který pravidla odmítnou, nesmí zvýšit nabízený zůstatek: ' . json_encode($remaining));
    }

    public function testReceiptCandidatesAreExactlyTheReceiptsConfirmationAccepts(): void
    {
        foreach (['911100' => 'Syntetický fond A', '911200' => 'Syntetický fond B'] as $code => $name) {
            $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,'equity')")
                ->execute([$this->supplier, $code, $name]);
        }
        $own = $this->post('2025-02-01', [['221', 'debit', '1000.00'], ['911100', 'credit', '1000.00']]);
        $other = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911200', 'credit', '500.00']]);
        $profit = $this->post('2025-04-01', [['931', 'debit', '400.00'], ['911100', 'credit', '400.00']]);
        $small = $this->fundLineOf($this->entryOf($this->post('2025-04-02', [['221', 'debit', '100.00'], ['911100', 'credit', '100.00']])), 'credit');
        $voided = $this->fundLineOf($this->entryOf($this->post('2025-04-03', [['221', 'debit', '900.00'], ['911100', 'credit', '900.00']])), 'credit');
        $reversal = $this->fundLineOf($this->entryOf($this->post('2025-04-04', [['221', 'credit', '900.00'], ['911100', 'debit', '900.00']])), 'debit');
        $this->reverse($voided, $reversal);
        $own = $this->fundLineOf($this->entryOf($own), 'credit');
        $other = $this->fundLineOf($this->entryOf($other), 'credit');
        $profit = $this->fundLineOf($this->entryOf($profit), 'credit');
        $earlier = $this->lineOf($this->entryOf($this->post('2025-06-01', [['911100', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($own, false), $this->receiptDecision($other, false), $this->receiptDecision($small, false),
            $this->receiptDecision($voided, false), $this->receiptDecision($reversal, false), $this->releaseDecision($earlier, $own, false)]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911100', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $later = $this->fundLineOf($this->entryOf($this->post('2026-06-01', [['221', 'debit', '500.00'], ['911100', 'credit', '500.00']])), 'credit');
        $foreign = $this->createIsolatedSupplier($this->pdo, $this->supplier);
        $foreignPeriod = $this->container->get(AccountingPeriodRepository::class)->create($foreign, 2026, '2026-01-01', '2026-12-31');
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,'911100','Cizí fond','equity')")->execute([$foreign]);
        $foreignAccount = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,source_type,description,posted_at) VALUES(?,?,'2026-01-10','CIZI-F','manual','Cizí dar',NOW())")
            ->execute([$foreign, $foreignPeriod]);
        $this->pdo->prepare("INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,1,?,'credit','900.00')")
            ->execute([$foreign, (int) $this->pdo->lastInsertId(), $foreignAccount]);
        $foreignLine = (int) $this->pdo->lastInsertId();

        $ids = fn (array $page): array => array_column($page['rows'], 'line_id');
        $gift = $this->receiptCandidates(2026, $release, 'gift');
        self::assertSame([$own], $ids($gift), 'Dar čerpá jen přijetí téže analytiky do dne zúčtování, ne příděl ze zisku.');
        self::assertSame(['id' => 'line:' . $own, 'line_id' => $own, 'date' => '2025-02-01', 'account_code' => '911100', 'amount_cents' => 100000,
            'period_id' => $this->periods[2025], 'fiscal_year' => 2025, 'confirmed' => true, 'from_profit' => false, 'remaining_cents' => 80000],
            array_intersect_key($gift['rows'][0], array_flip(['id', 'line_id', 'date', 'account_code', 'amount_cents', 'period_id', 'fiscal_year',
                'confirmed', 'from_profit', 'remaining_cents'])));
        self::assertNull($gift['next']);
        self::assertSame([$own, $profit], $ids($this->receiptCandidates(2026, $release, null)), 'Bez titulu daru je příděl ze zisku přijatelný.');
        self::assertTrue($this->receiptCandidates(2026, $release, null)['rows'][1]['from_profit']);

        // Potvrzení přijme právě nabídnuté řádky a ostatní odmítne.
        foreach ([[$other, 'stejného analytického účtu fondu'], [$later, 'nejpozději v den zúčtování'], [$profit, 'přídělem ze zisku'], [$small, 'přesahují částku přijetí'], [$voided, 'Stornované přijetí'],
            [$foreignLine, 'kreditní řádek fondu']] as $index => [$line, $message]) {
            $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp',
                [$this->releaseDecision($release, $line, false), $this->receiptDecision($later, false)], 'candidate-' . $index), $message);
        }
        $this->confirm(2026, 'broad_vpp', [$this->releaseDecision($release, $own, false), $this->receiptDecision($later, false)], 'candidate-own');

        // Úbytek fondu: přijetí téže analytiky do dne úbytku (i pozdější přijetí roku 2026), bez přídělu ze zisku.
        $decrease = $this->fundLineOf($this->entryOf($this->post('2026-07-01', [['911100', 'debit', '100.00'], ['221', 'credit', '100.00']])), 'debit');
        $returned = $this->receiptCandidates(2026, $decrease, 'gift_returned');
        self::assertSame([$own, $small, $later], $ids($returned));
        self::assertSame([80000, 10000, 50000], array_column($returned['rows'], 'remaining_cents'), 'Zbývá přijetí bez čerpání potvrzených ostatních období.');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->receiptCandidates(2026, $later, null),
            'patří jen k zúčtování fondu');
        $this->expectFailure('nonprofit_tax_source_not_found', fn () => $this->receiptCandidates(2026, $foreignLine, null));
    }

    public function testManualReleaseCannotReferenceAFutureReceipt(): void
    {
        $receipt = $this->receive('2026-03-01', '1000.00');
        $release = $this->lineOf($this->entryOf($this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'broad_vpp',
            [$this->releaseDecision($release, $receipt, true, [], self::EVIDENCE)]), 'nejpozději v den zúčtování');
    }

    /** Zúčtování z fondu odkazující na převedený počáteční stav zaúčtovaný po dni zúčtování: rozhoduje den (předchází kontrole převodu). */
    public function testManualReleaseReferencingALaterCarriedOpeningFailsOnTheDate(): void
    {
        $receipt = $this->receive('2025-02-01', '500.00');
        $opening = $this->post('2026-01-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00']], 'opening');
        $release = $this->lineOf($this->entryOf($this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'broad_vpp',
            [$this->receiptDecision($receipt, true), $this->releaseDecision($release, $opening, true, [], self::EVIDENCE)]), 'nejpozději v den zúčtování');
    }

    /** Čerpání zdroje modulu fondů (zdroj na řádku přijetí, ne na převodu) smí odkazovat jen na přijetí, ze kterého zdroj čerpá. */
    public function testCapitalSourceReleaseMustReferenceItsOwnReceipt(): void
    {
        $other = $this->receive('2026-01-15', '500.00');
        $receipt = $this->receive('2026-02-01', '500.00');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $policy = ['kind' => 'fund', 'source_line_id' => $receipt, 'asset_id' => null, 'provider_id' => null,
            'revenue_tax_regime_id' => $this->axes['tax_regime']['values']['subject'], 'title' => 'Syntetický dar',
            'purpose' => 'Syntetický účel', 'evidence' => self::EVIDENCE, 'decision_authority' => 'Syntetický orgán',
            'valid_from' => '2025-01-01', 'valid_to' => '2030-12-31', 'activity_kind_ids' => [$this->kind], 'account_prefixes' => ['518']];
        $source = $capital->confirmSource($this->supplier, $policy, $capital->previewSource($this->supplier, $policy)['input_hash'],
            self::EVIDENCE, 'own-source', $this->actor);
        $cost = $this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $capital->confirmFund($this->supplier, $source['id'], $cost, 30000, '2026-06-01',
            $capital->previewFund($this->supplier, $source['id'], $cost, 30000, '2026-06-01')['input_hash'], self::EVIDENCE, 'own-use', $this->actor);
        $release = (int) $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            JOIN nonprofit_capital_events ev ON ev.supplier_id=l.supplier_id AND ev.entry_id=l.entry_id
            WHERE l.supplier_id={$this->supplier} AND ev.source_id={$source['id']} AND a.account_code='648'")->fetchColumn();
        $base = [$this->costDecision($cost, 0), $this->receiptDecision($receipt, false), $this->receiptDecision($other, false)];
        // Nabídka = potvrzení: čerpání zdroje se nabídne jen jeho přijetí (pravidlo výpočtu i strážce).
        self::assertSame([$receipt], array_column($this->receiptCandidates(2026, $release, null, [], $base)['rows'], 'line_id'));
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [...$base, $this->releaseDecision($release, $other, false)], 'other-receipt'), 'ze kterého modul fondů čerpá');
        self::assertNotSame(0, $this->confirm(2026, 'non_vpp', [...$base, $this->releaseDecision($release, $receipt, false)], 'own')['id']);
    }

    public function testManualReleaseCannotUseANegativeFundCreditAsReceipt(): void
    {
        $entry = $this->container->get(PostingService::class)->postDocument($this->supplier, 'manual', null, [
            ['account_code' => '221', 'side' => 'debit', 'amount' => '1000.00', 'is_red_storno' => true],
            ['account_code' => '911', 'side' => 'credit', 'amount' => '1000.00', 'is_red_storno' => true],
        ], ['entry_date' => '2025-03-01', 'description' => 'Syntetický zápis', 'posted' => true, 'posted_by' => $this->actor]);
        $receipt = $this->fundLineOf($entry, 'credit');
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp',
            [$this->releaseDecision($release, $receipt, true, [], self::EVIDENCE)]), 'Stornované přijetí na fond nelze čerpat');
    }

    public function testManualReleaseCannotUseAReversalCreditAsReceipt(): void
    {
        $originalRelease = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $reversal = $this->post('2025-06-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']]);
        $this->reverse($originalRelease, $reversal);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp',
            [$this->releaseDecision($release, $reversal, true, [], self::EVIDENCE)]), 'Stornované přijetí na fond nelze čerpat');
    }

    public function testManualReleaseMustDrawFromTheReferencedFundAccount(): void
    {
        foreach (['9111', '9112'] as $code) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, $code, 'Syntetický fond ' . $code, 'equity']);
        }
        $receipt = $this->post('2025-03-01', [['221', 'debit', '1000.00'], ['9111', 'credit', '1000.00']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false)]);
        $wrong = $this->lineOf($this->entryOf($this->post('2026-05-01', [['9112', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $right = $this->lineOf($this->entryOf($this->post('2026-06-01', [['9111', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $allocation = $this->fundLineOf($this->entryOf($this->post('2026-01-02', [['931', 'debit', '300.00'], ['9112', 'credit', '300.00']])), 'credit');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp', [$this->releaseDecision($wrong, $receipt, false),
            $this->releaseDecision($right, $receipt, false)], 'wrong'));
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($right, $receipt, false),
            ['source_id' => 'line:' . $wrong, 'payload' => ['title' => 'other_taxable', 'evidence' => self::EVIDENCE,
                'facts' => ['receipt' => ['line_id' => $allocation]]]]], 'right');
        $this->addToAssertionCount(1);
    }

    public function testAssetGiftActivityIsDecidedOnEachRelease(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $decision = $this->receiptDecision($receipt, false, true);
        unset($decision['payload']['facts']['income_treatment'], $decision['payload']['facts']['income_attribution_evidence']);
        $this->confirm(2025, 'broad_vpp', [$decision]);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $cost = $this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $nonbusiness = $this->releaseDecision($release, $receipt, false, ['income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => self::EVIDENCE]);
        $nonbusiness['payload']['facts']['asset_purpose'] = true;
        $rows = $this->rows($this->confirm(2026, 'narrow_vpp', [$nonbusiness, $this->nonbusinessCost($cost, 80000)]));
        self::assertSame(['out_of_scope', 'zdp_18a_1a_3_19b_3'], [$rows['line:' . $release]['classification']['regime'],
            $rows['line:' . $release]['classification']['legal_basis']], 'Dar na majetek se zdaní až zúčtováním, v testu roku zúčtování.');
    }

    public function testDocumentedManualAssetReleaseInNonbusinessActivityMayBeOutOfScope(): void
    {
        $method = ['mode' => 'documented_manual', 'valid_from' => '2027-01-01', 'valid_to' => '2027-12-31',
            'evidence' => self::EVIDENCE, 'legal_basis' => 'Syntetický doložený postup'];
        $receipt = $this->receive('2027-02-01', '1000.00');
        $release = $this->lineOf($this->entryOf($this->post('2027-05-01', [['911', 'debit', '400.00'], ['648', 'credit', '400.00']])), '648');
        $decision = $this->releaseDecision($release, $receipt, false, ['income_treatment' => 'nonbusiness_activity']);
        $decision['payload']['facts']['asset_purpose'] = true;
        $decision['payload'] += ['final_regime' => 'out_of_scope', 'final_method' => 'none'];
        $rows = $this->rows($this->confirm(2027, 'narrow_vpp', [['source_id' => 'line:' . $receipt, 'payload' => ['title' => 'gift',
            'evidence' => self::EVIDENCE, 'legal_basis' => 'Syntetický dar na majetek', 'final_regime' => 'subject', 'final_method' => 'deferred',
            'facts' => ['claim_exemption' => false]]], $decision], 'manual', $method));
        self::assertSame('out_of_scope', $rows['line:' . $release]['classification']['regime']);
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

    /**
     * N1 + Q1: posouzení potvrzené podle pravidel čtečky před přijetím na fond (BASE) v otevřeném období, jehož
     * podklady řádky fondu obsahují, zastará (ověřuje se nejnovějšími pravidly). V uzamčeném období, kde ho znovu
     * potvrdit nejde, zůstane platné s upozorněním (J6 i DPPO) a DPPO z něj jde sestavit (bez ř. 30). Nový koncept
     * přijetí vidí a revize potvrzená podle nových pravidel na nové přijetí zastará.
     */
    public function testAssessmentConfirmedUnderEarlierReaderRulesStaysCurrentInLockedPeriod(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $receipt = $this->receive('2025-03-01', '500.00');
        $base = $this->confirm(2025, 'narrow_vpp', [$this->nonbusinessCost($cost, 40000)], 'base', via: $this->baseRulesContainer());
        $manifest = $this->pdo->prepare('SELECT m.header_json FROM nonprofit_tax_assessments a
            JOIN nonprofit_tax_snapshot_manifests m ON m.supplier_id=a.supplier_id AND m.id=a.source_manifest_id WHERE a.supplier_id=? AND a.id=?');
        $manifest->execute([$this->supplier, $base['id']]);
        self::assertArrayNotHasKey(J6SourceRules::KEY, json_decode((string) $manifest->fetchColumn(), true), 'Podklady podle dřívějších pravidel nesou hlavičku bez verze.');
        self::assertArrayNotHasKey('line:' . $receipt, $this->rows($base));
        $open = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2025], true);
        self::assertContains(['code' => 'assessment_stale'], $open['findings'], 'V otevřeném období s přijetím na fond revize podle BASE zastará.');
        self::assertSame([], $open['warnings']);
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);

        $check = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2025], true);
        self::assertSame([], $check['findings'], 'Posouzení uzamčeného období potvrzené před změnou čtečky nesmí zastarat.');
        self::assertSame([['code' => 'fund_rules_outdated']], $check['warnings'], 'Uzamčené období s řádky fondu: upozornění bez blokace.');
        self::assertTrue($check['complete']);
        self::assertSame($base['id'], (int) $this->view($base)['id']);
        self::assertSame([-400.0, 0.0], [$this->dppoLines(2025)[10], $this->dppoLines(2025)[30] ?? 0.0], 'DPPO uzamčeného roku jde sestavit podle potvrzeného posouzení.');
        self::assertCount(1, array_filter($this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier, 2025, [])['warnings'],
            static fn (string $warning): bool => str_contains($warning, 'neznala dary přes fond')), 'DPPO uzamčeného roku upozorní na pravidla bez fondu.');
        self::assertSame('receipt', $this->readerRows(2025)['line:' . $receipt]['kind'], 'Nový koncept přijetí na fond vidí.');

        $later = $this->lineOf($this->entryOf($this->post('2026-02-01', [['518', 'debit', '100.00'], ['221', 'credit', '100.00']])), '518');
        $current = $this->confirm(2026, 'narrow_vpp', [$this->nonbusinessCost($later, 10000)], 'current');
        self::assertTrue($this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2026], true)['complete']);
        $this->receive('2026-03-01', '200.00');
        $stale = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2026], true);
        self::assertContains(['code' => 'assessment_stale'], $stale['findings'], 'Revize podle nových pravidel na nové přijetí zastará.');
        self::assertNotSame(0, $current['id']);
    }

    /**
     * N1 + Q1 v legacy (JSON) cestě: snímek podle pravidel BASE nezná zjištění přijetí na fond a nemá klíč verze.
     * V otevřeném období s přijetím na fond revize zastará, v uzamčeném zůstane aktuální s upozorněním.
     */
    public function testLegacyRevisionConfirmedUnderEarlierRulesStaysCurrent(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->receive('2025-03-01', '500.00');
        $sources = $this->container->get(NonprofitTaxSourceRepository::class);
        $base = $sources->snapshot($this->supplier, $this->periods[2025], false, J6SourceRules::BASE);
        $latest = $sources->snapshot($this->supplier, $this->periods[2025]);
        self::assertArrayNotHasKey(J6SourceRules::KEY, $base);
        self::assertSame([], array_filter($base['findings'], static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_')));
        self::assertSame(J6SourceRules::LATEST, $latest[J6SourceRules::KEY]);
        self::assertNotSame([], array_filter($latest['findings'], static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_')));
        $this->appendLegacyBaseRevision($this->container, $this->supplier, $this->periods[2025], $this->actor, $this->kind,
            fn (array $source): array => ['title' => 'cost', 'evidence' => self::EVIDENCE, 'legal_basis' => 'zdp_24_1',
                'deductible_cents' => $source['amount_cents']], 'legacy-base-' . $this->supplier);
        $open = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2025], true);
        self::assertContains(['code' => 'assessment_stale'], $open['findings'], 'V otevřeném období s přijetím na fond legacy revize zastará.');
        try {
            $this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier, 2025, []);
            self::fail('DPPO ze zastaralé legacy revize nejde sestavit.');
        } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $failure) {
            self::assertStringContainsString('Potvrďte posouzení J6 období znovu', $failure->getMessage());
        }
        self::assertFalse($this->container->get(FundingAssessmentEvidence::class)->periodReceipt($this->supplier, $this->periods[2025], true)['current'] ?? null);
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        $check = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2025], true);
        self::assertSame([], $check['findings'], 'Legacy revize uzamčeného období potvrzená před změnou čtečky se ověřuje v pravidlech BASE.');
        self::assertSame([['code' => 'fund_rules_outdated']], $check['warnings']);
        self::assertTrue($this->container->get(FundingAssessmentEvidence::class)->periodReceipt($this->supplier, $this->periods[2025], true)['current'] ?? null,
            'Financování nákladů bere legacy revizi uzamčeného období podle jejích pravidel jako aktuální.');
        self::assertSame(['line:' . $cost], array_column($base['sources'], 'id'), 'Podle pravidel BASE není přijetí na fond zdrojem.');
    }

    /**
     * Q1: revize podle BASE v otevřeném období zastará jen tehdy, když podklady podle nejnovějších pravidel obsahují
     * řádky fondu. Příděl ze zisku do fondu (řádek 911 bez přijetí a zúčtování) ani období bez fondu ji nezastará.
     */
    public function testBaseRevisionInOpenPeriodStaysCurrentWithoutFundRows(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->confirm(2025, 'narrow_vpp', [$this->nonbusinessCost($cost, 40000)], 'base', via: $this->baseRulesContainer());
        $guard = fn (): array => $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2025], true);
        self::assertSame([[], []], [$guard()['findings'], $guard()['warnings']], 'Období bez účtu fondu: revize BASE zůstává aktuální.');
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        self::assertSame([[], []], [$guard()['findings'], $guard()['warnings']], 'Uzamčený rok bez řádků fondu upozornění nedostane.');
        $this->pdo->prepare("UPDATE accounting_periods SET status='open' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        $this->post('2025-06-01', [['931', 'debit', '800.00'], ['911', 'credit', '800.00']], 'profit_distribution');
        self::assertSame([[], []], [$guard()['findings'], $guard()['warnings']], 'Příděl ze zisku není řádkem fondu: revize BASE zůstává aktuální.');
        $decrease = $this->post('2025-06-15', [['911', 'debit', '200.00'], ['221', 'credit', '200.00']]);
        self::assertContains(['code' => 'assessment_stale'], $guard()['findings'], 'Úbytek fondu k rozhodnutí revizi BASE v otevřeném období zastará.');
        $this->reverse($decrease, $this->post('2025-06-16', [['221', 'debit', '200.00'], ['911', 'credit', '200.00']]));
        self::assertSame([[], []], [$guard()['findings'], $guard()['warnings']], 'Stornovaný úbytek řádkem fondu není.');
        $this->receive('2025-07-01', '300.00');
        self::assertContains(['code' => 'assessment_stale'], $guard()['findings'], 'Přijetí na fond revizi BASE v otevřeném období zastará.');
    }

    /**
     * N3: složený zápis bez dvojic s kreditem fondu proti debetu 648 nebo třídy 9 i jinému debetu (dar spolu se
     * zúčtováním nebo převodem) se nehádá: obě čtečky vrátí blokující zjištění. Stornovaný takový zápis už ne,
     * čistý příděl 931/911 bez dalšího debetu zjištěním není.
     */
    public function testCompoundFundEntryWithoutPairsIsAFindingInBothReaders(): void
    {
        $withRelease = $this->post('2025-03-01', [['221', 'debit', '1000.00'], ['911', 'credit', '1000.00'], ['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $giftLine = $this->fundLineOf($this->entryOf($withRelease), 'credit');
        $withTransfer = $this->post('2025-04-01', [['221', 'debit', '500.00'], ['931', 'debit', '200.00'], ['911', 'credit', '700.00']]);
        $reversed = $this->post('2025-05-01', [['221', 'debit', '400.00'], ['931', 'debit', '100.00'], ['911', 'credit', '500.00']]);
        $this->reverse($reversed, $this->post('2025-05-02', [['221', 'credit', '400.00'], ['931', 'credit', '100.00'], ['911', 'debit', '500.00']]));
        $this->post('2025-06-01', [['931', 'debit', '800.00'], ['911', 'credit', '800.00']], 'profit_distribution');
        // Počáteční stav z průvodce je jeden zápis bez dvojic (fond proti rozvažnému účtu třídy 9 i aktiva): systémový zápis.
        $this->post('2025-01-01', [['931', 'debit', '900.00'], ['911', 'credit', '900.00'], ['221', 'debit', '900.00'], ['931', 'credit', '900.00']], 'opening');
        // Táž kombinace daru a převodu s očíslovanými dvojicemi je jednoznačná.
        $paired = $this->entryOf($this->post('2025-07-01', [['221', 'debit', '300.00'], ['911', 'credit', '300.00'], ['931', 'debit', '100.00'], ['911', 'credit', '100.00']]));
        $this->pairs($paired, [['221', 'debit', 1], ['911', 'credit', 1], ['931', 'debit', 2], ['911', 'credit', 2]]);
        // Čerpání fondu spolu s úhradou nákladu v jednom zápisu bez dvojic: nejednoznačné, ne „vrácení daru“.
        $mixed = $this->entryOf($this->post('2025-08-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00'], ['518', 'debit', '300.00'], ['221', 'credit', '300.00']]));
        $mixedDebit = $this->fundLineOf($mixed, 'debit');

        $page = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2025], null, 500);
        $ambiguous = array_values(array_filter($page->findings, static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_')));
        usort($ambiguous, static fn (array $a, array $b): int => $a['line_id'] <=> $b['line_id']);
        self::assertSame([['line_id' => $giftLine, 'code' => 'fund_entry_ambiguous'], ['line_id' => $withTransfer, 'code' => 'fund_entry_ambiguous'],
            ['line_id' => $mixedDebit, 'code' => 'fund_entry_ambiguous']], $ambiguous);
        $pagedFindings = [];
        $after = null;
        do {
            $slice = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2025], $after, 1);
            foreach ($slice->findings as $finding) if (str_starts_with($finding['code'], 'fund_')) $pagedFindings[] = $finding;
            $after = $slice->nextCursor;
        } while ($after !== null);
        usort($pagedFindings, static fn (array $a, array $b): int => $a['line_id'] <=> $b['line_id']);
        self::assertSame($ambiguous, $pagedFindings, 'Zápis rozdělený na hranici stránek se posoudí stejně.');
        $giftPair = $this->pdo->prepare("SELECT id FROM journal_entry_lines WHERE supplier_id=? AND entry_id=? AND pair_no=1 AND side='credit'");
        $giftPair->execute([$this->supplier, $paired]);
        self::assertSame(['line:' . (int) $giftPair->fetchColumn()], array_values(array_map(static fn (array $row): string => $row['id'],
            array_filter($page->rows, static fn (array $row): bool => $row['kind'] === 'receipt'))), 'Nejednoznačný kredit fondu se přijetím nehádá.');
        $base = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2025], null, 500, false, J6SourceRules::BASE);
        self::assertSame([], array_filter($base->findings, static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_')));

        $legacy = array_column(array_filter($this->container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->periods[2025])['findings'],
            static fn (array $finding): bool => $finding['code'] === 'fund_receipt_requires_paged'), 'line_id');
        self::assertContains($giftLine, $legacy);
        self::assertContains($withTransfer, $legacy);
    }

    public function testSourceFindingsRespectSignedAmountsOfRedFundCorrections(): void
    {
        $credit = $this->post('2025-04-01', [['221', 'debit', '500.00'], ['931', 'debit', '200.00'], ['911', 'credit', '700.00']]);
        $mixed = $this->entryOf($this->post('2025-08-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00'], ['518', 'debit', '300.00'], ['221', 'credit', '300.00']]));
        $this->pdo->prepare('UPDATE journal_entry_lines SET is_red_storno=1 WHERE supplier_id=? AND entry_id IN (?,?)')
            ->execute([$this->supplier, $this->entryOf($credit), $mixed]);
        $service = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFindingService::class);
        $page = $service->lines($this->supplier, $this->periods[2025], 'fund_entry_ambiguous', '911', null, 50);
        self::assertSame([$credit => -70000, $this->fundLineOf($mixed, 'debit') => 30000], array_column($page['rows'], 'amount_cents', 'line_id'));
    }

    /** Zjištění podkladů musí nejednoznačný zápis fondu ukázat (účet, zápis, částka), i když mezi řádky podkladu není. */
    public function testSourceFindingsShowAmbiguousFundEntries(): void
    {
        $credit = $this->post('2025-04-01', [['221', 'debit', '500.00'], ['931', 'debit', '200.00'], ['911', 'credit', '700.00']]);
        $undimensioned = $this->lineOf($this->entryOf($this->post('2025-05-01', [['518', 'debit', '50.00'], ['221', 'credit', '50.00']])), '518');
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $undimensioned]);
        $mixed = $this->entryOf($this->post('2025-08-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00'], ['518', 'debit', '300.00'], ['221', 'credit', '300.00']]));
        $debit = $this->fundLineOf($mixed, 'debit');
        $service = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFindingService::class);
        $fund = array_values(array_filter($service->summary($this->supplier, $this->periods[2025])['groups'],
            static fn (array $group): bool => $group['code'] === 'fund_entry_ambiguous'));
        self::assertCount(1, $fund);
        self::assertSame(['911', 2], [$fund[0]['account_code'], $fund[0]['line_count']]);
        self::assertNotEmpty($fund[0]['account_name']);

        $page = $service->lines($this->supplier, $this->periods[2025], 'fund_entry_ambiguous', '911', null, 50);
        self::assertSame([[$credit, 70000, 'fund'], [$debit, -30000, 'fund']],
            array_map(static fn (array $row): array => [$row['line_id'], $row['amount_cents'], $row['kind']], $page['rows']));
        self::assertSame([$this->entryOf($credit), $mixed], array_column($page['rows'], 'entry_id'));
        // Po jednom řádku a bez filtru: pořadí podkladů, nic nechybí ani se neopakuje.
        $seen = [];
        $after = null;
        do {
            $page = $service->lines($this->supplier, $this->periods[2025], null, null, $after, 1);
            array_push($seen, ...array_column($page['rows'], 'line_id'));
            $after = $page['next_cursor'] === null ? null
                : new \MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotCursor($page['next_cursor']['entry_date'], $page['next_cursor']['entry_id'], $page['next_cursor']['line_id']);
        } while ($after !== null && count($seen) < 20);
        self::assertSame(array_values(array_unique($seen)), $seen);
        self::assertSame([$credit, $undimensioned, $debit], array_values(array_intersect($seen, [$credit, $undimensioned, $debit])));

        // Postup z nápovědy (storno a rozdělené zaúčtování) zjištění odstraní, i když storno zrcadlí smíšený debet do kreditu.
        $this->reverse($credit, $this->post('2025-04-02', [['221', 'credit', '500.00'], ['931', 'credit', '200.00'], ['911', 'debit', '700.00']]));
        $this->reverse($debit, $this->post('2025-08-02', [['911', 'credit', '300.00'], ['648', 'debit', '300.00'], ['518', 'credit', '300.00'], ['221', 'debit', '300.00']]));
        self::assertNotContains('fund_entry_ambiguous', array_column($service->summary($this->supplier, $this->periods[2025])['groups'], 'code'));
        $after = null;
        do {
            $slice = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2025], $after, 1);
            self::assertNotContains('fund_entry_ambiguous', array_column($slice->findings, 'code'), 'Storno rozdělené na hranici stránek.');
            $after = $slice->nextCursor;
        } while ($after !== null);
    }

    /** Starší (JSON) cesta fond neumí: členění řádkům nechybí, hláška proto nesmí posílat do Zjištění podkladů. */
    public function testLegacyAssessmentNamesUnsupportedFundLines(): void
    {
        $this->receive('2025-03-01', '500.00');
        $this->expectFailure('nonprofit_tax_sources_incomplete', fn () => $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService::class)
            ->preview($this->supplier, $this->periods[2025], ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'],
                'activities' => [], 'decisions' => [], 'funding' => []]), 'Účetní podklady obsahují řádky fondu (účet 911), které toto posouzení nezná. Posuďte období v daňovém posouzení po řádcích.');
    }

    /**
     * Zjištění jen podle dřívějších pravidel legacy revize (kompenzace a cíle alokace zrušené v témže období, zdroj doplněný
     * až po zrušení): Zjištění podkladů žádné neukáže, DPPO proto žádá nové potvrzení, ne opravu členění.
     */
    public function testDppoAsksForNewConfirmationWhenOnlyEarlierRulesHaveFindings(): void
    {
        $this->legalProfiles('narrow_vpp');
        $this->post('2026-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']]);
        $this->appendLegacyBaseRevision($this->container, $this->supplier, $this->periods[2026], $this->actor, $this->kind,
            fn (array $source): array => ['title' => 'cost', 'evidence' => self::EVIDENCE, 'legal_basis' => 'zdp_24_1',
                'deductible_cents' => $source['amount_cents']], 'legacy-findings-' . $this->supplier);
        $cost = $this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $cost]);
        $gather = function (): string {
            try {
                $this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier, 2026, []);
            } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $failure) {
                return $failure->errorCode;
            }
            return '';
        };
        self::assertSame('nonprofit_dppo_sources_incomplete', $gather(), 'Chybějící členění podle platných pravidel zůstává zjištěním.');
        self::assertSame('nonprofit_dppo_sources_incomplete', $this->currentViewCode(), 'Stejně původní posouzení u použití úspory.');
        $batch = $this->allocateJointly($cost);
        $this->jointAllocations()->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'joint-cancel']);
        self::assertTrue($this->container->get(\MyInvoice\Repository\DimensionAssignmentRepository::class)->replaceLineDimensions($this->supplier, $cost,
            $this->dimensions, array_fill_keys(array_keys($this->dimensions), ['origin' => 'explicit', 'ref' => null])));
        $sources = $this->container->get(NonprofitTaxSourceRepository::class);
        self::assertSame([], $sources->snapshot($this->supplier, $this->periods[2026])['findings']);
        self::assertNotSame([], $sources->snapshot($this->supplier, $this->periods[2026], false, J6SourceRules::BASE)['findings']);
        self::assertSame('nonprofit_dppo_assessment_required', $gather());
        self::assertSame('nonprofit_dppo_j6_receipt_invalid', $this->currentViewCode());
        // Uzávěrka vidí totéž: jen zastaralou revizi, ne podklady k opravě.
        $check = fn (): array => array_column($this->container->get(NonprofitTaxAssessmentGuard::class)
            ->closingCheck($this->supplier, $this->periods[2026], true)['findings'], 'code');
        self::assertSame(['assessment_stale'], $check());
        // Uzavřené období se čte podle pravidel revize; řádek fondu, který starší cesta neumí, na závěru nic nemění.
        $this->receive('2026-08-01', '500.00');
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2026]]);
        self::assertSame('nonprofit_dppo_assessment_required', $gather());
        self::assertSame(['assessment_stale'], $check());
        // Nejednoznačný zápis fondu by nové potvrzení po otevření období zastavil, proto jsou na řadě podklady.
        $this->pdo->prepare("UPDATE accounting_periods SET status='open' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2026]]);
        $this->post('2026-09-01', [['221', 'debit', '500.00'], ['931', 'debit', '200.00'], ['911', 'credit', '700.00']]);
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2026]]);
        self::assertSame('nonprofit_dppo_sources_incomplete', $gather());
        self::assertSame(['sources_incomplete', 'assessment_stale'], $check());
    }

    /** Totéž u stránkované revize: uzávěrka hlásí jen zastaralé posouzení, chybějící členění podle platných pravidel dál jako podklady. */
    public function testClosingCheckOfPagedRevisionIgnoresFindingsOfEarlierRulesOnly(): void
    {
        $this->legalProfiles('narrow_vpp');
        $first = $this->lineOf($this->entryOf($this->post('2026-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->confirm(2026, 'narrow_vpp', [$this->costDecision($first, 40000)], 'earlier', via: $this->rulesContainer(J6SourceRules::FUND_GIFTS));
        $check = fn (): array => array_column($this->container->get(NonprofitTaxAssessmentGuard::class)
            ->closingCheck($this->supplier, $this->periods[2026], true)['findings'], 'code');
        $view = $this->currentViewCode(...);
        self::assertSame([], $check());
        self::assertSame('', $view());
        $cost = $this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $cost]);
        self::assertSame(['sources_incomplete', 'assessment_stale'], $check());
        self::assertSame('nonprofit_dppo_sources_incomplete', $view());
        $batch = $this->allocateJointly($cost);
        $this->jointAllocations()->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'joint-cancel']);
        self::assertTrue($this->container->get(\MyInvoice\Repository\DimensionAssignmentRepository::class)->replaceLineDimensions($this->supplier, $cost,
            $this->dimensions, array_fill_keys(array_keys($this->dimensions), ['origin' => 'explicit', 'ref' => null])));
        self::assertSame(['assessment_stale'], $check());
        self::assertSame('nonprofit_dppo_j6_receipt_invalid', $view(), 'Podle platných pravidel jsou podklady úplné.');
    }

    /**
     * Nejednoznačný zápis fondu po potvrzení původního posouzení je zjištění k opravě: DPPO, úspora ani kontrola uzávěrky
     * neradí jen nové potvrzení, které by neprošlo. Běžné přijetí na fond opravu nepotřebuje.
     */
    public function testAmbiguousFundEntryAfterLegacyConfirmationIsReportedAsIncompleteSources(): void
    {
        $this->legalProfiles('narrow_vpp');
        $this->confirmLegacyEmpty();
        $dppo = $this->dppoFailure(...);
        $check = fn (): array => array_column($this->container->get(NonprofitTaxAssessmentGuard::class)
            ->closingCheck($this->supplier, $this->periods[2026], true)['findings'], 'code');
        self::assertSame('', $this->currentViewCode());

        $this->receive('2026-03-01', '500.00');
        self::assertSame('nonprofit_dppo_assessment_required', $dppo()[0]);
        self::assertStringContainsString('řádky fondu', $dppo()[1]);
        self::assertSame('nonprofit_dppo_j6_receipt_invalid', $this->currentViewCode());
        self::assertNotContains('sources_incomplete', $check());
        $this->setPeriodStatus('closed');
        self::assertStringContainsString('až po jeho otevření', $dppo()[1]);
        $this->setPeriodStatus('open');

        $this->post('2026-04-01', [['221', 'debit', '500.00'], ['931', 'debit', '200.00'], ['911', 'credit', '700.00']]);
        self::assertSame('nonprofit_dppo_sources_incomplete', $dppo()[0]);
        self::assertSame('nonprofit_dppo_sources_incomplete', $this->currentViewCode());
        self::assertContains('sources_incomplete', $check());
    }

    /**
     * Rok bez posouzení za stránkovaně posouzeným rokem: neúplné podklady se hlásí jako podklady k opravě, protože
     * potvrzení by s nimi neprošlo. S úplnými podklady DPPO i úspora žádají potvrzené posouzení.
     */
    public function testMissingAssessmentAfterPagedPeriodReportsIncompleteSourcesFirst(): void
    {
        $this->legalProfiles('narrow_vpp');
        $first = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->confirm(2025, 'narrow_vpp', [$this->costDecision($first, 40000)], 'paged-prior');
        $gather = fn (): string => $this->dppoFailure()[0];
        $check = $this->closingCodes(...);
        $cost = $this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        self::assertSame(['nonprofit_dppo_assessment_required', 'nonprofit_dppo_assessment_required'], [$gather(), $this->currentViewCode()]);
        self::assertSame(['assessment_missing'], $check());
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $cost]);
        self::assertSame(['nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_sources_incomplete'], [$gather(), $this->currentViewCode()]);
        self::assertSame(['sources_incomplete', 'assessment_missing'], $check());
    }

    /** Rok 2026 bez posouzení i bez předchozí stránkované historie: s neúplnými podklady rozhodují podklady i u úspory. */
    public function testMissingAssessmentReportsIncompleteSourcesFirst(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        self::assertSame(['nonprofit_dppo_assessment_required', 'nonprofit_dppo_assessment_required'], [$this->dppoFailure()[0], $this->currentViewCode()]);
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $cost]);
        self::assertSame(['nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_sources_incomplete'], [$this->dppoFailure()[0], $this->currentViewCode()]);
        self::assertNotSame(['assessment_missing'], $this->closingCodes());
    }

    /**
     * Původní posouzení roku 2026, před kterým se rok 2025 dodatečně posoudil stránkovaně: aktuální být nemůže. Rada
     * potvrdit znovu platí jen bez zjištění a v uzavřeném období říká, že je třeba ho nejdřív otevřít.
     */
    public function testLegacyRevisionBehindPagedPeriodIsStaleOrReportsSources(): void
    {
        $this->legalProfiles('narrow_vpp');
        $this->confirmLegacyEmpty();
        $first = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->confirm(2025, 'narrow_vpp', [$this->costDecision($first, 40000)], 'paged-prior-later');
        $cost = $this->lineOf($this->entryOf($this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        foreach (['closed', 'open'] as $status) {
            $this->setPeriodStatus($status);
            [$code, $message] = $this->dppoFailure();
            self::assertSame(['nonprofit_dppo_j6_receipt_invalid', 'nonprofit_dppo_j6_receipt_invalid'], [$code, $this->currentViewCode()]);
            self::assertStringContainsString('až po jeho otevření', $message);
            self::assertSame(['assessment_stale'], $this->closingCodes());
        }
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $cost]);
        foreach (['closed', 'open'] as $status) {
            $this->setPeriodStatus($status);
            self::assertSame(['nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_sources_incomplete'], [$this->dppoFailure()[0], $this->currentViewCode()]);
            self::assertSame(['sources_incomplete', 'assessment_stale'], $this->closingCodes());
        }
    }

    /** Původní posouzení a nově přibylý úplný řádek: zastaralo posouzení, podklady k opravě nejsou. */
    public function testNewCompleteLineMakesLegacyRevisionStale(): void
    {
        $this->legalProfiles('narrow_vpp');
        $this->confirmLegacyEmpty();
        $this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']]);
        self::assertSame(['nonprofit_dppo_j6_receipt_invalid', 'nonprofit_dppo_j6_receipt_invalid'], [$this->dppoFailure()[0], $this->currentViewCode()]);
        self::assertSame(['assessment_stale'], $this->closingCodes());
    }

    /**
     * Uzavřené období potvrzené podle pravidel bez fondu, která nejednoznačný zápis fondu neznají: jakmile posouzení
     * zastará, nové potvrzení by zápis zastavil, proto se hlásí podklady. Samotné přijetí na fond opravu nepotřebuje.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testClosedPeriodUnderEarlierRulesReportsAmbiguousFundEntryOnceStale(bool $paged): void
    {
        $this->legalProfiles('narrow_vpp');
        $first = $this->lineOf($this->entryOf($this->post('2026-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        if ($paged) $this->confirm(2026, 'narrow_vpp', [$this->costDecision($first, 40000)], 'base-paged', via: $this->rulesContainer(J6SourceRules::BASE));
        else $this->appendLegacyBaseRevision($this->container, $this->supplier, $this->periods[2026], $this->actor, $this->kind,
            fn (array $source): array => ['title' => 'cost', 'evidence' => self::EVIDENCE, 'legal_basis' => 'zdp_24_1',
                'deductible_cents' => $source['amount_cents']], 'base-legacy-' . $this->supplier);
        $this->post('2026-06-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']]);
        $this->receive('2026-07-01', '500.00');
        $this->setPeriodStatus('closed');
        self::assertSame('nonprofit_dppo_j6_receipt_invalid', $this->currentViewCode());
        self::assertSame(['assessment_stale'], $this->closingCodes());

        $this->setPeriodStatus('open');
        $this->post('2026-09-01', [['221', 'debit', '500.00'], ['931', 'debit', '200.00'], ['911', 'credit', '700.00']]);
        $this->setPeriodStatus('closed');
        self::assertSame(['nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_sources_incomplete'], [$this->dppoFailure()[0], $this->currentViewCode()]);
        self::assertSame(['sources_incomplete', 'assessment_stale'], $this->closingCodes());
    }

    /** Totéž u revize pod starší verzí metodiky: ta skončí dřív, než se pozná stránkovaná historie. */
    public function testLegacyRevisionOfOlderMethodologyBehindPagedPeriodIsStale(): void
    {
        $this->legalProfiles('narrow_vpp');
        $id = $this->confirmLegacyEmpty();
        $this->pdo->prepare("INSERT INTO nonprofit_tax_assessments
            (supplier_id,period_id,revision_no,previous_id,status,reason,ruleset,input_hash,request_hash,idempotency_key,snapshot_json,assessment_json,result_json,created_by)
            SELECT supplier_id,period_id,revision_no+1,id,status,reason,'cz-nonprofit-assessment-2024-2026-v1',input_hash,request_hash,'legacy-older',snapshot_json,assessment_json,result_json,created_by
            FROM nonprofit_tax_assessments WHERE supplier_id=? AND id=?")->execute([$this->supplier, $id]);
        $first = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->confirm(2025, 'narrow_vpp', [$this->costDecision($first, 40000)], 'paged-prior-older');
        self::assertSame(['nonprofit_dppo_j6_receipt_invalid', 'nonprofit_dppo_j6_receipt_invalid'], [$this->dppoFailure()[0], $this->currentViewCode()]);
        $this->post('2026-04-01', [['221', 'debit', '500.00'], ['931', 'debit', '200.00'], ['911', 'credit', '700.00']]);
        self::assertSame(['nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_sources_incomplete'], [$this->dppoFailure()[0], $this->currentViewCode()]);
    }

    /** Odvolané posouzení se chová jako chybějící: s neúplnými podklady mají přednost podklady. */
    public function testWithdrawnAssessmentReportsIncompleteSourcesFirst(): void
    {
        $this->legalProfiles('narrow_vpp');
        $id = $this->confirmLegacyEmpty();
        $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService::class)
            ->withdraw($this->supplier, $this->periods[2026], $id, 'Syntetické odvolání', 'legacy-withdraw', $this->actor);
        self::assertSame(['nonprofit_dppo_assessment_required', 'nonprofit_dppo_assessment_required'], [$this->dppoFailure()[0], $this->currentViewCode()]);
        self::assertSame(['assessment_withdrawn'], $this->closingCodes());
        $this->post('2026-04-01', [['221', 'debit', '500.00'], ['931', 'debit', '200.00'], ['911', 'credit', '700.00']]);
        self::assertSame(['nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_sources_incomplete'], [$this->dppoFailure()[0], $this->currentViewCode()]);
        self::assertContains('sources_incomplete', $this->closingCodes());
        self::assertContains('assessment_withdrawn', $this->closingCodes());
    }

    /** Zápis modulu fondů bez události čerpání: přehled uzávěrky nespadne, DPPO hlásí přesnou chybu zápisu. */
    public function testFundEntryWithoutCapitalEventDoesNotBreakClosingCheck(): void
    {
        $this->legalProfiles('narrow_vpp');
        $this->post('2026-05-01', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']], 'nonprofit_capital');
        $codes = $this->closingCodes();
        self::assertContains('fund_release_requires_paged', $codes);
        self::assertContains('assessment_missing', $codes);
        self::assertNotContains('sources_incomplete', $codes);
        self::assertSame('nonprofit_tax_account_changed', $this->dppoFailure()[0]);
    }

    /** Totéž u porušené vazby storna: dva zápisy na fond ukazují na stejné storno. */
    public function testAmbiguousReversalOfFundEntryDoesNotBreakClosingCheck(): void
    {
        $this->legalProfiles('narrow_vpp');
        $this->confirmLegacyEmpty();
        $first = $this->receive('2026-05-01', '100.00');
        $second = $this->receive('2026-05-02', '100.00');
        $reversal = $this->post('2026-05-03', [['911', 'debit', '100.00'], ['221', 'credit', '100.00']]);
        $this->reverse($first, $reversal);
        $this->reverse($second, $reversal);
        $codes = $this->closingCodes();
        self::assertContains('assessment_stale', $codes);
        self::assertNotContains('sources_incomplete', $codes);
        self::assertSame('nonprofit_tax_origin_ambiguous', $this->dppoFailure()[0]);
    }

    private function setPeriodStatus(string $status): void
    {
        $this->pdo->prepare('UPDATE accounting_periods SET status=? WHERE supplier_id=? AND id=?')->execute([$status, $this->supplier, $this->periods[2026]]);
    }

    /** Potvrdí původní cestou rok 2026 bez výnosů a nákladů. */
    private function confirmLegacyEmpty(): int
    {
        $service = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService::class);
        $snapshot = $service->read($this->supplier, $this->periods[2026])['snapshot'];
        self::assertSame([], $snapshot['findings']);
        return (int) $service->confirm($this->supplier, $this->periods[2026], ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'],
            'activities' => [], 'decisions' => [], 'funding' => []], $snapshot['input_hash'], 'Syntetické posouzení', 'legacy-empty', $this->actor)['id'];
    }

    /** @return array{0:string, 1:string} kód a hláška chyby výpočtu DPPO roku 2026; prázdné, když projde */
    private function dppoFailure(): array
    {
        try {
            $this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier, 2026, []);
        } catch (\MyInvoice\Service\Tax\Return\TaxReturnException | \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException $failure) {
            return [$failure->errorCode, $failure->getMessage()];
        }
        return ['', ''];
    }

    /** @return list<string> kódy zjištění kontroly uzávěrky roku 2026 */
    private function closingCodes(): array
    {
        return array_column($this->container->get(NonprofitTaxAssessmentGuard::class)
            ->closingCheck($this->supplier, $this->periods[2026], true)['findings'], 'code');
    }

    /** Kód chyby společné čtecí cesty DPPO a úspory k potvrzenému posouzení roku 2026; prázdný, když je aktuální. */
    private function currentViewCode(): string
    {
        try {
            $this->container->get(NonprofitDppoAssessmentSource::class)->currentView($this->supplier, $this->periods[2026]);
        } catch (\MyInvoice\Service\Tax\Return\TaxReturnException | \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException $failure) {
            return $failure->errorCode;
        }
        return '';
    }

    /**
     * Nezařazený náklad zaúčtovaný po potvrzení a stornovaný v témže období: podle platných pravidel zjištění nemá, revize
     * podle dřívějších pravidel ano. DPPO i uzávěrka proto žádají nové potvrzení, ne opravu členění.
     */
    public function testReversedEntryAfterLegacyRevisionAsksForNewConfirmation(): void
    {
        $this->legalProfiles('narrow_vpp');
        $this->post('2026-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']]);
        $this->appendLegacyBaseRevision($this->container, $this->supplier, $this->periods[2026], $this->actor, $this->kind,
            fn (array $source): array => ['title' => 'cost', 'evidence' => self::EVIDENCE, 'legal_basis' => 'zdp_24_1',
                'deductible_cents' => $source['amount_cents']], 'legacy-reversed-' . $this->supplier);
        $cost = $this->unclassifiedCost('2026-06-01', false);
        self::assertSame('nonprofit_dppo_sources_incomplete', $this->dppoFailure()[0], 'Nestornovaný náklad bez členění zůstává zjištěním.');
        self::assertContains('missing_activity', $this->closingCodes());
        self::assertContains('assessment_stale', $this->closingCodes());
        $this->reverse($cost, $this->unclassifiedCost('2026-06-15', true));
        $sources = $this->container->get(NonprofitTaxSourceRepository::class);
        self::assertSame([], $sources->snapshot($this->supplier, $this->periods[2026])['findings']);
        self::assertNotSame([], $sources->snapshot($this->supplier, $this->periods[2026], false, J6SourceRules::BASE)['findings']);
        // Stornovaný pár nezakryje jiný náklad bez členění; po jeho stornu zbývá zase jen nové potvrzení.
        $other = $this->unclassifiedCost('2026-07-01', false);
        self::assertSame('nonprofit_dppo_sources_incomplete', $this->dppoFailure()[0]);
        self::assertContains('missing_activity', $this->closingCodes());
        self::assertContains('assessment_stale', $this->closingCodes());
        $this->reverse($other, $this->unclassifiedCost('2026-07-15', true));
        foreach (['open', 'closed'] as $status) {
            $this->setPeriodStatus($status);
            self::assertSame('nonprofit_dppo_assessment_required', $this->dppoFailure()[0], $status);
            self::assertSame(['assessment_stale'], $this->closingCodes(), $status);
        }
    }

    /** Totéž u stránkované revize podle předchozí verze pravidel; nové potvrzení kontrolu uzávěrky splní. */
    public function testReversedEntryAfterPagedRevisionAsksForNewConfirmation(): void
    {
        $this->legalProfiles('narrow_vpp');
        $first = $this->lineOf($this->entryOf($this->post('2026-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->confirm(2026, 'narrow_vpp', [$this->costDecision($first, 40000)], 'earlier', via: $this->rulesContainer(J6SourceRules::CANCELLED_ALLOCATIONS));
        self::assertSame([], $this->closingCodes());
        $cost = $this->unclassifiedCost('2026-06-01', false);
        self::assertSame(['sources_incomplete', 'assessment_stale'], $this->closingCodes());
        self::assertSame('nonprofit_dppo_sources_incomplete', $this->dppoFailure()[0], 'Nestornovaný náklad bez členění zůstává zjištěním.');
        $this->reverse($cost, $this->unclassifiedCost('2026-06-15', true));
        self::assertSame([], $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFindingService::class)
            ->summary($this->supplier, $this->periods[2026])['groups'], 'Zjištění podkladů stornovaný zápis neukáže.');
        // Stornovaný pár nezakryje jiný náklad bez členění; po jeho stornu zbývá zase jen nové potvrzení.
        $other = $this->unclassifiedCost('2026-07-01', false);
        self::assertSame('nonprofit_dppo_sources_incomplete', $this->dppoFailure()[0]);
        self::assertSame(['sources_incomplete', 'assessment_stale'], $this->closingCodes());
        $this->reverse($other, $this->unclassifiedCost('2026-07-15', true));
        foreach (['closed', 'open'] as $status) {
            $this->setPeriodStatus($status);
            self::assertSame(['assessment_stale'], $this->closingCodes(), $status);
            self::assertSame('nonprofit_dppo_j6_receipt_invalid', $this->dppoFailure()[0], $status);
        }
        $this->confirm(2026, 'narrow_vpp', [$this->costDecision($first, 40000)], 'renewed');
        self::assertSame([], $this->closingCodes());
        self::assertSame('', $this->currentViewCode(), 'Nové potvrzení DPPO převezme.');
    }

    /**
     * Stornovaný pár s řádkem fondu: neutrální není, nejednoznačný zápis ale po stornu zjištění nemá. DPPO a uzávěrka
     * proto po stornu žádají nové potvrzení. Nezařazený náklad v zápisu s fondem v podkladech zůstává i po stornu,
     * Zjištění podkladů ho ukáže a obě kontroly žádají opravu, dokud členění nedostane zápis i protizápis.
     */
    public function testReversedFundEntryAfterLegacyRevisionFollowsCurrentFindings(): void
    {
        $this->legalProfiles('narrow_vpp');
        $receipt = $this->receive('2026-01-15', '1000.00');
        $this->post('2026-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']]);
        $this->appendLegacyBaseRevision($this->container, $this->supplier, $this->periods[2026], $this->actor, $this->kind,
            fn (array $source): array => ['title' => 'cost', 'evidence' => self::EVIDENCE, 'legal_basis' => 'zdp_24_1',
                'deductible_cents' => $source['amount_cents']], 'legacy-reversed-fund-' . $this->supplier);
        // Řádky fondu, které původní cesta neumí (`fund_*_requires_paged`), uzávěrka vypisuje vždy; k opravě nejsou.
        $state = fn (): array => [$this->dppoFailure()[0], array_values(array_filter($this->closingCodes(),
            static fn (string $code): bool => !str_starts_with($code, 'fund_')))];
        $groups = fn (): array => array_values(array_unique(array_column($this->container
            ->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFindingService::class)
            ->summary($this->supplier, $this->periods[2026])['groups'], 'account_code')));

        $credit = $this->post('2026-04-01', [['221', 'debit', '500.00'], ['931', 'debit', '200.00'], ['911', 'credit', '700.00']]);
        self::assertSame(['911'], $groups());
        self::assertSame(['nonprofit_dppo_sources_incomplete', ['sources_incomplete', 'assessment_stale']], $state());
        $this->reverse($credit, $this->post('2026-04-02', [['221', 'credit', '500.00'], ['931', 'credit', '200.00'], ['911', 'debit', '700.00']]));
        self::assertSame([], $groups());
        self::assertSame(['nonprofit_dppo_assessment_required', ['assessment_stale']], $state());

        $lines = $costs = [];
        foreach ([['2026-08-01', 'debit', 'credit'], ['2026-08-02', 'credit', 'debit']] as [$date, $debit, $other]) {
            $line = $this->post($date, [['911', $debit, '300.00'], ['648', $other, '300.00'], ['518', $debit, '300.00'], ['221', $other, '300.00']]);
            $cost = $this->lineOf($this->entryOf($line), '518');
            $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $cost]);
            $lines[] = $line;
            $costs[$this->entryOf($line)] = $cost;
        }
        $this->reverse($lines[0], $lines[1]);
        self::assertSame(['518'], $groups(), 'Pár s řádkem fondu není neutrální, náklad bez členění zůstává k opravě.');
        self::assertSame('nonprofit_dppo_sources_incomplete', $state()[0]);
        self::assertContains('sources_incomplete', $state()[1]);

        // Doplnění členění v deníku na zápisu i protizápisu zjištění odstraní a posouzení jde potvrdit: hláška radí krok, který projde.
        $this->pdo->prepare('UPDATE supplier SET dimensions_enabled=1 WHERE id=?')->execute([$this->supplier]);
        foreach ($costs as $entry => $cost) {
            self::assertSame(1, $this->container->get(\MyInvoice\Service\Accounting\Dimension\DimensionService::class)
                ->saveEntryLines($this->supplier, $entry, [$cost => $this->dimensions]));
        }
        self::assertSame([], $groups());
        self::assertSame(['nonprofit_dppo_assessment_required', ['assessment_stale']], $state());
        $decisions = array_map(fn (array $row): array => match (true) {
            $row['kind'] === 'receipt' => $this->receiptDecision((int) $row['line_id'], false),
            $row['kind'] === 'expense' => $this->costDecision((int) $row['line_id'], $row['amount_cents']),
            default => $this->releaseDecision((int) $row['line_id'], $receipt, false),
        }, $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2026], null, 500)->rows);
        $this->confirm(2026, 'narrow_vpp', $decisions, 'renewed-fund');
        self::assertSame([], $state()[1]);
        self::assertSame('', $this->currentViewCode());
    }

    /** Seznam zjištění po jednom řádku a souhrn vidí totéž, i když mezi zápisem a jeho stornem leží jiná zjištění. */
    public function testSourceFindingLinesSkipReversedEntryAcrossPages(): void
    {
        $cost = $this->unclassifiedCost('2026-02-01', false);
        $control = $this->unclassifiedCost('2026-02-10', false);
        $fund = $this->post('2026-02-12', [['221', 'debit', '500.00'], ['931', 'debit', '200.00'], ['911', 'credit', '700.00']]);
        $mirror = $this->unclassifiedCost('2026-02-15', true);
        $service = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFindingService::class);
        $read = function (int $limit) use ($service): array {
            [$seen, $after] = [[], null];
            do {
                $page = $service->lines($this->supplier, $this->periods[2026], null, null, $after, $limit);
                array_push($seen, ...array_column($page['rows'], 'line_id'));
                $after = $page['next_cursor'] === null ? null
                    : new \MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotCursor($page['next_cursor']['entry_date'], $page['next_cursor']['entry_id'], $page['next_cursor']['line_id']);
            } while ($after !== null && count($seen) < 20);
            return $seen;
        };
        self::assertSame([$cost, $control, $fund, $mirror], array_values(array_unique($read(1))), 'Bez vazby storna jsou to dva samostatné řádky.');
        $this->reverse($cost, $mirror);
        self::assertSame([$control, $fund], array_values(array_unique($read(1))));
        self::assertSame($read(500), $read(1));
        $groups = $service->summary($this->supplier, $this->periods[2026])['groups'];
        self::assertSame(['518', '911'], array_values(array_unique(array_column($groups, 'account_code'))));
        self::assertSame([1], array_values(array_unique(array_column($groups, 'line_count'))));
    }

    /** Náklad bez členění, nebo jeho zrcadlové storno; vrací řádek účtu 518. */
    private function unclassifiedCost(string $date, bool $mirror): int
    {
        [$debit, $credit] = $mirror ? ['credit', 'debit'] : ['debit', 'credit'];
        $line = $this->lineOf($this->entryOf($this->post($date, [['518', $debit, '800.00'], ['221', $credit, '800.00']])), '518');
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $line]);
        return $line;
    }

    /** Storno smíšeného úbytku fondu v dalším roce nemá zjištění v žádném z obou období. */
    public function testReversalOfMixedFundDecreaseInNextYearHasNoFinding(): void
    {
        $debit = $this->fundLineOf($this->entryOf($this->post('2025-08-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00'], ['518', 'debit', '300.00'], ['221', 'credit', '300.00']])), 'debit');
        $codes = fn (int $year): array => array_column($this->container->get(NonprofitTaxSnapshotBatchReader::class)
            ->page($this->supplier, $this->periods[$year], null, 500)->findings, 'code');
        self::assertContains('fund_entry_ambiguous', $codes(2025));
        $this->reverse($debit, $this->post('2026-01-15', [['911', 'credit', '300.00'], ['648', 'debit', '300.00'], ['518', 'credit', '300.00'], ['221', 'debit', '300.00']]));
        self::assertNotContains('fund_entry_ambiguous', $codes(2025));
        self::assertNotContains('fund_entry_ambiguous', $codes(2026));
    }

    /** Bez potvrzeného posouzení DPPO netvrdí, že posouzení období nezná řádky fondu. */
    public function testDppoWithFundLinesAndNoAssessmentAsksForAssessment(): void
    {
        $this->legalProfiles('narrow_vpp');
        $this->receive('2025-03-01', '500.00');
        $expected = \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAssessmentSource::assessmentRequired();
        try {
            $this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier, 2025, []);
            self::fail('DPPO bez posouzení nejde sestavit.');
        } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $failure) {
            self::assertSame([$expected->errorCode, $expected->getMessage()], [$failure->errorCode, $failure->getMessage()]);
        }
        // Podklady k opravě mají přednost před fondem: bez ní by posouzení nešlo potvrdit.
        $cost = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '80.00'], ['221', 'credit', '80.00']])), '518');
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $cost]);
        try {
            $this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier, 2025, []);
            self::fail('DPPO s neúplnými podklady nejde sestavit.');
        } catch (\MyInvoice\Service\Tax\Return\TaxReturnException $failure) {
            self::assertSame('nonprofit_dppo_sources_incomplete', $failure->errorCode);
        }
    }

    /** N4: § 25 odst. 1 písm. i) platí i pro dar mimo předmět daně (roční test činnosti v roce přijetí). */
    public function testCapitalReleaseOfOutOfScopeGiftRestrictsFundedCost(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        $spent = $this->lineOf($this->entryOf($this->post('2025-04-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $this->confirm(2025, 'narrow_vpp', [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->nonbusinessCost($spent, 80000)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 30000);
        $outside = $this->releaseDecision($release, $receipt, false);
        $outside['payload']['facts']['receipt']['regime'] = 'out_of_scope';
        $rows = $this->rows($this->confirm(2026, 'non_vpp', [$this->costDecision($cost, 80000), $outside]));
        self::assertSame('out_of_scope', $rows['line:' . $release]['classification']['regime']);
        self::assertSame([50000, 30000], [$rows['line:' . $cost]['deductible_cents'], $rows['line:' . $cost]['fund_exempt_cents'] ?? null],
            'Náklad hrazený z daru mimo předmět daně je v rozsahu čerpání nedaňový.');
    }

    /**
     * Čerpání modulu fondů 600 v ročním testu a dotace na tentýž náklad 1 000. Čerpání nakonec vyjde zdanitelné a náklad nekrátí, součet se ale ověřuje
     * před testem: dotace 400 projde, o haléř víc ne. Takový náklad by byl zaplacený z víc než 100 % a potvrzení ho odmítá i s částí, kterou mez připouští.
     */
    public function testGrantBesideCapitalReleaseInTestFillsAtMostTheRestOfTheCost(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $decision = $this->receiptDecision($receipt, false, true);
        unset($decision['payload']['facts']['income_treatment'], $decision['payload']['facts']['income_attribution_evidence']);
        $this->confirm(2025, 'broad_vpp', [$decision]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '1000.00', 60000);
        $tested = $this->releaseDecision($release, $receipt, false, ['income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => self::EVIDENCE]);
        $tested['payload']['facts']['asset_purpose'] = true;
        $confirm = $this->grantBeside(2026, $cost, [$tested]);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $confirm(100000, 40001, null), NonprofitTaxAssessmentException::MSG_OVERLAP_COST);
        $this->expectFailure('nonprofit_funding_cost_overcovered', fn () => $confirm(50000, 40001, 30000));
        $rows = $this->rows($confirm(100000, 40000, null));
        self::assertSame(['subject', 60000], [$rows['line:' . $release]['classification']['regime'], $rows['line:' . $cost]['deductible_cents']]);
        // Zdanitelné čerpání náklad nekrátí: dotace může celá připadnout na neuznatelnou polovinu nákladu.
        $rows = $this->rows($confirm(50000, 40000, 0));
        self::assertSame(['subject', 50000], [$rows['line:' . $release]['classification']['regime'], $rows['line:' . $cost]['deductible_cents']]);
    }

    /** Osvobozené čerpání 600 a dotace 400 zaplatily celý náklad 1 000: žádná část uznatelné poloviny nezůstane. Dřív prošla dotace s částí 0 a uznatelných zbylo 400. */
    public function testGrantBesideExemptCapitalReleaseLeavesNoPaidPartDeductible(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '1000.00', 60000);
        $confirm = $this->grantBeside(2026, $cost, [$this->releaseDecision($release, $receipt, true)]);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $confirm(50000, 40000, 0), NonprofitTaxAssessmentException::MSG_OVERLAP_SHORT);
        $draft = $this->container->get(J6AssessmentDraftQueryService::class)->current($this->supplier, $this->periods[2026], $this->actor);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class)
            ->prepare($this->contextOf($draft, 2026)), NonprofitTaxAssessmentException::MSG_OVERLAP_SHORT);
        $rows = $this->rows($confirm(50000, 40000, 40000));
        self::assertSame(['exempt', 0], [$rows['line:' . $release]['classification']['regime'], $rows['line:' . $cost]['deductible_cents']]);
    }

    /** Totéž, když čerpání modulu fondů přebírá výsledek ročního testu od přijetí daru v témže roce. */
    public function testGrantBesideCapitalReleaseWithReceiptInTestFillsAtMostTheRestOfTheCost(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2025-04-01', '800.00', 20000);
        $confirm = $this->grantBeside(2025, $cost, [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->releaseDecision($release, $receipt, false)]);
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $confirm(80000, 60001, null), NonprofitTaxAssessmentException::MSG_OVERLAP_COST);
        $rows = $this->rows($confirm(80000, 60000, null));
        self::assertSame(['subject', 20000], [$rows['line:' . $release]['classification']['regime'], $rows['line:' . $cost]['deductible_cents']]);
    }

    /** Čerpání modulu fondů přebírá výsledek testu od přijetí daru v témže roce a činnost je ztrátová: čerpání 200 i dotace 600 náklad 800 zaplatily a nic z něj uznatelné nezůstane. */
    public function testGrantBesideCapitalReleaseWithReceiptOutOfScopeLeavesNoPaidPartDeductible(): void
    {
        $receipt = $this->post('2025-03-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00', true]]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2025-04-01', '800.00', 20000);
        $loss = $this->lineOf($this->entryOf($this->post('2025-05-01', [['518', 'debit', '9000.00'], ['221', 'credit', '9000.00']])), '518');
        $confirm = $this->grantBeside(2025, $cost, [$this->receiptDecision($receipt, false, false, 'nonbusiness_activity'), $this->releaseDecision($release, $receipt, false), $this->nonbusinessCost($loss, 900000)]);
        try {
            $confirm(40000, 60000, 39999);
            self::fail('Zaplacený haléř nesmí zůstat uznatelný.');
        } catch (NonprofitTaxAssessmentException $error) {
            self::assertSame(['overlap_sum_cents' => 39999, 'overlap_min_cents' => 40000, 'overlap_capital_cents' => 20000], $error->context, $error->getMessage());
        }
        self::assertSame('out_of_scope', $this->rows($confirm(40000, 60000, 40000))['line:' . $release]['classification']['regime']);
    }

    /**
     * Na náklad 1 000 čerpá osvobozený dar 600, dar z ročního testu 100, který vyjde zdanitelný, a dotace. Přesně na 100 % dolní mez platí. Nad 100 % by
     * odporovala horní, proto se vynechá: část 300 projde náhledem a potvrzení ji odmítne, protože čerpání převyšuje náklad.
     * Potvrzení starou cestou čerpání modulu fondů nezná a takové období odmítne celé.
     */
    public function testOverpaidCostWithTaxedCapitalReleaseIsRefusedByCoverageAtConfirmation(): void
    {
        $gift = fn (string $amount): int => $this->post('2025-03-01', [['221', 'debit', $amount], ['911', 'credit', $amount, true]]);
        [$exempt, $tested] = [$gift('1000.00'), $gift('500.00')];
        [$cost, $first] = $this->releaseThroughCapital($exempt, '2025-06-01', '1000.00', 60000);
        [, $second] = $this->releaseThroughCapital($tested, '2025-06-01', '', 10000, costLine: $cost);
        $confirm = $this->grantBeside(2025, $cost, [$this->receiptDecision($exempt, true), $this->receiptDecision($tested, false, false, 'nonbusiness_activity'),
            $this->releaseDecision($first, $exempt, true), $this->releaseDecision($second, $tested, false)], $decisions, $grant);
        $legacy = function (int $amount, int $part) use (&$decisions, &$grant, $cost): mixed {
            $service = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService::class);
            return $service->confirm($this->supplier, $this->periods[2025], ['profile' => ['kind' => 'narrow_vpp', 'evidence' => self::EVIDENCE],
                'activities' => [$this->kind => ['evidence' => self::EVIDENCE]], 'decisions' => array_column([...$decisions, $this->nonbusinessCost($cost, 50000)], 'payload', 'source_id'),
                'funding' => [['source_id' => 'line:' . $grant, 'cost_id' => 'line:' . $cost, 'amount_cents' => $amount, 'deductible_funded_cents' => $part, 'evidence' => self::EVIDENCE]]],
                $service->read($this->supplier, $this->periods[2025])['snapshot']['input_hash'], self::EVIDENCE, 'legacy-' . $amount . '-' . $part, $this->actor);
        };
        $preview = function (): mixed {
            $draft = $this->container->get(J6AssessmentDraftQueryService::class)->current($this->supplier, $this->periods[2025], $this->actor);
            return $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class)->prepare($this->contextOf($draft, 2025));
        };
        $incomplete = 'nonprofit_tax_facts_incomplete';
        $this->expectFailure($incomplete, fn () => $confirm(50000, 30000, 29999), NonprofitTaxAssessmentException::MSG_OVERLAP_SHORT, ['overlap_min_cents' => 30000]);
        $this->expectFailure($incomplete, $preview, NonprofitTaxAssessmentException::MSG_OVERLAP_SHORT);
        $this->expectFailure($incomplete, fn () => $confirm(50000, 40000, 40000), NonprofitTaxAssessmentException::MSG_OVERLAP_COST);
        foreach ([[40000, 30000], [30001, 29999]] as [$amount, $part]) {
            $this->expectFailure('nonprofit_funding_cost_overcovered', fn () => $confirm(50000, $amount, $part));
            self::assertNotEmpty($preview()->summary, 'Náhled vyjde, čerpání nad náklad odmítne až potvrzení.');
            $this->expectFailure('nonprofit_tax_sources_incomplete', fn () => $legacy($amount, $part), NonprofitTaxAssessmentException::MSG_FUND_REQUIRES_PAGED);
        }
        $rows = $this->rows($confirm(50000, 30000, 30000));
        self::assertSame(['subject', 10000], [$rows['line:' . $second]['classification']['regime'], $rows['line:' . $cost]['deductible_cents']]);
    }

    /** Osvobozené čerpání modulu fondů zaplatilo celý náklad 1 000, uznatelná část je nulová a mez nemá co měřit. Dotaci 500 navíc odmítne krytí nákladu při potvrzení. */
    public function testGrantOnCostFullyPaidFromCapitalReleaseIsRefusedAtConfirmation(): void
    {
        $receipt = $this->receive('2025-03-01', '50000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '1000.00', 100000);
        $confirm = $this->grantBeside(2026, $cost, [$this->releaseDecision($release, $receipt, true)]);
        $this->expectFailure('nonprofit_funding_cost_overcovered', fn () => $confirm(100000, 50000, null));
    }

    /**
     * Potvrzení s dotací na náklad, na který čerpá i modul fondů; činnost má další výnos 5 000, vyjde tedy zdaněná.
     *
     * @return \Closure(int,int,?int):array<string,mixed> uznatelná část nákladu, čerpáno z dotace, z toho uznatelná část
     */
    private function grantBeside(int $year, int $cost, array $decisions, ?array &$all = null, ?int &$grant = null): \Closure
    {
        $income = fn (string $amount): int => $this->lineOf($this->entryOf($this->post($year . '-07-01', [['221', 'debit', $amount], ['602', 'credit', $amount]])), '602');
        $grant = $income('800.00');
        $decisions[] = ['source_id' => 'line:' . $income('5000.00'), 'payload' => ['title' => 'nonbusiness', 'evidence' => self::EVIDENCE]];
        $decisions[] = ['source_id' => 'line:' . $grant, 'payload' => ['title' => 'public_operating_grant', 'evidence' => self::EVIDENCE, 'facts' => ['public_budget' => true]]];
        $all = $decisions;
        $attempt = 0;

        return function (int $deductible, int $amount, ?int $part) use ($year, $cost, $decisions, $grant, &$attempt): array {
            return $this->confirm($year, 'narrow_vpp', [...$decisions, $this->nonbusinessCost($cost, $deductible)], 'vedle-modulu-' . ++$attempt, links: [['source_id' => 'line:' . $grant,
                'cost_id' => 'line:' . $cost, 'payload' => ['amount_cents' => $amount, 'evidence' => self::EVIDENCE] + ($part === null ? [] : ['deductible_funded_cents' => $part])]]);
        };
    }

    /**
     * Krácení nákladu podle čerpání, jehož režim určil až roční test činnosti, se sčítá s překryvem financování
     * nákladu (dotace): uznatelná část = náklad − čerpání − financování, ne jen náklad − čerpání.
     */
    public function testLateCapitalReleaseReductionAddsToFundingOverlap(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $decision = $this->receiptDecision($receipt, false, true);
        unset($decision['payload']['facts']['income_treatment'], $decision['payload']['facts']['income_attribution_evidence']);
        $this->confirm(2025, 'broad_vpp', [$decision]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '1000.00', 60000);
        $nonbusiness = $this->releaseDecision($release, $receipt, false, ['income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => self::EVIDENCE]);
        $nonbusiness['payload']['facts']['asset_purpose'] = true;
        $other = $this->lineOf($this->entryOf($this->post('2026-02-01', [['518', 'debit', '2000.00'], ['221', 'credit', '2000.00']])), '518');
        $grant = $this->lineOf($this->entryOf($this->post('2026-03-01', [['221', 'debit', '300.00'], ['602', 'credit', '300.00']])), '602');
        $decisions = [$nonbusiness, $this->costDecision($cost, 100000), $this->nonbusinessCost($other, 200000),
            ['source_id' => 'line:' . $grant, 'payload' => ['title' => 'public_operating_grant', 'evidence' => self::EVIDENCE, 'facts' => ['public_budget' => true]]]];
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $header = ['kind' => 'narrow_vpp', 'evidence' => self::EVIDENCE];
        $draft = $drafts->openCurrent($this->supplier, $this->periods[2026], $header, null, $this->actor);
        $draft = $drafts->patchDecisions($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $decisions, [], $this->actor);
        $draft = $drafts->patchActivities($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'],
            [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
        $draft = $drafts->patchFundingLinks($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], [[
            'source_id' => 'line:' . $grant, 'cost_id' => 'line:' . $cost, 'payload' => ['amount_cents' => 30000, 'evidence' => self::EVIDENCE]]], [], $this->actor);
        $completion = $this->container->get(J6AssessmentConfirmationService::class)->confirm(
            new J6DraftContext($this->supplier, $this->periods[2026], $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']),
            'late-funded-' . $this->supplier, self::EVIDENCE, null);
        $rows = $this->rows(['supplier_id' => $this->supplier, 'id' => $completion->assessmentId, 'period_id' => $this->periods[2026]]);
        self::assertSame('out_of_scope', $rows['line:' . $release]['classification']['regime']);
        self::assertSame([10000, 60000, 30000], [$rows['line:' . $cost]['deductible_cents'], $rows['line:' . $cost]['fund_exempt_cents'] ?? null,
            $rows['line:' . $cost]['funded_excluded_cents'] ?? null], 'Náklad 1000 − čerpání 600 − dotace 300.');
    }

    /**
     * Q3: § 25 odst. 1 písm. i) krátí náklad podle čerpaného zdroje. Fond ze zisku (zisk po zdanění) v nepodnikatelské
     * činnosti úzkého VPP mimo předmět daně náklad nekrátí: vylučuje ho už první část písm. i), krácení čerpáním by
     * ho vyloučilo podruhé. Platí v obou cestách výpočtu.
     */
    public function testProfitFundReleaseOutOfScopeDoesNotRestrictCostTwice(): void
    {
        $allocation = $this->post('2025-02-01', [['931', 'debit', '1000.00'], ['911', 'credit', '1000.00']], 'profit_distribution');
        [$cost, $release] = $this->releaseThroughCapital($allocation, '2026-06-01', '800.00', 60000);
        $decision = ['source_id' => 'line:' . $release, 'payload' => ['title' => 'nonbusiness', 'evidence' => self::EVIDENCE]];
        $paths = ['memory' => [], 'funding' => [['pool_kind' => 'expense', 'anchor' => 'line:' . $cost, 'payload' => ['evidence' => self::EVIDENCE]]]];
        foreach ($paths as $key => $pools) {
            $rows = $this->rows($this->confirm(2026, 'narrow_vpp', [$decision, $this->nonbusinessCost($cost, 80000)], 'profit-' . $key, null, $pools));
            self::assertSame('out_of_scope', $rows['line:' . $release]['classification']['regime'], $key);
            self::assertSame('out_of_scope', $rows['line:' . $cost]['classification']['regime'], $key);
            self::assertSame(0, $rows['line:' . $cost]['fund_exempt_cents'] ?? 0, $key . ': čerpání fondu ze zisku náklad nekrátí.');
        }
        // Výnos z fondu ze zisku osvobozený jiným titulem (zde členský příspěvek) není darem ani dotací: náklad nekrátí.
        $exempt = ['source_id' => 'line:' . $release, 'payload' => ['title' => 'membership', 'evidence' => self::EVIDENCE,
            'facts' => ['qualifying_membership' => true]]];
        $rows = $this->rows($this->confirm(2026, 'broad_vpp', [$exempt, $this->costDecision($cost, 80000)], 'profit-exempt'));
        self::assertSame('exempt', $rows['line:' . $release]['classification']['regime']);
        self::assertSame([80000, 0], [$rows['line:' . $cost]['deductible_cents'], $rows['line:' . $cost]['fund_exempt_cents'] ?? 0]);
    }

    /**
     * N4: čerpání daru na majetek v ročním testu činnosti krátí náklad téže činnosti v testu (§ 18a odst. 1 písm. a)
     * a odst. 3 ZDP: výdaje „podle tohoto zákona“), podmíněným řešením kruhové závislosti jako přímý dar, v obou cestách
     * výpočtu. Čerpání 600, náklad 800, bez dalšího výnosu: mimo předmět daně 600 > 800 − 600 (spor), předmět daně
     * 600 < 800 (spor) → bez jediného řešení samostatné posouzení (dřív test bez krácení 600 < 800 vyšel mimo předmět
     * daně a náklad se krátil až po něm). Náklad 1 600: mimo předmět daně 600 < 1 000 (potvrdí se), předmět daně
     * 600 < 1 600 (spor) → mimo předmět daně a krácení o 600. S výnosem 1 000: předmět daně 1 600 = 1 600, náklad nekrácen.
     */
    public function testPendingCapitalReleaseRestrictsFundedCostOnlyWhenActivityIsOutOfScope(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $decision = $this->receiptDecision($receipt, false, true);
        unset($decision['payload']['facts']['income_treatment'], $decision['payload']['facts']['income_attribution_evidence']);
        $this->confirm(2025, 'broad_vpp', [$decision]);
        [$cost, $release] = $this->releaseThroughCapital($receipt, '2026-06-01', '800.00', 60000);
        $nonbusiness = $this->releaseDecision($release, $receipt, false, ['income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => self::EVIDENCE]);
        $nonbusiness['payload']['facts']['asset_purpose'] = true;
        $paths = ['memory' => [], 'funding' => [['pool_kind' => 'expense', 'anchor' => 'line:' . $cost, 'payload' => ['evidence' => self::EVIDENCE]]]];
        foreach ($paths as $key => $pools) {
            $this->expectFailure('nonprofit_tax_review_required', fn () => $this->confirm(2026, 'narrow_vpp',
                [$nonbusiness, $this->nonbusinessCost($cost, 80000)], 'cycle-' . $key, null, $pools), 'Kruhová závislost');
        }
        $more = $this->lineOf($this->entryOf($this->post('2026-06-02', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        foreach ($paths as $key => $pools) {
            $rows = $this->rows($this->confirm(2026, 'narrow_vpp', [$nonbusiness, $this->nonbusinessCost($cost, 80000), $this->nonbusinessCost($more, 80000)],
                'out-' . $key, null, $pools));
            self::assertSame('out_of_scope', $rows['line:' . $release]['classification']['regime'], $key);
            self::assertSame(60000, $rows['line:' . $cost]['fund_exempt_cents'] ?? null, $key . ': čerpání mimo předmět daně krátí náklad.');
        }
        $revenue = $this->lineOf($this->entryOf($this->post('2026-03-01', [['221', 'debit', '1000.00'], ['602', 'credit', '1000.00']])), '602');
        $income = ['source_id' => 'line:' . $revenue, 'payload' => ['title' => 'nonbusiness', 'evidence' => self::EVIDENCE]];
        foreach ($paths as $key => $pools) {
            $rows = $this->rows($this->confirm(2026, 'narrow_vpp', [$nonbusiness, $this->nonbusinessCost($cost, 80000), $this->nonbusinessCost($more, 80000), $income],
                'subject-' . $key, null, $pools));
            self::assertSame('subject', $rows['line:' . $release]['classification']['regime'], $key);
            self::assertSame([80000, 0], [$rows['line:' . $cost]['deductible_cents'], $rows['line:' . $cost]['fund_exempt_cents'] ?? 0],
                $key . ': zdaněné čerpání náklad nekrátí.');
        }
    }

    /**
     * N5 + E3: počáteční stav fondu, kterému předchází pohyb téhož účtu, jen převádí zůstatek. Odkaz na něj by
     * dovolil čerpat tytéž peníze dvakrát a zakryl původ (zde příděl ze zisku, z něhož dar čerpat nelze).
     */
    public function testLaterOpeningOfFundOnlyCarriesBalanceAndCannotBeReferenced(): void
    {
        $allocation = $this->post('2025-02-01', [['931', 'debit', '500.00'], ['911', 'credit', '500.00']], 'profit_distribution');
        $opening = $this->post('2026-01-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00']], 'opening');
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [$this->releaseDecision($release, $opening, true, [], 'Syntetický dar osvobozený v roce přijetí')], 'carried'));
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [$this->releaseDecision($release, $allocation, true, [], 'Syntetický dar osvobozený v roce přijetí')], 'allocation'));
        $other = ['source_id' => 'line:' . $release, 'payload' => ['title' => 'other_taxable', 'evidence' => self::EVIDENCE,
            'facts' => ['receipt' => ['line_id' => $allocation]]]];
        self::assertNotSame(0, $this->confirm(2026, 'non_vpp', [$other], 'profit')['id'], 'Čerpání fondu ze zisku odkazuje na příděl.');
    }

    /**
     * Q4: ruční zápis k prvnímu dni období s pohybem na 961 bez tříd 5 a 6 je otevřením (převod zůstatků): kredit fondu
     * v něm není přijetím ani nejednoznačným složeným zápisem (obě čtečky). Týž zápis jindy než k prvnímu dni nebo
     * s výnosem otevřením není. Řádek takového otevření, kterému předchází pohyb téhož účtu, převádí zůstatek (`carried`).
     */
    public function testManualOpeningWithOpeningBalanceAccountIsATransfer(): void
    {
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
            ->execute([$this->supplier, '961', 'Syntetický počáteční účet rozvažný', 'equity']);
        $gift = $this->receive('2025-03-01', '500.00');
        $opening = $this->post('2026-01-01', [['961', 'debit', '500.00'], ['911', 'credit', '500.00'], ['221', 'debit', '500.00'], ['961', 'credit', '500.00']]);
        $late = $this->post('2026-01-02', [['961', 'debit', '70.00'], ['911', 'credit', '70.00'], ['221', 'debit', '70.00'], ['961', 'credit', '70.00']]);
        $withRevenue = $this->post('2026-01-01', [['961', 'debit', '30.00'], ['911', 'credit', '30.00'], ['221', 'debit', '30.00'], ['602', 'credit', '30.00']]);
        $page = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2026], null, 500);
        $fund = array_values(array_filter($page->findings, static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_')));
        self::assertSame([['line_id' => $withRevenue, 'code' => 'fund_entry_ambiguous'], ['line_id' => $late, 'code' => 'fund_entry_ambiguous']],
            $fund, 'Otevření k prvnímu dni bez tříd 5 a 6 zjištěním není, ostatní zápisy ano.');
        self::assertArrayNotHasKey('line:' . $opening, array_column($page->rows, null, 'id'), 'Otevření není přijetím na fond.');
        $legacy = array_column(array_filter($this->container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->periods[2026])['findings'],
            static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_')), 'line_id');
        self::assertNotContains($opening, $legacy, 'Legacy cesta bere otevření s 961 stejně.');
        self::assertContains($late, $legacy);
        self::assertSame([$opening => true], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening, $gift, $late]),
            'Ruční otevření s 961 převádí zůstatek přijatého daru.');
    }

    /**
     * B1/B5/B6: ruční otevření s 961 převádí zůstatek; čerpání odkazující na něj strážce odmítne (odkázat na původní
     * přijetí), modul fondů na něm zdroj nezaregistruje. Otevření se třídou 5 převodem není. Stornované přijetí
     * předchozím pohybem není, otevření po něm zůstatek nepřevádí.
     */
    public function testManualOpeningIsCarriedOnlyAfterValidPriorMovement(): void
    {
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
            ->execute([$this->supplier, '961', 'Syntetický počáteční účet rozvažný', 'equity']);
        $gift = $this->receive('2025-03-01', '500.00');
        $opening = $this->post('2026-01-01', [['961', 'debit', '500.00'], ['911', 'credit', '500.00'], ['221', 'debit', '500.00'], ['961', 'credit', '500.00']]);
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        try {
            $capital->previewSource($this->supplier, ['kind' => 'fund', 'source_line_id' => $opening, 'asset_id' => null, 'provider_id' => null,
                'revenue_tax_regime_id' => $this->axes['tax_regime']['values']['subject'], 'title' => 'Syntetický dar',
                'purpose' => 'Syntetický účel', 'evidence' => self::EVIDENCE, 'decision_authority' => 'Syntetický orgán',
                'valid_from' => '2025-01-01', 'valid_to' => '2030-12-31', 'activity_kind_ids' => [$this->kind], 'account_prefixes' => ['518']]);
            self::fail('Zdroj na ručním převedeném otevření musí být odmítnut.');
        } catch (\MyInvoice\Service\Nonprofit\Capital\CapitalException $failure) {
            self::assertStringContainsString('převádí zůstatek', $failure->getMessage());
        }
        $offered = array_column((new \MyInvoice\Service\Nonprofit\Capital\CapitalChoices($this->db))->read($this->supplier, $this->periods[2026])['sources'], 'id');
        self::assertNotContains($opening, $offered, 'Výběr zdroje převedený počáteční stav nenabízí.');
        self::assertContains($gift, $offered);
        $release = $this->lineOf($this->entryOf($this->post('2026-05-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [$this->releaseDecision($release, $opening, true, [], 'Syntetický dar osvobozený v roce přijetí')], 'manual-opening'), 'převádí zůstatek');
        $withCost = $this->post('2026-01-01', [['961', 'debit', '20.00'], ['911', 'credit', '20.00'], ['518', 'debit', '20.00'], ['961', 'credit', '20.00']]);
        self::assertSame([$opening => true], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening, $withCost]),
            'Zápis se třídou 5 otevřením není.');
        // Zápis k prvnímu dni s 961 i výnosem 648 (třída 6) otevřením není v žádné čtečce (B3).
        $release648 = $this->entryOf($this->post('2026-01-01', [['961', 'debit', '40.00'], ['911', 'credit', '40.00'], ['221', 'debit', '40.00'],
            ['961', 'credit', '40.00'], ['911', 'debit', '10.00'], ['648', 'credit', '10.00']]));
        $findings = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2026], null, 500)->findings;
        self::assertContains($release648, array_map(fn (array $finding): int => $this->entryOf($finding['line_id']),
            array_filter($findings, static fn (array $finding): bool => $finding['code'] === 'fund_entry_ambiguous')));
        // Jediný předchozí pohyb je stornovaný: otevření nic nepřevádí.
        $this->reverse($gift, $this->post('2025-03-02', [['221', 'credit', '500.00'], ['911', 'debit', '500.00']]));
        self::assertSame([], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening]), 'Stornovaný pohyb zůstatek nezakládá.');
    }

    /**
     * Otevření bez platného předchozího pohybu zůstatek nepřevádí a výběr zdroje modulu fondů ho nabízí: stornovaná
     * dvojice přijetí ani stornovací dvojice předchozím pohybem nejsou. Otevření investičního zdroje (901) výběr nabízí
     * vždy (registraci odmítá jen převedený stav fondu). Podmínka otevření je bez EXISTS (exists_to_in, výkon).
     */
    public function testOpeningAfterPairReversedReceiptIsNotCarriedAndStaysOffered(): void
    {
        self::assertStringNotContainsString('EXISTS', NonprofitFundOpening::entrySql('e'));
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
            ->execute([$this->supplier, '961', 'Syntetický počáteční účet rozvažný', 'equity']);
        $choices = fn (): array => array_column((new \MyInvoice\Service\Nonprofit\Capital\CapitalChoices($this->db))
            ->read($this->supplier, $this->periods[2026])['sources'], 'id');
        $opening = $this->post('2026-01-01', [['961', 'debit', '500.00'], ['911', 'credit', '500.00'], ['221', 'debit', '500.00'], ['961', 'credit', '500.00']]);
        self::assertSame([], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening]), 'Bez předchozího pohybu nic nepřevádí.');
        self::assertContains($opening, $choices(), 'Počáteční stav převzaté firmy jde zaregistrovat jako zdroj.');
        $gift = $this->receive('2025-03-01', '500.00');
        $correction = $this->post('2025-03-05', [['911', 'debit', '500.00'], ['221', 'credit', '500.00']]);
        $this->pdo->prepare('UPDATE journal_entry_lines SET pair_no=1 WHERE supplier_id=? AND entry_id IN (?,?)')
            ->execute([$this->supplier, $this->entryOf($gift), $this->entryOf($correction)]);
        $this->pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?,?,1,?,1)')
            ->execute([$this->supplier, $this->entryOf($gift), $this->entryOf($correction)]);
        self::assertSame([], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening]),
            'Stornovaná dvojice ani stornovací dvojice předchozím pohybem nejsou.');
        self::assertContains($opening, $choices());
        $this->receive('2025-06-01', '500.00');
        self::assertSame([$opening => true], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening]));
        self::assertNotContains($opening, $choices());
        $this->post('2025-02-01', [['221', 'debit', '800.00'], ['901', 'credit', '800.00']]);
        $investment = $this->lineOf($this->entryOf($this->post('2026-01-01', [['961', 'debit', '800.00'], ['901', 'credit', '800.00'],
            ['221', 'debit', '800.00'], ['961', 'credit', '800.00']])), '901');
        self::assertContains($investment, $choices(), 'Vyřazení platí jen pro převedený stav fondu.');
    }

    /**
     * Q2: modul fondů odmítne nový zdroj na počátečním stavu, který jen převádí zůstatek. Čerpání z dřívějšího zdroje
     * na takovém řádku (zdroj vznikl dřív, než se přijetí dohledalo) odkazuje na původní přijetí téže analytiky:
     * strop a volba se posuzují u něj; jiná analytika ani odkaz na samotný převod neprojde.
     */
    public function testCapitalSourceOnCarriedOpeningReferencesOriginalReceipt(): void
    {
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
            ->execute([$this->supplier, '9112', 'Syntetický fond 9112', 'equity']);
        $opening = $this->post('2026-01-01', [['221', 'debit', '500.00'], ['911', 'credit', '500.00']], 'opening');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $policy = ['kind' => 'fund', 'source_line_id' => $opening, 'asset_id' => null, 'provider_id' => null,
            'revenue_tax_regime_id' => $this->axes['tax_regime']['values']['subject'], 'title' => 'Syntetický dar',
            'purpose' => 'Syntetický účel', 'evidence' => self::EVIDENCE, 'decision_authority' => 'Syntetický orgán',
            'valid_from' => '2025-01-01', 'valid_to' => '2030-12-31', 'activity_kind_ids' => [$this->kind], 'account_prefixes' => ['518']];
        // Zdroj vznikl, dokud otevření nemělo předchozí pohyb; přijetí roku 2025 se zaúčtovalo dodatečně.
        $source = $capital->confirmSource($this->supplier, $policy, $capital->previewSource($this->supplier, $policy)['input_hash'],
            self::EVIDENCE, 'carried-source', $this->actor);
        $receipt = $this->receive('2025-03-01', '500.00');
        $otherFund = $this->post('2025-03-02', [['221', 'debit', '500.00'], ['9112', 'credit', '500.00']]);
        $second = $this->post('2026-01-01', [['221', 'debit', '100.00'], ['911', 'credit', '100.00']], 'opening');
        try {
            $capital->previewSource($this->supplier, ['source_line_id' => $second] + $policy);
            self::fail('Nový zdroj na převedeném počátečním stavu musí být odmítnut.');
        } catch (\MyInvoice\Service\Nonprofit\Capital\CapitalException $failure) {
            self::assertStringContainsString('převádí zůstatek', $failure->getMessage());
        }
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true), $this->receiptDecision($otherFund, true)], 'receipts');
        $cost = $this->post('2026-06-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']]);
        $cost = $this->lineOf($this->entryOf($cost), '518');
        $capital->confirmFund($this->supplier, $source['id'], $cost, 30000, '2026-06-01',
            $capital->previewFund($this->supplier, $source['id'], $cost, 30000, '2026-06-01')['input_hash'], self::EVIDENCE, 'carried-use', $this->actor);
        $release = (int) $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            JOIN nonprofit_capital_events ev ON ev.supplier_id=l.supplier_id AND ev.entry_id=l.entry_id
            WHERE l.supplier_id={$this->supplier} AND ev.source_id={$source['id']} AND a.account_code='648'")->fetchColumn();
        self::assertTrue($this->readerRows(2026)['line:' . $release]['fund_release']['receipt_carried'] ?? null);
        // Přijetí téže analytiky po otevření není původem převedeného zůstatku.
        $later = $this->receive('2026-03-01', '500.00');
        $base = [$this->costDecision($cost, 0), $this->receiptDecision($later, false)];
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [...$base, $this->releaseDecision($release, $later, false)], 'later'), 'zaúčtované před tímto počátečním stavem');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [...$base, $this->releaseDecision($release, $opening, true)], 'carried'), 'jen převádí zůstatek');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [...$base, $this->releaseDecision($release, $otherFund, true)], 'other-fund'), 'stejného analytického účtu');
        $confirmed = $this->confirm(2026, 'non_vpp', [...$base, $this->releaseDecision($release, $receipt, true)], 'original');
        self::assertSame('zdp_19b_2b_1_3', $this->rows($confirmed)['line:' . $release]['classification']['legal_basis'],
            'Čerpání převzalo osvobození z původního přijetí.');
        // Jiný fond a zároveň přijetí po počátečním stavu: rozhoduje analytika (kontrola účtu předchází kontrole dne).
        $otherLater = $this->fundLineOf($this->entryOf($this->post('2026-02-01', [['221', 'debit', '500.00'], ['9112', 'credit', '500.00']])), 'credit');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [...$base, $this->receiptDecision($otherLater, false), $this->releaseDecision($release, $otherLater, false)], 'other-fund-later'), 'stejného analytického účtu');
    }

    /**
     * E2: úbytek fondu proti jinému účtu než 648 a třídě 9 mimo storno (např. vrácení daru D911/C221) se nehádá
     * jako záporné přijetí: stránkovaná čtečka z něj udělá řádek `fund_decrease` k rozhodnutí, legacy cesta zjištění.
     * Systémové zápisy, storno přijetí a čerpání 911/648 úbytkem nejsou.
     */
    public function testFundDecreaseOutsideReleaseAndReversalIsADecision(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $returned = $this->post('2025-04-01', [['911', 'debit', '200.00'], ['221', 'credit', '200.00']]);
        $reversal = $this->post('2025-05-01', [['221', 'credit', '1000.00'], ['911', 'debit', '1000.00']]);
        $this->reverse($receipt, $reversal);
        $this->post('2025-06-01', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']]);
        $this->post('2025-07-01', [['911', 'debit', '50.00'], ['931', 'credit', '50.00']]);
        $this->post('2025-12-31', [['911', 'debit', '300.00'], ['221', 'credit', '300.00']], 'closing');
        $page = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2025], null, 500);
        self::assertSame([], array_values(array_filter($page->findings, static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_'))));
        $decreases = array_values(array_filter($page->rows, static fn (array $row): bool => $row['kind'] === 'fund_decrease'));
        self::assertSame([['line:' . $returned, 20000]], array_map(static fn (array $row): array => [$row['id'], $row['amount_cents']], $decreases));
        $legacy = array_column(array_filter($this->container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->periods[2025])['findings'],
            static fn (array $finding): bool => $finding['code'] === 'fund_debit_requires_paged'), 'line_id');
        self::assertSame([$returned], $legacy, 'Legacy cesta hlásí úbytek fondu vlastním kódem, storno přijetí ne.');
    }

    /**
     * A3: revizi BASE potvrzenou se zápisem 911/648 (výnos 648 zná i BASE) zastará v otevřeném roce samotné zúčtování
     * fondu (2025) i samotné zjištění ke složenému zápisu fondu (2026).
     */
    public function testBaseRevisionStaleByFundReleaseOrFundFindingAlone(): void
    {
        $this->legalProfiles('narrow_vpp');
        $release = $this->lineOf($this->entryOf($this->post('2025-06-20', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        // Složený zápis bez dvojic: kredit fondu proti převodu třídy 9 i bance, bez výnosu (jen zjištění, žádný řádek).
        $this->post('2026-06-22', [['221', 'debit', '100.00'], ['931', 'debit', '50.00'], ['911', 'credit', '150.00']]);
        $cost = $this->lineOf($this->entryOf($this->post('2026-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $guard = $this->container->get(NonprofitTaxAssessmentGuard::class);
        foreach ([2025 => ['source_id' => 'line:' . $release, 'payload' => ['title' => 'nonbusiness', 'evidence' => self::EVIDENCE]],
            2026 => $this->nonbusinessCost($cost, 40000)] as $year => $decision) {
            $this->confirm($year, 'narrow_vpp', [$decision], 'base-' . $year, via: $this->baseRulesContainer());
            self::assertContains(['code' => 'assessment_stale'], $guard->closingCheck($this->supplier, $this->periods[$year], true)['findings'], (string) $year);
        }
    }

    /** A1: v uzamčeném roce čtečka podle nových pravidel nesmí blokovat; nesestavitelné podklady jsou upozorněním. */
    public function testLockedBaseRevisionWarnsWhenLatestSourcesCannotBeRead(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->confirm(2025, 'narrow_vpp', [$this->nonbusinessCost($cost, 40000)], 'base', via: $this->baseRulesContainer());
        // Zápis modulu fondů bez události čerpání: čtečka podle nových pravidel ho odmítne.
        $this->post('2025-12-30', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']], 'nonprofit_capital');
        // Otevřené období se ověřuje nejnovějšími pravidly: poškozený zápis modulu odmítne kontrola stejně jako nové potvrzení.
        $this->expectFailure('nonprofit_tax_account_changed', fn () => $this->container->get(NonprofitTaxAssessmentGuard::class)
            ->closingCheck($this->supplier, $this->periods[2025], true), 'nemá dohledatelnou událost');
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        $check = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2025], true);
        self::assertSame([['code' => 'fund_rules_outdated']], $check['warnings']);
    }

    /**
     * Q5: rozhodnutí o úbytku fondu. Vrácení přijatého daru odkazuje na přijetí a snižuje, co z něj lze čerpat
     * (zúčtování + úbytky ≤ přijetí); dar poskytnutý z fondu bez odkazu strop nesnižuje, s odkazem ano.
     * Úbytek nemění výsledek ani řádky DPPO.
     */
    public function testFundDecreaseDecisionReturnCountsAgainstReceipt(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $before = $this->bridge($this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)], 'receipt-only'))['line_cents'];
        $returned = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['221', 'credit', '300.00']]);
        $bank = $this->lineOf($this->entryOf($returned), '221');
        $decrease = fn (string $title, array $extra = []): array => ['source_id' => 'line:' . $returned,
            'payload' => ['title' => $title, 'evidence' => self::EVIDENCE] + $extra];
        foreach ([
            'bez odkazu' => $decrease('gift_returned'),
            'odkaz mimo fond' => $decrease('gift_returned', ['facts' => ['receipt' => ['line_id' => $bank]]]),
            'dar s neplatným odkazem' => $decrease('gift_given', ['facts' => ['receipt' => ['line_id' => 0]]]),
            'jiné použití bez doložení' => ['source_id' => 'line:' . $returned, 'payload' => ['title' => 'other_use', 'evidence' => '']],
            'neznámý titul' => $decrease('gift'),
        ] as $case => $decision) {
            try {
                $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true), $decision], 'bad-' . md5($case));
                self::fail('Rozhodnutí o úbytku fondu „' . $case . '“ musí být odmítnuto.');
            } catch (NonprofitTaxAssessmentException $failure) {
                self::assertSame('nonprofit_tax_facts_incomplete', $failure->errorCode, $case . ': ' . $failure->getMessage());
            }
        }
        $confirmed = $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true),
            $decrease('gift_returned', ['facts' => ['receipt' => ['line_id' => $receipt]]])], 'returned');
        $row = $this->rows($confirmed)['line:' . $returned];
        self::assertSame(['out_of_scope', 'none', 'fund_gift_returned'],
            [$row['classification']['regime'], $row['classification']['method'], $row['classification']['legal_basis']]);
        self::assertSame($before, $this->bridge($confirmed)['line_cents'], 'Úbytek fondu se do řádků DPPO nepromítá.');

        $release = $this->post('2026-06-01', [['911', 'debit', '800.00'], ['648', 'credit', '800.00']]);
        $release = $this->lineOf($this->entryOf($release), '648');
        $decisions = [$this->releaseDecision($release, $receipt, true)];
        try {
            $this->confirm(2026, 'broad_vpp', $decisions, 'over-cap');
            self::fail('Zúčtování 800 a vrácení 300 přesahují přijetí 1000.');
        } catch (NonprofitTaxAssessmentException $failure) {
            self::assertStringContainsString('přesahují', $failure->getMessage());
        }
        // Dar poskytnutý z fondu s odkazem na přijetí strop snižuje stejně jako vrácení.
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true),
            $decrease('gift_given', ['facts' => ['receipt' => ['line_id' => $receipt]]])], 'given-ref');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'broad_vpp', $decisions, 'over-cap-given'), 'přesahují');
        // Bez odkazu (fond nevznikl z daru) přijetí nesnižuje: čerpání 800 se vejde.
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true), $decrease('gift_given')], 'given');
        $this->confirm(2026, 'broad_vpp', $decisions, 'within-cap');
    }

    /**
     * C2/C5: úbytek fondu odkazuje jen na přijetí daru, které mu předchází, na stejné analytice fondu; ne na příděl
     * ze zisku ani na částku, která není příjmem.
     */
    public function testFundDecreaseReferenceMustBePriorGiftOfSameFund(): void
    {
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
            ->execute([$this->supplier, '9112', 'Syntetický fond 9112', 'equity']);
        $profit = $this->post('2025-02-01', [['931', 'debit', '400.00'], ['911', 'credit', '400.00']], 'profit_distribution');
        $gift = $this->receive('2025-03-01', '1000.00');
        $own = $this->receive('2025-03-05', '300.00');
        $returned = $this->post('2025-04-01', [['911', 'debit', '100.00'], ['221', 'credit', '100.00']]);
        $other = $this->fundLineOf($this->entryOf($this->post('2025-04-02', [['9112', 'debit', '50.00'], ['221', 'credit', '50.00']])), 'debit');
        $later = $this->receive('2025-05-01', '200.00');
        $receipts = [$this->receiptDecision($gift, true), $this->receiptDecision($later, true),
            ['source_id' => 'line:' . $own, 'payload' => ['title' => 'not_income', 'evidence' => self::EVIDENCE]]];
        $decrease = fn (int $line, int $reference): array => ['source_id' => 'line:' . $line, 'payload' => ['title' => 'gift_returned',
            'evidence' => self::EVIDENCE, 'facts' => ['receipt' => ['line_id' => $reference]]]];
        $given = ['source_id' => 'line:' . $other, 'payload' => ['title' => 'gift_given', 'evidence' => self::EVIDENCE]];
        foreach ([
            'příděl ze zisku' => [$profit, 'ne na příděl ze zisku'],
            'není příjmem' => [$own, 'ne na příděl ze zisku'],
            'pozdější přijetí' => [$later, 'nejpozději v den úbytku'],
            // Pozdější příděl ze zisku: kontrola dne předchází kontrole druhu přijetí.
            'pozdější příděl ze zisku' => [$this->post('2025-05-02', [['931', 'debit', '500.00'], ['911', 'credit', '500.00']], 'profit_distribution'), 'nejpozději v den úbytku'],
        ] as $case => [$reference, $message]) {
            $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'broad_vpp',
                [...$receipts, $decrease($returned, $reference), $given], 'bad-' . md5($case)), $message);
        }
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'broad_vpp',
            [...$receipts, $decrease($returned, $gift), $decrease($other, $gift)], 'other-fund'), 'stejného analytického účtu');
        $this->confirm(2025, 'broad_vpp', [...$receipts, $decrease($returned, $gift), $given], 'valid');
    }

    /**
     * M1/M3: koncept rozepsaný před nasazením pravidel fondu (podklady BASE) v období bez řádků fondu se potvrdí
     * podle svých pravidel: náhled i potvrzení projdou, revize nese hlavičku bez verze a zůstává aktuální. Bez řádků
     * fondu dávají obě verze pravidel shodné stránky podkladů; koncept bez zmrazeného zdroje je podle BASE.
     */
    public function testEarlierRulesDraftWithoutFundRowsIsConfirmedUnderItsRules(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->post('2025-06-01', [['931', 'debit', '800.00'], ['911', 'credit', '800.00']], 'profit_distribution');
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $page = fn (string $rules): array => (fn ($page): array => [$page->rows, $page->findings])(
            $reader->page($this->supplier, $this->periods[2025], null, 500, false, $rules));
        self::assertSame($page(J6SourceRules::BASE), $page(J6SourceRules::LATEST), 'Bez řádků fondu jsou stránky podkladů obou verzí shodné.');

        $draft = $this->openDraft(2025, 'narrow_vpp', [$this->nonbusinessCost($cost, 40000)], $this->baseRulesContainer());
        $manifests = $this->container->get(NonprofitTaxSnapshotManifestRepository::class);
        self::assertSame(J6SourceRules::BASE, J6SourceRules::forDraft($draft, $manifests, false));
        self::assertFalse($this->container->get(J6RevisionRules::class)->draftRulesChanged($draft));
        $id = $this->confirmDraft($draft, 2025, 'earlier-draft');
        $header = $this->pdo->prepare('SELECT m.header_json FROM nonprofit_tax_assessments a
            JOIN nonprofit_tax_snapshot_manifests m ON m.supplier_id=a.supplier_id AND m.id=a.source_manifest_id WHERE a.supplier_id=? AND a.id=?');
        $header->execute([$this->supplier, $id]);
        self::assertArrayNotHasKey(J6SourceRules::KEY, json_decode((string) $header->fetchColumn(), true), 'Revize vznikla podle pravidel konceptu.');
        $check = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2025], true);
        self::assertSame([[], []], [$check['findings'], $check['warnings']]);

        $bare = ['supplier_id' => $this->supplier, 'period_id' => $this->periods[2025], 'source_manifest_id' => null, 'source_input_hash' => str_repeat('0', 64)];
        self::assertSame(J6SourceRules::BASE, J6SourceRules::forDraft($bare, $manifests, false), 'Koncept bez zmrazeného zdroje je podle BASE.');
        $this->expectFailure('nonprofit_tax_reconciliation_failed', fn () => J6SourceRules::forDraft(
            ['source_manifest_id' => (int) $draft['source_manifest_id'], 'period_id' => $this->periods[2026]] + $draft, $manifests, false));
    }

    /**
     * M1: ruční převod do fondu (D931/C911) projde levnou sondou, podklady podle nejnovějších pravidel ale řádek fondu
     * nemají: koncept podle BASE se potvrdí podle svých pravidel.
     */
    public function testEarlierRulesDraftWithFundTransferOnlyIsConfirmedUnderItsRules(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->post('2025-06-01', [['931', 'debit', '800.00'], ['911', 'credit', '800.00']]);
        $draft = $this->openDraft(2025, 'narrow_vpp', [$this->nonbusinessCost($cost, 40000)], $this->baseRulesContainer());
        self::assertFalse($this->container->get(J6RevisionRules::class)->draftRulesChanged($draft));
        $this->confirmDraft($draft, 2025, 'transfer-only');
    }

    /**
     * Věcný otisk obnovy (J6SourceFactProjection) musí znát každé pole řádku snímku: pole mimo výčet by obnova
     * nepoznala jako změnu a převzala by rozhodnutí řádku, jehož význam se změnil (čerpání fondu podle pravidel fondu).
     */
    public function testEverySnapshotRowFieldIsClassifiedForRestore(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->post('2025-06-20', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']]);
        $this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']]);
        $source = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotMaterializer::class)->materializeCurrent($this->supplier, $this->periods[2025]);
        $known = array_flip([...\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFactProjection::FACT_FIELDS,
            ...\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFactProjection::IDENTITY_FIELDS, 'axes', 'provenance']);
        $seen = [];
        foreach ($this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftRestorePlanner::class)->manifestRows($this->supplier, $source->id) as $rows) {
            foreach ($rows as $row) foreach (array_keys($row) as $key) $seen[$key] = true;
        }
        self::assertArrayHasKey('fund_release', $seen, 'Podklady musí obsahovat čerpání fondu (přijetí line:' . $receipt . ').');
        self::assertSame([], array_keys(array_diff_key($seen, $known)), 'Pole řádku snímku mimo věcný otisk i identitu.');
    }

    /**
     * Obnova konceptu podle dřívějších pravidel (dříve samostatné „Obnovit podklady“): nečitelné podklady odmítne důvodem
     * čtečky; koncept bez zmrazeného zdroje obnovit jde, rozhodnutí ale nelze ověřit a čekají jako návrhy. Náhled
     * i potvrzení takového konceptu hlásí totéž co obálka (koncept bez zdroje), ne změnu pravidel.
     */
    public function testRestoreRefusesUnreadableSourcesAndKeepsUncapturedDecisionsAsProposals(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $draft = $this->openDraft(2025, 'narrow_vpp', [$this->nonbusinessCost($cost, 40000)], $this->baseRulesContainer());
        $broken = $this->post('2025-12-30', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']], 'nonprofit_capital');
        self::assertTrue($this->container->get(J6RevisionRules::class)->draftRulesChanged($draft));
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $this->expectFailure('nonprofit_tax_account_changed', fn () => $drafts->restorePreview($this->supplier, $this->periods[2025],
            $draft['id'], $draft['revision_no'], null, null, $this->actor), 'nemá dohledatelnou událost');
        $this->pdo->prepare('DELETE FROM journal_entries WHERE supplier_id=? AND id=?')->execute([$this->supplier, $this->entryOf($broken)]);

        $this->receive('2025-03-01', '1000.00');
        $this->pdo->prepare('UPDATE nonprofit_tax_drafts SET source_manifest_id=NULL WHERE supplier_id=? AND id=?')->execute([$this->supplier, $draft['id']]);
        $draft['source_manifest_id'] = null;
        $this->expectFailure('nonprofit_tax_draft_source_not_captured', fn () => $this->container
            ->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class)->prepare($this->contextOf($draft, 2025)));
        $this->expectFailure('nonprofit_tax_draft_source_not_captured', fn () => $this->container->get(J6AssessmentConfirmationService::class)
            ->confirm($this->contextOf($draft, 2025), 'uncaptured-' . $this->supplier, self::EVIDENCE, null));
        $actions = \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftAvailability::evaluate($this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftGate::class)
            ->state($this->supplier, $this->periods[2025], $draft, true, false));
        self::assertSame(['nonprofit_tax_draft_source_not_captured', true], [$actions['preview']['code'], $actions['restore']['allowed']]);
        $preview = $drafts->restorePreview($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], null, null, $this->actor);
        self::assertSame(1, $preview['counts']['unverified']);
        $kept = $this->pdo->prepare('SELECT COUNT(*) FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=?');
        $kept->execute([$this->supplier, $draft['id']]);
        self::assertSame(1, (int) $kept->fetchColumn(), 'Náhled obnovy koncept nemění.');
    }

    /**
     * Oba toky v jedné obnově. Koncept podle BASE s řádky fondu a zároveň změněné postavení profilu:
     * obnova převezme koncept na platná pravidla i nové postavení najednou, rozhodnutí bez voleb převezme a volby
     * nabídne; po vyřízení se koncept potvrdí s novým postavením podle platných pravidel.
     */
    public function testEarlierRulesDraftWithChangedPostureIsRestoredInOneStep(): void
    {
        $this->legalProfile(2025, 'narrow_vpp');
        $revenue = $this->lineOf($this->entryOf($this->post('2025-02-01', [['221', 'debit', '400.00'], ['602', 'credit', '400.00']])), '602');
        $receipt = $this->receive('2025-03-01', '1000.00');
        $draft = $this->openDraft(2025, 'narrow_vpp', [['source_id' => 'line:' . $revenue, 'payload' => ['title' => 'business', 'evidence' => self::EVIDENCE]]],
            $this->baseRulesContainer());
        self::assertTrue($this->container->get(J6RevisionRules::class)->draftRulesChanged($draft));
        $this->legalProfile(2025, 'non_vpp');

        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $preview = $drafts->restorePreview($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], null, null, $this->actor);
        self::assertSame([true, 1], [$preview['posture_changed'], $preview['counts']['carried']]);
        $restored = $drafts->restore($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], $preview['plan_hash'], null, null, $this->actor);
        self::assertSame(J6SourceRules::LATEST, J6SourceRules::forDraft($restored, $this->container->get(NonprofitTaxSnapshotManifestRepository::class), false));
        self::assertSame('non_vpp', $restored['header']['profile']['kind']);
        self::assertFalse($this->container->get(J6RevisionRules::class)->draftRulesChanged($restored));
        $restored = $drafts->patchDecisions($this->supplier, $this->periods[2025], $restored['id'], $restored['revision_no'],
            [$this->receiptDecision($receipt, false)], [], $this->actor);
        self::assertNotSame(0, $this->confirmDraft($restored, 2025, 'restored-posture-rules'));
    }

    /**
     * M1/M2/M3 nad jednou obnovou: koncept podle BASE v období, jehož podklady dnes obsahují řádky fondu, náhled ani
     * potvrzení nepustí (409 nonprofit_tax_draft_rules_changed) a příznaky akcí v API říkají totéž. Obnova převezme
     * rozhodnutí nezměněného řádku, rozhodnutí řádku, který nově nese vazbu zúčtování fondu, čeká jako návrh; přijetí
     * čeká na posouzení. Po vyřízení návrhu se koncept potvrdí podle platných pravidel.
     */
    public function testEarlierRulesDraftWithFundRowsIsRestoredKeepingDecisions(): void
    {
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $receipt = $this->receive('2025-03-01', '1000.00');
        $release = $this->lineOf($this->entryOf($this->post('2025-06-20', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $draft = $this->openDraft(2025, 'broad_vpp', [$this->costDecision($cost, 40000),
            ['source_id' => 'line:' . $release, 'payload' => ['title' => 'nonbusiness', 'evidence' => self::EVIDENCE]]], $this->baseRulesContainer());
        self::assertTrue($this->container->get(J6RevisionRules::class)->draftRulesChanged($draft));
        $gate = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftGate::class);
        $actions = \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftAvailability::evaluate($gate->state($this->supplier, $this->periods[2025], $draft, true, false));
        self::assertSame(['nonprofit_tax_draft_rules_changed', 'nonprofit_tax_draft_rules_changed', true],
            [$actions['preview']['code'], $actions['confirm']['code'], $actions['restore']['allowed']]);
        self::assertNull($gate->state($this->supplier, $this->periods[2025], $draft, true, false, probeRules: false)['rules_changed'],
            'Bez sondy (odpověď úpravy) se změna pravidel nezjišťuje.');
        $context = $this->contextOf($draft, 2025);
        $this->expectFailure('nonprofit_tax_draft_rules_changed', fn () => $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class)->prepare($context));
        $this->expectFailure('nonprofit_tax_draft_rules_changed', fn () => $this->container->get(J6AssessmentConfirmationService::class)
            ->confirm($context, 'rules-changed-' . $this->supplier, self::EVIDENCE, null));

        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $preview = $drafts->restorePreview($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], null, null, $this->actor);
        self::assertSame([1, 1, 1, false], [$preview['counts']['carried'], $preview['counts']['changed'], $preview['counts']['activity_carried'],
            $preview['posture_changed']]);
        $restored = $drafts->restore($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], $preview['plan_hash'], null, null, $this->actor);
        self::assertSame(J6SourceRules::LATEST, J6SourceRules::forDraft($restored, $this->container->get(NonprofitTaxSnapshotManifestRepository::class), false));
        self::assertSame($draft['header']['profile'], $restored['header']['profile'], 'Postavení konceptu zůstává.');
        $repository = $this->container->get(\MyInvoice\Repository\NonprofitTaxDraftRepository::class);
        self::assertSame(['line:' . $cost], array_column($repository->page($this->supplier, $draft['id'], 'decision'), 'source_id'));
        self::assertSame(['line:' . $release], array_column($repository->proposalPage($this->supplier, $draft['id']), 'record_key'));
        $actions = \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftAvailability::evaluate($gate->state($this->supplier, $this->periods[2025], $restored, true, false));
        self::assertSame([false, 'nonprofit_tax_draft_proposals_pending'], [$gate->state($this->supplier, $this->periods[2025], $restored, true, false)['rules_changed'],
            $actions['preview']['code']]);

        $restored = $drafts->resolveProposals($this->supplier, $this->periods[2025], $restored['id'], $restored['revision_no'],
            [], [['record_kind' => 'decision', 'record_key' => 'line:' . $release]], $this->actor);
        $restored = $drafts->patchDecisions($this->supplier, $this->periods[2025], $restored['id'], $restored['revision_no'],
            [$this->receiptDecision($receipt, true), $this->releaseDecision($release, $receipt, true)], [], $this->actor);
        $id = $this->confirmDraft($restored, 2025, 'restored');
        $rows = $this->rows(['supplier_id' => $this->supplier, 'id' => $id, 'period_id' => $this->periods[2025]]);
        self::assertSame('receipt', $rows['line:' . $receipt]['kind']);
        self::assertArrayHasKey('fund_release', $rows['line:' . $release]);
    }

    /** M1: fond zaúčtovaný mezi náhledem a potvrzením konceptu podle BASE potvrzení odmítne (sonda pod zámkem období). */
    public function testFundPostedAfterPreviewRefusesEarlierRulesDraft(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $draft = $this->openDraft(2025, 'narrow_vpp', [$this->nonbusinessCost($cost, 40000)], $this->baseRulesContainer());
        $context = $this->contextOf($draft, 2025);
        $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class)->prepare($context);
        $this->receive('2025-03-01', '500.00');
        $this->expectFailure('nonprofit_tax_draft_rules_changed', fn () => $this->container->get(J6AssessmentConfirmationService::class)
            ->confirm($context, 'fund-after-preview-' . $this->supplier, self::EVIDENCE, null));
    }

    /**
     * M2 nad obnovou: obnova odmítne koncept cizího uživatele, zastaralou revizi konceptu a uzamčené období. Fond
     * financování se převezme jen se všemi členy beze změny, vazba financování jen se zdrojem i nákladem beze změny
     * a mimo fond k revizi (vazba ze zdroje ve fondu příjmů k revizi čeká s fondem). Ostatní (i 501 rozhodnutí
     * zaniklých řádků) čeká jako návrh přenosu, nic se tiše nezahodí.
     */
    public function testRestoreKeepsOnlyRecordsOnUnchangedRowsAndRefusesForeignStaleOrLockedDraft(): void
    {
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $release = $this->lineOf($this->entryOf($this->post('2025-06-20', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $draft = $this->openDraft(2025, 'broad_vpp', [$this->costDecision($cost, 40000)], $this->baseRulesContainer());
        $base = $this->baseRulesContainer()->get(J6AssessmentDraftService::class);
        foreach (array_chunk(array_map(fn (int $i): array => ['source_id' => 'line:' . (900000000 + $i),
            'payload' => ['title' => 'nonbusiness', 'evidence' => self::EVIDENCE]], range(1, 501)), 500) as $chunk) {
            $draft = $base->patchDecisions($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], $chunk, [], $this->actor);
        }
        $link = fn (int $source, int $target): array => ['source_id' => 'line:' . $source, 'cost_id' => 'line:' . $target,
            'payload' => ['amount_cents' => 100, 'deductible_funded_cents' => 0, 'evidence' => self::EVIDENCE]];
        $draft = $base->patchFundingLinks($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'],
            [$link($cost, $cost), $link($release, $cost)], [], $this->actor);
        $draft = $base->patchFundingPools($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], [
            ['pool_kind' => 'expense', 'anchor' => 'line:' . $cost, 'payload' => ['evidence' => self::EVIDENCE]],
            ['pool_kind' => 'revenue', 'anchor' => 'line:' . $cost, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
        $draft = $base->patchFundingMembers($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'],
            'expense', 'line:' . $cost, ['line:' . $cost], [], $this->actor);
        $draft = $base->patchFundingMembers($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'],
            'revenue', 'line:' . $cost, ['line:' . $cost, 'line:' . $release], [], $this->actor);

        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $preview = fn (int $revision, ?int $actor = null): array => $drafts->restorePreview($this->supplier, $this->periods[2025],
            $draft['id'], $revision, null, null, $actor ?? $this->actor);
        $this->expectFailure('nonprofit_tax_draft_not_found', fn () => $preview($draft['revision_no'], $this->actor + 1000));
        $this->expectFailure('nonprofit_tax_draft_changed', fn () => $preview($draft['revision_no'] - 1));
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        $this->expectFailure('nonprofit_tax_period_locked', fn () => $preview($draft['revision_no']));
        $this->pdo->prepare("UPDATE accounting_periods SET status='open' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);

        $plan = $preview($draft['revision_no']);
        self::assertSame(['carried' => 1, 'vanished' => 501, 'pool_carried' => 1, 'pool_review' => 1, 'link_carried' => 0, 'link_review' => 2],
            array_intersect_key($plan['counts'], array_flip(['carried', 'vanished', 'link_carried', 'link_review', 'pool_carried', 'pool_review'])));
        $drafts->restore($this->supplier, $this->periods[2025], $draft['id'], $draft['revision_no'], $plan['plan_hash'], null, null, $this->actor);
        $repository = $this->container->get(\MyInvoice\Repository\NonprofitTaxDraftRepository::class);
        self::assertSame([], $repository->fundingLinkPage($this->supplier, $draft['id']));
        self::assertSame(['expense'], array_column($repository->fundingPoolPage($this->supplier, $draft['id']), 'pool_kind'));
        self::assertSame(504, $repository->pendingProposals($this->supplier, $draft['id']), 'Zaniklá rozhodnutí, vazby i fond čekají jako návrhy.');
    }

    /** M4: posouzení potvrzené podle BASE v otevřeném roce s řádky fondu zastará (potvrdí se znovu). */
    public function testEarlierRulesRevisionWithFundRowsGoesStaleInOpenYear(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->confirm(2025, 'narrow_vpp', [$this->nonbusinessCost($cost, 40000)], 'base', via: $this->baseRulesContainer());
        $this->receive('2025-03-01', '500.00');
        $check = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2025], true);
        self::assertContains(['code' => 'assessment_stale'], $check['findings']);
        self::assertSame([], $check['warnings']);
    }

    /** M4: posouzení potvrzené podle BASE v uzamčeném roce s řádky fondu zůstává platné, jen upozorní. */
    public function testEarlierRulesRevisionWithFundRowsWarnsInLockedYear(): void
    {
        $this->legalProfiles('narrow_vpp');
        $cost = $this->lineOf($this->entryOf($this->post('2025-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $base = $this->confirm(2025, 'narrow_vpp', [$this->nonbusinessCost($cost, 40000)], 'base', via: $this->baseRulesContainer());
        $this->receive('2025-03-01', '500.00');
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2025]]);
        $check = $this->container->get(NonprofitTaxAssessmentGuard::class)->closingCheck($this->supplier, $this->periods[2025], true);
        self::assertSame([], $check['findings']);
        self::assertSame([['code' => 'fund_rules_outdated']], $check['warnings']);
        self::assertSame($base['id'], (int) $this->view($base)['id']);
    }

    /**
     * M5: potvrzené vrácení daru s odkazem na přijetí sníží limit čerpání zdroje v modulu fondů (přehled, kontrola
     * čerpání, plán), jeho pozdější storno ho vrátí. Snižují všechny tři tituly úbytku; odvolané posouzení nesnižuje.
     */
    public function testConfirmedReturnLowersCapitalSourceUntilReversedOrWithdrawn(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $receipt);
        $returned = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['221', 'credit', '300.00']]);
        $decrease = fn (string $title): array => ['source_id' => 'line:' . $returned, 'payload' => ['title' => $title,
            'evidence' => self::EVIDENCE, 'facts' => ['receipt' => ['line_id' => $receipt]]]];
        $sourceRow = fn (): array => array_values(array_filter($capital->read($this->supplier)['sources'],
            static fn (array $row): bool => $row['source']['id'] === $source['id']))[0];
        self::assertSame([0, 100000, 30000], [$sourceRow()['returned_cents'], $sourceRow()['available_cents'], $sourceRow()['pending_decrease_cents']],
            'Vrácení bez potvrzeného posouzení limit nesnižuje, přehled na ně upozorní.');
        $cost = $this->lineOf($this->entryOf($this->post('2025-06-01', [['518', 'debit', '900.00'], ['221', 'credit', '900.00']])), '518');
        foreach (['gift_returned', 'gift_given', 'other_use'] as $title) {
            $confirmed = $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true), $decrease($title),
                $this->costDecision($cost, 0)], 'return-' . $title);
            self::assertSame([30000, 70000, 0], [$sourceRow()['returned_cents'], $sourceRow()['available_cents'], $sourceRow()['pending_decrease_cents']], $title);
        }
        try {
            $capital->previewFund($this->supplier, $source['id'], $cost, 70001, '2025-06-01');
            self::fail('Čerpání nad zůstatek po vrácení musí být odmítnuto.');
        } catch (\MyInvoice\Service\Nonprofit\Capital\CapitalException $failure) {
            self::assertSame('nonprofit_capital_source_overdrawn', $failure->errorCode);
        }
        self::assertSame(30000, $capital->previewFund($this->supplier, $source['id'], $cost, 70000, '2025-06-01')['plan']['source_returned_cents']);

        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2025], $confirmed['id'],
            'Syntetické přehodnocení', 'withdraw-return-' . $this->supplier, $this->actor);
        self::assertSame([0, 30000], [$sourceRow()['returned_cents'], $sourceRow()['pending_decrease_cents']], 'Odvolané posouzení úbytek nenese ani nezpracovalo.');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true), $decrease('gift_returned'), $this->costDecision($cost, 0)], 'return-again');
        self::assertSame(30000, $sourceRow()['returned_cents']);
        // Úbytek, jehož řádek po přepisu zápisu neexistuje, neplatí (nové řádky změní podklady J6).
        $this->pdo->prepare("UPDATE nonprofit_tax_fund_decreases SET decrease_line_id=decrease_line_id+1000000000 WHERE supplier_id=? AND kind='decrease'")
            ->execute([$this->supplier]);
        self::assertSame(0, $sourceRow()['returned_cents']);
        $this->pdo->prepare("UPDATE nonprofit_tax_fund_decreases SET decrease_line_id=decrease_line_id-1000000000 WHERE supplier_id=? AND kind='decrease'")
            ->execute([$this->supplier]);
        $this->reverse($returned, $this->post('2026-02-01', [['221', 'debit', '300.00'], ['911', 'credit', '300.00']]));
        self::assertSame([0, 100000, 0], [$sourceRow()['returned_cents'], $sourceRow()['available_cents'], $sourceRow()['pending_decrease_cents']],
            'Storno vrácení limit vrátí a upozornění zmizí.');
        $capital->confirmFund($this->supplier, $source['id'], $cost, 90000, '2025-06-01',
            $capital->previewFund($this->supplier, $source['id'], $cost, 90000, '2025-06-01')['input_hash'], self::EVIDENCE, 'after-reversal', $this->actor);
        $this->pdo->prepare("UPDATE journal_entries SET created_at=DATE_ADD(NOW(), INTERVAL 1 MINUTE) WHERE supplier_id=? AND source_type='nonprofit_capital'")
            ->execute([$this->supplier]);
        self::assertSame(0, $sourceRow()['pending_decrease_cents'], 'Čerpání modulu fondů zaúčtované po posouzení není neposouzený úbytek.');
    }

    /**
     * Ruční zúčtování fondu (911/648) navázané v potvrzeném J6 na přijetí snižuje zdroj modulu stejně, jak ho počítá strážce
     * volby daru z řádků revize: bez dvojího započtení; storno zúčtování vrátí limit hned, bez nového posouzení.
     */
    public function testManualReleaseLinkedInJ6LowersCapitalSourceLikeGuard(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $receipt);
        $fundLine = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');
        $sourceRow = fn (): array => array_values(array_filter($capital->read($this->supplier)['sources'],
            static fn (array $row): bool => $row['source']['id'] === $source['id']))[0];
        self::assertSame([0, 100000, 30000], [$sourceRow()['returned_cents'], $sourceRow()['available_cents'], $sourceRow()['pending_decrease_cents']],
            'Ruční zúčtování bez potvrzeného posouzení limit nesnižuje, přehled na ně upozorní.');
        $cost = $this->lineOf($this->entryOf($this->post('2025-06-01', [['518', 'debit', '900.00'], ['221', 'credit', '900.00']])), '518');
        $confirmed = $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($release, $receipt, false),
            $this->costDecision($cost, 0)], 'manual-release');
        self::assertSame([30000, 70000, 0], [$sourceRow()['returned_cents'], $sourceRow()['available_cents'], $sourceRow()['pending_decrease_cents']],
            'Ruční zúčtování navázané na přijetí snižuje zbývající částku zdroje.');
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2025], $confirmed['id'],
            'Syntetické přehodnocení', 'withdraw-manual-' . $this->supplier, $this->actor);
        self::assertSame([0, 100000, 30000], [$sourceRow()['returned_cents'], $sourceRow()['available_cents'], $sourceRow()['pending_decrease_cents']],
            'Odvolané posouzení ruční zúčtování nenese (strážce odvolané období nečerpá).');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($release, $receipt, false),
            $this->costDecision($cost, 0)], 'manual-release-again');
        // Přepsané řádky zápisu (nové id řádku fondu): strážce zúčtování dál počítá z řádků revize, modul také.
        $this->pdo->prepare("UPDATE nonprofit_tax_fund_decreases SET decrease_line_id=decrease_line_id+1000000000 WHERE supplier_id=? AND kind='manual_release'")
            ->execute([$this->supplier]);
        self::assertSame([30000, 70000], [$sourceRow()['returned_cents'], $sourceRow()['available_cents']]);
        $this->pdo->prepare("UPDATE nonprofit_tax_fund_decreases SET decrease_line_id=decrease_line_id-1000000000 WHERE supplier_id=? AND kind='manual_release'")
            ->execute([$this->supplier]);
        try {
            $capital->previewFund($this->supplier, $source['id'], $cost, 70001, '2025-06-01');
            self::fail('Čerpání nad zůstatek po ručním zúčtování musí být odmítnuto.');
        } catch (\MyInvoice\Service\Nonprofit\Capital\CapitalException $failure) {
            self::assertSame('nonprofit_capital_source_overdrawn', $failure->errorCode);
        }
        // Strážce volby daru počítá ruční zúčtování z řádků revize: z úbytků ho nesmí dostat podruhé.
        $decreases = $this->container->get(NonprofitFundDecreases::class);
        self::assertSame([], $decreases->returned($this->supplier, [$receipt]));
        self::assertSame([$receipt => 30000], $decreases->returned($this->supplier, [$receipt], withManualReleases: true));
        // Zbytek daru ručně v dalším roce: strážce sečte 300 z revize 2025 a 700 z potvrzované revize, ne 300 navíc z úbytků.
        $next = $this->post('2026-03-01', [['911', 'debit', '700.00'], ['648', 'credit', '700.00']]);
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($this->lineOf($this->entryOf($next), '648'), $receipt, false)], 'manual-release-2026');
        self::assertSame([100000, 0], [$sourceRow()['returned_cents'], $sourceRow()['available_cents']]);
        // Storno ručního zúčtování 2025 v roce 2026 ruší zúčtování celé hned (stornovací řádek se nepočítá ani navázaný).
        $storno = $this->lineOf($this->entryOf($this->post('2026-04-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $storno);
        self::assertSame([70000, 30000, 0], [$sourceRow()['returned_cents'], $sourceRow()['available_cents'], $sourceRow()['pending_decrease_cents']],
            'Storno ručního zúčtování limit vrátí.');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($release, $receipt, false),
            $this->costDecision($cost, 0)], 'manual-release-reassessed');
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($this->lineOf($this->entryOf($next), '648'), $receipt, false),
            $this->releaseDecision($storno, $receipt, false)], 'manual-release-storno');
        self::assertSame([70000, 30000], [$sourceRow()['returned_cents'], $sourceRow()['available_cents']],
            'Stornovací řádek navázaný na přijetí zúčtování nevyrovnává podruhé.');
        self::assertSame([$receipt => 70000], $decreases->returned($this->supplier, [$receipt], withManualReleases: true));
    }

    /** Storno dvojice ručního zúčtování ruší zúčtování i stornovací řádek stejně jako storno celého zápisu. */
    public function testPairStornoOfManualReleaseVoidsBothLines(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $receipt);
        $fundLine = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $release = $this->lineOf($this->entryOf($fundLine), '648');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($release, $receipt, false)], 'pair-release');
        $storno = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->pdo->prepare('UPDATE journal_entry_lines SET pair_no=1 WHERE supplier_id=? AND entry_id IN (?,?)')
            ->execute([$this->supplier, $this->entryOf($fundLine), $this->entryOf($storno)]);
        $this->pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?,?,1,?,1)')
            ->execute([$this->supplier, $this->entryOf($fundLine), $this->entryOf($storno)]);
        $more = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911', 'debit', '200.00'], ['648', 'credit', '200.00']])), '648');
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($storno, $receipt, false), $this->releaseDecision($more, $receipt, false)], 'pair-storno');
        $row = array_values(array_filter($capital->read($this->supplier)['sources'],
            static fn (array $row): bool => $row['source']['id'] === $source['id']))[0];
        self::assertSame([20000, 80000], [$row['returned_cents'], $row['available_cents']], 'Počítá se jen zúčtování roku 2026.');
    }

    /**
     * Ruční protizápis (648/911) bez storna čerpání přijetí nevrací, ve strážci ani v modulu: nenese vazbu na zúčtování,
     * které opravuje (po odvolání nebo přenavázání toho zúčtování by zvedl strop přijetí).
     */
    public function testManualReleaseCounterEntryDoesNotReturnCapacity(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $receipt);
        $release = $this->lineOf($this->entryOf($this->post('2025-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $counter = $this->lineOf($this->entryOf($this->post('2025-05-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($release, $receipt, false),
            $this->releaseDecision($counter, $receipt, false)], 'manual-counter');
        $row = array_values(array_filter($capital->read($this->supplier)['sources'],
            static fn (array $row): bool => $row['source']['id'] === $source['id']))[0];
        self::assertSame([30000, 70000], [$row['returned_cents'], $row['available_cents']]);
        $stored = $this->pdo->prepare("SELECT amount_cents FROM nonprofit_tax_fund_decreases WHERE supplier_id=? AND kind='manual_release'");
        $stored->execute([$this->supplier]);
        self::assertSame([30000], array_map('intval', $stored->fetchAll(PDO::FETCH_COLUMN)), 'Protizápis se neukládá.');
        $over = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911', 'debit', '701.00'], ['648', 'credit', '701.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [$this->releaseDecision($over, $receipt, false)], 'counter-over'), 'přesahují');
    }

    /** Ruční protizápis v potvrzovaném roce nevyrovnává čerpání téhož přijetí ani ve strážci: 700 + 301 přesahuje 1000. */
    public function testCounterEntryInConfirmedYearDoesNotOffsetDrawing(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $release = $this->lineOf($this->entryOf($this->post('2025-04-01', [['911', 'debit', '700.00'], ['648', 'credit', '700.00']])), '648');
        $counter = $this->lineOf($this->entryOf($this->post('2025-05-01', [['648', 'debit', '700.00'], ['911', 'credit', '700.00']])), '648');
        $more = $this->lineOf($this->entryOf($this->post('2025-06-01', [['911', 'debit', '301.00'], ['648', 'credit', '301.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false),
            $this->releaseDecision($release, $receipt, false), $this->releaseDecision($counter, $receipt, false),
            $this->releaseDecision($more, $receipt, false)], 'counter-same-year'), 'přesahují');
    }

    /**
     * Stornované kladné zúčtování z účinné revize minulého roku strážce nečerpá: po stornu lze z přijetí znovu zúčtovat
     * celou částku (bez vyřazení storna by 300 + 1000 přesáhlo přijetí).
     */
    public function testVoidedReleaseFromEffectiveRevisionReturnsCapacityToGuard(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $receipt);
        $fundLine = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false)], 'voided-effective');
        $storno = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $storno);
        $full = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911', 'debit', '1000.00'], ['648', 'credit', '1000.00']])), '648');
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($storno, $receipt, false), $this->releaseDecision($full, $receipt, false)], 'voided-full');
        $row = array_values(array_filter($capital->read($this->supplier)['sources'],
            static fn (array $row): bool => $row['source']['id'] === $source['id']))[0];
        self::assertSame([100000, 0], [$row['returned_cents'], $row['available_cents']]);
    }

    /**
     * Storno ručního protizápisu (kladný řádek fondu, který je sám stornem) přijetí nečerpá, ve strážci ani v modulu:
     * protizápis čerpání nevrátil, jeho storno ho tedy nesmí znovu ubrat.
     */
    public function testStornoOfCounterEntryDoesNotDrawReceipt(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $receipt);
        $release = $this->lineOf($this->entryOf($this->post('2025-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $counter = $this->post('2025-05-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($release, $receipt, false),
            $this->releaseDecision($this->lineOf($this->entryOf($counter), '648'), $receipt, false)], 'counter-storno-base');
        $storno = $this->lineOf($this->entryOf($this->post('2026-02-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']])), '648');
        $this->reverse($counter, $storno);
        $rest = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911', 'debit', '700.00'], ['648', 'credit', '700.00']])), '648');
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($storno, $receipt, false), $this->releaseDecision($rest, $receipt, false)], 'counter-storno');
        $row = array_values(array_filter($capital->read($this->supplier)['sources'],
            static fn (array $row): bool => $row['source']['id'] === $source['id']))[0];
        self::assertSame([100000, 0], [$row['returned_cents'], $row['available_cents']], 'Počítá se 300 z roku 2025 a 700 z roku 2026.');
    }

    /** Zúčtování stornované ještě před potvrzením téhož roku přijetí nečerpá: uloží se, ale modul ho vyřadí jako strážce. */
    public function testReleaseVoidedInSameYearDoesNotDrawReceipt(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $receipt);
        $fundLine = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $storno = $this->lineOf($this->entryOf($this->post('2025-05-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $storno);
        $full = $this->lineOf($this->entryOf($this->post('2025-06-01', [['911', 'debit', '1000.00'], ['648', 'credit', '1000.00']])), '648');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false),
            $this->releaseDecision($storno, $receipt, false), $this->releaseDecision($full, $receipt, false)], 'same-year-storno');
        $stored = $this->pdo->prepare("SELECT amount_cents FROM nonprofit_tax_fund_decreases WHERE supplier_id=? AND kind='manual_release' ORDER BY amount_cents");
        $stored->execute([$this->supplier]);
        self::assertSame([30000, 100000], array_map('intval', $stored->fetchAll(PDO::FETCH_COLUMN)), 'Stornované zúčtování se uloží, protizápis storna ne.');
        $row = array_values(array_filter($capital->read($this->supplier)['sources'],
            static fn (array $row): bool => $row['source']['id'] === $source['id']))[0];
        self::assertSame([100000, 0], [$row['returned_cents'], $row['available_cents']]);
    }

    /**
     * Zúčtování, jehož řádky zápisu se po posouzení přepsaly (nové id řádku fondu), čerpá přijetí dál i po pozdějším stornu
     * zápisu, dokud se jeho rok znovu neposoudí: strážce i modul znají jen řádek z revize. Chyba je na bezpečné straně
     * (limit nižší) a obě strany se shodují.
     */
    public function testRewrittenReleaseKeepsDrawingAfterStornoUntilReassessed(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $receipt);
        $fundLine = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $entry = $this->entryOf($fundLine);
        $release = $this->lineOf($entry, '648');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($release, $receipt, false)], 'rewritten-base');
        // Přepis řádků zápisu: řádek fondu (911) dostane nové id (i s dimenzemi).
        $fund = $this->lineOf($entry, '911');
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        try {
            $this->pdo->prepare('UPDATE journal_entry_lines SET id=id+100000000 WHERE supplier_id=? AND id=?')->execute([$this->supplier, $fund]);
            $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET line_id=line_id+100000000 WHERE line_id=?')->execute([$fund]);
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        }
        $storno = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')
            ->execute([$this->entryOf($storno), $this->supplier, $entry]);
        $row = array_values(array_filter($capital->read($this->supplier)['sources'],
            static fn (array $row): bool => $row['source']['id'] === $source['id']))[0];
        self::assertSame([30000, 70000], [$row['returned_cents'], $row['available_cents']]);
        $over = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911', 'debit', '701.00'], ['648', 'credit', '701.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [$this->releaseDecision($storno, $receipt, false), $this->releaseDecision($over, $receipt, false)], 'rewritten-over'), 'přesahují');
    }

    /**
     * Stornovací řádek ručního zúčtování přijetí nečerpá, jeho odkaz na přijetí ale strážce ověří: s jiným čerpáním z jiné
     * analytiky fondu projde, s odkazem mimo kreditní řádek fondu ne.
     */
    public function testVoidedManualReleaseKeepsReceiptReferenceChecks(): void
    {
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,'911.2','Syntetický fond 2','equity')")
            ->execute([$this->supplier]);
        $receipt = $this->receive('2025-03-01', '1000.00');
        $other = $this->post('2025-03-02', [['221', 'debit', '500.00'], ['911.2', 'credit', '500.00']]);
        $fundLine = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->receiptDecision($other, false),
            $this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false)], 'voided-checks');
        $storno = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $storno);
        $wrong = $this->lineOf($this->entryOf($this->post('2026-02-02', [['221', 'debit', '10.00'], ['911.2', 'credit', '10.00']])), '221');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [$this->releaseDecision($storno, $wrong, false), $this->receiptDecision($this->lineOf($this->entryOf($wrong), '911.2'), false)], 'voided-wrong'),
            'kreditní řádek fondu');
        $second = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911.2', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($storno, $receipt, false), $this->releaseDecision($second, $other, false),
            $this->receiptDecision($this->lineOf($this->entryOf($wrong), '911.2'), false)], 'voided-other-account');
    }

    /**
     * M5: upozornění na úbytek, který ještě nezpracovalo potvrzené J6: řádek zaúčtovaný po posledním potvrzení a revize,
     * která úbytky fondu nezná (legacy, pravidla BASE), ano; storno přijetí (celého zápisu i dvojice), stornovaná dvojice
     * úbytku, uzávěrka, debet před vznikem zdroje a jiný účet ne.
     */
    public function testUnassessedFundDebitsAreFlaggedUntilConfirmedAssessmentCoversThem(): void
    {
        foreach (['911.2' => 'Syntetický fond 2', '702' => 'Syntetický konečný účet', '961' => 'Syntetický počáteční účet'] as $code => $name) {
            $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,'equity')")
                ->execute([$this->supplier, $code, $name]);
        }
        $receipt = $this->receive('2025-03-01', '1000.00');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $receipt);
        $other = $this->post('2025-03-02', [['221', 'debit', '500.00'], ['911.2', 'credit', '500.00']]);
        $otherSource = $this->fundSource($capital, $other);
        $pending = fn (): int => array_values(array_filter($capital->read($this->supplier)['sources'],
            static fn (array $row): bool => $row['source']['id'] === $source['id']))[0]['pending_decrease_cents'];
        $returned = $this->post('2025-04-10', [['911', 'debit', '100.00'], ['221', 'credit', '100.00']]);
        $postedLater = $this->post('2025-04-20', [['911', 'debit', '30.00'], ['221', 'credit', '30.00']]);
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NULL WHERE supplier_id=? AND id=?')->execute([$this->supplier, $this->entryOf($postedLater)]);
        $this->appendLegacyBaseRevision($this->container, $this->supplier, $this->periods[2025], $this->actor, $this->kind,
            static fn (array $source): array => [], 'legacy-base-pending-' . $this->supplier);
        self::assertSame(10000, $pending(), 'Legacy revize řádky fondu odmítá, úbytek nezpracovala.');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true), $this->receiptDecision($other, true), ['source_id' => 'line:' . $returned,
            'payload' => ['title' => 'gift_returned', 'evidence' => self::EVIDENCE, 'facts' => ['receipt' => ['line_id' => $receipt]]]]], 'covered');
        self::assertSame(0, $pending(), 'Vrácení zpracované potvrzeným posouzením už upozornění nevyvolá.');
        $this->pdo->prepare("UPDATE journal_entries SET document_no='SYN-99', updated_at=DATE_ADD(NOW(), INTERVAL 1 MINUTE) WHERE supplier_id=? AND id=?")
            ->execute([$this->supplier, $this->entryOf($returned)]);
        self::assertSame(0, $pending(), 'Přečíslování zpracovaného zápisu ho neposouzeným nedělá.');
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=DATE_ADD(NOW(), INTERVAL 1 MINUTE) WHERE supplier_id=? AND id=?')
            ->execute([$this->supplier, $this->entryOf($postedLater)]);
        self::assertSame(3000, $pending(), 'Koncept zaúčtovaný až po potvrzení posouzení ještě nikdo nezpracoval.');
        // Zápisy po potvrzení: vznik zápisu za vznikem revize, jinak by je ve stejné sekundě vzala za zpracované.
        $mark = (int) $this->pdo->query('SELECT MAX(id) FROM journal_entries WHERE supplier_id=' . $this->supplier)->fetchColumn();
        $later = fn () => $this->pdo->prepare('UPDATE journal_entries SET created_at=DATE_ADD(NOW(), INTERVAL 1 MINUTE) WHERE supplier_id=? AND id>?')
            ->execute([$this->supplier, $mark]);
        $this->post('2025-05-01', [['911', 'debit', '40.00'], ['221', 'credit', '40.00']]);
        $later();
        self::assertSame(7000, $pending(), 'Řádek zaúčtovaný po potvrzení posouzení ještě nikdo nezpracoval.');
        // Hranice: zápis vzniklý i zaúčtovaný ve stejné sekundě jako revize se bere za zpracovaný, o sekundu později ne.
        $stamp = $this->pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', created_at) FROM nonprofit_tax_assessments
            WHERE supplier_id=? AND period_id=? ORDER BY revision_no DESC LIMIT 1");
        $stamp->execute([$this->supplier, $this->periods[2025]]);
        $revisionAt = (int) $stamp->fetchColumn();
        $at = fn (int $offset) => $this->pdo->prepare('UPDATE journal_entries SET created_at=FROM_UNIXTIME(?), posted_at=FROM_UNIXTIME(?)
            WHERE supplier_id=? AND id>?')->execute([$revisionAt + $offset, $revisionAt + $offset, $this->supplier, $mark]);
        $at(0);
        self::assertSame(3000, $pending(), 'Zápis ve stejné sekundě jako revize je zpracovaný.');
        $at(1);
        self::assertSame(7000, $pending(), 'Zápis o sekundu po revizi zpracovaný není.');
        $wrong =$this->receive('2025-04-01', '200.00');
        $this->reverse($wrong, $this->post('2025-04-02', [['911', 'debit', '200.00'], ['221', 'credit', '200.00']]));
        $this->post('2025-04-03', [['911.2', 'debit', '70.00'], ['221', 'credit', '70.00']]);
        $this->post('2025-12-31', [['911', 'debit', '800.00'], ['702', 'credit', '800.00']], 'closing');
        $this->post('2025-02-01', [['911', 'debit', '50.00'], ['221', 'credit', '50.00']]);
        $this->post('2025-06-06', [['911', 'debit', '15.00'], ['221', 'credit', '15.00']], 'opening');
        $this->post('2025-06-07', [['911', 'debit', '25.00'], ['221', 'credit', '25.00']], 'profit_distribution');
        $draft = $this->post('2025-06-05', [['911', 'debit', '90.00'], ['221', 'credit', '90.00']]);
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NULL WHERE supplier_id=? AND id=?')->execute([$this->supplier, $this->entryOf($draft)]);
        $pairReversal = function (int $original, int $reversal): void {
            $this->pdo->prepare('UPDATE journal_entry_lines SET pair_no=1 WHERE supplier_id=? AND entry_id IN (?,?)')
                ->execute([$this->supplier, $this->entryOf($original), $this->entryOf($reversal)]);
            $this->pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?,?,1,?,1)')
                ->execute([$this->supplier, $this->entryOf($original), $this->entryOf($reversal)]);
        };
        $pairReversal($this->receive('2025-06-01', '300.00'), $this->post('2025-06-02', [['911', 'debit', '300.00'], ['221', 'credit', '300.00']]));
        $pairReversal($this->post('2025-06-03', [['911', 'debit', '60.00'], ['221', 'credit', '60.00']]),
            $this->post('2025-06-04', [['221', 'debit', '60.00'], ['911', 'credit', '60.00']]));
        $later();
        self::assertSame(7000, $pending(), 'Storno přijetí, uzávěrka, jiný účet ani debet před vznikem zdroje nejsou neposouzený úbytek.');
        self::assertSame(7000, array_values(array_filter($capital->read($this->supplier)['sources'],
            static fn (array $row): bool => $row['source']['id'] === $otherSource['id']))[0]['pending_decrease_cents'], 'Zdroj na jiném účtu vidí jen svůj debet.');
        // Ruční červený debet 911 má záporný účetní účinek (signed_amount) jako ve čtečce J6: vyruší stejný běžný debet.
        $this->container->get(PostingService::class)->postDocument($this->supplier, 'manual', null, [
            ['account_code' => '911', 'side' => 'debit', 'amount' => '20.00', 'is_red_storno' => true],
            ['account_code' => '221', 'side' => 'credit', 'amount' => '20.00', 'is_red_storno' => true]],
            ['entry_date' => '2025-06-08', 'description' => 'Syntetický zápis', 'posted' => true, 'posted_by' => $this->actor]);
        $this->post('2025-06-09', [['911', 'debit', '20.00'], ['221', 'credit', '20.00']]);
        $later();
        self::assertSame(7000, $pending(), 'Červený debet fondu snižuje neposouzené úbytky, nezvyšuje je.');

        // Převzaté otevření (961 prvního dne období bez tříd 5 a 6) není úbytek, i když nemá druh opening.
        $this->post('2026-01-01', [['911', 'debit', '35.00'], ['961', 'credit', '35.00']]);
        // Stránkovaná revize podle pravidel BASE úbytky fondu nezná (debet vznikl před ní, čas ho nevyřadí).
        $this->post('2026-02-01', [['911', 'debit', '20.00'], ['221', 'credit', '20.00']]);
        self::assertSame(9000, $pending());
        $this->confirm(2026, 'broad_vpp', [], 'base-pending', via: $this->baseRulesContainer());
        self::assertSame(9000, $pending(), 'Revize podle pravidel BASE úbytek fondu nezpracovala.');
        $item = $this->container->get(\MyInvoice\Service\Nonprofit\Catalog\NonprofitResourceCatalog::class)
            ->capital($this->supplier, id: $source['id'])['item'];
        self::assertSame(['10000', '9000'], [$item['returned_cents'], $item['pending_decrease_cents']], 'Veřejný katalog nese obě částky.');
        $this->pdo->prepare("UPDATE accounting_periods SET status='closing' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2026]]);
        self::assertSame(9000, $pending(), 'Během uzávěrky jde J6 ještě potvrdit, upozornění trvá.');
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->periods[2026]]);
        self::assertSame(7000, $pending(), 'Uzavřené období už posoudit nejde, upozornění na jeho debety by nešlo vyřešit.');
    }

    /**
     * M5: obě pořadí čerpání a posouzení. Čerpání modulu fondů před potvrzeným vrácením přehled nerozbije (nic nezbývá);
     * potvrzené zúčtování pozdějšího roku vrácení nad zbytek přijetí odmítne se seznamem období. Storno vrácení
     * strážce J6 z čerpání přijetí odečte.
     */
    public function testReturnAndCapitalReleaseInBothOrders(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)], 'receipt');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $receipt);
        $cost = $this->lineOf($this->entryOf($this->post('2026-03-01', [['518', 'debit', '800.00'], ['221', 'credit', '800.00']])), '518');
        $capital->confirmFund($this->supplier, $source['id'], $cost, 80000, '2026-03-01',
            $capital->previewFund($this->supplier, $source['id'], $cost, 80000, '2026-03-01')['input_hash'], self::EVIDENCE, 'use-800', $this->actor);
        $returned = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['221', 'credit', '300.00']]);
        $decrease = ['source_id' => 'line:' . $returned, 'payload' => ['title' => 'gift_returned', 'evidence' => self::EVIDENCE,
            'facts' => ['receipt' => ['line_id' => $receipt]]]];
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true), $decrease], 'return-before-j6');
        $row = $capital->read($this->supplier)['sources'][0];
        self::assertSame([80000, 30000, 0], [$row['used_cents'], $row['returned_cents'], $row['available_cents']]);

        $release = (int) $this->pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            JOIN nonprofit_capital_events ev ON ev.supplier_id=l.supplier_id AND ev.entry_id=l.entry_id
            WHERE l.supplier_id={$this->supplier} AND ev.source_id={$source['id']} AND a.account_code='648'")->fetchColumn();
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [$this->costDecision($cost, 0), $this->releaseDecision($release, $receipt, true)], 'release-over'), 'přesahují');
        $this->reverse($returned, $this->post('2026-01-15', [['221', 'debit', '300.00'], ['911', 'credit', '300.00']]));
        $this->confirm(2026, 'non_vpp', [$this->costDecision($cost, 0), $this->releaseDecision($release, $receipt, true)], 'release-after-reversal');
        // Stornované vrácení z podkladů roku přijetí vypadne; nové potvrzení roku přijetí bez něj čerpání 2026 nerozbije.
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)], 'reversed-return-again');
        $again = $this->post('2025-05-01', [['911', 'debit', '300.00'], ['221', 'credit', '300.00']]);
        $this->expectLockedListing2026(fn () => $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true),
            ['source_id' => 'line:' . $again, 'payload' => ['title' => 'gift_returned', 'evidence' => self::EVIDENCE,
                'facts' => ['receipt' => ['line_id' => $receipt]]]]], 'return-after-release'));
    }

    /**
     * M5: storno dvojice vrácení (PostingService::reversePairs) nechává původní řádek vrácení v podkladech roku přijetí.
     * Přijetí pak nesnižuje ani v jiných obdobích, ani při novém potvrzení roku přijetí, kde vrácení zůstává rozhodnuté.
     */
    public function testPairReversedReturnStaysInReceiptYearButDoesNotCountAgainstReceipt(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $returned = $this->post('2025-04-01', [['911', 'debit', '1000.00'], ['221', 'credit', '1000.00']]);
        $decrease = ['source_id' => 'line:' . $returned, 'payload' => ['title' => 'gift_returned', 'evidence' => self::EVIDENCE,
            'facts' => ['receipt' => ['line_id' => $receipt]]]];
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true), $decrease], 'full-return');
        $release = $this->lineOf($this->entryOf($this->post('2026-04-01', [['911', 'debit', '400.00'], ['648', 'credit', '400.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete',
            fn () => $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, true)], 'release-over'), 'přesahují');

        $correction = $this->post('2026-01-15', [['221', 'debit', '1000.00'], ['911', 'credit', '1000.00']]);
        $this->pdo->prepare('UPDATE journal_entry_lines SET pair_no=1 WHERE supplier_id=? AND entry_id IN (?,?)')
            ->execute([$this->supplier, $this->entryOf($returned), $this->entryOf($correction)]);
        $this->pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?,?,1,?,1)')
            ->execute([$this->supplier, $this->entryOf($returned), $this->entryOf($correction)]);
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($release, $receipt, true)], 'release-after-pair-reversal');
        $rows = array_column($this->container->get(NonprofitTaxSnapshotBatchReader::class)
            ->page($this->supplier, $this->periods[2025], null, 500)->rows, null, 'id');
        self::assertSame('fund_decrease', $rows['line:' . $returned]['kind'] ?? null, 'Původní řádek stornované dvojice zůstává v podkladech.');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true), $decrease], 'pair-reversed-return-again');
    }

    /**
     * M5: zdroj modulu fondů na počátečním stavu, který převádí zůstatek, snižují vrácení po otevření s odkazem na přijetí
     * téže analytiky před ním (stejně jako čerpání z takového zdroje odkazuje na původní přijetí).
     */
    public function testReturnLowersCapitalSourceOnCarriedOpening(): void
    {
        // Zdroj vznikl na otevření, dokud nemělo předchozí pohyb; přijetí a vrácení roku 2025 se zaúčtovala dodatečně.
        $opening = $this->post('2026-01-01', [['221', 'debit', '400.00'], ['911', 'credit', '400.00']], 'opening');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $opening);
        $receipt = $this->receive('2025-03-01', '500.00');
        $early = $this->post('2025-04-01', [['911', 'debit', '100.00'], ['221', 'credit', '100.00']]);
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true), ['source_id' => 'line:' . $early,
            'payload' => ['title' => 'gift_returned', 'evidence' => self::EVIDENCE, 'facts' => ['receipt' => ['line_id' => $receipt]]]]], 'early');
        self::assertNotSame([], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening]));
        $decreases = new \MyInvoice\Service\Tax\Nonprofit\NonprofitFundDecreases($this->db);
        self::assertSame([], $decreases->returnedForSources($this->supplier, [$opening]), 'Vrácení před otevřením už zůstatek obsahuje.');
        $later = $this->post('2026-04-01', [['911', 'debit', '150.00'], ['221', 'credit', '150.00']]);
        $cost = $this->lineOf($this->entryOf($this->post('2026-02-01', [['518', 'debit', '400.00'], ['221', 'credit', '400.00']])), '518');
        $this->confirm(2026, 'non_vpp', [$this->costDecision($cost, 0), ['source_id' => 'line:' . $later,
            'payload' => ['title' => 'gift_returned', 'evidence' => self::EVIDENCE, 'facts' => ['receipt' => ['line_id' => $receipt]]]]], 'later');
        self::assertSame([$receipt => 25000, $opening => 15000], $decreases->returnedForSources($this->supplier, [$opening, $receipt]),
            'Přijetí samo snižují obě vrácení, zdroj na otevření jen vrácení po něm.');

        $row = array_values(array_filter($capital->read($this->supplier)['sources'], fn (array $row): bool => $row['source']['id'] === $source['id']))[0];
        self::assertSame([15000, 25000], [$row['returned_cents'], $row['available_cents']]);
        try {
            $capital->previewFund($this->supplier, $source['id'], $cost, 25001, '2026-02-01');
            self::fail('Čerpání zdroje na otevření nad zůstatek po vrácení musí být odmítnuto.');
        } catch (\MyInvoice\Service\Nonprofit\Capital\CapitalException $failure) {
            self::assertSame('nonprofit_capital_source_overdrawn', $failure->errorCode);
        }
        self::assertSame(15000, $capital->previewFund($this->supplier, $source['id'], $cost, 25000, '2026-02-01')['plan']['source_returned_cents']);
    }

    /** Ruční zúčtování na zdroji z převedeného otevření: jen zúčtování po otevření, i s přepsaným řádkem. */
    public function testManualReleaseLowersCapitalSourceOnCarriedOpening(): void
    {
        $opening = $this->post('2026-01-01', [['221', 'debit', '400.00'], ['911', 'credit', '400.00']], 'opening');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $this->fundSource($capital, $opening);
        $receipt = $this->receive('2025-03-01', '500.00');
        $early = $this->lineOf($this->entryOf($this->post('2025-04-01', [['911', 'debit', '100.00'], ['648', 'credit', '100.00']])), '648');
        $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, false), $this->releaseDecision($early, $receipt, false)], 'carried-early');
        self::assertNotSame([], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening]));
        $decreases = new NonprofitFundDecreases($this->db);
        self::assertSame([], $decreases->returnedForSources($this->supplier, [$opening]), 'Zúčtování před otevřením už zůstatek obsahuje.');
        $later = $this->lineOf($this->entryOf($this->post('2026-04-01', [['911', 'debit', '150.00'], ['648', 'credit', '150.00']])), '648');
        $counter = $this->lineOf($this->entryOf($this->post('2026-05-01', [['648', 'debit', '50.00'], ['911', 'credit', '50.00']])), '648');
        $this->confirm(2026, 'non_vpp', [$this->releaseDecision($later, $receipt, false), $this->releaseDecision($counter, $receipt, false)], 'carried-later');
        self::assertSame([$receipt => 25000, $opening => 15000], $decreases->returnedForSources($this->supplier, [$opening, $receipt]),
            'Přijetí snižují všechna zúčtování, zdroj na otevření jen ta po něm (protizápis čerpání nevrací).');
        // Přepsané řádky zápisů: zúčtování platí dál, datum se vezme z konce období posouzení.
        $this->pdo->prepare("UPDATE nonprofit_tax_fund_decreases SET decrease_line_id=decrease_line_id+1000000000 WHERE supplier_id=? AND kind='manual_release'")
            ->execute([$this->supplier]);
        self::assertSame([$receipt => 25000, $opening => 15000], $decreases->returnedForSources($this->supplier, [$opening, $receipt]));
    }

    /**
     * Storno ručního zúčtování ruší zúčtování celé, i když jeho rok posouzení odvolá: navázaný stornovací řádek nevyrovnává
     * jiné čerpání téhož přijetí (jinak by se z přijetí čerpalo nad jeho částku).
     */
    public function testStornoOfWithdrawnReleaseDoesNotOffsetOtherDrawing(): void
    {
        // Tři roky s ověřenou metodikou: přijetí 2024, zúčtování 2025, storno a další zúčtování 2026.
        $this->periods[2024] = $this->container->get(AccountingPeriodRepository::class)->create($this->supplier, 2024, '2024-01-01', '2024-12-31');
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET effective_from='2024-01-01' WHERE supplier_id=?")->execute([$this->supplier]);
        $receipt = $this->receive('2024-03-01', '1000.00');
        $this->confirm(2024, 'broad_vpp', [$this->receiptDecision($receipt, false)], 'void-receipt');
        $fundLine = $this->post('2025-04-01', [['911', 'debit', '300.00'], ['648', 'credit', '300.00']]);
        $released = $this->confirm(2025, 'non_vpp', [$this->releaseDecision($this->lineOf($this->entryOf($fundLine), '648'), $receipt, false)], 'void-release');
        $storno = $this->lineOf($this->entryOf($this->post('2026-02-01', [['648', 'debit', '300.00'], ['911', 'credit', '300.00']])), '648');
        $this->reverse($fundLine, $storno);
        $this->container->get(J6AssessmentWithdrawalService::class)->withdraw($this->supplier, $this->periods[2025], $released['id'],
            'Syntetické přehodnocení', 'withdraw-void-' . $this->supplier, $this->actor);
        $big = $this->lineOf($this->entryOf($this->post('2026-03-01', [['911', 'debit', '1300.00'], ['648', 'credit', '1300.00']])), '648');
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2026, 'non_vpp',
            [$this->releaseDecision($storno, $receipt, false), $this->releaseDecision($big, $receipt, false)], 'void-overdraw'), 'přesahují');
    }

    /**
     * M5: vrácení potvrzené s odkazem přímo na otevření fondu, které zůstatek ještě nepřevádělo, snižuje zdroj na otevření
     * i poté, co otevření dodatečně zaúčtovanou historií začne zůstatek převádět.
     */
    public function testReturnReferencingOpeningKeepsLoweringSourceAfterOpeningBecomesCarried(): void
    {
        $opening = $this->post('2026-01-01', [['221', 'debit', '400.00'], ['911', 'credit', '400.00']], 'opening');
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $source = $this->fundSource($capital, $opening);
        $returned = $this->post('2026-04-01', [['911', 'debit', '150.00'], ['221', 'credit', '150.00']]);
        $this->confirm(2026, 'broad_vpp', [['source_id' => 'line:' . $returned,
            'payload' => ['title' => 'gift_returned', 'evidence' => self::EVIDENCE, 'facts' => ['receipt' => ['line_id' => $opening]]]]], 'opening-return');
        $row = fn (): array => array_values(array_filter($capital->read($this->supplier)['sources'],
            fn (array $row): bool => $row['source']['id'] === $source['id']))[0];
        self::assertSame([15000, 25000], [$row()['returned_cents'], $row()['available_cents']]);
        $this->receive('2025-03-01', '400.00');
        self::assertNotSame([], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening]));
        self::assertSame([15000, 25000], [$row()['returned_cents'], $row()['available_cents']], 'Otevření převádí zůstatek, vrácení s odkazem na ně platí dál.');
    }

    /** M5: části téhož úbytku (rozdělený řádek posouzení) se uloží jako jeden řádek se součtem; ostatní řádky ne. */
    public function testFundDecreasePartsAreRecordedAsOneRow(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        $assessment = $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true)], 'parts');
        $returned = $this->post('2025-04-01', [['911', 'debit', '350.00'], ['221', 'credit', '350.00']]);
        $decreases = new \MyInvoice\Service\Tax\Nonprofit\NonprofitFundDecreases($this->db);
        $decreases->record($this->supplier, $assessment, [
            ['line' => $returned, 'origin' => $receipt, 'amount' => 10000, 'returned' => true],
            ['line' => $returned, 'origin' => $receipt, 'amount' => 25000, 'returned' => true],
            ['line' => $receipt, 'origin' => $receipt, 'amount' => 100000, 'returned' => false],
        ]);
        $rows = $this->pdo->prepare('SELECT decrease_line_id, receipt_line_id, amount_cents FROM nonprofit_tax_fund_decreases WHERE supplier_id=? AND assessment_id=?');
        $rows->execute([$this->supplier, $assessment['id']]);
        self::assertSame([[$returned, $receipt, 35000]], array_map(fn (array $row): array => array_map('intval', $row), $rows->fetchAll(PDO::FETCH_NUM)));
        self::assertSame([$receipt => 35000], $decreases->returned($this->supplier, [$receipt]));
    }

    /** Zdroj modulu fondů (druh fond) na řádku přijetí. */
    private function fundSource(CapitalService $capital, int $line): array
    {
        $policy = ['kind' => 'fund', 'source_line_id' => $line, 'asset_id' => null, 'provider_id' => null,
            'revenue_tax_regime_id' => $this->axes['tax_regime']['values']['subject'], 'title' => 'Syntetický dar',
            'purpose' => 'Syntetický účel', 'evidence' => self::EVIDENCE, 'decision_authority' => 'Syntetický orgán',
            'valid_from' => '2025-01-01', 'valid_to' => '2030-12-31', 'activity_kind_ids' => [$this->kind], 'account_prefixes' => ['518']];
        return $capital->confirmSource($this->supplier, $policy, $capital->previewSource($this->supplier, $policy)['input_hash'],
            self::EVIDENCE, 'fund-source-' . $line, $this->actor);
    }

    /** Rozepsaný koncept (bez potvrzení), podklady podle pravidel kontejneru `$via`. */
    private function openDraft(int $year, string $profile, array $decisions, ?ContainerInterface $via = null): array
    {
        $drafts = ($via ?? $this->container)->get(J6AssessmentDraftService::class);
        $header = ['kind' => $profile, 'evidence' => self::EVIDENCE];
        $draft = $drafts->openCurrent($this->supplier, $this->periods[$year], $header, null, $this->actor);
        $draft = $drafts->resetCurrent($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $header, null, $this->actor);
        $draft = $drafts->patchDecisions($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $decisions, [], $this->actor);
        return $drafts->patchActivities($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'],
            [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
    }

    private function contextOf(array $draft, int $year): J6DraftContext
    {
        return new J6DraftContext($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
    }

    /** Náhled a potvrzení konceptu dnešním kódem; vrací id revize. */
    private function confirmDraft(array $draft, int $year, string $key): int
    {
        $context = $this->contextOf($draft, $year);
        $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService::class)->prepare($context);
        $head = $this->pdo->prepare("SELECT CASE WHEN status='confirmed' THEN id END FROM nonprofit_tax_assessments
            WHERE supplier_id=? AND period_id=? ORDER BY id DESC LIMIT 1");
        $head->execute([$this->supplier, $this->periods[$year]]);
        $previous = $head->fetchColumn();
        return $this->container->get(J6AssessmentConfirmationService::class)->confirm($context, 'draft-' . $key . '-' . $this->supplier,
            self::EVIDENCE, $previous === null || $previous === false ? null : (int) $previous)->assessmentId;
    }

    private function legalProfiles(string $kind): void
    {
        foreach ([2025, 2026] as $year) {
            (new NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->periods[$year], ['expected_revision' => 0,
                'idempotency_key' => 'legal-' . $year, 'reason' => 'Syntetická revize', 'profile' => ['kind' => $kind,
                    'entity_type' => 'association', 'main_activity_nonbusiness' => true, 'legal_basis' => 'zdp_17a', 'evidence' => self::EVIDENCE]], $this->actor);
        }
    }

    /** Další revize právního profilu jednoho období. */
    private function legalProfile(int $year, string $kind): void
    {
        $service = new NonprofitLegalProfileService($this->db);
        $revision = $service->latest($this->supplier, $this->periods[$year])['revision_no'] ?? 0;
        $service->confirm($this->supplier, $this->periods[$year], ['expected_revision' => $revision,
            'idempotency_key' => 'legal-' . $year . '-' . ($revision + 1), 'reason' => 'Syntetická revize', 'profile' => ['kind' => $kind,
                'entity_type' => $kind === 'non_vpp' ? 'other_non_vpp' : 'association', 'main_activity_nonbusiness' => true,
                'legal_basis' => 'zdp_17a', 'evidence' => self::EVIDENCE]], $this->actor);
    }

    /** Kontejner, jehož nové podklady se sestavují podle pravidel čtečky před přijetím na fond (stav před nasazením). */
    private function baseRulesContainer(): ContainerInterface
    {
        return $this->rulesContainer(J6SourceRules::BASE);
    }

    /** Kontejner, jehož nové podklady se sestavují podle dřívější verze pravidel čtečky (stav před jejím nasazením). */
    private function rulesContainer(string $rules): ContainerInterface
    {
        $container = Bootstrap::buildContainer();
        $container->set(Connection::class, $this->db);
        $container->set(NonprofitTaxSnapshotMaterializer::class, new NonprofitTaxSnapshotMaterializer($this->db,
            $container->get(NonprofitTaxSnapshotBatchReader::class), $container->get(NonprofitTaxSnapshotHasher::class),
            $container->get(NonprofitTaxSnapshotManifestRepository::class), $rules));
        // Před nasazením koncept podle dřívějších pravidel nezastaral (potvrzení nekontrolovalo řádky fondu).
        $container->set(J6RevisionRules::class, new J6RevisionRules($this->db, $container->get(NonprofitTaxSnapshotBatchReader::class),
            $container->get(NonprofitTaxSnapshotManifestRepository::class), $rules));
        return $container;
    }

    /**
     * @param bool $outsideTransaction data testu se potvrdí a výběr běží bez otevřené transakce (jako požadavek HTTP)
     * @return array{rows: list<array<string,mixed>>, next: ?int} kandidáti na řádek přijetí pro řádek podkladu konceptu roku
     */
    /**
     * Nabídka přijetí pro řádek podkladu `$line` v konceptu roku `$year`; `$decisions` jsou rozhodnutí konceptu
     * (stejně jako u potvrzení), `$facts` fakta editoru u posuzovaného řádku.
     */
    private function receiptCandidates(int $year, int $line, ?string $title, array $facts = [], array $decisions = [], ?array $header = null, ?array $method = null): array
    {
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $header ??= ['kind' => 'broad_vpp', 'evidence' => self::EVIDENCE];
        $draft = $drafts->openCurrent($this->supplier, $this->periods[$year], $header, $method, $this->actor);
        $draft = $drafts->resetCurrent($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $header, $method, $this->actor);
        if ($decisions !== []) $draft = $drafts->patchDecisions($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $decisions, [], $this->actor);
        return $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReceiptCandidates::class)->page(new J6DraftContext($this->supplier,
            $this->periods[$year], $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']), 'line:' . $line,
            ['title' => $title, 'facts' => $facts], 0, 100);
    }

    /** GET na routu `/api/accounting{$path}` přihlášenou relací se čtením účetnictví; vrací stav a tělo odpovědi. */
    private function http(string $path, array $query): array
    {
        $app = \Slim\Factory\AppFactory::create(new \Slim\Psr7\Factory\ResponseFactory(), $this->container);
        \MyInvoice\Routes::register($app);
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', new \Slim\Psr7\Uri('', '', null, '/api/accounting' . $path))->withQueryParams($query)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(126, 'Synthetic J6 context', 'staff', true, ['accounting' => 1]))
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier);
        $response = $app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }

    /** Vlastní spojení mimo sdílené testovací spojení (jiná relace databáze). */
    private function separateConnection(): Connection
    {
        return Connection::withoutSharedTestConnection(fn (): Connection => new Connection($this->container->get(\MyInvoice\Infrastructure\Config\Config::class)));
    }

    /**
     * Tělo nad potvrzenými daty bez otevřené transakce (jako požadavek HTTP). Firma testu se v `finally` smaže
     * celá a počet firem v testovací DB je po testu stejný jako před ním (data jiných testů neovlivní).
     *
     * @template T
     * @param callable(): T $body
     * @return T
     */
    private function committed(callable $body): mixed
    {
        $count = static fn (PDO $pdo): int => (int) $pdo->query('SELECT COUNT(*) FROM supplier')->fetchColumn();
        $observer = $this->separateConnection();
        $before = $count($observer->pdo());
        $this->pdo->commit();
        try {
            return $body();
        } finally {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            (new \MyInvoice\Service\System\CompanyPurgeService($this->db))->purge($this->supplier, true, false);
            self::assertSame($before, $count($observer->pdo()), 'Test po sobě v testovací DB nenechá žádnou firmu.');
            $observer->close();
        }
    }

    private function receive(string $date, string $amount): int
    {
        return $this->post($date, [['221', 'debit', $amount], ['911', 'credit', $amount]]);
    }

    /** @param list<array{0:string,1:string,2:string}> $lines @return int id posledního řádku 911 (jinak posledního řádku) */
    private function post(string $date, array $lines, string $sourceType = 'manual'): int
    {
        $prepared = [];
        foreach ($lines as $spec) {
            [$account, $side, $amount] = $spec;
            $line = ['account_code' => $account, 'side' => $side, 'amount' => $amount];
            if ($account[0] === '5' || $account[0] === '6' || ($spec[3] ?? false) === true) {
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
    private function releaseThroughCapital(int $receipt, string $costDate, string $costAmount, int $releaseCents, bool $endowment = false, ?int $costLine = null): array
    {
        if ($costLine === null) {
            $cost = $this->post($costDate, [['518', 'debit', $costAmount], ['221', 'credit', $costAmount]]);
            $stmt = $this->pdo->prepare('SELECT l.id FROM journal_entry_lines l WHERE l.supplier_id=? AND l.entry_id=? AND l.side=? LIMIT 1');
            $stmt->execute([$this->supplier, $this->entryOf($cost), 'debit']);
            $cost = (int) $stmt->fetchColumn();
        } else {
            $cost = $costLine;
        }
        $capital = new CapitalService($this->db, $this->container->get(PostingService::class));
        $policy = ['kind' => 'fund', 'source_line_id' => $receipt, 'asset_id' => null, 'provider_id' => null,
            'revenue_tax_regime_id' => $this->axes['tax_regime']['values']['subject'], 'title' => 'Syntetický dar',
            'purpose' => 'Syntetický účel', 'evidence' => self::EVIDENCE, 'decision_authority' => 'Syntetický orgán',
            'valid_from' => '2025-01-01', 'valid_to' => '2030-12-31', 'activity_kind_ids' => [$this->kind], 'account_prefixes' => ['518']]
            + ($endowment ? ['capital_endowment' => true] : []);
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

    /** Společná alokace řádku 3 : 2 do hlavní a hospodářské činnosti (předmět daně) skutečnou službou. */
    private function allocateJointly(int $line): array
    {
        $subject = $this->axes['tax_regime']['values']['subject'];
        $key = (new \MyInvoice\Repository\JointAllocationKeyRepository($this->db))->create($this->supplier, 'SYN', 'Syntetický klíč', [
            'valid_from' => '2026-01-01', 'valid_to' => '2027-01-01', 'basis' => 'fixed', 'explanation' => 'Syntetický klíč', 'cells' => [
                ['activity' => $this->axes['activity']['values']['main'], 'activity_kind' => $this->kind, 'tax_regime' => $subject, 'weight' => '3'],
                ['activity' => $this->axes['activity']['values']['economic'], 'activity_kind' => $this->kind, 'tax_regime' => $subject, 'weight' => '2'],
            ]])['id'];
        $preview = (new \MyInvoice\Service\Accounting\Allocation\JointAllocationPreviewService($this->db))->preview($this->supplier, $key, '2026-06-30', [$line]);
        return $this->jointAllocations()->apply($this->supplier, ['key_version_id' => $key,
            'target_date' => '2026-06-30', 'source_line_ids' => [$line], 'preview_hash' => $preview['preview_hash'],
            'idempotency_key' => 'joint-' . $line, 'reason' => 'Syntetická alokace']);
    }

    private function jointAllocations(): \MyInvoice\Service\Accounting\Allocation\JointAllocationService
    {
        return new \MyInvoice\Service\Accounting\Allocation\JointAllocationService($this->db, new \MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter(
            $this->container->get(\MyInvoice\Repository\JournalEntryRepository::class)));
    }

    /** @param list<array{0:string,1:string,2:int}> $map účet, strana, číslo dvojice */
    private function pairs(int $entry, array $map): void
    {
        foreach ($map as [$account, $side, $pair]) {
            $this->pdo->prepare('UPDATE journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
                SET l.pair_no=? WHERE l.supplier_id=? AND l.entry_id=? AND a.account_code=? AND l.side=? AND l.pair_no IS NULL ORDER BY l.id LIMIT 1')
                ->execute([$pair, $this->supplier, $entry, $account, $side]);
        }
    }

    private function fundLineOf(int $entry, string $side): int
    {
        $stmt = $this->pdo->prepare("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.entry_id=? AND l.side=? AND a.account_code LIKE '911%' ORDER BY l.id DESC LIMIT 1");
        $stmt->execute([$this->supplier, $entry, $side]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array<string,array<string,mixed>> */
    private function readerRows(int $year, int $limit = 500, bool $currentRead = false, string $rules = J6SourceRules::LATEST): array
    {
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $rows = [];
        $after = null;
        $own = $currentRead && !$this->pdo->inTransaction();
        if ($own) $this->pdo->beginTransaction();
        try {
            do {
                $page = $reader->page($this->supplier, $this->periods[$year], $after, $limit, $currentRead, $rules);
                foreach ($page->rows as $row) $rows[$row['id']] = $row;
                $after = $page->nextCursor;
            } while ($after !== null);
        } finally {
            if ($own) $this->pdo->rollBack();
        }
        return $rows;
    }

    private function nonbusinessCost(int $line, int $deductible): array
    {
        return ['source_id' => 'line:' . $line, 'payload' => ['title' => 'nonbusiness_cost', 'evidence' => self::EVIDENCE,
            'legal_basis' => 'zdp_24_1', 'deductible_cents' => $deductible]];
    }

    private function receiptDecision(int $line, bool $exempt, bool $asset = false, string $treatment = 'separate_taxable_income'): array
    {
        $facts = ['claim_exemption' => $exempt];
        $facts += $exempt ? ['qualifying_purpose' => true, 'election_evidence' => self::EVIDENCE]
            : ['asset_purpose' => $asset, 'income_treatment' => $treatment, 'income_attribution_evidence' => self::EVIDENCE];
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
    private function confirm(int $year, string $profile, array $decisions, string $key = 'confirm', ?array $method = null, array $pools = [],
        ?ContainerInterface $via = null, array $links = [], ?array $activities = null): array
    {
        $via ??= $this->container;
        $drafts = $via->get(J6AssessmentDraftService::class);
        $header = $method === null ? ['kind' => $profile, 'evidence' => self::EVIDENCE]
            : ['kind' => 'documented', 'entity_kind' => $profile, 'evidence' => self::EVIDENCE];
        $draft = $drafts->openCurrent($this->supplier, $this->periods[$year], $header, $method, $this->actor);
        // Koncept z dřívějšího potvrzení nese starý podklad; obnoví se na aktuální deník.
        $draft = $drafts->resetCurrent($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $header, $method, $this->actor);
        $draft = $drafts->patchDecisions($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $decisions, [], $this->actor);
        $draft = $drafts->patchActivities($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'],
            $activities ?? [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => self::EVIDENCE]]], [], $this->actor);
        if ($pools !== []) $draft = $drafts->patchFundingPools($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $pools, [], $this->actor);
        foreach ($pools as $pool) $draft = $drafts->patchFundingMembers($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'],
            $pool['pool_kind'], $pool['anchor'], $pool['members'] ?? [$pool['anchor']], [], $this->actor);
        if ($links !== []) $draft = $drafts->patchFundingLinks($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $links, [], $this->actor);
        $context = new J6DraftContext($this->supplier, $this->periods[$year], $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
        $head = $this->pdo->prepare("SELECT CASE WHEN status='confirmed' THEN id END FROM nonprofit_tax_assessments
            WHERE supplier_id=? AND period_id=? ORDER BY id DESC LIMIT 1");
        $head->execute([$this->supplier, $this->periods[$year]]);
        $previous = $head->fetchColumn();
        $completion = $via->get(J6AssessmentConfirmationService::class)->confirm($context,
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
        return (new NonprofitDppoClassificationBridge())->build($this->view($assessment)['result']);
    }

    private function view(array $assessment): array
    {
        $view = $this->container->get(NonprofitDppoAssessmentSource::class)->currentView($this->supplier, $assessment['period_id']);
        self::assertSame($assessment['id'], (int) $view['id']);
        return $view;
    }

    /** @return list<string> řádky zvláštní přílohy (VetaR) v XML přiznání DPPO; každý text nese celou částku */
    private function appendixLines(int $year): array
    {
        $data = $this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier, $year, []);
        $calc = (new DppoReturnCalculator())->compute($data, [], TaxConstants::forYear($year));
        $xml = (new \MyInvoice\Service\Tax\Return\DppoXmlBuilder())->build(['id' => 1, 'company_name' => 'Syntetický spolek z.s.',
            'street' => 'Zkušební 1', 'street_number_pop' => '', 'street_number_orient' => '', 'city' => 'Vzorov', 'zip' => '100 00',
            'country_iso2' => 'CZ', 'ic' => '12345678', 'dic' => 'CZ12345678', 'taxpayer_type' => 'po', 'financial_office_code' => '451',
            'cz_nace_code' => '94990', 'phone' => '+420 601 002 003', 'opr_jmeno' => 'Jan', 'opr_prijmeni' => 'Novák', 'opr_postaveni' => 'předseda'],
            $year, $calc)['xml'];
        $validation = (new \MyInvoice\Service\Validation\XmlSchemaValidator())->validate($xml, 'dppdp9');
        self::assertSame('passed', $validation['status'], 'XSD: ' . implode(' | ', $validation['errors']));
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $lines = [];
        foreach ($dom->getElementsByTagName('VetaR') as $row) {
            self::assertStringEndsWith(' Kč)', $row->getAttribute('t_prilohy'), 'Text přílohy se nesmí oříznout.');
            $lines[] = $row->getAttribute('c_radku');
        }
        return $lines;
    }

    /** @return array<int,float> řádek přiznání DPPO => hodnota z DppoReturnCalculator */
    private function dppoLines(int $year): array
    {
        $data = $this->container->get(NonprofitDppoDataProvider::class)->gather($this->supplier, $year, []);
        $result = (new DppoReturnCalculator())->compute($data, [], TaxConstants::forYear($year));
        $lines = [];
        $walk = static function (mixed $node) use (&$walk, &$lines): void {
            if (!is_array($node)) return;
            if (is_int($node['line'] ?? null) && array_key_exists('value', $node) && is_string($node['code'] ?? null)) $lines[$node['line']] = (float) $node['value'];
            foreach ($node as $child) $walk($child);
        };
        $walk($result);
        return $lines;
    }

    /**
     * Otevření s 961 se rozpozná podle celého zápisu, ne podle stránky: při stránkování po jednom i dvou řádcích
     * čtečka vrátí stejná zjištění fondu a stejné řádky jako bez stránkování (otevření není přijetím ani zjištěním).
     */
    public function testManualOpeningAcrossPageBoundaryIsATransfer(): void
    {
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
            ->execute([$this->supplier, '961', 'Syntetický počáteční účet rozvažný', 'equity']);
        $this->receive('2025-03-01', '500.00');
        $opening = $this->post('2026-01-01', [['961', 'debit', '500.00'], ['221', 'debit', '500.00'], ['961', 'credit', '500.00'], ['911', 'credit', '500.00']]);
        $late = $this->post('2026-01-02', [['961', 'debit', '70.00'], ['221', 'debit', '70.00'], ['961', 'credit', '70.00'], ['911', 'credit', '70.00']]);
        $gift = $this->receive('2026-02-01', '40.00');
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        foreach ([1, 2, 500] as $limit) {
            $rows = $findings = [];
            $after = null;
            do {
                $page = $reader->page($this->supplier, $this->periods[2026], $after, $limit);
                foreach ($page->rows as $row) $rows[] = $row['id'];
                foreach ($page->findings as $finding) if (str_starts_with($finding['code'], 'fund_')) $findings[] = $finding;
                $after = $page->nextCursor;
            } while ($after !== null);
            self::assertSame([['line_id' => $late, 'code' => 'fund_entry_ambiguous']], $findings, 'Stránka po ' . $limit . ' řádcích.');
            self::assertSame(['line:' . $gift], $rows, 'Otevření není přijetím ani při stránce po ' . $limit . ' řádcích.');
        }
        self::assertSame([$opening => true], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening]));
    }

    /**
     * Otevření se váže na první den účetního období, ne na 1. ledna: v hospodářském roce od 1. 7. je otevřením zápis
     * s 961 k 1. 7., zápis s 961 k 1. 1. uprostřed období je nejednoznačným zápisem fondu (obě čtečky).
     */
    public function testManualOpeningInFiscalYearStartingInJuly(): void
    {
        foreach ([2027, 2026, 2025] as $year) {
            $this->pdo->prepare('UPDATE accounting_periods SET starts_on=?, ends_on=? WHERE supplier_id=? AND id=?')
                ->execute([$year . '-07-01', ($year + 1) . '-06-30', $this->supplier, $this->periods[$year]]);
        }
        $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
            ->execute([$this->supplier, '961', 'Syntetický počáteční účet rozvažný', 'equity']);
        $gift = $this->receive('2026-03-01', '500.00');
        $opening = $this->post('2026-07-01', [['961', 'debit', '500.00'], ['911', 'credit', '500.00'], ['221', 'debit', '500.00'], ['961', 'credit', '500.00']]);
        $january = $this->post('2027-01-01', [['961', 'debit', '70.00'], ['911', 'credit', '70.00'], ['221', 'debit', '70.00'], ['961', 'credit', '70.00']]);
        $page = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->periods[2026], null, 500);
        self::assertSame([['line_id' => $january, 'code' => 'fund_entry_ambiguous']],
            array_values(array_filter($page->findings, static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_'))));
        self::assertArrayNotHasKey('line:' . $opening, array_column($page->rows, null, 'id'), 'Otevření k 1. 7. není přijetím.');
        $legacy = array_column(array_filter($this->container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $this->periods[2026])['findings'],
            static fn (array $finding): bool => str_starts_with($finding['code'], 'fund_')), 'line_id');
        self::assertNotContains($opening, $legacy, 'Legacy cesta bere otevření k 1. 7. stejně.');
        self::assertContains($january, $legacy);
        self::assertSame([$opening => true], NonprofitFundOpening::carriedLines($this->db, $this->supplier, [$opening, $gift, $january]),
            'Otevření k 1. 7. převádí zůstatek přijatého daru.');
    }

    /** C3: úbytek fondu se zápornou částkou (červený zápis) by zvětšil strop přijetí: posouzení ho odmítne. */
    public function testNegativeFundDecreaseIsRefused(): void
    {
        $receipt = $this->receive('2025-03-01', '1000.00');
        // Ruční zápis s příznakem červeného storna bez vazby na původní zápis: účetní účinek řádku 911 je záporný.
        $entry = $this->container->get(PostingService::class)->postDocument($this->supplier, 'manual', null, [
            ['account_code' => '911', 'side' => 'debit', 'amount' => '300.00', 'is_red_storno' => true],
            ['account_code' => '221', 'side' => 'credit', 'amount' => '300.00', 'is_red_storno' => true]],
            ['entry_date' => '2025-04-01', 'description' => 'Syntetický zápis', 'posted' => true, 'posted_by' => $this->actor]);
        $negative = $this->lineOf($entry, '911');
        $rows = array_values(array_filter($this->readerRows(2025), static fn (array $row): bool => $row['kind'] === 'fund_decrease'));
        self::assertSame([['line:' . $negative, -30000]], array_map(static fn (array $row): array => [$row['id'], $row['amount_cents']], $rows));
        $this->expectFailure('nonprofit_tax_facts_incomplete', fn () => $this->confirm(2025, 'broad_vpp', [$this->receiptDecision($receipt, true),
            ['source_id' => 'line:' . $negative, 'payload' => ['title' => 'gift_returned', 'evidence' => self::EVIDENCE,
                'facts' => ['receipt' => ['line_id' => $receipt]]]]], 'negative'), 'zápornou částkou');
    }

    /** @param array<string,mixed> $details očekávaná část doplňujících polí chyby */
    private function expectFailure(string $code, callable $action, ?string $message = null, array $details = []): void
    {
        try {
            $action();
            self::fail('Očekávaná chyba ' . $code . ' nenastala.');
        } catch (NonprofitTaxAssessmentException $failure) {
            self::assertSame($code, $failure->errorCode, $failure->getMessage());
            if ($message !== null) self::assertStringContainsString($message, $failure->getMessage());
            self::assertSame($details, array_intersect_key($failure->details(), $details));
        }
    }
}
